/**
 * Golden Journey J11: Transporter End-to-End Site-to-Site Migration (#1046).
 *
 * Full-suite journey (`chromium-full`; JS-on baseline while native no-JS
 * Transporter lands in #1606) strictly gated to a fresh harness-owned
 * self-bootstrapped site (`isHarnessOwnedSite(runtime)`).
 *
 * Verifies:
 * - Human click-path navigation (WordPress admin sidebar -> Booster ->
 *   Transporter, Overview, Plugins; zero direct URL teleportation).
 * - Source-site Blueprint export:
 *   - Default package-only export (`no repository credentials`) excludes saved
 *     credentials and emits zero plaintext secrets into the downloaded ZIP.
 *   - Password-sealed export (explicit credential opt-in): validates blank,
 *     weak, and mismatched passphrases with `aria-invalid` + focus management,
 *     exercises `Generate password` and `Show/Hide password` tools, and seals
 *     the ZIP with libsodium (`blueprint.sealed.json`) with zero plaintext
 *     token or passphrase leakage.
 * - Target-site import preview & apply:
 *   - Wrong-passphrase validation error stays clear, accessible, and keeps
 *     Apply disabled.
 *   - Correct-passphrase preview on a sealed Blueprint requires an explicit
 *     credential decision (`Import this credential` / `Use a saved credential`
 *     / `Leave these packages unchanged`) rather than auto-importing secrets.
 *   - Package-only Blueprint preview classifies a fresh plugin as
 *     `Ready to install`, a conflicting managed plugin as `Protected`
 *     (`Leave unchanged`) with expandable `Package details` diff, and a private
 *     plugin as `Blocked` (`Repository access needs a target credential.`) with
 *     explicit credential-rebind guidance (`No saved credentials are available
 *     for this Git provider.` + `Manage repository credentials` link).
 *   - Apply installs the fresh plugin managed with deployment `Disabled` and
 *     keeps it inactive, leaves the conflicting plugin untouched, and transfers
 *     zero secrets to the target site's encrypted store.
 * - Reload persistence and UI readback on `Overview` and `Plugins`, durable
 *   DB readback via `FAIL_CLOSED_WPDB_HELPERS_PHP`, keyboard interaction
 *   (`Tab`/`Enter`/`Escape`), enforced desktop + mobile `axe-core` WCAG 2.2 AA
 *   scans, `forcedColors: 'active'` + `reducedMotion: 'reduce'`, layout
 *   geometry checks, zero blocked outbound HTTP calls, zero console/page/PHP
 *   errors, and fail-closed rollback with zero stray rows.
 */

import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import {
	assertHeadingHierarchy,
	assertMinimumTargetSize,
	assertNoElementOverlap,
	assertNoHorizontalOverflow,
	assertShellComputedParity,
	assertStableSwap,
	VIEWPORTS,
} from '../helpers/geometry.mjs';
import {
	assertNonNegativeSafeInt,
	buildOwnedSiteCustodyEnv,
	FAIL_CLOSED_WPDB_HELPERS_PHP,
	fillSecretInput,
	OWNED_SITE_CUSTODY_GUARD_PHP,
	prepareCleanHarnessStorage,
	restoreHarnessStorage,
	runTeardownSteps,
	waitForPaintSettle,
} from '../helpers/harness-state.mjs';
import {
	assertOwnedFixtureFilePath,
	assertOwnedScratchFilePath,
	buildStubRepository,
	cleanupOwnedActivity,
	cleanupOwnedPlugins,
	seedOwnedPlugins,
	snapshotOwnedJourneyBaselines,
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

const FRESH_PLUGIN_SLUG = 'e2e-j11-fresh-plugin';
const FRESH_PLUGIN_NAME = 'E2E J11 Fresh Plugin';
const FRESH_PLUGIN_FILE = `${FRESH_PLUGIN_SLUG}/${FRESH_PLUGIN_SLUG}.php`;
const FRESH_PLUGIN_REPO = `e2e-fixtures/${FRESH_PLUGIN_SLUG}`;
const FRESH_PLUGIN_REPO_ID = '911101';
const FRESH_MAIN_SHA = '1'.repeat(40);

const CONFLICT_PLUGIN_SLUG = 'e2e-j11-conflict-plugin';
const CONFLICT_PLUGIN_NAME = 'E2E J11 Conflict Plugin';
const CONFLICT_PLUGIN_FILE = `${CONFLICT_PLUGIN_SLUG}/${CONFLICT_PLUGIN_SLUG}.php`;
const CONFLICT_PLUGIN_REPO = `e2e-fixtures/${CONFLICT_PLUGIN_SLUG}`;
const CONFLICT_PLUGIN_REPO_ID = '911102';
const CONFLICT_MAIN_SHA = '2'.repeat(40);
const CONFLICT_TARGET_BRANCH = 'staging';

const PRIVATE_PLUGIN_SLUG = 'e2e-j11-private-plugin';
const PRIVATE_PLUGIN_NAME = 'E2E J11 Private Plugin';
const PRIVATE_PLUGIN_FILE = `${PRIVATE_PLUGIN_SLUG}/${PRIVATE_PLUGIN_SLUG}.php`;
const PRIVATE_PLUGIN_REPO = `e2e-fixtures/${PRIVATE_PLUGIN_SLUG}`;
const PRIVATE_PLUGIN_REPO_ID = '911103';
const PRIVATE_MAIN_SHA = '3'.repeat(40);

const ALL_FIXTURE_SLUGS = [
	FRESH_PLUGIN_SLUG,
	CONFLICT_PLUGIN_SLUG,
	PRIVATE_PLUGIN_SLUG,
];
const ALL_FIXTURE_FILES = [
	FRESH_PLUGIN_FILE,
	CONFLICT_PLUGIN_FILE,
	PRIVATE_PLUGIN_FILE,
];

const CREDENTIAL_LABEL = 'E2E J11 Source Credential';
const CREDENTIAL_OWNER = 'e2e-fixtures';
const SYNTHETIC_PAT = `${'github_pat_'}${'j11a'.repeat(10)}`;
const SYNTHETIC_PASSPHRASE = `${'J11-Seal-Passphrase-'}${'9876XyZw!@'}`;
const WRONG_PASSPHRASE = `${'J11-Wrong-Passphrase-'}${'1234AbCd!@'}`;
const WEAK_PASSPHRASE = 'short-weak';

const J11_SLUG_PATTERN = '/\\Ae2e-j11-[a-z0-9-]+\\z/';
const SNAPSHOTTED_OPTIONS = [
	'ran_booster_credential_expiry_observations',
	'ran_booster_public_repository_lookup_profiles',
	'ran_booster_repository_branch_check_evidence',
];
const GITHUB_SECRETS_FILE_PHP = `
	$gh_code  = RAN\\RepositoryProvider\\ProviderCode::parse( 'gh' );
	$policies = new RAN\\RepositoryProvider\\ProviderSecretPolicyCatalog();
	$policies->register( $gh_code, new RAN\\BoosterGitHubProvider\\V1\\CredentialPolicy(), null );
	$secrets  = new RAN\\Secrets\\SecretsFile(
		provider_policies: $policies,
		availability: new RAN\\Secrets\\SecretsRuntimeAvailability()
	);
`;

function readSavedGitHubCredentialProfiles(runtime) {
	return JSON.parse(
		wpEval(
			`
			${GITHUB_SECRETS_FILE_PHP}
			$profiles = $secrets->credential_profiles( $gh_code );
			$summary  = array();
			foreach ( $profiles as $profile_id => $profile ) {
				if ( ! is_array( $profile ) ) {
					continue;
				}
				$summary[] = array(
					'id'         => (string) $profile_id,
					'label'      => is_string( $profile['label'] ?? null ) ? $profile['label'] : '',
					'kind'       => is_string( $profile['kind'] ?? null ) ? $profile['kind'] : '',
					'configured' => ! empty( $profile['configured'] ),
				);
			}
			echo wp_json_encode( $summary );
			`,
			{},
			{ runtime }
		)
	);
}

function seedJ11SourcePlugins(runtime, sourceCredentialId) {
	const freshZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${FRESH_PLUGIN_SLUG}-main.zip`),
		'J11 fixture write'
	);
	const conflictZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${CONFLICT_PLUGIN_SLUG}-main.zip`),
		'J11 fixture write'
	);
	const privateZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${PRIVATE_PLUGIN_SLUG}-main.zip`),
		'J11 fixture write'
	);

	const fixtures = [
		{
			slug: FRESH_PLUGIN_SLUG,
			name: FRESH_PLUGIN_NAME,
			repo: FRESH_PLUGIN_REPO,
			repoId: FRESH_PLUGIN_REPO_ID,
			version: '1.2.0',
			policy: 'automatic',
			isPrivate: 0,
			credentialId: '',
			zipPath: freshZipPath,
			zipPrefix: `${FRESH_PLUGIN_SLUG}-1111111`,
		},
		{
			slug: CONFLICT_PLUGIN_SLUG,
			name: CONFLICT_PLUGIN_NAME,
			repo: CONFLICT_PLUGIN_REPO,
			repoId: CONFLICT_PLUGIN_REPO_ID,
			version: '1.0.0',
			policy: 'manual',
			isPrivate: 0,
			credentialId: '',
			zipPath: conflictZipPath,
			zipPrefix: `${CONFLICT_PLUGIN_SLUG}-2222222`,
		},
		{
			slug: PRIVATE_PLUGIN_SLUG,
			name: PRIVATE_PLUGIN_NAME,
			repo: PRIVATE_PLUGIN_REPO,
			repoId: PRIVATE_PLUGIN_REPO_ID,
			version: '1.0.0',
			policy: 'manual',
			isPrivate: 1,
			credentialId: sourceCredentialId,
			zipPath: privateZipPath,
			zipPrefix: `${PRIVATE_PLUGIN_SLUG}-3333333`,
		},
	];

	seedOwnedPlugins(runtime, {
		slugPattern: J11_SLUG_PATTERN,
		plugins: fixtures.map((f) => ({
			slug: f.slug,
			name: f.name,
			repo: f.repo,
			version: f.version,
			description: 'Seeded J11 Transporter source fixture',
			managedRow: {
				repository: f.repo,
				providerRepositoryId: f.repoId,
				subdirectory: '',
				deploymentPolicy: f.policy,
				private: Boolean(f.isPrivate),
				credentialId: f.credentialId,
			},
		})),
		zips: fixtures.map((f) => ({
			path: f.zipPath,
			entryPath: `${f.zipPrefix}/${f.slug}.php`,
			name: f.name,
			repo: f.repo,
			version: f.version,
			description: 'Seeded J11 Transporter source fixture',
		})),
	});

	expect(fs.existsSync(freshZipPath)).toBe(true);
	expect(fs.existsSync(conflictZipPath)).toBe(true);
	expect(fs.existsSync(privateZipPath)).toBe(true);

	writeStubManifest(
		{
			user: {
				login: 'e2e-bot',
				fixture: 'j11-github-user',
				status: 200,
			},
			repositories: {
				[FRESH_PLUGIN_REPO]: buildStubRepository({
					id: FRESH_PLUGIN_REPO_ID,
					slug: FRESH_PLUGIN_SLUG,
					repo: FRESH_PLUGIN_REPO,
					owner: CREDENTIAL_OWNER,
					branches: {
						main: {
							sha: FRESH_MAIN_SHA,
							zip_path: freshZipPath,
							directories: [],
						},
					},
				}),
				[CONFLICT_PLUGIN_REPO]: buildStubRepository({
					id: CONFLICT_PLUGIN_REPO_ID,
					slug: CONFLICT_PLUGIN_SLUG,
					repo: CONFLICT_PLUGIN_REPO,
					owner: CREDENTIAL_OWNER,
					branches: {
						main: {
							sha: CONFLICT_MAIN_SHA,
							zip_path: conflictZipPath,
							directories: [],
						},
					},
				}),
				[PRIVATE_PLUGIN_REPO]: buildStubRepository({
					id: PRIVATE_PLUGIN_REPO_ID,
					slug: PRIVATE_PLUGIN_SLUG,
					repo: PRIVATE_PLUGIN_REPO,
					privateRepo: true,
					owner: CREDENTIAL_OWNER,
					branches: {
						main: {
							sha: PRIVATE_MAIN_SHA,
							zip_path: privateZipPath,
							directories: [],
						},
					},
				}),
			},
			raw_downloads: {},
		},
		runtime
	);
}

/**
 * Inspect an exported Blueprint ZIP on disk and verify zero plaintext
 * occurrences of any synthetic secret or passphrase (passed only via stdin).
 *
 * @param {Object}   runtime         Pinned runtime descriptor.
 * @param {string}   zipPath         Verified Blueprint ZIP path inside `scratchDir`.
 * @param {string[]} forbiddenValues Synthetic secrets/passphrases that must not appear in plaintext.
 * @return {Object} ZIP byte count, entry list, secret-leak boolean, and parsed summary.
 */
function inspectBlueprintZip(runtime, zipPath, forbiddenValues) {
	const safeZipPath = assertOwnedScratchFilePath(
		runtime,
		zipPath,
		'Blueprint ZIP inspection'
	);
	return JSON.parse(
		wpEval(
			`
			$zip_path  = (string) getenv( 'E2E_J11_ZIP_PATH' );
			$raw_stdin = file_get_contents( 'php://stdin' );
			$payload   = is_string( $raw_stdin ) ? json_decode( $raw_stdin, true ) : null;
			$forbidden = is_array( $payload ) && is_array( $payload['forbidden'] ?? null ) ? $payload['forbidden'] : array();
			if ( '' === $zip_path || ! is_file( $zip_path ) || is_link( $zip_path ) ) {
				throw new RuntimeException( 'Exported Blueprint ZIP is missing or invalid.' );
			}
			$raw_bytes = (string) file_get_contents( $zip_path );
			$leaked    = false;
			foreach ( $forbidden as $needle ) {
				if ( is_string( $needle ) && '' !== $needle && str_contains( $raw_bytes, $needle ) ) {
					$leaked = true;
					break;
				}
			}
			$zip = new ZipArchive();
			if ( true !== $zip->open( $zip_path, ZipArchive::RDONLY | ZipArchive::CHECKCONS ) ) {
				throw new RuntimeException( 'Failed to open exported Blueprint ZIP.' );
			}
			$entries        = array();
			$plain_summary  = null;
			$sealed_summary = null;
			for ( $i = 0; $i < $zip->numFiles; ++$i ) {
				$name = $zip->getNameIndex( $i );
				if ( ! is_string( $name ) ) {
					continue;
				}
				$entries[] = $name;
				$content   = $zip->getFromIndex( $i );
				if ( is_string( $content ) ) {
					foreach ( $forbidden as $needle ) {
						if ( is_string( $needle ) && '' !== $needle && str_contains( $content, $needle ) ) {
							$leaked = true;
							break;
						}
					}
					if ( 'blueprint.json' === $name ) {
						$decoded = json_decode( $content, true );
						if ( is_array( $decoded ) ) {
							$plain_summary = array(
								'format'             => $decoded['format'] ?? null,
								'version'            => $decoded['version'] ?? null,
								'packageIdentifiers' => array_map(
									static fn( array $pkg ): string => (string) ( $pkg['identifier'] ?? '' ),
									array_filter( (array) ( $decoded['packages'] ?? array() ), 'is_array' )
								),
								'credentialCount'    => count( (array) ( $decoded['credentials'] ?? array() ) ),
							);
						}
					}
					if ( 'blueprint.sealed.json' === $name ) {
						$decoded = json_decode( $content, true );
						if ( is_array( $decoded ) ) {
							$sealed_summary = array(
								'format'  => $decoded['format'] ?? null,
								'version' => $decoded['version'] ?? null,
								'kdf'     => $decoded['kdf'] ?? null,
							);
						}
					}
				}
			}
			$zip->close();
			echo wp_json_encode( array(
				'fileBytes'      => strlen( $raw_bytes ),
				'entries'        => $entries,
				'containsSecret' => $leaked,
				'plainSummary'   => $plain_summary,
				'sealedSummary'  => $sealed_summary,
			) );
			`,
			{ E2E_J11_ZIP_PATH: safeZipPath },
			{
				runtime,
				input: JSON.stringify({ forbidden: forbiddenValues }),
			}
		)
	);
}

/**
 * Simulate a clean target site by removing ONLY fixture-attributable rows
 * above `preTestMaxPackageId` for fresh & private plugins, updating ONLY the
 * conflict fixture row to `staging`, and deleting ONLY the source credential.
 *
 * @param {Object} runtime             Pinned runtime descriptor.
 * @param {number} preTestMaxPackageId Validated pre-test max package row ID baseline.
 * @param {string} sourceCredentialId  Fixture-owned GitHub credential profile ID to delete.
 */
function simulateCleanTargetSite(
	runtime,
	preTestMaxPackageId,
	sourceCredentialId
) {
	assertNonNegativeSafeInt(preTestMaxPackageId, 'preTestMaxPackageId');
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);

	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$table        = ran_booster_table_name();
		$slug_pattern = '${J11_SLUG_PATTERN}';
		$min_id       = $parse_non_negative_env_int( 'E2E_J11_MIN_PACKAGE_ID', 'simulateCleanTargetSite' );
		$fresh_slug   = (string) getenv( 'E2E_J11_FRESH_SLUG' );
		$private_slug = (string) getenv( 'E2E_J11_PRIVATE_SLUG' );
		$conflict_pkg = (string) getenv( 'E2E_J11_CONFLICT_FILE' );
		$conflict_br  = (string) getenv( 'E2E_J11_CONFLICT_BRANCH' );
		$cred_id      = (string) getenv( 'E2E_J11_CREDENTIAL_ID' );

		foreach ( array( $fresh_slug, $private_slug ) as $slug ) {
			$pkg_file = $slug . '/' . $slug . '.php';
			$wpdb_exec_mutation(
				$wpdb->prepare(
					"DELETE FROM {$table} WHERE id > %d AND provider = %s AND package_type = 1 AND package = %s",
					$min_id,
					'gh',
					$pkg_file
				),
				'Failed to remove fixture managed package row for target simulation'
			);
			$remove_verified_fixture_dir( $slug, $slug_pattern );
		}

		$updated = $wpdb_exec_mutation(
			$wpdb->prepare(
				"UPDATE {$table} SET branch = %s WHERE id > %d AND provider = %s AND package_type = 1 AND package = %s",
				$conflict_br,
				$min_id,
				'gh',
				$conflict_pkg
			),
			'Failed to update conflict fixture branch for target simulation'
		);
		if ( 1 !== $updated ) {
			throw new RuntimeException( 'Expected exactly 1 conflict fixture row to update during target simulation.' );
		}

		${GITHUB_SECRETS_FILE_PHP}
		if ( '' !== $cred_id ) {
			$deleted = $secrets->delete_credential( $gh_code, $cred_id );
			if ( ! $deleted ) {
				throw new RuntimeException( 'Failed to delete J11 source credential during target simulation.' );
			}
		}
		wp_clean_plugins_cache( true );
		`,
		{
			...custodyEnv,
			E2E_J11_MIN_PACKAGE_ID: String(preTestMaxPackageId),
			E2E_J11_FRESH_SLUG: FRESH_PLUGIN_SLUG,
			E2E_J11_PRIVATE_SLUG: PRIVATE_PLUGIN_SLUG,
			E2E_J11_CONFLICT_FILE: CONFLICT_PLUGIN_FILE,
			E2E_J11_CONFLICT_BRANCH: CONFLICT_TARGET_BRANCH,
			E2E_J11_CREDENTIAL_ID: sourceCredentialId,
		},
		{ runtime }
	);
}

function readJ11TargetState(runtime, preTestMaxPackageId) {
	assertNonNegativeSafeInt(preTestMaxPackageId, 'preTestMaxPackageId');
	return JSON.parse(
		wpEval(
			`
			${FAIL_CLOSED_WPDB_HELPERS_PHP}
			$table  = ran_booster_table_name();
			$min_id = $parse_non_negative_env_int( 'E2E_J11_MIN_PACKAGE_ID', 'readJ11TargetState' );
			$files  = json_decode( (string) getenv( 'E2E_J11_FILES' ), true );
			$by_pkg = array();
			foreach ( is_array( $files ) ? $files : array() as $file ) {
				$rows = $wpdb_select_rows(
					$wpdb->prepare(
						"SELECT id, package, repository, branch, subdirectory, source, deployment_policy, provider, private, credential_id FROM {$table} WHERE id > %d AND provider = %s AND package = %s ORDER BY id ASC",
						$min_id,
						'gh',
						$file
					),
					'Failed to read J11 target managed package row'
				);
				$by_pkg[ $file ] = $rows;
			}
			$fresh_file = (string) getenv( 'E2E_J11_FRESH_FILE' );
			if ( ! function_exists( 'is_plugin_active' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$fresh_path    = WP_PLUGIN_DIR . DIRECTORY_SEPARATOR . $fresh_file;
			$fresh_headers = is_file( $fresh_path )
				? get_file_data( $fresh_path, array( 'Version' => 'Version' ), 'plugin' )
				: array();
			${GITHUB_SECRETS_FILE_PHP}
			$profiles = $secrets->credential_profiles( $gh_code );
			echo wp_json_encode( array(
				'rowsByPackage'         => $by_pkg,
				'freshPluginInstalled'  => is_file( $fresh_path ),
				'freshPluginVersion'    => isset( $fresh_headers['Version'] ) && '' !== $fresh_headers['Version'] ? $fresh_headers['Version'] : null,
				'freshPluginActive'     => is_plugin_active( $fresh_file ),
				'githubCredentialCount' => count( $profiles ),
			) );
			`,
			{
				E2E_J11_MIN_PACKAGE_ID: String(preTestMaxPackageId),
				E2E_J11_FILES: JSON.stringify(ALL_FIXTURE_FILES),
				E2E_J11_FRESH_FILE: FRESH_PLUGIN_FILE,
			},
			{ runtime }
		)
	);
}

function cleanupJ11Fixtures(runtime, preTestMaxPackageId, priorMaxAttemptId) {
	cleanupOwnedPlugins(
		runtime,
		{
			slugPattern: J11_SLUG_PATTERN,
			slugs: ALL_FIXTURE_SLUGS,
			minPackageId: preTestMaxPackageId,
			minAttemptId: priorMaxAttemptId,
			attemptSlugs: ALL_FIXTURE_SLUGS,
			attemptPackageType: 'plugin',
		},
		{
			zipPaths: ALL_FIXTURE_SLUGS.map((slug) =>
				path.join(runtime.fixturesDir, `${slug}-main.zip`)
			),
			label: 'J11',
		}
	);
}

function cleanupJ11ActivityRows(runtime, preTestMaxActivityId) {
	cleanupOwnedActivity(
		runtime,
		{
			minActivityId: preTestMaxActivityId,
			rules: [
				{ operations: ['blueprint.export'], subjects: ['site'] },
				{ operations: ['credential.validate'], subjects: ['gh'] },
				{ subjects: ALL_FIXTURE_FILES },
			],
		},
		'J11'
	);
}

async function captureBlueprintDownload(page, runtime, targetFilename, action) {
	const targetPath = assertOwnedScratchFilePath(
		runtime,
		path.join(runtime.scratchDir, targetFilename),
		`download capture (${targetFilename})`
	);
	const downloadPromise = page.waitForEvent('download');
	await action();
	const download = await downloadPromise;
	expect(download.suggestedFilename()).toMatch(
		/_ran_booster_blueprint\.zip$|^ran-booster-blueprint\.zip$/
	);
	await download.saveAs(targetPath);
	expect(fs.existsSync(targetPath)).toBe(true);
	return targetPath;
}

async function assertViewportAndAxeClean(
	page,
	statePrefix,
	{ includeForcedColors = false } = {}
) {
	await assertNoHorizontalOverflow(page, `J11 ${statePrefix} desktop`);
	await assertHeadingHierarchy(page, `J11 ${statePrefix} desktop`);
	await assertShellComputedParity(page, `J11 ${statePrefix} desktop`);
	await scanBoosterAccessibility(page, {
		journey: 'J11',
		state: `${statePrefix}-desktop`,
		media: 'default',
	});

	if (includeForcedColors) {
		await page.emulateMedia({
			forcedColors: 'active',
			reducedMotion: 'reduce',
		});
		await waitForPaintSettle(page);
		await assertNoHorizontalOverflow(
			page,
			`J11 ${statePrefix} forced-colors`
		);
		await scanBoosterAccessibility(page, {
			journey: 'J11',
			state: `${statePrefix}-forced-colors`,
			media: 'forced-colors+reduced-motion',
		});
		await page.emulateMedia({
			forcedColors: 'none',
			reducedMotion: 'no-preference',
		});
	}

	await page.setViewportSize(VIEWPORTS.mobile);
	await assertNoHorizontalOverflow(page, `J11 ${statePrefix} mobile`);
	await assertHeadingHierarchy(page, `J11 ${statePrefix} mobile`);
	await assertShellComputedParity(page, `J11 ${statePrefix} mobile`);
	await scanBoosterAccessibility(page, {
		journey: 'J11',
		state: `${statePrefix}-mobile`,
		media: 'default',
	});
	await page.setViewportSize(VIEWPORTS.desktop);
}

/**
 * Read non-secret DOM state for the Blueprint export password visibility toggle
 * without ever returning password input values or running locator assertions
 * while any password field is revealed (`type="text"`).
 *
 * @param {import('@playwright/test').Page} page Active Playwright page.
 * @return {Promise<{passwordType: string|null, confirmType: string|null, togglePressed: string|null, toggleLabel: string|null}>} Safe primitive toggle state.
 */
async function readPasswordVisibilityState(page) {
	return page.evaluate(() => {
		const password = document.querySelector('[data-portability-password]');
		const confirmation = document.querySelector(
			'[data-portability-password-confirmation]'
		);
		const toggle = document.querySelector(
			'[data-portability-password-visibility]'
		);
		return {
			passwordType:
				password instanceof window.HTMLInputElement
					? password.type
					: null,
			confirmType:
				confirmation instanceof window.HTMLInputElement
					? confirmation.type
					: null,
			togglePressed:
				toggle instanceof window.HTMLButtonElement
					? toggle.getAttribute('aria-pressed')
					: null,
			toggleLabel:
				toggle instanceof window.HTMLButtonElement
					? toggle.getAttribute('aria-label')
					: null,
		};
	});
}

/**
 * Re-mask and clear all password/secret inputs in the browser DOM before
 * Playwright can capture any failure accessibility snapshot or error-context
 * artifact.
 *
 * @param {import('@playwright/test').Page} page Active Playwright page.
 * @return {Promise<void>} Resolves once secret inputs are masked and cleared.
 */
async function sanitizeSecretInputs(page) {
	await page
		.evaluate(() => {
			const toggle = document.querySelector(
				'[data-portability-password-visibility]'
			);
			const passwordInput = document.querySelector(
				'[data-portability-password]'
			);
			if (
				passwordInput instanceof window.HTMLInputElement &&
				passwordInput.type !== 'password' &&
				toggle instanceof window.HTMLButtonElement
			) {
				toggle.click();
			}
			for (const selector of [
				'[data-portability-password]',
				'[data-portability-password-confirmation]',
				'#ran-booster-portability-import-password',
				'input[type="password"]',
			]) {
				for (const input of document.querySelectorAll(selector)) {
					if (input instanceof window.HTMLInputElement) {
						input.type = 'password';
						input.value = '';
					}
				}
			}
			if (
				toggle instanceof window.HTMLButtonElement &&
				toggle.getAttribute('aria-pressed') === 'true'
			) {
				toggle.setAttribute('aria-pressed', 'false');
			}
		})
		.catch(() => {});
}

async function addSavedGitHubCredential(page, label) {
	await navigateToBoosterSection(page, 'GitHub');
	await page
		.getByRole('link', { name: 'Add credential', exact: true })
		.first()
		.click();
	const dialog = page.getByRole('dialog', {
		name: 'Add GitHub repository credential',
	});
	await expect(dialog).toBeVisible();
	await dialog.getByLabel('Label (required)').fill(label);
	await dialog.getByLabel('Credential type').selectOption('fine-grained');
	await dialog.getByLabel('Resource owner (required)').fill(CREDENTIAL_OWNER);
	await fillSecretInput(
		dialog.getByLabel('Personal access token'),
		SYNTHETIC_PAT
	);
	await dialog
		.getByRole('button', { name: 'Save credential', exact: true })
		.click();
	await expect(dialog).toHaveCount(0, { timeout: 20_000 });
}

// Secret-bearing journey: suppress failure screenshots/traces/video so revealed
// synthetic passphrases or credentials can never be written to failure artifacts.
test.use({ screenshot: 'off', trace: 'off', video: 'off' });

test.describe('J11: Transporter End-to-End Site-to-Site Migration', () => {
	test('exports sanitized and sealed Blueprints, verifies preview diff & zero-secret transfer, applies migration, and persists across Overview and Plugins @smoke', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J11 seeds managed plugins and Secure Storage credentials and executes a live Transporter migration; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		const downloadedFiles = [];
		try {
			resetE2eLogs(runtime);

			// Capture all baselines and snapshots BEFORE registering teardown cleanup or mutating state.
			const {
				preTestMaxActivityId,
				priorMaxPackageId: preTestMaxPackageId,
				priorMaxAttemptId,
				baseTeardownSteps,
			} = snapshotOwnedJourneyBaselines(runtime, SNAPSHOTTED_OPTIONS);
			const preparedStorage = prepareCleanHarnessStorage(runtime, 'j11');

			teardownSteps.push(
				[
					'downloaded-blueprints-cleanup',
					() => {
						for (const filePath of downloadedFiles) {
							const verifiedPath = assertOwnedScratchFilePath(
								runtime,
								filePath,
								'downloaded Blueprint cleanup'
							);
							fs.rmSync(verifiedPath, { force: true });
						}
					},
				],
				[
					'j11-fixtures-cleanup',
					() =>
						cleanupJ11Fixtures(
							runtime,
							preTestMaxPackageId,
							priorMaxAttemptId
						),
				],
				[
					'j11-activity-cleanup',
					() => cleanupJ11ActivityRows(runtime, preTestMaxActivityId),
				],
				[
					'harness-storage-restore',
					() => restoreHarnessStorage(preparedStorage),
				],
				...[...baseTeardownSteps].reverse()
			);

			// Seed initial /user stub so source-site credential creation validates offline.
			writeStubManifest(
				{
					user: {
						login: 'e2e-bot',
						fixture: 'j11-github-user',
						status: 200,
					},
					repositories: {},
					raw_downloads: {},
				},
				runtime
			);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			// 1. Login and provision Secure Storage + a saved GitHub credential via UI.
			await loginAsAdmin(page, runtime);
			await addSavedGitHubCredential(page, CREDENTIAL_LABEL);
			await expect(
				page.getByText(/Encrypted storage created\./).first()
			).toBeVisible({ timeout: 15_000 });

			const savedProfiles = readSavedGitHubCredentialProfiles(runtime);
			expect(savedProfiles).toHaveLength(1);
			const sourceCredentialId = savedProfiles[0].id;
			expect(savedProfiles[0].label).toBe(CREDENTIAL_LABEL);

			// Seed 3 managed source plugins (public fresh, public conflict, private credential-bound).
			seedJ11SourcePlugins(runtime, sourceCredentialId);

			// 2. Enter Transporter via Booster's section navigation (human click-path).
			await navigateToBoosterSection(page, 'Transporter');
			await expect(
				page.getByRole('heading', {
					name: 'Transporter: Booster migration tools',
					level: 2,
				})
			).toBeVisible();
			const chooserHeading = page.getByRole('heading', {
				name: 'What do you want to do on this site?',
				level: 3,
			});
			await expect(chooserHeading).toBeVisible();

			await assertNoHorizontalOverflow(page, 'J11 Transporter chooser');
			await scanBoosterAccessibility(page, {
				journey: 'J11',
				state: 'transporter-chooser-desktop',
				media: 'default',
			});

			// 3. Verify Tab traversal across mode chooser buttons, then open Create a Blueprint via Enter.
			const createBlueprintButton = page.getByRole('button', {
				name: /Create a Blueprint/i,
			});
			const chooserOpenButton = page.getByRole('button', {
				name: /Open a Blueprint/i,
			});
			await expect(createBlueprintButton).toHaveAttribute(
				'aria-expanded',
				'false'
			);
			await createBlueprintButton.focus();
			await page.keyboard.press('Tab');
			await expect(chooserOpenButton).toBeFocused();
			await page.keyboard.press('Shift+Tab');
			await expect(createBlueprintButton).toBeFocused();
			await page.keyboard.press('Enter');
			await expect(createBlueprintButton).toHaveAttribute(
				'aria-expanded',
				'true'
			);

			const exportHeading = page.getByRole('heading', {
				name: 'Create a Blueprint',
				level: 3,
			});
			await expect(exportHeading).toBeVisible();
			await expect(exportHeading).toBeFocused();

			// Exercise keyboard open/Escape dismiss on the About Blueprints popover.
			const aboutBlueprintsTrigger = page.getByRole('button', {
				name: 'About Blueprints',
				exact: true,
			});
			await expect(aboutBlueprintsTrigger).toBeVisible();
			await aboutBlueprintsTrigger.focus();
			await page.keyboard.press('Enter');
			await expect(
				page.getByText(
					'Includes managed plugin and theme settings. Optionally add saved credentials.'
				)
			).toBeVisible();
			await page.keyboard.press('Escape');
			await expect(aboutBlueprintsTrigger).toBeFocused();

			// Verify all 3 managed packages and the unchecked credential appear in Export.
			const exportSection = page.getByRole('region', {
				name: 'Create a Blueprint',
			});
			for (const pluginName of [
				FRESH_PLUGIN_NAME,
				CONFLICT_PLUGIN_NAME,
				PRIVATE_PLUGIN_NAME,
			]) {
				await expect(
					exportSection.getByRole('checkbox', {
						name: `Include ${pluginName}`,
					})
				).toBeChecked();
			}
			const exportCredentialCheckbox = exportSection.getByRole(
				'checkbox',
				{
					name: new RegExp(CREDENTIAL_LABEL),
				}
			);
			await expect(exportCredentialCheckbox).toBeVisible();
			await expect(exportCredentialCheckbox).not.toBeChecked();
			await expect(
				exportSection.getByText(
					'3 packages, no repository credentials.'
				)
			).toBeVisible();

			// 3a. Download package-only Blueprint (default safe posture: zero credentials).
			const downloadBlueprintButton = exportSection.getByRole('button', {
				name: 'Download Blueprint',
				exact: true,
			});
			await assertMinimumTargetSize(
				downloadBlueprintButton,
				'Download Blueprint button'
			);
			await assertNoElementOverlap(
				downloadBlueprintButton,
				exportSection.getByText(
					'3 packages, no repository credentials.'
				),
				'Download Blueprint button vs export summary'
			);

			const packageOnlyZipPath = await captureBlueprintDownload(
				page,
				runtime,
				'j11-package-only-blueprint.zip',
				() => downloadBlueprintButton.click()
			);
			downloadedFiles.push(packageOnlyZipPath);

			await expect(
				page
					.locator('.ran-booster-snackbar')
					.filter({ hasText: /Blueprint download started\./ })
			).toBeVisible({ timeout: 15_000 });
			await expect(
				exportSection.locator('[data-portability-export-message]')
			).toBeHidden();

			const packageOnlyInspect = inspectBlueprintZip(
				runtime,
				packageOnlyZipPath,
				[SYNTHETIC_PAT, SYNTHETIC_PASSPHRASE]
			);
			expect(packageOnlyInspect.fileBytes).toBeGreaterThan(0);
			expect(packageOnlyInspect.entries).toEqual(['blueprint.json']);
			expect(packageOnlyInspect.containsSecret).toBe(false);
			expect(packageOnlyInspect.plainSummary).toMatchObject({
				format: 'ran-booster-package-blueprint',
				credentialCount: 0,
			});
			expect(packageOnlyInspect.plainSummary.packageIdentifiers).toEqual(
				expect.arrayContaining(ALL_FIXTURE_FILES)
			);

			// 3b. Opt in to saved credential to exercise Blueprint password tools, validation & sealed export.
			await exportCredentialCheckbox.check();
			await expect(
				exportSection.getByText(
					'3 packages, 1 credential. Credential permissions have not been assessed.'
				)
			).toBeVisible();
			await expect(
				exportSection.getByText(
					'Only transfer this Blueprint between sites you control.'
				)
			).toBeVisible();

			const exportPasswordInput = exportSection.getByLabel('Password', {
				exact: true,
			});
			const exportConfirmPasswordInput = exportSection.getByLabel(
				'Confirm password',
				{ exact: true }
			);
			const generatePasswordButton = exportSection.getByRole('button', {
				name: 'Generate password',
				exact: true,
			});
			const passwordVisibilityButton = exportSection.getByRole('button', {
				name: 'Show password',
				exact: true,
			});
			await expect(exportPasswordInput).toBeVisible();
			await expect(exportConfirmPasswordInput).toBeVisible();

			// Blank passphrase validation.
			await downloadBlueprintButton.click();
			await expect(exportPasswordInput).toHaveAttribute(
				'aria-invalid',
				'true'
			);
			await expect(exportPasswordInput).toBeFocused();
			await expect(
				exportSection.getByText(
					'Choose a Blueprint password before exporting credentials.'
				)
			).toBeVisible();

			// Weak passphrase validation.
			await fillSecretInput(exportPasswordInput, WEAK_PASSPHRASE);
			await fillSecretInput(exportConfirmPasswordInput, WEAK_PASSPHRASE);
			await downloadBlueprintButton.click();
			await expect(exportPasswordInput).toHaveAttribute(
				'aria-invalid',
				'true'
			);
			await expect(
				exportSection.getByText('Password is too short or too simple.')
			).toBeVisible();

			// Mismatch passphrase validation.
			await fillSecretInput(exportPasswordInput, SYNTHETIC_PASSPHRASE);
			await fillSecretInput(exportConfirmPasswordInput, WRONG_PASSPHRASE);
			await downloadBlueprintButton.click();
			await expect(exportConfirmPasswordInput).toHaveAttribute(
				'aria-invalid',
				'true'
			);
			await expect(exportConfirmPasswordInput).toBeFocused();
			await expect(
				exportSection.getByText(
					'The passwords do not match. Nothing was exported.'
				)
			).toBeVisible();

			// Exercise Generate password & Show password visibility toggle (stable accessible name + aria-pressed).
			// Never run Playwright locator assertions while any password field is type="text":
			// Playwright captures an accessibility snapshot into error-context.md during a
			// failing expect(locator) before try/finally can run. Collect only safe primitive
			// DOM state inside try/finally, let sanitizeSecretInputs(page) re-mask and clear
			// all password inputs, and run primitive expect(...) assertions only afterward.
			let generatedPasswordCheck;
			let revealedState;
			let hiddenState;
			try {
				await generatePasswordButton.click();
				await expect(
					exportSection.getByText(
						'A secure 32-character password was generated.'
					)
				).toBeVisible();
				generatedPasswordCheck = await page.evaluate(() => {
					const password = document.querySelector(
						'[data-portability-password]'
					);
					const confirmation = document.querySelector(
						'[data-portability-password-confirmation]'
					);
					if (
						!(password instanceof window.HTMLInputElement) ||
						!(confirmation instanceof window.HTMLInputElement)
					) {
						return { equal: false, length: 0, nonEmpty: false };
					}
					const value = password.value;
					return {
						equal: value === confirmation.value,
						length: Array.from(value).length,
						nonEmpty: value.length > 0,
					};
				});

				await passwordVisibilityButton.click();
				revealedState = await readPasswordVisibilityState(page);
				await passwordVisibilityButton.click();
				hiddenState = await readPasswordVisibilityState(page);
			} finally {
				await sanitizeSecretInputs(page);
			}
			expect(generatedPasswordCheck).toEqual({
				equal: true,
				length: 32,
				nonEmpty: true,
			});
			expect(revealedState).toEqual({
				passwordType: 'text',
				confirmType: 'password',
				togglePressed: 'true',
				toggleLabel: 'Show password',
			});
			expect(hiddenState).toEqual({
				passwordType: 'password',
				confirmType: 'password',
				togglePressed: 'false',
				toggleLabel: 'Show password',
			});

			// Fill deterministic strong passphrase via fillSecretInput and scan Export desktop + mobile.
			await fillSecretInput(exportPasswordInput, SYNTHETIC_PASSPHRASE);
			await fillSecretInput(
				exportConfirmPasswordInput,
				SYNTHETIC_PASSPHRASE
			);
			await assertViewportAndAxeClean(page, 'export');

			const sealedZipPath = await captureBlueprintDownload(
				page,
				runtime,
				'j11-sealed-blueprint.zip',
				() => downloadBlueprintButton.click()
			);
			downloadedFiles.push(sealedZipPath);

			const sealedInspect = inspectBlueprintZip(runtime, sealedZipPath, [
				SYNTHETIC_PAT,
				SYNTHETIC_PASSPHRASE,
			]);
			expect(sealedInspect.fileBytes).toBeGreaterThan(0);
			expect(sealedInspect.entries).toEqual(['blueprint.sealed.json']);
			expect(sealedInspect.containsSecret).toBe(false);
			expect(sealedInspect.sealedSummary).toMatchObject({
				format: 'ran-booster-sealed-blueprint',
				version: 1,
				kdf: 'argon2id13',
			});

			// 4. Reset disposable target site's fixture-attributable state to simulate clean target.
			simulateCleanTargetSite(
				runtime,
				preTestMaxPackageId,
				sourceCredentialId
			);
			expect(readSavedGitHubCredentialProfiles(runtime)).toHaveLength(0);

			// Navigate back to Transporter via UI nav and enter Open a Blueprint.
			await navigateToBoosterSection(page, 'Overview');
			await navigateToBoosterSection(page, 'Transporter');
			await expect(chooserHeading).toBeVisible();

			const openBlueprintButton = page.getByRole('button', {
				name: /Open a Blueprint/i,
			});
			await openBlueprintButton.click();
			await expect(openBlueprintButton).toHaveAttribute(
				'aria-expanded',
				'true'
			);

			const importSection = page.getByRole('region', {
				name: 'Open a Blueprint',
			});
			const importHeading = importSection.getByRole('heading', {
				name: 'Open a Blueprint',
				level: 3,
			});
			await expect(importHeading).toBeVisible();
			await expect(importHeading).toBeFocused();

			const fileInput = importSection.getByLabel(
				'Blueprint ZIP (required)',
				{ exact: true }
			);
			const importPasswordInput = importSection.getByLabel(
				'ZIP password (optional)',
				{ exact: true }
			);
			const reviewButton = importSection.getByRole('button', {
				name: 'Review Blueprint',
				exact: true,
			});
			const applyButton = importSection.getByRole('button', {
				name: 'Apply selected changes',
				exact: true,
			});

			// 4a. Wrong passphrase on sealed Blueprint -> clear accessible HTTP 400 error & Apply disabled.
			errors.assertClean();
			await fileInput.setInputFiles(sealedZipPath);
			await fillSecretInput(importPasswordInput, WRONG_PASSPHRASE);
			const wrongPassphraseMessage =
				'Booster could not read this Blueprint. If it includes credentials, enter its ZIP password and try again.';
			const expectedOrigin = new URL(page.url()).origin;
			const wrongPassphraseResponsePromise = page.waitForResponse(
				(response) => {
					if (
						response.request().method() !== 'POST' ||
						response.status() !== 400
					) {
						return false;
					}
					try {
						return (
							new URL(response.url()).origin === expectedOrigin
						);
					} catch {
						return false;
					}
				}
			);
			await reviewButton.click();
			const wrongPassphraseResponse =
				await wrongPassphraseResponsePromise;
			expect(wrongPassphraseResponse.status()).toBe(400);

			const wrongPassphraseError = importSection.getByText(
				wrongPassphraseMessage,
				{ exact: true }
			);
			await expect(wrongPassphraseError).toBeVisible({
				timeout: 15_000,
			});
			await expect(wrongPassphraseError).toMatchAriaSnapshot(
				`- paragraph: ${wrongPassphraseMessage}`
			);
			// Booster routes dynamic error announcements through WordPress Core's
			// wp.a11y.speak(..., 'assertive') (#a11y-speak-assertive) rather than
			// adding role="alert" to updated notice containers (ran-booster-announce.js).
			// toMatchAriaSnapshot verifies exposure in Chromium's accessibility tree
			// (failing if hidden or aria-hidden="true").
			const wrongPassphraseAnnouncement = page.locator(
				'#a11y-speak-assertive'
			);
			await expect(wrongPassphraseAnnouncement).toHaveAttribute(
				'aria-live',
				'assertive'
			);
			await expect(wrongPassphraseAnnouncement).toHaveAttribute(
				'aria-atomic',
				'true'
			);
			await expect(wrongPassphraseAnnouncement).toMatchAriaSnapshot(
				`- text: ${wrongPassphraseMessage}`
			);
			await expect(applyButton).toBeDisabled();
			// Account strictly for Chromium's and HTMX's expected console entries from the intentional 400 refusal.
			expect(errors.pageErrors).toEqual([]);
			expect(
				errors.consoleErrors.filter(
					(line) =>
						line !==
							'Failed to load resource: the server responded with a status of 400 (Bad Request)' &&
						!/^Response Status Error Code 400 from /.test(line)
				)
			).toEqual([]);
			expect(errors.consoleErrors.length).toBeGreaterThanOrEqual(1);
			errors.consoleErrors.length = 0;

			await scanBoosterAccessibility(page, {
				journey: 'J11',
				state: 'import-wrong-passphrase-error',
				media: 'default',
			});

			// 4b. Correct passphrase on sealed Blueprint -> explicit opt-in credential decision required.
			await fillSecretInput(importPasswordInput, SYNTHETIC_PASSPHRASE);
			await reviewButton.click();
			await expect(
				importSection.getByText('Blueprint reviewed.')
			).toBeVisible({ timeout: 15_000 });
			const credentialReviewSection = importSection.getByRole('region', {
				name: 'Repository credentials',
			});
			await expect(
				credentialReviewSection.getByRole('heading', {
					name: 'Repository credentials',
					level: 5,
				})
			).toBeVisible();
			await expect(
				credentialReviewSection.getByRole('radio', {
					name: /Import this credential/i,
				})
			).not.toBeChecked();
			const savedCredentialRadio = credentialReviewSection.getByRole(
				'radio',
				{
					name: /Use a saved credential/i,
				}
			);
			await expect(savedCredentialRadio).toBeDisabled();
			await expect(savedCredentialRadio).not.toBeChecked();
			await expect(
				credentialReviewSection.getByText(
					'No saved credentials are available for this Git provider.'
				)
			).toBeVisible();
			await expect(
				credentialReviewSection.getByRole('combobox', {
					name: 'Saved credential',
				})
			).toHaveCount(0);
			await expect(
				credentialReviewSection.getByRole('radio', {
					name: /Leave these packages unchanged/i,
				})
			).not.toBeChecked();

			// Before any explicit credential decision, the private package remains blocked and
			// unselectable while credential import count stays zero (independent public packages
			// remain eligible, so Apply is not assumed globally disabled).
			const reviewTable = importSection.getByRole('table', {
				name: 'Packages in this import review',
			});
			await expect(reviewTable).toBeVisible();
			const sealedPrivateRow = reviewTable
				.getByRole('row')
				.filter({ hasText: PRIVATE_PLUGIN_NAME })
				.first();
			await expect(sealedPrivateRow).toContainText('Blocked');
			await expect(sealedPrivateRow).toContainText(
				'Repository access needs a target credential.'
			);
			await expect(sealedPrivateRow).toContainText('Cannot apply');
			await expect(sealedPrivateRow.getByRole('checkbox')).toHaveCount(0);
			await expect(
				importSection.getByText('Credentials to import: 0')
			).toBeVisible();
			await expect(
				importSection.getByText('Saved credentials to use: 0')
			).toBeVisible();
			expect(readSavedGitHubCredentialProfiles(runtime)).toHaveLength(0);

			// 4c. Upload the package-only Blueprint (zero secrets) and inspect Migration Preview.
			await fillSecretInput(importPasswordInput, '');
			await fileInput.setInputFiles(packageOnlyZipPath);
			await reviewButton.scrollIntoViewIfNeeded();
			await assertStableSwap(
				page,
				async () => {
					await reviewButton.click();
					await expect(
						importSection.getByText('Blueprint reviewed.')
					).toBeVisible({ timeout: 15_000 });
				},
				{ context: 'J11 review blueprint' }
			);

			await expect(reviewTable).toBeVisible();

			// Fresh plugin -> Ready to install + Install package checked.
			const freshRow = reviewTable
				.getByRole('row')
				.filter({ hasText: FRESH_PLUGIN_NAME })
				.first();
			await expect(freshRow).toContainText('Ready to install');
			await expect(freshRow).toContainText(
				'Ready to migrate; all checks passed.'
			);
			const freshCheckbox = freshRow.getByRole('checkbox', {
				name: 'Install package',
			});
			await expect(freshCheckbox).toBeChecked();

			// Conflict plugin -> Protected + Leave unchanged + expandable Package details diff.
			const conflictRow = reviewTable
				.getByRole('row')
				.filter({ hasText: CONFLICT_PLUGIN_NAME })
				.first();
			await expect(conflictRow).toContainText('Protected');
			await expect(conflictRow).toContainText(
				'Existing Booster management differs, so this package is protected.'
			);
			await expect(conflictRow).toContainText('Leave unchanged');
			await expect(conflictRow.getByRole('checkbox')).toHaveCount(0);

			const conflictDetailsTrigger = reviewTable
				.getByRole('button', {
					name: `Package details for ${CONFLICT_PLUGIN_NAME}`,
				})
				.first();
			await expect(conflictDetailsTrigger).toBeVisible();
			await conflictDetailsTrigger.focus();
			await page.keyboard.press('Enter');
			await expect(
				reviewTable.getByText('Configuration differences').first()
			).toBeVisible();
			await expect(
				reviewTable.getByText(CONFLICT_TARGET_BRANCH).first()
			).toBeVisible();

			// Private plugin -> Blocked (Repository access needs a target credential) + rebind guidance.
			const privateRow = reviewTable
				.getByRole('row')
				.filter({ hasText: PRIVATE_PLUGIN_NAME })
				.first();
			await expect(privateRow).toContainText('Blocked');
			await expect(privateRow).toContainText(
				'Repository access needs a target credential.'
			);
			await expect(privateRow).toContainText('Cannot apply');
			await expect(privateRow).toContainText(
				'No saved credentials are available for this Git provider.'
			);
			await expect(
				privateRow.getByRole('link', {
					name: 'Manage repository credentials',
					exact: true,
				})
			).toBeVisible();

			// Apply summary confirms zero credentials imported and Deployment remains Disabled.
			await expect(
				importSection.getByText('Package changes: 1')
			).toBeVisible();
			await expect(
				importSection.getByText('Credentials to import: 0')
			).toBeVisible();
			await expect(
				importSection.getByText('Saved credentials to use: 0')
			).toBeVisible();
			await expect(
				importSection.getByText('Deployment will remain Disabled.')
			).toBeVisible();

			await assertMinimumTargetSize(
				applyButton,
				'Apply selected changes button'
			);
			await assertNoElementOverlap(
				reviewButton,
				fileInput,
				'Review Blueprint button vs Blueprint ZIP file input'
			);
			await assertNoElementOverlap(
				applyButton,
				reviewTable,
				'Apply selected changes button vs review table'
			);

			// Scan Migration Preview at desktop and mobile viewports.
			await assertViewportAndAxeClean(page, 'migration-preview');

			// 5. Apply migration and confirm Post-Apply results + refreshed preview state.
			await expect(applyButton).toBeEnabled();
			await applyButton.click();

			await expect(
				importSection.getByText(
					'Package installed and managed by Booster with deployment disabled. Re-enable deployment deliberately when this site is ready.'
				)
			).toBeVisible({ timeout: 25_000 });
			await expect(
				importSection.getByText('All selected changes were applied.')
			).toBeVisible({ timeout: 25_000 });

			const refreshedFreshRow = reviewTable
				.getByRole('row')
				.filter({ hasText: FRESH_PLUGIN_NAME })
				.first();
			await expect(refreshedFreshRow).toContainText('Already managed');
			await expect(refreshedFreshRow).toContainText('No change');

			// Post-Apply desktop, mobile, and forced-colors + reduced-motion scans.
			await assertViewportAndAxeClean(page, 'post-apply', {
				includeForcedColors: true,
			});

			// 6. Navigate via Booster nav to Overview and Plugins to confirm UI + reload persistence.
			await navigateToBoosterSection(page, 'Overview');
			await expect(
				page.getByRole('heading', { name: 'Overview', level: 2 })
			).toBeVisible();
			await expect(
				page.getByRole('heading', {
					name: 'Managed packages',
					level: 3,
				})
			).toBeVisible();
			await expect(
				page.getByRole('group', { name: 'Plugins' })
			).toContainText('2');
			const recentActivityRegion = page.getByRole('region', {
				name: 'Recent activity',
			});
			await expect(recentActivityRegion).toBeVisible();
			await expect(
				recentActivityRegion
					.getByRole('listitem')
					.filter({
						has: page.getByRole('link', {
							name: FRESH_PLUGIN_NAME,
						}),
					})
					.first()
			).toBeVisible();

			await page.reload({ waitUntil: 'domcontentloaded' });
			await expect(
				page.getByRole('group', { name: 'Plugins' })
			).toContainText('2');

			await navigateToBoosterSection(page, 'Plugins');
			await expect(
				page.getByRole('heading', { name: 'Managed Plugins', level: 2 })
			).toBeVisible();

			const migratedPluginRow = page
				.getByRole('row')
				.filter({ hasText: FRESH_PLUGIN_NAME })
				.first();
			await expect(migratedPluginRow).toBeVisible();
			await expect(migratedPluginRow).toContainText(FRESH_PLUGIN_REPO);
			await expect(migratedPluginRow).toContainText('Disabled');

			const conflictPluginRow = page
				.getByRole('row')
				.filter({ hasText: CONFLICT_PLUGIN_NAME })
				.first();
			await expect(conflictPluginRow).toBeVisible();
			await expect(conflictPluginRow).toContainText(
				CONFLICT_TARGET_BRANCH
			);

			await expect(
				page.getByRole('row').filter({ hasText: PRIVATE_PLUGIN_NAME })
			).toHaveCount(0);

			await page.reload({ waitUntil: 'domcontentloaded' });
			await expect(migratedPluginRow).toBeVisible();
			await expect(migratedPluginRow).toContainText('Disabled');
			await expect(conflictPluginRow).toBeVisible();
			await expect(
				page.getByRole('row').filter({ hasText: PRIVATE_PLUGIN_NAME })
			).toHaveCount(0);

			// 7. Durable DB + encrypted store readback confirming migration and zero secret transfer.
			const targetState = readJ11TargetState(
				runtime,
				preTestMaxPackageId
			);
			expect(targetState.freshPluginInstalled).toBe(true);
			expect(targetState.freshPluginVersion).toBe('1.2.0');
			expect(targetState.freshPluginActive).toBe(false);
			expect(targetState.githubCredentialCount).toBe(0);

			expect(targetState.rowsByPackage[FRESH_PLUGIN_FILE]).toHaveLength(
				1
			);
			expect(
				targetState.rowsByPackage[FRESH_PLUGIN_FILE][0]
			).toMatchObject({
				package: FRESH_PLUGIN_FILE,
				repository: FRESH_PLUGIN_REPO,
				branch: 'main',
				source: 'branch',
				deployment_policy: 'disabled',
				provider: 'gh',
			});
			expect(
				String(
					targetState.rowsByPackage[FRESH_PLUGIN_FILE][0]
						.credential_id || ''
				)
			).toBe('');

			expect(
				targetState.rowsByPackage[CONFLICT_PLUGIN_FILE]
			).toHaveLength(1);
			expect(
				targetState.rowsByPackage[CONFLICT_PLUGIN_FILE][0]
			).toMatchObject({
				package: CONFLICT_PLUGIN_FILE,
				branch: CONFLICT_TARGET_BRANCH,
				provider: 'gh',
			});

			expect(targetState.rowsByPackage[PRIVATE_PLUGIN_FILE]).toHaveLength(
				0
			);

			assertZeroBlockedOutbound(runtime);
			await assertNoPhpErrors(page, {
				logOffset: phpLogOffset,
				runtime,
			});
			errors.assertClean();
		} finally {
			await sanitizeSecretInputs(page);
			runTeardownSteps(teardownSteps);
		}
	});

	test('paginated credential-decision refresh preserves unchecked rows (0 selected), lookup radios, and batch cursor while synchronously locking Apply during debounce and unset-target windows', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J11 paginated HTMX review parity requires a fresh harness-owned self-bootstrapped site.'
		);

		const blueprintPath = assertOwnedScratchFilePath(
			runtime,
			path.join(runtime.scratchDir, 'j11-paginated-sealed-blueprint.zip'),
			'J11 paginated Blueprint write'
		);
		const teardownSteps = [];
		const repoSpec = (slug, id, sha, opts = {}) => ({
			...buildStubRepository({
				id,
				slug,
				repo: `e2e-fixtures/${slug}`,
				owner: CREDENTIAL_OWNER,
				privateRepo: Boolean(opts.privateRepo),
				branches: { main: { sha: sha.repeat(40), directories: [] } },
			}),
			...(opts.delayMs ? { delay_ms: opts.delayMs } : {}),
		});
		const paginatedManifest = (delayAlphaMs) => ({
			user: { login: 'e2e-bot', fixture: 'j11-github-user', status: 200 },
			repositories: {
				'e2e-fixtures/e2e-j11-paginated-a': repoSpec(
					'e2e-j11-paginated-a',
					'911201',
					'a',
					{ delayMs: delayAlphaMs }
				),
				'e2e-fixtures/e2e-j11-paginated-b': repoSpec(
					'e2e-j11-paginated-b',
					'911202',
					'b'
				),
				'e2e-fixtures/e2e-j11-paginated-c': repoSpec(
					'e2e-j11-paginated-c',
					'911203',
					'c',
					{ privateRepo: true }
				),
			},
			raw_downloads: {},
		});

		try {
			resetE2eLogs(runtime);
			const { baseTeardownSteps } = snapshotOwnedJourneyBaselines(
				runtime,
				SNAPSHOTTED_OPTIONS
			);
			const preparedStorage = prepareCleanHarnessStorage(
				runtime,
				'j11-paginated'
			);
			teardownSteps.push(
				[
					'paginated-blueprint-cleanup',
					() => fs.rmSync(blueprintPath, { force: true }),
				],
				[
					'harness-storage-restore',
					() => restoreHarnessStorage(preparedStorage),
				],
				...[...baseTeardownSteps].reverse()
			);

			writeStubManifest(paginatedManifest(8200), runtime);
			wpEval(
				`
				$p = json_decode( (string) file_get_contents( 'php://stdin' ), true );
				$pkgs = array(
					new RAN\\Portability\\BlueprintPackage( 'plugin', 'e2e-j11-paginated-a/e2e-j11-paginated-a.php', 'E2E J11 Paginated Alpha', 'gh', '911201', 'e2e-fixtures/e2e-j11-paginated-a', 'main', null ),
					new RAN\\Portability\\BlueprintPackage( 'plugin', 'e2e-j11-paginated-b/e2e-j11-paginated-b.php', 'E2E J11 Paginated Bravo', 'gh', '911202', 'e2e-fixtures/e2e-j11-paginated-b', 'main', null ),
					new RAN\\Portability\\BlueprintPackage( 'plugin', 'e2e-j11-paginated-c/e2e-j11-paginated-c.php', 'E2E J11 Paginated Charlie', 'gh', '911203', 'e2e-fixtures/e2e-j11-paginated-c', 'main', null ),
				);
				$cred = new RAN\\Portability\\BlueprintCredential( 'gh', 'E2E J11 Dual-Use Credential', 'fine-grained', array( 'owner' => 'e2e-fixtures' ), (string) $p['pat'], array( array( 'type' => 'plugin', 'identifier' => 'e2e-j11-paginated-c/e2e-j11-paginated-c.php' ) ), true );
				( new RAN\\Portability\\BlueprintArchive() )->write_to( (string) $p['zipPath'], new RAN\\Portability\\PackageBlueprint( $pkgs, array( $cred ) ), (string) $p['password'] );
				echo 'ok';
				`,
				{},
				{
					runtime,
					input: JSON.stringify({
						zipPath: blueprintPath,
						password: SYNTHETIC_PASSPHRASE,
						pat: SYNTHETIC_PAT,
					}),
				}
			);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);
			await loginAsAdmin(page, runtime);
			await addSavedGitHubCredential(
				page,
				'E2E J11 Target Saved Credential'
			);
			const targetCredentialId =
				readSavedGitHubCredentialProfiles(runtime)[0].id;

			await navigateToBoosterSection(page, 'Transporter');
			await page
				.getByRole('button', { name: /Open a Blueprint/i })
				.click();
			const importSection = page.getByRole('region', {
				name: 'Open a Blueprint',
			});
			const reviewButton = importSection.getByRole('button', {
				name: 'Review Blueprint',
				exact: true,
			});
			const applyButton = importSection.getByRole('button', {
				name: 'Apply selected changes',
				exact: true,
			});

			// Batch 1 hits the 8.0s preview time budget after Alpha -> review_start = 1.
			await importSection
				.getByLabel('Blueprint ZIP (required)', { exact: true })
				.setInputFiles(blueprintPath);
			await fillSecretInput(
				importSection.getByLabel('ZIP password (optional)', {
					exact: true,
				}),
				SYNTHETIC_PASSPHRASE
			);
			await reviewButton.click();
			await expect(
				importSection.getByText('Blueprint reviewed.')
			).toBeVisible({ timeout: 30_000 });
			await expect(
				importSection.locator('input[data-portability-review-start]')
			).toHaveValue('1');

			// Advance to Batch 2 (review_current_start = 1 > 0).
			writeStubManifest(paginatedManifest(0), runtime);
			await reviewButton.click();
			await expect(
				importSection.locator(
					'input[data-portability-review-current-start]'
				)
			).toHaveValue('1', { timeout: 15_000 });

			// Uncheck every selectable row (0 rows checked) and pick Lookup = Import this credential.
			const rowCheckboxes = importSection.locator(
				'input[data-portability-select]'
			);
			await expect(rowCheckboxes).toHaveCount(2);
			for (let i = 0; i < 2; i++) {
				if (await rowCheckboxes.nth(i).isChecked()) {
					await rowCheckboxes.nth(i).uncheck();
				}
			}
			await expect(
				importSection.locator('[data-portability-selected-count]')
			).toHaveText('0 selected');
			await expect(applyButton).toBeDisabled();

			const lookupImport = importSection.locator(
				'#ran-booster-portability-credentials-lookup-0 input[data-portability-lookup-action][value="import"]'
			);
			await lookupImport.check();
			await expect(applyButton).toBeEnabled();

			// 1. Unset-target window synchronously disables Apply without firing HTMX.
			const credGroup = importSection.locator(
				'[data-portability-credential-group][data-portability-credential-ordinal="0"]'
			);
			const targetSelect = credGroup.locator(
				'select[data-portability-credential-target]'
			);
			await credGroup
				.locator(
					'input[data-portability-credential-action][value="target"]'
				)
				.check();
			await expect(targetSelect).toBeFocused();
			await expect(applyButton).toBeDisabled();

			// 2. Debounce (150ms) and in-flight refresh keep Apply locked; verify multipart HTMX state fields.
			let releaseRefresh;
			let capturedBody = '';
			let refreshCount = 0;
			const holdRefresh = new Promise((resolve) => {
				releaseRefresh = resolve;
			});
			await page.route('**/admin-ajax.php', async (route) => {
				const raw =
					route.request().postDataBuffer()?.toString('latin1') || '';
				if (
					route.request().headers()['hx-request'] === 'true' &&
					raw.includes('ran_booster_preview_blueprint')
				) {
					refreshCount += 1;
					capturedBody = raw;
					await holdRefresh;
				}
				await route.continue();
			});

			await targetSelect.selectOption(targetCredentialId);
			await expect(applyButton).toBeDisabled();
			expect(refreshCount).toBe(0);

			await expect.poll(() => refreshCount, { timeout: 5_000 }).toBe(1);
			await expect(applyButton).toBeDisabled();
			const refreshDone = page.waitForResponse(
				(res) =>
					res.request().method() === 'POST' &&
					res.url().includes('admin-ajax.php') &&
					res.status() === 200
			);
			releaseRefresh();
			await refreshDone;
			await page.unroute('**/admin-ajax.php');

			expect(capturedBody).toContain('selected_rows_submitted');
			expect(capturedBody).not.toContain('selected_rows[]');
			expect(capturedBody).toContain('review_current_start');
			expect(capturedBody).toContain('lookup_decisions[0][action]');

			// 3. Post-refresh parity: cursor=1, 0 rows checked, Charlie Ready to install, lookup=import, Apply enabled.
			await expect(
				importSection.locator(
					'input[data-portability-review-current-start]'
				)
			).toHaveValue('1');
			await expect(
				importSection
					.getByRole('row')
					.filter({ hasText: 'E2E J11 Paginated Charlie' })
					.first()
			).toContainText('Ready to install');
			await expect(
				importSection.locator('input[data-portability-select]:checked')
			).toHaveCount(0);
			await expect(
				importSection.locator('[data-portability-selected-count]')
			).toHaveText('0 selected');
			await expect(lookupImport).toBeChecked();
			await expect(applyButton).toBeEnabled();

			// 4. Clearing target <select> back to "" synchronously re-locks Apply without firing HTTP 400.
			let clearRequests = 0;
			await page.route('**/admin-ajax.php', async (route) => {
				if (route.request().headers()['hx-request'] === 'true') {
					clearRequests += 1;
				}
				await route.continue();
			});
			await targetSelect.selectOption('');
			await expect(applyButton).toBeDisabled();
			await expect
				.poll(
					() =>
						page.evaluate(
							() =>
								new Promise((r) =>
									window.setTimeout(() => r(true), 220)
								)
						),
					{ timeout: 2_000 }
				)
				.toBe(true);
			expect(clearRequests).toBe(0);
			await expect(applyButton).toBeDisabled();
			await page.unroute('**/admin-ajax.php');

			await scanBoosterAccessibility(page, {
				journey: 'J11',
				state: 'paginated-htmx-credential-refresh',
				media: 'default',
			});
			assertZeroBlockedOutbound(runtime);
			await assertNoPhpErrors(page, {
				logOffset: phpLogOffset,
				runtime,
			});
			errors.assertClean();
		} finally {
			await page.unroute('**/admin-ajax.php').catch(() => {});
			await sanitizeSecretInputs(page);
			runTeardownSteps(teardownSteps);
		}
	});
});
