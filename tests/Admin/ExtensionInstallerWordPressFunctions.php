<?php
/**
 * WordPress HTTP, filesystem, and plugin function doubles for ExtensionInstaller tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Admin;

require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

function wp_tempnam( string $filename = '', string $dir = '' ): string {
	unset( $filename, $dir );
	$temp_dir     = $GLOBALS['ran_booster_extension_test_temp_dir'] ?? null;
	$expected_dir = is_string( $temp_dir ) && '' !== $temp_dir ? realpath( $temp_dir ) : false;
	if ( false === $expected_dir || ! is_dir( $expected_dir ) ) {
		throw new \RuntimeException( 'ExtensionInstaller test temp directory is not configured.' );
	}
	$path       = tempnam( $temp_dir, 'ran-extension-' );
	$actual_dir = is_string( $path ) ? realpath( dirname( $path ) ) : false;
	if ( ! is_string( $path ) || false === $actual_dir || $actual_dir !== $expected_dir ) {
		if ( is_string( $path ) && '' !== $path && ( is_file( $path ) || is_link( $path ) ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only fixture custody and cleanup.
			unlink( $path );
		}
		throw new \RuntimeException( 'ExtensionInstaller test tempnam fell back outside the per-test directory.' );
	}
	if ( is_array( $GLOBALS['ran_booster_extension_test_temp_paths'] ?? null ) ) {
		$GLOBALS['ran_booster_extension_test_temp_paths'][] = $path;
	}

	return $path;
}

/** @param array{filename: string, limit_response_size: int} $args
 * @return array{response: array{code: int}}|object
 */
function wp_safe_remote_get( string $url, array $args ): array|object {
	$GLOBALS['ran_booster_extension_test_url']   = $url;
	$GLOBALS['ran_booster_extension_test_limit'] = $args['limit_response_size'];
	if ( isset( $GLOBALS['ran_booster_extension_test_wp_error'] ) && is_object( $GLOBALS['ran_booster_extension_test_wp_error'] ) ) {
		return $GLOBALS['ran_booster_extension_test_wp_error'];
	}
	if ( ! empty( $GLOBALS['ran_booster_extension_test_replace_file'] ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Test-only fixture custody and cleanup.
		rename( $args['filename'], $args['filename'] . '.original' );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only fixture custody and cleanup.
	file_put_contents( $args['filename'], $GLOBALS['ran_booster_extension_test_download'] );
	return array( 'response' => array( 'code' => $GLOBALS['ran_booster_extension_test_status'] ?? 200 ) );
}
function is_wp_error( mixed $value ): bool {
	return is_object( $value ) && ( is_a( $value, 'WP_Error' ) || is_callable( array( $value, 'get_error_code' ) ) );
}
/** @param array{response: array{code: int}}|object $response */
function wp_remote_retrieve_response_code( array|object $response ): int {
	return is_array( $response ) ? $response['response']['code'] : 0; }
function wp_clean_plugins_cache( bool $clear_update_cache = true ): void {}
/** @return array<string, array<string, string>> */
function get_plugins(): array {
	return $GLOBALS['ran_booster_extension_test_plugins'] ?? array(); }
function is_plugin_active( string $plugin ): bool {
	return '' === $plugin; }
