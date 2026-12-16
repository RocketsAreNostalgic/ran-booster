<?php
/**
 * Regression checks for the early PHP 8.3 bootstrap guard in ran-booster.php.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Runtime;

use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunTestsInSeparateProcesses};
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class PhpVersionBootstrapGuardTest extends TestCase {

	/** @return iterable<string, array{bool, bool, bool}> */
	public static function notice_cases(): iterable {
		yield 'wp_admin_notice' => array( true, true, true );
		yield 'fallback' => array( true, false, true );
		yield 'denied' => array( false, true, false );
	}

	#[DataProvider( 'notice_cases' )]
	public function test_php_guard_precedes_autoload_and_renders_notice_safely( bool $can_activate, bool $with_wp_notice, bool $expects_output ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local bootstrap ordering without loading WordPress.
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/ran-booster.php' );
		$guard  = strpos( $source, "version_compare( PHP_VERSION, '8.3.0', '<' )" );
		self::assertIsInt( $guard );
		self::assertLessThan( strpos( $source, "require __DIR__ . '/autoload.php';" ), $guard );
		self::assertLessThan( strpos( $source, 'RAN_BOOSTER_PROVIDER_API_VERSION' ), $guard );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress entry constants.
		define( 'WPINC', 'wp-includes' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress entry constants.
		define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
		$GLOBALS['ran_booster_php_guard_can_activate'] = $can_activate;
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated process supplies minimal WordPress shims to control wp_admin_notice presence.
		eval( 'function is_multisite(): bool { return true; } function add_action( string $h, callable $c ): bool { unset( $h, $c ); return true; } function register_activation_hook( string $f, callable $c ): void { unset( $f, $c ); } function register_deactivation_hook( string $f, callable $c ): void { unset( $f, $c ); } function current_user_can( string $cap ): bool { return "activate_plugins" === $cap && (bool) ( $GLOBALS["ran_booster_php_guard_can_activate"] ?? false ); } function __( string $t ): string { return $t; } function esc_html( string $t ): string { return htmlspecialchars( $t, ENT_QUOTES, "UTF-8" ); }' );
		if ( $with_wp_notice ) {
			require_once dirname( __DIR__ ) . '/Support/AdminNoticeWordPressFunctions.php';
		}
		require dirname( __DIR__, 2 ) . '/ran-booster.php';
		ob_start();
		// @phpstan-ignore function.notFound (Defined by ran-booster.php loaded directly above in this isolated process.)
		ran_booster_render_unsupported_php_notice();
		$output = (string) ob_get_clean();
		self::assertSame( $with_wp_notice, function_exists( 'wp_admin_notice' ) );
		self::assertSame( $expects_output, str_contains( $output, 'PHP 8.3' ) && str_contains( $output, 'notice-error' ) );
	}
}
