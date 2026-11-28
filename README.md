# Cloudflare DNS Sync for ISPConfig

GNU GPLv3 extension providing Cloudflare DNS synchronization and per-record proxy controls. Install and manage it through **System → Available Extensions / Installed Extensions**. Its configuration page is **DNS → Cloudflare → DNS Sync**.

## Native manager integration

Tested on ISPConfig **3.3.3p2**, PHP **8.4**, Python 3 and MariaDB, with the panel and DNS worker on the same server. The native extension identifier is `ispconfig_cloudflare_sync`.

This ISPConfig build hard-codes its official extension catalog. A **one-time local catalog adapter** is therefore required: it preserves the official catalog and adds this root-managed package. The adapter makes explicit, backed-up changes to the interface and server extension-installer classes. This is not an official ISPConfig repository listing or an unmodified-core integration.

Once bootstrapped, installation is performed by ISPConfig's real administrator form, remote-action queue, package checksum/signature checks and installer callbacks. Installed status comes from the native scanner. There are no fabricated installed rows or replacements for the native management screens.

Download the versioned **-install.zip** release asset and follow [INSTALL.md](INSTALL.md). The `.pkg` is the native package; the install ZIP includes the required catalog bootstrap.

## Install

Run these commands **on the ISPConfig server as root**, from this source checkout:

```sh
python3 tools/bootstrap_native.py
```

This builds a `.pkg`, places it in a root-protected local package cache, validates the supported native code layout and installs the local catalog adapter. It does **not** install the extension or change Cloudflare DNS. It keeps the official catalog entries intact.

Then use the panel:

1. Open **System → Available Extensions**.
2. Select **Cloudflare DNS Sync → Install Extension** and choose the server.
3. This development package is unsigned. Review and explicitly accept ISPConfig's unsigned-package confirmation for this package. Checksums are still enforced; official package signature verification is not disabled.
4. Submit the install. The native backend processes it, normally within a minute.
5. Confirm the extension appears under **Installed Extensions**, then open **DNS → Cloudflare → DNS Sync**.

PHP cURL, Sodium and MySQLi are required. Installation is preview-only by default. **Active** in Installed Extensions means the add-on is enabled; it does not mean provider DNS writes are enabled.

## Configure domains and proxy status

Administrators, resellers and clients see only zones they may update through ISPConfig's native DNS permissions, including delegated groups. Every configuration request rechecks access and validates a session-bound form token.

For each zone, supply its Cloudflare zone ID and an appropriately scoped API token. Use Zone Read and DNS Read for previews; later synchronization also requires DNS Edit. Tokens are encrypted and never displayed again. Scope customer credentials to their own zones.

A, AAAA and CNAME records have three proxy choices:

- **Keep existing / default DNS-only**
- **Proxied (orange cloud)**
- **DNS-only (grey cloud)**

Keep mail-server hostnames DNS-only. MX, TXT and other unsupported types do not receive proxy controls. Preferences save with the mapping and appear in previews; they never bypass ownership or writer controls.

A, AAAA, CNAME, MX, TXT, non-apex NS, CAA and SRV synchronization is implemented. SOA and apex NS remain provider-owned. Unsupported types block apply. Proxied records use automatic TTL; other managed records follow the configured ISPConfig TTL.

Existing Cloudflare records remain **unmanaged** until explicitly adopted. Previews list candidate ISPConfig/provider IDs and exact-match eligibility. Adoption requires matching record contents and effective TTL; it changes local tracking only. No whole-zone replacement is performed. Only explicitly tracked record IDs may be updated or removed, and unrelated records, comments and proxy settings are preserved unless deliberately changed.

## Enable, disable, remove and update

Use **System → Installed Extensions** to edit Active, remove the extension, or apply an available update. These controls run native lifecycle jobs.

- **Disable** removes the integration's panel entry, hooks, worker schedule and managed code. The native package stays installed and can be enabled again.
- **Enable** reinstalls the integration in preview mode and marks the native package active.
- **Remove** removes the native package and Installed Extensions entry. It remains available from the configured local catalog for reinstalling.
- These actions preserve the encryption key, settings, token mappings, proxy preferences and logs. **Cloudflare DNS records are not deleted.** No destructive data-purge action is supplied.
- Lifecycle helpers refuse unexpected paths, symlinks, modified managed files and removal while the worker is running. They do not recursively delete service directories.

To offer a newer release, update this checkout and run `python3 tools/bootstrap_native.py` again. The source version must match `extension.json`. The panel then offers that version through its native Update control. The local catalog does not automatically fetch Git commits or publish packages publicly.

After changing enabled status, switch away from DNS and back to refresh ISPConfig's session-cached sidebar.

## ISPConfig core updates

Actual ISPConfig core-upgrade compatibility is **not yet tested**. A core update can replace the local catalog adapter. After updating ISPConfig, run:

```sh
php /usr/local/lib/ispconfig-cloudflare-sync/bin/check.php
```

The checker reports missing/changed add-on files, adapter markers, key permissions, hooks, schedule and writer state. If a core update removed the adapter, review the new ISPConfig code and rerun `tools/bootstrap_native.py`; it refuses unknown method layouts rather than guessing where to patch. Preserve the source checkout for recovery.

## Production DNS activation

The worker's installed cron command generates previews every five minutes. Native install/enable does not opt into DNS writes.

Before production activation, test create/update/delete against a dedicated non-production Cloudflare zone; preserve a fresh DNS snapshot; review adoption and proposed changes; and coordinate **one DNS writer**, including any old DirectAdmin sync.

A root operator must explicitly set both `allow_writes` and `single_writer_confirmed` to boolean `true` in `/etc/ispconfig-cloudflare-sync/settings.php`, enable the individual mapping, and run:

```sh
php /usr/local/lib/ispconfig-cloudflare-sync/bin/worker.php --apply --confirm-single-writer
```

The native ISPConfig zone must also be active. The scheduled command remains preview-only unless deliberately changed. A partially applied provider plan is possible because Cloudflare does not provide a transaction across these individual calls; successful operations are tracked, and conflicts stop rather than overwriting unknown changes. Review failures before retrying. No automatic DNS rollback is implemented.

## Validation and recovery

```sh
php tests/run.php
python3 -m unittest discover -s tests -p 'test_native.py'
```

Validation includes 57 PHP assertions, adapter transformation tests, authenticated panel ownership checks and an actual native GUI install/disable/enable/uninstall/reinstall/update cycle. A real reseller login and live provider write lifecycle remain acceptance work; delegated-group authorization calculations and client boundaries have been tested.

Back up `dbispconfig`, `/etc/ispconfig-cloudflare-sync`, `/var/lib/ispconfig-cloudflare-sync`, `/usr/local/lib/ispconfig-cloudflare-sync` and `/usr/local/ispconfig` together. The database and encryption key must match. The native manager's package directory, local catalog, package cache and lifecycle manifests must be preserved for recovery.

The catalog adapter remains after extension removal so the package stays available for reinstall. It does not replace or override official catalog names. See [design and compatibility](docs/research.md) for the exact boundaries and the earlier [hosting DNS issue](/sickprodigy/racknerd-hosting-move/issues/3).

## Automated version builds

Gitea and GitHub workflows validate changes and build native packages. Pushing a matching `vX.Y.Z` tag publishes the native versioned/latest-name `.pkg`, bootstrap bundle, catalog metadata and checksums to that forge’s release page. See [release instructions](docs/releasing.md) and [ISPConfig distribution options](docs/distribution.md). These builds do not install packages, modify DNS, change repository visibility or submit anything upstream.

## License

GNU General Public License version 3 only (`GPL-3.0-only`). See [LICENSE](LICENSE).

Cloudflare credential ownership and delegation must follow the [access model](docs/access-model.md). Explicit connection delegation is tracked implementation work, not a shipped 0.2.1 feature.
