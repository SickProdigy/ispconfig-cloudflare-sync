<?php
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
if(PHP_SAPI!=='cli' || !function_exists('posix_geteuid') || posix_geteuid()!==0){fwrite(STDERR,"Run this read-only installation check as root using PHP CLI\n");exit(1);}
$state='/var/lib/ispconfig-cloudflare-sync/installed.json';
if(!is_file($state)){fwrite(STDERR,"Installation manifest missing; rerun the installer from your checkout\n");exit(1);}
$manifest=json_decode(file_get_contents($state),true,512,JSON_THROW_ON_ERROR);$errors=[];
foreach($manifest['managed_files'] as $path=>$hash)if(!is_file($path) || hash_file('sha256',$path)!==$hash)$errors[]='Missing or changed extension file: '.$path;
$settingsFile='/etc/ispconfig-cloudflare-sync/settings.php';
if(!is_file($settingsFile))$errors[]='Settings file missing';
else {
    $settings=require $settingsFile;
    $key=$settings['key_file']??'';
    if(!is_file($key) || filesize($key)!==32)$errors[]='Encryption key missing or invalid';
    elseif((fileperms($key)&0007)!==0)$errors[]='Encryption key is accessible to other users';
}
$menu=file_get_contents('/usr/local/ispconfig/interface/web/dns/lib/module.conf.php');
if(str_contains($menu,'// ispconfig-cloudflare-sync menu'))$errors[]='Legacy core-menu patch still present';
$common=file_get_contents('/usr/local/ispconfig/interface/web/common.php');
if(!str_contains($common,'include_menu_dir_files'))$errors[]='Native menu.d hook unavailable after core update';
$hook=is_link('/usr/local/ispconfig/server/plugins-enabled/cloudflare_sync_plugin.inc.php');
$cron=is_file('/etc/cron.d/ispconfig-cloudflare-sync');
if(is_file('/etc/ispconfig-cloudflare-sync/native-catalog.json')) {
    foreach(['interface','server'] as $component) {
        $file='/usr/local/ispconfig/'.$component.'/lib/classes/extension_installer.inc.php';
        if(!is_file($file) || !str_contains(file_get_contents($file),'// BEGIN ispconfig-local-extension-catalog'))$errors[]='Native catalog adapter missing after core update: '.$component;
    }
    $retention='/usr/local/ispconfig/server/lib/classes/cron.d/200-logfiles.inc.php';
    if(!is_file($retention) || !str_contains(file_get_contents($retention),'// BEGIN ispconfig-extension-inventory-retention'))$errors[]='Native extension inventory retention guard missing after core update';
}
echo json_encode(['version'=>$manifest['version'],'managed_files_checked'=>count($manifest['managed_files']),'errors'=>$errors,'event_hook_enabled'=>$hook,'worker_schedule_present'=>$cron,'writer_enabled'=>($settings['allow_writes']??false)===true],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
exit($errors?1:0);
