<?php
/**
 * WordPress function doubles for the isolated uninstall tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress boundary double.
function __( string $text, string $domain ): string {
	unset( $domain );
	return $text;
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress boundary double.
function esc_html( string $text ): string {
	return $text;
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress boundary double.
function esc_html__( string $text, string $domain ): string {
	unset( $domain );
	return $text;
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress boundary double.
function esc_url( string $url ): string {
	return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );
}
/** @param array<string, mixed> $allowed_html */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress boundary double.
function wp_kses( string $text, array $allowed_html ): string {
	unset( $allowed_html );
	return $text;
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress boundary double.
function is_multisite(): bool {
	return false;
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress boundary double.
function current_user_can( string $capability ): bool {
	return (bool) ( $GLOBALS['ran_booster_boundary_capabilities'][ $capability ] ?? false );
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress boundary double.
function admin_url( string $path = '' ): string {
	return 'https://example.test/wp-admin/' . ltrim( $path, '/' );
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress boundary double.
function network_admin_url( string $path = '' ): string {
	return 'https://example.test/wp-admin/network/' . ltrim( $path, '/' );
}
/** @param array<string, mixed> $args */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Isolated WordPress boundary double.
function wp_die( string $message, string $title, array $args ): never {
	unset( $title, $args );
	throw new LogicException( $message );
}
