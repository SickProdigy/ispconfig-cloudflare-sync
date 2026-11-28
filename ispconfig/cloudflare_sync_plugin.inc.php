<?php
// SPDX-License-Identifier: GPL-3.0-only
class cloudflare_sync_plugin {
    public $plugin_name='cloudflare_sync_plugin';
    public $class_name='cloudflare_sync_plugin';
    public function onInstall() { return false; }
    public function onLoad() {
        global $app;
        foreach(['dns_soa_insert','dns_soa_update','dns_soa_delete','dns_rr_insert','dns_rr_update','dns_rr_delete'] as $event) $app->plugins->registerEvent($event,$this->plugin_name,'queue');
    }
    public function queue($event,$data) {
        global $app;
        $row=str_ends_with($event,'_delete')?$data['old']:$data['new'];
        $id=str_starts_with($event,'dns_soa_')?(int)$row['id']:(int)$row['zone'];
        if($event==='dns_rr_update' && (int)($data['old']['zone']??0)>0 && (int)$data['old']['zone']!==$id) {
            $app->db->query('UPDATE cloudflare_sync_zone SET pending=1,generation=generation+1,last_status=? WHERE soa_id=?','DNS record moved; preview queued',(int)$data['old']['zone']);
        }
        if($id<=0)return;
        $app->db->query('UPDATE cloudflare_sync_zone SET pending=1,generation=generation+1,last_status=? WHERE soa_id=?','DNS change queued for preview',$id);
    }
}
