<?php

declare(strict_types=1);

namespace RAN\Admin;

use DateTimeImmutable;
use DateTimeZone;
use RAN\Storage\AtomicStorage;

/** @internal Bounded per-user acknowledgement and event-snooze storage. */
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
		$value = get_user_meta( $user_id, $key, true );
		if ( ! is_array( $value ) || ! is_array( $value['events'] ?? null ) ) {
			return array();
		}
		$now = $now ?? ( $this->clock )()->getTimestamp();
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

	/**
	 * @param array<string, string>      $events Visible events to save.
	 * @param array<string, string>|null $known  All current event identities.
	 */
	public function save_events( int $user_id, string $key, array $events, string $mode, ?array $known = null, ?int $now = null ): bool {
		if ( array() === $events || ! in_array( $mode, array( self::MODE_DISMISS, self::MODE_SNOOZE ), true ) ) {
			return false;
		}
		$now         = $now ?? ( $this->clock )()->getTimestamp();
		$lock_option = self::lock_option_name( $user_id, $key );
		$lease       = null;
		for ( $attempt = 0; $attempt < self::LOCK_ATTEMPTS; ++$attempt ) {
			$lease = AtomicStorage::acquire_option_lease( $lock_option, self::LOCK_TTL_SECONDS, $now );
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

		try {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $user_id, 'user_meta' );
			}
			$saved = $this->save_locked_events( $user_id, $key, $events, $mode, $known ?? $events, $now );
		} finally {
			$released = AtomicStorage::release_option_lease( $lock_option, $lease );
		}

		return $saved && $released;
	}

	/**
	 * @param array<string, string> $events Visible event identities.
	 * @param array<string, string> $known  Current event identities.
	 */
	private function save_locked_events( int $user_id, string $key, array $events, string $mode, array $known, int $now ): bool {
		$value  = get_user_meta( $user_id, $key, true );
		$stored = array();
		foreach ( $this->suppressed_events( $user_id, $key, $known, $now ) as $id ) {
			if ( is_array( $value ) && is_array( $value['events'] ?? null ) && is_array( $value['events'][ $id ] ?? null ) ) {
				$stored[ $id ] = $value['events'][ $id ];
			}
		}
		foreach ( $events as $id => $event ) {
			if ( ! isset( $known[ $id ] ) || ! hash_equals( $known[ $id ], $event ) ) {
				return false;
			}
			$stored[ $id ] = array(
				'event' => $event,
				'mode'  => $mode,
			);
			if ( self::MODE_SNOOZE === $mode ) {
				$stored[ $id ]['until'] = $now + self::SNOOZE_SECONDS;
			}
		}
		update_user_meta( $user_id, $key, array( 'events' => $stored ) );

		return count( $events ) === count( $this->suppressed_events( $user_id, $key, $events, $now ) );
	}

	private static function lock_option_name( int $user_id, string $key ): string {
		global $wpdb;
		$usermeta = is_object( $wpdb ) && isset( $wpdb->usermeta ) && is_string( $wpdb->usermeta ) ? $wpdb->usermeta : 'usermeta';

		return AtomicStorage::NOTICE_LOCK_PREFIX . substr( hash( 'sha256', $usermeta . "\0" . $user_id . "\0" . $key ), 0, 32 );
	}
}
