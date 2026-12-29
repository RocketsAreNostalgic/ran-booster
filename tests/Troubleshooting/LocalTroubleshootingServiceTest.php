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
use PHPUnit\Framework\Attributes\{After, Before, CoversClass, DataProvider, PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\RepositoryProvider\{ProviderDiagnosticResult, WebhookRejected};
use RAN\Secrets\{PosixLockedFile, SecretsFile};
use RAN\Storage\{Database, DatabaseLifecycleFailure};
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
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

	private string $directory;
	private string $temporary_directory;
	private string $secrets_directory;
	private string $plugin_directory;
	private string $theme_directory;
	/** @var array<string, array{0: bool, 1: mixed}> */
	private array $saved_globals = array();

	#[Before]
	protected function prepare_fixture(): void {
		$temporary_root = realpath( sys_get_temp_dir() );
		self::assertIsString( $temporary_root );
		$this->directory           = $temporary_root . '/ran-booster-local-diagnostics-' . bin2hex( random_bytes( 8 ) );
		$this->temporary_directory = $this->directory . '/temporary';
		$this->secrets_directory   = $this->directory . '/credentials';
		$this->plugin_directory    = $this->directory . '/plugins';
		$this->theme_directory     = $this->directory . '/themes';
		foreach ( array( $this->temporary_directory, $this->secrets_directory, $this->plugin_directory, $this->theme_directory ) as $directory ) {
			$this->make_directory( $directory );
		}
	}

	#[After]
	protected function clean_fixture(): void {
		foreach ( array_keys( $this->saved_globals ) as $key ) {
			$this->restore_global( $key );
		}
		if ( ! is_dir( $this->directory ) ) {
			return;
		}
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->directory, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $item ) {
			if ( $item->isLink() || $item->isFile() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
				unlink( $item->getPathname() );
			} else {
				$this->remove_directory( $item->getPathname() );
			}
		}
		$this->remove_directory( $this->directory );
	}

	public function test_returns_exactly_five_ordered_results_with_real_operational_state(): void {
		$service = $this->service();
		$payload = $service->diagnose();

		self::assertFalse( $payload['partial'] );
		self::assertCount( 5, $payload['results'] );
		self::assertSame( array( 'local.runtime.ready', 'local.filesystem.ready', 'local.destinations.ready', 'local.deployment_attempts.ready', 'local.deployment_worker.ready' ), $this->codes( $payload['results'] ) );
		self::assertSame( array_fill( 0, 5, ProviderDiagnosticResult::PASSED ), array_map( static fn( ProviderDiagnosticResult $result ): string => $result->status, $payload['results'] ) );
		self::assertSame( array(), $this->marker_files() );
		self::assertSame( array( 1, 1 ), array( $service->deployment_snapshot_reads, $service->worker_inspection_reads ) );
	}

	public function test_operational_rows_do_not_introduce_options_schedulers_or_logging(): void {
		$source = $this->read_fixture_file( dirname( __DIR__, 2 ) . '/RAN/Troubleshooting/LocalTroubleshootingService.php' );

		foreach ( array( 'get_option(', 'update_option(', 'add_option(', 'set_transient(', 'delete_transient(', 'wp_schedule_', 'as_schedule_', 'Logger' ) as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $source );
		}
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

		$service->deployment_snapshot = $this->snapshot( 2, 0, 1, '2026-07-19 00:00:00', '2026-07-19 00:01:00' );
		$service->worker_inspection   = $this->worker_inspection( 'missing' );
		$rows                         = $service->diagnose()['results'];
		self::assert_diagnostic( $rows[3], 'local.deployment_attempts.attention_required', ProviderDiagnosticResult::WARNING );
		self::assert_diagnostic( $rows[4], 'local.deployment_worker.wakeup_missing', ProviderDiagnosticResult::WARNING );

		$service->deployment_snapshot     = $this->snapshot();
		$service->retention_configuration = array(
			'valid'        => false,
			'maximum_rows' => 200,
			'source'       => 'configured',
		);
		self::assert_diagnostic( $service->diagnose()['results'][3], 'local.deployment_attempts.retention_configuration_invalid', ProviderDiagnosticResult::WARNING, array( 'default for that setting' ), array( '200 through 100000' ) );

		$service->worker_inspection = $this->worker_inspection( 'unavailable' );
		self::assert_diagnostic( $service->diagnose()['results'][4], 'local.deployment_worker.unavailable', ProviderDiagnosticResult::FAILED );

		$service->deployment_snapshot = $this->snapshot( 2, 1, 0, '2026-07-19 00:00:00' );
		$service->worker_inspection   = $this->worker_inspection( 'missing' );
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

	/** @return array<string, array{0: string, 1: list<string>, 2: ?string}> */
	public static function blocked_prologue_cases(): array {
		return array(
			'multisite'            => array( 'multisite', array( 'local.runtime.multisite_unsupported' ), null ),
			'unsupported database' => array( 'unsupported database', array( 'local.runtime.ready', 'local.database.unsupported' ), null ),
			'unready schema'       => array( 'unready schema', array( 'local.runtime.ready', 'local.database.schema_unavailable' ), DatabaseLifecycleFailure::REQUIREMENT ),
		);
	}

	/** @param list<string> $expected_codes */
	#[DataProvider( 'blocked_prologue_cases' )]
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
			self::assertSame( $expected_codes, $this->codes( $payload['results'] ), $context );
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
		self::assertSame( array( 'local.runtime.ready', 'local.filesystem.ready', 'local.destinations.ready' ), $this->codes( $payload['results'] ) );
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
		self::assertSame( 'local.runtime.unsupported', $result->code );
		self::assertSame( 'Upgrade to WordPress 7.0 or newer and PHP 8.3 or newer, then run diagnostics again.', $result->remediation );
	}

	/** @return array<string, array{0: string, 1: ?bool, 2: list<string>, 3: list<string>, 4: list<string>}> */
	public static function direct_filesystem_cases(): array {
		return array(
			'non-direct ftpext method'    => array( 'ftpext', null, array( 'WordPress resolved ftpext instead of direct' ), array(), array() ),
			'plugin ownership mismatch'   => array( 'ftpext', true, array( 'detected ftpext; the PHP process user does not own WP_PLUGIN_DIR' ), array( 'Align WordPress file and WP_PLUGIN_DIR ownership with the PHP process user' ), array() ),
			'no-posix fallback'           => array( 'ftpsockets', null, array( 'WordPress resolved ftpsockets instead of direct' ), array(), array( 'does not own WP_PLUGIN_DIR' ) ),
			'unsafe secret method canary' => array( 'ghp_secret_method_canary', null, array(), array(), array( 'ghp_secret_method_canary' ) ),
		);
	}

	public function test_disabled_file_modifications_diagnostic(): void {
		$disabled                             = $this->service();
		$disabled->file_modifications_allowed = false;
		self::assertSame( 'local.filesystem.modifications_disabled', $disabled->diagnose()['results'][1]->code );
		self::assertSame( 2, $disabled->marker_opens, 'Only the plugin and theme destination probes should run.' );
	}

	/**
	 * @param list<string> $messages
	 * @param list<string> $remediations
	 * @param list<string> $forbidden
	 */
	#[DataProvider( 'direct_filesystem_cases' )]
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

		// 1. file_mod_allowed filter attribution (before DISALLOW_FILE_MODS is defined): attribute only when every callback maps cleanly.
		$mu_dir      = $this->directory . '/secret-host-root/mu-plugins';
		$plugin_dir  = $this->directory . '/secret-host-root/plugins';
		$mu_file     = $mu_dir . '/host-lockdown.php';
		$plugin_file = $plugin_dir . '/audit-logger/includes/policy.php';
		$this->make_directory( $mu_dir );
		$this->make_directory( $plugin_dir . '/audit-logger/includes' );
		$this->write_fixture_file( $mu_file, "<?php\nreturn static fn (): bool => false;\n" );
		$this->write_fixture_file( $plugin_file, "<?php\nreturn new class() { public function pass_through( bool \$allowed ): bool { return \$allowed; } };\n" );

		self::define_wp_constant( 'WPMU_PLUGIN_DIR', $mu_dir );
		self::define_wp_constant( 'WP_PLUGIN_DIR', $plugin_dir );

		$mu_closure                          = require $mu_file;
		$audit_logger                        = require $plugin_file;
		$service                             = $this->service();
		$service->file_modifications_allowed = false;
		$set_callbacks                       = fn ( array $callbacks ) => $this->override_global( 'wp_filter', array( 'file_mod_allowed' => (object) array( 'callbacks' => array( 10 => $callbacks ) ) ) );

		// Single attributable mu-plugin callback uses honest "registered by" phrasing and never leaks server paths.
		$set_callbacks( array( 'mu' => array( 'function' => $mu_closure ) ) );
		self::assert_diagnostic( $service->diagnose()['results'][1], 'local.filesystem.modifications_disabled', messages: array( 'file_mod_allowed filter (registered by must-use plugin host-lockdown.php)' ), forbidden_messages: array( 'secret-host-root', $this->directory ) );

		// Co-registered unattributable callback (e.g. outside plugin roots or internal function) must NEVER blame audit-logger.
		$set_callbacks(
			array(
				'core_false' => array( 'function' => static fn (): bool => false ),
				'innocent'   => array( 'function' => array( $audit_logger, 'pass_through' ) ),
			)
		);
		$mixed_result = $service->diagnose()['results'][1];
		self::assertSame( 'local.filesystem.modifications_disabled', $mixed_result->code );
		self::assertSame( 'WordPress file modifications are disabled by a file_mod_allowed filter.', $mixed_result->message );
		self::assertStringNotContainsString( 'audit-logger', $mixed_result->message );
		$this->restore_global( 'wp_filter' );

		// 2. DISALLOW_FILE_MODS constant reports wp-config.php cause.
		self::define_wp_constant( 'DISALLOW_FILE_MODS', true );
		self::assert_diagnostic( $service->diagnose()['results'][1], 'local.filesystem.modifications_disabled', messages: array( 'DISALLOW_FILE_MODS constant in wp-config.php' ), remediations: array( 'wp-config.php' ) );

		// 3. Matching FS_METHOD constant is reported without conflating filter overrides.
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

		$real_parent = $this->directory . '/real-parent';
		$link_parent = $this->directory . '/linked-parent';
		$this->make_directory( $real_parent . '/nested' );
		symlink( $real_parent, $link_parent );

		$path_cases = array(
			array( $link_parent . '/nested', $real_parent . '/nested/', $link_parent, $real_parent ),
			array( $this->temporary_directory . '/../temporary', $this->temporary_directory . '/', '..', $this->temporary_directory ),
		);
		foreach ( $path_cases as list( $configured_dir, $expected_prefix, $forbidden_segment, $marker_root ) ) {
			$service                      = $this->service();
			$service->temporary_directory = $configured_dir;
			self::assertSame( 'local.filesystem.ready', $service->diagnose()['results'][1]->code );
			self::assertNotSame( array(), $service->opened_paths );
			self::assertStringStartsWith( $expected_prefix, $service->opened_paths[0] );
			self::assertStringNotContainsString( $forbidden_segment, $service->opened_paths[0] );
			self::assertSame( array(), $this->marker_files( $marker_root ) );
		}
	}

	/** @return array<string, array{0: string, 1: string, 2: ?string}> */
	public static function probe_fault_cases(): array {
		return array(
			'replace_directory_on_open' => array( 'replace_directory_on_open', 'empty', null ),
			'fail_permission'           => array( 'fail_permission', 'empty', null ),
			'fail_promotion'            => array( 'fail_promotion', 'empty', null ),
			'fail_cleanup'              => array( 'fail_cleanup', 'non_empty', null ),
			'race_on_promotion'         => array( 'race_on_promotion', 'canary', 'attacker replacement canary' ),
			'race_destination'          => array( 'race_destination', 'canary', 'destination race canary' ),
		);
	}

	#[DataProvider( 'probe_fault_cases' )]
	public function test_filesystem_probe_faults_and_toctou_races_fail_safely( string $fault, string $expected_marker_state, ?string $expected_canary ): void {
		$fault_dir = $this->temporary_directory . '/' . $fault;
		$this->make_directory( $fault_dir );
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
			self::assertContains( $expected_canary, $this->marker_contents( $fault_dir ) );
		}
	}

	public function test_filesystem_symlink_guards_raced_markers_permission_substitution_and_destination_failure(): void {
		// Reject symbolic link at the credential sidecar path without touching the target.
		$target          = $this->directory . '/credential-target';
		$link            = $this->secrets_directory . '/symlink-secrets.json';
		$symlink_service = $this->service( $link );
		$this->write_fixture_file( $target, 'credential target canary' );
		symlink( $target, $link );
		self::assertSame( 'local.filesystem.unavailable', $symlink_service->diagnose()['results'][1]->code );
		self::assertSame( 2, $symlink_service->marker_opens );
		self::assertSame( 'credential target canary', $this->read_fixture_file( $target ) );

		// Exclusive creation rejects a raced marker name without removing it.
		$raced_dir = $this->temporary_directory . '/raced-marker';
		$this->make_directory( $raced_dir );
		$raced                      = $this->service();
		$raced->temporary_directory = $raced_dir;
		$marker                     = $raced_dir . '/.ran-booster-diagnostic-' . $raced->next_suffix() . '.pending';
		$this->write_fixture_file( $marker, 'race canary' );
		self::assertSame( 'local.filesystem.unavailable', $raced->diagnose()['results'][1]->code );
		self::assertSame( 2, $raced->marker_opens );
		self::assertSame( 'race canary', $this->read_fixture_file( $marker ) );

		// Permission path substitution never changes the symlink target's POSIX mode or contents.
		$perm_dir    = $this->temporary_directory . '/permission-substitution';
		$perm_target = $this->directory . '/permission-target';
		$this->make_directory( $perm_dir );
		$this->write_fixture_file( $perm_target, 'permission target canary' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		chmod( $perm_target, 0644 );
		$perm_service                               = $this->service();
		$perm_service->temporary_directory          = $perm_dir;
		$perm_service->plugin_directory             = $perm_dir;
		$perm_service->substitute_before_permission = $perm_target;
		self::assertSame( 'local.filesystem.unavailable', $perm_service->diagnose()['results'][1]->code );
		self::assertContains( $perm_dir, array_map( 'dirname', $perm_service->opened_paths ) );
		clearstatcache( true, $perm_target );
		self::assertSame( 0644, fileperms( $perm_target ) & 0777 );
		self::assertSame( 'permission target canary', $this->read_fixture_file( $perm_target ) );

		// Destination root failure is isolated to the third row after filesystem readiness succeeds.
		$this->remove_directory( $this->plugin_directory );
		$rows = $this->service()->diagnose()['results'];
		self::assertSame( array( 'local.filesystem.ready', 'local.destinations.unavailable' ), array( $rows[1]->code, $rows[2]->code ) );
	}

	public function test_result_payload_never_contains_secret_or_path_canaries(): void {
		$secret_canary = 'ghp_secret_diagnostic_canary';
		$path_canary   = 'absolute-path-diagnostic-canary';
		$directory     = $this->directory . '/' . $path_canary . '/' . $secret_canary;
		$this->make_directory( $directory );

		$service                      = $this->service();
		$service->temporary_directory = $directory;
		$service->fail_promotion      = $directory;

		$encoded = wp_json_encode( array_map( static fn( ProviderDiagnosticResult $result ): array => $result->to_array(), $service->diagnose()['results'] ), JSON_THROW_ON_ERROR );
		self::assertIsString( $encoded );
		foreach ( array( $secret_canary, $path_canary, $this->directory, 'Authorization:' ) as $canary ) {
			self::assertStringNotContainsString( $canary, $encoded );
		}
	}

	/** @return array<string, array{0: bool, 1: bool, 2: ?string, 3: string, 4: string, 5: bool, 6: ?string}> */
	public static function database_installation_status_cases(): array {
		return array(
			'unsupported database' => array( false, false, '15.0', 'unsupported', '15.0', true, 'MySQL 8.0' ),
			'schema unavailable'   => array( true, false, null, 'schema_unavailable', 'Unavailable', true, null ),
			'ready database'       => array( true, true, Database::$booster_db_version, 'ready', Database::$booster_db_version, false, null ),
		);
	}

	#[DataProvider( 'database_installation_status_cases' )]
	public function test_database_installation_status_reports_without_running_upgrades( bool $supported, bool $is_ready, ?string $recorded_schema, string $state, string $schema_version, bool $expect_steps, ?string $first_step ): void {
		$db_status = $this->installation_service( $supported, $is_ready )->database_installation_status( $recorded_schema );
		self::assertIsArray( $db_status );
		self::assertArrayHasKey( 'steps', $db_status );
		self::assertIsArray( $db_status['steps'] );
		self::assertSame( array( $state, $schema_version, $expect_steps ), array( $db_status['state'], $db_status['schema_version'], array() !== $db_status['steps'] ) );
		if ( null !== $first_step ) {
			self::assertStringContainsString( $first_step, $db_status['steps'][0] );
		}
	}

	public function test_package_inventory_status_reports_without_running_upgrades(): void {
		$inv_status = $this->installation_service( false, false )->package_inventory_status();
		self::assertIsArray( $inv_status );
		self::assertSame( 'unavailable', $inv_status['state'] );
		self::assertNotEmpty( $inv_status['steps'] );

		$ready       = $this->installation_service( true, true );
		$plugin_rows = array();
		$make_row    = static fn ( string $package, string $provider = 'gh' ): object => (object) array(
			'package'           => $package,
			'repository'        => 'owner/repo',
			'branch'            => 'main',
			'package_type'      => 1,
			'provider'          => $provider,
			'deployment_policy' => 'manual',
			'source'            => 'branch',
			'private'           => 0,
		);
		$this->override_global(
			'wpdb',
			$this->wpdb_stub(
				static fn ( string $query, mixed ...$args ): string => '' === $query ? '' : (string) ( $args[1] ?? '' ),
				static function ( string $query ) use ( &$plugin_rows ): array {
					return '1' === $query ? $plugin_rows : array();
				}
			)
		);

		$inventory_cases = array(
			array( array( $make_row( 'broken/broken.php', 'INVALID_PROVIDER' ) ), 'incomplete', false, null, '1 saved package record has invalid settings', true ),
			array( array_map( static fn ( int $index ): object => $make_row( "pkg-{$index}/pkg-{$index}.php" ), range( 1, 101 ) ), 'incomplete', true, null, 'more than 100 package records', true ),
			array( array( $make_row( 'healthy/healthy.php' ) ), 'ready', true, 1, null, false ),
		);
		foreach ( $inventory_cases as list( $rows, $state, $check_counts, $plugins, $message, $expect_steps ) ) {
			$plugin_rows = $rows;
			$status      = $ready->package_inventory_status();
			self::assertIsArray( $status );
			self::assertArrayHasKey( 'steps', $status );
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
		$handle_matches = new ReflectionMethod( LocalTroubleshootingService::class, 'handle_matches_path' );
		$marker         = $this->temporary_directory . '/zero-inode-marker';

		self::assertFalse( $handle_matches->invoke( $zero_inode_service, $zero_stat, $marker ) );
		self::assertSame( array( $marker ), $zero_inode_service->inspected_paths );
	}

	public function test_diagnose_surfaces_retained_webhook_intake_rejections_safely_for_every_closed_reason(): void {
		$exists  = false;
		$value   = array();
		$store   = new WebhookStateStore(
			static function ( string $option, mixed $expected, mixed $replacement, bool $was_present ) use ( &$exists, &$value ): bool {
				unset( $option, $expected, $was_present );
				$exists = true;
				$value  = $replacement;
				return true;
			},
			static function () use ( &$exists, &$value ): array {
				return compact( 'exists', 'value' );
			}
		);
		$service = $this->service( webhook_state: $store );

		// Baseline 5-row local diagnostics remain unchanged regardless of retained rejections.
		self::assertCount( 5, $service->diagnose()['results'] );
		self::assertNull( $service->webhook_intake_rejection_result() );

		// Every closed WebhookRejected::REASONS code produces a FailureText-safe WARNING diagnostic row.
		$base_epoch = 1788429600;
		foreach ( WebhookRejected::REASONS as $index => $reason ) {
			$timestamp = gmdate( 'Y-m-d\TH:i:s', $base_epoch + ( $index * WebhookStateStore::REJECTION_THROTTLE_SECONDS ) ) . '.123456Z';
			self::assertSame( WebhookStateStore::WRITE_APPLIED, $store->record_rejected( 'gh', $reason, $timestamp ), $reason );
			self::assertCount( 5, $service->diagnose()['results'], $reason );
			$row = $service->webhook_intake_rejection_result( 'gh' );
			self::assertInstanceOf( ProviderDiagnosticResult::class, $row, $reason );
			self::assert_diagnostic( $row, 'local.webhook_intake.rejected', ProviderDiagnosticResult::WARNING, array( $reason, WebhookStateStore::utc_seconds( $timestamp ) ), context: $reason );
		}

		// Signature missing, oversized payload, and mismatch guidance are clearly distinguished, and provider scoping isolates unrelated providers.
		$exists         = false;
		$value          = array();
		$guidance_cases = array(
			array( 'signature_missing', '2026-09-03T10:00:00Z', 'missing webhook signature header', array( 'stripping the signature header' ), array(), true ),
			array( 'request_too_large', '2026-09-03T10:02:00Z', '512 KiB', array( '512 KiB', 'Reinstall', 'Git provider webhook history' ), array( 'Reduce webhook payload size' ), false ),
			array( 'signature_mismatch', '2026-09-03T10:05:00Z', 'did not match any saved signing secret', array(), array(), false ),
		);
		foreach ( $guidance_cases as list( $reason, $timestamp, $expected_message, $expected_remediation, $forbidden_remediation, $check_unrelated_provider ) ) {
			$store->record_rejected( 'gh', $reason, $timestamp );
			if ( $check_unrelated_provider ) {
				self::assertNull( $service->webhook_intake_rejection_result( 'bb' ) );
			}
			$row = $service->webhook_intake_rejection_result( 'gh' );
			self::assertInstanceOf( ProviderDiagnosticResult::class, $row );
			self::assert_diagnostic( $row, 'local.webhook_intake.rejected', messages: array( $expected_message ), remediations: $expected_remediation, forbidden_remediations: $forbidden_remediation );
		}

		// Multiple providers are ordered newest-first and bounded safely when > 3 providers are present.
		$store->record_rejected( 'bb', 'signature_malformed', '2026-09-03T10:10:00Z' );
		$store->record_rejected( 'gl', 'profiles_missing', '2026-09-03T10:02:00Z' );
		$store->record_rejected( 'gt', 'scope_mismatch', '2026-09-03T10:01:00Z' );
		$multi_row = $service->webhook_intake_rejection_result();
		self::assertInstanceOf( ProviderDiagnosticResult::class, $multi_row );
		self::assertLessThanOrEqual( 512, strlen( $multi_row->message ) );
		self::assert_diagnostic( $multi_row, 'local.webhook_intake.rejected', ProviderDiagnosticResult::WARNING, array( 'bb signature_malformed at 2026-09-03T10:10:00Z', 'gh signature_mismatch at 2026-09-03T10:05:00Z', 'and 1 more provider.' ) );

		// Read-time suppression ignores any rejection older than or equal to the provider's newest last_verified_at.
		$exists = false;
		$value  = array();
		$store->record_verified( 'gh', '4001', '2026-09-03T10:05:00Z', 'owner_hook' );
		$store->record_rejected( 'gh', 'signature_mismatch', '2026-09-03T10:05:00Z' );
		self::assertArrayHasKey( '@rejected:gh', $value );
		self::assertNull( $service->webhook_intake_rejection_result( 'gh' ) );
		self::assertNull( $service->webhook_intake_rejection_result() );
	}

	public function test_deployment_worker_reports_overdue_wakeup_cron_lock_disabled_cron_and_backlog(): void {
		$now = 1788429600;

		// 1. Overdue ran_booster_run_deployment event age + active queue depth + last worker activity.
		$service                          = $this->service();
		$service->deployment_snapshot     = $this->snapshot( queued: 3 );
		$service->worker_inspection       = $this->worker_inspection( 'scheduled', $now - 750 );
		$service->last_worker_activity_at = $now - 900;
		$service->cron_array              = array(
			$now - 750 => array( 'ran_booster_run_deployment' => array( 'abc' => array( 'schedule' => false ) ) ),
			'version'  => 2,
		);
		self::assert_diagnostic( $service->diagnose()['results'][4], 'local.deployment_worker.wakeup_overdue', ProviderDiagnosticResult::WARNING, array( '3 queued, 0 running', '2026-09-03T09:45:00Z', 'ran_booster_run_deployment overdue by 12m 30s' ) );

		// 2. Legitimate <5m doing_cron lock does not false-alarm; stuck >=5m doing_cron lock takes precedence.
		$service->doing_cron_lock = sprintf( '%.22F', (float) ( $now - 180 ) );
		self::assertSame( 'local.deployment_worker.wakeup_overdue', $service->diagnose()['results'][4]->code );
		$service->doing_cron_lock = sprintf( '%.22F', (float) ( $now - 600 ) );
		self::assert_diagnostic( $service->diagnose()['results'][4], 'local.deployment_worker.cron_lock_stuck', ProviderDiagnosticResult::WARNING, array( 'doing_cron lock held for 10m', 'ran_booster_run_deployment overdue by 12m 30s' ) );

		// 3. DISABLE_WP_CRON enabled with queued work and no recent worker tick skips HTTP loopback probe.
		$disabled                      = $this->service();
		$disabled->disable_wp_cron     = true;
		$disabled->deployment_snapshot = $this->snapshot( queued: 2 );
		$disabled->worker_inspection   = $this->worker_inspection( 'scheduled', $now - 30 );
		self::assert_diagnostic( $disabled->diagnose()['results'][4], 'local.deployment_worker.cron_disabled', ProviderDiagnosticResult::WARNING, array( '2 queued, 0 running; no recent worker activity recorded', 'DISABLE_WP_CRON is enabled with no recent worker tick' ) );
		self::assertSame( 0, $disabled->loopback_probe_calls );

		// 4. Overdue non-Booster WP-Cron task count excludes ran_booster_* and future hooks, and flags both wp_maybe_auto_update and wp_version_check.
		$backlog             = $this->service();
		$backlog->cron_array = array(
			$now - 360 => array(
				'wp_maybe_auto_update'  => array( 'h1' => array( 'schedule' => 'twicedaily' ) ),
				'wp_scheduled_delete'   => array( 'h2' => array( 'schedule' => 'daily' ) ),
				'ran_booster_housekeep' => array( 'h3' => array( 'schedule' => 'hourly' ) ),
			),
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
			8 => $this->attempt_row(
				8,
				str_repeat( 'b', 32 ),
				array(
					'state'               => 'succeeded',
					'resolved_ref'        => str_repeat( 'c', 40 ),
					'mutation_started_at' => '2026-09-03 09:54:00',
					'outcome_code'        => 'deployed',
					'created_at'          => '2026-09-03 09:53:50',
					'finished_at'         => '2026-09-03 09:55:15',
				)
			),
		);
		for ( $i = 1; $i <= 30; ++$i ) {
			$rows[ 8 + $i ] = $this->attempt_row( 8 + $i, str_pad( dechex( 8 + $i ), 32, 'a', STR_PAD_LEFT ) );
		}
		$attempt_db->rows                         = $rows;
		$real_attempts                            = $this->service( deployment_attempts: $this->attempt_repository( $attempt_db ) );
		$real_attempts->use_deployment_dependency = true;
		$real_attempts->disable_wp_cron           = true;
		$real_attempts->worker_inspection         = $this->worker_inspection( 'scheduled', $now - 10 );

		// >25 queued backlog does not hide a recent worker finish (both repository pagination and direct $wpdb aggregate).
		self::assert_diagnostic( $real_attempts->diagnose()['results'][4], 'local.deployment_worker.ready', messages: array( '30 queued, 0 running; last worker activity 2026-09-03T09:55:15Z' ), forbidden_messages: array( '09:59:30' ) );

		$last_query = '';
		$this->override_global(
			'wpdb',
			$this->wpdb_stub(
				static fn ( string $query, mixed ...$args ): string => str_replace( '%i', (string) ( $args[0] ?? '' ), $query ),
				static function ( string $query ) use ( &$last_query ): array {
					$last_query = $query;
					return array(
						(object) array(
							'max_finished_at'         => '2026-09-03 09:58:00',
							'max_mutation_started_at' => '2026-09-03 09:57:00',
							'max_running_created_at'  => null,
						),
					);
				}
			)
		);
		self::assert_diagnostic( $real_attempts->diagnose()['results'][4], 'local.deployment_worker.ready', messages: array( 'last worker activity 2026-09-03T09:58:00Z' ) );
		self::assertStringContainsString( 'wp_ran_booster_deployment_attempts', $last_query );
		$this->restore_global( 'wpdb' );

		// Recorded last worker wake-up timestamp satisfies recent-tick visibility even with empty attempts history.
		$wakeup_only                            = $this->service( deployment_attempts: $this->attempt_repository( new AttemptRepositoryDatabase() ) );
		$wakeup_only->use_deployment_dependency = true;
		$wakeup_only->disable_wp_cron           = true;
		$wakeup_only->last_worker_wakeup_at     = $now - 120;
		$wakeup_only->worker_inspection         = $this->worker_inspection( 'scheduled', $now - 30 );
		self::assert_diagnostic( $wakeup_only->diagnose()['results'][4], 'local.deployment_worker.ready', messages: array( 'last worker activity 2026-09-03T09:58:00Z' ) );
		self::assertSame( 0, $wakeup_only->loopback_probe_calls );

		// Passive wp_cron_status() exposes the last_worker_wakeup_at key without triggering loopback HTTP.
		self::assertArrayHasKey( 'last_worker_wakeup_at', LocalTroubleshootingService::wp_cron_status() );
	}

	public function test_loopback_probe_runs_only_on_explicit_diagnose_and_never_leaks_secrets_or_bodies(): void {
		$service                     = $this->service();
		$service->use_loopback_probe = true;
		$service->loopback_url       = 'https://example.test/wp-cron.php?doing_wp_cron=ran_booster_probe';
		$service->loopback_response  = array(
			'response' => array( 'code' => 200 ),
			'body'     => 'secret_body_canary ghp_secret_body_canary',
		);

		// Passive paths must never trigger loopback HTTP calls.
		$service->diagnose_for_support_report();
		LocalTroubleshootingService::wp_cron_status();
		self::assertSame( 0, $service->loopback_probe_calls );
		self::assertSame( array(), $service->loopback_requests );

		// Explicit diagnose() runs one bounded, credential-free, non-redirecting loopback request.
		self::assert_diagnostic( $service->diagnose()['results'][4], 'local.deployment_worker.ready', ProviderDiagnosticResult::PASSED, array( 'wp-cron.php loopback HTTP 200' ) );
		self::assertSame( 1, $service->loopback_probe_calls );
		self::assertSame(
			array(
				array(
					'url'  => 'https://example.test/wp-cron.php?doing_wp_cron=ran_booster_probe',
					'args' => array(
						'timeout'     => 3,
						'blocking'    => true,
						'redirection' => 0,
						'sslverify'   => false,
						'cookies'     => array(),
						'headers'     => array(),
					),
				),
			),
			$service->loopback_requests
		);

		// HTTP 401/403/500 report only the exact status code and never echo response bodies or auth headers.
		$http_canaries = array( 'secret_realm', 'secret_cookie', '/var/www', 'ghp_hostile_body_canary', '<html>' );
		foreach ( array( 401, 403, 500 ) as $status_code ) {
			$service->loopback_response = array(
				'response' => array( 'code' => $status_code ),
				'headers'  => array(
					'www-authenticate' => 'Basic realm="secret_realm"',
					'set-cookie'       => 'wordpress_logged_in_abc=secret_cookie',
				),
				'body'     => '<html>/var/www/private/wp-config.php Authorization: Bearer ghp_hostile_body_canary</html>',
			);
			self::assert_diagnostic( $service->diagnose()['results'][4], 'local.deployment_worker.loopback_failed', ProviderDiagnosticResult::WARNING, array( 'wp-cron.php loopback returned HTTP ' . $status_code ), forbidden_messages: $http_canaries, forbidden_remediations: $http_canaries );
		}

		// Transport errors map strictly to closed ASCII categories without leaking raw error strings.
		$transport_canaries = array( '/var/www', 'ghp_tls_canary', 'internal.secret.local', '127.0.0.1', 'cURL' );
		$transport_cases    = array(
			'cURL error 28: Operation timed out after 3001ms on /var/www/site'        => 'wp-cron.php loopback timed out',
			'cURL error 60: SSL certificate problem for internal.host ghp_tls_canary' => 'wp-cron.php loopback failed with a TLS transport error',
			'cURL error 6: Could not resolve host: internal.secret.local'             => 'wp-cron.php loopback failed with a DNS transport error',
			'cURL error 7: Failed to connect to 127.0.0.1 port 443'                   => 'wp-cron.php loopback failed with a connection error',
		);
		foreach ( $transport_cases as $raw_error => $expected_phrase ) {
			$service->loopback_response = new WP_Error( 'http_request_failed', $raw_error );
			self::assert_diagnostic( $service->diagnose()['results'][4], 'local.deployment_worker.loopback_failed', ProviderDiagnosticResult::WARNING, array( $expected_phrase ), forbidden_messages: $transport_canaries );
		}

		// Credential-bearing URLs are refused before dispatching any HTTP call.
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

		// Rejected remediation translation falls back to the safe remediation constant without failing the check.
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['No action is required.'] = 'Überprüfen Sie die Bereitstellungswarteschlange.';
		$remediation_row = $this->service()->diagnose()['results'][1];
		self::assertSame( array( ProviderDiagnosticResult::PASSED, 'Review Troubleshooting and run diagnostics again.' ), array( $remediation_row->status, $remediation_row->remediation ) );

		// Printable UTF-8 translations with accents pass through unchanged.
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
		foreach ( $forbidden_messages as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $result->message, $context );
		}
		foreach ( $forbidden_remediations as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $result->remediation, $context );
		}
	}

	private function service( ?string $secrets_path = null, ?DeploymentAttemptRepository $deployment_attempts = null, ?Database $database = null, ?WebhookStateStore $webhook_state = null ): LocalTroubleshootingServiceFixture {
		return new LocalTroubleshootingServiceFixture( new SecretsFile( $secrets_path ?? $this->secrets_directory . '/secrets.json', array() ), $this->temporary_directory, $this->plugin_directory, $this->theme_directory, $deployment_attempts, null, $database, $webhook_state );
	}

	private function attempt_repository( AttemptRepositoryDatabase $database ): DeploymentAttemptRepository {
		return new DeploymentAttemptRepository( $database, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( Database::class ) );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function attempt_row( int $id, string $correlation_id, array $overrides = array() ): array {
		return array_replace(
			array_fill_keys( array( 'delivery_id', 'delivery_digest', 'resolved_at', 'resolved_by', 'resolved_ref', 'mutation_started_at', 'outcome_code', 'finished_at' ), null ),
			array(
				'id'                      => $id,
				'correlation_id'          => $correlation_id,
				'source'                  => 'manual',
				'operation'               => 'update',
				'package_type'            => 'plugin',
				'package_slug'            => 'demo-plugin',
				'package_source'          => 'branch',
				'package_source_revision' => 1,
				'provider'                => 'gh',
				'provider_repository_id'  => 'repo-1',
				'requested_ref'           => 'main',
				'state'                   => 'queued',
				'created_at'              => '2026-09-03 09:59:30',
				'request_json'            => '{"repository":"owner/repo","credential_id":null,"private":false,"configured_branch":"main","package_slug":"demo-plugin","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
			),
			$overrides
		);
	}

	/**
	 * @param callable(string, mixed...): string $prepare
	 * @param callable(string): list<object>     $get_results
	 */
	private function wpdb_stub( callable $prepare, callable $get_results ): wpdb {
		$stub             = $this->createStub( wpdb::class );
		$stub->prefix     = 'wp_';
		$stub->last_error = '';
		$stub->method( 'prepare' )->willReturnCallback( $prepare );
		$stub->method( 'get_results' )->willReturnCallback( $get_results );

		return $stub;
	}

	private function installation_service( bool $supported, bool $ready ): LocalTroubleshootingService {
		$database = $this->createMock( Database::class );
		$database->method( 'is_supported' )->willReturn( $supported );
		$database->method( 'is_ready' )->willReturn( $ready );
		$database->expects( self::never() )->method( 'maybe_upgrade' );

		return new LocalTroubleshootingService( new SecretsFile( $this->secrets_directory . '/secrets.json', array() ), database: $database );
	}

	/** @return array{queued: int, running: int, needs_attention: int, earliest_queued_at: string|null, latest_terminal_at: string|null} */
	private function snapshot( int $queued = 0, int $running = 0, int $needs_attention = 0, ?string $earliest_queued_at = null, ?string $latest_terminal_at = null ): array {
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
	private function worker_inspection( string $status, ?int $scheduled_at = null ): array {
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
		$this->assign_global( $key, $value );
	}

	private function restore_global( string $key ): void {
		if ( ! array_key_exists( $key, $this->saved_globals ) ) {
			return;
		}
		list( $existed, $previous ) = $this->saved_globals[ $key ];
		unset( $this->saved_globals[ $key ] );
		if ( $existed ) {
			$this->assign_global( $key, $previous );
		} else {
			unset( $GLOBALS[ $key ] );
		}
	}

	private function assign_global( string $key, mixed $value ): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Replace or restore WordPress host globals for an isolated read-only double.
		$GLOBALS[ $key ] = $value;
	}

	private function make_directory( string $directory ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		mkdir( $directory, 0700, true );
	}

	private function remove_directory( string $directory ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $directory );
	}

	private function write_fixture_file( string $path, string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		file_put_contents( $path, $contents );
	}

	private function read_fixture_file( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		$contents = file_get_contents( $path );
		self::assertIsString( $contents );

		return $contents;
	}

	/**
	 * @param list<ProviderDiagnosticResult> $results
	 * @return list<string>
	 */
	private function codes( array $results ): array {
		return array_map( static fn( ProviderDiagnosticResult $result ): string => $result->code, $results );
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
	private function marker_contents( string $directory ): array {
		$markers = glob( $directory . '/.ran-booster-diagnostic-*' );

		return array_map( $this->read_fixture_file( ... ), false === $markers ? array() : $markers );
	}
}
