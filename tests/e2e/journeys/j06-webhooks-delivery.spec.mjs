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
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import { assertNoHorizontalOverflow, VIEWPORTS } from '../helpers/geometry.mjs';
import {
	assertSecretInputEmpty,
	buildOwnedSiteCustodyEnv,
	fillSecretInput,
	OWNED_SITE_CUSTODY_GUARD_PHP,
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

function assertOwnedFixtureFilePath(runtime, filePath) {
	const canonicalScratch = fs.realpathSync(runtime.scratchDir);
	const canonicalFixtures = fs.realpathSync(runtime.fixturesDir);
	if (
		!canonicalFixtures.startsWith(`${canonicalScratch}${path.sep}`) ||
		fs.lstatSync(runtime.fixturesDir).isSymbolicLink()
	) {
		throw new Error(
			'Refusing J06 fixture write: fixturesDir escaped verified scratchDir.'
		);
	}
	const resolvedFile = path.resolve(filePath);
	if (!resolvedFile.startsWith(`${canonicalFixtures}${path.sep}`)) {
		throw new Error(
			'Refusing J06 fixture write: target path escaped verified fixturesDir.'
		);
	}
	try {
		if (fs.lstatSync(resolvedFile).isSymbolicLink()) {
			throw new Error(
				'Refusing J06 fixture write: target file path is a symlink.'
			);
		}
	} catch (error) {
		if (!error || error.code !== 'ENOENT') {
			throw error;
		}
	}
	return resolvedFile;
}

function seedJ06Fixtures(runtime, { includeReleaseFixture = true } = {}) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const v1ZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${BRANCH_SLUG}-v1.zip`)
	);
	const v2ZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${BRANCH_SLUG}-v2.zip`)
	);
	const hooksStatePath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, 'j06-hooks-state.json')
	);
	fs.rmSync(hooksStatePath, { force: true });

	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		global $wpdb;
		$table = ran_booster_table_name();
		$slug_pattern = '${J06_SLUG_PATTERN}';
		$include_release = '1' === (string) getenv( 'E2E_J06_INCLUDE_RELEASE' );
		$fixtures = array(
			array(
				'slug'   => (string) getenv( 'E2E_J06_BRANCH_SLUG' ),
				'name'   => (string) getenv( 'E2E_J06_BRANCH_NAME' ),
				'repo'   => (string) getenv( 'E2E_J06_BRANCH_REPO' ),
				'repo_id'=> (string) getenv( 'E2E_J06_BRANCH_REPO_ID' ),
				'source' => 'branch',
				'policy' => 'automatic',
			),
		);
		if ( $include_release ) {
			$fixtures[] = array(
				'slug'   => (string) getenv( 'E2E_J06_RELEASE_SLUG' ),
				'name'   => (string) getenv( 'E2E_J06_RELEASE_NAME' ),
				'repo'   => (string) getenv( 'E2E_J06_RELEASE_REPO' ),
				'repo_id'=> (string) getenv( 'E2E_J06_RELEASE_REPO_ID' ),
				'source' => 'branch',
				'policy' => 'manual',
			);
		}

		foreach ( $fixtures as $fixture ) {
			$slug = $fixture['slug'];
			$file = $slug . '/' . $slug . '.php';
			$remove_verified_fixture_dir( $slug, $slug_pattern );
			$dir = $plugin_root . DIRECTORY_SEPARATOR . $slug;
			wp_mkdir_p( $dir );
			$real_dir = $assert_fixture_tree_safe( $dir, $slug, $slug_pattern );
			if ( null === $real_dir ) {
				throw new RuntimeException( 'Failed to create verified J06 fixture directory.' );
			}
			$php_open = chr( 60 ) . '?php';
			$header   = $php_open . "\\n/*\\nPlugin Name: " . $fixture['name']
				. "\\nVersion: 1.0.0\\nRequires at least: 7.0\\nRequires PHP: 8.3\\nUpdate URI: https://github.com/"
				. $fixture['repo'] . "\\nDescription: Seeded J06 fixture\\n*/\\n";
			file_put_contents( $real_dir . DIRECTORY_SEPARATOR . $slug . '.php', $header );
			$wpdb->delete( $table, array( 'package' => $file ) );
			$wpdb->insert(
				$table,
				array(
					'package'                => $file,
					'repository'             => $fixture['repo'],
					'branch'                 => 'main',
					'package_type'           => 1,
					'deployment_policy'      => $fixture['policy'],
					'source'                 => $fixture['source'],
					'source_revision'        => 1,
					'provider'               => 'gh',
					'provider_repository_id' => $fixture['repo_id'],
					'adoption_token'         => RAN\\AdoptionIdentity::create( 'gh', $fixture['repo_id'] ),
					'private'                => 0,
				)
			);
		}

		$make_zip = static function ( string $zip_path, string $root_dir, string $slug, string $name, string $repo, string $version, string $desc ): void {
			if ( is_link( $zip_path ) ) {
				throw new RuntimeException( 'Refusing to write symlinked J06 ZIP path.' );
			}
			if ( file_exists( $zip_path ) ) {
				unlink( $zip_path );
			}
			$zip = new ZipArchive();
			if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				throw new RuntimeException( 'Failed to create J06 fixture ZIP.' );
			}
			$php_open = chr( 60 ) . '?php';
			$php      = $php_open . "\\n/*\\nPlugin Name: " . $name
				. "\\nVersion: " . $version
				. "\\nRequires at least: 7.0\\nRequires PHP: 8.3\\nUpdate URI: https://github.com/"
				. $repo . "\\nDescription: " . $desc . "\\n*/\\n";
			$zip->addFromString( $root_dir . '/' . $slug . '.php', $php );
			$zip->close();
		};

		$branch_slug = (string) getenv( 'E2E_J06_BRANCH_SLUG' );
		$branch_name = (string) getenv( 'E2E_J06_BRANCH_NAME' );
		$branch_repo = (string) getenv( 'E2E_J06_BRANCH_REPO' );
		$make_zip( (string) getenv( 'E2E_J06_V1_ZIP' ), $branch_slug . '-1111111', $branch_slug, $branch_name, $branch_repo, '1.0.0', 'Initial branch build' );
		$make_zip( (string) getenv( 'E2E_J06_V2_ZIP' ), $branch_slug . '-2222222', $branch_slug, $branch_name, $branch_repo, '2.0.0', 'Webhook pushed branch build' );
		wp_clean_plugins_cache( true );
		`,
		{
			...custodyEnv,
			E2E_J06_INCLUDE_RELEASE: includeReleaseFixture ? '1' : '0',
			E2E_J06_BRANCH_SLUG: BRANCH_SLUG,
			E2E_J06_BRANCH_NAME: BRANCH_NAME,
			E2E_J06_BRANCH_REPO: BRANCH_REPO,
			E2E_J06_BRANCH_REPO_ID: BRANCH_REPO_ID,
			E2E_J06_RELEASE_SLUG: RELEASE_SLUG,
			E2E_J06_RELEASE_NAME: RELEASE_NAME,
			E2E_J06_RELEASE_REPO: RELEASE_REPO,
			E2E_J06_RELEASE_REPO_ID: RELEASE_REPO_ID,
			E2E_J06_V1_ZIP: v1ZipPath,
			E2E_J06_V2_ZIP: v2ZipPath,
		},
		{ runtime }
	);

	return { v1ZipPath, v2ZipPath, hooksStatePath };
}

function writeJ06StubManifest(
	runtime,
	{ hooksStatePath, branchSha, branchZipPath, includeReleaseFixture = true }
) {
	const repositories = {
		[BRANCH_REPO]: {
			id: Number(BRANCH_REPO_ID),
			name: BRANCH_SLUG,
			full_name: BRANCH_REPO,
			private: false,
			default_branch: 'main',
			html_url: `https://github.com/${BRANCH_REPO}`,
			owner: { login: 'e2e-fixtures' },
			branches: {
				main: {
					sha: branchSha,
					zip_path: branchZipPath,
				},
			},
			releases: [],
		},
	};
	if (includeReleaseFixture) {
		repositories[RELEASE_REPO] = {
			id: Number(RELEASE_REPO_ID),
			name: RELEASE_SLUG,
			full_name: RELEASE_REPO,
			private: false,
			default_branch: 'main',
			html_url: `https://github.com/${RELEASE_REPO}`,
			owner: { login: 'e2e-fixtures' },
			branches: {
				main: {
					sha: '3'.repeat(40),
				},
			},
			releases: [],
		};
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
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const hooksStatePath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, 'j06-hooks-state.json')
	);
	fs.rmSync(hooksStatePath, { force: true });

	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		global $wpdb;
		$table        = ran_booster_table_name();
		$slug_pattern = '${J06_SLUG_PATTERN}';
		foreach ( array( (string) getenv( 'E2E_J06_BRANCH_SLUG' ), (string) getenv( 'E2E_J06_RELEASE_SLUG' ) ) as $slug ) {
			if ( '' === $slug ) {
				continue;
			}
			$wpdb->delete( $table, array( 'package' => $slug . '/' . $slug . '.php' ) );
			$remove_verified_fixture_dir( $slug, $slug_pattern );
		}
		$attempts_table = $wpdb->prefix . 'ran_booster_deployment_attempts';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $attempts_table ) ) === $attempts_table ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$attempts_table} WHERE id > %d",
					(int) getenv( 'E2E_J06_MIN_ATTEMPT_ID' )
				)
			);
		}
		$deliveries_table = $wpdb->prefix . 'ran_booster_webhook_deliveries';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $deliveries_table ) ) === $deliveries_table ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$deliveries_table} WHERE delivery_id LIKE %s",
					'e2e-j06-%'
				)
			);
		}
		wp_clear_scheduled_hook( RAN\\Deployment\\WordPressWorkerWakeup::HOOK, array() );
		wp_clean_plugins_cache( true );
		`,
		{
			...custodyEnv,
			E2E_J06_BRANCH_SLUG: BRANCH_SLUG,
			E2E_J06_RELEASE_SLUG: RELEASE_SLUG,
			E2E_J06_MIN_ATTEMPT_ID: String(minAttemptId),
		},
		{ runtime }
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
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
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
	const remaining = JSON.parse(
		wpEval(
			`
			${OWNED_SITE_CUSTODY_GUARD_PHP}
			global $wpdb;
			$activity_table = $wpdb->prefix . RAN\\Activity\\ActivityStore::TABLE_SUFFIX;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $activity_table ) ) !== $activity_table ) {
				echo '[]';
				return;
			}
			$min_id          = (int) getenv( 'E2E_J06_MIN_ACTIVITY_ID' );
			$cred_label      = (string) getenv( 'E2E_J06_CREDENTIAL_LABEL' );
			$raw_owned_ids   = json_decode( (string) getenv( 'E2E_J06_OWNED_ACTIVITY_IDS' ), true );
			$owned_ids       = array();
			foreach ( is_array( $raw_owned_ids ) ? $raw_owned_ids : array() as $raw_id ) {
				$int_id = (int) $raw_id;
				if ( $int_id > $min_id ) {
					$owned_ids[] = $int_id;
				}
			}
			$owned_ids       = array_values( array_unique( $owned_ids ) );
			$raw_contexts    = json_decode( (string) getenv( 'E2E_J06_CREDENTIAL_CONTEXTS' ), true );
			$cred_contexts   = array();
			foreach ( is_array( $raw_contexts ) ? $raw_contexts : array() as $raw_ctx ) {
				if ( is_string( $raw_ctx ) && '' !== $raw_ctx ) {
					$cred_contexts[] = $raw_ctx;
				}
			}
			// Fallback: if the test aborted right after saving J06's credential before post-save capture,
			// still attribute strictly by J06's exact credential profile label while Secure Storage is intact.
			if ( '' !== $cred_label ) {
				$gh_code  = RAN\\RepositoryProvider\\ProviderCode::parse( 'gh' );
				$policies = new RAN\\RepositoryProvider\\ProviderSecretPolicyCatalog();
				$policies->register( $gh_code, new RAN\\BoosterGitHubProvider\\V1\\CredentialPolicy(), new RAN\\BoosterGitHubProvider\\V1\\WebhookPolicy() );
				$secrets  = new RAN\\Secrets\\SecretsFile(
					provider_policies: $policies,
					availability: new RAN\\Secrets\\SecretsRuntimeAvailability()
				);
				$evidence = new RAN\\Deployment\\RepositoryBranchCheckEvidenceStore();
				foreach ( $secrets->credential_profiles( $gh_code ) as $profile_id => $profile ) {
					if ( is_array( $profile ) && (string) ( $profile['label'] ?? '' ) === $cred_label ) {
						$cred_contexts[] = $evidence->credential_context( 'gh', (string) $profile_id );
					}
				}
			}
			$cred_contexts   = array_values( array_unique( $cred_contexts ) );
			$repo_identities = array(
				'gh:' . (string) getenv( 'E2E_J06_BRANCH_REPO_ID' ),
				'gh:' . (string) getenv( 'E2E_J06_RELEASE_REPO_ID' ),
			);
			$repo_names      = array(
				(string) getenv( 'E2E_J06_BRANCH_REPO' ),
				(string) getenv( 'E2E_J06_RELEASE_REPO' ),
			);
			$package_files   = array(
				(string) getenv( 'E2E_J06_BRANCH_SLUG' ) . '/' . (string) getenv( 'E2E_J06_BRANCH_SLUG' ) . '.php',
				(string) getenv( 'E2E_J06_RELEASE_SLUG' ) . '/' . (string) getenv( 'E2E_J06_RELEASE_SLUG' ) . '.php',
			);
			$webhook_ops     = array(
				'webhook.upsert',
				'webhook.check',
				'webhook.ping',
				'webhook.remove',
				'webhook.delete',
			);
			foreach ( $webhook_ops as $op ) {
				foreach ( $repo_identities as $identity ) {
					$wpdb->query(
						$wpdb->prepare(
							"DELETE FROM {$activity_table} WHERE id > %d AND operation = %s AND subject_identity = %s",
							$min_id,
							$op,
							$identity
						)
					);
				}
			}
			foreach ( $repo_names as $repo_name ) {
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$activity_table} WHERE id > %d AND operation = 'webhook.push' AND subject_identity = %s",
						$min_id,
						$repo_name
					)
				);
			}
			foreach ( $package_files as $package_file ) {
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$activity_table} WHERE id > %d AND operation = 'update' AND subject_identity = %s",
						$min_id,
						$package_file
					)
				);
			}
			foreach ( $cred_contexts as $context ) {
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$activity_table} WHERE id > %d AND operation = 'credential.validate' AND subject_identity = 'gh' AND context = %s",
						$min_id,
						$context
					)
				);
			}
			foreach ( $owned_ids as $owned_id ) {
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$activity_table} WHERE id = %d AND id > %d AND subject_identity = 'gh' AND operation = 'credential.validate'",
						$owned_id,
						$min_id
					)
				);
			}

			// Verify zero J06-attributable rows remain without failing on unrelated Activity rows.
			$leftover = array();
			foreach ( $webhook_ops as $op ) {
				foreach ( $repo_identities as $identity ) {
					$rows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT id, operation, subject_identity FROM {$activity_table} WHERE id > %d AND operation = %s AND subject_identity = %s ORDER BY id ASC",
							$min_id,
							$op,
							$identity
						),
						ARRAY_A
					);
					if ( is_array( $rows ) ) {
						array_push( $leftover, ...$rows );
					}
				}
			}
			foreach ( $repo_names as $repo_name ) {
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT id, operation, subject_identity FROM {$activity_table} WHERE id > %d AND operation = 'webhook.push' AND subject_identity = %s ORDER BY id ASC",
						$min_id,
						$repo_name
					),
					ARRAY_A
				);
				if ( is_array( $rows ) ) {
					array_push( $leftover, ...$rows );
				}
			}
			foreach ( $package_files as $package_file ) {
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT id, operation, subject_identity FROM {$activity_table} WHERE id > %d AND operation = 'update' AND subject_identity = %s ORDER BY id ASC",
						$min_id,
						$package_file
					),
					ARRAY_A
				);
				if ( is_array( $rows ) ) {
					array_push( $leftover, ...$rows );
				}
			}
			foreach ( $cred_contexts as $context ) {
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT id, operation, subject_identity FROM {$activity_table} WHERE id > %d AND operation = 'credential.validate' AND subject_identity = 'gh' AND context = %s ORDER BY id ASC",
						$min_id,
						$context
					),
					ARRAY_A
				);
				if ( is_array( $rows ) ) {
					array_push( $leftover, ...$rows );
				}
			}
			foreach ( $owned_ids as $owned_id ) {
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT id, operation, subject_identity FROM {$activity_table} WHERE id = %d AND id > %d AND subject_identity = 'gh' AND operation = 'credential.validate' ORDER BY id ASC",
						$owned_id,
						$min_id
					),
					ARRAY_A
				);
				if ( is_array( $rows ) ) {
					array_push( $leftover, ...$rows );
				}
			}
			echo wp_json_encode( $leftover );
			`,
			{
				...custodyEnv,
				E2E_J06_MIN_ACTIVITY_ID: String(minActivityId),
				E2E_J06_CREDENTIAL_LABEL: CREDENTIAL_LABEL,
				E2E_J06_OWNED_ACTIVITY_IDS: JSON.stringify(recordedIds),
				E2E_J06_CREDENTIAL_CONTEXTS: JSON.stringify(recordedContexts),
				E2E_J06_BRANCH_REPO_ID: BRANCH_REPO_ID,
				E2E_J06_RELEASE_REPO_ID: RELEASE_REPO_ID,
				E2E_J06_BRANCH_REPO: BRANCH_REPO,
				E2E_J06_RELEASE_REPO: RELEASE_REPO,
				E2E_J06_BRANCH_SLUG: BRANCH_SLUG,
				E2E_J06_RELEASE_SLUG: RELEASE_SLUG,
			},
			{ runtime }
		)
	);
	if (remaining.length > 0) {
		throw new Error(
			`Expected zero stray J06 Activity rows after teardown, found: ${JSON.stringify(remaining)}`
		);
	}
}

function readMaxDeploymentAttemptId(runtime) {
	return Number.parseInt(
		wpEval(
			`
			global $wpdb;
			$table = $wpdb->prefix . 'ran_booster_deployment_attempts';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				echo '0';
				return;
			}
			echo (string) (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$table}" );
		`,
			{},
			{ runtime }
		),
		10
	);
}

/**
 * Inspect encrypted sidecar file posture and saved GitHub webhook secret
 * profiles via `php://stdin` JSON without ever passing secrets via env/argv or
 * printing raw secrets or filesystem paths.
 *
 * @param {Object}   runtime         Pinned owned E2E runtime descriptor.
 * @param {string[]} forbiddenTokens Synthetic secrets that must never appear in plaintext on disk.
 * @return {Object} Boolean/octal storage posture and safe webhook profile metadata summary.
 */
function inspectWebhookStorePosture(runtime, forbiddenTokens) {
	if (
		!Array.isArray(forbiddenTokens) ||
		forbiddenTokens.length === 0 ||
		forbiddenTokens.some(
			(token) => typeof token !== 'string' || token === ''
		)
	) {
		throw new TypeError(
			'inspectWebhookStorePosture requires a non-empty list of non-empty forbidden token strings.'
		);
	}
	return JSON.parse(
		wpEval(
			`
			$site_root    = realpath( ABSPATH );
			$scratch_root = realpath( (string) getenv( 'E2E_J06_SCRATCH_DIR' ) );
			$raw_stdin    = file_get_contents( 'php://stdin' );
			$payload      = is_string( $raw_stdin ) ? json_decode( $raw_stdin, true ) : null;
			$tokens       = is_array( $payload ) ? ( $payload['forbiddenTokens'] ?? null ) : null;
			if ( ! is_array( $tokens ) || ! array_is_list( $tokens ) || 0 === count( $tokens ) ) {
				throw new RuntimeException( 'Missing or invalid forbiddenTokens list in stdin payload.' );
			}
			foreach ( $tokens as $token ) {
				if ( ! is_string( $token ) || '' === $token ) {
					throw new RuntimeException( 'Invalid forbidden token entry in stdin payload.' );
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
			$gh_code  = RAN\\RepositoryProvider\\ProviderCode::parse( 'gh' );
			$policies = new RAN\\RepositoryProvider\\ProviderSecretPolicyCatalog();
			$policies->register( $gh_code, new RAN\\BoosterGitHubProvider\\V1\\CredentialPolicy(), new RAN\\BoosterGitHubProvider\\V1\\WebhookPolicy() );
			$secrets  = new RAN\\Secrets\\SecretsFile(
				provider_policies: $policies,
				availability: new RAN\\Secrets\\SecretsRuntimeAvailability()
			);
			$profiles = $secrets->webhook_profiles( $gh_code );
			$summary  = array();
			foreach ( $profiles as $profile_id => $profile ) {
				if ( ! is_array( $profile ) ) {
					continue;
				}
				$summary[] = array(
					'id'         => (string) $profile_id,
					'label'      => is_string( $profile['label'] ?? null ) ? $profile['label'] : '',
					'scope'      => is_string( $profile['scope'] ?? null ) ? $profile['scope'] : '',
					'target'     => is_string( $profile['target'] ?? null ) ? $profile['target'] : '',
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
				'containsPlaintextToken' => $has_plaintext,
				'webhookProfiles'        => $summary,
			) );
			`,
			{ E2E_J06_SCRATCH_DIR: runtime.scratchDir },
			{ runtime, input: JSON.stringify({ forbiddenTokens }) }
		)
	);
}

/**
 * Compare a saved webhook signing secret in constant time via `php://stdin`
 * JSON, returning ONLY booleans (`hash_equals`).
 *
 * @param {Object}      runtime        Pinned owned runtime descriptor.
 * @param {string}      profileId      Saved webhook profile ID.
 * @param {string}      expectedSecret Synthetic secret expected to be stored.
 * @param {string|null} previousSecret Optional previous secret expected NOT to be stored.
 * @return {{ matchesExpected: boolean, matchesPrevious: boolean }} Constant-time comparison summary.
 */
function verifyStoredWebhookSecret(
	runtime,
	profileId,
	expectedSecret,
	previousSecret = null
) {
	return JSON.parse(
		wpEval(
			`
			$raw_stdin  = file_get_contents( 'php://stdin' );
			$payload    = is_string( $raw_stdin ) ? json_decode( $raw_stdin, true ) : null;
			$profile_id = is_array( $payload ) && is_string( $payload['profileId'] ?? null ) ? $payload['profileId'] : '';
			$expected   = is_array( $payload ) && is_string( $payload['expectedSecret'] ?? null ) ? $payload['expectedSecret'] : '';
			$previous   = is_array( $payload ) && is_string( $payload['previousSecret'] ?? null ) ? $payload['previousSecret'] : '';
			if ( '' === $profile_id || '' === $expected ) {
				throw new RuntimeException( 'Missing profileId or expectedSecret in stdin payload.' );
			}
			$gh_code  = RAN\\RepositoryProvider\\ProviderCode::parse( 'gh' );
			$policies = new RAN\\RepositoryProvider\\ProviderSecretPolicyCatalog();
			$policies->register( $gh_code, new RAN\\BoosterGitHubProvider\\V1\\CredentialPolicy(), new RAN\\BoosterGitHubProvider\\V1\\WebhookPolicy() );
			$secrets  = new RAN\\Secrets\\SecretsFile(
				provider_policies: $policies,
				availability: new RAN\\Secrets\\SecretsRuntimeAvailability()
			);
			$material = $secrets->webhook_materials( $gh_code )[ $profile_id ] ?? null;
			$stored   = is_array( $material ) && is_string( $material['secret'] ?? null ) ? $material['secret'] : '';
			echo wp_json_encode( array(
				'matchesExpected' => '' !== $stored && hash_equals( $stored, $expected ),
				'matchesPrevious' => '' !== $stored && '' !== $previous && hash_equals( $stored, $previous ),
			) );
			`,
			{},
			{
				runtime,
				input: JSON.stringify({
					profileId,
					expectedSecret,
					previousSecret: previousSecret || '',
				}),
			}
		)
	);
}

/**
 * Send a signed GitHub webhook HTTP POST directly to the disposable site's
 * WordPress REST webhook endpoint.
 *
 * @param {string} baseUrl            Disposable WordPress site base URL.
 * @param {Object} options            Webhook request parameters.
 * @param {string} options.event      GitHub event header (`ping` or `push`).
 * @param {string} options.deliveryId GitHub delivery identifier header.
 * @param {Object} options.payload    JSON-serializable GitHub webhook body.
 * @param {string} options.secret     Signing secret for HMAC-SHA256.
 * @return {Promise<{ status: number, body: Object }>} HTTP status and decoded JSON body.
 */
async function postSignedGitHubWebhook(
	baseUrl,
	{ event, deliveryId, payload, secret }
) {
	const rawBody = JSON.stringify(payload);
	const signature = `sha256=${crypto.createHmac('sha256', secret).update(rawBody, 'utf8').digest('hex')}`;
	const response = await fetch(
		`${baseUrl}/?rest_route=/ran-booster/v1/webhooks/gh`,
		{
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-GitHub-Event': event,
				'X-GitHub-Delivery': deliveryId,
				'X-Hub-Signature-256': signature,
			},
			body: rawBody,
		}
	);
	const body = await response.json();
	return { status: response.status, body };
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
	test('manages signing secrets, repository webhook lifecycle, signed ping/push delivery + cron update, and clean removal', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J06 mutates Secure Storage, signing secrets, fixture plugins, webhook state, and cron deployments; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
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
			wpEval(
				`
				${OWNED_SITE_CUSTODY_GUARD_PHP}
				global $wpdb;
				$table = ran_booster_table_name();
				$slug  = (string) getenv( 'E2E_J06_RELEASE_SLUG' );
				$wpdb->update(
					$table,
					array( 'source' => 'release_asset' ),
					array( 'package' => $slug . '/' . $slug . '.php' )
				);
				`,
				{ ...custodyEnv, E2E_J06_RELEASE_SLUG: RELEASE_SLUG },
				{ runtime }
			);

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
			wpEval(
				`
				${OWNED_SITE_CUSTODY_GUARD_PHP}
				update_option( 'ran_e2e_webhook_public_origin', getenv( 'E2E_J06_ORIGIN' ), false );
				`,
				{ ...custodyEnv, E2E_J06_ORIGIN: PUBLIC_CALLBACK_ORIGIN },
				{ runtime }
			);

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

			const deploymentReadback = JSON.parse(
				wpEval(
					`
					global $wpdb;
					$slug           = (string) getenv( 'E2E_J06_BRANCH_SLUG' );
					$file           = $slug . '/' . $slug . '.php';
					$min_id         = (int) getenv( 'E2E_J06_MIN_ACTIVITY_ID' );
					$activity_table = $wpdb->prefix . RAN\\Activity\\ActivityStore::TABLE_SUFFIX;
					$activity_row   = $wpdb->get_row(
						$wpdb->prepare(
							"SELECT id, operation, status FROM {$activity_table} WHERE id > %d AND subject_identity = %s AND operation = 'update' ORDER BY id DESC LIMIT 1",
							$min_id,
							$file
						),
						ARRAY_A
					);
					wp_clean_plugins_cache( true );
					$plugins = get_plugins();
					echo wp_json_encode( array(
						'version'  => $plugins[ $file ]['Version'] ?? null,
						'activity' => $activity_row,
					) );
					`,
					{
						E2E_J06_BRANCH_SLUG: BRANCH_SLUG,
						E2E_J06_MIN_ACTIVITY_ID: String(preTestMaxActivityId),
					},
					{ runtime }
				)
			);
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

			// Confirm stubbed webhook API endpoints ran with strictly sanitized journals.
			const logs = assertZeroBlockedOutbound(runtime);
			const stubEndpoints = new Set(
				logs.stub.map((entry) => entry.endpoint)
			);
			expect(stubEndpoints.has('hooks_create')).toBe(true);
			expect(stubEndpoints.has('hook_ping')).toBe(true);
			expect(stubEndpoints.has('hook_delete')).toBe(true);
			expect(stubEndpoints.has('zipball')).toBe(true);
			for (const entry of logs.stub) {
				expect(typeof entry.endpoint).toBe('string');
				expect(typeof entry.fixture).toBe('string');
				expect(typeof entry.has_auth_header).toBe('boolean');
				expect(entry).not.toHaveProperty('path');
				expect(entry).not.toHaveProperty('authorization');
				expect(entry).not.toHaveProperty('secret');
			}

			await assertNoPhpErrors(page, {
				logOffset: phpLogOffset,
				runtime,
			});
			errors.assertClean();
		} finally {
			runTeardownSteps([...teardownSteps].reverse());
		}
	});

	test('creates and deletes a webhook signing secret via native PRG forms without JavaScript @nojs', async ({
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
