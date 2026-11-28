<?php
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';
require_once '/usr/local/lib/ispconfig-cloudflare-sync/src/Runtime.php';

use function ISPCloudflare\{checkZone,settings,saveMapping};

function cfEscape(mixed $value): string { return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
try {
    if(empty($_SESSION['s']['user']['userid']) || !empty($_SESSION['s']['user']['mailuser_id'])) throw new RuntimeException('Login required');
    $app->auth->check_module_permissions('dns');
    $app->uses('tform');
    $auth=$app->tform->getAuthSQL('u','dns_soa');
    $zones=$app->db->queryAllRecords('SELECT id,origin FROM dns_soa WHERE ('.$auth.') ORDER BY origin') ?: [];
    $id=(int)($_POST['soa_id']??$_GET['soa_id']??0);
    $zone=$id?checkZone($app,$id):null;
    $message='';
    if($_SERVER['REQUEST_METHOD']==='POST') {
        if(!$zone || !is_string($_POST['csrf']??null) || !hash_equals($_SESSION['cf_sync_csrf']??'',$_POST['csrf'])) throw new RuntimeException('Invalid form token');
        unset($_SESSION['cf_sync_csrf']);
        $adopt=[];$lines=preg_split('/\R/',trim((string)($_POST['adopt']??'')));
        if(count($lines)>200) throw new RuntimeException('Too many adoption requests');
        foreach($lines as $line) if(trim($line)!=='') {
            if(!preg_match('/^(\d+)\s*=\s*([a-f0-9]{32})$/D',trim($line),$m)) throw new RuntimeException('Adoption format: ISPConfig record ID=Cloudflare record ID');
            $adopt[(int)$m[1]]=$m[2];
        }
        if(!is_array($_POST['proxy']??[]))throw new InvalidArgumentException('Invalid proxy preferences');
        saveMapping($app,$zone,trim((string)($_POST['cloudflare_zone']??'')),trim((string)($_POST['api_token']??'')),isset($_POST['enabled']),$adopt,settings(),$_POST['proxy']??[]);
        $message='Saved. A background preview will verify credentials and zone ownership. No DNS records changed by saving.';
    }
    $_SESSION['cf_sync_csrf']=bin2hex(random_bytes(32));
    $mapping=$zone?$app->db->queryOneRecord('SELECT cloudflare_zone,enabled,last_status,plan_json,bound_group FROM cloudflare_sync_zone WHERE soa_id = ?',$id):null;
    if($mapping && (int)$mapping['bound_group']!==(int)$zone['sys_groupid']) $mapping=null;
    echo '<div class="panel panel-default"><div class="panel-heading"><h2>Cloudflare DNS Sync</h2></div><div class="panel-body">';
    echo '<p>Preview is the default. Each mapping needs a Cloudflare token restricted to this zone. Provider records remain unmanaged until explicitly adopted.</p>';
    echo '<p>'.cfEscape($message).'</p><p>Choose a zone:</p><ul>';
    foreach($zones as $z) echo '<li><a href="#" data-load-content="dns/cloudflare_sync.php?soa_id='.(int)$z['id'].'">'.cfEscape($z['origin']).'</a></li>';
    echo '</ul>';
    if($zone) {
        echo '<h3>'.cfEscape($zone['origin']).'</h3>';
        echo '<input type="hidden" name="soa_id" value="'.$id.'"><input type="hidden" name="csrf" value="'.cfEscape($_SESSION['cf_sync_csrf']).'">';
        echo '<p><label>Cloudflare zone ID <input class="form-control" name="cloudflare_zone" maxlength="32" required value="'.cfEscape($mapping['cloudflare_zone']??'').'"></label></p>';
        echo '<p><label>API token <input class="form-control" type="password" name="api_token" autocomplete="new-password" maxlength="4096" value=""></label> Leave blank to keep this zone’s saved token. Tokens are never displayed.</p>';
        echo '<p><label>Adopt exact existing records (optional)<textarea class="form-control" name="adopt" placeholder="ISPConfig record ID=Cloudflare record ID"></textarea></label> Adoption is checked against this zone’s current records. It changes local ownership only.</p>';
        $proxy=[];
        if($mapping)foreach(($app->db->queryAllRecords('SELECT rr_id,proxied FROM cloudflare_sync_proxy WHERE soa_id=?',$id)?:[]) as $p)$proxy[(int)$p['rr_id']]=(bool)$p['proxied'];
        $records=$app->db->queryAllRecords("SELECT id,name,type FROM dns_rr WHERE zone=? AND active='Y' AND type IN ('A','AAAA','CNAME') ORDER BY name,id",$id)?:[];
        echo '<h4>Proxy status per record</h4><p>Choose which web records use Cloudflare. Keep mail-server hostnames DNS-only. MX, TXT and other unsupported types cannot be proxied here. Existing records must be adopted before these choices can be applied.</p><table class="table"><thead><tr><th>Record</th><th>Type</th><th>Proxy status</th></tr></thead><tbody>';
        foreach($records as $record) {
            $rrId=(int)$record['id'];$choice=array_key_exists($rrId,$proxy)?($proxy[$rrId]?'on':'off'):'keep';
            echo '<tr><td>'.cfEscape($record['name']).'</td><td>'.cfEscape($record['type']).'</td><td><select class="form-control" name="proxy['.$rrId.']">';
            foreach(['keep'=>'Keep existing / default DNS-only','on'=>'Proxied (orange cloud)','off'=>'DNS-only (grey cloud)'] as $value=>$label)echo '<option value="'.$value.'" '.($choice===$value?'selected':'').'>'.cfEscape($label).'</option>';
            echo '</select></td></tr>';
        }
        echo '</tbody></table>';
        echo '<p><label><input type="checkbox" name="enabled" '.(!empty($mapping['enabled'])?'checked':'').'> Allow this zone to sync after the administrator enables the global writer</label></p>';
        echo '<button type="button" class="btn btn-primary" onclick="ISPConfig.submitForm(\'pageForm\',\'dns/cloudflare_sync.php\'); return false;">Save and request preview</button>';
        echo '<p>Status: '.cfEscape($mapping['last_status']??'Not configured').'</p>';
        if(!empty($mapping['plan_json'])) echo '<pre>'.cfEscape(json_encode(json_decode($mapping['plan_json'],true),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)).'</pre>';
    }
    echo '</div></div>';
} catch(Throwable $e) {
    $forbidden=in_array($e->getMessage(),['Login required','Zone unavailable or permission denied','Invalid form token'],true);
    http_response_code($forbidden?403:200);
    echo '<div class="alert alert-danger">'.cfEscape($e->getMessage()).'</div><p><a href="#" data-load-content="dns/cloudflare_sync.php">Back to zone settings</a></p>';
}
