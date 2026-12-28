<?php
/**
 * Reproduction and contract tests for deferring Branch updater lock release until shutdown backup restore (#1839).
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

require_once __DIR__ . '/AttemptRepositoryDatabase.php';

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\{After, Before, PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\Deployment\{
	AdmittedBranchHostAdapter,
	DeploymentAttempt,
	DeploymentAttemptRepository,
	DeploymentCoordinator,
	DeploymentOutcome,
	DeploymentPolicy,
	DeploymentRequest,
	DeploymentState,
	WordPressWorkerWakeup
};
use RAN\{ManagedRepository, Plugin};
use RAN\RepositoryProvider\{
	ArchiveRequest,
	PreparedArchive as ProviderPreparedArchive,
	ProviderCode,
	ProviderMetadata,
	ProviderRegistry,
	RepositoryDescriptor,
	RepositoryLookupRequest,
	RepositoryProvider
};
use RAN\Storage\{Database, PluginNotFound, PluginRepository, RepositorySourceGuard, ThemeRepository};
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\Support\{AssertsExceptions, CapturesBoosterLog};
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Runtime\{BranchFailure, FailureReason};
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;
use ZipArchive;

/**
 * Verifies Branch deployments hold `auto_updater.lock` until `shutdown` at `PHP_INT_MAX - 1`
 * whenever a mid-install `WP_Error` leaves a WordPress temporary backup pending restore.
 */
final class BranchUpdaterShutdownLockTest extends TestCase {
	use AssertsExceptions;
	use CapturesBoosterLog;

	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;
	private PluginRepository $plugins;
	private ThemeRepository $themes;
	/** @var array<string, Plugin> */
	private array $plugin_records = array();
	/** @var array<string, bool> */
	private array $unreadable_plugins = array();
	private string $temp_root;
	private int $random_byte = 1;

	#[Before]
	protected function prepare_fixture(): void {
		require_once __DIR__ . '/BranchUpdaterShutdownLockWordPressFunctions.php';

		$this->temp_root = sys_get_temp_dir() . '/ran-booster-shutdown-lock-' . bin2hex( random_bytes( 8 ) );
		$this->ensure_dir( $this->temp_root );
		foreach ( array( ABSPATH . 'wp-admin/includes', WP_CONTENT_DIR, WP_PLUGIN_DIR ) as $directory ) {
			$this->ensure_dir( $directory );
		}
		if ( str_contains( ABSPATH, 'ran-booster-branch-shutdown-lock-' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Empty wp-admin/includes/file.php stub for preflight require_once.
			file_put_contents( ABSPATH . 'wp-admin/includes/file.php', "<?php\n" );
		}

		$this->themes = $this->createStub( ThemeRepository::class );
		$this->reset_scenario_state();
	}

	#[After]
	protected function clean_fixture(): void {
		$this->stop_log_capture();
		WordPressUpdaterLock::clear_retained_lock();
		WordPressUpdaterLock::take_refusal();
		unset(
			$GLOBALS['wpdb'],
			$GLOBALS['wp_filter'],
			$GLOBALS['wp_actions'],
			$GLOBALS['wp_current_filter'],
			$GLOBALS['ran_booster_branch_shutdown_doing_cron'],
			$GLOBALS['ran_booster_branch_shutdown_temp_dir'],
			$GLOBALS['ran_booster_branch_shutdown_archives']
		);
		$this->remove_tree( $this->temp_root );
		foreach ( array( ABSPATH, WP_CONTENT_DIR, WP_PLUGIN_DIR ) as $path ) {
			if ( str_contains( $path, 'ran-booster-branch-shutdown-lock-' ) ) {
				$this->remove_tree( rtrim( $path, '/\\' ) );
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_adapter_lock_lifecycle_deferral_throw_cleanup_and_failed_restore_retention(): void {
		// 1. Mid-install temp-backup WP_Error holds lock until shutdown:PHP_INT_MAX-1 and cleans up the observer hook.
		$lock    = new WordPressUpdaterLock();
		$adapter = $this->adapter( $this->running_update( 'example' ), $lock );
		$events  = array();

		$result = $adapter->with_lock(
			function () use ( &$events, $lock ): string {
				$this->fire_copy_failed( $this->plugin_hook_extra( 'example/example.php', $this->plugin_temp_backup( 'example' ) ) );
				\add_action(
					'shutdown',
					static function () use ( &$events, $lock ): void {
						$events[] = 'restore_temp_backup:locked=' . ( $lock->is_occupied() ? 'yes' : 'no' );
					},
					10,
					0
				);

				return DeploymentOutcome::CODE_RESTORATION_UNCERTAIN;
			}
		);

		self::assertSame( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN, $result );
		$this->assert_lock_deferred_to_shutdown( $lock );

		$this->fire_shutdown();
		self::assertSame( array( 'restore_temp_backup:locked=yes' ), $events );
		self::assertFalse( $lock->is_occupied() );

		// 2. Observer hook is cleaned up when the locked operation throws, both before and after a temp-backup WP_Error.
		$this->reset_scenario_state();
		$lock    = new WordPressUpdaterLock();
		$adapter = $this->adapter( $this->running_update( 'example' ), $lock );

		self::assert_throws(
			RuntimeException::class,
			function () use ( $adapter ): void {
				$adapter->with_lock(
					function (): void {
						self::assertTrue( $this->has_registered_hook( 'upgrader_install_package_result', PHP_INT_MAX ) );
						throw new RuntimeException( 'boom before temp backup' );
					}
				);
			},
			expected_message: 'boom before temp backup'
		);
		$this->assert_lock_released_cleanly( $lock );

		self::assert_throws(
			RuntimeException::class,
			function () use ( $adapter ): void {
				$adapter->with_lock(
					function (): void {
						$this->fire_copy_failed();
						throw new RuntimeException( 'boom after temp backup' );
					}
				);
			},
			expected_message: 'boom after temp backup'
		);
		$this->assert_lock_deferred_to_shutdown( $lock );

		$this->fire_shutdown();
		self::assertFalse( $lock->is_occupied() );

		// 3. Temp-backup failure while already executing inside shutdown releases the lock immediately.
		$this->reset_scenario_state();
		$lock    = new WordPressUpdaterLock();
		$adapter = $this->adapter( $this->running_update( 'example' ), $lock );

		$GLOBALS['wp_current_filter'][] = 'shutdown'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate executing inside shutdown.
		try {
			$result = $adapter->with_lock(
				function (): string {
					$this->fire_copy_failed();

					return DeploymentOutcome::CODE_RESTORATION_UNCERTAIN;
				}
			);
		} finally {
			array_pop( $GLOBALS['wp_current_filter'] );
		}
		self::assertSame( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN, $result );
		$this->assert_lock_released_cleanly( $lock );

		// 4. Deferred shutdown release swallows an externally replaced lock without breaking later shutdown listeners.
		$this->reset_scenario_state();
		$lock    = new WordPressUpdaterLock();
		$adapter = $this->adapter( $this->running_update( 'example' ), $lock );

		$adapter->with_lock(
			function (): string {
				$this->fire_copy_failed();

				return DeploymentOutcome::CODE_RESTORATION_UNCERTAIN;
			}
		);
		$this->assert_lock_deferred_to_shutdown( $lock );
		$this->database->option_rows['auto_updater.lock'] = '1999999999';

		$after_ran = false;
		\add_action(
			'shutdown',
			static function () use ( &$after_ran ): void {
				$after_ran = true;
			},
			PHP_INT_MAX,
			0
		);
		$this->fire_shutdown();
		self::assertTrue( $after_ran );
		self::assertSame( '1999999999', $this->database->option_rows['auto_updater.lock'] );

		// 5. Synchronous retain_lock() and missing restored target on shutdown both retain lock and attempt owner.
		$this->reset_scenario_state();
		$lock    = new WordPressUpdaterLock();
		$attempt = $this->running_update( 'example' );
		$adapter = $this->adapter( $attempt, $lock );

		$result = $adapter->with_lock(
			static function (): string {
				WordPressUpdaterLock::retain_lock();

				return DeploymentOutcome::CODE_RESTORATION_UNCERTAIN;
			}
		);
		self::assertSame( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN, $result );
		self::assertTrue( $lock->is_occupied() );
		self::assertNotNull( $lock->recorded_attempt_owner( $attempt->get_id() ) );
		self::assertFalse( $this->has_registered_hook( 'shutdown', PHP_INT_MAX - 1 ) );

		$held_token = $lock->current_token();
		self::assertIsString( $held_token );
		self::assertTrue( $lock->release( $held_token ) );
		self::assertFalse( $lock->is_occupied() );

		$plugin_dir = WP_PLUGIN_DIR . '/second';
		$this->ensure_dir( $plugin_dir );
		$attempt2 = $this->running_update( 'second' );
		$adapter2 = $this->adapter( $attempt2, $lock );

		$adapter2->with_lock(
			function () use ( $plugin_dir ): string {
				$this->remove_tree( $plugin_dir );
				$this->fire_copy_failed( $this->plugin_hook_extra( 'second/second.php', $this->plugin_temp_backup( 'second' ) ) );

				return DeploymentOutcome::CODE_RESTORATION_UNCERTAIN;
			}
		);

		$this->assert_lock_deferred_to_shutdown( $lock );
		$this->fire_shutdown();
		self::assertTrue( $lock->is_occupied() );
		self::assertNotNull( $lock->recorded_attempt_owner( $attempt2->get_id() ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_coordinator_deployments_defer_lock_only_for_temp_backup_errors_and_release_otherwise(): void {
		// 1. Mid-install WP_Error with temp_backup holds lock until shutdown, blocks contending attempt, and is replay-idempotent.
		$events      = array();
		$lock        = new WordPressUpdaterLock();
		$coordinator = $this->coordinator_for(
			$lock,
			function ( string $plugin_file ) use ( &$events, $lock ): mixed {
				unset( $plugin_file );
				$events[]                                        = 'executor:first';
				$this->unreadable_plugins['example/example.php'] = true;

				$result = $this->fire_copy_failed( $this->plugin_hook_extra( 'example/example.php', $this->plugin_temp_backup( 'example' ) ) );

				// Mirror WP_Upgrader::run() scheduling restore at 10 and delete at 100 on shutdown.
				foreach ( array(
					10          => 'shutdown:10:restore_temp_backup',
					100         => 'shutdown:100:delete_temp_backup',
					PHP_INT_MAX => 'shutdown:max:after_lock',
				) as $priority => $label ) {
					\add_action(
						'shutdown',
						static function () use ( &$events, $lock, $label ): void {
							$events[] = $label . ':locked=' . ( $lock->is_occupied() ? 'yes' : 'no' );
						},
						$priority,
						0
					);
				}

				return $result;
			}
		);
		$first       = $this->queued_update( 'example' );
		$second      = $this->queued_update( 'second' );

		$outcome = $this->claim_and_execute( $coordinator, $first );
		self::assertSame( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN, $outcome->get_code() );
		self::assertSame( DeploymentState::NEEDS_ATTENTION, $outcome->get_state() );
		self::assertSame( DeploymentState::QUEUED, $this->attempts->find_exact( $second->get_id() )?->get_state() );
		self::assertNotNull( $lock->recorded_attempt_owner( $first->get_id() ) );
		$this->assert_lock_deferred_to_shutdown( $lock );

		$second_outcome = $this->claim_and_execute( $coordinator, $second );
		self::assertSame( DeploymentOutcome::CODE_LOCK_UNAVAILABLE, $second_outcome->get_code() );
		self::assertSame( array( 'executor:first' ), $events );
		self::assertTrue( $lock->is_occupied() );
		self::assertNotNull( $lock->recorded_attempt_owner( $first->get_id() ) );

		$this->fire_shutdown();
		self::assertSame(
			array(
				'executor:first',
				'shutdown:10:restore_temp_backup:locked=yes',
				'shutdown:100:delete_temp_backup:locked=yes',
				'shutdown:max:after_lock:locked=no',
			),
			$events
		);
		self::assertFalse( $lock->is_occupied() );
		self::assertNull( $lock->recorded_owner() );

		$count_deletes         = fn (): int => count( array_filter( $this->database->queries, static fn ( string $query ): bool => str_contains( $query, 'DELETE FROM' ) ) );
		$deletes_before_replay = $count_deletes();
		$this->fire_shutdown();
		self::assertSame( $deletes_before_replay, $count_deletes() );

		// 2. Normal success releases lock immediately across consecutive deployments.
		$this->reset_scenario_state();
		$lock        = new WordPressUpdaterLock();
		$coordinator = $this->coordinator_for(
			$lock,
			function ( string $plugin_file ): bool {
				$slug       = dirname( $plugin_file );
				$hook_extra = $this->plugin_hook_extra( $plugin_file, $this->plugin_temp_backup( $slug ) );
				$this->fire_install_package_result(
					array(
						'source'             => '/tmp/src',
						'source_files'       => array( $slug . '.php' ),
						'destination'        => WP_PLUGIN_DIR . '/' . $slug,
						'destination_name'   => $slug,
						'local_destination'  => WP_PLUGIN_DIR,
						'remote_destination' => WP_PLUGIN_DIR . '/' . $slug,
						'clear_destination'  => true,
					),
					$hook_extra
				);

				return $this->complete_plugin_update( $plugin_file, $hook_extra );
			}
		);

		$first  = $this->queued_update( 'example' );
		$second = $this->queued_update( 'second' );
		foreach ( array( $first, $second ) as $queued ) {
			self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $this->claim_and_execute( $coordinator, $queued )->get_code() );
			$this->assert_lock_released_cleanly( $lock );
		}

		// 3. Non-backup failure (empty temp_backup) releases lock immediately so the next attempt succeeds.
		$this->reset_scenario_state();
		$lock        = new WordPressUpdaterLock();
		$coordinator = $this->coordinator_for(
			$lock,
			function ( string $plugin_file ): mixed {
				if ( 'example/example.php' === $plugin_file ) {
					return $this->fire_install_package_result(
						new \WP_Error( 'mkdir_failed', 'Could not create directory.' ),
						$this->plugin_hook_extra( $plugin_file, array() )
					);
				}

				return $this->complete_plugin_update( $plugin_file, $this->plugin_hook_extra( $plugin_file ) );
			}
		);

		$first  = $this->queued_update( 'example' );
		$second = $this->queued_update( 'second' );
		self::assertSame( DeploymentOutcome::CODE_UPGRADER_FAILED, $this->claim_and_execute( $coordinator, $first )->get_code() );
		$this->assert_lock_released_cleanly( $lock );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $this->claim_and_execute( $coordinator, $second )->get_code() );
		$this->assert_lock_released_cleanly( $lock );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_fatal_shutdown_recovery_and_secret_free_boundary_logging(): void {
		$lock = new WordPressUpdaterLock();

		// 1. Fatal shutdown retains lock when target directory is missing (moved to temp backup before fatal).
		$missing_dir = WP_PLUGIN_DIR . '/fatal-missing';
		$this->ensure_dir( $missing_dir );
		$this->adapter( $this->running_update( 'fatal-missing' ), $lock )
			->with_lock(
				function () use ( $missing_dir, $lock ): void {
					$this->remove_tree( $missing_dir );
					$this->fire_shutdown();
					self::assertTrue( $lock->is_occupied(), 'Fatal shutdown must retain lock when the target directory is missing.' );
				}
			);
		self::assertFalse( $lock->is_occupied() );

		// 2. Fatal shutdown retains lock while upgrade-temp-backup survives, even when target directory exists.
		$this->ensure_dir( WP_PLUGIN_DIR . '/fatal-backup' );
		$this->ensure_dir( WP_CONTENT_DIR . '/upgrade-temp-backup/plugins/fatal-backup' );
		$this->adapter( $this->running_update( 'fatal-backup' ), $lock )
			->with_lock(
				function () use ( $lock ): void {
					$this->fire_shutdown();
					self::assertTrue( $lock->is_occupied(), 'Fatal shutdown must retain lock while upgrade-temp-backup survives.' );
				}
			);
		self::assertFalse( $lock->is_occupied() );

		// 3. Fatal shutdown releases lock when target is intact and no surviving backup remains.
		$this->ensure_dir( WP_PLUGIN_DIR . '/fatal-clean' );
		$clean_adapter = $this->adapter( $this->running_update( 'fatal-clean' ), $lock );
		$caught        = self::assert_throws(
			BranchFailure::class,
			function () use ( $clean_adapter, $lock ): void {
				$clean_adapter->with_lock(
					function () use ( $lock ): void {
						$this->fire_shutdown();
						self::assertFalse( $lock->is_occupied(), 'Fatal shutdown should release lock when target is intact and no backup remains.' );
					}
				);
			}
		);
		self::assertSame( FailureReason::LOCK_RELEASE, $caught->reason );

		// 4. Fatal shutdown retains lock and logs lock_retained when retain_lock() was signaled, even with intact target and no backup.
		$this->start_log_capture();
		try {
			$this->ensure_dir( WP_PLUGIN_DIR . '/fatal-retained' );
			$this->adapter( $this->running_update( 'fatal-retained' ), $lock )
				->with_lock(
					function () use ( $lock ): void {
						WordPressUpdaterLock::retain_lock();
						$this->fire_shutdown();
						self::assertTrue( $lock->is_occupied(), 'Fatal shutdown must retain lock when retain_lock() was signaled.' );
					}
				);
			self::assertFalse( $lock->is_occupied() );
			self::assertStringContainsString( '"outcome_code":"lock_retained"', implode( "\n", $this->captured_log_lines() ) );
		} finally {
			$this->stop_log_capture();
		}

		// 5. Boundary logging brackets lock, file swap, WP_Error, deferred restore, contention, and baseline drift without leaking secrets.
		$this->reset_scenario_state();
		$this->start_log_capture();
		try {
			$lock        = new WordPressUpdaterLock();
			$coordinator = $this->coordinator_for(
				$lock,
				function ( string $plugin_file ): mixed {
					if ( 'example/example.php' === $plugin_file ) {
						$this->unreadable_plugins['example/example.php'] = true;

						return $this->fire_install_package_result(
							new \WP_Error( 'copy_failed', 'ghp_secret_upgrader_canary_1234567890 /var/www/secret/path' ),
							$this->plugin_hook_extra( $plugin_file, $this->plugin_temp_backup( 'example' ) )
						);
					}

					return $this->complete_plugin_update( $plugin_file, $this->plugin_hook_extra( $plugin_file ) );
				}
			);
			$first       = $this->queued_update( 'example' );
			$second      = $this->queued_update( 'second' );

			self::assertSame( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN, $this->claim_and_execute( $coordinator, $first )->get_code() );
			self::assertSame( DeploymentOutcome::CODE_LOCK_UNAVAILABLE, $this->claim_and_execute( $coordinator, $second )->get_code() );

			$this->fire_shutdown();
			$third = $this->queued_update( 'second' );
			self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $this->claim_and_execute( $coordinator, $third )->get_code() );

			// Hostile WP_Error codes are dropped and baseline drift logs baseline_changed.
			$drift_adapter = $this->adapter( $this->running_update( 'second' ), $lock );
			$drift_adapter->read_target( 'locked' );
			$drift_adapter->with_lock(
				function (): string {
					$this->fire_install_package_result(
						new \WP_Error( 'ghp_secret_code_1234567890abcdef1234567890', 'ghp_secret_msg_canary_0000' ),
						$this->plugin_hook_extra( 'second/second.php' )
					);

					return DeploymentOutcome::CODE_UPGRADER_FAILED;
				}
			);
			$this->upgrade_plugin( 'second/second.php', '2.1.0' );
			self::assertNotNull( $drift_adapter->read_target( 'restored' ) );

			$joined = implode( "\n", $this->captured_log_lines() );
			foreach ( array(
				'branch update lock acquired',
				'"correlation_id":"' . $first->get_correlation_id() . '"',
				'branch update file-swap handoff',
				'branch update upgrader returned error',
				'"outcome_code":"upgrader_failed_restore_pending"',
				'"source_code":"copy_failed"',
				'branch update file-swap failed',
				'"branch_reason":"baseline_unreadable"',
				'branch update post-swap baseline unreadable',
				'branch update lock release deferred for backup restore',
				'"outcome_code":"shutdown_restore_deferred"',
				'branch update lock acquisition refused',
				'"branch_reason":"lock_held"',
				'branch update deferred lock released',
				'branch update file-swap completed',
				'"outcome_code":"swap_succeeded"',
				'branch update lock released',
				'branch update post-swap baseline changed',
				'"branch_reason":"baseline_changed"',
			) as $expected ) {
				self::assertStringContainsString( $expected, $joined );
			}
			foreach ( array(
				'ghp_secret_upgrader_canary',
				'/var/www/secret/path',
				'ghp_secret_code_',
				'ghp_secret_msg_canary',
			) as $forbidden ) {
				self::assertStringNotContainsString( $forbidden, $joined );
			}
		} finally {
			$this->stop_log_capture();
		}
	}

	private function reset_scenario_state(): void {
		WordPressUpdaterLock::clear_retained_lock();
		WordPressUpdaterLock::take_refusal();
		$this->random_byte = 1;
		$this->database    = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated separate-process test owns the database and hook doubles.
		$GLOBALS['wpdb']                                   = $this->database;
		$GLOBALS['wp_filter']                              = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Separate-process WordPress hook table.
		$GLOBALS['wp_actions']                             = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Separate-process WordPress action counter.
		$GLOBALS['wp_current_filter']                      = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Separate-process WordPress filter stack.
		$GLOBALS['ran_booster_branch_shutdown_doing_cron'] = true;
		$GLOBALS['ran_booster_branch_shutdown_temp_dir']   = $this->temp_root;
		unset( $GLOBALS['ran_booster_branch_shutdown_archives'] );

		$this->attempts = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-12-13 12:00:00 UTC' ),
			function ( int $length ): string {
				return str_repeat( chr( $this->random_byte++ ), $length );
			},
			$this->createStub( Database::class )
		);

		$this->plugin_records     = array(
			'example/example.php' => $this->plugin( 'example' ),
			'second/second.php'   => $this->plugin( 'second' ),
		);
		$this->unreadable_plugins = array();
		$this->plugins            = $this->plugin_repository();

		if ( str_contains( WP_CONTENT_DIR, 'ran-booster-branch-shutdown-lock-' ) ) {
			$this->remove_tree( WP_CONTENT_DIR . '/upgrade-temp-backup' );
		}
		if ( str_contains( WP_PLUGIN_DIR, 'ran-booster-branch-shutdown-lock-' ) ) {
			$this->remove_tree( WP_PLUGIN_DIR );
			$this->ensure_dir( WP_PLUGIN_DIR );
		}
	}

	private function assert_lock_released_cleanly( WordPressUpdaterLock $lock ): void {
		self::assertFalse( $lock->is_occupied() );
		self::assertFalse( $this->has_registered_hook( 'upgrader_install_package_result' ) );
		self::assertFalse( $this->has_registered_hook( 'shutdown' ) );
	}

	private function assert_lock_deferred_to_shutdown( WordPressUpdaterLock $lock ): void {
		self::assertTrue( $lock->is_occupied(), 'auto_updater.lock must remain held until shutdown finishes restoring the temp backup.' );
		self::assertFalse( $this->has_registered_hook( 'upgrader_install_package_result' ) );
		self::assertTrue( $this->has_registered_hook( 'shutdown', PHP_INT_MAX - 1 ) );
	}

	private function claim_and_execute( DeploymentCoordinator $coordinator, DeploymentAttempt $expected ): DeploymentOutcome {
		$claimed = $this->attempts->claim_next();
		self::assertNotNull( $claimed );
		self::assertSame( $expected->get_id(), $claimed->get_id() );

		return $coordinator->execute_claimed( $claimed );
	}

	/** @param array<string, mixed> $hook_extra */
	private function complete_plugin_update( string $plugin_file, array $hook_extra ): bool {
		$this->upgrade_plugin( $plugin_file, '2.0.0' );
		$this->fire_upgrader_complete( $hook_extra );

		return true;
	}

	/**
	 * @param array<string, mixed>|null $temp_backup
	 * @return array<string, mixed>
	 */
	private function plugin_hook_extra( string $plugin_file, ?array $temp_backup = null ): array {
		$extra = array(
			'plugin' => $plugin_file,
			'type'   => 'plugin',
			'action' => 'update',
		);
		if ( null !== $temp_backup ) {
			$extra['temp_backup'] = $temp_backup;
		}

		return $extra;
	}

	/** @return array{slug:string,src:string,dir:string} */
	private function plugin_temp_backup( string $slug ): array {
		return array(
			'slug' => $slug,
			'src'  => WP_PLUGIN_DIR,
			'dir'  => 'plugins',
		);
	}

	/** @param array<string, mixed>|null $hook_extra */
	private function fire_copy_failed( ?array $hook_extra = null ): mixed {
		return $this->fire_install_package_result(
			new \WP_Error( 'copy_failed', 'Could not copy file.' ),
			$hook_extra ?? array(
				'temp_backup' => array(
					'slug' => 'example',
					'dir'  => 'plugins',
				),
			)
		);
	}

	/** @param array<string, mixed> $hook_extra */
	private function fire_install_package_result( mixed $result, array $hook_extra ): mixed {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Simulate WordPress Core's upgrader_install_package_result filter.
		return \apply_filters( 'upgrader_install_package_result', $result, $hook_extra );
	}

	/** @param array<string, mixed> $hook_extra */
	private function fire_upgrader_complete( array $hook_extra ): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Simulate WordPress Core's upgrader_process_complete action.
		\do_action( 'upgrader_process_complete', new \stdClass(), $hook_extra );
	}

	private function has_registered_hook( string $hook, ?int $priority = null ): bool {
		$wp_hook = $GLOBALS['wp_filter'][ $hook ] ?? null;
		if ( ! $wp_hook instanceof \WP_Hook || array() === $wp_hook->callbacks ) {
			return false;
		}

		return null === $priority ? true : array() !== ( $wp_hook->callbacks[ $priority ] ?? array() );
	}

	private function fire_shutdown(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Simulate WordPress Core's shutdown action.
		\do_action( 'shutdown' );
	}

	private function plugin_repository(): PluginRepository {
		return new class( $this->plugin_records, $this->unreadable_plugins ) extends PluginRepository {
			/**
			 * @param array<string, Plugin> $plugins
			 * @param array<string, bool>   $unreadable
			 */
			public function __construct(
				private array &$plugins,
				private array &$unreadable
			) {
			}

			public function booster_plugin_from_file( mixed $file ): Plugin {
				if ( ! is_string( $file ) || true === ( $this->unreadable[ $file ] ?? false ) || ! isset( $this->plugins[ $file ] ) ) {
					throw new PluginNotFound( 'Plugin not found.' );
				}

				return $this->plugins[ $file ];
			}

			public function installed_plugin_from_file( string $file ): Plugin {
				return $this->booster_plugin_from_file( $file );
			}
		};
	}

	private function provider_with_archives(): RepositoryProvider {
		$archive_urls = array();
		$archives     = array();
		foreach ( array( 'example', 'second' ) as $slug ) {
			$url                             = "https://example.test/{$slug}.zip";
			$archive_urls[ "owner/{$slug}" ] = $url;
			$archives[ $url ]                = $this->create_plugin_zip( $slug, '2.0.0' );
		}
		$GLOBALS['ran_booster_branch_shutdown_archives'] = $archives;

		return new class( $archive_urls ) implements RepositoryProvider {
			use SuppliesProviderDiagnostics;

			/** @param array<string, string> $archive_urls */
			public function __construct( private readonly array $archive_urls ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				unset( $request );
				throw new RuntimeException( 'Unexpected repository lookup.' );
			}

			public function prepare_archive( ArchiveRequest $request ): ProviderPreparedArchive {
				$url = $this->archive_urls[ $request->repository->locator ] ?? '';
				if ( '' === $url ) {
					throw new RuntimeException( 'Missing fixture archive URL.' );
				}

				return new class( $url, str_repeat( 'a', 40 ) ) implements ProviderPreparedArchive {
					public function __construct(
						private readonly string $url,
						private readonly string $resolved_ref
					) {
					}

					public function get_url(): string {
						return $this->url;
					}

					public function get_resolved_ref(): string {
						return $this->resolved_ref;
					}

					public function verify_current_head(): void {
					}

					public function cleanup(): void {
					}
				};
			}
		};
	}

	/** @param callable(string): mixed $on_plugin */
	private function coordinator_for( WordPressUpdaterLock $lock, callable $on_plugin ): DeploymentCoordinator {
		$executor = new WordPressCorePackageExecutor(
			static function ( string $action, string $type, string $archive_path, ?object $offer ) use ( $on_plugin ): mixed {
				unset( $action, $type, $archive_path );
				$plugin_file = is_object( $offer ) && isset( $offer->plugin ) && is_string( $offer->plugin ) ? $offer->plugin : '';

				return $on_plugin( $plugin_file );
			}
		);

		return new DeploymentCoordinator(
			$this->attempts,
			$this->plugins,
			$this->themes,
			new ProviderRegistry( array( $this->provider_with_archives() ) ),
			new WordPressWorkerWakeup( $this->attempts ),
			$this->temp_root . '/.maintenance',
			$lock,
			source_guard: new RepositorySourceGuard( $this->database, $this->createStub( Database::class ) ),
			branch_executor: $executor
		);
	}

	private function adapter( DeploymentAttempt $attempt, WordPressUpdaterLock $lock ): AdmittedBranchHostAdapter {
		return new AdmittedBranchHostAdapter(
			$attempt,
			$this->attempts,
			$this->plugins,
			$this->themes,
			new ProviderRegistry(),
			new RepositorySourceGuard( $this->database, $this->createStub( Database::class ) ),
			$lock
		);
	}

	private function running_update( string $slug ): DeploymentAttempt {
		$identifier = "{$slug}/{$slug}.php";
		$repo_id    = "R_{$slug}";
		$repo       = "owner/{$slug}";
		$token      = "gh:{$repo_id}:11111111-1111-4111-8111-111111111111";

		$this->database->management[ $identifier ]      = $token;
		$this->database->management_rows[ $identifier ] = array(
			'provider'               => 'gh',
			'provider_repository_id' => $repo_id,
			'repository'             => $repo,
			'branch'                 => 'main',
			'private'                => 0,
			'credential_id'          => null,
			'subdirectory'           => null,
			'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
			'source'                 => 'branch',
			'source_revision'        => 1,
		);
		$request                                        = new DeploymentRequest(
			$repo,
			null,
			false,
			'main',
			$slug,
			null,
			DeploymentPolicy::AUTOMATIC,
			7,
			null,
			$identifier,
			$token
		);

		return $this->attempts->admit_and_claim_manual(
			'update',
			'plugin',
			'gh',
			$repo_id,
			$request,
			'main',
			'branch',
			1
		);
	}

	private function queued_update( string $slug ): DeploymentAttempt {
		$attempt = $this->running_update( $slug );
		foreach ( $this->database->rows as &$row ) {
			if ( (int) $row['id'] === $attempt->get_id() ) {
				$row['state'] = DeploymentState::QUEUED->value;
			}
		}
		unset( $row );

		return $this->attempts->find_exact( $attempt->get_id() ) ?? $attempt;
	}

	private function plugin( string $slug, string $version = '1.0.0' ): Plugin {
		$repo_id = "R_{$slug}";
		$plugin  = $this->build_plugin( "{$slug}/{$slug}.php", $slug, $version );
		$plugin->set_adoption_token( "gh:{$repo_id}:11111111-1111-4111-8111-111111111111" );
		$plugin->set_repository( new ManagedRepository( 'gh', "owner/{$slug}", $repo_id, 'main' ) );
		$plugin->set_deployment_policy( DeploymentPolicy::AUTOMATIC );

		return $plugin;
	}

	private function upgrade_plugin( string $identifier, string $version ): void {
		$existing = $this->plugin_records[ $identifier ] ?? null;
		if ( null === $existing ) {
			return;
		}
		$updated = $this->build_plugin( $identifier, $existing->get_slug(), $version );
		$token   = $existing->get_adoption_token();
		if ( null !== $token ) {
			$updated->set_adoption_token( $token );
		}
		$repository = $existing->find_repository();
		if ( null !== $repository ) {
			$updated->set_repository( $repository );
		}
		$updated->set_deployment_policy( $existing->get_deployment_policy() );
		$this->plugin_records[ $identifier ] = $updated;
	}

	private function build_plugin( string $identifier, string $slug, string $version ): Plugin {
		$name = ucfirst( $slug );

		return Plugin::from_wp_array(
			$identifier,
			array(
				'Name'        => $name,
				'PluginURI'   => '',
				'Version'     => $version,
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => $name,
				'AuthorName'  => '',
			)
		);
	}

	private function create_plugin_zip( string $slug, string $version ): string {
		$path = $this->temp_root . '/' . $slug . '-' . $version . '.zip';
		$zip  = new ZipArchive();
		self::assertTrue( true === $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		$zip->addFromString(
			"{$slug}-main/{$slug}.php",
			"<?php\n/**\n * Plugin Name: {$slug}\n * Version: {$version}\n */\n"
		);
		self::assertTrue( $zip->close() );

		return $path;
	}

	private function ensure_dir( string $path ): void {
		if ( ! is_dir( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated per-test WordPress fixture directory.
			mkdir( $path, 0700, true );
		}
	}

	private function remove_tree( string $path ): void {
		if ( ! file_exists( $path ) ) {
			return;
		}
		if ( ! is_dir( $path ) || is_link( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup.
			unlink( $path );

			return;
		}
		$entries = scandir( $path, SCANDIR_SORT_NONE );
		if ( is_array( $entries ) ) {
			foreach ( $entries as $entry ) {
				if ( '.' !== $entry && '..' !== $entry ) {
					$this->remove_tree( $path . '/' . $entry );
				}
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test fixture cleanup.
		rmdir( $path );
	}
}
