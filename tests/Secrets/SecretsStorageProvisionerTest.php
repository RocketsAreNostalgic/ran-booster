<?php

declare(strict_types=1);

namespace RAN\Tests\Secrets;

require_once __DIR__ . '/SecretsStorageWordPressFunctions.php';

// Native local filesystem behavior is part of this focused composition test.

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Secrets\PosixFilesystemProbe;
use RAN\Secrets\PrivateLocationCandidateResolver;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\WpConfigSecretsPathWriter;

/**
 * Verifies encrypted secrets storage provisioning, provenance, validation, recovery, and reset flows.
 */
#[CoversClass( SecretsStorageProvisioner::class )]
#[CoversClass( SecretsStorageProvisioningResult::class )]
final class SecretsStorageProvisionerTest extends TestCase {

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_invalid_wordpress_directory_constants_remain_unusable(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'ABSPATH', 123 );
		define( 'WP_CONTENT_DIR', false );

		$reflection  = new \ReflectionClass( SecretsStorageProvisioner::class );
		$provisioner = $reflection->newInstanceWithoutConstructor();

		self::assertSame( '', $reflection->getMethod( 'wordpress_root' )->invoke( $provisioner ) );
		self::assertSame( '', $reflection->getMethod( 'content_directory' )->invoke( $provisioner ) );
	}

	private string $root;
	private string $wordpress_root;
	private string $config_path;
	private string $candidate;
	private string $temporary_boundary;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_secrets_test_translations'] = array();
		$suffix                   = bin2hex( random_bytes( 8 ) );
		$this->root               = sys_get_temp_dir() . '/ran-booster-provisioner-' . $suffix;
		$this->temporary_boundary = sys_get_temp_dir() . '/ran-booster-temporary-boundary-' . $suffix;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $this->root, 0700 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $this->temporary_boundary, 0700 ) );
		$canonical_root = realpath( $this->root );
		self::assertIsString( $canonical_root );
		$this->root           = $canonical_root;
		$this->wordpress_root = $this->root . '/wordpress';
		$this->config_path    = $this->wordpress_root . '/wp-config.php';
		$this->candidate      = $this->root . '/private/.ran-booster/0123456789abcdef/ran-booster-store.json';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $this->wordpress_root . '/wp-content/plugins/ran-booster', 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $this->root . '/private', 0700 ) );
		self::assertNotFalse(
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
			file_put_contents(
				$this->config_path,
				"<?php\n\ndefine( 'DB_NAME', 'example' );\n\n/* That's all, stop editing! Happy publishing. */\n"
			)
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->config_path, 0600 ) );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_secrets_test_translations'] );
		$this->remove_tree( $this->root );
		$this->remove_tree( $this->temporary_boundary );
	}

	public function test_read_only_status_suggests_setup_without_running_the_probe_or_writer(): void {
		$provisioner = $this->provisioner();
		$result      = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::SETUP_AVAILABLE, $result->status() );
		self::assertSame( 'setup_available', $result->code() );
		self::assertSame( $this->candidate, $result->candidate_path() );
		self::assertTrue( $result->can_provision_automatically() );
		self::assertFalse( $provisioner->probe_called );
		self::assertFalse( $provisioner->writer_called );
		self::assertDirectoryDoesNotExist( dirname( $this->candidate ) );
	}

	#[DataProvider( 'unconfigured_database_key_cases' )]
	public function test_unconfigured_path_with_existing_or_unreadable_database_key_refuses_setup_available( bool $key_present, bool $key_throws, string $expected_code ): void {
		$provisioner                     = $this->provisioner();
		$provisioner->database_key_state = $key_throws ? 'throw' : ( $key_present ? 'present' : 'absent' );

		$status = $provisioner->status();
		self::assertSame( SecretsStorageProvisioningResult::MANUAL_REQUIRED, $status->status() );
		self::assertSame( $expected_code, $status->code() );
		self::assertNull( $status->candidate_path() );
		self::assertFalse( $status->can_provision_automatically() );
		self::assertFalse( $provisioner->resolver_called );
		if ( $key_present ) {
			self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $status->message() );
			self::assertStringContainsString( "this site's own copy of the encrypted file", $status->message() );
			self::assertStringContainsString( 'reset the database key in Settings → Secure credential storage', $status->message() );
			self::assertStringNotContainsString( 'reset the database key below', $status->message() );
			self::assertStringNotContainsString( 'source site', $status->message() );
			$auto_failure = SecretsStorageProvisioner::auto_provision_failure_message( $expected_code );
			self::assertLessThanOrEqual( 255, strlen( $auto_failure ) );
			self::assertStringContainsString( "configure this site's own encrypted file or reset the database key", $auto_failure );
			self::assertStringNotContainsString( 'source site', $auto_failure );
		}

		$provision = $provisioner->provision();
		self::assertSame( $expected_code, $provision->code() );
		self::assertFalse( $provisioner->probe_called );
		self::assertFalse( $provisioner->writer_called );
	}

	/** @return iterable<string, array{bool, bool, string}> */
	public static function unconfigured_database_key_cases(): iterable {
		yield 'existing database key' => array( true, false, 'storage_key_present_without_path' );
		yield 'unreadable database key' => array( false, true, 'storage_key_unavailable' );
	}

	public function test_unconfigured_path_detects_real_site_key_through_secrets_file_without_path_constant(): void {
		$key_store = new InMemorySiteKeyStore( 'unconfigured-db-key-test' );
		$key_store->load_or_create();
		try {
			$secrets               = new SecretsFile( null, array(), null, $key_store );
			$provisioner           = new TestSecretsStorageProvisioner( $this->temporary_boundary, $secrets );
			$provisioner->root     = $this->wordpress_root;
			$provisioner->included = array( $this->config_path );
			self::assertSame( 'storage_key_present_without_path', $provisioner->status()->code() );
		} finally {
			InMemorySiteKeyStore::reset( 'unconfigured-db-key-test' );
		}
	}

	public function test_unconfigured_database_key_reset_deletes_only_key_option_and_allows_fresh_provisioning(): void {
		$key_store = new InMemorySiteKeyStore( 'unconfigured-db-key-reset' );
		$key_store->load_or_create();
		$sentinel = $this->root . '/unrelated-site-file.txt';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Sentinel file proves database-key reset touches zero filesystem paths.
		self::assertNotFalse( file_put_contents( $sentinel, 'preserve-me' ) );
		try {
			$secrets                = new SecretsFile( null, array(), null, $key_store );
			$provisioner            = new TestSecretsStorageProvisioner( $this->temporary_boundary, $secrets, $key_store );
			$provisioner->root      = $this->wordpress_root;
			$provisioner->included  = array( $this->config_path );
			$provisioner->candidate = $this->candidate;

			$status = $provisioner->status();
			self::assertSame( 'storage_key_present_without_path', $status->code() );
			$offer = $provisioner->recovery_state( $status );
			self::assertIsArray( $offer );
			self::assertSame( 'reset_available', $offer['state'] );
			self::assertNull( $offer['candidate_path'] );
			self::assertNull( $offer['token'] );
			self::assertSame( SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION, $offer['confirmation'] );

			$invalid = $provisioner->reset_unconfigured_database_key( 'RESET STORAGE' );
			self::assertSame( 'storage_reset_request_invalid', $invalid->code() );
			self::assertNotNull( $key_store->load( false ) );
			self::assertSame( 'reset_available', $provisioner->recovery_state( $invalid )['state'] ?? null );

			$reset = $provisioner->reset_unconfigured_database_key( SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION );
			self::assertSame( 'storage_reset', $reset->code() );
			self::assertNull( $key_store->load( false ) );
			self::assertFalse( $provisioner->probe_called );
			self::assertFalse( $provisioner->writer_called );
			self::assertFileExists( $sentinel );

			self::assertSame( 'storage_reset_state_changed', $provisioner->reset_unconfigured_database_key( SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION )->code() );
			self::assertSame( SecretsStorageProvisioningResult::SETUP_AVAILABLE, $provisioner->status()->status() );
			self::assertSame( 'pending_verification', $provisioner->provision()->code() );
		} finally {
			InMemorySiteKeyStore::reset( 'unconfigured-db-key-reset' );
		}
	}

	public function test_unconfigured_database_key_reset_refuses_when_configured_secrets_path_exists(): void {
		$key_store = new InMemorySiteKeyStore( 'configured-path-refuses-db-key-reset' );
		$key_store->load_or_create();
		$configured_dir = $this->root . '/configured-secrets';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable configured storage directory for refusal test.
		self::assertTrue( mkdir( $configured_dir, 0700 ) );
		$configured_file = $configured_dir . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Sentinel ciphertext file proves refusal touches zero files.
		self::assertNotFalse( file_put_contents( $configured_file, 'keep-existing' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set owner-only permissions for configured storage file fixture.
		self::assertTrue( chmod( $configured_file, 0600 ) );
		try {
			$secrets                 = new SecretsFile( $configured_file, array(), null, $key_store );
			$provisioner             = new TestSecretsStorageProvisioner( $this->temporary_boundary, $secrets, $key_store );
			$provisioner->root       = $this->wordpress_root;
			$provisioner->included   = array( $this->config_path );
			$provisioner->configured = $configured_file;

			$refused = $provisioner->reset_unconfigured_database_key( SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION );
			self::assertSame( 'storage_reset_refused', $refused->code() );
			self::assertNotNull( $key_store->load( false ) );
			self::assertFileExists( $configured_file );
		} finally {
			InMemorySiteKeyStore::reset( 'configured-path-refuses-db-key-reset' );
		}
	}

	public function test_unconfigured_database_key_reset_default_wiring_handles_zero_row_race_and_succeeds_without_injected_key_store(): void {
		$previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$fake_wpdb     = new class() {
			public string $options    = 'wp_options';
			public string $last_error = '';
			/** @var list<object> */
			public array $last_result = array();
			/** @var array{option_value: string, autoload: string}|null */
			public ?array $row       = null;
			public bool $fail_delete = false;

			public function prepare( string $query, mixed ...$arguments ): string {
				foreach ( $arguments as $argument ) {
					$placeholder = substr( $query, (int) strpos( $query, '%' ), 2 );
					$replacement = '%i' === $placeholder
						? '`' . str_replace( '`', '``', (string) $argument ) . '`'
						: "'" . addslashes( (string) $argument ) . "'";
					$query       = (string) preg_replace( '/%[is]/', $replacement, $query, 1 );
				}

				return $query;
			}

			public function query( string $query ): int {
				$this->last_error  = '';
				$this->last_result = array();
				if ( 1 === preg_match( '/^SELECT (option_value|autoload) FROM `wp_options` WHERE option_name = \'([^\']+)\'$/', $query, $matches )
					&& \RAN\Secrets\SiteKeyStore::OPTION_NAME === stripslashes( $matches[2] )
				) {
					if ( null === $this->row ) {
						return 0;
					}
					$this->last_result = array( (object) array( $matches[1] => $this->row[ $matches[1] ] ) );

					return 1;
				}
				if ( 1 === preg_match( '/^INSERT IGNORE INTO `wp_options` \(option_name, option_value, autoload\) VALUES \(\'([^\']+)\', \'((?:\\\\.|[^\'])*)\', \'([^\']+)\'\)$/', $query, $matches )
					&& \RAN\Secrets\SiteKeyStore::OPTION_NAME === stripslashes( $matches[1] )
				) {
					if ( null !== $this->row ) {
						return 0;
					}
					$this->row = array(
						'option_value' => stripslashes( $matches[2] ),
						'autoload'     => stripslashes( $matches[3] ),
					);

					return 1;
				}
				if ( str_starts_with( $query, 'DELETE FROM `wp_options` WHERE option_name = \'' . \RAN\Secrets\SiteKeyStore::OPTION_NAME . '\'' ) ) {
					if ( $this->fail_delete || null === $this->row ) {
						return 0;
					}
					$this->row = null;

					return 1;
				}

				return 0;
			}
		};

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Bind a disposable wpdb double to verify default SiteKeyStore wiring without injecting $key_store.
		$GLOBALS['wpdb'] = $fake_wpdb;
		try {
			( new \RAN\Secrets\SiteKeyStore() )->load_or_create();
			$secrets                = new SecretsFile( null, array() );
			$provisioner            = new TestSecretsStorageProvisioner( $this->temporary_boundary, $secrets );
			$provisioner->root      = $this->wordpress_root;
			$provisioner->included  = array( $this->config_path );
			$provisioner->candidate = $this->candidate;

			self::assertSame( 'storage_key_present_without_path', $provisioner->status()->code() );

			// A zero-row DELETE race fails closed and preserves the retry offer without requiring reload.
			$fake_wpdb->fail_delete = true;
			$failed                 = $provisioner->reset_unconfigured_database_key( SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION );
			self::assertSame( 'storage_reset_failed', $failed->code() );
			self::assertNotNull( $fake_wpdb->row );
			$retry_offer = $provisioner->recovery_state( $failed );
			self::assertIsArray( $retry_offer );
			self::assertSame( 'reset_available', $retry_offer['state'] );
			self::assertSame( SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION, $retry_offer['confirmation'] );

			// Retry succeeds via default SiteKeyStore wiring and leaves storage ready to provision.
			$fake_wpdb->fail_delete = false;
			$reset                  = $provisioner->reset_unconfigured_database_key( SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION );
			self::assertSame( 'storage_reset', $reset->code() );
			self::assertNull( $fake_wpdb->row );
			self::assertSame( SecretsStorageProvisioningResult::SETUP_AVAILABLE, $provisioner->status()->status() );
		} finally {
			if ( null === $previous_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore prior wpdb test global after verifying default SiteKeyStore wiring.
				$GLOBALS['wpdb'] = $previous_wpdb;
			}
		}
	}

	public function test_localizes_factory_status_and_pending_messages_without_changing_codes_or_paths(): void {
		$GLOBALS['ran_booster_secrets_test_translations']['ran-booster'] = array(
			'Credentials and secure storage are only needed for private repositories or Push-to-Deploy.' => 'Stockage sécurisé prêt.',
			'WordPress must reload before the encrypted secrets path can be trusted.' => 'WordPress doit recharger.',
			'Encrypted secrets storage is incomplete, unreadable or could not be authenticated.' => 'Stockage chiffré incomplet.',
		);
		$provisioner = $this->provisioner();
		$status      = $provisioner->status();
		$pending     = $provisioner->provision();
		$attention   = SecretsStorageProvisioningResult::storage_needs_attention(
			$this->candidate,
			SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC
		);

		self::assertSame( 'Stockage sécurisé prêt.', $status->message() );
		self::assertSame( 'setup_available', $status->code() );
		self::assertSame( $this->candidate, $status->candidate_path() );
		self::assertSame( 'WordPress doit recharger.', $pending->message() );
		self::assertSame( 'pending_verification', $pending->code() );
		self::assertSame( $this->candidate, $pending->candidate_path() );
		self::assertSame( 'Stockage chiffré incomplet.', $attention->message() );
	}

	public function test_localizes_configured_storage_item_diagnostics_without_changing_codes_modes_or_paths(): void {
		$GLOBALS['ran_booster_secrets_test_translations']['ran-booster'] = array(
			"Configured secrets storage item\004directory" => 'répertoire',
			"Configured secrets storage item\004file"      => 'fichier',
			"Configured secrets storage item\004lock file" => 'fichier verrou',
			'The configured secrets %1$s uses mode %2$04o; mode %3$04o is required.' => 'Le secret %1$s utilise le mode %2$04o ; le mode %3$04o est requis.',
		);

		$directory = $this->root . '/translated-directory';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $directory, 0755 ) );
		$provisioner             = $this->provisioner();
		$provisioner->configured = $directory . '/ran-booster-store.json';
		$directory_result        = $provisioner->status();

		self::assertSame( 'storage_directory_unusable', $directory_result->code() );
		self::assertSame( $provisioner->configured, $directory_result->candidate_path() );
		self::assertStringContainsString( 'répertoire', $directory_result->message() );
		self::assertStringContainsString( '0755', $directory_result->message() );
		self::assertStringContainsString( '0700', $directory_result->message() );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $directory, 0700 ) );
		$file = $provisioner->configured;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $file, '{}' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $file, 0644 ) );
		$file_result = $provisioner->status();

		self::assertSame( 'storage_file_unusable', $file_result->code() );
		self::assertSame( $file, $file_result->candidate_path() );
		self::assertStringContainsString( 'fichier', $file_result->message() );
		self::assertStringContainsString( '0644', $file_result->message() );
		self::assertStringContainsString( '0600', $file_result->message() );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $file, 0600 ) );
		$lock = $file . '.lock';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $lock, '' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $lock, 0644 ) );
		$lock_result = $provisioner->status();

		self::assertSame( 'storage_lock_unusable', $lock_result->code() );
		self::assertSame( $file, $lock_result->candidate_path() );
		self::assertStringContainsString( 'fichier verrou', $lock_result->message() );
		self::assertStringContainsString( '0644', $lock_result->message() );
		self::assertStringContainsString( '0600', $lock_result->message() );
	}

	public function test_localizes_mode_ownership_readability_and_writability_issues(): void {
		$GLOBALS['ran_booster_secrets_test_translations']['ran-booster'] = array(
			"Configured secrets storage item\004file" => 'fichier',
			'The configured secrets %1$s uses mode %2$04o; mode %3$04o is required.' => 'Mode : %1$s, %2$04o au lieu de %3$04o.',
			'The configured secrets %s is not owned by the PHP process user.' => 'Propriétaire PHP incorrect : %s.',
			'The configured secrets %s is not readable by PHP.' => 'PHP ne peut pas lire : %s.',
			'The configured secrets %s is not writable by PHP.' => 'PHP ne peut pas écrire : %s.',
		);
		$method = new \ReflectionMethod( SecretsStorageProvisioner::class, 'access_issues' );
		$issues = $method->invoke(
			$this->provisioner(),
			$this->root . '/does-not-exist',
			array(
				'mode' => 0644,
				'uid'  => -1,
			),
			0600,
			'file'
		);

		self::assertSame(
			array(
				'Mode : fichier, 0644 au lieu de 0600.',
				'Propriétaire PHP incorrect : fichier.',
				'PHP ne peut pas lire : fichier.',
				'PHP ne peut pas écrire : fichier.',
			),
			$issues
		);

		$fallback_issues = $method->invoke(
			$this->provisioner(),
			$this->root . '/does-not-exist',
			array(
				'mode' => 0644,
				'uid'  => -1,
			),
			0600,
			'unexpected item'
		);

		self::assertSame( 'Mode : unexpected item, 0644 au lieu de 0600.', $fallback_issues[0] );
	}

	public function test_localizes_managed_storage_diagnostic_branches_without_changing_match_routing(): void {
		$directory = $this->root . '/translated-managed-diagnostics';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$provisioner                 = $this->provisioner();
		$provisioner->configured     = $directory . '/ran-booster-store.json';
		$provisioner->health_failure = true;
		$generic                     = \RAN\Secrets\SecretsStorageUnavailable::REASON_GENERIC;
		$cases                       = array(
			array( \RAN\Secrets\SecretsStorageUnavailable::REASON_KEY_MISSING, 'Fixture storage failure.', 'storage_key_missing' ),
			array( \RAN\Secrets\SecretsStorageUnavailable::REASON_FILE_MISSING, 'Fixture storage failure.', 'storage_file_missing' ),
			array( \RAN\Secrets\SecretsStorageUnavailable::REASON_LOCK_MISSING, 'Fixture storage failure.', 'storage_lock_missing' ),
			array( 'unexpected_reason', 'Fixture storage failure.', 'unexpected_reason' ),
			array( \RAN\Secrets\SecretsStorageUnavailable::REASON_AUTHENTICATION_FAILED, 'Fixture storage failure.', 'storage_authentication_failed' ),
			array( \RAN\Secrets\SecretsStorageUnavailable::REASON_DOCUMENT_INVALID, 'Fixture storage failure.', 'storage_document_invalid' ),
			array( \RAN\Secrets\SecretsStorageUnavailable::REASON_KEY_UNAVAILABLE, 'Fixture storage failure.', 'storage_key_unavailable' ),
			array( \RAN\Secrets\SecretsStorageUnavailable::REASON_FILE_UNUSABLE, 'Fixture storage failure.', 'storage_file_unusable' ),
			array( \RAN\Secrets\SecretsStorageUnavailable::REASON_LOCK_UNUSABLE, 'Fixture storage failure.', 'storage_lock_unusable' ),
			array( $generic, 'The encrypted Booster secrets document could not be authenticated.', 'storage_unavailable' ),
			array( $generic, 'An unclassified fixture failure.', 'storage_unavailable' ),
		);

		foreach ( $cases as $case ) {
			$reason                              = $case[0];
			$message                             = $case[1];
			$code                                = $case[2];
			$provisioner->health_failure_reason  = $reason;
			$provisioner->health_failure_message = $message;
			$GLOBALS['ran_booster_secrets_test_translations']['ran-booster'] = array(
				$this->managed_diagnostic_message_for_code( $code ) => 'Diagnostic traduit : ' . $code,
			);

			$result = $provisioner->status();

			self::assertSame( $code, $result->code(), $message );
			self::assertSame( $provisioner->configured, $result->candidate_path(), $message );
			self::assertSame( 'Diagnostic traduit : ' . $code, $result->message(), $message );
		}
	}

	public function test_unavailable_location_retains_bounded_discarded_candidate_diagnostics(): void {
		$provisioner                       = $this->provisioner();
		$provisioner->resolver_fails       = true;
		$provisioner->discarded_candidates = array(
			array(
				'directory' => $this->root . '/account/.ran-booster/0123456789abcdef',
				'code'      => 'php_accessible_group_writable_ancestor',
				'reason'    => 'The host ancestor is writable by the PHP group.',
				'component' => $this->root,
			),
		);

		$result = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::MANUAL_REQUIRED, $result->status() );
		self::assertSame( 'location_unavailable', $result->code() );
		self::assertSame( $provisioner->discarded_candidates, $result->discarded_candidates() );
		self::assertFalse( $provisioner->probe_called );
		self::assertFalse( $provisioner->writer_called );
	}

	public function test_provision_probes_then_writes_and_remains_pending_until_afresh_configuration_check(): void {
		$provisioner = $this->provisioner();

		$pending = $provisioner->provision();

		self::assertSame( SecretsStorageProvisioningResult::PENDING_VERIFICATION, $pending->status() );
		self::assertTrue( $pending->requires_next_request_verification() );
		self::assertTrue( $provisioner->probe_called );
		self::assertTrue( $provisioner->writer_called );
		self::assertDirectoryExists( dirname( $this->candidate ) );
		self::assertFileDoesNotExist( $this->candidate );
		self::assertStringContainsString(
			"define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '" . dirname( $this->candidate ) . "' );",
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
			(string) file_get_contents( $this->config_path )
		);
		self::assertStringNotContainsString(
			'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE',
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
			(string) file_get_contents( $this->config_path )
		);

		$provisioner->configured = $this->candidate;
		$configured              = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::PATH_CONFIGURED, $configured->status() );
		self::assertTrue( $configured->has_configured_path() );
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, $configured->path_source() );
	}

	public function test_definitive_config_failure_removes_its_empty_leaf_and_allows_retry(): void {
		$provisioner = $this->provisioner();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Capture the exact disposable configuration to restore it before retrying.
		$original = file_get_contents( $this->config_path );
		self::assertIsString( $original );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Make only the disposable configuration unsuitable for the constrained writer.
		self::assertNotFalse( file_put_contents( $this->config_path, "<?php\n" ) );
		self::assertSame( 'marker_invalid', $provisioner->provision()->code() );
		self::assertDirectoryDoesNotExist( dirname( $this->candidate ) );
		self::assertFileExists( dirname( $this->candidate, 2 ) . '/.htaccess' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Restore the original disposable config so the next request can provision.
		self::assertNotFalse( file_put_contents( $this->config_path, $original ) );
		self::assertTrue( $this->provisioner()->provision()->requires_next_request_verification() );
		self::assertDirectoryExists( dirname( $this->candidate ) );
	}

	public function test_losing_provisioning_request_keeps_the_configured_winner_and_retires_its_own_leaf(): void {
		$winner = $this->provisioner();
		self::assertTrue( $winner->provision()->requires_next_request_verification() );
		$loser            = $this->provisioner();
		$loser->candidate = dirname( $this->candidate, 2 ) . '/fedcba9876543210/ran-booster-store.json';
		self::assertSame( 'constant_exists', $loser->provision()->code() );
		self::assertDirectoryDoesNotExist( dirname( $loser->candidate ) );
		self::assertDirectoryExists( dirname( $this->candidate ) );
		self::assertTrue( ( new WpConfigSecretsPathWriter() )->has_owned_definition( $this->config_path, $this->candidate ) );
	}

	public function test_uncertain_replacement_leaves_its_directory_for_inspection(): void {
		$provisioner                      = $this->provisioner();
		$provisioner->writer_failure_code = 'replacement_readback_failed';
		self::assertSame( 'replacement_readback_failed', $provisioner->provision()->code() );
		self::assertDirectoryExists( dirname( $this->candidate ) );
	}

	public function test_configuration_facts_reuse_source_classification_without_authentication(): void {
		$provisioner             = $this->provisioner();
		$provisioner->configured = $this->root . '/custom/secrets.json';
		$this->write_manual_config( dirname( $provisioner->configured ) );
		$provisioner->health_failure = true;
		self::assertSame(
			array(
				'path'   => $provisioner->configured,
				'source' => 'manual',
			),
			$provisioner->configuration_facts()
		);
		self::assertFalse( $provisioner->probe_called );
		self::assertFalse( $provisioner->writer_called );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Restore the empty synthetic config before testing the exact writer.
		self::assertNotFalse( file_put_contents( $this->config_path, "<?php\n/* That's all, stop editing! Happy publishing. */\n" ) );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );
		$provisioner->configured = $this->candidate;
		self::assertSame(
			array(
				'path'   => $this->candidate,
				'source' => 'automatic',
			),
			$provisioner->configuration_facts()
		);
		$provisioner->configured = false;
		self::assertNull( $provisioner->configuration_facts() );
	}

	public function test_valid_manual_override_is_handled_before_automatic_suggestion_resolution(): void {
		$manual = $this->root . '/manual';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $manual, 0700 ) );
		$provisioner             = $this->provisioner();
		$provisioner->configured = $manual . '/ran-booster-store.json';
		$this->write_manual_config( dirname( $provisioner->configured ) );

		$result = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::PATH_CONFIGURED, $result->status() );
		self::assertSame( $manual . '/ran-booster-store.json', $result->candidate_path() );
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL, $result->path_source() );
		self::assertFalse( $provisioner->resolver_called );
		self::assertFalse( $provisioner->probe_called );
		self::assertFalse( $provisioner->writer_called );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_directory_constant_appends_the_managed_filename(): void {
		$wp_config_directory = $this->root . '/public';
		$directory           = dirname( $wp_config_directory ) . '/operator-private';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $directory );

		$provisioner                             = $this->provisioner();
		$provisioner->read_runtime_configuration = true;
		$result                                  = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::PATH_CONFIGURED, $result->status() );
		self::assertSame( $directory . '/ran-booster-store.json', $result->candidate_path() );
		self::assertSame( $directory . '/ran-booster-store.json', ( new SecretsFile() )->path() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_legacy_file_constant_blocks_otherwise_valid_directory_configuration(): void {
		$wp_config_directory = $this->root . '/public';
		$directory           = dirname( $wp_config_directory ) . '/operator-private';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $directory );
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE', $directory . '/legacy-secrets.json' );

		$provisioner                             = $this->provisioner();
		$provisioner->read_runtime_configuration = true;
		$result                                  = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::MANUAL_REQUIRED, $result->status() );
		self::assertSame( 'configured_path_invalid', $result->code() );
		self::assertNull( $provisioner->configuration_facts() );
		self::assertNull( $result->candidate_path() );
		self::assertNull( ( new SecretsFile() )->path() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_legacy_file_constant_is_rejected_even_when_its_path_is_otherwise_valid(): void {
		$wp_config_directory = $this->root . '/public';
		$directory           = dirname( $wp_config_directory ) . '/operator-file';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE', $directory . '/ran-booster-store.json' );

		$provisioner                             = $this->provisioner();
		$provisioner->read_runtime_configuration = true;
		$result                                  = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::MANUAL_REQUIRED, $result->status() );
		self::assertSame( 'configured_path_invalid', $result->code() );
		self::assertNull( $provisioner->configuration_facts() );
		self::assertNull( $result->candidate_path() );
		self::assertNull( ( new SecretsFile() )->path() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_raw_relative_directory_constant_is_rejected_by_both_consumers(): void {
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', 'relative/private' );

		$provisioner                             = $this->provisioner();
		$provisioner->read_runtime_configuration = true;
		$result                                  = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::MANUAL_REQUIRED, $result->status() );
		self::assertSame( 'configured_path_invalid', $result->code() );
		self::assertNull( $result->candidate_path() );
		self::assertNull( ( new SecretsFile() )->path() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_raw_relative_file_constant_is_rejected_by_both_consumers(): void {
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE', 'relative/private/ran-booster-store.json' );

		$provisioner                             = $this->provisioner();
		$provisioner->read_runtime_configuration = true;
		$result                                  = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::MANUAL_REQUIRED, $result->status() );
		self::assertSame( 'configured_path_invalid', $result->code() );
		self::assertNull( $result->candidate_path() );
		self::assertNull( ( new SecretsFile() )->path() );
	}

	public function test_configured_path_reports_authenticated_and_broken_storage_truthfully(): void {
		$manual = $this->root . '/manual-health';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $manual, 0700 ) );
		$provisioner             = $this->provisioner();
		$provisioner->configured = $manual . '/ran-booster-store.json';
		$provisioner->healthy    = true;

		self::assertSame(
			SecretsStorageProvisioningResult::STORAGE_HEALTHY,
			$provisioner->status()->status()
		);

		$provisioner->health_failure = true;
		$result                      = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, $result->status() );
		self::assertSame( 'storage_unavailable', $result->code() );
		self::assertStringNotContainsString( $this->root, $result->message() );
	}

	public function test_configured_path_explains_missing_and_insecure_directory(): void {
		$directory                       = $this->root . '/manual-attention';
		$provisioner                     = $this->provisioner();
		$provisioner->configured         = $directory . '/ran-booster-store.json';
		$provisioner->database_key_state = 'present';

		$result = $provisioner->status();
		self::assertSame( SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, $result->status() );
		self::assertSame( 'storage_directory_unavailable', $result->code() );
		self::assertStringContainsString( 'execute/traverse', $result->message() );
		self::assertStringContainsString( '0700', $result->message() );
		self::assertStringContainsString( 'ran-booster-store.json', $result->message() );
		self::assertStringContainsString( 'ran-booster-store.json.lock', $result->message() );
		self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $result->message() );
		self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE', $result->message() );
		self::assertStringContainsString( 'Reset database key', $result->message() );
		self::assertStringNotContainsString( $this->root, $result->message() );
		self::assertNull( $provisioner->recovery_state( $result ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $directory, 0755 ) );
		$result = $provisioner->status();
		self::assertSame( 'storage_directory_unusable', $result->code() );
		self::assertStringContainsString( '0755', $result->message() );
		self::assertStringContainsString( '0700', $result->message() );
		self::assertStringNotContainsString( $this->root, $result->message() );
	}

	public function test_configured_path_explains_unsafe_file_permissions(): void {
		$directory = $this->root . '/manual-file-attention';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$file = $directory . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $file, '{}' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $file, 0644 ) );

		$provisioner             = $this->provisioner();
		$provisioner->configured = $file;
		$result                  = $provisioner->status();

		self::assertSame( 'storage_file_unusable', $result->code() );
		self::assertStringContainsString( '0644', $result->message() );
		self::assertStringContainsString( '0600', $result->message() );
		self::assertStringNotContainsString( $this->root, $result->message() );
	}

	public function test_configured_path_explains_missing_and_unsafe_lock_file(): void {
		$directory = $this->root . '/manual-lock-attention';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$file = $directory . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $file, '{}' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $file, 0600 ) );

		$provisioner             = $this->provisioner();
		$provisioner->configured = $file;
		$result                  = $provisioner->status();
		self::assertSame( 'storage_lock_missing', $result->code() );
		self::assertStringContainsString( 'matching lock file is missing', $result->message() );

		$lock = $file . '.lock';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $lock, '' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $lock, 0644 ) );
		$result = $provisioner->status();
		self::assertSame( 'storage_lock_unusable', $result->code() );
		self::assertStringContainsString( '0644', $result->message() );
		self::assertStringContainsString( '0600', $result->message() );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $lock, 0600 ) );
		self::assertSame( SecretsStorageProvisioningResult::PATH_CONFIGURED, $provisioner->status()->status() );
	}

	public function test_configured_path_distinguishes_incomplete_and_authentication_failures(): void {
		$directory = $this->root . '/manual-managed-attention';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$provisioner                 = $this->provisioner();
		$provisioner->configured     = $directory . '/ran-booster-store.json';
		$provisioner->health_failure = true;

		$provisioner->health_failure_reason  = \RAN\Secrets\SecretsStorageUnavailable::REASON_FILE_MISSING;
		$provisioner->health_failure_message = 'Unmatched fixture text.';
		self::assertSame( 'storage_file_missing', $provisioner->status()->code() );

		$provisioner->health_failure_reason = \RAN\Secrets\SecretsStorageUnavailable::REASON_KEY_MISSING;
		$result                             = $provisioner->status();
		self::assertSame( 'storage_key_missing', $result->code() );
		self::assertStringContainsString( 'database encryption key is missing', $result->message() );
		self::assertStringContainsString( 'will not delete unauthenticated ciphertext', $result->message() );

		$provisioner->health_failure_reason  = \RAN\Secrets\SecretsStorageUnavailable::REASON_AUTHENTICATION_FAILED;
		$provisioner->health_failure_message = 'Unmatched fixture text.';
		$result                              = $provisioner->status();
		self::assertSame( 'storage_authentication_failed', $result->code() );
		self::assertStringContainsString( 'same backup', $result->message() );
		self::assertStringNotContainsString( $this->root, $result->message() );
	}

	public function test_manual_path_does_not_require_automatic_filesystem_eligibility(): void {
		$manual = $this->root . '/manual-platform';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $manual, 0700 ) );
		$provisioner                 = $this->provisioner();
		$provisioner->configured     = $manual . '/ran-booster-store.json';
		$provisioner->local_platform = false;

		self::assertSame(
			SecretsStorageProvisioningResult::PATH_CONFIGURED,
			$provisioner->status()->status()
		);
	}

	public function test_manual_path_source_does_not_depend_on_candidate_discovery(): void {
		$manual = $this->root . '/manual';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $manual, 0700 ) );
		$provisioner             = $this->provisioner();
		$provisioner->configured = $manual . '/ran-booster-store.json';
		$this->write_manual_config( dirname( $provisioner->configured ) );
		$provisioner->resolver_throws       = true;
		$provisioner->document_root_missing = true;

		$result = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::PATH_CONFIGURED, $result->status() );
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL, $result->path_source() );
		self::assertFalse( $provisioner->resolver_called );
	}

	public function test_manual_override_inside_word_press_is_rejected_with_privileged_correction_path(): void {
		$provisioner             = $this->provisioner();
		$provisioner->configured = $this->wordpress_root . '/ran-booster-store.json';
		$this->write_manual_config( dirname( $provisioner->configured ) );

		$result = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, $result->status() );
		self::assertSame( 'configured_path_unsafe', $result->code() );
		self::assertSame( $this->wordpress_root . '/ran-booster-store.json', $result->candidate_path() );
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL, $result->path_source() );
		self::assertStringContainsString( 'manual storage instructions', $result->message() );
		self::assertFalse( $provisioner->resolver_called );
	}

	public function test_unsafe_booster_owned_directory_definition_is_attributed_to_automatic_setup(): void {
		$configured = $this->wordpress_root . '/private/ran-booster-store.json';
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $configured );
		$provisioner             = $this->provisioner();
		$provisioner->configured = $configured;

		$result = $provisioner->status();

		self::assertSame( 'configured_path_unsafe', $result->code() );
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, $result->path_source() );
		self::assertFalse( $provisioner->resolver_called );
	}

	public function test_a_booster_written_setting_cannot_authorize_unknown_mapping_or_reset(): void {
		$provisioner                           = $this->provisioner();
		$provisioner->configured               = $this->candidate;
		$provisioner->document_root_override   = $this->wordpress_root . '/wp-content';
		$provisioner->orphaned_reset_available = true;
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );

		$status = $provisioner->status();
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, $status->path_source() );
		self::assertSame( 'configured_path_unsafe', $status->code() );
		self::assertStringContainsString( 'manual storage instructions', $status->message() );
		self::assertNull( $provisioner->recovery_state( $status ) );
		self::assertSame(
			'storage_reset_state_changed',
			$provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code()
		);
		self::assertTrue( ( new WpConfigSecretsPathWriter() )->has_owned_definition( $this->config_path, $this->candidate ) );
	}

	public function test_automatic_configured_path_validates_without_document_root_while_unsafe_paths_fail(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the provisioned automatic leaf directory for CLI/cron validation.
		self::assertTrue( mkdir( dirname( $this->candidate ), 0700, true ) );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );

		$provisioner                        = $this->provisioner();
		$provisioner->configured            = $this->candidate;
		$provisioner->document_root_missing = true;

		$status = $provisioner->status();
		self::assertSame( SecretsStorageProvisioningResult::PATH_CONFIGURED, $status->status() );
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, $status->path_source() );

		$provisioner->configured = $this->wordpress_root . '/.ran-booster/0123456789abcdef/ran-booster-store.json';
		self::assertSame( 'configured_path_unsafe', $provisioner->status()->code() );

		// A relocated WP_PLUGIN_DIR outside ABSPATH and WP_CONTENT_DIR rejects candidates inside it when DOCUMENT_ROOT is unset.
		$relocated_plugins = $this->root . '/shared-plugins';
		$inside_plugins    = $relocated_plugins . '/.ran-booster/0123456789abcdef/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a relocated WP_PLUGIN_DIR outside ABSPATH and WP_CONTENT_DIR.
		self::assertTrue( mkdir( dirname( $inside_plugins ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Reset wp-config.php before writing Booster's owned definition for the relocated-plugin candidate.
		self::assertNotFalse( file_put_contents( $this->config_path, "<?php\n/* That's all, stop editing! Happy publishing. */\n" ) );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $inside_plugins );
		$provisioner->plugins_dir_override = $relocated_plugins;
		$provisioner->configured           = $inside_plugins;
		self::assertSame( 'configured_path_unsafe', $provisioner->status()->code() );

		// A leftover automatic marker comment alongside a different active path must fail closed without DOCUMENT_ROOT.
		$other_path = $this->root . '/private/.ran-booster/fedcba9876543210/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create an eligible sibling directory that does not match the marker's owned path.
		self::assertTrue( mkdir( dirname( $other_path ), 0700, true ) );
		self::assertNotFalse(
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed a leftover automatic marker comment paired with a different path constant.
			file_put_contents(
				$this->config_path,
				"<?php\n/* RAN Booster encrypted secrets storage. */\ndefine( 'RAN_BOOSTER_SECRETS_FILE', "
				. sprintf( "'%s'", addcslashes( $other_path, "\\'" ) )
				. " );\n"
			)
		);
		$provisioner->plugins_dir_override = null;
		$provisioner->configured           = $other_path;
		$leftover_status                   = $provisioner->status();
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, $leftover_status->path_source() );
		self::assertSame( 'configured_path_unsafe', $leftover_status->code() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_symlinked_wp_plugin_dir_resolves_canonical_boundary_without_breaking_healthy_storage(): void {
		$real_plugins = $this->root . '/real-plugins';
		$plugins_link = $this->root . '/plugins-link';
		$inside_real  = $real_plugins . '/.ran-booster/0123456789abcdef/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the canonical target directory for a symlinked WP_PLUGIN_DIR.
		self::assertTrue( mkdir( dirname( $inside_real ), 0700, true ) );
		self::assertTrue( symlink( $real_plugins, $plugins_link ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the healthy automatic storage leaf directory outside WP_PLUGIN_DIR.
		self::assertTrue( mkdir( dirname( $this->candidate ), 0700, true ) );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Model a symlinked WordPress WP_PLUGIN_DIR in this isolated process test.
		define( 'WP_PLUGIN_DIR', $plugins_link );

		$provisioner                             = $this->provisioner();
		$provisioner->use_real_plugins_directory = true;
		$provisioner->configured                 = $this->candidate;
		$provisioner->document_root_missing      = true;

		$status = $provisioner->status();
		self::assertSame( SecretsStorageProvisioningResult::PATH_CONFIGURED, $status->status() );
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, $status->path_source() );

		// A candidate inside the symlinked WP_PLUGIN_DIR's canonical target must still be rejected.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Reset wp-config.php before writing an owned definition for the canonical-target candidate.
		self::assertNotFalse( file_put_contents( $this->config_path, "<?php\n/* That's all, stop editing! Happy publishing. */\n" ) );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $inside_real );
		$provisioner->configured = $inside_real;
		self::assertSame( 'configured_path_unsafe', $provisioner->status()->code() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_safe_deploy_owned_operator_config_works_without_a_document_root(): void {
		require __DIR__ . '/fixtures/shared-host-functions.php';
		$manual = $this->root . '/deployed-private';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Prepare a private directory for this synthetic deployment config.
		self::assertTrue( mkdir( $manual, 0700 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed the exact synthetic operator configuration bytes.
		self::assertNotFalse( file_put_contents( $this->config_path, sprintf( "<?php\ndefine( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '%s' );\n", addcslashes( $manual, "\\'" ) ) ) );
		$GLOBALS['ran_booster_shared_host_stat'] = array(
			'path' => $this->config_path,
			'uid'  => posix_geteuid() + 10000,
			'gid'  => posix_getegid(),
		);
		$provisioner                             = $this->provisioner();
		$provisioner->configured                 = $manual . '/ran-booster-store.json';
		$provisioner->document_root_missing      = true;
		$status                                  = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::PATH_CONFIGURED, $status->status() );
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL, $status->path_source() );
		self::assertFalse( $provisioner->writer_called );
	}

	public function test_a_reformatted_booster_marker_preserves_provenance_without_granting_mutation_custody(): void {
		$writer      = new WpConfigSecretsPathWriter();
		$provisioner = $this->provisioner();
		$config      = "<?php\n/** RAN Booster encrypted\n * secrets storage. */\n"
			. sprintf( "define( \"RAN_BOOSTER_ENCRYPTED_SECRETS_DIR\", '%s' );\n", addcslashes( dirname( $this->candidate ), "\\'" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed a deliberately reformatted but identifiable fixture marker and setting.
		self::assertNotFalse( file_put_contents( $this->config_path, $config ) );
		$provisioner->configured               = $this->candidate;
		$provisioner->document_root_override   = $this->wordpress_root . '/wp-content';
		$provisioner->orphaned_reset_available = true;
		$status                                = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, $status->path_source() );
		self::assertSame( 'configured_path_unsafe', $status->code() );
		self::assertNull( $provisioner->recovery_state( $status ) );
		self::assertFalse( $writer->assert_owned_definition_removable( $this->config_path, $this->candidate ) );
		self::assertFalse( $writer->remove_owned_definition( $this->config_path, $this->candidate ) );
		self::assertFalse( $writer->retarget_owned_definition( $this->config_path, $this->candidate, $this->root . '/other/ran-booster-store.json' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify failed mutation left the exact fixture bytes unchanged.
		self::assertSame( $config, file_get_contents( $this->config_path ) );
	}

	public function test_unreadable_and_ambiguous_config_provenance_cannot_grant_the_operator_exception(): void {
		$provisioner                        = $this->provisioner();
		$provisioner->configured            = $this->candidate;
		$provisioner->document_root_missing = true;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Model a deployment configuration that the current PHP process cannot read.
		self::assertTrue( chmod( $this->config_path, 0000 ) );
		try {
			$status = $provisioner->status();
			self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN, $status->path_source() );
			self::assertSame( 'configured_path_unsafe', $status->code() );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore fixture permissions for the next case.
			self::assertTrue( chmod( $this->config_path, 0600 ) );
		}

		$config = "<?php\n/* RAN Booster encrypted secrets storage. */\n/** RAN Booster encrypted secrets storage. */\n"
			. sprintf( "define( \"RAN_BOOSTER_ENCRYPTED_SECRETS_DIR\", '%s' );\n", addcslashes( dirname( $this->candidate ), "\\'" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write the ambiguous fixture bytes only.
		self::assertNotFalse( file_put_contents( $this->config_path, $config ) );
		$status = $provisioner->status();
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN, $status->path_source() );
		self::assertSame( 'configured_path_unsafe', $status->code() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_wp_cli_reads_only_the_selected_config_for_provenance(): void {
		require __DIR__ . '/fixtures/wp-cli-config-functions.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Model the WordPress CLI bootstrap in this isolated test.
		define( 'WP_CLI', true );
		$account     = $this->root . '/www/vhosts/example';
		$wordpress   = $account . '/httpdocs';
		$config_path = $wordpress . '/wp-config.php';
		$selected    = $this->root . '/cli-config.php';
		$private     = $account . '/operator-private';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a wider-webroot layout where only the operator exception authorizes the private path.
		self::assertTrue( mkdir( $wordpress . '/wp-content/plugins/ran-booster', 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Prepare an existing private directory for the operator-path fixture.
		self::assertTrue( mkdir( $private, 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed the site wp-config.php inside the wider-webroot fixture.
		self::assertNotFalse( file_put_contents( $config_path, "<?php\n/* That's all, stop editing! Happy publishing. */\n" ) );
		$provisioner                        = $this->provisioner();
		$provisioner->root                  = $wordpress;
		$provisioner->configured            = $private . '/ran-booster-store.json';
		$provisioner->document_root_missing = true;

		$manual    = "<?php\ndefine( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', " . sprintf( "'%s'", addcslashes( $private, "\\'" ) ) . " );\n";
		$marker    = '/* RAN Booster encrypted secrets storage. */';
		$automatic = "<?php\n$marker\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed the exact selected synthetic file.
		self::assertNotFalse( file_put_contents( $selected, $automatic ) );
		$GLOBALS['ran_booster_cli_selected_config'] = $selected;
		$provisioner->included                      = array();
		$status                                     = $provisioner->status();
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, $status->path_source() );
		self::assertSame( 'configured_path_unsafe', $status->code() );

		// Each included file has the opposite marker state to the config WP-CLI selected.
		$provisioner->included = array( $config_path );
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, $provisioner->status()->path_source() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Swap the exact synthetic files' marker states.
		self::assertNotFalse( file_put_contents( $config_path, $automatic ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Swap the exact synthetic files' marker states.
		self::assertNotFalse( file_put_contents( $selected, $manual ) );
		$status = $provisioner->status();
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL, $status->path_source() );
		self::assertSame( SecretsStorageProvisioningResult::PATH_CONFIGURED, $status->status() );

		// The selected config imports the active declaration instead of defining it directly.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed the imported synthetic marker and definition.
		self::assertNotFalse( file_put_contents( $config_path, $automatic . substr( $manual, 6 ) ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed the selected synthetic importer.
		self::assertNotFalse( file_put_contents( $selected, "<?php\nrequire __DIR__ . '/www/vhosts/example/httpdocs/wp-config.php';\n" ) );
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN, $provisioner->status()->path_source() );
		self::assertSame( 'configured_path_unsafe', $provisioner->status()->code() );
		$GLOBALS['ran_booster_cli_selected_config'] = $config_path;
		$provisioner->included                      = array();
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, $provisioner->status()->path_source() );

		$provisioner->included = array( $config_path );
		foreach ( array( false, $this->root . '/absent.php', 'relative.php', $selected . '/..' ) as $unverifiable ) {
			$GLOBALS['ran_booster_cli_selected_config'] = $unverifiable;
			$status                                     = $provisioner->status();
			self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN, $status->path_source() );
			self::assertSame( 'configured_path_unsafe', $status->code() );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed an ambiguous marker in the exact selected file.
		self::assertNotFalse( file_put_contents( $selected, "$automatic$marker\n" ) );
		$GLOBALS['ran_booster_cli_selected_config'] = $selected;
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN, $provisioner->status()->path_source() );
		$provisioner->configured = null;
		$provisioner->included   = array();
		self::assertSame( 'wp_config_unavailable', $provisioner->provision()->code() );
		self::assertFalse( $provisioner->writer_called );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_wp_cli_without_a_locator_does_not_guess_the_config(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Model a CLI environment with no usable locator.
		define( 'WP_CLI', true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create an otherwise eligible private storage directory so unknown provenance must still fail closed.
		self::assertTrue( mkdir( dirname( $this->candidate ), 0700, true ) );
		$provisioner                        = $this->provisioner();
		$provisioner->configured            = $this->candidate;
		$provisioner->document_root_missing = true;
		$status                             = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN, $status->path_source() );
		self::assertSame( 'configured_path_unsafe', $status->code() );
	}

	public function test_manual_override_rejects_symlinked_components_and_unsafe_existing_target(): void {
		$actual = $this->root . '/manual-actual';
		$link   = $this->root . '/manual-link';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $actual, 0700 ) );
		self::assertTrue( symlink( $actual, $link ) );

		$provisioner             = $this->provisioner();
		$provisioner->configured = $link . '/ran-booster-store.json';
		self::assertSame( 'configured_path_unsafe', $provisioner->status()->code() );

		$provisioner->configured = $actual . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $provisioner->configured, '{}' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $provisioner->configured, 0644 ) );
		self::assertSame( 'storage_file_unusable', $provisioner->status()->code() );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $provisioner->configured, 0600 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $provisioner->configured . '.lock', '' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $provisioner->configured . '.lock', 0600 ) );
		self::assertSame( SecretsStorageProvisioningResult::PATH_CONFIGURED, $provisioner->status()->status() );
	}

	public function test_only_one_actually_included_core_configuration_candidate_is_accepted(): void {
		$provisioner           = $this->provisioner();
		$other                 = $this->root . '/other/wp-config.php';
		$provisioner->included = array( $this->config_path, $other );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( dirname( $other ), 0700 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $other, "<?php\n" ) );

		$result = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::MANUAL_REQUIRED, $result->status() );
		self::assertSame( 'wp_config_unavailable', $result->code() );
		self::assertFalse( $provisioner->probe_called );
	}

	public function test_parent_configuration_uses_the_core_fallback_rule(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
		self::assertTrue( unlink( $this->config_path ) );
		$parent_config = $this->root . '/wp-config.php';
		self::assertNotFalse(
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
			file_put_contents(
				$parent_config,
				"<?php\n\n/* That's all, stop editing! Happy publishing. */\n"
			)
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $parent_config, 0600 ) );
		$provisioner           = $this->provisioner();
		$provisioner->included = array( $parent_config );

		self::assertSame(
			SecretsStorageProvisioningResult::SETUP_AVAILABLE,
			$provisioner->status()->status()
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $this->root . '/wp-settings.php', "<?php\n" ) );
		self::assertSame( 'wp_config_unavailable', $provisioner->status()->code() );
	}

	public function test_unsupported_environment_stops_before_location_or_filesystem_work(): void {
		$provisioner            = $this->provisioner();
		$provisioner->multisite = true;

		$result = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::UNSUPPORTED, $result->status() );
		self::assertSame( 'multisite_unsupported', $result->code() );
		self::assertFalse( $provisioner->resolver_called );
		self::assertFalse( $provisioner->probe_called );
		self::assertFalse( $provisioner->writer_called );
	}

	public function test_probe_failure_returns_astable_code_without_calling_the_writer_or_leaking_the_path(): void {
		$provisioner              = $this->provisioner();
		$provisioner->probe_fails = true;

		$result = $provisioner->provision();

		self::assertSame( SecretsStorageProvisioningResult::MANUAL_REQUIRED, $result->status() );
		self::assertSame( 'filesystem_probe_failed', $result->code() );
		self::assertFalse( $provisioner->writer_called );
		self::assertStringNotContainsString( $this->root, $result->message() );
	}

	public function test_candidate_is_revalidated_after_probe_before_wp_config_mutation(): void {
		$provisioner                     = $this->provisioner();
		$provisioner->unsafe_after_probe = true;

		$result = $provisioner->provision();

		self::assertSame( SecretsStorageProvisioningResult::MANUAL_REQUIRED, $result->status() );
		self::assertSame( 'candidate_path_unsafe', $result->code() );
		self::assertTrue( $provisioner->probe_called );
		self::assertFalse( $provisioner->writer_called );
		self::assertStringNotContainsString( $this->root, $result->message() );
		self::assertStringNotContainsString(
			'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR',
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
			(string) file_get_contents( $this->config_path )
		);
	}

	#[DataProvider( 'wp_config_write_failure_cases' )]
	public function test_writer_failure_is_reduced_to_its_stable_code_and_translated_display_message(
		string $reason,
		string $source_message
	): void {
		$GLOBALS['ran_booster_secrets_test_translations']['ran-booster'][ $source_message ] = 'Translated writer failure: ' . $reason;
		$provisioner                         = $this->provisioner();
		$provisioner->writer_failure_code    = $reason;
		$provisioner->writer_failure_message = 'Raw writer canary: /private/leaked/wp-config.php';

		$result = $provisioner->provision();

		self::assertSame( SecretsStorageProvisioningResult::MANUAL_REQUIRED, $result->status() );
		self::assertSame( $reason, $result->code() );
		self::assertSame( 'Translated writer failure: ' . $reason, $result->message() );
		self::assertStringNotContainsString( 'Raw writer canary', $result->message() );
		self::assertStringNotContainsString( $this->root, $result->message() );
	}

	/** @return iterable<string, array{string, string}> */
	public static function wp_config_write_failure_cases(): iterable {
		$messages = array(
			'sidecar_path_unchanged'       => 'The encrypted secrets path is already configured.',
			'config_directory_invalid'     => 'The WordPress configuration directory is not safe and writable.',
			'sidecar_path_invalid'         => 'The encrypted secrets path is not safe for automatic configuration.',
			'config_path_invalid'          => 'The supplied WordPress configuration path is not an absolute safe POSIX file path.',
			'config_changed'               => 'The WordPress configuration changed before it could be edited.',
			'lock_permissions_failed'      => 'Could not secure the WordPress configuration edit lock.',
			'lock_failed'                  => 'Could not lock the WordPress configuration for editing.',
			'config_file_invalid'          => 'The WordPress configuration does not pass Booster\'s writable private regular-file checks.',
			'config_permissions_unsafe'    => 'The WordPress configuration is group- or world-writable.',
			'config_size_unsupported'      => 'The WordPress configuration has an unsupported size.',
			'config_owner_invalid'         => 'The WordPress configuration is not owned by the current process owner.',
			'config_read_failed'           => 'Could not read the complete WordPress configuration.',
			'marker_invalid'               => 'The WordPress configuration must contain one standard stop-editing marker.',
			'constant_exists'              => 'The encrypted secrets path constant is already defined.',
			'owned_definition_ambiguous'   => 'The automatic encrypted secrets definition is ambiguous.',
			'candidate_parse_failed'       => 'The edited WordPress configuration did not pass the expected definition check.',
			'temporary_permissions_failed' => 'Could not secure the temporary WordPress configuration.',
			'temporary_ownership_failed'   => 'Could not preserve WordPress configuration ownership.',
			'temporary_flush_failed'       => 'Could not flush the edited WordPress configuration.',
			'temporary_sync_failed'        => 'Could not synchronize the edited WordPress configuration.',
			'temporary_readback_failed'    => 'The edited WordPress configuration failed its read-back check.',
			'temporary_metadata_invalid'   => 'The edited WordPress configuration metadata could not be verified.',
			'replace_failed'               => 'Could not atomically replace the WordPress configuration.',
			'replacement_readback_failed'  => 'The installed WordPress configuration failed verification.',
			'filesystem_failure'           => 'The WordPress configuration could not be updated safely.',
			'config_parse_failed'          => 'The WordPress configuration does not parse as supported PHP.',
			'line_endings_unsupported'     => 'The WordPress configuration uses unsupported line endings.',
			'lock_invalid'                 => 'The WordPress configuration edit lock is not safe.',
			'temporary_write_failed'       => 'Could not write the complete edited WordPress configuration.',
			'temporary_file_invalid'       => 'The temporary WordPress configuration is not safe.',
			'lock_open_failed'             => 'Could not open the WordPress configuration edit lock.',
			'temporary_create_failed'      => 'Could not create a private temporary WordPress configuration.',
			'future_writer_failure'        => 'The WordPress configuration could not be updated safely.',
		);
		foreach ( $messages as $reason => $message ) {
			yield $reason => array( $reason, $message );
		}
	}

	public function test_unique_authenticated_provider_fit_sibling_can_be_adopted_by_opaque_revision(): void {
		$old = $this->recovery_store( 'abcdef0123456789' );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );
		$provisioner                        = $this->provisioner();
		$provisioner->configured            = $this->candidate;
		$provisioner->health_failure        = true;
		$provisioner->health_failure_reason = 'storage_file_missing';
		$status                             = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, $status->status() );
		$recovery = $provisioner->recovery_state( $status );
		self::assertIsArray( $recovery );
		self::assertSame( 'available', $recovery['state'] );
		self::assertSame( $old, $recovery['candidate_path'] );
		self::assertMatchesRegularExpression( '/\A[a-f0-9]{64}\z/D', (string) $recovery['token'] );

		$result = $provisioner->adopt_recovery( (string) $recovery['token'] );
		self::assertTrue( $result->requires_next_request_verification() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		$config = (string) file_get_contents( $this->config_path );
		self::assertStringContainsString( dirname( $old ), $config );
		self::assertStringNotContainsString( dirname( $this->candidate ), $config );
		self::assertSame( array( $old, $old ), $provisioner->authenticated_candidates );
	}

	public function test_lock_only_storage_is_treated_as_empty_path_configured_and_orphan_lock_reason_is_removed(): void {
		self::assertFalse( defined( \RAN\Secrets\SecretsStorageUnavailable::class . '::REASON_ORPHAN_LOCK' ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( dirname( $this->candidate ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed a lock-only store without ciphertext or database key.
		self::assertNotFalse( file_put_contents( $this->candidate . '.lock', '' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->candidate . '.lock', 0600 ) );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );

		$provisioner = new class( $this->temporary_boundary, SecretsFileTestFactory::create( $this->candidate ), $this->wordpress_root, $this->config_path, $this->candidate ) extends SecretsStorageProvisioner {

			public function __construct(
				string $temporary_boundary,
				SecretsFile $secrets,
				private readonly string $root,
				private readonly string $config_path,
				private readonly string $configured_path
			) {
				parent::__construct(
					new PrivateLocationCandidateResolver( $temporary_boundary ),
					new PosixFilesystemProbe(),
					new WpConfigSecretsPathWriter(),
					$secrets
				);
			}

			protected function wordpress_root(): string {
				return $this->root;
			}

			protected function content_directory(): string {
				return $this->root . '/wp-content';
			}

			protected function plugin_directory(): string {
				return $this->root . '/wp-content/plugins/ran-booster';
			}

			protected function document_root(): string {
				return $this->root;
			}

			protected function included_files(): array {
				return array( $this->config_path );
			}

			protected function configured_path(): string {
				return $this->configured_path;
			}

			protected function is_multisite_installation(): bool {
				return false;
			}

			protected function sodium_available(): bool {
				return true;
			}

			protected function supported_local_platform(): bool {
				return true;
			}
		};

		try {
			$status = $provisioner->status();
			self::assertSame( SecretsStorageProvisioningResult::PATH_CONFIGURED, $status->status() );
			self::assertSame( 'path_configured', $status->code() );
			self::assertSame( $this->candidate, $status->candidate_path() );
		} finally {
			InMemorySiteKeyStore::reset( $this->candidate );
		}
	}

	public function test_confirmed_recovery_removes_superseded_automatic_leaf_and_preserves_unrelated_files(): void {
		$old            = $this->recovery_store( 'abcdef0123456789' );
		$superseded_dir = dirname( $this->candidate );
		$temp_file      = $superseded_dir . '/.ran-booster-0123456789abcdef01234567';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the superseded automatic leaf directory for recovery cleanup proof.
		self::assertTrue( mkdir( $superseded_dir, 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed lock and crash temp files in the superseded automatic leaf.
		self::assertNotFalse( file_put_contents( $this->candidate . '.lock', '' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->candidate . '.lock', 0600 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed crash temp file in the superseded automatic leaf.
		self::assertNotFalse( file_put_contents( $temp_file, 'crashed-write' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $temp_file, 0600 ) );

		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );
		$provisioner                        = $this->provisioner();
		$provisioner->configured            = $this->candidate;
		$provisioner->health_failure        = true;
		$provisioner->health_failure_reason = 'storage_file_missing';
		$recovery                           = $provisioner->recovery_state( $provisioner->status() );
		self::assertIsArray( $recovery );
		self::assertSame( 'available', $recovery['state'] );

		// Refused retargeting must leave the superseded leaf intact.
		$provisioner->retarget_refused = true;
		$refused                       = $provisioner->adopt_recovery( (string) $recovery['token'] );
		self::assertSame( 'wp_config_verification_unavailable', $refused->code() );
		self::assertDirectoryExists( $superseded_dir );
		self::assertFileExists( $this->candidate . '.lock' );
		self::assertFileExists( $temp_file );

		// Confirmed retargeting removes the superseded automatic leaf, its lock, and its crash temp file.
		$provisioner->retarget_refused = false;
		$adopted                       = $provisioner->adopt_recovery( (string) $recovery['token'] );
		self::assertTrue( $adopted->requires_next_request_verification() );
		self::assertDirectoryDoesNotExist( $superseded_dir );
		self::assertFileExists( $old );
		self::assertFileExists( $old . '.lock' );
		self::assertDirectoryExists( dirname( dirname( $old ) ) );

		// Unrelated files inside a superseded automatic leaf are never deleted and keep the leaf directory in place.
		$second_superseded = dirname( dirname( $this->candidate ) ) . '/1122334455667788/ran-booster-store.json';
		$second_dir        = dirname( $second_superseded );
		$keep_file         = $second_dir . '/operator-keep.txt';
		$second_temp       = $second_dir . '/.ran-booster-fedcba9876543210fedcba98';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a second superseded leaf holding an unrelated operator file.
		self::assertTrue( mkdir( $second_dir, 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed unrelated operator file and crash temp file.
		self::assertNotFalse( file_put_contents( $keep_file, 'keep-me' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed crash temp file alongside unrelated operator file.
		self::assertNotFalse( file_put_contents( $second_temp, 'crashed-write' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set private 0600 permissions on simulated crash temp file.
		self::assertTrue( chmod( $second_temp, 0600 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Reset wp-config.php to point to the second superseded leaf.
		self::assertNotFalse( file_put_contents( $this->config_path, "<?php\n\ndefine( 'DB_NAME', 'example' );\n\n/* That's all, stop editing! Happy publishing. */\n" ) );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $second_superseded );

		$second_provisioner                        = $this->provisioner();
		$second_provisioner->configured            = $second_superseded;
		$second_provisioner->health_failure        = true;
		$second_provisioner->health_failure_reason = 'storage_file_missing';
		$second_recovery                           = $second_provisioner->recovery_state( $second_provisioner->status() );
		self::assertIsArray( $second_recovery );
		self::assertTrue( $second_provisioner->adopt_recovery( (string) $second_recovery['token'] )->requires_next_request_verification() );
		self::assertFileDoesNotExist( $second_temp );
		self::assertFileExists( $keep_file );
		self::assertDirectoryExists( $second_dir );
	}

	public function test_vacated_automatic_leaf_cleanup_locks_target_leaf_and_preserves_ciphertext_or_untrusted_locks(): void {
		$base    = dirname( dirname( $this->candidate ) );
		$adopted = $this->recovery_store( 'abcdef0123456789' );

		// 1. Target leaf LOCK_EX must be held before any temporary file or lock is unlinked.
		$locked_store = $base . '/2233445566778899/ran-booster-store.json';
		$locked_dir   = dirname( $locked_store );
		$locked_temp  = $locked_dir . '/.ran-booster-0123456789abcdef01234567';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create vacated leaf fixture for LOCK_EX verification.
		self::assertTrue( mkdir( $locked_dir, 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed vacated leaf lock file.
		self::assertNotFalse( file_put_contents( $locked_store . '.lock', '' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set required 0600 permissions on vacated leaf lock.
		self::assertTrue( chmod( $locked_store . '.lock', 0600 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed crash temporary file in vacated leaf.
		self::assertNotFalse( file_put_contents( $locked_temp, 'crashed' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set private 0600 permissions on simulated crash temp file.
		self::assertTrue( chmod( $locked_temp, 0600 ) );

		$lock_held_during_temp_unlink = false;
		\RAN\Secrets\EncryptedSecretsStore::cleanup_vacated_automatic_leaf(
			$locked_store,
			$adopted,
			$base,
			static function ( string $target ) use ( $locked_temp, $locked_store, &$lock_held_during_temp_unlink ): bool {
				if ( $target === $locked_temp ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Probe non-blocking flock on vacated leaf lock during sweep.
					$probe = fopen( $locked_store . '.lock', 'r+b' );
					if ( false !== $probe ) {
						$lock_held_during_temp_unlink = ! flock( $probe, LOCK_EX | LOCK_NB );
						if ( ! $lock_held_during_temp_unlink ) {
							flock( $probe, LOCK_UN );
						}
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close non-blocking flock probe handle.
						fclose( $probe );
					}
				}

				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Perform exact unlink for the test's instrumented remover closure.
				return unlink( $target );
			}
		);
		self::assertTrue( $lock_held_during_temp_unlink );
		self::assertDirectoryDoesNotExist( $locked_dir );

		// 2. A vacated leaf that still has ciphertext must keep both ciphertext and lock untouched.
		$live_store = $base . '/33445566778899aa/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create leaf containing live ciphertext.
		self::assertTrue( mkdir( dirname( $live_store ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed ciphertext that must never be deleted by vacated-leaf cleanup.
		self::assertNotFalse( file_put_contents( $live_store, 'ciphertext' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set 0600 permissions on live ciphertext.
		self::assertTrue( chmod( $live_store, 0600 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed matching lock file.
		self::assertNotFalse( file_put_contents( $live_store . '.lock', '' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set 0600 permissions on matching lock file.
		self::assertTrue( chmod( $live_store . '.lock', 0600 ) );

		\RAN\Secrets\EncryptedSecretsStore::cleanup_vacated_automatic_leaf( $live_store, $adopted, $base );
		self::assertFileExists( $live_store );
		self::assertFileExists( $live_store . '.lock' );

		// 3. An untrusted non-0600 existing lock must not be chmodded or deleted.
		$untrusted_store = $base . '/445566778899aabb/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create leaf containing an untrusted non-0600 lock file.
		self::assertTrue( mkdir( dirname( $untrusted_store ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed untrusted lock file.
		self::assertNotFalse( file_put_contents( $untrusted_store . '.lock', '' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set unsafe 0660 mode that cleanup must refuse.
		self::assertTrue( chmod( $untrusted_store . '.lock', 0660 ) );

		try {
			\RAN\Secrets\EncryptedSecretsStore::cleanup_vacated_automatic_leaf( $untrusted_store, $adopted, $base );
			self::fail( 'Untrusted non-0600 lock must fail closed.' );
		} catch ( \RAN\Secrets\SecretsStorageUnavailable $failure ) {
			self::assertSame( \RAN\Secrets\SecretsStorageUnavailable::REASON_LOCK_UNUSABLE, $failure->reason() );
		}
		self::assertFileExists( $untrusted_store . '.lock' );
		clearstatcache( true, $untrusted_store . '.lock' );
		self::assertSame( 0660, fileperms( $untrusted_store . '.lock' ) & 0777 );

		// 4. An absent superseded leaf returns cleanly with zero PHP warnings.
		\RAN\Secrets\EncryptedSecretsStore::cleanup_vacated_automatic_leaf(
			$base . '/5566778899aabbcc/ran-booster-store.json',
			$adopted,
			$base
		);

		// 5. A failed temporary-file unlink preserves both lock and vacated leaf directory for retry.
		$blocked_store = $base . '/66778899aabbccdd/ran-booster-store.json';
		$blocked_dir   = dirname( $blocked_store );
		$blocked_temp  = $blocked_dir . '/.ran-booster-fedcba9876543210fedcba98';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create vacated leaf fixture with a failing temp-file unlink.
		self::assertTrue( mkdir( $blocked_dir, 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed vacated leaf lock file.
		self::assertNotFalse( file_put_contents( $blocked_store . '.lock', '' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set required 0600 permissions on vacated leaf lock.
		self::assertTrue( chmod( $blocked_store . '.lock', 0600 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed verified crash temporary file.
		self::assertNotFalse( file_put_contents( $blocked_temp, 'crashed' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set private 0600 permissions on crash temp file.
		self::assertTrue( chmod( $blocked_temp, 0600 ) );

		\RAN\Secrets\EncryptedSecretsStore::cleanup_vacated_automatic_leaf(
			$blocked_store,
			$adopted,
			$base,
			static function ( string $target ) use ( $blocked_temp ): bool {
				if ( $target === $blocked_temp ) {
					return false;
				}

				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Perform exact unlink for non-blocked paths.
				return unlink( $target );
			}
		);
		self::assertFileExists( $blocked_temp );
		self::assertFileExists( $blocked_store . '.lock' );
		self::assertDirectoryExists( $blocked_dir );
	}

	public function test_recovery_retarget_refusal_requires_attention(): void {
		$old = $this->recovery_store( 'abcdef0123456789' );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );
		$provisioner                        = $this->provisioner();
		$provisioner->configured            = $this->candidate;
		$provisioner->health_failure        = true;
		$provisioner->health_failure_reason = 'storage_file_missing';
		$status                             = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, $status->status() );
		$recovery = $provisioner->recovery_state( $status );
		self::assertIsArray( $recovery );
		self::assertSame( 'available', $recovery['state'] );
		self::assertSame( $old, $recovery['candidate_path'] );
		self::assertMatchesRegularExpression( '/\A[a-f0-9]{64}\z/D', (string) $recovery['token'] );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Compare exact owned fixture bytes after the rejected recovery write.
		$config                        = file_get_contents( $this->config_path );
		$provisioner->retarget_refused = true;
		$result                        = $provisioner->adopt_recovery( (string) $recovery['token'] );
		self::assertSame( SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, $result->status() );
		self::assertSame( 'wp_config_verification_unavailable', $result->code() );
		self::assertFalse( $result->requires_next_request_verification() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify rejected recovery left the owned configuration fixture unchanged.
		self::assertSame( $config, file_get_contents( $this->config_path ) );
		self::assertSame( array( $old, $old ), $provisioner->authenticated_candidates );
	}

	public function test_recovery_writer_failure_uses_the_same_translated_display_boundary(): void {
		$old = $this->recovery_store( 'abcdef0123456789' );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );
		$GLOBALS['ran_booster_secrets_test_translations']['ran-booster']['The WordPress configuration changed before it could be edited.'] = 'Configuration changed translation.';
		$provisioner                         = $this->provisioner();
		$provisioner->configured             = $this->candidate;
		$provisioner->health_failure         = true;
		$provisioner->health_failure_reason  = 'storage_file_missing';
		$provisioner->writer_failure_code    = 'config_changed';
		$provisioner->writer_failure_message = 'Raw recovery writer canary: /private/leaked/wp-config.php';
		$status                              = $provisioner->status();
		$recovery                            = $provisioner->recovery_state( $status );
		self::assertIsArray( $recovery );

		$result = $provisioner->adopt_recovery( (string) $recovery['token'] );

		self::assertSame( 'config_changed', $result->code() );
		self::assertSame( 'Configuration changed translation.', $result->message() );
		self::assertStringNotContainsString( 'Raw recovery writer canary', $result->message() );
		self::assertSame( $this->candidate, $result->candidate_path() );
		self::assertSame( array( $old, $old ), $provisioner->authenticated_candidates );
	}

	public function test_existing_managed_lock_does_not_hide_an_authenticated_sibling(): void {
		$old = $this->recovery_store( 'abcdef0123456789' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( dirname( $this->candidate ), 0700 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $this->candidate . '.lock', '' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->candidate . '.lock', 0600 ) );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );
		$provisioner                        = $this->provisioner();
		$provisioner->configured            = $this->candidate;
		$provisioner->health_failure        = true;
		$provisioner->health_failure_reason = 'storage_file_missing';

		$recovery = $provisioner->recovery_state( $provisioner->status() );

		self::assertIsArray( $recovery );
		self::assertSame( 'available', $recovery['state'] );
		self::assertSame( $old, $recovery['candidate_path'] );
	}

	public function test_explicit_reset_is_offered_only_for_the_orphaned_key_state_and_requires_typed_confirmation(): void {
		$GLOBALS['ran_booster_secrets_test_translations']['ran-booster'] = array(
			'Booster found a database encryption key, but no matching encrypted file was found at the configured path. Restore the matching file if possible, or explicitly reset storage to delete the database encryption key; any matching encrypted file elsewhere will become permanently unreadable.' => 'Clé de stockage orpheline.',
			'Incomplete credential storage was reset. Booster will initialize fresh encrypted storage when you next save or import a credential.' => 'Stockage réinitialisé.',
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( dirname( $this->candidate ), 0700, true ) );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );
		$provisioner                           = $this->provisioner();
		$provisioner->configured               = $this->candidate;
		$provisioner->health_failure           = true;
		$provisioner->health_failure_reason    = 'storage_file_missing';
		$provisioner->orphaned_reset_available = true;
		$status                                = $provisioner->status();

		$offer = $provisioner->recovery_state( $status );
		self::assertIsArray( $offer );
		self::assertSame( 'reset_available', $offer['state'] );
		self::assertSame( 'Clé de stockage orpheline.', $offer['message'] );
		self::assertSame( SecretsStorageProvisioner::RESET_CONFIRMATION, $offer['confirmation'] );

		$invalid = $provisioner->reset_orphaned_storage( 'reset storage' );
		self::assertSame( 'storage_reset_request_invalid', $invalid->code() );
		self::assertSame( array(), $provisioner->reset_candidates );

		$reset = $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION );
		self::assertSame( SecretsStorageProvisioningResult::PATH_CONFIGURED, $reset->status() );
		self::assertSame( 'storage_reset', $reset->code() );
		self::assertSame( 'Stockage réinitialisé.', $reset->message() );
		self::assertSame( array( $this->candidate ), $provisioner->reset_candidates );

		$replay = $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION );
		self::assertSame( 'storage_reset_state_changed', $replay->code() );
		self::assertSame( array( $this->candidate ), $provisioner->reset_candidates );
	}

	public function test_explicit_reset_also_handles_secure_orphaned_ciphertext_without_its_database_key(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( dirname( $this->candidate ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $this->candidate, 'encrypted-canary' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->candidate, 0600 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $this->candidate . '.lock', '' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->candidate . '.lock', 0600 ) );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );
		$provisioner                                      = $this->provisioner();
		$provisioner->configured                          = $this->candidate;
		$provisioner->health_failure                      = true;
		$provisioner->health_failure_reason               = 'storage_key_missing';
		$provisioner->orphaned_ciphertext_reset_available = true;

		$offer = $provisioner->recovery_state( $provisioner->status() );
		self::assertIsArray( $offer );
		self::assertSame( 'reset_available', $offer['state'] );
		self::assertStringContainsString( 'without its matching database key', $offer['message'] );

		$reset = $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION );
		self::assertSame( 'storage_reset', $reset->code() );
		self::assertSame( array( $this->candidate ), $provisioner->reset_ciphertext_candidates );
		self::assertSame( array(), $provisioner->reset_candidates );

		$replay = $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION );
		self::assertSame( 'storage_reset_state_changed', $replay->code() );
	}

	public function test_missing_database_key_cannot_reset_while_prior_storage_material_needs_review(): void {
		$this->recovery_store( 'abcdef0123456789' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( dirname( $this->candidate ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $this->candidate, 'encrypted-canary' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->candidate, 0600 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $this->candidate . '.lock', '' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->candidate . '.lock', 0600 ) );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );
		$provisioner                                      = $this->provisioner();
		$provisioner->configured                          = $this->candidate;
		$provisioner->health_failure                      = true;
		$provisioner->health_failure_reason               = 'storage_key_missing';
		$provisioner->orphaned_ciphertext_reset_available = true;

		$offer = $provisioner->recovery_state( $provisioner->status() );

		self::assertIsArray( $offer );
		self::assertSame( 'blocked', $offer['state'] );
		self::assertNull( $offer['confirmation'] );
		self::assertStringContainsString( 'no database key is available to authenticate it', $offer['message'] );
		self::assertSame(
			'storage_reset_state_changed',
			$provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code()
		);
		self::assertSame( array(), $provisioner->reset_ciphertext_candidates );
	}

	public function test_authenticated_sibling_recovery_takes_priority_over_reset(): void {
		$this->recovery_store( 'abcdef0123456789' );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );
		$provisioner                           = $this->provisioner();
		$provisioner->configured               = $this->candidate;
		$provisioner->health_failure           = true;
		$provisioner->health_failure_reason    = 'storage_file_missing';
		$provisioner->orphaned_reset_available = true;

		$offer = $provisioner->recovery_state( $provisioner->status() );

		self::assertIsArray( $offer );
		self::assertSame( 'available', $offer['state'] );
		$result = $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION );
		self::assertSame( 'storage_reset_state_changed', $result->code() );
		self::assertSame( array(), $provisioner->reset_candidates );
	}

	public function test_authenticated_unsafe_sibling_is_reported_but_cannot_be_adopted(): void {
		$this->recovery_store( 'abcdef0123456789' );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );
		$provisioner               = $this->provisioner();
		$provisioner->configured   = $this->candidate;
		$provisioner->force_unsafe = true;

		$recovery = $provisioner->recovery_state( $provisioner->status() );

		self::assertIsArray( $recovery );
		self::assertSame( 'blocked', $recovery['state'] );
		self::assertNull( $recovery['candidate_path'] );
		self::assertNull( $recovery['token'] );
		self::assertStringContainsString( 'does not pass', $recovery['message'] );
	}

	public function test_ambiguous_or_unauthenticated_sibling_does_not_produce_an_adoption_token(): void {
		$this->recovery_store( 'abcdef0123456789' );
		$this->recovery_store( 'fedcba9876543210' );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );
		$provisioner             = $this->provisioner();
		$provisioner->configured = $this->candidate;

		$ambiguous = $provisioner->recovery_state( $provisioner->status() );
		self::assertIsArray( $ambiguous );
		self::assertSame( 'ambiguous', $ambiguous['state'] );
		self::assertNull( $ambiguous['token'] );

		$provisioner->recovery_authentication_fails = true;
		$blocked                                    = $provisioner->recovery_state( $provisioner->status() );
		self::assertIsArray( $blocked );
		self::assertSame( 'blocked', $blocked['state'] );
		self::assertStringContainsString( 'could not inspect completely', $blocked['message'] );
	}

	public function test_malformed_or_over_limit_sibling_scan_blocks_reset(): void {
		$malformed = $this->recovery_store( 'abcdef0123456789' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
		self::assertTrue( unlink( $malformed . '.lock' ) );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );
		$provisioner                           = $this->provisioner();
		$provisioner->configured               = $this->candidate;
		$provisioner->health_failure           = true;
		$provisioner->health_failure_reason    = 'storage_file_missing';
		$provisioner->orphaned_reset_available = true;

		$blocked = $provisioner->recovery_state( $provisioner->status() );
		self::assertIsArray( $blocked );
		self::assertSame( 'blocked', $blocked['state'] );
		self::assertNull( $blocked['confirmation'] );
		self::assertSame(
			'storage_reset_state_changed',
			$provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code()
		);
		self::assertSame( array(), $provisioner->reset_candidates );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
		self::assertTrue( unlink( $malformed ) );
		for ( $index = 0; $index <= 64; ++$index ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
			self::assertTrue( mkdir( dirname( dirname( $this->candidate ) ) . '/' . sprintf( '%016x', $index ), 0700 ) );
		}
		$overflow = $provisioner->recovery_state( $provisioner->status() );
		self::assertIsArray( $overflow );
		self::assertSame( 'blocked', $overflow['state'] );
		self::assertNull( $overflow['confirmation'] );
	}

	public function test_a_visible_but_uninspectable_sibling_blocks_reset_until_absence_is_proved(): void {
		$sibling = dirname( dirname( $this->candidate ) ) . '/abcdef0123456789';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only this test's empty disposable sibling.
		self::assertTrue( mkdir( $sibling, 0700, true ) );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );
		$provisioner                           = $this->provisioner();
		$provisioner->configured               = $this->candidate;
		$provisioner->health_failure           = true;
		$provisioner->health_failure_reason    = 'storage_file_missing';
		$provisioner->orphaned_reset_available = true;

		try {
			foreach ( array( 0600, 0300 ) as $mode ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Model a visible sibling that PHP cannot traverse or enumerate.
				self::assertTrue( chmod( $sibling, $mode ) );
				self::assertDirectoryExists( $sibling );
				$offer = $provisioner->recovery_state( $provisioner->status() );
				self::assertIsArray( $offer );
				self::assertSame( 'blocked', $offer['state'] );
				self::assertNull( $offer['confirmation'] );
				self::assertSame(
					'storage_reset_state_changed',
					$provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code()
				);
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore enumeration for the fresh request and fixture cleanup.
			self::assertTrue( chmod( $sibling, 0700 ) );
		}

		self::assertSame( array(), $provisioner->reset_candidates );
		$offer = $provisioner->recovery_state( $provisioner->status() );
		self::assertIsArray( $offer );
		self::assertSame( 'reset_available', $offer['state'] );
		self::assertSame( SecretsStorageProvisioner::RESET_CONFIRMATION, $offer['confirmation'] );
	}

	public function test_authenticated_provider_unfit_sibling_is_visible_but_not_adoptable(): void {
		$this->recovery_store( 'abcdef0123456789' );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );
		$provisioner                           = $this->provisioner();
		$provisioner->configured               = $this->candidate;
		$provisioner->recovery_credentials_fit = false;

		$recovery = $provisioner->recovery_state( $provisioner->status() );

		self::assertIsArray( $recovery );
		self::assertSame( 'blocked', $recovery['state'] );
		self::assertNull( $recovery['token'] );
		self::assertStringContainsString( 'do not pass their current Git provider policy', $recovery['message'] );
	}

	public function test_sibling_recovery_supports_128_bit_directories_and_ignores_deny_stubs(): void {
		$current_128 = dirname( dirname( $this->candidate ) ) . '/' . str_repeat( '1', 32 ) . '/ran-booster-store.json';
		$sibling_128 = $this->recovery_store( str_repeat( '2', 32 ) );
		$base_dir    = dirname( dirname( $current_128 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the active 128-bit storage directory without ciphertext.
		self::assertTrue( mkdir( dirname( $current_128 ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Place deny stubs inside .ran-booster/ to prove recovery skips them cleanly.
		self::assertNotFalse( file_put_contents( $base_dir . '/.htaccess', "Require all denied\n" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Place deny stubs inside .ran-booster/ to prove recovery skips them cleanly.
		self::assertNotFalse( file_put_contents( $base_dir . '/index.php', "<?php\n// Silence is golden.\n" ) );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $current_128 );

		$provisioner                        = $this->provisioner();
		$provisioner->configured            = $current_128;
		$provisioner->health_failure        = true;
		$provisioner->health_failure_reason = 'storage_file_missing';

		$recovery = $provisioner->recovery_state( $provisioner->status() );

		self::assertIsArray( $recovery );
		self::assertSame( 'available', $recovery['state'] );
		self::assertSame( $sibling_128, $recovery['candidate_path'] );
	}

	public function test_non_writable_wp_config_returns_manual_required_with_checked_path_for_setup_and_adoption(): void {
		$provisioner = $this->provisioner();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Model a read-only wp-config.php on a managed host.
		self::assertTrue( chmod( $this->config_path, 0444 ) );
		try {
			$setup = $provisioner->status();
			self::assertSame( SecretsStorageProvisioningResult::MANUAL_REQUIRED, $setup->status() );
			self::assertSame( 'wp_config_not_writable', $setup->code() );
			self::assertSame( $this->candidate, $setup->candidate_path() );
			self::assertFalse( $setup->can_provision_automatically() );
			self::assertFalse( $provisioner->probe_called );
			self::assertFalse( $provisioner->writer_called );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore writable fixture permissions for the adoption subcase.
			self::assertTrue( chmod( $this->config_path, 0600 ) );
		}

		$old = $this->recovery_store( 'abcdef0123456789' );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Model a read-only wp-config.php during recovery adoption.
		self::assertTrue( chmod( $this->config_path, 0444 ) );
		try {
			$adoption                        = $this->provisioner();
			$adoption->configured            = $this->candidate;
			$adoption->health_failure        = true;
			$adoption->health_failure_reason = 'storage_file_missing';
			$recovery                        = $adoption->recovery_state( $adoption->status() );

			self::assertIsArray( $recovery );
			self::assertSame( 'manual_required', $recovery['state'] );
			self::assertSame( $old, $recovery['candidate_path'] );
			self::assertNull( $recovery['token'] );
			self::assertStringContainsString( 'not writable', $recovery['message'] );

			// Unsafe or unfit recovery candidates remain blocked with a null path even when wp-config.php is read-only.
			$unsafe               = $this->provisioner();
			$unsafe->configured   = $this->candidate;
			$unsafe->force_unsafe = true;
			$unsafe_recovery      = $unsafe->recovery_state( $unsafe->status() );
			self::assertIsArray( $unsafe_recovery );
			self::assertSame( 'blocked', $unsafe_recovery['state'] );
			self::assertNull( $unsafe_recovery['candidate_path'] );

			$unfit                           = $this->provisioner();
			$unfit->configured               = $this->candidate;
			$unfit->recovery_credentials_fit = false;
			$unfit_recovery                  = $unfit->recovery_state( $unfit->status() );
			self::assertIsArray( $unfit_recovery );
			self::assertSame( 'blocked', $unfit_recovery['state'] );
			self::assertNull( $unfit_recovery['candidate_path'] );

			// When wp-config.php cannot be identified at all, the message reflects that instead of claiming it is not writable.
			$unidentified                        = $this->provisioner();
			$unidentified->included              = array();
			$unidentified->configured            = $this->candidate;
			$unidentified->health_failure        = true;
			$unidentified->health_failure_reason = 'storage_file_missing';
			$unidentified_recovery               = $unidentified->recovery_state( $unidentified->status() );
			self::assertIsArray( $unidentified_recovery );
			self::assertSame( 'manual_required', $unidentified_recovery['state'] );
			self::assertSame( $old, $unidentified_recovery['candidate_path'] );
			self::assertStringContainsString( 'could not safely identify the wp-config.php', $unidentified_recovery['message'] );
			self::assertStringNotContainsString( 'not writable', $unidentified_recovery['message'] );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore fixture permissions before tearDown.
			self::assertTrue( chmod( $this->config_path, 0600 ) );
		}
	}

	public function test_custom_or_unverified_paths_refuse_reset_on_missing_file_or_missing_key_and_preserve_existing_state(): void {
		$manual_dir  = $this->root . '/manual-moved-secrets';
		$manual_file = $manual_dir . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a custom operator-configured storage directory.
		self::assertTrue( mkdir( $manual_dir, 0700, true ) );
		$this->write_manual_config( $manual_dir );

		// 1. Operator-set manual path with existing key and no file at configured path (moved or mistyped).
		$provisioner                           = $this->provisioner();
		$provisioner->configured               = $manual_file;
		$provisioner->health_failure           = true;
		$provisioner->health_failure_reason    = 'storage_file_missing';
		$provisioner->orphaned_reset_available = true;
		$status                                = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL, $status->path_source() );
		self::assertStringContainsString( 'no ran-booster-store.json file was found at the configured path', $status->message() );
		self::assertStringNotContainsString( 'empty credential store', $status->message() );

		$offer = $provisioner->recovery_state( $status );
		self::assertIsArray( $offer );
		self::assertSame( 'blocked', $offer['state'] );
		self::assertNull( $offer['confirmation'] );
		self::assertStringContainsString( 'no encrypted file was found at this configured path', $offer['message'] );
		self::assertStringContainsString( 'moved or mistyped', $offer['message'] );

		$refused = $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION );
		self::assertSame( SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, $refused->status() );
		self::assertSame( 'storage_reset_refused', $refused->code() );
		self::assertSame( array(), $provisioner->reset_candidates );

		// 2. Manual path that happens to match .ran-booster/<leaf> shape still refuses reset because provenance is manual.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a manually configured .ran-booster leaf directory.
		self::assertTrue( mkdir( dirname( $this->candidate ), 0700, true ) );
		$this->write_manual_config( dirname( $this->candidate ) );
		$manual_leaf                           = $this->provisioner();
		$manual_leaf->configured               = $this->candidate;
		$manual_leaf->health_failure           = true;
		$manual_leaf->health_failure_reason    = 'storage_file_missing';
		$manual_leaf->orphaned_reset_available = true;
		$manual_leaf_status                    = $manual_leaf->status();
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL, $manual_leaf_status->path_source() );
		$manual_leaf_offer = $manual_leaf->recovery_state( $manual_leaf_status );
		self::assertIsArray( $manual_leaf_offer );
		self::assertSame( 'blocked', $manual_leaf_offer['state'] );
		self::assertNull( $manual_leaf_offer['confirmation'] );
		self::assertSame( 'storage_reset_refused', $manual_leaf->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code() );
		self::assertSame( array(), $manual_leaf->reset_candidates );

		// 3. Unknown path provenance (e.g. unreadable or external wp-config) also refuses reset.
		$unknown                           = $this->provisioner();
		$unknown->included                 = array();
		$unknown->configured               = $manual_file;
		$unknown->health_failure           = true;
		$unknown->health_failure_reason    = 'storage_file_missing';
		$unknown->orphaned_reset_available = true;
		$unknown_status                    = $unknown->status();
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN, $unknown_status->path_source() );
		$unknown_offer = $unknown->recovery_state( $unknown_status );
		self::assertIsArray( $unknown_offer );
		self::assertSame( 'blocked', $unknown_offer['state'] );
		self::assertNull( $unknown_offer['confirmation'] );
		self::assertSame( 'storage_reset_refused', $unknown->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code() );
		self::assertSame( array(), $unknown->reset_candidates );

		// 4. Custom path with existing ciphertext and missing database key also refuses destructive reset.
		$this->write_manual_config( $manual_dir );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed synthetic ciphertext at custom path.
		self::assertNotFalse( file_put_contents( $manual_file, 'encrypted-canary' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set required 0600 permissions.
		self::assertTrue( chmod( $manual_file, 0600 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed matching lock file at custom path.
		self::assertNotFalse( file_put_contents( $manual_file . '.lock', '' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set required 0600 permissions.
		self::assertTrue( chmod( $manual_file . '.lock', 0600 ) );

		$manual_ciphertext                                      = $this->provisioner();
		$manual_ciphertext->configured                          = $manual_file;
		$manual_ciphertext->health_failure                      = true;
		$manual_ciphertext->health_failure_reason               = 'storage_key_missing';
		$manual_ciphertext->orphaned_ciphertext_reset_available = true;
		$ciphertext_offer                                       = $manual_ciphertext->recovery_state( $manual_ciphertext->status() );
		self::assertIsArray( $ciphertext_offer );
		self::assertSame( 'blocked', $ciphertext_offer['state'] );
		self::assertNull( $ciphertext_offer['confirmation'] );
		self::assertSame( 'storage_reset_refused', $manual_ciphertext->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code() );
		self::assertSame( array(), $manual_ciphertext->reset_ciphertext_candidates );
	}

	public function test_unreadable_database_key_preserves_state_without_offering_or_executing_reset(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create automatic storage directory without ciphertext.
		self::assertTrue( mkdir( dirname( $this->candidate ), 0700, true ) );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $this->candidate );

		$provisioner                           = $this->provisioner();
		$provisioner->configured               = $this->candidate;
		$provisioner->health_failure           = true;
		$provisioner->health_failure_reason    = 'storage_key_unavailable';
		$provisioner->orphaned_reset_available = true;
		$status                                = $provisioner->status();

		self::assertSame( SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, $status->status() );
		self::assertSame( 'storage_key_unavailable', $status->code() );
		self::assertNull( $provisioner->recovery_state( $status ) );

		$refused = $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION );
		self::assertSame( 'storage_reset_state_changed', $refused->code() );
		self::assertSame( array(), $provisioner->reset_candidates );
		self::assertSame( array(), $provisioner->reset_ciphertext_candidates );
	}

	public function test_retained_or_edited_booster_marker_and_shadowing_define_refuse_reset(): void {
		// 1. Retained Booster marker with operator-edited path outside the site's automatic base (still matching .ran-booster/<leaf>).
		$moved_dir  = $this->root . '/moved/.ran-booster/0123456789abcdef';
		$moved_file = $moved_dir . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create a moved directory that mimics the automatic leaf naming.
		self::assertTrue( mkdir( $moved_dir, 0700, true ) );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $moved_file );

		$moved                           = $this->provisioner();
		$moved->configured               = $moved_file;
		$moved->health_failure           = true;
		$moved->health_failure_reason    = 'storage_file_missing';
		$moved->orphaned_reset_available = true;
		$moved_status                    = $moved->status();
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, $moved_status->path_source() );

		$moved_offer = $moved->recovery_state( $moved_status );
		self::assertIsArray( $moved_offer );
		self::assertSame( 'blocked', $moved_offer['state'] );
		self::assertNull( $moved_offer['confirmation'] );
		self::assertSame( 'storage_reset_refused', $moved->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code() );
		self::assertSame( array(), $moved->reset_candidates );

		// 2. Reformatted/edited Booster comment block pointing to the automatic path still refuses reset.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create automatic leaf directory.
		self::assertTrue( mkdir( dirname( $this->candidate ), 0700, true ) );
		$edited_config = "<?php\n/* RAN Booster encrypted secrets storage. */\n"
			. sprintf( "define( \"RAN_BOOSTER_ENCRYPTED_SECRETS_DIR\", '%s' );\n", addcslashes( dirname( $this->candidate ), "\\'" ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed an operator-edited definition inside a retained Booster comment block.
		self::assertNotFalse( file_put_contents( $this->config_path, $edited_config ) );

		$edited                           = $this->provisioner();
		$edited->configured               = $this->candidate;
		$edited->health_failure           = true;
		$edited->health_failure_reason    = 'storage_file_missing';
		$edited->orphaned_reset_available = true;
		$edited_offer                     = $edited->recovery_state( $edited->status() );
		self::assertIsArray( $edited_offer );
		self::assertSame( 'blocked', $edited_offer['state'] );
		self::assertNull( $edited_offer['confirmation'] );
		self::assertSame( 'storage_reset_refused', $edited->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code() );
		self::assertSame( array(), $edited->reset_candidates );

		// 3. Unmodified Booster block accompanied by a second shadowing define refuses reset.
		$shadowed_config = "<?php\ndefine( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/custom/shadow' );\n"
			. "/* RAN Booster encrypted secrets storage. */\n"
			. sprintf( "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '%s' );\n\n", addcslashes( dirname( $this->candidate ), "\\'" ) )
			. "/* That's all, stop editing! Happy publishing. */\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Seed a shadowing constant alongside Booster's block.
		self::assertNotFalse( file_put_contents( $this->config_path, $shadowed_config ) );

		$shadowed                           = $this->provisioner();
		$shadowed->configured               = $this->candidate;
		$shadowed->health_failure           = true;
		$shadowed->health_failure_reason    = 'storage_file_missing';
		$shadowed->orphaned_reset_available = true;
		$shadowed_offer                     = $shadowed->recovery_state( $shadowed->status() );
		self::assertIsArray( $shadowed_offer );
		self::assertSame( 'blocked', $shadowed_offer['state'] );
		self::assertNull( $shadowed_offer['confirmation'] );
		self::assertSame( 'storage_reset_refused', $shadowed->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code() );
		self::assertSame( array(), $shadowed->reset_candidates );

		// 4. Real PrivateLocationCandidateResolver::automatic_storage_base() admits the site's deterministic base and refuses a moved base.
		$site_auto_leaf = $this->root . '/.ran-booster/0123456789abcdef';
		$site_auto_file = $site_auto_leaf . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create deterministic site automatic leaf directory.
		self::assertTrue( mkdir( $site_auto_leaf, 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Restore clean wp-config before writing owned definition.
		self::assertNotFalse( file_put_contents( $this->config_path, "<?php\n/* That's all, stop editing! Happy publishing. */\n" ) );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $site_auto_file );

		$real_base                           = $this->provisioner();
		$real_base->use_real_automatic_base  = true;
		$real_base->configured               = $site_auto_file;
		$real_base->health_failure           = true;
		$real_base->health_failure_reason    = 'storage_file_missing';
		$real_base->orphaned_reset_available = true;
		$real_offer                          = $real_base->recovery_state( $real_base->status() );
		self::assertIsArray( $real_offer );
		self::assertSame( 'reset_available', $real_offer['state'] );
		self::assertSame( SecretsStorageProvisioner::RESET_CONFIRMATION, $real_offer['confirmation'] );

		// Moving that exact Booster block to a different parent base still fails the real deterministic base check.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Restore clean wp-config before writing moved path.
		self::assertNotFalse( file_put_contents( $this->config_path, "<?php\n/* That's all, stop editing! Happy publishing. */\n" ) );
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $moved_file );
		$real_moved                           = $this->provisioner();
		$real_moved->use_real_automatic_base  = true;
		$real_moved->configured               = $moved_file;
		$real_moved->health_failure           = true;
		$real_moved->health_failure_reason    = 'storage_file_missing';
		$real_moved->orphaned_reset_available = true;
		$real_moved_offer                     = $real_moved->recovery_state( $real_moved->status() );
		self::assertIsArray( $real_moved_offer );
		self::assertSame( 'blocked', $real_moved_offer['state'] );
		self::assertNull( $real_moved_offer['confirmation'] );
		self::assertSame( 'storage_reset_refused', $real_moved->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code() );
	}

	private function managed_diagnostic_message_for_code( string $code ): string {
		return array(
			'storage_key_missing'           => 'ran-booster-store.json and ran-booster-store.json.lock exist, but the matching database encryption key is missing. Restore the file and database key from the same backup; Booster will not delete unauthenticated ciphertext automatically.',
			'storage_file_missing'          => 'The database encryption key exists, but no ran-booster-store.json file was found at the configured path. Verify the configured path or restore the matching encrypted file from the same backup before using or uninstalling Booster.',
			'storage_lock_missing'          => 'Managed secrets material exists, but ran-booster-store.json.lock is missing. Restore the matching storage set from one backup.',
			'unexpected_reason'             => 'Booster could not safely use the encrypted secrets store.',
			'storage_authentication_failed' => 'The secrets file could not be authenticated with this site\'s database key. Restore both from the same backup.',
			'storage_document_invalid'      => 'The secrets file authenticated but its encrypted document is invalid.',
			'storage_key_unavailable'       => 'Booster could not read the database-held encryption key. Restore the database and encrypted files from the same backup.',
			'storage_file_unusable'         => 'The secrets file could not be read safely. Verify its ownership, mode 0600 and that it is a non-empty Booster-managed file.',
			'storage_lock_unusable'         => 'The secrets lock file could not be used safely. Verify its ownership and mode 0600.',
			'storage_unavailable'           => 'Booster could not classify the storage failure. Verify PHP owns the directories, ran-booster-store.json and ran-booster-store.json.lock; directories require mode 0700 and both files require mode 0600.',
		)[ $code ];
	}

	private function write_manual_config( string $directory ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write an explicit definition into the selected synthetic config.
		self::assertNotFalse( file_put_contents( $this->config_path, "<?php\ndefine( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', " . sprintf( "'%s'", addcslashes( $directory, "\\'" ) ) . " );\n" ) );
	}

	private function provisioner(): TestSecretsStorageProvisioner {
		$provisioner                 = new TestSecretsStorageProvisioner( $this->temporary_boundary );
		$provisioner->root           = $this->wordpress_root;
		$provisioner->candidate      = $this->candidate;
		$provisioner->included       = array( $this->config_path );
		$provisioner->configured     = null;
		$provisioner->sodium         = true;
		$provisioner->multisite      = false;
		$provisioner->local_platform = true;

		return $provisioner;
	}

	private function recovery_store( string $fingerprint ): string {
		$path = dirname( dirname( $this->candidate ) ) . '/' . $fingerprint . '/ran-booster-store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( dirname( $path ), 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $path, '{}' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $path, 0600 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $path . '.lock', '' ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $path . '.lock', 0600 ) );

		return $path;
	}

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
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep this private fixture beside the only test/provider double that consumes it.
final class TestSecretsStorageProvisioner extends SecretsStorageProvisioner {

	public string $root      = '';
	public string $candidate = '';
	/** @var list<string> */
	public array $included                           = array();
	public string|false|null $configured             = null;
	public bool $sodium                              = true;
	public bool $multisite                           = false;
	public bool $local_platform                      = true;
	public bool $resolver_called                     = false;
	public bool $resolver_fails                      = false;
	public bool $resolver_throws                     = false;
	public bool $probe_called                        = false;
	public bool $writer_called                       = false;
	public bool $probe_fails                         = false;
	public ?string $writer_failure_code              = null;
	public string $writer_failure_message            = 'Raw writer failure.';
	public bool $healthy                             = false;
	public ?string $database_key_state               = null;
	public bool $health_failure                      = false;
	public string $health_failure_message            = 'Fixture storage failure.';
	public string $health_failure_reason             = \RAN\Secrets\SecretsStorageUnavailable::REASON_GENERIC;
	public bool $read_runtime_configuration          = false;
	public bool $document_root_missing               = false;
	public ?string $document_root_override           = null;
	public ?string $plugins_dir_override             = null;
	public bool $use_real_plugins_directory          = false;
	public bool $force_unsafe                        = false;
	public bool $unsafe_after_probe                  = false;
	public bool $recovery_authentication_fails       = false;
	public bool $recovery_credentials_fit            = true;
	public bool $orphaned_reset_available            = false;
	public bool $orphaned_ciphertext_reset_available = false;
	public bool $use_real_automatic_base             = false;
	/** @var list<string> */
	public array $authenticated_candidates = array();
	/** @var list<string> */
	public array $reset_candidates = array();
	/** @var list<string> */
	public array $reset_ciphertext_candidates = array();
	/** @var list<array{directory:string,code:string,reason:string,component:string|null}> */
	public array $discarded_candidates = array();

	public function __construct(
		string $temporary_boundary,
		?SecretsFile $secrets = null,
		?\RAN\Secrets\SiteKeyStore $key_store = null
	) {
		parent::__construct(
			new PrivateLocationCandidateResolver( $temporary_boundary ),
			new PosixFilesystemProbe(),
			new WpConfigSecretsPathWriter(),
			$secrets,
			$key_store
		);
	}

	protected function expected_automatic_storage_base(): ?string {
		return $this->use_real_automatic_base
			? parent::expected_automatic_storage_base()
			: dirname( dirname( $this->candidate ) );
	}

	protected function resolve_candidate( ?array &$discarded = null ): ?string {
		$this->resolver_called = true;
		$discarded             = $this->discarded_candidates;
		if ( $this->resolver_throws ) {
			throw new \RuntimeException( 'Fixture resolver failure.' );
		}

		return $this->resolver_fails ? null : $this->candidate;
	}

	/** @param array{dev:int,ino:int}|null $owned_leaf */
	protected function probe_candidate( string $candidate, ?array &$owned_leaf ): bool {
		$this->probe_called = true;

		return ! $this->probe_fails && parent::probe_candidate( $candidate, $owned_leaf );
	}

	#[\Override]
	protected function validate_configured_candidate(
		string $candidate,
		bool $operator_configured = false,
		bool $verified_automatic = false
	): bool {
		return ! ( $this->force_unsafe && $candidate !== $this->configured )
			&& ! ( $this->unsafe_after_probe && $this->probe_called )
			&& parent::validate_configured_candidate( $candidate, $operator_configured, $verified_automatic );
	}

	protected function recovery_credentials_fit( string $candidate ): bool {
		$this->authenticated_candidates[] = $candidate;
		if ( $this->recovery_authentication_fails ) {
			throw new \RuntimeException( 'Provider credential fitness failed.' );
		}

		return $this->recovery_credentials_fit;
	}

	protected function current_ciphertext_is_absent( string $current ): bool {
		return ! file_exists( $current ) && ! is_link( $current );
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of orphaned_key_reset_available retains the production method contract; these inputs do not affect this controlled result.
	protected function orphaned_key_reset_available( string $current ): bool {
		return $this->orphaned_reset_available;
	}

	protected function reset_orphaned_key( string $current ): void {
		$this->reset_candidates[]       = $current;
		$this->orphaned_reset_available = false;
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of orphaned_ciphertext_reset_available retains the production method contract; these inputs do not affect this controlled result.
	protected function orphaned_ciphertext_reset_available( string $current ): bool {
		return $this->orphaned_ciphertext_reset_available;
	}

	protected function reset_orphaned_ciphertext( string $current ): void {
		$this->reset_ciphertext_candidates[]       = $current;
		$this->orphaned_ciphertext_reset_available = false;
	}

	protected function write_configuration( string $config, string $candidate, ?bool &$replacement_attempted ): void {
		$this->writer_called = true;
		if ( null !== $this->writer_failure_code ) {
			throw new \RAN\Secrets\WpConfigPathWriteException(
				// Test seam throws a stable fixture code, never rendered output.
				$this->writer_failure_code,
				// Test seam throws raw fixture text to prove it is not rendered.
				$this->writer_failure_message
			);
		}

		parent::write_configuration( $config, $candidate, $replacement_attempted );
	}

	public bool $retarget_refused = false;

	protected function retarget_configuration(
		string $config,
		string $current,
		string $replacement
	): bool {
		if ( $this->retarget_refused ) {
			return false;
		}
		$this->writer_called = true;
		if ( null !== $this->writer_failure_code ) {
			throw new \RAN\Secrets\WpConfigPathWriteException(
				// Test seam throws a stable fixture code, never rendered output.
				$this->writer_failure_code,
				// Test seam throws raw fixture text to prove it is not rendered.
				$this->writer_failure_message
			);
		}

		return parent::retarget_configuration( $config, $current, $replacement );
	}

	protected function wordpress_root(): string {
		return $this->root;
	}

	protected function content_directory(): string {
		return $this->root . '/wp-content';
	}

	protected function plugin_directory(): string {
		return $this->root . '/wp-content/plugins/ran-booster';
	}

	#[\Override]
	protected function plugins_directory(): ?string {
		if ( $this->use_real_plugins_directory ) {
			return parent::plugins_directory();
		}

		return $this->plugins_dir_override ?? $this->root . '/wp-content/plugins';
	}

	#[\Override]
	protected function document_root(): ?string {
		if ( $this->document_root_missing ) {
			return null;
		}

		return $this->document_root_override ?? $this->root;
	}

	protected function included_files(): array {
		return $this->included;
	}

	protected function configured_path(): string|false|null {
		return $this->read_runtime_configuration ? parent::configured_path() : $this->configured;
	}

	protected function is_multisite_installation(): bool {
		return $this->multisite;
	}

	protected function sodium_available(): bool {
		return $this->sodium;
	}

	protected function supported_local_platform(): bool {
		return $this->local_platform;
	}

	protected function managed_storage_healthy(): bool {
		if ( $this->health_failure ) {
			// Test-only fixed fixture message.
			throw new \RAN\Secrets\SecretsStorageUnavailable( $this->health_failure_message, $this->health_failure_reason );
		}

		return $this->healthy;
	}

	#[\Override]
	protected function has_database_site_key(): bool {
		return match ( $this->database_key_state ) {
			'present' => true,
			'absent'  => false,
			'throw'   => throw new \RuntimeException( 'Database key read failed.' ),
			default   => parent::has_database_site_key(),
		};
	}
}
