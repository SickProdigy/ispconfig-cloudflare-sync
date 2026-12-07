#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-3.0-only
import argparse,os,pathlib,subprocess,sys
from build_release import build_release

def main():
    parser=argparse.ArgumentParser();parser.add_argument('--tag',default='');args=parser.parse_args();root=pathlib.Path(__file__).resolve().parents[1]
    def run(*cmd):subprocess.run(cmd,cwd=root,check=True)
    run('php','-r','if (PHP_VERSION_ID < 80100 || !extension_loaded("sodium")) { fwrite(STDERR,"PHP >=8.1 with Sodium required\\n"); exit(1); }')
    for folder in ['src','bin','config','ispconfig','native','tests']:
        for path in sorted((root/folder).rglob('*.php')):run('php','-l',str(path))
    run('php','tests/run.php');run('php','tests/access.php');run(sys.executable,'-m','unittest','discover','-s','tests','-p','test_*.py')
    run('git','diff','--check');build_release(root,root/'dist',args.tag or None)
    if os.environ.get('GITHUB_OUTPUT'):
        with open(os.environ['GITHUB_OUTPUT'],'a',encoding='utf-8') as output:output.write('release_tag='+args.tag+'\n')

if __name__=='__main__':main()
