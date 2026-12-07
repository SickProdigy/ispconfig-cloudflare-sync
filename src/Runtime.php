<?php
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace ISPCloudflare;
require_once __DIR__.'/Sync.php';
require_once __DIR__.'/Access.php';

function settings(): array {
    $file='/etc/ispconfig-cloudflare-sync/settings.php';
    if(!is_file($file)) throw new \RuntimeException('Cloudflare Sync is not installed');
    return require $file;
}
function vault(array $settings): Vault {
    $key=file_get_contents($settings['key_file']);
    if($key===false) throw new \RuntimeException('Token key unavailable');
    return new Vault($key);
}
/** Optional operator limits bound an acceptance run to a zone and exact native record IDs. */
function workerOptions(array $arguments): array {
    $result=['apply'=>false,'confirm'=>false,'pending'=>false,'scheduled'=>false,'zone'=>null,'records'=>null];$seen=[];
    foreach(array_slice($arguments,1) as $argument) {
        [$name,$value]=array_pad(explode('=',(string)$argument,2),2,null);
        if(isset($seen[$name]))throw new \InvalidArgumentException('Duplicate worker option');
        $seen[$name]=true;
        $flags=['--apply'=>'apply','--confirm-single-writer'=>'confirm','--pending'=>'pending','--scheduled'=>'scheduled'];
        if(isset($flags[$name]) && $value===null){$result[$flags[$name]]=true;continue;}
        if($name==='--zone' && is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/D',$value) && (float)$value<=4294967295){$result['zone']=(int)$value;continue;}
        if($name==='--records' && is_string($value) && strlen($value)<=4096 && preg_match('/^[1-9][0-9]*(?:,[1-9][0-9]*)*$/D',$value)) {
            $ids=explode(',',$value);
            if(count($ids)>500)throw new \InvalidArgumentException('Too many allowed record IDs');
            foreach($ids as $id)if(strlen($id)>10 || (float)$id>4294967295)throw new \InvalidArgumentException('Invalid allowed record ID');
            $result['records']=array_values(array_unique(array_map('intval',$ids)));continue;
        }
        throw new \InvalidArgumentException('Unknown or invalid worker option');
    }
    if($result['records']!==null && $result['zone']===null)throw new \InvalidArgumentException('Record limits require an explicit zone');
    return $result;
}
/** Scheduled writes require a separate root-only opt-in in addition to the writer gates. */
function workerApply(array $options,array $configuration): bool {
    $scheduled=$options['scheduled'] && ($configuration['scheduled_writes']??false)===true;
    $apply=$options['apply'] || $scheduled;
    if($apply && (($configuration['allow_writes']??false)!==true || ($configuration['single_writer_confirmed']??false)!==true || !($options['confirm'] || $scheduled)))throw new \RuntimeException('Global writer and single-writer acknowledgement required');
    return $apply;
}
function checkZone($app, int $id): array {
    if(empty($_SESSION['s']['user']['userid']) || !in_array($_SESSION['s']['user']['typ']??'', ['admin','user'],true) || !empty($_SESSION['s']['user']['mailuser_id'])) throw new \RuntimeException('Login required');
    return (new NativeAccess($app))->zone($id,(int)$_SESSION['s']['user']['userid']);
}
function source($app, int $id, int $group): array {
    $zone=nativeRecord($app,'SELECT * FROM dns_soa WHERE id = ?', $id);
    if(!$zone || (int)$zone['sys_groupid']!==$group) throw new \RuntimeException('Zone deleted or ownership changed; reconfigure mapping');
    $rows=$app->db->queryAllRecords('SELECT * FROM dns_rr WHERE zone = ? ORDER BY id',$id) ?: [];
    return [$zone,$rows];
}
function saveMapping($app, array $zone, int $connectionId, bool $enabled, array $adopt, array $settings, array $proxy=[],array $ttl=[]): void {
    $actorId=(int)($_SESSION['s']['user']['userid']??0);
    $store=new Connections($app);
    $preferences=[];
    foreach($proxy as $rrId=>$choice) {
        if(!ctype_digit((string)$rrId) || !in_array($choice,['keep','on','off'],true))throw new \InvalidArgumentException('Invalid proxy preference');
        $record=nativeRecord($app,"SELECT id FROM dns_rr WHERE id=? AND zone=? AND active='Y' AND type IN ('A','AAAA','CNAME')",(int)$rrId,$zone['id']);
        if(!$record)throw new \InvalidArgumentException('Proxy record unavailable in this zone');
        if($choice!=='keep')$preferences[(int)$rrId]=(int)($choice==='on');
    }
    $automatic=[];
    foreach($ttl as $rrId=>$choice) {
        if(!ctype_digit((string)$rrId) || !in_array($choice,['native','auto'],true))throw new \InvalidArgumentException('Invalid TTL preference');
        $rr=nativeRecord($app,"SELECT * FROM dns_rr WHERE id=? AND zone=? AND active='Y'",(int)$rrId,$zone['id']);
        if(!$rr || DNS::desired($rr,$zone['origin'])===null)throw new \InvalidArgumentException('TTL record unavailable in this zone');
        if($choice==='auto')$automatic[(int)$rrId]=true;
    }
    $store->transaction(function()use($app,$store,$zone,$connectionId,$actorId,$enabled,$adopt,$preferences,$automatic):void {
        [$current,$connection,$binding]=$store->authorize($connectionId,(int)$zone['id'],$actorId,null,true);
        $old=nativeRecord($app,'SELECT * FROM cloudflare_sync_zone WHERE soa_id=? FOR UPDATE',$zone['id']);
        if($old && $old['cloudflare_zone']!==$binding['cloudflare_zone'])throw new \RuntimeException('Disconnect the old mapping before changing Cloudflare zones (administrator review required)');
        // Consent and native record ownership must still match inside the transaction.
        foreach($preferences as $rrId=>$choice) {
            $rr=nativeRecord($app,"SELECT id FROM dns_rr WHERE id=? AND zone=? AND active='Y' AND type IN ('A','AAAA','CNAME') FOR UPDATE",$rrId,$current['id']);
            if(!$rr)throw new \RuntimeException('Proxy record changed; reload the zone');
        }
        foreach($automatic as $rrId=>$choice) {
            $rr=nativeRecord($app,"SELECT * FROM dns_rr WHERE id=? AND zone=? AND active='Y' FOR UPDATE",$rrId,$current['id']);
            if(!$rr || DNS::desired($rr,$current['origin'])===null)throw new \RuntimeException('TTL record changed; reload the zone');
        }
        $store->write('INSERT INTO cloudflare_sync_zone (soa_id,cloudflare_zone,token_box,bound_group,editor_user,connection_id,connection_revision,binding_revision,connection_owner,enabled,adopt_json) VALUES (?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE bound_group=VALUES(bound_group),editor_user=VALUES(editor_user),connection_id=VALUES(connection_id),connection_revision=VALUES(connection_revision),binding_revision=VALUES(binding_revision),connection_owner=VALUES(connection_owner),enabled=VALUES(enabled),adopt_json=VALUES(adopt_json),generation=generation+1,pending=1,plan_json=NULL,last_status=?',
            $current['id'],$binding['cloudflare_zone'],'',$current['sys_groupid'],$actorId,$connectionId,$connection['revision'],$binding['revision'],$connection['owner_user'],(int)$enabled,json_encode($adopt,JSON_THROW_ON_ERROR),'Queued for preview');
        $store->write('DELETE FROM cloudflare_sync_proxy WHERE soa_id=?',$current['id']);
        foreach($preferences as $rrId=>$proxied)$store->write('INSERT INTO cloudflare_sync_proxy (soa_id,rr_id,proxied) VALUES (?,?,?)',$current['id'],$rrId,$proxied);
        $store->write('DELETE FROM cloudflare_sync_ttl WHERE soa_id=?',$current['id']);
        foreach($automatic as $rrId=>$choice)$store->write('INSERT INTO cloudflare_sync_ttl (soa_id,rr_id) VALUES (?,?)',$current['id'],$rrId);
    });
}
