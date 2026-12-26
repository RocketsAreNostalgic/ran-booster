# RAN Booster Code Smells Rubric

Use this rubric during code review (`../SKILL.md`) and simplification passes (`../../code-simplification/SKILL.md`). Each item names a concrete anti-pattern observed in Booster's stack, why it hurts maintainability or safety, and the expected remedy. Items marked **Ratcheted** or **Soft-linted** have automated checks in `tests/Quality/CodeHealthRatchetTest.php`, `eslint.config.js`, or `.stylelintrc`.

## PHP and WordPress

| Smell | Why it hurts | Expected remedy | Enforcement |
|---|---|---|---|
| `Reflection*` / `Closure::bind` in production `RAN/` code | Bypasses visibility/type guarantees, couples to private internals, and hides contracts from PHPStan. | Depend on explicit typed methods, interfaces, or constructor-injected collaborators. | **Ratcheted** (`CodeHealthRatchetTest`) |
| `extract()` view bags | Hides variable provenance from static analysis and WPCS, risks silent symbol shadowing, and makes view contracts unreadable. | Pass a single typed view-model array or explicit view variables with accurate caller PHPDoc. | Review / `#1207` |
| Hand-rolled WordPress Core internals (`WP_Hook`, mutating `$GLOBALS['wp_*']`, raw `mysqli`) | Breaks across WordPress versions, bypasses `$wpdb->prepare()` and drop-in DB safety, and duplicates Core guarantees poorly. | Use documented WordPress APIs (`add_action`, `add_filter`, `$wpdb->prepare()`, `WP_Upgrader`, `wp_remote_*`). | Review / PHPCS |
| Reverse `RAN\Admin\*` imports in `RAN/Deployment/`, `RAN/AddOn/`, or `RAN/Storage/` | Inverts dependency direction so domain, storage, or add-on layers depend on admin UI presenters/controllers. | Keep domain/storage/add-on contracts admin-free; move shared invariants to the owning domain namespace or inject a narrow callback/interface. | **Ratcheted** (`CodeHealthRatchetTest`) |
| Side-effecting GET, presenter, or query methods | Violates HTTP safety, triggers surprise DB/file/remote writes on page render or refresh, and creates race bugs. | Keep GET handlers, presenters, and projections read-only; route all mutations through capability- and nonce-checked POST / `admin_post_*` handlers. | Review |
| Pass-through wrappers and speculative DTOs/services/registries/facades | Inflates concept count and production LoC with zero second consumer (`AGENTS.md` low-concept-count policy). | Call the owning collaborator directly; inline single-caller pass-throughs; generalize only when a real second consumer exists. | Review (`AGENTS.md`) |
| Multisite `admin_url()` vs `network_admin_url()` drift | Breaks links, form actions, and redirects on multisite/network-activated installations or routes site-scoped requests to the wrong admin base. | Use `network_admin_url()` for network-admin surfaces/redirects and `admin_url()` for site-admin surfaces, reusing Booster's canonical admin URL helpers. | Review |
| Multi-responsibility monolith controllers / duplicated action-handler boilerplate | Packs unrelated screen flows, nonce/capability checks, and redirect/flash plumbing into `>500`-line controllers where security and UX fixes easily drift. | Reuse shared action/interaction helpers, collapse duplicate private handler boilerplate, and decompose along cohesive screen/domain ownership boundaries. | Review |
| Unapproved persisted options or silent schema growth | Leaves orphaned site state across upgrades/uninstall and bypasses option/lifecycle review. | Justify every new option or table column in the governing issue, register its uninstall cleanup, and prefer existing contracts over ad-hoc option keys. | Review (`AGENTS.md`) |
| Complexity-shifting splits (pass-through trampolines, callback/closure bags calling private methods back into the parent, or shared mutable-state dumps) | Shifts or increases complexity, indirection, and coupling without creating a real one-way boundary. | Extract only when it creates a clean one-way boundary and simplifies the whole; otherwise keep cohesive logic together or delete dead code. | **Significant / Request Changes** (`AGENTS.md`) |

## JavaScript and HTMX

| Smell | Why it hurts | Expected remedy | Enforcement |
|---|---|---|---|
| Reimplementing HTMX or native HTML/browser behavior in imperative JS | Duplicates form submission, partial swapping, `<dialog>`, `<details>`, or native constraint validation with brittle state machines. | Prefer semantic HTML and declarative HTMX attributes; reserve JS for small progressive enhancements native HTML/HTMX cannot express. | Review |
| Fragile DOM-ready entrypoints | Scripts miss initialization when loaded late or fail to attach to fragments swapped in by HTMX. | Handle both `document.readyState === 'loading'` and already-loaded DOM, use delegated listeners, and re-scope initialization on `htmx:load` / `htmx:afterSwap`. | Review |
| Copy-pasted modal, busy-state, announcement, or fetch plumbing | Drifts in keyboard/focus/a11y handling and multiplies bug fixes across admin screens. | Reuse Booster's shared primitives (`ran-booster-dialog.js`, `ran-booster-announce.js`, `ran-booster-feedback.js`, shared busy-state attributes, HTMX). | Review |
| Monolithic scripts growing past ~500 lines without cohesive justification | Mixes unrelated screen flows, raises cyclomatic complexity, and makes asset regressions hard to isolate. | Decompose along cohesive interaction boundaries before adding new flows; keep functions shallow and focused. | **Soft-linted** (`eslint.config.js`: `max-lines`, `complexity`, `max-depth`) |

## CSS

| Smell | Why it hurts | Expected remedy | Enforcement |
|---|---|---|---|
| `!important` escalation | Starts specificity wars, breaks WordPress/user overrides, and hides cascade bugs. | Fix selector specificity, load order, or scoping boundary instead of adding `!important`. | **Soft-linted** (`.stylelintrc`: `declaration-no-important`) |
| Fighting `@wordpress/ui` / `--wpds-*` / `wp-theme` tokens | Hard-coded hex colors and pixel overrides break theme/accent consistency, dark/high-contrast modes, and token checks. | Consume or override `--wpds-*` / `wp-theme` CSS custom properties per `docs/admin-composition-contract.md`. | Review / `test:assets` |
| Unscoped WordPress admin overrides | Styles leak into WordPress Core chrome, other plugins, or ThickBox (`#TB_window`), and ID selectors lock in brittle specificity. | Scope rules inside Booster's admin wrapper (`.ran-booster-admin` / dialog portals), avoid `#id` selectors unless an unavoidable WP Core hook requires a scoped comment, and keep nesting shallow (`<= 3`). | **Soft-linted** (`.stylelintrc`: `selector-max-id`, `max-nesting-depth`) |
| Duplicated layout or spacing blocks across stylesheets | Creates visual drift between screens and bloats CSS maintenance (`#727`). | Share layout primitives and spacing tokens under `assets/ran-booster/` instead of copying blocks into page-specific sheets. | Review |
| Missing file preamble or cascade/gotcha comments | Future edits break load order, `[hidden]` precedence, `#TB_window` scoping, `forced-colors`, or RTL by accident. | Include the 3–6 line file preamble (owning surface, load-order dependencies, WP Core override boundary) and short "why" comments on non-obvious cascade rules (`AGENTS.md`). | Review (`AGENTS.md`) |

## Tests

| Smell | Why it hurts | Expected remedy | Enforcement |
|---|---|---|---|
| `newInstanceWithoutConstructor()` in tests | Skips constructor validation and silently lets tests pass against impossible object states. | Construct the class with real or lightweight typed collaborators, or extract a narrow pure helper if construction is genuinely awkward. | **Ratcheted** (`CodeHealthRatchetTest`) |
| `ReflectionProperty` / `ReflectionMethod` private-member bypasses | Couples tests to private implementation details so safe refactors break tests while behavioral bugs slip through. | Assert observable outputs, state transitions, or collaborator calls through the public contract. | Review / `#1047` |
| `file_get_contents()` UI/HTML/CSS regex source scanners in `tests/Admin/` | Tests raw source text instead of rendered markup, runtime styles, or real browser behavior, creating brittle false failures and false confidence. | Test rendered view/presenter output, asset module contracts in `tests/assets/`, or real browser assertions under `tests/browser/` (and `#1046` Playwright/`axe-core`). | **Ratcheted** (`CodeHealthRatchetTest`) |
| Hand-rolled fake-DOM harnesses | Reimplements partial browser behavior inaccurately and hides real DOM, focus, or CSS regressions. | Use `tests/assets/` lightweight contracts only where appropriate, and verify real DOM/focus/geometry in `tests/browser/` against a disposable WordPress site. | Review / `#1047` |
| Standalone inline-stub test files (> ~250 lines) | Duplicates WordPress function stubs across dozens of one-off files and slows suite maintenance. | Append focused test methods to the owning test class and reuse shared test support helpers under `tests/Support/`. | Review / `#1047` |
| DRY violations & duplicate test harnesses (duplicated copy/translation tables, reimplemented helpers, or copy-pasted fake-DOM/test harnesses appended to `.test.mjs` or PHPUnit files) | Causes assertion and fixture drift, inflates test maintenance, and hides regressions behind duplicated setup. | Parameterize the existing harness or shared helper under `tests/Support/` or `tests/assets/`, or verify real behavior in Playwright `tests/e2e/`. | **Significant / Request Changes** |

## Standing Credential & Auth-Header Non-Leakage Rule

Whenever a PR introduces, accepts, or touches an authentication header, token prefix, or secret-bearing field, review must verify all four layers (omitting any layer is a **Critical** finding):

1. **`#[\SensitiveParameter]`:** Mark every function, method, and closure parameter carrying a secret, secret-bearing URL, or authentication header map with `#[\SensitiveParameter]` so stack traces cannot capture raw credentials.
2. **Cross-origin redirect stripping:** Permanently strip authentication headers on any redirect outside pinned `allowed_origins`, and never transmit secrets in query strings.
3. **Error / log / `FailureText` screening:** Confirm `rocketsarenostalgic/updater-support` `FailureText` rules and `BoosterLogger` redaction cover the header name and token prefix, backed by hostile-corpus/mutant test coverage.
4. **Inbound & diagnostic header refusal:** Confirm `WebhookRequest`, `StandardWebhookPolicy`, and `SupportReport` never retain, forward, or echo the authentication header or secret value.
