# Install Cloudflare DNS Sync for ISPConfig

Use the versioned **-install.zip** asset for a minimal installation bundle. This ZIP is not an uploadable ISPConfig package. The separate `.pkg` asset is the native ZIP-format package.

Tested with ISPConfig 3.3.3p2 on a single server. Requires Python 3.9+, PHP 8.1+ with cURL, Sodium and MySQLi. Back up ISPConfig and its database before installation. This is an early development release; provider writes are disabled by default and explicit connection delegation is not implemented yet.

1. Download the release install ZIP and SHA256SUMS. Verify the ZIP checksum, then extract on the ISPConfig server.
2. Log in as root through your SSH terminal and enter the extracted directory:

```sh
cd ispconfig-cloudflare-sync-0.2.1
python3 tools/bootstrap_native.py
```

The bootstrap registers a local catalog entry and narrowly patches two native extension manager classes, with backups. It preserves the official catalog and checksum/signature verification. Unknown core layouts are refused. This is not an official ISPConfig catalog entry; there is no generic ZIP upload step.

3. In ISPConfig open System > Available Extensions. Install Cloudflare DNS Sync, reviewing the unsigned-package confirmation. Allow the native backend to process the job.
4. Confirm it appears under Installed Extensions, then open DNS > Cloudflare > DNS Sync.
5. Configure a zone-scoped token and preview first. Installing or saving configuration does not enable Cloudflare DNS writes. Review README.md and docs/access-model.md before use.

Disable/remove through Installed Extensions. Tokens, keys, mappings and provider DNS are preserved. Before an ISPConfig core upgrade, back up the server; afterward check adapter compatibility and reapply the reviewed bootstrap if necessary. Actual core-upgrade compatibility and full reseller/delegation acceptance remain unverified.

The install bundle includes extension source, GPLv3 license, native lifecycle code and the bootstrap files it needs. It excludes tests, CI, release publishing helpers and operator data. The larger bootstrap ZIP includes development/release material.
