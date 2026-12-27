# Package update orchestration decision register

## Purpose

This register preserves material package-update approaches that were rejected,
removed, or deferred. It prevents later work from repeatedly rediscovering the
same design and records when changed evidence would justify reconsideration.

This is durable decision history, not a temporary plan or the runtime contract.
It remains in `docs/` when proposals are completed, archived, replaced, or
removed. The current operational sequence remains in
[Package update orchestration](package-update-orchestration.md). Active
proposals may link here, but this register must remain self-contained.

## How to use this register

- Check this register before proposing a new updater, installer, lock, receipt,
  credential lifecycle, public facade, or cross-path abstraction.
- Do not reopen a decision merely because the rejected design is technically
  possible. Name the reconsideration trigger and provide new evidence.
- Re-evaluation changes a row's status only through a reviewed plan or decision
  update. Preserve the earlier rationale and append the new decision.
- “Deferred” means the problem may be real but does not justify the production
  complexity at the recorded scale. “NO-GO” means the approach fails a current
  correctness, compatibility, security, or maintainability boundary.
- Treat production lines and concept count as separate, restricted budgets.
  Deleting tests and documentation does not offset production growth, and
  deletion in one repository does not justify an abstraction in another, except
  for the paired whole-product reduction described below.
- A positive Core delta or new Core service, DTO, registry, facade, public seam
  or persistent field requires the owner's approval before implementation,
  supported by a current Core-owned invariant, rejected smaller alternatives
  and an exact projected delta.
- Evaluate concept-count discipline on **net** concrete types, seams, and
  whole-product (`Core + Updaters`) production NCLOC (`PU-021`).
  Unconditionally—for all new or newly extracted `@internal` helpers and
  collaborators, whether claiming subtraction or convergence—ban by-reference
  mutable state-bag parameters (e.g. `&$status`, `&$descriptor`), mutating
  callbacks or mode flags steering divergent policies, `> 2` host-state
  closures (closures that read or mutate caller state; ordinary injected
  dependencies such as clocks, capability checks, or WordPress readers do not
  count), and capturing `> 2` host-state values across closures; existing
  `@internal` classes do not require unrelated refactors until reworked. A
  small `@internal` helper or collaborator counts as net subtraction only when
  it also reduces net production LoC and concepts, callers call the single
  owner directly, call-stack depth does not grow, and no 1-to-1 forwarding or
  test-preservation wrapper remains. This full `@internal` / collaborator
  discipline must be mirrored into the satellite updater `AGENTS.md` files
  (`ran-updater-support`, `ran-wp-branch-updater`, `ran-wp-release-updater`).
  Adding a helper or primitive to `ran-updater-support` requires `>= 2` live
  runtime consumers across the core and updater stack. A net-subtraction cross-repo extraction `+X` is admissible
  only when paired with a named Core deletion `-Y` verified on both
  de-duplicated (`Y > X`) and shipped (`Y > 2X` when mirrored into
  `ran-wp-release-updater/src/Dependency/`) whole-product NCLOC, with the
  paired `-Y` Core deletion completed in the lockstep adoption PR (any deferral
  requires explicit maintainer approval and a tracked follow-up issue). For
  cross-package adapters over `ran-updater-support` primitives, `<= 1` thin
  adapter layer is a strict ceiling (not an exemption from the ban on 1-to-1
  forwarding wrappers in subtraction refactors), and any additional layer must
  own a distinct persisted or cross-runtime invariant. Separate execution
  engines (`PU-001`, `PU-009`) do not license conflicting operator semantics
  for identical cross-cutting failures (shared locks, archive cleanup, ZIP
  validation, upgrader cleanup, diagnostics); align those semantics and justify
  safety-critical or convergence unifications explicitly on
  correctness/convergence grounds under the pre-implementation budget gate
  rather than misclassifying them as `-Y > +X` net subtraction. Apply
  exact-delta enforcement at implementation and merge—never to block
  lightweight scope spikes or single-pair prototypes. This does not replace the
  pre-implementation owner approval required above. Retire seams promptly once
  their consumer-removal trigger is met.

## Current decisions

Evidence baseline: RAN Booster Core `v0.1.0-alpha.22` at `481b91a` and
`ran/wp-github-release-updater` `v1.5.0-beta.4` at
`92e230313ee680cd1d738ec3f2ff464a417c7869`, reviewed 2026-07-29.
The 2026-07-31 P0 release-artifact rebaseline uses Core `main` at `42dcd61`,
Release Deployments `main` at `986b8aa`, and updater `main` at `2d9300c`.

| ID     | Status               | Approach ruled out                                                                                        | Why                                                                                                                                                                                                                                                                                                                         | Current smaller decision                                                                                                                                                                                                                                                                                                                                                                                                                                       | Reconsider only when                                                                                                                                                                                                                         |
| ------ | -------------------- | --------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| PU-001 | NO-GO (affirmed 2026-12-04) | One generic release/branch deployment or finalization engine                                              | Release and branch paths have different discovery, authority, durability, recovery, and outcome owners. A common engine would hide those differences and add callback/framework surface.                                                                                                                                    | Share only `PreparedArtifact`, `WordPressUpdaterLock`, Branch Updater's `WordPressCorePackageExecutor`, `ran/updater-support` primitives, and bounded WordPress facts.                                                                                                                                                                                                                                                                       | Two or more landed callers retain an identical lock-to-Core-to-cleanup sequence after source-specific policy is removed, and extraction produces a net production-LoC/concept reduction.                                                     |
| PU-002 | NO-GO                | A durable exact-Reinstall receipt/quarantine framework                                                    | A killed request can leave partial or completed replacement with only a timestamp lock. Correct recovery needs target identity, mutation phase, protected resolution, blocking rules, UI, retention, and migration—not a small local receipt.                                                                               | Remove exact-Reinstall mutation plumbing where it has no remaining reader; retain normal native Update.                                                                                                                                                                                                                                                                                                                                                        | Exact-Reinstall absence becomes a demonstrated user pain point and a reviewed minimal durable recovery design is justified across Core and Release Deployments.                                                                              |
| PU-003 | NO-GO                | Reusing branch `DeploymentAttempt` for exact-Reinstall                                                    | Branch attempts are deliberately branch-source install/update records with worker, history, admission, and recovery semantics. Widening them would couple unrelated operations and expand storage/UI behavior.                                                                                                              | Keep branch durability source-specific; remove exact Reinstall.                                                                                                                                                                                                                                                                                                                                                                                                | The attempt model is independently redesigned around a proven shared invariant without weakening branch history or increasing total concepts.                                                                                                |
| PU-004 | NO-GO (enforced 2026-12-04) | A new per-target reservation broker or second updater lock                                                | WordPress already has `auto_updater.lock`; another reservation lifecycle creates stale-owner, cleanup, and ordering machinery.                                                                                                                                                                                              | Reauthorize before acquisition, then use the existing global lock only for the final pre-install-to-completion window; retire the per-target DB lease in the release updater (`ran-wp-release-updater#213`).                                                                                                                                                                                                                                 | The existing lock cannot close a reproduced supported single-package race and the alternative has a smaller proved lifecycle than failing closed.                                                                                            |
| PU-005 | NO-GO                | Managed multi-target native Update brokerage                                                              | WordPress per-item bulk hooks omit normal context and a target-held global lease conflicts with later items. Request-level brokerage is disproportionate to the product scale.                                                                                                                                              | Support one managed manual plugin/theme Update, including WordPress's one-item `bulk_upgrade()` implementation; multi-target managed native Update fails closed.                                                                                                                                                                                                                                                                                               | Repeated real-world demand and hook-level evidence show a small WordPress-native ownership seam without a request coordinator.                                                                                                               |
| PU-006 | NO-GO                | Credential generation/revision, request snapshot, or token fingerprint for P0                             | A revision adds schema and requires every credential mutation to participate, while still not proving live repository identity. A snapshot adds secret-lifecycle complexity to save repeated reads.                                                                                                                         | Preserve lazy request-time resolution and re-check the stored stable repository ID at fresh authorization boundaries.                                                                                                                                                                                                                                                                                                                                          | Repeated resolution becomes a measured bottleneck or a reproduced authority race cannot be closed by the existing lock and current identity check.                                                                                           |
| PU-007 | Security removal | A parallel local-artifact handoff or compatibility path                                                   | The released neutral updater proved that accepting an earlier Core-supplied pre-download path bypasses updater-owned acquisition and verification. Renaming the legacy claim type did not close that authority gap.                                                                                                           | Remove both updater handoff filters and capability types. The updater admits only its own freshly reacquired release artifact; source exclusivity keeps tracked-branch deployment outside a matching native release target, and collisions fail closed.                                                                                                                                                                                                          | A named supported source cannot use either existing path and a new design proves updater-owned acquisition and verification without trusting an earlier local reply, duplicating installers or weakening source exclusivity.                 |
| PU-008 | NO-GO                | Parallel updater API 2/API 3 implementations or compatibility adapters                                    | Only four controlled test installations consume Booster. Carrying both claim contracts would add branches and tests for a deployment state we do not support.                                                                                                                                                               | Replace Prospective API 2 with strict custody-bearing API 3 in place; keep no API 2 adapter.                                                                                                                                                                                                                                                                                                                                                                   | An external consumer or public support commitment exists before cutover and cannot move through the coordinated updater → Core release sequence.                                                                                             |
| PU-009 | NO-GO                | Generic installed-state/postcondition DTOs or result hierarchies                                          | Storage, WordPress execution, branch deployment, release business outcome, and presentation represent different authority layers. Combining them obscures ownership.                                                                                                                                                        | Keep source-specific result types; consider only a private exact-fact reader if it deletes duplicated code.                                                                                                                                                                                                                                                                                                                                                    | Landed callers share identical immutable facts and a private extraction reduces production code without merging outcome policy.                                                                                                              |
| PU-010 | Reopened (2026-12-04) | Shared release/branch ZIP validator                                                                       | The policies overlap but differ in archive purpose, package root, source identity, and trust inputs. Premature extraction risks weakening one path.                                                                                                                                                                         | Reopened on #1230/#1231: share bounded ZIP safety, header-read, and temporary-archive primitives in `ran/updater-support` verified against the shared hostile fixture corpus while keeping release- and branch-specific package-root, source-identity, and trust policies separate.                                                                                                                                                         | A further extraction would merge release- and branch-specific policy rather than reducing security-sensitive duplication.                                                                                                                    |
| PU-011 | Deferred             | Bulk release-refresh facade and credential snapshot                                                       | The current public Admin Interaction target does not authorize package bulk refresh, and a new facade/snapshot costs more than the unmeasured repeated checks.                                                                                                                                                              | Keep per-target lazy resolution; later consider local inventory indexing or package-type coalescing.                                                                                                                                                                                                                                                                                                                                                           | Measured user-facing cost exceeds an agreed budget and an internal/local change cannot address it.                                                                                                                                           |
| PU-012 | Deferred             | Same-repository branch archive cache                                                                      | It requires leases, quotas, credential isolation, expiry, per-package preflight, and cleanup for a download optimization.                                                                                                                                                                                                   | Keep one fresh archive per attempt.                                                                                                                                                                                                                                                                                                                                                                                                                            | Real multi-package repositories show material repeated transfer cost and a bounded cache deletes more work than it adds.                                                                                                                     |
| PU-013 | NO-GO                | Silently reusing a provider/deployment credential for Booster Core self-updates                           | It broadens credential authority and makes an unrelated profile the hidden owner of Core updates.                                                                                                                                                                                                                           | Use an anonymously reachable Core release feed, or approve a separately named private self-update credential contract.                                                                                                                                                                                                                                                                                                                                         | Product/security explicitly chooses private Core distribution and defines credential ownership, rotation, UI, failure, and release support.                                                                                                  |
| PU-014 | NO-GO                | Disabling Core target registration as a quick response to a private-feed 404                              | Core target registration also participates in loading the selected updater runtime; removing it can make the retained Prospective API load-order dependent.                                                                                                                                                                 | Keep registration and show truthful anonymous/private-feed guidance.                                                                                                                                                                                                                                                                                                                                                                                           | The updater exposes a small explicit “load runtime without native discovery” capability and Core still needs private self-update suppression.                                                                                                |
| PU-015 | Current boundary     | Pre-production backward-compatibility layers for hypothetical consumers                                   | Booster has no external consumers; only four controlled test installations run it. Compatibility branches would preserve obsolete code and obscure supported release pairing.                                                                                                                                               | Replace obsolete internal contracts in place, remove superseded code/tests, and update all four sites through the coordinated updater → Core → add-on sequence.                                                                                                                                                                                                                                                                                                | Before the first external consumer, distribution outside the controlled sites, or explicit public compatibility commitment.                                                                                                                  |
| PU-016 | NO-GO                | Retaining disabled exact-Reinstall APIs, facades, gateways, or UI as compatibility shells                 | The cross-repository call-site audit found no consumer outside Core, Updater, and Release Deployments, and all four installations are controlled. A fail-soft shell still carries public seams, branches, tests, and maintenance cost.                                                                                      | Delete exact Reinstall end to end; retain only shared primitives with another active native Update, prospective install, or branch reader.                                                                                                                                                                                                                                                                                                                     | A real external consumer is identified before cutover, or exact Reinstall is deliberately reintroduced with a small reviewed recovery contract.                                                                                              |
| PU-017 | NO-GO                | A second token or ownership marker for automatic native updates                                           | Supported WordPress background updates already run inside `wp_maybe_auto_update` and acquire `auto_updater.lock` before package work. Another marker adds lifecycle and stale-owner behavior.                                                                                                                               | Reuse the existing lock only inside that action after a fresh lock check; direct `WP_Automatic_Updater::update()` calls fail closed.                                                                                                                                                                                                                                                                                                                           | WordPress removes that action/lock relationship or a supported automatic path cannot be identified without false admission.                                                                                                                  |
| PU-018 | NO-GO                | Re-chmodding and rehashing a strict updater claim in Core                                                 | The updater already verifies mode `0600`, one link, identity, size, and SHA-256. Calling `chmod(0600)` again can change ctime, while recomputing the same digest discards trusted custody work.                                                                                                                             | API 3 carries and reasserts the frozen proof; Core constructs existing `PreparedArtifact` from it and keeps identity-checked cleanup on the claim until handoff.                                                                                                                                                                                                                                                                                               | A supported filesystem cannot preserve the updater proof through handoff, or a later untrusted boundary demonstrably requires another full digest.                                                                                           |
| PU-019 | NO-GO                | Treating a Core-only repository-ID precheck as remote artifact identity                                   | A Core metadata check before download can prove local configuration and the then-live GitHub repository, but the updater can still describe/acquire by mutable owner/name after deletion and recreation. Calling that full binding would preserve a locator-recreation TOCTOU.                                              | Keep the Core local snapshot/lock fence, but require the updater itself to bind Booster-managed release description and acquisition to the stored stable repository ID before Phase 0B is complete.                                                                                                                                                                                                                                                            | GitHub supplies the stable repository ID in an already-required trusted response, or another existing updater request can carry the check without a parallel identity system.                                                                |
| PU-020 | NO-GO                | Carrying every prerelease updater cache-key recipe in Core uninstall cleanup                              | Updater cache identity changes invalidate short-lived transients by design. Reproducing each historical private key recipe in Core creates permanent duplicate coupling and broke again when stable repository identity entered the cache key. Only four controlled test sites exist and there is no compatibility promise. | Delete only the current Core self-update cache keys; let superseded prerelease transients expire under their existing bounded TTL.                                                                                                                                                                                                                                                                                                                             | A durable non-transient cache is introduced, or external supported installations require verified historical cleanup that cannot be handled by a one-time migration.                                                                         |
| PU-021 | NO-GO                | A hand-maintained production-LoC subset without a checked-in path manifest                                | The provisional 43-file “direct retained P0” count had no retained file list or counting command, so later agents could not reproduce or enforce its 16,693-line ceiling.                                                                                                                                                   | Use the reproducible whole-product Core-plus-Updater ceiling and repository test ceiling; prefer net deletion in each affected product. Measure cross-repo net-subtraction extractions against both de-duplicated (`Y > X`) and shipped (`Y > 2X` when mirrored into `ran-wp-release-updater/src/Dependency/`) NCLOC with `>= 2` live runtime consumers in `ran-updater-support`, complete paired `-Y` Core deletions in the lockstep adoption PR (any deferral requires explicit maintainer approval and a tracked follow-up issue), and justify safety-critical/convergence unifications (shared locks, archive cleanup, ZIP validation, upgrader cleanup, diagnostics) on correctness/convergence grounds under the budget gate rather than misclassifying them as `-Y > +X` net subtraction. See "How to use this register" above and `AGENTS.md` for `@internal` collaborator and cross-package adapter-stacking rules. | A checked-in generated manifest and one deterministic command make a narrower metric cheaper and more informative than the whole-product count.                                                                                              |
| PU-022 | Current boundary     | Hostname, localhost, `WP_ENVIRONMENT_TYPE`, `WP_DEBUG`, or `.git` alone as authority for Core self-update | Real users and contributors can run Booster under the same host and environment labels, and manual WordPress updates do not reliably honor VCS checks. Negative heuristics alone cannot prove that a directory is an official disposable release installation.                                                              | Default to `auto`: enable native Core discovery only for a strict build-generated release marker, retain `.git` and `composer.json` as defence in depth, allow only explicit `enabled` or `disabled` overrides, and keep disabled targets in updater runtime arbitration without native hooks.                                                                                                                                                                 | The release system provides a stronger installed provenance fact that remains available after installation and replaces this marker without adding a second release authority or weakening source-checkout protection.                       |
| PU-023 | Current boundary     | Reusing an exact release descriptor within one synchronous operation                                      | Candidate validation and native pre-download already reconstructed and continuity-checked the exact descriptor before acquisition. Re-describing it inside acquisition repeated exact release and tag-to-commit requests without crossing a freshness boundary.                                                               | `acquireDescribed()` is retained at those two call sites. The native-ZIP contract needs five logical requests for offer validation and four for fresh pre-install acquisition, with unchanged ZIP, digest, repository-ID and custody checks and no cross-request reuse.                                                                                                                          | A caller cannot prove its descriptor was freshly reconstructed in the same operation, or a new untrusted callback/clock boundary appears between description and acquisition.                                                                |
| PU-024 | NO-GO                | Persisting the discovery ZIP for later native installation                                                | Discovery and installation usually occur in different WordPress requests and may be hours apart. Reuse needs cross-request file custody, permissions, quotas, expiry, crash cleanup, stale-offer invalidation, and disk-exhaustion behavior to save one installation-time download.                                         | Delete the disposable validation ZIP after offer inspection and freshly acquire the exact installation ZIP immediately before filesystem mutation.                                                                                                                                                                                                                                                                                                             | Measured package size or transfer latency is material and a bounded updater-owned custody design removes more code and operational risk than it adds while preserving fresh exact-release authorization.                                     |
| PU-025 | Deferred             | Renewing an expired unchanged offer without another candidate ZIP                                         | A `304 Not Modified` still re-describes and validates the retained offer. The cached strict validation identity could avoid the ZIP, but the current live stable repository-ID proof occurs during acquisition; simply skipping acquisition would weaken repository-recreation protection.                                  | Keep the current five-request, one-ZIP offer refresh until an updater-only design freshly re-describes the exact release and exposes a narrow live repository-ID check before reusing the cached verdict. Explicit **Check releases** and actual installation remain fresh.                                                                                                                     | A small design and adversarial test prove the identity seam without new durable state, cross-package cache, public Core facade, or disproportionate production LoC.                                                                          |
| PU-026 | NO-GO                | A generic cross-target GitHub request pool, GraphQL replacement, or parallel release transport            | Managed targets differ by repository, stable ID, credential, channel, cache state, and release identity. A correct shared key/lifecycle or replacement protocol adds credential isolation, batching, error, retry, and cache concepts; parallelism changes latency but not request count.                                   | Keep bounded target-owned request chains. Consider only local same-operation fact reuse or a separately measured same-repository case.                                                                                                                                                                                                                                                                                                                         | Real modest-inventory sites reproduce material provider or latency cost that cannot be removed by a smaller target-local change, and a proof preserves every current trust fact with net maintenance benefit.                                |
| PU-027 | Approved P0 boundary | Keeping the mandatory RAN JSON sidecar as the permanent GitHub release authority                          | The sidecar makes an ordinary WordPress ZIP use a bespoke producer format and repeats repository, release, tag, commit, digest, version and package facts available from GitHub plus the exact archive. No external consumer requires it.                                                                                   | Replace it in place with exactly one uploaded ZIP: ignore non-ZIP assets; reject zero or multiple ZIPs; require GitHub's SHA-256, local re-hashing, exact tag resolution, stable repository identity, exact canonical GitHub `Update URI`, and package-type-specific ZIP inspection—one eligible top-level PHP header for plugins, root `style.css` for themes. No `assetPrefix`, filename configuration or repository-source header diagnostic is part of P0. | GitHub no longer provides a usable uploaded-asset digest, exact package identity cannot be established from the archive, or a real external consumer appears before the Alpha cut.                                                           |
| PU-028 | NO-GO                | Supporting JSON and native-ZIP releases in parallel                                                       | Two readers create two authorities, cache/fingerprint shapes, error paths and test matrices while preserving obsolete manifest/signature concepts for four controlled sites.                                                                                                                                                | Make one coordinated updater → Core → Release Deployments hard cut and remove the old reader, keys, fields, requests, fixtures and copy.                                                                                                                                                                                                                                                                                                                       | A supported external consumer or public compatibility commitment exists before cutover and cannot migrate through the coordinated release sequence.                                                                                          |
| PU-029 | Approved P0 boundary | A generic release-assurance callback that can replace built-in verdicts or access Core/updater internals  | A replaceable verdict can waive digest or identity failures; raw clients, credentials, responses, URLs or paths broaden authority and make extensions part of artifact custody. Multiple policies, a runner service or a second evidence/result hierarchy add speculative machinery for no current consumer.                | Permit exactly one optional rejection-only checker through a specific versioned updater-owned registration-ready action. The selected updater runtime invokes it over existing descriptor/validation facts; absence is neutral, duplicate registration fails, and a future GitHub add-on composes richer policy internally. Core has no assurance facade, hook, DTO, service or forwarding code.                                                               | A landed assurance consumer proves it needs one additional bounded immutable fact and the change remains additive without exposing mutation or credential authority.                                                                         |
| PU-030 | NO-GO                | Adding GitHub Artifact Attestation generation without a verifying consumer                                | A generated claim does not enforce signer, trust, timestamp, repository, workflow, source or subject-digest policy and would add workflow permissions and public/private plan differences without protecting a WordPress decision.                                                                                          | Preserve the evidence seam and add neither `actions/attest` nor attestation claims in this P0.                                                                                                                                                                                                                                                                                                                                                                 | A named consumer will verify the attestation and its deployment plans and trust policy are supported.                                                                                                                                        |
| PU-031 | Deferred             | Native Artifact Attestation verification in Core or the updater during the native-ZIP cut                 | Correct Sigstore/DSSE/in-toto verification, trusted roots, certificates, timestamps, signer policy, API lookup, private-repository auth and failure UX are a separate dependency and maintenance surface.                                                                                                                   | A future GitHub add-on may verify the locally calculated ZIP digest through the additive assurance seam; Core and the updater remain sufficient without it.                                                                                                                                                                                                                                                                                                    | Public distribution, external compliance demand, a provenance incident, or a maintained dependency-appropriate verifier justifies the complete policy and lifecycle.                                                                         |
| PU-032 | Deferred             | Requiring GitHub immutable releases for all eligible or unattended updates in this P0                     | The current Release Please profile publishes before uploading assets, while immutable publication requires the assets to be attached before publication. Reading `immutable` from the API is also not cryptographic attestation verification.                                                                               | Retain the platform-reported immutable flag as normalized evidence without enforcement; prove draft → attach → publish separately before a future add-on policy requires it.                                                                                                                                                                                                                                                                                   | The workflow lifecycle is updated and exercised across supported public/private repositories, and automatic-policy UX defines mutable-release handling.                                                                                      |
| PU-033 | NO-GO                | Speculative Core services, DTOs, registries, facades or state justified by future release extensibility   | Core is carried by every installation, while the current product serves a single developer/small agency and has no present consumer for a general assurance framework. Future possibility does not repay permanent production LoC, concepts, API and maintenance cost.                                                      | Delete/reuse first. Keep GitHub-specific behavior in Release Deployments or a future optional add-on. The live updater composition proves the assurance checker can register directly with the selected updater runtime, so Core receives zero assurance production/API surface.                                                                                                                                                                               | A named current Core-owned safety or released-compatibility invariant remains after smaller alternatives are exhausted, its exact production-line/type/public-seam/state delta is recorded, and the owner approves it before implementation. |
| PU-034 | Approved exception   | Letting Release Deployments infer release readiness from branch status, duplicate the release verifier, temporarily switch package source, or inspect releases with its separate request-only setup credential | Branch status intentionally has no release result, duplicating verification creates two artifact authorities, a temporary source change is a mutation rather than inspection, and the setup credential is not Core's stored package credential. The Phase 3 implementation proved that these smaller-looking alternatives either could not answer the question or crossed an existing authority boundary. | Add-on API 12 adds one read-only `ReleaseTrackingFacade::preflight()` operation and a channel-bound use of the existing nonce action. It accepts only the current eligible branch-managed plugin or theme at the exact source revision and reuses enablement's forced verifier. Failed authorization or binding returns `null`; verifier outcomes use the existing bounded result. The approved Core production delta is +66 net lines, one public method and no nonce argument (the admin controller verifies the channel-bound nonce before calling it), with zero new concrete types, services, DTOs, registries, storage fields, locks, credentials, provider clients or mutation paths. | A smaller implementation deletes the same authority ambiguity without duplicating verification or weakening exact capability, nonce, package, revision and channel binding; or the assisted workflow consumer is removed and the public operation has no remaining supported caller. |
| PU-035 | Current product policy | Allowing Branch companions alongside a Release package on the same site and repository | Although technically possible, mixed ownership adds supported combinations, ambiguous controls and a larger support/test burden. | One repository supplies multiple Branch packages or one Release package, never both. Reinforce existing operation and transactional storage boundaries with one shared admission helper; retain ordinary Return to Branch recovery. | Demonstrated demand justifies Branch companions beside at most one Release package, including the extra UI and support coverage. |
| PU-036 | Deliberate non-goal | One repository release serving several managed packages | Asset-to-package mapping, coordinated versioning and additional packaging conventions would expand the release contract and support surface. | Keep workflow-independent consumption of one compatible uploaded package ZIP. Booster workflow setup is optional; users may publish manually or with their own automation. | A separate explicit product decision approves a multi-package artifact and ownership contract; relaxing PU-035 alone is not sufficient. |
| PU-037 | Current boundary | A switch from Branch to published releases that changes only the stored source (the 2026-11-16 fallback), and any Core installer, marker file, receipt, saga or stored switch state | The owner decided on #903 (2026-11-21) that the switch installs the chosen release. WordPress's native upgrader and the existing install custody already own installation and recovery. | The registrar admits the package for this request only. The updater's exact-release filter offers the chosen release, with no refresh before the upgrade, and one native upgrade runs. The source changes only on a verified install, inside the transaction that ends the install's custody. A refused or failed switch stays on Branch, and WordPress rechecks for updates at the end of the request. An uncertain or interrupted install keeps custody and uses the existing recovery. An older release is refused until the interface passes the "older is intended" argument after the operator confirms. A package whose Updates setting is Disabled or forced off by the site's configuration is refused; the operator sets Manual first. No failure message says the previous version was restored or implies a backup exists. | WordPress gains a supported way to install one exact version of one package; the completion can no longer stay inside the source transaction; or PU-036 changes. |
| PU-038 | Current boundary / Deferred | A late Level B ownership hook, database named locks, arbitrary/shorter lock-age deletion, file-lock proof as P0 authority, per-package hold storage, or a third "refused before files changed" completion outcome (#987) | WordPress offers no hook between its backup move and file copy; database named locks give false proof across reconnects/pools; file locks do not generalize off single local disks; arbitrary lock deletion can remove a live update's lock; and per-package holds or a third outcome add stored/protocol complexity for rare cases. | Record `finished` vs `started` on the existing hold marker; offer in-place release on the package page for readable targets; keep removal verification on the GitHub page for missing, damaged, or unmanaged targets; carry the owner's `auto_updater.lock` token in `owner_tag` (omitted for WordPress automatic updates, which rely on WordPress's shared run lock) so confirmed release of an unfinished hold frees only its exact lock and inherits WordPress's one-hour stale-lock reclaim as fallback. | File-lock proof is justified by killed-request holds in practice (file lock), the "refused before files changed" case proves common (#987), or per-package holds are promoted (#1179). |
| PU-039 | Current boundary | A second lock, a lock token carrying Booster data, an attempt-row lock field, or releasing a Booster lock by its age (#1180) | `auto_updater.lock` must keep the Branch updater's WordPress-compatible token, a second lock repeats PU-004's stale-owner machinery, and elapsed time never proves that a killed request stopped. | `WordPressUpdaterLock` writes one non-autoloaded `ran_booster_updater_lock_owner` option holding the token, operation and start time whenever Booster takes the lock and removes it on release. After a refused action, a record is shown with a confirmed Release action only while its token is both the refusing holder and the exact current lock row; any other lock keeps the hour-old reclaim. | A Booster lock path cannot write the record beside its acquisition, or WordPress gives `auto_updater.lock` its own owner metadata. |
| PU-041 | Current boundary | A metadata-only return from Releases to Branch, a `DeploymentAttempt` row for source switching, a parallel branch downloader, or a persistent preview archive (#1273) | Mirroring PU-037, returning to Branch must install the chosen branch build rather than silently changing stored source authority while leaving release files on disk. Reusing `DeploymentAttempt` violates PU-003, duplicating archive validation weakens SSRF/custody checks, and keeping the preview ZIP across requests violates PU-024. | Preview downloads, validates and discards the branch ZIP through the shared `AdmittedBranchHostAdapter::prepare_validated_archive()` helper; the operator confirms the resolved branch, commit and version (with explicit consent when older). Confirmation fails closed if a native release target is registered (`should_register_targets()` skips registration on the return POST, and a request-local lock-token admission fences native download/mutation hooks without weakening PU-007), acquires `WordPressUpdaterLock::acquire('return_to_branch')`, executes via `BranchUpdater::for_admitted_attempt()` with double defense-in-depth on `selected_commit` and no `DeploymentAttempt` row, and commits `ManagedReleaseStore::transition(..., branch:)` only on `'deployed'` while still holding the lock. Packages whose Updates setting is Disabled or forced off are refused; the operator sets Manual first. | Branch Updater exposes a native switch-preview primitive that removes the need for the shared archive helper, or WordPress gains a supported single-package branch-replacement seam. |
| PU-043 | Current boundary | Replacing inspect-then-install globally, persisting an inspection ZIP across requests (PU-024), accepting an earlier local artifact path (PU-007), or skipping full archive/identity/custody checks for uninspected installs (#1434) | On surfaces with no operator review step between release listing and Install (such as the Install form), inspect-then-install downloads the same release ZIP twice back to back without adding a review boundary. Reusing a stored ZIP across requests violates PU-024 and PU-007, while weakening verification breaks release integrity and identity guarantees. | Add one-shot acquisition (`RepositoryReleaseOneShotAcquirer` / `RepositoryReleaseOneShotAcquisition`) and `NativeProspectiveReleaseFacade::install_one_shot()` (with its own `install_one_shot` nonce scope) alongside the unchanged inspect-then-install path. One-shot acquires one exact release bound to `release_id`, `tag` and `channel` in a single request, runs full repository-identity, ZIP, digest, custody, package-header, identifier and version verification, installs under the existing `WordPressUpdaterLock` and `WordPressCorePackageExecutor` (new target stays inactive, partial/uncertain outcomes never claim adoption, artifact discarded/cleaned in `finally`), returns the acquired `v2:` fingerprint on success or closed failed-check codes on failure, and adds zero persistent state. Inspect-then-install remains unchanged wherever an operator reviews a specific release before confirming. | A surface requires cross-request review continuity (use inspect-then-install), or Provider API 16 consolidates `RepositoryReleaseAcquirer` and `RepositoryReleaseOneShotAcquirer` at the `beta.55` Wave 2 coordinated provider cut (`#1557` / `#1211`; Strategy X on `#1472` kept Core on Provider API 15 through `beta.53` and `beta.54`). |

PU-014 remains the historical reason Core must not simply omit its target
registration. Its reconsideration trigger is satisfied by updater
`v1.5.0-beta.9` at
`025a3bcfa316944e4c64d332b2f3385ee5893064`: Core retains deterministic
runtime selection and the prospective API while native self-update discovery
is disabled. Core pinned that immutable release and passed its release gates;
the later `v1.5.0-beta.10` retains the same contract.

## 2026-08-28 repository exclusivity and multi-package releases

### PU-035: one repository, one deployment model

On one WordPress site, an exact provider code and stable repository ID may
supply multiple managed Branch packages, or one managed Release package—never
both. The count includes plugins and themes, inactive packages and Disabled
update policies. Folders inside a repository and unmanaged WordPress
installations do not create managed relationships. A sole root package may
switch between Branch and Releases; existing subdirectory restrictions still
apply.

This supersedes the earlier repository-management proposal allowing Branch
companions alongside one Release owner. That proposal separated remote
repository identity from local installation destinations; that reasoning was
not a filesystem error. The narrower policy deliberately reduces the number
of supported combinations, makes the two modes easier to explain, and limits
the support and test burden. It does not claim those combinations are
technically impossible.

`RepositorySourceGuard` applies the rule to existing package records. Normal
installation, adoption, imports, repository edits, prospective Release
installation and source switching use the same decision. Admission happens
before installation and is rechecked under the existing updater lock before
filesystem mutation or a source change. Persistence checks the relationship
and writes it within the existing InnoDB transaction and locking-read pattern,
retaining exact package and source-revision checks. UI projections and Release
workflow admission reuse the same rule. Native Release registration and
download authority must not admit a conflicting group or retain its stale
offers.

No repository-mode record, ownership table, schema migration, second lock,
repair state or background reconciliation is needed. The records already
describe the relationship; an atomic admission decision protects it. A generic
policy framework would add concepts without another current policy consumer.
Missing or ambiguous identity fails closed rather than inventing an owner.

Existing conflicts preserve package files and records. Affected Release
updates and workflow operations pause, while existing Branch deployments
remain available. Administrators use the existing **Return to Branch** action
on each Release package; a return remains permitted even if other conflicting
Release rows remain. The ordinary rule is reevaluated after each explicit
change. Booster neither chooses a winner nor silently repairs the records.

**Reasonable future relaxation:** allow Branch companions alongside at most
one Release package if user demand warrants the extra support coverage. That
would relax the shared predicate and update tests, documentation and
mixed-repository presentation. It would not require a data migration or
removal of concurrency protection. No feature flag or preparatory extension
mechanism is part of the current decision.

### PU-036: multiple Release packages are a separate non-goal

A repository release serving several managed packages is not a planned
extension of PU-035. Booster does not want to own the additional asset mapping,
version coordination and multi-package conventions that such a contract
would require supporting.

The current model lets users publish manually or through their own automation;
Booster's workflow setup remains optional. This independence is bounded by the
supported artifact contract: exactly one uploaded ZIP, the appropriate
WordPress plugin or theme structure and Update URI, and repository identity
and integrity verification. It does not mean any archive or release layout is
accepted; PU-027 records the artifact requirements.

WordPress can install separate package ZIPs. Nor does every conceivable
multi-package design require a particular producer workflow. The decision is
to avoid expanding Booster's consumer contract and support surface, not to
assert a WordPress limitation. Reopening it requires a separate explicit
product decision, not merely relaxing repository exclusivity.

## 2026-07-31 exact-release Reinstall re-evaluation

The package-settings review identified a real expectation that a
release-managed plugin or theme can reinstall the currently published artifact
for its installed version. This satisfies the demonstrated-demand half of
PU-002's reconsideration trigger, but it does not authorize restoration of the
deleted exact-Reinstall facade, direct executor path, receipt framework or
add-on compatibility shell. Those approaches retain their recorded NO-GO
status.

A smaller candidate requires a test-only feasibility proof before production
planning. A target-bound, nonce-protected request would place an equal-version
offer in memory for one request, then call WordPress's existing single-package
`Plugin_Upgrader` or `Theme_Upgrader` path. WordPress accepts a response entry
without comparing its version, and that path already owns temporary backup,
restoration and completion. The shared updater would still freshly reacquire
and verify the exact release at `upgrader_pre_download`; Core would retain its
existing authority snapshot and updater-lock fence. No offer may survive the
request, and no second installer, branch `DeploymentAttempt`, cached archive,
scheduler, retry engine or generic mutation journal may be introduced.

The feasibility gate must prove plugins and themes, preserved activation,
Manual and Automatic admission, Disabled rejection, exact installed-version
selection when a newer release exists, repository and source-revision races,
mutable-release replacement semantics, assurance rejection, WordPress
restoration and killed-request behavior. If the native path is not equivalent
to the already supported one-target manual Update recovery contract, PU-002
remains closed unless the owner separately approves a durable Core hard stop
and its production-line and concept budget. If it is equivalent, a reviewed P0
plan must record exact Updater, Core and Release Deployments deltas before any
runtime implementation; source-specific UI and handling remain in Release
Deployments wherever Core does not own the invariant.

## Evidence retained with the 2026-07-29 review

The following records the pre-Phase-0B baseline and its disposition; it is not
a description of current behavior.

- Two pre-release test sites received GitHub `404` for the private Core releases feed
  because Core self-update registers `accessToken: null`; the published
  alpha.22 ZIP, manifest, checksum, and commit were valid.
- Mixed updater-copy selection is deterministic in both registration orders.
- Plain unlink bypassed `auto_updater.lock`; Phase 0B resolved this by requiring
  the shared lock for that mutation.
- Managed release credentials are resolved lazily and may change between HTTP
  requests.
- An exact-Reinstall result classified as uncertain admitted an immediate
  second mutation and had no target quarantine; Phase 0B resolved this by
  deleting the mutation path rather than adding quarantine machinery.
- Branch deployment already has durable attempts and hard-stop reconciliation,
  so its recovery machinery is intentionally not generalized.
- No local consumer exists outside the three affected repositories for the
  exact-Reinstall facade, ready hook, updater methods, or add-on action.
- At this historical checkpoint, the V1 hook named
  `ran_wp_github_release_updater_v1_core_reinstall_handoff` remained because
  branch deployments actively used it to admit a previously verified local
  artifact; its name alone was not evidence of dead code.
- Updater `v1.5.0-beta.5` at
  `01d35fd7c48de7dede0cfdee7e0b665e68f1ee32` replaces Prospective API 2
  with API 3 and removes exact Reinstall, but does not yet bind remote release
  acquisition to Booster's stored stable repository ID.
- Updater `v1.5.0-beta.6` at
  `6ab9a4b5ea246ee7b48de3033d97ca4c98034ad9` closes that boundary in the
  updater itself. Booster-managed prospective targets require the stored
  numeric GitHub repository ID, and native offers, caches, fingerprints, and
  final authorization retain it.
- Updater `v1.5.0-beta.7` at
  `0aee47b5d333be19187af7e288813b833e2f64f1` collapses pre-claim cleanup onto
  the same identity-checked deletion primitive used after custody handoff and
  reports deletion failure truthfully.
- Updater `v1.5.0-beta.8` at
  `81554dcf2d4cf3a702afdf1bfe8289f59f3ed84e` replaces the discarded
  `new_version` theme response key with WordPress's required `version` key.
- Updater `v1.5.0-beta.10` at
  `644e8aecf96ffcc551bb637b3dfeafb9871260fc` delivers PU-023. Production
  commit `3346df2` removes same-operation exact-description repetition with ten
  net production lines deleted. Test-only merge `2d9300c` freezes successful
  public/private and unsigned/signed request, ZIP, expired-cache, prospective,
  and lazy credential budgets without production telemetry. This is retained
  as the Phase 2A historical baseline.
- Updater `v1.5.0-beta.11` at
  `d9aa93f268807729f829be0538fb2eb26dc35b7a` replaces the manifest/signature
  release contract with one conventional GitHub Release ZIP, plugin/theme
  header validation, and one optional external assurance seam. Core carries no
  assurance implementation.
- Updater `v1.5.0-beta.12`, release `362994885`, at
  `ce170152eac0ff040c182d7079208e3428f15bb7` is the coordinated native-ZIP
  release pinned by Core `v0.1.0-alpha.29`. It is a Composer library and has no
  custom WordPress release asset.
- Core `v0.1.0-alpha.23` at
  `aa4b886aa095f7ebebc1739e028bc52370e82f38` pins updater
  `v1.5.0-beta.8`. Its published ZIP has SHA-256
  `84b879f53743b9a3832cf7fb8f03ace03001fc909905ff2063f8d682e777e54e`.
  That exact release refreshed and installed the fixture-theme `0.2.0` offer
  through WordPress 7.0.2 while preserving the active template and stylesheet;
  `auto_updater.lock` was absent after completion.
  The repository remains private, so anonymous Core self-update discovery
  truthfully returns `404`; PU-013 and PU-014 remain the governing decisions.
- Core `v0.1.0-alpha.29`, release `363005140`, at
  `7c88d7a6138840d338129c61ed73d24ef636bed4` pins updater
  `v1.5.0-beta.12`. Its single published ZIP is asset `496589706`, size
  2,269,497 bytes, with SHA-256
  `77b2012b2c3ee78118051385543e0b6a1397a833ac24fa18478a65fd7b137a4e`.
- Release Deployments `v0.1.0-alpha.3` at
  `cec17d7aed4fb3597e0eb282458ac9212a669ab8` removes the exact-Reinstall
  action, gateway, result, ready-hook listener, and UI without a compatibility
  shell. Its published ZIP has SHA-256
  `00a376742bab24a8daaf80bd47c7048c120b17b20e6a01b9adcfcbe5df005526`.
- Release Deployments `v0.1.0-alpha.4`, release `363029955`, at
  `0f627bd5bf932e1d5f450dad0ca46b1e61f82a71` adopts Add-on API 10 and the
  native one-ZIP workflow profile. Its single published ZIP is asset
  `496634520`, size 48,457 bytes, with SHA-256
  `39c5f4d6bb9bd4a4ea31df337235df214a454eb49803b09e5edb7faa9c0b8c70`.

The coordinated release and four-site cutover evidence remains historical. It
does not authorize a current publication, deployment or release-train claim.

## 2026-08-20 PU-007 owner decision — RETAIN

Core re-evaluated the local-artifact admission boundary against Core
`ca3501a1a7c60d712c1181c9da9b08b3f2a0436e` and the shared updater
`1e64357a2954e4512bfdb11d3ad9cf4515d3c1a0`.

The V1 filter
`ran_wp_github_release_updater_v1_core_reinstall_handoff` remains the sole
updater-to-WordPress admission seam for a Core-owned local artifact. Core's
`CorePackageExecutor` installs the request-scoped callback only around the
matching WordPress update operation. It requires the same package type,
installed identifier, action and unchanged prepared-artifact path before it
transfers custody. The selected updater runtime accepts only a
`ClaimedArtifact` returned through that exact filter, validates the matching
operation and path again, and otherwise rejects the earlier pre-download
result.

No supported source or current safety fact was found that the V1 seam cannot
represent. Core therefore selects **`RETAIN`**:

- preserve V1 as the only local-artifact admission seam;
- add no V2 hook, wrapper, facade admission method, compatibility period or
  parallel installer path; and
- keep artifact custody, final operation matching and fail-closed rejection in
  their existing owners.

PU-007 remains `NO-GO` to a V2 or parallel path. Reconsider `REPLACE` only when
a named supported source cannot use V1 safely and the missing safety fact is
proved. An approved replacement must delete the V1 hook, literal, callback,
direct claim construction, callers, tests and documentation in the same
coordinated Core/updater slice. It may not dual-run with V1.

This decision restores canonical Core authority for PU-007. It changes no
runtime code, public API, production type, persistent state, installation,
release or deployment, and grants no Phase 02 implementation authority.

## 2026-08-23 PU-007 owner decision — REPLACE IN PLACE

The provider-neutral updater hard cut supplied the reconsideration trigger
required by the August 20 decision. The selected neutral runtime cannot load or
accept the legacy `ClaimedArtifact` type because the two updater packages
conflict, and its pre-download boundary rejects an arbitrary earlier result.
Keeping the old filter would therefore leave branch and development updates on
an unavailable capability rather than preserve the retained safety contract.

Core and the selected updater replace that boundary in one coordinated slice:

- `ran_wp_release_updater_v1_core_artifact_handoff` is the sole request-scoped
  local-artifact filter;
- Core mints the updater-owned `TemporaryArtifact` capability only after its
  existing prepared-artifact checks;
- the updater accepts that capability once for the exact package type,
  installed identifier, `update` action, path and expected version;
- pre-unzip and staged-source checks, Core rollback timing, final cleanup and
  fail-closed rejection remain in their existing owners; and
- the legacy filter, `ClaimedArtifact` dependency, callback, fixtures and
  runtime callers are removed. There is no compatibility or dual-run period.

This is an identifier and custody-type replacement, not a second installer or
new release authority. It adds no registry, cache, persistent row, provider
dispatch or generic callback surface. The prior RETAIN record remains above as
historical evidence; it is superseded for current runtime and operational use.

## 2026-09-01 PU-007 security correction — REMOVE

Updater commit `dd693a9eec64c17369b0eacd9c1bb5a8794b78a3` supplied new
security evidence: the neutral handoff still allowed a Core-supplied
pre-download path to bypass updater-owned acquisition and verification. The
released `ran/wp-release-updater` `v0.1.0-beta.1` therefore removed
`TemporaryArtifact::forCoreUpdate()`, `TemporaryArtifact::acceptCoreUpdate()`
and `ran_wp_release_updater_v1_core_artifact_handoff`.

Core follows that correction in the same hard-cut migration:

- remove the neutral handoff filter, capability construction and transfer state;
- retain `PreparedArtifact::assertUnchanged()` and Core's request-local native
  offer for tracked-branch artifacts;
- let a matching native release target reject an earlier local pre-download
  reply rather than adding a bypass; and
- rely on the existing repository-source exclusivity guard to keep supported
  tracked-branch and native-release ownership disjoint.

The August 20 RETAIN and August 23 REPLACE IN PLACE records remain above as
historical rationale. Neither handoff is current runtime authority. Reconsider
a handoff only with a reviewed design that keeps acquisition and verification
inside the updater and does not trust an earlier local path.

## 2026-10-15 bounded provider-selection mutation authority

Ben's #409 decision reconsiders PU-002 and PU-017 only for implementation
switching after an uncertain native mutation. Their rejected receipt framework,
duplicate reservation ownership and exact-Reinstall rationale remain intact.
The new evidence is that ordinary native finalization can release the global
updater lock without proving the physical outcome. Lock absence cannot authorize
a provider switch or another affected native installation.

One optional marker in the existing GitHub selection row records the captured
generation, random owner, target and started phase. Core prospective installation
and the Release updater's private callbacks use the same checked CAS authority.
Every surviving marker refuses every new GitHub native mutation and selection
transition. Only captured-owner verified success after private cleanup clears it;
uncertainty, callback failure and process death require protected recovery.
Completion preserves revocation and survives provider availability changes.
This adds no table, Branch journal, automatic recovery or new receipt framework.
Installed combined qualification and explicit manual acceptance remain required.

## 2026-11-21 install on switch (#903)

### PU-037: the switch to Releases installs through WordPress

Switching from Branch to published releases installs the chosen release
through WordPress's native upgrader for that one package.

**Ruled out:** a switch that changes only the stored source (the 2026-11-16
fallback), and any Core installer, marker file, receipt, saga or stored switch
state.

**Accepted shape:**

- The registrar admits the package for this request only.
- The updater's exact-release filter offers the chosen release, with no refresh
  before the upgrade.
- The operator can choose the latest eligible release on the selected track or a distinct published release matching the installed version when one is found in the bounded listing. The chooser uses release metadata. Each install button confirms one exact release, which the updater verifies before replacing files. An unavailable selected release requires a new choice.
- One native upgrade runs.
- The source changes only on a verified install, inside the transaction that
  ends the install's custody.
- A refused or failed switch stays on Branch, and WordPress rechecks for
  updates at the end of the request.
- An uncertain or interrupted install keeps custody and uses the existing
  recovery.
- An older release is refused until the interface passes the "older is
  intended" argument after the operator confirms.
- A package whose `Updates` setting is Disabled or forced off by the site's
  configuration is refused; the operator sets Manual first.
- No failure message says the previous version was restored or implies a
  backup exists.

**Reconsider if:** WordPress gains a supported way to install one exact version
of one package; the completion can no longer stay inside the source
transaction; or PU-036 changes.

## 2026-11-22 interrupted native install hold release (#987)

### PU-038: in-place hold release, narrowed removal recovery, and own-lock fallback

An interrupted or uncertain GitHub native install or switch keeps the site-wide
hold on the existing GitHub selection record and classifies whether the owning
request recorded its end (`finished`) or never recorded completion (`started`).

**Ruled out or deferred:**

- Late Level B ownership checks (rejected: WordPress offers no hook between
  backup move and file copying, and requires a protocol change).
- Database named locks (rejected: false proof across reconnects and pooled
  databases) and arbitrary or shortened lock-age deletion (rejected: can delete
  another live operation's lock).
- Local file locks as cross-request proof (deferred unless killed-request holds
  become common in practice).
- A third "refused before any file changed" completion outcome (deferred: rare
  case, risks classifying a partly moved or stale backup as unchanged).
- Per-package hold storage (deferred to #1179).

**Accepted shape:**

- Readable managed targets are released in place on the package's own Booster
  page with one check for a `finished` hold or two confirmations (including that
  the install stopped) for a `started` hold, leaving the management record and
  settings unchanged.
- Targets that are missing, too damaged to register, or never managed keep
  removal verification on the GitHub provider page.
- `owner_tag` carries the owning request's `auto_updater.lock` token (omitted
  when WordPress owns the shared lock during automatic updates) so an
  unfinished hold's confirmed recovery frees only that exact lock row before
  taking `auto_updater.lock` normally; any other lock falls back to WordPress's
  inherited one-hour stale-lock reclaim without relying on external cron runs.

## 2026-11-27 identifiable Booster updater locks (#1180)

### PU-039: one lock-owner record beside `auto_updater.lock`

A request killed while holding `auto_updater.lock` blocked every Booster
package action for up to an hour, with no screen saying why. The owner decided
on 2026-11-27 that Booster's locks are identifiable through one lock-owner
record, and that the Branch case from 2026-11-21 uses the same record.

**Ruled out:**

- A second lock or reservation (PU-004).
- Carrying Booster data in the lock token: the token stays the Branch updater's
  WordPress-compatible value, so WordPress and the updater keep reading it.
- A lock-token field on the deployment attempt row: replaced by the shared
  record.
- Releasing a lock because of its age: elapsed time is not evidence that the
  owning request stopped.

**Accepted shape:**

- Every Booster mutation path takes the lock through
  `RAN\WordPress\WordPressUpdaterLock::acquire()` (or `run()`) with a specific
  operation code, which writes `ran_booster_updater_lock_owner` with the token,
  the operation and the start time, removes it on release, refuses live or
  malformed rows, and reclaims valid hour-old rows atomically. Callers that
  omit an operation code fall back to `package_operation`.
- The transactional acquisition writes the record in the same transaction, so
  the lock is not taken without it. Elsewhere a failed record write keeps the
  lock and only falls back to the hour-old reclaim.
- The record is written only while the lock row still holds the writer's exact
  token, through a locking read of that row, so a replacing owner cannot slip
  between the check and the write under READ COMMITTED. When the write finds
  the row no longer holds the token, the request does not own the lock: its
  acquisition fails and nothing runs.
- A record counts only while its token is the exact current lock row. A record
  left behind and a lock WordPress took for its own updates (PU-017) therefore
  never show an owner.
- The #987 hold and its recovery lock have different lifetimes. The hold lives
  in the GitHub selection record across requests until an operator releases it,
  and its `owner_tag` recovery (PU-038) stays separate from this record. The
  recovery request takes `auto_updater.lock` through
  `acquire_replacing_owner()` or `acquire()`, so while it holds the lock it is
  recorded like any other operation, and the record goes when it releases.
- Booster names a lock's operation and start time only when the recorded
  token is the holder that refused the action, read by the same query that
  refused it, and offers Release behind an explicit confirmation that the
  operation stopped. The form's nonce is bound to that token, and Release
  deletes only that exact lock row. Each acquisition clears any refusal left
  from earlier in the request, so a later success never names an old holder.
- Where it is named: any error notice on a Dashboard page rendered in the
  request that the lock refused, which covers refused manual Branch
  deployments, Unlink and Unlink and delete; a bulk action refused with
  `unavailable`, through the token in its signed result page; and a Check
  branch that returns `unable_to_check`, on the page that ran it. An in-page
  settings save keeps its page and moves the response's server-rendered owner
  notice beside its inline error; a later failure that names no owner removes
  it. GitHub adoption and access-profile delete answer through the signed interaction
  flow, or through a redirect that carries no token, so they show no owner yet
  (#1336).
- Activity pages offer no Release. A deployment attempt row holds no lock
  token, so nothing ties whoever holds the lock now to a stopped attempt.
- Update (2026-12-04): #1336 (PR #1484) and #1333 (PR #1486) subsequently
  landed lock-holder release on access-profile deletion and deployment-attempt
  detail.
- Persistent-state cost: one option row per site, not autoloaded, removed on
  uninstall.

## 2026-11-28 GitHub provider selection retired (#1253)

### PU-040: no GitHub selection record holds native-mutation state

#1342 and #1253 retire the GitHub provider selection. A plugin now
supersedes the bundled GitHub module for the request through
`ProviderRegistry::supersede_github()`, with no stored choice, approval or
generation (see `docs/provider-registration-and-coexistence.md`).

This supersedes the 2026-10-15 bounded provider-selection mutation authority,
and the parts of PU-038 and PU-039 that keep a hold in the GitHub selection
record. There is no selection marker, in-place hold, hold release or selection
transition to guard, and a queued GitHub attempt no longer asks the selection
whether it may run. Their rationale stays above as history. PU-039's lock-owner
record and its Release are unchanged; the GitHub adoption flow it names no
longer exists.

**Ruled out:** keeping the hold or its recovery as separate per-site state, and
any compatibility path for the retired selection row, which Booster leaves
unread (pre-release).

**Reconsider if:** Booster again stores which implementation supplies GitHub
across requests, or an uncertain native install needs a hold that outlives the
request that started it.

## 2026-11-28 Core's forked installer executor retired (#1238)

Core no longer keeps its own copy of the WordPress installer executor.
Prospective release installs and add-on installs now use Branch Updater's
`WordPressCorePackageExecutor`, the same executor tracked branches use, and
`PreparedArtifact` implements its `PreparedPackageArtifact` contract.
`CorePackageExecutor`, `CorePackageExecutionResult` and
`CorePackageExecutionFailure` are deleted.

PU-001 is unchanged: release and branch paths still keep their own discovery,
authority, durability, recovery and outcome owners. Its "Share only" list now
means Branch Updater's executor where it names `CorePackageExecutor`. The
2026-08-20 to 2026-09-01 PU-007 records above name `CorePackageExecutor` as
history.

The executor no longer refuses Multisite itself. Both callers refuse it before
they reach the executor, through `RuntimeSupport` in the prospective release
facade and `PackageMutationGuard` in the add-on installer.

**Ruled out:** patching the forked copy's child-theme `Template:` header and
case-variant root handling, and a thin Core wrapper around the shared executor.

**Reconsider if:** Core needs an install behaviour the shared executor cannot
provide without a Branch Updater release.

## 2026-11-29 install on return to Branch (#1273)

### PU-041: install chosen branch build on return to Branch

Returning a managed package from published Releases to Branch now mirrors
PU-037: the switch installs the chosen branch build rather than rewriting
source metadata while leaving release files on disk.

- **No metadata-only backdoor:** `Use branch` refuses while `Updates` is
  Disabled or forced off by `DISALLOW_FILE_MODS` (the operator sets Updates to
  Manual first), when Branch is paused, when the provider is unavailable or its
  `archive_api_version < 2`, or while the updater lock or an unresolved branch
  deployment attempt is busy. Broken or retired release configurations
  (`release_configuration_invalid`, `target_registration_failed`),
  `subdirectory_not_supported`, and `release_repository_conflict` still recover
  cleanly onto any reachable branch (Unlink remains the offline escape hatch).
- **Target branch choice:** The operator may keep the retained branch, name
  another valid branch, or leave the input empty to resolve the repository's
  default branch via `$provider->resolve_repository()` after verifying the
  stored stable repository ID.
- **Disposable preview archive (PU-024):** Step 1 preview downloads, validates
  (SSRF, HTTPS, 1-redirect, auth-strip, size limit, retry, subdirectory and
  WordPress/PHP compatibility), reads the package header version, and
  unconditionally cleans up the temporary ZIP in `finally`, sharing
  `AdmittedBranchHostAdapter::prepare_validated_archive()` with normal branch
  deployments. Step 2 binds the resolved branch, commit, versions and
  older-branch status in a SHA-256-signed confirmation nonce and requires an
  explicit consent checkbox when the branch version is older than the installed
  version.
- **Hook-collision fence (PU-007) and lock custody:** `ManagedReleaseTargetRegistrar::should_register_targets()`
  skips native release target registration on `POST admin-post.php?action=ran_booster_release_return_to_branch`,
  and a request-local admission map (`admit_return_to_branch` /
  `withdraw_return_to_branch`) lets `authorize_native_download()` and
  `fence_native_mutation()` pass `$reply` through only when the lock token
  matches the live `WordPressUpdaterLock` token and no native target is
  registered for that package. `NativeReleaseTrackingFacade::return_to_branch()`
  fails closed if a native target is registered, acquires
  `WordPressUpdaterLock::acquire('return_to_branch')`,
  executes through `BranchUpdater::for_admitted_attempt()` with double
  defense-in-depth on `selected_commit` and zero `DeploymentAttempt` rows
  (PU-003), and commits `ManagedReleaseStore::transition(..., branch:)` only on
  `'deployed'` while still holding the lock. A transition failure after files
  were replaced returns `'management_state_uncertain'` without claiming the
  switch succeeded. Programmatic `return_to_branch()` calls without
  `$confirmed_return` run preview before acquiring the updater lock and refuse
  downgrades by construction (`allow_older = false`).

**Ruled out:** keeping a metadata-only return path, creating a
`DeploymentAttempt` row for source switching, duplicating archive download and
validation code, or persisting the preview ZIP between preflight and execution.

**Reconsider if:** Branch Updater exposes a native switch-preview primitive
that supersedes the shared archive helper, or WordPress gains a supported
single-package branch-replacement seam.

## 2026-11-29 retire workflow-provisioning bot for standalone tag YAML (#1252)

### PU-042: replace automated workflow-provisioning bot with standalone tag-triggered `.github/workflows/release.yml` snippet

Core's automated release-workflow provisioning bot (`ReleaseWorkflowControls`,
`ReleaseWorkflowDisplay`, `ReleaseWorkflowPresenter`,
`ReleaseWorkflowProviderProjection`, `ReleaseWorkflowRequestController`, and
`RepositoryReleaseWorkflowManagementV3`/`V4` plus its DTOs, superseding PU-034's
initial-setup PR bot) is retired before 1.0 alongside `ran/booster-github-provider`
`1.0.0-beta.32`.

- **No remote write bot in Core or provider:** Booster no longer fetches remote
  template packs, creates setup branches, opens draft PRs, stores preview or
  setup-record state, or passes the 14-query-arg workflow PRG redirect payload.
  `LocalDataRemover` drops the retired `WorkflowAssistanceState` cleanup call
  cleanly without hardcoding retired provider option names in Core.
- **Standalone tag-triggered workflow UI:** Package settings → Releases keeps
  all read-only release readiness diagnostics and adds a compact, personalized
  `.github/workflows/release.yml` onboarding disclosure for GitHub
  repository-root packages only (omitted for non-GitHub providers and
  subdirectory packages).
- **Security and immutability posture:** The generated ~35-line workflow
  triggers only on `push: tags: ['v*']`, uses `permissions: contents: write`,
  pins `actions/checkout` to the reviewed 40-character commit SHA with
  `persist-credentials: false`, relies strictly on preinstalled `ubuntu-24.04`
  tooling (`git archive`, `unzip`, `php -l`, `gh`), validates the WordPress
  `Version` and `Update URI` headers (plugin main file or theme `style.css`),
  and publishes via draft→publish (`gh release create ... --draft --verify-tag`
  followed by `gh release edit ... --draft=false`) so GitHub seals immutable
  releases and SHA-256 digests when enabled. All interpolated repository, slug,
  header-file and branch inputs are strictly validated before rendering.
- **Copy + 1-click GitHub flow:** Reuses Booster's shared copy-snippet control
  (`views/copy-setup-snippet.php` / `ran-booster-secure-inputs.js`) for **Copy
  YAML** alongside a 1-click **Open in GitHub** new-file link targeting
  `.github/workflows/release.yml` on the validated branch (defaulting to
  `main`).

**Ruled out:** keeping automated PR-opening workflow setup, depending on remote
template packs or reusable `RocketsAreNostalgic/.github` workflows from user
repositories, or hardcoding retired provider option names in Core's uninstaller.

**Reconsider if:** a later release demonstrates a concrete operator requirement
that a copy-and-commit tag workflow cannot satisfy without automated repository
writes.

## 2026-12-04 updater unification, archive custody and debug capture (#1230, #1231)

The pre-1.0 right-sizing review (#1230) and Core alignment (#1231) recorded the
following updates while preserving the earlier rationale above:

- **PU-001 affirmed (`NO-GO`):** Booster will not merge release and branch
  deployment/finalization into one generic engine. Release and branch paths
  retain separate discovery, authority, durability, recovery, and outcome
  owners, sharing only bounded primitives (`PreparedArtifact`,
  `WordPressUpdaterLock`, `WordPressCorePackageExecutor`, `ran/updater-support`
  helpers, and bounded WordPress facts).
- **PU-010 reopened:** The earlier deferred decision ("Retain separate
  validators and compare them with the same hostile fixture corpus", to be
  reconsidered only when "Differential fixtures prove a small identical
  path/type iteration primitive that reduces security-sensitive duplication")
  reached its reconsideration trigger. Shared ZIP safety, path/type/policy
  validation, header reading, and temporary-archive primitives belong in
  `ran/updater-support` under the shared hostile fixture corpus, while release
  and branch callers keep their distinct package-root, source-identity, and
  trust policies.
- **PU-004 enforced:** The single-lock boundary (`auto_updater.lock`) applies
  across the release updater as well, retiring the per-target database lease in
  `ran/wp-release-updater` (`RocketsAreNostalgic/ran-wp-release-updater#213`).
- **Core archive custody & extension install alignment:** `ReleaseArtifactCustodian`,
  `PreparedArtifact`, `ExtensionInstaller`, and `AdmittedBranchHostAdapter`
  align with the unified updater bar: best-effort private permissions on
  temporary archives without rejecting ACL/setgid/Windows/non-`0600` hosts,
  supporting WordPress's `WP_Filesystem()` when `get_filesystem_method()` is not
  `'direct'`, and removing redundant post-install full-tree SHA-256 re-hashing
  (`ExtensionInstaller::installed_matches()`) once the pre-install archive
  passes `PackageArtifactLimit::resolve()`, streaming per-member size checks,
  8 KB plugin-header validation, and `WP_Upgrader` succeeds.
- **Setup fallback & debug capture:** `WpConfigSecretsPathWriter` stays for
  writable `wp-config.php` (2026-11-27 owner decision) with copy-paste
  `define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '...' );` instructions carrying
  the checked path for both setup and adoption when `wp-config.php` is not
  writable. `TemporaryDebugCapture` drops `SecretsFile`-grade POSIX locking and
  atomic temp-file custody in favor of a bounded temporary log file that retains
  the PHP exit guard, redaction, size caps, and symlink/foreign-file refusal.

## 2026-12-09 one-shot prospective release install (#1434)

### PU-043: one-shot download, verify and install alongside inspect-then-install

The Install form uses a metadata-first release check (#894): finding a repository
reads only the release listing, and nothing is downloaded until the administrator
presses Install. Without a one-shot path, pressing Install ran `inspect`
(download, verify and discard the ZIP) immediately followed by `install`
(download and verify the same ZIP again), transferring large release archives
twice with no operator review step between the two requests.

**Ruled out:**

- Replacing inspect-then-install globally: surfaces where an administrator
  reviews a specific release before confirming (for example the Review release
  dialog and Switch to Releases) still require the `v2:` expected-fingerprint
  continuity check between review and install.
- Keeping the inspection ZIP on disk between requests to avoid the second
  download (**PU-024 stands**): cross-request archive custody adds file lifetime,
  quota, expiry, crash cleanup and stale-offer invalidation risk.
- Accepting a previously downloaded local file path (**PU-007 stands**):
  acquisition and verification remain fresh and provider/updater-owned.
- Skipping or weakening verification when no prior fingerprint is supplied.

**Accepted shape:**

- **Additive provider capability (API 16 prep):**
  `RepositoryReleaseOneShotAcquirer::acquire_release_one_shot()` accepts the
  package type, resolved `RepositoryReference`, `provider_release_id`, `tag` and
  `channel` (no prior fingerprint) and returns a path-free
  `RepositoryReleaseOneShotAcquisition` pairing `RepositoryReleaseInspection`
  (carrying the freshly computed `v2:` fingerprint and verified package facts)
  with the single-use `RepositoryReleaseArtifact`. Providers that have not yet
  adopted the capability (including API 15 providers ahead of the `beta.55`
  Wave 2 Provider API 16 cut in `#1557` / `#1211`, after Strategy X on `#1472`
  kept Core on Provider API 15 through `beta.53` and `beta.54`) fail closed
  with `unsupported_provider` before repository resolution or mutation.
- **Additive prospective facade path:**
  `NativeProspectiveReleaseFacade::install_one_shot()` sits alongside the
  unchanged `inspect()` and `install()` methods, using a distinct
  `install_one_shot` nonce scope bound to package type, optional expected
  identifier and initial deployment policy so a reviewed-install nonce cannot
  bypass expected-fingerprint verification.
- **Preserved invariants (PU-007, PU-023, PU-024):**
  - Fresh single-request acquisition and full verification every time (live
    stable repository identity, exact release ID/tag/channel, single ZIP,
    digest, custody, package header, identifier and version checks), mirroring
    **PU-023**'s synchronous single-operation continuity without crossing a
    request boundary.
  - Core cross-checks the returned inspection evidence against the requested
    `release_id` and `tag`, validates the `v2:` fingerprint grammar, and verifies
    exact version, package-root and main-file agreement with the artifact inside
    the same `try`/`finally` custody fence before taking `WordPressUpdaterLock`.
  - Installation reuses the exact `install_exact()` path: `WordPressUpdaterLock`,
    `ReleaseArtifactCustodian`, `WordPressCorePackageExecutor`, new target stays
    inactive, partial or uncertain outcomes never claim adoption, and temporary
    bytes are cleaned up or discarded in `finally` (**PU-024**).
  - Verification failures install nothing, return closed failure/check codes
    (`rejection_reason`), and log closed codes only (never raw text or secrets).
  - Success returns `identifier`, `version` and the acquired `v2:` `fingerprint`.
  - Zero new persistent state.

**Reconsider if:** a surface requires cross-request operator confirmation before
mutation (which must use inspect-then-install instead of one-shot), or Provider
API 16 consolidates `RepositoryReleaseAcquirer` and
`RepositoryReleaseOneShotAcquirer` at the `beta.55` Wave 2 coordinated provider
cut (`#1557` / `#1211`; Strategy X on `#1472` kept Core on Provider API 15
through `beta.53` and `beta.54`).
