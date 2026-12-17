<?php
/**
 * Isolated WordPress transport doubles for non-HTTPS admin notice view tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
function is_ssl(): bool {
	return (bool) ( $GLOBALS['ran_booster_test_is_ssl'] ?? false );
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
function admin_url( string $path = '' ): string {
	$base = is_string( $GLOBALS['ran_booster_test_admin_url'] ?? null ) ? rtrim( $GLOBALS['ran_booster_test_admin_url'], '/' ) . '/' : 'https://example.test/wp-admin/';

	return $base . ltrim( $path, '/' );
}
