<?php
/**
 * Unit tests for WordPressUpdaterLock ownership, lease contention, and storage failure propagation.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RuntimeException;

require_once __DIR__ . '/../Deployment/AttemptRepositoryDatabase.php';

/** Verifies WordPressUpdaterLock ownership records, lease expiry, contention refusal, and storage-failure boundaries. */
final class WordPressUpdaterLockTest extends TestCase {
	use AssertsExceptions;
	use CapturesBoosterLog;

	private const string LOCK_OPTION = 'auto_updater.lock';
	private const string OWNER       = 'ran_booster_updater_lock_owner';

	private AttemptRepositoryDatabase $database;
	private mixed $previous_database;

	#[Before]
	protected function prepare_database(): void {
		$this->previous_database = $GLOBALS['wpdb'] ?? null;
		$this->database          = new AttemptRepositoryDatabase();
		$this->set_wpdb( $this->database );
		$GLOBALS['ran_booster_attempt_cache_deletes'] = array();
	}

	#[After]
	protected function restore_database(): void {
		WordPressUpdaterLock::take_refusal();
		$this->set_wpdb( $this->previous_database );
	}

	public function test_run_preserves_result_identity_and_invalidates_both_caches_on_acquire_and_release(): void {
		$lock   = new WordPressUpdaterLock();
		$result = new \stdClass();
		self::assertSame(
			$result,
			$lock->run(
				function () use ( $result, $lock ): object {
					self::assertSame( $this->database->option_rows[ self::LOCK_OPTION ], $lock->current_token() );
					return $result;
				}
			)
		);
		self::assertSame( array(), $this->database->option_rows );
		self::assertSame( array( array( self::LOCK_OPTION, 'options' ), array( 'notoptions', 'options' ), array( self::LOCK_OPTION, 'options' ), array( 'notoptions', 'options' ) ), $GLOBALS['ran_booster_attempt_cache_deletes'] );
	}

	public function test_stale_reclamation_dispatches_release_with_the_observed_token(): void {
		$stale    = (string) ( time() - 7200 );
		$released = array();
		$this->database->option_rows[ self::LOCK_OPTION ] = $stale;
		$lock  = $this->lock_with(
			on_release: static function ( string $token, callable $parent_release ) use ( &$released ): bool {
				$released[] = $token;
				return $parent_release( $token );
			}
		);
		$token = $lock->acquire();
		self::assertSame( array( $stale ), $released );
		self::assertNotSame( $stale, $token );
		self::assertSame( array( $token, true ), array( $this->database->option_rows[ self::LOCK_OPTION ], $lock->release( $token ) ) );
	}

	public function test_current_token_is_read_only_and_contention_preserves_existing_tokens(): void {
		$lock  = new WordPressUpdaterLock();
		$fresh = (string) ( time() + 600 );
		$this->database->option_rows[ self::LOCK_OPTION ] = $fresh;
		self::assertSame( array( $fresh, false, $fresh ), array( $lock->current_token(), $lock->release( 'foreign-token' ), $this->database->option_rows[ self::LOCK_OPTION ] ) );
		foreach ( array( 'malformed', (string) ( time() - 7200 ) ) as $inactive ) {
			$this->database->option_rows[ self::LOCK_OPTION ] = $inactive;
			self::assertSame( array( null, $inactive ), array( $lock->current_token(), $this->database->option_rows[ self::LOCK_OPTION ] ) );
		}
		foreach ( array( 'malformed', $fresh ) as $held ) {
			$this->database->option_rows[ self::LOCK_OPTION ] = $held;
			$this->assert_acquire_refused( $lock );
			self::assertSame( $held, $this->database->option_rows[ self::LOCK_OPTION ] );
		}
		self::assertSame( array(), $GLOBALS['ran_booster_attempt_cache_deletes'] );
	}

	public function test_storage_failures_and_invalid_wpdb_fail_closed_without_database_details(): void {
		$lock                                = new WordPressUpdaterLock();
		$this->database->fail_query_contains = 'INSERT IGNORE';
		$this->assert_core_storage_failure( $lock->acquire( ... ), BranchFailure::class );
		$this->database->fail_query_contains = null;
		$this->database->fail_reads          = true;
		$this->assert_core_storage_failure( $lock->current_token( ... ), BranchFailure::class );
		$this->database->fail_reads                       = false;
		$this->database->fail_query_contains              = 'DELETE FROM';
		$this->database->option_rows[ self::LOCK_OPTION ] = '1700000000';
		$this->assert_core_storage_failure( static fn (): bool => $lock->release( '1700000000' ), BranchFailure::class );
		self::assertSame( '1700000000', $this->database->option_rows[ self::LOCK_OPTION ] );

		$magic = new class() {
			public int $reads = 0;
			public function __get( string $name ): string {
				++$this->reads;
				return 'options' === $name ? 'wp_options' : '';
			}
		};
		foreach ( array( null, new \stdClass(), $magic ) as $host ) {
			$this->set_wpdb( $host );
			$this->assert_core_storage_failure( $lock->acquire( ... ) );
			$this->assert_core_storage_failure( $lock->current_token( ... ), BranchFailure::class );
			$this->assert_core_storage_failure( static fn (): bool => $lock->release( 'token' ), BranchFailure::class );
		}
		self::assertSame( 0, $magic->reads );
	}

	/** @return array<string, array{string|\Throwable, bool|\Throwable|null, ?string, ?string, string}> */
	public static function run_exception_cases(): array {
		return array(
			'callback exception preserves identity'  => array( 'subclass-token', true, null, null, 'callback' ),
			'named acquisition keeps cause'          => array( new RuntimeException( 'acquisition failure' ), null, 'custom acquisition', null, 'acquire' ),
			'named release keeps failed op as cause' => array( 'subclass-token', new RuntimeException( 'release failure' ), null, 'custom release', 'release' ),
		);
	}

	#[DataProvider( 'run_exception_cases' )]
	public function test_run_preserves_exception_identity_messages_and_causes( string|\Throwable $acquire, bool|\Throwable|null $release, ?string $acquire_message, ?string $release_message, string $mode ): void {
		$lock      = $this->mock_lock( $acquire, $release );
		$operation = new RuntimeException( 'operation failure' );
		$callback  = 'acquire' === $mode ? static fn () => self::fail( 'Acquisition failed before this operation.' ) : static fn () => throw $operation;
		$caught    = self::assert_throws( RuntimeException::class, static fn () => $lock->run( $callback, acquire_failure_message: $acquire_message, release_failure_message: $release_message ), expected_message: $acquire_message ?? $release_message );
		self::assertSame( 'acquire' === $mode ? $acquire : $operation, 'callback' === $mode ? $caught : $caught->getPrevious() );
	}

	#[TestWith( array( true, 'release_failed' ), 'thrown' )]
	#[TestWith( array( false, 'not_released' ), 'refused' )]
	public function test_run_keeps_the_failed_operation_as_cause_when_release_fails_without_a_message( bool $throws, string $expected_event ): void {
		$operation_failure = new RuntimeException( 'operation failure' );
		$lock              = $this->mock_lock( 'subclass-token', $throws ? new RuntimeException( 'release failure' ) : false );
		$logged            = $this->logged_lines(
			static function () use ( $lock, $operation_failure ): void {
				$caught = self::assert_throws( RuntimeException::class, static fn () => $lock->run( static fn () => throw $operation_failure ), 'A failed release must not be hidden.', 'The WordPress updater lock could not be released.' );
				self::assertSame( $operation_failure, $caught->getPrevious() );
			}
		);
		self::assertSame( array( sprintf( '[ran-booster] updater lock release failed {"step":"updater_lock_release","event":"%s","outcome_code":"operation_failed"}', $expected_event ) ), $logged );
	}

	public function test_core_accepts_and_issues_the_branch_updater_token_grammar(): void {
		$lock     = new WordPressUpdaterLock();
		$upstream = $lock->acquire();
		self::assertMatchesRegularExpression( '/\A[0-9]+\.[0-9]{27}\z/D', $upstream );
		self::assertSame( array( $upstream, true ), array( $lock->current_token(), $lock->release( $upstream ) ) );
	}

	public function test_core_and_the_branch_updater_agree_on_a_fractional_row_at_the_expiry_cutoff(): void {
		do {
			$now     = time();
			$lock    = $this->lock_with( $now );
			$cutoff  = $now - 3600;
			$results = array();
			foreach ( array(
				'live_after_cutoff' => ( $cutoff + 1 ) . '.000000000000000000000000000',
				'fractional_cutoff' => $cutoff . '.500000000000000000000000000',
				'integer_cutoff'    => (string) $cutoff,
				'leading_zero'      => '0' . $cutoff,
				'overflow_int'      => '9999999999999999999',
			) as $label => $row ) {
				$this->database->option_rows[ self::LOCK_OPTION ] = $row;
				$blocking      = $lock->is_occupied( false );
				$upstream_live = $row === $lock->current_token();
				try {
					$lock->acquire();
					$reclaimed = true;
				} catch ( RuntimeException $failure ) {
					self::assertSame( 'The WordPress updater is already running.', $failure->getMessage() );
					$reclaimed = false;
				}
				unset( $this->database->option_rows[ self::OWNER ] );
				$results[ $label ] = array( $blocking, $upstream_live, $reclaimed );
			}
		} while ( time() !== $now );
		self::assertSame(
			array(
				'live_after_cutoff' => array( true, true, false ),
				'fractional_cutoff' => array( false, false, true ),
				'integer_cutoff'    => array( false, false, true ),
				'leading_zero'      => array( true, false, false ),
				'overflow_int'      => array( true, false, false ),
			),
			$results
		);
	}

	public function test_every_booster_acquisition_records_its_owner_and_release_removes_it(): void {
		$lock  = $this->lock_with( 1700000000 );
		$token = $lock->acquire( 'branch_deployment' );
		self::assertSame( $token . '|branch_deployment|1700000000', $this->database->option_rows[ self::OWNER ] );
		self::assertSame(
			array(
				'token'      => $token,
				'operation'  => 'branch_deployment',
				'started_at' => 1700000000,
			),
			$lock->recorded_owner()
		);
		self::assertSame( array( true, array() ), array( $lock->release( $token ), $this->database->option_rows ) );

		foreach ( array( WordPressUpdaterLock::DEFAULT_OPERATION, 'Not A Code' ) as $input ) {
			$token = $lock->acquire( $input );
			self::assertSame( array( $token . '|package_operation|1700000000', WordPressUpdaterLock::DEFAULT_OPERATION, true ), array( $this->database->option_rows[ self::OWNER ], $lock->recorded_owner()['operation'] ?? null, $lock->release( $token ) ) );
		}

		$seen = null;
		$lock->run(
			static function () use ( $lock, &$seen ): void {
				$seen = $lock->recorded_owner()['operation'] ?? null;
			},
			owner_operation: 'extension_install'
		);
		self::assertSame( array( 'extension_install', array() ), array( $seen, $this->database->option_rows ) );
	}

	public function test_a_lock_the_record_does_not_name_is_never_shown_or_released(): void {
		$lock   = new WordPressUpdaterLock();
		$token  = $lock->acquire();
		$record = $this->database->option_rows[ self::OWNER ];
		foreach ( array(
			(string) time() => $record,
			$token          => $token . '|package_operation',
		) as $row => $owner ) {
			$this->database->option_rows[ self::LOCK_OPTION ] = (string) $row;
			$this->database->option_rows[ self::OWNER ]       = $owner;
			self::assertSame( array( null, false, (string) $row ), array( $lock->recorded_owner(), $lock->release_recorded_owner( $token ), $this->database->option_rows[ self::LOCK_OPTION ] ) );
		}
		unset( $this->database->option_rows[ self::LOCK_OPTION ] );
		self::assertNull( $lock->recorded_owner() );

		$this->database->option_rows[ self::LOCK_OPTION ] = $token;
		$this->database->option_rows[ self::OWNER ]       = $record;
		self::assertSame( array( false, $token, true, array() ), array( $lock->release_recorded_owner( $token . '1' ), $this->database->option_rows[ self::LOCK_OPTION ], $lock->release_recorded_owner( $token ), $this->database->option_rows ) );
	}

	public function test_a_lost_owner_record_keeps_the_lock_and_shows_no_owner(): void {
		foreach ( array(
			'fail_query_contains' => 'Not a code <b>',
			'zero_query_contains' => 'package_operation',
		) as $failure => $operation ) {
			$database               = $this->database;
			$database->{$failure}   = 'ON DUPLICATE KEY UPDATE';
			$database->before_query = static function ( string $query ) use ( $database ): void {
				$database->last_error = str_contains( $query, 'ON DUPLICATE KEY UPDATE' ) ? 'database details must not escape' : '';
			};
			$lock                   = new WordPressUpdaterLock();
			$token                  = '';
			$logged                 = $this->logged_lines(
				static function () use ( $lock, $operation, &$token ): void {
					$token = $lock->acquire( $operation );
				}
			);
			$database->{$failure}   = null;
			$database->before_query = null;
			$database->last_error   = '';
			self::assertSame( array( '[ran-booster] updater lock owner not recorded {"step":"updater_lock_owner","operation":"package_operation","event":"write_failed"}' ), $logged, $failure );
			self::assertArrayNotHasKey( self::OWNER, $database->option_rows );
			self::assertSame( array( $token, null, true ), array( $database->option_rows[ self::LOCK_OPTION ], $lock->recorded_owner(), $lock->release( $token ) ) );
		}
	}

	public function test_a_request_that_lost_the_lock_before_recording_its_owner_never_runs_the_operation(): void {
		$other  = '1700000000.' . str_repeat( '7', 27 );
		$paused = false;
		$lock   = $this->lock_with(
			now: function () use ( $other, &$paused ): int {
				if ( ! $paused && isset( $this->database->option_rows[ self::LOCK_OPTION ] ) ) {
					$paused = true;
					$this->database->option_rows[ self::LOCK_OPTION ] = $other;
					$this->database->option_rows[ self::OWNER ]       = $other . '|package_operation|1700000000';
				}
				return time();
			}
		);
		$ran    = array();
		$logged = $this->logged_lines(
			static function () use ( $lock, &$ran ): void {
				$ran[] = self::assert_throws(
					RuntimeException::class,
					static fn () => $lock->run(
						static function () use ( &$ran ): void {
							$ran[] = 'operation';
						}
					),
					expected_message: 'The WordPress updater is already running.'
				)->getMessage();
			}
		);
		self::assertSame(
			array( array( 'The WordPress updater is already running.' ), array( '[ran-booster] updater lock owner not recorded {"step":"updater_lock_owner","operation":"package_operation","event":"ownership_lost"}' ), $other, $other . '|package_operation|1700000000', null ),
			array( $ran, $logged, $this->database->option_rows[ self::LOCK_OPTION ], $this->database->option_rows[ self::OWNER ], WordPressUpdaterLock::take_refusal() )
		);
	}

	public function test_stale_reclamation_release_override_failures_preserve_identity_or_reclassify_storage_causes(): void {
		$stale = (string) ( time() - 7200 );

		// 1. Ordinary override exception propagates without reclassification.
		$this->database->option_rows[ self::LOCK_OPTION ] = $stale;
		$ordinary = new RuntimeException( 'ordinary release callback' );
		$seen     = '';
		$lock     = $this->lock_with(
			on_release: static function ( string $token ) use ( $ordinary, &$seen ): never {
				$seen = $token;
				throw $ordinary;
			}
		);
		self::assertSame( array( $ordinary, $stale ), array( self::assert_throws( RuntimeException::class, $lock->acquire( ... ), 'An ordinary override exception must propagate without reclassification.' ), $seen ) );

		// 2. Foreign BranchFailure storage failure is reclassified to DeploymentStorageFailure.
		$this->database->option_rows[ self::LOCK_OPTION ] = $stale;
		$this->assert_core_storage_failure( $this->lock_with( on_release: static fn ( string $token ): never => throw BranchFailure::ambiguous( FailureReason::LOCK_STORAGE, $token ) )->acquire( ... ), BranchFailure::class );

		// 3. Nested database root cause is preserved without leaking secrets in the outer message.
		$this->database->option_rows[ self::LOCK_OPTION ] = $stale;
		$root_cause                                       = new RuntimeException( 'MySQL server has gone away: secret-db-canary' );
		$failure = self::assert_throws( DeploymentStorageFailure::class, $this->lock_with( on_release: static fn (): never => throw BranchFailure::ambiguous( FailureReason::LOCK_STORAGE, 'WordPress updater database is unavailable.', $root_cause ) )->acquire( ... ), 'Nested lock storage failure must fail closed.', DeploymentStorageFailure::unavailable()->getMessage() );
		self::assertStringNotContainsString( 'secret-db-canary', $failure->getMessage() );
		$branch_cause = $failure->getPrevious();
		self::assertInstanceOf( BranchFailure::class, $branch_cause );
		self::assertSame( $root_cause, $branch_cause->getPrevious() );
	}

	public function test_is_occupied_and_empty_or_malformed_lock_rows_fail_closed_like_wordpress_wpdb(): void {
		$now  = 1700000000;
		$lock = $this->lock_with( $now );
		self::assertSame( array( false, false ), array( $lock->is_occupied(), $lock->is_occupied( false ) ) );

		$expired = (string) ( $now - 7200 );
		$this->database->option_rows[ self::LOCK_OPTION ] = $expired;
		self::assertSame( array( true, $expired, false, null ), array( $lock->is_occupied(), WordPressUpdaterLock::take_refusal(), $lock->is_occupied( false ), WordPressUpdaterLock::take_refusal() ) );

		foreach ( array( (string) ( $now - 60 ), 'malformed', '' ) as $blocking ) {
			$this->database->option_rows[ self::LOCK_OPTION ] = $blocking;
			self::assertSame( array( true, $blocking ), array( $lock->is_occupied( false ), WordPressUpdaterLock::take_refusal() ) );
		}

		// WordPress wpdb::get_var() returns null for option_value = '', while get_row(..., 'ARRAY_A') returns the row.
		$this->database->option_rows[ self::LOCK_OPTION ] = '';
		$query = $this->database->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', 'wp_options', self::LOCK_OPTION );
		self::assertSame( array( null, array( 'option_value' => '' ) ), array( $this->database->get_var( $query ), $this->database->get_row( $query, 'ARRAY_A' ) ) );

		// Empty, SQL NULL, and non-string option_value rows all fail closed.
		foreach ( array(
			'empty'    => array( null, 'An empty auto_updater.lock row must fail closed.' ),
			'sql null' => array( $this->wpdb_returning_row( array( 'option_value' => null ) ), 'A malformed non-string auto_updater.lock row must fail closed.' ),
			'integer'  => array( $this->wpdb_returning_row( array( 'option_value' => 42 ) ), 'A malformed non-string auto_updater.lock row must fail closed.' ),
		) as [ $wpdb_override, $fail_message ] ) {
			if ( null !== $wpdb_override ) {
				$this->set_wpdb( $wpdb_override );
			}
			self::assertSame( array( true, '', true, '' ), array( $lock->is_occupied( true ), WordPressUpdaterLock::take_refusal(), $lock->is_occupied( false ), WordPressUpdaterLock::take_refusal() ) );
			$this->assert_acquire_refused( $lock, $fail_message );
			if ( null === $wpdb_override ) {
				self::assertSame( '', $this->database->option_rows[ self::LOCK_OPTION ] );
			}
		}

		$this->set_wpdb( $this->wpdb_returning_row( array() ) );
		$this->assert_core_storage_failure( static fn (): bool => $lock->is_occupied() );
	}

	/**
	 * @param callable(): void $action
	 * @return list<string>
	 */
	private function logged_lines( callable $action ): array {
		$this->start_log_capture();
		try {
			$action();
			return $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}
	}

	private function mock_lock( string|\Throwable $acquire, bool|\Throwable|null $release ): WordPressUpdaterLock {
		$lock           = $this->createMock( WordPressUpdaterLock::class );
		$acquire_expect = $lock->expects( self::once() )->method( 'acquire' );
		$acquire instanceof \Throwable ? $acquire_expect->willThrowException( $acquire ) : $acquire_expect->willReturn( $acquire );
		if ( null === $release ) {
			$lock->expects( self::never() )->method( 'release' );
		} else {
			$release_expect = $lock->expects( self::once() )->method( 'release' )->with( $acquire );
			$release instanceof \Throwable ? $release_expect->willThrowException( $release ) : $release_expect->willReturn( $release );
		}
		return $lock;
	}

	/**
	 * @param int|(callable(): int)|null                          $now
	 * @param (callable(string, callable(string): bool): bool)|null $on_release
	 */
	private function lock_with( int|callable|null $now = null, ?callable $on_release = null ): WordPressUpdaterLock {
		$now_cb     = is_int( $now ) ? static fn (): int => $now : ( null === $now ? null : \Closure::fromCallable( $now ) );
		$release_cb = null === $on_release ? null : \Closure::fromCallable( $on_release );

		return new class( $now_cb, $release_cb ) extends WordPressUpdaterLock {
			/**
			 * @param (\Closure(): int)|null                              $now_cb
			 * @param (\Closure(string, callable(string): bool): bool)|null $release_cb
			 */
			public function __construct( private ?\Closure $now_cb, private ?\Closure $release_cb ) {
				parent::__construct();
			}
			protected function now(): int {
				return null !== $this->now_cb ? ( $this->now_cb )() : parent::now();
			}
			public function release( string $token ): bool {
				return null !== $this->release_cb ? ( $this->release_cb )( $token, parent::release( ... ) ) : parent::release( $token );
			}
		};
	}

	private function set_wpdb( mixed $database ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated lock test swaps the WordPress database boundary.
		$GLOBALS['wpdb'] = $database;
	}

	/** @param array<string, mixed> $row */
	private function wpdb_returning_row( array $row ): object {
		return new class( $row ) {
			public string $options    = 'wp_options';
			public string $last_error = '';
			/** @param array<string, mixed> $row */
			public function __construct( private array $row ) {}
			public function prepare( string $query, mixed ...$args ): string {
				unset( $args );
				return $query;
			}
			public function query( string $query ): int {
				unset( $query );
				return 0;
			}
			/** @return array<string, mixed> */
			public function get_row( string $query, string $output = 'OBJECT' ): array {
				unset( $query, $output );
				return $this->row;
			}
		};
	}

	private function assert_acquire_refused( WordPressUpdaterLock $lock, string $fail_message = 'An occupied updater lock must not admit another owner.' ): void {
		self::assert_throws( RuntimeException::class, $lock->acquire( ... ), $fail_message, 'The WordPress updater is already running.' );
	}

	/**
	 * @param callable(): mixed             $operation
	 * @param class-string<\Throwable>|null $expected_previous_class
	 */
	private function assert_core_storage_failure( callable $operation, ?string $expected_previous_class = null ): void {
		$failure = self::assert_throws( DeploymentStorageFailure::class, $operation, 'Uncertain database access must fail closed.', DeploymentStorageFailure::unavailable()->getMessage() );
		self::assertSame( 0, $failure->getCode() );
		null === $expected_previous_class ? self::assertNull( $failure->getPrevious() ) : self::assertInstanceOf( $expected_previous_class, $failure->getPrevious() );
	}
}
