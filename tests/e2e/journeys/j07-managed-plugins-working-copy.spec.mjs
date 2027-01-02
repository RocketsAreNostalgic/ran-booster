/**
 * Golden Journey J07: Managed Plugins Index & Working-Copy Guard (#1046 / #1537).
 *
 * Full-suite journey (non-smoke) plus a dedicated `@nojs` native-PRG variant.
 * Both variants install/remove disposable plugin directories, mutate Booster's
 * managed-packages table, and write deployment/removal Activity rows, so both
 * are strictly gated to a fresh harness-owned self-bootstrapped site
 * (`isHarnessOwnedSite(runtime)`).
 *
 * Verifies:
 * - Managed Plugins index renders both a normal branch-tracked plugin and a
 *   `.git`-backed working-copy plugin.
 * - `#1537` `.git` working-copy guard: displays the `Working copy` badge and
 *   protective status line, disables row `Reinstall`, excludes the working copy
 *   from bulk `Reinstall selected branches` eligibility (keeping `Apply`
 *   disabled when only the working copy is selected), and keeps `Edit settings`
 *   and Danger zone `Stop managing plugin` accessible without overwriting files.
 * - Normal managed plugin real Reinstall flow: AlertDialog single-`Escape`
 *   cancellation with trigger focus return, confirmed reinstall against the
 *   deterministic loopback provider stub, and durable Version 2.0.0 disk +
 *   Activity readback.
 * - Bulk `Reinstall selected branches` AlertDialog single-`Escape` dismissal
 *   with trigger focus return when both rows are selected (1 eligible).
 * - Unlinking the `.git` working copy preserves its files and `.git/` folder
 *   on disk while removing its managed DB record; deleting the normal managed
 *   plugin removes both its DB record and plugin directory on disk.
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
	readMaxActivityId,
	restoreOptions,
	runTeardownSteps,
	snapshotOptions,
	waitForPaintSettle,
} from '../helpers/harness-state.mjs';
import {
	assertCrossHostArchiveRedirect,
	assertOwnedFixtureFilePath,
	assertSanitizedStubJournal,
	buildStubRepository,
	cleanupOwnedActivity,
	cleanupOwnedPlugins,
	readMaxDeploymentAttemptId,
	readPluginState as readSharedPluginState,
	seedOwnedPlugins,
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

const NORMAL_SLUG = 'e2e-j07-normal-plugin';
const NORMAL_NAME = 'E2E J07 Normal Plugin';
const NORMAL_REPO = `e2e-fixtures/${NORMAL_SLUG}`;
const NORMAL_REPO_ID = '907101';

const WORKING_COPY_SLUG = 'e2e-j07-working-copy';
const WORKING_COPY_NAME = 'E2E J07 Working Copy';
const WORKING_COPY_REPO = `e2e-fixtures/${WORKING_COPY_SLUG}`;
const WORKING_COPY_REPO_ID = '907102';

const UPDATED_SHA = '4'.repeat(40);
const WORKING_COPY_SHA = '5'.repeat(40);

const WORKING_COPY_DISABLED_REASON =
	'This is a version-controlled working copy. Update it with your version-control tools.';
const DISABLED_POLICY_REASON =
	'Set Updates to Manual or Automatic before reinstalling.';
const WORKING_COPY_GIT_HEAD = 'ref: refs/heads/main\n';
const WORKING_COPY_PHP_CONTENT = [
	`${String.fromCharCode(60)}?php`,
	'/*',
	`Plugin Name: ${WORKING_COPY_NAME}`,
	'Version: 1.0.0',
	'Requires at least: 7.0',
	'Requires PHP: 8.3',
	`Update URI: https://github.com/${WORKING_COPY_REPO}`,
	'Description: Seeded J07 working-copy fixture (must survive unlink untouched)',
	'*/',
	'// E2E-J07-WORKING-COPY-SENTINEL-CONTENT',
	'',
].join('\n');

const SNAPSHOTTED_OPTIONS = ['ran_booster_repository_branch_check_evidence'];
const J07_SLUG_PATTERN = '/\\Ae2e-j07-[a-z0-9-]+\\z/';

function seedJ07Fixtures(runtime) {
	const updatedZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${NORMAL_SLUG}-v2.zip`),
		'J07 fixture write'
	);

	seedOwnedPlugins(runtime, {
		slugPattern: J07_SLUG_PATTERN,
		plugins: [
			{
				slug: NORMAL_SLUG,
				name: NORMAL_NAME,
				repo: NORMAL_REPO,
				description: 'Seeded J07 fixture',
				managedRow: {
					repository: NORMAL_REPO,
					providerRepositoryId: NORMAL_REPO_ID,
					deploymentPolicy: 'manual',
				},
			},
			{
				slug: WORKING_COPY_SLUG,
				name: WORKING_COPY_NAME,
				repo: WORKING_COPY_REPO,
				content: WORKING_COPY_PHP_CONTENT,
				gitHead: WORKING_COPY_GIT_HEAD,
				managedRow: {
					repository: WORKING_COPY_REPO,
					providerRepositoryId: WORKING_COPY_REPO_ID,
					// Seed with an update-eligible policy matching the normal plugin so #1537 working-copy protection is isolated from disabled-policy gating.
					deploymentPolicy: 'manual',
				},
			},
		],
		zips: [
			{
				path: updatedZipPath,
				entryPath: `${NORMAL_SLUG}-4444444/${NORMAL_SLUG}.php`,
				name: NORMAL_NAME,
				repo: NORMAL_REPO,
				version: '2.0.0',
				description: 'Updated J07 branch build',
			},
		],
	});

	expect(
		fs.existsSync(updatedZipPath),
		'Expected J07 updated ZIP fixture to exist before stub manifest write.'
	).toBe(true);

	writeStubManifest(
		{
			repositories: {
				[NORMAL_REPO]: buildStubRepository({
					id: NORMAL_REPO_ID,
					slug: NORMAL_SLUG,
					repo: NORMAL_REPO,
					branches: {
						main: { sha: UPDATED_SHA, zip_path: updatedZipPath },
					},
				}),
				[WORKING_COPY_REPO]: buildStubRepository({
					id: WORKING_COPY_REPO_ID,
					slug: WORKING_COPY_SLUG,
					repo: WORKING_COPY_REPO,
					branches: { main: { sha: WORKING_COPY_SHA } },
				}),
			},
			raw_downloads: {},
		},
		runtime
	);
}

function cleanupJ07Fixtures(runtime, minAttemptId) {
	cleanupOwnedPlugins(
		runtime,
		{
			slugPattern: J07_SLUG_PATTERN,
			slugs: [NORMAL_SLUG, WORKING_COPY_SLUG],
			minAttemptId,
			clearWakeupCron: true,
		},
		{ label: 'J07' }
	);
}

function cleanupJ07ActivityRows(runtime, minActivityId) {
	cleanupOwnedActivity(
		runtime,
		{
			minActivityId,
			rules: [
				{
					operations: [
						'update',
						'unlink',
						'unlink-and-delete',
						'package.unlink',
						'package.delete',
					],
					subjects: [
						`${NORMAL_SLUG}/${NORMAL_SLUG}.php`,
						`${WORKING_COPY_SLUG}/${WORKING_COPY_SLUG}.php`,
					],
				},
			],
			verifyAllAfterMinId: true,
		},
		'J07'
	);
}

function readPluginState(runtime, slug) {
	return readSharedPluginState(slug, { runtime });
}

test.describe('J07: Managed Plugins Index & Working-Copy Guard', () => {
	test('enforces .git working-copy guard, runs Reinstall with Escape cancel + confirmed update, and removes/unlinks cleanly @smoke', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J07 seeds and removes plugin fixtures, mutates Booster packages, and runs real plugin reinstalls; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			resetE2eLogs(runtime);

			const priorOptions = snapshotOptions(SNAPSHOTTED_OPTIONS, {
				runtime,
			});
			teardownSteps.push([
				'options-restore',
				() => restoreOptions(priorOptions, { runtime }),
			]);

			const preTestMaxActivityId = readMaxActivityId({ runtime });
			teardownSteps.push([
				'j07-activity-cleanup',
				() => cleanupJ07ActivityRows(runtime, preTestMaxActivityId),
			]);

			const priorMaxAttemptId = readMaxDeploymentAttemptId(runtime);
			teardownSteps.push([
				'j07-fixtures-cleanup',
				() => cleanupJ07Fixtures(runtime, priorMaxAttemptId),
			]);
			seedJ07Fixtures(runtime);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await navigateToBoosterSection(page, 'Plugins');

			await expect(
				page.getByRole('heading', { name: 'Managed Plugins', level: 2 })
			).toBeVisible();

			const normalRow = page
				.locator('tr.ran-booster-package-row--primary')
				.filter({ hasText: NORMAL_NAME });
			const workingCopyRow = page
				.locator('tr.ran-booster-package-row--primary')
				.filter({ hasText: WORKING_COPY_NAME });
			await expect(normalRow).toHaveCount(1);
			await expect(workingCopyRow).toHaveCount(1);

			// 1. Verify #1537 .git working-copy guard (isolated from disabled-policy gating):
			// both fixtures carry deployment_policy='manual', so row Reinstall is disabled
			// specifically because of the working-copy guard with working-copy-specific reason wording.
			await expect(
				workingCopyRow.getByText('Working copy', { exact: true })
			).toBeVisible();
			await expect(workingCopyRow).toContainText(
				'Working copy: Booster never overwrites these files. Updates are off.'
			);
			const workingCopyReinstall = workingCopyRow.getByRole('button', {
				name: 'Reinstall',
				exact: true,
			});
			await expect(workingCopyReinstall).toBeDisabled();
			await expect(workingCopyReinstall).toHaveAttribute(
				'aria-disabled',
				'true'
			);
			await expect(workingCopyReinstall).toHaveAttribute(
				'data-update-can-run',
				'0'
			);
			const wcReasonId =
				await workingCopyReinstall.getAttribute('aria-describedby');
			expect(wcReasonId).toBeTruthy();
			const wcReasonText = await page
				.locator(`#${wcReasonId}`)
				.textContent();
			expect(wcReasonText?.trim()).toBe(WORKING_COPY_DISABLED_REASON);
			expect(wcReasonText).not.toContain(DISABLED_POLICY_REASON);
			const workingCopyEditLink = workingCopyRow.getByRole('link', {
				name: /Edit settings/i,
			});
			await expect(workingCopyEditLink).toBeVisible();

			await assertNoHorizontalOverflow(
				page,
				'J07 managed plugins desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J07',
				state: 'managed-plugins-index-initial',
				media: 'default',
			});

			// 2. Verify bulk Reinstall excludes the .git working copy while keeping Apply disabled when only it is selected.
			const bulkActionSelect = page.getByLabel('Select bulk action');
			const bulkApplyButton = page.getByRole('button', {
				name: 'Apply',
				exact: true,
			});
			const workingCopyCheckbox = workingCopyRow.getByRole('checkbox', {
				name: `Select ${WORKING_COPY_NAME}`,
			});
			const normalCheckbox = normalRow.getByRole('checkbox', {
				name: `Select ${NORMAL_NAME}`,
			});
			await expect(workingCopyCheckbox).toHaveAttribute(
				'data-ran-booster-branch-reinstall-eligible',
				'0'
			);
			await expect(normalCheckbox).toHaveAttribute(
				'data-ran-booster-branch-reinstall-eligible',
				'1'
			);

			await workingCopyCheckbox.check();
			await bulkActionSelect.selectOption('queue-update');
			await expect(
				page.getByText(
					'1 plugin selected. 0 eligible for branch Reinstall.'
				)
			).toBeVisible();
			await expect(bulkApplyButton).toBeDisabled();

			// Selecting both shows 1 eligible; opening bulk Reinstall AlertDialog and pressing Escape returns focus to Apply.
			await normalCheckbox.check();
			await expect(
				page.getByText(
					'2 plugins selected. 1 eligible for branch Reinstall.'
				)
			).toBeVisible();
			await expect(bulkApplyButton).toBeEnabled();
			await bulkApplyButton.click();
			const bulkConfirmDialog = page.getByRole('alertdialog', {
				name: 'Reinstall selected branches',
			});
			await expect(bulkConfirmDialog).toBeVisible();
			await scanBoosterAccessibility(page, {
				journey: 'J07',
				state: 'bulk-reinstall-alertdialog',
				media: 'default',
			});
			await page.keyboard.press('Escape');
			await expect(bulkConfirmDialog).toHaveCount(0);
			await expect(bulkApplyButton).toBeFocused();

			await workingCopyCheckbox.uncheck();
			await normalCheckbox.uncheck();

			// 3. Exercise normal plugin Reinstall dialog: single-Escape cancel + focus return, then confirmed real update.
			const normalReinstallButton = normalRow.getByRole('button', {
				name: 'Reinstall',
				exact: true,
			});
			await expect(normalReinstallButton).toBeEnabled();
			await normalReinstallButton.click();
			const reinstallDialog = page.getByRole('alertdialog', {
				name: `Reinstall ${NORMAL_NAME}?`,
			});
			await expect(reinstallDialog).toBeVisible();
			await scanBoosterAccessibility(page, {
				journey: 'J07',
				state: 'row-reinstall-alertdialog',
				media: 'default',
			});
			await page.keyboard.press('Escape');
			await expect(reinstallDialog).toHaveCount(0);
			await expect(normalReinstallButton).toBeFocused();

			await normalReinstallButton.scrollIntoViewIfNeeded();
			await assertStableSwap(
				page,
				async () => {
					await normalReinstallButton.click();
					await expect(reinstallDialog).toBeVisible();
					const confirmBtn = reinstallDialog.getByRole('button', {
						name: 'Reinstall',
						exact: true,
					});
					const [response] = await Promise.all([
						page.waitForResponse(
							(r) =>
								r.request().method() === 'POST' &&
								r.request().headers()['hx-request'] ===
									'true' &&
								r.url().includes('page=ran-booster-plugins') &&
								(r.request().postData() || '').includes(
									'update-plugin'
								),
							{ timeout: 20_000 }
						),
						confirmBtn.click(),
					]);
					expect(response.ok()).toBe(true);
					await expect(reinstallDialog).toHaveCount(0);
					await expect
						.poll(
							() => readPluginState(runtime, NORMAL_SLUG).version,
							{ timeout: 20_000 }
						)
						.toBe('2.0.0');
					await expect(normalReinstallButton).not.toHaveAttribute(
						'aria-busy',
						'true'
					);
				},
				{ context: 'J07 reinstall' }
			);

			// Verify Activity recorded a succeeded update for the normal plugin.
			const updateActivity = readSharedPluginState(NORMAL_SLUG, {
				runtime,
				activityQuery: {
					minActivityId: preTestMaxActivityId,
					operation: 'update',
					subjects: [`${NORMAL_SLUG}/${NORMAL_SLUG}.php`],
				},
			}).activity;
			expect(Number(updateActivity?.id)).toBeGreaterThan(
				preTestMaxActivityId
			);
			expect(updateActivity?.status).toBe('succeeded');

			// Forced-colors + reduced-motion scan and mobile containment on Managed Plugins index.
			await page.reload({ waitUntil: 'domcontentloaded' });
			await page.emulateMedia({
				forcedColors: 'active',
				reducedMotion: 'reduce',
			});
			await waitForPaintSettle(page);
			await assertNoHorizontalOverflow(
				page,
				'J07 managed plugins forced-colors desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J07',
				state: 'managed-plugins-forced-colors',
				media: 'forced-colors+reduced-motion',
			});
			await page.emulateMedia({
				forcedColors: 'none',
				reducedMotion: 'no-preference',
			});
			await page.setViewportSize(VIEWPORTS.mobile);
			await assertNoHorizontalOverflow(
				page,
				'J07 managed plugins mobile'
			);
			await page.setViewportSize(VIEWPORTS.desktop);

			// 4. Open .git working copy Edit settings -> verify working-copy guard & unlink cleanly without altering files on disk.
			await page
				.locator('tr.ran-booster-package-row--primary')
				.filter({ hasText: WORKING_COPY_NAME })
				.getByRole('link', { name: /Edit settings/i })
				.click();
			await expect(
				page.getByRole('heading', {
					name: `Edit ${WORKING_COPY_NAME}`,
				})
			).toBeVisible();
			await expect(
				page.getByText('Working copy', { exact: true }).first()
			).toBeVisible();
			const editReinstallButton = page.getByRole('button', {
				name: 'Reinstall',
				exact: true,
			});
			await expect(editReinstallButton).toBeDisabled();
			await expect(editReinstallButton).toHaveAttribute(
				'data-ran-booster-working-copy',
				'1'
			);
			await expect(editReinstallButton).toHaveAttribute(
				'data-update-can-run',
				'0'
			);
			const editReasonId =
				await editReinstallButton.getAttribute('aria-describedby');
			expect(editReasonId).toBeTruthy();
			await expect(page.locator(`#${editReasonId}`)).toHaveText(
				WORKING_COPY_DISABLED_REASON
			);
			await expect(
				page.locator('[data-ran-booster-working-copy-reason]')
			).toContainText(WORKING_COPY_DISABLED_REASON);

			const dangerDisclosure = page
				.getByRole('button', { name: /Danger zone/i })
				.or(page.locator('summary', { hasText: 'Danger zone' }))
				.first();
			await dangerDisclosure.click();
			await scanBoosterAccessibility(page, {
				journey: 'J07',
				state: 'working-copy-edit-danger-zone',
				media: 'default',
			});

			const unlinkCheckbox = page.getByLabel(
				'I understand Booster will stop managing this plugin.'
			);
			const stopManagingButton = page.getByRole('button', {
				name: 'Stop managing plugin',
				exact: true,
			});
			await expect(stopManagingButton).toBeDisabled();
			await unlinkCheckbox.check();
			await expect(stopManagingButton).toBeEnabled();
			await stopManagingButton.click();

			await expect(
				page.getByRole('heading', { name: 'Managed Plugins', level: 2 })
			).toBeVisible({ timeout: 15_000 });
			await expect(
				page
					.locator('tr.ran-booster-package-row--primary')
					.filter({ hasText: WORKING_COPY_NAME })
			).toHaveCount(0);

			const wcAfterUnlink = readPluginState(runtime, WORKING_COPY_SLUG);
			expect(wcAfterUnlink.managedRow).toBeNull();
			expect(wcAfterUnlink.dirExists).toBe(true);
			expect(wcAfterUnlink.gitDirExists).toBe(true);
			expect(wcAfterUnlink.pluginFileContent).toBe(
				WORKING_COPY_PHP_CONTENT
			);
			expect(wcAfterUnlink.gitHeadContent).toBe(WORKING_COPY_GIT_HEAD);

			// 5. Stop managing and delete the normal plugin -> verify both DB row and plugin directory removed.
			await page
				.locator('tr.ran-booster-package-row--primary')
				.filter({ hasText: NORMAL_NAME })
				.getByRole('link', { name: /Edit settings/i })
				.click();
			await expect(
				page.getByRole('heading', { name: `Edit ${NORMAL_NAME}` })
			).toBeVisible();
			await page
				.getByRole('button', { name: /Danger zone/i })
				.or(page.locator('summary', { hasText: 'Danger zone' }))
				.first()
				.click();
			const deleteCheckbox = page.getByLabel(
				'I understand this will remove the plugin from this WordPress site.'
			);
			const deleteButton = page.getByRole('button', {
				name: 'Stop managing and delete plugin',
				exact: true,
			});
			await expect(deleteButton).toBeDisabled();
			await deleteCheckbox.check();
			await expect(deleteButton).toBeEnabled();
			await deleteButton.click();

			await expect(
				page.getByRole('heading', { name: 'Managed Plugins', level: 2 })
			).toBeVisible({ timeout: 15_000 });
			await expect(
				page
					.locator('tr.ran-booster-package-row--primary')
					.filter({ hasText: NORMAL_NAME })
			).toHaveCount(0);

			const normalAfterDelete = readPluginState(runtime, NORMAL_SLUG);
			expect(normalAfterDelete.managedRow).toBeNull();
			expect(normalAfterDelete.dirExists).toBe(false);

			const logs = assertZeroBlockedOutbound(runtime);
			assertCrossHostArchiveRedirect(logs, 'zipball', NORMAL_REPO);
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

	test('enforces .git working-copy guard and executes native PRG Reinstall and unlink without JavaScript @nojs-smoke @nojs', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J07 @nojs seeds and mutates plugin fixtures and runs real PRG reinstall/unlink; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			resetE2eLogs(runtime);

			const priorOptions = snapshotOptions(SNAPSHOTTED_OPTIONS, {
				runtime,
			});
			teardownSteps.push([
				'options-restore',
				() => restoreOptions(priorOptions, { runtime }),
			]);

			const preTestMaxActivityId = readMaxActivityId({ runtime });
			teardownSteps.push([
				'j07-activity-cleanup',
				() => cleanupJ07ActivityRows(runtime, preTestMaxActivityId),
			]);

			const priorMaxAttemptId = readMaxDeploymentAttemptId(runtime);
			teardownSteps.push([
				'j07-fixtures-cleanup',
				() => cleanupJ07Fixtures(runtime, priorMaxAttemptId),
			]);
			seedJ07Fixtures(runtime);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await navigateToBoosterSection(page, 'Plugins');

			await expect(
				page.getByRole('heading', { name: 'Managed Plugins', level: 2 })
			).toBeVisible();

			const normalRow = page
				.locator('tr.ran-booster-package-row--primary')
				.filter({ hasText: NORMAL_NAME });
			const workingCopyRow = page
				.locator('tr.ran-booster-package-row--primary')
				.filter({ hasText: WORKING_COPY_NAME });
			await expect(normalRow).toHaveCount(1);
			await expect(workingCopyRow).toHaveCount(1);

			// Verify .git working-copy guard (isolated from disabled policy) without JS.
			await expect(
				workingCopyRow.getByText('Working copy', { exact: true })
			).toBeVisible();
			const wcReinstall = workingCopyRow.getByRole('button', {
				name: 'Reinstall',
				exact: true,
			});
			await expect(wcReinstall).toBeDisabled();
			await expect(wcReinstall).toHaveAttribute('aria-disabled', 'true');
			await expect(wcReinstall).toHaveAttribute(
				'title',
				WORKING_COPY_DISABLED_REASON
			);

			// Submit native PRG Reinstall for normal managed plugin and confirm v2.0.0 installed on disk.
			await normalRow
				.getByRole('button', { name: 'Reinstall', exact: true })
				.click();
			await expect(
				page.getByRole('heading', { name: 'Managed Plugins', level: 2 })
			).toBeVisible({ timeout: 20_000 });
			expect(readPluginState(runtime, NORMAL_SLUG).version).toBe('2.0.0');

			// Open working copy Edit settings and unlink via native PRG form without altering files on disk.
			await page
				.locator('tr.ran-booster-package-row--primary')
				.filter({ hasText: WORKING_COPY_NAME })
				.getByRole('link', { name: /Edit settings/i })
				.click();
			await expect(
				page.getByRole('heading', {
					name: `Edit ${WORKING_COPY_NAME}`,
				})
			).toBeVisible();
			const nojsEditReinstall = page.getByRole('button', {
				name: 'Reinstall',
				exact: true,
			});
			await expect(nojsEditReinstall).toBeDisabled();
			await expect(nojsEditReinstall).toHaveAttribute(
				'title',
				WORKING_COPY_DISABLED_REASON
			);
			await page.locator('summary', { hasText: 'Danger zone' }).click();
			await page
				.getByLabel(
					'I understand Booster will stop managing this plugin.'
				)
				.check();
			await page
				.getByRole('button', {
					name: 'Stop managing plugin',
					exact: true,
				})
				.click();

			await expect(
				page.getByRole('heading', { name: 'Managed Plugins', level: 2 })
			).toBeVisible({ timeout: 15_000 });
			await expect(
				page
					.locator('tr.ran-booster-package-row--primary')
					.filter({ hasText: WORKING_COPY_NAME })
			).toHaveCount(0);

			const wcAfterUnlink = readPluginState(runtime, WORKING_COPY_SLUG);
			expect(wcAfterUnlink.managedRow).toBeNull();
			expect(wcAfterUnlink.dirExists).toBe(true);
			expect(wcAfterUnlink.gitDirExists).toBe(true);
			expect(wcAfterUnlink.pluginFileContent).toBe(
				WORKING_COPY_PHP_CONTENT
			);
			expect(wcAfterUnlink.gitHeadContent).toBe(WORKING_COPY_GIT_HEAD);

			await assertNoHorizontalOverflow(page, 'J07 no-JS plugins desktop');
			await page.setViewportSize(VIEWPORTS.mobile);
			await assertNoHorizontalOverflow(page, 'J07 no-JS plugins mobile');

			assertZeroBlockedOutbound(runtime);
			await assertNoPhpErrors(page, {
				logOffset: phpLogOffset,
				runtime,
			});
			errors.assertClean();
		} finally {
			runTeardownSteps([...teardownSteps].reverse());
		}
	});

	test('polls live package-progress OOB without replacing unchanged buttons, settles multi-row summary, and preserves keyboard focus and #1146 tooltips', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J07 live package-progress polling seeds disposable plugins and mutates deployment attempts; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const pollA = {
			slug: 'e2e-j07-poll-a',
			name: 'E2E J07 Poll Alpha',
			repo: 'e2e-fixtures/e2e-j07-poll-a',
			id: '907201',
		};
		const pollB = {
			slug: 'e2e-j07-poll-b',
			name: 'E2E J07 Poll Bravo',
			repo: 'e2e-fixtures/e2e-j07-poll-b',
			id: '907202',
		};
		const teardownSteps = [];

		try {
			resetE2eLogs(runtime);
			const priorOptions = snapshotOptions(SNAPSHOTTED_OPTIONS, {
				runtime,
			});
			teardownSteps.push([
				'options-restore',
				() => restoreOptions(priorOptions, { runtime }),
			]);
			const preMaxAct = readMaxActivityId({ runtime });
			teardownSteps.push([
				'j07-poll-activity-cleanup',
				() =>
					cleanupOwnedActivity(
						runtime,
						{
							minActivityId: preMaxAct,
							rules: [
								{
									operations: ['update'],
									subjects: [pollA, pollB].map(
										(p) => `${p.slug}/${p.slug}.php`
									),
								},
							],
							verifyAllAfterMinId: true,
						},
						'J07-poll'
					),
			]);
			const priorMaxAttempt = readMaxDeploymentAttemptId(runtime);
			teardownSteps.push([
				'j07-poll-fixtures-cleanup',
				() =>
					cleanupOwnedPlugins(
						runtime,
						{
							slugPattern: J07_SLUG_PATTERN,
							slugs: [pollA.slug, pollB.slug],
							minAttemptId: priorMaxAttempt,
							clearWakeupCron: true,
						},
						{ label: 'J07-poll' }
					),
			]);

			seedOwnedPlugins(runtime, {
				slugPattern: J07_SLUG_PATTERN,
				plugins: [pollA, pollB].map((p) => ({
					slug: p.slug,
					name: p.name,
					repo: p.repo,
					description: 'Seeded J07 live progress fixture',
					managedRow: {
						repository: p.repo,
						providerRepositoryId: p.id,
						deploymentPolicy: 'manual',
					},
				})),
			});
			writeStubManifest(
				{
					repositories: Object.fromEntries(
						[pollA, pollB].map((p) => [
							p.repo,
							buildStubRepository({
								id: p.id,
								slug: p.slug,
								repo: p.repo,
								branches: { main: { sha: UPDATED_SHA } },
							}),
						])
					),
					raw_downloads: {},
				},
				runtime
			);

			const updateAttempt = (attemptId, state, outcome = null) =>
				wpEval(
					`global $wpdb;
					$p = json_decode((string) file_get_contents('php://stdin'), true);
					$tbl = $wpdb->prefix . 'ran_booster_deployment_attempts';
					$data = array('state' => (string) $p['state']);
					if (null !== $p['outcome']) {
						$data['outcome_code'] = (string) $p['outcome'];
						$data['finished_at'] = gmdate('Y-m-d H:i:s');
					}
					$wpdb->update($tbl, $data, array('id' => (int) $p['id']));`,
					{},
					{
						runtime,
						input: JSON.stringify({
							id: Number(attemptId),
							state,
							outcome,
						}),
					}
				);

			const waitProgressPoll = (attemptId, expectedStatus) =>
				page.waitForResponse(
					(r) =>
						r.request().method() === 'POST' &&
						r.url().includes('admin-ajax.php') &&
						(r.request().postData() || '').includes(
							'ran_booster_package_update_progress'
						) &&
						(r.request().postData() || '').includes(
							`attempts%5B${attemptId}%5D`
						) &&
						r.status() === expectedStatus,
					{ timeout: 15_000 }
				);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);
			await loginAsAdmin(page, runtime);
			await navigateToBoosterSection(page, 'Plugins');

			const rowA = page
				.locator('tr.ran-booster-package-row--primary')
				.filter({ hasText: pollA.name });
			const rowB = page
				.locator('tr.ran-booster-package-row--primary')
				.filter({ hasText: pollB.name });
			await rowA
				.getByRole('checkbox', { name: `Select ${pollA.name}` })
				.check();
			await rowB
				.getByRole('checkbox', { name: `Select ${pollB.name}` })
				.check();
			await page
				.getByLabel('Select bulk action')
				.selectOption('queue-update');
			await page
				.getByRole('button', { name: 'Apply', exact: true })
				.click();
			const bulkDialog = page.getByRole('alertdialog', {
				name: 'Reinstall selected branches',
			});
			await expect(bulkDialog).toBeVisible();
			await bulkDialog
				.getByRole('button', { name: 'Reinstall', exact: true })
				.click();

			const summary = page.locator('[data-ran-booster-update-summary]');
			const summaryMsg = summary.locator(
				'[data-ran-booster-update-summary-message]'
			);
			await expect(summaryMsg).toContainText(
				'Queued: 2. Reinstalling: 0. Skipped: 0.',
				{ timeout: 15_000 }
			);
			const idA = await rowA.getAttribute('data-attempt-id');
			const idB = await rowB.getAttribute('data-attempt-id');
			expect(idA).toMatch(/^[1-9][0-9]*$/);
			expect(idB).toMatch(/^[1-9][0-9]*$/);

			// 1. Focus in-progress Row A Reinstall button: #1146 tooltip opens and button is keyboard-focusable.
			const btnA = rowA.locator('[data-ran-booster-update-button]');
			const tipA = rowA.locator('[role="tooltip"]');
			await btnA.focus();
			await expect(btnA).toBeFocused();
			await expect(btnA).toHaveAttribute('aria-disabled', 'true');
			await expect(btnA).toHaveAttribute('aria-busy', 'true');
			await expect(tipA).toBeVisible();
			await expect(tipA).toHaveText(
				'A reinstall is already in progress.'
			);
			await btnA.evaluate((el) => {
				window.__j07BtnA = el;
			});

			// 2. Unchanged every-3s tick (queued -> queued) emits empty HTML, keeps exact DOM node, focus, and tooltip.
			const unchangedResp = await waitProgressPoll(idA, 200);
			expect(await unchangedResp.text()).toBe('');
			expect(await btnA.evaluate((el) => el === window.__j07BtnA)).toBe(
				true
			);
			await expect(btnA).toBeFocused();
			await expect(tipA).toBeVisible();

			// 3. In-progress transition (queued -> running) swaps label/badges only — button DOM identity, focus, and tooltip stay intact.
			updateAttempt(idA, 'running');
			const runningPoll = waitProgressPoll(idA, 200);
			await rowA
				.locator('[data-ran-booster-poll="package-progress"]')
				.evaluate((el) =>
					window.htmx.trigger(el, 'ran-booster:poll-refresh')
				);
			expect(await (await runningPoll).text()).not.toContain(
				'ran-booster-update-control-'
			);
			await expect(btnA).toHaveText('Reinstall in progress…');
			await expect(summaryMsg).toContainText(
				'Queued: 1. Reinstalling: 1. Skipped: 0.'
			);
			expect(await btnA.evaluate((el) => el === window.__j07BtnA)).toBe(
				true
			);
			await expect(btnA).toBeFocused();
			await expect(tipA).toBeVisible();

			// 4. Terminal settlement (286) on Row A -> succeeded: button OOB-swaps to enabled, restores focus, removes poller.
			updateAttempt(idA, 'succeeded', 'deployed');
			const settledAPoll = waitProgressPoll(idA, 286);
			await rowA
				.locator('[data-ran-booster-poll="package-progress"]')
				.evaluate((el) =>
					window.htmx.trigger(el, 'ran-booster:poll-refresh')
				);
			await settledAPoll;
			await expect(btnA).toHaveText('Reinstall');
			await expect(btnA).toBeEnabled();
			await expect(btnA).toHaveAttribute('aria-disabled', 'false');
			await expect(btnA).toBeFocused();
			await expect(tipA).toBeHidden();
			await expect(
				rowA.locator('[data-ran-booster-poll="package-progress"]')
			).toHaveCount(0);
			expect(await btnA.evaluate((el) => el === window.__j07BtnA)).toBe(
				false
			);
			await expect(summaryMsg).toContainText(
				'Queued: 1. Reinstalling: 0. Skipped: 0.'
			);

			// 5. Focus Row B button, settle Row B -> needs_attention (286): focus restores onto disabled button, new #1146 tooltip opens and dismisses on Escape, summary finishes with warning.
			const btnB = rowB.locator('[data-ran-booster-update-button]');
			const tipB = rowB.locator('[role="tooltip"]');
			await btnB.focus();
			await expect(btnB).toBeFocused();
			await expect(tipB).toBeVisible();
			updateAttempt(idB, 'needs_attention', 'interrupted');
			const settledBPoll = waitProgressPoll(idB, 286);
			await rowB
				.locator('[data-ran-booster-poll="package-progress"]')
				.evaluate((el) =>
					window.htmx.trigger(el, 'ran-booster:poll-refresh')
				);
			await settledBPoll;
			await expect(btnB).toHaveText('Needs attention');
			await expect(btnB).toBeDisabled();
			await expect(btnB).toHaveAttribute('aria-disabled', 'true');
			await expect(btnB).toBeFocused();
			await expect(tipB).toBeVisible();
			await expect(tipB).toHaveText(
				'Review the prior deployment in Activity before reinstalling.'
			);
			await page.keyboard.press('Escape');
			await expect(tipB).toBeHidden();
			await expect(btnB).toBeFocused();
			await expect(summaryMsg).toContainText(
				'Booster reinstalls have finished. Review the package statuses below. Skipped: 0.'
			);
			await expect(summary).toHaveAttribute(
				'data-ran-booster-ui-notice-intent',
				'warning'
			);

			await scanBoosterAccessibility(page, {
				journey: 'J07',
				state: 'live-progress-oob-settled',
				media: 'default',
			});
			assertZeroBlockedOutbound(runtime);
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
