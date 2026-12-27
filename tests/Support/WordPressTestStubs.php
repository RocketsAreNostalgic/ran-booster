<?php
/**
 * Canonical global WordPress function doubles for unit tests.
 *
 * Loaded by tests/bootstrap.php for the main PHPUnit process (and PreserveGlobalState(true) child processes)
 * so every test file passes standalone and in any suite discovery order without hidden cross-file dependencies.
 * Every function is guarded with function_exists() so isolated subprocess probes (such as WordPress-faithful
 * esc_attr() checks) can pre-define a specialised implementation before requiring this file, and hook
 * registrations record only into observer globals explicitly initialized by the active fixture.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

if ( ! defined( 'WPINC' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
	define( 'WPINC', 'test' );
}

if ( ! defined( 'ABSPATH' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
	define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
}

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
	define( 'MINUTE_IN_SECONDS', 60 );
}

if ( ! function_exists( 'esc_attr' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function esc_attr( mixed $value ): string {
		return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function esc_html( mixed $value ): string {
		return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_textarea' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function esc_textarea( mixed $value ): string {
		return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function esc_url( mixed $value ): string {
		return esc_attr( $value );
	}
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function esc_url_raw( mixed $value ): string {
		return trim( (string) $value );
	}
}

if ( ! function_exists( '__' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function __( string $text, string $domain = 'default' ): string {
		if ( is_string( $GLOBALS['ran_booster_feedback_test']['translate'] ?? null ) ) {
			return $GLOBALS['ran_booster_feedback_test']['translate'];
		}

		return $GLOBALS['ran_booster_external_fixture_addon_translations'][ $domain ][ $text ]
			?? $GLOBALS['ran_booster_repository_admin_translations'][ $domain ][ $text ]
			?? $GLOBALS['ran_booster_package_view_translations'][ $domain ][ $text ]
			?? $GLOBALS['ran_booster_admin_test_translations'][ $domain ][ $text ]
			?? $text;
	}
}

if ( ! function_exists( '_x' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function _x( string $text, string $context, string $domain = 'default' ): string {
		$key = $context . "\004" . $text;

		return $GLOBALS['ran_booster_repository_admin_translations'][ $domain ][ $key ]
			?? $GLOBALS['ran_booster_package_view_translations'][ $domain ][ $key ]
			?? $GLOBALS['ran_booster_admin_test_translations'][ $domain ][ $key ]
			?? $text;
	}
}

if ( ! function_exists( 'esc_html_e' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function esc_html_e( string $text, string $domain = 'default' ): void {
		// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText,WordPress.WP.I18n.NonSingularStringLiteralDomain -- Test shim forwards fixture strings.
		echo esc_html( __( $text, $domain ) );
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function esc_html__( string $text, string $domain = 'default' ): string {
		// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText,WordPress.WP.I18n.NonSingularStringLiteralDomain -- Test shim forwards fixture strings.
		return esc_html( __( $text, $domain ) );
	}
}

if ( ! function_exists( 'esc_attr_e' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function esc_attr_e( string $text, string $domain = 'default' ): void {
		// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText,WordPress.WP.I18n.NonSingularStringLiteralDomain -- Test shim forwards fixture strings.
		echo esc_attr( __( $text, $domain ) );
	}
}

if ( ! function_exists( '_n' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function _n( string $single, string $plural, int $number, string $domain = 'default' ): string {
		$key = $single . "\0" . $plural;

		return $GLOBALS['ran_booster_admin_test_translations'][ $domain ][ $key ][ 1 === $number ? 'single' : 'plural' ]
			?? ( 1 === $number ? $single : $plural );
	}
}

if ( ! function_exists( '_nx' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function _nx( string $single, string $plural, int $number, string $context, string $domain = 'default' ): string {
		unset( $context, $domain );

		return 1 === $number ? $single : $plural;
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function is_wp_error( mixed $value ): bool {
		return $value instanceof \WP_Error;
	}
}

if ( ! function_exists( 'wp_kses_post' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_kses_post( mixed $value ): string {
		return (string) preg_replace( '#<script\b[^>]*>.*?</script>#is', '', (string) $value );
	}
}

if ( ! function_exists( 'wp_kses_allowed_html' ) ) {
	/** @return array<string, array<string, true>> */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_kses_allowed_html( string $context ): array {
		unset( $context );

		return array(
			'a'          => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
				'class'  => true,
			),
			'blockquote' => array( 'class' => true ),
			'br'         => array(),
			'code'       => array( 'class' => true ),
			'details'    => array(
				'id'    => true,
				'class' => true,
				'open'  => true,
			),
			'div'        => array( 'class' => true ),
			'em'         => array( 'class' => true ),
			'h1'         => array( 'id' => true ),
			'h2'         => array( 'id' => true ),
			'h3'         => array( 'id' => true ),
			'h4'         => array( 'id' => true ),
			'hr'         => array(),
			'li'         => array( 'class' => true ),
			'ol'         => array( 'class' => true ),
			'p'          => array( 'id' => true ),
			'pre'        => array( 'class' => true ),
			'span'       => array( 'class' => true ),
			'strong'     => array( 'id' => true ),
			'summary'    => array( 'class' => true ),
			'ul'         => array( 'class' => true ),
		);
	}
}

if ( ! function_exists( 'wp_kses' ) ) {
	/** @param array<string, array<string, bool>> $allowed_html */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_kses( string $content, array $allowed_html ): string {
		$content = wp_kses_post( $content );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Focused WordPress wp_kses double strips disallowed tags.
		$content = strip_tags( $content, array_keys( $allowed_html ) );

		return (string) preg_replace_callback(
			'/<(h3|p|strong)\b([^>]*)>/i',
			static function ( array $matches ) use ( $allowed_html ): string {
				$tag        = strtolower( $matches[1] );
				$attributes = $matches[2];
				if ( ! isset( $allowed_html[ $tag ]['id'] ) ) {
					$attributes = (string) preg_replace( "/\s+id\s*=\s*(?:\"[^\"]*\"|'[^']*'|[^\s>]+)/i", '', $attributes );
				}

				return '<' . $tag . $attributes . '>';
			},
			$content
		);
	}
}

if ( ! function_exists( 'wp_make_link_relative' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_make_link_relative( string $link ): string {
		return (string) preg_replace( '|^(https?:)?//[^/]+(/?.*)|i', '$2', $link );
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function sanitize_key( mixed $value ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function sanitize_text_field( mixed $value ): string {
		return trim( (string) preg_replace( '/<[^>]*>/', '', (string) $value ) );
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_unslash( mixed $value ): mixed {
		if ( is_array( $value ) ) {
			return array_map( 'wp_unslash', $value );
		}

		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_strip_all_tags( mixed $value, bool $remove_breaks = false ): string {
		$value = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $value );
		$value = (string) preg_replace( '/<[^>]*>/', '', $value );

		return $remove_breaks ? trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', $value ) ) : $value;
	}
}

if ( ! function_exists( 'selected' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function selected( mixed $selected, mixed $current = true, bool $display = true ): string {
		$result = (string) $selected === (string) $current ? ' selected="selected"' : '';
		if ( $display ) {
			echo $result; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed test attribute.
		}

		return $result;
	}
}

if ( ! function_exists( 'disabled' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function disabled( mixed $disabled, mixed $current = true, bool $display = true ): string {
		$result = (string) $disabled === (string) $current ? ' disabled="disabled"' : '';
		if ( $display ) {
			echo $result; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed test attribute.
		}

		return $result;
	}
}

if ( ! function_exists( 'checked' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function checked( mixed $checked, mixed $current = true, bool $display = true ): string {
		$result = (string) $checked === (string) $current ? ' checked="checked"' : '';
		if ( $display ) {
			echo $result; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed test attribute.
		}

		return $result;
	}
}

if ( ! function_exists( 'wp_readonly' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_readonly( mixed $readonly_value, mixed $current = true, bool $display = true ): string {
		$result = (string) $readonly_value === (string) $current ? ' readonly="readonly"' : '';
		if ( $display ) {
			echo $result; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed test attribute.
		}

		return $result;
	}
}

require_once __DIR__ . '/AdminNoticeWordPressFunctions.php';

if ( ! function_exists( 'wp_nonce_field' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_nonce_field( string|int $action = -1, string $name = '_wpnonce', bool $referer = true, bool $display = true ): string {
		unset( $referer );
		$field = '<input type="hidden" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $action ) . '">';
		if ( $display ) {
			echo $field; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		}

		return $field;
	}
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_create_nonce( string $action ): string {
		return 'nonce-for-' . hash( 'sha256', $action );
	}
}

if ( ! function_exists( 'wp_verify_nonce' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_verify_nonce( string $nonce, string $action ): int|false {
		if ( array_key_exists( 'ran_booster_repository_admin_nonce_result', $GLOBALS ) ) {
			return $GLOBALS['ran_booster_repository_admin_nonce_result'];
		}

		return hash_equals( wp_create_nonce( $action ), $nonce ) ? 1 : false;
	}
}

if ( ! function_exists( 'check_admin_referer' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function check_admin_referer( string $action, string $query_arg = '_wpnonce' ): bool {
		$GLOBALS['ran_booster_test_nonce_checks'][] = $action;
		if ( false === ( $GLOBALS['ran_booster_test_nonce_valid'] ?? true )
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This test shim is the nonce-verification boundary.
			|| ( '_wpnonce' !== $query_arg && ! isset( $_POST[ $query_arg ] ) )
		) {
			throw new \RuntimeException( 'Invalid nonce.' );
		}

		return true;
	}
}

if ( ! function_exists( 'check_ajax_referer' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function check_ajax_referer( string $action, string $query_arg = '_wpnonce', bool $stop = true ): bool {
		unset( $action, $query_arg, $stop );

		return (bool) ( $GLOBALS['ran_booster_repository_admin_nonce_valid'] ?? true );
	}
}

if ( ! function_exists( 'wp_die' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_die( string $message = '' ): void {
		if ( $GLOBALS['ran_booster_test_wp_die_returns'] ?? false ) {
			$GLOBALS['ran_booster_test_wp_die_messages'][] = $message;

			return;
		}

		throw new \RuntimeException( '' !== $message ? $message : 'ran_booster_test_wp_die' );
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function admin_url( string $path = '' ): string {
		return 'https://example.test/wp-admin/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'network_admin_url' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function network_admin_url( string $path = '' ): string {
		return 'https://example.test/wp-admin/network/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'get_admin_url' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_admin_url( ?int $blog_id = null, string $path = '' ): string {
		unset( $blog_id );

		return admin_url( $path );
	}
}

if ( ! function_exists( 'rest_url' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function rest_url( string $path = '' ): string {
		return 'https://example.com/wp-json/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'plugins_url' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function plugins_url( string $path = '', string $plugin = '' ): string {
		unset( $plugin );

		return 'https://example.test/wp-content/plugins/ran-booster/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'plugin_basename' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function plugin_basename( string $file ): string {
		return basename( dirname( $file ) ) . '/' . basename( $file );
	}
}

if ( ! function_exists( 'is_multisite' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function is_multisite(): bool {
		return true === ( $GLOBALS['ran_booster_package_view_multisite'] ?? false )
			|| true === ( $GLOBALS['ran_booster_dashboard_test_multisite'] ?? false );
	}
}

if ( ! function_exists( 'is_network_admin' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function is_network_admin(): bool {
		return (bool) ( $GLOBALS['ran_booster_expiry_test_network_admin'] ?? false );
	}
}

if ( ! function_exists( 'wp_doing_ajax' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_doing_ajax(): bool {
		return (bool) ( $GLOBALS['ran_booster_purger_test_doing_ajax'] ?? false );
	}
}

if ( ! function_exists( 'is_user_logged_in' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function is_user_logged_in(): bool {
		return (bool) ( $GLOBALS['ran_booster_purger_test_logged_in'] ?? true );
	}
}

if ( ! function_exists( 'get_current_blog_id' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_current_blog_id(): int {
		if ( is_array( $GLOBALS['ran_booster_feedback_test'] ?? null ) && isset( $GLOBALS['ran_booster_feedback_test']['blog'] ) ) {
			return (int) $GLOBALS['ran_booster_feedback_test']['blog'];
		}

		return (int) ( $GLOBALS['ran_booster_package_view_blog_id'] ?? 1 );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_current_user_id(): int {
		if ( is_array( $GLOBALS['ran_booster_feedback_test'] ?? null ) && array_key_exists( 'user', $GLOBALS['ran_booster_feedback_test'] ) ) {
			return (int) $GLOBALS['ran_booster_feedback_test']['user'];
		}

		return (int) ( $GLOBALS['ran_booster_package_operation_user_id']
			?? $GLOBALS['ran_booster_repository_admin_user_id']
			?? $GLOBALS['ran_booster_dashboard_test_user_id']
			?? $GLOBALS['ran_booster_deployment_administrator_user_id']
			?? 1 );
	}
}

if ( ! function_exists( 'get_current_screen' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_current_screen(): mixed {
		if ( array_key_exists( 'ran_booster_notice_scope_screen', $GLOBALS ) ) {
			return $GLOBALS['ran_booster_notice_scope_screen'];
		}
		if ( array_key_exists( 'ran_booster_native_warning_screen', $GLOBALS ) ) {
			return $GLOBALS['ran_booster_native_warning_screen'];
		}
		if ( array_key_exists( 'ran_booster_expiry_test_screen', $GLOBALS ) ) {
			return (object) array( 'id' => $GLOBALS['ran_booster_expiry_test_screen'] ?? '' );
		}

		return null;
	}
}

if ( ! function_exists( 'get_plugin_page_hookname' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_plugin_page_hookname( string $plugin_page, string $parent_page ): string {
		$resolver = $GLOBALS['ran_booster_test_plugin_page_hookname'] ?? null;
		if ( is_callable( $resolver ) ) {
			$resolved = $resolver( $plugin_page, $parent_page );
			if ( is_string( $resolved ) ) {
				return $resolved;
			}
		}

		return 'ran-booster' === $parent_page
			? 'booster_page_' . $plugin_page
			: 'admin_page_' . $plugin_page;
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function current_user_can( string $capability ): bool {
		if ( array_key_exists( 'ran_booster_purger_test_can_manage', $GLOBALS ) ) {
			return 'manage_options' === $capability && (bool) $GLOBALS['ran_booster_purger_test_can_manage'];
		}
		if ( array_key_exists( 'ran_booster_test_capabilities', $GLOBALS ) ) {
			$GLOBALS['ran_booster_test_capability_checks'][] = $capability;

			return (bool) ( $GLOBALS['ran_booster_test_capabilities'][ $capability ] ?? true );
		}
		if ( is_array( $GLOBALS['ran_booster_feedback_test'] ?? null ) && array_key_exists( 'caps', $GLOBALS['ran_booster_feedback_test'] ) ) {
			return in_array( $capability, $GLOBALS['ran_booster_feedback_test']['caps'], true );
		}
		if ( array_key_exists( 'ran_booster_external_fixture_addon_admin', $GLOBALS ) ) {
			return 'manage_options' === $capability && (bool) $GLOBALS['ran_booster_external_fixture_addon_admin'];
		}
		$capabilities = $GLOBALS['ran_booster_repository_admin_capabilities'] ?? null;
		if ( is_array( $capabilities ) && array_key_exists( $capability, $capabilities ) ) {
			return (bool) $capabilities[ $capability ];
		}
		if ( array_key_exists( 'ran_booster_repository_admin_allowed', $GLOBALS ) ) {
			return (bool) $GLOBALS['ran_booster_repository_admin_allowed'];
		}
		$GLOBALS['ran_booster_test_capability_checks'][] = $capability;

		return true;
	}
}

if ( ! function_exists( 'add_query_arg' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function add_query_arg( mixed $key, mixed $value = null, mixed $url = null ): string {
		$args     = is_array( $key ) ? $key : array( (string) $key => $value );
		$base     = (string) ( is_array( $key ) ? $value : $url );
		$fragment = '';
		if ( str_contains( $base, '#' ) ) {
			[ $base, $fragment ] = explode( '#', $base, 2 );
			$fragment            = '#' . $fragment;
		}
		[ $path, $query ] = array_pad( explode( '?', $base, 2 ), 2, '' );
		parse_str( $query, $existing );
		array_walk_recursive(
			$existing,
			static function ( mixed &$entry ): void {
				if ( is_string( $entry ) ) {
					$entry = str_replace( array( '%20', '~' ), array( '+', '%7E' ), rawurlencode( $entry ) );
				}
			}
		);
		$values = array_merge( $existing, $args );
		/** @param array<array-key, mixed> $items @return list<string> */
		$build = static function ( array $items, string $prefix = '' ) use ( &$build ): array {
			$pairs = array();
			foreach ( $items as $name => $entry ) {
				$key = '' === $prefix ? (string) $name : $prefix . '%5B' . $name . '%5D';
				if ( is_array( $entry ) ) {
					array_push( $pairs, ...$build( $entry, $key ) );
				} elseif ( null !== $entry && ( '' !== $prefix || false !== $entry ) ) {
					$pairs[] = $key . '=' . ( false === $entry ? '0' : $entry );
				}
			}
			return $pairs;
		};
		$pairs = $build( $values );
		return $path . ( $pairs ? '?' . implode( '&', $pairs ) : '' ) . $fragment;
	}
}

if ( ! function_exists( 'wp_parse_str' ) ) {
	/**
	 * @param array<int|string, mixed> $output
	 * @param-out array<int|string, mixed> $output
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_parse_str( string $input, array &$output ): void {
		parse_str( $input, $output );
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	/**
	 * @return array{scheme?: string, host?: string, port?: int, user?: string, pass?: string, path?: string, query?: string, fragment?: string}|false
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_parse_url( string $url ): array|false {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Test shim for the WordPress wrapper.
		return parse_url( $url );
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
		return json_encode( $data, $flags, max( 1, $depth ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test shim for wp_json_encode().
	}
}

if ( ! function_exists( 'wp_timezone' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_timezone(): \DateTimeZone {
		$timezone = $GLOBALS['ran_booster_test_wp_timezone'] ?? 'UTC';

		return new \DateTimeZone( is_string( $timezone ) && '' !== $timezone ? $timezone : 'UTC' );
	}
}

if ( ! function_exists( 'wp_date' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_date( string $format, ?int $timestamp = null, ?\DateTimeZone $timezone = null ): string {
		if ( null !== $timestamp ) {
			if ( null !== $timezone ) {
				return ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $timezone )->format( $format );
			}
			$site_timezone = $GLOBALS['ran_booster_test_timezone'] ?? null;
			if ( $site_timezone instanceof \DateTimeZone ) {
				return ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $site_timezone )->format( $format );
			}

			return gmdate( $format, $timestamp );
		}
		if ( 'Y' === $format ) {
			return (string) ( $GLOBALS['ran_booster_admin_view_year'] ?? '2026' );
		}

		return gmdate( $format );
	}
}

if ( ! function_exists( 'current_time' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress function double preserves the host-owned signature.
	function current_time( string $type, bool $gmt = false ): string {
		return '2026-10-31 00:00:00';
	}
}

if ( ! function_exists( 'human_time_diff' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function human_time_diff( int $from, int $to = 0 ): string {
		return (string) intdiv( max( 0, ( 0 === $to ? time() : $to ) - $from ), 60 ) . ' mins';
	}
}

if ( ! function_exists( 'wp_sprintf' ) ) {
	/**
	 * Core's `%l` list path in English.
	 *
	 * @param list<string> $items
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_sprintf( string $pattern, array $items ): string {
		$result = (string) array_shift( $items );
		$result = 1 === count( $items ) ? $result . ' and ' . $items[0] : $result . ( array() === $items ? '' : ', ' . implode( ', ', array_slice( $items, 0, -1 ) ) . ( count( $items ) > 1 ? ', and ' : '' ) . end( $items ) );
		if ( '%l' !== $pattern || '%l' === $result ) {
			throw new \ValueError( 'Unknown format specifier "l"' );
		}
		return $result;
	}
}

if ( ! function_exists( 'wp_get_list_item_separator' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_get_list_item_separator(): string {
		return $GLOBALS['ran_booster_list_item_separator'] ?? ', ';
	}
}

if ( ! function_exists( 'number_format_i18n' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function number_format_i18n( float $number, int $decimals = 0 ): string {
		return number_format( $number, $decimals );
	}
}

if ( ! function_exists( 'submit_button' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function submit_button(
		string $text,
		string $type = 'primary',
		string $name = 'submit',
		bool $wrap = true
	): void {
		$button = '<input type="submit" name="' . esc_attr( $name ) . '" class="button button-' . esc_attr( $type ) . '" value="' . esc_attr( $text ) . '">';
		echo $wrap ? '<p class="submit">' . $button . '</p>' : $button; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test-only escaped fixture markup.
	}
}

if ( ! function_exists( 'settings_errors' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function settings_errors(): void {
	}
}

if ( ! function_exists( 'settings_fields' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name. @phpstan-ignore void.pure (The WordPress rendering double deliberately produces no settings fields.)
	function settings_fields( string $group ): void {
		unset( $group );
	}
}

if ( ! function_exists( 'do_settings_sections' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name. @phpstan-ignore void.pure (The WordPress rendering double deliberately produces no registered sections.)
	function do_settings_sections( string $page ): void {
		unset( $page );
	}
}

if ( ! function_exists( 'register_setting' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function register_setting( string $group, string $name ): bool {
		unset( $group, $name );

		return true;
	}
}

if ( ! function_exists( 'status_header' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function status_header( int $code ): void {
		$GLOBALS['ran_booster_test_status_header'] = $code;
	}
}

if ( ! function_exists( 'wp_is_file_mod_allowed' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_is_file_mod_allowed( string $context ): bool {
		if ( array_key_exists( 'ran_booster_diagnostic_policy_allowed', $GLOBALS ) ) {
			$GLOBALS['ran_booster_diagnostic_policy_contexts'][] = $context;

			return (bool) $GLOBALS['ran_booster_diagnostic_policy_allowed'];
		}

		return true;
	}
}

if ( ! function_exists( 'ran_booster_table_name' ) ) {
	function ran_booster_table_name(): string {
		global $wpdb;

		$prefix = is_object( $wpdb ) && isset( $wpdb->prefix ) && is_string( $wpdb->prefix ) && '' !== $wpdb->prefix
			? $wpdb->prefix
			: 'wp_';

		return $prefix . 'ran_booster_packages';
	}
}

if ( ! function_exists( 'get_option' ) ) {
	/**
	 * @param string $option
	 * @param mixed  $default
	 * @return mixed
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- Preserve the WordPress get_option parameter signature.
	function get_option( $option, $default = false ) {
		global $ran_booster_storage_test_options;

		if ( isset( $GLOBALS['ran_booster_storage_test_option_read'] ) && is_callable( $GLOBALS['ran_booster_storage_test_option_read'] ) ) {
			( $GLOBALS['ran_booster_storage_test_option_read'] )( $option );
		}
		if ( is_array( $GLOBALS['ran_booster_prospective_options'] ?? null ) && array_key_exists( $option, $GLOBALS['ran_booster_prospective_options'] ) ) {
			return $GLOBALS['ran_booster_prospective_options'][ $option ];
		}
		if ( is_array( $ran_booster_storage_test_options ) && array_key_exists( $option, $ran_booster_storage_test_options ) ) {
			return $ran_booster_storage_test_options[ $option ];
		}
		if ( \RAN\Storage\Database::VERSION_OPTION === $option
			&& ! ( $GLOBALS['ran_booster_storage_test_schema_unset'] ?? false ) ) {
			return \RAN\Storage\Database::$booster_db_version;
		}

		return $default;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	/**
	 * @param string           $option
	 * @param mixed            $value
	 * @param bool|string|null $autoload
	 * @return bool
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Preserve the WordPress update_option signature.
	function update_option( $option, $value, $autoload = null ) {
		global $ran_booster_storage_test_option_apply_write,
			$ran_booster_storage_test_option_write_result,
			$ran_booster_storage_test_options;

		if ( $ran_booster_storage_test_option_apply_write ?? true ) {
			if ( ! is_array( $ran_booster_storage_test_options ) ) {
				$ran_booster_storage_test_options = array();
			}
			$ran_booster_storage_test_options[ $option ] = $value;
		}

		return $ran_booster_storage_test_option_write_result ?? true;
	}
}

if ( ! function_exists( 'add_option' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Preserve the WordPress function signature.
	function add_option( string $option, mixed $value, string $deprecated = '', bool $autoload = true ): bool {
		global $ran_booster_storage_test_options;

		if ( $GLOBALS['ran_booster_test_add_option_failure'] ?? false ) {
			return false;
		}
		if ( ! is_array( $ran_booster_storage_test_options ) ) {
			$ran_booster_storage_test_options = array();
		}
		if ( array_key_exists( $option, $ran_booster_storage_test_options ) ) {
			return false;
		}
		$ran_booster_storage_test_options[ $option ] = $value;

		return true;
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function delete_option( string $option ): bool {
		global $ran_booster_storage_test_options;

		if ( is_array( $ran_booster_storage_test_options ) && array_key_exists( $option, $ran_booster_storage_test_options ) ) {
			unset( $ran_booster_storage_test_options[ $option ] );

			return true;
		}

		return false;
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_cache_delete( int|string $key, string $group = '' ): bool {
		$GLOBALS['ran_booster_attempt_cache_deletes'][] = array( $key, $group );
		unset( $GLOBALS['ran_booster_storage_test_persistent_cache'][ $group . ':' . $key ] );
		if ( isset( $GLOBALS['ran_booster_attempt_on_cache_delete'] ) && is_callable( $GLOBALS['ran_booster_attempt_on_cache_delete'] ) ) {
			( $GLOBALS['ran_booster_attempt_on_cache_delete'] )( $key, $group );
		}

		return true;
	}
}

if ( ! function_exists( 'get_transient' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_transient( string $key ): mixed {
		if ( is_array( $GLOBALS['ran_booster_read_only_check'] ?? null ) ) {
			return $GLOBALS['ran_booster_read_only_check']['transients'][ $key ] ?? false;
		}

		return $GLOBALS['ran_booster_dashboard_test_transients'][ $key ] ?? false;
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function set_transient( string $key, mixed $value, int $expiration = 0 ): bool {
		if ( is_array( $GLOBALS['ran_booster_read_only_check'] ?? null ) ) {
			$GLOBALS['ran_booster_read_only_check']['transients'][ $key ] = $expiration;

			return true;
		}
		unset( $expiration );
		if ( $GLOBALS['ran_booster_dashboard_test_transient_write_failure'] ?? false ) {
			return false;
		}
		$GLOBALS['ran_booster_dashboard_test_transients'][ $key ] = $value;

		return true;
	}
}

if ( ! function_exists( 'delete_transient' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function delete_transient( string $key ): bool {
		if ( ! array_key_exists( $key, $GLOBALS['ran_booster_dashboard_test_transients'] ?? array() ) ) {
			return false;
		}
		unset( $GLOBALS['ran_booster_dashboard_test_transients'][ $key ] );

		return true;
	}
}

if ( ! function_exists( 'get_site_transient' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_site_transient( string $name ): mixed {
		if ( array_key_exists( 'ran_booster_update_calls', $GLOBALS ) ) {
			foreach ( $GLOBALS['ran_booster_read_filters'] ?? array() as $filter ) {
				$filter( $name );
			}

			return $GLOBALS['ran_booster_transients'][ $name ] ?? false;
		}
		if ( str_starts_with( $name, 'ran_booster_anonymous_cooldown_' ) ) {
			return is_array( $GLOBALS['ran_booster_cooldown_transients'] ?? null )
				? ( $GLOBALS['ran_booster_cooldown_transients'][ $name ]['value'] ?? false )
				: false;
		}

		return $GLOBALS['ran_booster_test_site_transients'][ $name ] ?? false;
	}
}

if ( ! function_exists( 'set_site_transient' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function set_site_transient( string $name, mixed $value, int $expiration = 0 ): bool {
		if ( array_key_exists( 'ran_booster_update_calls', $GLOBALS ) ) {
			unset( $expiration );
			$value_label = is_scalar( $value ) || $value instanceof \Stringable ? (string) $value : '';
			\RAN\Activity\ActivityStore::update_checks_saving( $name );
			foreach ( $GLOBALS['ran_booster_pre_set_filters'] ?? array() as $filter ) {
				$filter( $name, $value );
			}
			if ( ( $GLOBALS['ran_booster_transients'][ $name ] ?? null ) === $value ) {
				$GLOBALS['ran_booster_saves'][] = "{$name}={$value_label} unchanged";

				return false;
			}
			$GLOBALS['ran_booster_transients'][ $name ] = $value;
			$GLOBALS['ran_booster_saves'][]             = "{$name}={$value_label}";
			\RAN\WordPress\ManagedReleaseTargetRegistrar::announce_update_checks( $name );
			foreach ( $GLOBALS['ran_booster_post_set_actions'] ?? array() as $action ) {
				$action( $name, $value );
			}

			return true;
		}
		if ( str_starts_with( $name, 'ran_booster_anonymous_cooldown_' ) ) {
			if ( ! is_array( $GLOBALS['ran_booster_cooldown_transients'] ?? null ) ) {
				return false;
			}
			$GLOBALS['ran_booster_cooldown_transients'][ $name ] = array(
				'value'      => $value,
				'expiration' => $expiration,
			);

			return true;
		}
		$GLOBALS['ran_booster_test_site_transients'][ $name ] = $value;

		return true;
	}
}

if ( ! function_exists( 'update_user_meta' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function update_user_meta( int $user_id, string $key, mixed $value ): int|bool {
		if ( is_array( $GLOBALS['ran_booster_feedback_test'] ?? null ) ) {
			$GLOBALS['ran_booster_feedback_test']['meta'][ $user_id ][ $key ] = $value;

			return 1;
		}
		if ( (bool) ( $GLOBALS['ran_booster_repository_admin_user_meta_write_fails'] ?? false ) ) {
			return false;
		}
		$GLOBALS['ran_booster_repository_admin_user_meta'][ $user_id ][ $key ] = $value;

		return 1;
	}
}

if ( ! function_exists( 'get_user_meta' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_user_meta( int $user_id, string $key, bool $single = false ): mixed {
		unset( $single );
		if ( is_array( $GLOBALS['ran_booster_feedback_test'] ?? null ) ) {
			$state = $GLOBALS['ran_booster_feedback_test'];

			return $state['frozen'][ $user_id ][ $key ] ?? $state['meta'][ $user_id ][ $key ] ?? '';
		}

		return $GLOBALS['ran_booster_repository_admin_user_meta'][ $user_id ][ $key ] ?? '';
	}
}

if ( ! function_exists( 'delete_user_meta' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function delete_user_meta( int $user_id, string $key, mixed $value = '' ): bool {
		if ( is_array( $GLOBALS['ran_booster_feedback_test'] ?? null ) ) {
			$state = $GLOBALS['ran_booster_feedback_test'];
			if ( ! array_key_exists( $key, $state['meta'][ $user_id ] ?? array() )
				|| ( '' !== $value && $state['meta'][ $user_id ][ $key ] !== $value ) ) {
				return false;
			}
			unset( $GLOBALS['ran_booster_feedback_test']['meta'][ $user_id ][ $key ] );

			return true;
		}
		if ( ! array_key_exists( $key, $GLOBALS['ran_booster_repository_admin_user_meta'][ $user_id ] ?? array() ) ) {
			return false;
		}
		unset( $GLOBALS['ran_booster_repository_admin_user_meta'][ $user_id ][ $key ] );

		return true;
	}
}

if ( ! function_exists( 'metadata_exists' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function metadata_exists( string $meta_type, int $object_id, string $meta_key ): bool {
		if ( 'user' !== $meta_type ) {
			return false;
		}
		if ( is_array( $GLOBALS['ran_booster_feedback_test'] ?? null )
			&& array_key_exists( $meta_key, $GLOBALS['ran_booster_feedback_test']['meta'][ $object_id ] ?? array() ) ) {
			return true;
		}

		return array_key_exists( $meta_key, $GLOBALS['ran_booster_repository_admin_user_meta'][ $object_id ] ?? array() );
	}
}

if ( ! function_exists( 'add_action' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		if ( is_array( $GLOBALS['ran_booster_external_fixture_addon_actions'] ?? null ) ) {
			$GLOBALS['ran_booster_external_fixture_addon_actions'][ $hook ][] = $callback;
		}
		if ( is_array( $GLOBALS['ran_booster_external_fixture_actions'] ?? null ) ) {
			$GLOBALS['ran_booster_external_fixture_actions'][ $hook ][] = $callback;
		}
		if ( is_array( $GLOBALS['ran_booster_get_test_actions'] ?? null ) ) {
			$GLOBALS['ran_booster_get_test_actions'][ $hook ][] = $callback;
		}
		if ( is_array( $GLOBALS['ran_booster_extension_update_actions'] ?? null ) ) {
			$GLOBALS['ran_booster_extension_update_actions'][ $hook ][] = $callback;
		}
		if ( is_array( $GLOBALS['ran_booster_runtime_actions'] ?? null ) ) {
			$GLOBALS['ran_booster_runtime_actions'][] = array(
				'hook'         => $hook,
				'callback'     => $callback,
				'priority'     => $priority,
				'acceptedArgs' => $accepted_args,
			);
		}

		return true;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		if ( is_array( $GLOBALS['ran_booster_extension_update_filters'] ?? null ) ) {
			$GLOBALS['ran_booster_extension_update_filters'][ $hook ][ $priority ][] = $callback;
		}
		if ( is_array( $GLOBALS['ran_booster_external_fixture_addon_actions'] ?? null ) ) {
			$GLOBALS['ran_booster_external_fixture_addon_actions'][ $hook ][] = $callback;
		}
		if ( is_array( $GLOBALS['ran_booster_external_fixture_actions'] ?? null ) ) {
			$GLOBALS['ran_booster_external_fixture_actions'][ $hook ][] = $callback;
		}
		if ( is_array( $GLOBALS['ran_booster_get_test_actions'] ?? null ) ) {
			$GLOBALS['ran_booster_get_test_actions'][ $hook ][] = $callback;
		}
		if ( is_array( $GLOBALS['ran_booster_runtime_actions'] ?? null ) ) {
			$GLOBALS['ran_booster_runtime_actions'][] = array(
				'hook'         => $hook,
				'callback'     => $callback,
				'priority'     => $priority,
				'acceptedArgs' => $accepted_args,
			);
		}

		return true;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function apply_filters( string $hook, mixed $value, mixed ...$arguments ): mixed {
		if ( ! empty( $GLOBALS['ran_booster_dashboard_test_filters'][ $hook ] ) ) {
			foreach ( $GLOBALS['ran_booster_dashboard_test_filters'][ $hook ] as $callback ) {
				$value = $callback( $value, ...$arguments );
			}

			return $value;
		}
		if ( is_array( $GLOBALS['ran_booster_read_only_check'] ?? null ) && array_key_exists( 'answer', $GLOBALS['ran_booster_read_only_check'] ) ) {
			$GLOBALS['ran_booster_read_only_check']['calls'][] = array( $hook, $value, ...$arguments );
			$answer = $GLOBALS['ran_booster_read_only_check']['answer'];

			return $answer instanceof \Closure ? $answer() : $answer;
		}
		$ran = array();
		foreach ( $GLOBALS['ran_booster_admin_view_filters'][ $hook ] ?? array() as $callback ) {
			$ran[] = $callback;
			$value = $callback( $value, ...$arguments );
		}
		foreach ( $GLOBALS['ran_booster_documentation_test_filters'][ $hook ] ?? array() as $callback ) {
			if ( in_array( $callback, $ran, true ) ) {
				continue;
			}
			$ran[] = $callback;
			$value = $callback( $value, ...$arguments );
		}

		return $value;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function do_action( string $hook, mixed ...$arguments ): void {
		foreach ( $GLOBALS['ran_booster_admin_view_actions'][ $hook ] ?? array() as $callback ) {
			$callback( ...$arguments );
		}
	}
}

if ( ! function_exists( 'has_action' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function has_action( string $hook ): bool {
		return array() !== ( $GLOBALS['ran_booster_admin_view_actions'][ $hook ] ?? array() );
	}
}

if ( ! function_exists( 'wp_add_inline_style' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_add_inline_style( string $handle, string $css ): bool {
		$GLOBALS['ran_booster_repository_admin_inline_styles'][ $handle ][] = $css;

		return true;
	}
}

if ( ! function_exists( 'wp_send_json_error' ) ) {
	/**
	 * @param array<string, mixed> $data
	 * @return array{success: false, data: array<string, mixed>, status: int|null}
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_send_json_error( array $data, ?int $status_code = null ): array {
		return array(
			'success' => false,
			'data'    => $data,
			'status'  => $status_code,
		);
	}
}

if ( ! function_exists( 'wp_send_json_success' ) ) {
	/**
	 * @param array<string, mixed> $data
	 * @return array{success: true, data: array<string, mixed>}
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_send_json_success( array $data ): array {
		return array(
			'success' => true,
			'data'    => $data,
		);
	}
}

if ( ! function_exists( 'get_plugins' ) ) {
	/** @return array<string, array<string, mixed>> */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_plugins(): array {
		return $GLOBALS['ran_booster_plugin_repository_test_plugins'] ?? array();
	}
}

if ( ! function_exists( 'is_plugin_active' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function is_plugin_active( string $plugin ): bool {
		return in_array( $plugin, $GLOBALS['ran_booster_bulk_active_plugins'] ?? array(), true );
	}
}

if ( ! function_exists( 'activate_plugin' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function activate_plugin( string $plugin, string $redirect = '' ): mixed {
		$GLOBALS['ran_booster_bulk_activation_redirects'][ $plugin ] = $redirect;
		$result = $GLOBALS['ran_booster_bulk_activation_results'][ $plugin ] ?? null;
		if ( $result instanceof \Throwable ) {
			throw $result;
		}
		if ( is_wp_error( $result ) ) {
			if ( in_array( $plugin, $GLOBALS['ran_booster_bulk_activation_errors_with_active_state'] ?? array(), true ) ) {
				$GLOBALS['ran_booster_bulk_active_plugins'][] = $plugin;
			}

			return $result;
		}

		$GLOBALS['ran_booster_bulk_active_plugins'][] = $plugin;
		$GLOBALS['ran_booster_bulk_active_plugins']   = array_values(
			array_unique( $GLOBALS['ran_booster_bulk_active_plugins'] )
		);

		return null;
	}
}

if ( ! function_exists( 'deactivate_plugins' ) ) {
	/** @param string|array<array-key, string> $plugins */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function deactivate_plugins( string|array $plugins, bool $silent = false, ?bool $network_wide = null ): void {
		unset( $silent, $network_wide );
		foreach ( (array) $plugins as $plugin ) {
			if ( in_array( $plugin, $GLOBALS['ran_booster_bulk_deactivation_failures'] ?? array(), true ) ) {
				continue;
			}
			$GLOBALS['ran_booster_bulk_active_plugins'] = array_values(
				array_diff( $GLOBALS['ran_booster_bulk_active_plugins'] ?? array(), array( $plugin ) )
			);
		}
	}
}

if ( ! function_exists( 'wp_clean_plugins_cache' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_clean_plugins_cache( bool $clear_update_cache = true ): void {
		$GLOBALS['ran_booster_return_clean_calls'][] = array( 'plugin', $clear_update_cache );
		if ( isset( $GLOBALS['ran_booster_prospective_cache_cleaned'] ) && is_callable( $GLOBALS['ran_booster_prospective_cache_cleaned'] ) ) {
			( $GLOBALS['ran_booster_prospective_cache_cleaned'] )( 'plugin', $clear_update_cache );
		}
	}
}

if ( ! function_exists( 'wp_clean_themes_cache' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_clean_themes_cache( bool $clear_update_cache = true ): void {
		$GLOBALS['ran_booster_return_clean_calls'][] = array( 'theme', $clear_update_cache );
		if ( isset( $GLOBALS['ran_booster_prospective_cache_cleaned'] ) && is_callable( $GLOBALS['ran_booster_prospective_cache_cleaned'] ) ) {
			( $GLOBALS['ran_booster_prospective_cache_cleaned'] )( 'theme', $clear_update_cache );
		}
	}
}

if ( ! function_exists( 'wp_get_themes' ) ) {
	/** @return array<string, \WP_Theme> */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_get_themes(): array {
		return $GLOBALS['ran_booster_theme_repository_test_installed'] ?? array();
	}
}

if ( ! function_exists( 'wp_get_theme' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_get_theme( string $stylesheet = '' ): object {
		$GLOBALS['ran_booster_theme_repository_test_reads'][] = $stylesheet;
		foreach ( $GLOBALS['ran_booster_theme_repository_test_installed'] ?? array() as $folder => $unused ) {
			if ( ! isset( $GLOBALS['ran_booster_theme_repository_test_themes'][ $stylesheet ] ) && 0 === strcasecmp( (string) $folder, $stylesheet ) ) {
				require_once __DIR__ . '/WpThemeStub.php';
				return new \WP_Theme( $stylesheet );
			}
		}

		return $GLOBALS['ran_booster_theme_repository_test_themes'][ $stylesheet ]
			?? new class() {
				public function exists(): bool {
					return false;
				}

				public function errors(): false {
					return false;
				}
			};
	}
}

if ( ! function_exists( 'get_theme_root' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_theme_root( string $stylesheet_or_template = '' ): string {
		if ( is_array( $GLOBALS['ran_booster_credential_usage_theme_roots'] ?? null ) ) {
			return (string) ( $GLOBALS['ran_booster_credential_usage_theme_roots'][ $stylesheet_or_template ]
				?? $GLOBALS['ran_booster_credential_usage_theme_roots']['']
				?? '' );
		}

		return sys_get_temp_dir() . '/ran-booster-coordinator-themes';
	}
}

if ( ! function_exists( 'get_stylesheet' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_stylesheet(): string {
		return (string) ( $GLOBALS['ran_booster_theme_parity_active_stylesheet'] ?? '' );
	}
}

if ( ! function_exists( 'get_template' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_template(): string {
		return (string) ( $GLOBALS['ran_booster_theme_parity_active_template'] ?? '' );
	}
}

if ( ! function_exists( 'get_file_data' ) ) {
	/**
	 * @param array<string, string> $default_headers
	 * @return array<string, string>
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_file_data( string $file, array $default_headers, string $context = '' ): array {
		unset( $context );
		if ( is_array( $GLOBALS['ran_booster_test_file_data_calls'] ?? null ) ) {
			$GLOBALS['ran_booster_test_file_data_calls'][] = $file;
		}
		if ( array_key_exists( 'ran_booster_admin_view_plugin_headers', $GLOBALS ) ) {
			return array_intersect_key( $GLOBALS['ran_booster_admin_view_plugin_headers'], $default_headers );
		}
		if ( str_starts_with( $file, sys_get_temp_dir() ) && is_file( $file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test stub reads a per-process temp fixture header.
			$contents = file_get_contents( $file, false, null, 0, 8192 );
			if ( is_string( $contents ) ) {
				$parsed = array();
				foreach ( $default_headers as $field => $regex ) {
					$parsed[ $field ] = 1 === preg_match( '/^[ \t\/*#@]*' . preg_quote( $regex, '/' ) . ':(.*)$/mi', $contents, $match )
						? trim( $match[1] )
						: '';
				}

				return $parsed;
			}
		}

		$headers = array(
			'author'     => 'Rockets Are Nostalgic',
			'author_uri' => 'https://github.com/RocketsAreNostalgic',
		);

		return array_intersect_key( $headers, $default_headers );
	}
}

if ( ! function_exists( 'wp_get_scheduled_event' ) ) {
	/** @param array<array-key, mixed> $arguments */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_get_scheduled_event( string $hook, array $arguments = array() ): object|false {
		return \RAN\Tests\Deployment\WordPressWorkerWakeupCron::next( $hook, $arguments );
	}
}

if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	/** @param array<array-key, mixed> $arguments */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_schedule_single_event( int $timestamp, string $hook, array $arguments = array() ): bool {
		return \RAN\Tests\Deployment\WordPressWorkerWakeupCron::schedule( $timestamp, $hook, $arguments );
	}
}

if ( ! function_exists( 'wp_unschedule_event' ) ) {
	/** @param array<array-key, mixed> $arguments */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_unschedule_event( int $timestamp, string $hook, array $arguments = array() ): bool {
		return \RAN\Tests\Deployment\WordPressWorkerWakeupCron::unschedule( $timestamp, $hook, $arguments );
	}
}

if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_clear_scheduled_hook( string $hook ): int|false {
		return \RAN\Tests\Deployment\WordPressWorkerWakeupCron::clear( $hook );
	}
}

if ( ! function_exists( 'get_temp_dir' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function get_temp_dir(): string {
		return rtrim( sys_get_temp_dir(), '/\\' ) . '/';
	}
}

if ( ! function_exists( 'trailingslashit' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function trailingslashit( string $value ): string {
		return rtrim( $value, '/\\' ) . '/';
	}
}

if ( ! function_exists( 'maybe_serialize' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function maybe_serialize( mixed $data ): mixed {
		if ( is_array( $data ) || is_object( $data ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Test shim models WordPress maybe_serialize().
			return serialize( $data );
		}

		return $data;
	}
}

if ( ! function_exists( 'dbDelta' ) ) {
	/**
	 * @param string $sql
	 * @return array{}
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid -- Exact WordPress dbDelta function signature is replaced by this test double.
	function dbDelta( $sql ) {
		global $wpdb;

		if ( is_object( $wpdb ) ) {
			if ( property_exists( $wpdb, 'schemas' ) && is_array( $wpdb->schemas ) ) {
				$wpdb->schemas[] = (string) $sql;
			}
			if ( method_exists( $wpdb, 'install_schema' ) ) {
				$wpdb->install_schema( (string) $sql );
			}
		}

		return array();
	}
}
