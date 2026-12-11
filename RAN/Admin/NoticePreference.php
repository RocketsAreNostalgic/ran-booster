<?php

declare(strict_types=1);

namespace RAN\Admin;

use DateTimeImmutable;
use DateTimeZone;
use RAN\Storage\AtomicStorage;

/**
 * Bounded per-user acknowledgement and event-snooze storage.
 *
 * Multi-event saves serialize under a per-user/key wp_options CAS lease and
 * verify lease ownership atomically with the user-meta write so an expired
 * writer cannot overwrite a newer dismissal.
 *
 * @internal
 */
final class NoticePreference {

	public const MODE_ACKNOWLEDGE = 'acknowledge';
	public const MODE_DISMISS     = 'dismiss';
	public const MODE_SNOOZE      = 'snooze';

	private const SNOOZE_SECONDS   = 432000;
	private const LOCK_TTL_SECONDS = 15;
	private const LOCK_ATTEMPTS    = 5;

	/** @var \Closure(): DateTimeImmutable */
	private \Closure $clock;

	/** @param callable(): DateTimeImmutable|null $clock */
	public function __construct( ?callable $clock = null ) {
		$this->clock = null === $clock
			? static fn (): DateTimeImmutable => new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) )
			: \Closure::fromCallable( $clock );
	}

	public function is_suppressed( int $user_id, string $key, string $event ): bool {
		$value = get_user_meta( $user_id, $key, true );
		return is_string( $value ) && hash_equals( $event, $value );
	}

	public function save( int $user_id, string $key, string $event, string $mode ): bool {
		if ( ! in_array( $mode, array( self::MODE_ACKNOWLEDGE, self::MODE_DISMISS ), true ) ) {
			return false;
		}
		update_user_meta( $user_id, $key, $event );
		return $this->is_suppressed( $user_id, $key, $event );
	}

	/**
	 * @param array<string, string> $events Current event identities.
	 * @return list<string>
	 */
	public function suppressed_events( int $user_id, string $key, array $events, ?int $now = null ): array {
		return self::suppressed_event_ids(
			get_user_meta( $user_id, $key, true ),
			$events,
			$now ?? ( $this->clock )()->getTimestamp()
		);
	}

	/**
	 * Persist event dismissals or snoozes under a per-user/key wp_options CAS lease.
	 *
	 * @param array<string, string>      $events Visible events to save.
	 * @param array<string, string>|null $known  All current event identities.
	 */
	public function save_events( int $user_id, string $key, array $events, string $mode, ?array $known = null, ?int $now = null ): bool {
		if ( array() === $events || ! in_array( $mode, array( self::MODE_DISMISS, self::MODE_SNOOZE ), true ) ) {
			return false;
		}
		$lock_option      = self::lock_option_name( $user_id, $key );
		$lease            = null;
		$acquired_at      = 0;
		$acquired_clock   = 0;
		$acquired_mono_ns = 0;
		for ( $attempt = 0; $attempt < self::LOCK_ATTEMPTS; ++$attempt ) {
			$acquired_clock   = ( $this->clock )()->getTimestamp();
			$acquired_mono_ns = hrtime( true );
			$acquired_at      = $now ?? $acquired_clock;
			$lease            = AtomicStorage::acquire_option_lease( $lock_option, self::LOCK_TTL_SECONDS, $acquired_at );
			if ( null !== $lease ) {
				break;
			}
			if ( $attempt + 1 < self::LOCK_ATTEMPTS ) {
				usleep( 20000 );
			}
		}
		if ( null === $lease ) {
			return false;
		}

		$known = $known ?? $events;

		global $wpdb;
		if ( $wpdb instanceof \wpdb && self::has_transactional_tables( $wpdb ) ) {
			return $this->save_events_in_transaction(
				$wpdb,
				$lock_option,
				$lease,
				$user_id,
				$key,
				$events,
				$mode,
				$known,
				$acquired_at,
				$acquired_clock,
				$acquired_mono_ns
			);
		}

		return $this->save_events_with_cas_lease(
			$lock_option,
			$lease,
			$user_id,
			$key,
			$events,
			$mode,
			$known,
			$acquired_at,
			$acquired_clock,
			$acquired_mono_ns
		);
	}

	/**
	 * @param array<string, string> $events Visible events to save.
	 * @param array<string, string> $known  Current event identities.
	 */
	private function save_events_in_transaction(
		\wpdb $database,
		string $lock_option,
		string $lease,
		int $user_id,
		string $key,
		array $events,
		string $mode,
		array $known,
		int $acquired_at,
		int $acquired_clock,
		int $acquired_mono_ns
	): bool {
		$pinned        = self::pinned_wpdb_session( $database );
		$connection_id = self::current_connection_id( $database );
		$committed     = false;
		try {
			if ( null === $connection_id || ( null !== $pinned && $connection_id !== $pinned[1] ) ) {
				return false;
			}
			$committed = AtomicStorage::serializable_transaction(
				$database,
				function () use ( $database, $pinned, $connection_id, $lock_option, $lease, $user_id, $key, $events, $mode, $known, $acquired_at, $acquired_clock, $acquired_mono_ns ): bool {
					if ( ! self::session_matches( $database, $pinned, $connection_id ) ) {
						return false;
					}
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Anchor the open SQL transaction so a silent reconnect or implicit commit fails RELEASE SAVEPOINT.
					if ( false === $database->query( 'SAVEPOINT ran_booster_notice_save' ) || self::has_last_error( $database ) ) {
						return false;
					}

					// Exclusively lock and verify the lease row without releasing it before the write succeeds.
					$lock_sql = $database->prepare(
						'SELECT option_value FROM %i WHERE option_name = %s FOR UPDATE',
						$database->options,
						$lock_option
					);
					if ( ! is_string( $lock_sql ) ) {
						return false;
					}
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared query locks and verifies lease ownership via FOR UPDATE.
					$lease_value = $database->get_var( $lock_sql );
					if ( self::has_last_error( $database )
						|| ! is_string( $lease_value )
						|| ! hash_equals( $lease, $lease_value )
						|| $this->is_lease_expired( $acquired_clock, $acquired_mono_ns ) ) {
						return false;
					}

					if ( ! $this->write_usermeta_in_transaction( $database, $user_id, $key, $events, $mode, $known, $acquired_at ) ) {
						return false;
					}

					if ( $this->is_lease_expired( $acquired_clock, $acquired_mono_ns )
						|| ! self::session_matches( $database, $pinned, $connection_id ) ) {
						return false;
					}
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirm the original transaction is still open before releasing the lease row.
					if ( false === $database->query( 'RELEASE SAVEPOINT ran_booster_notice_save' ) || self::has_last_error( $database ) ) {
						return false;
					}
					// Delete the verified lease row only at the very end immediately before COMMIT.
					$delete_sql = $database->prepare(
						'DELETE FROM %i WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)',
						$database->options,
						$lock_option,
						$lease
					);
					if ( ! is_string( $delete_sql ) ) {
						return false;
					}
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared CAS delete releases the verified lease right before COMMIT.
					$deleted = $database->query( $delete_sql );

					return 1 === $deleted && ! self::has_last_error( $database );
				},
				static fn (): bool => false,
				static fn (): bool => false,
				static fn ( bool $saved ): bool => $saved,
				commit: static function () use ( $database, $pinned, $connection_id ): bool {
					if ( ! self::session_matches( $database, $pinned, $connection_id ) ) {
						return false;
					}
					if ( null !== $pinned ) {
						$pinned_dbh = $pinned[0];
						try {
							return true === $pinned_dbh->query( 'COMMIT' ) && 0 === $pinned_dbh->errno;
						} catch ( \Throwable ) {
							return false;
						}
					}
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Commit strictly on the verified session when no raw mysqli handle is exposed.
					if ( false === $database->query( 'COMMIT' ) || self::has_last_error( $database ) ) {
						return false;
					}

					return self::current_connection_id( $database ) === $connection_id;
				}
			);

			return $committed;
		} finally {
			// Evict shared caches only after COMMIT or ROLLBACK so uncommitted values never enter object cache.
			self::evict_user_meta_cache( $user_id );
			AtomicStorage::invalidate_option_cache( $lock_option );
			if ( ! $committed ) {
				AtomicStorage::release_option_lease( $lock_option, $lease );
			}
		}
	}

	/**
	 * @param array<string, string> $events Visible events to save.
	 * @param array<string, string> $known  Current event identities.
	 */
	private function save_events_with_cas_lease(
		string $lock_option,
		string $lease,
		int $user_id,
		string $key,
		array $events,
		string $mode,
		array $known,
		int $acquired_at,
		int $acquired_clock,
		int $acquired_mono_ns
	): bool {
		$saved = false;
		try {
			self::evict_user_meta_cache( $user_id );
			$stored = $this->build_stored_events( get_user_meta( $user_id, $key, true ), $events, $mode, $known, $acquired_at );
			if ( null !== $stored ) {
				$elapsed = $this->elapsed_lease_seconds( $acquired_clock, $acquired_mono_ns );
				if ( $elapsed < self::LOCK_TTL_SECONDS ) {
					$commit_lease = ( $acquired_at + $elapsed + self::LOCK_TTL_SECONDS ) . '|' . bin2hex( random_bytes( 16 ) );
					if ( AtomicStorage::compare_and_swap_raw_option( $lock_option, $lease, $commit_lease, false ) ) {
						$lease = $commit_lease;
						update_user_meta( $user_id, $key, array( 'events' => $stored ) );
						$saved = count( $events ) === count( $this->suppressed_events( $user_id, $key, $events, $acquired_at ) );
					}
				}
			}
		} finally {
			$released = AtomicStorage::release_option_lease( $lock_option, $lease );
		}

		return $saved && $released;
	}

	/**
	 * Read, merge, write, and read back user meta directly in SQL without touching object cache.
	 *
	 * @param array<string, string> $events Visible events to save.
	 * @param array<string, string> $known  Current event identities.
	 */
	private function write_usermeta_in_transaction(
		\wpdb $database,
		int $user_id,
		string $key,
		array $events,
		string $mode,
		array $known,
		int $now
	): bool {
		$select_sql = $database->prepare(
			'SELECT umeta_id, meta_value FROM %i WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id ASC FOR UPDATE',
			$database->usermeta,
			$user_id,
			$key
		);
		if ( ! is_string( $select_sql ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared query reads and locks usermeta rows directly inside the transaction without touching shared object cache.
		$rows = $database->get_results( $select_sql );
		if ( ! is_array( $rows ) || self::has_last_error( $database ) ) {
			return false;
		}

		$current = array() !== $rows && is_object( $rows[0] ?? null ) && isset( $rows[0]->meta_value )
			? self::unserialize_meta( $rows[0]->meta_value )
			: '';
		$stored  = $this->build_stored_events( $current, $events, $mode, $known, $now );
		if ( null === $stored ) {
			return false;
		}

		$serialized = self::serialize_meta( array( 'events' => $stored ) );
		if ( array() === $rows ) {
			$insert_sql = $database->prepare(
				'INSERT INTO %i (user_id, meta_key, meta_value) VALUES (%d, %s, %s)',
				$database->usermeta,
				$user_id,
				$key,
				$serialized
			);
			if ( ! is_string( $insert_sql ) ) {
				return false;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared query inserts new usermeta row directly inside the transaction.
			$written = $database->query( $insert_sql );
			if ( 1 !== $written || self::has_last_error( $database ) ) {
				return false;
			}
		} else {
			$update_sql = $database->prepare(
				'UPDATE %i SET meta_value = %s WHERE user_id = %d AND meta_key = %s',
				$database->usermeta,
				$serialized,
				$user_id,
				$key
			);
			if ( ! is_string( $update_sql ) ) {
				return false;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared query updates all matching usermeta rows directly inside the transaction.
			$written = $database->query( $update_sql );
			if ( false === $written || self::has_last_error( $database ) ) {
				return false;
			}
		}

		$readback_sql = $database->prepare(
			'SELECT meta_value FROM %i WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id ASC LIMIT 1',
			$database->usermeta,
			$user_id,
			$key
		);
		if ( ! is_string( $readback_sql ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared query reads back the written usermeta row without populating object cache.
		$readback = $database->get_var( $readback_sql );
		if ( ! is_string( $readback ) || self::has_last_error( $database ) ) {
			return false;
		}

		return count( $events ) === count( self::suppressed_event_ids( self::unserialize_meta( $readback ), $events, $now ) );
	}

	/**
	 * @param array<string, string> $events Visible event identities.
	 * @param array<string, string> $known  Current event identities.
	 * @return array<string, array{event: string, mode: string, until?: int}>|null
	 */
	private function build_stored_events( mixed $value, array $events, string $mode, array $known, int $now ): ?array {
		$stored = array();
		foreach ( self::suppressed_event_ids( $value, $known, $now ) as $id ) {
			if ( is_array( $value ) && is_array( $value['events'] ?? null ) && is_array( $value['events'][ $id ] ?? null ) ) {
				$record = $value['events'][ $id ];
				if ( is_string( $record['event'] ?? null ) && is_string( $record['mode'] ?? null ) ) {
					$entry = array(
						'event' => $record['event'],
						'mode'  => $record['mode'],
					);
					if ( is_int( $record['until'] ?? null ) ) {
						$entry['until'] = $record['until'];
					}
					$stored[ $id ] = $entry;
				}
			}
		}
		foreach ( $events as $id => $event ) {
			if ( ! isset( $known[ $id ] ) || ! hash_equals( $known[ $id ], $event ) ) {
				return null;
			}
			$stored[ $id ] = array(
				'event' => $event,
				'mode'  => $mode,
			);
			if ( self::MODE_SNOOZE === $mode ) {
				$stored[ $id ]['until'] = $now + self::SNOOZE_SECONDS;
			}
		}

		return $stored;
	}

	/**
	 * @param array<string, string> $events Current event identities.
	 * @return list<string>
	 */
	private static function suppressed_event_ids( mixed $value, array $events, int $now ): array {
		if ( ! is_array( $value ) || ! is_array( $value['events'] ?? null ) ) {
			return array();
		}
		$out = array();
		foreach ( $events as $id => $event ) {
			$record = $value['events'][ $id ] ?? null;
			if ( is_array( $record ) && is_string( $record['event'] ?? null )
				&& hash_equals( $event, $record['event'] )
				&& ( self::MODE_DISMISS === ( $record['mode'] ?? null )
					|| ( self::MODE_SNOOZE === ( $record['mode'] ?? null ) && is_int( $record['until'] ?? null ) && $now < $record['until'] ) )
			) {
				$out[] = $id;
			}
		}

		return $out;
	}

	/** @phpstan-impure */
	private function is_lease_expired( int $acquired_clock, int $acquired_mono_ns ): bool {
		return $this->elapsed_lease_seconds( $acquired_clock, $acquired_mono_ns ) >= self::LOCK_TTL_SECONDS;
	}

	/** @phpstan-impure */
	private function elapsed_lease_seconds( int $acquired_clock, int $acquired_mono_ns ): int {
		$clock_elapsed = max( 0, ( $this->clock )()->getTimestamp() - $acquired_clock );
		$mono_elapsed  = (int) floor( max( 0, hrtime( true ) - $acquired_mono_ns ) / 1000000000 );

		return max( $clock_elapsed, $mono_elapsed );
	}

	private static function has_transactional_tables( \wpdb $database ): bool {
		if ( '' === $database->options || '' === $database->usermeta ) {
			return false;
		}
		$engine_sql = $database->prepare(
			'SELECT TABLE_NAME AS table_name, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s)',
			$database->options,
			$database->usermeta
		);
		if ( ! is_string( $engine_sql ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared query verifies both wp_options and wp_usermeta use InnoDB before relying on SQL transaction rollback.
		$rows = $database->get_results( $engine_sql );
		if ( ! is_array( $rows ) || self::has_last_error( $database ) ) {
			return false;
		}
		$expected = array_values( array_unique( array( strtolower( $database->options ), strtolower( $database->usermeta ) ) ) );
		$engines  = array();
		foreach ( $rows as $row ) {
			if ( ! is_object( $row ) || ! isset( $row->table_name, $row->engine )
				|| ! is_string( $row->table_name ) || ! is_string( $row->engine ) ) {
				return false;
			}
			$engines[ strtolower( $row->table_name ) ] = strtolower( trim( $row->engine ) );
		}
		foreach ( $expected as $table ) {
			if ( 'innodb' !== ( $engines[ $table ] ?? null ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @return array{0: \mysqli, 1: string}|null
	 */
	// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Capture the active wpdb mysqli handle and thread ID so silent 2006 reconnects cannot replay COMMIT on a fresh session.
	private static function pinned_wpdb_session( \wpdb $database ): ?array {
		$dbh = $database->__get( 'dbh' );
		// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Fail closed to SQL connection-ID checks when wpdb exposes no raw mysqli handle.
		if ( ! $dbh instanceof \mysqli ) {
			return null;
		}
		$thread_id = (string) $dbh->thread_id;
		if ( 1 !== preg_match( '/\A[1-9]\d*\z/D', $thread_id ) ) {
			return null;
		}

		return array( $dbh, $thread_id );
	}

	private static function current_connection_id( \wpdb $database ): ?string {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the active MySQL session identifier to detect silent reconnects mid-transaction.
		$value = $database->get_var( 'SELECT CONNECTION_ID()' );
		if ( self::has_last_error( $database ) || ( ! is_string( $value ) && ! is_int( $value ) ) ) {
			return null;
		}
		$id = (string) $value;

		return 1 === preg_match( '/\A[1-9]\d*\z/D', $id ) ? $id : null;
	}

	/**
	 * @param array{0: \mysqli, 1: string}|null $pinned
	 */
	// phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Verify the exact same mysqli handle and MySQL connection ID still own the active transaction.
	private static function session_matches( \wpdb $database, ?array $pinned, string $connection_id ): bool {
		if ( null !== $pinned ) {
			list( $pinned_dbh, $pinned_thread_id ) = $pinned;
			if ( $database->__get( 'dbh' ) !== $pinned_dbh
				|| (string) $pinned_dbh->thread_id !== $pinned_thread_id ) {
				return false;
			}
		}

		return self::current_connection_id( $database ) === $connection_id;
	}

	private static function serialize_meta( mixed $value ): string {
		if ( function_exists( 'maybe_serialize' ) ) {
			return (string) maybe_serialize( $value );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Fallback only when WordPress maybe_serialize() is unavailable in isolated unit tests.
		return is_array( $value ) || is_object( $value ) ? serialize( $value ) : (string) $value;
	}

	private static function unserialize_meta( mixed $raw ): mixed {
		if ( ! is_string( $raw ) ) {
			return $raw;
		}
		$trimmed = trim( $raw );
		if ( '' === $trimmed ) {
			return $raw;
		}
		$encoded = function_exists( 'is_serialized' )
			? is_serialized( $trimmed )
			: ( 'N;' === $trimmed || ( strlen( $trimmed ) >= 4 && ':' === $trimmed[1] && 1 === preg_match( '/\A[aidsb]:/', $trimmed ) ) );
		if ( ! $encoded ) {
			return $raw;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Suppress native unserialize notices on malformed stored bytes just as maybe_unserialize() does.
		set_error_handler( static fn (): bool => true, E_NOTICE | E_WARNING );
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Decode stored scalar/array user-meta bytes with class instantiation disabled.
			return unserialize( $trimmed, array( 'allowed_classes' => false ) );
		} finally {
			restore_error_handler();
		}
	}

	/** @phpstan-impure */
	private static function has_last_error( \wpdb $database ): bool {
		return '' !== trim( (string) $database->last_error );
	}

	private static function evict_user_meta_cache( int $user_id ): void {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $user_id, 'user_meta' );
		}
	}

	private static function lock_option_name( int $user_id, string $key ): string {
		global $wpdb;
		$usermeta = is_object( $wpdb ) && isset( $wpdb->usermeta ) && is_string( $wpdb->usermeta ) ? $wpdb->usermeta : 'usermeta';

		return AtomicStorage::NOTICE_LOCK_PREFIX . substr( hash( 'sha256', $usermeta . "\0" . $user_id . "\0" . $key ), 0, 32 );
	}
}
