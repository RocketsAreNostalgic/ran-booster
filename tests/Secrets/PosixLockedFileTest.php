<?php
/**
 * Unit tests for local POSIX path, inode-identity, and bounded I/O custody helpers.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Secrets;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Secrets\EncryptedSecretsEnvelopeCodec;
use RAN\Secrets\PosixFilesystemProbe;
use RAN\Secrets\PosixLockedFile;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Secrets\SiteKeyStore;
use RAN\Tests\Support\AssertsExceptions;

#[CoversClass( PosixLockedFile::class )]
#[CoversClass( SecretsStorageUnavailable::class )]
final class PosixLockedFileTest extends TestCase {

	use AssertsExceptions;

	private string $root;

	#[Before]
	protected function set_up(): void {
		$this->root = sys_get_temp_dir() . '/ran-booster-posix-locked-' . bin2hex( random_bytes( 8 ) );
		self::make_dir( $this->root );
		$real = realpath( $this->root );
		self::assertIsString( $real );
		$this->root = $real;
	}

	#[After]
	protected function tear_down(): void {
		InMemorySiteKeyStore::reset( $this->root );
		self::remove_tree( $this->root );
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
		$failure = self::assert_throws( SecretsStorageUnavailable::class, static fn () => $secrets->assert_managed_storage_ready(), 'SecretsFile must reject every non-canonical path.' );
		self::assertNotSame( '', $failure->reason() );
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
		self::write_bytes( $path, 'corrupted-ciphertext', 0600 );
		self::assert_unhealthy_reason( $secrets, SecretsStorageUnavailable::REASON_AUTHENTICATION_FAILED, 'Corrupted ciphertext must fail authentication.' );

		// Validly encrypt non-canonical JSON to trigger typed document invalid reason.
		$key = $key_store->load( false );
		self::assertIsString( $key );
		self::write_bytes( $path, $codec->encrypt( '{"schema_version":2,"credentials":{},"webhooks":{}}', $key ), 0600 );
		self::assert_unhealthy_reason( $secrets, SecretsStorageUnavailable::REASON_DOCUMENT_INVALID, 'Non-canonical payload must fail with typed document reason.' );

		// Throwing key store must emit typed key unavailable reason.
		$failing_keys = new class() extends SiteKeyStore {
			public function load( bool $repair_autoload = true ): ?string {
				unset( $repair_autoload );
				throw new \RuntimeException( 'Key option corrupted.' );
			}
		};
		self::assert_unhealthy_reason( new SecretsFile( $path, array(), null, $failing_keys, $codec ), SecretsStorageUnavailable::REASON_KEY_UNAVAILABLE, 'Failing key store must emit typed key unavailable reason.' );
	}

	public function test_resolve_loaded_wp_config_path_accepts_canonical_in_root_and_rejects_symlinks(): void {
		$wp_root         = self::make_dir( $this->root . '/wp' );
		$config          = self::write_bytes( $wp_root . '/wp-config.php', "<?php\n" );
		$above_root_link = self::make_symlink( $config, $this->root . '/wp-config.php' );
		$linked_wp_root  = self::make_dir( $this->root . '/wp-linked' );
		$in_root_link    = self::make_symlink( $config, $linked_wp_root . '/wp-config.php' );
		$wp_root_alias   = self::make_symlink( $wp_root, $this->root . '/wp-alias' );

		self::assertSame( $config, PosixLockedFile::resolve_loaded_wp_config_path( $wp_root, array( $config ) ) );
		self::assertNull( PosixLockedFile::resolve_loaded_wp_config_path( $wp_root, array( $above_root_link ) ) );
		self::assertNull( PosixLockedFile::resolve_loaded_wp_config_path( $linked_wp_root, array( $in_root_link ) ) );
		self::assertNull( PosixLockedFile::resolve_loaded_wp_config_path( $wp_root, array( $wp_root_alias . '/wp-config.php' ) ) );
		self::assertNull( PosixLockedFile::resolve_loaded_wp_config_path( $wp_root, array() ) );
	}

	public function test_resolve_loaded_wp_config_path_handles_parent_directory_and_multiple_loaded_configs(): void {
		$parent_root = $this->root . '/site';
		$wp_root     = self::make_dir( $parent_root . '/wordpress', 0700, true );
		$above_root  = self::write_bytes( $parent_root . '/wp-config.php', "<?php\n" );

		self::assertSame( $above_root, PosixLockedFile::resolve_loaded_wp_config_path( $wp_root, array( $above_root ) ) );

		// Multiple loaded wp-config.php files must be refused as ambiguous.
		$in_root = self::write_bytes( $wp_root . '/wp-config.php', "<?php\n" );
		self::assertNull( PosixLockedFile::resolve_loaded_wp_config_path( $wp_root, array( $in_root, $above_root ) ) );

		// A parent directory containing wp-settings.php is not a supported above-root config location.
		self::write_bytes( $parent_root . '/wp-settings.php', "<?php\n" );
		self::assertNull( PosixLockedFile::resolve_loaded_wp_config_path( $wp_root, array( $above_root ) ) );
		self::assertSame( $in_root, PosixLockedFile::resolve_loaded_wp_config_path( $wp_root, array( $in_root ) ) );
	}

	public function test_write_all_handles_partial_writes_and_rejects_short_zero_overlength_and_false_writes(): void {
		$path   = $this->root . '/write-all.txt';
		$handle = self::open_handle( $path, 'w+b' );
		try {
			$calls  = 0;
			$writer = static function ( mixed $stream, string $remaining ) use ( &$calls ): int|false {
				++$calls;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write bounded 2-byte chunks to exercise short-write looping.
				return fwrite( $stream, substr( $remaining, 0, 2 ) );
			};
			self::assertTrue( PosixLockedFile::write_all( $handle, 'abcdef', $writer ) );
			self::assertSame( 3, $calls );
			self::assertStringEqualsFile( $path, 'abcdef' );

			self::assertFalse( PosixLockedFile::write_all( $handle, 'payload', static fn (): int => 0 ) );
			self::assertFalse( PosixLockedFile::write_all( $handle, 'payload', static fn (): false => false ) );
			self::assertFalse( PosixLockedFile::write_all( $handle, 'abc', static fn (): int => 4 ) );
		} finally {
			self::close_handle( $handle );
		}
	}

	public function test_read_bounded_handle_accepts_exact_max_and_rejects_over_max_or_size_mismatch(): void {
		$exact_handle = self::open_handle( self::write_bytes( $this->root . '/exact.txt', '12345' ), 'rb' );
		$over_handle  = self::open_handle( self::write_bytes( $this->root . '/over.txt', '123456' ), 'rb' );
		try {
			self::assertSame( '12345', PosixLockedFile::read_bounded_handle( $exact_handle, 5, 5 ) );
			rewind( $exact_handle );
			self::assertNull( PosixLockedFile::read_bounded_handle( $exact_handle, 5, 4 ) );
			self::assertNull( PosixLockedFile::read_bounded_handle( $over_handle, 5, 5 ) );
			rewind( $over_handle );
			self::assertNull( PosixLockedFile::read_bounded_handle( $over_handle, 5, 6 ) );
		} finally {
			self::close_handle( $exact_handle );
			self::close_handle( $over_handle );
		}
	}

	public function test_unlink_exact_refuses_nonzero_inode_mismatch_and_deletes_exact_match(): void {
		$target      = self::write_bytes( $this->root . '/target.txt', 'keep-me' );
		$other       = self::write_bytes( $this->root . '/other.txt', 'other' );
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
		$real_dir = self::make_dir( $this->root . '/real-dir' );
		$link_dir = self::make_symlink( $real_dir, $this->root . '/link-dir' );
		$ro_dir   = self::make_dir( $this->root . '/readonly-dir', 0500 );

		try {
			self::assertNull( PosixLockedFile::create_exclusive_temporary( $link_dir, '.tmp-' ) );
			self::assertNull( PosixLockedFile::create_exclusive_temporary( $ro_dir, '.tmp-' ) );
			self::assertSame( array( '.', '..' ), scandir( $real_dir ) );
		} finally {
			self::set_mode( $ro_dir, 0700 );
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

	private static function assert_unhealthy_reason( SecretsFile $secrets, string $expected_reason, string $message ): void {
		$failure = self::assert_throws( SecretsStorageUnavailable::class, static fn () => $secrets->has_healthy_managed_storage(), $message );
		self::assertSame( $expected_reason, $failure->reason() );
	}

	private static function make_dir( string $path, int $mode = 0700, bool $recursive = false ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable native fixture directory.
		self::assertTrue( mkdir( $path, $mode, $recursive ) );
		return $path;
	}

	private static function write_bytes( string $path, string $bytes, ?int $mode = null ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write disposable native fixture bytes.
		self::assertNotFalse( file_put_contents( $path, $bytes ) );
		if ( null !== $mode ) {
			self::set_mode( $path, $mode );
		}
		return $path;
	}

	private static function set_mode( string $path, int $mode ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permissions on disposable fixture path.
		self::assertTrue( chmod( $path, $mode ) );
	}

	private static function make_symlink( string $target, string $link ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.symlink_symlink -- Create disposable symlink fixture to exercise symlink refusal.
		self::assertTrue( symlink( $target, $link ) );
		return $link;
	}

	/** @return resource */
	private static function open_handle( string $path, string $mode ): mixed {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open disposable native fixture handle.
		$handle = fopen( $path, $mode );
		self::assertIsResource( $handle );

		return $handle;
	}

	/** @param resource $handle */
	private static function close_handle( mixed $handle ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close disposable native fixture handle.
		self::assertTrue( fclose( $handle ) );
	}

	private static function remove_tree( string $path ): void {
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
				self::remove_tree( $path . '/' . $entry );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native directories owned by this test.
		rmdir( $path );
	}
}
