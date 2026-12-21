<?php
/**
 * Fail-closed managed-package credential usage reads and atomic credential reassignment.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Storage;

use RAN\RepositoryProvider\ProviderCode;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RuntimeException;

/**
 * Fail-closed, display-safe reads of managed packages using one credential.
 */
final class CredentialUsageReader {

	private const DISPLAY_LIMIT = 20;

	private Database $database_lifecycle;

	public function __construct(
		private ?object $database = null,
		private ?string $table_name = null,
		?Database $database_lifecycle = null
	) {
		$this->database_lifecycle = $database_lifecycle ?? new Database( $database );
	}

	/**
	 * Read managed packages explicitly referencing one credential.
	 *
	 * @return array{total: int, packages: list<array{type: string, identifier: string, installed: bool}>}
	 */
	public function read( ProviderCode|string $provider, string $credential_id ): array {
		$this->require_database_ready( self::verify_db_unavailable_message() );
		$provider_code = $provider instanceof ProviderCode ? $provider : ProviderCode::parse( $provider );
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $credential_id ) ) {
			throw new RuntimeException( 'The repository credential identity is invalid.' );
		}
		[ $database, $table ] = $this->resolve_database( self::verify_failed_message() );

		[ $where, $arguments ] = $this->credential_where_clause( $provider_code->value, $credential_id );
		$count_query           = $database->prepare( 'SELECT COUNT(*) FROM %i' . $where, $table, ...$arguments );
		if ( ! is_string( $count_query ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal storage exception copy; escaped at the admin boundary.
			throw new RuntimeException( self::verify_failed_message() );
		}
		// This safety-critical check must read current references immediately before deletion.
		$total = $this->read_count( $database, $count_query );
		if ( 0 === $total ) {
			return array(
				'total'    => 0,
				'packages' => array(),
			);
		}

		$detail_query = $database->prepare(
			'SELECT package_type AS type, package FROM %i' . $where . ' ORDER BY package_type ASC, package ASC, id ASC LIMIT %d',
			$table,
			...$arguments,
			...array( self::DISPLAY_LIMIT )
		);
		if ( ! is_string( $detail_query ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal storage exception copy; escaped at the admin boundary.
			throw new RuntimeException( self::verify_failed_message() );
		}
		// This bounded list explains the live references that block credential deletion.
		$rows = $database->get_results( $detail_query );
		$this->assert_query_succeeded( $database );
		if ( ! is_array( $rows ) || count( $rows ) !== min( $total, self::DISPLAY_LIMIT ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal storage exception copy; escaped at the admin boundary.
			throw new RuntimeException( self::verify_failed_message() );
		}

		$packages = array();
		foreach ( $rows as $row ) {
			if ( ! is_object( $row ) || ! isset( $row->type, $row->package ) || ! is_string( $row->package ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal storage exception copy; escaped at the admin boundary.
				throw new RuntimeException( self::verify_failed_message() );
			}
			$type_value = $row->type;
			if ( ! ( is_int( $type_value ) && in_array( $type_value, array( 1, 2 ), true ) )
				&& ! ( is_string( $type_value ) && in_array( $type_value, array( '1', '2' ), true ) ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal storage exception copy; escaped at the admin boundary.
				throw new RuntimeException( self::verify_failed_message() );
			}
			$type       = (string) $type_value;
			$identifier = $row->package;
			if ( '' === $identifier || trim( $identifier ) !== $identifier || strlen( $identifier ) > 255 || preg_match( '/[\x00-\x1F\x7F]/', $identifier ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal storage exception copy; escaped at the admin boundary.
				throw new RuntimeException( self::verify_failed_message() );
			}

			$packages[] = array(
				'type'       => '1' === $type ? 'plugin' : 'theme',
				'identifier' => $identifier,
				'installed'  => $this->is_installed( $type, $identifier ),
			);
		}

		return array(
			'total'    => $total,
			'packages' => $packages,
		);
	}

	/** Count private managed packages explicitly referencing one credential. */
	public function count_private( ProviderCode|string $provider, string $credential_id ): int {
		$this->require_database_ready( self::verify_db_unavailable_message() );
		$provider_code = $provider instanceof ProviderCode ? $provider : ProviderCode::parse( $provider );
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $credential_id ) ) {
			throw new RuntimeException( 'The repository credential identity is invalid.' );
		}
		[ $database, $table ] = $this->resolve_database( self::verify_failed_message() );

		[ $where, $arguments ] = $this->credential_where_clause( $provider_code->value, $credential_id );
		$count_query           = $database->prepare( 'SELECT COUNT(*) FROM %i' . $where . ' AND private = 1', $table, ...$arguments );
		if ( ! is_string( $count_query ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal storage exception copy; escaped at the admin boundary.
			throw new RuntimeException( self::verify_failed_message() );
		}

		return $this->read_count( $database, $count_query );
	}

	/**
	 * Atomically reassign every managed package using one credential on a provider to another credential,
	 * or clear the credential reference for default/public access when $to_credential_id is null.
	 *
	 * @return int Number of managed package rows updated.
	 */
	public function reassign( ProviderCode|string $provider, string $from_credential_id, ?string $to_credential_id ): int {
		$this->require_database_ready( self::reassign_db_unavailable_message() );
		$provider_code = $provider instanceof ProviderCode ? $provider : ProviderCode::parse( $provider );
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $from_credential_id )
			|| ( null !== $to_credential_id
				&& ( 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $to_credential_id )
					|| $from_credential_id === $to_credential_id ) ) ) {
			throw new RuntimeException( 'The replacement repository credential identity is invalid.' );
		}
		[ $database, $table ] = $this->resolve_database( self::reassign_failed_message() );

		[ $where, $arguments ] = $this->credential_where_clause( $provider_code->value, $from_credential_id );

		$update_query = null === $to_credential_id
			? $database->prepare(
				'UPDATE %i SET credential_id = NULL, source_revision = source_revision + 1' . $where,
				$table,
				...$arguments
			)
			: $database->prepare(
				'UPDATE %i SET credential_id = %s, source_revision = source_revision + 1' . $where,
				$table,
				$to_credential_id,
				...$arguments
			);
		$count_query  = $database->prepare(
			'SELECT COUNT(*) FROM %i' . $where,
			$table,
			...$arguments
		);
		if ( ! is_string( $update_query ) || ! is_string( $count_query ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal storage exception copy; escaped at the admin boundary.
			throw new RuntimeException( self::reassign_failed_message() );
		}

		try {
			$updated = AtomicStorage::serializable_transaction(
				$database,
				function () use ( $database, $update_query, $count_query ): int {
					$updated = $database->query( $update_query );
					$this->assert_query_succeeded( $database );
					if ( ! is_int( $updated ) || $updated < 0 ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal storage exception copy; escaped at the admin boundary.
						throw new RuntimeException( self::reassign_failed_message() );
					}

					$remaining = $database->get_var( $count_query );
					$this->assert_query_succeeded( $database );
					if ( ( ! is_int( $remaining ) && ( ! is_string( $remaining ) || '0' !== $remaining ) ) || 0 !== (int) $remaining ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal storage exception copy; escaped at the admin boundary.
						throw new RuntimeException( self::reassign_verify_failed_message() );
					}

					return $updated;
				},
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal storage exception copy; escaped at the admin boundary.
				static fn (): never => throw new RuntimeException( self::reassign_failed_message() ),
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal storage exception copy; escaped at the admin boundary.
				static fn (): never => throw new RuntimeException( self::reassign_failed_message() ),
				commit: function () use ( $database ): bool {
					if ( false === $database->query( 'COMMIT' ) ) {
						return false;
					}
					$this->assert_query_succeeded( $database );

					return true;
				}
			);
			if ( $updated > 0 ) {
				ManagedReleaseTargetRegistrar::invalidate_cached_offers( 'plugin' );
				ManagedReleaseTargetRegistrar::invalidate_cached_offers( 'theme' );
			}

			return $updated;
		} catch ( \Throwable $failure ) {
			if ( $failure instanceof RuntimeException ) {
				throw $failure;
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal failure is not rendered; retain the original failure chain.
			throw new RuntimeException( self::reassign_failed_message(), 0, $failure );
		}
	}

	private function is_installed( string $type, string $identifier ): bool {
		if ( '1' === $type ) {
			$segments = explode( '/', $identifier );
			if ( ! defined( 'WP_PLUGIN_DIR' )
				|| array_intersect( $segments, array( '.', '..' ) )
				|| 1 !== preg_match( '#^(?:[A-Za-z0-9._-]+/)*[A-Za-z0-9._-]+\.php$#D', $identifier ) ) {
				return false;
			}

			return is_file( WP_PLUGIN_DIR . '/' . $identifier );
		}

		if ( ! function_exists( 'get_theme_root' ) || in_array( $identifier, array( '.', '..' ), true ) || 1 !== preg_match( '/^[A-Za-z0-9._-]+$/D', $identifier ) ) {
			return false;
		}

		// A theme is installed when WordPress can read its stylesheet under the theme's own root.
		return is_file( get_theme_root( $identifier ) . '/' . $identifier . '/style.css' );
	}

	private function require_database_ready( string $unavailable_message ): void {
		try {
			$this->database_lifecycle->require_ready();
		} catch ( DatabaseCompatibilityFailure | DatabaseLifecycleFailure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal storage exception copy; escaped at the admin boundary.
			throw new RuntimeException( $unavailable_message );
		}
	}

	/**
	 * @return array{0: \wpdb|CredentialUsageConnection, 1: string}
	 */
	private function resolve_database( string $connection_message ): array {
		$database = $this->database;
		if ( null === $database ) {
			global $wpdb;
			$database = $wpdb;
		}
		if ( ! $database instanceof \wpdb && ! $database instanceof CredentialUsageConnection ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal storage exception copy; escaped at the admin boundary.
			throw new RuntimeException( $connection_message );
		}

		return array( $database, $this->table_name ?? ran_booster_table_name() );
	}

	/**
	 * @return array{0: string, 1: list<string>}
	 */
	private function credential_where_clause( string $provider_value, string $credential_id ): array {
		return array(
			' WHERE provider = %s AND credential_id = %s AND CAST(provider AS BINARY) = CAST(%s AS BINARY) AND CAST(credential_id AS BINARY) = CAST(%s AS BINARY)',
			array( $provider_value, $credential_id, $provider_value, $credential_id ),
		);
	}

	private function read_count( \wpdb|CredentialUsageConnection $database, string $count_query ): int {
		$count = $database->get_var( $count_query );
		$this->assert_query_succeeded( $database );
		if ( ! is_int( $count ) && ( ! is_string( $count ) || 1 !== preg_match( '/^(0|[1-9][0-9]*)$/D', $count ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal storage exception copy; escaped at the admin boundary.
			throw new RuntimeException( self::verify_failed_message() );
		}

		$total = (int) $count;
		if ( $total < 0 || ( is_string( $count ) && (string) $total !== $count ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal storage exception copy; escaped at the admin boundary.
			throw new RuntimeException( self::verify_failed_message() );
		}

		return $total;
	}

	private function assert_query_succeeded( object $database ): void {
		$error = property_exists( $database, 'last_error' ) ? trim( (string) $database->last_error ) : '';
		if ( '' !== $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal storage exception copy; escaped at the admin boundary.
			throw new RuntimeException( self::verify_failed_message() );
		}
	}

	private static function verify_db_unavailable_message(): string {
		return self::can_translate()
			? __( 'Booster could not verify repository credential usage because database storage is unavailable.', 'ran-booster' )
			: 'Booster could not verify repository credential usage because database storage is unavailable.';
	}

	private static function verify_failed_message(): string {
		return self::can_translate()
			? __( 'Booster could not verify repository credential usage.', 'ran-booster' )
			: 'Booster could not verify repository credential usage.';
	}

	private static function reassign_db_unavailable_message(): string {
		return self::can_translate()
			? __( 'Booster could not reassign connected packages because database storage is unavailable.', 'ran-booster' )
			: 'Booster could not reassign connected packages because database storage is unavailable.';
	}

	private static function reassign_failed_message(): string {
		return self::can_translate()
			? __( 'Booster could not reassign connected packages to the replacement credential.', 'ran-booster' )
			: 'Booster could not reassign connected packages to the replacement credential.';
	}

	private static function reassign_verify_failed_message(): string {
		return self::can_translate()
			? __( 'Booster could not verify that connected packages were reassigned.', 'ran-booster' )
			: 'Booster could not verify that connected packages were reassigned.';
	}

	private static function can_translate(): bool {
		return function_exists( '__' ) && ( ! function_exists( 'did_action' ) || did_action( 'init' ) > 0 );
	}
}
