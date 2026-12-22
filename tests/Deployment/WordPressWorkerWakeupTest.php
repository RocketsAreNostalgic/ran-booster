<?php
/**
 * Tests for scheduling the deployment worker through WP-Cron.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

require_once __DIR__ . '/WordPressWorkerWakeupCron.php';

use PHPUnit\Framework\TestCase;
use RAN\Booster;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Internal\CoreContainer;
use RAN\Logging\TemporaryDebugCapture;

require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';

final class WordPressWorkerWakeupTest extends TestCase {

	private WordPressWorkerWakeupDatabase $database;
	private WordPressWorkerWakeup $wakeup;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		WordPressWorkerWakeupCron::reset();
		$this->database = new WordPressWorkerWakeupDatabase();
		$this->wakeup   = new WordPressWorkerWakeup(
			new DeploymentAttemptRepository( $this->database, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) )
		);
	}

	public function test_no_queued_attempt_requires_no_wakeup(): void {
		self::assertSame( 'not_required', $this->wakeup->request() );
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
		$before                    = time();
		$this->database->queued_at = gmdate( 'Y-m-d H:i:s', $before + $offset );
		self::assertSame( 'scheduled', $this->wakeup->request() );
		self::assertCount( 1, WordPressWorkerWakeupCron::$events );
		$event = WordPressWorkerWakeupCron::$events[0];
		self::assertSame( WordPressWorkerWakeup::HOOK, $event->hook );
		self::assertSame( array(), $event->args );
		self::assertFalse( $event->schedule );
		self::assertLessThanOrEqual( time(), $event->timestamp );
		self::assertGreaterThanOrEqual( $offset <= 0 ? $before + $offset : $before, $event->timestamp );
	}

	public function test_existing_event_is_not_duplicated(): void {
		$this->database->queued_at           = gmdate( 'Y-m-d H:i:s', time() + 60 );
		WordPressWorkerWakeupCron::$events[] = $this->event( WordPressWorkerWakeup::HOOK, time() + 30 );

		self::assertSame( 'already_scheduled', $this->wakeup->request() );
		self::assertCount( 1, WordPressWorkerWakeupCron::$events );
	}

	public function test_queue_read_or_schedule_failure_is_unavailable(): void {
		$this->database->read_fails = true;
		self::assertSame( 'unavailable', $this->wakeup->request() );

		$this->database->read_fails                   = false;
		$this->database->queued_at                    = gmdate( 'Y-m-d H:i:s', time() + 60 );
		WordPressWorkerWakeupCron::$schedule_succeeds = false;
		// @phpstan-ignore staticMethod.alreadyNarrowedType (Repeat the assertion after external database filesystem or scheduler state changes; earlier narrowing must not replace the runtime check.)
		self::assertSame( 'unavailable', $this->wakeup->request() );
	}

	public function test_inspect_and_clear_affect_only_the_booster_hook(): void {
		WordPressWorkerWakeupCron::$events = array(
			$this->event( WordPressWorkerWakeup::HOOK, time() + 30 ),
			$this->event( 'another_plugin_event', time() + 30 ),
		);

		self::assertSame( 'scheduled', $this->wakeup->inspect()['status'] );
		self::assertTrue( $this->wakeup->clear() );
		self::assertCount( 1, WordPressWorkerWakeupCron::$events );
		self::assertSame( 'another_plugin_event', WordPressWorkerWakeupCron::$events[0]->hook );
	}

	public function test_activation_installs_schema_before_requesting_wakeup(): void {
		$wakeup    = new WordPressWorkerWakeupActivationWakeup();
		$schema    = new WordPressWorkerWakeupSchema( $wakeup );
		$container = new CoreContainer();
		$booster   = new Booster( $container );
		$container->bind( 'RAN\Storage\Database', $schema );
		$container->bind( WordPressWorkerWakeup::class, $wakeup );

		$container->bind( \RAN\Activity\ActivityStore::class, new \RAN\Activity\ActivityStore( new \stdClass() ) );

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
		$capture   = new TemporaryDebugCapture( $directory . '/secrets.json' );
		$wakeup    = new WordPressWorkerWakeupActivationWakeup();
		$container = new CoreContainer();
		$booster   = new Booster( $container );
		$container->bind( TemporaryDebugCapture::class, $capture );
		$container->bind( WordPressWorkerWakeup::class, $wakeup );

		try {
			$capture->start();
			self::assertTrue( $capture->append( '[ran-booster] retained during deactivation' ) );

			$booster->deactivate();

			$snapshot = $capture->snapshot();
			self::assertSame( 'retained', $snapshot['state'] );
			self::assertCount( 1, $snapshot['entries'] );
			self::assertSame( 1, $wakeup->clears );
		} finally {
			$capture->delete();
			foreach ( array( $directory . '/ran-booster-debug.php', $directory . '/ran-booster-debug.php.lock' ) as $path ) {
				if ( is_file( $path ) || is_link( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Disposable focused fixture cleanup.
					unlink( $path );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Disposable focused fixture cleanup.
			rmdir( $directory );
		}
	}

	public function test_activation_failure_uses_safe_actionable_wp_die_and_does_not_request_wakeup(): void {
		$wakeup          = new WordPressWorkerWakeupActivationWakeup();
		$schema          = new WordPressWorkerWakeupSchema( $wakeup );
		$container       = new CoreContainer();
		$booster         = new Booster( $container );
		$schema->failure = new \Error(
			'Database error for token secret-token at /srv/private/wp-content/db.php.'
		);
		$container->bind( 'RAN\Storage\Database', $schema );
		$container->bind( WordPressWorkerWakeup::class, $wakeup );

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

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class WordPressWorkerWakeupDatabase implements \RAN\Storage\SqlReadConnection {

	public string $prefix     = 'wp_';
	public string $last_error = '';
	public ?string $queued_at = null;
	public bool $read_fails   = false;

	public function db_server_info(): string {
		return '8.4.6';
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The wpdb fixture retains the prepare call signature while returning the controlled database result.
	public function prepare( string $query, mixed ...$arguments ): string {
		return $query;
	}

	/** @return list<object>|null */
	public function get_results( string $query ): ?array {
		if ( 'SHOW ENGINES' === $query ) {
			return array(
				(object) array(
					'Engine'  => 'InnoDB',
					'Support' => 'DEFAULT',
				),
			);
		}
		if ( $this->read_fails ) {
			return null;
		}

		return null === $this->queued_at ? array() : array( (object) array( 'created_at' => $this->queued_at ) );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class WordPressWorkerWakeupSchema {

	public int $installs        = 0;
	public ?\Throwable $failure = null;

	public function __construct( private WordPressWorkerWakeupActivationWakeup $wakeup ) {}

	public function install(): void {
		++$this->installs;

		if ( 0 !== $this->wakeup->requests ) {
			throw new \LogicException( 'Wakeup requested before schema installation.' );
		}

		if ( null !== $this->failure ) {
			throw $this->failure;
		}
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class WordPressWorkerWakeupActivationWakeup {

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
}
