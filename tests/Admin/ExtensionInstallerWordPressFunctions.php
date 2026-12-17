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

/**
 * @param array{filename: string, limit_response_size: int, redirection?: int, reject_unsafe_urls?: bool, stream?: bool, timeout?: int} $args
 * @return array{response: array{code: int}, headers?: array<string, string|list<string>>}|object
 */
function wp_safe_remote_get( string $url, array $args ): array|object {
	$GLOBALS['ran_booster_extension_test_url']        = $url;
	$GLOBALS['ran_booster_extension_test_limit']      = $args['limit_response_size'];
	$GLOBALS['ran_booster_extension_test_requests']   = is_array( $GLOBALS['ran_booster_extension_test_requests'] ?? null )
		? $GLOBALS['ran_booster_extension_test_requests']
		: array();
	$GLOBALS['ran_booster_extension_test_requests'][] = array(
		'url'  => $url,
		'args' => $args,
	);
	if ( isset( $GLOBALS['ran_booster_extension_test_responses'] ) && is_array( $GLOBALS['ran_booster_extension_test_responses'] ) && array() !== $GLOBALS['ran_booster_extension_test_responses'] ) {
		$queued = array_shift( $GLOBALS['ran_booster_extension_test_responses'] );
		if ( is_object( $queued ) ) {
			return $queued;
		}
		if ( is_array( $queued ) ) {
			if ( array_key_exists( 'body', $queued ) && is_string( $queued['body'] ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only fixture custody and cleanup.
				file_put_contents( $args['filename'], $queued['body'] );
			}
			$code    = is_int( $queued['code'] ?? null ) ? $queued['code'] : 200;
			$headers = is_array( $queued['headers'] ?? null ) ? $queued['headers'] : array();
			return array(
				'response' => array( 'code' => $code ),
				'headers'  => $headers,
			);
		}
	}
	if ( isset( $GLOBALS['ran_booster_extension_test_wp_error'] ) && is_object( $GLOBALS['ran_booster_extension_test_wp_error'] ) ) {
		return $GLOBALS['ran_booster_extension_test_wp_error'];
	}
	if ( ! empty( $GLOBALS['ran_booster_extension_test_replace_file'] ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Test-only fixture custody and cleanup.
		rename( $args['filename'], $args['filename'] . '.original' );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only fixture custody and cleanup.
	file_put_contents( $args['filename'], $GLOBALS['ran_booster_extension_test_download'] );
	return array(
		'response' => array( 'code' => $GLOBALS['ran_booster_extension_test_status'] ?? 200 ),
		'headers'  => array(),
	);
}
function is_wp_error( mixed $value ): bool {
	return is_object( $value ) && ( is_a( $value, 'WP_Error' ) || is_callable( array( $value, 'get_error_code' ) ) );
}
/** @param array{response: array{code: int}, headers?: array<string, string|list<string>>}|object $response */
function wp_remote_retrieve_response_code( array|object $response ): int {
	return is_array( $response ) ? $response['response']['code'] : 0; }
/**
 * @param array{response: array{code: int}, headers?: array<string, string|list<string>>}|object $response
 * @return string|list<string>
 */
function wp_remote_retrieve_header( array|object $response, string $header ): array|string {
	if ( ! is_array( $response ) || ! is_array( $response['headers'] ?? null ) ) {
		return '';
	}
	$needle = strtolower( $header );
	foreach ( $response['headers'] as $name => $value ) {
		if ( strtolower( (string) $name ) === $needle ) {
			return $value;
		}
	}

	return '';
}
function wp_clean_plugins_cache( bool $clear_update_cache = true ): void {}
/** @return array<string, array<string, string>> */
function get_plugins(): array {
	return $GLOBALS['ran_booster_extension_test_plugins'] ?? array(); }
function is_plugin_active( string $plugin ): bool {
	return '' === $plugin; }
