# Native ISPConfig Cloudflare extension

Keep the shared checkout on main. Never commit credentials, keys, live DNS exports or provider addresses. Operational evidence and history recovery bundles belong in ignored private/; packages belong in ignored dist/.

The supported user workflow is native Available Extensions -> Install -> Installed Extensions. Do not substitute a standalone installer/menu entry or fabricated inventory row for native lifecycle integration. Internal bin helpers are invoked by the native installer class.

The opt-in catalog adapter must preserve official entries, native checksum/signature checks and administrator confirmation for unsigned development packages. Keep its core changes narrow, backed up, syntax checked and idempotent. Refuse unknown upstream layouts; never claim core-upgrade compatibility from reinstall tests.

Use native DNS update permissions for admin, reseller and client zone access on every request. Encrypt tokens outside the web root. Save proxy choices transactionally, scoped to active eligible records in the authorized zone. Never expose saved tokens.

Keep provider writes disabled during development/staging. Preserve unmanaged records, proxy flags and unrelated settings. Deletes require tracked IDs. Server hooks queue; the separate worker performs provider requests.

Native disable/removal must preserve tokens, keys, mappings, settings and provider DNS. Refuse modified files, unexpected paths/symlinks and removal while the worker runs. No recursive service-directory deletion or default purge.

Use native DNS menu.d fragments, not module.conf.php edits. Keep install, enable, disable, uninstall and update behavior tested through the actual native UI/queue. Public release/catalog publication and provider write activation require owner authorization.

Release builds are rootless and must not call installation or provider APIs. Keep CI and bootstrap packaging on the same allowlisted deterministic builder. Version tags must match extension.json and resolve to a commit on origin/main. Preserve GPL source/license in assets and never package private state. Forge release automation does not authorize public visibility changes or upstream submissions.

Cloudflare connection ownership and explicit delegation must follow docs/access-model.md. Native zone access alone does not authorize reuse of another user's token. Issue #1 records the implemented credential contract and its acceptance evidence. Keep native permission, authenticated role and dedicated-zone provider acceptance requirements before enabling writes; reusable credentials never imply grants.
