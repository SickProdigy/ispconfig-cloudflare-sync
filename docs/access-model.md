# Cloudflare connection access contract

This is the required design for future credential changes. Track implementation in [issue #1](/sickprodigy/ispconfig-cloudflare-sync/issues/1).

## Ownership and scope

Administrators, resellers and clients can each supply their own Cloudflare connection. A connection has an explicit owner, an encrypted token and explicitly selected zone bindings. ISPConfig permissions do not confer access to a Cloudflare account. A customer may provide a scoped token or arrange authorized account access; adding a website in ISPConfig does neither automatically.

Every configuration request, preview and worker mutation must satisfy both native ISPConfig DNS update authorization and the connection's owner/delegation policy for the exact zone. The token must also authorize that Cloudflare zone, and its domain must match the ISPConfig zone. An account-wide token never expands ISPConfig access.

## Explicit delegation

An administrator or reseller may explicitly grant use of an owned connection to selected subordinate users for selected zones within their native authority. No default inheritance. Delegates cannot retrieve tokens, enumerate unrelated provider zones or change connection grants. A customer's token is not implicitly reusable by a parent account merely because it can administer the ISPConfig zone.

Revalidate effective access at execution time. Ownership transfers, grant revocation and connection replacement must invalidate pending work and require reauthorization as appropriate. Credential values remain outside responses, logs and release assets.

## Domain onboarding

A token restricted to named zones needs a scope change or replacement when another zone is added. A token covering all account zones may already cover it, but explicit local binding and authorization remain required. Creating a Cloudflare zone is a separate future opt-in permission and operation. Site creation and DNS sync must not implicitly create zones, move accounts or alter registrar nameservers.

Proxy settings remain per eligible record. DNS-only records still synchronize through Cloudflare DNS.

## Upgrade and acceptance

The 0.3.0 implementation stores reusable owned connections separately from explicit zone bindings and per-user grants. Each mapping captures the connection owner and credential/binding revisions. Credential replacement, disabling or a grant change disables affected mappings, clears their previews and requires explicit reauthorization. Rebinding after an ownership change removes previous grants.

The worker uses current CP-user records and ISPConfig's native DNS update-permission SQL. It locks the connection, mapping, binding and native permission/source rows across each provider operation; revocation commits serialize with operations already in flight. Provider zone names are checked before record enumeration. Delegates cannot list unrelated provider zones.

An upgrade preserves 0.2.1 encrypted per-zone tokens for recovery but does not reuse them or infer consent from editor_user or bound_group. Create an explicitly owned connection, bind each authorized zone and save a new mapping. A blank token may retain only the current owner's existing connection credential.

Local policy tests and an isolated MariaDB suite using the installed native permission class cover all three roles, grant/revoke, foreign IDs, parent/child isolation, ownership transfer, broad credentials with narrow local authority and queued work after revocation. Native authenticated administrator/reseller/client checks and corrected native lifecycle acceptance have passed with temporary fixtures removed and credentials preserved. A real provider write lifecycle is still required before production activation. Issue #1 remains open until that final acceptance passes.
