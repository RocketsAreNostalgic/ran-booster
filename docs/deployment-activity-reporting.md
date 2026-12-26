# Deployment activity reporting

## Bounded implementation decision

Core must commit the deployment transition and its Activity projection together,
and both existing stores must apply one ordinary-history policy. Independent
retention settings would leave the accepted requirement incomplete. A new policy
class, event queue or outbox is unnecessary for these two existing stores on the
same database connection.

The follow-up repair is allocated 60 added / 25 removed production lines
(35 net): one shared-policy method on ActivityStore, existing journal pruning,
and the deployment slug projection. It adds zero concrete types or persistent
state and two site configuration keys. Final measured deltas are recorded in
the PR.

## Persistence and readback

The engine-review repair is allocated 20 added production lines in the existing
ActivityStore, with no new type, schema or public reporting interface. Coupled
correlation writes must inspect the live InnoDB engine while holding the table's
metadata lock inside the journal transaction. A schema marker or install-time
check alone cannot guarantee rollback after a later table-engine change.

The deployment-attempt table remains the operational ledger for queue admission,
worker recovery, mutation fences and operator resolution. The Activity table is
the source for the Troubleshooting Activity list and its bounded history.

Each deployment attempt uses its journal correlation as the Activity correlation.
Core creates the incomplete Activity row in the same InnoDB transaction as
admission. Queue claims, resolved-reference and mutation progress, terminal
outcomes, confirmed worker reconciliation and operator review update that row
inside the transaction that changes the journal. A missing or rejected Activity
write aborts that transaction. The reporting API therefore cannot claim a
terminal result while the corresponding journal transition rolls back, and the
journal cannot admit new work without its Activity row.

Caller-supplied correlation admission and correlation-addressed progress/completion
inspect the live Activity table engine and required indexes before writing. Their table read holds a
metadata lock through the caller's transaction, preventing a concurrent engine
conversion between verification and commit. A non-InnoDB or unreadable table
rejects the write so the journal transaction rolls back; it cannot leave an
orphan report. Verification requires the full primary ID, unique correlation,
history and context-summary indexes; a prefix or composite correlation index
does not satisfy correlation uniqueness. Installation verifies the same contract.
History reads do not inspect schema. This guard performs no DDL or automatic
engine conversion.

For these journal transitions, Activity is a deployment dependency: unavailable
or incompatible reporting storage blocks the transition. This is the accepted
consistency trade-off. Ordinary optional check reporting retains its separate
failure policy. A database rollback cannot undo a filesystem mutation; an
uncertain outcome remains recoverable through the operational journal.

No transaction spans Git provider calls or filesystem mutation. If a process stops
after a filesystem mutation begins, the Activity row remains incomplete until
the operational ledger can confirm or reconcile the outcome. A needs-attention
row stays visibly uncertain; operator review records progress but does not turn
uncertainty into success or failure.

Activity facts contain only the bounded deployment projection needed by the
history view: attempt ID, package slug, manual/webhook origin, state, requested and resolved
references, mutation and finish times, operator-review time and user ID, and
the normalized outcome code. The
repository credentials, remote payloads and full deployment request are not
copied into the Activity record. The activity list reads rows from the Activity
store only. The deployment ledger remains available for explicit detail and
recovery actions.

Both stores use one ordinary-history policy, defaulting to 30 days and 2,000
rows. Sites may set `RAN_BOOSTER_HISTORY_DAYS` (integer 1–365) and
`RAN_BOOSTER_HISTORY_ROWS` (integer 200–100000). Invalid settings use the
corresponding default and are reported by Troubleshooting. The former
`RAN_BOOSTER_MAX_ATTEMPT_ROWS` setting is retired; clean-start has no compatibility
alias. The two datasets have different row populations and safety exceptions,
so shared settings do not promise identical retained membership.

Activity pages have a limit of 25. Queued/running deployment rows and unresolved
needs-attention rows remain visible outside those history windows and are
excluded from Activity pruning. Once an operator records a review, that row
returns to ordinary history retention; review records the decision without
inventing a deployment outcome. The query remains page-bounded even when older
unresolved work is present.

Journal admission first prunes at most 100 aged terminal/resolved rows, then
reserves space against the same configured row ceiling by removing only eligible
oldest records. Queued, running and unresolved records cannot be removed to make
room; an admission with insufficient capacity rolls back. Retained delivery
acknowledgments continue to bound replay memory. Activity pruning is also bounded
to 100 candidates and protects current-context summaries as well as unresolved
deployments. Maintenance is performed during lifecycle work, with no reader DDL
or new scheduler.
This change does not import pre-existing journal history; clean-start adoption
remains the rollout policy.

## Storage review at the expected workload

The primary workload is approximately ten managed plugins/themes, with modest
headroom around 20–50. Package rows remain current management state, attempts
remain operational authority, and Activity remains reporting. Temporary debug
capture has a separate lifecycle. Earlier 200-row journal/evidence limits were
storage limits, not verified plugin-count caps. A possible agency service would
coordinate separate sites and does not justify fleet infrastructure here.

A deployment creates one Activity row per admitted target; progress and outcomes
update it. Branch checks are explicit actions; release checks begin on updater
discovery events. Workflow, webhook, credential validation and requested
diagnostic operations also create rows. History and package-summary rendering
create none. As an illustrative assumption, two checks per package per day plus
two other operations gives 22/42/102 daily rows at 10/20/50 packages, or
660/1,260/3,060 over 30 days. Actual cadence depends on invoked operations; it has
not been measured on a production site.

Daily Activity maintenance attempts at most 20 batches of 100 deletions. Under
that illustrative workload, seven missed days add 154/294/714 rows, ordinarily
recoverable in one maintenance run. Safety exclusions, concurrent changes and
storage errors can reduce deletion throughput. Retention is a target with safety
exceptions, not an absolute table-size guarantee. The 100,000-row configuration
ceiling remains unchanged, but is not a qualified workload or product target.

Executed presenter measurements show 30/60/150 summary statements for 10/20/50
packages, with zero writes. Native CI measured ten-package summary SQL at about
9–20 ms with 2,000 fixture rows; this does not justify a new batch-summary API.
These timings are disposable-CI evidence, not production-site latency promises.

The prior pruning batch used 1/11/101 statements for 0/10/100 candidates. Native
CI measured 100 deletions at 0.65–1.19 seconds with 2,000 rows and 2.9–5.5 seconds
with 10,000 rows. That demonstrated cost justifies a small bounded change, allocated
at most ten net production lines with no new type, public seam or persistent state.
Pruning now selects at most 100 candidates and deletes that set in one statement,
retaining each captured status and rechecking current observation and deployment
safety protections. Empty batches remain one read; nonempty batches use two
statements. The native concurrent-completion proof also checks that an unchanged
candidate is deleted while a newly protected observation survives. The same
fixture measurement records the resulting timings without a timing gate. No
continuation mechanism, cache or new scheduler is added.

The two configuration option stores use bounded compare-and-swap retries, with
cache refresh, so updates to different entries cannot overwrite one another.
Credential retries apply only the requested fields, preserving concurrent manual
and provider observations. Exhausted retries retain the existing explicit save
failure. Branch verification already uses fresh reads under its mutation lock.

## Branch working-copy refusal

The published branch reason journal refines `policy_blocked` with the typed
`TARGET_IS_WORKING_COPY` reason, and maps `PARENT_VCS_CHECKOUT` and
`FILESYSTEM_UNSUPPORTED` to dedicated operator-facing copy (`parent_vcs_checkout`
and `filesystem_unsupported`). Core ignores foreign detail and all other
reasons. Cleanup supersession and post-fence observations cannot create the
working-copy refusal explanation.

Core passes the existing observed attempt to the terminal transaction. Selection,
adoption, attempt ID, correlation, request and pre-fence state must still match.
A changed observation omits the fact; failed storage still aborts the transaction.
The terminal refinement opts into strict selection reads, including nested reads.
One-shot SQL failures and malformed authority escape to the transaction owner;
confirmed unavailable providers remain ordinary mismatches. Other callers stay tolerant.
The failed refinement transaction writes no terminal outcome, Activity completion
or refusal fact. Under #842, the coordinator then settles the stopped runner in a
fresh transaction: `worker_stopped` before the fence, or `interrupted` after it,
with `deployment_settled_by: runner_throw`. Its terminal `attempt reconciled as stopped`
repository log follows commit. If that settlement also fails, the attempt remains
running without a terminal log. A healthy retry through the coordinator is a new
attempt, not replay of a settled row.
The completion and optional Activity fact `branch_refusal: target_is_working_copy`
commit together. The repository's single `attempt finished` log receives that
singleton only after commit, alongside `peak_memory_mb`.

Manual failure feedback, the background notice and Activity list/detail use one
fixed Core sentence from exact retained, correlated Core install/update evidence.
Missing, pruned, unavailable or contradictory evidence keeps generic policy copy.
HTTP status, outcome, correlation and signed feedback transport remain unchanged.
Attempt JSON, email/filter data and support exports omit the optional reason.

Credential validation and branch archive or head failures may record the original
provider failure's screened `source_code` as a diagnostic Activity fact. It never
selects an outcome or sentence. Branch settlement copies it from that attempt's
carried failure only when the runner reports the same outcome. Recording the
reference adds no selection or adoption reads or locks. The working-copy fact
retains its independent authority checks. Cleanup supersession and runner-throw
reconciliation omit the reference.
Rendering re-screens the stored reference for Core failed or rejected install,
update and credential-validation rows. It does not re-prove the writer's attempt
binding or interpret the code as an outcome or provider identity.
Invalid optional codes are omitted without discarding the outcome. The attempt
snapshot, failure email and support export do not include the code.

Native release message replacement remains held pending a suitable producer
boundary. Other branch reasons need separate work.

## Public actions

Site code and audit tools may use these WordPress actions. Each is per site: it
fires in the site whose tables recorded the event and keeps no network-wide
state.

Use `ran_booster_package_installed` to act after a managed package's files
change, for example to schedule a build. Use `ran_booster_activity_recorded` to
audit outcomes, including failures.

### `ran_booster_activity_recorded`

Fires once when an Activity record's outcome is stored, whatever the operation.
Listeners filter on `operation`: `package.install` and `package.update` cover
both Branch and Releases deployments (stored Branch `install`/`update` rows are
normalized to `package.install`/`package.update` at this public hook boundary);
other package lifecycle operations are `package.adopt`, `package.switch`
(Branch to Releases), `package.switch_to_branch` (Releases to Branch),
`package.unlink` and `package.delete`. Additional operations include
`release.check`, `branch.check`, `credential.validate`, `diagnostics.run`,
`blueprint.export`, `addon.report`, `webhook.*` and `workflow.*`.

The one argument is an array holding only these fields:

| Field | Value |
| --- | --- |
| `correlation` | The record's 32-character reference. |
| `operation` | The operation name, or empty. |
| `provider` | The provider code, or empty for a site record. |
| `subject_type` | `plugin`, `theme`, `repository`, `provider` or `site`. |
| `subject_identity` | The package, repository or provider the record is about, at most 255 bytes, or empty. |
| `status` | `succeeded`, `failed`, `rejected`, `skipped` or `needs_attention`. |
| `reason` | A bounded reason code, or empty. |
| `actor` | The WordPress user ID, or `0` when none is recorded. |
| `started_at` | UTC, `Y-m-d H:i:s`. |
| `completed_at` | UTC, `Y-m-d H:i:s`. |

Messages, remediation text, facts, source context and adoption tokens are not
passed.

Values are screened when the action fires, so older records get the same
treatment. `operation` and `reason` are empty unless they pass Booster's
identifier screen. `subject_identity` is empty unless it has the shape of its
subject type, and is always empty for a repository identity that a provider
reported. That is a shape check, not secret detection.

Starts, ordinary in-flight progress writes, an operator's review, a repeated
write of a stored outcome and a repeated skip that Booster discards fire
nothing. Unconfirmed non-deployment outcomes (release updates and switches,
prospective release installs, package removals, package adoptions and Blueprint
apply verification) keep their stored Activity row `incomplete` with the
unconfirmed stage code while firing `ran_booster_activity_recorded` once with
`status` set to `needs_attention` and `reason` set to that code. A deployment's
outcome waits for its journal transaction: it fires after a verified `COMMIT`
and is dropped on rollback. When nothing listens on
`ran_booster_activity_recorded` or `all`, Booster neither reads the row back
nor fires the action. With a listener attached, the action fires only if the
stored record still holds that outcome; otherwise Booster logs one code-only
`activity.recorded` / `unconfirmed` line when WordPress debug logging or
Booster's capture is on.

Listeners run synchronously in the request or worker that stored the outcome,
so keep them quick and hand slow work off. Booster runs them after its own
completion work for the operation:

- a deployment's finished log, background failure notification and the next
  worker wakeup;
- the result of a dashboard action, such as a manual install, update or
  recovery, credential validation with its expiry observation, diagnostics or
  a Core updates check. Listeners run once that result is settled and before
  Booster sends the redirect, the diagnostics response or the credential
  validation response;
- a branch check's result. On the package screen, listeners run once the
  check's one-time result is saved and its completion line logged;
- a release refresh, including the updater's check loop and its result, and
  the release check that follows a package settings save, whose one-time
  result is also saved and logged first;
- webhook Set up, Validate or Remove, including the chained test ping.
  When the result is shown in place, listeners run just before that response
  is sent;
- a received webhook: listeners run after Booster has finished processing it
  and before the REST response is built and sent;
- a Blueprint export: listeners run after the ZIP is written to the response
  and the export is recorded and logged, and before the request ends. Outcomes
  held by other Booster work the export runs inside fire then too. Listeners
  run inside an output buffer that discards what they print, including
  anything they flush with `ob_flush()`. Booster then closes any plain buffers
  a listener opened above it, but stops at one PHP will not remove or one with
  its own output handler, without running that handler, so a listener's
  exception is never replaced. A listener must not close output buffers it did
  not open: PHP cannot stop one that closes Booster's buffer from writing after
  the ZIP. It must not leave a buffer with its own output handler open either:
  WordPress's `wp_ob_end_flush_all()` runs that handler at `shutdown`, and a
  failure there ends the request. Nor may it leave an unremovable buffer open:
  WordPress cannot flush it at `shutdown` and reports a notice for each
  attempt, and it stays open until PHP exits. For the rest of that request,
  whatever listeners print is discarded the same way wherever Booster
  announces, including outcomes a listener's exception left waiting;
- a Blueprint apply: listeners run after the package's result is settled and
  logged, and before the response is sent, so a listener cannot turn that
  result into a failure;
- an adoption through the Portability API: `apply()` records no Activity row
  of its own, and its runtime and authorization checks run before any hold.
  An outcome recorded while the authorized adoption runs is announced after
  the adoption result is settled, so a listener cannot turn that result into a
  failure, and before `apply()` returns, unless `apply()` was called inside
  other Booster work that holds announcements or inside a WordPress update
  check already holding them. Then the outcome waits with theirs and fires
  when the outermost of them finishes;
- a WordPress update check that Booster did not start, such as the scheduled
  check or the plugins page: when the check writes changed update data, its
  listeners run once `wp_update_plugins()` or `wp_update_themes()` has checked
  its packages and written that data with its own final `set_site_transient()`
  call, whether or not its earlier save was written, so a listener cannot stop
  the remaining packages being checked or that save. The check's earlier save,
  other saves made while it runs, including one made inside that final save's
  own filters or by another check started inside it, and Booster operations
  that finish meanwhile do not release them. A save that started the check,
  such as another transient's pre-save callback, does not count as nesting.
  WordPress fires nothing when it finds the final data unchanged and skips the
  write, or when the check fails to save or an exception leaves it. Those
  outcomes fire when Booster next finishes an operation in that request or, in
  a request where Booster's release checks run, at the end of WordPress's
  `shutdown` action, whichever comes first.

Anywhere else, the action fires straight after the outcome is stored.

A listener's exception is not caught. It propagates as it would from any
WordPress action, after the outcome is stored and Booster's completion work
has run, and the request ends with that error unless something above Booster
catches it. If Booster's own operation throws instead, no listener runs while
that exception propagates, so the caller receives Booster's exception. In both
cases outcomes still waiting fire later in the same request if Booster
finishes another operation, or at the end of WordPress's `shutdown` action in a
request where Booster's release checks run; none fires twice. Catching the
exception further up leaves the hook on WordPress's current-filter stack for
the rest of the request, so catch whatever your listener can throw inside the
listener.

Once `shutdown` has begun, outcomes wait for Booster's own `shutdown` drain
at `PHP_INT_MAX`. Booster's other shutdown work, at `PHP_INT_MAX - 1`,
completes before that drain opens delivery: the native update lock release,
the native release recheck and the fallback for an unfinished switch. A
listener therefore cannot skip that work. Once Booster's `PHP_INT_MAX` drain
has run, later `PHP_INT_MAX` `shutdown` callbacks registered after it deliver
synchronously under the normal rules above. In a request where Booster's
release checks did not register that drain, outcomes still waiting or stored
after `shutdown` has begun do not fire during `shutdown`; they remain durable
in the database.

Delivery is not guaranteed, for example if the process stops after the write.
Activity remains the record.

```php
add_action(
	'ran_booster_activity_recorded',
	static function ( array $record ): void {
		if ( in_array( $record['operation'], array( 'package.install', 'package.update' ), true ) ) {
			error_log( 'Deployment ' . $record['status'] . ': ' . $record['subject_identity'] );
		}
	}
);
```

### `ran_booster_package_installed`

Fires once after Booster installs or updates the files of a managed plugin or
theme, and only when that succeeded. It covers every route:

| `trigger` | Route |
| --- | --- |
| `manual` | An administrator-initiated branch install, update, per-package Reinstall, or bulk-queued Reinstall; a new release install from the install form or a Blueprint; or an install of a chosen release. |
| `push` | A branch deploy started by a repository webhook. |
| `update` | A WordPress update of a package that follows releases, whether automatic or started from the Updates or Plugins screen. |
| `switch` | A switch from Branch to Releases, or from Releases to Branch. |

The one argument is a read-only array holding only these fields:

| Field | Value |
| --- | --- |
| `package_type` | `plugin` or `theme`. |
| `identifier` | The plugin file, such as `example/example.php`, or the theme stylesheet. |
| `slug` | The package folder. |
| `path` | The package folder's absolute path. |
| `source` | `branch` or `release_asset`: what the installed files came from (matching `AdminPackageProjection::source()`). |
| `trigger` | One of the triggers above. |
| `version` | The installed version header, or `null`. |
| `previous_version` | The version it replaced, or `null` for a new install or when Booster did not read it. |
| `branch` | The configured branch for a `branch` source, otherwise `null`. |
| `commit` | The installed commit for a `branch` source, otherwise `null`. |
| `release_tag` | The installed release's tag for a `release_asset` source, or `null` when Booster cannot confirm which release WordPress installed. |

Text values are `null` when empty, longer than 255 bytes or holding control
characters. Credentials, provider responses, messages and package settings are
never passed. Booster manages only plugins that live in their own folder, so
`slug` and `path` always name that folder.

The action never fires for a failed, rolled-back, refused or unverified
operation, for a branch check that finds nothing new, for a working copy that
Booster refuses to deploy over, for linking a package that is already
installed, or for a WordPress update of a package Booster does not manage.

It fires after the updater lock is released, so a listener never runs while
the install holds it. WordPress's automatic updater keeps its own lock until
its whole run ends; for those updates the action fires once WordPress deletes
that lock, and only if the update is still installed then. WordPress may have
rolled it back after its fatal-error check. A branch deploy fires after its
Activity outcome is stored. Listeners run synchronously in the request, worker
or cron run that installed the package.

A listener's exception is caught and logged by class and code, and the install
stays successful. As with any WordPress action, it stops later listeners on the
hook in that run.

Delivery is not guaranteed, for example if the process stops after the
install. Activity remains the record.

Keep listeners quick. Schedule the slow work instead of doing it in the
listener:

```php
add_action(
	'ran_booster_package_installed',
	static function ( array $package ): void {
		if ( 'plugin' === $package['package_type'] && 'example' === $package['slug'] ) {
			wp_schedule_single_event( time(), 'example_build_assets', array( $package['path'], $package['version'] ) );
		}
	}
);
```

Action Scheduler's `as_enqueue_async_action()` or a non-blocking request to a
CI webhook work the same way. Before building on the site, consider:

- A build that runs inside the listener blocks the request, worker or update
  that installed the package.
- Building on the web server needs the build toolchain there and write access
  to the package folder.
- The next install or update replaces the package folder, including anything
  built into it.
- The recommended path is to build in CI and publish the built files in the
  release ZIP, so the site installs files that are ready to run.
