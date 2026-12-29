<?php
/**
 * Shared PHP seed, state-readback, custody, and cleanup helpers for Playwright E2E journeys.
 *
 * Invoked from `tests/e2e/helpers/journey-fixtures.mjs` via WP-CLI `wp eval` with
 * JSON payloads supplied on `php://stdin` (never via argv or environment variables
 * for secrets) and explicit disposable-site or owned-site custody verification.
 *
 * @package RAN\Tests\E2E\Support
 */

declare(strict_types=1);

namespace RAN\Tests\E2E\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use SplFileObject;
use Throwable;
use wpdb;
use ZipArchive;

/**
 * Read the complete contents of a local file or stream via SplFileObject.
 */
function read_stream_contents( string $path ): string {
	$stream = new SplFileObject( $path, 'rb' );
	$buffer = '';
	while ( ! $stream->eof() ) {
		$chunk = $stream->fread( 8192 );
		if ( ! is_string( $chunk ) || '' === $chunk ) {
			break;
		}
		$buffer .= $chunk;
	}
	return $buffer;
}

/**
 * Write raw text bytes to a local file or stream via SplFileObject.
 */
function write_stream_contents( string $path, string $content ): void {
	$stream = new SplFileObject( $path, 'wb' );
	$stream->fwrite( $content );
	$stream->fflush();
}

/**
 * Decode the JSON payload supplied on php://stdin as an associative array.
 *
 * @return array<string, mixed>
 */
function read_stdin_payload(): array {
	$raw = trim( read_stream_contents( 'php://stdin' ) );
	if ( '' === $raw ) {
		return array();
	}
	$decoded = json_decode( $raw, true );
	if ( ! is_array( $decoded ) ) {
		throw new RuntimeException( 'Invalid JSON payload on php://stdin for E2E seed helper.' );
	}
	$result = array();
	foreach ( $decoded as $key => $value ) {
		if ( is_string( $key ) ) {
			$result[ $key ] = $value;
		}
	}
	return $result;
}

/**
 * Read a required non-empty string field from a payload array.
 *
 * @param array<string, mixed> $payload Input payload.
 */
function require_string_field( #[\SensitiveParameter] array $payload, string $key, string $context ): string {
	$value = $payload[ $key ] ?? null;
	if ( ! is_string( $value ) || '' === $value ) {
		throw new RuntimeException( $context . ': missing or empty string field "' . $key . '".' );
	}
	return $value;
}

/**
 * Read an optional string field from a payload array.
 *
 * @param array<string, mixed> $payload Input payload.
 */
function optional_string_field( #[\SensitiveParameter] array $payload, string $key, string $default_value = '' ): string {
	return is_string( $payload[ $key ] ?? null ) ? $payload[ $key ] : $default_value;
}

/**
 * Read a non-negative integer field from a payload array.
 *
 * @param array<string, mixed> $payload Input payload.
 */
function require_non_negative_int_field( #[\SensitiveParameter] array $payload, string $key, string $context ): int {
	$value = $payload[ $key ] ?? null;
	if ( is_int( $value ) && $value >= 0 ) {
		return $value;
	}
	if ( is_string( $value ) && 1 === preg_match( '/\A\d+\z/', $value ) ) {
		$parsed = filter_var( $value, FILTER_VALIDATE_INT );
		if ( is_int( $parsed ) && $parsed >= 0 ) {
			return $parsed;
		}
	}
	throw new RuntimeException( $context . ': invalid non-negative integer field "' . $key . '".' );
}

/**
 * Read a list of non-empty strings from a payload array.
 *
 * @param array<string, mixed> $payload Input payload.
 * @return list<string>
 */
function read_string_list_field( #[\SensitiveParameter] array $payload, string $key ): array {
	$raw = $payload[ $key ] ?? null;
	if ( ! is_array( $raw ) ) {
		return array();
	}
	$values = array();
	foreach ( $raw as $item ) {
		if ( is_string( $item ) && '' !== $item ) {
			$values[] = $item;
		}
	}
	return $values;
}

/**
 * Verify disposable-site root paths and marker file before plugin fixture mutations.
 *
 * @return array{site_root: string, content_root: string, plugin_root: string}
 */
function verify_disposable_site_roots(): array {
	$abspath_raw  = rtrim( (string) ABSPATH, '/\\' );
	$site_root    = realpath( $abspath_raw );
	$content_raw  = rtrim( (string) WP_CONTENT_DIR, '/\\' );
	$content_root = realpath( $content_raw );
	$plugin_raw   = rtrim( (string) WP_PLUGIN_DIR, '/\\' );
	$plugin_root  = realpath( $plugin_raw );
	$marker       = false !== $site_root ? $site_root . DIRECTORY_SEPARATOR . '.ran-booster-disposable-test-site' : '';
	if ( false === $site_root || is_link( $abspath_raw )
		|| false === $content_root || is_link( $content_raw )
		|| $content_root !== $site_root . DIRECTORY_SEPARATOR . 'wp-content'
		|| false === $plugin_root || is_link( $plugin_raw )
		|| $plugin_root !== $content_root . DIRECTORY_SEPARATOR . 'plugins'
		|| '' === $marker || ! is_file( $marker ) || is_link( $marker ) || realpath( $marker ) !== $marker
		|| 'RAN Booster disposable test site' !== trim( read_stream_contents( $marker ) ) ) {
		throw new RuntimeException( 'Refusing to modify plugin fixtures outside a verified disposable site.' );
	}
	return array(
		'site_root'    => $site_root,
		'content_root' => $content_root,
		'plugin_root'  => $plugin_root,
	);
}

/**
 * Verify full owned-site custody invariants against E2E_CUSTODY_* env bindings.
 *
 * @return array{site_root: string, content_root: string, plugin_root: string, scratch_root: string}
 */
function verify_owned_site_custody(): array {
	$roots                = verify_disposable_site_roots();
	$expected_wp_raw      = (string) getenv( 'E2E_CUSTODY_WP_PATH' );
	$expected_scratch_raw = (string) getenv( 'E2E_CUSTODY_SCRATCH_DIR' );
	$expected_site_url    = rtrim( (string) getenv( 'E2E_CUSTODY_SITE_URL' ), '/' );
	$expected_home_url    = rtrim( (string) getenv( 'E2E_CUSTODY_HOME_URL' ), '/' );
	$expected_wp_path     = '' !== $expected_wp_raw ? realpath( $expected_wp_raw ) : false;
	$expected_scratch     = '' !== $expected_scratch_raw ? realpath( $expected_scratch_raw ) : false;
	if ( false === $expected_wp_path || false === $expected_scratch
		|| '' === $expected_site_url || '' === $expected_home_url
		|| $roots['site_root'] !== $expected_wp_path
		|| ! str_starts_with( $roots['site_root'], $expected_scratch . DIRECTORY_SEPARATOR )
		|| rtrim( (string) site_url(), '/' ) !== $expected_site_url
		|| rtrim( (string) home_url(), '/' ) !== $expected_home_url ) {
		throw new RuntimeException( 'Refusing destructive E2E mutation: WordPress runtime custody verification failed.' );
	}
	return array(
		'site_root'    => $roots['site_root'],
		'content_root' => $roots['content_root'],
		'plugin_root'  => $roots['plugin_root'],
		'scratch_root' => $expected_scratch,
	);
}

/**
 * Verify canonical wp-content/themes root inside a verified content root.
 */
function verify_theme_root( string $content_root ): string {
	$theme_raw  = rtrim( (string) get_theme_root(), '/\\' );
	$theme_root = realpath( $theme_raw );
	if ( false === $theme_root || is_link( $theme_raw )
		|| ! str_starts_with( $theme_root, $content_root . DIRECTORY_SEPARATOR )
		|| $theme_root !== $content_root . DIRECTORY_SEPARATOR . 'themes' ) {
		throw new RuntimeException( 'Refusing destructive theme E2E mutation: theme root custody verification failed.' );
	}
	return $theme_root;
}

/**
 * Return active theme stylesheet and template slugs that fixture mutations must never target.
 *
 * @return list<string>
 */
function active_theme_slugs(): array {
	return array( (string) get_stylesheet(), (string) get_template() );
}

/**
 * Validate a fixture slug against an explicit allowlist regex and forbidden-slug set.
 *
 * @param list<string> $forbidden_slugs Slugs that must never be mutated (e.g. active themes).
 */
function assert_slug_allowed( string $slug, string $slug_pattern, array $forbidden_slugs = array() ): void {
	if ( 1 !== preg_match( $slug_pattern, $slug ) ) {
		throw new RuntimeException( 'Refusing fixture mutation for disallowed slug: ' . $slug );
	}
	if ( in_array( $slug, $forbidden_slugs, true ) ) {
		throw new RuntimeException( 'Refusing fixture mutation targeting protected slug: ' . $slug );
	}
}

/**
 * Verify a fixture directory under a canonical root contains zero symlinks or escaped entries.
 *
 * @param list<string> $forbidden_slugs Slugs that must never be mutated (e.g. active themes).
 */
function assert_fixture_tree_safe( string $root, string $slug, string $slug_pattern, array $forbidden_slugs = array() ): ?string {
	assert_slug_allowed( $slug, $slug_pattern, $forbidden_slugs );
	$expected_dir = $root . DIRECTORY_SEPARATOR . $slug;
	if ( ! file_exists( $expected_dir ) && ! is_link( $expected_dir ) ) {
		return null;
	}
	if ( is_link( $expected_dir ) || ! is_dir( $expected_dir ) ) {
		throw new RuntimeException( 'Refusing to mutate symlinked or non-directory fixture path.' );
	}
	$real_dir = realpath( $expected_dir );
	if ( false === $real_dir || $real_dir !== $expected_dir || ! str_starts_with( $real_dir, $root . DIRECTORY_SEPARATOR ) ) {
		throw new RuntimeException( 'Fixture directory escaped verified canonical package root.' );
	}
	$check_it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $real_dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::SELF_FIRST
	);
	foreach ( $check_it as $entry ) {
		if ( ! $entry instanceof SplFileInfo ) {
			continue;
		}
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
}

/**
 * Assert that no pre-existing fixture directory or symlink exists for a slug.
 *
 * @param list<string> $forbidden_slugs Slugs that must never be targeted.
 */
function assert_fixture_absent( string $root, string $slug, string $slug_pattern, array $forbidden_slugs = array() ): void {
	assert_slug_allowed( $slug, $slug_pattern, $forbidden_slugs );
	$dir = $root . DIRECTORY_SEPARATOR . $slug;
	if ( file_exists( $dir ) || is_link( $dir ) ) {
		throw new RuntimeException( 'Refusing fixture setup: pre-existing path already exists on disk for slug: ' . $slug );
	}
}

/**
 * Recursively remove a verified, zero-symlink fixture directory under a canonical root.
 *
 * @param list<string> $forbidden_slugs Slugs that must never be mutated.
 */
function remove_verified_fixture_dir( string $root, string $slug, string $slug_pattern, array $forbidden_slugs = array() ): void {
	$real_dir = assert_fixture_tree_safe( $root, $slug, $slug_pattern, $forbidden_slugs );
	if ( null === $real_dir ) {
		return;
	}
	$it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $real_dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $it as $entry ) {
		if ( ! $entry instanceof SplFileInfo ) {
			continue;
		}
		$entry_path = $entry->getPathname();
		if ( $entry->isLink() || is_link( $entry_path ) ) {
			throw new RuntimeException( 'Refusing to unlink symlink inside fixture directory.' );
		}
		if ( $entry->isDir() ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove verified disposable fixture subdirectory.
			rmdir( $entry_path );
		} else {
			wp_delete_file( $entry_path );
		}
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove verified disposable fixture root directory.
	rmdir( $real_dir );
}

/**
 * Create a verified fixture directory, write its files, and optionally add `.git/HEAD`.
 *
 * @param array<string, string> $files           Relative filename => content map.
 * @param list<string>          $forbidden_slugs Slugs that must never be targeted.
 */
function write_verified_fixture_dir( string $root, string $slug, string $slug_pattern, array $files, string $git_head = '', array $forbidden_slugs = array() ): void {
	assert_fixture_tree_safe( $root, $slug, $slug_pattern, $forbidden_slugs );
	wp_mkdir_p( $root . DIRECTORY_SEPARATOR . $slug );
	$real_dir = assert_fixture_tree_safe( $root, $slug, $slug_pattern, $forbidden_slugs );
	if ( null === $real_dir ) {
		throw new RuntimeException( 'Failed to create verified fixture directory: ' . $slug );
	}
	foreach ( $files as $filename => $content ) {
		write_stream_contents( $real_dir . DIRECTORY_SEPARATOR . $filename, $content );
	}
	if ( '' !== $git_head ) {
		wp_mkdir_p( $real_dir . DIRECTORY_SEPARATOR . '.git' );
		write_stream_contents( $real_dir . DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR . 'HEAD', $git_head );
	}
}

/**
 * Return the global WordPress database adapter or throw fail-closed.
 */
function wpdb_instance(): wpdb {
	global $wpdb;
	if ( ! $wpdb instanceof wpdb ) {
		throw new RuntimeException( 'WordPress $wpdb global is unavailable.' );
	}
	return $wpdb;
}

/**
 * Throw fail-closed when a `$wpdb` operation fails or populates `$wpdb->last_error`.
 */
function wpdb_assert_result( wpdb $wpdb, mixed $result, int $min_value, string $context, string $verb ): int {
	if ( ! is_int( $result ) || $result < $min_value || '' !== $wpdb->last_error ) {
		$suffix = '' === $wpdb->last_error
			? '.'
			: ( '' === trim( $wpdb->last_error ) ? ': whitespace-only last_error.' : ': ' . $wpdb->last_error );
		throw new RuntimeException( $context . ': ' . $verb . ' failed' . $suffix );
	}
	return $result;
}

/**
 * Prepare a SQL statement strictly when `$args` is non-empty, or validate raw SQL.
 *
 * @param list<int|string> $args Bound SQL parameters.
 */
function wpdb_prepare_strict( string $query, array $args, string $context ): string {
	$wpdb = wpdb_instance();
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic placeholder list assembled from fixed allowlisted predicates.
	$sql = array() !== $args ? $wpdb->prepare( $query, $args ) : $query;
	if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
		throw new RuntimeException( $context . ': empty or invalid SQL statement.' );
	}
	return $sql;
}

/**
 * Execute a prepared SELECT query fail-closed and return associative rows.
 *
 * @param list<int|string> $args Bound SQL parameters.
 * @return list<array<string, mixed>>
 */
function wpdb_select_rows( string $query, array $args, string $context ): array {
	$wpdb             = wpdb_instance();
	$sql              = wpdb_prepare_strict( $query, $args, $context );
	$wpdb->last_error = '';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared fail-closed E2E readback query.
	$count = wpdb_assert_result( $wpdb, $wpdb->query( $sql ), 0, $context, 'query' );
	if ( ! is_array( $wpdb->last_result ) || ! array_is_list( $wpdb->last_result ) || count( $wpdb->last_result ) !== $count ) {
		throw new RuntimeException( $context . ': query returned inconsistent result set.' );
	}
	$rows = array();
	foreach ( $wpdb->last_result as $row ) {
		if ( is_object( $row ) ) {
			$rows[] = get_object_vars( $row );
		} elseif ( is_array( $row ) ) {
			$mapped = array();
			foreach ( $row as $col => $val ) {
				$mapped[ (string) $col ] = $val;
			}
			$rows[] = $mapped;
		} else {
			throw new RuntimeException( $context . ': unexpected row type in result set.' );
		}
	}
	return $rows;
}

/**
 * Execute a prepared write SQL statement fail-closed and return affected row count.
 *
 * @param list<int|string> $args Bound SQL parameters.
 */
function wpdb_exec_mutation( string $query, array $args, string $context ): int {
	$wpdb             = wpdb_instance();
	$sql              = wpdb_prepare_strict( $query, $args, $context );
	$wpdb->last_error = '';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared fail-closed E2E mutation.
	return wpdb_assert_result( $wpdb, $wpdb->query( $sql ), 0, $context, 'mutation' );
}

/**
 * Fail-closed probe checking whether a database table exists.
 */
function wpdb_table_exists( string $table, string $context ): bool {
	if ( '' === $table ) {
		throw new RuntimeException( $context . ': table name must be non-empty.' );
	}
	$like = wpdb_instance()->esc_like( $table );
	if ( '' === $like ) {
		throw new RuntimeException( $context . ': failed to escape table name for table probe query.' );
	}
	$rows = wpdb_select_rows( 'SHOW TABLES LIKE %s', array( $like ), $context );
	if ( array() === $rows ) {
		return false;
	}
	$values = 1 === count( $rows ) ? array_values( $rows[0] ) : array();
	if ( 1 !== count( $values ) || ! is_string( $values[0] ) || $values[0] !== $table ) {
		throw new RuntimeException( $context . ': table probe returned unexpected table name.' );
	}
	return true;
}

/**
 * Read COALESCE(MAX(id), 0) from a table fail-closed, returning 0 if the table does not exist.
 */
function wpdb_read_max_id( string $table, string $context ): int {
	if ( ! wpdb_table_exists( $table, $context ) ) {
		return 0;
	}
	$rows = wpdb_select_rows( "SELECT COALESCE(MAX(id), 0) AS max_id FROM {$table}", array(), $context );
	if ( 1 !== count( $rows ) || 1 !== count( $rows[0] ) || ! array_key_exists( 'max_id', $rows[0] ) ) {
		throw new RuntimeException( $context . ': max ID query did not return a single max_id cell.' );
	}
	return require_non_negative_int_field( $rows[0], 'max_id', $context );
}

/**
 * Delete rows via $wpdb->delete() fail-closed.
 *
 * @param array<string, int|string> $where Exact column/value match criteria.
 */
function wpdb_delete_rows( string $table, array $where, string $context ): int {
	$wpdb             = wpdb_instance();
	$wpdb->last_error = '';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- E2E fixture cleanup.
	return wpdb_assert_result( $wpdb, $wpdb->delete( $table, $where ), 0, $context, 'delete' );
}

/**
 * Insert a row via $wpdb->insert() fail-closed.
 *
 * @param array<string, mixed> $data Column/value map to insert.
 */
function wpdb_insert_row( string $table, array $data, string $context ): int {
	$wpdb             = wpdb_instance();
	$wpdb->last_error = '';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- E2E fixture seeding.
	return wpdb_assert_result( $wpdb, $wpdb->insert( $table, $data ), 1, $context, 'insert' );
}

/**
 * Update rows via $wpdb->update() fail-closed.
 *
 * @param array<string, mixed>      $data  Column/value map to update.
 * @param array<string, int|string> $where Exact column/value match criteria.
 */
function wpdb_update_rows( string $table, array $data, array $where, string $context ): int {
	$wpdb             = wpdb_instance();
	$wpdb->last_error = '';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- E2E fixture update.
	return wpdb_assert_result( $wpdb, $wpdb->update( $table, $data, $where ), 0, $context, 'update' );
}

/**
 * Build a minimal WordPress plugin PHP file from a fixture spec or return its raw override.
 *
 * @param array<string, mixed> $spec Fixture descriptor.
 */
function build_plugin_php( array $spec ): string {
	$raw_content = optional_string_field( $spec, 'content' );
	if ( '' !== $raw_content ) {
		return $raw_content;
	}
	$name       = require_string_field( $spec, 'name', 'build_plugin_php' );
	$version    = optional_string_field( $spec, 'version', '1.0.0' );
	$repo       = optional_string_field( $spec, 'repo' );
	$update_uri = optional_string_field( $spec, 'updateUri', '' !== $repo ? 'https://github.com/' . $repo : '' );
	$lines      = array( chr( 60 ) . '?php', '/*', 'Plugin Name: ' . $name, 'Version: ' . $version );
	if ( empty( $spec['minimalHeaders'] ) ) {
		$lines[] = 'Requires at least: 7.0';
		$lines[] = 'Requires PHP: 8.3';
		if ( '' !== $update_uri ) {
			$lines[] = 'Update URI: ' . $update_uri;
		}
		$lines[] = 'Description: ' . optional_string_field( $spec, 'description', 'Seeded E2E fixture' );
	}
	return implode( "\n", array_merge( $lines, array( '*/', '' ) ) );
}

/**
 * Build a WordPress theme style.css header from a fixture spec or return its raw override.
 *
 * @param array<string, mixed> $spec Fixture descriptor.
 */
function build_theme_style_css( array $spec ): string {
	$raw_css = optional_string_field( $spec, 'styleCss' );
	if ( '' !== $raw_css ) {
		return $raw_css;
	}
	$name       = require_string_field( $spec, 'name', 'build_theme_style_css' );
	$version    = optional_string_field( $spec, 'version', '1.0.0' );
	$update_uri = optional_string_field( $spec, 'updateUri' );
	$lines      = array( '/*', 'Theme Name: ' . $name, 'Version: ' . $version, 'Requires at least: 7.0', 'Requires PHP: 8.3' );
	if ( '' !== $update_uri ) {
		$lines[] = 'Update URI: ' . $update_uri;
	}
	$lines[] = 'Description: ' . optional_string_field( $spec, 'description', 'Seeded E2E theme fixture' );
	return implode( "\n", array_merge( $lines, array( '*/', '' ) ) );
}

/**
 * Write a deterministic ZIP archive at a verified non-symlink path.
 *
 * @param array<string, string> $entries Archive entry path => file contents map.
 */
function write_zip_files( string $zip_path, array $entries ): void {
	if ( '' === $zip_path || is_link( $zip_path ) ) {
		throw new RuntimeException( 'Refusing to write empty or symlinked fixture ZIP path.' );
	}
	if ( file_exists( $zip_path ) ) {
		wp_delete_file( $zip_path );
	}
	$zip = new ZipArchive();
	if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		throw new RuntimeException( 'Failed to create E2E fixture ZIP.' );
	}
	foreach ( $entries as $entry_path => $content ) {
		$zip->addFromString( $entry_path, $content );
	}
	$zip->close();
}

/**
 * Construct a SecretsFile instance wired through the shared shipped-provider secret policy catalog.
 */
function build_shipped_secrets_file(): \RAN\Secrets\SecretsFile {
	require_once dirname( __DIR__, 2 ) . '/RepositoryProvider/Support/ShippedSecretPolicyCatalog.php';
	return new \RAN\Secrets\SecretsFile(
		provider_policies: \RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog::create(),
		availability: new \RAN\Secrets\SecretsRuntimeAvailability()
	);
}

/**
 * Build a managed package DB row array from a fixture spec, computing adoption_token and optional release config.
 *
 * @param array<string, mixed> $row_spec Managed package specification.
 * @return array<string, mixed>
 */
function build_managed_package_row( string $package_id, int $package_type, array $row_spec ): array {
	$provider = optional_string_field( $row_spec, 'provider', 'gh' );
	$repo     = require_string_field( $row_spec, 'repository', 'build_managed_package_row' );
	$repo_id  = require_string_field( $row_spec, 'providerRepositoryId', 'build_managed_package_row' );
	$row      = array(
		'package'                => $package_id,
		'repository'             => $repo,
		'branch'                 => optional_string_field( $row_spec, 'branch', 'main' ),
		'package_type'           => $package_type,
		'deployment_policy'      => optional_string_field( $row_spec, 'deploymentPolicy', 'manual' ),
		'source'                 => optional_string_field( $row_spec, 'source', 'branch' ),
		'source_revision'        => isset( $row_spec['sourceRevision'] ) && is_int( $row_spec['sourceRevision'] ) ? $row_spec['sourceRevision'] : 1,
		'provider'               => $provider,
		'provider_repository_id' => $repo_id,
		'adoption_token'         => \RAN\AdoptionIdentity::create( $provider, $repo_id ),
		'private'                => ! empty( $row_spec['private'] ) ? 1 : 0,
	);
	if ( is_string( $row_spec['subdirectory'] ?? null ) ) {
		$row['subdirectory'] = $row_spec['subdirectory'];
	}
	if ( is_string( $row_spec['credentialId'] ?? null ) ) {
		$row['credential_id'] = $row_spec['credentialId'];
	}
	$release_channel = optional_string_field( $row_spec, 'releaseChannel' );
	if ( '' !== $release_channel ) {
		$slug                         = optional_string_field( $row_spec, 'releaseSlug', explode( '/', $package_id, 2 )[0] );
		$row['release_configuration'] = ( new \RAN\WordPress\ManagedReleaseConfiguration( $slug, $slug . '.php', $release_channel ) )->to_json();
	}
	return $row;
}

/**
 * Delete Activity rows matching any of the given subject identities (used by disposable J03 cleanup).
 *
 * @param list<string> $subjects Exact subject_identity values to delete.
 */
function delete_activity_by_subjects( array $subjects ): void {
	if ( array() === $subjects ) {
		return;
	}
	$activity_table = wpdb_instance()->prefix . \RAN\Activity\ActivityStore::TABLE_SUFFIX;
	if ( ! wpdb_table_exists( $activity_table, 'delete_activity_by_subjects' ) ) {
		return;
	}
	$placeholders = implode( ', ', array_fill( 0, count( $subjects ), '%s' ) );
	wpdb_exec_mutation( "DELETE FROM {$activity_table} WHERE subject_identity IN ({$placeholders})", $subjects, 'delete_activity_by_subjects' );
}

/**
 * Restore option snapshots encoded either as plain value or base64 PHP-serialized payloads.
 *
 * @param array<int, mixed> $entries Option restore entries.
 */
function restore_option_entries( array $entries ): void {
	foreach ( $entries as $entry ) {
		if ( ! is_array( $entry ) ) {
			continue;
		}
		$name = require_string_field( $entry, 'name', 'restore_option_entries' );
		if ( empty( $entry['exists'] ) ) {
			delete_option( $name );
			continue;
		}
		if ( is_string( $entry['serializedBase64'] ?? null ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Lossless E2E option snapshot decoding.
			$raw = base64_decode( $entry['serializedBase64'], true );
			if ( false === $raw ) {
				throw new RuntimeException( 'Failed to decode snapshotted option payload: ' . $name );
			}
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Lossless E2E option snapshot restoration with allowed_classes disabled.
			$value = unserialize( $raw, array( 'allowed_classes' => false ) );
			if ( false === $value && 'b:0;' !== $raw ) {
				throw new RuntimeException( 'Failed to unserialize snapshotted option payload: ' . $name );
			}
			update_option( $name, $value, false );
			continue;
		}
		update_option( $name, $entry['value'] ?? null, false );
	}
}

/**
 * Delete scoped deployment attempts created after `$min_attempt_id` and return any verified leftovers.
 *
 * @param list<string> $slugs Optional package slug filter.
 * @return list<array<string, mixed>>
 */
function cleanup_deployment_attempts( int $min_attempt_id, string $provider, string $package_type, array $slugs ): array {
	$attempts_table = wpdb_instance()->prefix . 'ran_booster_deployment_attempts';
	if ( ! wpdb_table_exists( $attempts_table, 'cleanup_deployment_attempts probe' ) ) {
		return array();
	}
	if ( array() === $slugs ) {
		wpdb_exec_mutation( "DELETE FROM {$attempts_table} WHERE id > %d", array( $min_attempt_id ), 'cleanup_deployment_attempts all' );
		return array();
	}
	$placeholders = implode( ', ', array_fill( 0, count( $slugs ), '%s' ) );
	if ( '' === $package_type ) {
		wpdb_exec_mutation(
			"DELETE FROM {$attempts_table} WHERE id > %d AND package_slug IN ({$placeholders})",
			array_merge( array( $min_attempt_id ), $slugs ),
			'cleanup_deployment_attempts by slug'
		);
		return array();
	}
	$args = array_merge( array( $min_attempt_id, $provider, $package_type ), $slugs );
	wpdb_exec_mutation( "DELETE FROM {$attempts_table} WHERE id > %d AND provider = %s AND package_type = %s AND package_slug IN ({$placeholders})", $args, 'cleanup_deployment_attempts typed' );
	return wpdb_select_rows(
		"SELECT id, provider, package_type, package_slug FROM {$attempts_table} WHERE id > %d AND provider = %s AND package_type = %s AND package_slug IN ({$placeholders}) ORDER BY id ASC",
		$args,
		'cleanup_deployment_attempts verify'
	);
}

/**
 * Seed plugin files, managed package rows, ZIPs, optional blueprint ZIP, and options under a verified plugin root.
 *
 * @param array<string, mixed> $payload Seeding specification.
 */
function seed_plugins_under_root( string $plugin_root, array $payload ): void {
	$table        = ran_booster_table_name();
	$slug_pattern = require_string_field( $payload, 'slugPattern', 'seed_plugins_under_root' );

	$precondition = $payload['requireNoOtherPackages'] ?? null;
	if ( is_array( $precondition ) ) {
		$exclude_pkg = optional_string_field( $precondition, 'excludePackage' );
		$forbid_slug = optional_string_field( $precondition, 'forbidFixtureDirSlug' );
		if ( ! empty( $precondition['forbidAnyPackage'] ) ) {
			$total_rows = wpdb_select_rows( "SELECT COUNT(*) AS cnt FROM {$table}", array(), 'seed_plugins precondition total' );
			$dir_exists = '' !== $forbid_slug && ( file_exists( $plugin_root . DIRECTORY_SEPARATOR . $forbid_slug ) || is_link( $plugin_root . DIRECTORY_SEPARATOR . $forbid_slug ) );
			if ( (int) ( $total_rows[0]['cnt'] ?? 0 ) > 0 || $dir_exists ) {
				throw new RuntimeException( 'Refusing setup on attached site: pre-existing managed packages or fixture plugin directory detected.' );
			}
		} elseif ( '' !== $exclude_pkg ) {
			$other_rows = wpdb_select_rows( "SELECT COUNT(*) AS cnt FROM {$table} WHERE package <> %s", array( $exclude_pkg ), 'seed_plugins precondition other' );
			if ( (int) ( $other_rows[0]['cnt'] ?? 0 ) > 0 ) {
				throw new RuntimeException( 'Refusing setup: pre-existing managed packages detected outside fixture.' );
			}
		}
	}

	delete_activity_by_subjects( read_string_list_field( $payload, 'cleanActivitySubjects' ) );

	foreach ( read_string_list_field( $payload, 'removeOnlySlugs' ) as $slug ) {
		assert_fixture_tree_safe( $plugin_root, $slug, $slug_pattern );
		wpdb_delete_rows( $table, array( 'package' => $slug . '/' . $slug . '.php' ), 'seed_plugins remove row' );
		remove_verified_fixture_dir( $plugin_root, $slug, $slug_pattern );
	}

	foreach ( is_array( $payload['plugins'] ?? null ) ? $payload['plugins'] : array() as $plugin ) {
		if ( ! is_array( $plugin ) ) {
			continue;
		}
		$slug        = require_string_field( $plugin, 'slug', 'seed_plugins plugin' );
		$plugin_file = $slug . '/' . $slug . '.php';
		remove_verified_fixture_dir( $plugin_root, $slug, $slug_pattern );
		write_verified_fixture_dir( $plugin_root, $slug, $slug_pattern, array( $slug . '.php' => build_plugin_php( $plugin ) ), optional_string_field( $plugin, 'gitHead' ) );
		wpdb_delete_rows( $table, array( 'package' => $plugin_file ), 'seed_plugins clear row' );
		foreach ( read_string_list_field( $plugin, 'deleteTransients' ) as $transient ) {
			delete_transient( $transient );
		}
		if ( is_array( $plugin['managedRow'] ?? null ) ) {
			wpdb_insert_row( $table, build_managed_package_row( $plugin_file, 1, $plugin['managedRow'] ), 'seed_plugins insert row' );
		}
	}

	foreach ( is_array( $payload['zips'] ?? null ) ? $payload['zips'] : array() as $zip_spec ) {
		if ( is_array( $zip_spec ) ) {
			write_zip_files(
				require_string_field( $zip_spec, 'path', 'seed_plugins zip' ),
				array( require_string_field( $zip_spec, 'entryPath', 'seed_plugins zip' ) => build_plugin_php( $zip_spec ) )
			);
		}
	}

	$blueprint = $payload['blueprintZip'] ?? null;
	if ( is_array( $blueprint ) ) {
		$bp_pkgs = array();
		foreach ( is_array( $blueprint['packages'] ?? null ) ? $blueprint['packages'] : array() as $pkg ) {
			if ( is_array( $pkg ) ) {
				$bp_pkgs[] = new \RAN\Portability\BlueprintPackage(
					require_string_field( $pkg, 'type', 'blueprintZip' ),
					require_string_field( $pkg, 'identifier', 'blueprintZip' ),
					require_string_field( $pkg, 'name', 'blueprintZip' ),
					require_string_field( $pkg, 'provider', 'blueprintZip' ),
					require_string_field( $pkg, 'providerRepositoryId', 'blueprintZip' ),
					require_string_field( $pkg, 'repository', 'blueprintZip' ),
					optional_string_field( $pkg, 'branch', 'main' ),
					is_string( $pkg['subdirectory'] ?? null ) ? $pkg['subdirectory'] : null
				);
			}
		}
		( new \RAN\Portability\BlueprintArchive() )->write_to(
			require_string_field( $blueprint, 'path', 'blueprintZip' ),
			new \RAN\Portability\PackageBlueprint( $bp_pkgs ),
			null
		);
	}

	foreach ( read_string_list_field( $payload, 'deleteOptions' ) as $opt_name ) {
		delete_option( $opt_name );
	}
	foreach ( is_array( $payload['setOptions'] ?? null ) ? $payload['setOptions'] : array() as $opt_name => $opt_val ) {
		if ( is_string( $opt_name ) && '' !== $opt_name ) {
			update_option( $opt_name, $opt_val, false );
		}
	}
	wp_clean_plugins_cache( true );
}

/**
 * Assert no theme fixture directories or managed theme rows collide with the given slugs.
 *
 * @param list<string> $slugs Theme slugs to check.
 */
function assert_no_theme_collisions_under_root( string $theme_root, string $slug_pattern, array $slugs ): void {
	$table     = ran_booster_table_name();
	$forbidden = active_theme_slugs();
	foreach ( $slugs as $slug ) {
		assert_fixture_absent( $theme_root, $slug, $slug_pattern, $forbidden );
		$existing = wpdb_select_rows( "SELECT id, provider, package FROM {$table} WHERE package_type = 2 AND package = %s", array( $slug ), 'assert_no_theme_collisions' );
		if ( array() !== $existing ) {
			throw new RuntimeException( 'Refusing theme setup: pre-existing managed theme row found for slug: ' . $slug );
		}
	}
}

/**
 * Action: read COALESCE(MAX(id), 0) for packages, deployment_attempts, or activity table.
 *
 * @param array<string, mixed> $payload Action payload.
 * @return array{maxId: int}
 */
function action_read_max_id( array $payload ): array {
	$wpdb       = wpdb_instance();
	$table_kind = require_string_field( $payload, 'table', 'read_max_id' );
	$table      = match ( $table_kind ) {
		'packages'            => ran_booster_table_name(),
		'deployment_attempts' => $wpdb->prefix . 'ran_booster_deployment_attempts',
		'activity'            => $wpdb->prefix . \RAN\Activity\ActivityStore::TABLE_SUFFIX,
		default               => throw new RuntimeException( 'Unsupported max-ID table kind: ' . $table_kind ),
	};
	return array( 'maxId' => wpdb_read_max_id( $table, 'read_max_id:' . $table_kind ) );
}

/**
 * Action: clean up plugin fixtures on a verified disposable site.
 *
 * @param array<string, mixed> $payload Action payload.
 * @return array{ok: true}
 */
function action_cleanup_disposable_plugins( array $payload ): array {
	$roots        = verify_disposable_site_roots();
	$table        = ran_booster_table_name();
	$slug_pattern = require_string_field( $payload, 'slugPattern', 'cleanup_disposable_plugins' );
	$slugs        = read_string_list_field( $payload, 'slugs' );
	foreach ( $slugs as $slug ) {
		assert_fixture_tree_safe( $roots['plugin_root'], $slug, $slug_pattern );
	}
	foreach ( $slugs as $slug ) {
		wpdb_delete_rows( $table, array( 'package' => $slug . '/' . $slug . '.php' ), 'cleanup_disposable_plugins delete row' );
		remove_verified_fixture_dir( $roots['plugin_root'], $slug, $slug_pattern );
	}
	delete_activity_by_subjects( read_string_list_field( $payload, 'cleanActivitySubjects' ) );
	foreach ( read_string_list_field( $payload, 'deleteOptions' ) as $opt_name ) {
		delete_option( $opt_name );
	}
	if ( is_array( $payload['restoreOptions'] ?? null ) ) {
		restore_option_entries( $payload['restoreOptions'] );
	}
	wp_clean_plugins_cache( true );
	return array( 'ok' => true );
}

/**
 * Action: clean up plugin fixtures, deployment attempts, and optional webhook deliveries under owned-site custody.
 *
 * @param array<string, mixed> $payload Action payload.
 * @return array{remainingPackages: list<array<string, mixed>>, remainingAttempts: list<array<string, mixed>>}
 */
function action_cleanup_owned_plugins( array $payload ): array {
	$roots              = verify_owned_site_custody();
	$table              = ran_booster_table_name();
	$slug_pattern       = require_string_field( $payload, 'slugPattern', 'cleanup_owned_plugins' );
	$slugs              = read_string_list_field( $payload, 'slugs' );
	$provider           = optional_string_field( $payload, 'provider', 'gh' );
	$remaining_packages = array();
	$has_min_pkg_id     = array_key_exists( 'minPackageId', $payload ) && null !== $payload['minPackageId'];
	$min_pkg_id         = $has_min_pkg_id ? require_non_negative_int_field( $payload, 'minPackageId', 'cleanup_owned_plugins' ) : 0;

	foreach ( $slugs as $slug ) {
		assert_fixture_tree_safe( $roots['plugin_root'], $slug, $slug_pattern );
	}
	foreach ( read_string_list_field( $payload, 'attemptSlugs' ) as $attempt_slug ) {
		assert_slug_allowed( $attempt_slug, $slug_pattern );
	}

	foreach ( $slugs as $slug ) {
		$pkg_file = $slug . '/' . $slug . '.php';
		if ( $has_min_pkg_id ) {
			wpdb_exec_mutation( "DELETE FROM {$table} WHERE id > %d AND provider = %s AND package_type = 1 AND package = %s", array( $min_pkg_id, $provider, $pkg_file ), 'cleanup_owned_plugins delete bounded row' );
			array_push( $remaining_packages, ...wpdb_select_rows( "SELECT id, package FROM {$table} WHERE id > %d AND provider = %s AND package = %s ORDER BY id ASC", array( $min_pkg_id, $provider, $pkg_file ), 'cleanup_owned_plugins verify rows' ) );
		} else {
			wpdb_delete_rows( $table, array( 'package' => $pkg_file ), 'cleanup_owned_plugins delete row' );
		}
		remove_verified_fixture_dir( $roots['plugin_root'], $slug, $slug_pattern );
	}

	$remaining_attempts = array_key_exists( 'minAttemptId', $payload ) && null !== $payload['minAttemptId']
		? cleanup_deployment_attempts(
			require_non_negative_int_field( $payload, 'minAttemptId', 'cleanup_owned_plugins' ),
			$provider,
			optional_string_field( $payload, 'attemptPackageType' ),
			read_string_list_field( $payload, 'attemptSlugs' )
		)
		: array();

	$delivery_prefix = optional_string_field( $payload, 'webhookDeliveryPrefix' );
	if ( '' !== $delivery_prefix ) {
		$deliveries_table = wpdb_instance()->prefix . 'ran_booster_webhook_deliveries';
		if ( wpdb_table_exists( $deliveries_table, 'cleanup_owned_plugins deliveries probe' ) ) {
			wpdb_exec_mutation( "DELETE FROM {$deliveries_table} WHERE delivery_id LIKE %s", array( $delivery_prefix ), 'cleanup_owned_plugins delete deliveries' );
		}
	}
	if ( ! empty( $payload['clearWakeupCron'] ) ) {
		wp_clear_scheduled_hook( \RAN\Deployment\WordPressWorkerWakeup::HOOK, array() );
	}
	wp_clean_plugins_cache( true );
	return array(
		'remainingPackages' => $remaining_packages,
		'remainingAttempts' => $remaining_attempts,
	);
}

/**
 * Action: seed theme directories, managed theme rows, and theme ZIPs under owned-site custody.
 *
 * @param array<string, mixed> $payload Action payload.
 * @return array{ok: true}
 */
function action_seed_owned_themes( array $payload ): array {
	$roots        = verify_owned_site_custody();
	$theme_root   = verify_theme_root( $roots['content_root'] );
	$table        = ran_booster_table_name();
	$slug_pattern = require_string_field( $payload, 'slugPattern', 'seed_owned_themes' );
	$forbidden    = active_theme_slugs();

	assert_no_theme_collisions_under_root( $theme_root, $slug_pattern, read_string_list_field( $payload, 'collisionSlugs' ) );

	foreach ( is_array( $payload['themes'] ?? null ) ? $payload['themes'] : array() as $theme ) {
		if ( ! is_array( $theme ) ) {
			continue;
		}
		$slug = require_string_field( $theme, 'slug', 'seed_owned_themes theme' );
		assert_fixture_absent( $theme_root, $slug, $slug_pattern, $forbidden );
		write_verified_fixture_dir(
			$theme_root,
			$slug,
			$slug_pattern,
			array(
				'style.css' => build_theme_style_css( $theme ),
				'index.php' => chr( 60 ) . "?php\n",
			),
			optional_string_field( $theme, 'gitHead' ),
			$forbidden
		);
		if ( is_array( $theme['managedRow'] ?? null ) ) {
			wpdb_insert_row( $table, build_managed_package_row( $slug, 2, $theme['managedRow'] ), 'seed_owned_themes insert row' );
		}
	}

	foreach ( is_array( $payload['zips'] ?? null ) ? $payload['zips'] : array() as $zip_spec ) {
		if ( is_array( $zip_spec ) ) {
			$root_dir = require_string_field( $zip_spec, 'rootDir', 'seed_owned_themes zip' );
			write_zip_files(
				require_string_field( $zip_spec, 'path', 'seed_owned_themes zip' ),
				array(
					$root_dir . '/style.css' => build_theme_style_css( $zip_spec ),
					$root_dir . '/index.php' => chr( 60 ) . "?php\n",
				)
			);
		}
	}

	foreach ( read_string_list_field( $payload, 'deleteTransients' ) as $transient ) {
		delete_transient( $transient );
	}
	wp_clean_themes_cache( true );
	return array( 'ok' => true );
}

/**
 * Action: clean up owned theme rows, directories, deployment attempts, and transients fail-closed.
 *
 * @param array<string, mixed> $payload Action payload.
 * @return array{remainingPackages: list<array<string, mixed>>, remainingAttempts: list<array<string, mixed>>}
 */
function action_cleanup_owned_themes( array $payload ): array {
	$roots              = verify_owned_site_custody();
	$theme_root         = verify_theme_root( $roots['content_root'] );
	$table              = ran_booster_table_name();
	$slug_pattern       = require_string_field( $payload, 'slugPattern', 'cleanup_owned_themes' );
	$slugs              = read_string_list_field( $payload, 'slugs' );
	$provider           = optional_string_field( $payload, 'provider', 'gh' );
	$min_pkg_id         = require_non_negative_int_field( $payload, 'minPackageId', 'cleanup_owned_themes' );
	$min_attempt_id     = require_non_negative_int_field( $payload, 'minAttemptId', 'cleanup_owned_themes' );
	$forbidden          = active_theme_slugs();
	$remaining_packages = array();
	$remaining_attempts = array();

	if ( array() !== $slugs ) {
		foreach ( $slugs as $slug ) {
			assert_fixture_tree_safe( $theme_root, $slug, $slug_pattern, $forbidden );
		}
		$placeholders = implode( ', ', array_fill( 0, count( $slugs ), '%s' ) );
		$pkg_args     = array_merge( array( $min_pkg_id, $provider ), $slugs );
		wpdb_exec_mutation( "DELETE FROM {$table} WHERE id > %d AND provider = %s AND package_type = 2 AND package IN ({$placeholders})", $pkg_args, 'cleanup_owned_themes delete rows' );
		$remaining_packages = wpdb_select_rows( "SELECT id, provider, package_type, package FROM {$table} WHERE id > %d AND provider = %s AND package_type = 2 AND package IN ({$placeholders}) ORDER BY id ASC", $pkg_args, 'cleanup_owned_themes verify rows' );
		foreach ( $slugs as $slug ) {
			remove_verified_fixture_dir( $theme_root, $slug, $slug_pattern, $forbidden );
		}
		$remaining_attempts = cleanup_deployment_attempts( $min_attempt_id, $provider, 'theme', $slugs );
	}

	foreach ( read_string_list_field( $payload, 'deleteTransients' ) as $transient ) {
		delete_transient( $transient );
	}
	wp_clean_themes_cache( true );
	return array(
		'remainingPackages' => $remaining_packages,
		'remainingAttempts' => $remaining_attempts,
	);
}

/**
 * Build a parameterized WHERE clause for a single Activity cleanup/verification rule.
 *
 * @param array<string, mixed> $rule Activity predicate rule.
 * @return array{sql: string, args: list<int|string>}
 */
function build_activity_rule_where( int $min_id, array $rule ): array {
	$clauses     = array( 'id > %d' );
	$args        = array( $min_id );
	$scalar_cols = array(
		'provider'    => 'provider',
		'subjectType' => 'subject_type',
	);
	foreach ( $scalar_cols as $key => $col ) {
		$val = optional_string_field( $rule, $key );
		if ( '' !== $val ) {
			$clauses[] = "{$col} = %s";
			$args[]    = $val;
		}
	}
	$list_cols = array(
		'operations' => 'operation',
		'subjects'   => 'subject_identity',
		'contexts'   => 'context',
	);
	foreach ( $list_cols as $key => $col ) {
		$list = read_string_list_field( $rule, $key );
		if ( array() !== $list ) {
			$placeholders = implode( ', ', array_fill( 0, count( $list ), '%s' ) );
			$clauses[]    = "{$col} IN ({$placeholders})";
			$args         = array_merge( $args, $list );
		}
	}
	if ( 1 === count( $clauses ) ) {
		throw new RuntimeException( 'Refusing unscoped Activity cleanup rule with zero filter predicates.' );
	}
	return array(
		'sql'  => implode( ' AND ', $clauses ),
		'args' => $args,
	);
}

/**
 * Action: delete and fail-closed verify scoped Activity rows created after minActivityId under owned custody.
 *
 * @param array<string, mixed> $payload Action payload.
 * @return list<array<string, mixed>>
 */
function action_cleanup_owned_activity( array $payload ): array {
	verify_owned_site_custody();
	$activity_table = wpdb_instance()->prefix . \RAN\Activity\ActivityStore::TABLE_SUFFIX;
	if ( ! wpdb_table_exists( $activity_table, 'cleanup_owned_activity probe' ) ) {
		return array();
	}

	$min_id        = require_non_negative_int_field( $payload, 'minActivityId', 'cleanup_owned_activity' );
	$rules         = array_values( array_filter( is_array( $payload['rules'] ?? null ) ? $payload['rules'] : array(), 'is_array' ) );
	$cred_contexts = read_string_list_field( $payload, 'credentialContexts' );
	$cred_label    = optional_string_field( $payload, 'credentialLabel' );
	if ( '' !== $cred_label ) {
		$gh_code  = \RAN\RepositoryProvider\ProviderCode::parse( 'gh' );
		$evidence = new \RAN\Deployment\RepositoryBranchCheckEvidenceStore();
		foreach ( build_shipped_secrets_file()->credential_profiles( $gh_code ) as $profile_id => $profile ) {
			if ( is_array( $profile ) && (string) ( $profile['label'] ?? '' ) === $cred_label ) {
				$cred_contexts[] = $evidence->credential_context( 'gh', (string) $profile_id );
			}
		}
	}
	$cred_contexts = array_values( array_unique( $cred_contexts ) );
	if ( array() !== $cred_contexts ) {
		$rules[] = array(
			'operations' => array( 'credential.validate' ),
			'subjects'   => array( 'gh' ),
			'contexts'   => $cred_contexts,
		);
	}

	foreach ( $rules as $rule ) {
		$where = build_activity_rule_where( $min_id, $rule );
		wpdb_exec_mutation( "DELETE FROM {$activity_table} WHERE {$where['sql']}", $where['args'], 'cleanup_owned_activity delete' );
	}

	$exact_ids = array_values(
		array_unique(
			array_filter(
				is_array( $payload['exactCredentialActivityIds'] ?? null ) ? $payload['exactCredentialActivityIds'] : array(),
				static fn ( mixed $id ): bool => is_int( $id ) && $id > $min_id
			)
		)
	);
	$exact_sql = "id = %d AND id > %d AND subject_identity = 'gh' AND operation = 'credential.validate'";
	foreach ( $exact_ids as $owned_id ) {
		wpdb_exec_mutation( "DELETE FROM {$activity_table} WHERE {$exact_sql}", array( $owned_id, $min_id ), 'cleanup_owned_activity delete exact id' );
	}

	if ( ! empty( $payload['verifyAllAfterMinId'] ) ) {
		return wpdb_select_rows( "SELECT id, operation, subject_identity FROM {$activity_table} WHERE id > %d ORDER BY id ASC", array( $min_id ), 'cleanup_owned_activity verify all' );
	}

	$verify_rules = is_array( $payload['verifyRules'] ?? null ) ? array_values( array_filter( $payload['verifyRules'], 'is_array' ) ) : $rules;
	$leftover     = array();
	foreach ( $verify_rules as $rule ) {
		$where = build_activity_rule_where( $min_id, $rule );
		array_push( $leftover, ...wpdb_select_rows( "SELECT id, operation, provider, subject_type, subject_identity FROM {$activity_table} WHERE {$where['sql']} ORDER BY id ASC", $where['args'], 'cleanup_owned_activity verify rule' ) );
	}
	foreach ( $exact_ids as $owned_id ) {
		array_push( $leftover, ...wpdb_select_rows( "SELECT id, operation, subject_identity FROM {$activity_table} WHERE {$exact_sql} ORDER BY id ASC", array( $owned_id, $min_id ), 'cleanup_owned_activity verify exact id' ) );
	}
	return $leftover;
}

/**
 * Action: read durable managed-package row, plugin headers/files, and optional latest Activity row.
 *
 * @param array<string, mixed> $payload Action payload.
 * @return array<string, mixed>
 */
function action_read_plugin_state( array $payload ): array {
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$table = ran_booster_table_name();
	$slug  = require_string_field( $payload, 'slug', 'read_plugin_state' );
	$file  = $slug . '/' . $slug . '.php';
	$rows  = wpdb_select_rows(
		"SELECT id, package, repository, branch, subdirectory, source, source_revision, provider, deployment_policy, private, credential_id FROM {$table} WHERE package = %s",
		array( $file ),
		'read_plugin_state select'
	);

	$dir      = rtrim( (string) WP_PLUGIN_DIR, '/\\' ) . DIRECTORY_SEPARATOR . $slug;
	$php_file = $dir . DIRECTORY_SEPARATOR . $slug . '.php';
	$git_head = $dir . DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR . 'HEAD';

	wp_clean_plugins_cache( true );
	$plugins = get_plugins();
	$headers = is_file( $php_file ) && ! is_link( $php_file )
		? get_file_data(
			$php_file,
			array(
				'Name'    => 'Plugin Name',
				'Version' => 'Version',
			),
			'plugin'
		)
		: array();
	$version = $plugins[ $file ]['Version'] ?? ( isset( $headers['Version'] ) && '' !== $headers['Version'] ? $headers['Version'] : null );
	$name    = $plugins[ $file ]['Name'] ?? ( isset( $headers['Name'] ) && '' !== $headers['Name'] ? $headers['Name'] : null );

	$activity_row = null;
	$act_query    = $payload['activityQuery'] ?? null;
	if ( is_array( $act_query ) ) {
		$activity_table = wpdb_instance()->prefix . \RAN\Activity\ActivityStore::TABLE_SUFFIX;
		if ( wpdb_table_exists( $activity_table, 'read_plugin_state activity probe' ) ) {
			$min_id       = require_non_negative_int_field( $act_query, 'minActivityId', 'read_plugin_state activity' );
			$op           = require_string_field( $act_query, 'operation', 'read_plugin_state activity' );
			$subjects     = read_string_list_field( $act_query, 'subjects' );
			$subjects     = array() !== $subjects ? $subjects : array( $file );
			$placeholders = implode( ', ', array_fill( 0, count( $subjects ), '%s' ) );
			$act_rows     = wpdb_select_rows(
				"SELECT id, operation, status, subject_identity FROM {$activity_table} WHERE id > %d AND subject_identity IN ({$placeholders}) AND operation = %s ORDER BY id DESC LIMIT 1",
				array_merge( array( $min_id ), $subjects, array( $op ) ),
				'read_plugin_state activity select'
			);
			$activity_row = $act_rows[0] ?? null;
		}
	}

	return array(
		'managedRow'        => $rows[0] ?? null,
		'dirExists'         => is_dir( $dir ),
		'gitDirExists'      => is_dir( $dir . DIRECTORY_SEPARATOR . '.git' ),
		'pluginFileContent' => is_file( $php_file ) && ! is_link( $php_file ) ? read_stream_contents( $php_file ) : null,
		'gitHeadContent'    => is_file( $git_head ) && ! is_link( $git_head ) ? read_stream_contents( $git_head ) : null,
		'version'           => is_string( $version ) && '' !== $version ? $version : null,
		'name'              => is_string( $name ) && '' !== $name ? $name : null,
		'activity'          => $activity_row,
	);
}

/**
 * Action: read durable managed-theme row, disk headers/content, WP theme state, and ThemeRepository hydration.
 *
 * @param array<string, mixed> $payload Action payload.
 * @return array<string, mixed>
 */
function action_read_theme_state( array $payload ): array {
	$table = ran_booster_table_name();
	$slug  = require_string_field( $payload, 'slug', 'read_theme_state' );
	$rows  = wpdb_select_rows(
		"SELECT id, package, repository, branch, package_type, source, source_revision, provider, deployment_policy FROM {$table} WHERE package_type = 2 AND package = %s",
		array( $slug ),
		'read_theme_state select'
	);

	wp_clean_themes_cache( true );
	$dir        = rtrim( (string) get_theme_root(), '/\\' ) . DIRECTORY_SEPARATOR . $slug;
	$style_path = $dir . DIRECTORY_SEPARATOR . 'style.css';
	$git_head   = $dir . DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR . 'HEAD';
	$is_style   = is_file( $style_path ) && ! is_link( $style_path );
	$headers    = $is_style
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
	$wp_theme   = wp_get_theme( $slug );
	$repo_ok    = false;
	try {
		$repo_ok = ( new \RAN\Storage\ThemeRepository() )->booster_theme_from_stylesheet( $slug )->get_identifier() === $slug;
	} catch ( Throwable ) {
		$repo_ok = false;
	}

	return array(
		'managedRow'      => $rows[0] ?? null,
		'styleExists'     => $is_style,
		'headers'         => $headers,
		'styleContent'    => $is_style ? read_stream_contents( $style_path ) : null,
		'gitDirExists'    => is_dir( $dir . DIRECTORY_SEPARATOR . '.git' ),
		'gitHeadContent'  => is_file( $git_head ) && ! is_link( $git_head ) ? read_stream_contents( $git_head ) : null,
		'wpThemeExists'   => $wp_theme instanceof \WP_Theme && $wp_theme->exists() && false === $wp_theme->errors(),
		'isActiveTheme'   => (string) get_stylesheet() === $slug,
		'themeRepoLoaded' => $repo_ok,
	);
}

/**
 * Action: update or delete a single managed package row on a disposable site.
 *
 * @param array<string, mixed> $payload Action payload.
 * @return array{ok: true}
 */
function action_mutate_disposable_package_row( array $payload ): array {
	verify_disposable_site_roots();
	$table   = ran_booster_table_name();
	$package = require_string_field( $payload, 'package', 'mutate_disposable_package_row' );
	if ( ! empty( $payload['delete'] ) ) {
		wpdb_delete_rows( $table, array( 'package' => $package ), 'mutate_disposable_package_row delete' );
		return array( 'ok' => true );
	}
	$updates = is_array( $payload['updates'] ?? null ) ? $payload['updates'] : array();
	$channel = optional_string_field( $payload, 'releaseChannel' );
	if ( '' !== $channel ) {
		$slug                             = optional_string_field( $payload, 'releaseSlug', explode( '/', $package, 2 )[0] );
		$updates['release_configuration'] = ( new \RAN\WordPress\ManagedReleaseConfiguration( $slug, $slug . '.php', $channel ) )->to_json();
	}
	if ( array() === $updates ) {
		throw new RuntimeException( 'mutate_disposable_package_row requires non-empty updates or delete.' );
	}
	wpdb_update_rows( $table, $updates, array( 'package' => $package ), 'mutate_disposable_package_row update' );
	return array( 'ok' => true );
}

/**
 * Action: update a managed package row or option under owned-site custody.
 *
 * @param array<string, mixed> $payload Action payload.
 * @return array{ok: true}
 */
function action_mutate_owned_state( array $payload ): array {
	verify_owned_site_custody();
	if ( is_array( $payload['packageUpdate'] ?? null ) ) {
		$spec    = $payload['packageUpdate'];
		$package = require_string_field( $spec, 'package', 'mutate_owned_state packageUpdate' );
		$updates = is_array( $spec['updates'] ?? null ) ? $spec['updates'] : array();
		if ( array() === $updates ) {
			throw new RuntimeException( 'mutate_owned_state packageUpdate requires non-empty updates.' );
		}
		wpdb_update_rows( ran_booster_table_name(), $updates, array( 'package' => $package ), 'mutate_owned_state update package' );
	}
	foreach ( is_array( $payload['setOptions'] ?? null ) ? $payload['setOptions'] : array() as $opt_name => $opt_val ) {
		if ( is_string( $opt_name ) && '' !== $opt_name ) {
			update_option( $opt_name, $opt_val, false );
		}
	}
	return array( 'ok' => true );
}

/**
 * Action: inspect encrypted sidecar file posture and safe credential/webhook metadata (stdin secrets).
 *
 * @param array<string, mixed> $payload Action payload.
 * @return array<string, mixed>
 */
function action_inspect_encrypted_store_posture( #[\SensitiveParameter] array $payload ): array {
	$scratch_dir = require_string_field( $payload, 'scratchDir', 'inspect_encrypted_store_posture' );
	$raw_tokens  = $payload['forbiddenTokens'] ?? null;
	if ( ! is_array( $raw_tokens ) || ! array_is_list( $raw_tokens ) || array() === $raw_tokens ) {
		throw new RuntimeException( 'Missing or invalid forbiddenTokens list for encrypted store posture check.' );
	}
	$tokens = array();
	foreach ( $raw_tokens as $token ) {
		if ( ! is_string( $token ) || '' === $token ) {
			throw new RuntimeException( 'Invalid forbidden token entry for encrypted store posture check.' );
		}
		$tokens[] = $token;
	}

	$site_root    = realpath( ABSPATH );
	$scratch_root = realpath( $scratch_dir );
	$configured   = defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' )
		? rtrim( (string) constant( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ), '/' ) . '/ran-booster-store.json'
		: '';
	$exists       = '' !== $configured && file_exists( $configured );
	$is_symlink   = '' !== $configured && is_link( $configured );
	$is_regular   = $exists && ! $is_symlink && is_file( $configured );
	$real_file    = $is_regular ? realpath( $configured ) : false;
	$real_dir     = $is_regular ? realpath( dirname( $configured ) ) : false;
	$file_perms   = $is_regular ? fileperms( $configured ) : false;
	$dir_perms    = false !== $real_dir ? fileperms( $real_dir ) : false;
	$raw_bytes    = $is_regular ? read_stream_contents( $configured ) : '';

	$has_plaintext = false;
	foreach ( $tokens as $token ) {
		if ( str_contains( $raw_bytes, $token ) ) {
			$has_plaintext = true;
			break;
		}
	}

	$gh_code         = \RAN\RepositoryProvider\ProviderCode::parse( 'gh' );
	$secrets         = build_shipped_secrets_file();
	$cred_summary    = array();
	$webhook_summary = array();
	foreach ( $secrets->credential_profiles( $gh_code ) as $profile_id => $profile ) {
		if ( is_array( $profile ) ) {
			$config         = is_array( $profile['configuration'] ?? null ) ? $profile['configuration'] : array();
			$cred_summary[] = array(
				'id'         => (string) $profile_id,
				'label'      => optional_string_field( $profile, 'label' ),
				'kind'       => optional_string_field( $profile, 'kind' ),
				'owner'      => optional_string_field( $config, 'owner' ),
				'configured' => ! empty( $profile['configured'] ),
			);
		}
	}
	foreach ( $secrets->webhook_profiles( $gh_code ) as $profile_id => $profile ) {
		if ( is_array( $profile ) ) {
			$webhook_summary[] = array(
				'id'         => (string) $profile_id,
				'label'      => optional_string_field( $profile, 'label' ),
				'scope'      => optional_string_field( $profile, 'scope' ),
				'target'     => optional_string_field( $profile, 'target' ),
				'configured' => ! empty( $profile['configured'] ),
			);
		}
	}

	return array(
		'constantConfigured'     => '' !== $configured,
		'isRegularFile'          => $is_regular,
		'isSymlink'              => $is_symlink,
		'outsideWebroot'         => false !== $real_file && false !== $site_root && ! str_starts_with( $real_file, $site_root . DIRECTORY_SEPARATOR ),
		'insideOwnedScratch'     => false !== $real_file && false !== $scratch_root && str_starts_with( $real_file, $scratch_root . DIRECTORY_SEPARATOR ),
		'fileMode'               => is_int( $file_perms ) ? sprintf( '%04o', $file_perms & 0777 ) : null,
		'dirMode'                => is_int( $dir_perms ) ? sprintf( '%04o', $dir_perms & 0777 ) : null,
		'fileBytes'              => strlen( $raw_bytes ),
		'containsPlaintextToken' => $has_plaintext,
		'keyPresent'             => null !== ( new \RAN\Secrets\SiteKeyStore() )->load( false ),
		'profiles'               => $cred_summary,
		'webhookProfiles'        => $webhook_summary,
	);
}

/**
 * Action: constant-time compare a stored GitHub credential or webhook secret via php://stdin.
 *
 * @param array<string, mixed> $payload Action payload.
 * @return array{matchesExpected: bool, matchesPrevious: bool}
 */
function action_verify_stored_secret( #[\SensitiveParameter] array $payload ): array {
	$kind       = require_string_field( $payload, 'kind', 'verify_stored_secret' );
	$profile_id = require_string_field( $payload, 'profileId', 'verify_stored_secret' );
	$expected   = require_string_field( $payload, 'expectedSecret', 'verify_stored_secret' );
	$previous   = optional_string_field( $payload, 'previousSecret' );
	$gh_code    = \RAN\RepositoryProvider\ProviderCode::parse( 'gh' );

	if ( 'credential' === $kind ) {
		if ( '' === $previous ) {
			throw new RuntimeException( 'Missing previousSecret for credential secret verification.' );
		}
		$material = build_shipped_secrets_file()->credential_material( $gh_code, $profile_id );
	} elseif ( 'webhook' === $kind ) {
		$materials = build_shipped_secrets_file()->webhook_materials( $gh_code );
		$material  = $materials[ $profile_id ] ?? null;
	} else {
		throw new RuntimeException( 'Unsupported stored secret verification kind: ' . $kind );
	}

	$stored = is_array( $material ) && is_string( $material['secret'] ?? null ) ? $material['secret'] : '';
	return array(
		'matchesExpected' => '' !== $stored && hash_equals( $stored, $expected ),
		'matchesPrevious' => '' !== $stored && '' !== $previous && hash_equals( $stored, $previous ),
	);
}

/**
 * Execute a named E2E seed/readback/cleanup action against a decoded stdin payload.
 *
 * @param array<string, mixed> $payload Decoded stdin JSON payload.
 */
function execute_seed_action( string $action, #[\SensitiveParameter] array $payload ): mixed {
	return match ( $action ) {
		'read_max_id'                     => action_read_max_id( $payload ),
		'seed_disposable_plugins'         => ( static function ( #[\SensitiveParameter] array $p ): array {
			seed_plugins_under_root( verify_disposable_site_roots()['plugin_root'], $p );
			return array( 'ok' => true );
		} )( $payload ),
		'cleanup_disposable_plugins'      => action_cleanup_disposable_plugins( $payload ),
		'seed_owned_plugins'              => ( static function ( #[\SensitiveParameter] array $p ): array {
			seed_plugins_under_root( verify_owned_site_custody()['plugin_root'], $p );
			return array( 'ok' => true );
		} )( $payload ),
		'cleanup_owned_plugins'           => action_cleanup_owned_plugins( $payload ),
		'assert_no_theme_collisions'      => ( static function ( #[\SensitiveParameter] array $p ): array {
			$theme_root = verify_theme_root( verify_owned_site_custody()['content_root'] );
			assert_no_theme_collisions_under_root( $theme_root, require_string_field( $p, 'slugPattern', 'assert_no_theme_collisions' ), read_string_list_field( $p, 'slugs' ) );
			return array( 'ok' => true );
		} )( $payload ),
		'seed_owned_themes'               => action_seed_owned_themes( $payload ),
		'cleanup_owned_themes'            => action_cleanup_owned_themes( $payload ),
		'cleanup_owned_activity'          => action_cleanup_owned_activity( $payload ),
		'read_plugin_state'               => action_read_plugin_state( $payload ),
		'read_theme_state'                => action_read_theme_state( $payload ),
		'mutate_disposable_package_row'   => action_mutate_disposable_package_row( $payload ),
		'mutate_owned_state'              => action_mutate_owned_state( $payload ),
		'inspect_encrypted_store_posture' => action_inspect_encrypted_store_posture( $payload ),
		'verify_stored_secret'            => action_verify_stored_secret( $payload ),
		'restore_option_snapshot'         => ( static function ( #[\SensitiveParameter] array $p ): array {
			verify_disposable_site_roots();
			restore_option_entries( array( $p ) );
			return array( 'ok' => true );
		} )( $payload ),
		default                           => throw new RuntimeException( 'Unknown E2E seed helper action: ' . $action ),
	};
}

/**
 * Dispatch an E2E seed/readback/cleanup action reading JSON arguments from php://stdin.
 */
function dispatch_seed_action( string $action ): void {
	$result  = execute_seed_action( $action, read_stdin_payload() );
	$encoded = wp_json_encode( $result );
	if ( ! is_string( $encoded ) ) {
		throw new RuntimeException( 'Failed to encode E2E helper JSON payload.' );
	}
	write_stream_contents( 'php://output', $encoded );
}
