/**
 * On-demand Degraded Screens Playwright Suite — Categories 5, 6, 7, and 8.
 *
 * Covers deployments & working copies, Releases & Switch-to-Releases failures,
 * webhook management failures, and Transporter / Migrator edge states.
 */

import { expect, test } from '@playwright/test';
import {
	assertMinimumTargetSize,
	assertNoHorizontalOverflow,
	VIEWPORTS,
} from '../helpers/geometry.mjs';
import { waitForPaintSettle } from '../helpers/harness-state.mjs';
import { wpEval } from '../helpers/session.mjs';
import {
	buildStubRelease,
	buildStubRepo,
	cleanupPluginFixtures,
	createDegradedSuite,
	provisionStorageAndSecrets,
	readWebhookSecretProbe,
	seedWebhookUpsertProvenance,
	seedWordPressOrgUpdateTransient,
} from './scenario-runner.mjs';

const WEBHOOK_OP_ENDPOINT =
	'wp-admin\\/admin-post\\.php\\?action=ran_booster_repository_webhook_management_operation';

function activityDetailPath(attempt) {
	return `admin.php?page=ran-booster&tab=troubleshooting&panel=activity&attempt=${encodeURIComponent(String(attempt.id))}&reference=${encodeURIComponent(attempt.correlationId)}`;
}

function bpPkg(slug, displayName, repoId, overrides = {}) {
	return {
		identifier: `${slug}/${slug}.php`,
		displayName,
		repo: `e2e-fixtures/${slug}`,
		repoId,
		branch: 'main',
		...overrides,
	};
}

function createReleaseZip(ctx, label, slug, name, version, repo) {
	return ctx.createZip(label, {
		zipFilename: `${slug}-${version}.zip`,
		slug,
		name,
		version,
		updateUri: `https://github.com/${repo}`,
	});
}

async function openSwitchToReleases(page) {
	const toggle = page
		.getByRole('button', { name: /Switch to releases/i })
		.or(page.locator('summary', { hasText: 'Switch to releases' }))
		.first();
	await expect(toggle).toBeVisible();
	await toggle.click();
}

async function submitWebhookSetup(
	page,
	credentialId,
	{ optionalProfile = false } = {}
) {
	await page
		.locator('#repository-webhook-management-saved-credential')
		.selectOption(credentialId);
	const profileSelect = page.locator(
		'#repository-webhook-management-webhook-profile'
	);
	if (
		!optionalProfile ||
		(await profileSelect.isVisible().catch(() => false))
	) {
		await profileSelect.selectOption('create_repository_secret');
	}
	await page.getByRole('button', { name: 'Set up', exact: true }).click();
}

const suite = createDegradedSuite();

test.describe('Degraded Screens Suite — Categories 5, 6, 7, and 8', () => {
	suite.installHooks(test);
	const scenario = (spec) =>
		test(spec.title, ({ page }) => suite.runScenario(page, spec));
	// ---------------------------------------------------------------------
	// Category 5: Deployments, package safety & working copies
	// ---------------------------------------------------------------------

	scenario({
		title: 'Category 5: stalled deployment worker (> 30 min) reconcile UI in Activity detail',
		id: 'cat5-stalled-worker-reconcile-activity',
		setup(ctx) {
			const slug = 'e2e-ds-stalled-plugin';
			const repo = `e2e-fixtures/${slug}`;
			const repoId = '921501';
			ctx.seedPlugins([
				{
					slug,
					name: 'E2E DS Stalled Worker Plugin',
					managed: true,
					repo,
					repoId,
					policy: 'automatic',
				},
			]);
			return ctx.seedAttempt({
				slug,
				repo,
				repoId,
				state: 'running',
				ageSeconds: 45 * 60,
				mutationStarted: true,
				finished: false,
			});
		},
		adminPath: activityDetailPath,
		async verify({ page }) {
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
		},
	});

	scenario({
		title: 'Category 5: held Needs attention push with Before you retry warning & Allow retry form',
		id: 'cat5-held-needs-attention-and-failed-detail',
		setup(ctx) {
			const slug = 'e2e-ds-held-plugin';
			const repo = `e2e-fixtures/${slug}`;
			const repoId = '921502';
			ctx.seedPlugins([
				{
					slug,
					name: 'E2E DS Held Push Plugin',
					managed: true,
					repo,
					repoId,
					policy: 'automatic',
				},
			]);
			return ctx.seedAttempt({
				slug,
				repo,
				repoId,
				state: 'needs_attention',
				outcomeCode: 'restoration_uncertain',
				ageSeconds: 180,
				mutationStarted: true,
				finished: true,
			});
		},
		adminPath: activityDetailPath,
		async verify({ page }) {
			await expect(
				page.getByRole('heading', {
					name: 'Before you retry',
					level: 4,
				})
			).toBeVisible();
			await expect(
				page.getByRole('link', {
					name: 'recovery steps',
					exact: true,
				})
			).toBeVisible();
			await expect(
				page.getByLabel(
					"I have checked the package's current state and want to allow another deployment."
				)
			).toBeVisible();
		},
	});

	scenario({
		title: 'Category 5: local .git working copy blocked Reinstall & Danger Zone delete refusal',
		id: 'cat5-working-copy-danger-zone-and-reinstall-blocked',
		section: 'Plugins',
		setup(ctx) {
			const slug = 'e2e-ds-working-copy';
			ctx.seedPlugins([
				{
					slug,
					name: 'E2E DS Working Copy Plugin',
					managed: true,
					gitDir: true,
					repoId: '921503',
					policy: 'manual',
				},
			]);
			return { slug };
		},
		async verify(ctx, { slug }) {
			const { page } = ctx;
			const row = page
				.locator('.ran-booster-package-row--primary')
				.filter({ hasText: 'E2E DS Working Copy Plugin' })
				.first();
			await expect(row).toBeVisible();
			await expect(row).toContainText('Working copy');
			await ctx.assertAxeClean('cat5-working-copy-index');

			await ctx.gotoPackageEdit(slug);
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

			const dangerZone = await ctx.openDangerZone();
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
		},
	});

	scenario({
		title: 'Category 5: paused Branch sources notice & Core status resilience with malformed add-on filter',
		id: 'cat5-paused-branch-sources-and-malformed-addon-badge',
		constants: { WP_ENVIRONMENT_TYPE: 'production' },
		section: 'Plugins',
		setup(ctx) {
			ctx.installMuPlugin(
				'e2e-ds-malformed-badge.php',
				`add_filter( 'ran_booster_admin_package_management_rows', static function ( $rows ) { if ( is_array( $rows ) ) { foreach ( $rows as &$row ) { if ( is_array( $row ) ) { $row['badges'] = array( array( 'label' => array( 'malformed' ), 'tone' => 12345 ) ); } } } return $rows; }, 99 );`
			);
			const slug = 'e2e-ds-paused-branch';
			const repo = `e2e-fixtures/${slug}`;
			const repoId = '921504';
			ctx.seedPlugins([
				{
					slug,
					name: 'E2E DS Paused Branch Plugin',
					managed: true,
					repo,
					repoId,
					policy: 'automatic',
				},
			]);
			const attempt = ctx.seedAttempt({
				slug,
				repo,
				repoId,
				state: 'failed',
				outcomeCode: 'archive_download_failed',
				ageSeconds: 120,
				mutationStarted: false,
				finished: true,
			});
			return { slug, attempt };
		},
		async verify({ page }) {
			const pausedRow = page
				.locator('.ran-booster-package-row--primary')
				.filter({ hasText: 'E2E DS Paused Branch Plugin' })
				.first();
			await expect(pausedRow).toBeVisible();
			await expect(pausedRow).toContainText('Paused');
		},
		async afterCapture(ctx, { slug, attempt }) {
			await ctx.gotoPackageEdit(slug);
			await expect(
				ctx.page.getByText(
					/Changes here are saved and apply only when re-enabled/i
				)
			).toBeVisible();
			await ctx.assertAxeClean('cat5-paused-branch-edit');

			await ctx.gotoAdmin(activityDetailPath(attempt));
			await expect(
				ctx.page.getByText(/Failed|archive_download_failed/i).first()
			).toBeVisible();
			await ctx.assertAxeClean('cat5-failed-attempt-detail');

			ctx.setConstants({});
			await ctx.gotoAdmin('admin.php?page=ran-booster-plugins');
			const failedRow = ctx.page
				.locator('.ran-booster-package-row--primary')
				.filter({ hasText: 'E2E DS Paused Branch Plugin' })
				.first();
			await expect(failedRow).toBeVisible();
			await expect(failedRow).toHaveAttribute(
				'data-attempt-state',
				'failed'
			);
			await expect(failedRow).toContainText(/Update failed|Failed/i);
			await ctx.assertAxeClean('cat5-failed-list-row-malformed-addon');
		},
	});

	scenario({
		title: 'Category 5: working-copy Connect guard (.git) on Install New Plugin',
		id: 'cat5-subfolder-install-and-working-copy-connect',
		adminPath: `admin.php?page=ran-booster-plugins-create&connect=${encodeURIComponent('e2e-ds-unmanaged-wc/e2e-ds-unmanaged-wc.php')}`,
		setup(ctx) {
			const monoRepo = 'e2e-fixtures/e2e-ds-monorepo';
			const monoRepoId = '921505';
			const subZip = ctx.createZip('monorepo', {
				zipFilename: 'e2e-ds-monorepo-main.zip',
				slug: 'e2e-ds-monorepo-addon',
				name: 'E2E DS Monorepo Subfolder Addon',
				rootDir: 'e2e-ds-monorepo-main/packages/addon',
				entryPath:
					'e2e-ds-monorepo-main/packages/addon/e2e-ds-monorepo-addon.php',
				updateUri: `https://github.com/${monoRepo}`,
			});
			ctx.seedPlugins([
				{
					slug: 'e2e-ds-monorepo-root',
					name: 'E2E DS Monorepo Root',
					managed: true,
					repo: monoRepo,
					repoId: monoRepoId,
				},
				{
					slug: 'e2e-ds-unmanaged-wc',
					name: 'E2E DS Unmanaged Working Copy',
					managed: false,
					gitDir: true,
					repo: 'e2e-fixtures/e2e-ds-unmanaged-wc',
				},
			]);
			ctx.stubManifest({
				[monoRepo]: buildStubRepo(monoRepo, monoRepoId, {
					sha: 'c',
					zipPath: subZip.zipPath,
					directories: ['packages/addon'],
				}),
			});
		},
		async verify({ page }) {
			await expect(
				page.locator('#ran-booster-package-create-heading')
			).toBeVisible();
			await expect(
				page.getByText('This plugin is a working copy (.git).')
			).toBeVisible();
		},
	});

	scenario({
		title: 'Category 5: subfolder install lookup when repository root is already managed',
		id: 'cat5-subfolder-install-root-already-managed',
		adminPath: 'admin.php?page=ran-booster-plugins-create',
		setup(ctx) {
			const monoRepo = 'e2e-fixtures/e2e-ds-sublook-mono';
			const monoRepoId = '921515';
			const subZip = ctx.createZip('sublook', {
				zipFilename: 'e2e-ds-sublook-mono-main.zip',
				slug: 'e2e-ds-sublook-addon',
				name: 'E2E DS Sublook Addon',
				rootDir: 'e2e-ds-sublook-mono-main/packages/addon',
				entryPath:
					'e2e-ds-sublook-mono-main/packages/addon/e2e-ds-sublook-addon.php',
				updateUri: `https://github.com/${monoRepo}`,
			});
			ctx.seedPlugins([
				{
					slug: 'e2e-ds-sublook-root',
					name: 'E2E DS Sublook Root Plugin',
					managed: true,
					repo: monoRepo,
					repoId: monoRepoId,
				},
			]);
			ctx.stubManifest({
				[monoRepo]: buildStubRepo(monoRepo, monoRepoId, {
					sha: 'c',
					zipPath: subZip.zipPath,
					directories: ['packages/addon'],
				}),
			});
			return { monoRepo };
		},
		async verify({ page }, { monoRepo }) {
			await page.locator('#ran-booster-repository-name').fill(monoRepo);
			await page.locator('button[name="ran_booster[lookup]"]').click();
			const lookupStatus = page.locator(
				'#ran-booster-repository-lookup-status'
			);
			await expect(lookupStatus).toContainText(
				'Already managed by Booster.',
				{ timeout: 15_000 }
			);
			await expect(
				page.locator('[data-ran-booster-managed-match-link]')
			).toBeVisible();
			await expect(
				lookupStatus.locator(
					'[data-ran-booster-managed-match-subfolder]'
				)
			).toBeVisible();
		},
		async afterCapture(ctx) {
			await ctx.page.setViewportSize(VIEWPORTS.desktop);
			await ctx.page
				.locator(
					'#ran-booster-repository-lookup-status [data-ran-booster-managed-match-subfolder]'
				)
				.click();
			const subdirInput = ctx.page.locator(
				'#ran-booster-repository-subdirectory'
			);
			await expect(subdirInput).toBeVisible();
			await subdirInput.fill('packages/addon');
			await ctx.page
				.locator('button[name="ran_booster[lookup]"]')
				.click();
			const primaryInstall = ctx.page.locator(
				'[data-ran-booster-install-submit="primary"]'
			);
			await expect(primaryInstall).toBeVisible({ timeout: 15_000 });
			await expect(primaryInstall).toBeEnabled();
			await ctx.assertAxeClean('cat5-subfolder-install-unlocked');
		},
	});

	scenario({
		title: 'Category 5: WordPress.org Branch-only connect warning (#2331/#2337)',
		id: 'cat5-wordpress-org-branch-only-connect-warning',
		adminPath: 'admin.php?page=ran-booster-plugins-create',
		setup(ctx) {
			const slug = 'e2e-ds-wporg-connect';
			const transientBackup = wpEval(
				`echo base64_encode( serialize( get_site_transient( 'update_plugins' ) ) );`,
				{},
				{ runtime: ctx.runtime }
			);
			ctx.defer('restore-update-plugins-transient', () =>
				wpEval(
					`$raw = base64_decode( (string) getenv( 'E2E_DS_TR' ), true ); $val = false === $raw ? false : unserialize( $raw ); if ( false === $val ) { delete_site_transient( 'update_plugins' ); } else { set_site_transient( 'update_plugins', $val ); }`,
					{ E2E_DS_TR: transientBackup },
					{ runtime: ctx.runtime }
				)
			);
			ctx.seedPlugins([
				{
					slug,
					name: 'E2E DS WordPress.org Plugin',
					version: '1.0.0',
					updateUri: '',
					managed: false,
				},
			]);
			seedWordPressOrgUpdateTransient(ctx.runtime, slug, '1.0.0');
			return { slug };
		},
		async verify({ page }, { slug }) {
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
		},
	});

	// ---------------------------------------------------------------------
	// Category 6: Releases & Switch-to-Releases failures
	// ---------------------------------------------------------------------

	scenario({
		title: 'Category 6: installed preview release notice & excluded pre-release track status',
		id: 'cat6-non-immutable-release-and-rollback-dialog',
		adminPath: `admin.php?page=ran-booster-plugins&package=${encodeURIComponent('e2e-ds-rel-nonimm/e2e-ds-rel-nonimm.php')}`,
		setup(ctx) {
			const slug = 'e2e-ds-rel-nonimm';
			const repo = `e2e-fixtures/${slug}`;
			const repoId = '921601';
			const v2StableZip = createReleaseZip(
				ctx,
				'rel-stable',
				slug,
				'E2E DS Non-Immutable Release',
				'2.1.0',
				repo
			);
			const v2BetaZip = createReleaseZip(
				ctx,
				'rel-beta',
				slug,
				'E2E DS Non-Immutable Release',
				'2.0.0-beta.1',
				repo
			);
			ctx.seedPlugins([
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
			ctx.stubManifest({
				[repo]: buildStubRepo(repo, repoId, {
					sha: 'd',
					zipPath: v2BetaZip.zipPath,
					releases: [
						buildStubRelease(repo, {
							id: 603,
							assetId: 6203,
							tag: 'v2.1.0',
							sha: 'a',
							zip: v2StableZip,
							immutable: false,
						}),
						buildStubRelease(repo, {
							id: 602,
							assetId: 6202,
							tag: 'v2.0.0-beta.1',
							sha: 'e',
							zip: v2BetaZip,
							prerelease: true,
							immutable: false,
							publishedAt: '2026-12-01T00:00:00Z',
						}),
					],
				}),
			});
		},
		async verify({ page }) {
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
		},
	});

	scenario({
		title: 'Category 6: invalid release ZIP diagnostic card on Switch to releases',
		id: 'cat6-invalid-release-zip-and-switch-failure',
		adminPath: `admin.php?page=ran-booster-plugins&package=${encodeURIComponent('e2e-ds-bad-relzip/e2e-ds-bad-relzip.php')}`,
		setup(ctx) {
			const slug = 'e2e-ds-bad-relzip';
			const repo = `e2e-fixtures/${slug}`;
			const repoId = '921602';
			const badZip = ctx.createZip('bad-relzip', {
				zipFilename: `${slug}-bad-2.0.0.zip`,
				rawEntryPath: `${slug}/readme.txt`,
				rawEntryContent:
					'Not a valid plugin archive (no main PHP header).',
			});
			ctx.seedPlugins([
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
			ctx.stubManifest({
				[repo]: buildStubRepo(repo, repoId, {
					sha: '1',
					zipPath: badZip.zipPath,
					releases: [
						buildStubRelease(repo, {
							id: 611,
							assetId: 6211,
							tag: 'v2.0.0',
							sha: '2',
							zip: badZip,
							publishedAt: '2026-12-01T00:00:00Z',
						}),
					],
				}),
			});
			return { slug, repo, repoId };
		},
		async verify(ctx, { slug, repo, repoId }) {
			const { page } = ctx;
			await openSwitchToReleases(page);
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

			await assertNoHorizontalOverflow(
				page,
				'cat6-invalid-release-zip-switch (desktop)'
			);
			await ctx.assertAxeClean('cat6-invalid-release-zip-switch-desktop');

			const releaseChannelSwitch = page.locator(
				'#ran-booster-release-channel-ui'
			);
			await expect(releaseChannelSwitch).toBeVisible();
			for (const [label, viewport] of [
				['mobile', VIEWPORTS.mobile],
				['320px', { width: 320, height: VIEWPORTS.mobile.height }],
			]) {
				await page.setViewportSize(viewport);
				await page.evaluate(() => window.scrollTo(0, 0));
				await releaseChannelSwitch.scrollIntoViewIfNeeded();
				await waitForPaintSettle(page);
				await assertNoHorizontalOverflow(
					page,
					`cat6-invalid-release-zip-switch (${label})`
				);
				await assertMinimumTargetSize(
					releaseChannelSwitch,
					`#ran-booster-release-channel-ui (${label})`
				);
				await ctx.assertAxeClean(
					`cat6-invalid-release-zip-switch-${label}`
				);
			}

			await page.setViewportSize(VIEWPORTS.desktop);
			await waitForPaintSettle(page);

			// Clean up the branch plugin so the release_asset plugin owns the repository.
			cleanupPluginFixtures(ctx.runtime, [slug]);
			const relSlug = 'e2e-ds-bad-relzip-managed';
			ctx.seedPlugins([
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

			await ctx.gotoPackageEdit(relSlug);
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
		},
	});

	scenario({
		title: 'Category 6: branch-to-releases retained webhook cleanup prompt',
		id: 'cat6-branch-to-releases-webhook-cleanup',
		adminPath: `admin.php?page=ran-booster&tab=gh&panel=repositories&repository=${encodeURIComponent('921603')}`,
		setup(ctx) {
			const slug = 'e2e-ds-rel-whclean';
			const repo = `e2e-fixtures/${slug}`;
			const repoId = '921603';
			ctx.cleanStorage('ds-cat6-whc');
			ctx.seedPlugins([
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
			provisionStorageAndSecrets(ctx.runtime, {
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
			return { repo };
		},
		async verify({ page }, { repo }) {
			await expect(page.getByText(repo).first()).toBeVisible();
			await expect(
				page.locator(
					'[data-ran-booster-repository-webhook-cleanup-notice]'
				)
			).toBeVisible();
		},
	});

	scenario({
		title: 'Category 6: non-immutable release warning on Automatic updates',
		id: 'cat6-non-immutable-release-warning',
		adminPath: 'admin.php?page=ran-booster-plugins-create',
		setup(ctx) {
			const slug = 'e2e-ds-nonimm-create';
			const repo = `e2e-fixtures/${slug}`;
			const repoId = '921611';
			const relZip = createReleaseZip(
				ctx,
				'nonimm-create',
				slug,
				'E2E DS Non-Immutable Create',
				'1.2.0',
				repo
			);
			ctx.stubManifest({
				[repo]: buildStubRepo(repo, repoId, {
					sha: '6',
					zipPath: relZip.zipPath,
					releases: [
						buildStubRelease(repo, {
							id: 631,
							assetId: 6301,
							tag: 'v1.2.0',
							sha: '6',
							zip: relZip,
							immutable: false,
						}),
					],
				}),
			});
			return { repo };
		},
		async verify({ page }, { repo }) {
			await page.locator('#ran-booster-repository-name').fill(repo);
			await page.locator('button[name="ran_booster[lookup]"]').click();
			await expect(
				page.locator('#ran-booster-repository-lookup-status')
			).toContainText('Repository found.', { timeout: 15_000 });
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
		},
	});

	scenario({
		title: 'Category 6: Go-back rollback confirmation dialog for older release',
		id: 'cat6-goback-rollback-confirmation-dialog',
		adminPath: `admin.php?page=ran-booster-plugins&package=${encodeURIComponent('e2e-ds-goback-rel/e2e-ds-goback-rel.php')}`,
		setup(ctx) {
			const slug = 'e2e-ds-goback-rel';
			const repo = `e2e-fixtures/${slug}`;
			const repoId = '921612';
			const olderStableZip = createReleaseZip(
				ctx,
				'goback-old',
				slug,
				'E2E DS Go-Back Release',
				'1.9.0',
				repo
			);
			const previewZip = createReleaseZip(
				ctx,
				'goback-preview',
				slug,
				'E2E DS Go-Back Release',
				'2.0.0-beta.1',
				repo
			);
			ctx.seedPlugins([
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
			ctx.stubManifest({
				[repo]: buildStubRepo(repo, repoId, {
					sha: '7',
					zipPath: previewZip.zipPath,
					releases: [
						buildStubRelease(repo, {
							id: 642,
							assetId: 6402,
							tag: 'v2.0.0-beta.1',
							sha: '8',
							zip: previewZip,
							prerelease: true,
						}),
						buildStubRelease(repo, {
							id: 641,
							assetId: 6401,
							tag: 'v1.9.0',
							sha: '9',
							zip: olderStableZip,
							publishedAt: '2026-11-20T00:00:00Z',
						}),
					],
				}),
			});
		},
		async verify({ page }) {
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
		},
	});

	scenario({
		title: 'Category 6: Switch-to-Releases cooldown / kept check notice',
		id: 'cat6-stale-switch-to-releases-check',
		adminPath: `admin.php?page=ran-booster-plugins&package=${encodeURIComponent('e2e-ds-switch-cool/e2e-ds-switch-cool.php')}`,
		setup(ctx) {
			ctx.snapshotOptions(
				['ran_booster_switch_to_releases_check'],
				'restore-switch-options'
			);
			const slug = 'e2e-ds-switch-cool';
			const repo = `e2e-fixtures/${slug}`;
			const repoId = '921613';
			const validZip = createReleaseZip(
				ctx,
				'switch-cool',
				slug,
				'E2E DS Switch Cooldown Plugin',
				'2.0.0',
				repo
			);
			ctx.seedPlugins([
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
			ctx.stubManifest({
				[repo]: buildStubRepo(repo, repoId, {
					sha: '5',
					zipPath: validZip.zipPath,
					releases: [
						buildStubRelease(repo, {
							id: 651,
							assetId: 6501,
							tag: 'v2.0.0',
							sha: '5',
							zip: validZip,
						}),
					],
				}),
			});
		},
		async verify({ page }) {
			await openSwitchToReleases(page);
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
			await expect(
				page
					.locator(
						'[data-ran-booster-switch-readiness-list] [data-ran-booster-readiness-gate]'
					)
					.first()
			).toBeVisible();
			await expect(
				page.locator('[data-ran-booster-switch-checked-time]')
			).toContainText(/Checked/i);
		},
	});

	// ---------------------------------------------------------------------
	// Category 7: Webhooks & delivery failures
	// ---------------------------------------------------------------------

	scenario({
		title: 'Category 7: plain-HTTP webhook URL warning & missing/unverified webhook secret',
		id: 'cat7-webhook-http-warning-and-missing-secret',
		adminPath: 'admin.php?page=ran-booster&tab=gh&view=signing-secrets',
		setup(ctx) {
			const slug = 'e2e-ds-wh-http';
			const repo = `e2e-fixtures/${slug}`;
			const repoId = '921701';
			ctx.seedPlugins([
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
			return { repo, repoId };
		},
		async verify(ctx, { repo, repoId }) {
			const httpWebhookNotice = ctx.page.locator(
				'[data-ran-booster-webhook-http-endpoint-notice]'
			);
			await expect(httpWebhookNotice).toBeVisible();
			await expect(httpWebhookNotice).toContainText(
				'webhook endpoint URL uses plain HTTP'
			);
			await ctx.assertAxeClean('cat7-webhook-http-signing-secrets');

			await ctx.gotoRepoDetail(repoId);
			await expect(ctx.page.getByText(repo).first()).toBeVisible();
		},
	});

	scenario({
		title: 'Category 7: DISALLOW_FILE_MODS webhook secrets management refusal',
		id: 'cat7-webhook-disallow-file-mods-refusal',
		constants: { DISALLOW_FILE_MODS: true },
		adminPath: 'admin.php?page=ran-booster&tab=gh&view=signing-secrets',
		setup(ctx) {
			const slug = 'e2e-ds-wh-filemods';
			const repo = `e2e-fixtures/${slug}`;
			const repoId = '921702';
			ctx.seedPlugins([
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
			return { repo, repoId };
		},
		async verify({ page }) {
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
		},
		async afterCapture(ctx, { repo, repoId }) {
			const { page } = ctx;
			await page.setViewportSize(VIEWPORTS.desktop);
			await ctx.gotoAdmin('admin.php?page=ran-booster&tab=gh');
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
			await expect(
				page.locator('#wpbody-content a[href=""]')
			).toHaveCount(0);
			await ctx.assertAxeClean(
				'cat7-webhook-disallow-file-mods-provider-tab'
			);

			await ctx.gotoRepoDetail(repoId);
			await expect(page.getByText(repo).first()).toBeVisible();
			await expect(
				page.locator(
					'strong.ran-booster-repository-detail__package-name',
					{ hasText: 'E2E DS Webhook File Mods Plugin' }
				)
			).toBeVisible();
			await expect(
				page.locator('a.ran-booster-repository-detail__package-name')
			).toHaveCount(0);
			await expect(
				page.locator('a.ran-booster-repository-detail__updates-link')
			).toHaveCount(0);
			await expect(
				page.locator('#wpbody-content a[href=""]')
			).toHaveCount(0);
			await ctx.assertAxeClean(
				'cat7-webhook-disallow-file-mods-repository-detail'
			);
		},
	});

	scenario({
		title: 'Category 7: mismatched remote webhook drift warning (SSL verification off / wrong events)',
		id: 'cat7-webhook-mismatched-remote-and-setup-failure',
		adminPath: `admin.php?page=ran-booster&tab=gh&panel=repositories&repository=${encodeURIComponent('921703')}`,
		setup(ctx) {
			const slug = 'e2e-ds-wh-drift';
			const repo = `e2e-fixtures/${slug}`;
			const repoId = '921703';
			const publicOrigin = 'https://webhook-ds.example.com';
			ctx.snapshotOptions(
				['ran_e2e_webhook_public_origin'],
				'restore-wh-origin-option'
			);
			ctx.cleanStorage('ds-cat7-drift');
			wpEval(
				`update_option( 'ran_e2e_webhook_public_origin', (string) getenv( 'E2E_DS_WH_ORIGIN' ), false );`,
				{ E2E_DS_WH_ORIGIN: publicOrigin },
				{ runtime: ctx.runtime }
			);
			ctx.seedPlugins([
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
			const seeded = provisionStorageAndSecrets(ctx.runtime, {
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
			ctx.stubManifest({
				[repo]: buildStubRepo(repo, repoId, {
					sha: '9',
					hooks: [
						{
							id: 7001,
							name: 'web',
							active: true,
							events: ['issues'],
							config: {
								url: `${publicOrigin}/wp-json/ran-booster/v1/webhooks/gh`,
								content_type: 'form',
								insecure_ssl: '1',
							},
						},
					],
				}),
			});
			return { seeded };
		},
		async verify({ page }, { seeded }) {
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

			const webhookForm = page.locator(
				'#repository-webhook-management-form'
			);
			await expect(
				webhookForm.getByText(
					'The webhook settings on GitHub do not match this site. Run Set up to update them.'
				)
			).toBeVisible({ timeout: 15_000 });
			await expect(
				webhookForm.getByText(
					'Skipped because the settings did not match.'
				)
			).toBeVisible();
		},
	});

	scenario({
		title: 'Category 7: provider webhook setup failure notices (HTTP 403 denied & HTTP 404 not found)',
		id: 'cat7-webhook-setup-failure-http-403',
		adminPath: `admin.php?page=ran-booster&tab=gh&panel=repositories&repository=${encodeURIComponent('921704')}`,
		setup(ctx) {
			const state = ctx.provisionWebhookError({
				slug: 'e2e-ds-wh-403',
				repoId: '921704',
				storageTag: 'ds-cat7-403',
				pluginName: 'E2E DS Webhook 403 Plugin',
				credentialLabel: 'E2E Webhook 403 Cred',
			});
			state.writeHookErrorManifest(
				403,
				'Resource not accessible by personal access token'
			);
			return state;
		},
		async verify(ctx, { seeded }) {
			await submitWebhookSetup(ctx.page, seeded.credentialIds[0], {
				optionalProfile: true,
			});
			const webhookForm = ctx.page.locator(
				'#repository-webhook-management-form'
			);
			await expect(webhookForm).toContainText(
				'This fine-grained token needs the Webhooks permission (read and write) on this repository.',
				{ timeout: 15_000 }
			);
			return {
				filteredExpectedHttpErrors: ctx.filterHttpErrors(
					'422',
					WEBHOOK_OP_ENDPOINT
				),
			};
		},
		async afterCapture(ctx, { seeded, writeHookErrorManifest }) {
			writeHookErrorManifest(404, 'Not Found');
			await ctx.page.setViewportSize(VIEWPORTS.desktop);
			await submitWebhookSetup(ctx.page, seeded.credentialIds[0], {
				optionalProfile: true,
			});
			await expect(
				ctx.page.locator('#repository-webhook-management-form')
			).toContainText(
				'GitHub could not find the repository, or the credential cannot manage its webhooks. Nothing was changed.',
				{ timeout: 15_000 }
			);
			expect(
				ctx.filterHttpErrors('422', WEBHOOK_OP_ENDPOINT)
			).toBeGreaterThan(0);
			await ctx.assertAxeClean('cat7-webhook-setup-failure-http-404');
		},
	});

	scenario({
		title: 'Category 7: in-place Booster-created webhook secret replacement rollback & uncertain failure (#1814)',
		id: 'cat7-webhook-secret-replacement-ambiguous',
		adminPath: `admin.php?page=ran-booster&tab=gh&panel=repositories&repository=${encodeURIComponent('921705')}`,
		setup(ctx) {
			const slug = 'e2e-ds-wh-1814';
			const repoId = '921705';
			const state = ctx.provisionWebhookError({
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
			const webhookId = state.seeded.webhookIds[0];
			seedWebhookUpsertProvenance(ctx.runtime, repoId, webhookId, 1);
			const initialSecret = readWebhookSecretProbe(
				ctx.runtime,
				repoId,
				webhookId
			);
			expect(initialSecret.revision).toBe(1);
			expect(initialSecret.secretHash).toBeTruthy();
			expect(initialSecret.stateSecretId).toBe(webhookId);
			expect(initialSecret.stateRevision).toBe(1);

			state.writeHookErrorManifest(403, 'Forbidden', '7');
			return { ...state, repoId, webhookId, initialSecret };
		},
		async verify(
			ctx,
			{ seeded, writeHookErrorManifest, repoId, webhookId, initialSecret }
		) {
			const webhookForm = ctx.page.locator(
				'#repository-webhook-management-form'
			);

			// 1. Definite HTTP 403 rolls back original secret at monotonic revision 3.
			await submitWebhookSetup(ctx.page, seeded.credentialIds[0]);
			await expect(webhookForm).toContainText(
				'This fine-grained token needs the Webhooks permission (read and write) on this repository.',
				{ timeout: 15_000 }
			);
			const after403 = readWebhookSecretProbe(
				ctx.runtime,
				repoId,
				webhookId
			);
			expect(after403.revision).toBe(3);
			expect(after403.secretHash).toBe(initialSecret.secretHash);
			expect(after403.stateSecretId).toBe(webhookId);
			expect(after403.stateRevision).toBe(3);

			// 2. Uncertain HTTP 502 surfaces setup_failed_ambiguous and retains revision 4.
			writeHookErrorManifest(502, 'Bad Gateway', '7');
			await submitWebhookSetup(ctx.page, seeded.credentialIds[0]);
			await expect(webhookForm).toContainText(
				'Webhook management could not confirm whether setup changed the remote hook. Check the webhook on the Git provider ↗ (opens in a new tab), then Validate.',
				{ timeout: 15_000 }
			);
			const after502 = readWebhookSecretProbe(
				ctx.runtime,
				repoId,
				webhookId
			);
			expect(after502.revision).toBe(4);
			expect(after502.secretHash).toBeTruthy();
			expect(after502.secretHash).not.toBe(initialSecret.secretHash);
			expect(after502.stateSecretId).toBe(webhookId);
			expect(after502.stateRevision).toBe(4);

			return {
				filteredExpectedHttpErrors: ctx.filterHttpErrors(
					'422',
					WEBHOOK_OP_ENDPOINT
				),
			};
		},
	});

	// ---------------------------------------------------------------------
	// Category 8: Transporter & Migrator edge states
	// ---------------------------------------------------------------------

	scenario({
		title: 'Category 8: Transporter wrong passphrase & corrupt Blueprint archive errors',
		id: 'cat8-transporter-wrong-password-and-corrupt-archive',
		section: 'Transporter',
		setup(ctx) {
			const sealed = ctx.createBlueprint('cat8-sealed', {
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
			const corruptPath = ctx.createCorruptBlueprint(
				'cat8',
				'e2e-ds-cat8-corrupt.zip'
			);
			return { sealed, corruptPath };
		},
		async verify(ctx, { sealed, corruptPath }) {
			// 1. Corrupt non-ZIP archive triggers HTTP 400 + error & disabled Apply.
			const importSection = await ctx.reviewBlueprint(corruptPath, {
				expectStatus: 400,
			});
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
			await ctx.assertAxeClean('cat8-corrupt-blueprint-error');

			// 2. Sealed Blueprint with wrong passphrase triggers HTTP 400 & disabled Apply.
			await ctx.reviewBlueprint(sealed.zipPath, {
				password: sealed.wrongPassphrase,
				expectStatus: 400,
			});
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
			await ctx.page.waitForTimeout(250);

			return {
				filteredExpectedHttpErrors: ctx.filterHttpErrors(
					'400',
					'wp-admin\\/admin-ajax\\.php'
				),
			};
		},
	});

	scenario({
		title: 'Category 8: Transporter conflict, malformed, self-update blocked & Adopt mismatch review rows',
		id: 'cat8-transporter-conflict-malformed-and-adopt-mismatch-rows',
		section: 'Transporter',
		setup(ctx) {
			const conflictSlug = 'e2e-ds-t-conflict';
			const malformedSlug = 'e2e-ds-t-malformed';
			const adoptMismatchSlug = 'e2e-ds-t-mismatch';
			const sourceConflictRootSlug = 'e2e-ds-t-srcconflict';
			const sourceConflictSubSlug = 'e2e-ds-t-srcconflict-sub';

			ctx.seedPlugins([
				{
					slug: conflictSlug,
					name: 'E2E DS Conflict Plugin',
					managed: true,
					source: 'release_asset',
					channel: 'stable',
					repo: `e2e-fixtures/${conflictSlug}`,
					repoId: '921811',
				},
				{
					slug: malformedSlug,
					name: 'E2E DS Malformed Management Plugin',
					managed: true,
					source: 'release_asset',
					rawReleaseConfiguration: '{broken-json',
					repo: `e2e-fixtures/${malformedSlug}`,
					repoId: '921812',
				},
				{
					slug: adoptMismatchSlug,
					name: 'Locally Renamed Different Plugin',
					updateUri: 'https://github.com/other-org/different-repo',
					managed: false,
				},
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
				{ runtime: ctx.runtime }
			);

			const blueprint = ctx.createBlueprint('cat8-edge', {
				filename: 'e2e-ds-cat8-edge-rows.zip',
				packages: [
					bpPkg(conflictSlug, 'E2E DS Conflict Plugin', '921811'),
					bpPkg(
						malformedSlug,
						'E2E DS Malformed Management Plugin',
						'921812'
					),
					bpPkg(
						adoptMismatchSlug,
						'Blueprint Expected Plugin Name',
						'921813'
					),
					bpPkg(
						sourceConflictSubSlug,
						'E2E DS Repo Source Conflict Package',
						'921814',
						{ repo: 'e2e-fixtures/e2e-ds-shared-repo' }
					),
					bpPkg(
						'ran-booster',
						'RAN Booster Self Update Blocked',
						'921815',
						{ repo: 'RocketsAreNostalgic/ran-booster' }
					),
				],
			});
			const dummyZip = ctx.createZip('mismatch', {
				zipFilename: 'e2e-ds-cat8-mismatch-main.zip',
				slug: adoptMismatchSlug,
				name: 'Blueprint Expected Plugin Name',
				updateUri: `https://github.com/e2e-fixtures/${adoptMismatchSlug}`,
			});
			ctx.stubManifest({
				[`e2e-fixtures/${adoptMismatchSlug}`]: buildStubRepo(
					`e2e-fixtures/${adoptMismatchSlug}`,
					'921813',
					{ sha: '7', zipPath: dummyZip.zipPath }
				),
			});
			return { blueprint };
		},
		async verify(ctx, { blueprint }) {
			const importSection = await ctx.reviewBlueprint(blueprint.zipPath, {
				timeout: 20_000,
			});
			const reviewTable = importSection.getByRole('table', {
				name: 'Packages in this import review',
			});
			for (const text of [
				'Existing Booster management differs',
				'Booster could not safely read existing management',
				'Booster cannot manage its own plugin files.',
				'Another managed package uses this repository with an incompatible update source.',
				'Installed on this site: Locally Renamed Different Plugin',
			]) {
				await expect(reviewTable).toContainText(text);
			}
			const adoptRow = reviewTable
				.getByRole('row')
				.filter({ hasText: 'Blueprint Expected Plugin Name' })
				.first();
			await expect(
				adoptRow.getByRole('checkbox', {
					name: 'Connect with Booster',
				})
			).not.toBeChecked();
		},
	});

	scenario({
		title: 'Category 8: Transporter partial apply failure & WP Pusher coexistence conflict row',
		id: 'cat8-transporter-partial-apply-failure-and-coexistence',
		section: 'Transporter',
		setup(ctx) {
			ctx.trackActivity('portability.package_apply');
			const okSlug = 'e2e-ds-t-partial-ok';
			const failSlug = 'e2e-ds-t-partial-fail';
			ctx.defer('cleanup-partial-plugins', () =>
				cleanupPluginFixtures(ctx.runtime, [okSlug, failSlug])
			);
			const okZip = ctx.createZip('partial-ok', {
				zipFilename: `${okSlug}-main.zip`,
				slug: okSlug,
				name: 'E2E DS Partial OK Plugin',
				rootDir: `${okSlug}-main`,
				updateUri: `https://github.com/e2e-fixtures/${okSlug}`,
			});
			const blueprint = ctx.createBlueprint('partial', {
				filename: 'e2e-ds-cat8-partial.zip',
				packages: [
					bpPkg(okSlug, 'E2E DS Partial OK Plugin', '921821'),
					bpPkg(failSlug, 'E2E DS Partial Fail Plugin', '921822'),
				],
			});
			// Second repo omits zipPath so apply zipball download returns 404.
			ctx.stubManifest({
				[`e2e-fixtures/${okSlug}`]: buildStubRepo(
					`e2e-fixtures/${okSlug}`,
					'921821',
					{ sha: '3', zipPath: okZip.zipPath }
				),
				[`e2e-fixtures/${failSlug}`]: buildStubRepo(
					`e2e-fixtures/${failSlug}`,
					'921822',
					{ sha: '4' }
				),
			});
			return { blueprint };
		},
		async verify(ctx, { blueprint }) {
			const importSection = await ctx.reviewBlueprint(blueprint.zipPath);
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
			await expect(applyResults).toContainText(
				'E2E DS Partial Fail Plugin',
				{ timeout: 25_000 }
			);
		},
		async afterCapture(ctx, { blueprint }) {
			ctx.seedWpPusher();
			await ctx.page.reload({ waitUntil: 'domcontentloaded' });
			const coexistenceSection = await ctx.reviewBlueprint(
				blueprint.zipPath,
				{ waitForReviewed: false }
			);
			await expect(
				coexistenceSection
					.getByText(
						/Another deployment plugin is active|WP Pusher and Booster are both active/i
					)
					.first()
			).toBeVisible({ timeout: 15_000 });
			await ctx.assertAxeClean('cat8-transporter-wppusher-coexistence');
		},
	});

	scenario({
		title: 'Category 8: Transporter preview time-budget exhaustion notice (#1875)',
		id: 'cat8-transporter-preview-budget-exhausted',
		section: 'Transporter',
		setup(ctx) {
			const slugA = 'e2e-ds-budget-a';
			const slugB = 'e2e-ds-budget-b';
			const blueprint = ctx.createBlueprint('budget', {
				filename: 'e2e-ds-cat8-budget.zip',
				packages: [
					bpPkg(slugA, 'E2E DS Budget First Plugin', '921831'),
					bpPkg(slugB, 'E2E DS Budget Second Plugin', '921832'),
				],
			});
			// First lookup delays 8.2s so BlueprintRepositoryVerifier hits its 8.0s preview time budget.
			ctx.stubManifest({
				[`e2e-fixtures/${slugA}`]: buildStubRepo(
					`e2e-fixtures/${slugA}`,
					'921831',
					{ sha: 'a', delayMs: 8200 }
				),
				[`e2e-fixtures/${slugB}`]: buildStubRepo(
					`e2e-fixtures/${slugB}`,
					'921832',
					{ sha: 'b' }
				),
			});
			return { blueprint };
		},
		async verify(ctx, { blueprint }) {
			const importSection = await ctx.reviewBlueprint(blueprint.zipPath, {
				timeout: 30_000,
			});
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
		},
	});
});
