/**
 * Lossless option snapshot/restore, scoped Activity cleanup, and verified
 * harness-owned Secure Storage lifecycle helpers for Playwright E2E journeys.
 *
 * Security invariants:
 * - Destructive Secure Storage setup/teardown is strictly gated to
 *   `isHarnessOwnedSite(runtime)` (`mode === 'self-bootstrap' && harnessOwned === true && dbOwned === true`),
 *   verifies the disposable-site marker and `scratchDir` containment, refuses
 *   when pre-existing encryption keys or path constants exist, and removes only
 *   storage leaves proven to have been created during the test run.
 * - Option snapshots use lossless `base64_encode(serialize(...))` restored with
 *   `unserialize(base64_decode(..., true), ['allowed_classes' => false])`.
 * - Never prints or logs secret material or raw filesystem paths.
 */

import { expect } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { wpEval } from './session.mjs';
import { isHarnessOwnedSite, readRuntimeState } from './wp-env.mjs';

const DISPOSABLE_MARKER = '.ran-booster-disposable-test-site';
const DISPOSABLE_MARKER_CONTENT = 'RAN Booster disposable test site';

function isCaseInsensitivePlatform() {
	return process.platform === 'darwin' || process.platform === 'win32';
}

function lstatIfExists(filePath) {
	try {
		return fs.lstatSync(filePath);
	} catch (error) {
		if (error && error.code === 'ENOENT') {
			return null;
		}
		throw error;
	}
}

function realpathNative(targetPath) {
	if (typeof fs.realpathSync?.native === 'function') {
		return fs.realpathSync.native(targetPath);
	}
	return fs.realpathSync(targetPath);
}

function normalizeForComparison(targetPath) {
	return isCaseInsensitivePlatform() ? targetPath.toLowerCase() : targetPath;
}

function isSamePath(left, right) {
	return normalizeForComparison(left) === normalizeForComparison(right);
}

function isStrictlyWithin(candidate, container) {
	const normCandidate = normalizeForComparison(candidate);
	const normContainer = normalizeForComparison(container);
	const rel = path.relative(normContainer, normCandidate);
	return (
		rel !== '' &&
		rel !== '..' &&
		!rel.startsWith(`..${path.sep}`) &&
		!path.isAbsolute(rel)
	);
}

function assertNoSymlinkAlongPath(targetPath, label) {
	let cursor = path.resolve(targetPath);
	for (;;) {
		const stat = lstatIfExists(cursor);
		if (!stat) {
			throw new Error(`Refusing ${label}: path component is missing.`);
		}
		if (stat.isSymbolicLink()) {
			throw new Error(`Refusing ${label}: symlink detected in path.`);
		}
		const parent = path.dirname(cursor);
		if (parent === cursor) {
			return;
		}
		cursor = parent;
	}
}

function assertNoSymlinkUpToCanonicalRoot(targetPath, canonicalRoot, label) {
	let cursor = path.resolve(targetPath);
	for (;;) {
		const stat = lstatIfExists(cursor);
		if (stat) {
			if (stat.isSymbolicLink()) {
				throw new Error(
					`Refusing ${label}: symlink detected in target path.`
				);
			}
			if (isSamePath(cursor, canonicalRoot)) {
				return;
			}
		}
		const parent = path.dirname(cursor);
		if (parent === cursor) {
			throw new Error(
				`Refusing ${label}: path does not descend from verified root.`
			);
		}
		cursor = parent;
	}
}

/**
 * Verify that `runtime` describes a fresh harness-owned disposable site on disk
 * (canonical non-symlink paths inside `scratchDir`, valid disposable marker,
 * and loopback site/home URLs) and return custody environment bindings for
 * `OWNED_SITE_CUSTODY_GUARD_PHP`.
 *
 * @param {Object} runtime Runtime descriptor from `readRuntimeState()`.
 * @return {{ E2E_CUSTODY_WP_PATH: string, E2E_CUSTODY_SCRATCH_DIR: string, E2E_CUSTODY_SITE_URL: string, E2E_CUSTODY_HOME_URL: string }} Custody env variables.
 */
export function buildOwnedSiteCustodyEnv(runtime) {
	if (!isHarnessOwnedSite(runtime)) {
		throw new Error(
			'Refusing destructive E2E operation outside a fresh harness-owned self-bootstrapped site.'
		);
	}
	if (
		typeof runtime.scratchDir !== 'string' ||
		runtime.scratchDir === '' ||
		typeof runtime.wpPath !== 'string' ||
		runtime.wpPath === ''
	) {
		throw new Error(
			'Refusing destructive E2E operation: runtime scratchDir or wpPath is missing.'
		);
	}

	const resolvedScratchDir = path.resolve(runtime.scratchDir);
	const scratchStat = lstatIfExists(resolvedScratchDir);
	if (
		!scratchStat ||
		scratchStat.isSymbolicLink() ||
		!scratchStat.isDirectory()
	) {
		throw new Error(
			'Refusing destructive E2E operation: scratch directory is missing, symlinked, or not a directory.'
		);
	}
	assertNoSymlinkAlongPath(
		resolvedScratchDir,
		'destructive E2E scratch directory'
	);
	const canonicalScratchDir = realpathNative(resolvedScratchDir);

	const resolvedWpPath = path.resolve(runtime.wpPath);
	const wpStat = lstatIfExists(resolvedWpPath);
	if (!wpStat || wpStat.isSymbolicLink() || !wpStat.isDirectory()) {
		throw new Error(
			'Refusing destructive E2E operation: WordPress root is missing, symlinked, or not a directory.'
		);
	}
	const canonicalWpPath = realpathNative(resolvedWpPath);
	if (!isStrictlyWithin(canonicalWpPath, canonicalScratchDir)) {
		throw new Error(
			'Refusing destructive E2E operation: WordPress root escapes verified scratch directory.'
		);
	}
	assertNoSymlinkUpToCanonicalRoot(
		resolvedWpPath,
		canonicalScratchDir,
		'destructive E2E WordPress root'
	);

	const markerPath = path.join(canonicalWpPath, DISPOSABLE_MARKER);
	const markerStat = lstatIfExists(markerPath);
	if (!markerStat || markerStat.isSymbolicLink() || !markerStat.isFile()) {
		throw new Error(
			'Refusing destructive E2E operation: disposable-site marker is missing, symlinked, or not a regular file.'
		);
	}
	const canonicalMarkerPath = realpathNative(markerPath);
	if (
		!isSamePath(canonicalMarkerPath, markerPath) ||
		!isStrictlyWithin(canonicalMarkerPath, canonicalWpPath)
	) {
		throw new Error(
			'Refusing destructive E2E operation: disposable-site marker escaped verified WordPress root.'
		);
	}
	if (
		fs.readFileSync(canonicalMarkerPath, 'utf8').trim() !==
		DISPOSABLE_MARKER_CONTENT
	) {
		throw new Error(
			'Refusing destructive E2E operation: disposable-site marker content is invalid.'
		);
	}

	const rawSiteUrl =
		typeof runtime.siteUrl === 'string' && runtime.siteUrl !== ''
			? runtime.siteUrl
			: runtime.baseUrl;
	const rawHomeUrl =
		typeof runtime.baseUrl === 'string' && runtime.baseUrl !== ''
			? runtime.baseUrl
			: runtime.siteUrl;
	const normalizeLoopbackUrl = (rawUrl, label) => {
		if (typeof rawUrl !== 'string' || rawUrl.trim() === '') {
			throw new Error(
				`Refusing destructive E2E operation: missing ${label}.`
			);
		}
		let parsed;
		try {
			parsed = new URL(rawUrl);
		} catch {
			throw new Error(
				`Refusing destructive E2E operation: invalid ${label}.`
			);
		}
		if (
			(parsed.protocol !== 'http:' && parsed.protocol !== 'https:') ||
			!['127.0.0.1', 'localhost', '[::1]', '::1'].includes(
				parsed.hostname.toLowerCase()
			)
		) {
			throw new Error(
				`Refusing destructive E2E operation: ${label} is not a loopback URL.`
			);
		}
		return rawUrl.replace(/\/+$/, '');
	};

	const expectedSiteUrl = normalizeLoopbackUrl(
		rawSiteUrl,
		'runtime.siteUrl/baseUrl'
	);
	const expectedHomeUrl = normalizeLoopbackUrl(
		rawHomeUrl,
		'runtime.baseUrl/siteUrl'
	);

	return {
		E2E_CUSTODY_WP_PATH: canonicalWpPath,
		E2E_CUSTODY_SCRATCH_DIR: canonicalScratchDir,
		E2E_CUSTODY_SITE_URL: expectedSiteUrl,
		E2E_CUSTODY_HOME_URL: expectedHomeUrl,
	};
}

/**
 * PHP guard preamble that binds the resolved WordPress runtime (`ABSPATH`,
 * `WP_CONTENT_DIR`, `WP_PLUGIN_DIR`, `site_url()`, `home_url()`, and the
 * disposable-site marker) to the pinned `runtime` custody env variables before
 * any destructive setup or cleanup mutation, and provides zero-symlink fixture
 * tree verification and removal helpers.
 */
export const OWNED_SITE_CUSTODY_GUARD_PHP = `
	$expected_wp_raw      = (string) getenv( 'E2E_CUSTODY_WP_PATH' );
	$expected_scratch_raw = (string) getenv( 'E2E_CUSTODY_SCRATCH_DIR' );
	$expected_site_url    = rtrim( (string) getenv( 'E2E_CUSTODY_SITE_URL' ), '/' );
	$expected_home_url    = rtrim( (string) getenv( 'E2E_CUSTODY_HOME_URL' ), '/' );
	$expected_wp_path     = '' !== $expected_wp_raw ? realpath( $expected_wp_raw ) : false;
	$expected_scratch     = '' !== $expected_scratch_raw ? realpath( $expected_scratch_raw ) : false;
	$abspath_raw          = rtrim( (string) ABSPATH, '/\\\\' );
	$site_root            = realpath( $abspath_raw );
	$content_raw          = rtrim( (string) WP_CONTENT_DIR, '/\\\\' );
	$content_root         = realpath( $content_raw );
	$plugin_raw           = rtrim( (string) WP_PLUGIN_DIR, '/\\\\' );
	$plugin_root          = realpath( $plugin_raw );
	$marker               = false !== $site_root ? $site_root . DIRECTORY_SEPARATOR . '.ran-booster-disposable-test-site' : '';
	$actual_site_url      = rtrim( (string) site_url(), '/' );
	$actual_home_url      = rtrim( (string) home_url(), '/' );
	if ( false === $expected_wp_path || false === $expected_scratch
		|| '' === $expected_site_url || '' === $expected_home_url
		|| false === $site_root || is_link( $abspath_raw ) || $site_root !== $expected_wp_path
		|| ! str_starts_with( $site_root, $expected_scratch . DIRECTORY_SEPARATOR )
		|| false === $content_root || is_link( $content_raw )
		|| ! str_starts_with( $content_root, $site_root . DIRECTORY_SEPARATOR )
		|| $content_root !== $site_root . DIRECTORY_SEPARATOR . 'wp-content'
		|| false === $plugin_root || is_link( $plugin_raw )
		|| ! str_starts_with( $plugin_root, $content_root . DIRECTORY_SEPARATOR )
		|| $plugin_root !== $content_root . DIRECTORY_SEPARATOR . 'plugins'
		|| $actual_site_url !== $expected_site_url
		|| $actual_home_url !== $expected_home_url
		|| '' === $marker || ! is_file( $marker ) || is_link( $marker ) || realpath( $marker ) !== $marker
		|| 'RAN Booster disposable test site' !== trim( (string) file_get_contents( $marker ) ) ) {
		throw new RuntimeException( 'Refusing destructive E2E mutation: WordPress runtime custody verification failed.' );
	}
	$assert_fixture_tree_safe = static function ( string $dir, string $slug, string $slug_pattern ) use ( $plugin_root ): ?string {
		if ( 1 !== preg_match( $slug_pattern, $slug ) ) {
			throw new RuntimeException( 'Refusing fixture mutation for disallowed slug: ' . $slug );
		}
		$expected_dir = $plugin_root . DIRECTORY_SEPARATOR . $slug;
		if ( $dir !== $expected_dir ) {
			throw new RuntimeException( 'Fixture path does not match canonical WP_PLUGIN_DIR child.' );
		}
		if ( ! file_exists( $dir ) && ! is_link( $dir ) ) {
			return null;
		}
		if ( is_link( $dir ) || ! is_dir( $dir ) ) {
			throw new RuntimeException( 'Refusing to mutate symlinked or non-directory fixture path.' );
		}
		$real_dir = realpath( $dir );
		if ( false === $real_dir || $real_dir !== $expected_dir || ! str_starts_with( $real_dir, $plugin_root . DIRECTORY_SEPARATOR ) ) {
			throw new RuntimeException( 'Fixture directory escaped verified canonical WP_PLUGIN_DIR.' );
		}
		$check_it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $real_dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);
		foreach ( $check_it as $entry ) {
			$entry_path = $entry->getPathname();
			if ( $entry->isLink() || is_link( $entry_path ) ) {
				throw new RuntimeException( 'Refusing to mutate fixture directory containing a symlink.' );
			}
			$real_entry = realpath( $entry_path );
			if ( false === $real_entry || ! str_starts_with( $real_entry, $real_dir . DIRECTORY_SEPARATOR ) ) {
				throw new RuntimeException( 'Fixture entry escaped verified fixture directory.' );
			}
		}
		return $real_dir;
	};
	$remove_verified_fixture_dir = static function ( string $slug, string $slug_pattern ) use ( $plugin_root, $assert_fixture_tree_safe ): void {
		$dir      = $plugin_root . DIRECTORY_SEPARATOR . $slug;
		$real_dir = $assert_fixture_tree_safe( $dir, $slug, $slug_pattern );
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
				throw new RuntimeException( 'Refusing to unlink symlink inside fixture directory.' );
			}
			$entry->isDir() ? rmdir( $entry_path ) : unlink( $entry_path );
		}
		rmdir( $real_dir );
	};
`;

/**
 * Shared fail-closed PHP `$wpdb` helpers for E2E table-existence probes,
 * max-ID baseline reads, SELECT queries, and DELETE/INSERT mutations.
 *
 * Uses `$wpdb->query()` directly (requiring strict non-negative `int` return
 * values, consistent `$wpdb->last_result`, single-cell probe/max-ID rows, and
 * strict `'' === $wpdb->last_error`) so DB failures never collapse into `null`,
 * `0`, or empty result sets.
 */
export const FAIL_CLOSED_WPDB_HELPERS_PHP = `
	global $wpdb;
	if ( ! is_object( $wpdb ) ) {
		throw new RuntimeException( 'WordPress $wpdb global is unavailable.' );
	}
	$wpdb_format_last_error = static function () use ( $wpdb ): string {
		if ( ! is_string( $wpdb->last_error ) ) {
			return ': non-string last_error (' . get_debug_type( $wpdb->last_error ) . ').';
		}
		if ( '' === $wpdb->last_error ) {
			return '.';
		}
		if ( '' === trim( $wpdb->last_error ) ) {
			return ': whitespace-only last_error.';
		}
		return ': ' . $wpdb->last_error;
	};
	$wpdb_table_exists = static function ( string $table, string $context ) use ( $wpdb, $wpdb_format_last_error ): bool {
		if ( '' === $table ) {
			throw new RuntimeException( $context . ': table name must be non-empty.' );
		}
		$wpdb->last_error = '';
		$like             = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $table ) : $table;
		if ( ! is_string( $like ) || '' === $like ) {
			throw new RuntimeException( $context . ': failed to escape table name for table probe query.' );
		}
		$sql = $wpdb->prepare( 'SHOW TABLES LIKE %s', $like );
		if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
			throw new RuntimeException( $context . ': failed to prepare table probe query.' );
		}
		$count = $wpdb->query( $sql );
		if ( ! is_int( $count ) || $count < 0 || '' !== $wpdb->last_error ) {
			throw new RuntimeException(
				$context . ': table probe failed' . $wpdb_format_last_error()
			);
		}
		if ( 0 === $count ) {
			if ( ! is_array( $wpdb->last_result ) || array() !== $wpdb->last_result ) {
				throw new RuntimeException( $context . ': table probe returned inconsistent empty result set.' );
			}
			return false;
		}
		if ( 1 !== $count || ! is_array( $wpdb->last_result ) || 1 !== count( $wpdb->last_result ) || ! array_is_list( $wpdb->last_result ) ) {
			throw new RuntimeException( $context . ': table probe returned inconsistent result set.' );
		}
		$row = $wpdb->last_result[0];
		if ( is_object( $row ) ) {
			$values = array_values( get_object_vars( $row ) );
		} elseif ( is_array( $row ) ) {
			$values = array_values( $row );
		} else {
			throw new RuntimeException( $context . ': table probe returned malformed row.' );
		}
		if ( 1 !== count( $values ) || ! is_string( $values[0] ) || '' === $values[0] ) {
			throw new RuntimeException( $context . ': table probe returned malformed table name cell.' );
		}
		if ( $values[0] !== $table ) {
			throw new RuntimeException( $context . ': table probe returned unexpected table name.' );
		}
		return true;
	};
	$wpdb_select_rows = static function ( $sql, string $context ) use ( $wpdb, $wpdb_format_last_error ): array {
		if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
			throw new RuntimeException( $context . ': empty or invalid SQL query.' );
		}
		$wpdb->last_error = '';
		$count            = $wpdb->query( $sql );
		if ( ! is_int( $count ) || $count < 0 || '' !== $wpdb->last_error ) {
			throw new RuntimeException(
				$context . ': query failed' . $wpdb_format_last_error()
			);
		}
		if ( ! is_array( $wpdb->last_result ) || ! array_is_list( $wpdb->last_result ) || count( $wpdb->last_result ) !== $count ) {
			throw new RuntimeException( $context . ': query returned inconsistent result set.' );
		}
		$rows = array();
		foreach ( $wpdb->last_result as $row ) {
			if ( is_object( $row ) ) {
				$rows[] = get_object_vars( $row );
			} elseif ( is_array( $row ) ) {
				$rows[] = $row;
			} else {
				throw new RuntimeException( $context . ': unexpected row type in result set.' );
			}
		}
		return $rows;
	};
	$wpdb_read_max_id = static function ( string $table, string $context ) use ( $wpdb_table_exists, $wpdb_select_rows ): string {
		if ( ! $wpdb_table_exists( $table, $context ) ) {
			return '0';
		}
		$rows = $wpdb_select_rows( "SELECT COALESCE(MAX(id), 0) AS max_id FROM {$table}", $context );
		if ( 1 !== count( $rows ) || 1 !== count( $rows[0] ) || ! array_key_exists( 'max_id', $rows[0] ) ) {
			throw new RuntimeException( $context . ': max ID query did not return a single max_id cell.' );
		}
		$raw_max = $rows[0]['max_id'];
		if ( is_int( $raw_max ) ) {
			if ( $raw_max < 0 ) {
				throw new RuntimeException( $context . ': max ID query returned negative integer.' );
			}
			return (string) $raw_max;
		}
		if ( is_string( $raw_max ) && 1 === preg_match( '/\\A\\d+\\z/', $raw_max ) ) {
			return $raw_max;
		}
		throw new RuntimeException( $context . ': max ID query returned non-integer value.' );
	};
	$wpdb_exec_mutation = static function ( $sql, string $context ) use ( $wpdb, $wpdb_format_last_error ): int {
		if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
			throw new RuntimeException( $context . ': empty or invalid SQL mutation.' );
		}
		$wpdb->last_error = '';
		$affected         = $wpdb->query( $sql );
		if ( ! is_int( $affected ) || $affected < 0 || '' !== $wpdb->last_error ) {
			throw new RuntimeException(
				$context . ': mutation failed' . $wpdb_format_last_error()
			);
		}
		return $affected;
	};
	$wpdb_delete_rows = static function ( string $table, array $where, string $context, ?array $where_format = null ) use ( $wpdb, $wpdb_format_last_error ): int {
		$wpdb->last_error = '';
		$deleted          = $wpdb->delete( $table, $where, $where_format );
		if ( ! is_int( $deleted ) || $deleted < 0 || '' !== $wpdb->last_error ) {
			throw new RuntimeException(
				$context . ': delete failed' . $wpdb_format_last_error()
			);
		}
		return $deleted;
	};
	$wpdb_insert_row = static function ( string $table, array $data, string $context, ?array $format = null ) use ( $wpdb, $wpdb_format_last_error ): int {
		$wpdb->last_error = '';
		$inserted         = $wpdb->insert( $table, $data, $format );
		if ( ! is_int( $inserted ) || $inserted < 1 || '' !== $wpdb->last_error ) {
			throw new RuntimeException(
				$context . ': insert failed' . $wpdb_format_last_error()
			);
		}
		return $inserted;
	};
	$parse_non_negative_env_int = static function ( string $env_name, string $context ): int {
		$raw = getenv( $env_name );
		if ( ! is_string( $raw ) || 1 !== preg_match( '/\\A\\d+\\z/', $raw ) ) {
			throw new RuntimeException( $context . ': invalid or missing non-negative integer env ' . $env_name . '.' );
		}
		$val = filter_var( $raw, FILTER_VALIDATE_INT );
		if ( ! is_int( $val ) || $val < 0 ) {
			throw new RuntimeException( $context . ': out-of-range non-negative integer env ' . $env_name . '.' );
		}
		return $val;
	};
`;

/**
 * Assert that `value` is a non-negative safe integer suitable as a DB row ID
 * baseline or exclusive lower bound before any destructive cleanup executes.
 *
 * @param {unknown} value Candidate baseline value.
 * @param {string}  label Human-readable field label for error messages.
 * @return {number} Validated non-negative safe integer.
 */
export function assertNonNegativeSafeInt(value, label) {
	if (
		typeof value !== 'number' ||
		!Number.isSafeInteger(value) ||
		value < 0
	) {
		throw new Error(
			`Refusing DB operation with invalid ${label}: expected non-negative safe integer.`
		);
	}
	return value;
}

/**
 * Strictly parse a non-negative safe integer returned by `wpEval` without
 * coercing empty, non-numeric, negative, or truncated output into `0`.
 *
 * @param {unknown} raw   Raw stdout from `wpEval`.
 * @param {string}  label Human-readable field label for error messages.
 * @return {number} Validated non-negative safe integer.
 */
export function parseNonNegativeSafeInt(raw, label) {
	if (typeof raw !== 'string') {
		throw new Error(
			`Failed to parse ${label}: expected string output from wpEval.`
		);
	}
	const trimmed = raw.trim();
	if (!/^\d+$/.test(trimmed)) {
		throw new Error(
			`Failed to parse ${label}: expected non-negative integer output, got ${JSON.stringify(trimmed)}.`
		);
	}
	return assertNonNegativeSafeInt(Number(trimmed), label);
}

/**
 * Execute independent teardown rollback steps in isolation so a failure in one
 * step never skips subsequent rollback steps and never hides errors.
 *
 * @param {Array<[string, () => void]>} steps Named synchronous teardown callbacks.
 */
export function runTeardownSteps(steps) {
	const failures = [];
	for (const [label, step] of steps) {
		try {
			step();
		} catch (error) {
			failures.push({ label, error });
		}
	}
	if (failures.length === 1) {
		throw failures[0].error;
	}
	if (failures.length > 1) {
		const summary = failures
			.map(
				({ label, error }) =>
					`${label}: ${error instanceof Error ? error.message : String(error)}`
			)
			.join('; ');
		throw new AggregateError(
			failures.map(({ error }) => error),
			`Multiple teardown rollback steps failed (${failures.length}): ${summary}`
		);
	}
}

/**
 * Populate a secret input without passing the raw secret string through
 * Playwright's `locator.fill()` action call log (which prints raw fill values
 * on timeout or action failure).
 *
 * @param {import('@playwright/test').Locator} locator           Target secret input locator.
 * @param {string}                             secretValue       Synthetic secret value to set.
 * @param {Object}                             [options]         Optional action timeout override.
 * @param {number}                             [options.timeout] Timeout in milliseconds for visibility, editability, and evaluation checks.
 * @return {Promise<void>} Resolves once the input value and events have been dispatched.
 */
export async function fillSecretInput(locator, secretValue, { timeout } = {}) {
	const actionOptions = timeout === undefined ? {} : { timeout };
	await locator.waitFor({ state: 'visible', ...actionOptions });
	await expect(locator).toBeEditable(actionOptions);
	await locator.evaluate(
		(element, value) => {
			const InputCtor =
				element.ownerDocument?.defaultView?.HTMLInputElement ||
				window.HTMLInputElement;
			if (!InputCtor || !(element instanceof InputCtor)) {
				throw new TypeError(
					'Expected an HTMLInputElement for secret input.'
				);
			}
			const setter = Object.getOwnPropertyDescriptor(
				InputCtor.prototype,
				'value'
			)?.set;
			if (setter) {
				setter.call(element, value);
			} else {
				element.value = value;
			}
			element.dispatchEvent(new Event('input', { bubbles: true }));
			element.dispatchEvent(new Event('change', { bubbles: true }));
		},
		secretValue,
		actionOptions
	);
}

/**
 * Assert that a secret input is uniquely present, visible, and empty using
 * browser-side DOM evaluation returning only a closed status code so a
 * prefilled credential value or element HTML preview can never appear in
 * Playwright timeout or assertion output.
 *
 * @param {import('@playwright/test').Page} page              Active Playwright page.
 * @param {string}                          selector          CSS selector uniquely identifying the target secret `<input>`.
 * @param {Object}                          [options]         Optional timeout override.
 * @param {number}                          [options.timeout] Timeout in milliseconds for polling.
 * @return {Promise<void>} Resolves once the input is uniquely present, visible, and empty.
 */
export async function assertSecretInputEmpty(page, selector, { timeout } = {}) {
	if (typeof selector !== 'string' || selector.trim() === '') {
		throw new TypeError(
			'assertSecretInputEmpty requires a non-empty CSS selector.'
		);
	}
	const pollOptions = timeout === undefined ? {} : { timeout };
	await expect
		.poll(
			() =>
				page.evaluate((cssSelector) => {
					const matches = Array.from(
						document.querySelectorAll(cssSelector)
					);
					if (matches.length === 0) {
						return 'missing';
					}
					if (matches.length > 1) {
						return 'ambiguous';
					}
					const element = matches[0];
					const view =
						element.ownerDocument?.defaultView || globalThis;
					const InputCtor =
						view?.HTMLInputElement || globalThis.HTMLInputElement;
					if (!InputCtor || !(element instanceof InputCtor)) {
						return 'not_input';
					}
					if (
						element.type === 'hidden' ||
						element.hidden ||
						(typeof element.closest === 'function' &&
							element.closest('[hidden]') !== null)
					) {
						return 'hidden';
					}
					if (
						typeof element.checkVisibility === 'function' &&
						!element.checkVisibility({
							checkOpacity: true,
							checkVisibilityCSS: true,
						})
					) {
						return 'hidden';
					}
					const style =
						typeof view?.getComputedStyle === 'function'
							? view.getComputedStyle(element)
							: null;
					if (
						style &&
						(style.display === 'none' ||
							style.visibility === 'hidden' ||
							style.visibility === 'collapse' ||
							Number.parseFloat(style.opacity) === 0)
					) {
						return 'hidden';
					}
					const rect =
						typeof element.getBoundingClientRect === 'function'
							? element.getBoundingClientRect()
							: null;
					const clientRects =
						typeof element.getClientRects === 'function'
							? element.getClientRects()
							: null;
					const hasBox = Boolean(
						rect &&
						rect.width > 0 &&
						rect.height > 0 &&
						(!clientRects || clientRects.length > 0)
					);
					const isFixed = Boolean(
						style && style.position === 'fixed'
					);
					if (
						!hasBox ||
						(!isFixed && element.offsetParent === null)
					) {
						return 'hidden';
					}
					const attrValue =
						typeof element.getAttribute === 'function'
							? element.getAttribute('value')
							: null;
					return element.value === '' && (attrValue ?? '') === ''
						? 'empty'
						: 'non_empty';
				}, selector),
			{
				message:
					'Expected secret input to be uniquely present, visible, and empty (value never printed).',
				...pollOptions,
			}
		)
		.toBe('empty');
}

/**
 * Capture lossless base64-serialized snapshots of WordPress options before mutation.
 *
 * @param {string[]}    optionNames       Option names to snapshot.
 * @param {Object}      [options]         Optional runtime pinning override.
 * @param {Object|null} [options.runtime] Optional pinned runtime descriptor.
 * @return {Object<string, { exists: boolean, serializedBase64: string | null }>} Snapshot map keyed by option name.
 */
export function snapshotOptions(optionNames, { runtime = null } = {}) {
	return JSON.parse(
		wpEval(
			`
			$names    = json_decode( (string) getenv( 'E2E_STATE_OPTIONS' ), true );
			$sentinel = new stdClass();
			$result   = array();
			foreach ( is_array( $names ) ? $names : array() as $name ) {
				if ( ! is_string( $name ) || '' === $name ) {
					continue;
				}
				$existing        = get_option( $name, $sentinel );
				$exists          = ( $existing !== $sentinel );
				$result[ $name ] = array(
					'exists'           => $exists,
					'serializedBase64' => $exists ? base64_encode( serialize( $existing ) ) : null,
				);
			}
			echo wp_json_encode( $result );
			`,
			{ E2E_STATE_OPTIONS: JSON.stringify(optionNames) },
			runtime ? { runtime } : {}
		)
	);
}

/**
 * Losslessly restore WordPress options captured by `snapshotOptions`.
 *
 * Enforces owned-site custody verification in both Node
 * (`buildOwnedSiteCustodyEnv`) and PHP (`OWNED_SITE_CUSTODY_GUARD_PHP`) before
 * any `update_option()` or `delete_option()` write can execute.
 *
 * @param {Object<string, { exists: boolean, serializedBase64: string | null }> | null} snapshots         Snapshot map.
 * @param {Object}                                                                      [options]         Optional runtime pinning override.
 * @param {Object|null}                                                                 [options.runtime] Optional pinned runtime descriptor.
 */
export function restoreOptions(snapshots, { runtime = null } = {}) {
	if (!snapshots || typeof snapshots !== 'object') {
		return;
	}
	const targetRuntime = runtime ?? readRuntimeState();
	const custodyEnv = buildOwnedSiteCustodyEnv(targetRuntime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$snapshots = json_decode( (string) getenv( 'E2E_STATE_OPTION_SNAPSHOTS' ), true );
		if ( ! is_array( $snapshots ) ) {
			return;
		}
		foreach ( $snapshots as $name => $entry ) {
			if ( ! is_string( $name ) || '' === $name || ! is_array( $entry ) ) {
				continue;
			}
			if ( ! empty( $entry['exists'] ) ) {
				$encoded = is_string( $entry['serializedBase64'] ?? null ) ? $entry['serializedBase64'] : '';
				$raw     = base64_decode( $encoded, true );
				if ( false === $raw ) {
					throw new RuntimeException( 'Failed to decode snapshotted option payload: ' . $name );
				}
				$value = unserialize( $raw, array( 'allowed_classes' => false ) );
				if ( false === $value && 'b:0;' !== $raw ) {
					throw new RuntimeException( 'Failed to unserialize snapshotted option payload: ' . $name );
				}
				update_option( $name, $value, false );
			} else {
				delete_option( $name );
			}
		}
		`,
		{
			...custodyEnv,
			E2E_STATE_OPTION_SNAPSHOTS: JSON.stringify(snapshots),
		},
		{ runtime: targetRuntime }
	);
}

/**
 * Capture a lossless base64-serialized snapshot of all scheduled
 * `RAN\Deployment\WordPressWorkerWakeup::HOOK` WP-Cron events before mutation.
 *
 * @param {Object} runtime Pinned runtime descriptor from `readRuntimeState()`.
 * @return {string} Base64-encoded PHP-serialized list of wakeup cron entries.
 */
export function snapshotDeploymentWakeupCron(runtime) {
	return wpEval(
		`
		$hook   = RAN\\Deployment\\WordPressWorkerWakeup::HOOK;
		$crons  = _get_cron_array();
		$events = array();
		if ( is_array( $crons ) ) {
			foreach ( $crons as $timestamp => $hooks ) {
				if ( ! is_array( $hooks ) || ! isset( $hooks[ $hook ] ) || ! is_array( $hooks[ $hook ] ) ) {
					continue;
				}
				foreach ( $hooks[ $hook ] as $sig => $event ) {
					if ( ! is_array( $event ) ) {
						continue;
					}
					$events[] = array(
						'timestamp' => (int) $timestamp,
						'sig'       => (string) $sig,
						'event'     => $event,
					);
				}
			}
		}
		echo base64_encode( serialize( $events ) );
		`,
		{},
		{ runtime }
	);
}

/**
 * Restore scheduled `RAN\Deployment\WordPressWorkerWakeup::HOOK` WP-Cron
 * events captured by `snapshotDeploymentWakeupCron`, sorting numeric timestamp
 * keys strictly ascending before `_set_cron_array()` with `'version'` kept
 * intact at the end, and verifying restored wakeups are present and reachable
 * in `wp_get_ready_cron_jobs()`.
 *
 * Enforces owned-site custody verification in both Node
 * (`buildOwnedSiteCustodyEnv`) and PHP (`OWNED_SITE_CUSTODY_GUARD_PHP`) before
 * modifying WP-Cron.
 *
 * @param {Object}      runtime            Pinned runtime descriptor from `readRuntimeState()`.
 * @param {string|null} serializedSnapshot Snapshot returned by `snapshotDeploymentWakeupCron`.
 */
export function restoreDeploymentWakeupCron(runtime, serializedSnapshot) {
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		$encoded = (string) getenv( 'E2E_STATE_CRON_SNAPSHOT' );
		$events  = array();
		if ( '' !== $encoded ) {
			$raw = base64_decode( $encoded, true );
			if ( false === $raw ) {
				throw new RuntimeException( 'Failed to decode snapshotted deployment wakeup cron payload.' );
			}
			$decoded = unserialize( $raw, array( 'allowed_classes' => false ) );
			if ( ! is_array( $decoded ) ) {
				throw new RuntimeException( 'Failed to unserialize snapshotted deployment wakeup cron payload.' );
			}
			$events = $decoded;
		}
		$hook     = RAN\\Deployment\\WordPressWorkerWakeup::HOOK;
		$raw_cron = function_exists( 'get_option' ) ? get_option( 'cron' ) : null;
		$crons    = _get_cron_array();
		if ( ! is_array( $crons ) ) {
			$crons = array();
		}
		$version = is_array( $raw_cron ) && isset( $raw_cron['version'] )
			? $raw_cron['version']
			: ( $crons['version'] ?? 2 );
		unset( $crons['version'] );

		foreach ( $crons as $timestamp => $hooks ) {
			if ( is_array( $hooks ) && isset( $hooks[ $hook ] ) ) {
				unset( $crons[ $timestamp ][ $hook ] );
				if ( empty( $crons[ $timestamp ] ) ) {
					unset( $crons[ $timestamp ] );
				}
			}
		}

		$expected = array();
		foreach ( $events as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['timestamp'], $entry['sig'], $entry['event'] ) || ! is_array( $entry['event'] ) ) {
				continue;
			}
			$ts  = (int) $entry['timestamp'];
			$sig = (string) $entry['sig'];
			if ( ! isset( $crons[ $ts ] ) || ! is_array( $crons[ $ts ] ) ) {
				$crons[ $ts ] = array();
			}
			if ( ! isset( $crons[ $ts ][ $hook ] ) || ! is_array( $crons[ $ts ][ $hook ] ) ) {
				$crons[ $ts ][ $hook ] = array();
			}
			$crons[ $ts ][ $hook ][ $sig ] = $entry['event'];
			$expected[]                    = array(
				'timestamp' => $ts,
				'sig'       => $sig,
				'event'     => $entry['event'],
			);
		}

		ksort( $crons, SORT_NUMERIC );
		$crons['version'] = $version;
		_set_cron_array( $crons );

		$restored = _get_cron_array();
		if ( ! is_array( $restored ) ) {
			throw new RuntimeException( 'Deployment wakeup cron verification failed: cron array unavailable after restore.' );
		}
		if ( function_exists( 'get_option' ) ) {
			$stored_option = get_option( 'cron' );
			if ( ! is_array( $stored_option ) || ( $stored_option['version'] ?? null ) !== $version || 'version' !== array_key_last( $stored_option ) ) {
				throw new RuntimeException( 'Deployment wakeup cron verification failed: stored cron version metadata invalid after restore.' );
			}
		}
		$restored_timestamps = array();
		$restored_hook_count = 0;
		foreach ( $restored as $ts_key => $hooks ) {
			if ( 'version' === $ts_key ) {
				continue;
			}
			if ( ! is_int( $ts_key ) ) {
				throw new RuntimeException( 'Deployment wakeup cron verification failed: non-numeric timestamp key present after restore.' );
			}
			$restored_timestamps[] = $ts_key;
			if ( is_array( $hooks ) && isset( $hooks[ $hook ] ) && is_array( $hooks[ $hook ] ) ) {
				$restored_hook_count += count( $hooks[ $hook ] );
			}
		}
		$sorted_timestamps = $restored_timestamps;
		sort( $sorted_timestamps, SORT_NUMERIC );
		if ( $restored_timestamps !== $sorted_timestamps ) {
			throw new RuntimeException( 'Deployment wakeup cron verification failed: cron timestamps are not sorted ascending after restore.' );
		}

		$check_now = time();
		$ready     = function_exists( 'wp_get_ready_cron_jobs' ) ? wp_get_ready_cron_jobs() : null;
		foreach ( $expected as $entry ) {
			$ts  = $entry['timestamp'];
			$sig = $entry['sig'];
			if ( ! isset( $restored[ $ts ][ $hook ][ $sig ] ) || $restored[ $ts ][ $hook ][ $sig ] !== $entry['event'] ) {
				throw new RuntimeException( 'Deployment wakeup cron verification failed: restored wakeup event missing after _set_cron_array().' );
			}
			if ( is_array( $ready ) && $ts <= $check_now && ! isset( $ready[ $ts ][ $hook ][ $sig ] ) ) {
				throw new RuntimeException( 'Deployment wakeup cron verification failed: restored due wakeup event is unreachable in wp_get_ready_cron_jobs().' );
			}
		}
		if ( $restored_hook_count !== count( $expected ) ) {
			throw new RuntimeException( 'Deployment wakeup cron verification failed: unexpected deployment wakeup events remain after restore.' );
		}
		`,
		{
			...custodyEnv,
			E2E_STATE_CRON_SNAPSHOT: serializedSnapshot || '',
		},
		{ runtime }
	);
}

/**
 * Read the current maximum Activity journal row ID so teardown deletes only
 * rows created by the active journey.
 *
 * @param {Object}      [options]         Optional runtime pinning override.
 * @param {Object|null} [options.runtime] Optional pinned runtime descriptor.
 * @return {number} Current max Activity row ID, or 0 when the table is absent.
 */
export function readMaxActivityId({ runtime = null } = {}) {
	return parseNonNegativeSafeInt(
		wpEval(
			`
			${FAIL_CLOSED_WPDB_HELPERS_PHP}
			$activity_table = $wpdb->prefix . RAN\\Activity\\ActivityStore::TABLE_SUFFIX;
			echo $wpdb_read_max_id( $activity_table, 'Failed to read max Activity ID' );
		`,
			{},
			runtime ? { runtime } : {}
		),
		'max Activity ID'
	);
}

/**
 * Delete Activity rows created after `minActivityId` matching an exact Core
 * operation code (and optional subject identity).
 *
 * Enforces owned-site custody verification in both Node
 * (`buildOwnedSiteCustodyEnv`) and PHP (`OWNED_SITE_CUSTODY_GUARD_PHP`) before
 * any `DELETE` executes.
 *
 * @param {number}      minActivityId     Exclusive lower bound row ID.
 * @param {string}      operation         Exact Activity operation name.
 * @param {string|null} [subject=null]    Optional exact subject_identity filter.
 * @param {Object}      [options]         Optional runtime pinning override.
 * @param {Object|null} [options.runtime] Optional pinned runtime descriptor.
 */
export function cleanupActivityRows(
	minActivityId,
	operation,
	subject = null,
	{ runtime = null } = {}
) {
	assertNonNegativeSafeInt(minActivityId, 'minActivityId');
	if (typeof operation !== 'string' || operation === '') {
		throw new Error(
			'Refusing unfiltered Activity cleanup without an explicit operation.'
		);
	}
	const targetRuntime = runtime ?? readRuntimeState();
	const custodyEnv = buildOwnedSiteCustodyEnv(targetRuntime);
	wpEval(
		`
		${OWNED_SITE_CUSTODY_GUARD_PHP}
		${FAIL_CLOSED_WPDB_HELPERS_PHP}
		$activity_table = $wpdb->prefix . RAN\\Activity\\ActivityStore::TABLE_SUFFIX;
		if ( ! $wpdb_table_exists( $activity_table, 'Failed to inspect Activity table during cleanup' ) ) {
			return;
		}
		$min_id    = $parse_non_negative_env_int( 'E2E_STATE_MIN_ACTIVITY_ID', 'Activity cleanup' );
		$operation = (string) getenv( 'E2E_STATE_OPERATION' );
		$subject   = (string) getenv( 'E2E_STATE_SUBJECT' );
		if ( '' === $operation ) {
			throw new RuntimeException( 'Refusing unfiltered Activity cleanup without an explicit operation.' );
		}
		if ( '' !== $subject ) {
			$wpdb_exec_mutation(
				$wpdb->prepare(
					"DELETE FROM {$activity_table} WHERE id > %d AND operation = %s AND subject_identity = %s",
					$min_id,
					$operation,
					$subject
				),
				'Failed to delete subject-scoped Activity rows'
			);
			return;
		}
		$wpdb_exec_mutation(
			$wpdb->prepare(
				"DELETE FROM {$activity_table} WHERE id > %d AND operation = %s",
				$min_id,
				$operation
			),
			'Failed to delete operation-scoped Activity rows'
		);
		`,
		{
			...custodyEnv,
			E2E_STATE_MIN_ACTIVITY_ID: String(minActivityId),
			E2E_STATE_OPERATION: operation,
			E2E_STATE_SUBJECT: subject || '',
		},
		{ runtime: targetRuntime }
	);
}

/**
 * Verify zero pre-existing Secure Storage state on a harness-owned site and
 * back up `wp-config.php` before any storage provisioning mutation.
 *
 * @param {Object} runtime Runtime descriptor from `readRuntimeState()`.
 * @param {string} prefix  Safe filename prefix for the `wp-config.php` backup.
 * @return {{ wpPath: string, wpConfigPath: string, wpConfigBackup: string, scratchDir: string, baseExisted: boolean, preExistingEntries: string[], runtime: Object }} Teardown snapshot.
 */
export function prepareCleanHarnessStorage(runtime, prefix) {
	if (!/^[a-z0-9-]+$/i.test(prefix)) {
		throw new Error(`Invalid backup prefix: ${prefix}`);
	}
	const custodyEnv = buildOwnedSiteCustodyEnv(runtime);

	const preState = JSON.parse(
		wpEval(
			`
			${OWNED_SITE_CUSTODY_GUARD_PHP}
			if ( defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ) || defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE' ) ) {
				throw new RuntimeException( 'Refusing Secure Storage setup: encrypted secrets path constant is already configured.' );
			}
			if ( false !== get_option( 'ran_booster_secrets_key_v1', false )
				|| null !== ( new RAN\\Secrets\\SiteKeyStore() )->load( false ) ) {
				throw new RuntimeException( 'Refusing Secure Storage setup: pre-existing encryption key detected.' );
			}
			$base = dirname( $site_root ) . '/.ran-booster';
			$base_existed = is_dir( $base ) && ! is_link( $base );
			$pre_entries  = array();
			if ( $base_existed ) {
				foreach ( scandir( $base ) ?: array() as $entry ) {
					if ( '.' !== $entry && '..' !== $entry ) {
						$pre_entries[] = $entry;
					}
				}
			}
			echo wp_json_encode( array(
				'baseExisted'        => $base_existed,
				'preExistingEntries' => $pre_entries,
			) );
			`,
			custodyEnv,
			{ runtime }
		)
	);

	const wpConfigPath = path.join(
		custodyEnv.E2E_CUSTODY_WP_PATH,
		'wp-config.php'
	);
	const wpConfigStat = lstatIfExists(wpConfigPath);
	if (
		!wpConfigStat ||
		wpConfigStat.isSymbolicLink() ||
		!wpConfigStat.isFile()
	) {
		throw new Error(
			'Refusing Secure Storage setup: wp-config.php is missing, symlinked, or not a regular file.'
		);
	}
	const wpConfigBackup = path.join(
		custodyEnv.E2E_CUSTODY_SCRATCH_DIR,
		`${prefix}-wp-config.backup.php`
	);
	const backupStat = lstatIfExists(wpConfigBackup);
	if (backupStat && (backupStat.isSymbolicLink() || !backupStat.isFile())) {
		throw new Error(
			'Refusing Secure Storage setup: wp-config.php backup path is symlinked or not a regular file.'
		);
	}
	fs.copyFileSync(wpConfigPath, wpConfigBackup);

	return {
		wpPath: custodyEnv.E2E_CUSTODY_WP_PATH,
		wpConfigPath,
		wpConfigBackup,
		scratchDir: custodyEnv.E2E_CUSTODY_SCRATCH_DIR,
		baseExisted: Boolean(preState.baseExisted),
		preExistingEntries: Array.isArray(preState.preExistingEntries)
			? preState.preExistingEntries
			: [],
		runtime,
	};
}

/**
 * Independently verify harness-owned scratch containment, non-symlink canonical
 * paths, and the disposable-site marker before restoring `wp-config.php` from
 * its backup and removing the backup file.
 *
 * Never logs raw filesystem paths in thrown error messages.
 *
 * @param {{ wpPath?: string, wpConfigPath: string, wpConfigBackup: string, scratchDir: string }} snapshot Teardown snapshot.
 */
export function restoreVerifiedWpConfigBackup(snapshot) {
	if (
		!snapshot ||
		typeof snapshot.scratchDir !== 'string' ||
		!snapshot.scratchDir ||
		typeof snapshot.wpConfigPath !== 'string' ||
		!snapshot.wpConfigPath ||
		typeof snapshot.wpConfigBackup !== 'string' ||
		!snapshot.wpConfigBackup
	) {
		throw new Error(
			'Refusing wp-config.php restore: missing required snapshot paths.'
		);
	}

	const resolvedScratchDir = path.resolve(snapshot.scratchDir);
	const scratchStat = lstatIfExists(resolvedScratchDir);
	if (
		!scratchStat ||
		scratchStat.isSymbolicLink() ||
		!scratchStat.isDirectory()
	) {
		throw new Error(
			'Refusing wp-config.php restore: scratch directory is missing, symlinked, or not a directory.'
		);
	}
	assertNoSymlinkAlongPath(
		resolvedScratchDir,
		'wp-config.php restore scratch directory'
	);
	const canonicalScratchDir = realpathNative(resolvedScratchDir);
	if (
		!isSamePath(canonicalScratchDir, resolvedScratchDir) ||
		fs.realpathSync(resolvedScratchDir) !== resolvedScratchDir
	) {
		throw new Error(
			'Refusing wp-config.php restore: scratch directory path is not canonical or traverses a symlink.'
		);
	}

	const resolvedWpConfig = path.resolve(snapshot.wpConfigPath);
	const resolvedSiteRoot = path.resolve(
		typeof snapshot.wpPath === 'string' && snapshot.wpPath
			? snapshot.wpPath
			: path.dirname(resolvedWpConfig)
	);
	const siteRootStat = lstatIfExists(resolvedSiteRoot);
	if (
		!siteRootStat ||
		siteRootStat.isSymbolicLink() ||
		!siteRootStat.isDirectory()
	) {
		throw new Error(
			'Refusing wp-config.php restore: site root is missing, symlinked, or not a directory.'
		);
	}
	const canonicalSiteRoot = realpathNative(resolvedSiteRoot);
	if (!isStrictlyWithin(canonicalSiteRoot, canonicalScratchDir)) {
		throw new Error(
			'Refusing wp-config.php restore: site root escapes verified scratch directory.'
		);
	}
	assertNoSymlinkUpToCanonicalRoot(
		resolvedSiteRoot,
		canonicalScratchDir,
		'wp-config.php restore site root'
	);

	const markerPath = path.join(canonicalSiteRoot, DISPOSABLE_MARKER);
	const markerStat = lstatIfExists(markerPath);
	if (!markerStat || markerStat.isSymbolicLink() || !markerStat.isFile()) {
		throw new Error(
			'Refusing wp-config.php restore: disposable-site marker is missing, symlinked, or not a regular file.'
		);
	}
	const canonicalMarkerPath = realpathNative(markerPath);
	if (
		!isSamePath(canonicalMarkerPath, markerPath) ||
		!isStrictlyWithin(canonicalMarkerPath, canonicalSiteRoot)
	) {
		throw new Error(
			'Refusing wp-config.php restore: disposable-site marker path escaped verified site root.'
		);
	}
	const markerContent = fs.readFileSync(canonicalMarkerPath, 'utf8').trim();
	if (markerContent !== DISPOSABLE_MARKER_CONTENT) {
		throw new Error(
			'Refusing wp-config.php restore: disposable-site marker content is invalid.'
		);
	}

	if (path.basename(resolvedWpConfig) !== 'wp-config.php') {
		throw new Error(
			'Refusing wp-config.php restore: target filename must be wp-config.php.'
		);
	}
	const resolvedConfigParent = path.dirname(resolvedWpConfig);
	const configParentStat = lstatIfExists(resolvedConfigParent);
	if (
		!configParentStat ||
		configParentStat.isSymbolicLink() ||
		!configParentStat.isDirectory()
	) {
		throw new Error(
			'Refusing wp-config.php restore: target parent directory is missing, symlinked, or not a directory.'
		);
	}
	const canonicalConfigParent = realpathNative(resolvedConfigParent);
	if (!isSamePath(canonicalConfigParent, canonicalSiteRoot)) {
		throw new Error(
			'Refusing wp-config.php restore: target wp-config.php is outside verified site root.'
		);
	}
	assertNoSymlinkUpToCanonicalRoot(
		resolvedConfigParent,
		canonicalScratchDir,
		'wp-config.php restore target parent'
	);
	const targetStat = lstatIfExists(resolvedWpConfig);
	if (targetStat) {
		if (targetStat.isSymbolicLink() || !targetStat.isFile()) {
			throw new Error(
				'Refusing wp-config.php restore: target wp-config.php is a symlink or non-regular file.'
			);
		}
		if (targetStat.nlink !== 1) {
			throw new Error(
				'Refusing wp-config.php restore: target wp-config.php is hard-linked.'
			);
		}
		const canonicalExistingTarget = realpathNative(resolvedWpConfig);
		if (
			!isSamePath(
				canonicalExistingTarget,
				path.join(canonicalSiteRoot, 'wp-config.php')
			)
		) {
			throw new Error(
				'Refusing wp-config.php restore: target wp-config.php canonical path escaped verified site root.'
			);
		}
	}
	const canonicalTarget = path.join(canonicalSiteRoot, 'wp-config.php');

	const resolvedBackup = path.resolve(snapshot.wpConfigBackup);
	const backupStat = lstatIfExists(resolvedBackup);
	if (!backupStat || backupStat.isSymbolicLink() || !backupStat.isFile()) {
		throw new Error(
			'Refusing wp-config.php restore: backup file is missing, symlinked, or not a regular file.'
		);
	}
	const canonicalBackup = realpathNative(resolvedBackup);
	if (!isStrictlyWithin(canonicalBackup, canonicalScratchDir)) {
		throw new Error(
			'Refusing wp-config.php restore: backup file escapes verified scratch directory.'
		);
	}
	assertNoSymlinkUpToCanonicalRoot(
		resolvedBackup,
		canonicalScratchDir,
		'wp-config.php restore backup'
	);
	if (
		isSamePath(canonicalBackup, canonicalTarget) ||
		(targetStat &&
			backupStat.dev === targetStat.dev &&
			backupStat.ino === targetStat.ino)
	) {
		throw new Error(
			'Refusing wp-config.php restore: backup file must not be the same file as target wp-config.php.'
		);
	}
	if (backupStat.nlink !== 1) {
		throw new Error(
			'Refusing wp-config.php restore: backup file is hard-linked.'
		);
	}

	fs.copyFileSync(canonicalBackup, canonicalTarget);
	fs.rmSync(canonicalBackup, { force: true });
}

/**
 * Remove only a storage leaf proven to have been created inside the owned
 * `scratchDir` during the test run, clear the site encryption key option, and
 * restore the backed-up `wp-config.php`.
 *
 * @param {{ wpPath?: string, wpConfigPath: string, wpConfigBackup: string, scratchDir: string, baseExisted: boolean, preExistingEntries: string[], runtime?: Object } | null} snapshot Teardown snapshot from `prepareCleanHarnessStorage`.
 */
export function restoreHarnessStorage(snapshot) {
	if (!snapshot) {
		return;
	}

	const targetRuntime = snapshot.runtime ?? readRuntimeState();
	const custodyEnv = buildOwnedSiteCustodyEnv(targetRuntime);

	runTeardownSteps([
		[
			'php-storage-leaf-rollback',
			() => {
				wpEval(
					`
					${OWNED_SITE_CUSTODY_GUARD_PHP}
					$scratch_root = $expected_scratch;
					delete_option( 'ran_booster_secrets_key_v1' );
					$pre_entries  = json_decode( (string) getenv( 'E2E_STATE_PRE_ENTRIES' ), true );
					$pre_entries  = is_array( $pre_entries ) ? $pre_entries : array();
					$base_existed = '1' === (string) getenv( 'E2E_STATE_BASE_EXISTED' );
					$configured   = defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE' )
						? constant( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE' )
						: ( defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' )
							? rtrim( (string) constant( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ), '/' ) . '/ran-booster-store.json'
							: '' );
					if ( is_string( $configured ) && '' !== $configured ) {
						$leaf      = dirname( $configured );
						$leaf_name = basename( $leaf );
						$base      = dirname( $leaf );
						$parent    = dirname( $site_root );
						$real_leaf = realpath( $leaf );
						if ( false !== $real_leaf && false !== $scratch_root && '.ran-booster' === basename( $base )
							&& $base === $parent . '/.ran-booster'
							&& str_starts_with( $real_leaf, $base . DIRECTORY_SEPARATOR )
							&& str_starts_with( $real_leaf, $scratch_root . DIRECTORY_SEPARATOR )
							&& ! is_link( $leaf )
							&& ! in_array( $leaf_name, $pre_entries, true ) ) {
							foreach ( glob( $real_leaf . '/{,.}[!.,!..]*', GLOB_BRACE ) ?: array() as $entry ) {
								if ( is_file( $entry ) || is_link( $entry ) ) {
									unlink( $entry );
								}
							}
							rmdir( $real_leaf );
							if ( ! $base_existed && is_dir( $base ) && ! is_link( $base ) ) {
								$remaining = array_diff( scandir( $base ) ?: array(), array( '.', '..' ) );
								if ( array() === $remaining ) {
									rmdir( $base );
								}
							}
						}
					}
					`,
					{
						...custodyEnv,
						E2E_STATE_BASE_EXISTED: snapshot.baseExisted
							? '1'
							: '0',
						E2E_STATE_PRE_ENTRIES: JSON.stringify(
							snapshot.preExistingEntries
						),
					},
					{ runtime: targetRuntime }
				);
			},
		],
		[
			'wp-config-restore',
			() => {
				restoreVerifiedWpConfigBackup(snapshot);
			},
		],
	]);
}

/**
 * Wait two animation frames so emulated media changes (e.g. `forcedColors: 'active'`)
 * settle computed styles before layout or Axe checks run.
 *
 * @param {import('@playwright/test').Page} page Active Playwright page.
 * @return {Promise<void>} Resolves after two animation frames.
 */
export async function waitForPaintSettle(page) {
	await page.evaluate(
		() =>
			new Promise((resolve) =>
				window.requestAnimationFrame(() =>
					window.requestAnimationFrame(resolve)
				)
			)
	);
}
