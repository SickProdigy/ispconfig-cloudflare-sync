<?php
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
require dirname(__DIR__).'/src/Runtime.php';
require dirname(__DIR__).'/src/Installation.php';
use ISPCloudflare\{ConnectionPolicy,NativeAccess,Installation};
use function ISPCloudflare\{workerOptions,workerApply};
$count=0;
function expect(bool $ok,string $name):void {global $count;if(!$ok)throw new RuntimeException('FAILED: '.$name);$count++;}
function denied(callable $call,string $name):void {try{$call();}catch(RuntimeException|InvalidArgumentException){expect(true,$name);return;}expect(false,$name);}
function user(int $id,string $type='user'):array {return ['userid'=>$id,'typ'=>$type,'active'=>1,'modules'=>'dns,sites','groups'=>'2,3','client_id'=>$id,'username'=>'test-'.$id];}
$admin=user(1,'admin');$reseller=user(2);$client=user(3);$foreign=user(4);
$zone=['id'=>10,'sys_groupid'=>30];
$connection=['id'=>7,'owner_user'=>1,'active'=>1,'revision'=>4];
$binding=['connection_id'=>7,'soa_id'=>10,'owner_user'=>1,'bound_group'=>30,'cloudflare_zone'=>str_repeat('a',32),'revision'=>5];
$grant=['connection_id'=>7,'soa_id'=>10,'grantee_user'=>3];
$mapping=['connection_id'=>7,'connection_revision'=>4,'binding_revision'=>5,'connection_owner'=>1,'bound_group'=>30,'cloudflare_zone'=>str_repeat('a',32)];
$can=fn(int $id,int $soa):bool=>in_array($id,[1,2,3],true)&&$soa===10;
$hierarchy=fn(array $owner,array $actor):bool=>in_array([$owner['userid'],$actor['userid']],[[1,2],[1,3],[2,3]],true);
$authorize=fn(array $actor,array $owner,array $c,array $b,?array $g=null,?array $m=null)=>ConnectionPolicy::authorize($actor,$owner,$c,$b,$zone,$g,$can,$hierarchy,$m);
$authorize($admin,$admin,$connection,$binding,null,$mapping);expect(true,'administrator owned connection');
$authorize($client,$admin,$connection,$binding,$grant,$mapping);expect(true,'client explicit zone grant');
denied(fn()=>$authorize($client,$admin,$connection,$binding,null,$mapping),'client has no inherited admin token');
denied(fn()=>$authorize($reseller,$admin,$connection,$binding,null,$mapping),'reseller has no inherited admin token');
$ownClient=array_replace($connection,['owner_user'=>3]);$clientBinding=array_replace($binding,['owner_user'=>3]);
$authorize($client,$client,$ownClient,$clientBinding);expect(true,'client owns its own credentials');
denied(fn()=>$authorize($admin,$client,$ownClient,$clientBinding),'administrator cannot reuse client token');
denied(fn()=>$authorize($reseller,$client,$ownClient,$clientBinding),'reseller cannot reuse client token');
$ownReseller=array_replace($connection,['owner_user'=>2]);$resellerBinding=array_replace($binding,['owner_user'=>2]);
$authorize($reseller,$reseller,$ownReseller,$resellerBinding);expect(true,'reseller owns its own credentials');
$authorize($client,$reseller,$ownReseller,$resellerBinding,$grant);expect(true,'reseller explicitly shares with child');
denied(fn()=>$authorize($foreign,$admin,$connection,$binding,array_replace($grant,['grantee_user'=>4])),'foreign user cannot gain local DNS authority from broad token');
denied(fn()=>$authorize($client,$admin,$connection,$binding,array_replace($grant,['soa_id'=>11])),'grant applies to exact zone');
denied(fn()=>$authorize($client,$admin,$connection,$binding,array_replace($grant,['connection_id'=>8])),'grant applies to exact connection');
denied(fn()=>$authorize($client,$admin,$connection,$binding,array_replace($grant,['grantee_user'=>2])),'grant applies to exact user');
denied(fn()=>$authorize($client,$admin,$connection,array_replace($binding,['soa_id'=>11]),$grant),'foreign zone binding denied');
denied(fn()=>$authorize($client,$admin,$connection,array_replace($binding,['connection_id'=>8]),$grant),'foreign connection binding denied');
denied(fn()=>$authorize($client,$admin,$connection,array_replace($binding,['bound_group'=>31]),$grant),'zone ownership transfer invalidates binding');
denied(fn()=>$authorize($client,$admin,$connection,array_replace($binding,['owner_user'=>2]),$grant),'credential ownership transfer invalidates binding');
denied(fn()=>$authorize($client,$admin,array_replace($connection,['active'=>0]),$binding,$grant),'disabled connection denied');
denied(fn()=>$authorize(array_replace($client,['active'=>0]),$admin,$connection,$binding,$grant),'disabled editor denied');
denied(fn()=>$authorize($client,array_replace($admin,['active'=>0]),$connection,$binding,$grant),'disabled token owner denied');
denied(fn()=>$authorize(array_replace($client,['modules'=>'sites']),$admin,$connection,$binding,$grant),'removed DNS module denied');
denied(fn()=>$authorize($client,$admin,array_replace($connection,['revision'=>5]),$binding,$grant,$mapping),'credential replacement invalidates queued work');
denied(fn()=>$authorize($client,$admin,$connection,array_replace($binding,['revision'=>6]),$grant,$mapping),'grant change invalidates queued work');
denied(fn()=>$authorize($client,$admin,$connection,$binding,null,$mapping),'queued work cannot survive grant revocation');
denied(fn()=>$authorize($client,$admin,$connection,$binding,$grant,array_replace($mapping,['connection_owner'=>2])),'queued ownership transfer denied');
denied(fn()=>$authorize($client,$admin,$connection,$binding,$grant,array_replace($mapping,['cloudflare_zone'=>str_repeat('b',32)])),'provider zone replacement denied');
denied(fn()=>ConnectionPolicy::authorize($client,$admin,$connection,$binding,$zone,$grant,fn($id,$soa)=>$id!==1,$hierarchy,$mapping),'owner losing native zone access stops delegated work');
denied(fn()=>ConnectionPolicy::authorize($client,$admin,$connection,$binding,$zone,$grant,fn($id,$soa)=>$id!==3,$hierarchy,$mapping),'editor losing native zone access stops queued work');
denied(fn()=>ConnectionPolicy::authorize($client,$admin,$connection,$binding,$zone,$grant,$can,fn()=>false,$mapping),'changed reseller hierarchy stops delegated work');

// Native user records are checked afresh; malformed group strings never reach native SQL.
$db=new class {public array $row=[];public function queryOneRecord(string $sql,mixed ...$args):array {return $this->row;}};
$app=(object)['db'=>$db];$access=new NativeAccess($app);
$db->row=$client;expect($access->user(3)['userid']===3,'fresh active CP user accepted');
$db->row=array_replace($client,['groups'=>'3) OR 1=1 --']);denied(fn()=>$access->user(3),'malformed native groups rejected');
$db->row=array_replace($client,['active'=>0]);denied(fn()=>$access->user(3),'fresh user deactivation enforced');
$db->row=array_replace($client,['modules'=>'mail']);denied(fn()=>$access->user(3),'fresh module removal enforced');
$db->row=array_replace($client,['typ'=>'mailuser']);denied(fn()=>$access->user(3),'non-CP account rejected');
$all=['connection_id','connection_revision','binding_revision','connection_owner'];
expect(Installation::schemaUpgradeSQL($all)===[],'schema upgrade is idempotent');
$upgrade=Installation::schemaUpgradeSQL(['connection_id']);expect(count($upgrade)===3,'upgrade adds only missing credential metadata');
expect(!str_contains(implode(' ',$upgrade),'token_box'),'upgrade never assigns legacy token ownership');
$options=workerOptions(['worker','--apply','--confirm-single-writer','--zone=20','--records=100,101,100']);
expect($options['apply']&&$options['confirm']&&$options['zone']===20&&$options['records']===[100,101],'operator acceptance run has exact zone and record bounds');
expect(workerOptions(['worker','--pending'])['apply']===false,'scheduled previews cannot enable writes');
foreach([['--zone=0'],['--zone=-1'],['--zone=1 OR 1=1'],['--zone=4294967296'],['--records=1'],['--zone=1','--records=1,,2'],['--zone=1','--records=-2'],['--zone=1','--records=4294967296'],['--zone=1','--zone=2'],['--apply=true'],['--unknown']] as $bad)denied(fn()=>workerOptions(array_merge(['worker'],$bad)),'invalid worker scope rejected');
$scheduled=workerOptions(['worker','--scheduled','--pending']);
expect(!workerApply($scheduled,[]),'new or existing installation defaults to preview');
expect(!workerApply($scheduled,['allow_writes'=>true,'single_writer_confirmed'=>true]),'global gates alone never opt scheduler into writes');
$writes=['allow_writes'=>true,'single_writer_confirmed'=>true,'scheduled_writes'=>true];
expect(workerApply($scheduled,$writes),'root may explicitly enable scheduled writes');
expect(!workerApply($scheduled,array_replace($writes,['scheduled_writes'=>'true'])),'scheduled consent requires a strict boolean');
denied(fn()=>workerApply($scheduled,array_replace($writes,['allow_writes'=>false])),'scheduler cannot bypass disabled global writes');
denied(fn()=>workerApply($scheduled,array_replace($writes,['single_writer_confirmed'=>false])),'scheduler requires single writer acknowledgement');
denied(fn()=>workerApply(workerOptions(['worker','--apply']),$writes),'manual writes still require CLI confirmation');
expect(workerApply(workerOptions(['worker','--apply','--confirm-single-writer']),$writes),'manual confirmed writes remain supported');
echo $count." credential access assertions passed\n";
