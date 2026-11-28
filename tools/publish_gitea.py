#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-3.0-only
"""Publish only the known, checksum-verified release assets to the current Gitea repo."""
import hashlib,json,os,pathlib,re,urllib.error,urllib.parse,urllib.request,uuid
from build_release import metadata,asset_names,verify_tag

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args,**kwargs):return None

def publish(root,api,repository,token,tag,request=None):
    verify_tag(root,tag);version=metadata(root)['version'];out=root/'dist';names=asset_names(version)
    checked=set()
    for line in (out/'SHA256SUMS').read_text().splitlines():
        digest,name=line.split('  ',1)
        if name not in names or name=='SHA256SUMS' or hashlib.sha256((out/name).read_bytes()).hexdigest()!=digest:raise ValueError('Release checksum mismatch')
        checked.add(name)
    if checked!=set(names)-{'SHA256SUMS'}:raise ValueError('Incomplete release checksums')
    if not re.fullmatch(r'[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+',repository):raise ValueError('Invalid repository')
    base=api.rstrip('/')+'/repos/'+repository
    opener=urllib.request.build_opener(NoRedirect())
    if request is None:
        def request(method,path,data=None,content_type='application/json'):
            body=json.dumps(data).encode() if isinstance(data,dict) else data
            req=urllib.request.Request(base+path,data=body,method=method,headers={'Authorization':'token '+token,'Content-Type':content_type})
            with opener.open(req,timeout=90) as response:
                raw=response.read();return json.loads(raw) if raw else None
    try:release=request('GET','/releases/tags/'+tag)
    except urllib.error.HTTPError as exc:
        code=exc.code;exc.close()
        if code!=404:raise
        release=request('POST','/releases',{'tag_name':tag,'name':'Cloudflare DNS Sync '+tag,'body':(out/'RELEASE_NOTES.md').read_text(),'draft':True,'prerelease':False})
    rid=str(int(release['id']));assets=request('GET','/releases/'+rid+'/assets')
    for name in names:
        for asset in assets:
            if asset['name']==name:request('DELETE','/releases/'+rid+'/assets/'+str(int(asset['id'])))
        boundary='ispconfig-'+uuid.uuid4().hex
        data=('--'+boundary+'\r\nContent-Disposition: form-data; name="attachment"; filename="'+name+'"\r\nContent-Type: application/octet-stream\r\n\r\n').encode()+(out/name).read_bytes()+('\r\n--'+boundary+'--\r\n').encode()
        request('POST','/releases/'+rid+'/assets?name='+urllib.parse.quote(name),data,'multipart/form-data; boundary='+boundary)
    request('PATCH','/releases/'+rid,{'name':'Cloudflare DNS Sync '+tag,'body':(out/'RELEASE_NOTES.md').read_text(),'draft':False,'prerelease':False})
    return len(names)

if __name__=='__main__':
    root=pathlib.Path(__file__).resolve().parents[1]
    token=os.environ.get('GITEA_TOKEN','');tag=os.environ.get('RELEASE_TAG','')
    if not token:raise SystemExit('Missing Gitea workflow token')
    try:count=publish(root,os.environ['GITEA_API_URL'],os.environ['REPOSITORY'],token,tag)
    except urllib.error.HTTPError as exc:raise SystemExit('Gitea release API failed (HTTP '+str(exc.code)+'); no response body or token logged')
    print('Published '+str(count)+' assets for '+tag)
