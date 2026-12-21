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
		$can_translate = function_exists( '__' ) && ( ! function_exists( 'did_action' ) || did_action( 'init' ) > 0 );
		$trimmed       = trim( $identifier );
		if ( '' === $trimmed ) {
			$message = $can_translate ? __( 'Plugin not found.', 'ran-booster' ) : 'Plugin not found.';
		} else {
			$template = $can_translate
				/* translators: %s: Plugin identifier. */
				? __( 'Plugin "%s" not found.', 'ran-booster' )
				: 'Plugin "%s" not found.';
			$message = sprintf( $template, $trimmed );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		return new self( $message );
	}
}
