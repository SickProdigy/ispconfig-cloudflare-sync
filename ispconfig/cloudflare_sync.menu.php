<?php
// SPDX-License-Identifier: GPL-3.0-only
// Loaded by ISPConfig's native DNS menu.d extension mechanism.
$module['nav'][] = [
    'title'=>'Cloudflare', 'open'=>1,
    'items'=>[['title'=>'DNS Sync','target'=>'content','link'=>'dns/cloudflare_sync.php','html_id'=>'cloudflare_sync']],
];
