<?php
/**
 * Unit tests for database capability verification, schema installation, and migrations.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Storage;

use ArrayObject;
use Closure;
use LogicException;
use mysqli;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\Admin\OnboardingPresenter;
use RAN\AdoptionIdentity;
use RAN\Storage\AtomicStorage;
use RAN\Storage\Database;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;
use RAN\Tests\RANBoosterTestCase;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\AssertsMarkupStrings;
use RuntimeException;
use stdClass;
use wpdb;

require_once __DIR__ . '/StorageTestEnvironment.php';

/** Verifies database capability preflight, drop-in admission, schema installation, and migration guards. */
#[CoversClass( Database::class )]
#[CoversClass( DatabaseLifecycleFailure::class )]
final class DatabaseSchemaMigrationTest extends RANBoosterTestCase {

	use AssertsExceptions;
	use AssertsMarkupStrings;

	private const PACKAGES_TABLE         = 'wp_ran_booster_packages';
	private const ATTEMPTS_TABLE         = 'wp_ran_booster_deployment_attempts';
	private const ACTIVITY_TABLE         = 'wp_ran_booster_activity';
	private const MYSQL_COMMENT          = 'MySQL Community Server - GPL';
	private const DEFAULT_DROP_IN_MARKER = "<?php\n// Database drop-in fixture.\n";
	private const PROBE_SELECT           = 'SELECT @@version AS version, @@version_comment AS comment, @ran_booster_probe AS probe_connection_id, CONNECTION_ID() AS read_connection_id';
	private const PROBE_QUERIES          = array(
		'SET @ran_booster_probe := CONNECTION_ID()',
		'SET @ran_booster_probe := NULL',
	);
	private const EMPTY_TABLE_FIXTURE    = array(
		'engine'         => 'InnoDB',
		'columns'        => array(),
		'columnMetadata' => array(),
		'indexes'        => array(),
	);
	private const PRESERVED_ROW          = array(
		'id'      => 1,
		'package' => 'preserved/plugin.php',
	);

	#[Before]
	protected function set_up(): void {
		global $ran_booster_storage_test_option_apply_write, $ran_booster_storage_test_option_write_result, $ran_booster_storage_test_options;

		$ran_booster_storage_test_options                 = array();
		$ran_booster_storage_test_option_apply_write      = true;
		$ran_booster_storage_test_option_write_result     = true;
		$GLOBALS['ran_booster_storage_test_schema_unset'] = true;
		self::bind_global_wpdb( StorageTestWpdb::create() );
	}

	#[After]
	protected function tear_down(): void {
		unset(
			$GLOBALS['wpdb'],
			$GLOBALS['ran_booster_storage_test_options'],
			$GLOBALS['ran_booster_storage_test_option_apply_write'],
			$GLOBALS['ran_booster_storage_test_option_write_result'],
			$GLOBALS['ran_booster_storage_test_option_read'],
			$GLOBALS['ran_booster_storage_test_schema_unset'],
			$GLOBALS['ran_booster_test_add_option_failure']
		);
	}

	public function test_partial_capability_connection_keeps_current_schema_readiness_but_cannot_install(): void {
		global $ran_booster_storage_test_options;
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = Database::$booster_db_version;
		$connection = new class( self::innodb_engine_rows() ) {
			public int $schema_reads = 0;

			/** @param list<object> $engines */
			public function __construct( private array $engines ) {}

			public function db_server_info(): string {
				return '8.4.6';
			}

			/** @param list<mixed> $arguments */
			public function __call( string $name, array $arguments ): mixed {
				if ( 'get_results' === $name && array( 'SHOW ENGINES' ) === $arguments ) {
					return $this->engines;
				}
				++$this->schema_reads;
				throw new RuntimeException( 'schema-method-canary' );
			}
		};
		$database   = new Database( $connection );
		$database->require_ready();
		self::assertTrue( $database->is_ready() );
		self::assert_lifecycle_failure( static fn () => $database->install(), 'schema_operation_failed', 'canary' );
		self::assertSame( 0, $connection->schema_reads );
		self::assert_option( Database::VERSION_OPTION, Database::$booster_db_version );
	}

	public function test_schema_admission_does_not_replace_existing_version_rejection(): void {
		global $ran_booster_storage_test_options;
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = '12.0';
		$connection = new class( self::innodb_engine_rows() ) {
			/** @var list<string> */
			public array $prepared = array();

			/** @param list<object> $engines */
			public function __construct( private array $engines ) {}

			public function db_server_info(): string {
				return '8.4.6';
			}

			/** @return list<object> */
			public function get_results( string $query ): array {
				return 'SHOW ENGINES' === $query ? $this->engines : array();
			}
		};
		self::assert_lifecycle_failure( static fn () => ( new Database( $connection ) )->install(), 'unsupported_old_schema' );
		self::assertSame( array(), $connection->prepared );
	}

	public function test_missing_engine_query_stays_a_cached_safe_capability_failure(): void {
		$connection = new class() {
			public int $identity_reads = 0;

			public function db_server_info(): string {
				++$this->identity_reads;
				return '8.4.6';
			}
		};
		$database   = new Database( $connection );
		foreach ( array( 'first probe', 'cached probe' ) as $label ) {
			self::assert_compatibility_failure( static fn () => $database->require_supported(), 'capability_probe_failed', null, $label );
		}
		self::assertSame( 1, $connection->identity_reads );
	}

	/** @return array<string, array{string, string, list<bool>}> */
	public static function capability_probe_failure_provider(): array {
		return array(
			'server identity probe'    => array( 'server_info', 'server-info-canary', array( true, false ) ),
			'storage engine probe'     => array( 'engines', 'engine-probe-canary', array( true, false ) ),
			'throw on suppress(true)'  => array( 'suppress_enter', 'canary', array( true ) ),
			'throw on suppress(false)' => array( 'suppress_exit', 'canary', array( true, false ) ),
		);
	}

	/** @param list<bool> $expected_suppression_calls */
	#[DataProvider( 'capability_probe_failure_provider' )]
	public function test_capability_probe_and_error_suppression_failures_stay_safe_and_restore_state(
		string $mode,
		string $canary,
		array $expected_suppression_calls
	): void {
		$connection = new class( $mode ) {
			public string $last_error      = 'preserved-error';
			public bool $errors_suppressed = false;
			/** @var list<bool> */
			public array $suppression_calls = array();

			public function __construct( private string $mode ) {}

			public function suppress_errors( bool $suppress ): bool {
				$this->suppression_calls[] = $suppress;
				if ( 'suppress_enter' === $this->mode || ( 'suppress_exit' === $this->mode && ! $suppress ) ) {
					throw new RuntimeException( 'suppression-canary' );
				}
				$previous                = $this->errors_suppressed;
				$this->errors_suppressed = $suppress;
				return $previous;
			}

			public function db_server_info(): string {
				if ( 'engines' !== $this->mode ) {
					throw new RuntimeException( 'server_info' === $this->mode ? 'server-info-canary' : 'identity-canary' );
				}
				return '8.4.6';
			}

			/** @return never */
			public function get_results( string $query ): array {
				throw new RuntimeException( $query . ' engine-probe-canary' );
			}
		};
		$database   = new Database( $connection );

		self::assert_compatibility_failure( static fn () => $database->require_supported(), 'capability_probe_failed', $canary, $mode );
		self::assertSame( 'preserved-error', $connection->last_error, $mode );
		self::assertSame( $expected_suppression_calls, $connection->suppression_calls, $mode );
		if ( ! str_starts_with( $mode, 'suppress_' ) ) {
			self::assertFalse( $connection->errors_suppressed, $mode );
		}
		self::assertFalse( $database->is_supported(), $mode );
	}

	public function test_fresh_install_stays_passive_until_invoked_then_creates_only_current_tables(): void {
		global $wpdb;

		$database = new Database();
		self::assertFalse( $database->is_ready() );
		self::assert_no_schema_mutations( $wpdb );

		$database->install();

		self::assertTrue( $database->is_ready() );
		self::assertCount( 2, $wpdb->schemas );
		self::assertArrayHasKey( self::PACKAGES_TABLE, $wpdb->schema_tables );
		self::assertArrayHasKey( self::ATTEMPTS_TABLE, $wpdb->schema_tables );
		self::assertArrayNotHasKey( 'wp_ran_booster_rejected_admission_audit', $wpdb->schema_tables );

		self::assert_contains_all(
			$wpdb->schemas[0],
			array(
				'deployment_policy varchar(10) NOT NULL',
				"source varchar(16) NOT NULL DEFAULT 'branch'",
				"source_revision bigint(20) unsigned NOT NULL DEFAULT '1'",
				'source_previous varchar(16) DEFAULT NULL',
				'source_changed_at datetime DEFAULT NULL',
				'source_changed_by bigint(20) unsigned DEFAULT NULL',
				'release_configuration text DEFAULT NULL',
				'KEY provider_credential (provider, credential_id)',
			)
		);
		self::assert_omits_all(
			$wpdb->schemas[0],
			array( 'release_candidate', 'release_discovery_state', 'release_cooldown_until', 'last_deployed_release', 'release_discovery', 'status tinyint', 'ptd tinyint' )
		);
		self::assertCount( 18, $wpdb->schema_tables[ self::PACKAGES_TABLE ]['columns'] );
		self::assertCount( 4, $wpdb->schema_tables[ self::PACKAGES_TABLE ]['indexes'] );

		self::assert_contains_all(
			$wpdb->schemas[1],
			array(
				'package_slug varchar(191) NOT NULL',
				"package_source varchar(16) NOT NULL DEFAULT 'branch'",
				"package_source_revision bigint(20) unsigned NOT NULL DEFAULT '0'",
				'request_json text NOT NULL',
				'resolved_at datetime DEFAULT NULL',
				'resolved_by bigint(20) unsigned DEFAULT NULL',
				'UNIQUE KEY webhook_target (provider, delivery_id, package_type, package_slug)',
				'ENGINE=InnoDB',
			)
		);
		self::assert_omits_all( $wpdb->schemas[1], array( 'release_identity' ) );
		self::assertCount( 22, $wpdb->schema_tables[ self::ATTEMPTS_TABLE ]['columns'] );
		self::assertCount( 5, $wpdb->schema_tables[ self::ATTEMPTS_TABLE ]['indexes'] );
		self::assert_option( Database::VERSION_OPTION, '16.0' );
	}

	/** @return array<string, array{string, int|string|null}> */
	public static function fresh_install_abort_provider(): array {
		return array(
			'invalid casing mode'            => array( 'invalid_casing_mode', null ),
			'mode 1 mixed-case activity tbl' => array( 'mode_one_mixed_case_activity', null ),
			'package table non-string'       => array( 'packages', 1 ),
			'journal table non-string'       => array( 'deployment_attempts', 1 ),
			'activity table non-string'      => array( 'activity', 1 ),
			'empty activity table'           => array( 'activity', '' ),
			'unrelated activity table'       => array( 'activity', 'wp_other_table' ),
		);
	}

	#[DataProvider( 'fresh_install_abort_provider' )]
	public function test_malformed_metadata_stops_fresh_install_before_ddl_or_onboarding( string $scenario, int|string|null $returned_table ): void {
		global $ran_booster_storage_test_options, $wpdb;

		if ( 'invalid_casing_mode' === $scenario ) {
			$wpdb->lower_case_table_names_raw = '3';
		} elseif ( 'mode_one_mixed_case_activity' === $scenario ) {
			$wpdb->lower_case_table_names                   = 1;
			$wpdb->schema_tables['WP_ran_booster_activity'] = self::EMPTY_TABLE_FIXTURE;
		} else {
			$wpdb->on_get_var = static fn ( string $query, Closure $fallback ): int|string|null => $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( 'wp_ran_booster_' . $scenario ) ) === $query
				? $returned_table
				: $fallback( $query );
		}

		self::assert_lifecycle_failure( static fn () => ( new Database( $wpdb ) )->install(), 'schema_read_failed' );
		self::assertSame( array(), $wpdb->schemas );
		if ( 'mode_one_mixed_case_activity' !== $scenario ) {
			self::assertSame( array(), $wpdb->schema_tables );
		}
		self::assertSame( array(), $ran_booster_storage_test_options );
	}

	public function test_lower_case_table_names_read_suppresses_errors_and_rejects_invalid_values(): void {
		global $wpdb;

		( new Database( $wpdb ) )->install();
		self::assertTrue( $wpdb->lower_case_read_suppressed );
		self::assertFalse( $wpdb->errors_suppressed );

		$suppression_states = array(
			'errors unsuppressed' => false,
			'errors suppressed'   => true,
		);
		foreach ( $suppression_states as $label => $previous ) {
			$wpdb->errors_suppressed           = $previous;
			$wpdb->lower_case_read_suppressed  = null;
			$wpdb->fail_lower_case_table_names = true;
			self::assert_lifecycle_failure( static fn () => ( new Database( $wpdb ) )->require_recovery_ready(), 'schema_read_failed', 'database details', $label );
			self::assertTrue( $wpdb->lower_case_read_suppressed, $label );
			self::assertSame( $previous, $wpdb->errors_suppressed, $label );
		}

		$invalid_cases = array(
			'database error' => array( true, false ),
			'out-of-range 3' => array( false, '3' ),
			'empty string'   => array( false, '' ),
			'null value'     => array( false, null ),
		);
		foreach ( $invalid_cases as $label => [$fail_read, $raw_value] ) {
			$wpdb->fail_lower_case_table_names = $fail_read;
			$wpdb->lower_case_table_names_raw  = $raw_value;
			self::assert_lifecycle_failure( static fn () => ( new Database( $wpdb ) )->install(), 'schema_read_failed', null, $label . ' (install)' );
			self::assert_lifecycle_failure( static fn () => ( new Database( $wpdb ) )->require_recovery_ready(), 'schema_read_failed', null, $label . ' (recovery)' );
		}
	}

	/** @return array<string, array{0: ?string, 1?: array<string, mixed>, 2?: bool, 3?: ?int, 4?: bool, 5?: bool}> */
	public static function onboarding_presentation_provider(): array {
		return array(
			'fresh install seeds automatic'           => array( 'automatic' ),
			'explicit presentation preserved'         => array( 'dashboard', array( OnboardingPresenter::PRESENTATION_OPTION => 'dashboard' ) ),
			'ephemeral CAS leases stay fresh'         => array(
				'automatic',
				array(
					AtomicStorage::WEBHOOK_LOCK_PREFIX . str_repeat( 'a', 32 )   => '1796212920|' . str_repeat( 'b', 32 ),
					AtomicStorage::NOTICE_LOCK_PREFIX . str_repeat( 'c', 32 )    => '1796212920|' . str_repeat( 'd', 32 ),
					AtomicStorage::WEBHOOK_REPLAY_PREFIX . str_repeat( 'e', 40 ) => '1796212920|' . str_repeat( 'f', 32 ),
				),
			),
			'persistent settings stay neutral'        => array( null, array( 'ran_booster_general_settings' => array( 'history_days' => 14 ) ) ),
			'legacy option stays neutral'             => array( null, array( 'ran_booster_legacy' => 'existing' ) ),
			'existing activity table stays neutral'   => array( null, array(), true ),
			'option read failure stays neutral'       => array( null, array(), false, null, false, true ),
			'mode 0 ignores lowercase activity table' => array( 'automatic', array(), true, 0, true ),
			'mode 1 matches lowercase activity table' => array( null, array(), true, 1 ),
		);
	}

	/** @param array<string, mixed> $options */
	#[DataProvider( 'onboarding_presentation_provider' )]
	public function test_install_sets_onboarding_presentation_only_for_genuinely_fresh_sites(
		?string $expected,
		array $options = array(),
		bool $has_activity_table = false,
		?int $lower_case_mode = null,
		bool $case_insensitive_show_tables = false,
		bool $fail_option_read = false
	): void {
		global $ran_booster_storage_test_options, $wpdb;

		$ran_booster_storage_test_options   = array_replace( $ran_booster_storage_test_options, $options );
		$wpdb->fresh_option_read_failure    = $fail_option_read;
		$wpdb->case_insensitive_show_tables = $case_insensitive_show_tables;
		if ( null !== $lower_case_mode ) {
			self::configure_prefix( $wpdb, 'WP_', $lower_case_mode );
		}
		if ( $has_activity_table ) {
			$wpdb->schema_tables[ self::ACTIVITY_TABLE ] = self::EMPTY_TABLE_FIXTURE;
		}

		( new Database( $wpdb ) )->install();
		self::assert_option( OnboardingPresenter::PRESENTATION_OPTION, $expected );
	}

	public function test_reinstall_and_failed_first_presentation_write_do_not_seed_on_retry(): void {
		global $ran_booster_storage_test_options;

		$ran_booster_storage_test_options[ OnboardingPresenter::PRESENTATION_OPTION ] = 'dashboard';
		( new Database() )->install();
		unset( $ran_booster_storage_test_options[ OnboardingPresenter::PRESENTATION_OPTION ] );
		( new Database() )->install();
		self::assert_option( OnboardingPresenter::PRESENTATION_OPTION, null );

		$this->set_up();
		$GLOBALS['ran_booster_test_add_option_failure'] = true;
		( new Database() )->install();
		self::assert_option( Database::VERSION_OPTION, Database::$booster_db_version );
		self::assert_option( OnboardingPresenter::PRESENTATION_OPTION, null );
		unset( $GLOBALS['ran_booster_test_add_option_failure'] );
		( new Database() )->install();
		self::assert_option( OnboardingPresenter::PRESENTATION_OPTION, null );
	}

	/** @return array<string, array{string}> */
	public static function install_constant_provider(): array {
		return array(
			'Unrelated setting then GitHub canonical code' => array( 'github' ),
			'Bitbucket canonical code'                     => array( 'bitbucket' ),
			'Hyphenated provider code'                     => array( 'self_hosted' ),
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'install_constant_provider' )]
	public function test_configuration_constants_control_fresh_install_presentation( string $scenario ): void {
		self::assertFalse( defined( 'RAN_BOOSTER_UNRELATED_SETTING' ) );
		self::assertFalse( defined( 'RAN_BOOSTER_GH_TOKEN' ) );
		self::assertFalse( defined( 'RAN_BOOSTER_BB_TOKEN' ) );
		self::assertFalse( defined( 'RAN_BOOSTER_SELF_HOSTED_TOKEN' ) );

		if ( 'github' === $scenario ) {
			define( 'RAN_BOOSTER_UNRELATED_SETTING', 'configured' );
			( new Database() )->install();
			self::assert_option( OnboardingPresenter::PRESENTATION_OPTION, 'automatic', 'unrelated constant must keep automatic onboarding' );
			$this->set_up();
			define( 'RAN_BOOSTER_GH_TOKEN', 'configured' );
		} elseif ( 'bitbucket' === $scenario ) {
			define( 'RAN_BOOSTER_BB_TOKEN', 'configured' );
		} else {
			define( 'RAN_BOOSTER_SELF_HOSTED_TOKEN', 'configured' );
		}

		( new Database() )->install();
		self::assert_option( OnboardingPresenter::PRESENTATION_OPTION, null, $scenario );
	}

	/** @return list<array{string, bool}> */
	public static function server_support_provider(): array {
		return array(
			array( '8.0.0', true ),
			array( '8.0.36-28', true ),
			array( '8.0.36-28-Percona', true ),
			array( '8.4.4-4', true ),
			array( '8.4.6', true ),
			array( '5.7.44', false ),
			array( '5.7.44-48-Percona', false ),
			array( '10.11.0-MariaDB', true ),
			array( '5.5.5-10.11.13-MariaDB-0ubuntu0.24.04.1', true ),
			array( '10.10.8-MariaDB', false ),
			array( 'PostgreSQL 17.5', false ),
			array( '3.49.1 SQLite', false ),
			array( '8.0.11-TiDB-v8.5.2', false ),
			array( '', false ),
		);
	}

	#[DataProvider( 'server_support_provider' )]
	public function test_capability_preflight_classifies_and_caches_supported_server_formats( string $server_info, bool $supported ): void {
		global $wpdb;

		$wpdb->server_info = $server_info;
		$database          = new Database( $wpdb );
		self::assertSame( $supported, $database->is_supported() );
		if ( $supported ) {
			$database->require_supported();
			$database->require_supported();
		}
		self::assertSame( $supported ? 1 : 0, $wpdb->capability_reads );
	}

	public function test_mixed_case_table_prefix_respects_lower_case_table_names_mode(): void {
		global $wpdb;

		// Mode 1: MySQL stores table names lowercase even when $wpdb->prefix has uppercase letters.
		self::configure_prefix( $wpdb, 'WP_', 1 );
		$install = static fn () => ( new Database( $wpdb ) )->install();
		$install();

		self::assertCount( 2, $wpdb->schemas );
		self::assertArrayHasKey( self::PACKAGES_TABLE, $wpdb->schema_tables );
		self::assertArrayHasKey( self::ATTEMPTS_TABLE, $wpdb->schema_tables );
		self::assert_option( Database::VERSION_OPTION, Database::$booster_db_version );

		// Re-install and recovery readiness must accept stored lowercase tables without recreating them.
		$wpdb->schemas = array();
		$install();
		self::assertSame( array(), $wpdb->schemas );
		( new Database( $wpdb ) )->require_recovery_ready();

		// Mode 1 must reject a mixed-case table name returned by SHOW TABLES LIKE.
		self::rename_schema_table( $wpdb, self::PACKAGES_TABLE, 'WP_ran_booster_packages' );
		self::assert_lifecycle_failure( $install, 'schema_identity_failed' );
		self::assertSame( array(), $wpdb->schemas );
		self::rename_schema_table( $wpdb, 'WP_ran_booster_packages', self::PACKAGES_TABLE );

		// Mode 2: Case-preserving filesystem with case-insensitive lookups accepts lowercase and preserved mixed-case tables.
		$wpdb->lower_case_table_names = 2;
		$install();
		self::assertSame( array(), $wpdb->schemas );

		self::rename_schema_table( $wpdb, self::PACKAGES_TABLE, 'WP_ran_booster_packages' );
		self::rename_schema_table( $wpdb, self::ATTEMPTS_TABLE, 'WP_ran_booster_deployment_attempts' );
		self::configure_prefix( $wpdb, 'wp_' );
		$wpdb->stored_options_table = 'WP_options';
		$install();
		( new Database( $wpdb ) )->require_recovery_ready();
		self::assertSame( array(), $wpdb->schemas );

		// Mode 0: Case-sensitive server must still reject a differently cased table name.
		$wpdb->lower_case_table_names       = 0;
		$wpdb->stored_options_table         = null;
		$wpdb->case_insensitive_show_tables = true;
		self::assert_lifecycle_failure( $install, 'schema_identity_failed' );
	}

	public function test_missing_or_non_string_table_status_name_fails_closed(): void {
		global $wpdb;

		( new Database( $wpdb ) )->install();
		$statuses = array(
			'missing Name property'    => (object) array( 'Engine' => 'InnoDB' ),
			'non-string Name property' => (object) array(
				'Engine' => 'InnoDB',
				'Name'   => 123,
			),
		);
		foreach ( $statuses as $label => $status ) {
			$wpdb->forced_table_status = $status;
			self::assert_lifecycle_failure( static fn () => ( new Database( $wpdb ) )->require_recovery_ready(), 'wrong_storage_engine', null, $label );
		}
	}

	public function test_mode_two_status_fallback_suppresses_errors_and_restores_the_caller_setting(): void {
		global $wpdb;

		$this->install_current_schema();
		$connection                         = StorageTestWpdb::create();
		$fail_status                        = new ArrayObject( array( 'fail' => false ) );
		$status_fallback_suppressed         = null;
		$connection->on_get_row             = static function ( string $query, Closure $fallback ) use ( $connection, &$status_fallback_suppressed, $fail_status ): ?object {
			if ( str_contains( $query, 'WHERE LOWER(Name)' ) ) {
				$status_fallback_suppressed = $connection->errors_suppressed;
				if ( (bool) $fail_status['fail'] ) {
					$connection->last_error = 'database details must not escape';
					return null;
				}
			}

			return $fallback( $query );
		};
		$connection->lower_case_table_names = 2;
		$connection->schema_tables          = $wpdb->schema_tables;
		self::rename_schema_table( $connection, self::PACKAGES_TABLE, 'WP_ran_booster_packages' );

		foreach ( array( false, true ) as $previous ) {
			foreach ( array( false, true ) as $should_fail ) {
				$label                         = sprintf( 'previous=%s, fail=%s', $previous ? 'true' : 'false', $should_fail ? 'true' : 'false' );
				$connection->errors_suppressed = $previous;
				$fail_status['fail']           = $should_fail;
				$status_fallback_suppressed    = null;
				if ( $should_fail ) {
					self::assert_lifecycle_failure( static fn () => ( new Database( $connection ) )->require_recovery_ready(), 'schema_read_failed', null, $label );
				} else {
					( new Database( $connection ) )->require_recovery_ready();
				}
				self::assertTrue( $status_fallback_suppressed, $label );
				self::assertSame( $previous, $connection->errors_suppressed, $label );
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_db_drop_in_admission_capability_and_recovery_contracts(): void {
		$this->with_temp_wp_content_dir(
			function ( string $drop_in, string $real_target ): void {
				// Phase 1: A replacement wpdb override must be rejected even before db.php exists.
				self::assertFileDoesNotExist( $drop_in );
				$override = self::drop_in_connection(
					connection: new class() extends wpdb {
						public function db_connect( $allow_bail = true ): bool {
							unset( $allow_bail );
							return false;
						}
					}
				);
				self::assert_drop_in_failure( new Database( $override ), 'database_drop_in', 'wpdb override without db.php' );
				self::assert_no_drop_in_queries( $override, 'wpdb override without db.php' );

				// Phase 2+: Install a disposable db.php marker for all drop-in admission, probe, and recovery checks.
				self::write_fixture_file( $drop_in, self::DEFAULT_DROP_IN_MARKER );
				self::assert_drop_in_compatible_and_lazy_capabilities( $drop_in, $real_target );
				self::assert_drop_in_incompatible_and_probe_anomalies();
				self::assert_drop_in_handle_and_routing_rejections();
				if ( version_compare( PHP_VERSION, '8.4.0', '>=' ) ) {
					self::assert_drop_in_property_hook_isolation( $drop_in );
				}
				$this->assert_drop_in_method_overrides_block_recovery();
				$this->assert_drop_in_split_sessions_block_recovery();
			}
		);
	}

	/** @return array<string, array{bool}> */
	public static function query_monitor_class_provider(): array {
		return array(
			'reviewed class' => array( true ),
			'altered query'  => array( false ),
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'query_monitor_class_provider' )]
	public function test_query_monitor_exception_requires_the_reviewed_class( bool $reviewed ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- The isolated test reads a checked-in source fixture.
		$source = file_get_contents( dirname( __DIR__ ) . '/fixtures/query-monitor-4.1.0-class.txt' );
		self::assertIsString( $source );
		if ( ! $reviewed ) {
			$source = str_replace( '$this->num_queries - 1', '$this->num_queries - 2', $source, $replacements );
			self::assertSame( 1, $replacements );
		}

		$this->with_temp_wp_content_dir(
			static function ( string $drop_in ) use ( $reviewed ): void {
				self::assertFalse( class_exists( 'QM_DB', false ) );
				require_once __DIR__ . '/PackageStorageFailureWordPressFunctions.php';
				require $drop_in;

				$class = 'QM_DB';
				self::assertTrue( class_exists( $class, false ) );
				$connection = new $class();
				self::assertInstanceOf( wpdb::class, $connection );
				$connection->dbh = self::mysqli_handle();
				$database        = new Database( $connection );
				if ( $reviewed ) {
					$database->require_supported();
					self::assertSame( self::PROBE_QUERIES, $connection->queries );
				} else {
					self::assert_drop_in_failure( $database );
					self::assert_no_drop_in_queries( $connection );
				}
			},
			"<?php declare(strict_types = 1);\n" . $source
		);
	}

	public function test_unavailable_inno_db_fails_before_schema_or_version_mutation(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = '10.0';
		$wpdb->innodb_support = 'NO';
		$wpdb->rows[]         = self::PRESERVED_ROW;

		self::assert_compatibility_failure( static fn () => ( new Database( $wpdb ) )->maybe_upgrade(), 'innodb_unavailable' );
		self::assertSame( array( self::PRESERVED_ROW ), $wpdb->rows );
		self::assert_no_schema_mutations( $wpdb );
		self::assert_option( Database::VERSION_OPTION, '10.0' );
	}

	/** @return array<string, array{string, bool}> */
	public static function missing_packages_recreation_provider(): array {
		return array(
			'current version install'      => array( '16.0', false ),
			'schema fifteen maybe_upgrade' => array( '15.0', true ),
		);
	}

	#[DataProvider( 'missing_packages_recreation_provider' )]
	public function test_missing_packages_table_is_recreated_without_alter_or_deleting_history( string $version, bool $via_upgrade ): void {
		global $wpdb;

		$this->install_current_schema( $version );
		$attempt_schema = $wpdb->schema_tables[ self::ATTEMPTS_TABLE ];
		unset( $wpdb->schema_tables[ self::PACKAGES_TABLE ] );

		$database = new Database();
		if ( $via_upgrade ) {
			$database->maybe_upgrade();
		} else {
			$database->install();
		}

		self::assert_option( Database::VERSION_OPTION, '16.0' );
		self::assertCount( 1, $wpdb->schemas );
		self::assertSame( array(), $wpdb->queries );
		self::assertSame( $attempt_schema, $wpdb->schema_tables[ self::ATTEMPTS_TABLE ] );
		self::assertSame( array( 'provider', 'credential_id' ), $wpdb->schema_tables[ self::PACKAGES_TABLE ]['indexes']['provider_credential']['columns'] ?? null );
	}

	public function test_current_version_maybe_upgrade_keeps_the_cheap_fast_path(): void {
		global $wpdb;

		$this->install_current_schema( '16.0' );
		$wpdb->successful_reads_before_failure = 0;
		$database                              = new Database();

		$database->maybe_upgrade();
		self::assertTrue( $database->is_ready() );
		self::assertSame( array(), $wpdb->schemas );

		$wpdb->successful_reads_before_failure = null;
		$database->install();
		self::assertCount( 0, $wpdb->schemas, 'Explicit installation must verify a current schema without unnecessary DDL.' );
	}

	public function test_current_schema_leaves_retired_prerelease_audit_table_untouched(): void {
		global $wpdb;

		$this->install_current_schema();
		$wpdb->schema_tables['wp_ran_booster_rejected_admission_audit'] = $wpdb->schema_tables[ self::ATTEMPTS_TABLE ];

		( new Database() )->install();

		self::assert_option( Database::VERSION_OPTION, '16.0' );
		self::assertArrayHasKey( 'wp_ran_booster_rejected_admission_audit', $wpdb->schema_tables );
		self::assert_no_schema_mutations( $wpdb );
	}

	/** @return array<string, array{string, string, string, bool|int|string}> */
	public static function incompatible_schema_provider(): array {
		return array(
			'package required column'  => array( 'missing_column', self::PACKAGES_TABLE, 'package', '' ),
			'package phase-two column' => array( 'missing_column', self::PACKAGES_TABLE, 'release_configuration', '' ),
			'attempt required column'  => array( 'missing_column', self::ATTEMPTS_TABLE, 'request_json', '' ),
			'attempt phase-two column' => array( 'missing_column', self::ATTEMPTS_TABLE, 'package_source', '' ),
			'package primary key'      => array( 'missing_index', self::PACKAGES_TABLE, 'PRIMARY', '' ),
			'attempt primary key'      => array( 'missing_index', self::ATTEMPTS_TABLE, 'PRIMARY', '' ),
			'package unique index'     => array( 'missing_index', self::PACKAGES_TABLE, 'package_type', '' ),
			'package credential index' => array( 'missing_index', self::PACKAGES_TABLE, 'provider_credential', '' ),
			'package provider index'   => array( 'missing_index', self::PACKAGES_TABLE, 'provider_identity', '' ),
			'attempt unique index'     => array( 'missing_index', self::ATTEMPTS_TABLE, 'webhook_target', '' ),
			'attempt phase-two index'  => array( 'missing_index', self::ATTEMPTS_TABLE, 'queue', '' ),
			'non-unique attempt index' => array( 'index_unique', self::ATTEMPTS_TABLE, 'webhook_target', false ),
			'changed column type'      => array( 'column_type', self::ATTEMPTS_TABLE, 'request_json', 'longtext' ),
			'nullable column'          => array( 'column_meta:nullable', self::ATTEMPTS_TABLE, 'request_json', true ),
			'changed column default'   => array( 'column_meta:default', self::PACKAGES_TABLE, 'branch', 'trunk' ),
			'missing auto increment'   => array( 'column_meta:extra', self::PACKAGES_TABLE, 'id', '' ),
			'prefixed index'           => array( 'index_prefix', self::ATTEMPTS_TABLE, 'queue', 10 ),
			'predecessor type column'  => array( 'predecessor_type', self::PACKAGES_TABLE, 'type', '' ),
		);
	}

	#[DataProvider( 'incompatible_schema_provider' )]
	public function test_current_schema_rejects_incompatible_schema_before_ddl( string $mutation, string $table, string $target, bool|int|string $value ): void {
		global $wpdb;

		$this->install_current_schema();
		$wpdb->rows[] = self::PRESERVED_ROW;
		if ( 'missing_column' === $mutation ) {
			unset( $wpdb->schema_tables[ $table ]['columns'][ $target ], $wpdb->schema_tables[ $table ]['columnMetadata'][ $target ] );
		} elseif ( 'missing_index' === $mutation ) {
			unset( $wpdb->schema_tables[ $table ]['indexes'][ $target ] );
		} elseif ( 'index_unique' === $mutation && is_bool( $value ) ) {
			$wpdb->schema_tables[ $table ]['indexes'][ $target ]['unique'] = $value;
		} elseif ( 'column_type' === $mutation && is_string( $value ) ) {
			$wpdb->schema_tables[ $table ]['columns'][ $target ] = $value;
		} elseif ( 'column_meta:nullable' === $mutation && is_bool( $value ) ) {
			$wpdb->schema_tables[ $table ]['columnMetadata'][ $target ]['nullable'] = $value;
		} elseif ( 'column_meta:default' === $mutation && is_string( $value ) ) {
			$wpdb->schema_tables[ $table ]['columnMetadata'][ $target ]['default'] = $value;
		} elseif ( 'column_meta:extra' === $mutation && is_string( $value ) ) {
			$wpdb->schema_tables[ $table ]['columnMetadata'][ $target ]['extra'] = $value;
		} elseif ( 'index_prefix' === $mutation && is_int( $value ) ) {
			$wpdb->schema_tables[ $table ]['indexes'][ $target ]['prefixes'][0] = $value;
		} elseif ( 'predecessor_type' === $mutation ) {
			$this->restore_predecessor_type_column();
		} else {
			self::fail( 'Unhandled schema mutation: ' . $mutation );
		}

		$database = new Database();
		foreach ( array( 'first attempt', 'cached retry' ) as $label ) {
			self::assert_lifecycle_failure( static fn () => $database->install(), 'incompatible_schema', null, $label );
		}
		self::assert_no_schema_mutations( $wpdb );
		self::assertSame( array( self::PRESERVED_ROW ), $wpdb->rows );
		self::assert_option( Database::VERSION_OPTION, '16.0' );
		self::assertFalse( $database->is_ready() );
		if ( 'column_type' === $mutation ) {
			self::assertSame( $value, $wpdb->schema_tables[ $table ]['columns'][ $target ] );
		}
	}

	/** @return array<string, array{mixed, string}> */
	public static function rejected_version_provider(): array {
		return array(
			'schema 13 retired'  => array( '13.0', 'unsupported_old_schema' ),
			'schema 14 retired'  => array( '14.0', 'unsupported_old_schema' ),
			'malformed'          => array( 'not-a-version', 'malformed_schema_version' ),
			'pre-preservation'   => array( '4.0', 'unsupported_old_schema' ),
			'previous contract'  => array( '5.0', 'unsupported_old_schema' ),
			'older hard cut'     => array( '6.5', 'unsupported_old_schema' ),
			'previous hard cut'  => array( '7.0', 'unsupported_old_schema' ),
			'untagged schema 8'  => array( '8.0', 'unsupported_old_schema' ),
			'untagged schema 9'  => array( '9.0', 'unsupported_old_schema' ),
			'beta schema 10'     => array( '10.0', 'unsupported_old_schema' ),
			'beta schema 11'     => array( '11.0', 'unsupported_old_schema' ),
			'beta schema 12'     => array( '12.0', 'unsupported_old_schema' ),
			'unknown transition' => array( '10.5', 'unknown_schema_version' ),
			'newer'              => array( '17.0', 'newer_schema' ),
			'wrong type'         => array( 5, 'malformed_schema_version' ),
		);
	}

	#[DataProvider( 'rejected_version_provider' )]
	public function test_rejected_version_fails_before_ddl_or_data_mutation( mixed $version, string $reason ): void {
		global $ran_booster_storage_test_options, $wpdb;

		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = $version;
		$wpdb->rows[] = self::PRESERVED_ROW;

		$failure = self::assert_lifecycle_failure( static fn () => ( new Database() )->maybe_upgrade(), $reason );
		self::assertSame( DatabaseLifecycleFailure::REQUIREMENT, $failure->getMessage() );
		self::assert_no_schema_mutations( $wpdb );
		self::assertSame( array( self::PRESERVED_ROW ), $wpdb->rows );
		self::assert_option( Database::VERSION_OPTION, $version );
	}

	/** @return array<string, array{string, string, ?string, ?string}> */
	public static function install_failure_provider(): array {
		return array(
			'wrong engine on current schema' => array( 'wrong_engine', 'wrong_storage_engine', null, '16.0' ),
			'unreadable attempt table'       => array( 'unreadable_attempt', 'schema_read_failed', 'database details', '16.0' ),
			'post-delta non-InnoDB table'    => array( 'post_delta_engine', 'wrong_storage_engine', null, null ),
			'absent written version'         => array( 'version_verification', 'version_verification_failed', null, null ),
		);
	}

	#[DataProvider( 'install_failure_provider' )]
	public function test_install_failures_preserve_readiness_and_version_boundaries( string $scenario, string $reason, ?string $forbidden_text, ?string $expected_version ): void {
		global $ran_booster_storage_test_option_apply_write, $wpdb;

		if ( 'wrong_engine' === $scenario ) {
			$this->install_current_schema();
			$wpdb->schema_tables[ self::ATTEMPTS_TABLE ]['engine'] = 'MyISAM';
		} elseif ( 'unreadable_attempt' === $scenario ) {
			$this->install_current_schema();
			$wpdb->successful_reads_before_failure = 2;
		} elseif ( 'post_delta_engine' === $scenario ) {
			$wpdb->schema_engine = 'MyISAM';
		} else {
			$ran_booster_storage_test_option_apply_write = false;
		}

		$database = new Database();
		self::assert_lifecycle_failure( static fn () => $database->install(), $reason, $forbidden_text );
		self::assertFalse( $database->is_ready() );
		if ( 'unreadable_attempt' === $scenario ) {
			self::assertSame( array(), $wpdb->schemas );
		}
		self::assert_option( Database::VERSION_OPTION, $expected_version );
	}

	public function test_version_write_failure_is_cached_and_retryable_with_anew_lifecycle(): void {
		global $ran_booster_storage_test_option_apply_write, $ran_booster_storage_test_option_write_result, $ran_booster_storage_test_options;

		( new Database() )->install();
		unset( $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
		$ran_booster_storage_test_option_apply_write  = false;
		$ran_booster_storage_test_option_write_result = false;
		$database                                     = new Database();

		foreach ( array( 'first attempt', 'cached retry' ) as $label ) {
			self::assert_lifecycle_failure( static fn () => $database->install(), 'version_write_failed', null, $label );
		}
		self::assert_option( Database::VERSION_OPTION, null );

		$ran_booster_storage_test_option_apply_write  = true;
		$ran_booster_storage_test_option_write_result = true;
		( new Database() )->install();
		self::assert_option( Database::VERSION_OPTION, '16.0' );
	}

	/** @return array<string, array{bool, string}> */
	public static function version_comparison_provider(): array {
		return array(
			'failed write readback'         => array( false, 'version_write_failed' ),
			'successful write verification' => array( true, 'version_verification_failed' ),
		);
	}

	#[DataProvider( 'version_comparison_provider' )]
	public function test_version_comparison_reads_expected_version_before_option_filter( bool $write_result, string $reason ): void {
		global $ran_booster_storage_test_option_write_result;

		$original_version                                = Database::$booster_db_version;
		$version_reads                                   = 0;
		$ran_booster_storage_test_option_write_result    = $write_result;
		$GLOBALS['ran_booster_storage_test_option_read'] = static function ( string $option ) use ( &$version_reads ): void {
			if ( Database::VERSION_OPTION !== $option || 2 !== ++$version_reads ) {
				return;
			}

			// Model an option filter changing both the expected version and returned option.
			Database::$booster_db_version                           = '999.0';
			$GLOBALS['ran_booster_storage_test_options'][ $option ] = '999.0';
		};

		try {
			self::assert_lifecycle_failure( static fn () => ( new Database() )->install(), $reason );
			self::assertSame( 2, $version_reads );
			self::assertSame( '999.0', Database::$booster_db_version );
		} finally {
			Database::$booster_db_version = $original_version;
			unset( $GLOBALS['ran_booster_storage_test_option_read'] );
		}
	}

	public function test_exact_predecessor_backfills_valid_identity_without_hydration_and_preserves_history(): void {
		global $wpdb;

		$this->install_current_schema( '13.0' );
		$this->restore_predecessor_type_column();
		unset( $wpdb->schema_tables[ self::PACKAGES_TABLE ]['columns']['adoption_token'], $wpdb->schema_tables[ self::PACKAGES_TABLE ]['columnMetadata']['adoption_token'] );
		$wpdb->rows = array(
			array(
				'id'                     => 1,
				'type'                   => 1,
				'package'                => 'example/example.php',
				'provider'               => 'gh',
				'provider_repository_id' => '001:opaque',
				'private'                => 'broken',
			),
			array(
				'id'                     => 2,
				'type'                   => 2,
				'package'                => 'theme',
				'provider'               => 'INVALID',
				'provider_repository_id' => '123',
			),
		);
		$this->historical_identity_upgrade();

		self::assert_option( Database::VERSION_OPTION, '13.0' );
		self::assertTrue( AdoptionIdentity::matches( (string) $wpdb->stored_rows()[0]['adoption_token'], 'gh', '001:opaque' ) );
		self::assertNull( $wpdb->stored_rows()[1]['adoption_token'] );
		self::assertContains( 'ALTER TABLE `wp_ran_booster_packages` CHANGE COLUMN type package_type tinyint(3) unsigned NOT NULL, ADD adoption_token varchar(643) DEFAULT NULL', $wpdb->queries );
		self::assertSame( 1, $wpdb->stored_rows()[0]['package_type'] );
		self::assertSame( 2, $wpdb->stored_rows()[1]['package_type'] );
		self::assertSame( 'broken', $wpdb->stored_rows()[0]['private'] );
		self::assertStringNotContainsString( 'UPDATE `wp_ran_booster_deployment_attempts`', implode( "\n", $wpdb->queries ) );
	}

	public function test_prior_candidate_interrupted_ddl_renames_without_reminting(): void {
		global $wpdb;

		$this->install_current_schema( '13.0' );
		$this->restore_predecessor_type_column();
		$token      = AdoptionIdentity::create( 'gh', 'opaque' );
		$wpdb->rows = array(
			array(
				'id'                     => 1,
				'type'                   => 2,
				'provider'               => 'gh',
				'provider_repository_id' => 'opaque',
				'adoption_token'         => $token,
			),
		);
		$this->historical_identity_upgrade();

		self::assertSame( $token, $wpdb->stored_rows()[0]['adoption_token'] );
		self::assertSame( 2, $wpdb->stored_rows()[0]['package_type'] );
		self::assertArrayNotHasKey( 'type', $wpdb->stored_rows()[0] );
		self::assertContains( 'ALTER TABLE `wp_ran_booster_packages` CHANGE COLUMN type package_type tinyint(3) unsigned NOT NULL', $wpdb->queries );
		self::assertSame( array( 'package_type', 'package' ), $wpdb->schema_tables[ self::PACKAGES_TABLE ]['indexes']['package_type']['columns'] );
	}

	public function test_impossible_renamed_predecessor_without_token_is_not_repaired(): void {
		global $wpdb;

		$this->install_current_schema( '13.0' );
		unset( $wpdb->schema_tables[ self::PACKAGES_TABLE ]['columns']['adoption_token'], $wpdb->schema_tables[ self::PACKAGES_TABLE ]['columnMetadata']['adoption_token'] );
		self::assert_lifecycle_failure( fn () => $this->historical_identity_upgrade(), 'incompatible_schema' );
		self::assertSame( array(), $wpdb->queries );
		self::assert_option( Database::VERSION_OPTION, '13.0' );
	}

	public function test_historical_identity_retry_and_current_install_preserve_already_assigned_identity(): void {
		global $wpdb, $ran_booster_storage_test_options;

		$this->install_current_schema( '13.0' );
		$wpdb->rows = array(
			array(
				'id'                     => 1,
				'provider'               => 'bb',
				'provider_repository_id' => '{opaque}',
				'adoption_token'         => null,
			),
		);
		$this->historical_identity_upgrade();
		$token = $wpdb->stored_rows()[0]['adoption_token'];
		self::assertIsString( $token );
		$this->historical_identity_upgrade();
		self::assertSame( $token, $wpdb->stored_rows()[0]['adoption_token'] );

		$wpdb->rows[0]['adoption_token']                              = null;
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = Database::$booster_db_version;
		( new Database() )->install();
		self::assertNull( $wpdb->stored_rows()[0]['adoption_token'], 'Current schemas never silently remint a missing token.' );
	}

	public function test_identity_backfill_failure_rolls_back_and_keeps_previous_marker(): void {
		global $wpdb;

		$this->install_current_schema( '13.0' );
		$wpdb->rows                   = array(
			array(
				'id'                     => 1,
				'provider'               => 'gh',
				'provider_repository_id' => '123',
				'adoption_token'         => null,
			),
		);
		$wpdb->query_failure_contains = 'COMMIT';
		self::assert_lifecycle_failure( fn () => $this->historical_identity_upgrade(), 'identity_commit_failed' );
		self::assertNull( $wpdb->stored_rows()[0]['adoption_token'] );
		self::assert_option( Database::VERSION_OPTION, '13.0' );
	}

	public function test_recovery_readiness_pins_and_qualifies_database(): void {
		global $wpdb;

		$this->install_current_schema();
		$wpdb->dbh          = new StorageTestMysqli( $wpdb );
		$wpdb->read_queries = array();
		$result             = ( new Database() )->require_recovery_ready();
		self::assertSame( $wpdb->database_name, $result['database'] );
		self::assertSame( $wpdb->dbh, $result['handle'] );
		self::assertSame( '41', $result['thread_id'] );
		self::assertContains( 'SHOW COLUMNS FROM `' . $wpdb->database_name . '`.`wp_ran_booster_packages`', $wpdb->read_queries );
		self::assertContains( 'SHOW INDEX FROM `' . $wpdb->database_name . '`.`wp_ran_booster_deployment_attempts`', $wpdb->read_queries );
	}

	public function test_first_recovery_readiness_rejects_database_switch_during_capability_probe(): void {
		global $wpdb;

		$this->install_current_schema();
		$connection                 = StorageTestWpdb::create();
		$connection->on_get_results = static function ( string $query, Closure $fallback ) use ( $connection ): ?array {
			$rows = $fallback( $query );
			if ( 'SHOW ENGINES' === $query ) {
				$connection->database_name = 'other';
			}

			return $rows;
		};
		$connection->schema_tables  = $wpdb->schema_tables;
		self::assert_lifecycle_failure( static fn () => ( new Database( $connection ) )->require_recovery_ready(), 'schema_read_failed' );
		self::assertSame( 'other', $connection->database_name );
		self::assertSame( array( 'SELECT DATABASE() AS db_name', 'SHOW ENGINES', 'SELECT DATABASE() AS db_name' ), $connection->read_queries );
		self::assertSame( array(), $connection->queries );
	}

	public function test_recovery_readiness_entry_capture_failures_preserve_compatibility_precedence(): void {
		global $wpdb;

		$wpdb->database_name = '';
		$wpdb->server_info   = '5.7.44';
		self::assert_compatibility_failure( static fn () => ( new Database() )->require_recovery_ready(), 'unsupported_version' );
		self::assertSame( array( 'SELECT DATABASE() AS db_name' ), $wpdb->read_queries );

		$wpdb->server_info  = '8.4.6';
		$wpdb->read_queries = array();
		self::assert_lifecycle_failure( static fn () => ( new Database() )->require_recovery_ready(), 'schema_read_failed' );
		self::assertSame( array( 'SELECT DATABASE() AS db_name', 'SHOW ENGINES' ), $wpdb->read_queries );
	}

	/** @return array<string, array{int, string}> */
	public static function readiness_drift_provider(): array {
		return array(
			'after version'        => array( 3, 'database' ),
			'after package schema' => array( 4, 'handle' ),
			'after attempt schema' => array( 5, 'prefix' ),
		);
	}

	#[DataProvider( 'readiness_drift_provider' )]
	public function test_recovery_readiness_rejects_session_drift( int $read, string $drift ): void {
		global $wpdb;

		$this->install_current_schema();
		$wpdb->dbh                  = (object) array();
		$count                      = 0;
		$wpdb->before_database_read = static function () use ( $wpdb, &$count, $read, $drift ): void {
			if ( ++$count !== $read ) {
				return;
			}
			if ( 'database' === $drift ) {
				$wpdb->database_name = 'other';
			} elseif ( 'handle' === $drift ) {
				$wpdb->dbh = (object) array();
			} else {
				$wpdb->prefix = 'other_';
			}
		};
		self::assert_lifecycle_failure( static fn () => ( new Database() )->require_recovery_ready(), 'schema_read_failed' );
	}

	public function test_recovery_readiness_never_migrates_or_repairs_tables(): void {
		global $wpdb, $ran_booster_storage_test_options;

		$this->install_current_schema( '13.0' );
		self::assert_lifecycle_failure( static fn () => ( new Database() )->require_recovery_ready(), 'unsupported_old_schema' );
		self::assertSame( array(), $wpdb->queries );
		self::assert_option( Database::VERSION_OPTION, '13.0' );

		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = Database::$booster_db_version;
		unset( $wpdb->schema_tables[ Database::attempt_table_name() ] );
		self::assert_lifecycle_failure( static fn () => ( new Database() )->require_recovery_ready(), null );
		self::assertArrayNotHasKey( Database::attempt_table_name(), $wpdb->schema_tables );
		self::assertSame( array(), $wpdb->queries );
	}

	public function test_schema_fifteen_upgrade_adds_index_stays_idempotent_and_rejects_corrupt_table(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$this->install_current_schema( '15.0' );
		unset( $wpdb->schema_tables[ self::PACKAGES_TABLE ]['indexes']['provider_credential'] );
		$wpdb->rows[] = array(
			'id'            => 1,
			'package'       => 'preserved/plugin.php',
			'provider'      => 'gh',
			'credential_id' => 'CredA',
		);

		$database = new Database();
		self::assertFalse( $database->is_ready() );
		$database->maybe_upgrade();

		self::assertTrue( $database->is_ready() );
		self::assert_option( Database::VERSION_OPTION, '16.0', 'in-place upgrade' );
		self::assertSame( array(), $wpdb->schemas, 'in-place upgrade' );
		self::assertSame( array( 'ALTER TABLE `wp_ran_booster_packages` ADD KEY provider_credential (provider, credential_id)' ), $wpdb->queries, 'in-place upgrade' );
		self::assertSame( array( 'provider', 'credential_id' ), $wpdb->schema_tables[ self::PACKAGES_TABLE ]['indexes']['provider_credential']['columns'] ?? null );
		self::assertFalse( $wpdb->schema_tables[ self::PACKAGES_TABLE ]['indexes']['provider_credential']['unique'] ?? true );
		self::assertCount( 1, $wpdb->rows );

		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = '15.0';
		$wpdb->queries = array();
		( new Database() )->maybe_upgrade();
		self::assert_option( Database::VERSION_OPTION, '16.0', 'idempotent retry' );
		self::assert_no_schema_mutations( $wpdb, 'idempotent retry' );

		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = '15.0';
		unset( $wpdb->schema_tables[ self::PACKAGES_TABLE ]['indexes']['provider_credential'], $wpdb->schema_tables[ self::PACKAGES_TABLE ]['indexes']['provider_identity'] );
		self::assert_lifecycle_failure( static fn () => ( new Database() )->maybe_upgrade(), 'incompatible_schema', null, 'corrupt package table' );
		self::assert_option( Database::VERSION_OPTION, '15.0', 'corrupt package table' );
		self::assert_no_schema_mutations( $wpdb, 'corrupt package table' );
	}

	public function test_inspect_table_storage_handles_lower_case_table_names_one_without_poisoning_core_readiness(): void {
		global $wpdb;

		self::configure_prefix( $wpdb, 'WP_', 1 );
		$database = new Database( $wpdb );
		$database->install();
		self::assertTrue( $database->is_ready() );

		$inspected = $database->inspect_table_storage( 'WP_ran_booster_packages' );
		self::assertArrayHasKey( 'id', $inspected['columns'] );
		self::assertSame( array( true, array( 'id' ) ), $inspected['indexes']['PRIMARY'] ?? null );

		// A failing optional-table inspection must never poison Core readiness.
		self::assert_lifecycle_failure( static fn () => $database->inspect_table_storage( 'WP_ran_booster_activity' ), 'schema_read_failed' );
		self::assertTrue( $database->is_ready() );
	}

	private static function bind_global_wpdb( wpdb $connection ): void {
		global $wpdb;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Focused WordPress database test double.
		$wpdb = $connection;
	}

	private static function drop_in_connection(
		string $server_info = '8.4.6',
		?string $live_version = null,
		?string $live_comment = self::MYSQL_COMMENT,
		?wpdb $connection = null
	): wpdb {
		$connection                     ??= new wpdb();
		$connection->dbh                  = self::mysqli_handle();
		$connection->server_info          = $server_info;
		$connection->live_version         = $live_version;
		$connection->live_version_comment = $live_comment;

		return $connection;
	}

	/**
	 * @template T of DatabaseLifecycleFailure|DatabaseCompatibilityFailure
	 * @param callable(): mixed $operation
	 * @param class-string<T>   $exception_class
	 * @return T
	 */
	private static function assert_database_failure( callable $operation, string $exception_class, ?string $reason, ?string $forbidden_text = null, string $label = '' ): DatabaseLifecycleFailure|DatabaseCompatibilityFailure {
		$message = '' !== $label
			? sprintf( '%s: expected %s (%s).', $label, $exception_class, $reason ?? 'any' )
			: sprintf( 'Expected %s (%s).', $exception_class, $reason ?? 'any' );
		$failure = self::assert_throws( $exception_class, $operation, $message );
		if ( null !== $reason ) {
			self::assertSame( $reason, $failure->reason(), $label );
		}
		if ( null !== $forbidden_text ) {
			self::assertStringNotContainsString( $forbidden_text, $failure->getMessage(), $label );
		}

		return $failure;
	}

	/** @param callable(): mixed $operation */
	private static function assert_lifecycle_failure( callable $operation, ?string $reason, ?string $forbidden_text = null, string $label = '' ): DatabaseLifecycleFailure {
		return self::assert_database_failure( $operation, DatabaseLifecycleFailure::class, $reason, $forbidden_text, $label );
	}

	/** @param callable(): mixed $operation */
	private static function assert_compatibility_failure( callable $operation, string $reason, ?string $forbidden_text = null, string $label = '' ): DatabaseCompatibilityFailure {
		return self::assert_database_failure( $operation, DatabaseCompatibilityFailure::class, $reason, $forbidden_text, $label );
	}

	private static function assert_drop_in_failure( Database $database, string $reason = 'database_drop_in', string $label = '' ): void {
		$failure = self::assert_compatibility_failure( static fn () => $database->require_supported(), $reason, null, $label );
		self::assertSame( DatabaseCompatibilityFailure::REQUIREMENT, $failure->getMessage(), $label );
	}

	/** @param list<object>|null $live_version_rows */
	private static function assert_incompatible_drop_in(
		string $label,
		string $expected_reason,
		string $live_version = '8.4.6',
		?string $live_comment = self::MYSQL_COMMENT,
		string $server_info = '8.4.6',
		?string $innodb_transactions = 'YES',
		?array $live_version_rows = null,
		bool $fail_live_version_probe = false,
		bool $fail_engines_probe = false
	): void {
		$connection                          = self::drop_in_connection( $server_info, $live_version, $live_comment );
		$connection->innodb_transactions     = $innodb_transactions;
		$connection->live_version_rows       = $live_version_rows;
		$connection->fail_live_version_probe = $fail_live_version_probe;
		$connection->fail_engines_probe      = $fail_engines_probe;

		self::assert_drop_in_failure( new Database( $connection ), $expected_reason, $label );
	}

	private static function assert_recovery_unlink_unsupported( Database $database, string $identifier, string $token, string $digest, string $label = '' ): void {
		$guard   = new ArrayObject( array( 'called' => false ) );
		$failure = self::assert_throws(
			PackageStorageFailure::class,
			static fn () => ( new PluginRepository( $database ) )->recover_unlink(
				$identifier,
				$token,
				$digest,
				static function () use ( $guard ): void {
					$guard['called'] = true;
				}
			),
			'' !== $label ? $label . ': expected guarded unlink to reject unverified storage.' : 'Expected guarded unlink to reject unverified storage.'
		);
		self::assertFalse( (bool) $guard['called'], '' !== $label ? $label . ': unverified storage must never enter guarded recovery.' : 'Unverified storage must never enter guarded recovery.' );
		self::assertTrue( $failure->is_database_unsupported(), $label );
	}

	private static function assert_no_schema_mutations( wpdb $connection, string $label = '' ): void {
		self::assertSame( array(), $connection->schemas, $label );
		self::assertSame( array(), $connection->queries, $label );
	}

	private static function assert_no_drop_in_queries( wpdb $connection, string $label = '' ): void {
		self::assertSame( array(), $connection->queries, $label );
		self::assertSame( array(), $connection->read_queries, $label );
	}

	private static function assert_option( string $option, mixed $expected, string $label = '' ): void {
		global $ran_booster_storage_test_options;

		if ( null === $expected ) {
			self::assertArrayNotHasKey( $option, $ran_booster_storage_test_options, $label );
		} else {
			self::assertSame( $expected, $ran_booster_storage_test_options[ $option ] ?? null, $label );
		}
	}

	/** @return list<object> */
	private static function innodb_engine_rows(): array {
		return array(
			(object) array(
				'Engine'  => 'InnoDB',
				'Support' => 'DEFAULT',
			),
		);
	}

	private static function configure_prefix( wpdb $wpdb, string $prefix, ?int $lower_case_mode = null ): void {
		$wpdb->prefix      = $prefix;
		$wpdb->base_prefix = $prefix;
		$wpdb->options     = $prefix . 'options';
		if ( null !== $lower_case_mode ) {
			$wpdb->lower_case_table_names = $lower_case_mode;
		}
	}

	private static function rename_schema_table( wpdb $wpdb, string $from, string $to ): void {
		$wpdb->schema_tables[ $to ] = $wpdb->schema_tables[ $from ];
		unset( $wpdb->schema_tables[ $from ] );
	}

	private static function mysqli_handle(): mysqli {
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- An unconnected handle exercises WordPress's native driver contract.
		return new mysqli();
	}

	private static function assert_drop_in_compatible_and_lazy_capabilities( string $drop_in, string $real_target ): void {
		$compatible_cases = array(
			'Single-connection MySQL 8.4 drop-in'    => array( '8.4.6', '8.4.6', self::MYSQL_COMMENT, false ),
			'MariaDB 10.11 drop-in with wire prefix' => array( '5.5.5-10.11.13-MariaDB-0ubuntu0.24.04.1', '10.11.13-MariaDB-0ubuntu0.24.04.1', 'mariadb.org binary distribution', false ),
			'Percona Server 8.0 drop-in'             => array( '8.0.36-28', '8.0.36-28', 'Percona Server (GPL), Release 28', false ),
			'Percona Server 8.4 drop-in'             => array( '8.4.4-4', '8.4.4-4', 'Percona Server (GPL), Release 4', false ),
			'Symlinked single-connection drop-in'    => array( '8.4.6', '8.4.6', self::MYSQL_COMMENT, true ),
		);
		foreach ( $compatible_cases as $label => [$server_info, $live_version, $live_comment, $symlink] ) {
			if ( $symlink ) {
				self::write_fixture_file( $real_target, self::DEFAULT_DROP_IN_MARKER );
				self::remove_fixture_file( $drop_in );
				self::assertTrue( symlink( $real_target, $drop_in ) );
				clearstatcache( true, $drop_in );
			}
			$connection                     = self::drop_in_connection( $server_info, $live_version, $live_comment, $symlink ? new class() extends wpdb {} : null );
			$connection->read_connection_id = '41';
			$connection->last_error         = 'previous error';

			$database = new Database( $connection );
			$database->require_supported();
			self::assertTrue( $database->is_supported(), $label );
			self::assertContains( self::PROBE_SELECT, $connection->read_queries, $label );
			self::assertSame( self::PROBE_QUERIES, $connection->queries, $label );
			self::assertSame( 'previous error', $connection->last_error, $label );
		}

		self::remove_fixture_file( $drop_in );
		self::remove_fixture_file( $real_target );
		self::write_fixture_file( $drop_in, self::DEFAULT_DROP_IN_MARKER );

		$lazy_cases = array(
			'Lazy empty db_server_info on MySQL 8.4 passes' => array( false, '8.4.6', '' ),
			'Lazy throwing db_server_info on MySQL 8.4 passes' => array( true, '8.4.6', '' ),
			'Lazy empty db_server_info on MySQL 5.7 fails version' => array( false, '5.7.44', 'unsupported_version' ),
		);
		foreach ( $lazy_cases as $label => [$throws_before_query, $server_info, $expected_failure] ) {
			$connection                          = self::drop_in_connection( $server_info, $server_info );
			$connection->lazy_server_info        = ! $throws_before_query;
			$connection->lazy_server_info_throws = $throws_before_query;

			$database = new Database( $connection );
			if ( '' === $expected_failure ) {
				$database->require_supported();
				self::assertSame( 1, $connection->capability_reads, $label );
			} else {
				self::assert_drop_in_failure( $database, $expected_failure, $label );
			}
		}
	}

	private static function assert_drop_in_incompatible_and_probe_anomalies(): void {
		$valid_row      = (object) array(
			'version'             => '8.4.6',
			'comment'             => self::MYSQL_COMMENT,
			'probe_connection_id' => '41',
			'read_connection_id'  => '41',
		);
		$non_string_row = (object) array(
			'version' => 846,
			'comment' => self::MYSQL_COMMENT,
		);
		self::assert_incompatible_drop_in( 'Spoofed server_info hiding old MySQL', 'unsupported_version', live_version: '5.7.44' );
		self::assert_incompatible_drop_in( 'Spoofed server_info hiding SQLite', 'database_drop_in', live_version: '3.49.1 SQLite', live_comment: 'SQLite' );
		self::assert_incompatible_drop_in( 'Spoofed server_info hiding MariaDB', 'database_drop_in', live_version: '10.11.13-MariaDB', live_comment: 'mariadb.org binary distribution' );
		self::assert_incompatible_drop_in( 'Percona Server 5.7 below floor drop-in', 'unsupported_version', live_version: '5.7.44-48', live_comment: 'Percona Server (GPL), Release 48' );
		self::assert_incompatible_drop_in( 'TiDB server comment behind drop-in', 'database_drop_in', live_version: '8.0.11', live_comment: 'TiDB Server (Apache License 2.0)' );
		self::assert_incompatible_drop_in( 'PostgreSQL comment behind drop-in', 'database_drop_in', live_comment: 'PostgreSQL translation layer' );
		self::assert_incompatible_drop_in( 'Null @@version_comment behind drop-in', 'database_drop_in', live_comment: null );
		self::assert_incompatible_drop_in( 'Empty @@version_comment behind drop-in', 'database_drop_in', live_comment: '   ' );
		self::assert_incompatible_drop_in( 'Reverse spoof MariaDB hiding MySQL', 'database_drop_in', server_info: '10.11.13-MariaDB' );
		self::assert_incompatible_drop_in( 'Missing Transactions flag behind drop-in', 'database_drop_in', innodb_transactions: null );
		self::assert_incompatible_drop_in( 'Non-transactional InnoDB behind drop-in', 'innodb_unavailable', innodb_transactions: 'NO' );
		self::assert_incompatible_drop_in( 'Zero @@version rows behind drop-in', 'database_drop_in', live_version_rows: array() );
		self::assert_incompatible_drop_in( 'Two @@version rows behind drop-in', 'database_drop_in', live_version_rows: array( $valid_row, $valid_row ) );
		self::assert_incompatible_drop_in( 'Non-string @@version behind drop-in', 'database_drop_in', live_version_rows: array( $non_string_row ) );
		self::assert_incompatible_drop_in( 'SQLite translator failing @@version', 'database_drop_in', fail_live_version_probe: true );
		self::assert_incompatible_drop_in( 'SHOW ENGINES error behind drop-in', 'database_drop_in', fail_engines_probe: true );

		$connection                    = self::drop_in_connection();
		$connection->swap_probe_handle = true;
		self::assert_drop_in_failure( new Database( $connection ), 'database_drop_in', 'swapped probe handle' );
		self::assertSame( 'SET @ran_booster_probe := NULL', end( $connection->queries ), 'swapped probe handle cleanup' );

		$connection->query_failure_contains = 'SET @ran_booster_probe := CONNECTION_ID()';
		$connection->last_error             = 'previous error';
		$reads                              = $connection->read_queries;
		self::assert_drop_in_failure( new Database( $connection ), 'database_drop_in', 'failed session write' );
		self::assertSame( $reads, $connection->read_queries, 'failed session write must not read' );
		self::assertSame( 'SET @ran_booster_probe := NULL', end( $connection->queries ), 'failed session write cleanup' );
		self::assertSame( 'previous error', $connection->last_error, 'failed session write restores last_error' );

		$connection->query_failure_contains = null;
		$connection->probe_write_error      = 'database details must not escape';
		self::assert_drop_in_failure( new Database( $connection ), 'database_drop_in', 'probe write error' );
		self::assertSame( $reads, $connection->read_queries, 'probe write error must not read' );
		self::assertSame( 'previous error', $connection->last_error, 'probe write error restores last_error' );
	}

	private static function assert_drop_in_handle_and_routing_rejections(): void {
		$connection = new wpdb();
		self::assert_drop_in_failure( new Database( $connection ), 'database_drop_in', 'null handle' );
		$invalid_handles = array(
			'int handle'      => 1,
			'stdClass handle' => new stdClass(),
		);
		foreach ( $invalid_handles as $label => $handle ) {
			$connection->dbh = $handle;
			self::assert_drop_in_failure( new Database( $connection ), 'database_drop_in', $label );
		}
		unset( $connection->dbh );
		self::assert_drop_in_failure( new Database( $connection ), 'database_drop_in', 'unset handle' );
		self::assertSame( array(), $connection->queries );

		$non_native = new class() {
			public function db_server_info(): string {
				return '8.4.6';
			}
			public function query(): int {
				throw new LogicException( 'Unexpected query on a connection with no handle.' );
			}
			/** @return list<object> */
			public function get_results(): array {
				throw new LogicException( 'Unexpected read on a connection with no handle.' );
			}
		};
		self::assert_drop_in_failure( new Database( $non_native ), 'database_drop_in', 'non-native connection' );

		$handle      = self::mysqli_handle();
		$connections = array(
			'dbhs property'         => new class() extends wpdb {
				/** @var list<mysqli> */
				public array $dbhs = array();
			},
			'ludicrous_servers'     => new class() extends wpdb {
				/** @var list<string> */
				public array $ludicrous_servers = array();
			},
			'determine_dataset'     => new class() extends wpdb {
				public function determine_dataset(): string {
					return 'default';
				}
			},
			'instance pool'         => new class( array( $handle ) ) extends wpdb {
				/** @param list<mysqli> $pool */
				public function __construct( public array $pool ) {}
			},
			'static pool'           => new class( $handle ) extends wpdb {
				/** @var list<mysqli> */
				public static array $pool = array();
				public function __construct( mysqli $handle ) {
					self::$pool = array( $handle );
				}
			},
			'redeclared dbh'        => new class() extends wpdb {
				public mixed $dbh = null;
			},
			'overridden db_connect' => new class() extends wpdb {
				public function db_connect( $allow_bail = true ): bool {
					unset( $allow_bail );
					return false;
				}
			},
		);
		foreach ( $connections as $label => $candidate ) {
			$candidate->dbh = $handle;
			self::assert_drop_in_failure( new Database( $candidate ), 'database_drop_in', $label );
			self::assert_no_drop_in_queries( $candidate, $label );
		}
	}

	private static function assert_drop_in_property_hook_isolation( string $drop_in ): void {
		// Keep PHP 8.4 syntax inside the version-gated fixture.
		self::assertFalse( class_exists( 'RAN_Booster_Hooked_Routing_Wpdb', false ) );
		self::assertFalse( class_exists( 'RAN_Booster_Hooked_Pool_Wpdb', false ) );
		$template = <<<'PHP'
			class %s extends wpdb {
				public int $getter_calls = 0;
				public string $canary = '' {
					get {
						++$this->getter_calls;
						if ( $this->throw_on_get ) {
							throw new RuntimeException( 'Unexpected property getter.' );
						}
						return $this->canary;
					}
				}
				public array $%s;

				public function __construct( private bool $throw_on_get, mysqli $handle ) {
					$this->prefix = '';
					$this->dbh    = $handle;
					$this->%s     = array( $handle );
				}
			}
			PHP;
		$source   = "<?php\n"
			. sprintf( $template, 'RAN_Booster_Hooked_Routing_Wpdb', 'read_dbh', 'read_dbh' ) . "\n"
			. sprintf( $template, 'RAN_Booster_Hooked_Pool_Wpdb', 'pool', 'pool' ) . "\n"
			. "return array( 'routing' => RAN_Booster_Hooked_Routing_Wpdb::class, 'pool' => RAN_Booster_Hooked_Pool_Wpdb::class );\n";

		self::write_fixture_file( $drop_in, $source );
		$classes = require $drop_in;
		self::assertIsArray( $classes );
		$cases = array(
			'routing marker'                => array( 'routing', false ),
			'routing marker, throwing hook' => array( 'routing', true ),
			'pool, throwing hook'           => array( 'pool', true ),
		);
		foreach ( $cases as $label => [$key, $throw_on_get] ) {
			$class = $classes[ $key ] ?? null;
			self::assertIsString( $class, $label );
			self::assertTrue( class_exists( $class, false ), $label );
			$connection = new $class( $throw_on_get, self::mysqli_handle() );
			self::assertInstanceOf( wpdb::class, $connection, $label );
			self::assert_compatibility_failure( static fn () => ( new Database( $connection ) )->require_recovery_ready(), 'database_drop_in', null, $label );
			self::assertSame( 0, get_mangled_object_vars( $connection )['getter_calls'], $label );
			self::assert_no_drop_in_queries( $connection, $label );
		}
		self::write_fixture_file( $drop_in, self::DEFAULT_DROP_IN_MARKER );
	}

	private function assert_drop_in_method_overrides_block_recovery(): void {
		$this->set_up();
		$admitted = self::drop_in_connection();
		self::bind_global_wpdb( $admitted );
		$database = new Database();
		$injected = new Database( $admitted );
		$database->install();
		$lifecycles = array(
			'default lifecycle'  => $database,
			'injected lifecycle' => $injected,
		);
		foreach ( $lifecycles as $label => $lifecycle ) {
			self::assert_lifecycle_failure( static fn () => $lifecycle->require_recovery_ready(), 'schema_read_failed', null, $label );
		}
		$admitted_reads = $admitted->read_queries;
		$overrides      = array(
			'get_results override' => new class() extends wpdb {
				public int $override_calls = 0;

				/** @return list<object>|null */
				public function get_results( $query = null, $output = 'OBJECT' ): ?array {
					++$this->override_calls;
					return parent::get_results( $query, $output );
				}
			},
			'update override'      => new class() extends wpdb {
				public int $override_calls = 0;

				public function update( $table, $data, $where, $format = null, $where_format = null ): int|false {
					++$this->override_calls;
					return parent::update( $table, $data, $where, $format, $where_format );
				}
			},
		);
		foreach ( $overrides as $label => $connection ) {
			$connection->dbh = self::mysqli_handle();
			self::bind_global_wpdb( $connection );
			foreach ( array( $database, $injected ) as $lifecycle ) {
				self::assert_recovery_unlink_unsupported( $lifecycle, 'fixture/fixture.php', 'fixture-token', 'fixture-digest', $label );
			}
			self::assert_drop_in_failure( $database, 'database_drop_in', $label );
			self::assertSame( 0, $connection->override_calls, $label );
			self::assert_no_drop_in_queries( $connection, $label );
			self::assertSame( array(), $connection->updates, $label );
			self::assertSame( $admitted_reads, $admitted->read_queries, $label );
		}
	}

	private function assert_drop_in_split_sessions_block_recovery(): void {
		$this->set_up();
		$native = self::drop_in_connection();
		self::bind_global_wpdb( $native );
		$native_db = new Database( $native );
		$native_db->install();
		self::assertSame( self::PROBE_QUERIES, $native->queries );

		$identifier   = 'example/example.php';
		$row          = array(
			'id'                     => 1,
			'package'                => $identifier,
			'package_type'           => 1,
			'provider'               => 'gh',
			'provider_repository_id' => 'repo',
			'adoption_token'         => 'gh:repo:12345678-1234-4234-8234-123456789abc',
			'source'                 => 'branch',
			'source_revision'        => 1,
		);
		$native->rows = array( $row );
		self::assert_lifecycle_failure( static fn () => $native_db->require_recovery_ready(), 'schema_read_failed' );

		// Model a split-session drop-in (ID 42) and a same-session unconnected native handle (ID 41).
		$recovery_cases = array(
			'split session'             => array( 42, true ),
			'unconnected native handle' => array( 41, false ),
		);
		foreach ( $recovery_cases as $label => [$read_connection_id, $expect_drop_in_failure] ) {
			$native->read_connection_id = $read_connection_id;
			$native->queries            = array();
			$candidate                  = new Database( $native );
			if ( $expect_drop_in_failure ) {
				self::assert_drop_in_failure( $candidate, 'database_drop_in', $label );
			}
			self::assert_recovery_unlink_unsupported( $candidate, $identifier, $row['adoption_token'], 'fixture-digest', $label );
			self::assertSame( self::PROBE_QUERIES, $native->queries, $label );
			self::assertSame( array( $row ), $native->rows, $label );
		}
	}

	/** @param callable(string, string): void $test */
	private function with_temp_wp_content_dir( callable $test, ?string $initial_drop_in_source = null ): void {
		self::assertFalse( defined( 'WP_CONTENT_DIR' ) );
		require_once __DIR__ . '/DatabaseDropInWpdb.php';

		$content_dir = sys_get_temp_dir() . '/ran-booster-db-dropin-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary WP_CONTENT_DIR fixture.
		self::assertTrue( mkdir( $content_dir, 0700 ) );
		$drop_in     = $content_dir . '/db.php';
		$real_target = $content_dir . '/real-db.php';
		try {
			if ( null !== $initial_drop_in_source ) {
				self::write_fixture_file( $drop_in, $initial_drop_in_source );
			}
			define( 'WP_CONTENT_DIR', $content_dir );
			$test( $drop_in, $real_target );
		} finally {
			foreach ( array( $drop_in, $real_target ) as $path ) {
				self::remove_fixture_file( $path );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up disposable WP_CONTENT_DIR.
			self::assertTrue( rmdir( $content_dir ) );
		}
	}

	private static function write_fixture_file( string $path, string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable db.php marker for capability verification.
		self::assertSame( strlen( $contents ), file_put_contents( $path, $contents ) );
		clearstatcache( true, $path );
	}

	private static function remove_fixture_file( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove disposable drop-in fixture path.
			self::assertTrue( unlink( $path ) );
			clearstatcache( true, $path );
		}
	}

	/** Historical schema-13 evidence remains test-only; public lifecycle rejects this version. */
	private function historical_identity_upgrade(): void {
		( new HistoricalIdentityMigration( new Database() ) )->migrate_adoption_identities( ran_booster_table_name(), Database::attempt_table_name() );
	}

	private function restore_predecessor_type_column(): void {
		global $wpdb;
		$table                           = &$wpdb->schema_tables[ self::PACKAGES_TABLE ];
		$table['columns']['type']        = $table['columns']['package_type'];
		$table['columnMetadata']['type'] = $table['columnMetadata']['package_type'];
		unset( $table['columns']['package_type'], $table['columnMetadata']['package_type'] );
		$table['indexes']['package_type']['columns'] = array( 'type', 'package' );
	}

	private function install_current_schema( ?string $version = null ): void {
		global $ran_booster_storage_test_options, $wpdb;

		( new Database() )->install();
		$wpdb->schemas = array();
		$wpdb->queries = array();
		if ( null !== $version ) {
			$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = $version;
		}
	}
}
