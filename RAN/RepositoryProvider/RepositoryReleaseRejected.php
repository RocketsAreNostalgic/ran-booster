<?php
/**
 * Domain release rejection exception carrying one or more ordered release failures.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Bounded provider-neutral rejection of one exact release inspection or acquisition.
 *
 * Always carries a non-empty, immutable list of release-group ProviderFailure values
 * in check order (deduplicated by reason, bounded to MAX_FAILURES entries).
 */
final class RepositoryReleaseRejected extends RuntimeException {

	public const int MAX_FAILURES = 16;

	/** @var non-empty-list<ProviderFailure> */
	private readonly array $failures;

	/** Primary failure (first in check order) for single-failure callers and ProviderFailure::carried(). */
	public readonly ProviderFailure $failure;

	/**
	 * @param ProviderFailure|non-empty-list<ProviderFailure> $failures One release failure or a non-empty ordered list of release failures.
	 * @throws InvalidArgumentException When empty, non-list, or containing a non-release failure.
	 */
	public function __construct( ProviderFailure|array $failures, ?Throwable $previous = null ) {
		$list = $failures instanceof ProviderFailure ? array( $failures ) : $failures;
		if ( array() === $list || ! array_is_list( $list ) ) {
			throw new InvalidArgumentException( 'A release rejection requires at least one release failure.' );
		}

		$normalized = array();
		$seen       = array();
		foreach ( $list as $item ) {
			if ( ! $item instanceof ProviderFailure || ! in_array( $item->reason, ProviderFailure::RELEASE_REASONS, true ) ) {
				throw new InvalidArgumentException( 'A release rejection can only carry release-group ProviderFailure values.' );
			}
			if ( isset( $seen[ $item->reason ] ) || self::MAX_FAILURES === count( $normalized ) ) {
				continue;
			}
			$seen[ $item->reason ] = true;
			$normalized[]          = $item;
		}
		if ( array() === $normalized ) {
			throw new InvalidArgumentException( 'A release rejection requires at least one release failure.' );
		}

		$this->failures = $normalized;
		$this->failure  = $normalized[0];
		parent::__construct( 'The repository release was rejected.', 0, $previous );
	}

	/**
	 * Construct a rejection carrying one closed release reason.
	 *
	 * @throws InvalidArgumentException When $reason is not in ProviderFailure::RELEASE_REASONS.
	 */
	public static function for_reason( string $reason, mixed $source_code = null, ?Throwable $previous = null ): self {
		return new self( new ProviderFailure( $reason, source_code: $source_code ), $previous );
	}

	/**
	 * Construct a rejection carrying an ordered list of release failures.
	 *
	 * @param non-empty-list<ProviderFailure> $failures
	 * @throws InvalidArgumentException When empty or containing a non-release failure.
	 */
	public static function from_failures( array $failures, ?Throwable $previous = null ): self {
		return new self( $failures, $previous );
	}

	/**
	 * Every rejection failure in check order.
	 *
	 * @return non-empty-list<ProviderFailure>
	 */
	public function failures(): array {
		return $this->failures;
	}

	/** Primary rejection failure (first in check order). */
	public function primary_failure(): ProviderFailure {
		return $this->failure;
	}

	/** Primary rejection reason string. */
	public function primary_reason(): string {
		return $this->failure->reason;
	}

	/**
	 * All rejection reason strings in check order.
	 *
	 * @return non-empty-list<string>
	 */
	public function reasons(): array {
		return array_map( static fn ( ProviderFailure $failure ): string => $failure->reason, $this->failures );
	}
}
