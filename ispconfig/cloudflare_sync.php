<?php
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once '/usr/local/lib/ispconfig-cloudflare-sync/src/Runtime.php';

use ISPCloudflare\{Connections,DNS};
use function ISPCloudflare\{checkZone,settings,saveMapping};

function cfEscape(mixed $value): string {return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function cfId(mixed $value,bool $zero=false): int {
    if(!is_scalar($value) || !preg_match('/^[0-9]+$/D',(string)$value) || (int)$value<($zero?0:1) || strlen((string)$value)>10)throw new InvalidArgumentException('Invalid identifier');
    return (int)$value;
}
function cfButton(string $action,string $label): void {
    echo '<button type="button" class="btn btn-primary" onclick="document.getElementById(\'cf-action\').value=\''.cfEscape($action).'\'; ISPConfig.submitForm(\'pageForm\',\'dns/cloudflare_sync.php\'); return false;">'.cfEscape($label).'</button> ';
}
try {
    if(empty($_SESSION['s']['user']['userid']) || !empty($_SESSION['s']['user']['mailuser_id']))throw new RuntimeException('Login required');
    $actorId=(int)$_SESSION['s']['user']['userid'];$store=new Connections($app);$store->access->user($actorId);
    $id=cfId($_POST['soa_id']??$_GET['soa_id']??0,true);
    $zone=$id?checkZone($app,$id):null;
    $manageId=cfId($_POST['manage_connection_id']??$_GET['manage_connection_id']??0,true);
    if($manageId)$store->owned($manageId,$actorId);
    $mapping=$zone?$app->db->queryOneRecord('SELECT * FROM cloudflare_sync_zone WHERE soa_id=?',$id):null;
    $connectionId=cfId($_POST['connection_id']??$_GET['connection_id']??$mapping['connection_id']??0,true);
    $message='';
    if($_SERVER['REQUEST_METHOD']==='POST') {
        $expected=$_SESSION['cf_sync_csrf']??'';
        if(!is_string($expected) || strlen($expected)!==64 || !is_string($_POST['csrf']??null) || !hash_equals($expected,$_POST['csrf']))throw new RuntimeException('Invalid form token');
        unset($_SESSION['cf_sync_csrf']);
        $action=(string)($_POST['cf_action']??'');
        if($action==='save_connection') {
            $manageId=$store->save($manageId,$actorId,(string)($_POST['connection_label']??''),trim((string)($_POST['api_token']??'')),isset($_POST['connection_active']),settings());
            $connectionId=$manageId;
            $message='Your connection was saved. Credential replacement or disabling requires affected zone mappings to be authorized again.';
        } else {
            if(!$zone)throw new RuntimeException('Choose an authorized DNS zone first');
            if($action==='bind_zone') {
                $store->bind($connectionId,$id,$actorId,trim((string)($_POST['cloudflare_zone']??'')));
                $message='Your owned connection is explicitly bound to this zone. Save the mapping to request its preview.';
            } elseif(in_array($action,['grant','revoke'],true)) {
                $store->grant($connectionId,$id,$actorId,cfId($_POST['grantee_user']??0),$action==='grant');
                $message='Sharing was updated for this account and zone only. Save a new mapping before synchronization.';
            } elseif($action==='save_mapping') {
                $adopt=[];$lines=preg_split('/\R/',trim((string)($_POST['adopt']??'')));
                if(count($lines)>200)throw new InvalidArgumentException('Too many adoption requests');
                foreach($lines as $line)if(trim($line)!=='') {
                    if(!preg_match('/^(\d+)\s*=\s*([a-f0-9]{32})$/D',trim($line),$m))throw new InvalidArgumentException('Adoption format: ISPConfig record ID=Cloudflare record ID');
                    $adopt[(int)$m[1]]=$m[2];
                }
                if(!is_array($_POST['proxy']??[]))throw new InvalidArgumentException('Invalid proxy preferences');
                if(!is_array($_POST['ttl']??[]))throw new InvalidArgumentException('Invalid TTL preferences');
                saveMapping($app,$zone,$connectionId,isset($_POST['enabled']),$adopt,settings(),$_POST['proxy']??[],$_POST['ttl']??[]);
                $message='Saved. The background preview rechecks account permissions, credential consent and the exact provider zone. Saving does not change Cloudflare DNS.';
            } else throw new InvalidArgumentException('Unknown operation');
        }
        $mapping=$zone?$app->db->queryOneRecord('SELECT * FROM cloudflare_sync_zone WHERE soa_id=?',$id):null;
    }
    $_SESSION['cf_sync_csrf']=bin2hex(random_bytes(32));
    $owned=$store->ownedList($actorId);$manage=null;
    foreach($owned as $row)if((int)$row['id']===$manageId)$manage=$row;
    $zones=$store->access->zones($actorId);
    echo '<div class="panel panel-default"><div class="panel-heading"><h2>Cloudflare DNS Sync</h2></div><div class="panel-body">';
    echo '<p>Supply your own connection or use one explicitly shared with you for a zone. ISPConfig access does not grant access to another account’s Cloudflare token. Preview is the default.</p>';
    if($message!=='')echo '<div class="alert alert-info">'.cfEscape($message).'</div>';
    echo '<input type="hidden" id="cf-action" name="cf_action" value=""><input type="hidden" name="soa_id" value="'.$id.'"><input type="hidden" name="csrf" value="'.cfEscape($_SESSION['cf_sync_csrf']).'">';
    echo '<h3>Your Cloudflare connections</h3><ul>';
    foreach($owned as $row)echo '<li><a href="#" data-load-content="dns/cloudflare_sync.php?soa_id='.$id.'&amp;manage_connection_id='.(int)$row['id'].'">'.cfEscape($row['label']).'</a> '.(empty($row['active'])?'(disabled)':'').'</li>';
    echo '</ul><p><a href="#" data-load-content="dns/cloudflare_sync.php?soa_id='.$id.'">Create a separate connection</a></p>';
    echo '<input type="hidden" name="manage_connection_id" value="'.$manageId.'">';
    echo '<p><label>Connection label <input class="form-control" name="connection_label" maxlength="80" value="'.cfEscape($manage['label']??'').'"></label></p>';
    echo '<p><label>API token <input class="form-control" type="password" name="api_token" autocomplete="new-password" maxlength="4096" value=""></label> '.($manage?'Leave blank to keep this connection’s token. Only its owner may replace it.':'Required for a new connection.').' Saved tokens are never displayed.</p>';
    echo '<p><label><input type="checkbox" name="connection_active" '.(!$manage||!empty($manage['active'])?'checked':'').'> Connection active</label></p>';
    cfButton('save_connection',$manage?'Save your connection':'Create your connection');
    echo '<h3>Choose a DNS zone</h3><ul>';
    foreach($zones as $z)echo '<li><a href="#" data-load-content="dns/cloudflare_sync.php?soa_id='.(int)$z['id'].'">'.cfEscape($z['origin']).'</a></li>';
    echo '</ul>';
    if($zone) {
        echo '<h3>'.cfEscape($zone['origin']).'</h3>';
        $available=$store->available($id,$actorId);$selected=null;
        foreach($available as $row)if($row['id']===$connectionId)$selected=$row;
        if(!$selected)$connectionId=0;
        echo '<p><label>Connection <select class="form-control" name="connection_id" onchange="document.getElementById(\'cf-zone-id\').value=this.options[this.selectedIndex].getAttribute(\'data-zone\')||\'\';"><option value="0">Choose your connection or an explicit share</option>';
        foreach($available as $row)echo '<option value="'.$row['id'].'" data-zone="'.cfEscape($row['cloudflare_zone']).'" '.($row['id']===$connectionId?'selected':'').'>'.cfEscape($row['label']).($row['owned']?' (yours)':' (shared for this zone)').'</option>';
        echo '</select></label></p>';
        echo '<p><label>Cloudflare zone ID <input id="cf-zone-id" class="form-control" name="cloudflare_zone" maxlength="32" value="'.cfEscape($selected['cloudflare_zone']??$mapping['cloudflare_zone']??'').'"></label> Only the connection owner may bind a zone. A delegate cannot change this binding.</p>';
        cfButton('bind_zone','Bind your selected connection to this zone');
        echo '<p>Each binding is explicit. A broad token never expands your ISPConfig permissions. This extension does not create Cloudflare zones or change registrar nameservers.</p>';
        $mappingUsable=false;
        if($mapping && (int)$mapping['connection_id']>0) {
            try {$store->authorize((int)$mapping['connection_id'],$id,$actorId,$mapping);$mappingUsable=true;}
            catch(RuntimeException) {}
        }
        if($mapping && !$mappingUsable)echo '<div class="alert alert-warning">The previous mapping needs explicit credential authorization. Rebind an owned connection or obtain a zone-specific share; old per-zone tokens are not inherited.</div>';
        echo '<p><label>Adopt exact existing records (optional)<textarea class="form-control" name="adopt" placeholder="ISPConfig record ID=Cloudflare record ID"></textarea></label> Exact adoption changes local ownership only. Unmanaged provider records remain untouched.</p>';
        $proxy=[];
        if($mappingUsable)foreach(($app->db->queryAllRecords('SELECT rr_id,proxied FROM cloudflare_sync_proxy WHERE soa_id=?',$id)?:[]) as $p)$proxy[(int)$p['rr_id']]=(bool)$p['proxied'];
        $ttlAuto=[];
        if($mappingUsable)foreach(($app->db->queryAllRecords('SELECT rr_id FROM cloudflare_sync_ttl WHERE soa_id=?',$id)?:[]) as $p)$ttlAuto[(int)$p['rr_id']]=true;
        $records=$app->db->queryAllRecords("SELECT * FROM dns_rr WHERE zone=? AND active='Y' ORDER BY name,id",$id)?:[];
        echo '<h4>Record settings</h4><p>Keep mail-server names DNS-only. Only A, AAAA and CNAME records support proxying. Choose Cloudflare Auto TTL explicitly to preserve its automatic TTL when adopting records; otherwise the ISPConfig TTL is used. Proxied records always require Auto TTL.</p><table class="table"><thead><tr><th>Record</th><th>Type</th><th>Proxy status</th><th>Cloudflare TTL</th></tr></thead><tbody>';
        foreach($records as $record) {
            if(DNS::desired($record,$zone['origin'])===null)continue;
            $rrId=(int)$record['id'];$choice=array_key_exists($rrId,$proxy)?($proxy[$rrId]?'on':'off'):'keep';
            echo '<tr><td>'.cfEscape($record['name']).'</td><td>'.cfEscape($record['type']).'</td><td>';
            if(in_array($record['type'],['A','AAAA','CNAME'],true)) {
                echo '<select class="form-control" name="proxy['.$rrId.']">';
                foreach(['keep'=>'Keep existing / default DNS-only','on'=>'Proxied (orange cloud)','off'=>'DNS-only (grey cloud)'] as $value=>$label)echo '<option value="'.$value.'" '.($choice===$value?'selected':'').'>'.cfEscape($label).'</option>';
                echo '</select>';
            } else echo 'DNS-only';
            echo '</td><td><select class="form-control" name="ttl['.$rrId.']"><option value="native" '.(empty($ttlAuto[$rrId])?'selected':'').'>ISPConfig ('.(int)$record['ttl'].' seconds)</option><option value="auto" '.(!empty($ttlAuto[$rrId])?'selected':'').'>Cloudflare Auto</option></select></td></tr>';
        }
        echo '</tbody></table><p><label><input type="checkbox" name="enabled" '.($mappingUsable&&!empty($mapping['enabled'])?'checked':'').'> Allow synchronization after the administrator enables the global writer</label></p>';
        cfButton('save_mapping','Save zone mapping and request preview');
        echo '<p>Status: '.cfEscape($mappingUsable?($mapping['last_status']??'Not configured'):'Not authorized').'</p>';
        if($mappingUsable&&!empty($mapping['plan_json']))echo '<pre>'.cfEscape(json_encode(json_decode($mapping['plan_json'],true),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)).'</pre>';
        if($selected && $selected['owned'] && $store->access->mayDelegate($actorId)) {
            echo '<h4>Explicit sharing for this zone</h4><p>Administrators and resellers may grant their owned connection to eligible subordinate accounts. There is no automatic inheritance or onward sharing.</p><select class="form-control" name="grantee_user"><option value="0">Choose an eligible account or an existing grant</option>';
            $targets=[];foreach($store->grantTargets($connectionId,$id,$actorId) as $u)$targets[(int)$u['userid']]=$u['username'];
            $grants=$store->grants($connectionId,$id,$actorId);
            foreach($grants as $g)$targets[(int)$g['grantee_user']]=$g['username']??('Account '.(int)$g['grantee_user']);
            foreach($targets as $userId=>$username)echo '<option value="'.$userId.'">'.cfEscape($username).' (#'.$userId.')</option>';
            echo '</select><p>';
            cfButton('grant','Grant use for this zone');cfButton('revoke','Revoke use for this zone');
            echo '</p><p>Current grants: '.cfEscape(implode(', ',array_map(fn($g)=>(string)($g['username']??('#'.$g['grantee_user'])),$grants))?:'None').'</p>';
        }
    }
    echo '</div></div>';
} catch(Throwable $e) {
    $forbidden=in_array($e->getMessage(),['Login required','Active DNS account required','Zone unavailable or permission denied','Owned connection unavailable','Invalid form token'],true);
    http_response_code($forbidden?403:200);
    echo '<div class="alert alert-danger">'.cfEscape($e->getMessage()).'</div><p><a href="#" data-load-content="dns/cloudflare_sync.php">Back to Cloudflare settings</a></p>';
}
