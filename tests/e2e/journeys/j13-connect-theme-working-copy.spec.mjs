/**
 * Targeted Theme Journey J13: Connect an Installed Theme & Working-Copy Guard (#1046).
 *
 * Full-suite journey (non-smoke) plus a dedicated `@nojs` native-PRG variant.
 * Both variants seed two unmanaged theme directories inside
 * `WP_CONTENT_DIR/themes/`, connect them through Booster's UI, and verify
 * `wp_ran_booster_packages` (`package_type = 2`) and disk invariants, so both
 * are strictly gated to a fresh harness-owned self-bootstrapped site
 * (`isHarnessOwnedSite(runtime)`).
 *
 * Verifies:
 * - Model 2 replace-files-and-connect on an unmanaged installed theme
 *   (`v1.0.0 -> v2.0.0`): confirmation dialog Escape cancellation with focus
 *   return, consent-gated replacement, `style.css` header & disk file
 *   replacement verification, reload persistence, and durable DB readback.
 * - `.git` working-copy link-only guard on a second unmanaged installed theme:
 *   working-copy notice, `Updates` locked to `Disabled`, direct `Connect theme`
 *   without overwriting files, byte-identical `style.css` and intact `.git/`
 *   directory on disk, zero zipball fetches for the working copy, and
 *   `Working copy` + `Disabled` state on Managed Themes (`page=ran-booster-themes`).
 * - Strict `javaScriptEnabled: false` `@nojs` PRG parity for both Model 2
 *   replace-files-and-connect and `.git` link-only connect.
 * - Scoped Axe WCAG 2.2 AA scans (`RAN_E2E_AXE_MODE=enforce`) at desktop
 *   (`1280x800`), mobile (`390x844`), and `forcedColors: 'active'` +
 *   `reducedMotion: 'reduce'`, zero horizontal overflow, zero blocked outbound
 *   WordPress HTTP API calls, and zero console/page/PHP errors.
 */

import { expect, test } from '@playwright/test';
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

const REPLACE_SLUG = 'e2e-j13-replace-theme';
const REPLACE_NAME = 'E2E J13 Replace Theme';
const REPLACE_REPO = `e2e-fixtures/${REPLACE_SLUG}`;
const REPLACE_REPO_ID = '913101';
const REPLACE_UPDATE_URI = `https://github.com/${REPLACE_REPO}`;

const WC_SLUG = 'e2e-j13-working-copy-theme';
const WC_NAME = 'E2E J13 Working Copy Theme';
const WC_REPO = `e2e-fixtures/${WC_SLUG}`;
const WC_REPO_ID = '913102';
const WC_UPDATE_URI = `https://github.com/${WC_REPO}`;

const REPLACE_SHA = '3'.repeat(40);
const WC_SHA = '4'.repeat(40);
const WC_GIT_HEAD = 'ref: refs/heads/main\n';

const REPLACE_LOCAL_STYLE_CSS = [
	'/*',
	`Theme Name: ${REPLACE_NAME}`,
	'Version: 1.0.0',
	'Requires at least: 7.0',
	'Requires PHP: 8.3',
	`Update URI: ${REPLACE_UPDATE_URI}`,
	'Description: Unmanaged local J13 v1.0.0 theme',
	'*/',
	'/* E2E-J13-LOCAL-V1-SENTINEL */',
	'',
].join('\n');

const REPLACE_REMOTE_STYLE_CSS = [
	'/*',
	`Theme Name: ${REPLACE_NAME}`,
	'Version: 2.0.0',
	'Requires at least: 7.0',
	'Requires PHP: 8.3',
	`Update URI: ${REPLACE_UPDATE_URI}`,
	'Description: Replaced J13 v2.0.0 branch theme',
	'*/',
	'/* E2E-J13-REMOTE-V2-SENTINEL */',
	'',
].join('\n');

const WC_LOCAL_STYLE_CSS = [
	'/*',
	`Theme Name: ${WC_NAME}`,
	'Version: 1.0.0',
	'Requires at least: 7.0',
	'Requires PHP: 8.3',
	`Update URI: ${WC_UPDATE_URI}`,
	'Description: Unmanaged J13 .git working-copy theme (must stay untouched)',
	'*/',
	'/* E2E-J13-WORKING-COPY-SENTINEL */',
	'',
].join('\n');

const WC_REMOTE_STYLE_CSS = [
	'/*',
	`Theme Name: ${WC_NAME}`,
	'Version: 2.0.0',
	'Requires at least: 7.0',
	'Requires PHP: 8.3',
	`Update URI: ${WC_UPDATE_URI}`,
	'Description: Remote build that must never overwrite a .git working copy',
	'*/',
	'/* E2E-J13-UNEXPECTED-OVERWRITE */',
	'',
].join('\n');

const J13_SLUG_PATTERN = '/\\Ae2e-j13-[a-z0-9-]+\\z/';
const SNAPSHOTTED_OPTIONS = [
	'ran_booster_general_settings',
	'ran_booster_overview_presentation',
	'ran_booster_repository_branch_check_evidence',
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

function assertOwnedScratchFilePath(runtime, filePath, label) {
	const canonicalScratch = fs.realpathSync(runtime.scratchDir);
	const resolvedFile = path.resolve(filePath);
	if (!resolvedFile.startsWith(`${canonicalScratch}${path.sep}`)) {
		throw new Error(
			`Refusing J13 ${label}: target path escaped verified scratchDir.`
		);
	}
	try {
		if (fs.lstatSync(resolvedFile).isSymbolicLink()) {
			throw new Error(
				`Refusing J13 ${label}: target file path is a symlink.`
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
			'Refusing J13 fixture write: fixturesDir escaped verified scratchDir.'
		);
	}
	const resolvedFile = path.resolve(filePath);
	if (!resolvedFile.startsWith(`${canonicalFixtures}${path.sep}`)) {
		throw new Error(
			'Refusing J13 fixture write: target path escaped verified fixturesDir.'
		);
	}
	try {
		if (fs.lstatSync(resolvedFile).isSymbolicLink()) {
			throw new Error(
				'Refusing J13 fixture write: target file path is a symlink.'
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

function assertNoPreExistingJ13Collisions(runtime) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${THEME_CUSTODY_HELPERS_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$table        = ran_booster_table_name();
		$slug_pattern = '${J13_SLUG_PATTERN}';
		$slugs        = array(
			(string) getenv( 'E2E_J13_REPLACE_SLUG' ),
			(string) getenv( 'E2E_J13_WC_SLUG' ),
		);
		foreach ( $slugs as $slug ) {
			$assert_theme_fixture_absent( $slug, $slug_pattern );
			$existing_rows = $wpdb_select_rows(
				$wpdb->prepare(
					"SELECT id, provider, package FROM {$table} WHERE package_type = 2 AND package = %s",
					$slug
				),
				'Failed to check for pre-existing J13 managed theme row'
			);
			if ( array() !== $existing_rows ) {
				throw new RuntimeException( 'Refusing J13 setup: pre-existing managed theme row found for slug: ' . $slug );
			}
		}
		`,
		{
			...custodyEnv,
			E2E_J13_REPLACE_SLUG: REPLACE_SLUG,
			E2E_J13_WC_SLUG: WC_SLUG,
		},
		{ runtime }
	);
}

function seedJ13Fixtures(runtime) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const replaceZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${REPLACE_SLUG}-v2.zip`)
	);
	const wcZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${WC_SLUG}-v2.zip`)
	);

	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${THEME_CUSTODY_HELPERS_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$table        = ran_booster_table_name();
		$slug_pattern = '${J13_SLUG_PATTERN}';
		$replace_slug = (string) getenv( 'E2E_J13_REPLACE_SLUG' );
		$wc_slug      = (string) getenv( 'E2E_J13_WC_SLUG' );

		foreach ( array( $replace_slug, $wc_slug ) as $slug ) {
			$assert_theme_fixture_absent( $slug, $slug_pattern );
			$existing_rows = $wpdb_select_rows(
				$wpdb->prepare(
					"SELECT id, provider, package FROM {$table} WHERE package_type = 2 AND package = %s",
					$slug
				),
				'Failed to verify absence of pre-existing J13 managed theme row'
			);
			if ( array() !== $existing_rows ) {
				throw new RuntimeException( 'Refusing J13 setup: pre-existing managed theme row found for slug: ' . $slug );
			}
		}

		$seed_theme = static function ( string $slug, string $style_css, bool $with_git, string $git_head ) use ( $theme_root, $slug_pattern, $assert_theme_fixture_absent, $assert_theme_fixture_tree_safe ): void {
			$assert_theme_fixture_absent( $slug, $slug_pattern );
			$dir = $theme_root . DIRECTORY_SEPARATOR . $slug;
			wp_mkdir_p( $dir );
			$real_dir = $assert_theme_fixture_tree_safe( $dir, $slug, $slug_pattern );
			if ( null === $real_dir ) {
				throw new RuntimeException( 'Failed to create verified J13 theme fixture directory.' );
			}
			file_put_contents( $real_dir . DIRECTORY_SEPARATOR . 'style.css', $style_css );
			file_put_contents( $real_dir . DIRECTORY_SEPARATOR . 'index.php', chr( 60 ) . "?php\\n" );
			if ( $with_git ) {
				wp_mkdir_p( $real_dir . DIRECTORY_SEPARATOR . '.git' );
				file_put_contents( $real_dir . DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR . 'HEAD', $git_head );
			}
		};

		$seed_theme(
			$replace_slug,
			(string) getenv( 'E2E_J13_REPLACE_LOCAL_CSS' ),
			false,
			''
		);
		$seed_theme(
			$wc_slug,
			(string) getenv( 'E2E_J13_WC_LOCAL_CSS' ),
			true,
			(string) getenv( 'E2E_J13_WC_GIT_HEAD' )
		);

		$make_zip = static function ( string $zip_path, string $root_dir, string $style_css ): void {
			if ( is_link( $zip_path ) ) {
				throw new RuntimeException( 'Refusing to write symlinked J13 ZIP path.' );
			}
			if ( file_exists( $zip_path ) ) {
				unlink( $zip_path );
			}
			$zip = new ZipArchive();
			if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
				throw new RuntimeException( 'Failed to create J13 theme ZIP.' );
			}
			$zip->addFromString( $root_dir . '/style.css', $style_css );
			$zip->addFromString( $root_dir . '/index.php', chr( 60 ) . "?php\\n" );
			$zip->close();
		};

		$make_zip(
			(string) getenv( 'E2E_J13_REPLACE_ZIP' ),
			(string) getenv( 'E2E_J13_REPLACE_SLUG' ) . '-3333333',
			(string) getenv( 'E2E_J13_REPLACE_REMOTE_CSS' )
		);
		$make_zip(
			(string) getenv( 'E2E_J13_WC_ZIP' ),
			(string) getenv( 'E2E_J13_WC_SLUG' ) . '-4444444',
			(string) getenv( 'E2E_J13_WC_REMOTE_CSS' )
		);
		wp_clean_themes_cache( true );
		`,
		{
			...custodyEnv,
			E2E_J13_REPLACE_SLUG: REPLACE_SLUG,
			E2E_J13_REPLACE_LOCAL_CSS: REPLACE_LOCAL_STYLE_CSS,
			E2E_J13_REPLACE_REMOTE_CSS: REPLACE_REMOTE_STYLE_CSS,
			E2E_J13_REPLACE_ZIP: replaceZipPath,
			E2E_J13_WC_SLUG: WC_SLUG,
			E2E_J13_WC_LOCAL_CSS: WC_LOCAL_STYLE_CSS,
			E2E_J13_WC_REMOTE_CSS: WC_REMOTE_STYLE_CSS,
			E2E_J13_WC_GIT_HEAD: WC_GIT_HEAD,
			E2E_J13_WC_ZIP: wcZipPath,
		},
		{ runtime }
	);

	expect(fs.existsSync(replaceZipPath)).toBe(true);
	expect(fs.existsSync(wcZipPath)).toBe(true);

	writeStubManifest(
		{
			repositories: {
				[REPLACE_REPO]: {
					id: Number(REPLACE_REPO_ID),
					name: REPLACE_SLUG,
					full_name: REPLACE_REPO,
					private: false,
					default_branch: 'main',
					html_url: REPLACE_UPDATE_URI,
					owner: { login: 'e2e-fixtures' },
					branches: {
						main: {
							sha: REPLACE_SHA,
							zip_path: replaceZipPath,
							directories: [],
						},
					},
					releases: [],
				},
				[WC_REPO]: {
					id: Number(WC_REPO_ID),
					name: WC_SLUG,
					full_name: WC_REPO,
					private: false,
					default_branch: 'main',
					html_url: WC_UPDATE_URI,
					owner: { login: 'e2e-fixtures' },
					branches: {
						main: {
							sha: WC_SHA,
							zip_path: wcZipPath,
							directories: [],
						},
					},
					releases: [],
				},
			},
			raw_downloads: {},
		},
		runtime
	);
}

function cleanupJ13Fixtures(runtime, minPackageId, minAttemptId) {
	assertNonNegativeSafeInt(minPackageId, 'minPackageId');
	assertNonNegativeSafeInt(minAttemptId, 'minAttemptId');
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const replaceZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${REPLACE_SLUG}-v2.zip`)
	);
	const wcZipPath = assertOwnedFixtureFilePath(
		runtime,
		path.join(runtime.fixturesDir, `${WC_SLUG}-v2.zip`)
	);
	fs.rmSync(replaceZipPath, { force: true });
	fs.rmSync(wcZipPath, { force: true });

	const verification = JSON.parse(
		wpEval(
			`
			${OWNED_SITE_CUSTODY_GUARD_PHP}
			${THEME_CUSTODY_HELPERS_PHP}
			${FAIL_CLOSED_WPDB_HELPERS_PHP}
			$table          = ran_booster_table_name();
			$slug_pattern   = '${J13_SLUG_PATTERN}';
			$min_pkg_id     = $parse_non_negative_env_int( 'E2E_J13_MIN_PACKAGE_ID', 'cleanupJ13Fixtures' );
			$min_attempt_id = $parse_non_negative_env_int( 'E2E_J13_MIN_ATTEMPT_ID', 'cleanupJ13Fixtures' );
			$replace_slug   = (string) getenv( 'E2E_J13_REPLACE_SLUG' );
			$wc_slug        = (string) getenv( 'E2E_J13_WC_SLUG' );

			$wpdb_exec_mutation(
				$wpdb->prepare(
					"DELETE FROM {$table} WHERE id > %d AND provider = %s AND package_type = 2 AND package IN (%s, %s)",
					$min_pkg_id,
					'gh',
					$replace_slug,
					$wc_slug
				),
				'Failed to delete J13 managed theme rows'
			);
			$remaining_packages = $wpdb_select_rows(
				$wpdb->prepare(
					"SELECT id, provider, package_type, package FROM {$table} WHERE id > %d AND provider = %s AND package_type = 2 AND package IN (%s, %s) ORDER BY id ASC",
					$min_pkg_id,
					'gh',
					$replace_slug,
					$wc_slug
				),
				'Failed to verify post-teardown J13 managed theme rows'
			);

			foreach ( array( $replace_slug, $wc_slug ) as $slug ) {
				$remove_verified_theme_fixture_dir( $slug, $slug_pattern );
			}

			$attempts_table     = $wpdb->prefix . 'ran_booster_deployment_attempts';
			$remaining_attempts = array();
			if ( $wpdb_table_exists( $attempts_table, 'Failed to inspect deployment attempts table during J13 teardown' ) ) {
				$wpdb_exec_mutation(
					$wpdb->prepare(
						"DELETE FROM {$attempts_table} WHERE id > %d AND provider = %s AND package_type = %s AND package_slug IN (%s, %s)",
						$min_attempt_id,
						'gh',
						'theme',
						$replace_slug,
						$wc_slug
					),
					'Failed to delete J13 deployment attempt rows'
				);
				$remaining_attempts = $wpdb_select_rows(
					$wpdb->prepare(
						"SELECT id, provider, package_type, package_slug FROM {$attempts_table} WHERE id > %d AND provider = %s AND package_type = %s AND package_slug IN (%s, %s) ORDER BY id ASC",
						$min_attempt_id,
						'gh',
						'theme',
						$replace_slug,
						$wc_slug
					),
					'Failed to verify post-teardown J13 deployment attempt rows'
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
				E2E_J13_REPLACE_SLUG: REPLACE_SLUG,
				E2E_J13_WC_SLUG: WC_SLUG,
				E2E_J13_MIN_PACKAGE_ID: String(minPackageId),
				E2E_J13_MIN_ATTEMPT_ID: String(minAttemptId),
			},
			{ runtime }
		)
	);
	const leftoverErrors = [];
	if (verification.remainingPackages.length > 0) {
		leftoverErrors.push(
			`stray J13 package rows: ${JSON.stringify(verification.remainingPackages)}`
		);
	}
	if (verification.remainingAttempts.length > 0) {
		leftoverErrors.push(
			`stray J13 deployment attempt rows: ${JSON.stringify(verification.remainingAttempts)}`
		);
	}
	if (leftoverErrors.length > 0) {
		throw new Error(
			`Expected zero stray J13 rows after teardown, found ${leftoverErrors.join('; ')}`
		);
	}
}

function cleanupJ13ActivityRows(runtime, minActivityId) {
	assertNonNegativeSafeInt(minActivityId, 'minActivityId');
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	const remaining = JSON.parse(
		wpEval(
			`
			${OWNED_SITE_CUSTODY_GUARD_PHP}
			${FAIL_CLOSED_WPDB_HELPERS_PHP}
			$activity_table = $wpdb->prefix . RAN\\Activity\\ActivityStore::TABLE_SUFFIX;
			if ( ! $wpdb_table_exists( $activity_table, 'Failed to inspect Activity table during J13 teardown' ) ) {
				echo '[]';
				return;
			}
			$min_id       = $parse_non_negative_env_int( 'E2E_J13_MIN_ACTIVITY_ID', 'cleanupJ13ActivityRows' );
			$replace_slug = (string) getenv( 'E2E_J13_REPLACE_SLUG' );
			$wc_slug      = (string) getenv( 'E2E_J13_WC_SLUG' );
			$wpdb_exec_mutation(
				$wpdb->prepare(
					"DELETE FROM {$activity_table} WHERE id > %d AND provider = %s AND subject_type = %s AND subject_identity IN (%s, %s)",
					$min_id,
					'gh',
					'theme',
					$replace_slug,
					$wc_slug
				),
				'Failed to delete J13 Activity rows'
			);
			$leftover = $wpdb_select_rows(
				$wpdb->prepare(
					"SELECT id, operation, provider, subject_type, subject_identity FROM {$activity_table} WHERE id > %d AND provider = %s AND subject_type = %s AND subject_identity IN (%s, %s) ORDER BY id ASC",
					$min_id,
					'gh',
					'theme',
					$replace_slug,
					$wc_slug
				),
				'Failed to verify post-teardown J13 Activity rows'
			);
			echo wp_json_encode( $leftover );
			`,
			{
				...custodyEnv,
				E2E_J13_MIN_ACTIVITY_ID: String(minActivityId),
				E2E_J13_REPLACE_SLUG: REPLACE_SLUG,
				E2E_J13_WC_SLUG: WC_SLUG,
			},
			{ runtime }
		)
	);
	if (remaining.length > 0) {
		throw new Error(
			`Expected zero stray J13 Activity rows after teardown, found: ${JSON.stringify(remaining)}`
		);
	}
}

function readJ13ThemeState(runtime, slug) {
	return JSON.parse(
		wpEval(
			`
			${FAIL_CLOSED_WPDB_HELPERS_PHP}
			$table = ran_booster_table_name();
			$slug  = (string) getenv( 'E2E_J13_SLUG' );
			$rows  = $wpdb_select_rows(
				$wpdb->prepare(
					"SELECT id, package, repository, branch, package_type, source, provider, deployment_policy FROM {$table} WHERE package_type = 2 AND package = %s",
					$slug
				),
				'Failed to read J13 managed theme row'
			);
			$row = $rows[0] ?? null;
			wp_clean_themes_cache( true );
			$dir        = rtrim( (string) get_theme_root(), '/\\\\' ) . DIRECTORY_SEPARATOR . $slug;
			$style_path = $dir . DIRECTORY_SEPARATOR . 'style.css';
			$git_head   = $dir . DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR . 'HEAD';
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
				'managedRow'     => $row,
				'headers'        => $headers,
				'styleContent'   => is_file( $style_path ) && ! is_link( $style_path ) ? file_get_contents( $style_path ) : null,
				'gitDirExists'   => is_dir( $dir . DIRECTORY_SEPARATOR . '.git' ),
				'gitHeadContent' => is_file( $git_head ) && ! is_link( $git_head ) ? file_get_contents( $git_head ) : null,
			) );
			`,
			{ E2E_J13_SLUG: slug },
			{ runtime }
		)
	);
}

function prepareJ13TestState(runtime, teardownSteps) {
	assertNoPreExistingJ13Collisions(runtime);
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
		'j13-activity-cleanup',
		() => cleanupJ13ActivityRows(runtime, preTestMaxActivityId),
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
		'j13-fixtures-cleanup',
		() => cleanupJ13Fixtures(runtime, priorMaxPackageId, priorMaxAttemptId),
	]);

	seedJ13Fixtures(runtime);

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
		page.getByRole('heading', { name: 'Install new theme', level: 2 })
	).toBeVisible();
	await page.waitForLoadState('load');
	expect(new URL(page.url()).searchParams.get('page')).toBe(
		'ran-booster-themes-create'
	);
}

test.describe('J13: Connect an Installed Theme & Working-Copy Guard', () => {
	test('connects normal theme with Model 2 file replacement and links .git working copy without touching files', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J13 seeds and removes unmanaged theme directories and mutates Booster packages; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			const { priorMaxPackageId } = prepareJ13TestState(
				runtime,
				teardownSteps
			);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await navigateFromThemesToInstallTheme(page);

			// 1. Model 2 replace-files-and-connect for unmanaged Theme A (v1.0.0 -> v2.0.0).
			const connectSelect = page.getByLabel(
				'Connect an installed theme',
				{ exact: true }
			);
			const repoInput = page.getByLabel('Theme repository (required)', {
				exact: true,
			});
			const lookupButton = page.getByRole('button', {
				name: 'Look up',
				exact: true,
			});

			await expect(connectSelect).toBeVisible();
			await connectSelect.selectOption(REPLACE_SLUG);
			await expect(repoInput).toHaveValue(REPLACE_REPO);

			await lookupButton.click();
			await expect(
				page.getByText('Repository found.', { exact: true }).first()
			).toBeVisible({ timeout: 15_000 });

			const replaceConnectButton = page.getByRole('button', {
				name: 'Replace files and connect',
				exact: true,
			});
			await expect(replaceConnectButton).toBeEnabled();

			await assertNoHorizontalOverflow(
				page,
				'J13 connect replace-ready desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J13',
				state: 'connect-replace-ready',
				media: 'default',
			});

			await page.setViewportSize(VIEWPORTS.mobile);
			await assertNoHorizontalOverflow(
				page,
				'J13 connect replace-ready mobile'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J13',
				state: 'connect-replace-ready-mobile',
				media: 'default',
			});
			await page.setViewportSize(VIEWPORTS.desktop);

			// Open consent dialog, scan with Axe, verify Escape cancellation returns focus.
			await replaceConnectButton.click();
			const replaceDialog = page.getByRole('dialog', {
				name: 'Connect installed theme',
			});
			await expect(replaceDialog).toBeVisible();
			await expect(replaceDialog).toContainText(
				`Replace the files of ${REPLACE_NAME}?`
			);
			await scanBoosterAccessibility(page, {
				journey: 'J13',
				state: 'connect-replace-dialog',
				media: 'default',
			});

			await page.keyboard.press('Escape');
			await expect(replaceDialog).toHaveCount(0);
			await expect(replaceConnectButton).toBeFocused();

			// Re-open dialog, verify consent gating, and confirm replacement.
			await replaceConnectButton.click();
			await expect(replaceDialog).toBeVisible();
			const dialogConfirmButton = replaceDialog.getByRole('button', {
				name: 'Replace files and connect',
				exact: true,
			});
			const dialogConsentCheckbox = replaceDialog.getByRole('checkbox', {
				name: 'I understand this will replace the installed files.',
			});
			await expect(dialogConfirmButton).toBeDisabled();
			await dialogConsentCheckbox.check();
			await expect(dialogConfirmButton).toBeEnabled();
			await dialogConfirmButton.click();

			await expect(
				page.getByRole('heading', {
					name: `Edit ${REPLACE_NAME}`,
					level: 2,
				})
			).toBeVisible({ timeout: 20_000 });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			await expect(
				page.getByText('v2.0.0 installed').first()
			).toBeVisible();

			await page.reload({ waitUntil: 'domcontentloaded' });
			await expect(
				page.getByRole('heading', {
					name: `Edit ${REPLACE_NAME}`,
					level: 2,
				})
			).toBeVisible();
			await expect(
				page.getByText('v2.0.0 installed').first()
			).toBeVisible();

			const replacedState = readJ13ThemeState(runtime, REPLACE_SLUG);
			expect(Number(replacedState.managedRow?.id)).toBeGreaterThan(
				priorMaxPackageId
			);
			expect(replacedState.managedRow).toMatchObject({
				package: REPLACE_SLUG,
				repository: REPLACE_REPO,
				branch: 'main',
				package_type: '2',
				source: 'branch',
				provider: 'gh',
				deployment_policy: 'manual',
			});
			expect(replacedState.headers).toEqual({
				Name: REPLACE_NAME,
				Version: '2.0.0',
				UpdateURI: REPLACE_UPDATE_URI,
			});
			expect(replacedState.styleContent).toContain(
				'E2E-J13-REMOTE-V2-SENTINEL'
			);
			expect(replacedState.styleContent).not.toContain(
				'E2E-J13-LOCAL-V1-SENTINEL'
			);

			// 2. Navigate back to Install New Theme via UI link and connect .git working-copy Theme B link-only.
			await page
				.getByRole('link', {
					name: 'Install another theme',
					exact: true,
				})
				.click();
			await expect(
				page.getByRole('heading', {
					name: 'Install new theme',
					level: 2,
				})
			).toBeVisible();
			await page.waitForLoadState('load');

			const wcConnectSelect = page.getByLabel(
				'Connect an installed theme',
				{ exact: true }
			);
			const wcRepoInput = page.getByLabel('Theme repository (required)', {
				exact: true,
			});
			await wcConnectSelect.selectOption(WC_SLUG);
			await expect(wcRepoInput).toHaveValue(WC_REPO);

			await expect(
				page.getByText(
					'This theme is a working copy (.git). Booster will connect it without changing its files, with Updates set to Disabled.'
				)
			).toBeVisible();
			const updatesSelect = page.getByRole('combobox', {
				name: 'Updates',
				exact: true,
			});
			await expect(updatesSelect).toHaveValue('disabled');
			await expect(updatesSelect).toBeDisabled();

			await expect(
				page.getByText('Repository found.', { exact: true }).first()
			).toBeVisible({ timeout: 15_000 });

			const connectWorkingCopyButton = page.getByRole('button', {
				name: 'Connect theme',
				exact: true,
			});
			await expect(connectWorkingCopyButton).toBeEnabled();
			await scanBoosterAccessibility(page, {
				journey: 'J13',
				state: 'connect-working-copy-ready',
				media: 'default',
			});

			await connectWorkingCopyButton.click();

			await expect(
				page.getByRole('heading', {
					name: `Edit ${WC_NAME}`,
					level: 2,
				})
			).toBeVisible({ timeout: 20_000 });
			await expect(
				page.getByText('Working copy', { exact: true }).first()
			).toBeVisible();
			await expect(
				page.getByText('v1.0.0 installed').first()
			).toBeVisible();
			await expect(
				page.getByRole('combobox', { name: 'Updates', exact: true })
			).toHaveValue('disabled');
			await expect(
				page.getByRole('button', { name: 'Reinstall', exact: true })
			).toBeDisabled();

			// Durable readback proves Theme B linked with Updates: Disabled and ZERO disk mutation.
			const wcState = readJ13ThemeState(runtime, WC_SLUG);
			expect(Number(wcState.managedRow?.id)).toBeGreaterThan(
				priorMaxPackageId
			);
			expect(wcState.managedRow).toMatchObject({
				package: WC_SLUG,
				repository: WC_REPO,
				branch: 'main',
				package_type: '2',
				source: 'branch',
				provider: 'gh',
				deployment_policy: 'disabled',
			});
			expect(wcState.headers).toEqual({
				Name: WC_NAME,
				Version: '1.0.0',
				UpdateURI: WC_UPDATE_URI,
			});
			expect(wcState.styleContent).toBe(WC_LOCAL_STYLE_CSS);
			expect(wcState.gitDirExists).toBe(true);
			expect(wcState.gitHeadContent).toBe(WC_GIT_HEAD);

			// 3. Verify both themes appear on Managed Themes after reload + forced-colors/mobile scans.
			await navigateToBoosterSection(page, 'Themes');
			await page.reload({ waitUntil: 'domcontentloaded' });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			const themesTable = page.getByRole('table', {
				name: 'Managed Themes',
			});
			const replaceRow = themesTable
				.getByRole('row')
				.filter({ hasText: REPLACE_NAME })
				.first();
			const wcRow = themesTable
				.getByRole('row')
				.filter({ hasText: WC_NAME })
				.first();
			await expect(replaceRow).toBeVisible();
			await expect(replaceRow).toContainText('Manual');
			await expect(wcRow).toBeVisible();
			await expect(wcRow).toContainText('Working copy');
			await expect(wcRow).toContainText('Disabled');

			await assertNoHorizontalOverflow(
				page,
				'J13 managed themes post-connect desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J13',
				state: 'managed-themes-post-connect',
				media: 'default',
			});

			await page.emulateMedia({
				forcedColors: 'active',
				reducedMotion: 'reduce',
			});
			await waitForPaintSettle(page);
			await assertNoHorizontalOverflow(
				page,
				'J13 managed themes forced-colors desktop'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J13',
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
				'J13 managed themes post-connect mobile'
			);
			await scanBoosterAccessibility(page, {
				journey: 'J13',
				state: 'managed-themes-post-connect-mobile',
				media: 'default',
			});

			const logs = assertZeroBlockedOutbound(runtime);
			expect(
				logs.stub.some(
					(entry) =>
						entry.endpoint === 'zipball' &&
						entry.fixture === REPLACE_REPO
				)
			).toBe(true);
			expect(
				logs.stub.some(
					(entry) =>
						(entry.endpoint === 'zipball' ||
							entry.endpoint === 'zipball_not_found') &&
						entry.fixture === WC_REPO
				)
			).toBe(false);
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

	test('connects replace-files theme and .git working-copy theme via native PRG without JavaScript @nojs', async ({
		page,
	}) => {
		const runtime = readRuntimeState();
		test.skip(
			!isHarnessOwnedSite(runtime),
			'J13 @nojs connects unmanaged theme fixtures via native PRG; refusing to run outside a fresh harness-owned self-bootstrapped site.'
		);

		const teardownSteps = [];
		try {
			const { priorMaxPackageId } = prepareJ13TestState(
				runtime,
				teardownSteps
			);

			const errors = trackBrowserErrors(page);
			const phpLogOffset = capturePhpLogOffset(runtime);
			await page.setViewportSize(VIEWPORTS.desktop);

			await loginAsAdmin(page, runtime);
			await navigateFromThemesToInstallTheme(page);

			// 1. Model 2 replace-files-and-connect via native PRG.
			await page
				.getByLabel('Connect an installed theme', { exact: true })
				.selectOption(REPLACE_SLUG);
			await page
				.getByLabel('Theme repository (required)', { exact: true })
				.fill(REPLACE_REPO);
			await page
				.getByRole('button', { name: 'Look up', exact: true })
				.click();

			await expect(
				page.getByText('Repository found.', { exact: true }).first()
			).toBeVisible();
			const inlineConsent = page.getByRole('checkbox', {
				name: 'I understand this will replace the installed files.',
			});
			await expect(inlineConsent).toBeVisible();
			await expect(inlineConsent).not.toBeChecked();

			// Submitting Model 2 replacement without checking consent must be refused cleanly.
			await page
				.getByRole('button', {
					name: 'Replace files and connect',
					exact: true,
				})
				.click();
			await expect(
				page
					.getByText(
						'Confirm that Booster should replace the installed files. No files were changed.'
					)
					.first()
			).toBeVisible();
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes-create'
			);
			const refusedState = readJ13ThemeState(runtime, REPLACE_SLUG);
			expect(refusedState.managedRow).toBeNull();
			expect(refusedState.headers.Version).toBe('1.0.0');
			expect(refusedState.styleContent).toBe(REPLACE_LOCAL_STYLE_CSS);
			// Intentional HTTP 400 refusal on the unchecked native POST may emit one browser network console log.
			expect(
				errors.consoleErrors.filter(
					(msg) =>
						msg !==
						'Failed to load resource: the server responded with a status of 400 (Bad Request)'
				)
			).toEqual([]);
			expect(errors.consoleErrors.length).toBeLessThanOrEqual(1);
			const expected400ConsoleErrorCount = errors.consoleErrors.length;

			// Now check consent, submit, and verify reload persistence.
			const retryConsent = page.getByRole('checkbox', {
				name: 'I understand this will replace the installed files.',
			});
			await expect(retryConsent).toBeVisible();
			await retryConsent.check();
			await page
				.getByRole('button', {
					name: 'Replace files and connect',
					exact: true,
				})
				.click();

			await expect(
				page.getByRole('heading', {
					name: `Edit ${REPLACE_NAME}`,
					level: 2,
				})
			).toBeVisible({ timeout: 20_000 });
			await expect(
				page.getByText('v2.0.0 installed').first()
			).toBeVisible();

			await page.reload({ waitUntil: 'domcontentloaded' });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			await expect(
				page.getByRole('heading', {
					name: `Edit ${REPLACE_NAME}`,
					level: 2,
				})
			).toBeVisible();
			await expect(
				page.getByText('v2.0.0 installed').first()
			).toBeVisible();

			const replacedState = readJ13ThemeState(runtime, REPLACE_SLUG);
			expect(Number(replacedState.managedRow?.id)).toBeGreaterThan(
				priorMaxPackageId
			);
			expect(replacedState.headers.Version).toBe('2.0.0');
			expect(replacedState.styleContent).toContain(
				'E2E-J13-REMOTE-V2-SENTINEL'
			);
			expect(replacedState.styleContent).not.toContain(
				'E2E-J13-LOCAL-V1-SENTINEL'
			);

			// 2. Link-only .git working-copy connect via native PRG.
			await page
				.getByRole('link', {
					name: 'Install another theme',
					exact: true,
				})
				.click();
			await expect(
				page.getByRole('heading', {
					name: 'Install new theme',
					level: 2,
				})
			).toBeVisible();

			await page
				.getByLabel('Connect an installed theme', { exact: true })
				.selectOption(WC_SLUG);
			await page
				.getByLabel('Theme repository (required)', { exact: true })
				.fill(WC_REPO);
			await page
				.getByRole('button', { name: 'Look up', exact: true })
				.click();

			await expect(
				page.getByText(
					'This theme is a working copy (.git). Booster will connect it without changing its files, with Updates set to Disabled.'
				)
			).toBeVisible();
			await page
				.getByRole('button', { name: 'Connect theme', exact: true })
				.click();

			await expect(
				page.getByRole('heading', {
					name: `Edit ${WC_NAME}`,
					level: 2,
				})
			).toBeVisible({ timeout: 20_000 });
			await expect(
				page.getByText('Working copy', { exact: true }).first()
			).toBeVisible();

			const wcState = readJ13ThemeState(runtime, WC_SLUG);
			expect(wcState.managedRow).toMatchObject({
				package: WC_SLUG,
				package_type: '2',
				deployment_policy: 'disabled',
			});
			expect(wcState.styleContent).toBe(WC_LOCAL_STYLE_CSS);
			expect(wcState.gitDirExists).toBe(true);
			expect(wcState.gitHeadContent).toBe(WC_GIT_HEAD);

			await navigateToBoosterSection(page, 'Themes');
			await page.reload({ waitUntil: 'domcontentloaded' });
			expect(new URL(page.url()).searchParams.get('page')).toBe(
				'ran-booster-themes'
			);
			await expect(
				page.getByRole('heading', { name: 'Managed Themes', level: 2 })
			).toBeVisible();
			const nojsThemesTable = page.getByRole('table', {
				name: 'Managed Themes',
			});
			const nojsReplaceRow = nojsThemesTable
				.getByRole('row')
				.filter({ hasText: REPLACE_NAME })
				.first();
			const nojsWcRow = nojsThemesTable
				.getByRole('row')
				.filter({ hasText: WC_NAME })
				.first();
			await expect(nojsReplaceRow).toBeVisible();
			await expect(nojsReplaceRow).toContainText(REPLACE_REPO);
			await expect(nojsReplaceRow).toContainText('Branch');
			await expect(nojsReplaceRow).toContainText('Manual');
			await expect(nojsWcRow).toBeVisible();
			await expect(nojsWcRow).toContainText(WC_REPO);
			await expect(nojsWcRow).toContainText('Working copy');
			await expect(nojsWcRow).toContainText('Disabled');

			await assertNoHorizontalOverflow(
				page,
				'J13 no-JS managed themes desktop'
			);

			await page.setViewportSize(VIEWPORTS.mobile);
			await assertNoHorizontalOverflow(
				page,
				'J13 no-JS managed themes mobile'
			);

			const logs = assertZeroBlockedOutbound(runtime);
			expect(
				logs.stub.some(
					(entry) =>
						entry.endpoint === 'zipball' &&
						entry.fixture === REPLACE_REPO
				)
			).toBe(true);
			expect(
				logs.stub.some(
					(entry) =>
						(entry.endpoint === 'zipball' ||
							entry.endpoint === 'zipball_not_found') &&
						entry.fixture === WC_REPO
				)
			).toBe(false);

			await assertNoPhpErrors(page, {
				logOffset: phpLogOffset,
				runtime,
			});
			expect(
				errors.pageErrors,
				`Unexpected uncaught page errors: ${errors.pageErrors.join(' | ')}`
			).toEqual([]);
			expect(
				errors.consoleErrors.slice(expected400ConsoleErrorCount),
				`Unexpected console errors after intentional 400 consent refusal: ${errors.consoleErrors.slice(expected400ConsoleErrorCount).join(' | ')}`
			).toEqual([]);
		} finally {
			runTeardownSteps([...teardownSteps].reverse());
		}
	});
});
