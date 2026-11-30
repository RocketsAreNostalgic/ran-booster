<?php

declare(strict_types=1);

if ( ! function_exists( 'wp_clean_plugins_cache' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress cache-clean double records the clear_update_cache flag.
	function wp_clean_plugins_cache( bool $clear_update_cache = true ): void {
		$GLOBALS['ran_booster_return_clean_calls'][] = array( 'plugin', $clear_update_cache );
	}
}

if ( ! function_exists( 'wp_clean_themes_cache' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress cache-clean double records the clear_update_cache flag.
	function wp_clean_themes_cache( bool $clear_update_cache = true ): void {
		$GLOBALS['ran_booster_return_clean_calls'][] = array( 'theme', $clear_update_cache );
	}
}
