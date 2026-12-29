<?php
/**
 * Unit tests for LocalTroubleshootingService local diagnostics and support-report checks.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use FilesystemIterator;
use LogicException;
use PHPUnit\Framework\Attributes\{After, Before, CoversClass, PreserveGlobalState, RunInSeparateProcess, TestWith};
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\RepositoryProvider\{ProviderDiagnosticResult, WebhookRejected};
use RAN\Secrets\{PosixLockedFile, SecretsFile};
use RAN\Storage\{Database, DatabaseLifecycleFailure};
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\Support\{InMemoryWpdb, TempDirectoryTrait};
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Webhook\WebhookStateStore;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use RuntimeException;
use WP_Error;
use wpdb;

#[CoversClass( LocalTroubleshootingService::class )]
final class LocalTroubleshootingServiceTest extends TestCase {
	use TempDirectoryTrait;

	private string $directory;
	private string $temporary_directory;
	private string $secrets_directory;
	private string $plugin_directory;
	private string $theme_directory;
	/** @var array<string, array{0: bool, 1: mixed}> */
	private array $saved_globals = array();

	#[Before]
	protected function prepare_fixture(): void {
		$this->directory           = $this->make_temp_dir( 'ran-booster-local-diagnostics-' );
		$this->temporary_directory = self::make_dir( $this->directory . '/temporary' );
		$this->secrets_directory   = self::make_dir( $this->directory . '/credentials' );
		$this->plugin_directory    = self::make_dir( $this->directory . '/plugins' );
		$this->theme_directory     = self::make_dir( $this->directory . '/themes' );
	}

	#[After]
	protected function restore_globals(): void {
		foreach ( array_keys( $this->saved_globals ) as $key ) {
			$this->restore_global( $key );
		}
	}

	public function test_returns_exactly_five_ordered_results_with_real_operational_state(): void {
		$service = $this->service();
		$payload = $service->diagnose();
		self::assertFalse( $payload['partial'] );
		self::assertCount( 5, $payload['results'] );
		self::assertSame( array( 'local.runtime.ready', 'local.filesystem.ready', 'local.destinations.ready', 'local.deployment_attempts.ready', 'local.deployment_worker.ready' ), self::codes( $payload['results'] ) );
		self::assertSame( array_fill( 0, 5, ProviderDiagnosticResult::PASSED ), array_map( static fn ( ProviderDiagnosticResult $result ): string => $result->status, $payload['results'] ) );
		self::assertSame( array(), $this->marker_files() );
		self::assertSame( array( 1, 1 ), array( $service->deployment_snapshot_reads, $service->worker_inspection_reads ) );
	}

	public function test_operational_rows_do_not_introduce_options_schedulers_or_logging(): void {
		$source = TroubleshootingTestFixtures::read_file( dirname( __DIR__, 2 ) . '/RAN/Troubleshooting/LocalTroubleshootingService.php' );
		TroubleshootingTestFixtures::assert_none_contained( array( 'get_option(', 'update_option(', 'add_option(', 'set_transient(', 'delete_transient(', 'wp_schedule_', 'as_schedule_', 'Logger' ), $source );
		preg_match_all( '/get_transient\(\s*([^)]+)\s*\)/', $source, $transient_reads );
		foreach ( $transient_reads[1] as $transient_key ) {
			self::assertSame( "'doing_cron'", trim( $transient_key ), 'Only read-only inspection of WordPress doing_cron is permitted.' );
		}
	}

	public function test_operational_rows_report_journal_retention_and_worker_states(): void {
		$service                      = $this->service();
		$service->deployment_snapshot = null;
		$rows                         = $service->diagnose()['results'];
		self::assert_diagnostic( $rows[3], 'local.deployment_attempts.unavailable', ProviderDiagnosticResult::FAILED );
		self::assert_diagnostic( $rows[4], 'local.deployment_worker.unavailable', ProviderDiagnosticResult::FAILED );

		$service->deployment_snapshot = self::snapshot( 2, 0, 1, '2026-07-19 00:00:00', '2026-07-19 00:01:00' );
		$service->worker_inspection   = self::worker_inspection( 'missing' );
		$rows                         = $service->diagnose()['results'];
		self::assert_diagnostic( $rows[3], 'local.deployment_attempts.attention_required', ProviderDiagnosticResult::WARNING );
		self::assert_diagnostic( $rows[4], 'local.deployment_worker.wakeup_missing', ProviderDiagnosticResult::WARNING );

		$service->deployment_snapshot     = self::snapshot();
		$service->retention_configuration = array(
			'valid'        => false,
			'maximum_rows' => 200,
			'source'       => 'configured',
		);
		self::assert_diagnostic( $service->diagnose()['results'][3], 'local.deployment_attempts.retention_configuration_invalid', ProviderDiagnosticResult::WARNING, array( 'default for that setting' ), array( '200 through 100000' ) );

		$service->worker_inspection = self::worker_inspection( 'unavailable' );
		self::assert_diagnostic( $service->diagnose()['results'][4], 'local.deployment_worker.unavailable', ProviderDiagnosticResult::FAILED );

		$service->deployment_snapshot = self::snapshot( 2, 1, 0, '2026-07-19 00:00:00' );
		$service->worker_inspection   = self::worker_inspection( 'missing' );
		self::assert_diagnostic( $service->diagnose()['results'][4], 'local.deployment_worker.ready', ProviderDiagnosticResult::PASSED );
	}

	public function test_deployment_snapshot_dependency_failure_is_isolated_to_operational_rows(): void {
		$database                           = new AttemptRepositoryDatabase();
		$database->before_query             = static fn (): never => throw new RuntimeException( 'token_canary' );
		$service                            = $this->service( $this->directory . '/secrets.php', new DeploymentAttemptRepository( $database, 'wp_ran_booster_deployment_attempts' ) );
		$service->use_deployment_dependency = true;
		$rows                               = $service->diagnose()['results'];

		self::assertSame( array( 'local.runtime.ready', 'local.deployment_attempts.unavailable', 'local.deployment_worker.unavailable' ), array( $rows[0]->code, $rows[3]->code, $rows[4]->code ) );
		self::assertSame( 1, $service->deployment_snapshot_reads );
	}

	/** @param list<string> $expected_codes */
	#[TestWith( array( 'multisite', array( 'local.runtime.multisite_unsupported' ), null ), 'multisite' )]
	#[TestWith( array( 'unsupported database', array( 'local.runtime.ready', 'local.database.unsupported' ), null ), 'unsupported database' )]
	#[TestWith( array( 'unready schema', array( 'local.runtime.ready', 'local.database.schema_unavailable' ), DatabaseLifecycleFailure::REQUIREMENT ), 'unready schema' )]
	public function test_blocked_prologues_stop_before_filesystem_and_operational_access_for_diagnose_and_support_report( string $kind, array $expected_codes, ?string $expected_remediation ): void {
		$unsupported_connection = $this->createStub( wpdb::class );
		$unsupported_connection->method( 'db_server_info' )->willReturn( '5.7.44' );
		$unsupported_connection->method( 'get_results' )->willThrowException( new LogicException( 'An old server must fail before engine or custom-table reads.' ) );
		$unready_database = $this->createStub( Database::class );
		$unready_database->method( 'is_supported' )->willReturn( true );
		$unready_database->method( 'is_ready' )->willReturn( false );

		foreach ( array( 'diagnose', 'diagnose_for_support_report' ) as $method ) {
			$service = match ( $kind ) {
				'unsupported database' => $this->service( database: new Database( $unsupported_connection ) ),
				'unready schema'       => $this->service( database: $unready_database ),
				default                => $this->service(),
			};
			if ( 'multisite' === $kind ) {
				$service->multisite = true;
			}
			$payload = 'diagnose' === $method ? $service->diagnose() : $service->diagnose_for_support_report();
			$context = $kind . ' (' . $method . ')';
			self::assertTrue( $payload['partial'], $context );
			self::assertSame( $expected_codes, self::codes( $payload['results'] ), $context );
			if ( null !== $expected_remediation ) {
				self::assertSame( $expected_remediation, $payload['results'][1]->remediation, $context );
			}
			self::assertSame( array( 0, 0, 0 ), array( $service->filesystem_reads, $service->marker_opens, $service->deployment_snapshot_reads ), $context );
		}
	}

	public function test_support_report_skips_journal_and_worker_inspection(): void {
		$service = $this->service();
		$payload = $service->diagnose_for_support_report();
		self::assertFalse( $payload['partial'] );
		self::assertSame( array( 'local.runtime.ready', 'local.filesystem.ready', 'local.destinations.ready' ), self::codes( $payload['results'] ) );
		self::assertSame( array( 0, 0 ), array( $service->deployment_snapshot_reads, $service->worker_inspection_reads ) );
	}

	public function test_runtime_version_gating_reports_unsupported_wordpress_and_php_without_hiding_other_rows(): void {
		$service                    = $this->service();
		$service->wordpress_version = '6.9.9';
		$payload                    = $service->diagnose();
		self::assertFalse( $payload['partial'] );
		self::assertSame( 'local.runtime.unsupported', $payload['results'][0]->code );
		self::assertCount( 5, $payload['results'] );

		$service->wordpress_version = '7.0.1';
		self::assertSame( 'local.runtime.ready', $service->diagnose()['results'][0]->code );

		$service->php_version = '8.2.99';
		$result               = $service->diagnose()['results'][0];
		self::assertSame( array( 'local.runtime.unsupported', 'Upgrade to WordPress 7.0 or newer and PHP 8.3 or newer, then run diagnostics again.' ), array( $result->code, $result->remediation ) );
	}

	public function test_disabled_file_modifications_diagnostic(): void {
		$disabled                             = $this->service();
		$disabled->file_modifications_allowed = false;
		self::assertSame( array( 'local.filesystem.modifications_disabled', 2 ), array( $disabled->diagnose()['results'][1]->code, $disabled->marker_opens ) );
	}

	/**
	 * @param list<string> $messages
	 * @param list<string> $remediations
	 * @param list<string> $forbidden
	 */
	#[TestWith( array( 'ftpext', null, array( 'WordPress resolved ftpext instead of direct' ), array(), array() ), 'non-direct ftpext method' )]
	#[TestWith( array( 'ftpext', true, array( 'detected ftpext; the PHP process user does not own WP_PLUGIN_DIR' ), array( 'Align WordPress file and WP_PLUGIN_DIR ownership with the PHP process user' ), array() ), 'plugin ownership mismatch' )]
	#[TestWith( array( 'ftpsockets', null, array( 'WordPress resolved ftpsockets instead of direct' ), array(), array( 'does not own WP_PLUGIN_DIR' ) ), 'no-posix fallback' )]
	#[TestWith( array( 'ghp_secret_method_canary', null, array(), array(), array( 'ghp_secret_method_canary' ) ), 'unsafe secret method canary' )]
	public function test_direct_filesystem_unavailable_diagnostics( string $method, ?bool $ownership_mismatch, array $messages, array $remediations, array $forbidden ): void {
		$service                            = $this->service();
		$service->filesystem_method         = $method;
		$service->plugin_ownership_mismatch = $ownership_mismatch;
		self::assert_diagnostic( $service->diagnose()['results'][1], 'local.filesystem.direct_unavailable', messages: $messages, remediations: $remediations, forbidden_messages: $forbidden );
		self::assertSame( 2, $service->marker_opens, 'Only the plugin and theme destination probes should run.' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_filesystem_constants_and_file_mod_filter_attribution(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		$mu_dir      = $this->directory . '/secret-host-root/mu-plugins';
		$plugin_dir  = $this->directory . '/secret-host-root/plugins';
		$mu_file     = $mu_dir . '/host-lockdown.php';
		$plugin_file = $plugin_dir . '/audit-logger/includes/policy.php';
		TroubleshootingTestFixtures::write_file( $mu_file, "<?php\nreturn static fn (): bool => false;\n" );
		TroubleshootingTestFixtures::write_file( $plugin_file, "<?php\nreturn new class() { public function pass_through( bool \$allowed ): bool { return \$allowed; } };\n" );

		self::define_wp_constant( 'WPMU_PLUGIN_DIR', $mu_dir );
		self::define_wp_constant( 'WP_PLUGIN_DIR', $plugin_dir );

		$mu_closure                          = require $mu_file;
		$audit_logger                        = require $plugin_file;
		$service                             = $this->service();
		$service->file_modifications_allowed = false;
		$set_callbacks                       = fn ( array $callbacks ) => $this->override_global( 'wp_filter', array( 'file_mod_allowed' => (object) array( 'callbacks' => array( 10 => $callbacks ) ) ) );

		$set_callbacks( array( 'mu' => array( 'function' => $mu_closure ) ) );
		self::assert_diagnostic( $service->diagnose()['results'][1], 'local.filesystem.modifications_disabled', messages: array( 'file_mod_allowed filter (registered by must-use plugin host-lockdown.php)' ), forbidden_messages: array( 'secret-host-root', $this->directory ) );

		$set_callbacks( TroubleshootingTestFixtures::assoc( core_false: array( 'function' => static fn (): bool => false ), innocent: array( 'function' => array( $audit_logger, 'pass_through' ) ) ) );
		$mixed_result = $service->diagnose()['results'][1];
		self::assertSame( array( 'local.filesystem.modifications_disabled', 'WordPress file modifications are disabled by a file_mod_allowed filter.' ), array( $mixed_result->code, $mixed_result->message ) );
		self::assertStringNotContainsString( 'audit-logger', $mixed_result->message );
		$this->restore_global( 'wp_filter' );

		self::define_wp_constant( 'DISALLOW_FILE_MODS', true );
		self::assert_diagnostic( $service->diagnose()['results'][1], 'local.filesystem.modifications_disabled', messages: array( 'DISALLOW_FILE_MODS constant in wp-config.php' ), remediations: array( 'wp-config.php' ) );

		self::define_wp_constant( 'FS_METHOD', 'ssh2' );
		$service->file_modifications_allowed = true;
		$service->filesystem_method          = 'ssh2';
		self::assert_diagnostic( $service->diagnose()['results'][1], 'local.filesystem.direct_unavailable', messages: array( 'detected ssh2 via explicit FS_METHOD constant' ), remediations: array( 'FS_METHOD constant in wp-config.php' ) );

		$service->filesystem_method = 'ftpext';
		self::assert_diagnostic( $service->diagnose()['results'][1], 'local.filesystem.direct_unavailable', messages: array( 'WordPress resolved ftpext instead of direct' ), forbidden_messages: array( 'via explicit FS_METHOD constant' ) );
	}

	public function test_canonical_path_resolution_and_marker_permissions_before_promotion(): void {
		$restricted = $this->service();
		$restricted->diagnose();
		self::assertSame( array_fill( 0, 4, 0600 ), $restricted->permissions_before_promotion );
		self::assertSame( array(), $this->marker_files() );

		$real_parent = self::make_dir( $this->directory . '/real-parent/nested' );
		$real_base   = dirname( $real_parent );
		$link_parent = $this->directory . '/linked-parent';
		symlink( $real_base, $link_parent );

		foreach ( array(
			array( $link_parent . '/nested', $real_parent . '/', $link_parent, $real_base ),
			array( $this->temporary_directory . '/../temporary', $this->temporary_directory . '/', '..', $this->temporary_directory ),
		) as list( $configured_dir, $expected_prefix, $forbidden_segment, $marker_root ) ) {
			$service                      = $this->service();
			$service->temporary_directory = $configured_dir;
			self::assertSame( 'local.filesystem.ready', $service->diagnose()['results'][1]->code );
			self::assertNotSame( array(), $service->opened_paths );
			self::assertStringStartsWith( $expected_prefix, $service->opened_paths[0] );
			self::assertStringNotContainsString( $forbidden_segment, $service->opened_paths[0] );
			self::assertSame( array(), $this->marker_files( $marker_root ) );
		}
	}

	#[TestWith( array( 'replace_directory_on_open', 'empty', null ), 'replace_directory_on_open' )]
	#[TestWith( array( 'fail_permission', 'empty', null ), 'fail_permission' )]
	#[TestWith( array( 'fail_promotion', 'empty', null ), 'fail_promotion' )]
	#[TestWith( array( 'fail_cleanup', 'non_empty', null ), 'fail_cleanup' )]
	#[TestWith( array( 'race_on_promotion', 'canary', 'attacker replacement canary' ), 'race_on_promotion' )]
	#[TestWith( array( 'race_destination', 'canary', 'destination race canary' ), 'race_destination' )]
	public function test_filesystem_probe_faults_and_toctou_races_fail_safely( string $fault, string $expected_marker_state, ?string $expected_canary ): void {
		$fault_dir                    = self::make_dir( $this->temporary_directory . '/' . $fault );
		$service                      = $this->service();
		$service->temporary_directory = $fault_dir;
		match ( $fault ) {
			'replace_directory_on_open' => $service->replace_directory_on_open = $fault_dir,
			'fail_permission'           => $service->fail_permission           = true,
			'fail_promotion'            => $service->fail_promotion            = $fault_dir,
			'fail_cleanup'              => $service->fail_cleanup              = $fault_dir,
			'race_on_promotion'         => $service->race_on_promotion         = $fault_dir,
			default                     => $service->race_destination          = $fault_dir,
		};

		self::assertSame( 'local.filesystem.unavailable', $service->diagnose()['results'][1]->code );
		self::assertContains( $fault_dir, array_map( 'dirname', $service->opened_paths ) );
		if ( 'empty' === $expected_marker_state ) {
			self::assertSame( array(), $this->marker_files( $fault_dir ) );
		} elseif ( 'non_empty' === $expected_marker_state ) {
			self::assertNotSame( array(), $this->marker_files( $fault_dir ) );
		} else {
			self::assertIsString( $expected_canary );
			self::assertContains( $expected_canary, self::marker_contents( $fault_dir ) );
		}
	}

	public function test_filesystem_symlink_guards_raced_markers_permission_substitution_and_destination_failure(): void {
		$target          = $this->directory . '/credential-target';
		$link            = $this->secrets_directory . '/symlink-secrets.json';
		$symlink_service = $this->service( $link );
		TroubleshootingTestFixtures::write_file( $target, 'credential target canary' );
		symlink( $target, $link );
		self::assertSame( array( 'local.filesystem.unavailable', 2, 'credential target canary' ), array( $symlink_service->diagnose()['results'][1]->code, $symlink_service->marker_opens, TroubleshootingTestFixtures::read_file( $target ) ) );

		$raced_dir                  = self::make_dir( $this->temporary_directory . '/raced-marker' );
		$raced                      = $this->service();
		$raced->temporary_directory = $raced_dir;
		$marker                     = $raced_dir . '/.ran-booster-diagnostic-' . $raced->next_suffix() . '.pending';
		TroubleshootingTestFixtures::write_file( $marker, 'race canary' );
		self::assertSame( array( 'local.filesystem.unavailable', 2, 'race canary' ), array( $raced->diagnose()['results'][1]->code, $raced->marker_opens, TroubleshootingTestFixtures::read_file( $marker ) ) );

		$perm_dir    = self::make_dir( $this->temporary_directory . '/permission-substitution' );
		$perm_target = $this->directory . '/permission-target';
		TroubleshootingTestFixtures::write_file( $perm_target, 'permission target canary' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		chmod( $perm_target, 0644 );
		$perm_service                               = $this->service();
		$perm_service->temporary_directory          = $perm_dir;
		$perm_service->plugin_directory             = $perm_dir;
		$perm_service->substitute_before_permission = $perm_target;
		self::assertSame( 'local.filesystem.unavailable', $perm_service->diagnose()['results'][1]->code );
		self::assertContains( $perm_dir, array_map( 'dirname', $perm_service->opened_paths ) );
		clearstatcache( true, $perm_target );
		self::assertSame( array( 0644, 'permission target canary' ), array( fileperms( $perm_target ) & 0777, TroubleshootingTestFixtures::read_file( $perm_target ) ) );

		self::remove_tree( $this->plugin_directory );
		$rows = $this->service()->diagnose()['results'];
		self::assertSame( array( 'local.filesystem.ready', 'local.destinations.unavailable' ), array( $rows[1]->code, $rows[2]->code ) );
	}

	public function test_result_payload_never_contains_secret_or_path_canaries(): void {
		$secret_canary                = 'ghp_secret_diagnostic_canary';
		$path_canary                  = 'absolute-path-diagnostic-canary';
		$directory                    = self::make_dir( $this->directory . '/' . $path_canary . '/' . $secret_canary );
		$service                      = $this->service();
		$service->temporary_directory = $directory;
		$service->fail_promotion      = $directory;

		$encoded = wp_json_encode( array_map( static fn ( ProviderDiagnosticResult $result ): array => $result->to_array(), $service->diagnose()['results'] ), JSON_THROW_ON_ERROR );
		self::assertIsString( $encoded );
		TroubleshootingTestFixtures::assert_none_contained( array( $secret_canary, $path_canary, $this->directory, 'Authorization:' ), $encoded );
	}

	#[TestWith( array( false, false, '15.0', 'unsupported', '15.0', true, 'MySQL 8.0' ), 'unsupported database' )]
	#[TestWith( array( true, false, null, 'schema_unavailable', 'Unavailable', true, null ), 'schema unavailable' )]
	#[TestWith( array( true, true, null, 'ready', null, false, null ), 'ready database' )]
	public function test_database_installation_status_reports_without_running_upgrades( bool $supported, bool $is_ready, ?string $recorded_schema, string $state, ?string $schema_version, bool $expect_steps, ?string $first_step ): void {
		$db_status = $this->installation_service( $supported, $is_ready )->database_installation_status( 'ready' === $state ? Database::$booster_db_version : $recorded_schema );
		self::assertIsArray( $db_status );
		self::assertIsArray( $db_status['steps'] );
		self::assertSame( array( $state, 'ready' === $state ? Database::$booster_db_version : $schema_version, $expect_steps ), array( $db_status['state'], $db_status['schema_version'], array() !== $db_status['steps'] ) );
		if ( null !== $first_step ) {
			self::assertStringContainsString( $first_step, $db_status['steps'][0] );
		}
	}

	public function test_package_inventory_status_reports_without_running_upgrades(): void {
		$inv_status = $this->installation_service( false, false )->package_inventory_status();
		self::assertIsArray( $inv_status );
		self::assertSame( 'unavailable', $inv_status['state'] );
		self::assertNotEmpty( $inv_status['steps'] );

		$ready                    = $this->installation_service( true, true );
		$plugin_rows              = array();
		$make_row                 = static fn ( string $package, string $provider = 'gh' ): object => (object) TroubleshootingTestFixtures::assoc( package: $package, repository: 'owner/repo', branch: 'main', package_type: 1, provider: $provider, deployment_policy: 'manual', source: 'branch', private: 0 );
		$wpdb                     = new InMemoryWpdb();
		$wpdb->handle_prepare     = static fn ( string $query, array $args ): string => '' === $query ? '' : (string) ( $args[1] ?? '' );
		$wpdb->handle_get_results = static function ( string $query ) use ( &$plugin_rows ): array {
			return '1' === $query ? $plugin_rows : array();
		};
		$this->override_global( 'wpdb', $wpdb );

		foreach ( array(
			array( array( $make_row( 'broken/broken.php', 'INVALID_PROVIDER' ) ), 'incomplete', false, null, '1 saved package record has invalid settings', true ),
			array( array_map( static fn ( int $index ): object => $make_row( "pkg-{$index}/pkg-{$index}.php" ), range( 1, 101 ) ), 'incomplete', true, null, 'more than 100 package records', true ),
			array( array( $make_row( 'healthy/healthy.php' ) ), 'ready', true, 1, null, false ),
		) as list( $rows, $state, $check_counts, $plugins, $message, $expect_steps ) ) {
			$plugin_rows = $rows;
			$status      = $ready->package_inventory_status();
			self::assertIsArray( $status );
			self::assertIsArray( $status['steps'] );
			self::assertSame( array( $state, $expect_steps ), array( $status['state'], array() !== $status['steps'] ) );
			if ( $check_counts ) {
				self::assertSame( array( $plugins, 0 ), array( $status['plugins'], $status['themes'] ) );
			}
			if ( null !== $message ) {
				self::assertStringContainsString( $message, $status['message'] );
			}
		}
	}

	public function test_zero_inode_file_identity_comparisons_are_rejected(): void {
		$zero_pair = array(
			'dev' => 42,
			'ino' => 0,
		);
		$nonzero   = array(
			'dev' => 42,
			'ino' => 12345,
		);
		$zero_stat = $zero_pair + array(
			'mode'  => 0100600,
			'nlink' => 1,
		);
		self::assertFalse( PosixLockedFile::same_inode( $zero_pair, $zero_pair ) );
		self::assertTrue( PosixLockedFile::same_inode( $nonzero, $nonzero ) );

		$zero_inode_service = new class( new SecretsFile( $this->secrets_directory . '/secrets.json', array() ), $zero_stat ) extends LocalTroubleshootingService {
			/** @var list<string> */
			public array $inspected_paths = array();
			/** @param array<int|string, int> $stat */
			public function __construct( SecretsFile $secrets, private readonly array $stat ) {
				parent::__construct( $secrets );
			}
			/** @return array<int|string, int> */
			protected function path_stat( string $path ): array {
				$this->inspected_paths[] = $path;
				return $this->stat;
			}
		};

		// Irreducible private-method probe: handle_matches_path() is private and probe_directory() calls native fstat(), which never yields ino => 0 on real POSIX files.
		$marker = $this->temporary_directory . '/zero-inode-marker';
		self::assertFalse( ( new ReflectionMethod( LocalTroubleshootingService::class, 'handle_matches_path' ) )->invoke( $zero_inode_service, $zero_stat, $marker ) );
		self::assertSame( array( $marker ), $zero_inode_service->inspected_paths );
	}

	public function test_diagnose_surfaces_retained_webhook_intake_rejections_safely_for_every_closed_reason(): void {
		$store   = TroubleshootingTestFixtures::in_memory_webhook_store();
		$service = $this->service( webhook_state: $store );
		self::assertCount( 5, $service->diagnose()['results'] );
		self::assertNull( $service->webhook_intake_rejection_result() );

		$base_epoch = 1788429600;
		foreach ( WebhookRejected::REASONS as $index => $reason ) {
			$timestamp = gmdate( 'Y-m-d\TH:i:s', $base_epoch + ( $index * WebhookStateStore::REJECTION_THROTTLE_SECONDS ) ) . '.123456Z';
			self::assertSame( WebhookStateStore::WRITE_APPLIED, $store->record_rejected( 'gh', $reason, $timestamp ), $reason );
			self::assertCount( 5, $service->diagnose()['results'], $reason );
			$row = $service->webhook_intake_rejection_result( 'gh' );
			self::assertInstanceOf( ProviderDiagnosticResult::class, $row, $reason );
			self::assert_diagnostic( $row, 'local.webhook_intake.rejected', ProviderDiagnosticResult::WARNING, array( $reason, WebhookStateStore::utc_seconds( $timestamp ) ), context: $reason );
		}

		$store   = TroubleshootingTestFixtures::in_memory_webhook_store();
		$service = $this->service( webhook_state: $store );
		foreach ( array(
			array( 'signature_missing', '2026-09-03T10:00:00Z', 'missing webhook signature header', array( 'stripping the signature header' ), array(), true ),
			array( 'request_too_large', '2026-09-03T10:02:00Z', '512 KiB', array( '512 KiB', 'Reinstall', 'Git provider webhook history' ), array( 'Reduce webhook payload size' ), false ),
			array( 'signature_mismatch', '2026-09-03T10:05:00Z', 'did not match any saved signing secret', array(), array(), false ),
		) as list( $reason, $timestamp, $expected_message, $expected_remediation, $forbidden_remediation, $check_unrelated_provider ) ) {
			$store->record_rejected( 'gh', $reason, $timestamp );
			if ( $check_unrelated_provider ) {
				self::assertNull( $service->webhook_intake_rejection_result( 'bb' ) );
			}
			$row = $service->webhook_intake_rejection_result( 'gh' );
			self::assertInstanceOf( ProviderDiagnosticResult::class, $row );
			self::assert_diagnostic( $row, 'local.webhook_intake.rejected', messages: array( $expected_message ), remediations: $expected_remediation, forbidden_remediations: $forbidden_remediation );
		}

		$store->record_rejected( 'bb', 'signature_malformed', '2026-09-03T10:10:00Z' );
		$store->record_rejected( 'gl', 'profiles_missing', '2026-09-03T10:02:00Z' );
		$store->record_rejected( 'gt', 'scope_mismatch', '2026-09-03T10:01:00Z' );
		$multi_row = $service->webhook_intake_rejection_result();
		self::assertInstanceOf( ProviderDiagnosticResult::class, $multi_row );
		self::assertLessThanOrEqual( 512, strlen( $multi_row->message ) );
		self::assert_diagnostic( $multi_row, 'local.webhook_intake.rejected', ProviderDiagnosticResult::WARNING, array( 'bb signature_malformed at 2026-09-03T10:10:00Z', 'gh signature_mismatch at 2026-09-03T10:05:00Z', 'and 1 more provider.' ) );

		$storage = array(
			'exists' => false,
			'value'  => array(),
		);
		$store   = new WebhookStateStore(
			static function ( string $option, mixed $expected, mixed $replacement, bool $was_present ) use ( &$storage ): bool {
				unset( $option, $expected, $was_present );
				$storage = array(
					'exists' => true,
					'value'  => $replacement,
				);
				return true;
			},
			static function () use ( &$storage ): array {
				return $storage;
			}
		);
		$service = $this->service( webhook_state: $store );
		$store->record_verified( 'gh', '4001', '2026-09-03T10:05:00Z', 'owner_hook' );
		$store->record_rejected( 'gh', 'signature_mismatch', '2026-09-03T10:05:00Z' );
		self::assertArrayHasKey( '@rejected:gh', $storage['value'] );
		self::assertNull( $service->webhook_intake_rejection_result( 'gh' ) );
		self::assertNull( $service->webhook_intake_rejection_result() );
	}

	public function test_deployment_worker_reports_overdue_wakeup_cron_lock_disabled_cron_and_backlog(): void {
		$now                              = 1788429600;
		$service                          = $this->service();
		$service->deployment_snapshot     = self::snapshot( queued: 3 );
		$service->worker_inspection       = self::worker_inspection( 'scheduled', $now - 750 );
		$service->last_worker_activity_at = $now - 900;
		$service->cron_array              = array(
			$now - 750 => array( 'ran_booster_run_deployment' => array( 'abc' => array( 'schedule' => false ) ) ),
			'version'  => 2,
		);
		self::assert_diagnostic( $service->diagnose()['results'][4], 'local.deployment_worker.wakeup_overdue', ProviderDiagnosticResult::WARNING, array( '3 queued, 0 running', '2026-09-03T09:45:00Z', 'ran_booster_run_deployment overdue by 12m 30s' ) );

		$service->doing_cron_lock = sprintf( '%.22F', (float) ( $now - 180 ) );
		self::assertSame( 'local.deployment_worker.wakeup_overdue', $service->diagnose()['results'][4]->code );
		$service->doing_cron_lock = sprintf( '%.22F', (float) ( $now - 600 ) );
		self::assert_diagnostic( $service->diagnose()['results'][4], 'local.deployment_worker.cron_lock_stuck', ProviderDiagnosticResult::WARNING, array( 'doing_cron lock held for 10m', 'ran_booster_run_deployment overdue by 12m 30s' ) );

		$disabled                      = $this->service();
		$disabled->disable_wp_cron     = true;
		$disabled->deployment_snapshot = self::snapshot( queued: 2 );
		$disabled->worker_inspection   = self::worker_inspection( 'scheduled', $now - 30 );
		self::assert_diagnostic( $disabled->diagnose()['results'][4], 'local.deployment_worker.cron_disabled', ProviderDiagnosticResult::WARNING, array( '2 queued, 0 running; no recent worker activity recorded', 'DISABLE_WP_CRON is enabled with no recent worker tick' ) );
		self::assertSame( 0, $disabled->loopback_probe_calls );

		$backlog             = $this->service();
		$backlog->cron_array = array(
			$now - 360 => TroubleshootingTestFixtures::assoc( wp_maybe_auto_update: array( 'h1' => array( 'schedule' => 'twicedaily' ) ), wp_scheduled_delete: array( 'h2' => array( 'schedule' => 'daily' ) ), ran_booster_housekeep: array( 'h3' => array( 'schedule' => 'hourly' ) ) ),
			$now + 300 => array( 'wp_version_check' => array( 'h4' => array( 'schedule' => 'twicedaily' ) ) ),
		);
		self::assert_diagnostic( $backlog->diagnose()['results'][4], 'local.deployment_worker.cron_backlog', ProviderDiagnosticResult::WARNING, array( '2 overdue non-Booster WP-Cron tasks (including wp_maybe_auto_update)' ), array( 'WordPress automatic updates' ) );

		$backlog->cron_array = array( $now - 360 => array( 'wp_version_check' => array( 'h4' => array( 'schedule' => 'twicedaily' ) ) ) );
		self::assert_diagnostic( $backlog->diagnose()['results'][4], 'local.deployment_worker.cron_backlog', ProviderDiagnosticResult::WARNING, array( '1 overdue non-Booster WP-Cron task (including wp_version_check, which triggers wp_maybe_auto_update)' ) );
	}

	public function test_deployment_worker_resolves_last_activity_from_attempts_wpdb_and_recorded_wakeup(): void {
		$now        = 1788429600;
		$attempt_db = new AttemptRepositoryDatabase();
		$rows       = array(
			8 => self::attempt_row( 8, str_repeat( 'b', 32 ), TroubleshootingTestFixtures::assoc( state: 'succeeded', resolved_ref: str_repeat( 'c', 40 ), mutation_started_at: '2026-09-03 09:54:00', outcome_code: 'deployed', created_at: '2026-09-03 09:53:50', finished_at: '2026-09-03 09:55:15' ) ),
		);
		for ( $i = 1; $i <= 30; ++$i ) {
			$rows[ 8 + $i ] = self::attempt_row( 8 + $i, str_pad( dechex( 8 + $i ), 32, 'a', STR_PAD_LEFT ) );
		}
		$attempt_db->rows                         = $rows;
		$real_attempts                            = $this->service( deployment_attempts: $this->attempt_repository( $attempt_db ) );
		$real_attempts->use_deployment_dependency = true;
		$real_attempts->disable_wp_cron           = true;
		$real_attempts->worker_inspection         = self::worker_inspection( 'scheduled', $now - 10 );
		self::assert_diagnostic( $real_attempts->diagnose()['results'][4], 'local.deployment_worker.ready', messages: array( '30 queued, 0 running; last worker activity 2026-09-03T09:55:15Z' ), forbidden_messages: array( '09:59:30' ) );

		$last_query               = '';
		$wpdb                     = new InMemoryWpdb();
		$wpdb->handle_prepare     = static fn ( string $query, array $args ): string => str_replace( '%i', (string) ( $args[0] ?? '' ), $query );
		$wpdb->handle_get_results = static function ( string $query ) use ( &$last_query ): array {
			$last_query = $query;
			return array( (object) TroubleshootingTestFixtures::assoc( max_finished_at: '2026-09-03 09:58:00', max_mutation_started_at: '2026-09-03 09:57:00', max_running_created_at: null ) );
		};
		$this->override_global( 'wpdb', $wpdb );
		self::assert_diagnostic( $real_attempts->diagnose()['results'][4], 'local.deployment_worker.ready', messages: array( 'last worker activity 2026-09-03T09:58:00Z' ) );
		self::assertStringContainsString( 'wp_ran_booster_deployment_attempts', $last_query );
		$this->restore_global( 'wpdb' );

		$wakeup_only                            = $this->service( deployment_attempts: $this->attempt_repository( new AttemptRepositoryDatabase() ) );
		$wakeup_only->use_deployment_dependency = true;
		$wakeup_only->disable_wp_cron           = true;
		$wakeup_only->last_worker_wakeup_at     = $now - 120;
		$wakeup_only->worker_inspection         = self::worker_inspection( 'scheduled', $now - 30 );
		self::assert_diagnostic( $wakeup_only->diagnose()['results'][4], 'local.deployment_worker.ready', messages: array( 'last worker activity 2026-09-03T09:58:00Z' ) );
		self::assertSame( 0, $wakeup_only->loopback_probe_calls );
		self::assertArrayHasKey( 'last_worker_wakeup_at', LocalTroubleshootingService::wp_cron_status() );
	}

	public function test_loopback_probe_runs_only_on_explicit_diagnose_and_never_leaks_secrets_or_bodies(): void {
		$service                     = $this->service();
		$service->use_loopback_probe = true;
		$service->loopback_url       = 'https://example.test/wp-cron.php?doing_wp_cron=ran_booster_probe';
		$service->loopback_response  = TroubleshootingTestFixtures::assoc( response: array( 'code' => 200 ), body: 'secret_body_canary ghp_secret_body_canary' );

		$service->diagnose_for_support_report();
		LocalTroubleshootingService::wp_cron_status();
		self::assertSame( array( 0, array() ), array( $service->loopback_probe_calls, $service->loopback_requests ) );

		self::assert_diagnostic( $service->diagnose()['results'][4], 'local.deployment_worker.ready', ProviderDiagnosticResult::PASSED, array( 'wp-cron.php loopback HTTP 200' ) );
		self::assertSame( 1, $service->loopback_probe_calls );
		self::assertSame(
			array( TroubleshootingTestFixtures::assoc( url: 'https://example.test/wp-cron.php?doing_wp_cron=ran_booster_probe', args: TroubleshootingTestFixtures::assoc( timeout: 3, blocking: true, redirection: 0, sslverify: false, cookies: array(), headers: array() ) ) ),
			$service->loopback_requests
		);

		$http_canaries = array( 'secret_realm', 'secret_cookie', '/var/www', 'ghp_hostile_body_canary', '<html>' );
		foreach ( array( 401, 403, 500 ) as $status_code ) {
			$service->loopback_response = TroubleshootingTestFixtures::assoc(
				response: array( 'code' => $status_code ),
				headers: array(
					'www-authenticate' => 'Basic realm="secret_realm"',
					'set-cookie'       => 'wordpress_logged_in_abc=secret_cookie',
				),
				body: '<html>/var/www/private/wp-config.php Authorization: Bearer ghp_hostile_body_canary</html>'
			);
			self::assert_diagnostic( $service->diagnose()['results'][4], 'local.deployment_worker.loopback_failed', ProviderDiagnosticResult::WARNING, array( 'wp-cron.php loopback returned HTTP ' . $status_code ), forbidden_messages: $http_canaries, forbidden_remediations: $http_canaries );
		}

		$transport_canaries = array( '/var/www', 'ghp_tls_canary', 'internal.secret.local', '127.0.0.1', 'cURL' );
		foreach ( array(
			'cURL error 28: Operation timed out after 3001ms on /var/www/site'        => 'wp-cron.php loopback timed out',
			'cURL error 60: SSL certificate problem for internal.host ghp_tls_canary' => 'wp-cron.php loopback failed with a TLS transport error',
			'cURL error 6: Could not resolve host: internal.secret.local'             => 'wp-cron.php loopback failed with a DNS transport error',
			'cURL error 7: Failed to connect to 127.0.0.1 port 443'                   => 'wp-cron.php loopback failed with a connection error',
		) as $raw_error => $expected_phrase ) {
			$service->loopback_response = new WP_Error( 'http_request_failed', $raw_error );
			self::assert_diagnostic( $service->diagnose()['results'][4], 'local.deployment_worker.loopback_failed', ProviderDiagnosticResult::WARNING, array( $expected_phrase ), forbidden_messages: $transport_canaries );
		}

		$service->loopback_requests = array();
		$service->loopback_response = array( 'response' => array( 'code' => 200 ) );
		$service->loopback_url      = 'https://admin:secretpass@example.test/wp-cron.php';
		self::assert_diagnostic( $service->diagnose()['results'][4], 'local.deployment_worker.loopback_failed', forbidden_messages: array( 'secretpass' ) );
		self::assertSame( array(), $service->loopback_requests );
	}

	public function test_translations_preserve_printable_utf8_and_fall_back_safely_when_rejected(): void {
		$this->override_global(
			'ran_booster_admin_test_translations',
			array(
				'ran-booster' => array(
					'WordPress temporary storage and the credential-file location support secure local writes.' => 'Der temporäre WordPress-Speicher und die WordPress-Zugangsdatendatei unterstützen sichere lokale Schreibvorgänge.',
					'The sequential worker state is available (%s)' => 'Die Bereitstellungswarteschlange ist verfügbar (%s)',
					'No action is required.' => 'Keine Maßnahme erforderlich.',
				),
			)
		);

		$payload = $this->service()->diagnose();
		self::assertFalse( $payload['partial'] );
		self::assertCount( 5, $payload['results'] );
		foreach ( array(
			1 => 'local.filesystem.ready',
			4 => 'local.deployment_worker.ready',
		) as $index => $code ) {
			self::assertSame( array( ProviderDiagnosticResult::PASSED, $code, 'Diagnostic result available.', 'Keine Maßnahme erforderlich.' ), array( $payload['results'][ $index ]->status, $payload['results'][ $index ]->code, $payload['results'][ $index ]->message, $payload['results'][ $index ]->remediation ) );
		}

		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['No action is required.'] = 'Überprüfen Sie die Bereitstellungswarteschlange.';
		$remediation_row = $this->service()->diagnose()['results'][1];
		self::assertSame( array( ProviderDiagnosticResult::PASSED, 'Review Troubleshooting and run diagnostics again.' ), array( $remediation_row->status, $remediation_row->remediation ) );

		$this->override_global(
			'ran_booster_admin_test_translations',
			array(
				'ran-booster' => array(
					'WordPress temporary storage and the credential-file location support secure local writes.' => 'Le stockage temporaire WordPress et l’emplacement des identifiants prennent en charge les écritures locales sécurisées.',
					'The sequential worker state is available (%s)' => 'L’état du processus séquentiel est disponible (%s)',
					'%1$d queued, %2$d running' => '%1$d en attente, %2$d en cours',
					'No action is required.'    => 'Aucune action n’est requise.',
				),
			)
		);
		$utf8_results = $this->service()->diagnose()['results'];
		foreach ( array(
			1 => array( 'local.filesystem.ready', 'Le stockage temporaire WordPress et l’emplacement des identifiants prennent en charge les écritures locales sécurisées.' ),
			4 => array( 'local.deployment_worker.ready', 'L’état du processus séquentiel est disponible (0 en attente, 0 en cours).' ),
		) as $index => list( $code, $message ) ) {
			self::assertSame( array( ProviderDiagnosticResult::PASSED, $code, $message, 'Aucune action n’est requise.' ), array( $utf8_results[ $index ]->status, $utf8_results[ $index ]->code, $utf8_results[ $index ]->message, $utf8_results[ $index ]->remediation ) );
		}
	}

	/**
	 * @param list<string> $messages
	 * @param list<string> $remediations
	 * @param list<string> $forbidden_messages
	 * @param list<string> $forbidden_remediations
	 */
	private static function assert_diagnostic( ProviderDiagnosticResult $result, string $code, ?string $status = null, array $messages = array(), array $remediations = array(), array $forbidden_messages = array(), array $forbidden_remediations = array(), string $context = '' ): void {
		self::assertSame( $code, $result->code, $context );
		if ( null !== $status ) {
			self::assertSame( $status, $result->status, $context );
		}
		foreach ( $messages as $expected ) {
			self::assertStringContainsString( $expected, $result->message, $context );
		}
		foreach ( $remediations as $expected ) {
			self::assertStringContainsString( $expected, $result->remediation, $context );
		}
		TroubleshootingTestFixtures::assert_none_contained( $forbidden_messages, $result->message );
		TroubleshootingTestFixtures::assert_none_contained( $forbidden_remediations, $result->remediation );
	}

	private function service( ?string $secrets_path = null, ?DeploymentAttemptRepository $deployment_attempts = null, ?Database $database = null, ?WebhookStateStore $webhook_state = null ): LocalTroubleshootingServiceFixture {
		return new LocalTroubleshootingServiceFixture( new SecretsFile( $secrets_path ?? $this->secrets_directory . '/secrets.json', array() ), $this->temporary_directory, $this->plugin_directory, $this->theme_directory, $deployment_attempts, $database, $webhook_state );
	}

	private function attempt_repository( AttemptRepositoryDatabase $database ): DeploymentAttemptRepository {
		return new DeploymentAttemptRepository( $database, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( Database::class ) );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private static function attempt_row( int $id, string $correlation_id, array $overrides = array() ): array {
		return array_replace(
			array_fill_keys( array( 'delivery_id', 'delivery_digest', 'resolved_at', 'resolved_by', 'resolved_ref', 'mutation_started_at', 'outcome_code', 'finished_at' ), null ),
			TroubleshootingTestFixtures::assoc( id: $id, correlation_id: $correlation_id, source: 'manual', operation: 'update', package_type: 'plugin', package_slug: 'demo-plugin', package_source: 'branch', package_source_revision: 1, provider: 'gh', provider_repository_id: 'repo-1', requested_ref: 'main', state: 'queued', created_at: '2026-09-03 09:59:30', request_json: '{"repository":"owner/repo","credential_id":null,"private":false,"configured_branch":"main","package_slug":"demo-plugin","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}' ),
			$overrides
		);
	}

	private function installation_service( bool $supported, bool $ready ): LocalTroubleshootingService {
		$database = $this->createMock( Database::class );
		$database->method( 'is_supported' )->willReturn( $supported );
		$database->method( 'is_ready' )->willReturn( $ready );
		$database->expects( self::never() )->method( 'maybe_upgrade' );
		return new LocalTroubleshootingService( new SecretsFile( $this->secrets_directory . '/secrets.json', array() ), database: $database );
	}

	/** @return array{queued: int, running: int, needs_attention: int, earliest_queued_at: string|null, latest_terminal_at: string|null} */
	private static function snapshot( int $queued = 0, int $running = 0, int $needs_attention = 0, ?string $earliest_queued_at = null, ?string $latest_terminal_at = null ): array {
		return array(
			'queued'             => $queued,
			'running'            => $running,
			'needs_attention'    => $needs_attention,
			'earliest_queued_at' => $earliest_queued_at,
			'latest_terminal_at' => $latest_terminal_at,
		);
	}

	/**
	 * @param 'scheduled'|'missing'|'unavailable' $status
	 * @return array{status: 'scheduled'|'missing'|'unavailable', scheduled_at: int|null}
	 */
	private static function worker_inspection( string $status, ?int $scheduled_at = null ): array {
		return array(
			'status'       => $status,
			'scheduled_at' => $scheduled_at,
		);
	}

	private static function define_wp_constant( string $name, mixed $value ): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- Exercise WordPress host constants in an isolated process.
		define( $name, $value );
	}

	private function override_global( string $key, mixed $value ): void {
		if ( ! array_key_exists( $key, $this->saved_globals ) ) {
			$this->saved_globals[ $key ] = array( array_key_exists( $key, $GLOBALS ), $GLOBALS[ $key ] ?? null );
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Replace WordPress host global for an isolated read-only double.
		$GLOBALS[ $key ] = $value;
	}

	private function restore_global( string $key ): void {
		if ( ! array_key_exists( $key, $this->saved_globals ) ) {
			return;
		}
		list( $existed, $previous ) = $this->saved_globals[ $key ];
		unset( $this->saved_globals[ $key ] );
		if ( $existed ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Restore WordPress host global after isolated test.
			$GLOBALS[ $key ] = $previous;
		} else {
			unset( $GLOBALS[ $key ] );
		}
	}

	/**
	 * @param list<ProviderDiagnosticResult> $results
	 * @return list<string>
	 */
	private static function codes( array $results ): array {
		return array_map( static fn ( ProviderDiagnosticResult $result ): string => $result->code, $results );
	}

	/** @return list<string> */
	private function marker_files( ?string $directory = null ): array {
		$files = array();
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory ?? $this->directory, FilesystemIterator::SKIP_DOTS ) ) as $item ) {
			if ( str_starts_with( $item->getFilename(), '.ran-booster-diagnostic-' ) ) {
				$files[] = $item->getPathname();
			}
		}
		return $files;
	}

	/** @return list<string> */
	private static function marker_contents( string $directory ): array {
		$markers = glob( $directory . '/.ran-booster-diagnostic-*' );
		return array_map( TroubleshootingTestFixtures::read_file( ... ), false === $markers ? array() : $markers );
	}
}
