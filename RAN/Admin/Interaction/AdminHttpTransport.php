<?php
/**
 * Shared Core WordPress admin HTTP/HTMX request guards, nonce checks, and redirect/trigger transport.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\Interaction;

/**
 * Canonical transport helpers for admin HTTP method checks, HTMX detection, tick-1/tick-2
 * nonce verification, HX-Location vs PRG redirects, and mutation-success trigger headers.
 *
 * @internal Shared admin HTTP/HTMX transport owned by Core.
 */
final readonly class AdminHttpTransport {

	/** Whether the current request carries a case-insensitive trimmed `HX-Request: true` header. */
	public static function is_htmx_request(): bool {
		$header = $_SERVER['HTTP_HX_REQUEST'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact header equality check against 'true'.

		return is_string( $header ) && 'true' === strtolower( trim( $header ) );
	}

	/** Whether the current request uses the HTTP POST method. */
	public static function is_post_request(): bool {
		$method = $_SERVER['REQUEST_METHOD'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact HTTP method comparison against 'POST'.

		return is_string( $method ) && 'POST' === strtoupper( trim( $method ) );
	}

	/**
	 * Verify a WordPress nonce accepting both valid ticks (1 and 2, per #1189).
	 *
	 * @param (callable(string, string): (int|false))|null $verifier Optional nonce verifier callback.
	 */
	public static function verify_nonce( mixed $nonce, string $action, ?callable $verifier = null ): bool {
		if ( ! is_string( $nonce ) || '' === $nonce ) {
			return false;
		}
		$result = null !== $verifier
			? $verifier( $nonce, $action )
			: ( function_exists( 'wp_verify_nonce' ) ? \wp_verify_nonce( $nonce, $action ) : false );

		return 1 === $result || 2 === $result;
	}

	/** Build an `HX-Location` JSON header payload for HTMX requests, or null for native PRG requests. */
	public static function htmx_location_header( string $url, string $target = '#wpbody-content', string $swap = 'outerHTML show:none', ?string $push = null ): ?string {
		if ( ! self::is_htmx_request() ) {
			return null;
		}
		$payload = array(
			'path'   => wp_make_link_relative( $url ),
			'target' => $target,
			'select' => $target,
			'swap'   => $swap,
		);
		if ( null !== $push ) {
			$payload['push'] = $push;
		}
		$location = wp_json_encode( $payload );

		return is_string( $location ) ? $location : null;
	}

	/**
	 * Emit an `HX-Location` redirect on HTMX requests or a WordPress `wp_safe_redirect()` on native PRG requests.
	 *
	 * @param (callable(string, string): void)|null $emit_header Optional header emitter callback.
	 * @param (callable(string): mixed)|null        $redirect    Optional native redirect callback.
	 * @param (callable(): never)|null              $terminate   Optional request terminator callback.
	 */
	public static function redirect(
		string $url,
		string $target = '#wpbody-content',
		string $swap = 'outerHTML show:none',
		?string $push = null,
		?callable $emit_header = null,
		?callable $redirect = null,
		?callable $terminate = null
	): never {
		$location = self::htmx_location_header( $url, $target, $swap, $push );
		if ( is_string( $location ) ) {
			null !== $emit_header ? $emit_header( 'HX-Location', $location ) : header( 'HX-Location: ' . $location );
		} else {
			null !== $redirect ? $redirect( $url ) : wp_safe_redirect( $url );
		}
		if ( null !== $terminate ) {
			$terminate();
		}
		exit;
	}

	/** Encode the `ran-booster:admin-mutation-success` HTMX trigger header value. */
	public static function success_trigger_header( string $message, ?string $operation = null ): ?string {
		$detail = array( 'message' => $message );
		if ( null !== $operation ) {
			$detail['operation'] = $operation;
		}
		$encoded = wp_json_encode( array( 'ran-booster:admin-mutation-success' => $detail ) );

		return is_string( $encoded ) ? $encoded : null;
	}

	/**
	 * Emit `HX-Trigger-After-Swap` carrying the shared `ran-booster:admin-mutation-success` event payload.
	 *
	 * @param (callable(string, string): void)|null $emit_header Optional header emitter callback.
	 */
	public static function emit_success_trigger( string $message, ?string $operation = null, ?callable $emit_header = null ): void {
		$trigger = self::success_trigger_header( $message, $operation );
		if ( null !== $trigger ) {
			null !== $emit_header ? $emit_header( 'HX-Trigger-After-Swap', $trigger ) : header( 'HX-Trigger-After-Swap: ' . $trigger );
		}
	}
}
