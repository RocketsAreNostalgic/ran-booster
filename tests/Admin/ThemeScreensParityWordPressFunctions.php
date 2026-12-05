<?php

declare(strict_types=1);

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- WordPress function doubles resolve from Core's established namespace.

if ( ! function_exists( __NAMESPACE__ . '\\wp_get_themes' ) ) {
	/** @return array<string, \WP_Theme> */
	function wp_get_themes(): array {
		$GLOBALS['ran_booster_plugin_row_reads'][] = 'wp_get_themes';

		return is_array( $GLOBALS['ran_booster_theme_parity_installed'] ?? null )
			? $GLOBALS['ran_booster_theme_parity_installed']
			: array();
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\wp_unslash' ) ) {
	function wp_unslash( mixed $value ): mixed {
		return $value;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\sanitize_key' ) ) {
	function sanitize_key( mixed $value ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
	}
}
