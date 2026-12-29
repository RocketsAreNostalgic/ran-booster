<?php
/**
 * Shared PHPUnit temporary-directory creation and recursive teardown helper.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Support;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\After;

/** Creates isolated temporary directories for tests and tears them down safely after each test. */
trait TempDirectoryTrait {

	/** @var list<string> */
	private array $tracked_temp_paths = array();

	#[After]
	protected function cleanup_temp_dirs(): void {
		$paths                    = array_reverse( $this->tracked_temp_paths );
		$this->tracked_temp_paths = array();

		foreach ( $paths as $path ) {
			self::remove_tree( $path );
		}
	}

	protected function make_temp_dir( string $prefix = 'ran-booster-test-', int $mode = 0700 ): string {
		$base = realpath( sys_get_temp_dir() );
		$root = ( false === $base ? sys_get_temp_dir() : $base ) . '/' . $prefix . bin2hex( random_bytes( 8 ) );
		self::make_dir( $root, $mode );
		$this->tracked_temp_paths[] = $root;

		return $root;
	}

	protected function track_temp_path( string $path ): string {
		$this->tracked_temp_paths[] = $path;

		return $path;
	}

	protected static function make_dir( string $path, int $mode = 0700 ): string {
		if ( ! is_dir( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the isolated native directory topology owned by this test fixture.
			Assert::assertTrue( mkdir( $path, $mode, true ) );
		}

		return $path;
	}

	protected static function remove_tree( string $path ): void {
		if ( '' === $path || ( ! is_link( $path ) && ! file_exists( $path ) ) ) {
			return;
		}
		if ( is_link( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable fixture symlink without following its target.
			Assert::assertTrue( unlink( $path ) );
			return;
		}
		if ( ! is_dir( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore write permission before removing a read-only fixture file.
			Assert::assertTrue( chmod( $path, 0600 ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable fixture file owned by this test.
			Assert::assertTrue( unlink( $path ) );
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore directory traversal and write bits so read-only fixture trees can be removed.
		Assert::assertTrue( chmod( $path, 0700 ) );
		$entries = scandir( $path );
		Assert::assertIsArray( $entries );
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			self::remove_tree( $path . '/' . $entry );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable fixture directory after emptying it.
		Assert::assertTrue( rmdir( $path ) );
	}
}
