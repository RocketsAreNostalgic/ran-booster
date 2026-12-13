<?php
/**
 * Multi-read stub database returning sequenced RepositorySourceGuard query rows.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

final class SequencedSourceGuardDatabase {
	/** @param list<list<object>> $rows_by_read */
	public function __construct( public array $rows_by_read ) {
	}

	public int $reads             = 0;
	public string $prepared_query = '';

	public function prepare( string $query, mixed ...$arguments ): string {
		unset( $arguments );
		$this->prepared_query = $query;

		return $query;
	}

	/** @return list<object> */
	public function get_results( string $query ): array {
		unset( $query );
		$read = $this->rows_by_read[ $this->reads ] ?? array();
		++$this->reads;

		return $read;
	}
}
