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

Create a labeled connection with your own appropriately scoped API token, then explicitly bind its Cloudflare zone ID to each authorized native DNS zone. Administrators and resellers may grant selected subordinate accounts use of a binding. A parent cannot inherit a customer’s token, and a delegate cannot retrieve credentials, change grants or enumerate unrelated provider zones. Use Zone Read and DNS Read for previews; synchronization also requires DNS Edit. Tokens are encrypted and never displayed again.

Credential replacement, disabling, grant changes and ownership transfers invalidate affected queued mappings. The worker rechecks current CP-user/native permissions and credential consent for previews and each provider operation. After upgrading from 0.2.1, explicitly create owned connections and reauthorize mappings; old per-zone tokens are preserved but never assigned an inferred owner.

A, AAAA and CNAME records have three proxy choices:

- **Keep existing / default DNS-only**
- **Proxied (orange cloud)**
- **DNS-only (grey cloud)**

Keep mail-server hostnames DNS-only. MX, TXT and other unsupported types do not receive proxy controls. Preferences save with the mapping and appear in previews; they never bypass ownership or writer controls.

A, AAAA, CNAME, MX, TXT, non-apex NS, CAA and SRV synchronization is implemented. SOA and apex NS remain provider-owned. Unsupported types block apply. Proxied records use automatic TTL. Other records use the ISPConfig TTL unless you explicitly choose **Cloudflare Auto** for that record. This preserves Cloudflare’s [automatic TTL setting](https://developers.cloudflare.com/api/resources/dns/subresources/records/methods/create/) without writing a one-second TTL into native DNS. Auto TTL is an explicit provider preference, not an assumed equivalence to the local TTL.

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

For a bounded operator acceptance run, add `--zone=SOA_ID --records=RR_ID,RR_ID`. The worker refuses the whole write plan if it includes any other native record ID. These limits do not bypass permissions, adoption, drift checks or global writer gates.

The native ISPConfig zone must also be active. The managed scheduled command stays preview-only by default. After the same acceptance and single-writer checks, root can additionally set `scheduled_writes` to boolean `true` in the settings file. With both global writer gates also true, it applies queued changes to enabled mappings in active zones. Missing or non-boolean consent keeps previews; disabling either global writer gate prevents writes. No cron edit is needed; native disable/removal controls the managed schedule. A partially applied provider plan is possible because Cloudflare does not provide a transaction across these individual calls; successful operations are tracked, and conflicts stop rather than overwriting unknown changes. Review failures before retrying. No automatic DNS rollback is implemented.

## Validation and recovery

```sh
php tests/run.php
python3 -m unittest discover -s tests -p 'test_native.py'
```

Validation includes PHP planner/credential-policy tests, adapter/release tests and an isolated MariaDB integration suite using the installed native permission class. The suite uses the actual native database and permission wrappers and checks grant revocation, queued jobs, credential replacement, ownership changes and operation/revocation locking without provider requests or production-table changes. The installed native permission/database wrappers passed 45 isolated integration assertions. Twenty-five checks using real administrator, reseller and client logins passed, including ownership, explicit sharing, revocation, forged IDs, onward-sharing denial and rejection of missing CSRF tokens. Native upgrade, disable, remove, reinstall and enable paths were exercised; the corrected candidate preserves connection/grant/preferences data and its encryption key across disable/enable. All temporary native test accounts, zones, records and fake connections were removed. A live dedicated-zone acceptance run also passed exact adoption, create/update/delete, per-record proxy on/off, explicit Auto TTL, idempotency, disabled-mapping and inactive-zone write gates. Its temporary records and native zone were removed, and the provider zone was empty again. Production activation still requires the operator checks above.

On an ISPConfig test server, root may run `php tests/integration.php`. It creates an explicitly named isolated scratch schema using local MariaDB root socket authentication, makes no provider requests, and removes its scratch schema and fake encryption key after success. Failures retain scratch evidence for review.

Back up `dbispconfig`, `/etc/ispconfig-cloudflare-sync`, `/var/lib/ispconfig-cloudflare-sync`, `/usr/local/lib/ispconfig-cloudflare-sync` and `/usr/local/ispconfig` together. The database and encryption key must match. The native manager's package directory, local catalog, package cache and lifecycle manifests must be preserved for recovery.

The catalog adapter remains after extension removal so the package stays available for reinstall. Its bootstrap also preserves genuine native extension inventory during the tested core’s 48-hour metric cleanup; native install/disable/remove scans still maintain that inventory. This guard does not create installed rows. Unknown cleanup layouts are refused, and the health check reports a guard removed by a core update. It does not replace or override official catalog names. See [design and compatibility](docs/research.md) for the exact boundaries and the earlier [hosting DNS issue](/sickprodigy/racknerd-hosting-move/issues/3).

## Automated version builds

Gitea and GitHub workflows validate changes and build native packages. Pushing a matching `vX.Y.Z` tag publishes the native versioned/latest-name `.pkg`, bootstrap bundle, catalog metadata and checksums to that forge’s release page. See [release instructions](docs/releasing.md) and [ISPConfig distribution options](docs/distribution.md). These builds do not install packages, modify DNS, change repository visibility or submit anything upstream.

## License

GNU General Public License version 3 only (`GPL-3.0-only`). See [LICENSE](LICENSE).

Cloudflare credential ownership and delegation must follow the [access model](docs/access-model.md). Version 0.3.0 implements that contract; provider writes remain gated on live-provider acceptance and single-writer review.
