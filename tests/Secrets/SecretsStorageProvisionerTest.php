<?php
/**
 * Unit and composition tests for SecretsStorageProvisioner and SecretsStorageProvisioningResult.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Secrets;

require_once __DIR__ . '/SecretsStorageWordPressFunctions.php';

// Native local filesystem behavior is part of this focused composition test.

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Secrets\EncryptedSecretsStore;
use RAN\Secrets\PrivateLocationCandidateResolver;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Secrets\SiteKeyStore;
use RAN\Secrets\WpConfigPathWriteException;
use RAN\Secrets\WpConfigSecretsPathWriter;

/**
 * Verifies encrypted secrets storage provisioning, provenance, validation, recovery, and reset flows.
 */
#[CoversClass( SecretsStorageProvisioner::class )]
#[CoversClass( SecretsStorageProvisioningResult::class )]
final class SecretsStorageProvisionerTest extends TestCase {

	private const string DEFAULT_WP_CONFIG = "<?php\n\ndefine( 'DB_NAME', 'example' );\n\n/* That's all, stop editing! Happy publishing. */\n";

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
		$this->make_dir( $this->root );
		$this->make_dir( $this->temporary_boundary );
		$canonical_root = realpath( $this->root );
		self::assertIsString( $canonical_root );
		$this->root           = $canonical_root;
		$this->wordpress_root = $this->root . '/wordpress';
		$this->config_path    = $this->wordpress_root . '/wp-config.php';
		$this->candidate      = $this->root . '/private/.ran-booster/0123456789abcdef/ran-booster-store.json';

		$this->make_dir( $this->wordpress_root . '/wp-content/plugins/ran-booster' );
		$this->make_dir( $this->root . '/private' );
		$this->write_file( $this->config_path, self::DEFAULT_WP_CONFIG, 0600 );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_secrets_test_translations'] );
		$this->remove_tree( $this->root );
		$this->remove_tree( $this->temporary_boundary );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_invalid_wordpress_directory_constants_remain_unusable(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'ABSPATH', 123 );
		define( 'WP_CONTENT_DIR', false );

		$real_provisioner = new SecretsStorageProvisioner( new PrivateLocationCandidateResolver( $this->temporary_boundary ) );
		self::assert_result( $real_provisioner->status(), SecretsStorageProvisioningResult::UNSUPPORTED, 'local_posix_unavailable' );

		$manual = $this->root . '/manual-invalid-content-dir';
		$this->make_dir( $manual );
		$this->write_manual_config( $manual );
		$provisioner = $this->provisioner( $manual . '/ran-booster-store.json' );
		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::PATH_CONFIGURED );

		$provisioner->use_real_content_directory = true;
		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'configured_path_unsafe' );
	}

	public function test_read_only_status_suggests_setup_without_running_the_probe_or_writer(): void {
		$provisioner = $this->provisioner();
		$result      = $provisioner->status();

		self::assert_result( $result, SecretsStorageProvisioningResult::SETUP_AVAILABLE, 'setup_available' );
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
		self::assert_result( $status, SecretsStorageProvisioningResult::MANUAL_REQUIRED, $expected_code );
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

		self::assertSame( $expected_code, $provisioner->provision()->code() );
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
			$provisioner = $this->provisioner( secrets: new SecretsFile( null, array(), null, $key_store ) );
			self::assertSame( 'storage_key_present_without_path', $provisioner->status()->code() );
		} finally {
			InMemorySiteKeyStore::reset( 'unconfigured-db-key-test' );
		}
	}

	public function test_unconfigured_database_key_reset_deletes_only_key_option_and_allows_fresh_provisioning(): void {
		$key_store = new InMemorySiteKeyStore( 'unconfigured-db-key-reset' );
		$key_store->load_or_create();
		$sentinel = $this->root . '/unrelated-site-file.txt';
		$this->write_file( $sentinel, 'preserve-me' );
		try {
			$provisioner = $this->provisioner( secrets: new SecretsFile( null, array(), null, $key_store ), key_store: $key_store );
			$status      = $provisioner->status();
			self::assertSame( 'storage_key_present_without_path', $status->code() );
			$offer = $this->assert_recovery_offer( $provisioner, 'reset_available', $status );
			self::assertNull( $offer['candidate_path'] );
			self::assertNull( $offer['token'] );
			self::assertSame( SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION, $offer['confirmation'] );

			$invalid = $provisioner->reset_unconfigured_database_key( 'RESET STORAGE' );
			self::assertSame( 'storage_reset_request_invalid', $invalid->code() );
			self::assertNotNull( $key_store->load( false ) );
			self::assertSame( 'reset_available', $provisioner->recovery_state( $invalid )['state'] ?? null );

			self::assertSame( 'storage_reset', $provisioner->reset_unconfigured_database_key( SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION )->code() );
			self::assertNull( $key_store->load( false ) );
			self::assertFalse( $provisioner->probe_called );
			self::assertFalse( $provisioner->writer_called );
			self::assertFileExists( $sentinel );

			self::assertSame( 'storage_reset_state_changed', $provisioner->reset_unconfigured_database_key( SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION )->code() );
			self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::SETUP_AVAILABLE );
			self::assertSame( 'pending_verification', $provisioner->provision()->code() );
		} finally {
			InMemorySiteKeyStore::reset( 'unconfigured-db-key-reset' );
		}
	}

	public function test_unconfigured_database_key_reset_refuses_when_configured_secrets_path_exists(): void {
		$key_store = new InMemorySiteKeyStore( 'configured-path-refuses-db-key-reset' );
		$key_store->load_or_create();
		$configured_dir  = $this->root . '/configured-secrets';
		$configured_file = $configured_dir . '/ran-booster-store.json';
		$this->make_dir( $configured_dir );
		$this->write_file( $configured_file, 'keep-existing', 0600 );
		try {
			$provisioner = $this->provisioner(
				configured: $configured_file,
				secrets: new SecretsFile( $configured_file, array(), null, $key_store ),
				key_store: $key_store
			);
			self::assertSame( 'storage_reset_refused', $provisioner->reset_unconfigured_database_key( SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION )->code() );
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
					$replacement = '%i' === substr( $query, (int) strpos( $query, '%' ), 2 )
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
					&& SiteKeyStore::OPTION_NAME === stripslashes( $matches[2] ) && null !== $this->row
				) {
					$this->last_result = array( (object) array( $matches[1] => $this->row[ $matches[1] ] ) );
					return 1;
				}
				if ( 1 === preg_match( '/^INSERT IGNORE INTO `wp_options` \(option_name, option_value, autoload\) VALUES \(\'([^\']+)\', \'((?:\\\\.|[^\'])*)\', \'([^\']+)\'\)$/', $query, $matches )
					&& SiteKeyStore::OPTION_NAME === stripslashes( $matches[1] ) && null === $this->row
				) {
					$this->row = array(
						'option_value' => stripslashes( $matches[2] ),
						'autoload'     => stripslashes( $matches[3] ),
					);
					return 1;
				}
				if ( str_starts_with( $query, 'DELETE FROM `wp_options` WHERE option_name = \'' . SiteKeyStore::OPTION_NAME . '\'' )
					&& ! $this->fail_delete && null !== $this->row
				) {
					$this->row = null;
					return 1;
				}

				return 0;
			}
		};

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Bind a disposable wpdb double to verify default SiteKeyStore wiring without injecting $key_store.
		$GLOBALS['wpdb'] = $fake_wpdb;
		try {
			( new SiteKeyStore() )->load_or_create();
			$provisioner = $this->provisioner( secrets: new SecretsFile( null, array() ) );
			self::assertSame( 'storage_key_present_without_path', $provisioner->status()->code() );

			// A zero-row DELETE race fails closed and preserves the retry offer without requiring reload.
			$fake_wpdb->fail_delete = true;
			$failed                 = $provisioner->reset_unconfigured_database_key( SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION );
			self::assertSame( 'storage_reset_failed', $failed->code() );
			self::assertNotNull( $fake_wpdb->row );
			self::assertSame( SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION, $this->assert_recovery_offer( $provisioner, 'reset_available', $failed )['confirmation'] );

			// Retry succeeds via default SiteKeyStore wiring and leaves storage ready to provision.
			$fake_wpdb->fail_delete = false;
			self::assertSame( 'storage_reset', $provisioner->reset_unconfigured_database_key( SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION )->code() );
			self::assertNull( $fake_wpdb->row );
			self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::SETUP_AVAILABLE );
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
		$attention   = SecretsStorageProvisioningResult::storage_needs_attention( $this->candidate, SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC );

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

		$directory   = $this->root . '/translated-directory';
		$file        = $directory . '/ran-booster-store.json';
		$provisioner = $this->provisioner( $file );
		$this->make_dir( $directory, 0755 );
		$this->assert_mode_unusable( $provisioner->status(), 'storage_directory_unusable', '0755', '0700', $file, 'répertoire' );

		$this->set_mode( $directory, 0700 );
		$this->write_file( $file, '{}', 0644 );
		$this->assert_mode_unusable( $provisioner->status(), 'storage_file_unusable', '0644', '0600', $file, 'fichier' );

		$this->set_mode( $file, 0600 );
		$this->write_file( $file . '.lock', '', 0644 );
		$this->assert_mode_unusable( $provisioner->status(), 'storage_lock_unusable', '0644', '0600', $file, 'fichier verrou' );
	}

	public function test_localizes_mode_ownership_readability_and_writability_issues(): void {
		$GLOBALS['ran_booster_secrets_test_translations']['ran-booster'] = array(
			"Configured secrets storage item\004directory" => 'répertoire',
			'The configured secrets %1$s uses mode %2$04o; mode %3$04o is required.' => 'Mode : %1$s, %2$04o au lieu de %3$04o.',
			'The configured secrets %s is not owned by the PHP process user.' => 'Propriétaire PHP incorrect : %s.',
			'The configured secrets %s is not readable by PHP.' => 'PHP ne peut pas lire : %s.',
			'The configured secrets %s is not writable by PHP.' => 'PHP ne peut pas écrire : %s.',
		);
		$directory = $this->root . '/localized-access-issues';
		$this->make_dir( $directory, 0000 );
		try {
			$provisioner                         = $this->provisioner( $directory . '/ran-booster-store.json' );
			$provisioner->effective_uid_override = -1;
			$result                              = $provisioner->status();

			$expected_issues = array(
				'Mode : répertoire, 0000 au lieu de 0700.',
				'Propriétaire PHP incorrect : répertoire.',
			);
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Guard privilege-dependent 0000 read checks when PHPUnit runs as root.
			if ( ! @is_readable( $directory ) ) {
				$expected_issues[] = 'PHP ne peut pas lire : répertoire.';
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable, WordPress.PHP.NoSilencedErrors.Discouraged -- Guard privilege-dependent 0000 write checks when PHPUnit runs as root.
			if ( ! @is_writable( $directory ) ) {
				$expected_issues[] = 'PHP ne peut pas écrire : répertoire.';
			}
			if ( ! function_exists( 'posix_geteuid' ) || 0 !== posix_geteuid() ) {
				self::assertCount( 4, $expected_issues );
			}

			self::assertSame( 'storage_directory_unusable', $result->code() );
			self::assertSame( implode( ' ', $expected_issues ), $result->message() );
			self::assertSame( 'ownership_mismatch', $result->diagnostic_details()['cause_code'] ?? null );
			self::assertSame( 'directory', $result->diagnostic_details()['item'] ?? null );
		} finally {
			$this->set_mode( $directory, 0700 );
		}
	}

	#[DataProvider( 'managed_storage_diagnostic_cases' )]
	public function test_localizes_managed_storage_diagnostic_branches_without_changing_match_routing(
		string $reason,
		string $expected_code,
		string $source_message,
		string $failure_message = 'Fixture storage failure.'
	): void {
		$directory = $this->root . '/translated-managed-diagnostics';
		$this->make_dir( $directory );
		$provisioner                         = $this->provisioner( $directory . '/ran-booster-store.json', $reason );
		$provisioner->health_failure_message = $failure_message;
		$GLOBALS['ran_booster_secrets_test_translations']['ran-booster'] = array(
			$source_message => 'Diagnostic traduit : ' . $expected_code,
		);

		$result = $provisioner->status();
		self::assertSame( $expected_code, $result->code(), $failure_message );
		self::assertSame( $provisioner->configured, $result->candidate_path(), $failure_message );
		self::assertSame( 'Diagnostic traduit : ' . $expected_code, $result->message(), $failure_message );
	}

	/** @return iterable<string, array{0: string, 1: string, 2: string, 3?: string}> */
	public static function managed_storage_diagnostic_cases(): iterable {
		$generic = 'Booster could not classify the storage failure. Verify PHP owns the directories, ran-booster-store.json and ran-booster-store.json.lock; directories require mode 0700 and both files require mode 0600.';
		yield 'key missing' => array( SecretsStorageUnavailable::REASON_KEY_MISSING, 'storage_key_missing', 'ran-booster-store.json and ran-booster-store.json.lock exist, but the matching database encryption key is missing. Restore the file and database key from the same backup; Booster will not delete unauthenticated ciphertext automatically.' );
		yield 'file missing' => array( SecretsStorageUnavailable::REASON_FILE_MISSING, 'storage_file_missing', 'The database encryption key exists, but no ran-booster-store.json file was found at the configured path. Verify the configured path or restore the matching encrypted file from the same backup before using or uninstalling Booster.' );
		yield 'lock missing' => array( SecretsStorageUnavailable::REASON_LOCK_MISSING, 'storage_lock_missing', 'Managed secrets material exists, but ran-booster-store.json.lock is missing. Restore the matching storage set from one backup.' );
		yield 'unexpected reason' => array( 'unexpected_reason', 'unexpected_reason', 'Booster could not safely use the encrypted secrets store.' );
		yield 'authentication failed' => array( SecretsStorageUnavailable::REASON_AUTHENTICATION_FAILED, 'storage_authentication_failed', 'The secrets file could not be authenticated with this site\'s database key. Restore both from the same backup.' );
		yield 'document invalid' => array( SecretsStorageUnavailable::REASON_DOCUMENT_INVALID, 'storage_document_invalid', 'The secrets file authenticated but its encrypted document is invalid.' );
		yield 'key unavailable' => array( SecretsStorageUnavailable::REASON_KEY_UNAVAILABLE, 'storage_key_unavailable', 'Booster could not read the database-held encryption key. Restore the database and encrypted files from the same backup.' );
		yield 'file unusable' => array( SecretsStorageUnavailable::REASON_FILE_UNUSABLE, 'storage_file_unusable', 'The secrets file could not be read safely. Verify its ownership, mode 0600 and that it is a non-empty Booster-managed file.' );
		yield 'lock unusable' => array( SecretsStorageUnavailable::REASON_LOCK_UNUSABLE, 'storage_lock_unusable', 'The secrets lock file could not be used safely. Verify its ownership and mode 0600.' );
		yield 'generic with auth message' => array( SecretsStorageUnavailable::REASON_GENERIC, 'storage_unavailable', $generic, 'The encrypted Booster secrets document could not be authenticated.' );
		yield 'generic unclassified' => array( SecretsStorageUnavailable::REASON_GENERIC, 'storage_unavailable', $generic, 'An unclassified fixture failure.' );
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
		self::assert_result( $result, SecretsStorageProvisioningResult::MANUAL_REQUIRED, 'location_unavailable' );
		self::assertSame( $provisioner->discarded_candidates, $result->discarded_candidates() );
		self::assertFalse( $provisioner->probe_called );
		self::assertFalse( $provisioner->writer_called );
	}

	public function test_provision_probes_then_writes_and_remains_pending_until_afresh_configuration_check(): void {
		$provisioner = $this->provisioner();
		$pending     = $provisioner->provision();

		self::assert_result( $pending, SecretsStorageProvisioningResult::PENDING_VERIFICATION );
		self::assertTrue( $pending->requires_next_request_verification() );
		self::assertTrue( $provisioner->probe_called );
		self::assertTrue( $provisioner->writer_called );
		self::assertDirectoryExists( dirname( $this->candidate ) );
		self::assertFileDoesNotExist( $this->candidate );
		self::assertStringContainsString(
			"define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '" . dirname( $this->candidate ) . "' );",
			$this->read_file_bytes( $this->config_path )
		);

		$provisioner->configured = $this->candidate;
		$configured              = $provisioner->status();
		self::assert_result( $configured, SecretsStorageProvisioningResult::PATH_CONFIGURED, path_source: SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC );
		self::assertTrue( $configured->has_configured_path() );
	}

	public function test_definitive_config_failure_removes_its_empty_leaf_and_allows_retry(): void {
		$original = $this->read_file_bytes( $this->config_path );
		$this->write_file( $this->config_path, "<?php\n" );
		self::assertSame( 'marker_invalid', $this->provisioner()->provision()->code() );
		self::assertDirectoryDoesNotExist( dirname( $this->candidate ) );
		self::assertFileExists( dirname( $this->candidate, 2 ) . '/.htaccess' );

		$this->write_file( $this->config_path, $original );
		self::assertTrue( $this->provisioner()->provision()->requires_next_request_verification() );
		self::assertDirectoryExists( dirname( $this->candidate ) );
	}

	public function test_losing_provisioning_request_keeps_the_configured_winner_and_retires_its_own_leaf(): void {
		self::assertTrue( $this->provisioner()->provision()->requires_next_request_verification() );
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
		$custom      = $this->root . '/custom/secrets.json';
		$provisioner = $this->provisioner( $custom, SecretsStorageUnavailable::REASON_GENERIC );
		$this->write_manual_config( dirname( $custom ) );
		self::assertSame(
			array(
				'path'   => $custom,
				'source' => 'manual',
			),
			$provisioner->configuration_facts()
		);
		self::assertFalse( $provisioner->probe_called );
		self::assertFalse( $provisioner->writer_called );

		$this->write_owned_config( $this->candidate, true );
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
		$this->make_dir( $manual );
		$this->write_manual_config( $manual );
		$provisioner = $this->provisioner( $manual . '/ran-booster-store.json' );
		$result      = $provisioner->status();

		self::assert_result( $result, SecretsStorageProvisioningResult::PATH_CONFIGURED, path_source: SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL );
		self::assertSame( $manual . '/ran-booster-store.json', $result->candidate_path() );
		self::assertFalse( $provisioner->resolver_called );
		self::assertFalse( $provisioner->probe_called );
		self::assertFalse( $provisioner->writer_called );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_directory_constant_appends_the_managed_filename(): void {
		$directory = $this->root . '/operator-private';
		$this->make_dir( $directory );
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $directory );

		$provisioner                             = $this->provisioner();
		$provisioner->read_runtime_configuration = true;
		$result                                  = $provisioner->status();

		self::assert_result( $result, SecretsStorageProvisioningResult::PATH_CONFIGURED );
		self::assertSame( $directory . '/ran-booster-store.json', $result->candidate_path() );
		self::assertSame( $directory . '/ran-booster-store.json', ( new SecretsFile() )->path() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_raw_relative_directory_constant_is_rejected_by_both_consumers(): void {
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', 'relative/private' );

		$provisioner                             = $this->provisioner();
		$provisioner->read_runtime_configuration = true;
		$result                                  = $provisioner->status();

		self::assert_result( $result, SecretsStorageProvisioningResult::MANUAL_REQUIRED, 'configured_path_invalid' );
		self::assertNull( $result->candidate_path() );
		self::assertNull( ( new SecretsFile() )->path() );
	}

	public function test_configured_path_reports_authenticated_and_broken_storage_truthfully(): void {
		$manual = $this->root . '/manual-health';
		$this->make_dir( $manual );
		$provisioner          = $this->provisioner( $manual . '/ran-booster-store.json' );
		$provisioner->healthy = true;
		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::STORAGE_HEALTHY );

		$provisioner->health_failure_reason = SecretsStorageUnavailable::REASON_GENERIC;
		$result                             = $provisioner->status();
		self::assert_result( $result, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'storage_unavailable' );
		self::assertStringNotContainsString( $this->root, $result->message() );
	}

	public function test_configured_path_explains_missing_and_insecure_directory(): void {
		$directory   = $this->root . '/manual-attention';
		$provisioner = $this->provisioner( $directory . '/ran-booster-store.json' );

		$result = $provisioner->status();
		self::assertSame( 'storage_directory_unavailable', $result->code() );
		self::assertStringContainsString( 'execute/traverse', $result->message() );

		$this->make_dir( $directory, 0755 );
		$this->assert_mode_unusable( $provisioner->status(), 'storage_directory_unusable', '0755', '0700' );
	}

	public function test_configured_path_explains_unsafe_file_permissions(): void {
		$directory = $this->root . '/manual-file-attention';
		$file      = $directory . '/ran-booster-store.json';
		$this->make_dir( $directory );
		$this->write_file( $file, '{}', 0644 );

		$this->assert_mode_unusable( $this->provisioner( $file )->status(), 'storage_file_unusable', '0644', '0600' );
	}

	public function test_configured_path_explains_missing_and_unsafe_lock_file(): void {
		$directory = $this->root . '/manual-lock-attention';
		$file      = $directory . '/ran-booster-store.json';
		$this->make_dir( $directory );
		$this->write_file( $file, '{}', 0600 );

		$provisioner = $this->provisioner( $file );
		$result      = $provisioner->status();
		self::assertSame( 'storage_lock_missing', $result->code() );
		self::assertStringContainsString( 'matching lock file is missing', $result->message() );

		$lock = $file . '.lock';
		$this->write_file( $lock, '', 0644 );
		$this->assert_mode_unusable( $provisioner->status(), 'storage_lock_unusable', '0644', '0600' );

		$this->set_mode( $lock, 0600 );
		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::PATH_CONFIGURED );
	}

	public function test_configured_path_distinguishes_incomplete_and_authentication_failures(): void {
		$directory = $this->root . '/manual-managed-attention';
		$this->make_dir( $directory );
		$provisioner                         = $this->provisioner( $directory . '/ran-booster-store.json', SecretsStorageUnavailable::REASON_FILE_MISSING );
		$provisioner->health_failure_message = 'Unmatched fixture text.';
		self::assertSame( 'storage_file_missing', $provisioner->status()->code() );

		$provisioner->health_failure_reason = SecretsStorageUnavailable::REASON_KEY_MISSING;
		$result                             = $provisioner->status();
		self::assertSame( 'storage_key_missing', $result->code() );
		self::assertStringContainsString( 'database encryption key is missing', $result->message() );
		self::assertStringContainsString( 'will not delete unauthenticated ciphertext', $result->message() );

		$provisioner->health_failure_reason = SecretsStorageUnavailable::REASON_AUTHENTICATION_FAILED;
		$result                             = $provisioner->status();
		self::assertSame( 'storage_authentication_failed', $result->code() );
		self::assertStringContainsString( 'same backup', $result->message() );
		self::assertStringNotContainsString( $this->root, $result->message() );
	}

	public function test_manual_path_does_not_require_automatic_filesystem_eligibility(): void {
		$manual = $this->root . '/manual-platform';
		$this->make_dir( $manual );
		$provisioner                 = $this->provisioner( $manual . '/ran-booster-store.json' );
		$provisioner->local_platform = false;
		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::PATH_CONFIGURED );
	}

	public function test_manual_path_source_does_not_depend_on_candidate_discovery(): void {
		$manual = $this->root . '/manual';
		$this->make_dir( $manual );
		$this->write_manual_config( $manual );
		$provisioner                        = $this->provisioner( $manual . '/ran-booster-store.json' );
		$provisioner->resolver_throws       = true;
		$provisioner->document_root_missing = true;

		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::PATH_CONFIGURED, path_source: SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL );
		self::assertFalse( $provisioner->resolver_called );
	}

	public function test_manual_override_inside_word_press_is_rejected_with_privileged_correction_path(): void {
		$configured = $this->wordpress_root . '/ran-booster-store.json';
		$this->write_manual_config( $this->wordpress_root );
		$provisioner = $this->provisioner( $configured );
		$result      = $provisioner->status();

		self::assert_result( $result, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'configured_path_unsafe', SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL );
		self::assertSame( $configured, $result->candidate_path() );
		self::assertStringContainsString( 'manual storage instructions', $result->message() );
		self::assertFalse( $provisioner->resolver_called );
	}

	public function test_unsafe_booster_owned_directory_definition_is_attributed_to_automatic_setup(): void {
		$configured = $this->wordpress_root . '/private/ran-booster-store.json';
		$this->write_owned_config( $configured );
		$provisioner = $this->provisioner( $configured );

		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'configured_path_unsafe', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC );
		self::assertFalse( $provisioner->resolver_called );
	}

	public function test_a_booster_written_setting_cannot_authorize_unknown_mapping_or_reset(): void {
		$this->write_owned_config( $this->candidate );
		$provisioner                         = $this->provisioner( $this->candidate, orphaned_reset_available: true );
		$provisioner->document_root_override = $this->wordpress_root . '/wp-content';

		$status = $provisioner->status();
		self::assert_result( $status, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'configured_path_unsafe', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC );
		self::assertStringContainsString( 'manual storage instructions', $status->message() );
		self::assertNull( $provisioner->recovery_state( $status ) );
		self::assertSame( 'storage_reset_state_changed', $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code() );
		self::assertTrue( ( new WpConfigSecretsPathWriter() )->has_owned_definition( $this->config_path, $this->candidate ) );
	}

	public function test_automatic_configured_path_validates_without_document_root_while_unsafe_paths_fail(): void {
		$this->make_dir( dirname( $this->candidate ) );
		$this->write_owned_config( $this->candidate );

		$provisioner                        = $this->provisioner( $this->candidate );
		$provisioner->document_root_missing = true;
		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::PATH_CONFIGURED, path_source: SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC );

		$provisioner->configured = $this->wordpress_root . '/.ran-booster/0123456789abcdef/ran-booster-store.json';
		self::assertSame( 'configured_path_unsafe', $provisioner->status()->code() );

		// A relocated WP_PLUGIN_DIR outside ABSPATH and WP_CONTENT_DIR rejects candidates inside it when DOCUMENT_ROOT is unset.
		$relocated_plugins = $this->root . '/shared-plugins';
		$inside_plugins    = $relocated_plugins . '/.ran-booster/0123456789abcdef/ran-booster-store.json';
		$this->make_dir( dirname( $inside_plugins ) );
		$this->write_owned_config( $inside_plugins, true );
		$provisioner->plugins_dir_override = $relocated_plugins;
		$provisioner->configured           = $inside_plugins;
		self::assertSame( 'configured_path_unsafe', $provisioner->status()->code() );

		// A leftover automatic marker comment alongside a different active path must fail closed without DOCUMENT_ROOT.
		$other_path = $this->root . '/private/.ran-booster/fedcba9876543210/ran-booster-store.json';
		$this->make_dir( dirname( $other_path ) );
		$this->write_file(
			$this->config_path,
			"<?php\n/* RAN Booster encrypted secrets storage. */\ndefine( 'RAN_BOOSTER_SECRETS_FILE', " . sprintf( "'%s'", addcslashes( $other_path, "\\'" ) ) . " );\n"
		);
		$provisioner->plugins_dir_override = null;
		$provisioner->configured           = $other_path;
		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'configured_path_unsafe', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_symlinked_wp_plugin_dir_resolves_canonical_boundary_without_breaking_healthy_storage(): void {
		$real_plugins = $this->root . '/real-plugins';
		$plugins_link = $this->root . '/plugins-link';
		$inside_real  = $real_plugins . '/.ran-booster/0123456789abcdef/ran-booster-store.json';
		$this->make_dir( dirname( $inside_real ) );
		self::assertTrue( symlink( $real_plugins, $plugins_link ) );
		$this->make_dir( dirname( $this->candidate ) );
		$this->write_owned_config( $this->candidate );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Model a symlinked WordPress WP_PLUGIN_DIR in this isolated process test.
		define( 'WP_PLUGIN_DIR', $plugins_link );

		$provisioner                             = $this->provisioner( $this->candidate );
		$provisioner->use_real_plugins_directory = true;
		$provisioner->document_root_missing      = true;
		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::PATH_CONFIGURED, path_source: SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC );

		// A candidate inside the symlinked WP_PLUGIN_DIR's canonical target must still be rejected.
		$this->write_owned_config( $inside_real, true );
		$provisioner->configured = $inside_real;
		self::assertSame( 'configured_path_unsafe', $provisioner->status()->code() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_safe_deploy_owned_operator_config_works_without_a_document_root(): void {
		require __DIR__ . '/fixtures/shared-host-functions.php';
		$manual = $this->root . '/deployed-private';
		$this->make_dir( $manual );
		$this->write_manual_config( $manual );
		$GLOBALS['ran_booster_shared_host_stat'] = array(
			'path' => $this->config_path,
			'uid'  => posix_geteuid() + 10000,
			'gid'  => posix_getegid(),
		);
		$provisioner                             = $this->provisioner( $manual . '/ran-booster-store.json' );
		$provisioner->document_root_missing      = true;

		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::PATH_CONFIGURED, path_source: SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL );
		self::assertFalse( $provisioner->writer_called );
	}

	public function test_a_reformatted_booster_marker_preserves_provenance_without_granting_mutation_custody(): void {
		$writer = new WpConfigSecretsPathWriter();
		$config = "<?php\n/** RAN Booster encrypted\n * secrets storage. */\n"
			. sprintf( "define( \"RAN_BOOSTER_ENCRYPTED_SECRETS_DIR\", '%s' );\n", addcslashes( dirname( $this->candidate ), "\\'" ) );
		$this->write_file( $this->config_path, $config );

		$provisioner                         = $this->provisioner( $this->candidate, orphaned_reset_available: true );
		$provisioner->document_root_override = $this->wordpress_root . '/wp-content';
		$status                              = $provisioner->status();

		self::assert_result( $status, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'configured_path_unsafe', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC );
		self::assertNull( $provisioner->recovery_state( $status ) );
		self::assertFalse( $writer->assert_owned_definition_removable( $this->config_path, $this->candidate ) );
		self::assertFalse( $writer->remove_owned_definition( $this->config_path, $this->candidate ) );
		self::assertFalse( $writer->retarget_owned_definition( $this->config_path, $this->candidate, $this->root . '/other/ran-booster-store.json' ) );
		self::assertSame( $config, $this->read_file_bytes( $this->config_path ) );
	}

	public function test_unreadable_and_ambiguous_config_provenance_cannot_grant_the_operator_exception(): void {
		$provisioner                        = $this->provisioner( $this->candidate );
		$provisioner->document_root_missing = true;
		$this->set_mode( $this->config_path, 0000 );
		try {
			self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'configured_path_unsafe', SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN );
		} finally {
			$this->set_mode( $this->config_path, 0600 );
		}

		$this->write_file(
			$this->config_path,
			"<?php\n/* RAN Booster encrypted secrets storage. */\n/** RAN Booster encrypted secrets storage. */\n"
			. sprintf( "define( \"RAN_BOOSTER_ENCRYPTED_SECRETS_DIR\", '%s' );\n", addcslashes( dirname( $this->candidate ), "\\'" ) )
		);
		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'configured_path_unsafe', SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN );
	}

	/** @return iterable<string, array{string}> */
	public static function unknown_provenance_direct_php_cron_cases(): iterable {
		yield 'getenv bridge' => array(
			"<?php\n\$dir = getenv( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' );\nif ( is_string( \$dir ) && '' !== trim( \$dir ) ) {\n\tdefine( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', \$dir );\n}\n",
		);
		yield 'literal after require' => array(
			"<?php\nrequire __DIR__ . '/extra.php';\ndefine( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', @directory );\n",
		);
	}

	#[DataProvider( 'unknown_provenance_direct_php_cron_cases' )]
	public function test_unknown_provenance_definition_works_with_document_root_and_refuses_direct_php_cron_without_one( string $config_template ): void {
		$private = $this->root . '/unknown-provenance';
		$this->make_dir( $private );
		$this->write_file(
			$this->config_path,
			str_replace( '@directory', sprintf( "'%s'", addcslashes( $private, "\\'" ) ), $config_template )
		);

		$provisioner = $this->provisioner( $private . '/ran-booster-store.json' );

		// Processes with DOCUMENT_ROOT accept the path with unknown provenance.
		$provisioner->document_root_missing = false;
		self::assert_result(
			$provisioner->status(),
			SecretsStorageProvisioningResult::PATH_CONFIGURED,
			path_source: SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN
		);

		// A direct-PHP server cron job without DOCUMENT_ROOT fails closed with automatic_context_unavailable.
		$provisioner->document_root_missing = true;
		$cron_status                        = $provisioner->status();
		self::assert_result(
			$cron_status,
			SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION,
			'configured_path_unsafe',
			SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN
		);
		self::assertSame( 'automatic_context_unavailable', $cron_status->diagnostic_details()['rule_code'] ?? null );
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
		$this->make_dir( $wordpress . '/wp-content/plugins/ran-booster' );
		$this->make_dir( $private );
		$this->write_file( $config_path, self::DEFAULT_WP_CONFIG );

		$provisioner                        = $this->provisioner( $private . '/ran-booster-store.json' );
		$provisioner->root                  = $wordpress;
		$provisioner->document_root_missing = true;

		$manual    = "<?php\ndefine( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', " . sprintf( "'%s'", addcslashes( $private, "\\'" ) ) . " );\n";
		$marker    = '/* RAN Booster encrypted secrets storage. */';
		$automatic = "<?php\n$marker\n";
		$this->write_file( $selected, $automatic );
		$GLOBALS['ran_booster_cli_selected_config'] = $selected;
		$provisioner->included                      = array();
		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'configured_path_unsafe', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC );

		// Each included file has the opposite marker state to the config WP-CLI selected.
		$provisioner->included = array( $config_path );
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, $provisioner->status()->path_source() );
		$this->write_file( $config_path, $automatic );
		$this->write_file( $selected, $manual );
		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::PATH_CONFIGURED, path_source: SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL );

		// The selected config imports the active declaration instead of defining it directly.
		$this->write_file( $config_path, $automatic . substr( $manual, 6 ) );
		$this->write_file( $selected, "<?php\nrequire __DIR__ . '/www/vhosts/example/httpdocs/wp-config.php';\n" );
		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'configured_path_unsafe', SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN );
		$GLOBALS['ran_booster_cli_selected_config'] = $config_path;
		$provisioner->included                      = array();
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, $provisioner->status()->path_source() );

		$provisioner->included = array( $config_path );
		foreach ( array( false, $this->root . '/absent.php', 'relative.php', $selected . '/..' ) as $unverifiable ) {
			$GLOBALS['ran_booster_cli_selected_config'] = $unverifiable;
			self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'configured_path_unsafe', SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN );
		}

		$this->write_file( $selected, "$automatic$marker\n" );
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
		$this->make_dir( dirname( $this->candidate ) );
		$provisioner                        = $this->provisioner( $this->candidate );
		$provisioner->document_root_missing = true;

		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'configured_path_unsafe', SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN );
	}

	public function test_manual_override_rejects_symlinked_components_and_unsafe_existing_target(): void {
		$actual = $this->root . '/manual-actual';
		$link   = $this->root . '/manual-link';
		$this->make_dir( $actual );
		self::assertTrue( symlink( $actual, $link ) );

		$provisioner = $this->provisioner( $link . '/ran-booster-store.json' );
		self::assertSame( 'configured_path_unsafe', $provisioner->status()->code() );

		$file                    = $actual . '/ran-booster-store.json';
		$provisioner->configured = $file;
		$this->write_file( $file, '{}', 0644 );
		self::assertSame( 'storage_file_unusable', $provisioner->status()->code() );

		$this->set_mode( $file, 0600 );
		$this->write_file( $file . '.lock', '', 0600 );
		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::PATH_CONFIGURED );
	}

	public function test_only_one_actually_included_core_configuration_candidate_is_accepted(): void {
		$other = $this->root . '/other/wp-config.php';
		$this->make_dir( dirname( $other ) );
		$this->write_file( $other, "<?php\n" );
		$provisioner           = $this->provisioner();
		$provisioner->included = array( $this->config_path, $other );

		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::MANUAL_REQUIRED, 'wp_config_unavailable' );
		self::assertFalse( $provisioner->probe_called );
	}

	public function test_parent_configuration_uses_the_core_fallback_rule(): void {
		$this->delete_file( $this->config_path );
		$parent_config = $this->root . '/wp-config.php';
		$this->write_file( $parent_config, self::DEFAULT_WP_CONFIG, 0600 );
		$provisioner           = $this->provisioner();
		$provisioner->included = array( $parent_config );

		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::SETUP_AVAILABLE );

		$this->write_file( $this->root . '/wp-settings.php', "<?php\n" );
		self::assertSame( 'wp_config_unavailable', $provisioner->status()->code() );
	}

	public function test_unsupported_environment_stops_before_location_or_filesystem_work(): void {
		$provisioner            = $this->provisioner();
		$provisioner->multisite = true;

		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::UNSUPPORTED, 'multisite_unsupported' );
		self::assertFalse( $provisioner->resolver_called );
		self::assertFalse( $provisioner->probe_called );
		self::assertFalse( $provisioner->writer_called );
	}

	public function test_probe_failure_returns_astable_code_without_calling_the_writer_or_leaking_the_path(): void {
		$provisioner              = $this->provisioner();
		$provisioner->probe_fails = true;
		$result                   = $provisioner->provision();

		self::assert_result( $result, SecretsStorageProvisioningResult::MANUAL_REQUIRED, 'filesystem_probe_failed' );
		self::assertFalse( $provisioner->writer_called );
		self::assertStringNotContainsString( $this->root, $result->message() );
	}

	public function test_candidate_is_revalidated_after_probe_before_wp_config_mutation(): void {
		$provisioner                     = $this->provisioner();
		$provisioner->unsafe_after_probe = true;
		$result                          = $provisioner->provision();

		self::assert_result( $result, SecretsStorageProvisioningResult::MANUAL_REQUIRED, 'candidate_path_unsafe' );
		self::assertTrue( $provisioner->probe_called );
		self::assertFalse( $provisioner->writer_called );
		self::assertStringNotContainsString( $this->root, $result->message() );
		self::assertStringNotContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $this->read_file_bytes( $this->config_path ) );
	}

	#[DataProvider( 'wp_config_write_failure_cases' )]
	public function test_writer_failure_is_reduced_to_its_stable_code_and_translated_display_message( string $reason, string $source_message ): void {
		$GLOBALS['ran_booster_secrets_test_translations']['ran-booster'][ $source_message ] = 'Translated writer failure: ' . $reason;
		$provisioner                         = $this->provisioner();
		$provisioner->writer_failure_code    = $reason;
		$provisioner->writer_failure_message = 'Raw writer canary: /private/leaked/wp-config.php';

		$result = $provisioner->provision();
		self::assert_result( $result, SecretsStorageProvisioningResult::MANUAL_REQUIRED, $reason );
		self::assertSame( 'Translated writer failure: ' . $reason, $result->message() );
		self::assertStringNotContainsString( 'Raw writer canary', $result->message() );
		self::assertStringNotContainsString( $this->root, $result->message() );
	}

	/** @return iterable<string, array{string, string}> */
	public static function wp_config_write_failure_cases(): iterable {
		foreach ( array(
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
		) as $reason => $message ) {
			yield $reason => array( $reason, $message );
		}
	}

	public function test_unique_authenticated_provider_fit_sibling_can_be_adopted_by_opaque_revision(): void {
		$old = $this->recovery_store( 'abcdef0123456789' );
		$this->write_owned_config( $this->candidate );
		$provisioner = $this->provisioner( $this->candidate, 'storage_file_missing' );
		$status      = $provisioner->status();

		self::assert_result( $status, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION );
		$recovery = $this->assert_recovery_offer( $provisioner, 'available', $status );
		self::assertSame( $old, $recovery['candidate_path'] );
		self::assertMatchesRegularExpression( '/\A[a-f0-9]{64}\z/D', (string) $recovery['token'] );

		self::assertTrue( $provisioner->adopt_recovery( (string) $recovery['token'] )->requires_next_request_verification() );
		$config = $this->read_file_bytes( $this->config_path );
		self::assertStringContainsString( dirname( $old ), $config );
		self::assertStringNotContainsString( dirname( $this->candidate ), $config );
		self::assertSame( array( $old, $old ), $provisioner->authenticated_candidates );
	}

	public function test_lock_only_storage_is_treated_as_empty_path_configured_and_orphan_lock_reason_is_removed(): void {
		self::assertFalse( defined( SecretsStorageUnavailable::class . '::REASON_ORPHAN_LOCK' ) );

		$this->seed_lock_only_leaf( $this->candidate );
		$this->write_owned_config( $this->candidate );
		$provisioner                             = $this->provisioner( $this->candidate, secrets: SecretsFileTestFactory::create( $this->candidate ) );
		$provisioner->use_real_managed_health    = true;
		$provisioner->use_real_plugins_directory = true;
		try {
			$status = $provisioner->status();
			self::assert_result( $status, SecretsStorageProvisioningResult::PATH_CONFIGURED, 'path_configured' );
			self::assertSame( $this->candidate, $status->candidate_path() );
		} finally {
			InMemorySiteKeyStore::reset( $this->candidate );
		}
	}

	public function test_confirmed_recovery_removes_superseded_automatic_leaf_and_preserves_unrelated_files(): void {
		$old            = $this->recovery_store( 'abcdef0123456789' );
		$superseded_dir = dirname( $this->candidate );
		$temp_file      = $superseded_dir . '/.ran-booster-0123456789abcdef01234567';
		$this->seed_lock_only_leaf( $this->candidate, $temp_file );
		$this->write_owned_config( $this->candidate );

		$provisioner = $this->provisioner( $this->candidate, 'storage_file_missing' );
		$recovery    = $this->assert_recovery_offer( $provisioner, 'available' );

		// Refused retargeting must leave the superseded leaf intact.
		$provisioner->retarget_refused = true;
		self::assertSame( 'wp_config_verification_unavailable', $provisioner->adopt_recovery( (string) $recovery['token'] )->code() );
		self::assertDirectoryExists( $superseded_dir );
		self::assertFileExists( $this->candidate . '.lock' );
		self::assertFileExists( $temp_file );

		// Confirmed retargeting removes the superseded automatic leaf, its lock, and its crash temp file.
		$provisioner->retarget_refused = false;
		self::assertTrue( $provisioner->adopt_recovery( (string) $recovery['token'] )->requires_next_request_verification() );
		self::assertDirectoryDoesNotExist( $superseded_dir );
		self::assertFileExists( $old );
		self::assertFileExists( $old . '.lock' );
		self::assertDirectoryExists( dirname( dirname( $old ) ) );

		// Unrelated files inside a superseded automatic leaf are never deleted and keep the leaf directory in place.
		$second_superseded = dirname( dirname( $this->candidate ) ) . '/1122334455667788/ran-booster-store.json';
		$second_dir        = dirname( $second_superseded );
		$keep_file         = $second_dir . '/operator-keep.txt';
		$second_temp       = $second_dir . '/.ran-booster-fedcba9876543210fedcba98';
		$this->make_dir( $second_dir );
		$this->write_file( $keep_file, 'keep-me' );
		$this->write_file( $second_temp, 'crashed-write', 0600 );
		$this->write_owned_config( $second_superseded, true );

		$second_provisioner = $this->provisioner( $second_superseded, 'storage_file_missing' );
		$second_recovery    = $this->assert_recovery_offer( $second_provisioner, 'available' );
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
		$this->seed_lock_only_leaf( $locked_store, $locked_temp );
		$lock_held_during_temp_unlink = false;
		EncryptedSecretsStore::cleanup_vacated_automatic_leaf(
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
		$this->seed_store_pair( $live_store, 'ciphertext' );
		EncryptedSecretsStore::cleanup_vacated_automatic_leaf( $live_store, $adopted, $base );
		self::assertFileExists( $live_store );
		self::assertFileExists( $live_store . '.lock' );

		// 3. An untrusted non-0600 existing lock must not be chmodded or deleted.
		$untrusted_store = $base . '/445566778899aabb/ran-booster-store.json';
		$this->make_dir( dirname( $untrusted_store ) );
		$this->write_file( $untrusted_store . '.lock', '', 0660 );
		$this->assert_throws_storage_unavailable(
			static function () use ( $untrusted_store, $adopted, $base ): void {
				EncryptedSecretsStore::cleanup_vacated_automatic_leaf( $untrusted_store, $adopted, $base );
			},
			SecretsStorageUnavailable::REASON_LOCK_UNUSABLE
		);
		self::assertFileExists( $untrusted_store . '.lock' );
		clearstatcache( true, $untrusted_store . '.lock' );
		self::assertSame( 0660, fileperms( $untrusted_store . '.lock' ) & 0777 );

		// 4. An absent superseded leaf returns cleanly with zero PHP warnings.
		EncryptedSecretsStore::cleanup_vacated_automatic_leaf( $base . '/5566778899aabbcc/ran-booster-store.json', $adopted, $base );

		// 5. A failed temporary-file unlink preserves both lock and vacated leaf directory for retry.
		$blocked_store = $base . '/66778899aabbccdd/ran-booster-store.json';
		$blocked_dir   = dirname( $blocked_store );
		$blocked_temp  = $blocked_dir . '/.ran-booster-fedcba9876543210fedcba98';
		$this->seed_lock_only_leaf( $blocked_store, $blocked_temp );
		EncryptedSecretsStore::cleanup_vacated_automatic_leaf(
			$blocked_store,
			$adopted,
			$base,
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Perform exact unlink for non-blocked paths.
			static fn ( string $target ): bool => $target !== $blocked_temp && unlink( $target )
		);
		self::assertFileExists( $blocked_temp );
		self::assertFileExists( $blocked_store . '.lock' );
		self::assertDirectoryExists( $blocked_dir );
	}

	public function test_recovery_retarget_refusal_requires_attention(): void {
		$old = $this->recovery_store( 'abcdef0123456789' );
		$this->write_owned_config( $this->candidate );
		$provisioner = $this->provisioner( $this->candidate, 'storage_file_missing' );
		$status      = $provisioner->status();

		self::assert_result( $status, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION );
		$recovery = $this->assert_recovery_offer( $provisioner, 'available', $status );
		self::assertSame( $old, $recovery['candidate_path'] );
		self::assertMatchesRegularExpression( '/\A[a-f0-9]{64}\z/D', (string) $recovery['token'] );

		$config                        = $this->read_file_bytes( $this->config_path );
		$provisioner->retarget_refused = true;
		$result                        = $provisioner->adopt_recovery( (string) $recovery['token'] );
		self::assert_result( $result, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'wp_config_verification_unavailable' );
		self::assertFalse( $result->requires_next_request_verification() );
		self::assertSame( $config, $this->read_file_bytes( $this->config_path ) );
		self::assertSame( array( $old, $old ), $provisioner->authenticated_candidates );
	}

	public function test_recovery_writer_failure_uses_the_same_translated_display_boundary(): void {
		$old = $this->recovery_store( 'abcdef0123456789' );
		$this->write_owned_config( $this->candidate );
		$GLOBALS['ran_booster_secrets_test_translations']['ran-booster']['The WordPress configuration changed before it could be edited.'] = 'Configuration changed translation.';
		$provisioner                         = $this->provisioner( $this->candidate, 'storage_file_missing' );
		$provisioner->writer_failure_code    = 'config_changed';
		$provisioner->writer_failure_message = 'Raw recovery writer canary: /private/leaked/wp-config.php';
		$recovery                            = $this->assert_recovery_offer( $provisioner, 'available' );

		$result = $provisioner->adopt_recovery( (string) $recovery['token'] );
		self::assertSame( 'config_changed', $result->code() );
		self::assertSame( 'Configuration changed translation.', $result->message() );
		self::assertStringNotContainsString( 'Raw recovery writer canary', $result->message() );
		self::assertSame( $this->candidate, $result->candidate_path() );
		self::assertSame( array( $old, $old ), $provisioner->authenticated_candidates );
	}

	public function test_existing_managed_lock_does_not_hide_an_authenticated_sibling(): void {
		$old = $this->recovery_store( 'abcdef0123456789' );
		$this->seed_lock_only_leaf( $this->candidate );
		$this->write_owned_config( $this->candidate );
		$recovery = $this->assert_recovery_offer( $this->provisioner( $this->candidate, 'storage_file_missing' ), 'available' );
		self::assertSame( $old, $recovery['candidate_path'] );
	}

	public function test_explicit_reset_is_offered_only_for_the_orphaned_key_state_and_requires_typed_confirmation(): void {
		$GLOBALS['ran_booster_secrets_test_translations']['ran-booster'] = array(
			'Booster found a database encryption key, but no matching encrypted file was found at the configured path. Restore the matching file if possible, or explicitly reset storage to delete the database encryption key; any matching encrypted file elsewhere will become permanently unreadable.' => 'Clé de stockage orpheline.',
			'Incomplete credential storage was reset. Booster will initialize fresh encrypted storage when you next save or import a credential.' => 'Stockage réinitialisé.',
		);
		$this->make_dir( dirname( $this->candidate ) );
		$this->write_owned_config( $this->candidate );
		$provisioner = $this->orphaned_reset_provisioner( $this->candidate );

		$offer = $this->assert_recovery_offer( $provisioner, 'reset_available' );
		self::assertSame( 'Clé de stockage orpheline.', $offer['message'] );
		self::assertSame( SecretsStorageProvisioner::RESET_CONFIRMATION, $offer['confirmation'] );

		self::assertSame( 'storage_reset_request_invalid', $provisioner->reset_orphaned_storage( 'reset storage' )->code() );
		self::assertSame( array(), $provisioner->reset_candidates );

		$reset = $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION );
		self::assert_result( $reset, SecretsStorageProvisioningResult::PATH_CONFIGURED, 'storage_reset' );
		self::assertSame( 'Stockage réinitialisé.', $reset->message() );
		self::assertSame( array( $this->candidate ), $provisioner->reset_candidates );

		self::assertSame( 'storage_reset_state_changed', $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code() );
		self::assertSame( array( $this->candidate ), $provisioner->reset_candidates );
	}

	public function test_explicit_reset_also_handles_secure_orphaned_ciphertext_without_its_database_key(): void {
		$this->seed_store_pair( $this->candidate );
		$this->write_owned_config( $this->candidate );
		$provisioner = $this->orphaned_reset_provisioner( $this->candidate, 'storage_key_missing', true );

		$offer = $this->assert_recovery_offer( $provisioner, 'reset_available' );
		self::assertStringContainsString( 'without its matching database key', $offer['message'] );

		self::assertSame( 'storage_reset', $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code() );
		self::assertSame( array( $this->candidate ), $provisioner->reset_ciphertext_candidates );
		self::assertSame( array(), $provisioner->reset_candidates );
		self::assertSame( 'storage_reset_state_changed', $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code() );
	}

	public function test_missing_database_key_cannot_reset_while_prior_storage_material_needs_review(): void {
		$this->recovery_store( 'abcdef0123456789' );
		$this->seed_store_pair( $this->candidate );
		$this->write_owned_config( $this->candidate );
		$provisioner = $this->orphaned_reset_provisioner( $this->candidate, 'storage_key_missing', true );

		$offer = $this->assert_reset_refused( $provisioner, 'storage_reset_state_changed', check_ciphertext_candidates: true );
		self::assertStringContainsString( 'no database key is available to authenticate it', $offer['message'] );
	}

	public function test_authenticated_sibling_recovery_takes_priority_over_reset(): void {
		$this->recovery_store( 'abcdef0123456789' );
		$this->write_owned_config( $this->candidate );
		$provisioner = $this->orphaned_reset_provisioner( $this->candidate );

		$this->assert_recovery_offer( $provisioner, 'available' );
		self::assertSame( 'storage_reset_state_changed', $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code() );
		self::assertSame( array(), $provisioner->reset_candidates );
	}

	#[DataProvider( 'unadoptable_sibling_recovery_cases' )]
	public function test_unadoptable_sibling_does_not_produce_an_adoption_token(
		int $sibling_count,
		?string $flag,
		bool $flag_value,
		string $expected_state,
		?string $expected_message_fragment
	): void {
		$this->recovery_store( 'abcdef0123456789' );
		if ( 2 === $sibling_count ) {
			$this->recovery_store( 'fedcba9876543210' );
		}
		$this->write_owned_config( $this->candidate );
		$provisioner = $this->provisioner( $this->candidate );
		if ( 'force_unsafe' === $flag ) {
			$provisioner->force_unsafe = $flag_value;
		} elseif ( 'recovery_authentication_fails' === $flag ) {
			$provisioner->recovery_authentication_fails = $flag_value;
		} elseif ( 'recovery_credentials_fit' === $flag ) {
			$provisioner->recovery_credentials_fit = $flag_value;
		}

		$recovery = $this->assert_recovery_offer( $provisioner, $expected_state );
		self::assertNull( $recovery['candidate_path'] );
		self::assertNull( $recovery['token'] );
		if ( null !== $expected_message_fragment ) {
			self::assertStringContainsString( $expected_message_fragment, $recovery['message'] );
		}
	}

	/** @return iterable<string, array{int, ?string, bool, string, ?string}> */
	public static function unadoptable_sibling_recovery_cases(): iterable {
		yield 'unsafe sibling' => array( 1, 'force_unsafe', true, 'blocked', 'does not pass' );
		yield 'ambiguous siblings' => array( 2, null, false, 'ambiguous', null );
		yield 'unauthenticated sibling' => array( 2, 'recovery_authentication_fails', true, 'blocked', 'could not inspect completely' );
		yield 'provider-unfit sibling' => array( 1, 'recovery_credentials_fit', false, 'blocked', 'do not pass their current Git provider policy' );
	}

	public function test_malformed_or_over_limit_sibling_scan_blocks_reset(): void {
		$malformed = $this->recovery_store( 'abcdef0123456789' );
		$this->delete_file( $malformed . '.lock' );
		$this->write_owned_config( $this->candidate );
		$provisioner = $this->orphaned_reset_provisioner( $this->candidate );

		$this->assert_reset_refused( $provisioner, 'storage_reset_state_changed' );

		$this->delete_file( $malformed );
		for ( $index = 0; $index <= 64; ++$index ) {
			$this->make_dir( dirname( dirname( $this->candidate ) ) . '/' . sprintf( '%016x', $index ) );
		}
		self::assertNull( $this->assert_recovery_offer( $provisioner, 'blocked' )['confirmation'] );
	}

	public function test_a_visible_but_uninspectable_sibling_blocks_reset_until_absence_is_proved(): void {
		$sibling = dirname( dirname( $this->candidate ) ) . '/abcdef0123456789';
		$this->make_dir( $sibling );
		$this->write_owned_config( $this->candidate );
		$provisioner = $this->orphaned_reset_provisioner( $this->candidate );

		try {
			foreach ( array( 0600, 0300 ) as $mode ) {
				$this->set_mode( $sibling, $mode );
				self::assertDirectoryExists( $sibling );
				$this->assert_reset_refused( $provisioner, 'storage_reset_state_changed' );
			}
		} finally {
			$this->set_mode( $sibling, 0700 );
		}

		self::assertSame( SecretsStorageProvisioner::RESET_CONFIRMATION, $this->assert_recovery_offer( $provisioner, 'reset_available' )['confirmation'] );
	}

	public function test_sibling_recovery_supports_128_bit_directories_and_ignores_deny_stubs(): void {
		$current_128 = dirname( dirname( $this->candidate ) ) . '/' . str_repeat( '1', 32 ) . '/ran-booster-store.json';
		$sibling_128 = $this->recovery_store( str_repeat( '2', 32 ) );
		$base_dir    = dirname( dirname( $current_128 ) );
		$this->make_dir( dirname( $current_128 ) );
		$this->write_file( $base_dir . '/.htaccess', "Require all denied\n" );
		$this->write_file( $base_dir . '/index.php', "<?php\n// Silence is golden.\n" );
		$this->write_owned_config( $current_128 );

		$recovery = $this->assert_recovery_offer( $this->provisioner( $current_128, 'storage_file_missing' ), 'available' );
		self::assertSame( $sibling_128, $recovery['candidate_path'] );
	}

	public function test_non_writable_wp_config_returns_manual_required_with_checked_path_for_setup_and_adoption(): void {
		$provisioner = $this->provisioner();
		$this->set_mode( $this->config_path, 0444 );
		try {
			$setup = $provisioner->status();
			self::assert_result( $setup, SecretsStorageProvisioningResult::MANUAL_REQUIRED, 'wp_config_not_writable' );
			self::assertSame( $this->candidate, $setup->candidate_path() );
			self::assertFalse( $setup->can_provision_automatically() );
			self::assertFalse( $provisioner->probe_called );
			self::assertFalse( $provisioner->writer_called );
		} finally {
			$this->set_mode( $this->config_path, 0600 );
		}

		$old = $this->recovery_store( 'abcdef0123456789' );
		$this->write_owned_config( $this->candidate );
		$this->set_mode( $this->config_path, 0444 );
		try {
			$recovery = $this->assert_recovery_offer( $this->provisioner( $this->candidate, 'storage_file_missing' ), 'manual_required' );
			self::assertSame( $old, $recovery['candidate_path'] );
			self::assertNull( $recovery['token'] );
			self::assertStringContainsString( 'not writable', $recovery['message'] );

			// Unsafe or unfit recovery candidates remain blocked with a null path even when wp-config.php is read-only.
			$unsafe               = $this->provisioner( $this->candidate );
			$unsafe->force_unsafe = true;
			self::assertNull( $this->assert_recovery_offer( $unsafe, 'blocked' )['candidate_path'] );

			$unfit                           = $this->provisioner( $this->candidate );
			$unfit->recovery_credentials_fit = false;
			self::assertNull( $this->assert_recovery_offer( $unfit, 'blocked' )['candidate_path'] );

			// When wp-config.php cannot be identified at all, the message reflects that instead of claiming it is not writable.
			$unidentified           = $this->provisioner( $this->candidate, 'storage_file_missing' );
			$unidentified->included = array();
			$unidentified_recovery  = $this->assert_recovery_offer( $unidentified, 'manual_required' );
			self::assertSame( $old, $unidentified_recovery['candidate_path'] );
			self::assertStringContainsString( 'could not safely identify the wp-config.php', $unidentified_recovery['message'] );
			self::assertStringNotContainsString( 'not writable', $unidentified_recovery['message'] );
		} finally {
			$this->set_mode( $this->config_path, 0600 );
		}
	}

	public function test_custom_or_unverified_paths_refuse_reset_on_missing_file_or_missing_key_and_preserve_existing_state(): void {
		$manual_dir  = $this->root . '/manual-moved-secrets';
		$manual_file = $manual_dir . '/ran-booster-store.json';
		$this->make_dir( $manual_dir );
		$this->write_manual_config( $manual_dir );

		// 1. Operator-set manual path with existing key and no file at configured path (moved or mistyped).
		$provisioner = $this->orphaned_reset_provisioner( $manual_file );
		$status      = $provisioner->status();
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL, $status->path_source() );
		self::assertStringContainsString( 'no ran-booster-store.json file was found at the configured path', $status->message() );
		self::assertStringNotContainsString( 'empty credential store', $status->message() );
		$offer = $this->assert_reset_refused( $provisioner, 'storage_reset_refused', $status );
		self::assertStringContainsString( 'no encrypted file was found at this configured path', $offer['message'] );
		self::assertStringContainsString( 'moved or mistyped', $offer['message'] );

		// 2. Manual path that happens to match .ran-booster/<leaf> shape still refuses reset because provenance is manual.
		$this->make_dir( dirname( $this->candidate ) );
		$this->write_manual_config( dirname( $this->candidate ) );
		$manual_leaf        = $this->orphaned_reset_provisioner( $this->candidate );
		$manual_leaf_status = $manual_leaf->status();
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL, $manual_leaf_status->path_source() );
		$this->assert_reset_refused( $manual_leaf, 'storage_reset_refused', $manual_leaf_status );

		// 3. Unknown path provenance (e.g. unreadable or external wp-config) also refuses reset.
		$unknown           = $this->orphaned_reset_provisioner( $manual_file );
		$unknown->included = array();
		$unknown_status    = $unknown->status();
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN, $unknown_status->path_source() );
		$this->assert_reset_refused( $unknown, 'storage_reset_refused', $unknown_status );

		// 4. Custom path with existing ciphertext and missing database key also refuses destructive reset.
		$this->write_manual_config( $manual_dir );
		$this->seed_store_pair( $manual_file, create_dir: false );
		$this->assert_reset_refused( $this->orphaned_reset_provisioner( $manual_file, 'storage_key_missing', true ), check_ciphertext_candidates: true );
	}

	public function test_unreadable_database_key_preserves_state_without_offering_or_executing_reset(): void {
		$this->make_dir( dirname( $this->candidate ) );
		$this->write_owned_config( $this->candidate );

		$provisioner = $this->orphaned_reset_provisioner( $this->candidate, 'storage_key_unavailable' );
		$status      = $provisioner->status();
		self::assert_result( $status, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'storage_key_unavailable' );
		self::assertNull( $provisioner->recovery_state( $status ) );
		self::assertSame( 'storage_reset_state_changed', $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code() );
		self::assertSame( array(), $provisioner->reset_candidates );
		self::assertSame( array(), $provisioner->reset_ciphertext_candidates );
	}

	public function test_retained_or_edited_booster_marker_and_shadowing_define_refuse_reset(): void {
		// 1. Retained Booster marker with operator-edited path outside the site's automatic base (still matching .ran-booster/<leaf>).
		$moved_dir  = $this->root . '/moved/.ran-booster/0123456789abcdef';
		$moved_file = $moved_dir . '/ran-booster-store.json';
		$this->make_dir( $moved_dir );
		$this->write_owned_config( $moved_file );

		$moved        = $this->orphaned_reset_provisioner( $moved_file );
		$moved_status = $moved->status();
		self::assertSame( SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, $moved_status->path_source() );
		$this->assert_reset_refused( $moved, 'storage_reset_refused', $moved_status );

		// 2. Reformatted/edited Booster comment block pointing to the automatic path still refuses reset.
		$this->make_dir( dirname( $this->candidate ) );
		$this->write_file(
			$this->config_path,
			"<?php\n/* RAN Booster encrypted secrets storage. */\n"
			. sprintf( "define( \"RAN_BOOSTER_ENCRYPTED_SECRETS_DIR\", '%s' );\n", addcslashes( dirname( $this->candidate ), "\\'" ) )
		);
		$this->assert_reset_refused( $this->orphaned_reset_provisioner( $this->candidate ) );

		// 3. Unmodified Booster block accompanied by a second shadowing define refuses reset.
		$this->write_file(
			$this->config_path,
			"<?php\ndefine( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/custom/shadow' );\n/* RAN Booster encrypted secrets storage. */\n"
			. sprintf( "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '%s' );\n\n/* That's all, stop editing! Happy publishing. */\n", addcslashes( dirname( $this->candidate ), "\\'" ) )
		);
		$this->assert_reset_refused( $this->orphaned_reset_provisioner( $this->candidate ) );

		// 4. Real PrivateLocationCandidateResolver::automatic_storage_base() admits the site's deterministic base and refuses a moved base.
		$site_auto_leaf = $this->root . '/.ran-booster/0123456789abcdef';
		$site_auto_file = $site_auto_leaf . '/ran-booster-store.json';
		$this->make_dir( $site_auto_leaf );
		$this->write_owned_config( $site_auto_file, true );

		$real_base                          = $this->orphaned_reset_provisioner( $site_auto_file );
		$real_base->use_real_automatic_base = true;
		self::assertSame( SecretsStorageProvisioner::RESET_CONFIRMATION, $this->assert_recovery_offer( $real_base, 'reset_available' )['confirmation'] );

		// Moving that exact Booster block to a different parent base still fails the real deterministic base check.
		$this->write_owned_config( $moved_file, true );
		$real_moved                          = $this->orphaned_reset_provisioner( $moved_file );
		$real_moved->use_real_automatic_base = true;
		$this->assert_reset_refused( $real_moved );
	}

	private function make_dir( string $path, int $mode = 0700 ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable native directory topology for filesystem/security fixtures.
		self::assertTrue( mkdir( $path, $mode, true ) );
	}

	private function write_file( string $path, string $contents, ?int $mode = null ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $path, $contents ) );
		if ( null !== $mode ) {
			$this->set_mode( $path, $mode );
		}
	}

	private function set_mode( string $path, int $mode ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by private-path security assertions.
		self::assertTrue( chmod( $path, $mode ) );
	}

	private function read_file_bytes( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture bytes for boundary assertions without WordPress filesystem indirection.
		$bytes = file_get_contents( $path );
		self::assertIsString( $bytes );

		return $bytes;
	}

	private function delete_file( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable native filesystem entries owned by this fixture.
		self::assertTrue( unlink( $path ) );
	}

	private function write_manual_config( string $directory ): void {
		$this->write_file( $this->config_path, "<?php\ndefine( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', " . sprintf( "'%s'", addcslashes( $directory, "\\'" ) ) . " );\n" );
	}

	private function write_owned_config( string $store_path, bool $reset_config = false ): void {
		if ( $reset_config ) {
			$this->write_file( $this->config_path, "<?php\n/* That's all, stop editing! Happy publishing. */\n" );
		}
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $store_path );
	}

	private function seed_store_pair( string $path, string $ciphertext = 'encrypted-canary', bool $create_dir = true ): void {
		if ( $create_dir ) {
			$this->make_dir( dirname( $path ) );
		}
		$this->write_file( $path, $ciphertext, 0600 );
		$this->write_file( $path . '.lock', '', 0600 );
	}

	private function seed_lock_only_leaf( string $store_path, ?string $temp_file = null ): void {
		$this->make_dir( dirname( $store_path ) );
		$this->write_file( $store_path . '.lock', '', 0600 );
		if ( null !== $temp_file ) {
			$this->write_file( $temp_file, 'crashed-write', 0600 );
		}
	}

	private static function assert_result( SecretsStorageProvisioningResult $result, string $status, ?string $code = null, ?string $path_source = null ): void {
		self::assertSame( $status, $result->status() );
		if ( null !== $code ) {
			self::assertSame( $code, $result->code() );
		}
		if ( null !== $path_source ) {
			self::assertSame( $path_source, $result->path_source() );
		}
	}

	private function assert_mode_unusable( SecretsStorageProvisioningResult $result, string $code, string $observed, string $required, ?string $expected_path = null, ?string $label = null ): void {
		self::assertSame( $code, $result->code() );
		self::assertStringContainsString( $observed, $result->message() );
		self::assertStringContainsString( $required, $result->message() );
		if ( null !== $expected_path ) {
			self::assertSame( $expected_path, $result->candidate_path() );
		}
		if ( null !== $label ) {
			self::assertStringContainsString( $label, $result->message() );
		}
		self::assertStringNotContainsString( $this->root, $result->message() );
	}

	private function assert_throws_storage_unavailable( callable $callback, string $expected_reason ): void {
		$caught = null;
		try {
			$callback();
		} catch ( \Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof SecretsStorageUnavailable ) {
				throw $failure;
			}
			$caught = $failure;
		}
		self::assertInstanceOf( SecretsStorageUnavailable::class, $caught );
		self::assertSame( SecretsStorageUnavailable::class, $caught::class );
		self::assertSame( $expected_reason, $caught->reason() );
	}

	/** @return array{state: 'available'|'blocked'|'ambiguous'|'manual_required'|'reset_available', message: string, candidate_path: string|null, token: string|null, confirmation: string|null} */
	private function assert_recovery_offer( TestSecretsStorageProvisioner $provisioner, string $expected_state, ?SecretsStorageProvisioningResult $status = null ): array {
		$offer = $provisioner->recovery_state( $status ?? $provisioner->status() );
		self::assertIsArray( $offer );
		self::assertSame( $expected_state, $offer['state'] );

		return $offer;
	}

	/** @return array{state: 'available'|'blocked'|'ambiguous'|'manual_required'|'reset_available', message: string, candidate_path: string|null, token: string|null, confirmation: string|null} */
	private function assert_reset_refused( TestSecretsStorageProvisioner $provisioner, string $expected_code = 'storage_reset_refused', ?SecretsStorageProvisioningResult $status = null, bool $check_ciphertext_candidates = false ): array {
		$offer = $this->assert_recovery_offer( $provisioner, 'blocked', $status );
		self::assertNull( $offer['confirmation'] );
		$result = $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION );
		if ( 'storage_reset_refused' === $expected_code ) {
			self::assertSame( SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, $result->status() );
		}
		self::assertSame( $expected_code, $result->code() );
		self::assertSame( array(), $check_ciphertext_candidates ? $provisioner->reset_ciphertext_candidates : $provisioner->reset_candidates );

		return $offer;
	}

	private function orphaned_reset_provisioner( string $configured, string $reason = 'storage_file_missing', bool $ciphertext = false ): TestSecretsStorageProvisioner {
		return $this->provisioner(
			configured: $configured,
			health_failure_reason: $reason,
			orphaned_reset_available: ! $ciphertext,
			orphaned_ciphertext_reset_available: $ciphertext
		);
	}

	private function provisioner(
		string|false|null $configured = null,
		?string $health_failure_reason = null,
		bool $orphaned_reset_available = false,
		bool $orphaned_ciphertext_reset_available = false,
		?SecretsFile $secrets = null,
		?SiteKeyStore $key_store = null
	): TestSecretsStorageProvisioner {
		$provisioner                                      = new TestSecretsStorageProvisioner( $this->temporary_boundary, $secrets, $key_store );
		$provisioner->root                                = $this->wordpress_root;
		$provisioner->candidate                           = $this->candidate;
		$provisioner->included                            = array( $this->config_path );
		$provisioner->configured                          = $configured;
		$provisioner->health_failure_reason               = $health_failure_reason;
		$provisioner->orphaned_reset_available            = $orphaned_reset_available;
		$provisioner->orphaned_ciphertext_reset_available = $orphaned_ciphertext_reset_available;

		return $provisioner;
	}

	private function recovery_store( string $fingerprint ): string {
		$path = dirname( dirname( $this->candidate ) ) . '/' . $fingerprint . '/ran-booster-store.json';
		$this->seed_store_pair( $path, '{}' );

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
	public bool $use_real_managed_health             = false;
	public ?string $database_key_state               = null;
	public string $health_failure_message            = 'Fixture storage failure.';
	public ?string $health_failure_reason            = null;
	public bool $read_runtime_configuration          = false;
	public bool $document_root_missing               = false;
	public ?string $document_root_override           = null;
	public ?string $plugins_dir_override             = null;
	public bool $use_real_plugins_directory          = false;
	public bool $use_real_content_directory          = false;
	public ?int $effective_uid_override              = null;
	public bool $force_unsafe                        = false;
	public bool $unsafe_after_probe                  = false;
	public bool $recovery_authentication_fails       = false;
	public bool $recovery_credentials_fit            = true;
	public bool $orphaned_reset_available            = false;
	public bool $orphaned_ciphertext_reset_available = false;
	public bool $use_real_automatic_base             = false;
	public bool $retarget_refused                    = false;
	/** @var list<string> */
	public array $authenticated_candidates = array();
	/** @var list<string> */
	public array $reset_candidates = array();
	/** @var list<string> */
	public array $reset_ciphertext_candidates = array();
	/** @var list<array{directory:string,code:string,reason:string,component:string|null}> */
	public array $discarded_candidates = array();

	public function __construct( string $temporary_boundary, ?SecretsFile $secrets = null, ?SiteKeyStore $key_store = null ) {
		parent::__construct( new PrivateLocationCandidateResolver( $temporary_boundary ), secrets: $secrets, key_store: $key_store );
	}

	protected function expected_automatic_storage_base(): ?string {
		return $this->use_real_automatic_base ? parent::expected_automatic_storage_base() : dirname( dirname( $this->candidate ) );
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
	protected function validate_configured_candidate( string $candidate, bool $operator_configured = false, bool $verified_automatic = false ): bool {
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
		$this->maybe_fail_writer();
		parent::write_configuration( $config, $candidate, $replacement_attempted );
	}

	protected function retarget_configuration( string $config, string $current, string $replacement ): bool {
		if ( $this->retarget_refused ) {
			return false;
		}
		$this->maybe_fail_writer();
		return parent::retarget_configuration( $config, $current, $replacement );
	}

	private function maybe_fail_writer(): void {
		$this->writer_called = true;
		if ( null !== $this->writer_failure_code ) {
			// Test seam throws a stable fixture code and raw fixture text to prove raw text is not rendered.
			throw new WpConfigPathWriteException( $this->writer_failure_code, $this->writer_failure_message );
		}
	}

	protected function wordpress_root(): string {
		return $this->root;
	}

	protected function content_directory(): string {
		return $this->use_real_content_directory ? parent::content_directory() : $this->root . '/wp-content';
	}

	protected function plugin_directory(): string {
		return $this->root . '/wp-content/plugins/ran-booster';
	}

	#[\Override]
	protected function plugins_directory(): ?string {
		return $this->use_real_plugins_directory ? parent::plugins_directory() : ( $this->plugins_dir_override ?? $this->root . '/wp-content/plugins' );
	}

	#[\Override]
	protected function document_root(): ?string {
		return $this->document_root_missing ? null : ( $this->document_root_override ?? $this->root );
	}

	#[\Override]
	protected function effective_uid(): ?int {
		return $this->effective_uid_override ?? parent::effective_uid();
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
		return true;
	}

	protected function supported_local_platform(): bool {
		return $this->local_platform;
	}

	protected function managed_storage_healthy(): bool {
		if ( $this->use_real_managed_health ) {
			return parent::managed_storage_healthy();
		}
		if ( null !== $this->health_failure_reason ) {
			// Test-only fixed fixture message.
			throw new SecretsStorageUnavailable( $this->health_failure_message, $this->health_failure_reason );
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
