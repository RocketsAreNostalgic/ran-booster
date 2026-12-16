<?php
/**
 * Native filesystem failure and warning-suppression tests for encrypted secrets storage.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Secrets;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Secrets\EncryptedSecretsEnvelopeCodec;
use RAN\Secrets\EncryptedSecretsStore;
use RAN\Secrets\PosixLockedFile;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;

final class SecretsFileStatFailureTest extends TestCase {
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_failed_stat_rejects_existing_file_without_array_offset_warning(): void {
		require __DIR__ . '/FailedStatFunctions.php';

		$path = tempnam( sys_get_temp_dir(), 'ran-booster-stat-' );
		self::assertIsString( $path );
		self::assertFileExists( $path );

		$warnings = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Regression captures native warnings to ensure failed stat is handled cleanly.
		set_error_handler(
			static function ( int $severity, string $message ) use ( &$warnings ): bool {
				$warnings[] = array( $severity, $message );
				return true;
			}
		);
		try {
			try {
				EncryptedSecretsStore::has_file_at( $path );
				self::fail( 'An unverified secrets file must be rejected.' );
			} catch ( SecretsStorageUnavailable $failure ) {
				self::assertSame( 'Refusing to use an invalid encrypted Booster secrets file.', $failure->getMessage() );
			}
		} finally {
			restore_error_handler();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
			unlink( $path );
		}

		self::assertSame( array(), $warnings, 'A failed stat must be handled before reading its array offsets.' );
	}

	public function test_replace_ciphertext_never_falls_back_to_system_temp_directory(): void {
		$before = glob( sys_get_temp_dir() . '/.ran-booster-*' );
		$before = is_array( $before ) ? $before : array();

		$missing = sys_get_temp_dir() . '/ran-booster-missing-' . bin2hex( random_bytes( 8 ) ) . '/secrets.json';

		try {
			EncryptedSecretsStore::replace_ciphertext_at(
				$missing,
				'ciphertext',
				static fn (): bool => false,
				static fn (): false => false,
				static fn (): bool => false,
				static fn (): ?int => null
			);
			self::fail( 'replace_ciphertext_at() must fail when the private directory does not exist.' );
		} catch ( SecretsStorageUnavailable $failure ) {
			self::assertSame( 'Could not create a temporary encrypted Booster secrets file.', $failure->getMessage() );
		}

		$after = glob( sys_get_temp_dir() . '/.ran-booster-*' );
		$after = is_array( $after ) ? $after : array();
		self::assertSame( $before, $after );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_zero_inode_is_rejected_in_handle_and_delete_identity_checks(): void {
		require __DIR__ . '/ZeroInodeStatFunctions.php';

		$path = tempnam( sys_get_temp_dir(), 'ran-booster-zero-ino-' );
		self::assertIsString( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set private mode required by SecretsFile identity checks.
		self::assertTrue( chmod( $path, 0600 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Acquire native handle to test assert_handle_matches_path against zero-inode stats.
		$handle = fopen( $path, 'r+b' );
		self::assertIsResource( $handle );

		$stat = \lstat( $path );
		self::assertIsArray( $stat );

		try {
			try {
				EncryptedSecretsStore::assert_handle_matches_path( $handle, $path, 'secrets lock' );
				self::fail( 'assert_handle_matches_path() must reject zero-inode file stats.' );
			} catch ( SecretsStorageUnavailable $failure ) {
				self::assertSame( 'Refusing to use an invalid encrypted Booster secrets lock.', $failure->getMessage() );
			}

			$expected = array(
				'dev'   => (int) $stat['dev'],
				'ino'   => 0,
				'mode'  => (int) $stat['mode'],
				'uid'   => (int) $stat['uid'],
				'nlink' => (int) $stat['nlink'],
			);
			self::assertFalse( PosixLockedFile::unlink_exact( $path, $expected ) );
			self::assertFileExists( $path );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close disposable handle opened by test.
			fclose( $handle );
			if ( is_file( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable file owned by this test.
				unlink( $path );
			}
		}
	}

	#[DataProvider( 'silenced_io_failure_cases' )]
	public function test_native_secrets_io_failures_stay_silent_and_pathless( string $mode, string $expected_reason, string $expected_message ): void {
		if ( 'fopen' === $mode && function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			self::markTestSkipped( 'Root processes bypass 0000 read permissions on fopen().' );
		}

		$root = realpath( sys_get_temp_dir() );
		self::assertIsString( $root );
		$directory = $root . '/ran-booster-io-warn-' . bin2hex( random_bytes( 8 ) );
		$path      = $directory . '/secrets.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable directory owned by this test.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$profile = array(
			'label'         => 'Fixture',
			'kind'          => 'classic',
			'configuration' => array(),
		);
		$secrets = 'fopen' === $mode
			? SecretsFileTestFactory::create( $path, array(), ShippedSecretPolicyCatalog::create() )
			: new class( $path, array(), ShippedSecretPolicyCatalog::create(), SecretsFileTestFactory::key_store( $path ), new EncryptedSecretsEnvelopeCodec() ) extends SecretsFile {
				protected function replace_file( string $source, string $destination ): bool {
					if ( is_file( $source ) ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Simulate a raced temporary file removal right before native rename().
						unlink( $source );
					}
					return parent::replace_file( $source, $destination );
				}
			};
		if ( 'fopen' === $mode ) {
			$secrets->save_credential( 'gh', 'readable_fixture', $profile, 'fopen-warning-secret-canary' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Force fopen('rb') to fail with EACCES on the disposable fixture.
			self::assertTrue( chmod( $path, 0000 ) );
		}

		$warnings = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Capture unsilenced native warnings while letting @-silenced calls pass cleanly.
		set_error_handler(
			static function ( int $severity, string $message ) use ( &$warnings ): bool {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Read-only mask check inside test error handler distinguishes @-silenced calls from unsilenced warnings.
				if ( 0 !== ( error_reporting() & $severity ) ) {
					$warnings[] = array( $severity, $message );
				}
				return true;
			}
		);
		try {
			try {
				if ( 'fopen' === $mode ) {
					$secrets->credential_profiles( 'gh' );
				} else {
					$secrets->save_credential( 'gh', 'rename_failure', $profile, 'rename-warning-secret-canary' );
				}
				self::fail( 'Failed ' . $mode . '() must fail closed.' );
			} catch ( SecretsStorageUnavailable $failure ) {
				self::assertSame( $expected_reason, $failure->reason() );
				self::assertSame( $expected_message, $failure->getMessage() );
				self::assertStringNotContainsString( $path, $failure->getMessage() );
				self::assertStringNotContainsString( $directory, $failure->getMessage() );
			}
		} finally {
			restore_error_handler();
			foreach ( array( $path, $path . '.lock' ) as $file ) {
				if ( is_file( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore permissions before removing the disposable fixture.
					chmod( $file, 0600 );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable file owned by this test.
					unlink( $file );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable directory owned by this test.
			rmdir( $directory );
			InMemorySiteKeyStore::reset( $path );
		}

		self::assertSame( array(), $warnings, 'Failed ' . $mode . '() must not emit an unsilenced warning containing private paths.' );
	}

	/** @return iterable<string, array{string, string, string}> */
	public static function silenced_io_failure_cases(): iterable {
		yield 'unreadable fopen' => array( 'fopen', SecretsStorageUnavailable::REASON_FILE_UNUSABLE, 'The encrypted Booster secrets file is not readable.' );
		yield 'raced rename' => array( 'rename', SecretsStorageUnavailable::REASON_GENERIC, 'Could not replace the encrypted Booster secrets file.' );
	}
}
