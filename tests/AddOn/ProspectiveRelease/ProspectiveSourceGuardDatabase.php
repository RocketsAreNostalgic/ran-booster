<?php
/**
 * Minimal stub database backing RepositorySourceGuard in prospective release tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

final class ProspectiveSourceGuardDatabase {
	public string $last_error     = '';
	public int $reads             = 0;
	public string $prepared_query = '';

	/** @var list<object> */
	public array $rows = array();

	/** @param list<list<object>> $rows_by_read */
	public function __construct( public array $rows_by_read = array() ) {
	}

	public function prepare( string $query, mixed ...$arguments ): string {
		unset( $arguments );
		$this->prepared_query = $query;

		return $query;
	}

	/** @return list<object> */
	public function get_results( string $query ): array {
		unset( $query );
		if ( array() !== $this->rows_by_read ) {
			$read = $this->rows_by_read[ $this->reads ] ?? array();
			++$this->reads;

			return $read;
		}

		return $this->rows;
	}
}
