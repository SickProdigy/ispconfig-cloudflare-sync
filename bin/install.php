<?php
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
if(PHP_SAPI!=='cli' || !function_exists('posix_geteuid') || posix_geteuid()!==0) { fwrite(STDERR,"Install as root using PHP CLI\n");exit(1); }
foreach(['curl','sodium','mysqli'] as $extension) if(!extension_loaded($extension))throw new RuntimeException('Required PHP extension missing: '.$extension);
$root=dirname(__DIR__);$dest='/usr/local/lib/ispconfig-cloudflare-sync';$etc='/etc/ispconfig-cloudflare-sync';$state='/var/lib/ispconfig-cloudflare-sync';
require_once $root.'/src/Installation.php';
// Refuse to patch older cores that do not provide the native menu extension hook.
$common='/usr/local/ispconfig/interface/web/common.php';
if(!is_file($common) || !str_contains(file_get_contents($common),'include_menu_dir_files'))throw new RuntimeException('ISPConfig native menu.d support is required');
$owner=posix_getpwuid(fileowner('/usr/local/ispconfig/interface/lib/config.inc.php'));
if(!$owner || $owner['uid']===0) throw new RuntimeException('Could not identify ISPConfig panel account');
foreach([$dest,$dest.'/src',$dest.'/bin',$etc,$state] as $p) if(!is_dir($p) && !mkdir($p,0750,true))throw new RuntimeException('Cannot create installation directory');
$installLock=fopen($state.'/worker.lock','c');
if(!$installLock || !flock($installLock,LOCK_EX|LOCK_NB))throw new RuntimeException('Worker is running; retry installation after it finishes');
foreach([$dest,$dest.'/src',$dest.'/bin',$etc] as $p){chgrp($p,$owner['gid']);chmod($p,0750);}
foreach(['src/Access.php','src/Sync.php','src/Runtime.php','src/Installation.php','bin/worker.php','bin/check.php','bin/uninstall.php','extension.json','LICENSE'] as $f) {copy($root.'/'.$f,$dest.'/'.$f);chown($dest.'/'.$f,0);chgrp($dest.'/'.$f,$owner['gid']);chmod($dest.'/'.$f,0640);}
if(!file_exists($etc.'/settings.php'))copy($root.'/config/settings.example.php',$etc.'/settings.php');
if(!file_exists($etc.'/token.key'))file_put_contents($etc.'/token.key',random_bytes(32));
foreach(['settings.php','token.key'] as $f){chown($etc.'/'.$f,0);chgrp($etc.'/'.$f,$owner['gid']);chmod($etc.'/'.$f,0640);}
// The schema is additive. Root MariaDB authentication remains local; no passwords in argv.
$proc=proc_open(['mariadb','dbispconfig'],[['pipe','r'],STDOUT,STDERR],$pipes);
fwrite($pipes[0],file_get_contents($root.'/sql/schema.sql'));fclose($pipes[0]);if(proc_close($proc)!==0)throw new RuntimeException('Schema installation failed');
$proc=proc_open(['mariadb','dbispconfig','-NBe','SHOW COLUMNS FROM cloudflare_sync_zone'],[['pipe','r'],['pipe','w'],STDERR],$pipes);
fclose($pipes[0]);$columnText=stream_get_contents($pipes[1]);fclose($pipes[1]);if(proc_close($proc)!==0)throw new RuntimeException('Schema inspection failed');
$columns=array_map(fn($line)=>explode("\t",$line)[0],explode("\n",trim($columnText)));
$upgrade=\ISPCloudflare\Installation::schemaUpgradeSQL($columns);
if($upgrade) {
    $proc=proc_open(['mariadb','dbispconfig'],[['pipe','r'],STDOUT,STDERR],$pipes);
    fwrite($pipes[0],implode(";\n",$upgrade).";\n");fclose($pipes[0]);if(proc_close($proc)!==0)throw new RuntimeException('Schema upgrade failed');
}
$ui='/usr/local/ispconfig/interface/web/dns/cloudflare_sync.php';
$hook='/usr/local/ispconfig/server/plugins-available/cloudflare_sync_plugin.inc.php';
foreach([$ui=>$root.'/ispconfig/cloudflare_sync.php',$hook=>$root.'/ispconfig/cloudflare_sync_plugin.inc.php'] as $target=>$source) {
    if(file_exists($target) && hash_file('sha256',$target)!==hash_file('sha256',$source))copy($target,$state.'/'.basename($target).'.'.gmdate('YmdHis').'.bak');
    copy($source,$target);chown($target,0);chgrp($target,$owner['gid']);chmod($target,0640);
}
// Migrate the first development installation without restoring an entire core file.
$menu='/usr/local/ispconfig/interface/web/dns/lib/module.conf.php';$text=file_get_contents($menu);$marker='// ispconfig-cloudflare-sync menu';
if(str_contains($text,$marker)) {
    $clean=\ISPCloudflare\Installation::migrateMenu($text);
    copy($menu,$state.'/dns-module.before-menu-migration.'.gmdate('YmdHis').'.bak');
    file_put_contents($menu,$clean);
}
$menuDir='/usr/local/ispconfig/interface/web/dns/lib/menu.d';
if(!is_dir($menuDir))mkdir($menuDir,0755,true);
$menuFile=$menuDir.'/cloudflare_sync.menu.php';
copy($root.'/ispconfig/cloudflare_sync.menu.php',$menuFile);chown($menuFile,0);chgrp($menuFile,$owner['gid']);chmod($menuFile,0640);
if(in_array('--preview-hooks',$argv,true)) {
    $link='/usr/local/ispconfig/server/plugins-enabled/cloudflare_sync_plugin.inc.php';
    if(!file_exists($link))symlink($hook,$link);
    $log='/var/log/ispconfig-cloudflare-sync.log';
    if(!file_exists($log))touch($log);chown($log,0);chmod($log,0600);
    file_put_contents('/etc/cron.d/ispconfig-cloudflare-sync',"# Preview unless root explicitly opts into scheduled writes and both writer gates.\n*/5 * * * * root /usr/bin/php /usr/local/lib/ispconfig-cloudflare-sync/bin/worker.php --scheduled --pending >> /var/log/ispconfig-cloudflare-sync.log 2>&1\n");
    chmod('/etc/cron.d/ispconfig-cloudflare-sync',0644);
    file_put_contents('/etc/logrotate.d/ispconfig-cloudflare-sync',"/var/log/ispconfig-cloudflare-sync.log {\n weekly\n rotate 4\n compress\n missingok\n notifempty\n create 0600 root root\n}\n");
}
$managed=[$ui,$hook,$menuFile];
foreach(['src/Sync.php','src/Runtime.php','src/Access.php','src/Installation.php','bin/worker.php','bin/check.php','bin/uninstall.php','extension.json','LICENSE'] as $f)$managed[]=$dest.'/'.$f;
foreach(['/etc/cron.d/ispconfig-cloudflare-sync','/etc/logrotate.d/ispconfig-cloudflare-sync'] as $f)if(is_file($f))$managed[]=$f;
$hashes=[];foreach($managed as $f)$hashes[$f]=hash_file('sha256',$f);
$metadata=json_decode(file_get_contents($root.'/extension.json'),true,512,JSON_THROW_ON_ERROR);
file_put_contents($state.'/installed.json',json_encode(['version'=>$metadata['version'],'installed_at'=>gmdate('c'),'managed_files'=>$hashes],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
chmod($state.'/installed.json',0600);
echo "Installed panel page and schema; existing settings and credentials preserved. Hooks ".(in_array('--preview-hooks',$argv,true)?'enqueue previews only':'not enabled').". Installer makes no Cloudflare DNS requests.\n";
