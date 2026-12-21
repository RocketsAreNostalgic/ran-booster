<?php
/**
 * WordPress nonce field rendering and scoped HTMX error-response helper.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\Component;

use RAN\Admin\Interaction\AdminHttpTransport;

/**
 * Prints WordPress's nonce field without its duplicate-prone element id.
 *
 * wp_nonce_field() gives its hidden input an id equal to the field name, so a
 * screen with several forms repeats id="_wpnonce", which is invalid HTML. The
 * field name, value, action and the referer field are unchanged, so
 * check_admin_referer() and form serialisation read the same request keys.
 */
final class NonceField {

	/** Error regions whose swaps are announced via window.ranBoosterAnnounce instead of role="alert". */
	private const JS_ANNOUNCED_ERROR_REGIONS = array(
		'ran-booster-swap-access-profile-error',
		'ran-booster-webhook-profile-error',
		'ran-booster-manual-webhook-profile-error',
	);

	/** Modal dialog error regions that never receive a viewport Snackbar pointer (R4). */
	private const MODAL_ERROR_REGIONS = array(
		'ran-booster-access-profile-error',
		'ran-booster-delete-access-profile-error',
		'ran-booster-swap-access-profile-error',
		'ran-booster-webhook-profile-error',
	);

	/** @var (\Closure(string, ?string): never)|null */
	private static ?\Closure $htmx_expired_responder = null;

	/**
	 * Prints the nonce field and optional referer field for an action, without an id.
	 *
	 * @param string $action  Nonce action.
	 * @param string $name    Nonce field name.
	 * @param bool   $referer Whether to also output the hidden referer field.
	 */
	public static function print( string $action, string $name = '_wpnonce', bool $referer = true ): void {
		$field = wp_nonce_field( $action, $name, $referer, false );

		echo str_replace( ' id="' . esc_attr( $name ) . '"', '', $field ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup produced and escaped by wp_nonce_field().
	}

	/**
	 * Verify an enhanced (HTMX) request's admin nonce before WordPress's
	 * check_admin_referer() would terminate with wp_nonce_ays().
	 *
	 * Non-HTMX requests return immediately so core's check_admin_referer()
	 * preserves native no-JS behaviour.
	 *
	 * @param string                                       $action          Expected nonce action.
	 * @param string                                       $query_arg       Request key carrying the nonce.
	 * @param string|null                                  $error_region_id Explicit error-region element id to retarget on expiry.
	 * @param (callable(string): never)|null               $on_expired      Optional custom HTMX expired-session responder.
	 * @param string|null                                  $nonce_value     Optional pre-extracted nonce value.
	 * @param (callable(string, string): (int|false))|null $verify_nonce    Optional nonce verifier callback.
	 */
	public static function assert_htmx_nonce(
		string $action,
		string $query_arg = '_wpnonce',
		?string $error_region_id = null,
		?callable $on_expired = null,
		?string $nonce_value = null,
		?callable $verify_nonce = null
	): void {
		if ( ! AdminHttpTransport::is_htmx_request() ) {
			return;
		}
		if ( null === $nonce_value ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Booster-side nonce check ahead of check_admin_referer().
			$raw   = $_POST[ $query_arg ] ?? $_REQUEST[ $query_arg ] ?? null;
			$nonce = is_string( $raw )
				? ( function_exists( 'wp_unslash' ) ? (string) \wp_unslash( $raw ) : stripslashes( $raw ) )
				: '';
		} else {
			$nonce = $nonce_value;
		}
		if ( AdminHttpTransport::verify_nonce( $nonce, $action, $verify_nonce ) ) {
			return;
		}

		$message = function_exists( '__' )
			? __( 'Your session expired. Reload the page and try again.', 'ran-booster' )
			: 'Your session expired. Reload the page and try again.';
		if ( null !== $on_expired ) {
			$on_expired( $message );
		}
		if ( null !== self::$htmx_expired_responder ) {
			( self::$htmx_expired_responder )( $message, $error_region_id );
		}

		self::respond_htmx_expired( $message, $error_region_id );
	}

	/**
	 * Run a callback with a scoped HTMX expired-nonce responder, restoring the previous responder afterwards.
	 *
	 * @template T
	 * @param callable(string, ?string): never $responder
	 * @param callable(): T                    $callback
	 * @return T
	 */
	public static function with_htmx_expired_responder( callable $responder, callable $callback ): mixed {
		$previous                     = self::$htmx_expired_responder;
		self::$htmx_expired_responder = \Closure::fromCallable( $responder );
		try {
			return $callback();
		} finally {
			self::$htmx_expired_responder = $previous;
		}
	}

	/**
	 * Emit a scoped HTMX refusal response that ran-booster-enhanced-mutations.js
	 * displays via its server-message branch instead of the generic fallback.
	 *
	 * @param (callable(int): void)|null            $emit_status
	 * @param (callable(string, string): void)|null $emit_header
	 * @param (callable(): never)|null              $terminate
	 */
	public static function respond_htmx_expired(
		string $message,
		?string $error_region_id = null,
		?callable $emit_status = null,
		?callable $emit_header = null,
		?callable $terminate = null
	): never {
		if ( null === $emit_status && null === $emit_header && null === $terminate && null !== self::$htmx_expired_responder ) {
			( self::$htmx_expired_responder )( $message, $error_region_id );
		}

		self::respond_htmx_error(
			422,
			$message,
			$error_region_id,
			$emit_status,
			$emit_header,
			$terminate
		);
	}

	/**
	 * Emit a scoped HTMX error response with retarget headers and shared notice markup.
	 *
	 * @param (callable(int): void)|null            $emit_status
	 * @param (callable(string, string): void)|null $emit_header
	 * @param (callable(): never)|null              $terminate
	 */
	public static function respond_htmx_error(
		int $status,
		string $message,
		?string $error_region_id = null,
		?callable $emit_status = null,
		?callable $emit_header = null,
		?callable $terminate = null,
		?string $error_field = null,
		?string $feedback_key = null,
		?string $message_html = null
	): never {
		$status_fn = $emit_status ?? static fn ( int $code ) => status_header( $code );
		$header_fn = $emit_header ?? static fn ( string $name, string $value ) => header( $name . ': ' . $value );
		$end_fn    = $terminate ?? static function (): never {
			exit;
		};

		$status_fn( $status );
		if ( is_string( $error_region_id ) && 1 === preg_match( '/\A[A-Za-z][A-Za-z0-9_-]*\z/D', $error_region_id ) ) {
			$header_fn( 'HX-Retarget', '#' . $error_region_id );
			$header_fn( 'HX-Reselect', 'unset' );
			$header_fn( 'HX-Reswap', 'outerHTML' );
			echo self::scoped_error_notice_markup( $error_region_id, $message, $error_field, $feedback_key, $message_html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- scoped_error_notice_markup() escapes every value.
			$end_fn();
		}

		$header_fn( 'HX-Reswap', 'none' );
		$end_fn();
	}

	/** Build the escaped inline notice fragment for a retargeted HTMX error region. */
	public static function scoped_error_notice_markup(
		string $error_region_id,
		string $message,
		?string $error_field = null,
		?string $feedback_key = null,
		?string $message_html = null
	): string {
		$valid_field = is_string( $error_field ) && 1 === preg_match( '/\A[a-zA-Z0-9_.-]{1,128}\z/D', $error_field );
		$attributes  = array(
			'data-ran-booster-admin-mutation-error' => true,
		);
		if ( $valid_field ) {
			$attributes['data-ran-booster-error-field'] = $error_field;
		}
		if ( ! $valid_field
			&& is_string( $feedback_key )
			&& ! in_array( $error_region_id, self::MODAL_ERROR_REGIONS, true )
			&& 1 === preg_match( '/\A[a-z0-9_]{1,64}\z/', $feedback_key ) ) {
			$attributes['data-feedback-key'] = $feedback_key;
		}
		if ( ! $valid_field && ! in_array( $error_region_id, self::JS_ANNOUNCED_ERROR_REGIONS, true ) ) {
			$attributes['role'] = 'alert';
		}
		$attributes['tabindex'] = '-1';
		$content_html           = null !== $message_html
			? wp_kses( $message_html, array( 'a' => array( 'href' => true ) ) )
			: esc_html( $message );

		return AdminNotice::markup(
			'error',
			'<p data-ran-booster-ui-notice-primary>' . $content_html . '</p>',
			array(
				'id'         => $error_region_id,
				'global'     => true,
				'attributes' => $attributes,
			)
		);
	}
}
