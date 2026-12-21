<?php
/**
 * Exception raised when a managed or installed plugin cannot be resolved.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Storage;

use RuntimeException;

/** Raised when a requested plugin cannot be located in WordPress or managed storage. */
final class PluginNotFound extends RuntimeException {

	public static function for_identifier( string $identifier = '' ): self {
		$trimmed = trim( $identifier );

		return new self( '' === $trimmed ? 'Plugin not found.' : sprintf( 'Plugin "%s" not found.', $trimmed ) );
	}
}
