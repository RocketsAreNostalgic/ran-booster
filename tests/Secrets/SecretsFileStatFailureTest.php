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
		$secrets = match ( $mode ) {
			'fopen'             => SecretsFileTestFactory::create( $path, array(), ShippedSecretPolicyCatalog::create() ),
			'lstat_missing_dir' => SecretsFileTestFactory::create( $directory . '/missing/secrets.json', array(), ShippedSecretPolicyCatalog::create() ),
			default             => new class( $path, array(), ShippedSecretPolicyCatalog::create(), SecretsFileTestFactory::key_store( $path ), new EncryptedSecretsEnvelopeCodec() ) extends SecretsFile {
				protected function replace_file( string $source, string $destination ): bool {
					if ( is_file( $source ) ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Simulate a raced temporary file removal right before native rename().
						unlink( $source );
					}
					return parent::replace_file( $source, $destination );
				}
			},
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
				} elseif ( 'lstat_missing_dir' === $mode ) {
					$secrets->assert_managed_storage_ready();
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
		yield 'missing directory lstat' => array( 'lstat_missing_dir', SecretsStorageUnavailable::REASON_GENERIC, 'The encrypted Booster secrets directory is not secure and writable.' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_posix_locked_file_raced_lstat_and_fopen_stay_silent(): void {
		require __DIR__ . '/WarningOnFailureFsFunctions.php';

		$directory = $this->create_private_temp_dir( 'ran-booster-posix-warn-' );
		$path      = $directory . '/target.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create disposable fixture file for handle_matches_path().
		self::assertNotFalse( file_put_contents( $path, '{}' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Match private 0600 file permissions.
		self::assertTrue( chmod( $path, 0600 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open disposable native handle for handle_matches_path().
		$handle = fopen( $path, 'rb' );
		self::assertIsResource( $handle );

		try {
			$lstat_result = $this->run_with_fs_warning_fault(
				array(
					'op'    => 'lstat',
					'exact' => $path,
				),
				1,
				static fn (): bool => PosixLockedFile::handle_matches_path( $handle, $path )
			);
			self::assertFalse( $lstat_result );

			$fopen_result = $this->run_with_fs_warning_fault(
				array(
					'op'     => 'fopen',
					'needle' => '.ran-booster-',
					'mode'   => 'x+b',
				),
				8,
				static fn (): ?array => PosixLockedFile::create_exclusive_temporary( $directory, '.ran-booster-' )
			);
			self::assertNull( $fopen_result );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close disposable fixture handle.
			fclose( $handle );
			$this->remove_temp_dir( $directory );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_encrypted_secrets_store_raced_lstat_unlink_and_fileperms_stay_silent(): void {
		require __DIR__ . '/WarningOnFailureFsFunctions.php';

		$directory = $this->create_private_temp_dir( 'ran-booster-store-warn-' );
		$path      = $directory . '/secrets.json';
		$profile   = array(
			'label'         => 'Fixture',
			'kind'          => 'classic',
			'configuration' => array(),
		);

		try {
			// 1. has_file_at() @lstat failure.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed disposable file for has_file_at() warning test.
			self::assertNotFalse( file_put_contents( $path, '{}' ) );
			$this->assert_fault_throws_silently(
				array(
					'op'    => 'lstat',
					'exact' => $path,
				),
				1,
				static function () use ( $path ): void {
					EncryptedSecretsStore::has_file_at( $path );
				},
				SecretsStorageUnavailable::REASON_FILE_UNUSABLE,
				'Refusing to use an invalid encrypted Booster secrets file.',
				$directory
			);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Reset disposable fixture between subcases.
			unlink( $path );

			// 2. replace_ciphertext_at() finally-block @unlink failure.
			$this->assert_fault_throws_silently(
				array(
					'op'     => 'unlink',
					'needle' => '.ran-booster-',
					'limit'  => 1,
				),
				1,
				static function () use ( $path ): void {
					EncryptedSecretsStore::replace_ciphertext_at(
						$path,
						'ciphertext',
						static function ( string $file, int $mode ): bool {
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Apply required 0600 permissions to temporary fixture.
							return chmod( $file, $mode );
						},
						static function ( mixed $stream, string $bytes ): int|false {
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write fixture bytes to temporary stream.
							return fwrite( $stream, $bytes );
						},
						static fn (): bool => false,
						static fn (): ?int => function_exists( 'posix_geteuid' ) ? posix_geteuid() : null
					);
				},
				SecretsStorageUnavailable::REASON_GENERIC,
				'Could not replace the encrypted Booster secrets file.',
				$directory
			);

			// 3. restore_previous_ciphertext() @lstat and @unlink failures on first-write rollback.
			foreach (
				array(
					'restore lstat'  => array(
						'op'    => 'lstat',
						'exact' => $path,
						'skip'  => 1,
						'limit' => 1,
					),
					'restore unlink' => array(
						'op'    => 'unlink',
						'exact' => $path,
						'limit' => 1,
					),
				) as $fault_config
			) {
				$rollback_dir          = $this->create_private_temp_dir( 'ran-booster-rollback-warn-' );
				$rollback_path         = $rollback_dir . '/secrets.json';
				$fault_config['exact'] = $rollback_path;
				try {
					$on_after_replace = static function () use ( $fault_config ): void {
						$GLOBALS['ran_booster_fs_warn_fault'] = $fault_config;
					};
					$rollback_secrets = new class( $rollback_path, array(), ShippedSecretPolicyCatalog::create(), SecretsFileTestFactory::key_store( $rollback_path ), new EncryptedSecretsEnvelopeCodec(), $on_after_replace ) extends SecretsFile {
						private \Closure $on_after_replace;

						/** @param array<string, mixed> $constants */
						public function __construct(
							string $path,
							array $constants,
							\RAN\RepositoryProvider\ProviderSecretPolicyCatalog $policies,
							\RAN\Secrets\SiteKeyStore $key_store,
							EncryptedSecretsEnvelopeCodec $codec,
							\Closure $on_after_replace
						) {
							$this->on_after_replace = $on_after_replace;
							parent::__construct( $path, $constants, $policies, $key_store, $codec );
						}

						protected function replace_file( string $source, string $destination ): bool {
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Tamper with temporary bytes so post-write authentication triggers rollback.
							file_put_contents( $source, 'corrupted-ciphertext' );
							$replaced = parent::replace_file( $source, $destination );
							if ( $replaced ) {
								( $this->on_after_replace )();
							}
							return $replaced;
						}
					};
					$this->assert_fault_throws_silently(
						null,
						1,
						static function () use ( $rollback_secrets, $profile ): void {
							$rollback_secrets->save_credential( 'gh', 'rollback_fixture', $profile, 'rollback-warning-secret-canary' );
						},
						SecretsStorageUnavailable::REASON_GENERIC,
						'The failed Booster secrets update could not restore the previous encrypted file.',
						$rollback_dir
					);
				} finally {
					InMemorySiteKeyStore::reset( $rollback_path );
					$this->remove_temp_dir( $rollback_dir );
				}
			}

			// 4. has_managed_material() @lstat on lock (both checks) + secure_existing_file() @fileperms (both checks) + deletable_file_stat() @lstat.
			$secrets = SecretsFileTestFactory::create( $path, array(), ShippedSecretPolicyCatalog::create() );
			$secrets->save_credential( 'gh', 'seeded_fixture', $profile, 'seeded-warning-secret-canary' );

			$this->assert_fault_throws_silently(
				array(
					'op'    => 'lstat',
					'exact' => $path . '.lock',
				),
				2,
				static function () use ( $secrets ): void {
					$secrets->has_healthy_managed_storage();
				},
				SecretsStorageUnavailable::REASON_LOCK_MISSING,
				'The encrypted Booster secrets store is missing its lock.',
				$directory
			);

			$this->assert_fault_throws_silently(
				array(
					'op'    => 'fileperms',
					'exact' => $path,
				),
				2,
				static function () use ( $secrets ): void {
					$secrets->verify_and_secure();
				},
				SecretsStorageUnavailable::REASON_FILE_UNUSABLE,
				'Could not secure the encrypted Booster secrets file.',
				$directory
			);

			// Orphan the ciphertext by clearing the in-memory site key, then fault deletable_file_stat() @lstat.
			InMemorySiteKeyStore::reset( $path );
			$this->assert_fault_throws_silently(
				array(
					'op'    => 'lstat',
					'exact' => $path,
					'skip'  => 2,
					'limit' => 1,
				),
				1,
				static function () use ( $secrets, $path ): void {
					$secrets->can_reset_orphaned_ciphertext_at( $path );
				},
				SecretsStorageUnavailable::REASON_FILE_UNUSABLE,
				'Refusing to remove an invalid encrypted Booster secrets file.',
				$directory
			);
		} finally {
			unset( $GLOBALS['ran_booster_fs_warn_fault'], $GLOBALS['ran_booster_fs_warn_hits'] );
			InMemorySiteKeyStore::reset( $path );
			$this->remove_temp_dir( $directory );
		}
	}

	/**
	 * @template TResult
	 * @param array<string, mixed>|null $fault
	 * @param callable(): TResult       $operation
	 * @return TResult
	 */
	private function run_with_fs_warning_fault( ?array $fault, int $expected_hits, callable $operation ): mixed {
		$GLOBALS['ran_booster_fs_warn_fault'] = $fault;
		$GLOBALS['ran_booster_fs_warn_hits']  = 0;
		$unsilenced                           = array();
		$silenced                             = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Capture unsilenced and @-silenced native warnings separately to prove suppression.
		set_error_handler(
			static function ( int $severity, string $message ) use ( &$unsilenced, &$silenced ): bool {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Read-only mask check distinguishes @-silenced calls from unsilenced warnings.
				if ( 0 !== ( error_reporting() & $severity ) ) {
					$unsilenced[] = array( $severity, $message );
				} else {
					$silenced[] = array( $severity, $message );
				}
				return true;
			}
		);
		try {
			$result = $operation();
		} finally {
			restore_error_handler();
			$hits = $GLOBALS['ran_booster_fs_warn_hits'] ?? 0;
			unset( $GLOBALS['ran_booster_fs_warn_fault'], $GLOBALS['ran_booster_fs_warn_hits'] );
		}

		self::assertSame( $expected_hits, $hits, 'Expected configured filesystem fault to execute.' );
		self::assertSame( array(), $unsilenced, 'Silenced filesystem call must not emit unsilenced warnings.' );
		self::assertGreaterThanOrEqual( $expected_hits, count( $silenced ), 'Fault shim must trigger genuine native warnings under @ suppression.' );

		return $result;
	}

	/**
	 * @param array<string, mixed>|null $fault
	 * @param callable(): void          $operation
	 */
	private function assert_fault_throws_silently(
		?array $fault,
		int $expected_hits,
		callable $operation,
		string $expected_reason,
		string $expected_message,
		string $private_directory
	): void {
		$caught = $this->run_with_fs_warning_fault(
			$fault,
			$expected_hits,
			static function () use ( $operation ): ?SecretsStorageUnavailable {
				try {
					$operation();
				} catch ( SecretsStorageUnavailable $failure ) {
					return $failure;
				}
				return null;
			}
		);
		self::assertInstanceOf( SecretsStorageUnavailable::class, $caught );
		self::assertSame( $expected_reason, $caught->reason() );
		self::assertSame( $expected_message, $caught->getMessage() );
		self::assertStringNotContainsString( $private_directory, $caught->getMessage() );
	}

	private function create_private_temp_dir( string $prefix ): string {
		$root = realpath( sys_get_temp_dir() );
		self::assertIsString( $root );
		$directory = $root . '/' . $prefix . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable 0700 directory owned by this test.
		self::assertTrue( mkdir( $directory, 0700 ) );

		return $directory;
	}

	private function remove_temp_dir( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			return;
		}
		$entries = scandir( $directory );
		foreach ( false === $entries ? array() : $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$entry_path = $directory . '/' . $entry;
			if ( is_file( $entry_path ) || is_link( $entry_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore permissions before removing disposable fixture entry.
				chmod( $entry_path, 0600 );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable fixture entry owned by this test.
				unlink( $entry_path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable directory owned by this test.
		rmdir( $directory );
	}
}
