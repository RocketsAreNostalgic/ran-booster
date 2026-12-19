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
use RAN\Deployment\DeploymentRequest;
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
	public function test_request_runner_surfaces_spawn_cron_failures_and_skips_spawn_when_not_required(): void {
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

		$capture_dir = sys_get_temp_dir() . '/ran-booster-spawn-capture-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture directory.
		self::assertTrue( mkdir( $capture_dir, 0700 ) );
		$capture = new TemporaryDebugCapture( $capture_dir . '/secrets.json', static fn (): int => 1766059200 );
		$capture->start();
		BoosterLogger::configure_capture( $capture );
		try {
			// Empty queue: returns not_required and does not invoke spawn_cron().
			WordPressWorkerWakeupCron::reset();
			self::assertSame( 'not_required', $coordinator->request_runner() );
			self::assertSame( 0, $spawn_calls );

			// Queue one attempt so wakeup schedules the cron event, then simulate spawn_cron() returning false.
			$database->rows[] = $this->queued_row( 1 );
			self::assertSame( 'spawn_failed', $coordinator->request_runner() );
			self::assertSame( 1, $spawn_calls );
			self::assertCount( 1, WordPressWorkerWakeupCron::$events, 'Scheduling invariant must remain intact when spawn_cron() returns false.' );

			// Simulate spawn_cron() throwing while the event is already scheduled.
			$GLOBALS['ran_booster_test_spawn_mode'] = 'throw';
			self::assertSame( 'spawn_failed', $coordinator->request_runner() );
			self::assertSame( 2, $spawn_calls );
			self::assertCount( 1, WordPressWorkerWakeupCron::$events, 'Existing cron schedule must remain intact when spawn_cron() throws.' );

			// Successful spawn preserves the underlying already_scheduled status.
			$GLOBALS['ran_booster_test_spawn_mode'] = 'true';
			self::assertSame( 'already_scheduled', $coordinator->request_runner() );
			self::assertSame( 3, $spawn_calls );

			$entries = $capture->snapshot()['entries'];
			self::assertCount( 2, $entries );
			$lines = implode( "\n", array_column( $entries, 'line' ) );
			self::assertStringContainsString( 'deployment worker cron spawn failed', $lines );
			self::assertStringContainsString( '"step":"deployment_worker"', $lines );
			self::assertStringContainsString( '"reason":"failed"', $lines );
			self::assertStringContainsString( '"state":"scheduled"', $lines );
			self::assertStringContainsString( '"state":"already_scheduled"', $lines );
			self::assertStringContainsString( '"exception_code":"91"', $lines );
			foreach ( array( 'secret', 'private.internal', '/var/www', 'wp-cron.php' ) as $canary ) {
				self::assertStringNotContainsString( $canary, $lines );
			}
		} finally {
			BoosterLogger::configure_capture( null );
			unset( $GLOBALS['ran_booster_test_spawn_cron'], $GLOBALS['ran_booster_test_spawn_mode'] );
			foreach ( array_filter( (array) glob( $capture_dir . '/*' ), 'is_string' ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove isolated fixture files.
				unlink( $file );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove isolated fixture directory.
			rmdir( $capture_dir );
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
	public function test_execute_claimed_records_non_autoloaded_wakeup_and_tolerates_write_failures(): void {
		$GLOBALS['ran_booster_worker_doing_cron']   = true;
		$GLOBALS['ran_booster_test_wakeup_options'] = array();
		$GLOBALS['ran_booster_test_wakeup_writes']  = array();
		require_once __DIR__ . '/DeploymentCoordinatorWakeupWordPressFunctions.php';

		$database = new AttemptRepositoryDatabase();
		$token    = 'gh:R_demo:11111111-1111-4111-8111-111111111111';
		foreach ( array( 'demo', 'demo2' ) as $slug ) {
			$database->management[ $slug ]      = $token;
			$database->management_rows[ $slug ] = array(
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
		}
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

		$request_one = new DeploymentRequest( 'owner/demo', null, false, 'main', 'demo', null, DeploymentPolicy::AUTOMATIC, null, 52428800, 'demo', $token );
		$attempt     = $attempts->admit_and_claim_manual( 'update', 'plugin', 'gh', 'R_demo', $request_one, 'main', 'branch', 1 );
		$before      = time();
		$coordinator->execute_claimed( $attempt );
		$after = time();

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

		// Option write throws must never disrupt execute_claimed().
		$GLOBALS['ran_booster_test_wakeup_write_throw'] = true;
		$request_two                                    = new DeploymentRequest( 'owner/demo', null, false, 'main', 'demo2', null, DeploymentPolicy::AUTOMATIC, null, 52428800, 'demo2', $token );
		$attempt_two                                    = $attempts->admit_and_claim_manual( 'update', 'plugin', 'gh', 'R_demo', $request_two, 'main', 'branch', 1 );
		$outcome                                        = $coordinator->execute_claimed( $attempt_two );
		self::assertNotSame( '', $outcome->get_code() );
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
