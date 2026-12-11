<?php

declare(strict_types=1);

namespace RAN\Secrets;

// Base64 is the explicit canonical storage encoding for the binary site key.

use RuntimeException;

/**
 * Owns the one database-held key used by the encrypted secrets sidecar.
 *
 * The option row stores a canonical PHP-serialized single-key array so
 * wp-admin/options.php hides and disables it. Direct $wpdb queries bypass
 * persistent object caches and distinguish database read failure from absence.
 * Callers receive only the decoded 32-byte key and may remove it only through
 * the exact-value cleanup seam.
 */
class SiteKeyStore {

	public const OPTION_NAME        = 'ran_booster_secrets_key_v1';
	private const KEY_BYTES         = 32;
	private const SERIALIZED_PREFIX = 'a:1:{s:3:"key";s:44:"';
	private const SERIALIZED_SUFFIX = '";}';
	private object $missing_value;

	public function __construct() {
		$this->missing_value = new \stdClass();
	}

	/**
	 * Load the decoded 32-byte site key, or null only when its database row is proven absent.
	 */
	public function load( bool $repair_autoload = true ): ?string {
		$value = $this->read_stored_value();
		if ( $this->missing_value === $value ) {
			return null;
		}

		$legacy = false;
		$key    = $this->decode_stored_key( $value, $legacy );
		$this->verify_non_autoloaded( $repair_autoload );
		if ( $legacy && $repair_autoload ) {
			$this->upgrade_legacy_value( $key );
		}

		return $key;
	}

	/**
	 * Load the existing site key or atomically create one when proven absent.
	 *
	 * @return array{key: string, created: bool}
	 */
	public function load_or_create(): array {
		$existing = $this->load();
		if ( null !== $existing ) {
			return array(
				'key'     => $existing,
				'created' => false,
			);
		}

		$key = $this->generate_key();
		$this->require_raw_key( $key );
		$encoded = $this->encode_stored_value( $key );
		$created = $this->add_stored_value( $encoded );
		if ( ! $created ) {
			$this->invalidate_option_cache();
		}
		$stored = $this->load();

		if ( null === $stored ) {
			throw new RuntimeException( 'The Booster site key could not be created.' );
		}
		if ( $created && ! hash_equals( $key, $stored ) ) {
			throw new RuntimeException( 'The Booster site key could not be verified.' );
		}

		return array(
			'key'     => $stored,
			'created' => $created,
		);
	}

	/**
	 * Remove only the exact key supplied by a failed first-write or cleanup operation.
	 */
	public function delete_exact( #[\SensitiveParameter] string $key ): bool {
		$this->require_raw_key( $key );
		$result = $this->delete_stored_value_exact(
			$this->encode_stored_value( $key ),
			$this->encode_raw_key( $key )
		);

		if ( false === $result || $result < 0 || $result > 1 ) {
			throw new RuntimeException( 'The Booster site key could not be removed safely.' );
		}
		if ( 1 !== $result ) {
			return false;
		}

		$this->invalidate_option_cache();

		return true;
	}

	protected function read_stored_value(): mixed {
		global $wpdb;

		if ( null === $wpdb && ! class_exists( 'wpdb', false ) ) {
			return $this->missing_value;
		}
		if ( ! $this->has_database( $wpdb ) ) {
			throw new RuntimeException( 'The Booster site key database connection is unavailable.' );
		}

		$query = $wpdb->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s',
			$wpdb->options,
			self::OPTION_NAME
		);
		$state = $this->run_query( $wpdb, $query );

		if ( false === $state['result'] || $state['has_error'] || ! is_array( $state['rows'] ) ) {
			throw new RuntimeException( 'The Booster site key could not be read from the database.' );
		}
		if ( 0 === $state['result'] && array() === $state['rows'] ) {
			return $this->missing_value;
		}
		if ( 1 !== $state['result'] || 1 !== count( $state['rows'] ) ) {
			throw new RuntimeException( 'The Booster site key could not be verified in the database.' );
		}

		$row = $state['rows'][0] ?? null;
		if ( ! is_object( $row ) || ! isset( $row->option_value ) || ! is_string( $row->option_value ) ) {
			throw new RuntimeException( 'The Booster site key could not be read from the database.' );
		}

		return $row->option_value;
	}

	protected function missing_stored_value(): object {
		return $this->missing_value;
	}

	protected function add_stored_value( #[\SensitiveParameter] string $encoded ): bool {
		global $wpdb;

		if ( ! $this->has_database( $wpdb ) ) {
			return false;
		}

		$query = $wpdb->prepare(
			'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)',
			$wpdb->options,
			self::OPTION_NAME,
			$encoded,
			'off'
		);
		$state = $this->run_query( $wpdb, $query );
		if ( 1 !== $state['result'] || $state['has_error'] ) {
			return false;
		}

		$this->invalidate_option_cache();

		return true;
	}

	protected function read_autoload_value(): ?string {
		global $wpdb;

		if ( ! $this->has_database( $wpdb ) ) {
			return null;
		}

		$query = $wpdb->prepare(
			'SELECT autoload FROM %i WHERE option_name = %s',
			$wpdb->options,
			self::OPTION_NAME
		);
		$state = $this->run_query( $wpdb, $query );
		if ( 1 !== $state['result'] || $state['has_error'] || ! is_array( $state['rows'] ) || 1 !== count( $state['rows'] ) ) {
			return null;
		}

		$row = $state['rows'][0] ?? null;

		return is_object( $row ) && isset( $row->autoload ) && is_string( $row->autoload )
			? $row->autoload
			: null;
	}

	protected function repair_autoload_value(): void {
		global $wpdb;

		if ( ! $this->has_database( $wpdb ) ) {
			return;
		}

		$query = $wpdb->prepare(
			'UPDATE %i SET autoload = %s WHERE option_name = %s',
			$wpdb->options,
			'off',
			self::OPTION_NAME
		);
		$this->run_query( $wpdb, $query );
		$this->invalidate_option_cache();
	}

	protected function upgrade_stored_value(
		#[\SensitiveParameter] string $legacy_encoded,
		#[\SensitiveParameter] string $canonical_encoded
	): int|false {
		global $wpdb;

		if ( ! $this->has_database( $wpdb ) ) {
			return false;
		}

		$query = $wpdb->prepare(
			'UPDATE %i SET option_value = %s WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)',
			$wpdb->options,
			$canonical_encoded,
			self::OPTION_NAME,
			$legacy_encoded
		);
		$state = $this->run_query( $wpdb, $query );

		return ! $state['has_error'] && is_int( $state['result'] ) ? $state['result'] : false;
	}

	protected function delete_stored_value_exact(
		#[\SensitiveParameter] string $encoded,
		#[\SensitiveParameter] ?string $legacy_encoded = null
	): int|false {
		global $wpdb;

		if ( ! $this->has_database( $wpdb ) ) {
			return false;
		}

		$query = null === $legacy_encoded
			? $wpdb->prepare(
				'DELETE FROM %i WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)',
				$wpdb->options,
				self::OPTION_NAME,
				$encoded
			)
			: $wpdb->prepare(
				'DELETE FROM %i WHERE option_name = %s AND (CAST(option_value AS BINARY) = CAST(%s AS BINARY) OR CAST(option_value AS BINARY) = CAST(%s AS BINARY))',
				$wpdb->options,
				self::OPTION_NAME,
				$encoded,
				$legacy_encoded
			);
		$state = $this->run_query( $wpdb, $query );

		return ! $state['has_error'] && is_int( $state['result'] ) ? $state['result'] : false;
	}

	protected function invalidate_option_cache(): void {
		if ( ! function_exists( 'wp_cache_delete' ) ) {
			return;
		}

		wp_cache_delete( self::OPTION_NAME, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	protected function generate_key(): string {
		return random_bytes( self::KEY_BYTES );
	}

	private function encode_raw_key( #[\SensitiveParameter] string $key ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Canonical site-key storage bytes require strict base64 decoding and exact re-encoding; this is not obfuscation.
		return base64_encode( $key );
	}

	private function encode_stored_value( #[\SensitiveParameter] string $key ): string {
		return self::SERIALIZED_PREFIX . $this->encode_raw_key( $key ) . self::SERIALIZED_SUFFIX;
	}

	private function decode_stored_key( #[\SensitiveParameter] mixed $value, bool &$legacy = false ): string {
		$legacy = false;
		if ( ! is_string( $value ) ) {
			throw new RuntimeException( 'The Booster site key is invalid.' );
		}

		if ( str_starts_with( $value, self::SERIALIZED_PREFIX ) && str_ends_with( $value, self::SERIALIZED_SUFFIX ) ) {
			$encoded = substr(
				$value,
				strlen( self::SERIALIZED_PREFIX ),
				-strlen( self::SERIALIZED_SUFFIX )
			);
		} else {
			$encoded = $value;
			$legacy  = true;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Canonical site-key storage bytes require strict base64 decoding and exact re-encoding; this is not obfuscation.
		$key = base64_decode( $encoded, true );
		if ( false === $key
			|| self::KEY_BYTES !== strlen( $key )
			|| ! hash_equals( $this->encode_raw_key( $key ), $encoded )
		) {
			throw new RuntimeException( 'The Booster site key is invalid.' );
		}

		return $key;
	}

	private function upgrade_legacy_value( #[\SensitiveParameter] string $key ): void {
		$updated = $this->upgrade_stored_value(
			$this->encode_raw_key( $key ),
			$this->encode_stored_value( $key )
		);
		if ( false === $updated || $updated < 0 || $updated > 1 ) {
			throw new RuntimeException( 'The Booster site key storage format could not be secured.' );
		}
		$this->invalidate_option_cache();
		if ( 1 === $updated ) {
			return;
		}

		$current = $this->read_stored_value();
		if ( $this->missing_value === $current ) {
			throw new RuntimeException( 'The Booster site key storage format could not be secured.' );
		}
		$still_legacy = false;
		$stored       = $this->decode_stored_key( $current, $still_legacy );
		if ( $still_legacy || ! hash_equals( $key, $stored ) ) {
			throw new RuntimeException( 'The Booster site key storage format could not be secured.' );
		}
	}

	/** @phpstan-assert-if-true \wpdb $wpdb */
	private function has_database( mixed $wpdb ): bool {
		return is_object( $wpdb )
			&& isset( $wpdb->options )
			&& is_string( $wpdb->options )
			&& '' !== $wpdb->options
			&& method_exists( $wpdb, 'prepare' )
			&& method_exists( $wpdb, 'query' );
	}

	/**
	 * Execute a prepared direct wp_options query while suppressing error output
	 * and scrubbing SAVEQUERIES and wpdb buffers even on failure.
	 *
	 * @param \wpdb $wpdb
	 * @return array{result: int|bool, has_error: bool, rows: array<int, mixed>|null}
	 */
	private function run_query( object $wpdb, #[\SensitiveParameter] mixed $query ): array {
		if ( ! is_string( $query ) || '' === $query ) {
			return array(
				'result'    => false,
				'has_error' => false,
				'rows'      => null,
			);
		}

		$suppress_errors      = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( ... ) : null;
		$previous_suppression = null !== $suppress_errors ? (bool) $suppress_errors( true ) : null;
		$before_queries       = get_object_vars( $wpdb )['queries'] ?? null;
		$queries_before       = is_array( $before_queries ) ? count( $before_queries ) : 0;
		$ezsql_errors_before  = isset( $GLOBALS['EZSQL_ERROR'] ) && is_array( $GLOBALS['EZSQL_ERROR'] )
			? count( $GLOBALS['EZSQL_ERROR'] )
			: 0;

		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct SQL keeps the site key out of persistent object caches and distinguishes read failure from absence.
			$result    = $wpdb->query( $query );
			$has_error = '' !== $wpdb->last_error;
			$rows      = isset( $wpdb->last_result ) && is_array( $wpdb->last_result ) ? $wpdb->last_result : null;

			return array(
				'result'    => $result,
				'has_error' => $has_error,
				'rows'      => $rows,
			);
		} finally {
			if ( method_exists( $wpdb, 'flush' ) ) {
				$wpdb->flush();
			}
			$vars = get_object_vars( $wpdb );
			if ( array_key_exists( 'last_query', $vars ) ) {
				$wpdb->last_query = '';
			}
			if ( array_key_exists( 'last_error', $vars ) ) {
				$wpdb->last_error = '';
			}
			if ( array_key_exists( 'func_call', $vars ) ) {
				$wpdb->func_call = '';
			}
			if ( array_key_exists( 'last_result', $vars ) && is_array( $vars['last_result'] ) ) {
				$wpdb->last_result = array();
			}
			if ( array_key_exists( 'queries', $vars ) && is_array( $vars['queries'] ) && count( $vars['queries'] ) > $queries_before ) {
				$wpdb->queries = array_slice( $wpdb->queries, 0, $queries_before );
			}
			if ( isset( $GLOBALS['EZSQL_ERROR'] ) && is_array( $GLOBALS['EZSQL_ERROR'] ) && count( $GLOBALS['EZSQL_ERROR'] ) > $ezsql_errors_before ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Truncate only entries appended to $EZSQL_ERROR by this site-key query so key-bearing SQL never persists in diagnostics.
				$GLOBALS['EZSQL_ERROR'] = array_slice( $GLOBALS['EZSQL_ERROR'], 0, $ezsql_errors_before );
			}
			if ( null !== $previous_suppression && null !== $suppress_errors ) {
				$suppress_errors( $previous_suppression );
			}
		}
	}

	private function require_raw_key( #[\SensitiveParameter] string $key ): void {
		if ( self::KEY_BYTES !== strlen( $key ) ) {
			throw new RuntimeException( 'The Booster site key is invalid.' );
		}
	}

	private function verify_non_autoloaded( bool $repair ): void {
		$autoload = $this->read_autoload_value();
		if ( null === $autoload ) {
			throw new RuntimeException( 'The Booster site key autoload setting could not be verified.' );
		}
		if ( ! $this->is_autoloaded( $autoload ) ) {
			return;
		}
		if ( ! $repair ) {
			throw new RuntimeException( 'The Booster site key autoload setting is insecure.' );
		}

		$this->repair_autoload_value();
		$autoload = $this->read_autoload_value();
		if ( null === $autoload || $this->is_autoloaded( $autoload ) ) {
			throw new RuntimeException( 'The Booster site key autoload setting could not be secured.' );
		}
	}

	private function is_autoloaded( string $value ): bool {
		$autoloaded = function_exists( 'wp_autoload_values_to_autoload' )
			? wp_autoload_values_to_autoload()
			: array( 'yes', 'on', 'auto-on', 'auto' );

		return in_array( $value, $autoloaded, true );
	}
}
