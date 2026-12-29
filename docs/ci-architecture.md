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

Protected `main` continues to require `Runtime archive`, terminal `Quality`, and `Release candidate install readback`. Terminal `Quality` fans in the full repository and WordPress/database lanes for ordinary changes, or the exact candidate install/readback lane for a Release Please candidate. The Profile B migration does not weaken those contexts or change their enforcement.

## Fail-fast check order

Repository checks front-load fast static, asset, contract, and smoke verification ahead of the full PHPUnit suite so common regressions surface in seconds instead of waiting behind the entire test run:

- **`Repository quality` (`.github/workflows/quality.yml`):** Runs `pnpm check` (UI build parity, formatting, ESLint, Stylelint, asset and E2E unit tests) before `composer check:repository` so frontend/asset failures surface immediately after dependency installation.
- **`composer check:repository` / `composer check` (`composer.json`):** Starts with `@i18n:check`, then runs `@check:common` in fail-fast order: `@lint:syntax`, `@i18n:fixture:check`, `@admin-shell:check`, `@standards` (PHPCS/WPCS), `@test:localisation-installed-safety`, `@analyze:production` (PHPStan Level 8 + selective Level 9), and `@test`. Local `composer check` appends `@analyze:development`, which CI runs in parallel via the sharded `Development analysis` job.
- **`composer test` and `composer test:smoke` (`phpunit.xml`):** `phpunit.xml` defines a curated `<testsuite name="Smoke">` first (covering bootstrap/DI, core admin/dispatcher contracts, secrets/webhook security, release/workflow contracts, provider contracts, and updater custody) and excludes those files from `<testsuite name="Unit Tests">` so standalone `composer test:unit` executes Smoke first with zero duplicate tests. `composer test:smoke` invokes `--testsuite Smoke --stop-on-failure` for quick local feedback, and `composer test` runs the fast shell/bootstrap contract scripts plus `@test:smoke` followed by `@test:unit:remaining` (`--testsuite "Unit Tests"`) so the full suite runs with zero duplicate execution.

## Exact artifact boundary

`Runtime archive` checks out the exact source revision, builds the deterministic Core ZIP from the committed dependency lock and runtime packaging policy, verifies the archive, and uploads one run/attempt-bound artifact: `ran-booster-runtime-<run-id>-<attempt>`.

That artifact contains the installable ZIP, its checksum, repository-local runtime metadata, and `ran-profile-b-promotion.json`. The promotion manifest binds the repository, exact tested source/Quality commit, expected tag, public asset names, and SHA-256 digests. Quality never publishes or mutates a GitHub Release.

The canonical Release Please branch is handled as a candidate lane only when it is the unique open bot-owned release proposal for `main`. Candidate Quality remains read-only and installs/reads back the exact ZIP. Generic candidate comments, lifecycle markers, trusted-run rediscovery, changed-path evidence catalogues, and main-push artifact-reuse fallback are no longer local architecture.

## Black-box verification

These checks install the built ZIP on a disposable WordPress site and use Booster as a site would.

| Check | What it proves | When it runs | What it doesn't cover |
| --- | --- | --- | --- |
| Booster self-update, in `Quality` | An older Booster updates itself to the built ZIP; managed packages, settings, and saved credentials survive; the updated Booster can then update another plugin | Ordinary pull requests and pushes to `main`, on WordPress 7.2 with MySQL 8.4 and MariaDB 10.11 | Real GitHub: responses are simulated. Release proposals skip it. |
| `Playwright smoke` | Main admin tasks in Chromium, with and without JavaScript | The smoke set on pull requests that change the paths listed in the workflow; the full set every night on `main` | Real GitHub or Bitbucket |
| `Live provider smoke` | Branch and release installs and updates of a public example plugin from the real GitHub | Twice a week, after `Quality` passes on a release proposal, and by hand | Private repositories and Bitbucket |

`Quality` includes only the first check. Protected `main` requires `Runtime archive`, `Quality`, and `Release candidate install readback`; `Playwright smoke` and `Live provider smoke` don't block a merge through `Quality`, so check their results in the Actions tab.

Live provider smoke uses no token. If GitHub's anonymous rate limit stops it, that is neither a pass nor a provider regression: run it again later.

Private repositories are checked by hand before each release. See [Contributor release checks](../RELEASE.md#contributor-release-checks).

## Release promotion boundary

The release workflow is a thin caller to the pinned shared Profile B contract in `RocketsAreNostalgic/.github`. The shared workflow admits only the exact successful push-triggered `main` Quality revision from the canonical workflow, invokes Release Please, ensures the exact release candidate has successful Quality, resolves the exact draft release ID and prerelease classification, downloads the exact main Quality artifact, validates every promotion digest, publishes, and reads back the immutable release.

Release Please remains the sole generic version/changelog/release-PR/tag/release lifecycle authority. A failed artifact is fixed through source → fresh qualification → new version; Core retains no standing mutable recovery path.

Post-migration liveness acceptance requires a real push-triggered `Quality` run on protected `main`. Manual `workflow_dispatch` remains useful for bounded diagnostics and exact Release Please candidate qualification, but it does not satisfy shared Profile B admission, which intentionally accepts only successful `push` evidence from the canonical main workflow.

The repository currently has one maintainer, so this model does not claim an independent human authorization principal. Exact-head code/security review remains a pre-merge review gate; privileged publication remains bound to successful exact-main evidence and the shared Profile B contract.
