<?php
// SPDX-License-Identifier: GPL-3.0-only
class ispconfig_cloudflare_sync_installer extends extension_installer_base {
    private bool $keepDisabled=false;
    private function root(): string { return dirname(__DIR__); }
    private function run(string $script,array $options=[]): void {
        $process=proc_open(array_merge([PHP_BINARY,$this->root().'/bin/'.$script],$options),[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
        if(!is_resource($process))throw new RuntimeException('Cannot start extension lifecycle command');
        fclose($pipes[0]);$output=stream_get_contents($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
        if(proc_close($process)!==0)throw new RuntimeException('Cloudflare extension lifecycle failed: '.trim($error?:$output));
    }
    public function install($name=null) { $this->run('install.php');return true; }
    public function update($name=null) {
        $this->keepDisabled=!is_file($this->root().'/active');
        $this->run('install.php');
        if($this->keepDisabled)$this->run('uninstall.php',['--remove']);
        return true;
    }
    public function enable($name=null) {
        if($this->keepDisabled)return true;
        $this->run('install.php',['--preview-hooks']);
        if(!touch($this->root().'/active'))throw new RuntimeException('Cannot set native active state');
        return true;
    }
    public function disable($name=null) {
        $this->run('uninstall.php',['--remove']);
        if(is_file($this->root().'/active') && !unlink($this->root().'/active'))throw new RuntimeException('Cannot clear native active state');
        return true;
    }
    public function uninstall($name=null) { $this->run('uninstall.php',['--remove']);return true; }
}
