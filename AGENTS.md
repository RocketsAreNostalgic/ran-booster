# RAN Booster Agent Guidance

This directory is an independent nested Git repository. Run commands from here and preserve
unrelated work.

## Critical: nothing from a local machine goes public

Treat everything on GitHub as public: PR and issue titles and bodies, comments, reviews, commit
messages, branch names, release notes, source, and docs. Editing a post doesn't remove the old text.

- **Never include** a real path from your machine (`/Users/...`, `/home/<name>/...`, `C:\...`,
  `file://...`, a worktree, or a temporary folder), a computer or login name (GitHub usernames are
  fine), a local site's name or URL (plain `localhost` is fine), or a link that only opens on one
  machine (`t3-thread://...`). This includes pasted commands, test output, and screenshots.
- **Write instead** a path inside the repository, or `/path/to/ran-booster` if it has to be absolute.
  To link to a file, use its full `https://github.com/...` address at a commit.
- **Check before you commit or post.** Search the exact text for your home folder, login name, and
  local site names, then run this on it:

  ```sh
  grep -nE '/Users/|/home/|file://|t3-thread:|Local( |%20)Sites|/private/tmp|/var/folders|[A-Za-z]:\\|\.local([^[:alnum:]_-]|$)'
  ```

  Don't go ahead until every match is gone or is a made-up example. Reviewers check the PR's title,
  body, comments, and commit messages as well as the diff.
- **If something is already public,** edit the post, or fix the file in a new commit. Never rewrite
  pushed history. Then tell the owner. Pass this rule on to every agent you brief.

## Working model: one primary checkout, owner-named lanes

- **Default single lane:** Runs inside a local WordPress dev site (PHP/CSS apply immediately; JS
  needs `pnpm ui:build`). Work on one short-lived branch off latest `origin/main`
  (`<type>/<issue>-<slug>`), merge or abandon it before starting another, and prefer one open PR at
  a time unless directed otherwise.
- **No unrequested clones/worktrees:** Never create extra clones, accumulator/integration branches,
  stacked PRs, or auto-worktree sessions. Report unexpected local worktrees or branches without
  reusing, switching to, or deleting them.
- **Owner-named parallel lanes:** Exist only when the owner names them in their own words (session
  or governing issue) with issues and owned files; at most one extra lane unless the owner names
  more (sibling repos follow their own rules). Each extra lane is one linked worktree and one
  short-lived branch off current `origin/main`, created via `git worktree add` outside this plugin
  directory and any WordPress site tree. Enforce strict file-disjoint ownership (stop and ask on
  overlap), open a separate PR against `main`, verify with local gates and CI (archive/install
  proofs), and remove both worktree and lane branch on merge/abandon (`git worktree remove`,
  `git worktree prune`, then delete the branch) and report it.
- **Reviewer detached worktree:** A PR reviewer may use one temporary `git worktree add --detach`
  outside this plugin directory and any WordPress site tree (no commits/branches) and must remove it
  when done.
- **Release-only site & Workbench:** Test published artifacts only on the separate release-only test
  site (release ZIPs only; never check out source there). The nested Workbench is `main`-only with
  one canonical working tree; follow its `AGENTS.md` and never create a second Workbench checkout.

## Quality gates, standards & tooling

- **Required local gates:** Run `composer check` (`lint:syntax`, `standards`, `analyze`,
  deterministic tests, i18n/generated-state, Admin Shell; never include mutating `standards:fix`)
  and `pnpm check` locally before opening a PR. CI verifies green local results; never push
  repeatedly to debug CI. Never delete a leftover local `build/` directory without owner say-so
  (`ProductionAnalysisCoverageTest` excludes `build/`). Runtime-affecting work also runs the focused
  WordPress/archive CI proof.
- **Node & pnpm pinning:** Requires Node `24.21.0` and the exact `pnpm` pinned by `packageManager`.
  Confirm `node --version` and `pnpm --version` before blaming checks; provision once and run
  `CI=true pnpm install --frozen-lockfile` if absent. Never set `pmOnFail=ignore`, weaken signature
  verification, or use `HUSKY=0` to bypass bootstrap failures.
- **Standards & PHPStan:** Uses the RAN `wordpress-plugin` profile (`ran/coding-standards` 1.x via
  `RANWordPressPlugin`, `@rocketsarenostalgic/quality-config`), locked to reviewed revisions — never
  replace with floating state or weaken Booster's local gates (WP/PHP support, `RAN\` namespace,
  text domain, admin-shell parity, asset tests, release verification). PHPStan level 8 covers all
  shipped Core PHP (`release-files.txt`, verified by `ProductionAnalysisCoverageTest`) plus all
  `scripts/` and `tests/` PHP automatically. `phpcs:disable` is limited to the exact global-variable
  diagnostic on caller-bound views; all other maintained-code allowances must use an
  occurrence-specific annotation naming the exact diagnostic and contract; XML exclusions retain
  only the parity-checked generated Admin Shell binding. See `CONTRIBUTING.md` and
  `docs/php-standards-coverage.md` for pinned revisions, `#167` naming cohorts, PHPStan fixture
  isolation (`PHPSTAN_DEVELOPMENT_PROCESSES=2|4`), exact-file exemptions, focused Level 9 checks,
  and `core-updater-proof.php` allowances.
- **Admin UI components:** Use `@wordpress/ui` for every component replacement unless the owner
  expressly authorizes an exception (appearance approval does not authorize another package). Record
  the public export, exact package version, and runtime; preserve native fallbacks without claiming
  adoption. Read the component-package section of `docs/admin-composition-contract.md` first.

## Architecture, security & low-concept-count invariants

- **Scope & evidence:** Work from an accepted public request/issue, inspect code/tests first, record
  concrete verification, and never invent private context. Use bounded subagents without obscuring
  ownership. Never treat unavailable `../ran-starter-plugin` as a standards authority.
- **Production LoC & concept count (KISS):** Treat production LoC and concept count as a strict
  reviewed restriction. Report production, test, and doc deltas separately (test/doc deletions never
  offset production growth). Before adding Core production code, state the Core-owned invariant,
  rejected smaller alternatives, and projected production-LoC, concrete-type, public-seam, and
  persistent-state delta. Never add a service, DTO, registry, or facade for a hypothetical consumer.
  Default to subtracting, reusing, and deduplicating (80/20 — net growth requires a concrete
  security, bug-fix, perf, or user-visible reason); never shift complexity sideways via
  pass-through trampolines or closure-bag splits just to shrink a single file.
  Judge concept count by **net** concrete-type and seam delta, not a blanket ban on internal
  helpers. Unconditionally—for **all** new or newly extracted `@internal` helpers and
  collaborators, whether claiming subtraction or convergence—never take by-reference mutable
  state-bag parameters (e.g. `&$status`, `&$descriptor`), never pass mutating callbacks or mode
  flags to steer divergent callers, and never pass `> 2` host-state closures (closures that read
  or mutate caller state; ordinary injected dependencies such as clocks, capability checks, or
  WordPress readers do not count) or capture `> 2` host-state values across closures; existing
  `@internal` classes do not require unrelated refactors until reworked. A cohesive `@internal`
  helper or collaborator counts as net subtraction, not bloat, **only** when it also delivers a
  net production-LoC and concept reduction without increasing call-stack depth or retaining 1-to-1
  forwarding wrappers (including test-preservation shells), with callers invoking the single owner
  directly. This full `@internal` / collaborator discipline must be mirrored into the satellite
  updater `AGENTS.md` files (`ran-updater-support`, `ran-wp-branch-updater`,
  `ran-wp-release-updater`).
  New helpers or primitives in `ran-updater-support` require `>= 2` live runtime consumers across
  the core and updater stack. Net-subtraction cross-repo extractions may add `+X` in a shared library
  only when paired with a named Core deletion `-Y` verified at whole-product (`Core + Updaters`)
  NCLOC for **both** de-duplicated (`Y > X`) and shipped (`Y > 2X` when mirrored into
  `ran-wp-release-updater/src/Dependency/`) totals (`PU-021`); paired `-Y` Core deletions promised
  by an extraction must complete in the lockstep adoption PR (any deferral requires explicit
  maintainer approval and a tracked follow-up issue). For cross-package adapters over
  `ran-updater-support` primitives, `<= 1` thin adapter layer is a strict ceiling (not an exemption
  from the ban on 1-to-1 forwarding wrappers in subtraction refactors), and any additional layer
  must own a distinct persisted or cross-runtime invariant. Keep execution engines separate where
  required (`PU-001`), but align identical cross-cutting operational failure semantics (shared
  locks, archive cleanup, ZIP validation, upgrader cleanup, diagnostics) rather than letting paths
  drift into conflicting behavior; justify those safety-critical or convergence unifications
  explicitly on correctness/convergence grounds under the budget gate rather than misclassifying
  them as `-Y > +X` net subtraction. Enforce exact line-level deltas at implementation and
  merge—not to block lightweight scope spikes or single-pair prototypes—and actively retire any
  seam once its consumer is removed.
  **Pre-implementation LoC budget gate:** Before coding any PR projected to exceed **`+100` net
  production NCLOC** (or **`+400` net test NCLOC**), **any `perf` change exceeding `+50` net
  production NCLOC**, or **any work that would exceed an already-approved feature budget**, stop
  and obtain explicit maintainer sign-off with receipts: exact projected prod/test NCLOC delta, why
  simplifying existing code cannot solve it, and — for `perf` — a measured before/after benchmark
  on a representative production setup (e.g. warm OPcache, not cold-only micro-cases) proving the
  gain justifies the complexity. Lightweight spikes and prototypes used to size the change or
  gather these receipts are allowed before sign-off; do not open the implementation PR from them
  until it is given. Once a feature's projected budget is approved, proceed without re-gating
  unless implementation exceeds it. Adding `0` new concrete types never exempts net growth poured
  into existing files.
- **Secrets & disposable-site safety:** Never commit or print PATs, Bitbucket tokens, webhook
  secrets, the site-owned secrets sidecar, logs, `vendor`, or `node_modules`. Any change touching an
  auth header, token prefix, or secret-bearing field must satisfy the 4-layer Credential &
  Auth-Header Non-Leakage checklist in
  `.agents/skills/code-review/references/booster-code-smells.md`. Before any disposable-site force
  install, uninstall, or delete proof, verify the marker, `ABSPATH`, `WP_CONTENT_DIR`, site URL, and
  exact target path from the intended site root; never mutate a symlinked or shared dev checkout.
- **Provider & extension boundaries:** Keep GitHub and Bitbucket behind provider contracts
  (`docs/provider-extension-contract.md`). Extend admin surfaces only through documented
  WordPress-native actions/filters or the bounded public add-on tab registry (no generic
  slot/whole-view replacement); Core owns routes, base rows, normalization, and rendering; external
  add-ons own capability- and nonce-checked `admin_post_*` mutations.
- **Stateless webhook management:** Core owns the fixed control surface under
  `RAN\Admin\WebhookManagement`, resolving `RepositoryWebhookLifecycle` v4 (`upsert`, `check`,
  `ping`, `delete` matched verbatim by callback URL, alongside `WebhookNormalizer`) and reusing
  Core's existing admin-interaction services. Store only minimal per-repository passive verification
  (`last_verified_at`, `last_verified_secret_id`) and Booster-created signing-secret provenance — no
  remote hook IDs, no installation ledger, no provider UI/routes/schemas, and no restored Assisted
  Hooks adapters, coexistence markers, notices, bridges, or dispatch branches; any persisted-record
  migration requires concrete retained-state justification.
- **Decision registers & Release API:** Review
  `docs/package-update-orchestration-decision-register.md` before reopening update orchestration and
  `docs/portability-decision-register.md` before changing Transporter/Portability/migration (keep
  Core source-agnostic; never reopen rejected designs without their named reconsideration trigger
  and new evidence). Preserve the Prospective Release API boundary: inspection downloads, verifies,
  and discards the exact ZIP; installation freshly reacquires it; the shared updater owns
  custody/verification, WordPress Core owns installation, new targets stay inactive, and
  partial/uncertain outcomes never claim adoption.
- **Releases:** Read the shared
  [RAN Release Please skill](https://github.com/RocketsAreNostalgic/.github/blob/main/.agents/skills/release-please/SKILL.md)
  (fetch via GitHub if absent locally); keep `RELEASE.md` authoritative. Release Please owns
  version/changelog/release-PR/tag/draft lifecycle; the pinned shared Profile B workflow owns exact
  successful-main admission and tested Core ZIP promotion (no local candidate markers or second
  version engine).

## Documentation & inline comments

- **Current-truth docs:** Edit docs in place to describe current truth; never append `#NNN` patch
  logs, lane assessments, or characterization dumps into `docs/`.
- **Inline comments (touched-file rule):** Whenever you touch a file, add missing file
  preambles/docblocks on that file and any modified public/substantive symbols, and update stale
  ones; no bulk cosmetic sweeps across untouched files.
  - **PHP (`RAN/`):** Crisp 1-sentence intent + invariant summary on public contracts
    (`RAN\RepositoryProvider\*`, `RAN\Extension\*`, `RAN\AddOn\*`, `AdminAddOnTab`) and substantive
    orchestrators/services; `@param`/`@return` only when narrowing beyond native PHP 8.3 types
    (PHPStan shapes/generics, keeping `ran/coding-standards` WPCS spacing — never restating
    `string`/`bool`/`void`); explicit `@throws` on boundary methods callers catch; skip redundant
    `@var`/`@inheritDoc` boilerplate where PHP 8.3 typed class constants or `#[Override]` already
    carry the contract, and skip boilerplate on tiny DTOs/enums/private helpers.
  - **JS (`assets/*.js`, surviving post-HTMX modules only):** Brief module-header comment stating
    ownership and DOM/event contract, plus JSDoc on shared/exported helpers where parameter or
    payload shapes aren't obvious (skip boilerplate on inline handlers and retiring pre-HTMX state
    machines).
  - **CSS (`assets/ran-booster/*.css`, `assets/ran-booster-*.css`):** Brief 3–6 line file preamble
    stating owning context/surface, load-order dependencies, and any WordPress Core override
    boundary; section/block comments only where non-obvious — documenting what a block is for,
    cascade/specificity/WP-admin gotchas (e.g. `[hidden]` precedence, `#TB_window` scoping,
    `forced-colors`, RTL), and special handling.

## Commits, pull requests, merges & issues

- **Commits:** Conventional Commits (`<type>[scope]: <desc>`, imperative, lowercase, no trailing
  period, <=72 chars; blank line + 72-char body + `Refs #NNN`/`Closes #NNN`). Use `feat`/`fix` only
  for user-visible changes (`feat`, `fix`, `perf`, `revert` enter release notes); lint, tests,
  tooling, and dev deps use `style`, `refactor`, `test`, `build`, or `chore` (e.g.
  `build(deps): ...`). Amend unpushed mistakes; never rewrite pushed history.
- **PRs & review:** Title is a Conventional Commit <=64 chars (` (#NNNN)` appended on squash). Body
  follows `.github/pull_request_template.md`, opens with a plain-English `## Why` section, states
  the intended merge method, and puts `Closes #NNN` in the PR body for squash merges. Every PR
  requires independent agent review after opening against exact base/head SHAs; resolve or
  disposition every finding before merge.
- **Merging (owner-only):** Agents never merge without explicit owner authorization for that
  specific PR (including Release Please PRs). Present the PR, base/head SHAs, merge method, checks,
  and risks. Prefer **Squash and merge** for ordinary PRs; use a regular merge commit for
  history-preserving or owner-directed integration PRs; **use Create a merge commit (never squash or
  rebase) for Release Please `chore(main): release ...` PRs** per
  [RELEASE.md](RELEASE.md#merge-method-for-booster-release-proposals). Never rebase-merge. Before
  the first merge of a batch, confirm `main`'s latest `quality.yml` push run
  (`gh run list --workflow quality.yml --event push --branch main --limit 1 --json status,conclusion,headSha`)
  is `completed`/`success` at current `origin/main`; never merge onto red `main` (except an
  owner-authorized fix). File-disjoint PRs may merge back to back; overlapping PRs merge latest
  `origin/main` and rerun gates first. If a batch turns `main` red, stop merging, report to the
  owner, and diagnose before anything else merges. Auto-merge stays off unless the owner enables it
  for a specific reviewed head SHA; switch auto-merge off before pushing and get the new commits
  reviewed before re-enabling (never use it on Release Please PRs).
- **Issues & authorisation:** Titles `type(scope): imperative summary` (aim <=80 chars, max 100)
  with labels/milestone. Never include credentials, private repo/site identities, Dex task IDs, or
  vulnerability details (use `SECURITY.md`) in source, docs, commits, PRs, issues, or release notes.
  Tracking-only / "no implementation dispatched" issues need owner authorization (confirmed
  presentation-only CSS/spacing defects may proceed); never close issues, clear holds, run
  `dex sync`, or mass-complete work without owner direction.

## Agent skills, Blacksmith AI & attribution

- **Single source & skills:** This file is the single source of agent policy; never commit
  `CLAUDE.md` or `.claude/` (hide local shims in `.git/info/exclude`). Repository skills:
  `.agents/skills/code-review` (with `references/booster-code-smells.md`),
  `.agents/skills/domain-driven-design`, `.agents/skills/code-simplification`, and
  `.agents/skills/accessibility-engineering`; plus
  `ran-booster-workbench/.agents/skills/ran-booster-dex` and the shared RAN Release Please skill.
  Required triggers: every PR review runs `.agents/skills/code-review/SKILL.md` +
  `references/booster-code-smells.md`; any lane/PR touching `views/`, `assets/`, or rendered admin
  UI runs `.agents/skills/accessibility-engineering/SKILL.md` (author + reviewer); any non-trivial
  lane (`> ~100` changed lines or touching a `>500`-line file) runs a scoped
  `.agents/skills/code-simplification/SKILL.md` pass on its diff before opening the PR.
- **Blacksmith AI prohibition:** Blacksmith is approved only as GitHub Actions runner infrastructure
  where a workflow explicitly selects a Blacksmith runner. Never invoke, tag, enable, or use
  Blacksmith [code]smith, `@codesmith-bot`, Autofix, CI Tuning, Testbox agents, or any Blacksmith AI
  feature; inspect CI logs directly (cost-control requirement).
- **AI tools are tools, not authors:** Never add `Co-Authored-By`, `Generated with`, or any AI
  attribution to commits, PRs, issues, reviews, release notes, or docs. Commits carry only the human
  maintainer's identity; brief other agents the same way.
