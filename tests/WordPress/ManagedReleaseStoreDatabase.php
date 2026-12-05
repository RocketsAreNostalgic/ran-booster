<?php

declare(strict_types=1);

namespace RAN\Tests\WordPress;

final class ManagedReleaseStoreDatabase implements \RAN\Storage\ManagedReleaseWriteConnection {

	public string $last_error = '';

	public bool $source_guard_unavailable = false;

	/** @var list<string> */
	public array $queries = array();

	/** @var list<string> */
	public array $prepared_queries = array();

	/** @var list<array<array-key, mixed>> */
	public array $prepared_arguments = array();

	public int $reads = 0;

	public bool $replace_after_update = false;

	/** @var list<array<string, mixed>> Other packages managed from the same repository. */
	public array $repository_others = array();

	/** @var list<array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}> */
	public array $updates = array();

	/** @param array<string, mixed> $row */
	public function __construct( array $row ) {
		$this->row = array_merge(
			array(
				'adoption_token'         => 'gh:fixture-repository:11111111-1111-4111-8111-111111111111',
				'provider'               => 'gh',
				'provider_repository_id' => 'fixture-repository',
			),
			$row
		);
	}

	/** @var array<string, mixed> */
	public array $row;

	public function prepare( string $query, mixed ...$arguments ): string {
		$this->prepared_queries[]   = $query;
		$this->prepared_arguments[] = $arguments;

		return $query;
	}

	public function query( string $query ): int {
		$this->queries[] = $query;

		return 1;
	}

	/** @return list<object> */
	public function get_results( string $query ): array {
		++$this->reads;
		if ( $this->source_guard_unavailable && str_contains( $query, 'provider_repository_id' ) ) {
			return array( (object) array( 'type' => 1 ) );
		}

		$rows = array( (object) array_merge( $this->row, array( 'type' => $this->row['package_type'] ?? null ) ) );
		if ( str_contains( $query, 'provider_repository_id' ) ) {
			foreach ( $this->repository_others as $other ) {
				$rows[] = (object) array_merge( $this->row, $other );
			}
		}

		return $rows;
	}

	/**
	 * @param array<string, mixed> $data
	 * @param array<string, mixed> $where
	 */
	public function update( string $table, array $data, array $where ): int {
		$this->updates[] = array( $table, $data, $where );
		foreach ( $where as $key => $value ) {
			if ( ! array_key_exists( $key, $this->row ) || (string) $this->row[ $key ] !== (string) $value ) {
				return 0;
			}
		}
		$this->row = array_merge( $this->row, $data );
		if ( $this->replace_after_update ) {
			$this->row['adoption_token'] = 'gh:fixture-repository:22222222-2222-4222-8222-222222222222';
		}

		return 1;
	}
}
