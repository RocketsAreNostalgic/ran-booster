/**
 * Golden Journey J03: Onboarding + Live Overview + Install — PR Smoke (#1046).
 *
 * Verifies:
 * - Clean install enters First-Run Onboarding via WordPress admin sidebar
 *   (ran_booster_overview_presentation = 'automatic', zero managed packages).
 * - Skip onboarding visibility, WCAG 2.2 AA target size, forcedColors: 'active'
 *   computed border width and distinct foreground/background colors
 *   (#1742/#1788), keyboard activation (Enter), and persistence across reload.
 * - Real human click-path from Onboarding -> Install a plugin -> offline
 *   provider stub lookup & install -> return to Overview via Booster section
 *   navigation to confirm live Managed packages (Plugins 1) and a fresh
 *   successful install row inside Recent Activity automatically replace
 *   onboarding.
 * - Durable WP-CLI readback (DB row + installed plugin on disk + fresh
 *   Activity row), zero blocked outbound WordPress HTTP API calls intercepted
 *   by the MU stub, sanitized stub journal, zero console/page/PHP errors,
 *   zero horizontal overflow (desktop & mobile), and scoped Axe WCAG 2.2 AA.
 * - Strict javaScriptEnabled: false PRG write (@nojs-smoke @nojs) toggling
 *   Skip onboarding and Return to onboarding across reload.
 */

import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import {
	assertInsideContainer,
	assertMinimumTargetSize,
	assertNoHorizontalOverflow,
	VIEWPORTS,
} from '../helpers/geometry.mjs';
import {
	assertSanitizedStubJournal,
	buildStubRepository,
	cleanupDisposablePlugins,
	readPluginState,
	restoreOptionSnapshot,
	seedDisposablePlugins,
} from '../helpers/journey-fixtures.mjs';
import {
	assertNoPhpErrors,
	assertZeroBlockedOutbound,
	capturePhpLogOffset,
	loginAsAdmin,
	navigateToBoosterSection,
	resetE2eLogs,
	trackBrowserErrors,
	wpEval,
	writeStubManifest,
} from '../helpers/session.mjs';
import { isHarnessOwnedSite, readRuntimeState } from '../helpers/wp-env.mjs';

const PLUGIN_SLUG = 'e2e-j03-onboarding-plugin';
const PLUGIN_NAME = 'E2E J03 Onboarding Plugin';
const PLUGIN_REPO = `e2e-fixtures/${PLUGIN_SLUG}`;
const PLUGIN_REPO_ID = '903301';
const J03_SLUG_PATTERN = '/\\Ae2e-j03-[a-z0-9-]+\\z/';
const PLUGIN_FILE = `${PLUGIN_SLUG}/${PLUGIN_SLUG}.php`;
const J03_ACTIVITY_SUBJECTS = [PLUGIN_FILE, PLUGIN_SLUG, PLUGIN_REPO];

async function measureToggleButtonInShell(page, button, label) {
	const shell = page.locator('.ran-booster-page-shell').first();
	await expect(shell, `${label}: page shell visible`).toBeVisible();
	await expect(button, `${label}: toggle button visible`).toBeVisible();
	const shellBox = await shell.boundingBox();
	const buttonBox = await button.boundingBox();
	expect(shellBox, `${label}: page shell box`).not.toBeNull();
	expect(buttonBox, `${label}: toggle button box`).not.toBeNull();
	return {
		relX: buttonBox.x - shellBox.x,
		relY: buttonBox.y - shellBox.y,
		width: buttonBox.width,
		height: buttonBox.height,
	};
}

function assertToggleButtonsAligned(skipBox, returnBox, label) {
	for (const metric of ['relX', 'relY', 'width', 'height']) {
		expect(
			Math.abs(returnBox[metric] - skipBox[metric]),
			`${label}: ${metric} delta (${skipBox[metric]} vs ${returnBox[metric]})`
		).toBeLessThanOrEqual(1);
	}
}

async function readHeaderActionsLayout(locator) {
	return locator.evaluate((node) => {
		const style = window.getComputedStyle(node);
		return {
			alignSelf: style.alignSelf,
			paddingTop: style.paddingTop,
			paddingRight: style.paddingRight,
			paddingBottom: style.paddingBottom,
			paddingLeft: style.paddingLeft,
		};
	});
}

function inspectJ03Preconditions() {
	return JSON.parse(
		wpEval(
			`
			global $wpdb;
			$table = ran_booster_table_name();
			$slug  = (string) getenv( 'E2E_J03_SLUG' );
			$file  = $slug . '/' . $slug . '.php';
			$total_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
			$other_count = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE package <> %s", $file )
			);
			$plugin_root        = realpath( WP_PLUGIN_DIR );
			$fixture_dir        = false !== $plugin_root
				? $plugin_root . '/' . $slug
				: rtrim( (string) WP_PLUGIN_DIR, '/\\\\' ) . '/' . $slug;
			$fixture_dir_exists = file_exists( $fixture_dir ) || is_link( $fixture_dir );
			$sentinel = '__ran_e2e_option_absent__';
			$prior    = get_option( 'ran_booster_overview_presentation', $sentinel );
			$activity_table = $wpdb->prefix . RAN\\Activity\\ActivityStore::TABLE_SUFFIX;
			$max_activity_id = 0;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $activity_table ) ) === $activity_table ) {
				$max_activity_id = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$activity_table}" );
			}
			echo wp_json_encode( array(
				'totalPackageCount'   => $total_count,
				'otherPackageCount'   => $other_count,
				'fixtureDirExists'    => $fixture_dir_exists,
				'priorOverviewExists' => $prior !== $sentinel,
				'priorOverviewValue'  => $prior !== $sentinel ? $prior : null,
				'maxActivityId'       => $max_activity_id,
			) );
			`,
			{ E2E_J03_SLUG: PLUGIN_SLUG }
		)
	);
}

function seedCleanOnboardingAndStub(harnessOwned, onOverviewMutated) {
	const runtime = readRuntimeState();
	const branchZipPath = path.join(
		runtime.fixturesDir,
		`${PLUGIN_SLUG}-main.zip`
	);

	seedDisposablePlugins({
		slugPattern: J03_SLUG_PATTERN,
		requireNoOtherPackages: harnessOwned
			? { excludePackage: PLUGIN_FILE }
			: {
					forbidAnyPackage: true,
					forbidFixtureDirSlug: PLUGIN_SLUG,
				},
		removeOnlySlugs: [PLUGIN_SLUG],
		cleanActivitySubjects: J03_ACTIVITY_SUBJECTS,
		zips: [
			{
				path: branchZipPath,
				entryPath: `${PLUGIN_SLUG}-1111111/${PLUGIN_SLUG}.php`,
				name: PLUGIN_NAME,
				repo: PLUGIN_REPO,
				version: '1.0.0',
				description: 'Seeded J03 onboarding install fixture',
			},
		],
		setOptions: { ran_booster_overview_presentation: 'automatic' },
	});
	onOverviewMutated?.();

	expect(
		fs.existsSync(branchZipPath),
		'Expected J03 fixture ZIP to exist before stub manifest write.'
	).toBe(true);

	writeStubManifest({
		repositories: {
			[PLUGIN_REPO]: buildStubRepository({
				id: PLUGIN_REPO_ID,
				slug: PLUGIN_SLUG,
				repo: PLUGIN_REPO,
				branches: {
					main: { sha: '1'.repeat(40), zip_path: branchZipPath },
				},
			}),
		},
		raw_downloads: {},
	});
}

function cleanupJ03Fixtures(priorOverviewSnapshot) {
	cleanupDisposablePlugins({
		slugPattern: J03_SLUG_PATTERN,
		slugs: [PLUGIN_SLUG],
		cleanActivitySubjects: J03_ACTIVITY_SUBJECTS,
		restoreOptions: [
			{
				name: 'ran_booster_overview_presentation',
				...(priorOverviewSnapshot || { exists: false, value: null }),
			},
		],
	});
}

function restoreOverviewPresentationPreference(priorOverviewSnapshot) {
	restoreOptionSnapshot({
		name: 'ran_booster_overview_presentation',
		...(priorOverviewSnapshot || { exists: false, value: null }),
	});
}

test.describe('J03: Onboarding + Live Overview + Install', () => {
	let didArmFixtureCleanup = false;
	let didMutateOverviewPreference = false;
	let priorOverviewSnapshot = null;
	let preInstallMaxActivityId = 0;

	test.beforeEach(() => {
		didArmFixtureCleanup = false;
		didMutateOverviewPreference = false;
		priorOverviewSnapshot = null;
		preInstallMaxActivityId = 0;

		const runtime = readRuntimeState();
		const harnessOwned = isHarnessOwnedSite(runtime);
		const preconditions = inspectJ03Preconditions();
		if (!harnessOwned) {
			if (
				preconditions.totalPackageCount > 0 ||
				preconditions.fixtureDirExists
			) {
				test.skip(
					true,
					`J03 requires an empty managed-package table and absent fixture plugin directory on an attached site; refusing to mutate pre-existing state (managed packages: ${preconditions.totalPackageCount}, fixture dir present: ${preconditions.fixtureDirExists}).`
				);
			}
		} else if (preconditions.otherPackageCount > 0) {
			throw new Error(
				`J03 expected zero pre-existing non-fixture managed packages on harness-owned site, found ${preconditions.otherPackageCount}.`
			);
		}

		priorOverviewSnapshot = {
			exists: preconditions.priorOverviewExists,
			value: preconditions.priorOverviewValue,
		};
		resetE2eLogs();
		seedCleanOnboardingAndStub(harnessOwned, () => {
			didMutateOverviewPreference = true;
		});
		didArmFixtureCleanup = true;
		preInstallMaxActivityId = inspectJ03Preconditions().maxActivityId;
	});

	test.afterEach(() => {
		try {
			if (didArmFixtureCleanup) {
				cleanupJ03Fixtures(priorOverviewSnapshot);
			} else if (didMutateOverviewPreference) {
				restoreOverviewPresentationPreference(priorOverviewSnapshot);
			}
		} finally {
			didArmFixtureCleanup = false;
			didMutateOverviewPreference = false;
			priorOverviewSnapshot = null;
		}
	});

	test('verifies onboarding skip + forced-colors, installs plugin via UI nav, and transitions Overview to live dashboard @smoke', async ({
		page,
	}) => {
		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset();
		await page.setViewportSize(VIEWPORTS.desktop);

		// Enter Booster via WordPress admin sidebar (human click-path).
		await loginAsAdmin(page);
		await page
			.locator('#adminmenu')
			.getByRole('link', { name: 'Booster', exact: true })
			.first()
			.click();

		// Confirm First-Run Onboarding renders on a clean site.
		await expect(
			page.getByRole('heading', {
				name: 'Install plugins and themes straight from Git',
				level: 2,
			})
		).toBeVisible();
		await expect(
			page.getByRole('heading', { name: 'Get started', level: 3 })
		).toBeVisible();

		const skipButton = page.getByRole('button', {
			name: 'Skip onboarding',
			exact: true,
		});
		await expect(
			page.locator(
				'[data-ran-booster-ui-button="overview-presentation"][data-ran-booster-ui-mounted]'
			)
		).toBeVisible();
		await expect(skipButton).toBeVisible();
		await expect(async () => {
			await assertMinimumTargetSize(
				skipButton,
				'Skip onboarding button',
				24
			);
		}).toPass();
		const skipDesktopLtr = await measureToggleButtonInShell(
			page,
			skipButton,
			'J03 onboarding desktop LTR'
		);
		await page.evaluate(() => {
			document.documentElement.dir = 'rtl';
		});
		const skipDesktopRtl = await measureToggleButtonInShell(
			page,
			skipButton,
			'J03 onboarding desktop RTL'
		);
		await page.evaluate(() => {
			document.documentElement.dir = 'ltr';
		});
		await assertNoHorizontalOverflow(page, 'J03 onboarding desktop');
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		await scanBoosterAccessibility(page, {
			journey: 'J03',
			state: 'onboarding-initial',
			media: 'default',
		});

		// Verify Skip onboarding retains a >= 1px computed border and distinct computed
		// foreground/background colors under forcedColors: 'active' (#1742/#1788;
		// checks computed border/color visibility rather than full visual contrast).
		await page.emulateMedia({
			forcedColors: 'active',
			reducedMotion: 'reduce',
		});
		await expect(skipButton).toBeVisible();
		const forcedColorStyles = await skipButton.evaluate((node) => {
			const style = window.getComputedStyle(node);
			return {
				borderWidth: Number.parseFloat(style.borderTopWidth) || 0,
				color: style.color,
				backgroundColor: style.backgroundColor,
			};
		});
		expect(
			forcedColorStyles.borderWidth,
			'Skip onboarding button must retain a visible border in forced-colors mode.'
		).toBeGreaterThanOrEqual(1);
		expect(
			forcedColorStyles.color,
			'Skip onboarding foreground and background must remain distinguishable in forced-colors mode.'
		).not.toBe(forcedColorStyles.backgroundColor);
		await assertNoHorizontalOverflow(
			page,
			'J03 onboarding forced-colors desktop'
		);
		await scanBoosterAccessibility(page, {
			journey: 'J03',
			state: 'onboarding-forced-colors',
			media: 'forced-colors+reduced-motion',
		});

		await page.emulateMedia({
			forcedColors: 'none',
			reducedMotion: 'no-preference',
		});

		// Activate Skip onboarding via keyboard (Enter) and confirm persistence across reload.
		await skipButton.focus();
		await page.keyboard.press('Enter');

		await expect(
			page.getByRole('heading', { name: 'Overview', level: 2 })
		).toBeVisible();
		await expect(
			page.locator(
				'[data-ran-booster-ui-button="overview-presentation"][data-ran-booster-ui-mounted]'
			)
		).toBeVisible();
		const returnButton = page.getByRole('button', {
			name: 'Return to onboarding',
			exact: true,
		});
		await expect(returnButton).toBeVisible();
		await expect(
			page.getByRole('heading', { name: 'Managed packages', level: 3 })
		).toBeVisible();

		// Desktop LTR and RTL: Skip onboarding and Return to onboarding align within <= 1px.
		const returnDesktopLtr = await measureToggleButtonInShell(
			page,
			returnButton,
			'J03 overview desktop LTR'
		);
		assertToggleButtonsAligned(
			skipDesktopLtr,
			returnDesktopLtr,
			'J03 desktop LTR'
		);
		await page.evaluate(() => {
			document.documentElement.dir = 'rtl';
		});
		const returnDesktopRtl = await measureToggleButtonInShell(
			page,
			returnButton,
			'J03 overview desktop RTL'
		);
		assertToggleButtonsAligned(
			skipDesktopRtl,
			returnDesktopRtl,
			'J03 desktop RTL'
		);
		await assertNoHorizontalOverflow(page, 'J03 overview desktop RTL');
		await page.evaluate(() => {
			document.documentElement.dir = 'ltr';
		});

		// Mobile <= 600px: Overview header actions reset padding to 0px and stack below metadata.
		await page.setViewportSize(VIEWPORTS.mobile);
		const overviewHeaderActions = page.locator(
			'.ran-booster-onboarding__header > .ran-booster-identity-header__actions'
		);
		const overviewHeaderMeta = page.locator(
			'.ran-booster-onboarding__header > .ran-booster-identity-header__meta'
		);
		const mobileActionsStyle = await readHeaderActionsLayout(
			overviewHeaderActions
		);
		expect(
			mobileActionsStyle,
			'Overview header actions must reset padding to 0px at <= 600px.'
		).toMatchObject({
			paddingTop: '0px',
			paddingRight: '0px',
			paddingBottom: '0px',
			paddingLeft: '0px',
		});
		const mobileActionsBox = await overviewHeaderActions.boundingBox();
		const mobileMetaBox = await overviewHeaderMeta.boundingBox();
		expect(mobileActionsBox).not.toBeNull();
		expect(mobileMetaBox).not.toBeNull();
		expect(
			mobileActionsBox.y,
			'Overview header actions must stack cleanly below metadata on mobile.'
		).toBeGreaterThanOrEqual(mobileMetaBox.y + mobileMetaBox.height - 1);
		await assertInsideContainer(
			overviewHeaderActions,
			page.locator('.ran-booster-page-shell').first(),
			'J03 overview mobile header actions'
		);
		await assertNoHorizontalOverflow(page, 'J03 skipped overview mobile');
		await page.setViewportSize(VIEWPORTS.desktop);

		await page.reload({ waitUntil: 'domcontentloaded' });
		await expect(
			page.getByRole('heading', { name: 'Overview', level: 2 })
		).toBeVisible();
		await expect(
			page.getByRole('button', { name: 'Return to onboarding' })
		).toBeVisible();
		await assertNoHorizontalOverflow(
			page,
			'J03 skipped overview dashboard'
		);
		await scanBoosterAccessibility(page, {
			journey: 'J03',
			state: 'overview-skipped-dashboard',
			media: 'default',
		});

		// Reset to automatic first-run onboarding and walk Onboarding -> Install a plugin via UI nav.
		wpEval(
			"update_option( 'ran_booster_overview_presentation', 'automatic', false );"
		);
		await navigateToBoosterSection(page, 'Overview');
		await expect(
			page.getByRole('heading', {
				name: 'Install plugins and themes straight from Git',
				level: 2,
			})
		).toBeVisible();

		await page
			.getByRole('link', { name: 'Install a plugin', exact: true })
			.click();
		await expect(
			page.getByRole('heading', { name: 'Install new plugin', level: 2 })
		).toBeVisible();
		await assertNoHorizontalOverflow(page, 'J03 install plugin initial');
		await scanBoosterAccessibility(page, {
			journey: 'J03',
			state: 'install-plugin-initial',
			media: 'default',
		});

		// Look up and install the deterministic offline fixture plugin.
		const repoInput = page.getByLabel('Plugin repository (required)');
		await expect(repoInput).toBeVisible();
		await repoInput.fill(PLUGIN_REPO);

		await page
			.getByRole('button', { name: 'Look up', exact: true })
			.first()
			.click();
		await expect(page.getByText('Repository found.').first()).toBeVisible({
			timeout: 15_000,
		});

		const installButton = page.getByRole('button', {
			name: 'Install plugin',
			exact: true,
		});
		await expect(installButton).toBeEnabled();
		await scanBoosterAccessibility(page, {
			journey: 'J03',
			state: 'install-plugin-found',
			media: 'default',
		});

		await installButton.click();
		await expect(
			page.getByRole('heading', {
				name: `Edit ${PLUGIN_NAME}`,
				level: 2,
			})
		).toBeVisible({ timeout: 20_000 });
		await expect(page.getByText('v1.0.0 installed').first()).toBeVisible();
		await assertNoHorizontalOverflow(page, 'J03 post-install screen');
		await scanBoosterAccessibility(page, {
			journey: 'J03',
			state: 'install-plugin-complete',
			media: 'default',
		});

		// Return to Overview via Booster's section navigation and verify live dashboard replaced onboarding.
		await navigateToBoosterSection(page, 'Overview');
		await expect(
			page.getByRole('heading', { name: 'Overview', level: 2 })
		).toBeVisible();
		await expect(
			page.getByRole('heading', { name: 'Managed packages', level: 3 })
		).toBeVisible();
		await expect(
			page.getByRole('group', { name: 'Plugins' })
		).toContainText('1');
		const recentActivityRegion = page.getByRole('region', {
			name: 'Recent activity',
		});
		await expect(recentActivityRegion).toBeVisible();
		const freshInstallActivityRow = recentActivityRegion
			.getByRole('listitem')
			.filter({
				has: page.getByRole('link', { name: PLUGIN_NAME }),
			})
			.filter({ hasText: /\bInstall\b/ })
			.filter({ hasText: /\bSucceeded\b/ });
		await expect(
			freshInstallActivityRow,
			'Expected a fresh succeeded Install row for the J03 fixture inside Recent Activity.'
		).toHaveCount(1);
		await expect(freshInstallActivityRow).toBeVisible();
		await expect(
			page.getByRole('button', { name: 'Skip onboarding' })
		).toHaveCount(0);

		await assertNoHorizontalOverflow(page, 'J03 live overview desktop');
		await scanBoosterAccessibility(page, {
			journey: 'J03',
			state: 'overview-live-after-install',
			media: 'default',
		});

		await page.setViewportSize(VIEWPORTS.mobile);
		await assertNoHorizontalOverflow(page, 'J03 live overview mobile');

		// Confirm non-Overview PageHeader screens retain untouched 0px action padding and default alignment.
		await page.setViewportSize(VIEWPORTS.desktop);
		await navigateToBoosterSection(page, 'Plugins');
		await expect(
			page.getByRole('heading', { name: 'Managed Plugins', level: 2 })
		).toBeVisible();
		const pluginsHeaderActions = page.locator(
			'.ran-booster-identity-header > .ran-booster-identity-header__actions'
		);
		await expect(pluginsHeaderActions).toBeVisible();
		const pluginsHeaderActionsStyle =
			await readHeaderActionsLayout(pluginsHeaderActions);
		expect(
			pluginsHeaderActionsStyle,
			'Non-Overview PageHeader actions must keep default center alignment and 0px padding.'
		).toEqual({
			alignSelf: 'center',
			paddingTop: '0px',
			paddingRight: '0px',
			paddingBottom: '0px',
			paddingLeft: '0px',
		});

		// 1 durable WP-CLI readback: DB row, installed plugin on disk, and fresh Activity row.
		const durableReadback = readPluginState(PLUGIN_SLUG, {
			activityQuery: {
				minActivityId: preInstallMaxActivityId,
				operation: 'install',
				subjects: J03_ACTIVITY_SUBJECTS,
			},
		});
		expect(durableReadback.managedRow?.repository).toBe(PLUGIN_REPO);
		expect(durableReadback.managedRow?.provider).toBe('gh');
		expect(durableReadback.managedRow?.source).toBe('branch');
		expect(durableReadback.name).toBe(PLUGIN_NAME);
		expect(durableReadback.version).toBe('1.0.0');
		expect(Number(durableReadback.activity?.id)).toBeGreaterThan(
			preInstallMaxActivityId
		);
		expect(durableReadback.activity?.operation).toBe('install');
		expect(durableReadback.activity?.status).toBe('succeeded');

		// Verify offline provider stub was exercised with sanitized journals and zero
		// blocked outbound WordPress HTTP API calls intercepted by the MU stub.
		assertSanitizedStubJournal(assertZeroBlockedOutbound());
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		errors.assertClean();
	});

	test('preserves Skip onboarding and Return to onboarding PRG writes without JavaScript @nojs-smoke @nojs', async ({
		page,
	}) => {
		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset();
		await page.setViewportSize(VIEWPORTS.desktop);

		await loginAsAdmin(page);
		await page
			.locator('#adminmenu')
			.getByRole('link', { name: 'Booster', exact: true })
			.first()
			.click();

		await expect(
			page.getByRole('heading', {
				name: 'Install plugins and themes straight from Git',
				level: 2,
			})
		).toBeVisible();

		const skipNoJsButton = page.getByRole('button', {
			name: 'Skip onboarding',
			exact: true,
		});
		const skipNoJsLtr = await measureToggleButtonInShell(
			page,
			skipNoJsButton,
			'J03 no-JS onboarding desktop LTR'
		);
		await skipNoJsButton.click();
		await expect(
			page.getByRole('heading', { name: 'Overview', level: 2 })
		).toBeVisible();
		const returnNoJsButton = page.getByRole('button', {
			name: 'Return to onboarding',
			exact: true,
		});
		const returnNoJsLtr = await measureToggleButtonInShell(
			page,
			returnNoJsButton,
			'J03 no-JS overview desktop LTR'
		);
		assertToggleButtonsAligned(
			skipNoJsLtr,
			returnNoJsLtr,
			'J03 no-JS desktop LTR'
		);

		await page.reload({ waitUntil: 'domcontentloaded' });
		await expect(
			page.getByRole('heading', { name: 'Overview', level: 2 })
		).toBeVisible();

		await returnNoJsButton.click();
		await expect(
			page.getByRole('heading', {
				name: 'Install plugins and themes straight from Git',
				level: 2,
			})
		).toBeVisible();

		await assertNoHorizontalOverflow(page, 'J03 no-JS onboarding desktop');
		await page.setViewportSize(VIEWPORTS.mobile);
		await assertNoHorizontalOverflow(page, 'J03 no-JS onboarding mobile');

		assertZeroBlockedOutbound();
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		errors.assertClean();
	});
});
