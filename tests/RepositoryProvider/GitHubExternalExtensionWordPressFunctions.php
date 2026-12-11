<?php

declare(strict_types=1);

// Focused WordPress Core filesystem doubles intentionally mirror Core names/globals in one support file.

if ( ! class_exists( 'WP_Filesystem_Direct', false ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- WordPress class identity is required by the host fixture contract.
	class WP_Filesystem_Direct {
	}
}

if ( ! function_exists( 'get_filesystem_method' ) ) {
	// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name. WordPress filesystem function and class doubles share this host-contract fixture.
	function get_filesystem_method(): string {
		return 'direct';
	}
}

if ( ! function_exists( 'WP_Filesystem' ) ) {
	// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name. WordPress owns the exact WP_Filesystem function name.
	function WP_Filesystem(): bool {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The WordPress filesystem initializer must populate its host-owned wp_filesystem global.
		$GLOBALS['wp_filesystem'] = new WP_Filesystem_Direct();

		return true;
	}
}

if ( ! function_exists( 'plugin_basename' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The registry attributes a GitHub claim through this WordPress API; the temporary directory stands in for WP_PLUGIN_DIR.
	function plugin_basename( string $file ): string {
		$root = rtrim( str_replace( '\\', '/', sys_get_temp_dir() ), '/' ) . '/';
		$file = str_replace( '\\', '/', $file );
		return str_starts_with( $file, $root ) ? substr( $file, strlen( $root ) ) : trim( $file, '/' );
	}
}

if ( defined( 'RAN_BOOSTER_GITHUB_REAL_BROKER_TEST' ) && RAN_BOOSTER_GITHUB_REAL_BROKER_TEST ) {
	if ( ! function_exists( 'add_filter' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated broker activation tests require the WordPress hook API.
		function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
			unset( $hook, $callback, $priority, $accepted_args );

			return true;
		}
	}

	if ( ! function_exists( 'wp_tempnam' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated release-updater custody tests require the WordPress temp-file API.
		function wp_tempnam( string $filename = '', string $dir = '' ): string {
			unset( $filename, $dir );
			$path = (string) tempnam( sys_get_temp_dir(), 'ran-rel-' );
			if ( '' !== $path ) {
				$GLOBALS['ran_booster_test_temp_files'][] = $path;
			}

			return $path;
		}
	}

	if ( ! function_exists( 'wp_safe_remote_get' ) ) {
		/**
		 * @param array<string, mixed> $args
		 * @return array<string, mixed>
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated release-updater HTTP tests require the WordPress safe-HTTP API.
		function wp_safe_remote_get( string $url, array $args = array() ): array {
			$GLOBALS['ran_booster_test_safe_http_requests'][] = array(
				'url'  => $url,
				'args' => $args,
			);
			$response = array_shift( $GLOBALS['ran_booster_test_safe_http_responses'] );
			if ( ! is_array( $response ) ) {
				return array(
					'response' => array( 'code' => 500 ),
					'headers'  => array(),
					'body'     => '',
				);
			}
			if ( ! empty( $args['stream'] ) && is_string( $args['filename'] ?? null ) && is_string( $response['stream_bytes'] ?? null ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Stream test ZIP fixture bytes into the allocated temp file.
				file_put_contents( $args['filename'], $response['stream_bytes'] );
			}

			return $response;
		}
	}

	if ( ! function_exists( 'is_wp_error' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated release-updater HTTP tests require the WordPress error predicate.
		function is_wp_error( mixed $thing ): bool {
			return is_object( $thing ) && is_a( $thing, 'WP_Error' );
		}
	}

	if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
		/** @param array<string, mixed> $response */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated release-updater HTTP tests require the WordPress HTTP accessor.
		function wp_remote_retrieve_response_code( array $response ): int {
			return (int) ( $response['response']['code'] ?? 0 );
		}
	}

	if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
		/** @param array<string, mixed> $response */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated release-updater HTTP tests require the WordPress HTTP accessor.
		function wp_remote_retrieve_header( array $response, string $header ): string {
			$headers = is_array( $response['headers'] ?? null ) ? $response['headers'] : array();
			foreach ( $headers as $name => $value ) {
				if ( is_string( $name ) && 0 === strcasecmp( $name, $header ) ) {
					return is_scalar( $value ) ? (string) $value : '';
				}
			}

			return '';
		}
	}

	if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
		/** @param array<string, mixed> $response */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated release-updater HTTP tests require the WordPress HTTP accessor.
		function wp_remote_retrieve_body( array $response ): string {
			return is_string( $response['body'] ?? null ) ? $response['body'] : '';
		}
	}
}
