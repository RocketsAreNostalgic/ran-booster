/**
 * Golden Journey J10: Troubleshooting Support Workflow (#1046).
 *
 * Full-suite journey (non-smoke) plus a dedicated `@nojs` native-PRG variant.
 * Both variants mutate diagnostic runs, Activity rows, and invoke
 * `TemporaryDebugCapture`, so both are strictly gated to a fresh harness-owned
 * self-bootstrapped site (`isHarnessOwnedSite(runtime)`).
 *
 * Verifies:
 * - Human click-path navigation (WP admin sidebar -> Booster -> Troubleshooting).
 * - Semantic `<nav aria-label="Troubleshooting views"><ul><li><a aria-current="page">`
 *   navigation (explicitly asserting zero ARIA `role="tab"` / `role="tablist"`),
 *   keyboard `Tab` + `Enter` traversal across Troubleshooting views via declarative
 *   HTMX partial swaps preserving `.ran-booster-identity-header` identity (zero
 *   header FOUC) and post-swap focus retention on the active `aria-current="page"` link.
 * - Declarative HTMX Activity "Load older" append UX (zero full-page reload,
 *   row preservation, focus movement without dropping to `document.body`, scroll
 *   stability, polite status announcement, plus native `@nojs` fallback).
 * - Read-only Installation inspection and interactive Diagnostics run (`Run diagnostics`),
 *   verifying rendered local and provider checks with lossless restoration of
 *   `ran_booster_diagnostic_runs` and test-created `diagnostics.run` Activity rows.
 * - Temporary Debug Capture (`Logging` panel) start -> active -> stop -> retained ->
 *   delete lifecycle strictly gated to a fresh harness-owned self-bootstrapped site
 *   (verifying 0600 capture file creation and deletion without printing raw paths).
 * - Diagnostic report (`Support Report`) generation, verifying valid JSON schema,
 *   enabled download action, and zero leaked tokens, auth headers, passwords, or
 *   raw filesystem paths.
 * - Documentation deep-link focus management (`#ran-booster-requirements` opens
 *   its disclosure and receives focus via `tabindex="-1"`).
 * - Scoped Axe WCAG 2.2 AA scans (including `forcedColors: 'active'`), desktop &
 *   mobile zero horizontal overflow, zero blocked outbound WordPress HTTP API calls,
 *   zero console/page/PHP errors, and a strict `javaScriptEnabled: false` `@nojs`
 *   variant.
 */

import { expect, test } from '@playwright/test';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import {
	assertHeadingHierarchy,
	assertNoHorizontalOverflow,
	assertShellComputedParity,
	VIEWPORTS,
} from '../helpers/geometry.mjs';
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
import { isHarnessOwnedSite, readRuntimeState } from '../helpers/wp-env.mjs';

const DIAGNOSTIC_RUNS_OPTION = 'ran_booster_diagnostic_runs';

function seedTroubleshootingActivityRows(count = 28) {
	const seeded = Number(
		wpEval(
			`
			global $wpdb;
			$store  = new RAN\\Activity\\ActivityStore( $wpdb );
			$total  = max( 1, (int) getenv( 'E2E_J10_ACTIVITY_COUNT' ) );
			$seeded = 0;
			for ( $i = 1; $i <= $total; $i++ ) {
				$id = $store->begin(
					'',
					new RAN\\Activity\\ActivityRequest( 'diagnostics.run' ),
					array(
						'subject_type'     => 'site',
						'subject_identity' => 'site',
						'adoption_token'   => null,
						'context'          => '',
						'purpose'          => null,
						'provenance'       => 'core',
						'actor'            => 1,
					)
				);
				if ( is_int( $id ) && $id > 0 ) {
					$store->complete( $id, 'succeeded', 'diagnostics_passed', 'Seeded J10 activity row #' . $i );
					$seeded++;
				}
			}
			echo (string) $seeded;
			`,
			{ E2E_J10_ACTIVITY_COUNT: String(count) }
		)
	);
	expect(seeded).toBe(count);
}

function inspectCaptureFilePosture() {
	return JSON.parse(
		wpEval(`
			$secrets  = new RAN\\Secrets\\SecretsFile(
				availability: new RAN\\Secrets\\SecretsRuntimeAvailability()
			);
			$capture  = new RAN\\Logging\\TemporaryDebugCapture( $secrets->path() );
			$path     = $capture->configured_path();
			$exists   = is_string( $path ) && '' !== $path && file_exists( $path );
			$is_file  = $exists && ! is_link( $path ) && is_file( $path );
			$mode     = $is_file ? sprintf( '%04o', fileperms( $path ) & 0777 ) : null;
			$snapshot = $capture->snapshot();
			echo wp_json_encode( array(
				'state'  => is_string( $snapshot['state'] ?? null ) ? $snapshot['state'] : 'unknown',
				'exists' => $exists,
				'isFile' => $is_file,
				'mode'   => $mode,
			) );
		`)
	);
}

function assertSanitizedSupportReportJson(reportText, runtime) {
	expect(
		reportText.trim().length,
		'Expected non-empty Diagnostic report JSON preview.'
	).toBeGreaterThan(0);

	const parsed = JSON.parse(reportText);
	expect(parsed.schema_version).toBe(2);
	expect(typeof parsed.coverage).toBe('string');
	expect(parsed.sections).toBeTruthy();
	expect(parsed.sections).toHaveProperty('environment');
	expect(parsed.sections).toHaveProperty('installation');
	expect(parsed.sections).toHaveProperty('storage');
	expect(parsed.sections).toHaveProperty('diagnostics');
	expect(parsed.sections).toHaveProperty('activity');
	expect(parsed.sections).toHaveProperty('logging');

	// Verify zero token prefixes, auth headers, passwords, or raw filesystem paths leak into the report.
	const forbiddenPatterns = [
		['github_classic_token', /\bgh[pousr]_[A-Za-z0-9_]{8,}/],
		['github_fine_grained_token', /\bgithub_pat_[A-Za-z0-9_]{8,}/],
		['bearer_header', /\bBearer\s+\S+/i],
		['authorization_header', /\bAuthorization\s*:/i],
		['wp_config_path', /wp-config\.php/i],
	];
	for (const [label, pattern] of forbiddenPatterns) {
		expect(
			pattern.test(reportText),
			`Support report JSON must not contain forbidden pattern (${label}).`
		).toBe(false);
	}
	if (runtime.wpPath) {
		expect(
			reportText.includes(runtime.wpPath),
			'Support report JSON must not expose raw WordPress filesystem root path.'
		).toBe(false);
	}
	if (runtime.scratchDir) {
		expect(
			reportText.includes(runtime.scratchDir),
			'Support report JSON must not expose raw E2E scratch directory path.'
		).toBe(false);
	}
	if (
		process.env.RAN_E2E_ADMIN_PASSWORD &&
		process.env.RAN_E2E_ADMIN_PASSWORD.length >= 6
	) {
		expect(
			reportText.includes(process.env.RAN_E2E_ADMIN_PASSWORD),
			'Support report JSON must not contain admin credentials.'
		).toBe(false);
	}

	return parsed;
}

test.describe('J10: Troubleshooting Support Workflow', () => {
	let optionSnapshots = null;
	let storageSnapshot = null;
	let preTestMaxActivityId = 0;
	let didArmCleanup = false;

	test.beforeEach(() => {
		optionSnapshots = null;
		storageSnapshot = null;
		preTestMaxActivityId = 0;
		didArmCleanup = false;
	});

	test.afterEach(() => {
		const activityId = preTestMaxActivityId;
		const shouldCleanupActivity = didArmCleanup;
		const currentStorageSnapshot = storageSnapshot;
		const currentOptionSnapshots = optionSnapshots;

		storageSnapshot = null;
		optionSnapshots = null;
		didArmCleanup = false;
		preTestMaxActivityId = 0;

		const steps = [];
		if (shouldCleanupActivity) {
			steps.push([
				'activity-cleanup',
				() => cleanupActivityRows(activityId, 'diagnostics.run'),
			]);
		}
		if (currentStorageSnapshot) {
			steps.push([
				'harness-storage-restore',
				() => restoreHarnessStorage(currentStorageSnapshot),
			]);
		}
		if (currentOptionSnapshots) {
			steps.push([
				'options-restore',
				() => restoreOptions(currentOptionSnapshots),
			]);
		}

		runTeardownSteps(steps);
	});

	test('verifies Troubleshooting semantic nav keyboard focus retention, Diagnostics, Temporary Debug Capture, Support Report sanitization, and Documentation deep-link focus @smoke', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J10 Troubleshooting mutates diagnostic runs, Activity rows, Temporary Debug Capture, and support report state; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		resetE2eLogs();
		const priorOptions = snapshotOptions([DIAGNOSTIC_RUNS_OPTION]);
		const priorMaxActivityId = readMaxActivityId();
		const preparedStorage = prepareCleanHarnessStorage(runtime, 'j10');
		preTestMaxActivityId = priorMaxActivityId;
		storageSnapshot = preparedStorage;
		optionSnapshots = priorOptions;
		didArmCleanup = true;

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset();
		await page.setViewportSize(VIEWPORTS.desktop);

		await loginAsAdmin(page);

		// Provision default storage via UI first so Temporary Debug Capture is active/testable.
		await navigateToBoosterSection(page, 'Settings');
		const setupStorageButton = page.getByRole('button', {
			name: 'Set up default storage',
			exact: true,
		});
		await expect(setupStorageButton).toBeVisible();
		await setupStorageButton.click();
		const pathConfigured = page.getByText('Path configured').first();
		if (!(await pathConfigured.isVisible().catch(() => false))) {
			await page.reload({ waitUntil: 'domcontentloaded' });
		}
		await expect(pathConfigured).toBeVisible({ timeout: 15_000 });

		// Navigate via Booster admin nav into Troubleshooting.
		await navigateToBoosterSection(page, 'Troubleshooting');

		await expect(
			page.getByRole('heading', { name: 'Troubleshooting', level: 2 })
		).toBeVisible();
		await expect(
			page.getByRole('heading', { name: 'Installation', level: 3 })
		).toBeVisible();

		// Verify semantic <nav aria-label="Troubleshooting views"><ul><li><a> structure (NOT ARIA role="tab").
		const troubleshootingNav = page.getByRole('navigation', {
			name: 'Troubleshooting views',
		});
		await expect(troubleshootingNav).toBeVisible();
		await expect(
			troubleshootingNav.locator('[role="tab"], [role="tablist"]')
		).toHaveCount(0);
		await expect(troubleshootingNav.locator('ul > li > a')).toHaveCount(5);

		const installationLink = troubleshootingNav.getByRole('link', {
			name: 'Installation',
			exact: true,
		});
		const diagnosticsLink = troubleshootingNav.getByRole('link', {
			name: 'Diagnostics',
			exact: true,
		});

		await expect(installationLink).toHaveAttribute('aria-current', 'page');
		await assertNoHorizontalOverflow(
			page,
			'J10 Troubleshooting installation desktop'
		);
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		await scanBoosterAccessibility(page, {
			journey: 'J10',
			state: 'troubleshooting-installation-initial',
			media: 'default',
		});

		// Verify all five reorganized Installation sections render read-only facts.
		await expect(
			page.getByRole('heading', {
				name: 'Providers and extensions',
				level: 3,
			})
		).toBeVisible();
		const installationDetails = page.locator(
			'#ran-booster-installation-details'
		);
		await expect(installationDetails).toContainText('WordPress');
		await expect(
			page.locator('#ran-booster-installation-environment')
		).toBeVisible();
		await expect(
			page.locator('#ran-booster-installation-booster')
		).toBeVisible();
		await expect(
			page.locator('#ran-booster-installation-storage')
		).toBeVisible();
		await expect(
			page.locator('#ran-booster-installation-package-inventory')
		).toContainText('Managed Plugins & Themes');

		// Expand Booster and Secure storage & database to verify folded subsections and accessibility.
		await page
			.locator('#ran-booster-installation-booster')
			.getByRole('button')
			.first()
			.click();
		await expect(
			page.locator('#ran-booster-installation-booster')
		).toContainText('Provider API');
		await expect(
			page.locator('#ran-booster-installation-booster')
		).toContainText('Runtime mode');
		await expect(
			page
				.locator('#ran-booster-installation-booster')
				.getByRole('heading', { name: 'Core updates', level: 5 })
		).toBeVisible();

		await page
			.locator('#ran-booster-installation-storage')
			.getByRole('button')
			.first()
			.click();
		await expect(
			page.locator('#ran-booster-installation-credential-storage')
		).toBeVisible();
		await expect(
			page.locator('#ran-booster-installation-database')
		).toBeVisible();
		await assertNoHorizontalOverflow(
			page,
			'J10 Troubleshooting installation expanded desktop'
		);
		await scanBoosterAccessibility(page, {
			journey: 'J10',
			state: 'troubleshooting-installation-expanded',
			media: 'default',
		});
		await page.emulateMedia({
			forcedColors: 'active',
			reducedMotion: 'reduce',
		});
		await waitForPaintSettle(page);
		await scanBoosterAccessibility(page, {
			journey: 'J10',
			state: 'troubleshooting-installation-expanded-forced-colors',
			media: 'forced-colors+reduced-motion',
		});
		await page.emulateMedia({
			forcedColors: 'none',
			reducedMotion: 'no-preference',
		});
		await page.setViewportSize(VIEWPORTS.mobile);
		await assertNoHorizontalOverflow(
			page,
			'J10 Troubleshooting installation expanded mobile'
		);
		await page.setViewportSize(VIEWPORTS.desktop);

		// Tag PageHeader DOM identity before HTMX sub-tab swaps to prove zero header detach/FOUC.
		await page.evaluate(() => {
			window.__j10HeaderNode = document.querySelector(
				'.ran-booster-identity-header'
			);
		});

		// Keyboard Tab + Enter navigation: Installation -> Diagnostics (declarative HTMX swap preserving PageHeader + focus).
		await installationLink.focus();
		await page.keyboard.press('Tab');
		await expect(diagnosticsLink).toBeFocused();
		await page.keyboard.press('Enter');

		await expect(
			page.getByRole('heading', { name: 'Run diagnostics', level: 3 })
		).toBeVisible({ timeout: 15_000 });
		await expect(page).toHaveURL(/panel=diagnostics/);
		const diagTab = page
			.getByRole('navigation', { name: 'Troubleshooting views' })
			.getByRole('link', { name: 'Diagnostics', exact: true });
		await expect(diagTab).toHaveAttribute('aria-current', 'page');
		await expect(diagTab).toBeFocused();
		expect(
			await page.evaluate(
				() =>
					Boolean(window.__j10HeaderNode?.isConnected) &&
					document.querySelector('.ran-booster-identity-header') ===
						window.__j10HeaderNode
			),
			'Troubleshooting sub-tab swap must keep the same connected PageHeader node (zero header FOUC).'
		).toBe(true);

		// Execute safe read-only Diagnostics run via UI (no credential or repository selected).
		await page
			.getByRole('button', { name: 'Run diagnostics', exact: true })
			.click();

		await expect(
			page.getByRole('heading', { name: 'Diagnostic results', level: 3 })
		).toBeVisible({ timeout: 15_000 });
		const resultsTable = page.getByRole('table', {
			name: 'Booster diagnostic results',
		});
		await expect(resultsTable).toBeVisible();
		await expect(resultsTable).toContainText('local.runtime.ready');
		await expect(resultsTable).toContainText('local.filesystem.ready');
		await expect(resultsTable).toContainText(
			'gh.credential.not_configured'
		);
		await expect(resultsTable).toContainText(
			'gh.repository.not_configured'
		);
		await assertNoHorizontalOverflow(
			page,
			'J10 Troubleshooting diagnostics results'
		);
		await scanBoosterAccessibility(page, {
			journey: 'J10',
			state: 'troubleshooting-diagnostics-results',
			media: 'default',
		});

		// Re-tag PageHeader after Diagnostics POST replaced #ran-booster-troubleshooting-diagnostics-region.
		await page.evaluate(() => {
			window.__j10HeaderNode = document.querySelector(
				'.ran-booster-identity-header'
			);
		});

		// Seed >25 Activity rows so Activity pagination exercises declarative HTMX "Load older".
		seedTroubleshootingActivityRows(28);

		// Keyboard Tab + Enter navigation: Diagnostics -> Activity (declarative HTMX swap preserving PageHeader + focus).
		const diagNav = page.getByRole('navigation', {
			name: 'Troubleshooting views',
		});
		await diagNav
			.getByRole('link', { name: 'Diagnostics', exact: true })
			.focus();
		await page.keyboard.press('Tab');
		await expect(
			diagNav.getByRole('link', { name: 'Activity', exact: true })
		).toBeFocused();
		await page.keyboard.press('Enter');

		await expect(
			page.getByRole('heading', { name: 'Activity', level: 3 })
		).toBeVisible({ timeout: 15_000 });
		await expect(page).toHaveURL(/panel=activity/);
		const activityTab = page
			.getByRole('navigation', { name: 'Troubleshooting views' })
			.getByRole('link', { name: 'Activity', exact: true });
		await expect(activityTab).toHaveAttribute('aria-current', 'page');
		await expect(activityTab).toBeFocused();
		expect(
			await page.evaluate(
				() =>
					Boolean(window.__j10HeaderNode?.isConnected) &&
					document.querySelector('.ran-booster-identity-header') ===
						window.__j10HeaderNode
			),
			'Diagnostics -> Activity sub-tab swap must keep the same connected PageHeader node.'
		).toBe(true);

		const activityRows = page.locator('[data-ran-booster-activity-row]');
		await expect(activityRows).toHaveCount(25);
		const loadOlderLink = page.locator(
			'[data-ran-booster-activity-load-older]'
		);
		await expect(loadOlderLink).toBeVisible();
		await expect(loadOlderLink).toHaveAttribute(
			'hx-target',
			'#ran-booster-activity-load-older-wrap'
		);
		await expect(loadOlderLink).toHaveAttribute(
			'hx-swap',
			'outerHTML show:none'
		);

		// Mark page instance and expand first row's disclosure to prove HTMX appends in place without reload.
		await page.evaluate(() => {
			window.__j10ActivitySentinel = 'alive';
		});
		const firstRowDetailsBtn = activityRows
			.first()
			.getByRole('button', { name: /View details:/ });
		await firstRowDetailsBtn.click();
		await expect(firstRowDetailsBtn).toHaveAttribute(
			'aria-expanded',
			'true'
		);

		// Activate "View older activity" via keyboard Enter and assert declarative HTMX append + focus/scroll stability.
		await loadOlderLink.scrollIntoViewIfNeeded();
		await loadOlderLink.focus();
		const scrollBeforeLoad = await page.evaluate(() => window.scrollY);
		const htmxRequestPromise = page.waitForRequest(
			(req) =>
				req.url().includes('panel=activity') &&
				req.url().includes('before=') &&
				req.headers()['hx-request'] === 'true'
		);
		await page.keyboard.press('Enter');
		await htmxRequestPromise;

		await expect
			.poll(() => activityRows.count(), { timeout: 15_000 })
			.toBeGreaterThan(25);
		expect(
			await page.evaluate(() => window.__j10ActivitySentinel),
			'Declarative HTMX Load older must not trigger a full page reload.'
		).toBe('alive');
		await expect(firstRowDetailsBtn).toHaveAttribute(
			'aria-expanded',
			'true'
		);
		await expect(
			page.locator('[data-ran-booster-activity-announcement]')
		).toHaveText('Older activity loaded.');

		// Focus must move cleanly to a control inside the newly loaded rows (never dropped to document.body).
		const focusState = await page.evaluate(() => {
			const rows = Array.from(
				document.querySelectorAll('[data-ran-booster-activity-row]')
			);
			const doc = rows[0]?.ownerDocument || window.document;
			const active = doc.activeElement;
			const rowIndex = rows.findIndex((row) => row.contains(active));
			return {
				isBody: !active || active === doc.body,
				rowIndex,
				scrollY: window.scrollY,
			};
		});
		expect(
			focusState.isBody,
			'Focus must not drop to document.body after HTMX Load older swap.'
		).toBe(false);
		expect(
			focusState.rowIndex,
			'Focus should land inside the first newly appended Activity row.'
		).toBe(25);
		expect(
			Math.abs(focusState.scrollY - scrollBeforeLoad),
			'Scroll position should stay stable across HTMX Load older swap.'
		).toBeLessThanOrEqual(200);

		await scanBoosterAccessibility(page, {
			journey: 'J10',
			state: 'troubleshooting-activity-loaded-older',
			media: 'default',
		});

		// Keyboard Tab + Enter navigation: Activity -> Logging (declarative HTMX swap preserving PageHeader + focus).
		const activityNav = page.getByRole('navigation', {
			name: 'Troubleshooting views',
		});
		await activityNav
			.getByRole('link', { name: 'Activity', exact: true })
			.focus();
		await page.keyboard.press('Tab');
		await expect(
			activityNav.getByRole('link', { name: 'Logging', exact: true })
		).toBeFocused();
		await page.keyboard.press('Enter');

		await expect(
			page.getByRole('heading', { name: 'Logging', level: 3 })
		).toBeVisible({ timeout: 15_000 });
		await expect(page).toHaveURL(/panel=logging/);
		const loggingTab = page
			.getByRole('navigation', { name: 'Troubleshooting views' })
			.getByRole('link', { name: 'Logging', exact: true });
		await expect(loggingTab).toHaveAttribute('aria-current', 'page');
		await expect(loggingTab).toBeFocused();
		expect(
			await page.evaluate(
				() =>
					Boolean(window.__j10HeaderNode?.isConnected) &&
					document.querySelector('.ran-booster-identity-header') ===
						window.__j10HeaderNode
			),
			'Activity -> Logging sub-tab swap must keep the same connected PageHeader node.'
		).toBe(true);

		// Exercise Temporary Debug Capture lifecycle: Start -> Active -> Stop -> Retained -> Delete.
		const startCaptureButton = page.getByRole('button', {
			name: 'Start 60-minute capture',
			exact: true,
		});
		await expect(startCaptureButton).toBeVisible();
		await startCaptureButton.click();

		await expect(
			page.getByText('Capture active', { exact: true })
		).toBeVisible({ timeout: 15_000 });
		await expect(
			page.getByRole('button', { name: 'Stop capture', exact: true })
		).toBeVisible();
		await expect(
			page.getByRole('button', {
				name: 'Delete capture',
				exact: true,
			})
		).toBeVisible();

		const activeCapture = inspectCaptureFilePosture();
		expect(activeCapture.state).toBe('active');
		expect(activeCapture.exists).toBe(true);
		expect(activeCapture.isFile).toBe(true);
		expect(activeCapture.mode).toBe('0600');

		await scanBoosterAccessibility(page, {
			journey: 'J10',
			state: 'troubleshooting-logging-active',
			media: 'default',
		});

		await page
			.getByRole('button', { name: 'Stop capture', exact: true })
			.click();
		await expect(
			page.getByText('Capture retained', { exact: true })
		).toBeVisible({ timeout: 15_000 });
		await expect(
			page.getByRole('button', {
				name: 'Start new capture',
				exact: true,
			})
		).toBeVisible();

		await page
			.getByRole('button', { name: 'Delete capture', exact: true })
			.click();
		const deleteDialog = page.getByRole('alertdialog', {
			name: 'Delete captured events?',
		});
		await expect(deleteDialog).toBeVisible();
		await deleteDialog
			.getByRole('button', { name: 'Delete capture', exact: true })
			.click();
		await expect(page.getByText('Inactive', { exact: true })).toBeVisible({
			timeout: 15_000,
		});

		const deletedCapture = inspectCaptureFilePosture();
		expect(deletedCapture.state).toBe('inactive');
		expect(deletedCapture.exists).toBe(false);

		// Re-tag PageHeader after Logging capture form POSTs refreshed the page before the next HTMX sub-tab swap.
		await page.evaluate(() => {
			window.__j10HeaderNode = document.querySelector(
				'.ran-booster-identity-header'
			);
		});

		// Keyboard Tab + Enter navigation: Logging -> Diagnostic report (declarative HTMX swap preserving PageHeader + focus).
		const loggingNav = page.getByRole('navigation', {
			name: 'Troubleshooting views',
		});
		await loggingNav
			.getByRole('link', { name: 'Logging', exact: true })
			.focus();
		await page.keyboard.press('Tab');
		await expect(
			loggingNav.getByRole('link', {
				name: 'Diagnostic report',
				exact: true,
			})
		).toBeFocused();
		await page.keyboard.press('Enter');

		await expect(
			page.getByRole('heading', { name: 'Diagnostic report', level: 3 })
		).toBeVisible({ timeout: 15_000 });
		await expect(page).toHaveURL(/panel=support-report/);
		const supportTab = page
			.getByRole('navigation', { name: 'Troubleshooting views' })
			.getByRole('link', { name: 'Diagnostic report', exact: true });
		await expect(supportTab).toHaveAttribute('aria-current', 'page');
		await expect(supportTab).toBeFocused();
		expect(
			await page.evaluate(
				() =>
					Boolean(window.__j10HeaderNode?.isConnected) &&
					document.querySelector('.ran-booster-identity-header') ===
						window.__j10HeaderNode
			),
			'Logging -> Diagnostic report sub-tab swap must keep the same connected PageHeader node.'
		).toBe(true);

		const reportTextarea = page.getByLabel('Sanitized JSON preview');
		const downloadButton = page.getByRole('button', {
			name: 'Download JSON report',
			exact: true,
		});
		const copyButton = page.getByRole('button', {
			name: 'Copy JSON report',
			exact: true,
		});
		await expect(reportTextarea).toHaveValue('');
		await expect(downloadButton).toBeDisabled();
		await expect(copyButton).toBeDisabled();

		// Generate Support Report and verify valid sanitized JSON with zero leaked secrets/paths.
		await page
			.getByRole('button', {
				name: 'Generate diagnostic report',
				exact: true,
			})
			.click();

		await expect(downloadButton).toBeEnabled({ timeout: 15_000 });
		await expect(copyButton).toBeEnabled();
		const reportFilename = await downloadButton.getAttribute(
			'data-support-report-filename'
		);
		expect(reportFilename).toMatch(
			/^ran-booster-support-\d{8}-\d{6}\.json$/
		);

		const reportText = await reportTextarea.inputValue();
		assertSanitizedSupportReportJson(reportText, runtime);

		await assertNoHorizontalOverflow(
			page,
			'J10 Troubleshooting support report desktop'
		);
		await assertHeadingHierarchy(page, 'J10 support report');
		await assertShellComputedParity(page, 'J10 support report');
		await scanBoosterAccessibility(page, {
			journey: 'J10',
			state: 'troubleshooting-support-report-generated',
			media: 'default',
		});

		// Forced-colors + reduced-motion scan and mobile containment on Troubleshooting.
		await page.emulateMedia({
			forcedColors: 'active',
			reducedMotion: 'reduce',
		});
		await waitForPaintSettle(page);
		await assertNoHorizontalOverflow(
			page,
			'J10 Troubleshooting forced-colors'
		);
		await scanBoosterAccessibility(page, {
			journey: 'J10',
			state: 'troubleshooting-forced-colors',
			media: 'forced-colors+reduced-motion',
		});

		await page.emulateMedia({
			forcedColors: 'none',
			reducedMotion: 'no-preference',
		});
		await page.setViewportSize(VIEWPORTS.mobile);
		await assertNoHorizontalOverflow(page, 'J10 Troubleshooting mobile');
		await assertHeadingHierarchy(page, 'J10 Troubleshooting mobile');
		await assertShellComputedParity(page, 'J10 Troubleshooting mobile');
		await page.setViewportSize(VIEWPORTS.desktop);

		// Verify direct Documentation deep link opens target disclosure and focuses target (tabindex="-1").
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=documentation#ran-booster-requirements`,
			{ waitUntil: 'domcontentloaded' }
		);
		const requirementsSection = page.locator('#ran-booster-requirements');
		await expect(requirementsSection).toBeVisible();
		await expect(requirementsSection).toHaveAttribute('tabindex', '-1');
		await expect(requirementsSection).toBeFocused({ timeout: 10_000 });
		await expect(
			requirementsSection
				.getByRole('button', { name: /Requirements/ })
				.first()
		).toHaveAttribute('aria-expanded', 'true');
		await assertNoHorizontalOverflow(
			page,
			'J10 Documentation deep-link desktop'
		);
		await assertHeadingHierarchy(page, 'J10 docs deep-link');
		await assertShellComputedParity(page, 'J10 docs deep-link');
		await scanBoosterAccessibility(page, {
			journey: 'J10',
			state: 'documentation-deep-link-focused',
			media: 'default',
		});

		assertZeroBlockedOutbound();
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		errors.assertClean();
	});

	test('runs Diagnostics and generates a sanitized Diagnostic report via native POST without JavaScript @nojs-smoke @nojs', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J10 @nojs Troubleshooting mutates diagnostic runs, Activity rows, and invokes TemporaryDebugCapture during support report generation; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		resetE2eLogs();
		const priorOptions = snapshotOptions([DIAGNOSTIC_RUNS_OPTION]);
		const priorMaxActivityId = readMaxActivityId();
		preTestMaxActivityId = priorMaxActivityId;
		optionSnapshots = priorOptions;
		didArmCleanup = true;

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset();
		await page.setViewportSize(VIEWPORTS.desktop);

		await loginAsAdmin(page);
		await navigateToBoosterSection(page, 'Troubleshooting');

		const troubleshootingNav = page.getByRole('navigation', {
			name: 'Troubleshooting views',
		});
		await expect(troubleshootingNav).toBeVisible();
		await expect(
			troubleshootingNav.locator('[role="tab"], [role="tablist"]')
		).toHaveCount(0);

		// Navigate to Diagnostics via native link and run diagnostics without JavaScript.
		await troubleshootingNav
			.getByRole('link', { name: 'Diagnostics', exact: true })
			.click();
		await expect(
			page.getByRole('heading', { name: 'Run diagnostics', level: 3 })
		).toBeVisible();

		await page
			.getByRole('button', { name: 'Run diagnostics', exact: true })
			.click();
		await expect(
			page.getByRole('heading', { name: 'Diagnostic results', level: 3 })
		).toBeVisible({ timeout: 15_000 });
		await expect(
			page.getByRole('table', { name: 'Booster diagnostic results' })
		).toContainText('local.runtime');

		// Verify Activity "View older activity" no-JS fallback navigates cleanly via native GET link.
		seedTroubleshootingActivityRows(28);
		await page
			.getByRole('navigation', { name: 'Troubleshooting views' })
			.getByRole('link', { name: 'Activity', exact: true })
			.click();
		await expect(
			page.getByRole('heading', { name: 'Activity', level: 3 })
		).toBeVisible();
		await expect(
			page.locator('[data-ran-booster-activity-row]')
		).toHaveCount(25);
		await page
			.getByRole('link', { name: 'View older activity', exact: true })
			.click();
		await expect(page).toHaveURL(/before=/);
		await expect(
			page.getByRole('link', {
				name: 'View latest activity',
				exact: true,
			})
		).toBeVisible();
		await expect
			.poll(() => page.locator('[data-ran-booster-activity-row]').count())
			.toBeGreaterThan(0);

		// Navigate to Diagnostic report via native link and generate report via native POST.
		await page
			.getByRole('navigation', { name: 'Troubleshooting views' })
			.getByRole('link', { name: 'Diagnostic report', exact: true })
			.click();
		await expect(
			page.getByRole('heading', { name: 'Diagnostic report', level: 3 })
		).toBeVisible();
		for (const selector of [
			'button[data-support-report-download].hide-if-no-js',
			'button[data-copy-value-button].hide-if-no-js',
		]) {
			const button = page.locator(selector);
			await expect(button).toHaveCount(1);
			await expect(button).toBeHidden();
			await expect
				.poll(() =>
					button.evaluate((el) => window.getComputedStyle(el).display)
				)
				.toBe('none');
		}

		await page
			.getByRole('button', {
				name: 'Generate diagnostic report',
				exact: true,
			})
			.click();

		const reportTextarea = page.getByLabel('Sanitized JSON preview');
		await expect(reportTextarea).not.toHaveValue('', { timeout: 15_000 });
		assertSanitizedSupportReportJson(
			await reportTextarea.inputValue(),
			runtime
		);

		await assertNoHorizontalOverflow(
			page,
			'J10 no-JS Troubleshooting desktop'
		);
		await page.setViewportSize(VIEWPORTS.mobile);
		await assertNoHorizontalOverflow(
			page,
			'J10 no-JS Troubleshooting mobile'
		);

		assertZeroBlockedOutbound();
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		errors.assertClean();
	});
});
