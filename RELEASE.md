# Release process

RAN Booster is released as an immutable verified GitHub artifact. Release Please owns version semantics, changelog, the release pull request, tag, and draft GitHub Release lifecycle. The pinned shared RAN Profile B workflow owns exact successful-main admission, bounded exact Release Please candidate Quality dispatch, promotion of the exact tested Core assets, immutable publication, and final readback.

Core keeps only product-specific release evidence: deterministic runtime dependency projection, the exact runtime ZIP and checksum, installed candidate readback, the WordPress/database matrix, localisation/generated-state checks, and the embedded Core release provenance marker.

Do not recreate repository-local candidate markers, generic publisher state machines, trusted-run discovery, manual Release Please lifecycle labels, mutable asset replacement, or historical replay/recovery machinery.

## Retained and deleted evidence

| Previous responsibility | Profile B disposition |
| --- | --- |
| `Runtime archive` deterministic Core ZIP, checksum, dependency allowlist and archive verification | **Retained** unchanged as repository-owned product evidence. |
| Core source quality (`composer check`, `pnpm check`) | **Retained**; Composer names are normalized to `lint:syntax`, `standards`, `standards:fix`, `analyze`, and `test` without changing analysis strictness. |
| WordPress/MySQL/MariaDB compatibility and installed runtime/localisation/generated-state proof | **Retained** and required through terminal `Quality`. |
| Plugin Check on the built runtime ZIP | **Shared workflow** (`RocketsAreNostalgic/.github`, pinned by SHA at `distribution` level) and required through terminal `Quality`. |
| Exact release-candidate ZIP install/readback | **Retained** as `Release candidate install readback`. |
| Release Please version/changelog/release/tag/draft lifecycle | **Shared Profile B / Release Please**; no duplicate local version engine. |
| Exact tested-asset promotion and immutable release readback | **Shared Profile B**, consuming `ran-profile-b-promotion.json` from the exact main Quality run. |
| Local candidate comments/markers, trusted-run rediscovery, changed-path admission catalogue, merged-PR release-state reconciliation, tag/asset mutation helpers | **Deleted**; they are superseded by the shared contract. |
| Mutable `--clobber` recovery / standing historical repair | **Deleted**. A bad release is corrected by a new source change, qualification, version, and immutable release. |

Protected main requires the repository's strong `Runtime archive`, terminal `Quality`, `Release candidate install readback`, and `Playwright smoke` contexts. Profile B changes release orchestration, not those product guarantees. On verified 4-file metadata-only Release Please candidates, `.github/workflows/e2e-smoke.yml` auto-dispatches `suite=smoke` on the candidate branch after `Release Please` finishes and fast-skips Chromium at the `Playwright smoke` gate, failing closed into the full 2-shard Playwright smoke suite on any unexpected diff.

## Contributor release checks

Before a release proposal is merged:

1. review the Release Please pull request, including `CHANGELOG.md`, plugin header, `readme.txt`, and manifest version;
2. run `composer check` and `pnpm check` on the exact candidate;
3. build and verify the exact runtime archive (it generates the translation template, so WP-CLI 2.12.0 must be on `PATH`) with:
   ```sh
   version="$(sed -nE 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*([^[:space:]]+).*/\1/p' ran-booster.php)"
   bash scripts/build-release.sh HEAD "$version"
   bash scripts/verify-release.sh "build/ran-booster-${version}.zip" "$version" HEAD
   ```
4. confirm that `.github/workflows/live-provider-smoke.yml` passes on the exact candidate head SHA. It runs automatically in GitHub Actions once `Quality` succeeds on `release-please--branches--main--components--ran-booster` and prints the candidate SHA in the workflow run name. If an anonymous GitHub `/rate_limit` check aborts the run, rerun it manually with `gh workflow run live-provider-smoke.yml --ref release-please--branches--main--components--ran-booster`. For a manual rerun, check the run's commit SHA, because its name shows only the branch. An abort is neither a pass nor a provider regression. Ordinary pull requests do not require this test;
5. for every `rc`, `1.0` / minor / major release, and any beta release that changes provider, credential, or release-custody code, run a manual private-repository release check on a disposable WordPress site using the exact candidate release ZIP built in step 3 (keeping the persistent release-only test site strictly for published GitHub Release ZIPs and never adding standing CI secrets): configure a saved Booster credential for a real private repository, confirm the private release is listed, inspection succeeds, the install or update finishes, and WordPress reports the new version, then record the pass (commit SHA and date, with no private repository identities or credentials) on the release pull request; if the candidate head changes, repeat steps 2 to 5. Routine beta cuts that do not change provider, credential, or release-custody code may rely on automated `Release candidate install readback` plus `.github/workflows/live-provider-smoke.yml` instead of repeating the manual private-repository check;
6. before tagging a release candidate, minor, or major release, confirm that `tests/e2e/degraded-screens/catalog.mjs` covers any newly added degraded, locked, or conflict admin surfaces, run `pnpm e2e:degraded-screens`, and review the generated git-ignored desktop and mobile contact sheet at `build/degraded-screens/index.html` (move aside `build/` before running repository gates);
7. preserve the committed runtime dependency/packaging policy and the existing WordPress/database/install evidence; and
8. do not manually create, publish, replace, or clobber a release asset.

## Extension catalogue pin updates

Whenever a catalogued extension's pinned `release_version` or `asset_sha256` is bumped in `RAN/Booster.php` (`Booster::extension_declarations()`, and any future decoupled catalogue manifest under `#2113`):

1. update that extension's leading `changelog` entry (`version`, `date`, and concise developer-focused `changes` derived from the extension's Release Please `CHANGELOG.md`) and verify `changelog_url` still resolves to the repository's `CHANGELOG.md`; and
2. run `composer check` so the catalogue contract tests verify the leading `changelog` entry matches the pinned `release_version`, provides non-empty translated changes, and keeps pre-`init` reads untranslated.

## Merge method for Booster release proposals

After the exact candidate checks and independent review are complete, obtain the owner's explicit authorization for that specific pull request. Merge Booster's bot-owned `chore(main): release ...` proposals with **Create a merge commit**. **Do not squash or rebase-merge these release proposals.** Ordinary iterative or agent-developed pull requests still prefer squash under `AGENTS.md`.

This is the [owner-approved Booster merge policy](https://github.com/RocketsAreNostalgic/.github/issues/54#issuecomment-5818889056), not a claim that Release Please universally requires merge commits. [Release PR #172](https://github.com/RocketsAreNostalgic/ran-booster/pull/172) followed this policy: its two-parent merge `1c8283bc814ac593171d608d532226fcea83c6f4` was qualified on `main` and published as immutable `v1.0.0-beta.30`.

A merged release proposal is not itself proof of publication. Verify successful Quality on the resulting exact merged-main commit, then shared Profile B publication and immutable tag/release/asset readback. The publisher must consume that merged-main artifact, not the pre-merge candidate artifact.

## Automated release path

```text
ordinary PR / main
→ Runtime archive + repository quality + WordPress/database product proof
→ terminal Quality
→ exact ZIP + checksum + ran-profile-b-promotion.json
→ shared Profile B exact successful-main admission
→ Release Please
→ exact candidate Quality when a release PR exists
→ candidate ZIP install/readback
→ draft release bound to exact admitted main
→ exact tested asset promotion
→ immutable publication + readback
```

`workflow_dispatch` on `Quality` is intentionally input-free. The shared Profile B workflow dispatches the canonical Release Please branch when exact candidate qualification is required. Core treats a dispatched revision as a release candidate only when it is the unique open bot-owned Release Please pull request for `main`; ordinary manual dispatch remains the full quality lane.

Candidate validation compares the complete actual pull-request base and head. Exactly the four generated release files may differ: versions must align, bootstrap/readme contents must otherwise match, and accepted changelog history must remain intact. Ancestry, commit count and merge-parent order do not determine content validity. Missing content from the supplied base fails the complete diff; refreshing the base requires fresh qualification. A captured base does not establish continuing freshness or successful base CI.

Core no longer requires a branch-update candidate to preserve the exact version and new notes from an earlier unmerged parent. That history-dependent check detected metadata drift during one merge shape; it did not authenticate Release Please generation and did not apply to direct candidates. Release Please owns the proposed version and notes, assessed by independent review and owner approval of the exact candidate. Local validation proves final release-only content and consistency, not equality to an earlier proposal. This does not authorize manual release metadata edits or change the release-proposal merge policy above.

The reduced candidate lane skips repository quality and the WordPress/database matrix because executable sources, dependencies, tests and workflow configuration must match the supplied base apart from generated version values. Exact archive construction/verification and candidate installation/readback remain required. Ordinary PRs and merged main run full Quality; shared Profile B separately requires successful exact-main evidence for publication.

The release workflow is a thin caller pinned to shared Profile B at `593768db30a0101e940e85b9a084b2c773322785`. It does not rebuild release bytes. Shared promotion downloads the exact run/attempt artifact named `ran-booster-runtime-<run-id>-<attempt>` and requires `ran-profile-b-promotion.json` to bind repository, admitted SHA, tag, asset names, and SHA-256 digests.

Release Please is configured with `draft: true` and `force-tag-creation: true`. The shared promoter captures the Release Please release ID and stable/prerelease classification, attaches only the expected tested assets, then requires the published release to become immutable with the same identity and target commit.

GitHub-generated source archives are not installable WordPress packages. The canonical consumer artifact is `ran-booster-<version>.zip` attached to the verified immutable GitHub release.
