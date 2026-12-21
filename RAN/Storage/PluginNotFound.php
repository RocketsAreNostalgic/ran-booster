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
		if ( ! function_exists( '__' ) || ( function_exists( 'did_action' ) && 0 === did_action( 'init' ) ) ) {
			return new self( 'ran_booster_plugin_not_found' );
		}
		$trimmed = trim( $identifier );
		$message = '' === $trimmed
			? __( 'Plugin not found.', 'ran-booster' )
			/* translators: %s: Plugin identifier. */
			: sprintf( __( 'Plugin "%s" not found.', 'ran-booster' ), $trimmed );

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		return new self( $message );
	}
}
