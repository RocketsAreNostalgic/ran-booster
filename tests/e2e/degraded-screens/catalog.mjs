/**
 * Single source of truth for RAN Booster's on-demand degraded-screens catalog.
 *
 * Tracks all nine non-happy-path screen categories defined for pre-release
 * visual and accessibility sign-off, together with the executable scenario
 * metadata bound into the Playwright suite and generated HTML contact sheet.
 */

const cat = (id, slug, title, phase, status, summary, remaining = []) =>
	Object.freeze({
		id,
		slug,
		title,
		phase,
		status,
		summary,
		remaining: Object.freeze(remaining),
	});

const sc = (categoryId, id, title, screen, description, expectedSignals) =>
	Object.freeze({
		id,
		categoryId,
		title,
		screen,
		description,
		expectedSignals: Object.freeze(expectedSignals),
	});

export const DEGRADED_SCREEN_CATEGORIES = Object.freeze([
	cat(
		1,
		'provider-clashes-missing-suppliers',
		'Provider clashes & missing suppliers',
		3,
		'covered',
		'Conflicting GitHub and non-GitHub provider registrations, failing provider add-on signature, deactivated catalog vs. non-catalog providers with managed packages, Extensions mixed row states and incompatibility snackbar, Troubleshooting Unavailable inline recovery steps, and external non-bundled provider trust notice in Overview and the credential modal.'
	),
	cat(
		2,
		'credential-storage-secret-failures',
		'Credential storage & secret failures',
		3,
		'partial',
		'Missing storage and manual setup, database key without configured path reset recovery, DISALLOW_FILE_MODS disabled fallback, orphaned ciphertext RESET STORAGE recovery, unreadable storage file (distinct from missing DB key), direct-PHP server-cron storage warning (#2236/#2335), Reconnect existing storage offer, constant credential fallback, non-HTTPS admin warnings, and Troubleshooting worst-case rollup.',
		[
			'Staging-copy origin mismatch (#2269)',
			'Healthy-storage reset (not yet shipped in Core)',
			'Non-POSIX / unsupported host (host-impossible on POSIX runner)',
		]
	),
	cat(
		3,
		'credential-lifecycle-validation-authority',
		'Credential lifecycle, validation & authority edge states',
		3,
		'covered',
		'Expiring-soon and expired credential banners & summary cards, missing credential profile notice on a managed package, pre-save provider-invalid rejection, Credential type-change re-validation failure, Validate failure alignment, stale public lookup warning & error state, delete confirmation with explicit private dependents (excluding Default/null packages), and Swap credential consumers dialog with active dependents.'
	),
	cat(
		4,
		'environment-coexistence-locks',
		'Environment & coexistence locks',
		2,
		'partial',
		'DISALLOW_FILE_MODS locked Settings and Provider surfaces, WP Pusher active coexistence conflict notice, invalid and > 100 managed-package inventory warnings on Troubleshooting, and disabled/invalid Core self-update policy states.',
		[
			'Multisite refusal (host-impossible on single-site harness)',
			'PHP < 8.3 bootstrap guard notice (host-impossible on PHP 8.3+ runtime)',
		]
	),
	cat(
		5,
		'deployments-package-safety-working-copies',
		'Deployments, package safety & working copies',
		3,
		'covered',
		'Stalled worker (> 30 min) reconcile UI, held Needs attention push and failed attempt detail, local .git working-copy badge / connect guard / blocked Reinstall / Danger Zone delete refusal, paused Branch sources notice and Core failure status resilience against malformed add-on filters, subfolder install lookup when root is already managed, and WordPress.org Branch-only connect warning (#2331/#2337).'
	),
	cat(
		6,
		'releases-switch-failures',
		'Releases & Switch-to-Releases failures',
		3,
		'partial',
		'Installed preview release waiting notice and excluded pre-release track status, non-immutable release warning on Automatic updates, Go-back rollback confirmation dialog, invalid release ZIP diagnostic card and cooldown/kept Switch-to-Releases check state, and branch-to-releases retained webhook cleanup prompt.',
		[
			'Non-immutable release warning on existing packages ([data-ran-booster-release-not-immutable-warning])',
			'Host-plan gate refusal (plan_feature_unavailable / HTTP 402 — external Bitbucket provider add-on)',
		]
	),
	cat(
		7,
		'webhooks-delivery-failures',
		'Webhooks & delivery failures',
		3,
		'covered',
		'Plain-HTTP webhook endpoint warning, missing/unverified webhook secret state, DISALLOW_FILE_MODS webhook secrets and repository detail refusal, mismatched remote webhook / SSL verification off drift warning, provider webhook setup failure notices (HTTP 403 and HTTP 404), and in-place Booster-created webhook secret replacement rollback & ambiguous failure notices (#1814).'
	),
	cat(
		8,
		'transporter-migrator-edge-states',
		'Transporter & Migrator edge states',
		3,
		'partial',
		'Wrong-password and corrupt Blueprint archive errors, management_conflict / malformed_management / repository_source_conflict / self_update_blocked review rows, opt-in unticked Adopt rows with local Name & Update URI mismatch warnings, partial apply failure, WP Pusher coexistence conflict rows, and preview time-budget exhaustion notice (#1875).',
		[
			'Unreviewed / non-branch commit warning (#1914 — open, not yet shipped in Core)',
			'WP Pusher Migrator API-mismatch notice (external ran-booster-wp-pusher-migrator add-on)',
		]
	),
	cat(
		9,
		'custom-role-restricted-capabilities',
		'Custom-role & restricted-capability states',
		3,
		'covered',
		'Custom roles with partial capabilities: gated Allow branch sources toggle, Transporter adopt refusal vs. fresh install allowed, Install Plugin/Theme Connect withholding and Transporter apply refusal without install_plugins / install_themes capabilities, Branch & Releases connect gated without update capabilities, Danger Zone delete gated without delete capabilities, and Extensions install/activate permission notices with disabled Inactive state without install or activate capabilities.'
	),
]);

export const DEGRADED_SCREEN_SCENARIOS = Object.freeze([
	// Category 1: Provider clashes & missing suppliers
	sc(
		1,
		'cat1-provider-clashes-and-troubleshooting',
		'Conflicting GitHub & non-GitHub provider plugins with Troubleshooting recovery',
		'Overview (conflict notices) & Troubleshooting -> Installation',
		'Activates two inert plugins claiming GitHub (supersede_github) and two claiming Bitbucket ("bb"). Verifies Overview conflict warning notices and Troubleshooting -> Installation auto-expanded Unavailable GitHub card with More than one add-on recovery steps.',
		[
			'Overview displays GitHub supersede conflict warning naming both claimants',
			'Overview displays non-GitHub provider "bb" conflict warning',
			'Troubleshooting auto-expands #ran-booster-github-provider-diagnostics with Unavailable badge',
			'Inline Steps to fix recovery guidance for More than one add-on',
		]
	),
	sc(
		1,
		'cat1-github-addon-failed-to-load',
		'GitHub provider add-on incompatible API signature failure',
		'Troubleshooting -> Installation',
		'Activates one inert plugin claiming GitHub with an invalid Provider API factory signature. Verifies GitHub Unavailable status, Add-on failed to load supplier label, and inline recovery steps.',
		[
			'GitHub provider status reports Unavailable',
			'Supplier reports Add-on failed to load',
			'Inline Steps to fix guidance advises deactivating or updating the failing add-on',
		]
	),
	sc(
		1,
		'cat1-missing-catalog-vs-non-catalog-provider',
		'Deactivated catalog vs. non-catalog provider with managed packages',
		'Managed Plugins & Package Edit',
		'Seeds managed plugins for deactivated catalog provider "bb" (Bitbucket) and unknown non-catalog provider "zz". Verifies both render cleanly on Managed Plugins and Edit settings, with catalog provider routing toward Extensions and non-catalog omitting Extensions routing.',
		[
			'Managed Plugins renders both missing-provider rows cleanly with unavailable provider cues',
			'Edit settings for catalog provider "bb" links to Extensions/provider restoration',
			'Edit settings for non-catalog provider "zz" withholds Extensions link while keeping Stop managing available',
		]
	),
	sc(
		1,
		'cat1-extensions-mixed-states',
		'Extensions catalogue mixed row states & incompatibility snackbar',
		'Extensions',
		'Seeds an installed ran-booster-bitbucket plugin (requiring a different Provider API version) alongside uninstalled WP Pusher Migrator on the Extensions screen. Verifies Incompatible badge/disabled button copy, Not installed card state, and the incompatibility warning notice/snackbar (?ran_booster_extension_result=incompatible) under strict Axe WCAG 2.2 AA enforcement.',
		[
			'Bitbucket card shows Incompatible badge, disabled Incompatible button, and version incompatibility copy',
			'WP Pusher Migrator card shows Not installed badge',
			'Incompatibility warning notice and snackbar render with zero Axe WCAG 2.2 AA violations on desktop and mobile',
		]
	),
	sc(
		1,
		'cat1-external-provider-trust-notice',
		'External non-bundled provider trust notice in Overview & credential modal',
		'GitHub -> Overview & Add credential modal',
		'Activates a single inert plugin superseding GitHub via a valid Provider API factory. Verifies [data-ran-booster-provider-trust-notice] renders on GitHub Overview and inside the Add GitHub repository credential dialog naming the supplying plugin.',
		[
			'GitHub Overview renders [data-ran-booster-provider-trust-notice] warning that an external plugin provides GitHub and can read its saved credentials',
			'Add GitHub repository credential dialog renders [data-ran-booster-provider-trust-notice] inside the modal',
		]
	),

	// Category 2: Credential storage & secret failures
	sc(
		2,
		'cat2-storage-key-without-path',
		'Database key present without storage path',
		'Settings -> Secure credential storage',
		'Seeds ran_booster_secrets_key_v1 with no storage path constant configured. Verifies open recovery heading ("Reset database encryption key"), typed RESET DATABASE KEY confirmation, invalid-phrase client-side validation (aria-invalid="true"), and zero Adopt button.',
		[
			'Diagnostic code: storage_key_present_without_path',
			'Heading h4: Reset database encryption key',
			'Typed confirmation input requiring RESET DATABASE KEY',
			'Invalid confirmation sets aria-invalid="true" with explicit error message',
			'Zero Reconnect existing storage button',
		]
	),
	sc(
		2,
		'cat2-storage-key-without-path-file-mods-disabled',
		'Key-without-path reset disabled by DISALLOW_FILE_MODS',
		'Settings -> Secure credential storage',
		'Seeds ran_booster_secrets_key_v1 without a path constant while DISALLOW_FILE_MODS is true. Verifies the disabled Reset database key fallback button, file-mods explanation copy, and zero Adopt button.',
		[
			'Heading h4: Reset database encryption key',
			'Disabled Reset database key button with aria-disabled="true"',
			'File-mods explanation bound via aria-describedby',
			'Zero Reconnect existing storage button',
		]
	),
	sc(
		2,
		'cat2-storage-missing-manual-setup',
		'Missing storage with expanded manual setup instructions',
		'Settings -> Secure credential storage',
		'Clean unconfigured site with setup_available status and expanded Custom setup instructions disclosure showing automatic placement guidance and manual wp-config.php / WP-CLI snippets.',
		[
			'Status badge: Setup available',
			'Primary Set up default storage action',
			'Expanded manual/custom setup instructions with copyable snippets',
		]
	),
	sc(
		2,
		'cat2-provider-non-https-warning',
		'Non-HTTPS admin warning on Provider credentials',
		'Settings -> GitHub (Credentials)',
		'Renders Provider credential settings over plain HTTP admin loopback so is_ssl() is false and verifies the non-blocking plain-HTTP transport warning notice.',
		[
			'Warning notice [data-ran-booster-http-transport-notice="plain_http"]',
			'Plain HTTP explanation advising HTTPS on remote or shared networks',
		]
	),
	sc(
		2,
		'cat2-troubleshooting-storage-attention',
		'Troubleshooting unified Secure storage & database attention state',
		'Troubleshooting -> Installation',
		'Seeds storage_key_present_without_path and opens Troubleshooting -> Installation. Verifies worst-case rollup badge ("Needs attention") and auto-expanded Secure storage & database panel showing both Credential storage and Database storage subsections.',
		[
			'Auto-expanded Secure storage & database panel',
			'Worst-case Needs attention badge rollup',
			'Credential storage and Database storage subsections rendered cleanly',
			'Link to Open secure credential storage settings',
		]
	),
	sc(
		2,
		'cat2-storage-orphaned-reset',
		'Orphaned encrypted storage file without database key (RESET STORAGE)',
		'Settings -> Secure credential storage',
		'Provisions default encrypted storage with a saved ciphertext file and deletes ran_booster_secrets_key_v1 (storage_key_missing). Verifies Storage needs attention badge, Start over with empty credential storage recovery heading, and typed RESET STORAGE confirmation.',
		[
			'Status badge: Storage needs attention (storage_key_missing)',
			'Heading h4: Start over with empty credential storage',
			'Typed confirmation input requiring RESET STORAGE',
			'Reset credential storage action button visible',
		]
	),
	sc(
		2,
		'cat2-storage-adopt-existing',
		'Reconnect existing authenticated sibling storage offer',
		'Settings -> Secure credential storage',
		'Provisions encrypted storage in one verified leaf under .ran-booster/, writes a valid credential, then retargets the Booster-owned wp-config.php constant to a sibling empty leaf. Verifies Existing Booster storage found heading, verified directory path, and Reconnect existing storage action.',
		[
			'Heading h4: Existing Booster storage found',
			'Verified storage directory displayed',
			'Primary Reconnect existing storage button with What this check proves popover',
		]
	),
	sc(
		2,
		'cat2-storage-unavailable-constant-credential',
		'Encrypted storage unavailable with constant credential configured',
		'GitHub -> Credentials & Plugins -> Install Plugin',
		'Seeds storage_key_present_without_path while configuring the provider constant credential in wp-config.php. Verifies GitHub -> Credentials keeps the storage-unavailable notice visible and write actions (Add/Edit/Delete) gated while rendering the read-only constant profile, completing read-only Validate with zero sidecar writes, and exposing the constant option in Install Plugin.',
		[
			'Storage-unavailable notice [data-ran-booster-provider-storage-notice] remains visible',
			'Write actions (Add credential, Edit, Delete) remain gated / absent',
			'Read-only constant credential row renders with Managed by deployment configuration copy and working Validate action',
			'Install Plugin Repository access select exposes the constant profile option with zero horizontal overflow and zero Axe violations',
		]
	),
	sc(
		2,
		'cat2-storage-unreadable-file',
		'Unreadable / corrupted encrypted storage file (distinct from missing DB key)',
		'Settings -> Secure credential storage',
		'Provisions encrypted storage with its database key intact, then corrupts ran-booster-store.json so it cannot be authenticated or read. Verifies storage_needs_attention with storage_authentication_failed diagnostics (distinct from storage_key_missing) and no RESET STORAGE offer.',
		[
			'Status badge: Storage needs attention (storage_authentication_failed)',
			'Storage card explains the secrets file could not be authenticated with the database key',
			'Zero Reset credential storage button offered for corrupted storage with DB key intact',
		]
	),
	sc(
		2,
		'cat2-storage-cli-cron-warning',
		'Direct-PHP server-cron storage path warning (#2236/#2335)',
		'Settings -> Secure credential storage',
		'Provisions healthy encrypted storage and defines RAN_BOOSTER_ENCRYPTED_SECRETS_DIR via a dynamic bridge (unknown wp-config.php provenance). Verifies the storage card auto-opens and renders #ran-booster-storage-cli-cron-warning warning that a direct-PHP wp-cron.php server cron job will refuse the path.',
		[
			'Storage card auto-opens despite storage_healthy status',
			'Warning notice #ran-booster-storage-cli-cron-warning is visible with wp-cron.php guidance',
		]
	),

	// Category 3: Credential lifecycle, validation & authority edge states
	sc(
		3,
		'cat3-credential-expiring-and-expired-banners',
		'Expiring-soon and expired credential banners & summary card',
		'GitHub -> Credentials & Managed Plugins (expiry banner)',
		'Seeds an expiring-soon GitHub credential (5 days out) and an expired GitHub credential with expiry observations. Verifies the global Credential expiry reminder banner on Plugins and the Expiry summary card + row badges on GitHub -> Credentials.',
		[
			'Global reminder banner [data-ran-booster-credential-expiry-notice] rendered on Managed Plugins',
			'GitHub -> Credentials displays expired and expiring-soon summary card',
			'Credential rows display Expired and Expiring status cues',
		]
	),
	sc(
		3,
		'cat3-missing-credential-profile-on-package',
		'Missing credential profile notice on managed package Edit settings',
		'Managed Plugins -> Edit settings',
		'Seeds a managed plugin referencing a nonexistent credential profile ID. Verifies Edit settings displays Missing profile (<id>) in the Repository access select and renders the explicit warning notice instead of silently falling back to public access.',
		[
			'Repository access select preserves Missing profile (<id>) option',
			'Warning notice [data-ran-booster-missing-credential] explains missing saved credential',
		]
	),
	sc(
		3,
		'cat3-credential-validation-and-type-change-errors',
		'Pre-save invalid secret rejection, type-change mismatch & Validate failure',
		'GitHub -> Credentials (Add / Edit modals & Validate)',
		'Exercises provider-rejected secret before save (stub /user 401), type-change mismatch when switching fine-grained credential to classic, and aligned inline Validate failure against a revoked token stub.',
		[
			'Pre-save 401 rejection blocks creation with accessible error alert',
			'Switching credential kind from fine-grained to classic surfaces explicit re-validation/kind error',
			'Inline Validate failure snackbar renders aligned invalid-credential feedback with zero Axe WCAG 2.2 AA violations',
		]
	),
	sc(
		3,
		'cat3-credential-delete-modal-with-dependents',
		'Credential delete modal listing explicit private dependents only',
		'GitHub -> Credentials (Delete confirmation dialog)',
		'Saves a sole GitHub credential with two private managed plugins: one explicitly referencing the credential ID and one left on Default / public repository (credential_id = null). Opens Delete confirmation and verifies only the explicit dependent and the provider revocation note appear.',
		[
			'Delete confirmation dialog lists explicit private dependent plugin',
			'Delete confirmation dialog excludes private plugin left on Default / public repository',
			'Provider revocation guidance note is visible inside the confirmation dialog',
		]
	),
	sc(
		3,
		'cat3-public-lookup-stale-and-error-state',
		'Public repository lookup stale profile warning & save error alert',
		'GitHub -> Overview (Public repository lookup)',
		'Seeds a missing credential profile ID in ran_booster_public_repository_lookup_profiles, verifies the stale Missing profile option and warning notice on GitHub Overview, then submits Save to surface the inline HTMX error alert (#ran-booster-public-lookup-profile-error).',
		[
			'Lookup credential select preserves Missing profile (<id>) option',
			'Stale warning notice advises choosing Anonymous or another saved profile',
			'Submitting the missing profile renders accessible error alert #ran-booster-public-lookup-profile-error',
		]
	),
	sc(
		3,
		'cat3-credential-swap-dialog-with-dependents',
		'Credential replacement (Swap consumers) dialog with active dependents',
		'GitHub -> Credentials (Swap credential consumers dialog)',
		'Saves two GitHub credentials, binds the first to a private managed plugin and default public repository lookup, and opens the Swap credential consumers modal. Verifies active dependents, replacement target selector, and public lookup transfer checkbox.',
		[
			'Swap credential consumers dialog lists the connected private dependent plugin',
			'Target credential select offers the secondary replacement credential',
			'Transfer default public repository lookup checkbox is visible and checked by default',
		]
	),

	// Category 4: Environment & coexistence locks
	sc(
		4,
		'cat4-disallow-file-mods-settings-locked',
		'DISALLOW_FILE_MODS locked Settings and Provider surfaces',
		'Settings -> General & Secure storage (production environment)',
		'Seeds DISALLOW_FILE_MODS=true and WP_ENVIRONMENT_TYPE=production. Verifies Allow branch sources toggle and Set up default storage are disabled with file-mods explanation copy, plus Provider read-only file-mods notice.',
		[
			'Allow branch sources switch and Save setting button disabled',
			'Secure storage displays file-mods lock explanation and disabled Set up default storage button',
			'Provider credentials displays read-only file-mods notice',
		]
	),
	sc(
		4,
		'cat4-wp-pusher-coexistence-conflict',
		'WP Pusher active coexistence conflict notice',
		'Overview (persistent Booster screen notice)',
		'Seeds an inert wppusher/wppusher.php entry in active_plugins alongside Booster. Verifies the persistent warning notice pausing package changes and deployments.',
		[
			'Persistent notice [data-ran-booster-coexistence-notice]',
			'Title: Booster package changes and deployments are paused',
			'Mentions WP Pusher and advises deactivating one plugin',
		]
	),
	sc(
		4,
		'cat4-invalid-package-inventory-troubleshooting',
		'Invalid managed-package record & invalid Core self-update config on Troubleshooting',
		'Troubleshooting -> Installation',
		'Seeds a malformed row in wp_ran_booster_packages alongside RAN_BOOSTER_SELF_UPDATE_MODE="invalid". Verifies auto-expanded Managed Plugins & Themes Incomplete panel with remediation steps and invalid Core updates configuration message.',
		[
			'Auto-expanded #ran-booster-installation-package-inventory with Incomplete badge',
			'Message reports saved package record has invalid settings with Steps to fix list',
			'Booster installation card reports invalid Core updates configuration',
		]
	),
	sc(
		4,
		'cat4-overflow-package-inventory-troubleshooting',
		'Over-100 managed-package inventory truncation warning on Troubleshooting',
		'Troubleshooting -> Installation',
		'Seeds 101 managed-package rows in wp_ran_booster_packages and opens Troubleshooting -> Installation. Verifies auto-expanded Managed Plugins & Themes Incomplete panel reporting > 100 package records.',
		[
			'Auto-expanded #ran-booster-installation-package-inventory with Incomplete badge',
			'Message reports more than 100 package records exist in a table',
		]
	),
	sc(
		4,
		'cat4-self-update-disabled-settings',
		'Core self-update programmatically disabled on Settings -> General',
		'Settings -> General (Core updates)',
		'Defines RAN_BOOSTER_SELF_UPDATE_MODE="disabled" and opens Settings -> General. Verifies Check for Core updates switch and Save button are locked with constant configuration notice.',
		[
			'Check for Core updates switch is disabled',
			'Save setting button for self_update_discovery is disabled',
			'Displays RAN_BOOSTER_SELF_UPDATE_MODE configuration notice',
		]
	),

	// Category 5: Deployments, package safety & working copies
	sc(
		5,
		'cat5-stalled-worker-reconcile-activity',
		'Stalled deployment worker (> 30 min) reconcile UI in Activity detail',
		'Troubleshooting -> Activity (detail)',
		'Seeds a running deployment attempt started 45 minutes ago and opens its Activity detail view. Verifies the Reconcile stopped worker confirmation checkbox and action button.',
		[
			'Activity detail displays State: running',
			'Reconcile stopped worker checkbox ("I have confirmed that the deployment worker has stopped.")',
			'Reconcile stopped worker submit button visible',
		]
	),
	sc(
		5,
		'cat5-held-needs-attention-and-failed-detail',
		'Held Needs attention push with Before you retry warning & Allow retry form',
		'Troubleshooting -> Activity (detail)',
		'Seeds an unresolved needs_attention deployment attempt with restoration_uncertain outcome. Verifies Failure reason, Recovery steps link, Before you retry warning notice, and Allow retry confirmation form.',
		[
			'Warning notice heading: Before you retry',
			'Recovery steps documentation link',
			'Allow retry confirmation checkbox and submit button',
		]
	),
	sc(
		5,
		'cat5-working-copy-danger-zone-and-reinstall-blocked',
		'Local .git working copy: blocked Reinstall & Danger Zone delete refusal',
		'Managed Plugins -> Edit settings (Danger zone expanded)',
		'Seeds a .git-backed working-copy managed plugin with manual updates. Verifies Working copy badge on index, disabled Reinstall on Edit settings, and Danger Zone working-copy delete refusal pointing to Stop managing plugin.',
		[
			'Working copy badge and protective reason on Managed Plugins index',
			'Reinstall disabled on Edit settings for working copy',
			'Danger Zone renders [data-ran-booster-working-copy-delete-notice] ("Deletion unavailable for working copies")',
			'Zero Stop managing and delete plugin button; Stop managing plugin remains available',
		]
	),
	sc(
		5,
		'cat5-paused-branch-sources-and-malformed-addon-badge',
		'Paused Branch sources notice, failed attempt detail & malformed add-on filter resilience',
		'Managed Plugins, Edit settings & Activity detail (production environment)',
		'Runs on WP_ENVIRONMENT_TYPE=production (pausing Branch sources) with a seeded failed deployment attempt and a temporary test MU-plugin returning a malformed badge array from ran_booster_admin_package_management_rows. Verifies Core Paused status on Managed Plugins, Branch sources paused warning on Edit settings, the failed attempt detail view in Activity, and Core Update failed row status (data-attempt-state="failed") on non-production Managed Plugins with zero PHP notices.',
		[
			'Managed Plugins preserves Core Paused status despite malformed add-on row filter',
			'Edit settings renders Branch sources paused warning notice',
			'Activity detail renders the seeded failed deployment attempt cleanly with zero Axe violations',
			'Clearing production pause preserves Core Update failed list row status (data-attempt-state="failed") despite malformed add-on row filter',
			'Zero PHP warnings, console errors, or Axe violations',
		]
	),
	sc(
		5,
		'cat5-subfolder-install-and-working-copy-connect',
		'Working-copy Connect guard (.git) on Install New Plugin',
		'Install New Plugin (Connect mode)',
		'Opens Install New Plugin in Connect mode for an unmanaged .git working-copy plugin on disk (alongside a managed monorepo root fixture). Verifies the working-copy protection notice ("This plugin is a working copy (.git).") renders cleanly.',
		[
			'Connect screen renders #ran-booster-package-create-heading',
			'Working-copy notice ("This plugin is a working copy (.git).") is visible',
		]
	),
	sc(
		5,
		'cat5-subfolder-install-root-already-managed',
		'Subfolder install lookup when repository root is already managed',
		'Install New Plugin (repository lookup)',
		'Seeds a managed plugin at the root of a monorepo and runs Look up on Install New Plugin. Verifies the Already managed by Booster notice with the Open Advanced: branch and subdirectory guidance link, then verifies entering a valid subdirectory unlocks installation.',
		[
			'Root lookup renders Already managed by Booster notice and [data-ran-booster-managed-match-link]',
			'Subdirectory guidance link [data-ran-booster-managed-match-subfolder] opens Advanced: branch and subdirectory',
			'Re-running Look up with a valid subdirectory clears the root-managed lock',
		]
	),
	sc(
		5,
		'cat5-wordpress-org-branch-only-connect-warning',
		'WordPress.org Branch-only connect warning (#2331/#2337)',
		'Install New Plugin (Connect mode)',
		'Seeds an unmanaged WordPress.org-listed plugin (empty Update URI + w.org update_plugins transient) and selects it in Connect mode on Install New Plugin. Verifies #ran-booster-connect-wordpress-org warning explains Branch-only connection and paused WordPress.org updates.',
		[
			'Connect dropdown lists the WordPress.org-listed plugin under Can be connected',
			'Warning notice #ran-booster-connect-wordpress-org ([data-ran-booster-connect-wordpress-org-notice]) is visible with Branch-only and update-pause copy',
		]
	),

	// Category 6: Releases & Switch-to-Releases failures
	sc(
		6,
		'cat6-non-immutable-release-and-rollback-dialog',
		'Installed preview release notice & excluded pre-release track status',
		'Managed Plugins -> Edit settings (Releases)',
		'Seeds a release-managed plugin on preview version v2.0.0-beta.1 configured for the Stable track with v2.1.0 stable and v2.0.0-beta.1 pre-release published. Verifies both the installed-preview waiting notice and the excluded pre-release listing status on Edit settings.',
		[
			'Installed preview notice ("v2.0.0-beta.1 is a preview. It stays installed until a Stable release newer than it is published.") visible',
			'Excluded pre-release listing note ("v2.0.0-beta.1: Pre-releases are excluded from the selected track.") visible',
		]
	),
	sc(
		6,
		'cat6-invalid-release-zip-and-switch-failure',
		'Invalid release ZIP diagnostic card on Switch to releases',
		'Managed Plugins -> Edit settings (Switch to releases)',
		'Seeds a branch-managed plugin whose GitHub stub serves a published release with a mismatched/invalid ZIP archive. Runs Switch to releases preflight check and captures the invalid release diagnostic card.',
		[
			'Switch to releases preflight rejects the invalid release ZIP',
			'Diagnostic guidance explains why the published release archive failed validation',
		]
	),
	sc(
		6,
		'cat6-branch-to-releases-webhook-cleanup',
		'Branch-to-Releases retained webhook cleanup prompt',
		'GitHub -> Repositories (repository detail)',
		'Seeds a release-managed plugin whose repository still has an active Booster webhook secret configured. Verifies the repository webhook management view surfaces [data-ran-booster-repository-webhook-cleanup-notice] for unused branch webhooks.',
		[
			'Repository detail renders [data-ran-booster-repository-webhook-cleanup-notice] for Releases-managed repository',
		]
	),
	sc(
		6,
		'cat6-non-immutable-release-warning',
		'Non-immutable release warning on Automatic updates',
		'Install New Plugin (Releases source with Automatic updates)',
		'Looks up a repository whose published release has immutable=false, selects Releases + Automatic updates on Install New Plugin, and verifies [data-ran-booster-create-release-not-immutable-warning] warns that Automatic will not install the mutable release alongside the Immutable releases documentation link.',
		[
			'Warning notice [data-ran-booster-create-release-not-immutable-warning] is visible when Automatic is selected for a non-immutable release',
			'Immutable releases documentation link [data-ran-booster-create-release-not-immutable-action] is rendered',
		]
	),
	sc(
		6,
		'cat6-goback-rollback-confirmation-dialog',
		'Go-back rollback confirmation dialog for older release',
		'Managed Plugins -> Edit settings (Releases -> Review older release)',
		'Seeds a release-managed plugin installed on preview 2.0.0-beta.1 with Manual updates and an older stable release v1.9.0. Opens Review 1.9.0 and verifies the older-release rollback warning and required database backup consent checkbox.',
		[
			'Go-back hint references v1.9.0 under the Release track section',
			'Review 1.9.0 dialog warns that database changes will remain and requires the "I understand the database won\'t be rolled back." checkbox',
		]
	),
	sc(
		6,
		'cat6-stale-switch-to-releases-check',
		'Switch-to-Releases cooldown / kept check notice',
		'Managed Plugins -> Edit settings (Switch to releases)',
		'Runs Switch to releases Check on a branch-managed plugin and immediately triggers Recheck within the cooldown window. Verifies [data-ran-booster-switch-check-notice] displays "Checked just now. Showing the last check result." with kept readiness state.',
		[
			'Warning notice [data-ran-booster-switch-check-notice] displays "Checked just now. Showing the last check result."',
			'Kept readiness gates and Checked timestamp remain visible',
		]
	),

	// Category 7: Webhook management failures
	sc(
		7,
		'cat7-webhook-http-warning-and-missing-secret',
		'Plain-HTTP webhook URL warning & missing/unverified webhook secret',
		'GitHub -> Webhook secrets & Repository detail',
		'Renders GitHub Webhook secrets and Repository detail over plain HTTP without a saved webhook secret. Verifies [data-ran-booster-webhook-http-endpoint-notice] and missing/unverified webhook secret management posture.',
		[
			'Plain-HTTP webhook endpoint notice [data-ran-booster-webhook-http-endpoint-notice] visible on Webhook secrets',
			'Repository detail reflects unconfigured/unverified webhook secret and plain-HTTP callback warning',
		]
	),
	sc(
		7,
		'cat7-webhook-disallow-file-mods-refusal',
		'DISALLOW_FILE_MODS webhook secrets & repository detail refusal',
		'GitHub -> Webhook secrets, Provider tab & Repository detail',
		'Sets DISALLOW_FILE_MODS=true with a managed GitHub plugin, verifies the read-only file-mods notice and disabled secret mutations on GitHub -> Webhook secrets (view=signing-secrets), and verifies the GitHub provider tab and repository detail render cleanly without empty edit links.',
		[
			'Webhook secrets screen renders the read-only DISALLOW_FILE_MODS explanation cleanly',
			'GitHub provider tab and repository detail render managed package summaries cleanly under DISALLOW_FILE_MODS without empty edit_url links',
			'Zero PHP warnings, console errors, or Axe violations across Webhook secrets, provider tab, and repository detail',
		]
	),
	sc(
		7,
		'cat7-webhook-mismatched-remote-and-setup-failure',
		'Mismatched remote webhook drift warning (SSL verification off / wrong events)',
		'GitHub -> Repositories (repository detail)',
		'Configures a public HTTPS callback origin, saves management credential + webhook secret, and seeds a remote stub hook with insecure_ssl="1" and mismatched events. Runs Validate to surface remote webhook configuration drift.',
		[
			'Validate surfaces explicit remote webhook readback mismatch / SSL verification configuration drift notice',
		]
	),
	sc(
		7,
		'cat7-webhook-setup-failure-http-403',
		'Provider webhook setup failure notices (HTTP 403 denied & HTTP 404 not found)',
		'GitHub -> Repositories (repository detail)',
		'Configures a public HTTPS callback origin and triggers Set up with a fine-grained management credential while stub POST /hooks returns HTTP 403 and then HTTP 404. Verifies both the fine-grained Webhooks permission notice and the repository-not-found / no-access notice render cleanly without leaking secrets.',
		[
			'HTTP 403 Set up surfaces fine-grained Webhooks (read and write) permission failure notice in #repository-webhook-management-form',
			'HTTP 404 Set up surfaces "GitHub could not find the repository, or the credential cannot manage its webhooks. Nothing was changed."',
		]
	),
	sc(
		7,
		'cat7-webhook-secret-replacement-ambiguous',
		'In-place Booster-created webhook secret replacement rollback & uncertain failure (#1814)',
		'GitHub -> Repositories (repository detail)',
		'Seeds a Booster-created repository webhook secret with matching WebhookStateStore provenance and runs Set up with "Create a new webhook secret for this repository" while stub POST /hooks returns HTTP 403 (verifying the original secret hash is restored at monotonic revision 3) and then HTTP 502 (verifying the exact setup_failed_ambiguous notice and retention of the replacement secret at revision 4).',
		[
			'Definite HTTP 403 failure restores the original webhook secret hash at monotonic revision 3 and updates WebhookStateStore provenance',
			'Uncertain HTTP 502 failure renders "Webhook management could not confirm whether setup changed the remote hook. Check the webhook on the Git provider, then Validate." and retains the new replacement secret hash at revision 4',
		]
	),

	// Category 8: Transporter & WP Pusher Migrator edge states
	sc(
		8,
		'cat8-transporter-wrong-password-and-corrupt-archive',
		'Transporter wrong passphrase & corrupt Blueprint archive errors',
		'Transporter -> Open a Blueprint',
		'Uploads a password-sealed Blueprint with a wrong runtime-generated passphrase and then uploads a corrupt non-ZIP archive. Verifies accessible error notices and disabled Apply state.',
		[
			'Wrong passphrase surfaces clear decryption failure message without unlocking Apply',
			'Corrupt Blueprint file surfaces clear archive validation error',
		]
	),
	sc(
		8,
		'cat8-transporter-conflict-malformed-and-adopt-mismatch-rows',
		'Transporter conflict, malformed, self-update blocked & Adopt mismatch review rows',
		'Transporter -> Open a Blueprint (review table)',
		'Previews a multi-package Blueprint triggering management_conflict (Releases vs Branch), malformed_management, self_update_blocked, repository_source_conflict, and an opt-in unticked Adopt row with local installed Name & Update URI mismatch warnings.',
		[
			'Protected rows rendered for management_conflict and malformed_management',
			'Blocked rows rendered for self_update_blocked and repository_source_conflict',
			'Unticked Adopt row shows local installed Name and Update URI mismatch warning',
		]
	),
	sc(
		8,
		'cat8-transporter-partial-apply-failure-and-coexistence',
		'Transporter partial apply failure & WP Pusher coexistence conflict row',
		'Transporter -> Open a Blueprint (apply results & coexistence)',
		'Applies a two-package Blueprint where one package installs cleanly and the second fails zipball download (404), then verifies WP Pusher coexistence refusal rows when WP Pusher is active.',
		[
			'Partial apply results show one installed package and one explicit failure row',
			'Active WP Pusher produces conflicting_plugin_active blocked preview state',
		]
	),
	sc(
		8,
		'cat8-transporter-preview-budget-exhausted',
		'Transporter preview time-budget exhaustion notice (#1875)',
		'Transporter -> Open a Blueprint (review table)',
		'Previews a two-package Blueprint where the first repository lookup exceeds the 8.0s preview time budget. Verifies the second package renders Blocked with the preview_budget_exhausted explanation and hidden review_start continuation input.',
		[
			'First repository row completes as Ready to install',
			'Second repository row renders Blocked with "Not checked: this preview reached its time budget. Review again before applying."',
			'Continuation marker input[data-portability-review-start] is rendered for resuming review',
		]
	),

	// Category 9: Custom-role & restricted-capability states
	sc(
		9,
		'cat9-restricted-role-general-settings',
		'Restricted role: General Settings Allow branch sources gated',
		'Settings -> General (custom role without update_plugins)',
		'Logs in as a custom role holding manage_options + install_plugins without update_plugins/update_themes on a production environment. Verifies Allow branch sources switch and Save setting button are disabled with capability explanation.',
		[
			'Allow branch sources switch disabled',
			'Save setting button disabled',
			'Message: Changing branch sources requires permission to update plugins and themes.',
		]
	),
	sc(
		9,
		'cat9-restricted-role-transporter-adopt-refusal',
		'Restricted role: Transporter adopt refused vs. fresh install allowed',
		'Transporter -> Open a Blueprint (review table & apply results)',
		'Logs in as a custom role holding manage_options + install_plugins without update_plugins. Previews and applies a package-only Blueprint with one fresh plugin and one unmanaged installed plugin: verifies the fresh plugin installs while the existing unmanaged plugin is blocked in review ("Cannot connect") with its Connect checkbox disabled.',
		[
			'Fresh plugin row previews as Ready to install and applies cleanly to Already managed',
			'Existing unmanaged plugin row renders Cannot connect with "Connecting an existing plugin requires permission to install and update plugins on this site." and a disabled unchecked Connect with Booster checkbox',
			'Zero console, page, PHP, or Axe WCAG 2.2 AA violations',
		]
	),
	sc(
		9,
		'cat9-restricted-role-connect-without-update-caps',
		'Restricted role: Branch & Releases connect gated without update capabilities',
		'Install New Plugin (custom role without update_plugins)',
		'Logs in as a custom role holding manage_options + install_plugins without update_plugins/update_themes while an unmanaged plugin is installed. Verifies Connect an installed plugin controls are withheld while fresh installation remains available.',
		[
			'Install New Plugin screen renders cleanly with fresh install form intact',
			'Connect an installed plugin control is withheld without update_plugins capability',
		]
	),
	sc(
		9,
		'cat9-restricted-role-danger-zone-without-delete-caps',
		'Restricted role: Package Danger Zone without delete capabilities',
		'Managed Plugins -> Edit settings (custom role without delete_plugins)',
		'Logs in as a custom role holding manage_options + update_plugins without delete_plugins. Opens Edit settings -> Danger Zone and verifies Stop managing plugin remains available while Stop managing and delete plugin is withheld with the Deletion unavailable capability notice.',
		[
			'Edit settings and Danger Zone render cleanly for custom role lacking delete_plugins',
			'Stop managing plugin button remains visible and accessible',
			'Stop managing and delete plugin button is withheld and [data-ran-booster-delete-capability-notice] explains the missing delete capability',
		]
	),
	sc(
		9,
		'cat9-restricted-role-extensions-without-install-caps',
		'Restricted role: Extensions permission notices without install or activate capabilities',
		'Extensions (custom role with manage_options only)',
		'Logs in as a custom role holding manage_options only (without install_plugins or activate_plugins) with compatible uninstalled and inactive WP Pusher Migrator states alongside Bitbucket. Verifies zero Install and zero Activate actions render, uninstalled Migrator shows the install-permission notice, inactive Migrator shows the disabled Inactive button and activation-permission notice, and Bitbucket retains the version incompatibility copy.',
		[
			'Zero Install and zero Activate buttons render for manage_options-only role on Extensions',
			'Uninstalled WP Pusher Migrator card renders "You do not have permission to install plugins."',
			'Inactive WP Pusher Migrator card renders disabled Inactive button and "You do not have permission to activate this plugin."',
			'Bitbucket card retains version incompatibility copy until its catalog API pin catches up',
		]
	),
	sc(
		9,
		'cat9-restricted-role-no-install-caps',
		'Restricted role: Install Plugin/Theme & Transporter without install capabilities',
		'Install Plugin, Install Theme & Transporter (without install_plugins / install_themes)',
		'Logs in as a custom role holding manage_options + update_plugins + update_themes without install_plugins or install_themes. Verifies Install Plugin and Install Theme withhold Connect dropdown controls, and verifies Transporter apply refuses fresh plugin installation with an explicit permission error.',
		[
			'Install Plugin and Install Theme withhold select[name="ran_booster[connect]"] without install_plugins / install_themes',
			'Transporter apply refuses fresh plugin install with "You do not have permission to apply this package type."',
			'Zero PHP, console, or Axe WCAG 2.2 AA violations across all three surfaces',
		]
	),
]);

// Backwards-compatible export alias retained for external imports.
export const PHASE1_SCENARIOS = DEGRADED_SCREEN_SCENARIOS;

/**
 * Look up a catalog scenario definition by exact scenario ID.
 *
 * @param {string} scenarioId Scenario identifier.
 * @return {Object} Matching scenario definition.
 */
export function getScenarioDefinition(scenarioId) {
	const found = DEGRADED_SCREEN_SCENARIOS.find(
		(item) => item.id === scenarioId
	);
	if (!found) {
		throw new Error(`Unknown degraded-screen scenario ID: ${scenarioId}`);
	}
	return found;
}

/**
 * Summarize category coverage across the catalog for reporting and contact-sheet headers.
 *
 * @return {{ totalCategories: number, coveredCategories: number[], partialCategories: number[], plannedCategories: number[], totalScenarios: number }} Coverage summary.
 */
export function summarizeCatalogCoverage() {
	const idsWith = (status) =>
		DEGRADED_SCREEN_CATEGORIES.filter((c) => c.status === status).map(
			(c) => c.id
		);
	return {
		totalCategories: DEGRADED_SCREEN_CATEGORIES.length,
		coveredCategories: idsWith('covered'),
		partialCategories: idsWith('partial'),
		plannedCategories: idsWith('planned'),
		totalScenarios: DEGRADED_SCREEN_SCENARIOS.length,
	};
}
