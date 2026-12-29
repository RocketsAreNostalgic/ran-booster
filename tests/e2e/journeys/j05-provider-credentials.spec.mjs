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

import { expect, test } from '@playwright/test';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import { assertNoHorizontalOverflow, VIEWPORTS } from '../helpers/geometry.mjs';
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

const GH_SECRETS_PHP = `
	$gh_code  = RAN\\RepositoryProvider\\ProviderCode::parse( 'gh' );
	$policies = new RAN\\RepositoryProvider\\ProviderSecretPolicyCatalog();
	$policies->register( $gh_code, new RAN\\BoosterGitHubProvider\\V1\\CredentialPolicy(), null );
	$secrets  = new RAN\\Secrets\\SecretsFile(
		provider_policies: $policies,
		availability: new RAN\\Secrets\\SecretsRuntimeAvailability()
	);
`;

const SNAPSHOTTED_OPTIONS = [
	'ran_booster_credential_expiry_observations',
	'ran_booster_public_repository_lookup_profiles',
	'ran_booster_repository_branch_check_evidence',
	'auto_updater.lock',
	'ran_booster_updater_lock_owner',
];

/**
 * Inspect encrypted sidecar file posture and saved GitHub credential metadata
 * without ever printing raw secret material or raw filesystem paths.
 *
 * @param {string}   scratchDir      Owned E2E scratch directory.
 * @param {string[]} forbiddenTokens Synthetic tokens that must not appear in plaintext on disk.
 * @return {Object} Boolean/octal storage posture and safe credential metadata summary.
 */
function inspectEncryptedStorePosture(scratchDir, forbiddenTokens) {
	if (
		!Array.isArray(forbiddenTokens) ||
		forbiddenTokens.length === 0 ||
		forbiddenTokens.some(
			(token) => typeof token !== 'string' || token === ''
		)
	) {
		throw new TypeError(
			'inspectEncryptedStorePosture requires a non-empty list of non-empty forbidden token strings.'
		);
	}
	return JSON.parse(
		wpEval(
			`
			$site_root    = realpath( ABSPATH );
			$scratch_root = realpath( (string) getenv( 'E2E_J05_SCRATCH_DIR' ) );
			$raw_stdin    = file_get_contents( 'php://stdin' );
			$payload      = is_string( $raw_stdin ) ? json_decode( $raw_stdin, true ) : null;
			$tokens       = is_array( $payload ) ? ( $payload['forbiddenTokens'] ?? null ) : null;
			if ( ! is_array( $tokens ) || ! array_is_list( $tokens ) || 0 === count( $tokens ) ) {
				throw new RuntimeException( 'Missing or invalid forbiddenTokens list in stdin payload for encrypted store posture check.' );
			}
			foreach ( $tokens as $token ) {
				if ( ! is_string( $token ) || '' === $token ) {
					throw new RuntimeException( 'Invalid forbidden token entry in stdin payload for encrypted store posture check.' );
				}
			}
			$configured   = defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' )
				? rtrim( (string) constant( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ), '/' ) . '/ran-booster-store.json'
				: '';
			$exists       = is_string( $configured ) && '' !== $configured && file_exists( $configured );
			$is_symlink   = is_string( $configured ) && '' !== $configured && is_link( $configured );
			$is_regular   = $exists && ! $is_symlink && is_file( $configured );
			$real_file    = $is_regular ? realpath( $configured ) : false;
			$real_dir     = $is_regular ? realpath( dirname( $configured ) ) : false;
			$outside_root = false !== $real_file && false !== $site_root
				&& ! str_starts_with( $real_file, $site_root . DIRECTORY_SEPARATOR );
			$in_scratch   = false !== $real_file && false !== $scratch_root
				&& str_starts_with( $real_file, $scratch_root . DIRECTORY_SEPARATOR );
			$file_mode    = $is_regular ? sprintf( '%04o', fileperms( $configured ) & 0777 ) : null;
			$dir_mode     = false !== $real_dir ? sprintf( '%04o', fileperms( $real_dir ) & 0777 ) : null;
			$raw_bytes    = $is_regular ? (string) file_get_contents( $configured ) : '';
			$has_plaintext = false;
			foreach ( $tokens as $token ) {
				if ( str_contains( $raw_bytes, $token ) ) {
					$has_plaintext = true;
					break;
				}
			}
			$key_present = null !== ( new RAN\\Secrets\\SiteKeyStore() )->load( false );
			${GH_SECRETS_PHP}
			$profiles    = $secrets->credential_profiles( $gh_code );
			$summary     = array();
			foreach ( $profiles as $profile_id => $profile ) {
				if ( ! is_array( $profile ) ) {
					continue;
				}
				$summary[] = array(
					'id'         => (string) $profile_id,
					'label'      => is_string( $profile['label'] ?? null ) ? $profile['label'] : '',
					'kind'       => is_string( $profile['kind'] ?? null ) ? $profile['kind'] : '',
					'owner'      => is_string( $profile['configuration']['owner'] ?? null ) ? $profile['configuration']['owner'] : '',
					'configured' => ! empty( $profile['configured'] ),
				);
			}
			echo wp_json_encode( array(
				'constantConfigured'     => is_string( $configured ) && '' !== $configured,
				'isRegularFile'          => $is_regular,
				'isSymlink'              => $is_symlink,
				'outsideWebroot'         => $outside_root,
				'insideOwnedScratch'     => $in_scratch,
				'fileMode'               => $file_mode,
				'dirMode'                => $dir_mode,
				'fileBytes'              => strlen( $raw_bytes ),
				'containsPlaintextToken' => $has_plaintext,
				'keyPresent'             => $key_present,
				'profiles'               => $summary,
			) );
			`,
			{
				E2E_J05_SCRATCH_DIR: scratchDir,
			},
			{
				input: JSON.stringify({ forbiddenTokens }),
			}
		)
	);
}

/**
 * Verify in constant time that a stored GitHub credential secret inside
 * Booster's `SecretsFile` matches `expectedToken` and does not match
 * `previousToken`, without ever passing tokens via env/argv or printing them.
 *
 * @param {string} profileId     Saved credential profile ID.
 * @param {string} expectedToken Synthetic token expected to be stored.
 * @param {string} previousToken Synthetic token expected NOT to be stored.
 * @return {{ matchesExpected: boolean, matchesPrevious: boolean }} Boolean hash_equals comparison summary only.
 */
function verifyStoredCredentialSecret(profileId, expectedToken, previousToken) {
	return JSON.parse(
		wpEval(
			`
			$raw_stdin  = file_get_contents( 'php://stdin' );
			$payload    = is_string( $raw_stdin ) ? json_decode( $raw_stdin, true ) : null;
			$profile_id = is_array( $payload ) && is_string( $payload['profileId'] ?? null )
				? $payload['profileId']
				: '';
			$expected   = is_array( $payload ) && is_string( $payload['expectedToken'] ?? null )
				? $payload['expectedToken']
				: '';
			$previous   = is_array( $payload ) && is_string( $payload['previousToken'] ?? null )
				? $payload['previousToken']
				: '';
			if ( '' === $profile_id || '' === $expected || '' === $previous ) {
				throw new RuntimeException( 'Missing profile ID or comparison tokens for stored secret verification.' );
			}
			${GH_SECRETS_PHP}
			$material = $secrets->credential_material( $gh_code, $profile_id );
			$stored   = is_array( $material ) && is_string( $material['secret'] ?? null )
				? $material['secret']
				: '';
			echo wp_json_encode( array(
				'matchesExpected' => '' !== $stored && hash_equals( $stored, $expected ),
				'matchesPrevious' => '' !== $stored && hash_equals( $stored, $previous ),
			) );
			`,
			{},
			{
				input: JSON.stringify({
					profileId,
					expectedToken,
					previousToken,
				}),
			}
		)
	);
}

test.describe('J05: Provider Credentials & First-Run Secure Storage', () => {
	let storageSnapshot = null;
	let optionSnapshots = null;
	let preTestMaxActivityId = 0;
	let didArmCleanup = false;

	test.beforeEach(() => {
		storageSnapshot = null;
		optionSnapshots = null;
		preTestMaxActivityId = 0;
		didArmCleanup = false;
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

		storageSnapshot = null;
		optionSnapshots = null;
		didArmCleanup = false;
		preTestMaxActivityId = 0;

		const steps = [];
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
		await assertNoHorizontalOverflow(page, 'J05 GitHub overview initial');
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

		// Verify #1832: past UTC automatic removal date is rejected inline on expires_on before submission.
		const utcYesterday = new Date(
			Date.parse(`${utcToday}T00:00:00Z`) - 86_400_000
		)
			.toISOString()
			.slice(0, 10);
		await expiryInput.fill(utcYesterday);
		await saveButton.click();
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
		const savedRow = page
			.getByRole('row')
			.filter({ hasText: CREDENTIAL_LABEL_INITIAL });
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
		await savedRow
			.getByRole('button', { name: 'Validate', exact: true })
			.click();
		await expect(
			page.locator('.components-snackbar').filter({
				hasText: 'Repository credential validated successfully.',
			})
		).toBeVisible({ timeout: 15_000 });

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
		const rotatedRow = page
			.getByRole('row')
			.filter({ hasText: CREDENTIAL_LABEL_ROTATED });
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

		// Delete the synthetic credential via @wordpress/ui AlertDialog confirmation (#1296 revocation note).
		await rotatedRow
			.getByRole('link', { name: 'Delete', exact: true })
			.click();
		const deleteDialog = page.getByRole('alertdialog', {
			name: 'Delete repository credential?',
		});
		await expect(deleteDialog).toBeVisible();
		await expect(deleteDialog).toContainText(CREDENTIAL_LABEL_ROTATED);
		await expect(deleteDialog).toContainText(
			'Deleting removes the credential from Booster’s encrypted store on this site only. Revoke the token at the Git provider to invalidate it everywhere, including copies in backups.'
		);
		await expect(deleteDialog).toContainText(
			'Booster has verified that no managed package currently uses this credential.'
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
		await expect(
			page.getByRole('row').filter({ hasText: CREDENTIAL_LABEL_ROTATED })
		).toHaveCount(0, { timeout: 15_000 });

		await page.reload({ waitUntil: 'domcontentloaded' });
		await expect(
			page.getByRole('row').filter({ hasText: CREDENTIAL_LABEL_ROTATED })
		).toHaveCount(0);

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
		errors.assertClean();
	});

	const btn = (root, name) => root.getByRole('button', { name, exact: true });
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

		// 2. Replace credential from Install Theme return sets return_mode=replace, preserves relink, and keeps default access.
		const encId = encodeURIComponent(savedId);
		const replaceUrl = await submitReturn(
			`replace_credential=${encId}&require_secret=1&return_page=ran-booster-themes-create&return_repository=e2e-fixtures%2Fpublic-theme&return_relink=acme-theme`,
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
			`replace_credential=${encId}&require_secret=1&return_page=ran-booster-plugins-create`,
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
		const row = page.getByRole('row').filter({ hasText: 'E2E J05 Return' });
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

		// 2. Native save succeeds via PRG, stages delete confirm, surfaces lock refusal + Release, and deletes cleanly.
		await autoRm.uncheck();
		await fillSecretInput(
			ed.locator('#ran-booster-access-secret'),
			SYNTHETIC_TOKEN_INITIAL
		);
		await btn(ed, 'Save credential').click();
		const row = page.getByRole('row').filter({ hasText: 'E2E J05 Native' });
		await expect(row).toHaveCount(1);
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
});
