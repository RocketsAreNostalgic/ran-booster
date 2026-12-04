<?php

declare(strict_types=1);

namespace RAN\Admin;

if ( ! function_exists( __NAMESPACE__ . '\\current_user_can' ) ) {
	function current_user_can( string $capability ): bool {
		return \RAN\current_user_can( $capability );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\check_admin_referer' ) ) {
	function check_admin_referer( string $action, string $query_arg = '_wpnonce' ): bool {
		return \RAN\check_admin_referer( $action, $query_arg );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\wp_die' ) ) {
	function wp_die( string $message = '' ): void {
		\RAN\wp_die( $message );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\wp_unslash' ) ) {
	function wp_unslash( mixed $value ): mixed {
		return \RAN\wp_unslash( $value );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\sanitize_key' ) ) {
	function sanitize_key( mixed $value ): string {
		return \RAN\sanitize_key( $value );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\sanitize_text_field' ) ) {
	function sanitize_text_field( mixed $value ): string {
		return \RAN\sanitize_text_field( $value );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\esc_html' ) ) {
	function esc_html( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\esc_url' ) ) {
	function esc_url( string $url ): string {
		return str_replace( '&', '&amp;', $url );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\wp_create_nonce' ) ) {
	function wp_create_nonce( string $action ): string {
		return function_exists( 'RAN\\wp_create_nonce' ) ? \RAN\wp_create_nonce( $action ) : 'nonce-for-' . hash( 'sha256', $action );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\wp_verify_nonce' ) ) {
	function wp_verify_nonce( string $nonce, string $action ): int|false {
		if ( function_exists( 'RAN\\wp_verify_nonce' ) ) {
			return \RAN\wp_verify_nonce( $nonce, $action );
		}

		return hash_equals( wp_create_nonce( $action ), $nonce ) ? 1 : false;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\is_multisite' ) ) {
	function is_multisite(): bool {
		return \RAN\is_multisite();
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\admin_url' ) ) {
	function admin_url( string $path = '' ): string {
		return 'https://example.test/wp-admin/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\network_admin_url' ) ) {
	function network_admin_url( string $path = '' ): string {
		return 'https://example.test/wp-admin/network/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\esc_html__' ) ) {
	function esc_html__( string $text, string $domain = 'default' ): string {
		return \RAN\esc_html__( $text, $domain );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\get_current_user_id' ) ) {
	function get_current_user_id(): int {
		return 7;
	}
}
