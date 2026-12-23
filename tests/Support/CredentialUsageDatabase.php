<?php

declare(strict_types=1);

namespace RAN\Tests\Support;

final class CredentialUsageDatabase extends \wpdb {
	public string $last_error            = '';
	public mixed $count                  = '0';
	public mixed $private_count          = '0';
	public string $server_info           = '8.4.6';
	public string $innodb_support        = 'DEFAULT';
	public int|false|null $update_result = 0;
	public mixed $post_update_count      = '0';
	public ?string $fail_query_on        = null;

	/** @var list<object> */
	public array $rows = array();

	/** @var list<array{query: string, arguments: array<array-key, mixed>}> */
	public array $prepared = array();

	/** @var list<string> */
	public array $queries = array();

	/**
	 * @param string $query
	 * @param mixed  ...$arguments
	 */
	public function prepare( $query, ...$arguments ): string {
		$query            = (string) $query;
		$this->prepared[] = array(
			'query'     => $query,
			'arguments' => $arguments,
		);

		return $query;
	}

	public function db_server_info(): string {
		return $this->server_info;
	}

	/**
	 * @param string|null $query
	 * @param int         $x
	 * @param int         $y
	 */
	public function get_var( $query = null, $x = 0, $y = 0 ): mixed {
		unset( $x, $y );
		if ( str_contains( (string) $query, 'AND private = 1' ) ) {
			return $this->private_count;
		}

		return $this->count;
	}

	/**
	 * @param string $query
	 * @return mixed
	 */
	public function query( $query ) {
		$query           = (string) $query;
		$this->queries[] = $query;
		if ( null !== $this->fail_query_on && str_starts_with( $query, $this->fail_query_on ) ) {
			return false;
		}
		if ( str_starts_with( $query, 'UPDATE ' ) ) {
			if ( is_int( $this->update_result ) && $this->update_result >= 0 ) {
				$this->count = $this->post_update_count;
				if ( '0' === (string) $this->post_update_count ) {
					$this->rows = array();
				}
			}

			return $this->update_result;
		}

		return true;
	}

	/**
	 * @param string|null $query
	 * @param string      $output
	 * @return list<object>
	 */
	public function get_results( $query = null, $output = 'OBJECT' ): array {
		unset( $output );
		if ( 'SHOW ENGINES' === $query ) {
			return array(
				(object) array(
					'Engine'  => 'InnoDB',
					'Support' => $this->innodb_support,
				),
			);
		}
		unset( $query );

		return $this->rows;
	}
}
