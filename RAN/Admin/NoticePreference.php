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
 * commit via a single-statement byte-exact wp_usermeta CAS on wpdb so a
 * stalled writer past the lease cannot overwrite a newer dismissal.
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
		return self::suppressed_event_ids( get_user_meta( $user_id, $key, true ), $events, $now ?? ( $this->clock )()->getTimestamp() );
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
		$saved = false;
		try {
			global $wpdb;
			$saved = $wpdb instanceof \wpdb
				? $this->save_events_with_usermeta_cas( $wpdb, $lock_option, $lease, $user_id, $key, $events, $mode, $known, $acquired_at, $acquired_clock, $acquired_mono_ns )
				: $this->save_events_with_cas_lease( $lock_option, $lease, $user_id, $key, $events, $mode, $known, $acquired_at, $acquired_clock, $acquired_mono_ns );
		} finally {
			self::evict_user_meta_cache( $user_id );
			$released = AtomicStorage::release_option_lease( $lock_option, $lease );
		}

		return $saved && $released;
	}

	/**
	 * Uncached wp_usermeta read + single-statement byte-exact CAS UPDATE or guarded INSERT.
	 *
	 * @param array<string, string> $events Visible events to save.
	 * @param array<string, string> $known  Current event identities.
	 */
	private function save_events_with_usermeta_cas( \wpdb $database, string $lock_option, string $lease, int $user_id, string $key, array $events, string $mode, array $known, int $acquired_at, int $acquired_clock, int $acquired_mono_ns ): bool {
		if ( '' === $database->usermeta || '' === $database->options ) {
			return false;
		}
		$select_sql = $database->prepare(
			'SELECT umeta_id, meta_value FROM %i WHERE user_id = %d AND CAST(meta_key AS BINARY) = CAST(%s AS BINARY) ORDER BY umeta_id ASC LIMIT 1',
			$database->usermeta,
			$user_id,
			$key
		);
		if ( ! is_string( $select_sql ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared uncached read bypasses shared object cache for byte-exact usermeta CAS.
		$rows = $database->get_results( $select_sql );
		if ( ! is_array( $rows ) || self::has_last_error( $database ) ) {
			return false;
		}

		$existing_row = $rows[0] ?? null;
		$has_row      = is_object( $existing_row ) && isset( $existing_row->umeta_id, $existing_row->meta_value )
			&& is_numeric( $existing_row->umeta_id ) && is_string( $existing_row->meta_value );
		if ( array() !== $rows && ! $has_row ) {
			return false;
		}

		$existing_raw = $has_row ? $existing_row->meta_value : '';
		$stored       = self::build_stored_events( $has_row ? self::unserialize_meta( $existing_raw ) : '', $events, $mode, $known, $acquired_at );
		if ( null === $stored || $this->elapsed_lease_seconds( $acquired_clock, $acquired_mono_ns ) >= self::LOCK_TTL_SECONDS ) {
			return false;
		}

		$next_raw = self::serialize_meta( array( 'events' => $stored ) );
		if ( $has_row && $next_raw === $existing_raw ) {
			return true;
		}

		$write_sql = $has_row
			? $database->prepare(
				'UPDATE %i SET meta_value = %s WHERE umeta_id = %d AND user_id = %d AND CAST(meta_key AS BINARY) = CAST(%s AS BINARY) AND CAST(meta_value AS BINARY) = CAST(%s AS BINARY) AND EXISTS (SELECT 1 FROM %i WHERE CAST(option_name AS BINARY) = CAST(%s AS BINARY) AND CAST(option_value AS BINARY) = CAST(%s AS BINARY))',
				$database->usermeta,
				$next_raw,
				(int) $existing_row->umeta_id,
				$user_id,
				$key,
				$existing_raw,
				$database->options,
				$lock_option,
				$lease
			)
			: $database->prepare(
				'INSERT INTO %i (user_id, meta_key, meta_value) SELECT %d, %s, %s FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM %i WHERE user_id = %d AND CAST(meta_key AS BINARY) = CAST(%s AS BINARY)) AND EXISTS (SELECT 1 FROM %i WHERE CAST(option_name AS BINARY) = CAST(%s AS BINARY) AND CAST(option_value AS BINARY) = CAST(%s AS BINARY))',
				$database->usermeta,
				$user_id,
				$key,
				$next_raw,
				$database->usermeta,
				$user_id,
				$key,
				$database->options,
				$lock_option,
				$lease
			);
		if ( ! is_string( $write_sql ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Prepared single-statement byte-exact usermeta CAS prevents stale-writer overwrites and duplicate inserts.
		return 1 === $database->query( $write_sql ) && ! self::has_last_error( $database );
	}

	/**
	 * Non-wpdb fallback: pre-write lease expiry check and byte-exact CAS refresh before update_user_meta().
	 *
	 * @param array<string, string> $events Visible events to save.
	 * @param array<string, string> $known  Current event identities.
	 */
	private function save_events_with_cas_lease( string $lock_option, string &$lease, int $user_id, string $key, array $events, string $mode, array $known, int $acquired_at, int $acquired_clock, int $acquired_mono_ns ): bool {
		self::evict_user_meta_cache( $user_id );
		$stored  = self::build_stored_events( get_user_meta( $user_id, $key, true ), $events, $mode, $known, $acquired_at );
		$elapsed = $this->elapsed_lease_seconds( $acquired_clock, $acquired_mono_ns );
		if ( null === $stored || $elapsed >= self::LOCK_TTL_SECONDS ) {
			return false;
		}
		$commit_lease = ( $acquired_at + $elapsed + self::LOCK_TTL_SECONDS ) . '|' . bin2hex( random_bytes( 16 ) );
		if ( ! AtomicStorage::compare_and_swap_raw_option( $lock_option, $lease, $commit_lease, false ) ) {
			return false;
		}
		$lease = $commit_lease;
		update_user_meta( $user_id, $key, array( 'events' => $stored ) );

		return count( $events ) === count( $this->suppressed_events( $user_id, $key, $events, $acquired_at ) );
	}

	/**
	 * @param array<string, string> $events Visible event identities.
	 * @param array<string, string> $known  Current event identities.
	 * @return array<string, array<string, mixed>>|null
	 */
	private static function build_stored_events( mixed $value, array $events, string $mode, array $known, int $now ): ?array {
		$stored = array();
		foreach ( self::suppressed_event_ids( $value, $known, $now ) as $id ) {
			if ( is_array( $value ) && is_array( $value['events'] ?? null ) && is_array( $value['events'][ $id ] ?? null ) ) {
				$stored[ $id ] = $value['events'][ $id ];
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
	private function elapsed_lease_seconds( int $acquired_clock, int $acquired_mono_ns ): int {
		$clock_elapsed = max( 0, ( $this->clock )()->getTimestamp() - $acquired_clock );
		$mono_elapsed  = (int) floor( max( 0, hrtime( true ) - $acquired_mono_ns ) / 1000000000 );

		return max( $clock_elapsed, $mono_elapsed );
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
		$encoded = '' !== $trimmed && ( function_exists( 'is_serialized' )
			? is_serialized( $trimmed )
			: ( 'N;' === $trimmed || ( strlen( $trimmed ) >= 4 && ':' === $trimmed[1] && 1 === preg_match( '/\A[aidsb]:/', $trimmed ) ) ) );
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
