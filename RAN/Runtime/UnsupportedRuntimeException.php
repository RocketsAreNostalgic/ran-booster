<?php
/**
 * Domain exception for managed operations attempted on an unsupported WordPress runtime.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Runtime;

/** Raised when a managed operation is attempted on an unsupported runtime (such as WordPress Multisite). */
final class UnsupportedRuntimeException extends \RuntimeException {

	public const ERROR_CODE = 'runtime_unsupported';

	public static function multisite(): self {
		$message = function_exists( '__' ) && ( ! function_exists( 'did_action' ) || did_action( 'init' ) > 0 )
			? __( 'Booster managed operations are unavailable on WordPress Multisite.', 'ran-booster' )
			: self::ERROR_CODE;

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		return new self( $message );
	}
}
