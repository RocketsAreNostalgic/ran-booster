<?php
/**
 * WordPress nonce field rendering and scoped HTMX error-response helper.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\Component;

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

	/** @var (\Closure(string, ?string): never)|null */
	private static ?\Closure $htmx_expired_responder = null;

	/**
	 * Prints the nonce field and referer field for an action, without an id.
	 *
	 * @param string $action Nonce action.
	 */
	public static function print( string $action ): void {
		ob_start();
		wp_nonce_field( $action );
		$field = (string) ob_get_clean();

		echo str_replace( ' id="_wpnonce"', '', $field ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup produced and escaped by wp_nonce_field().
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
		$header = $_SERVER['HTTP_HX_REQUEST'] ?? null;
		if ( ! is_string( $header ) || 'true' !== strtolower( trim( $header ) ) ) {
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
		$verified = '' !== $nonce && (
			null !== $verify_nonce
				? false !== $verify_nonce( $nonce, $action )
				: ( function_exists( 'wp_verify_nonce' ) && false !== \wp_verify_nonce( $nonce, $action ) )
		);
		if ( $verified ) {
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
		?string $error_field = null
	): never {
		$status_fn = $emit_status ?? static function ( int $code ): void {
			status_header( $code );
		};
		$header_fn = $emit_header ?? static function ( string $name, string $value ): void {
			header( $name . ': ' . $value );
		};
		$end_fn    = $terminate ?? static function (): never {
			exit;
		};

		$status_fn( $status );
		if ( is_string( $error_region_id ) && 1 === preg_match( '/\A[A-Za-z][A-Za-z0-9_-]*\z/D', $error_region_id ) ) {
			$header_fn( 'HX-Retarget', '#' . $error_region_id );
			$header_fn( 'HX-Reselect', 'unset' );
			$header_fn( 'HX-Reswap', 'outerHTML' );
			echo self::scoped_error_notice_markup( $error_region_id, $message, $error_field ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- scoped_error_notice_markup() escapes every value.
			$end_fn();
		}

		$header_fn( 'HX-Reswap', 'none' );
		$end_fn();
	}

	/** Build the escaped inline notice fragment for a retargeted HTMX error region. */
	public static function scoped_error_notice_markup( string $error_region_id, string $message, ?string $error_field = null ): string {
		$field_attr = is_string( $error_field ) && 1 === preg_match( '/\A[a-zA-Z0-9_.-]{1,128}\z/D', $error_field )
			? ' data-ran-booster-error-field="' . esc_attr( $error_field ) . '"'
			: '';
		$role_attr  = '' !== $field_attr || in_array( $error_region_id, self::JS_ANNOUNCED_ERROR_REGIONS, true ) ? '' : ' role="alert"';

		return '<div id="' . esc_attr( $error_region_id ) . '" class="notice notice-error inline ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-admin-mutation-error' . $field_attr . ' data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" data-ran-booster-ui-notice-scope="global"' . $role_attr . ' tabindex="-1"><div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p data-ran-booster-ui-notice-primary>' . esc_html( $message ) . '</p></div>' . NoticeIcon::markup( 'error' ) . '</div>';
	}

	public static function expired_notice_markup( string $error_region_id, string $message ): string {
		return self::scoped_error_notice_markup( $error_region_id, $message );
	}
}
