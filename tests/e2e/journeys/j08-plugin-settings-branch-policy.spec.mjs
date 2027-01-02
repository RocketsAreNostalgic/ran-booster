/**
 * Golden Journey J08: Plugin Settings — Branch, Subfolder, Policy & Dirty Guard (#1046).
 *
 * Full-suite journey (non-smoke) plus a dedicated `@nojs` native-PRG variant.
 * Both variants seed and remove disposable plugin fixtures, mutate Booster's
 * managed-packages table, and run a real commit-pinned branch switch against
 * the deterministic loopback provider stub, so both are strictly gated to a
 * fresh harness-owned self-bootstrapped site (`isHarnessOwnedSite(runtime)`).
 *
 * Verifies:
 * - Repository and provider immutability after install (disabled provider
 *   select, readonly repository input, shared `aria-describedby` fixed notice).
 * - Deployment policy (`Disabled` / `Manual` / `Automatic`) live interaction
 *   with the local-development safety notice, `Reinstall` eligibility, and
 *   branch-switch readiness preview.
 * - `Branch deployment settings` disclosure expansion, remote branch browsing
 *   (`List branches`, live filter, branch selection), single-branch `Look up`,
 *   live branch-change preview notice without page reload, and subfolder input.
 * - Dirty-form leave guard (`beforeunload` prompt blocks accidental navigation
 *   and preserves unsaved form edits when dismissed).
 * - Commit-pinned branch switch confirmation dialog (`Switch branch?`):
 *   single-`Escape` cancellation with trigger focus return, confirmed switch
 *   with consent checkbox verifying subdirectory `packages/plugin`, installing
 *   v2.1.0 from `develop` while resetting `Automatic` to `Manual`, followed by
 *   a direct policy update save and durable DB + disk readback.
 * - Scoped Axe WCAG 2.2 AA scans (`RAN_E2E_AXE_MODE=enforce`, including
 *   `forcedColors: 'active'`), desktop & mobile zero horizontal overflow, zero
 *   blocked outbound WordPress HTTP API calls, zero console/page/PHP errors,
 *   and strict `javaScriptEnabled: false` `@nojs` PRG parity.
 */

import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import {
	assertNoHorizontalOverflow,
	assertStableSwap,
	VIEWPORTS,
} from '../helpers/geometry.mjs';
import {
	runTeardownSteps,
	waitForPaintSettle,
} from '../helpers/harness-state.mjs';
import {
	assertCrossHostArchiveRedirect,
	assertOwnedFixtureFilePath,
	assertSanitizedStubJournal,
	buildStubRepository,
	cleanupOwnedActivity,
	cleanupOwnedPlugins,
	readPluginState,
	seedOwnedPlugins,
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

const PLUGIN_SLUG = 'e2e-j08-settings-plugin';
const PLUGIN_NAME = 'E2E J08 Settings Plugin';
const PLUGIN_FILE = `${PLUGIN_SLUG}/${PLUGIN_SLUG}.php`;
const PLUGIN_REPO = `e2e-fixtures/${PLUGIN_SLUG}`;
const PLUGIN_REPO_ID = '908101';

const MAIN_SHA = '1'.repeat(40);
const DEVELOP_SHA = '2'.repeat(40);
const RELEASE_PREP_SHA = '3'.repeat(40);
const TARGET_BRANCH = 'develop';
const TARGET_SUBDIRECTORY = 'packages/plugin';

const SNAPSHOTTED_OPTIONS = ['ran_booster_repository_branch_check_evidence'];
const J08_SLUG_PATTERN = '/\\Ae2e-j08-[a-z0-9-]+\\z/';

function seedJ08Fixtures(runtime) {
	const mainZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${PLUGIN_SLUG}-main.zip`),
		'J08 fixture write'
	);
	const developZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${PLUGIN_SLUG}-develop.zip`),
		'J08 fixture write'
	);

	seedOwnedPlugins(runtime, {
		slugPattern: J08_SLUG_PATTERN,
		plugins: [
			{
				slug: PLUGIN_SLUG,
				name: PLUGIN_NAME,
				repo: PLUGIN_REPO,
				description: 'Seeded J08 main branch fixture',
				managedRow: {
					repository: PLUGIN_REPO,
					providerRepositoryId: PLUGIN_REPO_ID,
					subdirectory: '',
					deploymentPolicy: 'automatic',
				},
			},
		],
		zips: [
			{
				path: mainZipPath,
				entryPath: `${PLUGIN_SLUG}-1111111/${PLUGIN_SLUG}.php`,
				name: PLUGIN_NAME,
				repo: PLUGIN_REPO,
				version: '1.0.0',
				description: 'Main branch build',
			},
			{
				path: developZipPath,
				entryPath: `${PLUGIN_SLUG}-2222222/${TARGET_SUBDIRECTORY}/${PLUGIN_SLUG}.php`,
				name: PLUGIN_NAME,
				repo: PLUGIN_REPO,
				version: '2.1.0',
				description: 'Develop branch subfolder build',
			},
		],
	});

	expect(fs.existsSync(mainZipPath)).toBe(true);
	expect(fs.existsSync(developZipPath)).toBe(true);

	writeStubManifest(
		{
			repositories: {
				[PLUGIN_REPO]: buildStubRepository({
					id: PLUGIN_REPO_ID,
					slug: PLUGIN_SLUG,
					repo: PLUGIN_REPO,
					branches: {
						main: {
							sha: MAIN_SHA,
							zip_path: mainZipPath,
							directories: [],
						},
						[TARGET_BRANCH]: {
							sha: DEVELOP_SHA,
							zip_path: developZipPath,
							directories: [TARGET_SUBDIRECTORY],
						},
						'release-prep': {
							sha: RELEASE_PREP_SHA,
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

function cleanupJ08Fixtures(runtime, minAttemptId) {
	cleanupOwnedPlugins(
		runtime,
		{
			slugPattern: J08_SLUG_PATTERN,
			slugs: [PLUGIN_SLUG],
			minAttemptId,
			attemptSlugs: [PLUGIN_SLUG],
		},
		{
			zipPaths: [
				path.join(runtime.fixturesDir, `${PLUGIN_SLUG}-main.zip`),
				path.join(runtime.fixturesDir, `${PLUGIN_SLUG}-develop.zip`),
			],
			label: 'J08',
		}
	);
}

function cleanupJ08ActivityRows(runtime, minActivityId) {
	cleanupOwnedActivity(
		runtime,
		{
			minActivityId,
			rules: [{ subjects: [PLUGIN_FILE] }],
		},
		'J08'
	);
}

function readJ08PluginState(runtime) {
	return readPluginState(PLUGIN_SLUG, { runtime });
}

function prepareJ08TestState(runtime, teardownSteps) {
	resetE2eLogs(runtime);
	const { preTestMaxActivityId, priorMaxAttemptId, baseTeardownSteps } =
		snapshotOwnedJourneyBaselines(runtime, SNAPSHOTTED_OPTIONS);
	teardownSteps.push(...baseTeardownSteps);
	teardownSteps.push([
		'j08-activity-cleanup',
		() => cleanupJ08ActivityRows(runtime, preTestMaxActivityId),
	]);
	teardownSteps.push([
		'j08-fixtures-cleanup',
		() => cleanupJ08Fixtures(runtime, priorMaxAttemptId),
	]);
	seedJ08Fixtures(runtime);
}

test.describe('J08: Plugin Settings — Branch, Subfolder, Policy & Dirty Guard', () => {
	test('exercises branch browsing, preview, policy semantics, dirty guard, and confirmed branch/subfolder save @smoke', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J08 seeds plugin fixtures, mutates Booster package settings, and runs a real branch switch; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			prepareJ08TestState(runtime, teardownSteps);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await navigateToBoosterSection(page, 'Plugins');

			await expect(
				page.getByRole('heading', { name: 'Managed Plugins', level: 2 })
			).toBeVisible();

			await page
				.locator('tr.ran-booster-package-row--primary')
				.filter({ hasText: PLUGIN_NAME })
				.getByRole('link', { name: /Edit settings/i })
				.click();

			await expect(
				page.getByRole('heading', { name: `Edit ${PLUGIN_NAME}` })
			).toBeVisible();

			// 1. Verify post-install repository & provider immutability semantics.
			const providerSelect = page.getByLabel('Git provider', {
				exact: true,
			});
			const repositoryInput = page.getByLabel('Plugin repository', {
				exact: true,
			});
			await expect(providerSelect).toBeDisabled();
			await expect(providerSelect).toHaveAttribute(
				'aria-describedby',
				'ran-booster-repository-fixed-description'
			);
			await expect(repositoryInput).toHaveAttribute(
				'readonly',
				/^(|readonly)$/
			);
			await expect(repositoryInput).toHaveValue(PLUGIN_REPO);
			await expect(repositoryInput).toHaveAttribute(
				'aria-describedby',
				'ran-booster-repository-fixed-description'
			);
			await expect(
				page.locator('#ran-booster-repository-fixed-description')
			).toContainText(
				"Provider and repository can't be changed after install."
			);

			await assertNoHorizontalOverflow(
				page,
				'J08 edit page initial desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J08',
				state: 'plugin-edit-initial',
				media: 'default',
			});

			// 2. Exercise deployment policy live semantics (local-dev warning + semantic Reinstall eligibility).
			const policySelect = page.getByRole('combobox', {
				name: 'Updates',
				exact: true,
			});
			const localDevWarning = page.getByText(
				'Making local edits? Choose Disabled.',
				{ exact: true }
			);
			const reinstallButton = page.getByRole('button', {
				name: 'Reinstall',
				exact: true,
			});
			await expect(policySelect).toHaveValue('automatic');
			await expect(localDevWarning).toBeVisible();
			await expect(reinstallButton).toBeEnabled();
			await expect(reinstallButton).toHaveAttribute(
				'aria-disabled',
				'false'
			);
			await expect(reinstallButton).not.toHaveAttribute(
				'aria-describedby',
				'ran-booster-reinstall-reason'
			);

			await policySelect.selectOption('disabled');
			await expect(localDevWarning).toBeHidden();
			await expect(reinstallButton).toHaveAttribute(
				'aria-disabled',
				'true'
			);
			await expect(reinstallButton).toHaveAttribute(
				'aria-describedby',
				'ran-booster-reinstall-reason'
			);

			await policySelect.selectOption('manual');
			await expect(localDevWarning).toBeVisible();
			await expect(reinstallButton).toBeEnabled();
			await expect(reinstallButton).toHaveAttribute(
				'aria-disabled',
				'false'
			);
			await expect(reinstallButton).not.toHaveAttribute(
				'aria-describedby',
				'ran-booster-reinstall-reason'
			);

			await policySelect.selectOption('automatic');
			await expect(localDevWarning).toBeVisible();

			// 3. Expand Branch deployment settings disclosure and browse remote branches live without reload.
			const branchDisclosure = page
				.getByRole('button', { name: /Branch deployment settings/i })
				.or(
					page.locator('summary', {
						hasText: 'Branch deployment settings',
					})
				)
				.first();
			await branchDisclosure.click();

			const branchInput = page.getByLabel('Repository branch', {
				exact: true,
			});
			const subdirectoryInput = page.getByLabel(
				'Repository subdirectory',
				{ exact: true }
			);
			await expect(branchInput).toBeVisible();
			await expect(branchInput).toHaveValue('main');
			await expect(subdirectoryInput).toBeVisible();
			await page.evaluate(() =>
				Promise.all(
					document
						.getAnimations()
						.map((animation) => animation.finished.catch(() => {}))
				)
			);
			await waitForPaintSettle(page);

			await scanBoosterAccessibility(page, {
				journey: 'J08',
				state: 'branch-settings-disclosure-open',
				media: 'default',
			});

			// Stamp a continuity marker on window + document before List branches and Look up
			// so any full-page reload regression is caught deterministically.
			const continuityToken = 'j08-live-branch-continuity';
			await page.evaluate((token) => {
				window.__ranBoosterJ08Continuity = token;
				document.documentElement.dataset.ranBoosterJ08Continuity =
					token;
			}, continuityToken);

			const listBranchesButton = page.getByRole('button', {
				name: 'List branches',
				exact: true,
			});
			await listBranchesButton.click();

			const pickerPanel = page.locator(
				'[data-ran-booster-branch-picker-panel]'
			);
			await expect(pickerPanel).toBeVisible({ timeout: 15_000 });
			expect(
				await page.evaluate(() => ({
					win: window.__ranBoosterJ08Continuity,
					doc: document.documentElement.dataset
						.ranBoosterJ08Continuity,
				}))
			).toEqual({ win: continuityToken, doc: continuityToken });
			await expect(
				pickerPanel.locator('[data-ran-booster-branch-option="main"]')
			).toContainText('Default');
			await expect(
				pickerPanel.locator(
					`[data-ran-booster-branch-option="${TARGET_BRANCH}"]`
				)
			).toBeVisible();
			await expect(
				pickerPanel.locator(
					'[data-ran-booster-branch-option="release-prep"]'
				)
			).toBeVisible();

			// Filter branches live and select `develop`.
			const branchFilterInput = page.locator(
				'[data-ran-booster-branch-picker-filter]'
			);
			await branchFilterInput.fill('dev');
			await expect(
				pickerPanel.locator(
					`[data-ran-booster-branch-option="${TARGET_BRANCH}"]`
				)
			).toBeVisible();
			await expect(
				pickerPanel.locator(
					'[data-ran-booster-branch-option="release-prep"]'
				)
			).toBeHidden();

			await pickerPanel
				.locator(`[data-ran-booster-branch-option="${TARGET_BRANCH}"]`)
				.click();
			await expect(branchInput).toHaveValue(TARGET_BRANCH);

			// Live branch-change preview appears without page reload.
			const branchChangePreview = page.locator(
				'[data-ran-booster-branch-change-preview]'
			);
			await expect(branchChangePreview).toBeVisible();
			await expect(branchChangePreview).toContainText(
				`Saving installs the ${TARGET_BRANCH} branch now, replacing main.`
			);

			// Exercise live single-branch Look up without page reload.
			const lookupButton = page.getByRole('button', {
				name: 'Look up',
				exact: true,
			});
			const lookupStatus = page.locator(
				'[data-ran-booster-branch-lookup-status]'
			);
			await lookupButton.scrollIntoViewIfNeeded();
			await assertStableSwap(
				page,
				async () => {
					await lookupButton.click();
					await expect(lookupStatus).toBeVisible({ timeout: 15_000 });
				},
				{ context: 'J08 branch lookup' }
			);
			await expect(lookupStatus).toContainText(TARGET_BRANCH);
			await expect(lookupStatus).toContainText(DEVELOP_SHA.slice(0, 7));
			expect(
				await page.evaluate(() => ({
					win: window.__ranBoosterJ08Continuity,
					doc: document.documentElement.dataset
						.ranBoosterJ08Continuity,
				}))
			).toEqual({ win: continuityToken, doc: continuityToken });

			// Enter subdirectory and verify Disabled policy blocks branch switch live in preview.
			await subdirectoryInput.fill(TARGET_SUBDIRECTORY);
			const switchBranchTrigger = page.getByRole('button', {
				name: 'Switch branch',
				exact: true,
			});
			await expect(switchBranchTrigger).toBeEnabled();

			await policySelect.selectOption('disabled');
			await expect(branchChangePreview).toContainText(
				'Updates are set to Disabled, so changing the branch cannot be saved or installed.'
			);
			await expect(switchBranchTrigger).toBeDisabled();

			await policySelect.selectOption('automatic');
			await expect(branchChangePreview).toContainText(
				`Saving installs the ${TARGET_BRANCH} branch now, replacing main.`
			);
			await expect(switchBranchTrigger).toBeEnabled();

			// 4. Exercise dirty-form leave guard (`beforeunload`): attempt navigation via Breadcrumbs, dismiss to stay, verify edits preserved.
			let leaveDialogType = null;
			page.once('dialog', async (dialog) => {
				leaveDialogType = dialog.type();
				await dialog.dismiss();
			});
			await page
				.getByRole('navigation', { name: 'Breadcrumbs' })
				.getByRole('link', { name: 'Plugins', exact: true })
				.click();
			await expect.poll(() => leaveDialogType).toBe('beforeunload');

			await expect(
				page.getByRole('heading', { name: `Edit ${PLUGIN_NAME}` })
			).toBeVisible();
			await expect(branchInput).toHaveValue(TARGET_BRANCH);
			await expect(subdirectoryInput).toHaveValue(TARGET_SUBDIRECTORY);

			// 5. Open branch-switch confirmation dialog: verify single-Escape cancel + trigger focus return, then confirm.
			await switchBranchTrigger.click();
			const switchDialog = page.getByRole('dialog', {
				name: 'Switch branch?',
			});
			await expect(switchDialog).toBeVisible({ timeout: 15_000 });
			const switchTransitionCard = switchDialog.locator(
				'[data-ran-booster-transition-card]'
			);
			await expect(switchTransitionCard).toBeVisible();
			await expect(switchTransitionCard).toContainText('main');
			await expect(switchTransitionCard).toContainText('Current branch');
			await expect(switchTransitionCard).toContainText(
				`${TARGET_BRANCH} @ ${DEVELOP_SHA.slice(0, 7)}`
			);
			await expect(switchTransitionCard).toContainText(
				'Target branch · Updates: Manual'
			);
			await expect(switchDialog).toContainText(
				'Updates will be reset from Automatic to Manual so you can opt back in intentionally.'
			);
			await expect(switchDialog).not.toContainText(
				'could not verify the configured subdirectory'
			);

			await scanBoosterAccessibility(page, {
				journey: 'J08',
				state: 'branch-switch-confirmation-dialog',
				media: 'default',
			});

			await page.keyboard.press('Escape');
			await expect(switchDialog).toHaveCount(0);
			await expect(switchBranchTrigger).toBeFocused();

			// Gap #3 (#2890): dirty Edit Save opens the Direct Branch Switch dialog via HX-Retarget + HX-Reselect
			// and confirms via portal form with HX-Redirect and zero beforeunload leave prompts.
			const saveButton = page.locator(
				'#ran-booster-package-settings-save'
			);
			const [savePreflightResponse] = await Promise.all([
				page.waitForResponse(
					(response) =>
						response.request().method() === 'POST' &&
						response.url().includes('/wp-admin/admin.php') &&
						Boolean(response.headers()['hx-retarget'])
				),
				saveButton.click(),
			]);
			expect(savePreflightResponse.headers()['hx-retarget']).toBe(
				'#ran-booster-branch-switch-dialog-host'
			);
			expect(savePreflightResponse.headers()['hx-reswap']).toBe(
				'innerHTML'
			);
			expect(savePreflightResponse.headers()['hx-reselect']).toBe(
				'[data-ran-booster-branch-switch-dialog-fragment]'
			);
			await expect(switchDialog).toBeVisible({ timeout: 15_000 });
			await expect(
				switchDialog.locator(
					'#ran-booster-branch-switch-confirm-form[data-ran-booster-suppresses-leave-guard]'
				)
			).toHaveCount(1);

			const unexpectedDialogs = [];
			const onUnexpectedDialog = async (dialog) => {
				unexpectedDialogs.push(dialog.type());
				await dialog.dismiss();
			};
			page.on('dialog', onUnexpectedDialog);
			try {
				const confirmButton = switchDialog.locator(
					'[data-ran-booster-branch-switch-dialog-confirm]'
				);
				await expect(confirmButton).toBeDisabled();
				await switchDialog.locator('input[type="checkbox"]').check();
				await expect(confirmButton).toBeEnabled();
				await confirmButton.click();

				await expect(switchDialog).toHaveCount(0, { timeout: 20_000 });
				await expect
					.poll(() => readJ08PluginState(runtime), {
						timeout: 20_000,
					})
					.toMatchObject({
						version: '2.1.0',
						managedRow: {
							branch: TARGET_BRANCH,
							subdirectory: TARGET_SUBDIRECTORY,
							deployment_policy: 'manual',
						},
					});
			} finally {
				page.off('dialog', onUnexpectedDialog);
			}
			expect(
				unexpectedDialogs,
				'Confirmed Direct Branch Switch HX-Redirect must not trigger beforeunload'
			).toEqual([]);

			// 6. Verify direct settings save (policy Manual -> Automatic) persists cleanly and clears dirty state.
			await expect(
				page.locator('#ran-booster-deployment-policy')
			).toHaveValue('manual');
			await page
				.locator('#ran-booster-deployment-policy')
				.selectOption('automatic');
			await page.locator('#ran-booster-package-settings-save').click();

			await expect(
				page.locator('.ran-booster-snackbar').filter({
					hasText: 'Plugin was successfully saved.',
				})
			).toBeVisible({ timeout: 15_000 });
			await expect
				.poll(
					() =>
						readJ08PluginState(runtime).managedRow
							?.deployment_policy,
					{ timeout: 15_000 }
				)
				.toBe('automatic');

			// 7. Post-save Axe (default + forced-colors/reduced-motion) and desktop/mobile geometry checks.
			await assertNoHorizontalOverflow(page, 'J08 post-save desktop');
			await scanBoosterAccessibility(page, {
				journey: 'J08',
				state: 'plugin-edit-post-save',
				media: 'default',
			});

			await page.emulateMedia({
				forcedColors: 'active',
				reducedMotion: 'reduce',
			});
			await waitForPaintSettle(page);
			await assertNoHorizontalOverflow(
				page,
				'J08 post-save forced-colors desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J08',
				state: 'plugin-edit-post-save-forced-colors',
				media: 'forced-colors+reduced-motion',
			});
			await page.emulateMedia({
				forcedColors: 'none',
				reducedMotion: 'no-preference',
			});

			await page.setViewportSize(VIEWPORTS.mobile);
			await waitForPaintSettle(page);
			await assertNoHorizontalOverflow(page, 'J08 post-save mobile');
			await scanBoosterAccessibility(page, {
				journey: 'J08',
				state: 'plugin-edit-post-save-mobile',
				media: 'default',
			});

			const logs = assertZeroBlockedOutbound(runtime);
			const stubEndpoints = new Set(
				logs.stub.map((entry) => entry.endpoint)
			);
			expect(stubEndpoints.has('branches')).toBe(true);
			expect(stubEndpoints.has('commit_branch')).toBe(true);
			expect(stubEndpoints.has('commit_sha')).toBe(true);
			expect(stubEndpoints.has('contents_dir')).toBe(true);
			assertCrossHostArchiveRedirect(logs, 'zipball', PLUGIN_REPO);
			assertSanitizedStubJournal(logs);

			await assertNoPhpErrors(page, {
				logOffset: phpLogOffset,
				runtime,
			});
			errors.assertClean();
		} finally {
			runTeardownSteps([...teardownSteps].reverse());
		}
	});

	test('saves branch, subfolder, and deployment policy via native PRG forms without JavaScript @nojs-smoke @nojs', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J08 @nojs seeds plugin fixtures and submits real PRG branch/subfolder/policy changes; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			prepareJ08TestState(runtime, teardownSteps);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await navigateToBoosterSection(page, 'Plugins');

			await page
				.locator('tr.ran-booster-package-row--primary')
				.filter({ hasText: PLUGIN_NAME })
				.getByRole('link', { name: /Edit settings/i })
				.click();

			await expect(
				page.getByRole('heading', { name: `Edit ${PLUGIN_NAME}` })
			).toBeVisible();
			await expect(
				page.getByLabel('Git provider', { exact: true })
			).toBeDisabled();
			await expect(
				page.getByLabel('Plugin repository', { exact: true })
			).toHaveAttribute('readonly', /^(|readonly)$/);

			// Open native <details> disclosure, browse/select `develop` via PRG List branches, set subfolder, and run Switch branch preflight -> confirmation step.
			await page
				.locator('summary', { hasText: 'Branch deployment settings' })
				.click();
			await page
				.getByRole('button', { name: 'List branches', exact: true })
				.click();
			await page
				.locator(
					`button[name="ran_booster[select_branch]"][value="${TARGET_BRANCH}"]`
				)
				.click();
			await expect(
				page.getByLabel('Repository branch', { exact: true })
			).toHaveValue(TARGET_BRANCH);
			await page
				.getByLabel('Repository subdirectory', { exact: true })
				.fill(TARGET_SUBDIRECTORY);
			await page
				.locator('button[name="ran_booster[switch_branch]"]')
				.click();

			const inlineConfirm = page.locator(
				'[data-ran-booster-branch-switch-confirm]'
			);
			await expect(inlineConfirm).toBeVisible({ timeout: 15_000 });
			await expect(inlineConfirm).toContainText(
				`Current branch main → Branch ${TARGET_BRANCH} @ ${DEVELOP_SHA.slice(0, 7)}.`
			);
			await inlineConfirm
				.locator('input[name="ran_booster[confirm_branch_switch]"]')
				.check();
			await inlineConfirm
				.locator(
					'button[name="ran_booster[confirm_branch_switch_submit]"]'
				)
				.click();

			await expect(
				page.getByRole('heading', { name: `Edit ${PLUGIN_NAME}` })
			).toBeVisible({ timeout: 20_000 });

			const afterSwitchState = readJ08PluginState(runtime);
			expect(afterSwitchState.version).toBe('2.1.0');
			expect(afterSwitchState.managedRow).toMatchObject({
				branch: TARGET_BRANCH,
				subdirectory: TARGET_SUBDIRECTORY,
				deployment_policy: 'manual',
			});

			// Follow up with a native PRG policy save (Manual -> Automatic) and verify durable DB readback.
			await page
				.locator('#ran-booster-deployment-policy')
				.selectOption('automatic');
			await page.locator('#ran-booster-package-settings-save').click();

			await expect(
				page.getByRole('heading', { name: `Edit ${PLUGIN_NAME}` })
			).toBeVisible({ timeout: 15_000 });
			expect(
				readJ08PluginState(runtime).managedRow?.deployment_policy
			).toBe('automatic');

			await assertNoHorizontalOverflow(page, 'J08 no-JS edit desktop');
			await page.setViewportSize(VIEWPORTS.mobile);
			await assertNoHorizontalOverflow(page, 'J08 no-JS edit mobile');

			const logs = assertZeroBlockedOutbound(runtime);
			expect(
				logs.stub.some((entry) => entry.endpoint === 'contents_dir')
			).toBe(true);
			assertCrossHostArchiveRedirect(logs, 'zipball', PLUGIN_REPO);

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
