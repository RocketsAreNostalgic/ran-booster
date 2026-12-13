<?php
/**
 * Priority-ordered global WordPress hook and error doubles for separate-process Branch lock tests.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';

if ( ! defined( 'ABSPATH' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Separate-process WordPress fixture constant.
	define( 'ABSPATH', sys_get_temp_dir() . '/ran-booster-branch-shutdown-lock-wp/' );
}
if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/ran-booster-branch-shutdown-lock-content' );
}
if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
	define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/ran-booster-branch-shutdown-lock-plugins' );
}

if ( ! function_exists( 'add_filter' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		return add_action( $hook, $callback, $priority, $accepted_args );
	}
}

if ( ! function_exists( 'remove_filter' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function remove_filter( string $hook, callable $callback, int $priority = 10 ): bool {
		$wp_hook = $GLOBALS['wp_filter'][ $hook ] ?? null;
		$removed = $wp_hook instanceof WP_Hook && $wp_hook->remove_filter( $hook, $callback, $priority );
		if ( $removed && array() === $wp_hook->callbacks ) {
			unset( $GLOBALS['wp_filter'][ $hook ] );
		}

		return $removed;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function apply_filters( string $hook, mixed $value, mixed ...$arguments ): mixed {
		$GLOBALS['wp_current_filter'][] = $hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- No WordPress runtime is loaded; the double owns the filter stack.
		try {
			$wp_hook = $GLOBALS['wp_filter'][ $hook ] ?? null;
			if ( ! $wp_hook instanceof WP_Hook ) {
				return $value;
			}
			$last = null;
			while ( true ) {
				$pending = array_filter( array_keys( $wp_hook->callbacks ), static fn ( int $priority ): bool => null === $last || $priority > $last );
				if ( array() === $pending ) {
					return $value;
				}
				$last = min( $pending );
				foreach ( $wp_hook->callbacks[ $last ] as $entry ) {
					$function = $entry['function'];
					if ( is_callable( $function ) ) {
						$call_args = array_merge( array( $value ), array_values( $arguments ) );
						$value     = call_user_func_array( $function, array_slice( $call_args, 0, (int) $entry['accepted_args'] ) );
					}
				}
			}
		} finally {
			array_pop( $GLOBALS['wp_current_filter'] );
		}
	}
}

if ( ! function_exists( 'has_action' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function has_action( string $hook, callable|string|false $callback = false ): bool|int {
		$wp_hook = $GLOBALS['wp_filter'][ $hook ] ?? null;
		if ( ! $wp_hook instanceof WP_Hook || array() === $wp_hook->callbacks ) {
			return false;
		}
		if ( false === $callback ) {
			return true;
		}
		foreach ( $wp_hook->callbacks as $priority => $entries ) {
			foreach ( $entries as $entry ) {
				if ( $entry['function'] === $callback ) {
					return $priority;
				}
			}
		}

		return false;
	}
}

if ( ! function_exists( 'wp_doing_cron' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_doing_cron(): bool {
		return (bool) ( $GLOBALS['ran_booster_branch_shutdown_doing_cron'] ?? true );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_current_user_id(): int {
		return 7;
	}
}

if ( ! function_exists( 'get_theme_root' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_theme_root(): string {
		return sys_get_temp_dir() . '/ran-booster-branch-shutdown-lock-themes';
	}
}

if ( ! function_exists( 'get_filesystem_method' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_filesystem_method(): string {
		return 'direct';
	}
}

if ( ! function_exists( 'WP_Filesystem' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound,WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid -- WordPress function double must retain the host-owned name.
	function WP_Filesystem(): bool {
		return true;
	}
}

if ( ! function_exists( 'get_temp_dir' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_temp_dir(): string {
		return (string) ( $GLOBALS['ran_booster_branch_shutdown_temp_dir'] ?? sys_get_temp_dir() );
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function is_wp_error( mixed $thing ): bool {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( 'wp_safe_remote_get' ) ) {
	/** @param array<string, mixed> $arguments */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_safe_remote_get( string $url, array $arguments = array() ): mixed {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Simulate WordPress Core's pre_http_request filter.
		apply_filters( 'pre_http_request', false, $arguments, $url );
		$fixtures    = $GLOBALS['ran_booster_branch_shutdown_archives'] ?? array();
		$source      = is_array( $fixtures ) ? ( $fixtures[ $url ] ?? null ) : null;
		$destination = $arguments['filename'] ?? null;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Isolated test archive stream copy.
		if ( ! is_string( $source ) || ! is_string( $destination ) || ! copy( $source, $destination ) ) {
			return new WP_Error( 'http_request_failed', 'Missing fixture archive.' );
		}

		return array(
			'response' => array( 'code' => 200 ),
			'headers'  => array(),
		);
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_remote_retrieve_response_code( mixed $response ): int {
		return is_array( $response ) ? (int) ( $response['response']['code'] ?? 0 ) : 0;
	}
}

if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_remote_retrieve_header( mixed $response, string $header ): string {
		$value = is_array( $response ) ? ( $response['headers'][ $header ] ?? '' ) : '';

		return is_string( $value ) ? $value : '';
	}
}

if ( ! function_exists( 'is_plugin_active' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function is_plugin_active( string $plugin ): bool {
		unset( $plugin );

		return false;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_option( string $option, mixed $default_value = false ): mixed {
		unset( $option );

		return $default_value;
	}
}
