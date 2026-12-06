<?php

declare(strict_types=1);

namespace RAN\Admin;

if ( ! function_exists( __NAMESPACE__ . '\\__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $GLOBALS['ran_booster_repository_admin_translations'][ $domain ][ $text ]
			?? $GLOBALS['ran_booster_admin_test_translations'][ $domain ][ $text ]
			?? $GLOBALS['ran_booster_package_view_translations'][ $domain ][ $text ]
			?? $text;
	}
}

function _x( string $text, string $context, string $domain = 'default' ): string {
	return $GLOBALS['ran_booster_repository_admin_translations'][ $domain ][ $context . "\4" . $text ]
		?? $GLOBALS['ran_booster_admin_test_translations'][ $domain ][ $context . "\4" . $text ]
		?? $GLOBALS['ran_booster_package_view_translations'][ $domain ][ $context . "\4" . $text ]
		?? $text;
}

function current_user_can( string $capability ): bool {
	if ( array_key_exists( 'ran_booster_test_capabilities', $GLOBALS ) ) {
		$GLOBALS['ran_booster_test_capability_checks'][] = $capability;

		return $GLOBALS['ran_booster_test_capabilities'][ $capability ] ?? true;
	}
	$capabilities = $GLOBALS['ran_booster_repository_admin_capabilities'] ?? null;
	if ( is_array( $capabilities ) && array_key_exists( $capability, $capabilities ) ) {
		return (bool) $capabilities[ $capability ];
	}

	return (bool) ( $GLOBALS['ran_booster_repository_admin_allowed'] ?? true );
}

function wp_add_inline_style( string $handle, string $css ): bool {
	$GLOBALS['ran_booster_repository_admin_inline_styles'][ $handle ][] = $css;

	return true;
}

function check_ajax_referer( string $action, string $query_arg, bool $stop ): bool {
	unset( $action, $query_arg, $stop );

	return (bool) ( $GLOBALS['ran_booster_repository_admin_nonce_valid'] ?? true );
}

function wp_verify_nonce( string $nonce, string $action ): int|false {
	if ( array_key_exists( 'ran_booster_repository_admin_nonce_result', $GLOBALS ) ) {
		return $GLOBALS['ran_booster_repository_admin_nonce_result'];
	}

	if ( hash_equals( wp_create_nonce( $action ), $nonce ) ) {
		return 1;
	}

	return function_exists( 'wp_create_nonce' ) && hash_equals( \wp_create_nonce( $action ), $nonce ) ? 1 : false;
}

function is_uploaded_file( string $filename ): bool {
	return in_array( $filename, $GLOBALS['ran_booster_repository_admin_uploaded_files'] ?? array(), true );
}

if ( ! function_exists( __NAMESPACE__ . '\\get_temp_dir' ) ) {
	function get_temp_dir(): string {
		return $GLOBALS['ran_booster_repository_admin_temp_dir'] ?? rtrim( sys_get_temp_dir(), '/' ) . '/';
	}
}

function tempnam( string $directory, string $prefix ): string|false {
	$path = \tempnam( $directory, $prefix );
	$GLOBALS['ran_booster_repository_admin_temporary_files'][] = $path;

	return $path;
}

function file_get_contents( string $filename ): string|false {
	if ( array_key_exists( 'ran_booster_repository_admin_file_read', $GLOBALS ) ) {
		$read = $GLOBALS['ran_booster_repository_admin_file_read'];

		return is_callable( $read ) ? $read( $filename ) : false;
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test shim delegates to the native read used by the production boundary.
	return \file_get_contents( $filename );
}

/**
 * @param array<string, mixed> $data
 * @return array{success: false, data: array<string, mixed>, status: int|null}
 */
function wp_send_json_error( array $data, ?int $status_code = null ): array {
	return array(
		'success' => false,
		'data'    => $data,
		'status'  => $status_code,
	);
}

/**
 * @param array<string, mixed> $data
 * @return array{success: true, data: array<string, mixed>}
 */
function wp_send_json_success( array $data ): array {
	return array(
		'success' => true,
		'data'    => $data,
	);
}

function wp_die( string $message = '' ): never {
	// The focused shim preserves already escaped controller denial copy.
	throw new \RuntimeException( '' !== $message ? $message : 'ran_booster_test_wp_die' );
}

function get_current_user_id(): int {
	return (int) ( $GLOBALS['ran_booster_repository_admin_user_id'] ?? $GLOBALS['ran_booster_dashboard_test_user_id'] ?? 1 );
}

function update_user_meta( int $user_id, string $key, mixed $value ): int|bool {
	if ( (bool) ( $GLOBALS['ran_booster_repository_admin_user_meta_write_fails'] ?? false ) ) {
		return false;
	}

	$GLOBALS['ran_booster_repository_admin_user_meta'][ $user_id ][ $key ] = $value;

	return 1;
}

function get_user_meta( int $user_id, string $key, bool $single ): mixed {
	unset( $single );

	return $GLOBALS['ran_booster_repository_admin_user_meta'][ $user_id ][ $key ] ?? '';
}

function wp_unslash( mixed $value ): mixed {
	if ( is_array( $value ) ) {
		return array_map( __NAMESPACE__ . '\\wp_unslash', $value );
	}
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function sanitize_key( mixed $value ): string {
	return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function sanitize_text_field( mixed $value ): string {
	return trim( (string) preg_replace( '/<[^>]*>/', '', (string) $value ) );
}
