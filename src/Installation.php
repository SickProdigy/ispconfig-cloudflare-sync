<?php
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace ISPCloudflare;
final class Installation {
    /** Additive upgrade for existing installations; no inferred credential ownership. */
    public static function schemaUpgradeSQL(array $columns): array {
        $types=['connection_id'=>'int unsigned NOT NULL DEFAULT 0',
            'connection_revision'=>'bigint unsigned NOT NULL DEFAULT 0',
            'binding_revision'=>'bigint unsigned NOT NULL DEFAULT 0',
            'connection_owner'=>'int unsigned NOT NULL DEFAULT 0'];
        $sql=[];
        foreach($types as $name=>$type)if(!in_array($name,$columns,true))$sql[]='ALTER TABLE cloudflare_sync_zone ADD COLUMN '.$name.' '.$type;
        return $sql;
    }
    public static function removalPlan(array $hashes, array $allowed): array {
        $paths=[];
        foreach($hashes as $path=>$hash) {
            if(!in_array($path,$allowed,true))throw new \RuntimeException('Unexpected installation path: '.$path);
            if(is_link($path))throw new \RuntimeException('Managed file replaced with symlink: '.$path);
            if(!file_exists($path))continue;
            if(!is_file($path) || !hash_equals($hash,hash_file('sha256',$path)))throw new \RuntimeException('Modified extension file; review before removal: '.$path);
            $paths[]=$path;
        }
        return $paths;
    }
    /** Remove only our exact old menu append; preserve every unrelated byte. */
    public static function migrateMenu(string $text): string {
        $entry="// ispconfig-cloudflare-sync menu\n\$module['nav'][] = array('title'=>'Cloudflare','open'=>1,'items'=>array(array('title'=>'DNS Sync','target'=>'content','link'=>'dns/cloudflare_sync.php','html_id'=>'cloudflare_sync')));";
        foreach([$entry,str_replace("\n","\r\n",$entry)] as $old) $text=str_replace($old,'',$text);
        if(str_contains($text,'// ispconfig-cloudflare-sync menu')) throw new \RuntimeException('Modified legacy menu entry found; review it before migrating');
        return $text;
    }
}
