<?php
/**
 * In-memory wp_options CAS lease database double for deterministic AtomicStorage tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Support;

use Closure;

/** Simulates byte-exact wp_options INSERT IGNORE, CAS UPDATE, CAS DELETE, and bounded prefix scans. */
final class OptionsLeaseDatabase {

	public string $options         = 'wp_options';
	public string $last_error      = '';
	public ?Closure $before_insert = null;
	public ?Closure $before_update = null;
	public ?Closure $before_delete = null;
	public bool $fail_writes       = false;
	public bool $fail_reads        = false;
	public bool $fail_next_insert  = false;
	public bool $fail_next_update  = false;

	/** @var array<string, array{value: string, autoload: string}> */
	public array $rows = array();

	/** @var list<string> */
	public array $queries = array();

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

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
		if ( $this->fail_reads ) {
			$this->last_error = 'simulated options read error';
			return null;
		}
		$option = is_string( $args[1] ?? null ) ? $args[1] : '';

		return isset( $this->rows[ $option ] ) ? array( 'option_value' => $this->rows[ $option ]['value'] ) : null;
	}

	/**
	 * @param array{string, list<mixed>} $prepared
	 * @return list<array{option_name: string, option_value: string}>|null
	 */
	public function get_results( array $prepared, string $output = 'OBJECT' ): ?array {
		unset( $output );
		[$sql, $args]    = $prepared;
		$this->queries[] = $sql;
		if ( $this->fail_reads ) {
			$this->last_error = 'simulated options scan error';
			return null;
		}
		$like   = is_string( $args[1] ?? null ) ? $args[1] : '';
		$limit  = is_int( $args[3] ?? null ) ? $args[3] : 32;
		$prefix = str_replace( array( '\\_', '\\%', '\\\\' ), array( '_', '%', '\\' ), rtrim( $like, '%' ) );
		$found  = array();
		foreach ( $this->rows as $name => $entry ) {
			if ( ! str_starts_with( $name, $prefix ) ) {
				continue;
			}
			$found[] = array(
				'option_name'  => $name,
				'option_value' => $entry['value'],
			);
			if ( count( $found ) >= $limit ) {
				break;
			}
		}

		return $found;
	}

	/** @param array{string, list<mixed>} $prepared */
	public function query( array $prepared ): int|false {
		[$sql, $args]    = $prepared;
		$this->queries[] = $sql;
		if ( $this->fail_writes ) {
			$this->last_error = 'simulated options write error';
			return false;
		}
		if ( str_starts_with( $sql, 'INSERT IGNORE' ) ) {
			if ( $this->fail_next_insert ) {
				$this->fail_next_insert = false;
				$this->last_error       = 'simulated insert error';
				return false;
			}
			if ( null !== $this->before_insert ) {
				$callback            = $this->before_insert;
				$this->before_insert = null;
				$callback();
			}
			$option = is_string( $args[1] ?? null ) ? $args[1] : '';
			if ( isset( $this->rows[ $option ] ) ) {
				return 0;
			}
			$this->rows[ $option ] = array(
				'value'    => is_string( $args[2] ?? null ) ? $args[2] : '',
				'autoload' => str_contains( $sql, "'no'" ) ? 'no' : 'yes',
			);
			return 1;
		}
		if ( str_starts_with( $sql, 'UPDATE' ) ) {
			if ( $this->fail_next_update ) {
				$this->fail_next_update = false;
				$this->last_error       = 'simulated update error';
				return false;
			}
			if ( null !== $this->before_update ) {
				$callback            = $this->before_update;
				$this->before_update = null;
				$callback();
			}
			$option   = is_string( $args[2] ?? null ) ? $args[2] : '';
			$expected = is_string( $args[3] ?? null ) ? $args[3] : '';
			if ( ! isset( $this->rows[ $option ] ) || $this->rows[ $option ]['value'] !== $expected ) {
				return 0;
			}
			$this->rows[ $option ] = array(
				'value'    => is_string( $args[1] ?? null ) ? $args[1] : '',
				'autoload' => str_contains( $sql, "autoload = 'no'" ) ? 'no' : 'yes',
			);
			return 1;
		}
		if ( str_starts_with( $sql, 'DELETE' ) ) {
			if ( null !== $this->before_delete ) {
				$callback            = $this->before_delete;
				$this->before_delete = null;
				$callback();
			}
			$option   = is_string( $args[1] ?? null ) ? $args[1] : '';
			$expected = is_string( $args[2] ?? null ) ? $args[2] : '';
			if ( ! isset( $this->rows[ $option ] ) || $this->rows[ $option ]['value'] !== $expected ) {
				return 0;
			}
			unset( $this->rows[ $option ] );
			return 1;
		}

		return 0;
	}
}
