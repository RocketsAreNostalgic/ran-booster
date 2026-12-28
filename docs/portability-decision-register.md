# Portability decision register

## Purpose

This durable register preserves material Portability and source-migration
approaches that were rejected, removed, or deliberately deferred. It remains in
`docs/` if an active proposal is completed, archived, replaced, or removed.

Before reopening a decision, name its reconsideration trigger and provide new
evidence. Preserve the earlier rationale when recording a changed decision.

Current Transporter behavior is documented in the
[Transporter Blueprint guide](portability-briefcase.md), and the independent
public extension boundary is documented in
[Portability API 6](portability-api.md).

## Evidence baseline

Reconciled 2026-08-08 against RAN Booster Core
`6ea2644d1f458add4b49828b0e7cd629e19ea593` (`1.0.0-beta.9`), Blueprint V1,
Portability API 2, Provider API 8, and Add-on API 15.

The historical 2026-07-29 review used Core merge `534d484`, exact WP Pusher
3.0.13 source commit `6608ffef25b9f7b6ed376b647aa04c261deab665`, tree
`0a00bfd1cd5a1502c8597d6e3bf2a7843e8659b9`, and preserved source ZIP SHA-256
`4f1533b9b946afdf9d699ea54279ea236b7e25f3d3fc9182bb53cec295a52208`.
At that baseline Core preserved Blueprint V1, Add-on API 9, Provider API 6, and
Logging API 1 while publishing Portability API 1. Later Add-on API revisions
10 through 14 and Provider API revisions 7 through 8 did not merge Transporter
credential transfer into the public Portability API. Portability API 2 remains
a request-local adoption boundary for one already-installed package.

Exact-source inspection also closed the two final Phase 0 feasibility questions:

- WordPress activation sandbox inclusion constructs WP Pusher's container and
  registers hooks, but package mutation remains behind later activation,
  `init`, `admin_init`, and explicit action handlers. The main-file include
  performs no package install, update, unlink, or package-table write.
- All ten scalar package-row columns are available to one prepared conditional
  `DELETE`; `subdirectory` can use an exact `IS NULL` or value predicate. The
  bridge can therefore close the final read/delete race without a new
  transaction, table lock, or source runtime call.

## Current decisions

| ID     | Status   | Approach ruled out                                                                                         | Why                                                                                                                                                                                                                                                                | Current smaller decision                                                                                                                                                                                | Reconsider only when                                                                                                                                             |
| ------ | -------- | ---------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| PT-001 | NO-GO    | Persistent Core-owned migration ZIP, artifact registry, handle, expiry, quota, lock, and cleanup lifecycle | Same-site migration can reconstruct a package-only Blueprint in memory and recompute state on every request. Persistence would duplicate request-local Transporter behavior, add secret-grade filesystem machinery, and create abandoned-state cleanup.            | Keep `BlueprintArchive` only at uploaded/export boundaries. The public facade performs no archive I/O or persistent storage.                                                                            | A supported source cannot safely fresh-recompute across requests and measured operator pain justifies a persistent design that replaces existing machinery.      |
| PT-002 | NO-GO    | `prepare()` and `cancel()` Portability API operations                                                      | They exist only to manage the rejected artifact/session. Keeping them would expose lifecycle without a retained resource.                                                                                                                                          | Publish only bounded nonce, review, and Apply operations.                                                                                                                                               | A future approved retained resource has a proven lifecycle and cannot use an existing WordPress/Core owner.                                                      |
| PT-003 | NO-GO    | Core receiving source row IDs, source keys, source revisions, or cleanup instructions                      | Core cannot independently validate source identity and should not become coupled to WP Pusher storage. Such fields would be inert trust inputs.                                                                                                                    | The bridge fresh-reads and fingerprints its own row; Core receives only a normalized target candidate.                                                                                                  | Two supported source bridges demonstrate an identical independently verifiable source contract that reduces total code without weakening ownership.              |
| PT-004 | NO-GO    | Durable migration saga/session state                                                                       | Source and target already provide exact live truth. A second state machine adds schema, transitions, recovery, expiry, UI, and cleanup while risking disagreement with both authorities.                                                                           | Reconstruct progress from the exact source row and exact Disabled Booster target.                                                                                                                       | A reproduced failure cannot be reconciled from live source and target state, and a smaller durable record closes it.                                             |
| PT-005 | NO-GO    | A separate migration planner, reviewer, or Apply engine                                                    | It would duplicate current Blueprint classification, provider verification, package operations, and outcome policy.                                                                                                                                                | Extract one `PortabilityApplicationService`; uploaded Transporter and the facade are policy adapters.                                                                                                   | The current service cannot express a supported case without source-specific branches, and separation reduces rather than adds concepts.                          |
| PT-006 | NO-GO    | INSTALL, credential transfer, arbitrary callbacks, paths, or Core service access through the public Portability API | These would turn a controlled adoption seam into a public installer/service locator and widen secret and filesystem authority.                                                                                                                        | Portability API 2 accepts one installed package, an optional existing Core credential-profile ID, and forces Disabled policy. Blueprint V1 archive import/export remains separate.                       | A separately approved product needs public installation and replaces an existing installer rather than adding another one.                                       |
| PT-007 | NO-GO    | Loading WP Pusher runtime or reusing its unlink, list-page, create-page, or uninstall cleanup              | Active WP Pusher retains several mutation paths; its cleanup can delete missing rows, delete by package rather than exact row, drop the whole table, delete options, or make a remote request.                                                                     | Use strictly read-only schema/row inspection and adopt packages into Booster without modifying or deleting WP Pusher rows (superseding the earlier conditional row-deletion path; see the read-only migrators supersession below). | A reviewed later WP Pusher version exposes a side-effect-free, exact compare-and-swap API and product explicitly reverses the read-only migrators invariant. |
| PT-008 | NO-GO    | Reading, hashing, logging, rendering, transferring, or validating legacy WP Pusher credential values       | Legacy values have different scopes and semantics and include unsupported cloud/local bearer tokens. Reading them expands the breach surface without producing a safe Booster credential.                                                                          | Inspect option-name presence only; require an existing replacement Booster credential for private repositories.                                                                                         | A provider publishes a secure credential-exchange protocol and product/security explicitly approves its scope and lifecycle.                                     |
| PT-009 | NO-GO    | Active WP Pusher and Booster mutation authority during migration                                           | WP Pusher row `status` is unused and `ptd` controls only its webhook path. Manual operations, direct upgraders, filtering, transient injection, and self-update remain live.                                                                                       | Require WP Pusher inactive and not network-active before assessment and at every cutover boundary.                                                                                                      | WP Pusher exposes and evidence proves a complete reversible authority-disable switch covering every mutation hook.                                               |
| PT-010 | NO-GO    | Source deletion before full exact Booster target verification (and any bridge-owned source-row mutation)   | Identifier plus Disabled policy does not prove provider identity, repository, ref, subdirectory, credential, or privacy state, and deleting legacy rows destroys safe switchback to the legacy plugin before the administrator is ready to uninstall it.           | Core reports `targetVerified` only after full tuple readback; migrators remain strictly read-only against source plugin tables and use Portability API 6 `is_package_managed()` to mark adopted rows complete. | Never. Any replacement must preserve safe switchback and independently verified adoption postconditions.                                                        |
| PT-011 | NO-GO    | Backward-compatibility adapters for the rejected session design                                            | No Portability API had shipped when the design was rejected, and only four controlled Booster sites existed. Compatibility code would preserve concepts with no consumer.                                                                                          | Replace the proposal and future implementation tasks in place.                                                                                                                                          | An external consumer or public compatibility commitment exists before implementation cutover.                                                                    |
| PT-012 | Deferred | Generic support for WP Pusher versions other than exact 3.0.13 or additional migration sources             | Storage, hooks, cleanup, credentials, and provider semantics are source/version specific. Generalization before a second proven source would weaken fail-closed checks.                                                                                            | Support one exact read-only WP Pusher 3.0.13 adapter behind source-agnostic Core candidate/review/apply primitives. Core keeps `PT-012`'s source-adapter deferral intact while exposing the bounded `ran_booster_conflicting_plugins` coexistence filter for external migrators. | Another source/version is explicitly prioritized and characterized from exact authoritative source.                                                              |
| PT-013 | NO-GO    | Automatic whole-source cleanup, bridge-owned source-row deletion, or running WP Pusher uninstall           | Source-row mutation, option deletion, table removal, plugin deletion, license handling, and remote webhook removal have different authority and recovery consequences. Mutating legacy rows breaks safe switchback before uninstall.                                | Keep all Booster migrators strictly read-only against source plugin tables; leave all local teardown to operator-triggered WP Pusher uninstall and remote hooks to the operator. See the PT-013 supersession below. | Reproduced operator harm from read-only retention outweighs safe switchback, and a source-owned side-effect-free teardown contract can prove every target.       |
| PT-014 | NO-GO    | Bundling the WP Pusher adapter or a generic source registry in Core                                        | WP Pusher schema, version, option, and cleanup rules are source-specific and useful only during a bounded migration. Keeping them in Core would make one legacy source a permanent Core concept and invite premature generalization.                               | Ship one separate free bridge that consumes source-agnostic Portability API 2 and can be removed after migration.                                                                                       | At least two prioritized sources prove a smaller shared contract, or the adapter becomes continuing product behavior rather than one-time migration tooling.     |
| PT-015 | NO-GO    | Treating Blueprint credential transfer as a public Portability API operation                               | The Blueprint archive already has a password-sealed boundary for optional credential material. Adding the same authority to the public adoption facade would duplicate policy and expose secret transport to add-ons.                                   | Retain credential transfer inside sealed Blueprint V2 export/import only (one `blueprint.sealed.json` entry; see the sealing entry below). Public Portability API 2 continues to accept only an optional existing target profile ID and never credential bytes. | A separately approved public secret-transfer product replaces the Blueprint archive boundary and defines equal or stronger custody.                              |
| PT-016 | NO-GO    | Exporting a current Booster credential whose local profile has `self_destruct=true`                        | Blueprint V1 does not carry `self_destruct` or `destroy_on`. Copying such material would discard the source site's automatic-removal instruction and could make a deliberately temporary credential persistent on the target.                                      | Export controls show the profile as unavailable and reject it after a fresh server read, even if a stale or forged request selects it.                                                                 | An approved Blueprint revision carries explicit target lifecycle semantics without weakening fail-closed source enforcement.                                     |
| PT-017 | NO-GO    | Blocking credential transfer solely because of provider-native or manually recorded expiry                | `manual_expires_on`, `provider_expires_at`, and `provider_checked_at` are advisory/provider observations, not Booster's local custody instruction. Their absence is not proof that a credential is non-expiring.                                                   | Provider-native expiry remains non-blocking for Transporter eligibility and continues to be enforced by the provider. Do not make an export-time provider request solely to refresh it.                  | A provider supplies an authoritative portability-specific requirement that cannot be enforced at ordinary repository verification time.                          |
| PT-018 | NO-GO    | Permission grading, elevated-permission claims, or different transfer eligibility for classic and fine-grained PATs | Stored profiles do not contain a complete authority record, and current provider validation cannot prove full repository selection or least privilege. A Core permission registry would be incomplete and provider-specific.                                  | Treat classic and fine-grained PATs equally for transfer eligibility. The declared kind may identify a credential, but Transporter makes no safe, read-only, least-privilege, repository-limited, or permission-validated claim. | A provider-owned contract can return authoritative, complete, current, portability-relevant permission evidence and product/security explicitly approves its use. |
| PT-019 | NO-GO    | Automatic credential-source precedence, silent fallback, or a persisted import-choice/session resource    | Importing secret material is an authority choice. Persisting the review decision would add the rejected session lifecycle, while fallback could use a credential source the administrator did not authorize.                                                     | Keep import choices request-only: explicitly import the transferred credential, use one existing target credential, or leave affected packages unchanged. A matching managed row may explicitly import only the verified target-local profile without changing package settings. Preview is non-persistent; Apply reparses and rechecks the submitted choice with no silent fallback. | A measured workflow requires a retained resource and an approved owner, lifecycle, expiry, cleanup, and recovery design replaces request-local recomputation.      |
| PT-020 | NO-GO    | Inferring whether a legacy Blueprint V1 credential was locally self-destructing at its source              | Existing V1 archives never serialized the source profile's local lifecycle marker, so the target cannot distinguish a persistent credential from one copied before source automatic removal.                                                                      | Apply the self-destruct export prohibition prospectively. Legacy V1 import remains an explicit operator choice and must not claim that source lifecycle was checked or preserved.                        | Never for an existing V1 archive without independently authenticated source-lifecycle evidence.                                                                   |

## PT-013 supersession — read-only migrators invariant

PT-013's automatic whole-source teardown rejection still stands, and its row
above now also covers source-row deletion; PT-007's prohibition on the bridge
loading WP Pusher runtime or calling its cleanup remains unchanged. Earlier
checkpoints first retired bridge option/empty-table cleanup
([`c4917ce4d88daa65c68b3ba92f919a2ed5738f16`](https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator/commit/c4917ce4d88daa65c68b3ba92f919a2ed5738f16))
and later retired per-row conditional source deletion as well under the product
invariant for all Booster migrators:

> **All Booster migrators are strictly read-only against source plugin
> records.** Migrators read retained source data and adopt packages into Booster
> without deleting or mutating source rows, so switching back remains safe until
> the administrator chooses to uninstall the legacy plugin through WordPress.

Starting with **RAN Booster Migrator for WP Pusher `v0.1.0-beta.15`** on
**Portability API 6**, the bridge performs zero writes against WP Pusher's
database tables or options. It uses `PortabilityFacade::is_package_managed()`
to detect locally whether Booster already manages an installed package (whether
adopted through the migrator or manually) and renders those rows as **Already
managed by Booster** with no cleanup-pending or **Finish** row-deletion step.
Its [operator guide](https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator/blob/v0.1.0-beta.15/README.md)
leaves settings, the package table, and plugin files untouched for safe
switchback (deactivate Booster before re-activating WP Pusher) until an explicit
operator decision to uninstall WP Pusher through WordPress. WP Pusher's own
uninstaller removes local data and attempts to revoke the site's license
activation. The operator confirms that activation in the WP Pusher dashboard
and handles remaining provider webhooks separately; the bridge performs none of
those operations.

This read-only invariant supersedes the earlier exact conditional row-deletion
smaller alternative while preserving inactive-source assessment and cutover,
verified Disabled adoption, replacement credential requirements, and Migrator
ownership. It does not meet or invoke PT-013's trigger for reconsidering
automatic teardown.

## Shipped behavior and future control boundary

Blueprint V2 currently supports optional credential transfer. A
credential-bearing archive holds one `blueprint.sealed.json` entry, sealed with
a password (see the sealing entry below); a package-only archive holds one
plain `blueprint.json` entry. V1 documents are read only without credentials,
and ZIP-encrypted archives are refused. The archive credential
schema contains provider, label, declared kind, configuration, secret, and
package associations. It does not contain a Core profile ID, import UI choice,
`self_destruct`, or `destroy_on`.

Landings A and B implement PT-016 through PT-020: explicit eligible profile
selection, fresh self-destruct rejection, equal declared-kind eligibility, no
permission or expiry assurance, and an explicit request-local import, saved
target, or leave decision for every carried credential. Preview does not
persist transferred material. Apply verifies only the selected source and
reports credential availability separately from the package outcome, without
claiming whether a deterministic imported profile was newly created. Source
profile IDs, target profile IDs, and both export and import choices remain
request-only authority selectors and are not added to the Blueprint document.
At the time of those landings, Blueprint V1, Portability API 2, Provider API 8,
and Add-on API 15 remained unchanged.

## Implemented corrections

- Blueprint V1 permits 128 packages, but the earlier review view silently
  rendered only 100. The shared 128-package bound now applies without silent
  truncation.
- Successful Apply formerly proved only identifier and Disabled policy. The
  shared application service now requires full package management-tuple
  readback before the public facade can return `targetVerified`.
- Focused characterization covers public upload and Apply handlers, action
  changes, adopt opt-in, capability combinations, and row 127.

## Repository identity expectation correction — 24 October 2026

Transporter Stage 2 reuses the existing optional `provider_repository_id`
request field as an expectation, not provider authority. After fresh provider,
credential, and privacy resolution, a non-empty string supplied by the caller
must exactly match the fresh opaque provider ID; omission and an empty string
retain ordinary discovery. A mismatch refuses before release listing,
inspection, acquisition, or WordPress Core installation. This is a 10-line
production admission-only correction: no new type, public method, interface,
stored state, API version, or installer seam.

Repository/archive fingerprints cannot generally prove stable provider-ID
binding, a private facade would duplicate the shared resolver, and post-install
readback is too late to prevent acquisition or installation for a reassigned
locator. GitHub's stronger implementation fingerprint remains useful only for
its own provider-selection continuity, not a general expected Blueprint ID.

## Blueprint credential sealing — 27 November 2026

A credential-bearing Blueprint is no longer ZIP-encrypted. WinZip AES-256
derives its key with PBKDF2-HMAC-SHA1 at 1,000 iterations, which a leaked file
does little to slow. The archive now holds one `blueprint.sealed.json` entry:
the Blueprint JSON encrypted with XChaCha20-Poly1305 under an Argon2id key from
the password, using libsodium, which Booster already requires. The header names
the format, its version, the Argon2id parameters, the salt and the nonce, and
is authenticated as associated data. The parameters are libsodium's
"interactive" pair, because Preview and every per-row Apply derive the key
again. A header naming any other pair is refused before a key is derived, so a
crafted archive cannot choose the memory or time spent. A later strength change
adds an allowed pair or a version; it does not change the format.

Credential-bearing archives written before this change are refused and must be
exported again. Booster is pre-release, so no reader for the old format is
kept. Package-only archives are unchanged. Credentials travel only in sealed
archives, which always hold a V2 document, so Blueprint V1 credential documents
are refused too. That leaves PT-020's legacy V1 import case with nothing to
apply to.

The portable credential ID is unchanged by sealing: it is still computed as
before, and re-importing an archive reuses its credential. Whether the ID
should stop hashing the secret is tracked separately in
[#1335](https://github.com/RocketsAreNostalgic/ran-booster/issues/1335).

Passwords are counted in characters, 20 to 256, and need at least 10 distinct
characters. A character-class rule was rejected because Booster's own generated
password, 32 base64url characters, would sometimes lack a digit.

## Settings migration through WP-CLI `wp option` declined — 27 November 2026

Transporter will not carry a plugin's own settings through WP-CLI `wp option`
commands (#1052). WordPress records no ownership of options, so Booster cannot
tell which options belong to a plugin. Booster serves sites without shell
access, where WP-CLI may be missing on either side. Options can also hold
credentials and site URLs, which would bypass the Blueprint's review and
credential handling. Settings reproduction stays outside the portability
roadmap (#365, #427). Reconsider only if WordPress gains option ownership
metadata and a reviewed transfer path for secret-bearing values.

## Portability provider-expectation fence retired — 28 November 2026

Portability API 4 bound a GitHub review to its Apply through a
destination-local `provider_expectation`: the selected replacement's selection
generation and implementation fingerprint. Review fingerprints, Apply nonces,
the dashboard's release-review nonce and every Blueprint Apply step refused
with `provider_selection_changed` when the selection had moved. #1253 retires
GitHub replacement selection in favour of a stateless boot-time override, so
the destination keeps no selection generation or implementation fingerprint
to bind. Portability API 5 removes the expectation from review results,
`nonce_action()` and `apply()`, and verifies a GitHub package like any other
registered provider.

The fingerprint and nonces still bind the full candidate, the
provider-resolved repository identity and privacy, the review action and
reason, the reviewed release and the credential decisions. Apply still
re-reviews from live state, and an unregistered provider still blocks as
`provider_unavailable`. No compatibility path keeps API 4; Booster is
pre-release. Reconsider only if Core again holds destination-local provider
selection state that can change between review and Apply.

## Blueprint carries the public lookup credential — 4 December 2026

A Blueprint now carries the source provider's public repository lookup
credential (#1450). Blueprint V3 adds an optional `public_lookup: true` to a
credential record. Exporting the lookup profile tags its record automatically,
with no separate choice. A dual-use credential travels as one record, because
the duplicate-material check ignores the role. Each provider has at most one
lookup credential. Only a file-backed, configured profile that is not set to
remove itself is exported, and Export still needs a package.

Review (PT-019) gives each lookup credential its own card, apart from any
package card. With no target setting the choices are import, use a saved
credential, or leave unset. With one, they are keep current, replace with this
credential, or replace with a saved credential. Saved choices include a
`wp-config.php` credential, matching the provider credentials screen, and
Review and Apply both offer only profiles the current provider policy accepts. Keep or
leave is the default, so Apply never changes a target's lookup unasked.

Apply carries the reviewed current lookup profile as `expected_current_id` and
refuses as `changed` when a fresh read differs, whether the setting was added,
cleared or replaced. The store repeats that check on every compare-and-set
snapshot, so a same-provider change during the write is refused while another
provider's change is retried. Export's lookup check also reads past the option
cache. Apply may run with no package selected, and its outcome is never a
package outcome. It invalidates earlier public checks only after the save
commits, unlike the credentials screen, so a `changed` refusal never
invalidates. A check begun before the save carries the old generation, and one
begun between the save and the invalidation is only invalidated early. If the
invalidation fails, the committed outcome is still reported; an `unchanged`
retry invalidates again, which recovers it. That retry first rereads the
lookup and returns `changed` without invalidating if it moved meanwhile.

An ordinary stale review returns `changed` from the fresh comparison, before
anything is written to the sidecar. Only a concurrent change in the narrow
window between that comparison and the compare-and-set can refuse a save after
an import. The administrator-authorized, deterministic Blueprint credential is
then kept in the sidecar, as package Apply keeps one imported before adoption
fails. Deleting it was rejected: neither a concurrent lookup save nor a Branch
adoption that reuses the credential holds a lock the deletion could share, so
deletion could remove a credential another request has just selected. The kept
record is reused by a later Apply and can be removed from the credentials
screen.

V2 bytes, artifact identity and portable credential IDs are unchanged, and a
V2 record carrying the role is refused. Earlier Booster releases refuse V3
through their exact version check. Portability API 5, Provider API, Add-on API
and Admin Interaction API are unchanged. Reconsider only if a provider needs
more than one lookup credential or the lookup setting moves out of Core.
