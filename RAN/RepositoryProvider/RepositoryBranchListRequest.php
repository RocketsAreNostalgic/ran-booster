<?php
/**
 * Bounded repository branch-listing request enforcing remote-call, deadline, and response-size budgets.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use InvalidArgumentException;
use RuntimeException;

/** Bounded branch-listing request bound to a stable provider repository identity and transport budget. */
final class RepositoryBranchListRequest {

	public const MAX_REMOTE_CALLS   = 5;
	public const DEADLINE_SECONDS   = 8.0;
	public const PER_RESPONSE_BYTES = 262144;
	public const AGGREGATE_BYTES    = 1048576;
	public const MAX_RESULTS        = 200;
	private const REQUEST_TIMEOUT   = 3.0;

	private int $started_at;
	private int $remote_calls   = 0;
	private int $response_bytes = 0;

	public function __construct(
		public readonly RepositoryReference $repository
	) {
		if ( null === $repository->provider_repository_id || '' === trim( $repository->provider_repository_id ) ) {
			throw new InvalidArgumentException( 'Repository branch listing requires a stable provider repository identity.' );
		}

		$this->started_at = hrtime( true );
	}

	/**
	 * Claim one outbound request and receive its bounded timeout.
	 */
	public function claim_remote_call(): float {
		$remaining = $this->remaining_seconds();
		if ( self::MAX_REMOTE_CALLS <= $this->remote_calls || $remaining <= 0.0 ) {
			throw new RuntimeException( 'Repository branch listing reached its request limit.', 503 );
		}

		++$this->remote_calls;

		return min( self::REQUEST_TIMEOUT, $remaining );
	}

	/** Return the +1 byte transport limit for truncation detection with WordPress HTTP directly. */
	public function get_response_size_limit(): int {
		return self::PER_RESPONSE_BYTES + 1;
	}

	/** Return the exact per-response byte ceiling for callers such as BoundedHttpClient that add +1 internally. */
	public function get_maximum_response_bytes(): int {
		return self::PER_RESPONSE_BYTES;
	}

	public function accept_response_body( string $body ): void {
		$bytes = strlen( $body );
		if ( self::PER_RESPONSE_BYTES < $bytes || self::AGGREGATE_BYTES < $this->response_bytes + $bytes ) {
			throw new RuntimeException( 'Repository provider response exceeded the safe size limit.', 413 );
		}

		$this->response_bytes += $bytes;
	}

	public function has_capacity(): bool {
		return $this->remote_calls < self::MAX_REMOTE_CALLS && $this->remaining_seconds() > 0.0;
	}

	private function remaining_seconds(): float {
		$elapsed = ( hrtime( true ) - $this->started_at ) / 1_000_000_000;

		return max( 0.0, self::DEADLINE_SECONDS - $elapsed );
	}
}
