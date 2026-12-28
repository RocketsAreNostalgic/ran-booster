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
use RAN\Secrets\PosixFilesystemProbe;
use RAN\Secrets\PosixLockedFile;
use RAN\Secrets\PrivateLocationCandidateResolver;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Secrets\WpConfigPathWriteException;
use RAN\Secrets\WpConfigSecretsPathWriter;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Support\AssertsExceptions;

final class SecretsFileStatFailureTest extends TestCase {
	use AssertsExceptions;

	private const CANDIDATE_SUFFIX   = '/.ran-booster/0123456789abcdef0123456789abcdef/ran-booster-store.json';
	private const WP_CONFIG_FIXTURE  = "<?php\n/* That's all, stop editing! Happy publishing. */\n";
	private const CREDENTIAL_PROFILE = array(
		'label'         => 'Fixture',
		'kind'          => 'classic',
		'configuration' => array(),
	);

	public function test_replace_ciphertext_never_falls_back_to_system_temp_directory(): void {
		$before  = glob( sys_get_temp_dir() . '/.ran-booster-*' );
		$before  = is_array( $before ) ? $before : array();
		$missing = sys_get_temp_dir() . '/ran-booster-missing-' . bin2hex( random_bytes( 8 ) ) . '/secrets.json';

		self::assert_throws(
			SecretsStorageUnavailable::class,
			static fn () => EncryptedSecretsStore::replace_ciphertext_at(
				$missing,
				'ciphertext',
				static fn (): bool => false,
				static fn (): false => false,
				static fn (): bool => false,
				static fn (): ?int => null
			),
			'replace_ciphertext_at() must fail when the private directory does not exist.',
			'Could not create a temporary encrypted Booster secrets file.'
		);

		$after = glob( sys_get_temp_dir() . '/.ran-booster-*' );
		self::assertSame( $before, is_array( $after ) ? $after : array() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_zero_inode_is_rejected_in_handle_and_delete_identity_checks(): void {
		require __DIR__ . '/ZeroInodeStatFunctions.php';

		$path = tempnam( sys_get_temp_dir(), 'ran-booster-zero-ino-' );
		self::assertIsString( $path );
		self::assertTrue( self::set_mode( $path, 0600 ) );
		$handle = self::open_handle( $path, 'r+b' );

		$stat = \lstat( $path );
		self::assertIsArray( $stat );

		try {
			self::assert_throws(
				SecretsStorageUnavailable::class,
				static fn () => EncryptedSecretsStore::assert_handle_matches_path( $handle, $path, 'secrets lock' ),
				'assert_handle_matches_path() must reject zero-inode file stats.',
				'Refusing to use an invalid encrypted Booster secrets lock.'
			);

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
			self::close_handle( $handle );
			if ( is_file( $path ) ) {
				self::delete_file( $path );
			}
		}
	}

	#[DataProvider( 'silenced_io_failure_cases' )]
	public function test_native_secrets_io_failures_stay_silent_and_pathless( string $mode, string $expected_reason, string $expected_message ): void {
		if ( 'fopen' === $mode && function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			self::markTestSkipped( 'Root processes bypass 0000 read permissions on fopen().' );
		}

		$directory = $this->create_private_temp_dir( 'ran-booster-io-warn-' );
		$path      = $directory . '/secrets.json';
		try {
			$secrets = match ( $mode ) {
				'fopen'             => SecretsFileTestFactory::create( $path, array(), ShippedSecretPolicyCatalog::create() ),
				'lstat_missing_dir' => SecretsFileTestFactory::create( $directory . '/missing/secrets.json', array(), ShippedSecretPolicyCatalog::create() ),
				default             => $this->create_replace_hook_secrets_file(
					$path,
					static function ( string $source ): void {
						if ( is_file( $source ) ) {
							self::delete_file( $source );
						}
					}
				),
			};

			if ( 'fopen' === $mode ) {
				$secrets->save_credential( 'gh', 'readable_fixture', self::CREDENTIAL_PROFILE, 'fopen-warning-secret-canary' );
				self::assertTrue( self::set_mode( $path, 0000 ) );
			}

			$operation = match ( $mode ) {
				'fopen'             => static fn () => $secrets->credential_profiles( 'gh' ),
				'lstat_missing_dir' => static fn () => $secrets->assert_managed_storage_ready(),
				default             => static fn () => $secrets->save_credential( 'gh', 'rename_failure', self::CREDENTIAL_PROFILE, 'rename-warning-secret-canary' ),
			};
			$captured = $this->capture_warnings(
				static fn (): SecretsStorageUnavailable => self::assert_throws( SecretsStorageUnavailable::class, $operation, 'Failed ' . $mode . '() must fail closed.' )
			);

			$failure = $captured['result'];
			self::assertSame( $expected_reason, $failure->reason() );
			self::assertSame( $expected_message, $failure->getMessage() );
			self::assertStringNotContainsString( $path, $failure->getMessage() );
			self::assertStringNotContainsString( $directory, $failure->getMessage() );
			self::assertSame( array(), $captured['unsilenced'], 'Failed ' . $mode . '() must not emit an unsilenced warning containing private paths.' );
		} finally {
			$this->remove_temp_dir( $directory );
			InMemorySiteKeyStore::reset( $path );
		}
	}

	/** @return iterable<string, array{string, string, string}> */
	public static function silenced_io_failure_cases(): iterable {
		yield 'unreadable fopen' => array( 'fopen', SecretsStorageUnavailable::REASON_FILE_UNUSABLE, 'The encrypted Booster secrets file is not readable.' );
		yield 'raced rename' => array( 'rename', SecretsStorageUnavailable::REASON_GENERIC, 'Could not replace the encrypted Booster secrets file.' );
		yield 'missing directory lstat' => array( 'lstat_missing_dir', SecretsStorageUnavailable::REASON_GENERIC, 'The encrypted Booster secrets directory is not secure and writable.' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_fs_warning_faults_and_open_basedir_restrictions_stay_silent(): void {
		require __DIR__ . '/WarningOnFailureFsFunctions.php';

		$this->assert_posix_locked_file_warning_faults();
		$this->assert_encrypted_secrets_store_warning_faults();
		// Load translation stubs only after low-level PosixLockedFile, EncryptedSecretsStore, and SecretsFile phases finish.
		require_once __DIR__ . '/SecretsStorageWordPressFunctions.php';
		$this->assert_posix_filesystem_probe_warning_faults();
		$this->assert_resolver_warning_faults();
		$this->assert_wp_config_writer_warning_faults();
		$this->assert_provisioner_warning_faults();
		// Must run last because tightening open_basedir is irreversible for the child process.
		$this->assert_open_basedir_restrictions_stay_silent();
	}

	private function assert_posix_locked_file_warning_faults(): void {
		$directory = $this->create_private_temp_dir( 'ran-booster-posix-warn-' );
		$path      = $directory . '/target.json';
		self::write_file( $path, '{}', 0600 );
		$handle = self::open_handle( $path, 'rb' );

		try {
			self::assertFalse(
				$this->run_with_fs_warning_fault(
					self::fs_fault( 'lstat', exact: $path ),
					1,
					static fn (): bool => PosixLockedFile::handle_matches_path( $handle, $path )
				)
			);
			self::assertNull(
				$this->run_with_fs_warning_fault(
					self::fs_fault( 'fopen', needle: '.ran-booster-', mode: 'x+b' ),
					8,
					static fn (): ?array => PosixLockedFile::create_exclusive_temporary( $directory, '.ran-booster-' )
				)
			);
		} finally {
			self::close_handle( $handle );
			$this->remove_temp_dir( $directory );
		}
	}

	private function assert_encrypted_secrets_store_warning_faults(): void {
		$directory = $this->create_private_temp_dir( 'ran-booster-store-warn-' );
		$path      = $directory . '/secrets.json';

		try {
			// 1. has_file_at() @lstat failure must fail closed without array-offset or path-bearing warnings.
			self::write_file( $path, '{}' );
			self::assertFileExists( $path );
			$this->assert_fault_throws_silently(
				self::fs_fault( 'lstat', exact: $path ),
				1,
				static fn () => EncryptedSecretsStore::has_file_at( $path ),
				SecretsStorageUnavailable::REASON_FILE_UNUSABLE,
				'Refusing to use an invalid encrypted Booster secrets file.',
				$directory
			);
			self::delete_file( $path );

			// 2. replace_ciphertext_at() finally-block @unlink failure.
			$this->assert_fault_throws_silently(
				self::fs_fault( 'unlink', needle: '.ran-booster-', limit: 1 ),
				1,
				static fn () => EncryptedSecretsStore::replace_ciphertext_at(
					$path,
					'ciphertext',
					self::set_mode( ... ),
					static function ( mixed $stream, string $bytes ): int|false {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write fixture bytes to temporary stream.
						return fwrite( $stream, $bytes );
					},
					static fn (): bool => false,
					static fn (): ?int => function_exists( 'posix_geteuid' ) ? posix_geteuid() : null
				),
				SecretsStorageUnavailable::REASON_GENERIC,
				'Could not replace the encrypted Booster secrets file.',
				$directory
			);

			// 3. restore_previous_ciphertext() @lstat and @unlink failures on first-write rollback.
			foreach ( array( 'lstat', 'unlink' ) as $rollback_op ) {
				$rollback_dir  = $this->create_private_temp_dir( 'ran-booster-rollback-warn-' );
				$rollback_path = $rollback_dir . '/secrets.json';
				$fault_config  = 'lstat' === $rollback_op
					? self::fs_fault( 'lstat', exact: $rollback_path, skip: 1, limit: 1 )
					: self::fs_fault( 'unlink', exact: $rollback_path, limit: 1 );
				try {
					$rollback_secrets = $this->create_replace_hook_secrets_file(
						$rollback_path,
						static function ( string $source ): void {
							self::write_file( $source, 'corrupted-ciphertext' );
						},
						static function () use ( $fault_config ): void {
							$GLOBALS['ran_booster_fs_warn_fault'] = $fault_config;
						}
					);
					$this->assert_fault_throws_silently(
						null,
						1,
						static fn () => $rollback_secrets->save_credential( 'gh', 'rollback_fixture', self::CREDENTIAL_PROFILE, 'rollback-warning-secret-canary' ),
						SecretsStorageUnavailable::REASON_GENERIC,
						'The failed Booster secrets update could not restore the previous encrypted file.',
						$rollback_dir
					);
				} finally {
					InMemorySiteKeyStore::reset( $rollback_path );
					$this->remove_temp_dir( $rollback_dir );
				}
			}

			// 4. has_managed_material() @lstat on lock, secure_existing_file() @fileperms, and deletable_file_stat() @lstat.
			$secrets = SecretsFileTestFactory::create( $path, array(), ShippedSecretPolicyCatalog::create() );
			$secrets->save_credential( 'gh', 'seeded_fixture', self::CREDENTIAL_PROFILE, 'seeded-warning-secret-canary' );

			$this->assert_fault_throws_silently(
				self::fs_fault( 'lstat', exact: $path . '.lock' ),
				2,
				static fn () => $secrets->has_healthy_managed_storage(),
				SecretsStorageUnavailable::REASON_LOCK_MISSING,
				'The encrypted Booster secrets store is missing its lock.',
				$directory
			);
			$this->assert_fault_throws_silently(
				self::fs_fault( 'fileperms', exact: $path ),
				2,
				static fn () => $secrets->verify_and_secure(),
				SecretsStorageUnavailable::REASON_FILE_UNUSABLE,
				'Could not secure the encrypted Booster secrets file.',
				$directory
			);

			InMemorySiteKeyStore::reset( $path );
			$this->assert_fault_throws_silently(
				self::fs_fault( 'lstat', exact: $path, skip: 2, limit: 1 ),
				1,
				static fn () => $secrets->can_reset_orphaned_ciphertext_at( $path ),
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

	private function assert_posix_filesystem_probe_warning_faults(): void {
		$directory = $this->create_private_temp_dir( 'ran-booster-probe-warn-' );
		try {
			$probe     = new PosixFilesystemProbe();
			$candidate = $directory . self::CANDIDATE_SUFFIX;
			$faults    = array(
				self::fs_fault( 'lstat', exact: $directory ),
				self::fs_fault( 'fopen', needle: '/.htaccess', mode: 'xb' ),
				self::fs_fault( 'fopen', needle: '/.probe-', mode: 'x+b' ),
				self::fs_fault( 'chmod', needle: '/.probe-' ),
			);
			foreach ( $faults as $fault ) {
				self::assertFalse( $this->run_with_fs_warning_fault( $fault, 1, static fn (): bool => $probe->probe( $candidate ) ) );
			}

			$fresh_candidate = $directory . '/.ran-booster/0123456789abcdef0123456789abcde0/ran-booster-store.json';
			$owned_leaf      = null;
			self::assertTrue( $probe->probe( $fresh_candidate, $owned_leaf ) );
			self::assertIsArray( $owned_leaf );
			$this->run_with_fs_warning_fault(
				self::fs_fault( 'scandir', exact: dirname( $fresh_candidate ) ),
				1,
				static function () use ( $probe, $fresh_candidate, $owned_leaf ): void {
					$probe->remove_owned_empty_leaf( $fresh_candidate, $owned_leaf );
				}
			);
			self::assertDirectoryExists( dirname( $fresh_candidate ) );
		} finally {
			$this->remove_temp_dir( $directory );
		}
	}

	private function assert_resolver_warning_faults(): void {
		$directory = $this->create_private_temp_dir( 'ran-booster-resolver-warn-' );
		try {
			$wp = $directory . '/account/site/public';
			self::ensure_dir( $wp . '/wp-content/plugins/ran-booster', true );
			self::ensure_dir( $directory . '/tmp-boundary' );
			$resolver  = new PrivateLocationCandidateResolver( $directory . '/tmp-boundary' );
			$candidate = $directory . '/account' . self::CANDIDATE_SUFFIX;
			self::assertFalse(
				$this->run_with_fs_warning_fault(
					self::fs_fault( 'lstat', exact: $directory . '/account' ),
					2,
					static fn (): bool => $resolver->validate_configured( $candidate, $wp, $wp . '/wp-content', $wp . '/wp-content/plugins/ran-booster', $wp )
				)
			);
		} finally {
			$this->remove_temp_dir( $directory );
		}
	}

	private function assert_wp_config_writer_warning_faults(): void {
		$directory = $this->create_private_temp_dir( 'ran-booster-writer-warn-' );
		try {
			$config = $directory . '/wp-config.php';
			$target = $directory . self::CANDIDATE_SUFFIX;
			self::write_file( $config, self::WP_CONFIG_FIXTURE, 0600 );
			$writer = new WpConfigSecretsPathWriter();
			$cases  = array(
				'config_file_invalid'          => self::fs_fault( 'lstat', exact: $config, limit: 1 ),
				'config_read_failed'           => self::fs_fault( 'fopen', exact: $config, mode: 'rb', limit: 1 ),
				'temporary_permissions_failed' => self::fs_fault( 'chmod', needle: '.ran-booster-wp-config-', limit: 1 ),
				'temporary_readback_failed'    => self::fs_fault( 'file_get_contents', needle: '.ran-booster-wp-config-', limit: 1 ),
				'replace_failed'               => self::fs_fault( 'rename', needle: '.ran-booster-wp-config-', limit: 1 ),
			);
			foreach ( $cases as $expected_reason => $fault ) {
				$caught = $this->run_with_fs_warning_fault(
					$fault,
					1,
					static fn (): WpConfigPathWriteException => self::assert_throws( WpConfigPathWriteException::class, static fn () => $writer->write( $config, $target ) )
				);
				self::assertSame( $expected_reason, $caught->reason() );
				self::assertStringNotContainsString( $directory, $caught->getMessage() );
			}
		} finally {
			$this->remove_temp_dir( $directory );
		}
	}

	private function assert_provisioner_warning_faults(): void {
		$directory = $this->create_private_temp_dir( 'ran-booster-provisioner-warn-' );
		try {
			$wp        = $directory . '/account/site/public';
			$store_dir = $directory . '/account/.ran-booster/0123456789abcdef0123456789abcdef';
			$candidate = $store_dir . '/ran-booster-store.json';
			$config    = $wp . '/wp-config.php';
			self::ensure_dir( $wp . '/wp-content/plugins/ran-booster', true );
			self::ensure_dir( $store_dir, true );
			self::ensure_dir( $directory . '/tmp-boundary' );
			self::write_file( $config, self::WP_CONFIG_FIXTURE );

			$configured = $this->create_provisioner_fixture( $wp, $config, $candidate, $directory . '/tmp-boundary', true );
			$status     = $this->run_with_fs_warning_fault(
				self::fs_fault( 'lstat', exact: $store_dir, limit: 1 ),
				1,
				static fn (): SecretsStorageProvisioningResult => $configured->status()
			);
			self::assertSame( 'storage_directory_inspection_failed', $status->code() );
			self::assertStringNotContainsString( $directory, $status->message() );

			$unconfigured = $this->create_provisioner_fixture( $wp, $config, null, $directory . '/tmp-boundary', false );
			$provisioned  = $this->run_with_fs_warning_fault(
				self::fs_fault( 'stat', exact: $config, limit: 1 ),
				1,
				static fn (): SecretsStorageProvisioningResult => $unconfigured->provision()
			);
			self::assertSame( 'filesystem_device_mismatch', $provisioned->code(), 'Provision result: ' . $provisioned->code() . ' / ' . $provisioned->message() );
			self::assertStringNotContainsString( $directory, $provisioned->message() );
		} finally {
			$this->remove_temp_dir( $directory );
		}
	}

	private function assert_open_basedir_restrictions_stay_silent(): void {
		self::assertArrayNotHasKey( 'ran_booster_fs_warn_fault', $GLOBALS );

		$allowed = $this->create_private_temp_dir( 'ran-booster-obd-allowed-' );
		try {
			$forbidden = '/ran-booster-obd-forbidden-' . bin2hex( random_bytes( 6 ) );
			$candidate = $forbidden . self::CANDIDATE_SUFFIX;
			$repo_root = (string) realpath( dirname( __DIR__, 2 ) );
			$temp_root = (string) realpath( sys_get_temp_dir() );
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- Tighten open_basedir in an isolated child process to prove @-suppression under real PHP open_basedir warnings.
			self::assertNotFalse( ini_set( 'open_basedir', $repo_root . PATH_SEPARATOR . dirname( $temp_root ) ) );

			$captured = $this->capture_warnings(
				function () use ( $allowed, $forbidden, $candidate ): void {
					$resolver = new PrivateLocationCandidateResolver( $allowed );
					self::assertNull( $resolver->resolve( $forbidden . '/wp', $forbidden . '/wp/wp-content', $forbidden . '/wp/wp-content/plugins/ran-booster', $forbidden . '/wp' ) );
					self::assertFalse( ( new PosixFilesystemProbe() )->probe( $candidate ) );

					$writer_exception = self::assert_throws(
						WpConfigPathWriteException::class,
						static fn () => ( new WpConfigSecretsPathWriter() )->write( $forbidden . '/wp-config.php', $allowed . self::CANDIDATE_SUFFIX )
					);
					self::assertSame( 'config_directory_invalid', $writer_exception->reason() );
					self::assertStringNotContainsString( $forbidden, $writer_exception->getMessage() );

					$status = $this->create_provisioner_fixture( $allowed, '', $candidate, $allowed, true )->status();
					self::assertSame( 'storage_directory_unavailable', $status->code() );
					self::assertStringNotContainsString( $forbidden, $status->message() );

					self::assertTrue( PosixLockedFile::has_symlink_component( $candidate ) );
					self::assertNull( PosixLockedFile::create_exclusive_temporary( $forbidden, '.ran-booster-obd-' ) );
					self::assertFalse( EncryptedSecretsStore::has_file_at( $candidate ) );
					self::assertFalse( EncryptedSecretsStore::managed_files_are_absent( $candidate ) );
				}
			);

			self::assertSame( array(), $captured['unsilenced'], 'open_basedir restrictions in Secrets classes must never emit unsilenced path-bearing warnings.' );
			self::assertGreaterThanOrEqual( 7, count( $captured['silenced'] ), 'Real PHP open_basedir warnings must have fired under @ suppression.' );
		} finally {
			$this->remove_temp_dir( $allowed );
		}
	}

	/**
	 * Build a typed WarningOnFailureFsFunctions fault descriptor.
	 *
	 * @return array<string, int|string>
	 */
	private static function fs_fault(
		string $op,
		?string $exact = null,
		?string $needle = null,
		?string $mode = null,
		?int $skip = null,
		?int $limit = null
	): array {
		return array_filter(
			array(
				'op'     => $op,
				'exact'  => $exact,
				'needle' => $needle,
				'mode'   => $mode,
				'skip'   => $skip,
				'limit'  => $limit,
			),
			static fn ( mixed $value ): bool => null !== $value
		);
	}

	/**
	 * Run an operation under E_ALL and separate unsilenced warnings from @-silenced warnings.
	 *
	 * @template TResult
	 * @param callable(): TResult $operation
	 * @return array{result: TResult, unsilenced: list<array{int, string}>, silenced: list<array{int, string}>}
	 */
	private function capture_warnings( callable $operation ): array {
		$unsilenced               = array();
		$silenced                 = array();
		$previous_error_reporting = self::error_reporting_level( E_ALL );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Capture unsilenced and @-silenced native warnings separately to prove suppression.
		set_error_handler(
			static function ( int $severity, string $message ) use ( &$unsilenced, &$silenced ): bool {
				if ( 0 !== ( self::error_reporting_level() & $severity ) ) {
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
			self::error_reporting_level( $previous_error_reporting );
		}

		return array(
			'result'     => $result,
			'unsilenced' => $unsilenced,
			'silenced'   => $silenced,
		);
	}

	/**
	 * @template TResult
	 * @param array<string, int|string>|null $fault
	 * @param callable(): TResult            $operation
	 * @return TResult
	 */
	private function run_with_fs_warning_fault( ?array $fault, int $expected_hits, callable $operation ): mixed {
		$GLOBALS['ran_booster_fs_warn_fault'] = $fault;
		$GLOBALS['ran_booster_fs_warn_hits']  = 0;
		try {
			$captured = $this->capture_warnings( $operation );
		} finally {
			$hits = $GLOBALS['ran_booster_fs_warn_hits'] ?? 0;
			unset( $GLOBALS['ran_booster_fs_warn_fault'], $GLOBALS['ran_booster_fs_warn_hits'] );
		}

		self::assertSame( $expected_hits, $hits, 'Expected configured filesystem fault to execute.' );
		self::assertSame( array(), $captured['unsilenced'], 'Silenced filesystem call must not emit unsilenced warnings.' );
		self::assertGreaterThanOrEqual( $expected_hits, count( $captured['silenced'] ), 'Fault shim must trigger genuine native warnings under @ suppression.' );
		foreach ( $captured['silenced'] as $warning ) {
			self::assertStringNotContainsString( 'array offset', $warning[1], 'Failed stat must not emit array-offset warnings even under suppression.' );
		}

		return $captured['result'];
	}

	/**
	 * @param array<string, int|string>|null $fault
	 * @param callable(): mixed              $operation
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
			static fn (): SecretsStorageUnavailable => self::assert_throws( SecretsStorageUnavailable::class, $operation )
		);
		self::assertSame( $expected_reason, $caught->reason() );
		self::assertSame( $expected_message, $caught->getMessage() );
		self::assertStringNotContainsString( $private_directory, $caught->getMessage() );
	}

	/**
	 * Build a strict SecretsFile double that hooks replace_file() before/after native rename().
	 *
	 * @param \Closure(string): void  $before_replace
	 * @param (\Closure(): void)|null $after_replace
	 */
	private function create_replace_hook_secrets_file( string $path, \Closure $before_replace, ?\Closure $after_replace = null ): SecretsFile {
		return new class( $path, $before_replace, $after_replace ) extends SecretsFile {
			/**
			 * @param \Closure(string): void  $before_replace
			 * @param (\Closure(): void)|null $after_replace
			 */
			public function __construct(
				string $path,
				private readonly \Closure $before_replace,
				private readonly ?\Closure $after_replace
			) {
				parent::__construct( $path, array(), ShippedSecretPolicyCatalog::create(), SecretsFileTestFactory::key_store( $path ), new EncryptedSecretsEnvelopeCodec() );
			}

			protected function replace_file( string $source, string $destination ): bool {
				( $this->before_replace )( $source );
				$replaced = parent::replace_file( $source, $destination );
				if ( $replaced && null !== $this->after_replace ) {
					( $this->after_replace )();
				}
				return $replaced;
			}
		};
	}

	private function create_provisioner_fixture(
		string $wp_root,
		string $config_file,
		?string $configured,
		string $tmp_boundary,
		bool $skip_candidate_validation
	): SecretsStorageProvisioner {
		return new class( $wp_root, $config_file, $configured, $tmp_boundary, $skip_candidate_validation ) extends SecretsStorageProvisioner {
			public function __construct(
				private readonly string $wp_root,
				private readonly string $config_file,
				private readonly ?string $configured,
				string $tmp_boundary,
				private readonly bool $skip_candidate_validation
			) {
				parent::__construct( new PrivateLocationCandidateResolver( $tmp_boundary ) );
			}

			protected function wordpress_root(): string {
				return $this->wp_root;
			}

			protected function content_directory(): string {
				return $this->wp_root . '/wp-content';
			}

			protected function plugin_directory(): string {
				return $this->wp_root . '/wp-content/plugins/ran-booster';
			}

			protected function document_root(): string {
				return $this->wp_root;
			}

			/** @return list<string> */
			protected function included_files(): array {
				return '' === $this->config_file ? array() : array( $this->config_file );
			}

			protected function configured_path(): ?string {
				return $this->configured;
			}

			protected function is_multisite_installation(): bool {
				return false;
			}

			protected function has_database_site_key(): bool {
				return false;
			}

			protected function validate_configured_candidate( string $candidate, bool $operator_configured = false, bool $verified_automatic = false ): bool {
				return $this->skip_candidate_validation || parent::validate_configured_candidate( $candidate, $operator_configured, $verified_automatic );
			}
		};
	}

	private function create_private_temp_dir( string $prefix ): string {
		$root = realpath( sys_get_temp_dir() );
		self::assertIsString( $root );
		$directory = $root . '/' . $prefix . bin2hex( random_bytes( 8 ) );
		self::ensure_dir( $directory );

		return $directory;
	}

	private static function error_reporting_level( ?int $level = null ): int {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Manage error_reporting(E_ALL) and read-only @-suppression mask checks during warning capture.
		return error_reporting( $level );
	}

	private static function ensure_dir( string $directory, bool $recursive = false ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable 0700 fixture directory owned by this test.
		self::assertTrue( mkdir( $directory, 0700, $recursive ) );
	}

	private static function write_file( string $path, string $contents, ?int $mode = null ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed disposable fixture file owned by this test.
		self::assertNotFalse( file_put_contents( $path, $contents ) );
		if ( null !== $mode ) {
			self::assertTrue( self::set_mode( $path, $mode ) );
		}
	}

	private static function set_mode( string $path, int $mode ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Apply required fixture file mode on disposable test paths.
		return chmod( $path, $mode );
	}

	/** @return resource */
	private static function open_handle( string $path, string $mode ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open disposable native handle owned by this test.
		$handle = fopen( $path, $mode );
		self::assertIsResource( $handle );
		return $handle;
	}

	/** @param resource $handle */
	private static function close_handle( $handle ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close disposable native handle opened by this test.
		fclose( $handle );
	}

	private static function delete_file( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable fixture file owned by this test.
		unlink( $path );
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
			if ( is_dir( $entry_path ) && ! is_link( $entry_path ) ) {
				$this->remove_temp_dir( $entry_path );
			} elseif ( is_file( $entry_path ) || is_link( $entry_path ) ) {
				self::set_mode( $entry_path, 0600 );
				self::delete_file( $entry_path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable directory owned by this test.
		rmdir( $directory );
	}
}
