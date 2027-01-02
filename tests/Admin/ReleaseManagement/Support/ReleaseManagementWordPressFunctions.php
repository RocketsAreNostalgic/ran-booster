<?php

declare(strict_types=1);

namespace RAN\Admin\ReleaseManagement;

use RuntimeException;


if ( ! defined( 'WPINC' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress core constant required by included views.
	define( 'WPINC', 'test' );
}

function __( string $text, string $domain = 'default' ): string {
	unset( $domain );

	return $GLOBALS['ran_booster_release_management_test_translations'][ $text ] ?? $text;
}

if ( ! function_exists( __NAMESPACE__ . '\\_x' ) ) {
	function _x( string $text, string $context, string $domain = 'default' ): string {
		unset( $context, $domain );

		return $text;
	}
}

function wp_date( string $format, ?int $timestamp = null ): string {
	return gmdate( $format, $timestamp ?? time() );
}

function get_option( string $option, mixed $fallback = false ): mixed {
	return match ( $option ) {
		'date_format' => 'Y-m-d',
		'time_format' => 'H:i',
		default => $fallback,
	};
}

function _n( string $single, string $plural, int $number, string $domain = 'default' ): string {
	unset( $domain );

	return 1 === $number ? $single : $plural;
}

if ( ! function_exists( __NAMESPACE__ . '\\_nx' ) ) {
	function _nx( string $single, string $plural, int $number, string $context, string $domain = 'default' ): string {
		unset( $context, $domain );

		return 1 === $number ? $single : $plural;
	}
}

function esc_html( mixed $value ): string {
	return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

function esc_attr( mixed $value ): string {
	return esc_html( $value );
}

function esc_url( mixed $value ): string {
	return esc_attr( $value );
}

function esc_textarea( mixed $value ): string {
	return esc_html( $value );
}

/** @param array<string, array<string, bool>> $allowed_html */
function wp_kses( string $content, array $allowed_html ): string {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Focused WordPress test shim.
	return strip_tags( $content, array_keys( $allowed_html ) );
}

function esc_html__( string $text, string $domain = 'default' ): string {
	unset( $domain );

	return esc_html( $text );
}

function esc_html_e( string $text, string $domain = 'default' ): void {
	unset( $domain );
	echo esc_html( $text );
}

function esc_attr_e( string $text, string $domain = 'default' ): void {
	unset( $domain );
	echo esc_attr( $text );
}

function disabled( mixed $disabled, mixed $current = true, bool $display = true ): string {
	$result = (string) $disabled === (string) $current ? ' disabled="disabled"' : '';
	if ( $display ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed test attribute fragment.
		echo $result;
	}

	return $result;
}

function checked( mixed $checked, mixed $current = true, bool $display = true ): string {
	$result = (string) $checked === (string) $current ? ' checked="checked"' : '';
	if ( $display ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed test attribute fragment.
		echo $result;
	}

	return $result;
}

function selected( mixed $selected, mixed $current = true, bool $display = true ): string {
	$result = (string) $selected === (string) $current ? ' selected="selected"' : '';
	if ( $display ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed test attribute fragment.
		echo $result;
	}

	return $result;
}

function wp_nonce_field( string|int $action = -1, string $name = '_wpnonce', bool $referer = true, bool $display = true ): string {
	unset( $referer );
	$field = '<input type="hidden" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( wp_create_nonce( (string) $action ) ) . '">';
	if ( $display ) {
		echo $field; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every dynamic value is escaped above.
	}

	return $field;
}

function wp_create_nonce( string $action ): string {
	return 'nonce-for-' . $action;
}

/** Returns the configured WordPress tick (1 current, 2 previous) for a valid nonce. */
function wp_verify_nonce( string $nonce, string $action ): int|false {
	return hash_equals( wp_create_nonce( $action ), $nonce ) ? ( $GLOBALS['ran_booster_release_management_test_nonce_age'] ?? 1 ) : false;
}

function sanitize_key( mixed $value ): string {
	return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}

function sanitize_text_field( mixed $value ): string {
	return trim( (string) preg_replace( '/<[^>]*>/', '', (string) $value ) );
}

function wp_unslash( mixed $value ): mixed {
	if ( is_array( $value ) ) {
		return array_map( __NAMESPACE__ . '\\wp_unslash', $value );
	}

	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function current_user_can( string $capability ): bool {
	$denied = $GLOBALS['ran_booster_release_management_test_denied_capabilities'] ?? array();

	return ! is_array( $denied ) || ! in_array( $capability, $denied, true );
}

function admin_url( string $path = '' ): string {
	return 'https://example.test/wp-admin/' . ltrim( $path, '/' );
}

function network_admin_url( string $path = '' ): string {
	return 'https://example.test/wp-admin/network/' . ltrim( $path, '/' );
}

function is_multisite(): bool {
	return true === ( $GLOBALS['ran_booster_release_management_test_multisite'] ?? false );
}

function self_admin_url( string $path = '' ): string {
	return admin_url( $path );
}

function wp_nonce_url( string $actionurl, int|string $action = -1, string $name = '_wpnonce' ): string {
	return add_query_arg( $name, wp_create_nonce( (string) $action ), $actionurl );
}

/**
 * @param array<string, mixed>|string $key
 */
function add_query_arg( array|string $key, mixed $value = null, ?string $url = null ): string {
	if ( is_array( $key ) ) {
		$args = $key;
		$url  = is_string( $value ) ? $value : ( $url ?? '' );
	} else {
		$args = array( $key => $value );
		$url  = $url ?? '';
	}

	// WordPress's add_query_arg() requires callers to encode new values before adding them.
	return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . rawurldecode( http_build_query( $args, '', '&', PHP_QUERY_RFC3986 ) );
}

/**
 * @return ($component is -1 ? array{scheme?: string, host?: string, port?: int, user?: string, pass?: string, path?: string, query?: string, fragment?: string}|false : int|string|false|null)
 */
function wp_parse_url( string $url, int $component = -1 ): array|int|string|null|false {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- WordPress parser fixture.
	return parse_url( $url, $component );
}

/** @param array<int|string, mixed> $output */
function wp_parse_str( string $input, array &$output ): void {
	parse_str( $input, $output );
}

function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['ran_booster_release_management_test_actions'][ $hook ][] = array(
		'callback'      => $callback,
		'priority'      => $priority,
		'accepted_args' => $accepted_args,
	);

	return true;
}

function do_action( string $hook, mixed ...$args ): void {
	$callbacks = $GLOBALS['ran_booster_release_management_test_actions'][ $hook ] ?? array();
	if ( ! is_array( $callbacks ) ) {
		return;
	}

	usort(
		$callbacks,
		static fn ( array $left, array $right ): int => (int) ( $left['priority'] ?? 10 ) <=> (int) ( $right['priority'] ?? 10 )
	);
	foreach ( $callbacks as $registered ) {
		if ( ! is_array( $registered ) || ! is_callable( $registered['callback'] ?? null ) ) {
			continue;
		}
		$accepted_args = max( 0, (int) ( $registered['accepted_args'] ?? 1 ) );
		call_user_func_array( $registered['callback'], array_slice( $args, 0, $accepted_args ) );
	}
}

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['ran_booster_release_management_test_filters'][ $hook ][] = array(
		'callback'      => $callback,
		'priority'      => $priority,
		'accepted_args' => $accepted_args,
	);

	return true;
}

function plugins_url( string $path, string $plugin ): string {
	unset( $plugin );

	return 'https://example.test/wp-content/plugins/ran-booster/' . ltrim( $path, '/' );
}

/** @param list<string> $dependencies */
// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress wp_enqueue_script stub preserves native argument slots; compact() reads the parameters to record the exact call arguments.
function wp_enqueue_script( string $handle, string $source = '', array $dependencies = array(), string|bool|null $version = false, bool $footer = false ): void {
	$GLOBALS['ran_booster_release_management_test_scripts'][ $handle ] = compact( 'source', 'dependencies', 'version', 'footer' );
}

// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress wp_set_script_translations stub preserves native argument slots; compact() reads the parameters to record the exact call arguments.
function wp_set_script_translations( string $handle, string $domain, string $path = '' ): bool {
	$GLOBALS['ran_booster_release_management_test_script_translations'][] = compact( 'handle', 'domain', 'path' );

	return true;
}

/** @param list<string> $dependencies */
// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress wp_enqueue_style stub preserves native argument slots; compact() reads the parameters to record the exact call arguments.
function wp_enqueue_style( string $handle, string $source = '', array $dependencies = array(), string|bool|null $version = false ): void {
	$GLOBALS['ran_booster_release_management_test_styles'][ $handle ] = compact( 'source', 'dependencies', 'version' );
}

/** @param array<string, mixed> $data */
function wp_localize_script( string $handle, string $name, array $data ): bool {
	$GLOBALS['ran_booster_release_management_test_localized'][ $handle ][ $name ] = $data;

	return true;
}

function plugin_basename( string $path ): string {
	return basename( dirname( $path ) ) . '/' . basename( $path );
}

function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- WordPress encoder fixture.
	return json_encode( $value, $flags, max( 1, $depth ) );
}

function get_current_user_id(): int {
	$user_id = $GLOBALS['ran_booster_release_management_test_user_id'] ?? 1;

	return is_int( $user_id ) ? $user_id : 1;
}

function wp_hash( string $data, string $scheme = 'auth' ): string {
	return hash_hmac( 'sha256', $data, 'ran-booster-release-management-test-' . $scheme );
}

function wp_make_link_relative( string $link ): string {
	$parts = wp_parse_url( $link );
	if ( ! is_array( $parts ) ) {
		return $link;
	}

	return ( $parts['path'] ?? '' )
		. ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' )
		. ( isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '' );
}

function wp_safe_redirect( string $url ): bool {
	$GLOBALS['ran_booster_release_management_test_redirect'] = $url;
	throw new RuntimeException( 'native-redirect' );
}

function header( string $header, bool $replace = true, int $response_code = 0 ): void {
	unset( $replace, $response_code );
	$GLOBALS['ran_booster_release_management_test_header'] = $header;
	throw new RuntimeException( 'hx-redirect' );
}

function wp_send_json( mixed $response, ?int $status_code = null, int $flags = 0 ): never {
	$GLOBALS['ran_booster_release_management_test_json'] = array(
		'response'    => $response,
		'status_code' => $status_code,
		'flags'       => $flags,
	);
	throw new RuntimeException( 'json-response' );
}

function wp_generate_uuid4(): string {
	$hex = bin2hex( random_bytes( 16 ) );
	return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-8' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
}
