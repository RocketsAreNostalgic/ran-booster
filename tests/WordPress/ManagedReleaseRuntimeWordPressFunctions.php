<?php
/**
 * WordPress runtime function doubles for ManagedReleaseRuntimeTestCase suites.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
	define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/ran-booster-coordinator-plugins' );
}

if ( ! function_exists( 'get_theme_root' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_theme_root(): string {
		return sys_get_temp_dir() . '/ran-booster-coordinator-themes';
	}
}

if ( ! function_exists( 'trailingslashit' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function trailingslashit( string $value ): string {
		return rtrim( $value, '/\\' ) . '/';
	}
}

if ( ! function_exists( 'ran_booster_table_name' ) ) {
	function ran_booster_table_name(): string {
		return 'wp_ran_booster_packages';
	}
}

if ( ! function_exists( 'doing_action' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function doing_action( string $hook ): bool {
		return ( $GLOBALS['ran_booster_runtime_action'] ?? '' ) === $hook;
	}
}

if ( ! function_exists( 'add_action' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		$GLOBALS['ran_booster_runtime_actions'][] = array(
			'hook'         => $hook,
			'callback'     => $callback,
			'priority'     => $priority,
			'acceptedArgs' => $accepted_args,
		);
		return true;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		return add_action( $hook, $callback, $priority, $accepted_args );
	}
}

if ( ! function_exists( 'get_current_blog_id' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress site identity must retain its host function name.
	function get_current_blog_id(): int {
		return 1;
	}
}

if ( ! function_exists( 'get_current_network_id' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress network identity must retain its host function name.
	function get_current_network_id(): int {
		return 1;
	}
}
