<?php
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
if(PHP_SAPI!=='cli' || !function_exists('posix_geteuid') || posix_geteuid()!==0){fwrite(STDERR,"Run uninstall as root using PHP CLI\n");exit(1);}
require_once dirname(__DIR__).'/src/Installation.php';
$dest='/usr/local/lib/ispconfig-cloudflare-sync';$state='/var/lib/ispconfig-cloudflare-sync';
$manifest=json_decode(file_get_contents($state.'/installed.json'),true,512,JSON_THROW_ON_ERROR);
$allowed=['/usr/local/ispconfig/interface/web/dns/cloudflare_sync.php','/usr/local/ispconfig/interface/web/dns/lib/menu.d/cloudflare_sync.menu.php','/usr/local/ispconfig/server/plugins-available/cloudflare_sync_plugin.inc.php','/etc/cron.d/ispconfig-cloudflare-sync','/etc/logrotate.d/ispconfig-cloudflare-sync'];
foreach(['src/Sync.php','src/Runtime.php','src/Access.php','src/Installation.php','bin/worker.php','bin/check.php','bin/uninstall.php','extension.json','LICENSE'] as $f)$allowed[]=$dest.'/'.$f;
foreach(['/etc/cron.d/ispconfig-cloudflare-sync','/etc/logrotate.d/ispconfig-cloudflare-sync'] as $p)if(file_exists($p) && !isset($manifest['managed_files'][$p]))throw new RuntimeException('Rerun current installer to inventory scheduler files before uninstalling');
$paths=\ISPCloudflare\Installation::removalPlan($manifest['managed_files'],$allowed);
$link='/usr/local/ispconfig/server/plugins-enabled/cloudflare_sync_plugin.inc.php';
if(is_link($link) && readlink($link)!=='/usr/local/ispconfig/server/plugins-available/cloudflare_sync_plugin.inc.php')throw new RuntimeException('Unexpected hook symlink; review before removal');
if(!is_link($link) && file_exists($link))throw new RuntimeException('Hook is not the installed symlink; review before removal');
$report=['mode'=>in_array('--remove',$argv,true)?'remove':'dry-run','files'=>$paths,'hook_symlink'=>is_link($link),'preserved'=>['Cloudflare DNS records','database tables and mappings','encrypted tokens and key','settings','logs and installation backups']];
if(!in_array('--remove',$argv,true)){echo json_encode($report,JSON_PRETTY_PRINT).PHP_EOL;exit(0);}
$lock=fopen($state.'/worker.lock','c');
if(!$lock || !flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('Worker is running; retry uninstall after it finishes');
// Stop future scheduling before removing code. No recursive directory removal.
usort($paths,fn($a,$b)=>(str_starts_with($a,'/etc/')?0:1)<=>(str_starts_with($b,'/etc/')?0:1));
if(is_link($link) && !unlink($link))throw new RuntimeException('Cannot remove hook symlink');
foreach($paths as $p)if(!unlink($p))throw new RuntimeException('Cannot remove extension file: '.$p);
$manifest['uninstalled_at']=gmdate('c');file_put_contents($state.'/installed.json',json_encode($manifest,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
echo json_encode($report,JSON_PRETTY_PRINT).PHP_EOL;
