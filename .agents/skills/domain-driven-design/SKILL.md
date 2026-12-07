---
name: domain-driven-design
description: Plan and review RAN Booster capabilities, refactors and boundaries using Domain-Driven Design framed for PHP, WordPress and Booster's strict low-concept-count policy.
---

# RAN Booster Domain-Driven Design

Use this skill when scoping a new capability, reviewing a monolith split,
resolving cross-issue invariant conflicts or evaluating provider, storage or
lifecycle contracts in RAN Booster.

## Upstream foundation — integrated and self-contained

This skill is a self-contained RAN Booster adaptation of the
`domain-driven-design` skill from `sickn33/agentic-awesome-skills`. It has no
runtime dependency on a separately installed workstation or user-scoped skill,
and it replaces generic cross-skill routing tags with Booster's concrete docs
and constraints.

Current upstream provenance:

- Source: `github.com/sickn33/agentic-awesome-skills`
- Skill: `skills/domain-driven-design/SKILL.md` (blob `a78cce62afefc8e69a4d6d09b170463cfb31fcc4`)
- Deliverables reference: `skills/domain-driven-design/references/ddd-deliverables.md` (blob `49eeeae160f2a59eebe988dc4256ae6d13380e06`)
- Immutable upstream commit: `aa71e76eb90480d1d734be7605975306ff8e6344`

## Use this skill when

- Scoping a new operator capability or lifecycle transition (for example,
  adoption flows, rollbacks, credential retirement or machine interfaces).
- Evaluating whether a proposed class split follows a real ownership boundary
  or merely cuts a large file by line count.
- Auditing cross-issue overlaps or invariants across Package management, Git
  provider integration, Branch deployment, Release tracking or Portability.
- Deciding whether a proposed abstraction earns its production-line and
  concept-count cost under `AGENTS.md`.

## Do not use this skill when

- The task is simple CRUD, localized CSS/layout cleanup, i18n regeneration or
  straightforward test/asset hygiene with no domain invariant at stake.
- You only need a localized bug fix whose boundary is already clear.
- Using DDD would rationalize adding speculative layers, DTOs, repositories or
  command buses for a simple problem.

## Booster viability and framing (PHP + WordPress)

Apply the upstream viability check before reaching for heavy patterns:

- **Strategic modeling is justified:** Booster meets two viability criteria —
  complex lifecycle rules (Branch vs. Releases, WordPress upgrader limits,
  provider anti-corruption) and critical auditability/invariants (repository
  exclusivity, unknown-privacy fail-closed, post-mutation recovery).
- **Tactical patterns apply selectively inside existing classes:** Prefer
  narrowing types, enums and cohesive methods on existing domain objects (such
  as `Package`, `DeploymentAttempt` or `ManagedRepository`) over adding new
  wrapper types. Respect `AGENTS.md`'s strict restriction on production LoC and
  concept count.
- **Evented architecture is not justified by default:** Durable migration and
  switch sagas are explicitly rejected by `PT-004`
  (`docs/portability-decision-register.md`) and `PU-037`
  (`docs/package-update-orchestration-decision-register.md`), generic
  release/branch engines, exact-Reinstall receipt frameworks and widened branch
  attempts are rejected by `PU-001`–`PU-003`, and event sourcing or generic
  CQRS command buses do not clear `AGENTS.md`'s low-concept-count policy (with
  generic command buses excluded by `docs/enhanced-admin-interactions.md` and
  `docs/characterization/core-v3-c2-c3-operator-journey-map.md`) unless a named
  reconsideration trigger and new evidence arise.

## Procedure

1. **Ground in Booster's map first.** Read
   `docs/domain-boundaries-and-glossary.md` plus the relevant decision register
   (`docs/package-update-orchestration-decision-register.md`,
   `docs/portability-decision-register.md`) and live source code before
   judging an issue or PR. Flag stale issue descriptions against current `main`.
2. **Classify the work.** Place each issue or proposal in its real bucket:
   - **Boundary-following decomposition** (follows a real context or read/write seam);
   - **Mechanical / file-size split** (risks scattering one invariant across files);
   - **Invariant / rule extraction** (hardens identity, state or transaction boundaries);
   - **New capability or lifecycle** (requires the 3-scenario walk before sizing);
   - **Boundary / ACL hygiene** (provider contracts, trust boundaries, Core-vs-provider leaks);
   - **DDD-neutral hygiene** (leave alone; don't force DDD onto it).
3. **Check invariants at the scale where they hold.** In WordPress/MySQL,
   check whether a rule spans multiple rows (`SERIALIZABLE` / locked reads),
   crosses WordPress's non-transactional filesystem boundary (files changed
   before a DB commit or lock release), or spans two stores (DB options/tables
   + POSIX secrets file).
4. **Run the 3-scenario walk for every new capability or cross-store write.**
   Use the checklist in `docs/domain-boundaries-and-glossary.md`:
   - *Success* (owner, identity, truthful claim);
   - *Stale request or concurrent change* (fresh checks under lock, idempotence vs. conflict);
   - *Interruption after files or a first store change* (what remains unknown, safe next step, no unsafe retry).
5. **Present choices plainly.** Explain what the issue is, what "correct" looks
   like for an operator, where ambiguity sits, concrete options evaluated
   against **KISS** and **Pareto (80/20)**, and a clear recommendation.

## Deliverables checklist (use only what the stage requires)

- **Strategic:** bounded context map and ownership; ubiquitous language
  glossary (`docs/domain-boundaries-and-glossary.md`); recorded boundary
  decisions in the decision registers or governing issues.
- **Tactical:** explicit aggregate/transaction boundaries (what must commit
  together vs. best-effort post-commit); narrowed identity and state contracts
  without speculative wrapper types; verified negative tests on each invariant.
- **Evented (only when explicitly triggered):** command/query separation
  rationale; schema versioning policy; compensation matrix; projection rebuild
  strategy.

## Output requirements

When running a DDD review or capability walk, return:

- **Scope and assumptions** (exact commit/baseline checked, plus any staleness);
- **Current stage** (strategic, tactical or evented);
- **Explicit findings or artifacts** (boundaries, conflicts, concrete code citations);
- **Open risks, options (with KISS/Pareto lens) and recommended next step**.
