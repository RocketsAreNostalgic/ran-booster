<?php
/**
 * Namespaced WordPress function doubles for WordPressPackageRemovalGateway unit tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\PackageRemoval;

use RAN\Tests\PackageRemoval\InstalledThemeFixture;

if ( ! defined( 'ABSPATH' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
	define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
}

/** @param array<array-key, string> $plugins */
function delete_plugins( array $plugins ): mixed {
	$GLOBALS['ran_booster_package_removal_gateway_events'][] = array( 'delete', $plugins );
	$result = $GLOBALS['ran_booster_package_removal_gateway_result'] ?? false;
	return $result instanceof \Throwable ? throw $result : $result;
}

function wp_clean_plugins_cache( bool $clear_update_cache = true ): void {
	$GLOBALS['ran_booster_package_removal_gateway_events'][] = array( 'clean', $clear_update_cache );
}

function get_site_transient( string $name ): mixed {
	$value = $GLOBALS['ran_booster_package_removal_transients'][ $name ] ?? false;
	return is_object( $value ) ? clone $value : $value;
}

function set_site_transient( string $name, mixed $value ): bool {
	if ( true === ( $GLOBALS['ran_booster_package_removal_transient_failure'] ?? false ) ) {
		return false;
	}
	$GLOBALS['ran_booster_package_removal_transients'][ $name ] = $value;
	return true;
}

/** @return array<string, array{Name: string}> */
function get_plugins(): array {
	return array( 'example/example.php' => array( 'Name' => 'Example' ) );
}

/** @return array<string, InstalledThemeFixture> */
function wp_get_themes(): array {
	return array( 'example' => new InstalledThemeFixture() );
}

function get_theme_root( string $stylesheet ): string {
	unset( $stylesheet );
	return WP_PLUGIN_DIR;
}

function wp_clean_themes_cache( bool $clear_update_cache = true ): void {
	$GLOBALS['ran_booster_package_removal_gateway_events'][] = array( 'clean_themes', $clear_update_cache );
}

function wp_get_theme( string $stylesheet ): InstalledThemeFixture {
	return $GLOBALS['ran_booster_cached_theme_targets'][ $stylesheet ] ??= new InstalledThemeFixture( $stylesheet );
}

function delete_theme( string $stylesheet ): mixed {
	$GLOBALS['ran_booster_package_removal_gateway_events'][] = array( 'delete_theme', $stylesheet );
	if ( $GLOBALS['ran_booster_theme_files_removed'] ?? false ) {
		$GLOBALS['ran_booster_removed_theme_targets'][ $stylesheet ] = true;
	}
	$result = $GLOBALS['ran_booster_package_removal_gateway_result'] ?? false;
	return $result instanceof \Throwable ? throw $result : $result;
}

/**
 * WordPress validate_file() for path-only checks: 0 valid, 1 traversal, 2 drive path.
 *
 * @param array<int, string> $allowed_files
 */
function validate_file( mixed $file, array $allowed_files = array() ): int {
	if ( ! is_scalar( $file ) || '' === $file ) {
		return 0;
	}
	$file = str_replace( '\\', '/', (string) $file );
	if ( '../' === $file || substr_count( $file, '../' ) > 1 || ( str_contains( $file, '../' ) && '../' !== substr( $file, -3 ) ) ) {
		return 1;
	}
	if ( array() !== $allowed_files && ! in_array( $file, $allowed_files, true ) ) {
		return 3;
	}
	return ':' === substr( $file, 1, 1 ) ? 2 : 0;
}
