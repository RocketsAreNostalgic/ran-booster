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
	branchPlugin,
	createDegradedSuite,
	generateSyntheticGitHubToken,
} from './scenario-runner.mjs';

const providerHook = (body) =>
	`add_action( 'ran_booster_register_providers', static function ( RAN\\RepositoryProvider\\ProviderRegistry $r ): void { ${body} } );`;

const VALID_PROVIDER_FACTORY_PHP =
	'static function ( RAN\\RepositoryProvider\\ProviderCredentialStore $c, RAN\\RepositoryProvider\\AuthenticatedWebhookDeliveryEvidenceReader $d, RAN\\RepositoryProvider\\ProviderRegistrationContext $x ) { return null; }';

const EXTERNAL_GITHUB_WRAPPER_HOOK = providerHook(
	`$r->supersede_github( static function ( RAN\\RepositoryProvider\\ProviderCredentialStore $c, RAN\\RepositoryProvider\\AuthenticatedWebhookDeliveryEvidenceReader $d, RAN\\RepositoryProvider\\ProviderRegistrationContext $x ): RAN\\RepositoryProvider\\RepositoryProvider { $inner = RAN\\BoosterGitHubProvider\\V1\\GitHubProvider::create( $c, $d, $x->operation_allowed( ... ), $x->maximum_artifact_bytes( ... ) ); return new class( $inner ) implements RAN\\RepositoryProvider\\RepositoryProvider, RAN\\RepositoryProvider\\ProviderCredentialPolicySupplier, RAN\\RepositoryProvider\\WebhookNormalizer { public function __construct( private RAN\\RepositoryProvider\\RepositoryProvider $inner ) {} public function get_metadata(): RAN\\RepositoryProvider\\ProviderMetadata { return $this->inner->get_metadata(); } public function get_provider_diagnostics(): RAN\\RepositoryProvider\\ProviderDiagnostics { return $this->inner->get_provider_diagnostics(); } public function resolve_repository( RAN\\RepositoryProvider\\RepositoryLookupRequest $request ): RAN\\RepositoryProvider\\RepositoryDescriptor { return $this->inner->resolve_repository( $request ); } public function prepare_archive( RAN\\RepositoryProvider\\ArchiveRequest $request ): RAN\\RepositoryProvider\\PreparedArchive { return $this->inner->prepare_archive( $request ); } public function get_credential_policy(): RAN\\RepositoryProvider\\ProviderCredentialPolicy { return $this->inner->get_credential_policy(); } public function get_webhook_policy(): RAN\\RepositoryProvider\\ProviderWebhookPolicy { return $this->inner->get_webhook_policy(); } public function diagnose_webhook_readiness(): RAN\\RepositoryProvider\\ProviderDiagnosticResult { return $this->inner->diagnose_webhook_readiness(); } public function normalize_webhook( RAN\\RepositoryProvider\\WebhookRequest $request ): RAN\\RepositoryProvider\\WebhookEnvelope { return $this->inner->normalize_webhook( $request ); } }; } );`
);

const CREDENTIALS_ADMIN_PATH =
	'admin.php?page=ran-booster&tab=gh&view=credentials';
const GH_DIAGNOSTICS = '#ran-booster-github-provider-diagnostics';
const TRUST_NOTICE = '[data-ran-booster-provider-trust-notice]';

const SCENARIOS = [
	// Category 1: Provider clashes & missing suppliers
	{
		title: 'Category 1: conflicting GitHub & non-GitHub provider plugins with Troubleshooting recovery',
		id: 'cat1-provider-clashes-and-troubleshooting',
		section: 'Overview',
		setup(ctx) {
			const registerGh = providerHook(
				`$r->supersede_github( ${VALID_PROVIDER_FACTORY_PHP} );`
			);
			const registerBb = providerHook(
				`$r->register_with_credential_store( 'bb', ${VALID_PROVIDER_FACTORY_PHP} );`
			);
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
			await ctx.see(
				ctx.page
					.getByText(
						/GitHub is unavailable because more than one plugin provides it:/
					)
					.first()
			);
			await ctx.see(
				ctx.page
					.getByText(
						/Provider "bb" is unavailable because more than one plugin provides it:/
					)
					.first()
			);
			await ctx.assertAxeClean('cat1-provider-clashes-overview');
			await ctx.gotoSection('Troubleshooting');
			await ctx.see(GH_DIAGNOSTICS, [
				'Unavailable',
				'Steps to fix:',
				'Deactivate conflicting GitHub provider add-ons in WordPress Plugins so only one provider supplies GitHub.',
			]);
		},
	},
	{
		title: 'Category 1: GitHub provider add-on incompatible API signature failure',
		id: 'cat1-github-addon-failed-to-load',
		section: 'Troubleshooting',
		setup: (ctx) =>
			ctx.seedProviderPlugins([
				{
					slug: 'e2e-ds-gh-bad-api',
					name: 'E2E Incompatible GitHub Provider',
					hookBody: providerHook(
						`$r->supersede_github( static function () { return null; } );`
					),
				},
			]),
		verify: (ctx) =>
			ctx.see(GH_DIAGNOSTICS, [
				'Unavailable',
				'Check the active GitHub provider add-on in WordPress Plugins for compatibility errors or deactivation notices.',
			]),
	},
	{
		title: 'Category 1: deactivated catalog vs. non-catalog provider with managed packages',
		id: 'cat1-missing-catalog-vs-non-catalog-provider',
		section: 'Plugins',
		plugins: [
			branchPlugin(
				'e2e-ds-missing-bb',
				'E2E DS Missing Bitbucket Plugin',
				'921101',
				'manual',
				{ provider: 'bb' }
			),
			branchPlugin(
				'e2e-ds-missing-zz',
				'E2E DS Missing Custom Provider Plugin',
				'921102',
				'manual',
				{ provider: 'zz' }
			),
		],
		async verify(ctx) {
			await ctx.see(
				ctx.page.getByText('E2E DS Missing Bitbucket Plugin').first()
			);
			await ctx.see(
				ctx.page
					.getByText('E2E DS Missing Custom Provider Plugin')
					.first()
			);
		},
		async afterCapture(ctx) {
			for (const [slug, stateName, expectExtensionsLink] of [
				['e2e-ds-missing-bb', 'cat1-missing-catalog-edit', true],
				['e2e-ds-missing-zz', 'cat1-missing-non-catalog-edit', false],
			]) {
				await ctx.gotoPackageEdit(slug);
				await ctx.see('#ran-booster-danger-zone');
				const links = ctx.loc(
					'#wpbody-content a[href*="page=ran-booster-extensions"]'
				);
				await (expectExtensionsLink
					? ctx.see(links.first())
					: ctx.absent(links));
				await ctx.assertAxeClean(stateName);
				await assertNoPhpErrors(ctx.page, {
					logOffset: ctx.phpLogOffset,
					runtime: ctx.runtime,
				});
			}
		},
	},
	{
		title: 'Category 1: Extensions catalogue mixed row states (Incompatible vs. Not installed)',
		id: 'cat1-extensions-mixed-states',
		section: 'Extensions',
		setup(ctx) {
			ctx.seedInertExtension('bitbucket', '0.0.1');
			return {
				bitbucketCompatible: ctx.isExtensionCompatible(
					'ran-booster-bitbucket'
				),
			};
		},
		async verify(ctx, { bitbucketCompatible }) {
			const bitbucket = ctx.loc(
				'[data-extension="ran-booster-bitbucket"]'
			);
			if (bitbucketCompatible) {
				await ctx.see(
					bitbucket
						.locator(
							'.ran-booster-extension-card__metadata [data-ran-booster-badge-intent="none"]'
						)
						.filter({ hasText: /^Installed, inactive$/ })
				);
				await ctx.enabled(
					ctx.btn(
						'Activate RAN Booster for Bitbucket Cloud',
						bitbucket
					)
				);
				await ctx.text(
					bitbucket,
					/Your installed version 0\.0\.1 is older; update it in Plugins/i
				);
			} else {
				const incompatibleBadge = bitbucket
					.locator(
						'.ran-booster-extension-card__metadata [data-ran-booster-badge-intent="high"]'
					)
					.filter({ hasText: /^Incompatible$/ });
				await expect(incompatibleBadge).toHaveCount(1);
				await ctx.see(incompatibleBadge);
				const incompatibleButton = await ctx.disabled(
					ctx.btn('Incompatible', bitbucket)
				);
				await expect(incompatibleButton).not.toHaveAttribute(
					'aria-describedby'
				);
				await ctx.absent(
					bitbucket.getByText(
						/requires a different version of Booster/i
					)
				);
			}
			await ctx.text(
				'[data-extension="ran-booster-wp-pusher-migrator"]',
				'Not installed'
			);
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
					? /Your installed version 0\.0\.1 is older; update it in Plugins/i
					: /requires a different version of Booster/i
			);
			await ctx.gotoAdmin(
				'admin.php?page=ran-booster-extensions&ran_booster_extension_result=incompatible&ran_booster_extension_id=ran-booster-bitbucket'
			);
			const text =
				'This extension is not compatible with this version of Booster.';
			await ctx.see(
				ctx.loc('[data-feedback-key="extension_result"]').first(),
				text
			);
			await ctx.see(
				ctx
					.loc(
						'.ran-booster-snackbar-host .ran-booster-snackbar.ran-booster-snackbar--warning'
					)
					.first(),
				text
			);
			await ctx.assertAxeClean(
				'cat1-extensions-incompatibility-snackbar',
				{ viewports: ['desktop', 'mobile'], checkOverflow: true }
			);
		},
	},
	{
		title: 'Category 1: external non-bundled provider trust notice in Overview & credential modal',
		id: 'cat1-external-provider-trust-notice',
		adminPath: 'admin.php?page=ran-booster&tab=gh',
		storage: { tag: 'ds-cat1-trust' },
		setup: (ctx) =>
			ctx.seedProviderPlugins([
				{
					slug: 'e2e-ds-gh-external-trust',
					name: 'E2E External GitHub Provider',
					hookBody: EXTERNAL_GITHUB_WRAPPER_HOOK,
				},
			]),
		async verify(ctx) {
			await ctx.see(ctx.loc(TRUST_NOTICE).first(), [
				'E2E External GitHub Provider',
				'can read its saved credentials',
			]);
			await ctx.assertAxeClean('cat1-external-provider-trust-overview');
			await ctx.gotoAdmin(CREDENTIALS_ADMIN_PATH);
			await ctx.link('Add credential').first().click();
			const dialog = await ctx.see(
				ctx.page.getByRole('dialog', {
					name: 'Add GitHub repository credential',
				})
			);
			await ctx.see(
				dialog.locator(TRUST_NOTICE),
				'E2E External GitHub Provider'
			);
		},
	},

	// Category 3: Credential lifecycle, validation & authority edge states
	{
		title: 'Category 3: expiring-soon and expired credential banners & summary card',
		id: 'cat3-credential-expiring-and-expired-banners',
		adminPath: CREDENTIALS_ADMIN_PATH,
		options: ['ran_booster_credential_expiry_observations'],
		setup(ctx) {
			const isoDay = (d) =>
				new Date(Date.now() + d * 86_400_000)
					.toISOString()
					.slice(0, 10);
			ctx.seedStorage('ds-cat3-exp', {
				creds: [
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
			await ctx.see(page.getByText('E2E Expired Token').first());
			await ctx.see(page.getByText('E2E Expiring Soon Token').first());
			await ctx.assertAxeClean('cat3-expiry-credentials-desktop');

			const collection = page.locator('.ran-booster-collection').first();
			const copyBtn = page
				.locator(
					'.ran-booster-provider-management-table--access [data-copy-value-button]'
				)
				.first();
			if (!(await copyBtn.isVisible().catch(() => false))) {
				await page
					.locator(
						'.ran-booster-provider-management-table--access [data-ran-booster-ui-disclosure="credential-details"]'
					)
					.first()
					.locator('button, [role="button"], summary')
					.filter({ hasText: 'Credential details' })
					.first()
					.click();
			}
			await expect(copyBtn).toBeVisible();
			const applyRowsBtn = ctx.btn(
				'Apply',
				page.locator('.ran-booster-provider-table-navigation')
			);

			for (const vp of [VIEWPORTS.mobile, { width: 320, height: 844 }]) {
				await page.setViewportSize(vp);
				await waitForPaintSettle(page);
				await assertNoHorizontalOverflow(
					page,
					`cat3-expiry-credentials (${vp.width}px)`
				);
				await assertInsideContainer(
					copyBtn,
					collection,
					`cat3-expiry-credentials copy button (${vp.width}px)`
				);
				await assertMinimumTargetSize(
					copyBtn,
					`cat3-expiry-credentials copy button (${vp.width}px)`,
					32
				);

				await applyRowsBtn.focus();
				await expect(applyRowsBtn).toBeVisible();
				const styles = await applyRowsBtn.evaluate((el) => {
					const s = el.ownerDocument.defaultView.getComputedStyle(el);
					return {
						position: s.position,
						clipPath: s.clipPath,
						overflow: s.overflow,
						opacity: Number.parseFloat(s.opacity),
						outlineStyle: s.outlineStyle,
						outlineWidth: Number.parseFloat(s.outlineWidth),
					};
				});
				expect(styles).toMatchObject({
					position: 'static',
					clipPath: 'none',
					overflow: 'visible',
					outlineStyle: 'solid',
				});
				expect(styles.opacity).toBeGreaterThan(0);
				expect(styles.outlineWidth).toBeGreaterThan(0);
				await assertInsideContainer(
					applyRowsBtn,
					collection,
					`cat3-expiry-credentials focused Apply button (${vp.width}px)`
				);
				await assertMinimumTargetSize(
					applyRowsBtn,
					`cat3-expiry-credentials focused Apply button (${vp.width}px)`,
					32
				);
				await assertNoHorizontalOverflow(
					page,
					`cat3-expiry-credentials focused Apply (${vp.width}px)`
				);
				await ctx.assertAxeClean(
					`cat3-expiry-credentials-apply-focus-${vp.width}px`
				);
				await applyRowsBtn.blur();
			}
			await page.setViewportSize(VIEWPORTS.desktop);
			await ctx.gotoAdmin('admin.php?page=ran-booster-plugins');
			await ctx.see('[data-ran-booster-credential-expiry-notice]', [
				'Credential expiry reminder',
				'E2E Expired Token',
				'E2E Expiring Soon Token',
			]);
		},
	},
	{
		title: 'Category 3: missing credential profile notice on managed package Edit settings',
		id: 'cat3-missing-credential-profile-on-package',
		packageSlug: 'e2e-ds-missing-cred',
		plugin: branchPlugin(
			'e2e-ds-missing-cred',
			'E2E DS Missing Cred Plugin',
			'921301',
			'manual',
			{ private: true, credentialId: 'cred_missing_ds_01' }
		),
		async verify(ctx) {
			await expect(
				await ctx.see('#ran-booster-credential-id')
			).toHaveValue('cred_missing_ds_01');
			await ctx.see(
				'[data-ran-booster-missing-credential]',
				'The saved credential profile for this package is missing.'
			);
		},
	},
	{
		title: 'Category 3: pre-save provider-invalid rejection, type-change mismatch & Validate failure',
		id: 'cat3-credential-validation-and-type-change-errors',
		adminPath: CREDENTIALS_ADMIN_PATH,
		activity: ['credential.validate', 'gh'],
		options: [
			'ran_booster_credential_expiry_observations',
			'ran_booster_public_repository_lookup_profiles',
		],
		storage: { tag: 'ds-cat3-val', creds: ['E2E Revoked Cred'] },
		setup: (ctx) =>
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
			),
		async verify(ctx) {
			const { page } = ctx;
			// 1. Pre-save 401 rejection keeps dialog open with explicit error copy.
			await ctx.link('Add credential').first().click();
			const addDialog = await ctx.see(
				page.getByRole('dialog', {
					name: 'Add GitHub repository credential',
				})
			);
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
			await ctx.btn('Save credential', addDialog).click();
			await ctx.see(
				addDialog
					.getByText(/Git provider rejected the credential/i)
					.first(),
				undefined,
				15_000
			);
			await ctx.assertAxeClean('cat3-presave-401-rejection');

			// 2. Inline Validate against 401 stub renders aligned rejection snackbar cleanly.
			await ctx.gotoAdmin(CREDENTIALS_ADMIN_PATH);
			await ctx.btn('Validate').first().click();
			await ctx.see(
				page
					.locator('.ran-booster-snackbar-host .ran-booster-snackbar')
					.first(),
				/rejected|invalid|expired|Bad credentials|could not be validated/i,
				15_000
			);
			await ctx.assertAxeClean('cat3-validate-failure-snackbar', {
				viewports: ['desktop', 'mobile'],
				checkOverflow: true,
			});

			// 3. Edit credential and switch type fine-grained -> classic -> type-change error.
			await ctx.gotoAdmin(CREDENTIALS_ADMIN_PATH);
			await ctx.link('Edit').first().click();
			const editDialog = await ctx.see(page.getByRole('dialog').first());
			await editDialog
				.getByLabel('Credential type')
				.selectOption('classic');
			await ctx.waitForPostError(() =>
				ctx.btn('Save credential', editDialog).click()
			);
			await ctx.see(
				editDialog
					.locator(
						'[data-ran-booster-admin-mutation-error]:not([hidden]), [data-ran-booster-field-error]:not([hidden]), [role="alert"]:not([hidden])'
					)
					.first(),
				/\S+/,
				15_000
			);
			return {
				filteredExpectedHttpErrors: ctx.filterHttpErrors(
					'400|401|422',
					'wp-admin\\/(?:admin-ajax|admin)\\.php'
				),
			};
		},
	},
	{
		title: 'Category 3: credential delete modal lists explicit private dependents and excludes Default/null packages',
		id: 'cat3-credential-delete-modal-with-dependents',
		adminPath: CREDENTIALS_ADMIN_PATH,
		storage: { tag: 'ds-cat3-del', creds: ['E2E Sole Private Cred'] },
		setup: (ctx, seeded) =>
			ctx.seedPlugins([
				branchPlugin(
					'e2e-ds-priv-explicit',
					'E2E Explicit Private Plugin',
					'921311',
					'manual',
					{ private: true, credentialId: seeded.credentialIds[0] }
				),
				branchPlugin(
					'e2e-ds-priv-default-null',
					'E2E Default Null Private Plugin',
					'921312',
					'manual',
					{ private: true, credentialId: null }
				),
			]),
		async verify(ctx) {
			await ctx.click(ctx.link('Delete').first());
			const dialog = await ctx.see(
				ctx.page
					.getByRole('alertdialog')
					.or(ctx.page.getByRole('dialog'))
					.first(),
				[
					'E2E Explicit Private Plugin',
					'Revoke the token at the Git provider',
				],
				10_000
			);
			await expect(dialog).not.toContainText(
				'E2E Default Null Private Plugin'
			);
		},
	},
	{
		title: 'Category 3: public repository lookup stale profile warning & save error alert',
		id: 'cat3-public-lookup-stale-and-error-state',
		adminPath: 'admin.php?page=ran-booster&tab=gh',
		setup(ctx) {
			const missingProfileId = 'cred_stale_lookup_01';
			ctx.provisionLookupProfile({
				storageTag: 'ds-cat3-lookup',
				creds: ['E2E Available Lookup Cred'],
				lookupProfileId: missingProfileId,
			});
			return { missingProfileId };
		},
		async verify(ctx, { missingProfileId }) {
			const region = await ctx.see(
				'#ran-booster-public-lookup-profile-region',
				'The configured public lookup profile is missing. Choose Anonymous or another saved profile, then save the preference.'
			);
			await expect(
				region.locator('#ran-booster-public-lookup-profile')
			).toHaveValue(missingProfileId);
			await ctx.waitForPostError(() => ctx.btn('Save', region).click());
			await ctx.see(
				region.locator('#ran-booster-public-lookup-profile-error'),
				/\S+/,
				15_000
			);
			return {
				filteredExpectedHttpErrors: ctx.filterHttpErrors(
					'400|404|422',
					'wp-admin\\/(?:admin-ajax|admin)\\.php'
				),
			};
		},
	},
	{
		title: 'Category 3: credential replacement (Swap consumers) dialog with active dependents',
		id: 'cat3-credential-swap-dialog-with-dependents',
		adminPath: CREDENTIALS_ADMIN_PATH,
		setup(ctx) {
			const { seeded } = ctx.provisionLookupProfile({
				storageTag: 'ds-cat3-swap',
				creds: ['E2E Swap Source Cred', 'E2E Swap Target Cred'],
				lookupProfileId: (s) => s.credentialIds[0],
			});
			ctx.seedPlugins([
				branchPlugin(
					'e2e-ds-swap-dependent',
					'E2E Swap Dependent Plugin',
					'921321',
					'manual',
					{ private: true, credentialId: seeded.credentialIds[0] }
				),
			]);
			return { seeded };
		},
		async verify(ctx, { seeded }) {
			await ctx.click(
				ctx.loc('.ran-booster-open-swap-credential-modal').first()
			);
			const dialog = await ctx.see(
				ctx.page.getByRole('dialog', {
					name: 'Swap credential consumers',
				}),
				'E2E Swap Dependent Plugin',
				10_000
			);
			const targetSelect = await ctx.text(
				dialog.locator('#ran-booster-swap-access-replacement'),
				'E2E Swap Target Cred'
			);
			await targetSelect.selectOption(seeded.credentialIds[1]);
			await expect(
				await ctx.see(
					dialog.locator(
						'#ran-booster-swap-access-transfer-public-lookup'
					)
				)
			).toBeChecked();
		},
	},
];

const suite = createDegradedSuite();

test.describe('Degraded Screens Suite — Categories 1 and 3', () => {
	suite.installHooks(test);
	for (const spec of SCENARIOS) {
		test(spec.title, ({ page }) => suite.runScenario(page, spec));
	}
});
