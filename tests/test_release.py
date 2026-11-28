# SPDX-License-Identifier: GPL-3.0-only
import hashlib,importlib,pathlib,sys,tempfile,unittest,zipfile,json,urllib.error
from unittest import mock
ROOT=pathlib.Path(__file__).resolve().parents[1]
sys.path.insert(0,str(ROOT/'tools'))
builder=importlib.import_module('build_release');publisher=importlib.import_module('publish_gitea')

class ReleaseTests(unittest.TestCase):
    def test_reproducible_and_complete(self):
        with tempfile.TemporaryDirectory() as temp:
            a=pathlib.Path(temp)/'a';b=pathlib.Path(temp)/'b';names=builder.build_release(ROOT,a);builder.build_release(ROOT,b)
            for name in names:self.assertEqual((a/name).read_bytes(),(b/name).read_bytes(),name)
            version=builder.metadata(ROOT)['version']
            with zipfile.ZipFile(a/f'{builder.NATIVE_NAME}-{version}.pkg') as z:
                self.assertEqual(z.read('version').decode().strip(),version)
                self.assertIn('install/installer.php',z.namelist());self.assertIn('install/file.list',z.namelist());self.assertIn('LICENSE',z.namelist())
                self.assertFalse(any(n.startswith(('private/','secrets/','.git/','tests/')) for n in z.namelist()))
                self.assertTrue(all(i.date_time==(1980,1,1,0,0,0) for i in z.infolist()))
            with zipfile.ZipFile(a/f'ispconfig-cloudflare-sync-{version}-bootstrap.zip') as z:
                self.assertTrue(any(n.endswith('/tools/bootstrap_native.py') for n in z.namelist()))
                self.assertTrue(any(n.endswith('/tools/build_release.py') for n in z.namelist()))
                self.assertFalse(any('/private/' in n or '/secrets/' in n for n in z.namelist()))
            with zipfile.ZipFile(a/f'ispconfig-cloudflare-sync-{version}-install.zip') as z:
                self.assertIn(f'ispconfig-cloudflare-sync-{version}/INSTALL.md',z.namelist())
                self.assertFalse(any('/tests/' in n or '/.github/' in n or '/private/' in n for n in z.namelist()))
                extracted=pathlib.Path(temp)/'extracted';z.extractall(extracted)
                builder.build_native_package(extracted/f'ispconfig-cloudflare-sync-{version}',pathlib.Path(temp)/'extracted.pkg')
                self.assertEqual((pathlib.Path(temp)/'extracted.pkg').read_bytes(),(a/f'{builder.NATIVE_NAME}-{version}.pkg').read_bytes())
            for line in (a/'SHA256SUMS').read_text().splitlines():
                digest,name=line.split('  ',1);self.assertEqual(hashlib.sha256((a/name).read_bytes()).hexdigest(),digest)
    def test_version_override_rejected(self):
        with tempfile.TemporaryDirectory() as temp:
            with self.assertRaises(ValueError):builder.build_native_package(ROOT,pathlib.Path(temp)/'bad.pkg','999.0.0')
    def test_bad_tag_rejected_before_git(self):
        with self.assertRaises(ValueError):builder.verify_tag(ROOT,'v999.0.0')
    def test_release_retries_only_owned_asset_names(self):
        with tempfile.TemporaryDirectory() as temp:
            fixture=pathlib.Path(temp)
            # Use the real build inputs, with an isolated publication output.
            out=fixture/'dist';builder.build_release(ROOT,out)
            (fixture/'extension.json').write_bytes((ROOT/'extension.json').read_bytes())
            calls=[]
            def request(method,path,data=None,content_type='application/json'):
                calls.append((method,path,data))
                if path.startswith('/releases/tags/'):return {'id':1}
                if method=='GET' and path.endswith('/assets'):return [{'id':2,'name':'unrelated.txt'},{'id':3,'name':'SHA256SUMS'}]
                return {}
            with mock.patch.object(publisher,'verify_tag'):
                count=publisher.publish(fixture,'https://forge.invalid/api/v1','owner/repo','synthetic','v'+builder.metadata(ROOT)['version'],request)
            self.assertEqual(count,6);self.assertTrue(any(p.endswith('/assets/3') for m,p,_ in calls if m=='DELETE'))
            self.assertFalse(any(p.endswith('/assets/2') for m,p,_ in calls if m=='DELETE'))
            self.assertEqual(calls[-1][2]['draft'],False)
    def test_partial_checksums_rejected(self):
        with tempfile.TemporaryDirectory() as temp:
            fixture=pathlib.Path(temp);builder.build_release(ROOT,fixture/'dist');(fixture/'extension.json').write_bytes((ROOT/'extension.json').read_bytes());(fixture/'dist/SHA256SUMS').write_text('')
            with mock.patch.object(publisher,'verify_tag'):
                with self.assertRaises(ValueError):publisher.publish(fixture,'https://forge.invalid/api/v1','owner/repo','synthetic','v0.2.1',mock.Mock())
    def test_failed_first_upload_stays_draft(self):
        with tempfile.TemporaryDirectory() as temp:
            fixture=pathlib.Path(temp);builder.build_release(ROOT,fixture/'dist');(fixture/'extension.json').write_bytes((ROOT/'extension.json').read_bytes());calls=[]
            def request(method,path,data=None,content_type='application/json'):
                calls.append((method,path,data))
                if path.startswith('/releases/tags/'):raise urllib.error.HTTPError(path,404,'not found',{},None)
                if method=='POST' and path=='/releases':return {'id':9}
                if method=='GET' and path.endswith('/assets'):return []
                raise RuntimeError('synthetic upload failure')
            with mock.patch.object(publisher,'verify_tag'):
                with self.assertRaises(RuntimeError):publisher.publish(fixture,'https://forge.invalid/api/v1','owner/repo','synthetic','v0.2.1',request)
            self.assertTrue(next(d for m,p,d in calls if m=='POST' and p=='/releases')['draft'])
            self.assertFalse(any(m=='PATCH' for m,p,d in calls))
    def test_auth_error_does_not_create_release(self):
        with tempfile.TemporaryDirectory() as temp:
            fixture=pathlib.Path(temp);builder.build_release(ROOT,fixture/'dist');(fixture/'extension.json').write_bytes((ROOT/'extension.json').read_bytes());request=mock.Mock(side_effect=urllib.error.HTTPError('https://forge.invalid',401,'unauthorized',{},None))
            with mock.patch.object(publisher,'verify_tag'):
                with self.assertRaises(urllib.error.HTTPError):publisher.publish(fixture,'https://forge.invalid/api/v1','owner/repo','synthetic','v0.2.1',request)
            self.assertEqual(request.call_count,1)

if __name__=='__main__':unittest.main()
