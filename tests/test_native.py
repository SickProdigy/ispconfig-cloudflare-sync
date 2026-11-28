# SPDX-License-Identifier: GPL-3.0-only
import importlib.util,pathlib,unittest
root=pathlib.Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('bootstrap',root/'tools/bootstrap_native.py')
bootstrap=importlib.util.module_from_spec(spec);spec.loader.exec_module(bootstrap)
fragment=(root/'tools/native_catalog_method.txt').read_text()

class NativeCatalogTests(unittest.TestCase):
    def test_catalog_preserves_vendor_method(self):
        source='class Test { public function getRepoExtensions() { return ["official"]; } }'
        result=bootstrap.catalog_patch(source,fragment)
        self.assertIn('return ["official"];',result)
        self.assertEqual(result.count('public function getRepoExtensions()'),1)
        self.assertIn('private function getVendorRepoExtensions()',result)
        self.assertIn('in_array($entry[\'name\'],$names,true)',result)
    def test_catalog_idempotent(self):
        result=bootstrap.catalog_patch('public function getRepoExtensions() {}',fragment)
        self.assertEqual(bootstrap.catalog_patch(result,fragment),result)
    def test_unknown_core_refused(self):
        with self.assertRaises(RuntimeError):bootstrap.catalog_patch('unknown layout',fragment)
    def test_local_package_keeps_verification(self):
        original='\t\t// Download the extension using php curl\nHTTP_DOWNLOAD();\n\t\t// Check if the file was downloaded successfully\nVERIFY_CHECKSUM_AND_SIGNATURE();'
        result=bootstrap.download_patch(original)
        self.assertIn('HTTP_DOWNLOAD();',result)
        self.assertIn('VERIFY_CHECKSUM_AND_SIGNATURE();',result)
        self.assertIn('fileowner($local)!==0',result)
        self.assertEqual(bootstrap.download_patch(result),result)
    def test_unknown_downloader_refused(self):
        with self.assertRaises(RuntimeError):bootstrap.download_patch('unknown layout')

if __name__=='__main__':unittest.main()
