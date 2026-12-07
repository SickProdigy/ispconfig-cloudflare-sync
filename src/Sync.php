<?php
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace ISPCloudflare;

final class Vault {
    public function __construct(private string $key) {
        if (strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) throw new \RuntimeException('Invalid token key');
    }
    public function seal(string $token): string {
        if (!preg_match('/^[!-~]{10,4096}$/D', $token)) throw new \InvalidArgumentException('Invalid API token');
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce.sodium_crypto_secretbox($token, $nonce, $this->key));
    }
    public function open(string $box): string {
        $raw = base64_decode($box, true);
        if ($raw === false || strlen($raw) < 40) throw new \RuntimeException('Unreadable token');
        $value = sodium_crypto_secretbox_open(substr($raw,24), substr($raw,0,24), $this->key);
        if ($value === false) throw new \RuntimeException('Unreadable token');
        return $value;
    }
}

final class DNS {
    public static function domain(string $name): string {
        $name = strtolower(rtrim(trim($name), '.'));
        if (strlen($name)>253 || !preg_match('/^[a-z0-9_*\-]+(?:\.[a-z0-9_\-]+)*$/D', $name)) throw new \InvalidArgumentException('Invalid ASCII DNS name; use punycode for IDNs');
        foreach (explode('.', $name) as $label) if (strlen($label)>63) throw new \InvalidArgumentException('DNS label too long');
        return $name;
    }
    public static function txt(string $value): string {
        if (!str_starts_with($value, '"')) return $value;
        $result=''; $i=0; $n=strlen($value);
        while ($i<$n) {
            while ($i<$n && ctype_space($value[$i])) $i++;
            if ($i===$n) break;
            if ($value[$i++]!=='"') throw new \InvalidArgumentException('Invalid quoted TXT');
            $closed=false;
            while ($i<$n) {
                $c=$value[$i++];
                if ($c==='"') { $closed=true; break; }
                if ($c==='\\') {
                    if ($i===$n) throw new \InvalidArgumentException('Invalid TXT escape');
                    if (preg_match('/^[0-9]{3}/',substr($value,$i),$m)) { $v=(int)$m[0]; if($v>255) throw new \InvalidArgumentException('Invalid TXT octet'); $c=chr($v); $i+=3; }
                    else $c=$value[$i++];
                }
                $result.=$c;
            }
            if (!$closed) throw new \InvalidArgumentException('Unclosed TXT string');
        }
        return $result;
    }
    public static function desired(array $rr, string $origin): ?array {
        if (strtoupper((string)($rr['active']??'N'))!=='Y') return null;
        $zone=self::domain($origin); $type=strtoupper($rr['type']);
        $raw=trim($rr['name']);
        $name=($raw==='' || $raw==='@')?$zone:self::domain(str_ends_with($raw,'.')?$raw:$raw.'.'.$zone);
        if ($name!==$zone && !str_ends_with($name,'.'.$zone)) throw new \InvalidArgumentException('Record outside mapped zone');
        if ($type==='SOA' || ($type==='NS' && $name===$zone)) return null;
        if (!in_array($type,['A','AAAA','CNAME','MX','TXT','NS','CAA','SRV'],true)) throw new \InvalidArgumentException('Unsupported record type: '.$type);
        $content=$type==='TXT'?(string)$rr['data']:trim($rr['data']); $ttl=(int)$rr['ttl'];
        if ($ttl!==1 && ($ttl<60 || $ttl>86400)) throw new \InvalidArgumentException('TTL outside Cloudflare standard range');
        $r=['type'=>$type,'name'=>$name,'ttl'=>$ttl,'content'=>$content];
        if ($type==='A' || $type==='AAAA') {
            $flag=$type==='A'?FILTER_FLAG_IPV4:FILTER_FLAG_IPV6;
            if (!filter_var($content,FILTER_VALIDATE_IP,$flag)) throw new \InvalidArgumentException('Invalid IP address');
            $r['content']=inet_ntop(inet_pton($content));
        }
        if (in_array($type,['MX','CNAME','NS'],true)) $r['content']=$content==='.'?'.':self::domain($content);
        if ($type==='MX') { $r['priority']=(int)$rr['aux']; if($r['priority']<0 || $r['priority']>65535) throw new \InvalidArgumentException('Invalid MX priority'); }
        if ($type==='TXT') $r['content']=self::txt($content);
        if ($type==='CAA') {
            if (!preg_match('/^(\d+)\s+([a-zA-Z0-9]+)\s+"(.*)"$/D',$content,$m) || (int)$m[1]>255) throw new \InvalidArgumentException('Invalid CAA data');
            unset($r['content']); $r['data']=['flags'=>(int)$m[1],'tag'=>strtolower($m[2]),'value'=>$m[3]];
        }
        if ($type==='SRV') {
            if (!preg_match('/^(\d+)\s+(\d+)\s+(\S+)$/D',$content,$m)) throw new \InvalidArgumentException('Invalid SRV data');
            unset($r['content']); $r['data']=['priority'=>(int)$rr['aux'],'weight'=>(int)$m[1],'port'=>(int)$m[2],'target'=>$m[3]==='.'?'.':self::domain($m[3])];
            foreach(['priority','weight','port'] as $field) if($r['data'][$field]<0 || $r['data'][$field]>65535) throw new \InvalidArgumentException('Invalid SRV integer');
        }
        return $r;
    }
    public static function shape(array $record): array {
        $r=['type'=>strtoupper($record['type']),'name'=>self::domain($record['name']),'ttl'=>(int)$record['ttl']];
        $type=$r['type'];
        if(in_array($type,['CAA','SRV'],true)) {
            $keys=$type==='CAA'?['flags','tag','value']:['priority','weight','port','target']; $r['data']=[];
            foreach($keys as $key) $r['data'][$key]=$record['data'][$key]??null;
            if($type==='SRV' && $r['data']['target']!=='.') $r['data']['target']=self::domain((string)$r['data']['target']);
        } else {
            $r['content']=(string)$record['content'];
            if(in_array($type,['A','AAAA'],true)) { $ip=@inet_pton($r['content']); if($ip!==false)$r['content']=inet_ntop($ip); }
            if(in_array($type,['CNAME','NS','MX'],true) && $r['content']!=='.') $r['content']=self::domain($r['content']);
            if($type==='TXT') $r['content']=self::txt($r['content']);
            if($type==='MX') $r['priority']=(int)($record['priority']??0);
        }
        return $r;
    }
    public static function fingerprint(array $r): string {
        $sort=function(array $v) use (&$sort): array { if(!array_is_list($v))ksort($v);foreach($v as &$item)if(is_array($item))$item=$sort($item);return $v; };
        return hash('sha256',json_encode($sort($r),JSON_THROW_ON_ERROR));
    }
}

final class Cloudflare {
    public function __construct(private string $token, private mixed $transport=null) {}
    public function request(string $method,string $path,?array $data=null): array {
        if (!preg_match('~^/zones/[a-f0-9]{32}(?:/dns_records(?:/[a-f0-9]{32})?)?(?:\?[a-z0-9_=&]+)?$~D',$path)) throw new \InvalidArgumentException('Invalid API path');
        if ($this->transport) return ($this->transport)($method,$path,$data);
        $ch=curl_init('https://api.cloudflare.com/client/v4'.$path);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$this->token,'Content-Type: application/json']]);
        if($data!==null) curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($data,JSON_THROW_ON_ERROR));
        $body=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
        // Never log provider response bodies, request headers or credentials.
        if($body===false || $status<200 || $status>=300) throw new \RuntimeException('Cloudflare request failed (HTTP '.$status.'); retry preview later');
        $v=json_decode($body,true,512,JSON_THROW_ON_ERROR);
        if(($v['success']??false)!==true) throw new \RuntimeException('Cloudflare rejected request');
        return $v;
    }
    public function snapshot(string $zone,?string $expectedOrigin=null): array {
        $meta=$this->request('GET','/zones/'.$zone)['result'];$records=[];$page=1;
        if($expectedOrigin!==null && DNS::domain((string)($meta['name']??''))!==DNS::domain($expectedOrigin))throw new \RuntimeException('Cloudflare zone name does not match ISPConfig zone');
        do {
            $v=$this->request('GET','/zones/'.$zone.'/dns_records?per_page=100&page='.$page);
            $records=array_merge($records,$v['result']);$total=(int)($v['result_info']['total_pages']??1);$page++;
            if($page>10001) throw new \RuntimeException('Zone exceeds pagination limit');
        } while($page<=$total);
        return ['zone'=>$meta,'records'=>$records];
    }
}

final class Planner {
    public static function build(string $origin,array $rows,array $remote,array $managed,array $proxy=[],array $ttlAuto=[]): array {
        $desired=[];$errors=[];$actions=[];$byId=[];$candidates=[];
        foreach($remote as $r) $byId[$r['id']]=$r;
        foreach($rows as $rr) {
            try { $r=DNS::desired($rr,$origin); if($r!==null){if(!empty($ttlAuto[(int)$rr['id']]))$r['ttl']=1;$desired[(int)$rr['id']]=$r;} }
            catch(\Throwable $e) { $errors[]='ISPConfig record '.(int)$rr['id'].': '.$e->getMessage(); }
        }
        foreach($desired as $id=>$want) {
            $adoptWant=$want;
            if(array_key_exists($id,$proxy)) {
                if(!in_array($want['type'],['A','AAAA','CNAME'],true)) { $errors[]='Proxy preference on unsupported record '.$id;continue; }
                $want['proxied']=(bool)$proxy[$id];
                if($want['proxied'])$want['ttl']=1;
            }
            $own=$managed[$id]??null;
            if($own) {
                $current=$byId[$own['cloudflare_id']]??null;
                if(!$current) { $errors[]='Managed record '.$id.' is missing at Cloudflare';continue; }
                if(DNS::fingerprint($current)!==DNS::fingerprint(json_decode($own['last_json'],true,512,JSON_THROW_ON_ERROR))) { $errors[]='Cloudflare drift on managed record '.$id;continue; }
                if(!array_key_exists('proxied',$want) && ($current['proxied']??false)===true) $want['ttl']=1;
                if(DNS::shape($current)!==DNS::shape($want) || (array_key_exists('proxied',$want) && $want['proxied']!==(bool)($current['proxied']??false))) $actions[]=['op'=>'update','rr_id'=>$id,'cf_id'=>$current['id'],'before'=>$current,'after'=>$want];
            } else {
                $same=[];
                foreach($remote as $r) if(strcasecmp($r['type'],$want['type'])===0 && DNS::domain($r['name'])===$want['name'])$same[]=$r;
                if($same) {
                    foreach($same as $current) {
                        $compare=$adoptWant;if(!empty($current['proxied']))$compare['ttl']=1;
                        $candidates[]=['rr_id'=>$id,'cf_id'=>$current['id'],'current'=>DNS::shape($current),'desired'=>$compare,'exact_match'=>DNS::shape($current)===DNS::shape($compare)];
                    }
                    $errors[]='Unmanaged Cloudflare record overlaps ISPConfig record '.$id.'; explicit adoption required';continue;
                }
                $actions[]=['op'=>'create','rr_id'=>$id,'after'=>$want];
            }
        }
        foreach($managed as $id=>$own) if(!isset($desired[$id])) {
            $current=$byId[$own['cloudflare_id']]??null;
            if(!$current) {$errors[]='Missing managed record '.$id;continue;}
            if(DNS::fingerprint($current)!==DNS::fingerprint(json_decode($own['last_json'],true,512,JSON_THROW_ON_ERROR))) {$errors[]='Cloudflare drift on deleted record '.$id;continue;}
            $actions[]=['op'=>'delete','rr_id'=>(int)$id,'cf_id'=>$current['id'],'before'=>$current];
        }
        // Cloudflare will reject CNAME coexistence: block before any partial write.
        $final=[];foreach($remote as $r)$final[$r['id']]=$r;
        foreach($actions as $i=>$a) { if(isset($a['cf_id']))unset($final[$a['cf_id']]); if(isset($a['after']))$final['new'.$i]=$a['after']; }
        $names=[];foreach($final as $r)$names[DNS::domain($r['name'])][]=$r['type'];
        foreach($names as $name=>$types) if(in_array('CNAME',$types,true) && count($types)>1)$errors[]='CNAME conflict at '.$name;
        // Remove explicitly managed obsolete records before creating replacements.
        // In particular Cloudflare rejects creating an A record while a CNAME remains.
        $order=['delete'=>0,'update'=>1,'create'=>2];
        usort($actions,fn($a,$b)=>$order[$a['op']]<=>$order[$b['op']]);
        return ['actions'=>$actions,'errors'=>array_values(array_unique($errors)),'adoption_candidates'=>$candidates,'unmanaged_preserved'=>count($remote)-count($managed)];
    }
}
