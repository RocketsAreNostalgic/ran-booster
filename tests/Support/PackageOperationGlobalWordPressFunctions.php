<?php

declare(strict_types=1);

if ( ! function_exists( 'ran_booster_table_name' ) ) {
	function ran_booster_table_name(): string {
		return 'wp_ran_booster_packages';
	}
}

if ( ! function_exists( '__' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function __( string $text, string $domain = 'default' ): string {
		return $GLOBALS['ran_booster_package_view_translations'][ $domain ][ $text ]
			?? $GLOBALS['ran_booster_admin_test_translations'][ $domain ][ $text ]
			?? $text;
	}
}

if ( ! function_exists( 'status_header' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function status_header( int $code ): void {
		$GLOBALS['ran_booster_test_status_header'] = $code;
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function admin_url( string $path = '' ): string {
		return 'https://example.test/wp-admin/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'wp_verify_nonce' ) ) {
	function wp_verify_nonce( string $nonce, string $action ): int|false {
		if ( function_exists( 'wp_create_nonce' ) && hash_equals( wp_create_nonce( $action ), $nonce ) ) {
			return 1;
		}

		return false;
	}
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_create_nonce( string $action ): string {
		return 'nonce-for-' . hash( 'sha256', $action );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_current_user_id(): int {
		return (int) ( $GLOBALS['ran_booster_package_operation_user_id']
			?? $GLOBALS['ran_booster_dashboard_test_user_id']
			?? 1 );
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function set_transient( string $key, mixed $value, int $expiration ): bool {
		unset( $expiration );
		if ( $GLOBALS['ran_booster_dashboard_test_transient_write_failure'] ?? false ) {
			return false;
		}
		$GLOBALS['ran_booster_dashboard_test_transients'][ $key ] = $value;

		return true;
	}
}

if ( ! function_exists( 'wp_is_file_mod_allowed' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_is_file_mod_allowed( string $context ): bool {
		unset( $context );

		return true;
	}
}
