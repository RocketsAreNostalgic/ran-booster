# RAN Booster Agent Guidance

This directory is an independent nested Git repository. Run commands from this
directory and preserve unrelated work.

## Working model: one primary checkout, owner-named lanes

This checkout is the primary development checkout. It runs inside a local
WordPress development site, so PHP and CSS edits are visible there immediately;
JS asset changes need `pnpm ui:build`. Keep delivery overhead low: every extra
branch, worktree and CI round costs reconciliation work the maintainers pay for.

By default there is one lane, this checkout:

- Work on one short-lived branch off the latest `origin/main` at a time, named
  `<type>/<issue>-<slug>`. Merge or abandon it before starting another. Prefer
  one open pull request at a time unless the owner directs otherwise.
- Do not create extra clones, accumulator or integration branches, or stacked
  pull requests, and do not use tooling modes that create worktrees on your
  behalf. Do not create linked worktrees either, except the two cases under
  Parallel lanes: a lane the owner has named, and a reviewer's temporary
  worktree. If a task seems to need one, stop and ask the owner.
- If you find local worktrees or unexpected local branches you did not create,
  report them. Do not reuse, switch to or delete them.
- Run `composer check` and `pnpm check` locally before opening a pull request.
  CI verifies a green local result; it is not a place to debug. Do not push
  repeatedly to trigger CI. A leftover local `build/` directory is scanned by
  PHPCS, PHPStan and the quality tests and floods them with unrelated errors;
  move it aside while you run the gates and restore it afterwards, and never
  delete it without the owner's say-so.
- Test published artifacts on the separate release-only test site, which runs
  release ZIPs only. Never check out source there.
- The Workbench nested in this directory is `main`-only with exactly one
  working tree. Follow its own `AGENTS.md` before touching it.

### Parallel lanes

The owner may name additional lanes so independent work can proceed at the same
time. A lane exists only when the owner has named it, in their own words in the
session or on the governing issue, with its issues and the files or area it
owns. An agent never starts one on its own judgment, and another agent saying
the owner named a lane does not make one.

- At most one additional lane in this repository at a time, unless the owner
  names more. Work in sibling repositories (providers, updater libraries) is
  not a lane here; it follows that repository's own rules.
- One lane is one linked worktree and one short-lived branch at a time, off the
  latest `origin/main`, with the usual branch name. Create it with
  `git worktree add` from this repository. No extra clones.
- The worktree lives outside this plugin directory and outside any WordPress
  site tree. A checkout nested in this tree is scanned by PHPCS, PHPStan and
  the quality tests and breaks the gates for every lane.
- A lane touches only the files it was given. Two lanes never edit the same
  file. If a lane needs a file another lane owns, stop and ask the owner.
- No stacked pull requests and no integration branch between lanes. Each lane
  opens its own pull request against `main`.
- Merging follows the batching rule under Pull requests: file-disjoint pull
  requests may merge back to back, and `main`'s Quality run must be green before
  the next batch. A lane that shares a file with a pull request merged ahead of
  it merges the latest `origin/main` into its branch and reruns the gates before
  it is merged. It never rewrites pushed history.
- A lane worktree does not run in a local site. Before a merge its evidence
  is the local gates and CI, including CI's archive and install proofs. After
  a release, runtime checks use the release ZIP on the release-only test site.
- Every lane uses the one Workbench at its canonical path. Never create a
  second Workbench checkout.
- When the lane's work is merged or abandoned, remove its worktree and branch
  (`git worktree remove`, then `git worktree prune`) and say so.

An agent asked to review a pull request may use one temporary detached
worktree to run the gates on the exact head under review. It lives outside
this plugin directory and outside any WordPress site tree, is created with
`git worktree add --detach`, and carries no commits or branches of its own.
Remove it when the review ends and say so.

## Administration component package

Use `@wordpress/ui` for every component replacement unless the owner expressly
authorizes an exception for that component and scope. Appearance approval does
not authorize another package. Record the actual public export, exact package
version and runtime; preserve native functional fallbacks without presenting
them as package adoption. Read the component-package section of
`docs/admin-composition-contract.md` before replacing or selecting a component.

## RAN quality profile and shared standards

Booster uses the RAN `wordpress-plugin` quality profile. Organisation-level PHP
coding ancestry comes from `ran/coding-standards` through `RANWordPressPlugin`,
and frontend ESLint/Prettier/Stylelint ancestry comes from
`@rocketsarenostalgic/quality-config`.

The PHP standards dependency uses the released `ran/coding-standards` 1.x line;
`composer.lock` binds v1.0.3 to
`28f6e7c0a758c93503a0267696245a5540e002a5`. The frontend package remains locked
to reviewed candidate `7faebe578c509e9265769314fd41bb1485b868b0`; move it to a
released version through a separate reviewed dependency change. Do not replace
locked packages with floating, unreviewed state. The available opt-in
`RANOwnedMethods` rule must be enabled only for audited naming cohorts under
#167; adopting the package alone does not complete that migration.

Booster remains the owner of its actual product contract and stronger gates:
WordPress/PHP support, its established `RAN\` production namespace family,
text domain, source paths, inherited/runtime/security exceptions, PHPStan scope,
localisation and generated-state checks, updater/release state contracts,
admin-shell parity, race/hard-stop/runtime proofs, frontend source globs and
globals, asset tests, and release verification. Shared-package adoption must
never remove or silently weaken those local guarantees.

PHPStan level 8 directly covers all Core PHP shipped by `release-files.txt`,
including views and asset entrypoints. `ProductionAnalysisCoverageTest` checks
the effective roots/exclusions against that manifest. Preserve accurate
caller-supplied view PHPDoc and the generated Admin Shell bytes; see
`CONTRIBUTING.md` for coverage, accepted #167 boundaries and continuing safeguards.

`composer analyze` also runs automatic level-8 analysis of all maintained
`scripts/` and `tests/` PHP. The development and installed-integration symbol
profiles are pathless: the runner batches compatible test-owned classes and
selects every other file individually. Source-derived declaration checks keep
incompatible fixture worlds isolated without an analysis allowlist or a cached
partition. Preserve those checks and the independent real-checker controls when
changing execution grouping; a green naive batch can conceal fixture errors.
CI runs up to four isolated analyzer invocations concurrently; local execution
remains serial unless `PHPSTAN_DEVELOPMENT_PROCESSES` is set to `2` or `4`.
Preserve the process bound, separate symbol worlds and failure propagation.
Two deliberately unloadable API11/API12 registration fixtures are exact-file
exemptions, with immutable identity and their actual rejection tests protected by
`ProductionAnalysisCoverageTest` and `ProviderApiLifecycleTest`. See CONTRIBUTING
for their evidence and review trigger. No pending-file inventory or baseline
remains. All other maintained PHP enters analysis automatically, including new
production roots and split development files.
Level 8 remains the default production and development gate. Focused PHPUnit
contract tests also use the real locked analyzer at Level 9 to protect callback
results, validated secrets shapes and credential presentation. They check named
guarantees, not whole-file Level 9 compliance; new files still enter the broad
Level 8 analysis automatically. Level 10 remains diagnostic.
Exactly two occurrence-level `property.notFound`
allowances preserve arbitrary WordPress update-transient objects and their magic
accessors: the plugin and theme response-channel assignments in
`core-updater-proof.php`. Do not replace these objects or narrow them to `stdClass`.
Lower-level advisory runs may report these ignores as unmatched; do not disable
unmatched-ignore reporting to conceal that diagnostic-level difference.

PHPCS disables are limited to the exact global-variable diagnostic on caller-bound
views. All other maintained-code allowances must identify a specific diagnostic
at its occurrence with the concrete foreign/security/negative-test contract.
The real-checker controls protect immediately outside these allowances, and XML
rule exclusions retain only the parity-checked generated Admin Shell binding.

- Work from an accepted public request or issue. Inspect the affected code and
  tests before editing, verify the result before declaring completion, and
  record concrete check evidence. Do not invent unavailable private context.
- Use bounded subagents for independent, inspectable work when that speeds up
  delivery without obscuring ownership.
- Every pull request requires independent agent review after opening, against
  its exact base and head SHAs. Prior source review, accepted commits,
  integration preflight and green CI do not substitute for reviewing the actual
  pull request tuple. Resolve or explicitly disposition every finding first.
- Merging is always an owner decision. Implementation, integration, branch
  push, pull-request creation, checks and release preparation do not authorize
  an agent to merge. Present the exact pull request, base and head SHAs, merge
  method, checks and unresolved risks, then merge only after the owner explicitly
  authorizes that specific pull request. This includes Release Please pull
  requests even when repository permissions or branch rules allow a direct
  merge. Prefer squash for ordinary incremental PRs so the reviewed PR lands as
  one meaningful default-branch commit. Use a regular merge commit, never squash
  or rebase, for an accumulator or integration branch when the owner directs one,
  and for any PR whose detailed history matters, for example per-commit `Closes`
  lines, changelog entries or a deliberately ordered sequence. The owner decides
  which PRs those are, so state the intended merge method when asking for merge
  authority. **Booster's bot-owned `chore(main): release ...` proposals
  are the explicit exception: use Create a merge commit, never squash or rebase
  merge**, as required by [the release guide](RELEASE.md#merge-method-for-booster-release-proposals).
  This is Booster policy, not a universal Release Please limitation. Rebase
  merge is not part of the normal RAN workflow.
- Never commit or print personal access tokens, Bitbucket tokens, webhook
  secrets, the site-owned secrets sidecar, logs, `vendor`, or `node_modules`.
- Keep GitHub and Bitbucket behavior behind provider contracts.
- Core owns the fixed stateless webhook-management control surface under
  `RAN\Admin\WebhookManagement`. It resolves the selected provider's
  `RepositoryWebhookLifecycle` v4 capability (`upsert`, `check`, `ping`,
  `delete` matched verbatim by callback URL, alongside `WebhookNormalizer`),
  reuses the existing admin-interaction services, and stores only minimal
  per-repository passive verification (`last_verified_at`,
  `last_verified_secret_id`) and Booster-created signing-secret provenance
  without storing remote hook IDs or an installation ledger. Providers own
  remote webhook operations and bounded remediation; they do not supply Core
  UI, routes or schemas. Booster is pre-release: do not add or restore runtime
  adapters, coexistence markers, notices, add-on bridges or dispatch branches
  for the retired Assisted Hooks add-on. Any persisted-record migration must be
  justified separately by concrete state that controlled installations
  deliberately need to retain.
- Extend existing administration surfaces only through the documented
  WordPress-native actions and filters. Preserve the separate, bounded public
  add-on tab registry for add-ons that genuinely need their own dashboard
  surface. Do not turn either mechanism into a generic slot or whole-view
  replacement system. Core owns routes, base rows, normalization and rendering;
  external add-ons own their capability- and nonce-checked `admin_post_*`
  mutations.
- Do not treat the unavailable local `../ran-starter-plugin` sibling as a
  standards authority. Use Booster's reviewed contracts, component guidance and
  live repository evidence. Restoring a versioned, testable starter baseline
  requires a separate compatibility and ownership decision.
- Treat production lines of code and concept count as an intense reviewed
  restriction, not a delivery target or an unbounded ceiling. Record
  production, test and documentation deltas separately for non-trivial
  features; test or documentation deletion does not offset production growth.
  Before adding Core production code, name the current Core-owned invariant,
  rejected smaller alternatives and exact projected production-line, concrete-type,
  public-seam and persistent-state delta. Do not add a service, DTO, registry,
  facade or other future-proofing concept whose only consumer is hypothetical.
  Optional add-ons may receive a larger but still bounded and reviewed budget
  for their bespoke behavior; add-on convenience does not justify pushing
  complexity into Core.
- Before reopening package-update orchestration architecture, review
  `docs/package-update-orchestration-decision-register.md`. A rejected or
  deferred approach needs its named reconsideration trigger and new evidence;
  preserve the earlier rationale when recording a changed decision.
- Before changing Transporter, Portability API, or source-migration
  architecture, review `docs/portability-decision-register.md`. Keep Core
  source-agnostic and do not reopen a rejected artifact/session, migration saga,
  secret-transfer, or active-active design without its recorded trigger and new
  evidence.
- Before a disposable-site force install, uninstall, or delete proof, verify
  the marker, `ABSPATH`, `WP_CONTENT_DIR`, site URL, and exact target path from
  the intended site root. Never mutate a symlinked or shared development
  checkout.
- Before release preparation, automation or troubleshooting, read the shared
  [RAN Release Please skill](https://github.com/RocketsAreNostalgic/.github/blob/main/.agents/skills/release-please/SKILL.md).
  If it is absent from the local skill catalog, fetch and read that file through
  GitHub; a sibling repository does not automatically inherit shared skills.
  Keep this repository's release guide and merge rules authoritative.
- Release Please owns version/changelog/release-PR/tag/draft lifecycle. The pinned shared Profile B workflow owns exact successful-main admission and promotion of the exact tested Core ZIP; do not restore local candidate markers, generic publisher state, mutable recovery, or a second version engine.
- Preserve the negotiated Prospective Release API boundary: inspection
  downloads, verifies and discards the exact release ZIP; installation freshly
  reacquires it. The shared updater owns archive custody and verification,
  WordPress Core owns installation, new targets remain inactive, and partial or
  uncertain outcomes never claim adoption.
- The required development gates are `composer check` and `pnpm check`. `composer check` retains Core's i18n/generated-state, deterministic tests, Admin Shell, parser sweep, PHPCS/WPCS/PHPCompatibility, and blocking PHPStan evidence through the canonical `lint:syntax`, `standards`, and `analyze` commands. `standards:fix` is mutating and is never part of `check`. For runtime-affecting work, also run the focused WordPress/archive proof used by CI.
- Booster requires Node 24.21.0 and the exact pnpm version pinned by
  `packageManager`.
  Before blaming a project check, confirm `command -v node`, `node --version`,
  `command -v pnpm`, and `pnpm --version`. The workspace is configured to fail
  immediately instead of downloading a mismatched package manager or silently
  reinstalling stale dependencies. If the exact pinned pnpm or locked
  dependencies are absent, provision them once with elevated network access
  and run `CI=true pnpm install --frozen-lockfile`; do not keep retrying the
  restricted command. Do not set `pmOnFail=ignore`, weaken signature
  verification, or use `HUSKY=0` solely to bypass a pnpm bootstrap failure.
  Once dependencies are current, use the normal `pnpm check` and Husky gates
  rather than substituting partial commands.

## Commits, pull requests and issues

No tool enforces most of these rules, so check them yourself before you commit,
open or edit anything. Release Please builds the changelog and version from
them.

### Commit messages

- Format: `<type>[optional scope]: <description>`. Release Please configuration
  decides visibility. `feat`, `fix`, `perf` and `revert` appear in release
  notes. `docs`, `style`, `refactor`, `test`, `build`, `ci`, `chore`, `deps` and
  `release` are hidden.
- Use `fix` or `feat` only for a user-visible bug or feature. Lint, PHPCS,
  i18n regeneration, test-only work, tooling and development-only dependency
  changes are `style`, `refactor`, `test`, `build` or `chore`, for example
  `build(deps): ...`, never `fix(deps)`.
- Subject: imperative, lowercase after the colon, no trailing period, at most 72
  characters counting the type and scope. Measure it, for example with
  `git log -1 --format=%s | awk '{print length($0)}'`.
- Body: a blank line after the subject, lines wrapped at 72 characters, saying
  what changed and why. Name the governing issue (`Refs #NNN`, or `Closes #NNN`
  only when the commit fully resolves it).
- Amend an unpushed commit that breaks these rules. Never rewrite pushed
  history.

### Pull requests

- Title: a Conventional Commit of at most 64 characters. A squash merge uses the
  title as the commit subject and appends ` (#NNNN)` (up to 8 characters), so a
  longer title pushes the default-branch subject past 72. The title type is what
  Release Please reads, so classify it truthfully. The `Pull request title`
  workflow checks the format and length; it is advisory, not a required check.
- Body: follow `.github/pull_request_template.md` (Summary, Why, Verification,
  Checklist) and state the intended merge method. Before using `Closes #NNN`,
  verify that every acceptance criterion on `#NNN` is met by the PR (or already
  merged on `main`). Partial work uses `Refs #NNN`, lists the remaining criteria
  in the PR body and on `#NNN`, and keeps the tracking Dex task open until the
  issue is actually complete. For a squash merge that resolves an issue in full,
  put `Closes #NNN` in the PR body: this repository's squash commit carries only
  the title, so the commits' messages and the body are not kept, but GitHub
  still closes the issue from the PR body when the PR merges. A merge commit
  keeps each commit's own `Closes` lines.
- Merging is the owner's decision, as set out above. Present the PR, its SHAs
  and checks, and merge only on the owner's explicit authorisation.
- Merge checks. The `main` ruleset does not require a branch to be up to date
  with `main`, and a PR's checks test only that PR's own head, so two PRs that
  each pass can still break `main` together. `main`'s own Quality run, which
  uses the same full pipeline, is the check for the combination. These checks
  add to the owner's authorisation and never replace it. Before the first merge
  of a batch, check `main`'s latest run
  (`gh run list --workflow quality.yml --event push --branch main --limit 1
  --json status,conclusion,headSha`). It is green only when `status` is
  `completed`, `conclusion` is `success` and `headSha` equals current
  `origin/main`. Queued or in progress means wait. Failed, cancelled or timed
  out is red. Do not merge onto a red `main`, except the PR that fixes it, which
  the owner authorises by name. Pull requests that change no file in common may
  merge back to back, each on the owner's explicit authorisation at its reviewed
  head. `main`'s next Quality run then covers the batch and must be green before
  the next batch. A PR that shares a file with one merged ahead of it merges the
  latest `main` and reruns the gates first. If a batch turns `main` red, stop
  merging, report to the owner, and find the cause before anything else merges.
- Auto-merge is not enabled for this repository. If the owner enables it, turn
  it on only for a PR the owner has authorised, naming its head SHA. Do not push
  to that PR afterwards without switching auto-merge off first and getting the
  new commits reviewed, because it merges whatever head is current when the
  checks pass. Never use it for the Release Please PR, which is merged with a
  merge commit only on the owner's explicit authorisation, per `RELEASE.md`.

### Issues

- Title: `type(scope): imperative summary`, matching the commit style, aiming for
  80 characters or fewer. Put detail in the body. Existing titles run to about
  110; treat anything over 100 as too long. Public reports made through the
  issue forms keep the form's `[Bug]: ` or `[Feature]: ` prefix instead.
- Labels: one of `bug`, `enhancement` or `documentation`; one or more `area:*`
  labels; a `type:*` label (`assessment`, `design`, `roadmap` or `deferred`)
  where it applies. Set the milestone when the work is scheduled.
- Never include credentials, private repository or site identities, Dex task
  IDs or vulnerability details. Report vulnerabilities through `SECURITY.md`.

### Authorisation

- Never put Dex task IDs in source, documentation, commit messages, pull
  requests, issues or release notes.
- Dex (`ran-booster-workbench/.dex`) is the agents' private, non-public working
  ledger and todo list for tracking accepted objectives and issue acceptance
  criteria across sessions. Keep it current as work progresses: run
  `pnpm exec dex start <id>` before starting an authorised task, update task
  notes or remaining criteria when a PR delivers a partial slice, complete
  finished source-repository tasks promptly after verification/merge with
  `--no-commit` (recording each source repository, PR number and verified SHA),
  and commit ledger-only updates separately in the Workbench (`chore(dex): ...`)
  per `ran-booster-workbench/AGENTS.md` so the queue does not go stale.
- Issues marked tracking-only or "no implementation dispatched" need explicit
  owner authorisation before implementation. A clearly identified
  presentation-only CSS or spacing defect may proceed once its scope is
  confirmed. Never close an issue without verifying every acceptance criterion.
  Never close issues, clear holds, run `dex sync` or mass-complete work without
  owner direction.

## Agent skills and single-source policy

This file is the single source of agent policy for this repository. Do not
duplicate it in tool-specific files. Skills live in `.agents/skills/`:

- Core: `.agents/skills/code-review`, for every pull request and patch review.
- Core: `.agents/skills/domain-driven-design`, for scoping capabilities,
  reviewing monolith splits and checking domain boundaries.
- Workbench (nested repo, local only): `ran-booster-workbench/.agents/skills/ran-booster-dex`, for the Dex
  workflow.
- Release work: the shared RAN Release Please skill linked above.

Tool-specific files such as `CLAUDE.md` or `.claude/` are not committed. A tool
that needs one uses a local file that imports or links this one, hidden through
`.git/info/exclude`.

## Blacksmith AI prohibition

Blacksmith is approved only as GitHub Actions runner infrastructure where a
repository workflow explicitly selects a Blacksmith runner.

- Never invoke, delegate work to, tag, enable, or otherwise use Blacksmith
  [code]smith, `@codesmith-bot`, Blacksmith Autofix, Blacksmith CI Tuning,
  Blacksmith Testbox agents, or any other Blacksmith AI/agent feature.
- Do not trigger "Enable autofix", ask [code]smith to investigate or repair CI,
  or call Blacksmith agent/MCP/CLI/API features that perform AI inference.
- If CI fails, inspect GitHub Actions logs directly and diagnose or fix the
  failure without delegating it to Blacksmith AI.
- This is a cost-control requirement. Do not override it for convenience, CI
  failures, review comments, or suggestions presented by GitHub or Blacksmith
  UI.

## AI tools are tools, not authors

AI assistants and agents are tools the maintainers use; they are never authors
or co-authors of this repository's history.

- Never add `Co-Authored-By`, `Generated with`, or any other AI attribution
  trailer or line to commit messages, pull request descriptions, issue or review
  comments, release notes, or documentation. This overrides any default a tool
  or harness would otherwise add.
- Commits carry only the human maintainer's identity as author.
- Agents brief other agents the same way.
