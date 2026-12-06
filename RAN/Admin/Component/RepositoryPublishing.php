<?php

declare(strict_types=1);

namespace RAN\Admin\Component;

/**
 * Shared publishing usage facts for repository rows.
 */
final class RepositoryPublishing {

	/**
	 * @param array<array-key, mixed> $row Repository row carrying package_summaries.
	 * @return array{branch:int,releases:int}
	 */
	public static function usage( array $row ): array {
		$packages = array_values( array_filter( is_array( $row['package_summaries'] ?? null ) ? $row['package_summaries'] : array(), 'is_array' ) );
		$branch   = count( array_filter( $packages, static fn ( array $package ): bool => 'branch' === ( $package['source'] ?? null ) ) );

		return array(
			'branch'   => $branch,
			'releases' => count( $packages ) - $branch,
		);
	}
}
