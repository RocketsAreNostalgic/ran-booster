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
		$can_translate = function_exists( '__' ) && ( ! function_exists( 'did_action' ) || did_action( 'init' ) > 0 );
		$trimmed       = trim( $identifier );
		if ( '' === $trimmed ) {
			$message = $can_translate ? __( 'Theme not found.', 'ran-booster' ) : 'Theme not found.';
		} else {
			$template = $can_translate
				/* translators: %s: Theme identifier. */
				? __( 'Theme "%s" not found.', 'ran-booster' )
				: 'Theme "%s" not found.';
			$message = sprintf( $template, $trimmed );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		return new self( $message );
	}
}
