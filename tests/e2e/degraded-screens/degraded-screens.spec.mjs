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
	clearDatabaseEncryptionKey,
	corruptVerifiedStorageFile,
	createDegradedSuite,
	DS_ADOPT_PLUGIN,
	DS_FRESH_PLUGIN,
	generateSyntheticGitHubToken,
	hasDatabaseEncryptionKey,
	provisionStorageAndSecrets,
	provisionUnknownSourceStorage,
	removeVerifiedStorageLeaf,
	retargetToEmptySiblingStorageLeaf,
} from './scenario-runner.mjs';

const suite = createDegradedSuite();

test.describe('Degraded Screens Suite — Categories 2, 4, and 9', () => {
	suite.installHooks(test);
	const scenario = (spec) =>
		test(spec.title, ({ page }) => suite.runScenario(page, spec));
	// ---------------------------------------------------------------------
	// Category 2: Credential storage & secret failures
	// ---------------------------------------------------------------------

	scenario({
		title: 'Category 2: storage_key_present_without_path recovery, invalid-phrase client-side validation, and zero Adopt button',
		id: 'cat2-storage-key-without-path',
		section: 'Settings',
		setup: (ctx) => ctx.seedDbKeyWithoutPath(),
		async verify({ page }) {
			const storageCard = page.locator('#ran-booster-storage');
			await expect(storageCard).toBeVisible();
			await expect(storageCard).toHaveAttribute(
				'data-ran-booster-storage-reason',
				'storage_key_present_without_path'
			);
			await expect(
				storageCard.getByRole('heading', {
					name: 'Reset database encryption key',
					level: 4,
				})
			).toBeVisible();
			await expect(
				storageCard.getByRole('button', {
					name: 'Reconnect existing storage',
				})
			).toHaveCount(0);
			const confirmationInput = storageCard.locator(
				'#ran-booster-reset-confirmation'
			);
			await expect(confirmationInput).toBeVisible();
			await expect(confirmationInput).toHaveAttribute(
				'data-ran-booster-reset-confirmation',
				'RESET DATABASE KEY'
			);
		},
		async afterCapture(ctx) {
			const storageCard = ctx.page.locator('#ran-booster-storage');
			const confirmationInput = storageCard.locator(
				'#ran-booster-reset-confirmation'
			);
			await confirmationInput.fill('WRONG PHRASE');
			await storageCard
				.getByRole('button', {
					name: 'Reset database key',
					exact: true,
				})
				.click();
			await expect(confirmationInput).toHaveAttribute(
				'aria-invalid',
				'true'
			);
			const confirmationError = storageCard.locator(
				'#ran-booster-reset-confirmation-error'
			);
			await expect(confirmationError).toBeVisible();
			await expect(confirmationError).toContainText(
				'Type RESET DATABASE KEY exactly to confirm resetting the database key.'
			);
			expect(hasDatabaseEncryptionKey(ctx.runtime)).toBe(true);
			await ctx.assertAxeClean(
				'cat2-storage-key-without-path-invalid-confirmation'
			);
		},
	});

	scenario({
		title: 'Category 2: storage_key_present_without_path with DISALLOW_FILE_MODS disabled fallback',
		id: 'cat2-storage-key-without-path-file-mods-disabled',
		constants: { DISALLOW_FILE_MODS: true },
		section: 'Settings',
		setup: (ctx) => ctx.seedDbKeyWithoutPath(),
		async verify({ page }) {
			const storageCard = page.locator('#ran-booster-storage');
			await expect(storageCard).toBeVisible();
			await expect(
				storageCard.getByRole('heading', {
					name: 'Reset database encryption key',
					level: 4,
				})
			).toBeVisible();
			await expect(
				storageCard.locator('#ran-booster-storage-file-mods-reason')
			).toContainText(
				'This site does not allow file changes, so Booster cannot change its secure storage.'
			);
			const disabledResetButton = storageCard.getByRole('button', {
				name: 'Reset database key',
				exact: true,
			});
			await expect(disabledResetButton).toBeVisible();
			await expect(disabledResetButton).toBeDisabled();
			await expect(disabledResetButton).toHaveAttribute(
				'aria-disabled',
				'true'
			);
			await expect(disabledResetButton).toHaveAttribute(
				'aria-describedby',
				'ran-booster-storage-file-mods-reason'
			);
			await expect(
				storageCard.locator('#ran-booster-reset-confirmation')
			).toHaveCount(0);
			await expect(
				storageCard.getByRole('button', {
					name: 'Reconnect existing storage',
				})
			).toHaveCount(0);
		},
	});

	scenario({
		title: 'Category 2: missing storage setup_available with expanded manual setup instructions',
		id: 'cat2-storage-missing-manual-setup',
		section: 'Settings',
		async verify({ page }) {
			const storageCard = page.locator('#ran-booster-storage');
			await expect(storageCard).toBeVisible();
			await expect(
				storageCard.locator('[data-ran-booster-storage-status]')
			).toHaveAttribute(
				'data-ran-booster-storage-status',
				'setup_available'
			);
			await expect(
				storageCard.getByRole('button', {
					name: 'Set up default storage',
					exact: true,
				})
			).toBeEnabled();
			const manualToggle = storageCard.getByRole('button', {
				name: 'Custom setup instructions',
				exact: true,
			});
			await expect(manualToggle).toBeVisible();
			await manualToggle.click();
			await expect(storageCard).toContainText(
				'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR'
			);
		},
	});

	scenario({
		title: 'Category 2: non-HTTPS admin warning on Provider credentials',
		id: 'cat2-provider-non-https-warning',
		section: 'GitHub',
		async verify({ page }) {
			const httpNotice = page.locator(
				'[data-ran-booster-http-transport-notice="plain_http"]'
			);
			await expect(httpNotice).toBeVisible();
			await expect(httpNotice).toContainText(
				'This admin page is loaded over plain HTTP.'
			);
		},
	});

	scenario({
		title: 'Category 2: Troubleshooting unified Secure storage & database worst-case attention state',
		id: 'cat2-troubleshooting-storage-attention',
		section: 'Troubleshooting',
		setup: (ctx) => ctx.seedDbKeyWithoutPath(),
		async verify({ page }) {
			const unifiedPanel = page.locator(
				'#ran-booster-installation-storage'
			);
			await expect(unifiedPanel).toBeVisible();
			await expect(unifiedPanel).toContainText(
				'Secure storage & database'
			);
			await expect(unifiedPanel).toContainText('Needs attention');
			await expect(
				page.locator('#ran-booster-installation-credential-storage')
			).toBeVisible();
			await expect(
				page.locator('#ran-booster-installation-database')
			).toBeVisible();
			await expect(
				unifiedPanel.getByRole('link', {
					name: 'Open secure credential storage settings',
					exact: true,
				})
			).toBeVisible();
		},
	});

	scenario({
		title: 'Category 2: orphaned encrypted storage file without database key (RESET STORAGE)',
		id: 'cat2-storage-orphaned-reset',
		section: 'Settings',
		setup(ctx) {
			ctx.cleanStorage('ds-orphan');
			provisionStorageAndSecrets(ctx.runtime, {
				credentials: [
					{
						label: 'E2E DS Orphaned Cred',
						kind: 'fine-grained',
						owner: 'e2e-fixtures',
					},
				],
			});
			clearDatabaseEncryptionKey(ctx.runtime);
		},
		async verify({ page }) {
			const storageCard = page.locator('#ran-booster-storage');
			await expect(storageCard).toBeVisible();
			await expect(
				storageCard.locator('[data-ran-booster-storage-status]')
			).toHaveAttribute(
				'data-ran-booster-storage-status',
				'storage_needs_attention'
			);
			await expect(
				storageCard.getByRole('heading', {
					name: 'Start over with empty credential storage',
					level: 4,
				})
			).toBeVisible();
			const confirmationInput = storageCard.locator(
				'#ran-booster-reset-confirmation'
			);
			await expect(confirmationInput).toBeVisible();
			await expect(confirmationInput).toHaveAttribute(
				'data-ran-booster-reset-confirmation',
				'RESET STORAGE'
			);
			await expect(
				storageCard.getByRole('button', {
					name: 'Reset credential storage',
					exact: true,
				})
			).toBeEnabled();
		},
	});

	scenario({
		title: 'Category 2: encrypted storage unavailable with constant credential configured',
		id: 'cat2-storage-unavailable-constant-credential',
		adminPath: 'admin.php?page=ran-booster&tab=gh&view=credentials',
		setup(ctx) {
			ctx.trackActivity('credential.validate', 'gh');
			ctx.snapshotOptions(
				['ran_booster_credential_expiry_observations'],
				'restore-constant-options'
			);
			ctx.seedDbKeyWithoutPath();
			const declaredConstantName =
				wpEval(
					`
						$policy = new RAN\\BoosterGitHubProvider\\V1\\CredentialPolicy();
						$names  = $policy->get_constant_names();
						echo is_string( $names[0] ?? null ) ? $names[0] : 'RAN_BOOSTER_GH_TOKEN';
						`,
					{},
					{ runtime: ctx.runtime }
				) || 'RAN_BOOSTER_GH_TOKEN';
			ctx.setConstants({
				[declaredConstantName]: generateSyntheticGitHubToken('classic'),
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
		async verify({ page }) {
			const storageNotice = page.locator(
				'[data-ran-booster-provider-storage-notice]'
			);
			await expect(storageNotice).toBeVisible();
			await expect(storageNotice).toContainText(
				'Saved credentials are unavailable.'
			);
			await expect(
				page.getByRole('link', {
					name: 'Add credential',
					exact: true,
				})
			).toHaveCount(0);
			await expect(
				page.getByRole('button', {
					name: 'Add credential',
					exact: true,
				})
			).toHaveCount(0);

			const credentialsTable = page.locator(
				'table.ran-booster-provider-management-table'
			);
			await expect(credentialsTable).toBeVisible();
			await expect(credentialsTable).toContainText(
				'Managed by deployment configuration'
			);
			await expect(
				credentialsTable.getByRole('link', {
					name: 'Edit',
					exact: true,
				})
			).toHaveCount(0);
			await expect(
				credentialsTable.getByRole('link', {
					name: 'Delete',
					exact: true,
				})
			).toHaveCount(0);

			const validateButton = credentialsTable.getByRole('button', {
				name: 'Validate',
				exact: true,
			});
			await expect(validateButton).toBeVisible();
			await expect(validateButton).toBeEnabled();
			await validateButton.click();
			await expect(
				page.locator(
					'#ran-booster-credential-validation-error-constant'
				)
			).toContainText('Repository credential validated successfully.', {
				timeout: 15_000,
			});
		},
		async afterCapture(ctx) {
			await ctx.gotoAdmin('admin.php?page=ran-booster-plugins-create');
			const credentialSelect = ctx.page.locator(
				'#ran-booster-credential-id'
			);
			await expect(credentialSelect).toBeVisible();
			await expect(
				credentialSelect.locator('option[value="constant"]')
			).toHaveCount(1);
			await ctx.assertAxeClean(
				'cat2-storage-unavailable-constant-install',
				{
					viewports: ['desktop', 'mobile'],
					checkOverflow: true,
				}
			);
		},
	});

	scenario({
		title: 'Category 2: Reconnect existing authenticated sibling storage offer',
		id: 'cat2-storage-adopt-existing',
		section: 'Settings',
		setup(ctx) {
			ctx.cleanStorage('ds-adopt');
			const seeded = provisionStorageAndSecrets(ctx.runtime, {
				credentials: [
					{
						label: 'E2E DS Sibling Cred',
						kind: 'fine-grained',
						owner: 'e2e-fixtures',
					},
				],
			});
			const leaves = retargetToEmptySiblingStorageLeaf(
				ctx.runtime,
				seeded.configuredPath
			);
			ctx.defer('remove-original-sibling-leaf', () =>
				removeVerifiedStorageLeaf(ctx.runtime, leaves.originalLeafDir)
			);
		},
		async verify({ page }) {
			const storageCard = page.locator('#ran-booster-storage');
			await expect(storageCard).toBeVisible();
			await expect(
				storageCard.getByRole('heading', {
					name: 'Existing Booster storage found',
					level: 4,
				})
			).toBeVisible();
			await expect(storageCard).toContainText(
				'Verified storage directory:'
			);
			await expect(
				storageCard.getByRole('button', {
					name: 'Reconnect existing storage',
					exact: true,
				})
			).toBeEnabled();
		},
	});

	scenario({
		title: 'Category 2: unreadable encrypted storage file (distinct from missing DB key)',
		id: 'cat2-storage-unreadable-file',
		section: 'Settings',
		setup(ctx) {
			ctx.cleanStorage('ds-unreadable');
			const seeded = provisionStorageAndSecrets(ctx.runtime, {
				credentials: [
					{
						label: 'E2E DS Unreadable Cred',
						kind: 'fine-grained',
						owner: 'e2e-fixtures',
					},
				],
			});
			corruptVerifiedStorageFile(ctx.runtime, seeded.configuredPath);
		},
		async verify({ page }) {
			const storageCard = page.locator('#ran-booster-storage');
			await expect(storageCard).toBeVisible();
			await expect(
				storageCard.locator('[data-ran-booster-storage-status]')
			).toHaveAttribute(
				'data-ran-booster-storage-status',
				'storage_needs_attention'
			);
			await expect(storageCard).toHaveAttribute(
				'data-ran-booster-storage-reason',
				'storage_authentication_failed'
			);
			await expect(storageCard).toContainText(
				"The secrets file could not be authenticated with this site's database key."
			);
			await expect(
				storageCard.getByRole('button', {
					name: 'Reset credential storage',
					exact: true,
				})
			).toHaveCount(0);
		},
	});

	scenario({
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
		async verify({ page }) {
			const storageCard = page.locator('#ran-booster-storage');
			await expect(storageCard).toBeVisible();
			await expect(
				storageCard.locator('[data-ran-booster-storage-status]')
			).toHaveAttribute(
				'data-ran-booster-storage-status',
				'storage_healthy'
			);
			const cronWarning = storageCard.locator(
				'#ran-booster-storage-cli-cron-warning'
			);
			await expect(cronWarning).toBeVisible();
			await expect(cronWarning).toContainText('wp-cron.php');
		},
	});

	// ---------------------------------------------------------------------
	// Category 4: Environment & coexistence locks
	// ---------------------------------------------------------------------

	scenario({
		title: 'Category 4: DISALLOW_FILE_MODS locked Settings and Provider surfaces',
		id: 'cat4-disallow-file-mods-settings-locked',
		constants: {
			DISALLOW_FILE_MODS: true,
			WP_ENVIRONMENT_TYPE: 'production',
		},
		section: 'Settings',
		async verify({ page }) {
			const branchSwitch = page.getByRole('switch', {
				name: 'Allow branch sources',
			});
			await expect(branchSwitch).toBeVisible();
			await expect(branchSwitch).toBeDisabled();
			await expect(
				page.locator('#ran-booster-save-branch_sources')
			).toBeDisabled();
			await expect(
				page.locator('#ran-booster-branch-sources-unavailable')
			).toBeVisible();

			const storageCard = page.locator('#ran-booster-storage');
			await expect(
				storageCard.locator('#ran-booster-storage-file-mods-reason')
			).toContainText(
				'This site does not allow file changes, so Booster cannot change its secure storage.'
			);
			const setupButton = storageCard.getByRole('button', {
				name: 'Set up default storage',
				exact: true,
			});
			await expect(setupButton).toBeDisabled();
			await expect(setupButton).toHaveAttribute('aria-disabled', 'true');
		},
		async afterCapture(ctx) {
			await ctx.gotoSection('GitHub');
			const providerFileModsNotice = ctx.page.locator(
				'[data-ran-booster-file-mods-notice]'
			);
			await expect(providerFileModsNotice).toBeVisible();
			await expect(providerFileModsNotice).toContainText(
				'This site does not allow file changes, so Booster cannot change saved credentials.'
			);
			await ctx.assertAxeClean('cat4-disallow-file-mods-provider-locked');
		},
	});

	scenario({
		title: 'Category 4: WP Pusher active coexistence conflict notice',
		id: 'cat4-wp-pusher-coexistence-conflict',
		section: 'Overview',
		setup: (ctx) => ctx.seedWpPusher(),
		async verify({ page }) {
			const conflictNotice = page.locator(
				'[data-ran-booster-coexistence-notice]'
			);
			await expect(conflictNotice).toBeVisible();
			await expect(conflictNotice).toContainText(
				'Booster package changes and deployments are paused'
			);
			await expect(conflictNotice).toContainText(
				'WP Pusher and Booster are both active.'
			);
		},
	});

	scenario({
		title: 'Category 4: invalid managed-package record & invalid Core self-update config on Troubleshooting',
		id: 'cat4-invalid-package-inventory-troubleshooting',
		constants: { RAN_BOOSTER_SELF_UPDATE_MODE: 'invalid' },
		section: 'Troubleshooting',
		setup: (ctx) => ctx.seedInvalidInventory(),
		async verify({ page }) {
			const inventoryPanel = page.locator(
				'#ran-booster-installation-package-inventory'
			);
			await expect(inventoryPanel).toBeVisible();
			await expect(inventoryPanel).toContainText('Incomplete');
			await expect(inventoryPanel).toContainText(
				'saved package record has invalid settings'
			);
			await expect(inventoryPanel).toContainText('Steps to fix:');
			const boosterPanel = page.locator(
				'#ran-booster-installation-booster'
			);
			await expect(boosterPanel).toBeVisible();
			await expect(boosterPanel).toContainText(
				'Core updates are off because this installation has an invalid Core updates configuration.'
			);
		},
	});

	scenario({
		title: 'Category 4: > 100 managed-package inventory truncation warning on Troubleshooting',
		id: 'cat4-overflow-package-inventory-troubleshooting',
		section: 'Troubleshooting',
		setup: (ctx) => ctx.seedOverflowInventory(),
		async verify({ page }) {
			const inventoryPanel = page.locator(
				'#ran-booster-installation-package-inventory'
			);
			await expect(inventoryPanel).toBeVisible();
			await expect(inventoryPanel).toContainText('Incomplete');
			await expect(inventoryPanel).toContainText(
				'more than 100 package records exist in a table'
			);
		},
	});

	scenario({
		title: 'Category 4: Core self-update programmatically disabled on Settings -> General',
		id: 'cat4-self-update-disabled-settings',
		constants: { RAN_BOOSTER_SELF_UPDATE_MODE: 'disabled' },
		section: 'Settings',
		async verify({ page }) {
			const selfUpdateSwitch = page.locator(
				'#ran-booster-self-update-discovery'
			);
			await expect(selfUpdateSwitch).toBeVisible();
			await expect(selfUpdateSwitch).toBeDisabled();
			await expect(
				page.locator('#ran-booster-save-self_update_discovery')
			).toBeDisabled();
			await expect(
				page.locator('#ran-booster-general-self_update_discovery')
			).toContainText('RAN_BOOSTER_SELF_UPDATE_MODE');
		},
	});

	// ---------------------------------------------------------------------
	// Category 9: Custom-role & restricted-capability states
	// ---------------------------------------------------------------------

	scenario({
		title: 'Category 9: restricted custom role gates Allow branch sources on General Settings',
		id: 'cat9-restricted-role-general-settings',
		constants: { WP_ENVIRONMENT_TYPE: 'production' },
		user: 'restricted',
		section: 'Settings',
		async verify({ page }) {
			const branchSwitch = page.getByRole('switch', {
				name: 'Allow branch sources',
			});
			await expect(branchSwitch).toBeVisible();
			await expect(branchSwitch).toBeDisabled();
			await expect(
				page.locator('#ran-booster-save-branch_sources')
			).toBeDisabled();
			await expect(
				page.locator('#ran-booster-branch-sources-unavailable')
			).toContainText(
				'Changing branch sources requires permission to update plugins and themes.'
			);
		},
	});

	scenario({
		title: 'Category 9: restricted custom role refuses Transporter adopt while allowing fresh install',
		id: 'cat9-restricted-role-transporter-adopt-refusal',
		user: 'restricted',
		section: 'Transporter',
		setup(ctx) {
			ctx.trackActivity('portability.package_apply');
			return ctx.seedTransporterAdoptVsFresh();
		},
		async verify(ctx, transporterFixtures) {
			const importSection = await ctx.reviewBlueprint(
				transporterFixtures.blueprintZipPath
			);
			const reviewTable = importSection.getByRole('table', {
				name: 'Packages in this import review',
			});
			await expect(reviewTable).toBeVisible();

			const freshRow = reviewTable
				.getByRole('row')
				.filter({ hasText: DS_FRESH_PLUGIN.name })
				.first();
			await expect(freshRow).toContainText('Ready to install');
			await expect(
				freshRow.getByRole('checkbox', { name: 'Install package' })
			).toBeChecked();

			const adoptRow = reviewTable
				.getByRole('row')
				.filter({ hasText: DS_ADOPT_PLUGIN.name })
				.first();
			await expect(adoptRow).toContainText('Cannot connect');
			await expect(adoptRow).toContainText(
				'Connecting an existing plugin requires permission to install and update plugins on this site.'
			);
			const adoptCheckbox = adoptRow.getByRole('checkbox', {
				name: 'Connect with Booster',
			});
			await expect(adoptCheckbox).toBeDisabled();
			await expect(adoptCheckbox).not.toBeChecked();

			const applyButton = importSection.getByRole('button', {
				name: 'Apply selected changes',
				exact: true,
			});
			await expect(applyButton).toBeEnabled();
			await applyButton.click();

			await expect(
				importSection.locator('[data-portability-apply-results]')
			).toContainText(
				'Package installed and managed by Booster with deployment disabled. Re-enable deployment deliberately when this site is ready.',
				{ timeout: 25_000 }
			);
			await expect(
				reviewTable
					.getByRole('row')
					.filter({ hasText: DS_FRESH_PLUGIN.name })
					.first()
			).toContainText('Already managed', { timeout: 25_000 });
			await expect(
				reviewTable
					.getByRole('row')
					.filter({ hasText: DS_ADOPT_PLUGIN.name })
					.first()
			).toContainText('Cannot connect');
		},
	});

	scenario({
		title: 'Category 9: restricted custom role gates Branch & Releases connect without update capabilities',
		id: 'cat9-restricted-role-connect-without-update-caps',
		user: 'restricted',
		adminPath: 'admin.php?page=ran-booster-plugins-create',
		setup(ctx) {
			ctx.seedPlugins([
				{
					slug: 'e2e-ds-cat9-unmanaged',
					name: 'E2E DS Cat9 Unmanaged Plugin',
					managed: false,
				},
			]);
		},
		async verify({ page }) {
			await expect(
				page.locator('#ran-booster-package-create-heading')
			).toBeVisible();
			await expect(
				page.locator('#ran-booster-repository-name')
			).toBeVisible();
			await expect(
				page.locator('select[name="ran_booster[connect]"]')
			).toHaveCount(0);
		},
	});

	scenario({
		title: 'Category 9: restricted custom role Danger Zone delete refused without delete capabilities',
		id: 'cat9-restricted-role-danger-zone-without-delete-caps',
		user: {
			role: 'ran_e2e_no_delete',
			username: 'ran_e2e_no_delete_user',
			caps: { read: true, manage_options: true, update_plugins: true },
			label: 'E2E Updater Without Delete',
		},
		adminPath: `admin.php?page=ran-booster-plugins&package=${encodeURIComponent('e2e-ds-cat9-nodelete/e2e-ds-cat9-nodelete.php')}`,
		setup(ctx) {
			ctx.seedPlugins([
				{
					slug: 'e2e-ds-cat9-nodelete',
					name: 'E2E DS Cat9 NoDelete Plugin',
					managed: true,
					repoId: '920901',
				},
			]);
		},
		async verify(ctx) {
			const dangerZone = await ctx.openDangerZone();
			await expect(
				dangerZone.getByRole('button', {
					name: 'Stop managing plugin',
					exact: true,
				})
			).toBeVisible();
			await expect(
				dangerZone.getByRole('button', {
					name: 'Stop managing and delete plugin',
					exact: true,
				})
			).toHaveCount(0);
			const deleteNotice = dangerZone.locator(
				'[data-ran-booster-delete-capability-notice]'
			);
			await expect(deleteNotice).toBeVisible();
			await expect(deleteNotice).toContainText('Deletion unavailable');
			await expect(deleteNotice).toContainText(
				'Deleting a plugin from Booster requires permission to deactivate and delete plugins on this site.'
			);
		},
	});

	scenario({
		title: 'Category 9: restricted custom role on Extensions without install or activate capabilities',
		id: 'cat9-restricted-role-extensions-without-install-caps',
		user: {
			role: 'ran_e2e_options_only',
			username: 'ran_e2e_options_only_user',
			caps: { read: true, manage_options: true },
			label: 'E2E Options Only',
		},
		section: 'Extensions',
		async verify(ctx) {
			const migratorCard = ctx.page.locator(
				'[data-extension="ran-booster-wp-pusher-migrator"]'
			);
			const bitbucketCard = ctx.page.locator(
				'[data-extension="ran-booster-bitbucket"]'
			);
			await expect(
				ctx.page.getByRole('button', { name: /^Install\b/ })
			).toHaveCount(0);
			await expect(migratorCard).toContainText(
				'You do not have permission to install plugins.'
			);
			await expect(
				bitbucketCard.getByText(
					/requires a different version of Booster/i
				)
			).toBeVisible();
			await ctx.assertAxeClean('cat9-extensions-no-install-cap');

			ctx.seedInactiveMigrator();
			await ctx.page.reload({ waitUntil: 'domcontentloaded' });
			await expect(
				ctx.page.getByRole('button', { name: /^Activate\b/ })
			).toHaveCount(0);
			await expect(
				migratorCard.getByRole('button', {
					name: 'Inactive',
					exact: true,
				})
			).toBeDisabled();
			await expect(migratorCard).toContainText(
				'You do not have permission to activate this plugin.'
			);
			await expect(
				bitbucketCard.getByText(
					/requires a different version of Booster/i
				)
			).toBeVisible();
		},
	});

	scenario({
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
		setup(ctx) {
			ctx.trackActivity('portability.package_apply');
			return ctx.seedTransporterAdoptVsFresh();
		},
		async verify(ctx, transporterFixtures) {
			for (const [pageSlug, stateName] of [
				[
					'ran-booster-plugins-create',
					'cat9-no-install-plugins-create',
				],
				['ran-booster-themes-create', 'cat9-no-install-themes-create'],
			]) {
				await ctx.gotoAdmin(`admin.php?page=${pageSlug}`);
				await expect(
					ctx.page.locator('#ran-booster-package-create-heading')
				).toBeVisible();
				await expect(
					ctx.page.locator('select[name="ran_booster[connect]"]')
				).toHaveCount(0);
				await ctx.assertAxeClean(stateName);
			}

			await ctx.gotoSection('Transporter');
			const importSection = await ctx.reviewBlueprint(
				transporterFixtures.blueprintZipPath
			);
			const applyButton = importSection.getByRole('button', {
				name: 'Apply selected changes',
				exact: true,
			});
			await expect(applyButton).toBeEnabled();
			await applyButton.click();
			await expect(
				importSection.locator('[data-portability-apply-results]')
			).toContainText(
				'You do not have permission to apply this package type.',
				{ timeout: 25_000 }
			);
		},
	});
});
