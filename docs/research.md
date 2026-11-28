# Native extension design and compatibility

## Required user workflow

The add-on appears in ISPConfig's **Available Extensions**, installs using the native form and queue, then appears in **Installed Extensions**. Native enable, disable, removal and update operate through `ispconfig_cloudflare_sync_installer`, derived from `extension_installer_base`.

The package builder places the lifecycle class at `install/installer.php`, supplies `install/file.list` and a native `version` marker, and includes the implementation and full GPLv3 license. The native manager downloads/stages, validates and extracts the actual package. The lifecycle class uses guarded internal helpers to install/remove files and preserve credentials. It does not invent monitor rows.

## Catalog compatibility layer

The inspected ISPConfig 3.3.3p2 classes use a hard-coded official catalog and package base URL. The interface filters installed scan results against that catalog. Native packaging alone therefore cannot expose an unlisted third-party package in either management list.

The opt-in bootstrap performs two narrow transformations with backups and PHP syntax validation:

1. Preserve the original vendor-catalog method and wrap it with a merge of one root-owned local entry. Official names cannot be overridden. Both interface and server receive the same merge.
2. Permit that entry's root-protected local package cache to be staged into the ordinary native downloader pipeline. The original network downloader, checksum validation and unsigned-package/signature confirmation stay intact.

The catalog and package path are fixed beneath dedicated root-managed locations. Group/world-writable files, symlinks, unexpected names and malformed hashes are rejected. No credentials or host addresses are placed in the package or catalog. There is no public catalog server, unsigned auto-install policy, global signature bypass or replacement for ISPConfig's screens.

This is a compatibility patch to the tested core, not official upstream catalog support. A future core upgrade can remove it or change the API; structural checks refuse unknown layouts. Actual core-upgrade behavior remains untested.

## DNS and tenant boundaries

The DNS page uses the installed native `tform_base::getAuthSQL('u','dns_soa')` predicate for listing and selecting zones. Both GET and POST enforce it. The native `dns/lib/menu.d/*.menu.php` hook provides navigation. Server DNS events queue previews; API calls do not run inside the ISPConfig DNS event transaction.

Each zone binding stores an encrypted token and its native owner group. Ownership changes require reconfiguration. Adoption validates both IDs against the current zone. Proxy preferences must reference active A/AAAA/CNAME records within that zone, and are saved with the mapping generation in a transaction.

Managed provider IDs, normalized record comparisons, drift checks and fresh per-write checks preserve unrelated Cloudflare records. A root-level writer gate and a separate single-writer acknowledgement default off. Provider API calls cannot be atomic with concurrent ISPConfig edits or another provider writer; operational single-writer coordination remains necessary.

## Evidence and remaining scope

On staging, the actual native form/queue processed install, disable, enable, uninstall, reinstall and update successfully. Installed Extensions displayed version 0.2.1, and Available Extensions retained the three official entries alongside Cloudflare. Health checks show provider writes disabled. Existing encrypted mappings and native DNS data remain preserved.

Remaining acceptance: a real reseller login, non-production provider write lifecycle, transport/rate-limit failure trials, actual core upgrade, more than 100 mappings per worker cycle, richer audit history, unusual TXT presentation forms and Enterprise TTL settings. Initial support assumes interface and DNS worker share the same ISPConfig database; multi-server separation requires additional design.

## Primary references

- Installed ISPConfig source: `interface/lib/classes/extension_installer.inc.php`, `server/lib/classes/extension_installer.inc.php`, `server/lib/classes/extension_installer_base.inc.php`, `server/plugins-available/extension_plugin.inc.php`, `interface/web/admin/extension_edit.php`, and `interface/web/common.php`.
- [ISPConfig upstream](https://git.ispconfig.org/ispconfig/ispconfig3)
- [Cloudflare scoped tokens](https://developers.cloudflare.com/fundamentals/api/get-started/create-token/)
- [Cloudflare record listing](https://developers.cloudflare.com/api/resources/dns/subresources/records/methods/list/)
- [Cloudflare record updates](https://developers.cloudflare.com/api/resources/dns/subresources/records/methods/edit/)
- [Cloudflare DNS record types](https://developers.cloudflare.com/dns/manage-dns-records/reference/dns-record-types/)
