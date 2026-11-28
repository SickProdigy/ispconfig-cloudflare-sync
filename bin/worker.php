<?php
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
use ISPCloudflare\{Cloudflare,DNS,Planner};
use function ISPCloudflare\{settings,vault,source};
if(PHP_SAPI!=='cli' || !function_exists('posix_geteuid') || posix_geteuid()!==0) { fwrite(STDERR,"Run this worker as root from CLI\n"); exit(1); }
require_once dirname(__DIR__).'/src/Runtime.php';
require_once '/usr/local/ispconfig/server/lib/config.inc.php';
require_once '/usr/local/ispconfig/server/lib/app.inc.php';
$settings=settings();$apply=in_array('--apply',$argv,true);
if($apply && (($settings['allow_writes']??false)!==true || ($settings['single_writer_confirmed']??false)!==true || !in_array('--confirm-single-writer',$argv,true))) throw new RuntimeException('Global writer and single-writer acknowledgement required');
$lock=fopen('/var/lib/ispconfig-cloudflare-sync/worker.lock','c');
if(!$lock || !flock($lock,LOCK_EX|LOCK_NB)) exit(0);
$pending=in_array('--pending',$argv,true)?' WHERE pending=1':'';
$mappings=$app->db->queryAllRecords('SELECT * FROM cloudflare_sync_zone'.$pending.' ORDER BY soa_id LIMIT 100') ?: [];
foreach($mappings as $mapping) {
    $id=(int)$mapping['soa_id'];$generation=(int)$mapping['generation'];
    try {
        [$zone,$rows]=source($app,$id,(int)$mapping['bound_group']);
        $origin=DNS::domain($zone['origin']);
        $api=new Cloudflare(vault($settings)->open($mapping['token_box']));
        $snapshot=$api->snapshot($mapping['cloudflare_zone']);
        if(DNS::domain($snapshot['zone']['name'])!==$origin) throw new RuntimeException('Cloudflare zone name does not match ISPConfig zone');
        $byId=[];foreach($snapshot['records'] as $r)$byId[$r['id']]=$r;
        $byRR=[];foreach($rows as $r)$byRR[(int)$r['id']]=$r;
        $adopt=json_decode($mapping['adopt_json']?:'[]',true,512,JSON_THROW_ON_ERROR);
        $validated=[];
        foreach($adopt as $rrId=>$cfId) {
            if(!isset($byRR[$rrId],$byId[$cfId])) throw new RuntimeException('Adoption record is outside the mapped zone or no longer exists');
            $want=DNS::desired($byRR[$rrId],$zone['origin']);$current=$byId[$cfId];
            if(!$want) throw new RuntimeException('Cannot adopt an inactive or provider-owned record');
            if(!empty($current['proxied']))$want['ttl']=1;
            if(DNS::shape($want)!==DNS::shape($current)) throw new RuntimeException('Adoption requires exact record content and TTL; review existing differences first');
            $validated[]=[(int)$rrId,$cfId,json_encode($current,JSON_THROW_ON_ERROR)];
        }
        foreach($validated as [$rrId,$cfId,$last]) $app->db->query('INSERT INTO cloudflare_sync_record (soa_id,rr_id,cloudflare_id,last_json) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE cloudflare_id=VALUES(cloudflare_id),last_json=VALUES(last_json)',$id,$rrId,$cfId,$last);
        $managed=[];foreach(($app->db->queryAllRecords('SELECT * FROM cloudflare_sync_record WHERE soa_id=?',$id)?:[]) as $r)$managed[(int)$r['rr_id']]=$r;
        $proxy=[];foreach(($app->db->queryAllRecords('SELECT rr_id,proxied FROM cloudflare_sync_proxy WHERE soa_id=?',$id)?:[]) as $p)$proxy[(int)$p['rr_id']]=(bool)$p['proxied'];
        $plan=Planner::build($zone['origin'],$rows,$snapshot['records'],$managed,$proxy);
        $app->db->query('UPDATE cloudflare_sync_zone SET plan_json=?,adopt_json=NULL,last_status=?,pending=0 WHERE soa_id=? AND generation=?',json_encode($plan,JSON_THROW_ON_ERROR),$plan['errors']?'Preview blocked; review conflicts':'Preview ready',$id,$generation);
        if(!$apply || empty($mapping['enabled'])) { echo 'Zone '.$id.": preview saved\n";continue; }
        if(strtoupper($zone['active'])!=='Y') throw new RuntimeException('ISPConfig zone inactive; preview only');
        if($plan['errors']) throw new RuntimeException('Preview contains conflicts; no DNS writes attempted');
        $sourceHash=DNS::fingerprint([$zone,$rows]);
        foreach($plan['actions'] as $action) {
            $fresh=$app->db->queryOneRecord('SELECT generation FROM cloudflare_sync_zone WHERE soa_id=?',$id);
            if((int)$fresh['generation']!==$generation || DNS::fingerprint(source($app,$id,(int)$mapping['bound_group']))!==$sourceHash) throw new RuntimeException('ISPConfig changed; regenerate preview');
            $path='/zones/'.$mapping['cloudflare_zone'].'/dns_records';
            if(isset($action['cf_id'])) {
                $current=$api->request('GET',$path.'/'.$action['cf_id'])['result'];
                if(DNS::fingerprint($current)!==DNS::fingerprint($action['before'])) throw new RuntimeException('Cloudflare changed after preview; retry');
            }
            if($action['op']==='delete') {
                $api->request('DELETE',$path.'/'.$action['cf_id']);
                $app->db->query('DELETE FROM cloudflare_sync_record WHERE soa_id=? AND rr_id=?',$id,$action['rr_id']);
            } else {
                $data=$action['after'];
                if($action['op']==='create' && in_array($data['type'],['A','AAAA','CNAME'],true) && !array_key_exists('proxied',$data))$data['proxied']=false;
                $response=$api->request($action['op']==='create'?'POST':'PATCH',$path.($action['op']==='update'?'/'.$action['cf_id']:''),$data)['result'];
                $app->db->query('INSERT INTO cloudflare_sync_record (soa_id,rr_id,cloudflare_id,last_json) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE cloudflare_id=VALUES(cloudflare_id),last_json=VALUES(last_json)',$id,$action['rr_id'],$response['id'],json_encode($response,JSON_THROW_ON_ERROR));
            }
        }
        $app->db->query('UPDATE cloudflare_sync_zone SET last_status=? WHERE soa_id=? AND generation=?','Synchronization completed',$id,$generation);
        echo 'Zone '.$id.": synchronized\n";
    } catch(Throwable $e) {
        // Exceptions deliberately exclude token and provider response contents.
        $app->db->query('UPDATE cloudflare_sync_zone SET pending=1,last_status=? WHERE soa_id=? AND generation=?',substr($e->getMessage(),0,250),$id,$generation);
        fwrite(STDERR,'Zone '.$id.': '.$e->getMessage()."\n");
    }
}
