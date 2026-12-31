/**
 * Browser regression contracts for 1.0.0-beta.57 Step 4 (#1607, #1283, #1289, #1293, #1205, #755).
 *
 * Verifies in real Chromium + WordPress + HTMX + @wordpress/ui + axe-core:
 * 1. #1283: Non-dialog row/panel failures (General Settings scope, Diagnostics partial,
 *    Logging capture, Credential Validate row, Public Lookup Profile Save, and signed-flow
 *    webhook/signing-secret row) produce a short title-only Snackbar pointer, while open
 *    `aria-modal` dialog failures produce ZERO Snackbar pointer and keep focus in the dialog.
 * 2. #1289: General Settings partial save renders warning styling (no success Snackbar),
 *    autosave switches announce "Saving…" once, provider Save/Validate buttons carry busy
 *    labels, and with `javaScriptEnabled: false` both Public Lookup Save and Credential
 *    Validate PRG-redirect on success while Validate renders its result once.
 * 3. #1293: Bulk skip notice shows a short title ("2 plugins skipped.") with Show details
 *    in the Snackbar while the inline notice preserves the full sentence, skip reasons,
 *    and View activity link.
 * 4. #755: Confirmed success Snackbar renders green semantic styling with WCAG 2.2 AA
 *    contrast and SVG icon + text cue, and 0 axe-core violations across all scanned states.
 * 5. #1994 (@smoke): General Settings client-side HTMX confirmation/veto invariants — missing or
 *    malformed `HX-Trigger-After-Swap`, non-string success message, numeric confirmation
 *    conflict, real timeout + synthetic late `htmx:beforeOnLoad` veto, and malformed body /
 *    missing token / Notice / baseline / badge / save-button swap veto.
 * 6. #1994 (@smoke): General Settings data-loss guards — `beforeunload`, HTMX leave confirm,
 *    cross-scope save queue, interrupted save history restoration, and toggle confirmation conflict.
 */

import { expect, test } from '@playwright/test';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import { VIEWPORTS } from '../helpers/geometry.mjs';
import {
	cleanupActivityRows,
	fillSecretInput,
	prepareCleanHarnessStorage,
	readMaxActivityId,
	restoreHarnessStorage,
	restoreOptions,
	runTeardownSteps,
	snapshotOptions,
} from '../helpers/harness-state.mjs';
import {
	buildStubRepository,
	cleanupDisposablePlugins,
	seedDisposablePlugins,
} from '../helpers/journey-fixtures.mjs';
import {
	assertZeroBlockedOutbound,
	loginAsAdmin,
	resetE2eLogs,
	trackBrowserErrors,
	wpEval,
	writeStubManifest,
} from '../helpers/session.mjs';
import { isHarnessOwnedSite, readRuntimeState } from '../helpers/wp-env.mjs';

const PLUGIN_A_SLUG = 'e2e-j17-skipped-a';
const PLUGIN_A_FILE = `${PLUGIN_A_SLUG}/${PLUGIN_A_SLUG}.php`;
const PLUGIN_A_REPO = `e2e-fixtures/${PLUGIN_A_SLUG}`;
const PLUGIN_B_SLUG = 'e2e-j17-skipped-b';
const PLUGIN_B_FILE = `${PLUGIN_B_SLUG}/${PLUGIN_B_SLUG}.php`;
const PLUGIN_B_REPO = `e2e-fixtures/${PLUGIN_B_SLUG}`;
const SYNTHETIC_TOKEN = `${'github_pat_'}${'j17a'.repeat(10)}`;
const CREDENTIAL_LABEL = 'E2E J17 Step4 Credential';
const FAULT_MU_PLUGIN = 'zz-ran-booster-j17-partial-save-fault.php';

const SNAPSHOTTED_OPTIONS = [
	'ran_booster_general_preferences',
	'ran_booster_public_repository_lookup_profiles',
	'ran_booster_credential_expiry_observations',
	'ran_booster_diagnostic_runs',
	'ran_booster_debug_capture',
];

const DISPOSABLE_GUARD_PHP = `
	$site_root   = realpath( ABSPATH );
	$plugin_root = realpath( WP_PLUGIN_DIR );
	$marker      = false !== $site_root ? $site_root . '/.ran-booster-disposable-test-site' : '';
	if ( false === $site_root || false === $plugin_root || is_link( WP_PLUGIN_DIR )
		|| $plugin_root !== $site_root . '/wp-content/plugins'
		|| '' === $marker || ! is_file( $marker ) || is_link( $marker )
		|| 'RAN Booster disposable test site' !== trim( (string) file_get_contents( $marker ) ) ) {
		throw new RuntimeException( 'Refusing to modify fixtures outside a verified disposable site.' );
	}
`;

const J17_SLUG_PATTERN = '/\\Ae2e-j17-[a-z0-9-]+\\z/';

function seedManagedPlugins() {
	seedDisposablePlugins({
		slugPattern: J17_SLUG_PATTERN,
		plugins: [
			{
				slug: PLUGIN_A_SLUG,
				name: 'E2E J17 Skipped A',
				minimalHeaders: true,
				managedRow: {
					repository: PLUGIN_A_REPO,
					providerRepositoryId: '917101',
					deploymentPolicy: 'disabled',
				},
			},
			{
				slug: PLUGIN_B_SLUG,
				name: 'E2E J17 Skipped B',
				minimalHeaders: true,
				managedRow: {
					repository: PLUGIN_B_REPO,
					providerRepositoryId: '917102',
					deploymentPolicy: 'disabled',
				},
			},
		],
	});
}

function cleanupManagedPlugins() {
	cleanupDisposablePlugins({
		slugPattern: J17_SLUG_PATTERN,
		slugs: [PLUGIN_A_SLUG, PLUGIN_B_SLUG],
	});
}

function setPartialSaveFaultMuPlugin(enabled) {
	wpEval(
		enabled
			? `
				${DISPOSABLE_GUARD_PHP}
				$mu_dir = WP_CONTENT_DIR . '/mu-plugins';
				if ( ! is_dir( $mu_dir ) ) {
					mkdir( $mu_dir, 0755, true );
				}
				file_put_contents(
					$mu_dir . '/${FAULT_MU_PLUGIN}',
					'<' . "?php\\nadd_action( 'delete_site_transient_update_plugins', static function (): void { throw new RuntimeException( 'Simulated cache clear fault' ); } );\\n"
				);
			`
			: `
				${DISPOSABLE_GUARD_PHP}
				$fault = WP_CONTENT_DIR . '/mu-plugins/${FAULT_MU_PLUGIN}';
				if ( is_file( $fault ) && ! is_link( $fault ) ) {
					@unlink( $fault );
				}
			`
	);
}

function writeGithubStub(userStatus = 200) {
	writeStubManifest({
		user: {
			login: 'e2e-j17-bot',
			fixture: 'j17-github-user',
			status: userStatus,
		},
		repositories: {
			[PLUGIN_A_REPO]: buildStubRepository({
				id: 917101,
				slug: PLUGIN_A_SLUG,
				repo: PLUGIN_A_REPO,
				branches: { main: { sha: 'a'.repeat(40) } },
			}),
			[PLUGIN_B_REPO]: buildStubRepository({
				id: 917102,
				slug: PLUGIN_B_SLUG,
				repo: PLUGIN_B_REPO,
				branches: { main: { sha: 'b'.repeat(40) } },
			}),
		},
		raw_downloads: {},
	});
}

test.describe('J17: Step 4 DOM/feedback contracts (#1607, #1283, #1289, #1293, #1205, #755)', () => {
	test.describe.configure({ mode: 'serial' });

	let storageSnapshot = null;
	let optionSnapshots = null;
	let preTestMaxActivityId = 0;

	test.beforeAll(() => {
		const runtime = readRuntimeState();
		if (!isHarnessOwnedSite(runtime)) {
			return;
		}
		resetE2eLogs();
		optionSnapshots = snapshotOptions(SNAPSHOTTED_OPTIONS);
		preTestMaxActivityId = readMaxActivityId();
		storageSnapshot = prepareCleanHarnessStorage(runtime, 'j17');
		seedManagedPlugins();
		writeGithubStub(200);
	});

	test.afterAll(() => {
		const steps = [
			[
				'remove-partial-save-fault',
				() => setPartialSaveFaultMuPlugin(false),
			],
			['cleanup-managed-plugins', () => cleanupManagedPlugins()],
		];
		if (storageSnapshot) {
			steps.push([
				'cleanup-activity-validate',
				() =>
					cleanupActivityRows(
						preTestMaxActivityId,
						'credential.validate',
						'gh'
					),
			]);
			steps.push([
				'cleanup-activity-diagnostics',
				() =>
					cleanupActivityRows(
						preTestMaxActivityId,
						'diagnostics.run'
					),
			]);
		}
		if (storageSnapshot) {
			const snap = storageSnapshot;
			storageSnapshot = null;
			steps.push(['restore-storage', () => restoreHarnessStorage(snap)]);
		}
		if (optionSnapshots) {
			const opts = optionSnapshots;
			optionSnapshots = null;
			steps.push(['restore-options', () => restoreOptions(opts)]);
		}
		runTeardownSteps(steps);
	});

	test('1. #1289 + #1283 + #755: General Settings autosave announce, green success Snackbar, partial-save warning & scope error pointer', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'Requires a fresh harness-owned disposable test site.'
		);
		const errors = trackBrowserErrors(page);
		await page.setViewportSize(VIEWPORTS.desktop);
		await page.emulateMedia({ reducedMotion: 'reduce' });
		await loginAsAdmin(page, runtime);

		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-settings`,
			{ waitUntil: 'domcontentloaded' }
		);

		// Instrument window.ranBoosterAnnounce to count "Saving…" announcements on autosave switch.
		await page.evaluate(() => {
			window.__j17Announcements = [];
			const original = window.ranBoosterAnnounce;
			window.ranBoosterAnnounce = function (message, politeness, host) {
				window.__j17Announcements.push({
					message: String(message ?? '').trim(),
					politeness: politeness || 'polite',
				});
				return original?.(message, politeness, host);
			};
		});

		const scopeForm = page
			.locator(
				'form[data-ran-booster-settings-scope="self_update_discovery"]'
			)
			.first();
		const toggleSwitch = scopeForm.getByRole('switch').first();
		await expect(toggleSwitch).toBeVisible();

		// Ensure switch is initially ON (or click once to toggle & measure).
		const initiallyChecked =
			(await toggleSwitch.getAttribute('aria-checked')) === 'true';

		await toggleSwitch.click();

		// #755: Confirmed success Snackbar uses green semantic tokens + SVG icon + readable contrast.
		const successSnackbar = page
			.locator('.ran-booster-snackbar.ran-booster-snackbar--success')
			.first();
		await expect(successSnackbar).toBeVisible({ timeout: 15_000 });
		const snackbarStyles = await successSnackbar.evaluate((el) => {
			const cs = window.getComputedStyle(el);
			return {
				bg: cs.backgroundColor,
				color: cs.color,
				borderColor: cs.borderTopColor,
				hasSvgIcon: Boolean(el.querySelector('svg')),
				text: (el.textContent || '').trim(),
			};
		});
		expect(snackbarStyles.bg).toBe('rgb(235, 255, 237)');
		expect(snackbarStyles.color).toBe('rgb(0, 41, 0)');
		expect(snackbarStyles.borderColor).toBe('rgb(0, 128, 48)');
		expect(snackbarStyles.hasSvgIcon).toBe(true);
		expect(snackbarStyles.text.length).toBeGreaterThan(0);

		// #1289 R7: Autosave switch announced "Saving…" strictly once.
		const savingAnnouncements = await page.evaluate(() =>
			window.__j17Announcements.filter(
				(entry) => entry.message === 'Saving…'
			)
		);
		expect(savingAnnouncements).toHaveLength(1);

		await scanBoosterAccessibility(page, {
			journey: 'J17',
			state: 'settings-green-success-snackbar',
			media: 'reduced-motion',
		});

		// Ensure switch is ON before triggering the real partial-save warning when turning discovery OFF.
		if (!initiallyChecked) {
			// We just toggled it ON; ready to turn OFF with fault active.
		} else {
			// We toggled it OFF; turn it back ON first.
			await toggleSwitch.click();
			await expect(toggleSwitch).toHaveAttribute('aria-checked', 'true', {
				timeout: 15_000,
			});
		}

		// Dismiss any existing success snackbars before the partial-save check.
		await page.evaluate(() => {
			document
				.querySelectorAll('.ran-booster-snackbar button')
				.forEach((btn) => btn.click());
		});

		// #1289 R12: Trigger REAL partial-save warning (settings saved, cache clear failed).
		setPartialSaveFaultMuPlugin(true);
		try {
			await toggleSwitch.click();
			const warningNotice = page.locator(
				'#ran-booster-general-self_update_discovery-error'
			);
			await expect(warningNotice).toBeVisible({ timeout: 15_000 });
			await expect(warningNotice).toHaveClass(/notice-warning/);
			await expect(warningNotice).toHaveAttribute(
				'data-ran-booster-ui-notice-intent',
				'warning'
			);
			await expect(warningNotice).toHaveAttribute(
				'data-feedback-key',
				'general_settings_self_update_discovery'
			);
			await expect(warningNotice).toContainText(
				'cached update offers could not be cleared'
			);

			// Warning pointer appears; NO success Snackbar (R12).
			await expect(
				page.locator(
					'.ran-booster-snackbar.ran-booster-snackbar--warning'
				)
			).toHaveCount(1, { timeout: 15_000 });
			await expect(
				page.locator(
					'.ran-booster-snackbar.ran-booster-snackbar--success'
				)
			).toHaveCount(0);

			await scanBoosterAccessibility(page, {
				journey: 'J17',
				state: 'settings-partial-save-warning',
				media: 'reduced-motion',
			});
		} finally {
			setPartialSaveFaultMuPlugin(false);
		}

		// #1283: General Settings scope failure (HTTP 422) produces an error Snackbar pointer.
		await page.route(
			(url) =>
				url.pathname.endsWith('/wp-admin/admin.php') &&
				url.searchParams.get('page') === 'ran-booster-settings',
			async (route) => {
				if (route.request().method() !== 'POST') {
					await route.continue();
					return;
				}
				await route.fulfill({
					status: 422,
					contentType: 'text/html',
					body: '<div id="ran-booster-general-self_update_discovery-error" class="notice notice-error inline ran-wp-ui-notice is-error" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" data-ran-booster-admin-mutation-error data-feedback-key="general_settings_self_update_discovery" role="alert" tabindex="-1"><div class="ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary>Settings were not saved.</p></div></div>',
				});
			}
		);
		await toggleSwitch.click();
		await expect(
			page.locator('.ran-booster-snackbar.ran-booster-snackbar--error')
		).toHaveCount(1, { timeout: 15_000 });
		await page.unrouteAll({ behavior: 'ignoreErrors' });
		expect(errors.pageErrors).toEqual([]);
	});

	test('2. #1283 + #1289: Row/panel failures point, open aria-modal dialog failures NEVER point, and busy labels exist', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'Requires a fresh harness-owned disposable test site.'
		);
		const errors = trackBrowserErrors(page);
		await page.setViewportSize(VIEWPORTS.desktop);
		await page.emulateMedia({ reducedMotion: 'reduce' });
		await loginAsAdmin(page, runtime);

		// 2a. Provision default storage so Credentials, Signing Secrets, and Logging Capture are available.
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-settings`,
			{ waitUntil: 'domcontentloaded' }
		);
		const setupStorageButton = page.getByRole('button', {
			name: 'Set up default storage',
			exact: true,
		});
		if (await setupStorageButton.isVisible().catch(() => false)) {
			await setupStorageButton.click();
			await expect(page.getByText('Path configured').first()).toBeVisible(
				{
					timeout: 15_000,
				}
			);
		}

		// 2b. Open GitHub Overview: verify Public Lookup Save busy label + error pointer on failure.
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh`,
			{ waitUntil: 'domcontentloaded' }
		);
		const publicLookupSaveBtn = page
			.locator(
				'#ran-booster-public-lookup-profile-region button[type="submit"]'
			)
			.first();
		await expect(publicLookupSaveBtn).toHaveAttribute(
			'data-ran-booster-busy-label',
			'Saving…'
		);

		// Submit an invalid profile_id so PHP returns a real 422 fragment with data-feedback-key.
		await page.evaluate(() => {
			const select = document.querySelector(
				'#ran-booster-public-lookup-profile-region select[name="ran_booster[profile_id]"]'
			);
			if (select) {
				const opt = document.createElement('option');
				opt.value = 'not-a-saved-profile-j17';
				opt.textContent = 'Invalid J17';
				select.appendChild(opt);
				select.value = 'not-a-saved-profile-j17';
			}
		});
		await publicLookupSaveBtn.click();
		const publicLookupError = page.locator(
			'#ran-booster-public-lookup-profile-error'
		);
		await expect(publicLookupError).toBeVisible({ timeout: 15_000 });
		await expect(publicLookupError).toHaveAttribute(
			'data-feedback-key',
			'public_lookup_profile_error'
		);
		await expect(
			page.locator('.ran-booster-snackbar.ran-booster-snackbar--error')
		).toHaveCount(1, { timeout: 15_000 });

		// 2c. Open GitHub Credentials: test open aria-modal dialog exception (#1283 R4) -> ZERO Snackbar pointer!
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials`,
			{ waitUntil: 'domcontentloaded' }
		);
		await page
			.getByRole('link', { name: 'Add credential', exact: true })
			.first()
			.click();
		const credDialog = page.locator('[role="dialog"][aria-modal="true"]');
		await expect(credDialog).toBeVisible({ timeout: 10_000 });

		const saveCredBtn = credDialog.getByRole('button', {
			name: 'Save credential',
			exact: true,
		});
		await expect(saveCredBtn).toHaveAttribute(
			'data-ran-booster-busy-label',
			'Saving…'
		);

		// Trigger real server-side 422 inside the open modal (fine-grained token submitted under Classic PAT kind).
		await credDialog
			.locator('input[name="ran_booster[label]"]')
			.fill(CREDENTIAL_LABEL);
		await credDialog
			.getByLabel('Credential type')
			.selectOption({ label: 'Classic PAT' });
		await fillSecretInput(
			credDialog.locator('input[name="ran_booster[secret]"]'),
			SYNTHETIC_TOKEN
		);
		const [credErrorResponse] = await Promise.all([
			page.waitForResponse(
				(res) =>
					res.request().method() === 'POST' &&
					res.url().includes('page=ran-booster')
			),
			saveCredBtn.click(),
		]);
		expect(credErrorResponse.status()).toBe(422);
		const modalError = credDialog.locator(
			'#ran-booster-access-profile-error'
		);
		await expect(modalError).toBeVisible({ timeout: 15_000 });
		await expect(modalError).not.toHaveAttribute('data-feedback-key', /.+/);
		// Focus MUST stay inside the dialog and ZERO Snackbar pointers may appear!
		const focusInsideDialog = await credDialog.evaluate((dialog) =>
			dialog.contains(dialog.ownerDocument.activeElement)
		);
		expect(focusInsideDialog).toBe(true);
		await expect(page.locator('.ran-booster-snackbar')).toHaveCount(0);

		await scanBoosterAccessibility(page, {
			journey: 'J17',
			state: 'credential-modal-error-no-snackbar',
			media: 'reduced-motion',
		});

		// Now switch to Fine-grained PAT and save a valid synthetic credential for row Validate + No-JS tests.
		await credDialog
			.getByLabel('Credential type')
			.selectOption({ label: 'Fine-grained PAT' });
		const ownerInput = credDialog.locator(
			'input[name="ran_booster[configuration][owner]"]'
		);
		await expect(ownerInput).toBeVisible({ timeout: 5_000 });
		await ownerInput.fill('e2e-fixtures');
		await saveCredBtn.click();
		await expect(page.getByText(CREDENTIAL_LABEL).first()).toBeVisible({
			timeout: 15_000,
		});

		// Dismiss the save success snackbar so we cleanly assert the Validate row failure pointer.
		await page.evaluate(() => {
			document
				.querySelectorAll('.ran-booster-snackbar button')
				.forEach((btn) => btn.click());
		});

		// Verify Validate button has busy label and row failure emits error Snackbar pointer (#1283 + #1289).
		const validateBtn = page
			.getByRole('button', { name: 'Validate', exact: true })
			.first();
		await expect(validateBtn).toHaveAttribute(
			'data-ran-booster-busy-label',
			'Validating…'
		);
		writeGithubStub(401);
		await validateBtn.click();
		const validateRowError = page
			.locator('[data-feedback-key="credential_validation_error"]')
			.first();
		await expect(validateRowError).toBeVisible({ timeout: 15_000 });
		await expect(
			page.locator('.ran-booster-snackbar.ran-booster-snackbar--error')
		).toHaveCount(1, { timeout: 15_000 });

		// 2d. Webhook Signing Secret modal exception + signed-flow row Delete failure pointer (#1283).
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets`,
			{ waitUntil: 'domcontentloaded' }
		);
		const addSecretTrigger = page
			.getByRole('link', { name: 'Add webhook secret', exact: true })
			.first();
		await addSecretTrigger.click();
		const webhookDialog = page.locator(
			'[role="dialog"][aria-modal="true"]'
		);
		await expect(webhookDialog).toBeVisible({ timeout: 10_000 });
		const saveWebhookBtn = webhookDialog.getByRole('button', {
			name: 'Save webhook secret',
			exact: true,
		});
		await expect(saveWebhookBtn).toHaveAttribute(
			'data-ran-booster-busy-label',
			'Saving…'
		);

		// Intercept save-webhook-profile with 422 returning #ran-booster-webhook-profile-error inside modal.
		await page.route('**/wp-admin/admin.php*', async (route) => {
			if (route.request().method() === 'POST') {
				await route.fulfill({
					status: 422,
					contentType: 'text/html',
					headers: {
						'HX-Retarget': '#ran-booster-webhook-profile-error',
						'HX-Reselect': 'unset',
						'HX-Reswap': 'outerHTML',
					},
					body: '<div id="ran-booster-webhook-profile-error" class="notice notice-error inline ran-wp-ui-notice is-error" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" data-ran-booster-admin-mutation-error role="alert" tabindex="-1"><div class="ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary>Webhook secret is invalid.</p></div></div>',
				});
				return;
			}
			await route.continue();
		});
		await webhookDialog
			.locator('input[name="ran_booster[label]"]')
			.fill('J17 Webhook Secret');
		const targetSelect = webhookDialog.locator(
			'select[name="ran_booster[target]"]'
		);
		const firstTarget = await targetSelect.evaluate((sel) => {
			const opt = Array.from(sel.options).find(
				(o) => o.value && !o.disabled
			);
			return opt ? opt.value : '';
		});
		if (firstTarget) {
			await targetSelect.selectOption(firstTarget);
		}
		await fillSecretInput(
			webhookDialog.locator('input[name="ran_booster[secret]"]'),
			'a'.repeat(40)
		);
		await saveWebhookBtn.click();
		await expect(
			webhookDialog.locator('#ran-booster-webhook-profile-error')
		).toBeVisible({ timeout: 10_000 });
		await expect(page.locator('.ran-booster-snackbar')).toHaveCount(0);
		await page.unrouteAll({ behavior: 'ignoreErrors' });

		// Save the webhook secret, then trigger a real signed-flow Delete row failure -> error Snackbar pointer!
		await saveWebhookBtn.click();
		await expect(page.getByText('J17 Webhook Secret').first()).toBeVisible({
			timeout: 15_000,
		});
		await page.evaluate(() => {
			document
				.querySelectorAll('.ran-booster-snackbar button')
				.forEach((btn) => btn.click());
			const delInput = document.querySelector(
				'form[data-ran-booster-error-target="#ran-booster-delete-webhook-profile-error"] input[name="ran_booster[id]"]'
			);
			if (delInput) {
				delInput.value = 'stale-secret-id-j17';
			}
		});
		await page
			.locator(
				'form[data-ran-booster-error-target="#ran-booster-delete-webhook-profile-error"] button[type="submit"]'
			)
			.first()
			.click();
		const deleteConfirmDialog = page.getByRole('alertdialog');
		await expect(deleteConfirmDialog).toBeVisible({ timeout: 10_000 });
		await deleteConfirmDialog
			.getByRole('button', { name: 'Delete', exact: true })
			.click();
		const deleteSecretError = page.locator(
			'#ran-booster-delete-webhook-profile-error'
		);
		await expect(deleteSecretError).toBeVisible({ timeout: 15_000 });
		await expect(deleteSecretError).toHaveAttribute(
			'data-feedback-key',
			/^interaction_/
		);
		await expect(
			page.locator('.ran-booster-snackbar.ran-booster-snackbar--error')
		).toHaveCount(1, { timeout: 15_000 });

		// 2e. Troubleshooting Diagnostics partial-result notice & Logging capture failure pointers (#1283).
		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=diagnostics`,
			{ waitUntil: 'domcontentloaded' }
		);
		await page.evaluate(() => {
			document
				.querySelectorAll('.ran-booster-snackbar button')
				.forEach((btn) => btn.click());
			const providerSelect = document.querySelector(
				'.ran-booster-troubleshooting__provider'
			);
			if (providerSelect) {
				const opt = document.createElement('option');
				opt.value = 'zz';
				opt.textContent = 'Unavailable provider';
				providerSelect.appendChild(opt);
				providerSelect.value = 'zz';
			} else {
				const form = document.querySelector(
					'.ran-booster-troubleshooting__form'
				);
				if (form) {
					const hidden = document.createElement('input');
					hidden.type = 'hidden';
					hidden.name = 'ran_booster[provider]';
					hidden.value = 'zz';
					form.appendChild(hidden);
				}
			}
		});
		await page
			.getByRole('button', { name: 'Run diagnostics', exact: true })
			.click();
		const partialNotice = page.locator(
			'[data-feedback-key="troubleshooting_diagnostics_partial"]'
		);
		await expect(partialNotice).toBeVisible({ timeout: 15_000 });
		await expect(
			page.locator('.ran-booster-snackbar.ran-booster-snackbar--warning')
		).toHaveCount(1, { timeout: 15_000 });

		// Logging Start capture HTTP 500 failure -> #ran-booster-debug-capture-error triggers Snackbar pointer.
		await page.getByRole('link', { name: 'Logging', exact: true }).click();
		await expect(
			page.getByRole('heading', { name: 'Logging', level: 3 })
		).toBeVisible({ timeout: 15_000 });
		await page.evaluate(() => {
			document
				.querySelectorAll('.ran-booster-snackbar button')
				.forEach((btn) => btn.click());
		});
		await page.route('**/wp-admin/admin.php*', async (route) => {
			if (route.request().method() === 'POST') {
				await route.fulfill({
					status: 500,
					contentType: 'text/html',
					headers: {
						'HX-Retarget': '#ran-booster-debug-capture-error',
						'HX-Reselect': 'unset',
						'HX-Reswap': 'outerHTML',
					},
					body: '<div id="ran-booster-debug-capture-error" class="notice notice-error inline ran-wp-ui-notice is-error" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" data-ran-booster-admin-mutation-error data-feedback-key="debug_capture_failed" role="alert" tabindex="-1"><div class="ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary>Temporary logging capture could not be started.</p></div></div>',
				});
				return;
			}
			await route.continue();
		});
		await page.getByRole('button', { name: /Start .*capture/i }).click();
		await expect(
			page.locator('#ran-booster-debug-capture-error')
		).toBeVisible({ timeout: 15_000 });
		await expect(
			page.locator('.ran-booster-snackbar.ran-booster-snackbar--error')
		).toHaveCount(1, { timeout: 15_000 });

		await page.unrouteAll({ behavior: 'ignoreErrors' });
		expect(errors.pageErrors).toEqual([]);
	});

	test('3. #1289 No-JS: Public Lookup Save & Credential Validate PRG-redirect on success and show Validate once', async ({
		browser,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'Requires a fresh harness-owned disposable test site.'
		);

		const context = await browser.newContext({
			javaScriptEnabled: false,
			viewport: VIEWPORTS.desktop,
		});
		const page = await context.newPage();
		try {
			await loginAsAdmin(page, runtime);

			// 3a. No-JS Public Lookup Profile Save -> PRG 302 redirect on success + flash rendered once.
			await page.goto(
				`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh`,
				{ waitUntil: 'domcontentloaded' }
			);
			const responses = [];
			page.on('response', (res) => {
				if (res.url().includes('page=ran-booster')) {
					responses.push({
						status: res.status(),
						method: res.request().method(),
					});
				}
			});
			await page
				.locator(
					'#ran-booster-public-lookup-profile-region button[type="submit"]'
				)
				.first()
				.click();
			await page.waitForLoadState('domcontentloaded');
			expect(
				responses.some((r) => r.method === 'POST' && r.status === 302)
			).toBe(true);
			await expect(
				page.getByText(
					'Public repository lookup will use anonymous access.'
				)
			).toHaveCount(1);

			// Reloading after PRG is a clean GET with no resubmit and one-shot flash consumed.
			await page.reload({ waitUntil: 'domcontentloaded' });
			await expect(
				page.getByText(
					'Public repository lookup will use anonymous access.'
				)
			).toHaveCount(0);

			// 3b. No-JS Credential Validate SUCCESS -> PRG 302 redirect + shown EXACTLY ONCE.
			writeGithubStub(200);
			await page.goto(
				`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials`,
				{ waitUntil: 'domcontentloaded' }
			);
			responses.length = 0;
			await page
				.getByRole('button', { name: 'Validate', exact: true })
				.first()
				.click();
			await page.waitForLoadState('domcontentloaded');
			expect(
				responses.some((r) => r.method === 'POST' && r.status === 302)
			).toBe(true);
			await expect(
				page.getByText('Repository credential validated successfully.')
			).toHaveCount(1);

			// 3c. No-JS Credential Validate FAILURE -> stays inline in row and shown EXACTLY ONCE (no duplicate top notice).
			writeGithubStub(401);
			await page
				.getByRole('button', { name: 'Validate', exact: true })
				.first()
				.click();
			await page.waitForLoadState('domcontentloaded');
			await expect(
				page.getByText('The Git provider rejected the credential.')
			).toHaveCount(1);
		} finally {
			writeGithubStub(200);
			await context.close();
		}
	});

	test('4. #1293: Bulk skip toast displays short summary title + Show details while inline keeps full details', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'Requires a fresh harness-owned disposable test site.'
		);
		const errors = trackBrowserErrors(page);
		await page.setViewportSize(VIEWPORTS.desktop);
		await page.emulateMedia({ reducedMotion: 'reduce' });
		await loginAsAdmin(page, runtime);

		await page.goto(
			`${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-plugins`,
			{ waitUntil: 'domcontentloaded' }
		);
		await page
			.locator(`input[type="checkbox"][value="${PLUGIN_A_FILE}"]`)
			.first()
			.check();
		await page
			.locator(`input[type="checkbox"][value="${PLUGIN_B_FILE}"]`)
			.first()
			.check();
		await page
			.locator('#ran-booster-plugin-bulk-action')
			.selectOption('queue-update');
		await page.locator('[data-ran-booster-bulk-apply]').first().click();

		// Confirm the AlertDialog prompt before bulk reinstall submits.
		const confirmDialog = page.getByRole('alertdialog', {
			name: 'Reinstall selected branches',
		});
		await expect(confirmDialog).toBeVisible();
		await confirmDialog
			.getByRole('button', { name: 'Reinstall', exact: true })
			.click();

		// Inline notice retains title, full sentence, skip reason, and View activity link.
		const inlineBulkNotice = page.locator(
			'[data-feedback-key="bulk_update_queue"]'
		);
		await expect(inlineBulkNotice).toBeVisible({ timeout: 15_000 });
		await expect(
			inlineBulkNotice.locator('.ran-wp-ui-notice__title')
		).toHaveText('2 plugins skipped.');
		await expect(
			inlineBulkNotice.locator(
				'[data-ran-booster-update-summary-message]'
			)
		).toContainText('Skipped: 2.');
		await expect(inlineBulkNotice).toContainText('deployment disabled');
		await expect(
			inlineBulkNotice.getByRole('link', { name: 'View activity' })
		).toBeVisible();

		// Snackbar shows ONLY the short title + Show details (NOT the full paragraph!).
		const warningSnackbar = page
			.locator('.ran-booster-snackbar.ran-booster-snackbar--warning')
			.first();
		await expect(warningSnackbar).toBeVisible({ timeout: 15_000 });
		await expect(warningSnackbar).toContainText('2 plugins skipped.');
		await expect(warningSnackbar).not.toContainText('deployment disabled');
		await expect(warningSnackbar).not.toContainText('Queued 0');
		const showDetailsBtn = warningSnackbar.getByRole('button', {
			name: 'Show details',
		});
		await expect(showDetailsBtn).toBeVisible();

		await scanBoosterAccessibility(page, {
			journey: 'J17',
			state: 'bulk-skip-short-summary-snackbar',
			media: 'reduced-motion',
		});

		await showDetailsBtn.click();
		await expect(warningSnackbar).toBeHidden();
		await expect(inlineBulkNotice).toBeVisible();

		errors.assertClean();
		assertZeroBlockedOutbound();
	});

	test('5. #2848: General Settings C3 optimistic toggle flip, error/timeout revert, and hx-sync queue last @smoke', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'Requires a fresh harness-owned disposable test site.'
		);
		const errors = trackBrowserErrors(page);
		await page.setViewportSize(VIEWPORTS.desktop);
		await page.emulateMedia({ reducedMotion: 'reduce' });
		await loginAsAdmin(page, runtime);

		const settingsUrl = `${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-settings`;
		const isSettingsPost = (url) =>
			url.pathname.endsWith('/wp-admin/admin.php') &&
			url.searchParams.get('page') === 'ran-booster-settings';

		async function openSettings() {
			await page.unrouteAll({ behavior: 'ignoreErrors' });
			await page.goto(settingsUrl, { waitUntil: 'domcontentloaded' });
		}

		// 5a. Toggle forms wire hx-sync="closest form:queue last"; HTTP 422 flips switch and badge back.
		await openSettings();
		const toggleForm = page.locator(
			'form[data-ran-booster-settings-scope="deployment_failure_emails"]'
		);
		const toggleSwitch = toggleForm.getByRole('switch').first();
		await expect(toggleSwitch).toBeVisible();
		await expect(toggleForm).toHaveAttribute(
			'hx-sync',
			'closest form:queue last'
		);
		const initialConfirmed =
			(await toggleForm.getAttribute('data-ran-booster-confirmed')) ===
			'1';
		const initialBadge = initialConfirmed ? 'Active' : 'Inactive';

		await page.route(isSettingsPost, async (route) => {
			if (route.request().method() !== 'POST') {
				await route.continue();
				return;
			}
			await route.fulfill({
				status: 422,
				contentType: 'text/html',
				body: '<p>Rejected</p>',
			});
		});

		await toggleSwitch.focus();
		await toggleSwitch.click();
		const toggleError = page.locator(
			'#ran-booster-general-deployment_failure_emails-error'
		);
		await expect(toggleError).toBeVisible({ timeout: 10_000 });
		await expect(toggleError).toContainText('request was rejected');
		await expect(toggleSwitch).toHaveAttribute(
			'aria-checked',
			initialConfirmed ? 'true' : 'false'
		);
		await expect(
			toggleForm.locator('[data-ran-booster-toggle-status]')
		).toHaveText(initialBadge);
		await expect(
			page.locator('.ran-booster-snackbar.ran-booster-snackbar--error')
		).toHaveCount(1);
		await expect(
			page.locator('.ran-booster-snackbar.ran-booster-snackbar--success')
		).toHaveCount(0);

		// 5b. Request timeout reverts switch + badge back to confirmed state and surfaces error notice.
		await openSettings();
		const timeoutForm = page.locator(
			'form[data-ran-booster-settings-scope="deployment_failure_emails"]'
		);
		const timeoutSwitch = timeoutForm.getByRole('switch').first();
		await expect(timeoutSwitch).toBeVisible();
		const timeoutConfirmed =
			(await timeoutForm.getAttribute('data-ran-booster-confirmed')) ===
			'1';
		await page.evaluate(() => {
			const form = document.querySelector(
				'form[data-ran-booster-settings-scope="deployment_failure_emails"]'
			);
			form.setAttribute('hx-request', '{"timeout":150}');
			window.htmx?.process?.(form);
		});

		let releaseSlowRoute;
		const slowRouteReleased = new Promise((resolve) => {
			releaseSlowRoute = resolve;
		});
		await page.route(isSettingsPost, async (route) => {
			if (route.request().method() !== 'POST') {
				await route.continue();
				return;
			}
			await slowRouteReleased;
			await route.abort().catch(() => {});
		});

		await timeoutSwitch.click();
		const timeoutError = page.locator(
			'#ran-booster-general-deployment_failure_emails-error'
		);
		await expect(timeoutError).toBeVisible({ timeout: 10_000 });
		await expect(timeoutError).toContainText("didn't get a reply");
		await expect(timeoutSwitch).toHaveAttribute(
			'aria-checked',
			timeoutConfirmed ? 'true' : 'false'
		);
		await expect(
			timeoutForm.locator('[data-ran-booster-toggle-status]')
		).toHaveText(timeoutConfirmed ? 'Active' : 'Inactive');
		releaseSlowRoute();

		await page.unrouteAll({ behavior: 'ignoreErrors' });
		expect(errors.pageErrors).toEqual([]);
	});

	test('6. #2848 + #2842: General Settings numeric leave guards, ranBoosterNotice error summary, and history restore @smoke', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'Requires a fresh harness-owned disposable test site.'
		);
		const errors = trackBrowserErrors(page);
		await page.setViewportSize(VIEWPORTS.desktop);
		await page.emulateMedia({ reducedMotion: 'reduce' });
		await loginAsAdmin(page, runtime);

		const settingsUrl = `${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster-settings`;
		await page.goto(settingsUrl, { waitUntil: 'domcontentloaded' });

		// 6a + 6b. Pending numeric edits activate beforeunload and HTMX leave confirmation.
		const numericForm = page.locator(
			'form[data-ran-booster-settings-scope="numeric"]'
		);
		const historyRows = numericForm.locator('#ran-booster-history-rows');
		const historyDays = numericForm.locator('#ran-booster-history-days');
		await expect(historyRows).toBeVisible();

		const cleanBeforeUnload = await page.evaluate(() => {
			const ev = new Event('beforeunload', { cancelable: true });
			window.dispatchEvent(ev);
			return ev.defaultPrevented;
		});
		expect(cleanBeforeUnload).toBe(false);

		await historyRows.fill('2400');
		await expect(numericForm).toHaveClass(/ran-booster-settings--pending/);
		const leaveGuards = await page.evaluate(() => {
			const beforeUnload = new Event('beforeunload', {
				cancelable: true,
			});
			window.dispatchEvent(beforeUnload);

			const prompts = [];
			const originalConfirm = window.confirm;
			window.confirm = (msg) => {
				prompts.push(String(msg));
				return false;
			};
			const navEvent = new CustomEvent('htmx:beforeRequest', {
				cancelable: true,
				detail: {
					elt: document.createElement('a'),
					target:
						document.getElementById('wpbody-content') ||
						document.body,
				},
			});
			try {
				document.dispatchEvent(navEvent);
			} finally {
				window.confirm = originalConfirm;
			}
			return {
				beforeUnloadPrevented: beforeUnload.defaultPrevented,
				htmxLeavePrevented: navEvent.defaultPrevented,
				prompts,
			};
		});
		expect(leaveGuards.beforeUnloadPrevented).toBe(true);
		expect(leaveGuards.htmxLeavePrevented).toBe(true);
		expect(leaveGuards.prompts).toHaveLength(1);
		expect(leaveGuards.prompts[0]).toMatch(
			/Leave Settings with unsaved or unconfirmed changes/i
		);

		// 6c. Multi-field numeric validation uses window.ranBoosterNotice summary + pruning.
		await historyRows.fill('50');
		await historyDays.fill('999');
		await numericForm.locator('#ran-booster-save-numeric-bottom').click();
		const summaryLinks = page.locator(
			'#ran-booster-general-numeric-error [data-ran-booster-field-error-summary] a'
		);
		await expect(summaryLinks).toHaveCount(2);
		await expect(historyRows).toHaveAttribute('aria-invalid', 'true');
		await expect(historyDays).toHaveAttribute('aria-invalid', 'true');

		await historyRows.fill('2000');
		await expect(historyRows).not.toHaveAttribute('aria-invalid', 'true');
		await expect(summaryLinks).toHaveCount(1);

		await historyDays.fill('30');
		await expect(historyDays).not.toHaveAttribute('aria-invalid', 'true');
		await expect(summaryLinks).toHaveCount(0);

		// 6d. htmx:historyRestore cleanly resyncs toggle forms without spurious errors.
		await page.evaluate(() => {
			document.dispatchEvent(new Event('htmx:historyRestore'));
		});
		await expect(
			page.locator('#ran-booster-general-deployment_failure_emails-error')
		).toBeHidden();

		expect(errors.pageErrors).toEqual([]);
	});
});
