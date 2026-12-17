# Transporter Blueprint guide

This guide documents the current Transporter Blueprint V3 format and bounded implementation in
RAN Booster. It is based on the classes in `RAN/Portability/` and describes how
the code classifies, verifies, and moves package blueprints and optional
credential briefcases.

## Stage 1 published-release adoption

**Source candidate, pending release:** this adoption slice is proposed in
[Core PR #509](https://github.com/RocketsAreNostalgic/ran-booster/pull/509).
It is not part of the published beta.37 behavior described below.

**Stage 2 source candidate, pending release:** an ordinary unpinned Release
Blueprint may install only into an absent, unmanaged target after preview has
qualified the first candidate preferred by the Git provider and Apply has freshly
checked that exact tuple. It does not search for or claim the newest eligible release;
selected Release records and every failed or missing review remain refused.
Installed-package adoption follows the Stage 1 published-release adoption
contract. A successful native installation stays inactive with
deployment Disabled. This is source-candidate documentation, not published
behavior.

Transporter may directly adopt an installed, unmanaged, unpinned `release_asset`
plugin or theme when a fresh Apply-time native release eligibility, source admission,
target collision and provider preflight check succeeds. It preserves the installed
files and activation state and records a Disabled deployment policy. It never
claims the installed bytes equal the exported release. Absent Release targets,
selected Release rows, and every readiness failure remain refused; installation
is reserved for Stage 2. This changes no Portability API 5 interface.

**Existing release baseline:** the remaining reference describes the bounded implementation published
in [Core v1.0.0-beta.37](https://github.com/RocketsAreNostalgic/ran-booster/releases/tag/v1.0.0-beta.37).
Read the [dashboard walkthrough](operator-journeys.md) for practical
export/import, result and recovery steps and the separate
[WP Pusher migration journey](operator-journeys.md#migrate-retained-wp-pusher-packages)
for compatible-bridge prerequisites. Core publication does not establish a
compatible published Migrator release. The current delivery boundary below
separates implemented operations from unfinished work.

Blueprint V3 is the exported ZIP contract; valid canonical V1 and V2 archives are read at the input boundary. It is distinct from the
request-local [Portability API 5](portability-api.md), which lets a trusted
source bridge review and adopt one already-installed package without an archive
or credential transfer.

## What Transporter does

Transporter turns an administrator-selected subset of the current managed
plugins and themes into a canonical Transporter Blueprint, then reviews that Blueprint
against a target site before any package mutation happens. Excluded source
packages and unchecked target actions remain untouched.

The runtime flow is:

1. Build or read a canonical `PackageBlueprint`.
1. Review each package against the target local installation.
1. Optionally verify repository identity against the registered provider.
1. Classify each package as install, adopt, managed, protected, or blocked.
1. Execute the resulting actions through the normal deployment or management
   path.

Export submits selected package identities and, when requested, selected saved
repository credential profile identities. The exporter rebuilds each selected
package from Booster's current non-cleaning managed-package readers and rejects
empty, malformed, duplicate, unknown, wrong-type, or stale selections.

Credential choices are grouped by provider. Profiles associated with the
selected packages appear first and begin unchecked; shared profiles appear
once. Saved profiles that are not associated with a Booster-managed plugin or
theme remain visible but disabled. File-backed associated profiles are eligible
unless Booster is scheduled to remove them automatically. Constant-backed and
self-destructing profiles also remain visible with an unavailable reason.
Provider-native or manually recorded expiry does not block transfer, and
Transporter does not inspect or certify provider permissions or prefer one
declared credential kind.

Credential transfer is a copy operation. It does not remove, revoke or rotate
the source credential, and it does not move provider-side access or webhooks.
Treat the source and target copies as independently held credentials after a
successful import.

The server treats the browser selection only as a request. It fresh-checks the
package association, file-backed source, provider identity, current material,
and local self-destruct state before building the archive. A stale, forged, or
newly ineligible credential selection rejects the export rather than silently
falling back to package-only. Zero accepted credentials produces the ordinary
package-only Blueprint and ignores any password. The archive format does not
change; a subset is a valid version 3 blueprint.

The codebase currently treats Transporter as a strict single-site feature. The
mutation guard rejects multisite before deployment work proceeds.

## Requirements and selected-set review

Exports include normalized requirements observed in readable installed plugin
headers or theme stylesheets. Their basis is `installed_headers`; they describe
the source site's installed package, not an unseen branch head or newest release.
A missing declaration is explicit (`null`, or an empty dependency list). An
unreadable or malformed declaration is omitted and reported separately by the
exporter. The download response carries only the affected-package count in
`X-RAN-Blueprint-Requirement-Warnings`; enhanced export displays an omission
warning. No credential or private path enters that header.

Destination review reports PHP and WordPress declared minimums, local declared
dependency status, and the aggregate declared floors for the proposed set.
Unknown, not declared, not supplied and not checked are distinct. Passing these
checks does not prove runtime compatibility or installed artifact equality.
Installed-header failures warn about the observation; they cannot establish what
a moving branch head requires. Installation still validates its freshly acquired
package. A missing or inactive dependency concerns activation and does not by
itself prohibit an otherwise supported inactive installation.

The dashboard summary covers all proposed rows before checkbox selection. Each
Apply request carries the complete checkbox selection captured for that batch.
Core validates that subset and applies the existing repository-source rule before
credential or provider access: multiple Branch packages or one Release package,
never both. Unselected entries do not reserve repositories. Each later Apply
starts with a fresh selection and fresh destination checks; this adds no durable
plan, session or batch-atomicity promise. A caller omitting the batch selection
requests only its individual row, still subject to live storage admission.

Requirements observations alone no longer make an ordinary unpinned Branch row
unsupported. Exact Branch selection may install an absent unmanaged target when
Branch admitted API 3 and provider archive API 2 are available. Release-source
execution and selected adoption/reconciliation remain blocked.
Abilities and whole-site migration are deferred; this is a dashboard/domain slice.

## Core classes

The main runtime types are:

- `RAN\Portability\PackageBlueprint`
- `RAN\Portability\BlueprintPackage`
- `RAN\Portability\BlueprintCredential`
- `RAN\Portability\BlueprintCredentialAction`
- `RAN\Portability\BlueprintArchive`
- `RAN\Portability\BlueprintReviewer`
- `RAN\Portability\BlueprintRepositoryVerifier`
- `RAN\Portability\BlueprintPlanItem`
- `RAN\Portability\TargetPackageAction`
- `RAN\Portability\TargetPackageReason`

`PackageBlueprint` is the canonical top-level format. It contains a list of
packages and, when the encrypted briefcase option is used, a list of
credential records. Its JSON representation is canonicalized and revalidated on
read so the submitted bytes must match the computed encoding.

`BlueprintPackage` is the package record. It stores the package type,
identifier, display name, provider, provider repository identity, repository
locator and source-specific tracking configuration. Branch records carry branch and optional subdirectory; release records carry channel, package root and metadata filename. Validation is strict: the provider
code must parse, the repository locator must be acceptable to the provider
layer, and the subdirectory must already be normalized.

`BlueprintCredential` is the optional credential record, carried only inside a
sealed archive. It keeps the
credential provider, label, kind, configuration, secret, and the package list
that it belongs to. The record is normalized and bounded before it is written
into a blueprint. Source profile IDs and local self-destruct dates are never
serialized.

`BlueprintCredential` retires its former public `$secret` property and keeps
the secret privately in PHP's masked `\SensitiveParameterValue`. Plaintext is
deliberately returned by `reveal_secret()` and `to_array()` for Blueprint
processing; generic PHP serialization is refused. The canonical Blueprint
archive format and encryption are unchanged. Revealed strings and arrays remain
ordinary PHP values, with no isolation or erasure guarantee.

Blueprint V1 documents that carry a credential are refused. Credentials travel
only in sealed archives, which hold a V2 or V3 document.

### Public lookup credential

A V3 credential record may also carry `public_lookup: true`: it is the source
provider's saved credential for public repository lookup. Export offers that
profile even when no exported package uses it, but only when it is file-backed,
configured and not set to remove itself; no separate choice tags the role. A
credential used both by packages and for lookup travels as one record. A
Blueprint carries at most one lookup credential per provider, and Export still
needs at least one package.

Review shows one *Public repository lookup* card per lookup credential, apart
from any package card for the same record. When the target has no lookup
setting it offers *Import this credential*, *Use a saved credential* or *Leave
unset* (the default). When it has one, it offers *Keep current* (the default),
*Replace with this credential* or *Replace with a saved credential*. Saved
choices are the provider's configured profiles that its current credential
policy still accepts, including a `wp-config.php` credential. A provider that is missing or has no default lookup is shown as
unavailable.

Apply sends the lookup decision on its own, after any selected package rows or
with none. It carries the lookup profile the reviewer saw; if the target's
setting has changed since, including during the save itself, Apply refuses
with *Review the Blueprint again*. If the response is lost, the page says the
outcome is unconfirmed rather than unchanged.
Otherwise it saves the profile, then invalidates earlier public checks. A
refused save invalidates nothing. If the lookup changed while Apply was
importing, the imported credential stays saved on the target and appears on
the credentials screen. It logs one code-only line and records no Activity row.

V2 documents are still read. Their bytes, artifact identity and imported
credential IDs are unchanged; a V2 record carrying `public_lookup` is refused.
Earlier Booster releases refuse V3.

`BlueprintArchive` writes and reads the briefcase ZIP. A package-only
Blueprint is stored as one canonical `blueprint.json` entry. A credential-bearing
one is stored as one `blueprint.sealed.json` entry: the Blueprint JSON encrypted
with libsodium's XChaCha20-Poly1305 under an Argon2id key derived from the
password. The header (format, version, Argon2id parameters, salt and nonce) is
authenticated with the ciphertext, and a header naming parameters outside the
allowed set is refused before a key is derived.

**Re-export required:** credential-bearing archives exported with the earlier
ZIP AES-256 encryption are refused. Export them again from the source site.
Package-only archives are unaffected.

## Current delivery boundary

Configuration export includes mixed branch and release packages using their actual
managed settings. Missing release configuration rejects the export; no package
is silently omitted. Export does not claim installed artifact equality or
populate exact selections from a remote latest release. Installed requirements
observations and local comparison reports are available; verified exact export
remains separate work.

The reader validates source-aware V2 records, exact selections and attributed
requirements. A selected Branch initial installation forwards the exact commit
and requested plugin main-file/theme identity through the existing deployment
operation. Missing capability, unsupported GitHub SHA-256 selections, release
records and selected installed/adoption targets refuse rather than falling back.
Review establishes repository access, not historical package availability or
installed equality. Apply freshly reacquires and verifies the exact selected
archive and target identity; successful management remains Disabled. The initial
selection does not lock future updates. Existing unpinned Branch operations
retain their fresh checks. Stage 2 separately qualifies only the ordinary
missing-target Release installation described above; Release adoption, selected
Release records, verified exact export and explicit reconciliation remain out of
scope and refuse.

V2 and V3 object keys are recursively sorted for canonical JSON. Valid V1 input must
first satisfy its original shape and canonical bytes; it enters the same model
as an unpinned branch record without observations. The repository locator uses
the existing provider-neutral 512-byte bound, retaining valid V1 identities;
the earlier draft schema's 255-byte proposal must be aligned before it can serve
as a runtime-conformance schema. Format validation does not establish provider
access, installation eligibility or current installed equality.

## How the blueprint is reviewed

`BlueprintReviewer` classifies each package against the local site before any
provider access happens.

The actions are:

- `install`: the package is absent locally and has no management record.
- `adopt`: the package exists locally but is not yet managed by Booster.
- `managed`: the package is already managed (Branch or Releases) and matches
  the exported package.
- `protected`: the package has stale, malformed, or conflicting management data
  (including a Releases package managed with a different track, package root,
  metadata file, or source mode).
- `blocked`: the package cannot be verified or applied because credentials,
  repository access, provider availability, coexistence policy (an active
  conflicting deployment plugin), self-update protection, unsupported package
  layout (such as a single-file plugin), folder/subdirectory mismatch,
  repository source conflict, or destination policy failed.

The reasons are fixed by `TargetPackageReason` and are intentionally closed and
non-secret. They tell the operator why a row was classified a certain way
without exposing credential material or upstream payloads. Credential cards
count only rows that can change or become actionable through a credential
decision; permanently blocked rows are excluded.

Within one preview, identical successful repository observations may be reused
for the same provider instance, exact locator and credential material. Saved
profile identities remain distinct; temporary imported profiles share only
when their validated material is identical. Every row still checks its stable
repository identity and privacy. Another preview and every Apply resolve fresh.

A preview stops starting remote calls after eight elapsed seconds, including
before Release `install` candidate verification even when repository metadata
was cached by an earlier row in the same preview. An in-flight provider call
may finish later; this is not an eight-second response guarantee. Remaining
unchecked rows report `preview_budget_exhausted` and are not selectable.
A provider rate limit stops only its exact credential scope for that preview;
subsequent rows report `preview_rate_limited`. Repository-specific 403/404 errors
do not suppress other repositories. Completed rows remain useful partial results;
no failure or observation survives the preview. Review again to check skipped rows.

Install and adopt rows are selectable in the review. `install` rows start
selected by default; `adopt` rows start unselected so adoption always requires
explicit opt-in. Each `adopt` row displays the locally installed plugin or
theme name alongside the Blueprint target and warns when a present `Update URI`
header (other than `false`) points to a different host or repository. Apply
still sends one request per selected row, and every request reparses the
artifact and recomputes the current action. The browser selection is
convenience only; it is never authority. Managed, protected, blocked, and
unchecked rows receive no mutation request.

Review proves target state and repository access, but it does not download the
repository archive or predict its final ZIP size. Applying an `install` row
uses the normal target-site deployment preflight, including that site's
`RAN_BOOSTER_MAX_DOWNLOAD_BYTES` policy. The default is 50 MiB compressed and
200 MiB expanded; the expanded limit remains four times any configured
compressed override. An over-limit package fails independently with its
deployment outcome and support reference, while unrelated selected rows
continue. Applying an `adopt` row does not download or replace package files.

`BlueprintPlanItem` enforces the valid action/reason pairings so the plan cannot
state something inconsistent, such as `install` with a conflict reason.

## Repository verification

`BlueprintRepositoryVerifier` checks the target package against the registered
provider using `ProviderRegistry` and the provider's `resolve_repository()`
method.

Every credential carried by an encrypted Blueprint requires one request-local
choice: import the transferred credential, use one current file-backed target
credential for the same provider, or leave every affected package unchanged.
There is no default and no fallback between transferred, target, and anonymous
access. The matching provider must be active and compatible on the target before
Transporter can verify or import its credential. The selected source is verified
against the exact repository, including for a public repository. A package with
no carried credential retains the package-only target or anonymous verification
path.

When package-only repository access requires a credential, choose a saved
credential in that package's review row. Booster keeps the explicit choice
through review and Apply and rechecks it before mutation. A removed or invalid
choice blocks the package instead of falling back to anonymous access.

An explicit import choice also makes a matching `managed` row eligible for
credential-only recovery. Transporter validates the decoded credential with the
provider's submitted-secret policy, verifies access to that row's exact stable
repository identity, and persists only the deterministic target-local profile.
It does not run a package operation or change the managed row's saved credential
ID. Blueprint credentials intentionally contain no source credential ID, so an
administrator must assign the recovered target profile separately when the
existing managed row still refers to a missing profile.

Preview never writes transferred material to the sidecar. Apply reparses the
Blueprint and decision, checks package capability and adoption consent where a
package operation is requested, repeats the exact selected verification, and
persists transferred material only for a selected package or credential-only
recovery row. The imported profile uses a deterministic identity,
so retries make the transferred credential available without overwriting or
claiming whether it was newly created. Credential availability and the later
package operation are reported as separate outcomes; a package failure does not
imply that already-persisted transferred material was removed.

The verifier returns the same plan item when the provider repository identity
matches the blueprint and carries forward the provider-reported public/private
status independently from the credential association. When identity or
credential verification fails, the item is moved to `blocked` rather than
silently dropping the credential.

## Blueprint archive format

Export downloads use `YYYYMMDD-HHMMSS_DOMAIN_ran_booster_blueprint.zip`, with a
UTC timestamp and the exporting site's hostname, with hostname dots removed:
`example.com` becomes `examplecom`. The only dot is before `zip`. Removing dots
can make different hostnames indistinguishable; for example, `a.bc` and `ab.c`
both become `abc`.

Internationalized hostnames use IDNA when PHP's internationalization extension
is available; otherwise their UTF-8 bytes are represented as `utf8-` followed by
hexadecimal. IPv6 hosts use `ipv6-` followed by the address with colons replaced
by hyphens and any dots removed. These encoded forms can also match a literal
hostname after normalization. If the hostname is unavailable, unsafe,
unconvertible or too long to fit, the filename uses `site`.
An enhanced download also falls back to
`ran-booster-blueprint.zip` if its filename header is unavailable or invalid.
The archive holds exactly one entry: `blueprint.json` for a package-only
Blueprint, or `blueprint.sealed.json` for a credential-bearing one. A
credential-bearing archive with a `blueprint.json` entry, or with a
ZIP-encrypted entry, is not a valid current export.

`PackageBlueprint::from_json()` accepts only canonical JSON that matches the
computed output exactly. In a sealed archive this is the decrypted payload. The
current format is:

- format: `ran-booster-package-blueprint`
- version: `3` (`1` and `2` are still read)
- packages: a list of package records
- credentials: a list of credential records when the briefcase option is used;
  a non-empty list is accepted only from a sealed archive

The package record fields are:

- `type`
- `identifier`
- `display_name`
- `provider`
- `provider_repository_id`
- `repository`
- `source`: explicit `branch` or `release_asset` configuration
- optional `selection`: exact initial source/artifact identity
- optional `requirements`: attributed declaration observations

The credential record fields are:

- `provider`
- `label`
- `kind`
- `configuration`
- `secret`
- `packages`: may be empty only for a lookup credential
- optional `public_lookup`: present only as `true`, in V3

The code enforces canonicalization, size limits, unique identities, and the
absence of duplicate credential payloads.

## Operational constraints

The code currently enforces the following limits:

- `PackageBlueprint::MAX_BYTES` is 262144 bytes.
- `PackageBlueprint::MAX_PACKAGES` is 128.
- `PackageBlueprint::MAX_CREDENTIALS` is 128.
- `BlueprintArchive::MAX_BYTES` is 1048576 bytes.
- Briefcase passwords must be between 20 and 256 characters, counted as
  characters rather than bytes, with at least 10 distinct characters.
- Only the sealed format is accepted for credentials; ZIP encryption is
  refused.

The code also rejects unsafe repository locators, control characters, duplicate
package identities, duplicate credential payloads, and mismatched
package-to-credential associations.

Package-only preview, export and Apply need `manage_options`. Applying a fresh
`install` row also needs `install_plugins` or `install_themes` for that package
type; applying an `adopt` row needs both `install_plugins` and `update_plugins`
(or `install_themes` and `update_themes`), matching direct package connection.
Credential-only recovery on an already-managed row requires credential
authority rather than package installation or update capabilities. Credential
material needs more authority. Exporting a selected credential also needs
`activate_plugins`, and the password is checked before any secret is read.
Importing a carried credential needs `activate_plugins` and is refused while
`DISALLOW_FILE_MODS` or `wp_is_file_mod_allowed()` forbids file changes.
Export changes nothing on the source site, so it has no file-change check.

## Operator procedures

Complete database copies within the supported MySQL/MariaDB and InnoDB envelope
are best effort. Before a database move:

1. Export a current Blueprint containing every managed package.
2. Explicitly select any eligible file-stored credentials that the target
   needs; they are copied only inside the password-protected archive.
3. Preview the ZIP successfully and retain it off-site.
4. Keep the normal database and filesystem backup.

A Blueprint is the supported reconstruction route when raw Booster tables
cannot be trusted, but its target must still meet the database requirements.
It does not carry deployment-attempt or delivery-replay history, webhook
secrets or provider-side hooks, constants, locks or worker state, or the source
deployment policy. Every installed or adopted package starts with deployment
**Disabled**. Cross-engine table migration is not a Booster feature.

Database schemas 8 and 9 existed only in untagged development checkouts and
will not be migrated. Before updating such a checkout, keep a database backup
and export a current Blueprint. If the development version reports an
unsupported old schema, do not change only the schema-version option: restore
the matching checkout long enough to export, then uninstall it and install a
supported release before applying the Blueprint.

## Developer methodology

When extending Transporter code, treat the Blueprint classes as data contracts,
not as planning notes.

1. Add or change the record type that actually carries the data.
1. Update the reviewer so it can classify the new record correctly.
1. Update repository verification when the target must prove something new
   before import or adoption.
1. Update the archive contract only when the serialized shape or encryption
   rules change.
1. Keep action/reason enums closed so the target UI and recovery logic stay
   honest.

If the target behavior changes, update the code first and then revise this
documentation so the doc always reflects the runtime contract.

## Troubleshooting

Use the following mapping when a Transporter operation fails:

- Blueprint rejected: the JSON is not canonical, exceeds size or shape limits,
  or contains duplicate or malformed package data.
- Credential record rejected: the optional credential payload failed
  normalization, exceeded limits, or is not associated with a valid package.
- Review returned `protected`: the target has stale or conflicting management
  data and the package should not be rewritten automatically.
- Review returned `blocked`: the provider could not resolve the repository or
  the target credential/repository state is insufficient.
- Archive write failed: the runtime cannot create or read the encrypted
  briefcase safely.
- Multisite blocked: the Transporter path is running in an unsupported site
  mode.
- Package install exceeds the target archive policy: reduce the whole
  repository archive or set a deliberate target-local
  `RAN_BOOSTER_MAX_DOWNLOAD_BYTES` override, then apply that row again. Selecting
  a subdirectory does not reduce the provider ZIP.

## What to read next

- [Portability API 5](portability-api.md)
- [Deployment execution](deployment-execution.md)
- [Provider extension contract](provider-extension-contract.md)
- [Custom git vendor setup](custom-git-vendors.md)

### Local management comparison

The package review also compares requested management configuration with this
site's current branch or release configuration. It distinguishes absent,
unmanaged, matching, different and unavailable configuration, and names the
changed configuration fields. Display names and carried selection or requirement
observations do not change management equality. Missing or unreadable release
configuration remains unavailable rather than being guessed.

These local observations do not authorize installation or reconciliation and do
not replace the existing action checks. Installed file equality remains unknown,
even when configuration or version labels match. Source access and package
inspection are not checked by the local comparison; the existing operational
review remains separate. No credentials or provider calls are needed for these
observations, and they carry no Apply expectation.

Review displays any requested initial commit or release artifact separately from
management differences. Those submitted identities do not establish installed
equality or a permanent update lock. Without an exact selection, the current
branch head or newest eligible release remains unresolved by local comparison.
