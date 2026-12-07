<?php
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
require dirname(__DIR__).'/src/Sync.php';
use ISPCloudflare\{DNS,Planner,Vault,Cloudflare};
$count=0;
function check(bool $ok,string $name): void { global $count;if(!$ok)throw new RuntimeException('FAILED: '.$name);$count++; }
function rejects(callable $fn,string $name): void {try{$fn();}catch(Throwable $e){check(true,$name);return;}check(false,$name);}
function rr(array $override=[]): array { return array_replace(['id'=>1,'active'=>'Y','type'=>'A','name'=>'www','data'=>'192.0.2.1','ttl'=>300,'aux'=>0],$override); }
function remote(array $override=[]): array { return array_replace(['id'=>str_repeat('b',32),'type'=>'A','name'=>'www.example.com','content'=>'192.0.2.1','ttl'=>300,'proxied'=>false,'comment'=>'keep this'], $override); }
$a=DNS::desired(rr(),'example.com.');check($a['name']==='www.example.com','relative owner');
check(DNS::desired(rr(['name'=>'@']),'example.com')['name']==='example.com','apex');
check(DNS::desired(rr(['name'=>'www.example.com.']),'example.com')['name']==='www.example.com','absolute owner');
rejects(fn()=>DNS::desired(rr(['name'=>'other.invalid.']),'example.com'),'outside zone');
rejects(fn()=>DNS::desired(rr(['type'=>'A','data'=>'x']),'example.com'),'invalid address');
rejects(fn()=>DNS::desired(rr(['ttl'=>2]),'example.com'),'invalid TTL');
check(DNS::desired(rr(['active'=>'N']),'example.com')===null,'inactive record');
check(DNS::desired(rr(['type'=>'NS','name'=>'@','data'=>'ns.example.net.']),'example.com')===null,'provider delegation');
check(DNS::txt('"v=DKIM1; " "p=abc"')==='v=DKIM1; p=abc','chunked TXT');
check(DNS::txt('"a\\032b"')==='a b','decimal TXT escape');
check(DNS::desired(rr(['type'=>'TXT','data'=>' trailing ']),'example.com')['content']===' trailing ','TXT whitespace');
rejects(fn()=>DNS::txt('"broken'),'invalid quoted TXT');
check(DNS::desired(rr(['type'=>'AAAA','data'=>'2001:db8:0:0::1']),'example.com')['content']==='2001:db8::1','IPv6 normalized');
check(DNS::desired(rr(['type'=>'MX','name'=>'@','data'=>'.','aux'=>0]),'example.com')['content']==='.', 'null MX');
check(DNS::desired(rr(['type'=>'SRV','name'=>'_sip._tcp','data'=>'10 5060 sip.example.net.','aux'=>5]),'example.com')['data']['port']===5060,'SRV mapping');
check(DNS::desired(rr(['type'=>'CAA','name'=>'@','data'=>'0 issue "letsencrypt.org"']),'example.com')['data']['tag']==='issue','CAA mapping');
rejects(fn()=>DNS::desired(rr(['type'=>'SRV','data'=>'1 99999 example.net.']),'example.com'),'SRV range');
$plan=Planner::build('example.com',[rr()],[],[]);check(count($plan['actions'])===1 && !$plan['errors'],'create');
$r=remote();$own=[1=>['cloudflare_id'=>$r['id'],'last_json'=>json_encode($r)]];
check(!Planner::build('example.com',[rr()],[$r],$own)['actions'],'idempotent');
$p=Planner::build('example.com',[rr(['data'=>'192.0.2.2'])],[$r],$own);check($p['actions'][0]['op']==='update','managed update');
check(!array_key_exists('comment',$p['actions'][0]['after']),'PATCH preserves unrelated settings');
$p=Planner::build('example.com',[rr()],[$r],[]);check($p['errors'] && !$p['actions'],'unmanaged not adopted');
check($p['adoption_candidates'][0]['exact_match'] && $p['adoption_candidates'][0]['cf_id']===$r['id'],'preview exposes exact adoption IDs without adopting');
$auto=remote(['ttl'=>1]);$autoOwn=[1=>['cloudflare_id'=>$auto['id'],'last_json'=>json_encode($auto)]];
$p=Planner::build('example.com',[rr()],[$auto],[],[],[1=>true]);check($p['adoption_candidates'][0]['exact_match'],'explicit Auto TTL makes adoption exact without changing native TTL');
check(!Planner::build('example.com',[rr()],[$auto],$autoOwn,[],[1=>true])['actions'],'explicit Auto TTL preserves provider setting');
$p=Planner::build('example.com',[rr()],[$auto],[]);check(!$p['adoption_candidates'][0]['exact_match'],'Auto TTL is never inferred from native 300');
$p=Planner::build('example.com',[rr()],[$auto],$autoOwn);check($p['actions'][0]['after']['ttl']===300,'native TTL choice explicitly restores native value');
$p=Planner::build('example.com',[rr(['type'=>'TXT','data'=>'proof'])],[],[],[],[1=>true]);check($p['actions'][0]['after']['ttl']===1,'Auto TTL supports DNS-only TXT records');
$p=Planner::build('example.com',[],[$r],[]);check(!$p['actions'],'unmanaged never deleted');
$p=Planner::build('example.com',[],[$r],$own);check($p['actions'][0]['op']==='delete','delete tracked only');
$p=Planner::build('example.com',[rr()], [remote(['content'=>'192.0.2.9'])],$own);check($p['errors'] && !$p['actions'],'drift blocks update');
$p=Planner::build('example.com',[], [remote(['content'=>'192.0.2.9'])],$own);check($p['errors'] && !$p['actions'],'drift blocks deletion');
$proxied=remote(['proxied'=>true,'ttl'=>1]);$o=[1=>['cloudflare_id'=>$proxied['id'],'last_json'=>json_encode($proxied)]];
check(!Planner::build('example.com',[rr()],[$proxied],$o)['actions'],'preserve proxy TTL');
$p=Planner::build('example.com',[rr()],[$r],$own,[1=>true]);check($p['actions'][0]['after']['proxied'] && $p['actions'][0]['after']['ttl']===1,'enable proxy uses automatic TTL');
$p=Planner::build('example.com',[rr()],[$proxied],$o,[1=>false]);check(!$p['actions'][0]['after']['proxied'] && $p['actions'][0]['after']['ttl']===300,'disable proxy restores source TTL');
check(!Planner::build('example.com',[rr()],[$proxied],$o,[1=>true])['actions'],'matching explicit proxy is idempotent');
$p=Planner::build('example.com',[rr()],[],[],[1=>true]);check($p['actions'][0]['after']['proxied'],'new record can opt into proxy');
$p=Planner::build('example.com',[rr(['type'=>'MX','data'=>'mail.example.net.'])],[],[],[1=>true]);check($p['errors'] && !$p['actions'],'MX proxy rejected');
$p=Planner::build('example.com',[rr(['type'=>'CNAME','data'=>'target.example.net.'])],[$r],[]);check((bool)$p['errors'],'CNAME conflict');
$cname=remote(['type'=>'CNAME','content'=>'target.example.net']);$ownCname=[1=>['cloudflare_id'=>$cname['id'],'last_json'=>json_encode($cname)]];
$p=Planner::build('example.com',[rr(['id'=>2])],[$cname],$ownCname);check(!$p['errors'] && array_column($p['actions'],'op')===['delete','create'],'managed CNAME replacement deletes before create');
check(DNS::fingerprint(['z'=>1,'a'=>['x'=>2,'b'=>1]])===DNS::fingerprint(['a'=>['b'=>1,'x'=>2],'z'=>1]),'fingerprint key ordering');
$vault=new Vault(random_bytes(32));$box=$vault->seal('synthetic-test-token');check($vault->open($box)==='synthetic-test-token','encrypted token roundtrip');
rejects(fn()=>(new Vault(random_bytes(32)))->open($box),'wrong key rejected');
check(!str_contains($box,'synthetic-test-token'),'no plaintext in stored token');
$calls=[];$api=new Cloudflare('synthetic',function($method,$path,$data)use(&$calls){$calls[]=[$method,$path];if(!str_contains($path,'dns_records'))return ['result'=>['name'=>'example.com']];$page=str_ends_with($path,'page=1')?1:2;return ['result'=>[['id'=>(string)$page]],'result_info'=>['total_pages'=>2]];});
$s=$api->snapshot(str_repeat('a',32));check(count($s['records'])===2,'pagination');check(array_unique(array_column($calls,0))===['GET'],'snapshot reads only');
$calls=[];rejects(fn()=>$api->snapshot(str_repeat('a',32),'foreign.invalid'),'provider domain mismatch rejected');
check(count($calls)===1 && !str_contains($calls[0][1],'dns_records'),'mismatched provider records never enumerated');
rejects(fn()=>$api->request('GET','https://example.invalid/'),'arbitrary URL rejected');
require dirname(__DIR__).'/ispconfig/cloudflare_sync_plugin.inc.php';
class FakeDB { public array $calls=[];public function query(...$args){$this->calls[]=$args;} }
class FakeEvents { public array $events=[];public function registerEvent(...$args){$this->events[]=$args;} }
$app=(object)['db'=>new FakeDB,'plugins'=>new FakeEvents];$hook=new cloudflare_sync_plugin;$hook->onLoad();
check(count($app->plugins->events)===6,'six DNS change hooks');
$hook->queue('dns_rr_delete',['old'=>['zone'=>7],'new'=>[]]);check(end($app->db->calls)[2]===7,'delete queues original zone');
$hook->queue('dns_rr_update',['old'=>['zone'=>7],'new'=>['zone'=>8]]);check(end($app->db->calls)[2]===8,'update queues current zone');
check($app->db->calls[count($app->db->calls)-2][2]===7,'move also queues previous zone');
$hook->queue('dns_soa_update',['old'=>[],'new'=>['id'=>9]]);check(end($app->db->calls)[2]===9,'SOA queues zone ID');
check(!$hook->onInstall(),'no automatic hook enablement');
require dirname(__DIR__).'/src/Installation.php';
$old="// ispconfig-cloudflare-sync menu\n\$module['nav'][] = array('title'=>'Cloudflare','open'=>1,'items'=>array(array('title'=>'DNS Sync','target'=>'content','link'=>'dns/cloudflare_sync.php','html_id'=>'cloudflare_sync')));";
$core="<?php\n// unrelated owner setting\n";
check(\ISPCloudflare\Installation::migrateMenu($core.$old."\n// later change\n")===$core."\n// later change\n",'migration preserves unrelated core content');
check(\ISPCloudflare\Installation::migrateMenu($core)===$core,'fresh install does not patch core menu');
rejects(fn()=>\ISPCloudflare\Installation::migrateMenu($core.'// ispconfig-cloudflare-sync menu changed'),'modified legacy menu requires review');
$module=['nav'=>[]];require dirname(__DIR__).'/ispconfig/cloudflare_sync.menu.php';
check(count($module['nav'])===1 && $module['nav'][0]['items'][0]['link']==='dns/cloudflare_sync.php','native menu fragment registers one item');
$fixture=tempnam(sys_get_temp_dir(),'cf-remove-');file_put_contents($fixture,'extension fixture');$hash=hash_file('sha256',$fixture);
check(\ISPCloudflare\Installation::removalPlan([$fixture=>$hash],[$fixture])===[$fixture],'uninstall inventories exact owned file');
check(file_exists($fixture),'uninstall planning does not remove files');
rejects(fn()=>\ISPCloudflare\Installation::removalPlan([$fixture=>$hash],[]),'uninstall rejects unrecognized path');
file_put_contents($fixture,'owner modification');rejects(fn()=>\ISPCloudflare\Installation::removalPlan([$fixture=>$hash],[$fixture]),'uninstall preserves modified file');unlink($fixture);
check(\ISPCloudflare\Installation::removalPlan([$fixture=>$hash],[$fixture])===[],'already missing owned file is safe');
echo $count." assertions passed\n";
