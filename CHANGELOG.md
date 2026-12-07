# Changelog

## [0.3.2] - 2026-12-07

- Keep genuine native Installed Extensions inventory out of the tested core's generic 48-hour monitor-metric cleanup. Native lifecycle scans continue to maintain and remove inventory normally.
- Catalog bootstrap stages and syntax-checks the narrow retention guard with its other core adapters, backs up changed files and refuses unknown or modified layouts.
- Health checks report a missing inventory guard after a core update; existing production writer preferences remain unchanged during extension updates.

## [0.3.1] - 2026-12-07

- Root-only scheduled write opt-in uses the extension's existing managed cron, so native updates, disable and removal retain control of scheduling.
- Existing installations remain preview-only until `scheduled_writes`, `allow_writes` and `single_writer_confirmed` are explicitly boolean true; native zone and mapping gates remain required.

## [0.3.0] - 2026-12-07

- Reusable encrypted connections owned separately by administrators, resellers and clients, with explicit native-zone bindings.
- Zone-specific grants to subordinate accounts; no automatic parent or child access to another account’s credentials.
- Fresh native permission checks and locked credential consent for previews and each provider operation. Revocation, token replacement and ownership changes invalidate queued mappings.
- Additive schema upgrades preserve legacy encrypted tokens without inferring ownership or grants; existing mappings require explicit reauthorization.
- Per-record Cloudflare Auto TTL preference supports exact adoption while preserving valid local ISPConfig TTL values.
- Provider zone names are verified before enumerating records; saved tokens are never returned to the panel.
- Credential policy tests and an optional isolated MariaDB/native-permission integration suite.
- Native database-wrapper integration, real administrator/reseller/client UI and dedicated-zone provider lifecycle acceptance passed; operator CLI scopes can bound writes to one zone and exact native record IDs.

## [0.2.1] - 2026-11-28

- Native ISPConfig Available/Installed Extensions workflow, including install, disable, enable, remove, reinstall and update.
- Root-managed local catalog adapter that preserves official entries and native checksum/signature confirmation.
- Per-zone encrypted Cloudflare credentials and native administrator, reseller-group and client permissions.
- Per-record orange-cloud / DNS-only controls for A, AAAA and CNAME records.
- Explicit adoption of existing records, drift protection, preview-only scheduled worker and disabled-by-default provider writes.
- Guarded lifecycle helpers preserve credentials, keys, mappings and provider DNS.
- GPL-3.0-only licensing and repeatable native release packaging.

- Minimal install ZIP with setup instructions, required extension/bootstrap files and no development tests or CI.
