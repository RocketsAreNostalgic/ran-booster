<?php

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use RuntimeException;

final readonly class RepositoryBranchListResult {
	public const LIMIT         = 'limit';
	public const RATE_LIMIT    = 'rate_limit';
	public const AUTHORIZATION = 'authorization';
	public const PROVIDER      = 'provider';

	/**
	 * @param list<string> $branches
	 */
	public function __construct(
		public array $branches,
		public ?string $default_branch = null,
		public ?string $partial_reason = null
	) {
		if ( ! array_is_list( $branches ) || RepositoryBranchListRequest::MAX_RESULTS < count( $branches ) ) {
			throw new RuntimeException( 'Repository branch list results must be a bounded list.', 502 );
		}

		$seen = array();
		foreach ( $branches as $branch ) {
			if ( ! is_string( $branch ) || ! GitReferenceSyntax::is_valid_named_reference( $branch ) ) {
				throw new RuntimeException( 'Repository branch list results must contain valid branch names.', 502 );
			}

			$key = ':' . $branch;
			if ( isset( $seen[ $key ] ) ) {
				throw new RuntimeException( 'Repository branch list results must not contain duplicate branch names.', 502 );
			}

			$seen[ $key ] = true;
		}

		if ( null !== $default_branch && ! GitReferenceSyntax::is_valid_named_reference( $default_branch ) ) {
			throw new RuntimeException( 'Repository branch list default branch is invalid.', 502 );
		}

		if ( null !== $partial_reason && ! in_array( $partial_reason, array( self::LIMIT, self::RATE_LIMIT, self::AUTHORIZATION, self::PROVIDER ), true ) ) {
			throw new RuntimeException( 'Unknown repository branch list result reason.', 502 );
		}
	}

	public function is_partial(): bool {
		return null !== $this->partial_reason;
	}

	public function is_default( string $branch ): bool {
		return null !== $this->default_branch && hash_equals( $this->default_branch, $branch );
	}
}
