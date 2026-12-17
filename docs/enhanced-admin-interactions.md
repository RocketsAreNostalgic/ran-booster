# Enhanced admin interactions

Admin Interaction API 3 gives approved add-ons a request-local way to add HTMX
attributes and shared success or error handling to their own protected forms.
It does not grant authorization, discover handlers, expose credentials, or turn
arbitrary markup into a mutation surface.

## Compatibility and service delivery

Consumers must require the exact marker before capturing the facade:

```php
if ( ! defined( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' )
	|| 3 !== RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION ) {
	return;
}

add_action(
	'ran_booster_admin_interaction_ready',
	static function ( \RAN\Admin\Interaction\AdminInteractionFacade $interaction ): void {
		// Retain for this request only. Do no remote work here.
	}
);
```

API3 completes owned method, parameter and DTO property naming in snake_case.
API2 callers must migrate their exact guard and connected PHP calls together;
Core provides no old-name aliases.

The Admin Interaction API is independently versioned from the Add-on, Provider,
Portability, and release APIs. Core contains and redacts a failed listener so
the rest of administration remains available.

## Structured actions

Core automatically enhances normalized structured POST actions returned through
`ran_booster_admin_package_management_actions`. The add-on supplies normalized
action data and its protected handler; it does not call the interaction facade
merely to make a Core-rendered button busy.

Links, ordinary WordPress action links, arbitrary buttons, and raw add-on forms
are not intercepted. A raw form that needs a bounded partial refresh must use
this API explicitly. Core does not scan selectors or infer mutation semantics
from markup.

Core's repository webhook-management controls use the provider-repositories
request target internally. That is fixed first-party composition for providers
implementing both exact webhook facets on the same aggregate, not a public
provider-row or operation-panel hook. External add-ons cannot replace the
provider table or register a generic webhook-management panel.

## Eligible forms

Keep a complete normal WordPress POST form with the add-on's own action and
purpose-specific nonce. Create the `AdminInteractionRequest` from trusted
server-side values, then ask Core to append its allowlisted attributes:

```php
<form
	method="post"
	action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
	<?php $interaction->render_form_attributes( $request ); ?>
>
	<input type="hidden" name="action" value="example_protected_action">
	<?php wp_nonce_field( $nonce_action ); ?>
	<!-- Add-on-owned, escaped fields and local error region. -->
</form>
```

Do not copy the generated `hx-*` or `data-ran-booster-*` representation. It
belongs to Core and may change while the semantic contract remains stable. The
declared error element must exist when the form is submitted.

## Handling a mutation

An add-on-owned handler must, in order:

1. require its exact API generations;
2. check the applicable WordPress capability;
3. verify its purpose-specific nonce;
4. validate and normalize submitted fields;
5. reauthorize the exact target and current state;
6. perform the operation;
7. recreate the trusted `AdminInteractionRequest`; and
8. pass one typed `AdminInteractionOutcome` to `respond()`.

`respond()` terminates both enhanced and ordinary requests. An expected
validation failure may replace only the declared local error region. Success
reloads the page, which shows the outcome. Unexpected failures remain on
Core's normal safe error path.

## Outcome text and feedback

An outcome's message never appears in a URL (#755 R16). The signed redirect
carries only the operation, target, outcome kind, return route, error region
and a nonce over those values. `respond()` holds the message in one per-user
row, `_ran_booster_interaction_outcome`, with a 60 second lifetime, and the
next render claims it exactly once, only for the signed marker, user and
site it was written for. This is the owner-approved exception recorded in
`feedback-policy.md`: the row is presentation only, never an Activity, incident
or recovery source, and it has no event id because the signed marker's
operation, target and destination binding is enough.

If the marker verifies but the row is missing, expired, replaced, lost to a
second tab or never written, a full-page or no-JavaScript landing shows one
fixed neutral persistent info notice instead: "The result details are not
available. Check the page or Activity for the current state." It never advises
a retry and never says the operation failed. An enhanced success lands as a
full page too, so a lost row shows the same neutral notice. A marker that
does not verify shows nothing. Expired rows are deleted on the user's next
administration load, and uninstall removes the row.

On first view of a timed success or info result (with no inline failure or
warning notice on the same load), the feedback host strips the marker and PRG
result arguments (`ran_booster_interaction_*` and its nonce) from the address
so a reload or Back never replays a completed confirmation. Without JavaScript
the server cannot strip them, so a no-JavaScript reload shows the neutral
fallback.

A validation or unexpected failure that arrives by redirect (no JavaScript, or
a form that is not HTMX-enhanced) renders as an inline notice that carries the
key `interaction_<kind>`. With JavaScript the host takes that notice and shows
a pointer to it while leaving the URL query arguments intact so reloading with
JavaScript enabled matches no-JavaScript reload behaviour instead of silently
dropping the failure state. Enhanced failures render inline from the response
body and never use the one-shot row: non-modal row and panel error regions
(such as signing-secret row Delete and webhook Remove/Forget) carry
`data-feedback-key="interaction_<kind>"` so the host presents a short
dismissible pointer, whereas modal error regions inside open `aria-modal`
dialogs omit `data-feedback-key` and stay inline inside the dialog because
`#wpwrap` is `inert` while the modal is open.

One Core-only exception: when the updater lock refuses a Core provider-profile
action (#1336), the unexpected failure also carries the refusing lock token as
`ran_booster_interaction_lock`, inside the signed values. An enhanced request
then reloads the page with `HX-Redirect` instead of swapping the error into the
submitted form. The landing page shows the failure and, only while that exact
token still holds the lock, the same owner notice and token-bound Release form
as #1331. A changed, added or malformed token fails the whole marker. Add-on
outcomes never carry a token.

What an add-on gets from `respond()`, with no new API and no change to the
exact API 3 guard:

- `success()` and `accepted()` on a Booster screen are shown through the
  feedback host (`ranBoosterFeedback`) as a snackbar, with the add-on's
  message. Without JavaScript the same item is a visible static notice, so
  nothing is lost and nothing is duplicated.
- `validation_failure()` and `unexpected_failure()` are never snackbar-only.
  They stay in the declared inline error region, or, without JavaScript, in a
  persistent error notice.
- Outside a Booster screen the outcome remains a native admin notice.

The message is still bounded display text (at most 255 characters, no control
characters) and is escaped by Core. The one-shot row holds that text only, never
a secret. Callers must not put a provider response, a path or exception text in
it.

The enhanced response for a Transporter row fragment keeps its
`HX-Trigger` event, so that path is unchanged. The `ran_booster_interaction_message`
query argument is removed: an add-on must not read it. Nothing in the contract
or the exact API 3 marker changes, because add-ons never read the argument.

The submitted interaction metadata is transport metadata, not authority. Never
reconstruct the operation, canonical URL, target, capability, nonce action, or
error-region ID from it.

## Assets and accessibility

Core enqueues enhanced-interaction assets only on Booster admin screens. A form
must still work without JavaScript. Busy state must prevent duplicate submits,
errors must be announced, focus must move to meaningful refreshed content, and
the normal POST/redirect/GET path must remain truthful.

Scripts announce status and error messages only through
`window.ranBoosterAnnounce( message, politeness )` (`ran-booster-announce`),
which calls WordPress core `wp.a11y.speak`: `assertive` for errors, `polite`
otherwise. Scripts never add `role="alert"`, `role="status"` or `aria-live` to
the hosts they update. Pass the host as the third argument when it may sit
inside server-rendered live markup, so that markup is not announced twice.

The enhanced feedback listeners belong to the document lifetime and initialize
once, even if history navigation evaluates their script again. React subtrees
have their own mount and unmount lifecycles independent of these listeners.

Confirmed in-place Core mutations emit `ran-booster:admin-mutation-success`
through `HX-Trigger-After-Swap` (or `HX-Trigger`) and display a 1-line success
Snackbar through `window.ranBoosterFeedback.show(message, { returnControl })`
(General Settings, Public Lookup Profile, Troubleshooting Run diagnostics,
Logging Start/Stop capture, Credentials Validate, Webhook Management, and
Transporter fragment row actions; Download Blueprint calls the same host on a
clean export without requirement warnings). Heavy or destructive writes
(package install/connect, package settings save, source switch confirmation,
unlink/delete, storage reset, and provider credential/webhook saves and
deletes) complete via WordPress PRG (`HX-Redirect` or native redirect) so the
next page load delivers the confirmed result through `ranBoosterFeedback`.
If the Snackbar component or its styles cannot render, the static fallback
remains visible. The transient subtree is removed before HTMX serializes
history, so restored pages do not replay a cached confirmation.

Enhanced mutation error handling separates confirmed server rejections
(`400`, `403`, `409`, `422`, `429`) from unconfirmed outcomes (`5xx`, network
drop / `htmx:sendError`, timeout / `htmx:timeout`, swap/target errors, or an
unreadable reply). Confirmed rejections swap or display the local error notice
with error intent. Unconfirmed outcomes never swap a bare server error page
over `#wpbody-content` and never advise a blind retry; they show a warning
notice instructing the administrator to reload the page and check current state
before retrying, move focus cleanly to the error region (never `document.body`),
and announce once through `ranBoosterAnnounce()`.

`assets/ran-booster-feedback.js` is the one client host for these results and
for the server-rendered `.ran-booster-feedback` fallback. Server-side HTMX
detection, redirect headers (`HX-Redirect`), `HX-Trigger` headers, notice
rendering, and closed-code flashes are consolidated in `AdminHttpTransport`,
`AdminNotice`, and `FeedbackFlash`. Core scripts call
`window.ranBoosterFeedback.show(message, options)`; this is an internal entry,
not an add-on API. The host shows at most three items, newest last. When a
fourth arrives the oldest success is dropped first; a pointer to a persistent
error stays until dismissed. Choosing **Show details**, when available, also
dismisses the pointer. A pointer whose inline message was swapped away is
pruned. With three pointers visible a new success is announced
politely and not shown (its static server form is kept) and a new pointer is
omitted because its inline message is the record; to be revisited after use. A success
dismisses itself after one 10 second constant owned by the host, pauses while
the pointer is over it or focus is inside it, and also dismisses with its
control or Escape. An error or warning item is only a pointer to a persistent
inline notice that carries its key, is silent, never times out, and is never
shown without that notice in the page (and never for notices inside an open
`aria-modal` dialog). A result that carries a warning keeps its
success static. The host mounts inside the Booster frame
(`.wrap.ran-booster-admin`, falling back to `#wpcontent`), follows it when
an HTMX swap replaces the frame, and centres on it through CSS alone.
Intent colours use the same design tokens as the Notice and Badge.

Multi-row Transporter Apply and Migration reports, package update progress,
warnings, errors, and recovery details stay inline and durable. Add-on outcomes
delivered through `SignedAdminInteractionFlow::respond()` gain Snackbar
presentation on Booster screens for `success()` and `accepted()` without any
change to the API 3 contract.

Core's source-checkout guidance is a native informational notice with one
dismiss control and no other actions. It is shown to authorized administrators
when automatic Core discovery is disabled for a source checkout, inline below
the Booster shell and in the native notice region on Plugins screens. General
Settings responses refresh its fixed shell slot from fresh policy state; an
unavailable read leaves the existing notice untouched. Dismissing it is saved
per user, as described in `core-self-updates.md`, and is not a Snackbar event.
Global notices and other notice families retain their existing behavior and
remain outside this scoped refresh.

## Required tests

Cover at least:

- exact marker and facade delivery, including mismatch behavior;
- capability and nonce failure before mutation;
- allowlisted request construction and same-origin canonical URLs;
- enhanced success and expected validation failure;
- ordinary no-JavaScript POST/redirect/GET behavior;
- duplicate-submit suppression and local error replacement;
- output escaping and focus behavior; and
- no credentials, secrets, provider responses, exceptions, or filesystem paths
  in outcomes, redirects, logs, or markup.

## Non-goals

This API is not a generic router, command bus, modal system, notification
service, credential broker, renderer registry, background transport, or whole
view replacement mechanism.

General Settings uses three fixed scoped form/target pairs for automatic switch
saves and explicit numeric saves. The feedback adapter accepts only those targets
and the retained legacy full-region target. A matching captured response needs
its success header and newly replaced saved marker; superseded switch intent or
a concurrently changed confirmed snapshot suppresses its success presentation.
The settings controller owns their serialized queue, draft baselines and focus;
these forms do not borrow the other producers' single interaction-state capture.
Discovery refreshes only its existing source-guidance slot, while Hide GitHub UI
refreshes server-rendered shell navigation. Unknown policy reads retain the
existing notice. Detached responses are vetoed before header and OOB processing.
