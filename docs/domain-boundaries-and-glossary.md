# Domain boundaries, developer glossary and capability checklist

This guide captures RAN Booster's strategic domain map, developer vocabulary,
Branch-versus-Releases adoption rule and capability-planning checklist. Use it
when scoping new features, reviewing monolith splits or evaluating provider and
storage contracts alongside the
[package update orchestration decision register](package-update-orchestration-decision-register.md)
and the [portability decision register](portability-decision-register.md).

User-facing administration wording and component conventions are governed by
[administration composition contract](admin-composition-contract.md).

## Context map

Booster keeps one plugin codebase while separating five distinct areas of
ownership. Every feature brief or refactor should name which context owns the
decision and which boundary it crosses.

| Context | What it owns | Key distinction to preserve | Authoritative reference |
| --- | --- | --- | --- |
| **Package management** | The relationship between an installed WordPress plugin or theme and a remote repository: update source, policy, revision and adoption identity | Installed does not mean managed. Stopping management and adopting again starts a new relationship. | [Package update orchestration](package-update-orchestration.md) |
| **Git provider integration** | Resolving a locator to a stable repository ID, translating host responses and exposing optional provider capabilities (archives, releases, webhooks, browsing) | A provider establishes what happened remotely; Booster decides what that permits locally. | [Provider extension contract](provider-extension-contract.md) |
| **Branch deployment** | Admitting work, recording a deployment attempt, verifying the selected commit and recovering interrupted work | A verified push can legitimately produce zero deployments. A worker stopped after file mutation needs operator review. | [Deployment execution](deployment-execution.md) |
| **Release tracking and installation** | Selecting an eligible published release, verifying its archive, handing replacement to WordPress and confirming management state | Discovering an update, installing files and adopting an installation are three distinct outcomes. | [Package update orchestration](package-update-orchestration.md) |
| **Portability and reporting** | Translating source data into destination proposals (Blueprints/Transporter) and recording durable operator evidence (Activity) | Blueprint review requires fresh checks at Apply. The branch attempt journal owns recovery even when Activity writes in the same transaction. | [Portability API](portability-api.md) · [Deployment activity reporting](deployment-activity-reporting.md) |

**Planning guardrail — a new update source is not another Git provider.**
Another Git host (such as Bitbucket or GitLab) implements the existing provider
contract and optional capabilities. A third *update source* (beyond Branch and
Published Releases) changes legal package states, repository-sharing rules,
installation and recovery ownership, and Blueprint representation. Price those
differences before designing an API.

## Developer glossary

Use these terms consistently in PHP types, briefs, reviews and tests:

| Term | Meaning in Booster | Common trap to avoid |
| --- | --- | --- |
| **Locator** | Human-readable repository address supplied to a provider (for example `owner/repo` on GitHub). | Do not treat a locator as immutable identity; repositories can be renamed or transferred. |
| **Repository ID** | Provider-assigned stable identifier (`provider_repository_id`) bound to a managed package. | Never match a webhook or deployment on locator alone when stable identity exists. |
| **Installed identifier** | WordPress's local target key: plugin file (`slug/plugin.php`) or theme stylesheet (`slug`). | Distinct from repository slug and folder name; check installed-folder parity explicitly. |
| **Managed vs. installed** | An *installed* package exists on disk in WordPress; a *managed* package has an active Booster management record attached to a `ManagedRepository`. Use `has_repository()` or `find_repository()` for non-throwing inspection of installed-only packages, and `get_repository()` only when hydration is guaranteed. | Never coerce missing/unknown repository privacy (`null`) into `false` (public). |
| **Adoption** | One specific management relationship between an installed package and a remote repository, carrying an `adoption_token`. | Unlinking and re-connecting creates a new adoption; old attempts and snapshots must not cross adoptions. |
| **Source revision** | Monotonic counter incremented on management/source changes to reject stale admin submissions. | Always check expected source revision and adoption identity before mutating state. |
| **Attempt** | One durable Branch deployment execution record (`DeploymentAttempt`), owning queue admission, `mutation_started_at` and recovery state. | Do not reuse Branch attempts for native WordPress release updates (`PU-003`). |
| **Install vs. adopt vs. switch** | **Install** writes a new target into an absent folder and adopts it. **Adopt** connects an already-installed target (see matrix below). **Switch** changes update source (`Branch` ↔ `Releases`) on an already-managed target. | **Wording map:** use `"Connect"` in the UI (`"Connect an installed plugin"` / `"Connect an installed theme"`); `"adopt"` and `"link"` stay internal domain and code terms. Legacy Branch install input uses the field name `dry-run` to mean `link_only` (which writes a real management record). Preserve form compatibility only where needed; use explicit `link_only`/adoption intent in new callers. |

## Branch vs. Releases adoption boundary

Connecting an already-installed plugin or theme starts from the optional
`"Connect an installed plugin"` / `"Connect an installed theme"` select on
**Add a plugin** / **Add a theme** (owner decisions, 2026-12-07 and 2026-12-08;
tracked under `#894`, `#1424`, `#1230`, `#1557`, `#1587`, `#1589` and `#1591`).
**Wording map:** the UI uses `"Connect"`; `"adopt"` and `"link"` remain
internal terms.

| Path | Behaviour | Disk files | Key constraints and operator clarity |
| --- | --- | --- | --- |
| **Branch Connect (normal installation)** | **Model 2 (warn → verify → replace & adopt).** Booster verifies the branch contains the installed plugin's main `.php` file (plugin basename) or theme's `style.css` at the root or configured Subfolder, downloads and verifies the archive, replaces the installed files and commits Branch management. | **Replaced after explicit warning.** | Installed folder name does **not** need to match the repository name on explicit Branch Connect (`#1424`); Booster targets the installed folder (`get_slug()`). Never claim previous files survived intact if replacement is interrupted. |
| **Releases Connect (normal installation)** | **Model 2 (warn → verify → replace & adopt).** Booster downloads and verifies the chosen SHA-256-verified published release ZIP, replaces the installed files and commits Releases management on verified completion. | **Replaced after explicit warning.** | Validates the exact `Update URI` inside the release ZIP rather than requiring it on the pre-replace disk copy; the release ZIP's single top-level folder must still match the installed folder name. Never claim previous files survived intact if replacement is interrupted. |
| **Version-control working copy Connect (Branch or Releases)** | **Link-only** when `TargetWorkingCopy::is_working_copy()` detects `.git`, `.svn`, `.hg` or `.bzr`. | **Untouched; Updates locked to `Disabled`.** | Preserves uncommitted edits and local history without advising deleting `.git` in place. Releases working-copy Connect still requires the exact `Update URI` on disk and in the release ZIP. |
| **Switch to Releases (already-managed Branch package)** | Verifies and installs the same-version published release when available, or falls back to the newest eligible older release with per-button confirmation. | **Replaced after confirmation.** | When falling back to an older release, requires explicit per-button confirmation noting that code replacement cannot roll back database changes. |
| **Transporter Blueprint adoption** | Keeps **link-only** adoption for already-installed packages. | **Untouched; starts with deployment `Disabled`.** | Preserves non-destructive site reconstruction; the operator chooses target deployment policy and runs updates explicitly afterwards. |

## Three-scenario capability-planning checklist

Before estimating or implementing any new operator capability, lifecycle
transition or cross-store mutation, walk three concrete scenarios against the
live codebase and record the answers on the governing issue:

1. **Success (normal path)**
   - Which context and class own the decision?
   - What identifies the target (installed identifier, repository ID, adoption token, source revision)?
   - What durable evidence is written, and what exact claim may the success message make?
2. **Stale request or concurrent change**
   - What can change between the operator loading the screen and submitting (another deploy, source/branch switch, disk change, paused `PackageSourceGate`, duplicate click)?
   - What must be rechecked fresh under lock before mutating files or storage?
   - Which duplicate submits are cleanly idempotent, and which must refuse with a conflict?
3. **Interruption after files or a first store change**
   - If PHP dies, times out or loses the browser response after file mutation starts (or after a database commit), what remains unknown?
   - What does the operator see immediately and after reloading or leaving the page?
   - What is the safe next step (for example, check Activity or installed version), and how are unsafe automatic retries prevented?

When a walk surfaces genuine ambiguity, frame each open choice with **KISS**
(smallest failure-safe surface) and **Pareto (80/20)** options before asking
for an owner decision. Never invent speculative wrappers, DTOs, registries or
command buses whose only consumer is hypothetical.
