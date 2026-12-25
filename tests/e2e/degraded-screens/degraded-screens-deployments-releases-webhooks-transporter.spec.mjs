/**
 * On-demand Degraded Screens Playwright Suite — Categories 5, 6, 7, and 8.
 *
 * Covers:
 * - Category 5: Deployments, package safety & working copies
 * - Category 6: Releases & Switch-to-Releases failures
 * - Category 7: Webhooks & delivery failures
 * - Category 8: Transporter & Migrator edge states
 */

import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { getAxeMode, scanBoosterAccessibility } from '../helpers/axe.mjs';
import {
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
	installDegradedConstantsBridge,
	removeDegradedConstantsBridge,
	removeWpPusherFixtureDir,
	requireHarnessOwnedSite,
	restoreStubManifest,
	seedWpPusherConflict,
	setDegradedConstants,
	snapshotStubManifest,
} from './fixtures.mjs';
import {
	cleanupDeploymentAttempts,
	cleanupPluginFixtures,
	createBlueprintFixture,
	createCorruptBlueprintFile,
	createFixturePluginZip,
	installTemporaryMuPlugin,
	provisionStorageAndSecrets,
	removeTemporaryMuPlugin,
	seedDeploymentAttempt,
	seedPluginFixtures,
	seedWebhookUpsertProvenance,
	seedWordPressOrgUpdateTransient,
	writeDegradedStubManifest,
} from './phase2-fixtures.mjs';

test.describe('Degraded Screens Suite — Categories 5, 6, 7, and 8', () => {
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
	// Category 5: Deployments, package safety & working copies
	// -------------------------------------------------------------------------

	test('Category 5: stalled deployment worker (> 30 min) reconcile UI in Activity detail', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const slug = 'e2e-ds-stalled-plugin';
		const repo = `e2e-fixtures/${slug}`;
		const repoId = '921501';
		seedPluginFixtures(runtime, [
			{
				slug,
				name: 'E2E DS Stalled Worker Plugin',
				managed: true,
				repo,
				repoId,
				policy: 'automatic',
			},
		]);
		const attempt = seedDeploymentAttempt(runtime, {
			slug,
			repo,
			repoId,
			state: 'running',
			ageSeconds: 45 * 60,
			mutationStarted: true,
			finished: false,
		});
		cleanupTasks.push([
			'cleanup-stalled-attempt',
			() => cleanupDeploymentAttempts(runtime, [attempt.correlationId]),
		]);
		cleanupTasks.push([
			'cleanup-stalled-plugin',
			() => cleanupPluginFixtures(runtime, [slug]),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity&attempt=${attempt.id}&reference=${encodeURIComponent(attempt.correlationId)}`,
			{ waitUntil: 'domcontentloaded' }
		);

		await expect(
			page.getByRole('heading', {
				name: 'Deployment activity details',
				level: 3,
			})
		).toBeVisible();
		await expect(
			page.getByLabel(
				'I have confirmed that the deployment worker has stopped.'
			)
		).toBeVisible();
		await expect(
			page.getByRole('button', {
				name: 'Reconcile stopped worker',
				exact: true,
			})
		).toBeVisible();

		await captureDegradedScenario(page, {
			id: 'cat5-stalled-worker-reconcile-activity',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 5: held Needs attention push with Before you retry warning & Allow retry form', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const slug = 'e2e-ds-held-plugin';
		const repo = `e2e-fixtures/${slug}`;
		const repoId = '921502';
		seedPluginFixtures(runtime, [
			{
				slug,
				name: 'E2E DS Held Push Plugin',
				managed: true,
				repo,
				repoId,
				policy: 'automatic',
			},
		]);
		const attempt = seedDeploymentAttempt(runtime, {
			slug,
			repo,
			repoId,
			state: 'needs_attention',
			outcomeCode: 'restoration_uncertain',
			ageSeconds: 180,
			mutationStarted: true,
			finished: true,
		});
		cleanupTasks.push([
			'cleanup-held-attempt',
			() => cleanupDeploymentAttempts(runtime, [attempt.correlationId]),
		]);
		cleanupTasks.push([
			'cleanup-held-plugin',
			() => cleanupPluginFixtures(runtime, [slug]),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity&attempt=${attempt.id}&reference=${encodeURIComponent(attempt.correlationId)}`,
			{ waitUntil: 'domcontentloaded' }
		);

		await expect(
			page.getByRole('heading', { name: 'Before you retry', level: 4 })
		).toBeVisible();
		await expect(
			page.getByRole('link', { name: 'recovery steps', exact: true })
		).toBeVisible();
		await expect(
			page.getByLabel(
				"I have checked the package's current state and want to allow another deployment."
			)
		).toBeVisible();

		await captureDegradedScenario(page, {
			id: 'cat5-held-needs-attention-and-failed-detail',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 5: local .git working copy blocked Reinstall & Danger Zone delete refusal', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const slug = 'e2e-ds-working-copy';
		seedPluginFixtures(runtime, [
			{
				slug,
				name: 'E2E DS Working Copy Plugin',
				managed: true,
				gitDir: true,
				repoId: '921503',
				policy: 'manual',
			},
		]);
		cleanupTasks.push([
			'cleanup-wc-plugin',
			() => cleanupPluginFixtures(runtime, [slug]),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Plugins');

		const row = page
			.locator('.ran-booster-package-row--primary')
			.filter({ hasText: 'E2E DS Working Copy Plugin' })
			.first();
		await expect(row).toBeVisible();
		await expect(row).toContainText('Working copy');
		const listAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat5-working-copy-index',
			media: 'default',
		});
		expect(listAxe.violationCount).toBe(0);

		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins&package=${encodeURIComponent(`${slug}/${slug}.php`)}`,
			{ waitUntil: 'domcontentloaded' }
		);

		const reinstallButton = page.locator(
			'[data-ran-booster-settings-reinstall]'
		);
		await expect(reinstallButton).toBeVisible();
		await expect(reinstallButton).toBeDisabled();
		await expect(reinstallButton).toHaveAttribute(
			'data-ran-booster-working-copy',
			'1'
		);
		await expect(reinstallButton).toHaveAttribute(
			'data-ran-booster-reinstall-capable',
			'0'
		);

		const dangerZone = page.locator('#ran-booster-danger-zone');
		const dangerToggle = dangerZone
			.getByRole('button', { name: 'Danger zone' })
			.first();
		if (await dangerToggle.isVisible().catch(() => false)) {
			await dangerToggle.click();
		} else {
			await dangerZone.locator('summary').click();
		}

		const wcNotice = page.locator(
			'[data-ran-booster-working-copy-delete-notice]'
		);
		await expect(wcNotice).toBeVisible();
		await expect(wcNotice).toContainText(
			'Deletion unavailable for working copies'
		);
		await expect(
			dangerZone.getByRole('button', {
				name: 'Stop managing and delete plugin',
			})
		).toHaveCount(0);
		await expect(
			dangerZone.getByRole('button', {
				name: 'Stop managing plugin',
				exact: true,
			})
		).toBeVisible();

		await captureDegradedScenario(page, {
			id: 'cat5-working-copy-danger-zone-and-reinstall-blocked',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 5: paused Branch sources notice & Core status resilience with malformed add-on filter', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		setDegradedConstants(constantsBridge, {
			WP_ENVIRONMENT_TYPE: 'production',
		});
		const muFilename = 'e2e-ds-malformed-badge.php';
		installTemporaryMuPlugin(
			runtime,
			muFilename,
			`add_filter( 'ran_booster_admin_package_management_rows', static function ( $rows ) { if ( is_array( $rows ) ) { foreach ( $rows as &$row ) { if ( is_array( $row ) ) { $row['badges'] = array( array( 'label' => array( 'malformed' ), 'tone' => 12345 ) ); } } } return $rows; }, 99 );`
		);
		cleanupTasks.push([
			'remove-malformed-badge-mu',
			() => removeTemporaryMuPlugin(runtime, muFilename),
		]);

		const slug = 'e2e-ds-paused-branch';
		const repo = `e2e-fixtures/${slug}`;
		const repoId = '921504';
		seedPluginFixtures(runtime, [
			{
				slug,
				name: 'E2E DS Paused Branch Plugin',
				managed: true,
				repo,
				repoId,
				policy: 'automatic',
			},
		]);
		const attempt = seedDeploymentAttempt(runtime, {
			slug,
			repo,
			repoId,
			state: 'failed',
			outcomeCode: 'archive_download_failed',
			ageSeconds: 120,
			mutationStarted: false,
			finished: true,
		});
		cleanupTasks.push([
			'cleanup-paused-attempt',
			() => cleanupDeploymentAttempts(runtime, [attempt.correlationId]),
		]);
		cleanupTasks.push([
			'cleanup-paused-plugin',
			() => cleanupPluginFixtures(runtime, [slug]),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Plugins');

		const pausedRow = page
			.locator('.ran-booster-package-row--primary')
			.filter({ hasText: 'E2E DS Paused Branch Plugin' })
			.first();
		await expect(pausedRow).toBeVisible();
		await expect(pausedRow).toContainText('Paused');

		await captureDegradedScenario(page, {
			id: 'cat5-paused-branch-sources-and-malformed-addon-badge',
			errors,
			phpLogOffset,
			runtime,
		});

		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins&package=${encodeURIComponent(`${slug}/${slug}.php`)}`,
			{ waitUntil: 'domcontentloaded' }
		);
		await expect(
			page.getByText(
				/Changes here are saved and apply only when re-enabled/i
			)
		).toBeVisible();
		const editAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat5-paused-branch-edit',
			media: 'default',
		});
		expect(editAxe.violationCount).toBe(0);

		// Also open the seeded failed deployment attempt detail view in Activity and verify clean failure diagnostics + Axe.
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity&attempt=${encodeURIComponent(String(attempt.id))}&reference=${encodeURIComponent(attempt.correlationId)}`,
			{ waitUntil: 'domcontentloaded' }
		);
		await expect(
			page.getByText(/Failed|archive_download_failed/i).first()
		).toBeVisible();
		const failedDetailAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat5-failed-attempt-detail',
			media: 'default',
		});
		expect(failedDetailAxe.violationCount).toBe(0);

		// Clear production pause while keeping the malformed add-on row filter active and verify
		// Core's failure status badge survives on the Managed Plugins list row.
		setDegradedConstants(constantsBridge, {});
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins`,
			{ waitUntil: 'domcontentloaded' }
		);
		const failedRow = page
			.locator('.ran-booster-package-row--primary')
			.filter({ hasText: 'E2E DS Paused Branch Plugin' })
			.first();
		await expect(failedRow).toBeVisible();
		await expect(failedRow).toHaveAttribute('data-attempt-state', 'failed');
		await expect(failedRow).toContainText(/Update failed|Failed/i);
		const failedRowAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat5-failed-list-row-malformed-addon',
			media: 'default',
		});
		expect(failedRowAxe.violationCount).toBe(0);
		await assertNoPhpErrors(page, { logOffset: phpLogOffset, runtime });
		errors.assertClean();
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 5: working-copy Connect guard (.git) on Install New Plugin', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const stubBackup = snapshotStubManifest(runtime);
		const rootSlug = 'e2e-ds-monorepo-root';
		const wcSlug = 'e2e-ds-unmanaged-wc';
		const monoRepo = 'e2e-fixtures/e2e-ds-monorepo';
		const monoRepoId = '921505';
		const subZip = createFixturePluginZip(runtime, {
			zipFilename: 'e2e-ds-monorepo-main.zip',
			slug: 'e2e-ds-monorepo-addon',
			name: 'E2E DS Monorepo Subfolder Addon',
			rootDir: 'e2e-ds-monorepo-main/packages/addon',
			entryPath:
				'e2e-ds-monorepo-main/packages/addon/e2e-ds-monorepo-addon.php',
			updateUri: `https://github.com/${monoRepo}`,
		});
		cleanupTasks.push([
			'remove-monorepo-zip',
			() => fs.rmSync(subZip.zipPath, { force: true }),
		]);
		cleanupTasks.push([
			'restore-stub',
			() => restoreStubManifest(runtime, stubBackup),
		]);
		seedPluginFixtures(runtime, [
			{
				slug: rootSlug,
				name: 'E2E DS Monorepo Root',
				managed: true,
				repo: monoRepo,
				repoId: monoRepoId,
			},
			{
				slug: wcSlug,
				name: 'E2E DS Unmanaged Working Copy',
				managed: false,
				gitDir: true,
				repo: `e2e-fixtures/${wcSlug}`,
			},
		]);
		cleanupTasks.push([
			'cleanup-monorepo-fixtures',
			() => cleanupPluginFixtures(runtime, [rootSlug, wcSlug]),
		]);

		writeDegradedStubManifest(runtime, {
			[monoRepo]: {
				id: Number(monoRepoId),
				name: 'e2e-ds-monorepo',
				full_name: monoRepo,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/${monoRepo}`,
				owner: { login: 'e2e-fixtures' },
				branches: {
					main: {
						sha: 'c'.repeat(40),
						zip_path: subZip.zipPath,
						directories: ['packages/addon'],
					},
				},
				releases: [],
			},
		});

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins-create&connect=${encodeURIComponent(`${wcSlug}/${wcSlug}.php`)}`,
			{ waitUntil: 'domcontentloaded' }
		);

		await expect(
			page.locator('#ran-booster-package-create-heading')
		).toBeVisible();
		await expect(
			page.getByText('This plugin is a working copy (.git).')
		).toBeVisible();

		await captureDegradedScenario(page, {
			id: 'cat5-subfolder-install-and-working-copy-connect',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 5: subfolder install lookup when repository root is already managed', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const stubBackup = snapshotStubManifest(runtime);
		const rootSlug = 'e2e-ds-sublook-root';
		const monoRepo = 'e2e-fixtures/e2e-ds-sublook-mono';
		const monoRepoId = '921515';
		const subZip = createFixturePluginZip(runtime, {
			zipFilename: 'e2e-ds-sublook-mono-main.zip',
			slug: 'e2e-ds-sublook-addon',
			name: 'E2E DS Sublook Addon',
			rootDir: 'e2e-ds-sublook-mono-main/packages/addon',
			entryPath:
				'e2e-ds-sublook-mono-main/packages/addon/e2e-ds-sublook-addon.php',
			updateUri: `https://github.com/${monoRepo}`,
		});
		cleanupTasks.push([
			'remove-sublook-zip',
			() => fs.rmSync(subZip.zipPath, { force: true }),
		]);
		cleanupTasks.push([
			'restore-stub',
			() => restoreStubManifest(runtime, stubBackup),
		]);
		seedPluginFixtures(runtime, [
			{
				slug: rootSlug,
				name: 'E2E DS Sublook Root Plugin',
				managed: true,
				repo: monoRepo,
				repoId: monoRepoId,
			},
		]);
		cleanupTasks.push([
			'cleanup-sublook-root',
			() => cleanupPluginFixtures(runtime, [rootSlug]),
		]);

		writeDegradedStubManifest(runtime, {
			[monoRepo]: {
				id: Number(monoRepoId),
				name: 'e2e-ds-sublook-mono',
				full_name: monoRepo,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/${monoRepo}`,
				owner: { login: 'e2e-fixtures' },
				branches: {
					main: {
						sha: 'c'.repeat(40),
						zip_path: subZip.zipPath,
						directories: ['packages/addon'],
					},
				},
				releases: [],
			},
		});

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins-create`,
			{ waitUntil: 'domcontentloaded' }
		);

		await page.locator('#ran-booster-repository-name').fill(monoRepo);
		await page.locator('button[name="ran_booster[lookup]"]').click();

		const lookupStatus = page.locator(
			'#ran-booster-repository-lookup-status'
		);
		await expect(lookupStatus).toContainText(
			'Already managed by Booster.',
			{
				timeout: 15_000,
			}
		);
		await expect(
			page.locator('[data-ran-booster-managed-match-link]')
		).toBeVisible();
		const subfolderLink = lookupStatus.locator(
			'[data-ran-booster-managed-match-subfolder]'
		);
		await expect(subfolderLink).toBeVisible();

		await captureDegradedScenario(page, {
			id: 'cat5-subfolder-install-root-already-managed',
			errors,
			phpLogOffset,
			runtime,
		});

		// Clicking the subfolder helper link opens Advanced and re-looking up a valid subdirectory unlocks install.
		await page.setViewportSize(VIEWPORTS.desktop);
		await subfolderLink.click();
		const subdirInput = page.locator(
			'#ran-booster-repository-subdirectory'
		);
		await expect(subdirInput).toBeVisible();
		await subdirInput.fill('packages/addon');
		await page.locator('button[name="ran_booster[lookup]"]').click();
		await expect(
			page.locator('[data-ran-booster-install-submit="primary"]')
		).toBeVisible({ timeout: 15_000 });
		await expect(
			page.locator('[data-ran-booster-install-submit="primary"]')
		).toBeEnabled();
		const unlockedAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat5-subfolder-install-unlocked',
			media: 'default',
		});
		expect(unlockedAxe.violationCount).toBe(0);
		await assertNoPhpErrors(page, { logOffset: phpLogOffset, runtime });
		errors.assertClean();
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 5: WordPress.org Branch-only connect warning (#2331/#2337)', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const slug = 'e2e-ds-wporg-connect';
		const transientBackup = wpEval(
			`echo base64_encode( serialize( get_site_transient( 'update_plugins' ) ) );`,
			{},
			{ runtime }
		);
		cleanupTasks.push([
			'restore-update-plugins-transient',
			() =>
				wpEval(
					`$raw = base64_decode( (string) getenv( 'E2E_DS_TR' ), true ); $val = false === $raw ? false : unserialize( $raw ); if ( false === $val ) { delete_site_transient( 'update_plugins' ); } else { set_site_transient( 'update_plugins', $val ); }`,
					{ E2E_DS_TR: transientBackup },
					{ runtime }
				),
		]);
		seedPluginFixtures(runtime, [
			{
				slug,
				name: 'E2E DS WordPress.org Plugin',
				version: '1.0.0',
				updateUri: '',
				managed: false,
			},
		]);
		cleanupTasks.push([
			'cleanup-wporg-plugin',
			() => cleanupPluginFixtures(runtime, [slug]),
		]);
		seedWordPressOrgUpdateTransient(runtime, slug, '1.0.0');

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins-create`,
			{ waitUntil: 'domcontentloaded' }
		);

		const connectSelect = page.locator(
			'select[name="ran_booster[connect]"]'
		);
		await expect(connectSelect).toBeVisible();
		await connectSelect.selectOption(`${slug}/${slug}.php`);

		const wporgNotice = page.locator(
			'[data-ran-booster-connect-wordpress-org-notice]'
		);
		await expect(wporgNotice).toBeVisible();
		await expect(wporgNotice).toContainText(
			'Connect this plugin on Branch. Releases can’t connect a WordPress.org plugin.'
		);
		await expect(wporgNotice).toContainText(
			'WordPress.org updates pause while Booster manages it.'
		);

		await captureDegradedScenario(page, {
			id: 'cat5-wordpress-org-branch-only-connect-warning',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	// -------------------------------------------------------------------------
	// Category 6: Releases & Switch-to-Releases failures
	// -------------------------------------------------------------------------

	test('Category 6: installed preview release notice & excluded pre-release track status', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const stubBackup = snapshotStubManifest(runtime);
		const slug = 'e2e-ds-rel-nonimm';
		const repo = `e2e-fixtures/${slug}`;
		const repoId = '921601';

		const v2StableZip = createFixturePluginZip(runtime, {
			zipFilename: `${slug}-2.1.0.zip`,
			slug,
			name: 'E2E DS Non-Immutable Release',
			version: '2.1.0',
			updateUri: `https://github.com/${repo}`,
		});
		const v2BetaZip = createFixturePluginZip(runtime, {
			zipFilename: `${slug}-2.0.0-beta.1.zip`,
			slug,
			name: 'E2E DS Non-Immutable Release',
			version: '2.0.0-beta.1',
			updateUri: `https://github.com/${repo}`,
		});
		cleanupTasks.push([
			'remove-rel-zips',
			() => {
				fs.rmSync(v2StableZip.zipPath, { force: true });
				fs.rmSync(v2BetaZip.zipPath, { force: true });
			},
		]);
		cleanupTasks.push([
			'restore-stub',
			() => restoreStubManifest(runtime, stubBackup),
		]);
		seedPluginFixtures(runtime, [
			{
				slug,
				name: 'E2E DS Non-Immutable Release',
				version: '2.0.0-beta.1',
				managed: true,
				source: 'release_asset',
				channel: 'stable',
				policy: 'automatic',
				repo,
				repoId,
			},
		]);
		cleanupTasks.push([
			'cleanup-rel-plugin',
			() => cleanupPluginFixtures(runtime, [slug]),
		]);

		writeDegradedStubManifest(runtime, {
			[repo]: {
				id: Number(repoId),
				name: slug,
				full_name: repo,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/${repo}`,
				owner: { login: 'e2e-fixtures' },
				branches: {
					main: { sha: 'd'.repeat(40), zip_path: v2BetaZip.zipPath },
				},
				releases: [
					{
						id: 603,
						tag_name: 'v2.1.0',
						commit_sha: 'a'.repeat(40),
						draft: false,
						prerelease: false,
						immutable: false,
						published_at: '2026-12-05T00:00:00Z',
						html_url: `https://github.com/${repo}/releases/tag/v2.1.0`,
						assets: [
							{
								id: 6203,
								name: path.basename(v2StableZip.zipPath),
								size: v2StableZip.size,
								state: 'uploaded',
								digest: `sha256:${v2StableZip.sha256}`,
								browser_download_url: `https://api.github.com/repos/${repo}/releases/assets/6203`,
								file_path: v2StableZip.zipPath,
							},
						],
					},
					{
						id: 602,
						tag_name: 'v2.0.0-beta.1',
						commit_sha: 'e'.repeat(40),
						draft: false,
						prerelease: true,
						immutable: false,
						published_at: '2026-12-01T00:00:00Z',
						html_url: `https://github.com/${repo}/releases/tag/v2.0.0-beta.1`,
						assets: [
							{
								id: 6202,
								name: path.basename(v2BetaZip.zipPath),
								size: v2BetaZip.size,
								state: 'uploaded',
								digest: `sha256:${v2BetaZip.sha256}`,
								browser_download_url: `https://api.github.com/repos/${repo}/releases/assets/6202`,
								file_path: v2BetaZip.zipPath,
							},
						],
					},
				],
			},
		});

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins&package=${encodeURIComponent(`${slug}/${slug}.php`)}`,
			{ waitUntil: 'domcontentloaded' }
		);

		// Edit settings automatically loads Releases on the saved Stable track and renders
		// both the installed-preview waiting notice and the excluded pre-release listing summary.
		await expect(
			page.getByText(
				'v2.0.0-beta.1 is a preview. It stays installed until a Stable release newer than it is published.'
			)
		).toBeVisible({ timeout: 15_000 });
		await expect(
			page.getByText(
				'v2.0.0-beta.1: Pre-releases are excluded from the selected track.'
			)
		).toBeVisible({ timeout: 15_000 });

		await captureDegradedScenario(page, {
			id: 'cat6-non-immutable-release-and-rollback-dialog',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 6: invalid release ZIP diagnostic card on Switch to releases', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const stubBackup = snapshotStubManifest(runtime);
		const slug = 'e2e-ds-bad-relzip';
		const repo = `e2e-fixtures/${slug}`;
		const repoId = '921602';

		// Release ZIP has wrong Update URI / missing plugin header so Switch-to-Releases preflight rejects it.
		const badZip = createFixturePluginZip(runtime, {
			zipFilename: `${slug}-bad-2.0.0.zip`,
			rawEntryPath: `${slug}/readme.txt`,
			rawEntryContent: 'Not a valid plugin archive (no main PHP header).',
		});
		cleanupTasks.push([
			'remove-bad-relzip',
			() => fs.rmSync(badZip.zipPath, { force: true }),
		]);
		cleanupTasks.push([
			'restore-stub',
			() => restoreStubManifest(runtime, stubBackup),
		]);
		seedPluginFixtures(runtime, [
			{
				slug,
				name: 'E2E DS Bad Release ZIP Plugin',
				version: '1.0.0',
				managed: true,
				source: 'branch',
				policy: 'manual',
				repo,
				repoId,
			},
		]);
		cleanupTasks.push([
			'cleanup-bad-relzip-plugin',
			() => cleanupPluginFixtures(runtime, [slug]),
		]);

		writeDegradedStubManifest(runtime, {
			[repo]: {
				id: Number(repoId),
				name: slug,
				full_name: repo,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/${repo}`,
				owner: { login: 'e2e-fixtures' },
				branches: {
					main: { sha: '1'.repeat(40), zip_path: badZip.zipPath },
				},
				releases: [
					{
						id: 611,
						tag_name: 'v2.0.0',
						commit_sha: '2'.repeat(40),
						draft: false,
						prerelease: false,
						immutable: true,
						published_at: '2026-12-01T00:00:00Z',
						html_url: `https://github.com/${repo}/releases/tag/v2.0.0`,
						assets: [
							{
								id: 6211,
								name: path.basename(badZip.zipPath),
								size: badZip.size,
								state: 'uploaded',
								digest: `sha256:${badZip.sha256}`,
								browser_download_url: `https://api.github.com/repos/${repo}/releases/assets/6211`,
								file_path: badZip.zipPath,
							},
						],
					},
				],
			},
		});

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins&package=${encodeURIComponent(`${slug}/${slug}.php`)}`,
			{ waitUntil: 'domcontentloaded' }
		);

		const switchToggle = page
			.getByRole('button', { name: /Switch to releases/i })
			.or(page.locator('summary', { hasText: 'Switch to releases' }))
			.first();
		await expect(switchToggle).toBeVisible();
		await switchToggle.click();

		const checkReleasesButton = page.getByRole('button', {
			name: /^(Check|Recheck)$/,
		});
		await expect(checkReleasesButton).toBeVisible();
		await checkReleasesButton.click();

		await expect(
			page
				.getByText(
					/does not have|header|Update URI|could not|invalid|No eligible|compatible/i
				)
				.first()
		).toBeVisible({ timeout: 20_000 });

		// Verify expanded Switch-to-Releases failure state passes Axe and
		// zero-overflow checks cleanly on desktop (1280x800), mobile (390x844),
		// and 320px reflow, with #ran-booster-release-channel-ui meeting WCAG
		// 2.2 AA SC 2.5.8 target size (>= 24x24 CSS px) on narrow viewports.
		await assertNoHorizontalOverflow(
			page,
			'cat6-invalid-release-zip-switch (desktop)'
		);
		const desktopSwitchAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat6-invalid-release-zip-switch-desktop',
			media: 'default',
		});
		expect(desktopSwitchAxe.violationCount).toBe(0);

		const releaseChannelSwitch = page.locator(
			'#ran-booster-release-channel-ui'
		);
		await expect(releaseChannelSwitch).toBeVisible();

		await page.setViewportSize(VIEWPORTS.mobile);
		await page.evaluate(() => window.scrollTo(0, 0));
		await releaseChannelSwitch.scrollIntoViewIfNeeded();
		await waitForPaintSettle(page);
		await assertNoHorizontalOverflow(
			page,
			'cat6-invalid-release-zip-switch (mobile)'
		);
		await assertMinimumTargetSize(
			releaseChannelSwitch,
			'#ran-booster-release-channel-ui (mobile)'
		);
		const mobileSwitchAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat6-invalid-release-zip-switch-mobile',
			media: 'default',
		});
		expect(mobileSwitchAxe.violationCount).toBe(0);

		await page.setViewportSize({
			width: 320,
			height: VIEWPORTS.mobile.height,
		});
		await page.evaluate(() => window.scrollTo(0, 0));
		await releaseChannelSwitch.scrollIntoViewIfNeeded();
		await waitForPaintSettle(page);
		await assertNoHorizontalOverflow(
			page,
			'cat6-invalid-release-zip-switch (320px)'
		);
		await assertMinimumTargetSize(
			releaseChannelSwitch,
			'#ran-booster-release-channel-ui (320px)'
		);
		const compactSwitchAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat6-invalid-release-zip-switch-320px',
			media: 'default',
		});
		expect(compactSwitchAxe.violationCount).toBe(0);

		await page.setViewportSize(VIEWPORTS.desktop);
		await waitForPaintSettle(page);

		// Clean up the branch plugin first so the release_asset plugin has exclusive repository ownership.
		cleanupPluginFixtures(runtime, [slug]);

		const relSlug = 'e2e-ds-bad-relzip-managed';
		seedPluginFixtures(runtime, [
			{
				slug: relSlug,
				name: 'E2E DS Bad Release ZIP Managed',
				version: '1.0.0',
				managed: true,
				source: 'release_asset',
				channel: 'stable',
				policy: 'manual',
				repo,
				repoId,
			},
		]);
		cleanupTasks.push([
			'cleanup-bad-relzip-managed-plugin',
			() => cleanupPluginFixtures(runtime, [relSlug]),
		]);

		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins&package=${encodeURIComponent(`${relSlug}/${relSlug}.php`)}`,
			{ waitUntil: 'domcontentloaded' }
		);
		const readinessButton = page
			.getByRole('button', { name: /Release readiness/i })
			.first();
		await expect(readinessButton).toBeVisible();
		await readinessButton.click();

		const reviewButton = page.getByRole('button', {
			name: 'Review 2.0.0',
			exact: true,
		});
		await expect(reviewButton).toBeVisible();
		await reviewButton.click();
		const reviewDialog = page.getByRole('dialog', {
			name: /Review 2\.0\.0/i,
		});
		await expect(reviewDialog).toBeVisible({ timeout: 20_000 });
		await expect(
			reviewDialog
				.getByText(
					/does not have|header|Update URI|could not|invalid|failed/i
				)
				.first()
		).toBeVisible({ timeout: 20_000 });

		await captureDegradedScenario(page, {
			id: 'cat6-invalid-release-zip-and-switch-failure',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 6: branch-to-releases retained webhook cleanup prompt', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const storageSnapshot = prepareCleanHarnessStorage(
			runtime,
			'ds-cat6-whc'
		);
		const slug = 'e2e-ds-rel-whclean';
		const repo = `e2e-fixtures/${slug}`;
		const repoId = '921603';
		cleanupTasks.push([
			'cleanup-rel-whclean-plugin',
			() => cleanupPluginFixtures(runtime, [slug]),
		]);
		cleanupTasks.push([
			'restore-storage',
			() => restoreHarnessStorage(storageSnapshot),
		]);

		seedPluginFixtures(runtime, [
			{
				slug,
				name: 'E2E DS Release Webhook Cleanup Plugin',
				managed: true,
				source: 'release_asset',
				channel: 'stable',
				policy: 'manual',
				repo,
				repoId,
			},
		]);
		provisionStorageAndSecrets(runtime, {
			credentials: [
				{
					label: 'E2E Cat6 Cleanup Cred',
					kind: 'fine-grained',
					owner: 'e2e-fixtures',
				},
			],
			webhooks: [
				{
					label: 'E2E Retained Branch Hook Secret',
					scope: 'repository',
					target: repo,
					authorityId: repoId,
					origin: 'assisted',
				},
			],
		});

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=${encodeURIComponent(repoId)}`,
			{ waitUntil: 'domcontentloaded' }
		);

		await expect(page.getByText(repo).first()).toBeVisible();
		await expect(
			page.locator('[data-ran-booster-repository-webhook-cleanup-notice]')
		).toBeVisible();

		await captureDegradedScenario(page, {
			id: 'cat6-branch-to-releases-webhook-cleanup',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 6: non-immutable release warning on Automatic updates', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const stubBackup = snapshotStubManifest(runtime);
		const slug = 'e2e-ds-nonimm-create';
		const repo = `e2e-fixtures/${slug}`;
		const repoId = '921611';
		const relZip = createFixturePluginZip(runtime, {
			zipFilename: `${slug}-1.2.0.zip`,
			slug,
			name: 'E2E DS Non-Immutable Create',
			version: '1.2.0',
			updateUri: `https://github.com/${repo}`,
		});
		cleanupTasks.push([
			'remove-nonimm-create-zip',
			() => fs.rmSync(relZip.zipPath, { force: true }),
		]);
		cleanupTasks.push([
			'restore-stub',
			() => restoreStubManifest(runtime, stubBackup),
		]);

		writeDegradedStubManifest(runtime, {
			[repo]: {
				id: Number(repoId),
				name: slug,
				full_name: repo,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/${repo}`,
				owner: { login: 'e2e-fixtures' },
				branches: {
					main: { sha: '6'.repeat(40), zip_path: relZip.zipPath },
				},
				releases: [
					{
						id: 631,
						tag_name: 'v1.2.0',
						commit_sha: '6'.repeat(40),
						draft: false,
						prerelease: false,
						immutable: false,
						published_at: '2026-12-05T00:00:00Z',
						html_url: `https://github.com/${repo}/releases/tag/v1.2.0`,
						assets: [
							{
								id: 6301,
								name: path.basename(relZip.zipPath),
								size: relZip.size,
								state: 'uploaded',
								digest: `sha256:${relZip.sha256}`,
								browser_download_url: `https://api.github.com/repos/${repo}/releases/assets/6301`,
								file_path: relZip.zipPath,
							},
						],
					},
				],
			},
		});

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins-create`,
			{ waitUntil: 'domcontentloaded' }
		);

		await page.locator('#ran-booster-repository-name').fill(repo);
		await page.locator('button[name="ran_booster[lookup]"]').click();
		await expect(
			page.locator('#ran-booster-repository-lookup-status')
		).toContainText('Repository found.', { timeout: 15_000 });

		// Select Releases update source and Automatic policy to trigger the non-immutable warning.
		await page.getByRole('button', { name: 'Releases' }).click();
		await expect(
			page.locator('[data-ran-booster-install-summary]')
		).toContainText('v1.2.0', { timeout: 15_000 });
		await page
			.locator('#ran-booster-deployment-policy')
			.selectOption('automatic');

		const warning = page.locator(
			'[data-ran-booster-create-release-not-immutable-warning]'
		);
		await expect(warning).toBeVisible({ timeout: 15_000 });
		await expect(warning).toContainText(/Automatic won't install/i);
		await expect(
			warning.locator(
				'[data-ran-booster-create-release-not-immutable-action]'
			)
		).toBeVisible();

		await captureDegradedScenario(page, {
			id: 'cat6-non-immutable-release-warning',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 6: Go-back rollback confirmation dialog for older release', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const stubBackup = snapshotStubManifest(runtime);
		const slug = 'e2e-ds-goback-rel';
		const repo = `e2e-fixtures/${slug}`;
		const repoId = '921612';

		const olderStableZip = createFixturePluginZip(runtime, {
			zipFilename: `${slug}-1.9.0.zip`,
			slug,
			name: 'E2E DS Go-Back Release',
			version: '1.9.0',
			updateUri: `https://github.com/${repo}`,
		});
		const previewZip = createFixturePluginZip(runtime, {
			zipFilename: `${slug}-2.0.0-beta.1.zip`,
			slug,
			name: 'E2E DS Go-Back Release',
			version: '2.0.0-beta.1',
			updateUri: `https://github.com/${repo}`,
		});
		cleanupTasks.push([
			'remove-goback-zips',
			() => {
				fs.rmSync(olderStableZip.zipPath, { force: true });
				fs.rmSync(previewZip.zipPath, { force: true });
			},
		]);
		cleanupTasks.push([
			'restore-stub',
			() => restoreStubManifest(runtime, stubBackup),
		]);
		seedPluginFixtures(runtime, [
			{
				slug,
				name: 'E2E DS Go-Back Release',
				version: '2.0.0-beta.1',
				managed: true,
				source: 'release_asset',
				channel: 'stable',
				policy: 'manual',
				repo,
				repoId,
			},
		]);
		cleanupTasks.push([
			'cleanup-goback-plugin',
			() => cleanupPluginFixtures(runtime, [slug]),
		]);

		writeDegradedStubManifest(runtime, {
			[repo]: {
				id: Number(repoId),
				name: slug,
				full_name: repo,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/${repo}`,
				owner: { login: 'e2e-fixtures' },
				branches: {
					main: { sha: '7'.repeat(40), zip_path: previewZip.zipPath },
				},
				releases: [
					{
						id: 642,
						tag_name: 'v2.0.0-beta.1',
						commit_sha: '8'.repeat(40),
						draft: false,
						prerelease: true,
						immutable: true,
						published_at: '2026-12-05T00:00:00Z',
						html_url: `https://github.com/${repo}/releases/tag/v2.0.0-beta.1`,
						assets: [
							{
								id: 6402,
								name: path.basename(previewZip.zipPath),
								size: previewZip.size,
								state: 'uploaded',
								digest: `sha256:${previewZip.sha256}`,
								browser_download_url: `https://api.github.com/repos/${repo}/releases/assets/6402`,
								file_path: previewZip.zipPath,
							},
						],
					},
					{
						id: 641,
						tag_name: 'v1.9.0',
						commit_sha: '9'.repeat(40),
						draft: false,
						prerelease: false,
						immutable: true,
						published_at: '2026-11-20T00:00:00Z',
						html_url: `https://github.com/${repo}/releases/tag/v1.9.0`,
						assets: [
							{
								id: 6401,
								name: path.basename(olderStableZip.zipPath),
								size: olderStableZip.size,
								state: 'uploaded',
								digest: `sha256:${olderStableZip.sha256}`,
								browser_download_url: `https://api.github.com/repos/${repo}/releases/assets/6401`,
								file_path: olderStableZip.zipPath,
							},
						],
					},
				],
			},
		});

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins&package=${encodeURIComponent(`${slug}/${slug}.php`)}`,
			{ waitUntil: 'domcontentloaded' }
		);

		await expect(
			page.locator('[data-ran-booster-release-track-go-back]')
		).toContainText('To go back sooner, choose v1.9.0 below.', {
			timeout: 15_000,
		});

		const reviewButton = page.getByRole('button', {
			name: 'Review 1.9.0',
			exact: true,
		});
		await expect(reviewButton).toBeVisible({ timeout: 15_000 });
		await reviewButton.click();

		const rollbackDialog = page.getByRole('dialog', {
			name: /Downgrade to 1\.9\.0\?/i,
		});
		await expect(rollbackDialog).toBeVisible({ timeout: 20_000 });
		await expect(rollbackDialog).toContainText(
			'Installing the older release replaces the package files. Database changes will remain. Have a recent database backup ready.'
		);
		await expect(
			rollbackDialog.getByLabel(
				"I understand the database won't be rolled back."
			)
		).toBeVisible();

		await captureDegradedScenario(page, {
			id: 'cat6-goback-rollback-confirmation-dialog',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 6: Switch-to-Releases cooldown / kept check notice', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const stubBackup = snapshotStubManifest(runtime);
		const switchOptions = snapshotOptions(
			['ran_booster_switch_to_releases_check'],
			{ runtime }
		);
		const slug = 'e2e-ds-switch-cool';
		const repo = `e2e-fixtures/${slug}`;
		const repoId = '921613';
		const validZip = createFixturePluginZip(runtime, {
			zipFilename: `${slug}-2.0.0.zip`,
			slug,
			name: 'E2E DS Switch Cooldown Plugin',
			version: '2.0.0',
			updateUri: `https://github.com/${repo}`,
		});
		cleanupTasks.push([
			'remove-switch-cool-zip',
			() => fs.rmSync(validZip.zipPath, { force: true }),
		]);
		cleanupTasks.push([
			'restore-switch-options',
			() => restoreOptions(switchOptions, { runtime }),
		]);
		cleanupTasks.push([
			'restore-stub',
			() => restoreStubManifest(runtime, stubBackup),
		]);
		seedPluginFixtures(runtime, [
			{
				slug,
				name: 'E2E DS Switch Cooldown Plugin',
				version: '1.0.0',
				managed: true,
				source: 'branch',
				policy: 'manual',
				repo,
				repoId,
			},
		]);
		cleanupTasks.push([
			'cleanup-switch-cool-plugin',
			() => cleanupPluginFixtures(runtime, [slug]),
		]);

		writeDegradedStubManifest(runtime, {
			[repo]: {
				id: Number(repoId),
				name: slug,
				full_name: repo,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/${repo}`,
				owner: { login: 'e2e-fixtures' },
				branches: {
					main: { sha: '5'.repeat(40), zip_path: validZip.zipPath },
				},
				releases: [
					{
						id: 651,
						tag_name: 'v2.0.0',
						commit_sha: '5'.repeat(40),
						draft: false,
						prerelease: false,
						immutable: true,
						published_at: '2026-12-05T00:00:00Z',
						html_url: `https://github.com/${repo}/releases/tag/v2.0.0`,
						assets: [
							{
								id: 6501,
								name: path.basename(validZip.zipPath),
								size: validZip.size,
								state: 'uploaded',
								digest: `sha256:${validZip.sha256}`,
								browser_download_url: `https://api.github.com/repos/${repo}/releases/assets/6501`,
								file_path: validZip.zipPath,
							},
						],
					},
				],
			},
		});

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins&package=${encodeURIComponent(`${slug}/${slug}.php`)}`,
			{ waitUntil: 'domcontentloaded' }
		);

		const switchToggle = page
			.getByRole('button', { name: /Switch to releases/i })
			.or(page.locator('summary', { hasText: 'Switch to releases' }))
			.first();
		await expect(switchToggle).toBeVisible();
		await switchToggle.click();

		// First check populates the kept switch-to-releases record (if not already auto-checked on open);
		// immediate Recheck hits cooldown_active.
		const checkOrRecheck = page.getByRole('button', {
			name: /^(Check|Recheck)$/,
		});
		await expect(checkOrRecheck).toBeVisible({ timeout: 20_000 });
		if ((await checkOrRecheck.textContent())?.trim() === 'Check') {
			await checkOrRecheck.click();
		}
		const recheckButton = page.getByRole('button', {
			name: 'Recheck',
			exact: true,
		});
		await expect(recheckButton).toBeVisible({ timeout: 20_000 });
		await recheckButton.click();

		const checkNotice = page.locator(
			'[data-ran-booster-switch-check-notice]'
		);
		await expect(checkNotice).toBeVisible({ timeout: 15_000 });
		await expect(checkNotice).toContainText(
			'Checked just now. Showing the last check result.'
		);

		await captureDegradedScenario(page, {
			id: 'cat6-stale-switch-to-releases-check',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	// -------------------------------------------------------------------------
	// Category 7: Webhooks & delivery failures
	// -------------------------------------------------------------------------

	test('Category 7: plain-HTTP webhook URL warning & missing/unverified webhook secret', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const slug = 'e2e-ds-wh-http';
		const repo = `e2e-fixtures/${slug}`;
		const repoId = '921701';
		seedPluginFixtures(runtime, [
			{
				slug,
				name: 'E2E DS Webhook HTTP Plugin',
				managed: true,
				source: 'branch',
				policy: 'automatic',
				repo,
				repoId,
			},
		]);
		cleanupTasks.push([
			'cleanup-wh-http-plugin',
			() => cleanupPluginFixtures(runtime, [slug]),
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);

		// 1. Check plain-HTTP webhook endpoint warning on GitHub -> Webhook secrets.
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets`,
			{ waitUntil: 'domcontentloaded' }
		);
		const httpWebhookNotice = page.locator(
			'[data-ran-booster-webhook-http-endpoint-notice]'
		);
		await expect(httpWebhookNotice).toBeVisible();
		await expect(httpWebhookNotice).toContainText(
			'webhook endpoint URL uses plain HTTP'
		);
		const secretsAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat7-webhook-http-signing-secrets',
			media: 'default',
		});
		expect(secretsAxe.violationCount).toBe(0);

		// 2. Capture Repository detail with missing webhook secret and plain-HTTP callback warning.
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=${encodeURIComponent(repoId)}`,
			{ waitUntil: 'domcontentloaded' }
		);
		await expect(page.getByText(repo).first()).toBeVisible();

		await captureDegradedScenario(page, {
			id: 'cat7-webhook-http-warning-and-missing-secret',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 7: DISALLOW_FILE_MODS webhook secrets management refusal', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const slug = 'e2e-ds-wh-filemods';
		const repo = `e2e-fixtures/${slug}`;
		const repoId = '921702';
		seedPluginFixtures(runtime, [
			{
				slug,
				name: 'E2E DS Webhook File Mods Plugin',
				managed: true,
				source: 'branch',
				policy: 'automatic',
				repo,
				repoId,
			},
		]);
		cleanupTasks.push([
			'cleanup-wh-filemods-plugin',
			() => cleanupPluginFixtures(runtime, [slug]),
		]);
		setDegradedConstants(constantsBridge, { DISALLOW_FILE_MODS: true });

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets`,
			{ waitUntil: 'domcontentloaded' }
		);

		const fileModsNotice = page.locator(
			'[data-ran-booster-file-mods-notice]'
		);
		await expect(fileModsNotice).toBeVisible();
		await expect(fileModsNotice).toContainText(
			'This site does not allow file changes'
		);
		await expect(
			page.getByRole('link', { name: 'Add webhook secret' })
		).toHaveCount(0);

		await captureDegradedScenario(page, {
			id: 'cat7-webhook-disallow-file-mods-refusal',
			errors,
			phpLogOffset,
			runtime,
		});

		// Verify GitHub provider tab and repository detail also render cleanly under
		// DISALLOW_FILE_MODS when a managed package belongs to the provider (#2074).
		await page.setViewportSize(VIEWPORTS.desktop);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh`,
			{ waitUntil: 'domcontentloaded' }
		);
		const repoRecord = page
			.locator('[data-ran-booster-provider-repository]')
			.filter({ hasText: repo })
			.first();
		await expect(repoRecord).toBeVisible();
		await expect(repoRecord).toContainText(
			'E2E DS Webhook File Mods Plugin'
		);
		await expect(
			repoRecord.locator('.ran-booster-repository-record__packages a')
		).toHaveCount(0);
		await expect(page.locator('#wpbody-content a[href=""]')).toHaveCount(0);
		const providerTabAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat7-webhook-disallow-file-mods-provider-tab',
			media: 'default',
		});
		expect(providerTabAxe.violationCount).toBe(0);

		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=${encodeURIComponent(repoId)}`,
			{ waitUntil: 'domcontentloaded' }
		);
		await expect(page.getByText(repo).first()).toBeVisible();
		await expect(
			page.locator('strong.ran-booster-repository-detail__package-name', {
				hasText: 'E2E DS Webhook File Mods Plugin',
			})
		).toBeVisible();
		await expect(
			page.locator('a.ran-booster-repository-detail__package-name')
		).toHaveCount(0);
		await expect(
			page.locator('a.ran-booster-repository-detail__updates-link')
		).toHaveCount(0);
		await expect(page.locator('#wpbody-content a[href=""]')).toHaveCount(0);
		const repoDetailAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat7-webhook-disallow-file-mods-repository-detail',
			media: 'default',
		});
		expect(repoDetailAxe.violationCount).toBe(0);

		await assertNoPhpErrors(page, { logOffset: phpLogOffset, runtime });
		errors.assertClean();
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 7: mismatched remote webhook drift warning (SSL verification off / wrong events)', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const stubBackup = snapshotStubManifest(runtime);
		const optionSnapshots = snapshotOptions(
			['ran_e2e_webhook_public_origin'],
			{ runtime }
		);
		const storageSnapshot = prepareCleanHarnessStorage(
			runtime,
			'ds-cat7-drift'
		);
		const slug = 'e2e-ds-wh-drift';
		const repo = `e2e-fixtures/${slug}`;
		const repoId = '921703';
		const publicOrigin = 'https://webhook-ds.example.com';
		const callbackUrl = `${publicOrigin}/wp-json/ran-booster/v1/webhooks/gh`;

		cleanupTasks.push([
			'restore-stub',
			() => restoreStubManifest(runtime, stubBackup),
		]);
		cleanupTasks.push([
			'restore-wh-origin-option',
			() => restoreOptions(optionSnapshots, { runtime }),
		]);
		cleanupTasks.push([
			'cleanup-wh-drift-plugin',
			() => cleanupPluginFixtures(runtime, [slug]),
		]);
		cleanupTasks.push([
			'restore-storage',
			() => restoreHarnessStorage(storageSnapshot),
		]);

		wpEval(
			`update_option( 'ran_e2e_webhook_public_origin', (string) getenv( 'E2E_DS_WH_ORIGIN' ), false );`,
			{ E2E_DS_WH_ORIGIN: publicOrigin },
			{ runtime }
		);
		seedPluginFixtures(runtime, [
			{
				slug,
				name: 'E2E DS Webhook Drift Plugin',
				managed: true,
				source: 'branch',
				policy: 'automatic',
				repo,
				repoId,
			},
		]);
		const seeded = provisionStorageAndSecrets(runtime, {
			credentials: [
				{
					label: 'E2E Webhook Admin Cred',
					kind: 'fine-grained',
					owner: 'e2e-fixtures',
				},
			],
			webhooks: [
				{
					label: 'E2E Drift Webhook Secret',
					scope: 'repository',
					target: repo,
					authorityId: repoId,
					origin: 'manual',
				},
			],
		});

		writeDegradedStubManifest(runtime, {
			[repo]: {
				id: Number(repoId),
				name: slug,
				full_name: repo,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/${repo}`,
				owner: { login: 'e2e-fixtures' },
				branches: { main: { sha: '9'.repeat(40) } },
				releases: [],
				// Remote hook matches callback URL verbatim, but has SSL verification OFF and wrong events.
				hooks: [
					{
						id: 7001,
						name: 'web',
						active: true,
						events: ['issues'],
						config: {
							url: callbackUrl,
							content_type: 'form',
							insecure_ssl: '1',
						},
					},
				],
			},
		});

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=${encodeURIComponent(repoId)}`,
			{ waitUntil: 'domcontentloaded' }
		);

		const credSelect = page.locator(
			'#repository-webhook-management-saved-credential'
		);
		await expect(credSelect).toBeVisible();
		await credSelect.selectOption(seeded.credentialIds[0]);

		const webhookSecretSelect = page.getByLabel('Webhook secret', {
			exact: true,
		});
		if (await webhookSecretSelect.isVisible().catch(() => false)) {
			await webhookSecretSelect.selectOption(seeded.webhookIds[0]);
		}

		const validateButton = page.getByRole('button', {
			name: 'Validate',
			exact: true,
		});
		await expect(validateButton).toBeEnabled();
		await validateButton.click();

		const webhookForm = page.locator('#repository-webhook-management-form');
		await expect(
			webhookForm.getByText(
				'The webhook settings on GitHub do not match this site. Run Set up to update them.'
			)
		).toBeVisible({ timeout: 15_000 });
		await expect(
			webhookForm.getByText('Skipped because the settings did not match.')
		).toBeVisible();

		await captureDegradedScenario(page, {
			id: 'cat7-webhook-mismatched-remote-and-setup-failure',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	// Provision shared plugin, public-origin option, clean storage, credential,
	// and optional Booster-created webhook secret fixtures for Category 7 error tests.
	function provisionWebhookErrorScenario(
		runtime,
		{ slug, repoId, storageTag, pluginName, credentialLabel, webhooks = [] }
	) {
		const repo = `e2e-fixtures/${slug}`;
		const stubBackup = snapshotStubManifest(runtime);
		const optionSnapshots = snapshotOptions(
			[
				'ran_e2e_webhook_public_origin',
				'ran_booster_assisted_hooks_installations',
			],
			{ runtime }
		);
		const storageSnapshot = prepareCleanHarnessStorage(runtime, storageTag);

		cleanupTasks.push([
			'restore-stub',
			() => restoreStubManifest(runtime, stubBackup),
		]);
		cleanupTasks.push([
			'restore-wh-options',
			() => restoreOptions(optionSnapshots, { runtime }),
		]);
		cleanupTasks.push([
			`cleanup-${slug}`,
			() => cleanupPluginFixtures(runtime, [slug]),
		]);
		cleanupTasks.push([
			'restore-storage',
			() => restoreHarnessStorage(storageSnapshot),
		]);

		wpEval(
			`update_option( 'ran_e2e_webhook_public_origin', (string) getenv( 'E2E_DS_WH_ORIGIN' ), false );`,
			{ E2E_DS_WH_ORIGIN: 'https://webhook-ds.example.com' },
			{ runtime }
		);
		seedPluginFixtures(runtime, [
			{
				slug,
				name: pluginName,
				managed: true,
				source: 'branch',
				policy: 'automatic',
				repo,
				repoId,
			},
		]);
		const seeded = provisionStorageAndSecrets(runtime, {
			credentials: [
				{
					label: credentialLabel,
					kind: 'fine-grained',
					owner: 'e2e-fixtures',
				},
			],
			webhooks,
		});

		const writeHookErrorManifest = (status, message, branchSha = '8') => {
			writeDegradedStubManifest(runtime, {
				[repo]: {
					id: Number(repoId),
					name: slug,
					full_name: repo,
					private: false,
					default_branch: 'main',
					html_url: `https://github.com/${repo}`,
					owner: { login: 'e2e-fixtures' },
					branches: { main: { sha: branchSha.repeat(40) } },
					releases: [],
					hooks: [],
					hooks_errors: {
						POST: { status, message },
					},
				},
			});
		};

		return { repo, seeded, writeHookErrorManifest };
	}

	test('Category 7: provider webhook setup failure notice (HTTP 403 denied)', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const slug = 'e2e-ds-wh-403';
		const repoId = '921704';
		const { seeded, writeHookErrorManifest } =
			provisionWebhookErrorScenario(runtime, {
				slug,
				repoId,
				storageTag: 'ds-cat7-403',
				pluginName: 'E2E DS Webhook 403 Plugin',
				credentialLabel: 'E2E Webhook 403 Cred',
			});
		writeHookErrorManifest(
			403,
			'Resource not accessible by personal access token'
		);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=${encodeURIComponent(repoId)}`,
			{ waitUntil: 'domcontentloaded' }
		);

		await page
			.locator('#repository-webhook-management-saved-credential')
			.selectOption(seeded.credentialIds[0]);
		const webhookSecretSelect = page.locator(
			'#repository-webhook-management-webhook-profile'
		);
		if (await webhookSecretSelect.isVisible().catch(() => false)) {
			await webhookSecretSelect.selectOption('create_repository_secret');
		}
		await page.getByRole('button', { name: 'Set up', exact: true }).click();

		const webhookForm = page.locator('#repository-webhook-management-form');
		await expect(webhookForm).toContainText(
			'This fine-grained token needs the Webhooks permission (read and write) on this repository.',
			{ timeout: 15_000 }
		);
		const filteredExpectedHttpErrors = filterExpectedHttpConsoleErrors(
			errors,
			'422',
			'wp-admin\\/admin-post\\.php\\?action=ran_booster_repository_webhook_management_operation'
		);

		await captureDegradedScenario(page, {
			id: 'cat7-webhook-setup-failure-http-403',
			errors,
			phpLogOffset,
			runtime,
			filteredExpectedHttpErrors,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 7: in-place Booster-created webhook secret replacement rollback & uncertain failure (#1814)', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const slug = 'e2e-ds-wh-1814';
		const repoId = '921705';
		const { seeded, writeHookErrorManifest } =
			provisionWebhookErrorScenario(runtime, {
				slug,
				repoId,
				storageTag: 'ds-cat7-1814',
				pluginName: 'E2E DS Webhook Replace Plugin',
				credentialLabel: 'E2E Webhook Replace Cred',
				webhooks: [
					{
						label: 'E2E Booster Created Secret',
						scope: 'repository',
						target: `e2e-fixtures/${slug}`,
						authorityId: repoId,
						origin: 'assisted',
					},
				],
			});
		seedWebhookUpsertProvenance(runtime, repoId, seeded.webhookIds[0], 1);

		// 1. Definite HTTP 403 fails cleanly and rolls back the in-place replaced Booster-created secret.
		writeHookErrorManifest(403, 'Forbidden', '7');

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=${encodeURIComponent(repoId)}`,
			{ waitUntil: 'domcontentloaded' }
		);

		const submitSetup = async () => {
			await page
				.locator('#repository-webhook-management-saved-credential')
				.selectOption(seeded.credentialIds[0]);
			await page
				.locator('#repository-webhook-management-webhook-profile')
				.selectOption('create_repository_secret');
			await page
				.getByRole('button', { name: 'Set up', exact: true })
				.click();
		};

		await submitSetup();
		const webhookForm = page.locator('#repository-webhook-management-form');
		await expect(webhookForm).toContainText(
			'This fine-grained token needs the Webhooks permission (read and write) on this repository.',
			{ timeout: 15_000 }
		);

		// 2. Uncertain HTTP 502 surfaces the ambiguous outcome notice without rolling back the new secret.
		writeHookErrorManifest(502, 'Bad Gateway', '7');
		await submitSetup();

		await expect(webhookForm).toContainText(
			/could not confirm|outcome|502|server error|Validate/i,
			{ timeout: 15_000 }
		);
		const filteredExpectedHttpErrors = filterExpectedHttpConsoleErrors(
			errors,
			'422|502',
			'wp-admin\\/admin-post\\.php\\?action=ran_booster_repository_webhook_management_operation'
		);

		await captureDegradedScenario(page, {
			id: 'cat7-webhook-secret-replacement-ambiguous',
			errors,
			phpLogOffset,
			runtime,
			filteredExpectedHttpErrors,
		});
		assertZeroBlockedOutbound(runtime);
	});

	// -------------------------------------------------------------------------
	// Category 8: Transporter & Migrator edge states
	// -------------------------------------------------------------------------

	test('Category 8: Transporter wrong passphrase & corrupt Blueprint archive errors', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const sealed = createBlueprintFixture(runtime, {
			filename: 'e2e-ds-cat8-sealed.zip',
			sealed: true,
			packages: [
				{
					identifier: 'e2e-ds-sealed-pkg/e2e-ds-sealed-pkg.php',
					displayName: 'E2E DS Sealed Package',
					repo: 'e2e-fixtures/e2e-ds-sealed-pkg',
					repoId: '921801',
				},
			],
		});
		const corruptPath = createCorruptBlueprintFile(
			runtime,
			'e2e-ds-cat8-corrupt.zip'
		);
		cleanupTasks.push([
			'remove-cat8-blueprints',
			() => {
				fs.rmSync(sealed.zipPath, { force: true });
				fs.rmSync(corruptPath, { force: true });
			},
		]);

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Transporter');

		await page.getByRole('button', { name: /Open a Blueprint/i }).click();
		const importSection = page.getByRole('region', {
			name: 'Open a Blueprint',
		});
		await expect(importSection).toBeVisible();

		// 1. Corrupt non-ZIP archive triggers HTTP 400 + clear archive error & keeps Apply disabled.
		await importSection
			.getByLabel('Blueprint ZIP (required)', { exact: true })
			.setInputFiles(corruptPath);
		await Promise.all([
			page.waitForResponse(
				(res) =>
					res.url().includes('admin-ajax.php') && res.status() === 400
			),
			importSection
				.getByRole('button', { name: 'Review Blueprint', exact: true })
				.click(),
		]);
		await expect(
			importSection
				.getByText(/Booster could not read this Blueprint/i)
				.first()
		).toBeVisible({ timeout: 15_000 });
		await expect(
			importSection.getByRole('button', {
				name: 'Apply selected changes',
			})
		).toBeDisabled();
		const corruptAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat8-corrupt-blueprint-error',
			media: 'default',
		});
		expect(corruptAxe.violationCount).toBe(0);

		// 2. Sealed Blueprint with wrong runtime-generated passphrase triggers HTTP 400 decryption error & keeps Apply disabled.
		await importSection
			.getByLabel('Blueprint ZIP (required)', { exact: true })
			.setInputFiles(sealed.zipPath);
		const passwordInput = importSection
			.locator('input[type="password"], input[name*="pass"]')
			.first();
		await fillSecretInput(passwordInput, sealed.wrongPassphrase);
		await Promise.all([
			page.waitForResponse(
				(res) =>
					res.url().includes('admin-ajax.php') && res.status() === 400
			),
			importSection
				.getByRole('button', { name: 'Review Blueprint', exact: true })
				.click(),
		]);
		await expect(
			importSection
				.getByText(
					/Booster could not read this Blueprint|password|decrypt/i
				)
				.first()
		).toBeVisible({ timeout: 15_000 });
		await expect(
			importSection.getByRole('button', {
				name: 'Apply selected changes',
			})
		).toBeDisabled();
		// Allow HTMX error console logging from the just-completed 400 response to flush before filtering.
		await page.waitForTimeout(250);

		// Negative Blueprint uploads intentionally return HTTP 400 from admin-ajax.php;
		// assert zero page errors and zero unexpected console errors beyond those 400 responses.
		const filteredExpectedHttpErrors = filterExpectedHttpConsoleErrors(
			errors,
			'400',
			'wp-admin\\/admin-ajax\\.php'
		);

		await captureDegradedScenario(page, {
			id: 'cat8-transporter-wrong-password-and-corrupt-archive',
			errors,
			phpLogOffset,
			runtime,
			filteredExpectedHttpErrors,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 8: Transporter conflict, malformed, self-update blocked & Adopt mismatch review rows', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const stubBackup = snapshotStubManifest(runtime);
		const conflictSlug = 'e2e-ds-t-conflict';
		const malformedSlug = 'e2e-ds-t-malformed';
		const adoptMismatchSlug = 'e2e-ds-t-mismatch';
		const sourceConflictRootSlug = 'e2e-ds-t-srcconflict';
		const sourceConflictSubSlug = 'e2e-ds-t-srcconflict-sub';

		seedPluginFixtures(runtime, [
			// 1. Existing Releases-managed plugin vs Blueprint Branch -> management_conflict
			{
				slug: conflictSlug,
				name: 'E2E DS Conflict Plugin',
				managed: true,
				source: 'release_asset',
				channel: 'stable',
				repo: `e2e-fixtures/${conflictSlug}`,
				repoId: '921811',
			},
			// 2. Malformed existing management row -> malformed_management
			{
				slug: malformedSlug,
				name: 'E2E DS Malformed Management Plugin',
				managed: true,
				source: 'release_asset',
				rawReleaseConfiguration: '{broken-json',
				repo: `e2e-fixtures/${malformedSlug}`,
				repoId: '921812',
			},
			// 3. Unmanaged installed plugin with DIFFERENT local Name & Update URI -> unticked Adopt with mismatch warning
			{
				slug: adoptMismatchSlug,
				name: 'Locally Renamed Different Plugin',
				updateUri: 'https://github.com/other-org/different-repo',
				managed: false,
			},
			// 4. Existing Releases-managed plugin on shared repo -> repository_source_conflict for Blueprint Branch package on same repo
			{
				slug: sourceConflictRootSlug,
				name: 'E2E DS Source Conflict Owner',
				managed: true,
				source: 'release_asset',
				channel: 'stable',
				repo: 'e2e-fixtures/e2e-ds-shared-repo',
				repoId: '921814',
			},
		]);

		// Force malformed_management by setting invalid release_configuration JSON directly.
		wpEval(
			`
			global $wpdb;
			$wpdb->update(
				ran_booster_table_name(),
				array( 'release_configuration' => '{broken-json' ),
				array( 'package' => 'e2e-ds-t-malformed/e2e-ds-t-malformed.php' )
			);
			`,
			{},
			{ runtime }
		);

		const blueprint = createBlueprintFixture(runtime, {
			filename: 'e2e-ds-cat8-edge-rows.zip',
			packages: [
				{
					identifier: `${conflictSlug}/${conflictSlug}.php`,
					displayName: 'E2E DS Conflict Plugin',
					repo: `e2e-fixtures/${conflictSlug}`,
					repoId: '921811',
					branch: 'main',
				},
				{
					identifier: `${malformedSlug}/${malformedSlug}.php`,
					displayName: 'E2E DS Malformed Management Plugin',
					repo: `e2e-fixtures/${malformedSlug}`,
					repoId: '921812',
					branch: 'main',
				},
				{
					identifier: `${adoptMismatchSlug}/${adoptMismatchSlug}.php`,
					displayName: 'Blueprint Expected Plugin Name',
					repo: `e2e-fixtures/${adoptMismatchSlug}`,
					repoId: '921813',
					branch: 'main',
				},
				{
					identifier: `${sourceConflictSubSlug}/${sourceConflictSubSlug}.php`,
					displayName: 'E2E DS Repo Source Conflict Package',
					repo: 'e2e-fixtures/e2e-ds-shared-repo',
					repoId: '921814',
					branch: 'main',
				},
				{
					identifier: 'ran-booster/ran-booster.php',
					displayName: 'RAN Booster Self Update Blocked',
					repo: 'RocketsAreNostalgic/ran-booster',
					repoId: '921815',
					branch: 'main',
				},
			],
		});

		cleanupTasks.push([
			'remove-edge-blueprint',
			() => fs.rmSync(blueprint.zipPath, { force: true }),
		]);
		cleanupTasks.push([
			'restore-stub',
			() => restoreStubManifest(runtime, stubBackup),
		]);
		cleanupTasks.push([
			'cleanup-edge-plugins',
			() =>
				cleanupPluginFixtures(runtime, [
					conflictSlug,
					malformedSlug,
					adoptMismatchSlug,
					sourceConflictRootSlug,
				]),
		]);

		const dummyZip = createFixturePluginZip(runtime, {
			zipFilename: 'e2e-ds-cat8-mismatch-main.zip',
			slug: adoptMismatchSlug,
			name: 'Blueprint Expected Plugin Name',
			updateUri: `https://github.com/e2e-fixtures/${adoptMismatchSlug}`,
		});
		cleanupTasks.push([
			'remove-mismatch-zip',
			() => fs.rmSync(dummyZip.zipPath, { force: true }),
		]);

		writeDegradedStubManifest(runtime, {
			[`e2e-fixtures/${adoptMismatchSlug}`]: {
				id: 921813,
				name: adoptMismatchSlug,
				full_name: `e2e-fixtures/${adoptMismatchSlug}`,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/e2e-fixtures/${adoptMismatchSlug}`,
				owner: { login: 'e2e-fixtures' },
				branches: {
					main: { sha: '7'.repeat(40), zip_path: dummyZip.zipPath },
				},
				releases: [],
			},
		});

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Transporter');

		await page.getByRole('button', { name: /Open a Blueprint/i }).click();
		const importSection = page.getByRole('region', {
			name: 'Open a Blueprint',
		});
		await importSection
			.getByLabel('Blueprint ZIP (required)', { exact: true })
			.setInputFiles(blueprint.zipPath);
		await importSection
			.getByRole('button', { name: 'Review Blueprint', exact: true })
			.click();

		await expect(
			importSection.getByText('Blueprint reviewed.')
		).toBeVisible({ timeout: 20_000 });

		const reviewTable = importSection.getByRole('table', {
			name: 'Packages in this import review',
		});
		await expect(reviewTable).toContainText(
			'Existing Booster management differs'
		);
		await expect(reviewTable).toContainText(
			'Booster could not safely read existing management'
		);
		await expect(reviewTable).toContainText(
			'Booster cannot manage its own plugin files.'
		);
		await expect(reviewTable).toContainText(
			'Another managed package uses this repository with an incompatible update source.'
		);
		await expect(reviewTable).toContainText(
			'Installed on this site: Locally Renamed Different Plugin'
		);
		const adoptRow = reviewTable
			.getByRole('row')
			.filter({ hasText: 'Blueprint Expected Plugin Name' })
			.first();
		await expect(
			adoptRow.getByRole('checkbox', { name: 'Connect with Booster' })
		).not.toBeChecked();

		await captureDegradedScenario(page, {
			id: 'cat8-transporter-conflict-malformed-and-adopt-mismatch-rows',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 8: Transporter partial apply failure & WP Pusher coexistence conflict row', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const stubBackup = snapshotStubManifest(runtime);
		const activePluginsSnapshot = snapshotOptions(['active_plugins'], {
			runtime,
		});
		const priorMaxActivityId = readMaxActivityId({ runtime });
		const okSlug = 'e2e-ds-t-partial-ok';
		const failSlug = 'e2e-ds-t-partial-fail';
		const okZip = createFixturePluginZip(runtime, {
			zipFilename: `${okSlug}-main.zip`,
			slug: okSlug,
			name: 'E2E DS Partial OK Plugin',
			rootDir: `${okSlug}-main`,
			updateUri: `https://github.com/e2e-fixtures/${okSlug}`,
		});

		const blueprint = createBlueprintFixture(runtime, {
			filename: 'e2e-ds-cat8-partial.zip',
			packages: [
				{
					identifier: `${okSlug}/${okSlug}.php`,
					displayName: 'E2E DS Partial OK Plugin',
					repo: `e2e-fixtures/${okSlug}`,
					repoId: '921821',
					branch: 'main',
				},
				{
					identifier: `${failSlug}/${failSlug}.php`,
					displayName: 'E2E DS Partial Fail Plugin',
					repo: `e2e-fixtures/${failSlug}`,
					repoId: '921822',
					branch: 'main',
				},
			],
		});

		cleanupTasks.push([
			'remove-wppusher-dir',
			() => removeWpPusherFixtureDir(runtime),
		]);
		cleanupTasks.push([
			'restore-active-plugins',
			() => restoreOptions(activePluginsSnapshot, { runtime }),
		]);
		cleanupTasks.push([
			'cleanup-partial-activity',
			() =>
				cleanupActivityRows(
					priorMaxActivityId,
					'portability.package_apply',
					null,
					{ runtime }
				),
		]);
		cleanupTasks.push([
			'cleanup-partial-plugins',
			() => cleanupPluginFixtures(runtime, [okSlug, failSlug]),
		]);
		cleanupTasks.push([
			'remove-partial-files',
			() => {
				fs.rmSync(okZip.zipPath, { force: true });
				fs.rmSync(blueprint.zipPath, { force: true });
			},
		]);
		cleanupTasks.push([
			'restore-stub',
			() => restoreStubManifest(runtime, stubBackup),
		]);

		// Second repo has branch metadata so review succeeds, but omits zip_path so apply zipball returns 404.
		writeDegradedStubManifest(runtime, {
			[`e2e-fixtures/${okSlug}`]: {
				id: 921821,
				name: okSlug,
				full_name: `e2e-fixtures/${okSlug}`,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/e2e-fixtures/${okSlug}`,
				owner: { login: 'e2e-fixtures' },
				branches: {
					main: { sha: '3'.repeat(40), zip_path: okZip.zipPath },
				},
				releases: [],
			},
			[`e2e-fixtures/${failSlug}`]: {
				id: 921822,
				name: failSlug,
				full_name: `e2e-fixtures/${failSlug}`,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/e2e-fixtures/${failSlug}`,
				owner: { login: 'e2e-fixtures' },
				branches: {
					main: { sha: '4'.repeat(40) },
				},
				releases: [],
			},
		});

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Transporter');

		await page.getByRole('button', { name: /Open a Blueprint/i }).click();
		const importSection = page.getByRole('region', {
			name: 'Open a Blueprint',
		});
		await importSection
			.getByLabel('Blueprint ZIP (required)', { exact: true })
			.setInputFiles(blueprint.zipPath);
		await importSection
			.getByRole('button', { name: 'Review Blueprint', exact: true })
			.click();
		await expect(
			importSection.getByText('Blueprint reviewed.')
		).toBeVisible({ timeout: 15_000 });

		await importSection
			.getByRole('button', {
				name: 'Apply selected changes',
				exact: true,
			})
			.click();

		const applyResults = importSection.locator(
			'[data-portability-apply-results]'
		);
		await expect(applyResults).toContainText(
			'Package installed and managed by Booster with deployment disabled.',
			{ timeout: 25_000 }
		);
		await expect(applyResults).toContainText('E2E DS Partial Fail Plugin', {
			timeout: 25_000,
		});

		await captureDegradedScenario(page, {
			id: 'cat8-transporter-partial-apply-failure-and-coexistence',
			errors,
			phpLogOffset,
			runtime,
		});

		// Also verify WP Pusher active produces conflicting_plugin_active blocked preview row.
		seedWpPusherConflict(runtime);
		await page.reload({ waitUntil: 'domcontentloaded' });
		await page.getByRole('button', { name: /Open a Blueprint/i }).click();
		const coexistenceSection = page.getByRole('region', {
			name: 'Open a Blueprint',
		});
		await coexistenceSection
			.getByLabel('Blueprint ZIP (required)', { exact: true })
			.setInputFiles(blueprint.zipPath);
		await coexistenceSection
			.getByRole('button', { name: 'Review Blueprint', exact: true })
			.click();
		await expect(
			coexistenceSection
				.getByText(
					/Another deployment plugin is active|WP Pusher and Booster are both active/i
				)
				.first()
		).toBeVisible({ timeout: 15_000 });
		const coexistAxe = await scanBoosterAccessibility(page, {
			journey: 'DEGRADED',
			state: 'cat8-transporter-wppusher-coexistence',
			media: 'default',
		});
		expect(coexistAxe.violationCount).toBe(0);
		await assertNoPhpErrors(page, { logOffset: phpLogOffset, runtime });
		errors.assertClean();
		assertZeroBlockedOutbound(runtime);
	});

	test('Category 8: Transporter preview time-budget exhaustion notice (#1875)', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		requireHarnessOwnedSite(runtime);

		resetE2eLogs(runtime);
		const stubBackup = snapshotStubManifest(runtime);
		const slugA = 'e2e-ds-budget-a';
		const slugB = 'e2e-ds-budget-b';
		const blueprint = createBlueprintFixture(runtime, {
			filename: 'e2e-ds-cat8-budget.zip',
			packages: [
				{
					identifier: `${slugA}/${slugA}.php`,
					displayName: 'E2E DS Budget First Plugin',
					repo: `e2e-fixtures/${slugA}`,
					repoId: '921831',
					branch: 'main',
				},
				{
					identifier: `${slugB}/${slugB}.php`,
					displayName: 'E2E DS Budget Second Plugin',
					repo: `e2e-fixtures/${slugB}`,
					repoId: '921832',
					branch: 'main',
				},
			],
		});
		cleanupTasks.push([
			'remove-budget-blueprint',
			() => fs.rmSync(blueprint.zipPath, { force: true }),
		]);
		cleanupTasks.push([
			'restore-stub',
			() => restoreStubManifest(runtime, stubBackup),
		]);

		// First repo lookup takes 8.2s so BlueprintRepositoryVerifier hits its 8.0s preview time budget before checking repo B.
		writeDegradedStubManifest(runtime, {
			[`e2e-fixtures/${slugA}`]: {
				id: 921831,
				name: slugA,
				full_name: `e2e-fixtures/${slugA}`,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/e2e-fixtures/${slugA}`,
				owner: { login: 'e2e-fixtures' },
				delay_ms: 8200,
				branches: { main: { sha: 'a'.repeat(40) } },
				releases: [],
			},
			[`e2e-fixtures/${slugB}`]: {
				id: 921832,
				name: slugB,
				full_name: `e2e-fixtures/${slugB}`,
				private: false,
				default_branch: 'main',
				html_url: `https://github.com/e2e-fixtures/${slugB}`,
				owner: { login: 'e2e-fixtures' },
				branches: { main: { sha: 'b'.repeat(40) } },
				releases: [],
			},
		});

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset(runtime);
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await navigateToBoosterSection(page, 'Transporter');

		await page.getByRole('button', { name: /Open a Blueprint/i }).click();
		const importSection = page.getByRole('region', {
			name: 'Open a Blueprint',
		});
		await importSection
			.getByLabel('Blueprint ZIP (required)', { exact: true })
			.setInputFiles(blueprint.zipPath);
		await importSection
			.getByRole('button', { name: 'Review Blueprint', exact: true })
			.click();

		await expect(
			importSection.getByText('Blueprint reviewed.')
		).toBeVisible({ timeout: 30_000 });

		const reviewTable = importSection.getByRole('table', {
			name: 'Packages in this import review',
		});
		await expect(
			reviewTable
				.getByRole('row')
				.filter({ hasText: 'E2E DS Budget First Plugin' })
				.first()
		).toContainText('Ready to install');
		const deferredRow = reviewTable
			.getByRole('row')
			.filter({ hasText: 'E2E DS Budget Second Plugin' })
			.first();
		await expect(deferredRow).toContainText('Blocked');
		await expect(deferredRow).toContainText(
			'Not checked: this preview reached its time budget. Review again before applying.'
		);
		await expect(
			importSection.locator('input[data-portability-review-start]')
		).toHaveValue('1');

		await captureDegradedScenario(page, {
			id: 'cat8-transporter-preview-budget-exhausted',
			errors,
			phpLogOffset,
			runtime,
		});
		assertZeroBlockedOutbound(runtime);
	});
});
