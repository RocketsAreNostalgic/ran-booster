<?php
/**
 * Exception raised when a managed or installed theme cannot be resolved.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Storage;

use RuntimeException;

/** Raised when a requested theme cannot be located in WordPress or managed storage. */
final class ThemeNotFound extends RuntimeException {

	public static function for_identifier( string $identifier = '' ): self {
		$trimmed = trim( $identifier );

		return new self( '' === $trimmed ? 'Theme not found.' : sprintf( 'Theme "%s" not found.', $trimmed ) );
	}
}
