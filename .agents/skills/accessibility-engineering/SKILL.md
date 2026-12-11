---
name: accessibility-engineering
description: Audits and remediates RAN Booster WordPress Admin interfaces for WCAG 2.2 AA conformance using semantic HTML, @wordpress/ui, keyboard/AT verification, and Playwright/axe-core browser checks.
---

# RAN Booster Accessibility Engineering

Use this skill when auditing or remediating accessibility across RAN Booster's WordPress Admin screens, server-rendered views, HTMX partial swaps, and `@wordpress/ui` components. The target standard is **WCAG 2.2 AA**, verified through both automated browser checks and manual keyboard, visual, and assistive-technology testing.

## Upstream foundation — integrated and self-contained

This skill is a self-contained RAN Booster adaptation of Addy Osmani's `accessibility-engineering` skill and its shared WCAG 2.2 AA checklist. It has no runtime dependency on a separately installed workstation or user-scoped skill.

Current upstream provenance:

- Source: `github.com/addyosmani/agent-skills`
- Skill: `skills/accessibility-engineering/SKILL.md` (blob `6ac467875c614a3354a4df1afa432ab02d4bc705`)
- Supporting checklist folded in: `skills/accessibility-engineering/references/shared/accessibility-checklist.md` (blob `48f15da2526662bf14c3f0703c2920b5b0e40ce5`)
- Supporting script inspected and intentionally not vendored: `skills/accessibility-engineering/scripts/audit-a11y.sh` (blob `1c9eb22863a4a74cb69ec667c36ac49e918ff3cc` — relies on runtime `npx --yes` downloads instead of Booster's local Playwright/`axe-core` and `tests/browser/` setup)
- Stable release reviewed: `0.6.19`
- Immutable upstream commit: `57d90c8b288b6d87787e6451f24af6e095ef4488`

## When to Use

- Before shipping user-facing WordPress Admin view, CSS, JS, HTMX, or `@wordpress/ui` changes
- When auditing an existing Booster screen, modal, popover, notice, or form for WCAG 2.2 AA compliance
- When triaging Playwright / `axe-core` or manual keyboard/screen-reader findings
- When remediating verified accessibility regressions

**Do NOT use** for backend-only PHP changes, storage migrations, or CLI/library code with no UI surface. For component-package selection and layout geometry rules, read `docs/admin-composition-contract.md` first.

## Booster Component & Tooling Baseline

- **WordPress Admin + `@wordpress/ui`:** Compose Booster surfaces with semantic HTML and `@wordpress/ui` primitives + `--wpds-*` / `wp-theme` CSS custom properties per `docs/admin-composition-contract.md`. Preserving native progressive-enhancement / no-JS fallbacks is mandatory.
- **Dynamic announcements (HTMX & async actions):** Announce status updates and validation summaries through WordPress's `wp.a11y.speak()` / `assets/ran-booster-announce.js` or semantic `role="status"` (`aria-live="polite"`) and `role="alert"` (`aria-live="assertive"`) regions. Manage focus explicitly after HTMX swaps and dialog close so keyboard focus is never dropped onto `<body>`.
- **Currently runnable checks:** Run `pnpm check` (including `pnpm test:assets`), manual keyboard/focus/visual/screen-reader verification, and Booster's tracked browser helpers under `tests/browser/` (`page-frame.mjs`, `overview-activity.mjs`, `package-settings.mjs`) against an externally marked disposable WordPress site.
- **Planned automated browser audit (`#1046`, conditional until landed):** Once `#1046` lands Booster's Playwright + `axe-core` harness, run it as an automated smoke test alongside the checks above. Until `#1046` is merged, do not claim Playwright/`axe-core` ran; record automated browser a11y checks as unavailable/pending `#1046` rather than substituting `file_get_contents()` PHP source-text regexes or unpinned `npx --yes` scripts.

## Workflow

### Phase 1: Automated Checks & Browser Smoke Test

1. Run `pnpm check` (`pnpm test:assets` verifies static `@wordpress/ui` class composition, focus/dialog/announcement helpers, and design-token integrity) and any applicable `tests/browser/*.mjs` checks against a prepared disposable WordPress admin page.
2. **When the automated Playwright + `axe-core` harness is available (see Baseline):** Run it with WCAG 2.2 AA tags against the rendered disposable admin page:
   - Triage violations by impact: **Critical** (blocks AT completely, e.g., empty button), **Serious** (low contrast, missing label), **Moderate** (skipped heading level, redundant ARIA), **Minor**.
   - Inspect every flagged node in the rendered DOM to confirm it is a real defect rather than a WordPress Core chrome artifact outside Booster's boundary.
   - Treat a clean automated scan as a **smoke test only** — never as proof of WCAG 2.2 AA conformance.

### Static / PR Source Audit

When reviewing or authoring diffs touching `views/`, `assets/`, or rendered admin UI, inspect the source directly for these recurring Booster pitfalls before declaring the surface clean:

- Cross-check `--ran-booster-*` custom properties across `assets/ran-booster/00-foundations.css`, `assets/ran-booster/25-admin-primitives.css`, and paired JS so referenced tokens exist and preserve contrast/fallback parity.
- Audit dual-mode server-URL vs JS-opened modal forms for `required` and validation-attribute gaps so no-JS and enhanced modal paths enforce and announce validation consistently.
- Reject combining `aria-pressed` with a dynamically swapping `aria-label` (toggle buttons must keep a stable accessible name while `aria-pressed` communicates state) and reject `role="alert"` / live regions that start `hidden` (keep the live container mounted and inject message text so assistive technology announces updates).
- Verify `forced-colors: active` styling on `[aria-pressed="true"]` controls and progress/meter segments so active state and progress remain distinguishable without relying on background color alone.

### Phase 2: Manual Verification

**Keyboard audit:**
1. Tab and Shift+Tab through every interactive control — confirm focus order matches visual order and focus ring is clearly visible against all backgrounds.
2. Activate buttons (`Enter` / `Space`) and links (`Enter`); verify no clickable `<div>`/`<span>` elements exist.
3. **Modal dialogs (`AlertDialog`, modal drawers):** Confirm focus moves into the modal, **traps focus strictly inside the modal while open**, closes on `Escape`, and returns focus to the triggering control on close.
4. **Nonmodal popovers and hints:** Confirm they **do NOT trap focus** — Tab moves naturally out of or through the popover without locking the user in, `Escape` or outside click dismisses them, and dismissal returns focus to the triggering control when triggered by keyboard.
5. Test HTMX route/form swaps and progressive-enhancement no-JS paths — confirm no keyboard traps and no lost focus.

**Visual & responsive audit:**
1. **Color contrast:** >= `4.5:1` for normal text, >= `3:1` for large text (>= `18pt` / `24px`, or bold >= `14pt` / `~18.67px`), and >= `3:1` for UI components and focus indicators. Never round a failing ratio up. Never use color as the sole state indicator.
2. **Target size (`SC 2.5.8`, WCAG 2.2 AA):** Every pointer/touch target meets at least `24×24` CSS px (or satisfies `SC 2.5.8`'s spacing/inline normative exception). (`44×44` CSS px is the enhanced AAA target, `SC 2.5.5`.)
3. **200% text resize (`SC 1.4.4`) & 320 CSS px reflow (`SC 1.4.10`):** Test both 200% zoom/text resize and a `320` CSS px viewport width — no clipped text, loss of functionality, overlapping badges, or forced two-dimensional scrolling (except exempt data tables/toolbars where permitted).
4. **Forced colors / High Contrast:** Verify borders, focus outlines, buttons, status indicators, and `[hidden]` visibility remain distinguishable under `forced-colors: active`.
5. **Reduced motion (`prefers-reduced-motion: reduce`):** Confirm non-essential transitions and spinner/motion effects respect reduced-motion preferences.

**Screen reader audit (VoiceOver on macOS / NVDA on Windows):**
1. Navigate by headings — single `<h1>`, no skipped heading levels.
2. Navigate by landmarks — distinct `<nav aria-label="...">` and main regions.
3. Navigate by links/buttons — labels make sense out of context; icon-only controls have accessible names; new-tab links include `ExternalLinkMarker` screen-reader hint.
4. Test forms — explicit `<label for>`, required indicators beyond color, specific `aria-describedby` / `aria-invalid="true"` error associations, and focusable error summaries.
5. Trigger dynamic HTMX / status updates — verify live-region announcements fire reliably without spamming.

Record the exact browser + AT pair tested. If screen-reader testing could not run in the current session, explicitly record it as `manual (untested)` — never claim it was verified.

### Phase 3: Remediate in Order

1. **Semantic HTML first:** Replace clickable `<div>`/`<span>` with `<button type="button">` (actions) or `<a href>` (navigation); use `<label for>`, `<fieldset>`/`<legend>`, `<dialog>`, `<details>`, and `<th scope="...">`. Never use `tabindex > 0`.
2. **ARIA only as a bridge:** Add ARIA attributes (`aria-expanded`, `aria-controls`, `aria-describedby`, `aria-invalid`, `aria-live`, `aria-modal`, `aria-labelledby`) only when native HTML cannot express the state or relationship.
3. **Verify the fix:** Re-run `pnpm check`, applicable `tests/browser/*.mjs` checks, automated Playwright / `axe-core` checks when available (see Baseline), and the affected manual keyboard/visual/AT paths.

## Quick Reference: ARIA Live Regions

| Pattern | Behavior | Use in Booster |
|---|---|---|
| `role="status"` / `aria-live="polite"` | Announced at next pause | Saved settings, copy confirmations, completed checks |
| `role="alert"` / `aria-live="assertive"` | Announced immediately | Validation errors, failed mutations, destructive failures |
| `aria-busy="true"` | Marks region/control in progress | HTMX swaps and shared busy-button state |

## Common Rationalizations

| Rationalization | Reality |
|---|---|
| "We'll fix accessibility later" | Delayed remediation compounds across views and ships broken keyboard/AT flows. Audit before merge. |
| "Automated axe-core passed, so we're done" | Automated checks catch only a subset of WCAG 2.2 AA; keyboard, focus, zoom, forced-colors, and AT behavior require manual checks. |
| "It's an admin plugin with few users" | WordPress Admin plugins must be accessible to disabled site owners, agency staff, and keyboard-only operators regardless of user count. |
| "Just add `aria-label` everywhere" | Semantic HTML comes first. Redundant or mismatched ARIA degrades screen-reader output and increases maintenance burden. |
| "`@wordpress/ui` handles accessibility automatically" | Primitives provide accessible building blocks; how Booster composes labels, focus, live regions, and CSS still determines conformance. |

## Red Flags

- Clickable `<div>`/`<span>` controls or buttons without accessible names
- Focus outlines removed (`outline: none`) without a high-contrast visible replacement
- Color-only error/status states without text, icon, or non-color cues
- Missing `<label>` associations or unassociated `aria-invalid` error messages
- Modal dialogs that fail to trap focus, ignore `Escape`, or lose focus on close — or nonmodal popovers/hints that erroneously trap focus
- Targets failing `SC 2.5.8` (`24×24` CSS px size-or-spacing) without a normative exception
- Skipped heading levels, missing `alt` text (`alt=""` for decorative), or `tabindex > 0`
- Claiming Playwright/`axe-core` or screen-reader compliance without actually running them (or naming the tested browser + AT pair)

## Verification Checklist

- [ ] `pnpm check` passes (including `pnpm test:assets` static `@wordpress/ui` and design-token checks)
- [ ] Tracked `tests/browser/*.mjs` checks ran where applicable; automated Playwright / `axe-core` audit passed with zero Critical or Serious violations when available (otherwise recorded as unavailable per Baseline)
- [ ] Keyboard navigation verified (`Tab`, `Shift+Tab`, `Enter`, `Space`, `Escape`, logical order, modal focus trapping, nonmodal popovers do not trap focus)
- [ ] Focus visibility, contrast (`4.5:1` text / `3:1` large text & UI), `200%` text resize (`SC 1.4.4`), `320` CSS px reflow (`SC 1.4.10`), `forced-colors`, and `prefers-reduced-motion` verified
- [ ] Targets satisfy WCAG 2.2 AA `SC 2.5.8` (`24×24` CSS px size or spacing / normative exception)
- [ ] Form labels, `aria-invalid`/error associations, headings, `alt` text, and `aria-live` updates verified
- [ ] Screen-reader check recorded with named browser + AT pair, or explicitly marked `manual (untested)`
