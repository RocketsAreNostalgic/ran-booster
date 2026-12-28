<?php

declare(strict_types=1);

namespace RAN\Tests\Secrets;

// Test-only inspection proves PHP exception arguments redact secret material.

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\PackageBlueprint;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Secrets\EncryptedSecretsEnvelopeCodec;
use RAN\Secrets\PrivateLocationCandidateResolver;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsRuntimeAvailability;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Secrets\SiteKeyStore;
use RAN\Secrets\WpConfigSecretsPathWriter;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Support\AssertsExceptions;

/**
 * Verifies runtime availability, retention, deletion, and CLI/cron store operations for SecretsFile.
 */
final class SecretsFileRuntimeAvailabilityTest extends TestCase {

	use AssertsExceptions;

	/** @var list<string> */
	private array $temp_dirs = array();

	/** @var list<string> */
	private array $reset_keys = array();

	#[After]
	protected function cleanup_fixtures(): void {
		foreach ( $this->reset_keys as $path ) {
			InMemorySiteKeyStore::reset( $path );
		}
		$this->reset_keys = array();

		foreach ( array_reverse( $this->temp_dirs ) as $directory ) {
			$this->remove_tree( $directory );
		}
		$this->temp_dirs = array();
	}

	/** @return array<string, array{string, string, string, ?string}> */
	public static function expired_self_destruct_provider(): array {
		return array(
			'manual deadline'                    => array( 'expired_profile', 'self-destruct-secret-canary', '2020-01-01', null ),
			'provider expiry shortens retention' => array( 'provider_expiry', 'self-destruct-provider-secret-canary', '2030-01-01', '2020-01-01' ),
		);
	}

	#[DataProvider( 'expired_self_destruct_provider' )]
	public function test_self_destruct_credential_is_withheld_and_physically_purged_after_deadline(
		string $id,
		string $secret,
		string $destroy_on,
		?string $provider_expiry
	): void {
		[, $secrets] = $this->factory_store( 'self-destruct', 'secrets.php' );
		self::save_self_destruct_credential( $secrets, $id, $secret, $destroy_on, $provider_expiry );

		self::assertArrayNotHasKey( $id, $secrets->credential_profiles( 'gh' ) );
		self::assertNull( $secrets->credential_material( 'gh', $id ) );
		self::assertSame( array( 'gh' => array( $id ) ), $secrets->purge_expired_credentials() );
		self::assertSame( array(), $secrets->credential_profiles( 'gh' ) );
	}

	public function test_destroyed_credential_refuses_secret_retention_but_allows_fresh_replacement(): void {
		[, $secrets] = $this->factory_store( 'resurrection', 'ran-booster-store.json' );
		self::save_self_destruct_credential( $secrets, 'expired_manual', 'retired-manual-secret-canary', '2020-01-01' );
		self::save_self_destruct_credential( $secrets, 'expired_provider', 'retired-provider-secret-canary', '2099-01-01', '2020-01-01' );
		$original_tag = $secrets->credential_material_tag( 'gh', 'expired_manual' );

		foreach ( array( 'expired_manual', 'expired_provider' ) as $expired_id ) {
			foreach (
				array(
					'null'  => null,
					'empty' => '',
				) as $secret_case => $blank_secret
			) {
				$case_label = sprintf( '%s (%s secret)', $expired_id, $secret_case );
				self::assert_throws(
					\RuntimeException::class,
					static fn (): string => self::save_classic_credential(
						$secrets,
						$expired_id,
						$blank_secret,
						array(
							'label'         => 'Attempted resurrection',
							'self_destruct' => false,
						)
					),
					'Retaining a destroyed credential secret must be refused: ' . $case_label,
					'A destroyed repository credential secret cannot be retained.'
				);
				self::assertNull( $secrets->credential_material( 'gh', $expired_id ), $case_label );
				self::assertArrayNotHasKey( $expired_id, $secrets->credential_profiles( 'gh' ), $case_label );
			}
		}

		// Supplying a fresh replacement secret preserves the profile ID and never returns the retired secret.
		$replaced_id = self::save_classic_credential(
			$secrets,
			'expired_manual',
			'fresh-replacement-secret-canary',
			array(
				'label'         => 'Replaced credential',
				'self_destruct' => false,
			),
			true
		);
		self::assertSame( 'expired_manual', $replaced_id );
		$material = $secrets->credential_material( 'gh', 'expired_manual' );
		self::assertIsArray( $material );
		self::assertSame( 'fresh-replacement-secret-canary', $material['secret'] );
		self::assertNotSame( $original_tag, $secrets->credential_material_tag( 'gh', 'expired_manual' ) );
	}

	public function test_lock_protected_writes_maintenance_and_uninstall_sweep_only_verified_temporary_files(): void {
		$root            = $this->temp_dir( 'temp-sweep' );
		$directory       = $root . '/custom-secrets';
		$outside         = $root . '/outside-target.txt';
		$hardlink_source = $root . '/hardlink-source.txt';
		$path            = $directory . '/ran-booster-store.json';
		$stale_time      = time() - 600;
		$stale_write     = $directory . '/.ran-booster-0123456789abcdef01234567';
		$stale_pre_chmod = $directory . '/.ran-booster-0123456789abcdef76543210';
		$stale_maint     = $directory . '/.ran-booster-111111111111111111111111';
		$fresh_temp      = $directory . '/.ran-booster-fedcba9876543210fedcba98';
		$symlink_temp    = $directory . '/.ran-booster-aaaaaaaaaaaaaaaaaaaaaaaa';
		$hardlink_temp   = $directory . '/.ran-booster-bbbbbbbbbbbbbbbbbbbbbbbb';
		$preserved_modes = array(
			'.ran-booster-0123456789abcdef'         => 0600,
			'.ran-booster-0123456789abcdef0123456789abcdef' => 0600,
			'.ran-booster-ABCDEF0123456789ABCDEF01' => 0600,
			'.ran-booster-222222222222222222222222' => 0664,
			'.ran-booster-333333333333333333333333' => 0700,
			'.ran-booster-444444444444444444444444' => 0400,
			'.ran-booster-555555555555555555555555' => 0604,
			'operator-note.txt'                     => 0600,
			'.ran-booster-notes.txt'                => 0600,
		);

		self::make_dir( $directory );
		self::write_fixture( $outside, 'keep-outside' );
		self::write_fixture( $stale_write, 'fixture', 0600, $stale_time );
		self::write_fixture( $stale_pre_chmod, 'fixture', 0644, $stale_time );
		self::write_fixture( $fresh_temp, 'fixture', 0600 );
		$always_preserved = array( $outside, $hardlink_temp );
		foreach ( $preserved_modes as $basename => $mode ) {
			$fixture_path = $directory . '/' . $basename;
			self::write_fixture( $fixture_path, 'fixture', $mode, $stale_time );
			$always_preserved[] = $fixture_path;
		}
		self::assertTrue( symlink( $outside, $symlink_temp ) );
		self::write_fixture( $hardlink_source, 'hard-linked' );
		self::assertTrue( link( $hardlink_source, $hardlink_temp ) );

		$assert_preserved = static function ( string $phase ) use ( $always_preserved, $symlink_temp ): void {
			foreach ( $always_preserved as $preserved ) {
				self::assertFileExists( $preserved, sprintf( '%s must preserve %s', $phase, basename( $preserved ) ) );
			}
			self::assertTrue( is_link( $symlink_temp ), $phase . ' must preserve symlink target' );
		};

		$this->reset_keys[] = $path;
		$secrets            = SecretsFileTestFactory::create( $path, array(), ShippedSecretPolicyCatalog::create() );

		// Store write sweeps stale 24-hex 0600/0644 temp files under LOCK_EX while sparing fresh, wrong-length, wrong-mode, symlink, hardlink and unrelated files.
		self::save_classic_credential( $secrets, 'active_profile', 'active-secret-canary' );
		self::assertFileDoesNotExist( $stale_write );
		self::assertFileDoesNotExist( $stale_pre_chmod );
		self::assertFileExists( $fresh_temp );
		$assert_preserved( 'save_credential' );

		// verify_and_secure() also sweeps stale verified 24-hex temp files under LOCK_EX.
		self::write_fixture( $stale_maint, 'stale-maint', 0600, $stale_time );
		$secrets->verify_and_secure();
		self::assertFileDoesNotExist( $stale_maint );
		self::assertFileExists( $fresh_temp );

		// Uninstall sweeps even fresh verified 24-hex temp files while preserving custom directory, wrong-length/wrong-mode files, symlinks, hardlinks and unrelated files.
		$secrets->delete_managed_storage( false );
		self::assert_store_pair( $path, false );
		self::assertFileDoesNotExist( $fresh_temp );
		$assert_preserved( 'delete_managed_storage' );
		self::assertDirectoryExists( $directory );
	}

	public function test_automatic_uninstall_removes_only_active_leaf_and_preserves_same_key_cloned_sibling_and_other_sites(): void {
		$base           = $this->temp_dir( 'auto-uninstall' ) . '/.ran-booster';
		$active         = $base . '/0123456789abcdef0123456789abcdef/ran-booster-store.json';
		$cloned_sibling = $base . '/fedcba9876543210fedcba9876543210/ran-booster-store.json';
		$other          = $base . '/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa/ran-booster-store.json';
		$htaccess       = $base . '/.htaccess';
		$index_php      = $base . '/index.php';

		foreach ( array( $active, $cloned_sibling, $other ) as $leaf_store ) {
			self::make_dir( dirname( $leaf_store ) );
		}
		self::write_fixture( $htaccess, "Require all denied\n" );
		self::write_fixture( $index_php, "<?php\n// Silence is golden.\n" );

		$active_key_store = $this->key_store( $active );
		$cloned_key_store = $this->key_store( $cloned_sibling );
		$other_key_store  = $this->key_store( $other );
		$active_secrets   = $this->real_secrets( $active, $active_key_store );
		$other_secrets    = $this->real_secrets( $other, $other_key_store );

		// Seed active store, then clone its exact ciphertext, lock and DB key to a sibling leaf (staging/production clone model).
		self::save_classic_credential( $active_secrets, 'active_cred', 'active-secret' );
		$shared_key = $active_key_store->load( false );
		self::assertIsString( $shared_key );
		self::copy_store_pair( $active, $cloned_sibling );
		$cloned_key_store->seed( $shared_key );
		$cloned_secrets = $this->real_secrets( $cloned_sibling, $cloned_key_store );
		self::save_classic_credential( $other_secrets, 'other_cred', 'other-site-secret' );

		// Uninstalling this site removes ONLY its active leaf; the same-key cloned sibling and other site remain completely untouched.
		$active_secrets->delete_managed_storage( true );
		self::assertDirectoryDoesNotExist( dirname( $active ) );
		self::assert_store_pair( $cloned_sibling, true );
		self::assertSame( 'active-secret', $cloned_secrets->credential_material( 'gh', 'active_cred' )['secret'] ?? null );
		self::assert_store_pair( $other, true );
		self::assertFileExists( $htaccess );
		self::assertFileExists( $index_php );
		self::assertDirectoryExists( $base );

		// Uninstalling each remaining site removes its own active leaf; once the last site uninstalls, deny stubs and the empty .ran-booster root are removed.
		$cloned_secrets->delete_managed_storage( true );
		self::assertDirectoryDoesNotExist( dirname( $cloned_sibling ) );
		self::assertDirectoryExists( $base );

		$other_secrets->delete_managed_storage( true );
		self::assertDirectoryDoesNotExist( dirname( $other ) );
		self::assertFileDoesNotExist( $htaccess );
		self::assertFileDoesNotExist( $index_php );
		self::assertDirectoryDoesNotExist( $base );
	}

	public function test_empty_leaf_uninstall_acquires_target_lock_before_sweeping_temporaries(): void {
		$base      = $this->temp_dir( 'uninstall-empty-leaf' ) . '/.ran-booster';
		$empty_set = $base . '/0123456789abcdef0123456789abcdef/ran-booster-store.json';
		$temp_file = dirname( $empty_set ) . '/.ran-booster-abcdef0123456789abcdef01';

		self::make_dir( dirname( $empty_set ) );
		self::make_dir( $base . '/fedcba9876543210fedcba9876543210' );
		self::write_fixture( $temp_file, 'crashed-temp', 0600 );

		// Prove the no-lock uninstall branch acquires LOCK_EX on the active leaf before sweeping temporary files.
		$observed_lock_held = false;
		$empty_secrets      = $this->hooked_secrets(
			$empty_set,
			$this->key_store( $empty_set ),
			on_remove_file: static function ( string $target ) use ( $empty_set, $temp_file, &$observed_lock_held ): ?bool {
				if ( $target === $temp_file ) {
					$observed_lock_held = self::is_exclusively_locked( $empty_set . '.lock' );
				}

				return null;
			}
		);
		$empty_secrets->delete_managed_storage( true );
		self::assertTrue( $observed_lock_held );
		self::assertDirectoryDoesNotExist( dirname( $empty_set ) );
		self::assertDirectoryExists( $base );
	}

	/** @return array<string, array{bool, string, string}> */
	public static function failed_uninstall_unlink_provider(): array {
		return array(
			'ciphertext unlink fails'     => array( false, 'Failed ciphertext removal must abort delete_managed_storage().', 'Could not remove the encrypted Booster secrets file safely.' ),
			'temporary file unlink fails' => array( true, 'Failed temporary-file unlink must abort uninstall before deleting ciphertext, key or lock.', 'temporary encrypted Booster secrets files safely' ),
		);
	}

	#[DataProvider( 'failed_uninstall_unlink_provider' )]
	public function test_failed_unlink_during_uninstall_preserves_store_lock_and_key_for_retry(
		bool $block_temp_file,
		string $failure_message,
		string $expected_fragment
	): void {
		$base      = $this->temp_dir( 'uninstall-unlink-fail' ) . '/.ran-booster';
		$active    = $base . '/0123456789abcdef0123456789abcdef/ran-booster-store.json';
		$temp_file = dirname( $active ) . '/.ran-booster-0123456789abcdef01234567';
		$htaccess  = $base . '/.htaccess';
		$blocked   = $block_temp_file ? $temp_file : $active;

		self::make_dir( dirname( $active ) );
		self::write_fixture( $htaccess, "Require all denied\n" );

		$key_store = $this->key_store( $active );
		$secrets   = $this->hooked_secrets(
			$active,
			$key_store,
			on_remove_file: static fn ( string $target ): ?bool => $target === $blocked ? false : null
		);

		self::save_classic_credential( $secrets, 'live_cred', 'live-secret-canary' );
		if ( $block_temp_file ) {
			self::write_fixture( $temp_file, 'crashed-temp', 0600 );
		}

		self::assert_storage_unavailable(
			static fn () => $secrets->delete_managed_storage( true ),
			$failure_message,
			$expected_fragment
		);

		if ( $block_temp_file ) {
			self::assertFileExists( $temp_file );
		}
		self::assert_store_pair( $active, true );
		self::assertNotNull( $key_store->load( false ) );
		self::assertSame( 'live-secret-canary', $secrets->credential_material( 'gh', 'live_cred' )['secret'] ?? null );
		self::assertFileExists( $htaccess );
		self::assertDirectoryExists( $base );

		// Retry succeeds once the blocked file can be unlinked.
		$this->real_secrets( $active, $key_store )->delete_managed_storage( true );
		if ( $block_temp_file ) {
			self::assertFileDoesNotExist( $temp_file );
		}
		self::assert_store_pair( $active, false );
		self::assertNull( $key_store->load( false ) );
		self::assertDirectoryDoesNotExist( dirname( $active ) );
		self::assertFileDoesNotExist( $htaccess );
		self::assertDirectoryDoesNotExist( $base );
	}

	public function test_initial_lock_creation_skips_chmod_when_already_0600_and_never_unlinks(): void {
		$directory = $this->temp_dir( 'lock-init-private' ) . '/private';
		$path      = $directory . '/ran-booster-store.json';
		$lock_path = $path . '.lock';
		self::make_dir( $directory );

		$observed_init_mode = null;
		$observed_inode     = null;
		$concurrent_locked  = false;
		$lock_chmod_calls   = 0;
		$lock_unlink_calls  = 0;

		$secrets = $this->hooked_secrets(
			$path,
			$this->key_store( $path ),
			on_effective_user_id: static function () use ( $lock_path, &$observed_init_mode, &$observed_inode, &$concurrent_locked ): void {
				if ( null !== $observed_init_mode || ! is_file( $lock_path ) ) {
					return;
				}
				// Simulate a concurrent request opening the newly created 0600 lock immediately after fopen('x+b').
				$peer = self::open_handle( $lock_path, 'r+b' );
				if ( false === $peer ) {
					return;
				}
				try {
					$stat = fstat( $peer );
					if ( false !== $stat ) {
						$observed_init_mode = $stat['mode'] & 07777;
						$observed_inode     = array(
							'dev' => $stat['dev'],
							'ino' => $stat['ino'],
						);
					}
					if ( flock( $peer, LOCK_EX | LOCK_NB ) ) {
						$concurrent_locked = true;
					}
				} finally {
					self::close_handle( $peer, $concurrent_locked );
				}
			},
			on_change_permissions: static function ( string $target ) use ( $lock_path, &$lock_chmod_calls ): ?bool {
				if ( $target !== $lock_path ) {
					return null;
				}
				++$lock_chmod_calls;

				return false;
			},
			on_remove_file: static function ( string $target ) use ( $lock_path, &$lock_unlink_calls ): ?bool {
				if ( $target === $lock_path ) {
					++$lock_unlink_calls;
				}

				return null;
			}
		);

		$previous_umask = umask( 0022 );
		try {
			self::save_classic_credential( $secrets, 'init_private_cred', 'init-private-secret-canary' );

			self::assertSame( $path, $secrets->path() );
			self::assertSame( 0600, $observed_init_mode );
			self::assertTrue( $concurrent_locked );
			self::assertSame( 0, $lock_chmod_calls );
			self::assertSame( 0, $lock_unlink_calls );
			self::assertFileExists( $lock_path );
			$final_stat = self::lstat_fixture( $lock_path );
			self::assertIsArray( $observed_inode );
			self::assertSame( 0600, $final_stat['mode'] & 07777 );
			self::assertSame( $observed_inode['dev'], $final_stat['dev'] );
			self::assertSame( $observed_inode['ino'], $final_stat['ino'] );
			self::assertSame( 'init-private-secret-canary', $secrets->credential_material( 'gh', 'init_private_cred' )['secret'] ?? null );
		} finally {
			umask( $previous_umask );
		}
	}

	/** @return array<string, array{string}> */
	public static function non_0600_created_lock_provider(): array {
		return array(
			'uncontended failed chmod cleans up under LOCK_EX' => array( 'uncontended' ),
			'contended failed chmod preserves lock inode' => array( 'contended' ),
			'existing ciphertext preserves lock on failed chmod' => array( 'ciphertext_exists' ),
			'successful chmod repairs lock to 0600'       => array( 'repaired' ),
		);
	}

	#[DataProvider( 'non_0600_created_lock_provider' )]
	public function test_non_0600_created_lock_cleanup_requires_lock_ex_and_absent_ciphertext( string $scenario ): void {
		$directory = $this->temp_dir( 'lock-init-' . $scenario ) . '/private';
		$path      = $directory . '/ran-booster-store.json';
		$lock_path = $path . '.lock';
		self::make_dir( $directory );

		$widen_created_lock      = true;
		$lock_chmod_calls        = 0;
		$lock_unlink_calls       = 0;
		$unlink_observed_lock_ex = false;
		$contender               = false;
		$contender_stat          = null;

		$secrets = $this->hooked_secrets(
			$path,
			$this->key_store( $path ),
			on_effective_user_id: static function () use ( $lock_path, &$widen_created_lock ): void {
				if ( $widen_created_lock && is_file( $lock_path ) ) {
					$widen_created_lock = false;
					// Simulate a POSIX default-ACL/host quirk where fopen('x+b') under umask 0077 did not produce 0600.
					self::set_mode( $lock_path, 0644 );
					clearstatcache( true, $lock_path );
				}
			},
			on_change_permissions: static function ( string $target ) use ( $lock_path, $path, $scenario, &$lock_chmod_calls, &$contender, &$contender_stat ): ?bool {
				if ( $target !== $lock_path ) {
					return null;
				}
				++$lock_chmod_calls;
				if ( 'contended' === $scenario ) {
					$contender = self::open_handle( $target, 'r+b' );
					self::assertNotFalse( $contender );
					self::assertTrue( flock( $contender, LOCK_EX | LOCK_NB ) );
					$stat = fstat( $contender );
					self::assertIsArray( $stat );
					$contender_stat = $stat;
				} elseif ( 'ciphertext_exists' === $scenario ) {
					self::write_fixture( $path, 'concurrent-ciphertext', 0600 );
				}

				return 'repaired' === $scenario ? null : false;
			},
			on_remove_file: static function ( string $target ) use ( $lock_path, &$lock_unlink_calls, &$unlink_observed_lock_ex ): ?bool {
				if ( $target === $lock_path ) {
					++$lock_unlink_calls;
					$unlink_observed_lock_ex = self::is_exclusively_locked( $target );
				}

				return null;
			}
		);

		try {
			if ( 'repaired' === $scenario ) {
				self::save_classic_credential( $secrets, 'init_cleanup_cred', 'init-cleanup-secret-canary' );
				self::assertSame( 1, $lock_chmod_calls );
				self::assertSame( 0, $lock_unlink_calls );
				self::assertFileExists( $lock_path );
				self::assert_file_mode( $lock_path, 0600 );
				self::assertSame( 'init-cleanup-secret-canary', $secrets->credential_material( 'gh', 'init_cleanup_cred' )['secret'] ?? null );

				return;
			}

			self::assert_storage_unavailable(
				static fn (): string => self::save_classic_credential( $secrets, 'init_cleanup_cred', 'init-cleanup-secret-canary' ),
				'Failed chmod on a non-0600 created lock must abort: ' . $scenario,
				expected_reason: SecretsStorageUnavailable::REASON_LOCK_UNUSABLE
			);
			self::assertSame( 1, $lock_chmod_calls );

			if ( 'uncontended' === $scenario ) {
				self::assertSame( 1, $lock_unlink_calls );
				self::assertTrue( $unlink_observed_lock_ex );
				self::assert_store_pair( $path, false );
			} elseif ( 'contended' === $scenario ) {
				self::assertSame( 0, $lock_unlink_calls );
				self::assertFileExists( $lock_path );
				$remaining_stat = self::lstat_fixture( $lock_path );
				self::assertIsArray( $contender_stat );
				self::assertSame( $contender_stat['dev'], $remaining_stat['dev'] );
				self::assertSame( $contender_stat['ino'], $remaining_stat['ino'] );
			} else {
				self::assertSame( 0, $lock_unlink_calls );
				self::assert_store_pair( $path, true );
			}
		} finally {
			self::close_handle( $contender, true );
		}
	}

	public function test_uninstall_refuses_when_active_directory_is_replaced_before_lock_acquisition(): void {
		$root        = $this->temp_dir( 'uninstall-dir-swap' );
		$active_dir  = $root . '/.ran-booster/0123456789abcdef0123456789abcdef';
		$staged_dir  = $root . '/replacement-leaf';
		$parked_dir  = $root . '/original-leaf';
		$active_path = $active_dir . '/ran-booster-store.json';

		self::make_dir( $active_dir );
		self::make_dir( $staged_dir );

		$key_store = $this->key_store( $active_path );
		self::save_classic_credential( $this->real_secrets( $active_path, $key_store ), 'swap_cred', 'swap-secret-canary' );
		// Seed the replacement directory with a valid 0600 store and lock so only directory-inode verification can reject it.
		self::copy_store_pair( $active_path, $staged_dir . '/ran-booster-store.json' );

		$swap_applied = false;
		$raced        = $this->hooked_secrets(
			$active_path,
			$key_store,
			on_effective_user_id: static function () use ( $active_dir, $staged_dir, $parked_dir, &$swap_applied ): void {
				if ( $swap_applied ) {
					return;
				}
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Trigger the directory-swap race deterministically at the exact pre-lock verification call.
				$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 5 );
				if ( 'verified_private_directory_stat' === ( $frames[2]['function'] ?? null )
					&& 'delete_managed_storage' === ( $frames[3]['function'] ?? null )
				) {
					$swap_applied = true;
					foreach ( array( array( $active_dir, $parked_dir ), array( $staged_dir, $active_dir ) ) as [$from, $to] ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Simulate an overlapping directory swap between pre-lock stat and LOCK_EX acquisition.
						self::assertTrue( rename( $from, $to ) );
					}
				}
			}
		);

		self::assert_storage_unavailable(
			static fn () => $raced->delete_managed_storage( true ),
			'Uninstall must refuse when the active directory inode is replaced before LOCK_EX.',
			'directory changed before removal'
		);

		self::assertTrue( $swap_applied );
		self::assertDirectoryExists( $active_dir );
		self::assert_store_pair( $active_path, true );
		self::assertNotNull( $key_store->load( false ) );
	}

	public function test_purge_expired_credentials_avoids_creating_lock_file_when_empty_or_unexpired(): void {
		[$path, $secrets] = $this->factory_store( 'purge-noop', 'secrets.php' );

		// Empty storage returns without creating a sidecar or lock file.
		self::assertSame( array(), $secrets->purge_expired_credentials() );
		self::assert_store_pair( $path, false );

		// Non-expired credential reads under shared lock without acquiring an exclusive lock or rewriting the sidecar.
		self::save_self_destruct_credential( $secrets, 'active_profile', 'active-secret-canary', '2099-01-01' );
		$stat_before = self::lstat_fixture( $path );
		$shared_lock = self::open_handle( $path . '.lock', 'rb' );
		self::assertIsResource( $shared_lock );
		self::assertTrue( flock( $shared_lock, LOCK_SH | LOCK_NB ) );
		try {
			self::assertSame( array(), $secrets->purge_expired_credentials() );
		} finally {
			self::close_handle( $shared_lock, true );
		}
		self::assertSame( $stat_before['ino'], self::lstat_fixture( $path )['ino'] );
	}

	/** @return list<array{bool, bool}> */
	public static function unavailable_runtime_provider(): array {
		return array(
			array( false, false ),
			array( true, true ),
		);
	}

	#[DataProvider( 'unavailable_runtime_provider' )]
	public function test_unavailable_runtime_keeps_display_and_package_only_paths_bootstrap_safe( bool $sodium, bool $multisite ): void {
		$secrets = $this->secrets( $sodium, $multisite );

		self::assertSame( array(), $secrets->credential_profiles( 'gh' ) );
		self::assertSame( array(), $secrets->webhook_profiles( 'gh' ) );
		self::assertFalse( $secrets->verify_and_secure() );
		self::assertSame( array(), $secrets->import_credentials_if_absent( new PackageBlueprint( array() ) ) );
	}

	/** @return array<string, array{\Closure(SecretsFile): mixed}> */
	public static function managed_operation_provider(): array {
		return array(
			'has_available_credential'                  => array( static fn ( SecretsFile $s ): bool => $s->has_available_credential( 'gh', 'managed-id' ) ),
			'has_available_credential_invalid_provider' => array( static fn ( SecretsFile $s ): bool => $s->has_available_credential( 'invalid-provider' ) ),
			'credential_material'                       => array( static fn ( SecretsFile $s ): ?array => $s->credential_material( 'gh', 'managed-id' ) ),
			'credential_write'                          => array( static fn ( SecretsFile $s ): string => $s->save_credential( 'gh', null, array(), 'secret-canary' ) ),
			'credential_delete'                         => array( static fn ( SecretsFile $s ): bool => $s->delete_credential( 'gh', 'managed-id' ) ),
			'webhook_material'                          => array( static fn ( SecretsFile $s ): array => $s->webhook_materials( 'gh' ) ),
			'webhook_write'                             => array( static fn ( SecretsFile $s ): string => $s->save_webhook( 'gh', null, array(), 'secret-canary' ) ),
			'webhook_delete'                            => array( static fn ( SecretsFile $s ): bool => $s->delete_webhook( 'gh', 'managed-id' ) ),
			'temporary_credential'                      => array( static fn ( SecretsFile $s ): mixed => $s->with_temporary_credential( 'gh', array(), 'secret-canary', static fn (): null => null ) ),
			'storage_ready'                             => array(
				static function ( SecretsFile $s ): void {
					$s->assert_managed_storage_ready();
				},
			),
			'credential_material_invalid_provider'      => array( static fn ( SecretsFile $s ): ?array => $s->credential_material( 'invalid-provider' ) ),
			'credential_write_invalid_provider'         => array( static fn ( SecretsFile $s ): string => $s->save_credential( 'invalid-provider', null, array(), 'secret-canary' ) ),
			'credential_delete_invalid_id'              => array( static fn ( SecretsFile $s ): bool => $s->delete_credential( 'gh', '' ) ),
			'webhook_write_invalid_provider'            => array( static fn ( SecretsFile $s ): string => $s->save_webhook( 'invalid-provider', null, array(), 'secret-canary' ) ),
			'webhook_delete_invalid_id'                 => array( static fn ( SecretsFile $s ): bool => $s->delete_webhook( 'gh', '' ) ),
		);
	}

	/** @param \Closure(SecretsFile): mixed $operation */
	#[DataProvider( 'managed_operation_provider' )]
	public function test_unavailable_runtime_blocks_managed_credential_and_webhook_use_with_safe_errors( \Closure $operation ): void {
		$secrets = $this->secrets( false, false );

		$failure = self::assert_storage_unavailable(
			static fn (): mixed => $operation( $secrets ),
			'Managed secret use must fail closed when the runtime is unsupported.',
			'Sodium extension is missing',
			SecretsStorageUnavailable::REASON_GENERIC
		);

		self::assertStringNotContainsString( 'secret-canary', $failure->getMessage() );
		self::assertStringNotContainsString( '/srv/', $failure->getMessage() );
		self::assert_trace_redacts( $failure, 'secret-canary' );
	}

	public function test_unavailable_runtime_redacts_imported_credential_arguments_from_the_whole_trace(): void {
		$canary     = 'import-trace-secret-canary';
		$identity   = array(
			'type'       => 'plugin',
			'identifier' => 'example/example.php',
		);
		$package    = new BlueprintPackage( 'plugin', $identity['identifier'], 'Example Plugin', 'gh', 'repository-id', 'example/example', 'main', null );
		$credential = new BlueprintCredential( 'gh', 'Imported credential', 'classic', array( 'owner' => '' ), $canary, array( $identity ) );
		$blueprint  = new PackageBlueprint( array( $package ), array( $credential ) );

		$failure = self::assert_storage_unavailable(
			fn (): array => $this->secrets( false, false )->import_credentials_if_absent( $blueprint, $credential ),
			'Credential import must fail closed when the runtime is unavailable.'
		);
		self::assert_trace_redacts( $failure, $canary );
	}

	public function test_explicit_constant_credential_bypasses_unavailable_runtime(): void {
		$token   = 'ghp_constantsecretcanary0123456789abcdef';
		$secrets = new SecretsFile(
			constants: array( 'RAN_BOOSTER_GH_TOKEN' => $token ),
			provider_policies: ShippedSecretPolicyCatalog::create(),
			availability: new SecretsRuntimeAvailability( false, false )
		);

		self::assertTrue( $secrets->has_available_credential( 'gh', SecretsFile::CONSTANT_PROFILE ) );
		$material = $secrets->credential_material( 'gh', SecretsFile::CONSTANT_PROFILE );
		self::assertNotNull( $material );
		self::assertSame( $token, $material['secret'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_confirmed_uninstall_validates_identity_deletes_complete_store_and_preserves_incomplete_store(): void {
		// 1. Missing WP_UNINSTALL_PLUGIN constant is rejected before defining the constant.
		$missing = self::assert_throws(
			\LogicException::class,
			static fn (): SecretsRuntimeAvailability => SecretsRuntimeAvailability::for_confirmed_uninstall( '/srv/wp-content/plugins/ran-booster/ran-booster.php' ),
			'Missing WP_UNINSTALL_PLUGIN must fail.'
		);
		self::assertStringContainsString( 'cleanup context is unavailable', $missing->getMessage() );

		// 2. Define WordPress uninstall identity, verify unrelated same-basename rejection and valid context.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'WP_UNINSTALL_PLUGIN', 'renamed-booster/ran-booster.php' );

		$mismatched = self::assert_throws(
			\LogicException::class,
			static fn (): SecretsRuntimeAvailability => SecretsRuntimeAvailability::for_confirmed_uninstall( '/srv/wp-content/plugins/other-plugin/ran-booster.php' ),
			'Unrelated same-basename plugin must fail.'
		);
		self::assertStringContainsString( 'cleanup context is unavailable', $mismatched->getMessage() );

		$availability = SecretsRuntimeAvailability::for_confirmed_uninstall( plugin_file: '/srv/wp-content/plugins/renamed-booster/ran-booster.php' );
		self::assertSame( 'available', $availability->code() );
		self::assertTrue( $availability->is_available() );

		// 3. Confirmed uninstall authenticates and deletes a complete sidecar and key.
		[$path, $secrets, $key_store] = $this->sidecar_store( 'converted-uninstall-delete' );
		self::save_classic_credential( $secrets, 'pre_conversion', 'pre-conversion-secret-canary' );
		self::assert_store_pair( $path, true );
		self::assertNotNull( $key_store->load( false ) );

		$confirmed = $this->real_secrets( $path, $key_store, $availability );
		$confirmed->assert_managed_storage_deletable();
		self::assert_store_pair( $path, true );
		self::assertNotNull( $key_store->load( false ) );

		$confirmed->delete_managed_storage();
		self::assert_store_pair( $path, false );
		self::assertNull( $key_store->load( false ) );

		// 4. Confirmed uninstall preserves incomplete sidecar material when its DB key is missing.
		[$incomplete_path, $incomplete_secrets, $incomplete_key_store] = $this->sidecar_store( 'converted-uninstall-incomplete' );
		self::save_classic_credential( $incomplete_secrets, 'pre_conversion', 'pre-conversion-secret-canary' );
		self::drop_stored_key( $incomplete_key_store );

		$confirmed_incomplete = $this->real_secrets( $incomplete_path, $incomplete_key_store, $availability );
		$failure              = self::assert_storage_unavailable(
			static fn () => $confirmed_incomplete->assert_managed_storage_deletable(),
			'Incomplete converted-install material must stop uninstall.',
			'incomplete',
			'storage_key_missing'
		);
		self::assertStringNotContainsString( $incomplete_path, $failure->getMessage() );
		self::assert_store_pair( $incomplete_path, true );
	}

	public function test_deletion_preflight_rejects_recoverable_partial_stores_but_deletes_safe_lock_only_residue(): void {
		[, $key_only, $key_store] = $this->sidecar_store( 'preflight-key-only' );
		$key                      = $key_store->load_or_create()['key'];
		self::assert_storage_unavailable(
			static fn () => $key_only->assert_managed_storage_deletable(),
			'Incomplete managed storage must fail the deletion preflight.',
			'incomplete',
			'storage_lock_missing'
		);
		self::assertSame( $key, $key_store->load( false ) );

		[$lock_path, $lock_only] = $this->sidecar_store( 'preflight-lock-only' );
		self::write_fixture( $lock_path . '.lock', '', 0600 );
		self::assertFalse( $lock_only->has_healthy_managed_storage() );
		$lock_only->assert_managed_storage_deletable();
		$lock_only->delete_managed_storage();
		self::assertFileDoesNotExist( $lock_path . '.lock' );

		[$missing_path, $missing_lock, $missing_key_store] = $this->sidecar_store( 'preflight-missing-lock' );
		self::save_classic_credential( $missing_lock, 'pre_conversion', 'pre-conversion-secret-canary' );
		self::unlink_fixture( $missing_path . '.lock' );
		self::assert_storage_unavailable(
			static fn () => $missing_lock->assert_managed_storage_deletable(),
			'Incomplete managed storage must fail the deletion preflight.',
			'incomplete',
			'storage_lock_missing'
		);
		self::assertFileExists( $missing_path );
		self::assertNotNull( $missing_key_store->load( false ) );
	}

	/** @return array<string, array{string, bool}> */
	public static function orphaned_reset_provider(): array {
		return array(
			'orphaned key without existing lock' => array( 'key', false ),
			'orphaned key with existing lock'    => array( 'key', true ),
			'orphaned ciphertext'                => array( 'ciphertext', false ),
		);
	}

	#[DataProvider( 'orphaned_reset_provider' )]
	public function test_explicit_orphaned_reset_rechecks_state_and_leaves_managed_lock_for_fresh_initialization(
		string $kind,
		bool $existing_lock
	): void {
		[$path, $secrets, $key_store] = $this->sidecar_store( 'orphaned-' . $kind . '-reset' );
		if ( 'key' === $kind ) {
			$old_key = $key_store->load_or_create()['key'];
			if ( $existing_lock ) {
				self::write_fixture( $path . '.lock', '', 0600 );
			}
			self::assertTrue( $secrets->can_reset_orphaned_key_at( $path ) );
			$secrets->reset_orphaned_key_at( $path );
			self::assertFalse( $secrets->can_reset_orphaned_key_at( $path ) );
		} else {
			self::save_classic_credential( $secrets, 'orphaned-ciphertext', 'orphaned-ciphertext-secret-canary' );
			$old_key = self::drop_stored_key( $key_store );
			self::assertTrue( $secrets->can_reset_orphaned_ciphertext_at( $path ) );
			$secrets->reset_orphaned_ciphertext_at( $path );
			self::assertFalse( $secrets->can_reset_orphaned_ciphertext_at( $path ) );
		}

		self::assertNull( $key_store->load( false ) );
		self::assertFileDoesNotExist( $path );
		self::assertFileExists( $path . '.lock' );
		self::assert_file_mode( $path . '.lock', 0600 );

		self::save_classic_credential( $secrets, 'fresh-profile', 'fresh-secret-canary' );
		self::assertFileExists( $path );
		self::assertNotNull( $key_store->load( false ) );
		self::assertNotSame( $old_key, $key_store->load( false ) );
		self::assertTrue( $secrets->has_healthy_managed_storage() );
	}

	public function test_orphaned_ciphertext_reset_refuses_reappeared_database_key_or_untrusted_file(): void {
		[$path, $secrets, $key_store] = $this->sidecar_store( 'orphaned-ciphertext-refuse' );
		self::save_classic_credential( $secrets, 'restored-key', 'restored-key-secret-canary' );
		self::drop_stored_key( $key_store );
		self::assertTrue( $secrets->can_reset_orphaned_ciphertext_at( $path ) );

		$key_store->load_or_create();
		self::assertFalse( $secrets->can_reset_orphaned_ciphertext_at( $path ) );
		self::assert_storage_unavailable(
			static fn () => $secrets->reset_orphaned_ciphertext_at( $path ),
			'A restored database key must stop ciphertext reset.',
			'changed'
		);
		self::assertFileExists( $path );

		self::drop_stored_key( $key_store );
		self::set_mode( $path, 0660 );
		self::assert_storage_unavailable(
			static fn () => $secrets->reset_orphaned_ciphertext_at( $path ),
			'An insecure ciphertext file must stop reset.',
			'invalid encrypted Booster secrets file'
		);
		self::assertFileExists( $path );
	}

	public function test_orphaned_key_reset_refuses_changed_path_restored_ciphertext_or_untrusted_lock(): void {
		[$path, $secrets, $key_store] = $this->sidecar_store( 'orphaned-key-refuse' );
		$key                          = $key_store->load_or_create()['key'];

		self::assertFalse( $secrets->can_reset_orphaned_key_at( $path . '.changed' ) );
		self::write_fixture( $path, '{}', 0600 );
		self::assertFalse( $secrets->can_reset_orphaned_key_at( $path ) );
		self::assert_storage_unavailable(
			static fn () => $secrets->reset_orphaned_key_at( $path ),
			'Restored ciphertext must stop the orphaned-key reset.',
			'changed'
		);
		self::assertSame( $key, $key_store->load( false ) );

		[$untrusted_path, $untrusted_secrets, $untrusted_key_store] = $this->sidecar_store( 'orphaned-key-untrusted-lock' );
		$untrusted_key = $untrusted_key_store->load_or_create()['key'];
		self::write_fixture( $untrusted_path . '.lock', '', 0660 );

		self::assert_storage_unavailable(
			static fn () => $untrusted_secrets->reset_orphaned_key_at( $untrusted_path ),
			'An insecure existing lock must block reset.',
			'secure'
		);
		self::assert_file_mode( $untrusted_path . '.lock', 0660 );
		self::assertSame( $untrusted_key, $untrusted_key_store->load( false ) );
	}

	public function test_orphaned_key_reset_preserves_a_key_that_changes_before_exact_deletion(): void {
		$path      = $this->temp_dir( 'orphaned-key-rotated' ) . '/ran-booster-store.json';
		$key_store = new class() extends SiteKeyStore {
			public string $key;
			public bool $repaired_autoload = false;

			public function __construct() {
				$this->key = random_bytes( 32 );
			}

			public function load( bool $repair_autoload = true ): string {
				$this->repaired_autoload = $this->repaired_autoload || $repair_autoload;

				return $this->key;
			}

			public function load_or_create(): array {
				return array(
					'key'     => $this->key,
					'created' => false,
				);
			}

			public function delete_exact( #[\SensitiveParameter] string $key ): bool {
				if ( hash_equals( $this->key, $key ) ) {
					$this->key = random_bytes( 32 );
				}

				return false;
			}
		};
		$old_key   = $key_store->key;
		$secrets   = $this->real_secrets( $path, $key_store );

		self::assert_storage_unavailable(
			static fn () => $secrets->reset_orphaned_key_at( $path ),
			'A replaced database key must not be treated as the exact orphaned key.',
			'could not be removed safely'
		);
		self::assertFalse( $key_store->repaired_autoload );
		self::assertNotSame( $old_key, $key_store->key );
		self::assertFileDoesNotExist( $path );
		self::assertFileExists( $path . '.lock' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_automatic_configured_store_reads_writes_and_deletes_when_document_root_is_unset(): void {
		$root               = $this->temp_dir( 'cli-store' );
		$temporary_boundary = $this->temp_dir( 'cli-temp' );
		$site               = $root . '/home/site';
		$wordpress          = $site . '/public_html/blog';
		$content            = $wordpress . '/wp-content';
		$real_plugins       = $site . '/real-plugins';
		$plugins_link       = $site . '/plugins-link';
		$private            = $site . '/.ran-booster/' . str_repeat( 'a', 32 );
		$store_path         = $private . '/ran-booster-store.json';
		$wp_config          = $wordpress . '/wp-config.php';
		$this->reset_keys[] = $store_path;

		self::make_dir( $content . '/plugins/ran-booster' );
		self::make_dir( $real_plugins );
		self::assertTrue( symlink( $real_plugins, $plugins_link ) );
		self::make_dir( $private );
		self::write_fixture( $wp_config, "<?php\n/* That's all, stop editing! Happy publishing. */\n", 0600 );
		( new WpConfigSecretsPathWriter() )->write( $wp_config, $store_path );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Model the WordPress runtime constants in this isolated process test.
		define( 'ABSPATH', $wordpress . '/' );
		define( 'WP_CONTENT_DIR', $content );
		define( 'WP_PLUGIN_DIR', $plugins_link );
		require $wp_config;
		unset( $_SERVER['DOCUMENT_ROOT'] );
		self::assertSame(
			array(
				'path'   => $store_path,
				'source' => SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC,
			),
			( new SecretsStorageProvisioner() )->configuration_facts()
		);

		$secrets = new SecretsFile(
			null,
			array(),
			ShippedSecretPolicyCatalog::create(),
			SecretsFileTestFactory::key_store( $store_path ),
			new EncryptedSecretsEnvelopeCodec(),
			new PrivateLocationCandidateResolver( $temporary_boundary ),
			new SecretsRuntimeAvailability( true, false )
		);

		self::save_classic_credential( $secrets, 'cli_profile', 'cli-cron-secret-canary' );
		$material = $secrets->credential_material( 'gh', 'cli_profile' );
		self::assertIsArray( $material );
		self::assertSame( 'cli-cron-secret-canary', $material['secret'] ?? null );

		$_SERVER['DOCUMENT_ROOT'] = '';
		self::assertTrue( $secrets->has_healthy_managed_storage() );

		unset( $_SERVER['DOCUMENT_ROOT'] );
		$secrets->delete_managed_storage();
		self::assert_store_pair( $store_path, false );
	}

	private function temp_dir( string $prefix ): string {
		$root = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-' . $prefix . '-' . bin2hex( random_bytes( 8 ) );
		self::make_dir( $root );
		$this->temp_dirs[] = $root;

		return $root;
	}

	private function key_store( string $path ): InMemorySiteKeyStore {
		$this->reset_keys[] = $path;

		return new InMemorySiteKeyStore( $path );
	}

	/** @return array{string, SecretsFile} */
	private function factory_store( string $prefix, string $filename ): array {
		$path               = $this->temp_dir( $prefix ) . '/' . $filename;
		$this->reset_keys[] = $path;

		return array( $path, SecretsFileTestFactory::create( $path, array(), ShippedSecretPolicyCatalog::create() ) );
	}

	/** @return array{string, SecretsFile, InMemorySiteKeyStore} */
	private function sidecar_store( string $prefix ): array {
		$path      = $this->temp_dir( $prefix ) . '/ran-booster-store.json';
		$key_store = $this->key_store( $path );

		return array( $path, $this->real_secrets( $path, $key_store ), $key_store );
	}

	/**
	 * Build a SecretsFile test double with optional overrides for lock/permission/unlink hooks.
	 *
	 * @param (\Closure(): void)|null              $on_effective_user_id
	 * @param (\Closure(string): (bool|null))|null $on_change_permissions
	 * @param (\Closure(string): (bool|null))|null $on_remove_file
	 */
	private function hooked_secrets(
		string $path,
		SiteKeyStore $key_store,
		?\Closure $on_effective_user_id = null,
		?\Closure $on_change_permissions = null,
		?\Closure $on_remove_file = null
	): SecretsFile {
		return new class( $path, $key_store, $on_effective_user_id, $on_change_permissions, $on_remove_file ) extends SecretsFile {
			public function __construct(
				string $path,
				SiteKeyStore $key_store,
				private readonly ?\Closure $on_effective_user_id,
				private readonly ?\Closure $on_change_permissions,
				private readonly ?\Closure $on_remove_file
			) {
				parent::__construct(
					$path,
					array(),
					ShippedSecretPolicyCatalog::create(),
					$key_store,
					new EncryptedSecretsEnvelopeCodec(),
					availability: new SecretsRuntimeAvailability( true, false )
				);
			}

			protected function effective_user_id(): ?int {
				if ( null !== $this->on_effective_user_id ) {
					( $this->on_effective_user_id )();
				}

				return parent::effective_user_id();
			}

			protected function change_permissions( string $path, int $mode ): bool {
				$result = null !== $this->on_change_permissions ? ( $this->on_change_permissions )( $path ) : null;

				return is_bool( $result ) ? $result : parent::change_permissions( $path, $mode );
			}

			protected function remove_file( string $path ): bool {
				$result = null !== $this->on_remove_file ? ( $this->on_remove_file )( $path ) : null;

				return is_bool( $result ) ? $result : parent::remove_file( $path );
			}
		};
	}

	/** @param callable(): mixed $action */
	private static function assert_storage_unavailable(
		callable $action,
		string $failure_message,
		?string $expected_fragment = null,
		?string $expected_reason = null
	): SecretsStorageUnavailable {
		$failure = self::assert_throws( SecretsStorageUnavailable::class, $action, $failure_message );
		if ( null !== $expected_fragment ) {
			self::assertStringContainsString( $expected_fragment, $failure->getMessage() );
		}
		if ( null !== $expected_reason ) {
			self::assertSame( $expected_reason, $failure->reason() );
		}

		return $failure;
	}

	private static function assert_trace_redacts( \Throwable $failure, string $secret ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Inspect exception trace bytes to prove secret redaction; no production logging occurs.
		self::assertStringNotContainsString( $secret, var_export( $failure->getTrace(), true ) );
	}

	private static function assert_store_pair( string $path, bool $exists ): void {
		if ( $exists ) {
			self::assertFileExists( $path );
			self::assertFileExists( $path . '.lock' );

			return;
		}
		self::assertFileDoesNotExist( $path );
		self::assertFileDoesNotExist( $path . '.lock' );
	}

	private static function assert_file_mode( string $path, int $expected_mode ): void {
		self::assertSame( $expected_mode, self::lstat_fixture( $path )['mode'] & 07777 );
	}

	private static function drop_stored_key( InMemorySiteKeyStore $key_store ): string {
		$key = $key_store->load( false );
		self::assertNotNull( $key );
		self::assertTrue( $key_store->delete_exact( $key ) );

		return $key;
	}

	/** @param array<string, mixed> $extra */
	private static function save_classic_credential(
		SecretsFile $secrets,
		string $id,
		?string $secret,
		array $extra = array(),
		bool $require_existing = false
	): string {
		return $secrets->save_credential(
			'gh',
			$id,
			array_replace(
				array(
					'label'         => 'Credential ' . $id,
					'kind'          => 'classic',
					'configuration' => array(),
				),
				$extra
			),
			$secret,
			false,
			$require_existing
		);
	}

	private static function save_self_destruct_credential(
		SecretsFile $secrets,
		string $id,
		string $secret,
		string $destroy_on,
		?string $provider_expiry = null
	): void {
		self::save_classic_credential(
			$secrets,
			$id,
			$secret,
			array(
				'self_destruct' => true,
				'destroy_on'    => $destroy_on,
			)
		);
		if ( null !== $provider_expiry ) {
			self::assertTrue(
				$secrets->record_credential_provider_expiry(
					'gh',
					$id,
					$provider_expiry,
					$secrets->credential_material_tag( 'gh', $id ) ?? ''
				)
			);
		}
	}

	private static function make_dir( string $directory ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $directory, 0700, true ) );
	}

	private static function write_fixture( string $path, string $contents, ?int $mode = null, ?int $mtime = null ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $path, $contents ) );
		if ( null !== $mode ) {
			self::set_mode( $path, $mode );
		}
		if ( null !== $mtime ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Backdate fixture past the 300s staleness window.
			self::assertTrue( touch( $path, $mtime ) );
		}
	}

	private static function set_mode( string $path, int $mode, bool $assert = true ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by private-path assertions and cleanup.
		$changed = chmod( $path, $mode );
		if ( $assert ) {
			self::assertTrue( $changed );
		}
	}

	private static function unlink_fixture( string $path, bool $assert = true ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable native filesystem entries owned by this fixture.
		$removed = unlink( $path );
		if ( $assert ) {
			self::assertTrue( $removed );
		}
	}

	private static function copy_store_pair( string $source_store, string $target_store ): void {
		foreach ( array( '', '.lock' ) as $suffix ) {
			self::assertTrue( copy( $source_store . $suffix, $target_store . $suffix ) );
			self::set_mode( $target_store . $suffix, 0600 );
		}
	}

	/** @return array<int|string, int> */
	private static function lstat_fixture( string $path ): array {
		clearstatcache( true, $path );
		$stat = lstat( $path );
		self::assertIsArray( $stat );

		return $stat;
	}

	/** @return resource|false */
	private static function open_handle( string $path, string $mode ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Open disposable native lock fixture handle for flock/fstat verification.
		return fopen( $path, $mode );
	}

	private static function close_handle( mixed $handle, bool $unlock = false ): void {
		if ( ! is_resource( $handle ) ) {
			return;
		}
		if ( $unlock ) {
			flock( $handle, LOCK_UN );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close disposable native lock fixture handle.
		fclose( $handle );
	}

	private static function is_exclusively_locked( string $path ): bool {
		$probe = is_file( $path ) ? self::open_handle( $path, 'r+b' ) : false;
		if ( false === $probe ) {
			return false;
		}
		$locked = ! flock( $probe, LOCK_EX | LOCK_NB );
		self::close_handle( $probe, ! $locked );

		return $locked;
	}

	private function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			if ( ! is_link( $path ) && 0 === ( (int) fileperms( $path ) & 0200 ) ) {
				self::set_mode( $path, 0600, false );
			}
			self::unlink_fixture( $path, false );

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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $path );
	}

	private function secrets( bool $sodium, bool $multisite ): SecretsFile {
		return new SecretsFile(
			constants: array(),
			provider_policies: new ProviderSecretPolicyCatalog(),
			availability: new SecretsRuntimeAvailability( $sodium, $multisite )
		);
	}

	private function real_secrets(
		string $path,
		SiteKeyStore $key_store,
		?SecretsRuntimeAvailability $availability = null
	): SecretsFile {
		return new SecretsFile(
			$path,
			array(),
			ShippedSecretPolicyCatalog::create(),
			$key_store,
			new EncryptedSecretsEnvelopeCodec(),
			availability: $availability ?? new SecretsRuntimeAvailability( true, false )
		);
	}
}
