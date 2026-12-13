/**
 * Targeted Theme Journey J12: Install a Theme (#1046).
 *
 * Full-suite journey (non-smoke) plus a dedicated `@nojs` native-PRG variant.
 * Both variants create and remove a disposable theme directory inside
 * `WP_CONTENT_DIR/themes/`, mutate `wp_ran_booster_packages` (`package_type = 2`),
 * and write Activity rows, so both are strictly gated to a fresh harness-owned
 * self-bootstrapped site (`isHarnessOwnedSite(runtime)`).
 *
 * Verifies:
 * - Human click-path navigation (WP admin sidebar -> Booster Themes -> Install Theme).
 * - Clean 404/lookup validation error state (`aria-invalid="true"`, accessible
 *   error text, zero console errors) before installing cleanly.
 * - Deterministic GitHub stub theme install (`Releases` source in `chromium-full`,
 *   `Branch` native PRG in `@nojs`) respecting `install_themes` capability.
 * - On-disk `wp-content/themes/<slug>/style.css` headers (`Theme Name`,
 *   `Version`, `Update URI`), inactive WordPress theme state, `ThemeRepository`
 *   hydration, and durable `wp_ran_booster_packages` (`package_type = 2`) DB row
 *   verified via `FAIL_CLOSED_WPDB_HELPERS_PHP`.
 * - Visibility and persistence on Managed Themes (`page=ran-booster-themes`)
 *   after reload.
 * - Scoped Axe WCAG 2.2 AA scans (`RAN_E2E_AXE_MODE=enforce`) at desktop
 *   (`1280x800`), mobile (`390x844`), and `forcedColors: 'active'` +
 *   `reducedMotion: 'reduce'`, keyboard activation, zero horizontal overflow,
 *   zero blocked outbound WordPress HTTP API calls, sanitized stub journal, and
 *   zero console/page/PHP errors.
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

const THEME_SLUG = 'e2e-j12-install-theme';
const THEME_NAME = 'E2E J12 Install Theme';
const THEME_REPO = `e2e-fixtures/${THEME_SLUG}`;
const THEME_REPO_ID = '912101';
const MISSING_REPO = 'e2e-fixtures/e2e-j12-missing-theme';
const THEME_UPDATE_URI = `https://github.com/${THEME_REPO}`;

const RELEASE_VERSION = '1.2.0';
const BRANCH_VERSION = '1.0.0';
const MAIN_SHA = '1'.repeat(40);
const RELEASE_SHA = '2'.repeat(40);

const J12_SLUG_PATTERN = '/\\Ae2e-j12-[a-z0-9-]+\\z/';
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
			`Refusing J12 ${label}: target path escaped verified scratchDir.`
		);
	}
	try {
		if (fs.lstatSync(resolvedFile).isSymbolicLink()) {
			throw new Error(
				`Refusing J12 ${label}: target file path is a symlink.`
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
			'Refusing J12 fixture write: fixturesDir escaped verified scratchDir.'
		);
	}
	const resolvedFile = path.resolve(filePath);
	if (!resolvedFile.startsWith(`${canonicalFixtures}${path.sep}`)) {
		throw new Error(
			'Refusing J12 fixture write: target path escaped verified fixturesDir.'
		);
	}
	try {
		if (fs.lstatSync(resolvedFile).isSymbolicLink()) {
			throw new Error(
				'Refusing J12 fixture write: target file path is a symlink.'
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

function assertNoPreExistingJ12Collisions(runtime) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${THEME_CUSTODY_HELPERS_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$table        = ran_booster_table_name();
		$slug_pattern = '${J12_SLUG_PATTERN}';
		$slug         = (string) getenv( 'E2E_J12_SLUG' );

		$assert_theme_fixture_absent( $slug, $slug_pattern );
		$existing_rows = $wpdb_select_rows(
			$wpdb->prepare(
				"SELECT id, provider, package FROM {$table} WHERE package_type = 2 AND package = %s",
				$slug
			),
			'Failed to check for pre-existing J12 managed theme row'
		);
		if ( array() !== $existing_rows ) {
			throw new RuntimeException( 'Refusing J12 setup: pre-existing managed theme row found for slug: ' . $slug );
		}
		`,
		{
			...custodyEnv,
			E2E_J12_SLUG: THEME_SLUG,
		},
		{ runtime }
	);
}

function seedJ12Fixtures(runtime) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const releaseZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${THEME_SLUG}-${RELEASE_VERSION}.zip`)
	);
	const branchZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${THEME_SLUG}-main.zip`)
	);

	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${THEME_CUSTODY_HELPERS_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$table        = ran_booster_table_name();
		$slug_pattern = '${J12_SLUG_PATTERN}';
		$slug         = (string) getenv( 'E2E_J12_SLUG' );
		$name         = (string) getenv( 'E2E_J12_NAME' );
		$update_uri   = (string) getenv( 'E2E_J12_UPDATE_URI' );
		$rel_version  = (string) getenv( 'E2E_J12_REL_VERSION' );
		$br_version   = (string) getenv( 'E2E_J12_BR_VERSION' );

		$assert_theme_fixture_absent( $slug, $slug_pattern );
		$existing_rows = $wpdb_select_rows(
			$wpdb->prepare(
				"SELECT id, provider, package FROM {$table} WHERE package_type = 2 AND package = %s",
				$slug
			),
			'Failed to verify absence of pre-existing J12 managed theme row'
		);
		if ( array() !== $existing_rows ) {
			throw new RuntimeException( 'Refusing J12 setup: pre-existing managed theme row found for slug: ' . $slug );
		}

		$make_theme_zip = static function ( string $zip_path, string $root_dir, string $version, string $desc ) use ( $name, $update_uri ): void {
			if ( is_link( $zip_path ) ) {
				throw new RuntimeException( 'Refusing to write symlinked J12 theme ZIP path.' );
			}
			if ( file_exists( $zip_path ) ) {
				unlink( $zip_path );
			}
			$zip = new ZipArchive();
			if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				throw new RuntimeException( 'Failed to create J12 theme fixture ZIP.' );
			}
			$style_css = "/*\\nTheme Name: " . $name
				. "\\nVersion: " . $version
				. "\\nRequires at least: 7.0\\nRequires PHP: 8.3\\nUpdate URI: " . $update_uri
				. "\\nDescription: " . $desc . "\\n*/\\n";
			$zip->addFromString( $root_dir . '/style.css', $style_css );
			$zip->addFromString( $root_dir . '/index.php', chr( 60 ) . "?php\\n" );
			$zip->close();
		};

		$make_theme_zip(
			(string) getenv( 'E2E_J12_REL_ZIP' ),
			$slug,
			$rel_version,
			'Published J12 theme release build'
		);
		$make_theme_zip(
			(string) getenv( 'E2E_J12_BRANCH_ZIP' ),
			$slug . '-1111111',
			$br_version,
			'Branch J12 theme zipball build'
		);
		wp_clean_themes_cache( true );
		`,
		{
			...custodyEnv,
			E2E_J12_SLUG: THEME_SLUG,
			E2E_J12_NAME: THEME_NAME,
			E2E_J12_UPDATE_URI: THEME_UPDATE_URI,
			E2E_J12_REL_VERSION: RELEASE_VERSION,
			E2E_J12_BR_VERSION: BRANCH_VERSION,
			E2E_J12_REL_ZIP: releaseZipPath,
			E2E_J12_BRANCH_ZIP: branchZipPath,
		},
		{ runtime }
	);

	expect(fs.existsSync(releaseZipPath)).toBe(true);
	expect(fs.existsSync(branchZipPath)).toBe(true);

	const relStat = fs.statSync(releaseZipPath);
	const relSha = sha256File(releaseZipPath);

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
							zip_path: branchZipPath,
							directories: [],
						},
					},
					releases: [
						{
							id: 1201,
							tag_name: `v${RELEASE_VERSION}`,
							commit_sha: RELEASE_SHA,
							draft: false,
							prerelease: false,
							immutable: false,
							published_at: '2026-11-22T00:00:00Z',
							html_url: `${THEME_UPDATE_URI}/releases/tag/v${RELEASE_VERSION}`,
							assets: [
								{
									id: 2201,
									name: path.basename(releaseZipPath),
									size: relStat.size,
									state: 'uploaded',
									digest: `sha256:${relSha}`,
									browser_download_url: `https://api.github.com/repos/${THEME_REPO}/releases/assets/2201`,
									file_path: releaseZipPath,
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

function cleanupJ12Fixtures(runtime, minPackageId, minAttemptId) {
	assertNonNegativeSafeInt(minPackageId, 'minPackageId');
	assertNonNegativeSafeInt(minAttemptId, 'minAttemptId');
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const releaseZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${THEME_SLUG}-${RELEASE_VERSION}.zip`)
	);
	const branchZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${THEME_SLUG}-main.zip`)
	);
	fs.rmSync(releaseZipPath, { force: true });
	fs.rmSync(branchZipPath, { force: true });

	const verification = JSON.parse(
		wpEval(
			`
			${OWNED_SITE_CUSTODY_GUARD_PHP}
			${THEME_CUSTODY_HELPERS_PHP}
			${FAIL_CLOSED_WPDB_HELPERS_PHP}
			$table          = ran_booster_table_name();
			$slug_pattern   = '${J12_SLUG_PATTERN}';
			$slug           = (string) getenv( 'E2E_J12_SLUG' );
			$min_pkg_id     = $parse_non_negative_env_int( 'E2E_J12_MIN_PACKAGE_ID', 'cleanupJ12Fixtures' );
			$min_attempt_id = $parse_non_negative_env_int( 'E2E_J12_MIN_ATTEMPT_ID', 'cleanupJ12Fixtures' );

			$wpdb_exec_mutation(
				$wpdb->prepare(
					"DELETE FROM {$table} WHERE id > %d AND provider = %s AND package_type = 2 AND package = %s",
					$min_pkg_id,
					'gh',
					$slug
				),
				'Failed to delete J12 managed theme row'
			);
			$remaining_packages = $wpdb_select_rows(
				$wpdb->prepare(
					"SELECT id, provider, package_type, package FROM {$table} WHERE id > %d AND provider = %s AND package_type = 2 AND package = %s ORDER BY id ASC",
					$min_pkg_id,
					'gh',
					$slug
				),
				'Failed to verify post-teardown J12 managed theme rows'
			);

			$remove_verified_theme_fixture_dir( $slug, $slug_pattern );

			$attempts_table     = $wpdb->prefix . 'ran_booster_deployment_attempts';
			$remaining_attempts = array();
			if ( $wpdb_table_exists( $attempts_table, 'Failed to inspect deployment attempts table during J12 teardown' ) ) {
				$wpdb_exec_mutation(
					$wpdb->prepare(
						"DELETE FROM {$attempts_table} WHERE id > %d AND provider = %s AND package_type = %s AND package_slug = %s",
						$min_attempt_id,
						'gh',
						'theme',
						$slug
					),
					'Failed to delete J12 deployment attempt rows'
				);
				$remaining_attempts = $wpdb_select_rows(
					$wpdb->prepare(
						"SELECT id, provider, package_type, package_slug FROM {$attempts_table} WHERE id > %d AND provider = %s AND package_type = %s AND package_slug = %s ORDER BY id ASC",
						$min_attempt_id,
						'gh',
						'theme',
						$slug
					),
					'Failed to verify post-teardown J12 deployment attempt rows'
				);
			}
			wp_clean_themes_cache( true );
			echo wp_json_encode( array(
				'remainingPackages' => $remaining_packages,
				'remainingAttempts' => $remaining_attempts,
			) );
			`,
			{
				...custodyEnv,
				E2E_J12_SLUG: THEME_SLUG,
				E2E_J12_MIN_PACKAGE_ID: String(minPackageId),
				E2E_J12_MIN_ATTEMPT_ID: String(minAttemptId),
			},
			{ runtime }
		)
	);
	const leftoverErrors = [];
	if (verification.remainingPackages.length > 0) {
		leftoverErrors.push(
			`stray J12 package rows: ${JSON.stringify(verification.remainingPackages)}`
		);
	}
	if (verification.remainingAttempts.length > 0) {
		leftoverErrors.push(
			`stray J12 deployment attempt rows: ${JSON.stringify(verification.remainingAttempts)}`
		);
	}
	if (leftoverErrors.length > 0) {
		throw new Error(
			`Expected zero stray J12 rows after teardown, found ${leftoverErrors.join('; ')}`
		);
	}
}

function cleanupJ12ActivityRows(runtime, minActivityId) {
	assertNonNegativeSafeInt(minActivityId, 'minActivityId');
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const remaining = JSON.parse(
		wpEval(
			`
			${OWNED_SITE_CUSTODY_GUARD_PHP}
			${FAIL_CLOSED_WPDB_HELPERS_PHP}
			$activity_table = $wpdb->prefix . RAN\\Activity\\ActivityStore::TABLE_SUFFIX;
			if ( ! $wpdb_table_exists( $activity_table, 'Failed to inspect Activity table during J12 teardown' ) ) {
				echo '[]';
				return;
			}
			$min_id = $parse_non_negative_env_int( 'E2E_J12_MIN_ACTIVITY_ID', 'cleanupJ12ActivityRows' );
			$slug   = (string) getenv( 'E2E_J12_SLUG' );
			$wpdb_exec_mutation(
				$wpdb->prepare(
					"DELETE FROM {$activity_table} WHERE id > %d AND provider = %s AND subject_type = %s AND subject_identity = %s",
					$min_id,
					'gh',
					'theme',
					$slug
				),
				'Failed to delete J12 Activity rows'
			);
			$leftover = $wpdb_select_rows(
				$wpdb->prepare(
					"SELECT id, operation, provider, subject_type, subject_identity FROM {$activity_table} WHERE id > %d AND provider = %s AND subject_type = %s AND subject_identity = %s ORDER BY id ASC",
					$min_id,
					'gh',
					'theme',
					$slug
				),
				'Failed to verify post-teardown J12 Activity rows'
			);
			echo wp_json_encode( $leftover );
			`,
			{
				...custodyEnv,
				E2E_J12_MIN_ACTIVITY_ID: String(minActivityId),
				E2E_J12_SLUG: THEME_SLUG,
			},
			{ runtime }
		)
	);
	if (remaining.length > 0) {
		throw new Error(
			`Expected zero stray J12 Activity rows after teardown, found: ${JSON.stringify(remaining)}`
		);
	}
}

function readJ12ThemeState(runtime) {
	return JSON.parse(
		wpEval(
			`
			${FAIL_CLOSED_WPDB_HELPERS_PHP}
			$table = ran_booster_table_name();
			$slug  = (string) getenv( 'E2E_J12_SLUG' );
			$rows  = $wpdb_select_rows(
				$wpdb->prepare(
					"SELECT id, package, repository, branch, package_type, source, provider, deployment_policy FROM {$table} WHERE package_type = 2 AND package = %s",
					$slug
				),
				'Failed to read J12 managed theme row'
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
			$wp_theme = wp_get_theme( $slug );
			$repo_ok  = false;
			try {
				$theme_repo = new RAN\\Storage\\ThemeRepository();
				$hydrated   = $theme_repo->booster_theme_from_stylesheet( $slug );
				$repo_ok    = $hydrated->get_identifier() === $slug;
			} catch ( Throwable ) {
				$repo_ok = false;
			}
			echo wp_json_encode( array(
				'managedRow'      => $row,
				'styleExists'     => is_file( $style_path ) && ! is_link( $style_path ),
				'headers'         => $headers,
				'wpThemeExists'   => $wp_theme->exists() && false === $wp_theme->errors(),
				'isActiveTheme'   => (string) get_stylesheet() === $slug,
				'themeRepoLoaded' => $repo_ok,
			) );
			`,
			{ E2E_J12_SLUG: THEME_SLUG },
			{ runtime }
		)
	);
}

function prepareJ12TestState(runtime, teardownSteps) {
	assertNoPreExistingJ12Collisions(runtime);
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
		'j12-activity-cleanup',
		() => cleanupJ12ActivityRows(runtime, preTestMaxActivityId),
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
		'j12-fixtures-cleanup',
		() => cleanupJ12Fixtures(runtime, priorMaxPackageId, priorMaxAttemptId),
	]);

	seedJ12Fixtures(runtime);

	return { priorMaxPackageId };
}

async function navigateFromThemesToInstallTheme(page) {
	await navigateToBoosterSection(page, 'Themes');
	await expect(
		page.getByRole('heading', { name: 'Managed Themes', level: 2 })
	).toBeVisible();
	expect(new URL(page.url()).searchParams.get('page')).toBe(
		'ran-booster-themes'
	);

	const addThemeLink = page
		.getByRole('link', { name: 'Add your first theme', exact: true })
		.or(
			page.getByRole('link', {
				name: 'Install another theme',
				exact: true,
			})
		)
		.first();
	await expect(addThemeLink).toBeVisible();
	await addThemeLink.click();

	await expect(
		page.getByRole('heading', { name: 'Install New Theme', level: 2 })
	).toBeVisible();
	await page.waitForLoadState('load');
	expect(new URL(page.url()).searchParams.get('page')).toBe(
		'ran-booster-themes-create'
	);
}

test.describe('J12: Install a Theme', () => {
	test('validates lookup 404, installs theme from Releases via UI nav, and persists on Managed Themes', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J12 installs and removes a disposable theme fixture and mutates Booster packages; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			const { priorMaxPackageId } = prepareJ12TestState(
				runtime,
				teardownSteps
			);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await navigateFromThemesToInstallTheme(page);

			await assertNoHorizontalOverflow(
				page,
				'J12 install theme initial desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J12',
				state: 'install-theme-initial',
				media: 'default',
			});

			await page.setViewportSize(VIEWPORTS.mobile);
			await assertNoHorizontalOverflow(
				page,
				'J12 install theme initial mobile'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J12',
				state: 'install-theme-initial-mobile',
				media: 'default',
			});
			await page.setViewportSize(VIEWPORTS.desktop);

			// 1. Verify clean 404/lookup validation error state before installing cleanly.
			const repoInput = page.getByLabel('Theme repository (required)', {
				exact: true,
			});
			const lookupButton = page.getByRole('button', {
				name: 'Look up',
				exact: true,
			});
			const installButton = page.getByRole('button', {
				name: 'Install theme',
				exact: true,
			});

			expect(errors.consoleErrors).toEqual([]);
			await expect(repoInput).toBeVisible();
			await repoInput.fill(MISSING_REPO);
			await lookupButton.click();

			await expect(repoInput).toHaveAttribute('aria-invalid', 'true', {
				timeout: 15_000,
			});
			await expect(repoInput).toHaveAccessibleDescription(
				/Not found, or private\./i
			);
			await expect(
				page.getByText(/Not found, or private\./i).first()
			).toBeVisible();
			await expect(installButton).toBeDisabled();
			// Intentional 404 lookup returns HTTP 404 from admin-ajax.php; allow only that single network log and zero other errors.
			expect(
				errors.consoleErrors.filter(
					(msg) =>
						msg !==
						'Failed to load resource: the server responded with a status of 404 (Not Found)'
				)
			).toEqual([]);
			expect(errors.consoleErrors.length).toBeLessThanOrEqual(1);
			const expected404ConsoleErrorCount = errors.consoleErrors.length;
			await scanBoosterAccessibility(page, {
				journey: 'J12',
				state: 'install-theme-lookup-404',
				media: 'default',
			});

			// 2. Look up the valid fixture theme repository and install from Releases.
			await repoInput.fill(THEME_REPO);
			await lookupButton.click();

			await expect(
				page.getByText('Repository found.', { exact: true }).first()
			).toBeVisible({ timeout: 15_000 });
			await expect(repoInput).not.toHaveAttribute('aria-invalid', 'true');

			const releasesChoice = page.getByRole('button', {
				name: /^Releases$/i,
			});
			await expect(releasesChoice).toBeVisible();
			await releasesChoice.focus();
			await page.keyboard.press('Enter');
			await expect(releasesChoice).toHaveAttribute(
				'aria-pressed',
				'true'
			);
			await expect(installButton).toBeEnabled({ timeout: 15_000 });
			await scanBoosterAccessibility(page, {
				journey: 'J12',
				state: 'install-theme-releases-ready',
				media: 'default',
			});

			await installButton.focus();
			await page.keyboard.press('Enter');

			await expect(
				page.getByRole('heading', {
					name: `Edit ${THEME_NAME}`,
					level: 2,
				})
			).toBeVisible({ timeout: 20_000 });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			expect(new URL(page.url()).searchParams.get('package')).toBe(
				THEME_SLUG
			);
			await expect(
				page.getByText(`v${RELEASE_VERSION} installed`).first()
			).toBeVisible();
			await expect(page.getByText('Releases').first()).toBeVisible();

			await assertNoHorizontalOverflow(
				page,
				'J12 post-install edit desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J12',
				state: 'install-theme-complete',
				media: 'default',
			});

			// 3. Durable WP-CLI readback: style.css headers, ThemeRepository, and DB row.
			const installedState = readJ12ThemeState(runtime);
			expect(installedState.styleExists).toBe(true);
			expect(installedState.wpThemeExists).toBe(true);
			expect(installedState.isActiveTheme).toBe(false);
			expect(installedState.themeRepoLoaded).toBe(true);
			expect(installedState.headers).toEqual({
				Name: THEME_NAME,
				Version: RELEASE_VERSION,
				UpdateURI: THEME_UPDATE_URI,
			});
			expect(Number(installedState.managedRow?.id)).toBeGreaterThan(
				priorMaxPackageId
			);
			expect(installedState.managedRow).toMatchObject({
				package: THEME_SLUG,
				repository: THEME_REPO,
				package_type: '2',
				source: 'release_asset',
				provider: 'gh',
			});

			// 4. Navigate to Managed Themes via Booster section nav, reload, and verify persistence.
			await navigateToBoosterSection(page, 'Themes');
			await page.reload({ waitUntil: 'domcontentloaded' });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			await expect(
				page.getByRole('heading', { name: 'Managed Themes', level: 2 })
			).toBeVisible();

			const themesTable = page.getByRole('table', {
				name: 'Managed Themes',
			});
			const themeRow = themesTable
				.getByRole('row')
				.filter({ hasText: THEME_NAME })
				.first();
			await expect(themeRow).toBeVisible();
			await expect(themeRow).toContainText(THEME_REPO);
			await expect(themeRow).toContainText('Releases');
			await expect(themeRow).toContainText('Inactive');

			await assertNoHorizontalOverflow(
				page,
				'J12 managed themes post-install desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J12',
				state: 'managed-themes-post-install',
				media: 'default',
			});

			await page.emulateMedia({
				forcedColors: 'active',
				reducedMotion: 'reduce',
			});
			await waitForPaintSettle(page);
			await assertNoHorizontalOverflow(
				page,
				'J12 managed themes forced-colors desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J12',
				state: 'managed-themes-forced-colors',
				media: 'forced-colors+reduced-motion',
			});
			await page.emulateMedia({
				forcedColors: 'none',
				reducedMotion: 'no-preference',
			});

			await page.setViewportSize(VIEWPORTS.mobile);
			await waitForPaintSettle(page);
			await assertNoHorizontalOverflow(
				page,
				'J12 managed themes post-install mobile'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J12',
				state: 'managed-themes-post-install-mobile',
				media: 'default',
			});

			const logs = assertZeroBlockedOutbound(runtime);
			const stubEndpoints = new Set(
				logs.stub.map((entry) => entry.endpoint)
			);
			expect(stubEndpoints.has('repository_not_found')).toBe(true);
			expect(stubEndpoints.has('repository')).toBe(true);
			expect(stubEndpoints.has('releases')).toBe(true);
			expect(stubEndpoints.has('release_asset')).toBe(true);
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
			expect(
				errors.pageErrors,
				`Unexpected uncaught page errors: ${errors.pageErrors.join(' | ')}`
			).toEqual([]);
			expect(
				errors.consoleErrors.slice(expected404ConsoleErrorCount),
				`Unexpected console errors after intentional 404 lookup: ${errors.consoleErrors.slice(expected404ConsoleErrorCount).join(' | ')}`
			).toEqual([]);
		} finally {
			runTeardownSteps([...teardownSteps].reverse());
		}
	});

	test('validates lookup 404 and installs theme via Branch PRG without JavaScript @nojs', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J12 @nojs installs and removes a disposable theme fixture via native PRG; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			const { priorMaxPackageId } = prepareJ12TestState(
				runtime,
				teardownSteps
			);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await navigateFromThemesToInstallTheme(page);

			// 1. Native PRG 404 lookup validation error state.
			const repoInput = page.getByLabel('Theme repository (required)', {
				exact: true,
			});
			await repoInput.fill(MISSING_REPO);
			await page
				.getByRole('button', { name: 'Look up', exact: true })
				.click();

			const nojsRepoInput = page.getByLabel(
				'Theme repository (required)',
				{ exact: true }
			);
			await expect(nojsRepoInput).toHaveAttribute('aria-invalid', 'true');
			await expect(nojsRepoInput).toHaveAccessibleDescription(
				/Not found, or private\./i
			);
			await expect(
				page.getByText(/Not found, or private\./i).first()
			).toBeVisible();
			await expect(
				page.getByRole('button', { name: 'Install theme', exact: true })
			).toBeDisabled();

			// 2. Native PRG clean repository lookup and Branch install.
			await page
				.getByLabel('Theme repository (required)', { exact: true })
				.fill(THEME_REPO);
			await page
				.getByRole('button', { name: 'Look up', exact: true })
				.click();

			await expect(
				page.getByText('Repository found.', { exact: true }).first()
			).toBeVisible();
			const installButton = page.getByRole('button', {
				name: 'Install theme',
				exact: true,
			});
			await expect(installButton).toBeEnabled();
			await installButton.click();

			await expect(
				page.getByRole('heading', {
					name: `Edit ${THEME_NAME}`,
					level: 2,
				})
			).toBeVisible({ timeout: 20_000 });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			await expect(
				page.getByText(`v${BRANCH_VERSION} installed`).first()
			).toBeVisible();

			// 3. Durable readback via FAIL_CLOSED_WPDB_HELPERS_PHP.
			const installedState = readJ12ThemeState(runtime);
			expect(installedState.styleExists).toBe(true);
			expect(installedState.wpThemeExists).toBe(true);
			expect(installedState.isActiveTheme).toBe(false);
			expect(installedState.themeRepoLoaded).toBe(true);
			expect(installedState.headers).toEqual({
				Name: THEME_NAME,
				Version: BRANCH_VERSION,
				UpdateURI: THEME_UPDATE_URI,
			});
			expect(Number(installedState.managedRow?.id)).toBeGreaterThan(
				priorMaxPackageId
			);
			expect(installedState.managedRow).toMatchObject({
				package: THEME_SLUG,
				repository: THEME_REPO,
				branch: 'main',
				package_type: '2',
				source: 'branch',
				provider: 'gh',
			});

			// 4. Reload Managed Themes and confirm visibility + desktop/mobile geometry & Axe.
			await navigateToBoosterSection(page, 'Themes');
			await page.reload({ waitUntil: 'domcontentloaded' });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			const themeRow = page
				.getByRole('table', { name: 'Managed Themes' })
				.getByRole('row')
				.filter({ hasText: THEME_NAME })
				.first();
			await expect(themeRow).toBeVisible();
			await expect(themeRow).toContainText(THEME_REPO);

			await assertNoHorizontalOverflow(
				page,
				'J12 no-JS managed themes desktop'
			);

			await page.setViewportSize(VIEWPORTS.mobile);
			await assertNoHorizontalOverflow(
				page,
				'J12 no-JS managed themes mobile'
			);

			const logs = assertZeroBlockedOutbound(runtime);
			expect(
				logs.stub.some(
					(entry) => entry.endpoint === 'repository_not_found'
				)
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
