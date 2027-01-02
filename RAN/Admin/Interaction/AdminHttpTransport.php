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
	 * Emit an `HX-Redirect`, a prepared `HX-Location` redirect, or fall back to WordPress `wp_safe_redirect()`.
	 *
	 * @param (callable(string, string): void)|null $emit_header Optional header emitter callback.
	 * @param (callable(string): mixed)|null        $redirect    Optional native redirect callback.
	 */
	public static function redirect(
		string $url,
		?string $htmx_location = null,
		?callable $emit_header = null,
		?callable $redirect = null,
		bool $htmx_full_redirect = false
	): never {
		if ( $htmx_full_redirect && self::is_htmx_request() ) {
			null !== $emit_header ? $emit_header( 'HX-Redirect', $url ) : header( 'HX-Redirect: ' . $url );
		} elseif ( null !== $htmx_location && '' !== $htmx_location ) {
			null !== $emit_header ? $emit_header( 'HX-Location', $htmx_location ) : header( 'HX-Location: ' . $htmx_location );
		} else {
			null !== $redirect ? $redirect( $url ) : wp_safe_redirect( $url );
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

	/** Emit `HX-Trigger-After-Swap` carrying the shared `ran-booster:admin-mutation-success` event payload. */
	public static function emit_success_trigger( string $message, ?string $operation = null ): void {
		$trigger = self::success_trigger_header( $message, $operation );
		if ( null !== $trigger ) {
			header( 'HX-Trigger-After-Swap: ' . $trigger );
		}
	}

	/**
	 * Send an HTMX HTML partial response, or fail closed with `HX-Reswap: none` when `$html` is empty.
	 *
	 * @param array<string, string> $headers Optional response headers (such as `HX-Retarget`, `HX-Reswap`, `HX-Reselect`).
	 */
	public static function send_htmx_fragment( int $status, string $html, #[\SensitiveParameter] array $headers = array() ): never {
		status_header( $status );
		foreach ( $headers as $name => $value ) {
			header( $name . ': ' . $value );
		}
		if ( '' === $html ) {
			header( 'HX-Reswap: none' );
		} else {
			$charset = get_option( 'blog_charset', 'UTF-8' );
			header( 'Content-Type: text/html; charset=' . ( is_string( $charset ) && '' !== $charset ? $charset : 'UTF-8' ) );
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered by Core admin display presenters with escaped output.
			echo $html;
		}
		exit;
	}

	/**
	 * Send an HTMX HTML fragment from a `wp_ajax_*` handler while preserving the HTTP status code through `wp_die()`.
	 *
	 * @param array<string, string> $headers Optional response headers (such as `HX-Retarget` / `HX-Reswap`).
	 */
	public static function send_htmx_ajax_html( int $status, string $html, array $headers = array() ): never {
		// WordPress Core has no built-in description for HTMX's 286 Stop Polling code and would skip sending the status header without one.
		status_header( $status, 286 === $status ? 'Stop Polling' : '' );
		if ( ! headers_sent() ) {
			foreach ( $headers as $name => $value ) {
				header( $name . ': ' . $value );
			}
			$charset = get_option( 'blog_charset', 'UTF-8' );
			header( 'Content-Type: text/html; charset=' . ( is_string( $charset ) && '' !== $charset ? $charset : 'UTF-8' ) );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered by Core admin controllers/presenters with escaped output.
		echo $html;
		// @phpstan-ignore argument.type (WordPress Core _ajax_wp_die_handler accepts null response to preserve status_header(), matching wp_send_json().)
		wp_die( '', '', array( 'response' => null ) );
	}
}
