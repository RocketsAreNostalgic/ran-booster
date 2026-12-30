# Portability API 6

Portability API 6 is Core's narrow, request-local adoption boundary for a
trusted source bridge. It reviews one already-installed plugin or theme, checks
locally whether Booster already manages an installed package, and may adopt that
package into Booster with deployment policy forced to Disabled.

It is not the Transporter Blueprint format, a general migration API, or an
installer. The [Transporter Blueprint guide](portability-briefcase.md) documents
the separate Blueprint ZIP workflow.

Portability API 6 replaces API 5. There is no compatibility path: a bridge that
requires exact API 5 does not register on an API 6 host. Source bridges must
still qualify their API 6 forwarding and compatible host; Core publication does
not certify or publish a satellite. See the
[WP Pusher migration status](operator-journeys.md#migrate-retained-wp-pusher-packages)
before using Migrator.

## Version and service delivery

A consumer must require exact Portability API 6:

```php
add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! defined( 'RAN_BOOSTER_PORTABILITY_API_VERSION' )
			|| 6 !== RAN_BOOSTER_PORTABILITY_API_VERSION ) {
			return;
		}

		add_action(
			'ran_booster_portability_ready',
			static function (
				\RAN\AddOn\Portability\PortabilityFacade $portability
			): void {
				// Retain this request-local facade only for this request.
			},
			10,
			1
		);
	}
);
```

The ready action fires once on `plugins_loaded` at priority 100, after provider
registration is sealed and before Core binds its dashboard. A late listener is
not replayed. The callback receives only the portability facade; it does not receive
Core's container, repositories, provider clients, credential store, filesystem
paths, or cleanup authority.

Portability API 6 is independently versioned. A source bridge does not need
Add-on API 18 or Provider API 17, although Core continues to use its registered
providers internally.

A source bridge may separately feature-detect Core's additive
`TransporterRowAdminInteractionFacade` to return one checked or imported source
row without a page refresh. Core derives the target from bounded presentation
identity based on the installed candidate, never from a source row ID, source
key or source revision. This presentation transport does not change
Portability API 6 authorization, review, Apply, target verification or
read-only source ownership. See
[Enhanced administration interaction API](enhanced-admin-interactions.md).

## Candidate contract

Construct one immutable
`\RAN\AddOn\Portability\PortabilityCandidate` with:

- `type`: `plugin` or `theme`;
- `identifier`: installed plugin basename or theme stylesheet;
- `display_name`: non-empty display-safe text, at most 191 bytes;
- `provider_code`: a registered provider code;
- `repository`: a normalized repository locator without embedded credentials,
  query, or fragment;
- `branch`: non-empty and at most 255 bytes;
- `subdirectory`: `null` or a normalized relative path of at most 255 bytes;
  and
- `credential_id`: `null` or an existing Core credential-profile ID matching
  `[A-Za-z0-9_-]{3,64}`.

The candidate deliberately has no source row ID or fingerprint, provider-issued
repository ID, public/private assertion, credential value, path, ZIP, artifact,
session, requested policy, or cleanup instruction. Core independently resolves
provider identity and privacy.

## Review and Apply

The bridge owns its source state and uses the facade in this order:

1. Fresh-read and validate the source record.
2. Build the current candidate.
3. Derive the review action with
   `nonce_action( 'review', $candidate, null )`, create that WordPress nonce, and call
   `review( $candidate, $nonce )`.
4. Display the returned closed action, reason, message, and opaque `v1:`
   fingerprint.
5. Before Apply, fresh-read the source again and require its bridge-owned
   fingerprint to be unchanged.
6. Derive the Apply action with
   `nonce_action( 'apply', $candidate, $review->fingerprint )`, create that
   WordPress nonce, and call
   `apply( $candidate, $review->fingerprint, $nonce )`.
7. Leave source plugin records untouched: all Booster migrators are strictly
   read-only against source plugin tables and use `is_package_managed()` to
   detect packages already managed by Booster.

The review fingerprint binds the complete candidate, the provider-resolved
repository identity and privacy, and the review action and reason. The Apply
nonce binds the candidate digest and that exact fingerprint. Apply repeats the
review from live state and refuses with `review_changed` when the recomputed
fingerprint differs. Every provider, including GitHub, is reviewed and applied
the same way.

`nonce_action()` scopes a nonce; it neither creates a nonce nor grants authority.
Core independently checks `manage_options`, both the applicable plugin or theme
installation and update capabilities (`install_plugins` and `update_plugins`, or
`install_themes` and `update_themes`) for Apply, the nonce, installed identity,
provider resolution, credential selection, privacy, current review action, and
managed state.

Review returns one of:

- `adopt`: installed and unmanaged;
- `managed`: already managed with the exact expected tuple;
- `protected`: conflicting, stale, or malformed management exists; or
- `blocked`: identity, provider, credential, destination, capability, nonce,
  coexistence, layout, source-conflict, or runtime checks prevent safe adoption,
  or site policy pauses the package's source: on a site that is not a
  development site, branch sources and Preview tracks are paused until the site
  allows them (reason `forbidden`, see [General settings](settings.md)). When
  WP Pusher or any plugin declared via `ran_booster_conflicting_plugins` is
  active (or active plugin state cannot be verified), both `review()` and
  `apply()` return `blocked` with reason `conflicting_plugin_active`. Apply on
  a paused or conflicting site returns the same `blocked` result.

The facade never returns `install`. Apply returns `adopted`, `unchanged`,
`blocked`, or `failed`. `target_verified` is true only for `adopted` or
`unchanged` after exact readback proves the identifier, provider identity,
repository, branch, subdirectory, credential profile, provider privacy, and
Disabled policy.

## Local managed-package presence check

`PortabilityFacade::is_package_managed( string $type, string $identifier ): ?bool`
checks locally whether Booster already has a management record for one installed
plugin (`dir/file.php`) or theme (`stylesheet`):

- **Zero network calls:** Reads only Core's local `PluginRepository` or
  `ThemeRepository` for exact canonical identifier presence and never contacts a
  remote Git host.
- **Capability and runtime gate:** Enforces the same single-site runtime and
  `manage_options` read boundary as `review()` and `report_failure()`.
- **Minimal disclosure:** Returns strictly `true` (managed by Booster),
  `false` (not managed by Booster), or `null` (actor lacks capability,
  unsupported runtime, invalid `$type` or `$identifier`, or Core package storage
  is unavailable). It never exposes repository URLs, branches, deployment
  policies, credentials, or storage exceptions.

## Display-safe saved credential choices

`PortabilityFacade::available_credentials( string $provider_code ): array`
is an additive, feature-detectable (`method_exists( $portability, 'available_credentials' )`)
read-only method on Portability API 6 that lists saved Booster credential
choices for one currently registered provider:

- **Return shape:** `list<array{id: string, label: string}>` containing only
  the opaque Core credential profile ID (valid for `PortabilityCandidate::$credential_id`,
  including `'constant'` when a valid `wp-config.php` deployment credential is
  configured) and its single-line display label.
- **Zero secret or metadata leakage:** Performs zero network calls and never
  returns secret material, configuration fields, store paths, service handles,
  in-memory temporary credentials, destroyed credentials, or expiry/permission
  claims (preserving `PT-006`, `PT-008`, `PT-015`, `PT-017`, and `PT-018`).
- **Capability, runtime, and provider boundaries:** Requires supported
  single-site runtime, `manage_options`, and Booster's saved-credential
  authority (`CredentialAuthority::held()`, requiring `manage_options` and
  `activate_plugins`). Fails closed with `array()` when unauthorized, on
  multisite, for unknown/unregistered/disabled or non-credential providers, or
  on invalid provider codes. When encrypted sidecar storage is unavailable, it
  degrades safely to any valid read-only deployment constant profile (or
  `array()`).
- **Recommended admin selector reuse:** Source bridges rendering a credential
  picker on Booster's Transporter surface should reuse Booster's native
  `<select>` pattern (labeled `<select>` with a leading empty `<option value="">`
  for public repositories and escaped `id`/`label` options matching Transporter
  Blueprint review and Connect forms) so the control stays WCAG 2.2 AA
  compliant and usable without JavaScript.

## Closed first-party failure reporting

`PortabilityFacade::report_failure( string $addon_slug, string $reason, mixed $error_code = null ): bool`
records a bounded site-level `addon.report` failure in Activity and Booster's
debug logger without accepting free text, raw SQL or provider payloads.

- `$addon_slug` must be a short lowercase add-on identifier (`[a-z][a-z0-9-]{0,63}`).
- `$reason` must match Core's closed allowlist: `addon.source_tables_missing`,
  `addon.source_schema_unsupported`, or `addon.source_read_failed`.
- `$error_code`, when supplied for a database read error, must be an integer
  from `0` to `999999` (`null` omits it); non-integer values fail closed even
  from callers without `declare(strict_types=1)`.

`report_failure()` returns `true` when the Activity row was persisted. It
returns `false` on validation or authorization refusal, unsupported runtimes,
best-effort hourly per-add-on-and-reason deduplication, or write failure.

## Declaring conflicting deployment plugins

External migration add-ons may declare the legacy deployment plugin they replace
via the additive `ran_booster_conflicting_plugins` filter without changing
`PortabilityFacade::API_VERSION` or maintaining a vendor list in
Core:

```php
add_filter(
	'ran_booster_conflicting_plugins',
	/**
	 * @param array<string, string> $plugins
	 * @return array<string, string>
	 */
	static function ( array $plugins ): array {
		$plugins['legacy-tool/legacy-tool.php'] = 'Legacy Tool';

		return $plugins;
	}
);
```

- **Contract:** Return `array<string, string>` mapping an exact WordPress plugin
  basename (`dir/file.php`) to a non-empty single-line plain-text display label.
- **Core invariants and validation:**
  - Built-in WP Pusher (`'wppusher/wppusher.php' => 'WP Pusher'`) is always
    enforced and cannot be removed or overridden by filter callbacks.
  - Booster itself (`ran-booster/ran-booster.php` and the active Booster
    installation basename) is always ignored.
  - Every callback-supplied entry must use valid two-segment `dir/file.php`
    plugin basename syntax (no path traversal, backslashes, or control
    characters) and a non-empty single-line plain-text label of at most 80
    characters (no control characters or `<`/`>`). Invalid entries fail closed
    and are ignored.
  - Core caps the resolved registry at 16 total declared entries (including
    built-in WP Pusher) and isolates `apply_filters()` against `Throwable` so a
    failing callback never breaks Core or weakens WP Pusher enforcement.
- **Runtime scope:** Enforcement is active-check only (site-active or
  network-active) with zero persisted state. Every valid active entry receives
  the same coexistence boundary as WP Pusher: `activate_plugin` block, package
  mutation refusal, Portability API 6 `review()` and `apply()` blocking
  (`conflicting_plugin_active`), queued `DeploymentWorker` pause, and Booster's
  persistent admin warning notice.

## Source bridge and operator ownership

Core is source-agnostic. A bridge must own source-version and schema checks,
read-only source reads, source fingerprints, and bounded UI. Core never loads
source-plugin code or receives source storage identifiers. All Booster
migrators are strictly read-only against source plugin records: they never
modify or delete source rows, so switching back remains safe until the
administrator chooses to uninstall the legacy plugin through WordPress.

The supported WP Pusher migration is implemented by the separate, removable
[RAN Booster WP Pusher Migrator](https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator#readme)
plugin. Its bounded Overview and Transporter UI
uses the migration presentation hooks
documented in the [admin composition contract](admin-composition-contract.md);
those hooks do not expand this adoption-only API.

The safe operator sequence is:

1. Confirm a supported WP Pusher schema, then deactivate WP Pusher everywhere.
   It must not be site-active or network-active during assessment or cutover.
2. Install and activate the migrator. Review each retained row and configure a
   new Booster credential profile where a private repository requires one.
   Legacy credential values are never read or transferred.
3. Apply one row at a time. The package remains installed, becomes
   Booster-managed with Disabled policy, and its retained WP Pusher row stays
   untouched; the migrator marks adopted packages **Already managed by Booster**
   locally via `is_package_managed()`.
4. Keep WP Pusher inactive while using Booster (if you decide to switch back
   before uninstalling WP Pusher, deactivate Booster first before re-activating
   WP Pusher).
5. Once every needed package is managed in Booster (including any manually
   migrated unsupported rows such as GitLab), review WP Pusher's uninstall
   effects and, if desired, delete it through the normal WordPress Installed
   Plugins screen. WP Pusher's own uninstaller removes its settings and package
   table and attempts to revoke this site's license activation. This is a
   separate operator action; the bridge does not perform it.
6. Confirm the site's activation is gone in the WP Pusher dashboard. Revoke the
   site manually there if it remains.
7. Review and remove any WP Pusher Push-to-Deploy webhooks at their provider
   separately. The bridge does not know or delete remote hooks.
8. Verify the migrated packages, then deactivate and delete the migrator.
   Migrated packages remain managed by Core.

Review, Apply, cancellation, bridge deactivation, and bridge deletion remove no
source data. The bridge leaves WP Pusher's settings (including its license key
and unknown options), package table, rows, and plugin files completely
untouched. It does not run WP Pusher's uninstall routine or contact its license
service.

## Recovery from live truth

| Current source and target state                                 | Safe interpretation and action                                                                                                                                               |
| --------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Source row exists; Booster target is absent                     | Review and adopt                                                                                                                                                             |
| Source row exists; Booster already manages that target          | Shows **Already managed by Booster** via `is_package_managed()` (confirms Booster manages that installed package identifier, not that it matches the source repository; review Booster settings if it should point elsewhere) |
| Source changed, duplicates exist, or target conflicts on review | Block; correct the live state and perform a fresh review                                                                                                                     |

The bridge must not persist a migration saga, session, ZIP, expiry worker,
credential bytes, or duplicate target-state record. Lost responses and retries
reconcile from the two live authorities.

## Deliberate limits

Portability API 6 does not provide:

- package installation, file replacement, activation, or deployment enablement;
- credential creation, transfer, secret display, validation, or deletion
  (`available_credentials()` lists only opaque profile IDs and display labels);
- source registration, callbacks, cleanup handles, or arbitrary Core services;
- Blueprint archives, whole-site, database, uploads, content, or multisite
  migration; or
- safe active-active operation between Booster and a source deployment plugin.

Material rejected approaches and their reconsideration triggers remain in the
private architecture review archive; they are not public runtime contracts.

## Version changes

API 6 adds `is_package_managed( string $type, string $identifier ): ?bool` for
local-only managed-package presence reads with zero remote network calls and
minimal disclosure, and later adds the concrete, feature-detectable
`available_credentials( string $provider_code ): array` read seam returning
display-safe `list<array{id: string, label: string}>` choices without bumping
`API_VERSION`. Candidate keys, nonce action prefixes, canonical candidate
and review hash payload version 4, and the `v1:` fingerprint format are
unchanged.

Blueprint V3, which can carry a public repository lookup credential, did not
change Portability API 5.

API 5 removes the API 4 `provider_expectation`: the review result no longer
carries it, `nonce_action()` and `apply()` no longer accept it, and Apply no
longer refuses with `provider_selection_changed`. The canonical candidate and
review hash payloads move to version 4, so a review or Apply nonce generated
under API 4 is not accepted; review again. Candidate keys, nonce action
prefixes and the `v1:` fingerprint format are unchanged.

API 3 introduced snake_case PHP methods, named parameters and promoted
properties. It required a matching source bridge; API 2 callers are not
compatible. Authorization and fresh review/apply checks remain mandatory.
