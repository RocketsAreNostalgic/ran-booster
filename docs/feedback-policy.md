# Booster feedback policy (#755)

This is the policy for how Booster tells a person what happened after they
clicked something. It is documentation only. It changes no runtime behaviour;
the delivery plan below says which pull request changes what.

Baseline: verified against `origin/main` at `719febfa` (1.0.0-beta.45). The
shipped behaviour it describes today is in
[Enhanced administration interactions](enhanced-admin-interactions.md) and
[Notice placement](notice-placement.md). Where this policy is stricter, those
documents describe the current state until the pull request named in the plan
changes it.

## Principle

The user's click defines scope. Anything a person starts and waits on gets the
same pattern, wherever it lives:

1. A pending state while it runs: a busy control, announced to assistive
   technology.
2. Success: a snackbar that dismisses itself.
3. Failure or any result that is not a success: an inline message next to
   where it is most useful. It persists and never auto-dismisses. A user-initiated failure also shows a dismissible
   snackbar with the summary. **Show details** appears only when the inline
   notice offers more, such as an explanation, a relevant link, or a
   disclosure. Activating it brings the extra information into view and
   opens the disclosure when present. A summary-only warning, such as a
   settings save during a provider rate limit, has only the dismiss control.
4. A neutral outcome that is not a failure, such as a check that was not run
   because updates are off, is an `info` snackbar that dismisses itself, with
   the longer explanation inline.

Conditions that exist without a click (credential expiry, background
deployment failures, secrets or database blockers) are not feedback and stay
where they are.

## Component

The snackbar host is the WordPress global `wp.components.SnackbarList`. It is
the single approved exception to the `@wordpress/ui` rule, because
`@wordpress/ui` 0.26.0 exports no Snackbar or Toast. The exact exception, scope,
versions checked and revisit trigger are recorded in the
[component package section of the composition
contract](admin-composition-contract.md#component-package-direction).
This is not package adoption. Booster owns the host, the timer and the queue;
the mechanics stay swappable so the component can be replaced if
`@wordpress/ui` gains a snackbar or toast.

## Rules

Each rule is written to be implemented and tested.

| Rule | Statement | Test |
| --- | --- | --- |
| R1 Scope | A user-initiated action that the person waits on follows the principle above. Scope is decided by the click, not by the page or the kind of control. | Every producer in the inventory is classified; a producer outside the inventory fails review. |
| R2 Confirmed success only | A success snackbar is shown only for an outcome the server confirmed (persisted or accepted). A click, an HTTP 200 or a generic success event is not confirmation. | Unit test: no snackbar without a closed success code carried by the confirmed response. |
| R3 Failure never snackbar-only | Every failure that can produce a snackbar pointer also renders an inline message beside the control, field or row it concerns. The inline message persists until the person resolves or dismisses it. | For each failure code that can reach the snackbar, assert the inline region exists in the same response. |
| R4 Failure never auto-dismisses | A failure or warning pointer has an explicit dismiss control and no timer. A pointer is the default for every user-initiated failure or non-success result; the inline message is the record. Success and info have the one timer. **Named modal exception:** failures rendered inside an open `aria-modal` dialog (credential add/replace/delete/swap, signing secret add/rotate, and manual webhook setup) stay inline inside the dialog and never trigger a snackbar pointer, because `#wpwrap` is `inert` while the dialog is open and focus remains inside the dialog. | Config test per kind: success and info have a timer, a pointer does not; every non-dialog failure or non-success result carries `data-feedback-key`, while modal error regions omit it and the host ignores notices inside `[aria-modal="true"]` / `[role="dialog"]` / `[role="alertdialog"]`. |
| R5 One duration | Success snackbars use one universal duration, a single constant of 10 seconds. It is not set per call site and can be tuned later by changing that one value. | Static test: exactly one definition; no call site passes its own duration. |
| R6 Placement | Bottom of the viewport, horizontally centred in the Booster frame (the `.wrap.ran-booster-admin` box, whose width differs by screen), not in the WordPress content column; at 782px and below, where the frame fills the viewport, centred in the viewport. Width is at most 600px and keeps a gutter of at least 16px each side. Positioning uses logical CSS properties so RTL mirrors it. It never moves the layout and never depends on the Admin Shell's height. Centring is an owner decision (#880), corrected to the Booster frame by the owner; the 600px cap is this document's choice. | CSS contract test: no `left`/`right` in the host rules, frame-based centring and gutter declarations, and the host mounted in the frame and re-attached when a swap replaces it; browser check on a standard-width and a wide-collection screen at desktop, 768px and 375px widths in LTR and RTL. |
| R7 Pending state | While the action runs the initiating control is busy (`aria-busy`, duplicate submit blocked) and one polite announcement says it is working. The pending state ends in exactly one of: success snackbar, or inline failure. | Test: busy set on submit, cleared on both outcomes, one announcement. |
| R8 Queued or accepted | A queued or accepted result (for example bulk "Queued N updates") is a success snackbar that includes one action linking to Activity. There is no separate message history or recent-messages list. | Test: the action is present and its URL is Core-built. |
| R9 Stay local | Copy-to-clipboard confirmations and migration or Blueprint apply results stay where they are. Progress that has its own region (package update progress, Transporter) keeps its in-progress display local; its final success still goes to the snackbar (R1). | Allowlist test: these in-progress displays never call the host; the final success does. |
| R10 Stay notices | Background or system conditions never use the snackbar: credential expiry, background deployment failure, secrets-runtime and database blockers, unsupported multisite, extension update warning, Core self-update guidance, Needs attention. | Allowlist test: no `admin_notices` callback calls the host. |
| R11 Dialogs | Destructive or irreversible confirmations stay in dialogs (#782). The snackbar shows only the result afterwards. | Not applicable; routed by #782. |
| R12 Qualified success | Owner decision: a warning suppresses the success snackbar. A result that carries a warning or partial outcome (saved-before-reinstall, repository check skipped) is therefore not reduced to a success snackbar; it gets a warning pointer and stays durable and inline. An `info` item does not qualify a success. | Producer test: a result with a warning produces no success snackbar. |
| R13 One copy source | The snackbar text comes from the same Core copy source as the inline text for that outcome. It is never a second string. Provider and add-on text reaches the snackbar only through the existing bounded-message screener. | Test: the snackbar message equals the string from the shared source for the same code. |
| R14 Static fallback | Without JavaScript the same result renders server-side as a Core notice. With JavaScript the host converts that element into the snackbar without leaving a duplicate. A result that is not a success has one element, its inline notice, which carries the closed key and `role` (`alert` for an error, `status` otherwise); the host reads the key, intent and first paragraph from it, so no hidden duplicate and no stylesheet rule is involved. If the host never mounts or `show()` fails, the notice is still there; the host's pointer is silent, so nothing is announced twice. A success item is the visible static result. | No-JS and JS-on browser checks; exactly one visible result per event. |
| R15 Never lose a confirmed result | If the host cannot render (component or its styles missing), the confirmed result stays visible in its static form. | Test: with the host unavailable, the static result remains. |
| R16 No data in URLs | Redirect URLs carry no display text. Closed codes and identifiers only. | Test: no redirect query value contains message text. |

Check releases is the model case. Its success reads, for example, "Release
check complete. No newer eligible release was found." The outcome clause comes
from the same source as the inline release status, not from a second string.
On `origin/main` the notice string (`refreshed_result_message()`) and the status
string (`release_status_message()`) in `ReleaseManagementDisplay` are separate.
P1 derives both from one source for this producer.

A check that did not succeed never uses success intent or claims a release was
or was not found. Its inline notice carries the key and is the
one element; the host reads the summary (its first paragraph) for the snackbar,
and the notice adds a detail line. Both come from one copy source
(`FeedbackFlash::check_result()`).

| Result code | Updater status and reason | Intent | Summary |
| --- | --- | --- | --- |
| `refresh_skipped_disabled` | skipped, `policy_disabled` (package setting) | info | Check not run. Updates are off for this package. |
| `refresh_skipped_forced_off` | skipped, `policy_forced_off` (site configuration) | info | Check not run. Site configuration turns updates off. |
| `refresh_newer_while_off` | succeeded, `newer_release_observed`, read-only check while updates are off | info | Newer release X available. Updates are off for this package. |
| `refresh_current_while_off` | succeeded, `no_newer_candidate` or `no_candidates`, read-only check while updates are off | info | Checked: no newer release. Updates are off for this package. |
| `refresh_recent` | read-only check skipped because a check of the package completed within the last minute (newer, current or rejected); any other result starts no cooldown | info | Checked a moment ago. |
| `refresh_unchecked` | skipped for any other reason, or no check observed (for example a filter or another plugin blocked it) | warning | Releases were not checked. Use Check releases to retry. |
| `refresh_rejected` | rejected | warning | The newest release cannot be used. |
| `refresh_check_failed` | failed | error | The release check failed. |

While updates are off, Check releases asks the updater's read-only check, which
never offers an update. The answer is neutral, not a success: the check ran,
but updates stay off, so it is `info` like the other updates-off results and
names the version (without build metadata) only when it is a bounded
letters, digits, dot, underscore and hyphen token. An updater that does not answer keeps
`refresh_skipped_disabled`; the read-only check is not asked for manual or
automatic packages.

Activity keeps the checks that ran, without letting WordPress's own refreshes
bury them. A manual Check releases that ran always records its row, including a
skipped one. A background or native refresh that is skipped by policy
(`policy_disabled` or `policy_forced_off`) records a row only when the package's
newest Activity row is not the same skip, or that same skip is older than
`ActivityStore::SKIPPED_HEARTBEAT` (24 hours), so an unchanged policy adds at
most one row a day. A background skip whose history cannot be read is
dropped on a best-effort basis. A manual click inside the one-minute cooldown (`refresh_recent`) ran no
check and records nothing. Activity rows are never updated or collapsed, and
`discovery_not_admitted` skips record as before. "Last recorded check" in
Release details shows the newest result that is not a skipped row, and shows a
skipped row only when the package has no other result.

The result also carries the updater's closed reason (`check_reason`, for
example `policy_disabled`) so a caller other than the page can read it.

Change release track confirms through the same flash
(`release_channel_changed`), and Use branch confirms through a pre-switch
dialog (or signed inline no-JS confirmation step) before installing the chosen
branch build and flashing `branch_restored` (`"Switched to Branch. The chosen
branch build was installed and Updates are set to Manual."`), with both
sentences taken from `FeedbackFlash::release_operation_success()`, which the
inline notice also uses. Their failures keep the signed inline result. Use
releases confirms via a pre-switch dialog (or inline no-JS confirmation step)
and replies before its source change commits at the end of that request, so its
result always travels as the signed result. The top of the package settings
page it lands on reads the stored source back and settles it into
`release_enabled` (`"Switched to releases. Version ... is installed."`),
`switch_failed_unchanged`, or
`switch_not_confirmed` (`"Booster hasn't confirmed the switch yet..."`). Only
a confirmed switch shows the installed version and update policy in a success
snackbar. The same message is visible on the page without JavaScript.

Reinstall, update and remove follow the same pattern as saves. Release,
webhook and extension successes follow it too.

Manual readiness checks on the package edit screen follow the same contract:
**Branch readiness → Check now** updates in place via HTMX (with native `GET`
fallback) and emits `package_branch_check_verified` on verified outcomes or a
`package_branch_check` pointer on warning/error and changed-repository outcomes;
**Release readiness → Check now** uses the `Check releases` flash and coded
notice path above; and **Switch to releases → Check / Recheck** emits
`release_switch_check_ready` (HTMX fragment item or no-JS flash) when all gates
pass, or a single `release_switch_check_notice` / `release_switch_check` pointer
on cooldown, check error, or failed gates without double-announcing.

## Behaviour

| Aspect | Specification |
| --- | --- |
| Queue | At most 3 visible, newest last. When a fourth arrives, the oldest success is dropped first. A pointer to a persistent error is never dropped by the queue (activating its Show details action removes it). What happens when three pointers are visible and a new item arrives is not yet decided; until it is, a new success is announced politely and its static form is kept (R15), and a new pointer is omitted because its inline message is the record. To be revisited after use (see Open decision). |
| Duplicates | Each item has a key (the closed code). An item's identity is its key, intent and text. An identical repeat never produces a second snackbar: it resets the timer. Any other message, including the same key with different copy or intent (two bulk policy changes, or the bulk plugin state as a success and then as a warning), is its own item, bounded by the queue limit. |
| Duration | Decided: one constant, 10 seconds (R5), tunable later in that one place. WordPress's own `Snackbar` hard-codes 6 seconds and cannot be configured or paused, so the host renders success items with the explicit-dismiss presentation (which also gives the dismiss control) and owns the timer that removes them. |
| Pause | The timer pauses while the pointer is over the item or focus is inside it, and resumes with the remaining time. This is Booster-owned. |
| Dismiss | Every item has a dismiss control reachable by keyboard. Escape while focus is inside the item dismisses it. |
| Focus | The host never moves focus. If the item that holds focus is removed, focus returns to the control that started the action, or to the nearest sensible control (existing behaviour). |
| Politeness | Success and accepted: polite, using the component's own announcement. A failure pointer is silent in the snackbar (empty `spokenMessage`) because the inline message owns the assertive announcement. Booster never announces the same event twice. |
| Pending | Busy control plus one polite announcement through `ranBoosterAnnounce`. |
| Reduced motion | No animation runs under `prefers-reduced-motion: reduce`. |
| Mobile | At 782px and below the host is the viewport width minus a 16px gutter on each side and sits above the safe-area inset. |
| RTL | Logical properties only; the host mirrors in an RTL locale. |
| History | The transient host is removed before HTMX serialises history and on `pagehide`, so a restored page never replays a confirmation. |
| No JavaScript | The result is a Core notice in the notice destination before the shell (see Notice placement). With JavaScript the host consumes that element by its `data-feedback-key` and removes it. |
| Multisite | The host works on network admin screens that use the Booster shell. Any stored result is keyed per user and per site. |

## Visual treatment

The snackbar is not the stock black pill with white text. It is styled by
intent so it reads as part of the same system as the `@wordpress/ui` Notice and
the Badge, even though `SnackbarList` is the approved component exception.
The four intents map to the Notice and Badge token families: success, error
and warning one to one, and `info` to the info family, so a snackbar and its inline Notice share a hue. This is CSS over the
`SnackbarList` host (class and `icon` passed per notice, selectors scoped to
the Booster host class). It adds no component. P2 owns it.

WordPress's default `.components-snackbar` is `rgba(0, 0, 0, 0.85)` with
`#fff` text, a 4px radius and a hard-coded shadow. P2 overrides all of these
with the tokens below. It uses the same `--wpds-*` tokens as Notice
(`.ran-wp-ui-notice.is-*` in `assets/lib/ran-booster-wp-ui-static.css`, and the
`[data-ran-booster-ui-notice-intent]` mapping in
`assets/ran-booster/25-admin-primitives.css`). Booster bundles these tokens
(`assets/lib/ran-booster-wpds-tokens.css`, `@wordpress/theme` 4.0.0) for
WordPress before 7.1. Every token name below was checked in that file.

| Role | Success | Info | Failure pointer (error) | Warning |
| --- | --- | --- | --- | --- |
| Surface | `--wpds-color-background-surface-success-weak` | `--wpds-color-background-surface-info-weak` | `--wpds-color-background-surface-error-weak` | `--wpds-color-background-surface-warning-weak` |
| Border (1px) | `--wpds-color-stroke-surface-success-strong` | `--wpds-color-stroke-surface-info-strong` | `--wpds-color-stroke-surface-error-strong` | `--wpds-color-stroke-surface-warning-strong` |
| Text | `--wpds-color-foreground-content-success` | `--wpds-color-foreground-content-info` | `--wpds-color-foreground-content-error` | `--wpds-color-foreground-content-warning` |
| Icon | `--wpds-color-foreground-content-success-weak` | `--wpds-color-foreground-content-info-weak` | `--wpds-color-foreground-content-error-weak` | `--wpds-color-foreground-content-warning-weak` |

The Badge uses the non-weak surface tokens
(`--wpds-color-background-surface-success`,
`-error`, `-warning`) with the same text tokens. The snackbar uses the weak
surface like Notice because it carries a sentence, a border and an icon, as
Notice does. Both resolve to the same hue per intent.

- **Warning** is a pointer to its inline warning, never a standalone message.
- **Info** is blue, the Notice info tokens, and is the only intent besides
  success that dismisses itself. Success, error and warning pairings are
  measured below; the contract test measures info the same way.
- **Focus.** The dismiss control and the action link use
  `--wpds-color-stroke-focus` with a `--wpds-border-width-focus` ring, the same
  token the bundled `@wordpress/ui` styles and `25-admin-primitives.css` use.
  The ring has 5.2 to 5.4:1
  contrast against each weak surface. Do not use the WordPress component's
  own accent ring.
- **Shape and spacing.** Radius `--wpds-border-radius-lg`; padding
  `--wpds-dimension-padding-md`; gap between glyph, text and controls
  `--wpds-dimension-gap-md`. Stacked items keep WordPress's own 8px list
  spacing. Pixel literals: the 1px border, the 600px width clamp, the 24px
  and 16px bottom offsets (as spacing tokens) and the 2px focus offset.
- **Icon.** The `SnackbarList` icon uses the same decorative 24px SVG and
  intent colour as the static Notice, copied from the shared per-page icon
  template. It aligns to the top at the start of the message; its empty
  accessible role leaves the message and controls available to assistive technology.
- **Contrast (WCAG AA).** Computed from the token values in the bundled file.
  Text on surface: success 15.2:1, info 15.6:1, error 15.6:1, warning 15.7:1 (needs 4.5:1).
  Icon on surface: 4.9:1, info 4.85:1, 5.3:1, 4.9:1 (needs 3:1). Focus ring on surface:
  5.2 to 5.4:1 (needs 3:1).
  The border is a deliberate deviation from Notice. Notice uses the plain
  `stroke-surface-*` token (1.7 to 1.8:1 against its own surface). A floating
  snackbar sits on the page background, not only on its own surface (the weak
  surface against the `#f0f0f1` page is 1.07:1), so its edge must meet 3:1
  against the page. The `-strong` stroke does: 4.46 (success), 4.97 (error) and
  4.58 (warning) and 4.51 (info) against `#f0f0f1`, and 4.9 to 5.3 against the snackbar's own
  surface. Text, icon and fill stay the same as Notice.
- **Dark and light.** The bundled token file defines no dark values and
  there is no dark content theme (the Midnight admin colour scheme changes the
  chrome, not the content palette), so there is one palette today.
  P2 uses only `--wpds-*` tokens and no colour literals, so a dark theme
  delivered by `wp-theme` applies without a change here.
- **Forced colours.** A minimal `@media (forced-colors: active)` block sets the
  border to `CanvasText`; the surface, text, glyph and focus ring are left to
  the user agent, so nothing relies on a background colour. Intent stays
  readable without colour through the glyph shape and the message text. A
  contract test covers the block. It is not yet verified in a browser.
- **Motion.** Booster adds no animation or transition and uses no motion
  token. Enter and exit are `SnackbarList`'s own, which it disables when the
  user prefers reduced motion. A contract test keeps the host rules free of
  `transition` and `animation`.
- **Gaps in the token set.** No token fits the elevation. The token file has no
  shadow or elevation token, so the host uses one soft shadow
  (`0 2px 8px` of `--ran-booster-color-black-a15`) in addition to the
  `-strong` border. No other intent lacks a token.
- **Check.** P2 records a visual check per intent in light, at desktop, 768
  and narrow widths and in RTL, with the computed contrast, in the pull
  request. The forced-colours check is not done.

## Copy and the shared failure vocabulary

Core owns all feedback copy. A feedback event is a kind, a closed code and an
optional subject. One `code` to copy function serves the inline error region,
the snackbar, the Activity row and the notice. This policy adds no second
catalogue.

Failure reasons follow the shared standard in #856 and #868: providers supply
reason codes and typed facts, never display text, and Core maps reason to copy.
Provider or updater detail goes through `FailureText` in display mode and
appears only in Activity or diagnostics detail, never in a snackbar title. A
failure pointer repeats the short inline title only.

Today the code to copy map is `DeploymentOutcomeMessage::for_code()` and
`for_activity()` plus `__()` strings in controllers. The shared vocabulary
(#856, #859, #868) is not in this tree: `ran/updater-support` is locked at
`v1.0.0-beta.4`, and Core source contains no `FailureText` or `ProviderFailure`.
The failure-copy integration therefore follows #859 (P5). The success
vocabulary is internal to Core and does not wait for it.

## Inventory of existing producers

Counts come from the repository at the baseline above and are minimums: a
helper is counted once. The Disposition column states where each category goes.

| # | Category | Count | Disposition |
| --- | --- | --- | --- |
| A | Dashboard message queue (`Dashboard::add_message`, `add_failure_message`, `add_message_with_context`, rendered by `views/notices.php`) | 31 call sites in 6 files | Success moves to the snackbar. Errors, warnings, `already-managed`, storage and provider unavailable stay inline. A user-action failure or non-success result also gets a pointer. |
| A1 | Package install, update, edit, unlink, delete success (`add_success_notice`) | within A | Moves to the snackbar. |
| A2 | Bulk update summary (`add_bulk_notice`) | within A | Queue acceptance moves (R8, links to Activity); the notice stays as the progress region. The final result stays a known deviation (R9). |
| B | Global `admin_notices` registrations | 9 registrations plus the signed-outcome fallback | Stay as notices (R10), except the release operation notice, which is user-initiated: its success moves and its failure becomes inline. |
| C | Signed operation outcomes (`SignedAdminInteractionFlow`, Admin Interaction API 3) | 1 flow; kinds SUCCESS, ACCEPTED, VALIDATION_FAILURE, UNEXPECTED_FAILURE | SUCCESS and ACCEPTED move. Failures stay in the declared inline region. Message text leaves the URL (R16). Add-ons get this through `respond()` with no new API. |
| D | Redirect-with-query-arg results | 6 producers, 5 query vocabularies | Success moves, failures stay inline. Transport is decided: per-user one-shot flash (see Server-to-page transport). |
| E | Existing snackbar (`presentGeneralSnackbar`) | 1 host, 3 consumers | Kept and generalised into the single host. |
| F | Inline live regions and result markup in views | 54 matches in 27 files under `views/` and `RAN/` (the JavaScript in `assets/` adds more) | Stay. They are field, row and per-control feedback. Confirmation paragraphs duplicated next to a save become redundant. |
| F1 | Copy-to-clipboard confirmations | within F | Stay local (R9). |
| G | `ranBoosterAnnounce` callers | 15 in 6 files, plus one direct `wp.a11y.speak` | Stay as the fallback and pending announcer. The host announces itself; never both. |
| G1 | `ranBoosterNotice.create` and `setIntent` | 10 in 5 files | Stay (contextual info and warnings). Portability results stay local (R9). |
| H | Dialogs, `window.confirm`, leave protection | 3 custom dialogs, 5 `window.confirm`, 2 `beforeunload` | Stay (R11); migration is #782. |
| I | Status badges, Overview, Needs attention, credential health | several | Stay. |
| J | Activity, diagnostics, email, logs | several | Stay. Activity is the destination for queued and accepted links (R8). |
| K | Add-on contributed feedback | via API 3 | Eligible outcomes use the host through `respond()`. Add-ons' own `admin_notices` are outside Core. |

### Category notes

- **A.** Producers are `Dashboard` (4 uses), `Dispatcher` (2),
  `BoosterServiceProvider`
  (1), `DeploymentAdminController` (4), `PackageAdminController` (12) and
  `ProviderProfileAdminController` (8). The three definitions in `Dashboard`
  are not counted. Messages live for one request.
- **B.** The nine registrations are: credential expiry, background deployment
  failure, secrets runtime and database compatibility notices, and the native
  update warning (`Booster.php`); `CoreSelfUpdateDevelopmentNotice`;
  `ReleaseManagementControls::render_operation_notice`; the unsupported
  multisite notice (network admin only); and the extension update warning
  (`ExtensionUpdates`). The signed-outcome fallback is registered at runtime by
  `SignedAdminInteractionFlow`.
- **C.** `signed_outcome_url()` used to put the message (up to 255 characters)
  in the redirect query string, the one display text in a URL. P4 removes it
  (R16): the text travels in a separate one-shot per-user row, claimed after
  the signed marker verifies. Add-on text is open, so it cannot be a closed
  flash code; see the exception under Server-to-page transport.
- **D.** Extension install and activate (`ran_booster_extension_result`),
  package results (`ran_booster_result`), bulk results (`ran_booster_bulk_*`),
  release management redirects, webhook management
  redirect, and the dispatcher `redirect_to`. Package and bulk results already
  carry closed tokens only.
- **E.** Consumers are General Settings saves, package plugin and theme settings
  saves, and provider profile saves. It is HTMX-only, shows one item at a time
  (id `general-save`), is positioned with physical `left`/`right` and a
  JavaScript-measured `--ran-booster-snackbar-center`, and falls back to local
  text if the component or its styles are unavailable.

## Delivery plan

The owner merges each pull request. Per owner decision 8, the transport (P1) and
the host (P2) are built in parallel against the interface contract below, so two
pull requests are open at once. Budgets are estimates. Each
pull request names its Core invariant, the rejected smaller alternative and the
projected production-line, type, public-seam and persistent-state delta before
coding, per `AGENTS.md`.

| PR | Content | Production | Tests | Docs | Depends on |
| --- | --- | --- | --- | --- | --- |
| P0 | This policy and the exception record | 0 | 0 | this document | none |
| P1 | Transport: the per-user one-shot flash, one consume point on Booster screens, the static notice fallback, Check releases wired end to end as the first producer. It leaves message text in the signed-outcome URL (R16 is P3 and P4) and emits no Activity link (P3 adds it with the queued producers). Check releases emits `data-feedback-target` and a pointer for every warning and error result (an info result stands alone) | about +110 PHP, +27 CSS | about +310 | about +26 (`notice-placement.md`) | P0 |
| P2 | One client host (`ranBoosterFeedback.show()`): generalise `presentGeneralSnackbar`, queue of 3, Booster-owned timer and pause, CSS-only logical positioning, mobile gutters, dedupe against the static element, remove the JS centre measurement, and the intent styling in Visual treatment (success, info, error pointer, warning; Notice and Badge tokens, CSS over the host, no new component, visual check per intent) | about +80 / -110 JS, +30 CSS | about +180 | about +20 | P0 and the interface contract (parallel with P1) |
| P3 | Move existing producers on current strings: package install, update, edit, unlink, delete, reinstall, update and remove operations, bulk with Activity link, other release results, extension install and activate, webhook results (webhook results moved to P4 with the signed outcome flow). Each adopts `data-feedback-target` and a pointer for its non-success results, and the Activity link where results are queued. Failures stay inline. The signed result address is stripped on first render, so a reload or Back never shows an earlier result | about +60 / -120 | about +150 | about +10 | P1, P2 |
| P4 | Signed outcome and add-on path: SUCCESS and ACCEPTED use the transport, and message text leaves the signed-outcome URL (R16); document that add-ons get the snackbar through `respond()` | about +30 / -90 | about +80 | about +60 (`enhanced-admin-interactions.md`) | P1 |
| P5 | Copy integration: success titles from the one code to copy function; failure copy through it; `FailureText` display mode for Activity detail only | about +60 | about +120 | about +30 | #859 landed and the `ran/updater-support` bump |
| P6 | Evidence only: installed-ZIP acceptance on desktop and mobile, RTL, JavaScript on and off, reduced motion, keyboard, screen reader, single site and multisite | 0 | 0 | about +80 (`docs/evidence/`) | P1 to P5 |
| P7 | Retire presenters and styles once no consumer remains | about -80 | about -40 | about +5 | P3, P4 |

Order: P0 first. P1 and P2 run in parallel, then P3 and P4. P5 follows #859. The
failure-copy integration is P5 only.

### Tests and evidence required per pull request

Every pull request runs `composer check` and `pnpm check`.

- P1: PHPUnit for capability and nonce on the producing request, closed codes
  only (no secret-shaped input survives), expiry or single use as the chosen
  transport requires, per-user and per-site isolation, and no display text in
  any URL.
- P2: Node tests for queue limit and eviction order, dedupe by
  `data-feedback-key`, timer
  and pause, dismiss and Escape, focus return, `pagehide` and
  `htmx:historyRestore` teardown and snapshot exclusion, no double `wp.a11y.speak`, and the
  host-unavailable fallback. CSS contract tests for logical properties and
  reduced motion.
- P3 and P4: a test per moved producer that success calls the host, failure
  renders the inline region, and a warning suppresses the success snackbar. A
  no-JavaScript submit for each moved producer. The R10 and R9 allowlist tests.
- P5: the snackbar message equals the shared copy for the same code; no
  provider-supplied display string reaches a template.
- P6: screenshots at desktop, 782px and 320px, LTR and RTL; axe on a screen with
  a visible snackbar; keyboard dismiss and Escape; a screen reader check of a
  success and an inline failure; Needs attention unchanged; the exact installed
  archive and its hash.

## Server-to-page transport (decided)

A server result reaches the next page load through a per-user one-shot flash.
As implemented in P1 (#876), the handler stores one user-meta row,
`_ran_booster_feedback_flash`, holding `{site, at, codes}`: the site, a time,
and at most three closed codes, with a 60 second lifetime. The next Booster
shell render reads and deletes it, and Core resolves each code to fixed copy
at render time. There is no event id and no subject. Codes are deduplicated,
so two events with the same code in one render collapse to one message; that is
accepted. The flash holds no message text and nothing about it appears in the
URL. No secret, provider response, path or exception text may enter it, and
unknown codes are dropped on write and on read. A later `FeedbackFlash::enqueue`
replaces an unread flash, and `render()` requires `manage_options`.

**Owner-approved exception: signed-outcome display text.** An add-on's
`respond()` message is open, bounded display text that no closed code can
represent. The owner approved one narrow, bounded exception: a separate
user-meta row, `_ran_booster_interaction_outcome`, holding `{at, site, action,
message}`. It lives 60 seconds and belongs to one user and one site. A marker
must verify before a matching row is read. The signed interaction marker binds
operation, target and destination. The row is presentation only: it is never
an Activity, incident or recovery source, and it does not widen `FeedbackFlash`,
which stays closed-code only. No new catalogue or API 4 is introduced.

The earlier release-workflow provisioning bot that previously shared this row
was retired before 1.0 (#1252). Expired rows are reaped on an administration
load, and uninstall removes the key.

Claims and stale-row cleanup use one conditional database delete scoped to the
user, metadata key and exact serialized value, followed by user metadata cache
invalidation even when no row is deleted. A failed or zero-row delete never
claims text. Identical duplicate rows are removed together; case-distinct values
remain distinct. This bypasses the standard metadata deletion filters and hooks,
which do not offer an atomic value-bound delete. A disposable WordPress/MySQL
barrier proof exercises replacement, cleanup, competing claims and database
failure; the in-memory test double is not evidence of database atomicity. The
standalone proof is not currently run by CI, so this property is not continuously
checked.

For signed interactions, a missing, expired, replaced or unwritten row shows a
fixed neutral persistent info notice on every landing, because an enhanced
success reloads the page as a full page too. The notice says: "The result details are not available. Check
the page or Activity for the current state." It does not advise a retry or say
the operation failed.

### Interface contract between the flash (P1) and the host (P2)

This section is the single source for the contract.

- The server emits one container,
  `.ran-booster-feedback[data-ran-booster-feedback]`, per source on a Booster
  admin screen: the flash, the Dashboard messages and the extension result.
  One response can hold the flash container and one of the others; the host
  consumes every container it finds.
- Each result is an item, `.ran-booster-feedback__item`, with
  `data-feedback-key` (the closed code), `data-intent` (`success`, `info`, `error`
  or `warning`) and `role` (`alert` for error, `status` otherwise). Its text is
  fixed Core copy.
- A result that is not a success is not an item. Its inline notice carries
  `data-feedback-key`, and the host reads the intent from
  `data-ran-booster-ui-notice-intent` and the summary text from the notice title
  (`.ran-wp-ui-notice__title`) when present, or otherwise the first paragraph of
  the notice content. The notice stays in the page, is the pointer's target and
  is marked taken once shown. Non-dialog row and panel failures — Check
  releases, package, bulk, and extension results, General Settings scope
  errors and partial-save warnings, Credential Validate row errors, Public
  Lookup Profile Save errors, Troubleshooting partial diagnostics results,
  Logging capture failures, and non-modal signed-interaction failures
  (`interaction_<kind>`) — carry `data-feedback-key`
  (see [Request-scoped feedback items](notice-placement.md#request-scoped-feedback-items-755-p3)).
  Notices inside `[hidden]`, `[inert]`, `[aria-modal="true"]`, `[role="dialog"]`,
  or `[role="alertdialog"]` are ignored by the host under the R4 modal exception.
- Optional: a `.ran-booster-feedback__activity` link to Activity for queued or
  accepted results (P3).
- Without JavaScript the items are the visible static fallback, styled as a
  normal notice. The host converts a success item into a snackbar and removes
  the static element, leaving no duplicate (R14). A coded notice stays, and its
  snackbar is an info message or only a pointer to it. A failure is never
  snackbar-only (R3).
- The host never evicts a live pointer to make room (see Behaviour); it drops
  a pointer only when its target leaves the page, or when a coded notice it
  took is hidden or released (its taken mark cleared) for a new result.

If this proves arduous or becomes another subsystem to maintain, P1 falls back
to signed data-free tokens without message text, as package and bulk results
use today, and the owner is told.

## Known deviations

- **Bulk update final result (R9).** The queue summary stays the live update
  progress notice (`ran-booster-packages.js`). Queue acceptance is covered:
  the notice carries the key `bulk_update_queue`. When nothing is skipped, the
  host shows the summary as a success snackbar with a View activity action and
  strips the result query arguments from the address. When any package is
  skipped (R12), Core renders a separate short title on the notice (for
  example, `"2 plugins skipped."`) distinct from the live progress paragraph;
  the host shows that short title in the warning snackbar pointer with **Show
  details**, while the inline notice preserves the full sentence, skip reasons,
  and View activity link, and leaves the result query arguments intact across
  reload. The notice stays because it is the progress region, and the poller
  rewrites its paragraph as soon as the page loads.
- **Settings and provider save feedback (R7, R12, R14).** General Settings
  autosave switches announce `"Saving…"` once while saving, matching explicit
  numeric saves. A partial General Settings save (settings saved, but cached
  offers could not be cleared) renders with warning styling and a warning
  pointer and suppresses the success snackbar (R12). Without JavaScript,
  successful Public Lookup Profile saves and Credential Validate checks
  complete with a POST/redirect/GET carrying a closed `FeedbackFlash` code, and
  Credential Validate renders its result once rather than duplicating a top
  notice and a row notice.
- **Confirmed in-place Core successes and Download Blueprint.** Every confirmed
  in-place Core success emitted via `ran-booster:admin-mutation-success`
  (Troubleshooting Run diagnostics, Logging Start/Stop capture, Credentials
  Validate, General Settings, Public Lookup Profile, Webhook Management, and
  Transporter fragment row actions) as well as a clean Download Blueprint
  confirmation displays a 1-line success snackbar through `ranBoosterFeedback`
  (with R15 static fallback when the host is unavailable). Multi-row
  Transporter Apply and Migration reports stay inline (R9), and qualified
  warnings (such as Blueprint requirement-omission warnings) stay durable and
  inline without a success snackbar (R12). Add-on outcomes delivered through
  `SignedAdminInteractionFlow::respond()` follow the same rule on Booster
  screens (`success()` and `accepted()` render as snackbars; validation and
  unexpected failures stay inline).
- **Package edit saves.** Package settings saves complete via full WordPress
  PRG (`HX-Redirect`) and deliver their confirmed result through the normal
  page-load feedback host.
- **Result addresses and reload persistence.** Success and `info` snackbars are
  one-shot: when the host consumes only timed (`success` or `info`) items on a
  load, it strips the PRG result query arguments (including signed interaction
  markers) with `history.replaceState` so a reload or Back never replays a
  completed toast. When a load contains a failure or warning inline notice, the
  host leaves the result query arguments intact so reloading with JavaScript
  enabled still shows the inline failure notice, matching no-JavaScript reload
  behaviour. A pointer that is not shown (no host, no inline target, no room)
  leaves the address untouched. Signed-outcome text rows are still claimed once
  on first view; without JavaScript or after a failure reload of a claimed row,
  the server shows its neutral fallback notice instead of replaying stale text.

## Open decision

Revisit the queue order (see Behaviour) after it has been seen in use. No other
decision is open: the duration (10 seconds, one constant), the transport, the
exception and rules R1 to R16 are decided.

Undecided until then: what happens when three pointers to persistent errors are
visible and another item arrives. Until it is decided, a new success is
announced politely and its static form is kept (R15), and a new pointer is
omitted because its inline message is the record. The host must not evict a
pointer to make room.
