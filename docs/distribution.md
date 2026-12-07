# Sharing ISPConfig tools

Research date: 2026-11-28. No upstream submission, forum post, email or repository-visibility change is performed by the build workflows.

## Project release pages

Gitea and GitHub releases provide the native `.pkg`, bootstrap bundle, catalog metadata, checksums and GPLv3 source. The owner has made the repository public; workflows must not change repository visibility. Before a public release, document the tested ISPConfig version, local catalog adapter/core changes, preview defaults, known limitations and support location.

## ISPConfig community channels

The [official ISPConfig extensions page](https://www.ispconfig.org/extensions/) lists both team-maintained extensions and community open-source add-ons. This establishes a relevant discovery page, not an automatic third-party publishing endpoint or promise of listing.

The [official community page](https://www.ispconfig.org/community/) links the HowtoForge developer forum and public ISPConfig GitLab. It asks contributors to discuss bigger changes in the developer forum before proposing code. These are appropriate places to request review of the catalog compatibility approach and ask about community add-on listing.

The [official package repository](https://repo.ispconfig.com/) is what the native panel normally queries. Publishing a GitHub/Gitea release does **not** place it there. Ask the ISPConfig maintainers about their packaging, catalog and trusted-signing requirements; no public self-service submission procedure was verified during this research.

## Prepared submission checklist

- GPL-3.0-only source and a maintained release/support location.
- Native package, lifecycle class, version marker and checksums.
- Exact tested platform and actual lifecycle-test evidence.
- Clear disclosure of the two-class local catalog adapter and native inventory-cleanup guard required by this build; preserve official entries and native verification.
- Credential, zone-ownership, proxy, removal and recovery behavior.
- Non-production Cloudflare create/update/delete acceptance before advertising production readiness.
- Discussion of an upstream-supported third-party catalog API so distribution can eventually avoid a compatibility patch.

These workflows prepare distributable artifacts. Listing in the official catalog, public announcement and production DNS activation remain separate decisions.
