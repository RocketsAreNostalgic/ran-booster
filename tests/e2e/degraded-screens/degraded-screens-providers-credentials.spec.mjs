/**
 * On-demand Degraded Screens Playwright Suite — Categories 1 and 3.
 *
 * Covers:
 * - Category 1: Provider clashes & missing suppliers (GitHub + non-GitHub clash,
 *   incompatible Provider API 16 add-on signature, deactivated catalog vs. non-catalog
 *   provider with managed packages, Extensions mixed states & incompatibility notice)
 * - Category 3: Credential lifecycle, validation & authority edge states (expiring &
 *   expired banners/summary cards, missing credential profile on package, pre-save 401
 *   rejection + type-change re-validation + Validate error, delete modal with explicit
 *   private dependents and exclusion of Default/null private packages)
 */

import { expect, test } from '@playwright/test';
import { getAxeMode, scanBoosterAccessibility } from '../helpers/axe.mjs';
import {
	assertInsideContainer,
	assertMinimumTargetSize,
	assertNoHorizontalOverflow,
	VIEWPORTS,
} from '../helpers/geometry.mjs';
import {
	cleanupActivityRows,
	fillSecretInput,
	prepareCleanHarnessStorage,
	readMaxActivityId,
	restoreHarnessStorage,
	restoreOptions,
	runTeardownSteps,
	snapshotOptions,
	waitForPaintSettle,
} from '../helpers/harness-state.mjs';
import {
	assertNoPhpErrors,
	assertZeroBlockedOutbound,
	capturePhpLogOffset,
	loginAsAdmin,
	navigateToBoosterSection,
	resetE2eLogs,
	trackBrowserErrors,
	wpEval,
} from '../helpers/session.mjs';
import { readRuntimeState } from '../helpers/wp-env.mjs';
import {
	DEFAULT_CONTACT_SHEET_DIR,
	loadRecordedScenarios,
	prepareContactSheetRun,
	writeContactSheet,
} from './contact-sheet.mjs';
import {
	captureDegradedScenario,
	filterExpectedHttpConsoleErrors,
	generateSyntheticGitHubToken,
	installDegradedConstantsBridge,
	removeDegradedConstantsBridge,
	requireHarnessOwnedSite,
	restoreStubManifest,
	setDegradedConstants,
	snapshotStubManifest,
} from './fixtures.mjs';
import {
	cleanupPluginFixtures,
	provisionStorageAndSecrets,
	removeFixturePluginDirs,
	removeInactiveBitbucketExtension,
	seedInactiveBitbucketExtension,
	seedPluginFixtures,
	seedProviderTestPlugins,
	writeDegradedStubManifest,
} from './phase2-fixtures.mjs';

async function assertDesktopAndMobileAxeClean(page, statePrefix) {
	for (const [label, viewport] of [
		['desktop', VIEWPORTS.desktop],
		['mobile', VIEWPORTS.mobile],
	]) {
		await page.setViewportSize(viewport);
		await waitForPaintSettle(page);
		await assertNoHorizontalOverflow(page, `${statePrefix} (${label})`);
		const axe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: `${statePrefix}-${label}`,
			media: 'default',
		});
		expect(axe.violationCount).toBe(0);
	}
	await page.setViewportSize(VIEWPORTS.desktop);
}

test.describe('Degraded Screens Suite — Categories 1 and 3', () => {
	let constantsBridge = null;
	let cleanupTasks = [];

	test.beforeAll(() => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);
		prepareContactSheetRun(DEFAULT_CONTACT_SHEET_DIR, runtime.scratchDir);
		constantsBridge = installDegradedConstantsBridge(runtime);
	});

	test.beforeEach(() => {
		cleanupTasks = [];
		if (constantsBridge) {
			setDegradedConstants(constantsBridge, {});
		}
	});

	test.afterEach(() => {
		const steps = cleanupTasks.slice().reverse();
		cleanupTasks = [];
		if (constantsBridge) {
			steps.push([
				'clear-degraded-constants',
				() => setDegradedConstants(constantsBridge, {}),
			]);
		}
		if (steps.length > 0) {
			runTeardownSteps(steps);
		}
	});

	test.afterAll(() => {
		try {
			const recorded = loadRecordedScenarios(DEFAULT_CONTACT_SHEET_DIR);
			if (recorded.length > 0) {
				writeContactSheet(recorded, {
					outputDir: DEFAULT_CONTACT_SHEET_DIR,
					axeMode: getAxeMode(),
				});
			}
		} finally {
			if (constantsBridge) {
				removeDegradedConstantsBridge(constantsBridge);
				constantsBridge = null;
			}
		}
	});

	// -------------------------------------------------------------------------
	// Category 1: Provider clashes & missing suppliers
	// -------------------------------------------------------------------------

	test('Category 1: conflicting GitHub & non-GitHub provider plugins with Troubleshooting recovery', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const optionsSnapshot = snapshotOptions(
			['active_plugins', 'ran_booster_github_supplier_shown'],
			{ runtime }
		);
		const slugs = [
			'e2e-ds-gh-claimant-a',
			'e2e-ds-gh-claimant-b',
			'e2e-ds-bb-claimant-a',
			'e2e-ds-bb-claimant-b',
		];
		cleanupTasks.push([
			'remove-provider-clash-dirs',
			() => removeFixturePluginDirs(runtime, slugs),
		]);
		cleanupTasks.push([
			'restore-provider-clash-options',
			() => restoreOptions(optionsSnapshot, { runtime }),
		]);

		const validFactoryPhp =
			'static function ( RAN\\RepositoryProvider\\ProviderCredentialStore $c, RAN\\RepositoryProvider\\AuthenticatedWebhookDeliveryEvidenceReader $d, RAN\\RepositoryProvider\\ProviderRegistrationContext $x ) { return null; }';
		seedProviderTestPlugins(runtime, [
			{
				slug: slugs[0],
				name: 'E2E GitHub Claimant Alpha',
				hookBody: `add_action( 'ran_booster_register_providers', static function ( RAN\\RepositoryProvider\\ProviderRegistry $r ): void { $r->supersede_github( ${validFactoryPhp} ); } );`,
			},
			{
				slug: slugs[1],
				name: 'E2E GitHub Claimant Beta',
				hookBody: `add_action( 'ran_booster_register_providers', static function ( RAN\\RepositoryProvider\\ProviderRegistry $r ): void { $r->supersede_github( ${validFactoryPhp} ); } );`,
			},
			{
				slug: slugs[2],
				name: 'E2E Bitbucket Claimant Alpha',
				hookBody: `add_action( 'ran_booster_register_providers', static function ( RAN\\RepositoryProvider\\ProviderRegistry $r ): void { $r->register_with_credential_store( 'bb', ${validFactoryPhp} ); } );`,
			},
			{
				slug: slugs[3],
				name: 'E2E Bitbucket Claimant Beta',
				hookBody: `add_action( 'ran_booster_register_providers', static function ( RAN\\RepositoryProvider\\ProviderRegistry $r ): void { $r->register_with_credential_store( 'bb', ${validFactoryPhp} ); } );`,
			},
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Overview');

		await expect(
			page
				.getByText(
					/GitHub is unavailable because more than one plugin provides it:/
				)
				.first()
		).toBeVisible();
		await expect(
			page
				.getByText(
					/Provider "bb" is unavailable because more than one plugin provides it:/
				)
				.first()
		).toBeVisible();

		const overviewAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat1-provider-clashes-overview',
			media: 'default',
		});
		expect(overviewAxe.violationCount).toBe(0);

		await navigateToBoosterSection(page, 'Troubleshooting');
		const ghDiagnostics = page.locator(
			'#ran-booster-github-provider-diagnostics'
		);
		await expect(ghDiagnostics).toBeVisible();
		await expect(ghDiagnostics).toContainText('Unavailable');
		await expect(ghDiagnostics).toContainText('Steps to fix:');
		await expect(ghDiagnostics).toContainText(
			'Deactivate conflicting GitHub provider add-ons in WordPress Plugins so only one provider supplies GitHub.'
		);

		await captureDegradedScenario(page, {
			id: 'cat1-provider-clashes-and-troubleshooting',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 1: GitHub provider add-on incompatible API signature failure', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const optionsSnapshot = snapshotOptions(
			['active_plugins', 'ran_booster_github_supplier_shown'],
			{ runtime }
		);
		const slug = 'e2e-ds-gh-bad-api';
		cleanupTasks.push([
			'remove-bad-api-dir',
			() => removeFixturePluginDirs(runtime, [slug]),
		]);
		cleanupTasks.push([
			'restore-bad-api-options',
			() => restoreOptions(optionsSnapshot, { runtime }),
		]);

		seedProviderTestPlugins(runtime, [
			{
				slug,
				name: 'E2E Incompatible GitHub Provider',
				// Invalid 0-argument factory violates Provider API 16 signature.
				hookBody: `add_action( 'ran_booster_register_providers', static function ( RAN\\RepositoryProvider\\ProviderRegistry $r ): void { $r->supersede_github( static function () { return null; } ); } );`,
			},
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Troubleshooting');

		const ghDiagnostics = page.locator(
			'#ran-booster-github-provider-diagnostics'
		);
		await expect(ghDiagnostics).toBeVisible();
		await expect(ghDiagnostics).toContainText('Unavailable');
		await expect(ghDiagnostics).toContainText(
			'Check the active GitHub provider add-on in WordPress Plugins for compatibility errors or deactivation notices.'
		);

		await captureDegradedScenario(page, {
			id: 'cat1-github-addon-failed-to-load',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 1: deactivated catalog vs. non-catalog provider with managed packages', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const catalogSlug = 'e2e-ds-missing-bb';
		const nonCatalogSlug = 'e2e-ds-missing-zz';
		seedPluginFixtures(runtime, [
			{
				slug: catalogSlug,
				name: 'E2E DS Missing Bitbucket Plugin',
				managed: true,
				provider: 'bb',
				repo: 'e2e-fixtures/e2e-ds-missing-bb',
				repoId: '921101',
			},
			{
				slug: nonCatalogSlug,
				name: 'E2E DS Missing Custom Provider Plugin',
				managed: true,
				provider: 'zz',
				repo: 'e2e-fixtures/e2e-ds-missing-zz',
				repoId: '921102',
			},
		]);
		cleanupTasks.push([
			'cleanup-missing-provider-plugins',
			() => cleanupPluginFixtures(runtime, [catalogSlug, nonCatalogSlug]),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Plugins');

		await expect(
			page.getByText('E2E DS Missing Bitbucket Plugin').first()
		).toBeVisible();
		await expect(
			page.getByText('E2E DS Missing Custom Provider Plugin').first()
		).toBeVisible();

		await captureDegradedScenario(page, {
			id: 'cat1-missing-catalog-vs-non-catalog-provider',
			errors,
			phpLogOffset,
			runtime,
		});

		// Verify Edit settings for both catalog ('bb') and non-catalog ('zz') render cleanly with zero Axe/PHP errors,
		// with catalog provider linking to Extensions and non-catalog withholding the Extensions link.
		for (const [slug, stateName, expectExtensionsLink] of [
			[catalogSlug, 'cat1-missing-catalog-edit', true],
			[nonCatalogSlug, 'cat1-missing-non-catalog-edit', false],
		]) {
			await page.goto(
				`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins&package=${encodeURIComponent(`${slug}/${slug}.php`)}`,
				{ waitUntil: 'domcontentloaded' }
			);
			await expect(
				page.locator('#ran-booster-danger-zone')
			).toBeVisible();
			const extensionsLinks = page.locator(
				'#wpbody-content a[href*="page=ran-booster-extensions"]'
			);
			if (expectExtensionsLink) {
				await expect(extensionsLinks.first()).toBeVisible();
			} else {
				await expect(extensionsLinks).toHaveCount(0);
			}
			const editAxe = await scanBoosterAccessibility(page, {
				journey: 'DEGRADED',
				state: stateName,
				media: 'default',
			});
			expect(editAxe.violationCount).toBe(0);
			await assertNoPhpErrors(page, { logOffset: phpLogOffset, runtime });
		}
		errors.assertClean();
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 1: Extensions catalogue mixed row states (Incompatible vs. Not installed)', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		seedInactiveBitbucketExtension(runtime, '0.0.1');
		cleanupTasks.push([
			'remove-bitbucket-ext',
			() => removeInactiveBitbucketExtension(runtime),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Extensions');

		const bbCard = page.locator('[data-extension="ran-booster-bitbucket"]');
		await expect(bbCard).toContainText('Incompatible');
		await expect(bbCard).toContainText(
			'requires a different version of Booster'
		);
		const migratorCard = page.locator(
			'[data-extension="ran-booster-wp-pusher-migrator"]'
		);
		await expect(migratorCard).toContainText('Not installed');

		await captureDegradedScenario(page, {
			id: 'cat1-extensions-mixed-states',
			errors,
			phpLogOffset,
			runtime,
		});

		// Verify the Extensions incompatibility notice & warning snackbar render cleanly
		// under strict WCAG 2.2 AA Axe enforcement across desktop and mobile viewports.
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-extensions&ran_booster_extension_result=incompatible&ran_booster_extension_id=ran-booster-bitbucket`,
			{ waitUntil: 'domcontentloaded' }
		);
		const incompatibleText =
			'This extension is not compatible with this version of Booster.';
		const extensionNotice = page
			.locator('[data-feedback-key="extension_result"]')
			.first();
		await expect(extensionNotice).toBeVisible();
		await expect(extensionNotice).toContainText(incompatibleText);
		const extensionSnackbar = page
			.locator(
				'.ran-booster-snackbar-host .components-snackbar.ran-booster-snackbar--warning'
			)
			.first();
		await expect(extensionSnackbar).toBeVisible();
		await expect(extensionSnackbar).toContainText(incompatibleText);
		await assertDesktopAndMobileAxeClean(
			page,
			'cat1-extensions-incompatibility-snackbar'
		);

		await assertNoPhpErrors(page, { logOffset: phpLogOffset, runtime });
		errors.assertClean();
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 1: external non-bundled provider trust notice in Overview & credential modal', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const optionsSnapshot = snapshotOptions(
			['active_plugins', 'ran_booster_github_supplier_shown'],
			{ runtime }
		);
		const storageSnapshot = prepareCleanHarnessStorage(
			runtime,
			'ds-cat1-trust'
		);
		const slug = 'e2e-ds-gh-external-trust';
		cleanupTasks.push([
			'remove-external-trust-dir',
			() => removeFixturePluginDirs(runtime, [slug]),
		]);
		cleanupTasks.push([
			'restore-external-trust-options',
			() => restoreOptions(optionsSnapshot, { runtime }),
		]);
		cleanupTasks.push([
			'restore-storage',
			() => restoreHarnessStorage(storageSnapshot),
		]);

		provisionStorageAndSecrets(runtime);
		seedProviderTestPlugins(runtime, [
			{
				slug,
				name: 'E2E External GitHub Provider',
				hookBody: `add_action( 'ran_booster_register_providers', static function ( RAN\\RepositoryProvider\\ProviderRegistry $r ): void { $r->supersede_github( static function ( RAN\\RepositoryProvider\\ProviderCredentialStore $c, RAN\\RepositoryProvider\\AuthenticatedWebhookDeliveryEvidenceReader $d, RAN\\RepositoryProvider\\ProviderRegistrationContext $x ): RAN\\RepositoryProvider\\RepositoryProvider { $inner = RAN\\BoosterGitHubProvider\\V1\\GitHubProvider::create( $c, $d, $x->operation_allowed( ... ), $x->maximum_artifact_bytes( ... ) ); return new class( $inner ) implements RAN\\RepositoryProvider\\RepositoryProvider, RAN\\RepositoryProvider\\ProviderCredentialPolicySupplier, RAN\\RepositoryProvider\\WebhookNormalizer { public function __construct( private RAN\\RepositoryProvider\\RepositoryProvider $inner ) {} public function get_metadata(): RAN\\RepositoryProvider\\ProviderMetadata { return $this->inner->get_metadata(); } public function get_provider_diagnostics(): RAN\\RepositoryProvider\\ProviderDiagnostics { return $this->inner->get_provider_diagnostics(); } public function resolve_repository( RAN\\RepositoryProvider\\RepositoryLookupRequest $request ): RAN\\RepositoryProvider\\RepositoryDescriptor { return $this->inner->resolve_repository( $request ); } public function prepare_archive( RAN\\RepositoryProvider\\ArchiveRequest $request ): RAN\\RepositoryProvider\\PreparedArchive { return $this->inner->prepare_archive( $request ); } public function get_credential_policy(): RAN\\RepositoryProvider\\ProviderCredentialPolicy { return $this->inner->get_credential_policy(); } public function get_webhook_policy(): RAN\\RepositoryProvider\\ProviderWebhookPolicy { return $this->inner->get_webhook_policy(); } public function diagnose_webhook_readiness(): RAN\\RepositoryProvider\\ProviderDiagnosticResult { return $this->inner->diagnose_webhook_readiness(); } public function normalize_webhook( RAN\\RepositoryProvider\\WebhookRequest $request ): RAN\\RepositoryProvider\\WebhookEnvelope { return $this->inner->normalize_webhook( $request ); } }; } ); } );`,
			},
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);

		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh`,
			{ waitUntil: 'domcontentloaded' }
		);
		const overviewTrustNotice = page
			.locator('[data-ran-booster-provider-trust-notice]')
			.first();
		await expect(overviewTrustNotice).toBeVisible();
		await expect(overviewTrustNotice).toContainText(
			'E2E External GitHub Provider'
		);
		await expect(overviewTrustNotice).toContainText(
			'can read its saved credentials'
		);
		const overviewAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat1-external-provider-trust-overview',
			media: 'default',
		});
		expect(overviewAxe.violationCount).toBe(0);

		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials`,
			{ waitUntil: 'domcontentloaded' }
		);
		await page
			.getByRole('link', { name: 'Add credential', exact: true })
			.first()
			.click();
		const addDialog = page.getByRole('dialog', {
			name: 'Add GitHub repository credential',
		});
		await expect(addDialog).toBeVisible();
		const modalTrustNotice = addDialog.locator(
			'[data-ran-booster-provider-trust-notice]'
		);
		await expect(modalTrustNotice).toBeVisible();
		await expect(modalTrustNotice).toContainText(
			'E2E External GitHub Provider'
		);

		await captureDegradedScenario(page, {
			id: 'cat1-external-provider-trust-notice',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	// -------------------------------------------------------------------------
	// Category 3: Credential lifecycle, validation & authority edge states
	// -------------------------------------------------------------------------

	test('Category 3: expiring-soon and expired credential banners & summary card', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const optionSnapshots = snapshotOptions(
			['ran_booster_credential_expiry_observations'],
			{ runtime }
		);
		const storageSnapshot = prepareCleanHarnessStorage(
			runtime,
			'ds-cat3-exp'
		);
		cleanupTasks.push([
			'restore-expiry-options',
			() => restoreOptions(optionSnapshots, { runtime }),
		]);
		cleanupTasks.push([
			'restore-storage',
			() => restoreHarnessStorage(storageSnapshot),
		]);

		const nowMs = Date.now();
		const inFiveDays = new Date(nowMs + 5 * 86_400_000)
			.toISOString()
			.slice(0, 10);
		const twoDaysAgo = new Date(nowMs - 2 * 86_400_000)
			.toISOString()
			.slice(0, 10);

		provisionStorageAndSecrets(runtime, {
			credentials: [
				{
					label: 'E2E Expiring Soon Token',
					kind: 'fine-grained',
					owner: 'e2e-fixtures',
					manualExpiresOn: inFiveDays,
				},
				{
					label: 'E2E Expired Token',
					kind: 'fine-grained',
					owner: 'e2e-fixtures',
					manualExpiresOn: twoDaysAgo,
				},
			],
		});

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);

		// First verify GitHub -> Credentials summary card, expired/expiring badges, and zero mobile overflow (390px & 320px).
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials`,
			{ waitUntil: 'domcontentloaded' }
		);
		await expect(page.getByText('E2E Expired Token').first()).toBeVisible();
		await expect(
			page.getByText('E2E Expiring Soon Token').first()
		).toBeVisible();
		const credentialsDesktopAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat3-expiry-credentials-desktop',
			media: 'default',
		});
		expect(credentialsDesktopAxe.violationCount).toBe(0);

		const credentialsCollection = page
			.locator('.ran-booster-collection')
			.first();
		const firstCredentialDetails = page
			.locator(
				'.ran-booster-provider-management-table--access [data-ran-booster-ui-disclosure="credential-details"]'
			)
			.first();
		const firstCredentialCopyButton = page
			.locator(
				'.ran-booster-provider-management-table--access [data-copy-value-button]'
			)
			.first();
		if (!(await firstCredentialCopyButton.isVisible().catch(() => false))) {
			await firstCredentialDetails
				.locator('button, [role="button"], summary')
				.filter({ hasText: 'Credential details' })
				.first()
				.click();
		}
		await expect(firstCredentialCopyButton).toBeVisible();
		const applyRowsButton = page
			.locator('.ran-booster-provider-table-navigation')
			.getByRole('button', { name: 'Apply', exact: true });
		for (const mobileViewport of [
			VIEWPORTS.mobile,
			{ width: 320, height: 844 },
		]) {
			await page.setViewportSize(mobileViewport);
			await waitForPaintSettle(page);
			await assertNoHorizontalOverflow(
				page,
				`cat3-expiry-credentials (${mobileViewport.width}px)`
			);
			await assertInsideContainer(
				firstCredentialCopyButton,
				credentialsCollection,
				`cat3-expiry-credentials copy button (${mobileViewport.width}px)`
			);
			await assertMinimumTargetSize(
				firstCredentialCopyButton,
				`cat3-expiry-credentials copy button (${mobileViewport.width}px)`,
				32
			);

			// Focusing the visually hidden pagination Apply button must reveal it in flow with 0px overflow and 0 Axe violations.
			await applyRowsButton.focus();
			await expect(applyRowsButton).toBeVisible();
			const focusedStyles = await applyRowsButton.evaluate((el) => {
				const style = el.ownerDocument.defaultView.getComputedStyle(el);
				return {
					position: style.position,
					clipPath: style.clipPath,
					overflow: style.overflow,
					opacity: Number.parseFloat(style.opacity),
					outlineStyle: style.outlineStyle,
					outlineWidth: Number.parseFloat(style.outlineWidth),
				};
			});
			expect(focusedStyles.position).toBe('static');
			expect(focusedStyles.clipPath).toBe('none');
			expect(focusedStyles.overflow).toBe('visible');
			expect(focusedStyles.opacity).toBeGreaterThan(0);
			expect(focusedStyles.outlineStyle).toBe('solid');
			expect(focusedStyles.outlineWidth).toBeGreaterThan(0);
			await assertInsideContainer(
				applyRowsButton,
				credentialsCollection,
				`cat3-expiry-credentials focused Apply button (${mobileViewport.width}px)`
			);
			await assertMinimumTargetSize(
				applyRowsButton,
				`cat3-expiry-credentials focused Apply button (${mobileViewport.width}px)`,
				32
			);
			await assertNoHorizontalOverflow(
				page,
				`cat3-expiry-credentials focused Apply (${mobileViewport.width}px)`
			);
			const focusedApplyAxe = await scanBoosterAccessibility(page, {
				journey: 'DEGRADED',
				state: `cat3-expiry-credentials-apply-focus-${mobileViewport.width}px`,
				media: 'default',
			});
			expect(focusedApplyAxe.violationCount).toBe(0);
			await applyRowsButton.blur();
		}
		await page.setViewportSize(VIEWPORTS.desktop);

		// Capture global Credential expiry reminder banner on Managed Plugins across desktop & mobile.
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins`,
			{ waitUntil: 'domcontentloaded' }
		);
		const expiryBanner = page.locator(
			'[data-ran-booster-credential-expiry-notice]'
		);
		await expect(expiryBanner).toBeVisible();
		await expect(expiryBanner).toContainText('Credential expiry reminder');
		await expect(expiryBanner).toContainText('E2E Expired Token');
		await expect(expiryBanner).toContainText('E2E Expiring Soon Token');

		await captureDegradedScenario(page, {
			id: 'cat3-credential-expiring-and-expired-banners',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 3: missing credential profile notice on managed package Edit settings', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const slug = 'e2e-ds-missing-cred';
		const missingCredId = 'cred_missing_ds_01';
		seedPluginFixtures(runtime, [
			{
				slug,
				name: 'E2E DS Missing Cred Plugin',
				managed: true,
				private: true,
				repoId: '921301',
				credentialId: missingCredId,
			},
		]);
		cleanupTasks.push([
			'cleanup-missing-cred-plugin',
			() => cleanupPluginFixtures(runtime, [slug]),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins&package=${encodeURIComponent(`${slug}/${slug}.php`)}`,
			{ waitUntil: 'domcontentloaded' }
		);

		const credSelect = page.locator('#ran-booster-credential-id');
		await expect(credSelect).toBeVisible();
		await expect(credSelect).toHaveValue(missingCredId);
		const missingNotice = page.locator(
			'[data-ran-booster-missing-credential]'
		);
		await expect(missingNotice).toBeVisible();
		await expect(missingNotice).toContainText(
			'The saved credential profile for this package is missing.'
		);

		await captureDegradedScenario(page, {
			id: 'cat3-missing-credential-profile-on-package',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 3: pre-save provider-invalid rejection, type-change mismatch & Validate failure', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const stubBackup = snapshotStubManifest(runtime);
		const optionSnapshots = snapshotOptions(
			[
				'ran_booster_credential_expiry_observations',
				'ran_booster_public_repository_lookup_profiles',
			],
			{ runtime }
		);
		const priorMaxActivityId = readMaxActivityId({ runtime });
		const storageSnapshot = prepareCleanHarnessStorage(
			runtime,
			'ds-cat3-val'
		);
		cleanupTasks.push([
			'cleanup-validate-activity',
			() =>
				cleanupActivityRows(
					priorMaxActivityId,
					'credential.validate',
					'gh',
					{ runtime }
				),
		]);
		cleanupTasks.push([
			'restore-stub',
			() => restoreStubManifest(runtime, stubBackup),
		]);
		cleanupTasks.push([
			'restore-options',
			() => restoreOptions(optionSnapshots, { runtime }),
		]);
		cleanupTasks.push([
			'restore-storage',
			() => restoreHarnessStorage(storageSnapshot),
		]);

		// Seed one valid credential first, then switch stub /user to 401 so pre-save & Validate fail.
		provisionStorageAndSecrets(runtime, {
			credentials: [
				{
					label: 'E2E Revoked Cred',
					kind: 'fine-grained',
					owner: 'e2e-fixtures',
				},
			],
		});
		writeDegradedStubManifest(
			runtime,
			{},
			{
				user: {
					login: 'e2e-bot',
					fixture: 'degraded-screens-revoked',
					status: 401,
					payload: { message: 'Bad credentials' },
				},
			}
		);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials`,
			{ waitUntil: 'domcontentloaded' }
		);

		// 1. Trigger Add credential with a syntactically valid runtime token rejected by stub 401 before save.
		await page
			.getByRole('link', { name: 'Add credential', exact: true })
			.first()
			.click();
		const addDialog = page.getByRole('dialog', {
			name: 'Add GitHub repository credential',
		});
		await expect(addDialog).toBeVisible();
		await addDialog
			.getByLabel('Label (required)')
			.fill('E2E Rejected Cred');
		await addDialog
			.getByLabel('Credential type')
			.selectOption('fine-grained');
		await addDialog
			.getByLabel('Resource owner (required)')
			.fill('e2e-fixtures');
		await fillSecretInput(
			addDialog.getByLabel('Personal access token'),
			generateSyntheticGitHubToken('fine-grained')
		);
		await addDialog
			.getByRole('button', { name: 'Save credential', exact: true })
			.click();

		// Pre-save rejection keeps dialog open with explicit error copy.
		await expect(
			addDialog.getByText(/Git provider rejected the credential/i).first()
		).toBeVisible({
			timeout: 15_000,
		});
		const preSaveAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat3-presave-401-rejection',
			media: 'default',
		});
		expect(preSaveAxe.violationCount).toBe(0);

		// 2. Reload cleanly and run inline Validate against the 401 stub to verify aligned rejection copy
		// and strict WCAG 2.2 AA Axe compliance while the failure snackbar is visible.
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials`,
			{ waitUntil: 'domcontentloaded' }
		);
		await page
			.getByRole('button', { name: 'Validate', exact: true })
			.first()
			.click();
		const validateSnackbar = page
			.locator('.ran-booster-snackbar-host .components-snackbar')
			.first();
		await expect(validateSnackbar).toBeVisible({ timeout: 15_000 });
		await expect(validateSnackbar).toContainText(
			/rejected|invalid|expired|Bad credentials|could not be validated/i
		);
		await assertDesktopAndMobileAxeClean(
			page,
			'cat3-validate-failure-snackbar'
		);

		// 3. Reload cleanly, edit the saved fine-grained credential, switch Credential type to classic -> type-change re-validation error, and capture.
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials`,
			{ waitUntil: 'domcontentloaded' }
		);
		await page
			.getByRole('link', { name: 'Edit', exact: true })
			.first()
			.click();
		const editDialog = page.getByRole('dialog').first();
		await expect(editDialog).toBeVisible();
		await editDialog.getByLabel('Credential type').selectOption('classic');
		await Promise.all([
			page.waitForResponse(
				(res) =>
					res.request().method() === 'POST' &&
					res.url().includes('wp-admin/') &&
					res.status() >= 400
			),
			editDialog
				.getByRole('button', { name: 'Save credential', exact: true })
				.click(),
		]);
		const typeChangeError = editDialog
			.locator(
				'[data-ran-booster-admin-mutation-error]:not([hidden]), [data-ran-booster-field-error]:not([hidden]), [role="alert"]:not([hidden])'
			)
			.first();
		await expect(typeChangeError).toBeVisible({ timeout: 15_000 });
		await expect(typeChangeError).toContainText(/\S+/);

		// Filter only expected HTTP 400/401/422 negative credential validation console entries.
		const filteredExpectedHttpErrors = filterExpectedHttpConsoleErrors(
			errors,
			'400|401|422',
			'wp-admin\\/(?:admin-ajax|admin)\\.php'
		);

		await captureDegradedScenario(page, {
			id: 'cat3-credential-validation-and-type-change-errors',
			errors,
			phpLogOffset,
			runtime,
			filteredExpectedHttpErrors,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 3: credential delete modal lists explicit private dependents and excludes Default/null packages', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const storageSnapshot = prepareCleanHarnessStorage(
			runtime,
			'ds-cat3-del'
		);
		const explicitSlug = 'e2e-ds-priv-explicit';
		const defaultNullSlug = 'e2e-ds-priv-default-null';
		cleanupTasks.push([
			'cleanup-private-dependents',
			() =>
				cleanupPluginFixtures(runtime, [explicitSlug, defaultNullSlug]),
		]);
		cleanupTasks.push([
			'restore-storage',
			() => restoreHarnessStorage(storageSnapshot),
		]);

		const seeded = provisionStorageAndSecrets(runtime, {
			credentials: [
				{
					label: 'E2E Sole Private Cred',
					kind: 'fine-grained',
					owner: 'e2e-fixtures',
				},
			],
		});
		const soleCredId = seeded.credentialIds[0];

		seedPluginFixtures(runtime, [
			{
				slug: explicitSlug,
				name: 'E2E Explicit Private Plugin',
				managed: true,
				private: true,
				repoId: '921311',
				credentialId: soleCredId,
			},
			{
				slug: defaultNullSlug,
				name: 'E2E Default Null Private Plugin',
				managed: true,
				private: true,
				repoId: '921312',
				credentialId: null,
			},
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials`,
			{ waitUntil: 'domcontentloaded' }
		);

		const deleteLink = page
			.getByRole('link', { name: 'Delete', exact: true })
			.first();
		await expect(deleteLink).toBeVisible();
		await deleteLink.click();

		const deleteDialog = page
			.getByRole('alertdialog')
			.or(page.getByRole('dialog'))
			.first();
		await expect(deleteDialog).toBeVisible({ timeout: 10_000 });
		await expect(deleteDialog).toContainText('E2E Explicit Private Plugin');
		await expect(deleteDialog).not.toContainText(
			'E2E Default Null Private Plugin'
		);
		await expect(deleteDialog).toContainText(
			'Revoke the token at the Git provider'
		);

		await captureDegradedScenario(page, {
			id: 'cat3-credential-delete-modal-with-dependents',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 3: public repository lookup stale profile warning & save error alert', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const optionSnapshots = snapshotOptions(
			['ran_booster_public_repository_lookup_profiles'],
			{ runtime }
		);
		const storageSnapshot = prepareCleanHarnessStorage(
			runtime,
			'ds-cat3-lookup'
		);
		cleanupTasks.push([
			'restore-lookup-options',
			() => restoreOptions(optionSnapshots, { runtime }),
		]);
		cleanupTasks.push([
			'restore-storage',
			() => restoreHarnessStorage(storageSnapshot),
		]);

		provisionStorageAndSecrets(runtime, {
			credentials: [
				{
					label: 'E2E Available Lookup Cred',
					kind: 'fine-grained',
					owner: 'e2e-fixtures',
				},
			],
		});
		const missingProfileId = 'cred_stale_lookup_01';
		wpEval(
			`update_option( 'ran_booster_public_repository_lookup_profiles', array( 'gh' => (string) getenv( 'E2E_DS_LOOKUP_ID' ) ), false );`,
			{ E2E_DS_LOOKUP_ID: missingProfileId },
			{ runtime }
		);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh`,
			{ waitUntil: 'domcontentloaded' }
		);

		const lookupRegion = page.locator(
			'#ran-booster-public-lookup-profile-region'
		);
		await expect(lookupRegion).toBeVisible();
		await expect(
			lookupRegion.locator('#ran-booster-public-lookup-profile')
		).toHaveValue(missingProfileId);
		await expect(lookupRegion).toContainText(
			'The configured public lookup profile is missing. Choose Anonymous or another saved profile, then save the preference.'
		);

		// Submit the stale missing profile ID to trigger the inline HTMX error alert.
		await Promise.all([
			page.waitForResponse(
				(res) =>
					res.request().method() === 'POST' &&
					res.url().includes('wp-admin/') &&
					res.status() >= 400
			),
			lookupRegion
				.getByRole('button', { name: 'Save', exact: true })
				.click(),
		]);
		const lookupError = lookupRegion.locator(
			'#ran-booster-public-lookup-profile-error'
		);
		await expect(lookupError).toBeVisible({ timeout: 15_000 });
		await expect(lookupError).toContainText(/\S+/);

		const filteredExpectedHttpErrors = filterExpectedHttpConsoleErrors(
			errors,
			'400|404|422',
			'wp-admin\\/(?:admin-ajax|admin)\\.php'
		);

		await captureDegradedScenario(page, {
			id: 'cat3-public-lookup-stale-and-error-state',
			errors,
			phpLogOffset,
			runtime,
			filteredExpectedHttpErrors,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 3: credential replacement (Swap consumers) dialog with active dependents', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const optionSnapshots = snapshotOptions(
			['ran_booster_public_repository_lookup_profiles'],
			{ runtime }
		);
		const storageSnapshot = prepareCleanHarnessStorage(
			runtime,
			'ds-cat3-swap'
		);
		const depSlug = 'e2e-ds-swap-dependent';
		cleanupTasks.push([
			'cleanup-swap-dependent',
			() => cleanupPluginFixtures(runtime, [depSlug]),
		]);
		cleanupTasks.push([
			'restore-swap-options',
			() => restoreOptions(optionSnapshots, { runtime }),
		]);
		cleanupTasks.push([
			'restore-storage',
			() => restoreHarnessStorage(storageSnapshot),
		]);

		const seeded = provisionStorageAndSecrets(runtime, {
			credentials: [
				{
					label: 'E2E Swap Source Cred',
					kind: 'fine-grained',
					owner: 'e2e-fixtures',
				},
				{
					label: 'E2E Swap Target Cred',
					kind: 'fine-grained',
					owner: 'e2e-fixtures',
				},
			],
		});
		const [sourceCredId] = seeded.credentialIds;
		wpEval(
			`update_option( 'ran_booster_public_repository_lookup_profiles', array( 'gh' => (string) getenv( 'E2E_DS_SWAP_SRC' ) ), false );`,
			{ E2E_DS_SWAP_SRC: sourceCredId },
			{ runtime }
		);
		seedPluginFixtures(runtime, [
			{
				slug: depSlug,
				name: 'E2E Swap Dependent Plugin',
				managed: true,
				private: true,
				repoId: '921321',
				credentialId: sourceCredId,
			},
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials`,
			{ waitUntil: 'domcontentloaded' }
		);

		const swapTrigger = page
			.locator('.ran-booster-open-swap-credential-modal')
			.first();
		await expect(swapTrigger).toBeVisible();
		await swapTrigger.click();

		const swapDialog = page.getByRole('dialog', {
			name: 'Swap credential consumers',
		});
		await expect(swapDialog).toBeVisible({ timeout: 10_000 });
		await expect(swapDialog).toContainText('E2E Swap Dependent Plugin');
		const targetSelect = swapDialog.locator(
			'#ran-booster-swap-access-replacement'
		);
		await expect(targetSelect).toContainText('E2E Swap Target Cred');
		await targetSelect.selectOption(seeded.credentialIds[1]);
		const transferCheckbox = swapDialog.locator(
			'#ran-booster-swap-access-transfer-public-lookup'
		);
		await expect(transferCheckbox).toBeVisible();
		await expect(transferCheckbox).toBeChecked();

		await captureDegradedScenario(page, {
			id: 'cat3-credential-swap-dialog-with-dependents',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});
});
