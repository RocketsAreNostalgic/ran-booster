<?php
/**
 * Lazy service-callback and request-context hook wiring tests for Booster::init().
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use LogicException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\CredentialSelfDestructPurger;
use RAN\Booster;
use RAN\Internal\CoreContainer;
use RAN\Tests\Support\AssertsExceptions;
use RuntimeException;

/** Verifies lazy service-callback resolution and request-context hook gating in Booster::init(). */
final class BoosterServiceCallbackTest extends TestCase {
	use AssertsExceptions;

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_default_bootstrap_defers_and_caches_service_callbacks(): void {
		require dirname( __DIR__ ) . '/Support/BootstrapRuntimeWordPressFunctions.php';
		self::assert_default_bootstrap_predicates();

		foreach ( array(
			'null'         => null,
			'scalar'       => 7,
			'missing'      => new \stdClass(),
			'inaccessible' => new class() {
				protected function purge(): void {}
			},
		) as $scenario => $service ) {
			$resolutions = 0;
			$registered  = self::boot_with_purger( $service, $resolutions );
			self::assert_throws(
				LogicException::class,
				static fn (): mixed => ( $registered['callback'] )(),
				"An invalid service callback was invoked ({$scenario}).",
				'Core service does not provide a callable hook.'
			);
			self::assertSame( 1, $resolutions, $scenario );
		}

		foreach ( array(
			'public method' => new class() {
				public int $calls = 0;
				public function purge(): void {
					++$this->calls;
				}
			},
			'magic method'  => new class() {
				public int $calls = 0;
				/** @param array<array-key, mixed> $arguments */
				public function __call( string $method, array $arguments ): void {
					TestCase::assertSame( 'purge', $method );
					TestCase::assertSame( array(), $arguments );
					++$this->calls;
				}
			},
		) as $label => $service ) {
			$resolutions            = 0;
			$dispatcher_resolutions = 0;
			$container              = new CoreContainer();
			$container->bind(
				'RAN\Dispatcher',
				static function () use ( &$dispatcher_resolutions ): never {
					++$dispatcher_resolutions;
					throw new RuntimeException( 'Dispatcher must not resolve during init().' );
				}
			);
			$registered = self::boot_with_purger( $service, $resolutions, $container );
			self::assertSame( 0, $dispatcher_resolutions, $label );
			self::assertSame( 1, $registered['acceptedArgs'], $label );
			self::assertIsCallable( $registered['callback'], $label );
			( $registered['callback'] )();
			( $registered['callback'] )();
			self::assertSame( 1, $resolutions, $label );
			self::assertSame( 2, $service->calls, $label );
			self::assertSame( 0, $dispatcher_resolutions, $label );
		}

		self::assert_default_bootstrap_predicates();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_non_admin_frontend_and_wp_cli_request_contexts(): void {
		require dirname( __DIR__ ) . '/Support/BootstrapRuntimeWordPressFunctions.php';
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated process supplies exact non-admin front-end and WP-CLI predicates.
		eval( 'function is_admin(): bool { return false; } function wp_doing_ajax(): bool { return false; }' );
		self::assertFalse( is_admin() );
		self::assertFalse( wp_doing_ajax() );
		self::assertFalse( defined( 'WP_CLI' ) );

		$forbid_admin = static function ( string $message ): CoreContainer {
			$container = new CoreContainer();
			$forbidden = static fn (): never => throw new RuntimeException( $message );
			foreach ( array(
				\RAN\Dashboard::class,
				\RAN\Dispatcher::class,
				CredentialSelfDestructPurger::class,
				\RAN\Admin\PackageAdminController::class,
				\RAN\Admin\DeploymentAdminPresenter::class,
				\RAN\Admin\ManagedPluginFailureRows::class,
			) as $service ) {
				$container->bind( $service, $forbidden );
			}
			return $container;
		};

		self::reset_bootstrap_globals();
		( new Booster( $forbid_admin( 'Admin service must not resolve on a front-end request.' ) ) )->init();
		self::assertSame(
			array( 'wp_scheduled_delete', 'wp_update_plugins', 'activate_plugin', 'rest_api_init', \RAN\Deployment\WordPressWorkerWakeup::HOOK ),
			array_column( $GLOBALS['ran_booster_bootstrap_actions'], 'hook' )
		);

		self::reset_bootstrap_globals();
		$GLOBALS['ran_booster_bootstrap_multisite'] = false;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WP-CLI's own runtime constant.
		define( 'WP_CLI', true );

		( new Booster( $forbid_admin( 'WP-CLI init() must not eagerly resolve Dashboard or hooked controllers.' ) ) )->init();
		$wp_cli_hooks = array_column( $GLOBALS['ran_booster_bootstrap_actions'], 'hook' );
		foreach ( array( 'admin_menu', 'admin_enqueue_scripts', 'admin_init', 'rest_api_init' ) as $hook ) {
			self::assertContains( $hook, $wp_cli_hooks );
		}
	}

	/** @return array{hook: string, callback: callable, priority: int, acceptedArgs: int} */
	private static function boot_with_purger( mixed $service, int &$resolutions, ?CoreContainer $container = null ): array {
		self::reset_bootstrap_globals();
		$container ??= new CoreContainer();
		$container->bind(
			CredentialSelfDestructPurger::class,
			static function () use ( $service, &$resolutions ): mixed {
				++$resolutions;
				return $service;
			}
		);
		( new Booster( $container ) )->init();
		self::assertSame( 0, $resolutions, 'init() must not eagerly resolve hooked services.' );
		$registered = $GLOBALS['ran_booster_bootstrap_actions'][0];
		self::assertSame( 'admin_init', $registered['hook'] );
		self::assertSame( 1, $registered['priority'] );
		return $registered;
	}

	private static function assert_default_bootstrap_predicates(): void {
		self::assertFalse( function_exists( 'is_admin' ) );
		self::assertFalse( function_exists( 'wp_doing_ajax' ) );
		self::assertFalse( defined( 'WP_CLI' ) );
	}

	private static function reset_bootstrap_globals(): void {
		$GLOBALS['ran_booster_bootstrap_actions'] = array();
		$GLOBALS['ran_booster_bootstrap_filters'] = array();
		unset( $GLOBALS['ran_booster_bootstrap_multisite'] );
	}
}
