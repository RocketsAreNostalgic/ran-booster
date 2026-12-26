<?php

declare(strict_types=1);

// Loaded only inside PackageConnectControllerTest's separate processes.

function current_user_can( string $capability ): bool { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stands in for the WordPress core function in a separate test process.
	return (bool) ( $GLOBALS['ran_booster_connect_controller']['capabilities'][ $capability ] ?? true );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress signature in a separate test process.
function check_admin_referer( string $action = '-1', string $query_arg = '_wpnonce' ): int {
	return 1;
}

function wp_unslash( mixed $value ): mixed { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stands in for the WordPress core function in a separate test process.
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function sanitize_key( string $key ): string { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stands in for the WordPress core function in a separate test process.
	return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) );
}

function sanitize_text_field( string $value ): string { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stands in for the WordPress core function in a separate test process.
	return trim( $value );
}

function status_header( int $code ): void { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stands in for the WordPress core function in a separate test process.
	$GLOBALS['ran_booster_connect_controller']['status'] = $code;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress signature in a separate test process.
function __( string $text, string $domain = 'default' ): string {
	return $text;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress signature in a separate test process.
function esc_html__( string $text, string $domain = 'default' ): string {
	return $text;
}

function wp_die( string $message ): never { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stands in for the WordPress core function in a separate test process.
	throw new \RuntimeException( 'wp_die:' . $message );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Controlled test double in a separate test process.
function wp_cache_delete( int|string $key, string $group = '' ): bool {
	$GLOBALS['ran_booster_connect_controller']['cache_deletes'][] = array( $group, (string) $key );
	return true;
}

/** @param-out bool $found */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Controlled test double in a separate test process.
function wp_cache_get( int|string $key, string $group = '', bool $force = false, ?bool &$found = null ): mixed {
	$GLOBALS['ran_booster_connect_controller']['cache_gets'][] = array( $group, (string) $key, $force );
	$found = true;
	if ( 'site-transient' === $group && is_string( $key ) ) {
		if ( array_key_exists( 'ext_cache_value', $GLOBALS['ran_booster_connect_controller'] ) ) {
			return $GLOBALS['ran_booster_connect_controller']['ext_cache_value'];
		}
		return get_site_transient( $key );
	}
	return false;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Controlled test double in a separate test process.
function wp_using_ext_object_cache(): bool {
	return (bool) ( $GLOBALS['ran_booster_connect_controller']['ext_object_cache'] ?? false );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Controlled test double in a separate test process.
function get_site_transient( string $transient ): object {
	$key = 'update_themes' === $transient ? 'theme_transient' : 'plugin_transient';
	return is_object( $GLOBALS['ran_booster_connect_controller'][ $key ] ?? null )
		? $GLOBALS['ran_booster_connect_controller'][ $key ]
		: (object) array_combine( array( 'last_checked', 'response', 'no_update', 'checked' ), array( 1700000000, array(), array(), $GLOBALS['ran_booster_connect_controller']['checked'] ?? array() ) );
}

/** @return array<string, array<string, string>> */
function get_plugins(): array { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stands in for the WordPress core function in a separate test process.
	return $GLOBALS['ran_booster_connect_controller']['plugins'] ?? array();
}
