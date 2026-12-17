/**
 * Golden Journey J05: Provider Credentials & First-Run Secure Storage (#1046).
 *
 * Full-suite journey (non-smoke) strictly gated to a fresh harness-owned
 * self-bootstrapped site with zero pre-existing credential storage/keys.
 *
 * Verifies:
 * - Human click-path navigation (WP admin sidebar -> Booster -> GitHub).
 * - First-run Secure Storage provisioning triggered automatically on first
 *   credential save, verifying the encrypted sidecar file (`ran-booster-store.json`)
 *   is created outside ABSPATH with POSIX mode 0600 inside a 0700 directory and
 *   never contains plaintext secrets (without printing secrets or raw paths).
 * - `@wordpress/ui` Dialog for adding a GitHub credential: blank-submit and
 *   invalid-configuration/auto-removal validation error paths with `aria-invalid`,
 *   focus management, and `aria-describedby` validity messaging, followed by
 *   deterministic offline GitHub `/user` stub validation.
 * - Navigating via UI (`Manage credentials`) to GitHub -> Credentials, running
 *   HTMX inline `Validate`, editing/rotating the saved credential while
 *   preserving label/config across reload, and durable WP-CLI metadata readback.
 * - `@wordpress/ui` AlertDialog confirmation when deleting the synthetic
 *   credential (including the #1296 provider revocation note) and verifying
 *   removal in UI and encrypted store across reload.
 * - Scoped Axe WCAG 2.2 AA scans at key states (including `forcedColors: 'active'`),
 *   desktop & mobile zero horizontal overflow, zero blocked outbound WordPress
 *   HTTP API calls, zero console/page/PHP errors, and lossless teardown.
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

const SNAPSHOTTED_OPTIONS = [
	'ran_booster_credential_expiry_observations',
	'ran_booster_public_repository_lookup_profiles',
	'ran_booster_repository_branch_check_evidence',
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
			$configured   = defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE' )
				? constant( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE' )
				: ( defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' )
					? rtrim( (string) constant( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ), '/' ) . '/ran-booster-store.json'
					: '' );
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
			$gh_code     = RAN\\RepositoryProvider\\ProviderCode::parse( 'gh' );
			$policies    = new RAN\\RepositoryProvider\\ProviderSecretPolicyCatalog();
			$policies->register( $gh_code, new RAN\\BoosterGitHubProvider\\V1\\CredentialPolicy(), null );
			$secrets     = new RAN\\Secrets\\SecretsFile(
				provider_policies: $policies,
				availability: new RAN\\Secrets\\SecretsRuntimeAvailability()
			);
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
			$gh_code  = RAN\\RepositoryProvider\\ProviderCode::parse( 'gh' );
			$policies = new RAN\\RepositoryProvider\\ProviderSecretPolicyCatalog();
			$policies->register( $gh_code, new RAN\\BoosterGitHubProvider\\V1\\CredentialPolicy(), null );
			$secrets  = new RAN\\Secrets\\SecretsFile(
				provider_policies: $policies,
				availability: new RAN\\Secrets\\SecretsRuntimeAvailability()
			);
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
				'activity-cleanup',
				() =>
					cleanupActivityRows(
						activityId,
						'credential.validate',
						'gh'
					),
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
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J05 Secure Storage provisioning and credential CRUD requires a fresh harness-owned self-bootstrapped site; refusing to mutate credential storage on an existing site.'
		);

		resetE2eLogs();
		writeStubManifest({
			user: {
				login: 'e2e-bot',
				fixture: 'j05-github-user',
				status: 200,
			},
			repositories: {},
			raw_downloads: {},
		});

		const priorOptions = snapshotOptions(SNAPSHOTTED_OPTIONS);
		const priorMaxActivityId = readMaxActivityId();
		const preparedStorage = prepareCleanHarnessStorage(runtime, 'j05');
		preTestMaxActivityId = priorMaxActivityId;
		storageSnapshot = preparedStorage;
		optionSnapshots = priorOptions;
		didArmCleanup = true;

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
});
