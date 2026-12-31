# WordPress-native administration composition contract

RAN Booster Core exposes a small set of WordPress actions and filters through
which compatible add-ons can contribute to existing Booster administration
surfaces.

Core also retains a separate, bounded public add-on tab API for a plugin whose
workflow genuinely requires its own dashboard surface. The hooks documented
below replace the former Documentation and Package Extension registries; they
do not replace or deprecate dashboard-tab registration. An add-on owns its tab
key; a request for a `tab` that is not a built-in tab or a currently registered
add-on key (including the key of a deactivated add-on) renders Core's
"Page not found." notice instead of Overview.

The hooks belong to concrete Core surfaces. Core owns their routes,
capabilities, base projections, tables, wrappers, validation, escaping and
unavailable states. Add-ons may enrich the documented data or append one
bounded section; they may not replace a Core template or receive the service
container, database repositories, provider clients, credential store or
secrets sidecar.

This is not a WordPress sandbox. An installed plugin is trusted PHP. The
contract limits accidental coupling and what Core deliberately supplies; it
does not make a malicious plugin safe.

Eligible add-on-owned forms contributed through these surfaces can opt into
Core's shared HTMX lifecycle and feedback without carrying their own UI
updater. The separately versioned
[Enhanced administration interaction API](enhanced-admin-interactions.md)
documents that transport and presentation contract; it does not expand any
composition hook or authorization boundary described here.

## Component package direction

Administration component replacements use the specific `@wordpress/ui` package.
An alternative requires express owner authorization for the named component and
scope. Generic WordPress styling, `wp.components` / `@wordpress/components`,
custom reskins and prior screenshot approval do not establish that exception.
Record the actual public export, exact package version, built artifact and
shared runtime evidence before claiming adoption. Native functional and
no-JavaScript fallbacks remain required and are distinct from adoption.

The owner-approved current combined foundation and adapter ceiling is 166,090
raw bytes and 33,383 summed gzip bytes. The 8 November 2026 approval covers the
current Documentation composition and released Admin Shell 2.1.1 uptake,
including the matching build and runtime-test guards. This is 170 raw bytes and
56 summed gzip bytes above the temporary Documentation preview allowance.
It does not authorize another component family or replace the separate overlay,
Switch-only or Link pilot limits. Release, publication and consumer acceptance
remain separate decisions.

Existing source and installed previews retain their actual implementation
identity; this direction does not authorize an automatic rollback or broaden
protected action authority. Preserve current sites and recoveries. A concrete
unsupported public API or runtime constraint needs an explicit owner exception
or revised scope. Source, build, installed evidence and owner acceptance remain
separate, and all merge/publication holds continue.

### Dialogs and confirmations

Administration surfaces use a dialog only for:

1. **Creating or changing something that lives elsewhere, without losing your
   place** (for example, adding or editing a credential or webhook secret).
2. **One decision about one thing that has no natural place on the page** (for
   example, deleting a credential, removing a webhook, deleting a webhook
   secret, discarding unsaved changes, Review release, Branch Reinstall, the
   final confirmation of Switch to releases and Switch to branch — owner ruling
   2026-12-09 on `#1652`; Step 1 and Branch readiness stay inline in the card,
   and server-rendered inline confirmation remains the no-JS fallback — or
   direct branch-to-branch switching on Branch packages — `#1680` / `#1651`,
   with server-rendered inline confirmation as its no-JS fallback).
3. **Read-only details that would crowd the page** (for example, Extension
   details, Release setup guide, or Manual setup).

Do not use a dialog for a step in a flow that already lives on the page
(repository lookup or package install) or for a second confirmation where the
page already confirms inline (the danger-zone removal checkbox).

- **Component choice (`@wordpress/ui` 0.26.0):** use `AlertDialog` through
  `ranBoosterOpenDialog.confirm` for destructive or irreversible confirmations
  (reinstalls, deletes, and unsaved-change discards) and `Dialog` through
  `ranBoosterOpenDialog` for one focused task or read-only detail view.
- **Footer layout:** every dialog footer follows `@wordpress/ui` 0.26.0 —
  right-aligned (`justify-content: flex-end`), `[Cancel] [Action]` with the
  action last, Cancel as a neutral outline button (matching
  `ButtonClasses::for( 'neutral', 'outline' )` across `Dialog`, `AlertDialog`
  confirmations, and server-rendered confirmation steps; supersedes the earlier
  minimal-cancel exception under `#1710`), and no background band.
  Footer bands belong to cards, disclosures and switch panels, never dialogs.
  Actions stay in `Dialog.Footer` while tall bodies scroll.
- **Confirmations, fallback and no-JS:** every `AlertDialog` confirmation keeps
  Cancel as the default, returns focus to the opener on Cancel or Escape, and
  falls back to `window.confirm` when the shared confirmation runtime is
  unavailable. Without JavaScript, destructive delete actions on the provider
  surface (credential delete, webhook secret delete, and Remove webhook) refuse
  unconfirmed execution and render the shared server-rendered confirmation step
  (`views/provider/confirm-action.php`) on the existing provider screen route
  with a `"Delete %s?"` / `"Remove webhook for %s?"` heading, irreversibility
  and in-use details, an inline `[Cancel]` return link, and a nonce- and
  capability-checked `[Delete]` / `[Remove]` submit. Branch Reinstall
  confirmations (package page, list row and bulk) follow the Review release
  structure — title, installed branch/commit context line where applicable
  (`Installed: <branch> @ <commit>`, or `<branch> · not deployed by Booster yet`
  without a deployed commit; bulk has no installed line), overwrite description,
  and `[Cancel] [Reinstall]` — and retain their direct native submit without
  JavaScript.
- **Native leave exception:** `"Leave Settings with unsaved or unconfirmed
changes?"` remains a native `window.confirm` prompt because it stands in for
  the browser's own leave warning during in-page navigation.

### Release track Switch and ask-first confirmation

The package Release track control (`RAN\Admin\ReleaseManagement\ReleaseManagementDisplay`)
uses the existing mounted `@wordpress/ui` 0.26.0 `Switch` export through
`assets/ran-booster-cards.js` as a second allowed host kind
(`data-ran-booster-ui-switch="release-channel"` alongside
`data-ran-booster-ui-switch="general-preference"`), staying within the existing
combined foundation + adapter ceiling (`114,000` raw / `27,000` summed gzip
bytes; zero new mounted component families).

- **Control and copy (`#1413`, `#1638` / `#1637`, `#1699`):** one switch
  labelled `"Include preview releases"` (off by default on Stable, on for
  Preview) stacked below its label heading across Install Releases, Edit managed
  Releases and Switch to releases (`#1699`; no horizontal flex override on
  `.ran-booster-release-track-control`), with an owner-approved inline
  `StatusBadge` pill (`data-ran-booster-toggle-status`, `role="status"`) beside
  the switch inside `.ran-booster-settings__switch-row` reading `"Inactive"`
  (`draft` intent, flat borderless muted grey) or `"Active"` (`stable` intent,
  native flat green) as the selection changes on all three surfaces, plus
  `"Saving…"` (`informational` intent) while submitting on managed Releases
  edit (`#1638` / `#1637`). Checked switches (both mounted `@wordpress/ui`
  `Switch` and the no-JS fallback) render in WPDS default brand blue
  (`#3858e9`) across WordPress admin colour schemes. Its disclosure summary
  reads `"Stable track"` or `"Preview track"` (or `"Unknown"` when status is
  unavailable). On managed Releases edit, its inline hint reads `"Saves when
  changed. Nothing installs until you choose a release."` paired with an
  `"About preview releases"` `Popover` explaining alpha, beta, and
  release-candidate builds (drafts excluded) (in Switch to releases: `"Adds
  alpha, beta and release-candidate builds to the release offered here and to
  update offers."`).
- **Save on change and waiting line:** with JavaScript, toggling the managed
  switch dispatches `ran-booster:ui-switch-update` immediately so the
  controlled `@wordpress/ui` `Switch` stays aligned, submits
  `admin_post_ran_booster_release_change_channel` automatically with the hidden
  `"Save setting"` button (`[data-ran-booster-toggle-save]`) as its submitter
  so `initSubmitBusy` activates busy state and announcements, and reveals
  `"Save setting"` only if an enhanced save fails. Turning previews off
  installs nothing; when a preview version is installed on Stable, the waiting
  line reads `"v%s is a preview. It stays installed until a Stable release newer
than it is published."` followed by `"To go back sooner, choose v%s below."`
  when an older or matching stable release is selectable below (shown when
  Updates is Manual; omitted when Updates is Automatic or Disabled).
- **Ask-first confirmation (two cases only):** changing the track asks first
  only when (1) Updates is Automatic (`"Updates will change from Automatic to
Manual."`, placed first whenever both apply) or (2) turning previews off
  leaves an installed preview waiting (`"v%s is a preview. It stays installed
until a Stable release newer than it is published."`, followed by `"To go
back sooner, install v%s from Releases after saving."` only when installing
  from Releases after saving is possible — omitted when Updates is Disabled).
  With JavaScript, `assets/ran-booster-release-management.js` opens
  `AlertDialog` via `ranBoosterOpenDialog.confirm` (Cancel default;
  `window.confirm` fallback only if the overlay runtime is unavailable) and
  reverts the switch without posting on Cancel. Without JavaScript, submitting
  `"Save setting"` when either condition applies saves nothing and redirects to
  a signed server-rendered confirmation step (`views/packages/confirm-action.php`)
  on the package edit route, resolved internally through Core's
  `Dashboard` → `PackagePagePresenter` →
  `ReleaseManagementControls::package_confirm_action()` path (zero new public
  WordPress hooks), with the same ask-first copy, Cancel link, and confirmed
  POST submit. Otherwise the track change saves directly.

### Form validation and field errors

Administration forms follow one validation and field-error standard (`#1445`
Part 1, extended by the 2026-12-08 owner decisions below). The full-surface
form audit (`#1445` Part 2) is recorded in
[Form validation inventory (`#1445` Part 2)](#form-validation-inventory-1445-part-2).

- **Marking required fields (owner decision, 2026-12-03):** a field required in
  every case states so in its label, following WordPress convention with
  `"(required)"`. A conditional requirement belongs in the field's hint text
  (for example, `"Required for private repositories."`). Never use a `"Required"`
  pill or badge — pills show state (`Active`, `Available`, `Paused`), not
  validation.
- **When to validate:** validate on submit. The server is the authority, and
  the same errors appear without JavaScript. Do not validate as the user types,
  except clearing a shown field error once the field value changes. `Check` and
  `Recheck` are actions with results, not form validation.
- **Field-caused lookup results (owner extension, 2026-12-08):** a `Look up`
  outcome caused by a field value renders as a field error on that field using
  the same light `ValidityIndicator` form (`aria-invalid="true"`,
  `aria-describedby`, error border, focus moved to the target field, placed
  directly under the field above its help text):
    - **Not found or private (`404`, including with a chosen credential, with no
      fallback to anonymous):** field error under **Repository** (`"Not found, or
private. Check the name, or choose or add a credential in Repository
access."`; omits `"Check the name"` and moves focus to **Repository
      access** when locked to an installed package's `Update URI`).
    - **Rejected (`401`) or expired credential:** field error under **Repository
      access** (`"<Label> was rejected. Replace it, or choose another."` /
      `"<Label> expired <date>. Replace it, or choose another."`) with a **Replace
      it** link that requires a non-blank replacement secret before saving,
      preserves form state and focus on return, and retries the lookup once.
    - **Invalid repository format:** field error under **Repository**.
    - **Connect (Branch stage 2) missing main file:** field error under
      **Subfolder** (`package_header_missing` / `package_subdirectory_missing`,
      using the same pattern as Install — nothing changes, Advanced opens, and
      the `ValidityIndicator` renders directly under **Subfolder** above its help
      text with `aria-invalid="true"`, `aria-describedby`, and focus moved to
      **Subfolder**).
    - **Live re-lookup:** changing **Repository access** re-runs the lookup in
      place whenever a lookup has already run for the current repository value.
    - **Non-field lookup outcomes and failed actions:** found, already managed,
      already installed, storage unreadable, rate-limited, unreachable/timed out,
      and Bitbucket `403` permission denials stay in the lookup status region or
      page notices. Failed actions (such as an uncertain Connect result) stay
      error notices in the page notices region.
    - **Inline lookup list (`#894`, `#1464`):** owner and accessible
      repository results render inline directly under **Repository** inside a
      tinted panel (`assets/ran-booster/20-repository-picker.css`), one boxed row
      per result (name above details) with count and filter on one line, with no
      picker dialog and no separate credential dropdown. See
      [Package install named static additions](#package-install-named-static-additions-894-1464-1626).
- **Failed chosen-release check on Install/Connect (`#894`, `#1424`; `#1445`
  addendum, 2026-12-08):** when inspecting the chosen release on Install or
  Connect fails because the release itself is not installable (missing published
  digest, missing or ambiguous release ZIP asset, missing/invalid/ambiguous
  package header, version mismatch, or folder/package identity mismatch), render
  the reason as a `ValidityIndicator` field error directly under the **Release**
  `<select>` above its help text (`aria-invalid="true"`, `aria-describedby`
  preserving existing help IDs, error border, focus moved to the **Release**
  `<select>`, cleared when the selection changes). The message names the chosen
  version, states that no files were changed, and offers switching to **Branch**
  unless Branch installs are paused or the release holds the other package type
  (which links to that type's install screen); a folder or package identity
  mismatch offers **Branch** only, with no automatic rewrite. Non-field check
  failures (provider unreachable, rate limits, or transient errors) stay in the
  release status or form error notice.
- **Form and placement of field errors (owner revision, 2026-12-05 — supersedes
  boxed-notice draft):**
    - Use `@wordpress/ui` 0.26.0's public `ValidityIndicator` form: a small
      error-coloured icon and text directly under the field with no box or
      background, with the field's border taking the error colour. See
      [Static field validity indicator](#static-field-validity-indicator) for the
      extracted static markup, classes, and zero-runtime-bundle contract for
      non-React PHP forms (first adopted by install-form Subfolder errors in PR
      #1519).
    - Place the error directly under the field, **above** its help text.
    - Say what is wrong and how to fix it.
    - Link the error to its control with `aria-invalid="true"` and
      `aria-describedby` (preserving any existing help-text description IDs), and
      move focus to the first invalid field.
    - When more than one field is in error, show a summary error notice at the
      top of the form listing each error with a link to its field.
    - For the install and Branch Connect form's Subfolder error
      (`package_header_missing`, `package_subdirectory_missing`): nothing installs
      or changes, Advanced opens, and the reason appears as a field error on
      Subfolder with `aria-invalid="true"`, `aria-describedby`, and focus moved to
      Subfolder.
- **Errors without a field:** failed actions and provider, network, or
  permission failures use an ordinary error notice in the form's region under
  the existing notice/result policy (see [Static notices](#static-notices)).
- **Native `required` vs `novalidate`:** native browser `required` tooltips are
  allowed only where the browser's own message is acceptable (for example, a
  confirmation checkbox). Elsewhere, use `novalidate` with Booster's own
  server-authoritative field errors so wording, placement, and accessibility
  stay consistent.
- **Disabled vs refused (`#1146`):** a control whose reason sits beside it is
  disabled in advance; a button refuses after the click and says why.
- **Announcements:** results that appear without a page load are announced once
  through the existing notice or snackbar host, never twice.
- **Standards alignment:** aligns with **WCAG 2.2 AA** (`1.3.1 Info and
Relationships`, `3.3.1 Error Identification`, `3.3.2 Labels or Instructions`,
  `3.3.3 Error Suggestion`, `4.1.2 Name, Role, Value`, `4.1.3 Status Messages`),
  **WordPress admin conventions**, and **`@wordpress/ui` 0.26.0**
  (`ValidityIndicator` export; static markup via `ran-booster-wp-ui-static.css`,
  no new runtime bundle).

#### Form validation inventory (`#1445` Part 2)

Every Booster administration `<form>` audited against `e69d32ba` and completed
at `269beb0b` against the standard above:

| Surface & form                                                                                                                                                                                                                                   | Required marking                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                           | Validation timing & error form                                                                                                                                                                                                                                                                                                                                                                                                                         | ARIA, focus & no-JS                                                                                                                                                                                                                                                                                                                                                                                                                                                | Status                                                                            |
| ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | --------------------------------------------------------------------------------- |
| Install / Connect package (`views/packages/create.php`, `views/packages/fields/*`, `RAN/Admin/ReleaseManagement/ReleaseManagementDisplay.php`)                                                                                                   | `Plugin repository (required)` / `Theme repository (required)` on Repository; `<form novalidate>`; `confirm_older` checkbox uses native `required` (allowed); optional fields unmarked                                                                                                                                                                                                                                                                                                                                     | Submit + field-caused `Look up` + chosen-release check: `ValidityIndicator` directly under Repository, Repository access, Branch, Subdirectory (Install & Branch Connect), and Release `<select>` above help text; multi-field summary notice when >1 field fails; clears on input/change; Releases source skips hidden Branch package-form validation (omitting the hidden `branch` field from prospective Releases `FormData` is tracked in `#1690`) | `aria-invalid="true"`, `aria-describedby`, focus/`autofocus` moved to first invalid field; Branch Install/Connect and lookup work without JS (`formnovalidate` on lookup); prospective Release select is JS-enhanced                                                                                                                                                                                                                                               | **Compliant** (aligned in `#1688`)                                                |
| Edit managed package (`views/packages/edit.php`, `views/packages/fields/*`, `views/packages/reinstall.php`, `views/packages/branch-readiness.php`, `views/packages/confirm-action.php`)                                                          | No always-required user inputs (Provider and Repository are read-only; Branch/Subdirectory optional)                                                                                                                                                                                                                                                                                                                                                                                                                       | Submit (JS `window`-capture pre-check before `#1680` branch-switch preflight + server-authoritative); `Check now` is an action. Edit Branch and Subdirectory errors render as `ValidityIndicator` above help text (isolated from Install `#928` errors), with multi-field summary when both fail, clearing on input/change                                                                                                                             | `aria-invalid="true"`, `aria-describedby`, focus moved to first invalid field (full-page `autofocus` and guarded HTMX HTTP 400 swap + focus); works without JS (including `views/packages/confirm-action.php`)                                                                                                                                                                                                                                                     | **Compliant** (aligned in `#1688`)                                                |
| Package Danger zone (`views/packages/danger-zone.php`: Stop managing, Stop managing and delete)                                                                                                                                                  | Confirmation checkboxes carry native `required` (allowed); server-rendered submit buttons omit hardcoded `disabled`                                                                                                                                                                                                                                                                                                                                                                                                        | Submit (server verifies checkbox and nonce); `assets/ran-booster-packages.js` progressively disables/enables submit buttons with JS and focuses an unchecked box                                                                                                                                                                                                                                                                                       | Native checkbox validation + page notice fallback; confirmation submits work without JS                                                                                                                                                                                                                                                                                                                                                                            | **Compliant** (aligned in `#1683`)                                                |
| Managed Plugins & Themes list (`views/packages/index.php`: Filters, Search, Bulk actions, Row Reinstall)                                                                                                                                         | No required fields on Filters/Search/Row Reinstall; Bulk action `<select>` uses native `required` inside `hide-if-no-js` form with Apply disabled until valid                                                                                                                                                                                                                                                                                                                                                              | Submit (server-authoritative); page notices (`views/notices.php`)                                                                                                                                                                                                                                                                                                                                                                                      | Filters, Search, and Row Reinstall work without JS; Bulk form is intentionally JS-only (`hide-if-no-js`)                                                                                                                                                                                                                                                                                                                                                           | **Compliant**                                                                     |
| Package recovery (`views/packages/recovery.php`)                                                                                                                                                                                                 | Confirmation checkbox carries native `required` (allowed)                                                                                                                                                                                                                                                                                                                                                                                                                                                                  | Submit (server verifies checkbox, adoption token, digest, nonce); page notices                                                                                                                                                                                                                                                                                                                                                                         | Native checkbox validation; works without JS                                                                                                                                                                                                                                                                                                                                                                                                                       | **Compliant**                                                                     |
| Release management on Edit package (`RAN/Admin/ReleaseManagement/ReleaseManagementDisplay.php`: Release track, Check now, Switch to releases Step 1/2, Switch to branch Step 1/2)                                                                | No required text fields; Step 2 switch consent checkboxes carry native `required` (allowed); Target branch is optional                                                                                                                                                                                                                                                                                                                                                                                                     | Submit (`Check now` / `Recheck` / `Look up` are actions). Field-caused Switch to branch Target branch errors (`invalid_branch`, `provider_reference_unavailable`, `package_type_mismatch`) render with `ValidityIndicator` above hint and clear on input/change; non-field failures stay in notices                                                                                                                                                    | `aria-invalid="true"`, `aria-describedby`, and focus on `#ran-booster-return-target-branch` (JS + fragment-free full-page `autofocus` redirects, non-HTMX guarded); all six forms work without JS                                                                                                                                                                                                                                                                  | **Compliant** (aligned in `#1687`)                                                |
| Settings — General preferences (`views/settings-general.php`: switches & `#ran-booster-check-core-updates`)                                                                                                                                      | No required text inputs (toggle switches and action button)                                                                                                                                                                                                                                                                                                                                                                                                                                                                | Submit / switch auto-save (server-authoritative); errors in group static Notice                                                                                                                                                                                                                                                                                                                                                                        | `aria-invalid="true"` and `aria-describedby` linked to scope error paragraph; works without JS (`Save setting` fallback)                                                                                                                                                                                                                                                                                                                                           | **Compliant**                                                                     |
| Settings — History & download limits (`views/settings-general.php`: `scope="numeric"`)                                                                                                                                                           | Numeric fields have defaults and native `min`/`max`/`step`; `<form novalidate>`                                                                                                                                                                                                                                                                                                                                                                                                                                            | Submit (JS pre-check + server-authoritative); per-field `ValidityIndicator` directly under each invalid numeric input above help text; multi-field summary pruned on edit; explicit save-level error flag preserves non-field failures                                                                                                                                                                                                                 | `aria-invalid="true"`, `aria-describedby`, and focus moved to first invalid field (fragment-free full-page `autofocus` and guarded HTMX same-ID replacement focus); works without JS                                                                                                                                                                                                                                                                               | **Compliant** (aligned in `#1683`)                                                |
| Settings — Secure credential storage (`views/settings-storage.php`: Set up, Adopt, Reset credential storage, Reset database key)                                                                                                                 | Set up and Adopt have no inputs; both Reset confirmation text inputs (`#ran-booster-reset-confirmation`, typed `RESET STORAGE` for configured incomplete storage or `RESET DATABASE KEY` for an unconfigured database key) carry `"(required)"` in its label and `<form novalidate>`                                                                                                                                                                                                                                       | Submit (JS pre-check + server-authoritative); mismatch renders as `ValidityIndicator` directly under `#ran-booster-reset-confirmation` above help text and clears on input                                                                                                                                                                                                                                                                             | `aria-invalid="true"`, `aria-describedby`, and focus/`autofocus` on error; works without JS                                                                                                                                                                                                                                                                                                                                                                        | **Compliant** (aligned in `#1679`)                                                |
| Provider — Add/Edit repository credential (`views/provider/modals.php`: `#ran-booster-access-profile-form`)                                                                                                                                      | `<form novalidate>`; always-required `Label (required)` and required provider config fields carry `"(required)"`; conditional secret guidance (`"Required when adding."`) renders as visible hint text                                                                                                                                                                                                                                                                                                                     | Submit (JS pre-check + server-authoritative); `ValidityIndicator` directly under each field above help text, multi-field summary list, clears on input/change                                                                                                                                                                                                                                                                                          | `aria-invalid="true"`, `aria-describedby`, focus to first invalid field; inline no-JS fallback (`#ran-booster-credential-editor`) renders server-side `ValidityIndicator`, `aria-invalid`, `aria-describedby`, and `autofocus` (removing the `#ran-booster-credential-editor` fragment from the native POST `action` so fragment navigation cannot suppress document `autofocus` is tracked in `#1689`)                                                            | **Compliant** (aligned in `#1677`)                                                |
| Provider — Delete repository credential (`views/provider/modals.php`: `#ran-booster-delete-access-profile-form`, `views/provider/confirm-action.php`)                                                                                            | `Replacement credential (required)` includes `"(required)"`; `<form novalidate>`                                                                                                                                                                                                                                                                                                                                                                                                                                           | Submit (server-authoritative); `ValidityIndicator` under replacement `<select>` above help text, clears on change                                                                                                                                                                                                                                                                                                                                      | `aria-invalid="true"`, `aria-describedby`, focus moved to `<select>`; `views/provider/confirm-action.php` matches without JS                                                                                                                                                                                                                                                                                                                                       | **Compliant**                                                                     |
| Provider — Add/Edit webhook secret (`views/provider/modals.php`: `#ran-booster-webhook-profile-form`)                                                                                                                                            | `<form novalidate>`; always-required `Label (required)` and `Target (required)` carry `"(required)"`; conditional Secret explained in visible guidance                                                                                                                                                                                                                                                                                                                                                                     | Submit (JS pre-check + server-authoritative); `ValidityIndicator` under each field above help text, multi-field summary list, clears on input/change                                                                                                                                                                                                                                                                                                   | `aria-invalid="true"`, `aria-describedby`, focus to first invalid field; inline no-JS open path (`?add_webhook_secret=1` / `?edit_webhook_secret=<id>` links and `#ran-booster-webhook-editor`) renders server-side `ValidityIndicator`, `aria-invalid`, `aria-describedby`, and `autofocus` (removing the `#ran-booster-webhook-editor` fragment from the native POST `action` so fragment navigation cannot suppress document `autofocus` is tracked in `#1689`) | **Compliant** (aligned in `#1677`, `#1684`)                                       |
| Provider — Manual webhook setup secret (`views/provider/manual-setup.php`, `views/provider.php`, `RAN/Admin/ProviderProfileAdminController.php`)                                                                                                 | `<form novalidate>`; visible `Webhook secret (required)` label                                                                                                                                                                                                                                                                                                                                                                                                                                                             | Submit (JS validation + server-authoritative); JS and inline no-JS POST failures render `ValidityIndicator` under `#ran-booster-manual-webhook-secret` above guidance, clearing on input                                                                                                                                                                                                                                                               | `aria-invalid="true"`, `aria-describedby`, and focus/`autofocus` on `#ran-booster-manual-webhook-secret` in both JS and no-JS POST flows                                                                                                                                                                                                                                                                                                                           | **Compliant** (aligned in `#1677`, `#1684`)                                       |
| Provider — Public lookup, Credential validate, Delete webhook secret, Receiver chooser, Table filters & pagination (`views/provider-public-lookup-profile.php`, `views/provider.php`, `RAN/Admin/Component/ProviderManagementTableRenderer.php`) | Receiver chooser GET `<select>` carries `Repository (required)` + native `required` (JS disables submit until selected); all other forms have no required fields                                                                                                                                                                                                                                                                                                                                                           | Submit (server-authoritative); results/errors in static Notices (`AlertDialog` / `views/provider/confirm-action.php` for webhook secret delete)                                                                                                                                                                                                                                                                                                        | Single-announcement static Notices; all forms work without JS                                                                                                                                                                                                                                                                                                                                                                                                      | **Compliant**                                                                     |
| Repository Push-to-Deploy webhook management (`RAN/Admin/WebhookManagement/views/panel.php`)                                                                                                                                                     | `<form novalidate>` (`formnovalidate` on operations that skip it); `Management credential` label and hint explain when a credential is required                                                                                                                                                                                                                                                                                                                                                                            | Submit (JS pre-check + server-authoritative); missing/invalid credential errors render as `ValidityIndicator` directly under the select above hint, clearing on change                                                                                                                                                                                                                                                                                 | `aria-invalid="true"`, `aria-describedby`, and focus/`autofocus` on missing/invalid credential; works without JS (`views/provider/confirm-action.php` for Remove)                                                                                                                                                                                                                                                                                                  | **Compliant** (aligned in `#1679`)                                                |
| Troubleshooting — Diagnostics, Logging, Diagnostic report (`views/troubleshooting.php`, `views/debug-capture.php`, `views/troubleshooting-support-report.php`)                                                                                   | When zero providers are loaded, Diagnostics replaces the form with a recovery warning notice; when one or more providers are loaded, **Run diagnostics** checks Core and all registered providers with no top-level required select, and `"Check credential or repository access (optional)"` groups optional fields (`Git provider (optional)` is rendered only when `> 1` providers are registered, with server-grouped `<optgroup>` credential choices for no-JS usability); Logging and Report have no editable inputs | Submit (server-authoritative); missing multi-provider choice when testing a credential or repository renders an inline `ValidityIndicator` directly under `#ran-booster-troubleshooting-provider` while preserving submitted inputs; other outcomes render in static Notices or diagnostic result rows                                                                                                                                                 | `aria-invalid="true"`, `aria-describedby`, full-page `autofocus` (guarded against HTMX requests), deterministic HTMX swap/settle focus movement to `#ran-booster-troubleshooting-provider`, and single assertive `ranBoosterAnnounce()` announcement (no `role="alert"` duplication); accessible notices and live status; all forms work without JS                                                                                                                | **Compliant**                                                                     |
| Troubleshooting — Activity & Updater lock release (`views/attempts/index.php`, `views/attempts/detail.php`, `views/updater-lock-owner.php`)                                                                                                      | Filter and runner forms have no required fields; remediation and lock-release confirmation checkboxes carry native `required` (allowed)                                                                                                                                                                                                                                                                                                                                                                                    | Submit (server-authoritative); native checkbox tooltip + server page notices                                                                                                                                                                                                                                                                                                                                                                           | Works without JS                                                                                                                                                                                                                                                                                                                                                                                                                                                   | **Compliant**                                                                     |
| Transporter — Create & Open a Blueprint (`views/portability.php`, `views/portability-review.php`)                                                                                                                                                | Export form uses `<form novalidate>` with conditional password guidance; Import form uses `<form novalidate>` with `Blueprint ZIP (required)` and `ZIP password (optional)`                                                                                                                                                                                                                                                                                                                                                | Export checks on submit (JS + server) and renders errors as `ValidityIndicator` directly under password/confirmation fields above help text; Import checks on submit via JS AJAX and renders file errors as `ValidityIndicator` under `#ran-booster-portability-file`                                                                                                                                                                                  | `aria-invalid="true"`, `aria-describedby`, and focus moved to the invalid input on Export and Import field errors; both Create and Open Blueprint flows are intentionally JS-enhanced (mode buttons reveal the forms and Import preview requires AJAX; Export validation remains server-authoritative)                                                                                                                                                             | **Compliant** (aligned in `#1677`; error-code routing cleanup tracked in `#1681`) |
| Overview / Onboarding, Extensions, Core-rendered add-on actions (`views/onboarding.php`, `views/extensions.php`, `RAN/Admin/Component/AdminActionRenderer.php`, `RAN/Admin/Component/RepositoryDetailRenderer.php`)                              | Action-only POST forms (hidden fields only, no user-entered inputs)                                                                                                                                                                                                                                                                                                                                                                                                                                                        | Submit (server-authoritative); errors in page/static Notices                                                                                                                                                                                                                                                                                                                                                                                           | Works without JS                                                                                                                                                                                                                                                                                                                                                                                                                                                   | **Compliant**                                                                     |

Completion record for all 10 `#1445` Part 2 follow-up code gaps (all closed by
`269beb0b`):

1. **Resolved (`#1688`) — Install / Connect (`views/packages/create.php`,
   `views/packages/fields/repository.php`, `views/packages/fields/branch.php`,
   `views/packages/fields/subdirectory.php`,
   `RAN/Admin/PackageAdminController.php`,
   `assets/ran-booster-repository-picker.js`):** added `"(required)"` to the
   Repository label and `novalidate` on the install form, and routed Repository,
   Branch, and Subdirectory submit validation errors to `ValidityIndicator`
   above help text with multi-field summary, `aria-invalid`, `aria-describedby`,
   focus, clearing on input/change, Releases-source hidden-Branch skip, and
   no-JS parity (`formnovalidate` on lookup).
2. **Resolved (`#1688`) — Edit package (`views/packages/edit.php`,
   `views/packages/fields/branch.php`, `views/packages/fields/subdirectory.php`,
   `RAN/Admin/PackageAdminController.php`,
   `assets/ran-booster-repository-picker.js`,
   `assets/ran-booster-enhanced-mutations.js`):** rendered Edit Branch and
   Subdirectory validation errors as `ValidityIndicator` above help text
   (isolated from Install `#928` errors) with multi-field summary,
   `aria-invalid`, `aria-describedby`, `window`-capture validation before
   `#1680` branch-switch preflight, full-page `autofocus`, guarded HTMX HTTP 400
   swap + focus, and no-JS parity.
3. **Resolved (`#1683`) — Package Danger zone (`views/packages/danger-zone.php`,
   `assets/ran-booster-packages.js`):** removed hardcoded server-side `disabled`
   from confirmation submit buttons so confirmation submits work without JS
   while JS progressively disables/enables them.
4. **Resolved (`#1687`) — Switch to branch
   (`RAN/Admin/ReleaseManagement/ReleaseManagementDisplay.php`,
   `RAN/Admin/ReleaseManagement/ReleaseManagementControls.php`,
   `assets/ran-booster-release-management.js`,
   `assets/ran-booster/25-admin-primitives.css`):** rendered field-caused
   `#ran-booster-return-target-branch` errors (`invalid_branch`,
   `provider_reference_unavailable`, `package_type_mismatch`) with
   `ValidityIndicator` above the hint, `aria-invalid`, `aria-describedby`,
   focus (JS + fragment-free full-page `autofocus` redirects, non-HTMX guarded),
   clearing on input/change, no-JS parity, and shared `[aria-invalid="true"]`
   error borders across validated admin forms.
5. **Resolved (`#1683`) — Settings numeric limits (`views/settings-general.php`,
   `RAN/Dashboard.php`, `assets/ran-booster-settings.js`):** added `novalidate`
   on `scope="numeric"`, rendered per-field `ValidityIndicator` directly under
   each invalid numeric input above help text with `aria-invalid`,
   `aria-describedby`, focus moved to the first invalid field (fragment-free
   full-page `autofocus`, guarded HTMX same-ID replacement focus), multi-field
   summary pruned on edit, and an explicit save-level error flag preserving
   non-field failures.
6. **Resolved (`#1679`) — Settings storage reset (`views/settings-storage.php`):**
   replaced the native `required` + `pattern` browser tooltip on
   `#ran-booster-reset-confirmation` with `"(required)"` in its label,
   `novalidate`, and a server-authoritative `ValidityIndicator` field error.
7. **Resolved (`#1677`) — Provider credential modal (`views/provider/modals.php`):**
   added `"(required)"` to always-required `Label` and required provider
   configuration field labels, and made `"Required when adding."` visible hint
   text rather than `.screen-reader-text`.
8. **Resolved (`#1677`, `#1684`) — Provider webhook secret modal & manual setup
   (`views/provider/modals.php`, `views/provider/manual-setup.php`,
   `views/provider.php`, `RAN/Admin/ProviderProfileAdminController.php`):**
   added `"(required)"` to webhook secret `Label` and manual setup secret label,
   added a server-rendered inline no-JS open state for
   `#ran-booster-webhook-editor`, and wired server-rendered `ValidityIndicator`
   errors on inline no-JS POST failures.
9. **Resolved (`#1679`) — Repository Push-to-Deploy webhook management
   (`RAN/Admin/WebhookManagement/views/panel.php`):** added `novalidate` and
   consistent `Management credential` requirement guidance, and rendered
   missing/invalid credential errors with `ValidityIndicator`.
10. **Resolved (`#1677`) — Transporter (`views/portability.php`,
    `assets/ran-booster-secure-inputs.js`,
    `assets/ran-booster-portability.js`):** added `novalidate`, moved Export
    password errors to `ValidityIndicator` directly under the invalid field
    above help text, marked `Blueprint ZIP (required)`, and rendered Import
    preview field errors with `ValidityIndicator`, `aria-invalid`,
    `aria-describedby`, and focus.

Three post-`1.0.0-beta.53` polish follow-ups are tracked separately outside
`#1445`: `#1681` (route Transporter import/export field errors by code),
`#1689` (polish inline webhook editor cancel/no-JS button and remove native
POST `#ran-booster-credential-editor` / `#ran-booster-webhook-editor` action
fragments), and `#1690` (omit hidden branch field from prospective release
requests).

### Credential editor Dialog

All three provider management dialogs in `views/provider/modals.php` — add/edit
repository credential, delete repository credential, and add/edit Push-to-Deploy
webhook secret — use the public `Dialog` export from `@wordpress/ui` 0.26.0
through the existing `ranBoosterOpenDialog` bridge with `Dialog.Footer`. The
overlay moves each protected native form into `Dialog.Content` and moves its
`[data-dialog-footer]` action row (`[Cancel] [Action]`, right-aligned, no
background band) into `Dialog.Footer` while tying submit buttons to their form
via `form="<form-id>"`, preserving native submit, Enter key, nonces, and HTMX
busy states. Without JavaScript, the action row stays inline inside `<form>`.
The bespoke `assets/ran-booster/70-credential-dialog.css` modal stylesheet is
retired; only minimal shared form-interior layout rules remain in
`30-provider-cards.css` and `25-admin-primitives.css`.

Initial focus is Label for credential and webhook-secret Add/Edit (or Secret
when opening a credential whose ID exactly matches the current
`replace_credential` URL value), and Cancel for Delete repository credential.
Credentials table rows expose a single Edit action (no separate Replace token
action or `require_secret` modal mode). Navigating to
`view=credentials&replace_credential=<id>` renders `#ran-booster-credential-editor`
unhidden in Edit mode with `autofocus` on Secret as the no-JS fallback (unless
a failed POST draft focuses an earlier invalid field); with JavaScript and the
dialog runtime available, `initCredentialEditor()` automatically hides the
inline fallback, opens `ranBoosterOpenDialog` with initial focus on Secret
(retrying once on `window` `load` if the deferred overlay module has not yet
published `Dialog`), and strips `replace_credential` from the URL via
`history.replaceState` while preserving `return_page`, `return_repository`,
`return_connect`, and `return_relink` hidden inputs for return-and-retry.
Without JavaScript or the dialog runtime, the inline editor stays visible and
usable.
Deletable unused repository credentials open through
`ranBoosterOpenDialog.confirm` (`AlertDialog`, `intent: 'irreversible'`,
`[Cancel] [Delete]`, no close ×, `window.confirm` fallback); in-use repository
credentials and credentials with unverifiable usage open through
`ranBoosterOpenDialog` (`Dialog` with `Dialog.Footer`, Cancel focused) so
connected package links and either the required replacement selector (always
offering `"Default / public repository"` first, followed by any other saved
credentials for the provider, validated on submit with `ValidityIndicator` — so
deleting a credential with verified usage is never blocked) or the refusal
interlock (disabled `Delete` only when usage cannot be verified) stay
accessible. When encrypted storage is unconfigured and automatic setup is
available, the Add credential and Add webhook secret dialogs show a one-line
storage-setup note (hidden in Edit mode) and automatic storage setup saves the
credential in the same request after `wp-config.php` is updated.
Credential and webhook-secret forms apply `#1445` `ValidityIndicator` field
errors directly under invalid fields and above help text (`aria-invalid="true"`,
`aria-describedby` preserving existing help IDs, focus moved to the first
invalid field, cleared on change), keeping fieldless errors in the form's error
notice. Native add/edit links select the same inline credential form without
JavaScript, while Delete credential navigates to the shared server-rendered
confirmation step on the provider route. Actual HTMX origin cleanup tears each
dialog down; a refused swap leaves it intact.

All configuration fields remain usable in the no-JS fallback; the existing
handler validates only the selected kind. Failed native saves restore
allowlisted non-secret fields and field errors by continuing the authorized POST
render instead of redirecting. Portal styling uses the same credential rules as
the inline fallback. Secrets and submitted nonces are never restored.
Blank-secret edits retain the stored credential. An unsaved draft is not
protected against navigation, inline Cancel, an expired session or another page
update. Drafts are excluded from HTMX history; no URL, flash or persistent draft
store is added. Installed WordPress, assistive-technology and native-zoom
acceptance are separate from synthetic browser fixtures and source gates.

### Shared Popover for background hints

Background hints on Settings, Troubleshooting, Transporter, Provider, and Package
screens use the public `Popover` export of `@wordpress/ui` 0.26.0
(`Popover.Root`, `Trigger`, `Popup`, `Title` and `Close`), published on
`window.ranBoosterUI.Popover` by the overlay module and driven by
`assets/ran-booster-popover.js` on WordPress's own React (`wp-element`) (#783).
Jetpack's `icon-tooltip` was a behaviour reference only;
no Jetpack or `@wordpress/components` code is used.

- **Markup:** `RAN\Admin\Component\Popover::print( $label, $content_html )`
  renders a closed native `<details>` with an info toggle named by `$label`
  (screen-reader text) and the escaped hint body. It carries no id.
- **No JavaScript:** the toggle opens the text in place.
- **Enhanced:** the script hides the `<details>`, adds a trigger of the same
  24px size after it, and moves the same content node into the popup only
  while it is open, so the text is never on the page twice. The popup is a
  non-modal dialog titled by `$label`, with a Close button. The library owns
  click, tap, Enter and Space activation, Escape and outside-click
  dismissal, focus return to the trigger, RTL and the portal above Card
  overflow. Booster sets `--wp-ui-popover-z-index` to its modal layer on the
  positioner, so the popup covers the admin bar even where the WordPress
  overlay slot is absent. An htmx cleanup or history snapshot restores the
  fallback first; `htmx:load` enhances swapped-in hints.
- **Before enhancement:** the module is deferred, so a reader can reach the
  native hint first. A hint already open stays open and enhances when it is
  closed. If its summary has focus, focus moves to the new trigger, and a
  teardown hands it back to the summary.
- **Layout:** put the hint beside its subject inside a
  `.ran-booster-popover-anchor` row: a heading, a button or a short hint.
  `<details>` is not phrasing content, so it never goes inside a heading,
  label or paragraph.

What may go in a popover: background a reader needs once, such as what a check
proves or how a limit is derived. What may not: warnings, errors, destructive or
credential consequences, consent, privacy notes, disabled-control reasons,
status, and anything that gates a decision. Where a string mixes the two, only
the background moves. Moving a string keeps its msgid. No `aria-describedby` may
point at popover text, because the enhanced popover removes it from the page
while closed.

**Overlay and foundation size ceilings.** `scripts/build-ui.mjs` and
`tests/assets/ui-runtime.test.mjs` enforce `114,000` raw / `27,000` summed gzip
bytes for `foundation + adapter` (`assets/ran-booster-cards.js`) and `382,000`
raw / `97,000` gzip bytes for `overlay`. The owner previously raised the overlay
cap to `375,000` raw / `96,000` gzip bytes for the full `Popover` set rather
than granting a native Popover API exception. Retiring React `Notice` from
`foundation` reduced total bundled modules from `401` to `395` and shrank
`foundation + adapter` from `139,716` to `113,358` raw bytes (`-26,358` raw /
`-3,327` gzip), while Rollup naturally moved ~10.2 KB of shared `@wordpress/ui`
modules that only `overlay` now imports from `foundation` into `overlay` (net
`-16,153` raw / `-1,540` gzip bytes across `foundation + adapter + overlay` on
overlay screens, with the `382,000` / `97,000` per-chunk overlay ceiling
owner-approved).

| UI bundle                                                       | Raw bytes                     | Gzip bytes                  | Modules                        |
| --------------------------------------------------------------- | ----------------------------- | --------------------------- | ------------------------------ |
| `foundation` + `assets/ran-booster-cards.js`                    | 113,358 (`87,838` + `25,520`) | 26,657 (`19,853` + `6,804`) | —                              |
| `overlay` (`AlertDialog`, `Dialog`, `Input`, `Popover`, `Tabs`) | 380,493                       | 96,502                      | 395 (total across both chunks) |

The `Popover` modules are Base UI's popover positioning. They add no third-party
package to the bundle, so the shipped licence set is unchanged.

Synthetic headless-Chrome checks covered keyboard, pointer, Escape,
outside-click, focus return, layering, RTL, forced colours and the no-JavaScript
fallback. Installed WordPress admin, screen reader and native zoom acceptance
remain separate.

### Push-to-Deploy receiver setup Tabs

The provider Push-to-Deploy tab's receiver card switches between Automated setup
and Manual setup with the public `Tabs` export of `@wordpress/ui` 0.26.0 (`Tabs.Root`,
`List`, `Tab` and `Panel`), already published on `window.ranBoosterUI.Tabs` by
the overlay module that loads on every provider page. The overlay is
unchanged, so this adds no bundle bytes. `initReceiverTabs` in
`assets/ran-booster.js` mounts it on WordPress's own React (`wp-element`)
(#1417).

- **Markup:** `views/provider.php` renders a `data-ran-booster-receiver-tabs`
  container whose two child panels carry their value and tab label. There are
  no server tab roles.
- **No JavaScript:** both panels show, stacked. The GET form and the copy
  tools work as before.
- **Enhanced:** the script moves each panel, never cloned, into a kept-mounted
  `Tabs.Panel`, under a `minimal` tab list named "Webhook setup" that selects
  as focus moves. The library owns the tab roles, `aria-selected`, the
  tab-to-panel links, arrow-key, Home and End movement, and the sliding
  indicator. Booster CSS gives the list the full-bleed card rule and the
  shared thin section navigation's 36px height, weight and indicator colour.
  An htmx cleanup moves the panels back first, and `htmx:load` enhances a
  swapped-in card. The provider tasks keep `hx-history="false"`, so there is
  no history snapshot to restore.
- **Before enhancement:** WordPress's `hide-if-js` hides the Manual panel so
  the layout does not jump. A page whose runtime is still missing at the
  window load shows both panels. A control focused before the mount keeps
  focus, and its panel opens selected; a teardown hands focus back the same
  way.

Installed WordPress admin, browser keyboard, screen reader and forced-colour
acceptance remain separate.

### Approved exception: snackbar host

The owner approved one exception to the `@wordpress/ui` rule (#755):

- **Component and export:** `wp.components.SnackbarList`, the WordPress global
  (script handle `wp-components`, style handle `wp-components`).
- **Scope:** the single Booster feedback host described in the
  [feedback policy](feedback-policy.md), and nothing else. No other
  `wp.components` or `@wordpress/components` component is approved by it.
- **Reason:** `@wordpress/ui` 0.26.0 exports no Snackbar or Toast. Its `Notice`
  and `Notice.List` are in-flow, not a viewport overlay.
- **Versions checked:** `@wordpress/ui` 0.26.0 (the pinned version); the
  `wp.components` build shipped with WordPress 7.0.4, which is the runtime
  source of truth because Booster does not bundle it. WordPress 7.0.4's
  `Snackbar` hard-codes a 6 second timeout and has no pause. WordPress 7.0
  and 7.0.3 were not checked; the 6 second timeout is assumed unchanged there.
  Booster's host owns the timer and the queue.
- **Not adoption:** this is a recorded exception, not package adoption. The
  native fallback and the static no-JavaScript result remain required.
- **Revisit trigger:** if `@wordpress/ui` gains a snackbar or toast, swap the
  host to it. Check on every `@wordpress/ui` version change. The host,
  timer and queue mechanics are kept swappable for that reason.

## Admin Shell continuity and page navigation

Booster adopts build-time `ran/admin-shell` **2.5.2**, source
`a92e169862434ad1db17db6c68059569e98a03ad`. Change its exact Composer pin and
lock together, run `composer admin-shell:sync`, then
`composer admin-shell:check`. The header and footer PHP partials, shell and
optional transitions CSS copies, section-navigation script, and provenance are
generated; product styling belongs in `assets/ran-booster/00-foundations.css`
after the shell stylesheet. The development dependency is not a plugin runtime
package.

The shared compact colophon footer (`views/generated/ran-admin-shell-footer.php`)
renders in normal flow at the end of `.wrap` with the Rockets Are Nostalgic
wordmark and rocket lockup (`dir="ltr"`), followed by the plugin name and
version. The optional transitions stylesheet
(`assets/ran-admin-shell-transitions.css`) is enqueued after
`assets/ran-admin-shell.css` only on Booster section-navigation screens without
breadcrumbs so cross-document tab-indicator transitions and root-animation
suppression for enhanced updates stay active while unrelated admin screens and
breadcrumb sub-pages remain unaffected.

The inverse identity renders Booster with Rockets Are Nostalgic below it and
the decorative cream nozzle asset. The consumer supplies the flat
`--ran-booster-brand-surface` (`#10364e`) background (scoped inside
`@media (forced-colors: none)`) and removes bottom padding from the identity
row when section navigation follows it. A header without section navigation
keeps the Shell spacing.
Current destinations keep their indicator;
hover and keyboard focus receive an underline, with the keyboard outline
retained. Forced colours use system colours. No branding script or React
mount is required, and native rendering remains available without JavaScript.

The sticky region contains one H1, the identity and section navigation. Keep
the shell outside the page `.wrap`, below the native notice destination.
Help/Screen Options controls must stack above the shell on Booster screens;
owned dialogs keep their existing higher layer. Use the shell's toolbar
breakpoints and short-viewport fallback. Verify its default 192px focus/anchor
allowance against long translations and zoom before changing the offset;
do not add a cloned heading or a second navigation lifecycle.

| Surface                                     | Retained interaction                                                                                                     |
| ------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------ |
| Shell sections                              | Destination links and `aria-current="page"`; Settings and other destinations outside this menu select no unrelated item. |
| Provider tasks and Troubleshooting sections | Real URLs with current-page indication; existing enhanced replacement, focus, error and history owners remain.           |
| Package source while editing                | Destination links, current text and unavailable choices; preserve capability and dirty-state checks.                     |
| Package source while creating               | Existing `aria-pressed` choice buttons; these are not an ARIA tab widget.                                                |

Provider navigation sets htmx's existing `refreshOnHistoryMiss` policy for its
document. Ordinary task clicks remain enhanced; a Back/Forward cache miss uses
a native page load instead of an unreported failed history fetch. WordPress
clears the htmx history marker when it writes the canonical admin URL on
a full load. On a later unmarked Back or Forward within that provider,
reload if the destination query differs from the rendered view. Fragment-only
changes keep their native behavior. Keep
`hx-history="false"` and do not enable snapshots of credential-bearing pages.
This policy does not add custom network recovery or change Settings save/leave
protection; native failure, retry and cancelled-navigation proof remain separate.

This native-shell slice does not complete the wider #625 component programme
or #635 composed acceptance. WordPress floor/current, missing-enhancement,
overlay, notice, keyboard and repeated-navigation acceptance remain required.
Shell #36's wider maintained-consumer/template audit also remains open:
the named Turnstile and EmailOctopus consumers have exact v1 pins, but the
bounded public starter/template inspection does not establish exhaustive
coverage. Keep that evidence gap explicit in adoption and release decisions.

Booster's Admin Shell provides continuous product branding and navigation across
its normal administration pages, including standalone WordPress submenu destinations
such as Extensions. Keep the shell's logo, header navigation and footer consistent
when a page supplies its own content or local navigation.

Failure and recovery output may use a minimal heading, explanation and recovery
links when the normal administration stack cannot safely render. Examples include
the Extensions fallback error screen and the standalone unsupported-Multisite
recovery guide. These paths must remain usable without initializing the full
shell or operational services; this exception does not apply to ordinary pages.

A standalone destination does not automatically become a shell navigation item.
The WordPress submenu identifies that destination; the page heading identifies
its content. When the destination is outside the shell menu, leave that menu
without a selected item rather than marking an unrelated section as current.
Existing provider availability and visibility rules still apply.

A page that needs local navigation places it below its heading, visually
subordinate to and distinct from the shell navigation. Use ordinary links with
stable URLs and an accessible current-page indication. For a settings page,
folder-style tabs may connect the selected destination to its content panel.
Do not label navigation links as an ARIA tab widget unless the full associated
keyboard and interaction behaviour is implemented. Keep navigation usable on
narrow screens.

Use the shared page panels, typography, spacing, controls and feedback patterns.
Extensions contribute inside that layout rather than replace the product chrome.
Breadcrumbs are optional when deeper navigation needs them; they are unnecessary
when the submenu, heading and local navigation already establish location.

Page identity uses `ran-booster-page-heading__title` (20px, semibold,
1.3 line height) and `ran-booster-page-heading__description` (13px,
1.5 line height, muted, 6px after the title). Managed Plugins/Themes and
Install/Edit variants use the same roles as dashboard pages. Keep heading
alignment relative to its content grid, existing page actions beside the title
where space permits, and a 20px heading-to-task separation. Do not invent
missing descriptions or shorten existing copy. Remove redundant page decoration
(Ignition, Guidance, Add-ons, Diagnostics and the standalone Transporter
eyebrow); retain useful provider and repository context and panel-interior labels.

Containment follows the task. Install Plugin/Theme keeps its separate white
Repository configuration, Advanced settings and Package operation sections on
the grey page. Provider overview tasks use separate white groups with 20px grey
gutters. Do not add a universal white outer wrapper. Keep each group's wording,
controls, statuses, help, disclosures, internal borders, columns and arrangement
intact; outer separation does not authorize an interior redesign.

Edit Plugin/Theme shows the saved Git provider and repository read-only,
because both are fixed once a package is installed. The repository name links
to the repository on its Git provider when the stored provider supplies a
repository URL base, and stays plain text otherwise; the repository picker is
not offered. Hidden inputs carry the saved values so a save still validates
them. Credential, branch, subdirectory and update settings stay editable, and
release-managed packages keep their existing locks. Install Plugin/Theme keeps
both fields editable. To use a different provider or repository, choose
**Stop managing** in the Danger zone, then install or connect the package again.
A save that still names a different provider or repository is refused with
HTTP 409 and a notice saying the same.

Overview, Troubleshooting, Documentation and Transporter place their page
heading and description on the grey background. Overview uses separate task
and credential-storage panels; Troubleshooting may retain a single white surface
below its heading. Documentation keeps its index and each disclosure white,
including expanded content. Transporter's chooser and active flow retain their
own task surfaces. Preserve its export limitations in the export context.

A subordinate **Back to…** link belongs above the page heading and outside white
content panels. Keep it within its existing enhanced replacement boundary when
required, with ordinary keyboard/no-JavaScript navigation. Do not move forms,
IDs, protected operations, safety notices or state to achieve visual consistency.
Page identity rules do not change headers inside Diagnostics panels. Normal
package recovery uses the shared title/description roles; the minimal failure
paths described above retain their independent rendering contract.

These rules refine [Core #478](https://github.com/RocketsAreNostalgic/ran-booster/issues/478)
and the continuity guidance delivered through
[Core #462](https://github.com/RocketsAreNostalgic/ran-booster/pull/462).
The fixed Settings destination follows the same continuity rules; see
[Fixed Settings destination](#fixed-settings-destination) below.

This is a product composition rule, not a new shell API. Reuse the generated
Admin Shell through its existing integration and source workflow; do not hand-edit
generated output or change the shared shell package merely to add a local page.
The fixed Core Settings screen is described in [Settings](settings.md).
Provider Settings tabs and a Settings contribution API remain deferred.

### Standard and wide content frames

Core owns two outer content frames in `00-foundations.css`: the default
`--ran-booster-width-standard` maximum of 1050px and the
`--ran-booster-width-wide` collection maximum of 1400px. `views/base.php`
assigns `ran-booster-admin--wide-collection` only to Managed Plugins/Themes
and Extensions. Existing package and Extensions feature classes remain available.
Both frames retain WordPress's responsive `.wrap` gutters; the full-width Admin
Shell sits outside that wrapper and keeps its own geometry.

| Surface                     | Previous outer constraint              | Frame              |
| --------------------------- | -------------------------------------- | ------------------ |
| Overview and onboarding     | 1050px                                 | Standard           |
| GitHub and Bitbucket        | 1050px                                 | Standard           |
| Documentation               | 1400px section inside 1050px wrapper   | Standard reference |
| Settings                    | 1050px                                 | Standard           |
| Troubleshooting             | 1200px section inside 1050px wrapper   | Standard           |
| Managed Plugins and Themes  | 1400px                                 | Wide collection    |
| Install Plugin and Theme    | 1400px wrapper; 790px inner form       | Standard           |
| Individual package settings | 1400px wrapper; main and 290px sidebar | Standard           |
| Extensions                  | 1400px                                 | Wide collection    |
| Transporter                 | 1050px                                 | Standard           |

Documentation's effective source limit is its 1050px outer wrapper, rather than
the former nested 1400px declaration. Its index and 860px prose limit remain
inner reading constraints. Package installation retains its 790px inner form;
package settings retain their responsive main/sidebar grid. Transporter retains
its prose limits and deliberate horizontal review-table scroller, including
compatible add-on contributions. These inner constraints do not define more
outer page layouts.

The shared frame does not change Card padding, headings, table columns,
Extensions grid/card interiors or More Details. Width work under
[Core #682](https://github.com/RocketsAreNostalgic/ran-booster/issues/682)
owns the outer rules and page classification; the component, Settings and
generated Shell owners retain their existing boundaries. Installed direction
review and composed responsive/accessibility acceptance remain separate from
source checks.

### Page frame geometry

The outer widths above say how wide a page may be. This section says where
things sit inside it, so titles, tabs and cards stop drifting between pages.
Values come from measuring every Booster menu page at a 1280px viewport on
beta.44. Rows marked **Decision** need an owner choice and are not yet applied. D1, D2 and D4 are accepted and applied.

| Role                                                 | Standard                                                                                                                                    | Owner in CSS                                                                                                                                                        | Status                                                                    |
| ---------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------- |
| Admin Shell bottom to page title                     | 24px (`.wrap` offset); real notices add their own height                                                                                    | WordPress `.wrap`                                                                                                                                                   | Matches on all pages                                                      |
| Left edge of title, description, tabs and first card | The wrap's left edge; no inline inset on a top-level page shell                                                                             | `.ran-booster-admin > .ran-booster-page-shell` header and body                                                                                                      | Applied in `be3ef723`                                                     |
| Page subtitle (or tabs) to first Card                | 24px (`--ran-booster-card-gap`), the same as the Card gap; the first block adds no top margin                                               | `.ran-booster-identity-header` (`RAN\Admin\Component\PageHeader`) and `.ran-booster-troubleshooting__tabs`                                                          | Applied on every page; was 20px (16px on Credentials and Webhook secrets) |
| Space between consecutive Cards                      | 24px (`--ran-booster-card-gap`), as in Jetpack                                                                                              | Card margin and stack gap; the provider management block (notice and review disclosure) takes the same gap below it, open or closed                                 | Applied; was 20px                                                         |
| Top margin of a first heading in any container       | 0; the container inset owns the space                                                                                                       | `:is(h2, h3, h4):first-child`                                                                                                                                       | Applied in `c158dca8`                                                     |
| Card inline inset                                    | 24px                                                                                                                                        | Card content layer                                                                                                                                                  | Matches, except legacy nested panels                                      |
| Nested panel inside a Card                           | Takes the Card's inline inset and adds none                                                                                                 | Panel rules scoped to the Card                                                                                                                                      | Capture panel fixed in `93a643c3`                                         |
| Card block-start inset (to first heading)            | 24px (`--ran-booster-card-inset-block-start`); with the 1px border the heading sits 25px from the edge                                      | Card content layer                                                                                                                                                  | Applied; was 18-25px by page                                              |
| Card block-end inset (last block to edge)            | 32px (`--ran-booster-card-inset-block-end`), 8px heavier than the sides; a trailing block adds no margin at any depth                       | Card content layer                                                                                                                                                  | Applied; was 20-24px plus trailing margins up to 37px                     |
| Heading to first content inside a Card               | 8px (`--ran-booster-card-heading-gap`); a bare Card heading takes `.ran-booster-section__title`, so the WordPress `h3` margin never applies | `.ran-booster-section__description`, the shared heading-plus-paragraph rule, and the first block after a heading in Settings, Installation, Logging and Transporter | Applied; was 4, 8, 12, 13, 15, 16, 20 or 34px                             |
| Page title to description                            | 3px desktop / 6px narrow (`<= 600px`)                                                                                                       | `.ran-booster-identity-header` (`row-gap`)                                                                                                                          | Uniform across all pages, with or without header CTA                      |
| Shell navigation text to content edge                | **Decision D3**                                                                                                                             | Generated Shell; coordinate with its owner                                                                                                                          | Nav text 60px, content 58px                                               |

Jetpack is the reference for rhythm. Measured on its Settings page at the same
viewport, a Jetpack Card has a header with 16px block and 24px inline padding, a
20px/500 heading on a 28px line, and a 1px divider, then a body with 16px block
padding. Cards are 24px apart and a section heading sits 24px above its first
card. Jetpack does not pair a heading and description inside a Card header, so D2
has no direct equivalent.

Accepted answers (D1, D2 and D4 applied; D3 left to the Shell owner):

- **D1:** 16px, Jetpack's header padding. The 1px Card border makes the
  heading sit 17px from the Card's outer edge. Overview and GitHub Cards (19px
  today) tighten by about 2px; Settings and Troubleshooting (25px) and Extensions
  (17px) move to the same value.
- **D2:** 8px, with no Jetpack equivalent.
- **D3:** leave to the Shell owner. Booster cannot edit generated Shell assets.
- **D4:** 24px between Cards, as in Jetpack, up from 20px. This is the visible
  change on every page that stacks Cards.

Card inline inset is 24px and the block-start inset is 24px. Block-end is 32px: a frame reads balanced when its bottom is slightly heavier than its sides, and the heading's line box already adds optical space above it. This diverges deliberately from Jetpack's 16px, which relies on a divider under its Card headers; if Booster adds that divider later, revisit the block insets together. Two measured exceptions remain: Overview cards in a row stretch to the tallest, and Extensions keeps the WordPress plugin-card footer band, whose bottom padding stays at the native 20px. Extensions heading inset and the grid gap follow the Card tokens. At 782px and 375px only the inline inset shrinks; the top and bottom insets stay the same. Heading size and
weight (Jetpack 20px/500) belong to the separate typescale work in #726.

The trailing-block reset matches the last visible child at any depth, not only
blocks on the Card's bottom edge, so a margin on the last child of a nested
group always computes to 0. Space after such a block must come from its
container's padding or from the next sibling's top margin. Each Activity
record's details cell keeps 12px (`--ran-booster-space-12`) of bottom padding
below its disclosure (#765). The Diagnostic report evidence disclosure takes the Logging
disclosure's 16px (`--ran-booster-space-16`) top margin after its action
(#746).

Insets and gaps are measured box to box. When a Card ends with a framed panel,
such as a provider status summary or the public lookup panel, the 32px
block-end inset runs to that panel's border; the panel's own 16px padding and
1px border sit inside it and are content, not extra inset. Repository detail
pages still place 18px between their header, view links and first Card; they
are not yet aligned with the 24px page frame.

Rules that follow from the table:

1. A container's own inset owns the space inside it. A child never adds a
   second inset, and a nested legacy panel inside a Card drops its own side
   padding.
2. The page header owns the gap to the first block. Page content never adds a
   top margin to compensate.
3. A top-level page shell has no inline padding. The 24px inset exists only when
   a page shell is nested inside a Card or panel.
4. A new page uses the existing shell, header and Card classes. It does not
   introduce a local width, inset or heading margin.
5. A page Card is static server-rendered markup, never a mounted React
   component. The host keeps its section or div, the `ran-booster-card` class
   and its `data-ran-booster-card` kind, and its first child is the public Card
   frame from the generated `ran-booster-wp-ui-static.css`:
   `<div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">`.
   The host draws nothing; the frame draws the border, radius and surface, and
   the content layer holds the inset profile above. A hidden Card puts `hidden`
   on the host, because the frame's layered `display: flex` outranks the user
   agent's `[hidden]` rule.

Troubleshooting Activity is a native table, not ARIA roles on a list. It
follows the Managed Plugins pattern of a summary row followed by a full-width
details row, with one `tbody` per record so the load-older append moves a
whole record. The table has a screen-reader `caption`, `th scope="col"`
headers and `data-label` cells that stack at 782px and below. Like every other
`.ran-booster-data-table-wrap` (`overflow-x: auto`), its wrapper declares
`role="region" tabindex="0"` with a descriptive `aria-label` so keyboard users
can scroll horizontally whenever content overflows. The Activity heading sits
8px (`--ran-booster-card-heading-gap`) above its description.

The provider Credentials and Webhook secrets tables, drawn for every provider
by `ProviderManagementTableRenderer`, use the same collection frame:
`.ran-booster-data-table-wrap` around a `.ran-booster-data-table`, without the
`--rows` modifier or the core `widefat striped` classes. Like Activity, each
record is its own `tbody`: the summary row, then, for a credential that can be
validated, a `__result` row whose single `colspan` cell holds the validation
result Notice at full width. The result row is `hidden` until a result exists;
the Validate response swaps the result host inside it and replaces the Health
cell's short label out of band, and the enhanced-mutation script shows the row
while its Notice is visible. Webhook secrets print no result row. Headers are
13px/600 on the Card surface, record groups alternate the subtle surface with
one divider between groups, so a hidden result row never shifts the stripe,
and the wrapper takes the inset radius. The frame uses `overflow: clip`, so a
striped row never paints over its rounded corners. It is `clip` and not
`hidden` because the frame contract test forbids `hidden` on the frame (the
commit that added the test records no further reason), and `clip` does not
make the frame a scroll container. Because the frame clips at its edge, the
focus ring of any focusable child at the edge must stay inside it:
`assets/ran-booster/40-tables-and-pills.css` owns a shared
`.ran-booster-admin .ran-booster-data-table-wrap:focus-visible` rule
(`outline: 2px solid var(--ran-booster-focus-color); outline-offset: -2px;`,
plus `forced-colors` `Highlight`) for all seven focusable table wrappers, and a
new focusable child needs the same inset ring.
Cells carry `data-label` and stack through the shared data-table rules at 782px
and below, with the result cell a full-width block under the stacked fields;
only the actions cell stays out of the label grid, with its Buttons in an inner `.ran-booster-actions` row so the
cell remains a real table cell. Both tables use auto table layout with vertically
centred cells like Activity; other data tables keep the shared top alignment.

The `Used by` column shares one lightweight in-cell pattern across both provider
tables (`#1562`). Zero entries stay unchanged (`0 packages` on Credentials; the
neutral `Not used` Badge on Webhook secrets; Releases-only webhook secrets keep
their package count text). A single entry renders inline as a plain underlined
link (package display name only on Credentials, falling back to the identifier
when uninstalled; repository locator breaking only after `/` on Webhook secrets)
with no count prefix and no disclosure chrome. Two or more entries render a
native borderless `<details class="ran-booster-usage-disclosure">` toggle with a
link-coloured localized count (`%d packages` / `%d repositories`) and rotating
chevron, a hairline divider beneath `<summary>` while open, and a plain
underlined `<ul>` with 6px vertical spacing, no inter-item dividers, no card
box, and any `"N more packages"` cap note preserved at the end — no JavaScript
toggle or overflow row is used. `Used by` keeps an `11rem` minimum width on
desktop and narrows to `8rem` inside the existing `max-width: 1100px` block in
`80-responsive.css`, where `.ran-booster-actions` stacks in a `max-content`
one-column grid, health labels stay `nowrap`, and only deployment-configuration
identifiers in the Name cell break anywhere so neither table overflows between
783px and 1100px.

The Repository detail "Packages using this repository" table and the
Troubleshooting diagnostics table use the same frame and the `--rows`
modifier, without `widefat`. Every data-table header is 13px/600, start-aligned
on the Card surface; a `th scope="row"` in a body row reads as a normal cell.
The diagnostics table keeps one `tbody` per result group with the strong
divider between groups, and each group restarts the row stripe. Its results
Card holds the heading, the count and the frame directly, with the frame 24px
(`--ran-booster-card-gap`) below the heading block as in Activity. In stacked cells every child sits in
the value column.

The Managed Plugins and Managed Themes table keeps its native `wp-list-table
widefat plugins` structure: two rows per package, the row-header checkbox
spanning both, `tbody#the-list` and every script hook. It takes the frame
only: `.ran-booster-data-table-wrap` (with `.ran-booster-package-table-wrap`)
around the table, inset 16px inside the Card below the toolbar like the
toolbar's own inset. It does not take the `.ran-booster-data-table` class, so
its own stacking at 782px and below is unchanged. Headers are 13px/600 on the
Card surface with the shared header border; the inline padding stays 16px so
headers line up with the cells. The stripe alternates per package, summary and
details rows together, and one divider separates packages. A package active in
WordPress keeps its stripe and shows a 3px inline-start accent bar in the
interactive brand stroke, on the checkbox cell from 783px and on the stacked
rows below that; the former full-row tint and the hover tint are retired. The
first-run "Add your first" empty state is not a collection yet and keeps the
bare Card; the filtered-empty row stays in the frame.

`tests/browser/page-frame.mjs` measures these values on a rendered page. It is
a private runner helper like the other browser checks, and it is how the
status column above stays honest.

### Static notices

Booster's server-rendered notices are static markup drawn with the public
Notice's own CSS from `ran-booster-wp-ui-static.css` and built through
`RAN\Admin\Component\AdminNotice` on top of WordPress Core's
`wp_get_admin_notice()`. No notice mounts React `Notice.Root`, and
`assets/ran-booster-cards.js` no longer mounts notices.
`tests/assets/notice-static-markup.test.mjs` verifies that `AdminNotice` owns
the static markup contract and that no notice depends on React mounting.

```html
<div
	class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error"
	data-ran-booster-admin-mutation-error
	data-ran-booster-ui-notice
	…
>
	<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">…</div>
	<div
		class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description"
		data-ran-booster-ui-notice-content
	>
		…
	</div>
	<div
		class="ran-wp-ui-notice__actions"
		data-ran-booster-ui-notice-actions
		hidden
	></div>
	<svg class="ran-wp-ui-notice__icon" aria-hidden="true" focusable="false" …>
		…
	</svg>
</div>
```

- **Title, description and actions parts (`#1429`):**
    - When a notice has a heading or summary separate from its detail, render the summary in a direct child `.ran-wp-ui-text.is-heading-md.ran-wp-ui-notice__title` above `.ran-wp-ui-notice__description` rather than using `<p><strong>`, `<strong>…<br>`, or two sibling `<p>` elements inside the description. Notices with a single message omit the title part.
    - Buttons belong in a direct child `.ran-wp-ui-notice__actions` (`data-ran-booster-ui-notice-actions`, hidden when empty, with `is-compact` and `.ran-wp-ui-notice__action-button` on each button to match `Notice.ActionButton`'s compact 32px size) rather than inside `[data-ran-booster-ui-notice-primary]` or a text paragraph. Links in that row take `.ran-wp-ui-text.is-body-md.ran-wp-ui-notice__action-link`. Scripts writing into `[data-ran-booster-ui-notice-primary]` write text only and clear/hide any sibling `[data-ran-booster-ui-notice-actions]` when replacing the notice.
    - **Recorded intentional exceptions (`#1429`):**
        - Webhook validation result notices (`RAN/Admin/WebhookManagement/views/panel.php`) render structured key-value status lines (`<strong>Settings:</strong> …`, `<strong>Ping:</strong> …`) inside `.ran-wp-ui-notice__description`; these labels identify per-step outcomes rather than a notice heading.
        - General Settings scope mutation error hosts (`views/settings-general.php`) retain `[data-ran-booster-ui-notice-primary]`, `[data-ran-booster-ui-notice-detail]` (current saved value), and `[data-ran-booster-ui-notice-field]` paragraphs inside `.ran-wp-ui-notice__description` so `assets/ran-booster-settings.js` and `assets/ran-booster-enhanced-mutations.js` can update and toggle them in place.
        - Multi-field form validation summaries (`assets/ran-booster-secure-inputs.js` inside `views/provider/modals.php`) keep their linked `<ul data-ran-booster-field-error-summary>` inside `.ran-wp-ui-notice__description` beneath `[data-ran-booster-ui-notice-primary]` per `#1445`.
        - Inline prose links that belong to a sentence (for example, `"This site needs a public HTTPS URL to receive webhooks"` in `WebhookDisplayModel`) remain inside their sentence `<p>` rather than moving to `.ran-wp-ui-notice__actions`.
        - Updater-lock release notice (`views/updater-lock-owner.php`) keeps its confirmed-release `<form>` (nonce, hidden fields, required confirmation checkbox, and compact `.ran-wp-ui-notice__action-button` submit button) inside `.ran-wp-ui-notice__description` so native form submission and required-checkbox validation work without JavaScript.
        - WordPress-screen native failure notices (`RAN/Admin/ManagedPluginFailureRows.php`): the Plugins screen failure row renders as a plain WordPress core `wp_admin_notice()` (`update-message inline notice-error notice-alt`, rewritten in place by `native-update-error.js`), and the Themes screen fallback notice (`data-ran-booster-background-theme-failure-notice`) renders only when `DeploymentAdminPresenter` is suppressed or unauthorized—where `load_global_notice_assets()` does not guarantee static Notice styles are enqueued—so both stay plain WordPress core notices with no `data-ran-booster-ui-notice` hooks.
    - **Credential expiry snooze link exception and Overview deduplication (`#1561`):** Inside `.ran-wp-ui-notice__description`, `CredentialExpiryNotice` ends each expiring-credential entry with its `Replace <label>` link on writable sites, a deployment-configuration note (`"This credential is managed by deployment configuration; update it there."`) when the credential is not editable in Booster, or a `"Review %s credentials"` link when file modifications are disabled. As a deliberate exception to the general `.ran-wp-ui-notice__action-button` rule, when one credential is shown and snooze is available, `"Remind me in 5 days"` renders inline right after that action or note as a link-styled `<button type="button" class="ran-booster-notice-snooze-link hide-if-no-js" data-ran-booster-notice-preference-mode="snooze">` behind a `.ran-booster-notice-action-sep` (`|`) separator, leaving `.ran-wp-ui-notice__actions` hidden; when multiple credentials are shown, the link-styled snooze button renders at the inline start of `.ran-wp-ui-notice__actions`. On Overview's dashboard view (`ran_booster_overview_presentation` neither `'onboarding'` nor `'automatic'`), the duplicate banner is suppressed after `snapshot()` so `Needs attention` surfaces expiring credentials once (while onboarding views keep the banner). Both `CredentialExpiryNotice` and `DeploymentAdminPresenter` use standard `.notice-dismiss` wiring (pre-hidden in PHP and revealed by `assets/notice-preference.js` only when that notice's localized dismissal config is present) instead of separate footer dismiss/acknowledge buttons, and `25-admin-primitives.css` carries the `a.ran-wp-ui-button` colour, radius and box-sizing rules for global notices on core screens where `10-buttons.css` is not loaded.
    - Because `@layer wp-ui` sets `display: flex` on `.ran-wp-ui-notice__actions`, `25-admin-primitives.css` also restores `display: none` on `.ran-wp-ui-notice__actions[hidden]` (both inside `.ran-booster-admin` and on global notices), and lets a trailing `[data-ran-booster-ui-disclosure]` auto-place below title, description and actions (`grid-column: 1 / -1`) rather than pinning it to `grid-row: 2`.
- Core's `notice notice-{intent}` classes (and `inline`, `is-dismissible`) stay,
  because core relocates and dismisses notices by them. Core's unlayered `.notice`
  frame outranks the `wp-ui` layer, so `25-admin-primitives.css` hands padding,
  border, radius, shadow and background back to the layer with `revert-layer`,
  and restates the Notice's `border-box`, which a Card's `content-box` would
  otherwise pass down through the `wp-ui` box-sizing utility.
- The Notice grid outranks the user agent's `[hidden]` rule; an unlayered
  `.ran-wp-ui-notice[hidden] { display: none }` restores it. Scripts that reveal a
  notice toggle `hidden` and set its text, as before.
- These rules match inside `.ran-booster-admin` and, for a notice that carries
  `data-ran-booster-ui-notice-scope="global"`, anywhere: on core screens, in a
  dialog portal, or where core moves a notice that is not `inline` above the
  shell. Off Booster screens `load_global_notice_assets()` loads the static sheet
  with the primitives sheet.
- A dismissible notice's `.notice-dismiss` button, Booster's own or the one core's
  `common.js` appends, is a direct child of the host and sits in the Notice's
  close-icon slot (third grid column, first row) instead of core's absolute
  position over the text.
- The content host stays a `div` and becomes the Notice description, so producer
  scripts find `[data-ran-booster-ui-notice-content]` and its paragraphs unchanged.
- `RAN\Admin\Component\NoticeIcon` prints the intent icon after the content, as
  `Notice.Root` does: `print_intent()` in templates, `markup()` in string-built
  output. Where the intent comes from a `notice-*` tone, the `is-*` class, the
  icon and `data-ran-booster-ui-notice-intent` are derived from the same value.
- `ran-booster-cards.js` never mounts notices (`mountNotice()` and the
  `NoticeRoot`/`NoticeDescription` runtime exports are removed), so there is no
  flash and no focus move, and the page looks the same without JavaScript.
- A static notice has no `Notice.List` live region and no
  `data-wp-ui-notice-politeness`. Announcements go through `wp.a11y.speak`.
- `design_tokens_handle()` supplies `--wpds-*` via `wp-theme` or the bundled
  `assets/lib/ran-booster-wpds-tokens.css` stylesheet wherever Notice styles
  load.

WordPress-native notices outside Booster screens (rendered with
`wp_admin_notice()` and no Booster static Notice classes or mount hooks):

| Host                                                                                                           | Why                                                                                                                                                |
| -------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| Unsupported Multisite notice (`RAN/Runtime/UnsupportedMultisiteBootstrap.php`)                                 | The safety bootstrap loads no Booster styles or scripts; it renders as a core notice                                                               |
| Plugins failure rows (`RAN/Admin/ManagedPluginFailureRows.php`)                                                | Their screen loads the Notice assets only while the failure notice is unacknowledged, and `native-update-error.js` rewrites the row                |
| Non-Booster signed interaction and extension-update notices (`SignedAdminInteractionFlow`, `ExtensionUpdates`) | On core screens where static Notice CSS is not guaranteed, they render as plain WordPress admin notices; on Booster screens they use `AdminNotice` |

A static notice whose intent a script changes in place (the Transporter export
message and preview notice, the repository branch check, the credential
validation result and the bulk update queue summary) changes it with
`window.ranBoosterNotice.setIntent( host, intent )` from `ran-booster-notice.js`.
The helper sets the `is-*` class, core's `notice-*` class and
`data-ran-booster-ui-notice-intent`, and replaces the icon with a clone from the
one `<template id="ran-booster-notice-icons">` that
`NoticeIcon::print_template()` prints after the shell on the screens with such a
host; neutral has no icon. It only redraws: announcements stay with
`ranBoosterAnnounce` and focus with the calling script. Scripts building notices
dynamically call `window.ranBoosterNotice.create()` rather than mounting React.

#### Actionable warning and notice links

Actionable warnings and notices link directly to their remediation destination
instead of naming a screen, tab, or panel without a link:

- **Placement and single-link discipline:** prefer an inline link on the
  actionable phrase inside the warning sentence. One link in a notice's
  `.ran-wp-ui-notice__actions` row is acceptable when the notice pattern already
  uses an action row. Fold or remove trailing body links, wrong destinations,
  and multi-link clutter.
- **Destination priority:** prefer the **control** that resolves the problem,
  then the **evidence** screen when no direct control exists, and link to
  **documentation** only when neither applies.
- **Capability gate and network-aware URLs:** every destination link must be
  gated on the target screen's capability and fall back to plain text when the
  current user lacks it. Build all internal administration destinations with the
  network-aware admin URL helper or base (`is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' )`),
  never bare `admin_url()`.
- **Landing-surface clarity:** linking to a control surface is only sufficient
  when that destination makes the broken condition and required action obvious
  on arrival (via clear inline status/guidance or a contextual documentation
  link on that control surface). If a destination control surface does not make
  the recovery step self-evident on its own, either improve the destination
  surface's on-screen guidance/docs link or allow a secondary `Learn more`
  documentation link alongside the control-surface link.
- **Passive results stay plain:** post-run and informational status messages
  that require no immediate navigation remain plain text.
- **Visible placement instead of hover text:** tooltips and `title` attributes
  cannot carry links; where hover text would otherwise be the only explanation
  of a blocked or disabled state, place the linked sentence visibly in the
  panel or card.
- **Continuity clause beside controls:** a paused or unavailable warning placed
  beside a control includes one short clause stating what still works or what
  happens to changes made there.
- **No public issue-form links:** admin warnings and diagnostic surfaces never
  link to public GitHub issue forms; issue reporting stays in the repository's
  contributing and security documentation.

### Static field validity indicator

Server-rendered field errors use the static form of the public
`ValidityIndicator` export from `@wordpress/ui` 0.26.0, with no new React
runtime (#1445, #928). `tools/wp-ui-static/extract.mjs` lifts `ValidityIndicator`
(`ran-wp-ui-validity-indicator`, `is-invalid`, `is-valid`,
`ran-wp-ui-validity-indicator__icon`, `ran-wp-ui-validity-indicator-jump`) and
its unlayered paragraph defense reset (`p.ran-wp-ui-reset-p`) verbatim into
`assets/lib/ran-booster-wp-ui-static.css`, verified by `pnpm ui:check`.

```html
<p
	id="ran-booster-repository-subdirectory-error"
	class="ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid"
>
	<svg
		class="ran-wp-ui-validity-indicator__icon"
		width="16"
		height="16"
		aria-hidden="true"
		focusable="false"
		…
	>
		…
	</svg>
	<span>…</span>
</p>
```

- `RAN\Admin\Component\NoticeIcon::validity_error_markup()` prints the 16px
  decorative `error` glyph from `@wordpress/icons` 20.0.0 before the escaped
  message span, matching `ValidityIndicator`'s layout without a box or
  background.
- The indicator sits directly under its control and above the control's help
  text, spaced by `--wpds-dimension-gap-sm` (matching `ControlWithError`'s
  `Stack gap="sm"`) through `margin-block` in `25-admin-primitives.css`.
- The invalid control sets `aria-invalid="true"`, links both the error ID and
  help ID in `aria-describedby`, moves focus with `autofocus`, and takes the
  scoped `--wpds-color-stroke-interactive-error` border token.

### Status badges

Status and label pills are the public Badge only. Every short status or label
pill is static markup from `RAN\Admin\Component\StatusBadge` (`print_tone()`,
`print_intent()`, `markup()` or `for_intent()`), drawn by the Badge's own CSS in
`ran-booster-wp-ui-static.css`. A script that changes one in place calls
`window.ranBoosterBadge.update()`.

`StatusBadge::INTENTS` is the single list of status tones (`neutral`, `pending`,
`info`, `ok`, `success`, `warning`, `error`) and maps each to its Badge intent.
Validators, presenters and renderers derive from it; none keeps its own list.

- Intents: `none` for outlined neutral pills, `draft` for flat borderless
  inactive toggle pills, `stable` for ready or active, `medium` for needs
  attention, `high` for failed, `informational` for a deliberate choice that is
  neither, such as manual updates or saving states.
- A Badge carries its own text, so status is never colour alone. Coloured dots
  before text, tinted pill spans and middot status suffixes in headings are
  retired; the provider status summaries, package row states and the active
  update source tab use the Badge.
- A Badge is an inline box, so a vertical margin on it never applies. A Badge
  that needs space above or below it is made block-level (`display: block` with
  `inline-size: fit-content`), as the Packages list summary Badge is, with the
  gap taken from a `--ran-booster-space-*` token.
- Booster CSS may lay a Badge out (margin, width, wrapping, alignment) but does
  not repaint it. Toggle status Badges set only compact spacing through the
  `--wpds-*` padding properties the Badge reads, keeping upstream `@wordpress/ui`
  `Badge` colours (`is-stable-intent`, `is-draft-intent`,
  `is-informational-intent`) intact.
- A sentence, a control state (a live selection count, a switch, a radio, a tab
  decoration), a step marker beside a heading or a `kbd` key cap is not a Badge.
- `AdminAssetContractTest` rejects pill and dot radii in Booster stylesheets
  outside a short allowlist of non-label shapes, rules that repaint the Badge,
  and the retired `ran-booster-status`, `ran-booster-status-dot`,
  `ran-booster-package-row__state-value`, `ran-booster-tile` and
  `ran-booster-pill` classes.

### Status icons

Readiness rows, webhook lifecycle steps, Overview attention rows, Onboarding
checklist rows and Extensions compatibility rows share one static SVG icon set
rendered by `RAN\Admin\Component\NoticeIcon` (`RAN/Admin/Component/NoticeIcon.php`),
with no new `@wordpress/ui` runtime, replacing the retired CSS ringed glyphs
(`.ran-booster-readiness-icon` in `assets/ran-booster/65-package-settings.css`,
the duplicate step-marker copy in
`assets/ran-booster-repository-webhook-management.css`, and the
`--ran-booster-status-marker-*` tokens in
`assets/ran-booster/00-foundations.css`) and typed `✓` / `×` marks in
`views/extensions.php` (#1464, PR #1539).

- `NoticeIcon::PATHS` holds the four Notice intent glyphs from `@wordpress/icons`
  (`info`, `warning`, `success`, `error`) plus two owner-approved Booster-drawn
  icons (2026-12-06, PR #1539) in the same `24x24` `viewBox` and `1.5px` stroke
  weight: `not_applicable` ("doesn't apply", muted circle with centered
  horizontal bar) and `not_checked` ("not checked yet", amber ring of eight
  dashes).
- `NoticeIcon::markup()`, `NoticeIcon::print_intent()` and
  `NoticeIcon::print_template()` remain scoped to the four Notice intents
  (`NoticeIcon::NOTICE_INTENTS`), so `ran-booster-notice.js` keeps its exact
  four-icon template.
- Status rows and markers call `NoticeIcon::status_markup()`,
  `NoticeIcon::print_status()`, `NoticeIcon::status_for_state()` or
  `NoticeIcon::print_state()`, emitting a decorative 20px SVG
  (`aria-hidden="true" focusable="false"`) with `ran-booster-status-icon` and
  its `is-<status>` modifier. Adjacent text carries the meaning; icon colour
  comes solely from existing Booster status tokens in
  `assets/ran-booster/25-admin-primitives.css`.
- Readiness row state classes follow meaning, never visual similarity (#965):
  `is-ok` for passed, `is-pending` for not run yet or unreached, `is-neutral`
  for rows that cannot apply to the current source or setup, and `is-warning`
  or `is-error` for warnings and blockers.

### Domain icons and onion-layer entity headers

Domain glyphs, contrast-guarded extension brand marks, and entity headers are
rendered server-side by `RAN\Admin\Component\AdminIcon`
(`RAN/Admin/Component/AdminIcon.php`) with styling in
`assets/ran-booster/25-admin-primitives.css`, adding zero client bundle bytes:

- **Identity page headers (`RAN\Admin\Component\PageHeader`, `.ran-booster-identity-header`, `.ran-booster-identity-mark`):**
  Every top-level and entity page header renders through `PageHeader::print()`
  as a balanced `<header>` inside an enclosing
  `<section class="ran-booster-page-shell" aria-labelledby="...">` landmark
  (preventing misplaced `role="banner"` landmarks) directly on the WordPress
  admin canvas (`#f0f0f1`). Desktop (`> 600px`) uses a responsive CSS grid
  (`48px minmax(0, 1fr)`, expanding via `:has(> .ran-booster-identity-header__actions)`
  to `48px minmax(0, 1fr) auto` with `column-gap: 16px` and `row-gap: 3px`):
  a `48x48` identity mark in Column 1 (`grid-row: 1 / span 2`), `<h2>` and
  optional status badges in Column 2 Row 1, prose `<p>` (`max-inline-size: 760px`)
  or structured `<div>` metadata (heavier `•` `.ran-booster-identity-header__sep`,
  plain medium-weight monospace `<code>`) in Column 2 Row 2, and optional
  actions in Column 3 (`grid-row: 1 / span 2; align-self: center`) so CTAs
  never stretch Row 1. Every header owns `margin-block-end: var(--ran-booster-card-gap)`
  (`24px`), with `.ran-booster-identity-header + * { margin-block-start: 0 }`
  preventing stacked margins; provider page-level notices render immediately
  below `PageHeader`, outside `.ran-booster-card`, at `0px` inline inset. On
  narrow viewports (`<= 600px`), the identity mark and Column 1 track collapse
  to `40x40` (`column-gap: 12px`, `row-gap: 6px`), metadata spans full width
  with structured items stacked vertically and separators hidden, and actions
  drop cleanly below metadata. Top-level hub screens reuse existing Core glyphs
  — `Overview` (`views/onboarding.php`, `home`), `Extensions`
  (`views/extensions.php`, `extensions`), `Settings` (`views/settings.php`,
  `gear`), `Troubleshooting` (`views/troubleshooting.php`, `tools`), and
  `Documentation` (`views/documentation.php`, `book`) — alongside the
  1-icon-per-layer entity progression: Layer 1 Git Provider (`provider.php`,
  framed contrast-guarded extension brand mark or Series 0100 `git-host`
  fallback), Layer 2 Repository (`RepositoryDetailRenderer::header_markup()`,
  framed MIT Primer Octicons `git-merge` `repo` glyph with the `14px` provider
  mark in Row 2), Layer 3 Package (`packages/edit.php`, `packages/index.php`,
  `packages/create.php`, `packages/recovery.php`, framed `blocks` or
  `site-frame` with the `16px` provider mark in Row 2 on Edit), and Transporter
  (`portability.php`, framed `transporter`).
- **Canonical icon scale, optical balance & single muted tone:** Admin UI icons
  render exclusively through `AdminIcon` or `NoticeIcon` (zero raw inline
  `<svg>` in `views/`) using one muted tone (`.ran-booster-icon--muted`,
  `#50575e`; `.ran-booster-icon--subtle` is retired):
  - **`22px`** for framed `.ran-booster-identity-mark` tiles (`48x48` desktop,
    `40x40` narrow).
  - **`18px`** for Documentation chapter `<h3>` headings, WP Dashboard widget
    inventory tiles, and header mark.
  - **`16px`** as the default small-inline baseline (aligned to native `16x16`
    Primer Octicons) across card `<h3>` headings, `<legend>`, Documentation TOC
    `<h4>` and inline `<h4>`, Onboarding and Documentation CTA buttons, Package
    edit header metadata, summary sidebar, and source-choice controls, Overview
    activity operations, modal titles, and icon-only controls (`copy`, `check`,
    `eye`, `close`, `chevron-*`).
  - Compact `14px`/`15px` sizes remain only on dense secondary surfaces where
    explicit compact alignment applies (such as table cells, Troubleshooting
    sub-tabs, Repository detail summaries, and Extensions sidebar links); avoid
    mixing ad-hoc `14px`/`15px` calls alongside `16px` inline icons.
  - **Optical balance across `16x16` and `24x24` glyph families:** `AdminIcon`
    centers `CUSTOM_24_SHAPES` (`viewBox="0 0 24 24"`, `stroke-width` `2` on
    primary contours and `1.7`–`1.85` on internal details) and
    `ROLE_FALLBACK_24_PATHS` (`viewBox="0 0 24 24"`, Series 0100 filled marks)
    at `(12, 12)` with `~87%`–`92%` outer painted bounds strictly inside
    `[1, 23]` (zero viewBox-edge stroke clipping) so custom and fallback glyphs
    match `16x16` Primer Octicons (`FILLED_16_PATHS`) in perceived size and
    stroke weight at `16px`–`22px` without maintaining duplicate `16x16` icon
    sets.
- **Extension branding, 3-surface cap & forced-colors contract:** Every
  `AdminIcon` glyph and identity mark emits `aria-hidden="true" focusable="false"`,
  never overlays corner badges, never renders third-party
  `ExtensionMetadata::$icon_paths` at `128x128`, and collapses cleanly to
  `Canvas` / `CanvasText` under `@media (forced-colors: active)`. Curated
  Extensions cards keep their static `128x128` SVG across inactive and active
  states, reserving `AdminIcon::extension_tile_markup()` for entries without a
  curated `image_url`. See
  [Extension icons and branding contract](provider-extension-contract.md#extension-icons-and-branding-contract)
  for the full three-case color model, role fallbacks, non-provider
  3-surface cap, and feature-detection contract.
- **DOM focus order:** `.ran-booster-package-summary` remains in its natural
  DOM order after the main column (never reordered visually with CSS `order`).

### Readiness panels and rows

Release readiness and Branch readiness on Edit plugin and theme are static
lists (`.ran-booster-readiness-list`, `.ran-booster-readiness-item`,
`.ran-booster-readiness-warnings`, `.ran-booster-readiness-actions` in
`assets/ran-booster/65-package-settings.css`, plus `.ran-booster-return-readiness`
in `assets/ran-booster-release-management.css`) built from existing compact
disclosures (`data-ran-booster-ui-disclosure-density="compact"` with native
`<details>` fallback), `NoticeIcon`, `StatusBadge` and `ButtonClasses`, rendered
by `RAN/Admin/PackageStatusProjection.php`,
`RAN/Admin/ReleaseManagement/ReleaseManagementDisplay.php` and
`views/packages/branch-readiness.php` with no new `@wordpress/ui` runtime
(#965, #894, #1464):

- **Shared 8-gate Release readiness builder:** `PackageStatusProjection::release_readiness()`
  produces the ordered gates, separate uncounted warnings list, count, badge
  label and intent, and `is_ready` flag for the package page, the switch panel
  and the install form. The eight gates in check order are: (1) Repository
  access, (2) Installed identity and Update URI (package page and switch panel
  only; omitted on the install form), (3) Repository has published releases,
  (4) Latest release has one ZIP, (5) ZIP folder matches this plugin/theme,
  (6) Update URI header, (7) Version header matches tag, and (8) Compatible
  with this site.
- **Count, warnings, fail-closed errors and unreached gates:** The badge always
  counts only the gates shown (`n of 8 ready`, or `n of 7 ready` on the install
  form) and uses green (`stable`) intent only when every shown gate passes with
  zero warnings (`8 of 8 ready` on the switch panel / `7 of 7 ready` on the
  install form, where full ZIP inspection runs). On the Releases-managed package
  page, `Check now` verifies release metadata through `single_zip`
  (`checked_through => 'single_zip'`) without downloading or opening the release
  ZIP, so gates 1–4 pass while the four ZIP-inspection gates (5–8) stay
  `is-pending` (`Checked when the latest release ZIP is inspected.`) and the
  badge stays amber (`medium`) at `4 of 8 ready`.
  Warnings sit in a separate list underneath (`.ran-booster-readiness-warnings`),
  are never counted, and keep the badge amber (`medium`) so green `stable`
  intent never sits above a warning or blocker; any gate error uses `high`
  intent. Any unrecognised non-empty failure code fails closed on Gate 1 rather
  than reporting ready. Only `Release not immutable`
  is rendered, only when Updates is `Automatic`, only when explicit `false`
  immutability facts are supplied, and never in the switch panel. After the
  first failing gate (or before any check runs), unreached gates use
  `is-pending` and name the gate they wait on.
- **Branch readiness rows and badge:** Branch readiness retains its three
  titled rows — **Saved repository**, **Repository subdirectory**, and
  **Webhook health** — across `Disabled`, `Manual`, and `Automatic` update
  policies, with **Webhook secret** and **Webhook receiver** appearing only in
  the retained view inside a Releases package's switch panel. Its summary
  carries only the `Needs attention` badge when Updates is `Automatic` and
  webhook requirements or repository identity need attention (no `Ready`
  badge).
- **Open-by-default with session hold:** On the Releases-managed package page,
  Release readiness starts closed (and Release track starts open) when all four
  metadata-verified gates (`repository_access`, `installed_identity`,
  `published_releases`, `single_zip`) pass with zero errors, zero warnings, and
  no repository identity-confirm notice or changed-repository block; it opens by
  default when unchecked, when any gate fails or warns, when a readiness warning
  applies, or when a repository identity-confirm notice or changed-repository
  block applies. On the switch panel and install form, full ZIP inspection runs
  across all shown gates (`8 of 8 ready` / `7 of 7 ready`). Branch readiness
  opens by default when `Needs attention` shows or **Saved repository** or
  **Repository subdirectory** fails, and starts closed otherwise. Manual toggles
  are held for the browser session in `sessionStorage`, scoped per package and
  readiness surface (`data-ran-booster-readiness-session-key`), failing safely
  when storage is unavailable.

### Fact lists

Package details in `views/packages/index.php` (covering both Plugins and Themes
lists together) use the repository detail page's static fact-list form
(`.ran-booster-repository-detail__facts` in
`assets/ran-booster/30-provider-cards.css`,
`assets/ran-booster/60-packages.css` and
`assets/ran-booster/80-responsive.css`, shared with
`RAN/Admin/Component/RepositoryDetailRenderer.php`): bold label on the left,
value on the right, stacking to a single column at `782px`. The superseded
multi-column `.ran-booster-package-row__details-grid` and
`.ran-booster-package-row__details-grid--branch` classes and CSS rules are
retired (#1464, PR #1539).

### Overview named static additions (#966)

Overview (`views/onboarding.php`, `views/overview-dashboard.php`,
`assets/ran-booster-onboarding.css`) adds five owner-authorised static patterns
built solely from existing tokens and primitives, with no new `@wordpress/ui`
runtime component or tone and no new persistent state (#966, #1464):

- **Needs attention row, amber border and scrollable overflow:** Needs attention
  renders only when at least one condition or unavailable state qualifies, as an
  open-by-default, non-dismissible prominent disclosure
  (`data-ran-booster-ui-disclosure="overview-attention"`, `CollapsibleCard` with
  native `<details open>` fallback and a count `StatusBadge` in the header meta
  slot). The card uses the built danger border
  (`data-ran-booster-ui-disclosure-tone="danger"`) when any item is critical and
  the static Booster CSS class `.ran-booster-overview-attention--warning`
  (`--ran-booster-status-warning-border`) when every item is a warning. All
  sorted items (critical first) render directly in
  `.ran-booster-overview-attention__list`; when more than five items are
  present, `.ran-booster-overview-attention__list--scrollable` caps the list at
  `25rem` with vertical scrolling (`overflow-y: auto`) so every item remains
  directly actionable (#1582). Each condition sits in a bordered row
  (`.ran-booster-overview-attention__row`, `--ran-booster-radius-inset`) with a
  decorative `NoticeIcon`, bold title or grouped count, plain-text condition
  underneath (no badges on rows; failures read `"Update failed"` alone, and
  single non-expired credential rows append their countdown detail such as
  `"Credential expiring · Expires in 22 days"`), a site-formatted `<time>` only
  where an event exists (failed/needs-review updates and credential expiry;
  paused, webhook and repository-identity rows show no time), and one secondary
  `Review` button (`ButtonClasses::secondary( false, true )`) whose
  `aria-describedby` references both the row's title and condition.
- **Recent Activity mini-cards with left-edge status stripe:** Each Recent
  Activity entry (`.ran-booster-overview-activity__row`) renders as a bordered
  rounded card (`--ran-booster-radius-inset`) accented with a `4px`
  `border-inline-start` status stripe using existing semantic status tokens
  (`--ran-booster-status-error`, `--ran-booster-status-ok`, and
  `--ran-booster-status-warning`, with pending and neutral tones falling back
  to `--ran-booster-border`). Its top row uses a `minmax(0, 1fr) auto` header
  grid for the site-formatted `<time>` and outcome `StatusBadge`, above a second
  row holding the linked managed package display name (when present) and
  translated operation label.
- **Large total numeral:** Plugins and Themes counts in the Managed packages
  card sit side by side in a two-column grid (collapsing to one column only
  below `220px` card body width via container query) with stacked links under
  each label and use the static numeral style
  `.ran-booster-overview-package-count` (`28px`, tabular numerals; allowlisted
  as a stat numeral in `AdminAssetContractTest`), replacing the retired
  `"Updates disabled: N"` line while retaining `#1111`'s paused source lines
  under a divider rule when a source switch is off and preserving the
  unavailable state when inventory is incomplete.
- **Proportion bar:** Managed packages renders three ordered indicators
  (`Update source`, `Updates`, `WordPress`) with a decorative
  `aria-hidden="true"` segmented bar (`.ran-booster-overview-proportion-bar`,
  `.ran-booster-overview-proportion-bar__segment`) and an accessible text legend
  (`.ran-booster-overview-indicator__legend`) carrying every non-zero count.
  `@wordpress/ui` `Meter` was considered and rejected (owner decision,
  2026-12-05) because it represents a single scalar value rather than
  proportional segments. Zero-count states are omitted from both bar and legend.
  State colours come solely from existing tokens (`Automatic, unavailable` uses
  the neutral tone matching `#890` and applies only to Branch + Automatic
  packages when the provider is unadmitted or site readiness is not ready;
  `Working copy` uses the amber warning token and reads the shared `#889`
  `TargetWorkingCopy` probe).
- **Underlined card headers and stacked group:** Overview and onboarding cards
  reuse `.ran-booster-settings-section__header` and
  `.ran-booster-settings-section__body` from
  `assets/ran-booster/65-package-settings.css` (including the heading-and-badge
  row on Secure credential storage, with a non-wrapping badge and zero extra
  gap above the body) so every card header carries the same full-width underline
  without a second header style. On the Overview dashboard, Git providers stacks
  over Secure credential storage inside `.ran-booster-overview-stack` in the
  three-column band (`>= 888px`), spans the full row side by side in the
  two-column band (`584px <= inline-size < 888px` via container query), and
  returns to stacked in the single-column band (`< 584px`).

### Onboarding named static additions (#770)

Onboarding (`views/onboarding.php`, `assets/ran-booster-onboarding.css`) adds
two static patterns built solely from existing Admin Shell assets, tokens and
primitives, with no new `@wordpress/ui` runtime component, no new colour
literals and no new persistent state (#770, #1464):

- **Branded welcome band:** A dark welcome band
  (`.ran-booster-onboarding__welcome`) sits at the top of onboarding above the
  local-development notice and Get started checklist, holding the page heading,
  introductory copy and the existing `Skip onboarding` toggle
  (`.ran-booster-onboarding__welcome-skip`). It reuses the flat brand surface
  and foreground tokens (`--ran-booster-brand-surface`,
  `--ran-booster-brand-ink`, `--ran-booster-brand-body`, and
  `--ran-booster-brand-hover`) and the
  decorative `aria-hidden="true"` cream nozzle SVG asset
  (`assets/booster-nozzle-10364e-cream-transparent.svg`), with a `forced-colors`
  fallback that switches to `Canvas` / `CanvasText` and hides the decorative
  asset.
- **Three-segment onboarding progress bar and calm first-run checklist:** The
  single unnumbered `Get started` static Card carries a text progress summary
  (`"%d of 2 set up · secure storage is optional"` while storage is not set up,
  `"%d of 2 set up"` once storage is configured or healthy, and `"All set up"`
  once all three are complete) and a decorative `aria-hidden="true"`
  three-segment bar (`.ran-booster-onboarding__progress-bar` with
  `.ran-booster-onboarding__progress-segment` items): segment 1 (`Git provider`)
  fills when configured providers are admitted and stays unfilled with a warning
  icon and inline provider-attention messages when any provider is not admitted;
  segment 2 (`Your first plugin or theme`) fills from the existing
  managed-package inventory once any managed plugin or theme exists while
  keeping the `Install a plugin` and `Install a theme` buttons; segment 3
  (`Secure storage`, optional, `.ran-booster-onboarding__progress-segment--optional`)
  renders neutral (`--ran-booster-surface-subtle`) with a dashed border
  (`--ran-booster-border`) until storage is configured or healthy
  (`path_configured` or `storage_healthy`), when it fills with
  `--ran-booster-status-ok`. `@wordpress/ui` `Meter` was considered and rejected
  because it represents one scalar value rather than three distinct step
  segments. `Moving to or from another site` (`Transporter`) is not counted in
  the bar. During onboarding, Needs attention does not render (it remains an
  Overview dashboard surface), no notice renders when secure storage has never
  been set up, and the unreadable-storage notice in `CredentialExpiryNotice`
  renders on Booster pages except Settings. A slim `Do more with extensions`
  static Card naming no provider sits below `Get started`, keeping both `Browse
extensions` buttons.

### Package install named static additions (#894, #1464, #1626)

Install / Connect (`views/packages/create.php`,
`views/packages/fields/repository.php`, `views/packages/source-choices.php`,
`views/packages/source-settings.php`) adds two static patterns built from
existing native controls, tokens, `StatusBadge`, and `ButtonClasses`, with new
Booster CSS only and no new `@wordpress/ui` runtime:

- **Repository and branch lookup list (`#894`, `#1464`, `#1505`):** Replaces the
  retired repository picker dialog with an inline tinted panel
  (`.ran-booster-repository-picker` in
  `assets/ran-booster/20-repository-picker.css`, using
  `--ran-booster-surface-subtle`, `--ran-booster-border`, and the shared inset
  radius in `assets/ran-booster/25-admin-primitives.css`) placed directly under
  the field. Its single-line toolbar (`.ran-booster-repository-picker__toolbar`)
  pairs the result count (`.ran-booster-repository-picker__status`) with the
  inline filter input (`.ran-booster-repository-picker__search`) and a minimal
  neutral `Close` button (`ButtonClasses::for( 'neutral', 'minimal' )`,
  `.ran-booster-repository-picker__close`). Inside
  `.ran-booster-repository-picker__list` (which uses the shared diagonal
  progress stripe on `.is-checking::before`), each result renders as one boxed
  button row (`.ran-booster-repository-picker__repository` on
  `--ran-booster-surface` with `--ran-booster-border` and
  `--ran-booster-surface-info` hover/focus) showing
  `.ran-booster-repository-picker__repository-name` above
  `.ran-booster-repository-picker__repository-details`. For repositories, it is
  rendered in `views/packages/fields/repository.php` with
  `RAN/Admin/RepositoryPickerController.php` and enhanced by
  `renderRepositories()` in `assets/ran-booster-repository-picker.js`, with
  native `formnovalidate` submit fallback without JavaScript. **Built (`#1505`,
  PR `#1680`):** branch fields reuse this same static lookup-list component
  (displaying branch names with the default branch marked) wherever a provider
  implements `RAN\RepositoryProvider\RepositoryBranchLister` (provider contract
  in `#1622`; built across `views/packages/fields/branch.php`,
  `RAN/Admin/PackageAdminController.php`,
  `RAN/RepositoryProvider/RepositoryBranchLister.php`,
  `RAN/Admin/ReleaseManagement/ReleaseManagementDisplay.php`,
  `assets/ran-booster-repository-picker.js`, and
  `assets/ran-booster-release-management.js`; providers without that capability
  show `Look up` only).
- **Install source choice cards (`#894`, `#1626`):** `views/packages/source-choices.php`
  (in `create` mode inside `views/packages/source-settings.php`) renders the
  **Releases** and **Branch** source choices as static selectable cards
  (`.ran-booster-source-choices` / `.ran-booster-source-choice` in
  `assets/ran-booster/65-package-settings.css`, plus `.is-checking` and
  `.is-available` states in `assets/ran-booster-release-management.css`, driven
  by `assets/ran-booster-packages.js` and
  `assets/ran-booster-release-management.js`). Each card is a native
  `<button type="button" aria-pressed="..." aria-labelledby="..." aria-describedby="...">`
  (not an ARIA tab widget) built from a decorative radio mark
  (`.ran-booster-source-choice__radio`, `--ran-booster-radius-circle`), a header
  row (`.ran-booster-source-choice__header`) pairing the heading with the static
  `StatusBadge::for_intent( 'Selected', 'informational' )`
  (`.ran-booster-source-choice__badge`), description `<small>`, and Branch's
  committed-files note (`.ran-booster-source-choice__meta`), styled solely with
  existing `--ran-booster-surface`, `--ran-booster-surface-info`,
  `--ran-booster-surface-subtle`, `--ran-booster-strong-divider` and
  `--ran-booster-radius-control` tokens.

### Named static additions summary (1.0.0-beta.53, #1464)

Every named addition built in `1.0.0-beta.53` is **static** markup and Booster
CSS built from existing Booster primitives and tokens, adding zero new
`@wordpress/ui` runtime components:

| Named static addition                                                                  | Issue / PR                             | Existing parts composed                                                                                                                                                                                                                                                                                                                                                     | PHP / view & CSS files                                                                                                                                                                                                                                                                                                                                                                                                |
| -------------------------------------------------------------------------------------- | -------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| One status icon set (`not_applicable`, `not_checked` + 4 Notice icons)                 | `#1464` (PR `#1539`)                   | `NoticeIcon` 24px viewBox / 1.5px stroke SVGs, existing status colour tokens                                                                                                                                                                                                                                                                                                | `RAN/Admin/Component/NoticeIcon.php`, `assets/ran-booster/25-admin-primitives.css`                                                                                                                                                                                                                                                                                                                                    |
| Package details fact list                                                              | `#1464` (PR `#1539`)                   | Shared `<dl>` `.ran-booster-repository-detail__facts` from repository detail                                                                                                                                                                                                                                                                                                | `views/packages/index.php`, `RAN/Admin/Component/RepositoryDetailRenderer.php`, `assets/ran-booster/30-provider-cards.css`, `assets/ran-booster/60-packages.css`, `assets/ran-booster/80-responsive.css`                                                                                                                                                                                                              |
| Static field validity indicator (`ValidityIndicator`)                                  | `#1445`, `#928` (PRs `#1519`, `#1687`) | Extracted `@wordpress/ui` 0.26.0 `ValidityIndicator` CSS, `NoticeIcon::validity_error_markup()`, and scoped `[aria-invalid="true"]` error border coverage across validated admin forms in `assets/ran-booster/25-admin-primitives.css`                                                                                                                                      | `RAN/Admin/Component/NoticeIcon.php`, `assets/lib/ran-booster-wp-ui-static.css`, `assets/ran-booster/25-admin-primitives.css`, `assets/ran-booster-release-management.css`                                                                                                                                                                                                                                            |
| Overview Needs attention row & scrollable list                                         | `#966`, `#1582`                        | `CollapsibleCard` (`<details open>` fallback), `NoticeIcon`, `StatusBadge`, `ButtonClasses::secondary( false, true )`, `<time>` only where an event exists (none on paused/live-state rows)                                                                                                                                                                                 | `views/onboarding.php`, `assets/ran-booster-onboarding.css`                                                                                                                                                                                                                                                                                                                                                           |
| Overview Needs attention card amber border                                             | `#966`                                 | Existing `--ran-booster-status-warning-border` token on `.ran-booster-overview-attention--warning` (danger border uses built `danger` tone)                                                                                                                                                                                                                                 | `views/onboarding.php`, `assets/ran-booster-onboarding.css`                                                                                                                                                                                                                                                                                                                                                           |
| Overview Recent Activity mini-cards                                                    | `#966`                                 | Bordered inset surface (`--ran-booster-radius-inset`), 4px semantic left stripe, `<time>`, `StatusBadge`                                                                                                                                                                                                                                                                    | `views/overview-dashboard.php`, `assets/ran-booster-onboarding.css`                                                                                                                                                                                                                                                                                                                                                   |
| Overview Managed packages large total & proportion bar                                 | `#966`, `#1464`                        | Tabular `28px` numeral (`.ran-booster-overview-package-count`), decorative `aria-hidden="true"` `.ran-booster-overview-proportion-bar` + accessible text legend (`@wordpress/ui` `Meter` rejected)                                                                                                                                                                          | `views/overview-dashboard.php`, `assets/ran-booster-onboarding.css`                                                                                                                                                                                                                                                                                                                                                   |
| Overview & Onboarding underlined card headers & stacked group                          | `#966`                                 | Static Card frame, shared `.ran-booster-settings-section__header` / `__body`, container-queried `.ran-booster-overview-stack`                                                                                                                                                                                                                                               | `views/onboarding.php`, `views/overview-dashboard.php`, `assets/ran-booster-onboarding.css`, `assets/ran-booster/65-package-settings.css`                                                                                                                                                                                                                                                                             |
| Onboarding branded welcome band                                                        | `#770`                                 | Flat brand surface/foreground tokens (`--ran-booster-brand-*`), cream nozzle SVG asset, `forced-colors` fallback                                                                                                                                                                                                                                                            | `views/onboarding.php`, `assets/ran-booster-onboarding.css`, `assets/booster-nozzle-10364e-cream-transparent.svg`                                                                                                                                                                                                                                                                                                     |
| Onboarding three-segment progress bar & checklist                                      | `#770`, `#1464`                        | Static Card, decorative `aria-hidden="true"` `.ran-booster-onboarding__progress-bar` (optional storage segment tinted with dashed border), text progress summary, `NoticeIcon`, `StatusBadge`, `ButtonClasses` (`@wordpress/ui` `Meter` rejected)                                                                                                                           | `views/onboarding.php`, `assets/ran-booster-onboarding.css`                                                                                                                                                                                                                                                                                                                                                           |
| Repository and branch lookup list _(branch-field reuse built in `#1505` / PR `#1680`)_ | `#894`, `#1464`, `#1505` (PR `#1680`)  | Tinted panel (`.ran-booster-repository-picker`), single-line count/filter toolbar on the repository picker (the branch picker places its status line below the filter toolbar), `ButtonClasses::for( 'neutral', 'minimal' )`, boxed result buttons, native fallback (`formnovalidate` on package repository and branch pickers; ordinary native submit on Switch to branch) | `views/packages/fields/repository.php`, `views/packages/fields/branch.php`, `RAN/Admin/RepositoryPickerController.php`, `RAN/Admin/PackageAdminController.php`, `RAN/RepositoryProvider/RepositoryBranchLister.php`, `RAN/Admin/ReleaseManagement/ReleaseManagementDisplay.php`, `assets/ran-booster/20-repository-picker.css`, `assets/ran-booster-repository-picker.js`, `assets/ran-booster-release-management.js` |
| Install source choice cards                                                            | `#894`, `#1626`                        | Native `aria-pressed` `<button>` cards (`.ran-booster-source-choice`), decorative radio circle, `StatusBadge::for_intent( 'Selected', 'informational' )`, existing surface/control tokens                                                                                                                                                                                   | `views/packages/source-choices.php`, `views/packages/source-settings.php`, `views/packages/create.php`, `assets/ran-booster/65-package-settings.css`, `assets/ran-booster-release-management.css`                                                                                                                                                                                                                     |
| Eight-gate Release readiness & Branch readiness lists                                  | `#965`, `#894`                         | Compact `CollapsibleCard` (`<details>` fallback), `.ran-booster-readiness-list`, `NoticeIcon`, `StatusBadge`, `ButtonClasses`, footer band `.ran-booster-readiness-actions`                                                                                                                                                                                                 | `RAN/Admin/PackageStatusProjection.php`, `RAN/Admin/ReleaseManagement/ReleaseManagementDisplay.php`, `views/packages/branch-readiness.php`, `assets/ran-booster/65-package-settings.css`, `assets/ran-booster-release-management.css`                                                                                                                                                                                 |
| Provider `Used by` inline disclosure                                                   | `#1562`                                | Native borderless `<details class="ran-booster-usage-disclosure">` + plain `<ul>`                                                                                                                                                                                                                                                                                           | `views/provider.php`, `assets/ran-booster/30-provider-cards.css`                                                                                                                                                                                                                                                                                                                                                      |
| Manual webhook setup step list & shared secret field                                   | `#1418`                                | Static `<dl class="ran-booster-manual-setup__rows">`, `views/copy-displayed-value.php`, `views/provider/secret-field.php`, `ValidityIndicator`, `ButtonClasses` (inside existing `Dialog` or inline fallback)                                                                                                                                                               | `views/provider/manual-setup.php`, `views/provider/secret-field.php`, `assets/ran-booster-repository-webhook-management.css`                                                                                                                                                                                                                                                                                          |
| Unavailable managed packages warning list                                              | `#1464`, `#894`                        | Static warning Notice (`.ran-booster-unavailable-packages`), `NoticeIcon`, `ButtonClasses::secondary( false, true )`                                                                                                                                                                                                                                                        | `views/packages/index.php`, `assets/ran-booster/60-packages.css`                                                                                                                                                                                                                                                                                                                                                      |
| Server-rendered no-JS confirmation cards                                               | `#1551`, `#1558`, `#1559`              | Static Card frame (`.ran-wp-ui-card`), `ButtonClasses`, `ValidityIndicator` (where replacement required)                                                                                                                                                                                                                                                                    | `views/provider/confirm-action.php`, `views/packages/confirm-action.php`, `assets/ran-booster/30-provider-cards.css`, `assets/ran-booster/65-package-settings.css`                                                                                                                                                                                                                                                    |

### Type scale

Booster uses the WordPress design-system type scale, the same one Jetpack Boost
renders: three text sizes plus a caption. The sizes are the `--wpds-typography`
tokens, so they follow the design system. Booster's own tokens in
`assets/ran-booster/00-foundations.css` are named after them.
`test_headings_take_their_size_from_the_shared_type_scale` fails on any raw size
outside the listed icon and numeral exceptions.

The `--wpds-*` tokens come from WordPress's `wp-theme` style, which exists from
WordPress 7.1. Booster supports 7.0, so when `wp-theme` is not registered it
loads a bundled copy of the same tokens, `assets/lib/ran-booster-wpds-tokens.css`.
`scripts/build-wpds-tokens.mjs` generates it from the `@wordpress/theme` release
that the pinned `@wordpress/ui` depends on (`pnpm ui:build`, checked by
`pnpm ui:check`), and `tests/assets/wpds-tokens.test.mjs` fails if any stylesheet
reads a token the bundle does not define, including the component styles
embedded in the bundled scripts. WordPress 7.1.4's own set is older than the
bundle (167 tokens against 171); the few newer tokens are read only with a
neutral-surface fallback, so nothing breaks there. Without a token source the type scale,
colour and spacing are all undefined and the screens render unstyled, so any
change to how the styles load must keep a source on WordPress 7.0.x.

| Role                                                       | Token                        | Size / weight |
| ---------------------------------------------------------- | ---------------------------- | ------------- |
| Page title, count numerals                                 | `--ran-booster-font-size-xl` | 20px / 600    |
| Card title, prominent disclosure header, `h2`/`h3`         | `--ran-booster-font-size-lg` | 15px / 600    |
| Sub-heading (`h4`-`h6`), nested panel header, table header | `--ran-booster-font-size-md` | 13px / 600    |
| Compact disclosure header, labels                          | `--ran-booster-font-size-md` | 13px / 500    |
| Body and help text                                         | `--ran-booster-font-size-md` | 13px / 400    |
| Caption                                                    | `--ran-booster-font-size-sm` | 12px / 400    |

Weights are `--ran-booster-font-weight-semibold` (and `-heading`, the same value),
`-medium` (500) and the default 400. Bare `h2` to `h6` elements inside
`.ran-booster-admin` take their size from this scale, so unclassed headings no
longer fall back to WordPress's 1.3em. Package names are 13px/600 and their
Deployment activity disclosure header is 13px/500, so identity stays the scan
anchor of its row; `test_package_row_disclosure_header_never_outranks_the_package_name`
asserts that relationship through the tokens. Icon glyph sizes and the dialog
close icon are the only raw-size exceptions, plus the notice compatibility
sheet, which loads only where the design-system tokens are absent.

### Header rhythm

Every standard header in a Card or disclosure takes its inset and block padding
from four tokens in `assets/ran-booster/00-foundations.css`, so equivalent
headers line up in mixed compositions and no page compensates for another.

| Role                                                                                                                                                                                 | Inline inset                                                        | Block padding                                                                                                          | Type              |
| ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------- | ----------------- |
| Section header: Card title (`.ran-booster-settings-section__header`)                                                                                                                 | `--ran-booster-header-inset-inline` (24px; 16px at 480px and below) | 24px above, 14px below the title, then a rule                                                                          | 15/600, `h2`/`h3` |
| Section trigger: prominent disclosure (Update source, Danger zone, Overview attention, Settings cards, Installation entries)                                                         | `--ran-booster-header-inset-inline`                                 | `--ran-booster-header-trigger-inset-block` (18px) around a 24px line (16px on Settings cards and Installation entries) | 15/600            |
| Nested panel header: a prominent disclosure inside another                                                                                                                           | `--ran-booster-panel-header-inset-inline` (18px)                    | `--ran-booster-panel-header-inset-block` (16px)                                                                        | 13/600, `h3`/`h4` |
| Compact disclosure trigger (Documentation, Release readiness, Release track, Branch readiness, Switch disclosures & disabled working-copy triggers, webhook setup, release workflow) | 16px                                                                | 8px                                                                                                                    | 13/500            |

- **Disclosure primitive (`RAN\Admin\Component\AdminDisclosure`, `RAN/Admin/Component/AdminDisclosure.php`):**
  Interactive `@wordpress/ui` `CollapsibleCard` disclosures, structured disclosure cards (`.ran-booster-disclosure-card`), non-collapsible static header cards (`AdminDisclosure::static_card()`), and permanently disabled working-copy switch triggers (`AdminDisclosure::disabled_trigger()`, rendering `<h3|h4><button disabled>`) share one-way static entrypoints without caller-mode flags. Every interactive disclosure emits explicit `data-ran-booster-ui-disclosure-density="compact|prominent"`, attaches caller styling classes to the outer host so styles survive `details.replaceWith(mount)`, and when a heading level is declared emits `<span data-ran-booster-ui-disclosure-heading="h3|h4" role="heading" aria-level="3|4">` (with optional `id` directly on that span, never `.ran-booster-section__title`). On mount, `assets/ran-booster-cards.js` hoists `heading.id` onto the real `CollapsibleCard.Header` heading while stripping `id` from the moved inner `<span>` (and restoring it on unmount or error recovery), preventing dangling `aria-labelledby` targets and `duplicate-id-aria` violations in both JS and no-JS modes. Dynamically unlockable `repository_changed_blocked` switch disclosures keep `[data-ran-booster-ui-disclosure]` + `data-ran-booster-disclosure-disabled="true"` (with CSS blocking no-JS pointer toggle and panel reveal) so live JS unlocking preserves the panel DOM. Documentation exclusive accordions, borderless `.ran-booster-usage-disclosure` inline `<details>`, `.hide-if-js` dialog fallbacks, and `Popover` remain separate.
- **Switch-row primitive (`RAN\Admin\Component\SwitchRow`, `RAN/Admin/Component/SwitchRow.php`):**
  General Settings (`general-preference`) and package Release track (`release-channel`) toggles share `SwitchRow::markup()` / `SwitchRow::print()`, scoped strictly to `<label class="ran-booster-settings__switch-label">` plus `<div class="ran-booster-settings__switch-row">` (`[data-ran-booster-ui-switch]` with a single `<span>` fallback wrapper and paired `StatusBadge` rendering `Active` with `stable` intent or `Inactive` with `draft` intent). Callers retain `<fieldset>`, `<legend>`, hidden `0` inputs, help text, and submit buttons, and can pass distinct `checked` vs. `badge_checked`, `form_id`, and `input_attributes`. Because every switch uses a single `<label for>` and a `<span>` fallback, `assets/ran-booster-cards.js` enforces `SPAN`-only fallbacks, `assets/ran-booster/00-foundations.css` pins `--wpds-color-background-interactive-brand-strong` to WPDS default blue (`#3858e9`) on `[data-ran-booster-ui-switch]` hosts across admin colour schemes, and `assets/ran-booster/65-package-settings.css` scales all `[data-ran-booster-ui-switch]` tracks to `24px` (`--wpds-dimension-size-2xs`) at `<= 782px` for uniform WCAG 2.2 AA SC 2.5.8 sizing.
- **Package readiness list primitive (`RAN\Admin\Component\ReadinessList`, `RAN/Admin/Component/ReadinessList.php`):**
  All seven 3-column package readiness checklists (`views/packages/branch-readiness.php` and `RAN/Admin/ReleaseManagement/ReleaseManagementDisplay.php`) share `ReadinessList::markup()` / `print()` / `items_markup()`, rendering `<span class="ran-booster-readiness-item__message">` (replacing positional `> span:last-child` styling), supporting plain `{state, label, message, fix_url, fix_label}` and pre-escaped `message_html` / `value_id` rows, and naming each list consistently with `aria-label`. Provider Push-to-Deploy's 4-column variant (`views/provider/overview.php`) stays separate on shared CSS.
- A section trigger is as tall as a section header (60px against 60.5px for the
  title block) without a fixed height, so a chevron, a status badge or a wrapped
  label grows the header instead of being clipped. Its open-state divider is a
  shadow, so opening adds no height.
- The Card title block and the body below it share the section inset, so a Card
  header, its fields, a footer band and a section trigger above or below it share
  one text edge. The Updates footer band bleeds through the same token.
- A prominent disclosure inside another prominent disclosure is a nested panel:
  its trigger takes the panel pair and sub-heading type, so it sits beside the
  Release readiness panel header with the same inset and nearly the same height
  (56px against 57px, which holds the Not ready badge).
- A prominent disclosure's body takes the same inline inset as its trigger (the
  panel inset when nested), so header text, fields and a footer band share one
  text edge, closed and open. A compact disclosure inside keeps its own 16px body.
- Installation entries and Settings Cards keep 16px block padding because their
  headers carry a strapline or warning row, and they are never composed with
  section Cards. They take the shared inline inset, and their warning row follows
  it.
- Provider and Repository Cards take the same inset: provider sections, Card
  content, repository-page sections and the receiver strip all read
  `--ran-booster-header-inset-inline`, so every Card on a provider page shares one
  text edge at every width with no separate 782px step; provider notices
  (`.ran-booster-provider__notice`) sit flush with `margin-inline: 0`. Table
  pagination bars (`.ran-booster-provider-table-navigation`, shared by provider
  tables and Activity) are a separate band and keep 20px inline padding, stepping
  to 18px at 782px and below.
- The native `<details>` fallback measures the same as the mounted header,
  including a nested trigger's 13px title.
- The compact profile keeps its slim padding and 13/500 type: Documentation
  disclosures never take the section padding or a minimum height.
- A sub-heading inside a section is 13/600 through the bare `h4`-`h6` rule (for
  example the inline Branch readiness `h4` in Switch to branch) or a nested
  prominent disclosure trigger, in the mounted and native fallback states alike.
  Compact disclosures (Release readiness, Release track, and the Branch
  readiness disclosure) take the compact trigger typography (`13/500`, `8px 16px`
  padding) in both mounted and native `<details>` fallback states. A section
  title (Repository configuration, Update source, Updates) is 15/600 as an `h2`
  or `h3`, and the Webhook secrets and Managed repositories section titles in
  `views/provider/overview.php` intentionally use `h4.ran-booster-section__title`
  at 15/600 so they keep card section-title scale within the provider overview
  outline.
- A page does not set its own header inset or block padding: stylesheets read
  the four tokens in `assets/ran-booster/00-foundations.css` rather than giving
  a header, body, entry row, trigger or summary its own inline padding, outside
  the page frame, the modal dialog header, the compact disclosure and
  Documentation baselines, and table pagination bars.

### Corner radius

Every corner comes from a token in `assets/ran-booster/00-foundations.css`, and
every framed surface takes its radius from the `surface-radius` block in
`assets/ran-booster/25-admin-primitives.css`, not from its own rule.

| Role                                         | Token                          | Value |
| -------------------------------------------- | ------------------------------ | ----- |
| Card, top-level frame, disclosure, dialog    | `--ran-booster-radius-card`    | 8px   |
| Frame nested inside a Card or disclosure     | `--ran-booster-radius-inset`   | 4px   |
| Control, selectable choice tile, inline code | `--ran-booster-radius-control` | 2px   |
| Status dot, radio mark                       | `--ran-booster-radius-circle`  | 50%   |
| Switch track                                 | `--ran-booster-radius-pill`    | 999px |

- The card and inset values are the WordPress design-system `lg` and `md`
  radii. A nested frame takes the smaller inset radius so its corners sit
  inside the outer Card's curve.
- Badges and notices are drawn by the public Badge and Notice CSS (8px); Booster
  does not restate their radius. Buttons keep their own button rules.
- A native `.ran-booster-disclosure` fallback takes the Card radius, so a
  disclosure looks the same before and after the public Disclosure mounts and
  without JavaScript.
- A choice tile (`.ran-booster-source-choice`, the repository picker modes and
  the Transporter Export/Import modes) is a control and takes the control radius.
- `--ran-booster-radius-surface` (3px) has been removed; framed surfaces take
  `--ran-booster-radius-card` or `--ran-booster-radius-inset`.
- `test_every_framed_surface_takes_its_radius_from_the_shared_block` fails on a
  full border outside the shared block, and
  `test_every_radius_value_comes_from_a_shared_token` fails on a raw length or
  retired radius token. The exceptions are the admin shell sheet, which keeps
  its own fallbacks, and the status dot.

### Buttons

A server-rendered button on a Booster screen is the public Button drawn as
static markup with its own CSS from `ran-booster-wp-ui-static.css`, never
WordPress core's `.button`. Markup takes its classes from
`RAN\Admin\Component\ButtonClasses`, so the composition cannot drift:

```php
<button type="submit" class="<?php echo esc_attr( ButtonClasses::primary() ); ?>">…</button>
<a class="<?php echo esc_attr( ButtonClasses::secondary( false, true ) ); ?>" href="…">…</a>
```

- `primary()` is brand solid, for the one main action of a form or panel;
  `secondary()` is brand outline, for every other action. A control that sits
  with native form controls uses `for( 'neutral', 'outline' )`. This includes
  provider table pagination and page-size Apply, bulk-action Apply, and the
  collection toolbar Search and Filter buttons on Credentials, Webhook secrets,
  Plugins, Themes and Activity.
  `for( $tone, $variant )` takes `brand`, `neutral` or `danger` and `solid`,
  `outline` or `minimal`.
- The brand tone is the user's admin colour; see "Brand seam" below.
- The default is the library's 40px, the height of WordPress 7.1's own buttons.
  Previous and Next use this height to match the provider table's Rows select.
  Pass `$compact` (32px) for controls such as bulk-action Apply that sit beside
  32px controls. At 782px and below a compact Button grows to 40px, as wp-admin
  grows the controls beside it.
- Pass `$anchor` for an `a`. It takes the library's anchor reset instead of the
  button reset, and `10-buttons.css` gives it the Button's colour, corners and
  box-sizing, which wp-admin's unlayered link rules would otherwise take over.
  A disabled anchor sets `aria-disabled="true"`.
- The element must not also carry `button`, `button-primary`,
  `button-secondary` or `button-delete`. Core's rules are unlayered and win
  every property they set over the layered Button.
- `danger` is Booster's own tone: `ran-booster-button--danger` in
  `10-buttons.css` sets only the Button's colour custom properties, on brand
  solid (destructive confirmations) or neutral outline (the arming step). It
  takes the design system's interactive error colours, so the solid label
  keeps 4.5:1 contrast at rest and when active; disabled, it draws as the
  shared disabled Button.
- Native `disabled`, `aria-disabled="true"` and a disabled fieldset all draw the
  disabled Button; the stylesheet bridges them to the library's `data-disabled`.
  A disabled or unavailable button of every tone and variant, including one
  disabled while busy, draws as a pale-grey `--ran-booster-surface-subtle` fill
  with a 1px `--ran-booster-control-border` stroke (3:1 or more against white
  and the grey surface), muted text at 4.5:1 or more on the fill, no opacity
  and no hover change. Where the button receives pointer events its cursor is
  `not-allowed`; a busy form keeps its progress cursor.
- The Button sets `display` inside the layer, so `10-buttons.css` restores
  `[hidden]`, and keeps a Button at its label's width in flex rows.
- Busy update buttons keep their hooks (`button-update-package`,
  `ran-booster-enhanced-mutation__submitter--busy`,
  `ran-booster-portability__progress-button`, `ran-booster-update-is-active`):
  the stripes are Booster's, not the library's loading spinner.
- `test_converted_markup_draws_buttons_with_the_static_button_and_never_core_classes`
  scans every view, PHP class and admin script and fails on a core button class.
  Its allowlists name what stays native and why: the generated Shell header
  actions, the icon-only copy controls and password tools, the segmented
  release track options, and the no-JS fallback for the mounted Skip onboarding
  button. `button-link` is Link, not Button, and is out of scope.

#### Brand seam

WordPress's `wp-theme` sheet (and Booster's bundled copy of it before 7.1)
fixes the design system's brand tokens at the modern scheme's blue for every
admin colour scheme. Booster therefore bridges the brand tokens inside its own
roots only: `.ran-booster-admin` and every body-mounted Booster portal, which
renders outside it: `.ran-booster-repository-picker-portal` (the repository
picker) and `.ran-booster-ui-dialog-portal` (the shared dialog, which holds the
Extensions details and its actions). Any new body-mounted Booster root must be
added to the bridge rule; an asset test finds each `*-portal` class set in the
scripts and fails when one is missing. The bridge is one rule in
`00-foundations.css`; nothing is set on `:root`, `html` or `body`, so unrelated
admin screens and the vendored Admin Shell keep their own colours.

It maps ten `--wpds-color-*` brand tokens (stroke, text, solid fill and focus
ring, with their pressed variants) to five overridable Booster tokens whose
unset defaults are the WordPress admin colour (`--wp-admin-theme-color` and its
`-darker-10` and `-darker-20` steps, which every admin scheme defines):

| Booster token                         | Drives                                | Default                  |
| ------------------------------------- | ------------------------------------- | ------------------------ |
| `--ran-booster-brand-action`          | stroke, text, solid fill, focus ring  | admin colour             |
| `--ran-booster-brand-action-active`   | pressed solid fill and outline stroke | admin colour, darker 10  |
| `--ran-booster-brand-action-deep`     | pressed text                          | admin colour, darker 20  |
| `--ran-booster-brand-action-contrast` | text on the solid fill                | `#fff`                   |
| `--ran-booster-brand-action-tint`     | pressed outline fill                  | 10% of the base on white |

`--ran-booster-brand` (the navy identity colour used by onboarding) is a
different token and is not part of the seam. Disabled and neutral tokens are
not bridged. Checked `@wordpress/ui` `Switch` hosts
(`.ran-booster-admin [data-ran-booster-ui-switch]`) restore
`--wpds-color-background-interactive-brand-strong` to WPDS default blue
(`--ran-booster-switch-checked-bg`, `#3858e9`) right beside the bridge rule in
`00-foundations.css`, keeping checked switches consistent across admin colour
schemes while Buttons and focus rings continue following the admin-accent
bridge. To brand Booster, set these tokens on `:root` or on the roots above;
do not set `--wpds-color-*` brand tokens in any other Booster stylesheet (an
asset test enforces this). Status colours stay separate from brand colours.

#### Action placement

Where an action group sits follows the surface it finishes. All positions use
logical properties (`justify-content: flex-start`, `margin-inline-*`,
`text-align: start`), so the layout mirrors in right-to-left languages. This
matches the WordPress admin form convention of the primary submit button under
the form at the start edge, keeps actions on the reading path under the content
they apply to, and keeps Save and Apply in one predictable place.

1. Actions that finish a page, form or Card are start-aligned and sit below the
   content they apply to. Where the surface is a Card, the actions live in a
   full-width footer band: a divider above, 16px of block padding, the Card's
   inline inset, and no bottom padding on the content area, so the band ends
   flush with the Card's bottom edge. The primary action comes first, then the
   secondary actions, 12px apart. Actions that belong to a disclosure are that
   disclosure's footer band: the last child of its body, using the body's 16px
   inset and ending flush with the disclosure border, so they open and close
   with it.
2. A heading-row action sits at the end of the heading row, vertically centred
   on the heading block (title and description together) and aligned to the
   content column's end edge. Where the row holds only a title, as on Managed
   Plugins and Themes, the block is the title row. At 782px and below it stacks
   under the title, start-aligned.
3. Dialog and modal footers keep end-aligned actions, as the WordPress Modal and
   platform dialogs do. This is the only end-aligned page-level exception.
4. Table row actions stay in the table's Actions column at the end of the row.
   Toolbar controls (filters, search, bulk actions, item count and pager)
   follow the collection frame contract, not this rule.
5. A button never stretches to fill its action group on wide screens. At 782px
   and below a group may stack and its buttons may fill the width.
6. A danger action (Delete capture, Remove webhook) comes last in the
   start-aligned row, in its danger outline style.
7. A single-field Card whose Save sits beside its field (Public repository
   lookup) has no band: an action that belongs to a field stays beside it.
8. State-dependent actions stay outside the band standard: Settings Secure
   credential storage setup, adopt and reset, and the Activity remediation
   forms. The Extensions card Activate stays beside the description, the
   WordPress plugin-card pattern.
9. Onboarding step actions stay in their step: they are navigation links to
   other screens, not a form that finishes the Card, and a band would add
   visual weight to a guidance list.
10. Release workflow forms (Assess, Open draft pull request, Check pull request
    outcome) stay in their disclosure body: each button belongs to the
    credential field in its own form, several forms can show at once, and there
    is no single primary action to finish the disclosure.
11. Readiness footer band (`.ran-booster-readiness-actions`): sits at the
    bottom of both Branch readiness and Release readiness disclosures with the
    primary check action (`Check now`) and site-formatted `Checked <time>`
    metadata (`.ran-booster-readiness-actions__meta`) at the start, plus a
    dedicated end-aligned slot (`.ran-booster-readiness-actions__end`,
    `margin-inline-start: auto`, hidden when empty) for secondary panel-level
    controls such as `Manage webhooks` on Branch readiness and the release
    setup guide trigger on Release readiness (#965, #1521). `Check now`
    combines readiness checking with conditional read-only repository identity
    confirmation, skipping auth, rate-limit, unreachable, and 404 failures, and
    replays from a 1-hour transient without adding persistent options. On Branch
    packages, `Check now` runs identity confirmation when `repository_changed`
    or a local `repository_identity_conflict` applies, and persisted
    `repository_changed` evidence continues to disable `Reinstall` and `Use
releases` across reloads with `aria-describedby` pointing at the live
    confirm notice, live check error, or Saved repository row. On Releases
    packages, `Check now` runs identity confirmation when a local
    `repository_identity_conflict` applies after a successful check, and a live
    `different` confirmation disables `Review release`, `Update to %s`, and
    `Switch to branch` with `aria-describedby` pointing at that rendered
    notice. Single-package Releases identity mismatch
    (`repository_identity_changed`, `#1705`) is handled across two separate
    paths: (1) on check completion, when the release updater emits
    `repository_identity_changed`, `ManagedReleaseTargetRegistrar` records it in
    Activity and `last_check`, `NativeReleaseTrackingFacade` surfaces it on
    refresh (including qualifying a matching `release_list_failed` /
    `candidate_inspection_failed` report from that observation), `SupportReport`
    preserves it in `last_check_code`, and
    `PackageStatusProjection::release_readiness()` projects it as a Gate 1
    (`repository_access`) error (`0 of 8 ready`, `"The live repository no
longer matches the saved repository identity."`); and (2) during release
    inspection, when the provider returns a typed `repository_identity_changed`
    failure, `NativeReleaseTrackingFacade` returns it in the inspection
    response so **Review release** displays the exact identity-mismatch
    explanation without persisting a new last-check record. The bundled
    `rocketsarenostalgic/wp-release-updater` and
    `rocketsarenostalgic/booster-github` stack emits
    `repository_identity_changed` live. Mutating-action disabling on
    Releases continues to follow a live `different` confirmation. `Check now`,
    `Save`, and `Stop managing` stay enabled throughout.
12. Push-to-Deploy card footer band
    (`.ran-booster-card-footer.ran-booster-repository-webhook-management__actions`):
    sits at the bottom of the Repository page's **Push-to-Deploy** card with
    start-aligned lifecycle actions (`Set up`, `Validate`, `Remove`, with
    `Remove` last in danger outline style) and an end-aligned static secondary
    **Manual setup** button (`.ran-booster-repository-webhook-management__actions-end`,
    `margin-inline-start: auto`) opening the shared Manual setup dialog. This
    is an explicit action-placement exception separating automated remote
    lifecycle actions from the manual setup trigger. When the site cannot
    receive webhooks (`WebhookReadiness` reports any site reason), all four
    buttons are disabled and reference the card's single site info notice via
    `aria-describedby` (#1418).

13. Update source card footer band
    (`.ran-booster-card-footer.ran-booster-update-source__footer`): sits at the
    bottom of the package edit **Update source** card and holds commit actions
    only (#894, #1428). On Releases packages it fires
    `ran_booster_admin_update_source_actions` to render start-aligned
    `Review <version>` (primary only when the selected release is newer than
    installed; secondary for a reinstall or older release; disabled with a
    reason and never hidden when unavailable, empty, or without JavaScript,
    alongside `Update to %s` while WordPress holds a native offer) and an
    end-aligned `Open WordPress updates` link
    (`.ran-booster-card-footer > .ran-booster-update-source__footer-end`,
    `margin-inline-start: auto`).
    On Branch packages it renders `Reinstall` (preserving its `AlertDialog`
    confirmation and no-JS direct submit). `Check now` remains in the readiness
    disclosure footer band rather than this card footer.

| Surface                | Screen                                                                                                                                | Placement                                                                                                                                                                            |
| ---------------------- | ------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Card footer            | Edit plugin and theme, Save plugin settings, Activate (when inactive) and Install another                                             | Start, primary first                                                                                                                                                                 |
| Card footer band       | Edit plugin and theme, Update source (`Review <version>` and end-aligned `Open WordPress updates` on Releases; `Reinstall` on Branch) | Start, commit actions only, with end-aligned `Open WordPress updates` link on Releases                                                                                               |
| Card footer band       | Settings, History Save changes                                                                                                        | Start, in the footer band                                                                                                                                                            |
| Card footer band       | Transporter Open and Create                                                                                                           | Start, in the footer band                                                                                                                                                            |
| Card footer band       | Install plugin and theme, Package operation                                                                                           | Start, primary first; shown only for a Branch source                                                                                                                                 |
| Card footer band       | Troubleshooting Logging capture actions                                                                                               | Start, Delete capture last                                                                                                                                                           |
| Card footer band       | Troubleshooting Diagnostics and Diagnostic report                                                                                     | Start, primary first                                                                                                                                                                 |
| Card footer band       | Repository Push-to-Deploy (`Set up`, `Validate`, `Remove`, end-aligned `Manual setup`)                                                | Start (`Remove` last), with end-aligned static secondary `Manual setup` exception                                                                                                    |
| Disclosure footer band | Edit plugin and theme, Branch readiness and Release readiness (`Check now`, `Checked <time>`, end slot)                               | Start, primary first, with end-aligned secondary control/reference slot (`Manage webhooks` on Branch readiness; `Release setup guide` dialog trigger exception on Release readiness) |
| Disclosure footer band | Edit plugin and theme, Switch to releases panel (`Use releases`, `Cancel`, end slot)                                                  | Start (`Use releases` primary, `Cancel` outline neutral), with end-aligned secondary `Release setup guide` dialog trigger exception                                                  |
| Heading row            | Managed Plugins and Themes, Install another                                                                                           | End of the heading row                                                                                                                                                               |
| Heading row            | Overview, Return to onboarding                                                                                                        | End of the heading row                                                                                                                                                               |
| Dialog                 | Add credential, Add webhook secret, Delete confirmation                                                                               | End, the exception                                                                                                                                                                   |
| Table row              | Managed packages and provider credentials                                                                                             | Actions column, end of row                                                                                                                                                           |

Exceptions are deliberate and small: dialogs end-align their actions, row
actions stay in the Actions column, and the secondary `Release setup guide`
dialog trigger sits end-aligned in two explicit slots — the Release readiness
footer band (`.ran-booster-readiness-actions__end`) on Releases packages and
the Switch to releases panel `Cancel` row (`.ran-booster-switch-panel__footer-end`)
on Branch packages, retiring the standalone workflow disclosure below Release
track. A new screen that needs another exception changes this section first.

#### Inline Switch to releases and Switch to branch disclosures

On **Branch-managed** package edit screens, the `Branch | Releases` tab bar,
the old `.ran-booster-source-switch-bar` row, and the old standalone
Switch-to-Releases modal dialog are retired (#894 slice 3, #1476). Step 1
readiness checking and release selection live in an inline compact
`CollapsibleCard` disclosure
(`data-ran-booster-ui-disclosure="package-switch-to-releases"`) placed first in
the Branch Update source stack, directly above **Branch readiness** (fixed
order: **Switch to releases** → **Branch readiness** → **Branch deployment
settings** → Update source footer with `Reinstall`), while the final switch
confirmation opens in the shared `@wordpress/ui` `Dialog` (`#1656` / `#1652`):

- **Kept check store (#1476):** `SwitchToReleasesCheckStore` stores the last
  8-gate switch-to-releases readiness check per Branch package in a bounded,
  non-autoloaded option (`ran_booster_switch_to_releases_check`, max 200
  records): the 8 ordered gates from `PackageStatusProjection::release_readiness( 'switch_panel', ... )`
  (preserving unreached gates that name the gate they wait on — never passed or
  failed), the count (`n of 8 ready`), the checked release tag/version, the
  track (`stable` or `prerelease`), and `checked_at`. Warnings are never stored,
  counted or rendered in the switch panel, and package list rows show no
  release readiness. Stored records invalidate via target/profile fingerprints
  when repository, subfolder, credential, credential generation or source
  changes, and are explicitly cleared on source switch, package removal
  (`PackageRemovalService`) and plugin uninstall (`LocalDataRemover`).
- **Closed heading summary:** Before the first check (or after invalidation),
  the closed heading shows `Switch to releases` alone with no count. After a
  valid check, it shows the kept count and site-formatted date via `wp_date()`,
  for example `7 of 8 ready · checked Dec 2, 2026`.
- **Opening the panel & Step 1 (check and release selection):** Opening with no
  valid kept result runs the switch-to-releases readiness check automatically
  via HTMX (`admin_post_ran_booster_release_switch_check`, swapping
  `#ran-booster-switch-to-releases-panel` plus the OOB
  `#ran-booster-switch-to-releases-status` meta, or via plain `Check` form
  submit without JavaScript). Opening with a valid kept result renders the kept
  readiness gates immediately with zero readiness-check requests alongside a
  `Recheck` button respecting the per-package cooldown. Step 1 includes the
  `"Include preview releases"` toggle with its inline `On`/`Off` `StatusBadge`
  pill aligned below the heading (`#1638` / `#1637`, `#1699`). With JavaScript
  (`hide-if-no-js`), Step 1 also renders a native **Release** `<select>`
  (`#ran-booster-switch-release-select`, `#1663` / `#1658`) directly in the PHP
  HTMX fragment — populated on first open of a kept check via a lightweight
  `kept_only=1` request on `admin_post_ran_booster_release_switch_check`
  (without re-running the readiness probe), whenever `"Include preview
releases"` toggles (which locks `Use releases`, marks readiness stale, clears
  any prior release choice, and reruns the HTMX check), and on `Recheck` (which
  forwards same-track `selected_release_id`). Failed HTMX requests (`400`/`403`/
  `409`/`500`, network/timeout/swap errors, or unexpected `200` payloads) leave
  the panel intact (`HX-Reswap: none` / cancelled swap) and display a visible
  localized inline `role="alert"` error. The select filters to single-ZIP
  candidates with a valid SHA-256 on the selected track and preselects the
  release matching the installed version (`version_relationship === 'same'`)
  when present (`#1670` / `#1661`), falling back to the latest eligible release
  (`latest_eligible === true`) or first listed release while keeping an existing
  same-channel choice across refreshes; without JavaScript, the `<select>` is
  hidden and `Use releases` evaluates the latest eligible release. The panel
  footer band places `Use releases` (primary) and `Cancel` (`outline` neutral)
  at the start and the secondary `Release setup guide` dialog button at the end
  (`.ran-booster-switch-panel__footer-end`, with a native `<details>` fallback
  when JavaScript is off).
- **Step 2 (modal confirmation with checkbox gate; inline no-JS fallback):**
  With JavaScript, submitting `Use releases` posts an HTMX fragment request to
  `admin-post.php` (`admin_post_ran_booster_release_switch_preflight`, passing
  the chosen `release_id`, `release_tag`, and `is_latest_eligible` when
  selected) and opens the PHP-rendered `"Switch to releases?"` fragment inside
  the shared `@wordpress/ui` `Dialog` (`window.ranBoosterOpenDialog`,
  `size: 'medium'`, `disablePointerDismissal: true`, non-closable while
  submitting). The server-rendered dialog shows installed-to-release
  versions (selected release or latest eligible release), `What changes`, any
  skipped-release fallback or same-version / downgrade notice, a required
  consent checkbox (`data-ran-booster-switch-consent`) that keeps the primary
  confirm button disabled until checked (enforcing `confirm_older_release`
  server-side on downgrades), any optional matching release target with its own
  consent checkbox and button when switching to latest, and a standard
  end-aligned dialog footer (`[Cancel] [Confirm]`). Failed HTMX preflight
  requests (`400`/`403`/`409`) fail closed with empty responses (`HX-Reswap:
none`). Without JavaScript (or if the shared dialog runtime fails to open
  after selecting a release), submitting `Use releases` falls back to the
  server-rendered inline Step 2 confirmation inside
  `[data-ran-booster-switch-releases-step="confirm"]`, which recomputes the
  latest eligible release (plus any matching-release target) and still requires
  checking the native `required` consent checkbox before submitting, alongside
  `Cancel`.
- **Open-panel locking & changed-repository disabling:** While **Switch to
  releases** is open, Branch's Update source footer `Reinstall` button and
  **Branch readiness** `Check now` stay visible and disabled
  (`"Close Switch to releases to use this action."`); closing or clicking
  `Cancel` restores their pre-open state (and `htmx:beforeHistorySave` /
  `htmx:historyRestore` release temporary locks before snapshotting). When the
  Branch package is in the changed-repository state, the `Switch to releases`
  disclosure trigger carries `aria-disabled="true"`, cannot open, and points
  `aria-describedby` at the repository-changed notice ID.
- **Direct branch-to-branch switching:** On Branch-managed
  package edit screens (`views/packages/fields/branch.php`), changing the
  tracked branch (directly or through the inline **List branches** picker when
  `RepositoryBranchLister` is available) reveals inline `Switch branch` and
  `Cancel` actions. With JavaScript, submitting `Switch branch` posts an HTMX
  fragment request (`HX-Request: true` on `ran_booster_branch_switch_preflight`)
  that verifies the target branch and returns a PHP-rendered `"Switch branch?"`
  confirmation fragment for the shared `@wordpress/ui` `Dialog`
  (`window.ranBoosterOpenDialog`, `disablePointerDismissal: true`,
  non-closable while submitting, failing closed if the dialog cannot open or on
  `403`/`409`) gated by the required consent checkbox
  (`data-ran-booster-switch-consent`). Without JavaScript, submitting `Switch
branch` renders an inline confirmation region inside
  `views/packages/fields/branch.php` with the same summary, native `required`
  consent checkbox, `Switch branch` submit, and `Cancel`.

On **Releases-managed** package edit screens, the `Branch | Releases` tab bar
and old standalone Return-to-Branch modal dialog are removed (#894). Step 1
branch selection and Step 2 inline **Branch readiness** live in an inline
compact `CollapsibleCard` disclosure
(`data-ran-booster-ui-disclosure="package-switch-to-branch"`) placed first in
the Update source stack, directly above **Release readiness** (fixed order:
**Switch to branch** → **Release readiness** → **Release track** → Update
source footer), while the final confirmation opens in the shared
`@wordpress/ui` `Dialog` (`#1656` / `#1652`):

- **Step 1 (choose):** `Target branch` input (blank resolves the repository's
  default branch), **Look up** button posting an HTMX fragment request to
  `admin_post_ran_booster_branch_return_lookup` with inline status/error
  feedback, an optional **List branches** button posting to
  `admin_post_ran_booster_branch_return_list` to render the inline filterable
  branch picker (`.ran-booster-branch-picker`, with native POST fallback) when
  the provider implements `RepositoryBranchLister`, and a start-aligned panel
  footer band with **Check branch** (primary) and **Cancel** (`outline` neutral).
- **Step 2 (inline Branch readiness + modal confirmation with checkbox gate; inline no-JS fallback):**
  With JavaScript, submitting **Check branch** posts an HTMX fragment request to
  `admin_post_ran_booster_branch_return_preflight` and replaces Step 1 inline
  with the PHP-rendered **Branch readiness** list (`Branch`, `Package build`,
  and the retained webhook readiness rows injected from
  `<template data-ran-booster-return-webhook-readiness>` — `Webhook secret`,
  `Webhook receiver`, `"Pushes are ignored while Releases is active."`, `Manage
webhooks`) plus a footer band with **Use branch** (primary), **Choose another
  branch**, and **Cancel** (`outline` neutral). Clicking **Use branch** clones
  the PHP-rendered `<template data-ran-booster-return-dialog-template>` into the
  shared `@wordpress/ui` `Dialog` (`window.ranBoosterOpenDialog`,
  `size: 'medium'`, `disablePointerDismissal: true`, non-closable while
  submitting), showing the installed-to-branch version and commit line,
  `What changes` (including `"New releases are no longer offered as updates on
this site."`), the webhook/downgrade notice, the required consent checkbox
  (`data-ran-booster-switch-consent`, keeping the primary confirm button
  disabled until checked and enforcing `confirm_older_branch` server-side on
  downgrades), and an end-aligned dialog footer (`[Cancel] [Switch and
update/reinstall/downgrade to %s]`). Without JavaScript (or if the shared
  dialog runtime is unavailable), Step 2 renders the full confirmation inline
  inside `[data-ran-booster-return-step="confirm"]` beneath the **Branch
  readiness** rows with the same summary, notice, native `required` consent
  checkbox, primary switch submit button, **Choose another branch**, and
  **Cancel**.
- **Managed release browser & prospective create/connect HTMX fragments:** The
  Managed Release Browser (`admin_post_ran_booster_managed_release_list`,
  `admin_post_ran_booster_managed_release_inspect`) and Create/Connect
  prospective release flows (`admin_post_ran_booster_release_list_candidates`,
  `admin_post_ran_booster_release_inspect`) serve PHP-rendered HTMX fragments
  via `AdminHttpTransport::send_htmx_fragment()` with fail-closed `400`/`403`/
  `409` empty responses (`HX-Reswap: none`) and retire the legacy `wp_ajax_*`
  JSON builders while preserving 100% no-JS PRG fallbacks.
- **Open-panel disabling:** while **Switch to branch** is open, the Update
  source footer actions (`Review <version>`, `Update to %s`) and **Release
  readiness** `Check now` stay visible and disabled with a reason tooltip
  (`"Close Switch to branch to use this action."`). Clicking **Cancel** or
  collapsing the disclosure immediately restores each control's pre-open
  availability without falsely enabling controls already disabled for another
  reason.
- **Release setup guide dialog:** On Releases packages, **Release readiness**
  renders the secondary `Release setup guide` button right-aligned in its
  footer band (`.ran-booster-readiness-actions__end`) opening the shared
  `@wordpress/ui` `Dialog` (`window.ranBoosterOpenDialog`) with the GitHub
  Actions workflow snippet and copy controls (falling back to native
  `<details>` without JavaScript).

### Off-site links

Text links in administration screens that leave the WordPress site open in a new
tab (`target="_blank" rel="noopener noreferrer"`) and end with the shared
`RAN\Admin\Component\ExternalLinkMarker` (a decorative `↗` arrow followed by the
screen-reader hint ` (opens in a new tab)`). Internal `wp-admin` links stay in
the same tab without a marker, and anchors styled as Buttons are commands rather
than text links and carry no marker.

The shared sentence helper `WebhookDisplayModel::link_sentence()` applies
`target="_blank" rel="noopener noreferrer"` and `ExternalLinkMarker::markup()`
automatically whenever its resolved URL leaves the site's administration origin
(or when explicitly marked external), while keeping same-site `wp-admin` links
unmarked in the same tab.

## Add-on generation and service delivery

An administration add-on must check the exact Add-on API generation before
attaching its callbacks:

```php
if ( ! defined( 'RAN_BOOSTER_ADDON_API_VERSION' )
	|| 18 !== RAN_BOOSTER_ADDON_API_VERSION ) {
	return;
}
```

Add-on API 18 publishes only the named service documented for its surviving
ready action. Core does not deliver an add-on logging facade, generic resolver
or container.
Provider API 17 remains a separate contract. Provider add-ons must continue to
perform the exact checks described in the
[Provider extension contract](provider-extension-contract.md).

Core fires the portability service-ready action once on `plugins_loaded` at
priority 100, after provider registration and before it resolves the dashboard
and request dispatcher:

```php
do_action(
	'ran_booster_portability_ready',
	$portability
);
```

The argument is a `\RAN\AddOn\Portability\PortabilityFacade`. This is a
request-local delivery point for one exact, already-public safe facade. It is
not a view hook or service locator. An add-on must attach its listener during
normal plugin loading, retain the supplied facade for the current request only,
and perform no remote work in the ready callback. A late listener is not
replayed. Core catches a failed ready listener and continues without exposing
its exception to the administrator.

Release administration is bundled in Core. Add-on API 18 does not publish a
release-tracking ready action, a prospective-release ready action, or a
prospective-release version marker. Core's fixed release controls call its
internal typed coordinators after resolving the selected provider's
`RepositoryReleaseSupport` capability. A plugin must not treat those internal
coordinators as a public service-delivery API.

Portability API 6 is an independently versioned adoption-only contract for a
trusted source bridge. Its consumer checks exact Portability API 6, not Add-on
API 18. The separate
[Portability API contract](portability-api.md) documents its candidate, nonce,
review, Apply, source-ownership, recovery, and cleanup boundaries.

Core exposes three zero-argument presentation hooks for removable migration
bridges:

- `ran_booster_overview_render_migration_prompt` after the Overview's primary
  setup choices.
- `ran_booster_portability_render_migration_modes` after Transporter's Create
  and Open choices.
- `ran_booster_portability_render_migration_flows` after Transporter's native
  Create and Open flows.

A source bridge renders nothing unless it can verify its exact supported source
evidence. It owns and escapes a bounded prompt plus one matching mode/flow pair;
Core remains source-agnostic and exception-contains each hook independently.
These hooks are not a registry, dashboard tab or whole-view replacement, and
they supply no Core service or data.

Transporter fires both hooks through `do_action()`, so priorities,
`remove_action()` and `add_action()` during dispatch, `doing_action()`,
`did_action()`, `current_filter()` and the `all` hook behave as usual. Core runs
each callback inside its own output buffer and `Throwable` boundary, including
callbacks added during dispatch, and restores the original callables
afterwards. A failing callback loses only its own output, and Core logs the
failure once under the `portability_migration_modes_render` or
`portability_migration_flows_render` step. Core collects or discards any
removable buffer a callback opens and leaves open, even when that buffer's
handler throws. A callback must not close a buffer it did not open: anything it
prints after closing Core's buffer is discarded. A callback must never leave a
non-removable buffer open. Core drops that callback's output from Transporter
pairing, logs `unremovable_buffer`, and clears the stuck buffer when it is
cleanable. PHP forbids unwinding past a non-removable buffer, though, so bytes
printed before the buffer opened, or inside one that is not cleanable, cannot
be suppressed and reach the response when PHP flushes its buffers at exit.
When a callback throws after opening a non-removable buffer, its one
`portability_migration_*_render` failure line records the exception instead of
`unremovable_buffer`, and cleanup still stops at that buffer without a PHP
diagnostic. Core wraps the migration callbacks registered before dispatch. It
also registers a temporary callback at `PHP_INT_MAX` on the `all` hook, which
WordPress runs before any priority of the migration hook. So a migration
callback added, at any priority, by an `all` observer that runs before that
temporary callback is wrapped too. An `all` observer that runs after Core’s
sentinel can add a migration callback. Same-dispatch wrapping then depends on
whether an already-wrapped listener re-scans the hook before WordPress enters
the new callback’s priority.

Each modes callback prints one tile: exactly one element with
`data-portability-mode="<mode>"` and no `.ran-booster-portability__flow`
element. Each flows callback prints one flow: exactly one
`.ran-booster-portability__flow` element with
`id="ran-booster-portability-<mode>"` and no `data-portability-mode` element.
A mode matches `\A[a-z0-9][a-z0-9-]{0,63}\z`: it starts with a lowercase
letter or digit, followed by up to 63 lowercase letters, digits or hyphens. The
page script opens the same names from a `#ran-booster-portability-<mode>` link.
Any other `ran-booster-portability-*` ID in either chunk must start with
`ran-booster-portability-<mode>-`, and the flow root ID appears only once. IDs
outside that namespace, such as `ran-booster-wp-pusher-token`, are the add-on's
own. Core reads the markup with `WP_HTML_Tag_Processor` after decoding
entities.

Core owns the IDs on its Transporter page. A mode is reserved when its first
hyphen-separated segment is one that Core's own `ran-booster-portability-*` IDs
start with: `credential`, `credentials`, `export`, `file`, `heading`, `import`,
`mode`, `package`, `password`, `review` or `target`. Core renders a mode only
when exactly one successfully rendered tile and one successfully rendered flow
claim that mode name (the zero-argument hooks do not carry callback ownership
identity). If more than one callback claims a mode on either hook, Core drops
every tile and flow for that mode. Core also drops both pairs when two pairs
print the same `ran-booster-portability-*` ID, for example when mode `alpha`
nests `ran-booster-portability-alpha-heading` and mode `alpha-heading` exists.
Use a mode named for your add-on, such as `wp-pusher`. Every dropped chunk is
logged with an `outcome_code` of `invalid`, `reserved`, `duplicate`,
`unpaired` or `unremovable_buffer`. Core wraps its own Create and Open tiles and the
add-on tiles in separate groups; add-ons print only their own tile. When no
pair survives, Core shows its own link to Extensions in place of the add-on
tiles.

Core's release-management controls obtain each mutation's purpose-specific
nonce action from the internal `NativeReleaseTrackingFacade`. The action is
bound to the operation, package type, exact identifier, adoption identity and
current source revision. The controls create the WordPress nonce, render it only
in the matching form and verify the protected `admin_post_*` or AJAX request
once at the HTTP boundary before invoking the internal service. The internal
service still rechecks the administrator capability, runtime support, package
identity, eligibility and source revision before performing any read or source
transition. Obtaining an action string or rendering a nonce authorizes nothing.

Release tracking uses explicit channels:

```php
$preflight = $release_tracking->preflight(
	$type,
	$identifier,
	$expected_source_revision,
	$channel
);
$release_tracking->enable(
	$type,
	$identifier,
	$expected_source_revision,
	$channel,
	$confirmed_older_release_identity,
	$confirmed_older_release_tag,
	$confirmed_release
);
$release_tracking->change_channel(
	$type,
	$identifier,
	$expected_source_revision,
	$channel
);
```

`preflight()` is the read-only counterpart to enablement's exact verifier. The
HTTP boundary verifies the nonce derived from `nonce_action()` for the package
type, identifier, adoption identity, source revision and channel, and the
internal service rechecks the current administrator capability. It accepts only
an eligible branch-managed plugin or theme at that exact revision, performs no
source transition, cache invalidation or package mutation, and returns `null`
when authorization or binding cannot be proved. A non-null bounded result
reports the existing verifier outcome; it does not authorize later enablement.

The internal Core-owned service is
[`NativeReleaseTrackingFacade`](../RAN/AddOn/ReleaseTracking/NativeReleaseTrackingFacade.php),
whose `preflight()` return type is `?ReleaseTrackingPreflight`, together with
the immutable
[`ReleaseTrackingPreflight`](../RAN/AddOn/ReleaseTracking/ReleaseTrackingPreflight.php)
value object. Its stable result codes are `ready`, `release_unavailable`,
`invalid_release_assets`, `preflight_unavailable`,
`release_version_mismatch`, `release_header_missing`,
`release_header_invalid` and `release_archive_unreadable`. Consumers read only
`code()`, `ready()`, `package_root()`, `latest_version()`, `release_url()`,
`release_tag()`, `package_header_version()` and `reason_code()`. The facade
alone reads `release_identity()`, the provider release identity it offers to
the shared updater; it is not for display. The stable `code()`
remains the workflow category; `reason_code()` is an optional, allowlisted,
display-safe cause for actionable diagnostics and never contains provider
response bodies, URLs, paths, tokens or exception messages. Unknown or unprovable
authorization, package, revision, channel or result binding fails closed as
`null`; it must not be interpreted as a new result code or as permission to
enable release tracking.

`change_channel()` changes future eligibility only. It increments the source
revision, resets Automatic to Manual and invalidates native update state; it
does not install, downgrade or alter package files. `ReleaseTrackingStatus`
exposes the canonical `stable` or `prerelease` channel.

Prospective installation is an optional Core control. Core exposes it only when
one registered provider aggregate supplies the complete release capability set
required by the operation. It does not publish a prospective-release marker or
deliver the internal facade to another plugin.

The internal `NativeProspectiveReleaseFacade` does not carry a separate provider-expectation
argument: inspection returns no `provider_expectation`, the install nonce binds none,
and installation does not refuse with `provider_selection_changed`.

The internal service accepts:

```php
$provider_codes = $prospective->supported_provider_codes( $type );
$prospective->list_candidates_for_repository( $type, $provider, $repository_locator, $channel );
$prospective->inspect( $type, $repository, $release_id, $tag, $channel );
$prospective->install(
	$type,
	$repository,
	$release_id,
	$tag,
	$expected_fingerprint,
	$channel
);
```

`install()` and `nonce_action()` additionally accept optional `$expected_identifier`
and `$initial_policy` arguments, defaulting to `null` and `DeploymentPolicy::MANUAL`.
Only Manual and Disabled are supported; Disabled requires a valid explicit plugin
or theme identifier. Both values are bound into the installation nonce. Non-install
nonce operations reject nondefault installation intent. Existing dashboard calls
retain Manual adoption.

The acquired identifier must match the expected identifier before updater locking,
artifact handoff or filesystem mutation. A mismatch returns
`package_identity_mismatch` and still discards the acquisition. Successful adoption
persists the requested policy through the existing verified release repository
operation. This does not enable Blueprint release execution or exact artifact
selection. A future Blueprint caller must also compare inspected package-root and
metadata-file configuration; a theme identifier alone does not prove its metadata
filename. Installation remains inactive and this initial selection is no update lock.

`supported_provider_codes()` returns the bounded complete-product provider list
for `plugin` or `theme` using request-local configuration only. It performs no
repository resolution, credential access, remote request, discovery or
mutation. Core keeps the prospective source unavailable when the selected
provider is absent from that list. The complete-product list requires
the exact listing, inspection, acquisition, metadata and native-target facets.
Each operation also checks its purpose-specific facet before resolving the
repository or invoking provider work and returns `unsupported_provider` when it
is absent.

`$channel` must be exactly `stable` or `prerelease`; Core rejects any other
value before resolving credentials or invoking the updater. The channel is
carried through candidate listing, exact inspection and exact acquisition, and a
successful installation persists it for subsequent native WordPress update
registration. `stable` accepts stable releases only. `prerelease` accepts
prereleases and a later stable promotion. Stable remains the default for
existing saved configuration.

The HTTP controller verifies the operation/type nonce derived from
`nonce_action()` once at the HTTP boundary; all three internal service
operations still recheck `manage_options`, the applicable WordPress install
capability, runtime support and secret authority (`CredentialAuthority::held()`
when credentials are used).
Candidate listing returns at most eight display-safe summaries without
downloading a ZIP. Inspection downloads, validates and discards the exact ZIP,
then returns bounded metadata and an opaque `v2:` continuity fingerprint.
Installation freshly reacquires the exact release, verifies the fingerprint and package,
refuses an already installed, managed or active target, delegates mutation to
WordPress Core, verifies that the new install remains inactive, and reports
adoption separately. The facade never exposes
credentials, signed URLs, internal descriptors, archive paths or provider
responses. Selections retained from the earlier `v1:` contract must be
inspected again; Core does not translate or accept the old fingerprint. A new
inspection is also required after the release or its archive changes. A partial provider capability set exposes no prospective choice and
grants no repository, credential, remote, download, or mutation authority.

## Add-on dashboard tabs

An add-on may register one self-contained dashboard tab during the existing
registration lifecycle:

```php
add_action(
	'ran_booster_register_admin_tabs',
	static function ( \RAN\Admin\AdminAddOnRegistry $registry ): void {
		$registry->register(
			new \RAN\Admin\AdminAddOnTab(
				'example-addon',
				'example',
				__( 'Example', 'example-addon' ),
				static function ( \RAN\Admin\AdminAddOnContext $context ): void {
					// Render escaped, add-on-owned administration markup.
				},
				18,
				18
			)
		);
	}
);
```

Core invokes the registration action on `plugins_loaded` at priority 100 and
then seals the registry. It rejects unsafe or duplicate keys, more than one tab
from the same add-on, late registration, and incompatible Add-on API bounds.
Registered tabs appear after Core and provider tabs.

An add-on translates its visible tab label and rendered markup through its own
text domain before it registers or renders them. Core projects that already
localized display data and retains its own escaping boundaries; it never passes
add-on copy through the `ran-booster` domain.

`AdminAddOnTab` also accepts an optional trailing
`?\RAN\Extension\ExtensionMetadata $extension = null` argument, exposed through
`AdminAddOnTab::extension()`. Supplying `ExtensionMetadata` is optional; when
`version` is set, `RAN\Troubleshooting\InstallationFacts::components()` reports
it when no valid catalogued WordPress plugin header takes precedence. See
[Shared extension metadata](provider-extension-contract.md#shared-extension-metadata-ranextensionextensionmetadata)
for the complete `RAN\Extension\ExtensionMetadata` field and validation rules.

When selected, Core creates an immutable `AdminAddOnContext` only after the
scope-dependent administrator capability check (`manage_network_options` for
`network` scope, `manage_options` for `site` scope). The context supplies the
tab key, canonical Booster URL, `site` or `network` administration scope, the
Add-on API version, `AdminAddOnContext::can_manage(): bool` to report whether
the current user holds Core's required administrator capability for that scope,
and `AdminAddOnContext::identity_mark_html(): string` to render the framed
identity mark (`48x48` desktop, `40x40` on narrow viewports) from
`AdminAddOnTab::extension()` inside the add-on's own header (falling back to
Core's `extensions` glyph when omitted; see
[Extension icons and branding contract](provider-extension-contract.md#extension-icons-and-branding-contract)).
External `AdminAddOnTab` views rendered inside `views/index.php` that include a
`<header>` must wrap their surface in a labelled `<section aria-labelledby="...">`
(for example `<section class="ran-booster-page-shell" aria-labelledby="...">`)
so `<header>` stays scoped to a sectioning landmark rather than becoming a
misplaced top-level `banner` inside WordPress's `<div id="wpbody" role="main">`.
It does not expose the service container, repositories, credentials, secrets or
arbitrary Core models. Core contains a renderer failure and keeps the remaining
dashboard usable.

Release management and repository webhook-management placement are Core code,
not add-on composition consumers. Bitbucket uses the provider-tab contract.
This does not remove the public tab capability for other add-ons.

## Fixed Extensions page

Core owns the **Booster > Extensions** submenu at
`ran-booster-extensions`. The `manage_options`-gated page renders the remaining
release-bundled cards for RAN-maintained extensions in deterministic order. Its catalogue, local
placeholder images, installed-plugin reads, compatibility labels and failure
shell are all Core-owned.

The page uses WordPress plugin-card presentation language without invoking the
WordPress.org Plugins API. Rendering the catalogue performs no remote request,
mutation, entitlement check or add-on callback. Each card names the qualified
satellite release and API tuple it represents. Core maintainers update that fixed
metadata in a Core pull request after the satellite release is qualified; the
page never discovers releases or polls repositories. More Details opens the
card's server-rendered details section in the shared WordPress UI Dialog and
returns it to the page on close; without JavaScript the fragment link reveals
the same section in place. The section links to the selected release page.

Each card is an inline-size container: its actions stack under the title and
move to the inline-end column once the card is 512px wide.

Owner-approved exception to "do not reimplement WordPress plugin-card layout":
WordPress decides plugin-card layout from viewport media queries, which cannot
follow a card's width in this grid, so card-width layout must override them.
The layout overrides are limited to `.name`, `.desc > p`, `h3`,
`.action-links`, `.plugin-action-buttons` (with its `li`, `.button` and `br`)
and the `.plugin-card-bottom` flex row with its `.column-rating` and
`.column-compatibility` items. They use logical properties only. The stacked
layout is the unconditional base and the wide layout sits behind one
`@container` rule. No viewport media query may touch the plugin-card layout.
Card chrome that is not layout (the icon radius, the top inset, the link
pointer target) and the badge, details-dialog and `#TB_` rules are unchanged.

### Extension details dialog

The dialog follows the WordPress plugin-information layout: a banner header
with the extension name on a dark bar and the close button at its top end, a
tab row, the tab panel beside a key-facts sidebar, and a footer with the
card's action. `ranBoosterOpenDialog` builds it from server-rendered nodes in
the hidden details section, moving each into place and back on close:

- `…-banner` becomes the header behind the Dialog title;
- each `…-section-<key>` listed in the section's
  `data-ran-booster-dialog-sections` becomes a public WordPress UI Tabs panel,
  labelled by its `data-ran-booster-dialog-section-label`;
- `…-aside` becomes the sidebar column, which stacks under the panel at 782px
  and below;
- `ran-booster-extension-action-<id>`, the card's own Install or Activate form
  or its state, moves into the Dialog footer, so the dialog submits the same
  nonce-bound form as the card.

The view declares the tabs in `$details_sections`. One **Details** tab is
intended for now; a new section adds an entry there and its panel markup, and
renders a second tab with arrow-key, Home and End navigation without script
changes. A single section still renders a tab list with one selected tab that
labels its panel. Without JavaScript the section shows the banner, title,
summary, content and sidebar in place, with no tab row.

The sidebar lists only catalogue facts: the selected release version, the
installed version when one is installed, availability, maturity, state,
compatibility and the source repository, then the documentation, release and
support links. It never shows compatibility ranges, authorship, ratings or
install counts that the catalogue does not hold.

#### Banner artwork

Banners follow the WordPress.org plugin banner sizes and ship inside Core under
`assets/extensions/<extension-id>/` (external extensions cannot supply one, and
the Extensions screen does not list external extensions). First-party catalogue
extensions (`ran-booster-bitbucket` and `ran-booster-wp-pusher-migrator`) ship
both 1× and 2× PNG banners:

```text
assets/extensions/ran-booster-bitbucket/banner-772x250.png
assets/extensions/ran-booster-bitbucket/banner-1544x500.png
assets/extensions/ran-booster-wp-pusher-migrator/banner-772x250.png
assets/extensions/ran-booster-wp-pusher-migrator/banner-1544x500.png
```

| File                               | Size       | Use                           |
| ---------------------------------- | ---------- | ----------------------------- |
| `banner-772x250.<webp\|png\|jpg>`  | 772 × 250  | Required for a banner         |
| `banner-1544x500.<webp\|png\|jpg>` | 1544 × 500 | Optional high-density variant |

The folder name is the extension's catalogue ID. Core looks for `.webp`, then
`.png`, then `.jpg` separately for each size (so remove both old `.webp` files
when switching formats), and uses the high-density file only when the
772 × 250 file exists.

##### Header presentation modes

| Banner files | What people see |
| --- | --- |
| None (Core-catalogued extensions in `Booster::extension_declarations()` without Core-bundled `assets/extensions/<id>/banner-<size>.*` artwork) | Booster draws the fallback header: its flat navy surface (`--ran-booster-brand-surface`), the extension's 128 × 128 icon or tile (hidden on phones `<= 600px`), and the overlaid title bar. The fallback caps height at `min(250px, 32dvh)` and keeps a `120px` floor on `<= 600px` phones. |
| Present | The shipped graphic banner only. Booster visually hides its overlaid dialog heading (and applies `screen-reader-text` to the no-JS `:target` heading) because the artwork already carries the extension's name. |

A graphic banner is a finished header, so its artwork must include the
extension's name. The heading stays in the DOM for assistive technology and
continues to label the dialog via `aria-labelledby`; the image renders with
`alt=""` and explicit `width="772" height="250"` dimensions so the name is never
announced twice and layout does not shift. Under `forced-colors: active`
(High Contrast), the heading becomes visible again in both the JS dialog (as a
`Canvas`/`CanvasText` bordered pill) and the no-JS `:target` section so users do
not rely on raster text contrast.

Graphic banners keep their `772 / 250` aspect ratio with no `max-block-size`
cap or `120px` phone floor (the no-JS `:target` host caps width at `772px`), so
large dialogs, short desktop windows, and narrow phones scale the banner
proportionally with zero top, bottom, or side clipping. On very short landscape
viewports or 400% zoom (`max-height: 480px`), decorative graphic banners
collapse and Booster restores a compact visible header bar (and visible no-JS
`:target` heading) so scrolling dialog body content is never starved.

##### First-party banner layout and pre-ship checks

Each first-party banner pairs Booster's navy panel on the left with a parchment
part panel on the right:

| Area | Position at 772 × 250 | What goes there |
| --- | --- | --- |
| Booster panel | Left, 532px wide, `#10364e` | Booster mark and brand name, extension title, role label, and one-line summary |
| Part panel | Right, 240px wide, `#f2efe5` | Extension symbol in its two colors (minimum 3:1 contrast against `#f2efe5`) |
| Color band | Bottom 38px of the part panel | Extension part number (such as `0100-02` or `0100-03`) on its `primary_color` |
| Close button area | Top-right corner, 97 × 58px | Plain parchment only — Booster positions the close button over this corner |

Keep the close button corner empty: the close button preserves at least a
`24 × 24` CSS px target size and does not shrink proportionally with the banner
on narrow phones (`<= 600px` tightens its top/inline-end inset to `8px`).
Because raster banners do not flip in right-to-left languages, Booster pins the
close button to the physical top-right Parchment safe zone in both LTR and RTL
while the graphic banner is displayed, and returns it to the inline-end opposite
the compact title bar when `max-height: 480px` collapses the banner.

Before shipping a banner:
- Verify exact `772 × 250` and `1544 × 500` dimensions for matching artwork.
- Verify the PNG bytes contain zero `<?` sequences so PHP scanners never misclassify binary assets.
- Verify the Details dialog on desktop, short windows (`1366 × 650`), narrow phones (`320px`), RTL, no-JS `:target`, and `forced-colors: active`.

After provider registration, Core may register an installed, active or inactive
catalogue extension for manual native updates only. The shared updater must first
offer its descriptor-admission capability; Core then re-reads the same catalogue
entry and accepts only its exact version, digest, canonical URI, repository and
basename. Any incompatible, absent or already Booster-managed package loses its
offer. A missing capability keeps the catalogue manual and shows a bounded notice;
it creates no registry, adoption, persisted verdict or installer path.

An administrator with plugin-install permission may explicitly install a
compatible, absent extension. The nonce-protected POST selects only an ID from
the fixed catalogue; it does not accept an arbitrary package URL. Core downloads
the selected release archive and checks its pinned digest, package identity and
compatibility before handing it to the WordPress plugin installer. Existing
destinations are not overwritten. Core checks the installed result and attempts
to remove the temporary archive, and reports an uncertain result when it cannot
confirm the outcome or cleanup. Installation leaves the extension inactive;
activation is a separate administrator action. The page stores no sponsorship or
entitlement state.

Installed and active state comes only from local WordPress plugin state. Exact
runtime compatibility remains owned by each installed extension's fail-closed
API guard. The install action adds no public filter, facade, registry or
entitlement state, and the local stylesheet is limited to the Extensions screen
hook.

## Provider repository surface

Each Git provider page remains standalone (no Connections wrapper, #1146) and
renders its **Repository integrations** section with exactly two tabs in
`AdminRoutes::PROVIDER_TASKS`: **Repositories** (`repositories`, the default
panel) and **Push-to-Deploy** (`push-to-deploy`) (#1514). The legacy **Status**
tab (`status` slug and release counts) and the `webhook-receiver` slug were
removed without aliases; requests for `?panel=status` or
`?panel=webhook-receiver` fail closed with the dashboard's `route_not_found`
state. **Repositories** renders the managed repository table, showing the
incomplete-inventory note alongside shown records when repository inventory is
unavailable (or the unavailable status when no records exist), regardless of
provider webhook capability. The **Repository integrations** card header renders
an end-aligned **Activity log** link outside the HTMX-swapped tab panel so it
stays visible across both tabs. **Push-to-Deploy** holds, in order: site webhook
delivery readiness, the `WebhookReadiness` readiness roll-up and verified Branch
repository counts, the shared receiver setup card (or the provider-unavailable
guidance fallback), and the **Webhook secrets** overview card. Every provider
link and list form uses the network-aware admin base (`is_multisite() ?
network_admin_url() : admin_url()`). Both tabs remain plain links when
JavaScript is disabled and move focus to the active tab on HTMX swaps per
[enhanced-admin-interactions.md](enhanced-admin-interactions.md).

Core owns and renders the provider repository table and selected-repository
page. The selected-repository page uses the two-column layout shared with the
package edit screen: a main column with **Packages (n)** (read-only table of
connected packages with Package, Update source, Updates `StatusBadge` linked to
`#ran-booster-deployment-policy`, and WordPress state including `Parent of
active`), **Push-to-Deploy** (state badge in the heading, one delivery state
line, management credential and webhook secret selectors, and footer band with
`Set up`, `Validate`, `Remove`, and end-aligned `Manual setup`), optional
**Repository details** from `ran_booster_provider_repository_rows` (hidden when
empty), and a right **Repository summary** sidebar reusing the package summary
markup (Push-to-Deploy state, Last verified, Packages count with `%d of %d set
to Automatic`, Webhook secret in use, `Open repository`, and `View activity`).
The legacy repository detail `Status`/`Branch`/`Releases` tabs, Integration
status card (removing the dead "Add repository secret" link, #1412), Management
history card, and the `ran_booster_admin_repository_release_sections` action hook
were removed (#1418). `WebhookDisplayModel::history_details()` remains active
for the repository list.

Manual setup (`views/provider/manual-setup.php`) opens inside the shared
`@wordpress/ui` `Dialog` (`ranBoosterOpenDialog`) with built modal chrome and
no bottom Close button, and renders the exact same steps inline when JavaScript
is disabled or when the selected provider does not implement automated webhook
management. Its Secret row and the provider webhook-secret modal share
`views/provider/secret-field.php` (masked input, embedded visibility toggle
hidden and disabled while empty, and copy icon button disabled while empty so a
saved secret is never shown or copied).

Core's internal webhook controls enrich rows and render the selected-repository
panel only when the selected provider resolves both `RepositoryWebhookLifecycle`
and `WebhookNormalizer` to the same registered aggregate. Core validates the
resulting rows and preserves the fixed `core:webhook-management` action.
Providers and administration add-ons may extend those normalized rows through
one structured filter:

```php
$rows = apply_filters(
	'ran_booster_provider_repository_rows',
	$rows,
	$provider_code,
	$branch_projections,
	$return_url
);
```

Callbacks return the incoming keyed row list. Existing rows and Core-owned
fields are immutable. A callback may append bounded `details` and namespaced
structured `actions`; it must preserve the existing detail prefix and every
Core action. Only `core:webhook-management` may change its `url`, `disabled`
and `described_by` state. The branch projection map is keyed like the current
rows and contains only bounded local repository, package-policy, endpoint,
eligibility, reason-code and secret-coverage facts. `$return_url` is the
canonical selected-repository or repository-list destination.

New rows are review-only history. Their key must be namespaced, `historical`
must be `true`, and `provider_code` must match the selected provider. They
cannot claim `core:webhook-management`; Core removes their detail and review
URLs, then renders bounded evidence and actions inline. A row may contain at most 20 details. Detail keys
and labels are limited to 96 characters, values to 255, and optional date and
state values to 64; tones use the fixed Core set and `recorded` is Boolean.
Historical actions are link-only. Other historical fields
are normalized through the same bounded row schema before rendering.

Core contains a throwing callback, a non-array result or any invalid rewrite.
It logs the extension failure and renders the already normalized Core and
webhook rows. The filter supplies no provider HTML or selected-repository panel
callback.

Absent webhook assistance omits its optional setup controls. Claimed but partial
or incompatible facets retain the stable disabled component and a configuration
notice, without operation authority. A complete non-GitHub provider receives the
same fixed Core placement; its bounded metadata supplies the provider code and
label, while its facet implementation owns remote calls, credentials and
provider-specific remediation. Branch deployment and manual guidance do not
depend on the optional helper.

Provider status summaries describe local configuration and supplied observations,
not remote capability, permission or health. Empty optional release usage and
workflow aggregates may be omitted; missing observations never mean zero findings.
Unreadable or incomplete inventory remains explicit, and retained records and
existing recovery links remain available independently of current facet support.
Receiver readiness, signing profiles and remote webhook management are separate
facts. An absent or failed rendering callback does not establish provider incapability.

## Package screen anatomy

Plugin and theme installation and management use the same information
architecture. On **Edit plugin** and **Edit theme**, Core renders, in order:
page identity, **Repository**, **Update source** (heading, source summary line
and status pill, showing only the active source's content in the fixed order:
switch controls, readiness disclosure — including the retained **Branch
readiness** disclosure inside a Releases package's Branch switch panel — the
source's own settings — **Release track** with no buttons or footer band, or
the compact **Branch deployment settings** disclosure that starts closed and
opens automatically on unsaved changes or validation errors — and the
**Update source** footer band holding commit actions only), **Updates** (the
Updates select labelled by the card heading via `aria-labelledby`, with its
hint linked via `aria-describedby` and any pause/local-development notices),
the page footer (`Save`, optional `Activate`, and `Install another`), any
bounded management-only sections, and **Danger zone** (#894, #1428). On
**Install plugin** and **Install theme**, Core retains **Repository
configuration**, **Advanced settings**, and **Package operation**. Add-ons
contribute inside those Core-owned regions; they do not create a parallel
installation or management layout.

The lifecycle changes available controls, not their order:

- prospective published-release installation selects and inspects one exact
  release; a managed package instead selects the Stable or Preview track for
  future WordPress updates;
- branch and published-release readiness differ, but occupy the same
  source-specific position;
- saved-package workflow assistance, status, reinstall and source-transition
  controls appear only when their required package state exists; and
- the management summary and Danger zone have no installation equivalent.

Plugin and theme screens may differ only where WordPress package identity,
activation or theme-state rules require it. Their headings, regions and source
flow remain shared.

## Managed-package surfaces

Core exposes display-safe package data through
`\RAN\Admin\AdminPackageProjection`. Its accessors are:

```php
$package->type();             // "plugin" or "theme".
$package->identifier();
$package->display_name();
$package->provider_code();
$package->source();           // "branch" or "release_asset".
$package->source_revision();
$package->subdirectory();     // Repository subdirectory, or "" for the root; at most 255 characters.
$package->deployment_policy(); // "disabled", "manual" or "automatic".
$package->settings_url();
```

An add-on may add bounded badges and status text to the managed Plugins or
Themes table:

```php
$rows = apply_filters(
	'ran_booster_admin_package_management_rows',
	$rows,
	$surface,
	$package_projections
);
```

`$surface` is `plugin` or `theme`, and `$package_projections` is keyed by package
identifier. Returned rows may address only those identifiers. Each row accepts
a bounded `status` string and a `badges` list whose tones are the keys of
`StatusBadge::INTENTS`: `neutral`, `pending`, `info`, `ok`, `success`, `warning`
or `error`. Any other tone is rejected.

Core obtains structured actions separately for each package:

```php
$actions = apply_filters(
	'ran_booster_admin_package_management_actions',
	$actions,
	$surface,
	$package
);
```

`$package` is an `\RAN\Admin\AdminPackageProjection`. The filter may append
namespaced link or POST actions. Core validates and escapes them before
rendering. Core package views do not contain release-specific action keys,
labels, forms, nonce values or handlers. The Core-owned release facade only
defines the nonce action scope that both authorization layers must verify.

An add-on may append a bounded settings section to an individual managed
package:

```php
do_action(
	'ran_booster_admin_package_settings_sections',
	$package,
	$settings_url
);
```

`$package` is an `\RAN\Admin\AdminPackageProjection` and `$settings_url` is its
canonical settings URL. Core output-buffers this action and contains failure at
the section. The add-on owns escaping inside its markup and mutations belong in
its own `admin_post_*` handlers.

Package-source add-ons may additionally extend Core's source selector through
two narrow hooks:

```php
apply_filters(
	'ran_booster_admin_package_source_choices',
	$choices,
	$mode,
	$type,
	$package,
	$page_url
);

do_action(
	'ran_booster_admin_package_advanced_source_sections',
	$mode,
	$type,
	$selected_source,
	$package,
	$page_url
);

do_action(
	'ran_booster_admin_update_source_actions',
	$current_source,
	$selected_source,
	$type,
	$identifier,
	$source_revision
);
```

The advanced action is only for source-specific fields such as branch,
subdirectory, release track and exact candidate selection. The
`ran_booster_admin_update_source_actions` action renders source-specific commit
actions inside the **Update source** footer band on managed package edit
screens (#1428). Add-ons may filter
`ran_booster_admin_package_advanced_source_summary` with the same mode, type,
selected source and projection arguments, but must return one bounded
plain-text summary.

Add-ons may filter the structured advanced-source summary projection:

```php
apply_filters(
	'ran_booster_admin_package_advanced_source_summary_projection',
	array(
		'heading' => __( 'Published releases', 'ran-booster' ),
		'badges'  => array(
			array( 'label' => __( 'Stable', 'ran-booster' ) ),
		),
		'status'  => __( 'Active', 'ran-booster' ),
	),
	$mode,
	$type,
	$selected_source,
	$projection // ?\RAN\Admin\AdminPackageProjection
);
```

The baseline has a heading, a list of badge arrays with a `label`, and a
status. Core trims and strips tags. A heading is required and must be plain
text, non-empty and no more than 80 characters. Core keeps at most three
plain-text badge labels of no more than 255 characters each, and a plain-text
status of no more than 40 characters. An invalid or throwing projection falls
back to the Core baseline; invalid badge labels and status values are dropped.

Package settings retain source, track, candidate selection, installation,
update-policy controls, and (for GitHub repository-root packages) a compact
read-only disclosure presenting the standalone tag-triggered
`.github/workflows/release.yml` snippet with Copy YAML and Open in GitHub
controls (`TagReleaseWorkflowSnippet`). The earlier automated workflow
provisioning bot (`ReleaseWorkflowControls` and
`RepositoryReleaseWorkflowManagementV3`/`V4`) was retired before 1.0 (#1252).
Repository history retains normalized `webhook` and `release_workflow`
categories for bounded provider-supplied facts. See the
[retired workflow capability note](provider-extension-contract.md#retired-release-workflow-management-capability).

## Structured administration actions

Provider-row and package-management actions use a keyed structure:

```php
array(
	'example-addon:refresh' => array(
		'label'         => __( 'Check published releases', 'example-addon' ),
		'type'          => 'post',
		'url'           => admin_url( 'admin-post.php' ),
		'hidden'        => array(
			'action'   => 'example_addon_refresh',
			'_wpnonce' => $nonce,
			'package'  => $package_identifier,
		),
		'disabled'      => false,
		'external'      => false,
		'described_by'  => '',
		'screen_reader' => $package_identifier,
	),
);
```

Keys must be bounded and namespaced with exactly one colon. `type` is `link` or
`post`. Links must not contain hidden fields. POST actions must target exactly
`admin_url( 'admin-post.php' )` and include bounded scalar `action` and
`_wpnonce` hidden values. Core fixes the method to POST and escapes every
rendered value.

Normalization proves only that Core can render the control safely. The
add-on-owned handler remains responsible for its first capability, nonce,
expected identity, expected source revision and operation validation before
calling a mutation. The release facade independently repeats the capability
and nonce checks against its Core-owned action scope before mutating anything.

Core automatically enhances normalized structured POST actions with its shared
busy and feedback lifecycle. Structured links remain navigation, and raw forms
rendered by an add-on are not intercepted. An add-on-owned raw form that needs
an allowlisted partial refresh must use the
[Enhanced administration interaction API](enhanced-admin-interactions.md)
explicitly.

## Documentation filters

Documentation uses append-only structured WordPress filters:

```php
$sections = apply_filters(
	'ran_booster_documentation_sections_after_provider_' . $provider_code,
	array(),
	$documentation_url,
	$scope,
	$provider_metadata
);

$sections = apply_filters(
	'ran_booster_documentation_sections_before_about',
	array(),
	$documentation_url,
	$scope,
	null
);
```

The dynamic provider filter runs immediately after the matching registered
provider's Core guide. Its optional fourth argument is the exact readonly
`\RAN\RepositoryProvider\ProviderMetadata` object published by that
registration, or `null` for callers that do not have provider metadata. An
add-on that needs to prove ownership may compare that object by identity with
the metadata it registered. It must not infer ownership from a provider code,
label, or reconstructed metadata. The general filter runs before Core's About
section and receives `null` as its fourth argument because it has no provider
owner.

`$documentation_url` is the canonical Booster Documentation URL and `$scope` is
`site` or `network`. Each callback accepts and returns the section list;
WordPress callback priority supplies ordering when more than one plugin uses a
hook. Existing callbacks registered for three accepted arguments remain
compatible; a callback that needs `$provider_metadata` must register for four.

Each appended section supplies a stable `id`, plain-text `summary`, string or
callable `content`, and optional Boolean `open`. Core owns the disclosure
markup and includes every valid rendered section in the page's On this page
index. IDs must be unique across the whole Documentation page; the first valid
section owns an ID and a later contribution using it is not rendered. A section
that uses one of Core's own page anchors is not rendered either. Documentation
content must not contain forms, nonces, AJAX or REST handlers, remote calls,
asset enqueueing, settings or deployment operations.

Core validates every section, captures callable content, sanitizes it with the
normal `wp_kses_post()` allowlist minus the `id` attribute and renders it only
when non-empty. Contributed content cannot own nested IDs: the Core-owned outer
section `id` is the section's only page anchor. If a content callback throws,
Core discards the captured output, logs a redacted failure and displays one
local unavailable message.

Deactivating an add-on removes its contributions on the next request; every
Core route and administration surface remains usable.

When an add-on pauses itself on a version mismatch, its provider chapter and
contributed documentation sections are not rendered. Core owns and reserves the
`#ran-booster-fix-addon-paused` anchor on **Booster → Documentation**
(`admin.php?page=ran-booster&tab=documentation#ran-booster-fix-addon-paused`)
for paused-add-on recovery guidance, so add-on contributions cannot claim or
override it. Add-on paused notices should link to this entry when Booster is
active and always keep brief standalone recovery guidance — covering both
inactive Booster (where the Documentation screen is unavailable and the link
must be omitted) and older Core versions that predate
`#ran-booster-fix-addon-paused`.

The WP Pusher Migrator contributes `ran-booster-wp-pusher-migration` through the
general sections filter, in Reference. Other extensions must not claim this ID.
Core no longer reserves or pre-indexes it: after accepting contributions, Core
supplies a short discovery entry at the same anchor only if no valid article
owns it. An accepted unavailable-message article also suppresses that fallback.
Existing first-valid duplicate precedence and sanitization remain unchanged.
Deliver the Migrator guide before the Core ownership change; no compatibility
adapter or new documentation API is involved. The Documentation URL and fragment
remain unchanged when the extension is inactive, absent or incompatible.

### Documentation chapters

Documentation has one level of chapters containing articles. Core supplies
**Booster Core concepts**, one chapter per registered provider, and **Reference**.
The same chapter/article order appears in the side navigation and document.
Chapter headings are plain text, not links or disclosures. Existing article
anchors, the shared disclosure group and print behavior remain unchanged.
Requirements still follows Quick start, and About remains the last article.

An extension registers an additional chapter with this append-only filter:

```php
add_filter(
	'ran_booster_documentation_chapters',
	static function ( array $chapters, string $documentation_url, string $scope ): array {
		$chapters[] = array(
			'id'    => 'example-guides',
			'title' => __( 'Example guides', 'example-extension' ),
		);

		return $chapters;
	},
	10,
	3
);
```

The filter receives the chapter list, canonical Documentation URL and `site`
or `network` scope. Registration is request-local and must not perform remote
requests, read credentials or mutate settings. Use a plugin-prefixed stable
identifier: at most 128 bytes, starting with a lowercase letter and containing
at least two hyphen-separated lowercase alphanumeric segments. Titles are
trimmed, nonempty plain-text strings of at most 200 bytes; raw control
characters are rejected and rendered titles are escaped. Malformed definitions
are ignored. The identifiers `core`, `reference` and the `provider-` prefix are
reserved; the first valid custom definition owns a repeated identifier. A
chapter definition may also pass an optional `'add_on_slug'` string matching a
registered `AdminAddOnTab::add_on_slug()` (falling back to matching `id`
against `add_on_slug`) so Core renders the add-on's contrast-guarded icon beside
its Documentation chapter headings; see
[Extension icons and branding contract](provider-extension-contract.md#extension-icons-and-branding-contract).

Add articles with the existing general filter and an optional chapter ID:

```php
add_filter(
	'ran_booster_documentation_sections_before_about',
	static function ( array $sections ): array {
		$sections[] = array(
			'id'      => 'example-first-guide',
			'summary' => __( 'First guide', 'example-extension' ),
			'content' => '<p>Read-only guidance.</p>',
			'chapter' => 'example-guides',
		);
		$sections[] = array(
			'id'      => 'example-second-guide',
			'summary' => __( 'Second guide', 'example-extension' ),
			'content' => '<p>More read-only guidance.</p>',
			'chapter' => 'example-guides',
		);

		return $sections;
	}
);
```

Custom chapters follow the provider chapters in registration-list order;
WordPress callback priority determines how callbacks build that list. Articles
retain their contribution order within their selected chapter. Only general
articles may select a registered custom chapter. Provider-hook articles stay
immediately after their matching Core guide in that provider's chapter,
regardless of a supplied `chapter` field. Their optional fourth argument still
carries the exact registered provider metadata object; general callbacks still
receive `null`, and three-argument callbacks remain compatible.

Missing, malformed, unknown or reserved chapter references fall back to
Reference, with existing general contributions in their original relative
order before About. Chapter assignment does not change collection precedence
for duplicate article IDs. Chapters with no accepted articles are omitted.
Core reserves its own chapter heading IDs alongside other Core page anchors and
allocates custom chapter heading IDs after accepting articles so custom chapter
headings cannot take over an existing article or internal anchor. Content
callbacks run once, including when one article supplies both the index and body;
a callback failure retains the article's assigned chapter and existing
unavailable message. The first requested open article is selected in final page
order.

Deactivation removes an extension's definitions and articles on the next
request. If a surviving article refers to a removed chapter, it falls back to
Reference. No chapter preferences or registration records are stored. There
are no subchapters or nested article-registration records.

On older Core versions without the chapter filter, the filter has no caller
and an extra `chapter` field is ignored by existing article normalization, so
otherwise compatible articles render flat. An extension must still honor the
Core/Add-on API versions it declares; chapter support does not bypass admission
or require a change to those existing markers.

## Fixed Settings destination

`ran-booster-settings` is the plain WordPress submenu after Extensions. It uses
the base shell with no selected horizontal item. General is one explicit Save
form; Core update checking and secure storage actions use separate forms/nonces.
There is no provider Settings tab registry or contribution API.

Settings owns the privileged storage presenter, manual instructions and local
operation failures. Overview retains its old storage anchor as a bounded
summary/link. Installation may show authorized configured locations without
starting authentication or recovery. No report may serialize that private
on-screen projection. See [Settings](settings.md) for operator behavior.
