# RAN Booster documentation

This directory is the canonical home for current-truth RAN Booster contracts,
decision registers, and operator/extension references. Edit documents in place
to reflect current behavior; do not append `#NNN` patch logs, lane assessments,
or characterization dumps.

## Active operator & integration guides

- [Package update orchestration](package-update-orchestration.md): Branch vs.
  Releases workflows, release readiness gates, switching, and
  [archived Release Deployments replacement](package-update-orchestration.md#archived-release-deployments-add-on).
- [Deployment execution](deployment-execution.md) and
  [Deployment activity reporting](deployment-activity-reporting.md): webhook
  intake, worker execution, recovery, and Activity evidence.
- [Core self-updates](core-self-updates.md): how Booster updates itself.
- [Settings](settings.md) and
  [Troubleshooting & support contract](troubleshooting-support-contract.md):
  general preferences, credential storage, diagnostics, and support reports.
- [Transporter dashboard walkthrough](operator-journeys.md) and
  [Transporter Blueprint reference](portability-briefcase.md): export,
  protected credential transfer, apply, recovery, and
  [WP Pusher migration](operator-journeys.md#migrate-retained-wp-pusher-packages).
- [Choose GitHub support](github-provider-replacement.md): reviewing a
  replacement GitHub provider and returning to bundled support.
- [Translating RAN Booster](translating.md): creating, building, testing, and
  submitting PHP and JavaScript translations.

## Active architecture contracts & decision registers

- [Domain boundaries, developer glossary and capability checklist](domain-boundaries-and-glossary.md):
  Booster's five bounded contexts, developer vocabulary, Branch vs. Releases
  adoption matrix, and the three-scenario capability-planning checklist.
- [Package update orchestration decision register](package-update-orchestration-decision-register.md)
  and [Portability decision register](portability-decision-register.md):
  rejected/deferred designs and named reconsideration triggers.
- [Provider extension contract](provider-extension-contract.md),
  [RepositoryWebhookLifecycle v4](../RAN/RepositoryProvider/RepositoryWebhookLifecycle.php),
  [Custom Git vendors](custom-git-vendors.md), and
  [Portability API](portability-api.md): public provider, live stateless
  webhook-lifecycle, and portability seams.
- [Provider-owned repository-webhook fitness](characterization/provider-owned-repository-webhook-fitness.md):
  historical v3 characterization evidence (call/byte/timeout ceilings and
  rejected shapes) retained until `#1714` consolidates webhook docs;
  [RepositoryWebhookLifecycle v4](../RAN/RepositoryProvider/RepositoryWebhookLifecycle.php)
  is the sole live v4 stateless authority (the webhook section in
  [Provider extension contract](provider-extension-contract.md) is stale
  pending `#1714`).
- [Administration composition contract](admin-composition-contract.md),
  [Enhanced admin interactions](enhanced-admin-interactions.md),
  [Feedback policy](feedback-policy.md), and
  [Notice placement](notice-placement.md): Admin Shell continuity, component
  package rules, action placement, and feedback semantics.
- [Runtime dependency packaging policy](runtime-packaging-policy.md),
  [Installed package folder identity](installed-package-folder-identity.md),
  [PHP standards coverage](php-standards-coverage.md), and
  [CI architecture](ci-architecture.md): build, packaging, analysis, and CI
  boundaries.
- [Multisite groundwork](multisite-groundwork.md): single-site quarantine
  boundaries and deferred one-network design constraints.

## Upcoming 1.0 documentation restructuring

Ahead of `1.0.0-rc.1` (tracked in
[#1714](https://github.com/RocketsAreNostalgic/ran-booster/issues/1714)),
this flat directory will be reorganized by audience into `docs/guide/` (site
operators), `docs/extensions/` (provider and add-on authors), and
`docs/architecture/` (contributors and decision registers), retiring
overlapping pre-1.0 baselines (`provider-registration-and-coexistence.md`,
`canonical-secret-policy-characterization.md`,
`secret-boundary-characterization.md`, and remaining `implementation/` and
`characterization/` holdovers).
