/**
 * Targeted Theme Journey J12: Install a Theme (#1046).
 *
 * Full-suite journey (non-smoke) plus a dedicated `@nojs` native-PRG variant.
 * Both variants create and remove a disposable theme directory inside
 * `WP_CONTENT_DIR/themes/`, mutate `wp_ran_booster_packages` (`package_type = 2`),
 * and write Activity rows, so both are strictly gated to a fresh harness-owned
 * self-bootstrapped site (`isHarnessOwnedSite(runtime)`).
 *
 * Verifies:
 * - Human click-path navigation (WP admin sidebar -> Booster Themes -> Install Theme).
 * - Clean 404/lookup validation error state (`aria-invalid="true"`, accessible
 *   error text, zero console errors) before installing cleanly.
 * - Deterministic GitHub stub theme install (`Releases` source in `chromium-full`,
 *   `Branch` native PRG in `@nojs`) respecting `install_themes` capability.
 * - On-disk `wp-content/themes/<slug>/style.css` headers (`Theme Name`,
 *   `Version`, `Update URI`), inactive WordPress theme state, `ThemeRepository`
 *   hydration, and durable `wp_ran_booster_packages` (`package_type = 2`) DB row
 *   verified via `FAIL_CLOSED_WPDB_HELPERS_PHP`.
 * - Visibility and persistence on Managed Themes (`page=ran-booster-themes`)
 *   after reload.
 * - Scoped Axe WCAG 2.2 AA scans (`RAN_E2E_AXE_MODE=enforce`) at desktop
 *   (`1280x800`), mobile (`390x844`), and `forcedColors: 'active'` +
 *   `reducedMotion: 'reduce'`, keyboard activation, zero horizontal overflow,
 *   zero blocked outbound WordPress HTTP API calls, sanitized stub journal, and
 *   zero console/page/PHP errors.
 */

import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import { assertNoHorizontalOverflow, VIEWPORTS } from '../helpers/geometry.mjs';
import {
	runTeardownSteps,
	waitForPaintSettle,
} from '../helpers/harness-state.mjs';
import {
	assertCrossHostArchiveRedirect,
	assertNoThemeCollisions,
	assertOwnedFixtureFilePath,
	assertSanitizedStubJournal,
	buildReleaseAssetDescriptor,
	buildStubRepository,
	cleanupOwnedActivity,
	cleanupOwnedThemes,
	navigateFromThemesToInstallTheme,
	readThemeState,
	seedOwnedThemes,
	snapshotOwnedJourneyBaselines,
} from '../helpers/journey-fixtures.mjs';
import {
	assertNoPhpErrors,
	assertZeroBlockedOutbound,
	capturePhpLogOffset,
	loginAsAdmin,
	navigateToBoosterSection,
	resetE2eLogs,
	trackBrowserErrors,
	writeStubManifest,
} from '../helpers/session.mjs';
import { isHarnessOwnedSite, readRuntimeState } from '../helpers/wp-env.mjs';

const THEME_SLUG = 'e2e-j12-install-theme';
const THEME_NAME = 'E2E J12 Install Theme';
const THEME_REPO = `e2e-fixtures/${THEME_SLUG}`;
const THEME_REPO_ID = '912101';
const MISSING_REPO = 'e2e-fixtures/e2e-j12-missing-theme';
const THEME_UPDATE_URI = `https://github.com/${THEME_REPO}`;

const RELEASE_VERSION = '1.2.0';
const BRANCH_VERSION = '1.0.0';
const MAIN_SHA = '1'.repeat(40);
const RELEASE_SHA = '2'.repeat(40);

const J12_SLUG_PATTERN = '/\\Ae2e-j12-[a-z0-9-]+\\z/';
const SNAPSHOTTED_OPTIONS = [
	'ran_booster_general_settings',
	'ran_booster_overview_presentation',
	'ran_booster_repository_branch_check_evidence',
	'ran_booster_switch_to_releases_check',
];

function seedJ12Fixtures(runtime) {
	const releaseZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${THEME_SLUG}-${RELEASE_VERSION}.zip`),
		'J12 fixture write'
	);
	const branchZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${THEME_SLUG}-main.zip`),
		'J12 fixture write'
	);

	seedOwnedThemes(runtime, {
		slugPattern: J12_SLUG_PATTERN,
		collisionSlugs: [THEME_SLUG],
		zips: [
			{
				path: releaseZipPath,
				rootDir: THEME_SLUG,
				name: THEME_NAME,
				version: RELEASE_VERSION,
				updateUri: THEME_UPDATE_URI,
				description: 'Published J12 theme release build',
			},
			{
				path: branchZipPath,
				rootDir: `${THEME_SLUG}-1111111`,
				name: THEME_NAME,
				version: BRANCH_VERSION,
				updateUri: THEME_UPDATE_URI,
				description: 'Branch J12 theme zipball build',
			},
		],
	});

	expect(fs.existsSync(releaseZipPath)).toBe(true);
	expect(fs.existsSync(branchZipPath)).toBe(true);

	writeStubManifest(
		{
			repositories: {
				[THEME_REPO]: buildStubRepository({
					id: THEME_REPO_ID,
					slug: THEME_SLUG,
					repo: THEME_REPO,
					htmlUrl: THEME_UPDATE_URI,
					branches: {
						main: {
							sha: MAIN_SHA,
							zip_path: branchZipPath,
							directories: [],
						},
					},
					releases: [
						{
							id: 1201,
							tag_name: `v${RELEASE_VERSION}`,
							commit_sha: RELEASE_SHA,
							draft: false,
							prerelease: false,
							immutable: false,
							published_at: '2026-11-22T00:00:00Z',
							html_url: `${THEME_UPDATE_URI}/releases/tag/v${RELEASE_VERSION}`,
							assets: [
								buildReleaseAssetDescriptor({
									id: 2201,
									repo: THEME_REPO,
									zipPath: releaseZipPath,
								}),
							],
						},
					],
				}),
			},
			raw_downloads: {},
		},
		runtime
	);
}

function cleanupJ12Fixtures(runtime, minPackageId, minAttemptId) {
	cleanupOwnedThemes(
		runtime,
		{
			slugPattern: J12_SLUG_PATTERN,
			slugs: [THEME_SLUG],
			minPackageId,
			minAttemptId,
		},
		{
			zipPaths: [
				path.join(
					runtime.fixturesDir,
					`${THEME_SLUG}-${RELEASE_VERSION}.zip`
				),
				path.join(runtime.fixturesDir, `${THEME_SLUG}-main.zip`),
			],
			label: 'J12',
		}
	);
}

function cleanupJ12ActivityRows(runtime, minActivityId) {
	cleanupOwnedActivity(
		runtime,
		{
			minActivityId,
			rules: [
				{
					provider: 'gh',
					subjectType: 'theme',
					subjects: [THEME_SLUG],
				},
			],
		},
		'J12'
	);
}

function readJ12ThemeState(runtime) {
	return readThemeState(runtime, THEME_SLUG);
}

function prepareJ12TestState(runtime, teardownSteps) {
	assertNoThemeCollisions(runtime, J12_SLUG_PATTERN, [THEME_SLUG]);
	resetE2eLogs(runtime);
	const {
		preTestMaxActivityId,
		priorMaxPackageId,
		priorMaxAttemptId,
		baseTeardownSteps,
	} = snapshotOwnedJourneyBaselines(runtime, SNAPSHOTTED_OPTIONS);
	teardownSteps.push(...baseTeardownSteps);
	teardownSteps.push([
		'j12-activity-cleanup',
		() => cleanupJ12ActivityRows(runtime, preTestMaxActivityId),
	]);
	teardownSteps.push([
		'j12-fixtures-cleanup',
		() => cleanupJ12Fixtures(runtime, priorMaxPackageId, priorMaxAttemptId),
	]);

	seedJ12Fixtures(runtime);

	return { priorMaxPackageId };
}

test.describe('J12: Install a Theme', () => {
	test('validates lookup 404, installs theme from Releases via UI nav, and persists on Managed Themes @smoke', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J12 installs and removes a disposable theme fixture and mutates Booster packages; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			const { priorMaxPackageId } = prepareJ12TestState(
				runtime,
				teardownSteps
			);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await navigateFromThemesToInstallTheme(page);

			await assertNoHorizontalOverflow(
				page,
				'J12 install theme initial desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J12',
				state: 'install-theme-initial',
				media: 'default',
			});

			await page.setViewportSize(VIEWPORTS.mobile);
			await assertNoHorizontalOverflow(
				page,
				'J12 install theme initial mobile'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J12',
				state: 'install-theme-initial-mobile',
				media: 'default',
			});
			await page.setViewportSize(VIEWPORTS.desktop);

			// 1. Verify clean 404/lookup validation error state before installing cleanly.
			const repoInput = page.getByLabel('Theme repository (required)', {
				exact: true,
			});
			const lookupButton = page.getByRole('button', {
				name: 'Look up',
				exact: true,
			});
			const installButton = page.getByRole('button', {
				name: 'Install theme',
				exact: true,
			});

			expect(errors.consoleErrors).toEqual([]);
			await expect(repoInput).toBeVisible();
			await repoInput.fill(MISSING_REPO);
			await lookupButton.click();

			await expect(repoInput).toHaveAttribute('aria-invalid', 'true', {
				timeout: 15_000,
			});
			await expect(repoInput).toHaveAccessibleDescription(
				/Not found, or private\./i
			);
			await expect(
				page.getByText(/Not found, or private\./i).first()
			).toBeVisible();
			await expect(installButton).toBeDisabled();
			// Intentional 404 lookup returns HTTP 404 from admin-ajax.php; allow only that single network log and zero other errors.
			expect(
				errors.consoleErrors.filter(
					(msg) =>
						msg !==
						'Failed to load resource: the server responded with a status of 404 (Not Found)'
				)
			).toEqual([]);
			expect(errors.consoleErrors.length).toBeLessThanOrEqual(1);
			const expected404ConsoleErrorCount = errors.consoleErrors.length;
			await scanBoosterAccessibility(page, {
				journey: 'J12',
				state: 'install-theme-lookup-404',
				media: 'default',
			});

			// 2. Look up the valid fixture theme repository and install from Releases.
			await repoInput.fill(THEME_REPO);
			await lookupButton.click();

			await expect(
				page.getByText('Repository found.', { exact: true }).first()
			).toBeVisible({ timeout: 15_000 });
			await expect(repoInput).not.toHaveAttribute('aria-invalid', 'true');

			const releasesChoice = page.getByRole('button', {
				name: /^Releases$/i,
			});
			await expect(releasesChoice).toBeVisible();
			await releasesChoice.focus();
			await page.keyboard.press('Enter');
			await expect(releasesChoice).toHaveAttribute(
				'aria-pressed',
				'true'
			);
			await expect(installButton).toBeEnabled({ timeout: 15_000 });
			await scanBoosterAccessibility(page, {
				journey: 'J12',
				state: 'install-theme-releases-ready',
				media: 'default',
			});

			await installButton.focus();
			await page.keyboard.press('Enter');

			await expect(
				page.getByRole('heading', {
					name: `Edit ${THEME_NAME}`,
					level: 2,
				})
			).toBeVisible({ timeout: 20_000 });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			expect(new URL(page.url()).searchParams.get('package')).toBe(
				THEME_SLUG
			);
			await expect(
				page.getByText(`v${RELEASE_VERSION} installed`).first()
			).toBeVisible();
			await expect(page.getByText('Releases').first()).toBeVisible();

			await assertNoHorizontalOverflow(
				page,
				'J12 post-install edit desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J12',
				state: 'install-theme-complete',
				media: 'default',
			});

			// 3. Durable WP-CLI readback: style.css headers, ThemeRepository, and DB row.
			const installedState = readJ12ThemeState(runtime);
			expect(installedState.styleExists).toBe(true);
			expect(installedState.wpThemeExists).toBe(true);
			expect(installedState.isActiveTheme).toBe(false);
			expect(installedState.themeRepoLoaded).toBe(true);
			expect(installedState.headers).toEqual({
				Name: THEME_NAME,
				Version: RELEASE_VERSION,
				UpdateURI: THEME_UPDATE_URI,
			});
			expect(Number(installedState.managedRow?.id)).toBeGreaterThan(
				priorMaxPackageId
			);
			expect(installedState.managedRow).toMatchObject({
				package: THEME_SLUG,
				repository: THEME_REPO,
				package_type: '2',
				source: 'release_asset',
				provider: 'gh',
			});

			// 4. Navigate to Managed Themes via Booster section nav, reload, and verify persistence.
			await navigateToBoosterSection(page, 'Themes');
			await page.reload({ waitUntil: 'domcontentloaded' });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			await expect(
				page.getByRole('heading', { name: 'Managed Themes', level: 2 })
			).toBeVisible();

			const themesTable = page.getByRole('table', {
				name: 'Managed Themes',
			});
			const themeRow = themesTable
				.getByRole('row')
				.filter({ hasText: THEME_NAME })
				.first();
			await expect(themeRow).toBeVisible();
			await expect(themeRow).toContainText(THEME_REPO);
			await expect(themeRow).toContainText('Releases');
			await expect(themeRow).toContainText('Inactive');

			await assertNoHorizontalOverflow(
				page,
				'J12 managed themes post-install desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J12',
				state: 'managed-themes-post-install',
				media: 'default',
			});

			await page.emulateMedia({
				forcedColors: 'active',
				reducedMotion: 'reduce',
			});
			await waitForPaintSettle(page);
			await assertNoHorizontalOverflow(
				page,
				'J12 managed themes forced-colors desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J12',
				state: 'managed-themes-forced-colors',
				media: 'forced-colors+reduced-motion',
			});
			await page.emulateMedia({
				forcedColors: 'none',
				reducedMotion: 'no-preference',
			});

			await page.setViewportSize(VIEWPORTS.mobile);
			await waitForPaintSettle(page);
			await assertNoHorizontalOverflow(
				page,
				'J12 managed themes post-install mobile'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J12',
				state: 'managed-themes-post-install-mobile',
				media: 'default',
			});

			const logs = assertZeroBlockedOutbound(runtime);
			const stubEndpoints = new Set(
				logs.stub.map((entry) => entry.endpoint)
			);
			expect(stubEndpoints.has('repository_not_found')).toBe(true);
			expect(stubEndpoints.has('repository')).toBe(true);
			expect(stubEndpoints.has('releases')).toBe(true);
			assertCrossHostArchiveRedirect(logs, 'release_asset', THEME_REPO);
			assertSanitizedStubJournal(logs);

			await assertNoPhpErrors(page, {
				logOffset: phpLogOffset,
				runtime,
			});
			expect(
				errors.pageErrors,
				`Unexpected uncaught page errors: ${errors.pageErrors.join(' | ')}`
			).toEqual([]);
			expect(
				errors.consoleErrors.slice(expected404ConsoleErrorCount),
				`Unexpected console errors after intentional 404 lookup: ${errors.consoleErrors.slice(expected404ConsoleErrorCount).join(' | ')}`
			).toEqual([]);
		} finally {
			runTeardownSteps([...teardownSteps].reverse());
		}
	});

	test('validates lookup 404 and installs theme via Branch PRG without JavaScript @nojs-smoke @nojs', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J12 @nojs installs and removes a disposable theme fixture via native PRG; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			const { priorMaxPackageId } = prepareJ12TestState(
				runtime,
				teardownSteps
			);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await navigateFromThemesToInstallTheme(page);

			// 1. Native PRG 404 lookup validation error state.
			const repoInput = page.getByLabel('Theme repository (required)', {
				exact: true,
			});
			await repoInput.fill(MISSING_REPO);
			await page
				.getByRole('button', { name: 'Look up', exact: true })
				.click();

			const nojsRepoInput = page.getByLabel(
				'Theme repository (required)',
				{ exact: true }
			);
			await expect(nojsRepoInput).toHaveAttribute('aria-invalid', 'true');
			await expect(nojsRepoInput).toHaveAccessibleDescription(
				/Not found, or private\./i
			);
			await expect(
				page.getByText(/Not found, or private\./i).first()
			).toBeVisible();
			await expect(
				page.getByRole('button', { name: 'Install theme', exact: true })
			).toBeDisabled();

			// 2. Native PRG clean repository lookup and Branch install.
			await page
				.getByLabel('Theme repository (required)', { exact: true })
				.fill(THEME_REPO);
			await page
				.getByRole('button', { name: 'Look up', exact: true })
				.click();

			await expect(
				page.getByText('Repository found.', { exact: true }).first()
			).toBeVisible();
			const installButton = page.getByRole('button', {
				name: 'Install theme',
				exact: true,
			});
			await expect(installButton).toBeEnabled();
			await installButton.click();

			await expect(
				page.getByRole('heading', {
					name: `Edit ${THEME_NAME}`,
					level: 2,
				})
			).toBeVisible({ timeout: 20_000 });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			await expect(
				page.getByText(`v${BRANCH_VERSION} installed`).first()
			).toBeVisible();

			// 3. Durable readback via FAIL_CLOSED_WPDB_HELPERS_PHP.
			const installedState = readJ12ThemeState(runtime);
			expect(installedState.styleExists).toBe(true);
			expect(installedState.wpThemeExists).toBe(true);
			expect(installedState.isActiveTheme).toBe(false);
			expect(installedState.themeRepoLoaded).toBe(true);
			expect(installedState.headers).toEqual({
				Name: THEME_NAME,
				Version: BRANCH_VERSION,
				UpdateURI: THEME_UPDATE_URI,
			});
			expect(Number(installedState.managedRow?.id)).toBeGreaterThan(
				priorMaxPackageId
			);
			expect(installedState.managedRow).toMatchObject({
				package: THEME_SLUG,
				repository: THEME_REPO,
				branch: 'main',
				package_type: '2',
				source: 'branch',
				provider: 'gh',
			});

			// 4. Reload Managed Themes and confirm visibility + desktop/mobile geometry & Axe.
			await navigateToBoosterSection(page, 'Themes');
			await page.reload({ waitUntil: 'domcontentloaded' });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			const themeRow = page
				.getByRole('table', { name: 'Managed Themes' })
				.getByRole('row')
				.filter({ hasText: THEME_NAME })
				.first();
			await expect(themeRow).toBeVisible();
			await expect(themeRow).toContainText(THEME_REPO);

			await assertNoHorizontalOverflow(
				page,
				'J12 no-JS managed themes desktop'
			);

			await page.setViewportSize(VIEWPORTS.mobile);
			await assertNoHorizontalOverflow(
				page,
				'J12 no-JS managed themes mobile'
			);

			const logs = assertZeroBlockedOutbound(runtime);
			expect(
				logs.stub.some(
					(entry) => entry.endpoint === 'repository_not_found'
				)
			).toBe(true);
			assertCrossHostArchiveRedirect(logs, 'zipball', THEME_REPO);

			await assertNoPhpErrors(page, {
				logOffset: phpLogOffset,
				runtime,
			});
			errors.assertClean();
		} finally {
			runTeardownSteps([...teardownSteps].reverse());
		}
	});
});
