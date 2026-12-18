<?php

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\CredentialSelfDestructPurger;
use RAN\Booster;
use RAN\Internal\CoreContainer;
use RuntimeException;

final class BoosterServiceCallbackTest extends TestCase {

	/** @return iterable<string, array{string}> */
	public static function invalid_services(): iterable {
		foreach ( array( 'null', 'scalar', 'missing', 'inaccessible' ) as $scenario ) {
			yield $scenario => array( $scenario );
		}
	}

	#[DataProvider( 'invalid_services' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_invalid_service_fails_lazily_when_its_hook_fires( string $scenario ): void {
		require dirname( __DIR__ ) . '/Support/BootstrapRuntimeWordPressFunctions.php';
		$service = match ( $scenario ) {
			'null' => null,
			'scalar' => 7,
			'missing' => new \stdClass(),
			default => new class() {
				protected function purge(): void {}
			},
		};
		$resolutions = 0;
		$container   = new CoreContainer();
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
		try {
			( $registered['callback'] )();
			self::fail( 'An invalid service callback was invoked.' );
		} catch ( LogicException $exception ) {
			self::assertSame( 'Core service does not provide a callable hook.', $exception->getMessage() );
		}
		self::assertSame( 1, $resolutions );
	}

	/** @return iterable<string, array{bool}> */
	public static function callable_services(): iterable {
		yield 'public method' => array( false );
		yield 'magic method' => array( true );
	}

	#[DataProvider( 'callable_services' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_callable_duck_service_resolves_lazily_once_and_retains_identity( bool $magic ): void {
		require dirname( __DIR__ ) . '/Support/BootstrapRuntimeWordPressFunctions.php';
		$service     = $magic ? new class() {
			public int $calls = 0;
			/** @param array<array-key, mixed> $arguments */
			public function __call( string $method, array $arguments ): void {
				TestCase::assertSame( 'purge', $method );
				TestCase::assertSame( array(), $arguments );
				++$this->calls;
			}
		} : new class() {
			public int $calls = 0;
			public function purge(): void {
				++$this->calls;
			}
		};
		$container   = new CoreContainer();
		$resolutions = 0;
		$container->bind(
			CredentialSelfDestructPurger::class,
			static function () use ( $service, &$resolutions ): object {
				++$resolutions;
				return $service;
			}
		);
		$dispatcher_resolutions = 0;
		$container->bind(
			'RAN\Dispatcher',
			static function () use ( &$dispatcher_resolutions ): never {
				++$dispatcher_resolutions;
				throw new RuntimeException( 'Dispatcher must not resolve during init().' );
			}
		);
		( new Booster( $container ) )->init();
		self::assertSame( 0, $resolutions );
		self::assertSame( 0, $dispatcher_resolutions );
		$registered = $GLOBALS['ran_booster_bootstrap_actions'][0];
		self::assertSame( 'admin_init', $registered['hook'] );
		self::assertSame( 1, $registered['priority'] );
		self::assertSame( 1, $registered['acceptedArgs'] );
		self::assertIsCallable( $registered['callback'] );
		( $registered['callback'] )();
		( $registered['callback'] )();
		self::assertSame( 1, $resolutions );
		self::assertSame( 2, $service->calls );
		self::assertSame( 0, $dispatcher_resolutions );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_frontend_request_skips_admin_hooks_and_preserves_webhook_and_cron_hooks(): void {
		require dirname( __DIR__ ) . '/Support/BootstrapRuntimeWordPressFunctions.php';
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated process supplies exact front-end WordPress context predicates.
		eval( 'function is_admin(): bool { return false; } function wp_doing_ajax(): bool { return false; }' );

		$container = new CoreContainer();
		$forbidden = static fn (): never => throw new RuntimeException( 'Admin service must not resolve on a front-end request.' );
		foreach ( array(
			\RAN\Dashboard::class,
			\RAN\Dispatcher::class,
			CredentialSelfDestructPurger::class,
			\RAN\Admin\PackageAdminController::class,
			\RAN\Admin\DeploymentAdminPresenter::class,
			\RAN\Admin\ManagedPluginFailureRows::class,
		) as $admin_service ) {
			$container->bind( $admin_service, $forbidden );
		}

		( new Booster( $container ) )->init();

		$hooks = array_column( $GLOBALS['ran_booster_bootstrap_actions'], 'hook' );
		self::assertSame(
			array(
				'wp_scheduled_delete',
				'wp_update_plugins',
				'activate_plugin',
				'rest_api_init',
				\RAN\Deployment\WordPressWorkerWakeup::HOOK,
			),
			$hooks
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_wp_cli_registers_lazy_admin_menu_and_enqueue_hooks_without_eager_resolution(): void {
		require dirname( __DIR__ ) . '/Support/BootstrapRuntimeWordPressFunctions.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WP-CLI's own runtime constant.
		define( 'WP_CLI', true );
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated process supplies exact non-admin WP-CLI predicates.
		eval( 'function is_admin(): bool { return false; } function wp_doing_ajax(): bool { return false; }' );

		$container = new CoreContainer();
		$forbidden = static fn (): never => throw new RuntimeException( 'WP-CLI init() must not eagerly resolve Dashboard or hooked controllers.' );
		foreach ( array(
			\RAN\Dashboard::class,
			\RAN\Dispatcher::class,
			CredentialSelfDestructPurger::class,
			\RAN\Admin\PackageAdminController::class,
			\RAN\Admin\DeploymentAdminPresenter::class,
		) as $admin_service ) {
			$container->bind( $admin_service, $forbidden );
		}

		$GLOBALS['ran_booster_bootstrap_multisite'] = false;
		( new Booster( $container ) )->init();

		$hooks = array_column( $GLOBALS['ran_booster_bootstrap_actions'], 'hook' );
		self::assertContains( 'admin_menu', $hooks );
		self::assertContains( 'admin_enqueue_scripts', $hooks );
		self::assertContains( 'admin_init', $hooks );
		self::assertContains( 'rest_api_init', $hooks );
	}
}
