<?php
/**
 * Focused unit tests for DeploymentCoordinator worker wake-up telemetry and spawn_cron() failure visibility.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentWorker;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;

require_once __DIR__ . '/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/DeploymentCoordinatorWordPressFunctions.php';
require_once __DIR__ . '/DeploymentWorkerPhpFunctions.php';
require_once __DIR__ . '/WordPressWorkerWakeupCron.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Verifies DeploymentCoordinator last worker wake-up recording and spawn_cron() failure reporting. */
final class DeploymentCoordinatorWorkerWakeupTest extends TestCase {

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_request_runner_surfaces_spawn_cron_failures_and_respects_doing_cron_lock(): void {
		$spawn_calls                            = 0;
		$GLOBALS['ran_booster_test_spawn_mode'] = 'false';
		$GLOBALS['ran_booster_test_spawn_cron'] = static function () use ( &$spawn_calls ): bool {
			++$spawn_calls;
			$mode = $GLOBALS['ran_booster_test_spawn_mode'] ?? 'false';
			if ( 'throw' === $mode ) {
				throw new RuntimeException( 'https://user:secret@private.internal/wp-cron.php /var/www/secret', 91 );
			}

			return 'true' === $mode;
		};
		require_once __DIR__ . '/DeploymentCoordinatorWakeupWordPressFunctions.php';

		list( $database, , $coordinator ) = $this->make_coordinator();
		list( $capture_dir, $capture )    = $this->start_capture();
		$assert_runner                    = static function ( string $expected ) use ( $coordinator ): void {
			self::assertSame( $expected, $coordinator->request_runner() );
		};
		try {
			// Empty queue skips spawn_cron().
			WordPressWorkerWakeupCron::reset();
			$assert_runner( 'not_required' );
			self::assertSame( 0, $spawn_calls );

			// Fresh doing_cron lock within WP_CRON_LOCK_TIMEOUT: returns scheduled/already_scheduled without warning/log.
			$database->rows[]                            = $this->queued_row( 1 );
			$GLOBALS['ran_booster_test_doing_cron_lock'] = sprintf( '%.22F', microtime( true ) - 10.0 );
			$assert_runner( 'scheduled' );
			$assert_runner( 'already_scheduled' );
			self::assertSame( 2, $spawn_calls );
			self::assertCount( 0, $capture->snapshot()['entries'] );

			// Expired doing_cron lock + spawn_cron() returning false -> spawn_failed with closed log.
			$GLOBALS['ran_booster_test_doing_cron_lock'] = sprintf( '%.22F', microtime( true ) - 120.0 );
			$assert_runner( 'spawn_failed' );
			self::assertCount( 1, WordPressWorkerWakeupCron::$events );

			// >10 min future-skewed doing_cron lock (ignored by WP Core) + spawn_cron() returning false -> spawn_failed.
			$GLOBALS['ran_booster_test_doing_cron_lock'] = sprintf( '%.22F', microtime( true ) + 660.0 );
			$assert_runner( 'spawn_failed' );

			// Thrown Throwable from spawn_cron() -> spawn_failed even if lock is fresh, without leaking URLs/paths.
			$GLOBALS['ran_booster_test_doing_cron_lock'] = sprintf( '%.22F', microtime( true ) - 5.0 );
			$GLOBALS['ran_booster_test_spawn_mode']      = 'throw';
			$assert_runner( 'spawn_failed' );
			self::assertCount( 1, WordPressWorkerWakeupCron::$events );

			// Successful spawn preserves underlying status.
			$GLOBALS['ran_booster_test_doing_cron_lock'] = false;
			$GLOBALS['ran_booster_test_spawn_mode']      = 'true';
			$assert_runner( 'already_scheduled' );

			$entries = $capture->snapshot()['entries'];
			self::assertCount( 3, $entries );
			$lines = implode( "\n", array_column( $entries, 'line' ) );
			self::assertStringContainsString( 'deployment worker cron spawn failed', $lines );
			self::assertStringContainsString( '"step":"deployment_worker"', $lines );
			self::assertStringContainsString( '"reason":"failed"', $lines );
			self::assertStringContainsString( '"state":"already_scheduled"', $lines );
			self::assertStringContainsString( '"exception_code":"91"', $lines );
			foreach ( array( 'secret', 'private.internal', '/var/www', 'wp-cron.php' ) as $canary ) {
				self::assertStringNotContainsString( $canary, $lines );
			}
		} finally {
			$this->stop_capture( $capture_dir );
			unset( $GLOBALS['ran_booster_test_spawn_cron'], $GLOBALS['ran_booster_test_spawn_mode'], $GLOBALS['ran_booster_test_doing_cron_lock'] );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_request_runner_does_not_flag_spawn_failed_under_alternate_wp_cron(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process fixture simulating WordPress ALTERNATE_WP_CRON.
		define( 'ALTERNATE_WP_CRON', true );
		$GLOBALS['ran_booster_test_spawn_cron'] = static fn (): bool => false;
		require_once __DIR__ . '/DeploymentCoordinatorWakeupWordPressFunctions.php';

		list( $database, , $coordinator ) = $this->make_coordinator();
		list( $capture_dir, $capture )    = $this->start_capture();
		try {
			WordPressWorkerWakeupCron::reset();
			$database->rows[] = $this->queued_row( 1 );
			self::assertSame( 'scheduled', $coordinator->request_runner() );
			self::assertSame( 'already_scheduled', $coordinator->request_runner() );
			self::assertCount( 0, $capture->snapshot()['entries'] );
		} finally {
			$this->stop_capture( $capture_dir );
			unset( $GLOBALS['ran_booster_test_spawn_cron'] );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_last_worker_wakeup_option_reads_valid_timestamps_and_rejects_corrupt_values(): void {
		$GLOBALS['ran_booster_test_wakeup_options'] = array();
		require_once __DIR__ . '/DeploymentCoordinatorWakeupWordPressFunctions.php';

		self::assertNull( DeploymentCoordinator::last_worker_wakeup_at() );
		$GLOBALS['ran_booster_test_wakeup_options'][ DeploymentCoordinator::LAST_WORKER_WAKEUP_OPTION ] = 1788429600;
		self::assertSame( 1788429600, DeploymentCoordinator::last_worker_wakeup_at() );
		$GLOBALS['ran_booster_test_wakeup_options'][ DeploymentCoordinator::LAST_WORKER_WAKEUP_OPTION ] = '1788429700';
		self::assertSame( 1788429700, DeploymentCoordinator::last_worker_wakeup_at() );

		foreach ( array( 0, -5, '0', 'not-a-timestamp', '253402300800', array( 1788429600 ), 'ghp_secretcanary' ) as $invalid ) {
			$GLOBALS['ran_booster_test_wakeup_options'][ DeploymentCoordinator::LAST_WORKER_WAKEUP_OPTION ] = $invalid;
			self::assertNull( DeploymentCoordinator::last_worker_wakeup_at() );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_worker_records_non_autoloaded_wakeup_once_per_run_and_tolerates_write_failures(): void {
		$GLOBALS['ran_booster_worker_doing_cron']   = true;
		$GLOBALS['ran_booster_test_wakeup_options'] = array();
		$GLOBALS['ran_booster_test_wakeup_writes']  = array();
		require_once __DIR__ . '/DeploymentCoordinatorWakeupWordPressFunctions.php';

		list( $database, $attempts, $coordinator ) = $this->make_coordinator();

		// Empty cron tick records wake-up timestamp cleanly.
		$worker = new DeploymentWorker( $attempts, $coordinator, new WordPressWorkerWakeup( $attempts ) );
		$before = time();
		self::assertSame( 'empty', $worker->run_once()['status'] );
		$after    = time();
		$recorded = DeploymentCoordinator::last_worker_wakeup_at();
		self::assertNotNull( $recorded );
		self::assertGreaterThanOrEqual( $before, $recorded );
		self::assertLessThanOrEqual( $after, $recorded );
		self::assertSame(
			array(
				array(
					'option'   => DeploymentCoordinator::LAST_WORKER_WAKEUP_OPTION,
					'autoload' => false,
				),
			),
			$GLOBALS['ran_booster_test_wakeup_writes']
		);

		// Draining a queued attempt writes wake-up telemetry once in DeploymentWorker without a duplicate write in execute_claimed().
		$token                                     = 'gh:R_demo:11111111-1111-4111-8111-111111111111';
		$database->management['demo']              = $token;
		$database->management_rows['demo']         = array(
			'provider'               => 'gh',
			'provider_repository_id' => 'R_demo',
			'repository'             => 'owner/demo',
			'branch'                 => 'main',
			'private'                => 0,
			'credential_id'          => null,
			'subdirectory'           => null,
			'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
			'source'                 => 'branch',
			'source_revision'        => 1,
		);
		$GLOBALS['ran_booster_test_wakeup_writes'] = array();
		$database->rows[]                          = $this->queued_row( 1 );
		self::assertSame( 'processed', $worker->run_once()['status'] );
		self::assertCount( 1, $GLOBALS['ran_booster_test_wakeup_writes'] );

		// Option write throws are tolerated without breaking worker execution.
		$GLOBALS['ran_booster_test_wakeup_write_throw'] = true;
		$database->rows[]                               = $this->queued_row( 2 );
		self::assertSame( 'processed', $worker->run_once()['status'] );
	}

	/** @return array{0: AttemptRepositoryDatabase, 1: DeploymentAttemptRepository, 2: DeploymentCoordinator} */
	private function make_coordinator(): array {
		$database    = new AttemptRepositoryDatabase();
		$attempts    = new DeploymentAttemptRepository(
			$database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-12-18 12:00:00 UTC' ),
			database_lifecycle: $this->createStub( Database::class )
		);
		$coordinator = new DeploymentCoordinator(
			$attempts,
			$this->createStub( PluginRepository::class ),
			$this->createStub( ThemeRepository::class ),
			new ProviderRegistry(),
			new WordPressWorkerWakeup( $attempts ),
			sys_get_temp_dir() . '/ran-booster-wakeup-test-.maintenance',
			$this->createStub( WordPressUpdaterLock::class )
		);

		return array( $database, $attempts, $coordinator );
	}

	/** @return array{0: string, 1: TemporaryDebugCapture} */
	private function start_capture(): array {
		$capture_dir = sys_get_temp_dir() . '/ran-booster-spawn-capture-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture directory.
		self::assertTrue( mkdir( $capture_dir, 0700 ) );
		$capture = new TemporaryDebugCapture( $capture_dir . '/secrets.json', static fn (): int => 1766059200 );
		$capture->start();
		BoosterLogger::configure_capture( $capture );

		return array( $capture_dir, $capture );
	}

	private function stop_capture( string $capture_dir ): void {
		BoosterLogger::configure_capture( null );
		foreach ( array_filter( (array) glob( $capture_dir . '/*' ), 'is_string' ) as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove isolated fixture files.
			unlink( $file );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove isolated fixture directory.
		rmdir( $capture_dir );
	}

	/** @return array<string, int|string|null> */
	private function queued_row( int $id ): array {
		return array(
			'id'                      => $id,
			'correlation_id'          => str_pad( dechex( $id ), 32, 'a', STR_PAD_LEFT ),
			'source'                  => 'webhook',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'demo-plugin',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'provider'                => 'gh',
			'provider_repository_id'  => 'R_demo',
			'requested_ref'           => 'main',
			'resolved_ref'            => null,
			'delivery_id'             => 'delivery-' . $id,
			'delivery_digest'         => str_repeat( 'b', 64 ),
			'state'                   => 'queued',
			'mutation_started_at'     => null,
			'outcome_code'            => null,
			'request_json'            => '{"repository":"owner/demo","credential_id":null,"private":false,"configured_branch":"main","package_slug":"demo-plugin","subdirectory":null,"deployment_policy":"automatic","initiating_user_id":null,"maximum_artifact_bytes":52428800}',
			'created_at'              => '2026-12-18 11:55:00',
			'finished_at'             => null,
			'resolved_at'             => null,
			'resolved_by'             => null,
		);
	}
}
