# Contributing

Use a Conventional Commit pull-request title (`feat:`, `fix:`, `docs:`, `test:`, `chore:`) so the squash commit subject consumed by Release Please truthfully represents the change. The `Pull request title` workflow checks the format and the 64-character limit.

Before proposing a change, install the locked Composer and pnpm dependencies, then run:

```sh
composer check
pnpm check
```

`composer check` is the ordinary non-mutating PHP aggregate. It retains localisation/generated-state checks, deterministic tests, Admin Shell verification, the independent `lint:syntax` parser sweep, `standards` (PHPCS/WPCS/PHPCompatibility), and the existing blocking `analyze` contract. `composer standards:fix` is the matching mutating PHPCBF command and is not part of the required check.

Full CI starts with `Classify quality lane` (`classify`), then runs `Runtime archive`,
`Asset quality`, `Repository quality`, `Unit tests` (`1/3`, `2/3`), `Development analysis`
(`1/2`, `2/2`), `PHP 8.5`/`8.6 unit suite` (`1/2`, `2/2`), and `Windows portability` in
parallel at the exact source commit. `Asset quality` runs `pnpm check`. `Repository quality`
runs `composer check:repository` with `PHPUNIT_UNIT_SHARD=3/3`, while `Unit tests` runs
`composer test:unit:remaining` for shards `1/3` and `2/3` via `scripts/phpunit-unit-shard.php`
so all three shards cover the full PHPUnit `Unit Tests` suite with zero overlap or omissions.
Both `check` and `check:repository` run `i18n:check` first, which checks that
the strings extract cleanly (the translation template is generated in the release build and is
not committed), then the shared `check:common` stages; the former ends with complete `analyze`, the latter
with `analyze:production`. Development analysis runs `composer analyze:development` with four
workers and no cache, as two matrix legs: `PHPSTAN_DEVELOPMENT_SHARD` set to `1/2` or `2/2`
gives each leg a disjoint half of the complete analysis groups, keeping the batched group and
each isolated file whole. Unset, the runner analyses every group, as `composer check` does locally.
After `Runtime archive` verifies the exact ZIP, the installed WordPress/database matrix
(including WordPress 7.2 split across parallel `core`, `releases`, and `switch` legs on MySQL 8.4
and MariaDB 10.11), installed PHP ceiling proofs (`php-ceiling`), and `plugin-check` run in parallel.
Together the PHP commands expand to the complete local
`composer check` contract, with each analysis run once. Local `composer analyze`
still runs production followed by development analysis. The required local gates
remain `composer check` and `pnpm check`. Terminal `Quality` requires all full-lane jobs
on the full lane; the release-candidate lane requires those jobs to be skipped
and retains exact archive and candidate install readback. This adds evidence,
without changing release admission or artifact promotion.

Some checks run outside `Quality`, including `Playwright smoke` (which always reports its
fail-closed `Playwright smoke` gate on every pull request and shards UI/runtime smoke journeys
2-way across `Playwright smoke 1/2` and `Playwright smoke 2/2`) and `Live provider smoke`. See
[Black-box verification](docs/ci-architecture.md#black-box-verification) for what each one proves
and when it runs.

For a quick local pre-push check, `composer analyze:changed` runs level-8 analysis on only the development PHP under `scripts/` and `tests/` that changed from `origin/main` (committed, staged, unstaged and untracked), using the same configurations and profile routing as the full runner, and takes seconds. It does not reproduce the runner's batching partition, so it can differ for files whose test classes collide with other declarations. The full `composer check` and CI remain authoritative. `test:unit` runs PHPUnit with the memory limit lifted so `composer check` finishes on a default 128M PHP.

Runtime, archive, release-candidate, and WordPress lifecycle changes need the focused proof required by [AGENTS.md](AGENTS.md). Do not commit generated release ZIPs, secret sidecars, WordPress runtime state, or credentials.

The guarded `tests/WordPress/adoption-recovery-smoke.sh` proof runs the real
`admin_init` callbacks and package/recovery renderers for healthy and damaged
plugin/theme settings. With the same marked disposable site served at
`http://localhost` (or an explicitly configured localhost port), add
`RAN_BOOSTER_RECOVERY_HTTP=1` to its normal required
path/URL/disposable environment to also prove authenticated package/recovery GETs
and admin-ajax heartbeat. HTTP mode requires a running server and cleans up its
owned sessions; the ordinary CLI mode does not claim HTTP or browser acceptance.

Release Please owns version/changelog/release-PR/tag/draft lifecycle. The pinned shared Profile B workflow promotes only the exact ZIP and checksum emitted by successful main Quality; do not add repository-local candidate markers, publisher state, mutable release recovery, or a second version engine.

Follow [SUPPORT.md](SUPPORT.md) for ordinary support, non-sensitive defects, and feature requests. Follow [SECURITY.md](SECURITY.md) for vulnerabilities; do not submit security details in an issue or pull request.

RAN Booster is distributed through verified GitHub release artifacts rather than WordPress.org. Do not add WordPress.org/SVN publication, a hosted licence service, telemetry, or a second update authority without a separate decision.

Modified redistributions of RAN Booster must rename the plugin, remove RAN logos and brand names, and change the `Update URI` header plus the self-update repository name and ID in `ran-booster.php`; leave `RAN\` and `ran_booster` in code intact because add-ons and saved data rely on them.

## PHPStan result cache

Production analysis uses PHPStan's native result caches in
`vendor/.phpstan-cache/production` (`phpstan.neon`, Level 8 across all shipped
Core PHP) and `vendor/.phpstan-cache/level9` (`phpstan-level9.neon`, selective
Level 9 across Core's four trust-boundary directories), both outside
maintained-source discovery and the runtime archive. The analyser still runs on
every check. CI restores and saves only these two directories, with separate
namespaces for each Git ref, PHP environment and dependency/config lock
(`composer.lock`, `phpstan.neon`, and `phpstan-level9.neon`); cache failures
fall back to ordinary analysis. PR cache state is not restored by main or the
publisher. Unique run/attempt keys allow new results to be saved without
overwriting older entries.

Production analysis retains one worker to bound memory. For a cold diagnostic
run, use `vendor/bin/phpstan analyse --configuration=phpstan.neon --no-progress
--debug --memory-limit=2G` (or `--configuration=phpstan-level9.neon` for the
selective Level 9 pass); `--debug` disables result-cache use and saving. Use
`-vv` without `--debug` to inspect normal cache reuse and invalidation.
Dependency updates must use Composer and update the committed lock. The locked
PHPStan does not reliably invalidate in-place edits of installed vendor source
with an unchanged lock; use the cold diagnostic command for such experiments.
CI installs the committed immutable dependencies before restoring analysis state.

Development analysis remains uncached: the locked PHPStan does not save result
caches for file-list inputs. Compatible classes are batched, and other fixture
worlds remain separate processes as described below.

## Production PHP analysis coverage

`composer analyze:production` (run by `composer analyze`, `composer check`, and
CI `composer check:repository`) runs blocking PHPStan Level 8 across all shipped
Core PHP (`phpstan.neon`) plus selective Level 9 (`phpstan-level9.neon`, also
runnable via `composer analyze:level9`) across Core's four untrusted-input,
cryptographic, and wire-contract trust boundaries (`RAN/Secrets/`,
`RAN/Webhook/`, `RAN/RepositoryProvider/`, and `RAN/Portability/`) with zero
baselines and zero `ignoreErrors`, per
[docs/php-standards-coverage.md](docs/php-standards-coverage.md). Its Level 8
production profile defaults to the repository root, with root-relative
exclusions for development, dependencies and disposable output. New production
roots enter automatically, including views and the immutable generated Admin
Shell. At the #167 coverage checkpoint this is 345 shipped Core PHP files.
Dependency `scanDirectories` supplies symbols; it is not direct analysis of
dependency bodies. Tests and maintenance scripts retain syntax, standards and
their behavioural gates, rather than being counted as production analysis
coverage. This gate does not imply repository-wide Level 9, maximum analysis
depth, or complete retained-exception acceptance.

The ordinary PHPUnit suite also runs `TypeContractRegressionTest`
through the locked PHPStan at Level 9, retaining `treatPhpDocTypesAsCertain: false`.
They exercise actual transaction and secrets callback results, validated secrets
documents and credential presenter forwarding with typed consumers. Deliberately
invalid consumers prove that the analyzer rejects incompatible results and unsafe
optional-field access. The fixtures are analyzed, not executed. These checks
protect specific guarantees outside the four selective Level 9 directories; they
do not certify every containing file or future feature as Level 9 compliant.
Keep them alongside the behavioural tests when changing these contracts. Broad
automatic Level 8 coverage is unchanged, and repository-wide Level 9 and
Level 10 remain outside this programme.

Two exact `property.notFound` allowances retain WordPress's mutable foreign
update-transient contract: the plugin/theme
assignments in `tests/WordPress/core-updater-proof.php`. The existing object must
retain its identity and supported magic accessors; declaring every object as
`stdClass`, replacing it or adding an unrelated interface would change that
contract. These allowances do not exempt any file or disable other diagnostics.
Level 6 advisory runs can report them as unmatched because that lower level does
not emit these findings; such a run is no longer the maintained enforcement
profile. Keep unmatched-ignore reporting enabled.

Analysis declarations follow the supported WordPress 7.0 floor. The direct
`php-stubs/wordpress-stubs` constraint is `~7.0.0 <7.0.6` (locked at `7.0.5`):
accept 7.0 patch declarations without silently modelling a later WordPress
minor. The `<7.0.6` upper bound caps stubs below `7.0.6+` to avoid a
`wp_unslash()` generic return-type regression introduced in `7.0.6`. Updating
the support floor or lifting that cap requires an explicit declaration review.
The locked PHPStan 2.4.1 and phpstan-wordpress 2.0.5 support the Composer
PHP 8.3 platform; their minimum constraints also preserve the coverage test's
current analyzer API and the extension's WordPress 7.0 declaration support.
These are development-only tools. Their adoption does not raise the enforced
analysis level or change its roots, exclusions, or `treatPhpDocTypesAsCertain`
policy.

`ProductionAnalysisCoverageTest` derives shipped PHP from `release-files.txt`
and compares it with PHPStan's effective direct file selection, including
exclusions. New shipped PHP outside that selection fails the ordinary test
suite. Negative controls demonstrate missing view/asset roots and an excluded
shipped file. Do not add an exclusion or baseline to conceal an omitted surface.

View PHPDoc describes locals supplied by `Dashboard` and its presenters or by a
parent include. Keep it consistent with the caller; optional input must keep its
actual fallback/guard. Generated Admin Shell bytes are verified through
`composer admin-shell:check` and must not be hand-edited. Full path coverage does
not complete #167's naming, condition, exception or connected-contract work,
and does not raise the analysis level or certify new dependency/host versions.

## Native injection contracts

Release administration accepts `PackageDisplayProjection` implementations,
including standalone projections, and release workflow package lookup accepts
`RepositoryPackageIdentity`. Production `Package` inherits that identity role.
Objects with matching method names alone are no longer admitted at these
boundaries. Native return types do not replace the existing source, revision,
nonempty identity, capability or nonce checks.

`DeploymentAttemptRepository`, `ManagedReleaseStore`, `CredentialUsageReader`,
`ActivityStore`, `LocalDataRemover`, and `Database` require real `\wpdb`
connections (or test doubles extending `\wpdb` in isolated unit tests).
Admission occurs at the existing operation boundary after lifecycle readiness,
not in the constructor. Deployment reads clear `\wpdb::$last_error` before
querying and inspect it afterwards. Managed-release reads inspect
`\wpdb::$last_error` after querying without clearing it. All row/result
validation remains required. Magic dispatch alone no longer satisfies these
native method contracts.

This is a deliberate narrowing of accepted injected objects, not a claim that
all structural database objects are `wpdb`. The separate `Database` capability
probes and `RepositorySourceGuard` array-token fixtures retain their contracts.
Do not add methods to those partial fixtures or coerce their query tokens merely
to satisfy an unrelated connection role.

`Database` admits real `\wpdb` for schema work. Admission follows capability
and installed-version checks: a supported partial capability fixture can still
pass current-version readiness without implementing schema operations.
Capability queries retain structural and magic dispatch, optional error
suppression and restoration. This schema boundary deliberately rejects non-`wpdb`
injected schema objects.

`RepositorySourceGuard` retains structural connections and opaque query tokens;
missing or non-callable query methods now produce its unavailable result after
lifecycle readiness. The WordPress executor similarly rejects an unavailable
filesystem move callback while retaining valid declared and magic callbacks.

Package getters that permit an absent repository return null before hydration
without emitting PHP warnings. The required `get_repository()` getter still
throws `TypeError`, now with an explicit hydration message. Generic `PackageModel`
inputs retain their nullable normalization. Only models constructed from validated
`ManagedRepository` values carry the stronger producer identity annotations;
opaque repository IDs remain unchanged, including any permitted whitespace.

Booster validates each resolved service-method callback before registering it
with WordPress. Valid duck-typed and magic callbacks retain their original array
identity and resolution count. Invalid callbacks now throw `LogicException`
during registration. `CoreContainer::make()` itself still permits arbitrary
factory results; it does not promise that a class-name key returns that class.
Missing reflected service names retain `ReflectionException`, with an explicit
internal message; interface and trait instantiation retain their native errors.

Malformed webhook materials use PHPUnit's controlled return facility, retaining
numeric-key rejection tests. The historical beta27 worker constructs the class
loaded from that artifact through reflection; focused tests preserve its nine
ordered arguments without claiming the current Composer constructor contract.
The historical installed proof still requires its own acceptance.

WordPress transient response writes preserve arbitrary object identity, magic
access and native readonly errors. Focused tests cover those behaviors; nominal
`stdClass` narrowing or replacement would change the supported filter contract.

## Maintained development PHP and reviewed exception boundaries

`composer analyze` invokes `scripts/analyze-development.php`, which discovers all
PHP recursively under `scripts/` and `tests/`. It batches compatible test classes
in one locked level-8 analyzer invocation and analyzes all remaining files
individually. `phpstan-development.neon` provides unit-test symbols;
`phpstan-integration.neon` provides the separate installed WordPress/fixture
symbol world. Both remain pathless: adding broad paths would reintroduce unrelated
fixture declarations into supposedly isolated invocations. Their names select
symbol environments, not lists of files permitted to enter analysis.

The runner uses the already locked PHP parser to identify test-owned named
classes, interfaces, traits and enums under `RAN\\Tests`. Only development-profile
files with these declarations are eligible for batching. Foreign declarations,
functions, global constants, defining or dynamic function calls and `eval` retain
individual analysis. Case-insensitive duplicate class declarations anywhere in
the discovered source also retain individual analysis. This partition is rebuilt
from source every time; it has no maintained file inventory or cached verdict.
New and moved files enter the current appropriate execution group automatically.
`--list` reports complete discovery; `--list-batch` reports the actual batch.

Batching removes repeated PHPStan startup work. File-list invocations do not use
PHPStan's result cache, so this is not a development-cache claim. Each invocation
keeps its own symbol world and a 1 GiB analyzer limit. Local execution is serial
by default. Set `PHPSTAN_DEVELOPMENT_PROCESSES` to `1`, `2` or `4` to select a
bounded number of concurrent invocations; CI uses four. PHPStan may also create
one child worker per invocation, so allow memory for the complete process tree.
The runner starts bounded groups, waits for every child and prints each child's
buffered diagnostics in selection order. Temporary output streams are removed
when closed. Invalid concurrency settings fail the command.

Required coverage checks and real-checker probes protect both the batch and
isolated remainder, including fixture signatures that would hide a body error
if combined. They exercise serial and concurrent execution. A failed batch still
allows isolated checks to run, and any failed invocation fails the complete
analysis.

The isolated development sweep can exceed Composer's five-minute process limit.
Only after production analysis, the `analyze` script invokes Composer's built-in
timeout override before running that sweep; every analyzer exit remains blocking.
The repository-quality CI job retains a bounded thirty-minute limit for dependency
setup and the PHP repository quality contract (frontend checks run in parallel in
`Asset quality`, and unit shards `1/3`–`2/3` run in parallel in `Unit tests`).
Installed WordPress/database checks start after `Runtime archive` verifies the
exact ZIP, while `Asset quality`, `Repository quality`, `Unit tests`,
`Development analysis`, `PHP 8.5`/`8.6 unit suite`, and `Windows portability`
fan out directly from `Classify quality lane`. Each installed lane still verifies
the source and artifact identity; the final Quality job requires every applicable
lane to succeed. Release candidates retain their separate install-readback path.

The old 312-file pending inventory is removed. PR261 established 708 directly
analyzed files out of 710 maintained PHP files; subsequent files enter analysis
automatically. The two exact exceptions below were reviewed and owner accepted
in [PR261](https://github.com/RocketsAreNostalgic/ran-booster/pull/261#issuecomment-6035893321)
for fixtures that deliberately cannot be loaded. Green CI alone does not approve
new exceptions.

| Exact exemption | Evidence and disposition |
| --- | --- |
| `tests/fixtures/provider-api11-registration/workflow-provider.php` | Intentionally implements removed `RepositoryReleaseWorkflowManagementV2`; loading it against the current host fatals. PHPStan reports non-ignorable `interface.notFound`. Preserve the historical rejection fixture rather than inventing a compatible interface. |
| `tests/fixtures/provider-api12-registration/repository-provider.php` | Intentionally lacks four current provider methods; loading it fatals and PHPStan reports four non-ignorable `method.abstract` diagnostics. Preserve that incompatibility contract. |

`ProviderApiLifecycleTest` proves both historical versions are rejected in both
load orders, without loading their classes or populating the provider registry.
The coverage guard pins the exact SHA-256 identity of each file, rejects a new,
changed or stale exemption, and checks all other maintained files against actual
analyzer selection. Retiring/changing those historical contracts requires fresh
review and removal/requalification of these exemptions. Neither exemption grants
future siblings or split files an analysis waiver.

The small analysis-only `WP_CLI_Command` base declaration reflects upstream
WP-CLI v2.12.0's actual constructor contract, with source-blob provenance in the
file. It is analyzed itself and never loaded by the product or fixture runtime;
installed WP-CLI still provides the real class. Dynamic API constants in the
integration profile represent the separately installed host, whose identity is
checked by those harnesses, rather than the source checkout's current literals.

PHPStan occurrence annotations retain intrinsically invalid calls and historical
host contracts, magic-property probes, externally mutated fixture state and
locked-tool implementation APIs. The exact identifiers and reasons remain beside
the probes; no blanket ignore, baseline or broad ignored-error configuration is
allowed. Removing annotations must expose the intended diagnostic, while an
adjacent unrelated violation remains rejected. Exception dispositions are grouped
by these contracts, not by diagnostic counts, and require independent review.

WPCS native I/O exceptions preserve real inode/permission/atomic-write semantics,
private disposable test paths and exact encoded bytes. Framework names and
co-located test collaborators have declaration-local allowances. Broad native-I/O,
class, function, nonce and CLI output disables and whole-file XML exemptions are
removed. Only caller-bound view locals retain the exact variable-prefix allowance;
new functions/classes/constants/hooks in those views remain checked. Production
executable PHP is unchanged; four map PHPDocs now accurately include numeric IDs
coerced to integer keys by PHP. A developer-only ZIP safety loop now uses native
`numFiles`, with regular and malicious-entry regression controls.

## Current PHP naming contract

All owned PHP methods, properties, parameters and variables use ASCII snake_case,
including public contracts, interface implementations, inherited owned overrides,
view bindings, scripts and test helpers. `.phpcs.xml` applies `RANOwnedMethods`
and WordPress variable naming to the complete owned PHP tree rather than a list
of completed cohorts. Native PHP magic methods keep their required names. Any
other framework-owned declaration or property must have an exact-line exception
that identifies its actual owner; pre-release compatibility is not a deferral.

The public API versions are the `RAN_BOOSTER_*_API_VERSION` constants in
`ran-booster.php`. Admission guards and consumers must match the exact version
they use.

This naming was adopted in stages under
[#167](https://github.com/RocketsAreNostalgic/ran-booster/issues/167). The
[full record of those stages](https://github.com/RocketsAreNostalgic/ran-booster/blob/632e5a5bb22a5aaccc2f734711d6f049efdb399d/CONTRIBUTING.md#historical-naming-cohort-record)
stays in Git history.

Owned callers, callback descriptors, named arguments, fixture overrides, mocks
and reflection references follow the renamed symbols. There are no old-name
aliases. Persisted and wire keys, WordPress hooks, request/response schemas,
headers, nonce payloads, permissions, state transitions and failure ordering keep
their existing behavior. Foreign receivers retain their actual owner’s names.

Installed packages expose explicit typed getters without magic property
dispatch. WordPress header keys such as `PluginURI`, `ThemeURI`, `AuthorURI`,
`TextDomain` and `DomainPath` stay unchanged.

## Current standards coverage and exceptions

The condition and parameter rules now apply by default throughout the PHP tree:
Yoda conditions, unused parameters (including inherited/interface implementations)
and reserved parameter names no longer use migration-cohort include lists.
Foreign/native signatures, fixed callback slots and implicit template/`compact()`
uses have declaration-local explanations. Owned private parameters and their callers
must not retain dead arguments merely because a class implements an interface.

Under the accepted pre-public-beta naming policy in #167, owned public parameter
names do not justify reserved-keyword exemptions. `Theme::from_wp_theme_object()`
uses `$wp_theme`; `Plugin::from_wp_array()` uses `$plugin_data`; the
`ManagedRepository`, `RepositoryDescriptor` and `RepositoryReference` constructors
use `$is_private`. Named callers must use these names; no compatibility aliases
are added. Positional argument order, defaults, the DTOs' public readonly `$private`
properties and their `private` wire fields remain unchanged. The current eight
consumer candidates have no affected named calls or parameter-reflection contracts.
Locked-checker mutations of all five real declarations must report the original
reserved-name diagnostic. Runtime tests exercise the new named arguments alongside
existing positional calls; installed WordPress proof exercises the theme factory.

The inherited profile is WordPress-Extra plus PHPCompatibilityWP and the RAN
syntax baseline, not every WordPress-Docs rule. Full PHPStan path coverage is
enforced at level 8, with selective level 9 across `RAN/Secrets/`,
`RAN/Webhook/`, `RAN/RepositoryProvider/`, and `RAN/Portability/` via
`phpstan-level9.neon`; it does not imply repository-wide level 9 or maximum
analysis depth. The [standards scope inventory](docs/php-standards-coverage.md)
records the remaining specific exclusions and their rationale. The former blanket
exemptions in 29 test/harness files are removed; a token-aware guard rejects new
whole-file or all-rule suppressions. Specific native/runtime fixture exceptions
remain explicit and do not constitute a blanket security clearance.

`StandardsCoverageTest` feeds positive and negative fixtures through the actual
locked checker and this repository's ruleset. It proves new paths receive checks,
inherited classes cannot conceal unused private parameters, reserved names are
reported and a local exception does not suppress the next declaration. Keep
exceptions specific, justified and reviewable; do not add blanket exclusions to
make the canonical command pass.

Core locks `ran/coding-standards` v1.1.0 at
`10773754411825e0eaa7fccdcf749add98719f13`. This development-only adoption
retains the consumed rulesets and owned-method sniff from v1.0.1 while adding
the guarded `testVersion` ruleset fix and the opt-in `RANSecurity` strict PCRE
anchor sniff. Core's checks, exceptions and PHPStan enforcement remain
independently controlled here.

The v1.0.1 release introduced a message-specific exclusion for
`WordPress.Security.EscapeOutput.ExceptionNotEscaped`: exception messages are
diagnostic values, and escaping belongs at actual output boundaries. Core removes
redundant test-only annotations and the characterization-path XML rule. Shipped
PHP retains its original annotations because the separate required installed
Plugin Check scanner uses its own WPCS profile and still reports this message.
Any alignment of that scanner needs a separate explicit decision. Mixed test
annotations retain their other selectors and explanations. Output escaping,
nonce and sanitization checks remain enabled; this adoption does not certify
every existing exception.

The local standards guard also rejects rule `include-pattern` selectors,
`phpcs-only`/`phpcbf-only` conditional elements, and unreviewed PHPCS config values
(including success-on-error settings). Actual checker mutations prove the hidden
JSON diagnostic or zero failure status before the independent guard rejects them.
Locked PHPCS ignores relative mode on rule-specific patterns: the generated Admin
Shell variable exception therefore retains its suffix patterns, while the existing
tracked-file guard rejects every matching path except the exact parity-checked
`views/generated/ran-admin-shell.php` and `views/generated/ran-admin-shell-footer.php`.
Nested same-path and case-variant matches
require explicit review; a suffix neighbor still receives the diagnostic. This
limitation is protected by include-or-fail inventory rather than represented as
an exact-path XML capability that the locked checker does not implement.
