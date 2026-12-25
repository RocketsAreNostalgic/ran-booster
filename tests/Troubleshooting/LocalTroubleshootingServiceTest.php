<?php
/**
 * Unit tests for LocalTroubleshootingService local diagnostics and support-report checks.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use Closure;
use FilesystemIterator;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\WebhookRejected;
use RAN\Secrets\PosixLockedFile;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Webhook\WebhookStateStore;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

#[CoversClass( LocalTroubleshootingService::class )]
final class LocalTroubleshootingServiceTest extends TestCase {

	private string $directory;
	private string $temporary_directory;
	private string $secrets_directory;
	private string $plugin_directory;
	private string $theme_directory;
	private bool $wpdb_overridden         = false;
	private mixed $previous_wpdb          = null;
	private bool $translations_overridden = false;
	private mixed $previous_translations  = null;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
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

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->restore_wpdb();
		$this->restore_translations();

		if ( ! is_dir( $this->directory ) ) {
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $this->directory, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $item ) {
			if ( $item->isLink() || $item->isFile() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
				unlink( $item->getPathname() );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
				rmdir( $item->getPathname() );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $this->directory );
	}

	public function test_returns_exactly_five_ordered_results_with_real_operational_state(): void {
		$service = $this->service();
		$payload = $service->diagnose();

		self::assertFalse( $payload['partial'] );
		self::assertCount( 5, $payload['results'] );
		self::assertSame(
			array(
				'local.runtime.ready',
				'local.filesystem.ready',
				'local.destinations.ready',
				'local.deployment_attempts.ready',
				'local.deployment_worker.ready',
			),
			$this->codes( $payload['results'] )
		);
		self::assertSame(
			array_fill( 0, 5, ProviderDiagnosticResult::PASSED ),
			array_map( static fn( ProviderDiagnosticResult $result ): string => $result->status, $payload['results'] )
		);
		self::assertSame( array(), $this->marker_files() );
		self::assertSame( 1, $service->deployment_snapshot_reads );
		self::assertSame( 1, $service->worker_inspection_reads );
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

	public function test_unavailable_journal_and_worker_fail_explicitly(): void {
		$service                      = $this->service();
		$service->deployment_snapshot = null;
		$payload                      = $service->diagnose();

		self::assertSame( 'local.deployment_attempts.unavailable', $payload['results'][3]->code );
		self::assertSame( 'local.deployment_worker.unavailable', $payload['results'][4]->code );
	}

	public function test_unresolved_attempts_and_missing_queued_wakeup_are_warnings(): void {
		$service                      = $this->service();
		$service->deployment_snapshot = $this->snapshot( 2, 0, 1, '2026-07-19 00:00:00', '2026-07-19 00:01:00' );
		$service->worker_inspection   = $this->worker_inspection( 'missing' );
		$payload                      = $service->diagnose();

		self::assertSame( 'local.deployment_attempts.attention_required', $payload['results'][3]->code );
		self::assertSame( ProviderDiagnosticResult::WARNING, $payload['results'][3]->status );
		self::assertSame( 'local.deployment_worker.wakeup_missing', $payload['results'][4]->code );
		self::assertSame( ProviderDiagnosticResult::WARNING, $payload['results'][4]->status );
	}

	public function test_invalid_attempt_retention_constant_is_reported_with_the_safe_fallback(): void {
		$service                          = $this->service();
		$service->retention_configuration = array(
			'valid'        => false,
			'maximum_rows' => 200,
			'source'       => 'configured',
		);
		$row                              = $service->diagnose()['results'][3];

		self::assertSame( 'local.deployment_attempts.retention_configuration_invalid', $row->code );
		self::assertSame( ProviderDiagnosticResult::WARNING, $row->status );
		self::assertStringContainsString( 'default for that setting', $row->message );
		self::assertStringContainsString( '200 through 100000', $row->remediation );
	}

	public function test_unavailable_worker_inspection_fails_even_when_the_queue_is_empty(): void {
		$service                    = $this->service();
		$service->worker_inspection = $this->worker_inspection( 'unavailable' );
		$worker                     = $service->diagnose()['results'][4];

		self::assertSame( 'local.deployment_worker.unavailable', $worker->code );
		self::assertSame( ProviderDiagnosticResult::FAILED, $worker->status );
	}

	public function test_missing_wakeup_is_healthy_while_the_worker_is_running(): void {
		$service                      = $this->service();
		$service->deployment_snapshot = $this->snapshot( 2, 1, 0, '2026-07-19 00:00:00' );
		$service->worker_inspection   = $this->worker_inspection( 'missing' );
		$worker                       = $service->diagnose()['results'][4];

		self::assertSame( 'local.deployment_worker.ready', $worker->code );
		self::assertSame( ProviderDiagnosticResult::PASSED, $worker->status );
	}

	public function test_deployment_snapshot_dependency_failure_is_isolated_to_operational_rows(): void {
		$database                           = new class() {
			public string $prefix = 'wp_';

			public function prepare( string $query, mixed ...$arguments ): string {
				unset( $query, $arguments );
				throw new RuntimeException( 'token_canary' );
			}

			public function query( string $query ): false {
				unset( $query );
				return false;
			}

			public function get_results( string $query ): false {
				unset( $query );
				return false;
			}

			/** @param array<string, mixed> $data */
			public function insert( string $table, array $data ): false {
				unset( $table, $data );
				return false;
			}
		};
		$service                            = $this->service(
			secrets_path: $this->directory . '/secrets.php',
			deployment_attempts: new DeploymentAttemptRepository( $database, 'wp_ran_booster_deployment_attempts' )
		);
		$service->use_deployment_dependency = true;
		$payload                            = $service->diagnose();

		self::assertSame( 'local.runtime.ready', $payload['results'][0]->code );
		self::assertSame( 'local.deployment_attempts.unavailable', $payload['results'][3]->code );
		self::assertSame( 'local.deployment_worker.unavailable', $payload['results'][4]->code );
		self::assertSame( 1, $service->deployment_snapshot_reads );
	}

	public function test_multisite_stops_before_any_filesystem_work(): void {
		$service            = $this->service();
		$service->multisite = true;
		$payload            = $service->diagnose();

		self::assertTrue( $payload['partial'] );
		self::assertSame( array( 'local.runtime.multisite_unsupported' ), $this->codes( $payload['results'] ) );
		self::assertSame( 0, $service->filesystem_reads );
		self::assertSame( 0, $service->marker_opens );
	}

	public function test_unsupported_database_is_reported_without_custom_table_or_filesystem_access(): void {
		$connection = new class() {
			public string $last_error = '';

			public function db_server_info(): string {
				return '5.7.44';
			}

			/** @return never */
			public function get_results( string $query ): array {
				unset( $query );
				throw new LogicException( 'An old server must fail before engine or custom-table reads.' );
			}
		};
		$service    = $this->service( database: new Database( $connection ) );
		$payload    = $service->diagnose();

		self::assertTrue( $payload['partial'] );
		self::assertSame( array( 'local.runtime.ready', 'local.database.unsupported' ), $this->codes( $payload['results'] ) );
		self::assertSame( 0, $service->filesystem_reads );
		self::assertSame( 0, $service->deployment_snapshot_reads );
	}

	public function test_schema_lifecycle_failure_is_reported_without_custom_table_or_filesystem_access(): void {
		$service = $this->service( database: $this->stub_database( true, false ) );
		$payload = $service->diagnose();

		self::assertTrue( $payload['partial'] );
		self::assertSame( array( 'local.runtime.ready', 'local.database.schema_unavailable' ), $this->codes( $payload['results'] ) );
		self::assertSame( DatabaseLifecycleFailure::REQUIREMENT, $payload['results'][1]->remediation );
		self::assertSame( 0, $service->filesystem_reads );
		self::assertSame( 0, $service->deployment_snapshot_reads );
	}

	public function test_support_report_skips_journal_and_worker_inspection(): void {
		$service = $this->service();
		$payload = $service->diagnose_for_support_report();

		self::assertFalse( $payload['partial'] );
		self::assertSame( array( 'local.runtime.ready', 'local.filesystem.ready', 'local.destinations.ready' ), $this->codes( $payload['results'] ) );
		self::assertSame( 0, $service->deployment_snapshot_reads );
		self::assertSame( 0, $service->worker_inspection_reads );
	}

	/** @return array<string, array{'multisite'|'unsupported_database'|'unready_schema', list<string>}> */
	public static function provide_support_report_blocked_prologue_cases(): array {
		return array(
			'multisite'            => array( 'multisite', array( 'local.runtime.multisite_unsupported' ) ),
			'unsupported database' => array( 'unsupported_database', array( 'local.runtime.ready', 'local.database.unsupported' ) ),
			'unready schema'       => array( 'unready_schema', array( 'local.runtime.ready', 'local.database.schema_unavailable' ) ),
		);
	}

	/**
	 * @param 'multisite'|'unsupported_database'|'unready_schema' $block_kind
	 * @param list<string>                                        $expected_codes
	 */
	#[DataProvider( 'provide_support_report_blocked_prologue_cases' )]
	public function test_support_report_preserves_blocked_prologues( string $block_kind, array $expected_codes ): void {
		$service = match ( $block_kind ) {
			'unsupported_database' => $this->service( database: $this->stub_database( false ) ),
			'unready_schema'       => $this->service( database: $this->stub_database( true, false ) ),
			'multisite'            => $this->service(),
		};
		if ( 'multisite' === $block_kind ) {
			$service->multisite = true;
		}
		$payload = $service->diagnose_for_support_report();

		self::assertTrue( $payload['partial'] );
		self::assertSame( $expected_codes, $this->codes( $payload['results'] ) );
		self::assertSame( 0, $service->filesystem_reads );
	}

	public function test_reports_an_unsupported_runtime_without_hiding_other_local_rows(): void {
		$service                    = $this->service();
		$service->wordpress_version = '6.9.9';
		$payload                    = $service->diagnose();

		self::assertFalse( $payload['partial'] );
		self::assertSame( 'local.runtime.unsupported', $payload['results'][0]->code );
		self::assertCount( 5, $payload['results'] );
	}

	public function test_accepts_php_eight_three_and_rejects_older_php_versions(): void {
		$service = $this->service();
		self::assertSame( 'local.runtime.ready', $service->diagnose()['results'][0]->code );

		$service->php_version = '8.2.99';
		$result               = $service->diagnose()['results'][0];
		self::assertSame( 'local.runtime.unsupported', $result->code );
		self::assertSame( 'Upgrade to WordPress 7.0 or newer and PHP 8.3 or newer, then run diagnostics again.', $result->remediation );
	}

	public function test_reports_disabled_file_modifications_before_marker_writes(): void {
		$service                             = $this->service();
		$service->file_modifications_allowed = false;

		self::assertSame( 'local.filesystem.modifications_disabled', $service->diagnose()['results'][1]->code );
		self::assertSame( 2, $service->marker_opens, 'Only the plugin and theme destination probes should run.' );
	}

	/** @return array<string, array{string, ?bool, ?string, ?string, ?string}> */
	public static function provide_direct_filesystem_unavailable_cases(): array {
		return array(
			'non-direct ftpext method'    => array( 'ftpext', null, 'WordPress resolved ftpext instead of direct', null, null ),
			'plugin ownership mismatch'   => array( 'ftpext', true, 'detected ftpext; the PHP process user does not own WP_PLUGIN_DIR', 'Align WordPress file and WP_PLUGIN_DIR ownership with the PHP process user', null ),
			'no-posix fallback'           => array( 'ftpsockets', null, 'WordPress resolved ftpsockets instead of direct', null, 'does not own WP_PLUGIN_DIR' ),
			'unsafe secret method canary' => array( 'ghp_secret_method_canary', null, null, null, 'ghp_secret_method_canary' ),
		);
	}

	#[DataProvider( 'provide_direct_filesystem_unavailable_cases' )]
	public function test_direct_filesystem_unavailable_diagnostic_handles_method_ownership_and_sanitization(
		string $method,
		?bool $ownership_mismatch,
		?string $expected_message,
		?string $expected_remediation,
		?string $forbidden_message
	): void {
		$service                            = $this->service();
		$service->filesystem_method         = $method;
		$service->plugin_ownership_mismatch = $ownership_mismatch;
		$result                             = $service->diagnose()['results'][1];

		self::assertSame( 'local.filesystem.direct_unavailable', $result->code );
		self::assertSame( 2, $service->marker_opens, 'Only the plugin and theme destination probes should run.' );
		if ( null !== $expected_message ) {
			self::assertStringContainsString( $expected_message, $result->message );
		}
		if ( null !== $expected_remediation ) {
			self::assertStringContainsString( $expected_remediation, $result->remediation );
		}
		if ( null !== $forbidden_message ) {
			self::assertStringNotContainsString( $forbidden_message, $result->message );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_direct_filesystem_diagnostic_reports_matching_fs_method_constant_without_conflating_filter_overrides(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress FS_METHOD constant.
		define( 'FS_METHOD', 'ssh2' );

		$matching                    = $this->service();
		$matching->filesystem_method = 'ssh2';
		$matching_result             = $matching->diagnose()['results'][1];
		self::assertSame( 'local.filesystem.direct_unavailable', $matching_result->code );
		self::assertStringContainsString( 'detected ssh2 via explicit FS_METHOD constant', $matching_result->message );
		self::assertStringContainsString( 'FS_METHOD constant in wp-config.php', $matching_result->remediation );

		// If a filesystem_method filter resolved a different method than FS_METHOD, never misattribute it to FS_METHOD.
		$overridden                    = $this->service();
		$overridden->filesystem_method = 'ftpext';
		$overridden_result             = $overridden->diagnose()['results'][1];
		self::assertSame( 'local.filesystem.direct_unavailable', $overridden_result->code );
		self::assertStringContainsString( 'WordPress resolved ftpext instead of direct', $overridden_result->message );
		self::assertStringNotContainsString( 'via explicit FS_METHOD constant', $overridden_result->message );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_file_mod_disabled_diagnostic_reports_disallow_file_mods_constant(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress policy constant.
		define( 'DISALLOW_FILE_MODS', true );

		$service                             = $this->service();
		$service->file_modifications_allowed = false;
		$result                              = $service->diagnose()['results'][1];

		self::assertSame( 'local.filesystem.modifications_disabled', $result->code );
		self::assertStringContainsString( 'DISALLOW_FILE_MODS constant in wp-config.php', $result->message );
		self::assertStringContainsString( 'wp-config.php', $result->remediation );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_file_mod_disabled_diagnostic_attributes_only_when_every_callback_is_attributable(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$mu_dir     = $this->directory . '/secret-host-root/mu-plugins';
		$plugin_dir = $this->directory . '/secret-host-root/plugins';
		$this->make_directory( $mu_dir );
		$this->make_directory( $plugin_dir . '/audit-logger/includes' );

		$mu_file     = $mu_dir . '/host-lockdown.php';
		$plugin_file = $plugin_dir . '/audit-logger/includes/policy.php';
		$this->write_fixture_file( $mu_file, "<?php\nreturn static fn (): bool => false;\n" );
		$this->write_fixture_file( $plugin_file, "<?php\nreturn new class() { public function pass_through( bool \$allowed ): bool { return \$allowed; } };\n" );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress mu-plugin directory constant.
		define( 'WPMU_PLUGIN_DIR', $mu_dir );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress plugin directory constant.
		define( 'WP_PLUGIN_DIR', $plugin_dir );

		$mu_closure    = require $mu_file;
		$audit_logger  = require $plugin_file;
		$set_callbacks = static function ( array $callbacks ): void {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Populate isolated hook table for attribution verification.
			$GLOBALS['wp_filter'] = array( 'file_mod_allowed' => (object) array( 'callbacks' => array( 10 => $callbacks ) ) );
		};

		// Single attributable mu-plugin callback uses honest "registered by" phrasing and never leaks server paths.
		$set_callbacks( array( 'mu' => array( 'function' => $mu_closure ) ) );
		$service                             = $this->service();
		$service->file_modifications_allowed = false;
		$mu_result                           = $service->diagnose()['results'][1];

		self::assertSame( 'local.filesystem.modifications_disabled', $mu_result->code );
		self::assertStringContainsString( 'file_mod_allowed filter (registered by must-use plugin host-lockdown.php)', $mu_result->message );
		self::assertStringNotContainsString( 'secret-host-root', $mu_result->message );
		self::assertStringNotContainsString( $this->directory, $mu_result->message );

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
	}

	public function test_rejects_a_symbolic_link_at_the_credential_sidecar_path(): void {
		$target = $this->directory . '/credential-target';
		$link   = $this->secrets_directory . '/secrets.json';
		$this->write_fixture_file( $target, 'credential target canary' );
		symlink( $target, $link );

		self::assertSame( 'local.filesystem.unavailable', $this->service( $link )->diagnose()['results'][1]->code );
		self::assertSame( 'credential target canary', $this->read_fixture_file( $target ) );
	}

	public function test_resolves_an_ancestor_alias_and_uses_only_the_canonical_root(): void {
		$real_parent = $this->directory . '/real-parent';
		$link_parent = $this->directory . '/linked-parent';
		$this->make_directory( $real_parent . '/nested' );
		symlink( $real_parent, $link_parent );

		$service                      = $this->service();
		$service->temporary_directory = $link_parent . '/nested';
		$payload                      = $service->diagnose();

		self::assertSame( 'local.filesystem.ready', $payload['results'][1]->code );
		self::assertNotSame( array(), $service->opened_paths );
		self::assertStringStartsWith( $real_parent . '/nested/', $service->opened_paths[0] );
		self::assertStringNotContainsString( $link_parent, $service->opened_paths[0] );
		self::assertSame( array(), $this->marker_files( $real_parent ) );
	}

	public function test_resolves_dot_segments_before_writing(): void {
		$service                      = $this->service();
		$service->temporary_directory = $this->temporary_directory . '/../temporary';

		self::assertSame( 'local.filesystem.ready', $service->diagnose()['results'][1]->code );
		self::assertStringStartsWith( $this->temporary_directory . '/', $service->opened_paths[0] );
		self::assertStringNotContainsString( '..', $service->opened_paths[0] );
		self::assertSame( array(), $this->marker_files( $this->temporary_directory ) );
	}

	public function test_exclusive_creation_rejects_a_raced_marker_name_without_removing_it(): void {
		$service = $this->service();
		$marker  = $this->temporary_directory . '/.ran-booster-diagnostic-' . $service->next_suffix() . '.pending';
		$this->write_fixture_file( $marker, 'race canary' );

		self::assertSame( 'local.filesystem.unavailable', $service->diagnose()['results'][1]->code );
		self::assertSame( 'race canary', $this->read_fixture_file( $marker ) );
	}

	/** @return array<string, array{'replace_directory_on_open'|'fail_permission'|'fail_promotion'|'fail_cleanup'|'race_on_promotion'|'race_destination', 'empty'|'non_empty'|'canary', ?string}> */
	public static function provide_filesystem_probe_failure_cases(): array {
		return array(
			'directory replaced before open'   => array( 'replace_directory_on_open', 'empty', null ),
			'permission failure cleans marker' => array( 'fail_permission', 'empty', null ),
			'promotion failure cleans marker'  => array( 'fail_promotion', 'empty', null ),
			'cleanup failure leaves marker'    => array( 'fail_cleanup', 'non_empty', null ),
			'path substitution preserved'      => array( 'race_on_promotion', 'canary', 'attacker replacement canary' ),
			'raced destination preserved'      => array( 'race_destination', 'canary', 'destination race canary' ),
		);
	}

	/**
	 * @param 'replace_directory_on_open'|'fail_permission'|'fail_promotion'|'fail_cleanup'|'race_on_promotion'|'race_destination' $fault
	 * @param 'empty'|'non_empty'|'canary'                                                                                         $expected_marker_state
	 */
	#[DataProvider( 'provide_filesystem_probe_failure_cases' )]
	public function test_filesystem_probe_faults_and_races_fail_safely(
		string $fault,
		string $expected_marker_state,
		?string $expected_canary
	): void {
		$service = $this->service();
		match ( $fault ) {
			'replace_directory_on_open' => $service->replace_directory_on_open = $this->temporary_directory,
			'fail_permission'           => $service->fail_permission           = true,
			'fail_promotion'            => $service->fail_promotion            = $this->temporary_directory,
			'fail_cleanup'              => $service->fail_cleanup              = $this->temporary_directory,
			'race_on_promotion'         => $service->race_on_promotion         = $this->temporary_directory,
			'race_destination'          => $service->race_destination          = $this->temporary_directory,
		};

		self::assertSame( 'local.filesystem.unavailable', $service->diagnose()['results'][1]->code );
		if ( 'empty' === $expected_marker_state ) {
			self::assertSame( array(), $this->marker_files( $this->temporary_directory ) );
		} elseif ( 'non_empty' === $expected_marker_state ) {
			self::assertNotSame( array(), $this->marker_files( $this->temporary_directory ) );
		} else {
			self::assertIsString( $expected_canary );
			self::assertContains( $expected_canary, $this->marker_contents( $this->temporary_directory ) );
		}
	}

	public function test_permission_path_substitution_does_not_change_the_symlink_target_mode(): void {
		$target = $this->directory . '/permission-target';
		$this->write_fixture_file( $target, 'permission target canary' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		chmod( $target, 0644 );

		$service                               = $this->service();
		$service->substitute_before_permission = $target;
		$payload                               = $service->diagnose();

		clearstatcache( true, $target );
		self::assertSame( 'local.filesystem.unavailable', $payload['results'][1]->code );
		self::assertSame( 0644, fileperms( $target ) & 0777 );
		self::assertSame( 'permission target canary', $this->read_fixture_file( $target ) );
	}

	public function test_destination_root_failure_is_reported_in_the_third_row(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
		rmdir( $this->plugin_directory );
		$payload = $this->service()->diagnose();

		self::assertSame( 'local.filesystem.ready', $payload['results'][1]->code );
		self::assertSame( 'local.destinations.unavailable', $payload['results'][2]->code );
	}

	public function test_markers_are_restricted_before_no_clobber_promotion(): void {
		$service = $this->service();
		$service->diagnose();

		self::assertNotSame( array(), $service->permissions_before_promotion );
		self::assertSame( array_fill( 0, 4, 0600 ), $service->permissions_before_promotion );
		self::assertSame( array(), $this->marker_files() );
	}

	public function test_result_payload_never_contains_secret_or_path_canaries(): void {
		$secret_canary = 'ghp_secret_diagnostic_canary';
		$path_canary   = 'absolute-path-diagnostic-canary';
		$directory     = $this->directory . '/' . $path_canary . '/' . $secret_canary;
		$this->make_directory( $directory );

		$service                      = $this->service();
		$service->temporary_directory = $directory;
		$service->fail_promotion      = $directory;

		$payload = array_map(
			static fn( ProviderDiagnosticResult $result ): array => $result->to_array(),
			$service->diagnose()['results']
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve native JSON bytes for the isolated fixture/trace assertion without loading WordPress.
		$encoded = json_encode( $payload, JSON_THROW_ON_ERROR );

		foreach ( array( $secret_canary, $path_canary, $this->directory, 'Authorization:' ) as $canary ) {
			self::assertStringNotContainsString( $canary, $encoded );
		}
	}

	/** @return array<string, array{bool, bool, ?string, string, ?string, bool, ?string}> */
	public static function provide_database_installation_status_cases(): array {
		return array(
			'unsupported database' => array( false, false, '15.0', 'unsupported', '15.0', true, 'MySQL 8.0' ),
			'schema unavailable'   => array( true, false, null, 'schema_unavailable', 'Unavailable', true, null ),
			'ready database'       => array( true, true, Database::$booster_db_version, 'ready', null, false, null ),
		);
	}

	#[DataProvider( 'provide_database_installation_status_cases' )]
	public function test_database_installation_status_reports_ordered_steps_without_running_upgrades(
		bool $supported,
		bool $ready,
		?string $recorded_schema_version,
		string $expected_state,
		?string $expected_schema_version,
		bool $expect_steps,
		?string $expected_first_step_substring
	): void {
		$db_status = $this->installation_service( $supported, $ready, $upgrades )->database_installation_status( $recorded_schema_version );

		self::assertSame( 0, $upgrades );
		self::assertIsArray( $db_status );
		self::assertSame( $expected_state, $db_status['state'] );
		if ( null !== $expected_schema_version ) {
			self::assertSame( $expected_schema_version, $db_status['schema_version'] );
		}
		if ( $expect_steps ) {
			self::assertNotEmpty( $db_status['steps'] );
		} else {
			self::assertSame( array(), $db_status['steps'] );
		}
		if ( null !== $expected_first_step_substring ) {
			self::assertStringContainsString( $expected_first_step_substring, $db_status['steps'][0] );
		}
	}

	public function test_package_inventory_status_reports_unavailable_incomplete_and_ready_without_running_upgrades(): void {
		$inv_status = $this->installation_service( false, false, $unsupported_upgrades )->package_inventory_status();
		self::assertSame( 0, $unsupported_upgrades );
		self::assertIsArray( $inv_status );
		self::assertSame( 'unavailable', $inv_status['state'] );
		self::assertNotEmpty( $inv_status['steps'] );

		$ready     = $this->installation_service( true, true, $ready_upgrades );
		$make_row  = static fn ( string $package, string $provider = 'gh' ): object => (object) array(
			'package'           => $package,
			'repository'        => 'owner/repo',
			'branch'            => 'main',
			'package_type'      => 1,
			'provider'          => $provider,
			'deployment_policy' => 'manual',
			'source'            => 'branch',
			'private'           => 0,
		);
		$wpdb_stub = new class() {
			public string $last_error = '';
			public string $prefix     = 'wp_';
			/** @var list<object> */
			public array $plugin_rows = array();

			public function prepare( string $query, mixed ...$args ): string {
				return '' === $query ? '' : (string) ( $args[1] ?? '' );
			}

			/** @return list<object> */
			public function get_results( string $query ): array {
				return '1' === $query ? $this->plugin_rows : array();
			}
		};
		$this->override_wpdb( $wpdb_stub );

		$cases = array(
			array( array( $make_row( 'broken/broken.php', 'INVALID_PROVIDER' ) ), 'incomplete', false, null, '1 saved package record has invalid settings', true ),
			array( array_map( static fn ( int $index ): object => $make_row( "pkg-{$index}/pkg-{$index}.php" ), range( 1, 101 ) ), 'incomplete', true, null, 'more than 100 package records', true ),
			array( array( $make_row( 'healthy/healthy.php' ) ), 'ready', true, 1, null, false ),
		);
		foreach ( $cases as list( $rows, $state, $check_counts, $plugins, $message, $expect_steps ) ) {
			$wpdb_stub->plugin_rows = $rows;
			$status                 = $ready->package_inventory_status();
			self::assertIsArray( $status );
			self::assertSame( $state, $status['state'] );
			if ( $check_counts ) {
				self::assertSame( $plugins, $status['plugins'] );
				self::assertSame( 0, $status['themes'] );
			}
			if ( null !== $message ) {
				self::assertStringContainsString( $message, $status['message'] );
			}
			if ( $expect_steps ) {
				self::assertNotEmpty( $status['steps'] );
			} else {
				self::assertSame( array(), $status['steps'] );
			}
			self::assertSame( 0, $ready_upgrades );
		}
	}

	public function test_zero_inode_file_identity_comparisons_are_rejected(): void {
		$zero_pair    = array(
			'dev' => 42,
			'ino' => 0,
		);
		$nonzero_pair = array(
			'dev' => 42,
			'ino' => 12345,
		);
		$zero_stat    = $zero_pair + array(
			'mode'  => 0100600,
			'nlink' => 1,
		);

		self::assertFalse( PosixLockedFile::same_inode( $zero_pair, $zero_pair ) );
		self::assertTrue( PosixLockedFile::same_inode( $nonzero_pair, $nonzero_pair ) );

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
		$handle_matches = new \ReflectionMethod( LocalTroubleshootingService::class, 'handle_matches_path' );
		$marker         = $this->temporary_directory . '/zero-inode-marker';

		self::assertFalse( $handle_matches->invoke( $zero_inode_service, $zero_stat, $marker ) );
		self::assertSame( array( $marker ), $zero_inode_service->inspected_paths );
	}

	public function test_diagnose_surfaces_retained_webhook_intake_rejections_safely_for_every_closed_reason(): void {
		$storage = array(
			'exists' => false,
			'value'  => array(),
		);
		$store   = new WebhookStateStore(
			static function ( string $option, mixed $expected, mixed $replacement, bool $was_present ) use ( &$storage ): bool {
				unset( $option, $expected, $was_present );
				$storage['exists'] = true;
				$storage['value']  = $replacement;
				return true;
			},
			static function () use ( &$storage ): array {
				return $storage;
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
			self::assertSame( ProviderDiagnosticResult::WARNING, $row->status, $reason );
			self::assertSame( 'local.webhook_intake.rejected', $row->code, $reason );
			self::assertStringContainsString( $reason, $row->message, $reason );
			self::assertStringContainsString( WebhookStateStore::utc_seconds( $timestamp ), $row->message, $reason );
		}

		// Signature missing, oversized payload, and mismatch guidance are clearly distinguished, and provider scoping isolates unrelated providers.
		$storage        = array(
			'exists' => false,
			'value'  => array(),
		);
		$guidance_cases = array(
			array( 'signature_missing', '2026-09-03T10:00:00Z', 'missing webhook signature header', array( 'stripping the signature header' ), null, true ),
			array( 'request_too_large', '2026-09-03T10:02:00Z', '512 KiB', array( '512 KiB', 'Reinstall', 'Git provider webhook history' ), 'Reduce webhook payload size', false ),
			array( 'signature_mismatch', '2026-09-03T10:05:00Z', 'did not match any saved signing secret', array(), null, false ),
		);
		foreach ( $guidance_cases as list( $reason, $timestamp, $expected_message, $expected_remediation, $forbidden_remediation, $check_unrelated_provider ) ) {
			$store->record_rejected( 'gh', $reason, $timestamp );
			if ( $check_unrelated_provider ) {
				self::assertNull( $service->webhook_intake_rejection_result( 'bb' ) );
			}
			$row = $service->webhook_intake_rejection_result( 'gh' );
			self::assertInstanceOf( ProviderDiagnosticResult::class, $row );
			self::assertStringContainsString( $expected_message, $row->message );
			foreach ( $expected_remediation as $phrase ) {
				self::assertStringContainsString( $phrase, $row->remediation );
			}
			if ( null !== $forbidden_remediation ) {
				self::assertStringNotContainsString( $forbidden_remediation, $row->remediation );
			}
		}

		// Multiple providers are ordered newest-first and bounded safely when > 3 providers are present.
		$store->record_rejected( 'bb', 'signature_malformed', '2026-09-03T10:10:00Z' );
		$store->record_rejected( 'gl', 'profiles_missing', '2026-09-03T10:02:00Z' );
		$store->record_rejected( 'gt', 'scope_mismatch', '2026-09-03T10:01:00Z' );
		$multi_row = $service->webhook_intake_rejection_result();
		self::assertInstanceOf( ProviderDiagnosticResult::class, $multi_row );
		self::assertSame( ProviderDiagnosticResult::WARNING, $multi_row->status );
		self::assertLessThanOrEqual( 512, strlen( $multi_row->message ) );
		self::assertStringContainsString( 'bb signature_malformed at 2026-09-03T10:10:00Z', $multi_row->message );
		self::assertStringContainsString( 'gh signature_mismatch at 2026-09-03T10:05:00Z', $multi_row->message );
		self::assertStringContainsString( 'and 1 more provider.', $multi_row->message );

		// Read-time suppression ignores any rejection older than or equal to the provider's newest last_verified_at.
		$storage = array(
			'exists' => true,
			'value'  => array(
				'gh:4001'      => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-09-03T10:05:00Z',
					'last_verified_secret_id' => 'owner_hook',
					'created_secret_id'       => null,
					'created_secret_revision' => null,
				),
				'@rejected:gh' => array(
					'schema_version' => WebhookStateStore::SCHEMA_VERSION,
					'reason'         => 'signature_mismatch',
					'rejected_at'    => '2026-09-03T10:05:00Z',
				),
			),
		);
		self::assertNull( $service->webhook_intake_rejection_result( 'gh' ) );
		self::assertNull( $service->webhook_intake_rejection_result() );
	}

	public function test_deployment_worker_reports_overdue_wakeup_cron_lock_disabled_cron_and_backlog(): void {
		$now = 1788429600;

		// 1. Overdue ran_booster_run_deployment event age + active queue depth + last worker activity.
		$service                          = $this->service();
		$service->now                     = $now;
		$service->deployment_snapshot     = $this->snapshot( queued: 3 );
		$service->worker_inspection       = $this->worker_inspection( 'scheduled', $now - 750 );
		$service->last_worker_activity_at = $now - 900;
		$service->cron_array              = array(
			$now - 750 => array( 'ran_booster_run_deployment' => array( 'abc' => array( 'schedule' => false ) ) ),
			'version'  => 2,
		);
		$worker                           = $service->diagnose()['results'][4];
		self::assertSame( ProviderDiagnosticResult::WARNING, $worker->status );
		self::assertSame( 'local.deployment_worker.wakeup_overdue', $worker->code );
		self::assertStringContainsString( '3 queued, 0 running', $worker->message );
		self::assertStringContainsString( '2026-09-03T09:45:00Z', $worker->message );
		self::assertStringContainsString( 'ran_booster_run_deployment overdue by 12m 30s', $worker->message );

		// 2. Legitimate <5m doing_cron lock does not false-alarm; stuck >=5m doing_cron lock takes precedence.
		$service->doing_cron_lock = sprintf( '%.22F', (float) ( $now - 180 ) );
		self::assertSame( 'local.deployment_worker.wakeup_overdue', $service->diagnose()['results'][4]->code );
		$service->doing_cron_lock = sprintf( '%.22F', (float) ( $now - 600 ) );
		$worker                   = $service->diagnose()['results'][4];
		self::assertSame( ProviderDiagnosticResult::WARNING, $worker->status );
		self::assertSame( 'local.deployment_worker.cron_lock_stuck', $worker->code );
		self::assertStringContainsString( 'doing_cron lock held for 10m', $worker->message );
		self::assertStringContainsString( 'ran_booster_run_deployment overdue by 12m 30s', $worker->message );

		// 3. DISABLE_WP_CRON enabled with queued work and no recent worker tick skips HTTP loopback probe.
		$disabled                          = $this->service();
		$disabled->now                     = $now;
		$disabled->disable_wp_cron         = true;
		$disabled->deployment_snapshot     = $this->snapshot( queued: 2 );
		$disabled->worker_inspection       = $this->worker_inspection( 'scheduled', $now - 30 );
		$disabled->last_worker_activity_at = null;
		$worker                            = $disabled->diagnose()['results'][4];
		self::assertSame( ProviderDiagnosticResult::WARNING, $worker->status );
		self::assertSame( 'local.deployment_worker.cron_disabled', $worker->code );
		self::assertStringContainsString( '2 queued, 0 running; no recent worker activity recorded', $worker->message );
		self::assertStringContainsString( 'DISABLE_WP_CRON is enabled with no recent worker tick', $worker->message );
		self::assertSame( 0, $disabled->loopback_probe_calls );

		// 4. Overdue non-Booster WP-Cron task count excludes ran_booster_* and future hooks, and flags both wp_maybe_auto_update and wp_version_check.
		$backlog             = $this->service();
		$backlog->now        = $now;
		$backlog->cron_array = array(
			$now - 360 => array(
				'wp_maybe_auto_update'  => array( 'h1' => array( 'schedule' => 'twicedaily' ) ),
				'wp_scheduled_delete'   => array( 'h2' => array( 'schedule' => 'daily' ) ),
				'ran_booster_housekeep' => array( 'h3' => array( 'schedule' => 'hourly' ) ),
			),
			$now + 300 => array( 'wp_version_check' => array( 'h4' => array( 'schedule' => 'twicedaily' ) ) ),
		);
		$worker              = $backlog->diagnose()['results'][4];
		self::assertSame( ProviderDiagnosticResult::WARNING, $worker->status );
		self::assertSame( 'local.deployment_worker.cron_backlog', $worker->code );
		self::assertStringContainsString( '2 overdue non-Booster WP-Cron tasks (including wp_maybe_auto_update)', $worker->message );
		self::assertStringContainsString( 'WordPress automatic updates', $worker->remediation );

		$backlog->cron_array = array( $now - 360 => array( 'wp_version_check' => array( 'h4' => array( 'schedule' => 'twicedaily' ) ) ) );
		$version_check_row   = $backlog->diagnose()['results'][4];
		self::assertSame( ProviderDiagnosticResult::WARNING, $version_check_row->status );
		self::assertSame( 'local.deployment_worker.cron_backlog', $version_check_row->code );
		self::assertStringContainsString( '1 overdue non-Booster WP-Cron task (including wp_version_check, which triggers wp_maybe_auto_update)', $version_check_row->message );
	}

	public function test_deployment_worker_resolves_last_activity_from_attempts_wpdb_and_recorded_wakeup(): void {
		$now          = 1788429600;
		$attempt_db   = new AttemptRepositoryDatabase();
		$base_attempt = array(
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'demo-plugin',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'provider'                => 'gh',
			'provider_repository_id'  => 'repo-1',
			'requested_ref'           => 'main',
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'request_json'            => '{"repository":"owner/repo","credential_id":null,"private":false,"configured_branch":"main","package_slug":"demo-plugin","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
			'resolved_at'             => null,
			'resolved_by'             => null,
		);
		$rows         = array(
			8 => $base_attempt + array(
				'id'                  => 8,
				'correlation_id'      => str_repeat( 'b', 32 ),
				'resolved_ref'        => str_repeat( 'c', 40 ),
				'state'               => 'succeeded',
				'mutation_started_at' => '2026-09-03 09:54:00',
				'outcome_code'        => 'deployed',
				'created_at'          => '2026-09-03 09:53:50',
				'finished_at'         => '2026-09-03 09:55:15',
			),
		);
		for ( $i = 1; $i <= 30; ++$i ) {
			$id          = 8 + $i;
			$rows[ $id ] = $base_attempt + array(
				'id'                  => $id,
				'correlation_id'      => str_pad( dechex( $id ), 32, 'a', STR_PAD_LEFT ),
				'resolved_ref'        => null,
				'state'               => 'queued',
				'mutation_started_at' => null,
				'outcome_code'        => null,
				'created_at'          => '2026-09-03 09:59:30',
				'finished_at'         => null,
			);
		}
		$attempt_db->rows                         = $rows;
		$real_attempts                            = $this->service(
			deployment_attempts: new DeploymentAttemptRepository( $attempt_db, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( Database::class ) )
		);
		$real_attempts->use_deployment_dependency = true;
		$real_attempts->disable_wp_cron           = true;
		$real_attempts->now                       = $now;
		$real_attempts->worker_inspection         = $this->worker_inspection( 'scheduled', $now - 10 );

		// >25 queued backlog does not hide a recent worker finish (both repository pagination and direct $wpdb aggregate).
		$worker = $real_attempts->diagnose()['results'][4];
		self::assertSame( 'local.deployment_worker.ready', $worker->code );
		self::assertStringContainsString( '30 queued, 0 running; last worker activity 2026-09-03T09:55:15Z', $worker->message );
		self::assertStringNotContainsString( '09:59:30', $worker->message );

		$wpdb_stub = new class() {
			public string $prefix     = 'wp_';
			public string $last_error = '';
			public string $last_query = '';

			public function prepare( string $query, mixed ...$args ): string {
				return str_replace( '%i', (string) ( $args[0] ?? '' ), $query );
			}

			/** @return list<object> */
			public function get_results( string $query ): array {
				$this->last_query = $query;

				return array(
					(object) array(
						'max_finished_at'         => '2026-09-03 09:58:00',
						'max_mutation_started_at' => '2026-09-03 09:57:00',
						'max_running_created_at'  => null,
					),
				);
			}
		};
		$this->override_wpdb( $wpdb_stub );
		$direct_worker = $real_attempts->diagnose()['results'][4];
		self::assertSame( 'local.deployment_worker.ready', $direct_worker->code );
		self::assertStringContainsString( 'last worker activity 2026-09-03T09:58:00Z', $direct_worker->message );
		self::assertStringContainsString( 'wp_ran_booster_deployment_attempts', $wpdb_stub->last_query );
		$this->restore_wpdb();

		// Recorded last worker wake-up timestamp satisfies recent-tick visibility even with empty attempts history.
		$wakeup_only                            = $this->service(
			deployment_attempts: new DeploymentAttemptRepository( new AttemptRepositoryDatabase(), 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( Database::class ) )
		);
		$wakeup_only->use_deployment_dependency = true;
		$wakeup_only->disable_wp_cron           = true;
		$wakeup_only->now                       = $now;
		$wakeup_only->last_worker_wakeup_at     = $now - 120;
		$wakeup_only->worker_inspection         = $this->worker_inspection( 'scheduled', $now - 30 );
		$wakeup_worker                          = $wakeup_only->diagnose()['results'][4];
		self::assertSame( 'local.deployment_worker.ready', $wakeup_worker->code );
		self::assertStringContainsString( 'last worker activity 2026-09-03T09:58:00Z', $wakeup_worker->message );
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
		$ready = $service->diagnose()['results'][4];
		self::assertSame( ProviderDiagnosticResult::PASSED, $ready->status );
		self::assertSame( 'local.deployment_worker.ready', $ready->code );
		self::assertStringContainsString( 'wp-cron.php loopback HTTP 200', $ready->message );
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
		foreach ( array( 401, 403, 500 ) as $status_code ) {
			$service->loopback_response = array(
				'response' => array( 'code' => $status_code ),
				'headers'  => array(
					'www-authenticate' => 'Basic realm="secret_realm"',
					'set-cookie'       => 'wordpress_logged_in_abc=secret_cookie',
				),
				'body'     => '<html>/var/www/private/wp-config.php Authorization: Bearer ghp_hostile_body_canary</html>',
			);
			$result                     = $service->diagnose()['results'][4];
			self::assertSame( ProviderDiagnosticResult::WARNING, $result->status );
			self::assertSame( 'local.deployment_worker.loopback_failed', $result->code );
			self::assertStringContainsString( 'wp-cron.php loopback returned HTTP ' . $status_code, $result->message );
			foreach ( array( 'secret_realm', 'secret_cookie', '/var/www', 'ghp_hostile_body_canary', '<html>' ) as $canary ) {
				self::assertStringNotContainsString( $canary, $result->message );
				self::assertStringNotContainsString( $canary, $result->remediation );
			}
		}

		// Transport errors map strictly to closed ASCII categories without leaking raw error strings.
		$transport_cases = array(
			'cURL error 28: Operation timed out after 3001ms on /var/www/site'      => 'wp-cron.php loopback timed out',
			'cURL error 60: SSL certificate problem for internal.host ghp_tls_canary' => 'wp-cron.php loopback failed with a TLS transport error',
			'cURL error 6: Could not resolve host: internal.secret.local'           => 'wp-cron.php loopback failed with a DNS transport error',
			'cURL error 7: Failed to connect to 127.0.0.1 port 443'                 => 'wp-cron.php loopback failed with a connection error',
		);
		foreach ( $transport_cases as $raw_error => $expected_phrase ) {
			$service->loopback_response = new class( $raw_error ) {
				public function __construct( private readonly string $message ) {}
				public function get_error_message(): string {
					return $this->message;
				}
			};
			$result                     = $service->diagnose()['results'][4];
			self::assertSame( ProviderDiagnosticResult::WARNING, $result->status );
			self::assertSame( 'local.deployment_worker.loopback_failed', $result->code );
			self::assertStringContainsString( $expected_phrase, $result->message );
			foreach ( array( '/var/www', 'ghp_tls_canary', 'internal.secret.local', '127.0.0.1', 'cURL' ) as $canary ) {
				self::assertStringNotContainsString( $canary, $result->message );
			}
		}

		// Credential-bearing URLs are refused before dispatching any HTTP call.
		$service->loopback_requests = array();
		$service->loopback_response = array( 'response' => array( 'code' => 200 ) );
		$service->loopback_url      = 'https://admin:secretpass@example.test/wp-cron.php';
		$refused                    = $service->diagnose()['results'][4];
		self::assertSame( 'local.deployment_worker.loopback_failed', $refused->code );
		self::assertSame( array(), $service->loopback_requests );
		self::assertStringNotContainsString( 'secretpass', $refused->message );
	}

	public function test_rejected_translation_falls_back_to_safe_english_without_failing_healthy_checks(): void {
		$this->override_translations(
			array(
				'WordPress temporary storage and the credential-file location support secure local writes.' => 'Der temporäre WordPress-Speicher und die WordPress-Zugangsdatendatei unterstützen sichere lokale Schreibvorgänge.',
				'The sequential worker state is available (%s)' => 'Die Bereitstellungswarteschlange ist verfügbar (%s)',
				'No action is required.' => 'Keine Maßnahme erforderlich.',
			)
		);

		$payload = $this->service()->diagnose();
		self::assertFalse( $payload['partial'] );
		self::assertCount( 5, $payload['results'] );

		// Rejected filesystem and worker translations must still pass and fall back to the safe constant.
		foreach ( array(
			1 => 'local.filesystem.ready',
			4 => 'local.deployment_worker.ready',
		) as $index => $code ) {
			self::assertSame( ProviderDiagnosticResult::PASSED, $payload['results'][ $index ]->status );
			self::assertSame( $code, $payload['results'][ $index ]->code );
			self::assertSame( 'Diagnostic result available.', $payload['results'][ $index ]->message );
			self::assertSame( 'Keine Maßnahme erforderlich.', $payload['results'][ $index ]->remediation );
		}

		// Rejected remediation translation falls back to the safe remediation constant without failing the check.
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['No action is required.'] = 'Überprüfen Sie die Bereitstellungswarteschlange.';
		$remediation_payload = $this->service()->diagnose();
		self::assertSame( ProviderDiagnosticResult::PASSED, $remediation_payload['results'][1]->status );
		self::assertSame( 'Review Troubleshooting and run diagnostics again.', $remediation_payload['results'][1]->remediation );
	}

	public function test_printable_utf8_translations_with_accents_pass_through_unchanged(): void {
		$this->override_translations(
			array(
				'WordPress temporary storage and the credential-file location support secure local writes.' => 'Le stockage temporaire WordPress et l’emplacement des identifiants prennent en charge les écritures locales sécurisées.',
				'The sequential worker state is available (%s)' => 'L’état du processus séquentiel est disponible (%s)',
				'%1$d queued, %2$d running' => '%1$d en attente, %2$d en cours',
				'No action is required.'    => 'Aucune action n’est requise.',
			)
		);

		$payload = $this->service()->diagnose();
		foreach ( array(
			1 => array( 'local.filesystem.ready', 'Le stockage temporaire WordPress et l’emplacement des identifiants prennent en charge les écritures locales sécurisées.' ),
			4 => array( 'local.deployment_worker.ready', 'L’état du processus séquentiel est disponible (0 en attente, 0 en cours).' ),
		) as $index => list( $code, $message ) ) {
			self::assertSame( ProviderDiagnosticResult::PASSED, $payload['results'][ $index ]->status );
			self::assertSame( $code, $payload['results'][ $index ]->code );
			self::assertSame( $message, $payload['results'][ $index ]->message );
			self::assertSame( 'Aucune action n’est requise.', $payload['results'][ $index ]->remediation );
		}
	}

	private function service(
		?string $secrets_path = null,
		?DeploymentAttemptRepository $deployment_attempts = null,
		?Database $database = null,
		?WebhookStateStore $webhook_state = null
	): LocalTroubleshootingServiceFixture {
		return new LocalTroubleshootingServiceFixture(
			new SecretsFile( $secrets_path ?? $this->secrets_directory . '/secrets.json', array() ),
			$this->temporary_directory,
			$this->plugin_directory,
			$this->theme_directory,
			$deployment_attempts,
			null,
			$database,
			$webhook_state
		);
	}

	private function stub_database( bool $supported, ?bool $ready = null ): Database {
		$database = $this->createStub( Database::class );
		$database->method( 'is_supported' )->willReturn( $supported );
		if ( null !== $ready ) {
			$database->method( 'is_ready' )->willReturn( $ready );
		}

		return $database;
	}

	/** @param-out int $upgrades */
	private function installation_service( bool $supported, bool $ready, ?int &$upgrades = null ): LocalTroubleshootingService {
		$upgrades = 0;
		$record   = static function () use ( &$upgrades ): void {
			++$upgrades;
		};
		$database = new class( $supported, $ready, $record ) extends Database {
			/** @param Closure(): void $on_upgrade */
			public function __construct( private readonly bool $supported, private readonly bool $ready, private readonly Closure $on_upgrade ) {
				parent::__construct();
			}

			public function is_supported(): bool {
				return $this->supported;
			}

			public function is_ready(): bool {
				return $this->ready;
			}

			public function maybe_upgrade(): void {
				( $this->on_upgrade )();
			}
		};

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

	private function override_wpdb( object $wpdb ): void {
		if ( ! $this->wpdb_overridden ) {
			$this->previous_wpdb   = $GLOBALS['wpdb'] ?? null;
			$this->wpdb_overridden = true;
		}
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replace wpdb with an isolated read-only double for this test.
		$GLOBALS['wpdb'] = $wpdb;
	}

	private function restore_wpdb(): void {
		if ( ! $this->wpdb_overridden ) {
			return;
		}
		$this->wpdb_overridden = false;
		if ( null === $this->previous_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the test runner's previous database global.
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		}
	}

	/** @param array<string, string> $strings */
	private function override_translations( array $strings ): void {
		if ( ! $this->translations_overridden ) {
			$this->previous_translations   = $GLOBALS['ran_booster_admin_test_translations'] ?? null;
			$this->translations_overridden = true;
		}
		$GLOBALS['ran_booster_admin_test_translations'] = array( 'ran-booster' => $strings );
	}

	private function restore_translations(): void {
		if ( ! $this->translations_overridden ) {
			return;
		}
		$this->translations_overridden = false;
		if ( null === $this->previous_translations ) {
			unset( $GLOBALS['ran_booster_admin_test_translations'] );
		} else {
			$GLOBALS['ran_booster_admin_test_translations'] = $this->previous_translations;
		}
	}

	private function make_directory( string $directory ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		mkdir( $directory, 0700, true );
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
		$directory = $directory ?? $this->directory;
		$files     = array();
		$iterator  = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $item ) {
			if ( str_starts_with( $item->getFilename(), '.ran-booster-diagnostic-' ) ) {
				$files[] = $item->getPathname();
			}
		}

		return $files;
	}

	/** @return list<string> */
	private function marker_contents( string $directory ): array {
		$contents = array();
		$markers  = glob( $directory . '/.ran-booster-diagnostic-*' );
		foreach ( false === $markers ? array() : $markers as $marker ) {
			$contents[] = $this->read_fixture_file( $marker );
		}

		return $contents;
	}
}
