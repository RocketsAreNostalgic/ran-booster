<?php

declare(strict_types=1);

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Core owns the established three-character RAN namespace; WPCS requires four characters.

function is_wp_error( mixed $value ): bool {
	return $value instanceof \WP_Error;
}

function wp_strip_all_tags( mixed $value, bool $remove_breaks = false ): string {
	unset( $remove_breaks );

	return (string) $value;
}

function is_multisite(): bool {
	return (bool) ( $GLOBALS['ran_booster_dashboard_test_multisite'] ?? false );
}

function admin_url( string $path = '' ): string {
	return 'https://example.test/wp-admin/' . ltrim( $path, '/' );
}

function network_admin_url( string $path = '' ): string {
	return 'https://example.test/wp-admin/network/' . ltrim( $path, '/' );
}

/**
 * @param array<string, mixed>|string $arguments
 */
function add_query_arg( array|string $arguments, string $value_or_url, ?string $url = null ): string {
	if ( is_string( $arguments ) ) {
		$arguments = array( $arguments => $value_or_url );
		$url       = (string) $url;
	} else {
		$url = $value_or_url;
	}

	return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $arguments );
}

function absint( mixed $value ): int {
	return abs( (int) $value );
}

function do_action( string $hook, mixed ...$arguments ): void {
	foreach ( $GLOBALS['ran_booster_dashboard_test_actions'][ $hook ] ?? array() as $callback ) {
		$callback( ...$arguments );
	}
}

function apply_filters( string $hook, mixed $value, mixed ...$arguments ): mixed {
	foreach ( $GLOBALS['ran_booster_dashboard_test_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$arguments );
	}

	return $value;
}

function wp_get_environment_type(): string {
	return (string) ( $GLOBALS['ran_booster_dashboard_test_environment_type'] ?? 'production' );
}

function wp_is_development_mode( string $mode ): bool {
	$modes = $GLOBALS['ran_booster_dashboard_test_development_modes'] ?? array();

	return in_array( 'all', $modes, true ) || in_array( $mode, $modes, true );
}

function get_current_user_id(): int {
	return (int) ( $GLOBALS['ran_booster_dashboard_test_user_id'] ?? 1 );
}

function get_transient( string $key ): mixed {
	return $GLOBALS['ran_booster_dashboard_test_transients'][ $key ] ?? false;
}

function set_transient( string $key, mixed $value, int $expiration ): bool {
	unset( $expiration );
	if ( $GLOBALS['ran_booster_dashboard_test_transient_write_failure'] ?? false ) {
		return false;
	}
	$GLOBALS['ran_booster_dashboard_test_transients'][ $key ] = $value;

	return true;
}

function delete_transient( string $key ): bool {
	if ( ! array_key_exists( $key, $GLOBALS['ran_booster_dashboard_test_transients'] ?? array() ) ) {
		return false;
	}
	unset( $GLOBALS['ran_booster_dashboard_test_transients'][ $key ] );

	return true;
}

function get_user_meta( int $user_id, string $key, bool $single ): mixed {
	unset( $single );

	return $GLOBALS['ran_booster_dashboard_test_user_meta'][ $user_id ][ $key ] ?? '';
}

if ( ! function_exists( __NAMESPACE__ . '\\wp_create_nonce' ) ) {
	function wp_create_nonce( string $action ): string {
		return 'nonce-for-' . hash( 'sha256', $action );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\wp_verify_nonce' ) ) {
	function wp_verify_nonce( string $nonce, string $action ): int|false {
		return hash_equals( wp_create_nonce( $action ), $nonce ) ? 1 : false;
	}
}
