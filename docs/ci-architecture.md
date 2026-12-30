# CI architecture

RAN Booster follows the organization-level quality policy while retaining a local Quality workflow because Core owns substantially stronger product evidence than a generic PHP package: deterministic runtime dependency projection, a verified installable ZIP, WordPress/MySQL/MariaDB execution, localisation/generated-state proof, and exact installed-archive readback. Within `.github/workflows/quality.yml`, Plugin Check delegates to the pinned shared workflow in `RocketsAreNostalgic/.github` on the exact built runtime ZIP and is required to pass through terminal `Quality`.

The common policy remains:
- test the exact source revision;
- use locked dependency manifests;
- retain PHP 8.3 as the supported floor;
- use pinned third-party Actions and declared toolchain versions;
- keep project-controlled build/test execution read-only and credential-free;
- make repository aggregates (`composer check`, `pnpm check`) authoritative for their code surfaces; and
- preserve product-specific installation, compatibility, packaging and provenance evidence in Core.

Protected `main` requires `Runtime archive`, terminal `Quality`, `Release candidate install readback`, and `Playwright smoke`. Terminal `Quality` fans in the full repository and WordPress/database lanes for ordinary changes, or the exact candidate install/readback lane for a Release Please candidate. The Profile B migration does not weaken those contexts or change their enforcement.

## Fail-fast check order and parallel topology

`.github/workflows/quality.yml` classifies the revision once in `Classify quality lane` (`classify`) and fans out independent lanes in parallel while front-loading fast static, asset, contract, and smoke verification ahead of full PHPUnit execution:

- **`Asset quality` (`asset-quality`):** Starts directly from `classify` in parallel with PHP and archive jobs, running `pnpm check` (UI build parity, formatting, ESLint, Stylelint, asset and E2E unit tests).
- **`Repository quality` (`repository-quality`) and `Unit tests 1/3`–`2/3` (`unit-tests`):** Start directly from `classify` in parallel. `Repository quality` validates Composer, restores/saves the production PHPStan cache, and runs `composer check:repository` with `PHPUNIT_UNIT_SHARD=3/3` (`@i18n:check`, `@lint:syntax`, `@i18n:fixture:check`, `@admin-shell:check`, `@standards`, `@test:localisation-installed-safety`, `@analyze:production`, and `@test`). `Unit tests` runs `composer test:unit:remaining` across shards `1/3` and `2/3` via `scripts/phpunit-unit-shard.php` so all three shards partition the PHPUnit `Unit Tests` suite with zero overlap or omissions. Local `composer check` runs every unit shard unsharded and appends `@analyze:development`.
- **`Development analysis 1/2`–`2/2` (`development-analysis`):** Starts directly from `classify` and runs `composer analyze:development` (PHPStan Level 8 across `scripts/` and `tests/`, four workers, uncached) across two disjoint shards.
- **`PHP 8.5 unit suite 1/2`–`2/2` (blocking) and `PHP 8.6 unit suite 1/2`–`2/2` (advisory) (`php-ceiling-unit`):** Start directly from `classify` in parallel with `Runtime archive` and installed WordPress proofs (`shard 1/2` runs `composer test` with `PHPUNIT_UNIT_SHARD=1/2`; `shard 2/2` runs `composer test:unit:remaining` with `PHPUNIT_UNIT_SHARD=2/2`).
- **`Windows portability` (`windows-portability`):** Starts directly from `classify` to lint PHP syntax and run `WindowsPortabilityProofTest` on Windows.
- **`Runtime archive` (`runtime-archive`) → installed proofs:** Builds and verifies the deterministic Core ZIP, then fans out to the installed WordPress/database matrix (`wordpress`: WordPress 7.0 compatibility, WordPress 7.2 / MySQL 8.0 floor, and WordPress 7.2 split across three parallel critical legs — `core`, `releases`, and `switch` — on both MySQL 8.4 and MariaDB 10.11), installed PHP ceiling proofs (`php-ceiling` on WordPress 7.2 / MySQL 8.4 for blocking PHP 8.5 and advisory PHP 8.6), and the pinned shared `plugin-check` workflow (or `Release candidate install readback` on the `release-candidate` lane).
- **`composer test` and `composer test:smoke` (`phpunit.xml`):** `phpunit.xml` defines a curated `<testsuite name="Smoke">` first (covering bootstrap/DI, core admin/dispatcher contracts, secrets/webhook security, release/workflow contracts, provider contracts, and updater custody) and excludes those files from `<testsuite name="Unit Tests">` so standalone `composer test:unit` executes Smoke first with zero duplicate tests. `composer test:smoke` invokes `--testsuite Smoke --stop-on-failure` for quick local feedback, and `composer test` runs the fast shell/bootstrap contract scripts plus `@test:smoke` followed by `@test:unit:remaining` (`scripts/phpunit-unit-shard.php`, full suite locally or one shard when `PHPUNIT_UNIT_SHARD` is set).

## Exact artifact boundary

`Runtime archive` checks out the exact source revision, builds the deterministic Core ZIP from the committed dependency lock and runtime packaging policy, verifies the archive, and uploads one run/attempt-bound artifact: `ran-booster-runtime-<run-id>-<attempt>`.

That artifact contains the installable ZIP, its checksum, repository-local runtime metadata, and `ran-profile-b-promotion.json`. The promotion manifest binds the repository, exact tested source/Quality commit, expected tag, public asset names, and SHA-256 digests. Quality never publishes or mutates a GitHub Release.

The canonical Release Please branch is handled as a candidate lane only when it is the unique open bot-owned release proposal for `main`. Candidate Quality remains read-only and installs/reads back the exact ZIP. Generic candidate comments, lifecycle markers, trusted-run rediscovery, changed-path evidence catalogues, and main-push artifact-reuse fallback are no longer local architecture.

## Black-box verification

These checks install the built ZIP on a disposable WordPress site and use Booster as a site would.

| Check | What it proves | When it runs | What it doesn't cover |
| --- | --- | --- | --- |
| Booster self-update, in `Quality` | An older Booster updates itself to the built ZIP; managed packages, settings, and saved credentials survive; the updated Booster can then update another plugin | Ordinary pull requests and pushes to `main`, on WordPress 7.2 with MySQL 8.4 and MariaDB 10.11 | Real GitHub: responses are simulated. Release proposals skip it. |
| `Playwright smoke` | Main admin tasks in Chromium, with and without JavaScript | Always emits the terminal `Playwright smoke` gate on every pull request and on canonical bot-owned Release Please candidates (auto-dispatched as `workflow_dispatch` `suite=smoke` when `Release Please` completes on `main` with successful candidate `Quality`). Runs `Detect Playwright scope`, shards `chromium-smoke` + `chromium-nojs-smoke` 2-way (`Playwright smoke 1/2`, `Playwright smoke 2/2`) when scoped UI/runtime/E2E paths change, fast-skips the browser shards on non-UI PRs and on canonical Release Please candidates verified by `scripts/validate-release-candidate.sh` (strict 4-file metadata diff only; any unexpected diff or validator tampering fails closed into the 2-shard smoke suite), and runs unsharded `Playwright full + no-JS` (`chromium-full` + `chromium-nojs`) nightly on `main` and by default on `workflow_dispatch` | Real GitHub or Bitbucket |
| `Live provider smoke` | Branch and release installs and updates of a public example plugin from the real GitHub | Twice a week, after `Quality` passes on a release proposal, and by hand | Private repositories and Bitbucket |

`Quality` includes only the first check. Protected `main` requires `Runtime archive`, `Quality`, `Release candidate install readback`, and `Playwright smoke`; `Playwright smoke` reports its single fail-closed `Playwright smoke` gate check context directly on pull-request and dispatched Release Please candidate head SHAs without stalling on docs-only, unit-only, or verified release-metadata-only PRs, while `Live provider smoke` remains outside `Quality` (check its results in the Actions tab).

Live provider smoke uses no token. If GitHub's anonymous rate limit stops it, that is neither a pass nor a provider regression: run it again later.

Private repositories are checked by hand before `rc`, `1.0` / minor / major releases, and any beta release that changes provider, credential, or release-custody code; routine non-custody beta cuts rely on automated `Release candidate install readback` and `Live provider smoke`. See [Contributor release checks](../RELEASE.md#contributor-release-checks).

## Release promotion boundary

The release workflow is a thin caller to the pinned shared Profile B contract in `RocketsAreNostalgic/.github`. The shared workflow admits only the exact successful push-triggered `main` Quality revision from the canonical workflow, invokes Release Please, ensures the exact release candidate has successful Quality, resolves the exact draft release ID and prerelease classification, downloads the exact main Quality artifact, validates every promotion digest, publishes, and reads back the immutable release.

Release Please remains the sole generic version/changelog/release-PR/tag/release lifecycle authority. A failed artifact is fixed through source → fresh qualification → new version; Core retains no standing mutable recovery path.

Post-migration liveness acceptance requires a real push-triggered `Quality` run on protected `main`. Manual `workflow_dispatch` remains useful for bounded diagnostics and exact Release Please candidate qualification, but it does not satisfy shared Profile B admission, which intentionally accepts only successful `push` evidence from the canonical main workflow.

The repository currently has one maintainer, so this model does not claim an independent human authorization principal. Exact-head code/security review remains a pre-merge review gate; privileged publication remains bound to successful exact-main evidence and the shared Profile B contract.
