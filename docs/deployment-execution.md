# Deployment execution

## Database admission boundary

Every managed-package or deployment-attempt storage operation first uses the
same request-cached database capability preflight as activation and schema
upgrade. The supported envelope is MySQL 8.0 or newer or MariaDB 10.11 or newer
with InnoDB available; MySQL 8.4 LTS is the production recommendation. SQLite,
PostgreSQL, unknown engines and unverified database-translation drop-ins are
rejected before custom-table access.

An already-active incompatible site is not deactivated and receives no repair
DDL. Package storage, Transporter, manual and webhook deployment, and the worker
remain paused. The webhook route stays present and returns a retry-safe
unavailable response. Read-only compatibility Troubleshooting remains
available so an operator can restore a supported database without losing the
stored tables or schema-version option.

This guide documents the current runtime deployment path in RAN Booster. It is
based on the implementation in `RAN/Deployment/`, the normalized branch-updater
package, and the supporting Git provider, storage, and WordPress integration
types.

For the operator-level trigger sequence and every Booster, shared-updater, and
WordPress handoff for both published releases and tracked branches, begin with
the [package update orchestration guide](package-update-orchestration.md).
Before proposing a new shared updater, installer, lock, receipt, credential
lifecycle, or release/branch abstraction, also review the private durable
package update decision register.

## What the runtime path does

A deployment begins when `DeploymentCoordinator` receives a manual command or a
queued web hook attempt. The coordinator only runs after `PackageMutationGuard`
confirms the current site is a supported single-site WordPress installation and
that filesystem mutation is allowed.

The runtime path is intentionally serial:

1. Admission and claiming happen in the deployment-attempt table.
1. The coordinator constructs an `AdmittedBranchHostAdapter` and delegates the
   admitted attempt to `rocketsarenostalgic/wp-branch-updater`.
1. The normalized branch updater acquires and validates the provider archive;
   the Booster host boundary supplies provider custody, local readiness and
   capacity checks, durable journal updates, and target facts.
1. The admitted runner makes its last provider branch-head check, then acquires
   the shared WordPress updater lock before filesystem mutation. Under the lock
   it re-checks the target, downgrade, artifact identity, maintenance state and
   mutation fence before using its WordPress Core package executor.
1. The attempt is finished with a terminal `DeploymentOutcome`.

Branch-source manual installs and updates share this execution machinery. Web
hook entries are admitted as queued attempts and can later be claimed by the
worker path. Prospective published-release installation uses the separate
request-local release facade and does not create a deployment attempt.

## Core classes

The main Booster runtime types are:

- `RAN\Deployment\DeploymentCoordinator`
- `RAN\Deployment\AdmittedBranchHostAdapter`
- `RAN\Deployment\DeploymentAttemptRepository`
- `RAN\Deployment\DeploymentAttempt`
- `RAN\Deployment\DeploymentOutcome`
- `RAN\Deployment\DeploymentState`
- `RAN\Deployment\DeploymentRequest`
- `RAN\Deployment\PackageMutationGuard`
- `RAN\Deployment\WordPressWorkerWakeup`

`DeploymentCoordinator` owns Booster admission, history and the composition
boundary. It accepts a manual `PackageOperation` or claimed attempt, constructs
the bounded host adapter, and delegates synchronous branch lifecycle ordering
to the normalized branch updater.

`AdmittedBranchHostAdapter` translates the already-admitted Booster snapshot
into the updater's admitted contracts. It owns no lifecycle sequencing; it
provides provider archive access, durable attempt transitions, target facts,
the shared updater lock and the WordPress package-execution boundary required by
the external runner.

`DeploymentAttemptRepository` is the durable queue and journal. It stores one
row per attempt and uses the same table for admission, claim, transition, and
history queries.

`DeploymentOutcome` is the closed terminal result. It does not store arbitrary
provider output; it only stores one of the fixed outcome codes that map to a
final attempt state.

`DeploymentState` is the only persisted attempt state machine:

- `queued`
- `running`
- `succeeded`
- `failed`
- `needs_attention`

## Deployment history retention

The journal and Activity reports share the ordinary-history settings:
`RAN_BOOSTER_HISTORY_ROWS` defaults to 2000 (integer 200–100000), and
`RAN_BOOSTER_HISTORY_DAYS` defaults to 30 (integer 1–365). Invalid values use
the corresponding defaults and appear in Troubleshooting. The former
`RAN_BOOSTER_MAX_ATTEMPT_ROWS` setting is retired; no historical rows are imported.

Admission prunes at most 100 aged successful, failed or operator-resolved rows,
then removes only the oldest eligible rows needed to reserve its complete batch
within the row ceiling. Queued, running and unresolved needs-attention rows are
protected. If those records leave insufficient room, the admission rolls back
without partial insertion or deletion. Replay memory is bounded by retained
webhook rows; expected-head validation still rejects stale deployments after
an old delivery record is pruned.

The Activity list reads the reporting store; explicit deployment details and
recovery actions read the operational journal. Both use the shared policy with
separate safety exceptions and maintenance batches. Different row populations
mean equal settings do not guarantee identical retained membership.

## Repository download limits

Git providers return an archive of the whole repository for branch deployments.
A configured package subdirectory is inspected after download and does not
reduce the download size. Booster resolves one site-wide compressed-artifact
policy when an attempt is admitted and stores that resolved integer in the
immutable `DeploymentRequest`. Both the normalized branch updater and the
published release updater receive this compressed limit and enforce the same
shared `4×` expanded-content ceiling via
`RAN\UpdaterSupport\V1\ArchiveSafety::maximum_expanded_bytes()`.

- 50 MiB compressed by default.
- 200 MiB expanded by default (`4×` the compressed limit).
- An optional `RAN_BOOSTER_MAX_DOWNLOAD_BYTES` integer in `wp-config.php` may set
  the compressed limit from 1 MiB through 536,870,911 bytes (just under 512 MiB),
  a ceiling that is portable across supported 32- and 64-bit PHP builds.
- Both Branch packages and Published releases derive the same `4×`
  expanded-content ceiling from this compressed limit.

For example:

```php
define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', 150 * 1024 * 1024 );
```

The Booster host adapter uses the same snapshotted compressed limit to bound the
provider response stream and initial temporary-space check, and performs
additional host-side capacity checks after the normalized updater has validated
the archive. Entry-count, path-depth, package-identity and containment
validation belong to the normalized branch updater. An invalid site override
fails closed when a new attempt is admitted. Provider branch-source manual
installs, updates and webhook updates use this admitted path. Published release
inspection, prospective installation and managed updates receive the same
compressed limit through the release updater and enforce the same shared `4×`
expanded-content ceiling via `ArchiveSafety::maximum_expanded_bytes()` alongside
release-specific custody and identity checks; Core also checks prospective
release custody against the current compressed limit. Neither adoption path
downloads an archive.

## Manual and web hook entry points

`DeploymentCoordinator::execute_manual()` handles a protected administrator
request. For installs, it expects a complete package request that already
defines provider, repository, branch, package slug, credential ID, privacy,
and deployment policy. For updates, it reloads the managed package and compares
it to the submitted snapshot before claiming the attempt. A single manual
operation inserts and claims its row, then executes synchronously in that
administrator request. Bulk manual updates instead enter the durable queue.

`DeploymentCoordinator::accept_webhook()` handles authenticated web hook events.
It groups matching events by package, enforces a single provider delivery, and
writes one attempt row per target. Empty deliveries are acknowledged with a
hidden delivery acknowledgement row and no worker mutation.

`DeploymentCoordinator::execute_claimed()` is the cron-only execution path for a
claimed queued attempt, whether it came from a bulk manual action or a web hook.
It refuses to run outside `wp_doing_cron()`.

## Mutation boundary

`PackageMutationGuard` defines the site envelope for package mutation.

- `assert_package_mutation_allowed()` enforces the supported runtime envelope
  (including rejecting multisite) and the WP Pusher coexistence policy.
- `assert_filesystem_mutation_allowed()` checks `DISALLOW_FILE_MODS` and
  `wp_is_file_mod_allowed()` before synchronous manual admission and again when
  execution begins.
- `assert_webhook_dispatch_allowed()` applies the same package-mutation gate to
  web hook admission.
- `assert_plugin_file_allowed()` prevents RAN Booster from attempting to manage
  its own plugin files.
- `assert_deployment_target_count()` caps web hook fan-out at 64 targets.

After archive preparation and preflight, and before it takes the updater lock,
the admitted runner asks the host boundary for its last remote-head
observation where applicable. Under the lock it repeats the local checks: the
frozen target and downgrade rule, artifact identity, maintenance state,
mutation policy and preflight. Only then does it write the mutation fence and
call WordPress. These checks fail closed rather than infer safety from the
updater lock.

## Booster updates

The self-target guard applies to Booster's generic repository deployment path.
Booster updates use a separate, manual WordPress-native adapter supplied by the
shared RAN WordPress GitHub Release Updater Composer package. Booster registers
its target before `plugins_loaded`; the package's request-local broker then
selects one compatible runtime when several plugins bundle the package. The
adapter checks its configured GitHub Releases feed and admits only a newer
release whose GitHub repository ID, release, tag, resolved commit, exact ZIP
asset, size and SHA-256 identify one candidate. Before the adapter offers it, the downloaded
ZIP is re-hashed and inspected for one eligible root plugin PHP header or a
theme's root `style.css`; its version must match the normalized tag and its
Update URI must identify the configured GitHub repository. A two-component
WordPress header such as `2.1` is equivalent to canonical tag `v2.1.0`. A
mismatch, missing or malformed header, unreadable archive, zero ZIPs or
multiple ZIPs is cached briefly and treated as no update. Network failures,
unavailable releases, rate limits and invalid metadata receive the same
fail-closed treatment.
Prerelease Booster versions use the prerelease channel, stable versions use the
stable channel, auto-update remains forced off, and WordPress Core retains
update scheduling, UI and replacement. No web hook or managed deployment
attempt may replace Booster itself.

Core's GitHub repository is public and the shipped Core registration carries
no credential, so verified release installations discover published releases
anonymously without a stored Booster credential. Against a private or
unavailable repository, anonymous discovery fails closed; the temporary
process-only token shim used for earlier pre-public release proof is not a
supported private Core credential path.

## Attempt records

`DeploymentAttemptRepository` projects the 22-column deployment attempt row into
`DeploymentAttempt` objects. The runtime model keeps the row narrow and does not
store arbitrary request bodies or raw provider responses.

The key fields are:

- `source`: `manual` or `webhook`
- `operation`: `install` or `update`
- `package_type`: `plugin` or `theme`
- `package_slug`: the managed package identity
- `provider` and `provider_repository_id`: the provider identity pair
- `requested_ref` and `resolved_ref`: the requested ref and the provider-verified
  immutable ref
- `delivery_id` and `delivery_digest`: webhook delivery identity when relevant;
  administrator-only Activity displays `delivery_id` as **Git provider request ID**
  for cross-reference with provider delivery history
- `state`: the current `DeploymentState`
- `mutation_started_at`: the mutation fence
- `outcome_code`: the closed terminal result code
- `request_json`: the canonical execution snapshot, including the admitted
  `maximum_artifact_bytes` value

`DeploymentAttempt::from_database()` enforces the integrity rules for those
fields. For example, queued rows cannot already contain a mutation fence, and a
terminal row must contain both an outcome and a finished timestamp. During the
pre-release Phase C cutover, only the current nine-key `DeploymentRequest`
shape is supported; older development attempt rows are intentionally not
migrated and should be discarded when resetting a pre-release installation.

Core does not retain the raw webhook body, signature headers, or provider-side
duration. A provider timeout can occur after durable admission, so GitHub or
Bitbucket delivery history remains authoritative for status and timing. Probes
and ignored events create no attempt and no Activity entry. A signed push that
matches no managed package creates no attempt, and Activity keeps one entry per
repository, reason and clock hour naming why it matched nothing; temporary debug
logging records each such delivery, subject to its webhook sampling. Absence from
Activity is therefore inconclusive.

## Webhook operations for administrators

GitHub does not automatically redeliver failed deliveries. For Bitbucket,
enable Request History before you need it and treat its request UUID only as a
cross-reference; do not assume it remains stable across automatic attempts.

HMAC protects deployment authority after WordPress accepts the request; it does
not protect the network, web server, PHP workers, or WordPress bootstrap from
traffic. Keep both WordPress REST callback forms uncached and untransformed.
Optional host or trusted-edge limits and current provider IP ranges are defense
in depth and never replace HMAC.

Switching a package from Branch to Published releases does not remove an
existing provider webhook or local signing-secret setup. The release-managed
package ignores pushes, but another branch-managed package using the same
repository may still need that hook. Retaining it is useful for a temporary
source switch.

For a long-term release source, site or repository retirement, or a callback or
credential change, review the retained setup. First confirm that no
branch-managed package still needs it. Remove the remote provider webhook
before deleting an unused local secret, and preserve owner-shared secrets or
other profiles that still serve branch packages. GitHub webhook management can
remove an identified hook through its verified Remove workflow. For other
providers, remove the hook in the provider UI, then use the provider screen's
**Webhook secrets** view to remove only an unused local secret.

## Request-wide bootstrap characterization

Every supported single-site request loads the same Core bootstrap before
WordPress can distinguish a frontend, REST, admin, cron, WP-CLI, or updater
consumer. Managed release registration performs two package-list queries, then
one exact release-configuration query for each eligible release-managed target;
it also checks and hydrates returned package paths. Saved credential material
remains lazy and is not read merely to register those targets.

Core declares targets after provider registration and sealing at
`plugins_loaded`. The public updater registrar activates once after theme
loading at `after_setup_theme`, priority `PHP_INT_MAX`. Declaration acceptance is not an
active native target; Core projects active status only after the public handle
reports that its hooks are registered.
Deferring it based on `REST_REQUEST`, URI shape, admin, cron, or WP-CLI state
would make native update interception depend on an incomplete request
classifier. The Webhook V1 decision is therefore:

- **GO:** route registration itself performs no database lifecycle check and no
  failure log write. Storage readiness remains enforced when an authenticated
  delivery reaches admission.
- **NO-GO:** do not add request-wide lazy loading, caching, or context gates.
  The two list queries plus per-release-target lookups remain an acknowledged
  request-wide cost until an updater-owned contract can prove a smaller safe
  boundary.

For unrelated REST requests, this removes the only extra webhook-specific
bootstrap operation: the former schema check and possible repeated failure log.
For matched webhooks, the route now proceeds directly to bounded provider,
request, signature, and storage handling. No option, schema, cache, public API,
or persistent state is added by this decision.

## Recovery behavior

The terminal outcome codes are defined in `DeploymentOutcome`:

- `deployed`
- `no_change`
- `provider_failed`
- `provider_request_invalid`
- `provider_credential_rejected`
- `provider_credential_unavailable`
- `provider_access_denied`
- `provider_repository_missing`
- `provider_reference_unavailable`
- `provider_repository_changed`
- `provider_redirected`
- `provider_rate_limited`
- `provider_unavailable`
- `archive_compressed_too_large`
- `archive_expanded_too_large`
- `archive_limit_invalid`
- `preflight_failed`
- `downgrade_blocked`
- `lock_unavailable`
- `policy_blocked`
- `stale_event`
- `upgrader_failed`
- `activation_failed`
- `worker_stopped`
- `interrupted`
- `restoration_uncertain`
- `maintenance_remaining`
- `installed_version_mismatch`
- `activation_state_changed`
- `persistence_uncertain`

The code-to-state mapping is fixed:

- `deployed` and `no_change` finish as `succeeded`.
- operational failures finish as `failed`.
- `interrupted`, `restoration_uncertain`, `maintenance_remaining`,
  `installed_version_mismatch`, `activation_state_changed`, and
  `persistence_uncertain` finish as `needs_attention`.

This is the visible recovery contract: Booster records what happened, keeps the
attempt row, and leaves ambiguous results for operator reconciliation instead of
pretending they succeeded.

When the runner throws after admission (a database or lock-storage failure, a
PHP error), the coordinator logs only the exception class and code, then
applies the confirmed-stopped transition itself: `worker_stopped` before
mutation began, otherwise `interrupted`. Ordinarily the mutation lock is
released before the journal finishes, so a lock-release or finish failure after
a deployment that actually completed is also recorded as `interrupted` (needs
attention). That is conservative and consistent with reconcile semantics, but
it reports a completed deployment as needing attention. When WordPress's
temporary-backup restoration fails after files were moved, however, Booster
intentionally retains `auto_updater.lock` so a later update cannot overwrite
the surviving backup; inspect the installed package—and recover it if
needed—before the lock expires after one hour or is released, because expiry
ends backup protection. A webhook attempt then follows the
normal background failure notification. If the row cannot be written, the
attempt stays `running`, nothing is recorded in Activity, and a manual action
shows a fixed "left running" notice (HTTP 409) with the random reference and a
link to the Reconcile stopped worker form. A row already settled by someone
else, for example an operator reconcile, keeps the original failure. Activity records
`deployment_settled_by = runner_throw` only for automatic settlement after a
throw. Operator reconciliation does not add it. When an interrupted attempt is
reviewed, Activity facts are rebuilt from the attempt, so this fact is removed.

On cron, the worker reports that left-running case as `contended` with the
attempt reference; nothing consumes the status.

## Background failure notifications

After a webhook attempt reaches `failed` or `needs_attention`, Booster follows
WordPress's background-update pattern:

- the site administrator receives one email containing only the package slug,
  provider code, closed outcome message, support reference, and Deployment
  activity link;
- administrators see a dismissible error notice across WordPress administration
  screens;
- an affected managed plugin receives an inline error row on the Plugins screen;
  and
- Deployment activity remains the durable source of detail.

The notification path runs only after the terminal attempt has been written.
Email failure cannot change the deployment result or cause the package operation
to run again. Notice dismissal is per user and is fingerprinted from the current
set of failed attempts, so a newly failed attempt reappears. The current status
for a package is cleared when its newest attempt is no longer a webhook failure.
No credential value, provider response body, request header, repository secret,
or signed URL is included in the notice or email. Failure emails are on by default
and may be toggled under **Booster → Settings → Notifications** or locked in
`wp-config.php` with `define( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS', false );`
(or `true`; non-boolean values fall back to `true` and are reported as invalid in
Settings and Troubleshooting → Installation). Disabling failure emails leaves admin
notices and inline plugin error rows active.

## What to read next

- [Package update orchestration](package-update-orchestration.md)
- [Provider extension contract](provider-extension-contract.md)
- [Custom git vendor setup](custom-git-vendors.md)


## Incomplete package deletion

Booster checks the exact physical deletion target, including the whole directory
for a directory plugin or theme. Missing metadata is not complete deletion.
If files remain, management stays Disabled. If metadata has gone, restore the
genuine package files and metadata before requesting a fresh existing management
recovery confirmation; the installed-target check cannot confirm a partial
package with no recognizable metadata. Do not invent headers or reuse an old
confirmation. Uncertain file or management state does not report successful
removal.
