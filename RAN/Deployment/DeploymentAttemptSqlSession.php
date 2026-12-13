<?php
/**
 * Session-checked SQL transport, deadlock-retried transactions, and capacity pruning for deployment attempts.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Deployment;

use Closure;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use RAN\Storage\Database;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\Storage\DeploymentWriteConnection;
use RAN\Storage\SqlReadConnection;
use Throwable;

/**
 * Owns checked database reads, verified inserts/updates, session-bound transactions, and row-capacity pruning.
 *
 * @internal Deployment persistence collaborator owned by Core.
 */
final readonly class DeploymentAttemptSqlSession {

	public const string ISOLATION_SERIALIZABLE   = 'SERIALIZABLE';
	public const string ISOLATION_READ_COMMITTED = 'READ COMMITTED';

	private const int DEADLOCK_RETRY_LIMIT  = 4;
	private const string PRUNABLE_SQL_WHERE = "(state IN ('succeeded','failed') OR (state = 'needs_attention' AND resolved_at IS NOT NULL AND resolved_by IS NOT NULL))";

	/** @var Closure(): DateTimeImmutable */
	private Closure $clock;
	/** @var (Closure(bool): void)|null */
	private ?Closure $on_settle;

	/**
	 * @param callable(): DateTimeImmutable $clock
	 * @param (callable(bool): void)|null   $on_settle
	 */
	public function __construct(
		private ?object $database,
		private string $table_name,
		callable $clock,
		private Database $database_lifecycle,
		?callable $on_settle = null
	) {
		$this->clock     = Closure::fromCallable( $clock );
		$this->on_settle = null === $on_settle ? null : Closure::fromCallable( $on_settle );
	}

	/**
	 * Execute one session-checked transaction with bounded retry on pre-commit InnoDB 1213 deadlocks.
	 *
	 * Never retries after COMMIT is attempted or on non-deadlock persistence or domain failures.
	 *
	 * @template TResult
	 * @param callable(): TResult         $operation
	 * @param (callable(bool): void)|null $on_commit_state
	 * @return TResult
	 */
	public function transaction( callable $operation, ?string $isolation = null, bool $retry_deadlock = false, ?callable $on_commit_state = null ): mixed {
		if ( null !== $on_commit_state ) {
			$on_commit_state( false );
		}
		$this->require_storage_support();
		$database     = $this->write_connection();
		$max_attempts = $retry_deadlock ? self::DEADLOCK_RETRY_LIMIT : 1;
		for ( $attempt_number = 1; $attempt_number <= $max_attempts; ++$attempt_number ) {
			$this->clear_database_error( $database );
			// wpdb can reconnect and replay statements. Only the session that starts this transaction has its marker.
			$marker = bin2hex( random_bytes( 16 ) );
			$set    = $database->prepare( 'SET @ran_booster_deployment_session = %s', $marker );
			$check  = $database->prepare( 'SELECT 1 WHERE @ran_booster_deployment_session = %s', $marker );
			if ( false === $database->query( $set ) ) {
				throw DeploymentStorageFailure::unavailable();
			}
			if ( ( self::ISOLATION_SERIALIZABLE === $isolation || self::ISOLATION_READ_COMMITTED === $isolation )
				&& false === $database->query( 'SET TRANSACTION ISOLATION LEVEL ' . $isolation ) ) {
				throw DeploymentStorageFailure::unavailable();
			}
			if ( false === $database->query( 'START TRANSACTION' ) ) {
				throw DeploymentStorageFailure::unavailable();
			}
			$commit_attempted = false;
			if ( null !== $on_commit_state ) {
				$on_commit_state( false );
			}
			try {
				try {
					$session_ready = 1 === $database->query( $check );
				} catch ( Throwable ) {
					$session_ready = false;
				}
				if ( ! $session_ready ) {
					throw DeploymentStorageFailure::unavailable();
				}
				$result           = $operation();
				$commit_attempted = true;
				if ( null !== $on_commit_state ) {
					$on_commit_state( true );
				}
				if ( false === $database->query( 'COMMIT' ) ) {
					throw DeploymentStorageFailure::transaction_commit_failed();
				}
			} catch ( Throwable $exception ) {
				$retryable_deadlock = $retry_deadlock
					&& ! $commit_attempted
					&& $attempt_number < $max_attempts
					&& $this->is_retryable_deadlock( $exception, $database );
				if ( null !== $this->on_settle ) {
					( $this->on_settle )( false );
				}
				try {
					if ( false === $database->query( 'ROLLBACK' ) ) {
						$retryable_deadlock = false;
					}
				} catch ( Throwable ) {
					$retryable_deadlock = false;
				}
				if ( $retryable_deadlock ) {
					usleep( random_int( 5000, 20000 ) );
					continue;
				}
				if ( $commit_attempted ) {
					if ( $exception instanceof DeploymentStorageFailure && $exception->is_commit_failure() ) {
						throw $exception;
					}
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed safe message with internal exception cause preserved for diagnostics; never rendered.
					throw DeploymentStorageFailure::transaction_commit_failed( $exception );
				}
				throw $exception;
			}

			// COMMIT has returned. A failed check leaves the outcome uncertain even if the writes are already durable.
			try {
				$confirmed = 1 === $database->query( $check );
			} catch ( Throwable ) {
				$confirmed = false;
			}
			// Only a verified COMMIT announces the Activity outcomes this transaction stored.
			if ( null !== $this->on_settle ) {
				( $this->on_settle )( $confirmed );
			}
			if ( ! $confirmed ) {
				throw DeploymentStorageFailure::transaction_commit_failed();
			}
			return $result;
		}

		throw DeploymentStorageFailure::unavailable();
	}

	/**
	 * Acquire table-wide package_history-to-PRIMARY locks before delivery or per-package scans.
	 *
	 * Serializing admissions through this single package_history scan prevents AB-BA deadlocks
	 * between concurrent admissions for different packages and between admissions and incident
	 * transitions without touching the queue index.
	 */
	public function lock_attempt_capacity(): int {
		$count_rows = $this->read_rows(
			$this->prepare(
				"SELECT COUNT(*) AS total FROM %i FORCE INDEX (package_history) WHERE package_type >= '' FOR UPDATE",
				$this->table_name
			)
		);
		if ( count( $count_rows ) !== 1 || ! is_numeric( $count_rows[0]->total ?? null ) ) {
			throw DeploymentStorageFailure::inconsistent();
		}
		$current_rows = (int) $count_rows[0]->total;
		if ( $current_rows < 0 ) {
			throw DeploymentStorageFailure::inconsistent();
		}

		return $current_rows;
	}

	/**
	 * Prune aged and overflow terminal rows and enforce row capacity after replay and fence checks.
	 */
	public function prune_attempt_capacity( int $current_rows, int $incoming_rows, int $maximum_rows, int $maximum_days, int $max_batch_rows ): void {
		if ( 0 === $incoming_rows ) {
			return;
		}
		if ( $incoming_rows < 0 || $incoming_rows > $max_batch_rows ) {
			throw DeploymentStorageFailure::invalid_record();
		}
		$aged_candidates = $this->read_rows(
			$this->prepare(
				'SELECT id FROM %i USE INDEX (PRIMARY) WHERE ' . self::PRUNABLE_SQL_WHERE . ' AND created_at < %s ORDER BY created_at, id LIMIT 100 FOR UPDATE',
				$this->table_name,
				$this->time_string( $this->now()->sub( new DateInterval( 'P' . $maximum_days . 'D' ) ) )
			)
		);
		if ( count( $aged_candidates ) > 100 ) {
			throw DeploymentStorageFailure::unavailable();
		}
		if ( array() !== $aged_candidates ) {
			$this->delete_prunable_candidates( $aged_candidates );
			$current_rows -= count( $aged_candidates );
			if ( $current_rows < 0 ) {
				throw DeploymentStorageFailure::inconsistent();
			}
		}

		$prune_rows = max( 0, $current_rows + $incoming_rows - $maximum_rows );
		if ( 0 === $prune_rows ) {
			return;
		}

		$candidates = $this->read_rows(
			$this->prepare(
				'SELECT id FROM %i USE INDEX (PRIMARY) WHERE ' . self::PRUNABLE_SQL_WHERE . ' ORDER BY created_at, id LIMIT %d FOR UPDATE',
				$this->table_name,
				$prune_rows
			)
		);
		if ( count( $candidates ) !== $prune_rows ) {
			throw DeploymentStorageFailure::capacity_exhausted();
		}

		$this->delete_prunable_candidates( $candidates );
	}

	/** @param array<string, int|string|null> $data */
	public function insert_verified_row( array $data ): object {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- This is the deployment persistence boundary. Retain the promoted constructor or external DTO property contract.
		if ( 1 !== $this->write_connection()->insert( $this->table_name, $data ) ) {
			throw DeploymentStorageFailure::unavailable();
		}
		$rows = $this->read_rows( $this->prepare( 'SELECT * FROM %i WHERE correlation_id = %s LIMIT 2', $this->table_name, $data['correlation_id'] ) );
		if ( count( $rows ) !== 1 ) {
			throw DeploymentStorageFailure::inconsistent();
		}
		$this->assert_row_data( $rows[0], $data );

		return $rows[0];
	}

	/**
	 * Update one attempt constrained by its expected current state, then read back and verify every written column.
	 *
	 * @param array<string, string|null> $data
	 */
	public function update_state_and_read( int $id, DeploymentState $current_state, array $data ): DeploymentAttempt {
		if ( 1 !== $this->write_connection()->query( $this->update_query( $id, $current_state, $data ) ) ) {
			throw DeploymentStorageFailure::unavailable();
		}
		$rows = $this->read_rows( $this->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 2', $this->table_name, $id ) );
		if ( count( $rows ) !== 1 ) {
			throw DeploymentStorageFailure::inconsistent();
		}
		$attempt = DeploymentAttempt::from_database( $rows[0] );
		$stored  = $attempt->safe_data();
		foreach ( $data as $column => $value ) {
			if ( ! array_key_exists( $column, $stored ) || ! $this->same_stored_value( $stored[ $column ], $value ) ) {
				throw DeploymentStorageFailure::inconsistent();
			}
		}

		return $attempt;
	}

	/** @param array<string, int|string|null> $expected */
	public function assert_row_data( object $row, array $expected ): void {
		foreach ( $expected as $column => $value ) {
			if ( ! property_exists( $row, $column ) || ! $this->same_stored_value( $row->{$column}, $value ) ) {
				throw DeploymentStorageFailure::inconsistent();
			}
		}
	}

	/**
	 * @param callable(string, list<int|string>, 'affected'|'var'|'results'): (int|string|list<object>|null) $execute
	 * @param list<int|string>                                                                             $arguments
	 * @return list<object>
	 */
	public function read_rows_with_executor( callable $execute, string $query, array $arguments ): array {
		try {
			$rows = $execute( $query, $arguments, 'results' );
		} catch ( DatabaseLifecycleFailure $failure ) {
			throw $failure;
		} catch ( Throwable ) {
			throw DeploymentStorageFailure::unavailable();
		}
		if ( ! is_array( $rows ) ) {
			throw DeploymentStorageFailure::unavailable();
		}
		$objects = array();
		foreach ( $rows as $row ) {
			if ( ! is_object( $row ) ) {
				throw DeploymentStorageFailure::inconsistent();
			}
			$objects[] = $row;
		}

		return $objects;
	}

	/** @return list<object> */
	public function read_rows( string $query ): array {
		$database = $this->read_connection();
		$magic    = ! property_exists( $database, 'last_error' ) && ( method_exists( $database, '__get' ) || method_exists( $database, '__set' ) );
		if ( $magic && ( ! is_callable( array( $database, '__get' ) ) || ! is_callable( array( $database, '__set' ) ) ) ) {
			throw DeploymentStorageFailure::unavailable();
		}
		$this->clear_database_error( $database );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Durable state cannot use object caching.
		$rows = $database->get_results( $query );
		if ( ! is_array( $rows ) || '' !== $this->read_database_error( $database ) ) {
			throw DeploymentStorageFailure::unavailable();
		}
		if ( count( $rows ) !== count( array_filter( $rows, 'is_object' ) ) ) {
			throw DeploymentStorageFailure::inconsistent();
		}

		return array_values( $rows );
	}

	public function prepare( string $query, mixed ...$arguments ): string {
		$this->require_storage_support();

		return $this->read_connection()->prepare( $query, ...$arguments );
	}

	public function require_write_ready(): void {
		$this->require_storage_support();
		$this->write_connection();
	}

	public function now(): DateTimeImmutable {
		return DateTimeImmutable::createFromInterface( ( $this->clock )() )->setTimezone( new DateTimeZone( 'UTC' ) );
	}

	public function time_string( DateTimeInterface $time ): string {
		return DateTimeImmutable::createFromInterface( $time )
			->setTimezone( new DateTimeZone( 'UTC' ) )
			->format( 'Y-m-d H:i:s' );
	}

	/** @param array<string, string|null> $data */
	private function update_query( int $id, DeploymentState $current_state, array $data ): string {
		$assignments = array();
		$arguments   = array( $this->table_name );
		foreach ( $data as $column => $value ) {
			if ( preg_match( '/^[a-z_]+$/D', $column ) !== 1 ) {
				throw DeploymentStorageFailure::invalid_record();
			}
			$assignments[] = null === $value ? "$column = NULL" : "$column = %s";
			if ( null !== $value ) {
				$arguments[] = $value;
			}
		}
		$arguments[] = $id;
		$arguments[] = $current_state->value;

		return $this->prepare(
			'UPDATE %i SET ' . implode( ', ', $assignments ) . ' WHERE id = %d AND state = %s',
			...$arguments
		);
	}

	/**
	 * Delete validated prunable attempt rows by primary key after locking package_history.
	 *
	 * @param list<object> $candidates
	 */
	private function delete_prunable_candidates( array $candidates ): void {
		$ids = array();
		foreach ( $candidates as $candidate ) {
			$id = is_numeric( $candidate->id ?? null ) ? (int) $candidate->id : 0;
			if ( $id < 1 || isset( $ids[ $id ] ) ) {
				throw DeploymentStorageFailure::inconsistent();
			}
			$ids[ $id ] = $id;
		}
		$query = $this->prepare(
			'DELETE FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') AND ' . self::PRUNABLE_SQL_WHERE,
			$this->table_name,
			...array_values( $ids )
		);
		if ( count( $ids ) !== $this->write_connection()->query( $query ) ) {
			throw DeploymentStorageFailure::unavailable();
		}
	}

	private function is_retryable_deadlock( Throwable $exception, \wpdb|DeploymentWriteConnection $database ): bool {
		if ( $exception instanceof DeploymentStorageFailure ) {
			if ( 0 !== $exception->getCode()
				|| DeploymentStorageFailure::unavailable()->getMessage() !== $exception->getMessage() ) {
				return false;
			}

			return self::is_deadlock_text( $this->read_database_error( $database ) );
		}
		if ( $exception instanceof DeploymentCheckFailure
			|| $exception instanceof DatabaseCompatibilityFailure
			|| $exception instanceof DatabaseLifecycleFailure ) {
			return false;
		}
		if ( $exception instanceof \PDOException ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native PHP PDOException::$errorInfo property.
			$error_info = $exception->errorInfo;
			if ( is_array( $error_info ) ) {
				$sqlstate    = $error_info[0] ?? null;
				$driver_code = $error_info[1] ?? null;
				if ( '40001' === $sqlstate || ( is_numeric( $driver_code ) && 1213 === (int) $driver_code ) ) {
					return true;
				}
			}
		}
		$code = $exception->getCode();

		return 1213 === $code
			|| '40001' === $code
			|| self::is_deadlock_text( $exception->getMessage() )
			|| self::is_deadlock_text( $this->read_database_error( $database ) );
	}

	private static function is_deadlock_text( string $text ): bool {
		return '' !== $text
			&& ( false !== stripos( $text, 'deadlock found when trying to get lock' )
				|| false !== stripos( $text, 'sqlstate[40001]' ) );
	}

	private function clear_database_error( object $database ): void {
		if ( property_exists( $database, 'last_error' ) ) {
			$database->last_error = '';
		} elseif ( method_exists( $database, '__set' ) && is_callable( array( $database, '__set' ) ) ) {
			$database->__set( 'last_error', '' );
		}
	}

	private function read_database_error( object $database ): string {
		if ( property_exists( $database, 'last_error' ) ) {
			return (string) $database->last_error;
		}
		if ( method_exists( $database, '__get' ) && is_callable( array( $database, '__get' ) ) ) {
			return (string) $database->__get( 'last_error' );
		}

		return '';
	}

	private function same_stored_value( mixed $stored, mixed $expected ): bool {
		return null === $expected ? null === $stored : is_scalar( $stored ) && hash_equals( (string) $expected, (string) $stored );
	}

	private function require_storage_support(): void {
		try {
			$this->database_lifecycle->require_ready();
		} catch ( DatabaseCompatibilityFailure | DatabaseLifecycleFailure ) {
			throw DeploymentStorageFailure::unsupported_database();
		}
	}

	private function read_connection(): \wpdb|SqlReadConnection {
		if ( ! $this->database instanceof \wpdb && ! $this->database instanceof SqlReadConnection ) {
			throw DeploymentStorageFailure::unavailable();
		}

		return $this->database;
	}

	private function write_connection(): \wpdb|DeploymentWriteConnection {
		if ( ! $this->database instanceof \wpdb && ! $this->database instanceof DeploymentWriteConnection ) {
			throw DeploymentStorageFailure::unavailable();
		}

		return $this->database;
	}
}
