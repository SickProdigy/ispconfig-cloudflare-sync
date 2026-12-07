<?php
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
use ISPCloudflare\{Cloudflare,DNS,Planner,Connections};
use function ISPCloudflare\{settings,vault,workerOptions};
if(PHP_SAPI!=='cli' || !function_exists('posix_geteuid') || posix_geteuid()!==0) { fwrite(STDERR,"Run this worker as root from CLI\n"); exit(1); }
require_once dirname(__DIR__).'/src/Runtime.php';
require_once '/usr/local/ispconfig/server/lib/config.inc.php';
require_once '/usr/local/ispconfig/server/lib/app.inc.php';
$options=workerOptions($argv);$settings=settings();$apply=$options['apply'];
if($apply && (($settings['allow_writes']??false)!==true || ($settings['single_writer_confirmed']??false)!==true || !$options['confirm'])) throw new RuntimeException('Global writer and single-writer acknowledgement required');
$lock=fopen('/var/lib/ispconfig-cloudflare-sync/worker.lock','c');
if(!$lock || !flock($lock,LOCK_EX|LOCK_NB)) exit(0);
$where=[];$parameters=[];
if($options['pending'])$where[]='pending=1';
if($options['zone']!==null){$where[]='soa_id=?';$parameters[]=$options['zone'];}
$mappings=$app->db->queryAllRecords('SELECT * FROM cloudflare_sync_zone'.($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY soa_id LIMIT 100',...$parameters) ?: [];
$store=new Connections($app);
foreach($mappings as $mapping) {
    $id=(int)$mapping['soa_id'];$generation=(int)$mapping['generation'];
    try {
        $context=$store->withMapping($mapping,function(array $fresh,array $zone,array $rows,array $connection)use($app,$store,$settings,$id,$generation):array {
        $origin=DNS::domain($zone['origin']);
        $api=new Cloudflare(vault($settings)->open($connection['token_box']));
        $snapshot=$api->snapshot($fresh['cloudflare_zone'],$origin);
        if(DNS::domain($snapshot['zone']['name'])!==$origin) throw new RuntimeException('Cloudflare zone name does not match ISPConfig zone');
        $byId=[];foreach($snapshot['records'] as $r)$byId[$r['id']]=$r;
        $byRR=[];foreach($rows as $r)$byRR[(int)$r['id']]=$r;
        $ttlAuto=[];foreach(($app->db->queryAllRecords('SELECT rr_id FROM cloudflare_sync_ttl WHERE soa_id=?',$id)?:[]) as $r)$ttlAuto[(int)$r['rr_id']]=true;
        $adopt=json_decode($fresh['adopt_json']?:'[]',true,512,JSON_THROW_ON_ERROR);
        $validated=[];
        foreach($adopt as $rrId=>$cfId) {
            if(!isset($byRR[$rrId],$byId[$cfId])) throw new RuntimeException('Adoption record is outside the mapped zone or no longer exists');
            $want=DNS::desired($byRR[$rrId],$zone['origin']);$current=$byId[$cfId];
            if(!$want) throw new RuntimeException('Cannot adopt an inactive or provider-owned record');
            if(!empty($ttlAuto[(int)$rrId]))$want['ttl']=1;
            if(!empty($current['proxied']))$want['ttl']=1;
            if(DNS::shape($want)!==DNS::shape($current)) throw new RuntimeException('Adoption requires exact record content and TTL; review existing differences first');
            $validated[]=[(int)$rrId,$cfId,json_encode($current,JSON_THROW_ON_ERROR)];
        }
        foreach($validated as [$rrId,$cfId,$last]) $store->write('INSERT INTO cloudflare_sync_record (soa_id,rr_id,cloudflare_id,last_json) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE cloudflare_id=VALUES(cloudflare_id),last_json=VALUES(last_json)',$id,$rrId,$cfId,$last);
        $managed=[];foreach(($app->db->queryAllRecords('SELECT * FROM cloudflare_sync_record WHERE soa_id=?',$id)?:[]) as $r)$managed[(int)$r['rr_id']]=$r;
        $proxy=[];foreach(($app->db->queryAllRecords('SELECT rr_id,proxied FROM cloudflare_sync_proxy WHERE soa_id=?',$id)?:[]) as $p)$proxy[(int)$p['rr_id']]=(bool)$p['proxied'];
        $plan=Planner::build($zone['origin'],$rows,$snapshot['records'],$managed,$proxy,$ttlAuto);
        $store->write('UPDATE cloudflare_sync_zone SET plan_json=?,adopt_json=NULL,last_status=?,pending=0 WHERE soa_id=? AND generation=?',json_encode($plan,JSON_THROW_ON_ERROR),$plan['errors']?'Preview blocked; review conflicts':'Preview ready',$id,$generation);
        return ['plan'=>$plan,'source_hash'=>DNS::fingerprint([$zone,$rows]),'active'=>$zone['active'],'enabled'=>$fresh['enabled']];
        });
        $plan=$context['plan'];
        if(!$apply || empty($context['enabled'])) { echo 'Zone '.$id.": preview saved\n";continue; }
        if(strtoupper($context['active'])!=='Y') throw new RuntimeException('ISPConfig zone inactive; preview only');
        if($plan['errors']) throw new RuntimeException('Preview contains conflicts; no DNS writes attempted');
        if($options['records']!==null)foreach($plan['actions'] as $action) {
            if(!in_array((int)$action['rr_id'],$options['records'],true))throw new RuntimeException('Plan exceeds the allowed record scope; no DNS writes attempted');
        }
        $sourceHash=$context['source_hash'];
        foreach($plan['actions'] as $action) {
            $store->withMapping($mapping,function(array $fresh,array $zone,array $rows,array $connection)use($app,$store,$settings,$sourceHash,$action,$id):void {
            $liveSettings=settings();
            if(($liveSettings['allow_writes']??false)!==true || ($liveSettings['single_writer_confirmed']??false)!==true)throw new RuntimeException('Global writer was disabled');
            if(empty($fresh['enabled']) || strtoupper($zone['active'])!=='Y')throw new RuntimeException('Zone was disabled; regenerate preview');
            if(DNS::fingerprint([$zone,$rows])!==$sourceHash) throw new RuntimeException('ISPConfig changed; regenerate preview');
            $api=new Cloudflare(vault($settings)->open($connection['token_box']));
            $path='/zones/'.$fresh['cloudflare_zone'].'/dns_records';
            if(isset($action['cf_id'])) {
                $current=$api->request('GET',$path.'/'.$action['cf_id'])['result'];
                if(DNS::fingerprint($current)!==DNS::fingerprint($action['before'])) throw new RuntimeException('Cloudflare changed after preview; retry');
            }
            if($action['op']==='delete') {
                $api->request('DELETE',$path.'/'.$action['cf_id']);
                $store->write('DELETE FROM cloudflare_sync_record WHERE soa_id=? AND rr_id=?',$id,$action['rr_id']);
            } else {
                $data=$action['after'];
                if($action['op']==='create' && in_array($data['type'],['A','AAAA','CNAME'],true) && !array_key_exists('proxied',$data))$data['proxied']=false;
                $response=$api->request($action['op']==='create'?'POST':'PATCH',$path.($action['op']==='update'?'/'.$action['cf_id']:''),$data)['result'];
                $store->write('INSERT INTO cloudflare_sync_record (soa_id,rr_id,cloudflare_id,last_json) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE cloudflare_id=VALUES(cloudflare_id),last_json=VALUES(last_json)',$id,$action['rr_id'],$response['id'],json_encode($response,JSON_THROW_ON_ERROR));
            }
            });
        }
        $app->db->query('UPDATE cloudflare_sync_zone SET last_status=? WHERE soa_id=? AND generation=?','Synchronization completed',$id,$generation);
        echo 'Zone '.$id.": synchronized\n";
    } catch(Throwable $e) {
        // Exceptions deliberately exclude token and provider response contents.
        $app->db->query('UPDATE cloudflare_sync_zone SET pending=1,last_status=? WHERE soa_id=? AND generation=?',substr($e->getMessage(),0,250),$id,$generation);
        fwrite(STDERR,'Zone '.$id.': '.$e->getMessage()."\n");
    }
}
