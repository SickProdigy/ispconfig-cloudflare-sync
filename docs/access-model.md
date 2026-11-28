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

## Current implementation gap

Version 0.2.1 stores encrypted tokens per zone and checks native DNS access and bound owner group. It does not yet provide reusable owned connections or explicit grants. Blank-token reuse on an existing mapping is not proof of the token owner's consent. Do not present the full model as shipped or enable provider writes until the issue's implementation and role acceptance checks pass. Review existing bindings during migration; do not infer grants from editor_user or bound_group.

Required acceptance covers all three roles, explicit grant/revoke, foreign IDs, domain mismatch, parent/child token isolation, ownership transfer, broad provider tokens with narrow local access, queued work after revocation and no implicit provider zone creation.
