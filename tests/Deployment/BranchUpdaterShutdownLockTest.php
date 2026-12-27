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
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\AdmittedBranchHostAdapter;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentState;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\ManagedRepository;
use RAN\Plugin;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive as ProviderPreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Storage\Database;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;
use ZipArchive;

/**
 * Verifies Branch deployments hold `auto_updater.lock` until `shutdown` at `PHP_INT_MAX - 1`
 * whenever a mid-install `WP_Error` leaves a WordPress temporary backup pending restore.
 */
final class BranchUpdaterShutdownLockTest extends TestCase {
	use CapturesBoosterLog;

	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;
	private ShutdownLockPluginRepository $plugins;
	private ThemeRepository $themes;
	private string $temp_root;
	private int $random_byte = 1;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->temp_root = sys_get_temp_dir() . '/ran-booster-shutdown-lock-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated per-test fixture directory.
		mkdir( $this->temp_root, 0700, true );
		$this->database = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated separate-process test owns the database and hook doubles.
		$GLOBALS['wpdb']                                   = $this->database;
		$GLOBALS['wp_filter']                              = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Separate-process WordPress hook table.
		$GLOBALS['wp_actions']                             = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Separate-process WordPress action counter.
		$GLOBALS['wp_current_filter']                      = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Separate-process WordPress filter stack.
		$GLOBALS['ran_booster_branch_shutdown_doing_cron'] = true;
		$GLOBALS['ran_booster_branch_shutdown_temp_dir']   = $this->temp_root;

		$this->attempts = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-12-13 12:00:00 UTC' ),
			function ( int $length ): string {
				return str_repeat( chr( $this->random_byte++ ), $length );
			},
			$this->createStub( Database::class )
		);
		$this->plugins  = new ShutdownLockPluginRepository();
		$this->themes   = $this->createStub( ThemeRepository::class );
		$this->plugins->set_plugin( $this->plugin( 'example/example.php', 'example', 'R_example', 'owner/example', '1.0.0' ) );
		$this->plugins->set_plugin( $this->plugin( 'second/second.php', 'second', 'R_second', 'owner/second', '1.0.0' ) );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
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
	public function test_admitted_branch_host_adapter_holds_lock_until_shutdown_after_mid_install_temp_backup_error(): void {
		$this->prepare_wordpress_fixture();

		$lock    = new WordPressUpdaterLock();
		$attempt = $this->running_update( 'example/example.php', 'example', 'R_example', 'owner/example' );
		$adapter = $this->adapter( $attempt, $lock );
		$events  = array();

		$result = $adapter->with_lock(
			function () use ( &$events, $lock ): string {
				$this->fire_install_package_result(
					new \WP_Error( 'copy_failed', 'Could not copy file.' ),
					array(
						'plugin'      => 'example/example.php',
						'type'        => 'plugin',
						'action'      => 'update',
						'temp_backup' => array(
							'slug' => 'example',
							'src'  => WP_PLUGIN_DIR,
							'dir'  => 'plugins',
						),
					)
				);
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
		self::assertTrue( $lock->is_occupied(), 'auto_updater.lock must remain held until shutdown finishes restoring the temp backup.' );
		self::assertFalse( $this->has_registered_hook( 'upgrader_install_package_result' ) );
		self::assertTrue( $this->has_registered_hook( 'shutdown', PHP_INT_MAX - 1 ) );

		$this->fire_shutdown();

		self::assertSame( array( 'restore_temp_backup:locked=yes' ), $events );
		self::assertFalse( $lock->is_occupied() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_mid_install_wp_error_with_temp_backup_holds_lock_until_shutdown_and_blocks_contending_attempt(): void {
		$this->prepare_wordpress_fixture();

		$provider = $this->provider_with_archives();
		$events   = array();
		$lock     = new WordPressUpdaterLock();

		$executor = new WordPressCorePackageExecutor(
			function ( string $action, string $type, string $archive_path, ?object $offer ) use ( &$events, $lock ): mixed {
				unset( $action, $type, $archive_path, $offer );
				$events[] = 'executor:first';

				// Simulate WordPress moving the installed package to upgrade-temp-backup before copy_failed.
				$this->plugins->unreadable['example/example.php'] = true;

				$hook_extra = array(
					'plugin'      => 'example/example.php',
					'type'        => 'plugin',
					'action'      => 'update',
					'temp_backup' => array(
						'slug' => 'example',
						'src'  => WP_PLUGIN_DIR,
						'dir'  => 'plugins',
					),
				);
				$result     = $this->fire_install_package_result(
					new \WP_Error( 'copy_failed', 'Could not copy file.' ),
					$hook_extra
				);

				// Mirror WP_Upgrader::run() scheduling restore at 10 and delete at 100 on shutdown.
				\add_action(
					'shutdown',
					static function () use ( &$events, $lock ): void {
						$events[] = 'shutdown:10:restore_temp_backup:locked=' . ( $lock->is_occupied() ? 'yes' : 'no' );
					},
					10,
					0
				);
				\add_action(
					'shutdown',
					static function () use ( &$events, $lock ): void {
						$events[] = 'shutdown:100:delete_temp_backup:locked=' . ( $lock->is_occupied() ? 'yes' : 'no' );
					},
					100,
					0
				);
				\add_action(
					'shutdown',
					static function () use ( &$events, $lock ): void {
						$events[] = 'shutdown:max:after_lock:locked=' . ( $lock->is_occupied() ? 'yes' : 'no' );
					},
					PHP_INT_MAX,
					0
				);

				return $result;
			}
		);

		$coordinator = $this->coordinator( $provider, $executor, $lock );
		$first       = $this->queued_update( 'example/example.php', 'example', 'R_example', 'owner/example' );
		$second      = $this->queued_update( 'second/second.php', 'second', 'R_second', 'owner/second' );

		$claimed_first = $this->attempts->claim_next();
		self::assertNotNull( $claimed_first );
		self::assertSame( $first->get_id(), $claimed_first->get_id() );

		$outcome = $coordinator->execute_claimed( $claimed_first );
		self::assertSame( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN, $outcome->get_code() );
		self::assertSame( DeploymentState::NEEDS_ATTENTION, $outcome->get_state() );
		self::assertSame( DeploymentState::QUEUED, $this->attempts->find_exact( $second->get_id() )?->get_state() );

		// Lock and its owner record remain held until shutdown restores the temporary backup.
		self::assertTrue( $lock->is_occupied() );
		self::assertNotNull( $lock->recorded_attempt_owner( $first->get_id() ) );

		// Temporary upgrader_install_package_result observer was removed cleanly in finally.
		self::assertFalse( $this->has_registered_hook( 'upgrader_install_package_result' ) );
		self::assertTrue( $this->has_registered_hook( 'shutdown', PHP_INT_MAX - 1 ) );

		// Natural contention against the held auto_updater.lock fails a second attempt closed without invoking the executor.
		$claimed_second = $this->attempts->claim_next();
		self::assertNotNull( $claimed_second );
		self::assertSame( $second->get_id(), $claimed_second->get_id() );
		$second_outcome = $coordinator->execute_claimed( $claimed_second );
		self::assertSame( DeploymentOutcome::CODE_LOCK_UNAVAILABLE, $second_outcome->get_code() );
		self::assertSame( array( 'executor:first' ), $events );
		self::assertTrue( $lock->is_occupied() );
		self::assertNotNull( $lock->recorded_attempt_owner( $first->get_id() ) );

		// Shutdown runs restore (10) and delete (100) while locked, then releases at PHP_INT_MAX - 1 before PHP_INT_MAX.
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

		// Deferred shutdown callback is idempotent if shutdown fires again (no extra DELETE against wp_options).
		$deletes_before_replay = count(
			array_filter(
				$this->database->queries,
				static fn ( string $query ): bool => str_contains( $query, 'DELETE FROM' )
			)
		);
		$this->fire_shutdown();
		$deletes_after_replay = count(
			array_filter(
				$this->database->queries,
				static fn ( string $query ): bool => str_contains( $query, 'DELETE FROM' )
			)
		);
		self::assertSame( $deletes_before_replay, $deletes_after_replay );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_normal_success_releases_lock_immediately(): void {
		$this->prepare_wordpress_fixture();

		$provider = $this->provider_with_archives();
		$lock     = new WordPressUpdaterLock();
		$executor = new WordPressCorePackageExecutor(
			function ( string $action, string $type, string $archive_path, ?object $offer ): mixed {
				unset( $action, $type, $archive_path );
				$plugin_file = is_object( $offer ) && isset( $offer->plugin ) && is_string( $offer->plugin ) ? $offer->plugin : '';
				$slug        = dirname( $plugin_file );
				$hook_extra  = array(
					'plugin'      => $plugin_file,
					'type'        => 'plugin',
					'action'      => 'update',
					'temp_backup' => array(
						'slug' => $slug,
						'src'  => WP_PLUGIN_DIR,
						'dir'  => 'plugins',
					),
				);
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
				$this->plugins->upgrade_version( $plugin_file, '2.0.0' );
				$this->fire_upgrader_complete( $hook_extra );

				return true;
			}
		);

		$coordinator = $this->coordinator( $provider, $executor, $lock );
		$first       = $this->queued_update( 'example/example.php', 'example', 'R_example', 'owner/example' );
		$second      = $this->queued_update( 'second/second.php', 'second', 'R_second', 'owner/second' );

		$claimed_first = $this->attempts->claim_next();
		self::assertNotNull( $claimed_first );
		self::assertSame( $first->get_id(), $claimed_first->get_id() );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $coordinator->execute_claimed( $claimed_first )->get_code() );
		self::assertFalse( $lock->is_occupied() );
		self::assertFalse( $this->has_registered_hook( 'upgrader_install_package_result' ) );
		self::assertFalse( $this->has_registered_hook( 'shutdown' ) );

		$claimed_second = $this->attempts->claim_next();
		self::assertNotNull( $claimed_second );
		self::assertSame( $second->get_id(), $claimed_second->get_id() );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $coordinator->execute_claimed( $claimed_second )->get_code() );
		self::assertFalse( $lock->is_occupied() );
		self::assertFalse( $this->has_registered_hook( 'upgrader_install_package_result' ) );
		self::assertFalse( $this->has_registered_hook( 'shutdown' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_non_backup_failure_releases_lock_immediately(): void {
		$this->prepare_wordpress_fixture();

		$provider = $this->provider_with_archives();
		$lock     = new WordPressUpdaterLock();
		$executor = new WordPressCorePackageExecutor(
			function ( string $action, string $type, string $archive_path, ?object $offer ): mixed {
				unset( $action, $type, $archive_path );
				$plugin_file = is_object( $offer ) && isset( $offer->plugin ) && is_string( $offer->plugin ) ? $offer->plugin : '';
				if ( 'example/example.php' === $plugin_file ) {
					$hook_extra = array(
						'plugin'      => $plugin_file,
						'type'        => 'plugin',
						'action'      => 'update',
						'temp_backup' => array(),
					);

					return $this->fire_install_package_result(
						new \WP_Error( 'mkdir_failed', 'Could not create directory.' ),
						$hook_extra
					);
				}
				$hook_extra = array(
					'plugin' => $plugin_file,
					'type'   => 'plugin',
					'action' => 'update',
				);
				$this->plugins->upgrade_version( $plugin_file, '2.0.0' );
				$this->fire_upgrader_complete( $hook_extra );

				return true;
			}
		);

		$coordinator = $this->coordinator( $provider, $executor, $lock );
		$first       = $this->queued_update( 'example/example.php', 'example', 'R_example', 'owner/example' );
		$second      = $this->queued_update( 'second/second.php', 'second', 'R_second', 'owner/second' );

		$claimed_first = $this->attempts->claim_next();
		self::assertNotNull( $claimed_first );
		self::assertSame( $first->get_id(), $claimed_first->get_id() );
		self::assertSame( DeploymentOutcome::CODE_UPGRADER_FAILED, $coordinator->execute_claimed( $claimed_first )->get_code() );
		self::assertFalse( $lock->is_occupied() );
		self::assertFalse( $this->has_registered_hook( 'upgrader_install_package_result' ) );
		self::assertFalse( $this->has_registered_hook( 'shutdown' ) );

		$claimed_second = $this->attempts->claim_next();
		self::assertNotNull( $claimed_second );
		self::assertSame( $second->get_id(), $claimed_second->get_id() );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $coordinator->execute_claimed( $claimed_second )->get_code() );
		self::assertFalse( $lock->is_occupied() );
		self::assertFalse( $this->has_registered_hook( 'upgrader_install_package_result' ) );
		self::assertFalse( $this->has_registered_hook( 'shutdown' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_observer_hook_is_cleaned_up_when_operation_throws_with_and_without_temp_backup(): void {
		require_once __DIR__ . '/BranchUpdaterShutdownLockWordPressFunctions.php';

		$lock    = new WordPressUpdaterLock();
		$attempt = $this->running_update( 'example/example.php', 'example', 'R_example', 'owner/example' );
		$adapter = $this->adapter( $attempt, $lock );

		$caught = null;
		try {
			$adapter->with_lock(
				function (): void {
					self::assertTrue( $this->has_registered_hook( 'upgrader_install_package_result', PHP_INT_MAX ) );
					throw new RuntimeException( 'boom before temp backup' );
				}
			);
		} catch ( RuntimeException $failure ) {
			$caught = $failure;
		}
		self::assertInstanceOf( RuntimeException::class, $caught );
		self::assertSame( 'boom before temp backup', $caught->getMessage() );
		self::assertFalse( $this->has_registered_hook( 'upgrader_install_package_result' ) );
		self::assertFalse( $lock->is_occupied() );
		self::assertFalse( $this->has_registered_hook( 'shutdown' ) );

		// When a temp-backup WP_Error occurs before an exception escapes, the hook is still removed
		// and lock release is still deferred to shutdown while the exception propagates.
		$caught = null;
		try {
			$adapter->with_lock(
				function (): void {
					$this->fire_install_package_result(
						new \WP_Error( 'copy_failed', 'Could not copy file.' ),
						array(
							'temp_backup' => array(
								'slug' => 'example',
								'dir'  => 'plugins',
							),
						)
					);
					throw new RuntimeException( 'boom after temp backup' );
				}
			);
		} catch ( RuntimeException $failure ) {
			$caught = $failure;
		}
		self::assertInstanceOf( RuntimeException::class, $caught );
		self::assertSame( 'boom after temp backup', $caught->getMessage() );
		self::assertFalse( $this->has_registered_hook( 'upgrader_install_package_result' ) );
		self::assertTrue( $lock->is_occupied() );
		self::assertTrue( $this->has_registered_hook( 'shutdown', PHP_INT_MAX - 1 ) );

		$this->fire_shutdown();
		self::assertFalse( $lock->is_occupied() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_boundary_logging_brackets_lock_file_swap_wp_error_deferred_restore_and_baseline_uncertainty_secret_free(): void {
		$this->prepare_wordpress_fixture();
		$this->start_log_capture();

		try {
			$provider = $this->provider_with_archives();
			$lock     = new WordPressUpdaterLock();
			$executor = new WordPressCorePackageExecutor(
				function ( string $action, string $type, string $archive_path, ?object $offer ): mixed {
					unset( $action, $type, $archive_path );
					$plugin_file = is_object( $offer ) && isset( $offer->plugin ) && is_string( $offer->plugin ) ? $offer->plugin : '';
					if ( 'example/example.php' === $plugin_file ) {
						$this->plugins->unreadable['example/example.php'] = true;

						return $this->fire_install_package_result(
							new \WP_Error( 'copy_failed', 'ghp_secret_upgrader_canary_1234567890 /var/www/secret/path' ),
							array(
								'plugin'      => $plugin_file,
								'type'        => 'plugin',
								'action'      => 'update',
								'temp_backup' => array(
									'slug' => 'example',
									'src'  => WP_PLUGIN_DIR,
									'dir'  => 'plugins',
								),
							)
						);
					}
					$hook_extra = array(
						'plugin' => $plugin_file,
						'type'   => 'plugin',
						'action' => 'update',
					);
					$this->plugins->upgrade_version( $plugin_file, '2.0.0' );
					$this->fire_upgrader_complete( $hook_extra );

					return true;
				}
			);

			$coordinator = $this->coordinator( $provider, $executor, $lock );
			$first       = $this->queued_update( 'example/example.php', 'example', 'R_example', 'owner/example' );
			$second      = $this->queued_update( 'second/second.php', 'second', 'R_second', 'owner/second' );

			$claimed_first = $this->attempts->claim_next();
			self::assertNotNull( $claimed_first );
			self::assertSame( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN, $coordinator->execute_claimed( $claimed_first )->get_code() );

			// Contending attempt fails closed on lock acquisition while deferred restore holds the lock.
			$claimed_second = $this->attempts->claim_next();
			self::assertNotNull( $claimed_second );
			self::assertSame( DeploymentOutcome::CODE_LOCK_UNAVAILABLE, $coordinator->execute_claimed( $claimed_second )->get_code() );

			// Release deferred lock at shutdown, then run a clean successful swap.
			$this->fire_shutdown();
			$third         = $this->queued_update( 'second/second.php', 'second', 'R_second', 'owner/second' );
			$claimed_third = $this->attempts->claim_next();
			self::assertNotNull( $claimed_third );
			self::assertSame( $third->get_id(), $claimed_third->get_id() );
			self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $coordinator->execute_claimed( $claimed_third )->get_code() );

			// Also confirm hostile WP_Error codes are dropped and baseline drift logs baseline_changed.
			$drift_attempt = $this->running_update( 'second/second.php', 'second', 'R_second', 'owner/second' );
			$drift_adapter = $this->adapter( $drift_attempt, $lock );
			$drift_adapter->read_target( 'locked' );
			$drift_adapter->with_lock(
				function (): string {
					$this->fire_install_package_result(
						new \WP_Error( 'ghp_secret_code_1234567890abcdef1234567890', 'ghp_secret_msg_canary_0000' ),
						array(
							'plugin' => 'second/second.php',
							'type'   => 'plugin',
							'action' => 'update',
						)
					);

					return DeploymentOutcome::CODE_UPGRADER_FAILED;
				}
			);
			$this->plugins->upgrade_version( 'second/second.php', '2.1.0' );
			$observed = $drift_adapter->read_target( 'restored' );
			self::assertNotNull( $observed );

			$joined = implode( "\n", $this->captured_log_lines() );
			self::assertStringContainsString( 'branch update lock acquired', $joined );
			self::assertStringContainsString( '"correlation_id":"' . $first->get_correlation_id() . '"', $joined );
			self::assertStringContainsString( 'branch update file-swap handoff', $joined );
			self::assertStringContainsString( 'branch update upgrader returned error', $joined );
			self::assertStringContainsString( '"outcome_code":"upgrader_failed_restore_pending"', $joined );
			self::assertStringContainsString( '"source_code":"copy_failed"', $joined );
			self::assertStringContainsString( 'branch update file-swap failed', $joined );
			self::assertStringContainsString( '"branch_reason":"baseline_unreadable"', $joined );
			self::assertStringContainsString( 'branch update post-swap baseline unreadable', $joined );
			self::assertStringContainsString( '"branch_reason":"baseline_unreadable"', $joined );
			self::assertStringContainsString( 'branch update lock release deferred for backup restore', $joined );
			self::assertStringContainsString( '"outcome_code":"shutdown_restore_deferred"', $joined );
			self::assertStringContainsString( 'branch update lock acquisition refused', $joined );
			self::assertStringContainsString( '"branch_reason":"lock_held"', $joined );
			self::assertStringContainsString( 'branch update deferred lock released', $joined );
			self::assertStringContainsString( 'branch update file-swap completed', $joined );
			self::assertStringContainsString( '"outcome_code":"swap_succeeded"', $joined );
			self::assertStringContainsString( 'branch update lock released', $joined );
			self::assertStringContainsString( 'branch update post-swap baseline changed', $joined );
			self::assertStringContainsString( '"branch_reason":"baseline_changed"', $joined );

			self::assertStringNotContainsString( 'ghp_secret_upgrader_canary', $joined );
			self::assertStringNotContainsString( '/var/www/secret/path', $joined );
			self::assertStringNotContainsString( 'ghp_secret_code_', $joined );
			self::assertStringNotContainsString( 'ghp_secret_msg_canary', $joined );
		} finally {
			$this->stop_log_capture();
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_temp_backup_failure_during_shutdown_releases_lock_immediately(): void {
		require_once __DIR__ . '/BranchUpdaterShutdownLockWordPressFunctions.php';

		$lock    = new WordPressUpdaterLock();
		$attempt = $this->running_update( 'example/example.php', 'example', 'R_example', 'owner/example' );
		$adapter = $this->adapter( $attempt, $lock );

		$GLOBALS['wp_current_filter'][] = 'shutdown'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate executing inside shutdown.
		try {
			$result = $adapter->with_lock(
				function (): string {
					$this->fire_install_package_result(
						new \WP_Error( 'copy_failed', 'Could not copy file.' ),
						array(
							'temp_backup' => array(
								'slug' => 'example',
								'dir'  => 'plugins',
							),
						)
					);

					return DeploymentOutcome::CODE_RESTORATION_UNCERTAIN;
				}
			);
		} finally {
			array_pop( $GLOBALS['wp_current_filter'] );
		}

		self::assertSame( DeploymentOutcome::CODE_RESTORATION_UNCERTAIN, $result );
		self::assertFalse( $lock->is_occupied() );
		self::assertFalse( $this->has_registered_hook( 'shutdown' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_deferred_shutdown_release_swallows_replaced_lock_without_breaking_shutdown(): void {
		require_once __DIR__ . '/BranchUpdaterShutdownLockWordPressFunctions.php';

		$lock    = new WordPressUpdaterLock();
		$attempt = $this->running_update( 'example/example.php', 'example', 'R_example', 'owner/example' );
		$adapter = $this->adapter( $attempt, $lock );

		$adapter->with_lock(
			function (): string {
				$this->fire_install_package_result(
					new \WP_Error( 'copy_failed', 'Could not copy file.' ),
					array(
						'temp_backup' => array(
							'slug' => 'example',
							'dir'  => 'plugins',
						),
					)
				);

				return DeploymentOutcome::CODE_RESTORATION_UNCERTAIN;
			}
		);

		self::assertTrue( $lock->is_occupied() );
		self::assertTrue( $this->has_registered_hook( 'shutdown', PHP_INT_MAX - 1 ) );
		// Simulate an external replacement of auto_updater.lock before shutdown fires.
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
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_failed_temp_backup_restore_retains_lock_and_attempt_owner_for_activity_release(): void {
		$this->prepare_wordpress_fixture();
		$lock    = new WordPressUpdaterLock();
		$attempt = $this->running_update( 'example/example.php', 'example', 'R_example', 'owner/example' );
		$adapter = $this->adapter( $attempt, $lock );

		// 1. Synchronous retain_lock() signal keeps lock and owner record held without scheduling shutdown release.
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

		// Clean up lock for phase 2.
		$held_token = $lock->current_token();
		self::assertIsString( $held_token );
		self::assertTrue( $lock->release( $held_token ) );
		self::assertFalse( $lock->is_occupied() );

		// 2. Deferred shutdown retains lock and owner record when the restored target directory is missing after shutdown:10.
		$plugin_dir = WP_PLUGIN_DIR . '/second';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Existing installed target before failed update.
		mkdir( $plugin_dir, 0700, true );
		$attempt2 = $this->running_update( 'second/second.php', 'second', 'R_second', 'owner/second' );
		$adapter2 = $this->adapter( $attempt2, $lock );

		$adapter2->with_lock(
			function () use ( $plugin_dir ): string {
				// Simulate WordPress moving target into upgrade-temp-backup before copy_failed, then failing to restore it.
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Target moved away before copy_failed.
				rmdir( $plugin_dir );
				$this->fire_install_package_result(
					new \WP_Error( 'copy_failed', 'Could not copy file.' ),
					array(
						'plugin'      => 'second/second.php',
						'type'        => 'plugin',
						'action'      => 'update',
						'temp_backup' => array(
							'slug' => 'second',
							'src'  => WP_PLUGIN_DIR,
							'dir'  => 'plugins',
						),
					)
				);
				return DeploymentOutcome::CODE_RESTORATION_UNCERTAIN;
			}
		);

		self::assertTrue( $lock->is_occupied() );
		self::assertTrue( $this->has_registered_hook( 'shutdown', PHP_INT_MAX - 1 ) );
		$this->fire_shutdown();

		// Restored target directory is still absent, so shutdown:PHP_INT_MAX-1 must retain the lock and owner record.
		self::assertTrue( $lock->is_occupied() );
		self::assertNotNull( $lock->recorded_attempt_owner( $attempt2->get_id() ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_fatal_shutdown_verifies_backup_and_target_recovery_before_releasing_lock(): void {
		$this->prepare_wordpress_fixture();
		$lock = new WordPressUpdaterLock();

		// 1. Fatal shutdown while target directory is missing (moved to temp backup before fatal) must retain lock.
		$missing_dir = WP_PLUGIN_DIR . '/fatal-missing';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Existing installed target before fatal.
		mkdir( $missing_dir, 0700, true );
		$attempt1 = $this->running_update( 'fatal-missing/fatal-missing.php', 'fatal-missing', 'R_fatal1', 'owner/fatal1' );
		$adapter1 = $this->adapter( $attempt1, $lock );
		$adapter1->with_lock(
			function () use ( $missing_dir, $lock ): void {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Simulate target moved before PHP fatal.
				rmdir( $missing_dir );
				$this->fire_shutdown();
				self::assertTrue( $lock->is_occupied(), 'Fatal shutdown must retain lock when the target directory is missing.' );
			}
		);
		self::assertFalse( $lock->is_occupied() );

		// 2. Fatal shutdown while upgrade-temp-backup directory still remains must retain lock even if target dir exists.
		$backup_target_dir = WP_PLUGIN_DIR . '/fatal-backup';
		$backup_dir        = WP_CONTENT_DIR . '/upgrade-temp-backup/plugins/fatal-backup';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Existing target and leftover backup dir.
		mkdir( $backup_target_dir, 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Leftover upgrade-temp-backup directory.
		mkdir( $backup_dir, 0700, true );
		$attempt2 = $this->running_update( 'fatal-backup/fatal-backup.php', 'fatal-backup', 'R_fatal2', 'owner/fatal2' );
		$adapter2 = $this->adapter( $attempt2, $lock );
		$adapter2->with_lock(
			function () use ( $lock ): void {
				$this->fire_shutdown();
				self::assertTrue( $lock->is_occupied(), 'Fatal shutdown must retain lock while upgrade-temp-backup survives.' );
			}
		);
		self::assertFalse( $lock->is_occupied() );

		// 3. Fatal shutdown with target present and no surviving backup releases the lock cleanly.
		$clean_dir = WP_PLUGIN_DIR . '/fatal-clean';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Existing intact target directory.
		mkdir( $clean_dir, 0700, true );
		$attempt3 = $this->running_update( 'fatal-clean/fatal-clean.php', 'fatal-clean', 'R_fatal3', 'owner/fatal3' );
		$adapter3 = $this->adapter( $attempt3, $lock );
		$caught   = null;
		try {
			$adapter3->with_lock(
				function () use ( $lock ): void {
					$this->fire_shutdown();
					self::assertFalse( $lock->is_occupied(), 'Fatal shutdown should release lock when target is intact and no backup remains.' );
				}
			);
		} catch ( \RAN\WPBranchUpdater\V1\Runtime\BranchFailure $failure ) {
			$caught = $failure;
		}
		self::assertInstanceOf( \RAN\WPBranchUpdater\V1\Runtime\BranchFailure::class, $caught );
		self::assertSame( \RAN\WPBranchUpdater\V1\Runtime\FailureReason::LOCK_RELEASE, $caught->reason );

		// 4. Fatal shutdown retains lock and logs lock_retained when WordPressUpdaterLock::retain_lock() was signaled,
		// even if target dir is intact and no upgrade-temp-backup directory exists.
		$this->start_log_capture();
		try {
			$retained_dir = WP_PLUGIN_DIR . '/fatal-retained';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Existing intact target directory.
			mkdir( $retained_dir, 0700, true );
			$attempt4 = $this->running_update( 'fatal-retained/fatal-retained.php', 'fatal-retained', 'R_fatal4', 'owner/fatal4' );
			$adapter4 = $this->adapter( $attempt4, $lock );
			$adapter4->with_lock(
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
		if ( null === $priority ) {
			return true;
		}

		return array() !== ( $wp_hook->callbacks[ $priority ] ?? array() );
	}

	private function fire_shutdown(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Simulate WordPress Core's shutdown action.
		\do_action( 'shutdown' );
	}

	private function provider_with_archives(): ShutdownLockProvider {
		$GLOBALS['ran_booster_branch_shutdown_archives'] = array(
			'https://example.test/example.zip' => $this->create_plugin_zip( 'example', '2.0.0' ),
			'https://example.test/second.zip'  => $this->create_plugin_zip( 'second', '2.0.0' ),
		);

		return new ShutdownLockProvider(
			array(
				'owner/example' => 'https://example.test/example.zip',
				'owner/second'  => 'https://example.test/second.zip',
			)
		);
	}

	private function prepare_wordpress_fixture(): void {
		require_once __DIR__ . '/BranchUpdaterShutdownLockWordPressFunctions.php';
		foreach ( array( ABSPATH . 'wp-admin/includes', WP_CONTENT_DIR, WP_PLUGIN_DIR ) as $directory ) {
			if ( ! is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated per-test WordPress fixture directory.
				mkdir( $directory, 0700, true );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Empty wp-admin/includes/file.php stub for preflight require_once.
		file_put_contents( ABSPATH . 'wp-admin/includes/file.php', "<?php\n" );
	}

	private function coordinator(
		ShutdownLockProvider $provider,
		WordPressCorePackageExecutor $executor,
		WordPressUpdaterLock $lock
	): DeploymentCoordinator {
		return new DeploymentCoordinator(
			$this->attempts,
			$this->plugins,
			$this->themes,
			new ProviderRegistry( array( $provider ) ),
			new WordPressWorkerWakeup( $this->attempts ),
			$this->temp_root . '/.maintenance',
			$lock,
			source_guard: new RepositorySourceGuard( $this->database, $this->createStub( Database::class ) ),
			branch_executor: $executor
		);
	}

	private function adapter(
		DeploymentAttempt $attempt,
		WordPressUpdaterLock $lock
	): AdmittedBranchHostAdapter {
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

	private function running_update( string $identifier, string $slug, string $repo_id, string $repo ): DeploymentAttempt {
		$token                                     = "gh:{$repo_id}:11111111-1111-4111-8111-111111111111";
		$this->database->management[ $identifier ] = $token;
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

	private function queued_update( string $identifier, string $slug, string $repo_id, string $repo ): DeploymentAttempt {
		$attempt = $this->running_update( $identifier, $slug, $repo_id, $repo );
		foreach ( $this->database->rows as &$row ) {
			if ( (int) $row['id'] === $attempt->get_id() ) {
				$row['state'] = DeploymentState::QUEUED->value;
			}
		}
		unset( $row );

		return $this->attempts->find_exact( $attempt->get_id() ) ?? $attempt;
	}

	private function plugin( string $identifier, string $slug, string $repo_id, string $repo, string $version ): Plugin {
		$plugin = Plugin::from_wp_array(
			$identifier,
			array(
				'Name'        => ucfirst( $slug ),
				'PluginURI'   => '',
				'Version'     => $version,
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => ucfirst( $slug ),
				'AuthorName'  => '',
			)
		);
		$plugin->set_adoption_token( "gh:{$repo_id}:11111111-1111-4111-8111-111111111111" );
		$plugin->set_repository( new ManagedRepository( 'gh', $repo, $repo_id, 'main' ) );
		$plugin->set_deployment_policy( DeploymentPolicy::AUTOMATIC );

		return $plugin;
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

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Concrete test double stays beside the tests that exercise it.
final class ShutdownLockPluginRepository extends PluginRepository {
	/** @var array<string, Plugin> */
	public array $plugins = array();
	/** @var array<string, bool> */
	public array $unreadable = array();

	public function __construct() {
	}

	public function set_plugin( Plugin $plugin ): void {
		$this->plugins[ $plugin->get_identifier() ] = $plugin;
	}

	public function upgrade_version( string $identifier, string $version ): void {
		$existing = $this->plugins[ $identifier ] ?? null;
		if ( null === $existing ) {
			return;
		}
		$name    = ucfirst( $existing->get_slug() );
		$updated = Plugin::from_wp_array(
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
		$token   = $existing->get_adoption_token();
		if ( null !== $token ) {
			$updated->set_adoption_token( $token );
		}
		$repository = $existing->find_repository();
		if ( null !== $repository ) {
			$updated->set_repository( $repository );
		}
		$updated->set_deployment_policy( $existing->get_deployment_policy() );
		$this->plugins[ $identifier ] = $updated;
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
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Concrete test double stays beside the tests that exercise it.
final class ShutdownLockProvider implements RepositoryProvider {
	use SuppliesProviderDiagnostics;

	/** @param array<string, string> $archive_urls Map of repository slug to fixture download URL. */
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
		$repo = $request->repository->locator;
		$url  = $this->archive_urls[ $repo ] ?? '';
		if ( '' === $url ) {
			throw new RuntimeException( 'Missing fixture archive URL.' );
		}

		return new ShutdownLockPreparedArchive( $url, str_repeat( 'a', 40 ) );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Concrete test double stays beside the tests that exercise it.
final class ShutdownLockPreparedArchive implements ProviderPreparedArchive {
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
}
