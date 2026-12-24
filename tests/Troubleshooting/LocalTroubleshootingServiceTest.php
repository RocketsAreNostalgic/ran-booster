<?php
/**
 * Unit tests for LocalTroubleshootingService local diagnostics and support-report checks.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\WebhookRejected;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\Troubleshooting\InstallationFacts;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Webhook\WebhookStateStore;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

#[CoversClass( LocalTroubleshootingService::class )]
final class LocalTroubleshootingServiceTest extends TestCase {

	private string $directory;
	private string $temporary_directory;
	private string $secrets_directory;
	private string $plugin_directory;
	private string $theme_directory;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$temporary_root = realpath( sys_get_temp_dir() );
		self::assertIsString( $temporary_root );
		$this->directory           = $temporary_root . '/ran-booster-local-diagnostics-' . bin2hex( random_bytes( 8 ) );
		$this->temporary_directory = $this->directory . '/temporary';
		$this->secrets_directory   = $this->directory . '/credentials';
		$this->plugin_directory    = $this->directory . '/plugins';
		$this->theme_directory     = $this->directory . '/themes';

		foreach ( $this->directories() as $directory ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
			mkdir( $directory, 0700, true );
		}
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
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
			array(
				ProviderDiagnosticResult::PASSED,
				ProviderDiagnosticResult::PASSED,
				ProviderDiagnosticResult::PASSED,
				ProviderDiagnosticResult::PASSED,
				ProviderDiagnosticResult::PASSED,
			),
			array_map( static fn( ProviderDiagnosticResult $result ): string => $result->status, $payload['results'] )
		);
		self::assertSame( array(), $this->marker_files() );
		self::assertSame( 1, $service->deployment_snapshot_reads );
		self::assertSame( 1, $service->worker_inspection_reads );
	}

	public function test_operational_rows_do_not_introduce_options_schedulers_or_logging(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/RAN/Troubleshooting/LocalTroubleshootingService.php' );

		self::assertIsString( $source );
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

		$payload = $service->diagnose();

		self::assertSame( 'local.deployment_attempts.unavailable', $payload['results'][3]->code );
		self::assertSame( 'local.deployment_worker.unavailable', $payload['results'][4]->code );
	}

	public function test_unresolved_attempts_and_missing_queued_wakeup_are_warnings(): void {
		$service                      = $this->service();
		$service->deployment_snapshot = array(
			'queued'             => 2,
			'running'            => 0,
			'needs_attention'    => 1,
			'earliest_queued_at' => '2026-07-19 00:00:00',
			'latest_terminal_at' => '2026-07-19 00:01:00',
		);
		$service->worker_inspection   = array(
			'status'       => 'missing',
			'scheduled_at' => null,
		);

		$payload = $service->diagnose();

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

		$payload = $service->diagnose();

		self::assertSame( 'local.deployment_attempts.retention_configuration_invalid', $payload['results'][3]->code );
		self::assertSame( ProviderDiagnosticResult::WARNING, $payload['results'][3]->status );
		self::assertStringContainsString( 'default for that setting', $payload['results'][3]->message );
		self::assertStringContainsString( '200 through 100000', $payload['results'][3]->remediation );
	}

	public function test_unavailable_worker_inspection_fails_even_when_the_queue_is_empty(): void {
		$service                    = $this->service();
		$service->worker_inspection = array(
			'status'       => 'unavailable',
			'scheduled_at' => null,
		);

		$payload = $service->diagnose();

		self::assertSame( 'local.deployment_worker.unavailable', $payload['results'][4]->code );
		self::assertSame( ProviderDiagnosticResult::FAILED, $payload['results'][4]->status );
	}

	public function test_missing_wakeup_is_healthy_while_the_worker_is_running(): void {
		$service                      = $this->service();
		$service->deployment_snapshot = array(
			'queued'             => 2,
			'running'            => 1,
			'needs_attention'    => 0,
			'earliest_queued_at' => '2026-07-19 00:00:00',
			'latest_terminal_at' => null,
		);
		$service->worker_inspection   = array(
			'status'       => 'missing',
			'scheduled_at' => null,
		);

		$payload = $service->diagnose();

		self::assertSame( 'local.deployment_worker.ready', $payload['results'][4]->code );
		self::assertSame( ProviderDiagnosticResult::PASSED, $payload['results'][4]->status );
	}

	public function test_deployment_snapshot_dependency_failure_is_isolated_to_operational_rows(): void {
		$database                           = new class() {
			public string $prefix = 'wp_';

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The fixture implementation of prepare retains the production method contract; these inputs do not affect this controlled result.
			public function prepare( string $query, mixed ...$arguments ): string {
				throw new \RuntimeException( 'token_canary' );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of query retains the production method contract; these inputs do not affect this controlled result.
			public function query( string $query ): false {
				return false;
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of get_results retains the production method contract; these inputs do not affect this controlled result.
			public function get_results( string $query ): false {
				return false;
			}

			/** @param array<string, mixed> $data */
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The fixture implementation of insert retains the production method contract; these inputs do not affect this controlled result.
			public function insert( string $table, array $data ): false {
				return false;
			}
		};
		$service                            = new LocalTroubleshootingServiceFixture(
			new SecretsFile( $this->directory . '/secrets.php', array() ),
			$this->temporary_directory,
			$this->plugin_directory,
			$this->theme_directory,
			new DeploymentAttemptRepository( $database, 'wp_ran_booster_deployment_attempts' )
		);
		$service->use_deployment_dependency = true;

		$payload = $service->diagnose();

		self::assertSame( 'local.runtime.ready', $payload['results'][0]->code );
		self::assertSame( 'local.deployment_attempts.unavailable', $payload['results'][3]->code );
		self::assertSame( 'local.deployment_worker.unavailable', $payload['results'][4]->code );
		self::assertSame( 1, $service->deployment_snapshot_reads );
	}

	public function test_multisite_stops_before_any_filesystem_work(): void {
		$service            = $this->service();
		$service->multisite = true;

		$payload = $service->diagnose();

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
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of get_results retains the production method contract; these inputs do not affect this controlled result.
			public function get_results( string $query ): array {
				throw new \LogicException( 'An old server must fail before engine or custom-table reads.' );
			}
		};
		$service    = new LocalTroubleshootingServiceFixture(
			new SecretsFile( $this->secrets_directory . '/secrets.json', array() ),
			$this->temporary_directory,
			$this->plugin_directory,
			$this->theme_directory,
			null,
			null,
			new Database( $connection )
		);

		$payload = $service->diagnose();

		self::assertTrue( $payload['partial'] );
		self::assertSame( array( 'local.runtime.ready', 'local.database.unsupported' ), $this->codes( $payload['results'] ) );
		self::assertSame( 0, $service->filesystem_reads );
		self::assertSame( 0, $service->deployment_snapshot_reads );
	}

	public function test_schema_lifecycle_failure_is_reported_without_custom_table_or_filesystem_access(): void {
		$database = $this->createStub( Database::class );
		$database->method( 'is_supported' )->willReturn( true );
		$database->method( 'is_ready' )->willReturn( false );
		$service = new LocalTroubleshootingServiceFixture(
			new SecretsFile( $this->secrets_directory . '/secrets.json', array() ),
			$this->temporary_directory,
			$this->plugin_directory,
			$this->theme_directory,
			database: $database
		);

		$payload = $service->diagnose();

		self::assertTrue( $payload['partial'] );
		self::assertSame( array( 'local.runtime.ready', 'local.database.schema_unavailable' ), $this->codes( $payload['results'] ) );
		self::assertSame( DatabaseLifecycleFailure::REQUIREMENT, $payload['results'][1]->remediation );
		self::assertSame( 0, $service->filesystem_reads );
		self::assertSame( 0, $service->deployment_snapshot_reads );
	}

	public function test_support_report_skips_journal_and_worker_inspection_and_preserves_blocked_prologues(): void {
		$service = $this->service();
		$payload = $service->diagnose_for_support_report();

		self::assertFalse( $payload['partial'] );
		self::assertSame(
			array( 'local.runtime.ready', 'local.filesystem.ready', 'local.destinations.ready' ),
			$this->codes( $payload['results'] )
		);
		self::assertSame( 0, $service->deployment_snapshot_reads );
		self::assertSame( 0, $service->worker_inspection_reads );

		$multisite            = $this->service();
		$multisite->multisite = true;
		$multisite_payload    = $multisite->diagnose_for_support_report();
		self::assertTrue( $multisite_payload['partial'] );
		self::assertSame( array( 'local.runtime.multisite_unsupported' ), $this->codes( $multisite_payload['results'] ) );
		self::assertSame( 0, $multisite->filesystem_reads );

		$unsupported_db = $this->createStub( Database::class );
		$unsupported_db->method( 'is_supported' )->willReturn( false );
		$unsupported         = new LocalTroubleshootingServiceFixture(
			new SecretsFile( $this->secrets_directory . '/secrets.json', array() ),
			$this->temporary_directory,
			$this->plugin_directory,
			$this->theme_directory,
			database: $unsupported_db
		);
		$unsupported_payload = $unsupported->diagnose_for_support_report();
		self::assertTrue( $unsupported_payload['partial'] );
		self::assertSame( array( 'local.runtime.ready', 'local.database.unsupported' ), $this->codes( $unsupported_payload['results'] ) );
		self::assertSame( 0, $unsupported->filesystem_reads );

		$unready_db = $this->createStub( Database::class );
		$unready_db->method( 'is_supported' )->willReturn( true );
		$unready_db->method( 'is_ready' )->willReturn( false );
		$unready         = new LocalTroubleshootingServiceFixture(
			new SecretsFile( $this->secrets_directory . '/secrets.json', array() ),
			$this->temporary_directory,
			$this->plugin_directory,
			$this->theme_directory,
			database: $unready_db
		);
		$unready_payload = $unready->diagnose_for_support_report();
		self::assertTrue( $unready_payload['partial'] );
		self::assertSame( array( 'local.runtime.ready', 'local.database.schema_unavailable' ), $this->codes( $unready_payload['results'] ) );
		self::assertSame( 0, $unready->filesystem_reads );
	}

	public function test_reports_an_unsupported_runtime_without_hiding_other_local_rows(): void {
		$service                    = $this->service();
		$service->wordpress_version = '6.9.9';

		$payload = $service->diagnose();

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

		$payload = $service->diagnose();

		self::assertSame( 'local.filesystem.modifications_disabled', $payload['results'][1]->code );
		self::assertSame( 2, $service->marker_opens, 'Only the plugin and theme destination probes should run.' );
	}

	public function test_reports_a_non_direct_wordpress_filesystem_method(): void {
		$service                    = $this->service();
		$service->filesystem_method = 'ftpext';

		$payload = $service->diagnose();

		self::assertSame( 'local.filesystem.direct_unavailable', $payload['results'][1]->code );
		self::assertStringContainsString( 'WordPress resolved ftpext instead of direct', $payload['results'][1]->message );
		self::assertSame( 2, $service->marker_opens, 'Only the plugin and theme destination probes should run.' );
	}

	public function test_direct_filesystem_diagnostic_distinguishes_ownership_mismatch_fallback_and_unsafe_values(): void {
		$ownership_service                            = $this->service();
		$ownership_service->filesystem_method         = 'ftpext';
		$ownership_service->plugin_ownership_mismatch = true;
		$ownership_result                             = $ownership_service->diagnose()['results'][1];

		self::assertSame( 'local.filesystem.direct_unavailable', $ownership_result->code );
		self::assertStringContainsString( 'detected ftpext; the PHP process user does not own WP_PLUGIN_DIR', $ownership_result->message );
		self::assertStringContainsString( 'Align WordPress file and WP_PLUGIN_DIR ownership with the PHP process user', $ownership_result->remediation );

		// Windows / no-posix safe fallback (ownership_mismatch = null) never claims an ownership mismatch.
		$fallback_service                            = $this->service();
		$fallback_service->filesystem_method         = 'ftpsockets';
		$fallback_service->plugin_ownership_mismatch = null;
		$fallback_result                             = $fallback_service->diagnose()['results'][1];

		self::assertSame( 'local.filesystem.direct_unavailable', $fallback_result->code );
		self::assertStringContainsString( 'WordPress resolved ftpsockets instead of direct', $fallback_result->message );
		self::assertStringNotContainsString( 'does not own WP_PLUGIN_DIR', $fallback_result->message );

		// Unsafe/secret-like method values are never echoed into diagnostic prose.
		$unsafe_service                    = $this->service();
		$unsafe_service->filesystem_method = 'ghp_secret_method_canary';
		$unsafe_result                     = $unsafe_service->diagnose()['results'][1];

		self::assertSame( 'local.filesystem.direct_unavailable', $unsafe_result->code );
		self::assertStringNotContainsString( 'ghp_secret_method_canary', $unsafe_result->message );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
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

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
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

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_file_mod_disabled_diagnostic_attributes_only_when_every_callback_is_attributable(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$mu_dir     = $this->directory . '/secret-host-root/mu-plugins';
		$plugin_dir = $this->directory . '/secret-host-root/plugins';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable reflection fixture directories.
		mkdir( $mu_dir, 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable reflection fixture directories.
		mkdir( $plugin_dir . '/audit-logger/includes', 0700, true );

		$mu_file     = $mu_dir . '/host-lockdown.php';
		$plugin_file = $plugin_dir . '/audit-logger/includes/policy.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write disposable callback fixtures for reflection attribution tests.
		file_put_contents( $mu_file, "<?php\nreturn static fn (): bool => false;\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write disposable callback fixtures for reflection attribution tests.
		file_put_contents( $plugin_file, "<?php\nreturn new class() { public function pass_through( bool \$allowed ): bool { return \$allowed; } };\n" );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress mu-plugin directory constant.
		define( 'WPMU_PLUGIN_DIR', $mu_dir );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress plugin directory constant.
		define( 'WP_PLUGIN_DIR', $plugin_dir );

		$mu_closure   = require $mu_file;
		$audit_logger = require $plugin_file;

		// Single attributable mu-plugin callback uses honest "registered by" phrasing and never leaks server paths.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Populate isolated hook table for attribution verification.
		$GLOBALS['wp_filter']                = array(
			'file_mod_allowed' => (object) array(
				'callbacks' => array(
					10 => array(
						'mu' => array( 'function' => $mu_closure ),
					),
				),
			),
		);
		$service                             = $this->service();
		$service->file_modifications_allowed = false;
		$mu_result                           = $service->diagnose()['results'][1];

		self::assertSame( 'local.filesystem.modifications_disabled', $mu_result->code );
		self::assertStringContainsString( 'file_mod_allowed filter (registered by must-use plugin host-lockdown.php)', $mu_result->message );
		self::assertStringNotContainsString( 'secret-host-root', $mu_result->message );
		self::assertStringNotContainsString( $this->directory, $mu_result->message );

		// Co-registered unattributable callback (e.g. outside plugin roots or internal function) must NEVER blame audit-logger.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Populate mixed hook table to prove innocent plugins are never blamed.
		$GLOBALS['wp_filter'] = array(
			'file_mod_allowed' => (object) array(
				'callbacks' => array(
					10 => array(
						'core_false' => array( 'function' => static fn (): bool => false ),
						'innocent'   => array( 'function' => array( $audit_logger, 'pass_through' ) ),
					),
				),
			),
		);
		$mixed_result         = $service->diagnose()['results'][1];

		self::assertSame( 'local.filesystem.modifications_disabled', $mixed_result->code );
		self::assertSame( 'WordPress file modifications are disabled by a file_mod_allowed filter.', $mixed_result->message );
		self::assertStringNotContainsString( 'audit-logger', $mixed_result->message );
	}

	public function test_rejects_a_symbolic_link_at_the_credential_sidecar_path(): void {
		$target = $this->directory . '/credential-target';
		$link   = $this->secrets_directory . '/secrets.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		file_put_contents( $target, 'credential target canary' );
		symlink( $target, $link );

		$payload = $this->service( $link )->diagnose();

		self::assertSame( 'local.filesystem.unavailable', $payload['results'][1]->code );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertSame( 'credential target canary', file_get_contents( $target ) );
	}

	public function test_resolves_an_ancestor_alias_and_uses_only_the_canonical_root(): void {
		$real_parent = $this->directory . '/real-parent';
		$link_parent = $this->directory . '/linked-parent';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		mkdir( $real_parent . '/nested', 0700, true );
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

		$payload = $service->diagnose();

		self::assertSame( 'local.filesystem.ready', $payload['results'][1]->code );
		self::assertStringStartsWith( $this->temporary_directory . '/', $service->opened_paths[0] );
		self::assertStringNotContainsString( '..', $service->opened_paths[0] );
		self::assertSame( array(), $this->marker_files( $this->temporary_directory ) );
	}

	public function test_fails_when_the_canonical_directory_is_replaced_before_open(): void {
		$service                            = $this->service();
		$service->replace_directory_on_open = $this->temporary_directory;

		$payload = $service->diagnose();

		self::assertSame( 'local.filesystem.unavailable', $payload['results'][1]->code );
		self::assertSame( array(), $this->marker_files( $this->temporary_directory ) );
	}

	public function test_exclusive_creation_rejects_a_raced_marker_name_without_removing_it(): void {
		$service = $this->service();
		$suffix  = $service->next_suffix();
		$marker  = $this->temporary_directory . '/.ran-booster-diagnostic-' . $suffix . '.pending';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		file_put_contents( $marker, 'race canary' );

		$payload = $service->diagnose();

		self::assertSame( 'local.filesystem.unavailable', $payload['results'][1]->code );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertSame( 'race canary', file_get_contents( $marker ) );
	}

	public function test_permission_failure_fails_and_cleans_the_marker(): void {
		$service                  = $this->service();
		$service->fail_permission = true;

		$payload = $service->diagnose();

		self::assertSame( 'local.filesystem.unavailable', $payload['results'][1]->code );
		self::assertSame( array(), $this->marker_files( $this->temporary_directory ) );
	}

	public function test_promotion_failure_fails_and_cleans_the_marker(): void {
		$service                 = $this->service();
		$service->fail_promotion = $this->temporary_directory;

		$payload = $service->diagnose();

		self::assertSame( 'local.filesystem.unavailable', $payload['results'][1]->code );
		self::assertSame( array(), $this->marker_files( $this->temporary_directory ) );
	}

	public function test_cleanup_failure_is_a_failed_result(): void {
		$service               = $this->service();
		$service->fail_cleanup = $this->temporary_directory;

		$payload = $service->diagnose();

		self::assertSame( 'local.filesystem.unavailable', $payload['results'][1]->code );
		self::assertNotSame( array(), $this->marker_files( $this->temporary_directory ) );
	}

	public function test_path_substitution_is_not_unlinked_during_cleanup(): void {
		$service                    = $this->service();
		$service->race_on_promotion = $this->temporary_directory;

		$payload = $service->diagnose();

		self::assertSame( 'local.filesystem.unavailable', $payload['results'][1]->code );
		self::assertContains( 'attacker replacement canary', $this->marker_contents( $this->temporary_directory ) );
	}

	public function test_destination_raced_into_place_is_not_overwritten_or_removed(): void {
		$service                   = $this->service();
		$service->race_destination = $this->temporary_directory;

		$payload = $service->diagnose();

		self::assertSame( 'local.filesystem.unavailable', $payload['results'][1]->code );
		self::assertContains( 'destination race canary', $this->marker_contents( $this->temporary_directory ) );
	}

	public function test_permission_path_substitution_does_not_change_the_symlink_target_mode(): void {
		$target = $this->directory . '/permission-target';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		file_put_contents( $target, 'permission target canary' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		chmod( $target, 0644 );

		$service                               = $this->service();
		$service->substitute_before_permission = $target;
		$payload                               = $service->diagnose();

		clearstatcache( true, $target );
		self::assertSame( 'local.filesystem.unavailable', $payload['results'][1]->code );
		self::assertSame( 0644, fileperms( $target ) & 0777 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		self::assertSame( 'permission target canary', file_get_contents( $target ) );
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		mkdir( $directory, 0700, true );

		$service                      = $this->service();
		$service->temporary_directory = $directory;
		$service->fail_promotion      = $directory;

		$payload = array_map(
			static fn( ProviderDiagnosticResult $result ): array => $result->to_array(),
			$service->diagnose()['results']
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve native JSON bytes for the isolated fixture/trace assertion without loading WordPress.
		$encoded = json_encode( $payload, JSON_THROW_ON_ERROR );

		self::assertStringNotContainsString( $secret_canary, $encoded );
		self::assertStringNotContainsString( $path_canary, $encoded );
		self::assertStringNotContainsString( $this->directory, $encoded );
		self::assertStringNotContainsString( 'Authorization:', $encoded );
	}

	public function test_installation_database_and_inventory_status_report_ordered_steps_without_running_upgrades(): void {
		$unsupported_db = new class() extends \RAN\Storage\Database {
			public int $upgrades = 0;

			public function is_supported(): bool {
				return false;
			}

			public function is_ready(): bool {
				return false;
			}

			public function maybe_upgrade(): void {
				++$this->upgrades;
			}
		};
		$unsupported    = new LocalTroubleshootingService(
			new SecretsFile( $this->secrets_directory . '/secrets.json', array() ),
			database: $unsupported_db
		);
		$db_status      = $unsupported->database_installation_status( '15.0' );
		$inv_status     = $unsupported->package_inventory_status();

		self::assertSame( 0, $unsupported_db->upgrades );
		self::assertIsArray( $db_status );
		self::assertSame( 'unsupported', $db_status['state'] );
		self::assertSame( '15.0', $db_status['schema_version'] );
		self::assertNotEmpty( $db_status['steps'] );
		self::assertStringContainsString( 'MySQL 8.0', $db_status['steps'][0] );
		self::assertIsArray( $inv_status );
		self::assertSame( 'unavailable', $inv_status['state'] );
		self::assertNotEmpty( $inv_status['steps'] );

		$unready_db = new class() extends \RAN\Storage\Database {
			public int $upgrades = 0;

			public function is_supported(): bool {
				return true;
			}

			public function is_ready(): bool {
				return false;
			}

			public function maybe_upgrade(): void {
				++$this->upgrades;
			}
		};
		$unready    = new LocalTroubleshootingService(
			new SecretsFile( $this->secrets_directory . '/secrets.json', array() ),
			database: $unready_db
		);
		$schema_row = $unready->database_installation_status( null );

		self::assertSame( 0, $unready_db->upgrades );
		self::assertIsArray( $schema_row );
		self::assertSame( 'schema_unavailable', $schema_row['state'] );
		self::assertSame( 'Unavailable', $schema_row['schema_version'] );
		self::assertNotEmpty( $schema_row['steps'] );

		$ready_db     = new class() extends \RAN\Storage\Database {
			public int $upgrades = 0;

			public function is_supported(): bool {
				return true;
			}

			public function is_ready(): bool {
				return true;
			}

			public function maybe_upgrade(): void {
				++$this->upgrades;
			}
		};
		$ready        = new LocalTroubleshootingService(
			new SecretsFile( $this->secrets_directory . '/secrets.json', array() ),
			database: $ready_db
		);
		$ready_status = $ready->database_installation_status( \RAN\Storage\Database::$booster_db_version );
		self::assertSame( 0, $ready_db->upgrades );
		self::assertIsArray( $ready_status );
		self::assertSame( 'ready', $ready_status['state'] );
		self::assertSame( array(), $ready_status['steps'] );

		$previous_wpdb = $GLOBALS['wpdb'] ?? null;
		try {
			$make_row  = static function ( string $package, string $provider = 'gh' ): object {
				return (object) array(
					'package'           => $package,
					'repository'        => 'owner/repo',
					'branch'            => 'main',
					'package_type'      => 1,
					'provider'          => $provider,
					'deployment_policy' => 'manual',
					'source'            => 'branch',
					'private'           => 0,
				);
			};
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
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replace the database global with an isolated read-only double for this test.
			$GLOBALS['wpdb'] = $wpdb_stub;

			// Invalid saved provider row must report incomplete rather than ready.
			$wpdb_stub->plugin_rows = array( $make_row( 'broken/broken.php', 'INVALID_PROVIDER' ) );
			$invalid_status         = $ready->package_inventory_status();
			self::assertIsArray( $invalid_status );
			self::assertSame( 'incomplete', $invalid_status['state'] );
			self::assertStringContainsString( '1 saved package record has invalid settings', $invalid_status['message'] );
			self::assertNotEmpty( $invalid_status['steps'] );
			self::assertSame( 0, $ready_db->upgrades );

			// More than 100 saved rows (truncated snapshot) must report incomplete, never ready with count 100.
			$many_rows = array();
			for ( $i = 1; $i <= 101; $i++ ) {
				$many_rows[] = $make_row( "pkg-{$i}/pkg-{$i}.php" );
			}
			$wpdb_stub->plugin_rows = $many_rows;
			$truncated_status       = $ready->package_inventory_status();
			self::assertIsArray( $truncated_status );
			self::assertSame( 'incomplete', $truncated_status['state'] );
			self::assertNull( $truncated_status['plugins'] );
			self::assertSame( 0, $truncated_status['themes'] );
			self::assertStringContainsString( 'more than 100 package records', $truncated_status['message'] );
			self::assertNotEmpty( $truncated_status['steps'] );
			self::assertSame( 0, $ready_db->upgrades );

			// Valid bounded rows report ready.
			$wpdb_stub->plugin_rows = array( $make_row( 'healthy/healthy.php' ) );
			$healthy_status         = $ready->package_inventory_status();
			self::assertIsArray( $healthy_status );
			self::assertSame( 'ready', $healthy_status['state'] );
			self::assertSame( 1, $healthy_status['plugins'] );
			self::assertSame( 0, $healthy_status['themes'] );
			self::assertSame( array(), $healthy_status['steps'] );
			self::assertSame( 0, $ready_db->upgrades );
		} finally {
			if ( null === $previous_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the test runner's previous database global.
				$GLOBALS['wpdb'] = $previous_wpdb;
			}
		}
	}

	public function test_zero_inode_file_identity_comparisons_are_rejected(): void {
		$reflection = new \ReflectionClass( LocalTroubleshootingService::class );

		self::assertFalse(
			\RAN\Secrets\PosixLockedFile::same_inode(
				array(
					'dev' => 42,
					'ino' => 0,
				),
				array(
					'dev' => 42,
					'ino' => 0,
				)
			)
		);
		self::assertTrue(
			\RAN\Secrets\PosixLockedFile::same_inode(
				array(
					'dev' => 42,
					'ino' => 12345,
				),
				array(
					'dev' => 42,
					'ino' => 12345,
				)
			)
		);

		$zero_inode_service = new class(
			new SecretsFile( $this->secrets_directory . '/secrets.json', array() )
		) extends LocalTroubleshootingService {
			/** @var list<string> */
			public array $inspected_paths = array();

			/** @return array<int|string, int> */
			protected function path_stat( string $path ): array {
				$this->inspected_paths[] = $path;

				return array(
					'dev'   => 42,
					'ino'   => 0,
					'mode'  => 0100600,
					'nlink' => 1,
				);
			}
		};
		$handle_matches     = $reflection->getMethod( 'handle_matches_path' );

		self::assertFalse(
			$handle_matches->invoke(
				$zero_inode_service,
				array(
					'dev'   => 42,
					'ino'   => 0,
					'mode'  => 0100600,
					'nlink' => 1,
				),
				$this->temporary_directory . '/zero-inode-marker'
			)
		);
		self::assertSame( array( $this->temporary_directory . '/zero-inode-marker' ), $zero_inode_service->inspected_paths );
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
		$service = $this->service( null, $store );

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

		// Signature missing vs mismatch guidance is clearly distinguished, and provider scoping isolates unrelated providers.
		$storage = array(
			'exists' => false,
			'value'  => array(),
		);
		$store->record_rejected( 'gh', 'signature_missing', '2026-09-03T10:00:00Z' );
		self::assertNull( $service->webhook_intake_rejection_result( 'bb' ) );
		$missing_row = $service->webhook_intake_rejection_result( 'gh' );
		self::assertInstanceOf( ProviderDiagnosticResult::class, $missing_row );
		self::assertStringContainsString( 'missing webhook signature header', $missing_row->message );
		self::assertStringContainsString( 'stripping the signature header', $missing_row->remediation );

		$store->record_rejected( 'gh', 'request_too_large', '2026-09-03T10:02:00Z' );
		$too_large_row = $service->webhook_intake_rejection_result( 'gh' );
		self::assertInstanceOf( ProviderDiagnosticResult::class, $too_large_row );
		self::assertStringContainsString( '512 KiB', $too_large_row->message );
		self::assertStringContainsString( '512 KiB', $too_large_row->remediation );
		self::assertStringContainsString( 'Reinstall', $too_large_row->remediation );
		self::assertStringContainsString( 'Git provider webhook history', $too_large_row->remediation );
		self::assertStringNotContainsString( 'Reduce webhook payload size', $too_large_row->remediation );

		$store->record_rejected( 'gh', 'signature_mismatch', '2026-09-03T10:05:00Z' );
		$mismatch_row = $service->webhook_intake_rejection_result( 'gh' );
		self::assertInstanceOf( ProviderDiagnosticResult::class, $mismatch_row );
		self::assertStringContainsString( 'did not match any saved signing secret', $mismatch_row->message );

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

	public function test_deployment_worker_reports_queue_depth_last_activity_and_wp_cron_health(): void {
		$now = 1788429600;

		// 1. Overdue ran_booster_run_deployment event age + active queue depth + last worker activity.
		$service                          = $this->service();
		$service->now                     = $now;
		$service->deployment_snapshot     = array(
			'queued'             => 3,
			'running'            => 0,
			'needs_attention'    => 0,
			'earliest_queued_at' => null,
			'latest_terminal_at' => null,
		);
		$service->worker_inspection       = array(
			'status'       => 'scheduled',
			'scheduled_at' => $now - 750,
		);
		$service->last_worker_activity_at = $now - 900;
		$service->cron_array              = array(
			$now - 750 => array(
				'ran_booster_run_deployment' => array( 'abc' => array( 'schedule' => false ) ),
			),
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
		$disabled->deployment_snapshot     = array(
			'queued'             => 2,
			'running'            => 0,
			'needs_attention'    => 0,
			'earliest_queued_at' => null,
			'latest_terminal_at' => null,
		);
		$disabled->worker_inspection       = array(
			'status'       => 'scheduled',
			'scheduled_at' => $now - 30,
		);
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
			$now + 300 => array(
				'wp_version_check' => array( 'h4' => array( 'schedule' => 'twicedaily' ) ),
			),
		);
		$worker              = $backlog->diagnose()['results'][4];
		self::assertSame( ProviderDiagnosticResult::WARNING, $worker->status );
		self::assertSame( 'local.deployment_worker.cron_backlog', $worker->code );
		self::assertStringContainsString( '2 overdue non-Booster WP-Cron tasks (including wp_maybe_auto_update)', $worker->message );
		self::assertStringContainsString( 'WordPress automatic updates', $worker->remediation );

		$backlog->cron_array = array(
			$now - 360 => array(
				'wp_version_check' => array( 'h4' => array( 'schedule' => 'twicedaily' ) ),
			),
		);
		$version_check_row   = $backlog->diagnose()['results'][4];
		self::assertSame( ProviderDiagnosticResult::WARNING, $version_check_row->status );
		self::assertSame( 'local.deployment_worker.cron_backlog', $version_check_row->code );
		self::assertStringContainsString( '1 overdue non-Booster WP-Cron task (including wp_version_check, which triggers wp_maybe_auto_update)', $version_check_row->message );

		// 5. >25 queued backlog does not hide a recent worker finish (both repository pagination and direct $wpdb aggregate).
		$attempt_db   = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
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
		$real_attempts                            = new LocalTroubleshootingServiceFixture( new SecretsFile( $this->secrets_directory . '/secrets.json', array() ), $this->temporary_directory, $this->plugin_directory, $this->theme_directory, new DeploymentAttemptRepository( $attempt_db, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) ) );
		$real_attempts->use_deployment_dependency = true;
		$real_attempts->disable_wp_cron           = true;
		$real_attempts->now                       = $now;
		$real_attempts->worker_inspection         = array(
			'status'       => 'scheduled',
			'scheduled_at' => $now - 10,
		);
		$worker                                   = $real_attempts->diagnose()['results'][4];
		self::assertSame( 'local.deployment_worker.ready', $worker->code );
		self::assertStringContainsString( '30 queued, 0 running; last worker activity 2026-09-03T09:55:15Z', $worker->message );
		self::assertStringNotContainsString( '09:59:30', $worker->message );

		$previous_wpdb = $GLOBALS['wpdb'] ?? null;
		try {
			$wpdb_stub = new class() {
				public string $prefix     = 'wp_';
				public string $last_error = '';
				public string $last_query = '';

				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- Isolated wpdb double retains prepare signature.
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
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replace wpdb with an isolated read-only double for this aggregate query assertion.
			$GLOBALS['wpdb'] = $wpdb_stub;
			$direct_worker   = $real_attempts->diagnose()['results'][4];
			self::assertSame( 'local.deployment_worker.ready', $direct_worker->code );
			self::assertStringContainsString( 'last worker activity 2026-09-03T09:58:00Z', $direct_worker->message );
			self::assertStringContainsString( 'wp_ran_booster_deployment_attempts', $wpdb_stub->last_query );
		} finally {
			if ( null === $previous_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the test runner's previous database global.
				$GLOBALS['wpdb'] = $previous_wpdb;
			}
		}
		// 6. Recorded last worker wake-up timestamp satisfies recent-tick visibility even with empty attempts history.
		$empty_attempts_db                      = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$wakeup_only                            = new LocalTroubleshootingServiceFixture(
			new SecretsFile( $this->secrets_directory . '/secrets.json', array() ),
			$this->temporary_directory,
			$this->plugin_directory,
			$this->theme_directory,
			new DeploymentAttemptRepository( $empty_attempts_db, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) )
		);
		$wakeup_only->use_deployment_dependency = true;
		$wakeup_only->disable_wp_cron           = true;
		$wakeup_only->now                       = $now;
		$wakeup_only->last_worker_wakeup_at     = $now - 120;
		$wakeup_only->worker_inspection         = array(
			'status'       => 'scheduled',
			'scheduled_at' => $now - 30,
		);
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
			'cURL error 28: Operation timed out after 3001ms on /var/www/site' => 'wp-cron.php loopback timed out',
			'cURL error 60: SSL certificate problem for internal.host ghp_tls_canary' => 'wp-cron.php loopback failed with a TLS transport error',
			'cURL error 6: Could not resolve host: internal.secret.local' => 'wp-cron.php loopback failed with a DNS transport error',
			'cURL error 7: Failed to connect to 127.0.0.1 port 443' => 'wp-cron.php loopback failed with a connection error',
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
		$previous_translations = $GLOBALS['ran_booster_admin_test_translations'] ?? null;
		try {
			$GLOBALS['ran_booster_admin_test_translations'] = array(
				'ran-booster' => array(
					'WordPress temporary storage and the credential-file location support secure local writes.' => 'Der temporäre WordPress-Speicher und die WordPress-Zugangsdatendatei unterstützen sichere lokale Schreibvorgänge.',
					'The sequential worker state is available (%s)' => 'Die Bereitstellungswarteschlange ist verfügbar (%s)',
					'No action is required.' => 'Keine Maßnahme erforderlich.',
				),
			);

			$payload = $this->service()->diagnose();

			self::assertFalse( $payload['partial'] );
			self::assertCount( 5, $payload['results'] );

			// Rejected filesystem translation must still pass (never false-fail into local.filesystem.unavailable) and fall back to the safe constant.
			$filesystem = $payload['results'][1];
			self::assertSame( ProviderDiagnosticResult::PASSED, $filesystem->status );
			self::assertSame( 'local.filesystem.ready', $filesystem->code );
			self::assertSame( 'Diagnostic result available.', $filesystem->message );
			self::assertSame( 'Keine Maßnahme erforderlich.', $filesystem->remediation );

			// Rejected worker translation must not throw InvalidArgumentException and must fall back to the safe constant.
			$worker = $payload['results'][4];
			self::assertSame( ProviderDiagnosticResult::PASSED, $worker->status );
			self::assertSame( 'local.deployment_worker.ready', $worker->code );
			self::assertSame( 'Diagnostic result available.', $worker->message );
			self::assertSame( 'Keine Maßnahme erforderlich.', $worker->remediation );

			// Rejected remediation translation falls back to the safe remediation constant without failing the check.
			$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['No action is required.'] = 'Überprüfen Sie die Bereitstellungswarteschlange.';
			$remediation_payload = $this->service()->diagnose();
			self::assertSame( ProviderDiagnosticResult::PASSED, $remediation_payload['results'][1]->status );
			self::assertSame( 'Review Troubleshooting and run diagnostics again.', $remediation_payload['results'][1]->remediation );
		} finally {
			if ( null === $previous_translations ) {
				unset( $GLOBALS['ran_booster_admin_test_translations'] );
			} else {
				$GLOBALS['ran_booster_admin_test_translations'] = $previous_translations;
			}
		}
	}

	public function test_printable_utf8_translations_with_accents_pass_through_unchanged(): void {
		$previous_translations = $GLOBALS['ran_booster_admin_test_translations'] ?? null;
		try {
			$GLOBALS['ran_booster_admin_test_translations'] = array(
				'ran-booster' => array(
					'WordPress temporary storage and the credential-file location support secure local writes.' => 'Le stockage temporaire WordPress et l’emplacement des identifiants prennent en charge les écritures locales sécurisées.',
					'The sequential worker state is available (%s)' => 'L’état du processus séquentiel est disponible (%s)',
					'%1$d queued, %2$d running' => '%1$d en attente, %2$d en cours',
					'No action is required.'    => 'Aucune action n’est requise.',
				),
			);

			$payload = $this->service()->diagnose();

			self::assertSame( ProviderDiagnosticResult::PASSED, $payload['results'][1]->status );
			self::assertSame( 'local.filesystem.ready', $payload['results'][1]->code );
			self::assertSame(
				'Le stockage temporaire WordPress et l’emplacement des identifiants prennent en charge les écritures locales sécurisées.',
				$payload['results'][1]->message
			);
			self::assertSame( 'Aucune action n’est requise.', $payload['results'][1]->remediation );

			self::assertSame( ProviderDiagnosticResult::PASSED, $payload['results'][4]->status );
			self::assertSame( 'local.deployment_worker.ready', $payload['results'][4]->code );
			self::assertSame(
				'L’état du processus séquentiel est disponible (0 en attente, 0 en cours).',
				$payload['results'][4]->message
			);
			self::assertSame( 'Aucune action n’est requise.', $payload['results'][4]->remediation );
		} finally {
			if ( null === $previous_translations ) {
				unset( $GLOBALS['ran_booster_admin_test_translations'] );
			} else {
				$GLOBALS['ran_booster_admin_test_translations'] = $previous_translations;
			}
		}
	}

	/** @return list<string> */
	private function directories(): array {
		return array(
			$this->temporary_directory,
			$this->secrets_directory,
			$this->plugin_directory,
			$this->theme_directory,
		);
	}

	private function service( ?string $secrets_path = null, ?WebhookStateStore $webhook_state = null ): LocalTroubleshootingServiceFixture {
		return new LocalTroubleshootingServiceFixture(
			new SecretsFile( $secrets_path ?? $this->secrets_directory . '/secrets.json', array() ),
			$this->temporary_directory,
			$this->plugin_directory,
			$this->theme_directory,
			null,
			null,
			null,
			$webhook_state
		);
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
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
			$contents[] = (string) file_get_contents( $marker );
		}

		return $contents;
	}
}
