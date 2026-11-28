# Versioned ISPConfig extension releases

Both `.gitea/workflows/release.yml` and `.github/workflows/release.yml` validate and build on main pushes, pull requests and version tags. Publishing happens only for a pushed version tag or an explicitly requested existing tag through manual dispatch.

## Make a release

1. Set the numeric version in `extension.json`, for example `0.2.2`.
2. Add a nonempty dated `## [0.2.2] - YYYY-MM-DD` section to `CHANGELOG.md`.
3. Commit and push to main; review CI results.
4. Tag that commit and push the tag:

```sh
git tag -a v0.2.2 -m "Cloudflare DNS Sync 0.2.2"
git push origin v0.2.2
```

The tag must match `extension.json` exactly, resolve to the checked-out commit, and point to a commit contained in `origin/main`. Mismatches, missing tags and missing changelog sections fail before publication. Do not move an existing release tag to different code.

## Release assets

For version `X.Y.Z`, both forges build the same allowlisted assets:

- `ispconfig_cloudflare_sync-X.Y.Z.pkg`: native ISPConfig ZIP-format package with `install/installer.php`, `install/file.list`, `version`, implementation and GPLv3 license.
- `ispconfig_cloudflare_sync.pkg`: identical package bytes under the unversioned name used by native package downloaders.
- `ispconfig-cloudflare-sync-X.Y.Z-bootstrap.zip`: source/bootstrap bundle needed to add this local package to the tested ISPConfig catalog. It includes install documentation and the shared builder.
- `ispconfig-cloudflare-sync-X.Y.Z-install.zip`: minimal installation source, native lifecycle code, required catalog/bootstrap helpers, INSTALL.md, README and license; no tests or CI.
- `catalog-entry.json`: portable package metadata and SHA-256; it contains no machine-local package path or credentials. It does not claim official catalog acceptance or a trusted signature.
- `SHA256SUMS`: checksums for the five other assets.

`RELEASE_NOTES.md` is generated from the changelog and used as the release body. Fixed ZIP timestamps, file modes, ordering, LF-normalized UTF-8 source and stored entries make package bytes independent of checkout line endings and compressor versions. The same rootless package builder is used by CI and the native catalog bootstrap.

Only explicit source paths are packaged. Runtime configuration, tokens, keys, private evidence, Git data and prior build outputs are excluded. Building and testing never install the extension, contact Cloudflare or modify DNS.

## Gitea

The workflow uses the existing `web` runner pattern from the owner's other repositories. The runner needs Git, Python >=3.9, PHP >=8.1 and PHP Sodium. The publisher uses `secrets.GITEA_TOKEN` when configured, otherwise the scoped workflow token. Repository/owner token permissions must permit release writes.

Release creation starts as a draft and becomes published only after all expected assets upload. Reruns replace only this builder's asset names and preserve unrelated attachments. Failed uploads fail the job; inspect and rerun rather than treating a partial release as successful.

## GitHub

The workflow uses Ubuntu, Python 3.12, PHP 8.4, Actions artifacts and the standard `GITHUB_TOKEN`. The build job has read-only contents access; the tagged-release job receives contents-write access. No personal Cloudflare credential or server SSH credential belongs in Actions secrets.

The workflow file does not create a GitHub repository or change its visibility. A configured GitHub mirror must receive both commits and tags for push-triggered builds. Git commits/tags mirrored to GitHub do not automatically mirror Gitea release assets; each forge builds and publishes its own release.

## Local validation and acceptance

```sh
python3 tools/ci.py
python3 tools/build_release.py --output dist
```

The tests check native structure, reproducibility, checksum coverage, tag/version rejection and publication asset scoping. A green local run is not a live forge release. Record actual remote workflow results separately, and verify both forge releases after the first tag is pushed.

Development packages are unsigned. Release generation does not bypass ISPConfig's administrator confirmation or automatically add any package to the official ISPConfig catalog. Do not sign a package as an official ISPConfig package or silently change production catalog/worker settings during release.
