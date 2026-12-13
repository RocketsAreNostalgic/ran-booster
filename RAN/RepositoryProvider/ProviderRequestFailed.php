<?php
/**
 * Request-level provider failure carrier exception.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * A provider request failed for a reason the provider can name.
 *
 * Thrown by repository resolution, browsing, archive preparation, head verification, and
 * release read/inspection/acquisition access failures. `getCode()` stays valid for callers
 * reading legacy HTTP-like codes: the failure's status, else the reason's default code.
 */
final class ProviderRequestFailed extends RuntimeException {

	public function __construct( public readonly ProviderFailure $failure, ?Throwable $previous = null ) {
		if ( ! in_array( $failure->reason, ProviderFailure::REQUEST_REASONS, true ) ) {
			throw new InvalidArgumentException( 'A request failure cannot carry a release reason.' );
		}
		parent::__construct( 'The repository provider request failed.', $failure->legacy_code(), $previous );
	}
}
