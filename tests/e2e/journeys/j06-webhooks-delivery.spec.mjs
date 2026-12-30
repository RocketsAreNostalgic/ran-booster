/**
 * Golden Journey J06: Webhooks, Signing Secrets & Delivery (#1046).
 *
 * Full-suite journey (non-smoke) plus a dedicated `@nojs` native-PRG variant.
 * Both variants provision encrypted Secure Storage, mutate signing secrets,
 * seed disposable fixture plugins, and record webhook/deployment state, so both
 * are strictly gated to a fresh harness-owned self-bootstrapped site
 * (`isHarnessOwnedSite(runtime)`).
 *
 * Verifies:
 * - Webhook signing-secret CRUD on GitHub -> Webhook secrets: `Not used` badge
 *   for a Releases-only repository secret, covered-repository link for a Branch
 *   repository secret, encrypted 0600 sidecar with zero plaintext secrets (via
 *   `php://stdin` JSON checks), `fillSecretInput`, and `assertSecretInputEmpty`
 *   on edit/rotation.
 * - Repository webhook management (`Set up`, `Validate`, `Remove`) against
 *   deterministic loopback `provider-stub-router.php` `/hooks` endpoints.
 * - Real HMAC-SHA256 signed GitHub `ping` and `push` HTTP POST deliveries to
 *   Booster's REST webhook endpoint: invalid-signature 401 rejection, signed
 *   `ping` 200 verification (`WebhookStateStore` + live UI verification), signed
 *   `push` 202 admission, duplicate delivery 202 idempotency, conflicting
 *   delivery 409 rejection, explicit `wp cron event run` execution
 *   (`DISABLE_WP_CRON=true` contract), and durable v2.0.0 disk + Activity
 *   readback.
 * - Single-`Escape` dialog cancellation with trigger focus return before
 *   confirmed removal of both the repository webhook and signing secret.
 * - Scoped Axe WCAG 2.2 AA scans (`RAN_E2E_AXE_MODE=enforce`), desktop & mobile
 *   zero horizontal overflow, zero blocked outbound WordPress HTTP API calls,
 *   zero console/page/PHP errors, and strict `javaScriptEnabled: false` `@nojs`
 *   PRG create + server-rendered delete confirmation parity.
 */

import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import {
	assertHeadingHierarchy,
	assertNoHorizontalOverflow,
	assertShellComputedParity,
	VIEWPORTS,
} from '../helpers/geometry.mjs';
import {
	assertSecretInputEmpty,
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
	assertCrossHostArchiveRedirect,
	assertOwnedFixtureFilePath,
	assertSanitizedStubJournal,
	buildStubRepository,
	cleanupOwnedActivity,
	cleanupOwnedPlugins,
	inspectEncryptedStorePosture,
	mutateOwnedState,
	postSignedGitHubWebhook,
	readMaxDeploymentAttemptId,
	readPluginState,
	seedOwnedPlugins,
	verifyStoredSecret,
} from '../helpers/journey-fixtures.mjs';
import {
	assertNoPhpErrors,
	assertZeroBlockedOutbound,
	capturePhpLogOffset,
	loginAsAdmin,
	navigateToBoosterSection,
	readE2eLogs,
	resetE2eLogs,
	trackBrowserErrors,
	wpEval,
	writeStubManifest,
} from '../helpers/session.mjs';
import {
	isHarnessOwnedSite,
	readRuntimeState,
	runWpCli,
} from '../helpers/wp-env.mjs';

const BRANCH_SLUG = 'e2e-j06-branch-plugin';
const BRANCH_NAME = 'E2E J06 Branch Plugin';
const BRANCH_REPO = `e2e-fixtures/${BRANCH_SLUG}`;
const BRANCH_REPO_ID = '906101';

const RELEASE_SLUG = 'e2e-j06-release-plugin';
const RELEASE_NAME = 'E2E J06 Release Plugin';
const RELEASE_REPO = `e2e-fixtures/${RELEASE_SLUG}`;
const RELEASE_REPO_ID = '906102';

const CREDENTIAL_LABEL = 'E2E J06 Webhook Manager';
const CREDENTIAL_OWNER = 'e2e-fixtures';
const SYNTHETIC_PAT = `${'github_pat_'}${'j06a'.repeat(10)}`;

const UNUSED_SECRET_LABEL = 'E2E J06 Unused Release Secret';
const BRANCH_SECRET_LABEL = 'E2E J06 Branch Signing Secret';
const NOJS_SECRET_LABEL = 'E2E J06 NoJS Signing Secret';

const SYNTHETIC_SECRET_UNUSED = `${'e2e_j06_unused_'}${'a1b2'.repeat(8)}`;
const SYNTHETIC_SECRET_INITIAL = `${'e2e_j06_branch_'}${'c3d4'.repeat(8)}`;
const SYNTHETIC_SECRET_ROTATED = `${'e2e_j06_rotate_'}${'e5f6'.repeat(8)}`;
const SYNTHETIC_SECRET_NOJS = `${'e2e_j06_nojswh_'}${'1234'.repeat(8)}`;

const INITIAL_SHA = '1'.repeat(40);
const PUSHED_SHA = '2'.repeat(40);
const PUBLIC_CALLBACK_ORIGIN = 'https://booster-e2e.example.com';

const SNAPSHOTTED_OPTIONS = [
	'ran_booster_assisted_hooks_installations',
	'ran_e2e_webhook_public_origin',
	'ran_booster_credential_expiry_observations',
	'ran_booster_public_repository_lookup_profiles',
	'ran_booster_repository_branch_check_evidence',
];

const J06_SLUG_PATTERN = '/\\Ae2e-j06-[a-z0-9-]+\\z/';

function seedJ06Fixtures(runtime, { includeReleaseFixture = true } = {}) {
	const v1ZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${BRANCH_SLUG}-v1.zip`),
		'J06 fixture write'
	);
	const v2ZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${BRANCH_SLUG}-v2.zip`),
		'J06 fixture write'
	);
	const hooksStatePath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, 'j06-hooks-state.json'),
		'J06 fixture write'
	);
	fs.rmSync(hooksStatePath, { force: true });

	const plugins = [
		{
			slug: BRANCH_SLUG,
			name: BRANCH_NAME,
			repo: BRANCH_REPO,
			description: 'Seeded J06 fixture',
			managedRow: {
				repository: BRANCH_REPO,
				providerRepositoryId: BRANCH_REPO_ID,
				deploymentPolicy: 'automatic',
			},
		},
	];
	if (includeReleaseFixture) {
		plugins.push({
			slug: RELEASE_SLUG,
			name: RELEASE_NAME,
			repo: RELEASE_REPO,
			description: 'Seeded J06 fixture',
			managedRow: {
				repository: RELEASE_REPO,
				providerRepositoryId: RELEASE_REPO_ID,
				deploymentPolicy: 'manual',
			},
		});
	}

	seedOwnedPlugins(runtime, {
		slugPattern: J06_SLUG_PATTERN,
		plugins,
		zips: [
			{
				path: v1ZipPath,
				entryPath: `${BRANCH_SLUG}-1111111/${BRANCH_SLUG}.php`,
				name: BRANCH_NAME,
				repo: BRANCH_REPO,
				version: '1.0.0',
				description: 'Initial branch build',
			},
			{
				path: v2ZipPath,
				entryPath: `${BRANCH_SLUG}-2222222/${BRANCH_SLUG}.php`,
				name: BRANCH_NAME,
				repo: BRANCH_REPO,
				version: '2.0.0',
				description: 'Webhook pushed branch build',
			},
		],
	});

	return { v1ZipPath, v2ZipPath, hooksStatePath };
}

function writeJ06StubManifest(
	runtime,
	{ hooksStatePath, branchSha, branchZipPath, includeReleaseFixture = true }
) {
	const repositories = {
		[BRANCH_REPO]: buildStubRepository({
			id: BRANCH_REPO_ID,
			slug: BRANCH_SLUG,
			repo: BRANCH_REPO,
			branches: { main: { sha: branchSha, zip_path: branchZipPath } },
		}),
	};
	if (includeReleaseFixture) {
		repositories[RELEASE_REPO] = buildStubRepository({
			id: RELEASE_REPO_ID,
			slug: RELEASE_SLUG,
			repo: RELEASE_REPO,
			branches: { main: { sha: '3'.repeat(40) } },
		});
	}

	writeStubManifest(
		{
			user: {
				login: 'e2e-bot',
				fixture: 'j06-github-user',
				status: 200,
			},
			hooks_state_file: hooksStatePath,
			repositories,
			raw_downloads: {},
		},
		runtime
	);
}

function cleanupJ06Fixtures(runtime, minAttemptId) {
	cleanupOwnedPlugins(
		runtime,
		{
			slugPattern: J06_SLUG_PATTERN,
			slugs: [BRANCH_SLUG, RELEASE_SLUG],
			minAttemptId,
			webhookDeliveryPrefix: 'e2e-j06-%',
			clearWakeupCron: true,
		},
		{
			zipPaths: [path.join(runtime.fixturesDir, 'j06-hooks-state.json')],
			label: 'J06',
		}
	);
}

/**
 * Read the pre-save `credential.validate` Activity context hash
 * (`credential_context($provider, null)`) at the current branch-check evidence
 * generation before saving a new credential.
 *
 * New credentials are pre-validated in memory before acquiring the lock,
 * assigning a profile ID, or bumping provider branch-check generation, so the
 * resulting `credential.validate` Activity row carries this pre-save context
 * hash rather than the post-save profile context.
 *
 * @param {Object} runtime      Pinned owned runtime descriptor.
 * @param {string} providerCode Provider code (for example `'gh'`).
 * @return {string} 64-character SHA-256 Activity context hash.
 */
function readPreSaveCredentialActivityContext(runtime, providerCode) {
	const context = wpEval(
		`
		$evidence = new RAN\\Deployment\\RepositoryBranchCheckEvidenceStore();
		echo $evidence->credential_context( (string) getenv( 'E2E_J06_PROVIDER' ), null );
		`,
		{ E2E_J06_PROVIDER: providerCode },
		{ runtime }
	).trim();
	if (!/^[a-f0-9]{64}$/.test(context)) {
		throw new Error(
			`Expected 64-character SHA-256 pre-save credential Activity context, got: ${JSON.stringify(context)}`
		);
	}
	return context;
}

/**
 * Resolve exact J06 `credential.validate` Activity row IDs and credential
 * context hashes for the saved GitHub credential profile matching
 * `credentialLabel` (plus its pre-save `pre_validate_secret` context hash when
 * provided), never matching unrelated `'gh'` credentials.
 *
 * @param {Object} runtime             Pinned owned runtime descriptor.
 * @param {number} minActivityId       Exclusive pre-save max Activity row ID.
 * @param {string} credentialLabel     Exact J06 credential profile label.
 * @param {string} [preSaveContext=''] Exact pre-save Activity context hash captured before saving a new credential.
 * @return {{ profileContexts: string[], credentialContexts: string[], activityIds: number[] }} Attributable saved-profile contexts, all credential contexts, and Activity row IDs.
 */
function captureJ06CredentialActivityAttribution(
	runtime,
	minActivityId,
	credentialLabel,
	preSaveContext = ''
) {
	return JSON.parse(
		wpEval(
			`
			global $wpdb;
			$label            = (string) getenv( 'E2E_J06_CREDENTIAL_LABEL' );
			$min_id           = (int) getenv( 'E2E_J06_MIN_ACTIVITY_ID' );
			$pre_save_context = trim( (string) getenv( 'E2E_J06_PRE_SAVE_CONTEXT' ) );
			$gh_code          = RAN\\RepositoryProvider\\ProviderCode::parse( 'gh' );
			$policies         = new RAN\\RepositoryProvider\\ProviderSecretPolicyCatalog();
			$policies->register( $gh_code, new RAN\\BoosterGitHubProvider\\V1\\CredentialPolicy(), new RAN\\BoosterGitHubProvider\\V1\\WebhookPolicy() );
			$secrets          = new RAN\\Secrets\\SecretsFile(
				provider_policies: $policies,
				availability: new RAN\\Secrets\\SecretsRuntimeAvailability()
			);
			$evidence         = new RAN\\Deployment\\RepositoryBranchCheckEvidenceStore();
			$profile_contexts = array();
			foreach ( $secrets->credential_profiles( $gh_code ) as $profile_id => $profile ) {
				if ( is_array( $profile ) && (string) ( $profile['label'] ?? '' ) === $label ) {
					$profile_contexts[] = $evidence->credential_context( 'gh', (string) $profile_id );
				}
			}
			$profile_contexts = array_values( array_unique( $profile_contexts ) );
			$contexts         = $profile_contexts;
			if ( '' !== $pre_save_context ) {
				$contexts[] = $pre_save_context;
			}
			$contexts       = array_values( array_unique( $contexts ) );
			$activity_ids   = array();
			$activity_table = $wpdb->prefix . RAN\\Activity\\ActivityStore::TABLE_SUFFIX;
			if ( array() !== $contexts && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $activity_table ) ) === $activity_table ) {
				foreach ( $contexts as $context ) {
					$ids = $wpdb->get_col(
						$wpdb->prepare(
							"SELECT id FROM {$activity_table} WHERE id > %d AND operation = 'credential.validate' AND subject_identity = 'gh' AND context = %s ORDER BY id ASC",
							$min_id,
							$context
						)
					);
					foreach ( is_array( $ids ) ? $ids : array() as $id ) {
						$int_id = (int) $id;
						if ( $int_id > $min_id ) {
							$activity_ids[] = $int_id;
						}
					}
				}
			}
			echo wp_json_encode( array(
				'profileContexts'    => $profile_contexts,
				'credentialContexts' => $contexts,
				'activityIds'        => array_values( array_unique( $activity_ids ) ),
			) );
			`,
			{
				E2E_J06_CREDENTIAL_LABEL: credentialLabel,
				E2E_J06_MIN_ACTIVITY_ID: String(minActivityId),
				E2E_J06_PRE_SAVE_CONTEXT: preSaveContext,
			},
			{ runtime }
		)
	);
}

/**
 * Clean strictly J06-attributable Activity rows bounded by `minActivityId`:
 * - J06 fixture repository-scoped rows (`webhook.upsert`, `webhook.check`,
 *   `webhook.ping`, `webhook.remove`, `webhook.delete`, `webhook.push`, `update`)
 * - J06 credential-profile-context-matched `credential.validate` rows
 * - Exact recorded J06 `credential.validate` Activity IDs
 *
 * Unrelated rows (including unrelated `'gh'` provider rows) are never deleted
 * and never flagged by the scoped zero-leftover assertion.
 *
 * @param {Object}   runtime                                 Pinned owned runtime descriptor.
 * @param {number}   minActivityId                           Exclusive pre-test max Activity row ID.
 * @param {Object}   [ownedActivityState]                    Recorded J06-attributable Activity ownership state.
 * @param {number[]} [ownedActivityState.activityIds]        Exact Activity row IDs created by J06 credential validation.
 * @param {string[]} [ownedActivityState.credentialContexts] Exact J06 credential context hashes.
 */
function cleanupJ06ActivityRows(
	runtime,
	minActivityId,
	ownedActivityState = {}
) {
	const recordedIds = Array.isArray(ownedActivityState.activityIds)
		? [
				...new Set(
					ownedActivityState.activityIds
						.map((id) => Number(id))
						.filter(
							(id) => Number.isInteger(id) && id > minActivityId
						)
				),
			]
		: [];
	const recordedContexts = Array.isArray(
		ownedActivityState.credentialContexts
	)
		? [
				...new Set(
					ownedActivityState.credentialContexts.filter(
						(ctx) => typeof ctx === 'string' && ctx !== ''
					)
				),
			]
		: [];
	cleanupOwnedActivity(
		runtime,
		{
			minActivityId,
			rules: [
				{
					operations: [
						'webhook.upsert',
						'webhook.check',
						'webhook.ping',
						'webhook.remove',
						'webhook.delete',
					],
					subjects: [`gh:${BRANCH_REPO_ID}`, `gh:${RELEASE_REPO_ID}`],
				},
				{
					operations: ['webhook.push'],
					subjects: [BRANCH_REPO, RELEASE_REPO],
				},
				{
					operations: ['update'],
					subjects: [
						`${BRANCH_SLUG}/${BRANCH_SLUG}.php`,
						`${RELEASE_SLUG}/${RELEASE_SLUG}.php`,
					],
				},
			],
			credentialLabel: CREDENTIAL_LABEL,
			credentialContexts: recordedContexts,
			exactCredentialActivityIds: recordedIds,
		},
		'J06'
	);
}

function inspectWebhookStorePosture(runtime, forbiddenTokens) {
	return inspectEncryptedStorePosture(runtime.scratchDir, forbiddenTokens, {
		runtime,
	});
}

function verifyStoredWebhookSecret(
	runtime,
	profileId,
	expectedSecret,
	previousSecret = null
) {
	return verifyStoredSecret(
		'webhook',
		profileId,
		expectedSecret,
		previousSecret,
		{ runtime }
	);
}

function readWebhookStateRecord(runtime, repositoryId) {
	return JSON.parse(
		wpEval(
			`
			$store  = new RAN\\Webhook\\WebhookStateStore();
			$record = $store->find( 'gh', (string) getenv( 'E2E_J06_REPO_ID' ) );
			echo wp_json_encode( $record );
			`,
			{ E2E_J06_REPO_ID: repositoryId },
			{ runtime }
		)
	);
}

function readWebhookActivitySince(runtime, minActivityId, repositoryId) {
	return JSON.parse(
		wpEval(
			`
			global $wpdb;
			$activity_table = $wpdb->prefix . RAN\\Activity\\ActivityStore::TABLE_SUFFIX;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $activity_table ) ) !== $activity_table ) {
				echo '[]';
				return;
			}
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, operation, status, subject_identity FROM {$activity_table} WHERE id > %d AND subject_identity = %s ORDER BY id ASC",
					(int) getenv( 'E2E_J06_MIN_ACTIVITY_ID' ),
					'gh:' . (string) getenv( 'E2E_J06_REPO_ID' )
				),
				ARRAY_A
			);
			echo wp_json_encode( is_array( $rows ) ? $rows : array() );
			`,
			{
				E2E_J06_MIN_ACTIVITY_ID: String(minActivityId),
				E2E_J06_REPO_ID: repositoryId,
			},
			{ runtime }
		)
	);
}

/**
 * Open a confirmation AlertDialog from `trigger`, optionally scan it with Axe,
 * verify single-`Escape` cancellation returns focus to `trigger`, then reopen
 * and confirm the action.
 *
 * @param {import('@playwright/test').Page}    page        Active Playwright page.
 * @param {import('@playwright/test').Locator} trigger     Trigger button that opens the AlertDialog.
 * @param {string}                             confirmName Exact confirm button label inside the AlertDialog.
 * @param {string|null}                        [axeState]  Optional Axe state label to scan while open.
 * @return {Promise<void>} Resolves once the confirmed dialog closes.
 */
async function confirmAlertDialogAfterEscapeCancel(
	page,
	trigger,
	confirmName,
	axeState = null
) {
	await trigger.click();
	const dialog = page.getByRole('alertdialog');
	await expect(dialog).toBeVisible();
	if (axeState) {
		await scanBoosterAccessibility(page, {
			journey: 'J06',
			state: axeState,
			media: 'default',
		});
	}
	await page.keyboard.press('Escape');
	await expect(dialog).toHaveCount(0);
	await expect(trigger).toBeFocused();

	await trigger.click();
	await expect(dialog).toBeVisible();
	await dialog
		.getByRole('button', { name: confirmName, exact: true })
		.click();
	await expect(dialog).toHaveCount(0, { timeout: 15_000 });
}

test.describe('J06: Webhooks, Signing Secrets & Delivery', () => {
	test('manages signing secrets, repository webhook lifecycle, signed ping/push delivery + cron update, and clean removal @smoke', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J06 mutates Secure Storage, signing secrets, fixture plugins, webhook state, and cron deployments; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			resetE2eLogs(runtime);

			const priorOptions = snapshotOptions(SNAPSHOTTED_OPTIONS, {
				runtime,
			});
			teardownSteps.push([
				'options-restore',
				() => restoreOptions(priorOptions, { runtime }),
			]);

			const preTestMaxActivityId = readMaxActivityId({ runtime });
			const ownedActivityState = {
				activityIds: [],
				credentialContexts: [],
			};

			const preparedStorage = prepareCleanHarnessStorage(runtime, 'j06');
			teardownSteps.push([
				'harness-storage-restore',
				() => restoreHarnessStorage(preparedStorage),
			]);
			teardownSteps.push([
				'j06-activity-cleanup',
				() =>
					cleanupJ06ActivityRows(
						runtime,
						preTestMaxActivityId,
						ownedActivityState
					),
			]);

			const priorMaxAttemptId = readMaxDeploymentAttemptId(runtime);
			teardownSteps.push([
				'j06-fixtures-cleanup',
				() => cleanupJ06Fixtures(runtime, priorMaxAttemptId),
			]);
			const fixtures = seedJ06Fixtures(runtime, {
				includeReleaseFixture: true,
			});
			writeJ06StubManifest(runtime, {
				hooksStatePath: fixtures.hooksStatePath,
				branchSha: INITIAL_SHA,
				branchZipPath: fixtures.v1ZipPath,
				includeReleaseFixture: true,
			});

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			const allSyntheticSecrets = [
				SYNTHETIC_PAT,
				SYNTHETIC_SECRET_UNUSED,
				SYNTHETIC_SECRET_INITIAL,
				SYNTHETIC_SECRET_ROTATED,
			];

			// 1. Login and provision Secure Storage + a GitHub credential profile via UI.
			await loginAsAdmin(page, runtime);
			await navigateToBoosterSection(page, 'GitHub');

			await page
				.getByRole('link', { name: 'Add credential', exact: true })
				.first()
				.click();
			const credentialDialog = page.getByRole('dialog', {
				name: 'Add GitHub repository credential',
			});
			await expect(credentialDialog).toBeVisible();
			await credentialDialog
				.getByLabel('Label (required)')
				.fill(CREDENTIAL_LABEL);
			await credentialDialog
				.getByLabel('Credential type')
				.selectOption('fine-grained');
			await credentialDialog
				.getByLabel('Resource owner (required)')
				.fill(CREDENTIAL_OWNER);
			await fillSecretInput(
				credentialDialog.getByLabel('Personal access token'),
				SYNTHETIC_PAT
			);
			const preCredentialSaveActivityId = readMaxActivityId({ runtime });
			const preCredentialSaveContext =
				readPreSaveCredentialActivityContext(runtime, 'gh');
			ownedActivityState.credentialContexts.push(
				preCredentialSaveContext
			);
			await credentialDialog
				.getByRole('button', { name: 'Save credential', exact: true })
				.click();
			await expect(credentialDialog).toHaveCount(0, { timeout: 20_000 });
			await expect(
				page.getByText(/Encrypted storage created\./).first()
			).toBeVisible({ timeout: 15_000 });
			const credentialAttribution =
				captureJ06CredentialActivityAttribution(
					runtime,
					preCredentialSaveActivityId,
					CREDENTIAL_LABEL,
					preCredentialSaveContext
				);
			ownedActivityState.credentialContexts.push(
				...credentialAttribution.credentialContexts
			);
			ownedActivityState.activityIds.push(
				...credentialAttribution.activityIds
			);
			expect(
				credentialAttribution.profileContexts.length
			).toBeGreaterThan(0);
			expect(credentialAttribution.activityIds.length).toBeGreaterThan(0);

			// 2. Navigate to Push-to-Deploy and observe initial localhost readiness posture.
			await page
				.getByRole('navigation', {
					name: 'Repository integration views',
				})
				.getByRole('link', { name: 'Push-to-Deploy', exact: true })
				.click();
			await expect(
				page.getByText('Push-to-Deploy is not ready.').first()
			).toBeVisible({ timeout: 15_000 });
			await expect(
				page.getByText('Not ready for Git provider delivery').first()
			).toBeVisible();
			await assertNoHorizontalOverflow(
				page,
				'J06 push-to-deploy localhost initial'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J06',
				state: 'push-to-deploy-localhost-initial',
				media: 'default',
			});

			// 3. Create a signing secret for the secondary repo, switch that repo to Releases so the secret becomes `Not used`, and verify sidecar encryption.
			await page
				.getByRole('link', { name: 'Add webhook secret', exact: true })
				.first()
				.click();
			const addWebhookDialog = page.getByRole('dialog', {
				name: 'Add webhook secret',
			});
			await expect(addWebhookDialog).toBeVisible();
			await scanBoosterAccessibility(page, {
				journey: 'J06',
				state: 'webhook-secret-add-dialog',
				media: 'default',
			});

			await addWebhookDialog
				.getByLabel('Label (required)')
				.fill(UNUSED_SECRET_LABEL);
			await addWebhookDialog
				.getByRole('combobox', { name: 'Scope' })
				.selectOption('repository');
			await addWebhookDialog
				.locator('#ran-booster-webhook-target')
				.selectOption(RELEASE_REPO);
			await fillSecretInput(
				addWebhookDialog.locator('#ran-booster-webhook-secret'),
				SYNTHETIC_SECRET_UNUSED
			);
			await addWebhookDialog
				.getByRole('button', {
					name: 'Save webhook secret',
					exact: true,
				})
				.click();
			await expect(addWebhookDialog).toHaveCount(0, { timeout: 15_000 });

			// Switch the secondary package to Releases so its signing secret transitions to `Not used`.
			mutateOwnedState(runtime, {
				packageUpdate: {
					package: `${RELEASE_SLUG}/${RELEASE_SLUG}.php`,
					updates: { source: 'release_asset' },
				},
			});

			await page
				.getByRole('link', {
					name: 'Manage webhook secrets',
					exact: true,
				})
				.first()
				.click();
			await expect(
				page.getByRole('heading', { name: 'Webhook secrets', level: 2 })
			).toBeVisible();

			const unusedRow = page
				.getByRole('row')
				.filter({ hasText: UNUSED_SECRET_LABEL });
			await expect(unusedRow).toHaveCount(1);
			await expect(unusedRow).toContainText('Not used');
			await assertNoHorizontalOverflow(page, 'J06 webhook secrets table');
			await assertHeadingHierarchy(page, 'J06 webhook secrets table');
			await assertShellComputedParity(page, 'J06 webhook secrets table');
			await scanBoosterAccessibility(page, {
				journey: 'J06',
				state: 'webhook-secrets-list-not-used',
				media: 'default',
			});

			const unusedStore = inspectWebhookStorePosture(
				runtime,
				allSyntheticSecrets
			);
			expect(unusedStore.isRegularFile).toBe(true);
			expect(unusedStore.outsideWebroot).toBe(true);
			expect(unusedStore.fileMode).toBe('0600');
			expect(unusedStore.dirMode).toBe('0700');
			expect(unusedStore.containsPlaintextToken).toBe(false);
			expect(unusedStore.webhookProfiles).toHaveLength(1);
			expect(
				verifyStoredWebhookSecret(
					runtime,
					unusedStore.webhookProfiles[0].id,
					SYNTHETIC_SECRET_UNUSED
				).matchesExpected
			).toBe(true);

			// Delete unused secret: verify single-Escape dismissal + focus return, then confirm delete.
			const unusedDeleteTrigger = unusedRow.getByRole('button', {
				name: 'Delete',
				exact: true,
			});
			await confirmAlertDialogAfterEscapeCancel(
				page,
				unusedDeleteTrigger,
				'Delete',
				'webhook-secret-delete-alertdialog'
			);
			await expect(
				page.getByRole('row').filter({ hasText: UNUSED_SECRET_LABEL })
			).toHaveCount(0, { timeout: 15_000 });

			// 4. Create signing secret for Branch-tracked repo, verify blank secret on Edit, and rotate it.
			await page
				.getByRole('link', { name: 'Add webhook secret', exact: true })
				.first()
				.click();
			await expect(addWebhookDialog).toBeVisible();
			await addWebhookDialog
				.getByLabel('Label (required)')
				.fill(BRANCH_SECRET_LABEL);
			await addWebhookDialog
				.getByRole('combobox', { name: 'Scope' })
				.selectOption('repository');
			await addWebhookDialog
				.locator('#ran-booster-webhook-target')
				.selectOption(BRANCH_REPO);
			await fillSecretInput(
				addWebhookDialog.locator('#ran-booster-webhook-secret'),
				SYNTHETIC_SECRET_INITIAL
			);
			await addWebhookDialog
				.getByRole('button', {
					name: 'Save webhook secret',
					exact: true,
				})
				.click();
			await expect(addWebhookDialog).toHaveCount(0, { timeout: 15_000 });

			const branchSecretRow = page
				.getByRole('row')
				.filter({ hasText: BRANCH_SECRET_LABEL });
			await expect(branchSecretRow).toHaveCount(1);
			await expect(branchSecretRow).toContainText(BRANCH_REPO);

			await branchSecretRow
				.getByRole('link', { name: 'Edit', exact: true })
				.click();
			const editWebhookDialog = page.getByRole('dialog', {
				name: 'Edit webhook secret',
			});
			await expect(editWebhookDialog).toBeVisible();
			await assertSecretInputEmpty(
				page,
				'[role="dialog"] input#ran-booster-webhook-secret'
			);
			await fillSecretInput(
				editWebhookDialog.locator('#ran-booster-webhook-secret'),
				SYNTHETIC_SECRET_ROTATED
			);
			await editWebhookDialog
				.getByRole('button', {
					name: 'Save webhook secret',
					exact: true,
				})
				.click();
			await expect(editWebhookDialog).toHaveCount(0, { timeout: 15_000 });

			const postRotateStore = inspectWebhookStorePosture(
				runtime,
				allSyntheticSecrets
			);
			expect(postRotateStore.containsPlaintextToken).toBe(false);
			expect(postRotateStore.webhookProfiles).toHaveLength(1);
			const branchSecretId = postRotateStore.webhookProfiles[0].id;
			const secretRotationCheck = verifyStoredWebhookSecret(
				runtime,
				branchSecretId,
				SYNTHETIC_SECRET_ROTATED,
				SYNTHETIC_SECRET_INITIAL
			);
			expect(secretRotationCheck.matchesExpected).toBe(true);
			expect(secretRotationCheck.matchesPrevious).toBe(false);

			// 5. Enable public HTTPS callback origin to exercise real RepositoryWebhookLifecycle Set up + Validate.
			mutateOwnedState(runtime, {
				setOptions: {
					ran_e2e_webhook_public_origin: PUBLIC_CALLBACK_ORIGIN,
				},
			});

			await branchSecretRow
				.getByRole('link', { name: BRANCH_REPO, exact: true })
				.click();
			await expect(
				page.getByRole('heading', { name: BRANCH_REPO })
			).toBeVisible();
			await expect(
				page.getByText(
					'No signed delivery recorded yet. Set up or Validate to test delivery.'
				)
			).toBeVisible();

			const credentialOptionLabel = `${CREDENTIAL_LABEL} (fine-grained)`;
			const credentialSelect = page.getByLabel(
				'Management credential (required)'
			);
			await expect(credentialSelect).toBeEnabled();
			await credentialSelect.selectOption({
				label: credentialOptionLabel,
			});

			const webhookProfileSelect = page.getByLabel('Webhook secret', {
				exact: true,
			});
			await webhookProfileSelect.selectOption(branchSecretId);

			await assertNoHorizontalOverflow(
				page,
				'J06 repository webhook management ready'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J06',
				state: 'repository-webhook-management-ready',
				media: 'default',
			});

			const setupButton = page.getByRole('button', {
				name: 'Set up',
				exact: true,
			});
			await expect(setupButton).toBeEnabled();
			await setupButton.click();
			await expect(
				page.getByText(/Webhook set up\./i).first()
			).toBeVisible({
				timeout: 15_000,
			});

			await credentialSelect.selectOption({
				label: credentialOptionLabel,
			});
			const validateButton = page.getByRole('button', {
				name: 'Validate',
				exact: true,
			});
			await expect(validateButton).toBeEnabled();

			// Snapshot stub journal + Activity boundary immediately before clicking
			// Validate so we prove Validate itself triggered a fresh GET check AND
			// a subsequent POST /hooks/{id}/pings.
			const preValidateStubCount = readE2eLogs(runtime).stub.length;
			const preValidateActivityId = readMaxActivityId({ runtime });

			await validateButton.click();
			await expect
				.poll(
					() => {
						const entries =
							readE2eLogs(runtime).stub.slice(
								preValidateStubCount
							);
						const checkIndex = entries.findIndex(
							(entry) =>
								entry.method === 'GET' &&
								entry.endpoint === 'hooks_list' &&
								entry.fixture === BRANCH_REPO &&
								entry.status === 200
						);
						const pingIndex = entries.findIndex(
							(entry, index) =>
								index > checkIndex &&
								entry.method === 'POST' &&
								entry.endpoint === 'hook_ping' &&
								entry.fixture === BRANCH_REPO &&
								entry.status === 204
						);
						return checkIndex >= 0 && pingIndex > checkIndex;
					},
					{
						timeout: 15_000,
						message:
							'Expected Validate to execute a fresh GET hook check followed by a fresh POST /hooks/{id}/pings.',
					}
				)
				.toBe(true);
			await expect(
				page
					.getByText(
						/Listening for webhook delivery|GitHub accepted the ping|Waiting for/i
					)
					.first()
			).toBeVisible({ timeout: 15_000 });

			const validateActivity = readWebhookActivitySince(
				runtime,
				preValidateActivityId,
				BRANCH_REPO_ID
			);
			const checkRow = validateActivity.find(
				(row) => row.operation === 'webhook.check'
			);
			const pingRow = validateActivity.find(
				(row) => row.operation === 'webhook.ping'
			);
			expect(checkRow?.status).toBe('succeeded');
			expect(pingRow?.status).toBe('succeeded');
			expect(Number(pingRow?.id)).toBeGreaterThan(Number(checkRow?.id));

			const pingResult = await postSignedGitHubWebhook(runtime.baseUrl, {
				event: 'ping',
				deliveryId: 'e2e-j06-ping-1',
				payload: {
					zen: 'Keep it logically awesome.',
					hook_id: 5001,
					repository: {
						id: Number(BRANCH_REPO_ID),
						full_name: BRANCH_REPO,
					},
				},
				secret: SYNTHETIC_SECRET_ROTATED,
			});
			expect(pingResult.status).toBe(200);
			expect(pingResult.body.message).toBe('Webhook verified.');

			const postPingState = readWebhookStateRecord(
				runtime,
				BRANCH_REPO_ID
			);
			expect(postPingState?.last_verified_at).toBeTruthy();
			expect(postPingState?.last_verified_secret_id).toBe(branchSecretId);

			await page.reload({ waitUntil: 'domcontentloaded' });
			await expect(
				page
					.getByText(/Signed delivery received; last verified on/)
					.first()
			).toBeVisible({ timeout: 15_000 });

			// 6. Deliver invalid-signature, valid signed push, duplicate replay, and conflicting replay; run WP-Cron.
			writeJ06StubManifest(runtime, {
				hooksStatePath: fixtures.hooksStatePath,
				branchSha: PUSHED_SHA,
				branchZipPath: fixtures.v2ZipPath,
				includeReleaseFixture: true,
			});

			const pushPayload = {
				ref: 'refs/heads/main',
				after: PUSHED_SHA,
				deleted: false,
				repository: {
					id: Number(BRANCH_REPO_ID),
					full_name: BRANCH_REPO,
				},
			};

			const badSigResponse = await postSignedGitHubWebhook(
				runtime.baseUrl,
				{
					event: 'push',
					deliveryId: 'e2e-j06-push-bad-sig',
					payload: pushPayload,
					secret: SYNTHETIC_SECRET_INITIAL,
				}
			);
			expect(badSigResponse.status).toBe(401);
			expect(badSigResponse.body.message).toBe(
				'Webhook authentication failed.'
			);

			const readJ06WebhookQueueState = () =>
				JSON.parse(
					wpEval(
						`
						global $wpdb;
						$table  = $wpdb->prefix . 'ran_booster_deployment_attempts';
						$min_id = (int) getenv( 'E2E_J06_MIN_ATTEMPT_ID' );
						$slug   = (string) getenv( 'E2E_J06_BRANCH_SLUG' );
						$rows   = $wpdb->get_results(
							$wpdb->prepare(
								"SELECT id, correlation_id, state FROM {$table} WHERE id > %d AND package_slug = %s ORDER BY id ASC",
								$min_id,
								$slug
							),
							ARRAY_A
						);
						echo wp_json_encode( array(
							'attempts'      => is_array( $rows ) ? $rows : array(),
							'cronScheduled' => false !== wp_next_scheduled( 'ran_booster_run_deployment' ),
						) );
						`,
						{
							E2E_J06_MIN_ATTEMPT_ID: String(priorMaxAttemptId),
							E2E_J06_BRANCH_SLUG: BRANCH_SLUG,
						},
						{ runtime }
					)
				);

			const acceptedPush = await postSignedGitHubWebhook(
				runtime.baseUrl,
				{
					event: 'push',
					deliveryId: 'e2e-j06-push-1',
					payload: pushPayload,
					secret: SYNTHETIC_SECRET_ROTATED,
				}
			);
			expect(acceptedPush.status).toBe(202);
			expect(acceptedPush.body).toEqual({
				message: 'Webhook accepted.',
			});
			const queueAfterAccept = readJ06WebhookQueueState();
			expect(queueAfterAccept.attempts).toHaveLength(1);
			expect(queueAfterAccept.attempts[0].state).toBe('queued');
			expect(queueAfterAccept.cronScheduled).toBe(true);
			const acceptedAttempt = queueAfterAccept.attempts[0];

			const duplicatePush = await postSignedGitHubWebhook(
				runtime.baseUrl,
				{
					event: 'push',
					deliveryId: 'e2e-j06-push-1',
					payload: pushPayload,
					secret: SYNTHETIC_SECRET_ROTATED,
				}
			);
			expect(duplicatePush.status).toBe(202);
			expect(duplicatePush.body).toEqual({
				message: 'Webhook accepted.',
			});
			const queueAfterDuplicate = readJ06WebhookQueueState();
			expect(queueAfterDuplicate.attempts).toHaveLength(1);
			expect(queueAfterDuplicate.attempts[0].id).toBe(acceptedAttempt.id);
			expect(queueAfterDuplicate.attempts[0].correlation_id).toBe(
				acceptedAttempt.correlation_id
			);
			expect(queueAfterDuplicate.cronScheduled).toBe(true);

			const conflictPush = await postSignedGitHubWebhook(
				runtime.baseUrl,
				{
					event: 'push',
					deliveryId: 'e2e-j06-push-1',
					payload: {
						...pushPayload,
						after: '9'.repeat(40),
					},
					secret: SYNTHETIC_SECRET_ROTATED,
				}
			);
			expect(conflictPush.status).toBe(409);
			expect(conflictPush.body.message).toBe(
				'Webhook delivery conflict.'
			);

			// Execute queued deployment explicitly via WP-CLI cron runner (DISABLE_WP_CRON=true contract).
			runWpCli(
				runtime.wpPath,
				['cron', 'event', 'run', 'ran_booster_run_deployment'],
				{ phpBin: runtime.phpBin, wpCliBin: runtime.wpCliBin }
			);

			// Post-completion replay of the same delivery ID returns uniform 202 without scheduling a second run.
			const postCronReplay = await postSignedGitHubWebhook(
				runtime.baseUrl,
				{
					event: 'push',
					deliveryId: 'e2e-j06-push-1',
					payload: pushPayload,
					secret: SYNTHETIC_SECRET_ROTATED,
				}
			);
			expect(postCronReplay.status).toBe(202);
			expect(postCronReplay.body).toEqual({
				message: 'Webhook accepted.',
			});
			const queueAfterReplay = readJ06WebhookQueueState();
			expect(queueAfterReplay.attempts).toHaveLength(1);
			expect(queueAfterReplay.attempts[0].id).toBe(acceptedAttempt.id);
			expect(queueAfterReplay.attempts[0].correlation_id).toBe(
				acceptedAttempt.correlation_id
			);
			expect(queueAfterReplay.attempts[0].state).toBe('succeeded');
			expect(queueAfterReplay.cronScheduled).toBe(false);

			const deploymentReadback = readPluginState(BRANCH_SLUG, {
				runtime,
				activityQuery: {
					minActivityId: preTestMaxActivityId,
					operation: 'update',
					subjects: [`${BRANCH_SLUG}/${BRANCH_SLUG}.php`],
				},
			});
			expect(deploymentReadback.version).toBe('2.0.0');
			expect(Number(deploymentReadback.activity?.id)).toBeGreaterThan(
				preTestMaxActivityId
			);
			expect(deploymentReadback.activity?.operation).toBe('update');
			expect(deploymentReadback.activity?.status).toBe('succeeded');

			// 7. Remove the repository webhook (Escape cancel + focus return, then confirmed remove).
			await credentialSelect.selectOption({
				label: credentialOptionLabel,
			});
			const removeWebhookTrigger = page.getByRole('button', {
				name: 'Remove',
				exact: true,
			});
			await expect(removeWebhookTrigger).toBeEnabled();
			await confirmAlertDialogAfterEscapeCancel(
				page,
				removeWebhookTrigger,
				'Remove',
				'repository-webhook-remove-alertdialog'
			);
			await expect
				.poll(() => readWebhookStateRecord(runtime, BRANCH_REPO_ID), {
					timeout: 15_000,
				})
				.toBeNull();

			// 8. Delete the branch signing secret (Escape cancel + focus return, then confirmed delete) and verify clean sidecar.
			await page
				.getByRole('link', {
					name: 'Manage webhook secrets',
					exact: true,
				})
				.first()
				.click();
			await expect(
				page.getByRole('heading', { name: 'Webhook secrets', level: 2 })
			).toBeVisible();

			const remainingBranchRow = page
				.getByRole('row')
				.filter({ hasText: BRANCH_SECRET_LABEL });
			await expect(remainingBranchRow).toHaveCount(1);
			const branchDeleteTrigger = remainingBranchRow.getByRole('button', {
				name: 'Delete',
				exact: true,
			});
			await confirmAlertDialogAfterEscapeCancel(
				page,
				branchDeleteTrigger,
				'Delete'
			);
			await expect(
				page.getByRole('row').filter({ hasText: BRANCH_SECRET_LABEL })
			).toHaveCount(0, { timeout: 15_000 });

			await page.reload({ waitUntil: 'domcontentloaded' });
			await expect(
				page.getByRole('row').filter({ hasText: BRANCH_SECRET_LABEL })
			).toHaveCount(0);

			const postDeleteStore = inspectWebhookStorePosture(
				runtime,
				allSyntheticSecrets
			);
			expect(postDeleteStore.webhookProfiles).toHaveLength(0);
			expect(postDeleteStore.containsPlaintextToken).toBe(false);

			// Forced-colors + reduced-motion scan and mobile containment check.
			await page.emulateMedia({
				forcedColors: 'active',
				reducedMotion: 'reduce',
			});
			await waitForPaintSettle(page);
			await scanBoosterAccessibility(page, {
				journey: 'J06',
				state: 'webhook-secrets-forced-colors',
				media: 'forced-colors+reduced-motion',
			});
			await page.emulateMedia({
				forcedColors: 'none',
				reducedMotion: 'no-preference',
			});

			await page
				.getByRole('navigation', { name: 'Breadcrumbs' })
				.getByRole('link', { name: 'GitHub', exact: true })
				.click();
			await expect(
				page.getByRole('heading', { name: 'GitHub', level: 2 })
			).toBeVisible();
			await waitForPaintSettle(page);
			await page.setViewportSize(VIEWPORTS.mobile);
			await assertNoHorizontalOverflow(
				page,
				'J06 GitHub overview mobile'
			);
			await assertHeadingHierarchy(page, 'J06 GitHub overview mobile');
			await assertShellComputedParity(page, 'J06 GitHub overview mobile');

			// Confirm stubbed webhook API endpoints ran with strictly sanitized journals.
			const logs = assertZeroBlockedOutbound(runtime);
			const stubEndpoints = new Set(
				logs.stub.map((entry) => entry.endpoint)
			);
			expect(stubEndpoints.has('hooks_create')).toBe(true);
			expect(stubEndpoints.has('hook_ping')).toBe(true);
			expect(stubEndpoints.has('hook_delete')).toBe(true);
			assertCrossHostArchiveRedirect(logs, 'zipball', BRANCH_REPO);
			assertSanitizedStubJournal(logs);

			await assertNoPhpErrors(page, {
				logOffset: phpLogOffset,
				runtime,
			});
			errors.assertClean();
		} finally {
			runTeardownSteps([...teardownSteps].reverse());
		}
	});

	test('creates and deletes a webhook signing secret via native PRG forms without JavaScript @nojs-smoke @nojs', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J06 @nojs mutates Secure Storage, signing secrets, and fixture plugins; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			resetE2eLogs(runtime);

			const priorOptions = snapshotOptions(SNAPSHOTTED_OPTIONS, {
				runtime,
			});
			teardownSteps.push([
				'options-restore',
				() => restoreOptions(priorOptions, { runtime }),
			]);

			const preTestMaxActivityId = readMaxActivityId({ runtime });
			const ownedActivityState = {
				activityIds: [],
				credentialContexts: [],
			};

			const preparedStorage = prepareCleanHarnessStorage(
				runtime,
				'j06-nojs'
			);
			teardownSteps.push([
				'harness-storage-restore',
				() => restoreHarnessStorage(preparedStorage),
			]);
			teardownSteps.push([
				'j06-activity-cleanup',
				() =>
					cleanupJ06ActivityRows(
						runtime,
						preTestMaxActivityId,
						ownedActivityState
					),
			]);

			const priorMaxAttemptId = readMaxDeploymentAttemptId(runtime);
			teardownSteps.push([
				'j06-fixtures-cleanup',
				() => cleanupJ06Fixtures(runtime, priorMaxAttemptId),
			]);
			const fixtures = seedJ06Fixtures(runtime, {
				includeReleaseFixture: false,
			});
			writeJ06StubManifest(runtime, {
				hooksStatePath: fixtures.hooksStatePath,
				branchSha: INITIAL_SHA,
				branchZipPath: fixtures.v1ZipPath,
				includeReleaseFixture: false,
			});

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.emulateMedia({ reducedMotion: 'reduce' });
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await navigateToBoosterSection(page, 'GitHub');

			// Navigate via native links to Push-to-Deploy -> Add webhook secret.
			await page
				.getByRole('navigation', {
					name: 'Repository integration views',
				})
				.getByRole('link', { name: 'Push-to-Deploy', exact: true })
				.click();
			await page
				.getByRole('link', { name: 'Add webhook secret', exact: true })
				.first()
				.click();

			const webhookForm = page.locator(
				'#ran-booster-webhook-profile-form'
			);
			await expect(webhookForm).toBeVisible();
			await webhookForm
				.getByLabel('Label (required)')
				.fill(NOJS_SECRET_LABEL);
			await webhookForm
				.getByRole('combobox', { name: 'Scope' })
				.selectOption('repository');
			await webhookForm
				.locator('#ran-booster-webhook-target')
				.selectOption(BRANCH_REPO);
			await fillSecretInput(
				webhookForm.locator('#ran-booster-webhook-secret'),
				SYNTHETIC_SECRET_NOJS
			);
			await webhookForm
				.getByRole('button', {
					name: 'Save webhook secret',
					exact: true,
				})
				.click();

			await expect(
				page.getByRole('heading', { name: 'Webhook secrets', level: 2 })
			).toBeVisible();
			const savedRow = page
				.getByRole('row')
				.filter({ hasText: NOJS_SECRET_LABEL });
			await expect(savedRow).toHaveCount(1);
			await expect(savedRow).toContainText(BRANCH_REPO);

			const postSaveStore = inspectWebhookStorePosture(runtime, [
				SYNTHETIC_SECRET_NOJS,
			]);
			expect(postSaveStore.isRegularFile).toBe(true);
			expect(postSaveStore.fileMode).toBe('0600');
			expect(postSaveStore.containsPlaintextToken).toBe(false);
			expect(postSaveStore.webhookProfiles).toHaveLength(1);
			expect(
				verifyStoredWebhookSecret(
					runtime,
					postSaveStore.webhookProfiles[0].id,
					SYNTHETIC_SECRET_NOJS
				).matchesExpected
			).toBe(true);

			// Submit Delete without JS -> server-rendered confirmation page -> confirm delete.
			await savedRow
				.getByRole('button', { name: 'Delete', exact: true })
				.click();
			const confirmSection = page.locator(
				'[data-ran-booster-confirm-action="delete-webhook-secret"]'
			);
			await expect(confirmSection).toBeVisible();
			await confirmSection
				.getByRole('button', { name: 'Delete', exact: true })
				.click();

			await expect(
				page.getByRole('heading', { name: 'Webhook secrets', level: 2 })
			).toBeVisible();
			await expect(
				page.getByRole('row').filter({ hasText: NOJS_SECRET_LABEL })
			).toHaveCount(0);

			await page.reload({ waitUntil: 'domcontentloaded' });
			await expect(
				page.getByRole('row').filter({ hasText: NOJS_SECRET_LABEL })
			).toHaveCount(0);

			const postDeleteStore = inspectWebhookStorePosture(runtime, [
				SYNTHETIC_SECRET_NOJS,
			]);
			expect(postDeleteStore.webhookProfiles).toHaveLength(0);
			expect(postDeleteStore.containsPlaintextToken).toBe(false);

			await assertNoHorizontalOverflow(page, 'J06 no-JS webhook desktop');
			await navigateToBoosterSection(page, 'GitHub');
			await page.setViewportSize(VIEWPORTS.mobile);
			await assertNoHorizontalOverflow(page, 'J06 no-JS GitHub mobile');

			assertZeroBlockedOutbound(runtime);
			await assertNoPhpErrors(page, {
				logOffset: phpLogOffset,
				runtime,
			});
			errors.assertClean();
		} finally {
			runTeardownSteps([...teardownSteps].reverse());
		}
	});
});
