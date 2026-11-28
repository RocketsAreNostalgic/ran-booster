<?php

declare(strict_types=1);

namespace RAN\AddOn\ReleaseTracking;

if ( ! function_exists( __NAMESPACE__ . '\\apply_filters' ) ) {
	function apply_filters( string $hook, mixed $value, mixed ...$arguments ): mixed {
		unset( $hook, $arguments );

		return $value;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\get_option' ) ) {
	function get_option( string $name, mixed $default = false ): mixed { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- Preserve the WordPress function parameter signature.
		return $GLOBALS['ran_booster_prospective_options'][ $name ] ?? $default;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\wp_clean_plugins_cache' ) ) {
	function wp_clean_plugins_cache( bool $clear_update_cache = true ): void {
		if ( isset( $GLOBALS['ran_booster_prospective_cache_cleaned'] ) ) {
			( $GLOBALS['ran_booster_prospective_cache_cleaned'] )( 'plugin', $clear_update_cache );
		}
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\wp_clean_themes_cache' ) ) {
	function wp_clean_themes_cache( bool $clear_update_cache = true ): void {
		if ( isset( $GLOBALS['ran_booster_prospective_cache_cleaned'] ) ) {
			( $GLOBALS['ran_booster_prospective_cache_cleaned'] )( 'theme', $clear_update_cache );
		}
	}
}
