<?php
/**
 * WordPress filesystem, hook, HTTP, and header doubles for isolated GitHub provider tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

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
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- The registry attributes a GitHub claim through this WordPress API; WP_PLUGIN_DIR or the temporary directory stands in for the plugin root.
	function plugin_basename( string $file ): string {
		$file = str_replace( '\\', '/', $file );
		if ( defined( 'WP_PLUGIN_DIR' ) && is_string( WP_PLUGIN_DIR ) && '' !== WP_PLUGIN_DIR ) {
			$plugin_root = rtrim( str_replace( '\\', '/', WP_PLUGIN_DIR ), '/' ) . '/';
			if ( str_starts_with( $file, $plugin_root ) ) {
				return substr( $file, strlen( $plugin_root ) );
			}
		}
		$root = rtrim( str_replace( '\\', '/', sys_get_temp_dir() ), '/' ) . '/';
		return str_starts_with( $file, $root ) ? substr( $file, strlen( $root ) ) : trim( $file, '/' );
	}
}

if ( defined( 'RAN_BOOSTER_GITHUB_REAL_BROKER_TEST' ) && RAN_BOOSTER_GITHUB_REAL_BROKER_TEST ) {
	if ( ! function_exists( 'add_filter' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated broker activation tests require the WordPress hook API.
		function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
			return function_exists( 'add_action' )
				? add_action( $hook, $callback, $priority, $accepted_args )
				: true;
		}
	}

	if ( ! function_exists( 'remove_filter' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated broker activation tests require the WordPress hook API.
		function remove_filter( string $hook, callable $callback, int $priority = 10 ): bool {
			$registered = $GLOBALS['wp_filter'][ $hook ] ?? null;
			if ( ! is_object( $registered ) || ! method_exists( $registered, 'remove_filter' ) ) {
				return false;
			}
			$removed = (bool) $registered->remove_filter( $hook, $callback, $priority );
			if ( $removed && isset( $registered->callbacks ) && array() === $registered->callbacks ) {
				unset( $GLOBALS['wp_filter'][ $hook ] );
			}

			return $removed;
		}
	}

	if ( ! function_exists( 'apply_filters' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated broker activation tests dispatch registered WordPress filters in priority order.
		function apply_filters( string $hook, mixed $value, mixed ...$arguments ): mixed {
			$GLOBALS['wp_current_filter'][] = $hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- No WordPress runtime is loaded; the double owns the filter stack.
			try {
				if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) || ! is_object( $GLOBALS['wp_filter'][ $hook ] ) ) {
					return $value;
				}
				$last = null;
				while ( true ) {
					$callbacks = $GLOBALS['wp_filter'][ $hook ]->callbacks ?? array();
					if ( ! is_array( $callbacks ) ) {
						return $value;
					}
					$pending = array_filter( array_keys( $callbacks ), static fn ( int $priority ): bool => null === $last || $priority > $last );
					if ( array() === $pending ) {
						return $value;
					}
					$last = min( $pending );
					foreach ( array_keys( $callbacks[ $last ] ) as $key ) {
						if ( ! isset( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $last ][ $key ] ) ) {
							continue;
						}
						$entry = $GLOBALS['wp_filter'][ $hook ]->callbacks[ $last ][ $key ];
						$args  = array_merge( array( $value ), $arguments );
						if ( is_callable( $entry['function'] ?? null ) ) {
							$value = call_user_func_array( $entry['function'], array_slice( $args, 0, (int) ( $entry['accepted_args'] ?? 1 ) ) );
						}
					}
				}
			} finally {
				array_pop( $GLOBALS['wp_current_filter'] );
			}
		}
	}

	if ( ! function_exists( 'get_current_network_id' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress network identity must retain its host function name.
		function get_current_network_id(): int {
			return 1;
		}
	}

	if ( ! function_exists( 'trailingslashit' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress path helper must retain its host function name.
		function trailingslashit( string $value ): string {
			return rtrim( $value, '/\\' ) . '/';
		}
	}

	if ( ! function_exists( 'is_admin' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress context helper must retain its host function name.
		function is_admin(): bool {
			return true;
		}
	}

	if ( ! function_exists( 'wp_doing_cron' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress context helper must retain its host function name.
		function wp_doing_cron(): bool {
			return false;
		}
	}

	if ( ! function_exists( 'wp_doing_ajax' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress context helper must retain its host function name.
		function wp_doing_ajax(): bool {
			return false;
		}
	}

	if ( ! function_exists( 'get_file_data' ) ) {
		/**
		 * @param array<string, string> $default_headers
		 * @return array<string, string>
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated broker tests parse real fixture plugin headers from disk.
		function get_file_data( string $file, array $default_headers, string $context = '' ): array {
			unset( $context );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local test-owned plugin header fixture.
			$contents = is_file( $file ) ? (string) file_get_contents( $file, false, null, 0, 8192 ) : '';
			$result   = array();
			foreach ( $default_headers as $field => $regex ) {
				if ( '' !== $contents && 1 === preg_match( '/^(?:[ \t]*<\?php)?[ \t\/*#@]*' . preg_quote( $regex, '/' ) . ':(.*)$/mi', $contents, $match ) ) {
					$result[ $field ] = trim( preg_replace( '/\s*(?:\*\/|\?>).*/', '', $match[1] ) ?? '' );
				} else {
					$result[ $field ] = '';
				}
			}

			return $result;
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

	if ( ! function_exists( 'wp_http_validate_url' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated release-updater HTTP tests require the WordPress URL validator.
		function wp_http_validate_url( string $url ): string|false {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Isolated test stub validating HTTPS fixture URLs.
			$parts = parse_url( $url );
			if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || ! is_string( $parts['host'] ?? null ) || '' === $parts['host'] ) {
				return false;
			}

			return $url;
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
