/**
 * Targeted Theme Journey J14: Theme Edit & Source Switch (Branch <-> Releases) (#1046).
 *
 * Full-suite journey (non-smoke) plus a dedicated `@nojs` native-PRG variant.
 * Both variants seed a managed Branch theme inside `WP_CONTENT_DIR/themes/`,
 * mutate `wp_ran_booster_packages` (`package_type = 2`), and switch sources
 * against the deterministic loopback provider stub, so both are strictly gated
 * to a fresh harness-owned self-bootstrapped site (`isHarnessOwnedSite(runtime)`).
 *
 * Verifies:
 * - Human click-path navigation via WordPress admin sidebar -> Booster Themes ->
 *   Edit Theme (`page=ran-booster-themes&package=<slug>`).
 * - Switch to Releases: keyboard disclosure open (`Enter`), 8-of-8 readiness
 *   check, confirmation dialog with keyboard `Escape` cancel + focus return,
 *   consent-gated switch (`v1.0.0 -> v2.0.0`), reload persistence, durable DB
 *   (`package_type = 2`, `source = 'release_asset'`) and `style.css` verification.
 * - Switch back to Branch: keyboard disclosure open (`Enter`), Step 1 branch
 *   validation (`Look up` on `develop`), Step 2 confirmation dialog with
 *   keyboard `Escape` cancel + focus return, consent-gated switch
 *   (`v2.0.0 -> v2.1.0`), reload persistence, durable DB (`source = 'branch'`,
 *   `branch = 'develop'`) and `style.css` verification, and `page=ran-booster-themes`
 *   routing preserved end-to-end.
 * - Full `@nojs` native PRG parity for both Branch -> Releases and Releases -> Branch.
 * - Scoped Axe WCAG 2.2 AA scans (`RAN_E2E_AXE_MODE=enforce`) at desktop
 *   (`1280x800`), mobile (`390x844`), and `forcedColors: 'active'` +
 *   `reducedMotion: 'reduce'`, zero horizontal overflow, zero blocked outbound
 *   WordPress HTTP API calls, and zero console/page/PHP errors.
 */

import { expect, test } from '@playwright/test';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { scanBoosterAccessibility } from '../helpers/axe.mjs';
import { assertNoHorizontalOverflow, VIEWPORTS } from '../helpers/geometry.mjs';
import {
	assertNonNegativeSafeInt,
	buildOwnedSiteCustodyEnv,
	FAIL_CLOSED_WPDB_HELPERS_PHP,
	OWNED_SITE_CUSTODY_GUARD_PHP,
	parseNonNegativeSafeInt,
	readMaxActivityId,
	restoreDeploymentWakeupCron,
	restoreOptions,
	runTeardownSteps,
	snapshotDeploymentWakeupCron,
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

const THEME_SLUG = 'e2e-j14-switch-theme';
const THEME_NAME = 'E2E J14 Switch Theme';
const THEME_REPO = `e2e-fixtures/${THEME_SLUG}`;
const THEME_REPO_ID = '914101';
const THEME_UPDATE_URI = `https://github.com/${THEME_REPO}`;

const TARGET_RETURN_BRANCH = 'develop';
const MAIN_SHA = 'a'.repeat(40);
const DEVELOP_SHA = 'd'.repeat(40);
const RELEASE_V2_SHA = 'b'.repeat(40);
const RELEASE_V1_SHA = 'c'.repeat(40);

const J14_SLUG_PATTERN = '/\\Ae2e-j14-[a-z0-9-]+\\z/';
const SNAPSHOTTED_OPTIONS = [
	'ran_booster_general_settings',
	'ran_booster_overview_presentation',
	'ran_booster_repository_branch_check_evidence',
	'ran_booster_switch_to_releases_check',
];

const THEME_CUSTODY_HELPERS_PHP = `
	$theme_raw  = rtrim( (string) get_theme_root(), '/\\\\' );
	$theme_root = realpath( $theme_raw );
	if ( false === $theme_root || is_link( $theme_raw )
		|| ! str_starts_with( $theme_root, $content_root . DIRECTORY_SEPARATOR )
		|| $theme_root !== $content_root . DIRECTORY_SEPARATOR . 'themes' ) {
		throw new RuntimeException( 'Refusing destructive theme E2E mutation: theme root custody verification failed.' );
	}
	$active_stylesheet = (string) get_stylesheet();
	$active_template   = (string) get_template();
	$assert_theme_fixture_tree_safe = static function ( string $dir, string $slug, string $slug_pattern ) use ( $theme_root, $active_stylesheet, $active_template ): ?string {
		if ( 1 !== preg_match( $slug_pattern, $slug ) ) {
			throw new RuntimeException( 'Refusing theme fixture mutation for disallowed slug: ' . $slug );
		}
		if ( $slug === $active_stylesheet || $slug === $active_template ) {
			throw new RuntimeException( 'Refusing theme fixture mutation targeting active WordPress theme.' );
		}
		$expected_dir = $theme_root . DIRECTORY_SEPARATOR . $slug;
		if ( $dir !== $expected_dir ) {
			throw new RuntimeException( 'Theme fixture path does not match canonical WP_CONTENT_DIR/themes child.' );
		}
		if ( ! file_exists( $dir ) && ! is_link( $dir ) ) {
			return null;
		}
		if ( is_link( $dir ) || ! is_dir( $dir ) ) {
			throw new RuntimeException( 'Refusing to mutate symlinked or non-directory theme fixture path.' );
		}
		$real_dir = realpath( $dir );
		if ( false === $real_dir || $real_dir !== $expected_dir || ! str_starts_with( $real_dir, $theme_root . DIRECTORY_SEPARATOR ) ) {
			throw new RuntimeException( 'Theme fixture directory escaped verified canonical WP_CONTENT_DIR/themes.' );
		}
		$check_it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $real_dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);
		foreach ( $check_it as $entry ) {
			$entry_path = $entry->getPathname();
			if ( $entry->isLink() || is_link( $entry_path ) ) {
				throw new RuntimeException( 'Refusing to mutate theme fixture directory containing a symlink.' );
			}
			$real_entry = realpath( $entry_path );
			if ( false === $real_entry || ! str_starts_with( $real_entry, $real_dir . DIRECTORY_SEPARATOR ) ) {
				throw new RuntimeException( 'Theme fixture entry escaped verified theme fixture directory.' );
			}
		}
		return $real_dir;
	};
	$assert_theme_fixture_absent = static function ( string $slug, string $slug_pattern ) use ( $theme_root, $active_stylesheet, $active_template ): void {
		if ( 1 !== preg_match( $slug_pattern, $slug ) ) {
			throw new RuntimeException( 'Refusing theme fixture check for disallowed slug: ' . $slug );
		}
		if ( $slug === $active_stylesheet || $slug === $active_template ) {
			throw new RuntimeException( 'Refusing theme fixture setup targeting active WordPress theme.' );
		}
		$dir = $theme_root . DIRECTORY_SEPARATOR . $slug;
		if ( file_exists( $dir ) || is_link( $dir ) ) {
			throw new RuntimeException( 'Refusing theme fixture setup: pre-existing path already exists on disk for slug: ' . $slug );
		}
	};
	$remove_verified_theme_fixture_dir = static function ( string $slug, string $slug_pattern ) use ( $theme_root, $assert_theme_fixture_tree_safe ): void {
		$dir      = $theme_root . DIRECTORY_SEPARATOR . $slug;
		$real_dir = $assert_theme_fixture_tree_safe( $dir, $slug, $slug_pattern );
		if ( null === $real_dir ) {
			return;
		}
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $real_dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $entry ) {
			$entry_path = $entry->getPathname();
			if ( $entry->isLink() || is_link( $entry_path ) ) {
				throw new RuntimeException( 'Refusing to unlink symlink inside theme fixture directory.' );
			}
			$entry->isDir() ? rmdir( $entry_path ) : unlink( $entry_path );
		}
		rmdir( $real_dir );
	};
`;

function sha256File(filePath) {
	const hash = crypto.createHash('sha256');
	hash.update(fs.readFileSync(filePath));
	return hash.digest('hex');
}

function assertOwnedScratchFilePath(runtime, filePath, label) {
	const canonicalScratch = fs.realpathSync(runtime.scratchDir);
	const resolvedFile = path.resolve(filePath);
	if (!resolvedFile.startsWith(`${canonicalScratch}${path.sep}`)) {
		throw new Error(
			`Refusing J14 ${label}: target path escaped verified scratchDir.`
		);
	}
	try {
		if (fs.lstatSync(resolvedFile).isSymbolicLink()) {
			throw new Error(
				`Refusing J14 ${label}: target file path is a symlink.`
			);
		}
	} catch (error) {
		if (!error || error.code !== 'ENOENT') {
			throw error;
		}
	}
	return resolvedFile;
}

function assertOwnedFixtureFilePath(runtime, filePath) {
	const canonicalScratch = fs.realpathSync(runtime.scratchDir);
	const canonicalFixtures = fs.realpathSync(runtime.fixturesDir);
	if (
		!canonicalFixtures.startsWith(`${canonicalScratch}${path.sep}`) ||
		fs.lstatSync(runtime.fixturesDir).isSymbolicLink()
	) {
		throw new Error(
			'Refusing J14 fixture write: fixturesDir escaped verified scratchDir.'
		);
	}
	const resolvedFile = path.resolve(filePath);
	if (!resolvedFile.startsWith(`${canonicalFixtures}${path.sep}`)) {
		throw new Error(
			'Refusing J14 fixture write: target path escaped verified fixturesDir.'
		);
	}
	try {
		if (fs.lstatSync(resolvedFile).isSymbolicLink()) {
			throw new Error(
				'Refusing J14 fixture write: target file path is a symlink.'
			);
		}
	} catch (error) {
		if (!error || error.code !== 'ENOENT') {
			throw error;
		}
	}
	return resolvedFile;
}

function snapshotStubManifest(runtime) {
	const manifestPath = assertOwnedScratchFilePath(
		runtime,
		runtime.stubManifestPath,
		'manifest snapshot'
	);
	if (!fs.existsSync(manifestPath)) {
		return { exists: false, raw: null };
	}
	return {
		exists: true,
		raw: fs.readFileSync(manifestPath, 'utf8'),
	};
}

function restoreStubManifest(runtime, snapshot) {
	const manifestPath = assertOwnedScratchFilePath(
		runtime,
		runtime.stubManifestPath,
		'manifest restore'
	);
	if (!snapshot || !snapshot.exists) {
		fs.rmSync(manifestPath, { force: true });
		return;
	}
	const tmpPath = `${manifestPath}.tmp`;
	fs.writeFileSync(tmpPath, snapshot.raw, 'utf8');
	fs.renameSync(tmpPath, manifestPath);
}

function readMaxPackageId(runtime) {
	return parseNonNegativeSafeInt(
		wpEval(
			`
			${FAIL_CLOSED_WPDB_HELPERS_PHP}
			echo $wpdb_read_max_id( ran_booster_table_name(), 'Failed to read max package ID' );
			`,
			{},
			{ runtime }
		),
		'max package ID'
	);
}

function readMaxDeploymentAttemptId(runtime) {
	return parseNonNegativeSafeInt(
		wpEval(
			`
			${FAIL_CLOSED_WPDB_HELPERS_PHP}
			$table = $wpdb->prefix . 'ran_booster_deployment_attempts';
			echo $wpdb_read_max_id( $table, 'Failed to read max deployment attempt ID' );
			`,
			{},
			{ runtime }
		),
		'max deployment attempt ID'
	);
}

function assertNoPreExistingJ14Collisions(runtime) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${THEME_CUSTODY_HELPERS_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$table        = ran_booster_table_name();
		$slug_pattern = '${J14_SLUG_PATTERN}';
		$slug         = (string) getenv( 'E2E_J14_SLUG' );

		$assert_theme_fixture_absent( $slug, $slug_pattern );
		$existing_rows = $wpdb_select_rows(
			$wpdb->prepare(
				"SELECT id, provider, package FROM {$table} WHERE package_type = 2 AND package = %s",
				$slug
			),
			'Failed to check for pre-existing J14 managed theme row'
		);
		if ( array() !== $existing_rows ) {
			throw new RuntimeException( 'Refusing J14 setup: pre-existing managed theme row found for slug: ' . $slug );
		}
		`,
		{
			...custodyEnv,
			E2E_J14_SLUG: THEME_SLUG,
		},
		{ runtime }
	);
}

function seedJ14Fixtures(runtime) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const releaseV2ZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${THEME_SLUG}-2.0.0.zip`)
	);
	const releaseV1ZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${THEME_SLUG}-1.0.0.zip`)
	);
	const mainBranchZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${THEME_SLUG}-main.zip`)
	);
	const developBranchZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${THEME_SLUG}-develop.zip`)
	);

	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${THEME_CUSTODY_HELPERS_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$table        = ran_booster_table_name();
		$slug_pattern = '${J14_SLUG_PATTERN}';
		$slug         = (string) getenv( 'E2E_J14_SLUG' );
		$name         = (string) getenv( 'E2E_J14_NAME' );
		$repo         = (string) getenv( 'E2E_J14_REPO' );
		$repo_id      = (string) getenv( 'E2E_J14_REPO_ID' );
		$update_uri   = (string) getenv( 'E2E_J14_UPDATE_URI' );

		$assert_theme_fixture_absent( $slug, $slug_pattern );
		$existing_rows = $wpdb_select_rows(
			$wpdb->prepare(
				"SELECT id, provider, package FROM {$table} WHERE package_type = 2 AND package = %s",
				$slug
			),
			'Failed to verify absence of pre-existing J14 managed theme row'
		);
		if ( array() !== $existing_rows ) {
			throw new RuntimeException( 'Refusing J14 setup: pre-existing managed theme row found for slug: ' . $slug );
		}

		$dir = $theme_root . DIRECTORY_SEPARATOR . $slug;
		wp_mkdir_p( $dir );
		$real_dir = $assert_theme_fixture_tree_safe( $dir, $slug, $slug_pattern );
		if ( null === $real_dir ) {
			throw new RuntimeException( 'Failed to create verified J14 theme fixture directory.' );
		}

		$build_style = static function ( string $version, string $desc ) use ( $name, $update_uri ): string {
			return "/*\\nTheme Name: " . $name
				. "\\nVersion: " . $version
				. "\\nRequires at least: 7.0\\nRequires PHP: 8.3\\nUpdate URI: " . $update_uri
				. "\\nDescription: " . $desc . "\\n*/\\n";
		};

		file_put_contents( $real_dir . DIRECTORY_SEPARATOR . 'style.css', $build_style( '1.0.0', 'Seeded J14 branch theme' ) );
		file_put_contents( $real_dir . DIRECTORY_SEPARATOR . 'index.php', chr( 60 ) . "?php\\n" );

		$wpdb_insert_row(
			$table,
			array(
				'package'                => $slug,
				'repository'             => $repo,
				'branch'                 => 'main',
				'subdirectory'           => '',
				'package_type'           => 2,
				'deployment_policy'      => 'manual',
				'source'                 => 'branch',
				'source_revision'        => 1,
				'provider'               => 'gh',
				'provider_repository_id' => $repo_id,
				'adoption_token'         => RAN\\AdoptionIdentity::create( 'gh', $repo_id ),
				'private'                => 0,
			),
			'Failed to insert J14 managed theme row'
		);

		$make_zip = static function ( string $zip_path, string $root_dir, string $version, string $desc ) use ( $build_style ): void {
			if ( is_link( $zip_path ) ) {
				throw new RuntimeException( 'Refusing to write symlinked J14 ZIP path.' );
			}
			if ( file_exists( $zip_path ) ) {
				unlink( $zip_path );
			}
			$zip = new ZipArchive();
			if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				throw new RuntimeException( 'Failed to create J14 theme ZIP.' );
			}
			$zip->addFromString( $root_dir . '/style.css', $build_style( $version, $desc ) );
			$zip->addFromString( $root_dir . '/index.php', chr( 60 ) . "?php\\n" );
			$zip->close();
		};

		$make_zip( (string) getenv( 'E2E_J14_REL_V2_ZIP' ), $slug, '2.0.0', 'Published theme release 2.0.0' );
		$make_zip( (string) getenv( 'E2E_J14_REL_V1_ZIP' ), $slug, '1.0.0', 'Published theme release 1.0.0' );
		$make_zip( (string) getenv( 'E2E_J14_MAIN_ZIP' ), $slug . '-aaaaaaa', '1.0.0', 'Main branch theme build' );
		$make_zip( (string) getenv( 'E2E_J14_DEVELOP_ZIP' ), $slug . '-ddddddd', '2.1.0', 'Develop branch theme build' );

		delete_transient( 'ran_booster_check_off_' . md5( 'theme' . "\\0" . $slug ) );
		delete_transient( 'ran_booster_switch_check_' . md5( 'theme' . "\\0" . $slug . "\\0" . 'stable' ) );
		delete_transient( 'ran_booster_switch_check_' . md5( 'theme' . "\\0" . $slug . "\\0" . 'prerelease' ) );
		wp_clean_themes_cache( true );
		`,
		{
			...custodyEnv,
			E2E_J14_SLUG: THEME_SLUG,
			E2E_J14_NAME: THEME_NAME,
			E2E_J14_REPO: THEME_REPO,
			E2E_J14_REPO_ID: THEME_REPO_ID,
			E2E_J14_UPDATE_URI: THEME_UPDATE_URI,
			E2E_J14_REL_V2_ZIP: releaseV2ZipPath,
			E2E_J14_REL_V1_ZIP: releaseV1ZipPath,
			E2E_J14_MAIN_ZIP: mainBranchZipPath,
			E2E_J14_DEVELOP_ZIP: developBranchZipPath,
		},
		{ runtime }
	);

	for (const zipPath of [
		releaseV2ZipPath,
		releaseV1ZipPath,
		mainBranchZipPath,
		developBranchZipPath,
	]) {
		expect(fs.existsSync(zipPath)).toBe(true);
	}

	const relV2Stat = fs.statSync(releaseV2ZipPath);
	const relV2Sha = sha256File(releaseV2ZipPath);
	const relV1Stat = fs.statSync(releaseV1ZipPath);
	const relV1Sha = sha256File(releaseV1ZipPath);

	writeStubManifest(
		{
			repositories: {
				[THEME_REPO]: {
					id: Number(THEME_REPO_ID),
					name: THEME_SLUG,
					full_name: THEME_REPO,
					private: false,
					default_branch: 'main',
					html_url: THEME_UPDATE_URI,
					owner: { login: 'e2e-fixtures' },
					branches: {
						main: {
							sha: MAIN_SHA,
							zip_path: mainBranchZipPath,
							directories: [],
						},
						[TARGET_RETURN_BRANCH]: {
							sha: DEVELOP_SHA,
							zip_path: developBranchZipPath,
							directories: [],
						},
					},
					releases: [
						{
							id: 1402,
							tag_name: 'v2.0.0',
							commit_sha: RELEASE_V2_SHA,
							draft: false,
							prerelease: false,
							immutable: false,
							published_at: '2026-11-22T00:00:00Z',
							html_url: `${THEME_UPDATE_URI}/releases/tag/v2.0.0`,
							assets: [
								{
									id: 2402,
									name: path.basename(releaseV2ZipPath),
									size: relV2Stat.size,
									state: 'uploaded',
									digest: `sha256:${relV2Sha}`,
									browser_download_url: `https://api.github.com/repos/${THEME_REPO}/releases/assets/2402`,
									file_path: releaseV2ZipPath,
								},
							],
						},
						{
							id: 1401,
							tag_name: 'v1.0.0',
							commit_sha: RELEASE_V1_SHA,
							draft: false,
							prerelease: false,
							immutable: false,
							published_at: '2026-11-21T00:00:00Z',
							html_url: `${THEME_UPDATE_URI}/releases/tag/v1.0.0`,
							assets: [
								{
									id: 2401,
									name: path.basename(releaseV1ZipPath),
									size: relV1Stat.size,
									state: 'uploaded',
									digest: `sha256:${relV1Sha}`,
									browser_download_url: `https://api.github.com/repos/${THEME_REPO}/releases/assets/2401`,
									file_path: releaseV1ZipPath,
								},
							],
						},
					],
				},
			},
			raw_downloads: {},
		},
		runtime
	);
}

function cleanupJ14Fixtures(runtime, minPackageId, minAttemptId) {
	assertNonNegativeSafeInt(minPackageId, 'minPackageId');
	assertNonNegativeSafeInt(minAttemptId, 'minAttemptId');
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	for (const suffix of ['2.0.0', '1.0.0', 'main', 'develop']) {
		const zipPath = assertOwnedFixtureFilePath(
			runtime,
			path.join(runtime.fixturesDir, `${THEME_SLUG}-${suffix}.zip`)
		);
		fs.rmSync(zipPath, { force: true });
	}

	const verification = JSON.parse(
		wpEval(
			`
			${OWNED_SITE_CUSTODY_GUARD_PHP}
			${THEME_CUSTODY_HELPERS_PHP}
			${FAIL_CLOSED_WPDB_HELPERS_PHP}
			$table          = ran_booster_table_name();
			$slug_pattern   = '${J14_SLUG_PATTERN}';
			$slug           = (string) getenv( 'E2E_J14_SLUG' );
			$min_pkg_id     = $parse_non_negative_env_int( 'E2E_J14_MIN_PACKAGE_ID', 'cleanupJ14Fixtures' );
			$min_attempt_id = $parse_non_negative_env_int( 'E2E_J14_MIN_ATTEMPT_ID', 'cleanupJ14Fixtures' );

			$wpdb_exec_mutation(
				$wpdb->prepare(
					"DELETE FROM {$table} WHERE id > %d AND provider = %s AND package_type = 2 AND package = %s",
					$min_pkg_id,
					'gh',
					$slug
				),
				'Failed to delete J14 managed theme row'
			);
			$remaining_packages = $wpdb_select_rows(
				$wpdb->prepare(
					"SELECT id, provider, package_type, package FROM {$table} WHERE id > %d AND provider = %s AND package_type = 2 AND package = %s ORDER BY id ASC",
					$min_pkg_id,
					'gh',
					$slug
				),
				'Failed to verify post-teardown J14 managed theme rows'
			);

			$remove_verified_theme_fixture_dir( $slug, $slug_pattern );

			$attempts_table     = $wpdb->prefix . 'ran_booster_deployment_attempts';
			$remaining_attempts = array();
			if ( $wpdb_table_exists( $attempts_table, 'Failed to inspect deployment attempts table during J14 teardown' ) ) {
				$wpdb_exec_mutation(
					$wpdb->prepare(
						"DELETE FROM {$attempts_table} WHERE id > %d AND provider = %s AND package_type = %s AND package_slug = %s",
						$min_attempt_id,
						'gh',
						'theme',
						$slug
					),
					'Failed to delete J14 deployment attempt rows'
				);
				$remaining_attempts = $wpdb_select_rows(
					$wpdb->prepare(
						"SELECT id, provider, package_type, package_slug FROM {$attempts_table} WHERE id > %d AND provider = %s AND package_type = %s AND package_slug = %s ORDER BY id ASC",
						$min_attempt_id,
						'gh',
						'theme',
						$slug
					),
					'Failed to verify post-teardown J14 deployment attempt rows'
				);
			}
			delete_transient( 'ran_booster_check_off_' . md5( 'theme' . "\\0" . $slug ) );
			delete_transient( 'ran_booster_switch_check_' . md5( 'theme' . "\\0" . $slug . "\\0" . 'stable' ) );
			delete_transient( 'ran_booster_switch_check_' . md5( 'theme' . "\\0" . $slug . "\\0" . 'prerelease' ) );
			wp_clean_themes_cache( true );
			echo wp_json_encode( array(
				'remainingPackages' => $remaining_packages,
				'remainingAttempts' => $remaining_attempts,
			) );
			`,
			{
				...custodyEnv,
				E2E_J14_SLUG: THEME_SLUG,
				E2E_J14_MIN_PACKAGE_ID: String(minPackageId),
				E2E_J14_MIN_ATTEMPT_ID: String(minAttemptId),
			},
			{ runtime }
		)
	);
	const leftoverErrors = [];
	if (verification.remainingPackages.length > 0) {
		leftoverErrors.push(
			`stray J14 package rows: ${JSON.stringify(verification.remainingPackages)}`
		);
	}
	if (verification.remainingAttempts.length > 0) {
		leftoverErrors.push(
			`stray J14 deployment attempt rows: ${JSON.stringify(verification.remainingAttempts)}`
		);
	}
	if (leftoverErrors.length > 0) {
		throw new Error(
			`Expected zero stray J14 rows after teardown, found ${leftoverErrors.join('; ')}`
		);
	}
}

function cleanupJ14ActivityRows(runtime, minActivityId) {
	assertNonNegativeSafeInt(minActivityId, 'minActivityId');
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const remaining = JSON.parse(
		wpEval(
			`
			${OWNED_SITE_CUSTODY_GUARD_PHP}
			${FAIL_CLOSED_WPDB_HELPERS_PHP}
			$activity_table = $wpdb->prefix . RAN\\Activity\\ActivityStore::TABLE_SUFFIX;
			if ( ! $wpdb_table_exists( $activity_table, 'Failed to inspect Activity table during J14 teardown' ) ) {
				echo '[]';
				return;
			}
			$min_id = $parse_non_negative_env_int( 'E2E_J14_MIN_ACTIVITY_ID', 'cleanupJ14ActivityRows' );
			$slug   = (string) getenv( 'E2E_J14_SLUG' );
			$wpdb_exec_mutation(
				$wpdb->prepare(
					"DELETE FROM {$activity_table} WHERE id > %d AND provider = %s AND subject_type = %s AND subject_identity = %s",
					$min_id,
					'gh',
					'theme',
					$slug
				),
				'Failed to delete J14 Activity rows'
			);
			$leftover = $wpdb_select_rows(
				$wpdb->prepare(
					"SELECT id, operation, provider, subject_type, subject_identity FROM {$activity_table} WHERE id > %d AND provider = %s AND subject_type = %s AND subject_identity = %s ORDER BY id ASC",
					$min_id,
					'gh',
					'theme',
					$slug
				),
				'Failed to verify post-teardown J14 Activity rows'
			);
			echo wp_json_encode( $leftover );
			`,
			{
				...custodyEnv,
				E2E_J14_MIN_ACTIVITY_ID: String(minActivityId),
				E2E_J14_SLUG: THEME_SLUG,
			},
			{ runtime }
		)
	);
	if (remaining.length > 0) {
		throw new Error(
			`Expected zero stray J14 Activity rows after teardown, found: ${JSON.stringify(remaining)}`
		);
	}
}

function readJ14ThemeState(runtime) {
	return JSON.parse(
		wpEval(
			`
			${FAIL_CLOSED_WPDB_HELPERS_PHP}
			$table = ran_booster_table_name();
			$slug  = (string) getenv( 'E2E_J14_SLUG' );
			$rows  = $wpdb_select_rows(
				$wpdb->prepare(
					"SELECT id, package, repository, branch, package_type, source, source_revision, provider, deployment_policy FROM {$table} WHERE package_type = 2 AND package = %s",
					$slug
				),
				'Failed to read J14 managed theme row'
			);
			$row = $rows[0] ?? null;
			wp_clean_themes_cache( true );
			$style_path = rtrim( (string) get_theme_root(), '/\\\\' ) . DIRECTORY_SEPARATOR . $slug . DIRECTORY_SEPARATOR . 'style.css';
			$headers    = is_file( $style_path ) && ! is_link( $style_path )
				? get_file_data(
					$style_path,
					array(
						'Name'      => 'Theme Name',
						'Version'   => 'Version',
						'UpdateURI' => 'Update URI',
					),
					'theme'
				)
				: array();
			echo wp_json_encode( array(
				'managedRow' => $row,
				'headers'    => $headers,
			) );
			`,
			{ E2E_J14_SLUG: THEME_SLUG },
			{ runtime }
		)
	);
}

function prepareJ14TestState(runtime, teardownSteps) {
	assertNoPreExistingJ14Collisions(runtime);
	resetE2eLogs(runtime);

	const priorOptions = snapshotOptions(SNAPSHOTTED_OPTIONS, { runtime });
	teardownSteps.push([
		'options-restore',
		() => restoreOptions(priorOptions, { runtime }),
	]);

	const priorDeploymentCron = snapshotDeploymentWakeupCron(runtime);
	teardownSteps.push([
		'deployment-cron-restore',
		() => restoreDeploymentWakeupCron(runtime, priorDeploymentCron),
	]);

	const priorManifest = snapshotStubManifest(runtime);
	teardownSteps.push([
		'stub-manifest-restore',
		() => restoreStubManifest(runtime, priorManifest),
	]);

	const preTestMaxActivityId = assertNonNegativeSafeInt(
		readMaxActivityId({ runtime }),
		'preTestMaxActivityId'
	);
	teardownSteps.push([
		'j14-activity-cleanup',
		() => cleanupJ14ActivityRows(runtime, preTestMaxActivityId),
	]);

	const priorMaxPackageId = assertNonNegativeSafeInt(
		readMaxPackageId(runtime),
		'priorMaxPackageId'
	);
	const priorMaxAttemptId = assertNonNegativeSafeInt(
		readMaxDeploymentAttemptId(runtime),
		'priorMaxAttemptId'
	);
	teardownSteps.push([
		'j14-fixtures-cleanup',
		() => cleanupJ14Fixtures(runtime, priorMaxPackageId, priorMaxAttemptId),
	]);

	seedJ14Fixtures(runtime);

	return { priorMaxPackageId };
}

async function openThemeEditViaManagedThemes(page) {
	await navigateToBoosterSection(page, 'Themes');
	await expect(
		page.getByRole('heading', { name: 'Managed Themes', level: 2 })
	).toBeVisible();
	expect(new URL(page.url()).searchParams.get('page')).toBe(
		'ran-booster-themes'
	);

	await page
		.getByRole('table', { name: 'Managed Themes' })
		.getByRole('row')
		.filter({ hasText: THEME_NAME })
		.getByRole('link', { name: /Edit settings/i })
		.first()
		.click();
	await expect(
		page.getByRole('heading', { name: `Edit ${THEME_NAME}`, level: 2 })
	).toBeVisible();
	await page.waitForLoadState('load');
	expect(new URL(page.url()).searchParams.get('page')).toBe(
		'ran-booster-themes'
	);
	expect(new URL(page.url()).searchParams.get('package')).toBe(THEME_SLUG);
}

test.describe('J14: Theme Edit & Source Switch (Branch <-> Releases)', () => {
	test('switches managed Branch theme to Releases and back to Branch with keyboard cancel, disk updates, and reload persistence', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J14 seeds and removes a disposable theme fixture and runs source switches; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			const { priorMaxPackageId } = prepareJ14TestState(
				runtime,
				teardownSteps
			);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await openThemeEditViaManagedThemes(page);

			await expect(
				page.getByText('v1.0.0 installed').first()
			).toBeVisible();
			await assertNoHorizontalOverflow(
				page,
				'J14 theme edit initial desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J14',
				state: 'theme-edit-initial',
				media: 'default',
			});

			await page.setViewportSize(VIEWPORTS.mobile);
			await assertNoHorizontalOverflow(
				page,
				'J14 theme edit initial mobile'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J14',
				state: 'theme-edit-initial-mobile',
				media: 'default',
			});
			await page.setViewportSize(VIEWPORTS.desktop);

			// 1. Switch to Releases: keyboard open -> 8-of-8 check -> Escape cancel + focus return -> confirmed switch.
			const switchToReleasesDisclosure = page
				.getByRole('button', { name: /Switch to releases/i })
				.or(page.locator('summary', { hasText: 'Switch to releases' }))
				.first();
			await switchToReleasesDisclosure.focus();
			await page.keyboard.press('Enter');

			const checkButton = page.getByRole('button', {
				name: /^(Check|Recheck)$/,
			});
			await expect(checkButton).toBeVisible();
			await checkButton.click();

			await expect(page.getByText(/8 of 8 ready/i).first()).toBeVisible({
				timeout: 15_000,
			});
			const useReleasesButton = page.getByRole('button', {
				name: 'Use releases',
				exact: true,
			});
			await expect(useReleasesButton).toHaveAttribute(
				'aria-disabled',
				'false'
			);

			const releaseSelect = page.getByLabel('Release', { exact: true });
			await expect(releaseSelect).toBeVisible();
			const upgradeOption = releaseSelect
				.locator('option', { hasText: '2.0.0' })
				.first();
			await expect(upgradeOption).toBeAttached({ timeout: 15_000 });
			await expect(upgradeOption).toHaveAttribute('value', /.+/, {
				timeout: 15_000,
			});
			const upgradeValue = await upgradeOption.getAttribute('value');
			await releaseSelect.selectOption(upgradeValue);

			await useReleasesButton.click();
			const releaseConfirmDialog = page.getByRole('dialog', {
				name: /Switch to releases/i,
			});
			await expect(releaseConfirmDialog).toBeVisible({ timeout: 15_000 });
			await scanBoosterAccessibility(page, {
				journey: 'J14',
				state: 'switch-to-releases-dialog',
				media: 'default',
			});

			// Keyboard Escape closes dialog and returns focus to trigger.
			await page.keyboard.press('Escape');
			await expect(releaseConfirmDialog).toHaveCount(0);
			await expect(useReleasesButton).toBeFocused();

			// Re-open dialog, confirm consent, and complete switch to v2.0.0.
			await useReleasesButton.click();
			await expect(releaseConfirmDialog).toBeVisible({ timeout: 15_000 });
			const releaseConfirmButton = releaseConfirmDialog.getByRole(
				'button',
				{
					name: /Upgrade to 2\.0\.0|Install.*2\.0\.0/i,
				}
			);
			const releaseConsentCheckbox = releaseConfirmDialog
				.getByRole('checkbox', {
					name: /I understand this will immediately replace/i,
				})
				.first();
			await expect(releaseConfirmButton).toBeDisabled();
			await releaseConsentCheckbox.check();
			await expect(releaseConfirmButton).toBeEnabled();
			await releaseConfirmButton.click();

			const switchToBranchDisclosure = page
				.getByRole('button', { name: /Switch to branch/i })
				.or(page.locator('summary', { hasText: 'Switch to branch' }))
				.first();
			await expect(switchToBranchDisclosure).toBeVisible({
				timeout: 20_000,
			});

			// Reload and verify Releases state persists on page=ran-booster-themes.
			await page.reload({ waitUntil: 'domcontentloaded' });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			await expect(switchToBranchDisclosure).toBeVisible();
			await expect(page.getByText('Releases').first()).toBeVisible();
			await expect(
				page.getByText('v2.0.0 installed').first()
			).toBeVisible();

			const releaseState = readJ14ThemeState(runtime);
			expect(Number(releaseState.managedRow?.id)).toBeGreaterThan(
				priorMaxPackageId
			);
			expect(releaseState.managedRow).toMatchObject({
				package: THEME_SLUG,
				package_type: '2',
				source: 'release_asset',
			});
			const releaseRevision = Number(
				releaseState.managedRow?.source_revision
			);
			expect(releaseRevision).toBeGreaterThan(1);
			expect(releaseState.headers).toEqual({
				Name: THEME_NAME,
				Version: '2.0.0',
				UpdateURI: THEME_UPDATE_URI,
			});

			await assertNoHorizontalOverflow(
				page,
				'J14 post-switch-to-releases desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J14',
				state: 'post-switch-to-releases',
				media: 'default',
			});

			await page.emulateMedia({
				forcedColors: 'active',
				reducedMotion: 'reduce',
			});
			await waitForPaintSettle(page);
			await assertNoHorizontalOverflow(
				page,
				'J14 post-switch-to-releases forced-colors'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J14',
				state: 'post-switch-to-releases-forced-colors',
				media: 'forced-colors+reduced-motion',
			});
			await page.emulateMedia({
				forcedColors: 'none',
				reducedMotion: 'no-preference',
			});

			// 2. Switch back to Branch: keyboard open -> Step 1 validation (Look up) -> Step 2 confirm (Escape cancel + confirmed switch).
			await switchToBranchDisclosure.focus();
			await page.keyboard.press('Enter');

			const targetBranchInput = page.getByLabel('Target branch', {
				exact: true,
			});
			await expect(targetBranchInput).toBeVisible();
			await targetBranchInput.fill(TARGET_RETURN_BRANCH);

			await page
				.getByRole('button', { name: 'Look up', exact: true })
				.click();
			await expect(
				page
					.getByText(
						new RegExp(
							`${TARGET_RETURN_BRANCH}.*${DEVELOP_SHA.slice(0, 7)}`,
							'i'
						)
					)
					.first()
			).toBeVisible({ timeout: 15_000 });

			const checkBranchButton = page.getByRole('button', {
				name: 'Check branch',
				exact: true,
			});
			await expect(checkBranchButton).toBeEnabled();
			await checkBranchButton.click();

			// Step 1 preflight reveals Branch readiness inline before Step 2 confirmation dialog.
			await expect(
				page.getByRole('heading', {
					name: 'Branch readiness',
					level: 4,
				})
			).toBeVisible({ timeout: 15_000 });
			await expect(
				page
					.getByRole('listitem')
					.filter({
						hasText: new RegExp(
							`Branch ${TARGET_RETURN_BRANCH} found @ ${DEVELOP_SHA.slice(0, 7)}\\.`,
							'i'
						),
					})
					.first()
			).toBeVisible();
			await expect(
				page
					.getByRole('listitem')
					.filter({
						hasText: /Version 2\.1\.0 found at repository root\./i,
					})
					.first()
			).toBeVisible();

			const confirmStepUseBranchButton = page.getByRole('button', {
				name: 'Use branch',
				exact: true,
			});
			await expect(confirmStepUseBranchButton).toBeEnabled();
			await confirmStepUseBranchButton.click();

			const branchConfirmDialog = page.getByRole('dialog', {
				name: /Switch to Branch/i,
			});
			await expect(branchConfirmDialog).toBeVisible({ timeout: 15_000 });
			await expect(branchConfirmDialog).toContainText(
				`2.0.0 → Branch ${TARGET_RETURN_BRANCH} @ ${DEVELOP_SHA.slice(0, 7)} (2.1.0)`
			);
			await scanBoosterAccessibility(page, {
				journey: 'J14',
				state: 'switch-to-branch-dialog',
				media: 'default',
			});

			// Keyboard Escape closes dialog and returns focus to Use branch trigger.
			await page.keyboard.press('Escape');
			await expect(branchConfirmDialog).toHaveCount(0);
			await expect(confirmStepUseBranchButton).toBeFocused();

			// Re-open dialog, confirm consent, and switch back to Branch `develop` (v2.1.0).
			await confirmStepUseBranchButton.click();
			await expect(branchConfirmDialog).toBeVisible({ timeout: 15_000 });
			const branchConfirmButton = branchConfirmDialog.getByRole(
				'button',
				{
					name: /Switch and update to 2\.1\.0/i,
				}
			);
			const branchConsentCheckbox = branchConfirmDialog
				.getByRole('checkbox', {
					name: /I understand this will immediately replace/i,
				})
				.first();
			await expect(branchConfirmButton).toBeDisabled();
			await branchConsentCheckbox.check();
			await expect(branchConfirmButton).toBeEnabled();
			await branchConfirmButton.click();

			const returnedSwitchToReleases = page
				.getByRole('button', { name: /Switch to releases/i })
				.or(page.locator('summary', { hasText: 'Switch to releases' }))
				.first();
			await expect(returnedSwitchToReleases).toBeVisible({
				timeout: 20_000,
			});

			// Reload and confirm Branch state + v2.1.0 persist on page=ran-booster-themes.
			await page.reload({ waitUntil: 'domcontentloaded' });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			await expect(returnedSwitchToReleases).toBeVisible();
			await expect(
				page.getByText('v2.1.0 installed').first()
			).toBeVisible();

			const branchState = readJ14ThemeState(runtime);
			expect(branchState.managedRow).toMatchObject({
				package: THEME_SLUG,
				package_type: '2',
				source: 'branch',
				branch: TARGET_RETURN_BRANCH,
			});
			expect(
				Number(branchState.managedRow?.source_revision)
			).toBeGreaterThan(releaseRevision);
			expect(branchState.headers).toEqual({
				Name: THEME_NAME,
				Version: '2.1.0',
				UpdateURI: THEME_UPDATE_URI,
			});

			await assertNoHorizontalOverflow(
				page,
				'J14 post-switch-to-branch desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J14',
				state: 'post-switch-to-branch',
				media: 'default',
			});

			await page.setViewportSize(VIEWPORTS.mobile);
			await waitForPaintSettle(page);
			await assertNoHorizontalOverflow(
				page,
				'J14 post-switch-to-branch mobile'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J14',
				state: 'post-switch-to-branch-mobile',
				media: 'default',
			});
			await page.setViewportSize(VIEWPORTS.desktop);

			// Return via Breadcrumbs to Managed Themes and verify tab/page routing and branch display.
			await page
				.getByRole('navigation', { name: 'Breadcrumbs' })
				.getByRole('link', { name: 'Themes', exact: true })
				.click();
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			const themeRow = page
				.getByRole('table', { name: 'Managed Themes' })
				.getByRole('row')
				.filter({ hasText: THEME_NAME })
				.first();
			await expect(themeRow).toBeVisible();
			await expect(themeRow).toContainText(TARGET_RETURN_BRANCH);

			const logs = assertZeroBlockedOutbound(runtime);
			const stubEndpoints = new Set(
				logs.stub.map((entry) => entry.endpoint)
			);
			expect(stubEndpoints.has('releases')).toBe(true);
			expect(stubEndpoints.has('release_asset')).toBe(true);
			expect(stubEndpoints.has('commit_branch')).toBe(true);
			expect(stubEndpoints.has('zipball')).toBe(true);
			for (const entry of logs.stub) {
				expect(typeof entry.endpoint).toBe('string');
				expect(typeof entry.fixture).toBe('string');
				expect(typeof entry.has_auth_header).toBe('boolean');
				expect(entry).not.toHaveProperty('path');
				expect(entry).not.toHaveProperty('authorization');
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

	test('switches managed Branch theme to Releases and back to Branch via native PRG without JavaScript @nojs', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J14 @nojs switches theme sources via native PRG; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			const { priorMaxPackageId } = prepareJ14TestState(
				runtime,
				teardownSteps
			);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await openThemeEditViaManagedThemes(page);

			// 1. Native PRG Switch to Releases: Check -> Use releases -> inline Step 2 confirmation.
			await page
				.locator('summary', { hasText: 'Switch to releases' })
				.click();
			await page
				.getByRole('button', { name: /^(Check|Recheck)$/ })
				.click();

			await expect(page.getByText(/8 of 8 ready/i).first()).toBeVisible({
				timeout: 15_000,
			});
			await page
				.getByRole('button', { name: 'Use releases', exact: true })
				.click();

			const releaseConfirmRegion = page.getByRole('region', {
				name: 'Switch to releases?',
			});
			await expect(releaseConfirmRegion).toBeVisible({ timeout: 15_000 });

			await releaseConfirmRegion
				.getByRole('checkbox', {
					name: /I understand this will immediately replace/i,
				})
				.first()
				.check();
			await releaseConfirmRegion
				.getByRole('button', { name: /Upgrade to 2\.0\.0/i })
				.click();

			await expect(
				page.locator('summary', { hasText: 'Switch to branch' })
			).toBeVisible({ timeout: 20_000 });

			// Reload and verify Releases state persists on page=ran-booster-themes without JS.
			await page.reload({ waitUntil: 'domcontentloaded' });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			expect(new URL(page.url()).searchParams.get('package')).toBe(
				THEME_SLUG
			);
			await expect(
				page.locator('summary', { hasText: 'Switch to branch' })
			).toBeVisible();
			await expect(page.getByText('Releases').first()).toBeVisible();
			await expect(
				page.getByText('v2.0.0 installed').first()
			).toBeVisible();

			const afterReleasesState = readJ14ThemeState(runtime);
			expect(Number(afterReleasesState.managedRow?.id)).toBeGreaterThan(
				priorMaxPackageId
			);
			expect(afterReleasesState.managedRow).toMatchObject({
				package: THEME_SLUG,
				package_type: '2',
				source: 'release_asset',
			});
			expect(afterReleasesState.headers.Version).toBe('2.0.0');

			// 2. Native PRG Switch back to Branch: Step 1 Look up -> Check branch -> Step 2 inline confirmation.
			await page
				.locator('summary', { hasText: 'Switch to branch' })
				.click();
			await page
				.getByLabel('Target branch', { exact: true })
				.fill(TARGET_RETURN_BRANCH);
			await page
				.getByRole('button', { name: 'Look up', exact: true })
				.click();

			await expect(
				page
					.getByText(
						new RegExp(
							`${TARGET_RETURN_BRANCH}.*${DEVELOP_SHA.slice(0, 7)}`,
							'i'
						)
					)
					.first()
			).toBeVisible({ timeout: 15_000 });

			await page
				.getByRole('button', { name: 'Check branch', exact: true })
				.click();

			const branchConfirmRegion = page.getByRole('region', {
				name: 'Switch to branch?',
			});
			await expect(branchConfirmRegion).toBeVisible({ timeout: 15_000 });
			await expect(branchConfirmRegion).toContainText(
				`Installed: 2.0.0 → Branch ${TARGET_RETURN_BRANCH} @ ${DEVELOP_SHA.slice(0, 7)} (2.1.0).`
			);

			await branchConfirmRegion
				.getByRole('checkbox', {
					name: /I understand this will immediately replace/i,
				})
				.first()
				.check();
			await branchConfirmRegion
				.getByRole('button', { name: /Switch and update to 2\.1\.0/i })
				.click();

			await expect(
				page.locator('summary', { hasText: 'Switch to releases' })
			).toBeVisible({ timeout: 20_000 });

			// Reload and verify Branch state + v2.1.0 persist on page=ran-booster-themes without JS.
			await page.reload({ waitUntil: 'domcontentloaded' });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			expect(new URL(page.url()).searchParams.get('package')).toBe(
				THEME_SLUG
			);
			await expect(
				page.locator('summary', { hasText: 'Switch to releases' })
			).toBeVisible();
			await expect(
				page.getByText('v2.1.0 installed').first()
			).toBeVisible();
			await expect(
				page
					.getByRole('complementary', { name: 'Package summary' })
					.getByText(`Branch · ${TARGET_RETURN_BRANCH}`, {
						exact: true,
					})
			).toBeVisible();

			const afterBranchState = readJ14ThemeState(runtime);
			expect(afterBranchState.managedRow).toMatchObject({
				package: THEME_SLUG,
				package_type: '2',
				source: 'branch',
				branch: TARGET_RETURN_BRANCH,
			});
			expect(afterBranchState.headers.Version).toBe('2.1.0');

			await assertNoHorizontalOverflow(
				page,
				'J14 no-JS post-switch-to-branch desktop'
			);

			await page.setViewportSize(VIEWPORTS.mobile);
			await assertNoHorizontalOverflow(
				page,
				'J14 no-JS post-switch-to-branch mobile'
			);
			await page.setViewportSize(VIEWPORTS.desktop);

			// Return via Breadcrumbs to Managed Themes and verify routing and branch display without JS.
			await page
				.getByRole('navigation', { name: 'Breadcrumbs' })
				.getByRole('link', { name: 'Themes', exact: true })
				.click();
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			await expect(
				page.getByRole('heading', { name: 'Managed Themes', level: 2 })
			).toBeVisible();
			const nojsThemeRow = page
				.getByRole('table', { name: 'Managed Themes' })
				.getByRole('row')
				.filter({ hasText: THEME_NAME })
				.first();
			await expect(nojsThemeRow).toBeVisible();
			await expect(nojsThemeRow).toContainText(TARGET_RETURN_BRANCH);

			const logs = assertZeroBlockedOutbound(runtime);
			expect(
				logs.stub.some((entry) => entry.endpoint === 'release_asset')
			).toBe(true);
			expect(
				logs.stub.some((entry) => entry.endpoint === 'zipball')
			).toBe(true);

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
