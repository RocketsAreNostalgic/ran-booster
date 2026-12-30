<?php

declare(strict_types=1);

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- WordPress function doubles resolve from Core's established namespace.

if ( ! function_exists( __NAMESPACE__ . '\\add_action' ) ) {
	function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		if ( is_array( $GLOBALS['ran_booster_plugin_row_hooks'] ?? null ) ) {
			$GLOBALS['ran_booster_plugin_row_hooks'][] = array(
				'hook'          => $hook,
				'callback'      => $callback,
				'priority'      => $priority,
				'accepted_args' => $accepted_args,
			);
		}
		if ( is_array( $GLOBALS['ran_booster_get_test_actions'] ?? null ) ) {
			$GLOBALS['ran_booster_get_test_actions'][ $hook ][] = $callback;
		}

		return true;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\add_filter' ) ) {
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		if ( is_array( $GLOBALS['ran_booster_plugin_row_hooks'] ?? null ) ) {
			$GLOBALS['ran_booster_plugin_row_hooks'][] = array(
				'hook'          => $hook,
				'callback'      => $callback,
				'priority'      => $priority,
				'accepted_args' => $accepted_args,
			);
		}

		return true;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\current_user_can' ) ) {
	function current_user_can( string $capability ): bool {
		if ( is_array( $GLOBALS['ran_booster_plugin_row_capability_checks'] ?? null ) ) {
			$GLOBALS['ran_booster_plugin_row_capability_checks'][] = $capability;
		}
		if ( array_key_exists( 'ran_booster_plugin_row_capabilities', $GLOBALS ) ) {
			return true === ( $GLOBALS['ran_booster_plugin_row_capabilities'][ $capability ] ?? false );
		}

		return \current_user_can( $capability );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\is_multisite' ) ) {
	function is_multisite(): bool {
		return true === ( $GLOBALS['ran_booster_plugin_row_multisite'] ?? false );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\plugin_basename' ) ) {
	function plugin_basename( string $file ): string {
		$GLOBALS['ran_booster_plugin_row_basename_inputs'][] = $file;

		return (string) ( $GLOBALS['ran_booster_plugin_row_basename'] ?? 'ran-booster/ran-booster.php' );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\admin_url' ) ) {
	function admin_url( string $path = '' ): string {
		$GLOBALS['ran_booster_plugin_row_admin_url_inputs'][] = $path;

		return 'https://example.test/wp-admin/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\esc_url' ) ) {
	function esc_url( string $url ): string {
		return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\esc_url_raw' ) ) {
	function esc_url_raw( string $url ): string {
		return $url;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\esc_html' ) ) {
	function esc_html( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\esc_attr' ) ) {
	function esc_attr( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\is_plugin_active' ) ) {
	function is_plugin_active( string $plugin ): bool {
		return in_array( $plugin, (array) ( $GLOBALS['ran_booster_plugin_row_active_plugins'] ?? array() ), true );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\is_plugin_active_for_network' ) ) {
	function is_plugin_active_for_network( string $plugin ): bool {
		return in_array( $plugin, (array) ( $GLOBALS['ran_booster_plugin_row_network_active_plugins'] ?? array() ), true );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		unset( $domain );

		return $text;
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\esc_html__' ) ) {
	function esc_html__( string $text, string $domain = 'default' ): string {
		unset( $domain );

		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\get_admin_url' ) ) {
	function get_admin_url( ?int $blog_id = null, string $path = '' ): string {
		unset( $blog_id );

		return 'https://example.test/wp-admin/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\network_admin_url' ) ) {
	function network_admin_url( string $path = '' ): string {
		return 'https://example.test/wp-admin/network/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\add_query_arg' ) ) {
	/** @param array<string, string> $args Values already encoded, as WordPress expects. */
	function add_query_arg( array $args, string $url ): string {
		$pairs = array();
		foreach ( $args as $key => $value ) {
			$pairs[] = $key . '=' . $value;
		}

		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . implode( '&', $pairs );
	}
}

if ( ! function_exists( __NAMESPACE__ . '\\get_site_transient' ) ) {
	function get_site_transient( string $transient ): mixed {
		$GLOBALS['ran_booster_plugin_row_transient_reads'][] = $transient;

		return $GLOBALS['ran_booster_plugin_row_transients'][ $transient ] ?? false;
	}
}
