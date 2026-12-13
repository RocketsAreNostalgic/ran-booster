<?php
/**
 * Shared SERIALIZABLE transaction, pinned-session, wp_options CAS, and ephemeral lease primitives.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Storage;

/**
 * Shared SERIALIZABLE SQL transaction, pinned-session, wp_options CAS, and lease primitives.
 *
 * Uses MySQL 8.0+ / MariaDB bytewise `CAST(option_value AS BINARY)` comparisons
 * (avoiding the deprecated bare `BINARY` operator), non-autoload (`'no'`) option
 * writes, and full WordPress option cache eviction.
 *
 * @internal
 */
final class AtomicStorage {

	private const LEASE_VALUE_PATTERN    = '/\A([1-9][0-9]*)\|[0-9a-f]{32}\z/D';
	public const WEBHOOK_LOCK_PREFIX     = 'ran_booster_wh_lock_';
	public const NOTICE_LOCK_PREFIX      = 'ran_booster_notice_lock_';
	public const WEBHOOK_REPLAY_PREFIX   = 'ran_booster_whr_';
	public const EPHEMERAL_LOCK_PREFIXES = array(
		self::WEBHOOK_LOCK_PREFIX,
		self::NOTICE_LOCK_PREFIX,
		self::WEBHOOK_REPLAY_PREFIX,
	);

	/**
	 * Execute one callback inside a SERIALIZABLE SQL transaction.
	 *
	 * @template TResult
	 * @param \wpdb|SchemaConnection|ManagedReleaseWriteConnection|CredentialUsageConnection $database
	 * @param callable(): TResult                                                          $operation
	 * @param callable(): TResult                                                          $on_start_failure
	 * @param callable(TResult): TResult                                                   $on_commit_failure
	 * @param (callable(TResult): bool)|null                                               $should_commit
	 * @param (callable(): bool)|null                                                      $commit
	 * @param (callable(string): mixed)|null                                               $execute
	 * @return TResult
	 */
	public static function serializable_transaction(
		\wpdb|SchemaConnection|ManagedReleaseWriteConnection|CredentialUsageConnection $database,
		callable $operation,
		callable $on_start_failure,
		callable $on_commit_failure,
		?callable $should_commit = null,
		?callable $commit = null,
		?callable $execute = null,
	): mixed {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Closed transaction control statements only.
		$run = $execute ?? static fn ( string $sql ): mixed => $database->query( $sql );
		if ( false === $run( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE' ) || false === $run( 'START TRANSACTION' ) ) {
			return $on_start_failure();
		}

		$committed = false;
		try {
			$result = $operation();
			if ( null !== $should_commit && ! $should_commit( $result ) ) {
				return $result;
			}
			$commit_succeeded = null !== $commit ? $commit() : false !== $run( 'COMMIT' );
			if ( ! $commit_succeeded ) {
				return $on_commit_failure( $result );
			}
			$committed = true;
			return $result;
		} finally {
			if ( ! $committed ) {
				$run( 'ROLLBACK' );
			}
		}
	}

	/**
	 * Build a session-pinned SQL executor bound to one verified wpdb/mysqli session.
	 *
	 * Non-ROLLBACK statements fail closed if `$GLOBALS['wpdb']`, its backing handle, or the
	 * server thread ID changes; ROLLBACK still targets the original mysqli session while its
	 * server thread ID matches.
	 *
	 * @param callable(\wpdb|SchemaConnection, string): list<object> $fallback_read Read executor for non-mysqli SchemaConnection doubles.
	 * @return (\Closure(string, bool=): (list<object>|int|bool))|null
	 */
	public static function pinned_session(
		\wpdb|SchemaConnection $wpdb,
		mixed $handle,
		?string $thread_id,
		callable $fallback_read
	): ?\Closure {
		$native = $wpdb instanceof \wpdb && $handle instanceof \mysqli ? $handle : null;
		if ( $wpdb instanceof \wpdb && ( null === $native || null === $thread_id ) ) {
			return null;
		}
		$matches = static fn (): bool => ( $GLOBALS['wpdb'] ?? null ) === $wpdb
			&& self::connection_handle( $wpdb ) === $handle
			&& ( null === $native || self::mysqli_thread_id( $native ) === $thread_id );

		return static function ( string $sql, bool $read = false ) use ( $wpdb, $native, $thread_id, $matches, $fallback_read ): array|int|bool {
			try {
				$rollback = 'ROLLBACK' === $sql;
				if ( null !== $native && $wpdb instanceof \wpdb ) {
					$sql = $rollback ? $sql : $wpdb->remove_placeholder_escape( $sql );
					// Rollback can use the original session even if WordPress now points elsewhere.
					if ( $rollback ? self::mysqli_thread_id( $native ) !== $thread_id : ! $matches() ) {
						return false;
					}
					$result = self::execute_mysqli_query( $native, $sql, $read );
				} else {
					if ( ! $matches() ) {
						return false;
					}
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Only fixed transaction statements and prepared recovery SQL reach the SchemaConnection fallback.
					$result = $read ? $fallback_read( $wpdb, $sql ) : $wpdb->query( $sql );
				}
				return $rollback || $matches() ? $result : false;
			} catch ( \Throwable ) {
				return false;
			}
		};
	}

	private static function connection_handle( \wpdb|SchemaConnection $wpdb ): mixed {
		$properties = get_mangled_object_vars( $wpdb );
		return $properties["\0*\0dbh"] ?? $properties['dbh'] ?? null;
	}

	private static function mysqli_thread_id( \mysqli $handle ): ?string {
		try {
			// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_thread_id -- Read the native server session ID without WordPress callbacks or queries.
			$id = (string) mysqli_thread_id( $handle );
			return 1 === preg_match( '/\A[1-9][0-9]*\z/', $id ) ? $id : null;
		} catch ( \Throwable ) {
			return null;
		}
	}

	/** @return list<object>|int|bool */
	private static function execute_mysqli_query( \mysqli $handle, string $sql, bool $read ): array|int|bool {
		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query -- Execute prepared or fixed SQL on the original session without wpdb filters or reconnect retries.
		$result = mysqli_query( $handle, $sql );
		if ( $result instanceof \mysqli_result ) {
			try {
				return $read ? array_map( static fn ( array $row ): object => (object) $row, $result->fetch_all( MYSQLI_ASSOC ) ) : false;
			} finally {
				$result->free();
			}
		}
		// phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_affected_rows -- Read the affected row count from the pinned session that executed the statement.
		$affected = mysqli_affected_rows( $handle );
		return ! $read && true === $result && is_int( $affected ) ? $affected : false;
	}

	public static function invalidate_option_cache( string $option ): void {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $option, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}

	public static function read_option( string $option, bool $fresh = false ): mixed {
		if ( $fresh ) {
			self::invalidate_option_cache( $option );
		}

		return get_option( $option, null );
	}

	/** Atomically insert (when `$expected` is null) or byte-exact CAS-update a serialized option. */
	public static function compare_and_swap_option( string $option, mixed $expected, mixed $replacement ): bool {
		return self::compare_and_swap_raw_option(
			$option,
			null === $expected ? null : self::serialize_option( $expected ),
			self::serialize_option( $replacement )
		);
	}

	/** Atomically insert (when `$expected` is null) or byte-exact CAS-update a raw `wp_options` string. */
	public static function compare_and_swap_raw_option( string $option, ?string $expected, string $replacement, bool $invalidate_on_failure = true ): bool {
		return 'written' === self::compare_and_swap_raw_option_status( $option, $expected, $replacement, $invalidate_on_failure );
	}

	/**
	 * Acquire a non-blocking `wp_options` CAS lease, atomically reclaiming an expired or malformed row.
	 */
	public static function acquire_option_lease( string $option, int $ttl_seconds, int $now ): ?string {
		$result = self::claim_option_lease( $option, $ttl_seconds, $now );

		return 'claimed' === $result['status'] ? $result['lease'] : null;
	}

	/**
	 * Atomically claim a non-blocking `wp_options` CAS lease, distinguishing active contention from DB errors.
	 *
	 * @return array{status: 'claimed'|'contended'|'error', lease: ?string}
	 */
	public static function claim_option_lease( string $option, int $ttl_seconds, int $now ): array {
		global $wpdb;
		if ( '' === $option || $ttl_seconds < 1 || ! self::has_options_connection( $wpdb, true ) ) {
			return self::lease_claim_result( 'error' );
		}

		$lease  = ( $now + $ttl_seconds ) . '|' . bin2hex( random_bytes( 16 ) );
		$insert = self::compare_and_swap_raw_option_status( $option, null, $lease, false );
		if ( 'written' === $insert ) {
			return self::lease_claim_result( 'claimed', $lease );
		}
		if ( 'error' === $insert ) {
			return self::lease_claim_result( 'error' );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uncached lease read distinguishes missing rows from empty malformed values.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option ), 'ARRAY_A' );
		if ( self::has_last_error( $wpdb ) ) {
			return self::lease_claim_result( 'error' );
		}
		if ( null === $row ) {
			// A concurrent holder released or pruned the row between INSERT IGNORE and SELECT; retry insert once.
			$retry = self::compare_and_swap_raw_option_status( $option, null, $lease, false );

			return self::lease_claim_from_cas( $retry, $lease );
		}
		if ( ! is_array( $row ) || ! is_string( $row['option_value'] ?? null ) ) {
			return self::lease_claim_result( 'error' );
		}
		$existing = $row['option_value'];
		if ( 1 === preg_match( self::LEASE_VALUE_PATTERN, $existing, $matches ) && (int) $matches[1] > $now ) {
			return self::lease_claim_result( 'contended' );
		}

		$reclaim = self::compare_and_swap_raw_option_status( $option, $existing, $lease, false );
		if ( 'unmatched' === $reclaim ) {
			// A concurrent pruner may have deleted the expired row between SELECT and CAS UPDATE; retry atomic insert once.
			$reclaim = self::compare_and_swap_raw_option_status( $option, null, $lease, false );
		}

		return self::lease_claim_from_cas( $reclaim, $lease );
	}

	/**
	 * Release a `wp_options` lease only while the row still matches the caller's exact owner token.
	 */
	public static function release_option_lease( string $option, string $lease ): bool {
		global $wpdb;
		if ( '' === $lease || ! self::has_options_connection( $wpdb ) ) {
			return false;
		}

		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Owner-token-verified lease release via byte-exact CAS delete.
			$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)', $wpdb->options, $option, $lease ) );
			return 1 === $deleted && ! self::has_last_error( $wpdb );
		} finally {
			self::invalidate_option_cache( $option );
		}
	}

	/**
	 * Opportunistically delete up to `$limit` expired lease rows matching `$prefix` via byte-exact CAS.
	 */
	public static function prune_expired_option_leases( string $prefix, int $now, int $limit = 32 ): int {
		global $wpdb;
		if ( '' === $prefix || $limit < 1 || ! self::has_options_connection( $wpdb, false, true ) ) {
			return 0;
		}

		$like = $wpdb->esc_like( $prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded indexed scan of ephemeral lease prefix rows for CAS expiration cleanup.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s AND CAST(option_name AS BINARY) LIKE CAST(%s AS BINARY) LIMIT %d',
				$wpdb->options,
				$like,
				$like,
				$limit
			),
			'ARRAY_A'
		);
		if ( ! is_array( $rows ) || self::has_last_error( $wpdb ) ) {
			return 0;
		}

		$pruned = 0;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! is_string( $row['option_name'] ?? null ) || ! is_string( $row['option_value'] ?? null ) ) {
				continue;
			}
			if ( 1 !== preg_match( self::LEASE_VALUE_PATTERN, $row['option_value'], $matches ) || (int) $matches[1] > $now ) {
				continue;
			}
			if ( self::release_option_lease( $row['option_name'], $row['option_value'] ) ) {
				++$pruned;
			}
		}

		return $pruned;
	}

	/**
	 * @param 'claimed'|'contended'|'error' $status
	 * @return array{status: 'claimed'|'contended'|'error', lease: ?string}
	 */
	private static function lease_claim_result( string $status, ?string $lease = null ): array {
		return array(
			'status' => $status,
			'lease'  => $lease,
		);
	}

	/**
	 * @param 'written'|'unmatched'|'error' $cas_status
	 * @return array{status: 'claimed'|'contended'|'error', lease: ?string}
	 */
	private static function lease_claim_from_cas( string $cas_status, string $lease ): array {
		return match ( $cas_status ) {
			'written'   => self::lease_claim_result( 'claimed', $lease ),
			'unmatched' => self::lease_claim_result( 'contended' ),
			default     => self::lease_claim_result( 'error' ),
		};
	}

	/** @return 'written'|'unmatched'|'error' */
	private static function compare_and_swap_raw_option_status( string $option, ?string $expected, string $replacement, bool $invalidate_on_failure = true ): string {
		global $wpdb;
		if ( ! self::has_options_connection( $wpdb ) ) {
			return 'error';
		}

		$written = false;
		try {
			$result = null === $expected
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic insert of one non-autoload option.
				? $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $wpdb->options, $option, $replacement ) )
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Byte-exact CAS preserves concurrent option updates without the deprecated bare BINARY operator.
				: $wpdb->query( $wpdb->prepare( "UPDATE %i SET option_value = %s, autoload = 'no' WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)", $wpdb->options, $replacement, $option, $expected ) );
			if ( false === $result || self::has_last_error( $wpdb ) ) {
				return 'error';
			}
			if ( 1 === $result ) {
				$written = true;
				return 'written';
			}

			return 0 === $result ? 'unmatched' : 'error';
		} finally {
			if ( $written || $invalidate_on_failure ) {
				self::invalidate_option_cache( $option );
			}
		}
	}

	private static function serialize_option( mixed $value ): string {
		if ( function_exists( 'maybe_serialize' ) ) {
			return (string) maybe_serialize( $value );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Fallback only when WordPress maybe_serialize() is unavailable in isolated unit tests.
		return is_array( $value ) || is_object( $value ) ? serialize( $value ) : (string) $value;
	}

	/** @phpstan-impure */
	private static function has_last_error( mixed $wpdb ): bool {
		return is_object( $wpdb ) && property_exists( $wpdb, 'last_error' ) && '' !== trim( (string) $wpdb->last_error );
	}

	private static function has_options_connection( mixed $wpdb, bool $needs_read = false, bool $needs_scan = false ): bool {
		return is_object( $wpdb ) && isset( $wpdb->options ) && is_string( $wpdb->options ) && '' !== $wpdb->options
			&& method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'query' )
			&& ( ! $needs_read || method_exists( $wpdb, 'get_row' ) )
			&& ( ! $needs_scan || ( method_exists( $wpdb, 'get_results' ) && method_exists( $wpdb, 'esc_like' ) ) );
	}
}
