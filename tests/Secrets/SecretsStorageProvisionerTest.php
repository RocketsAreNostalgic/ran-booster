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
use RAN\Tests\Support\AssertsExceptions;

/**
 * Verifies encrypted secrets storage provisioning, provenance, validation, recovery, and reset flows.
 */
#[CoversClass( SecretsStorageProvisioner::class )]
#[CoversClass( SecretsStorageProvisioningResult::class )]
final class SecretsStorageProvisionerTest extends TestCase {
	use AssertsExceptions;

	private const string DEFAULT_WP_CONFIG = "<?php\n\ndefine( 'DB_NAME', 'example' );\n\n/* That's all, stop editing! Happy publishing. */\n";
	private const string BOOSTER_MARKER    = '/* RAN Booster encrypted secrets storage. */';

	private string $root;
	private string $wordpress_root;
	private string $config_path;
	private string $candidate;
	private string $temporary_boundary;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->set_translations();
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
	public function test_invalid_wordpress_directory_and_relative_secrets_constants_remain_unusable(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'ABSPATH', 123 );
		define( 'WP_CONTENT_DIR', false );

		$real = new SecretsStorageProvisioner( new PrivateLocationCandidateResolver( $this->temporary_boundary ) );
		self::assert_result( $real->status(), SecretsStorageProvisioningResult::UNSUPPORTED, 'local_posix_unavailable' );

		$manual = $this->root . '/manual-invalid-content-dir';
		$this->make_dir( $manual );
		$this->write_manual_config( $manual );
		$provisioner = $this->provisioner( $manual . '/ran-booster-store.json' );
		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::PATH_CONFIGURED );

		$provisioner->use_real_content_directory = true;
		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'configured_path_unsafe' );

		// Raw relative directory constants must be rejected identically by SecretsStorageProvisioner and SecretsFile.
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', 'relative/private' );
		$relative                             = $this->provisioner();
		$relative->read_runtime_configuration = true;
		$relative_status                      = $relative->status();

		self::assert_result( $relative_status, SecretsStorageProvisioningResult::MANUAL_REQUIRED, 'configured_path_invalid' );
		self::assertNull( $relative_status->candidate_path() );
		self::assertNull( ( new SecretsFile() )->path() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_runtime_directory_and_plugin_constants_and_deploy_owned_config_boundaries(): void {
		// Load shared-host filesystem shims before any RAN\Secrets code resolves lstat()/is_writable().
		require __DIR__ . '/fixtures/shared-host-functions.php';

		// 1. Symlinked WP_PLUGIN_DIR resolves its canonical boundary without breaking healthy automatic storage.
		$real_plugins = $this->root . '/real-plugins';
		$plugins_link = $this->root . '/plugins-link';
		$inside_real  = $real_plugins . '/.ran-booster/0123456789abcdef/ran-booster-store.json';
		$this->make_dir( dirname( $inside_real ) );
		self::assertTrue( symlink( $real_plugins, $plugins_link ) );
		$this->make_dir( dirname( $this->candidate ) );
		$this->write_owned_config( $this->candidate );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Model a symlinked WordPress WP_PLUGIN_DIR in this isolated process test.
		define( 'WP_PLUGIN_DIR', $plugins_link );

		$symlink                             = $this->provisioner( $this->candidate, document_root_missing: true );
		$symlink->use_real_plugins_directory = true;
		self::assert_result( $symlink->status(), SecretsStorageProvisioningResult::PATH_CONFIGURED, path_source: SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC );

		$this->write_owned_config( $inside_real, true );
		$symlink->configured = $inside_real;
		self::assertSame( 'configured_path_unsafe', $symlink->status()->code() );

		// 2. Valid RAN_BOOSTER_ENCRYPTED_SECRETS_DIR appends the managed filename in both consumers.
		$operator_dir = $this->root . '/operator-private';
		$this->make_dir( $operator_dir );
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $operator_dir );

		$runtime                             = $this->provisioner();
		$runtime->read_runtime_configuration = true;
		$runtime_status                      = $runtime->status();
		self::assert_result( $runtime_status, SecretsStorageProvisioningResult::PATH_CONFIGURED );
		self::assertSame( $operator_dir . '/ran-booster-store.json', $runtime_status->candidate_path() );
		self::assertSame( $operator_dir . '/ran-booster-store.json', ( new SecretsFile() )->path() );

		// 3. Safe deploy-owned operator wp-config.php works without DOCUMENT_ROOT.
		$deployed = $this->root . '/deployed-private';
		$this->make_dir( $deployed );
		$this->write_manual_config( $deployed );
		$GLOBALS['ran_booster_shared_host_stat'] = array(
			'path' => $this->config_path,
			'uid'  => posix_geteuid() + 10000,
			'gid'  => posix_getegid(),
		);
		try {
			$deploy = $this->provisioner( $deployed . '/ran-booster-store.json', document_root_missing: true );
			self::assert_result( $deploy->status(), SecretsStorageProvisioningResult::PATH_CONFIGURED, path_source: SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL );
			self::assertFalse( $deploy->writer_called );
		} finally {
			unset( $GLOBALS['ran_booster_shared_host_stat'] );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_wp_cli_config_provenance_without_and_with_locator(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Model the WordPress CLI bootstrap in this isolated test.
		define( 'WP_CLI', true );
		$attention   = SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION;
		$auto_source = SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC;
		$unknown_src = SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN;

		// Without a WP-CLI config locator, Booster never guesses wp-config.php for provenance.
		$this->make_dir( dirname( $this->candidate ) );
		self::assert_result( $this->provisioner( $this->candidate, document_root_missing: true )->status(), $attention, 'configured_path_unsafe', $unknown_src );

		require __DIR__ . '/fixtures/wp-cli-config-functions.php';
		$account     = $this->root . '/www/vhosts/example';
		$wordpress   = $account . '/httpdocs';
		$config_path = $wordpress . '/wp-config.php';
		$selected    = $this->root . '/cli-config.php';
		$private     = $account . '/operator-private';
		$this->make_dir( $wordpress . '/wp-content/plugins/ran-booster' );
		$this->make_dir( $private );
		$this->write_file( $config_path, self::DEFAULT_WP_CONFIG );

		$provisioner       = $this->provisioner( $private . '/ran-booster-store.json', document_root_missing: true );
		$provisioner->root = $wordpress;

		$manual        = "<?php\n" . $this->define_dir_statement( $private ) . "\n";
		$automatic     = "<?php\n" . self::BOOSTER_MARKER . "\n";
		$importer      = "<?php\nrequire __DIR__ . '/www/vhosts/example/httpdocs/wp-config.php';\n";
		$imported_auto = $automatic . substr( $manual, 6 );

		foreach ( array(
			'selected automatic with empty included'       => array( $automatic, self::DEFAULT_WP_CONFIG, $selected, array(), $auto_source, false ),
			'selected automatic overrides included config' => array( $automatic, self::DEFAULT_WP_CONFIG, $selected, array( $config_path ), $auto_source, false ),
			'selected manual overrides included automatic' => array( $manual, $automatic, $selected, array( $config_path ), SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL, true ),
			'selected importer hides included declaration' => array( $importer, $imported_auto, $selected, array( $config_path ), $unknown_src, false ),
			'selected direct automatic config'             => array( $importer, $imported_auto, $config_path, array(), $auto_source, false ),
			'selected ambiguous duplicate marker'          => array( $automatic . self::BOOSTER_MARKER . "\n", $imported_auto, $selected, array( $config_path ), $unknown_src, false ),
		) as $label => [$selected_bytes, $config_bytes, $locator, $included, $expected_source, $is_configured] ) {
			$this->write_file( $selected, $selected_bytes );
			$this->write_file( $config_path, $config_bytes );
			$GLOBALS['ran_booster_cli_selected_config'] = $locator;
			$provisioner->included                      = $included;
			self::assert_result(
				$provisioner->status(),
				$is_configured ? SecretsStorageProvisioningResult::PATH_CONFIGURED : $attention,
				$is_configured ? null : 'configured_path_unsafe',
				$expected_source,
				$label
			);
		}

		$provisioner->included = array( $config_path );
		foreach ( array(
			'locator false'     => false,
			'locator absent'    => $this->root . '/absent.php',
			'locator relative'  => 'relative.php',
			'locator traversal' => $selected . '/..',
		) as $label => $unverifiable ) {
			$GLOBALS['ran_booster_cli_selected_config'] = $unverifiable;
			self::assert_result( $provisioner->status(), $attention, 'configured_path_unsafe', $unknown_src, $label );
		}

		$GLOBALS['ran_booster_cli_selected_config'] = $selected;
		$provisioner->configured                    = null;
		$provisioner->included                      = array();
		self::assertSame( 'wp_config_unavailable', $provisioner->provision()->code() );
		self::assertFalse( $provisioner->writer_called );
	}

	public function test_read_only_status_and_provision_lifecycle_transition_to_configured(): void {
		$provisioner = $this->provisioner();
		$status      = $provisioner->status();

		self::assert_result( $status, SecretsStorageProvisioningResult::SETUP_AVAILABLE, 'setup_available' );
		self::assertSame( $this->candidate, $status->candidate_path() );
		self::assertTrue( $status->can_provision_automatically() );
		self::assertFalse( $provisioner->probe_called );
		self::assertFalse( $provisioner->writer_called );
		self::assertDirectoryDoesNotExist( dirname( $this->candidate ) );

		$pending = $provisioner->provision();
		self::assert_result( $pending, SecretsStorageProvisioningResult::PENDING_VERIFICATION );
		self::assertTrue( $pending->requires_next_request_verification() );
		self::assertTrue( $provisioner->probe_called );
		self::assertTrue( $provisioner->writer_called );
		self::assertDirectoryExists( dirname( $this->candidate ) );
		self::assertFileDoesNotExist( $this->candidate );
		self::assertStringContainsString( $this->define_dir_statement( dirname( $this->candidate ) ), $this->read_file_bytes( $this->config_path ) );

		$provisioner->configured = $this->candidate;
		$configured              = $provisioner->status();
		self::assert_result( $configured, SecretsStorageProvisioningResult::PATH_CONFIGURED, path_source: SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC );
		self::assertTrue( $configured->has_configured_path() );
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

	public function test_unconfigured_database_key_reset_enforces_configured_path_guard_and_allows_fresh_provisioning(): void {
		$confirm   = SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION;
		$key_store = new InMemorySiteKeyStore( 'unconfigured-db-key-reset' );
		$key_store->load_or_create();
		$sentinel        = $this->root . '/unrelated-site-file.txt';
		$configured_file = $this->root . '/configured-secrets/ran-booster-store.json';
		$this->write_file( $sentinel, 'preserve-me' );
		$this->make_dir( dirname( $configured_file ) );
		$this->write_file( $configured_file, 'keep-existing', 0600 );

		try {
			// Reset refuses while any configured secrets path exists, leaving both key and file intact.
			$configured = $this->provisioner( $configured_file, secrets: new SecretsFile( $configured_file, array(), null, $key_store ), key_store: $key_store );
			self::assertSame( 'storage_reset_refused', $configured->reset_unconfigured_database_key( $confirm )->code() );
			self::assertNotNull( $key_store->load( false ) );
			self::assertFileExists( $configured_file );

			// Unconfigured status detects the real site key through SecretsFile even without an injected SiteKeyStore.
			$secrets = new SecretsFile( null, array(), null, $key_store );
			self::assertSame( 'storage_key_present_without_path', $this->provisioner( secrets: $secrets )->status()->code() );

			$provisioner = $this->provisioner( secrets: $secrets, key_store: $key_store );
			$status      = $provisioner->status();
			self::assertSame( 'storage_key_present_without_path', $status->code() );
			$offer = $this->assert_recovery_offer( $provisioner, 'reset_available', $status );
			self::assertNull( $offer['candidate_path'] );
			self::assertNull( $offer['token'] );
			self::assertSame( $confirm, $offer['confirmation'] );

			$invalid = $provisioner->reset_unconfigured_database_key( 'RESET STORAGE' );
			self::assertSame( 'storage_reset_request_invalid', $invalid->code() );
			self::assertNotNull( $key_store->load( false ) );
			self::assertSame( 'reset_available', $provisioner->recovery_state( $invalid )['state'] ?? null );

			self::assertSame( 'storage_reset', $provisioner->reset_unconfigured_database_key( $confirm )->code() );
			self::assertNull( $key_store->load( false ) );
			self::assertFalse( $provisioner->probe_called );
			self::assertFalse( $provisioner->writer_called );
			self::assertFileExists( $sentinel );
			self::assertFileExists( $configured_file );

			self::assertSame( 'storage_reset_state_changed', $provisioner->reset_unconfigured_database_key( $confirm )->code() );
			self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::SETUP_AVAILABLE );
			self::assertSame( 'pending_verification', $provisioner->provision()->code() );
		} finally {
			InMemorySiteKeyStore::reset( 'unconfigured-db-key-reset' );
		}
	}

	public function test_unconfigured_database_key_reset_default_wiring_handles_zero_row_race_and_succeeds_without_injected_key_store(): void {
		$confirm       = SecretsStorageProvisioner::RESET_DATABASE_KEY_CONFIRMATION;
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

		$this->set_wpdb( $fake_wpdb );
		try {
			( new SiteKeyStore() )->load_or_create();
			$provisioner = $this->provisioner( secrets: new SecretsFile( null, array() ) );
			self::assertSame( 'storage_key_present_without_path', $provisioner->status()->code() );

			// A zero-row DELETE race fails closed and preserves the retry offer without requiring reload.
			$fake_wpdb->fail_delete = true;
			$failed                 = $provisioner->reset_unconfigured_database_key( $confirm );
			self::assertSame( 'storage_reset_failed', $failed->code() );
			self::assertNotNull( $fake_wpdb->row );
			self::assertSame( $confirm, $this->assert_recovery_offer( $provisioner, 'reset_available', $failed )['confirmation'] );

			// Retry succeeds via default SiteKeyStore wiring and leaves storage ready to provision.
			$fake_wpdb->fail_delete = false;
			self::assertSame( 'storage_reset', $provisioner->reset_unconfigured_database_key( $confirm )->code() );
			self::assertNull( $fake_wpdb->row );
			self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::SETUP_AVAILABLE );
		} finally {
			$this->set_wpdb( $previous_wpdb );
		}
	}

	public function test_localizes_factory_status_and_pending_messages_without_changing_codes_or_paths(): void {
		$this->set_translations(
			array(
				'Credentials and secure storage are only needed for private repositories or Push-to-Deploy.' => 'Stockage sécurisé prêt.',
				'WordPress must reload before the encrypted secrets path can be trusted.' => 'WordPress doit recharger.',
				'Encrypted secrets storage is incomplete, unreadable or could not be authenticated.' => 'Stockage chiffré incomplet.',
			)
		);
		$provisioner = $this->provisioner();
		$status      = $provisioner->status();
		$pending     = $provisioner->provision();

		self::assertSame( 'Stockage sécurisé prêt.', $status->message() );
		self::assertSame( 'setup_available', $status->code() );
		self::assertSame( $this->candidate, $status->candidate_path() );
		self::assertSame( 'WordPress doit recharger.', $pending->message() );
		self::assertSame( 'pending_verification', $pending->code() );
		self::assertSame( $this->candidate, $pending->candidate_path() );
		self::assertSame( 'Stockage chiffré incomplet.', SecretsStorageProvisioningResult::storage_needs_attention( $this->candidate, SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC )->message() );
	}

	public function test_configured_path_diagnoses_missing_and_unsafe_directory_file_and_lock_in_english_and_translation(): void {
		$directory    = $this->root . '/manual-storage-diagnostics';
		$file         = $directory . '/ran-booster-store.json';
		$lock         = $file . '.lock';
		$provisioner  = $this->provisioner( $file );
		$translations = array(
			"Configured secrets storage item\004directory" => 'répertoire',
			"Configured secrets storage item\004file"      => 'fichier',
			"Configured secrets storage item\004lock file" => 'fichier verrou',
			'The configured secrets %1$s uses mode %2$04o; mode %3$04o is required.' => 'Le secret %1$s utilise le mode %2$04o ; le mode %3$04o est requis.',
		);
		$check_mode   = function ( string $code, string $observed, string $required, string $label ) use ( $provisioner, $file, $translations ): void {
			$this->set_translations();
			$this->assert_mode_unusable( $provisioner->status(), $code, $observed, $required, $file );
			$this->set_translations( $translations );
			$this->assert_mode_unusable( $provisioner->status(), $code, $observed, $required, $file, $label );
		};

		$missing_dir = $provisioner->status();
		self::assertSame( 'storage_directory_unavailable', $missing_dir->code() );
		self::assertStringContainsString( 'execute/traverse', $missing_dir->message() );

		$this->make_dir( $directory, 0755 );
		$check_mode( 'storage_directory_unusable', '0755', '0700', 'répertoire' );

		$this->set_mode( $directory, 0700 );
		$this->write_file( $file, '{}', 0644 );
		$check_mode( 'storage_file_unusable', '0644', '0600', 'fichier' );

		$this->set_mode( $file, 0600 );
		$this->set_translations();
		$missing_lock = $provisioner->status();
		self::assertSame( 'storage_lock_missing', $missing_lock->code() );
		self::assertStringContainsString( 'matching lock file is missing', $missing_lock->message() );

		$this->write_file( $lock, '', 0644 );
		$check_mode( 'storage_lock_unusable', '0644', '0600', 'fichier verrou' );

		$this->set_mode( $lock, 0600 );
		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::PATH_CONFIGURED );
	}

	public function test_localizes_mode_ownership_readability_and_writability_issues(): void {
		$this->set_translations(
			array(
				"Configured secrets storage item\004directory" => 'répertoire',
				'The configured secrets %1$s uses mode %2$04o; mode %3$04o is required.' => 'Mode : %1$s, %2$04o au lieu de %3$04o.',
				'The configured secrets %s is not owned by the PHP process user.' => 'Propriétaire PHP incorrect : %s.',
				'The configured secrets %s is not readable by PHP.' => 'PHP ne peut pas lire : %s.',
				'The configured secrets %s is not writable by PHP.' => 'PHP ne peut pas écrire : %s.',
			)
		);
		$directory = $this->root . '/localized-access-issues';
		$this->make_dir( $directory, 0000 );
		try {
			$provisioner                         = $this->provisioner( $directory . '/ran-booster-store.json' );
			$provisioner->effective_uid_override = -1;
			$result                              = $provisioner->status();

			$expected = array( 'Mode : répertoire, 0000 au lieu de 0700.', 'Propriétaire PHP incorrect : répertoire.' );
			if ( ! is_readable( $directory ) ) {
				$expected[] = 'PHP ne peut pas lire : répertoire.';
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Guard privilege-dependent 0000 write checks when PHPUnit runs as root.
			if ( ! is_writable( $directory ) ) {
				$expected[] = 'PHP ne peut pas écrire : répertoire.';
			}
			if ( ! function_exists( 'posix_geteuid' ) || 0 !== posix_geteuid() ) {
				self::assertCount( 4, $expected );
			}

			self::assertSame( 'storage_directory_unusable', $result->code() );
			self::assertSame( implode( ' ', $expected ), $result->message() );
			self::assertSame( 'ownership_mismatch', $result->diagnostic_details()['cause_code'] ?? null );
			self::assertSame( 'directory', $result->diagnostic_details()['item'] ?? null );
		} finally {
			$this->set_mode( $directory, 0700 );
		}
	}

	#[DataProvider( 'managed_storage_diagnostic_cases' )]
	public function test_managed_storage_diagnostic_branches_verify_english_and_translated_routing(
		string $reason,
		string $expected_code,
		string $source_message,
		string $failure_message = 'Fixture storage failure.'
	): void {
		$directory = $this->root . '/translated-managed-diagnostics';
		$this->make_dir( $directory );
		$provisioner                         = $this->provisioner( $directory . '/ran-booster-store.json', $reason );
		$provisioner->health_failure_message = $failure_message;

		$english = $provisioner->status();
		self::assert_result( $english, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, $expected_code, label: $failure_message );
		self::assertSame( $provisioner->configured, $english->candidate_path(), $failure_message );
		self::assertSame( $source_message, $english->message(), $failure_message );
		self::assertStringNotContainsString( $this->root, $english->message(), $failure_message );

		$this->set_translations( array( $source_message => 'Diagnostic traduit : ' . $expected_code ) );
		$translated = $provisioner->status();
		self::assert_result( $translated, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, $expected_code, label: $failure_message );
		self::assertSame( $provisioner->configured, $translated->candidate_path(), $failure_message );
		self::assertSame( 'Diagnostic traduit : ' . $expected_code, $translated->message(), $failure_message );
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

	public function test_provision_leaf_cleanup_on_definitive_race_and_uncertain_failures(): void {
		// 1. Definitive wp-config failure removes the empty leaf, preserves .htaccess, and allows retry.
		$original = $this->read_file_bytes( $this->config_path );
		$this->write_file( $this->config_path, "<?php\n" );
		self::assertSame( 'marker_invalid', $this->provisioner()->provision()->code() );
		self::assertDirectoryDoesNotExist( dirname( $this->candidate ) );
		self::assertFileExists( dirname( $this->candidate, 2 ) . '/.htaccess' );

		$this->write_file( $this->config_path, $original );
		self::assertTrue( $this->provisioner()->provision()->requires_next_request_verification() );
		self::assertDirectoryExists( dirname( $this->candidate ) );

		// 2. Losing concurrent request retires only its own leaf and leaves the winner intact.
		$loser            = $this->provisioner();
		$loser->candidate = dirname( $this->candidate, 2 ) . '/fedcba9876543210/ran-booster-store.json';
		self::assertSame( 'constant_exists', $loser->provision()->code() );
		self::assertDirectoryDoesNotExist( dirname( $loser->candidate ) );
		self::assertDirectoryExists( dirname( $this->candidate ) );
		self::assertTrue( ( new WpConfigSecretsPathWriter() )->has_owned_definition( $this->config_path, $this->candidate ) );

		// 3. Uncertain replacement leaves its leaf directory in place for inspection.
		$this->write_file( $this->config_path, $original );
		$uncertain                      = $this->provisioner();
		$uncertain->candidate           = dirname( $this->candidate, 2 ) . '/1122334455667788/ran-booster-store.json';
		$uncertain->writer_failure_code = 'replacement_readback_failed';
		self::assertSame( 'replacement_readback_failed', $uncertain->provision()->code() );
		self::assertDirectoryExists( dirname( $uncertain->candidate ) );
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

	#[DataProvider( 'manual_override_acceptance_cases' )]
	public function test_manual_override_is_accepted_without_automatic_eligibility_or_candidate_discovery(
		bool $local_platform,
		bool $resolver_throws,
		bool $document_root_missing
	): void {
		$manual = $this->root . '/manual';
		$this->make_dir( $manual );
		$this->write_manual_config( $manual );
		$provisioner                  = $this->provisioner( $manual . '/ran-booster-store.json', document_root_missing: $document_root_missing );
		$provisioner->local_platform  = $local_platform;
		$provisioner->resolver_throws = $resolver_throws;

		$result = $provisioner->status();
		self::assert_result( $result, SecretsStorageProvisioningResult::PATH_CONFIGURED, path_source: SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL );
		self::assertSame( $manual . '/ran-booster-store.json', $result->candidate_path() );
		self::assertFalse( $provisioner->resolver_called );
		self::assertFalse( $provisioner->probe_called );
		self::assertFalse( $provisioner->writer_called );
	}

	/** @return iterable<string, array{bool, bool, bool}> */
	public static function manual_override_acceptance_cases(): iterable {
		yield 'standard manual override' => array( true, false, false );
		yield 'non-local platform manual override' => array( false, false, false );
		yield 'manual override without document root or resolver' => array( true, true, true );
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

	public function test_automatic_configured_path_validates_without_document_root(): void {
		$this->make_dir( dirname( $this->candidate ) );
		$this->write_owned_config( $this->candidate );

		self::assert_result(
			$this->provisioner( $this->candidate, document_root_missing: true )->status(),
			SecretsStorageProvisioningResult::PATH_CONFIGURED,
			path_source: SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC
		);
	}

	#[DataProvider( 'unsafe_configured_path_cases' )]
	public function test_unsafe_configured_paths_are_rejected_with_expected_provenance(
		string $relative_path,
		string $config_kind,
		bool $document_root_missing,
		?string $plugins_dir_relative,
		string $expected_source,
		?string $expected_message_fragment
	): void {
		$configured = $this->root . $relative_path;
		if ( null !== $plugins_dir_relative || 'legacy_marker' === $config_kind ) {
			$this->make_dir( dirname( $configured ) );
		}
		$this->write_config_variant( $config_kind, $configured );

		$provisioner                       = $this->provisioner( $configured, document_root_missing: $document_root_missing );
		$provisioner->plugins_dir_override = null === $plugins_dir_relative ? null : $this->root . $plugins_dir_relative;

		$status = $provisioner->status();
		self::assert_result( $status, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'configured_path_unsafe', $expected_source );
		self::assertSame( $configured, $status->candidate_path() );
		self::assertFalse( $provisioner->resolver_called );
		if ( null !== $expected_message_fragment ) {
			self::assertStringContainsString( $expected_message_fragment, $status->message() );
		}
	}

	/** @return iterable<string, array{string, string, bool, ?string, string, ?string}> */
	public static function unsafe_configured_path_cases(): iterable {
		yield 'manual inside WordPress root' => array( '/wordpress/ran-booster-store.json', 'manual', false, null, SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL, 'manual storage instructions' );
		yield 'automatic inside WordPress root' => array( '/wordpress/private/ran-booster-store.json', 'owned', false, null, SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, null );
		yield 'automatic inside WordPress root without document root' => array( '/wordpress/.ran-booster/0123456789abcdef/ran-booster-store.json', 'owned', true, null, SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, null );
		yield 'automatic inside relocated plugins without document root' => array( '/shared-plugins/.ran-booster/0123456789abcdef/ran-booster-store.json', 'owned', true, '/shared-plugins', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, null );
		yield 'leftover marker with different constant without document root' => array( '/private/.ran-booster/fedcba9876543210/ran-booster-store.json', 'legacy_marker', true, null, SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC, null );
		yield 'ambiguous double marker without document root' => array( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json', 'ambiguous_marker', true, null, SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN, null );
	}

	public function test_unreadable_config_provenance_cannot_grant_the_operator_exception(): void {
		$provisioner = $this->provisioner( $this->candidate, document_root_missing: true );
		$this->set_mode( $this->config_path, 0000 );
		try {
			self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'configured_path_unsafe', SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN );
		} finally {
			$this->set_mode( $this->config_path, 0600 );
		}
	}

	public function test_booster_owned_and_reformatted_markers_reject_unknown_mapping_without_granting_reset_or_custody(): void {
		$writer = new WpConfigSecretsPathWriter();
		$this->write_owned_config( $this->candidate );
		$owned                         = $this->provisioner( $this->candidate, orphaned_reset_available: true );
		$owned->document_root_override = $this->wordpress_root . '/wp-content';
		$owned_status                  = $owned->status();

		self::assert_result( $owned_status, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'configured_path_unsafe', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC );
		self::assertStringContainsString( 'manual storage instructions', $owned_status->message() );
		self::assertNull( $owned->recovery_state( $owned_status ) );
		self::assertSame( 'storage_reset_state_changed', $owned->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code() );
		self::assertTrue( $writer->has_owned_definition( $this->config_path, $this->candidate ) );

		$reformatted = "<?php\n/** RAN Booster encrypted\n * secrets storage. */\n"
			. 'define( "RAN_BOOSTER_ENCRYPTED_SECRETS_DIR", ' . $this->quote_php_string( dirname( $this->candidate ) ) . " );\n";
		$this->write_file( $this->config_path, $reformatted );
		$reformatted_status = $owned->status();

		self::assert_result( $reformatted_status, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'configured_path_unsafe', SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC );
		self::assertNull( $owned->recovery_state( $reformatted_status ) );
		self::assertFalse( $writer->assert_owned_definition_removable( $this->config_path, $this->candidate ) );
		self::assertFalse( $writer->remove_owned_definition( $this->config_path, $this->candidate ) );
		self::assertFalse( $writer->retarget_owned_definition( $this->config_path, $this->candidate, $this->root . '/other/ran-booster-store.json' ) );
		self::assertSame( $reformatted, $this->read_file_bytes( $this->config_path ) );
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
		$this->write_file( $this->config_path, str_replace( '@directory', $this->quote_php_string( $private ), $config_template ) );

		$provisioner = $this->provisioner( $private . '/ran-booster-store.json' );
		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::PATH_CONFIGURED, path_source: SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN );

		$provisioner->local_platform = false;
		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::PATH_CONFIGURED, path_source: SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN );
		$provisioner->local_platform = true;

		$provisioner->document_root_missing = true;
		$cron_status                        = $provisioner->status();
		self::assert_result( $cron_status, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'configured_path_unsafe', SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN );
		self::assertSame( 'automatic_context_unavailable', $cron_status->diagnostic_details()['rule_code'] ?? null );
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

	public function test_parent_configuration_uses_the_core_fallback_rule(): void {
		$this->delete_file( $this->config_path );
		$parent_config = $this->root . '/wp-config.php';
		$this->write_file( $parent_config, self::DEFAULT_WP_CONFIG, 0600 );
		$provisioner = $this->provisioner( included: array( $parent_config ) );

		self::assert_result( $provisioner->status(), SecretsStorageProvisioningResult::SETUP_AVAILABLE );

		$this->write_file( $this->root . '/wp-settings.php', "<?php\n" );
		self::assertSame( 'wp_config_unavailable', $provisioner->status()->code() );
	}

	#[DataProvider( 'provisioning_gate_failure_cases' )]
	public function test_provisioning_gate_failures_stop_before_wp_config_mutation(
		string $gate,
		bool $invoke_provision,
		string $expected_status,
		string $expected_code,
		bool $expected_resolver_called,
		bool $expected_probe_called
	): void {
		$provisioner = $this->provisioner();
		if ( 'multisite' === $gate ) {
			$provisioner->multisite = true;
		} elseif ( 'multiple_wp_configs' === $gate ) {
			$other = $this->root . '/other/wp-config.php';
			$this->make_dir( dirname( $other ) );
			$this->write_file( $other, "<?php\n" );
			$provisioner->included = array( $this->config_path, $other );
		} elseif ( 'location_unavailable' === $gate ) {
			$provisioner->resolver_fails       = true;
			$provisioner->discarded_candidates = array(
				array(
					'directory' => $this->root . '/account/.ran-booster/0123456789abcdef',
					'code'      => 'php_accessible_group_writable_ancestor',
					'reason'    => 'The host ancestor is writable by the PHP group.',
					'component' => $this->root,
				),
			);
		} elseif ( 'probe_failed' === $gate ) {
			$provisioner->probe_fails = true;
		} else {
			$provisioner->unsafe_after_probe = true;
		}

		$result = $invoke_provision ? $provisioner->provision() : $provisioner->status();
		self::assert_result( $result, $expected_status, $expected_code );
		self::assertSame( $expected_resolver_called, $provisioner->resolver_called );
		self::assertSame( $expected_probe_called, $provisioner->probe_called );
		self::assertFalse( $provisioner->writer_called );
		self::assertStringNotContainsString( $this->root, $result->message() );
		self::assertSame( $provisioner->discarded_candidates, $result->discarded_candidates() );
		self::assertStringNotContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $this->read_file_bytes( $this->config_path ) );
	}

	/** @return iterable<string, array{string, bool, string, string, bool, bool}> */
	public static function provisioning_gate_failure_cases(): iterable {
		yield 'multisite unsupported' => array( 'multisite', false, SecretsStorageProvisioningResult::UNSUPPORTED, 'multisite_unsupported', false, false );
		yield 'multiple included wp-config files' => array( 'multiple_wp_configs', false, SecretsStorageProvisioningResult::MANUAL_REQUIRED, 'wp_config_unavailable', true, false );
		yield 'location unavailable retains discarded diagnostics' => array( 'location_unavailable', false, SecretsStorageProvisioningResult::MANUAL_REQUIRED, 'location_unavailable', true, false );
		yield 'probe failure stops before writer' => array( 'probe_failed', true, SecretsStorageProvisioningResult::MANUAL_REQUIRED, 'filesystem_probe_failed', true, true );
		yield 'revalidation after probe stops before writer' => array( 'unsafe_after_probe', true, SecretsStorageProvisioningResult::MANUAL_REQUIRED, 'candidate_path_unsafe', true, true );
	}

	#[DataProvider( 'wp_config_write_failure_cases' )]
	public function test_writer_failure_is_reduced_to_its_stable_code_and_translated_display_message( string $reason, string $source_message ): void {
		$this->set_translations( array( $source_message => 'Translated writer failure: ' . $reason ) );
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

	public function test_sibling_recovery_adoption_handles_refusal_writer_failure_and_superseded_leaf_cleanup(): void {
		$old       = $this->recovery_store( 'abcdef0123456789' );
		$temp_file = dirname( $this->candidate ) . '/.ran-booster-0123456789abcdef01234567';
		$this->seed_lock_only_leaf( $this->candidate, $temp_file );
		$this->write_owned_config( $this->candidate );

		$prepare = function ( string $current ) use ( $old ): array {
			$provisioner = $this->provisioner( $current, 'storage_file_missing' );
			$status      = $provisioner->status();
			self::assert_result( $status, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION );
			$recovery = $this->assert_recovery_offer( $provisioner, 'available', $status );
			self::assertSame( $old, $recovery['candidate_path'] );
			self::assertMatchesRegularExpression( '/\A[a-f0-9]{64}\z/D', (string) $recovery['token'] );

			return array( $provisioner, (string) $recovery['token'] );
		};

		// 1. Retarget refusal requires attention and leaves wp-config.php and the superseded leaf intact.
		$before_config                         = $this->read_file_bytes( $this->config_path );
		[ $refused_provisioner, $refused_tok ] = $prepare( $this->candidate );
		$refused_provisioner->retarget_refused = true;
		$refused                               = $refused_provisioner->adopt_recovery( $refused_tok );
		self::assert_result( $refused, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, 'wp_config_verification_unavailable' );
		self::assertFalse( $refused->requires_next_request_verification() );
		self::assertSame( $before_config, $this->read_file_bytes( $this->config_path ) );
		self::assertSame( array( $old, $old ), $refused_provisioner->authenticated_candidates );
		self::assertDirectoryExists( dirname( $this->candidate ) );
		self::assertFileExists( $this->candidate . '.lock' );
		self::assertFileExists( $temp_file );

		// 2. Writer failure uses the translated display boundary and strips raw writer text.
		$this->set_translations( array( 'The WordPress configuration changed before it could be edited.' => 'Configuration changed translation.' ) );
		[ $writer_provisioner, $writer_tok ]        = $prepare( $this->candidate );
		$writer_provisioner->writer_failure_code    = 'config_changed';
		$writer_provisioner->writer_failure_message = 'Raw recovery writer canary: /private/leaked/wp-config.php';
		$failed                                     = $writer_provisioner->adopt_recovery( $writer_tok );
		self::assertSame( 'config_changed', $failed->code() );
		self::assertSame( 'Configuration changed translation.', $failed->message() );
		self::assertStringNotContainsString( 'Raw recovery writer canary', $failed->message() );
		self::assertSame( $this->candidate, $failed->candidate_path() );
		self::assertSame( array( $old, $old ), $writer_provisioner->authenticated_candidates );

		// 3. Retrying on the same instance after refusal retargets wp-config.php and removes the superseded leaf, lock, and crash temp file.
		$refused_provisioner->retarget_refused         = false;
		$refused_provisioner->authenticated_candidates = array();
		self::assertTrue( $refused_provisioner->adopt_recovery( $refused_tok )->requires_next_request_verification() );
		$after_config = $this->read_file_bytes( $this->config_path );
		self::assertStringContainsString( dirname( $old ), $after_config );
		self::assertStringNotContainsString( dirname( $this->candidate ), $after_config );
		self::assertSame( array( $old ), $refused_provisioner->authenticated_candidates );
		self::assertDirectoryDoesNotExist( dirname( $this->candidate ) );
		self::assertFileExists( $old );
		self::assertFileExists( $old . '.lock' );
		self::assertDirectoryExists( dirname( dirname( $old ) ) );

		// 4. Unrelated files inside a superseded automatic leaf are never deleted and keep the leaf directory in place.
		$second_superseded = dirname( dirname( $this->candidate ) ) . '/1122334455667788/ran-booster-store.json';
		$keep_file         = dirname( $second_superseded ) . '/operator-keep.txt';
		$second_temp       = dirname( $second_superseded ) . '/.ran-booster-fedcba9876543210fedcba98';
		$this->make_dir( dirname( $second_superseded ) );
		$this->write_file( $keep_file, 'keep-me' );
		$this->write_file( $second_temp, 'crashed-write', 0600 );
		$this->write_owned_config( $second_superseded, true );

		[ $second, $second_tok ] = $prepare( $second_superseded );
		self::assertTrue( $second->adopt_recovery( $second_tok )->requires_next_request_verification() );
		self::assertFileDoesNotExist( $second_temp );
		self::assertFileExists( $keep_file );
		self::assertDirectoryExists( dirname( $second_superseded ) );
	}

	#[DataProvider( 'sibling_recovery_discovery_cases' )]
	public function test_sibling_recovery_discovers_and_adopts_candidates_across_absent_locks_128_bit_leaves_and_deny_stubs(
		string $current_leaf,
		string $sibling_leaf,
		string $current_leaf_state,
		bool $seed_deny_stubs
	): void {
		$base_dir = dirname( dirname( $this->candidate ) );
		$current  = $base_dir . '/' . $current_leaf . '/ran-booster-store.json';
		$sibling  = $this->recovery_store( $sibling_leaf );
		if ( 'lock_only' === $current_leaf_state ) {
			$this->seed_lock_only_leaf( $current );
		} elseif ( 'empty_dir' === $current_leaf_state ) {
			$this->make_dir( dirname( $current ) );
		} else {
			self::assertDirectoryDoesNotExist( dirname( $current ) );
		}
		if ( $seed_deny_stubs ) {
			$this->write_file( $base_dir . '/.htaccess', "Require all denied\n" );
			$this->write_file( $base_dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		$this->write_owned_config( $current );

		$provisioner = $this->provisioner( $current, 'storage_file_missing' );
		$recovery    = $this->assert_recovery_offer( $provisioner, 'available' );
		self::assertSame( $sibling, $recovery['candidate_path'] );
		self::assertMatchesRegularExpression( '/\A[a-f0-9]{64}\z/D', (string) $recovery['token'] );

		self::assertTrue( $provisioner->adopt_recovery( (string) $recovery['token'] )->requires_next_request_verification() );
		$after_config = $this->read_file_bytes( $this->config_path );
		self::assertStringContainsString( dirname( $sibling ), $after_config );
		self::assertStringNotContainsString( dirname( $current ), $after_config );
		self::assertDirectoryDoesNotExist( dirname( $current ) );
		self::assertFileExists( $sibling );
	}

	/** @return iterable<string, array{string, string, string, bool}> */
	public static function sibling_recovery_discovery_cases(): iterable {
		yield 'absent current leaf' => array( '0123456789abcdef', 'abcdef0123456789', 'absent', false );
		yield 'existing managed lock does not hide sibling' => array( '0123456789abcdef', 'abcdef0123456789', 'lock_only', false );
		yield '128-bit leaf ignores deny stubs' => array( str_repeat( '1', 32 ), str_repeat( '2', 32 ), 'empty_dir', true );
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

	public function test_vacated_automatic_leaf_cleanup_locks_target_leaf_and_preserves_ciphertext_or_untrusted_locks(): void {
		$base    = dirname( dirname( $this->candidate ) );
		$adopted = $this->recovery_store( 'abcdef0123456789' );
		$leaf    = static fn ( string $id ): string => $base . '/' . $id . '/ran-booster-store.json';

		// 1. Target leaf LOCK_EX must be held before any temporary file or lock is unlinked.
		$locked_store = $leaf( '2233445566778899' );
		$locked_temp  = dirname( $locked_store ) . '/.ran-booster-0123456789abcdef01234567';
		$this->seed_lock_only_leaf( $locked_store, $locked_temp );
		$lock_held_during_temp_unlink = false;
		EncryptedSecretsStore::cleanup_vacated_automatic_leaf(
			$locked_store,
			$adopted,
			$base,
			function ( string $target ) use ( $locked_temp, $locked_store, &$lock_held_during_temp_unlink ): bool {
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
				return $this->unlink_path( $target );
			}
		);
		self::assertTrue( $lock_held_during_temp_unlink );
		self::assertDirectoryDoesNotExist( dirname( $locked_store ) );

		// 2. A vacated leaf that still has ciphertext must keep both ciphertext and lock untouched.
		$live_store = $leaf( '33445566778899aa' );
		$this->seed_store_pair( $live_store, 'ciphertext' );
		EncryptedSecretsStore::cleanup_vacated_automatic_leaf( $live_store, $adopted, $base );
		self::assertFileExists( $live_store );
		self::assertFileExists( $live_store . '.lock' );

		// 3. An untrusted non-0600 existing lock must not be chmodded or deleted.
		$untrusted_store = $leaf( '445566778899aabb' );
		$this->make_dir( dirname( $untrusted_store ) );
		$this->write_file( $untrusted_store . '.lock', '', 0660 );
		$failure = self::assert_throws_exact(
			SecretsStorageUnavailable::class,
			static fn () => EncryptedSecretsStore::cleanup_vacated_automatic_leaf( $untrusted_store, $adopted, $base )
		);
		self::assertSame( SecretsStorageUnavailable::REASON_LOCK_UNUSABLE, $failure->reason() );
		self::assertFileExists( $untrusted_store . '.lock' );
		clearstatcache( true, $untrusted_store . '.lock' );
		self::assertSame( 0660, fileperms( $untrusted_store . '.lock' ) & 0777 );

		// 4. An absent superseded leaf returns cleanly with zero PHP warnings.
		EncryptedSecretsStore::cleanup_vacated_automatic_leaf( $leaf( '5566778899aabbcc' ), $adopted, $base );

		// 5. A failed temporary-file unlink preserves both lock and vacated leaf directory for retry.
		$blocked_store = $leaf( '66778899aabbccdd' );
		$blocked_temp  = dirname( $blocked_store ) . '/.ran-booster-fedcba9876543210fedcba98';
		$this->seed_lock_only_leaf( $blocked_store, $blocked_temp );
		EncryptedSecretsStore::cleanup_vacated_automatic_leaf(
			$blocked_store,
			$adopted,
			$base,
			fn ( string $target ): bool => $target !== $blocked_temp && $this->unlink_path( $target )
		);
		self::assertFileExists( $blocked_temp );
		self::assertFileExists( $blocked_store . '.lock' );
		self::assertDirectoryExists( dirname( $blocked_store ) );
	}

	#[DataProvider( 'explicit_orphaned_reset_cases' )]
	public function test_explicit_reset_handles_orphaned_key_and_ciphertext_with_typed_confirmation( bool $ciphertext, string $reason, string $expected_offer_fragment ): void {
		if ( ! $ciphertext ) {
			$this->set_translations(
				array(
					'Booster found a database encryption key, but no matching encrypted file was found at the configured path. Restore the matching file if possible, or explicitly reset storage to delete the database encryption key; any matching encrypted file elsewhere will become permanently unreadable.' => 'Clé de stockage orpheline.',
					'Incomplete credential storage was reset. Booster will initialize fresh encrypted storage when you next save or import a credential.' => 'Stockage réinitialisé.',
				)
			);
		}
		$this->seed_leaf( $this->candidate, $ciphertext );
		$this->write_owned_config( $this->candidate );
		$provisioner = $this->orphaned_reset_provisioner( $this->candidate, $reason, $ciphertext );

		$offer = $this->assert_recovery_offer( $provisioner, 'reset_available' );
		self::assertStringContainsString( $expected_offer_fragment, $offer['message'] );
		self::assertSame( SecretsStorageProvisioner::RESET_CONFIRMATION, $offer['confirmation'] );

		self::assertSame( 'storage_reset_request_invalid', $provisioner->reset_orphaned_storage( 'reset storage' )->code() );
		self::assertSame( array(), $provisioner->reset_candidates );
		self::assertSame( array(), $provisioner->reset_ciphertext_candidates );

		$reset = $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION );
		self::assert_result( $reset, SecretsStorageProvisioningResult::PATH_CONFIGURED, 'storage_reset' );
		if ( ! $ciphertext ) {
			self::assertSame( 'Stockage réinitialisé.', $reset->message() );
		}
		self::assertSame( 'storage_reset_state_changed', $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code() );
		self::assertSame( $ciphertext ? array() : array( $this->candidate ), $provisioner->reset_candidates );
		self::assertSame( $ciphertext ? array( $this->candidate ) : array(), $provisioner->reset_ciphertext_candidates );
	}

	/** @return iterable<string, array{bool, string, string}> */
	public static function explicit_orphaned_reset_cases(): iterable {
		yield 'orphaned database key with translations' => array( false, 'storage_file_missing', 'Clé de stockage orpheline.' );
		yield 'orphaned ciphertext without database key' => array( true, 'storage_key_missing', 'without its matching database key' );
	}

	#[DataProvider( 'orphaned_reset_blocked_state_cases' )]
	public function test_orphaned_reset_is_blocked_when_prior_material_or_unreadable_key_needs_preservation( bool $with_sibling, bool $ciphertext, string $reason, ?string $expected_offer_state, ?string $expected_message_fragment ): void {
		$this->write_owned_config( $this->candidate );
		if ( $with_sibling ) {
			$this->recovery_store( 'abcdef0123456789' );
		}
		$this->seed_leaf( $this->candidate, $ciphertext );

		$provisioner = $this->orphaned_reset_provisioner( $this->candidate, $reason, $ciphertext );
		$status      = $provisioner->status();
		if ( null === $expected_offer_state ) {
			self::assert_result( $status, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, $reason );
			self::assertNull( $provisioner->recovery_state( $status ) );
		} else {
			$offer = $this->assert_recovery_offer( $provisioner, $expected_offer_state, $status );
			self::assertNull( $offer['confirmation'] );
			if ( null !== $expected_message_fragment ) {
				self::assertStringContainsString( $expected_message_fragment, $offer['message'] );
			}
		}

		self::assertSame( 'storage_reset_state_changed', $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION )->code() );
		self::assertSame( array(), $provisioner->reset_candidates );
		self::assertSame( array(), $provisioner->reset_ciphertext_candidates );
	}

	/** @return iterable<string, array{bool, bool, string, ?string, ?string}> */
	public static function orphaned_reset_blocked_state_cases(): iterable {
		yield 'missing database key blocked by prior sibling' => array( true, true, 'storage_key_missing', 'blocked', 'no database key is available to authenticate it' );
		yield 'authenticated sibling recovery takes priority over reset' => array( true, false, 'storage_file_missing', 'available', null );
		yield 'unreadable database key preserves state without offer' => array( false, false, 'storage_key_unavailable', null, null );
	}

	#[DataProvider( 'unadoptable_sibling_recovery_cases' )]
	public function test_unadoptable_sibling_does_not_produce_an_adoption_token( int $sibling_count, bool $force_unsafe, bool $authentication_fails, bool $credentials_fit, string $expected_state, ?string $expected_message_fragment ): void {
		$this->recovery_store( 'abcdef0123456789' );
		if ( 2 === $sibling_count ) {
			$this->recovery_store( 'fedcba9876543210' );
		}
		$this->write_owned_config( $this->candidate );
		$provisioner                                = $this->provisioner( $this->candidate );
		$provisioner->force_unsafe                  = $force_unsafe;
		$provisioner->recovery_authentication_fails = $authentication_fails;
		$provisioner->recovery_credentials_fit      = $credentials_fit;

		$recovery = $this->assert_recovery_offer( $provisioner, $expected_state );
		self::assertNull( $recovery['candidate_path'] );
		self::assertNull( $recovery['token'] );
		if ( null !== $expected_message_fragment ) {
			self::assertStringContainsString( $expected_message_fragment, $recovery['message'] );
		}
	}

	/** @return iterable<string, array{int, bool, bool, bool, string, ?string}> */
	public static function unadoptable_sibling_recovery_cases(): iterable {
		yield 'unsafe sibling' => array( 1, true, false, true, 'blocked', 'does not pass' );
		yield 'ambiguous siblings' => array( 2, false, false, true, 'ambiguous', null );
		yield 'unauthenticated sibling' => array( 2, false, true, true, 'blocked', 'could not inspect completely' );
		yield 'provider-unfit sibling' => array( 1, false, false, false, 'blocked', 'do not pass their current Git provider policy' );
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
			foreach ( array(
				'non-traversable 0600' => 0600,
				'non-readable 0300'    => 0300,
			) as $label => $mode ) {
				$this->set_mode( $sibling, $mode );
				self::assertDirectoryExists( $sibling, $label );
				$this->assert_reset_refused( $provisioner, 'storage_reset_state_changed', label: $label );
			}
		} finally {
			$this->set_mode( $sibling, 0700 );
		}

		self::assertSame( SecretsStorageProvisioner::RESET_CONFIRMATION, $this->assert_recovery_offer( $provisioner, 'reset_available' )['confirmation'] );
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

			$unsafe               = $this->provisioner( $this->candidate );
			$unsafe->force_unsafe = true;
			self::assertNull( $this->assert_recovery_offer( $unsafe, 'blocked' )['candidate_path'] );

			$unfit                           = $this->provisioner( $this->candidate );
			$unfit->recovery_credentials_fit = false;
			self::assertNull( $this->assert_recovery_offer( $unfit, 'blocked' )['candidate_path'] );

			$unidentified = $this->assert_recovery_offer( $this->provisioner( $this->candidate, 'storage_file_missing', included: array() ), 'manual_required' );
			self::assertSame( $old, $unidentified['candidate_path'] );
			self::assertStringContainsString( 'could not safely identify the wp-config.php', $unidentified['message'] );
			self::assertStringNotContainsString( 'not writable', $unidentified['message'] );
		} finally {
			$this->set_mode( $this->config_path, 0600 );
		}
	}

	#[DataProvider( 'orphaned_reset_refusal_cases' )]
	public function test_custom_unverified_or_modified_booster_configs_refuse_reset(
		string $relative_path,
		string $config_kind,
		bool $empty_included,
		bool $ciphertext,
		?string $expected_source,
		bool $assert_moved_hint = false
	): void {
		$configured = $this->root . $relative_path;
		$this->seed_leaf( $configured, $ciphertext );
		$this->write_config_variant( $config_kind, $configured );

		$provisioner = $this->orphaned_reset_provisioner( $configured, $ciphertext ? 'storage_key_missing' : 'storage_file_missing', $ciphertext, $empty_included ? array() : null );
		$status      = $provisioner->status();
		if ( null !== $expected_source ) {
			self::assertSame( $expected_source, $status->path_source() );
		}
		$offer = $this->assert_reset_refused( $provisioner, 'storage_reset_refused', $status, $ciphertext );
		if ( $assert_moved_hint ) {
			self::assertStringContainsString( 'no ran-booster-store.json file was found at the configured path', $status->message() );
			self::assertStringNotContainsString( 'empty credential store', $status->message() );
			self::assertStringContainsString( 'no encrypted file was found at this configured path', $offer['message'] );
			self::assertStringContainsString( 'moved or mistyped', $offer['message'] );
		}
	}

	/** @return iterable<string, array{0: string, 1: string, 2: bool, 3: bool, 4: ?string, 5?: bool}> */
	public static function orphaned_reset_refusal_cases(): iterable {
		yield 'manual custom directory' => array( '/manual-moved-secrets/ran-booster-store.json', 'manual', false, false, SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL, true );
		yield 'manual directory matching automatic leaf shape' => array( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json', 'manual', false, false, SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL );
		yield 'unknown provenance' => array( '/manual-moved-secrets/ran-booster-store.json', 'manual', true, false, SecretsStorageProvisioningResult::PATH_SOURCE_UNKNOWN );
		yield 'manual ciphertext with missing key' => array( '/manual-moved-secrets/ran-booster-store.json', 'manual', false, true, SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL );
		yield 'retained marker moved outside automatic base' => array( '/moved/.ran-booster/0123456789abcdef/ran-booster-store.json', 'owned', false, false, SecretsStorageProvisioningResult::PATH_SOURCE_AUTOMATIC );
		yield 'reformatted Booster block' => array( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json', 'reformatted', false, false, null );
		yield 'shadowing define alongside Booster block' => array( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json', 'shadowed', false, false, null );
	}

	public function test_real_automatic_storage_base_admits_site_base_and_refuses_moved_base(): void {
		$site_auto_file = $this->root . '/.ran-booster/0123456789abcdef/ran-booster-store.json';
		$this->make_dir( dirname( $site_auto_file ) );
		$this->write_owned_config( $site_auto_file, true );

		$real_base                          = $this->orphaned_reset_provisioner( $site_auto_file );
		$real_base->use_real_automatic_base = true;
		self::assertSame( SecretsStorageProvisioner::RESET_CONFIRMATION, $this->assert_recovery_offer( $real_base, 'reset_available' )['confirmation'] );

		$moved_file = $this->root . '/moved/.ran-booster/0123456789abcdef/ran-booster-store.json';
		$this->make_dir( dirname( $moved_file ) );
		$this->write_owned_config( $moved_file, true );
		$real_moved                          = $this->orphaned_reset_provisioner( $moved_file );
		$real_moved->use_real_automatic_base = true;
		$this->assert_reset_refused( $real_moved );
	}

	/** @param array<string, string> $map */
	private function set_translations( array $map = array() ): void {
		$GLOBALS['ran_booster_secrets_test_translations'] = array() === $map ? array() : array( 'ran-booster' => $map );
	}

	private function set_wpdb( mixed $wpdb ): void {
		if ( null === $wpdb ) {
			unset( $GLOBALS['wpdb'] );
			return;
		}
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Bind or restore a disposable wpdb double to verify default SiteKeyStore wiring.
		$GLOBALS['wpdb'] = $wpdb;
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

	private function unlink_path( string $path ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
		return unlink( $path );
	}

	private function delete_file( string $path ): void {
		self::assertTrue( $this->unlink_path( $path ) );
	}

	private function quote_php_string( string $value ): string {
		return sprintf( "'%s'", addcslashes( $value, "\\'" ) );
	}

	private function define_dir_statement( string $directory ): string {
		return "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', " . $this->quote_php_string( $directory ) . ' );';
	}

	private function write_manual_config( string $directory ): void {
		$this->write_file( $this->config_path, "<?php\n" . $this->define_dir_statement( $directory ) . "\n" );
	}

	private function write_owned_config( string $store_path, bool $reset_config = false ): void {
		if ( $reset_config ) {
			$this->write_file( $this->config_path, "<?php\n/* That's all, stop editing! Happy publishing. */\n" );
		}
		( new WpConfigSecretsPathWriter() )->write( $this->config_path, $store_path );
	}

	private function write_config_variant( string $kind, string $store_path ): void {
		if ( 'manual' === $kind ) {
			$this->write_manual_config( dirname( $store_path ) );
			return;
		}
		if ( 'owned' === $kind ) {
			$this->write_owned_config( $store_path );
			return;
		}
		$dir_quoted = $this->quote_php_string( dirname( $store_path ) );
		$contents   = match ( $kind ) {
			'legacy_marker'    => "<?php\n" . self::BOOSTER_MARKER . "\ndefine( 'RAN_BOOSTER_SECRETS_FILE', " . $this->quote_php_string( $store_path ) . " );\n",
			'ambiguous_marker' => "<?php\n" . self::BOOSTER_MARKER . "\n/** RAN Booster encrypted secrets storage. */\ndefine( \"RAN_BOOSTER_ENCRYPTED_SECRETS_DIR\", " . $dir_quoted . " );\n",
			'reformatted'      => "<?php\n" . self::BOOSTER_MARKER . "\ndefine( \"RAN_BOOSTER_ENCRYPTED_SECRETS_DIR\", " . $dir_quoted . " );\n",
			default            => "<?php\ndefine( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/custom/shadow' );\n" . self::BOOSTER_MARKER . "\n" . $this->define_dir_statement( dirname( $store_path ) ) . "\n\n/* That's all, stop editing! Happy publishing. */\n",
		};
		$this->write_file( $this->config_path, $contents );
	}

	private function seed_leaf( string $path, bool $with_ciphertext ): void {
		$with_ciphertext ? $this->seed_store_pair( $path ) : $this->make_dir( dirname( $path ) );
	}

	private function seed_store_pair( string $path, string $ciphertext = 'encrypted-canary' ): void {
		$this->make_dir( dirname( $path ) );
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

	private static function assert_result( SecretsStorageProvisioningResult $result, string $status, ?string $code = null, ?string $path_source = null, string $label = '' ): void {
		self::assertSame( $status, $result->status(), $label );
		if ( null !== $code ) {
			self::assertSame( $code, $result->code(), $label );
		}
		if ( null !== $path_source ) {
			self::assertSame( $path_source, $result->path_source(), $label );
		}
	}

	private function assert_mode_unusable( SecretsStorageProvisioningResult $result, string $code, string $observed, string $required, string $expected_path, ?string $label = null ): void {
		self::assertSame( $code, $result->code() );
		self::assertSame( $expected_path, $result->candidate_path() );
		self::assertStringContainsString( $observed, $result->message() );
		self::assertStringContainsString( $required, $result->message() );
		if ( null !== $label ) {
			self::assertStringContainsString( $label, $result->message() );
		}
		self::assertStringNotContainsString( $this->root, $result->message() );
	}

	/** @return array{state: 'available'|'blocked'|'ambiguous'|'manual_required'|'reset_available', message: string, candidate_path: string|null, token: string|null, confirmation: string|null} */
	private function assert_recovery_offer( TestSecretsStorageProvisioner $provisioner, string $expected_state, ?SecretsStorageProvisioningResult $status = null, string $label = '' ): array {
		$offer = $provisioner->recovery_state( $status ?? $provisioner->status() );
		self::assertIsArray( $offer, $label );
		self::assertSame( $expected_state, $offer['state'], $label );

		return $offer;
	}

	/** @return array{state: 'available'|'blocked'|'ambiguous'|'manual_required'|'reset_available', message: string, candidate_path: string|null, token: string|null, confirmation: string|null} */
	private function assert_reset_refused( TestSecretsStorageProvisioner $provisioner, string $expected_code = 'storage_reset_refused', ?SecretsStorageProvisioningResult $status = null, bool $check_ciphertext_candidates = false, string $label = '' ): array {
		$offer = $this->assert_recovery_offer( $provisioner, 'blocked', $status, $label );
		self::assertNull( $offer['confirmation'], $label );
		$result = $provisioner->reset_orphaned_storage( SecretsStorageProvisioner::RESET_CONFIRMATION );
		if ( 'storage_reset_refused' === $expected_code ) {
			self::assertSame( SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, $result->status(), $label );
		}
		self::assertSame( $expected_code, $result->code(), $label );
		self::assertSame( array(), $check_ciphertext_candidates ? $provisioner->reset_ciphertext_candidates : $provisioner->reset_candidates, $label );

		return $offer;
	}

	/** @param list<string>|null $included */
	private function orphaned_reset_provisioner( string $configured, string $reason = 'storage_file_missing', bool $ciphertext = false, ?array $included = null ): TestSecretsStorageProvisioner {
		return $this->provisioner(
			configured: $configured,
			health_failure_reason: $reason,
			orphaned_reset_available: ! $ciphertext,
			orphaned_ciphertext_reset_available: $ciphertext,
			included: $included
		);
	}

	/** @param list<string>|null $included */
	private function provisioner(
		string|false|null $configured = null,
		?string $health_failure_reason = null,
		bool $orphaned_reset_available = false,
		bool $orphaned_ciphertext_reset_available = false,
		?SecretsFile $secrets = null,
		?SiteKeyStore $key_store = null,
		bool $document_root_missing = false,
		?array $included = null
	): TestSecretsStorageProvisioner {
		$provisioner                                      = new TestSecretsStorageProvisioner( $this->temporary_boundary, $secrets, $key_store );
		$provisioner->root                                = $this->wordpress_root;
		$provisioner->candidate                           = $this->candidate;
		$provisioner->included                            = $included ?? array( $this->config_path );
		$provisioner->configured                          = $configured;
		$provisioner->health_failure_reason               = $health_failure_reason;
		$provisioner->orphaned_reset_available            = $orphaned_reset_available;
		$provisioner->orphaned_ciphertext_reset_available = $orphaned_ciphertext_reset_available;
		$provisioner->document_root_missing               = $document_root_missing;

		return $provisioner;
	}

	private function recovery_store( string $fingerprint ): string {
		$path = dirname( dirname( $this->candidate ) ) . '/' . $fingerprint . '/ran-booster-store.json';
		$this->seed_store_pair( $path, '{}' );

		return $path;
	}

	private function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			$this->unlink_path( $path );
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

	protected function orphaned_key_reset_available( string $current ): bool {
		return $current === $this->configured && $this->orphaned_reset_available;
	}

	protected function reset_orphaned_key( string $current ): void {
		$this->reset_candidates[]       = $current;
		$this->orphaned_reset_available = false;
	}

	protected function orphaned_ciphertext_reset_available( string $current ): bool {
		return $current === $this->configured && $this->orphaned_ciphertext_reset_available;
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
