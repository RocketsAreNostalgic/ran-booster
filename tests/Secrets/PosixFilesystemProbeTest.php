<?php
/**
 * Unit tests for PosixFilesystemProbe native POSIX storage verification.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Secrets;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Secrets\PosixFilesystemProbe;

/** Verifies POSIX permission, legacy leaf, symlink, candidate-shape, and handle-identity probe guards. */
final class PosixFilesystemProbeTest extends TestCase {

	private string $root     = '';
	private string $base_dir = '';

	#[Before]
	protected function set_up(): void {
		$this->root     = sys_get_temp_dir() . '/ran-booster-probe-' . bin2hex( random_bytes( 6 ) );
		$this->base_dir = $this->root . '/.ran-booster';
		$this->make_dir( $this->root );
	}

	#[After]
	protected function tear_down(): void {
		$this->remove_tree( $this->root );
	}

	public function test_proves_required_operations_without_creating_the_secrets_file(): void {
		$candidate = $this->base_dir . '/0123456789abcdef0123456789abcdef/ran-booster-store.json';

		self::assertTrue( ( new PosixFilesystemProbe() )->probe( $candidate ) );
		self::assertFileDoesNotExist( $candidate );
		self::assertDirectoryExists( dirname( $candidate ) );
		self::assertSame( 0700, fileperms( dirname( $candidate ) ) & 0777 );
		self::assertSame( array(), glob( dirname( $candidate ) . '/.probe-*' ) );
		foreach ( array( array( '.htaccess', 'Require all denied' ), array( 'index.php', '<?php' ) ) as [$stub, $needle] ) {
			$path = $this->base_dir . '/' . $stub;
			self::assertFileExists( $path );
			self::assertStringContainsString( $needle, $this->read_file( $path ) );
			self::assertSame( 0600, fileperms( $path ) & 0777 );
		}
	}

	public function test_accepts_legacy_16_hex_candidate_and_preserves_existing_deny_stubs(): void {
		$this->make_dir( $this->base_dir );
		$this->write_file( $this->base_dir . '/.htaccess', "# custom\nRequire all denied\n" );
		$this->write_file( $this->base_dir . '/index.php', "<?php // custom\n" );

		self::assertTrue( ( new PosixFilesystemProbe() )->probe( $this->base_dir . '/0123456789abcdef/ran-booster-store.json' ) );
		self::assertSame( "# custom\nRequire all denied\n", $this->read_file( $this->base_dir . '/.htaccess' ) );
		self::assertSame( "<?php // custom\n", $this->read_file( $this->base_dir . '/index.php' ) );
	}

	public function test_rejects_symlinked_deny_stub_inside_private_root(): void {
		$target = $this->root . '/outside-file';
		$this->make_dir( $this->base_dir );
		$this->write_file( $target, 'untouched' );
		self::assertTrue( symlink( $target, $this->base_dir . '/.htaccess' ) );

		self::assertFalse( ( new PosixFilesystemProbe() )->probe( $this->base_dir . '/0123456789abcdef0123456789abcdef/ran-booster-store.json' ) );
		self::assertSame( 'untouched', $this->read_file( $target ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_unverifiable_handle_identity_preserves_deny_stub_and_probe_entries(): void {
		self::assertFalse( function_exists( 'RAN\\Secrets\\fstat' ) );
		require __DIR__ . '/ZeroInodeStatFunctions.php';
		$GLOBALS['ran_booster_fixture_zero_handle_inode_only'] = true;

		$probe = new PosixFilesystemProbe();

		// Phase 1: zero handle inode on the first check preserves the newly created .htaccess entry.
		self::assertFalse( $probe->probe( $this->base_dir . '/0123456789abcdef/ran-booster-store.json' ) );
		self::assertFileExists( $this->base_dir . '/.htaccess' );
		self::assertFileDoesNotExist( $this->base_dir . '/index.php' );
		self::assertDirectoryDoesNotExist( $this->base_dir . '/0123456789abcdef' );

		// Phase 2: allowing 3 handle checks (both stubs + pre-flock probe) fails finalizer cleanup and preserves .probe-*.
		$finalizer_root = $this->root . '/finalizer';
		$finalizer_site = $finalizer_root . '/.ran-booster/0123456789abcdef';
		$this->make_dir( $finalizer_root );
		$GLOBALS['ran_booster_fixture_handle_checks_before_zero_inode'] = 3;
		self::assertFalse( $probe->probe( $finalizer_site . '/ran-booster-store.json' ) );
		$entries = glob( $finalizer_site . '/.probe-*' );
		self::assertIsArray( $entries );
		self::assertCount( 1, $entries );
		self::assertFileExists( $entries[0] );
		self::assertFileDoesNotExist( $finalizer_site . '/ran-booster-store.json' );
	}

	public function test_rejects_invalid_candidate_shapes_before_creating_private_directories(): void {
		$probe = new PosixFilesystemProbe();

		self::assertFalse( $probe->probe( $this->root . '/ran-booster-store.json' ) );
		self::assertFalse( $probe->probe( $this->base_dir . '/0123456789abcdef/secrets.json' ) );
		self::assertDirectoryDoesNotExist( $this->base_dir );
	}

	public function test_rejects_an_unsafe_existing_private_directory_without_changing_its_contents(): void {
		$sentinel  = $this->base_dir . '/operator-owned-canary';
		$candidate = $this->base_dir . '/0123456789abcdef/ran-booster-store.json';
		$this->make_dir( $this->base_dir );
		$this->write_file( $sentinel, 'operator-owned-content' );
		$this->set_mode( $this->base_dir, 0770 );

		self::assertFalse( ( new PosixFilesystemProbe() )->probe( $candidate ) );
		self::assertSame( 'operator-owned-content', $this->read_file( $sentinel ) );
		self::assertDirectoryDoesNotExist( dirname( $candidate ) );
		self::assertFileDoesNotExist( $candidate );
	}

	private function make_dir( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable native directory topology for filesystem/security fixtures.
		self::assertTrue( mkdir( $path, 0700 ) );
	}

	private function write_file( string $path, string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $path, $contents ) );
	}

	private function read_file( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture bytes for boundary assertions without WordPress filesystem indirection.
		$contents = file_get_contents( $path );
		self::assertIsString( $contents );

		return $contents;
	}

	private function set_mode( string $path, int $mode ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by private-path security assertions and fixture cleanup.
		self::assertTrue( chmod( $path, $mode ) );
	}

	private function remove_tree( string $path ): void {
		if ( '' === $path || ! ( is_link( $path ) || file_exists( $path ) ) ) {
			return;
		}
		if ( is_link( $path ) || is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
			self::assertTrue( unlink( $path ) );
			return;
		}
		$this->set_mode( $path, 0700 );
		$entries = scandir( $path );
		self::assertIsArray( $entries );
		foreach ( array_diff( $entries, array( '.', '..' ) ) as $entry ) {
			$this->remove_tree( $path . '/' . $entry );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		self::assertTrue( rmdir( $path ) );
	}
}
