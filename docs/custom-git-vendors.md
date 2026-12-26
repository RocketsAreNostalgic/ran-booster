# Custom git vendor setup

> Provider API 17 requires consumers to match `RAN_BOOSTER_PROVIDER_API_VERSION === 17`.
> Fresh combined, archive, and installed qualification are required when updating
> bundled or external provider extensions.


RAN Booster exposes a single runtime extension seam for custom git vendors:
`ran_booster_register_providers`. Use it to register a trusted repository
provider that can resolve repositories, expose diagnostics, prepare immutable
archives, and optionally support browsing, credential policy, and web hook
normalization.

This guide explains the contract, the core types, the recommended setup
methodology, and the troubleshooting surface that goes with a new vendor.

## When to use this hook

Use `ran_booster_register_providers` when you need to add a git vendor that is
not already built into Booster. Common cases include:

- a new hosting platform;
- a private enterprise Git service;
- a niche source control system with a Git-compatible API; or
- a vendor-specific adapter that needs to read credentials from Booster's
  provider-bound sidecar store.

If the provider needs credentials, register it from the main plugin file during
normal plugin loading so Booster can seal the registry after all callbacks have
had a chance to run.

Name third-party provider plugins after your own brand (for example,
`"<Your Name> ... for RAN Booster"`), reserving `RAN` and
`Rockets Are Nostalgic` prefixes for first-party packages.

## Registration pattern

A provider attaches its callback on `plugins_loaded` before Booster seals the
registry. Provider API 17 uses one required three-argument credential-bearing
factory contract:

```php
add_action(
  'ran_booster_register_providers',
  static function ( \RAN\RepositoryProvider\ProviderRegistry $registry ): void {
    if ( ! defined( 'RAN_BOOSTER_PROVIDER_API_VERSION' )
      || 17 !== RAN_BOOSTER_PROVIDER_API_VERSION ) {
      return;
    }

    $registry->register_with_credential_store(
      'example-vendor',
      static function (
        \RAN\RepositoryProvider\ProviderCredentialStore $credentials,
        \RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader $delivery_evidence,
        \RAN\RepositoryProvider\ProviderRegistrationContext $registration_context
      ): \RAN\RepositoryProvider\RepositoryProvider {
        return new ExampleVendorProvider(
          $credentials,
          $delivery_evidence,
          static fn (): int => $registration_context->maximum_artifact_bytes()
        );
      }
    );
  }
);
```

Use `register_with_credential_store()` when the provider reads stored credentials.
Every API 16 factory receives the two provider-bound read-only values plus the
bounded `ProviderRegistrationContext`. The third parameter must be
non-variadic, by-value and typed exactly to that class; two-argument, variadic
or by-reference context signatures are rejected before provider construction.

`ProviderCredentialStore` exposes display-safe profiles, one selected or
default credential and the boolean `has_webhook_profile()` diagnostic readiness
check. `AuthenticatedWebhookDeliveryEvidenceReader` exposes only
`latest_authenticated_delivery()` for that provider. The registration context
currently exposes only `maximum_artifact_bytes()`. That method lazily resolves
Core's provider-neutral archive ceiling so invalid site configuration still
fails at the operation/admission boundary rather than during plugin bootstrap.
A provider that retains the policy should therefore retain the bounded supplier
and call it only when the operation actually needs the archive ceiling, not
while its registration factory is constructing the provider aggregate.

The context is not a service locator and exposes no container, logger, database,
sidecar, credential writer or other Core implementation service. Provider API 16
guarantees this context as part of credential-bearing registration; providers
targeting API 16 must not feature-detect or fall back to the retired
two-argument factory shape.

Neither provider-bound value accepts a provider argument, selects another
provider, writes state or exposes sidecar paths, signing material, a credential
writer or a database/deployment repository. The factory must remain local and
non-I/O, and the returned provider must use exactly the code that was requested.
Activating a credential-bearing provider therefore trusts it with credentials
saved under its code; registration order is not publisher authentication, and
Core cannot control the provider's private code after authorized disclosure.

Provider API 16 supplies no logger, service container or generic service
resolver. The additive registration context does not change that marker or turn
registration into generic dependency injection. An unexpected caught diagnostic
failure may be attached only to a bounded request-local
`ProviderDiagnosticResult` for Core to log; it is omitted from serialization and
administrator copy.

## Core contract

Every custom vendor implements `RAN\RepositoryProvider\RepositoryProvider`.
That interface requires four responsibilities:

- `get_metadata()` returns the provider's typed metadata.
- `get_provider_diagnostics()` returns the bounded troubleshooting suite.
- `resolve_repository()` maps a lookup request to a repository descriptor.
- `prepare_archive()` produces an immutable archive request and must fail closed
  if an expected branch is no longer the current head.

The provider code itself is represented by `RAN\RepositoryProvider\ProviderCode`.
Codes are open and stable, but they must match Booster's syntax rules and must
not collide with the reserved built-in identifiers `overview`, `portability`,
`documentation`, or `troubleshooting`.

### Metadata

`RAN\RepositoryProvider\ProviderMetadata` packages the public-facing vendor
identity:

- provider code;
- label;
- repository URL base;
- owner label; and
- optional admin metadata.

The constructor enforces the URL and text rules that make the metadata safe for
rendering and link generation. The repository URL base must be HTTPS, must have
a host, and must not contain user info, query strings, or fragments.

If the provider has admin-facing credential kinds or web hook scopes, include
`RAN\RepositoryProvider\Admin\ProviderAdminMetadata` and keep its labels,
placeholders, descriptions, scope names, and web hook guidance within the
constructor limits.

Admin metadata remains optional for ordinary provider registration and other
capabilities.

Use an optional `ProviderNavigationPlacement` when the provider should declare
its position in Core's provider navigation. Choose the ordinary `git-host` or
`other-provider` group and a slot from 1 through 10,000. No slot is reserved for
a built-in provider. Omitted placement falls back to `other-provider` at slot
10,000, and equal placements are ordered by provider code.

### Diagnostics

`RAN\RepositoryProvider\ProviderDiagnostics` is the troubleshooting suite.
Its `diagnose()` method accepts a `RAN\RepositoryProvider\ProviderDiagnosticRequest`
and returns a list of `RAN\RepositoryProvider\ProviderDiagnosticResult` records.

The request enforces:

- at most 5 remote calls;
- at most 10 seconds of total time; and
- optional credential and repository context.

Diagnostics should stay bounded, local where possible, and redacted. Use the
request's `claim_remote_call()` method before each outbound call so your code
respects the remaining time budget.

For an unexpected exception that the provider must catch to return a bounded
result, pass the original `Throwable` only through the optional request-local
failure field. Core first validates the result's status, code and safe display
text, then logs the failure at its troubleshooting boundary.
`ProviderDiagnosticResult::to_array()` omits it. Expected provider outcomes use
ordinary typed results without a failure; there is no Provider API logger.

### Repository resolution and archive preparation

A vendor's `resolve_repository()` method should convert a lookup request into a
`RAN\RepositoryProvider\RepositoryDescriptor`.
That descriptor is the canonical handoff into Booster's deployment pipeline and
contains the selected provider, repository identity, locator, privacy, default
branch, credential selection, and package slug.

`prepare_archive()` receives an archive request and must return a verified
`RAN\RepositoryProvider\PreparedArchive`. Archive URLs must be HTTPS, must have
a host, and must not contain user info or fragments. Providers must not place
reusable secrets in archive URLs.

Provider API 16 supplies `GitReferenceSyntax::is_valid_named_reference()` for the
generic bounded branch/ref syntax check and `AuthenticatedPreparedArchive` for
the one-request archive authentication, redirect scrubbing, head verification
and cleanup lifecycle. A vendor may impose stricter syntax or origin rules, but
must not weaken that authentication cleanup or import Core deployment/storage
implementations.

### Optional capabilities

Custom vendors can add optional capability interfaces when the vendor supports
them:

- `RAN\RepositoryProvider\RepositoryBrowser` for repository browsing. Its
  `get_public_repository_browse_metadata(): ?PublicRepositoryBrowseMetadata`
  method opts the provider into public-only browsing with an explicitly
  selected access profile and typed provider-default applicability (return
  `null` when unsupported).
- `RAN\RepositoryProvider\ProviderCredentialPolicySupplier` for credential
  normalization, deployment constant mapping, and submitted credential-shape
  checks via `ProviderCredentialPolicy::validate_submitted_credential()` (leave
  as a no-op when normalization alone suffices).
- `RAN\RepositoryProvider\WebhookNormalizer` for push-to-deploy web hook
  normalization and signing policy. `ProviderWebhookPolicy::repository_webhook_settings_url( string $locator ): ?string`
  optionally links a managed repository directly to its provider-owned webhook
  settings screen (return `null` when unsupported).
- `RAN\RepositoryProvider\RepositoryWebhookLifecycle` (alongside
  `WebhookNormalizer`) for the exact `repository-webhook-management/4`
  stateless `upsert`, `check`, `ping` and `delete` operations matched verbatim
  by callback URL. The provider owns its fixed vendor calls; Core owns
  authorization, binding, secret custody and bounded results. Core does not
  generate a management form, credential schema or route from the backend
  capability.
- `RAN\RepositoryProvider\RepositoryReleaseSupport` for complete published-release
  consumption: canonical Update URI and release-details URLs, bounded candidate
  listing with optional `search_exhausted`/`diagnostics` observations, exact
  release inspection, reviewed and one-shot release acquisition returning a
  single-use `RepositoryReleaseArtifact`, and WordPress native update targets.
  Core retains installed package enumeration, authority snapshots, mutation
  fences, locks, installation, readback, and source transitions.

    Forward actual updater observations in `RepositoryReleaseCandidateList`. The
    wire report has bounded counts, up to eight samples and the seven closed
    listing reasons in the
    [provider contract](provider-extension-contract.md#optional-listing-observations).
    Core screens original tags and omits diagnostic identities. Invalid
    optional metadata must not discard valid candidates. No listing call
    downloads a ZIP.

    When an otherwise eligible release read cannot complete with the supplied
    access profile because of credential/access denial, rate limiting, or a
    transport failure, throw `RAN\RepositoryProvider\ProviderRequestFailed`
    carrying a request-group `ProviderFailure`. Core can then make its one
    allowed public-lookup retry for a public repository. For domain release
    rejections (empty release list, invalid release, missing/ambiguous ZIP,
    header/version/compatibility mismatches, or cleanup failure), throw
    `RAN\RepositoryProvider\RepositoryReleaseRejected` carrying an ordered
    non-empty list of release-group `ProviderFailure` values. Do not retry or
    choose another credential inside the provider.

The earlier pre-1.0 release-workflow provisioning capability
(`RepositoryReleaseWorkflowManagementV3`/`V4`) was retired (#1252); custom
providers do not implement workflow-provisioning endpoints.

Each optional capability stays behind Booster's capability gate. If the provider
omits an automation helper, Booster omits that helper's setup component without
removing deployment support. A claimed but incomplete helper stays visible and
disabled with a provider-configuration notice, rather than guessing a fallback.

Credential validation may optionally report a normalized UTC expiry through
`CredentialValidationResult::valid( CredentialExpiryReport::known( ... ) )`.
The existing zero-argument `valid()` call remains supported. Return
`CredentialExpiryReport::unknown()` after a successful check whose expiry
metadata is missing or malformed; do not pass raw provider headers into Core.
Vendors that report no expiry remain compatible and use Booster's optional
manual credential date.

`ProviderCredentialPolicy::validate_submitted_credential()` may reject new or replacement material with
`InvalidCredentialInput`. Use only the provider-neutral reasons
`invalid_configuration`, `credential_kind_mismatch` or `invalid_secret_shape`
and a non-empty, single-line administrator message of at most 512 bytes. Core
rejects unknown reasons and unsafe, structured, token-shaped, path-like or
authorization-bearing text to one generic message. Existing saved,
constant-backed and imported credentials deliberately bypass this submitted
shape check.

## Methodology for a new vendor

1. Choose a unique `ProviderCode` and decide whether the provider needs admin
   metadata, credential storage, browsing, or web hook support.
1. Implement `RepositoryProvider` first so the core contract exists.
1. Add `ProviderDiagnostics` early so the vendor has a bounded troubleshooting
   path before any deployment work is attempted.
1. Add `ProviderCredentialPolicySupplier` if the vendor uses named credential
   profiles or deployment constants.
1. Implement `ProviderCredentialPolicy::validate_submitted_credential()` on that
   policy when current submissions need a provider-specific shape check (or
   leave it as a no-op); test both accepted bounded copy and Core's generic
   fallback for unsafe failures.
1. Add `WebhookNormalizer` only if the vendor can normalize and authorize
   signed web hooks safely.
1. Implement `ProviderWebhookPolicy::repository_webhook_settings_url()` if the
   provider has a stable HTTPS webhook-settings route (return `null` otherwise).
   Validate its repository locator inside the provider; Booster will omit
   invalid or unsafe URLs instead of guessing.
1. Add `RepositoryWebhookLifecycle` only when the provider implements the
   complete stateless callback-URL-matched `upsert`, `check`, `ping` and
   `delete` contract, including authoritative readback and ambiguous/partial
   outcomes. Do not add an operation dispatcher or generic authenticated
   transport.
1. Add `RepositoryBrowser` only if you want in-WordPress repository discovery.
   Return a `PublicRepositoryBrowseMetadata` instance from
   `get_public_repository_browse_metadata()` only if the provider can
   authenticate public-owner browsing without returning private repositories or
   turning the lookup profile into a package credential (return `null`
   otherwise).
1. Add `RepositoryReleaseSupport` only when the provider implements complete
   published-release consumption: bounded candidate listing, exact archive
   inspection and disposal, reviewed and one-shot single-use artifact
   acquisition, canonical release metadata, and native update target creation.
   Use `ProviderRequestFailed` for operational/auth/rate-limit/transport
   failures and `RepositoryReleaseRejected` for domain release rejections;
   expose no local path, URL, credential or reusable claim.
1. Test registration from the main plugin file with the version guard in place.
1. Verify the provider registers cleanly, seals cleanly, and surfaces the
   correct optional capabilities.

A good vendor implementation keeps object construction local and pure, defers
network work until the relevant method is called, and returns safe, bounded
values instead of upstream payloads.

## Troubleshooting

Use the diagnostics suite first. It is the fastest way to prove that the vendor
can authenticate, reach its repository, and satisfy the provider's own policy.

Common setup failures and what they mean:

- Invalid provider code: the code does not match Booster's allowed syntax or
  collides with a reserved identifier.
- Invalid metadata: the label, owner label, repository URL base, or admin
  metadata exceeds the constructor rules.
- Missing credential policy: the vendor exposes credential kinds or web hook
  scopes but does not implement the corresponding capability interface.
- Unsupported capability: Booster asked for browsing, credential policy, or
  web hook normalization, but the provider did not implement that capability.
- Diagnostics budget exceeded: the provider made too many outbound calls or
  exceeded the 10 second deadline.
- Stale branch head: archive preparation resolved a branch once, but the branch
  was no longer the current head before mutation.
- Unsafe archive URL: the provider returned a non-HTTPS URL, user information,
  a fragment, reusable credentials or other authorization material. A
  provider-owned signed query is allowed only under that provider's documented
  origin and expiry policy.

If the vendor registers in tests but not in WordPress, confirm that the callback
runs on the active plugin load path and that `RAN_BOOSTER_PROVIDER_API_VERSION`
is exactly `16`.

## Related types

The main types you will usually touch while adding a new vendor are:

- `RAN\RepositoryProvider\ProviderRegistry`
- `RAN\RepositoryProvider\ProviderRegistrationContext`
- `RAN\RepositoryProvider\RepositoryProvider`
- `RAN\RepositoryProvider\ProviderMetadata`
- `RAN\RepositoryProvider\ProviderCode`
- `RAN\RepositoryProvider\ProviderDiagnostics`
- `RAN\RepositoryProvider\ProviderDiagnosticRequest`
- `RAN\RepositoryProvider\ProviderDiagnosticResult`
- `RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader`
- `RAN\RepositoryProvider\RepositoryLookupRequest`
- `RAN\RepositoryProvider\RepositoryDescriptor`
- `RAN\RepositoryProvider\RepositoryBrowser`
- `RAN\RepositoryProvider\ProviderCredentialPolicySupplier`
- `RAN\RepositoryProvider\ProviderCredentialPolicy`
- `RAN\RepositoryProvider\InvalidCredentialInput`
- `RAN\RepositoryProvider\ProviderWebhookPolicy`
- `RAN\RepositoryProvider\RepositoryWebhookLifecycle`
- `RAN\RepositoryProvider\RepositoryWebhookOperationResult`
- `RAN\RepositoryProvider\RepositoryReleaseSupport`
- `RAN\RepositoryProvider\ProviderRequestFailed`
- `RAN\RepositoryProvider\RepositoryReleaseRejected`
- `RAN\RepositoryProvider\PreparedArchive`
- `RAN\RepositoryProvider\AuthenticatedPreparedArchive`
- `RAN\RepositoryProvider\GitReferenceSyntax`

For a deeper discussion of the provider contract itself, see the
[provider extension contract](provider-extension-contract.md).

The GitHub implementation is maintained and released independently by RAN
as the Composer package `rocketsarenostalgic/booster-github`, while Booster pins and
bundles an immutable released version as part of its distribution. Bundled
status is a distribution choice, not a privileged provider architecture: the
`gh` aggregate is registered through the same `ProviderRegistry` /
`register_with_credential_store()` boundary and implements the same public
capability contracts available to an external provider.

Booster retains provider-neutral host responsibilities such as registry
lifecycle, credential custody, admission, deployment coordination and host
policy. The GitHub package owns GitHub-specific transport, browsing,
credential interpretation, webhook behavior, release behavior, workflow
assistance and provider-owned workflow state. It receives no Core container,
logger, credential writer, database repository, sidecar path or other private
host implementation service.

The maintained Phase 5 fixture in
`tests/fixtures/ran-booster-github-provider-extension/` composes the released
GitHub package as a physically separate WordPress extension using only public
Provider API inputs and a wrapper-owned updater dependency. That proof is the
reference for the invariant: bundled and external differ in distribution, not
in capability authority.
