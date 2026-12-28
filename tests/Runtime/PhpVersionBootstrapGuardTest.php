<?php
/**
 * Regression checks for the early PHP 8.3 bootstrap guard in ran-booster.php.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Runtime;

use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;

/**
 * Verifies the PHP 8.3 version guard precedes autoloading and renders unsupported-PHP notices safely across capability and `wp_admin_notice` states.
 */
final class PhpVersionBootstrapGuardTest extends TestCase {

	public function test_php_guard_precedes_autoload_and_api_version_markers(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local bootstrap ordering without loading WordPress.
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/ran-booster.php' );
		self::assertIsString( $source );
		$guard = strpos( $source, "version_compare( PHP_VERSION, '8.3.0', '<' )" );
		self::assertIsInt( $guard );
		self::assertLessThan( strpos( $source, "require __DIR__ . '/autoload.php';" ), $guard );
		self::assertLessThan( strpos( $source, 'RAN_BOOSTER_PROVIDER_API_VERSION' ), $guard );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_unsupported_php_notice_renders_fallback_wp_admin_notice_and_capability_gate(): void {
		self::assertFalse( defined( 'WPINC' ) );
		self::assertFalse( defined( 'ABSPATH' ) );
		self::assertFalse( function_exists( 'wp_admin_notice' ) );
		self::assertFalse( function_exists( 'ran_booster_render_unsupported_php_notice' ) );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress entry constants.
		define( 'WPINC', 'wp-includes' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress entry constants.
		define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated process supplies minimal WordPress shims to control wp_admin_notice presence.
		eval( 'function is_multisite(): bool { return true; } function add_action( string $h, callable $c ): bool { unset( $h, $c ); return true; } function register_activation_hook( string $f, callable $c ): void { unset( $f, $c ); } function register_deactivation_hook( string $f, callable $c ): void { unset( $f, $c ); } function current_user_can( string $cap ): bool { return "activate_plugins" === $cap && (bool) ( $GLOBALS["ran_booster_php_guard_can_activate"] ?? false ); } function __( string $t ): string { return $t; } function esc_html( string $t ): string { return htmlspecialchars( $t, ENT_QUOTES, "UTF-8" ); }' );
		require dirname( __DIR__, 2 ) . '/ran-booster.php';

		$render = static function ( bool $can_activate ): string {
			$GLOBALS['ran_booster_php_guard_can_activate'] = $can_activate;
			ob_start();
			// @phpstan-ignore function.notFound (Defined by ran-booster.php loaded directly above in this isolated process.)
			ran_booster_render_unsupported_php_notice();
			return (string) ob_get_clean();
		};

		// Phase 1: fallback notice and capability gate before wp_admin_notice() is defined.
		self::assertFalse( function_exists( 'wp_admin_notice' ) );
		$fallback = $render( true );
		self::assertStringContainsString( 'PHP 8.3', $fallback );
		self::assertStringContainsString( 'notice-error', $fallback );
		self::assertSame( '', $render( false ) );

		// Phase 2: WordPress Core wp_admin_notice() path and capability gate.
		require_once dirname( __DIR__ ) . '/Support/AdminNoticeWordPressFunctions.php';
		self::assertTrue( function_exists( 'wp_admin_notice' ) );
		$wp_notice = $render( true );
		self::assertStringContainsString( 'PHP 8.3', $wp_notice );
		self::assertStringContainsString( 'notice-error', $wp_notice );
		self::assertSame( '', $render( false ) );
	}
}
