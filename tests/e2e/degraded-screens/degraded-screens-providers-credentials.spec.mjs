/**
 * On-demand Degraded Screens Playwright Suite — Categories 1 and 3.
 *
 * Covers provider clashes, missing suppliers, Extensions mixed states,
 * external provider trust notices, and credential lifecycle/validation edges.
 */

import { expect, test } from '@playwright/test';
import {
	assertInsideContainer,
	assertMinimumTargetSize,
	assertNoHorizontalOverflow,
	VIEWPORTS,
} from '../helpers/geometry.mjs';
import {
	fillSecretInput,
	waitForPaintSettle,
} from '../helpers/harness-state.mjs';
import { assertNoPhpErrors } from '../helpers/session.mjs';
import {
	createDegradedSuite,
	generateSyntheticGitHubToken,
	provisionStorageAndSecrets,
} from './scenario-runner.mjs';

const VALID_PROVIDER_FACTORY_PHP =
	'static function ( RAN\\RepositoryProvider\\ProviderCredentialStore $c, RAN\\RepositoryProvider\\AuthenticatedWebhookDeliveryEvidenceReader $d, RAN\\RepositoryProvider\\ProviderRegistrationContext $x ) { return null; }';

const EXTERNAL_GITHUB_WRAPPER_HOOK = `add_action( 'ran_booster_register_providers', static function ( RAN\\RepositoryProvider\\ProviderRegistry $r ): void { $r->supersede_github( static function ( RAN\\RepositoryProvider\\ProviderCredentialStore $c, RAN\\RepositoryProvider\\AuthenticatedWebhookDeliveryEvidenceReader $d, RAN\\RepositoryProvider\\ProviderRegistrationContext $x ): RAN\\RepositoryProvider\\RepositoryProvider { $inner = RAN\\BoosterGitHubProvider\\V1\\GitHubProvider::create( $c, $d, $x->operation_allowed( ... ), $x->maximum_artifact_bytes( ... ) ); return new class( $inner ) implements RAN\\RepositoryProvider\\RepositoryProvider, RAN\\RepositoryProvider\\ProviderCredentialPolicySupplier, RAN\\RepositoryProvider\\WebhookNormalizer { public function __construct( private RAN\\RepositoryProvider\\RepositoryProvider $inner ) {} public function get_metadata(): RAN\\RepositoryProvider\\ProviderMetadata { return $this->inner->get_metadata(); } public function get_provider_diagnostics(): RAN\\RepositoryProvider\\ProviderDiagnostics { return $this->inner->get_provider_diagnostics(); } public function resolve_repository( RAN\\RepositoryProvider\\RepositoryLookupRequest $request ): RAN\\RepositoryProvider\\RepositoryDescriptor { return $this->inner->resolve_repository( $request ); } public function prepare_archive( RAN\\RepositoryProvider\\ArchiveRequest $request ): RAN\\RepositoryProvider\\PreparedArchive { return $this->inner->prepare_archive( $request ); } public function get_credential_policy(): RAN\\RepositoryProvider\\ProviderCredentialPolicy { return $this->inner->get_credential_policy(); } public function get_webhook_policy(): RAN\\RepositoryProvider\\ProviderWebhookPolicy { return $this->inner->get_webhook_policy(); } public function diagnose_webhook_readiness(): RAN\\RepositoryProvider\\ProviderDiagnosticResult { return $this->inner->diagnose_webhook_readiness(); } public function normalize_webhook( RAN\\RepositoryProvider\\WebhookRequest $request ): RAN\\RepositoryProvider\\WebhookEnvelope { return $this->inner->normalize_webhook( $request ); } }; } ); } );`;

const suite = createDegradedSuite();

test.describe('Degraded Screens Suite — Categories 1 and 3', () => {
	suite.installHooks(test);
	const scenario = (spec) =>
		test(spec.title, ({ page }) => suite.runScenario(page, spec));
	// ---------------------------------------------------------------------
	// Category 1: Provider clashes & missing suppliers
	// ---------------------------------------------------------------------

	scenario({
		title: 'Category 1: conflicting GitHub & non-GitHub provider plugins with Troubleshooting recovery',
		id: 'cat1-provider-clashes-and-troubleshooting',
		section: 'Overview',
		setup(ctx) {
			const registerGh = `add_action( 'ran_booster_register_providers', static function ( RAN\\RepositoryProvider\\ProviderRegistry $r ): void { $r->supersede_github( ${VALID_PROVIDER_FACTORY_PHP} ); } );`;
			const registerBb = `add_action( 'ran_booster_register_providers', static function ( RAN\\RepositoryProvider\\ProviderRegistry $r ): void { $r->register_with_credential_store( 'bb', ${VALID_PROVIDER_FACTORY_PHP} ); } );`;
			ctx.seedProviderPlugins([
				{
					slug: 'e2e-ds-gh-claimant-a',
					name: 'E2E GitHub Claimant Alpha',
					hookBody: registerGh,
				},
				{
					slug: 'e2e-ds-gh-claimant-b',
					name: 'E2E GitHub Claimant Beta',
					hookBody: registerGh,
				},
				{
					slug: 'e2e-ds-bb-claimant-a',
					name: 'E2E Bitbucket Claimant Alpha',
					hookBody: registerBb,
				},
				{
					slug: 'e2e-ds-bb-claimant-b',
					name: 'E2E Bitbucket Claimant Beta',
					hookBody: registerBb,
				},
			]);
		},
		async verify(ctx) {
			await expect(
				ctx.page
					.getByText(
						/GitHub is unavailable because more than one plugin provides it:/
					)
					.first()
			).toBeVisible();
			await expect(
				ctx.page
					.getByText(
						/Provider "bb" is unavailable because more than one plugin provides it:/
					)
					.first()
			).toBeVisible();
			await ctx.assertAxeClean('cat1-provider-clashes-overview');

			await ctx.gotoSection('Troubleshooting');
			const ghDiagnostics = ctx.page.locator(
				'#ran-booster-github-provider-diagnostics'
			);
			await expect(ghDiagnostics).toBeVisible();
			await expect(ghDiagnostics).toContainText('Unavailable');
			await expect(ghDiagnostics).toContainText('Steps to fix:');
			await expect(ghDiagnostics).toContainText(
				'Deactivate conflicting GitHub provider add-ons in WordPress Plugins so only one provider supplies GitHub.'
			);
		},
	});

	scenario({
		title: 'Category 1: GitHub provider add-on incompatible API signature failure',
		id: 'cat1-github-addon-failed-to-load',
		section: 'Troubleshooting',
		setup(ctx) {
			ctx.seedProviderPlugins([
				{
					slug: 'e2e-ds-gh-bad-api',
					name: 'E2E Incompatible GitHub Provider',
					hookBody: `add_action( 'ran_booster_register_providers', static function ( RAN\\RepositoryProvider\\ProviderRegistry $r ): void { $r->supersede_github( static function () { return null; } ); } );`,
				},
			]);
		},
		async verify({ page }) {
			const ghDiagnostics = page.locator(
				'#ran-booster-github-provider-diagnostics'
			);
			await expect(ghDiagnostics).toBeVisible();
			await expect(ghDiagnostics).toContainText('Unavailable');
			await expect(ghDiagnostics).toContainText(
				'Check the active GitHub provider add-on in WordPress Plugins for compatibility errors or deactivation notices.'
			);
		},
	});

	scenario({
		title: 'Category 1: deactivated catalog vs. non-catalog provider with managed packages',
		id: 'cat1-missing-catalog-vs-non-catalog-provider',
		section: 'Plugins',
		setup(ctx) {
			const catalogSlug = 'e2e-ds-missing-bb';
			const nonCatalogSlug = 'e2e-ds-missing-zz';
			ctx.seedPlugins([
				{
					slug: catalogSlug,
					name: 'E2E DS Missing Bitbucket Plugin',
					managed: true,
					provider: 'bb',
					repo: `e2e-fixtures/${catalogSlug}`,
					repoId: '921101',
				},
				{
					slug: nonCatalogSlug,
					name: 'E2E DS Missing Custom Provider Plugin',
					managed: true,
					provider: 'zz',
					repo: `e2e-fixtures/${nonCatalogSlug}`,
					repoId: '921102',
				},
			]);
			return { catalogSlug, nonCatalogSlug };
		},
		async verify({ page }) {
			await expect(
				page.getByText('E2E DS Missing Bitbucket Plugin').first()
			).toBeVisible();
			await expect(
				page.getByText('E2E DS Missing Custom Provider Plugin').first()
			).toBeVisible();
		},
		async afterCapture(ctx, { catalogSlug, nonCatalogSlug }) {
			for (const [slug, stateName, expectExtensionsLink] of [
				[catalogSlug, 'cat1-missing-catalog-edit', true],
				[nonCatalogSlug, 'cat1-missing-non-catalog-edit', false],
			]) {
				await ctx.gotoPackageEdit(slug);
				await expect(
					ctx.page.locator('#ran-booster-danger-zone')
				).toBeVisible();
				const extensionsLinks = ctx.page.locator(
					'#wpbody-content a[href*="page=ran-booster-extensions"]'
				);
				if (expectExtensionsLink) {
					await expect(extensionsLinks.first()).toBeVisible();
				} else {
					await expect(extensionsLinks).toHaveCount(0);
				}
				await ctx.assertAxeClean(stateName);
				await assertNoPhpErrors(ctx.page, {
					logOffset: ctx.phpLogOffset,
					runtime: ctx.runtime,
				});
			}
		},
	});

	scenario({
		title: 'Category 1: Extensions catalogue mixed row states (Incompatible vs. Not installed)',
		id: 'cat1-extensions-mixed-states',
		section: 'Extensions',
		setup: (ctx) => ctx.seedInactiveBitbucket('0.0.1'),
		async verify({ page }) {
			const bbCard = page.locator(
				'[data-extension="ran-booster-bitbucket"]'
			);
			await expect(bbCard).toContainText('Incompatible');
			await expect(bbCard).toContainText(
				'requires a different version of Booster'
			);
			await expect(
				page.locator(
					'[data-extension="ran-booster-wp-pusher-migrator"]'
				)
			).toContainText('Not installed');
		},
		async afterCapture(ctx) {
			await ctx.gotoAdmin(
				'admin.php?page=ran-booster-extensions&ran_booster_extension_result=incompatible&ran_booster_extension_id=ran-booster-bitbucket'
			);
			const incompatibleText =
				'This extension is not compatible with this version of Booster.';
			const extensionNotice = ctx.page
				.locator('[data-feedback-key="extension_result"]')
				.first();
			await expect(extensionNotice).toBeVisible();
			await expect(extensionNotice).toContainText(incompatibleText);
			const extensionSnackbar = ctx.page
				.locator(
					'.ran-booster-snackbar-host .components-snackbar.ran-booster-snackbar--warning'
				)
				.first();
			await expect(extensionSnackbar).toBeVisible();
			await expect(extensionSnackbar).toContainText(incompatibleText);
			await ctx.assertAxeClean(
				'cat1-extensions-incompatibility-snackbar',
				{
					viewports: ['desktop', 'mobile'],
					checkOverflow: true,
				}
			);
		},
	});

	scenario({
		title: 'Category 1: external non-bundled provider trust notice in Overview & credential modal',
		id: 'cat1-external-provider-trust-notice',
		adminPath: 'admin.php?page=ran-booster&tab=gh',
		setup(ctx) {
			ctx.seedProviderPlugins([
				{
					slug: 'e2e-ds-gh-external-trust',
					name: 'E2E External GitHub Provider',
					hookBody: EXTERNAL_GITHUB_WRAPPER_HOOK,
				},
			]);
			ctx.cleanStorage('ds-cat1-trust');
			provisionStorageAndSecrets(ctx.runtime);
		},
		async verify(ctx) {
			const overviewTrustNotice = ctx.page
				.locator('[data-ran-booster-provider-trust-notice]')
				.first();
			await expect(overviewTrustNotice).toBeVisible();
			await expect(overviewTrustNotice).toContainText(
				'E2E External GitHub Provider'
			);
			await expect(overviewTrustNotice).toContainText(
				'can read its saved credentials'
			);
			await ctx.assertAxeClean('cat1-external-provider-trust-overview');

			await ctx.gotoAdmin(
				'admin.php?page=ran-booster&tab=gh&view=credentials'
			);
			await ctx.page
				.getByRole('link', { name: 'Add credential', exact: true })
				.first()
				.click();
			const addDialog = ctx.page.getByRole('dialog', {
				name: 'Add GitHub repository credential',
			});
			await expect(addDialog).toBeVisible();
			const modalTrustNotice = addDialog.locator(
				'[data-ran-booster-provider-trust-notice]'
			);
			await expect(modalTrustNotice).toBeVisible();
			await expect(modalTrustNotice).toContainText(
				'E2E External GitHub Provider'
			);
		},
	});

	// ---------------------------------------------------------------------
	// Category 3: Credential lifecycle, validation & authority edge states
	// ---------------------------------------------------------------------

	scenario({
		title: 'Category 3: expiring-soon and expired credential banners & summary card',
		id: 'cat3-credential-expiring-and-expired-banners',
		adminPath: 'admin.php?page=ran-booster&tab=gh&view=credentials',
		setup(ctx) {
			ctx.snapshotOptions(
				['ran_booster_credential_expiry_observations'],
				'restore-expiry-options'
			);
			ctx.cleanStorage('ds-cat3-exp');
			const nowMs = Date.now();
			const isoDay = (offsetDays) =>
				new Date(nowMs + offsetDays * 86_400_000)
					.toISOString()
					.slice(0, 10);
			provisionStorageAndSecrets(ctx.runtime, {
				credentials: [
					{
						label: 'E2E Expiring Soon Token',
						kind: 'fine-grained',
						owner: 'e2e-fixtures',
						manualExpiresOn: isoDay(5),
					},
					{
						label: 'E2E Expired Token',
						kind: 'fine-grained',
						owner: 'e2e-fixtures',
						manualExpiresOn: isoDay(-2),
					},
				],
			});
		},
		async verify(ctx) {
			const { page } = ctx;
			await expect(
				page.getByText('E2E Expired Token').first()
			).toBeVisible();
			await expect(
				page.getByText('E2E Expiring Soon Token').first()
			).toBeVisible();
			await ctx.assertAxeClean('cat3-expiry-credentials-desktop');

			const credentialsCollection = page
				.locator('.ran-booster-collection')
				.first();
			const firstCredentialDetails = page
				.locator(
					'.ran-booster-provider-management-table--access [data-ran-booster-ui-disclosure="credential-details"]'
				)
				.first();
			const firstCredentialCopyButton = page
				.locator(
					'.ran-booster-provider-management-table--access [data-copy-value-button]'
				)
				.first();
			if (
				!(await firstCredentialCopyButton
					.isVisible()
					.catch(() => false))
			) {
				await firstCredentialDetails
					.locator('button, [role="button"], summary')
					.filter({ hasText: 'Credential details' })
					.first()
					.click();
			}
			await expect(firstCredentialCopyButton).toBeVisible();
			const applyRowsButton = page
				.locator('.ran-booster-provider-table-navigation')
				.getByRole('button', { name: 'Apply', exact: true });

			for (const mobileViewport of [
				VIEWPORTS.mobile,
				{ width: 320, height: 844 },
			]) {
				await page.setViewportSize(mobileViewport);
				await waitForPaintSettle(page);
				await assertNoHorizontalOverflow(
					page,
					`cat3-expiry-credentials (${mobileViewport.width}px)`
				);
				await assertInsideContainer(
					firstCredentialCopyButton,
					credentialsCollection,
					`cat3-expiry-credentials copy button (${mobileViewport.width}px)`
				);
				await assertMinimumTargetSize(
					firstCredentialCopyButton,
					`cat3-expiry-credentials copy button (${mobileViewport.width}px)`,
					32
				);

				await applyRowsButton.focus();
				await expect(applyRowsButton).toBeVisible();
				const focusedStyles = await applyRowsButton.evaluate((el) => {
					const style =
						el.ownerDocument.defaultView.getComputedStyle(el);
					return {
						position: style.position,
						clipPath: style.clipPath,
						overflow: style.overflow,
						opacity: Number.parseFloat(style.opacity),
						outlineStyle: style.outlineStyle,
						outlineWidth: Number.parseFloat(style.outlineWidth),
					};
				});
				expect(focusedStyles.position).toBe('static');
				expect(focusedStyles.clipPath).toBe('none');
				expect(focusedStyles.overflow).toBe('visible');
				expect(focusedStyles.opacity).toBeGreaterThan(0);
				expect(focusedStyles.outlineStyle).toBe('solid');
				expect(focusedStyles.outlineWidth).toBeGreaterThan(0);
				await assertInsideContainer(
					applyRowsButton,
					credentialsCollection,
					`cat3-expiry-credentials focused Apply button (${mobileViewport.width}px)`
				);
				await assertMinimumTargetSize(
					applyRowsButton,
					`cat3-expiry-credentials focused Apply button (${mobileViewport.width}px)`,
					32
				);
				await assertNoHorizontalOverflow(
					page,
					`cat3-expiry-credentials focused Apply (${mobileViewport.width}px)`
				);
				await ctx.assertAxeClean(
					`cat3-expiry-credentials-apply-focus-${mobileViewport.width}px`
				);
				await applyRowsButton.blur();
			}
			await page.setViewportSize(VIEWPORTS.desktop);

			await ctx.gotoAdmin('admin.php?page=ran-booster-plugins');
			const expiryBanner = page.locator(
				'[data-ran-booster-credential-expiry-notice]'
			);
			await expect(expiryBanner).toBeVisible();
			await expect(expiryBanner).toContainText(
				'Credential expiry reminder'
			);
			await expect(expiryBanner).toContainText('E2E Expired Token');
			await expect(expiryBanner).toContainText('E2E Expiring Soon Token');
		},
	});

	scenario({
		title: 'Category 3: missing credential profile notice on managed package Edit settings',
		id: 'cat3-missing-credential-profile-on-package',
		adminPath: `admin.php?page=ran-booster-plugins&package=${encodeURIComponent('e2e-ds-missing-cred/e2e-ds-missing-cred.php')}`,
		setup(ctx) {
			const missingCredId = 'cred_missing_ds_01';
			ctx.seedPlugins([
				{
					slug: 'e2e-ds-missing-cred',
					name: 'E2E DS Missing Cred Plugin',
					managed: true,
					private: true,
					repoId: '921301',
					credentialId: missingCredId,
				},
			]);
			return { missingCredId };
		},
		async verify({ page }, { missingCredId }) {
			const credSelect = page.locator('#ran-booster-credential-id');
			await expect(credSelect).toBeVisible();
			await expect(credSelect).toHaveValue(missingCredId);
			const missingNotice = page.locator(
				'[data-ran-booster-missing-credential]'
			);
			await expect(missingNotice).toBeVisible();
			await expect(missingNotice).toContainText(
				'The saved credential profile for this package is missing.'
			);
		},
	});

	scenario({
		title: 'Category 3: pre-save provider-invalid rejection, type-change mismatch & Validate failure',
		id: 'cat3-credential-validation-and-type-change-errors',
		adminPath: 'admin.php?page=ran-booster&tab=gh&view=credentials',
		setup(ctx) {
			ctx.trackActivity('credential.validate', 'gh');
			ctx.snapshotOptions([
				'ran_booster_credential_expiry_observations',
				'ran_booster_public_repository_lookup_profiles',
			]);
			ctx.cleanStorage('ds-cat3-val');
			provisionStorageAndSecrets(ctx.runtime, {
				credentials: [
					{
						label: 'E2E Revoked Cred',
						kind: 'fine-grained',
						owner: 'e2e-fixtures',
					},
				],
			});
			ctx.stubManifest(
				{},
				{
					user: {
						login: 'e2e-bot',
						fixture: 'degraded-screens-revoked',
						status: 401,
						payload: { message: 'Bad credentials' },
					},
				}
			);
		},
		async verify(ctx) {
			const { page } = ctx;
			const credPath =
				'admin.php?page=ran-booster&tab=gh&view=credentials';

			// 1. Pre-save 401 rejection keeps dialog open with explicit error copy.
			await page
				.getByRole('link', { name: 'Add credential', exact: true })
				.first()
				.click();
			const addDialog = page.getByRole('dialog', {
				name: 'Add GitHub repository credential',
			});
			await expect(addDialog).toBeVisible();
			await addDialog
				.getByLabel('Label (required)')
				.fill('E2E Rejected Cred');
			await addDialog
				.getByLabel('Credential type')
				.selectOption('fine-grained');
			await addDialog
				.getByLabel('Resource owner (required)')
				.fill('e2e-fixtures');
			await fillSecretInput(
				addDialog.getByLabel('Personal access token'),
				generateSyntheticGitHubToken('fine-grained')
			);
			await addDialog
				.getByRole('button', {
					name: 'Save credential',
					exact: true,
				})
				.click();
			await expect(
				addDialog
					.getByText(/Git provider rejected the credential/i)
					.first()
			).toBeVisible({ timeout: 15_000 });
			await ctx.assertAxeClean('cat3-presave-401-rejection');

			// 2. Inline Validate against 401 stub renders aligned rejection snackbar cleanly.
			await ctx.gotoAdmin(credPath);
			await page
				.getByRole('button', { name: 'Validate', exact: true })
				.first()
				.click();
			const validateSnackbar = page
				.locator('.ran-booster-snackbar-host .components-snackbar')
				.first();
			await expect(validateSnackbar).toBeVisible({ timeout: 15_000 });
			await expect(validateSnackbar).toContainText(
				/rejected|invalid|expired|Bad credentials|could not be validated/i
			);
			await ctx.assertAxeClean('cat3-validate-failure-snackbar', {
				viewports: ['desktop', 'mobile'],
				checkOverflow: true,
			});

			// 3. Edit credential and switch type fine-grained -> classic -> type-change error.
			await ctx.gotoAdmin(credPath);
			await page
				.getByRole('link', { name: 'Edit', exact: true })
				.first()
				.click();
			const editDialog = page.getByRole('dialog').first();
			await expect(editDialog).toBeVisible();
			await editDialog
				.getByLabel('Credential type')
				.selectOption('classic');
			await Promise.all([
				page.waitForResponse(
					(res) =>
						res.request().method() === 'POST' &&
						res.url().includes('wp-admin/') &&
						res.status() >= 400
				),
				editDialog
					.getByRole('button', {
						name: 'Save credential',
						exact: true,
					})
					.click(),
			]);
			const typeChangeError = editDialog
				.locator(
					'[data-ran-booster-admin-mutation-error]:not([hidden]), [data-ran-booster-field-error]:not([hidden]), [role="alert"]:not([hidden])'
				)
				.first();
			await expect(typeChangeError).toBeVisible({ timeout: 15_000 });
			await expect(typeChangeError).toContainText(/\S+/);

			return {
				filteredExpectedHttpErrors: ctx.filterHttpErrors(
					'400|401|422',
					'wp-admin\\/(?:admin-ajax|admin)\\.php'
				),
			};
		},
	});

	scenario({
		title: 'Category 3: credential delete modal lists explicit private dependents and excludes Default/null packages',
		id: 'cat3-credential-delete-modal-with-dependents',
		adminPath: 'admin.php?page=ran-booster&tab=gh&view=credentials',
		setup(ctx) {
			ctx.cleanStorage('ds-cat3-del');
			const seeded = provisionStorageAndSecrets(ctx.runtime, {
				credentials: [
					{
						label: 'E2E Sole Private Cred',
						kind: 'fine-grained',
						owner: 'e2e-fixtures',
					},
				],
			});
			ctx.seedPlugins([
				{
					slug: 'e2e-ds-priv-explicit',
					name: 'E2E Explicit Private Plugin',
					managed: true,
					private: true,
					repoId: '921311',
					credentialId: seeded.credentialIds[0],
				},
				{
					slug: 'e2e-ds-priv-default-null',
					name: 'E2E Default Null Private Plugin',
					managed: true,
					private: true,
					repoId: '921312',
					credentialId: null,
				},
			]);
		},
		async verify({ page }) {
			const deleteLink = page
				.getByRole('link', { name: 'Delete', exact: true })
				.first();
			await expect(deleteLink).toBeVisible();
			await deleteLink.click();

			const deleteDialog = page
				.getByRole('alertdialog')
				.or(page.getByRole('dialog'))
				.first();
			await expect(deleteDialog).toBeVisible({ timeout: 10_000 });
			await expect(deleteDialog).toContainText(
				'E2E Explicit Private Plugin'
			);
			await expect(deleteDialog).not.toContainText(
				'E2E Default Null Private Plugin'
			);
			await expect(deleteDialog).toContainText(
				'Revoke the token at the Git provider'
			);
		},
	});

	scenario({
		title: 'Category 3: public repository lookup stale profile warning & save error alert',
		id: 'cat3-public-lookup-stale-and-error-state',
		adminPath: 'admin.php?page=ran-booster&tab=gh',
		setup(ctx) {
			const missingProfileId = 'cred_stale_lookup_01';
			ctx.provisionLookupProfile({
				storageTag: 'ds-cat3-lookup',
				credentials: [
					{
						label: 'E2E Available Lookup Cred',
						kind: 'fine-grained',
						owner: 'e2e-fixtures',
					},
				],
				lookupProfileId: missingProfileId,
			});
			return { missingProfileId };
		},
		async verify(ctx, { missingProfileId }) {
			const lookupRegion = ctx.page.locator(
				'#ran-booster-public-lookup-profile-region'
			);
			await expect(lookupRegion).toBeVisible();
			await expect(
				lookupRegion.locator('#ran-booster-public-lookup-profile')
			).toHaveValue(missingProfileId);
			await expect(lookupRegion).toContainText(
				'The configured public lookup profile is missing. Choose Anonymous or another saved profile, then save the preference.'
			);

			await Promise.all([
				ctx.page.waitForResponse(
					(res) =>
						res.request().method() === 'POST' &&
						res.url().includes('wp-admin/') &&
						res.status() >= 400
				),
				lookupRegion
					.getByRole('button', { name: 'Save', exact: true })
					.click(),
			]);
			const lookupError = lookupRegion.locator(
				'#ran-booster-public-lookup-profile-error'
			);
			await expect(lookupError).toBeVisible({ timeout: 15_000 });
			await expect(lookupError).toContainText(/\S+/);

			return {
				filteredExpectedHttpErrors: ctx.filterHttpErrors(
					'400|404|422',
					'wp-admin\\/(?:admin-ajax|admin)\\.php'
				),
			};
		},
	});

	scenario({
		title: 'Category 3: credential replacement (Swap consumers) dialog with active dependents',
		id: 'cat3-credential-swap-dialog-with-dependents',
		adminPath: 'admin.php?page=ran-booster&tab=gh&view=credentials',
		setup(ctx) {
			const { seeded } = ctx.provisionLookupProfile({
				storageTag: 'ds-cat3-swap',
				credentials: [
					{
						label: 'E2E Swap Source Cred',
						kind: 'fine-grained',
						owner: 'e2e-fixtures',
					},
					{
						label: 'E2E Swap Target Cred',
						kind: 'fine-grained',
						owner: 'e2e-fixtures',
					},
				],
				lookupProfileId: (s) => s.credentialIds[0],
			});
			ctx.seedPlugins([
				{
					slug: 'e2e-ds-swap-dependent',
					name: 'E2E Swap Dependent Plugin',
					managed: true,
					private: true,
					repoId: '921321',
					credentialId: seeded.credentialIds[0],
				},
			]);
			return { seeded };
		},
		async verify({ page }, { seeded }) {
			const swapTrigger = page
				.locator('.ran-booster-open-swap-credential-modal')
				.first();
			await expect(swapTrigger).toBeVisible();
			await swapTrigger.click();

			const swapDialog = page.getByRole('dialog', {
				name: 'Swap credential consumers',
			});
			await expect(swapDialog).toBeVisible({ timeout: 10_000 });
			await expect(swapDialog).toContainText('E2E Swap Dependent Plugin');
			const targetSelect = swapDialog.locator(
				'#ran-booster-swap-access-replacement'
			);
			await expect(targetSelect).toContainText('E2E Swap Target Cred');
			await targetSelect.selectOption(seeded.credentialIds[1]);
			const transferCheckbox = swapDialog.locator(
				'#ran-booster-swap-access-transfer-public-lookup'
			);
			await expect(transferCheckbox).toBeVisible();
			await expect(transferCheckbox).toBeChecked();
		},
	});
});
