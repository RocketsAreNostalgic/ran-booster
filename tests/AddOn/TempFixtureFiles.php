<?php
/**
 * Temp filesystem helpers shared by AddOn test suites.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn;

use RuntimeException;

/** Isolated temp directory, file read/write, and recursive cleanup helpers for AddOn tests. */
final class TempFixtureFiles {

	public static function make_dir( string $path ): bool {
		if ( is_dir( $path ) ) {
			return true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated test fixture directory.
		return mkdir( $path, 0700, true );
	}

	public static function write_file( string $path, string $content ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated test fixture file.
		if ( false === file_put_contents( $path, $content ) ) {
			throw new RuntimeException( 'Could not write test fixture file.' );
		}
	}

	public static function read_file( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local source or fixture without executing it.
		$content = file_get_contents( $path );
		if ( false === $content ) {
			throw new RuntimeException( 'Could not read test fixture file.' );
		}

		return $content;
	}

	public static function remove_path( string $path ): bool {
		if ( is_link( $path ) || is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated test fixture cleanup.
			return unlink( $path );
		}
		if ( ! is_dir( $path ) ) {
			return true;
		}

		$entries = scandir( $path );
		foreach ( is_array( $entries ) ? array_diff( $entries, array( '.', '..' ) ) : array() as $entry ) {
			self::remove_path( $path . '/' . $entry );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated test fixture cleanup.
		return rmdir( $path );
	}
}
