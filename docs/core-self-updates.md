# Booster Core self-updates

## Purpose

This guide defines when RAN Booster may consume its own GitHub release feed and
allow WordPress to replace the installed `ran-booster/` directory. It protects
source checkouts and local development work without treating `localhost` as a
development signal.

The risk is a native WordPress update, not Booster's managed-package deployment
path. When WordPress installs a plugin update it clears and replaces that
plugin's destination directory. A manual **Update now**, a bulk update, or
another direct use of WordPress's plugin upgrader can therefore remove a
checkout's `.git` directory, development files, and uncommitted work.

Booster prevents that accidental replacement with three coordinated controls:

1. a positive release marker generated only inside verified Booster release
   ZIPs;
2. an explicit `auto`, `enabled`, or `disabled` site override; and
3. an exact Core target registered as manual, disabled or forced-off, with live
   candidate admission and a fail-closed native fence if registration fails.

## Default policy

The default mode is `auto`.

| Installation state                             | Core release-feed request             | WordPress update offer                        | Background Core update | Shared updater runtime            |
| ---------------------------------------------- | ------------------------------------- | --------------------------------------------- | ---------------------- | --------------------------------- |
| Source checkout with `.git` or `composer.json` | No                                    | No                                            | No                     | Still participates in arbitration |
| Directory without a valid release marker       | No                                    | No                                            | No                     | Still participates in arbitration |
| Verified release ZIP with a matching marker    | Yes, through normal bounded discovery | A newer valid release may be offered manually | Forced off             | Still participates in arbitration |
| Explicit `disabled` override                   | No                                    | No                                            | No                     | Still participates in arbitration |
| Explicit `enabled` override                    | Yes                                   | A newer valid release may be offered manually | Forced off             | Still participates in arbitration |
| Invalid override                               | No                                    | No                                            | No                     | Still participates in arbitration |

`auto` fails closed. Missing, unreadable, malformed, symlinked, oversized, or
wrong-version marker files disable native self-update discovery.

An ordinary source checkout never needs a local configuration change. The
absence of an official marker is sufficient to keep Core discovery disabled.

## Configuration

Set the mode in `wp-config.php` before WordPress loads plugins:

```php
define( 'RAN_BOOSTER_SELF_UPDATE_MODE', 'disabled' );
```

The accepted values are:

- `auto`: use the verified release marker and source-tree checks; this is the
  default and recommended value;
- `enabled`: allow native discovery without requiring the marker; use only for
  a disposable self-update test; and
- `disabled`: force runtime-only behavior even for an official release ZIP.

Any other value fails closed as `disabled` and appears as invalid configuration
in Troubleshooting.

Hosts that manage configuration through environment variables may bridge a
strictly allowlisted environment value in `wp-config.php`:

```php
$ran_booster_update_mode = getenv( 'RAN_BOOSTER_SELF_UPDATE_MODE' );
if (
	is_string( $ran_booster_update_mode )
	&& in_array( $ran_booster_update_mode, array( 'auto', 'enabled', 'disabled' ), true )
) {
	define( 'RAN_BOOSTER_SELF_UPDATE_MODE', $ran_booster_update_mode );
}
unset( $ran_booster_update_mode );
```

Do not set `enabled` in a contributor's working checkout. If explicit update
testing is required, use a disposable WordPress installation or a clean copy
whose replacement is expected.

## Why hostname and WordPress environment flags are not authority

Booster intentionally does not use any of these as the self-update decision:

- `localhost`, `.local`, loopback addresses, ports, or Local site names;
- `WP_ENVIRONMENT_TYPE`, `wp_get_environment_type()`, or
  `wp_is_development_mode()`;
- `WP_DEBUG`; or
- Booster's separate development-safety detector for managed packages.

Users legitimately install Booster on localhost, staging, production, and
custom domains. Those values describe where WordPress is running, not whether
the installed Booster directory is disposable.

The release marker is a positive packaging signal, while the explicit override
is an operator decision. Source indicators such as `.git` and `composer.json`
are additional defence in depth in `auto`.

## Official release marker

`scripts/build-release.sh` generates `ran-booster-release.json` only inside the
temporary staged release archive. The marker is never committed to the source
tree.

Its exact schema is:

```json
{
	"schema": "ran-booster-core-release",
	"schema_version": 1,
	"version": "0.1.0-alpha.24",
	"commit": "0123456789abcdef0123456789abcdef01234567"
}
```

The version must exactly match the installed plugin `Version` header, and the
commit must be 40 lowercase hexadecimal characters. Extra fields are rejected.
`scripts/verify-release.sh` confirms the marker, archive path set, selected
immutable commit, plugin header, locally calculated ZIP digest, and locked
updater identity agree.

The marker is a distribution-provenance signal, not a cryptographic
authenticity claim. GitHub's release identity and asset SHA-256, the updater's
local re-hash, and exact archive-header checks remain the trust boundary.

Copying or hand-authoring a marker is not a supported installation workflow.
Use a verified release ZIP.

## Shared-updater handoff

Core loads lock-pinned `rocketsarenostalgic/wp-release-updater` after single-site
admission. The root Composer manifest declares runtime protocol 16.
The packaged runtime manifest (`runtime-copy.json`) and the active broker must
agree with that declaration. Physical copies with conflicting protocols refuse
target registration in either load order.

The updater discovers releases from metadata, verifies the selected ZIP at
install, and exposes the single confirmed exact-release hook
`ran_wp_release_updater_install_exact_release_v1`. Core's bundled
`rocketsarenostalgic/booster-github` provider shares this copy. Example
installations with a separate runtime need a compatible release and composition
proof. See
[GitHub Example #17](https://github.com/RocketsAreNostalgic/ran-booster-github-example/issues/17)
and [standalone Example #7](https://github.com/RocketsAreNostalgic/ran-wp-release-updater-example/issues/7).

GitHub provider beta.25 retains beta.24's release-list reports and digest
details. Provider #126 adds an optional source code to existing failures.
For a transport failure, `wp_http.` identifies the WordPress HTTP API
boundary. A plugin can supply the original `WP_Error` code there. A
rate-limited release list carries `release_updater.rate_limited`. Core
screens these identifiers when accepting the failure and writing log context.

The previously inspected Bitbucket, Migrator and retired add-on archives carry
no updater copy.

The active updater target reports the latest native outcome from this request
as `last_native_outcome`, with `null` when absent. Core continues to project
its existing status fields. The updater no longer uses target binding option
rows for native outcomes or locking. Core persists native release update
outcomes in Activity: recoverable PHP fatals that interrupt an in-progress
update are recorded at PHP `shutdown` as unconfirmed, whereas hard process
kills (such as OOM or `SIGKILL`) terminate before `shutdown` runs and write no
outcome row.

Branch working-copy refusal remains `policy_blocked`, with generic
Updates/file-modification advice. Native release refusal uses
`ran_wp_release_updater_target_is_working_copy` and “Version-control working
copies and symlinked package directories cannot be overwritten by release
updates.” Core shows “Published release status needs attention.” The
working-copy override stays off. Core's stronger self-source guard includes
`composer.json` in `auto` mode. Operator-facing guidance is tracked in #889
and #834.

Core declares its exact target in manual mode when current policy permits, or
in disabled/forced-off mode otherwise. Disabled registration preserves the
updater's cached-offer and native mutation fences without contacting the feed.
If registration fails, Core removes only its cached offer and denies only its
exact native update target through WordPress's existing hooks. Managed targets
retain their own declarations and policies.

Core's own target is declared directly through that retained public updater
registrar; it does not resolve provider code `gh` or require the GitHub provider
extension to be registered. Managed plugin and theme targets remain separate:
they continue to resolve the selected repository provider's
`RepositoryReleaseSupport` capability.

When discovery is enabled, Core declares the target with the public `manual`
policy. A newer verified public release may appear in WordPress's manual update
UI. Automatic installation remains disabled. Core self-updates work from the
Plugins screen **Update now** control, single-plugin upgrades, and **Dashboard →
Updates** bulk runs (alone or selected alongside ordinary non-Booster-managed
plugins). Once Booster begins replacing itself in a PHP request, Core
short-circuits subsequent hooks for ordinary plugins without lazy-loading
uncached Booster classes and fails closed if any Booster-managed package or a
second Core self-update attempts to execute in the same request.

Managed plugin and theme release targets are separate. Their configured Manual,
Automatic, or Disabled policies are not changed by the Core self-update mode,
and multi-item bulk updates of Booster-managed Releases packages continue to
fail closed so they update one at a time (`PU-005`).

## Administrator experience

The shared updater's raw Core notice is suppressed for the exact
`RocketsAreNostalgic/ran-booster` target. Nontechnical administrators are not
shown repository names, updater error codes, private/public feed guidance, or
manual-ZIP instructions in a global banner.

On Booster and Plugins screens, a qualified administrator viewing a detected
source checkout instead sees one informational notice:

> **Booster development detected**
>
> Core updates are disabled to protect this source checkout.

An administrator can dismiss the notice with its dismiss control. The notice
describes this site's checkout, so its dismissal is site-scoped by design. It is
stored for the user against the state token `source-checkout-v1`, through user
meta without a blog prefix because multisite is not supported. Supporting it
means deriving the key per blog from `CoreSelfUpdateDevelopmentNotice::USER_META_KEY`,
the one constant that names the storage identity; the dismissal endpoint, the
notice and uninstall all start from it. The credential-expiry and background-failure notices are
network-level by intent: they describe credentials and deployments that the
whole installation shares. Other administrators keep their own state, and a
future change to the notice text raises the token so it reappears. See
[multisite groundwork](multisite-groundwork.md).

Dismissal changes only visibility: source-checkout detection, the disabled Core
update path, the Troubleshooting status and the same sentence inside the
local-development guidance are unchanged. Requests need the `manage_options`
capability and the shared development-notice nonce, and an unknown state token
saves nothing. Uninstall removes the stored value.

The notice appears only for the positive `source_checkout` reason. An old,
hand-copied, or otherwise unverified installation remains safely runtime-only
without being mislabeled as a development checkout.

The passive state is available to qualified administrators at:

```text
Booster → Troubleshooting → Installation → Core updates
```

The ordinary message explains whether Core updates are available or safely off.
Updater state, diagnostic code, offered version, check times,
and release-marker provenance remain collapsed under **Technical details**.
Opening the page and expanding those details performs no remote request.

Core self-update checks do not create Booster Deployment activity. The shared
updater's own debug events use WordPress debug logging and are not represented
as Booster's temporary debug capture.

## Operator workflows

### Normal development

Keep the mode unset or set it to `auto`. Confirm the plugin directory contains
the expected source metadata. Troubleshooting should report that Core updates
are off for a source installation.

Do not use **Update now** as a test against the working checkout. Use a
disposable installation.

### Disposable self-update test

1. Install a clean copy in a disposable WordPress installation.
2. Back up or discard any local changes.
3. Set `RAN_BOOSTER_SELF_UPDATE_MODE` to `enabled`.
4. Trigger a normal WordPress update check.
5. Confirm only a newer verified release is offered.
6. Run the manual update and verify the installed version and plugin state.
7. Remove the override or restore `auto`.

`enabled` bypasses source and marker detection intentionally. It does not enable
background installation.

### Emergency freeze

Set the mode to `disabled`. Core remains loaded and continues participating in
shared-updater runtime arbitration, but it makes no self-update feed request and
cannot create a native Core update offer.

This is narrower than `DISALLOW_FILE_MODS`, filesystem permission changes, or
globally disabling updates, all of which affect unrelated WordPress package
operations.

### Missing or invalid marker

An installation made from a pre-marker ZIP, a hand-copied directory, or an
altered package remains runtime-only in `auto`. The installed plugin continues
working.

To restore ordinary manual update discovery, install a current verified Booster
release ZIP. Do not repair the marker by hand. The explicit `enabled` override
is reserved for disposable testing, not recovery on a maintained site.

### Release-feed failure

An official installation continues running when GitHub is unavailable, rate
limited, or returns an invalid release. Booster retries through the updater's
bounded cache and cooldown behavior. Troubleshooting shows a short friendly
message; exact codes and check times are available only under Technical
details.

If a release must be installed manually, obtain the one ZIP from the approved
GitHub Release and compare its SHA-256 with the release asset `digest` returned
by GitHub before installation.

## Release and verification sequence

The shared updater must be released before Core pins it. Reusing an older
package version is unsafe because a mixed older copy with the same version
could win path arbitration and lack the current native-ZIP or
`nativeDiscovery` behavior.

The dependency order is:

1. release the shared updater Composer library from an exact tag and commit;
2. update Core's Composer constraint and exact lock;
3. update every exact package-version assertion in build, verification, and CI;
4. run Core's focused and full checks;
5. commit the complete Core runtime and documentation slice;
6. build the Booster ZIP from that immutable Core commit;
7. verify the internal marker, GitHub asset digest and locally computed ZIP
   SHA-256; and
8. prove both source/runtime-only and official/manual-only behavior in
   disposable WordPress installations.

Release Please owns version proposals, version sources and changelogs. Its
action does not create the WordPress ZIP or publish the GitHub release directly.
An ordinary pull request builds one runtime archive and runs the full source and
WordPress matrix against it. Its merge to `main` reuses that evidence only when
the exact pull request, successful Quality run, immutable artifact and tested
Git tree all agree; missing or stale evidence, non-merge pushes and changes to
the trust-defining workflow files fall back to the full suite.

The automated Release Please pull request is reduced only after a fail-closed
validator proves that its head changes exactly the four expected generated
release files and keeps their versions and accepted changelog history aligned.
Quality builds the publishable ZIP from that exact pull-request head and runs a
focused install, activation and installed-identity readback. After the proposal
merges, main Quality admits and re-uploads those exact verified bytes. The
Release Please workflow then proves the merge and source identities, downloads
that exact Quality artifact, creates or resumes a draft, attaches and
byte-verifies the ZIP, and publishes only under the explicitly enabled
immutable-release contract. While the release is a draft, readback selects its
unique release-list entry matching the already established exact tag and merged
commit, then downloads the two named assets by ID. Tag-based release readback
begins only after publication.

The completed native-ZIP set is updater `v1.6.0-beta.1`, Core
`v0.1.0-alpha.29` and Release Deployments `v0.1.0-alpha.4`. Exact commits,
assets, digests, hosted replacement proof and controlled-site cutover are
retained in the private release review archive.

The hosted private-feed proof used a temporary process-only, host/path-scoped
token shim and then removed it. That proves the released archive and WordPress
replacement path, not supported private Core credential UX. Core's shipped
anonymous registration still fails closed against a private repository.

## Acceptance evidence

A releasable Core change proves:

- source `auto` resolves to disabled without consulting a hostname or general
  WordPress environment flag;
- valid official marker `auto` resolves to enabled;
- explicit `enabled` and `disabled` overrides win as documented;
- invalid configuration and every invalid marker shape fail closed;
- runtime-only still selects a compatible updater runtime;
- runtime-only retains exact-Core disabled/forced-off registration and native
  admission fences without starting a Core feed request;
- the exact raw Core updater notice is suppressed while managed package notices
  pass through;
- a source checkout shows only the scoped, nontechnical development notice;
- Troubleshooting reads passive bounded diagnostics and escapes every field;
- background Core installation remains forced off when discovery is enabled;
- the release ZIP alone contains the generated marker; and
- the verified archive exactly matches the committed Core, locked updater
  runtime, and generated file allowlist (the marker and the built-with
  package record, which the marker validation never reads).

See [Package update orchestration](package-update-orchestration.md) for the
larger managed-release and branch deployment model. Historical alternatives and
reconsideration triggers remain in the private architecture review archive.

## Settings and explicit checking

Booster Settings exposes the **Booster core updates** (**Check for Booster
core updates**) discovery preference. Missing or saved `true` requests `auto`;
saved `false` disables discovery on verified releases. Installation provenance
(`source_checkout` or `release_marker_missing_or_invalid`) takes precedence over
any dormant saved preference whenever `RAN_BOOSTER_SELF_UPDATE_MODE` is not
explicitly overriding the mode: Settings renders the switch disabled and Off
with no hidden `0` fallback input and a disabled **Save setting** button, and
the server-side save path refuses mutations to `self_update_discovery` while
leaving any dormant saved value in `wp_options` untouched. Any defined
`RAN_BOOSTER_SELF_UPDATE_MODE` locks the field: `auto` still enforces
provenance eligibility; `disabled` and invalid modes stay locked Off; `enabled`
remains a code-only bypass locked On. General Save never changes a dormant saved
value shadowed by a constant or installation provenance.

The exact Core target remains registered with manual/disabled/forced-off policy,
a fresh operation guard, and a fresh descriptor-admission callback. The selected
beta.16 updater samples the effective Core policy before native feed discovery;
it also filters cached offers and rechecks admission during acquisition/install.
General Save does not install. Check now is a separate authorized action that refreshes target state,
invalidates WordPress's recent plugin-check transient, then calls
`wp_update_plugins()`; other plugins may also be checked. A five-minute cooldown
and a two-minute recoverable claim bound duplicate requests. Expiry permits
recovery of an interrupted claim; it cannot interrupt a blocking call, and an
older claimant cannot finalize a replacement claim.

Only the exact updater start/completion observation establishes a successful
Core check. Passive target timestamps, an accepted refresh and WordPress's
global `last_checked` do not. Settings shows unknown when no success is proved,
and retains the latest successful timestamp separately from the latest outcome.
Update now uses WordPress's native manual upgrade path (including the Plugins
screen AJAX action and Dashboard → Updates alongside ordinary plugins); the
updater reacquires/verifies the archive and WordPress installs it. No background
install is enabled.

## Discovery guard uptake and qualification boundary

Registration reads the saved preference directly, so a new request cannot use a
stale object-cache value to register enabled after off was saved. The beta.16
operation guard re-reads the same effective policy before native discovery:
defined code overrides still take precedence over saved preference, and a saved
false value denies discovery when no defined code mode shadows it. Explicit Check separately rechecks policy before
orchestration. The descriptor callback remains the candidate/offer and native
installation admission fence.

Core #584 composes that guard before descriptor admission. Existing Core
registration fencing continues to fail closed when a selected physical runtime
copy lacks the required contract, including older copies. No dummy lifecycle
callbacks or transport interception are used. Exact real native-filter proof
and independent review must be bound to the integrated PR tuple before
admission; this source description is not Core release, installed-site, or
operator acceptance.

## Signed security advisories

When Core update checks are active, Booster fetches a static, Ed25519-signed
`advisories.json` file from `RocketsAreNostalgic/ran-booster-advisories` on GitHub every
12–24 hours (sending only `User-Agent: RAN-Booster/<version>`, with no site
URL, installation ID, credentials, or usage statistics; GitHub processes the
HTTPS request under GitHub's privacy policy and provides no IP or access logs
to Rockets Are Nostalgic). Advisory checks carry security and compatibility
notices only, are a best-effort informational convenience provided AS-IS under
GPL-2.0-or-later rather than a real-time monitoring service or SLA, and do not
replace testing updates or subscribing to GitHub Security Advisories. Disable
anytime in Booster → Settings or with `define( 'RAN_BOOSTER_ADVISORIES', false );`
in `wp-config.php`.

Booster sends no usage statistics today. If optional usage statistics are
offered in a future release, they will always be off by default and require
explicit opt-in.

When `RAN_BOOSTER_ADVISORIES` is not explicitly set to `true`, advisory
fetching follows the same Core self-update admission gate (valid
`ran-booster-release.json` marker, no `.git` or `composer.json` working tree,
and `RAN_BOOSTER_SELF_UPDATE_MODE !== 'disabled'`) and strictly honors
`WP_HTTP_BLOCK_EXTERNAL` and `WP_ACCESSIBLE_HOSTS`. Outgoing requests never
attach saved GitHub PATs and strip `Authorization`, `Referer`, `Cookie`, and
`home_url()`/`site_url()` across both `github.com` and the `302` redirect to
GitHub's release asset host. Target matching (`booster`, `php`, `wp`) runs
100% locally in PHP, and expired or unverifiable feeds degrade silently.
