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
	branchPlugin,
	buildStubRepo,
	cleanupPluginFixtures,
	createDegradedSuite,
	readWebhookSecretProbe,
	releasePlugin,
	repoWebhook,
	seedWebhookUpsertProvenance,
} from './scenario-runner.mjs';

const WEBHOOK_OP_ENDPOINT =
	'wp-admin\\/admin-post\\.php\\?action=ran_booster_repository_webhook_management_operation';
const WEBHOOK_FORM = '#repository-webhook-management-form';
const PERMISSION_403_MSG =
	'This fine-grained token needs the Webhooks permission (read and write) on this repository.';

const activityDetailPath = (attempt) =>
	`admin.php?page=ran-booster&tab=troubleshooting&panel=activity&attempt=${encodeURIComponent(String(attempt.id))}&reference=${encodeURIComponent(attempt.correlationId)}`;

const bpPkg = (slug, displayName, repoId, overrides = {}) => ({
	identifier: `${slug}/${slug}.php`,
	displayName,
	repo: `e2e-fixtures/${slug}`,
	repoId,
	branch: 'main',
	...overrides,
});

function seedMonorepoStub(ctx, label, repoSlug, repoId, addonSlug, addonName) {
	const monoRepo = `e2e-fixtures/${repoSlug}`;
	const subZip = ctx.createZip(label, {
		zipFilename: `${repoSlug}-main.zip`,
		slug: addonSlug,
		name: addonName,
		rootDir: `${repoSlug}-main/packages/addon`,
		entryPath: `${repoSlug}-main/packages/addon/${addonSlug}.php`,
		updateUri: `https://github.com/${monoRepo}`,
	});
	ctx.stubManifest({
		[monoRepo]: buildStubRepo(monoRepo, repoId, {
			sha: 'c',
			zipPath: subZip.zipPath,
			directories: ['packages/addon'],
		}),
	});
	return { monoRepo };
}

function expectSecretProbe(
	probe,
	{ revision, secretHash, notSecretHash, webhookId }
) {
	expect(probe).toMatchObject({
		revision,
		stateSecretId: webhookId,
		stateRevision: revision,
	});
	if (secretHash) {
		expect(probe.secretHash).toBe(secretHash);
	} else {
		expect(probe.secretHash).toBeTruthy();
	}
	if (notSecretHash) {
		expect(probe.secretHash).not.toBe(notSecretHash);
	}
}

const openSwitchToReleases = (ctx) =>
	ctx.click(
		ctx
			.btn(/Switch to releases/i)
			.or(ctx.page.locator('summary', { hasText: 'Switch to releases' }))
			.first()
	);

async function submitWebhookSetup(
	ctx,
	credentialId,
	{ optionalProfile = false } = {}
) {
	await ctx
		.loc('#repository-webhook-management-saved-credential')
		.selectOption(credentialId);
	const profileSelect = ctx.loc(
		'#repository-webhook-management-webhook-profile'
	);
	if (
		!optionalProfile ||
		(await profileSelect.isVisible().catch(() => false))
	) {
		await profileSelect.selectOption('create_repository_secret');
	}
	await ctx.btn('Set up').click();
}

const SCENARIOS = [
	// Category 5: Deployments, package safety & working copies
	{
		title: 'Category 5: stalled deployment worker (> 30 min) reconcile UI in Activity detail',
		id: 'cat5-stalled-worker-reconcile-activity',
		plugin: branchPlugin(
			'e2e-ds-stalled-plugin',
			'E2E DS Stalled Worker Plugin',
			'921501',
			'automatic'
		),
		attempt: {
			state: 'running',
			ageSeconds: 45 * 60,
			mutationStarted: true,
			finished: false,
		},
		adminPath: activityDetailPath,
		async verify(ctx) {
			await ctx.see(ctx.heading('Deployment activity details', 3));
			await ctx.see(
				ctx.page.getByLabel(
					'I have confirmed that the deployment worker has stopped.'
				)
			);
			await ctx.see(ctx.btn('Reconcile stopped worker'));
		},
	},
	{
		title: 'Category 5: held Needs attention push with Before you retry warning & Allow retry form',
		id: 'cat5-held-needs-attention-and-failed-detail',
		plugin: branchPlugin(
			'e2e-ds-held-plugin',
			'E2E DS Held Push Plugin',
			'921502',
			'automatic'
		),
		attempt: {
			state: 'needs_attention',
			outcomeCode: 'restoration_uncertain',
			ageSeconds: 180,
			mutationStarted: true,
			finished: true,
		},
		adminPath: activityDetailPath,
		async verify(ctx) {
			await ctx.see(ctx.heading('Before you retry', 4));
			await ctx.see(ctx.link('recovery steps'));
			await ctx.see(
				ctx.page.getByLabel(
					"I have checked the package's current state and want to allow another deployment."
				)
			);
		},
	},
	{
		title: 'Category 5: local .git working copy blocked Reinstall & Danger Zone delete refusal',
		id: 'cat5-working-copy-danger-zone-and-reinstall-blocked',
		section: 'Plugins',
		plugin: branchPlugin(
			'e2e-ds-working-copy',
			'E2E DS Working Copy Plugin',
			'921503',
			'manual',
			{ gitDir: true }
		),
		async verify(ctx) {
			await ctx.see(
				ctx
					.loc('.ran-booster-package-row--primary')
					.filter({ hasText: 'E2E DS Working Copy Plugin' })
					.first(),
				'Working copy'
			);
			await ctx.assertAxeClean('cat5-working-copy-index');
			await ctx.gotoPackageEdit('e2e-ds-working-copy');
			await ctx.attr(
				await ctx.disabled(
					'[data-ran-booster-settings-reinstall]',
					true
				),
				{
					'data-ran-booster-working-copy': '1',
					'data-ran-booster-reinstall-capable': '0',
				}
			);
			const dz = await ctx.openDangerZone();
			await ctx.see(
				'[data-ran-booster-working-copy-delete-notice]',
				'Deletion unavailable for working copies'
			);
			await ctx.absent(
				ctx.btn('Stop managing and delete plugin', dz, false)
			);
			await ctx.see(ctx.btn('Stop managing plugin', dz));
		},
	},
	{
		title: 'Category 5: paused Branch sources notice & Core status resilience with malformed add-on filter',
		id: 'cat5-paused-branch-sources-and-malformed-addon-badge',
		constants: { WP_ENVIRONMENT_TYPE: 'production' },
		section: 'Plugins',
		plugin: branchPlugin(
			'e2e-ds-paused-branch',
			'E2E DS Paused Branch Plugin',
			'921504',
			'automatic'
		),
		attempt: {
			state: 'failed',
			outcomeCode: 'archive_download_failed',
			ageSeconds: 120,
			mutationStarted: false,
			finished: true,
		},
		setup(ctx, attempt) {
			ctx.installMuPlugin(
				'e2e-ds-malformed-badge.php',
				`add_filter( 'ran_booster_admin_package_management_rows', static function ( $rows ) { if ( is_array( $rows ) ) { foreach ( $rows as &$row ) { if ( is_array( $row ) ) { $row['badges'] = array( array( 'label' => array( 'malformed' ), 'tone' => 12345 ) ); } } } return $rows; }, 99 );`
			);
			return attempt;
		},
		verify: (ctx) =>
			ctx.see(
				ctx
					.loc('.ran-booster-package-row--primary')
					.filter({ hasText: 'E2E DS Paused Branch Plugin' })
					.first(),
				'Paused'
			),
		async afterCapture(ctx, attempt) {
			await ctx.gotoPackageEdit('e2e-ds-paused-branch');
			await ctx.see(
				ctx.page.getByText(
					/Changes here are saved and apply only when re-enabled/i
				)
			);
			await ctx.assertAxeClean('cat5-paused-branch-edit');

			await ctx.gotoAdmin(activityDetailPath(attempt));
			await ctx.see(
				ctx.page.getByText(/Failed|archive_download_failed/i).first()
			);
			await ctx.assertAxeClean('cat5-failed-attempt-detail');

			ctx.setConstants({});
			await ctx.gotoAdmin('admin.php?page=ran-booster-plugins');
			await ctx.attr(
				await ctx.see(
					ctx
						.loc('.ran-booster-package-row--primary')
						.filter({ hasText: 'E2E DS Paused Branch Plugin' })
						.first(),
					/Update failed|Failed/i
				),
				{ 'data-attempt-state': 'failed' }
			);
			await ctx.assertAxeClean('cat5-failed-list-row-malformed-addon');
		},
	},
	{
		title: 'Category 5: working-copy Connect guard (.git) on Install New Plugin',
		id: 'cat5-subfolder-install-and-working-copy-connect',
		adminPath: `admin.php?page=ran-booster-plugins-create&connect=${encodeURIComponent('e2e-ds-unmanaged-wc/e2e-ds-unmanaged-wc.php')}`,
		plugins: [
			branchPlugin(
				'e2e-ds-monorepo-root',
				'E2E DS Monorepo Root',
				'921505',
				'manual',
				{ repo: 'e2e-fixtures/e2e-ds-monorepo' }
			),
			{
				slug: 'e2e-ds-unmanaged-wc',
				name: 'E2E DS Unmanaged Working Copy',
				managed: false,
				gitDir: true,
			},
		],
		setup: (ctx) =>
			seedMonorepoStub(
				ctx,
				'monorepo',
				'e2e-ds-monorepo',
				'921505',
				'e2e-ds-monorepo-addon',
				'E2E DS Monorepo Subfolder Addon'
			),
		async verify(ctx) {
			await ctx.see('#ran-booster-package-create-heading');
			await ctx.see(
				ctx.page.getByText('This plugin is a working copy (.git).')
			);
		},
	},
	{
		title: 'Category 5: subfolder install lookup when repository root is already managed',
		id: 'cat5-subfolder-install-root-already-managed',
		adminPath: 'admin.php?page=ran-booster-plugins-create',
		plugin: branchPlugin(
			'e2e-ds-sublook-root',
			'E2E DS Sublook Root Plugin',
			'921515',
			'manual',
			{ repo: 'e2e-fixtures/e2e-ds-sublook-mono' }
		),
		setup: (ctx) =>
			seedMonorepoStub(
				ctx,
				'sublook',
				'e2e-ds-sublook-mono',
				'921515',
				'e2e-ds-sublook-addon',
				'E2E DS Sublook Addon'
			),
		async verify(ctx, { monoRepo }) {
			await ctx.loc('#ran-booster-repository-name').fill(monoRepo);
			await ctx.loc('button[name="ran_booster[lookup]"]').click();
			const status = await ctx.text(
				'#ran-booster-repository-lookup-status',
				'Already managed by Booster.',
				15_000
			);
			await ctx.see('[data-ran-booster-managed-match-link]');
			await ctx.see(
				status.locator('[data-ran-booster-managed-match-subfolder]')
			);
		},
		async afterCapture(ctx) {
			await ctx.page.setViewportSize(VIEWPORTS.desktop);
			await ctx
				.loc(
					'#ran-booster-repository-lookup-status [data-ran-booster-managed-match-subfolder]'
				)
				.click();
			await (
				await ctx.see('#ran-booster-repository-subdirectory')
			).fill('packages/addon');
			await ctx.loc('button[name="ran_booster[lookup]"]').click();
			await ctx.enabled(
				await ctx.see(
					'[data-ran-booster-install-submit="primary"]',
					undefined,
					15_000
				)
			);
			await ctx.assertAxeClean('cat5-subfolder-install-unlocked');
		},
	},
	{
		title: 'Category 5: WordPress.org Branch-only connect warning (#2331/#2337)',
		id: 'cat5-wordpress-org-branch-only-connect-warning',
		adminPath: 'admin.php?page=ran-booster-plugins-create',
		plugin: {
			slug: 'e2e-ds-wporg-connect',
			name: 'E2E DS WordPress.org Plugin',
			version: '1.0.0',
			updateUri: '',
			managed: false,
		},
		setup: (ctx) =>
			ctx.seedWordPressOrgTransient('e2e-ds-wporg-connect', '1.0.0'),
		async verify(ctx) {
			await (
				await ctx.see('select[name="ran_booster[connect]"]')
			).selectOption('e2e-ds-wporg-connect/e2e-ds-wporg-connect.php');
			await ctx.see('[data-ran-booster-connect-wordpress-org-notice]', [
				'Connect this plugin on Branch. Releases can’t connect a WordPress.org plugin.',
				'WordPress.org updates pause while Booster manages it.',
			]);
		},
	},

	// Category 6: Releases & Switch-to-Releases failures
	{
		title: 'Category 6: installed preview release notice & excluded pre-release track status',
		id: 'cat6-non-immutable-release-and-rollback-dialog',
		packageSlug: 'e2e-ds-rel-nonimm',
		plugin: releasePlugin(
			'e2e-ds-rel-nonimm',
			'E2E DS Non-Immutable Release',
			'921601',
			'2.0.0-beta.1',
			'automatic'
		),
		releaseRepo: {
			branchSha: 'd',
			releases: [
				{
					id: 603,
					assetId: 6203,
					tag: 'v2.1.0',
					sha: 'a',
					immutable: false,
				},
				{
					id: 602,
					assetId: 6202,
					tag: 'v2.0.0-beta.1',
					sha: 'e',
					prerelease: true,
					immutable: false,
					publishedAt: '2026-12-01T00:00:00Z',
				},
			],
		},
		async verify(ctx) {
			await ctx.see(
				ctx.page.getByText(
					'v2.0.0-beta.1 is a preview. It stays installed until a Stable release newer than it is published.'
				),
				undefined,
				15_000
			);
			await ctx.see(
				ctx.page.getByText(
					'v2.0.0-beta.1: Pre-releases are excluded from the selected track.'
				),
				undefined,
				15_000
			);
		},
	},
	{
		title: 'Category 6: invalid release ZIP diagnostic card on Switch to releases',
		id: 'cat6-invalid-release-zip-and-switch-failure',
		packageSlug: 'e2e-ds-bad-relzip',
		plugin: branchPlugin(
			'e2e-ds-bad-relzip',
			'E2E DS Bad Release ZIP Plugin',
			'921602'
		),
		setup(ctx) {
			const slug = 'e2e-ds-bad-relzip';
			const badZip = ctx.createZip('bad-relzip', {
				zipFilename: `${slug}-bad-2.0.0.zip`,
				rawEntryPath: `${slug}/readme.txt`,
				rawEntryContent:
					'Not a valid plugin archive (no main PHP header).',
			});
			return ctx.stubReleaseRepo({
				slug,
				name: 'E2E DS Bad Release ZIP Plugin',
				repoId: '921602',
				branchSha: '1',
				releases: [
					{
						id: 611,
						assetId: 6211,
						tag: 'v2.0.0',
						sha: '2',
						zip: badZip,
						publishedAt: '2026-12-01T00:00:00Z',
					},
				],
			});
		},
		async verify(ctx, { slug, repo, repoId }) {
			const { page } = ctx;
			await openSwitchToReleases(ctx);
			await ctx.click(ctx.btn(/^(Check|Recheck)$/, page, false));
			await ctx.see(
				page
					.getByText(
						/does not have|header|Update URI|could not|invalid|No eligible|compatible/i
					)
					.first(),
				undefined,
				20_000
			);
			await assertNoHorizontalOverflow(
				page,
				'cat6-invalid-release-zip-switch (desktop)'
			);
			await ctx.assertAxeClean('cat6-invalid-release-zip-switch-desktop');

			const channelSwitch = await ctx.see(
				'#ran-booster-release-channel-ui'
			);
			for (const [label, viewport] of [
				['mobile', VIEWPORTS.mobile],
				['320px', { width: 320, height: VIEWPORTS.mobile.height }],
			]) {
				await page.setViewportSize(viewport);
				await page.evaluate(() => window.scrollTo(0, 0));
				await channelSwitch.scrollIntoViewIfNeeded();
				await waitForPaintSettle(page);
				await assertNoHorizontalOverflow(
					page,
					`cat6-invalid-release-zip-switch (${label})`
				);
				await assertMinimumTargetSize(
					channelSwitch,
					`#ran-booster-release-channel-ui (${label})`
				);
				await ctx.assertAxeClean(
					`cat6-invalid-release-zip-switch-${label}`
				);
			}
			await page.setViewportSize(VIEWPORTS.desktop);
			await waitForPaintSettle(page);

			cleanupPluginFixtures(ctx.runtime, [slug]);
			const relSlug = 'e2e-ds-bad-relzip-managed';
			ctx.seedPlugins([
				releasePlugin(
					relSlug,
					'E2E DS Bad Release ZIP Managed',
					repoId,
					'1.0.0',
					'manual',
					{ repo }
				),
			]);
			await ctx.gotoPackageEdit(relSlug);
			await ctx.click(ctx.btn(/Release readiness/i).first());
			await ctx.click(ctx.btn('Review 2.0.0'));
			const dialog = await ctx.see(
				page.getByRole('dialog', { name: /Review 2\.0\.0/i }),
				undefined,
				20_000
			);
			await ctx.see(
				dialog
					.getByText(
						/does not have|header|Update URI|could not|invalid|failed/i
					)
					.first(),
				undefined,
				20_000
			);
		},
	},
	{
		title: 'Category 6: branch-to-releases retained webhook cleanup prompt',
		id: 'cat6-branch-to-releases-webhook-cleanup',
		repoId: '921603',
		plugin: releasePlugin(
			'e2e-ds-rel-whclean',
			'E2E DS Release Webhook Cleanup Plugin',
			'921603',
			'1.0.0'
		),
		storage: {
			tag: 'ds-cat6-whc',
			creds: ['E2E Cat6 Cleanup Cred'],
			webhooks: [
				repoWebhook(
					'E2E Retained Branch Hook Secret',
					'e2e-ds-rel-whclean',
					'921603',
					'assisted'
				),
			],
		},
		async verify(ctx) {
			await ctx.see(
				ctx.page.getByText('e2e-fixtures/e2e-ds-rel-whclean').first()
			);
			await ctx.see(
				'[data-ran-booster-repository-webhook-cleanup-notice]'
			);
		},
	},
	{
		title: 'Category 6: non-immutable release warning on Automatic updates',
		id: 'cat6-non-immutable-release-warning',
		adminPath: 'admin.php?page=ran-booster-plugins-create',
		releaseRepo: {
			slug: 'e2e-ds-nonimm-create',
			name: 'E2E DS Non-Immutable Create',
			repoId: '921611',
			branchSha: '6',
			releases: [
				{
					id: 631,
					assetId: 6301,
					tag: 'v1.2.0',
					sha: '6',
					immutable: false,
				},
			],
		},
		async verify(ctx, { repo }) {
			await ctx.loc('#ran-booster-repository-name').fill(repo);
			await ctx.loc('button[name="ran_booster[lookup]"]').click();
			await ctx.text(
				'#ran-booster-repository-lookup-status',
				'Repository found.',
				15_000
			);
			await ctx.btn('Releases', ctx.page, false).click();
			await ctx.text(
				'[data-ran-booster-install-summary]',
				'v1.2.0',
				15_000
			);
			await ctx
				.loc('#ran-booster-deployment-policy')
				.selectOption('automatic');
			const warning = await ctx.see(
				'[data-ran-booster-create-release-not-immutable-warning]',
				/Automatic won't install/i,
				15_000
			);
			await ctx.see(
				warning.locator(
					'[data-ran-booster-create-release-not-immutable-action]'
				)
			);
		},
	},
	{
		title: 'Category 6: Go-back rollback confirmation dialog for older release',
		id: 'cat6-goback-rollback-confirmation-dialog',
		packageSlug: 'e2e-ds-goback-rel',
		plugin: releasePlugin(
			'e2e-ds-goback-rel',
			'E2E DS Go-Back Release',
			'921612',
			'2.0.0-beta.1'
		),
		releaseRepo: {
			branchSha: '7',
			branchZipTag: 'v2.0.0-beta.1',
			releases: [
				{
					id: 642,
					assetId: 6402,
					tag: 'v2.0.0-beta.1',
					sha: '8',
					prerelease: true,
				},
				{
					id: 641,
					assetId: 6401,
					tag: 'v1.9.0',
					sha: '9',
					publishedAt: '2026-11-20T00:00:00Z',
				},
			],
		},
		async verify(ctx) {
			await ctx.text(
				'[data-ran-booster-release-track-go-back]',
				'To go back sooner, choose v1.9.0 below.',
				15_000
			);
			await ctx.click(ctx.btn('Review 1.9.0'), 15_000);
			const dialog = await ctx.see(
				ctx.page.getByRole('dialog', {
					name: /Downgrade to 1\.9\.0\?/i,
				}),
				'Installing the older release replaces the package files. Database changes will remain. Have a recent database backup ready.',
				20_000
			);
			await ctx.see(
				dialog.getByLabel(
					"I understand the database won't be rolled back."
				)
			);
		},
	},
	{
		title: 'Category 6: Switch-to-Releases cooldown / kept check notice',
		id: 'cat6-stale-switch-to-releases-check',
		packageSlug: 'e2e-ds-switch-cool',
		options: ['ran_booster_switch_to_releases_check'],
		plugin: branchPlugin(
			'e2e-ds-switch-cool',
			'E2E DS Switch Cooldown Plugin',
			'921613'
		),
		releaseRepo: {
			branchSha: '5',
			releases: [{ id: 651, assetId: 6501, tag: 'v2.0.0', sha: '5' }],
		},
		async verify(ctx) {
			await openSwitchToReleases(ctx);
			const btn = await ctx.see(
				ctx.btn(/^(Check|Recheck)$/, ctx.page, false),
				undefined,
				20_000
			);
			if ((await btn.textContent())?.trim() === 'Check') {
				await btn.click();
			}
			await ctx.click(ctx.btn('Recheck'), 20_000);
			await ctx.see(
				'[data-ran-booster-switch-check-notice]',
				'Checked just now. Showing the last check result.',
				15_000
			);
			await ctx.see(
				ctx
					.loc(
						'[data-ran-booster-switch-readiness-list] [data-ran-booster-readiness-gate]'
					)
					.first()
			);
			await ctx.text(
				'[data-ran-booster-switch-checked-time]',
				/Checked/i
			);
		},
	},

	// Category 7: Webhooks & delivery failures
	{
		title: 'Category 7: plain-HTTP webhook URL warning & missing/unverified webhook secret',
		id: 'cat7-webhook-http-warning-and-missing-secret',
		adminPath: 'admin.php?page=ran-booster&tab=gh&view=signing-secrets',
		plugin: branchPlugin(
			'e2e-ds-wh-http',
			'E2E DS Webhook HTTP Plugin',
			'921701',
			'automatic'
		),
		async verify(ctx) {
			await ctx.see(
				'[data-ran-booster-webhook-http-endpoint-notice]',
				'webhook endpoint URL uses plain HTTP'
			);
			await ctx.assertAxeClean('cat7-webhook-http-signing-secrets');
			await ctx.gotoRepoDetail('921701');
			await ctx.see(
				ctx.page.getByText('e2e-fixtures/e2e-ds-wh-http').first()
			);
		},
	},
	{
		title: 'Category 7: DISALLOW_FILE_MODS webhook secrets management refusal',
		id: 'cat7-webhook-disallow-file-mods-refusal',
		constants: { DISALLOW_FILE_MODS: true },
		adminPath: 'admin.php?page=ran-booster&tab=gh&view=signing-secrets',
		plugin: branchPlugin(
			'e2e-ds-wh-filemods',
			'E2E DS Webhook File Mods Plugin',
			'921702',
			'automatic'
		),
		async verify(ctx) {
			await ctx.see(
				'[data-ran-booster-file-mods-notice]',
				'This site does not allow file changes'
			);
			await ctx.absent(ctx.link('Add webhook secret', ctx.page, false));
		},
		async afterCapture(ctx) {
			const repo = 'e2e-fixtures/e2e-ds-wh-filemods';
			await ctx.page.setViewportSize(VIEWPORTS.desktop);
			await ctx.gotoAdmin('admin.php?page=ran-booster&tab=gh');
			const repoRecord = await ctx.see(
				ctx
					.loc('[data-ran-booster-provider-repository]')
					.filter({ hasText: repo })
					.first(),
				'E2E DS Webhook File Mods Plugin'
			);
			await ctx.absent(
				repoRecord.locator(
					'.ran-booster-repository-record__packages a'
				),
				'#wpbody-content a[href=""]'
			);
			await ctx.assertAxeClean(
				'cat7-webhook-disallow-file-mods-provider-tab'
			);

			await ctx.gotoRepoDetail('921702');
			await ctx.see(ctx.page.getByText(repo).first());
			await ctx.see(
				ctx.page.locator(
					'strong.ran-booster-repository-detail__package-name',
					{ hasText: 'E2E DS Webhook File Mods Plugin' }
				)
			);
			await ctx.absent(
				'a.ran-booster-repository-detail__package-name',
				'a.ran-booster-repository-detail__updates-link',
				'#wpbody-content a[href=""]'
			);
			await ctx.assertAxeClean(
				'cat7-webhook-disallow-file-mods-repository-detail'
			);
		},
	},
	{
		title: 'Category 7: mismatched remote webhook drift warning (SSL verification off / wrong events)',
		id: 'cat7-webhook-mismatched-remote-and-setup-failure',
		repoId: '921703',
		options: ['ran_e2e_webhook_public_origin'],
		plugin: branchPlugin(
			'e2e-ds-wh-drift',
			'E2E DS Webhook Drift Plugin',
			'921703',
			'automatic'
		),
		storage: {
			tag: 'ds-cat7-drift',
			creds: ['E2E Webhook Admin Cred'],
			webhooks: [
				repoWebhook(
					'E2E Drift Webhook Secret',
					'e2e-ds-wh-drift',
					'921703'
				),
			],
		},
		setup(ctx, seeded) {
			const repo = 'e2e-fixtures/e2e-ds-wh-drift';
			const publicOrigin = 'https://webhook-ds.example.com';
			wpEval(
				`update_option( 'ran_e2e_webhook_public_origin', (string) getenv( 'E2E_DS_WH_ORIGIN' ), false );`,
				{ E2E_DS_WH_ORIGIN: publicOrigin },
				{ runtime: ctx.runtime }
			);
			ctx.stubManifest({
				[repo]: buildStubRepo(repo, '921703', {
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
		async verify(ctx, { seeded }) {
			await (
				await ctx.see('#repository-webhook-management-saved-credential')
			).selectOption(seeded.credentialIds[0]);
			const secretSelect = ctx.page.getByLabel('Webhook secret', {
				exact: true,
			});
			if (await secretSelect.isVisible().catch(() => false)) {
				await secretSelect.selectOption(seeded.webhookIds[0]);
			}
			await (await ctx.enabled(ctx.btn('Validate'))).click();
			const form = ctx.loc(WEBHOOK_FORM);
			await ctx.see(
				form.getByText(
					'The webhook settings on GitHub do not match this site. Run Set up to update them.'
				),
				undefined,
				15_000
			);
			await ctx.see(
				form.getByText('Skipped because the settings did not match.')
			);
		},
	},
	{
		title: 'Category 7: provider webhook setup failure notices (HTTP 403 denied & HTTP 404 not found)',
		id: 'cat7-webhook-setup-failure-http-403',
		repoId: '921704',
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
			await submitWebhookSetup(ctx, seeded.credentialIds[0], {
				optionalProfile: true,
			});
			await ctx.text(WEBHOOK_FORM, PERMISSION_403_MSG, 15_000);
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
			await submitWebhookSetup(ctx, seeded.credentialIds[0], {
				optionalProfile: true,
			});
			await ctx.text(
				WEBHOOK_FORM,
				'GitHub could not find the repository, or the credential cannot manage its webhooks. Nothing was changed.',
				15_000
			);
			expect(
				ctx.filterHttpErrors('422', WEBHOOK_OP_ENDPOINT)
			).toBeGreaterThan(0);
			await ctx.assertAxeClean('cat7-webhook-setup-failure-http-404');
		},
	},
	{
		title: 'Category 7: in-place Booster-created webhook secret replacement rollback & uncertain failure (#1814)',
		id: 'cat7-webhook-secret-replacement-ambiguous',
		repoId: '921705',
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
					repoWebhook(
						'E2E Booster Created Secret',
						slug,
						repoId,
						'assisted'
					),
				],
			});
			const webhookId = state.seeded.webhookIds[0];
			seedWebhookUpsertProvenance(ctx.runtime, repoId, webhookId, 1);
			const initialSecret = readWebhookSecretProbe(
				ctx.runtime,
				repoId,
				webhookId
			);
			expectSecretProbe(initialSecret, { revision: 1, webhookId });
			state.writeHookErrorManifest(403, 'Forbidden', '7');
			return { ...state, repoId, webhookId, initialSecret };
		},
		async verify(
			ctx,
			{ seeded, writeHookErrorManifest, repoId, webhookId, initialSecret }
		) {
			// 1. Definite HTTP 403 rolls back original secret at monotonic revision 3.
			await submitWebhookSetup(ctx, seeded.credentialIds[0]);
			await ctx.text(WEBHOOK_FORM, PERMISSION_403_MSG, 15_000);
			expectSecretProbe(
				readWebhookSecretProbe(ctx.runtime, repoId, webhookId),
				{ revision: 3, secretHash: initialSecret.secretHash, webhookId }
			);

			// 2. Uncertain HTTP 502 surfaces setup_failed_ambiguous and retains revision 4.
			writeHookErrorManifest(502, 'Bad Gateway', '7');
			await submitWebhookSetup(ctx, seeded.credentialIds[0]);
			await ctx.text(
				WEBHOOK_FORM,
				'Webhook management could not confirm whether setup changed the remote hook. Check the webhook on the Git provider ↗ (opens in a new tab), then Validate.',
				15_000
			);
			expectSecretProbe(
				readWebhookSecretProbe(ctx.runtime, repoId, webhookId),
				{
					revision: 4,
					notSecretHash: initialSecret.secretHash,
					webhookId,
				}
			);
			return {
				filteredExpectedHttpErrors: ctx.filterHttpErrors(
					'422',
					WEBHOOK_OP_ENDPOINT
				),
			};
		},
	},

	// Category 8: Transporter & Migrator edge states
	{
		title: 'Category 8: Transporter wrong passphrase & corrupt Blueprint archive errors',
		id: 'cat8-transporter-wrong-password-and-corrupt-archive',
		section: 'Transporter',
		setup: (ctx) => ({
			sealed: ctx.createBlueprint('cat8-sealed', {
				filename: 'e2e-ds-cat8-sealed.zip',
				sealed: true,
				packages: [
					bpPkg(
						'e2e-ds-sealed-pkg',
						'E2E DS Sealed Package',
						'921801'
					),
				],
			}),
			corruptPath: ctx.createCorruptBlueprint(
				'cat8',
				'e2e-ds-cat8-corrupt.zip'
			),
		}),
		async verify(ctx, { sealed, corruptPath }) {
			const section = await ctx.reviewBlueprint(corruptPath, {
				expectStatus: 400,
			});
			await ctx.see(
				section
					.getByText(/Booster could not read this Blueprint/i)
					.first(),
				undefined,
				15_000
			);
			await ctx.disabled(
				ctx.btn('Apply selected changes', section, false)
			);
			await ctx.assertAxeClean('cat8-corrupt-blueprint-error');

			await ctx.reviewBlueprint(sealed.zipPath, {
				password: sealed.wrongPassphrase,
				expectStatus: 400,
			});
			await ctx.see(
				section
					.getByText(
						/Booster could not read this Blueprint|password|decrypt/i
					)
					.first(),
				undefined,
				15_000
			);
			await ctx.disabled(
				ctx.btn('Apply selected changes', section, false)
			);
			await ctx.page.waitForTimeout(250);
			return {
				filteredExpectedHttpErrors: ctx.filterHttpErrors(
					'400',
					'wp-admin\\/admin-ajax\\.php'
				),
			};
		},
	},
	{
		title: 'Category 8: Transporter conflict, malformed, self-update blocked & Adopt mismatch review rows',
		id: 'cat8-transporter-conflict-malformed-and-adopt-mismatch-rows',
		section: 'Transporter',
		plugins: [
			releasePlugin(
				'e2e-ds-t-conflict',
				'E2E DS Conflict Plugin',
				'921811',
				'1.0.0'
			),
			releasePlugin(
				'e2e-ds-t-malformed',
				'E2E DS Malformed Management Plugin',
				'921812',
				'1.0.0',
				'manual',
				{ rawReleaseConfiguration: '{broken-json' }
			),
			{
				slug: 'e2e-ds-t-mismatch',
				name: 'Locally Renamed Different Plugin',
				updateUri: 'https://github.com/other-org/different-repo',
				managed: false,
			},
			releasePlugin(
				'e2e-ds-t-srcconflict',
				'E2E DS Source Conflict Owner',
				'921814',
				'1.0.0',
				'manual',
				{ repo: 'e2e-fixtures/e2e-ds-shared-repo' }
			),
		],
		setup(ctx) {
			wpEval(
				`global $wpdb; $wpdb->update( ran_booster_table_name(), array( 'release_configuration' => '{broken-json' ), array( 'package' => 'e2e-ds-t-malformed/e2e-ds-t-malformed.php' ) );`,
				{},
				{ runtime: ctx.runtime }
			);
			const blueprint = ctx.createBlueprint('cat8-edge', {
				filename: 'e2e-ds-cat8-edge-rows.zip',
				packages: [
					bpPkg(
						'e2e-ds-t-conflict',
						'E2E DS Conflict Plugin',
						'921811'
					),
					bpPkg(
						'e2e-ds-t-malformed',
						'E2E DS Malformed Management Plugin',
						'921812'
					),
					bpPkg(
						'e2e-ds-t-mismatch',
						'Blueprint Expected Plugin Name',
						'921813'
					),
					bpPkg(
						'e2e-ds-t-srcconflict-sub',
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
				slug: 'e2e-ds-t-mismatch',
				name: 'Blueprint Expected Plugin Name',
				updateUri: 'https://github.com/e2e-fixtures/e2e-ds-t-mismatch',
			});
			ctx.stubManifest({
				'e2e-fixtures/e2e-ds-t-mismatch': buildStubRepo(
					'e2e-fixtures/e2e-ds-t-mismatch',
					'921813',
					{ sha: '7', zipPath: dummyZip.zipPath }
				),
			});
			return { blueprint };
		},
		async verify(ctx, { blueprint }) {
			const section = await ctx.reviewBlueprint(blueprint.zipPath, {
				timeout: 20_000,
			});
			const table = await ctx.text(ctx.reviewTable(section), [
				'Existing Booster management differs',
				'Booster could not safely read existing management',
				'Booster cannot manage its own plugin files.',
				'Another managed package uses this repository with an incompatible update source.',
				'Installed on this site: Locally Renamed Different Plugin',
			]);
			await expect(
				ctx
					.tableRow(table, 'Blueprint Expected Plugin Name')
					.getByRole('checkbox', { name: 'Connect with Booster' })
			).not.toBeChecked();
		},
	},
	{
		title: 'Category 8: Transporter partial apply failure & WP Pusher coexistence conflict row',
		id: 'cat8-transporter-partial-apply-failure-and-coexistence',
		section: 'Transporter',
		activity: ['portability.package_apply'],
		setup(ctx) {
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
			const section = await ctx.reviewBlueprint(blueprint.zipPath);
			await ctx.btn('Apply selected changes', section).click();
			await ctx.text(
				section.locator('[data-portability-apply-results]'),
				[
					'Package installed and managed by Booster with deployment disabled.',
					'E2E DS Partial Fail Plugin',
				],
				25_000
			);
		},
		async afterCapture(ctx, { blueprint }) {
			ctx.seedWpPusher();
			await ctx.page.reload({ waitUntil: 'domcontentloaded' });
			const section = await ctx.reviewBlueprint(blueprint.zipPath, {
				waitForReviewed: false,
			});
			await ctx.see(
				section
					.getByText(
						/Another deployment plugin is active|WP Pusher and Booster are both active/i
					)
					.first(),
				undefined,
				15_000
			);
			await ctx.assertAxeClean('cat8-transporter-wppusher-coexistence');
		},
	},
	{
		title: 'Category 8: Transporter preview time-budget exhaustion notice (#1875)',
		id: 'cat8-transporter-preview-budget-exhausted',
		section: 'Transporter',
		setup(ctx) {
			const blueprint = ctx.createBlueprint('budget', {
				filename: 'e2e-ds-cat8-budget.zip',
				packages: [
					bpPkg(
						'e2e-ds-budget-a',
						'E2E DS Budget First Plugin',
						'921831'
					),
					bpPkg(
						'e2e-ds-budget-b',
						'E2E DS Budget Second Plugin',
						'921832'
					),
				],
			});
			// First lookup delays 8.2s so BlueprintRepositoryVerifier hits its 8.0s preview time budget.
			ctx.stubManifest({
				'e2e-fixtures/e2e-ds-budget-a': buildStubRepo(
					'e2e-fixtures/e2e-ds-budget-a',
					'921831',
					{ sha: 'a', delayMs: 8200 }
				),
				'e2e-fixtures/e2e-ds-budget-b': buildStubRepo(
					'e2e-fixtures/e2e-ds-budget-b',
					'921832',
					{ sha: 'b' }
				),
			});
			return { blueprint };
		},
		async verify(ctx, { blueprint }) {
			const section = await ctx.reviewBlueprint(blueprint.zipPath, {
				timeout: 30_000,
			});
			const table = ctx.reviewTable(section);
			await ctx.text(
				ctx.tableRow(table, 'E2E DS Budget First Plugin'),
				'Ready to install'
			);
			await ctx.text(ctx.tableRow(table, 'E2E DS Budget Second Plugin'), [
				'Blocked',
				'Not checked: this preview reached its time budget. Review again before applying.',
			]);
			await expect(
				section.locator('input[data-portability-review-start]')
			).toHaveValue('1');
		},
	},
];

const suite = createDegradedSuite();

test.describe('Degraded Screens Suite — Categories 5, 6, 7, and 8', () => {
	suite.installHooks(test);
	for (const spec of SCENARIOS) {
		test(spec.title, ({ page }) => suite.runScenario(page, spec));
	}
});
