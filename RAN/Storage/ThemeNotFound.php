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
		if ( ! function_exists( '__' ) || ( function_exists( 'did_action' ) && 0 === did_action( 'init' ) ) ) {
			return new self( 'ran_booster_theme_not_found' );
		}
		$trimmed = trim( $identifier );
		$message = '' === $trimmed
			? __( 'Theme not found.', 'ran-booster' )
			/* translators: %s: Theme identifier. */
			: sprintf( __( 'Theme "%s" not found.', 'ran-booster' ), $trimmed );

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		return new self( $message );
	}
}
