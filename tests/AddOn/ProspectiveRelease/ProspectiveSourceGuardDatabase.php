<?php
/**
 * Minimal stub database backing RepositorySourceGuard in prospective release tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

final class ProspectiveSourceGuardDatabase {
	public string $last_error = '';

	/** @var list<object> */
	public array $rows = array();

	public function prepare( string $query, mixed ...$arguments ): string {
		unset( $arguments );

		return $query;
	}

	/** @return list<object> */
	public function get_results( string $query ): array {
		unset( $query );

		return $this->rows;
	}
}
