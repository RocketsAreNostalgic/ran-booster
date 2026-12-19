<?php
/**
 * Per-repository passive webhook verification, signing-secret provenance, and per-provider last-rejected intake store.
 *
 * @package RAN\Booster
 */

declare( strict_types = 1 );

namespace RAN\Webhook;

use Closure;
use InvalidArgumentException;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\WebhookRejected;
use Throwable;

/**
 * Minimal webhook state stored under Core's existing autoload-off option.
 *
 * Keeps per-repository passive inbound delivery verification (`last_verified_at`,
 * `last_verified_secret_id`) and optional provenance for a Booster-created
 * repository signing secret (`created_secret_id`, `created_secret_revision`),
 * plus a fixed single-slot, write-throttled last-rejected intake record per
 * provider storing only the closed `WebhookRejected::REASONS` code and UTC timestamp.
 * Legacy schema-5 rows fail strict parsing, are ignored on read, and drop out
 * on the next CAS write.
 *
 * @internal Core webhook management persistence only.
 * @phpstan-type WebhookStateRecord array{
 *   schema_version:6,
 *   last_verified_at:?string,
 *   last_verified_secret_id:?string,
 *   created_secret_id:?string,
 *   created_secret_revision:?int
 * }
 * @phpstan-type WebhookRejectionRecord array{
 *   schema_version:6,
 *   reason:string,
 *   rejected_at:string
 * }
 */
final class WebhookStateStore {
	public const OPTION_NAME                = 'ran_booster_assisted_hooks_installations';
	public const SCHEMA_VERSION             = 6;
	public const REJECTION_THROTTLE_SECONDS = 60;
	public const PUSH_COOLDOWN_SECONDS      = 60;
	public const WRITE_APPLIED              = 'applied';
	public const WRITE_UNCHANGED            = 'unchanged';
	public const WRITE_CONFLICT             = 'conflict';
	public const WRITE_FAILED               = 'failed';

	private const CAS_ATTEMPTS          = 5;
	private const MAX_RECORDS           = 1000;
	private const MAX_REJECTION_RECORDS = 32;
	private const REJECTION_KEY_PREFIX  = '@rejected:';

	/** @var Closure(string,mixed,mixed,bool): bool */
	private Closure $compare_and_swap;

	/** @var Closure(): array{exists:bool,value:mixed} */
	private Closure $read_snapshot;

	/**
	 * @param callable(string,mixed,mixed,bool): bool|null      $compare_and_swap
	 * @param callable(): array{exists:bool,value:mixed}|null   $read_snapshot
	 */
	public function __construct( ?callable $compare_and_swap = null, ?callable $read_snapshot = null ) {
		$this->compare_and_swap = null === $compare_and_swap
			? static function ( string $option, mixed $expected, mixed $replacement, bool $exists ): bool {
				if ( ! $exists ) {
					return add_option( $option, $replacement, '', false );
				}

				global $wpdb;
				$old_value = maybe_serialize( $expected );
				$new_value = maybe_serialize( $replacement );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The old option value is the optimistic concurrency token; update_option() cannot express this CAS.
				$updated = $wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)",
						$new_value,
						$option,
						$old_value
					)
				);
				if ( 1 !== $updated || '' !== trim( (string) ( $wpdb->last_error ?? '' ) ) ) {
					return false;
				}

				return true;
			}
			: Closure::fromCallable( $compare_and_swap );
		$this->read_snapshot    = null === $read_snapshot
			? static function (): array {
				$missing = new \stdClass();
				$value   = get_option( self::OPTION_NAME, $missing );

				return array(
					'exists' => $missing !== $value,
					'value'  => $missing === $value ? array() : $value,
				);
			}
			: Closure::fromCallable( $read_snapshot );
	}

	public static function key( string $provider_code, string $repository_id ): string {
		$provider = ProviderCode::parse( $provider_code )->value;
		if ( ! self::valid_repository_id( $repository_id ) ) {
			throw new InvalidArgumentException( 'Invalid repository webhook state key.' );
		}

		return $provider . ':' . $repository_id;
	}

	/** @return array<string, WebhookStateRecord> */
	public function all(): array {
		$snapshot = ( $this->read_snapshot )();
		$parsed   = $this->parse_map( $snapshot['value'] );

		return $parsed['records'];
	}

	/** @return WebhookStateRecord|null */
	public function find( string $provider_code, string $repository_id ): ?array {
		try {
			$key = self::key( $provider_code, $repository_id );
		} catch ( InvalidArgumentException ) {
			return null;
		}

		return $this->all()[ $key ] ?? null;
	}

	/**
	 * Return the latest recorded webhook intake rejection per provider, keyed by provider code.
	 *
	 * @phpstan-impure
	 * @return array<string, WebhookRejectionRecord>
	 */
	public function all_rejections(): array {
		$snapshot   = ( $this->read_snapshot )();
		$rejections = $this->parse_map( $snapshot['value'] )['rejections'];
		ksort( $rejections );

		return $rejections;
	}

	/**
	 * @phpstan-impure
	 * @return WebhookRejectionRecord|null
	 */
	public function find_rejection( string $provider_code ): ?array {
		try {
			$provider = ProviderCode::parse( $provider_code )->value;
		} catch ( InvalidArgumentException ) {
			return null;
		}

		return $this->all_rejections()[ $provider ] ?? null;
	}

	/**
	 * Record the latest rejected webhook intake reason and UTC timestamp for a provider.
	 *
	 * Stores only the closed `WebhookRejected::REASONS` code and UTC timestamp in a fixed
	 * single slot per provider, skipping writes while a rejection for that provider was
	 * already recorded within `REJECTION_THROTTLE_SECONDS`.
	 *
	 * @return self::WRITE_APPLIED|self::WRITE_UNCHANGED|self::WRITE_FAILED
	 */
	public function record_rejected(
		string $provider_code,
		string $reason,
		string $rejected_at
	): string {
		if ( ! in_array( $reason, WebhookRejected::REASONS, true ) ) {
			return self::WRITE_FAILED;
		}
		if ( null === self::parse_timestamp_parts( $rejected_at ) ) {
			return self::WRITE_FAILED;
		}

		try {
			$provider = ProviderCode::parse( $provider_code )->value;
		} catch ( InvalidArgumentException ) {
			return self::WRITE_FAILED;
		}

		$snapshot = ( $this->read_snapshot )();
		$parsed   = $this->parse_map( $snapshot['value'] );
		if ( ! $parsed['writable'] ) {
			return self::WRITE_FAILED;
		}

		$rejections = $parsed['rejections'];
		$existing   = $rejections[ $provider ] ?? null;
		if ( null !== $existing && self::within_window( $existing['rejected_at'], $rejected_at, self::REJECTION_THROTTLE_SECONDS ) ) {
			return self::WRITE_UNCHANGED;
		}
		if ( null === $existing && count( $rejections ) >= self::MAX_REJECTION_RECORDS ) {
			return self::WRITE_FAILED;
		}

		$rejections[ $provider ] = array(
			'schema_version' => self::SCHEMA_VERSION,
			'reason'         => $reason,
			'rejected_at'    => $rejected_at,
		);

		$next = self::storage_map( $parsed['records'], $rejections );
		if ( ( $this->compare_and_swap )( self::OPTION_NAME, $snapshot['value'], $next, $snapshot['exists'] ) ) {
			$this->refresh_option_cache();

			return self::WRITE_APPLIED;
		}
		$this->refresh_option_cache();

		return self::WRITE_FAILED;
	}

	/**
	 * Record an authenticated inbound webhook delivery timestamp and verifying
	 * secret ID while preserving any existing Booster-created signing-secret
	 * provenance for this repository and clearing any older or same-instant
	 * provider rejection slot in the same write.
	 *
	 * @return self::WRITE_APPLIED|self::WRITE_UNCHANGED|self::WRITE_FAILED
	 */
	public function record_verified(
		string $provider_code,
		string $repository_id,
		string $verified_at,
		?string $verified_secret_id = null
	): string {
		if ( ! self::valid_timestamp( $verified_at ) ) {
			return self::WRITE_FAILED;
		}
		if ( null !== $verified_secret_id && ! self::valid_verifying_secret_id( $verified_secret_id ) ) {
			return self::WRITE_FAILED;
		}

		try {
			$provider = ProviderCode::parse( $provider_code )->value;
			$key      = self::key( $provider, $repository_id );
		} catch ( InvalidArgumentException ) {
			return self::WRITE_FAILED;
		}

		return $this->mutate_all(
			static function ( array $records ) use ( $key, $verified_at, $verified_secret_id ): array {
				$current           = $records[ $key ] ?? null;
				$existing_verified = $current['last_verified_at'] ?? null;
				if ( null !== $existing_verified && self::compare_timestamps( $existing_verified, $verified_at ) >= 0 ) {
					return $records;
				}

				$records[ $key ] = array(
					'schema_version'          => self::SCHEMA_VERSION,
					'last_verified_at'        => $verified_at,
					'last_verified_secret_id' => $verified_secret_id,
					'created_secret_id'       => $current['created_secret_id'] ?? null,
					'created_secret_revision' => $current['created_secret_revision'] ?? null,
				);

				return $records;
			},
			static function ( array $rejections ) use ( $provider, $verified_at ): array {
				$existing = $rejections[ $provider ] ?? null;
				if ( null !== $existing && self::compare_timestamps( $existing['rejected_at'], $verified_at ) <= 0 ) {
					unset( $rejections[ $provider ] );
				}

				return $rejections;
			}
		);
	}

	/**
	 * Clear `last_verified_at` and `last_verified_secret_id` after upsert/secret
	 * rotation and store optional provenance when Booster created the repository
	 * signing secret.
	 *
	 * @return self::WRITE_APPLIED|self::WRITE_UNCHANGED|self::WRITE_FAILED
	 */
	public function record_upsert(
		string $provider_code,
		string $repository_id,
		?string $created_secret_id,
		?int $created_secret_revision
	): string {
		if ( ( null === $created_secret_id ) !== ( null === $created_secret_revision ) ) {
			return self::WRITE_FAILED;
		}
		if ( null !== $created_secret_id && ( ! self::valid_secret_id( $created_secret_id ) || $created_secret_revision < 1 ) ) {
			return self::WRITE_FAILED;
		}

		try {
			$key = self::key( $provider_code, $repository_id );
		} catch ( InvalidArgumentException ) {
			return self::WRITE_FAILED;
		}

		return $this->mutate(
			$key,
			static function () use ( $created_secret_id, $created_secret_revision ): ?array {
				if ( null === $created_secret_id || null === $created_secret_revision ) {
					return null;
				}

				return array(
					'schema_version'          => self::SCHEMA_VERSION,
					'last_verified_at'        => null,
					'last_verified_secret_id' => null,
					'created_secret_id'       => $created_secret_id,
					'created_secret_revision' => $created_secret_revision,
				);
			}
		);
	}

	/**
	 * Remove the repository's passive state row (on confirmed webhook removal).
	 *
	 * @return self::WRITE_APPLIED|self::WRITE_UNCHANGED|self::WRITE_FAILED
	 */
	public function delete( string $provider_code, string $repository_id ): string {
		try {
			$key = self::key( $provider_code, $repository_id );
		} catch ( InvalidArgumentException ) {
			return self::WRITE_FAILED;
		}

		return $this->mutate( $key, static fn (): ?array => null );
	}

	/**
	 * Clear passive delivery verification for every repository on a provider whose
	 * `last_verified_secret_id` matches `$secret_id`, preserving any Booster-created
	 * signing-secret provenance and pruning records that become empty.
	 *
	 * @return self::WRITE_APPLIED|self::WRITE_UNCHANGED|self::WRITE_FAILED
	 */
	public function clear_verified_for_secret( string $provider_code, string $secret_id ): string {
		try {
			$prefix = ProviderCode::parse( $provider_code )->value . ':';
		} catch ( InvalidArgumentException ) {
			return self::WRITE_FAILED;
		}
		if ( ! self::valid_verifying_secret_id( $secret_id ) ) {
			return self::WRITE_FAILED;
		}

		return $this->mutate_all(
			static function ( array $records ) use ( $prefix, $secret_id ): array {
				foreach ( $records as $key => $record ) {
					if ( ! str_starts_with( $key, $prefix ) || $record['last_verified_secret_id'] !== $secret_id ) {
						continue;
					}

					if ( null === $record['created_secret_id'] || null === $record['created_secret_revision'] ) {
						unset( $records[ $key ] );
						continue;
					}

					$records[ $key ] = array(
						'schema_version'          => self::SCHEMA_VERSION,
						'last_verified_at'        => null,
						'last_verified_secret_id' => null,
						'created_secret_id'       => $record['created_secret_id'],
						'created_secret_revision' => $record['created_secret_revision'],
					);
				}

				return $records;
			}
		);
	}

	/**
	 * @param callable(?WebhookStateRecord): (?WebhookStateRecord) $transform
	 * @return self::WRITE_APPLIED|self::WRITE_UNCHANGED|self::WRITE_FAILED
	 */
	private function mutate( string $key, callable $transform ): string {
		return $this->mutate_all(
			static function ( array $records ) use ( $key, $transform ): array {
				$current = $records[ $key ] ?? null;
				$next    = $transform( $current );

				if ( $next === $current ) {
					return $records;
				}

				if ( null === $next ) {
					unset( $records[ $key ] );
				} else {
					$records[ $key ] = $next;
				}

				return $records;
			}
		);
	}

	/**
	 * @param callable(array<string, WebhookStateRecord>): array<string, WebhookStateRecord>              $transform
	 * @param (callable(array<string, WebhookRejectionRecord>): array<string, WebhookRejectionRecord>)|null $transform_rejections
	 * @return self::WRITE_APPLIED|self::WRITE_UNCHANGED|self::WRITE_FAILED
	 */
	private function mutate_all( callable $transform, ?callable $transform_rejections = null ): string {
		for ( $attempt = 0; $attempt < self::CAS_ATTEMPTS; ++$attempt ) {
			$snapshot = ( $this->read_snapshot )();
			$parsed   = $this->parse_map( $snapshot['value'] );
			if ( ! $parsed['writable'] ) {
				return self::WRITE_FAILED;
			}

			$records         = $parsed['records'];
			$rejections      = $parsed['rejections'];
			$next_records    = $transform( $records );
			$next_rejections = null === $transform_rejections ? $rejections : $transform_rejections( $rejections );

			if ( $next_records === $records && $next_rejections === $rejections && ! $parsed['dropped'] ) {
				return self::WRITE_UNCHANGED;
			}

			if ( count( $next_records ) > self::MAX_RECORDS || count( $next_rejections ) > self::MAX_REJECTION_RECORDS ) {
				return self::WRITE_FAILED;
			}

			$stored = self::storage_map( $next_records, $next_rejections );
			if ( ( $this->compare_and_swap )( self::OPTION_NAME, $snapshot['value'], $stored, $snapshot['exists'] ) ) {
				$this->refresh_option_cache();

				return self::WRITE_APPLIED;
			}
			$this->refresh_option_cache();
		}

		return self::WRITE_FAILED;
	}

	/**
	 * Parse valid schema-6 repository and provider-rejection rows, silently skipping
	 * legacy/malformed rows while failing closed if either map exceeds its hard cap.
	 *
	 * @return array{
	 *   records:array<string, WebhookStateRecord>,
	 *   rejections:array<string, WebhookRejectionRecord>,
	 *   writable:bool,
	 *   dropped:bool
	 * }
	 */
	private function parse_map( mixed $raw ): array {
		$unwritable = array(
			'records'    => array(),
			'rejections' => array(),
			'writable'   => false,
			'dropped'    => false,
		);
		if ( ! is_array( $raw ) || count( $raw ) > self::MAX_RECORDS + self::MAX_REJECTION_RECORDS ) {
			return $unwritable;
		}

		$records    = array();
		$rejections = array();
		$dropped    = false;
		foreach ( $raw as $key => $row ) {
			if ( ! is_string( $key ) ) {
				$dropped = true;
				continue;
			}

			if ( str_starts_with( $key, self::REJECTION_KEY_PREFIX ) ) {
				$provider = substr( $key, strlen( self::REJECTION_KEY_PREFIX ) );
				$parsed   = self::valid_rejection_provider( $provider ) ? $this->parse_rejection_row( $row ) : null;
				if ( null === $parsed ) {
					$dropped = true;
					continue;
				}
				if ( count( $rejections ) >= self::MAX_REJECTION_RECORDS ) {
					return $unwritable;
				}
				$rejections[ $provider ] = $parsed;
				continue;
			}

			if ( ! self::valid_storage_key( $key ) ) {
				$dropped = true;
				continue;
			}

			$parsed = $this->parse_row( $row );
			if ( null === $parsed ) {
				$dropped = true;
				continue;
			}

			if ( count( $records ) >= self::MAX_RECORDS ) {
				return $unwritable;
			}

			$records[ $key ] = $parsed;
		}

		return array(
			'records'    => $records,
			'rejections' => $rejections,
			'writable'   => true,
			'dropped'    => $dropped,
		);
	}

	/**
	 * Combine repository records and provider rejection slots into the single option map.
	 *
	 * @param array<string, WebhookStateRecord>     $records
	 * @param array<string, WebhookRejectionRecord> $rejections
	 * @return array<string, WebhookStateRecord|WebhookRejectionRecord>
	 */
	private static function storage_map( array $records, array $rejections ): array {
		$stored = $records;
		foreach ( $rejections as $provider => $rejection ) {
			$stored[ self::REJECTION_KEY_PREFIX . $provider ] = $rejection;
		}

		return $stored;
	}

	/** @return WebhookRejectionRecord|null */
	private function parse_rejection_row( mixed $raw ): ?array {
		$expected = array( 'schema_version', 'reason', 'rejected_at' );
		if ( ! is_array( $raw )
			|| count( $raw ) !== count( $expected )
			|| array() !== array_diff( array_keys( $raw ), $expected )
			|| self::SCHEMA_VERSION !== $raw['schema_version']
		) {
			return null;
		}

		$reason      = $raw['reason'];
		$rejected_at = $raw['rejected_at'];
		if ( ! is_string( $reason )
			|| ! in_array( $reason, WebhookRejected::REASONS, true )
			|| ! is_string( $rejected_at )
			|| null === self::parse_timestamp_parts( $rejected_at )
		) {
			return null;
		}

		return array(
			'schema_version' => self::SCHEMA_VERSION,
			'reason'         => $reason,
			'rejected_at'    => $rejected_at,
		);
	}

	/** @return WebhookStateRecord|null */
	private function parse_row( mixed $raw ): ?array {
		$expected = array( 'schema_version', 'last_verified_at', 'last_verified_secret_id', 'created_secret_id', 'created_secret_revision' );
		if ( ! is_array( $raw )
			|| count( $raw ) !== count( $expected )
			|| array() !== array_diff( array_keys( $raw ), $expected )
			|| self::SCHEMA_VERSION !== $raw['schema_version']
		) {
			return null;
		}

		$last_verified_at = $raw['last_verified_at'];
		if ( null !== $last_verified_at && ( ! is_string( $last_verified_at ) || ! self::valid_timestamp( $last_verified_at ) ) ) {
			return null;
		}

		$last_verified_secret_id = $raw['last_verified_secret_id'];
		if ( null !== $last_verified_secret_id
			&& ( null === $last_verified_at || ! is_string( $last_verified_secret_id ) || ! self::valid_verifying_secret_id( $last_verified_secret_id ) )
		) {
			return null;
		}

		$secret_id       = $raw['created_secret_id'];
		$secret_revision = $raw['created_secret_revision'];
		if ( null !== $secret_id && ( ! is_string( $secret_id ) || ! self::valid_secret_id( $secret_id ) ) ) {
			return null;
		}
		if ( null !== $secret_revision && ( ! is_int( $secret_revision ) || $secret_revision < 1 ) ) {
			return null;
		}
		if ( ( null === $secret_id ) !== ( null === $secret_revision ) ) {
			return null;
		}
		if ( null === $last_verified_at && null === $secret_id ) {
			return null;
		}

		return array(
			'schema_version'          => self::SCHEMA_VERSION,
			'last_verified_at'        => $last_verified_at,
			'last_verified_secret_id' => $last_verified_secret_id,
			'created_secret_id'       => $secret_id,
			'created_secret_revision' => $secret_revision,
		);
	}

	private static function valid_storage_key( string $key ): bool {
		$parts = explode( ':', $key, 2 );
		if ( 2 !== count( $parts ) ) {
			return false;
		}

		try {
			return ProviderCode::parse( $parts[0] )->value === $parts[0] && self::valid_repository_id( $parts[1] );
		} catch ( Throwable ) {
			return false;
		}
	}

	private static function valid_repository_id( string $repository_id ): bool {
		return '' !== trim( $repository_id )
			&& strlen( $repository_id ) <= 191
			&& 1 !== preg_match( '/[\x00-\x1F\x7F]/', $repository_id );
	}

	private static function valid_secret_id( string $secret_id ): bool {
		return 1 === preg_match( '/\Awh_[a-f0-9]{24}\z/D', $secret_id );
	}

	private static function valid_verifying_secret_id( string $secret_id ): bool {
		return 1 === preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/D', $secret_id );
	}

	public static function now_utc(): string {
		return ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d\TH:i:s.u\Z' );
	}

	public static function valid_timestamp( string $timestamp ): bool {
		return 1 === preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{6})?Z\z/D', $timestamp );
	}

	private static function valid_rejection_provider( string $provider ): bool {
		try {
			return ProviderCode::parse( $provider )->value === $provider;
		} catch ( Throwable ) {
			return false;
		}
	}

	/** @return array{seconds: int, micros: int}|null */
	private static function parse_timestamp_parts( string $timestamp ): ?array {
		if ( ! self::valid_timestamp( $timestamp ) ) {
			return null;
		}
		$format = 20 === strlen( $timestamp ) ? 'Y-m-d\TH:i:s\Z' : 'Y-m-d\TH:i:s.u\Z';
		$parsed = \DateTimeImmutable::createFromFormat( '!' . $format, $timestamp, new \DateTimeZone( 'UTC' ) );
		if ( false === $parsed || $parsed->format( $format ) !== $timestamp ) {
			return null;
		}

		return array(
			'seconds' => (int) $parsed->format( 'U' ),
			'micros'  => (int) $parsed->format( 'u' ),
		);
	}

	/**
	 * Return whether `$incoming` falls strictly inside `$window_seconds` after `$existing`
	 * (or precedes it due to clock skew), using microsecond-accurate UTC timestamp comparison.
	 *
	 * @internal Shared timestamp-window guard for webhook rejection throttling and push cooldowns.
	 */
	public static function within_window( string $existing, string $incoming, int $window_seconds ): bool {
		if ( $window_seconds <= 0 ) {
			return false;
		}
		$existing_parts = self::parse_timestamp_parts( $existing );
		$incoming_parts = self::parse_timestamp_parts( $incoming );
		if ( null === $existing_parts || null === $incoming_parts ) {
			return false;
		}
		$delta_seconds = $incoming_parts['seconds'] - $existing_parts['seconds'];

		return $delta_seconds < $window_seconds
			|| ( $window_seconds === $delta_seconds && $incoming_parts['micros'] < $existing_parts['micros'] );
	}

	/**
	 * Return whether a recorded rejection is superseded by a newer or same-instant
	 * verified delivery for the same provider in `$records`.
	 *
	 * @param array<string, WebhookStateRecord> $records
	 */
	public static function rejection_superseded( array $records, string $provider_code, string $rejected_at ): bool {
		$prefix = $provider_code . ':';
		foreach ( $records as $key => $record ) {
			if ( str_starts_with( $key, $prefix )
				&& null !== $record['last_verified_at']
				&& self::compare_timestamps( $rejected_at, $record['last_verified_at'] ) <= 0
			) {
				return true;
			}
		}

		return false;
	}

	/** Format a valid stored UTC timestamp to whole-second ISO-8601 UTC (`YYYY-MM-DDTHH:MM:SSZ`). */
	public static function utc_seconds( string $timestamp ): string {
		return substr( $timestamp, 0, 19 ) . 'Z';
	}

	public static function compare_timestamps( string $left, string $right ): int {
		$normalized_left  = 20 === strlen( $left ) ? substr( $left, 0, 19 ) . '.000000Z' : $left;
		$normalized_right = 20 === strlen( $right ) ? substr( $right, 0, 19 ) . '.000000Z' : $right;

		return strcmp( $normalized_left, $normalized_right );
	}

	private function refresh_option_cache(): void {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::OPTION_NAME, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
	}
}
