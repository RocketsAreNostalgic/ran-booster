<?php

declare(strict_types=1);

if ( ! function_exists( 'get_stylesheet' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_stylesheet(): string {
		return (string) ( $GLOBALS['ran_booster_theme_parity_active_stylesheet'] ?? '' );
	}
}

if ( ! function_exists( 'get_template' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_template(): string {
		return (string) ( $GLOBALS['ran_booster_theme_parity_active_template'] ?? '' );
	}
}
