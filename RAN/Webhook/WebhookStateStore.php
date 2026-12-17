<?php
/**
 * Per-repository passive webhook verification and signing-secret provenance store.
 *
 * @package RAN\Booster
 */

declare( strict_types = 1 );

namespace RAN\Webhook;

use Closure;
use InvalidArgumentException;
use RAN\RepositoryProvider\ProviderCode;
use Throwable;

/**
 * Minimal per-repository webhook state stored under Core's existing option.
 *
 * Keeps only passive inbound delivery verification (`last_verified_at`,
 * `last_verified_secret_id`) and optional provenance for a Booster-created
 * repository signing secret (`created_secret_id`, `created_secret_revision`).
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
 */
final class WebhookStateStore {
	public const OPTION_NAME     = 'ran_booster_assisted_hooks_installations';
	public const SCHEMA_VERSION  = 6;
	public const WRITE_APPLIED   = 'applied';
	public const WRITE_UNCHANGED = 'unchanged';
	public const WRITE_CONFLICT  = 'conflict';
	public const WRITE_FAILED    = 'failed';

	private const CAS_ATTEMPTS = 5;
	private const MAX_RECORDS  = 1000;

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
	 * Record an authenticated inbound webhook delivery timestamp and verifying
	 * secret ID while preserving any existing Booster-created signing-secret
	 * provenance for this repository.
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
			$key = self::key( $provider_code, $repository_id );
		} catch ( InvalidArgumentException ) {
			return self::WRITE_FAILED;
		}

		return $this->mutate(
			$key,
			static function ( ?array $current ) use ( $verified_at, $verified_secret_id ): ?array {
				$existing_verified = $current['last_verified_at'] ?? null;
				if ( null !== $existing_verified && self::compare_timestamps( $existing_verified, $verified_at ) >= 0 ) {
					return $current;
				}

				return array(
					'schema_version'          => self::SCHEMA_VERSION,
					'last_verified_at'        => $verified_at,
					'last_verified_secret_id' => $verified_secret_id,
					'created_secret_id'       => $current['created_secret_id'] ?? null,
					'created_secret_revision' => $current['created_secret_revision'] ?? null,
				);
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
	 * @param callable(array<string, WebhookStateRecord>): array<string, WebhookStateRecord> $transform
	 * @return self::WRITE_APPLIED|self::WRITE_UNCHANGED|self::WRITE_FAILED
	 */
	private function mutate_all( callable $transform ): string {
		for ( $attempt = 0; $attempt < self::CAS_ATTEMPTS; ++$attempt ) {
			$snapshot = ( $this->read_snapshot )();
			$parsed   = $this->parse_map( $snapshot['value'] );
			if ( ! $parsed['writable'] ) {
				return self::WRITE_FAILED;
			}

			$records = $parsed['records'];
			$next    = $transform( $records );

			if ( $next === $records && ! $parsed['dropped'] ) {
				return self::WRITE_UNCHANGED;
			}

			if ( count( $next ) > self::MAX_RECORDS ) {
				return self::WRITE_FAILED;
			}

			if ( ( $this->compare_and_swap )( self::OPTION_NAME, $snapshot['value'], $next, $snapshot['exists'] ) ) {
				$this->refresh_option_cache();

				return self::WRITE_APPLIED;
			}
			$this->refresh_option_cache();
		}

		return self::WRITE_FAILED;
	}

	/**
	 * Parse valid schema-6 rows and silently skip legacy/malformed rows so old
	 * schema-5 entries drop out on the next CAS write.
	 *
	 * @return array{records:array<string, WebhookStateRecord>,writable:bool,dropped:bool}
	 */
	private function parse_map( mixed $raw ): array {
		if ( ! is_array( $raw ) || count( $raw ) > self::MAX_RECORDS ) {
			return array(
				'records'  => array(),
				'writable' => false,
				'dropped'  => false,
			);
		}

		$records = array();
		$dropped = false;
		foreach ( $raw as $key => $row ) {
			if ( ! is_string( $key ) || ! self::valid_storage_key( $key ) ) {
				$dropped = true;
				continue;
			}

			$parsed = $this->parse_row( $row );
			if ( null === $parsed ) {
				$dropped = true;
				continue;
			}

			$records[ $key ] = $parsed;
		}

		return array(
			'records'  => $records,
			'writable' => true,
			'dropped'  => $dropped,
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
		if ( ( null === $secret_id ) !== ( null === $secret_revision ) ) {
			return null;
		}
		if ( null !== $secret_id && ( ! is_string( $secret_id ) || ! self::valid_secret_id( $secret_id ) || ! is_int( $secret_revision ) || $secret_revision < 1 ) ) {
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
