# Install Cloudflare DNS Sync for ISPConfig

Use the versioned **-install.zip** asset for a minimal installation bundle. This ZIP is not an uploadable ISPConfig package. The separate `.pkg` asset is the native ZIP-format package.

Tested with ISPConfig 3.3.3p2 on a single server. Requires Python 3.9+, PHP 8.1+ with cURL, Sodium and MySQLi. Back up ISPConfig and its database before installation. This is an early development release; provider writes are disabled by default. Existing per-zone token mappings must be explicitly reauthorized after upgrading.

1. Download the release install ZIP and SHA256SUMS. Verify the ZIP checksum, then extract on the ISPConfig server.
2. Log in as root through your SSH terminal and enter the extracted directory:

```sh
cd ispconfig-cloudflare-sync-0.3.2
python3 tools/bootstrap_native.py
```

The bootstrap registers a local catalog entry and narrowly patches two native extension manager classes plus the tested core’s monitor-inventory cleanup, with backups. It preserves the official catalog and checksum/signature verification. The cleanup guard retains genuine native extension inventory while ordinary monitor metrics still expire; it does not create installed rows. Unknown core layouts are refused. This is not an official ISPConfig catalog entry; there is no generic ZIP upload step.

3. In ISPConfig open System > Available Extensions. Install Cloudflare DNS Sync, reviewing the unsigned-package confirmation. Allow the native backend to process the job.
4. Confirm it appears under Installed Extensions, then open DNS > Cloudflare > DNS Sync.
5. Create your own labeled connection and supply its appropriately scoped API token. Select a native DNS zone, choose your connection and explicitly bind its Cloudflare zone ID. Administrators and resellers may grant selected subordinate accounts access to that binding. Delegates select their explicit share and cannot retrieve tokens or change grants.
6. Save the zone mapping and review its preview. For existing Cloudflare Auto TTL records, explicitly select Auto TTL before exact adoption. Saving does not call Cloudflare inline. The background worker previews unless the explicit server, native-zone and mapping write gates are enabled. Existing writer preferences survive updates and disable/remove; re-enabling can resume previously authorized automation. Review README.md and docs/access-model.md before use.

Disable/remove through Installed Extensions. Tokens, keys, mappings and provider DNS are preserved. Before an ISPConfig core upgrade, back up the server; afterward check adapter compatibility and reapply the reviewed bootstrap if necessary. Actual ISPConfig core-upgrade compatibility remains unverified. Native role/delegation, live dedicated-zone provider writes and managed-scheduler acceptance passed.

The install bundle includes extension source, GPLv3 license, native lifecycle code and the bootstrap files it needs. It excludes tests, CI, release publishing helpers and operator data. The larger bootstrap ZIP includes development/release material.
