<?php
/**
 * Value object describing one bounded repository lookup request.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use InvalidArgumentException;

/**
 * Receiver-bound repository lookup input with optional credential, visibility, and timeout bounds.
 */
final readonly class RepositoryLookupRequest {

	public const MAX_TIMEOUT_SECONDS = 30.0;

	public string $locator;

	public ?string $credential_id;

	public bool $public_only;

	public ?float $timeout;

	/**
	 * @throws InvalidArgumentException When the locator, credential ID, or timeout is invalid.
	 */
	public function __construct(
		string $locator,
		?string $credential_id = null,
		bool $public_only = false,
		?float $timeout = null
	) {
		if ( null !== $credential_id ) {
			$credential_id = trim( $credential_id );
			if ( '' === $credential_id ) {
				throw new InvalidArgumentException( 'Credential IDs cannot be empty.' );
			}
		}

		if ( null !== $timeout && ( ! is_finite( $timeout ) || $timeout <= 0.0 || $timeout > self::MAX_TIMEOUT_SECONDS ) ) {
			throw new InvalidArgumentException( 'Repository lookup timeout must be a positive finite number up to 30 seconds.' );
		}

		$this->locator       = RepositoryLocator::require_valid( $locator );
		$this->credential_id = $credential_id;
		$this->public_only   = $public_only;
		$this->timeout       = $timeout;
	}
}
