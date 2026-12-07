#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-3.0-only
"""Opt-in native manager adapter for the tested ISPConfig 3.3.3p2 layout.

Keeps the official catalog and signature checks; adds one root-managed local package.
Does not install the extension or change provider DNS. The administrator installs in UI.
"""
import argparse,datetime,hashlib,json,os,pathlib,re,subprocess

def catalog_patch(text,fragment):
    if '// BEGIN ispconfig-local-extension-catalog' in text:return text
    needle='public function getRepoExtensions() {'
    if text.count(needle)!=1:raise RuntimeError('Unrecognized native catalog method; refuse core edit')
    return text.replace(needle,fragment+'\n\tprivate function getVendorRepoExtensions() {',1)

def download_patch(text):
    if '// BEGIN ispconfig-local-package' in text:return text
    start='\t\t// Download the extension using php curl'
    end='\t\t// Check if the file was downloaded successfully'
    if text.count(start)!=1 or text.count(end)!=1:raise RuntimeError('Unrecognized native downloader; refuse core edit')
    a=text.index(start);b=text.index(end,a)
    prefix='''        // BEGIN ispconfig-local-package
        if(isset($repo_extension['_local_package'])) {
            $local=$repo_extension['_local_package'];
            if(!preg_match('~^/var/lib/ispconfig-cloudflare-sync/packages/ispconfig_cloudflare_sync-[0-9A-Za-z._-]+\\.pkg$~D',$local) || !is_file($local) || is_link($local) || fileowner($local)!==0 || (fileperms($local)&0022)!==0) {
                $this->addError('Invalid root-managed local package');return false;
            }
            $package_file=$ext_dir.'/'.$name.'.pkg';
            if(!copy($local,$package_file)){$this->addError('Cannot stage local package');return false;}
            $http_code=200;
        } else {
'''
    return text[:a]+prefix+text[a:b]+"        }\n        // END ispconfig-local-package\n\n"+text[b:]

def inventory_retention_patch(text):
    marker='// BEGIN ispconfig-extension-inventory-retention'
    old="$app->dbmaster->query('DELETE FROM `monitor_data` WHERE `server_id` = ? AND `created` < UNIX_TIMESTAMP() - 172800', $conf['server_id']);"
    new="$app->dbmaster->query('DELETE FROM `monitor_data` WHERE `server_id` = ? AND `created` < UNIX_TIMESTAMP() - 172800 AND `type` <> ?', $conf['server_id'], 'extensions');"
    if marker in text:
        if text.count(new)!=1 or old in text:raise RuntimeError('Changed inventory retention guard; review before replacing')
        return text
    if text.count(old)!=1:raise RuntimeError('Unrecognized native monitor cleanup; refuse core edit')
    return text.replace(old,marker+'\n\t\t'+new+'\n\t\t// END ispconfig-extension-inventory-retention',1)

def main():
    parser=argparse.ArgumentParser();parser.add_argument('--version');args=parser.parse_args()
    if os.geteuid()!=0:raise RuntimeError('Run as root')
    root=pathlib.Path(__file__).resolve().parents[1]
    metadata=json.loads((root/'extension.json').read_text())
    args.version=args.version or metadata['version']
    if not re.fullmatch(r'[0-9]+\.[0-9]+\.[0-9]+',args.version) or args.version!=metadata['version']:raise RuntimeError('Version must match numeric extension.json release version')
    state=pathlib.Path('/var/lib/ispconfig-cloudflare-sync');state.mkdir(exist_ok=True,mode=0o750)
    gid=__import__('pwd').getpwnam('ispconfig').pw_gid
    package_dir=state/'packages';package_dir.mkdir(exist_ok=True,mode=0o750)
    for p in [state,package_dir]:os.chown(p,0,gid);p.chmod(0o750)
    package=package_dir/f'ispconfig_cloudflare_sync-{args.version}.pkg'
    building=package.with_suffix('.pkg.partial')
    # Imported here so adapter transformation tests need no CLI import-path changes.
    from build_release import build_native_package
    build_native_package(root,building,args.version)
    os.chown(building,0,gid);building.chmod(0o640);os.replace(building,package)
    fragment=(root/'tools/native_catalog_method.txt').read_text()
    targets=[pathlib.Path('/usr/local/ispconfig/interface/lib/classes/extension_installer.inc.php'),pathlib.Path('/usr/local/ispconfig/server/lib/classes/extension_installer.inc.php')]
    targets.append(pathlib.Path('/usr/local/ispconfig/server/lib/classes/cron.d/200-logfiles.inc.php'))
    staged=[];stamp=datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%SZ')
    for target in targets:
        original=target.read_bytes()
        if target.name=='200-logfiles.inc.php':text=inventory_retention_patch(original.decode())
        else:
            text=catalog_patch(original.decode(),fragment)
            if '/server/' in str(target):text=download_patch(text)
        temp=target.with_name(target.name+'.cloudflare-new');temp.write_bytes(text.encode())
        check=subprocess.run(['php','-l',str(temp)],capture_output=True,text=True)
        if check.returncode:temp.unlink();raise RuntimeError(check.stdout+check.stderr)
        staged.append((target,temp,original))
    for target,temp,original in staged:
        if target.read_bytes()!=temp.read_bytes():
            component='interface' if '/interface/' in str(target) else 'server'
            backup=state/(component+'-'+target.name+'.'+stamp+'.bak');backup.write_bytes(original);backup.chmod(0o600)
            st=target.stat();os.chown(temp,st.st_uid,st.st_gid);temp.chmod(st.st_mode&0o777);os.replace(temp,target)
        else:temp.unlink()
    catalog=pathlib.Path('/etc/ispconfig-cloudflare-sync/native-catalog.json')
    catalog.parent.mkdir(exist_ok=True,mode=0o750);os.chown(catalog.parent,0,gid);catalog.parent.chmod(0o750)
    entry=dict(name='ispconfig_cloudflare_sync',title='Cloudflare DNS Sync',version=args.version,date=str(datetime.date.today()),description='Cloudflare DNS sync with per-record proxy controls; preview by default.',license='GPL-3.0-only',dependencies=[],postinstall_info='Configure zones under DNS / Cloudflare / DNS Sync. New installations default to previews; existing writer settings are preserved.',sha256=hashlib.sha256(package.read_bytes()).hexdigest(),_local_package=str(package))
    pending=catalog.with_suffix('.json.new');pending.write_text(json.dumps([entry],indent=2)+'\n');os.chown(pending,0,gid);pending.chmod(0o640);os.replace(pending,catalog)
    print(json.dumps(dict(catalog_ready=True,version=args.version,package_bytes=package.stat().st_size,official_catalog_preserved=True,native_inventory_retention_guard=True,installer_run=False,unsigned_package_requires_admin_confirmation=True)))

if __name__=='__main__':main()
