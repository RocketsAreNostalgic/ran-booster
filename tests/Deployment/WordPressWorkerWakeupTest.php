<?php
/**
 * Tests for scheduling the deployment worker through WP-Cron.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

require_once __DIR__ . '/WordPressWorkerWakeupCron.php';

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\Booster;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Internal\CoreContainer;
use RAN\Logging\TemporaryDebugCapture;

require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';

/** Covers queue scheduling and the plugin lifecycle that starts and stops it. */
final class WordPressWorkerWakeupTest extends TestCase {

	#[Before]
	protected function set_up(): void {
		WordPressWorkerWakeupCron::reset();
	}

	/** Let the shared database handle readiness probes and supply only the queue result. */
	private function wakeup( ?int $queued_at = null, bool $read_fails = false ): WordPressWorkerWakeup {
		$database = new class( $queued_at, $read_fails ) extends \wpdb {
			public function __construct( private ?int $queued_at, private bool $read_fails ) {}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @return list<object>|null
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): ?array {
				if ( 'SHOW ENGINES' === $query ) {
					return parent::get_results( $query, $output );
				}
				if ( $this->read_fails ) {
					return null;
				}

				if ( null === $this->queued_at ) {
					return array();
				}

				return array( (object) array( 'created_at' => gmdate( 'Y-m-d H:i:s', $this->queued_at ) ) );
			}
		};

		return new WordPressWorkerWakeup(
			new DeploymentAttemptRepository( $database, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) )
		);
	}

	public function test_no_queued_attempt_requires_no_wakeup(): void {
		self::assertSame( 'not_required', $this->wakeup()->request() );
		self::assertSame( array(), WordPressWorkerWakeupCron::$events );
	}

	/** @return iterable<string, array{int}> */
	public static function queued_at_offset_cases(): iterable {
		yield 'past' => array( -30 );
		yield 'now' => array( 0 );
		yield 'future clock skew' => array( 60 );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'queued_at_offset_cases' )]
	public function test_queued_attempt_schedules_one_immediately_ready_args_free_single_event( int $offset ): void {
		$before = time();
		self::assertSame( 'scheduled', $this->wakeup( $before + $offset )->request() );
		self::assertCount( 1, WordPressWorkerWakeupCron::$events );
		$event = WordPressWorkerWakeupCron::$events[0];
		self::assertSame( WordPressWorkerWakeup::HOOK, $event->hook );
		self::assertSame( array(), $event->args );
		self::assertFalse( $event->schedule );
		self::assertLessThanOrEqual( time(), $event->timestamp );
		self::assertGreaterThanOrEqual( $offset <= 0 ? $before + $offset : $before, $event->timestamp );
	}

	public function test_existing_event_is_not_duplicated(): void {
		WordPressWorkerWakeupCron::$events[] = $this->event( WordPressWorkerWakeup::HOOK, time() + 30 );

		self::assertSame( 'already_scheduled', $this->wakeup( time() + 60 )->request() );
		self::assertCount( 1, WordPressWorkerWakeupCron::$events );
	}

	public function test_queue_read_or_schedule_failure_is_unavailable(): void {
		self::assertSame( 'unavailable', $this->wakeup( read_fails: true )->request() );

		WordPressWorkerWakeupCron::$schedule_succeeds = false;
		self::assertSame( 'unavailable', $this->wakeup( time() + 60 )->request() );
	}

	public function test_inspect_and_clear_affect_only_the_booster_hook(): void {
		WordPressWorkerWakeupCron::$events = array(
			$this->event( WordPressWorkerWakeup::HOOK, time() + 30 ),
			$this->event( 'another_plugin_event', time() + 30 ),
		);

		$wakeup = $this->wakeup();
		self::assertSame( 'scheduled', $wakeup->inspect()['status'] );
		self::assertTrue( $wakeup->clear() );
		self::assertCount( 1, WordPressWorkerWakeupCron::$events );
		self::assertSame( 'another_plugin_event', WordPressWorkerWakeupCron::$events[0]->hook );
	}

	public function test_activation_installs_schema_before_requesting_wakeup(): void {
		[ $booster, $wakeup, $schema ] = $this->plugin();

		$booster->activate();
		self::assertSame( 1, $schema->installs );
		self::assertSame( 1, $wakeup->requests );
		$booster->deactivate();
		self::assertSame( 1, $wakeup->clears );
	}

	public function test_deactivation_stops_and_retains_the_temporary_debug_capture(): void {
		$directory = sys_get_temp_dir() . '/ran-booster-deactivation-capture-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable focused fixture setup.
		self::assertTrue( mkdir( $directory, 0700 ) );
		try {
			$capture              = new TemporaryDebugCapture( $directory . '/secrets.json' );
			[ $booster, $wakeup ] = $this->plugin( capture: $capture );
			$capture->start();
			self::assertTrue( $capture->append( '[ran-booster] retained during deactivation' ) );

			$booster->deactivate();

			$snapshot = $capture->snapshot();
			self::assertSame( 'retained', $snapshot['state'] );
			self::assertCount( 1, $snapshot['entries'] );
			self::assertSame( 1, $wakeup->clears );
		} finally {
			foreach ( new \FilesystemIterator( $directory ) as $file ) {
				$path = (string) $file;
				if ( is_link( $path ) || is_file( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Disposable focused fixture cleanup.
					unlink( $path );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Disposable focused fixture cleanup.
			rmdir( $directory );
		}
	}

	public function test_activation_failure_uses_safe_actionable_wp_die_and_does_not_request_wakeup(): void {
		$failure                       = new \Error( 'Database error for token secret-token at /srv/private/wp-content/db.php.' );
		[ $booster, $wakeup, $schema ] = $this->plugin( $failure );

		try {
			$booster->activate();
			self::fail( 'Activation failure should terminate through wp_die().' );
		} catch ( \RuntimeException $exception ) {
			self::assertStringContainsString( 'Confirm that the WordPress database user can create and update InnoDB plugin tables', $exception->getMessage() );
			self::assertStringContainsString( 'WordPress left the plugin inactive', $exception->getMessage() );
			self::assertStringNotContainsString( 'secret-token', $exception->getMessage() );
			self::assertStringNotContainsString( '/srv/private', $exception->getMessage() );
		}

		self::assertSame( 1, $schema->installs );
		self::assertSame( 0, $wakeup->requests );
	}

	/**
	 * Record activation order and deactivation calls without running the worker.
	 *
	 * @return array{Booster, object{requests: int, clears: int}, object{installs: int}}
	 */
	private function plugin( ?\Throwable $failure = null, ?TemporaryDebugCapture $capture = null ): array {
		$wakeup    = new class() {
			public int $requests = 0;
			public int $clears   = 0;

			public function request(): string {
				++$this->requests;

				return 'not_required';
			}

			public function clear(): bool {
				++$this->clears;

				return true;
			}
		};
		$schema    = new class( $wakeup, $failure ) {
			public int $installs = 0;

			/** @param object{requests: int} $wakeup */
			public function __construct( private object $wakeup, private ?\Throwable $failure ) {}

			public function install(): void {
				++$this->installs;
				if ( 0 !== $this->wakeup->requests ) {
					throw new \LogicException( 'Wakeup requested before schema installation.' );
				}
				if ( null !== $this->failure ) {
					throw $this->failure;
				}
			}
		};
		$container = new CoreContainer();
		$booster   = new Booster( $container );
		$container->bind( 'RAN\Storage\Database', $schema );
		$container->bind( WordPressWorkerWakeup::class, $wakeup );
		$container->bind( \RAN\Activity\ActivityStore::class, new \RAN\Activity\ActivityStore( new \stdClass() ) );
		if ( null !== $capture ) {
			$container->bind( TemporaryDebugCapture::class, $capture );
		}

		return array( $booster, $wakeup, $schema );
	}

	/** @return object{hook: string, timestamp: int, args: array<array-key, mixed>, schedule: false} */
	private function event( string $hook, int $timestamp ): object {
		return (object) array(
			'hook'      => $hook,
			'timestamp' => $timestamp,
			'args'      => array(),
			'schedule'  => false,
		);
	}
}
