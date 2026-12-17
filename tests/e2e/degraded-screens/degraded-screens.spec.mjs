/**
 * On-demand Degraded Screens Playwright Suite — Phase 1 (Categories 2, 4, 9).
 *
 * Runs strictly on demand (`pnpm e2e:degraded-screens`) against a fresh
 * harness-owned disposable WordPress site with `RAN_E2E_AXE_MODE=enforce`.
 * Never runs in per-PR smoke CI (`pnpm test:e2e:smoke`).
 *
 * Seeds high-priority off-happy-path admin screens across:
 * - Category 2: Credential storage & secret failures
 * - Category 4: Environment & coexistence locks
 * - Category 9: Custom-role & restricted-capability states
 *
 * Asserts per screen:
 * - Zero PHP notices, warnings, or fatal errors
 * - Zero browser console or uncaught page errors
 * - Zero `axe-core` WCAG 2.2 AA violations (desktop + mobile)
 * - Zero horizontal overflow at desktop (1280x800) and mobile (390x844)
 * - Expected recovery/warning/lock controls and copy
 *
 * Generates a git-ignored browsable HTML contact sheet at
 * `build/degraded-screens/index.html` and JSON manifest at
 * `build/degraded-screens/manifest.json`.
 */

import { expect, test } from '@playwright/test';
import { getAxeMode, scanBoosterAccessibility } from '../helpers/axe.mjs';
import { VIEWPORTS } from '../helpers/geometry.mjs';
import {
	cleanupActivityRows,
	readMaxActivityId,
	restoreOptions,
	runTeardownSteps,
	snapshotOptions,
} from '../helpers/harness-state.mjs';
import {
	assertNoPhpErrors,
	assertZeroBlockedOutbound,
	capturePhpLogOffset,
	loginAsAdmin,
	navigateToBoosterSection,
	resetE2eLogs,
	trackBrowserErrors,
} from '../helpers/session.mjs';
import { isHarnessOwnedSite, readRuntimeState } from '../helpers/wp-env.mjs';
import {
	DEFAULT_CONTACT_SHEET_DIR,
	writeContactSheet,
} from './contact-sheet.mjs';
import {
	captureDegradedScenario,
	cleanupRestrictedInstallerUser,
	cleanupTransporterAdoptVsFreshFixtures,
	clearDatabaseEncryptionKey,
	DS_ADOPT_PLUGIN,
	DS_FRESH_PLUGIN,
	hasDatabaseEncryptionKey,
	installDegradedConstantsBridge,
	loginAsUser,
	removeDegradedConstantsBridge,
	removeWpPusherFixtureDir,
	seedDatabaseEncryptionKeyWithoutPath,
	seedRestrictedInstallerUser,
	seedTransporterAdoptVsFreshFixtures,
	seedWpPusherConflict,
	setDegradedConstants,
} from './fixtures.mjs';

test.describe('Degraded Screens Visual & Accessibility Suite (Phase 1)', () => {
	const recordedScenarios = [];
	let constantsBridge = null;
	let cleanupTasks = [];

	test.beforeAll(() => {
		const runtime = readRuntimeState();
		if (isHarnessOwnedSite(runtime)) {
			constantsBridge = installDegradedConstantsBridge(runtime);
		}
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
			if (recordedScenarios.length > 0) {
				writeContactSheet(recordedScenarios, {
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

	test('Category 2: storage_key_present_without_path recovery, invalid-phrase client-side validation, and zero Adopt button', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'Degraded-screens seeding requires a fresh harness-owned self-bootstrapped site.'
		);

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
			storageCard.getByRole('button', { name: 'Adopt existing storage' })
		).toHaveCount(0);

		const confirmationInput = storageCard.locator(
			'#ran-booster-reset-confirmation'
		);
		await expect(confirmationInput).toBeVisible();
		await expect(confirmationInput).toHaveAttribute(
			'data-ran-booster-reset-confirmation',
			'RESET DATABASE KEY'
		);

		const recorded = await captureDegradedScenario(page, {
			id: 'cat2-storage-key-without-path',
			errors,
			phpLogOffset,
			runtime,
		});

		// Exercise client-side invalid-confirmation validation (ran-booster-settings.js prevents submission on mismatch) without deleting the key.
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
		recordedScenarios.push(recorded);
	});

	test('Category 2: storage_key_present_without_path with DISALLOW_FILE_MODS disabled fallback', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'Degraded-screens seeding requires a fresh harness-owned self-bootstrapped site.'
		);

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
			storageCard.getByRole('button', { name: 'Adopt existing storage' })
		).toHaveCount(0);

		const recorded = await captureDegradedScenario(page, {
			id: 'cat2-storage-key-without-path-file-mods-disabled',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
		recordedScenarios.push(recorded);
	});

	test('Category 2: missing storage setup_available with expanded manual setup instructions', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'Degraded-screens seeding requires a fresh harness-owned self-bootstrapped site.'
		);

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

		const recorded = await captureDegradedScenario(page, {
			id: 'cat2-storage-missing-manual-setup',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
		recordedScenarios.push(recorded);
	});

	test('Category 2: non-HTTPS admin warning on Provider credentials', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'Degraded-screens seeding requires a fresh harness-owned self-bootstrapped site.'
		);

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

		const recorded = await captureDegradedScenario(page, {
			id: 'cat2-provider-non-https-warning',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
		recordedScenarios.push(recorded);
	});

	test('Category 2: Troubleshooting unified Secure storage & database worst-case attention state', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'Degraded-screens seeding requires a fresh harness-owned self-bootstrapped site.'
		);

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
		// Worst-case rollup auto-expands the panel so both subsections are immediately visible.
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

		const recorded = await captureDegradedScenario(page, {
			id: 'cat2-troubleshooting-storage-attention',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
		recordedScenarios.push(recorded);
	});

	test('Category 4: DISALLOW_FILE_MODS locked Settings and Provider surfaces', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'Degraded-screens seeding requires a fresh harness-owned self-bootstrapped site.'
		);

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

		const recorded = await captureDegradedScenario(page, {
			id: 'cat4-disallow-file-mods-settings-locked',
			errors,
			phpLogOffset,
			runtime,
		});

		// Also verify Provider credentials shows the read-only file-mods notice cleanly.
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
		recordedScenarios.push(recorded);
	});

	test('Category 4: WP Pusher active coexistence conflict notice', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'Degraded-screens seeding requires a fresh harness-owned self-bootstrapped site.'
		);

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

		const recorded = await captureDegradedScenario(page, {
			id: 'cat4-wp-pusher-coexistence-conflict',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
		recordedScenarios.push(recorded);
	});

	test('Category 9: restricted custom role gates Allow branch sources on General Settings', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'Degraded-screens seeding requires a fresh harness-owned self-bootstrapped site.'
		);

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

		const recorded = await captureDegradedScenario(page, {
			id: 'cat9-restricted-role-general-settings',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
		recordedScenarios.push(recorded);
	});

	test('Category 9: restricted custom role refuses Transporter adopt while allowing fresh install', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'Degraded-screens seeding requires a fresh harness-owned self-bootstrapped site.'
		);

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

		// Fresh plugin is classified Ready to install and checked by default.
		const freshRow = reviewTable
			.getByRole('row')
			.filter({ hasText: DS_FRESH_PLUGIN.name })
			.first();
		await expect(freshRow).toContainText('Ready to install');
		await expect(
			freshRow.getByRole('checkbox', { name: 'Install package' })
		).toBeChecked();

		// Pre-installed unmanaged plugin is classified Available to adopt; select it explicitly to prove refusal on apply.
		const adoptRow = reviewTable
			.getByRole('row')
			.filter({ hasText: DS_ADOPT_PLUGIN.name })
			.first();
		await expect(adoptRow).toContainText('Available to adopt');
		const adoptCheckbox = adoptRow.getByRole('checkbox', {
			name: 'Adopt with Booster',
		});
		await expect(adoptCheckbox).not.toBeChecked();
		await adoptCheckbox.check();
		await expect(adoptCheckbox).toBeChecked();

		const applyButton = importSection.getByRole('button', {
			name: 'Apply selected changes',
			exact: true,
		});
		await expect(applyButton).toBeEnabled();
		await applyButton.click();

		// Fresh install succeeds under install_plugins alone (transitions to Already managed);
		// adopt is refused without update_plugins (#2042) and stays Available to adopt.
		const applyResults = importSection.locator(
			'[data-portability-apply-results]'
		);
		await expect(applyResults).toContainText(
			'Package installed and managed by Booster with deployment disabled. Re-enable deployment deliberately when this site is ready.',
			{ timeout: 25_000 }
		);
		await expect(applyResults).toContainText(
			'You do not have permission to apply this package type.',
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
		).toContainText('Available to adopt');

		const recorded = await captureDegradedScenario(page, {
			id: 'cat9-restricted-role-transporter-adopt-refusal',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
		recordedScenarios.push(recorded);
	});
});
