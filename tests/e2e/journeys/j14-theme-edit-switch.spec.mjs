/**
 * Targeted Theme Journey J14: Theme Edit & Source Switch (Branch <-> Releases) (#1046).
 *
 * Full-suite journey (non-smoke) plus a dedicated `@nojs` native-PRG variant.
 * Both variants seed a managed Branch theme inside `WP_CONTENT_DIR/themes/`,
 * mutate `wp_ran_booster_packages` (`package_type = 2`), and switch sources
 * against the deterministic loopback provider stub, so both are strictly gated
 * to a fresh harness-owned self-bootstrapped site (`isHarnessOwnedSite(runtime)`).
 *
 * Verifies:
 * - Human click-path navigation via WordPress admin sidebar -> Booster Themes ->
 *   Edit Theme (`page=ran-booster-themes&package=<slug>`).
 * - Switch to Releases: keyboard disclosure open (`Enter`), 8-of-8 readiness
 *   check, confirmation dialog with keyboard `Escape` cancel + focus return,
 *   consent-gated switch (`v1.0.0 -> v2.0.0`), reload persistence, durable DB
 *   (`package_type = 2`, `source = 'release_asset'`) and `style.css` verification.
 * - Switch back to Branch: keyboard disclosure open (`Enter`), Step 1 branch
 *   validation (`Look up` on `develop`), Step 2 confirmation dialog with
 *   keyboard `Escape` cancel + focus return, consent-gated switch
 *   (`v2.0.0 -> v2.1.0`), reload persistence, durable DB (`source = 'branch'`,
 *   `branch = 'develop'`) and `style.css` verification, and `page=ran-booster-themes`
 *   routing preserved end-to-end.
 * - Full `@nojs` native PRG parity for both Branch -> Releases and Releases -> Branch.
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
	cleanupActivityRows,
	fillSecretInput,
	prepareCleanHarnessStorage,
	restoreHarnessStorage,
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
	inspectEncryptedStorePosture,
	mutateOwnedState,
	readThemeState,
	seedOwnedThemes,
	snapshotOwnedJourneyBaselines,
	switchCheckTransients,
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

const THEME_SLUG = 'e2e-j14-switch-theme';
const THEME_NAME = 'E2E J14 Switch Theme';
const THEME_REPO = `e2e-fixtures/${THEME_SLUG}`;
const THEME_REPO_ID = '914101';
const THEME_UPDATE_URI = `https://github.com/${THEME_REPO}`;

const TARGET_RETURN_BRANCH = 'develop';
const MAIN_SHA = 'a'.repeat(40);
const DEVELOP_SHA = 'd'.repeat(40);
const RELEASE_V2_SHA = 'b'.repeat(40);
const RELEASE_V1_SHA = 'c'.repeat(40);

const J14_SLUG_PATTERN = '/\\Ae2e-j14-[a-z0-9-]+\\z/';
const J14_CREDENTIAL_LABEL = 'E2E J14 Redirect Auth';
const J14_SYNTHETIC_PAT = `${'github_pat_'}${'j14r'.repeat(10)}`;
const SNAPSHOTTED_OPTIONS = [
	'ran_booster_general_settings',
	'ran_booster_overview_presentation',
	'ran_booster_repository_branch_check_evidence',
	'ran_booster_switch_to_releases_check',
	'ran_booster_credential_expiry_observations',
	'ran_booster_public_repository_lookup_profiles',
];

function seedJ14Fixtures(runtime, { privateRepo = false, user = null } = {}) {
	const releaseV2ZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${THEME_SLUG}-2.0.0.zip`),
		'J14 fixture write'
	);
	const releaseV1ZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${THEME_SLUG}-1.0.0.zip`),
		'J14 fixture write'
	);
	const mainBranchZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${THEME_SLUG}-main.zip`),
		'J14 fixture write'
	);
	const developBranchZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${THEME_SLUG}-develop.zip`),
		'J14 fixture write'
	);

	seedOwnedThemes(runtime, {
		slugPattern: J14_SLUG_PATTERN,
		collisionSlugs: [THEME_SLUG],
		themes: [
			{
				slug: THEME_SLUG,
				name: THEME_NAME,
				version: '1.0.0',
				updateUri: THEME_UPDATE_URI,
				description: 'Seeded J14 branch theme',
				managedRow: {
					repository: THEME_REPO,
					providerRepositoryId: THEME_REPO_ID,
					subdirectory: '',
					deploymentPolicy: 'manual',
				},
			},
		],
		zips: [
			{
				path: releaseV2ZipPath,
				rootDir: THEME_SLUG,
				name: THEME_NAME,
				version: '2.0.0',
				updateUri: THEME_UPDATE_URI,
				description: 'Published theme release 2.0.0',
			},
			{
				path: releaseV1ZipPath,
				rootDir: THEME_SLUG,
				name: THEME_NAME,
				version: '1.0.0',
				updateUri: THEME_UPDATE_URI,
				description: 'Published theme release 1.0.0',
			},
			{
				path: mainBranchZipPath,
				rootDir: `${THEME_SLUG}-aaaaaaa`,
				name: THEME_NAME,
				version: '1.0.0',
				updateUri: THEME_UPDATE_URI,
				description: 'Main branch theme build',
			},
			{
				path: developBranchZipPath,
				rootDir: `${THEME_SLUG}-ddddddd`,
				name: THEME_NAME,
				version: '2.1.0',
				updateUri: THEME_UPDATE_URI,
				description: 'Develop branch theme build',
			},
		],
		deleteTransients: switchCheckTransients('theme', THEME_SLUG),
	});

	for (const zipPath of [
		releaseV2ZipPath,
		releaseV1ZipPath,
		mainBranchZipPath,
		developBranchZipPath,
	]) {
		expect(fs.existsSync(zipPath)).toBe(true);
	}

	writeStubManifest(
		{
			...(user ? { user } : {}),
			repositories: {
				[THEME_REPO]: buildStubRepository({
					id: THEME_REPO_ID,
					slug: THEME_SLUG,
					repo: THEME_REPO,
					privateRepo,
					htmlUrl: THEME_UPDATE_URI,
					branches: {
						main: {
							sha: MAIN_SHA,
							zip_path: mainBranchZipPath,
							directories: [],
						},
						[TARGET_RETURN_BRANCH]: {
							sha: DEVELOP_SHA,
							zip_path: developBranchZipPath,
							directories: [],
						},
					},
					releases: [
						{
							id: 1402,
							tag_name: 'v2.0.0',
							commit_sha: RELEASE_V2_SHA,
							draft: false,
							prerelease: false,
							immutable: false,
							published_at: '2026-11-22T00:00:00Z',
							html_url: `${THEME_UPDATE_URI}/releases/tag/v2.0.0`,
							assets: [
								buildReleaseAssetDescriptor({
									id: 2402,
									repo: THEME_REPO,
									zipPath: releaseV2ZipPath,
								}),
							],
						},
						{
							id: 1401,
							tag_name: 'v1.0.0',
							commit_sha: RELEASE_V1_SHA,
							draft: false,
							prerelease: false,
							immutable: false,
							published_at: '2026-11-21T00:00:00Z',
							html_url: `${THEME_UPDATE_URI}/releases/tag/v1.0.0`,
							assets: [
								buildReleaseAssetDescriptor({
									id: 2401,
									repo: THEME_REPO,
									zipPath: releaseV1ZipPath,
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

function cleanupJ14Fixtures(runtime, minPackageId, minAttemptId) {
	cleanupOwnedThemes(
		runtime,
		{
			slugPattern: J14_SLUG_PATTERN,
			slugs: [THEME_SLUG],
			minPackageId,
			minAttemptId,
			deleteTransients: switchCheckTransients('theme', THEME_SLUG),
		},
		{
			zipPaths: ['2.0.0', '1.0.0', 'main', 'develop'].map((suffix) =>
				path.join(runtime.fixturesDir, `${THEME_SLUG}-${suffix}.zip`)
			),
			label: 'J14',
		}
	);
}

function cleanupJ14ActivityRows(runtime, minActivityId) {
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
		'J14'
	);
}

function readJ14ThemeState(runtime) {
	return readThemeState(runtime, THEME_SLUG);
}

function prepareJ14TestState(runtime, teardownSteps, options = {}) {
	assertNoThemeCollisions(runtime, J14_SLUG_PATTERN, [THEME_SLUG]);
	resetE2eLogs(runtime);
	const {
		preTestMaxActivityId,
		priorMaxPackageId,
		priorMaxAttemptId,
		baseTeardownSteps,
	} = snapshotOwnedJourneyBaselines(runtime, SNAPSHOTTED_OPTIONS);
	teardownSteps.push(...baseTeardownSteps);
	teardownSteps.push([
		'j14-activity-cleanup',
		() => cleanupJ14ActivityRows(runtime, preTestMaxActivityId),
	]);
	teardownSteps.push([
		'j14-fixtures-cleanup',
		() => cleanupJ14Fixtures(runtime, priorMaxPackageId, priorMaxAttemptId),
	]);

	seedJ14Fixtures(runtime, options);

	return { preTestMaxActivityId, priorMaxPackageId };
}

async function openThemeEditViaManagedThemes(page) {
	await navigateToBoosterSection(page, 'Themes');
	await expect(
		page.getByRole('heading', { name: 'Managed Themes', level: 2 })
	).toBeVisible();
	expect(new URL(page.url()).searchParams.get('page')).toBe(
		'ran-booster-themes'
	);

	await page
		.getByRole('table', { name: 'Managed Themes' })
		.getByRole('row')
		.filter({ hasText: THEME_NAME })
		.getByRole('link', { name: /Edit settings/i })
		.first()
		.click();
	await expect(
		page.getByRole('heading', { name: `Edit ${THEME_NAME}`, level: 2 })
	).toBeVisible();
	await page.waitForLoadState('load');
	expect(new URL(page.url()).searchParams.get('page')).toBe(
		'ran-booster-themes'
	);
	expect(new URL(page.url()).searchParams.get('package')).toBe(THEME_SLUG);
}

test.describe('J14: Theme Edit & Source Switch (Branch <-> Releases)', () => {
	test('switches managed Branch theme to Releases and back to Branch with keyboard cancel, disk updates, and reload persistence @smoke', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J14 seeds and removes a disposable theme fixture and runs source switches; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			const preparedStorage = prepareCleanHarnessStorage(runtime, 'j14');
			teardownSteps.push([
				'j14-storage-restore',
				() => restoreHarnessStorage(preparedStorage),
			]);
			const { preTestMaxActivityId, priorMaxPackageId } =
				prepareJ14TestState(runtime, teardownSteps, {
					privateRepo: true,
					user: {
						login: 'e2e-bot',
						fixture: 'j14-github-user',
						status: 200,
					},
				});
			teardownSteps.push([
				'j14-credential-activity-cleanup',
				() =>
					cleanupActivityRows(
						preTestMaxActivityId,
						'credential.validate',
						'gh'
					),
			]);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await navigateToBoosterSection(page, 'GitHub');
			await page
				.getByRole('link', { name: 'Add credential' })
				.first()
				.click();
			const dlg = page.getByRole('dialog', {
				name: 'Add GitHub repository credential',
			});
			await dlg.getByLabel('Label (required)').fill(J14_CREDENTIAL_LABEL);
			await dlg
				.getByLabel('Credential type')
				.selectOption('fine-grained');
			await dlg
				.getByLabel('Resource owner (required)')
				.fill('e2e-fixtures');
			await fillSecretInput(
				dlg.getByLabel('Personal access token'),
				J14_SYNTHETIC_PAT
			);
			await dlg.getByRole('button', { name: 'Save credential' }).click();
			await expect(dlg).toHaveCount(0, { timeout: 15_000 });
			const store = inspectEncryptedStorePosture(
				runtime.scratchDir,
				[J14_SYNTHETIC_PAT],
				{ runtime }
			);
			expect(store.containsPlaintextToken).toBe(false);
			mutateOwnedState(runtime, {
				packageUpdate: {
					package: THEME_SLUG,
					updates: {
						private: 1,
						credential_id: store.profiles[0].id,
					},
				},
			});
			resetE2eLogs(runtime);

			await openThemeEditViaManagedThemes(page);

			await expect(
				page.getByText('v1.0.0 installed').first()
			).toBeVisible();
			await assertNoHorizontalOverflow(
				page,
				'J14 theme edit initial desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J14',
				state: 'theme-edit-initial',
				media: 'default',
			});

			await page.setViewportSize(VIEWPORTS.mobile);
			await assertNoHorizontalOverflow(
				page,
				'J14 theme edit initial mobile'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J14',
				state: 'theme-edit-initial-mobile',
				media: 'default',
			});
			await page.setViewportSize(VIEWPORTS.desktop);

			// 1. Switch to Releases: keyboard open -> 8-of-8 check -> Escape cancel + focus return -> confirmed switch.
			const switchToReleasesDisclosure = page
				.getByRole('button', { name: /Switch to releases/i })
				.or(page.locator('summary', { hasText: 'Switch to releases' }))
				.first();
			await switchToReleasesDisclosure.focus();
			await page.keyboard.press('Enter');

			const checkButton = page.getByRole('button', {
				name: /^(Check|Recheck)$/,
			});
			await expect(checkButton).toBeVisible();
			await checkButton.click();

			await expect(page.getByText(/8 of 8 ready/i).first()).toBeVisible({
				timeout: 15_000,
			});
			const useReleasesButton = page.getByRole('button', {
				name: 'Use releases',
				exact: true,
			});
			await expect(useReleasesButton).toHaveAttribute(
				'aria-disabled',
				'false'
			);

			const releaseSelect = page.getByLabel('Release', { exact: true });
			await expect(releaseSelect).toBeVisible();
			const upgradeOption = releaseSelect
				.locator('option', { hasText: '2.0.0' })
				.first();
			await expect(upgradeOption).toBeAttached({ timeout: 15_000 });
			await expect(upgradeOption).toHaveAttribute('value', /.+/, {
				timeout: 15_000,
			});
			const upgradeValue = await upgradeOption.getAttribute('value');
			await releaseSelect.selectOption(upgradeValue);

			await useReleasesButton.click();
			const releaseConfirmDialog = page.getByRole('dialog', {
				name: /Switch to releases/i,
			});
			await expect(releaseConfirmDialog).toBeVisible({ timeout: 15_000 });
			await scanBoosterAccessibility(page, {
				journey: 'J14',
				state: 'switch-to-releases-dialog',
				media: 'default',
			});

			// Keyboard Escape closes dialog and returns focus to trigger.
			await page.keyboard.press('Escape');
			await expect(releaseConfirmDialog).toHaveCount(0);
			await expect(useReleasesButton).toBeFocused();

			// Re-open dialog, confirm consent, and complete switch to v2.0.0.
			await useReleasesButton.click();
			await expect(releaseConfirmDialog).toBeVisible({ timeout: 15_000 });
			const releaseConfirmButton = releaseConfirmDialog.getByRole(
				'button',
				{
					name: /Upgrade to 2\.0\.0|Install.*2\.0\.0/i,
				}
			);
			const releaseConsentCheckbox = releaseConfirmDialog
				.getByRole('checkbox', {
					name: /I understand this immediately replaces the installed files\./i,
				})
				.first();
			await expect(releaseConfirmButton).toBeDisabled();
			await releaseConsentCheckbox.check();
			await expect(releaseConfirmButton).toBeEnabled();
			await releaseConfirmButton.click();

			const switchToBranchDisclosure = page
				.getByRole('button', { name: /Switch to branch/i })
				.or(page.locator('summary', { hasText: 'Switch to branch' }))
				.first();
			await expect(switchToBranchDisclosure).toBeVisible({
				timeout: 20_000,
			});

			// Reload and verify Releases state persists on page=ran-booster-themes.
			await page.reload({ waitUntil: 'domcontentloaded' });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			await expect(switchToBranchDisclosure).toBeVisible();
			await expect(page.getByText('Releases').first()).toBeVisible();
			await expect(
				page.getByText('v2.0.0 installed').first()
			).toBeVisible();

			const releaseState = readJ14ThemeState(runtime);
			expect(Number(releaseState.managedRow?.id)).toBeGreaterThan(
				priorMaxPackageId
			);
			expect(releaseState.managedRow).toMatchObject({
				package: THEME_SLUG,
				package_type: '2',
				source: 'release_asset',
			});
			const releaseRevision = Number(
				releaseState.managedRow?.source_revision
			);
			expect(releaseRevision).toBeGreaterThan(1);
			expect(releaseState.headers).toEqual({
				Name: THEME_NAME,
				Version: '2.0.0',
				UpdateURI: THEME_UPDATE_URI,
			});

			await assertNoHorizontalOverflow(
				page,
				'J14 post-switch-to-releases desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J14',
				state: 'post-switch-to-releases',
				media: 'default',
			});

			await page.emulateMedia({
				forcedColors: 'active',
				reducedMotion: 'reduce',
			});
			await waitForPaintSettle(page);
			await assertNoHorizontalOverflow(
				page,
				'J14 post-switch-to-releases forced-colors'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J14',
				state: 'post-switch-to-releases-forced-colors',
				media: 'forced-colors+reduced-motion',
			});
			await page.emulateMedia({
				forcedColors: 'none',
				reducedMotion: 'no-preference',
			});

			// 2. Switch back to Branch: keyboard open -> Step 1 validation (Look up) -> Step 2 confirm (Escape cancel + confirmed switch).
			await switchToBranchDisclosure.focus();
			await page.keyboard.press('Enter');

			const targetBranchInput = page.getByLabel('Target branch', {
				exact: true,
			});
			await expect(targetBranchInput).toBeVisible();
			await targetBranchInput.fill(TARGET_RETURN_BRANCH);

			await page
				.getByRole('button', { name: 'Look up', exact: true })
				.click();
			await expect(
				page
					.getByText(
						new RegExp(
							`${TARGET_RETURN_BRANCH}.*${DEVELOP_SHA.slice(0, 7)}`,
							'i'
						)
					)
					.first()
			).toBeVisible({ timeout: 15_000 });

			const checkBranchButton = page.getByRole('button', {
				name: 'Check branch',
				exact: true,
			});
			await expect(checkBranchButton).toBeEnabled();
			await checkBranchButton.click();

			// Step 1 preflight reveals Branch readiness inline before Step 2 confirmation dialog.
			await expect(
				page.getByRole('heading', {
					name: 'Branch readiness',
					level: 4,
				})
			).toBeVisible({ timeout: 15_000 });
			await expect(
				page
					.getByRole('listitem')
					.filter({
						hasText: new RegExp(
							`Branch ${TARGET_RETURN_BRANCH} found @ ${DEVELOP_SHA.slice(0, 7)}\\.`,
							'i'
						),
					})
					.first()
			).toBeVisible();
			await expect(
				page
					.getByRole('listitem')
					.filter({
						hasText: /Version 2\.1\.0 found at repository root\./i,
					})
					.first()
			).toBeVisible();

			const confirmStepUseBranchButton = page.getByRole('button', {
				name: 'Use branch',
				exact: true,
			});
			await expect(confirmStepUseBranchButton).toBeEnabled();
			await confirmStepUseBranchButton.click();

			const branchConfirmDialog = page.getByRole('dialog', {
				name: /Switch to Branch/i,
			});
			await expect(branchConfirmDialog).toBeVisible({ timeout: 15_000 });
			const branchTransitionCard = branchConfirmDialog.locator(
				'[data-ran-booster-transition-card]'
			);
			await expect(branchTransitionCard).toBeVisible();
			await expect(branchTransitionCard).toContainText('v2.0.0');
			await expect(branchTransitionCard).toContainText(
				`${TARGET_RETURN_BRANCH} @ ${DEVELOP_SHA.slice(0, 7)}`
			);
			await expect(branchTransitionCard).toContainText('Version 2.1.0');
			await expect(branchTransitionCard).not.toContainText(
				'Updates: Manual'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J14',
				state: 'switch-to-branch-dialog',
				media: 'default',
			});

			// Keyboard Escape closes dialog and returns focus to Use branch trigger.
			await page.keyboard.press('Escape');
			await expect(branchConfirmDialog).toHaveCount(0);
			await expect(confirmStepUseBranchButton).toBeFocused();

			// Re-open dialog, confirm consent, and switch back to Branch `develop` (v2.1.0).
			await confirmStepUseBranchButton.click();
			await expect(branchConfirmDialog).toBeVisible({ timeout: 15_000 });
			const branchConfirmButton = branchConfirmDialog.getByRole(
				'button',
				{
					name: /Switch and update to 2\.1\.0/i,
				}
			);
			const branchConsentCheckbox = branchConfirmDialog
				.getByRole('checkbox', {
					name: /I understand this immediately replaces the installed files\./i,
				})
				.first();
			await expect(branchConfirmButton).toBeDisabled();
			await branchConsentCheckbox.check();
			await expect(branchConfirmButton).toBeEnabled();
			await branchConfirmButton.click();

			const returnedSwitchToReleases = page
				.getByRole('button', { name: /Switch to releases/i })
				.or(page.locator('summary', { hasText: 'Switch to releases' }))
				.first();
			await expect(returnedSwitchToReleases).toBeVisible({
				timeout: 20_000,
			});

			// Reload and confirm Branch state + v2.1.0 persist on page=ran-booster-themes.
			await page.reload({ waitUntil: 'domcontentloaded' });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			await expect(returnedSwitchToReleases).toBeVisible();
			await expect(
				page.getByText('v2.1.0 installed').first()
			).toBeVisible();

			const branchState = readJ14ThemeState(runtime);
			expect(branchState.managedRow).toMatchObject({
				package: THEME_SLUG,
				package_type: '2',
				source: 'branch',
				branch: TARGET_RETURN_BRANCH,
			});
			expect(
				Number(branchState.managedRow?.source_revision)
			).toBeGreaterThan(releaseRevision);
			expect(branchState.headers).toEqual({
				Name: THEME_NAME,
				Version: '2.1.0',
				UpdateURI: THEME_UPDATE_URI,
			});

			await assertNoHorizontalOverflow(
				page,
				'J14 post-switch-to-branch desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J14',
				state: 'post-switch-to-branch',
				media: 'default',
			});

			await page.setViewportSize(VIEWPORTS.mobile);
			await waitForPaintSettle(page);
			await assertNoHorizontalOverflow(
				page,
				'J14 post-switch-to-branch mobile'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J14',
				state: 'post-switch-to-branch-mobile',
				media: 'default',
			});
			await page.setViewportSize(VIEWPORTS.desktop);

			// Return via Breadcrumbs to Managed Themes and verify tab/page routing and branch display.
			await page
				.getByRole('navigation', { name: 'Breadcrumbs' })
				.getByRole('link', { name: 'Themes', exact: true })
				.click();
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			const themeRow = page
				.getByRole('table', { name: 'Managed Themes' })
				.getByRole('row')
				.filter({ hasText: THEME_NAME })
				.first();
			await expect(themeRow).toBeVisible();
			await expect(themeRow).toContainText(TARGET_RETURN_BRANCH);

			const logs = assertZeroBlockedOutbound(runtime);
			const stubEndpoints = new Set(
				logs.stub.map((entry) => entry.endpoint)
			);
			expect(stubEndpoints.has('releases')).toBe(true);
			expect(stubEndpoints.has('commit_branch')).toBe(true);
			assertCrossHostArchiveRedirect(logs, 'release_asset', THEME_REPO, {
				expectInitialAuth: true,
			});
			assertCrossHostArchiveRedirect(logs, 'zipball', THEME_REPO, {
				expectInitialAuth: true,
			});
			assertSanitizedStubJournal(logs);
			expect(
				fs
					.readFileSync(runtime.stubLogPath, 'utf8')
					.includes(J14_SYNTHETIC_PAT)
			).toBe(false);
			expect(
				fs
					.readFileSync(runtime.interceptLogPath, 'utf8')
					.includes(J14_SYNTHETIC_PAT)
			).toBe(false);

			await assertNoPhpErrors(page, {
				logOffset: phpLogOffset,
				runtime,
			});
			errors.assertClean();
		} finally {
			runTeardownSteps([...teardownSteps].reverse());
		}
	});

	test('switches managed Branch theme to Releases and back to Branch via native PRG without JavaScript @nojs-smoke @nojs', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J14 @nojs switches theme sources via native PRG; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			const { priorMaxPackageId } = prepareJ14TestState(
				runtime,
				teardownSteps
			);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await openThemeEditViaManagedThemes(page);

			// 1. Native PRG Switch to Releases: Check -> Use releases -> inline Step 2 confirmation.
			await page
				.locator('summary', { hasText: 'Switch to releases' })
				.click();
			await page
				.getByRole('button', { name: /^(Check|Recheck)$/ })
				.click();

			await expect(page.getByText(/8 of 8 ready/i).first()).toBeVisible({
				timeout: 15_000,
			});
			await page
				.getByRole('button', { name: 'Use releases', exact: true })
				.click();

			const releaseConfirmRegion = page.getByRole('region', {
				name: 'Switch to releases?',
			});
			await expect(releaseConfirmRegion).toBeVisible({ timeout: 15_000 });

			await releaseConfirmRegion
				.getByRole('checkbox', {
					name: /I understand this immediately replaces the installed files\./i,
				})
				.first()
				.check();
			await releaseConfirmRegion
				.getByRole('button', { name: /Upgrade to 2\.0\.0/i })
				.click();

			await expect(
				page.locator('summary', { hasText: 'Switch to branch' })
			).toBeVisible({ timeout: 20_000 });

			// Reload and verify Releases state persists on page=ran-booster-themes without JS.
			await page.reload({ waitUntil: 'domcontentloaded' });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			expect(new URL(page.url()).searchParams.get('package')).toBe(
				THEME_SLUG
			);
			await expect(
				page.locator('summary', { hasText: 'Switch to branch' })
			).toBeVisible();
			await expect(page.getByText('Releases').first()).toBeVisible();
			await expect(
				page.getByText('v2.0.0 installed').first()
			).toBeVisible();

			const afterReleasesState = readJ14ThemeState(runtime);
			expect(Number(afterReleasesState.managedRow?.id)).toBeGreaterThan(
				priorMaxPackageId
			);
			expect(afterReleasesState.managedRow).toMatchObject({
				package: THEME_SLUG,
				package_type: '2',
				source: 'release_asset',
			});
			expect(afterReleasesState.headers.Version).toBe('2.0.0');

			// 2. Native PRG Switch back to Branch: Step 1 Look up -> Check branch -> Step 2 inline confirmation.
			await page
				.locator('summary', { hasText: 'Switch to branch' })
				.click();
			await page
				.getByLabel('Target branch', { exact: true })
				.fill(TARGET_RETURN_BRANCH);
			await page
				.getByRole('button', { name: 'Look up', exact: true })
				.click();

			await expect(
				page
					.getByText(
						new RegExp(
							`${TARGET_RETURN_BRANCH}.*${DEVELOP_SHA.slice(0, 7)}`,
							'i'
						)
					)
					.first()
			).toBeVisible({ timeout: 15_000 });

			await page
				.getByRole('button', { name: 'Check branch', exact: true })
				.click();

			const branchConfirmRegion = page.getByRole('region', {
				name: 'Switch to branch?',
			});
			await expect(branchConfirmRegion).toBeVisible({ timeout: 15_000 });
			await expect(branchConfirmRegion).toContainText(
				`Installed: 2.0.0 → Branch ${TARGET_RETURN_BRANCH} @ ${DEVELOP_SHA.slice(0, 7)} (2.1.0).`
			);

			await branchConfirmRegion
				.getByRole('checkbox', {
					name: /I understand this immediately replaces the installed files\./i,
				})
				.first()
				.check();
			await branchConfirmRegion
				.getByRole('button', { name: /Switch and update to 2\.1\.0/i })
				.click();

			await expect(
				page.locator('summary', { hasText: 'Switch to releases' })
			).toBeVisible({ timeout: 20_000 });

			// Reload and verify Branch state + v2.1.0 persist on page=ran-booster-themes without JS.
			await page.reload({ waitUntil: 'domcontentloaded' });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			expect(new URL(page.url()).searchParams.get('package')).toBe(
				THEME_SLUG
			);
			await expect(
				page.locator('summary', { hasText: 'Switch to releases' })
			).toBeVisible();
			await expect(
				page.getByText('v2.1.0 installed').first()
			).toBeVisible();
			await expect(
				page
					.getByRole('complementary', { name: 'Package summary' })
					.getByText(`Branch · ${TARGET_RETURN_BRANCH}`, {
						exact: true,
					})
			).toBeVisible();

			const afterBranchState = readJ14ThemeState(runtime);
			expect(afterBranchState.managedRow).toMatchObject({
				package: THEME_SLUG,
				package_type: '2',
				source: 'branch',
				branch: TARGET_RETURN_BRANCH,
			});
			expect(afterBranchState.headers.Version).toBe('2.1.0');

			await assertNoHorizontalOverflow(
				page,
				'J14 no-JS post-switch-to-branch desktop'
			);

			await page.setViewportSize(VIEWPORTS.mobile);
			await assertNoHorizontalOverflow(
				page,
				'J14 no-JS post-switch-to-branch mobile'
			);
			await page.setViewportSize(VIEWPORTS.desktop);

			// Return via Breadcrumbs to Managed Themes and verify routing and branch display without JS.
			await page
				.getByRole('navigation', { name: 'Breadcrumbs' })
				.getByRole('link', { name: 'Themes', exact: true })
				.click();
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			await expect(
				page.getByRole('heading', { name: 'Managed Themes', level: 2 })
			).toBeVisible();
			const nojsThemeRow = page
				.getByRole('table', { name: 'Managed Themes' })
				.getByRole('row')
				.filter({ hasText: THEME_NAME })
				.first();
			await expect(nojsThemeRow).toBeVisible();
			await expect(nojsThemeRow).toContainText(TARGET_RETURN_BRANCH);

			const logs = assertZeroBlockedOutbound(runtime);
			assertCrossHostArchiveRedirect(logs, 'release_asset', THEME_REPO);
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
