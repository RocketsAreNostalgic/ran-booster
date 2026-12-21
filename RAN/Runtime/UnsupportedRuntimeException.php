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
		$can_translate = function_exists( '__' ) && ( ! function_exists( 'did_action' ) || did_action( 'init' ) > 0 );
		$message       = $can_translate
			? __( 'Booster managed operations are unavailable on WordPress Multisite.', 'ran-booster' )
			: 'Booster managed operations are unavailable on WordPress Multisite.';

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text domain exception; presentation owns escaping.
		return new self( $message );
	}
}
