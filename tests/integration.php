<?php
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
if(PHP_SAPI!=='cli' || !function_exists('posix_geteuid') || posix_geteuid()!==0)throw new RuntimeException('Native integration tests require root PHP CLI on an ISPConfig server');
umask(0077);
require dirname(__DIR__).'/src/Runtime.php';
require dirname(__DIR__).'/src/Installation.php';
require '/usr/local/ispconfig/interface/lib/config.inc.php';
require_once '/usr/local/ispconfig/interface/lib/classes/db_mysql.inc.php';
use ISPCloudflare\{Connections,NativeAccess,Installation};
use function ISPCloudflare\{saveMapping,vault};
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$database='ispcloudflare_test_'.bin2hex(random_bytes(5));
if(!preg_match('/^ispcloudflare_test_[a-f0-9]{10}$/D',$database))throw new RuntimeException('Unsafe scratch database');
$sql=new mysqli('localhost','root','');
$sql->query('CREATE DATABASE '.$database);$sql->select_db($database);
final class TestDatabase extends db {
    public function query($sQuery='') {
        $result=parent::query(...func_get_args());
        if($result===false)throw new mysqli_sql_exception('Native integration SQL failed');
        return $result;
    }
}
final class TestApplication {
    public object $db;
    public object $getconf;
    public object $ini_parser;
    public function uses(string $names):void {
        foreach(explode(',',$names) as $name) {
            if(!in_array($name,['getconf','ini_parser'],true))throw new RuntimeException('Unexpected native test dependency');
            if(!isset($this->$name)){require_once '/usr/local/ispconfig/interface/lib/classes/'.$name.'.inc.php';$this->$name=new $name();}
        }
    }
    public function log(mixed ...$arguments):void {}
}
$conf['db_host']='localhost';$conf['db_user']='root';$conf['db_password']='';$conf['db_database']=$database;$conf['db_port']=3306;$conf['db_charset']='utf8mb4';$conf['db_client_flags']=0;
$app=new TestApplication();$app->db=new TestDatabase('localhost','root','',$database,3306,0);
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$store=new Connections($app);$count=0;$providerOperations=0;
function ok(bool $value,string $name):void {global $count;if(!$value)throw new RuntimeException('FAILED '.$name);$count++;}
function deny(callable $call,string $name):void {try{$call();}catch(RuntimeException|InvalidArgumentException $e){if($e instanceof mysqli_sql_exception)throw $e;ok(true,$name);return;}ok(false,$name);}
$groups=chr(96).'groups'.chr(96);
$sql->query('CREATE TABLE sys_user (userid int PRIMARY KEY,username varchar(80),typ varchar(20),active tinyint,modules varchar(100),'.$groups.' varchar(100),client_id int)');
$sql->query('CREATE TABLE client (client_id int PRIMARY KEY,parent_client_id int,limit_client int)');
$sql->query('CREATE TABLE dns_soa (id int PRIMARY KEY,origin varchar(255),sys_userid int,sys_groupid int,sys_perm_user varchar(8),sys_perm_group varchar(8),sys_perm_other varchar(8),active char(1))');
$sql->query('CREATE TABLE dns_rr (id int PRIMARY KEY,zone int,name varchar(255),type varchar(10),data text,ttl int,aux int,active char(1),KEY zone (zone))');
foreach([[1,'admin','admin',1,'dns','1',0],[2,'admin2','admin',1,'dns','1',0],[10,'reseller','user',1,'dns','10,20,30',10],[20,'client20','user',1,'dns','20',20],[30,'foreign','user',1,'dns','30',30]] as $u)$app->db->query('INSERT INTO sys_user VALUES (?,?,?,?,?,?,?)',...$u);
foreach([[10,0,5],[20,10,0],[30,0,0]] as $c)$app->db->query('INSERT INTO client VALUES (?,?,?)',...$c);
foreach([[10,'reseller.invalid.',10,10,'riud','riud','','Y'],[20,'client20.invalid.',20,20,'riud','riud','','Y'],[30,'foreign.invalid.',30,30,'riud','riud','','Y']] as $z)$app->db->query('INSERT INTO dns_soa VALUES (?,?,?,?,?,?,?,?)',...$z);
$app->db->query("INSERT INTO dns_rr VALUES (100,20,'www','A','192.0.2.23',300,0,'Y'),(200,30,'www','A','192.0.2.30',300,0,'Y'),(101,20,'@','NS','ns.invalid.',300,0,'Y')");
$work=sys_get_temp_dir().'/'.$database;if(!mkdir($work,0700))throw new RuntimeException('Cannot create isolated test directory');$key=$work.'/token.key';file_put_contents($key,random_bytes(32));chmod($key,0600);$settings=['key_file'=>$key];
$schema=file_get_contents(dirname(__DIR__).'/sql/schema.sql');preg_match('/CREATE TABLE IF NOT EXISTS cloudflare_sync_zone\s*\(.*?\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/s',$schema,$m);
$legacy=preg_replace('/^  (?:connection_id|connection_revision|binding_revision|connection_owner) .*\n/m','',$m[0]);$sql->query($legacy);
$legacyBox=vault($settings)->seal(str_repeat('z',40));
$app->db->query('INSERT INTO cloudflare_sync_zone (soa_id,cloudflare_zone,token_box,bound_group,editor_user) VALUES (?,?,?,?,?)',30,str_repeat('b',32),$legacyBox,30,30);
$sql->multi_query($schema);do{if($r=$sql->store_result())$r->free();}while($sql->more_results()&&$sql->next_result());
$columns=array_column($app->db->queryAllRecords('SHOW COLUMNS FROM cloudflare_sync_zone'),'Field');$upgrade=Installation::schemaUpgradeSQL($columns);ok(count($upgrade)===4,'legacy upgrade adds four metadata columns');
foreach($upgrade as $statement)$sql->query($statement);
$columns=array_column($app->db->queryAllRecords('SHOW COLUMNS FROM cloudflare_sync_zone'),'Field');ok(Installation::schemaUpgradeSQL($columns)===[],'schema upgrade rerun has no changes');
$old=$app->db->queryOneRecord('SELECT * FROM cloudflare_sync_zone WHERE soa_id=30');ok($old['token_box']===$legacyBox&&(int)$old['connection_id']===0,'legacy credential preserved without inferred ownership');
$access=new NativeAccess($app);
ok($access->zone(20,20)['id']==20,'native client owner SQL accepted');
deny(fn()=>$access->zone(30,20),'native client foreign zone SQL denied');
ok($access->zone(20,10)['id']==20,'native reseller delegated group SQL accepted');
ok($access->zone(30,1)['id']==30,'native administrator SQL accepted');
$admin=$store->save(0,1,'Admin account',str_repeat('a',40),true,$settings);
$reseller=$store->save(0,10,'Reseller account',str_repeat('r',40),true,$settings);
$client=$store->save(0,20,'Client account',str_repeat('c',40),true,$settings);
foreach([[$admin,1],[$reseller,10],[$client,20]] as [$id,$owner])$store->bind($id,20,$owner,str_repeat('a',32));
ok(count($store->ownedList(20))===1,'client lists only its owned connection');
deny(fn()=>$store->owned($client,1),'admin cannot edit client token');
deny(fn()=>$store->authorize($client,20,1),'admin cannot inherit client credential');
deny(fn()=>$store->authorize($admin,20,20),'client cannot inherit admin credential');
deny(fn()=>$store->authorize($reseller,20,20),'client cannot inherit reseller credential');
deny(fn()=>$store->grant($client,20,20,1,true),'client cannot grant upward');
deny(fn()=>$store->grant($reseller,20,10,30,true),'reseller cannot grant to foreign client');
$store->grant($reseller,20,10,20,true);$store->authorize($reseller,20,20);ok(true,'explicit reseller child grant accepted');
$store->grant($admin,20,1,20,true);$store->authorize($admin,20,20);ok(true,'explicit administrator client grant accepted');
ok(count($store->available(20,20))===3,'client sees own and only zone-shared connections');
foreach($store->available(20,20) as $row)ok(!array_key_exists('token_box',$row),'connection response excludes token box');
deny(fn()=>$store->bind($admin,20,20,str_repeat('a',32)),'delegate cannot change provider binding');
$_SESSION=['s'=>['user'=>['userid'=>20]]];
$zone=$access->zone(20,20);saveMapping($app,$zone,$admin,true,[],$settings,[100=>'on'],[100=>'auto']);
ok(count($app->db->queryAllRecords('SELECT * FROM cloudflare_sync_ttl WHERE soa_id=20'))===1,'explicit Auto TTL stored for authorized record');
ok((int)$app->db->queryOneRecord('SELECT ttl FROM dns_rr WHERE id=100')['ttl']===300,'Cloudflare Auto preference never rewrites native TTL');
deny(fn()=>saveMapping($app,$zone,$admin,true,[],$settings,[],[200=>'auto']),'foreign-zone TTL preference rejected');
deny(fn()=>saveMapping($app,$zone,$admin,true,[],$settings,[],[101=>'auto']),'provider-owned delegation TTL rejected');
ok(count($app->db->queryAllRecords('SELECT * FROM cloudflare_sync_ttl WHERE soa_id=20'))===1,'invalid preference leaves prior settings intact');

$expected=$app->db->queryOneRecord('SELECT * FROM cloudflare_sync_zone WHERE soa_id=20');
$operation=function()use(&$providerOperations):void{$providerOperations++;};
$store->withMapping($expected,$operation);ok($providerOperations===1,'authorized queued operation executes');
$second=new TestDatabase('localhost','root','',$database,3306,0);mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);$second->query('SET SESSION innodb_lock_wait_timeout=1');
$secondStore=new Connections((object)['db'=>$second]);
$store->withMapping($expected,function()use($secondStore,$admin):void {
    try {$secondStore->grant($admin,20,1,20,false);}
    catch(mysqli_sql_exception $e) {if($e->getCode()!==1205)throw $e;ok(true,'revocation serializes with the in-flight provider operation');return;}
    throw new RuntimeException('Revocation bypassed the provider-operation lock');
});
$second->close();

$store->grant($admin,20,1,20,false);
deny(fn()=>$store->withMapping($expected,$operation),'revocation invalidates old queued generation');
$current=$app->db->queryOneRecord('SELECT * FROM cloudflare_sync_zone WHERE soa_id=20');
ok((int)$current['enabled']===0&&$current['plan_json']===null,'revocation disables mapping and clears preview');
deny(fn()=>$store->withMapping($current,$operation),'fresh queued row cannot bypass revoked consent');ok($providerOperations===1,'revoked operations never reach provider callback');
$store->grant($admin,20,1,20,true);saveMapping($app,$zone,$admin,true,[],$settings);
$expected=$app->db->queryOneRecord('SELECT * FROM cloudflare_sync_zone WHERE soa_id=20');
$store->save($admin,1,'Rotated account',str_repeat('n',40),true,$settings);
deny(fn()=>$store->withMapping($expected,$operation),'token replacement invalidates queued mapping');ok($providerOperations===1,'old token not used after replacement');
saveMapping($app,$zone,$admin,true,[],$settings);$expected=$app->db->queryOneRecord('SELECT * FROM cloudflare_sync_zone WHERE soa_id=20');
$app->db->query('UPDATE sys_user SET active=0 WHERE userid=20');deny(fn()=>$store->withMapping($expected,$operation),'disabled native editor cannot execute');
$app->db->query('UPDATE sys_user SET active=1,modules=? WHERE userid=20','sites');deny(fn()=>$store->withMapping($expected,$operation),'native module revocation cannot execute');
$app->db->query('UPDATE sys_user SET modules=? WHERE userid=20','dns');
$app->db->query('UPDATE sys_user SET active=0 WHERE userid=1');deny(fn()=>$store->withMapping($expected,$operation),'disabled token owner cannot execute');$app->db->query('UPDATE sys_user SET active=1 WHERE userid=1');
$app->db->query('UPDATE cloudflare_sync_connection SET owner_user=2 WHERE id=?',$admin);deny(fn()=>$store->withMapping($expected,$operation),'connection ownership transfer invalidates queued work');deny(fn()=>$store->authorize($admin,20,20),'old grant cannot survive connection ownership transfer');$app->db->query('UPDATE cloudflare_sync_connection SET owner_user=1 WHERE id=?',$admin);
saveMapping($app,$zone,$reseller,true,[],$settings);$expected=$app->db->queryOneRecord('SELECT * FROM cloudflare_sync_zone WHERE soa_id=20');
$app->db->query('UPDATE client SET parent_client_id=0 WHERE client_id=20');deny(fn()=>$store->withMapping($expected,$operation),'changed reseller hierarchy invalidates delegated job');$app->db->query('UPDATE client SET parent_client_id=10 WHERE client_id=20');
$app->db->query('UPDATE dns_soa SET sys_groupid=30,sys_userid=30 WHERE id=20');deny(fn()=>$store->withMapping($expected,$operation),'native zone ownership transfer invalidates job');
$store->bind($reseller,20,10,str_repeat('a',32));ok($store->grants($reseller,20,10)===[],'rebinding transferred zone removes old grants');
deny(fn()=>$store->withMapping($old,$operation),'legacy per-zone token cannot run without consent');
ok($providerOperations===1,'all denied jobs stopped before provider callback');
ok((int)$_SESSION['s']['user']['userid']===20,'native ACL evaluation preserves original session');
$sql->select_db('mysql');$sql->query('DROP DATABASE '.$database);unlink($key);rmdir($work);
$report=['passed'=>true,'assertions'=>$count,'native_permission_class_used'=>true,'native_database_wrapper_used'=>true,'scratch_database_removed'=>true,'production_tables_changed'=>false,'provider_requests'=>0,'guarded_callback_calls'=>$providerOperations];
echo json_encode($report),"\n";
