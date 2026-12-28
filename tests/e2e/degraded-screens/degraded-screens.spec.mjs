/**
 * On-demand Degraded Screens Playwright Suite — Categories 2, 4, and 9.
 *
 * Runs strictly on demand (`pnpm e2e:degraded-screens`) against a fresh
 * harness-owned disposable WordPress site with `RAN_E2E_AXE_MODE=enforce`.
 * Never runs in per-PR smoke CI (`pnpm test:e2e:smoke`).
 *
 * Covers:
 * - Category 2: Credential storage & secret failures (Phase 1 + orphaned reset + adopt existing)
 * - Category 4: Environment & coexistence locks (Phase 1 + invalid/overflow inventory + self-update disabled)
 * - Category 9: Custom-role & restricted-capability states (all 5 scenarios)
 */

import { expect, test } from '@playwright/test';
import { getAxeMode, scanBoosterAccessibility } from '../helpers/axe.mjs';
import { assertNoHorizontalOverflow, VIEWPORTS } from '../helpers/geometry.mjs';
import {
	cleanupActivityRows,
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
	cleanupCustomRoleUser,
	cleanupRestrictedInstallerUser,
	cleanupTransporterAdoptVsFreshFixtures,
	clearDatabaseEncryptionKey,
	DS_ADOPT_PLUGIN,
	DS_FRESH_PLUGIN,
	generateSyntheticGitHubToken,
	hasDatabaseEncryptionKey,
	installDegradedConstantsBridge,
	loginAsUser,
	removeDegradedConstantsBridge,
	removeWpPusherFixtureDir,
	requireHarnessOwnedSite,
	restoreStubManifest,
	seedCustomRoleUser,
	seedDatabaseEncryptionKeyWithoutPath,
	seedRestrictedInstallerUser,
	seedTransporterAdoptVsFreshFixtures,
	seedWpPusherConflict,
	setDegradedConstants,
	snapshotStubManifest,
} from './fixtures.mjs';
import {
	cleanupInvalidPackageInventoryRow,
	cleanupOverflowPackageInventoryRows,
	cleanupPluginFixtures,
	corruptVerifiedStorageFile,
	provisionStorageAndSecrets,
	provisionUnknownSourceStorage,
	removeInactiveMigratorExtension,
	removeVerifiedStorageLeaf,
	retargetToEmptySiblingStorageLeaf,
	seedInactiveMigratorExtension,
	seedInvalidPackageInventoryRow,
	seedOverflowPackageInventoryRows,
	seedPluginFixtures,
	writeDegradedStubManifest,
} from './phase2-fixtures.mjs';

test.describe('Degraded Screens Suite — Categories 2, 4, and 9', () => {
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
	// Category 2: Credential storage & secret failures
	// -------------------------------------------------------------------------

	test('Category 2: storage_key_present_without_path recovery, invalid-phrase client-side validation, and zero Adopt button', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		seedDatabaseEncryptionKeyWithoutPath(runtime);
		cleanupTasks.push([
			'clear-database-key',
			() => clearDatabaseEncryptionKey(runtime),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Settings');

		const storageCard = page.locator('#ran-booster-storage');
		await expect(storageCard).toBeVisible();
		await expect(storageCard).toHaveAttribute(
			'data-ran-booster-storage-reason',
			'storage_key_present_without_path'
		);
		await expect(
			storageCard.getByRole('heading', {
				name: 'Reset database encryption key',
				level: 4,
			})
		).toBeVisible();
		await expect(
			storageCard.getByRole('button', {
				name: 'Reconnect existing storage',
			})
		).toHaveCount(0);

		const confirmationInput = storageCard.locator(
			'#ran-booster-reset-confirmation'
		);
		await expect(confirmationInput).toBeVisible();
		await expect(confirmationInput).toHaveAttribute(
			'data-ran-booster-reset-confirmation',
			'RESET DATABASE KEY'
		);

		await captureDegradedScenario(page, {
			id: 'cat2-storage-key-without-path',
			errors,
			phpLogOffset,
			runtime,
		});

		await confirmationInput.fill('WRONG PHRASE');
		await storageCard
			.getByRole('button', { name: 'Reset database key', exact: true })
			.click();

		await expect(confirmationInput).toHaveAttribute('aria-invalid', 'true');
		const confirmationError = storageCard.locator(
			'#ran-booster-reset-confirmation-error'
		);
		await expect(confirmationError).toBeVisible();
		await expect(confirmationError).toContainText(
			'Type RESET DATABASE KEY exactly to confirm resetting the database key.'
		);
		expect(hasDatabaseEncryptionKey(runtime)).toBe(true);

		const invalidAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat2-storage-key-without-path-invalid-confirmation',
			media: 'default',
		});
		expect(invalidAxe.violationCount).toBe(0);
		await assertNoPhpErrors(page, { logOffset: phpLogOffset, runtime });
		errors.assertClean();
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 2: storage_key_present_without_path with DISALLOW_FILE_MODS disabled fallback', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		setDegradedConstants(constantsBridge, { DISALLOW_FILE_MODS: true });
		seedDatabaseEncryptionKeyWithoutPath(runtime);
		cleanupTasks.push([
			'clear-database-key',
			() => clearDatabaseEncryptionKey(runtime),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Settings');

		const storageCard = page.locator('#ran-booster-storage');
		await expect(storageCard).toBeVisible();
		await expect(
			storageCard.getByRole('heading', {
				name: 'Reset database encryption key',
				level: 4,
			})
		).toBeVisible();
		await expect(
			storageCard.locator('#ran-booster-storage-file-mods-reason')
		).toContainText(
			'This site does not allow file changes, so Booster cannot change its secure storage.'
		);

		const disabledResetButton = storageCard.getByRole('button', {
			name: 'Reset database key',
			exact: true,
		});
		await expect(disabledResetButton).toBeVisible();
		await expect(disabledResetButton).toBeDisabled();
		await expect(disabledResetButton).toHaveAttribute(
			'aria-disabled',
			'true'
		);
		await expect(disabledResetButton).toHaveAttribute(
			'aria-describedby',
			'ran-booster-storage-file-mods-reason'
		);
		await expect(
			storageCard.locator('#ran-booster-reset-confirmation')
		).toHaveCount(0);
		await expect(
			storageCard.getByRole('button', {
				name: 'Reconnect existing storage',
			})
		).toHaveCount(0);

		await captureDegradedScenario(page, {
			id: 'cat2-storage-key-without-path-file-mods-disabled',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 2: missing storage setup_available with expanded manual setup instructions', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Settings');

		const storageCard = page.locator('#ran-booster-storage');
		await expect(storageCard).toBeVisible();
		await expect(
			storageCard.locator('[data-ran-booster-storage-status]')
		).toHaveAttribute('data-ran-booster-storage-status', 'setup_available');
		await expect(
			storageCard.getByRole('button', {
				name: 'Set up default storage',
				exact: true,
			})
		).toBeEnabled();

		const manualToggle = storageCard.getByRole('button', {
			name: 'Custom setup instructions',
			exact: true,
		});
		await expect(manualToggle).toBeVisible();
		await manualToggle.click();
		await expect(storageCard).toContainText(
			'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR'
		);

		await captureDegradedScenario(page, {
			id: 'cat2-storage-missing-manual-setup',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 2: non-HTTPS admin warning on Provider credentials', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'GitHub');

		const httpNotice = page.locator(
			'[data-ran-booster-http-transport-notice="plain_http"]'
		);
		await expect(httpNotice).toBeVisible();
		await expect(httpNotice).toContainText(
			'This admin page is loaded over plain HTTP.'
		);

		await captureDegradedScenario(page, {
			id: 'cat2-provider-non-https-warning',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 2: Troubleshooting unified Secure storage & database worst-case attention state', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		seedDatabaseEncryptionKeyWithoutPath(runtime);
		cleanupTasks.push([
			'clear-database-key',
			() => clearDatabaseEncryptionKey(runtime),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Troubleshooting');

		const unifiedPanel = page.locator('#ran-booster-installation-storage');
		await expect(unifiedPanel).toBeVisible();
		await expect(unifiedPanel).toContainText('Secure storage & database');
		await expect(unifiedPanel).toContainText('Needs attention');
		await expect(
			page.locator('#ran-booster-installation-credential-storage')
		).toBeVisible();
		await expect(
			page.locator('#ran-booster-installation-database')
		).toBeVisible();
		await expect(
			unifiedPanel.getByRole('link', {
				name: 'Open secure credential storage settings',
				exact: true,
			})
		).toBeVisible();

		await captureDegradedScenario(page, {
			id: 'cat2-troubleshooting-storage-attention',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 2: orphaned encrypted storage file without database key (RESET STORAGE)', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const storageSnapshot = prepareCleanHarnessStorage(
			runtime,
			'ds-orphan'
		);
		cleanupTasks.push([
			'restore-harness-storage',
			() => restoreHarnessStorage(storageSnapshot),
		]);
		provisionStorageAndSecrets(runtime, {
			credentials: [
				{
					label: 'E2E DS Orphaned Cred',
					kind: 'fine-grained',
					owner: 'e2e-fixtures',
				},
			],
		});
		clearDatabaseEncryptionKey(runtime);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Settings');

		const storageCard = page.locator('#ran-booster-storage');
		await expect(storageCard).toBeVisible();
		await expect(
			storageCard.locator('[data-ran-booster-storage-status]')
		).toHaveAttribute(
			'data-ran-booster-storage-status',
			'storage_needs_attention'
		);
		await expect(
			storageCard.getByRole('heading', {
				name: 'Start over with empty credential storage',
				level: 4,
			})
		).toBeVisible();
		const confirmationInput = storageCard.locator(
			'#ran-booster-reset-confirmation'
		);
		await expect(confirmationInput).toBeVisible();
		await expect(confirmationInput).toHaveAttribute(
			'data-ran-booster-reset-confirmation',
			'RESET STORAGE'
		);
		await expect(
			storageCard.getByRole('button', {
				name: 'Reset credential storage',
				exact: true,
			})
		).toBeEnabled();

		await captureDegradedScenario(page, {
			id: 'cat2-storage-orphaned-reset',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 2: encrypted storage unavailable with constant credential configured', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const stubBackup = snapshotStubManifest(runtime);
		const optionSnapshots = snapshotOptions(
			['ran_booster_credential_expiry_observations'],
			{ runtime }
		);
		const priorMaxActivityId = readMaxActivityId({ runtime });
		cleanupTasks.push([
			'cleanup-constant-validate-activity',
			() =>
				cleanupActivityRows(
					priorMaxActivityId,
					'credential.validate',
					'gh',
					{ runtime }
				),
		]);
		cleanupTasks.push([
			'restore-constant-stub',
			() => restoreStubManifest(runtime, stubBackup),
		]);
		cleanupTasks.push([
			'restore-constant-options',
			() => restoreOptions(optionSnapshots, { runtime }),
		]);
		cleanupTasks.push([
			'clear-database-key',
			() => clearDatabaseEncryptionKey(runtime),
		]);

		// Query the active GitHub provider's declared credential constant name so the scenario stays valid across the clean-cut rename.
		const declaredConstantName =
			wpEval(
				`
				$policy = new RAN\\BoosterGitHubProvider\\V1\\CredentialPolicy();
				$names  = $policy->get_constant_names();
				echo is_string( $names[0] ?? null ) ? $names[0] : 'RAN_BOOSTER_GH_TOKEN';
				`,
				{},
				{ runtime }
			) || 'RAN_BOOSTER_GH_TOKEN';

		seedDatabaseEncryptionKeyWithoutPath(runtime);
		setDegradedConstants(constantsBridge, {
			[declaredConstantName]: generateSyntheticGitHubToken('classic'),
		});
		writeDegradedStubManifest(
			runtime,
			{},
			{
				user: {
					login: 'e2e-constant-bot',
					fixture: 'degraded-screens-constant-valid',
					status: 200,
					payload: { login: 'e2e-constant-bot' },
				},
			}
		);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);

		// 1. GitHub -> Credentials shows the storage-unavailable notice, hides write controls, and exposes the read-only constant row.
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials`,
			{ waitUntil: 'domcontentloaded' }
		);
		const storageNotice = page.locator(
			'[data-ran-booster-provider-storage-notice]'
		);
		await expect(storageNotice).toBeVisible();
		await expect(storageNotice).toContainText(
			'Saved credentials are unavailable.'
		);
		await expect(
			page.getByRole('link', { name: 'Add credential', exact: true })
		).toHaveCount(0);
		await expect(
			page.getByRole('button', { name: 'Add credential', exact: true })
		).toHaveCount(0);

		const credentialsTable = page.locator(
			'table.ran-booster-provider-management-table'
		);
		await expect(credentialsTable).toBeVisible();
		await expect(credentialsTable).toContainText(
			'Managed by deployment configuration'
		);
		await expect(
			credentialsTable.getByRole('link', { name: 'Edit', exact: true })
		).toHaveCount(0);
		await expect(
			credentialsTable.getByRole('link', { name: 'Delete', exact: true })
		).toHaveCount(0);

		// 2. Read-only Validate action succeeds without writing any sidecar file.
		const validateButton = credentialsTable.getByRole('button', {
			name: 'Validate',
			exact: true,
		});
		await expect(validateButton).toBeVisible();
		await expect(validateButton).toBeEnabled();
		await validateButton.click();
		await expect(
			page.locator('#ran-booster-credential-validation-error-constant')
		).toContainText('Repository credential validated successfully.', {
			timeout: 15_000,
		});

		await captureDegradedScenario(page, {
			id: 'cat2-storage-unavailable-constant-credential',
			errors,
			phpLogOffset,
			runtime,
		});

		// 3. Package connect/install credential selector exposes the constant option cleanly on desktop & mobile.
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins-create`,
			{ waitUntil: 'domcontentloaded' }
		);
		const credentialSelect = page.locator('#ran-booster-credential-id');
		await expect(credentialSelect).toBeVisible();
		await expect(
			credentialSelect.locator('option[value="constant"]')
		).toHaveCount(1);

		for (const [label, viewport] of [
			['desktop', VIEWPORTS.desktop],
			['mobile', VIEWPORTS.mobile],
		]) {
			await page.setViewportSize(viewport);
			await waitForPaintSettle(page);
			await assertNoHorizontalOverflow(
				page,
				`cat2-storage-unavailable-constant-install (${label})`
			);
			const axe = await scanBoosterAccessibility(page, {
				journey: 'DEGRADED',
				state: `cat2-storage-unavailable-constant-install-${label}`,
				media: 'default',
			});
			expect(axe.violationCount).toBe(0);
		}
		await page.setViewportSize(VIEWPORTS.desktop);
		await assertNoPhpErrors(page, { logOffset: phpLogOffset, runtime });
		errors.assertClean();
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 2: Reconnect existing authenticated sibling storage offer', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const storageSnapshot = prepareCleanHarnessStorage(runtime, 'ds-adopt');
		cleanupTasks.push([
			'restore-harness-storage',
			() => restoreHarnessStorage(storageSnapshot),
		]);
		const seeded = provisionStorageAndSecrets(runtime, {
			credentials: [
				{
					label: 'E2E DS Sibling Cred',
					kind: 'fine-grained',
					owner: 'e2e-fixtures',
				},
			],
		});
		const leaves = retargetToEmptySiblingStorageLeaf(
			runtime,
			seeded.configuredPath
		);
		cleanupTasks.push([
			'remove-original-sibling-leaf',
			() => removeVerifiedStorageLeaf(runtime, leaves.originalLeafDir),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Settings');

		const storageCard = page.locator('#ran-booster-storage');
		await expect(storageCard).toBeVisible();
		await expect(
			storageCard.getByRole('heading', {
				name: 'Existing Booster storage found',
				level: 4,
			})
		).toBeVisible();
		await expect(storageCard).toContainText('Verified storage directory:');
		await expect(
			storageCard.getByRole('button', {
				name: 'Reconnect existing storage',
				exact: true,
			})
		).toBeEnabled();

		await captureDegradedScenario(page, {
			id: 'cat2-storage-adopt-existing',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 2: unreadable encrypted storage file (distinct from missing DB key)', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const storageSnapshot = prepareCleanHarnessStorage(
			runtime,
			'ds-unreadable'
		);
		cleanupTasks.push([
			'restore-harness-storage',
			() => restoreHarnessStorage(storageSnapshot),
		]);
		const seeded = provisionStorageAndSecrets(runtime, {
			credentials: [
				{
					label: 'E2E DS Unreadable Cred',
					kind: 'fine-grained',
					owner: 'e2e-fixtures',
				},
			],
		});
		corruptVerifiedStorageFile(runtime, seeded.configuredPath);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Settings');

		const storageCard = page.locator('#ran-booster-storage');
		await expect(storageCard).toBeVisible();
		await expect(
			storageCard.locator('[data-ran-booster-storage-status]')
		).toHaveAttribute(
			'data-ran-booster-storage-status',
			'storage_needs_attention'
		);
		await expect(storageCard).toHaveAttribute(
			'data-ran-booster-storage-reason',
			'storage_authentication_failed'
		);
		await expect(storageCard).toContainText(
			"The secrets file could not be authenticated with this site's database key."
		);
		await expect(
			storageCard.getByRole('button', {
				name: 'Reset credential storage',
				exact: true,
			})
		).toHaveCount(0);

		await captureDegradedScenario(page, {
			id: 'cat2-storage-unreadable-file',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 2: direct-PHP server-cron storage path warning (#2236/#2335)', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const storage = provisionUnknownSourceStorage(runtime);
		cleanupTasks.push([
			'remove-unknown-source-leaf',
			() => removeVerifiedStorageLeaf(runtime, storage.leafDir),
		]);
		cleanupTasks.push([
			'clear-database-key',
			() => clearDatabaseEncryptionKey(runtime),
		]);
		setDegradedConstants(constantsBridge, {
			RAN_BOOSTER_ENCRYPTED_SECRETS_DIR: storage.leafDir,
		});

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Settings');

		const storageCard = page.locator('#ran-booster-storage');
		await expect(storageCard).toBeVisible();
		await expect(
			storageCard.locator('[data-ran-booster-storage-status]')
		).toHaveAttribute('data-ran-booster-storage-status', 'storage_healthy');
		const cronWarning = storageCard.locator(
			'#ran-booster-storage-cli-cron-warning'
		);
		await expect(cronWarning).toBeVisible();
		await expect(cronWarning).toContainText('wp-cron.php');

		await captureDegradedScenario(page, {
			id: 'cat2-storage-cli-cron-warning',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	// -------------------------------------------------------------------------
	// Category 4: Environment & coexistence locks
	// -------------------------------------------------------------------------

	test('Category 4: DISALLOW_FILE_MODS locked Settings and Provider surfaces', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		setDegradedConstants(constantsBridge, {
			DISALLOW_FILE_MODS: true,
			WP_ENVIRONMENT_TYPE: 'production',
		});

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Settings');

		const branchSwitch = page.getByRole('switch', {
			name: 'Allow branch sources',
		});
		await expect(branchSwitch).toBeVisible();
		await expect(branchSwitch).toBeDisabled();
		await expect(
			page.locator('#ran-booster-save-branch_sources')
		).toBeDisabled();
		await expect(
			page.locator('#ran-booster-branch-sources-unavailable')
		).toBeVisible();

		const storageCard = page.locator('#ran-booster-storage');
		await expect(
			storageCard.locator('#ran-booster-storage-file-mods-reason')
		).toContainText(
			'This site does not allow file changes, so Booster cannot change its secure storage.'
		);
		const setupButton = storageCard.getByRole('button', {
			name: 'Set up default storage',
			exact: true,
		});
		await expect(setupButton).toBeDisabled();
		await expect(setupButton).toHaveAttribute('aria-disabled', 'true');

		await captureDegradedScenario(page, {
			id: 'cat4-disallow-file-mods-settings-locked',
			errors,
			phpLogOffset,
			runtime,
		});

		await navigateToBoosterSection(page, 'GitHub');
		const providerFileModsNotice = page.locator(
			'[data-ran-booster-file-mods-notice]'
		);
		await expect(providerFileModsNotice).toBeVisible();
		await expect(providerFileModsNotice).toContainText(
			'This site does not allow file changes, so Booster cannot change saved credentials.'
		);
		const providerAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat4-disallow-file-mods-provider-locked',
			media: 'default',
		});
		expect(providerAxe.violationCount).toBe(0);
		await assertNoPhpErrors(page, { logOffset: phpLogOffset, runtime });
		errors.assertClean();
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 4: WP Pusher active coexistence conflict notice', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const activePluginsSnapshot = snapshotOptions(['active_plugins'], {
			runtime,
		});
		cleanupTasks.push([
			'remove-wppusher-fixture-dir',
			() => removeWpPusherFixtureDir(runtime),
		]);
		cleanupTasks.push([
			'restore-active-plugins',
			() => restoreOptions(activePluginsSnapshot, { runtime }),
		]);
		seedWpPusherConflict(runtime);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Overview');

		const conflictNotice = page.locator(
			'[data-ran-booster-coexistence-notice]'
		);
		await expect(conflictNotice).toBeVisible();
		await expect(conflictNotice).toContainText(
			'Booster package changes and deployments are paused'
		);
		await expect(conflictNotice).toContainText(
			'WP Pusher and Booster are both active.'
		);

		await captureDegradedScenario(page, {
			id: 'cat4-wp-pusher-coexistence-conflict',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 4: invalid managed-package record & invalid Core self-update config on Troubleshooting', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		setDegradedConstants(constantsBridge, {
			RAN_BOOSTER_SELF_UPDATE_MODE: 'invalid',
		});
		seedInvalidPackageInventoryRow(runtime);
		cleanupTasks.push([
			'cleanup-invalid-inventory-row',
			() => cleanupInvalidPackageInventoryRow(runtime),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Troubleshooting');

		const inventoryPanel = page.locator(
			'#ran-booster-installation-package-inventory'
		);
		await expect(inventoryPanel).toBeVisible();
		await expect(inventoryPanel).toContainText('Incomplete');
		await expect(inventoryPanel).toContainText(
			'saved package record has invalid settings'
		);
		await expect(inventoryPanel).toContainText('Steps to fix:');

		const boosterPanel = page.locator('#ran-booster-installation-booster');
		await expect(boosterPanel).toBeVisible();
		await expect(boosterPanel).toContainText(
			'Core updates are off because this installation has an invalid Core updates configuration.'
		);

		await captureDegradedScenario(page, {
			id: 'cat4-invalid-package-inventory-troubleshooting',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 4: > 100 managed-package inventory truncation warning on Troubleshooting', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		seedOverflowPackageInventoryRows(runtime);
		cleanupTasks.push([
			'cleanup-overflow-inventory-rows',
			() => cleanupOverflowPackageInventoryRows(runtime),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Troubleshooting');

		const inventoryPanel = page.locator(
			'#ran-booster-installation-package-inventory'
		);
		await expect(inventoryPanel).toBeVisible();
		await expect(inventoryPanel).toContainText('Incomplete');
		await expect(inventoryPanel).toContainText(
			'more than 100 package records exist in a table'
		);

		await captureDegradedScenario(page, {
			id: 'cat4-overflow-package-inventory-troubleshooting',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 4: Core self-update programmatically disabled on Settings -> General', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		setDegradedConstants(constantsBridge, {
			RAN_BOOSTER_SELF_UPDATE_MODE: 'disabled',
		});

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Settings');

		const selfUpdateSwitch = page.locator(
			'#ran-booster-self-update-discovery'
		);
		await expect(selfUpdateSwitch).toBeVisible();
		await expect(selfUpdateSwitch).toBeDisabled();
		await expect(
			page.locator('#ran-booster-save-self_update_discovery')
		).toBeDisabled();
		await expect(
			page.locator('#ran-booster-general-self_update_discovery')
		).toContainText('RAN_BOOSTER_SELF_UPDATE_MODE');

		await captureDegradedScenario(page, {
			id: 'cat4-self-update-disabled-settings',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	// -------------------------------------------------------------------------
	// Category 9: Custom-role & restricted-capability states
	// -------------------------------------------------------------------------

	test('Category 9: restricted custom role gates Allow branch sources on General Settings', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		setDegradedConstants(constantsBridge, {
			WP_ENVIRONMENT_TYPE: 'production',
		});
		const restrictedUser = seedRestrictedInstallerUser(runtime);
		cleanupTasks.push([
			'cleanup-restricted-user',
			() => cleanupRestrictedInstallerUser(runtime),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsUser(
			page,
			restrictedUser.username,
			restrictedUser.password,
			runtime
		);
		await navigateToBoosterSection(page, 'Settings');

		const branchSwitch = page.getByRole('switch', {
			name: 'Allow branch sources',
		});
		await expect(branchSwitch).toBeVisible();
		await expect(branchSwitch).toBeDisabled();
		await expect(
			page.locator('#ran-booster-save-branch_sources')
		).toBeDisabled();
		await expect(
			page.locator('#ran-booster-branch-sources-unavailable')
		).toContainText(
			'Changing branch sources requires permission to update plugins and themes.'
		);

		await captureDegradedScenario(page, {
			id: 'cat9-restricted-role-general-settings',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 9: restricted custom role refuses Transporter adopt while allowing fresh install', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const priorMaxActivityId = readMaxActivityId({ runtime });
		const restrictedUser = seedRestrictedInstallerUser(runtime);
		cleanupTasks.push([
			'cleanup-restricted-user',
			() => cleanupRestrictedInstallerUser(runtime),
		]);
		const transporterFixtures =
			seedTransporterAdoptVsFreshFixtures(runtime);
		cleanupTasks.push([
			'cleanup-transporter-fixtures',
			() =>
				cleanupTransporterAdoptVsFreshFixtures(
					runtime,
					transporterFixtures
				),
		]);
		cleanupTasks.push([
			'cleanup-portability-activity',
			() =>
				cleanupActivityRows(
					priorMaxActivityId,
					'portability.package_apply',
					null,
					{ runtime }
				),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsUser(
			page,
			restrictedUser.username,
			restrictedUser.password,
			runtime
		);
		await navigateToBoosterSection(page, 'Transporter');

		const openBlueprintButton = page.getByRole('button', {
			name: /Open a Blueprint/i,
		});
		await expect(openBlueprintButton).toBeVisible();
		await openBlueprintButton.click();

		const importSection = page.getByRole('region', {
			name: 'Open a Blueprint',
		});
		await expect(importSection).toBeVisible();
		await importSection
			.getByLabel('Blueprint ZIP (required)', { exact: true })
			.setInputFiles(transporterFixtures.blueprintZipPath);
		await importSection
			.getByRole('button', { name: 'Review Blueprint', exact: true })
			.click();

		await expect(
			importSection.getByText('Blueprint reviewed.')
		).toBeVisible({ timeout: 15_000 });

		const reviewTable = importSection.getByRole('table', {
			name: 'Packages in this import review',
		});
		await expect(reviewTable).toBeVisible();

		const freshRow = reviewTable
			.getByRole('row')
			.filter({ hasText: DS_FRESH_PLUGIN.name })
			.first();
		await expect(freshRow).toContainText('Ready to install');
		await expect(
			freshRow.getByRole('checkbox', { name: 'Install package' })
		).toBeChecked();

		const adoptRow = reviewTable
			.getByRole('row')
			.filter({ hasText: DS_ADOPT_PLUGIN.name })
			.first();
		await expect(adoptRow).toContainText('Cannot connect');
		await expect(adoptRow).toContainText(
			'Connecting an existing plugin requires permission to install and update plugins on this site.'
		);
		const adoptCheckbox = adoptRow.getByRole('checkbox', {
			name: 'Connect with Booster',
		});
		await expect(adoptCheckbox).toBeDisabled();
		await expect(adoptCheckbox).not.toBeChecked();

		const applyButton = importSection.getByRole('button', {
			name: 'Apply selected changes',
			exact: true,
		});
		await expect(applyButton).toBeEnabled();
		await applyButton.click();

		const applyResults = importSection.locator(
			'[data-portability-apply-results]'
		);
		await expect(applyResults).toContainText(
			'Package installed and managed by Booster with deployment disabled. Re-enable deployment deliberately when this site is ready.',
			{ timeout: 25_000 }
		);
		await expect(
			reviewTable
				.getByRole('row')
				.filter({ hasText: DS_FRESH_PLUGIN.name })
				.first()
		).toContainText('Already managed', { timeout: 25_000 });
		await expect(
			reviewTable
				.getByRole('row')
				.filter({ hasText: DS_ADOPT_PLUGIN.name })
				.first()
		).toContainText('Cannot connect');

		await captureDegradedScenario(page, {
			id: 'cat9-restricted-role-transporter-adopt-refusal',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 9: restricted custom role gates Branch & Releases connect without update capabilities', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const slug = 'e2e-ds-cat9-unmanaged';
		seedPluginFixtures(runtime, [
			{
				slug,
				name: 'E2E DS Cat9 Unmanaged Plugin',
				managed: false,
			},
		]);
		cleanupTasks.push([
			'cleanup-cat9-unmanaged',
			() => cleanupPluginFixtures(runtime, [slug]),
		]);
		const restrictedUser = seedRestrictedInstallerUser(runtime);
		cleanupTasks.push([
			'cleanup-restricted-user',
			() => cleanupRestrictedInstallerUser(runtime),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsUser(
			page,
			restrictedUser.username,
			restrictedUser.password,
			runtime
		);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins-create`,
			{ waitUntil: 'domcontentloaded' }
		);

		await expect(
			page.locator('#ran-booster-package-create-heading')
		).toBeVisible();
		// Fresh install repository field stays available while Connect an installed plugin is withheld without update_plugins.
		await expect(
			page.locator('#ran-booster-repository-name')
		).toBeVisible();
		await expect(
			page.locator('select[name="ran_booster[connect]"]')
		).toHaveCount(0);

		await captureDegradedScenario(page, {
			id: 'cat9-restricted-role-connect-without-update-caps',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 9: restricted custom role Danger Zone delete refused without delete capabilities', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const slug = 'e2e-ds-cat9-nodelete';
		seedPluginFixtures(runtime, [
			{
				slug,
				name: 'E2E DS Cat9 NoDelete Plugin',
				managed: true,
				repoId: '920901',
			},
		]);
		cleanupTasks.push([
			'cleanup-cat9-nodelete',
			() => cleanupPluginFixtures(runtime, [slug]),
		]);
		const roleSlug = 'ran_e2e_no_delete';
		const username = 'ran_e2e_no_delete_user';
		const noDeleteUser = seedCustomRoleUser(
			runtime,
			roleSlug,
			username,
			{
				read: true,
				manage_options: true,
				update_plugins: true,
			},
			'E2E Updater Without Delete'
		);
		cleanupTasks.push([
			'cleanup-nodelete-user',
			() => cleanupCustomRoleUser(runtime, roleSlug, username),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsUser(
			page,
			noDeleteUser.username,
			noDeleteUser.password,
			runtime
		);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins&package=${encodeURIComponent(`${slug}/${slug}.php`)}`,
			{ waitUntil: 'domcontentloaded' }
		);

		const dangerZone = page.locator('#ran-booster-danger-zone');
		await expect(dangerZone).toBeVisible();
		const dangerToggle = dangerZone
			.getByRole('button', { name: 'Danger zone' })
			.first();
		if (await dangerToggle.isVisible().catch(() => false)) {
			await dangerToggle.click();
		} else {
			await dangerZone.locator('summary').click();
		}

		await expect(
			dangerZone.getByRole('button', {
				name: 'Stop managing plugin',
				exact: true,
			})
		).toBeVisible();
		await expect(
			dangerZone.getByRole('button', {
				name: 'Stop managing and delete plugin',
				exact: true,
			})
		).toHaveCount(0);
		const deleteCapabilityNotice = dangerZone.locator(
			'[data-ran-booster-delete-capability-notice]'
		);
		await expect(deleteCapabilityNotice).toBeVisible();
		await expect(deleteCapabilityNotice).toContainText(
			'Deletion unavailable'
		);
		await expect(deleteCapabilityNotice).toContainText(
			'Deleting a plugin from Booster requires permission to deactivate and delete plugins on this site.'
		);

		await captureDegradedScenario(page, {
			id: 'cat9-restricted-role-danger-zone-without-delete-caps',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 9: restricted custom role on Extensions without install or activate capabilities', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const roleSlug = 'ran_e2e_options_only';
		const username = 'ran_e2e_options_only_user';
		const optionsOnlyUser = seedCustomRoleUser(
			runtime,
			roleSlug,
			username,
			{
				read: true,
				manage_options: true,
			},
			'E2E Options Only'
		);
		cleanupTasks.push([
			'remove-migrator-ext',
			() => removeInactiveMigratorExtension(runtime),
		]);
		cleanupTasks.push([
			'cleanup-options-only-user',
			() => cleanupCustomRoleUser(runtime, roleSlug, username),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsUser(
			page,
			optionsOnlyUser.username,
			optionsOnlyUser.password,
			runtime
		);
		await navigateToBoosterSection(page, 'Extensions');

		// WP Pusher Migrator matches Core's current API versions, so views/extensions.php
		// renders exact install/activate permission notices for a manage_options-only role.
		// Bitbucket still targets an older pre-release API version and retains the
		// incompatibility notice on its card until its catalog pin catches up.
		const migratorCard = page.locator(
			'[data-extension="ran-booster-wp-pusher-migrator"]'
		);
		const bitbucketCard = page.locator(
			'[data-extension="ran-booster-bitbucket"]'
		);
		await expect(
			page.getByRole('button', { name: /^Install\b/ })
		).toHaveCount(0);
		await expect(migratorCard).toContainText(
			'You do not have permission to install plugins.'
		);
		await expect(
			bitbucketCard.getByText(/requires a different version of Booster/i)
		).toBeVisible();
		const uninstallAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat9-extensions-no-install-cap',
			media: 'default',
		});
		expect(uninstallAxe.violationCount).toBe(0);

		// Seed WP Pusher Migrator inactive on disk -> still zero Activate action,
		// disabled Inactive button, and explicit activation-permission notice.
		seedInactiveMigratorExtension(runtime);
		await page.reload({ waitUntil: 'domcontentloaded' });
		await expect(
			page.getByRole('button', { name: /^Activate\b/ })
		).toHaveCount(0);
		await expect(
			migratorCard.getByRole('button', {
				name: 'Inactive',
				exact: true,
			})
		).toBeDisabled();
		await expect(migratorCard).toContainText(
			'You do not have permission to activate this plugin.'
		);
		await expect(
			bitbucketCard.getByText(/requires a different version of Booster/i)
		).toBeVisible();

		await captureDegradedScenario(page, {
			id: 'cat9-restricted-role-extensions-without-install-caps',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 9: restricted custom role without install_plugins / install_themes capabilities', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const priorMaxActivityId = readMaxActivityId({ runtime });
		const roleSlug = 'ran_e2e_no_install';
		const username = 'ran_e2e_no_install_user';
		const noInstallUser = seedCustomRoleUser(
			runtime,
			roleSlug,
			username,
			{
				read: true,
				manage_options: true,
				update_plugins: true,
				update_themes: true,
			},
			'E2E Updater Without Install'
		);
		cleanupTasks.push([
			'cleanup-no-install-user',
			() => cleanupCustomRoleUser(runtime, roleSlug, username),
		]);
		const transporterFixtures =
			seedTransporterAdoptVsFreshFixtures(runtime);
		cleanupTasks.push([
			'cleanup-transporter-fixtures',
			() =>
				cleanupTransporterAdoptVsFreshFixtures(
					runtime,
					transporterFixtures
				),
		]);
		cleanupTasks.push([
			'cleanup-portability-activity',
			() =>
				cleanupActivityRows(
					priorMaxActivityId,
					'portability.package_apply',
					null,
					{ runtime }
				),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsUser(
			page,
			noInstallUser.username,
			noInstallUser.password,
			runtime
		);

		// 1. Install Plugin and Install Theme surfaces withhold Connect controls without install_plugins / install_themes.
		for (const [pageSlug, stateName] of [
			['ran-booster-plugins-create', 'cat9-no-install-plugins-create'],
			['ran-booster-themes-create', 'cat9-no-install-themes-create'],
		]) {
			await page.goto(
				`${runtime.baseUrl}/wp-admin/admin.php?page=${pageSlug}`,
				{ waitUntil: 'domcontentloaded' }
			);
			await expect(
				page.locator('#ran-booster-package-create-heading')
			).toBeVisible();
			await expect(
				page.locator('select[name="ran_booster[connect]"]')
			).toHaveCount(0);
			const axe = await scanBoosterAccessibility(page, {
				journey: 'DEGRADED',
				state: stateName,
				media: 'default',
			});
			expect(axe.violationCount).toBe(0);
		}

		// 2. Transporter refuses fresh plugin installation without install_plugins.
		await navigateToBoosterSection(page, 'Transporter');
		await page.getByRole('button', { name: /Open a Blueprint/i }).click();
		const importSection = page.getByRole('region', {
			name: 'Open a Blueprint',
		});
		await importSection
			.getByLabel('Blueprint ZIP (required)', { exact: true })
			.setInputFiles(transporterFixtures.blueprintZipPath);
		await importSection
			.getByRole('button', { name: 'Review Blueprint', exact: true })
			.click();
		await expect(
			importSection.getByText('Blueprint reviewed.')
		).toBeVisible({ timeout: 15_000 });

		const applyButton = importSection.getByRole('button', {
			name: 'Apply selected changes',
			exact: true,
		});
		await expect(applyButton).toBeEnabled();
		await applyButton.click();

		const applyResults = importSection.locator(
			'[data-portability-apply-results]'
		);
		await expect(applyResults).toContainText(
			'You do not have permission to apply this package type.',
			{ timeout: 25_000 }
		);

		await captureDegradedScenario(page, {
			id: 'cat9-restricted-role-no-install-caps',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});
});
