<?php

declare(strict_types=1);

namespace RAN\Tests\Secrets;

// Test-only inspection proves PHP exception arguments redact secret material.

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

	public function test_self_destruct_credential_is_withheld_and_physically_purged_after_deadline(): void {
		$directory = sys_get_temp_dir() . '/ran-booster-self-destruct-' . bin2hex( random_bytes( 8 ) );
		$path      = $directory . '/secrets.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$secrets = SecretsFileTestFactory::create( $path, array(), ShippedSecretPolicyCatalog::create() );
		$secrets->save_credential(
			'gh',
			'expired_profile',
			array(
				'label'         => 'Temporary credential',
				'kind'          => 'classic',
				'configuration' => array(),
				'self_destruct' => true,
				'destroy_on'    => '2020-01-01',
			),
			'self-destruct-secret-canary'
		);

		self::assertArrayNotHasKey( 'expired_profile', $secrets->credential_profiles( 'gh' ) );
		self::assertNull( $secrets->credential_material( 'gh', 'expired_profile' ) );
		self::assertSame( array( 'gh' => array( 'expired_profile' ) ), $secrets->purge_expired_credentials() );
		self::assertSame( array(), $secrets->credential_profiles( 'gh' ) );

		InMemorySiteKeyStore::reset( $path );
		foreach ( array( $path, $path . '.lock' ) as $file ) {
			if ( is_file( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
				unlink( $file );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $directory );
	}

	public function test_destroyed_credential_refuses_secret_retention_but_allows_fresh_replacement(): void {
		$directory = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-resurrection-' . bin2hex( random_bytes( 8 ) );
		$path      = $directory . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$secrets = SecretsFileTestFactory::create( $path, array(), ShippedSecretPolicyCatalog::create() );

		try {
			$secrets->save_credential(
				'gh',
				'expired_manual',
				array(
					'label'         => 'Expired manual',
					'kind'          => 'classic',
					'configuration' => array(),
					'self_destruct' => true,
					'destroy_on'    => '2020-01-01',
				),
				'retired-manual-secret-canary'
			);
			$secrets->save_credential(
				'gh',
				'expired_provider',
				array(
					'label'         => 'Expired provider',
					'kind'          => 'classic',
					'configuration' => array(),
					'self_destruct' => true,
					'destroy_on'    => '2099-01-01',
				),
				'retired-provider-secret-canary'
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
					try {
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
						self::fail( 'Retaining a destroyed credential secret must be refused.' );
					} catch ( \RuntimeException $failure ) {
						self::assertSame( 'A destroyed repository credential secret cannot be retained.', $failure->getMessage() );
					}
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
		} finally {
			InMemorySiteKeyStore::reset( $path );
			$this->remove_tree( $directory );
		}
	}

	public function test_lock_protected_writes_maintenance_and_uninstall_sweep_only_verified_temporary_files(): void {
		$root      = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-temp-sweep-' . bin2hex( random_bytes( 8 ) );
		$directory = $root . '/custom-secrets';
		$outside   = $root . '/outside-target.txt';
		$path      = $directory . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable private storage fixture.
		self::assertTrue( mkdir( $directory, 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create external target to verify symlinks are never unlinked or followed.
		self::assertNotFalse( file_put_contents( $outside, 'keep-outside' ) );

		$stale_write_temp         = $directory . '/.ran-booster-0123456789abcdef01234567';
		$stale_pre_chmod_temp     = $directory . '/.ran-booster-0123456789abcdef76543210';
		$stale_maint_temp         = $directory . '/.ran-booster-111111111111111111111111';
		$fresh_temp               = $directory . '/.ran-booster-fedcba9876543210fedcba98';
		$short_16hex_temp         = $directory . '/.ran-booster-0123456789abcdef';
		$long_32hex_temp          = $directory . '/.ran-booster-0123456789abcdef0123456789abcdef';
		$upper_24hex_temp         = $directory . '/.ran-booster-ABCDEF0123456789ABCDEF01';
		$group_writable_temp      = $directory . '/.ran-booster-222222222222222222222222';
		$executable_temp          = $directory . '/.ran-booster-333333333333333333333333';
		$readonly_temp            = $directory . '/.ran-booster-444444444444444444444444';
		$world_only_readable_temp = $directory . '/.ran-booster-555555555555555555555555';
		$symlink_temp             = $directory . '/.ran-booster-aaaaaaaaaaaaaaaaaaaaaaaa';
		$hardlink_source          = $root . '/hardlink-source.txt';
		$hardlink_temp            = $directory . '/.ran-booster-bbbbbbbbbbbbbbbbbbbbbbbb';
		$unrelated_file           = $directory . '/operator-note.txt';
		$non_hex_dotfile          = $directory . '/.ran-booster-notes.txt';

		$stale_time = time() - 600;
		$fixtures   = array(
			$stale_write_temp         => array( 0600, true ),
			$stale_pre_chmod_temp     => array( 0644, true ),
			$fresh_temp               => array( 0600, false ),
			$short_16hex_temp         => array( 0600, true ),
			$long_32hex_temp          => array( 0600, true ),
			$upper_24hex_temp         => array( 0600, true ),
			$group_writable_temp      => array( 0664, true ),
			$executable_temp          => array( 0700, true ),
			$readonly_temp            => array( 0400, true ),
			$world_only_readable_temp => array( 0604, true ),
			$unrelated_file           => array( 0600, true ),
			$non_hex_dotfile          => array( 0600, true ),
		);
		foreach ( $fixtures as $fixture_path => $settings ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed fixture file for temporary-file sweep boundary assertions.
			self::assertNotFalse( file_put_contents( $fixture_path, 'fixture' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set exact POSIX mode required by temporary-file mode boundary checks.
			self::assertTrue( chmod( $fixture_path, $settings[0] ) );
			if ( $settings[1] ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Backdate fixture past the 300s staleness window.
				self::assertTrue( touch( $fixture_path, $stale_time ) );
			}
		}
		self::assertTrue( symlink( $outside, $symlink_temp ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed hard-linked file to verify nlink > 1 is never swept.
		self::assertNotFalse( file_put_contents( $hardlink_source, 'hard-linked' ) );
		self::assertTrue( link( $hardlink_source, $hardlink_temp ) );

		$secrets = SecretsFileTestFactory::create( $path, array(), ShippedSecretPolicyCatalog::create() );

		try {
			// Store write sweeps stale 24-hex 0600/0644 temp files under LOCK_EX while sparing fresh, wrong-length, wrong-mode, symlink, hardlink and unrelated files.
			$secrets->save_credential(
				'gh',
				'active_profile',
				array(
					'label'         => 'Active',
					'kind'          => 'classic',
					'configuration' => array(),
				),
				'active-secret-canary'
			);
			self::assertFileDoesNotExist( $stale_write_temp );
			self::assertFileDoesNotExist( $stale_pre_chmod_temp );
			self::assertFileExists( $fresh_temp );
			foreach ( array( $short_16hex_temp, $long_32hex_temp, $upper_24hex_temp, $group_writable_temp, $executable_temp, $readonly_temp, $world_only_readable_temp, $outside, $hardlink_temp, $unrelated_file, $non_hex_dotfile ) as $preserved ) {
				self::assertFileExists( $preserved );
			}
			self::assertTrue( is_link( $symlink_temp ) );

			// verify_and_secure() also sweeps stale verified 24-hex temp files under LOCK_EX.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed stale crash temporary file for maintenance sweep proof.
			self::assertNotFalse( file_put_contents( $stale_maint_temp, 'stale-maint' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set private 0600 permissions on simulated crash temp file.
			self::assertTrue( chmod( $stale_maint_temp, 0600 ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Backdate stale crash temporary file past the 300s staleness window.
			self::assertTrue( touch( $stale_maint_temp, $stale_time ) );
			$secrets->verify_and_secure();
			self::assertFileDoesNotExist( $stale_maint_temp );
			self::assertFileExists( $fresh_temp );

			// Uninstall sweeps even fresh verified 24-hex temp files while preserving custom directory, wrong-length/wrong-mode files, symlinks, hardlinks and unrelated files.
			$secrets->delete_managed_storage( false );
			self::assertFileDoesNotExist( $path );
			self::assertFileDoesNotExist( $path . '.lock' );
			self::assertFileDoesNotExist( $fresh_temp );
			foreach ( array( $short_16hex_temp, $long_32hex_temp, $upper_24hex_temp, $group_writable_temp, $executable_temp, $readonly_temp, $world_only_readable_temp, $outside, $hardlink_temp, $unrelated_file, $non_hex_dotfile ) as $preserved ) {
				self::assertFileExists( $preserved );
			}
			self::assertTrue( is_link( $symlink_temp ) );
			self::assertDirectoryExists( $directory );
		} finally {
			InMemorySiteKeyStore::reset( $path );
			if ( is_file( $readonly_temp ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore writable mode so tearDown can remove the read-only fixture file.
				chmod( $readonly_temp, 0600 );
			}
			$this->remove_tree( $root );
		}
	}

	public function test_automatic_uninstall_removes_only_active_leaf_and_preserves_same_key_cloned_sibling_and_other_sites(): void {
		$root           = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-auto-uninstall-' . bin2hex( random_bytes( 8 ) );
		$base           = $root . '/.ran-booster';
		$active         = $base . '/0123456789abcdef0123456789abcdef/ran-booster-store.json';
		$cloned_sibling = $base . '/fedcba9876543210fedcba9876543210/ran-booster-store.json';
		$other          = $base . '/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa/ran-booster-store.json';
		$htaccess       = $base . '/.htaccess';
		$index_php      = $base . '/index.php';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create automatic .ran-booster directory tree fixture.
		self::assertTrue( mkdir( dirname( $active ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create same-key cloned sibling leaf fixture.
		self::assertTrue( mkdir( dirname( $cloned_sibling ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create independent second-site leaf fixture.
		self::assertTrue( mkdir( dirname( $other ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed Booster deny stubs.
		self::assertNotFalse( file_put_contents( $htaccess, "Require all denied\n" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed Booster deny stubs.
		self::assertNotFalse( file_put_contents( $index_php, "<?php\n// Silence is golden.\n" ) );

		$active_key_store = new InMemorySiteKeyStore( $active );
		$cloned_key_store = new InMemorySiteKeyStore( $cloned_sibling );
		$other_key_store  = new InMemorySiteKeyStore( $other );
		$codec            = new EncryptedSecretsEnvelopeCodec();
		$availability     = new SecretsRuntimeAvailability( true, false );

		try {
			// Seed active store, then clone its exact ciphertext, lock and DB key to a sibling leaf (staging/production clone model).
			$active_secrets = $this->real_secrets( $active, $active_key_store, $codec, $availability );
			$other_secrets  = $this->real_secrets( $other, $other_key_store, $codec, $availability );

			$active_secrets->save_credential(
				'gh',
				'active_cred',
				array(
					'label'         => 'Active',
					'kind'          => 'classic',
					'configuration' => array(),
				),
				'active-secret'
			);
			$shared_key = $active_key_store->load( false );
			self::assertIsString( $shared_key );
			self::assertTrue( copy( $active, $cloned_sibling ) );
			self::assertTrue( copy( $active . '.lock', $cloned_sibling . '.lock' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Match Booster's 0600 permissions on the cloned sibling store.
			self::assertTrue( chmod( $cloned_sibling, 0600 ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Match Booster's 0600 permissions on the cloned sibling lock.
			self::assertTrue( chmod( $cloned_sibling . '.lock', 0600 ) );
			$cloned_key_store->seed( $shared_key );
			$cloned_secrets = $this->real_secrets( $cloned_sibling, $cloned_key_store, $codec, $availability );

			$other_secrets->save_credential(
				'gh',
				'other_cred',
				array(
					'label'         => 'Other site',
					'kind'          => 'classic',
					'configuration' => array(),
				),
				'other-site-secret'
			);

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
		} finally {
			InMemorySiteKeyStore::reset( $active );
			InMemorySiteKeyStore::reset( $cloned_sibling );
			InMemorySiteKeyStore::reset( $other );
			$this->remove_tree( $root );
		}
	}

	public function test_empty_leaf_uninstall_acquires_target_lock_and_failed_ciphertext_unlink_preserves_lock_and_key(): void {
		$root      = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-uninstall-lock-' . bin2hex( random_bytes( 8 ) );
		$base      = $root . '/.ran-booster';
		$empty_set = $base . '/0123456789abcdef0123456789abcdef/ran-booster-store.json';
		$live_set  = $base . '/fedcba9876543210fedcba9876543210/ran-booster-store.json';
		$temp_file = dirname( $empty_set ) . '/.ran-booster-abcdef0123456789abcdef01';
		$htaccess  = $base . '/.htaccess';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create automatic empty and live leaf fixtures.
		self::assertTrue( mkdir( dirname( $empty_set ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create automatic live leaf fixture.
		self::assertTrue( mkdir( dirname( $live_set ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed crash temporary file in empty leaf with no lock file.
		self::assertNotFalse( file_put_contents( $temp_file, 'crashed-temp' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set private 0600 permissions on simulated crash temp file.
		self::assertTrue( chmod( $temp_file, 0600 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed deny stub in automatic root.
		self::assertNotFalse( file_put_contents( $htaccess, "Require all denied\n" ) );

		$empty_key = new InMemorySiteKeyStore( $empty_set );
		$live_key  = new InMemorySiteKeyStore( $live_set );

		try {
			// Prove the no-lock uninstall branch acquires LOCK_EX on the active leaf before sweeping temporary files.
			$observed_lock_held = false;
			$empty_secrets      = new class( $empty_set, $empty_key, $temp_file, $observed_lock_held ) extends SecretsFile {
				private bool $lock_held;

				public function __construct(
					string $path,
					SiteKeyStore $key_store,
					private readonly string $watched_temp,
					bool &$lock_held
				) {
					$this->lock_held = &$lock_held;
					parent::__construct(
						$path,
						array(),
						ShippedSecretPolicyCatalog::create(),
						$key_store,
						new EncryptedSecretsEnvelopeCodec(),
						availability: new SecretsRuntimeAvailability( true, false )
					);
				}

				protected function remove_file( string $path ): bool {
					if ( $path === $this->watched_temp ) {
						$lock_path = (string) $this->path() . '.lock';
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Probe non-blocking flock to prove LOCK_EX is held during no-lock-branch cleanup.
						$probe = is_file( $lock_path ) ? fopen( $lock_path, 'r+b' ) : false;
						if ( false !== $probe ) {
							$this->lock_held = ! flock( $probe, LOCK_EX | LOCK_NB );
							if ( ! $this->lock_held ) {
								flock( $probe, LOCK_UN );
							}
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close non-blocking flock probe handle.
							fclose( $probe );
						}
					}

					return parent::remove_file( $path );
				}
			};
			$empty_secrets->delete_managed_storage( true );
			self::assertTrue( $observed_lock_held );
			self::assertDirectoryDoesNotExist( dirname( $empty_set ) );
			self::assertDirectoryExists( $base );

			// Prove failed ciphertext removal preserves ciphertext, lock, DB key and automatic directory tree.
			$fail_ciphertext = true;
			$live_secrets    = new class( $live_set, $live_key, $fail_ciphertext ) extends SecretsFile {
				private bool $fail_ciphertext;

				public function __construct(
					string $path,
					SiteKeyStore $key_store,
					bool &$fail_ciphertext
				) {
					$this->fail_ciphertext = &$fail_ciphertext;
					parent::__construct(
						$path,
						array(),
						ShippedSecretPolicyCatalog::create(),
						$key_store,
						new EncryptedSecretsEnvelopeCodec(),
						availability: new SecretsRuntimeAvailability( true, false )
					);
				}

				protected function remove_file( string $path ): bool {
					if ( $this->fail_ciphertext && $path === $this->path() ) {
						return false;
					}

					return parent::remove_file( $path );
				}
			};
			$live_secrets->save_credential(
				'gh',
				'live_cred',
				array(
					'label'         => 'Live',
					'kind'          => 'classic',
					'configuration' => array(),
				),
				'live-secret-canary'
			);

			try {
				$live_secrets->delete_managed_storage( true );
				self::fail( 'Failed ciphertext removal must abort delete_managed_storage().' );
			} catch ( SecretsStorageUnavailable $failure ) {
				self::assertStringContainsString( 'Could not remove the encrypted Booster secrets file safely.', $failure->getMessage() );
			}

			self::assertFileExists( $live_set );
			self::assertFileExists( $live_set . '.lock' );
			self::assertNotNull( $live_key->load( false ) );
			self::assertSame( 'live-secret-canary', $live_secrets->credential_material( 'gh', 'live_cred' )['secret'] ?? null );
			self::assertFileExists( $htaccess );
			self::assertDirectoryExists( $base );

			// Once ciphertext removal succeeds, retry cleans up active leaf, deny stub and empty root.
			$fail_ciphertext = false;
			$live_secrets->delete_managed_storage( true );
			self::assertFileDoesNotExist( $live_set );
			self::assertFileDoesNotExist( $live_set . '.lock' );
			self::assertNull( $live_key->load( false ) );
			self::assertDirectoryDoesNotExist( dirname( $live_set ) );
			self::assertFileDoesNotExist( $htaccess );
			self::assertDirectoryDoesNotExist( $base );
		} finally {
			InMemorySiteKeyStore::reset( $empty_set );
			InMemorySiteKeyStore::reset( $live_set );
			$this->remove_tree( $root );
		}
	}

	public function test_initial_lock_creation_skips_chmod_when_already_0600_and_never_unlinks(): void {
		$root      = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-lock-init-private-' . bin2hex( random_bytes( 8 ) );
		$directory = $root . '/private';
		$path      = $directory . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable private directory fixture.
		self::assertTrue( mkdir( $directory, 0700, true ) );

		$key_store = new InMemorySiteKeyStore( $path );
		$secrets   = new class( $path, $key_store ) extends SecretsFile {
			public ?int $observed_init_mode = null;

			/** @var array{dev:int,ino:int}|null */
			public ?array $observed_inode  = null;
			public bool $concurrent_locked = false;
			public int $lock_chmod_calls   = 0;
			public int $lock_unlink_calls  = 0;

			public function __construct( string $path, SiteKeyStore $key_store ) {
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
				$lock_path = (string) $this->path() . '.lock';
				if ( null === $this->observed_init_mode && is_file( $lock_path ) ) {
					// Simulate a concurrent request opening the newly created 0600 lock immediately after fopen('x+b').
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Probe the newly created lock before fstat/flock to verify it is immediately usable at 0600.
					$peer = fopen( $lock_path, 'r+b' );
					if ( false !== $peer ) {
						$stat = fstat( $peer );
						if ( false !== $stat ) {
							$this->observed_init_mode = $stat['mode'] & 07777;
							$this->observed_inode     = array(
								'dev' => $stat['dev'],
								'ino' => $stat['ino'],
							);
						}
						if ( flock( $peer, LOCK_EX | LOCK_NB ) ) {
							$this->concurrent_locked = true;
							flock( $peer, LOCK_UN );
						}
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close concurrent probe handle after observing 0600 mode and lockability.
						fclose( $peer );
					}
				}

				return parent::effective_user_id();
			}

			protected function change_permissions( string $path, int $mode ): bool {
				if ( $path === (string) $this->path() . '.lock' ) {
					++$this->lock_chmod_calls;

					return false;
				}

				return parent::change_permissions( $path, $mode );
			}

			protected function remove_file( string $path ): bool {
				if ( $path === (string) $this->path() . '.lock' ) {
					++$this->lock_unlink_calls;
				}

				return parent::remove_file( $path );
			}
		};

		$previous_umask = umask( 0022 );
		try {
			$secrets->save_credential(
				'gh',
				'init_private_cred',
				array(
					'label'         => 'Init private',
					'kind'          => 'classic',
					'configuration' => array(),
				),
				'init-private-secret-canary'
			);

			self::assertSame( 0600, $secrets->observed_init_mode );
			self::assertTrue( $secrets->concurrent_locked );
			self::assertSame( 0, $secrets->lock_chmod_calls );
			self::assertSame( 0, $secrets->lock_unlink_calls );
			self::assertFileExists( $path . '.lock' );
			clearstatcache( true, $path . '.lock' );
			$final_stat = lstat( $path . '.lock' );
			self::assertIsArray( $final_stat );
			self::assertIsArray( $secrets->observed_inode );
			self::assertSame( 0600, $final_stat['mode'] & 07777 );
			self::assertSame( $secrets->observed_inode['dev'], $final_stat['dev'] );
			self::assertSame( $secrets->observed_inode['ino'], $final_stat['ino'] );
			self::assertSame( 'init-private-secret-canary', $secrets->credential_material( 'gh', 'init_private_cred' )['secret'] ?? null );
		} finally {
			umask( $previous_umask );
			InMemorySiteKeyStore::reset( $path );
			$this->remove_tree( $root );
		}
	}

	public function test_non_0600_created_lock_cleanup_requires_lock_ex_and_absent_ciphertext(): void {
		$root      = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-lock-init-cleanup-' . bin2hex( random_bytes( 8 ) );
		$directory = $root . '/private';
		$path      = $directory . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable private directory fixture.
		self::assertTrue( mkdir( $directory, 0700, true ) );

		$key_store               = new InMemorySiteKeyStore( $path );
		$widen_created_lock      = true;
		$fail_lock_chmod         = true;
		$lock_chmod_calls        = 0;
		$lock_unlink_calls       = 0;
		$unlink_observed_lock_ex = false;
		$on_lock_chmod           = null;
		$secrets                 = new class( $path, $key_store, $widen_created_lock, $fail_lock_chmod, $lock_chmod_calls, $lock_unlink_calls, $unlink_observed_lock_ex, $on_lock_chmod ) extends SecretsFile {
			private bool $widen_created_lock;
			private bool $fail_lock_chmod;
			private int $lock_chmod_calls;
			private int $lock_unlink_calls;
			private bool $unlink_observed_lock_ex;

			/** @var (\Closure(string): void)|null */
			private ?\Closure $on_lock_chmod;

			/** @param (\Closure(string): void)|null $on_lock_chmod */
			public function __construct(
				string $path,
				SiteKeyStore $key_store,
				bool &$widen_created_lock,
				bool &$fail_lock_chmod,
				int &$lock_chmod_calls,
				int &$lock_unlink_calls,
				bool &$unlink_observed_lock_ex,
				?\Closure &$on_lock_chmod
			) {
				$this->widen_created_lock      = &$widen_created_lock;
				$this->fail_lock_chmod         = &$fail_lock_chmod;
				$this->lock_chmod_calls        = &$lock_chmod_calls;
				$this->lock_unlink_calls       = &$lock_unlink_calls;
				$this->unlink_observed_lock_ex = &$unlink_observed_lock_ex;
				$this->on_lock_chmod           = &$on_lock_chmod;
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
				$lock_path = (string) $this->path() . '.lock';
				if ( $this->widen_created_lock && is_file( $lock_path ) ) {
					$this->widen_created_lock = false;
					// Simulate a POSIX default-ACL/host quirk where fopen('x+b') under umask 0077 did not produce 0600.
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Widen newly created lock before fstat() to exercise the non-0600 repair/cleanup path.
					chmod( $lock_path, 0644 );
					clearstatcache( true, $lock_path );
				}

				return parent::effective_user_id();
			}

			protected function change_permissions( string $path, int $mode ): bool {
				if ( $path === (string) $this->path() . '.lock' ) {
					++$this->lock_chmod_calls;
					if ( null !== $this->on_lock_chmod ) {
						( $this->on_lock_chmod )( $path );
					}
					if ( $this->fail_lock_chmod ) {
						return false;
					}
				}

				return parent::change_permissions( $path, $mode );
			}

			protected function remove_file( string $path ): bool {
				if ( $path === (string) $this->path() . '.lock' ) {
					++$this->lock_unlink_calls;
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Probe non-blocking flock to prove LOCK_EX is held during failed-init lock cleanup.
					$probe = is_file( $path ) ? fopen( $path, 'r+b' ) : false;
					if ( false !== $probe ) {
						$this->unlink_observed_lock_ex = ! flock( $probe, LOCK_EX | LOCK_NB );
						if ( ! $this->unlink_observed_lock_ex ) {
							flock( $probe, LOCK_UN );
						}
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close non-blocking flock probe handle.
						fclose( $probe );
					}
				}

				return parent::remove_file( $path );
			}
		};

		$contender = false;
		try {
			// 1. Uncontended non-0600 lock with failed chmod acquires LOCK_EX before unlinking cleanly.
			try {
				$secrets->save_credential(
					'gh',
					'init_cleanup_cred',
					array(
						'label'         => 'Init cleanup',
						'kind'          => 'classic',
						'configuration' => array(),
					),
					'init-cleanup-secret-canary'
				);
				self::fail( 'Failed chmod on a non-0600 created lock must abort.' );
			} catch ( SecretsStorageUnavailable $failure ) {
				self::assertSame( SecretsStorageUnavailable::REASON_LOCK_UNUSABLE, $failure->reason() );
			}
			self::assertSame( 1, $lock_chmod_calls );
			self::assertSame( 1, $lock_unlink_calls );
			self::assertTrue( $unlink_observed_lock_ex );
			self::assertFileDoesNotExist( $path . '.lock' );
			self::assertFileDoesNotExist( $path );

			// 2. When another request holds LOCK_EX on the non-0600 lock, failed chmod cleanup must NOT unlink it.
			$widen_created_lock = true;
			$lock_unlink_calls  = 0;
			$contender_stat     = null;
			$on_lock_chmod      = static function ( string $lock_path ) use ( &$contender, &$contender_stat ): void {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Simulate a concurrent request holding LOCK_EX on the lock inode.
				$contender = fopen( $lock_path, 'r+b' );
				self::assertNotFalse( $contender );
				self::assertTrue( flock( $contender, LOCK_EX | LOCK_NB ) );
				$stat = fstat( $contender );
				self::assertIsArray( $stat );
				$contender_stat = $stat;
			};
			try {
				$secrets->save_credential(
					'gh',
					'init_cleanup_cred',
					array(
						'label'         => 'Init cleanup',
						'kind'          => 'classic',
						'configuration' => array(),
					),
					'init-cleanup-secret-canary'
				);
				self::fail( 'Failed chmod while contended must still abort.' );
			} catch ( SecretsStorageUnavailable $failure ) {
				self::assertSame( SecretsStorageUnavailable::REASON_LOCK_UNUSABLE, $failure->reason() );
			}
			self::assertSame( 0, $lock_unlink_calls );
			self::assertFileExists( $path . '.lock' );
			clearstatcache( true, $path . '.lock' );
			$remaining_stat = lstat( $path . '.lock' );
			self::assertIsArray( $remaining_stat );
			self::assertIsArray( $contender_stat );
			self::assertSame( $contender_stat['dev'], $remaining_stat['dev'] );
			self::assertSame( $contender_stat['ino'], $remaining_stat['ino'] );

			if ( is_resource( $contender ) ) {
				flock( $contender, LOCK_UN );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release simulated concurrent lock handle before next scenario.
				fclose( $contender );
				$contender = false;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Reset disposable lock fixture between scenarios.
			self::assertTrue( unlink( $path . '.lock' ) );

			// 3. When ciphertext already exists, failed chmod cleanup must NOT unlink the lock.
			$widen_created_lock = true;
			$lock_unlink_calls  = 0;
			$on_lock_chmod      = static function () use ( $path ): void {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed ciphertext to verify failed-init lock cleanup preserves locks whenever ciphertext exists.
				self::assertNotFalse( file_put_contents( $path, 'concurrent-ciphertext' ) );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Match private 0600 ciphertext mode.
				self::assertTrue( chmod( $path, 0600 ) );
			};
			try {
				$secrets->save_credential(
					'gh',
					'init_cleanup_cred',
					array(
						'label'         => 'Init cleanup',
						'kind'          => 'classic',
						'configuration' => array(),
					),
					'init-cleanup-secret-canary'
				);
				self::fail( 'Failed chmod when ciphertext exists must still abort.' );
			} catch ( SecretsStorageUnavailable $failure ) {
				self::assertSame( SecretsStorageUnavailable::REASON_LOCK_UNUSABLE, $failure->reason() );
			}
			self::assertSame( 0, $lock_unlink_calls );
			self::assertFileExists( $path . '.lock' );
			self::assertFileExists( $path );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Reset disposable ciphertext fixture before recovery assertion.
			self::assertTrue( unlink( $path ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Reset disposable lock fixture before recovery assertion.
			self::assertTrue( unlink( $path . '.lock' ) );

			// 4. When chmod succeeds on a non-0600 created lock, repair to 0600 completes and retry succeeds.
			$widen_created_lock = true;
			$fail_lock_chmod    = false;
			$on_lock_chmod      = null;
			$lock_chmod_calls   = 0;
			$secrets->save_credential(
				'gh',
				'init_cleanup_cred',
				array(
					'label'         => 'Init cleanup',
					'kind'          => 'classic',
					'configuration' => array(),
				),
				'init-cleanup-secret-canary'
			);
			self::assertSame( 1, $lock_chmod_calls );
			self::assertFileExists( $path . '.lock' );
			clearstatcache( true, $path . '.lock' );
			$repaired_stat = lstat( $path . '.lock' );
			self::assertIsArray( $repaired_stat );
			self::assertSame( 0600, $repaired_stat['mode'] & 07777 );
			self::assertSame( 'init-cleanup-secret-canary', $secrets->credential_material( 'gh', 'init_cleanup_cred' )['secret'] ?? null );
		} finally {
			if ( is_resource( $contender ) ) {
				flock( $contender, LOCK_UN );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Ensure simulated concurrent lock handle is always closed on failure.
				fclose( $contender );
			}
			InMemorySiteKeyStore::reset( $path );
			$this->remove_tree( $root );
		}
	}

	public function test_uninstall_refuses_when_active_directory_is_replaced_before_lock_acquisition(): void {
		$root        = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-uninstall-dir-swap-' . bin2hex( random_bytes( 8 ) );
		$base        = $root . '/.ran-booster';
		$active_dir  = $base . '/0123456789abcdef0123456789abcdef';
		$staged_dir  = $root . '/replacement-leaf';
		$parked_dir  = $root . '/original-leaf';
		$active_path = $active_dir . '/ran-booster-store.json';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable active and replacement private directory fixtures.
		self::assertTrue( mkdir( $active_dir, 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create replacement directory with a distinct inode.
		self::assertTrue( mkdir( $staged_dir, 0700, true ) );

		$key_store    = new InMemorySiteKeyStore( $active_path );
		$swap_armed   = false;
		$swap_applied = false;
		$secrets      = new class( $active_path, $key_store, $active_dir, $staged_dir, $parked_dir, $swap_armed, $swap_applied ) extends SecretsFile {
			private bool $swap_armed;
			private bool $swap_applied;

			public function __construct(
				string $path,
				SiteKeyStore $key_store,
				private readonly string $active_dir,
				private readonly string $staged_dir,
				private readonly string $parked_dir,
				bool &$swap_armed,
				bool &$swap_applied
			) {
				$this->swap_armed   = &$swap_armed;
				$this->swap_applied = &$swap_applied;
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
				if ( $this->swap_armed && ! $this->swap_applied ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Trigger the directory-swap race deterministically at the exact pre-lock verification call.
					$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 4 );
					if ( 'verified_private_directory_stat' === ( $frames[1]['function'] ?? null )
						&& 'delete_managed_storage' === ( $frames[2]['function'] ?? null )
					) {
						$this->swap_applied = true;
						// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Simulate an overlapping directory swap between pre-lock stat and LOCK_EX acquisition.
						rename( $this->active_dir, $this->parked_dir );
						// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Place a distinct directory inode at the active leaf path before LOCK_EX opens its lock.
						rename( $this->staged_dir, $this->active_dir );
					}
				}

				return parent::effective_user_id();
			}
		};

		try {
			$secrets->save_credential(
				'gh',
				'swap_cred',
				array(
					'label'         => 'Swap',
					'kind'          => 'classic',
					'configuration' => array(),
				),
				'swap-secret-canary'
			);

			// Seed the replacement directory with a valid 0600 store and lock so only directory-inode verification can reject it.
			self::assertTrue( copy( $active_path, $staged_dir . '/ran-booster-store.json' ) );
			self::assertTrue( copy( $active_path . '.lock', $staged_dir . '/ran-booster-store.json.lock' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Match Booster's 0600 permissions on the replacement store.
			self::assertTrue( chmod( $staged_dir . '/ran-booster-store.json', 0600 ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Match Booster's 0600 permissions on the replacement lock.
			self::assertTrue( chmod( $staged_dir . '/ran-booster-store.json.lock', 0600 ) );

			$swap_armed = true;
			try {
				$secrets->delete_managed_storage( true );
				self::fail( 'Uninstall must refuse when the active directory inode is replaced before LOCK_EX.' );
			} catch ( SecretsStorageUnavailable $failure ) {
				self::assertStringContainsString( 'directory changed before removal', $failure->getMessage() );
			}

			self::assertTrue( $swap_applied );
			self::assertDirectoryExists( $active_dir );
			self::assertFileExists( $active_path );
			self::assertFileExists( $active_path . '.lock' );
			self::assertNotNull( $key_store->load( false ) );
		} finally {
			InMemorySiteKeyStore::reset( $active_path );
			$this->remove_tree( $root );
		}
	}

	public function test_failed_temporary_file_unlink_during_uninstall_preserves_store_lock_and_key_for_retry(): void {
		$root      = (string) realpath( sys_get_temp_dir() ) . '/ran-booster-uninstall-temp-fail-' . bin2hex( random_bytes( 8 ) );
		$base      = $root . '/.ran-booster';
		$active    = $base . '/0123456789abcdef0123456789abcdef/ran-booster-store.json';
		$temp_file = dirname( $active ) . '/.ran-booster-0123456789abcdef01234567';
		$htaccess  = $base . '/.htaccess';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create automatic leaf fixture.
		self::assertTrue( mkdir( dirname( $active ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed deny stub.
		self::assertNotFalse( file_put_contents( $htaccess, "Require all denied\n" ) );

		$key_store = new InMemorySiteKeyStore( $active );
		$fail_temp = true;
		$secrets   = new class( $active, $key_store, $temp_file, $fail_temp ) extends SecretsFile {
			private bool $fail_temp;

			public function __construct(
				string $path,
				SiteKeyStore $key_store,
				private readonly string $blocked_temp,
				bool &$fail_temp
			) {
				$this->fail_temp = &$fail_temp;
				parent::__construct(
					$path,
					array(),
					ShippedSecretPolicyCatalog::create(),
					$key_store,
					new EncryptedSecretsEnvelopeCodec(),
					availability: new SecretsRuntimeAvailability( true, false )
				);
			}

			protected function remove_file( string $path ): bool {
				if ( $this->fail_temp && $path === $this->blocked_temp ) {
					return false;
				}

				return parent::remove_file( $path );
			}
		};

		try {
			$secrets->save_credential(
				'gh',
				'temp_fail_cred',
				array(
					'label'         => 'Temp fail',
					'kind'          => 'classic',
					'configuration' => array(),
				),
				'temp-fail-secret-canary'
			);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed verified crash temporary file whose unlink will fail once.
			self::assertNotFalse( file_put_contents( $temp_file, 'crashed-temp' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set private 0600 mode so uninstall sweep targets this file.
			self::assertTrue( chmod( $temp_file, 0600 ) );

			try {
				$secrets->delete_managed_storage( true );
				self::fail( 'Failed temporary-file unlink must abort uninstall before deleting ciphertext, key or lock.' );
			} catch ( SecretsStorageUnavailable $failure ) {
				self::assertStringContainsString( 'temporary encrypted Booster secrets files safely', $failure->getMessage() );
			}

			self::assertFileExists( $temp_file );
			self::assertFileExists( $active );
			self::assertFileExists( $active . '.lock' );
			self::assertNotNull( $key_store->load( false ) );
			self::assertSame( 'temp-fail-secret-canary', $secrets->credential_material( 'gh', 'temp_fail_cred' )['secret'] ?? null );
			self::assertFileExists( $htaccess );
			self::assertDirectoryExists( $base );

			// Retry succeeds once the temporary file can be unlinked.
			$fail_temp = false;
			$secrets->delete_managed_storage( true );

			self::assertFileDoesNotExist( $temp_file );
			self::assertFileDoesNotExist( $active );
			self::assertFileDoesNotExist( $active . '.lock' );
			self::assertNull( $key_store->load( false ) );
			self::assertDirectoryDoesNotExist( dirname( $active ) );
			self::assertFileDoesNotExist( $htaccess );
			self::assertDirectoryDoesNotExist( $base );
		} finally {
			InMemorySiteKeyStore::reset( $active );
			$this->remove_tree( $root );
		}
	}

	public function test_provider_expiry_can_only_shorten_self_destruct_retention(): void {
		$directory = sys_get_temp_dir() . '/ran-booster-self-destruct-provider-' . bin2hex( random_bytes( 8 ) );
		$path      = $directory . '/secrets.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$secrets = SecretsFileTestFactory::create( $path, array(), ShippedSecretPolicyCatalog::create() );
		$secrets->save_credential(
			'gh',
			'provider_expiry',
			array(
				'label'         => 'Temporary credential',
				'kind'          => 'classic',
				'configuration' => array(),
				'self_destruct' => true,
				'destroy_on'    => '2030-01-01',
			),
			'self-destruct-provider-secret-canary'
		);
		self::assertTrue( $secrets->record_credential_provider_expiry( 'gh', 'provider_expiry', '2020-01-01', $secrets->credential_material_tag( 'gh', 'provider_expiry' ) ?? '' ) );

		self::assertNull( $secrets->credential_material( 'gh', 'provider_expiry' ) );
		self::assertSame( array( 'gh' => array( 'provider_expiry' ) ), $secrets->purge_expired_credentials() );

		InMemorySiteKeyStore::reset( $path );
		foreach ( array( $path, $path . '.lock' ) as $file ) {
			if ( is_file( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
				unlink( $file );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $directory );
	}

	public function test_purge_expired_credentials_avoids_creating_lock_file_when_empty_or_unexpired(): void {
		$directory = sys_get_temp_dir() . '/ran-booster-purge-noop-' . bin2hex( random_bytes( 8 ) );
		$path      = $directory . '/secrets.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable private storage directory for lock-avoidance test.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$secrets = SecretsFileTestFactory::create( $path, array(), ShippedSecretPolicyCatalog::create() );

		// Empty storage returns without creating a sidecar or lock file.
		self::assertSame( array(), $secrets->purge_expired_credentials() );
		self::assertFileDoesNotExist( $path );
		self::assertFileDoesNotExist( $path . '.lock' );

		// Non-expired credential reads under shared lock without acquiring an exclusive lock or rewriting the sidecar.
		$secrets->save_credential(
			'gh',
			'active_profile',
			array(
				'label'         => 'Active credential',
				'kind'          => 'classic',
				'configuration' => array(),
				'self_destruct' => true,
				'destroy_on'    => '2099-01-01',
			),
			'active-secret-canary'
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

		InMemorySiteKeyStore::reset( $path );
		foreach ( array( $path, $path . '.lock' ) as $file ) {
			if ( is_file( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable fixture files.
				unlink( $file );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable fixture directory.
		rmdir( $directory );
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
		self::assertSame(
			array(),
			$secrets->import_credentials_if_absent( new PackageBlueprint( array() ) )
		);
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

		try {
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
			self::fail( 'Managed secret use must fail closed when the runtime is unsupported.' );
		} catch ( SecretsStorageUnavailable $failure ) {
			self::assertSame( 'local_secret_store_unavailable', $failure->get_diagnostic_id() );
			self::assertStringContainsString( 'Sodium extension is missing', $failure->getMessage() );
			self::assertStringNotContainsString( 'secret-canary', $failure->getMessage() );
			self::assertStringNotContainsString( '/srv/', $failure->getMessage() );
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Inspect exception trace bytes to prove secret redaction; no production logging occurs.
			self::assertStringNotContainsString( 'secret-canary', var_export( $failure->getTrace(), true ) );
		}
	}

	public function test_unavailable_runtime_redacts_imported_credential_arguments_from_the_whole_trace(): void {
		$canary     = 'import-trace-secret-canary';
		$identity   = array(
			'type'       => 'plugin',
			'identifier' => 'example/example.php',
		);
		$package    = new BlueprintPackage(
			'plugin',
			$identity['identifier'],
			'Example Plugin',
			'gh',
			'repository-id',
			'example/example',
			'main',
			null
		);
		$credential = new BlueprintCredential(
			'gh',
			'Imported credential',
			'classic',
			array( 'owner' => '' ),
			$canary,
			array( $identity )
		);
		$blueprint  = new PackageBlueprint( array( $package ), array( $credential ) );

		try {
			$this->secrets( false, false )->import_credentials_if_absent( $blueprint, $credential );
			self::fail( 'Credential import must fail closed when the runtime is unavailable.' );
		} catch ( SecretsStorageUnavailable $failure ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Inspect exception trace bytes to prove secret redaction; no production logging occurs.
			self::assertStringNotContainsString( $canary, var_export( $failure->getTrace(), true ) );
		}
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
		self::assertSame(
			'constant-secret-canary',
			$material['secret']
		);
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

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_confirmed_uninstall_rejects_an_unrelated_same_basename_plugin(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'WP_UNINSTALL_PLUGIN', 'other-plugin/ran-booster.php' );

		$this->expectException( \LogicException::class );
		$this->expectExceptionMessage( 'cleanup context is unavailable' );
		SecretsRuntimeAvailability::for_confirmed_uninstall(
			'/srv/wp-content/plugins/ran-booster/ran-booster.php'
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_confirmed_uninstall_rejects_amissing_word_press_identity(): void {
		$this->expectException( \LogicException::class );
		$this->expectExceptionMessage( 'cleanup context is unavailable' );
		SecretsRuntimeAvailability::for_confirmed_uninstall(
			'/srv/wp-content/plugins/ran-booster/ran-booster.php'
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_confirmed_converted_uninstall_authenticates_and_deletes_areal_sidecar_and_key(): void {
		[$root, $path] = $this->sidecar_fixture();
		$key_store     = new InMemorySiteKeyStore( $path );
		$codec         = new EncryptedSecretsEnvelopeCodec();
		$secrets       = $this->real_secrets( $path, $key_store, $codec, new SecretsRuntimeAvailability( true, false ) );
		$secrets->save_credential(
			'gh',
			'pre_conversion',
			array(
				'label'         => 'Pre-conversion credential',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			'pre-conversion-secret-canary'
		);
		self::assertFileExists( $path );
		self::assertFileExists( $path . '.lock' );
		self::assertNotNull( $key_store->load( false ) );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'WP_UNINSTALL_PLUGIN', 'renamed-booster/ran-booster.php' );
		$confirmed = $this->real_secrets(
			$path,
			$key_store,
			$codec,
			SecretsRuntimeAvailability::for_confirmed_uninstall(
				'/srv/wp-content/plugins/renamed-booster/ran-booster.php'
			)
		);
		$confirmed->assert_managed_storage_deletable();
		self::assertFileExists( $path );
		self::assertFileExists( $path . '.lock' );
		self::assertNotNull( $key_store->load( false ) );
		$confirmed->delete_managed_storage();

		self::assertFileDoesNotExist( $path );
		self::assertFileDoesNotExist( $path . '.lock' );
		self::assertNull( $key_store->load( false ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $root );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_confirmed_converted_uninstall_preserves_incomplete_sidecar_material(): void {
		[$root, $path] = $this->sidecar_fixture();
		$key_store     = new InMemorySiteKeyStore( $path );
		$codec         = new EncryptedSecretsEnvelopeCodec();
		$secrets       = $this->real_secrets( $path, $key_store, $codec, new SecretsRuntimeAvailability( true, false ) );
		$secrets->save_credential(
			'gh',
			'pre_conversion',
			array(
				'label'         => 'Pre-conversion credential',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			'pre-conversion-secret-canary'
		);
		$key = $key_store->load( false );
		self::assertNotNull( $key );
		self::assertTrue( $key_store->delete_exact( $key ) );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'WP_UNINSTALL_PLUGIN', 'ran-booster/ran-booster.php' );

		try {
			$this->real_secrets(
				$path,
				$key_store,
				$codec,
				SecretsRuntimeAvailability::for_confirmed_uninstall(
					'/srv/wp-content/plugins/ran-booster/ran-booster.php'
				)
			)->assert_managed_storage_deletable();
			self::fail( 'Incomplete converted-install material must stop uninstall.' );
		} catch ( SecretsStorageUnavailable $failure ) {
			self::assertStringContainsString( 'incomplete', $failure->getMessage() );
			self::assertSame( 'storage_key_missing', $failure->reason() );
			self::assertStringNotContainsString( $path, $failure->getMessage() );
		}

		self::assertFileExists( $path );
		self::assertFileExists( $path . '.lock' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
		unlink( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
		unlink( $path . '.lock' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $root );
	}

	public function test_deletion_preflight_rejects_recoverable_partial_stores_but_deletes_safe_lock_only_residue(): void {
		[$key_root, $key_path] = $this->sidecar_fixture();
		$key_store             = new InMemorySiteKeyStore( $key_path );
		$key                   = $key_store->load_or_create()['key'];
		$key_only              = $this->real_secrets(
			$key_path,
			$key_store,
			new EncryptedSecretsEnvelopeCodec(),
			new SecretsRuntimeAvailability( true, false )
		);
		$this->assert_storage_preflight_refused( $key_only, 'storage_lock_missing' );
		self::assertSame( $key, $key_store->load( false ) );
		self::assertTrue( $key_store->delete_exact( $key ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $key_root );

		[$lock_root, $lock_path] = $this->sidecar_fixture();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $lock_path . '.lock', '' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $lock_path . '.lock', 0600 ) );
		$lock_only = $this->real_secrets(
			$lock_path,
			new InMemorySiteKeyStore( $lock_path ),
			new EncryptedSecretsEnvelopeCodec(),
			new SecretsRuntimeAvailability( true, false )
		);
		self::assertFalse( $lock_only->has_healthy_managed_storage() );
		$lock_only->assert_managed_storage_deletable();
		$lock_only->delete_managed_storage();
		self::assertFileDoesNotExist( $lock_path . '.lock' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $lock_root );

		[$missing_root, $missing_path] = $this->sidecar_fixture();
		$missing_key_store             = new InMemorySiteKeyStore( $missing_path );
		$missing_lock                  = $this->real_secrets(
			$missing_path,
			$missing_key_store,
			new EncryptedSecretsEnvelopeCodec(),
			new SecretsRuntimeAvailability( true, false )
		);
		$missing_lock->save_credential(
			'gh',
			'pre_conversion',
			array(
				'label'         => 'Pre-conversion credential',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			'pre-conversion-secret-canary'
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
		self::assertTrue( unlink( $missing_path . '.lock' ) );
		$this->assert_storage_preflight_refused( $missing_lock, 'storage_lock_missing' );
		self::assertFileExists( $missing_path );
		self::assertNotNull( $missing_key_store->load( false ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
		unlink( $missing_path );
		$missing_key = $missing_key_store->load( false );
		self::assertNotNull( $missing_key );
		self::assertTrue( $missing_key_store->delete_exact( $missing_key ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $missing_root );
	}

	public function test_explicit_orphaned_key_reset_rechecks_state_and_leaves_the_managed_lock_for_fresh_initialization(): void {
		foreach ( array( false, true ) as $existing_lock ) {
			[$root, $path] = $this->sidecar_fixture();
			$key_store     = new InMemorySiteKeyStore( $path );
			$old_key       = $key_store->load_or_create()['key'];
			$secrets       = $this->real_secrets(
				$path,
				$key_store,
				new EncryptedSecretsEnvelopeCodec(),
				new SecretsRuntimeAvailability( true, false )
			);
			if ( $existing_lock ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
				self::assertNotFalse( file_put_contents( $path . '.lock', '' ) );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
				self::assertTrue( chmod( $path . '.lock', 0600 ) );
			}

			self::assertTrue( $secrets->can_reset_orphaned_key_at( $path ) );
			$secrets->reset_orphaned_key_at( $path );

			self::assertNull( $key_store->load( false ) );
			self::assertFileDoesNotExist( $path );
			self::assertFileExists( $path . '.lock' );
			clearstatcache( true, $path . '.lock' );
			self::assertSame( 0600, fileperms( $path . '.lock' ) & 0777 );
			self::assertFalse( $secrets->can_reset_orphaned_key_at( $path ) );

			$secrets->save_credential(
				'gh',
				'fresh-profile',
				array(
					'label'         => 'Fresh credential',
					'kind'          => 'classic',
					'configuration' => array(),
				),
				'fresh-secret-canary'
			);
			self::assertFileExists( $path );
			self::assertNotNull( $key_store->load( false ) );
			self::assertNotSame( $old_key, $key_store->load( false ) );
			self::assertTrue( $secrets->has_healthy_managed_storage() );

			InMemorySiteKeyStore::reset( $path );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
			unlink( $path );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
			unlink( $path . '.lock' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
			rmdir( $root );
		}
	}

	public function test_explicit_orphaned_ciphertext_reset_rechecks_state_and_leaves_the_managed_lock_for_fresh_initialization(): void {
		[$root, $path] = $this->sidecar_fixture();
		$key_store     = new InMemorySiteKeyStore( $path );
		$secrets       = $this->real_secrets(
			$path,
			$key_store,
			new EncryptedSecretsEnvelopeCodec(),
			new SecretsRuntimeAvailability( true, false )
		);
		$secrets->save_credential(
			'gh',
			'orphaned-ciphertext',
			array(
				'label'         => 'Orphaned ciphertext credential',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			'orphaned-ciphertext-secret-canary'
		);
		$old_key = $key_store->load( false );
		self::assertNotNull( $old_key );
		self::assertTrue( $key_store->delete_exact( $old_key ) );

		self::assertTrue( $secrets->can_reset_orphaned_ciphertext_at( $path ) );
		$secrets->reset_orphaned_ciphertext_at( $path );

		self::assertFileDoesNotExist( $path );
		self::assertFileExists( $path . '.lock' );
		self::assertNull( $key_store->load( false ) );
		self::assertFalse( $secrets->can_reset_orphaned_ciphertext_at( $path ) );

		$secrets->save_credential(
			'gh',
			'fresh-after-ciphertext-reset',
			array(
				'label'         => 'Fresh credential',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			'fresh-after-ciphertext-reset-secret-canary'
		);
		self::assertFileExists( $path );
		self::assertNotNull( $key_store->load( false ) );
		self::assertTrue( $secrets->has_healthy_managed_storage() );

		InMemorySiteKeyStore::reset( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
		unlink( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
		unlink( $path . '.lock' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $root );
	}

	public function test_orphaned_ciphertext_reset_refuses_areappeared_database_key_or_untrusted_file(): void {
		[$root, $path] = $this->sidecar_fixture();
		$key_store     = new InMemorySiteKeyStore( $path );
		$secrets       = $this->real_secrets(
			$path,
			$key_store,
			new EncryptedSecretsEnvelopeCodec(),
			new SecretsRuntimeAvailability( true, false )
		);
		$secrets->save_credential(
			'gh',
			'restored-key',
			array(
				'label'         => 'Restored key credential',
				'kind'          => 'classic',
				'configuration' => array(),
			),
			'restored-key-secret-canary'
		);
		$key = $key_store->load( false );
		self::assertNotNull( $key );
		self::assertTrue( $key_store->delete_exact( $key ) );
		self::assertTrue( $secrets->can_reset_orphaned_ciphertext_at( $path ) );

		$key_store->load_or_create();
		self::assertFalse( $secrets->can_reset_orphaned_ciphertext_at( $path ) );
		try {
			$secrets->reset_orphaned_ciphertext_at( $path );
			self::fail( 'A restored database key must stop ciphertext reset.' );
		} catch ( SecretsStorageUnavailable $failure ) {
			self::assertStringContainsString( 'changed', $failure->getMessage() );
		}
		self::assertFileExists( $path );

		$restored = $key_store->load( false );
		self::assertNotNull( $restored );
		self::assertTrue( $key_store->delete_exact( $restored ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $path, 0660 ) );
		try {
			$secrets->reset_orphaned_ciphertext_at( $path );
			self::fail( 'An insecure ciphertext file must stop reset.' );
		} catch ( SecretsStorageUnavailable $failure ) {
			self::assertStringContainsString( 'invalid encrypted Booster secrets file', $failure->getMessage() );
		}
		self::assertFileExists( $path );

		InMemorySiteKeyStore::reset( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
		unlink( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
		unlink( $path . '.lock' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $root );
	}

	public function test_orphaned_key_reset_refuses_achanged_path_or_restored_ciphertext(): void {
		[$root, $path] = $this->sidecar_fixture();
		$key_store     = new InMemorySiteKeyStore( $path );
		$key           = $key_store->load_or_create()['key'];
		$secrets       = $this->real_secrets(
			$path,
			$key_store,
			new EncryptedSecretsEnvelopeCodec(),
			new SecretsRuntimeAvailability( true, false )
		);

		self::assertFalse( $secrets->can_reset_orphaned_key_at( $path . '.changed' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $path, '{}' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $path, 0600 ) );
		self::assertFalse( $secrets->can_reset_orphaned_key_at( $path ) );
		try {
			$secrets->reset_orphaned_key_at( $path );
			self::fail( 'Restored ciphertext must stop the orphaned-key reset.' );
		} catch ( SecretsStorageUnavailable $failure ) {
			self::assertStringContainsString( 'changed', $failure->getMessage() );
		}
		self::assertSame( $key, $key_store->load( false ) );

		InMemorySiteKeyStore::reset( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
		unlink( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
		unlink( $path . '.lock' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $root );
	}

	public function test_orphaned_key_reset_does_not_repair_an_untrusted_existing_lock(): void {
		[$root, $path] = $this->sidecar_fixture();
		$key_store     = new InMemorySiteKeyStore( $path );
		$key           = $key_store->load_or_create()['key'];
		$secrets       = $this->real_secrets(
			$path,
			$key_store,
			new EncryptedSecretsEnvelopeCodec(),
			new SecretsRuntimeAvailability( true, false )
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $path . '.lock', '' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $path . '.lock', 0660 ) );

		try {
			$secrets->reset_orphaned_key_at( $path );
			self::fail( 'An insecure existing lock must block reset.' );
		} catch ( SecretsStorageUnavailable $failure ) {
			self::assertStringContainsString( 'secure', $failure->getMessage() );
		}
		self::assertSame( 0660, fileperms( $path . '.lock' ) & 0777 );
		self::assertSame( $key, $key_store->load( false ) );

		InMemorySiteKeyStore::reset( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
		unlink( $path . '.lock' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $root );
	}

	public function test_orphaned_key_reset_preserves_akey_that_changes_before_exact_deletion(): void {
		[$root, $path] = $this->sidecar_fixture();
		$key_store     = new class() extends SiteKeyStore {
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
		$old_key       = $key_store->key;
		$secrets       = $this->real_secrets(
			$path,
			$key_store,
			new EncryptedSecretsEnvelopeCodec(),
			new SecretsRuntimeAvailability( true, false )
		);

		try {
			$secrets->reset_orphaned_key_at( $path );
			self::fail( 'A replaced database key must not be treated as the exact orphaned key.' );
		} catch ( SecretsStorageUnavailable $failure ) {
			self::assertStringContainsString( 'could not be removed safely', $failure->getMessage() );
		}
		self::assertNotSame( $old_key, $key_store->key );
		self::assertFileDoesNotExist( $path );
		self::assertFileExists( $path . '.lock' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
		unlink( $path . '.lock' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $root );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_automatic_configured_store_reads_writes_and_deletes_when_document_root_is_unset(): void {
		$suffix             = bin2hex( random_bytes( 6 ) );
		$raw_root           = sys_get_temp_dir() . '/ran-booster-cli-store-' . $suffix;
		$temporary_boundary = sys_get_temp_dir() . '/ran-booster-cli-temp-' . $suffix;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $raw_root, 0700 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $temporary_boundary, 0700 ) );
		$root = realpath( $raw_root );
		self::assertIsString( $root );

		$site         = $root . '/home/site';
		$wordpress    = $site . '/public_html/blog';
		$content      = $wordpress . '/wp-content';
		$real_plugins = $site . '/real-plugins';
		$plugins_link = $site . '/plugins-link';
		$private      = $site . '/.ran-booster/' . str_repeat( 'a', 32 );
		$store_path   = $private . '/ran-booster-store.json';
		$wp_config    = $wordpress . '/wp-config.php';

		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
			self::assertTrue( mkdir( $content . '/plugins/ran-booster', 0700, true ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the canonical target directory for a symlinked WP_PLUGIN_DIR.
			self::assertTrue( mkdir( $real_plugins, 0700, true ) );
			self::assertTrue( symlink( $real_plugins, $plugins_link ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
			self::assertTrue( mkdir( $private, 0700, true ) );
			self::assertNotFalse(
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed the synthetic wp-config.php for automatic provenance verification.
				file_put_contents( $wp_config, "<?php\n/* That's all, stop editing! Happy publishing. */\n" )
			);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the wp-config writer.
			self::assertTrue( chmod( $wp_config, 0600 ) );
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

			$secrets->save_credential(
				'gh',
				'cli_profile',
				array(
					'label'         => 'CLI profile',
					'kind'          => 'classic',
					'configuration' => array(),
				),
				'cli-cron-secret-canary'
			);
			$material = $secrets->credential_material( 'gh', 'cli_profile' );
			self::assertIsArray( $material );
			self::assertSame( 'cli-cron-secret-canary', $material['secret'] ?? null );

			$_SERVER['DOCUMENT_ROOT'] = '';
			self::assertTrue( $secrets->has_healthy_managed_storage() );

			unset( $_SERVER['DOCUMENT_ROOT'] );
			$secrets->delete_managed_storage();
			self::assertFileDoesNotExist( $store_path );
			self::assertFileDoesNotExist( $store_path . '.lock' );
		} finally {
			InMemorySiteKeyStore::reset( $store_path );
			$this->remove_tree( $root );
			$this->remove_tree( $temporary_boundary );
		}
	}

	/**
	 * Recursively remove a disposable test directory tree.
	 */
	private function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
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

	/** @return array{string, string} */
	private function sidecar_fixture(): array {
		$root = sys_get_temp_dir() . '/ran-booster-converted-uninstall-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $root, 0700 ) );

		return array( $root, $root . '/ran-booster-store.json' );
	}

	private function real_secrets(
		string $path,
		SiteKeyStore $key_store,
		EncryptedSecretsEnvelopeCodec $codec,
		SecretsRuntimeAvailability $availability
	): SecretsFile {
		return new SecretsFile(
			$path,
			array(),
			ShippedSecretPolicyCatalog::create(),
			$key_store,
			$codec,
			availability: $availability
		);
	}

	private function assert_storage_preflight_refused( SecretsFile $secrets, string $expected_reason ): void {
		try {
			$secrets->assert_managed_storage_deletable();
			self::fail( 'Incomplete managed storage must fail the deletion preflight.' );
		} catch ( SecretsStorageUnavailable $failure ) {
			self::assertStringContainsString( 'incomplete', $failure->getMessage() );
			self::assertSame( $expected_reason, $failure->reason() );
		}
	}
}
