# RAN Booster documentation

This directory is the canonical home for durable Booster documentation and
sanitized Booster-specific evidence.

## Operator journeys

- [Archived Release Deployments replacement path](package-update-orchestration.md#archived-release-deployments-add-on):
  current Core controls, retired public contracts and retained-installation custody.
- [Choose GitHub support](github-provider-replacement.md): review a replacement,
  approve compatible credential access, resolve paused states and return to bundled.
- [Transporter dashboard walkthrough](operator-journeys.md): select/export,
  optional protected credential transfer, destination review, apply and recovery.
- [Migrate retained WP Pusher packages](operator-journeys.md#migrate-retained-wp-pusher-packages):
  prerequisites, adoption, exact source-row cleanup and operator-owned uninstall,
  with links to the maintained Migrator guide.
- [Transporter Blueprint reference](portability-briefcase.md): detailed format,
  credential choices, comparison and supported-operation boundaries.

The Core journeys describe published
[v1.0.0-beta.37](https://github.com/RocketsAreNostalgic/ran-booster/releases/tag/v1.0.0-beta.37).
Core beta.36's bundled-only GitHub behavior is retained as historical context.
Published [Migrator v0.1.0-beta.11](https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator/releases/tag/v0.1.0-beta.11)
requires Portability API 4 and Admin Interaction API 3 and has automated
released-host certification against immutable Core beta.37. Publication and
certification do not establish a fresh installed migration or manual acceptance.
Check the guides' status notices and prerequisites before migration.
Verified exact export, selected existing-target/release-source Blueprint execution,
reconciliation, Abilities and whole-site V3 remain outside this delivery.

## Technical references

- [Domain boundaries, developer glossary and capability checklist](domain-boundaries-and-glossary.md)
  records Booster's five bounded contexts, developer terminology, Branch vs.
  Releases adoption matrix and the three-scenario capability-planning checklist.
- [Administration composition contract](admin-composition-contract.md) covers
  Admin Shell continuity, page-local navigation, supported extension surfaces
  and [action placement](admin-composition-contract.md#action-placement).
- [Feedback policy](feedback-policy.md) sets where action results appear: busy
  state, snackbar success, persistent inline failure, and the producer inventory.
- [Translating RAN Booster](translating.md) explains how to create, build, test,
  and submit PHP and JavaScript translations.
- [Runtime dependency packaging policy](runtime-packaging-policy.md) records the
  authority split between the Composer lock, Booster's shipped package-surface
  policy, and the release builder/verifier.
- [Multisite quarantine evidence](evidence/multisite-quarantine-2026-07-28/README.md)
  is retained proof output, not a restore fixture.
- [Multisite groundwork](multisite-groundwork.md) records the initial one-network
  planning target, ownership and authority boundaries, deferred implementation
  sequence, and qualification required before changing single-site admission;
  its current-source baseline includes the existing Settings and Overview homes.
- [Core V3 C2-C3 operator-journey map](characterization/core-v3-c2-c3-operator-journey-map.md)
  freezes the post-C1 request, operation, readback and page boundaries and the
  only bounded follow-up packets currently proposed for the two admin hotspots.
- [Provider registration and coexistence](provider-registration-and-coexistence.md)
  preserves the historical Provider API 15/beta.36 released baseline; use the
  replacement operator guide above for beta.37's selection flow.

Core architecture, release, portability, and security contracts remain in the
named documents beside this index.
