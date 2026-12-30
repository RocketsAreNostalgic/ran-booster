/**
 * On-demand Degraded Screens Playwright Suite — Categories 2, 4, and 9.
 *
 * Runs strictly on demand (`pnpm e2e:degraded-screens`) against a fresh
 * harness-owned disposable WordPress site with `RAN_E2E_AXE_MODE=enforce`.
 * Never runs in per-PR smoke CI (`pnpm test:e2e:smoke`).
 */

import { expect, test } from '@playwright/test';
import { wpEval } from '../helpers/session.mjs';
import {
	branchPlugin,
	clearDatabaseEncryptionKey,
	corruptVerifiedStorageFile,
	createDegradedSuite,
	DS_ADOPT_PLUGIN,
	DS_FRESH_PLUGIN,
	generateSyntheticGitHubToken,
	hasDatabaseEncryptionKey,
	provisionUnknownSourceStorage,
	removeVerifiedStorageLeaf,
	retargetToEmptySiblingStorageLeaf,
} from './scenario-runner.mjs';

const FILE_MODS_STORAGE_MSG =
	'This site does not allow file changes, so Booster cannot change its secure storage.';
const STORAGE_CARD = '#ran-booster-storage';
const RESET_INPUT = '#ran-booster-reset-confirmation';

async function checkStorageCard(
	ctx,
	{ status, reason, heading, resetPhrase, text } = {}
) {
	const card = await ctx.see(STORAGE_CARD, text);
	if (reason) {
		await ctx.attr(card, { 'data-ran-booster-storage-reason': reason });
	}
	if (status) {
		await ctx.attr(card.locator('[data-ran-booster-storage-status]'), {
			'data-ran-booster-storage-status': status,
		});
	}
	if (heading) {
		await ctx.see(ctx.heading(heading, 4, card));
	}
	if (resetPhrase) {
		await ctx.attr(
			card.locator(RESET_INPUT),
			{ 'data-ran-booster-reset-confirmation': resetPhrase },
			true
		);
	}
	return card;
}

const SCENARIOS = [
	// Category 2: Credential storage & secret failures
	{
		title: 'Category 2: storage_key_present_without_path recovery, invalid-phrase client-side validation, and zero Adopt button',
		id: 'cat2-storage-key-without-path',
		section: 'Settings',
		setup: (ctx) => ctx.seedDbKeyWithoutPath(),
		async verify(ctx) {
			const card = await checkStorageCard(ctx, {
				reason: 'storage_key_present_without_path',
				heading: 'Reset database encryption key',
				resetPhrase: 'RESET DATABASE KEY',
			});
			await ctx.absent(
				ctx.btn('Reconnect existing storage', card, false)
			);
		},
		async afterCapture(ctx) {
			const card = ctx.loc(STORAGE_CARD);
			const input = card.locator(RESET_INPUT);
			await input.fill('WRONG PHRASE');
			await ctx.btn('Reset database key', card).click();
			await ctx.attr(input, { 'aria-invalid': 'true' });
			await ctx.see(
				card.locator('#ran-booster-reset-confirmation-error'),
				'Type RESET DATABASE KEY exactly to confirm resetting the database key.'
			);
			expect(hasDatabaseEncryptionKey(ctx.runtime)).toBe(true);
			await ctx.assertAxeClean(
				'cat2-storage-key-without-path-invalid-confirmation'
			);
		},
	},
	{
		title: 'Category 2: storage_key_present_without_path with DISALLOW_FILE_MODS disabled fallback',
		id: 'cat2-storage-key-without-path-file-mods-disabled',
		constants: { DISALLOW_FILE_MODS: true },
		section: 'Settings',
		setup: (ctx) => ctx.seedDbKeyWithoutPath(),
		async verify(ctx) {
			const card = await checkStorageCard(ctx, {
				heading: 'Reset database encryption key',
			});
			await ctx.text(
				card.locator('#ran-booster-storage-file-mods-reason'),
				FILE_MODS_STORAGE_MSG
			);
			const btn = await ctx.disabled(
				ctx.btn('Reset database key', card),
				true
			);
			await ctx.attr(btn, {
				'aria-disabled': 'true',
				'aria-describedby': 'ran-booster-storage-file-mods-reason',
			});
			await ctx.absent(
				card.locator(RESET_INPUT),
				ctx.btn('Reconnect existing storage', card, false)
			);
		},
	},
	{
		title: 'Category 2: missing storage setup_available with expanded manual setup instructions',
		id: 'cat2-storage-missing-manual-setup',
		section: 'Settings',
		async verify(ctx) {
			const card = await checkStorageCard(ctx, {
				status: 'setup_available',
			});
			await ctx.enabled(ctx.btn('Set up default storage', card));
			await ctx.click(ctx.btn('Custom setup instructions', card));
			await ctx.text(card, 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR');
		},
	},
	{
		title: 'Category 2: non-HTTPS admin warning on Provider credentials',
		id: 'cat2-provider-non-https-warning',
		section: 'GitHub',
		verify: (ctx) =>
			ctx.see(
				'[data-ran-booster-http-transport-notice="plain_http"]',
				'This admin page is loaded over plain HTTP.'
			),
	},
	{
		title: 'Category 2: Troubleshooting unified Secure storage & database worst-case attention state',
		id: 'cat2-troubleshooting-storage-attention',
		section: 'Troubleshooting',
		setup: (ctx) => ctx.seedDbKeyWithoutPath(),
		async verify(ctx) {
			const panel = await ctx.see('#ran-booster-installation-storage', [
				'Secure storage & database',
				'Needs attention',
			]);
			await ctx.see('#ran-booster-installation-credential-storage');
			await ctx.see('#ran-booster-installation-database');
			await ctx.see(
				ctx.link('Open secure credential storage settings', panel)
			);
		},
	},
	{
		title: 'Category 2: orphaned encrypted storage file without database key (RESET STORAGE)',
		id: 'cat2-storage-orphaned-reset',
		section: 'Settings',
		storage: { tag: 'ds-orphan', creds: ['E2E DS Orphaned Cred'] },
		setup: (ctx) => clearDatabaseEncryptionKey(ctx.runtime),
		async verify(ctx) {
			const card = await checkStorageCard(ctx, {
				status: 'storage_needs_attention',
				heading: 'Start over with empty credential storage',
				resetPhrase: 'RESET STORAGE',
			});
			await ctx.enabled(ctx.btn('Reset credential storage', card));
		},
	},
	{
		title: 'Category 2: encrypted storage unavailable with constant credential configured',
		id: 'cat2-storage-unavailable-constant-credential',
		adminPath: 'admin.php?page=ran-booster&tab=gh&view=credentials',
		activity: ['credential.validate', 'gh'],
		options: ['ran_booster_credential_expiry_observations'],
		setup(ctx) {
			ctx.seedDbKeyWithoutPath();
			const constantName =
				wpEval(
					`$names = ( new RAN\\BoosterGitHubProvider\\V1\\CredentialPolicy() )->get_constant_names(); echo is_string( $names[0] ?? null ) ? $names[0] : 'RAN_BOOSTER_GH_TOKEN';`,
					{},
					{ runtime: ctx.runtime }
				) || 'RAN_BOOSTER_GH_TOKEN';
			ctx.setConstants({
				[constantName]: generateSyntheticGitHubToken('classic'),
			});
			ctx.stubManifest(
				{},
				{
					user: {
						login: 'e2e-constant-bot',
						fixture: 'degraded-screens-constant-valid',
						status: 200,
						payload: { login: 'e2e-constant-bot' },
					},
				}
			);
		},
		async verify(ctx) {
			await ctx.see(
				'[data-ran-booster-provider-storage-notice]',
				'Saved credentials are unavailable.'
			);
			await ctx.absent(
				ctx.link('Add credential'),
				ctx.btn('Add credential')
			);
			const table = await ctx.see(
				'table.ran-booster-provider-management-table',
				'Managed by deployment configuration'
			);
			await ctx.absent(
				ctx.link('Edit', table),
				ctx.link('Delete', table)
			);
			await (await ctx.enabled(ctx.btn('Validate', table), true)).click();
			await ctx.text(
				'#ran-booster-credential-validation-error-constant',
				'Repository credential validated successfully.',
				15_000
			);
		},
		async afterCapture(ctx) {
			await ctx.gotoAdmin('admin.php?page=ran-booster-plugins-create');
			await expect(
				(await ctx.see('#ran-booster-credential-id')).locator(
					'option[value="constant"]'
				)
			).toHaveCount(1);
			await ctx.assertAxeClean(
				'cat2-storage-unavailable-constant-install',
				{ viewports: ['desktop', 'mobile'], checkOverflow: true }
			);
		},
	},
	{
		title: 'Category 2: Reconnect existing authenticated sibling storage offer',
		id: 'cat2-storage-adopt-existing',
		section: 'Settings',
		storage: { tag: 'ds-adopt', creds: ['E2E DS Sibling Cred'] },
		setup(ctx, seeded) {
			const leaves = retargetToEmptySiblingStorageLeaf(
				ctx.runtime,
				seeded.configuredPath
			);
			ctx.defer('remove-original-sibling-leaf', () =>
				removeVerifiedStorageLeaf(ctx.runtime, leaves.originalLeafDir)
			);
		},
		async verify(ctx) {
			const card = await checkStorageCard(ctx, {
				heading: 'Existing Booster storage found',
				text: 'Verified storage directory:',
			});
			await ctx.enabled(ctx.btn('Reconnect existing storage', card));
		},
	},
	{
		title: 'Category 2: unreadable encrypted storage file (distinct from missing DB key)',
		id: 'cat2-storage-unreadable-file',
		section: 'Settings',
		storage: { tag: 'ds-unreadable', creds: ['E2E DS Unreadable Cred'] },
		setup: (ctx, seeded) =>
			corruptVerifiedStorageFile(ctx.runtime, seeded.configuredPath),
		async verify(ctx) {
			const card = await checkStorageCard(ctx, {
				status: 'storage_needs_attention',
				reason: 'storage_authentication_failed',
				text: "The secrets file could not be authenticated with this site's database key.",
			});
			await ctx.absent(ctx.btn('Reset credential storage', card));
		},
	},
	{
		title: 'Category 2: direct-PHP server-cron storage path warning (#2236/#2335)',
		id: 'cat2-storage-cli-cron-warning',
		section: 'Settings',
		setup(ctx) {
			const storage = provisionUnknownSourceStorage(ctx.runtime);
			ctx.defer('remove-unknown-source-leaf', () =>
				removeVerifiedStorageLeaf(ctx.runtime, storage.leafDir)
			);
			ctx.defer('clear-database-key', () =>
				clearDatabaseEncryptionKey(ctx.runtime)
			);
			ctx.setConstants({
				RAN_BOOSTER_ENCRYPTED_SECRETS_DIR: storage.leafDir,
			});
		},
		async verify(ctx) {
			const card = await checkStorageCard(ctx, {
				status: 'storage_healthy',
			});
			await ctx.see(
				card.locator('#ran-booster-storage-cli-cron-warning'),
				'wp-cron.php'
			);
		},
	},

	// Category 4: Environment & coexistence locks
	{
		title: 'Category 4: DISALLOW_FILE_MODS locked Settings and Provider surfaces',
		id: 'cat4-disallow-file-mods-settings-locked',
		constants: {
			DISALLOW_FILE_MODS: true,
			WP_ENVIRONMENT_TYPE: 'production',
		},
		section: 'Settings',
		async verify(ctx) {
			await ctx.disabled(
				ctx.page.getByRole('switch', { name: 'Allow branch sources' }),
				true
			);
			await ctx.disabled('#ran-booster-save-branch_sources');
			await ctx.see('#ran-booster-branch-sources-unavailable');
			const card = ctx.loc(STORAGE_CARD);
			await ctx.text(
				card.locator('#ran-booster-storage-file-mods-reason'),
				FILE_MODS_STORAGE_MSG
			);
			await ctx.attr(
				await ctx.disabled(ctx.btn('Set up default storage', card)),
				{ 'aria-disabled': 'true' }
			);
		},
		async afterCapture(ctx) {
			await ctx.gotoSection('GitHub');
			await ctx.see(
				'[data-ran-booster-file-mods-notice]',
				'This site does not allow file changes, so Booster cannot change saved credentials.'
			);
			await ctx.assertAxeClean('cat4-disallow-file-mods-provider-locked');
		},
	},
	{
		title: 'Category 4: WP Pusher active coexistence conflict notice',
		id: 'cat4-wp-pusher-coexistence-conflict',
		section: 'Overview',
		setup: (ctx) => ctx.seedWpPusher(),
		verify: (ctx) =>
			ctx.see('[data-ran-booster-coexistence-notice]', [
				'Booster package changes and deployments are paused',
				'WP Pusher and Booster are both active.',
			]),
	},
	{
		title: 'Category 4: invalid managed-package record & invalid Core self-update config on Troubleshooting',
		id: 'cat4-invalid-package-inventory-troubleshooting',
		constants: { RAN_BOOSTER_SELF_UPDATE_MODE: 'invalid' },
		section: 'Troubleshooting',
		setup: (ctx) => ctx.seedInvalidInventory(),
		async verify(ctx) {
			await ctx.see('#ran-booster-installation-package-inventory', [
				'Incomplete',
				'saved package record has invalid settings',
				'Steps to fix:',
			]);
			await ctx.see(
				'#ran-booster-installation-booster',
				'Core updates are off because this installation has an invalid Core updates configuration.'
			);
		},
	},
	{
		title: 'Category 4: > 100 managed-package inventory truncation warning on Troubleshooting',
		id: 'cat4-overflow-package-inventory-troubleshooting',
		section: 'Troubleshooting',
		setup: (ctx) => ctx.seedOverflowInventory(),
		verify: (ctx) =>
			ctx.see('#ran-booster-installation-package-inventory', [
				'Incomplete',
				'more than 100 package records exist in a table',
			]),
	},
	{
		title: 'Category 4: Core self-update programmatically disabled on Settings -> General',
		id: 'cat4-self-update-disabled-settings',
		constants: { RAN_BOOSTER_SELF_UPDATE_MODE: 'disabled' },
		section: 'Settings',
		async verify(ctx) {
			await ctx.disabled('#ran-booster-self-update-discovery', true);
			await ctx.disabled('#ran-booster-save-self_update_discovery');
			await ctx.text(
				'#ran-booster-general-self_update_discovery',
				'RAN_BOOSTER_SELF_UPDATE_MODE'
			);
		},
	},

	// Category 9: Custom-role & restricted-capability states
	{
		title: 'Category 9: restricted custom role gates Allow branch sources on General Settings',
		id: 'cat9-restricted-role-general-settings',
		constants: { WP_ENVIRONMENT_TYPE: 'production' },
		user: 'restricted',
		section: 'Settings',
		async verify(ctx) {
			await ctx.disabled(
				ctx.page.getByRole('switch', { name: 'Allow branch sources' }),
				true
			);
			await ctx.disabled('#ran-booster-save-branch_sources');
			await ctx.text(
				'#ran-booster-branch-sources-unavailable',
				'Changing branch sources requires permission to update plugins and themes.'
			);
		},
	},
	{
		title: 'Category 9: restricted custom role refuses Transporter adopt while allowing fresh install',
		id: 'cat9-restricted-role-transporter-adopt-refusal',
		user: 'restricted',
		section: 'Transporter',
		activity: ['portability.package_apply'],
		setup: (ctx) => ctx.seedTransporterAdoptVsFresh(),
		async verify(ctx, { blueprintZipPath }) {
			const section = await ctx.reviewBlueprint(blueprintZipPath);
			const table = await ctx.see(ctx.reviewTable(section));
			const freshRow = ctx.tableRow(table, DS_FRESH_PLUGIN.name);
			await ctx.text(freshRow, 'Ready to install');
			await expect(
				freshRow.getByRole('checkbox', { name: 'Install package' })
			).toBeChecked();

			const adoptRow = ctx.tableRow(table, DS_ADOPT_PLUGIN.name);
			await ctx.text(adoptRow, [
				'Cannot connect',
				'Connecting an existing plugin requires permission to install and update plugins on this site.',
			]);
			await expect(
				await ctx.disabled(
					adoptRow.getByRole('checkbox', {
						name: 'Connect with Booster',
					})
				)
			).not.toBeChecked();

			await (
				await ctx.enabled(ctx.btn('Apply selected changes', section))
			).click();
			await ctx.text(
				section.locator('[data-portability-apply-results]'),
				'Package installed and managed by Booster with deployment disabled. Re-enable deployment deliberately when this site is ready.',
				25_000
			);
			await ctx.text(
				ctx.tableRow(table, DS_FRESH_PLUGIN.name),
				'Already managed',
				25_000
			);
			await ctx.text(
				ctx.tableRow(table, DS_ADOPT_PLUGIN.name),
				'Cannot connect'
			);
		},
	},
	{
		title: 'Category 9: restricted custom role gates Branch & Releases connect without update capabilities',
		id: 'cat9-restricted-role-connect-without-update-caps',
		user: 'restricted',
		adminPath: 'admin.php?page=ran-booster-plugins-create',
		plugin: {
			slug: 'e2e-ds-cat9-unmanaged',
			name: 'E2E DS Cat9 Unmanaged Plugin',
			managed: false,
		},
		async verify(ctx) {
			await ctx.see('#ran-booster-package-create-heading');
			await ctx.see('#ran-booster-repository-name');
			await ctx.absent('select[name="ran_booster[connect]"]');
		},
	},
	{
		title: 'Category 9: restricted custom role Danger Zone delete refused without delete capabilities',
		id: 'cat9-restricted-role-danger-zone-without-delete-caps',
		user: {
			role: 'ran_e2e_no_delete',
			username: 'ran_e2e_no_delete_user',
			caps: { read: true, manage_options: true, update_plugins: true },
			label: 'E2E Updater Without Delete',
		},
		packageSlug: 'e2e-ds-cat9-nodelete',
		plugin: branchPlugin(
			'e2e-ds-cat9-nodelete',
			'E2E DS Cat9 NoDelete Plugin',
			'920901'
		),
		async verify(ctx) {
			const dz = await ctx.openDangerZone();
			await ctx.see(ctx.btn('Stop managing plugin', dz));
			await ctx.absent(ctx.btn('Stop managing and delete plugin', dz));
			await ctx.see(
				dz.locator('[data-ran-booster-delete-capability-notice]'),
				[
					'Deletion unavailable',
					'Deleting a plugin from Booster requires permission to deactivate and delete plugins on this site.',
				]
			);
		},
	},
	{
		title: 'Category 9: restricted custom role on Extensions without install or activate capabilities',
		id: 'cat9-restricted-role-extensions-without-install-caps',
		user: {
			role: 'ran_e2e_options_only',
			username: 'ran_e2e_options_only_user',
			caps: { read: true, manage_options: true },
			label: 'E2E Options Only',
		},
		section: 'Extensions',
		setup: (ctx) => ({
			bitbucketCompatible: ctx.isExtensionCompatible(
				'ran-booster-bitbucket'
			),
		}),
		async verify(ctx, { bitbucketCompatible }) {
			const migrator = ctx.loc(
				'[data-extension="ran-booster-wp-pusher-migrator"]'
			);
			const bitbucket = ctx.loc(
				'[data-extension="ran-booster-bitbucket"]'
			);
			const assertBitbucketCard = async () => {
				await ctx.text(bitbucket, 'Not installed');
				if (bitbucketCompatible) {
					await ctx.text(bitbucket, [
						'You do not have permission to install plugins.',
						'Compatible with your version of Booster',
					]);
					await ctx.absent(
						bitbucket.locator(
							'[data-ran-booster-badge-intent="high"]'
						)
					);
				} else {
					const bbIncompatibleBadge = bitbucket
						.locator(
							'.ran-booster-extension-card__metadata [data-ran-booster-badge-intent="high"]'
						)
						.filter({ hasText: /^Incompatible$/ });
					await expect(bbIncompatibleBadge).toHaveCount(1);
					await ctx.see(bbIncompatibleBadge);
					await ctx.absent(
						bitbucket.getByText(
							/requires a different version of Booster/i
						)
					);
				}
			};
			await ctx.absent(ctx.btn(/^Install\b/));
			await ctx.text(
				migrator,
				'You do not have permission to install plugins.'
			);
			await assertBitbucketCard();
			await ctx.assertAxeClean('cat9-extensions-no-install-cap');

			ctx.seedInertExtension('migrator', '0.1.0-beta.15');
			await ctx.page.reload({ waitUntil: 'domcontentloaded' });
			await ctx.absent(ctx.btn(/^Activate\b/));
			await ctx.disabled(ctx.btn('Inactive', migrator));
			await ctx.text(
				migrator,
				'You do not have permission to activate this plugin.'
			);
			await assertBitbucketCard();
		},
		async afterCapture(ctx, { bitbucketCompatible }) {
			await ctx
				.loc('[data-extension="ran-booster-bitbucket"]')
				.getByRole('link', {
					name: 'More details about RAN Booster for Bitbucket Cloud',
				})
				.last()
				.click();
			await ctx.see(
				ctx.page.getByRole('dialog'),
				bitbucketCompatible
					? /Compatible with your version of Booster/i
					: /requires a different version of Booster/i
			);
		},
	},
	{
		title: 'Category 9: restricted custom role without install_plugins / install_themes capabilities',
		id: 'cat9-restricted-role-no-install-caps',
		user: {
			role: 'ran_e2e_no_install',
			username: 'ran_e2e_no_install_user',
			caps: {
				read: true,
				manage_options: true,
				update_plugins: true,
				update_themes: true,
			},
			label: 'E2E Updater Without Install',
		},
		activity: ['portability.package_apply'],
		setup: (ctx) => ctx.seedTransporterAdoptVsFresh(),
		async verify(ctx, { blueprintZipPath }) {
			for (const [pageSlug, stateName] of [
				[
					'ran-booster-plugins-create',
					'cat9-no-install-plugins-create',
				],
				['ran-booster-themes-create', 'cat9-no-install-themes-create'],
			]) {
				await ctx.gotoAdmin(`admin.php?page=${pageSlug}`);
				await ctx.see('#ran-booster-package-create-heading');
				await ctx.absent('select[name="ran_booster[connect]"]');
				await ctx.assertAxeClean(stateName);
			}
			await ctx.gotoSection('Transporter');
			const section = await ctx.reviewBlueprint(blueprintZipPath);
			await (
				await ctx.enabled(ctx.btn('Apply selected changes', section))
			).click();
			await ctx.text(
				section.locator('[data-portability-apply-results]'),
				'You do not have permission to apply this package type.',
				25_000
			);
		},
	},
];

const suite = createDegradedSuite();

test.describe('Degraded Screens Suite — Categories 2, 4, and 9', () => {
	suite.installHooks(test);
	for (const spec of SCENARIOS) {
		test(spec.title, ({ page }) => suite.runScenario(page, spec));
	}
});
