#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-3.0-only
"""Rootless, deterministic ISPConfig packages. No installer or network calls."""
import argparse,hashlib,json,pathlib,re,subprocess,zipfile

NATIVE_NAME='ispconfig_cloudflare_sync'
PAYLOAD=(
    'src/Sync.php','src/Runtime.php','src/Access.php','src/Installation.php',
    'bin/install.php','bin/uninstall.php','bin/check.php','bin/worker.php',
    'config/settings.example.php','ispconfig/cloudflare_sync.php',
    'ispconfig/cloudflare_sync.menu.php','ispconfig/cloudflare_sync_plugin.inc.php',
    'sql/schema.sql','LICENSE',
)
SOURCE_EXTRA=(
    'INSTALL.md','native/installer.php','tools/bootstrap_native.py','tools/build_release.py',
    'tools/native_catalog_method.txt','tools/ci.py','tools/publish_gitea.py',
    'README.md','CHANGELOG.md','docs/research.md','docs/releasing.md','docs/distribution.md','docs/access-model.md',
    'tests/run.php','tests/access.php','tests/integration.php','tests/test_native.py','tests/test_release.py',
)

def metadata(root):
    value=json.loads((root/'extension.json').read_text(encoding='utf-8'))
    if value.get('native_name')!=NATIVE_NAME or not re.fullmatch(r'(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)',value.get('version','')):
        raise ValueError('Invalid native name or numeric release version')
    return value

def read_source(root,name):
    p=root/name
    if p.is_symlink() or not p.resolve().is_relative_to(root.resolve()):raise ValueError('Source symlink/outside root: '+name)
    return p.read_text(encoding='utf-8').replace('\r\n','\n').replace('\r','\n').encode('utf-8')

def write_zip(path,entries):
    path.parent.mkdir(parents=True,exist_ok=True)
    # Stored ZIP entries avoid cross-runner zlib-version differences. Packages are small.
    with zipfile.ZipFile(path,'w',compression=zipfile.ZIP_STORED) as archive:
        for name,data in sorted(entries.items()):
            if name.startswith('/') or '..' in pathlib.PurePosixPath(name).parts:raise ValueError('Unsafe archive path')
            info=zipfile.ZipInfo(name,(1980,1,1,0,0,0));info.create_system=3;info.external_attr=0o100644<<16;info.compress_type=zipfile.ZIP_STORED
            archive.writestr(info,data)

def build_native_package(root,path,version=None):
    meta=metadata(root)
    if version is not None and version!=meta['version']:raise ValueError('Package version must match extension.json')
    entries={name:read_source(root,name) for name in PAYLOAD}
    entries['install/installer.php']=read_source(root,'native/installer.php')
    entries['install/file.list']=b'# Lifecycle class manages inventoried files; no core file replacement.\n'
    entries['version']=(meta['version']+'\n').encode()
    entries['extension.json']=(json.dumps(meta,indent=2)+'\n').encode()
    write_zip(path,entries)
    with zipfile.ZipFile(path) as archive:
        if archive.testzip() is not None:raise ValueError('Package CRC failure')
        if b'class ispconfig_cloudflare_sync_installer extends extension_installer_base' not in archive.read('install/installer.php'):raise ValueError('Native installer class missing')
    return meta

def release_notes(root,version):
    text=(root/'CHANGELOG.md').read_text(encoding='utf-8')
    match=re.search(r'^## \['+re.escape(version)+r'\] - (\d{4}-\d{2}-\d{2})\s*\n(.*?)(?=^## |\Z)',text,re.M|re.S)
    if not match or not match[2].strip():raise ValueError('CHANGELOG.md needs a dated nonempty release section for '+version)
    return match[1],match[2].strip()+'\n\nNative `.pkg` release; download the `-install.zip` bundle and follow INSTALL.md. The local catalog adapter is required on tested ISPConfig 3.3.3p2. Development packages are unsigned and require administrator confirmation. Provider DNS writes remain disabled by default.\n'

def verify_tag(root,tag):
    if tag!='v'+metadata(root)['version']:raise ValueError('Release tag must equal v'+metadata(root)['version'])
    def git(*args):return subprocess.run(['git',*args],cwd=root,capture_output=True,text=True,check=True).stdout.strip()
    if git('rev-parse','HEAD')!=git('rev-parse','--verify','refs/tags/'+tag+'^{commit}'):raise ValueError('Checkout does not match the existing tag')
    git('merge-base','--is-ancestor','HEAD','origin/main')

def asset_names(version):
    return [f'{NATIVE_NAME}-{version}.pkg',f'{NATIVE_NAME}.pkg',f'ispconfig-cloudflare-sync-{version}-bootstrap.zip',f'ispconfig-cloudflare-sync-{version}-install.zip','catalog-entry.json','SHA256SUMS']

def build_release(root,out,tag=None):
    meta=metadata(root);version=meta['version']
    if tag:verify_tag(root,tag)
    date,notes=release_notes(root,version);out.mkdir(parents=True,exist_ok=True)
    pkg=out/f'{NATIVE_NAME}-{version}.pkg';build_native_package(root,pkg)
    (out/f'{NATIVE_NAME}.pkg').write_bytes(pkg.read_bytes())
    prefix=f'ispconfig-cloudflare-sync-{version}/'
    source={prefix+name:read_source(root,name) for name in PAYLOAD+SOURCE_EXTRA}
    source[prefix+'extension.json']=(json.dumps(meta,indent=2)+'\n').encode()
    write_zip(out/f'ispconfig-cloudflare-sync-{version}-bootstrap.zip',source)
    install_names=PAYLOAD+('native/installer.php','tools/bootstrap_native.py','tools/build_release.py','tools/native_catalog_method.txt','INSTALL.md','README.md','docs/access-model.md')
    install={prefix+name:read_source(root,name) for name in install_names}
    install[prefix+'extension.json']=(json.dumps(meta,indent=2)+'\n').encode()
    write_zip(out/f'ispconfig-cloudflare-sync-{version}-install.zip',install)
    entry={'name':NATIVE_NAME,'title':'Cloudflare DNS Sync','version':version,'date':date,'license':meta['license'],'dependencies':[],'description':meta['description'],'sha256':hashlib.sha256(pkg.read_bytes()).hexdigest(),'tested_ispconfig':meta['tested_ispconfig'],'package':pkg.name,'signature_status':'unsigned'}
    (out/'catalog-entry.json').write_bytes((json.dumps(entry,indent=2)+'\n').encode())
    names=asset_names(version)
    checks=''.join(hashlib.sha256((out/name).read_bytes()).hexdigest()+'  '+name+'\n' for name in names if name!='SHA256SUMS')
    (out/'SHA256SUMS').write_bytes(checks.encode());(out/'RELEASE_NOTES.md').write_bytes(notes.encode())
    return names

def main():
    parser=argparse.ArgumentParser(description=__doc__);parser.add_argument('--output',type=pathlib.Path,default=pathlib.Path('dist'));parser.add_argument('--tag');args=parser.parse_args()
    root=pathlib.Path(__file__).resolve().parents[1];names=build_release(root,args.output,args.tag)
    print('\n'.join(str(args.output/name) for name in names))

if __name__=='__main__':main()
