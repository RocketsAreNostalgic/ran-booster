<?php

declare(strict_types=1);

namespace RAN\Tests\Secrets;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Secrets\EncryptedSecretsEnvelopeCodec;
use RAN\Secrets\PosixFilesystemProbe;
use RAN\Secrets\PosixLockedFile;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Secrets\SiteKeyStore;

#[CoversClass( PosixLockedFile::class )]
#[CoversClass( SecretsStorageUnavailable::class )]
final class PosixLockedFileTest extends TestCase {

	private string $root;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/ran-booster-posix-locked-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable native directory for POSIX helper tests.
		self::assertTrue( mkdir( $this->root, 0700 ) );
		$real = realpath( $this->root );
		self::assertIsString( $real );
		$this->root = $real;
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		InMemorySiteKeyStore::reset( $this->root );
		$this->remove_tree( $this->root );
	}

	/** @return array<string, array{string}> */
	public static function invalid_canonical_paths(): array {
		return array(
			'empty'            => array( '' ),
			'relative'         => array( 'private/ran-booster-store.json' ),
			'trailing slash'   => array( '/private/ran-booster-store.json/' ),
			'nul byte'         => array( "/private/ran-booster-store.json\0" ),
			'carriage return'  => array( "/private/a\rb/.ran-booster/0123456789abcdef/ran-booster-store.json" ),
			'line feed'        => array( "/private/a\nb/.ran-booster/0123456789abcdef/ran-booster-store.json" ),
			'double slash'     => array( '/private//.ran-booster/0123456789abcdef/ran-booster-store.json' ),
			'middle dotdot'    => array( '/private/../.ran-booster/0123456789abcdef/ran-booster-store.json' ),
			'trailing dotdot'  => array( '/private/.ran-booster/0123456789abcdef/..' ),
			'trailing dot'     => array( '/private/.ran-booster/0123456789abcdef/.' ),
			'middle dot'       => array( '/private/./.ran-booster/0123456789abcdef/ran-booster-store.json' ),
			'control char tab' => array( "/private/a\tb/ran-booster-store.json" ),
		);
	}

	#[DataProvider( 'invalid_canonical_paths' )]
	public function test_unified_path_validator_rejects_malformed_paths_across_probe_and_secrets_file( string $path ): void {
		self::assertFalse( PosixLockedFile::is_absolute_canonical_path( $path ) );
		self::assertFalse( ( new PosixFilesystemProbe() )->probe( $path ) );

		$secrets = new SecretsFile( $path, array(), null, new InMemorySiteKeyStore( $this->root ) );
		try {
			$secrets->assert_managed_storage_ready();
			self::fail( 'SecretsFile must reject every non-canonical path.' );
		} catch ( SecretsStorageUnavailable $failure ) {
			self::assertSame( SecretsStorageUnavailable::DIAGNOSTIC_ID, $failure->get_diagnostic_id() );
		}
	}

	public function test_unified_path_validator_accepts_hidden_managed_directory_paths(): void {
		self::assertTrue( PosixLockedFile::is_absolute_canonical_path( '/home/site/.ran-booster/0123456789abcdef/ran-booster-store.json' ) );
	}

	public function test_real_secrets_file_emits_typed_reasons_for_authentication_document_and_key_failures(): void {
		$path      = $this->root . '/ran-booster-store.json';
		$key_store = new InMemorySiteKeyStore( $this->root );
		$codec     = new EncryptedSecretsEnvelopeCodec();
		$secrets   = new SecretsFile( $path, array(), null, $key_store, $codec );

		// Seed a valid store, then tamper with ciphertext to trigger authentication failure.
		$secrets->save_credential(
			'alpha',
			'cred_one',
			array(
				'label'         => 'Alpha',
				'kind'          => 'token',
				'configuration' => array(),
			),
			'synthetic-token-value'
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Overwrite disposable fixture ciphertext to exercise typed authentication reason.
		self::assertNotFalse( file_put_contents( $path, 'corrupted-ciphertext' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Keep required 0600 mode so authentication fails rather than permission checks.
		self::assertTrue( chmod( $path, 0600 ) );
		try {
			$secrets->has_healthy_managed_storage();
			self::fail( 'Corrupted ciphertext must fail authentication.' );
		} catch ( SecretsStorageUnavailable $failure ) {
			self::assertSame( SecretsStorageUnavailable::REASON_AUTHENTICATION_FAILED, $failure->reason() );
		}

		// Validly encrypt non-canonical JSON to trigger typed document invalid reason.
		$key = $key_store->load( false );
		self::assertIsString( $key );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write validly encrypted non-canonical JSON to exercise typed document reason.
		self::assertNotFalse( file_put_contents( $path, $codec->encrypt( '{"schema_version":2,"credentials":{},"webhooks":{}}', $key ) ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Keep required 0600 mode.
		self::assertTrue( chmod( $path, 0600 ) );
		try {
			$secrets->has_healthy_managed_storage();
			self::fail( 'Non-canonical payload must fail with typed document reason.' );
		} catch ( SecretsStorageUnavailable $failure ) {
			self::assertSame( SecretsStorageUnavailable::REASON_DOCUMENT_INVALID, $failure->reason() );
		}

		// Throwing key store must emit typed key unavailable reason.
		$failing_keys       = new class() extends SiteKeyStore {
			public function load( bool $repair_autoload = true ): ?string {
				unset( $repair_autoload );
				throw new \RuntimeException( 'Key option corrupted.' );
			}
		};
		$broken_key_secrets = new SecretsFile( $path, array(), null, $failing_keys, $codec );
		try {
			$broken_key_secrets->has_healthy_managed_storage();
			self::fail( 'Failing key store must emit typed key unavailable reason.' );
		} catch ( SecretsStorageUnavailable $failure ) {
			self::assertSame( SecretsStorageUnavailable::REASON_KEY_UNAVAILABLE, $failure->reason() );
		}
	}

	public function test_resolve_loaded_wp_config_path_accepts_canonical_in_root_and_rejects_symlinks(): void {
		$wp_root = $this->root . '/wp';
		$config  = $wp_root . '/wp-config.php';
		$link    = $this->root . '/wp-config-link.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable WordPress root fixture.
		self::assertTrue( mkdir( $wp_root, 0700 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create disposable wp-config fixture.
		self::assertNotFalse( file_put_contents( $config, "<?php\n" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.symlink_symlink -- Verify symlinked wp-config.php entries are refused.
		self::assertTrue( symlink( $config, $link ) );

		self::assertSame( $config, PosixLockedFile::resolve_loaded_wp_config_path( $wp_root, array( $config ) ) );
		self::assertNull( PosixLockedFile::resolve_loaded_wp_config_path( $wp_root, array( $link ) ) );
		self::assertNull( PosixLockedFile::resolve_loaded_wp_config_path( $wp_root, array() ) );
	}

	public function test_resolve_loaded_wp_config_path_handles_parent_directory_and_multiple_loaded_configs(): void {
		$parent_root  = $this->root . '/site';
		$wp_root      = $parent_root . '/wordpress';
		$in_root      = $wp_root . '/wp-config.php';
		$above_root   = $parent_root . '/wp-config.php';
		$parent_check = $parent_root . '/wp-settings.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable parent/child WordPress topology.
		self::assertTrue( mkdir( $wp_root, 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create disposable parent wp-config.php.
		self::assertNotFalse( file_put_contents( $above_root, "<?php\n" ) );

		self::assertSame( $above_root, PosixLockedFile::resolve_loaded_wp_config_path( $wp_root, array( $above_root ) ) );

		// Multiple loaded wp-config.php files must be refused as ambiguous.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create disposable in-root wp-config.php.
		self::assertNotFalse( file_put_contents( $in_root, "<?php\n" ) );
		self::assertNull( PosixLockedFile::resolve_loaded_wp_config_path( $wp_root, array( $in_root, $above_root ) ) );

		// A parent directory containing wp-settings.php is not a supported above-root config location.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create wp-settings.php marker in parent directory.
		self::assertNotFalse( file_put_contents( $parent_check, "<?php\n" ) );
		self::assertNull( PosixLockedFile::resolve_loaded_wp_config_path( $wp_root, array( $above_root ) ) );
		self::assertSame( $in_root, PosixLockedFile::resolve_loaded_wp_config_path( $wp_root, array( $in_root ) ) );
	}

	public function test_write_all_handles_partial_writes_and_rejects_short_zero_overlength_and_false_writes(): void {
		$path = $this->root . '/write-all.txt';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open disposable file handle for write_all unit assertions.
		$handle = fopen( $path, 'w+b' );
		self::assertIsResource( $handle );
		try {
			$calls = 0;
			self::assertTrue(
				PosixLockedFile::write_all(
					$handle,
					'abcdef',
					static function ( mixed $stream, string $remaining ) use ( &$calls ): int|false {
						++$calls;
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write bounded 2-byte chunks to exercise short-write looping.
						return fwrite( $stream, substr( $remaining, 0, 2 ) );
					}
				)
			);
			self::assertSame( 3, $calls );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify all chunks were written intact.
			self::assertSame( 'abcdef', file_get_contents( $path ) );

			self::assertFalse( PosixLockedFile::write_all( $handle, 'payload', static fn (): int => 0 ) );
			self::assertFalse( PosixLockedFile::write_all( $handle, 'payload', static fn (): false => false ) );
			self::assertFalse( PosixLockedFile::write_all( $handle, 'abc', static fn (): int => 4 ) );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close disposable unit-test handle.
			fclose( $handle );
		}
	}

	public function test_read_bounded_handle_accepts_exact_max_and_rejects_over_max_or_size_mismatch(): void {
		$exact = $this->root . '/exact.txt';
		$over  = $this->root . '/over.txt';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create exact-boundary fixture bytes.
		self::assertNotFalse( file_put_contents( $exact, '12345' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create max+1 fixture bytes.
		self::assertNotFalse( file_put_contents( $over, '123456' ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open exact fixture handle.
		$exact_handle = fopen( $exact, 'rb' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open over-limit fixture handle.
		$over_handle = fopen( $over, 'rb' );
		self::assertIsResource( $exact_handle );
		self::assertIsResource( $over_handle );
		try {
			self::assertSame( '12345', PosixLockedFile::read_bounded_handle( $exact_handle, 5, 5 ) );
			rewind( $exact_handle );
			self::assertNull( PosixLockedFile::read_bounded_handle( $exact_handle, 5, 4 ) );
			self::assertNull( PosixLockedFile::read_bounded_handle( $over_handle, 5, 5 ) );
			rewind( $over_handle );
			self::assertNull( PosixLockedFile::read_bounded_handle( $over_handle, 5, 6 ) );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close disposable fixture handles.
			fclose( $exact_handle );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close disposable fixture handles.
			fclose( $over_handle );
		}
	}

	public function test_unlink_exact_refuses_nonzero_inode_mismatch_and_deletes_exact_match(): void {
		$target = $this->root . '/target.txt';
		$other  = $this->root . '/other.txt';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create two distinct inodes for mismatch testing.
		self::assertNotFalse( file_put_contents( $target, 'keep-me' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create second distinct inode.
		self::assertNotFalse( file_put_contents( $other, 'other' ) );

		$target_stat = lstat( $target );
		$other_stat  = lstat( $other );
		self::assertIsArray( $target_stat );
		self::assertIsArray( $other_stat );
		self::assertNotSame( $target_stat['ino'], $other_stat['ino'] );

		self::assertFalse( PosixLockedFile::unlink_exact( $target, $other_stat ) );
		self::assertFileExists( $target );

		self::assertTrue( PosixLockedFile::unlink_exact( $target, $target_stat ) );
		self::assertFileDoesNotExist( $target );
	}

	public function test_create_exclusive_temporary_refuses_symlinked_and_unwritable_directories(): void {
		$real_dir = $this->root . '/real-dir';
		$link_dir = $this->root . '/link-dir';
		$ro_dir   = $this->root . '/readonly-dir';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create real target directory for symlink check.
		self::assertTrue( mkdir( $real_dir, 0700 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.symlink_symlink -- Create symlinked directory to verify refusal.
		self::assertTrue( symlink( $real_dir, $link_dir ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create unwritable directory to verify refusal.
		self::assertTrue( mkdir( $ro_dir, 0500 ) );

		try {
			self::assertNull( PosixLockedFile::create_exclusive_temporary( $link_dir, '.tmp-' ) );
			self::assertNull( PosixLockedFile::create_exclusive_temporary( $ro_dir, '.tmp-' ) );
			self::assertSame( array( '.', '..' ), scandir( $real_dir ) );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore permissions so tearDown can clean up.
			chmod( $ro_dir, 0700 );
		}
	}

	public function test_has_symlink_component_and_unlink_exact_fail_closed_on_absent_paths_without_warnings(): void {
		$missing = $this->root . '/absent-leaf/ran-booster-store.json';
		self::assertTrue( PosixLockedFile::has_symlink_component( $missing ) );
		self::assertFalse(
			PosixLockedFile::unlink_exact(
				$missing,
				array(
					'dev'   => 1,
					'ino'   => 1,
					'mode'  => 0100600,
					'uid'   => (int) posix_geteuid(),
					'nlink' => 1,
				)
			)
		);
	}

	private function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native entries owned by this test.
			unlink( $path );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		$entries = scandir( $path );
		foreach ( false === $entries ? array() : $entries as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$this->remove_tree( $path . '/' . $entry );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native directories owned by this test.
		rmdir( $path );
	}
}
