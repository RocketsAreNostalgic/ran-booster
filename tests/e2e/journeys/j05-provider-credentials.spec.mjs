/**
 * Golden Journey J05: Provider Credentials & First-Run Secure Storage (#1046, #1994).
 *
 * Strictly gated to a fresh harness-owned self-bootstrapped site with zero
 * pre-existing credential storage/keys.
 *
 * Verifies:
 * - Full-suite lifecycle: human click-path navigation (WP admin sidebar ->
 *   Booster -> GitHub), first-run Secure Storage provisioning on first save
 *   (outside ABSPATH, 0600/0700 POSIX modes, zero plaintext tokens), `@wordpress/ui`
 *   Dialog validation errors (`aria-invalid`, focus, `aria-describedby`), inline
 *   HTMX `Validate`, edit/rotate persistence across reload, `@wordpress/ui`
 *   AlertDialog delete confirmation (#1296 revocation note), Axe WCAG 2.2 AA
 *   (`forcedColors: 'active'`), and mobile/desktop overflow.
 * - PR smoke (`@smoke`): install-return Add/Replace credential redirects
 *   preserving Repository access, `connect`/`relink` allowlisting (dropping path
 *   traversal), and real updater-lock refusal landing UI + Release flow.
 * - PR no-JS smoke (`@nojs-smoke @nojs`): native credential & webhook form
 *   validation draft preservation without secret echo, native PRG delete confirm
 *   step, and native updater-lock refusal + Release flow.
 */

import crypto from 'node:crypto';
import { expect, test } from '@playwright/test';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import {
	assertHeadingHierarchy,
	assertNoHorizontalOverflow,
	assertShellComputedParity,
	assertStableSwap,
	VIEWPORTS,
} from '../helpers/geometry.mjs';
import {
	assertSecretInputEmpty,
	cleanupActivityRows,
	fillSecretInput,
	prepareCleanHarnessStorage,
	readMaxActivityId,
	restoreHarnessStorage,
	restoreOptions,
	runTeardownSteps,
	snapshotOptions,
	waitForPaintSettle,
} from '../helpers/harness-state.mjs';
import {
	cleanupOwnedPlugins,
	inspectEncryptedStorePosture,
	readMaxPackageId,
	seedOwnedPlugins,
	verifyStoredSecret,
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

const CREDENTIAL_LABEL_INITIAL = 'E2E J05 Synthetic Credential';
const CREDENTIAL_LABEL_ROTATED = 'E2E J05 Rotated Credential';
const CREDENTIAL_OWNER = 'e2e-fixtures';
const SYNTHETIC_TOKEN_INITIAL = `${'github_pat_'}${'e2e1'.repeat(10)}`;
const SYNTHETIC_TOKEN_ROTATED = `${'github_pat_'}${'e2e2'.repeat(10)}`;
const SYNTHETIC_422_CANARY = `${'github_pat_'}${'422c'.repeat(10)}`;

const SNAPSHOTTED_OPTIONS = [
	'ran_booster_credential_expiry_observations',
	'ran_booster_public_repository_lookup_profiles',
	'ran_booster_repository_branch_check_evidence',
	'ran_e2e_webhook_public_origin',
	'auto_updater.lock',
	'ran_booster_updater_lock_owner',
];

function verifyStoredCredentialSecret(profileId, expectedToken, previousToken) {
	return verifyStoredSecret(
		'credential',
		profileId,
		expectedToken,
		previousToken
	);
}

test.describe('J05: Provider Credentials & First-Run Secure Storage', () => {
	let storageSnapshot = null;
	let optionSnapshots = null;
	let preTestMaxActivityId = 0;
	let didArmCleanup = false;
	let seededPluginCleanup = null;

	test.beforeEach(() => {
		storageSnapshot = null;
		optionSnapshots = null;
		preTestMaxActivityId = 0;
		didArmCleanup = false;
		seededPluginCleanup = null;
	});

	function setupJ05Harness(prefix, repositories = {}) {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J05 Secure Storage provisioning and credential CRUD requires a fresh harness-owned self-bootstrapped site; refusing to mutate credential storage on an existing site.'
		);

		resetE2eLogs();
		writeStubManifest({
			user: {
				login: 'e2e-bot',
				fixture: `${prefix}-github-user`,
				status: 200,
			},
			repositories,
			raw_downloads: {},
		});

		const priorOptions = snapshotOptions(SNAPSHOTTED_OPTIONS);
		const priorMaxActivityId = readMaxActivityId();
		const preparedStorage = prepareCleanHarnessStorage(runtime, prefix);
		preTestMaxActivityId = priorMaxActivityId;
		storageSnapshot = preparedStorage;
		optionSnapshots = priorOptions;
		didArmCleanup = true;
		return runtime;
	}

	test.afterEach(() => {
		const activityId = preTestMaxActivityId;
		const shouldCleanupActivity = didArmCleanup;
		const currentStorageSnapshot = storageSnapshot;
		const currentOptionSnapshots = optionSnapshots;
		const currentPluginCleanup = seededPluginCleanup;

		storageSnapshot = null;
		optionSnapshots = null;
		didArmCleanup = false;
		preTestMaxActivityId = 0;
		seededPluginCleanup = null;

		const steps = [];
		if (currentPluginCleanup) {
			steps.push(['owned-plugins-cleanup', currentPluginCleanup]);
		}
		if (shouldCleanupActivity) {
			steps.push([
				'activity-cleanup-validate',
				() =>
					cleanupActivityRows(
						activityId,
						'credential.validate',
						'gh'
					),
			]);
			steps.push([
				'activity-cleanup-delete',
				() =>
					cleanupActivityRows(activityId, 'credential.delete', 'gh'),
			]);
		}
		if (currentStorageSnapshot) {
			steps.push([
				'harness-storage-restore',
				() => restoreHarnessStorage(currentStorageSnapshot),
			]);
		}
		if (currentOptionSnapshots) {
			steps.push([
				'options-restore',
				() => restoreOptions(currentOptionSnapshots),
			]);
		}

		runTeardownSteps(steps);
	});

	test('provisions first-run Secure Storage on credential save, validates dialog errors, edits/rotates, and deletes via AlertDialog', async ({
		page,
	}) => {
		const runtime = setupJ05Harness('j05');

		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset();
		await page.setViewportSize(VIEWPORTS.desktop);

		// Enter Booster -> GitHub via WordPress admin sidebar and Booster nav.
		await loginAsAdmin(page);
		await navigateToBoosterSection(page, 'GitHub');

		await expect(
			page.getByRole('heading', { name: 'GitHub', level: 2 })
		).toBeVisible();
		await expect(
			page.getByRole('heading', { name: 'Repository access', level: 3 })
		).toBeVisible();
		await expect(
			page.locator('#ran-booster-provider-modal-host')
		).toHaveAttribute('hx-history', 'false');
		await assertNoHorizontalOverflow(page, 'J05 GitHub overview initial');
		await assertHeadingHierarchy(page, 'J05 GitHub overview initial');
		await assertShellComputedParity(page, 'J05 GitHub overview initial');
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		await scanBoosterAccessibility(page, {
			journey: 'J05',
			state: 'provider-overview-initial',
			media: 'default',
		});

		// Open the @wordpress/ui Dialog via Add credential.
		const addCredentialTrigger = page
			.getByRole('link', { name: 'Add credential', exact: true })
			.first();
		await expect(addCredentialTrigger).toBeVisible();
		await addCredentialTrigger.click();

		const credentialDialog = page.getByRole('dialog', {
			name: 'Add GitHub repository credential',
		});
		await expect(credentialDialog).toBeVisible();
		await expect(
			credentialDialog.getByText(
				'Booster will create encrypted storage for credentials and add one line to wp-config.php.'
			)
		).toBeVisible();
		await scanBoosterAccessibility(page, {
			journey: 'J05',
			state: 'credential-dialog-open',
			media: 'default',
		});
		await assertHeadingHierarchy(page, 'J05 credential dialog open');

		// Exercise blank-submit validation error path: focus + aria-invalid + aria-describedby.
		const labelInput = credentialDialog.getByLabel('Label (required)');
		const kindSelect = credentialDialog.getByLabel('Credential type');
		const expiryInput = credentialDialog.getByLabel(
			'Expiry / removal date'
		);
		const autoRemoveCheckbox = credentialDialog.getByLabel(
			'Automatically remove this saved credential after this date'
		);
		const secretInput = credentialDialog.getByLabel(
			'Personal access token'
		);
		const saveButton = credentialDialog.getByRole('button', {
			name: 'Save credential',
			exact: true,
		});

		// Verify #2885: expiry/automatic-removal help lives in an inline sibling Popover outside <label>.
		await expect(
			credentialDialog.locator('#ran-booster-expiry-removal-help')
		).toHaveCount(0);
		await expect(expiryInput).not.toHaveAttribute('aria-describedby');
		await expect(autoRemoveCheckbox).not.toHaveAttribute(
			'aria-describedby'
		);
		await expect(
			credentialDialog.getByLabel('Resource owner (required)')
		).not.toHaveAttribute('aria-describedby');
		const expiryPopoverTrigger = credentialDialog.getByRole('button', {
			name: 'About expiry and automatic removal',
			exact: true,
		});
		await expect(expiryPopoverTrigger).toBeVisible();
		await expect(autoRemoveCheckbox).not.toBeChecked();
		await expiryPopoverTrigger.click();
		const expiryPopup = page.locator('.ran-booster-popover__popup');
		await expect(expiryPopup).toContainText(
			'Sets an expiry reminder in Booster. If automatic removal is checked, Booster stops using the credential and deletes it after that day (UTC) — Booster does not revoke the token from your Git provider. If your Git provider reports an expiry date, you can choose an earlier date, but not a later one.'
		);
		await expect(
			expiryPopup.locator('[data-ran-booster-popover-content] p em')
		).toHaveText('not');
		await expect(autoRemoveCheckbox).not.toBeChecked();
		await scanBoosterAccessibility(page, {
			journey: 'J05',
			state: 'credential-dialog-expiry-popover-open',
			media: 'default',
		});
		await page.keyboard.press('Escape');
		await expect(expiryPopup).toHaveCount(0);
		await expect(credentialDialog).toBeVisible();
		await expect(expiryPopoverTrigger).toBeFocused();

		await saveButton.click();
		await expect(labelInput).toHaveAttribute('aria-invalid', 'true');
		await expect(labelInput).toBeFocused();
		const labelDescribedBy =
			await labelInput.getAttribute('aria-describedby');
		expect(
			labelDescribedBy,
			'Label input must associate its inline validation error via aria-describedby.'
		).toContain('ran-booster-access-label-error');
		await expect(
			credentialDialog
				.locator('#ran-booster-access-label-error')
				.filter({ hasText: 'Enter a label for this credential.' })
		).toBeVisible();
		await expect(secretInput).toHaveAttribute('aria-invalid', 'true');
		await scanBoosterAccessibility(page, {
			journey: 'J05',
			state: 'credential-dialog-blank-validation-error',
			media: 'default',
		});

		// Exercise Fine-grained PAT validation errors (missing expiry for auto-removal + blank required owner/secret).
		await labelInput.fill(CREDENTIAL_LABEL_INITIAL);
		await expect(labelInput).not.toHaveAttribute('aria-invalid', 'true');

		await kindSelect.selectOption('fine-grained');
		const ownerInput = credentialDialog.getByLabel(
			'Resource owner (required)'
		);
		await expect(ownerInput).toBeVisible();
		await expect(ownerInput).toHaveAttribute(
			'aria-describedby',
			'ran-booster-access-config-owner-error'
		);
		const ownerPopoverTrigger = credentialDialog.getByRole('button', {
			name: 'About Resource owner',
			exact: true,
		});
		await expect(ownerPopoverTrigger).toBeVisible();
		for (const [labelText, trigger] of [
			['Resource owner (required)', ownerPopoverTrigger],
			[
				'Automatically remove this saved credential after this date',
				expiryPopoverTrigger,
			],
		]) {
			const labelBox = await credentialDialog
				.locator('label', { hasText: labelText })
				.boundingBox();
			const triggerBox = await trigger.boundingBox();
			expect(labelBox && triggerBox).toBeTruthy();
			expect(triggerBox.width).toBeGreaterThanOrEqual(24);
			expect(triggerBox.height).toBeGreaterThanOrEqual(24);
			expect(
				Math.abs(
					triggerBox.y +
						triggerBox.height / 2 -
						(labelBox.y + labelBox.height / 2)
				)
			).toBeLessThanOrEqual(12);
		}
		await ownerPopoverTrigger.click();
		const ownerPopup = page.locator('.ran-booster-popover__popup');
		await expect(ownerPopup).toContainText(
			'The GitHub username or organization selected as the token’s resource owner when you created it (not an email address). Booster uses this to label and filter credentials by scope; it is not sent to GitHub for authentication.'
		);
		await scanBoosterAccessibility(page, {
			journey: 'J05',
			state: 'credential-dialog-owner-popover-open',
			media: 'default',
		});
		await page.evaluate(() => {
			document.documentElement.dir = 'rtl';
			document.body.classList.add('rtl');
		});
		await waitForPaintSettle(page);
		await scanBoosterAccessibility(page, {
			journey: 'J05',
			state: 'credential-dialog-owner-popover-rtl',
			media: 'rtl',
		});
		await page.evaluate(() => {
			document.documentElement.dir = 'ltr';
			document.body.classList.remove('rtl');
		});
		await page.emulateMedia({
			forcedColors: 'active',
			reducedMotion: 'reduce',
		});
		await waitForPaintSettle(page);
		await scanBoosterAccessibility(page, {
			journey: 'J05',
			state: 'credential-dialog-owner-popover-forced-colors',
			media: 'forced-colors+reduced-motion',
		});
		await page.emulateMedia({
			forcedColors: 'none',
			reducedMotion: 'no-preference',
		});
		await page.keyboard.press('Escape');
		await expect(ownerPopup).toHaveCount(0);
		await expect(credentialDialog).toBeVisible();
		await expect(ownerPopoverTrigger).toBeFocused();
		await page.setViewportSize(VIEWPORTS.mobile);
		await waitForPaintSettle(page);
		await assertNoHorizontalOverflow(page, 'J05 credential dialog mobile');
		await scanBoosterAccessibility(page, {
			journey: 'J05',
			state: 'credential-dialog-mobile',
			media: 'mobile',
		});
		await page.setViewportSize(VIEWPORTS.desktop);
		await waitForPaintSettle(page);
		await autoRemoveCheckbox.check();
		const utcToday = await expiryInput.getAttribute(
			'data-self-destruct-min'
		);
		expect(utcToday).toMatch(/^\d{4}-\d{2}-\d{2}$/);
		await expect(expiryInput).toHaveAttribute('min', utcToday);
		await expect(expiryInput).toHaveAttribute('required', '');
		await saveButton.click();

		await expect(expiryInput).toHaveAttribute('aria-invalid', 'true');
		await expect(expiryInput).toBeFocused();
		await expect(
			credentialDialog
				.locator('#ran-booster-access-expires-on-error')
				.filter({
					hasText:
						'Enter an expiry / removal date before enabling automatic removal.',
				})
		).toBeVisible();
		await expect(ownerInput).toHaveAttribute('aria-invalid', 'true');
		const ownerDescribedBy =
			await ownerInput.getAttribute('aria-describedby');
		expect(
			ownerDescribedBy,
			'Resource owner input must associate its inline validation error via aria-describedby.'
		).toContain('ran-booster-access-config-owner-error');

		// Verify #1832 + #2889 4-layer secret custody: HTTP 422 validation rejects past UTC
		// automatic removal date + blank owner, preserves typed secret in DOM, and NEVER echoes
		// the secret or re-renders <form> in the HTTP 422 response body.
		const utcYesterday = new Date(
			Date.parse(`${utcToday}T00:00:00Z`) - 86_400_000
		)
			.toISOString()
			.slice(0, 10);
		await expiryInput.fill(utcYesterday);
		await fillSecretInput(secretInput, SYNTHETIC_422_CANARY);
		const [validation422] = await Promise.all([
			page.waitForResponse(
				(r) =>
					r.request().method() === 'POST' &&
					r.url().includes('page=ran-booster') &&
					r.status() === 422
			),
			saveButton.click(),
		]);
		expect(validation422.headers()['cache-control'] || '').toContain(
			'no-store'
		);
		const validation422Body = await validation422.text();
		expect(validation422Body).not.toContain(SYNTHETIC_422_CANARY);
		expect(validation422Body).not.toContain('<form');
		await expect(secretInput).toHaveValue(SYNTHETIC_422_CANARY);
		await expect(expiryInput).toHaveAttribute('aria-invalid', 'true');
		await expect(expiryInput).toBeFocused();
		await expect(
			credentialDialog
				.locator('#ran-booster-access-expires-on-error')
				.filter({
					hasText:
						'The automatic removal date must be today or a future date (UTC).',
				})
		).toBeVisible();
		await scanBoosterAccessibility(page, {
			journey: 'J05',
			state: 'credential-dialog-invalid-config-error',
			media: 'default',
		});

		// Clear invalid options and save valid synthetic Fine-grained PAT: bootstraps Secure Storage and validates via stubbed /user.
		await autoRemoveCheckbox.uncheck();
		await expect(expiryInput).not.toHaveAttribute('min');
		await expect(expiryInput).not.toHaveAttribute('required');
		await expiryInput.fill('');
		await ownerInput.fill(CREDENTIAL_OWNER);
		await expect(ownerInput).not.toHaveAttribute('aria-invalid', 'true');
		await fillSecretInput(secretInput, SYNTHETIC_TOKEN_INITIAL);
		await expect(secretInput).not.toHaveAttribute('aria-invalid', 'true');
		await saveButton.click();

		await expect(credentialDialog).toHaveCount(0, { timeout: 20_000 });
		await expect(
			page.getByText(/Encrypted storage created\./).first()
		).toBeVisible({ timeout: 15_000 });

		// Verify encrypted sidecar file on disk outside ABSPATH with 0600 permissions (no secret printed).
		const postCreateStore = inspectEncryptedStorePosture(
			runtime.scratchDir,
			[SYNTHETIC_TOKEN_INITIAL, SYNTHETIC_TOKEN_ROTATED]
		);
		expect(postCreateStore.constantConfigured).toBe(true);
		expect(postCreateStore.isRegularFile).toBe(true);
		expect(postCreateStore.isSymlink).toBe(false);
		expect(postCreateStore.outsideWebroot).toBe(true);
		expect(postCreateStore.insideOwnedScratch).toBe(true);
		expect(postCreateStore.fileMode).toBe('0600');
		expect(postCreateStore.dirMode).toBe('0700');
		expect(postCreateStore.fileBytes).toBeGreaterThan(0);
		expect(postCreateStore.containsPlaintextToken).toBe(false);
		expect(postCreateStore.keyPresent).toBe(true);
		expect(postCreateStore.profiles).toHaveLength(1);
		expect(postCreateStore.profiles[0]).toMatchObject({
			label: CREDENTIAL_LABEL_INITIAL,
			kind: 'fine-grained',
			owner: CREDENTIAL_OWNER,
			configured: true,
		});
		const postCreateSecretCheck = verifyStoredCredentialSecret(
			postCreateStore.profiles[0].id,
			SYNTHETIC_TOKEN_INITIAL,
			SYNTHETIC_TOKEN_ROTATED
		);
		expect(postCreateSecretCheck.matchesExpected).toBe(true);
		expect(postCreateSecretCheck.matchesPrevious).toBe(false);

		// Navigate via UI to GitHub -> Credentials management screen.
		const manageCredentialsLink = page.getByRole('link', {
			name: 'Manage credentials',
			exact: true,
		});
		await expect(manageCredentialsLink).toBeVisible();
		await manageCredentialsLink.click();

		await expect(
			page.getByRole('heading', { name: 'Credentials', level: 2 })
		).toBeVisible();
		const credentialRow = (label) =>
			page
				.locator(
					'tbody > tr:not(.ran-booster-provider-management-table__details):not(.ran-booster-provider-management-table__result)'
				)
				.filter({ hasText: label });
		const savedRow = credentialRow(CREDENTIAL_LABEL_INITIAL);
		await expect(savedRow).toHaveCount(1);
		await expect(savedRow).toContainText(CREDENTIAL_OWNER);
		await expect(savedRow).toContainText('Fine-grained PAT');
		await assertNoHorizontalOverflow(page, 'J05 credentials saved list');
		await scanBoosterAccessibility(page, {
			journey: 'J05',
			state: 'credentials-saved-list',
			media: 'default',
		});

		// Run inline HTMX Validate against stubbed GitHub /user endpoint (#1284 success Snackbar).
		await assertValidateSwap(page, savedRow, 'J05 validate credential');

		// Edit/update/rotate the saved credential while preserving Resource owner config.
		await savedRow.getByRole('link', { name: 'Edit', exact: true }).click();
		const editDialog = page.getByRole('dialog', {
			name: 'Edit GitHub repository credential',
		});
		await expect(editDialog).toBeVisible();
		const editLabelInput = editDialog.getByLabel('Label (required)');
		const editOwnerInput = editDialog.getByLabel(
			'Resource owner (required)'
		);
		const editSecretInput = editDialog.getByLabel('Personal access token');
		await expect(editLabelInput).toHaveValue(CREDENTIAL_LABEL_INITIAL);
		await expect(editOwnerInput).toHaveValue(CREDENTIAL_OWNER);
		await assertSecretInputEmpty(
			page,
			'[role="dialog"] input#ran-booster-access-secret'
		);
		await expect(
			editDialog.getByText(
				'A credential secret is already saved. Leave this field unchanged to keep it, or enter a replacement.'
			)
		).toBeVisible();

		await editLabelInput.fill(CREDENTIAL_LABEL_ROTATED);
		await fillSecretInput(editSecretInput, SYNTHETIC_TOKEN_ROTATED);
		await editDialog
			.getByRole('button', { name: 'Save credential', exact: true })
			.click();

		await expect(editDialog).toHaveCount(0, { timeout: 20_000 });
		const rotatedRow = credentialRow(CREDENTIAL_LABEL_ROTATED);
		await expect(rotatedRow).toHaveCount(1);
		await expect(rotatedRow).toContainText(CREDENTIAL_OWNER);

		// Confirm edited/rotated credential persists across full reload and in durable store metadata.
		await page.reload({ waitUntil: 'domcontentloaded' });
		await expect(
			page.getByRole('heading', { name: 'Credentials', level: 2 })
		).toBeVisible();
		await expect(rotatedRow).toHaveCount(1);
		await expect(rotatedRow).toContainText(CREDENTIAL_OWNER);
		await expect(rotatedRow).toContainText('Fine-grained PAT');

		const postRotateStore = inspectEncryptedStorePosture(
			runtime.scratchDir,
			[SYNTHETIC_TOKEN_INITIAL, SYNTHETIC_TOKEN_ROTATED]
		);
		expect(postRotateStore.fileMode).toBe('0600');
		expect(postRotateStore.containsPlaintextToken).toBe(false);
		expect(postRotateStore.profiles).toHaveLength(1);
		expect(postRotateStore.profiles[0]).toMatchObject({
			id: postCreateStore.profiles[0].id,
			label: CREDENTIAL_LABEL_ROTATED,
			kind: 'fine-grained',
			owner: CREDENTIAL_OWNER,
			configured: true,
		});
		const postRotateSecretCheck = verifyStoredCredentialSecret(
			postRotateStore.profiles[0].id,
			SYNTHETIC_TOKEN_ROTATED,
			SYNTHETIC_TOKEN_INITIAL
		);
		expect(postRotateSecretCheck.matchesExpected).toBe(true);
		expect(postRotateSecretCheck.matchesPrevious).toBe(false);

		// Verify #2889 AlertDialog real server 4xx (tampered nonce -> 403) AND 5xx recovery:
		// both re-open the dialog with visible error feedback without losing dialog state.
		await rotatedRow
			.getByRole('link', { name: 'Delete', exact: true })
			.click();
		expect(page.url()).not.toContain('admin-ajax.php');
		const refusedAlert4xx = page.getByRole('alertdialog', {
			name: 'Delete repository credential?',
		});
		await expect(refusedAlert4xx).toBeVisible();
		// Tamper the delete form nonce so the real WordPress PHP endpoint refuses with HTTP 403.
		await page.evaluate(() => {
			const nonce = document.querySelector(
				'#ran-booster-delete-access-profile-form input[name="_wpnonce"]'
			);
			if (nonce) {
				nonce.value = 'invalid-e2e-nonce';
			}
		});
		await refusedAlert4xx
			.getByRole('button', { name: 'Delete', exact: true })
			.click();
		const recovered4xxDialog = page.getByRole('dialog', {
			name: 'Delete repository credential?',
		});
		await expect(recovered4xxDialog).toBeVisible({ timeout: 15_000 });
		await expect(
			recovered4xxDialog.locator(
				'#ran-booster-delete-access-profile-error'
			)
		).toBeVisible();
		await expect(
			recovered4xxDialog.locator(
				'#ran-booster-delete-access-profile-error'
			)
		).toContainText(/security check|expired|reload/i);
		await expect(rotatedRow).toHaveCount(1);
		await recovered4xxDialog
			.getByRole('button', { name: 'Cancel', exact: true })
			.click();
		await expect(recovered4xxDialog).toHaveCount(0);

		let failDelete500Once = true;
		const interceptDelete500 = async (route) => {
			const req = route.request();
			if (
				failDelete500Once &&
				req.method() === 'POST' &&
				(req.postData() || '').includes('delete-access-profile')
			) {
				failDelete500Once = false;
				await route.fulfill({
					status: 500,
					contentType: 'text/plain; charset=utf-8',
					body: 'Internal Server Error',
				});
				return;
			}
			await route.continue().catch(() => {});
		};
		await page.route('**/wp-admin/admin.php**', interceptDelete500);
		try {
			await rotatedRow
				.getByRole('link', { name: 'Delete', exact: true })
				.click();
			const refusedAlert5xx = page.getByRole('alertdialog', {
				name: 'Delete repository credential?',
			});
			await expect(refusedAlert5xx).toBeVisible();
			await refusedAlert5xx
				.getByRole('button', { name: 'Delete', exact: true })
				.click();
			const recovered5xxDialog = page.getByRole('dialog', {
				name: 'Delete repository credential?',
			});
			await expect(recovered5xxDialog).toBeVisible({ timeout: 15_000 });
			await expect(
				recovered5xxDialog.locator(
					'#ran-booster-delete-access-profile-error'
				)
			).toBeVisible();
			await expect(rotatedRow).toHaveCount(1);
			await recovered5xxDialog
				.getByRole('button', { name: 'Cancel', exact: true })
				.click();
			await expect(recovered5xxDialog).toHaveCount(0);
		} finally {
			await page.unroute('**/wp-admin/admin.php**', interceptDelete500);
		}

		// Delete the synthetic credential via @wordpress/ui AlertDialog confirmation (#1296 revocation note).
		await rotatedRow
			.getByRole('link', { name: 'Delete', exact: true })
			.click();
		const deleteDialog = page.getByRole('alertdialog', {
			name: 'Delete repository credential?',
		});
		await expect(deleteDialog).toBeVisible();
		await expect(deleteDialog).toContainText(
			`Permanently remove “${CREDENTIAL_LABEL_ROTATED}” from this site. Revoke it at GitHub to invalidate it elsewhere.`
		);
		await expect(deleteDialog).toContainText(
			'Booster has verified that no managed package currently uses this credential.'
		);
		await expect(deleteDialog).not.toContainText(
			'About deleting credentials'
		);
		await scanBoosterAccessibility(page, {
			journey: 'J05',
			state: 'credential-delete-confirmation',
			media: 'default',
		});

		await deleteDialog
			.getByRole('button', { name: 'Delete', exact: true })
			.click();
		await expect(deleteDialog).toHaveCount(0, { timeout: 15_000 });
		await expect(credentialRow(CREDENTIAL_LABEL_ROTATED)).toHaveCount(0, {
			timeout: 15_000,
		});

		await page.reload({ waitUntil: 'domcontentloaded' });
		await expect(credentialRow(CREDENTIAL_LABEL_ROTATED)).toHaveCount(0);

		const postDeleteStore = inspectEncryptedStorePosture(
			runtime.scratchDir,
			[SYNTHETIC_TOKEN_INITIAL, SYNTHETIC_TOKEN_ROTATED]
		);
		expect(postDeleteStore.profiles).toHaveLength(0);
		expect(postDeleteStore.containsPlaintextToken).toBe(false);

		// Forced-colors + reduced-motion scan and mobile containment check.
		await page.emulateMedia({
			forcedColors: 'active',
			reducedMotion: 'reduce',
		});
		await waitForPaintSettle(page);
		await assertNoHorizontalOverflow(page, 'J05 credentials forced-colors');
		await scanBoosterAccessibility(page, {
			journey: 'J05',
			state: 'credentials-forced-colors',
			media: 'forced-colors+reduced-motion',
		});

		await page.emulateMedia({
			forcedColors: 'none',
			reducedMotion: 'no-preference',
		});

		// Return to GitHub overview via Booster's Breadcrumbs nav and verify mobile containment.
		// (Note: view=credentials currently has a pre-existing 10px mobile overflow at 390px
		// from the pagination screen-reader-text Apply button in ProviderManagementTableRenderer.)
		await page
			.getByRole('navigation', { name: 'Breadcrumbs' })
			.getByRole('link', { name: 'GitHub', exact: true })
			.click();
		await expect(
			page.getByRole('heading', { name: 'GitHub', level: 2 })
		).toBeVisible();
		await page.setViewportSize(VIEWPORTS.mobile);
		await assertNoHorizontalOverflow(page, 'J05 GitHub overview mobile');
		await assertHeadingHierarchy(page, 'J05 GitHub overview mobile');
		await assertShellComputedParity(page, 'J05 GitHub overview mobile');

		// Confirm stubbed /user endpoint handled validation with strictly sanitized journals.
		const logs = assertZeroBlockedOutbound();
		const userCalls = logs.stub.filter(
			(entry) => entry.endpoint === 'user'
		);
		expect(
			userCalls.length,
			'Expected stubbed GitHub /user validation calls for save, validate, and rotate.'
		).toBeGreaterThanOrEqual(3);
		for (const entry of userCalls) {
			expect(entry.has_auth_header).toBe(true);
			expect(entry.status).toBe(200);
			expect(entry).not.toHaveProperty('path');
			expect(entry).not.toHaveProperty('authorization');
		}

		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		expect(errors.pageErrors).toEqual([]);
		expect(
			errors.consoleErrors.filter(
				(m) =>
					!m.includes('status of 422') &&
					!m.includes('Response Status Error Code 422') &&
					!m.includes('status of 403') &&
					!m.includes('Response Status Error Code 403') &&
					!m.includes('status of 500') &&
					!m.includes('Response Status Error Code 500')
			)
		).toEqual([]);
	});

	const btn = (root, name) => root.getByRole('button', { name, exact: true });
	const assertValidateSwap = async (page, targetRow, context) => {
		const validateButton = btn(targetRow, 'Validate');
		await validateButton.scrollIntoViewIfNeeded();
		await assertStableSwap(
			page,
			async () => {
				await validateButton.click();
				await expect(
					page.locator('.ran-booster-snackbar').filter({
						hasText:
							'Repository credential validated successfully.',
					})
				).toBeVisible({ timeout: 15_000 });
			},
			{ context }
		);
	};
	const link = (root, name) => root.getByRole('link', { name, exact: true });
	const field = (root, name) => root.getByLabel(name);
	const fillCred = async (root, label, secret) => {
		await field(root, 'Label (required)').fill(label);
		await field(root, 'Credential type').selectOption('fine-grained');
		await field(root, 'Resource owner (required)').fill(CREDENTIAL_OWNER);
		await fillSecretInput(
			root.locator('#ran-booster-access-secret'),
			secret
		);
	};

	async function verifyLockRefusalAndRelease(page, triggerDelete, row) {
		const token = wpEval(
			'echo ( new RAN\\WordPress\\WordPressUpdaterLock() )->acquire();'
		).trim();
		expect(token).not.toBe('');
		await triggerDelete();
		const box = page.locator('#ran-booster-updater-lock-owner');
		await expect(box).toBeVisible({ timeout: 15_000 });
		await expect(
			box.locator('input[name="ran_booster[lock_token]"]')
		).toHaveValue(token);
		await expect(row).toHaveCount(1);
		await field(
			box,
			'I have confirmed that this operation has stopped.'
		).check();
		await btn(box, 'Release').click();
		await expect(box).toHaveCount(0, { timeout: 15_000 });
	}

	test('preserves install-return add/replace access selection and renders updater-lock refusal with release flow @smoke', async ({
		page,
	}) => {
		const repo = (name, isPrivate, sha) => ({
			id: isPrivate ? 905101 : 905102,
			name,
			full_name: `e2e-fixtures/${name}`,
			private: isPrivate,
			default_branch: 'main',
			html_url: `https://github.com/e2e-fixtures/${name}`,
			owner: { login: 'e2e-fixtures' },
			branches: { main: { sha: sha.repeat(40) } },
			releases: [],
		});
		const runtime = setupJ05Harness('j05-smoke', {
			'e2e-fixtures/private-plugin': repo('private-plugin', true, '1'),
			'e2e-fixtures/public-theme': repo('public-theme', false, '2'),
		});
		const open = (q) =>
			page.goto(`${runtime.baseUrl}/wp-admin/admin.php?${q}`, {
				waitUntil: 'domcontentloaded',
			});
		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset();
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);

		const submitReturn = async (
			q,
			secret,
			{ add = false, inject } = {}
		) => {
			await open(`page=ran-booster&tab=gh&view=credentials&${q}`);
			const form = page.locator('#ran-booster-access-profile-form');
			await expect(form).toBeVisible();
			if (add) {
				await fillCred(form, 'E2E J05 Return', secret);
			} else {
				await fillSecretInput(
					form.locator('#ran-booster-access-secret'),
					secret
				);
			}
			if (inject) {
				await page.evaluate(inject);
			}
			const [res] = await Promise.all([
				page.waitForResponse(
					(r) =>
						r.request().method() === 'POST' &&
						r.url().includes('page=ran-booster')
				),
				btn(page, 'Save credential').click(),
			]);
			return res.headers()['hx-redirect'] || '';
		};
		const assertRedirect = (url, has, omits) => {
			has.forEach((p) => expect(url).toContain(p));
			omits.forEach((p) => expect(url).not.toContain(p));
		};
		const sel = page.locator('.ran-booster-credential-input');

		// 1. Add credential from Install Plugin return sets credential_saved, preserves connect/repository, and selects it.
		const addUrl = await submitReturn(
			'add_credential=1&return_page=ran-booster-plugins-create&return_repository=e2e-fixtures%2Fprivate-plugin&return_connect=acme-plugin%2Facme-plugin.php',
			SYNTHETIC_TOKEN_INITIAL,
			{ add: true }
		);
		assertRedirect(
			addUrl,
			[
				'page=ran-booster-plugins-create',
				'credential_saved=',
				'retry_lookup=1',
				'connect=acme-plugin%2Facme-plugin.php',
				'repository=e2e-fixtures%2Fprivate-plugin',
			],
			['return_mode=replace', SYNTHETIC_TOKEN_INITIAL]
		);
		await expect(
			page.getByRole('heading', { name: 'Install new plugin', level: 2 })
		).toBeVisible({ timeout: 20_000 });
		const savedId = inspectEncryptedStorePosture(runtime.scratchDir, [
			SYNTHETIC_TOKEN_INITIAL,
			SYNTHETIC_TOKEN_ROTATED,
		]).profiles[0].id;
		await expect(sel).toHaveValue(savedId);

		// 2. Replace credential from Install Theme return opens Edit with return_mode=replace, preserves relink, and keeps default access.
		const encId = encodeURIComponent(savedId);
		const replaceUrl = await submitReturn(
			`replace_credential=${encId}&return_page=ran-booster-themes-create&return_repository=e2e-fixtures%2Fpublic-theme&return_relink=acme-theme`,
			SYNTHETIC_TOKEN_ROTATED
		);
		assertRedirect(
			replaceUrl,
			[
				'page=ran-booster-themes-create',
				'return_mode=replace',
				'retry_lookup=1',
				'relink=acme-theme',
			],
			['credential_saved=', SYNTHETIC_TOKEN_ROTATED]
		);
		await expect(
			page.getByRole('heading', { name: 'Install new theme', level: 2 })
		).toBeVisible({ timeout: 20_000 });
		await expect(sel).toHaveValue('');

		// 3. Traversal in return_connect is stripped; return_mode=replace suppresses credential_saved on Install Plugin.
		const traversalUrl = await submitReturn(
			`replace_credential=${encId}&return_page=ran-booster-plugins-create`,
			SYNTHETIC_TOKEN_INITIAL,
			{
				inject: () => {
					const el = Object.assign(document.createElement('input'), {
						type: 'hidden',
						name: 'ran_booster[return_connect]',
						value: '../evil.php',
					});
					document
						.querySelector('#ran-booster-access-profile-form')
						?.appendChild(el);
				},
			}
		);
		assertRedirect(
			traversalUrl,
			['return_mode=replace'],
			['connect=', 'relink=', SYNTHETIC_TOKEN_INITIAL]
		);
		for (const [q, expected] of [
			[`credential_saved=${encId}&return_mode=replace`, ''],
			[`credential_saved=${encId}`, savedId],
		]) {
			await open(`page=ran-booster-plugins-create&${q}`);
			await expect(sel).toHaveValue(expected);
		}
		errors.assertClean();

		// 4. Held WordPressUpdaterLock refuses HTMX delete, renders #ran-booster-updater-lock-owner, and releases cleanly.
		await open('page=ran-booster&tab=gh&view=credentials');
		const row = page
			.locator(
				'tbody > tr:not(.ran-booster-provider-management-table__details):not(.ran-booster-provider-management-table__result)'
			)
			.filter({ hasText: 'E2E J05 Return' });
		await assertValidateSwap(page, row, 'J05 smoke validate');
		const modalDelete = async () => {
			await link(row, 'Delete').click();
			const dlg = page.getByRole('alertdialog', {
				name: 'Delete repository credential?',
			});
			await expect(dlg).toBeVisible();
			await btn(dlg, 'Delete').click();
		};
		await verifyLockRefusalAndRelease(page, modalDelete, row);
		await modalDelete();
		await expect(row).toHaveCount(0, { timeout: 15_000 });

		assertZeroBlockedOutbound();
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		expect(errors.pageErrors).toEqual([]);
		expect(
			errors.consoleErrors.filter((m) => !m.includes('status of 500'))
		).toEqual([]);
	});

	test('preserves native credential and webhook draft validation without secret echo, PRG delete confirm, and lock refusal without JavaScript @nojs-smoke @nojs', async ({
		page,
	}) => {
		const runtime = setupJ05Harness('j05-nojs');
		const open = (q) =>
			page.goto(`${runtime.baseUrl}/wp-admin/admin.php?${q}`, {
				waitUntil: 'domcontentloaded',
			});
		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset();
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);

		// 1. Native credential failure preserves safe draft fields and never echoes submitted secret.
		await open('page=ran-booster&tab=gh&view=credentials&add_credential=1');
		const ed = page.locator('#ran-booster-credential-editor');
		const autoRm = field(
			ed,
			'Automatically remove this saved credential after this date'
		);
		const expiryNoJsPopover = ed
			.locator('details[data-ran-booster-popover]')
			.filter({ hasText: 'About expiry and automatic removal' });
		await expect(expiryNoJsPopover).toHaveCount(1);
		await expiryNoJsPopover.locator('> summary').click();
		await expect(expiryNoJsPopover).toHaveAttribute('open', '');
		const expiryNoJsContent = expiryNoJsPopover.locator(
			'[data-ran-booster-popover-content]'
		);
		await expect(expiryNoJsContent).toBeVisible();
		await expect(expiryNoJsContent).toContainText(
			'Sets an expiry reminder in Booster. If automatic removal is checked, Booster stops using the credential and deletes it after that day (UTC) — Booster does not revoke the token from your Git provider. If your Git provider reports an expiry date, you can choose an earlier date, but not a later one.'
		);
		await expect(expiryNoJsContent.locator('p em')).toHaveText('not');
		await expect(autoRm).not.toBeChecked();
		const ownerNoJsPopover = ed
			.locator('details[data-ran-booster-popover]')
			.filter({ hasText: 'About Resource owner' });
		await expect(ownerNoJsPopover).toHaveCount(1);
		await ownerNoJsPopover.locator('> summary').click();
		await expect(ownerNoJsPopover).toHaveAttribute('open', '');
		await expect(
			ownerNoJsPopover.locator('[data-ran-booster-popover-content]')
		).toBeVisible();
		await fillCred(ed, 'E2E J05 Native', SYNTHETIC_TOKEN_INITIAL);
		await autoRm.check();
		await btn(ed, 'Save credential').click();
		await expect(ed).toHaveAttribute('data-credential-draft', 'true');
		await expect(field(ed, 'Label (required)')).toHaveValue(
			'E2E J05 Native'
		);
		await expect(field(ed, 'Resource owner (required)')).toHaveValue(
			CREDENTIAL_OWNER
		);
		await expect(
			ed.locator('#ran-booster-access-expires-on-error')
		).toContainText(
			'Enter an expiry / removal date before enabling automatic removal.'
		);
		await assertSecretInputEmpty(page, '#ran-booster-access-secret');
		expect(await page.content()).not.toContain(SYNTHETIC_TOKEN_INITIAL);

		// 2. Native save with a past expiry shows Expired; replacing via deep link clears stale expiry without JS, then lock refusal + PRG delete succeed.
		await autoRm.uncheck();
		await field(ed, 'Expiry / removal date').fill('2025-01-15');
		await fillSecretInput(
			ed.locator('#ran-booster-access-secret'),
			SYNTHETIC_TOKEN_INITIAL
		);
		await btn(ed, 'Save credential').click();
		const row = page.getByRole('row').filter({ hasText: 'E2E J05 Native' });
		await expect(row).toHaveCount(1);
		await expect(row).toContainText('Expired');

		const savedId = inspectEncryptedStorePosture(runtime.scratchDir, [
			SYNTHETIC_TOKEN_INITIAL,
			SYNTHETIC_TOKEN_ROTATED,
		]).profiles[0].id;
		await open(
			`page=ran-booster&tab=gh&view=credentials&replace_credential=${encodeURIComponent(savedId)}`
		);
		await expect(ed).toBeVisible();
		await expect(field(ed, 'Expiry / removal date')).toHaveValue(
			'2025-01-15'
		);
		await expect(ed.locator('#ran-booster-access-secret')).toHaveAttribute(
			'autofocus',
			''
		);
		await fillSecretInput(
			ed.locator('#ran-booster-access-secret'),
			SYNTHETIC_TOKEN_ROTATED
		);
		await btn(ed, 'Save credential').click();
		await expect(row).toHaveCount(1);
		await expect(row).not.toContainText('Expired');
		await expect(row).not.toContainText('2025');
		expect(await page.content()).not.toContain(SYNTHETIC_TOKEN_ROTATED);
		verifyStoredCredentialSecret(
			savedId,
			SYNTHETIC_TOKEN_ROTATED,
			SYNTHETIC_TOKEN_INITIAL
		);

		const confirm = page.locator(
			'[data-ran-booster-confirm-action="delete-credential"]'
		);
		const nativeDelete = async () => {
			await link(row, 'Delete').click();
			await expect(confirm).toContainText(
				'Revoke the token at the Git provider'
			);
			await btn(confirm, 'Delete').click();
		};
		await verifyLockRefusalAndRelease(page, nativeDelete, row);
		await nativeDelete();
		await expect(row).toHaveCount(0);

		// 3. Native webhook validation preserves draft label and never echoes secret canary.
		await open(
			'page=ran-booster&tab=gh&view=signing-secrets&add_webhook_secret=1'
		);
		const hook = page.locator('#ran-booster-webhook-editor');
		const noJsPopover = hook.locator('details[data-ran-booster-popover]');
		await expect(noJsPopover).toHaveCount(1);
		await noJsPopover.locator('> summary').click();
		await expect(noJsPopover).toHaveAttribute('open', '');
		await expect(
			noJsPopover.locator('[data-ran-booster-popover-content]')
		).toBeVisible();
		await field(hook, 'Label (required)').fill('E2E J05 Native Hook');
		await fillSecretInput(
			hook.locator('#ran-booster-webhook-secret'),
			'too-short-canary-j05'
		);
		await btn(hook, 'Save webhook secret').click();
		await expect(hook).toHaveAttribute('data-webhook-draft', 'true');
		await expect(field(hook, 'Label (required)')).toHaveValue(
			'E2E J05 Native Hook'
		);
		await expect(
			hook.locator('#ran-booster-webhook-target-error')
		).toContainText('Enter the target for this webhook secret scope.');
		await assertSecretInputEmpty(page, '#ran-booster-webhook-secret');
		expect(await page.content()).not.toContain('too-short-canary-j05');

		assertZeroBlockedOutbound();
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		errors.assertClean();
	});

	test('renders framed delete-credential hierarchy, Dialog-portal Popover stacking/Escape, and swap parity for in-use public-lookup credentials', async ({
		page,
	}) => {
		const runtime = setupJ05Harness('j05-delete-modal');
		const errors = trackBrowserErrors(page);
		const phpLogOffset = capturePhpLogOffset();
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);

		const credsUrl = `${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials`;
		await page.goto(credsUrl, { waitUntil: 'domcontentloaded' });
		for (const [label, token] of [
			['E2E J05 Primary PAT', SYNTHETIC_TOKEN_INITIAL],
			['E2E J05 Backup PAT', SYNTHETIC_TOKEN_ROTATED],
		]) {
			await link(page, 'Add credential').first().click();
			const dlg = page.getByRole('dialog', {
				name: 'Add GitHub repository credential',
			});
			await fillCred(dlg, label, token);
			await btn(dlg, 'Save credential').click();
			await expect(dlg).toHaveCount(0, { timeout: 20_000 });
		}

		const profiles = inspectEncryptedStorePosture(runtime.scratchDir, [
			SYNTHETIC_TOKEN_INITIAL,
			SYNTHETIC_TOKEN_ROTATED,
		]).profiles;
		const idOf = (label) => profiles.find((p) => p.label === label)?.id;
		const [primaryId, backupId] = [
			idOf('E2E J05 Primary PAT'),
			idOf('E2E J05 Backup PAT'),
		];
		expect(primaryId && backupId).toBeTruthy();

		const minPackageId = readMaxPackageId(runtime);
		const slugPattern = '/^e2e-j05-modal-[a-z0-9-]+$/';
		const slugs = ['e2e-j05-modal-alpha', 'e2e-j05-modal-beta'];
		seededPluginCleanup = () =>
			cleanupOwnedPlugins(
				runtime,
				{ slugPattern, slugs, provider: 'gh', minPackageId },
				{ label: 'J05 delete modal plugin' }
			);
		seedOwnedPlugins(runtime, {
			slugPattern,
			plugins: slugs.map((slug, idx) => ({
				slug,
				name: idx === 0 ? 'Alpha Package' : 'Beta Package',
				repo: `e2e-fixtures/${slug}`,
				description: `J05 fixture ${idx + 1}`,
				managedRow: {
					repository: `e2e-fixtures/${slug}`,
					providerRepositoryId: String(905201 + idx),
					subdirectory: '',
					deploymentPolicy: 'manual',
				},
			})),
		});
		wpEval(
			"global $wpdb; $t = ran_booster_table_name(); $id = (string) getenv('E2E_CRED_ID'); $wpdb->query($wpdb->prepare(\"UPDATE {$t} SET credential_id = %s WHERE package IN (%s, %s)\", $id, 'e2e-j05-modal-alpha/e2e-j05-modal-alpha.php', 'e2e-j05-modal-beta/e2e-j05-modal-beta.php')); (new RAN\\Settings\\PublicRepositoryLookupProfileStore())->set('gh', $id);",
			{ E2E_CRED_ID: primaryId }
		);

		await page.goto(credsUrl, { waitUntil: 'domcontentloaded' });
		const primaryRow = page
			.locator(
				'tbody > tr:not(.ran-booster-provider-management-table__details):not(.ran-booster-provider-management-table__result)'
			)
			.filter({ hasText: 'E2E J05 Primary PAT' });
		await link(primaryRow, 'Delete').click();

		const dialog = page.getByRole('dialog', {
			name: 'Delete repository credential?',
		});
		await expect(
			dialog.locator('#ran-booster-delete-access-modal-description')
		).toHaveText(
			'Permanently remove “E2E J05 Primary PAT” from this site. Revoke it at GitHub to invalidate it elsewhere.'
		);
		const impact = dialog.locator('[data-delete-credential-impact]');
		await expect(
			impact.locator('#ran-booster-delete-credential-packages-title')
		).toHaveText('Connected packages (2)');
		const chips = impact.locator(
			'.ran-booster-delete-credential-package-link'
		);
		await expect(chips).toHaveCount(2);
		for (const i of [0, 1]) {
			expect(
				(await chips.nth(i).boundingBox())?.height ?? 0
			).toBeGreaterThanOrEqual(24);
		}
		const publicRow = impact.locator(
			'[data-delete-credential-public-default]'
		);
		await expect(publicRow).toContainText(
			'Public lookup reverts to Anonymous.'
		);
		const select = dialog.locator('#ran-booster-delete-access-replacement');
		await expect(select).toHaveAttribute(
			'aria-describedby',
			'ran-booster-delete-access-replacement-help'
		);
		await expect(
			dialog.locator('#ran-booster-delete-access-replacement-help')
		).toHaveText('Connected packages switch before deletion.');

		await expect(
			dialog.locator('.ran-booster-popover__trigger')
		).toHaveCount(3);
		const leadTrigger = btn(dialog, 'About deleting credentials');
		await leadTrigger.click();
		const popup = page.locator('.ran-booster-popover__popup');
		await expect(popup).toContainText('encrypted store on this site only');
		expect(
			await popup.evaluate((el) => {
				const r = el.getBoundingClientRect();
				const hit = document.elementFromPoint(
					r.left + r.width / 2,
					r.top + r.height / 2
				);
				return Boolean(hit && el.contains(hit));
			}),
			'Popover must stack above open Dialog portal and backdrop.'
		).toBe(true);
		await expect(popup).toHaveCSS('opacity', '1');
		await scanBoosterAccessibility(page, {
			journey: 'J05',
			state: 'delete-credential-dialog-popover-open',
			media: 'default',
		});

		await page.keyboard.press('Escape');
		await expect(popup).toHaveCount(0);
		await expect(dialog).toBeVisible();
		await expect(leadTrigger).toBeFocused();

		await select.selectOption(backupId);
		const transfer = dialog.locator(
			'[data-delete-credential-public-transfer-input]'
		);
		await expect(transfer).toBeChecked();
		await expect(publicRow).toBeHidden();
		await transfer.uncheck();
		await expect(publicRow).toBeVisible();

		await page.emulateMedia({
			forcedColors: 'active',
			reducedMotion: 'reduce',
		});
		await waitForPaintSettle(page);
		await scanBoosterAccessibility(page, {
			journey: 'J05',
			state: 'delete-credential-dialog-forced-colors',
			media: 'forced-colors+reduced-motion',
		});
		await page.emulateMedia({
			forcedColors: 'none',
			reducedMotion: 'no-preference',
		});
		await btn(dialog, 'Cancel').click();
		await expect(dialog).toHaveCount(0);

		await link(primaryRow, 'Swap consumers').click();
		const swapDialog = page.getByRole('dialog', {
			name: 'Swap credential consumers',
		});
		await expect(
			swapDialog.locator('#ran-booster-swap-credential-packages-title')
		).toHaveText('Connected packages (2)');
		await btn(swapDialog, 'Cancel').click();
		await expect(swapDialog).toHaveCount(0);

		// Verify #2896: Validate button width/height/row stability, 1-row 3-action desktop fit,
		// balanced full-width wrapped stacking for 4 actions & narrow viewports, LTR/RTL, forced-colors.
		const backupRow = page
			.locator(
				'tbody > tr:not(.ran-booster-provider-management-table__details):not(.ran-booster-provider-management-table__result)'
			)
			.filter({ hasText: 'E2E J05 Backup PAT' });
		const measureActions = (rowLocator) =>
			rowLocator.evaluate((tr) => {
				const cell = tr.querySelector(
					'.ran-booster-provider-management-table__actions'
				);
				const group = cell?.querySelector('.ran-booster-actions');
				const controls = [
					...(group?.querySelectorAll(
						':is(.button, .ran-wp-ui-button)'
					) || []),
				];
				const cs = cell ? window.getComputedStyle(cell) : null;
				const cellRect = cell?.getBoundingClientRect();
				const padL = cs ? parseFloat(cs.paddingLeft) || 0 : 0;
				const padR = cs ? parseFloat(cs.paddingRight) || 0 : 0;
				const labelCenterY = (el) => {
					const textNode = document
						.createTreeWalker(el, window.NodeFilter.SHOW_TEXT)
						.nextNode();
					if (!textNode) {
						return null;
					}
					const range = document.createRange();
					range.selectNodeContents(textNode);
					const r = range.getBoundingClientRect();
					return r.top + r.height / 2;
				};
				const items = controls.map((el) => {
					const r = el.getBoundingClientRect();
					return {
						x: r.left,
						y: r.top,
						width: r.width,
						height: r.height,
						right: r.right,
						labelCenterY: labelCenterY(el),
						beforeContent: window.getComputedStyle(el, '::before')
							.content,
					};
				});
				const rows = [];
				for (const item of items) {
					const bucket = rows.find(
						(row) => Math.abs(row[0].y - item.y) <= 2
					);
					if (bucket) {
						bucket.push(item);
					} else {
						rows.push([item]);
					}
				}
				const g = group?.getBoundingClientRect();
				return {
					rowHeight: tr.getBoundingClientRect().height,
					groupRect: g
						? { x: g.left, right: g.right, width: g.width }
						: null,
					cellInnerLeft: cellRect ? cellRect.left + padL : 0,
					cellInnerRight: cellRect ? cellRect.right - padR : 0,
					cellInnerWidth: cellRect ? cellRect.width - padL - padR : 0,
					items,
					rows,
				};
			});

		const assertBalancedWrappedRows = (metrics, label) => {
			expect(
				metrics.rows.length,
				`${label}: expected wrapped action rows`
			).toBeGreaterThanOrEqual(2);
			const span = (row) => ({
				left: Math.min(...row.map((i) => i.x)),
				right: Math.max(...row.map((i) => i.right)),
			});
			const base = span(metrics.rows[0]);
			for (let idx = 1; idx < metrics.rows.length; idx += 1) {
				const cur = span(metrics.rows[idx]);
				expect(
					Math.abs(cur.left - base.left),
					`${label}: wrapped row ${idx} left edge must align with row 0`
				).toBeLessThanOrEqual(1);
				expect(
					Math.abs(cur.right - base.right),
					`${label}: wrapped row ${idx} right edge must align with row 0`
				).toBeLessThanOrEqual(1);
			}
		};

		const assertValidateNoShift = async (rowLocator, expectedRowCount) => {
			const validateBtn = rowLocator.locator(
				'[data-ran-booster-credential-validation] button[type="submit"]'
			);
			await expect(validateBtn).toHaveAccessibleName('Validate');
			const idle = await measureActions(rowLocator);
			expect(idle.rows).toHaveLength(expectedRowCount);

			let releaseValidate;
			const validatePaused = new Promise((resolve) => {
				releaseValidate = resolve;
			});
			let markIntercepted;
			const validateIntercepted = new Promise((resolve) => {
				markIntercepted = resolve;
			});
			const interceptValidate = async (route) => {
				const req = route.request();
				if (
					req.method() === 'POST' &&
					(req.postData() || '').includes('validate-access-profile')
				) {
					markIntercepted();
					await validatePaused;
				}
				await route.continue().catch(() => {});
			};
			await page.route('**/wp-admin/admin.php**', interceptValidate);
			try {
				await validateBtn.click();
				await validateIntercepted;
				await expect(validateBtn).toHaveClass(
					/ran-booster-update-is-active/
				);
				await expect(validateBtn).toHaveAccessibleName('Validating…');

				const busy = await measureActions(rowLocator);
				expect(busy.rows).toHaveLength(expectedRowCount);
				expect(busy.items).toHaveLength(idle.items.length);
				for (let idx = 0; idx < idle.items.length; idx += 1) {
					expect(
						Math.abs(busy.items[idx].width - idle.items[idx].width)
					).toBeLessThanOrEqual(0.05);
				}
				expect(
					Math.abs(busy.rowHeight - idle.rowHeight)
				).toBeLessThanOrEqual(0.05);
				expect(busy.items[0].beforeContent).not.toBe('none');
			} finally {
				releaseValidate();
				await page.unroute(
					'**/wp-admin/admin.php**',
					interceptValidate
				);
			}
			await expect(validateBtn).not.toHaveClass(
				/ran-booster-update-is-active/,
				{ timeout: 15_000 }
			);
			await expect(validateBtn).toHaveAccessibleName('Validate');
			const restored = await measureActions(rowLocator);
			for (let idx = 0; idx < idle.items.length; idx += 1) {
				expect(
					Math.abs(restored.items[idx].width - idle.items[idx].width)
				).toBeLessThanOrEqual(0.05);
			}
			expect(
				Math.abs(restored.rowHeight - idle.rowHeight)
			).toBeLessThanOrEqual(0.05);
			return idle;
		};

		const idle3 = await assertValidateNoShift(backupRow, 1);
		expect(idle3.items).toHaveLength(3);
		expect(
			Math.abs(idle3.items[0].height - idle3.items[1].height)
		).toBeLessThanOrEqual(0.5);
		expect(
			Math.abs(idle3.items[0].height - idle3.items[2].height)
		).toBeLessThanOrEqual(0.5);
		expect(
			Math.abs(idle3.items[0].labelCenterY - idle3.items[1].labelCenterY)
		).toBeLessThanOrEqual(1);
		expect(idle3.groupRect.width).toBeLessThan(idle3.cellInnerWidth - 2);
		expect(
			Math.abs(idle3.groupRect.right - idle3.cellInnerRight)
		).toBeLessThanOrEqual(1.5);

		// 4-action desktop row (with Swap consumers) wraps cleanly and holds 0px shift during Validate.
		const desktop4 = await assertValidateNoShift(primaryRow, 2);
		expect(desktop4.items).toHaveLength(4);
		assertBalancedWrappedRows(desktop4, 'desktop 4-action');
		await assertNoHorizontalOverflow(
			page,
			'J05 credentials desktop 3-and-4 actions'
		);

		// RTL desktop parity: 3-action row stays 1 row aligned inline-end (left); 4-action wraps cleanly.
		await page.evaluate(() => {
			document.documentElement.dir = 'rtl';
			document.body.classList.add('rtl');
		});
		await waitForPaintSettle(page);
		const rtl3 = await measureActions(backupRow);
		expect(rtl3.rows).toHaveLength(1);
		expect(
			Math.abs(rtl3.groupRect.x - rtl3.cellInnerLeft)
		).toBeLessThanOrEqual(1.5);
		assertBalancedWrappedRows(
			await measureActions(primaryRow),
			'RTL desktop 4-action'
		);
		await assertNoHorizontalOverflow(page, 'J05 credentials desktop RTL');
		await page.evaluate(() => {
			document.documentElement.dir = 'ltr';
			document.body.classList.remove('rtl');
		});
		await waitForPaintSettle(page);

		// Forced-colors table scan + layout parity.
		await page.emulateMedia({
			forcedColors: 'active',
			reducedMotion: 'reduce',
		});
		await waitForPaintSettle(page);
		const fc3 = await measureActions(backupRow);
		expect(fc3.rows).toHaveLength(1);
		expect(
			Math.abs(fc3.items[0].height - fc3.items[1].height)
		).toBeLessThanOrEqual(0.5);
		assertBalancedWrappedRows(
			await measureActions(primaryRow),
			'forced-colors desktop 4-action'
		);
		await scanBoosterAccessibility(page, {
			journey: 'J05',
			state: 'credentials-actions-forced-colors',
			media: 'forced-colors+reduced-motion',
		});
		await page.emulateMedia({
			forcedColors: 'none',
			reducedMotion: 'no-preference',
		});

		// Narrow/mobile viewport (<= 782px): 4-action wrapped row spans full combined width cleanly.
		await page.setViewportSize(VIEWPORTS.mobile);
		await waitForPaintSettle(page);
		assertBalancedWrappedRows(
			await measureActions(primaryRow),
			'mobile 4-action'
		);
		const mobile3 = await measureActions(backupRow);
		expect(
			Math.abs(mobile3.items[0].height - mobile3.items[1].height)
		).toBeLessThanOrEqual(0.5);
		if (mobile3.rows.length > 1) {
			assertBalancedWrappedRows(mobile3, 'mobile 3-action');
		} else {
			expect(
				Math.abs(mobile3.groupRect.x - mobile3.cellInnerLeft)
			).toBeLessThanOrEqual(1.5);
		}
		await page.setViewportSize(VIEWPORTS.desktop);
		await waitForPaintSettle(page);

		assertZeroBlockedOutbound();
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
		errors.assertClean();
	});

	test('enforces hx-history="false", declarative manual-setup modal, read-only authority boundary, and native href fallbacks', async ({
		browser,
		context,
		page,
	}) => {
		const runtime = setupJ05Harness('j05-manual-ro');
		const phpLogOffset = capturePhpLogOffset();
		const minPackageId = readMaxPackageId(runtime);
		const slugPattern = '/^e2e-j05-ro-[a-z0-9-]+$/';
		const slug = 'e2e-j05-ro-branch';
		const role = 'ran_e2e_j05_ro_role';
		const username = 'ran_e2e_j05_ro_user';
		const password = crypto.randomBytes(18).toString('base64url');
		seededPluginCleanup = () => {
			cleanupOwnedPlugins(
				runtime,
				{ slugPattern, slugs: [slug], provider: 'gh', minPackageId },
				{ label: 'J05 read-only manual setup plugin' }
			);
			wpEval(
				"$u = get_user_by('login', (string) getenv('E2E_RO_USER')); if ($u instanceof WP_User) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user($u->ID); } remove_role((string) getenv('E2E_RO_ROLE'));",
				{ E2E_RO_USER: username, E2E_RO_ROLE: role }
			);
		};
		seedOwnedPlugins(runtime, {
			slugPattern,
			plugins: [
				{
					slug,
					name: 'J05 RO Branch Plugin',
					repo: `e2e-fixtures/${slug}`,
					description: 'J05 read-only manual setup fixture',
					managedRow: {
						repository: `e2e-fixtures/${slug}`,
						providerRepositoryId: '905999',
						subdirectory: '',
						deploymentPolicy: 'automatic',
					},
				},
			],
		});
		wpEval(
			"update_option('ran_e2e_webhook_public_origin', 'https://booster-e2e.example.com', false); $role = (string) getenv('E2E_RO_ROLE'); $user = (string) getenv('E2E_RO_USER'); $pass = (string) getenv('E2E_RO_PASS'); remove_role($role); add_role($role, 'J05 Options Only', array('read' => true, 'manage_options' => true)); $e = get_user_by('login', $user); if ($e instanceof WP_User) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user($e->ID); } wp_insert_user(array('user_login' => $user, 'user_pass' => $pass, 'user_email' => $user . '@example.invalid', 'role' => $role));",
			{
				E2E_RO_ROLE: role,
				E2E_RO_USER: username,
				E2E_RO_PASS: password,
			}
		);

		const repoUrl = `${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=905999`;

		// 1. Full admin opens declarative HTMX Manual setup modal; asserts live DOM hx-history="false", zero duplicate source, and 404 on unknown repo.
		await page.setViewportSize(VIEWPORTS.desktop);
		await loginAsAdmin(page, runtime);
		await page.goto(repoUrl, { waitUntil: 'domcontentloaded' });
		await expect(
			page.locator('#ran-booster-provider-modal-host')
		).toHaveAttribute('hx-history', 'false');
		await expect(
			page.locator('[data-ran-booster-manual-setup-source]')
		).toHaveCount(0);
		const manualBtn = page.locator('[data-ran-booster-manual-setup-open]');
		await expect(manualBtn).toBeVisible();
		await expect(manualBtn).toHaveAttribute(
			'hx-get',
			/modal=manual-setup.*repository_id=905999/
		);
		await expect(manualBtn).toHaveAttribute('hx-push-url', 'false');
		await manualBtn.click();
		const manualDialog = page.getByRole('dialog', { name: 'Manual setup' });
		await expect(manualDialog).toBeVisible({ timeout: 15_000 });
		expect(page.url()).not.toContain('admin-ajax.php');
		await expect(manualDialog).toContainText('Just the push event');
		await expect(
			manualDialog.getByRole('link', { name: /GitHub/ })
		).toHaveAttribute(
			'href',
			`https://github.com/e2e-fixtures/${slug}/settings/hooks`
		);
		await expect(
			manualDialog.locator('#ran-booster-manual-webhook-secret-form')
		).toHaveAttribute('hx-history', 'false');
		await scanBoosterAccessibility(page, {
			journey: 'J05',
			state: 'manual-setup-dialog',
			media: 'default',
		});

		// A failed manual-setup modal fetch must render visible alert feedback (never silent) and clear on subsequent open.
		let failManual = true;
		const interceptManual500 = async (route) => {
			if (
				failManual &&
				route.request().url().includes('modal=manual-setup')
			) {
				await route.fulfill({
					status: 500,
					contentType: 'text/plain; charset=utf-8',
					body: 'Internal Server Error',
				});
				return;
			}
			await route.continue().catch(() => {});
		};
		await page.route('**/wp-admin/admin-ajax.php**', interceptManual500);
		try {
			await manualDialog.getByRole('button', { name: 'Close' }).click();
			await expect(manualDialog).toHaveCount(0);
			await manualBtn.click();
			const loadErr = page.locator(
				'[data-ran-booster-manual-setup-load-error][role="alert"]'
			);
			await expect(loadErr).toBeVisible({ timeout: 15_000 });
			await expect(loadErr).toContainText('Could not open Manual setup.');
			await expect(manualDialog).toHaveCount(0);
			// Next click succeeds and clears the stale load error notice.
			failManual = false;
			await manualBtn.click();
			await expect(manualDialog).toBeVisible({ timeout: 15_000 });
			await expect(loadErr).toHaveCount(0);
			await manualDialog.getByRole('button', { name: 'Close' }).click();
			await expect(manualDialog).toHaveCount(0);
		} finally {
			await page.unroute(
				'**/wp-admin/admin-ajax.php**',
				interceptManual500
			);
		}

		const adminModalBase = await page
			.locator('#ran-booster-provider-profile-region')
			.getAttribute('data-ran-booster-provider-modal-url');
		expect(adminModalBase).toBeTruthy();
		const unknownStatus = await page.evaluate(
			async ({ base }) => {
				const u = new URL(base, window.location.href);
				u.searchParams.set('modal', 'manual-setup');
				u.searchParams.set('repository_id', '999999');
				const res = await fetch(u.toString(), {
					credentials: 'same-origin',
					headers: { 'HX-Request': 'true' },
				});
				return res.status;
			},
			{ base: adminModalBase }
		);
		expect(unknownStatus).toBe(404);

		// 2. manage_options-only user (!CredentialAuthority::held()) still accesses read-only manual-setup (200, no <form>) while access modal returns 403.
		const roContext = await browser.newContext();
		const roPage = await roContext.newPage();
		try {
			await roPage.goto(`${runtime.baseUrl}/wp-login.php`, {
				waitUntil: 'domcontentloaded',
			});
			await roPage.getByLabel('Username or Email Address').fill(username);
			await roPage.getByLabel('Password', { exact: true }).fill(password);
			await roPage.getByRole('button', { name: 'Log In' }).click();
			await roPage.waitForURL(/\/wp-admin\/?/);
			await roPage.goto(repoUrl, { waitUntil: 'domcontentloaded' });
			await expect(
				roPage.locator('#ran-booster-provider-modal-host')
			).toHaveAttribute('hx-history', 'false');
			const roModalBase = await roPage
				.locator('#ran-booster-provider-profile-region')
				.getAttribute('data-ran-booster-provider-modal-url');
			expect(roModalBase).toBeTruthy();

			const roManual = await roPage.evaluate(
				async ({ base }) => {
					const u = new URL(base, window.location.href);
					u.searchParams.set('modal', 'manual-setup');
					u.searchParams.set('repository_id', '905999');
					const res = await fetch(u.toString(), {
						credentials: 'same-origin',
						headers: { 'HX-Request': 'true' },
					});
					const deniedUrl = new URL(base, window.location.href);
					deniedUrl.searchParams.set('modal', 'access');
					const denied = await fetch(deniedUrl.toString(), {
						credentials: 'same-origin',
						headers: { 'HX-Request': 'true' },
					});
					return {
						status: res.status,
						cacheControl: res.headers.get('cache-control') || '',
						body: await res.text(),
						deniedStatus: denied.status,
					};
				},
				{ base: roModalBase }
			);
			expect(roManual.status).toBe(200);
			expect(roManual.cacheControl).toContain('no-store');
			expect(roManual.body).toContain(
				'data-provider-modal="manual-setup"'
			);
			expect(roManual.body).toContain('hx-history="false"');
			expect(roManual.body).toContain(
				'https://booster-e2e.example.com/wp-json/ran-booster/v1/webhooks/gh'
			);
			expect(roManual.body).not.toContain('<form');
			expect(roManual.deniedStatus).toBe(403);
		} finally {
			await roContext.close();
		}

		// 3. Modified click AND missing ranBoosterOpenDialog both preserve native href navigation without HTMX interception.
		const credsUrl = `${runtime.baseUrl}/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials`;
		await page.goto(credsUrl, { waitUntil: 'domcontentloaded' });
		const addLink = page.getByRole('link', {
			name: 'Add credential',
			exact: true,
		});
		await expect(addLink).toHaveAttribute('hx-push-url', 'false');
		const popupPromise = context.waitForEvent('page');
		await addLink.click({
			modifiers: [process.platform === 'darwin' ? 'Meta' : 'Control'],
		});
		const popup = await popupPromise;
		await popup.waitForLoadState('domcontentloaded');
		expect(popup.url()).toContain('add_credential=1');
		expect(popup.url()).not.toContain('admin-ajax.php');
		await expect(page.getByRole('dialog')).toHaveCount(0);
		await popup.close();

		await page.evaluate(() => {
			delete window.ranBoosterOpenDialog;
		});
		await Promise.all([
			page.waitForURL(/add_credential=1/),
			addLink.click(),
		]);
		expect(page.url()).not.toContain('admin-ajax.php');
		await expect(
			page.locator('#ran-booster-credential-editor')
		).toBeVisible();
		await expect(page.getByRole('dialog')).toHaveCount(0);

		assertZeroBlockedOutbound();
		await assertNoPhpErrors(page, { logOffset: phpLogOffset });
	});
});
