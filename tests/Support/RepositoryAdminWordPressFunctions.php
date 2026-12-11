<?php
/**
 * PHP built-in function doubles scoped to RAN\Admin (native PHP functions cannot be overridden globally).
 *
 * WordPress functions in RAN\Admin fall back to the canonical global stubs in tests/Support/WordPressTestStubs.php.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Admin;

function get_temp_dir(): string {
	return $GLOBALS['ran_booster_repository_admin_temp_dir'] ?? rtrim( sys_get_temp_dir(), '/' ) . '/';
}

function is_uploaded_file( string $filename ): bool {
	return in_array( $filename, $GLOBALS['ran_booster_repository_admin_uploaded_files'] ?? array(), true );
}

function tempnam( string $directory, string $prefix ): string|false {
	$path = \tempnam( $directory, $prefix );
	$GLOBALS['ran_booster_repository_admin_temporary_files'][] = $path;

	return $path;
}

function file_get_contents( string $filename ): string|false {
	if ( array_key_exists( 'ran_booster_repository_admin_file_read', $GLOBALS ) ) {
		$read = $GLOBALS['ran_booster_repository_admin_file_read'];

		return is_callable( $read ) ? $read( $filename ) : false;
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test shim delegates to the native read used by the production boundary.
	return \file_get_contents( $filename );
}
