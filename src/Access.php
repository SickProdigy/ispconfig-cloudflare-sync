<?php
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace ISPCloudflare;

/** Native queryOneRecord appends LIMIT after the SQL, which is invalid after FOR UPDATE. */
function nativeRecord(object $app,string $sql,mixed ...$values): array|false {
    if(preg_match('/\\bFOR\\s+UPDATE\\s*$/i',$sql)) {
        $rows=$app->db->queryAllRecords($sql,...$values);
        return $rows[0]??false;
    }
    return $app->db->queryOneRecord($sql,...$values)?:false;
}

/** Use current CP users and ISPConfig's own update-permission SQL, also in CLI jobs. */
final class NativeAccess {
    public function __construct(private object $app) {}

    public function user(int $id, bool $lock=false): array {
        $user=nativeRecord($this->app,'SELECT * FROM sys_user WHERE userid=?'.($lock?' FOR UPDATE':''),$id);
        if(!$user || (int)$user['active']!==1 || !in_array($user['typ'],['admin','user'],true)
            || !in_array('dns',explode(',',(string)$user['modules']),true)) {
            throw new \RuntimeException('Active DNS account required');
        }
        $user=array_intersect_key($user,array_flip(['userid','username','typ','active','modules','groups','client_id']));
        // Native getAuthSQL interpolates this list. Fail closed on an unexpected representation.
        if($user['groups']!=='' && !preg_match('/^[0-9]+(?:,[0-9]+)*$/D',(string)$user['groups'])) {
            throw new \RuntimeException('Unsupported native group list');
        }
        $user['userid']=(int)$user['userid'];
        return $user;
    }

    public static function authSQL(array $user): string {
        if(!class_exists('tform_base',false)) {
            $file='/usr/local/ispconfig/interface/lib/classes/tform_base.inc.php';
            if(!is_file($file))throw new \RuntimeException('Native ISPConfig permission API unavailable');
            require_once $file;
        }
        $saved=$_SESSION??null;
        try {
            $_SESSION['s']['user']=$user;
            return (new \tform_base())->getAuthSQL('u','dns_soa');
        } finally {
            if($saved===null)unset($_SESSION);else $_SESSION=$saved;
        }
    }

    public function zone(int $id,int $userId,bool $lock=false): array {
        $user=$this->user($userId,$lock);
        $zone=nativeRecord($this->app,'SELECT * FROM dns_soa WHERE id=? AND ('.self::authSQL($user).')'.($lock?' FOR UPDATE':''),$id);
        if(!$zone)throw new \RuntimeException('Zone unavailable or permission denied');
        return $zone;
    }

    public function zones(int $userId): array {
        $user=$this->user($userId);
        return $this->app->db->queryAllRecords('SELECT id,origin FROM dns_soa WHERE ('.self::authSQL($user).') ORDER BY origin')?:[];
    }

    public function subordinate(array $owner,array $delegate,bool $lock=false): bool {
        if($owner['userid']===$delegate['userid'] || $delegate['typ']==='admin')return false;
        if($owner['typ']==='admin')return (int)$delegate['client_id']>0;
        $suffix=$lock?' FOR UPDATE':'';
        $parent=nativeRecord($this->app,'SELECT client_id,limit_client FROM client WHERE client_id=?'.$suffix,(int)$owner['client_id']);
        if(!$parent || (int)$parent['limit_client']===0 || (int)$owner['client_id']===(int)$delegate['client_id'])return false;
        $id=(int)$delegate['client_id'];$seen=[];
        while($id>0 && !isset($seen[$id]) && count($seen)<32) {
            $seen[$id]=true;
            $row=nativeRecord($this->app,'SELECT parent_client_id FROM client WHERE client_id=?'.$suffix,$id);
            if(!$row)return false;
            $id=(int)$row['parent_client_id'];
            if($id===(int)$owner['client_id'])return true;
        }
        return false;
    }

    public function mayDelegate(int $userId): bool {
        $user=$this->user($userId);
        if($user['typ']==='admin')return true;
        $client=nativeRecord($this->app,'SELECT limit_client FROM client WHERE client_id=?',(int)$user['client_id']);
        return $client && (int)$client['limit_client']!==0;
    }
}

/** Credential consent is independent from native DNS authority. No parent inheritance. */
final class ConnectionPolicy {
    public static function authorize(array $actor,array $owner,array $connection,array $binding,array $zone,?array $grant,callable $canUpdate,callable $subordinate,?array $mapping=null): void {
        $actorId=(int)$actor['userid'];$ownerId=(int)$owner['userid'];
        foreach([$actor,$owner] as $user) {
            if((int)$user['active']!==1 || !in_array($user['typ'],['admin','user'],true)
                || !in_array('dns',explode(',',(string)$user['modules']),true))throw new \RuntimeException('Active DNS account required');
        }
        if(empty($connection['active']) || (int)$connection['owner_user']!==$ownerId
            || (int)$binding['connection_id']!==(int)$connection['id']
            || (int)$binding['owner_user']!==$ownerId
            || (int)$binding['soa_id']!==(int)$zone['id']
            || (int)$binding['bound_group']!==(int)$zone['sys_groupid']) {
            throw new \RuntimeException('Connection unavailable or binding requires reauthorization');
        }
        if(!$canUpdate($actorId,(int)$zone['id']) || !$canUpdate($ownerId,(int)$zone['id'])) {
            throw new \RuntimeException('Native DNS permission changed; reauthorize connection');
        }
        if($actorId!==$ownerId) {
            if(!$grant || (int)$grant['connection_id']!==(int)$connection['id']
                || (int)$grant['soa_id']!==(int)$zone['id'] || (int)$grant['grantee_user']!==$actorId
                || !$subordinate($owner,$actor)) {
                throw new \RuntimeException('Connection owner has not granted this account access to this zone');
            }
        }
        if($mapping && ((int)$mapping['connection_id']!==(int)$connection['id']
            || (int)$mapping['connection_revision']!==(int)$connection['revision']
            || (int)$mapping['binding_revision']!==(int)$binding['revision']
            || (int)$mapping['connection_owner']!==$ownerId
            || (int)$mapping['bound_group']!==(int)$zone['sys_groupid']
            || $mapping['cloudflare_zone']!==$binding['cloudflare_zone'])) {
            throw new \RuntimeException('Connection or delegation changed; save a new authorized mapping');
        }
    }
}

final class Connections {
    public readonly NativeAccess $access;
    public function __construct(private object $app) {$this->access=new NativeAccess($app);}

    public function write(string $sql,mixed ...$values): void {
        if($this->app->db->query($sql,...$values)===false)throw new \RuntimeException('Cloudflare configuration could not be saved');
    }

    public function transaction(callable $operation): mixed {
        $this->write('START TRANSACTION');
        try {$result=$operation();$this->write('COMMIT');return $result;}
        catch(\Throwable $e) {$this->app->db->query('ROLLBACK');throw $e;}
    }

    public function owned(int $id,int $actorId,bool $lock=false): array {
        $this->access->user($actorId);
        $row=nativeRecord($this->app,'SELECT * FROM cloudflare_sync_connection WHERE id=? AND owner_user=?'.($lock?' FOR UPDATE':''),$id,$actorId);
        if(!$row)throw new \RuntimeException('Owned connection unavailable');
        if($lock)$this->access->user($actorId,true);
        return $row;
    }

    private function invalidate(int $id,?int $soa=null): void {
        $sql='UPDATE cloudflare_sync_zone SET generation=generation+1,pending=1,enabled=0,plan_json=NULL,adopt_json=NULL,last_status=? WHERE connection_id=?';
        $values=['Connection changed; save a new authorized mapping',$id];
        if($soa!==null){$sql.=' AND soa_id=?';$values[]=$soa;}
        $this->write($sql,...$values);
    }

    public function save(int $id,int $actorId,string $label,string $token,bool $active,array $settings): int {
        $label=trim($label);
        if($label==='' || strlen($label)>80 || preg_match('/[\x00-\x1f\x7f]/',$label))throw new \InvalidArgumentException('Connection label must contain 1 to 80 characters');
        if($token!=='' && (strlen($token)<16 || strlen($token)>4096 || preg_match('/[^\x21-\x7e]/',$token)))throw new \InvalidArgumentException('Invalid API token format');
        return $this->transaction(function()use($id,$actorId,$label,$token,$active,$settings):int {
            if($id===0) {
                $this->access->user($actorId,true);
                if($token==='')throw new \InvalidArgumentException('A new connection requires its own API token');
                $this->write('INSERT INTO cloudflare_sync_connection (owner_user,label,token_box,active) VALUES (?,?,?,?)',$actorId,$label,vault($settings)->seal($token),(int)$active);
                $row=nativeRecord($this->app,'SELECT LAST_INSERT_ID() AS id');
                if(empty($row['id']))throw new \RuntimeException('Connection creation failed');
                return (int)$row['id'];
            }
            $old=$this->owned($id,$actorId,true);
            $changed=$token!=='' || (bool)$old['active']!==$active;
            $this->write('UPDATE cloudflare_sync_connection SET label=?,token_box=?,active=?,revision=revision+? WHERE id=?',$label,$token!==''?vault($settings)->seal($token):$old['token_box'],(int)$active,(int)$changed,$id);
            if($changed)$this->invalidate($id);
            return $id;
        });
    }

    public function bind(int $id,int $soa,int $actorId,string $providerZone): void {
        if(!preg_match('/^[a-f0-9]{32}$/D',$providerZone))throw new \InvalidArgumentException('Invalid Cloudflare zone ID');
        $this->transaction(function()use($id,$soa,$actorId,$providerZone):void {
            $this->owned($id,$actorId,true);
            $zone=$this->access->zone($soa,$actorId,true);
            $mapping=nativeRecord($this->app,'SELECT cloudflare_zone FROM cloudflare_sync_zone WHERE soa_id=? FOR UPDATE',$soa);
            if($mapping && $mapping['cloudflare_zone']!==$providerZone)throw new \RuntimeException('Changing the provider zone requires disconnect and record-ownership review');
            $old=nativeRecord($this->app,'SELECT * FROM cloudflare_sync_binding WHERE connection_id=? AND soa_id=? FOR UPDATE',$id,$soa);
            if($old && $old['cloudflare_zone']===$providerZone && (int)$old['bound_group']===(int)$zone['sys_groupid'] && (int)$old['owner_user']===$actorId)return;
            $this->write('INSERT INTO cloudflare_sync_binding (connection_id,soa_id,owner_user,cloudflare_zone,bound_group) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE owner_user=VALUES(owner_user),cloudflare_zone=VALUES(cloudflare_zone),bound_group=VALUES(bound_group),revision=revision+1',$id,$soa,$actorId,$providerZone,$zone['sys_groupid']);
            // An ownership transfer never transfers a previous tenant's delegation.
            $this->write('DELETE FROM cloudflare_sync_grant WHERE connection_id=? AND soa_id=?',$id,$soa);
            $this->invalidate($id,$soa);
        });
    }

    public function grant(int $id,int $soa,int $actorId,int $delegateId,bool $allow): void {
        $this->transaction(function()use($id,$soa,$actorId,$delegateId,$allow):void {
            $this->owned($id,$actorId,true);
            $zone=$this->access->zone($soa,$actorId,true);
            $binding=nativeRecord($this->app,'SELECT * FROM cloudflare_sync_binding WHERE connection_id=? AND soa_id=? FOR UPDATE',$id,$soa);
            if(!$binding)throw new \RuntimeException('Bind this owned connection to the zone first');
            if($allow) {
                if((int)$binding['bound_group']!==(int)$zone['sys_groupid'] || (int)$binding['owner_user']!==$actorId)throw new \RuntimeException('Rebind this connection after the ownership change');
                $owner=$this->access->user($actorId,true);$delegate=$this->access->user($delegateId,true);
                if(!$this->access->subordinate($owner,$delegate,true))throw new \RuntimeException('Only administrators and resellers may grant use to subordinate accounts');
                $this->access->zone($soa,$delegateId,true);
            }
            $old=nativeRecord($this->app,'SELECT grantee_user FROM cloudflare_sync_grant WHERE connection_id=? AND soa_id=? AND grantee_user=? FOR UPDATE',$id,$soa,$delegateId);
            if((bool)$old===$allow)return;
            if($allow)$this->write('INSERT INTO cloudflare_sync_grant (connection_id,soa_id,grantee_user) VALUES (?,?,?)',$id,$soa,$delegateId);
            else $this->write('DELETE FROM cloudflare_sync_grant WHERE connection_id=? AND soa_id=? AND grantee_user=?',$id,$soa,$delegateId);
            $this->write('UPDATE cloudflare_sync_binding SET revision=revision+1 WHERE connection_id=? AND soa_id=?',$id,$soa);
            $this->invalidate($id,$soa);
        });
    }

    public function authorize(int $id,int $soa,int $actorId,?array $mapping=null,bool $lock=false): array {
        $suffix=$lock?' FOR UPDATE':'';
        $connection=nativeRecord($this->app,'SELECT * FROM cloudflare_sync_connection WHERE id=?'.$suffix,$id);
        if(!$connection)throw new \RuntimeException('Select an owned or explicitly shared connection; legacy tokens need reauthorization');
        $actor=$this->access->user($actorId,$lock);$owner=$this->access->user((int)$connection['owner_user'],$lock);
        $zone=$this->access->zone($soa,$actorId,$lock);
        $binding=nativeRecord($this->app,'SELECT * FROM cloudflare_sync_binding WHERE connection_id=? AND soa_id=?'.$suffix,$id,$soa);
        if(!$binding)throw new \RuntimeException('Connection owner must explicitly bind this zone');
        $grant=nativeRecord($this->app,'SELECT * FROM cloudflare_sync_grant WHERE connection_id=? AND soa_id=? AND grantee_user=?'.$suffix,$id,$soa,$actorId)?:null;
        ConnectionPolicy::authorize($actor,$owner,$connection,$binding,$zone,$grant,
            function(int $userId,int $zoneId)use($lock):bool {try{$this->access->zone($zoneId,$userId,$lock);return true;}catch(\RuntimeException){return false;}},
            fn(array $parent,array $child):bool=>$this->access->subordinate($parent,$child,$lock),$mapping);
        return [$zone,$connection,$binding];
    }

    /** Lock consent and source rows across one provider operation; revocations serialize with it. */
    public function withMapping(array $expected,callable $operation): mixed {
        return $this->transaction(function()use($expected,$operation):mixed {
            $id=(int)($expected['connection_id']??0);
            nativeRecord($this->app,'SELECT id FROM cloudflare_sync_connection WHERE id=? FOR UPDATE',$id);
            $mapping=nativeRecord($this->app,'SELECT * FROM cloudflare_sync_zone WHERE soa_id=? FOR UPDATE',(int)$expected['soa_id']);
            if(!$mapping || (int)$mapping['generation']!==(int)$expected['generation'] || (int)$mapping['connection_id']!==$id)throw new \RuntimeException('Mapping changed; regenerate preview');
            [$zone,$connection,$binding]=$this->authorize($id,(int)$mapping['soa_id'],(int)$mapping['editor_user'],$mapping,true);
            $rows=$this->app->db->queryAllRecords('SELECT * FROM dns_rr WHERE zone=? ORDER BY id FOR UPDATE',(int)$zone['id'])?:[];
            return $operation($mapping,$zone,$rows,$connection,$binding);
        });
    }

    /** Never return token boxes or enumerate provider zones in panel responses. */
    public function ownedList(int $actorId): array {
        $this->access->user($actorId);
        return $this->app->db->queryAllRecords('SELECT id,owner_user,label,active,revision FROM cloudflare_sync_connection WHERE owner_user=? ORDER BY label,id',$actorId)?:[];
    }

    public function available(int $soa,int $actorId): array {
        $this->access->zone($soa,$actorId);
        $rows=$this->app->db->queryAllRecords('SELECT DISTINCT c.id,c.owner_user,c.label FROM cloudflare_sync_connection c LEFT JOIN cloudflare_sync_grant g ON g.connection_id=c.id AND g.soa_id=? AND g.grantee_user=? WHERE c.active=1 AND (c.owner_user=? OR g.grantee_user=?) ORDER BY c.label,c.id',$soa,$actorId,$actorId,$actorId)?:[];
        $result=[];
        foreach($rows as $row) {
            $owned=(int)$row['owner_user']===$actorId;
            try {
                if($owned)$binding=nativeRecord($this->app,'SELECT cloudflare_zone FROM cloudflare_sync_binding WHERE connection_id=? AND soa_id=?',(int)$row['id'],$soa);
                else [,,$binding]=$this->authorize((int)$row['id'],$soa,$actorId);
                $result[]=['id'=>(int)$row['id'],'label'=>$row['label'],'owned'=>$owned,'cloudflare_zone'=>$binding['cloudflare_zone']??''];
            } catch(\RuntimeException) {continue;}
        }
        return $result;
    }

    public function grantTargets(int $id,int $soa,int $actorId): array {
        $this->owned($id,$actorId);$this->access->zone($soa,$actorId);
        $owner=$this->access->user($actorId);$result=[];
        $users=$this->app->db->queryAllRecords("SELECT userid FROM sys_user WHERE active=1 AND typ='user' ORDER BY userid")?:[];
        foreach($users as $candidate) {
            try {
                $user=$this->access->user((int)$candidate['userid']);
                if(!$this->access->subordinate($owner,$user))continue;
                $this->access->zone($soa,(int)$user['userid']);
                $result[]=['userid'=>$user['userid'],'username'=>$user['username']];
            } catch(\RuntimeException) {continue;}
        }
        return $result;
    }

    public function grants(int $id,int $soa,int $actorId): array {
        $this->owned($id,$actorId);$this->access->zone($soa,$actorId);
        return $this->app->db->queryAllRecords('SELECT g.grantee_user,u.username FROM cloudflare_sync_grant g LEFT JOIN sys_user u ON u.userid=g.grantee_user WHERE g.connection_id=? AND g.soa_id=? ORDER BY g.grantee_user',$id,$soa)?:[];
    }
}
