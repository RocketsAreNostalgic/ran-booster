/**
 * Targeted Theme Journey J13: Connect an Installed Theme & Working-Copy Guard (#1046).
 *
 * Full-suite journey (non-smoke) plus a dedicated `@nojs` native-PRG variant.
 * Both variants seed two unmanaged theme directories inside
 * `WP_CONTENT_DIR/themes/`, connect them through Booster's UI, and verify
 * `wp_ran_booster_packages` (`package_type = 2`) and disk invariants, so both
 * are strictly gated to a fresh harness-owned self-bootstrapped site
 * (`isHarnessOwnedSite(runtime)`).
 *
 * Verifies:
 * - Model 2 replace-files-and-connect on an unmanaged installed theme
 *   (`v1.0.0 -> v2.0.0`): confirmation dialog Escape cancellation with focus
 *   return, consent-gated replacement, `style.css` header & disk file
 *   replacement verification, reload persistence, and durable DB readback.
 * - `.git` working-copy link-only guard on a second unmanaged installed theme:
 *   working-copy notice, `Updates` locked to `Disabled`, direct `Connect theme`
 *   without overwriting files, byte-identical `style.css` and intact `.git/`
 *   directory on disk, zero zipball fetches for the working copy, and
 *   `Working copy` + `Disabled` state on Managed Themes (`page=ran-booster-themes`).
 * - Strict `javaScriptEnabled: false` `@nojs` PRG parity for both Model 2
 *   replace-files-and-connect and `.git` link-only connect.
 * - Scoped Axe WCAG 2.2 AA scans (`RAN_E2E_AXE_MODE=enforce`) at desktop
 *   (`1280x800`), mobile (`390x844`), and `forcedColors: 'active'` +
 *   `reducedMotion: 'reduce'`, zero horizontal overflow, zero blocked outbound
 *   WordPress HTTP API calls, and zero console/page/PHP errors.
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
	assertNoThemeCollisions,
	assertOwnedFixtureFilePath,
	assertSanitizedStubJournal,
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

const REPLACE_SLUG = 'e2e-j13-replace-theme';
const REPLACE_NAME = 'E2E J13 Replace Theme';
const REPLACE_REPO = `e2e-fixtures/${REPLACE_SLUG}`;
const REPLACE_REPO_ID = '913101';
const REPLACE_UPDATE_URI = `https://github.com/${REPLACE_REPO}`;

const WC_SLUG = 'e2e-j13-working-copy-theme';
const WC_NAME = 'E2E J13 Working Copy Theme';
const WC_REPO = `e2e-fixtures/${WC_SLUG}`;
const WC_REPO_ID = '913102';
const WC_UPDATE_URI = `https://github.com/${WC_REPO}`;

const REPLACE_SHA = '3'.repeat(40);
const REPLACE_OLDER_SHA = '5'.repeat(40);
const WC_SHA = '4'.repeat(40);
const WC_GIT_HEAD = 'ref: refs/heads/main\n';

const REPLACE_OLDER_STYLE_CSS = [
	'/*',
	`Theme Name: ${REPLACE_NAME}`,
	'Version: 0.5.0',
	'Requires at least: 7.0',
	'Requires PHP: 8.3',
	`Update URI: ${REPLACE_UPDATE_URI}`,
	'Description: Older J13 v0.5.0 branch theme',
	'*/',
	'/* E2E-J13-REMOTE-OLDER-SENTINEL */',
	'',
].join('\n');

const REPLACE_LOCAL_STYLE_CSS = [
	'/*',
	`Theme Name: ${REPLACE_NAME}`,
	'Version: 1.0.0',
	'Requires at least: 7.0',
	'Requires PHP: 8.3',
	`Update URI: ${REPLACE_UPDATE_URI}`,
	'Description: Unmanaged local J13 v1.0.0 theme',
	'*/',
	'/* E2E-J13-LOCAL-V1-SENTINEL */',
	'',
].join('\n');

const REPLACE_REMOTE_STYLE_CSS = [
	'/*',
	`Theme Name: ${REPLACE_NAME}`,
	'Version: 2.0.0',
	'Requires at least: 7.0',
	'Requires PHP: 8.3',
	`Update URI: ${REPLACE_UPDATE_URI}`,
	'Description: Replaced J13 v2.0.0 branch theme',
	'*/',
	'/* E2E-J13-REMOTE-V2-SENTINEL */',
	'',
].join('\n');

const WC_LOCAL_STYLE_CSS = [
	'/*',
	`Theme Name: ${WC_NAME}`,
	'Version: 1.0.0',
	'Requires at least: 7.0',
	'Requires PHP: 8.3',
	`Update URI: ${WC_UPDATE_URI}`,
	'Description: Unmanaged J13 .git working-copy theme (must stay untouched)',
	'*/',
	'/* E2E-J13-WORKING-COPY-SENTINEL */',
	'',
].join('\n');

const WC_REMOTE_STYLE_CSS = [
	'/*',
	`Theme Name: ${WC_NAME}`,
	'Version: 2.0.0',
	'Requires at least: 7.0',
	'Requires PHP: 8.3',
	`Update URI: ${WC_UPDATE_URI}`,
	'Description: Remote build that must never overwrite a .git working copy',
	'*/',
	'/* E2E-J13-UNEXPECTED-OVERWRITE */',
	'',
].join('\n');

const J13_SLUG_PATTERN = '/\\Ae2e-j13-[a-z0-9-]+\\z/';
const SNAPSHOTTED_OPTIONS = [
	'ran_booster_general_settings',
	'ran_booster_overview_presentation',
	'ran_booster_repository_branch_check_evidence',
];

function seedJ13Fixtures(runtime) {
	const replaceZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${REPLACE_SLUG}-v2.zip`),
		'J13 fixture write'
	);
	const replaceOlderZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${REPLACE_SLUG}-v05.zip`),
		'J13 fixture write'
	);
	const wcZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${WC_SLUG}-v2.zip`),
		'J13 fixture write'
	);

	seedOwnedThemes(runtime, {
		slugPattern: J13_SLUG_PATTERN,
		collisionSlugs: [REPLACE_SLUG, WC_SLUG],
		themes: [
			{ slug: REPLACE_SLUG, styleCss: REPLACE_LOCAL_STYLE_CSS },
			{
				slug: WC_SLUG,
				styleCss: WC_LOCAL_STYLE_CSS,
				gitHead: WC_GIT_HEAD,
			},
		],
		zips: [
			{
				path: replaceZipPath,
				rootDir: `${REPLACE_SLUG}-3333333`,
				styleCss: REPLACE_REMOTE_STYLE_CSS,
			},
			{
				path: replaceOlderZipPath,
				rootDir: `${REPLACE_SLUG}-5555555`,
				styleCss: REPLACE_OLDER_STYLE_CSS,
			},
			{
				path: wcZipPath,
				rootDir: `${WC_SLUG}-4444444`,
				styleCss: WC_REMOTE_STYLE_CSS,
			},
		],
	});

	expect(fs.existsSync(replaceZipPath)).toBe(true);
	expect(fs.existsSync(replaceOlderZipPath)).toBe(true);
	expect(fs.existsSync(wcZipPath)).toBe(true);

	writeStubManifest(
		{
			repositories: {
				[REPLACE_REPO]: buildStubRepository({
					id: REPLACE_REPO_ID,
					slug: REPLACE_SLUG,
					repo: REPLACE_REPO,
					htmlUrl: REPLACE_UPDATE_URI,
					branches: {
						main: {
							sha: REPLACE_SHA,
							zip_path: replaceZipPath,
							directories: [],
						},
						older: {
							sha: REPLACE_OLDER_SHA,
							zip_path: replaceOlderZipPath,
							directories: [],
						},
					},
				}),
				[WC_REPO]: buildStubRepository({
					id: WC_REPO_ID,
					slug: WC_SLUG,
					repo: WC_REPO,
					htmlUrl: WC_UPDATE_URI,
					branches: {
						main: {
							sha: WC_SHA,
							zip_path: wcZipPath,
							directories: [],
						},
					},
				}),
			},
			raw_downloads: {},
		},
		runtime
	);
}

function cleanupJ13Fixtures(runtime, minPackageId, minAttemptId) {
	cleanupOwnedThemes(
		runtime,
		{
			slugPattern: J13_SLUG_PATTERN,
			slugs: [REPLACE_SLUG, WC_SLUG],
			minPackageId,
			minAttemptId,
		},
		{
			zipPaths: [
				path.join(runtime.fixturesDir, `${REPLACE_SLUG}-v2.zip`),
				path.join(runtime.fixturesDir, `${REPLACE_SLUG}-v05.zip`),
				path.join(runtime.fixturesDir, `${WC_SLUG}-v2.zip`),
			],
			label: 'J13',
		}
	);
}

function cleanupJ13ActivityRows(runtime, minActivityId) {
	cleanupOwnedActivity(
		runtime,
		{
			minActivityId,
			rules: [
				{
					provider: 'gh',
					subjectType: 'theme',
					subjects: [REPLACE_SLUG, WC_SLUG],
				},
			],
		},
		'J13'
	);
}

function readJ13ThemeState(runtime, slug) {
	return readThemeState(runtime, slug);
}

function prepareJ13TestState(runtime, teardownSteps) {
	assertNoThemeCollisions(runtime, J13_SLUG_PATTERN, [REPLACE_SLUG, WC_SLUG]);
	resetE2eLogs(runtime);
	const {
		preTestMaxActivityId,
		priorMaxPackageId,
		priorMaxAttemptId,
		baseTeardownSteps,
	} = snapshotOwnedJourneyBaselines(runtime, SNAPSHOTTED_OPTIONS);
	teardownSteps.push(...baseTeardownSteps);
	teardownSteps.push([
		'j13-activity-cleanup',
		() => cleanupJ13ActivityRows(runtime, preTestMaxActivityId),
	]);
	teardownSteps.push([
		'j13-fixtures-cleanup',
		() => cleanupJ13Fixtures(runtime, priorMaxPackageId, priorMaxAttemptId),
	]);

	seedJ13Fixtures(runtime);

	return { priorMaxPackageId };
}

test.describe('J13: Connect an Installed Theme & Working-Copy Guard', () => {
	test('connects normal theme with Model 2 file replacement and links .git working copy without touching files @smoke', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J13 seeds and removes unmanaged theme directories and mutates Booster packages; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			const { priorMaxPackageId } = prepareJ13TestState(
				runtime,
				teardownSteps
			);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await navigateFromThemesToInstallTheme(page);

			// 1. Model 2 replace-files-and-connect for unmanaged Theme A (v1.0.0 -> v2.0.0).
			const connectSelect = page.getByLabel(
				'Connect an installed theme',
				{ exact: true }
			);
			const repoInput = page.getByLabel('Theme repository (required)', {
				exact: true,
			});
			const lookupButton = page.getByRole('button', {
				name: 'Look up',
				exact: true,
			});

			await expect(connectSelect).toBeVisible();
			await connectSelect.selectOption(REPLACE_SLUG);
			await expect(repoInput).toHaveValue(REPLACE_REPO);

			await lookupButton.click();
			await expect(
				page.getByText('Repository found.', { exact: true }).first()
			).toBeVisible({ timeout: 15_000 });

			const replaceConnectButton = page.getByRole('button', {
				name: 'Replace files and connect',
				exact: true,
			});
			await expect(replaceConnectButton).toBeEnabled();

			await assertNoHorizontalOverflow(
				page,
				'J13 connect replace-ready desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J13',
				state: 'connect-replace-ready',
				media: 'default',
			});

			await page.setViewportSize(VIEWPORTS.mobile);
			await assertNoHorizontalOverflow(
				page,
				'J13 connect replace-ready mobile'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J13',
				state: 'connect-replace-ready-mobile',
				media: 'default',
			});
			await page.setViewportSize(VIEWPORTS.desktop);

			// Open consent dialog, scan with Axe, verify Escape cancellation returns focus.
			await replaceConnectButton.click();
			const replaceDialog = page.getByRole('dialog', {
				name: 'Connect installed theme',
			});
			await expect(replaceDialog).toBeVisible();
			await expect(
				replaceDialog.locator(
					'#ran-booster-connect-branch-form[data-ran-booster-suppresses-leave-guard]'
				)
			).toHaveCount(1);
			await expect(replaceDialog).toContainText(
				`Replace the files of ${REPLACE_NAME}?`
			);
			await scanBoosterAccessibility(page, {
				journey: 'J13',
				state: 'connect-replace-dialog',
				media: 'default',
			});

			await page.keyboard.press('Escape');
			await expect(replaceDialog).toHaveCount(0);
			await expect(replaceConnectButton).toBeFocused();

			// Verify older-branch 409 over HTMX tears down the dialog, focuses confirm_older, and shows zero false "settings changed" error.
			const branchDisclosure = page.locator(
				'[data-ran-booster-ui-disclosure="package-branch-advanced"]'
			);
			await branchDisclosure.getByRole('button').first().click();
			const branchInput = page.getByLabel('Repository branch', {
				exact: true,
			});
			await branchInput.fill('older');
			await replaceConnectButton.click();
			await expect(replaceDialog).toBeVisible();
			await replaceDialog
				.getByRole('checkbox', {
					name: 'I understand this will replace the installed files.',
				})
				.check();
			await replaceDialog
				.getByRole('button', {
					name: 'Replace files and connect',
					exact: true,
				})
				.click();
			const olderBlock = page.locator('[data-ran-booster-connect-older]');
			await expect(olderBlock).toBeVisible({ timeout: 15_000 });
			await expect(replaceDialog).toHaveCount(0);
			await expect(page.locator('#wpwrap')).not.toHaveAttribute(
				'inert',
				/.*/
			);
			await expect(
				olderBlock.locator('input[name="ran_booster[confirm_older]"]')
			).toBeFocused();
			await expect(
				page.locator('#ran-booster-package-mutation-error')
			).toBeHidden();
			await expect(page.locator('#wpbody-content')).not.toContainText(
				'Package settings changed before this request'
			);

			// Pivot cleanly back to fresh Connect state on main (v2.0.0), verify consent gating, and confirm replacement.
			await page.goto(page.url(), { waitUntil: 'domcontentloaded' });
			await page
				.getByRole('button', { name: 'Look up', exact: true })
				.click();
			await expect(
				page.getByText('Repository found.', { exact: true }).first()
			).toBeVisible({ timeout: 15_000 });
			await replaceConnectButton.click();
			await expect(replaceDialog).toBeVisible();
			const dialogConfirmButton = replaceDialog.getByRole('button', {
				name: 'Replace files and connect',
				exact: true,
			});
			const dialogConsentCheckbox = replaceDialog.getByRole('checkbox', {
				name: 'I understand this will replace the installed files.',
			});
			await expect(dialogConfirmButton).toBeDisabled();
			await dialogConsentCheckbox.check();
			await expect(dialogConfirmButton).toBeEnabled();
			await dialogConfirmButton.click();

			await expect(
				page.getByRole('heading', {
					name: `Edit ${REPLACE_NAME}`,
					level: 2,
				})
			).toBeVisible({ timeout: 20_000 });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			await expect(
				page.getByText('v2.0.0 installed').first()
			).toBeVisible();

			await page.reload({ waitUntil: 'domcontentloaded' });
			await expect(
				page.getByRole('heading', {
					name: `Edit ${REPLACE_NAME}`,
					level: 2,
				})
			).toBeVisible();
			await expect(
				page.getByText('v2.0.0 installed').first()
			).toBeVisible();

			const replacedState = readJ13ThemeState(runtime, REPLACE_SLUG);
			expect(Number(replacedState.managedRow?.id)).toBeGreaterThan(
				priorMaxPackageId
			);
			expect(replacedState.managedRow).toMatchObject({
				package: REPLACE_SLUG,
				repository: REPLACE_REPO,
				branch: 'main',
				package_type: '2',
				source: 'branch',
				provider: 'gh',
				deployment_policy: 'manual',
			});
			expect(replacedState.headers).toEqual({
				Name: REPLACE_NAME,
				Version: '2.0.0',
				UpdateURI: REPLACE_UPDATE_URI,
			});
			expect(replacedState.styleContent).toContain(
				'E2E-J13-REMOTE-V2-SENTINEL'
			);
			expect(replacedState.styleContent).not.toContain(
				'E2E-J13-LOCAL-V1-SENTINEL'
			);

			// 2. Navigate back to Install New Theme via UI link and connect .git working-copy Theme B link-only.
			await page
				.getByRole('link', {
					name: 'Install another theme',
					exact: true,
				})
				.click();
			await expect(
				page.getByRole('heading', {
					name: 'Install new theme',
					level: 2,
				})
			).toBeVisible();
			await page.waitForLoadState('load');

			const wcConnectSelect = page.getByLabel(
				'Connect an installed theme',
				{ exact: true }
			);
			const wcRepoInput = page.getByLabel('Theme repository (required)', {
				exact: true,
			});
			await wcConnectSelect.selectOption(WC_SLUG);
			await expect(wcRepoInput).toHaveValue(WC_REPO);

			await expect(
				page.getByText(
					'This theme is a working copy (.git). Booster will connect it without changing its files, with Updates set to Disabled.'
				)
			).toBeVisible();
			const updatesSelect = page.getByRole('combobox', {
				name: 'Updates',
				exact: true,
			});
			await expect(updatesSelect).toHaveValue('disabled');
			await expect(updatesSelect).toBeDisabled();

			await expect(
				page.getByText('Repository found.', { exact: true }).first()
			).toBeVisible({ timeout: 15_000 });

			const connectWorkingCopyButton = page.getByRole('button', {
				name: 'Connect theme',
				exact: true,
			});
			await expect(connectWorkingCopyButton).toBeEnabled();
			await scanBoosterAccessibility(page, {
				journey: 'J13',
				state: 'connect-working-copy-ready',
				media: 'default',
			});

			await connectWorkingCopyButton.click();

			const wcConfirmDialog = page.getByRole('dialog', {
				name: `Connect ${WC_NAME} without changing files?`,
			});
			await expect(wcConfirmDialog).toBeVisible({ timeout: 15_000 });
			await expect(
				wcConfirmDialog.locator('[data-ran-booster-transition-card]')
			).toContainText('Working copy (.git)');
			await expect(wcConfirmDialog).toContainText('Updates: Disabled');
			await wcConfirmDialog
				.getByRole('button', { name: 'Connect theme', exact: true })
				.click();

			await expect(
				page.getByRole('heading', {
					name: `Edit ${WC_NAME}`,
					level: 2,
				})
			).toBeVisible({ timeout: 20_000 });
			await expect(
				page.getByText('Working copy', { exact: true }).first()
			).toBeVisible();
			await expect(
				page.getByText('v1.0.0 installed').first()
			).toBeVisible();
			await expect(
				page.getByRole('combobox', { name: 'Updates', exact: true })
			).toHaveValue('disabled');
			await expect(
				page.getByRole('button', { name: 'Reinstall', exact: true })
			).toBeDisabled();

			// Durable readback proves Theme B linked with Updates: Disabled and ZERO disk mutation.
			const wcState = readJ13ThemeState(runtime, WC_SLUG);
			expect(Number(wcState.managedRow?.id)).toBeGreaterThan(
				priorMaxPackageId
			);
			expect(wcState.managedRow).toMatchObject({
				package: WC_SLUG,
				repository: WC_REPO,
				branch: 'main',
				package_type: '2',
				source: 'branch',
				provider: 'gh',
				deployment_policy: 'disabled',
			});
			expect(wcState.headers).toEqual({
				Name: WC_NAME,
				Version: '1.0.0',
				UpdateURI: WC_UPDATE_URI,
			});
			expect(wcState.styleContent).toBe(WC_LOCAL_STYLE_CSS);
			expect(wcState.gitDirExists).toBe(true);
			expect(wcState.gitHeadContent).toBe(WC_GIT_HEAD);

			// 3. Verify both themes appear on Managed Themes after reload + forced-colors/mobile scans.
			await navigateToBoosterSection(page, 'Themes');
			await page.reload({ waitUntil: 'domcontentloaded' });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			const themesTable = page.getByRole('table', {
				name: 'Managed Themes',
			});
			const replaceRow = themesTable
				.getByRole('row')
				.filter({ hasText: REPLACE_NAME })
				.first();
			const wcRow = themesTable
				.getByRole('row')
				.filter({ hasText: WC_NAME })
				.first();
			await expect(replaceRow).toBeVisible();
			await expect(replaceRow).toContainText('Manual');
			await expect(wcRow).toBeVisible();
			await expect(wcRow).toContainText('Working copy');
			await expect(wcRow).toContainText('Disabled');

			await assertNoHorizontalOverflow(
				page,
				'J13 managed themes post-connect desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J13',
				state: 'managed-themes-post-connect',
				media: 'default',
			});

			await page.emulateMedia({
				forcedColors: 'active',
				reducedMotion: 'reduce',
			});
			await waitForPaintSettle(page);
			await assertNoHorizontalOverflow(
				page,
				'J13 managed themes forced-colors desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J13',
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
				'J13 managed themes post-connect mobile'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J13',
				state: 'managed-themes-post-connect-mobile',
				media: 'default',
			});

			const logs = assertZeroBlockedOutbound(runtime);
			expect(
				logs.stub.some(
					(entry) =>
						entry.endpoint === 'zipball' &&
						entry.fixture === REPLACE_REPO
				)
			).toBe(true);
			expect(
				logs.stub.some(
					(entry) =>
						(entry.endpoint === 'zipball' ||
							entry.endpoint === 'zipball_not_found') &&
						entry.fixture === WC_REPO
				)
			).toBe(false);
			assertSanitizedStubJournal(logs);

			await assertNoPhpErrors(page, {
				logOffset: phpLogOffset,
				runtime,
			});
			expect(
				errors.pageErrors,
				'No uncaught page errors during J13 Connect journey'
			).toEqual([]);
			expect(
				errors.consoleErrors.filter(
					(line) => !/status of 409/i.test(line)
				),
				'No unexpected console errors beyond the intentional older-version 409 check'
			).toEqual([]);
		} finally {
			runTeardownSteps([...teardownSteps].reverse());
		}
	});

	test('connects replace-files theme and .git working-copy theme via native PRG without JavaScript @nojs-smoke @nojs', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J13 @nojs connects unmanaged theme fixtures via native PRG; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			const { priorMaxPackageId } = prepareJ13TestState(
				runtime,
				teardownSteps
			);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await navigateFromThemesToInstallTheme(page);

			// 1. Model 2 replace-files-and-connect via native PRG.
			await page
				.getByLabel('Connect an installed theme', { exact: true })
				.selectOption(REPLACE_SLUG);
			await page
				.getByLabel('Theme repository (required)', { exact: true })
				.fill(REPLACE_REPO);
			await page
				.getByRole('button', { name: 'Look up', exact: true })
				.click();

			await expect(
				page.getByText('Repository found.', { exact: true }).first()
			).toBeVisible();
			const inlineConsent = page.getByRole('checkbox', {
				name: 'I understand this will replace the installed files.',
			});
			await expect(inlineConsent).toBeVisible();
			await expect(inlineConsent).not.toBeChecked();

			// Submitting Model 2 replacement without checking consent must be refused cleanly.
			await page
				.getByRole('button', {
					name: 'Replace files and connect',
					exact: true,
				})
				.click();
			await expect(
				page
					.getByText(
						'Confirm that Booster should replace the installed files. No files were changed.'
					)
					.first()
			).toBeVisible();
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes-create'
			);
			const refusedState = readJ13ThemeState(runtime, REPLACE_SLUG);
			expect(refusedState.managedRow).toBeNull();
			expect(refusedState.headers.Version).toBe('1.0.0');
			expect(refusedState.styleContent).toBe(REPLACE_LOCAL_STYLE_CSS);
			// Intentional HTTP 400 refusal on the unchecked native POST may emit one browser network console log.
			expect(
				errors.consoleErrors.filter(
					(msg) =>
						msg !==
						'Failed to load resource: the server responded with a status of 400 (Bad Request)'
				)
			).toEqual([]);
			expect(errors.consoleErrors.length).toBeLessThanOrEqual(1);
			const expected400ConsoleErrorCount = errors.consoleErrors.length;

			// Now check consent, submit, and verify reload persistence.
			const retryConsent = page.getByRole('checkbox', {
				name: 'I understand this will replace the installed files.',
			});
			await expect(retryConsent).toBeVisible();
			await retryConsent.check();
			await page
				.getByRole('button', {
					name: 'Replace files and connect',
					exact: true,
				})
				.click();

			await expect(
				page.getByRole('heading', {
					name: `Edit ${REPLACE_NAME}`,
					level: 2,
				})
			).toBeVisible({ timeout: 20_000 });
			await expect(
				page.getByText('v2.0.0 installed').first()
			).toBeVisible();

			await page.reload({ waitUntil: 'domcontentloaded' });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			await expect(
				page.getByRole('heading', {
					name: `Edit ${REPLACE_NAME}`,
					level: 2,
				})
			).toBeVisible();
			await expect(
				page.getByText('v2.0.0 installed').first()
			).toBeVisible();

			const replacedState = readJ13ThemeState(runtime, REPLACE_SLUG);
			expect(Number(replacedState.managedRow?.id)).toBeGreaterThan(
				priorMaxPackageId
			);
			expect(replacedState.headers.Version).toBe('2.0.0');
			expect(replacedState.styleContent).toContain(
				'E2E-J13-REMOTE-V2-SENTINEL'
			);
			expect(replacedState.styleContent).not.toContain(
				'E2E-J13-LOCAL-V1-SENTINEL'
			);

			// 2. Link-only .git working-copy connect via native PRG.
			await page
				.getByRole('link', {
					name: 'Install another theme',
					exact: true,
				})
				.click();
			await expect(
				page.getByRole('heading', {
					name: 'Install new theme',
					level: 2,
				})
			).toBeVisible();

			await page
				.getByLabel('Connect an installed theme', { exact: true })
				.selectOption(WC_SLUG);
			await page
				.getByLabel('Theme repository (required)', { exact: true })
				.fill(WC_REPO);
			await page
				.getByRole('button', { name: 'Look up', exact: true })
				.click();

			await expect(
				page.getByText(
					'This theme is a working copy (.git). Booster will connect it without changing its files, with Updates set to Disabled.'
				)
			).toBeVisible();
			await page
				.getByRole('button', { name: 'Connect theme', exact: true })
				.click();

			await expect(
				page.getByRole('heading', {
					name: `Edit ${WC_NAME}`,
					level: 2,
				})
			).toBeVisible({ timeout: 20_000 });
			await expect(
				page.getByText('Working copy', { exact: true }).first()
			).toBeVisible();

			const wcState = readJ13ThemeState(runtime, WC_SLUG);
			expect(wcState.managedRow).toMatchObject({
				package: WC_SLUG,
				package_type: '2',
				deployment_policy: 'disabled',
			});
			expect(wcState.styleContent).toBe(WC_LOCAL_STYLE_CSS);
			expect(wcState.gitDirExists).toBe(true);
			expect(wcState.gitHeadContent).toBe(WC_GIT_HEAD);

			await navigateToBoosterSection(page, 'Themes');
			await page.reload({ waitUntil: 'domcontentloaded' });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			await expect(
				page.getByRole('heading', { name: 'Managed Themes', level: 2 })
			).toBeVisible();
			const nojsThemesTable = page.getByRole('table', {
				name: 'Managed Themes',
			});
			const nojsReplaceRow = nojsThemesTable
				.getByRole('row')
				.filter({ hasText: REPLACE_NAME })
				.first();
			const nojsWcRow = nojsThemesTable
				.getByRole('row')
				.filter({ hasText: WC_NAME })
				.first();
			await expect(nojsReplaceRow).toBeVisible();
			await expect(nojsReplaceRow).toContainText(REPLACE_REPO);
			await expect(nojsReplaceRow).toContainText('Branch');
			await expect(nojsReplaceRow).toContainText('Manual');
			await expect(nojsWcRow).toBeVisible();
			await expect(nojsWcRow).toContainText(WC_REPO);
			await expect(nojsWcRow).toContainText('Working copy');
			await expect(nojsWcRow).toContainText('Disabled');

			await assertNoHorizontalOverflow(
				page,
				'J13 no-JS managed themes desktop'
			);

			await page.setViewportSize(VIEWPORTS.mobile);
			await assertNoHorizontalOverflow(
				page,
				'J13 no-JS managed themes mobile'
			);

			const logs = assertZeroBlockedOutbound(runtime);
			expect(
				logs.stub.some(
					(entry) =>
						entry.endpoint === 'zipball' &&
						entry.fixture === REPLACE_REPO
				)
			).toBe(true);
			expect(
				logs.stub.some(
					(entry) =>
						(entry.endpoint === 'zipball' ||
							entry.endpoint === 'zipball_not_found') &&
						entry.fixture === WC_REPO
				)
			).toBe(false);

			await assertNoPhpErrors(page, {
				logOffset: phpLogOffset,
				runtime,
			});
			expect(
				errors.pageErrors,
				`Unexpected uncaught page errors: ${errors.pageErrors.join(' | ')}`
			).toEqual([]);
			expect(
				errors.consoleErrors.slice(expected400ConsoleErrorCount),
				`Unexpected console errors after intentional 400 consent refusal: ${errors.consoleErrors.slice(expected400ConsoleErrorCount).join(' | ')}`
			).toEqual([]);
		} finally {
			runTeardownSteps([...teardownSteps].reverse());
		}
	});
});
