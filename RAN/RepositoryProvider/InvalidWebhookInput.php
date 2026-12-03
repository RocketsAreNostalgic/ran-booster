<?php

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use InvalidArgumentException;
use RuntimeException;

/**
 * A closed webhook-input failure whose fixed message is safe for administrators.
 */
final class InvalidWebhookInput extends RuntimeException {

	public const INVALID_TARGET   = 'invalid_target';
	public const INVALID_SECRET   = 'invalid_secret';
	public const DUPLICATE_TARGET = 'duplicate_target';
	public const CAPACITY         = 'capacity';

	private const MESSAGES = array(
		self::INVALID_TARGET   => 'Choose a valid managed owner or repository for this Push-to-Deploy secret.',
		self::INVALID_SECRET   => 'Enter a Push-to-Deploy secret containing 32 to 512 bytes without control characters.',
		self::DUPLICATE_TARGET => 'A Push-to-Deploy secret already exists for this owner or repository. Edit the existing secret instead.',
		self::CAPACITY         => 'This provider already has the most Push-to-Deploy secrets it may store. Use one shared owner secret for several repositories, or remove a secret before adding another.',
	);

	/**
	 * @param int|null $limit The active per-provider limit, when known. Core
	 *                        rebuilds CAPACITY with its own effective limit.
	 */
	public function __construct( public readonly string $reason, public readonly ?int $limit = null ) {
		if ( ! isset( self::MESSAGES[ $reason ] ) ) {
			throw new InvalidArgumentException( 'Webhook input failure reason is invalid.' );
		}

		parent::__construct(
			self::CAPACITY === $reason && null !== $limit && $limit > 0
				? sprintf( 'This provider already has its limit of %d Push-to-Deploy secrets. Use one shared owner secret for several repositories, or remove a secret before adding another.', $limit )
				: self::MESSAGES[ $reason ]
		);
	}
}
