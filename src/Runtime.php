<?php
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace ISPCloudflare;
require_once __DIR__.'/Sync.php';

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
function checkZone($app, int $id): array {
    if(empty($_SESSION['s']['user']['userid']) || !in_array($_SESSION['s']['user']['typ']??'', ['admin','user'],true) || !empty($_SESSION['s']['user']['mailuser_id'])) throw new \RuntimeException('Login required');
    $app->auth->check_module_permissions('dns');
    $app->uses('tform');
    $sql=$app->tform->getAuthSQL('u','dns_soa');
    $zone=$app->db->queryOneRecord('SELECT * FROM dns_soa WHERE id = ? AND ('.$sql.')',$id);
    if(!$zone) throw new \RuntimeException('Zone unavailable or permission denied');
    return $zone;
}
function source($app, int $id, int $group): array {
    $zone=$app->db->queryOneRecord('SELECT * FROM dns_soa WHERE id = ?', $id);
    if(!$zone || (int)$zone['sys_groupid']!==$group) throw new \RuntimeException('Zone deleted or ownership changed; reconfigure mapping');
    $rows=$app->db->queryAllRecords('SELECT * FROM dns_rr WHERE zone = ? ORDER BY id',$id) ?: [];
    return [$zone,$rows];
}
function saveMapping($app, array $zone, string $cfZone, string $token, bool $enabled, array $adopt, array $settings, array $proxy=[]): void {
    if(!preg_match('/^[a-f0-9]{32}$/D',$cfZone)) throw new \InvalidArgumentException('Invalid Cloudflare zone ID');
    $old=$app->db->queryOneRecord('SELECT * FROM cloudflare_sync_zone WHERE soa_id = ?', $zone['id']);
    if($old && $old['cloudflare_zone']!==$cfZone) throw new \RuntimeException('Disconnect the old mapping before changing Cloudflare zones (administrator review required)');
    // When ownership changes, a new credential is mandatory; never inherit another tenant's token.
    $sameOwner=$old && (int)$old['bound_group']===(int)$zone['sys_groupid'];
    $box=$token!==''?vault($settings)->seal($token):($sameOwner?$old['token_box']:'');
    if($box==='') throw new \InvalidArgumentException('Supply a zone-scoped API token');
    $preferences=[];
    foreach($proxy as $rrId=>$choice) {
        if(!ctype_digit((string)$rrId) || !in_array($choice,['keep','on','off'],true))throw new \InvalidArgumentException('Invalid proxy preference');
        $record=$app->db->queryOneRecord("SELECT id FROM dns_rr WHERE id=? AND zone=? AND active='Y' AND type IN ('A','AAAA','CNAME')",(int)$rrId,$zone['id']);
        if(!$record)throw new \InvalidArgumentException('Proxy record unavailable in this zone');
        if($choice!=='keep')$preferences[(int)$rrId]=(int)($choice==='on');
    }
    $app->db->query('START TRANSACTION');
    try {
    $app->db->query('INSERT INTO cloudflare_sync_zone (soa_id,cloudflare_zone,token_box,bound_group,editor_user,enabled,adopt_json) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE token_box=VALUES(token_box),bound_group=VALUES(bound_group),editor_user=VALUES(editor_user),enabled=VALUES(enabled),adopt_json=VALUES(adopt_json),generation=generation+1,pending=1,plan_json=NULL,last_status=?',
        $zone['id'],$cfZone,$box,$zone['sys_groupid'],(int)$_SESSION['s']['user']['userid'],(int)$enabled,json_encode($adopt,JSON_THROW_ON_ERROR),'Queued for preview');
    $app->db->query('DELETE FROM cloudflare_sync_proxy WHERE soa_id=?',$zone['id']);
    foreach($preferences as $rrId=>$proxied)$app->db->query('INSERT INTO cloudflare_sync_proxy (soa_id,rr_id,proxied) VALUES (?,?,?)',$zone['id'],$rrId,$proxied);
    $app->db->query('COMMIT');
    } catch(\Throwable $e) { $app->db->query('ROLLBACK');throw $e; }
}
