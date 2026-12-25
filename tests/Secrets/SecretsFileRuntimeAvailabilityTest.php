<?php

declare(strict_types=1);

namespace RAN\Tests\Secrets;

// Test-only inspection proves PHP exception arguments redact secret material.

use PHPUnit\Framework\AssertionFailedError;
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

/**
 * Verifies runtime availability, retention, deletion, and CLI/cron store operations for SecretsFile.
 */
final class SecretsFileRuntimeAvailabilityTest extends TestCase {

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

	public function test_self_destruct_credential_is_withheld_and_physically_purged_after_deadline(): void {
		[, $secrets] = $this->factory_store( 'self-destruct', 'secrets.php' );
		self::save_classic_credential(
			$secrets,
			'expired_profile',
			'self-destruct-secret-canary',
			array(
				'self_destruct' => true,
				'destroy_on'    => '2020-01-01',
			)
		);

		self::assertArrayNotHasKey( 'expired_profile', $secrets->credential_profiles( 'gh' ) );
		self::assertNull( $secrets->credential_material( 'gh', 'expired_profile' ) );
		self::assertSame( array( 'gh' => array( 'expired_profile' ) ), $secrets->purge_expired_credentials() );
		self::assertSame( array(), $secrets->credential_profiles( 'gh' ) );
	}

	public function test_destroyed_credential_refuses_secret_retention_but_allows_fresh_replacement(): void {
		[, $secrets] = $this->factory_store( 'resurrection', 'ran-booster-store.json' );
		self::save_classic_credential(
			$secrets,
			'expired_manual',
			'retired-manual-secret-canary',
			array(
				'self_destruct' => true,
				'destroy_on'    => '2020-01-01',
			)
		);
		self::save_classic_credential(
			$secrets,
			'expired_provider',
			'retired-provider-secret-canary',
			array(
				'self_destruct' => true,
				'destroy_on'    => '2099-01-01',
			)
		);
		self::assertTrue(
			$secrets->record_credential_provider_expiry(
				'gh',
				'expired_provider',
				'2020-01-01',
				$secrets->credential_material_tag( 'gh', 'expired_provider' ) ?? ''
			)
		);
		$original_tag = $secrets->credential_material_tag( 'gh', 'expired_manual' );

		foreach ( array( 'expired_manual', 'expired_provider' ) as $expired_id ) {
			foreach ( array( null, '' ) as $blank_secret ) {
				$failure = self::assert_throws(
					\RuntimeException::class,
					static function () use ( $secrets, $expired_id, $blank_secret ): void {
						$secrets->save_credential(
							'gh',
							$expired_id,
							array(
								'label'         => 'Attempted resurrection',
								'kind'          => 'classic',
								'configuration' => array(),
								'self_destruct' => false,
							),
							$blank_secret
						);
					},
					'Retaining a destroyed credential secret must be refused.'
				);
				self::assertSame( 'A destroyed repository credential secret cannot be retained.', $failure->getMessage() );
				self::assertNull( $secrets->credential_material( 'gh', $expired_id ) );
				self::assertArrayNotHasKey( $expired_id, $secrets->credential_profiles( 'gh' ) );
			}
		}

		// Supplying a fresh replacement secret preserves the profile ID and never returns the retired secret.
		$replaced_id = $secrets->save_credential(
			'gh',
			'expired_manual',
			array(
				'label'         => 'Replaced credential',
				'kind'          => 'classic',
				'configuration' => array(),
				'self_destruct' => false,
			),
			'fresh-replacement-secret-canary',
			false,
			true
		);
		self::assertSame( 'expired_manual', $replaced_id );
		$material = $secrets->credential_material( 'gh', 'expired_manual' );
		self::assertIsArray( $material );
		self::assertSame( 'fresh-replacement-secret-canary', $material['secret'] );
		self::assertNotSame( $original_tag, $secrets->credential_material_tag( 'gh', 'expired_manual' ) );
	}

	public function test_lock_protected_writes_maintenance_and_uninstall_sweep_only_verified_temporary_files(): void {
		$root             = $this->temp_dir( 'temp-sweep' );
		$directory        = $root . '/custom-secrets';
		$outside          = $root . '/outside-target.txt';
		$hardlink_source  = $root . '/hardlink-source.txt';
		$path             = $directory . '/ran-booster-store.json';
		$stale_time       = time() - 600;
		$stale_write      = $directory . '/.ran-booster-0123456789abcdef01234567';
		$stale_pre_chmod  = $directory . '/.ran-booster-0123456789abcdef76543210';
		$stale_maint      = $directory . '/.ran-booster-111111111111111111111111';
		$fresh_temp       = $directory . '/.ran-booster-fedcba9876543210fedcba98';
		$symlink_temp     = $directory . '/.ran-booster-aaaaaaaaaaaaaaaaaaaaaaaa';
		$hardlink_temp    = $directory . '/.ran-booster-bbbbbbbbbbbbbbbbbbbbbbbb';
		$preserved_modes  = array(
			$directory . '/.ran-booster-0123456789abcdef' => 0600,
			$directory . '/.ran-booster-0123456789abcdef0123456789abcdef' => 0600,
			$directory . '/.ran-booster-ABCDEF0123456789ABCDEF01' => 0600,
			$directory . '/.ran-booster-222222222222222222222222' => 0664,
			$directory . '/.ran-booster-333333333333333333333333' => 0700,
			$directory . '/.ran-booster-444444444444444444444444' => 0400,
			$directory . '/.ran-booster-555555555555555555555555' => 0604,
			$directory . '/operator-note.txt'             => 0600,
			$directory . '/.ran-booster-notes.txt'        => 0600,
		);
		$always_preserved = array_merge( array_keys( $preserved_modes ), array( $outside, $hardlink_temp ) );

		self::make_dir( $directory );
		self::write_fixture( $outside, 'keep-outside' );
		self::write_fixture( $stale_write, 'fixture', 0600, $stale_time );
		self::write_fixture( $stale_pre_chmod, 'fixture', 0644, $stale_time );
		self::write_fixture( $fresh_temp, 'fixture', 0600 );
		foreach ( $preserved_modes as $fixture_path => $mode ) {
			self::write_fixture( $fixture_path, 'fixture', $mode, $stale_time );
		}
		self::assertTrue( symlink( $outside, $symlink_temp ) );
		self::write_fixture( $hardlink_source, 'hard-linked' );
		self::assertTrue( link( $hardlink_source, $hardlink_temp ) );

		$assert_preserved = static function () use ( $always_preserved, $symlink_temp ): void {
			foreach ( $always_preserved as $preserved ) {
				self::assertFileExists( $preserved );
			}
			self::assertTrue( is_link( $symlink_temp ) );
		};

		$this->reset_keys[] = $path;
		$secrets            = SecretsFileTestFactory::create( $path, array(), ShippedSecretPolicyCatalog::create() );

		// Store write sweeps stale 24-hex 0600/0644 temp files under LOCK_EX while sparing fresh, wrong-length, wrong-mode, symlink, hardlink and unrelated files.
		self::save_classic_credential( $secrets, 'active_profile', 'active-secret-canary' );
		self::assertFileDoesNotExist( $stale_write );
		self::assertFileDoesNotExist( $stale_pre_chmod );
		self::assertFileExists( $fresh_temp );
		$assert_preserved();

		// verify_and_secure() also sweeps stale verified 24-hex temp files under LOCK_EX.
		self::write_fixture( $stale_maint, 'stale-maint', 0600, $stale_time );
		$secrets->verify_and_secure();
		self::assertFileDoesNotExist( $stale_maint );
		self::assertFileExists( $fresh_temp );

		// Uninstall sweeps even fresh verified 24-hex temp files while preserving custom directory, wrong-length/wrong-mode files, symlinks, hardlinks and unrelated files.
		$secrets->delete_managed_storage( false );
		self::assertFileDoesNotExist( $path );
		self::assertFileDoesNotExist( $path . '.lock' );
		self::assertFileDoesNotExist( $fresh_temp );
		$assert_preserved();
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

		// Seed active store, then clone its exact ciphertext, lock and DB key to a sibling leaf (staging/production clone model).
		$active_secrets = $this->real_secrets( $active, $active_key_store );
		$other_secrets  = $this->real_secrets( $other, $other_key_store );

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
		self::assertFileExists( $cloned_sibling );
		self::assertFileExists( $cloned_sibling . '.lock' );
		self::assertSame( 'active-secret', $cloned_secrets->credential_material( 'gh', 'active_cred' )['secret'] ?? null );
		self::assertFileExists( $other );
		self::assertFileExists( $other . '.lock' );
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

	public function test_empty_leaf_uninstall_acquires_target_lock_and_failed_ciphertext_unlink_preserves_lock_and_key(): void {
		$base      = $this->temp_dir( 'uninstall-lock' ) . '/.ran-booster';
		$empty_set = $base . '/0123456789abcdef0123456789abcdef/ran-booster-store.json';
		$live_set  = $base . '/fedcba9876543210fedcba9876543210/ran-booster-store.json';
		$temp_file = dirname( $empty_set ) . '/.ran-booster-abcdef0123456789abcdef01';
		$htaccess  = $base . '/.htaccess';

		self::make_dir( dirname( $empty_set ) );
		self::make_dir( dirname( $live_set ) );
		self::write_fixture( $temp_file, 'crashed-temp', 0600 );
		self::write_fixture( $htaccess, "Require all denied\n" );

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

		// Prove failed ciphertext removal preserves ciphertext, lock, DB key and automatic directory tree.
		$live_key     = $this->key_store( $live_set );
		$live_secrets = $this->hooked_secrets(
			$live_set,
			$live_key,
			on_remove_file: static fn ( string $target ): ?bool => $target === $live_set ? false : null
		);
		self::save_classic_credential( $live_secrets, 'live_cred', 'live-secret-canary' );

		self::assert_storage_unavailable(
			static fn () => $live_secrets->delete_managed_storage( true ),
			'Failed ciphertext removal must abort delete_managed_storage().',
			'Could not remove the encrypted Booster secrets file safely.'
		);

		self::assertFileExists( $live_set );
		self::assertFileExists( $live_set . '.lock' );
		self::assertNotNull( $live_key->load( false ) );
		self::assertSame( 'live-secret-canary', $live_secrets->credential_material( 'gh', 'live_cred' )['secret'] ?? null );
		self::assertFileExists( $htaccess );
		self::assertDirectoryExists( $base );

		// Once ciphertext removal succeeds, retry cleans up active leaf, deny stub and empty root.
		$this->real_secrets( $live_set, $live_key )->delete_managed_storage( true );
		self::assertFileDoesNotExist( $live_set );
		self::assertFileDoesNotExist( $live_set . '.lock' );
		self::assertNull( $live_key->load( false ) );
		self::assertDirectoryDoesNotExist( dirname( $live_set ) );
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
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Probe the newly created lock before fstat/flock to verify it is immediately usable at 0600.
				$peer = fopen( $lock_path, 'r+b' );
				if ( false === $peer ) {
					return;
				}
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
					flock( $peer, LOCK_UN );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close concurrent probe handle after observing 0600 mode and lockability.
				fclose( $peer );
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

	public function test_non_0600_created_lock_cleanup_requires_lock_ex_and_absent_ciphertext(): void {
		$directory = $this->temp_dir( 'lock-init-cleanup' ) . '/private';
		$path      = $directory . '/ran-booster-store.json';
		$lock_path = $path . '.lock';
		self::make_dir( $directory );

		$lock_chmod_calls        = 0;
		$lock_unlink_calls       = 0;
		$unlink_observed_lock_ex = false;
		$make_secrets            = function (
			bool $fail_lock_chmod,
			?\Closure $on_lock_chmod = null
		) use (
			$path,
			$lock_path,
			&$lock_chmod_calls,
			&$lock_unlink_calls,
			&$unlink_observed_lock_ex
		): SecretsFile {
			$widen_created_lock      = true;
			$lock_chmod_calls        = 0;
			$lock_unlink_calls       = 0;
			$unlink_observed_lock_ex = false;

			return $this->hooked_secrets(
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
				on_change_permissions: static function ( string $target ) use ( $lock_path, $fail_lock_chmod, $on_lock_chmod, &$lock_chmod_calls ): ?bool {
					if ( $target !== $lock_path ) {
						return null;
					}
					++$lock_chmod_calls;
					if ( null !== $on_lock_chmod ) {
						$on_lock_chmod( $target );
					}

					return $fail_lock_chmod ? false : null;
				},
				on_remove_file: static function ( string $target ) use ( $lock_path, &$lock_unlink_calls, &$unlink_observed_lock_ex ): ?bool {
					if ( $target === $lock_path ) {
						++$lock_unlink_calls;
						$unlink_observed_lock_ex = self::is_exclusively_locked( $target );
					}

					return null;
				}
			);
		};
		$save_attempt            = static fn ( SecretsFile $target ) => self::save_classic_credential( $target, 'init_cleanup_cred', 'init-cleanup-secret-canary' );

		$contender = false;
		try {
			// 1. Uncontended non-0600 lock with failed chmod acquires LOCK_EX before unlinking cleanly.
			$uncontended = $make_secrets( true );
			self::assert_storage_unavailable(
				static fn () => $save_attempt( $uncontended ),
				'Failed chmod on a non-0600 created lock must abort.',
				expected_reason: SecretsStorageUnavailable::REASON_LOCK_UNUSABLE
			);
			self::assertSame( 1, $lock_chmod_calls );
			self::assertSame( 1, $lock_unlink_calls );
			self::assertTrue( $unlink_observed_lock_ex );
			self::assertFileDoesNotExist( $lock_path );
			self::assertFileDoesNotExist( $path );

			// 2. When another request holds LOCK_EX on the non-0600 lock, failed chmod cleanup must NOT unlink it.
			$contender_stat = null;
			$contended      = $make_secrets(
				true,
				static function ( string $locked ) use ( &$contender, &$contender_stat ): void {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Simulate a concurrent request holding LOCK_EX on the lock inode.
					$contender = fopen( $locked, 'r+b' );
					self::assertNotFalse( $contender );
					self::assertTrue( flock( $contender, LOCK_EX | LOCK_NB ) );
					$stat = fstat( $contender );
					self::assertIsArray( $stat );
					$contender_stat = $stat;
				}
			);
			self::assert_storage_unavailable(
				static fn () => $save_attempt( $contended ),
				'Failed chmod while contended must still abort.',
				expected_reason: SecretsStorageUnavailable::REASON_LOCK_UNUSABLE
			);
			self::assertSame( 0, $lock_unlink_calls );
			self::assertFileExists( $lock_path );
			$remaining_stat = self::lstat_fixture( $lock_path );
			self::assertIsArray( $contender_stat );
			self::assertSame( $contender_stat['dev'], $remaining_stat['dev'] );
			self::assertSame( $contender_stat['ino'], $remaining_stat['ino'] );

			if ( is_resource( $contender ) ) {
				flock( $contender, LOCK_UN );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release simulated concurrent lock handle before next scenario.
				fclose( $contender );
				$contender = false;
			}
			self::unlink_fixture( $lock_path );

			// 3. When ciphertext already exists, failed chmod cleanup must NOT unlink the lock.
			$with_ciphertext = $make_secrets(
				true,
				static function () use ( $path ): void {
					self::write_fixture( $path, 'concurrent-ciphertext', 0600 );
				}
			);
			self::assert_storage_unavailable(
				static fn () => $save_attempt( $with_ciphertext ),
				'Failed chmod when ciphertext exists must still abort.',
				expected_reason: SecretsStorageUnavailable::REASON_LOCK_UNUSABLE
			);
			self::assertSame( 0, $lock_unlink_calls );
			self::assertFileExists( $lock_path );
			self::assertFileExists( $path );
			self::unlink_fixture( $path );
			self::unlink_fixture( $lock_path );

			// 4. When chmod succeeds on a non-0600 created lock, repair to 0600 completes and retry succeeds.
			$repaired = $make_secrets( false );
			$save_attempt( $repaired );
			self::assertSame( 1, $lock_chmod_calls );
			self::assertFileExists( $lock_path );
			$repaired_stat = self::lstat_fixture( $lock_path );
			self::assertSame( 0600, $repaired_stat['mode'] & 07777 );
			self::assertSame( 'init-cleanup-secret-canary', $repaired->credential_material( 'gh', 'init_cleanup_cred' )['secret'] ?? null );
		} finally {
			if ( is_resource( $contender ) ) {
				flock( $contender, LOCK_UN );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Ensure simulated concurrent lock handle is always closed on failure.
				fclose( $contender );
			}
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
					// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Simulate an overlapping directory swap between pre-lock stat and LOCK_EX acquisition.
					rename( $active_dir, $parked_dir );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Place a distinct directory inode at the active leaf path before LOCK_EX opens its lock.
					rename( $staged_dir, $active_dir );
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
		self::assertFileExists( $active_path );
		self::assertFileExists( $active_path . '.lock' );
		self::assertNotNull( $key_store->load( false ) );
	}

	public function test_failed_temporary_file_unlink_during_uninstall_preserves_store_lock_and_key_for_retry(): void {
		$base      = $this->temp_dir( 'uninstall-temp-fail' ) . '/.ran-booster';
		$active    = $base . '/0123456789abcdef0123456789abcdef/ran-booster-store.json';
		$temp_file = dirname( $active ) . '/.ran-booster-0123456789abcdef01234567';
		$htaccess  = $base . '/.htaccess';

		self::make_dir( dirname( $active ) );
		self::write_fixture( $htaccess, "Require all denied\n" );

		$key_store = $this->key_store( $active );
		$secrets   = $this->hooked_secrets(
			$active,
			$key_store,
			on_remove_file: static fn ( string $target ): ?bool => $target === $temp_file ? false : null
		);

		self::save_classic_credential( $secrets, 'temp_fail_cred', 'temp-fail-secret-canary' );
		self::write_fixture( $temp_file, 'crashed-temp', 0600 );

		self::assert_storage_unavailable(
			static fn () => $secrets->delete_managed_storage( true ),
			'Failed temporary-file unlink must abort uninstall before deleting ciphertext, key or lock.',
			'temporary encrypted Booster secrets files safely'
		);

		self::assertFileExists( $temp_file );
		self::assertFileExists( $active );
		self::assertFileExists( $active . '.lock' );
		self::assertNotNull( $key_store->load( false ) );
		self::assertSame( 'temp-fail-secret-canary', $secrets->credential_material( 'gh', 'temp_fail_cred' )['secret'] ?? null );
		self::assertFileExists( $htaccess );
		self::assertDirectoryExists( $base );

		// Retry succeeds once the temporary file can be unlinked.
		$this->real_secrets( $active, $key_store )->delete_managed_storage( true );

		self::assertFileDoesNotExist( $temp_file );
		self::assertFileDoesNotExist( $active );
		self::assertFileDoesNotExist( $active . '.lock' );
		self::assertNull( $key_store->load( false ) );
		self::assertDirectoryDoesNotExist( dirname( $active ) );
		self::assertFileDoesNotExist( $htaccess );
		self::assertDirectoryDoesNotExist( $base );
	}

	public function test_provider_expiry_can_only_shorten_self_destruct_retention(): void {
		[, $secrets] = $this->factory_store( 'self-destruct-provider', 'secrets.php' );
		self::save_classic_credential(
			$secrets,
			'provider_expiry',
			'self-destruct-provider-secret-canary',
			array(
				'self_destruct' => true,
				'destroy_on'    => '2030-01-01',
			)
		);
		self::assertTrue(
			$secrets->record_credential_provider_expiry(
				'gh',
				'provider_expiry',
				'2020-01-01',
				$secrets->credential_material_tag( 'gh', 'provider_expiry' ) ?? ''
			)
		);

		self::assertNull( $secrets->credential_material( 'gh', 'provider_expiry' ) );
		self::assertSame( array( 'gh' => array( 'provider_expiry' ) ), $secrets->purge_expired_credentials() );
	}

	public function test_purge_expired_credentials_avoids_creating_lock_file_when_empty_or_unexpired(): void {
		[$path, $secrets] = $this->factory_store( 'purge-noop', 'secrets.php' );

		// Empty storage returns without creating a sidecar or lock file.
		self::assertSame( array(), $secrets->purge_expired_credentials() );
		self::assertFileDoesNotExist( $path );
		self::assertFileDoesNotExist( $path . '.lock' );

		// Non-expired credential reads under shared lock without acquiring an exclusive lock or rewriting the sidecar.
		self::save_classic_credential(
			$secrets,
			'active_profile',
			'active-secret-canary',
			array(
				'self_destruct' => true,
				'destroy_on'    => '2099-01-01',
			)
		);
		$stat_before = stat( $path );
		self::assertIsArray( $stat_before );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Hold a real shared lock so an accidental LOCK_EX escalation would block.
		$shared_lock = fopen( $path . '.lock', 'rb' );
		self::assertIsResource( $shared_lock );
		self::assertTrue( flock( $shared_lock, LOCK_SH | LOCK_NB ) );
		try {
			self::assertSame( array(), $secrets->purge_expired_credentials() );
		} finally {
			flock( $shared_lock, LOCK_UN );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close fixture shared-lock descriptor.
			fclose( $shared_lock );
		}
		clearstatcache( true, $path );
		$stat_after = stat( $path );
		self::assertIsArray( $stat_after );
		self::assertSame( $stat_before['ino'], $stat_after['ino'] );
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

	/** @return list<array{string}> */
	public static function managed_operation_provider(): array {
		return array(
			array( 'has_available_credential' ),
			array( 'has_available_credential_invalid_provider' ),
			array( 'credential_material' ),
			array( 'credential_write' ),
			array( 'credential_delete' ),
			array( 'webhook_material' ),
			array( 'webhook_write' ),
			array( 'webhook_delete' ),
			array( 'temporary_credential' ),
			array( 'storage_ready' ),
			array( 'credential_material_invalid_provider' ),
			array( 'credential_write_invalid_provider' ),
			array( 'credential_delete_invalid_id' ),
			array( 'webhook_write_invalid_provider' ),
			array( 'webhook_delete_invalid_id' ),
		);
	}

	#[DataProvider( 'managed_operation_provider' )]
	public function test_unavailable_runtime_blocks_managed_credential_and_webhook_use_with_safe_errors( string $operation ): void {
		$secrets = $this->secrets( false, false );

		$failure = self::assert_storage_unavailable(
			static function () use ( $secrets, $operation ): void {
				match ( $operation ) {
					'has_available_credential' => $secrets->has_available_credential( 'gh', 'managed-id' ),
					'has_available_credential_invalid_provider' => $secrets->has_available_credential( 'invalid-provider' ),
					'credential_material' => $secrets->credential_material( 'gh', 'managed-id' ),
					'credential_write'    => $secrets->save_credential( 'gh', null, array(), 'secret-canary' ),
					'credential_delete'   => $secrets->delete_credential( 'gh', 'managed-id' ),
					'webhook_material'    => $secrets->webhook_materials( 'gh' ),
					'webhook_write'       => $secrets->save_webhook( 'gh', null, array(), 'secret-canary' ),
					'webhook_delete'      => $secrets->delete_webhook( 'gh', 'managed-id' ),
					'credential_material_invalid_provider' => $secrets->credential_material( 'invalid-provider' ),
					'credential_write_invalid_provider' => $secrets->save_credential( 'invalid-provider', null, array(), 'secret-canary' ),
					'credential_delete_invalid_id' => $secrets->delete_credential( 'gh', '' ),
					'webhook_write_invalid_provider' => $secrets->save_webhook( 'invalid-provider', null, array(), 'secret-canary' ),
					'webhook_delete_invalid_id' => $secrets->delete_webhook( 'gh', '' ),
					'temporary_credential' => $secrets->with_temporary_credential(
						'gh',
						array(),
						'secret-canary',
						static fn (): null => null
					),
					'storage_ready'       => $secrets->assert_managed_storage_ready(),
					default               => throw new \UnhandledMatchError( 'Unknown managed-operation fixture.' ),
				};
			},
			'Managed secret use must fail closed when the runtime is unsupported.',
			'Sodium extension is missing',
			SecretsStorageUnavailable::REASON_GENERIC
		);

		self::assertStringNotContainsString( 'secret-canary', $failure->getMessage() );
		self::assertStringNotContainsString( '/srv/', $failure->getMessage() );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Inspect exception trace bytes to prove secret redaction; no production logging occurs.
		self::assertStringNotContainsString( 'secret-canary', var_export( $failure->getTrace(), true ) );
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
			fn () => $this->secrets( false, false )->import_credentials_if_absent( $blueprint, $credential ),
			'Credential import must fail closed when the runtime is unavailable.'
		);
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Inspect exception trace bytes to prove secret redaction; no production logging occurs.
		self::assertStringNotContainsString( $canary, var_export( $failure->getTrace(), true ) );
	}

	public function test_explicit_constant_credential_bypasses_unavailable_runtime(): void {
		$secrets = new SecretsFile(
			constants: array( 'RAN_BOOSTER_GITHUB_TOKEN' => 'constant-secret-canary' ),
			provider_policies: ShippedSecretPolicyCatalog::create(),
			availability: new SecretsRuntimeAvailability( false, false )
		);

		self::assertTrue( $secrets->has_available_credential( 'gh', SecretsFile::CONSTANT_PROFILE ) );
		$material = $secrets->credential_material( 'gh', SecretsFile::CONSTANT_PROFILE );
		self::assertNotNull( $material );
		self::assertSame( 'constant-secret-canary', $material['secret'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_confirmed_uninstall_gets_adeletion_only_single_site_availability_context(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'WP_UNINSTALL_PLUGIN', 'renamed-booster/ran-booster.php' );

		$availability = SecretsRuntimeAvailability::for_confirmed_uninstall(
			plugin_file: '/srv/wp-content/plugins/renamed-booster/ran-booster.php'
		);

		self::assertSame( 'available', $availability->code() );
		self::assertTrue( $availability->is_available() );
	}

	/** @return array<string, array{?string}> */
	public static function invalid_uninstall_identity_provider(): array {
		return array(
			'unrelated same basename' => array( 'other-plugin/ran-booster.php' ),
			'missing constant'        => array( null ),
		);
	}

	#[DataProvider( 'invalid_uninstall_identity_provider' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_confirmed_uninstall_rejects_invalid_word_press_identity( ?string $uninstall_constant ): void {
		if ( null !== $uninstall_constant ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
			define( 'WP_UNINSTALL_PLUGIN', $uninstall_constant );
		}

		$this->expectException( \LogicException::class );
		$this->expectExceptionMessage( 'cleanup context is unavailable' );
		SecretsRuntimeAvailability::for_confirmed_uninstall(
			'/srv/wp-content/plugins/ran-booster/ran-booster.php'
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_confirmed_converted_uninstall_authenticates_and_deletes_areal_sidecar_and_key(): void {
		[$path, $secrets, $key_store] = $this->sidecar_store( 'converted-uninstall' );
		self::save_classic_credential( $secrets, 'pre_conversion', 'pre-conversion-secret-canary' );
		self::assertFileExists( $path );
		self::assertFileExists( $path . '.lock' );
		self::assertNotNull( $key_store->load( false ) );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'WP_UNINSTALL_PLUGIN', 'renamed-booster/ran-booster.php' );
		$confirmed = $this->real_secrets(
			$path,
			$key_store,
			SecretsRuntimeAvailability::for_confirmed_uninstall( '/srv/wp-content/plugins/renamed-booster/ran-booster.php' )
		);
		$confirmed->assert_managed_storage_deletable();
		self::assertFileExists( $path );
		self::assertFileExists( $path . '.lock' );
		self::assertNotNull( $key_store->load( false ) );

		$confirmed->delete_managed_storage();
		self::assertFileDoesNotExist( $path );
		self::assertFileDoesNotExist( $path . '.lock' );
		self::assertNull( $key_store->load( false ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_confirmed_converted_uninstall_preserves_incomplete_sidecar_material(): void {
		[$path, $secrets, $key_store] = $this->sidecar_store( 'converted-uninstall' );
		self::save_classic_credential( $secrets, 'pre_conversion', 'pre-conversion-secret-canary' );
		$key = $key_store->load( false );
		self::assertNotNull( $key );
		self::assertTrue( $key_store->delete_exact( $key ) );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'WP_UNINSTALL_PLUGIN', 'ran-booster/ran-booster.php' );

		$confirmed = $this->real_secrets(
			$path,
			$key_store,
			SecretsRuntimeAvailability::for_confirmed_uninstall( '/srv/wp-content/plugins/ran-booster/ran-booster.php' )
		);
		$failure   = self::assert_storage_unavailable(
			static fn () => $confirmed->assert_managed_storage_deletable(),
			'Incomplete converted-install material must stop uninstall.',
			'incomplete',
			'storage_key_missing'
		);
		self::assertStringNotContainsString( $path, $failure->getMessage() );
		self::assertFileExists( $path );
		self::assertFileExists( $path . '.lock' );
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
		self::assertTrue( $key_store->delete_exact( $key ) );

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
		$missing_key = $missing_key_store->load( false );
		self::assertNotNull( $missing_key );
		self::assertTrue( $missing_key_store->delete_exact( $missing_key ) );
	}

	/** @return array<string, array{bool}> */
	public static function orphaned_key_lock_provider(): array {
		return array(
			'without existing lock' => array( false ),
			'with existing lock'    => array( true ),
		);
	}

	#[DataProvider( 'orphaned_key_lock_provider' )]
	public function test_explicit_orphaned_key_reset_rechecks_state_and_leaves_the_managed_lock_for_fresh_initialization( bool $existing_lock ): void {
		[$path, $secrets, $key_store] = $this->sidecar_store( 'orphaned-key-reset' );
		$old_key                      = $key_store->load_or_create()['key'];
		if ( $existing_lock ) {
			self::write_fixture( $path . '.lock', '', 0600 );
		}

		self::assertTrue( $secrets->can_reset_orphaned_key_at( $path ) );
		$secrets->reset_orphaned_key_at( $path );

		self::assertNull( $key_store->load( false ) );
		self::assertFileDoesNotExist( $path );
		self::assertFileExists( $path . '.lock' );
		clearstatcache( true, $path . '.lock' );
		self::assertSame( 0600, fileperms( $path . '.lock' ) & 0777 );
		self::assertFalse( $secrets->can_reset_orphaned_key_at( $path ) );

		self::save_classic_credential( $secrets, 'fresh-profile', 'fresh-secret-canary' );
		self::assertFileExists( $path );
		self::assertNotNull( $key_store->load( false ) );
		self::assertNotSame( $old_key, $key_store->load( false ) );
		self::assertTrue( $secrets->has_healthy_managed_storage() );
	}

	public function test_explicit_orphaned_ciphertext_reset_rechecks_state_and_leaves_the_managed_lock_for_fresh_initialization(): void {
		[$path, $secrets, $key_store] = $this->sidecar_store( 'orphaned-ciphertext-reset' );
		self::save_classic_credential( $secrets, 'orphaned-ciphertext', 'orphaned-ciphertext-secret-canary' );
		$old_key = $key_store->load( false );
		self::assertNotNull( $old_key );
		self::assertTrue( $key_store->delete_exact( $old_key ) );

		self::assertTrue( $secrets->can_reset_orphaned_ciphertext_at( $path ) );
		$secrets->reset_orphaned_ciphertext_at( $path );

		self::assertFileDoesNotExist( $path );
		self::assertFileExists( $path . '.lock' );
		self::assertNull( $key_store->load( false ) );
		self::assertFalse( $secrets->can_reset_orphaned_ciphertext_at( $path ) );

		self::save_classic_credential( $secrets, 'fresh-after-ciphertext-reset', 'fresh-after-ciphertext-reset-secret-canary' );
		self::assertFileExists( $path );
		self::assertNotNull( $key_store->load( false ) );
		self::assertTrue( $secrets->has_healthy_managed_storage() );
	}

	public function test_orphaned_ciphertext_reset_refuses_areappeared_database_key_or_untrusted_file(): void {
		[$path, $secrets, $key_store] = $this->sidecar_store( 'orphaned-ciphertext-refuse' );
		self::save_classic_credential( $secrets, 'restored-key', 'restored-key-secret-canary' );
		$key = $key_store->load( false );
		self::assertNotNull( $key );
		self::assertTrue( $key_store->delete_exact( $key ) );
		self::assertTrue( $secrets->can_reset_orphaned_ciphertext_at( $path ) );

		$key_store->load_or_create();
		self::assertFalse( $secrets->can_reset_orphaned_ciphertext_at( $path ) );
		self::assert_storage_unavailable(
			static fn () => $secrets->reset_orphaned_ciphertext_at( $path ),
			'A restored database key must stop ciphertext reset.',
			'changed'
		);
		self::assertFileExists( $path );

		$restored = $key_store->load( false );
		self::assertNotNull( $restored );
		self::assertTrue( $key_store->delete_exact( $restored ) );
		self::set_mode( $path, 0660 );
		self::assert_storage_unavailable(
			static fn () => $secrets->reset_orphaned_ciphertext_at( $path ),
			'An insecure ciphertext file must stop reset.',
			'invalid encrypted Booster secrets file'
		);
		self::assertFileExists( $path );
	}

	public function test_orphaned_key_reset_refuses_achanged_path_or_restored_ciphertext(): void {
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
	}

	public function test_orphaned_key_reset_does_not_repair_an_untrusted_existing_lock(): void {
		[$path, $secrets, $key_store] = $this->sidecar_store( 'orphaned-key-untrusted-lock' );
		$key                          = $key_store->load_or_create()['key'];
		self::write_fixture( $path . '.lock', '', 0660 );

		self::assert_storage_unavailable(
			static fn () => $secrets->reset_orphaned_key_at( $path ),
			'An insecure existing lock must block reset.',
			'secure'
		);
		self::assertSame( 0660, fileperms( $path . '.lock' ) & 0777 );
		self::assertSame( $key, $key_store->load( false ) );
	}

	public function test_orphaned_key_reset_preserves_akey_that_changes_before_exact_deletion(): void {
		$path      = $this->temp_dir( 'orphaned-key-rotated' ) . '/ran-booster-store.json';
		$key_store = new class() extends SiteKeyStore {
			public string $key;

			public function __construct() {
				$this->key = random_bytes( 32 );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of load retains the production method contract; these inputs do not affect this controlled result.
			public function load( bool $repair_autoload = true ): string {
				return $this->key;
			}

			public function load_or_create(): array {
				return array(
					'key'     => $this->key,
					'created' => false,
				);
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of delete_exact retains the production method contract; these inputs do not affect this controlled result.
			public function delete_exact( #[\SensitiveParameter] string $key ): bool {
				$this->key = random_bytes( 32 );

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
		self::assertFileDoesNotExist( $store_path );
		self::assertFileDoesNotExist( $store_path . '.lock' );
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

	/**
	 * Create a factory-built SecretsFile fixture (preserving default runtime availability).
	 *
	 * @return array{string, SecretsFile}
	 */
	private function factory_store( string $prefix, string $filename ): array {
		$path               = $this->temp_dir( $prefix ) . '/' . $filename;
		$this->reset_keys[] = $path;

		return array( $path, SecretsFileTestFactory::create( $path, array(), ShippedSecretPolicyCatalog::create() ) );
	}

	/**
	 * Create an explicit single-site SecretsFile fixture with a resettable in-memory key store.
	 *
	 * @return array{string, SecretsFile, InMemorySiteKeyStore}
	 */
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
				if ( null !== $this->on_change_permissions ) {
					$result = ( $this->on_change_permissions )( $path );
					if ( is_bool( $result ) ) {
						return $result;
					}
				}

				return parent::change_permissions( $path, $mode );
			}

			protected function remove_file( string $path ): bool {
				if ( null !== $this->on_remove_file ) {
					$result = ( $this->on_remove_file )( $path );
					if ( is_bool( $result ) ) {
						return $result;
					}
				}

				return parent::remove_file( $path );
			}
		};
	}

	/**
	 * Assert that an action throws the expected throwable without swallowing PHPUnit failures.
	 *
	 * @template T of \Throwable
	 * @param class-string<T>   $expected_class
	 * @param callable(): mixed $action
	 * @return T
	 */
	private static function assert_throws(
		string $expected_class,
		callable $action,
		string $failure_message,
		?string $expected_fragment = null
	): \Throwable {
		try {
			$action();
		} catch ( \Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof $expected_class ) {
				throw $failure;
			}
			if ( null !== $expected_fragment ) {
				self::assertStringContainsString( $expected_fragment, $failure->getMessage() );
			}

			return $failure;
		}

		self::fail( $failure_message );
	}

	/**
	 * Assert that an action throws SecretsStorageUnavailable with optional message and reason checks.
	 *
	 * @param callable(): mixed $action
	 */
	private static function assert_storage_unavailable(
		callable $action,
		string $failure_message,
		?string $expected_fragment = null,
		?string $expected_reason = null
	): SecretsStorageUnavailable {
		$failure = self::assert_throws( SecretsStorageUnavailable::class, $action, $failure_message, $expected_fragment );
		if ( null !== $expected_reason ) {
			self::assertSame( $expected_reason, $failure->reason() );
		}

		return $failure;
	}

	/**
	 * Save a classic GitHub credential fixture with optional profile overrides.
	 *
	 * @param array<string, mixed> $extra
	 */
	private static function save_classic_credential(
		SecretsFile $secrets,
		string $id,
		string $secret,
		array $extra = array()
	): void {
		$secrets->save_credential(
			'gh',
			$id,
			array_merge(
				array(
					'label'         => 'Credential ' . $id,
					'kind'          => 'classic',
					'configuration' => array(),
				),
				$extra
			),
			$secret
		);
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

	private static function set_mode( string $path, int $mode ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $path, $mode ) );
	}

	private static function unlink_fixture( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable native fixture entry between scenario assertions.
		self::assertTrue( unlink( $path ) );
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

	private static function is_exclusively_locked( string $path ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Probe non-blocking flock to prove LOCK_EX is held during cleanup.
		$probe = is_file( $path ) ? fopen( $path, 'r+b' ) : false;
		if ( false === $probe ) {
			return false;
		}
		$locked = ! flock( $probe, LOCK_EX | LOCK_NB );
		if ( ! $locked ) {
			flock( $probe, LOCK_UN );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close non-blocking flock probe handle.
		fclose( $probe );

		return $locked;
	}

	/**
	 * Recursively remove a disposable test directory tree.
	 */
	private function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			if ( ! is_link( $path ) && 0 === ( (int) fileperms( $path ) & 0200 ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore writable mode so cleanup can remove read-only fixture files.
				chmod( $path, 0600 );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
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
