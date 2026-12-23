<?php

declare(strict_types=1);

namespace RAN\Tests\Storage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\Storage\Database;
use RAN\Admin\OnboardingPresenter;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\Storage\PackageMutationStatus;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;
use RuntimeException;
use RAN\Tests\RANBoosterTestCase;

require_once __DIR__ . '/StorageTestEnvironment.php';

#[CoversClass( Database::class )]
#[CoversClass( DatabaseLifecycleFailure::class )]
final class DatabaseSchemaMigrationTest extends RANBoosterTestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		global $ran_booster_storage_test_option_apply_write,
			$ran_booster_storage_test_option_write_result,
			$ran_booster_storage_test_options,
			$wpdb;

		$ran_booster_storage_test_options                 = array();
		$ran_booster_storage_test_option_apply_write      = true;
		$ran_booster_storage_test_option_write_result     = true;
		$GLOBALS['ran_booster_storage_test_schema_unset'] = true;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Focused WordPress database test double.
		$wpdb = StorageTestWpdb::create();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_storage_test_schema_unset'] );
		unset( $GLOBALS['ran_booster_test_add_option_failure'] );
	}

	public function test_partial_capability_connection_keeps_current_schema_readiness_but_cannot_install(): void {
		global $ran_booster_storage_test_options;
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = Database::$booster_db_version;
		$connection = new class() {
			public int $schema_reads = 0;

			public function db_server_info(): string {
				return '8.4.6';
			}

			/** @param list<mixed> $arguments */
			public function __call( string $name, array $arguments ): mixed {
				if ( 'get_results' === $name && array( 'SHOW ENGINES' ) === $arguments ) {
					return array(
						(object) array(
							'Engine'  => 'InnoDB',
							'Support' => 'DEFAULT',
						),
					);
				}
				++$this->schema_reads;
				throw new RuntimeException( 'schema-method-canary' );
			}
		};
		$database   = new Database( $connection );
		$database->require_ready();
		self::assertTrue( $database->is_ready() );
		try {
			$database->install();
			self::fail( 'Schema installation requires a declared schema connection.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'schema_operation_failed', $failure->reason() );
			self::assertStringNotContainsString( 'canary', $failure->getMessage() );
		}
		self::assertSame( 0, $connection->schema_reads );
		self::assertSame( Database::$booster_db_version, $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
	}

	public function test_schema_admission_does_not_replace_existing_version_rejection(): void {
		global $ran_booster_storage_test_options;
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = '12.0';
		$connection = new class() {
			/** @var list<string> */
			public array $prepared = array();

			public function db_server_info(): string {
				return '8.4.6';
			}

			/** @return list<object> */
			public function get_results( string $query ): array {
				return 'SHOW ENGINES' === $query
					? array(
						(object) array(
							'Engine'  => 'InnoDB',
							'Support' => 'DEFAULT',
						),
					)
					: array();
			}
		};
		try {
			( new Database( $connection ) )->install();
			self::fail( 'The stored unsupported version must be rejected first.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'unsupported_old_schema', $failure->reason() );
		}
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
		for ( $attempt = 0; $attempt < 2; ++$attempt ) {
			try {
				$database->require_supported();
				self::fail( 'A missing mandatory engine read must fail closed.' );
			} catch ( DatabaseCompatibilityFailure $failure ) {
				self::assertSame( 'capability_probe_failed', $failure->reason() );
			}
		}
		self::assertSame( 1, $connection->identity_reads );
	}

	public function test_optional_error_suppression_failures_preserve_probe_failure_and_restore_scope(): void {
		foreach ( array( true, false ) as $fail_suppression ) {
			$connection = new class( $fail_suppression ) {
				public string $last_error = 'preserved-error';
				/** @var list<bool> */
				public array $suppression_calls = array();

				public function __construct( private bool $fail_suppression ) {
				}

				public function suppress_errors( bool $suppress ): bool {
					$this->suppression_calls[] = $suppress;
					if ( $this->fail_suppression || ! $suppress ) {
						throw new RuntimeException( 'suppression-canary' );
					}
					return false;
				}

				public function db_server_info(): never {
					throw new RuntimeException( 'identity-canary' );
				}
			};
			try {
				( new Database( $connection ) )->require_supported();
				self::fail( 'The failed probe must remain a safe capability failure.' );
			} catch ( DatabaseCompatibilityFailure $failure ) {
				self::assertSame( 'capability_probe_failed', $failure->reason() );
				self::assertStringNotContainsString( 'canary', $failure->getMessage() );
			}
			self::assertSame( 'preserved-error', $connection->last_error );
			self::assertSame( $fail_suppression ? array( true ) : array( true, false ), $connection->suppression_calls );
		}
	}

	public function test_fresh_install_creates_and_verifies_only_the_current_tables(): void {
		global $ran_booster_storage_test_options, $wpdb;

		( new Database() )->install();

		self::assertCount( 2, $wpdb->schemas );
		self::assertArrayHasKey( 'wp_ran_booster_packages', $wpdb->schema_tables );
		self::assertArrayHasKey( 'wp_ran_booster_deployment_attempts', $wpdb->schema_tables );
		self::assertArrayNotHasKey( 'wp_ran_booster_rejected_admission_audit', $wpdb->schema_tables );

		$package_schema = $wpdb->schemas[0];
		self::assertStringContainsString( 'deployment_policy varchar(10) NOT NULL', $package_schema );
		self::assertStringContainsString( "source varchar(16) NOT NULL DEFAULT 'branch'", $package_schema );
		self::assertStringContainsString( "source_revision bigint(20) unsigned NOT NULL DEFAULT '1'", $package_schema );
		self::assertStringContainsString( 'source_previous varchar(16) DEFAULT NULL', $package_schema );
		self::assertStringContainsString( 'source_changed_at datetime DEFAULT NULL', $package_schema );
		self::assertStringContainsString( 'source_changed_by bigint(20) unsigned DEFAULT NULL', $package_schema );
		self::assertStringContainsString( 'release_configuration text DEFAULT NULL', $package_schema );
		self::assertStringNotContainsString( 'release_candidate', $package_schema );
		self::assertStringNotContainsString( 'release_discovery_state', $package_schema );
		self::assertStringNotContainsString( 'release_cooldown_until', $package_schema );
		self::assertStringNotContainsString( 'last_deployed_release', $package_schema );
		self::assertStringNotContainsString( 'release_discovery', $package_schema );
		self::assertStringNotContainsString( 'status tinyint', $package_schema );
		self::assertStringNotContainsString( 'ptd tinyint', $package_schema );
		self::assertStringContainsString( 'KEY provider_credential (provider, credential_id)', $package_schema );
		self::assertCount( 18, $wpdb->schema_tables['wp_ran_booster_packages']['columns'] );
		self::assertCount( 4, $wpdb->schema_tables['wp_ran_booster_packages']['indexes'] );

		$attempt_schema = $wpdb->schemas[1];
		self::assertStringContainsString( 'package_slug varchar(191) NOT NULL', $attempt_schema );
		self::assertStringContainsString( "package_source varchar(16) NOT NULL DEFAULT 'branch'", $attempt_schema );
		self::assertStringContainsString( "package_source_revision bigint(20) unsigned NOT NULL DEFAULT '0'", $attempt_schema );
		self::assertStringNotContainsString( 'release_identity', $attempt_schema );
		self::assertStringContainsString( 'request_json text NOT NULL', $attempt_schema );
		self::assertStringContainsString( 'resolved_at datetime DEFAULT NULL', $attempt_schema );
		self::assertStringContainsString( 'resolved_by bigint(20) unsigned DEFAULT NULL', $attempt_schema );
		self::assertStringContainsString( 'UNIQUE KEY webhook_target (provider, delivery_id, package_type, package_slug)', $attempt_schema );
		self::assertCount( 22, $wpdb->schema_tables['wp_ran_booster_deployment_attempts']['columns'] );
		self::assertCount( 5, $wpdb->schema_tables['wp_ran_booster_deployment_attempts']['indexes'] );
		self::assertStringContainsString( 'ENGINE=InnoDB', $attempt_schema );

		self::assertSame( '16.0', $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
	}

	public function test_invalid_casing_mode_stops_fresh_install_before_db_delta(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$wpdb->lower_case_table_names_raw = '3';
		try {
			( new Database( $wpdb ) )->install();
			self::fail( 'Expected invalid casing metadata to stop setup.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'schema_read_failed', $failure->reason() );
		}

		self::assertSame( array(), $wpdb->schemas );
		self::assertSame( array(), $wpdb->schema_tables );
		self::assertSame( array(), $ran_booster_storage_test_options );
	}

	public function test_casing_read_suppresses_database_errors_and_restores_the_caller_setting(): void {
		global $wpdb;

		( new Database( $wpdb ) )->install();
		self::assertTrue( $wpdb->lower_case_read_suppressed );
		self::assertFalse( $wpdb->errors_suppressed );

		foreach ( array( false, true ) as $previous ) {
			$wpdb->errors_suppressed           = $previous;
			$wpdb->lower_case_read_suppressed  = null;
			$wpdb->fail_lower_case_table_names = true;
			try {
				( new Database( $wpdb ) )->require_recovery_ready();
				self::fail( 'Expected a failed casing metadata read to stop recovery.' );
			} catch ( DatabaseLifecycleFailure $failure ) {
				self::assertSame( 'schema_read_failed', $failure->reason() );
				self::assertStringNotContainsString( 'database details', $failure->getMessage() );
			}
			self::assertTrue( $wpdb->lower_case_read_suppressed );
			self::assertSame( $previous, $wpdb->errors_suppressed );
		}
	}

	/** @return array<string, array{string}> */
	public static function table_lookup_provider(): array {
		return array(
			'package table'  => array( 'packages' ),
			'journal table'  => array( 'deployment_attempts' ),
			'activity table' => array( 'activity' ),
		);
	}

	#[DataProvider( 'table_lookup_provider' )]
	public function test_malformed_table_lookup_stops_install_before_ddl_or_onboarding( string $suffix ): void {
		global $ran_booster_storage_test_options, $wpdb;

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- dbDelta and the table helpers share this isolated connection.
		$wpdb             = StorageTestWpdb::create();
		$wpdb->on_get_var = static function ( string $query, \Closure $fallback ) use ( $wpdb, $suffix ): int|string|null {
			if ( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( 'wp_ran_booster_' . $suffix ) ) === $query ) {
				return 1;
			}

			return $fallback( $query );
		};

		try {
			( new Database( $wpdb ) )->install();
			self::fail( 'Expected the malformed table lookup to stop setup.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'schema_read_failed', $failure->reason() );
		}
		self::assertSame( array(), $wpdb->schemas );
		self::assertSame( array(), $wpdb->schema_tables );
		self::assertArrayNotHasKey( Database::VERSION_OPTION, $ran_booster_storage_test_options );
		self::assertArrayNotHasKey( OnboardingPresenter::PRESENTATION_OPTION, $ran_booster_storage_test_options );
	}

	public function test_fresh_install_initializes_automatic_overview_presentation(): void {
		global $ran_booster_storage_test_options;

		( new Database() )->install();

		self::assertSame( 'automatic', $ran_booster_storage_test_options[ OnboardingPresenter::PRESENTATION_OPTION ] ?? null );
	}

	public function test_install_preserves_explicit_presentation_and_does_not_initialize_existing_schema(): void {
		global $ran_booster_storage_test_options;

		$ran_booster_storage_test_options[ OnboardingPresenter::PRESENTATION_OPTION ] = 'dashboard';
		( new Database() )->install();
		self::assertSame( 'dashboard', $ran_booster_storage_test_options[ OnboardingPresenter::PRESENTATION_OPTION ] );

		unset( $ran_booster_storage_test_options[ OnboardingPresenter::PRESENTATION_OPTION ] );
		( new Database() )->install();
		self::assertArrayNotHasKey( OnboardingPresenter::PRESENTATION_OPTION, $ran_booster_storage_test_options );
	}

	public function test_failed_first_presentation_write_does_not_seed_on_retry(): void {
		global $ran_booster_storage_test_options;
		$GLOBALS['ran_booster_test_add_option_failure'] = true;
		( new Database() )->install();
		self::assertSame( Database::$booster_db_version, $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
		unset( $GLOBALS['ran_booster_test_add_option_failure'] );
		( new Database() )->install();
		self::assertArrayNotHasKey( OnboardingPresenter::PRESENTATION_OPTION, $ran_booster_storage_test_options );
	}

	public function test_ambiguous_existing_state_and_failed_option_probe_remain_neutral(): void {
		global $ran_booster_storage_test_options, $wpdb;
		foreach ( array( 'option', 'activity', 'read_failure' ) as $state ) {
			$ran_booster_storage_test_options = array();
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated lifecycle fixture for each existing-state scenario.
			$wpdb = StorageTestWpdb::create();
			if ( 'option' === $state ) {
				$ran_booster_storage_test_options['ran_booster_legacy'] = 'existing';
			} elseif ( 'activity' === $state ) {
				$wpdb->schema_tables['wp_ran_booster_activity'] = array(
					'engine'         => 'InnoDB',
					'columns'        => array(),
					'columnMetadata' => array(),
					'indexes'        => array(),
				);
			} else {
				$wpdb->fresh_option_read_failure = true;
			}
			( new Database() )->install();
			self::assertArrayNotHasKey( OnboardingPresenter::PRESENTATION_OPTION, $ran_booster_storage_test_options, $state );
		}
	}

	/** @return array<string, array{string}> */
	public static function provider_token_constant_provider(): array {
		return array(
			'GitHub canonical code'    => array( 'RAN_BOOSTER_GH_TOKEN' ),
			'Bitbucket canonical code' => array( 'RAN_BOOSTER_BB_TOKEN' ),
			'Hyphenated provider code' => array( 'RAN_BOOSTER_SELF_HOSTED_TOKEN' ),
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'provider_token_constant_provider' )]
	public function test_existing_configuration_constant_keeps_install_neutral( string $constant_name ): void {
		global $ran_booster_storage_test_options;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- DataProvider supplies exact RAN_BOOSTER_<CODE>_TOKEN names to prove generic constant recognition.
		define( $constant_name, 'configured' );
		( new Database() )->install();
		self::assertArrayNotHasKey( OnboardingPresenter::PRESENTATION_OPTION, $ran_booster_storage_test_options );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_unrelated_constant_preserves_fresh_install_automatic_presentation(): void {
		global $ran_booster_storage_test_options;
		define( 'RAN_BOOSTER_UNRELATED_SETTING', 'value' );
		( new Database() )->install();
		self::assertSame( 'automatic', $ran_booster_storage_test_options[ OnboardingPresenter::PRESENTATION_OPTION ] ?? null );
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
	public function test_capability_preflight_classifies_only_the_supported_server_formats( string $server_info, bool $supported ): void {
		global $wpdb;

		$wpdb->server_info = $server_info;
		$database          = new Database( $wpdb );

		self::assertSame( $supported, $database->is_supported() );
		self::assertSame( $supported ? 1 : 0, $wpdb->capability_reads );
	}

	public function test_capability_preflight_is_request_cached(): void {
		global $wpdb;

		$database = new Database( $wpdb );

		$database->require_supported();
		$database->require_supported();

		self::assertSame( 1, $wpdb->capability_reads );
	}

	/** @return array<string, array{string, string, string, bool}> */
	public static function compatible_drop_in_provider(): array {
		return array(
			'Single-connection MySQL 8.4 drop-in'    => array(
				'8.4.6',
				'8.4.6',
				'MySQL Community Server - GPL',
				false,
			),
			'Symlinked single-connection drop-in'    => array(
				'8.4.6',
				'8.4.6',
				'MySQL Community Server - GPL',
				true,
			),
			'MariaDB 10.11 drop-in with wire prefix' => array(
				'5.5.5-10.11.13-MariaDB-0ubuntu0.24.04.1',
				'10.11.13-MariaDB-0ubuntu0.24.04.1',
				'mariadb.org binary distribution',
				false,
			),
			'Percona Server 8.0 drop-in'             => array(
				'8.0.36-28',
				'8.0.36-28',
				'Percona Server (GPL), Release 28',
				false,
			),
			'Percona Server 8.4 drop-in'             => array(
				'8.4.4-4',
				'8.4.4-4',
				'Percona Server (GPL), Release 4',
				false,
			),
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'compatible_drop_in_provider' )]
	public function test_mysql_and_mariadb_db_drop_ins_pass_live_capability_verification(
		string $server_info,
		string $live_version,
		string $live_comment,
		bool $symlink_drop_in
	): void {
		$this->with_drop_in(
			static function () use ( $server_info, $live_version, $live_comment, $symlink_drop_in ): void {
				$connection                       = $symlink_drop_in ? new class() extends \wpdb {} : new \wpdb();
				$connection->dbh                  = self::mysqli_handle();
				$connection->server_info          = $server_info;
				$connection->live_version         = $live_version;
				$connection->live_version_comment = $live_comment;
				$connection->read_connection_id   = '41';
				$connection->last_error           = 'previous error';

				$database = new Database( $connection );
				$database->require_supported();

				self::assertTrue( $database->is_supported() );
				self::assertContains( 'SELECT @@version AS version, @@version_comment AS comment, @ran_booster_probe AS probe_connection_id, CONNECTION_ID() AS read_connection_id', $connection->read_queries );
				self::assertSame( array( 'SET @ran_booster_probe := CONNECTION_ID()', 'SET @ran_booster_probe := NULL' ), $connection->queries );
				self::assertSame( 'previous error', $connection->last_error );
			},
			$symlink_drop_in
		);
	}

	/** @return array<string, array{bool, string, string, string}> */
	public static function lazy_drop_in_provider(): array {
		return array(
			'Lazy empty db_server_info on MySQL 8.4 passes' => array( false, '8.4.6', 'MySQL Community Server - GPL', '' ),
			'Lazy throwing db_server_info on MySQL 8.4 passes' => array( true, '8.4.6', 'MySQL Community Server - GPL', '' ),
			'Lazy empty db_server_info on MySQL 5.7 fails version' => array( false, '5.7.44', 'MySQL Community Server - GPL', 'unsupported_version' ),
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'lazy_drop_in_provider' )]
	public function test_lazy_connecting_db_drop_ins_warm_connection_before_classifying_server(
		bool $throws_before_query,
		string $server_info,
		string $live_comment,
		string $expected_failure
	): void {
		$this->with_drop_in(
			static function () use ( $throws_before_query, $server_info, $live_comment, $expected_failure ): void {
				$connection                          = new \wpdb();
				$connection->dbh                     = self::mysqli_handle();
				$connection->server_info             = $server_info;
				$connection->live_version            = $server_info;
				$connection->live_version_comment    = $live_comment;
				$connection->lazy_server_info        = ! $throws_before_query;
				$connection->lazy_server_info_throws = $throws_before_query;

				$database = new Database( $connection );
				if ( '' === $expected_failure ) {
					$database->require_supported();
					self::assertSame( 1, $connection->capability_reads );
				} else {
					self::assert_drop_in_failure( $database, $expected_failure );
				}
			}
		);
	}

	/** @return array<string, array{string, bool, bool, string, ?string, ?string, ?list<object>, string}> */
	public static function incompatible_drop_in_provider(): array {
		$valid_row = (object) array(
			'version'             => '8.4.6',
			'comment'             => 'MySQL Community Server - GPL',
			'probe_connection_id' => '41',
			'read_connection_id'  => '41',
		);
		return array(
			'SQLite translator failing @@version'      => array( '8.4.6', true, false, '8.4.6', 'MySQL Community Server - GPL', 'YES', null, 'database_drop_in' ),
			'SHOW ENGINES error behind drop-in'        => array( '8.4.6', false, true, '8.4.6', 'MySQL Community Server - GPL', 'YES', null, 'database_drop_in' ),
			'Spoofed server_info hiding SQLite'        => array( '8.4.6', false, false, '3.49.1 SQLite', 'SQLite', 'YES', null, 'database_drop_in' ),
			'Spoofed server_info hiding MariaDB'       => array( '8.4.6', false, false, '10.11.13-MariaDB', 'mariadb.org binary distribution', 'YES', null, 'database_drop_in' ),
			'Reverse spoof MariaDB hiding MySQL'       => array( '10.11.13-MariaDB', false, false, '8.4.6', 'MySQL Community Server - GPL', 'YES', null, 'database_drop_in' ),
			'Spoofed server_info hiding old MySQL'     => array( '8.4.6', false, false, '5.7.44', 'MySQL Community Server - GPL', 'YES', null, 'unsupported_version' ),
			'Percona Server 5.7 below floor drop-in'   => array( '8.4.6', false, false, '5.7.44-48', 'Percona Server (GPL), Release 48', 'YES', null, 'unsupported_version' ),
			'TiDB server comment behind drop-in'       => array( '8.4.6', false, false, '8.0.11', 'TiDB Server (Apache License 2.0)', 'YES', null, 'database_drop_in' ),
			'PostgreSQL comment behind drop-in'        => array( '8.4.6', false, false, '8.4.6', 'PostgreSQL translation layer', 'YES', null, 'database_drop_in' ),
			'Null @@version_comment behind drop-in'    => array( '8.4.6', false, false, '8.4.6', null, 'YES', null, 'database_drop_in' ),
			'Empty @@version_comment behind drop-in'   => array( '8.4.6', false, false, '8.4.6', '   ', 'YES', null, 'database_drop_in' ),
			'Zero @@version rows behind drop-in'       => array( '8.4.6', false, false, '8.4.6', 'MySQL Community Server - GPL', 'YES', array(), 'database_drop_in' ),
			'Two @@version rows behind drop-in'        => array( '8.4.6', false, false, '8.4.6', 'MySQL Community Server - GPL', 'YES', array( $valid_row, $valid_row ), 'database_drop_in' ),
			'Non-string @@version behind drop-in'      => array(
				'8.4.6',
				false,
				false,
				'8.4.6',
				'MySQL Community Server - GPL',
				'YES',
				array(
					(object) array(
						'version' => 846,
						'comment' => 'MySQL Community Server - GPL',
					),
				),
				'database_drop_in',
			),
			'Missing Transactions flag behind drop-in' => array( '8.4.6', false, false, '8.4.6', 'MySQL Community Server - GPL', null, null, 'database_drop_in' ),
			'Non-transactional InnoDB behind drop-in'  => array( '8.4.6', false, false, '8.4.6', 'MySQL Community Server - GPL', 'NO', null, 'innodb_unavailable' ),
		);
	}

	/**
	 * @param list<object>|null $live_version_rows
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'incompatible_drop_in_provider' )]
	public function test_unverified_or_non_mysql_db_drop_in_fails_closed(
		string $server_info,
		bool $fail_live_version_probe,
		bool $fail_engines_probe,
		string $live_version,
		?string $live_comment,
		?string $innodb_transactions,
		?array $live_version_rows,
		string $expected_reason
	): void {
		$this->with_drop_in(
			static function () use ( $server_info, $live_version, $live_comment, $live_version_rows, $fail_live_version_probe, $fail_engines_probe, $innodb_transactions, $expected_reason ): void {
				$connection                          = new \wpdb();
				$connection->dbh                     = self::mysqli_handle();
				$connection->server_info             = $server_info;
				$connection->live_version            = $live_version;
				$connection->live_version_comment    = $live_comment;
				$connection->live_version_rows       = $live_version_rows;
				$connection->fail_live_version_probe = $fail_live_version_probe;
				$connection->fail_engines_probe      = $fail_engines_probe;
				$connection->innodb_transactions     = $innodb_transactions;

				self::assert_drop_in_failure( new Database( $connection ), $expected_reason );
			}
		);
	}

	public function test_mixed_case_table_prefix_respects_lower_case_table_names_mode(): void {
		global $ran_booster_storage_test_options, $wpdb;

		// Mode 1: MySQL stores table names lowercase even when $wpdb->prefix has uppercase letters.
		$wpdb->prefix                 = 'WP_';
		$wpdb->base_prefix            = 'WP_';
		$wpdb->options                = 'WP_options';
		$wpdb->lower_case_table_names = 1;

		$database = new Database( $wpdb );
		$database->install();

		self::assertArrayHasKey( 'wp_ran_booster_packages', $wpdb->schema_tables );
		self::assertArrayHasKey( 'wp_ran_booster_deployment_attempts', $wpdb->schema_tables );
		self::assertSame( Database::$booster_db_version, $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );

		// Re-install and recovery readiness must accept stored lowercase tables without recreating them.
		$wpdb->schemas = array();
		( new Database( $wpdb ) )->install();
		self::assertSame( array(), $wpdb->schemas );
		( new Database( $wpdb ) )->require_recovery_ready();

		// Mode 1 must reject a mixed-case table name returned by SHOW TABLES LIKE.
		$wpdb->schema_tables['WP_ran_booster_packages'] = $wpdb->schema_tables['wp_ran_booster_packages'];
		unset( $wpdb->schema_tables['wp_ran_booster_packages'] );
		try {
			( new Database( $wpdb ) )->install();
			self::fail( 'Mode 1 must reject non-lowercase table names.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'schema_identity_failed', $failure->reason() );
		}
		$wpdb->schema_tables['wp_ran_booster_packages'] = $wpdb->schema_tables['WP_ran_booster_packages'];
		unset( $wpdb->schema_tables['WP_ran_booster_packages'] );

		// Mode 2: Case-preserving filesystem with case-insensitive lookups accepts lowercase and preserved mixed-case tables.
		$wpdb->lower_case_table_names = 2;
		$wpdb->schemas                = array();
		( new Database( $wpdb ) )->install();
		self::assertSame( array(), $wpdb->schemas );

		$wpdb->schema_tables['WP_ran_booster_packages']            = $wpdb->schema_tables['wp_ran_booster_packages'];
		$wpdb->schema_tables['WP_ran_booster_deployment_attempts'] = $wpdb->schema_tables['wp_ran_booster_deployment_attempts'];
		unset( $wpdb->schema_tables['wp_ran_booster_packages'], $wpdb->schema_tables['wp_ran_booster_deployment_attempts'] );
		$read_schemas               = static fn (): array => $wpdb->schemas;
		$wpdb->prefix               = 'wp_';
		$wpdb->base_prefix          = 'wp_';
		$wpdb->options              = 'wp_options';
		$wpdb->stored_options_table = 'WP_options';
		( new Database( $wpdb ) )->install();
		( new Database( $wpdb ) )->require_recovery_ready();
		self::assertSame( array(), $read_schemas() );

		// Mode 0: Case-sensitive server must still reject a differently cased table name.
		$wpdb->lower_case_table_names       = 0;
		$wpdb->stored_options_table         = null;
		$wpdb->case_insensitive_show_tables = true;
		try {
			( new Database( $wpdb ) )->install();
			self::fail( 'Case-sensitive servers must reject differently cased table names.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'schema_identity_failed', $failure->reason() );
		}
	}

	public function test_lower_case_table_names_read_errors_and_invalid_values_throw_schema_read_failed(): void {
		global $wpdb;

		( new Database( $wpdb ) )->install();

		foreach ( array( 'db_error', '3', '', null ) as $case ) {
			$wpdb->fail_lower_case_table_names = 'db_error' === $case;
			$wpdb->lower_case_table_names_raw  = 'db_error' === $case ? false : $case;

			try {
				( new Database( $wpdb ) )->install();
				self::fail( 'Expected unreadable or invalid lower_case_table_names to fail as schema_read_failed during table matching.' );
			} catch ( DatabaseLifecycleFailure $failure ) {
				self::assertSame( 'schema_read_failed', $failure->reason() );
			}

			try {
				( new Database( $wpdb ) )->require_recovery_ready();
				self::fail( 'Expected unreadable or invalid lower_case_table_names to fail as schema_read_failed during table inspection.' );
			} catch ( DatabaseLifecycleFailure $failure ) {
				self::assertSame( 'schema_read_failed', $failure->reason() );
			}
		}
	}

	public function test_missing_or_non_string_table_status_name_fails_closed(): void {
		global $wpdb;

		( new Database( $wpdb ) )->install();
		foreach ( array(
			(object) array( 'Engine' => 'InnoDB' ),
			(object) array(
				'Engine' => 'InnoDB',
				'Name'   => 123,
			),
		) as $status ) {
			$wpdb->forced_table_status = $status;
			try {
				( new Database( $wpdb ) )->require_recovery_ready();
				self::fail( 'Expected a missing or non-string table identity to fail closed.' );
			} catch ( DatabaseLifecycleFailure $failure ) {
				self::assertSame( 'wrong_storage_engine', $failure->reason() );
			}
		}
	}

	public function test_mode_two_status_fallback_suppresses_errors_and_restores_the_caller_setting(): void {
		global $wpdb;

		$this->install_current_schema();
		$connection                         = StorageTestWpdb::create();
		$fail_status                        = new \ArrayObject( array( 'fail' => false ) );
		$status_fallback_suppressed         = null;
		$connection->on_get_row             = static function ( string $query, \Closure $fallback ) use ( $connection, &$status_fallback_suppressed, $fail_status ): ?object {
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
		$connection->schema_tables['WP_ran_booster_packages'] = $connection->schema_tables['wp_ran_booster_packages'];
		unset( $connection->schema_tables['wp_ran_booster_packages'] );

		foreach ( array( false, true ) as $previous ) {
			$connection->errors_suppressed = $previous;
			$fail_status['fail']           = false;
			$status_fallback_suppressed    = null;
			( new Database( $connection ) )->require_recovery_ready();
			self::assertTrue( $status_fallback_suppressed );
			self::assertSame( $previous, $connection->errors_suppressed );

			$fail_status['fail']        = true;
			$status_fallback_suppressed = null;
			try {
				( new Database( $connection ) )->require_recovery_ready();
				self::fail( 'Expected a failed case-folded status read to stop recovery.' );
			} catch ( DatabaseLifecycleFailure $failure ) {
				self::assertSame( 'schema_read_failed', $failure->reason() );
			}
			self::assertTrue( $status_fallback_suppressed );
			self::assertSame( $previous, $connection->errors_suppressed );
		}
	}

	public function test_fresh_install_activity_probe_respects_lower_case_table_names_mode(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$dummy_activity = array(
			'engine'         => 'InnoDB',
			'columns'        => array(),
			'columnMetadata' => array(),
			'indexes'        => array(),
		);

		// Mode 0: An unrelated lowercase wp_ran_booster_activity table must not block fresh onboarding for prefix WP_.
		$wpdb->prefix                                   = 'WP_';
		$wpdb->base_prefix                              = 'WP_';
		$wpdb->options                                  = 'WP_options';
		$wpdb->lower_case_table_names                   = 0;
		$wpdb->case_insensitive_show_tables             = true;
		$wpdb->schema_tables['wp_ran_booster_activity'] = $dummy_activity;
		( new Database( $wpdb ) )->install();
		self::assertSame( 'automatic', $ran_booster_storage_test_options[ OnboardingPresenter::PRESENTATION_OPTION ] ?? null );

		// Mode 1: A stored lowercase wp_ran_booster_activity table matches prefix WP_ and keeps install non-fresh.
		$this->setUp();
		$wpdb->prefix                                   = 'WP_';
		$wpdb->base_prefix                              = 'WP_';
		$wpdb->options                                  = 'WP_options';
		$wpdb->lower_case_table_names                   = 1;
		$wpdb->schema_tables['wp_ran_booster_activity'] = $dummy_activity;
		( new Database( $wpdb ) )->install();
		self::assertArrayNotHasKey( OnboardingPresenter::PRESENTATION_OPTION, $ran_booster_storage_test_options );
	}

	public function test_ephemeral_cas_lease_options_do_not_block_fresh_install_onboarding(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$ran_booster_storage_test_options[ \RAN\Storage\AtomicStorage::WEBHOOK_LOCK_PREFIX . str_repeat( 'a', 32 ) ]   = '1796212920|' . str_repeat( 'b', 32 );
		$ran_booster_storage_test_options[ \RAN\Storage\AtomicStorage::NOTICE_LOCK_PREFIX . str_repeat( 'c', 32 ) ]    = '1796212920|' . str_repeat( 'd', 32 );
		$ran_booster_storage_test_options[ \RAN\Storage\AtomicStorage::WEBHOOK_REPLAY_PREFIX . str_repeat( 'e', 40 ) ] = '1796212920|' . str_repeat( 'f', 32 );

		( new Database( $wpdb ) )->install();
		self::assertSame( 'automatic', $ran_booster_storage_test_options[ OnboardingPresenter::PRESENTATION_OPTION ] ?? null );

		// A real persistent Booster option still marks the site non-fresh.
		$this->setUp();
		$ran_booster_storage_test_options['ran_booster_general_settings'] = array( 'history_days' => 14 );
		( new Database( $wpdb ) )->install();
		self::assertArrayNotHasKey( OnboardingPresenter::PRESENTATION_OPTION, $ran_booster_storage_test_options );
	}

	public function test_mode_one_mixed_case_activity_table_stops_install_before_ddl_or_onboarding(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$wpdb->lower_case_table_names                   = 1;
		$wpdb->schema_tables['WP_ran_booster_activity'] = array(
			'engine'         => 'InnoDB',
			'columns'        => array(),
			'columnMetadata' => array(),
			'indexes'        => array(),
		);
		try {
			( new Database( $wpdb ) )->install();
			self::fail( 'Expected mixed-case activity metadata to contradict mode 1.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'schema_read_failed', $failure->reason() );
		}
		self::assertSame( array(), $wpdb->schemas );
		self::assertArrayNotHasKey( OnboardingPresenter::PRESENTATION_OPTION, $ran_booster_storage_test_options );
	}

	/** @return array<string, array{string}> */
	public static function invalid_activity_table_name_provider(): array {
		return array(
			'empty'     => array( '' ),
			'unrelated' => array( 'wp_other_table' ),
		);
	}

	#[DataProvider( 'invalid_activity_table_name_provider' )]
	public function test_invalid_activity_table_name_stops_install_before_ddl_or_onboarding( string $activity_table ): void {
		global $ran_booster_storage_test_options, $wpdb;

		$connection             = StorageTestWpdb::create();
		$connection->on_get_var = static function ( string $query, \Closure $fallback ) use ( $connection, $activity_table ): int|string|null {
			if ( $query === $connection->prepare( 'SHOW TABLES LIKE %s', $connection->esc_like( 'wp_ran_booster_activity' ) ) ) {
				return $activity_table;
			}

			return $fallback( $query );
		};
		try {
			( new Database( $connection ) )->install();
			self::fail( 'An invalid activity table name must stop schema installation.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'schema_read_failed', $failure->reason() );
		}
		self::assertSame( array(), $wpdb->schemas );
		self::assertArrayNotHasKey( OnboardingPresenter::PRESENTATION_OPTION, $ran_booster_storage_test_options );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_replacement_wpdb_override_is_rejected_without_a_db_drop_in_file(): void {
		require_once __DIR__ . '/DatabaseDropInWpdb.php';

		define( 'WP_CONTENT_DIR', dirname( __DIR__ ) . '/fixtures/wordpress' );
		self::assertFileDoesNotExist( WP_CONTENT_DIR . '/db.php' );
		$connection      = new class() extends \wpdb {
			public function db_connect( $allow_bail = true ): bool {
				unset( $allow_bail );
				return false;
			}
		};
		$connection->dbh = self::mysqli_handle();
		self::assert_drop_in_failure( new Database( $connection ) );
		self::assertSame( array(), $connection->queries );
		self::assertSame( array(), $connection->read_queries );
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
		$this->with_drop_in(
			static function () use ( $reviewed ): void {
				require_once __DIR__ . '/PackageStorageFailureWordPressFunctions.php';

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- The isolated test reads a checked-in source fixture.
				$source = file_get_contents( dirname( __DIR__ ) . '/fixtures/query-monitor-4.1.0-class.txt' );
				self::assertIsString( $source );
				if ( ! $reviewed ) {
					$source = str_replace( '$this->num_queries - 1', '$this->num_queries - 2', $source, $replacements );
					self::assertSame( 1, $replacements );
				}
				$fixture = WP_CONTENT_DIR . '/db.php';
				$source  = "<?php declare(strict_types = 1);\n" . $source;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Replace only the marker owned by with_drop_in() with the isolated class fixture.
				self::assertSame( strlen( $source ), file_put_contents( $fixture, $source ) );
				require $fixture;
				$class = 'QM_DB';
				self::assertTrue( class_exists( $class, false ) );
				$connection = new $class();
				self::assertInstanceOf( \wpdb::class, $connection );
				$connection->dbh = self::mysqli_handle();
				$database        = new Database( $connection );
				if ( $reviewed ) {
					$database->require_supported();
					self::assertSame( array( 'SET @ran_booster_probe := CONNECTION_ID()', 'SET @ran_booster_probe := NULL' ), $connection->queries );
				} else {
					self::assert_drop_in_failure( $database );
					self::assertSame( array(), $connection->queries );
					self::assertSame( array(), $connection->read_queries );
				}
			}
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_db_drop_in_requires_an_initialized_mysqli_handle(): void {
		$this->with_drop_in(
			static function (): void {
				$connection = new \wpdb();
				self::assert_drop_in_failure( new Database( $connection ) );
				foreach ( array( 1, new \stdClass() ) as $handle ) {
					$connection->dbh = $handle;
					self::assert_drop_in_failure( new Database( $connection ) );
				}
				unset( $connection->dbh );
				self::assert_drop_in_failure( new Database( $connection ) );
				self::assertSame( array(), $connection->queries );

				$non_native = new class() {
					public function db_server_info(): string {
						return '8.4.6';
					}
					public function query(): int {
						throw new \LogicException( 'Unexpected query on a connection with no handle.' );
					}
					/** @return list<object> */
					public function get_results(): array {
						throw new \LogicException( 'Unexpected read on a connection with no handle.' );
					}
				};
				self::assert_drop_in_failure( new Database( $non_native ) );
			}
		);
	}

	/** @return array<string, array{bool, bool}> */
	public static function drop_in_property_hook_provider(): array {
		return array(
			'routing marker'                => array( true, false ),
			'routing marker, throwing hook' => array( true, true ),
			'pool, throwing hook'           => array( false, true ),
		);
	}

	#[RequiresPhp( '>=8.4' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'drop_in_property_hook_provider' )]
	public function test_drop_in_admission_does_not_invoke_property_hooks( bool $routing_marker, bool $throw_on_get ): void {
		// Keep PHP 8.4 syntax inside the version-gated fixture.
		$source = <<<'PHP'
			class RAN_Booster_Hooked_Wpdb_Fixture extends wpdb {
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
				public array $read_dbh;

				public function __construct( private bool $throw_on_get, mysqli $handle ) {
					$this->prefix   = '';
					$this->dbh      = $handle;
					$this->read_dbh = array( $handle );
				}
			}
			return RAN_Booster_Hooked_Wpdb_Fixture::class;
			PHP;
		if ( ! $routing_marker ) {
			$source = str_replace( 'read_dbh', 'pool', $source );
		}

		$this->with_drop_in(
			static function () use ( $throw_on_get ): void {
				$class = require WP_CONTENT_DIR . '/db.php';
				self::assertIsString( $class );
				self::assertTrue( class_exists( $class, false ) );
				$connection = new $class( $throw_on_get, self::mysqli_handle() );
				self::assertInstanceOf( \wpdb::class, $connection );
				try {
					( new Database( $connection ) )->require_recovery_ready();
					self::fail( 'Recovery readiness must reject routing and pooled handles.' );
				} catch ( DatabaseCompatibilityFailure $failure ) {
					self::assertSame( 'database_drop_in', $failure->reason() );
				}
				self::assertSame( 0, get_mangled_object_vars( $connection )['getter_calls'] );
				self::assertSame( array(), $connection->queries );
				self::assertSame( array(), $connection->read_queries );
			},
			source: "<?php\n" . $source
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_routing_properties_methods_and_connection_pools_refuse_before_the_probe(): void {
		$this->with_drop_in(
			static function (): void {
				$connections = array(
					new class() extends \wpdb {
						/** @var list<\mysqli> */
						public array $dbhs = array();
					},
					new class() extends \wpdb {
						/** @var list<string> */
						public array $ludicrous_servers = array();
					},
					new class() extends \wpdb {
						public function determine_dataset(): string {
							return 'default';
						}
					},
					new class( self::mysqli_handle() ) extends \wpdb {
						/** @var list<\mysqli> */
						public array $pool;
						public function __construct( \mysqli $handle ) {
							$this->pool = array( $handle );
						}
					},
					new class( self::mysqli_handle() ) extends \wpdb {
						/** @var list<\mysqli> */
						public static array $pool = array();
						public function __construct( \mysqli $handle ) {
							self::$pool = array( $handle );
						}
					},
					new class() extends \wpdb {
						public mixed $dbh = null;
					},
					new class() extends \wpdb {
						public function db_connect( $allow_bail = true ): bool {
							unset( $allow_bail );
							return false;
						}
					},
				);
				foreach ( $connections as $connection ) {
					$connection->dbh = self::mysqli_handle();
					self::assert_drop_in_failure( new Database( $connection ) );
					self::assertSame( array(), $connection->queries );
					self::assertSame( array(), $connection->read_queries );
				}
			}
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_replacement_wpdb_with_read_or_write_overrides_blocks_recovery_before_sql(): void {
		$this->with_drop_in(
			function (): void {
				$use_connection = static function ( \wpdb $connection ): void {
					global $wpdb;
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Guard and repository must see the same isolated wpdb double.
					$wpdb            = $connection;
					$connection->dbh = self::mysqli_handle();
				};
				$admitted       = new \wpdb();
				$use_connection( $admitted );
				$database = new Database();
				$injected = new Database( $admitted );
				$database->install();
				foreach ( array( $database, $injected ) as $lifecycle ) {
					try {
						$lifecycle->require_recovery_ready();
						self::fail( 'An unconnected native handle must fail before inspection.' );
					} catch ( DatabaseLifecycleFailure $failure ) {
						self::assertSame( 'schema_read_failed', $failure->reason() );
					}
				}
				$admitted_reads = $admitted->read_queries;
				$connections    = array(
					new class() extends \wpdb {
						public int $override_calls = 0;

						/**
						 * @param string|null $query
						 * @param string      $output
						 * @return list<object>|null
						 */
						public function get_results( $query = null, $output = 'OBJECT' ): ?array {
							++$this->override_calls;
							return parent::get_results( $query, $output );
						}
					},
					new class() extends \wpdb {
						public int $override_calls = 0;

						/**
						 * @param string                    $table
						 * @param array<string, mixed>      $data
						 * @param array<string, mixed>      $where
						 * @param array<string>|string|null $format
						 * @param array<string>|string|null $where_format
						 */
						public function update( $table, $data, $where, $format = null, $where_format = null ): int|false {
							++$this->override_calls;
							return parent::update( $table, $data, $where, $format, $where_format );
						}
					},
				);
				foreach ( $connections as $connection ) {
					$use_connection( $connection );
					foreach ( array( $database, $injected ) as $lifecycle ) {
						try {
							( new PluginRepository( $lifecycle ) )->recover_unlink(
								'fixture/fixture.php',
								'fixture-token',
								'fixture-digest',
								static function (): void {
									self::fail( 'An unreviewed wpdb override must never enter guarded recovery.' );
								}
							);
							self::fail( 'Expected guarded unlink to reject the replacement database connection.' );
						} catch ( PackageStorageFailure $failure ) {
							self::assertTrue( $failure->is_database_unsupported() );
						}
					}
					self::assert_drop_in_failure( $database );
					self::assertSame( 0, $connection->override_calls );
					self::assertSame( array(), $connection->queries );
					self::assertSame( array(), $connection->read_queries );
					self::assertSame( array(), $connection->updates );
					self::assertSame( $admitted_reads, $admitted->read_queries );
				}
			}
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_probe_rejects_a_swapped_handle_and_a_failed_session_write(): void {
		$this->with_drop_in(
			static function (): void {
				$connection                    = new \wpdb();
				$connection->dbh               = self::mysqli_handle();
				$connection->swap_probe_handle = true;
				self::assert_drop_in_failure( new Database( $connection ) );
				self::assertSame( 'SET @ran_booster_probe := NULL', end( $connection->queries ) );

				$connection->query_failure_contains = 'SET @ran_booster_probe := CONNECTION_ID()';
				$connection->last_error             = 'previous error';
				$reads                              = $connection->read_queries;
				self::assert_drop_in_failure( new Database( $connection ) );
				self::assertSame( $reads, $connection->read_queries );
				self::assertSame( 'SET @ran_booster_probe := NULL', end( $connection->queries ) );
				self::assertSame( 'previous error', $connection->last_error );

				$connection->query_failure_contains = null;
				$connection->probe_write_error      = 'database details must not escape';
				self::assert_drop_in_failure( new Database( $connection ) );
				self::assertSame( $reads, $connection->read_queries );
				self::assertSame( 'previous error', $connection->last_error );
			}
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_split_session_and_unconnected_native_handle_block_recovery(): void {
		$this->with_drop_in(
			function (): void {
				global $wpdb;
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Recovery and dbDelta share the isolated native drop-in double.
				$wpdb       = new \wpdb();
				$wpdb->dbh  = self::mysqli_handle();
				$database   = new Database( $wpdb );
				$repository = new PluginRepository( $database );
				$database->install();
				$identifier = 'example/example.php';
				$row        = array(
					'id'                     => 1,
					'package'                => $identifier,
					'package_type'           => 1,
					'provider'               => 'gh',
					'provider_repository_id' => 'repo',
					'adoption_token'         => 'gh:repo:12345678-1234-4234-8234-123456789abc',
					'source'                 => 'branch',
					'source_revision'        => 1,
				);
				$wpdb->rows = array( $row );
				try {
					$database->require_recovery_ready();
					self::fail( 'An unconnected native handle must fail before inspection.' );
				} catch ( DatabaseLifecycleFailure $failure ) {
					self::assertSame( 'schema_read_failed', $failure->reason() );
				}
				$snapshot = array(
					'adoption_token' => $row['adoption_token'],
					'digest'         => 'fixture-digest',
				);

				// This drop-in keeps the same exposed handle but routes SELECT to a separate session.
				$wpdb->read_connection_id = 42;
				$wpdb->queries            = array();
				$split                    = new Database( $wpdb );
				self::assert_drop_in_failure( $split );
				try {
					( new PluginRepository( $split ) )->recover_unlink(
						$identifier,
						$snapshot['adoption_token'],
						$snapshot['digest'],
						static function (): void {
							self::fail( 'A split session must never enter guarded recovery.' );
						}
					);
					self::fail( 'Expected guarded unlink to refuse unverified storage.' );
				} catch ( PackageStorageFailure $failure ) {
					self::assertTrue( $failure->is_database_unsupported() );
				}
				self::assertSame( array( 'SET @ran_booster_probe := CONNECTION_ID()', 'SET @ran_booster_probe := NULL' ), $wpdb->queries );
				self::assertSame( array( $row ), $wpdb->rows );

				$wpdb->read_connection_id = 41;
				$wpdb->queries            = array();
				$repository               = new PluginRepository( new Database( $wpdb ) );
				try {
					$repository->recover_unlink( $identifier, $snapshot['adoption_token'], $snapshot['digest'], static function (): void {} );
					self::fail( 'An unconnected native handle must reject recovery.' );
				} catch ( PackageStorageFailure $failure ) {
					self::assertTrue( $failure->is_database_unsupported() );
				}
				self::assertSame( array( 'SET @ran_booster_probe := CONNECTION_ID()', 'SET @ran_booster_probe := NULL' ), $wpdb->queries );
				self::assertSame( array( $row ), $wpdb->rows );
			}
		);
	}

	private static function mysqli_handle(): \mysqli {
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- An unconnected handle exercises WordPress's native driver contract.
		return new \mysqli();
	}

	private static function assert_drop_in_failure( Database $database, string $reason = 'database_drop_in' ): void {
		try {
			$database->require_supported();
			self::fail( 'Expected drop-in verification to fail closed.' );
		} catch ( DatabaseCompatibilityFailure $failure ) {
			self::assertSame( $reason, $failure->reason() );
			self::assertSame( DatabaseCompatibilityFailure::REQUIREMENT, $failure->getMessage() );
		}
	}

	/** @param callable(): void $test */
	private function with_drop_in( callable $test, bool $symlink = false, string $source = "<?php\n// Database drop-in fixture.\n" ): void {
		require_once __DIR__ . '/DatabaseDropInWpdb.php';

		$content_dir = sys_get_temp_dir() . '/ran-booster-db-dropin-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary WP_CONTENT_DIR fixture.
		self::assertTrue( mkdir( $content_dir, 0700 ) );
		$drop_in = $content_dir . '/db.php';
		$target  = $symlink ? $content_dir . '/real-db.php' : $drop_in;
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable db.php marker for capability verification.
			self::assertSame( strlen( $source ), file_put_contents( $target, $source ) );
			if ( $symlink ) {
				self::assertTrue( symlink( $target, $drop_in ) );
			}
			define( 'WP_CONTENT_DIR', $content_dir );
			$test();
		} finally {
			if ( is_link( $drop_in ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the disposable symlink first.
				unlink( $drop_in );
			}
			if ( is_file( $target ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the disposable marker.
				unlink( $target );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up disposable WP_CONTENT_DIR.
			rmdir( $content_dir );
		}
	}

	/** @return array<string, array{bool, string}> */
	public static function capability_probe_failure_provider(): array {
		return array(
			'server identity probe' => array( true, 'server-info-canary' ),
			'storage engine probe'  => array( false, 'engine-probe-canary' ),
		);
	}

	#[DataProvider( 'capability_probe_failure_provider' )]
	public function test_capability_probe_failures_become_cached_safe_states_and_restore_wpdb_errors(
		bool $fail_server_identity,
		string $canary
	): void {
		$connection = new DatabaseCapabilityProbeFailureConnection( $fail_server_identity );
		$database   = new Database( $connection );

		try {
			$database->require_supported();
			self::fail( 'Expected the failed capability probe to enter the safe state.' );
		} catch ( DatabaseCompatibilityFailure $failure ) {
			self::assertSame( 'capability_probe_failed', $failure->reason() );
			self::assertStringNotContainsString( $canary, $failure->getMessage() );
		}

		self::assertSame( 'preserved-error', $connection->last_error );
		self::assertFalse( $connection->errors_suppressed );
		self::assertFalse( $database->is_supported() );
	}

	public function test_unavailable_inno_db_fails_before_schema_or_version_mutation(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = '10.0';
		$wpdb->innodb_support = 'NO';
		$wpdb->rows[]         = array(
			'id'      => 1,
			'package' => 'preserved/plugin.php',
		);

		try {
			( new Database( $wpdb ) )->maybe_upgrade();
			self::fail( 'Expected unavailable InnoDB to fail closed.' );
		} catch ( DatabaseCompatibilityFailure $failure ) {
			self::assertSame( 'innodb_unavailable', $failure->reason() );
		}

		self::assertSame(
			array(
				array(
					'id'      => 1,
					'package' => 'preserved/plugin.php',
				),
			),
			$wpdb->rows
		);
		self::assertSame( array(), $wpdb->schemas );
		self::assertSame( array(), $wpdb->queries );
		self::assertSame( '10.0', $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
	}

	public function test_current_version_recreates_only_amissing_table_without_deleting_history(): void {
		global $ran_booster_storage_test_options, $wpdb;

		( new Database() )->install();
		$attempt_schema = $wpdb->schema_tables['wp_ran_booster_deployment_attempts'];
		unset( $wpdb->schema_tables['wp_ran_booster_packages'] );
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = '16.0';
		$wpdb->schemas = array();
		$wpdb->queries = array();

		( new Database() )->install();

		self::assertCount( 1, $wpdb->schemas );
		self::assertSame( $attempt_schema, $wpdb->schema_tables['wp_ran_booster_deployment_attempts'] );
		self::assertSame( array(), $wpdb->queries );
	}

	public function test_current_version_maybe_upgrade_keeps_the_cheap_fast_path(): void {
		global $ran_booster_storage_test_options, $wpdb;

		( new Database() )->install();
		$wpdb->schemas = array();
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = '16.0';
		$wpdb->successful_reads_before_failure                        = 0;
		$database = new Database();

		$database->maybe_upgrade();

		self::assertTrue( $database->is_ready() );
		self::assertSame( array(), $wpdb->schemas );

		$wpdb->successful_reads_before_failure = null;
		$database->install();
		self::assertCount( 0, $wpdb->schemas, 'Explicit installation must verify a current schema without unnecessary DDL.' );
	}

	public function test_current_schema_leaves_retired_prerelease_audit_table_untouched(): void {
		global $ran_booster_storage_test_options, $wpdb;

		( new Database() )->install();
		$wpdb->schema_tables['wp_ran_booster_rejected_admission_audit'] = $wpdb->schema_tables['wp_ran_booster_deployment_attempts'];
		$wpdb->schemas = array();
		$wpdb->queries = array();

		( new Database() )->install();

		self::assertSame( '16.0', $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
		self::assertArrayHasKey( 'wp_ran_booster_rejected_admission_audit', $wpdb->schema_tables );
		self::assertSame( array(), $wpdb->schemas );
		self::assertSame( array(), $wpdb->queries );
	}

	/** @return array<string, array{string, string, string}> */
	public static function unsafe_missing_schema_provider(): array {
		return array(
			'package required column'  => array( 'wp_ran_booster_packages', 'columns', 'package' ),
			'package phase-two column' => array( 'wp_ran_booster_packages', 'columns', 'release_configuration' ),
			'attempt required column'  => array( 'wp_ran_booster_deployment_attempts', 'columns', 'request_json' ),
			'attempt phase-two column' => array( 'wp_ran_booster_deployment_attempts', 'columns', 'package_source' ),
			'package primary key'      => array( 'wp_ran_booster_packages', 'indexes', 'PRIMARY' ),
			'attempt primary key'      => array( 'wp_ran_booster_deployment_attempts', 'indexes', 'PRIMARY' ),
			'package unique index'     => array( 'wp_ran_booster_packages', 'indexes', 'package_type' ),
			'package credential index' => array( 'wp_ran_booster_packages', 'indexes', 'provider_credential' ),
			'package provider index'   => array( 'wp_ran_booster_packages', 'indexes', 'provider_identity' ),
			'attempt unique index'     => array( 'wp_ran_booster_deployment_attempts', 'indexes', 'webhook_target' ),
			'attempt phase-two index'  => array( 'wp_ran_booster_deployment_attempts', 'indexes', 'queue' ),
		);
	}

	#[DataProvider( 'unsafe_missing_schema_provider' )]
	public function test_current_schema_rejects_any_missing_contract_before_ddl(
		string $table,
		string $section,
		string $name
	): void {
		global $ran_booster_storage_test_options, $wpdb;

		$this->install_current_schema();
		unset( $wpdb->schema_tables[ $table ][ $section ][ $name ] );
		if ( 'columns' === $section ) {
			unset( $wpdb->schema_tables[ $table ]['columnMetadata'][ $name ] );
		}

		$this->assert_incompatible_schema_fails_before_ddl( $wpdb );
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
		$wpdb->rows[] = array(
			'id'      => 1,
			'package' => 'preserved/plugin.php',
		);

		try {
			( new Database() )->maybe_upgrade();
			self::fail( 'Expected an unsupported schema version to fail closed.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( $reason, $failure->reason() );
			self::assertSame( DatabaseLifecycleFailure::REQUIREMENT, $failure->getMessage() );
		}

		self::assertSame( array(), $wpdb->schemas );
		self::assertSame( array(), $wpdb->queries );
		self::assertSame(
			array(
				array(
					'id'      => 1,
					'package' => 'preserved/plugin.php',
				),
			),
			$wpdb->rows
		);
		self::assertSame( $version, $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
	}

	public function test_wrong_engine_fails_before_recording_version(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$this->install_current_schema();
		$wpdb->schema_tables['wp_ran_booster_deployment_attempts']['engine'] = 'MyISAM';

		try {
			( new Database() )->install();
			self::fail( 'Expected a non-InnoDB table to fail closed.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'wrong_storage_engine', $failure->reason() );
		}

		self::assertSame( '16.0', $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
	}

	public function test_changed_attempt_column_type_is_incompatible_and_preserved(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$this->install_current_schema();
		$wpdb->schema_tables['wp_ran_booster_deployment_attempts']['columns']['request_json'] = 'longtext';

		$this->assert_incompatible_schema_fails_before_ddl( $wpdb );
		self::assertSame( 'longtext', $wpdb->schema_tables['wp_ran_booster_deployment_attempts']['columns']['request_json'] );
	}

	/** @return array<string, array{string, string, string, bool|string}> */
	public static function incompatible_column_metadata_provider(): array {
		return array(
			'nullability'    => array( 'wp_ran_booster_deployment_attempts', 'request_json', 'nullable', true ),
			'default value'  => array( 'wp_ran_booster_packages', 'branch', 'default', 'trunk' ),
			'auto increment' => array( 'wp_ran_booster_packages', 'id', 'extra', '' ),
		);
	}

	#[DataProvider( 'incompatible_column_metadata_provider' )]
	public function test_current_schema_rejects_incompatible_column_metadata(
		string $table,
		string $column,
		string $attribute,
		bool|string $value
	): void {
		global $ran_booster_storage_test_options, $wpdb;

		$this->install_current_schema();

		$wpdb->schema_tables[ $table ]['columnMetadata'][ $column ][ $attribute ] = $value;

		$this->assert_incompatible_schema_fails_before_ddl( $wpdb );
	}

	public function test_current_schema_rejects_prefixed_index_before_ddl(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$this->install_current_schema();

		$wpdb->schema_tables['wp_ran_booster_deployment_attempts']['indexes']['queue']['prefixes'][0] = 10;

		$this->assert_incompatible_schema_fails_before_ddl( $wpdb );
	}

	public function test_incompatible_attempt_table_fails_closed_without_ddl_or_deletion(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$this->install_current_schema();
		$wpdb->rows[] = array(
			'id'             => 1,
			'correlation_id' => 'preserved',
		);
		$wpdb->schema_tables['wp_ran_booster_deployment_attempts']['indexes']['webhook_target']['unique'] = false;
		$wpdb->queries = array();
		$wpdb->schemas = array();
		$database      = new Database();

		foreach ( array( 1, 2 ) as $_attempt ) {
			try {
				$database->install();
				self::fail( 'Expected incompatible attempt storage to fail closed.' );
			} catch ( DatabaseLifecycleFailure $failure ) {
				self::assertSame( 'incompatible_schema', $failure->reason() );
			}
		}

		self::assertSame( array(), $wpdb->schemas );
		self::assertSame( array(), $wpdb->queries );
		self::assertSame(
			array(
				array(
					'id'             => 1,
					'correlation_id' => 'preserved',
				),
			),
			$wpdb->rows
		);
		self::assertSame( '16.0', $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
		self::assertFalse( $database->is_ready() );
	}

	public function test_unreadable_attempt_table_fails_closed_without_ddl(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$this->install_current_schema();
		$wpdb->schemas                         = array();
		$wpdb->successful_reads_before_failure = 2;

		try {
			( new Database() )->install();
			self::fail( 'Expected unreadable attempt storage to fail closed.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'schema_read_failed', $failure->reason() );
			self::assertStringNotContainsString( 'database details', $failure->getMessage() );
		}

		self::assertSame( array(), $wpdb->schemas );
		self::assertSame( '16.0', $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
	}

	public function test_version_write_failure_is_cached_and_retryable_with_anew_lifecycle(): void {
		global $ran_booster_storage_test_option_apply_write,
			$ran_booster_storage_test_option_write_result,
			$ran_booster_storage_test_options,
			$wpdb;

		( new Database() )->install();
		unset( $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
		$ran_booster_storage_test_option_apply_write  = false;
		$ran_booster_storage_test_option_write_result = false;
		$database                                     = new Database();

		foreach ( array( 1, 2 ) as $_attempt ) {
			try {
				$database->install();
				self::fail( 'Expected the version write to fail.' );
			} catch ( DatabaseLifecycleFailure $failure ) {
				self::assertSame( 'version_write_failed', $failure->reason() );
			}
		}
		self::assertArrayNotHasKey( Database::VERSION_OPTION, $ran_booster_storage_test_options );

		$ran_booster_storage_test_option_apply_write  = true;
		$ran_booster_storage_test_option_write_result = true;
		( new Database() )->install();

		self::assertSame( '16.0', $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
	}

	/** @return array<string, array{bool, string}> */
	public static function version_comparison_provider(): array {
		return array(
			'failed write readback'         => array( false, 'version_write_failed' ),
			'successful write verification' => array( true, 'version_verification_failed' ),
		);
	}

	#[DataProvider( 'version_comparison_provider' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_version_comparison_reads_expected_version_before_option_filter( bool $write_result, string $reason ): void {
		global $ran_booster_storage_test_option_write_result, $ran_booster_storage_test_options;

		$expected_version                                = Database::$booster_db_version;
		$previous_options                                = $ran_booster_storage_test_options;
		$previous_write_result                           = $ran_booster_storage_test_option_write_result;
		$previous_read_filter                            = $GLOBALS['ran_booster_storage_test_option_read'] ?? null;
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
			try {
				( new Database() )->install();
				self::fail( 'Expected comparison against the version read before the option filter.' );
			} catch ( DatabaseLifecycleFailure $failure ) {
				self::assertSame( $reason, $failure->reason() );
			}
			self::assertSame( 2, $version_reads );
			self::assertSame( '999.0', Database::$booster_db_version );
		} finally {
			Database::$booster_db_version                 = $expected_version;
			$ran_booster_storage_test_options             = $previous_options;
			$ran_booster_storage_test_option_write_result = $previous_write_result;
			if ( null === $previous_read_filter ) {
				unset( $GLOBALS['ran_booster_storage_test_option_read'] );
			} else {
				$GLOBALS['ran_booster_storage_test_option_read'] = $previous_read_filter;
			}
		}
	}

	public function test_version_verification_failure_does_not_claim_readiness(): void {
		global $ran_booster_storage_test_option_apply_write,
			$ran_booster_storage_test_options;

		$ran_booster_storage_test_option_apply_write = false;
		$database                                    = new Database();

		try {
			$database->install();
			self::fail( 'Expected the absent written version to fail verification.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'version_verification_failed', $failure->reason() );
		}

		self::assertFalse( $database->is_ready() );
		self::assertArrayNotHasKey( Database::VERSION_OPTION, $ran_booster_storage_test_options );
	}

	public function test_post_delta_verification_failure_does_not_record_version(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$wpdb->schema_engine = 'MyISAM';

		try {
			( new Database() )->install();
			self::fail( 'Expected the created non-InnoDB tables to fail verification.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'wrong_storage_engine', $failure->reason() );
		}

		self::assertArrayNotHasKey( Database::VERSION_OPTION, $ran_booster_storage_test_options );
	}

	public function test_readiness_inspection_is_passive_until_readiness_is_required(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$database = new Database();

		self::assertFalse( $database->is_ready() );
		self::assertSame( array(), $wpdb->schemas );

		$database->install();
		self::assertTrue( $database->is_ready() );
		self::assertCount( 2, $wpdb->schemas );
	}

	public function test_exact_predecessor_backfills_valid_identity_without_hydration_and_preserves_history(): void {
		global $wpdb, $ran_booster_storage_test_options;
		$this->install_current_schema();
		$table = ran_booster_table_name();
		$this->restore_predecessor_type_column();
		unset( $wpdb->schema_tables[ $table ]['columns']['adoption_token'], $wpdb->schema_tables[ $table ]['columnMetadata']['adoption_token'] );
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = '13.0';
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
		self::assertSame( '13.0', $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
		self::assertTrue( \RAN\AdoptionIdentity::matches( (string) $wpdb->stored_rows()[0]['adoption_token'], 'gh', '001:opaque' ) );
		self::assertNull( $wpdb->stored_rows()[1]['adoption_token'] );
		self::assertContains( 'ALTER TABLE `wp_ran_booster_packages` CHANGE COLUMN type package_type tinyint(3) unsigned NOT NULL, ADD adoption_token varchar(643) DEFAULT NULL', $wpdb->queries );
		self::assertSame( 1, $wpdb->stored_rows()[0]['package_type'] );
		self::assertSame( 2, $wpdb->stored_rows()[1]['package_type'] );
		self::assertSame( 'broken', $wpdb->stored_rows()[0]['private'] );
		self::assertStringNotContainsString( 'UPDATE `wp_ran_booster_deployment_attempts`', implode( "\n", $wpdb->queries ) );
	}

	public function test_prior_candidate_interrupted_ddl_renames_without_reminting(): void {
		global $wpdb, $ran_booster_storage_test_options;
		$this->install_current_schema();
		$this->restore_predecessor_type_column();
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = '13.0';
		$token      = \RAN\AdoptionIdentity::create( 'gh', 'opaque' );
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
		self::assertSame( array( 'package_type', 'package' ), $wpdb->schema_tables[ ran_booster_table_name() ]['indexes']['package_type']['columns'] );
	}

	public function test_impossible_renamed_predecessor_without_token_is_not_repaired(): void {
		global $wpdb, $ran_booster_storage_test_options;
		$this->install_current_schema();
		$table = ran_booster_table_name();
		unset( $wpdb->schema_tables[ $table ]['columns']['adoption_token'], $wpdb->schema_tables[ $table ]['columnMetadata']['adoption_token'] );
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = '13.0';
		$queries = $wpdb->queries;
		try {
			$this->historical_identity_upgrade();
			self::fail( 'The atomic migration cannot produce a renamed column without its token column.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'incompatible_schema', $failure->reason() );
		}
		self::assertSame( $queries, $wpdb->queries );
		self::assertSame( '13.0', $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
	}

	public function test_current_schema_with_old_column_fails_inspection_without_repair(): void {
		global $wpdb;
		$this->install_current_schema();
		$this->restore_predecessor_type_column();
		$queries = $wpdb->queries;
		$this->assert_incompatible_schema_fails_before_ddl( $wpdb );
		self::assertSame( $queries, $wpdb->queries );
	}

	public function test_historical_identity_retry_and_current_install_preserve_already_assigned_identity(): void {
		global $wpdb, $ran_booster_storage_test_options, $ran_booster_storage_test_option_apply_write, $ran_booster_storage_test_option_write_result;
		$this->install_current_schema();
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = '13.0';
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
		$ran_booster_storage_test_option_apply_write  = true;
		$ran_booster_storage_test_option_write_result = true;
		$this->historical_identity_upgrade();
		self::assertSame( $token, $wpdb->stored_rows()[0]['adoption_token'] );
		$wpdb->rows[0]['adoption_token']                              = null;
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = Database::$booster_db_version;
		( new Database() )->install();
		self::assertNull( $wpdb->stored_rows()[0]['adoption_token'], 'Current schemas never silently remint a missing token.' );
	}

	public function test_identity_backfill_failure_rolls_back_and_keeps_previous_marker(): void {
		global $wpdb, $ran_booster_storage_test_options;
		$this->install_current_schema();
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = '13.0';
		$wpdb->rows                   = array(
			array(
				'id'                     => 1,
				'provider'               => 'gh',
				'provider_repository_id' => '123',
				'adoption_token'         => null,
			),
		);
		$wpdb->query_failure_contains = 'COMMIT';
		try {
			$this->historical_identity_upgrade();
			self::fail( 'Failed identity commit must block readiness.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'identity_commit_failed', $failure->reason() );
		}
		self::assertNull( $wpdb->stored_rows()[0]['adoption_token'] );
		self::assertSame( '13.0', $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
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
		$connection->on_get_results = static function ( string $query, \Closure $fallback ) use ( $connection ): ?array {
			$rows = $fallback( $query );
			if ( 'SHOW ENGINES' === $query ) {
				$connection->database_name = 'other';
			}

			return $rows;
		};
		$connection->schema_tables  = $wpdb->schema_tables;
		try {
			( new Database( $connection ) )->require_recovery_ready();
			self::fail( 'The capability probe must not change the verified database.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'schema_read_failed', $failure->reason() );
		}
		self::assertSame( 'other', $connection->database_name );
		self::assertSame( array( 'SELECT DATABASE() AS db_name', 'SHOW ENGINES', 'SELECT DATABASE() AS db_name' ), $connection->read_queries );
		self::assertSame( array(), $connection->queries );
	}

	public function test_recovery_readiness_preserves_compatibility_failure_when_entry_capture_fails(): void {
		global $wpdb;
		$wpdb->database_name = '';
		$wpdb->server_info   = '5.7.44';
		try {
			( new Database() )->require_recovery_ready();
			self::fail( 'The capability result must reject an unsupported server.' );
		} catch ( DatabaseCompatibilityFailure $failure ) {
			self::assertSame( 'unsupported_version', $failure->reason() );
		}
		self::assertSame( array( 'SELECT DATABASE() AS db_name' ), $wpdb->read_queries );
	}

	public function test_recovery_readiness_requires_entry_capture_even_when_capability_passes(): void {
		global $wpdb;
		$wpdb->database_name = '';
		try {
			( new Database() )->require_recovery_ready();
			self::fail( 'A supported server without a verified entry session must be rejected.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'schema_read_failed', $failure->reason() );
		}
		self::assertSame( array( 'SELECT DATABASE() AS db_name', 'SHOW ENGINES' ), $wpdb->read_queries );
	}

	#[DataProvider( 'readiness_drift_provider' )]
	public function test_recovery_readiness_rejects_session_drift( int $read, string $drift ): void {
		global $wpdb;
		$this->install_current_schema();
		$wpdb->dbh                  = (object) array();
		$count                      = 0;
		$wpdb->before_database_read = static function () use ( $wpdb, &$count, $read, $drift ): void {
			if ( ++$count === $read ) {
				if ( 'database' === $drift ) {
					$wpdb->database_name = 'other';
				} elseif ( 'handle' === $drift ) {
					$wpdb->dbh = (object) array();
				} else {
					$wpdb->prefix = 'other_';
				}
			}
		};
		try {
			( new Database() )->require_recovery_ready();
			self::fail( 'A changed readiness context must be rejected.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'schema_read_failed', $failure->reason() );
		}
	}

	/** @return array<string, array{int, string}> */
	public static function readiness_drift_provider(): array {
		return array(
			'after version'        => array( 3, 'database' ),
			'after package schema' => array( 4, 'handle' ),
			'after attempt schema' => array( 5, 'prefix' ),
		);
	}

	public function test_recovery_readiness_never_migrates_or_repairs_tables(): void {
		global $wpdb, $ran_booster_storage_test_options;
		$this->install_current_schema();
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = '13.0';
		$queries = $wpdb->queries;
		try {
			( new Database() )->require_recovery_ready();
			self::fail( 'Recovery must not migrate an old database.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'unsupported_old_schema', $failure->reason() );
		}
		self::assertSame( $queries, $wpdb->queries );
		self::assertSame( '13.0', $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = Database::$booster_db_version;
		unset( $wpdb->schema_tables[ Database::attempt_table_name() ] );
		try {
			( new Database() )->require_recovery_ready();
			self::fail( 'Recovery must not recreate a missing attempt table.' );
		} catch ( DatabaseLifecycleFailure ) {
			self::assertArrayNotHasKey( Database::attempt_table_name(), $wpdb->schema_tables );
		}
		self::assertSame( $queries, $wpdb->queries );
	}

	/** Historical schema-13 evidence remains test-only; public lifecycle rejects this version. */
	private function historical_identity_upgrade(): void {
		( new HistoricalIdentityMigration( new Database() ) )->migrate_adoption_identities( ran_booster_table_name(), Database::attempt_table_name() );
	}

	private function restore_predecessor_type_column(): void {
		global $wpdb;
		$table                           = &$wpdb->schema_tables[ ran_booster_table_name() ];
		$table['columns']['type']        = $table['columns']['package_type'];
		$table['columnMetadata']['type'] = $table['columnMetadata']['package_type'];
		unset( $table['columns']['package_type'], $table['columnMetadata']['package_type'] );
		$table['indexes']['package_type']['columns'] = array( 'type', 'package' );
	}

	private function install_current_schema(): void {
		( new Database() )->install();
	}

	private function assert_incompatible_schema_fails_before_ddl( \wpdb $wpdb ): void {
		global $ran_booster_storage_test_options;

		$wpdb->schemas = array();
		try {
			( new Database() )->install();
			self::fail( 'Expected an incompatible schema to fail closed.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'incompatible_schema', $failure->reason() );
		}

		self::assertSame( array(), $wpdb->schemas );
		self::assertSame( '16.0', $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
	}

	public function test_schema_fifteen_upgrades_in_place_by_adding_provider_credential_index(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$this->install_current_schema();
		unset( $wpdb->schema_tables['wp_ran_booster_packages']['indexes']['provider_credential'] );
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = '15.0';
		$wpdb->rows[]  = array(
			'id'            => 1,
			'package'       => 'preserved/plugin.php',
			'provider'      => 'gh',
			'credential_id' => 'CredA',
		);
		$wpdb->schemas = array();
		$wpdb->queries = array();

		$database = new Database();
		self::assertFalse( $database->is_ready() );
		$database->maybe_upgrade();

		self::assertTrue( $database->is_ready() );
		self::assertSame( '16.0', $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
		self::assertSame( array(), $wpdb->schemas );
		self::assertSame( array( 'ALTER TABLE `wp_ran_booster_packages` ADD KEY provider_credential (provider, credential_id)' ), $wpdb->queries );
		self::assertSame(
			array( 'provider', 'credential_id' ),
			$wpdb->schema_tables['wp_ran_booster_packages']['indexes']['provider_credential']['columns'] ?? null
		);
		self::assertFalse( $wpdb->schema_tables['wp_ran_booster_packages']['indexes']['provider_credential']['unique'] ?? true );
		self::assertCount( 1, $wpdb->rows );
	}

	public function test_schema_fifteen_upgrade_is_idempotent_when_index_already_exists(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$this->install_current_schema();
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = '15.0';
		$wpdb->schemas = array();
		$wpdb->queries = array();

		( new Database() )->maybe_upgrade();

		self::assertSame( '16.0', $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
		self::assertSame( array(), $wpdb->schemas );
		self::assertSame( array(), $wpdb->queries );
	}

	public function test_schema_fifteen_rejects_corrupt_package_table_before_ddl(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$this->install_current_schema();
		unset(
			$wpdb->schema_tables['wp_ran_booster_packages']['indexes']['provider_credential'],
			$wpdb->schema_tables['wp_ran_booster_packages']['indexes']['provider_identity']
		);
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = '15.0';
		$wpdb->schemas = array();
		$wpdb->queries = array();

		try {
			( new Database() )->maybe_upgrade();
			self::fail( 'Expected a corrupt schema-15 table to fail before DDL.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'incompatible_schema', $failure->reason() );
		}

		self::assertSame( '15.0', $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
		self::assertSame( array(), $wpdb->schemas );
		self::assertSame( array(), $wpdb->queries );
	}

	public function test_schema_fifteen_recreates_missing_packages_table_without_alter_or_deleting_history(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$this->install_current_schema();
		$attempt_schema = $wpdb->schema_tables['wp_ran_booster_deployment_attempts'];
		unset( $wpdb->schema_tables['wp_ran_booster_packages'] );
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = '15.0';
		$wpdb->schemas = array();
		$wpdb->queries = array();

		( new Database() )->maybe_upgrade();

		self::assertSame( '16.0', $ran_booster_storage_test_options[ Database::VERSION_OPTION ] );
		self::assertCount( 1, $wpdb->schemas );
		self::assertSame( array(), $wpdb->queries );
		self::assertSame( $attempt_schema, $wpdb->schema_tables['wp_ran_booster_deployment_attempts'] );
		self::assertSame(
			array( 'provider', 'credential_id' ),
			$wpdb->schema_tables['wp_ran_booster_packages']['indexes']['provider_credential']['columns'] ?? null
		);
	}

	public function test_inspect_table_storage_handles_lower_case_table_names_one_without_poisoning_core_readiness(): void {
		global $wpdb;

		$wpdb->prefix                 = 'WP_';
		$wpdb->base_prefix            = 'WP_';
		$wpdb->options                = 'WP_options';
		$wpdb->lower_case_table_names = 1;

		$database = new Database( $wpdb );
		$database->install();
		self::assertTrue( $database->is_ready() );

		$inspected = $database->inspect_table_storage( 'WP_ran_booster_packages' );
		self::assertArrayHasKey( 'id', $inspected['columns'] );
		self::assertSame( array( true, array( 'id' ) ), $inspected['indexes']['PRIMARY'] ?? null );

		// A failing optional-table inspection must never poison Core readiness.
		try {
			$database->inspect_table_storage( 'WP_ran_booster_activity' );
			self::fail( 'Expected missing optional table inspection to fail.' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			self::assertSame( 'schema_read_failed', $failure->reason() );
		}
		self::assertTrue( $database->is_ready() );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class DatabaseCapabilityProbeFailureConnection {
	public string $last_error      = 'preserved-error';
	public bool $errors_suppressed = false;

	public function __construct( private bool $fail_server_identity ) {
	}

	public function suppress_errors( bool $suppress ): bool {
		$previous                = $this->errors_suppressed;
		$this->errors_suppressed = $suppress;

		return $previous;
	}

	public function db_server_info(): string {
		if ( $this->fail_server_identity ) {
			throw new RuntimeException( 'server-info-canary' );
		}

		return '8.4.6';
	}

	/** @return never */
	public function get_results( string $query ): array {
		// The probe must contain and replace this test-only low-level detail.
		throw new RuntimeException( $query . ' engine-probe-canary' );
	}
}
