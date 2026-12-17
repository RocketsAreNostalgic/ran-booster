/**
 * Single source of truth for RAN Booster's on-demand degraded-screens catalog.
 *
 * Tracks all nine non-happy-path screen categories defined for pre-release
 * visual and accessibility sign-off, together with the executable scenario
 * metadata bound into the Playwright suite and generated HTML contact sheet.
 */

export const DEGRADED_SCREEN_CATEGORIES = Object.freeze([
	Object.freeze({
		id: 1,
		slug: 'provider-clashes-missing-suppliers',
		title: 'Provider clashes & missing suppliers',
		phase: 2,
		status: 'planned',
		summary:
			'Conflicting provider registrations, deactivated catalog vs. non-catalog providers, API mismatches, and Troubleshooting recovery steps.',
	}),
	Object.freeze({
		id: 2,
		slug: 'credential-storage-secret-failures',
		title: 'Credential storage & secret failures',
		phase: 1,
		status: 'partial',
		summary:
			'Missing storage and manual setup, database key without configured path reset recovery, DISALLOW_FILE_MODS disabled fallback, non-HTTPS admin warnings, and Troubleshooting worst-case rollup.',
		remaining: Object.freeze([
			'Unreadable storage / orphaned reset',
			'Staging-copy origin mismatch',
			'Adopt-existing-storage warning',
			'Healthy-storage reset',
			'Non-POSIX / unsupported host',
		]),
	}),
	Object.freeze({
		id: 3,
		slug: 'credential-lifecycle-validation-authority',
		title: 'Credential lifecycle, validation & authority edge states',
		phase: 2,
		status: 'planned',
		summary:
			'Expiring-soon banners, expired credentials, missing credential profile notices, type-change re-validation failures, and dependent delete/replace dialogs.',
	}),
	Object.freeze({
		id: 4,
		slug: 'environment-coexistence-locks',
		title: 'Environment & coexistence locks',
		phase: 1,
		status: 'partial',
		summary:
			'DISALLOW_FILE_MODS locked Settings and Provider surfaces, plus WP Pusher active coexistence conflict notice.',
		remaining: Object.freeze([
			'Multisite refusal',
			'PHP < 8.3 bootstrap guard notice',
			'Self-update blocked / recovery states',
			'Invalid / > 100 managed-package inventory diagnostic warning',
		]),
	}),
	Object.freeze({
		id: 5,
		slug: 'deployments-package-safety-working-copies',
		title: 'Deployments, package safety & working copies',
		phase: 2,
		status: 'planned',
		summary:
			'Stalled worker reconciliation, held pushes, local .git working-copy connect and Danger Zone refusals, and paused Branch sources notices.',
	}),
	Object.freeze({
		id: 6,
		slug: 'releases-switch-failures',
		title: 'Releases & Switch-to-Releases failures',
		phase: 2,
		status: 'planned',
		summary:
			'Non-immutable release warnings, invalid release ZIP diagnostics, rollback dialogs, host-plan refusals, and stale Switch-to-Releases states.',
	}),
	Object.freeze({
		id: 7,
		slug: 'webhooks-delivery-failures',
		title: 'Webhooks & delivery failures',
		phase: 2,
		status: 'planned',
		summary:
			'Unverifiable signatures, plain-HTTP callback warnings, remote webhook management failures, and secret scope mismatch notices.',
	}),
	Object.freeze({
		id: 8,
		slug: 'transporter-migrator-edge-states',
		title: 'Transporter & Migrator edge states',
		phase: 2,
		status: 'planned',
		summary:
			'Partial apply failures, Update URI mismatch warnings, protected/blocked rows, and Migrator API-mismatch or incomplete-adoption rows.',
	}),
	Object.freeze({
		id: 9,
		slug: 'custom-role-restricted-capabilities',
		title: 'Custom-role & restricted-capability states',
		phase: 1,
		status: 'partial',
		summary:
			'Custom roles with partial capabilities (manage_options + install_plugins without update_plugins): gated Allow branch sources toggle and Transporter adopt refusal vs. fresh install allowed.',
		remaining: Object.freeze([
			'Branch & Releases connect without update capabilities',
			'Package Danger Zone without delete capabilities',
			'Install / Extensions without install or activate capabilities',
		]),
	}),
]);

export const PHASE1_SCENARIOS = Object.freeze([
	Object.freeze({
		id: 'cat2-storage-key-without-path',
		categoryId: 2,
		title: 'Database key present without storage path',
		screen: 'Settings -> Secure credential storage',
		description:
			'Seeds ran_booster_secrets_key_v1 with no storage path constant configured. Verifies open recovery heading ("Reset database encryption key"), typed RESET DATABASE KEY confirmation, invalid-phrase client-side validation (aria-invalid="true"), and zero Adopt button.',
		expectedSignals: Object.freeze([
			'Diagnostic code: storage_key_present_without_path',
			'Heading h4: Reset database encryption key',
			'Typed confirmation input requiring RESET DATABASE KEY',
			'Invalid confirmation sets aria-invalid="true" with explicit error message',
			'Zero Adopt existing storage button',
		]),
	}),
	Object.freeze({
		id: 'cat2-storage-key-without-path-file-mods-disabled',
		categoryId: 2,
		title: 'Key-without-path reset disabled by DISALLOW_FILE_MODS',
		screen: 'Settings -> Secure credential storage',
		description:
			'Seeds ran_booster_secrets_key_v1 without a path constant while DISALLOW_FILE_MODS is true. Verifies the disabled Reset database key fallback button, file-mods explanation copy, and zero Adopt button.',
		expectedSignals: Object.freeze([
			'Heading h4: Reset database encryption key',
			'Disabled Reset database key button with aria-disabled="true"',
			'File-mods explanation bound via aria-describedby',
			'Zero Adopt existing storage button',
		]),
	}),
	Object.freeze({
		id: 'cat2-storage-missing-manual-setup',
		categoryId: 2,
		title: 'Missing storage with expanded manual setup instructions',
		screen: 'Settings -> Secure credential storage',
		description:
			'Clean unconfigured site with setup_available status and expanded Custom setup instructions disclosure showing automatic placement guidance and manual wp-config.php / WP-CLI snippets.',
		expectedSignals: Object.freeze([
			'Status badge: Setup available',
			'Primary Set up default storage action',
			'Expanded manual/custom setup instructions with copyable snippets',
		]),
	}),
	Object.freeze({
		id: 'cat2-provider-non-https-warning',
		categoryId: 2,
		title: 'Non-HTTPS admin warning on Provider credentials',
		screen: 'Settings -> GitHub (Credentials)',
		description:
			'Renders Provider credential settings over plain HTTP admin loopback so is_ssl() is false and verifies the non-blocking plain-HTTP transport warning notice.',
		expectedSignals: Object.freeze([
			'Warning notice [data-ran-booster-http-transport-notice="plain_http"]',
			'Plain HTTP explanation advising HTTPS on remote or shared networks',
		]),
	}),
	Object.freeze({
		id: 'cat2-troubleshooting-storage-attention',
		categoryId: 2,
		title: 'Troubleshooting unified Secure storage & database attention state',
		screen: 'Troubleshooting -> Installation',
		description:
			'Seeds storage_key_present_without_path and opens Troubleshooting -> Installation. Verifies worst-case rollup badge ("Needs attention") and auto-expanded Secure storage & database panel showing both Credential storage and Database storage subsections.',
		expectedSignals: Object.freeze([
			'Auto-expanded Secure storage & database panel',
			'Worst-case Needs attention badge rollup',
			'Credential storage and Database storage subsections rendered cleanly',
			'Link to Open secure credential storage settings',
		]),
	}),
	Object.freeze({
		id: 'cat4-disallow-file-mods-settings-locked',
		categoryId: 4,
		title: 'DISALLOW_FILE_MODS locked Settings and Provider surfaces',
		screen: 'Settings -> General & Secure storage (production environment)',
		description:
			'Seeds DISALLOW_FILE_MODS=true and WP_ENVIRONMENT_TYPE=production. Verifies Allow branch sources toggle and Set up default storage are disabled with file-mods explanation copy, plus Provider read-only file-mods notice.',
		expectedSignals: Object.freeze([
			'Allow branch sources switch and Save setting button disabled',
			'Secure storage displays file-mods lock explanation and disabled Set up default storage button',
			'Provider credentials displays read-only file-mods notice',
		]),
	}),
	Object.freeze({
		id: 'cat4-wp-pusher-coexistence-conflict',
		categoryId: 4,
		title: 'WP Pusher active coexistence conflict notice',
		screen: 'Overview (persistent Booster screen notice)',
		description:
			'Seeds an inert wppusher/wppusher.php entry in active_plugins alongside Booster. Verifies the persistent warning notice pausing package changes and deployments.',
		expectedSignals: Object.freeze([
			'Persistent notice [data-ran-booster-coexistence-notice]',
			'Title: Booster package changes and deployments are paused',
			'Mentions WP Pusher and advises deactivating one plugin',
		]),
	}),
	Object.freeze({
		id: 'cat9-restricted-role-general-settings',
		categoryId: 9,
		title: 'Restricted role: General Settings Allow branch sources gated',
		screen: 'Settings -> General (custom role without update_plugins)',
		description:
			'Logs in as a custom role holding manage_options + install_plugins without update_plugins/update_themes on a production environment. Verifies Allow branch sources switch and Save setting button are disabled with capability explanation.',
		expectedSignals: Object.freeze([
			'Allow branch sources switch disabled',
			'Save setting button disabled',
			'Message: Changing branch sources requires permission to update plugins and themes.',
		]),
	}),
	Object.freeze({
		id: 'cat9-restricted-role-transporter-adopt-refusal',
		categoryId: 9,
		title: 'Restricted role: Transporter adopt refused vs. fresh install allowed',
		screen: 'Transporter -> Open a Blueprint (apply results)',
		description:
			'Logs in as a custom role holding manage_options + install_plugins without update_plugins. Previews and applies a package-only Blueprint with one fresh plugin and one unmanaged installed plugin: verifies fresh install succeeds while adopt is refused.',
		expectedSignals: Object.freeze([
			'Fresh plugin row succeeds (Installed)',
			'Existing unmanaged plugin adopt row is refused ("You do not have permission to apply this package type.")',
			'Zero console, page, PHP, or Axe WCAG 2.2 AA violations',
		]),
	}),
]);

/**
 * Look up a catalog scenario definition by exact scenario ID.
 *
 * @param {string} scenarioId Scenario identifier.
 * @return {Object} Matching scenario definition.
 */
export function getScenarioDefinition(scenarioId) {
	const found = PHASE1_SCENARIOS.find((item) => item.id === scenarioId);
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
	const coveredCategories = DEGRADED_SCREEN_CATEGORIES.filter(
		(category) => category.status === 'covered'
	).map((category) => category.id);
	const partialCategories = DEGRADED_SCREEN_CATEGORIES.filter(
		(category) => category.status === 'partial'
	).map((category) => category.id);
	const plannedCategories = DEGRADED_SCREEN_CATEGORIES.filter(
		(category) => category.status === 'planned'
	).map((category) => category.id);

	return {
		totalCategories: DEGRADED_SCREEN_CATEGORIES.length,
		coveredCategories,
		partialCategories,
		plannedCategories,
		totalScenarios: PHASE1_SCENARIOS.length,
	};
}
