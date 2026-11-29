# Package update orchestration

## Purpose

This guide explains how an already managed plugin or theme moves from a remote
source to WordPress's filesystem. It covers the two runtime mechanisms:

- a package tracking published GitHub Releases; and
- a package tracking a Git branch, updated either manually or by Push-to-Deploy.

The active paths are prospective release installation, native release Update,
and tracked-branch deployment. All use WordPress's installer. Prospective and
branch operations acquire Booster's wrapper for WordPress's updater lock.
Native Update stays in WordPress's update transaction while Booster snapshots
local authority before remote work and fences mutation with that same lock.
The paths do not share discovery, archive acquisition, scheduling, or
operational history.

> A Git branch named `release/*`, including a Release Please release-PR branch,
> is still a **branch source**. It becomes a **published-release source** only
> after an eligible GitHub Release and its conforming assets have been
> published. Release Please prepares versioning, tags, and releases; it is not
> a runtime deployment engine and does not make WordPress ZIPs by itself.

## Decision history

Before proposing a new updater, installer, lock, receipt, credential lifecycle,
public facade, or shared release/branch abstraction, review the
[package update decision register](package-update-orchestration-decision-register.md).
It preserves material NO-GO and deferred approaches,
their evidence, and the specific triggers that would justify reconsideration.
That audit trail does not override the current runtime behavior documented here.
In particular, the register is the durable history for the removed exact
release Reinstall path and its receipt/finalizer NO-GO; this guide does not
present that retired operation as current behavior.

[PU-035 and PU-036](package-update-orchestration-decision-register.md#2026-08-28-repository-exclusivity-and-multi-package-releases)
record the repository relationship policy: on this site, one exact Git provider
and stable repository ID supplies multiple Branch packages or one Release package,
never both. Inactive packages and Disabled policies still count. A sole root
package can switch modes; subdirectory packages remain Branch-only. Existing
conflicts pause Release updates without changing files or records and use the
ordinary Return to Branch action to remove the conflict.

This is a product limit, not a filesystem limitation. Allowing Branch companions
in future would be a narrower decision than supporting several Release packages.
The latter is a deliberate non-goal. Release publishing may remain manual or
use the author's own workflow, provided the artifact satisfies Booster's
existing single-package ZIP, Update URI and integrity contract.

The bundled controls keep fixed, purpose-specific request and result adapters.
Core does not publish a generic availability, result-normalization or
post/redirect/get protocol, and providers cannot dispatch arbitrary release
operations or payloads through the controls. These adapters are internal
implementation details rather than a new extension seam.

Booster's own update target has a separate installation-provenance gate. See
[Booster Core self-updates](core-self-updates.md) for the official-package
marker, source-checkout protection, explicit override, runtime-only handoff,
administrator messaging, and release proof.

## Archived Release Deployments add-on

The standalone
[`ran-booster-release-deployments` repository](https://github.com/RocketsAreNostalgic/ran-booster-release-deployments)
is archived. Its release-management tasks now belong to Core's controls and
the selected provider's capabilities; bundled GitHub supplies these capabilities.
The [August 2026 removal of standalone product identity](https://github.com/RocketsAreNostalgic/ran-booster/commit/379080c4ceb9764561e283a284a5c7f035032be1)
is already landed. This is an existing retirement, not a new adaptation or
retirement program.

The archived README's Add-on API 15 and optional public Prospective Release
API 5 requirements describe that historical add-on line. Current Core uses
Add-on API 17 and publishes neither old release-facade ready action nor the
prospective-release marker. Changing the add-on's required version would not
restore those contracts. The
[internal prospective facade](admin-composition-contract.md#add-on-generation-and-service-delivery)
is not a replacement public API.

| Historical operator task | Current Core path |
| --- | --- |
| Switch an eligible managed plugin or theme to releases | Open package settings → Releases. While on Branch, check eligibility or list published versions for Stable or Preview. **Use releases** lets you confirm the latest eligible release or a published release matching your installed version, when available. The switch installs that ZIP and leaves Updates on Manual. |
| Follow stable or preview releases | Choose the release track in package settings. Preview includes eligible prereleases and stable releases, never drafts. Changing track does not install or downgrade. |
| Refresh an existing release-managed package | **Check releases** on managed Plugins or Themes; **Open WordPress updates** hands installation to WordPress. Disabled, Manual and Automatic retain their distinct authority. |
| Install a not-yet-managed plugin or theme from a release | Use Core's Install Plugin or Install Theme release controls. Listing is metadata-only; inspection validates and discards the ZIP; Install freshly acquires it and verifies the inspected selection. Partial or uncertain outcomes do not claim adoption. |
| Return to the retained branch | In the Branch view, **Use branch** transfers update authority back to the retained branch without deploying files or removing repository webhooks. Source switching preserves Disabled and Manual and resets Automatic to Manual. Previously installed release files remain in place until a separate Branch deployment (**Reinstall** or Push-to-Deploy); if the branch's header `Version` is lower than the installed release version, Booster blocks the deployment before changing files. |
| Prepare release automation for an eligible repository | Core's release-workflow helper assesses, previews and explicitly proposes an initial draft setup PR, with outcome readback. The maintainer owns merge and subsequent files. |

The historical helper's template-update operations are deliberately absent
from the current [initial-only workflow contract](provider-release-workflow-api.md#initial-only-contract).
They are not a remaining retirement task. Providers without the required
capabilities remain unavailable for the affected controls; ordinary provider
registration does not promise release parity.

### Retained installations and custody

An archived checkout, old ZIP or compatibility fixture is historical evidence,
not a supported current extension or an instruction to activate it. Core's
[hard-cut regression](../tests/Runtime/ReleaseManagementCutoverBootstrapTest.php)
checks removal of the old seams and leaves obsolete
`ran_booster_release_deployments_setup_records` untouched without reading or
migrating them into current workflow authority. Historical record names do not
establish current ownership or permission to delete them.

Before any separately authorized cleanup, inventory the exact installed Core,
provider and add-on builds, activation state, package source/configuration,
workflow records and recovery material. Retain evidence needed to restore or
explain that installation. Deleting Core removes its verified local records,
credentials sidecar and database key; a selected
[Transporter export](portability-briefcase.md) is not a full backup. Installed
managed package files, remote credentials and provider-side webhooks have
separate custody. Source inspection or an old disposable-site proof does not
establish that uninstalling or deleting a retained installation is safe.

This mapping describes current source controls. It does not establish satellite
publication, qualify an installed build or clear manual acceptance and recovery
holds. Any demonstrated unmet task needs a separate scoped decision, not an
adapter to the retired public contract.

## Adoption identity and recovery

Each managed plugin or theme has one immutable `adoption_token`, stored with
its management row. Its canonical format is
`provider:percent-encoded-repository-id:lowercase-UUIDv4`. The provider is the
registered code (`gh` for GitHub.com and `bb` for Bitbucket Cloud); repository
IDs are opaque, case-sensitive strings, not numbers. Percent encoding preserves
embedded delimiters, spaces and Unicode bytes. The parser accepts only the
serializer's exact encoding, bounded to 643 ASCII bytes. Supported hosted
providers already scope repository identity to their authority. A provider
serving several authorities must distinguish them in its stable repository
identity or provider registration; mutable repository names cannot supply it.

Different provider or repository identity requires stopping management and
adopting again. Repository renames that preserve stable identity, branch and
channel changes, credentials, policies and Branch/Release switches retain the
whole token. Re-adoption always creates a new UUID. Existing source revisions,
settings snapshots and access generations remain separate checks. The token is
public identifying data, never a credential or authorization.

Schema 14 adds one nullable management column through an explicit upgrade from
the verified schema 13. The same atomic schema change renames the existing SQL
discriminator from `type` to `package_type`, so already-running schema-13 writers
cannot create tokenless rows after the upgrade. Core's PHP readers retain their
existing `type` values. The upgrade initializes valid existing provider/repository
identities without hydrating unrelated corrupt settings. Interrupted upgrades
preserve already assigned tokens. After upgrade, reads never mint or repair a
missing or malformed token. New installations and imports create identity only
when adoption succeeds; prospective operations have no existing adoption.
Blueprints do not export lifetime identity. Faithful database moves preserve
stored identity; exact clones and restores also copy it and its associated work.
There is no restore-proof invalidation promise.

### Package-management failure and safe removal

Opening a package whose saved settings fail validation shows a failure screen
for that exact plugin or theme. It explains the known saved-configuration problem
and whether Booster can safely stop managing that target. Invalid Booster settings
do not establish that the installed package's files or data are damaged. There is
no unrelated installed-package picker or automatic disconnection.

Healthy package settings keep the ordinary **Stop managing** action in their
Danger zone; deletion remains a separate action. A missing provider, credential
or update-source add-on has its own unavailable state: retain the management link
and restore the missing dependency or access. It is not evidence of corrupt
package settings. General database failures and unidentified inventory failures
show their read error without proposing arbitrary package removal.

For advanced support, the exact-target routes are
`admin.php?page=ran-booster-plugins&recovery=1&recovery_target=PLUGIN_MAIN_FILE`
and `admin.php?page=ran-booster-themes&recovery=1&recovery_target=THEME_STYLESHEET`.
URL-encode the identifier. These routes retain access before complete managed
settings hydration. A healthy target offers **Open package settings**, and an
absent or unverifiable target has no removal form when no management record exists.
The route without a target does not enumerate all installed packages. Opening any
of these routes does not change package management.

When a managed plugin or theme's files are deleted from disk or too damaged for
WordPress to load (missing main plugin file or theme `style.css`), it no longer
appears in the healthy managed table. **Managed Plugins** and **Managed Themes**
show a compact **Unavailable managed plugins** or **Unavailable managed themes**
callout whenever such unregistered managed rows exist (covering both Branch and
Releases across all providers), and direct `?package=<id>` visits route to the
same recovery screen. Stopping management requires explicit checkbox confirmation
bound to the record's adoption token and digest, holds `auto_updater.lock`, and
refuses while an active deployment attempt exists.
Booster never silently prunes management records on page load and never deletes
unregistered directories; after stopping management, distinct feedback reports
whether the folder is already absent or must be removed from disk before
reinstalling.

Confirmation
binds the exact management row and installed plugin main file or theme
`style.css`. Management-only removal accepts stable symlinked installations;
confirmation also captures their link identity and resolved target. Link
replacement or retargeting invalidates confirmation. Destructive removal keeps
its separate filesystem safeguards. **Stop managing** preserves installed files,
activation, package data, shared credentials and deployment history. It only removes the confirmed
management record. Only after confirmed removal, link that installed target
again through the ordinary validated adoption flow; for releases, then enable
release tracking. Prospective
release installation is not the recovery route for retained installed files.
Provider unavailability can prevent validated re-adoption, but does not by
itself prevent local recovery.

For guarded actual-site verification without running the comprehensive disposable
CI harness on retained data, follow
[the package-management failure acceptance procedure](acceptance/package-management-failure.md).

Recovery refuses an unknown source, damaged or absent token, provider/repository
disagreement, ambiguous installed identity, unhealthy storage or changed
confirmation. Legacy rows whose corrupt provider/repository fields could not
be initialized also remain refused. Eligible settings corruption includes
privacy, source revision, policy, subdirectory and release configuration. This
is not database repair. Queued, running and unresolved target work blocks
removal; unknown legacy target attribution also blocks it. The bounded check
refuses more than 64 unresolved operations of the same package type rather than
ignoring an unexamined operation. Independent filesystem writers do not honor
WordPress's updater lock and remain outside its serialization guarantee.

Removal holds the updater lock and locks the management row before inspecting
attempts. Admission locks that same row before inserting work, so a request
captured before removal cannot be admitted for its replacement. Individual and
bulk commands, execution snapshots, release settings and native update authority
retain the captured token. Tokenless legacy update requests remain readable
history but cannot execute; they are not relabelled with today's adoption.

Branch checks and current deployment summaries select the captured lifetime.
Delayed old results remain historical and cannot restore verification or
execution authority. Summary SQL selects a canonical token fragment before
loading bounded candidates, then checks parsed equality; malformed candidates
make the summary unavailable. Target-specific cache cleanup is best effort and
does not make optional reporting storage a recovery dependency. New reporting
consumers must capture lifetime alongside source/revision/access before work,
retain departed-adoption history and leave repository-only activity unassociated.

## The short model

There is one installer but three operational paths:

| Responsibility              | Prospective release install              | Native release Update                       | Tracked branch                                        |
| --------------------------- | ---------------------------------------- | ------------------------------------------- | ----------------------------------------------------- |
| Administrator-facing intent | Release selection and install in Booster | WordPress UI or automatic updater           | Booster Core                                          |
| Remote discovery and trust  | Registered repository provider           | Shared GitHub release updater               | Registered repository provider plus Booster preflight |
| Durable deployment attempt  | No                                       | No                                          | Yes                                                   |
| Queue and worker            | Synchronous protected request            | WordPress's native update system            | Booster attempt table and, for queued work, WP-Cron   |
| Archive downloader          | Registered repository provider           | Shared release updater                      | Booster archive preflight                             |
| Filesystem installer        | WordPress Core                           | WordPress Core                              | WordPress Core                                        |
| Mutation serialization      | Booster acquires `auto_updater.lock`     | Core reuses or acquires `auto_updater.lock` | Booster acquires `auto_updater.lock`                  |
| Final verification          | Core install and adoption postconditions | Updater and Core completion observers       | Booster coordinator postconditions                    |

Booster does not clone a repository into a plugin or theme directory. All three
paths hand one local ZIP to WordPress. WordPress extracts, replaces, maintains
maintenance mode, and applies its normal temporary-backup or rollback
behaviour.

## Ownership and handoff points

| Owner                         | Authority                                                                                                                                                                                                                                     |
| ----------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Booster release controls      | Render release state and actions and pass bounded intent to Core's internal coordinators. They do not receive credentials, download archives, schedule updates, or mutate package files.                                                      |
| Booster Core                  | Owns package source and revision, deployment policy, facade authorization, prospective adoption, managed-package enumeration, native-update authority snapshots and locking, stale-offer suppression, branch admission/history, provider-composed branch preflight, and final management postconditions. |
| Shared GitHub release updater | Implements the bundled GitHub provider's release discovery and archive checks, owns native release caching and its provider-owned WordPress target runtime, and retains exact archive custody until typed handoff. |
| Repository provider           | Owns provider-bound credentials, release candidate ordering, exact release inspection and acquisition, optional native-target construction/status/refresh, plus branch or webhook revision resolution and authenticated archive access. |
| WordPress Core                | Triggers native checks and automatic updates, stores update transients, invokes the upgrader, extracts and replaces files, reports completion, and performs native restoration.                                                               |
| Booster deployment worker     | Claims at most one queued branch attempt during a real WP-Cron run and invokes the same coordinator used by synchronous manual deployment.                                                                                                    |

The word **Core** below means Booster Core unless the text says **WordPress
Core**.

## Optional release assurance checker

The selected updater runtime fires
`ran_wp_github_release_updater_v1_assurance_registration` once, before it
constructs release clients or targets, passing its request-local
`ReleaseAssurance`; it then seals registration. A listener may call
`ReleaseAssurance::register(callable(array<string, mixed>): mixed $checker): bool`
to register exactly one checker. The checker runs only after the updater's
built-in release, digest, archive and plugin-or-theme package checks have
passed.

The callback receives only these normalized, non-secret evidence fields:

- release and repository: `repository`, `provider_repository_id`, `release_id`,
  `tag`, `version`, `commit`, `prerelease` and `immutable`;
- ZIP: `zip_asset_id`, `zip_name`, `zip_size`, `github_sha256` and
  `local_sha256`; and
- `candidate_validation`: `state`, `code`, `release_tag`, `release_version`,
  `package_header_version`, `requires_php`, `requires_wordpress`, plus
  `identity` containing `release_id`, `tag`, `zip_asset_id`, `sha256`,
  `package_type` and `header_file`.

Returning `null` adds no rejection; returning `WP_Error` rejects the candidate.
A thrown exception, any other return type or duplicate registration fails
closed. A supplied error code is sanitized and bounded; the updater otherwise
uses `github_updater_release_assurance_duplicate`,
`github_updater_release_assurance_failed`,
`github_updater_release_assurance_invalid_result` or
`github_updater_release_assurance_rejected`. A checker cannot waive a built-in
failure, receive credentials or archive paths, download or install the package,
or mutate updater state. With no checker, the built-in checks remain mandatory.
Automatic mode additionally requires the updater-owned stable repository ID
and immutable published-release profile at offer time and fresh pre-install;
manual mode does not claim that stronger publication property. `package_type`
and `header_file` preserve the same seam for plugins and themes.

The `immutable` boolean is GitHub-reported release metadata, not proof that the
release attestation or a separate Artifact Attestation was cryptographically
verified. GitHub says an immutable release locks its tag and assets after
publication and automatically creates a release attestation; verification is a
separate consumer action. A future assurance add-on owns that policy, its
attestation retrieval and cryptographic verification against the supplied
release identity and locally calculated SHA-256. It rejects mismatches through
this checker without adding GitHub-specific policy or dependencies to Booster
Core or weakening the updater's existing checks. See
[GitHub's immutable releases](https://docs.github.com/en/code-security/concepts/supply-chain-security/immutable-releases)
and
[release integrity verification](https://docs.github.com/en/code-security/how-tos/secure-your-supply-chain/secure-your-dependencies/verify-release-integrity).

## Booster Core is a separate native target

Booster's self-update target is not a managed package and does not use branch
deployment, managed-package release controls, stored provider credentials, or deployment
activity. Loading the public updater registrar participates in runtime
arbitration. Core declares its self-target only when its self-update policy
allows native discovery.

In the default `auto` mode, only a verified release installation carrying the
build-generated `ran-booster-release.json` marker may consume the configured
Core release feed. Source checkouts and unverified directories remain
runtime-only: the updater runtime and prospective API are retained, but no Core
self-update feed request, native offer, upgrader hook, or updater notice is
created. Core's GitHub repository is public and Core's shipped updater
registration carries no credential, so a verified release installation uses
anonymous public-release discovery through GitHub Releases without requiring a
stored Booster credential; against a private or unavailable repository,
anonymous discovery fails closed, and the temporary token shim used for earlier
pre-public release proof is not product UX.

An operator may force `enabled` only for a disposable update test or force
`disabled` as a narrow site-level freeze. Enabled Core discovery remains
manual-only through the public updater's `manual` policy. Core also rejects
bulk self-updates at its pre-download authority fence, before remote work or
lock acquisition.
These controls do not change managed plugin or theme release policies.

## Trigger matrix

### Published-release tracking

| Trigger                    | Initiator                                                                                 | Immediate handoff                                                                                                          | Can download a ZIP?                           | Can change files? |
| ----------------------- | ----------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------- | ----------------- |
| **Use releases**           | Administrator in Booster                                                                  | Core chooser → confirmed exact release → WordPress install and source transition | One ZIP on confirmed install | Yes, on confirmed install                |
| Request bootstrap       | Booster                                                                                   | Registers each eligible managed target with the shared updater before public selection/activation at `after_setup_theme` priority `PHP_INT_MAX` | No                                            | No                |
| Normal update check        | WordPress scheduled or administrator-driven update check                                  | WordPress calls the updater's host-specific update filter                                                                  | No, metadata only | No                |
| **Check releases**         | Administrator in Booster                                                                  | Core handler → internal coordinator → updater cache clear → WordPress native update check                                  | No, metadata only           | No                |
| **Enable updates**         | Administrator changing a release package's policy from `disabled` to `manual` or `automatic` | Core policy write → update-cache clear → next administration request runs one WordPress native check | No, metadata only           | No                |
| Prospective **Install**    | Administrator selecting an exact release                                                  | Core prospective facade → selected provider → Core installer and adoption                                                  | Yes, one exact installation archive           | Yes               |
| Native **Update**          | Administrator on a WordPress update surface                                               | WordPress upgrader → shared updater pre-download hook                                                                      | Yes, one fresh installation archive           | Yes               |
| Native automatic update    | WordPress's own automatic-updater run, when its final policy decision permits the package | WordPress upgrader → shared updater pre-download hook                                                                      | Yes, one fresh installation archive           | Yes               |
| Status rendering           | Booster                                                                                   | Core controls → internal coordinator → passive updater diagnostics                                                         | No                                            | No                |

There is no Booster release scheduler. **Automatic** makes the updater return an
affirmative native auto-update decision. **Manual** does not force automatic
installation and preserves WordPress's existing decision. **Disabled**
suppresses the managed release offer.

### Tracked branches

| Trigger                                   | Initiator                      | Admission and execution                                                                              | Can change files immediately?         |
| ----------------------------------------- | ------------------------------ | ---------------------------------------------------------------------------------------------------- | ------------------------------------- |
| Single **Reinstall**                      | Administrator in Booster       | One attempt is inserted and claimed, then the request executes the coordinator synchronously         | Yes                                   |
| Bulk **Reinstall selected branches**      | Administrator in Booster       | Eligible attempts are inserted as `queued`; WP-Cron claims and executes one per run                  | No; execution is deferred             |
| Push-to-Deploy                            | Authenticated provider webhook | Matching Automatic branch packages are inserted as `queued`; WP-Cron claims and executes one per run | No; execution is deferred             |
| **Run deployment worker** recovery action | Administrator in Booster       | Re-prompts WP-Cron for already queued work                                                           | No new attempt and no direct mutation |

**Manual** permits explicit branch Reinstall but rejects Push-to-Deploy.
**Automatic** permits both explicit Reinstall and an authenticated matching
push. **Disabled** permits neither.

## Published-release sequence

### 1. Enabling release tracking

1. Booster's release controls receive the protected administrator request to
   use published releases.
2. The Core handler validates capability, package identity, source revision,
   channel, and the purpose-specific nonce, then calls the internal
   release-tracking coordinator.
3. Core repeats authorization and confirms that the package has the required
   release metadata, listing and inspection facets, a stable provider
   repository identity and no native-target registration conflict.
4. In package settings, **Use releases** lists up to eight published
   candidates on the selected track. The chooser compares their versions
   with the installed header using the elected updater's ordering. It offers
   the latest eligible version and, when distinct and available, a release
   matching the installed version. Opening the chooser downloads no ZIP.
5. Both confirmation paths bind the package adoption, installed header
   version, chosen release ID, tag, version, ZIP asset ID and SHA-256
   digest from the listing. Core passes these artifact facts and any
   explicit downgrade consent to
   `ran_wp_release_updater_install_confirmed_release_v1`. The updater
   reacquires the chosen ZIP and checks it before WordPress replaces files.
   A change to the selected asset ID, digest or installed version requires
   fresh confirmation. An unrelated new release leaves the choice valid.
6. A successful switch commits the source change, records the release
   configuration, increments the source revision, clears native custody and
   leaves subsequent updates on Manual. The landing page checks the
   attempt's result against the current revision and hold. A confirmed
   refusal on Branch offers **Use releases** again. An interrupted install
   with a matching hold points to recovery. When an outcome has been
   superseded or cannot be verified, the page reports that explicitly.

Changing Stable/Preview channel later updates eligibility and invalidates the
native transient; it does not install or downgrade.

### Returning to Branch (plugins and themes)

Returning a managed plugin or theme from Releases to Branch is an explicit
transfer of update authority — it never installs a branch commit during the
switch and makes zero remote HTTP requests:

1. **Pre-switch disclosure.** On the package settings Branch tab (or in the
   subdirectory recovery banner on the Releases tab), Booster shows the
   currently active Releases state and installed version (when known), names
   the retained branch (or the repository's default branch), explains that
   installed release files stay on disk, states the policy and webhook effect,
   identifies **Reinstall** / **Push-to-Deploy** as the next deployment action,
   and warns that a lower branch header `Version` blocks deployment.
2. **Authority transfer.** Choosing **Use branch** verifies capability,
   adoption identity, source revision, Branch pause state, single-site runtime
   and the WordPress updater lock (without reclaiming an occupied or expired
   lock). Inside a serializable CAS transition, Core sets `source = 'branch'`,
   increments `source_revision`, records `source_previous = 'release_asset'`
   and `source_changed_at`, clears `release_configuration`, resets `Automatic`
   to `Manual` while preserving `Manual` and `Disabled`, and leaves installed
   files, retained branch/subdirectory settings and repository webhooks
   untouched. Native release caches are invalidated best-effort.
3. **Failure and recovery states.** If the transition fails (`lock_unavailable`,
   `source_changed`, `branch_switch_unavailable`, `source_paused`,
   `unsupported_runtime`, `forbidden`, `invalid_request` or
   `service_unavailable`), the package remains on Releases with no files
   changed and shows an inline recovery notice above **Use branch**.
4. **Distinguishing configured source from installed files.** On success,
   Booster confirms via the `branch_restored` flash and redirects to the Branch
   pane. While `source = 'branch'` and `source_previous = 'release_asset'` with
   no recorded successful Branch deployment since `source_changed_at` (comparing
   attempt timestamps normalized to UTC and bounded by both the active Activity
   day-retention window and row-cap truncation so pruned history never
   resurfaces a stale notice), the Branch pane shows an inline notice naming the
   configured retained branch, stating that previously installed release files
   remain in place, and naming the policy-appropriate next deployment action
   (**Reinstall** or re-enabling **Automatic** for Push-to-Deploy).
5. **First subsequent Branch deployment and downgrade guard.** Branch
   deployments run only against the new source revision and retain all existing
   branch guards. If the retained branch is unavailable on the provider,
   **Check branch** and deployment report that before touching files. If the
   branch archive's plugin or theme header `Version` is lower than the
   installed release version, the branch updater refuses the deployment before
   filesystem mutation with `downgrade_blocked`, leaving the installed release
   files intact and surfacing an inline warning in the Branch pane. Raising the
   branch's `Version` header to match or exceed the installed version lets
   **Reinstall** (or Push-to-Deploy) succeed and settle the package onto Branch
   code; intentional downgrades require a full-site backup or a
   publisher-provided down-migration.

### 2. Registration and normal release discovery

```mermaid
sequenceDiagram
    participant B as Booster Core
    participant U as Shared release updater
    participant W as WordPress Core
    participant G as GitHub Releases
    participant A as Booster release controls

    B->>U: Declare eligible release target before after_setup_theme
    U->>U: Select one compatible bundled runtime
    W->>U: Native update check invokes github.com update filter
    alt cached offer or current state is fresh
        U-->>W: Return cached result
    else cache miss or forced check
        U->>G: List releases and describe exact candidate
        G-->>U: Release, tag/commit, repository, ZIP asset, and digest facts
        U->>U: Check repository, release, asset identity and eligibility
        U-->>W: Return newer eligible offer or no offer
    end
    W->>W: Store native plugin/theme update transient
    A->>B: Read release status
    B->>U: Read passive diagnostics
    U-->>B: Cached status, version, and check times
    B-->>A: Bounded release status
```

The bundled updater beta.24 builds the native offer from release and asset
metadata. A fresh check verifies the stable repository ID and release
identity. A warm check can reuse the WordPress offer. Archive headers and
PHP or WordPress requirements remain unknown until a ZIP is inspected.

Explicitly reviewing a release acquires and verifies its ZIP and then
discards it. Installation resolves the exact offered release and asset again
and verifies the freshly acquired ZIP before WordPress replaces files.

#### Release request budget

The earlier updater's Phase 1A tests recorded the service-layer request counts
below. They remain a historical comparison baseline, not measured Protocol 4
Core integration results or production maxima. The current integration must
measure its exact installed fixture before claiming the same HTTP envelope.
Listing still downloads no ZIP; inspection verifies and discards one ZIP;
prospective acquisition freshly verifies one ZIP without a Core pre-inspection.

The earlier fixtures model a cold cache, one non-full release page,
a direct successful response, the first candidate succeeding, and a stored
stable GitHub repository ID.

Before metadata-first discovery, the same single-page fixture recorded:

| Operation                                     | Logical requests |               ZIP downloads |
| --------------------------------------------- | ---------------: | --------------------------: |
| Native offer discovery and ZIP validation     |                5 | 1 disposable validation ZIP |
| Native fresh pre-install acquisition          |                4 |    1 fresh installation ZIP |
| Full fresh native Update                      |                9 |                           2 |
| Prospective candidate list                    |                2 |                           0 |
| Prospective exact review                      |                5 | 1 disposable validation ZIP |
| Prospective exact acquisition                 |                5 |          1 installation ZIP |
| Full prospective list, review and acquisition |               12 |                           2 |

In that fixture, public and private targets had the same network-request count. A private
target resolves its lazy credential once for each outgoing logical request; a
validated release-asset redirect may add a transport hop without resolving the
credential again. Redirect locations, credentials, signed URLs, and raw
provider responses are not retained by the counters. Each ZIP may add one
allowlisted redirect. An incompatible native candidate adds four logical
requests before the selector can safely try the next release.

The earlier Phase 2A optimization removed the immediately repeated exact
description when a caller had already reconstructed the descriptor in the same
synchronous operation. The native-ZIP cut then removed the manifest and
signature requests rather than replacing them with another sidecar. Both are
acceptable easy wins: remove a call only when its authority is obsolete or the
current operation already owns the exact fact and no freshness boundary lies
between producer and consumer.

The current updater downloads zero archives for routine discovery. An
operator who explicitly reviews a release and later installs it triggers two
separate downloads. The later install validates the release at the time of
replacement.

### 3. Explicit Check releases

1. Booster's release controls receive a protected `admin-post` request.
2. The Core handler checks package type, identifier, source revision,
   capability, and the purpose-specific nonce.
3. The handler calls the internal `ReleaseTrackingFacade`.
4. Core repeats authorization and confirms that the package is still a
   registered published-release target at the expected source revision.
5. Core asks the selected updater target to clear only its package cache and the
   corresponding WordPress update transient.
6. Core calls `wp_update_plugins()` or `wp_update_themes()`.
7. WordPress invokes the updater's native discovery filter. The bundled
   updater checks release and asset metadata without fetching a ZIP.
8. Control returns to the Core handler, which redirects with a bounded result.

No deployment attempt is written. No upgrader runs. **Check releases**
cannot install, update, downgrade, or reinstall a package.

### 4. Native Update to a newer release

```mermaid
sequenceDiagram
    participant O as Administrator or WP auto-updater
    participant W as WordPress Core
    participant B as Booster Core
    participant U as Shared release updater
    participant G as GitHub Releases
    participant F as WordPress filesystem

    O->>W: Start native update for the offered target
    W->>B: upgrader_pre_download: reauthorize local authority
    B->>B: Match live authority to the tuple used at target registration
    W->>U: Continue upgrader_pre_download
    U->>G: Verify live repository ID, re-describe offer, download exact ZIP
    U->>U: Verify size, GitHub/local digest, headers, and immutable file identity
    U-->>W: Return verified local ZIP path
    W->>B: upgrader_pre_install: fence mutation
    alt manual single-package Update
        B->>B: Acquire auto_updater.lock
    else supported WordPress automatic Update
        B->>B: Verify the existing outer lock and wp_maybe_auto_update context
    end
    B->>B: Re-read local authority and compare the snapshot
    B-->>W: Admit unchanged authority or fail closed
    W->>W: Enforce extraction-space boundary
    W->>F: Extract, stage, validate source, and replace package
    W-->>U: upgrader_process_complete
    U->>U: Verify installed version, clear offer cache, record diagnostic state
    W-->>B: upgrader_process_complete
    B->>B: Release the manual token after completion or failed-update restoration
```

The handoffs are:

1. **WordPress → Booster:** at `upgrader_pre_download`, Core records a
   request-local authority snapshot containing the exact source revision,
   release configuration, deployment policy, repository locator and stable ID,
   privacy/credential binding, and installed identity. The snapshot must first
   equal the tuple used to register the updater target earlier in the request.
2. **WordPress → updater:** updater `v1.5.0-beta.9` and later require the exact cached
   offer, repeats the live stable repository-ID check, re-describes the release,
   and downloads and verifies one fresh ZIP.
3. **WordPress → Booster:** at early `upgrader_pre_install`, a manual
   single-package Update acquires `auto_updater.lock`; a supported automatic
   Update proves that it is inside `wp_maybe_auto_update` and still owns
   WordPress's outer token. Core then re-reads local authority and compares the
   snapshot before WordPress's mutation callbacks.
4. **Updater → WordPress:** the updater returns its claimed local path.
   WordPress does not download the remote URL again.
5. **WordPress → updater and Booster:** completion updates native diagnostics
   and releases Core's manual lock token. A failed update with a temporary
   backup defers release until after WordPress's shutdown restoration.
   Automatic runs leave the outer token to WordPress.

WordPress owns the scheduled or interactive update run, maintenance mode,
replacement, and native restoration. The updater owns release trust and archive
custody up to the local-path handoff. Core owns the local authority snapshot and
the mutation fence. Managed multi-target native Update and direct
`WP_Automatic_Updater::update()` outside the supported automatic-update action
fail closed. Native Update does not create a Booster deployment attempt.

### 5. Prospective first installation

1. An administrator selects and inspects an exact release. Core resolves the
   repository and its stable provider repository ID; the selected provider
   binds that identity to the release fingerprint.
2. Install repeats capability, nonce, channel, repository, release ID, tag, and
   fingerprint checks, then freshly acquires and verifies the exact release
   archive.
3. Core acquires `auto_updater.lock` and rechecks that the derived plugin or
   theme identity is not installed, active, or already managed. It also refuses
   Booster's own folder, an occupied install folder, any unresolved Branch
   install of that package type or unresolved Branch deployment of the same
   folder, and a Preview track that the saved site setting, read fresh, now
   pauses.
4. The updater transfers its claimed file once. Core repeats all of the step 3
   checks, because the handoff runs provider code. It then constructs the
   existing `PreparedArtifact` from the retained digest and local file identity
   and hands that local ZIP to Branch Updater's `WordPressCorePackageExecutor`.
5. WordPress installs the package. Core clears WordPress's plugin or theme list
   cache, which a failed install leaves in place, verifies installed identity,
   version and unchanged activation state, then adopts the package as a Manual
   `release_asset` source with release configuration and stable repository ID.
6. Artifact cleanup and lock release finish before success is returned. An
   installed but unadopted package or uncertain cleanup is reported explicitly;
   it is not silently treated as managed.

## Tracked-branch sequence

### 1. Manual single-package Reinstall

1. Booster receives a protected package action.
2. Core checks the WordPress capability and nonce, rejects Booster self-update,
   and validates the submitted package snapshot.
3. `DeploymentAttemptRepository` transactionally rejects contention, inserts a
   `queued` row, and immediately claims it as `running`.
4. The same administrator request calls `DeploymentCoordinator`; no WP-Cron
   wait is involved.
5. The coordinator verifies the frozen branch source and deployment policy.
6. The provider resolves the requested branch or ref and prepares an
   authenticated archive request bound to its immutable revision.
7. Booster preflight downloads that repository ZIP once and verifies archive
   bounds, containment, package identity, version, free space, and the
   provider-resolved immutable ref.
8. Booster records the resolved ref, acquires WordPress's
   `auto_updater.lock`, and repeats the source snapshot and artifact-integrity
   checks.
9. Booster marks the mutation fence and hands the local ZIP to
   `RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor`.
10. WordPress installs or updates the package and emits its completion result.
11. Booster verifies maintenance-mode cleanup, installed version, unchanged
    activation state, and managed-package identity.
12. Booster cleans the archive, releases the lock, and finishes the durable row
    as `succeeded`, `failed`, or `needs_attention`.

The button is labelled **Reinstall** because it deliberately deploys the saved
branch again and overwrites local changes. It is not a remote newer-version
query. A downgrade remains blocked without an explicit recovery workflow.

### 2. Push-to-Deploy

```mermaid
sequenceDiagram
    participant G as Git provider
    participant R as Booster REST webhook
    participant D as Attempt repository
    participant C as WP-Cron worker
    participant B as Deployment coordinator
    participant P as Repository provider
    participant W as WordPress Core

    G->>R: Signed push delivery
    R->>R: Bound size, retain allowed headers, verify signature, normalize event
    R->>B: Authenticated provider event and body digest
    B->>B: Match Automatic branch packages by provider ID, repository, and branch
    B->>D: Admit delivery and package attempts transactionally
    alt replay of same delivery and digest
        D-->>R: Existing result; no new attempt
    else conflicting reused delivery ID
        D-->>R: Conflict; no mutation
    else new matching delivery
        D-->>B: queued attempts
        B->>C: Schedule one-shot ran_booster_run_deployment
        R-->>G: 202 accepted
    end
    C->>D: Claim oldest queued attempt as running
    C->>B: Execute claimed attempt
    B->>P: Prepare authenticated immutable archive
    P-->>B: URL, auth, resolved ref, and expected-head verifier
    B->>B: Download once, preflight, and make the last branch-head observation
    B->>B: Lock, then recheck target, downgrade, artifact and maintenance
    B->>W: Local ZIP through Branch WordPressCorePackageExecutor
    W-->>B: Upgrader result and completion callback
    B->>D: Persist terminal outcome
    B->>C: Schedule next run if queued work remains
```

The webhook response acknowledges durable admission, not successful
deployment. Execution happens later in real WP-Cron and processes at most one
attempt per run.

Signature verification proves the webhook request. It does not by itself
authorize a package mutation. Booster additionally requires an exact stable
provider repository identity, matching configured repository and branch, an
Automatic deployment policy, and the authenticated revision as the requested
ref. At admission, Booster snapshots the package's current source revision.
Execution later rejects the attempt if that stored package source or revision
has changed.

The provider receives the configured branch as an expected-head constraint for
webhook work. In its last remote-head observation, before the updater lock is
taken, it rejects a delayed push whose authenticated commit is no longer the
branch head. Replayed deliveries with the same provider
delivery ID and body digest reuse the existing admission and do not create
another mutation. Reusing an ID with different authenticated content is a
conflict.

A new authenticated delivery that matches no package is durably acknowledged
as `no_change`, returns `202`, and schedules no worker. If matching attempts are
durably admitted but the one-shot WP-Cron scheduling request is unavailable,
the webhook still returns `202`; the queued rows remain available for the
operator to re-prompt.

### 3. Where Manual and Push-to-Deploy converge

Both paths converge when they own one durable `running` attempt:

```text
running attempt
  → frozen package/source check
  → provider archive and immutable ref
  → archive preflight
  → resolved-ref journal write
  → last provider branch-head check
  → WordPress auto_updater.lock
  → post-lock target/downgrade/artifact/maintenance rechecks
  → mutation fence
  → Branch WordPressCorePackageExecutor
  → WordPress upgrader
  → Booster postconditions
  → artifact cleanup and lock release
  → terminal attempt
```

The difference is admission timing:

- a single Manual action inserts and claims immediately, then executes in the
  same request;
- bulk Manual actions and Push-to-Deploy insert queued attempts, then the
  WordPress cron worker claims them one at a time.

At the tracked-branch installer boundary, Branch Updater’s
`WordPressCorePackageExecutor` presents the already-local archive through a
request-only native offer and pre-download hook. WordPress does not download
the repository ZIP again. Prospective release installations use the same
executor's install path, which supplies the local archive directly to the
plugin or theme installer.

The selected release updater does not accept that earlier local path. It admits
only an updater-owned, freshly reacquired release artifact and rejects any
non-false pre-download reply for a matching native target. Repository-source
exclusivity therefore remains the boundary between tracked-branch deployment
and native release update. A conflicting release target fails closed; Core does
not bypass it through a local-artifact handoff or compatibility shim.

## Performance and repeated-work audit

This source-trace audit distinguishes repeated work that protects a trust
boundary from work that can be removed without changing authority. It identifies
optimization candidates; it is not a runtime profile.

### What is not duplicated

- Prospective install, Native Update, and each tracked-branch attempt each
  download one remote ZIP for the filesystem mutation. After the responsible
  downloader returns a verified local path, WordPress does not download it
  again.
- Separate branch attempts do not currently share an archive. If several
  packages use the same repository and immutable ref, each attempt downloads
  that repository ZIP independently.
- Prospective inspection downloads, validates and discards the exact release
  ZIP; install performs a fresh acquisition.
- A branch archive is scanned before WordPress later extracts and stages it.
  Those are different security and installation phases, not two archive
  downloads.

### Intentional repeated work

- Explicit release review verifies a temporary ZIP. A later install checks
  the exact release and its freshly downloaded ZIP before replacing files.
- Prospective install revalidates the approved release fingerprint before
  acquisition so changed release metadata cannot cross the administrator
  approval boundary unnoticed.
- Artifact identity and SHA-256 checks repeat at custody transfer, WordPress
  hook, and cleanup boundaries. Arbitrary plugin callbacks or other processes
  can run between those boundaries, and cleanup must not delete a replaced
  path.
- Push-to-Deploy verifies the provider branch head once more just before it
  takes the updater lock. This additional provider lookup prevents a delayed authenticated delivery
  from deploying a commit that is no longer current.
- The branch worker processes one attempt per real WP-Cron run. This limits
  request duration and serializes filesystem mutation, but can increase bulk
  queue latency.

### Request pooling and reuse decisions

“Pool the requests” can mean several materially different changes: reuse a fact
inside one synchronous operation, cache facts across WordPress requests,
coalesce work for multiple packages, retain a downloaded archive, or replace
several GitHub endpoints with a new protocol. They do not have the same
freshness, credential, cleanup, or maintenance cost.

| Status                    | Opportunity                                                                                                                    | Decision                                                                                                                                                                                                                                                                                             |
| ------------------------- | ------------------------------------------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Delivered**             | Reuse an exact descriptor within the same synchronous operation.                                                               | Updater `v1.5.0-beta.11` uses `acquireDescribed()` after fresh reconstruction and continuity checks. This removed repeated requests from a full native Update and reduced production code.                                                                                                           |
| **Superseded by beta.24** | Avoid rescanning a ZIP during a routine release check. | Routine checks now use release metadata. Archive validation happens on explicit inspection and installation. |
| **Measure first**         | Reuse the richer list response rather than fetching the selected exact release once more during cold discovery.                | This saves one small JSON request but would widen `ReleaseSummary` and blur the explicit list-to-exact continuity step. Consider it only if cold discovery is measured as material and the patch removes more code than it adds.                                                                     |

Reconsider deferred
optimizations and rejected pooling approaches against PU-006, PU-011, PU-012,
and PU-024 through PU-026 in the private durable decision register
rather than reviving retired Reinstall plumbing or adding a generic request
coordinator.

Phase 0B removed Core's duplicate native-update transient deletion after the
updater's target refresh contract became the explicit owner. One manual
**Check releases** action now invalidates that target and the WordPress
plugin/theme transient once before Core asks WordPress to refresh. Phase 0B also
collapsed three synchronous lock wrappers onto the existing
`WordPressUpdaterLock`; the result is less production code without a second
lock or new orchestration type.

### Disposable release proof safety

Before a release proof replaces or deletes plugin or theme files:

1. require an explicit disposable-site marker;
2. verify the active WP-CLI `ABSPATH`, `WP_CONTENT_DIR`, and site URL from the
   intended Local site root; and
3. prove the exact target directory is not a symlink, linked development
   checkout, or repository that must be preserved.

Never run a force install, uninstall, or delete proof against a shared
development checkout. A URL or database socket alone does not prove which
WordPress filesystem WP-CLI resolved.

## State, failure, and retry rules

### Published releases

- Release discovery and **Check releases** cache bounded status only. Remote,
  rate-limit, release/ZIP/digest, header, or archive-identity failures fail
  closed as no trusted offer.
- A native Update failure remains a WordPress/updater result. It does not create
  a Booster branch attempt or silently fall back to a branch archive.
- A prospective install failure is synchronous and bounded. If files were
  installed but adoption or cleanup is uncertain, Core reports that state and
  does not claim the package is managed.
- Retrying **Check releases** repeats discovery after cache invalidation. A
  failed or uncertain native Update can be retried through a new WordPress
  update operation.

### Tracked branches

Branch attempts use only these durable states:

- `queued`
- `running`
- `succeeded`
- `failed`
- `needs_attention`

Definite operational failures end as `failed`. An interruption after the
mutation fence, uncertain WordPress restoration, or uncertain persistence ends
as `needs_attention`. Booster never assumes an abandoned `running` attempt is
safe to retry. A qualified operator first confirms that the original process
has stopped, then uses protected reconciliation: a pre-fence row becomes failed
with `worker_stopped`, while a post-fence row becomes `needs_attention` with
`interrupted`.

A `needs_attention` row is already terminal; it has no worker to reconcile.
After inspecting installed version, activation, and maintenance state, an
operator uses the separate protected acknowledge-reviewed action before a new
attempt can be admitted. Re-prompting the worker only schedules already queued
rows and never takes over WordPress's updater lock.

There is no automatic retry of a failed deployment attempt. An archive download
may make one immediate in-attempt reattempt after an HTTP 429, 502, 503, or 504;
it does not requeue or rerun the deployment. The worker schedules the next
queued row, not the failed row. A new administrator action or a new provider
delivery may create a later attempt after a definite terminal result. An exact
webhook replay never reruns its existing attempt.

Background webhook failures are reported only after the terminal attempt is
durably written. Notification failure does not rerun deployment.

## Operator diagnostics

When investigating a published release:

1. Check the package source and source revision.
2. Read Booster's release status for the installed version, offered version,
   last check, next check, channel, and failure code.
3. Use **Check releases** to force discovery without mutation.
4. For Update failures, inspect the native WordPress update result and updater
   diagnostic. A repository-identity failure means the live GitHub repository
   ID no longer matches the managed package; re-saving a locator must not bypass
   that mismatch.
5. For an authority-changed failure, confirm source revision, release
   configuration, deployment policy, stable repository ID, and credential
   binding before starting a new native Update.

When investigating a tracked branch:

1. Use Deployment activity and its correlation ID.
2. Confirm source, requested ref, resolved ref, state, mutation fence, and
   terminal outcome.
3. For queued work, inspect the one-shot WP-Cron runner.
4. For an abandoned `running` row, confirm the process has stopped before
   reconciliation. For `needs_attention`, inspect package and maintenance state,
   then acknowledge the review before retrying.
5. Never delete a WordPress updater lock merely to make a retry proceed.

## Implementation anchors

The current contracts are implemented in:

- `RAN/AddOn/ReleaseTracking/ReleaseTrackingFacade.php`
- `RAN/AddOn/ReleaseTracking/ReleaseTrackingPreflight.php`
- `RAN/AddOn/ReleaseTracking/NativeReleaseTrackingFacade.php`
- `RAN/AddOn/ReleaseTracking/NativeProspectiveReleaseFacade.php`
- `RAN/WordPress/ManagedReleaseTargetRegistrar.php`
- `RAN/RepositoryProvider/RepositoryReleaseAcquirer.php`
- `RAN/RepositoryProvider/RepositoryReleaseArtifact.php`
- `vendor/ran/booster-github-provider/src/GitHubReleaseArtifact.php`
- `RAN/Deployment/PreparedArtifact.php`
- `vendor/ran/wp-branch-updater/src/WordPress/WordPressCorePackageExecutor.php`
- `vendor/ran/wp-release-updater/src/Provider/GitHub/GitHubReleaseService.php`
- `vendor/ran/wp-release-updater/src/WordPress/NativePackageUpdater.php`
- `vendor/ran/wp-release-updater/src/Provider/GitHub/ProspectiveReleaseInspection.php`
- `RAN/Webhook/WebhookProcessor.php`
- `RAN/Deployment/DeploymentAttemptRepository.php`
- `RAN/Deployment/DeploymentCoordinator.php`
- `RAN/Deployment/DeploymentWorker.php`
- `RAN/Deployment/WordPressWorkerWakeup.php`

For lower-level branch attempt fields, archive limits, terminal outcomes, and
reconciliation, continue with the
[deployment execution guide](deployment-execution.md).

### Turning updates on or off, and past observations

Turning updates on or off for a release-managed package clears only WordPress's
cached update check for that package type, so an offer cached under an earlier
policy does not outlive the change. After turning updates on, the next administration request normally runs one native check (best effort: a request already in flight, or the updater's cooldown, can defer it to WordPress's next scheduled check) through the
updater's own policy, cooldown and claim gates, so a cooldown still applies and a
failed check is recorded in Activity like any other. A failed cache clear never
blocks the policy change. While updates are `disabled`, the package shows the
newer release its last established check observed, with version and check time,
read from that Activity record and labelled as a past observation, never as an
available update. Core keeps no separate state for it.
