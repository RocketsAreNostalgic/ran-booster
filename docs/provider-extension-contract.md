# Provider extension contract

> Provider API 17 is the current provider registration contract (`RAN_BOOSTER_PROVIDER_API_VERSION = 17`). External providers require qualification against their exact supported contract and host; earlier API 16 certification does not qualify API 17.

RAN Booster Provider API 17 accepts trusted Git providers, such as GitHub or
Bitbucket, through its late registration action. A provider plugin attaches a
callback from its main plugin file during normal plugin loading. Credential-bearing
providers use one required three-argument factory contract:

```php
add_action(
	'ran_booster_register_providers',
	static function ( \RAN\RepositoryProvider\ProviderRegistry $registry ): void {
		if ( ! defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' )
			|| 17 !== RAN_BOOSTER_PROVIDER_API_VERSION ) {
			return;
		}

		$registry->register_with_credential_store(
			'example',
			static function (
				\RAN\RepositoryProvider\ProviderCredentialStore $credentials,
				\RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
				\RAN\RepositoryProvider\ProviderRegistrationContext $registration_context
			): ExampleProvider {
				return new ExampleProvider(
					$credentials,
					$delivery_evidence,
					static fn (): int => $registration_context->maximum_artifact_bytes()
				);
			}
		);
	}
);
```

Booster defines the integer `RAN_BOOSTER_PROVIDER_API_VERSION` marker before the
registration action can run. The callback must check for exact Provider API 17.
`Requires Plugins: ran-booster` only tells WordPress about the package
dependency; it does not replace this exact runtime marker check or make a
mismatched provider contract safe.
Provider API 17 publishes no logging facade, generic service resolver, Core
container, credential writer, sidecar path or database/deployment repository.
Providers report bounded diagnostics and operation results. Core owns logging
at its call boundaries and never supplies a logger to provider code.
Booster fires the action once on `plugins_loaded` at priority 100, after plugin
files have loaded and before the dashboard, dispatcher, repository picker or
webhook controller is resolved. It then seals the registry. This works whether
the provider plugin file loads before or after Booster because both attach
their callbacks before `plugins_loaded` runs. Registration after sealing fails;
a newly activated provider becomes available on the next request.

`register_with_credential_store()` is the required path for a provider that reads
stored credentials. Booster verifies that the requested code is novel before it
issues three bounded values bound to that registration. The factory must declare
a non-variadic, by-value third parameter typed exactly
`ProviderRegistrationContext`; two-argument, variadic or by-reference context
signatures are rejected before provider construction. Core then verifies that the
returned provider uses the same requested code before atomic registration:

- `ProviderCredentialStore` exposes display-safe `credential_profiles()` and one
  selected/default `credential_material()` read. It has no provider argument,
  write methods, path access or webhook-secret access.
- `AuthenticatedWebhookDeliveryEvidenceReader` exposes
  `latest_authenticated_delivery()` and boolean `has_webhook_profile()`
  readiness for the already-bound provider. It has no provider argument and
  exposes neither the deployment database repository nor general attempt
  history.
- `ProviderRegistrationContext` exposes `maximum_artifact_bytes()` and fresh
  `operation_allowed()` policy. The artifact method lazily resolves
  Core's provider-neutral archive ceiling and returns it as an integer. The lazy resolution preserves
  the existing operation/admission failure boundary: an invalid site override
  does not make plugin bootstrap fatal. The context is not a service locator and
  exposes no container, logger, database, credential writer, sidecar, storage
  repository or other Core implementation service.

A provider that retains the host artifact policy should retain the bounded
supplier and invoke `maximum_artifact_bytes()` only when the relevant archive or
release operation needs the ceiling, not while its registration factory is
constructing the aggregate. Provider API 17 guarantees that the registration
context is part of the credential-bearing factory contract.
The context remains bounded and does not create a generic dependency-injection
seam. Native release update mutation checkpoints are owned directly by Core's
release bridge rather than exposed on `ProviderRegistrationContext`.

Core binds the two provider-specific values and the host registration context
before invoking the factory, so retaining either provider-bound value
cannot cross provider namespaces and the artifact policy does not vary by
provider. Repeated exact credential reads mean an activated credential-bearing
provider is trusted with all credentials saved under its code. Core does not
authenticate the provider publisher, and cannot control private provider logging
or exfiltration after authorized disclosure. The factory and provider
constructor must remain local and non-I/O and must not read either supplied
provider-bound value or resolve the host artifact policy during construction:
provider policy becomes active only after the factory returns successfully.
Validators, discovery clients and archive clients may retain the credential
store and read it after registration; webhook diagnostics may retain the
evidence reader. Those values use Core's live state without receiving its
storage implementations.

Registration failures expose fixed, redacted messages and retain no upstream
exception. A rejected provider publishes neither provider nor policy state, so
the same provider code may be corrected and registered again during the same
registration window.

The current collision and same-vendor coexistence behavior is characterized in
[Provider registration and coexistence](provider-registration-and-coexistence.md).
Provider API 17 rejects an exact duplicate code but does not reserve vendor
aliases, identify two implementations of the same vendor, or merge their
capabilities and state.

### Optional repository-webhook operation

A provider may implement `RepositoryWebhookLifecycle` (alongside
`WebhookNormalizer`) for the exact operation `repository-webhook-management/4`.
This interface exposes only the four closed, callback-URL-matched actions
`upsert`, `check`, `ping` and `delete`. There is no hook ID in the contract, no
separate preflight fitness interface, and no operation dispatcher, callable,
provider client, transport or credential handle in the public contract. Core
presents them as three fixed buttons: Set up, Validate (`check`, followed by
`ping` only when settings match) and Remove (`delete`). `upsert()` never
self-pings; Core calls `ping()` explicitly after a succeeded upsert.

Saved credential IDs are display-safe inputs. The provider resolves their
plaintext only through its already-bound `ProviderCredentialStore` and only
inside the selected fixed call. Webhook management accepts one saved credential
ID (preselecting the repository's sole stored package credential when
applicable). Set up may select one applicable saved signing-secret profile or
request a new repository-scoped secret; only setup and reconfigure receive the
Core-held signing secret.
The fixed management placement also requires `WebhookNormalizer` on that same
aggregate, proving that provider registration supplied the signing policy Core
needs to create and retain webhook profiles. Operation facets without that
policy receive no operation authority. Their setup component stays visible but
disabled, with a provider-configuration notice. The registered base
`RepositoryProvider` contract supplies Branch resolution and archive acquisition;
the helper does not replace either capability.

Immediately before each management call, Core invokes the matching read-only
assessment with the same credential source. The provider must remotely compare
the repository locator with the stable repository ID supplied by Core. Execution
continues only for `supported`, `suitable|unknown` and
`observed|inferred|unknown_by_design` evidence. A mismatch is `insufficient`;
unavailable or stale evidence fails closed before remote mutation. Fitness does
not otherwise grant execution authority, and its one-call budget remains
separate from the fixed management budget.

Core places one fixed repository-row action and selected-repository panel only
when both operation interfaces and `WebhookNormalizer` resolve to the same
registered provider aggregate. The
provider's bounded metadata supplies its code and label; the provider owns
credential use, remote behavior and the bounded plain-text remediation returned
by its operation result. Absent helper capabilities omit their optional setup
component. Partial or incompatible implementations retain disabled controls and
a configuration notice, never operation authority. This placement is
not a capability enumerator, generic form schema, callback registry or provider
HTML seam.

#### Stateless webhook lifecycle (`repository-webhook-management/4`)

`RepositoryWebhookLifecycle` is the successor contract. Core does not call it
yet; it replaces the two interfaces above when Core switches over (#1254). A
provider implements either the version 3 pair or version 4, never both: their
`OPERATION` and `VERSION` constants and their `check()` signatures conflict.
The bundled GitHub provider moves to version 4 together with Core's
switch-over. Each action takes the stable repository ID, the repository, Core's
callback URL and one saved credential ID:

- `upsert` creates the hook when none matches, or updates the single matching
  hook to Core's settings and signing secret. It is the only action that
  receives the secret. It succeeds only after a readback confirms the settings,
  with delivery `configured_pending_delivery` and code
  `configured_pending_delivery` for a created hook or
  `repaired_pending_delivery` for an updated one. It never requests a ping
  itself; Core calls `ping` when it wants one.
- `check` is Validate's read-only readback. One matching hook succeeds only when
  every configuration value is `matched` or `mismatched`; any `unknown` value
  fails. No matching hook succeeds with delivery `absent`.
- `ping` asks the provider to ping the single matching hook. Success with code
  `ping_requested` means the request was accepted, not that a delivery arrived.
  No matching hook returns `RepositoryWebhookOperationResult::absent( 'hook_absent', ... )`
  (state `succeeded` with delivery `absent`), consistently with `check`. A
  provider with no remote ping endpoint fails at once with its own code and
  remediation, without contacting the remote.
- `delete` removes the single matching hook. Success requires delivery `absent`,
  proven by a readable hook list without a match, so a hook that was already
  gone is a success.

Before it lists or changes any hook, every action that contacts the provider
confirms remotely that the repository still resolves to the stable repository
ID. It fails with `repository_identity_mismatch` on a mismatch, or with a
provider-owned code when the repository cannot be read; either way no hook is
read or changed and no secret is sent. The provider then reads the
repository's complete hook list, and an unreadable, invalid or incomplete list
fails.

There is no hook ID in the contract. A hook matches only when its configured
delivery URL is byte-for-byte identical to the callback URL Core supplies;
providers must not normalize case, trailing slashes, default ports, query order
or encoding. A plain-permalink `?rest_route=` route or an explicit non-default
port therefore matches only in exactly the form Core sends. More than one
matching hook fails with code `matching_hooks_ambiguous`. A hook ID in a result
is informational; Core never stores it or passes it back.

Every refusal before a remote change has state `failed`, never `ambiguous` or
`partial`, because Core releases a signing secret it created for the attempt
only after a `failed` result. Once a remote change is attempted, an unconfirmed
outcome is `partial` or `ambiguous` unless the provider proves that no remote
change remains or that it was undone.
Results reuse `RepositoryWebhookOperationResult` with its existing bounds and
also expose type-safe static named factories (`configuration()`, `created()`,
`repaired()`, `confirmed()`, `drift()`, `absent()`, `ping_requested()`,
`failed()`, `partial()`, and `ambiguous()`) that enforce valid
state/code/configuration/delivery combinations by construction alongside the
preserved 7-argument constructor. No
action reports `verified`: only an authenticated inbound delivery verifies the
signing secret. There are no read-only assessment methods; a credential that
lacks webhook permission fails the action itself with the provider's bounded
remediation. Interface attributes are not inherited, so implementations must
repeat `#[\SensitiveParameter]` on the signing secret.

### Failure text screening

Core screens provider-authored text with one shared screener,
`RAN\UpdaterSupport\V1\FailureText` from `rocketsarenostalgic/updater-support`, never with a Core
copy of its rules. It screens the whole text before bounding it and drops a
rejected text whole; it never redacts or truncates. Core uses it by mode:

| Mode                                        | Core sink                                                                                                                                                                                                                                                            |
| ------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `display( $text, $max )`                    | `ProviderDiagnosticResult` message and remediation (512), `InvalidCredentialInput` message (512), `RepositoryWebhookOperationResult` remediation (255), the webhook controller (255) and the release workflow result text (512) |
| `identifier( $text )`, `commit_id( $text )` | `BoosterLogger` closed ids and commit ids                                                                                                                                                                                                                            |
| `strict( $text, $max )`                     | `BoosterLogger` string values that are not ids                                                                                                                                                                                                                       |

`display()` takes curated sentences only: printable ASCII with none of the
following, anywhere in the text: `/`, `\`, `@`, `=`, `<`, `>`, `&`, `;` or `?`
attached to the next word, a colon attached to the next character (so `key:value`
and `https://` both go; a clock time such as `12:00:00` is allowed from support
beta.7), `%xx` escapes, `|`, `~`, backticks, brackets and braces, `ghp_`-style
token and key prefixes, digest words, a run of 25 or more letters or digits, a
run of 16 or more hex digits, and a word that mixes letters and digits at length.
Write fixed provider remediation in plain ASCII words and do not quote token
prefixes such as `ghp_` or `github_pat_`. A provider never passes echoed remote
text, a `WP_Error` message or an exception message. A rejected value is dropped
and Core falls back to its own copy: an `InvalidCredentialInput` keeps its
reason and shows Core's copy for that reason, and webhook remediation is emptied
without discarding the confirmed operation facts.

#### What `display()` no longer catches compared with the old Core screens

The old Core screens dropped a credential word followed by `:` or `=`.
`display()` is by policy for fixed Core and provider-authored sentences, so it
does not treat prose about credentials as a credential. These therefore pass:
`token: x`, `secret: hunter2`, `password: hunter2`, `api_key: abc`,
`signature: abc`, `Private-Token: x` (in any letter case) and a lowercase
`Bearer abcdefgh`. The header names `Authorization:`, `Proxy-Authorization:`,
`Cookie:`, `X-API-Key:` and `X-Auth-Token:` are dropped from support beta.6 and
later. `strict()`, used for the logger's free values, drops a credential word
beside any other text. This is an accepted trade-off: never pass echoed remote
text to a `display()` sink.

`ProviderDiagnosticResult::is_safe_text()` was a public static method and is
removed. Callers compare `FailureText::display( $text, $max ) === $text`.

Core-owned technical identifiers do not use `FailureText`. The Troubleshooting
installation report shows a provider code, algorithm id, version, commit id or
`RAN\...` class name only when it fits a fixed grammar for that field, and shows
`Unavailable` otherwise. `BoosterLogger` matches package slugs, notice codes,
the correlation id, exception classes and codes, and state transitions against
local shapes, because they are not failure text.

Core's own translated copy does not pass through `FailureText`. It is shown
through Core's own escaped output and may use any Unicode punctuation. Only text
that a provider supplied reaches these sinks.

### Retired release workflow management capability

The pre-1.0 optional `RepositoryReleaseWorkflowManagementV3`/`V4` workflow
provisioning contracts and Core's automated workflow-provisioning helper
(`ReleaseWorkflowControls`) were retired before 1.0 (#1252). Core now renders a
read-only standalone tag-triggered `.github/workflows/release.yml` onboarding
snippet for GitHub root packages in package settings → Releases, with no remote
workflow-write capability on providers.

Provider API 17 is the current registration marker (`RAN_BOOSTER_PROVIDER_API_VERSION = 17`).
Providers must check this exact marker before loading their implementation.
Earlier API 11–15 providers remain unregistered; there is no compatibility
shim. The registration factory receives three arguments.
Add-on API 18 and Admin Interaction API 3 are separate connected boundaries.

Check and remove deliberately receive Core's canonical callback URL as well as
the recorded hook ID. This is the minimum input needed for the provider to
prove that the exact remote hook is owned by the selected Core target before
readback or mutation; the URL is not a configurable transport seam.

#### Management presentation

Core owns one fixed administration form and operation route for providers whose
single registered aggregate implements both webhook operation facets and the
signing-policy normalizer. Core derives only
the bounded provider code and label from metadata; providers cannot supply
fields, HTML, callbacks or route behavior. The fixed host owns authorization,
credential-source choice, result bounds, passive `last_verified_at` delivery
timestamps and minimal Booster-created signing-secret provenance, while the
provider facet owns credential use, remote behavior and bounded plain-text
remediation. Core publishes no renderer registry, callable transport, generic
dispatcher or raw credential handle.

`RepositoryWebhookOperationResult` admits only bounded, closed, non-secret
evidence. `upsert()` establishes `configured_pending_delivery` or
`repaired_pending_delivery`, never delivery verification. `delete()` confirms
success only after reading a complete hook list with no callback-URL match
(`delivery: absent`). Providers must preserve the documented call, byte and
timeout ceilings in the
[fitness characterization](characterization/provider-owned-repository-webhook-fitness.md).

Core serializes each target's assisted operations with a nonblocking advisory
database lock keyed by provider code and stable repository ID. The lock has no
table, option, file or durable record; contention fails before local or remote
mutation. If explicit release is uncertain, primary failed, ambiguous, partial
or confirmed-absence evidence is preserved; only an otherwise successful
non-absence result becomes `operation_lock_release_failed`. A sole existing
endpoint found during setup is not adopted because
its signing secret is unreadable. The result is recovery-required and omits the
hook ID so it cannot seed a later assisted removal; only explicit reconfigure
may replace that secret.

### Optional webhook intake reasons

`WebhookRejected( $status_code, $safe_message, ?string $reason = null )` and
`WebhookEnvelope::ignored( ?string $reason = null )` accept only exact members of
`WebhookRejected::REASONS`; `get_reason()` returns that closed value or null.
Existing reasonless providers keep generic `rejected` / `ignored` diagnostics.
Unknown values are dropped whole, before any normalization or truncation. No
Provider API version changes. Providers supply observed classifications only;
Core does not infer payload or ignored-event causes from messages.

Core verification supplies `verification_scheme_unsupported`,
`signature_missing`, `signature_malformed`, `signature_mismatch`,
`timestamp_expired`, `delivery_replayed`, `secret_store_unavailable`,
`profiles_missing`, `profile_invalid`, `profiles_over_limit`, `secret_invalid`,
`scope_mismatch` and `request_too_large`.
Normalizers may carry `payload_invalid`, `ignored_type`, `ignored_ref`,
`ignored_deletion` or `ignored_zero_commits` when actually observed.
`probe_verified` describes successful probe verification. These Core webhook
codes are separate from the frozen `ProviderFailure` vocabulary.

Only the processor's final response boundary emits the diagnostic. HTTP
status/body, signing, scope and admission authority are unchanged, except that
`secret_store_unavailable` answers 503 `Webhook processing is temporarily
unavailable.` so the host retries.
Core also observes `provider_not_found`, `event_fanout_exceeded`,
`delivery_conflict`, `database_unsupported`, `capacity_exhausted`,
`storage_failure`, `configured_ref_refused`, `invalid_request` and
`processing_failure` at that boundary. Storage reasons come only from the
corresponding typed failure and predicates; other exceptions remain generic.
Configured refs and other request details never enter the observation.

Observations require an already active temporary capture and are sampled at
most once per five seconds, shared with ordinary capture writes. They do not
start capture or enter the native PHP log.

Activity records only the refusals an operator can fix:
`secret_store_unavailable`, `profile_invalid`, `profiles_over_limit` and
`secret_invalid`, as a `webhook.delivery` entry with status `rejected`, reason
`webhook.rejected.<code>` and the provider as its subject, at most once per
provider, reason and UTC hour. Any sender can cause the other refusals, so they
never reach Activity, and a payload's repository is never recorded.

### Extension surfaces and PHP namespace boundaries

Booster separates three distinct extension surfaces so third-party authors know
which seam to target:

- **Open Repository Providers (`ProviderRegistry` / `ran_booster_register_providers`):**
  Community and third-party Git providers register here and appear directly as
  provider pages and package sources in Booster.
- **Bounded Add-on Dashboard Tabs (`AdminAddOnRegistry` / `ran_booster_register_admin_tabs`):**
  Trusted add-ons register one bounded top-level tab rendered inside Core's
  administrator-checked shell context.
- **Core's closed first-party Extensions catalog (`Booster::extension_declarations()`):**
  Core's curated list of official first-party extensions for in-plugin discovery
  and self-update metadata; it is not an open registration surface for
  third-party plugins. Core omits the third-party provider trust warning only
  for the bundled GitHub provider and verified first-party catalog extensions
  (matched on provider code, active plugin file and claiming plugin directory,
  and exact registered implementation class); all other external providers and
  external GitHub replacements display a per-administrator dismissible
  supplier-bound trust banner on provider pages plus point-of-action reminders
  in credential, package, and Blueprint review flows.

External plugins must depend only on Booster's public PHP contract namespaces
and must never extend, instantiate, or bundle unprefixed Core-private
namespaces:

| Classification | PHP namespace | Contract boundary |
| --- | --- | --- |
| **Public (excluding `@internal` declarations)** (safe to implement / consume) | `RAN\RepositoryProvider\*` | Repository provider contracts, metadata, capabilities, and bounded DTOs. |
| **Public (excluding `@internal` declarations)** (safe to implement / consume, WP-free) | `RAN\Extension\*` | WordPress-free shared extension metadata (`ExtensionMetadata`) with zero imports from `RAN\Admin\*` or `RAN\RepositoryProvider\*`. |
| **Public (excluding `@internal` declarations)** (safe to implement / consume) | `RAN\Provider\*` | Base provider capability marker contracts (`ProviderCapability`). |
| **Public (excluding `@internal` declarations)** (safe to implement / consume) | `RAN\AddOn\*` | Public add-on facades and DTOs (Portability, Release Tracking). |
| **Public (excluding `@internal` declarations)** (safe to implement / consume) | `RAN\Admin\AdminAddOn*` | Documented add-on dashboard tab contracts (`AdminAddOnRegistry`, `AdminAddOnTab`, `AdminAddOnContext`) and `RAN\Admin\Interaction\*` facades. |
| **Private to Core** (must NOT extend, instantiate, or bundle unprefixed) | `RAN\UpdaterSupport\V1\*` | Core-bundled updater support helpers; external plugins must prefix any bundled copy at build time. |
| **Private to Core** (must NOT extend, instantiate, or bundle unprefixed) | `RAN\BoosterGitHubProvider\V1\*` | Core-bundled GitHub provider implementation. `ProviderRegistry::supersede_github()` rejects any external provider whose class lives in `RAN\BoosterGitHubProvider\*` at runtime. |
| **Private to Core** (must NOT extend, instantiate, or bundle unprefixed) | `RAN\WPBranchUpdater\*` | Core-bundled branch updater runtime. |
| **Private to Core** (must NOT extend, instantiate, or bundle unprefixed) | `RAN\WPReleaseUpdater\*` | Core-bundled release updater runtime. |
| **Private to Core** (must NOT extend, instantiate, or bundle unprefixed) | `RAN\Internal\*` | Core internal container and composition plumbing. |

External `gh` replacement plugins registering via `supersede_github()` must live
under their own root namespace (for example `RAN\BoosterGitHubPlus\V1\*` or a
vendor-owned root) and prefix any shared vendor helpers at build time so
WordPress plugin load order never causes PHP autoloader collisions with Core.

## Required provider surface

Every provider implements `RepositoryProvider`. That contract directly requires
metadata, a bounded diagnostics object, repository resolution and immutable
archive preparation: every registered provider therefore has a useful manual
install/update path. Metadata supplies an open, stable `ProviderCode`; IDs start
with a lowercase ASCII letter and may be followed by up to 31 lowercase ASCII
letters, digits or hyphens.
The built-in page IDs `overview`, `documentation`, `troubleshooting` and
`portability` are reserved.

Provider admin metadata is rendered directly after construction, so its typed
constructors enforce the display-safety boundary. Labels are limited to 160
bytes, summaries to 2,000 bytes, and placeholders, descriptions, webhook
guidance and optional `ProviderSetupMetadata` credential hints
(`credential_example` and `credential_permission_hint`, both nullable and
defaulting to `null`) to 500 bytes. `ProviderSetupMetadata` also accepts an
optional trailing `releases_documentation_url` (`?string = null`, remaining
`null` for Branch-only providers) validated with the same HTTPS documentation
link rule as `webhook_documentation_url` and `delivery_documentation_url`.
Credential-kind, credential-field and webhook-scope
identifiers retain their lowercase letters, numbers, underscores and hyphens
syntax and are limited to 64 bytes. `CredentialFieldMetadata` accepts `'text'`,
`'email'` and `'url'` input types (rendered as `<input type="text">`,
`<input type="email">` and `<input type="url">`) and an optional trailing
`?bool $host_determining = null` flag identifying fields that determine the
provider's API host; `'url'` fields default to `true` (host-determining) unless
explicitly set to `false`, while `'text'` and `'email'` fields default to
`false`. Required text must be non-empty; optional
text may be empty. All raw display text must be single-line and free of control characters,
including before surrounding whitespace is trimmed. Documentation links are
validated on the raw supplied string (without trimming), limited to 2,048 bytes,
and must use the same strict public HTTPS URL rule as `ExtensionMetadata`
(canonical `https://` scheme, public multi-label DNS hostname with all raw IPv4
and IPv6 literals rejected, valid port `1..65535` when present, no whitespace,
control characters, backslashes, or username/password components); query strings
and fragments are allowed. The
repository URL base remains stricter and permits neither query strings nor
fragments. Providers should treat constructor rejection as a registration-time
metadata error rather than attempting to sanitize unsafe content later.

Each provider translates its visible metadata, including labels, descriptions,
and setup or webhook guidance, through its own distributed plugin's text domain
before constructing metadata. Core projects and escapes that already localized
data but never translates provider copy through the `ran-booster` domain.

### Shared extension metadata (`RAN\Extension\ExtensionMetadata`)

`RAN\Extension\*` is a WordPress-free public contract namespace with zero
dependencies on WordPress, `RAN\Admin\*` or `RAN\RepositoryProvider\*`.
`RAN\Extension\ExtensionMetadata` is one `final readonly` value object shared
across existing registration seams—`ProviderMetadata::$extension` (trailing
optional `?ExtensionMetadata = null`; `ProviderMetadata::to_array()` stays
unchanged) and `AdminAddOnTab::extension()` (trailing optional
`?ExtensionMetadata = null`)—without introducing a new extension registry.

All constructor parameters are optional and default to `null` except
`icon_view_box`, which defaults to `'0 0 24 24'`. Invalid inputs throw
`InvalidArgumentException`:

- `version` (`?string = null`): bounded display version validated on the raw
  supplied string (without trimming) against
  `/\A[0-9A-Za-z][0-9A-Za-z.+_-]{0,79}\z/D`. Leave `null` when an extension's
  version cannot be verified.
- `homepage_url` and `support_url` (`?string = null`): bounded public HTTPS
  URLs validated on the raw supplied string before canonicalizing the `https://`
  scheme—at most 2,048 bytes, no leading/trailing/internal whitespace or control
  characters, no backslashes, no embedded `user` or `pass` credentials, valid
  port `1..65535` when present, and a public multi-label DNS hostname within RFC
  hostname and label bounds (rejecting all raw IPv4 and IPv6 literals,
  `localhost`, `*.localhost`, `*.local`, `*.internal`, `*.invalid`, single-label
  hosts, leading/trailing/empty labels, numeric or non-DNS TLDs, and malformed
  or unvalidatable `xn--` Punycode labels; valid IDNA/Punycode A-labels must
  round-trip cleanly without errors).
- `icon_paths` (`list<string|array{d: string, fill_rule?: 'nonzero'|'evenodd', tone?: 'primary'|'secondary'}>|null = null`):
  nullable so trademark-safe extensions can omit custom artwork and inherit
  Core's category fallback glyph (from Booster's own icon family, Series 0100). When non-null, it must be a
  non-empty list of 1 to 8 path entries totaling at most 4,096 bytes of raw
  supplied path data (counted before trimming). Each entry is either a path `d`
  string (implicitly `'tone' => 'primary'`) or an array with a required string
  `'d'` key, optional `'fill_rule'` (`'nonzero'` or `'evenodd'`) and `'tone'`
  (`'primary'` or `'secondary'`, defaulting to `'primary'`) keys, and no other
  keys. Every `d` value must match `/\A[0-9A-Za-z., +-]+\z/D` with no control
  characters; raw `<svg>` markup is never accepted.
- `icon_view_box` (`string = '0 0 24 24'`): strict square integer box
  `0 0 N N` matching `/\A0 0 ([1-9][0-9]{1,2}) \1\z/D` with `12 <= N <= 512`.
- `primary_color` and `secondary_color` (`?string = null`): strict 6-digit hex
  `/\A#[0-9a-fA-F]{6}\z/D`, normalized to lowercase. CSS expressions, `var()`,
  `url()`, alpha channels, 3-digit shorthand and named colors are rejected.
  Colors are decorative accent inputs only; Core renderers verify contrast
  before applying custom colors and collapse them under `forced-colors: active`.

`ExtensionMetadata` carries no `short_label` property or constructor parameter
under the pre-`1.0` Provider API 17 baseline (providers declare compact labels
via `ProviderMetadata::$label` and add-ons via `AdminAddOnTab::$label`). Do not
pass a `short_label` named argument when constructing `ExtensionMetadata`.

#### Extension icons and branding contract

Core renders all extension icons and identity marks through
`RAN\Admin\Component\AdminIcon` using a self-dispatching three-case color model
backed by WCAG 2.2 non-text contrast verification (`AdminIcon::contrast_ratio()`,
requiring `>= 3.0:1`):

1. **Case 1 — Two-tone custom `icon_paths` (`>= 1` entry with `'tone' => 'secondary'`):**
   When branded rendering is requested, `'primary'` paths use `primary_color` if
   it holds `>= 3.0:1` against WordPress's `#f0f0f1` admin canvas (else
   `currentColor`), and `'secondary'` paths use `secondary_color` if it holds
   `>= 3.0:1` against `#f0f0f1` (else inherit the resolved primary color or
   `currentColor`). Framed `.ran-booster-identity-mark` tiles (`48x48` desktop,
   `40x40` narrow) always
   stay on neutral `#ffffff` stock so secondary paths never blend into a
   matching background. When branded rendering is off, all paths render in
   `currentColor`.
2. **Case 2 — Monochrome custom `icon_paths` (no `'secondary'` entries):**
   Inline `14px`–`16px` marks use `primary_color` when `>= 3.0:1` against
   `#f0f0f1` (else `currentColor`). Framed `.ran-booster-identity-mark`
   tiles use `secondary_color` flat stock with `primary_color` ink when both are
   declared and `contrast_ratio( $primary, $secondary ) >= 3.0`; otherwise they
   stay on neutral `#ffffff` stock with contrast-guarded `primary_color` ink
   (else `currentColor`).
3. **Case 3 — No custom paths (`icon_paths: null`, recommended default):**
   Prefer omitting `icon_paths` (`null`) and supplying `primary_color` /
   `secondary_color` rather than copying Core path strings or shipping
   unlicensed third-party logos. Git providers automatically receive Core's
   two-tone filled `24x24` `git-host` role fallback (painting `secondary`
   before `primary`; Core also keeps a two-tone `migrator` glyph internally for
   Core migrator surfaces, while non-provider `AdminAddOnTab` surfaces
   automatically receive the `extensions` fallback):
   - On `git-host` when `secondary_color` holds `>= 3.0:1` against `#f0f0f1`:
     inline and framed marks render two-tone (contrast-guarded
     `primary_color` or `currentColor` on primary, `secondary_color` on
     secondary) on neutral `#ffffff` framed stock.
   - Else on `git-host` when `primary_color` and `secondary_color` are both
     set, `secondary_color` is `< 3.0:1` against `#f0f0f1`, and
     `contrast_ratio( $primary, $secondary ) >= 3.0`: inline marks render
     single-tone contrast-guarded `primary_color` (else `currentColor`), while
     framed marks render single-tone `primary_color` ink on
     `secondary_color` flat stock.
   - Else on `git-host` (no `secondary_color` or neither contrast check holds):
     inline marks render contrast-guarded `primary_color` (else
     `currentColor`), and framed marks stay on `#ffffff` stock with
     contrast-guarded `primary_color` (else `currentColor`).
   - Non-provider add-on surfaces (`AdminAddOnContext::identity_mark_html()`,
     Documentation chapters, and no-artwork Extensions tiles) receive the
     `extensions` category fallback, which applies contrast-guarded
     `primary_color` inline (else `currentColor`) and applies `secondary_color`
     stock + `primary_color` ink on framed marks when
     `contrast_ratio( $primary, $secondary ) >= 3.0` (else neutral `#ffffff`
     stock + contrast-guarded `primary_color` / `currentColor`).

**Trademark, `forced-colors`, and `128x128` rules:**

- Do not ship unlicensed third-party logos in `icon_paths`. Prefer `icon_paths: null`
  with accessible brand colors (for example `#1f2328` / `#526576` or
  `#1868db` / `#10364e`) so Core renders its own trademark-safe Series 0100
  role glyph.
- Core never renders third-party `ExtensionMetadata::$icon_paths` at `128x128`.
  Curated **Booster > Extensions** cards keep their static `128x128` SVG across
  both inactive and active states; `AdminIcon::extension_tile_markup()` renders
  the Parchment (`#f2efe5`) fallback tile with Core's category glyph and
  contrast-verified footer band (`>= 3.0:1` vs `#f2efe5`, defaulting to
  `#10364e`) strictly when an entry has no curated `image_url`.
- Every emitted SVG is decorative (`aria-hidden="true" focusable="false"`).
  Inline and framed marks take custom colors from CSS custom properties; the
  fallback tile uses SVG attributes. Under `@media (forced-colors: active)`,
  Core's CSS overrides both with `Canvas` / `CanvasText`. Author silhouettes so
  they remain recognizable when collapsed to one color.

**UI surface and pixel-size matrix:**

| Extension kind | Allowed surfaces | Pixel size | Notes |
|---|---|---|---|
| **Git provider** (`ProviderMetadata::$extension`) | Provider overview identity header (`views/provider.php`), Repository & Package Row 2 metadata, provider buttons/links, Documentation sidebar & chapter headings, no-artwork Extensions fallback tile | `48x48` desktop / `40x40` narrow frame (`22px` glyph), `16px` headings, `15px` CTAs, `14px` inline/sidebar, `128x128` fallback tile (no custom `icon_paths`) | Top-level Admin Shell navigation tabs remain text-only. |
| **Non-provider add-on** (`AdminAddOnTab::extension()`) — **3-surface cap** | 1. Add-on's own tab header via `$context->identity_mark_html()`; 2. Documentation chapter sidebar (`14px`) & chapter `<h3>` (`16px`, matched by optional `add_on_slug` or chapter `id === add_on_slug`); 3. No-artwork Extensions fallback tile (`128x128`, no custom `icon_paths`) | `48x48` desktop / `40x40` narrow frame (`22px` glyph), `14px` / `16px` Documentation chapter icons, `128x128` fallback tile | Top-level Admin Shell navigation tabs remain text-only, and Core injects no unsolicited banner into add-on tabs. |

**Feature detection:**

Neither `ExtensionMetadata` `'tone'` path entries nor
`AdminAddOnContext::identity_mark_html()` has its own API version, so check for
both with:

```php
if ( method_exists( \RAN\Admin\AdminAddOnContext::class, 'identity_mark_html' ) ) {
	// Safe to pass 'tone' => 'secondary' in ExtensionMetadata::$icon_paths
	// and call $add_on_context->identity_mark_html() in the add-on tab header.
}
```

In Troubleshooting (`RAN\Troubleshooting\InstallationFacts::components()`),
Core resolves each admitted component's runtime `Version` with one deterministic
precedence order:

1. the catalogued WordPress plugin header (`get_file_data()`) when Core knows
   the installed plugin file and its header matches the bounded display-version
   grammar `/\A[0-9A-Za-z][0-9A-Za-z.+_-]{0,79}\z/D` (`SupportReport` still
   applies its own stricter `InstallationFacts::version()` sharing policy);
2. else the extension's validated runtime `ExtensionMetadata::$version` (from
   `ProviderMetadata::$extension?->version` or
   `AdminAddOnTab::extension()?->version`), preserved verbatim without
   narrowing valid Composer pretty versions such as `dev-main`;
3. else `'Unknown'`.

Admin metadata may include an ordinary `ProviderNavigationPlacement`. Its group
is `git-host` or `other-provider` and its slot is an integer from 1 through
10,000. These values are provider-declared ordering metadata, not reserved
GitHub or Bitbucket privileges. Providers without an explicit placement sort in
the `other-provider` group at slot 10,000; equal placements are ordered by the
stable provider code.

Provider metadata supplies concise setup and webhook guidance; it does not
register or render a full add-on guide. A provider add-on that contributes
non-interactive documentation attaches separately to the provider-specific
structured WordPress filter:

```php
add_filter(
	'ran_booster_documentation_sections_after_provider_' . $provider_code,
	$callback,
	10,
	3
);
```

That callback belongs to the
[WordPress-native administration composition contract](admin-composition-contract.md),
not the Provider API. It receives the current structured section list,
canonical Documentation URL and administration scope, not the provider
registry or provider implementation.

Documentation groups those articles under one chapter per registered provider,
using the provider's existing ordered metadata. Articles from the provider hook
remain directly after the Core guide; supplying a `chapter` field cannot move
them to another provider or a custom chapter. The optional fourth callback
argument remains the exact registered metadata object, not reconstructed
identity. General three-argument callbacks remain compatible.

An extension that also needs an independent chapter uses the chapter-definition
filter and the general article filter described in the
[Documentation chapters contract](admin-composition-contract.md#documentation-chapters).
That is a one-level administration composition extension, not a new provider
capability or a provider-admission change.

When a provider or other add-on pauses itself on a Booster version mismatch, it
does not register and its Documentation chapter or sections are not rendered.
When Booster is active, the add-on's paused notice should link to Core's
reserved `#ran-booster-fix-addon-paused` entry on **Booster → Documentation**
(`admin.php?page=ran-booster&tab=documentation#ran-booster-fix-addon-paused`).
Paused notices should always keep brief standalone recovery guidance — both when
Booster is inactive (omitting the Documentation link because that screen does
not exist) and when running alongside an older Core version that predates
`#ran-booster-fix-addon-paused`.

Repository locators are provider-owned opaque strings. Booster preserves their
accepted bytes, rejecting all-whitespace values, control characters and values
longer than 512 bytes, but does not impose an `owner/repository` shape.
`resolve_repository()` must return a
`RepositoryDescriptor` containing the provider code, canonical locator, stable
provider repository ID, privacy, default branch, selected credential ID and a
single safe package slug for the initial WordPress installation. Stable
repository IDs and package slugs are limited to 191 bytes. Providers with
nested namespaces may therefore accept locators such as
`group/subgroup/package` without core changes.

Lookup, browse and archive-reference inputs are receiver-bound and therefore do
not repeat the selected provider code. Core selects one registered provider
before constructing them. `RepositoryLookupRequest` accepts an optional trailing
`?float $timeout = null` (positive finite seconds up to
`RepositoryLookupRequest::MAX_TIMEOUT_SECONDS = 30.0`) so `ProviderDiagnostics`
and other budgeted callers can pass a call-budget timeout directly through
`resolve_repository()`. Provider identity remains mandatory on descriptors,
webhook events and stored package/deployment data because those values cross
back into provider-neutral Core. Core rejects a descriptor whose provider does
not match the selected aggregate; add-ons must not dispatch these input values
to a provider without first selecting it through `ProviderRegistry`.

The provider package slug is transient: Booster uses it only to relocate and
find the package during initial installation. Managed plugin updates derive the
slug from the installed WordPress plugin file; managed theme updates derive it
from the installed stylesheet. The package table persists the provider code,
opaque locator and stable repository ID, not a provider-specific slug or legacy
host alias.

Archive preparers must return an HTTPS URL with a host and without URL
userinfo or fragments. Providers must not place reusable credentials,
authorization material or long-lived secrets in archive URLs, including query
parameters. Booster applies this generic safety floor before streaming the
archive into its private preflight file; WordPress receives only that verified
local file. Providers remain responsible for any stricter origin, path and
signed query policy required by their service.

Provider API 17 owns shared helpers for ordinary vendor implementations:

- `GitReferenceSyntax::is_valid_named_reference()` applies Core's bounded generic
  branch/ref syntax check without assuming a particular hosting vendor.
- `AuthenticatedPreparedArchive` implements `PreparedArchive` and owns the
  one-request authentication, redirect scrubbing, current-head verification and
  cleanup lifecycle. Its optional authorizer is consumed only for the exact
  archive URL, and reusable authorization must not survive a redirect.
- Composable, trait-free helpers under `RAN\RepositoryProvider\Support\*`
  depend directly only on PHP stdlib, WordPress HTTP primitives and public
  `RAN\RepositoryProvider\*` contracts—with no direct Core-internal imports
  (those public contracts themselves transitively reference
  `RAN\Provider\ProviderCapability` and `RAN\UpdaterSupport\V1\FailureText`)—so
  bundled and external providers share one implementation of bounded transport
  and state-machine invariants. `RAN\RepositoryProvider\Support\*` is versioned
  strictly under `RAN_BOOSTER_PROVIDER_API_VERSION` (with no separate SDK
  version constant and no separate Composer package): under the same
  `RAN_BOOSTER_PROVIDER_API_VERSION`, additive SDK changes are new classes or
  new methods only (detectable via `class_exists()` and `method_exists()`);
  changing any existing method signature, including adding an optional
  parameter, bumps `RAN_BOOSTER_PROVIDER_API_VERSION`. Core also defines
  `RAN_BOOSTER_VERSION` (synchronized with the `Version:` plugin header via
  Release Please) for diagnostics, display, and informational reporting only;
  extensions must continue gating compatibility and conditional feature loading
  on the four API version constants (`RAN_BOOSTER_PROVIDER_API_VERSION`,
  `RAN_BOOSTER_ADDON_API_VERSION`, `RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION`,
  and `RAN_BOOSTER_PORTABILITY_API_VERSION`) plus `class_exists()` /
  `method_exists()`, never `version_compare( RAN_BOOSTER_VERSION, ... )`.
  - `OperationRefused` — typed `RuntimeException` thrown when Core's fresh
    `operation_allowed` guard refuses execution (propagated past generic catches
    in `PaginatedBrowser` and `StatelessWebhookLifecycleRunner`).
  - `BoundedHttpClient` — HTTPS origin allowlisting (with immutable
    `with_allowed_origins()` and `extract_https_origin()`), `redirection: 0`,
    `reject_unsafe_urls: true`, bounded `limit_response_size` (paired with
    `get_maximum_response_bytes()` on browse/branch requests), case-insensitive
    validated headers, `request_json()`, `request_conditional_json()` (`304`),
    `request_no_content()` (`200`/`202`/`204`), `JSON_BIGINT_AS_STRING`, bounded
    pagination helpers (`next_link_url()`, `next_page_number()`), unprefixed
    `RateLimit-*` fallback headers, and closed `WP_Error`/HTTP-status (including
    `402` -> `plan_feature_unavailable` and parameterized `410`) to
    `ProviderFailure` classification without echoing remote response text.
  - `StandardCredentialPolicy` — validates credential kinds, declared fields,
    required values, HTTPS base URLs (with optional clean subpath prefixes) on
    `type: 'url'` fields, `RAN_BOOSTER_[A-Z0-9_]{1,64}` constant names, and
    control characters directly from `CredentialKindMetadata[]`, re-validating
    host-validator return arrays and marking both `$metadata` and `$secret`
    with `#[\SensitiveParameter]` (matching `ProviderCredentialPolicy`).
  - `StandardWebhookPolicy` — parameterized `ProviderWebhookPolicy` and
    `WebhookVerificationSchemePolicy` (`hub-hmac-sha256`, `raw-hmac-sha256`,
    `shared-token`, `standard-webhooks`) auto-including `signature_header` in
    retained headers, enforcing scheme-appropriate secret byte caps (`<= 256`
    for `shared-token`), rejecting sensitive headers and malformed names,
    supporting optional `$owner_from_repository` extraction for nested-group
    providers, scope authorization, and settings URLs. Webhook signing secrets
    are not read from `wp-config.php` constants (`ProviderWebhookPolicy` has no
    constant-resolution methods). Multi-host providers should omit owner-scoped
    secrets and use repository-scoped webhook secrets only until host-aware
    owner scoping lands (#1564).
  - `ArchivePreparationFlow` — runs the three-mode `prepare_archive()` flow
    (`selected_commit`, `expected_branch`, manual `ref`), enforces HTTPS
    allowed-origin verification on prepared URLs and permanent repository-ID
    verification on prepare and `verify_current_head()`, keeps
    `credential_store_unavailable` distinct from `credential_missing`, throws
    `StaleDeployment`, and wires `AuthenticatedPreparedArchive` with
    `operation_allowed` and redirect scrubbing/target bounds whenever an
    authorizer or operation guard is attached.
  - `PaginatedBrowser` — runs bounded browse pagination (`has_capacity()`,
    `MAX_RESULTS`, partial-reason mapping, `public_only` filtering with
    automatic `credential_id` clearing, and case-insensitive
    deduplication/sorting) around one host page-fetch closure.
  - `StatelessWebhookLifecycleRunner` — runs the `RepositoryWebhookLifecycle`
    v4 preflight, verbatim callback-URL matching, mutation, readback,
    `ProviderRequestFailed` classification (`failed()` for pre-mutation / clear
    4xx refusals vs. `ambiguous()` for timeouts, 5xx, and post-mutation
    uncertainty), fail-closed `extra_state`, fixed `'ping_unsupported'`, and
    compensating-delete state machine around host CRUD closures.

Providers may enforce stricter vendor syntax and archive-origin policy. Core's
`AdmittedBranchHostAdapter` downloads the prepared URL into its private local
file and disables automatic redirects. `PreparedArchive` supplies the URL,
resolved ref, final head check and cleanup. `AuthenticatedPreparedArchive`
scopes authorization to the exact first request and removes authorization
before any redirect is followed, including redirects on the same origin. Use
that lifecycle for private archive access.

Core follows at most one archive redirect. The redirect must be HTTPS without
userinfo and is requested without the credential. Core keeps no provider host
list, so a provider must not depend on a longer redirect chain: Core does not
request a second redirect and settles the download as the closed provider
failure for that redirect status.

Historical acquisition is an explicit archive contract, separate from future Branch
tracking. `ProviderMetadata::$archive_api_version` defaults to `1`; Core recognizes
only `1` and `2`. Version `2` promises support for `ArchiveRequest::$selected_commit`,
appended after `progress`. A historical request carries a canonical lowercase full
40- or 64-hex commit, has `ref === selected_commit`, and has no `expected_branch`
current-head constraint. A provider may reject a vendor-unsupported hash length
before credential or network access. GitHub accepts only 40-hex commits.

Core appends the same optional field to `PackageOperation` and `DeploymentRequest`
and preserves it through admission and queued request JSON.
Historical mode retains `PackageOperation::expected_package['branch']` as the
unchanged destination management snapshot. It does not change the saved tracking
branch or infer that installed files already equal the selected commit. Webhook
admission rejects historical requests; webhook expected-head checks are unchanged.

Core requires archive contract `2` and Branch admitted API `2` before historical
provider preparation. Unsupported implementations refuse without falling back to
current head. The prepared `resolved_ref` must equal the exact selected commit;
Core and Branch both check this and retain captured cleanup. Providers must repeat
fresh repository identity, credential/access and exact-commit verification at the
existing final archive verifier even though no current-head constraint is present.
Ordinary version-1 providers, including Bitbucket, keep ordinary Branch operations.

`prepare_archive()` resolves the requested branch, tag or commit exactly once to
an immutable commit and builds the archive URL from that resolved value.
`PreparedArchive::get_resolved_ref()` exposes it to the deployment journal. For an
automatic request with an expected branch, the provider checks the branch while
preparing and supplies `verify_current_head()` to repeat that fixed provider-owned
check immediately before WordPress mutates the package. Manual preparations use
a no-op verification. Provider resolution and head verification are limited to
three 15-second requests in total. For private archives, use the one-request
authorizer and redirect scrubbing described above.

If a provider add-on is deactivated, Booster retains those stored identities
and presents the package as unavailable. It must not substitute another
provider. Deployment and provider actions remain disabled until the same code is
registered again; unlinking the management record remains available.

The supplied `ProviderDiagnostics` object owns a fixed, bounded set of checks
including credential configuration/authentication and repository
reachability/scope. A provider may add a bespoke prerequisite while remaining
within the coordinator's overall check, call and deadline limits. It must use
the same provider client, credential loader, validator and resolver as discovery
and deployment. It returns only `ProviderDiagnosticResult` objects containing:

- `status`: `pass`, `warning`, `fail` or `not_configured`;
- a stable machine code;
- a safe, single-line message; and
- safe remediation text; and
- only for an unexpected caught failure, an optional request-local `Throwable`
  for Core-owned observability.

Core validates the bounded display fields before it logs that request-local
failure at the troubleshooting call boundary. `ProviderDiagnosticResult::to_array()`
omits the failure, so it is never administrator copy, persisted diagnostic
state or a transport value. Expected denial, not-found, rate-limit, invalid-data
and ordinary unavailability outcomes remain typed results without a failure.
Providers receive no logging facade and must not attach upstream messages,
headers, responses or credentials to the safe display fields.

The request permits at most five remote calls and has a monotonic deadline of
ten seconds. Troubleshooting renders at most eight diagnostic rows in total:
five Core-local rows and at most three rows from the selected provider,
including optional webhook readiness. If a provider returns more than the
remaining slots, Core truncates the results and marks the report
`result_limit_exhausted`. Provider code calls `claim_remote_call()` immediately
before each request and passes the returned remaining timeout to its production
client. Raw responses, headers, exceptions and credentials must not be returned.
Supplying the diagnostics object during registration must be a local,
non-network operation; remote work starts only from `diagnose()`.

## Optional capabilities

Repository browsing, credential-form validation and webhook normalization are
separate optional capabilities. In particular, a provider may omit
`WebhookNormalizer`; manual deployment remains available and Push-to-Deploy
fails with the normal unsupported-capability result. A provider that omits
webhooks must also publish no webhook scopes in its admin metadata.

The registered provider object is the provider's open set of optional
capabilities. Each capability is a purpose-specific interface extending
`ProviderCapability`, and Core resolves it by its exact interface name. The
bare marker, the base `RepositoryProvider` interface, concrete classes and
non-marker interfaces are not capability contracts. A provider-owned marker
interface can use the same resolver without a Core branch, but its presence
does not create Core UI, routes or authority. Core does not enumerate
capabilities, negotiate versions, or accept string descriptors; a breaking
change to a published capability interface requires a new Provider API
generation.

`RepositoryReleaseSupport` is the single consolidated optional release
capability (`extends ProviderCapability`). Under Provider API 17, Core owns the
shared `rocketsarenostalgic/wp-release-updater` Protocol 16 integration, archive custody,
inspection, one-shot acquisition, and WordPress native update targets centrally
so providers carry zero updater dependency and implement only four
provider-facing methods on the same registered provider aggregate:

- `expected_update_uri( RepositoryReference $repository ): string` and
  `release_details_url( RepositoryReference $repository, string $tag ): string`
  — local canonical HTTPS WordPress Update URI (preserving host subpaths when
  applicable; standard HTTPS port 443 only with no custom port, matching
  `ran-wp-release-updater` `CanonicalUpdateUri`) and public release-details URL.
- `list_releases( RepositoryReference $repository, array $conditional = array(), bool $asset_binding = false ): array`
  — bounded, read-only remote listing of published releases in Protocol 16 page
  shape (`candidates`, optional `not_modified`, `search_exhausted`,
  `conditional`, `rate_limit`), without downloading any archive. Operational,
  authentication, plan (`plan_feature_unavailable`), rate-limit, or transport
  failures throw `ProviderRequestFailed`; Core translates exceptions into
  Protocol 16 failure envelopes automatically.
  - **Preview (`prerelease`) & Draft semantics:**
    - **Forges with a native prerelease flag (GitHub, Forgejo/Gitea):** treat a
      release as preview when `native_prerelease || SemVer prerelease suffix`
      (`-alpha`, `-beta`, `-rc`, etc.).
    - **Forges without a native prerelease flag (GitLab, Bitbucket):** classify
      preview eligibility strictly from the SemVer prerelease suffix on the
      tag/version.
    - **Unpublished / future releases (`draft: true` on GitHub/Forgejo/Gitea,
      `upcoming_release: true` on GitLab):** always exclude (`release_draft`)
      — never map to `prerelease`.
- `resolve_release( RepositoryReference $repository, string $provider_release_id, ?string $expected_tag = null ): array`
  — resolves one exact release into Protocol 16 descriptor shape
  (`repository_identity`, `release_identity`, `tag`, `prerelease`,
  `details_url`, nullable `commit_identity`, `artifact_filename`,
  `artifact_identity`, nullable `artifact_size`, nullable `artifact_sha256`,
  `assurance_facts` (`publication_immutable` and `provenance_verified`; optional
  legacy keys are ignored), and Hop-1 `download` descriptor with `url`,
  `allowed_origins`, optional `redirect_origins`, optional `max_redirects`,
  optional `headers` (`Accept` and `X-GitHub-Api-Version`), and optional
  `#[\SensitiveParameter]` `authorize` closure). Core downloads, verifies
  measured SHA-256 and package headers, discards temporary bytes on inspection,
  and enforces automatic-update immutability policy (mutable release
  auto-updates are off by default across all environments unless explicitly
  opted in via `RAN_BOOSTER_ALLOW_MUTABLE_RELEASE_AUTO_UPDATES` or the
  address-bound General Settings toggle).
  - **Release download redirect policy (releases only):** Hop 1 is always pinned
    to `allowed_origins` (1–8 exact canonical HTTPS origins, standard port 443
    only). Omit `redirect_origins` to allow redirects to any canonical public
    port-443 HTTPS host (use this when storage or CDN hosts can change or when
    self-hosted servers delegate downloads to separate storage), or supply 1–8
    exact canonical HTTPS origins in `redirect_origins` to narrow redirects to
    fixed hosts (any other target fails closed with `redirect_blocked`). Passing
    an explicit `null` or an empty `redirect_origins` list is refused as
    `package_incompatible` so an accidental empty value never widens access.
    Optional `max_redirects` accepts `0`–`5` and defaults to `5`. On every
    redirect hop, the updater requires a full `https://` `Location` (relative
    redirects are refused), port 443 only, no IP-address hosts, no single-label
    or punycode (`xn--`) hosts, no userinfo, and no host resolving to private,
    reserved, CGNAT (`100.64.0.0/10`), multicast, documentation, or disallowed
    embedded-IPv4 DNS records (even if `http_request_host_is_external` allows
    it). Leaving the Hop-1 origin permanently drops `Authorization`,
    `Private-Token`, `Accept`, and `X-GitHub-Api-Version` for every subsequent
    hop, even if a later redirect returns to the first host. This multi-hop
    policy applies to published release downloads only: tracked-branch archives
    still follow at most one HTTPS redirect without credentials (see
    `prepare_archive()` above), and `ran-wp-release-updater`'s built-in GitHub
    and JSON-manifest sources retain their own explicit allowlists.
  - **Digestless / historical releases:** Providers on hosts with partial or
    historical digest coverage (such as pre-2025 GitHub release assets returning
    `digest: null`) emit `artifact_sha256: null` with
    `publication_immutable: false` and `provenance_verified: false` — admitting
    Manual install, update, and switch via the updater-observed hash while
    keeping unattended Automatic updates blocked by default unless the site
    explicitly opts into mutable release auto-updates via
    `RAN_BOOSTER_ALLOW_MUTABLE_RELEASE_AUTO_UPDATES` or the General Settings
    toggle (corrupt non-null digest strings must still fail closed with
    `digest_missing`).

`RepositoryWebUrlResolver` is an optional two-method `ProviderCapability`
(`repository_web_url()` and `repository_webhook_settings_url()`) for
self-hosted or multi-host providers whose web URLs depend on credential
configuration or repository identity. Implementations must be pure and perform
zero network calls. When a provider implements `RepositoryWebUrlResolver` and
returns `null`, returns an invalid URL, or throws, Core omits the link and
skips Update URI mismatch warnings rather than falling back to
`ProviderMetadata::$repository_url_base` or `ProviderWebhookPolicy`.

*(Legacy custody types `RepositoryReleaseArtifact`,
`RepositoryReleaseArtifactCustody`, `RepositoryReleaseNativeTarget`,
`RepositoryReleaseNativeTargetStatus`, `RepositoryReleaseOneShotAcquisition`,
`RepositoryReleaseCandidate`, `RepositoryReleaseCandidateList`, and
`RepositoryReleaseInspection` are `@internal` to Core.)*

### Optional listing observations

`RepositoryReleaseCandidateList` accepts `array $candidates` plus optional
`mixed $search_exhausted = null` and `mixed $diagnostics = null`. The readonly
fields are `?bool` and `?array`. An absent or invalid search flag becomes
`null`, not `false`. `true` means the bounded search stopped at its limit; it
can return zero or fewer than eight candidates and does not mean every release
was examined.

The constructor accepts the updater wire report, `null`, or exactly:

```text
{scanned_count: int >= 0, dropped_count: int 0..scanned_count,
 drops: list<{release_identity: ?string, tag: ?string, reason: string}>,
 truncated: bool}
```

The wire sample contains exactly `min(8, dropped_count)` rows; `truncated` is
`true` exactly when dropped count exceeds eight. A wire identity is `null` or a
positive decimal string of at most 19 digits. Core projects it away; the
operational candidate identity remains unchanged. Counts are observed listing
rejections, not repository totals; duplicates and return-cap omissions are not
rejections. A 304 supplies no fresh report.

Listing reasons are `release_metadata_invalid`, `release_immutable_invalid`,
`release_publication_invalid`, `release_page_invalid`, `release_draft`,
`tag_not_version` and `prerelease_not_allowed`. Unknown reasons are omitted,
while valid counts survive and the projected sample is marked incomplete.
`digest_missing` is an inspection rejection reason, never a listing reason.
Malformed optional metadata becomes `null` without changing valid candidates.

A tag survives only if its whole original string matches
`\A[A-Za-z0-9][A-Za-z0-9._+-]{0,119}\z` and
`FailureText::strict($original, 120) === $original`. Never trim, decode,
truncate, lowercase or redact first. A rejected tag becomes `null` while its
known reason survives.

The public `normalize_diagnostics($value, projected: true)` revalidates Core's
identity-free display shape at callback boundaries. No listing observation enters
storage, Activity or support export.

### Release failure carriers

- Operational, credential/access, rate-limit, and transport failures during
  release listing, inspection, or acquisition throw `ProviderRequestFailed`
  carrying a request-group `ProviderFailure`. Core alone may use that signal to
  retry a public repository through its separately configured public lookup
  profile. Do not retry or switch credentials inside a provider.
- Domain release rejections during inspection or acquisition throw
  `RepositoryReleaseRejected`, carrying a non-empty, immutable, check-ordered
  list of release-group `ProviderFailure` values (deduplicated by reason, capped
  at `RepositoryReleaseRejected::MAX_FAILURES = 16`). Use
  `RepositoryReleaseRejected::for_reason( string $reason, mixed $source_code = null, ?Throwable $previous = null )`
  for a single rejection or
  `RepositoryReleaseRejected::from_failures( array $failures, ?Throwable $previous = null )`
  when multiple independent header/compatibility checks fail on the same release
  ZIP so Core can report every failed release readiness gate from one check. If
  cleanup of provider-owned bytes fails before Core can take custody, throw
  `RepositoryReleaseRejected::for_reason( 'cleanup_failed' )`.

`RepositoryReleaseCandidate` and `RepositoryReleaseInspection` also carry
tri-state nullable booleans `publication_immutable` and `provenance_verified`
(`true`, `false`, or `null` for unknown), aligning directly with
`rocketsarenostalgic/wp-release-updater`'s shared automatic eligibility evaluation.

Booster Core owns the shared `rocketsarenostalgic/wp-release-updater` Protocol 16 integration
(`ManagedReleaseSourceBridge`, `ManagedReleaseNativeTarget`, and
`ManagedReleaseArtifact`) and maps operation-specific result envelopes into
Core contracts; providers implement only the four-method
`RepositoryReleaseSupport` contract and do not depend directly on
`rocketsarenostalgic/wp-release-updater`. Core establishes WordPress's selected direct
filesystem before invoking release list, inspect, and acquire operations;
bootstrap and source construction remain passive.

`RepositoryReleaseNativeTargetStatus::from_broker_status( mixed $outer, ?callable $candidate_code_mapper = null )`
is Core's shared validator and factory for projecting a neutral release-updater
broker status array onto `RepositoryReleaseNativeTargetStatus`. Malformed
payloads and invalid or throwing mappers fail closed to `active: false` with
`failure_code: 'github_updater_status_unavailable'`.

`ProviderWebhookPolicy::repository_webhook_settings_url( string $locator ): ?string`
optionally maps one provider-owned repository locator to that repository's
stable HTTPS webhook settings screen (return `null` when unsupported). Core
treats locators as opaque, validates the returned URL, and shows plain
repository text when the method returns `null`, throws, or returns an unsafe
URL.

`CredentialValidationResult::valid()` accepts no argument when expiry is not
reported. A validator may instead return bounded expiry metadata:

```php
return CredentialValidationResult::valid(
	CredentialExpiryReport::known( '2026-12-31T23:59:59Z' )
);
```

Use `CredentialExpiryReport::unknown()` only when the provider performed a
successful check but supplied no trustworthy expiry value. Leave the result's
expiry property `null` when the provider does not implement expiry reporting.
Core stores only the normalized UTC timestamp and provider-check time; providers
must never return or persist raw response headers. Provider-reported expiry
takes precedence over Booster's optional manual profile date. A provider that
does not report expiry remains fully compatible and receives the same manual
fallback, row status, and administrator notice behavior.

Core records a result only for the credential that was checked. Before the
provider call it reads the credential's material tag: a random value kept in
the encrypted record and replaced with every new secret, or, for the read-only
constant, an HMAC of the configured value under a key derived from the site's
salts. The automatic-removal deadline is a compare-and-set under the secrets
file lock, so it changes only while the record still carries that tag, and a
provider-reported date can only bring it earlier. The advisory observation is
checked against the tag before each write attempt, but a replacement can still
land between that check and the option write; an observation is therefore
stored under its tag and shown only while that tag is the credential's current
one, so a stale one stays hidden. A stored credential keeps one observation.
The constant keeps observations for up to two tags and drops the least recently
written one when a third arrives, so a request that still holds a rotated value
writes beside the new one rather than over it. If three different values are in
flight at once, the current one can be dropped and stays hidden until the next
validation. Replacement and purge cleanup keep only the observation of the
current material, and a purged credential's tag can never be current again. The
manual date is not tagged, and the purger runs without the updater lock, so
purge cleanup also clears a manual date entered on a reused identifier before
that cleanup runs. A result that is not recorded logs a coded line. A record
saved before tags existed records nothing until it is next saved.

A provider that implements `RepositoryBrowser` receives one public-owner or
one selected-credential `RepositoryBrowseRequest`. It must claim every remote
call from that request, apply its response-size limit and return a
`RepositoryBrowseResult`. It may follow provider-owned opaque pagination only
while the request has capacity. Results stop at the shared 200-item limit; if a
later page fails, the provider returns the already validated rows with one of
the result's fixed partial reasons. Providers must not scan every saved
credential, expose cursors, retry requests or return upstream response text.
The current per-picker budget is five calls and eight seconds, with 256 KiB per
response and 1 MiB across the request.

`RepositoryBrowser::get_public_repository_browse_metadata(): ?PublicRepositoryBrowseMetadata`
allows a provider to opt into credentialed public-owner browsing with one
provider-local access profile ID and declare whether one profile may be
configured as the provider-wide default. Returning `null` indicates that the
provider supports only anonymous public-owner browsing, so Core continues to
send anonymous public-owner requests and rejects forged credentialed-public
requests.

Credentialed public browsing remains public-only. Providers must not return
private descriptors or attach the selected lookup profile to result
descriptors. The profile authorizes only repository browsing and exact
server-side save verification; it is not a durable package credential. During
that exact verification, `RepositoryLookupRequest::$public_only` is `true`.
Providers may use that context to relax a restriction that applies only to
durable private access, but must then reject any private exact result. All
ordinary, Accessible-mode and deployment lookups receive `false`.

`RepositoryBranchLister` is an additive optional capability extending
`ProviderCapability` for listing one resolved repository's branch names through
`list_branches( RepositoryBranchListRequest $request ): RepositoryBranchListResult`.
`RepositoryBranchListRequest` binds one `RepositoryReference` with a required
non-empty stable `provider_repository_id` and enforces the same bounded request
budget as `RepositoryBrowseRequest` (at most five remote calls, an eight-second
deadline, 256 KiB per response, 1 MiB aggregate and 200 results).
`RepositoryBranchListResult` enforces a bounded list of at most 200 unique valid
named Git references (`GitReferenceSyntax::is_valid_named_reference()`), an
optional valid `default_branch`, and an optional closed `partial_reason`
(`limit`, `rate_limit`, `authorization` or `provider`), alongside `is_partial()`
and `is_default()` helpers. Providers without this capability keep free-text
branch lookup only.

Credential-bearing providers implement `ProviderCredentialPolicySupplier` and
return a provider-owned `ProviderCredentialPolicy`. The policy normalizes the
provider's credential kinds and configuration, declares only the deployment
constants that provider understands, and converts those constants into the same
canonical credential record. This keeps the sidecar's file operations atomic
and provider-neutral while preventing unknown provider IDs from reaching file
inclusion or secret decoding. Credential policy lookup during registration is a
local, non-I/O operation. File-backed display and storage checks are Core-only
structural operations. Core revalidates only the selected, non-expired stored
credential under its current provider policy immediately before delivery, and
provider callbacks never run while Core holds the sidecar lock. A displayed
file-backed profile is stored; its provider validity is checked on use.

`ProviderCredentialPolicy::validate_submitted_credential( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] string $secret ): void`
is called by Core for newly submitted or replacement material and for retained
secrets when an edit changes `kind` (providers without extra shape rules
implement it as a no-op); unchanged-kind edits, constant-backed, and imported
credentials continue to bypass this shape check so a later provider-format
change cannot make historical material unreadable. Because PHP does not inherit
parameter attributes from interfaces, provider implementations must repeat
`#[\SensitiveParameter]` on both `$metadata` (whose `configuration` map may
hold provider-defined sensitive fields such as account email) and `$secret` on
`normalize_credential()` and `validate_submitted_credential()`.

Validation may throw `InvalidCredentialInput` with one of three provider-neutral
reasons: `invalid_configuration`, `credential_kind_mismatch` or
`invalid_secret_shape`. Its provider-owned display message must be non-empty,
single-line plain text of at most 512 bytes. Core rejects unknown reasons and
text containing control characters, markup, structured data, paths, credentialed
URLs, authentication/cookie headers, token-shaped values or authorization
material. An invalid bounded failure or any other exception collapses to Core's
one generic administrator-safe message. Core reconstructs an accepted failure
at its secret-custody boundary, so provider exception arguments never cross it.

### Deployment credential constants

Providers that support a `wp-config.php` / environment-variable escape hatch for
immutable deployments or hosts where encrypted sidecar storage is unavailable
follow one canonical cross-provider constant convention:

- **Constant naming (`RAN_BOOSTER_<CODE>_TOKEN`):** Derive `<CODE>` directly
  from the provider's `ProviderCode` in uppercase ASCII with hyphens mapped to
  underscores (for example `RAN_BOOSTER_GH_TOKEN` for `gh`,
  `RAN_BOOSTER_BB_TOKEN` for `bb`, `RAN_BOOSTER_GL_TOKEN` for `gl`, or
  `RAN_BOOSTER_SELF_HOSTED_TOKEN` for `self-hosted`). Core admits declared
  constant names matching `/\ARAN_BOOSTER_[A-Z0-9_]{1,64}\z/D` via
  `ProviderCredentialPolicy::get_constant_names()`.
- **Uniform value shape (`string | array`):** Core's
  `SecretsDocumentCodec::declared_constants()` passes each declared constant's
  value through as `mixed` to
  `ProviderCredentialPolicy::credential_from_constants()`. Providers accept:
  - a non-empty `string` shorthand for simple single-secret tokens; or
  - an associative `array` for structured credentials that pair a secret with
    non-secret configuration (for example, a GitHub fine-grained PAT with
    `owner`, Bitbucket with `workspace` / `email` / `token`, or self-hosted
    GitLab / Forgejo with `base_url`).
- **One constant profile per provider (1.0 invariant):** Each provider projects
  at most one read-only constant overlay under `SecretsFile::CONSTANT_PROFILE`
  (`'constant'`). Sites that need multiple credential profiles for a provider
  manage them in Booster's encrypted Credentials screen.
- **Storage-unavailable readback parity:** When encrypted sidecar storage is
  unavailable, a provider's valid constant profile remains visible in display
  readbacks (`SecretsFile::credential_profiles()` / package credential pickers),
  resolves through `SecretsFile::credential_material( $provider, null )` and
  `SecretsFile::credential_material( $provider, 'constant' )`, and supports
  read-only credential validation with zero sidecar writes, while the
  storage-unavailable notice stays visible and encrypted-storage write actions
  (`Add`, `Edit`, `Delete`) remain gated.
- **Invalid constants (fail closed on use, non-fatal in UI):** When a declared
  constant is defined with an invalid value or shape,
  `ProviderCredentialPolicy::credential_from_constants()` should throw
  `InvalidCredentialInput` with a secret-safe display sentence. Core omits the
  invalid constant from profile projections (`credential_profiles()`,
  `constant_credential_profile()`, expiry reminders, pickers, and saved-profile
  management) so `wp-admin` and saved credentials remain operational, while
  direct constant use (`credential_material()` / `has_available_credential()`)
  still fails closed without falling back to another credential. Core screens
  the `InvalidCredentialInput` message through `FailureText::display()` and
  displays it alongside `wp-config.php` remediation naming the declared
  constant(s) on the provider screen and in Troubleshooting, so constant error
  sentences should make sense outside the credential form. Any other exception
  (or a message rejected by `FailureText::display()`) collapses to Core's fixed
  generic constant-validation sentence.
- **Diagnostics privacy:** Core's Troubleshooting installation facts report
  registered providers' declared credential constant names with boolean
  presence only (`Configured; value withheld` or `Undefined`), never reading or
  exporting constant values, token prefixes, or array keys.

### Provider API host boundary

A provider's API host must either be fixed in provider code (with HTTP
redirects disabled on credential-bearing requests, as in the bundled GitHub
provider) or come solely from credential configuration field(s) marked
host-determining on `CredentialFieldMetadata` (`'url'` fields default to
host-determining unless explicitly declared `host_determining: false`; `'text'`
and `'email'` fields opt in with `host_determining: true`). A provider
must never derive its API host from a repository locator or Blueprint payload.

Core enforces this boundary uniformly at `SecretsFile::save_credential()` using
the host-determining field metadata registered with the provider: editing an
existing credential profile with a blank or omitted secret refuses secret
retention whenever any `host_determining` field is added, removed or altered,
when switching credential kinds if either kind declares `host_determining`
fields, or whenever the provider or kind policy is unregistered and `kind` or
`configuration` changes. The operator must re-enter the credential secret to
save those changes. Editing non-host-determining fields without changing host
settings retains the saved secret as before.

### Transporter credential boundary

Core owns Transporter package and credential selection, password-protected
Blueprint custody, request-local decision parsing, temporary Preview material
and target-side persistence. A matching active provider receives only its
provider-bound selected material for the existing exact-repository verification
request. It receives no archive password, Blueprint parser, source profile ID,
cross-provider credential access, persistence authority or fallback choice.
Provider-native expiry may inform ordinary provider validation, but it is not a
Transporter transfer gate or permission-fitness claim. Local self-destruct
eligibility remains a Core custody decision made before export. Blueprint
package records reject URL-form repository locators (`://` or leading `//`),
and Blueprint credential import never alters an already-saved target
credential's host-determining configuration: importing a carried credential
writes a distinct record with the Blueprint's own secret, reuses an identical
already-imported record unchanged on replay, or refuses on conflict, while
selecting an existing target credential uses that saved record unchanged.

Webhook support remains optional. A webhook-capable provider implements
`WebhookNormalizer`, whose `get_webhook_policy()` returns its
`ProviderWebhookPolicy`. That policy declares the small allowlist of request
headers Booster may retain (`get_retained_headers()`), normalizes provider-owned
webhook scope records and declares any supported deployment constants. Booster
automatically retains the canonicalized header declared by
`ProviderWebhookPolicy::get_signature_header()` in addition to
`get_retained_headers()` (without duplicating an already-listed header), while
still enforcing `WebhookRequest`'s sensitive-header rejection (`authorization`,
`proxy-authorization`, `private-token`, `cookie`, `set-cookie`), canonical header-name rules and
header count/size budgets. Signature ambiguity and semantic header validation
remain inside the provider normalizer. Booster retains no authorization or
unplanned request headers, and it passes only the selected provider's retained
headers to that normalizer.

Webhook signature verification is Core-owned; providers supply no verification
code. A `ProviderWebhookPolicy` may optionally implement
`WebhookVerificationSchemePolicy` to select its verification scheme from Core's
closed set (`WebhookVerificationSchemePolicy::SCHEMES`: `hub-hmac-sha256`,
`raw-hmac-sha256`, `shared-token` and `standard-webhooks`). Policies that do not
implement `WebhookVerificationSchemePolicy` default to `hub-hmac-sha256`
(matching `sha256=<64 lowercase hex>` over the raw body on the header named by
`get_signature_header()`), so existing GitHub and Bitbucket providers require no
changes. Declaring an unknown or unsupported scheme fails closed with an
indistinguishable 401 response and internal `verification_scheme_unsupported`
diagnostic.

- `raw-hmac-sha256`: verifies a raw HMAC-SHA256 digest over the raw request body
  on the header named by `get_signature_header()`, requiring **exactly 64
  lowercase hex characters** (no `sha256=` or other prefix; uppercase hex fails
  closed).
- `shared-token`: compares the header named by `get_signature_header()` in
  constant time (via per-call keyed SHA-256 digests before exact `hash_equals()`
  matching so stored secret lengths cannot leak via timing) against stored
  provider secrets. Accepted tokens and matching secrets must be **32–256
  bytes**, non-blank and free of ASCII control characters (aligned to
  `WebhookRequest`'s 256-byte per-header limit; empty, whitespace-only,
  over-256-byte or conflicting duplicate values on non-Standard-Webhooks headers
  fail closed at `WebhookRequest` with 400 `invalid_request`, while missing,
  malformed, out-of-bounds or non-matching tokens reaching verification fail
  closed with the uniform 401 response). **Security caveat:** `shared-token`
  provides **no payload body integrity and no replay protection**—it
  authenticates only possession of the shared header token.

When a policy declares `standard-webhooks`, it must retain the three Standard
Webhooks v1 headers (`webhook-id`, `webhook-timestamp` and `webhook-signature`)
in `get_retained_headers()`. Core validates `webhook-id` (1–191 printable ASCII
bytes without whitespace, control characters or `.`), `webhook-timestamp`
(canonical non-negative base-10 Unix seconds within ±300 seconds of current
time) and `webhook-signature` (up to 16 space-delimited `<version>,<digest>`
entries, ignoring non-`v1` entries and accepting up to 1,024 bytes on
`webhook-signature` while keeping the 256-byte limit on other headers and the
2,048-byte aggregate cap). Missing, empty, whitespace-only, duplicate or
malformed Standard Webhooks authentication headers within those size budgets
route to the same 401 authentication failure response. Stored signing secrets
for `standard-webhooks` use strict canonical base64 key bytes of at least 24
decoded bytes, with an optional leading `whsec_` prefix stripped before base64
decoding; `SecretsFile::save_webhook()` rejects malformed or non-canonical
encodings before writing, and Core-generated secrets for `standard-webhooks`
providers emit canonical `whsec_` + standard base64 (`+`/`/` with `=` padding).
During inbound verification, Core isolates any unparseable sibling profile so
valid sibling profiles still verify without plaintext fallback, failing closed
with `secret_invalid` only when zero stored profiles decode cleanly (and
`signature_mismatch` when decoded profiles do not match). Core computes
base64-encoded HMAC-SHA256 over
`"{webhook-id}.{webhook-timestamp}.{raw_body}"` against each stored secret,
compares `v1` candidates in constant time (stopping further candidate checks for
a secret once that secret matches), and preserves repository-before-owner secret
priority. Only after both cryptographic signature and timestamp validation
succeed, Core atomically claims `(provider, webhook-id)` in durable
non-autoloaded option storage for 660 seconds so unauthenticated requests cannot
pre-consume or poison a legitimate delivery ID, concurrent deliveries cannot
both succeed, and object-cache flushes cannot clear active claims. Confirmed
pre-commit retryable intake failures (`500`/`503`) release only that request's
claim token via byte-exact CAS so legitimate Standard Webhooks retries can
succeed; admitted, ignored, rejected and uncertain-commit outcomes keep the
claim intact, and replay-store failures fail closed. Invalid, malformed,
expired, replayed and unsupported-scheme deliveries all return the same 401
authentication failure response to the sender.

Core structurally reads webhook profiles for display. Before signature
verification it revalidates only the requested provider's bounded candidate set
under the current webhook policy, outside the sidecar lock. Each provider
stores at most 16 webhook profiles by default; a site may raise the limit with
the integer `RAN_BOOSTER_MAX_WEBHOOK_SECRETS` constant from 16 through a fixed
ceiling of 64, and any other value fails closed to 16. The limit bounds the
unauthenticated verify-before-parse HMAC work. A provider's read-only constant
profile is outside it but still checked, so a delivery costs at most the limit
plus one: 17 by default and 65 at the ceiling. When stored profiles exceed the
active limit, Core refuses additions, and verification answers
`profiles_over_limit` at delivery intake before any provider policy normalizes
stored material (zero material normalizations and zero HMAC checks). Saved
profiles stay readable, editable and removable, and management readers still
resolve them. A stored profile whose scope the provider's admin metadata no
longer lists still counts and stays listed for deletion, but Core offers no edit
for it. A `WebhookNormalizer` that lists no scopes keeps that delete-only list,
with no add, while saved profiles remain. Providers do not own or override the limit.
`new InvalidWebhookInput( InvalidWebhookInput::CAPACITY )` remains valid; Core
rebuilds any provider webhook-input failure with its active limit and
translates the capacity refusal for administrators.

Webhook signing-secret scope codes are universally `owner` or `repository`.
Providers may relabel `owner` for their interface—for example **GitHub Owner**
or **Bitbucket Workspace**—but may not introduce additional logical scopes.

Core's prospective-release facade requires `RepositoryReleaseSupport` before
repository resolution, then maps bounded typed candidate values to the response.
Its `supported_provider_codes()` and `one_shot_provider_codes()` projections
check registered providers against `RepositoryReleaseSupport`; they are not
restricted to GitHub. The projection does not resolve a repository, read
credentials or make a remote request. Core rejects prospective requests with
`unsupported_provider` when `RepositoryReleaseSupport` is absent.

For an already managed branch package, Core resolves `RepositoryReleaseSupport`
for the protected preflight that precedes a source transition. The provider owns
candidate ordering, remote calls, credentials and archive inspection. Core
inspects at most two of the eight listed candidates, falls through only for
package incompatibility, checks exact release identity, tag, version, channel
and installed package identity, computes the version relationship, and performs
its own source-revision CAS.

The physically separate conformance plugin in
`tests/fixtures/ran-booster-fixture-provider/` registers a novel provider ID,
supplies a provider-owned diagnostics object, resolves a nested repository
locator, saves and validates its own credential through the provider-bound live
sidecar, prepares an archive and deliberately omits repository browsing and
webhooks. `tests/RepositoryProvider/ExternalFixturePluginTest.php` exercises the
contract without loading the fixture as core code, while
`tests/WordPress/fixture-provider-smoke.php` proves both plugin load orders,
package-form presentation, selected-provider diagnostics and explicit
unsupported-capability behavior in WordPress. The fixture is excluded from the
runtime release archive and requires no provider-name branches in Booster,
GitHub or Bitbucket code.

The RAN-maintained GitHub implementation now lives in the independently maintained
Composer package `rocketsarenostalgic/booster-github`. Booster pins and bundles an
immutable released version, but the package still enters the host through this
public provider boundary. Bundled versus external is therefore a distribution
choice, not a separate capability or authority model.

The two composition roots are deliberately not identical. Booster's bundled
factory supplies its fail-closed host wrapper around the current release-updater
registrar and the lazy artifact-limit supplier exposed by
`ProviderRegistrationContext`. The wrapper validates registrar callability and
returned handles while forwarding the current updater argument vector unchanged.
A physically separate wrapper instead owns its release-updater dependency and
receives the required registration context directly before retaining host artifact
policy. Both paths construct the same released `GitHubProvider` aggregate and
expose the same provider capability contracts; neither path receives the Core
container, private storage, credential writer, logger or other implementation
service.

`tests/RepositoryProvider/GitHubExternalExtensionParityTest.php` and
`tests/fixtures/ran-booster-github-provider-extension/` are the maintained
pluginisability proof. They load the provider and updater from a physically
separate extension tree, exercise registration, browsing, archive composition
and richer optional capabilities, prove configured artifact-limit parity, and
verify that Booster self-update does not depend on the GitHub provider being
active.

## Reporting failures so Core can show them

Providers have no logger and never write to the administrator. A provider
reports a failure as a closed reason plus typed facts, and Core chooses the
copy and does all logging. This section is the contract for provider authors
(for example a GitLab plugin) on what to report, where to put it and what Core
does with it.

### The failure value

`RAN\RepositoryProvider\ProviderFailure` is a final, immutable value. It
carries a closed reason, typed facts and an optional screened diagnostic code.

```php
new \RAN\RepositoryProvider\ProviderFailure(
	reason: 'rate_limited',          // required, one id from the vocabulary below
	http_status: 429,                // optional int, 100 to 599
	retry_after: 60,                 // optional int seconds, 1 to 86400
	reset_at: 1767225600,            // optional int Unix timestamp
	credential_expires_at: null,     // optional UTC string, Y-m-d\TH:i:s\Z
	source_code: 'abuse_detected'   // optional documented source code
);
```

The constructor throws `InvalidArgumentException` for an unknown reason or a
value outside its range. That is a programming error in the provider, so
construct failures from constants and parsed integers, never from remote text.

`ProviderFailure`, `ProviderRequestFailed`, and `RepositoryReleaseRejected` are
part of Provider API 17. Construct failures from closed reason constants and
typed integers:

```php
throw new \RAN\RepositoryProvider\ProviderRequestFailed(
	new \RAN\RepositoryProvider\ProviderFailure( reason: 'repository_not_found_or_no_access', http_status: 404 )
);
```

### Optional source code

A provider may pass the source's documented error-code field unchanged as
`source_code`. Core keeps it as a diagnostic reference in the common failure
logs; the closed reason still controls behavior and copy. Core uses existing
provider and operation or step context for the source label. A provider may use
a dotted origin such as `api.abuse_detected` or
`wp_http.http_request_failed` when relaying another source's code; Core does
not parse or verify the prefix.

Only original strings of 1–64 ASCII bytes matching
`[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*` are considered. Core also applies both
shared identifier and strict secret-text screens to the whole original. Unsafe
or wrong-type values are silently omitted, without trimming, conversion or
truncation. The strict screen conservatively omits some plausible codes, such
as `token_expired`. Supply documented codes only, never messages, headers,
bodies, request IDs, credentials or other identifiers. Do not infer a code
from a status or exception.

Activity can retain the screened `source_code` reference for failed credential
validation and matching pre-mutation branch provider failures; allowlisted
support-report log entries project only the closed public `source_code`
vocabulary (omitting unlisted values even when they pass screening), while
non-log report sections exclude `source_code`.

When no `ProviderFailure` is present, some Core consumers derive a reason from
the integer code (see [Legacy codes](#legacy-codes)). This loses distinctions that share a
code and cannot recover retry or expiry facts. The picker and package-save
notices keep their existing status copy for a plain exception; they use the
reason copy below only for an explicitly carried failure.

### Reason vocabulary

The vocabulary is closed. A provider uses only these ids; the constructor
rejects any other. It refines the coarser
`ReleaseFailure` codes of the release updater (see
[Updater correspondence](#updater-correspondence)).

Typed facts are listed where they apply. "Core shows" paraphrases the copy
available to consumers of `message()`; not every consumer displays it.

| Reason                              | Use when                                                                                                                | Typed facts                                | Core shows                                                         |
| ----------------------------------- | ----------------------------------------------------------------------------------------------------------------------- | ------------------------------------------ | ------------------------------------------------------------------ |
| `credential_missing`                | The request needs a credential and none is selected or saved                                                            | None                                       | No credential is saved for this request.                           |
| `credential_store_unavailable`      | The provider could not read stored credential material                                                                  | None                                       | Booster could not read the saved credential.                       |
| `credential_format_invalid`         | Saved material has a shape this provider never accepts; nothing was sent                                                | None                                       | The saved credential is not in a format the provider accepts.      |
| `credential_rejected`               | The host answered that authentication failed                                                                            | `http_status` 401                          | The Git provider rejected the credential.                          |
| `credential_expired`                | The host says the credential has expired                                                                                | `credential_expires_at` if known           | The credential has expired, with the date when known.              |
| `permission_denied`                 | Authenticated, but the credential lacks scope or access for this action                                                 | `http_status` 403                          | The credential lacks permission for this request.                  |
| `rate_limited`                      | The primary rate limit is exhausted                                                                                     | `retry_after` or `reset_at`, `http_status` | Rate limit reached, with a retry time when given.                  |
| `rate_limited_secondary`            | The host applied a secondary or abuse limit                                                                             | `retry_after`, `http_status`               | The provider is throttling requests, with a retry time when given. |
| `repository_not_found_or_no_access` | A 404 that cannot separate absence from missing access                                                                  | `http_status` 404                          | Not found, or the credential cannot access it.                     |
| `repository_not_found`              | The provider can prove the repository does not exist                                                                    | `http_status` 404                          | The repository does not exist.                                     |
| `ref_not_found`                     | The branch, tag or commit does not exist or is gone                                                                     | `http_status` 404 or 410                   | The requested revision is not available.                           |
| `owner_not_found`                   | The user, organisation or workspace does not exist                                                                      | `http_status` 404                          | The owner could not be found.                                      |
| `repository_identity_changed`       | The locator now resolves to a different stable repository ID than expected                                              | None                                       | The repository changed identity; review the package source.        |
| `repository_no_default_branch`      | The repository exists but has no default branch (empty)                                                                 | None                                       | The repository has no default branch.                              |
| `http_timeout`                      | A request timed out                                                                                                     | None                                       | The provider took too long.                                        |
| `dns_failed`                        | The host name did not resolve                                                                                           | None                                       | The site could not look up the provider host.                      |
| `tls_failed`                        | TLS negotiation or certificate verification failed                                                                      | None                                       | The site could not make a secure connection.                       |
| `blocked_by_site`                   | WordPress or the site refused the request (for example `WP_HTTP_BLOCK_EXTERNAL`, an `http_request_not_executed` result) | None                                       | This site blocks outbound requests to the provider.                |
| `redirect_blocked`                  | A redirect went to a disallowed or unsafe target (or non-public DNS record), or exceeded the redirect limit; when a release descriptor omits `redirect_origins`, only unsafe targets or exceeding `max_redirects` cause it | None | The provider redirected the request somewhere not allowed. |
| `transport_other`                   | Any other failure before an HTTP status existed                                                                         | None                                       | The provider could not be reached.                                 |
| `http_4xx_other`                    | Any 4xx not covered above                                                                                               | `http_status`                              | The provider refused the request.                                  |
| `http_5xx`                          | Any 5xx                                                                                                                 | `http_status`                              | The provider reported an error.                                    |
| `response_invalid`                  | The reply was not the expected shape                                                                                    | None                                       | The provider returned an invalid response.                         |
| `response_too_large`                | The reply exceeded the request's size limit                                                                             | None                                       | The provider returned too much data.                               |
| `site_filesystem_unsupported`       | WordPress cannot use direct filesystem access for this operation                                                        | None                                       | This site's filesystem method does not support the operation.      |
| `site_zip_unavailable`              | The PHP ZIP extension is missing                                                                                        | None                                       | The server cannot read ZIP packages.                               |
| `operation_superseded`              | A newer operation replaced this one                                                                                     | None                                       | A newer operation replaced this one.                               |
| `no_releases`                       | No eligible published release exists for the channel                                                                    | None                                       | No published release for this track.                               |
| `release_invalid`                   | A release is malformed or does not match its listing                                                                    | None                                       | The release could not be validated.                                |
| `release_changed`                   | The release differs from what was inspected (fingerprint changed)                                                       | None                                       | The release changed after inspection.                              |
| `release_incompatible`              | The release is not a valid package for this repository                                                                  | None                                       | The release is not a compatible package.                           |

The release group also accepts `package_asset_missing` and
`package_asset_ambiguous`. A rejection that carries one of them keeps its
existing wording; elsewhere they read as an incompatible package.

### Typed facts

`http_status` is the host's status, `retry_after` is a whole number of seconds
the provider read from a header, and `reset_at` is a Unix timestamp. Parse them
to integers in the provider; never pass header text. `ProviderFailure::message()`
can render them as text, for example "try again in about two minutes", where a
consumer uses it. It renders a retry time only for
the two rate-limit reasons, and only when the time is between one second and
one day ahead. The failure carries no free text: do not send response bodies,
headers, `WP_Error` messages or exception messages anywhere.

### Where each signal goes

Attach the `ProviderFailure` to the carrier the operation already uses.
`ProviderRequestFailed` requires a request-group `ProviderFailure` and throws
`InvalidArgumentException` for a release reason. `RepositoryReleaseRejected`
requires a non-empty list of release-group `ProviderFailure` values and throws
`InvalidArgumentException` for empty, non-list, or request-group values.
`CredentialValidationResult` accepts only the credential, rate, transport, and
http groups.

| Operation                                                                                                              | Carrier                                             | Attach as                                                                                                                                                   |
| ---------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `resolve_repository()`, repository browsing, `prepare_archive()`, `verify_current_head()`, release read/list/inspect   | `ProviderRequestFailed`, a final `RuntimeException` | `new ProviderRequestFailed( $failure, $previous )`; `getCode()` returns the failure's `http_status`, else the reason's default code                         |
| Release inspection and acquisition domain rejections                                                                   | `RepositoryReleaseRejected`, a final `RuntimeException` | `RepositoryReleaseRejected::for_reason( $reason )` or `RepositoryReleaseRejected::from_failures( $failures )` (non-empty ordered list of release failures) |
| Saved credential check                                                                                                 | `CredentialValidationResult`                        | Optional argument of `invalid()`, `unavailable()`, `rate_limited()` and `invalid_response()`. `valid()` accepts none                                        |
| Submitted credential shape                                                                                             | `InvalidCredentialInput`                            | Closed `reason` and a fixed message                                                                                                                         |
| Diagnostics                                                                                                            | `ProviderDiagnosticResult`                          | Stable `code`, safe `message` and `remediation`, optional `Throwable`                                                                                       |

On the credential check, pair the factory with its reason (`invalid()` with a
credential or permission reason, `rate_limited()` with a rate reason,
`unavailable()` with a store, transport or http reason); Core shows the
reason's sentence and records the factory's status.

For package save, a carried failure is retried-later (an unchanged settings
save proceeds) when its reason is a rate limit, a transport failure, `http_5xx`
or `credential_store_unavailable`, whatever its `http_status`; a plain exception
uses its code. A `ProviderFailure` cannot be unserialized.

Other thrown types are unknown failures. `StaleDeployment` still means the
branch head moved. `InvalidArgumentException` still means malformed caller
input.

### Situations

| Situation                            | Reason                                                                                                                                 | Facts                                      | Carrier                        |
| ------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------ | ------------------------------ |
| Plan feature unavailable             | `plan_feature_unavailable`                                                                                                             | `http_status`                              | Request or release carrier     |
| Rate limited                         | `rate_limited`, or `rate_limited_secondary` for abuse limits                                                                           | `retry_after` or `reset_at`, `http_status` | Request or release carrier     |
| Credential missing                   | `credential_missing`                                                                                                                   | None                                       | Request, release or validation |
| Credential invalid                   | `credential_rejected`                                                                                                                  | `http_status`                              | Same                           |
| Credential expired                   | `credential_expired`                                                                                                                   | `credential_expires_at`                    | Same                           |
| Credential under-scoped              | `permission_denied`                                                                                                                    | `http_status`                              | Same                           |
| Credential store failed              | `credential_store_unavailable`                                                                                                         | None                                       | Same                           |
| Repository not found or moved        | `repository_not_found_or_no_access`, or `repository_not_found` when provable; `repository_identity_changed` when the stable ID differs | `http_status`                              | Request carrier                |
| Revision gone                        | `ref_not_found`                                                                                                                        | `http_status`                              | Request carrier                |
| No default branch                    | `repository_no_default_branch`                                                                                                         | None                                       | Request carrier                |
| Transport failure                    | `http_timeout`, `dns_failed`, `tls_failed`, `redirect_blocked` or `transport_other`                                                    | None                                       | Request or release carrier     |
| Environment blocks HTTP              | `blocked_by_site`                                                                                                                      | None                                       | Request or release carrier     |
| Upstream error                       | `http_5xx`                                                                                                                             | `http_status`                              | Request or release carrier     |
| Bad or oversized reply               | `response_invalid` or `response_too_large`                                                                                             | None                                       | Request carrier                |
| Release listing empty                | Return an empty candidate list                                                                                                         | None                                       | None                           |
| Release inspection rejected          | One or more closed `ProviderFailure::RELEASE_REASONS` values via `RepositoryReleaseRejected::for_reason()` or `::from_failures()`      | None                                       | `RepositoryReleaseRejected`    |
| Release changed during acquisition   | `release_changed` via `RepositoryReleaseRejected::for_reason( 'release_changed' )`                                                     | None                                       | `RepositoryReleaseRejected`    |
| Acquisition cleanup failed           | `cleanup_failed` via `RepositoryReleaseRejected::for_reason( 'cleanup_failed' )`                                                       | None                                       | `RepositoryReleaseRejected`    |
| Filesystem or ZIP unsupported        | `site_filesystem_unsupported`, `site_zip_unavailable`                                                                                  | None                                       | Request or release carrier     |
| Saved credential check               | `CredentialValidationResult::invalid()`, `unavailable()`, `rate_limited()` or `invalid_response()` with a failure                      | Per reason                                 | Validation result              |
| Submitted credential has a bad shape | `InvalidCredentialInput`: `invalid_configuration`, `credential_kind_mismatch` or `invalid_secret_shape`                                | None                                       | Exception                      |

### Release rejection

`RepositoryReleaseRejected` carries a non-empty, immutable, check-ordered list
of release-group `ProviderFailure` values (`ProviderFailure::RELEASE_REASONS`,
33 closed reasons alongside 28 request reasons for 61 total). Core exposes
`failures()`, `primary_failure()`, `primary_reason()`, and `reasons()`, and
`ProviderFailure::carried()` returns `primary_failure()`.

When a release inspection fails for terminal reasons (`no_releases`,
`release_invalid`, `release_changed`, `cleanup_failed`), Core stops immediately.
For package-incompatibility rejections (`package_asset_missing`,
`package_asset_ambiguous`, `digest_missing`, header/version/compatibility
mismatches, etc.), Core inspects at most two candidates in provider order and
preserves the full ordered list of failed reasons from the newest candidate so
release readiness panels can report every failed gate from a single check.

`RepositoryReleaseRejected::for_reason( 'release_changed' )` reports that the
release no longer matches the one that was inspected.
`RepositoryReleaseRejected::for_reason( 'cleanup_failed' )` reports that
provider-owned temporary bytes could not be discarded before custody handoff.

### Where Core uses a reason

| Boundary                                                | What Core does with the reason                                                                                                                                                                        |
| ------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Repository picker and package save (resolve)            | Shows the reason copy for a carried failure and keeps the status copy for a plain exception. Logs the class, code and reason                                                                          |
| Saved credential check                                  | Shows the reason copy (expired, under-scoped, store failure and rate limit are told apart) and logs the reason                                                                                        |
| Deployment archive preparation and head verification    | Maps the reason onto the attempt outcome codes below and logs the class, code and reason                                                                                                              |
| Release read (candidate listing, inspection, preflight) | Logs the class, code and derived or carried reason. Managed release lookup can use a carried rate-limit reason to offer a public lookup profile; notices retain closed codes                          |
| Release inspection and acquisition rejection            | Managed inspection uses the refinement described above; prospective inspection and installation map rejections to coarse result codes. A carried reason does not generally become release notice copy |

### What Core shows and logs

Core chooses the failure copy at these boundaries. The picker, package save and
saved-credential check can show carried reason copy and applicable typed facts.
Other consumers may reduce the failure to a closed outcome or notice code.
Provider exception messages are not shown; separately, the screened fixed
provider-authored text described in [Failure text screening](#failure-text-screening)
can appear in its designated surfaces.

Core is the only logger. `BoosterLogger` records the exception class and code
and permitted context keys including `reason` (the closed vocabulary, otherwise
dropped), `http_status`, `retry_after`, `operation`, `provider` and `step`.
Failure logging does not retain `reset_at` or `credential_expires_at`. It never
records exception messages or provider text. Logging happens only when
`WP_DEBUG_LOG` or the Troubleshooting capture is on.

For a deployment, Core maps the reason to its attempt outcome:
`credential_missing` and `credential_format_invalid` to `provider_request_invalid`,
`credential_store_unavailable` to `provider_credential_unavailable`, the other
`credential_*` to `provider_credential_rejected`, `permission_denied` to
`provider_access_denied`, `repository_not_found*` and `owner_not_found` to
`provider_repository_missing`, `ref_not_found` and `repository_no_default_branch`
to `provider_reference_unavailable`, `repository_identity_changed` to
`provider_repository_changed`, `redirect_blocked` to `provider_redirected`,
`rate_limited*` to `provider_rate_limited`, the other transport reasons,
`http_5xx` and `response_*` to `provider_unavailable`,
`site_filesystem_unsupported` to `deployment_filesystem_unsupported`,
`site_zip_unavailable` to `deployment_zip_extension_missing`,
`http_4xx_other` to `provider_request_invalid`, and anything else to
`provider_failed`. An unreadable saved credential is a failed update, not a
refusal. `StaleDeployment` is `stale_event`. The attempt record, Activity and
the support report carry the outcome code only.

#### Legacy codes

Without a `ProviderFailure`, Core reads `getCode()` of a `RuntimeException`
thrown by the request operations:

| Code                         | Reason Core derives                 |
| ---------------------------- | ----------------------------------- |
| `400`, `422`                 | `http_4xx_other`                    |
| `401`                        | `credential_rejected`               |
| `403`                        | `permission_denied`                 |
| `404`                        | `repository_not_found_or_no_access` |
| `410`                        | `ref_not_found`                     |
| `413`                        | `response_too_large`                |
| `429`                        | `rate_limited`                      |
| `502`, `503`                 | `http_5xx`                          |
| `504`                        | `transport_other`                   |
| Anything else, including `0` | No reason: generic failure          |

Existing providers use `504` only when the HTTP request failed before any
response arrived (a `WP_Error`), and `502` and `503` for a bad or unavailable
upstream reply, so `504` is a transport failure. A provider that sees a real
upstream 504 status sends `http_5xx` with `http_status: 504` through the
carrier.

`ProviderRequestFailed::getCode()` returns the failure's `http_status`, else
the reason's default code: `401` for credential reasons other than store
failure, `403` for `permission_denied`, `404` for location reasons, `409` for
`repository_identity_changed` and `operation_superseded`, `413` for
`response_too_large`, `422` for `repository_no_default_branch`, `429` for rate
reasons, `502` for `http_5xx` and `response_invalid`, `504` for every transport
reason (`http_timeout`, `dns_failed`, `tls_failed`, `blocked_by_site`,
`redirect_blocked`, `transport_other`) and `503` for the rest. A host that
predates the carrier therefore still reads a sensible code.

#### Updater correspondence

The release updater reports coarse `ReleaseFailure` codes. The table describes
conceptual correspondence, not an automatic conversion or a guarantee that a
provider failure reaches the native updater. Its rate-limit `retry_after` range
(1 to 86400) is the same as the updater's.

| Provider reasons                                                                   | `ReleaseFailure` code           |
| ---------------------------------------------------------------------------------- | ------------------------------- |
| `credential_missing`, `credential_store_unavailable`, `credential_format_invalid`  | `credential_unavailable`        |
| `credential_rejected`, `credential_expired`, `permission_denied`, location reasons | `repository_access_unavailable` |
| `rate_limited`, `rate_limited_secondary`                                           | `rate_limited`                  |
| Transport, `http_*` and `response_*` reasons                                       | `provider_unavailable`          |
| `site_filesystem_unsupported`                                                      | `filesystem_unsupported`        |
| `site_zip_unavailable`                                                             | `runtime_unavailable`           |
| `operation_superseded`                                                             | `operation_failed`              |
| `no_releases`                                                                      | `release_unavailable`           |
| `release_invalid`                                                                  | `invalid_release`               |
| `release_incompatible`                                                             | `package_incompatible`          |
| `release_changed`                                                                  | `release_changed`               |

The updater's `ReleaseRejection` reasons (for example `no_package_zip` and
`multiple_package_zips`) are updater-side. Core words them as the existing
`package_*` ids and does not accept them from a provider.

### Historical beta.23 adoption and proposed remainder

At the beta.23 adoption, the bundled GitHub provider carried `rate_limited` and bounded status,
retry and reset facts for anonymous repository resolution when the host exposes
both carrier classes. Other paths still have their own existing results or
integer-code fallbacks; this adoption does not complete provider carrier work.

At that point, the remaining work in #920 was proposed and held: webhook rejection and ignored
reasons, webhook-management ambiguity, reason-specific release notices, Activity
and support-report reason detail, and an optional screened `ProviderFailure`
`detail`. The current failure value has no text or `detail` argument. The existing
inspection rejection `detail` is a separate closed legacy refinement, not that
proposal. Carrier-dependent work in #927 also remains held. Neither the shared
`FailureText` screener nor the beta.23 adoption made those proposals current.
For the current bundled versions and their qualified behavior, see the
[shared-updater handoff](core-self-updates.md#shared-updater-handoff).

### Secrets rules for providers

- Never put tokens, URLs with credentials or signed query values, request or
  response headers, response bodies, upstream exception messages or file paths
  into an exception message, a result message or anything Core might surface.
- Use fixed, hand-written messages. Do not interpolate remote text or
  `WP_Error` messages.
- Signal only closed values: a reason id, an integer code or a constant. The
  only free text is the diagnostic and webhook remediation text and the
  `InvalidCredentialInput` message, which Core screens as described in
  [Failure text screening](#failure-text-screening).
- Mark every method that receives a secret with `#[\SensitiveParameter]`, as
  `ProviderCredentialPolicy::validate_submitted_credential()` does, so a
  stack trace cannot print it.
- Never log. Core supplies no logger, and a provider-side `error_log()` sits
  outside every guarantee below.

Core guarantees that it logs class, code and closed keys only, shows only its
own copy and screened text, and drops a rejected value instead of redacting it.
It does not guarantee that screened text is safe. The shape screen is a safety
net against common token, header, URL and path shapes. Core cannot see inside a
provider, its own logging or text it shows on its own screens.

### Credentials in stack traces

Core marks the frames it owns that hold an injected request header
(`AuthenticatedPreparedArchive` and the archive download guard) with
`#[\SensitiveParameter]`, and a reflection test fails when one loses it. It
cannot mark WordPress's own HTTP frames (`WP_Http`, `WpOrg\Requests`), which
hold the same request array for any plugin that sends a bearer header. When
`zend.exception_ignore_args` is Off, a trace shows each argument string cut to
`zend.exception_string_param_max_len` characters, and `getTrace()` returns
the full values to an error handler. Keep `zend.exception_ignore_args=On`, the
`php.ini-production` default, on a production host, and do not raise the string
length. Booster itself never prints or stores a trace.

## Durable activity reporting

Provider API15 adds bounded activity reporting without changing the three-argument
provider factory or scalar `ProviderRegistrationContext`.

For Core-initiated work, `ArchiveRequest::$progress` and workflow V4's optional
final `$progress` argument supply `RAN\Activity\ActivityProgress`. Report actual
stages with `$progress?->progress( 'example.resolving_revision' )`, then return the
existing domain result. Core owns completion after validation and cleanup. The
handle exposes no terminal method; an archive prepared successfully is not a
completed deployment.

For work initiated by an accepted provider, obtain its bound reporter from the
registration registry after registering it. Keep that reporter in the provider's
own composition for later use; the registry also permits access after sealing.

```php
$reporter = $registry->activity_reporter( 'example' );
$operation = $reporter->begin(
    new \RAN\Activity\ActivityRequest(
        operation: 'example.repository_inspect',
        repository: $repository
    )
);
$operation->progress( 'example.resolving_revision' );
// Perform the domain operation and inspect its actual result.
$operation->complete(
    status: 'succeeded',
    reason: 'example.repository_inspected'
);
```

A repository-only request requires a stable provider repository ID and creates no
managed-package association. A missing stable ID produces no record. To request one,
supply both `target_type` (`plugin` or `theme`) and `target_identity` (the installed
plugin file or theme stylesheet), alongside the repository reference. Core checks
the provider and immutable repository identity and captures the adoption/source
context at begin. Unknown or mismatched targets produce no record. Providers do
not supply adoption tokens, actors, timestamps, protected observation purposes,
or Core-verification provenance. Autonomous outcomes are provider-reported.

Use stable namespaced codes and optional bounded developer-authored plain text.
Never report remote bodies, exceptions, credentials, authenticated URLs, headers
or HTML. Unavailable storage, rejected reporting payloads and explicit database
failure returns do not change the domain result. Unexpected exceptions from
WordPress callbacks or storage adapters propagate out of the reporting API; they
are not safe optional failures to suppress. Existing operation-wide error policy
remains separate. Reporting does not run while an unexpected exception unwinds.
Missing completion
remains unconfirmed; progress is coalesced into the latest stage and terminal
records cannot be reopened. Diagnostic logging remains separate.

Branch verification remains a separate, bounded operational record in the existing
option. A check captures its adoption, source and access context before work and
replaces earlier verification with a per-check token. Completion may establish
verification only while that token is still current, after archive cleanup and
updater-lock release. Ordinary optional history unavailability does not suppress a fresh verified
result; it also cannot restore verification for a failed, superseded or changed
check. Old candidate fence-only records require a fresh check.

Core renders these records through Recent activity and package summaries.
Providers neither write SQL nor supply table HTML. Ordinary history is retained
for up to 30 days with a 2,000-record pruning target; Core-owned current observation
slots are protected separately. Provider-defined operation codes do not allocate
protected slots. Daily maintenance processes at most twenty batches of 100
records and stops on storage failure. The target is not an instantaneous hard
cap: missed maintenance or sustained input above cleanup throughput can leave
a backlog; reads remain bounded independently.

Core also records credential validation, webhook management and diagnostic runs.
Credential history describes the validator's reported expiry (not reported,
unknown or a known UTC date); it does not claim the credential or expiry was
saved. Webhook outcomes follow the final local compare-and-swap, with partial
remote/local results stated explicitly; a test request does not verify delivery.
Diagnostic history contains only bounded status counts and partial-run reasons,
not diagnostic messages or credentials. Expanded activity details show these
safe facts. The existing operational stores and debug capture remain separate.

## GitHub supplier presentation

Core owns how the GitHub supplier is presented, independently of
provider-supplied administration metadata. While a plugin supplies GitHub
through `ProviderRegistry::supersede_github()`, the GitHub page and Overview
name that plugin; while the bundled module supplies it, they name none.
Administrators see a one-time notice whenever the supplier changes, including a
return to the bundled module. A failed or conflicting claim leaves GitHub unavailable, with a fixed sentence
that names the claiming plugins Booster could identify and never exception
text. Booster does not fall back to the bundled module while a claim is active;
see [provider registration](provider-registration-and-coexistence.md#supply-github-from-a-plugin).
If the bundled module itself fails to build, the GitHub page and Installation
show one fixed sentence instead and no notice is shown.

Troubleshooting → Installation shows the same sentence for the GitHub row, or
`Included with Booster` while the bundled module supplies it. The Diagnostic
report carries the supplier only as a closed label (`Included with Booster`,
`Included module failed to load`, `Add-on`, `Add-on failed to load` or `More
than one add-on`), with no plugin
names, credential values or private paths. This presentation does not depend on
the separate unused-GitHub hiding preference.
