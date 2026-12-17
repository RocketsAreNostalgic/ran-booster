<?php

declare(strict_types=1);

namespace RAN\Tests\Support;

final class CredentialUsageDatabase implements \RAN\Storage\CredentialUsageConnection {
	public string $last_error            = '';
	public mixed $count                  = '0';
	public mixed $private_count          = '0';
	public mixed $implicit_private_count = '0';
	public string $server_info           = '8.4.6';
	public string $innodb_support        = 'DEFAULT';
	public mixed $update_result          = 0;
	public mixed $post_update_count      = '0';
	public ?string $fail_query_on        = null;

	/** @var list<object> */
	public array $rows = array();

	/** @var list<array{query: string, arguments: array<array-key, mixed>}> */
	public array $prepared = array();

	/** @var list<string> */
	public array $queries = array();

	public function prepare( string $query, mixed ...$arguments ): string {
		$this->prepared[] = array(
			'query'     => $query,
			'arguments' => $arguments,
		);

		return $query;
	}

	public function db_server_info(): string {
		return $this->server_info;
	}

	public function get_var( string $query ): mixed {
		if ( str_contains( $query, 'credential_id IS NULL' ) && ! str_contains( $query, 'credential_id = %s' ) ) {
			return $this->implicit_private_count;
		}
		if ( str_contains( $query, 'AND private = 1' ) ) {
			return $this->private_count;
		}

		return $this->count;
	}

	public function query( string $query ): mixed {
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

	/** @return list<object> */
	public function get_results( string $query ): array {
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
