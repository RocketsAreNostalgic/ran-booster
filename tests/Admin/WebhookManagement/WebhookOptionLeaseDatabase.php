<?php
/**
 * In-memory wp_options CAS lease double for webhook management controller and coordinator tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\WebhookManagement;

/**
 * Simulates wp_options atomic option-lease SQL statements for WebhookOperationCoordinator tests.
 */
final class WebhookOptionLeaseDatabase {
	public string $options    = 'wp_options';
	public string $last_error = '';
	/** @var array<string, string> */
	public array $rows = array();
	/** @var list<string> */
	public array $queries             = array();
	public ?\Throwable $acquire_throw = null;
	public ?\Throwable $release_throw = null;

	/** @return array{string, list<mixed>} */
	public function prepare( string $query, mixed ...$args ): array {
		return array( $query, array_values( $args ) );
	}

	/**
	 * @param array{string, list<mixed>} $prepared
	 * @return array{option_value: string}|null
	 */
	public function get_row( array $prepared, string $output = 'OBJECT' ): ?array {
		unset( $output );
		[$sql, $args]    = $prepared;
		$this->queries[] = $sql;
		$option          = is_string( $args[1] ?? null ) ? $args[1] : '';

		return array_key_exists( $option, $this->rows )
			? array( 'option_value' => $this->rows[ $option ] )
			: null;
	}

	/** @param array{string, list<mixed>} $prepared */
	public function query( array $prepared ): int {
		[$sql, $args]    = $prepared;
		$this->queries[] = $sql;
		if ( str_starts_with( $sql, 'INSERT IGNORE' ) ) {
			if ( null !== $this->acquire_throw ) {
				throw $this->acquire_throw;
			}
			$option = is_string( $args[1] ?? null ) ? $args[1] : '';
			if ( isset( $this->rows[ $option ] ) ) {
				return 0;
			}
			$this->rows[ $option ] = (string) ( $args[2] ?? '' );
			return 1;
		}
		if ( str_starts_with( $sql, 'UPDATE' ) ) {
			if ( null !== $this->acquire_throw ) {
				throw $this->acquire_throw;
			}
			$option   = is_string( $args[2] ?? null ) ? $args[2] : '';
			$expected = (string) ( $args[3] ?? '' );
			if ( ( $this->rows[ $option ] ?? null ) !== $expected ) {
				return 0;
			}
			$this->rows[ $option ] = (string) ( $args[1] ?? '' );
			return 1;
		}
		if ( str_starts_with( $sql, 'DELETE' ) ) {
			if ( null !== $this->release_throw ) {
				throw $this->release_throw;
			}
			$option   = is_string( $args[1] ?? null ) ? $args[1] : '';
			$expected = (string) ( $args[2] ?? '' );
			if ( ( $this->rows[ $option ] ?? null ) !== $expected ) {
				return 0;
			}
			unset( $this->rows[ $option ] );
			return 1;
		}
		return 0;
	}
}
