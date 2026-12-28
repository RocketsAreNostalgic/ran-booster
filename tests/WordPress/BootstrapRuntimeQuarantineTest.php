<?php
/**
 * Isolated bootstrap tests verifying unsupported Multisite quarantine behavior.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Runtime\UnsupportedMultisiteBootstrap;

/** Verifies that converted Multisite boots only the recovery allowlist, lifecycle guards, and capability-gated notice. */
final class BootstrapRuntimeQuarantineTest extends TestCase {

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_converted_multisite_quarantine_allowlist_lifecycle_and_notice(): void {
		self::assertFalse( defined( 'WPINC' ) );
		self::assertFalse( defined( 'ABSPATH' ) );
		self::assertFalse( defined( 'RAN_BOOSTER_RUNTIME_MODE' ) );

		require dirname( __DIR__ ) . '/Support/BootstrapRuntimeWordPressFunctions.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'WPINC', 'wp-includes' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );

		$plugin_file = dirname( __DIR__, 2 ) . '/ran-booster.php';
		require $plugin_file;

		try {
			self::assert_recovery_allowlist_and_textdomain( $plugin_file );
			self::assert_unsupported_lifecycle( $plugin_file );
			self::assert_unsupported_notice_visibility( $plugin_file );
		} finally {
			foreach ( array_keys( $GLOBALS ) as $global_key ) {
				if ( is_string( $global_key ) && str_starts_with( $global_key, 'ran_booster_' ) ) {
					unset( $GLOBALS[ $global_key ] );
				}
			}
		}
	}

	private static function assert_recovery_allowlist_and_textdomain( string $plugin_file ): void {
		self::assertSame( 'multisite_unsupported', constant( 'RAN_BOOSTER_RUNTIME_MODE' ) );
		self::assertArrayHasKey( $plugin_file, $GLOBALS['ran_booster_activation_callbacks'] );
		self::assertArrayHasKey( $plugin_file, $GLOBALS['ran_booster_deactivation_callbacks'] );
		self::assertFalse( function_exists( 'ran_booster' ) );
		self::assertArrayNotHasKey( 'ran_booster_instance', $GLOBALS );

		$actions = $GLOBALS['ran_booster_bootstrap_actions'];
		self::assertCount( 2, $actions );
		self::assertSame( array( 'init', 'network_admin_notices' ), array_column( $actions, 'hook' ) );
		self::assertInstanceOf( UnsupportedMultisiteBootstrap::class, $actions[1]['callback'][0] );
		self::assertSame( 'render_notice', $actions[1]['callback'][1] );
		self::assertSame( array(), $GLOBALS['ran_booster_bootstrap_filters'] );
		self::assertSame( array(), $GLOBALS['ran_booster_fired_actions'] );

		$actions[0]['callback']();
		self::assertSame(
			array(
				array(
					'domain'     => 'ran-booster',
					'deprecated' => false,
					'path'       => dirname( plugin_basename( $plugin_file ) ) . '/languages',
				),
			),
			$GLOBALS['ran_booster_loaded_textdomains']
		);

		$action_hooks = array_column( $GLOBALS['ran_booster_bootstrap_actions'], 'hook' );
		$filter_hooks = array_column( $GLOBALS['ran_booster_bootstrap_filters'], 'hook' );
		foreach ( array( 'admin_init', 'admin_menu', 'network_admin_menu', 'rest_api_init', WordPressWorkerWakeup::HOOK ) as $prohibited_hook ) {
			self::assertNotContains( $prohibited_hook, $action_hooks );
		}
		self::assertSame(
			array(),
			array_values( array_filter( $action_hooks, static fn ( string $hook ): bool => str_starts_with( $hook, 'wp_ajax_' ) ) )
		);
		self::assertNotContains( 'http_request_args', $filter_hooks );
		self::assertSame( array(), $GLOBALS['ran_booster_fired_actions'] );
	}

	private static function assert_unsupported_lifecycle( string $plugin_file ): void {
		try {
			$GLOBALS['ran_booster_activation_callbacks'][ $plugin_file ]();
			self::fail( 'Unsupported Multisite activation must stop through wp_die().' );
		} catch ( \RuntimeException $failure ) {
			self::assertStringContainsString( 'does not support WordPress Multisite', $failure->getMessage() );
		}

		$GLOBALS['ran_booster_deactivation_callbacks'][ $plugin_file ]();
		self::assertSame(
			array(
				array(
					'hook'      => WordPressWorkerWakeup::HOOK,
					'arguments' => array(),
				),
			),
			$GLOBALS['ran_booster_cleared_cron_hooks']
		);
	}

	private static function assert_unsupported_notice_visibility( string $plugin_file ): void {
		$notice = $GLOBALS['ran_booster_bootstrap_actions'][1]['callback'];
		self::assertIsCallable( $notice );

		$GLOBALS['ran_booster_bootstrap_manage_network_plugins'] = false;
		self::assertSame( '', self::capture_output( $notice ) );

		$GLOBALS['ran_booster_bootstrap_manage_network_plugins'] = true;
		$output = self::capture_output(
			static function () use ( $notice ): void {
				$notice();
				$notice();
			}
		);

		foreach (
			array(
				'does not support WordPress Multisite',
				'does not intentionally change shared plugin or theme files',
				'Do not delete Booster tables',
				'may still be updated manually through WordPress Updates',
				'is-dismissible',
				plugin_dir_url( $plugin_file ) . 'views/multisite-recovery.html',
			) as $expected_fragment
		) {
			self::assertStringContainsString( $expected_fragment, $output );
		}
		self::assertSame( 1, substr_count( $output, 'data-ran-booster-unsupported-multisite-notice' ) );
		self::assertStringNotContainsString( 'ran-booster-plugins', $output );
	}

	private static function capture_output( callable $callback ): string {
		self::assertTrue( ob_start() );
		try {
			$callback();
		} catch ( \Throwable $failure ) {
			ob_end_clean();
			throw $failure;
		}

		$output = ob_get_clean();
		self::assertIsString( $output );

		return $output;
	}
}
