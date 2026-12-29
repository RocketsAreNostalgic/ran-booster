<?php
/**
 * Unit tests for CoreContainer bindings, autowiring, and request-scoped sharing.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Container;

use PHPUnit\Framework\Attributes\Before;
use RAN\Internal\CoreContainer;
use RAN\Tests\RANBoosterTestCase;

final class ContainerTest extends RANBoosterTestCase {

	private CoreContainer $container;

	#[Before]
	protected function set_up(): void {
		$this->container = new CoreContainer();
	}

	public function test_factory_results_remain_arbitrary_values(): void {
		foreach ( array( null, false, 7, 'fixture', array( 'value' => 1 ) ) as $value ) {
			$this->container->bind( 'arbitrary', static fn (): mixed => $value );
			self::assertSame( $value, $this->container->make( 'arbitrary' ) );
		}
	}

	public function test_untyped_parameter_still_receives_null(): void {
		$fixture = new class( null ) {
			/** @param mixed $dependency Deliberately lacks a native type for the reflection test. */
			public function __construct( public $dependency ) {
			}
		};
		$result  = $this->container->make( $fixture::class );

		self::assertInstanceOf( $fixture::class, $result );
		self::assertNull( $result->dependency );
	}

	public function test_missing_service_retains_reflection_failure(): void {
		$this->expectException( \ReflectionException::class );
		$this->expectExceptionMessage( 'The requested Core service class does not exist.' );
		$this->container->make( 'RAN\\MissingServiceForContainerTest' );
	}

	public function test_unbound_interface_retains_native_instantiation_failure(): void {
		$this->expectException( \Error::class );
		$this->expectExceptionMessage( 'Cannot instantiate interface' );
		$this->container->make( \Countable::class );
	}

	public function test_union_dependency_is_rejected_without_selecting_an_alternative(): void {
		$fixture = new class( new \stdClass() ) {
			public function __construct( public \stdClass|\EmptyIterator $dependency ) {
			}
		};

		$this->expectException( \Error::class );
		$this->expectExceptionMessage( 'Core container cannot resolve union or intersection constructor parameter types.' );
		$this->container->make( $fixture::class );
	}

	public function test_intersection_dependency_is_rejected_without_selecting_a_component(): void {
		$fixture = new class( new \ArrayIterator() ) {
			public function __construct( public \Countable&\Iterator $dependency ) {
			}
		};

		$this->expectException( \Error::class );
		$this->expectExceptionMessage( 'Core container cannot resolve union or intersection constructor parameter types.' );
		$this->container->make( $fixture::class );
	}

	public function test_it_can_resolve_a_class_with_no_dependencies(): void {
		self::assertInstanceOf( \stdClass::class, $this->container->make( \stdClass::class ) );
	}

	public function test_it_can_resolve_a_class_with_nested_dependencies(): void {
		$manager  = new class( new ContainerNestedDependencyFixture( new \stdClass(), new \EmptyIterator() ) ) {
			public function __construct( public ContainerNestedDependencyFixture $users ) {
			}
		};
		$resolved = $this->container->make( $manager::class );

		self::assertInstanceOf( $manager::class, $resolved );
		self::assertInstanceOf( ContainerNestedDependencyFixture::class, $resolved->users );
		self::assertInstanceOf( \stdClass::class, $resolved->users->first );
		self::assertInstanceOf( \EmptyIterator::class, $resolved->users->second );
	}

	public function test_it_can_bind_a_closure(): void {
		$received = null;
		$this->container->bind(
			\stdClass::class,
			static function ( CoreContainer $container ) use ( &$received ): \stdClass {
				$received = $container;

				return new \stdClass();
			}
		);

		self::assertInstanceOf( \stdClass::class, $this->container->make( \stdClass::class ) );
		self::assertSame( $this->container, $received );
	}

	public function test_it_can_bind_an_instance(): void {
		$instance = new \stdClass();
		$this->container->bind( \stdClass::class, $instance );

		$resolved = $this->container->make( \stdClass::class );
		self::assertSame( $instance, $resolved );
		self::assertSame( $resolved, $this->container->make( \stdClass::class ) );
	}

	public function test_shared_factory_binding_is_memoized_including_null_and_invalidated_on_rebind(): void {
		$calls = 0;
		$this->container->bind(
			\stdClass::class,
			static function () use ( &$calls ): \stdClass {
				++$calls;

				return new \stdClass();
			},
			shared: true
		);

		self::assertSame( $this->container->make( \stdClass::class ), $this->container->make( \stdClass::class ) );
		self::assertSame( 1, $calls );

		$null_calls = 0;
		$this->container->bind(
			'nullable',
			static function () use ( &$null_calls ): mixed {
				++$null_calls;

				return null;
			},
			shared: true
		);
		self::assertNull( $this->container->make( 'nullable' ) );
		self::assertNull( $this->container->make( 'nullable' ) );
		self::assertSame( 1, $null_calls );

		$replacement = new \stdClass();
		$this->container->bind( \stdClass::class, static fn (): \stdClass => $replacement, shared: true );
		self::assertSame( $replacement, $this->container->make( \stdClass::class ) );
	}

	public function test_unshared_factories_and_unbound_classes_remain_fresh(): void {
		$calls = 0;
		$this->container->bind(
			\stdClass::class,
			static function () use ( &$calls ): \stdClass {
				++$calls;

				return new \stdClass();
			}
		);

		self::assertNotSame( $this->container->make( \stdClass::class ), $this->container->make( \stdClass::class ) );
		self::assertSame( 2, $calls );
		self::assertNotSame( $this->container->make( \EmptyIterator::class ), $this->container->make( \EmptyIterator::class ) );
	}

	public function test_dashboard_and_dispatcher_share_request_scoped_controllers(): void {
		$container         = $this->container;
		$booster           = new \RAN\Booster( $container );
		$database          = $this->createStub( \RAN\Storage\Database::class );
		$plugins           = $this->createStub( \RAN\Storage\PluginRepository::class );
		$themes            = $this->createStub( \RAN\Storage\ThemeRepository::class );
		$providers         = new \RAN\RepositoryProvider\ProviderRegistry();
		$secrets           = new \RAN\Secrets\SecretsFile( path: '' );
		$credential_usage  = new \RAN\Storage\CredentialUsageReader( null, 'wp_ran_booster_packages', $database );
		$public_profiles   = new \RAN\Settings\PublicRepositoryLookupProfileStore();
		$expiry_obs        = new \RAN\Admin\CredentialExpiryObservationStore();
		$updater_lock      = new \RAN\WordPress\WordPressUpdaterLock();
		$attempts          = new \RAN\Deployment\DeploymentAttemptRepository( new \stdClass(), 'wp_ran_booster_deployment_attempts', database_lifecycle: $database );
		$activity          = new \RAN\Activity\ActivityStore( new \stdClass(), 'wp_ran_booster_activity' );
		$coordinator       = new \RAN\Deployment\DeploymentCoordinator( $attempts, $plugins, $themes, $providers, new \RAN\Deployment\WordPressWorkerWakeup( $attempts ), '/tmp/.maintenance', $updater_lock );
		$removals          = new \RAN\PackageRemoval\PackageRemovalService( $plugins, $themes, new \RAN\PackageRemoval\WordPressPackageRemovalGateway(), $attempts, $updater_lock );
		$webhook_authority = new \RAN\Admin\ManagedPackageWebhookAuthorityResolver( $plugins, $themes );
		$secrets_storage   = new \RAN\Secrets\SecretsStorageProvisioner( secrets: $secrets );

		$instances = array(
			\RAN\Booster::class                           => $booster,
			\RAN\Storage\Database::class                  => $database,
			\RAN\Storage\PluginRepository::class          => $plugins,
			\RAN\Storage\ThemeRepository::class           => $themes,
			\RAN\RepositoryProvider\ProviderRegistry::class => $providers,
			\RAN\Secrets\SecretsFile::class               => $secrets,
			\RAN\Storage\CredentialUsageReader::class     => $credential_usage,
			\RAN\Settings\PublicRepositoryLookupProfileStore::class => $public_profiles,
			\RAN\Admin\CredentialExpiryObservationStore::class => $expiry_obs,
			\RAN\WordPress\WordPressUpdaterLock::class    => $updater_lock,
			\RAN\Deployment\DeploymentAttemptRepository::class => $attempts,
			\RAN\Activity\ActivityStore::class            => $activity,
			\RAN\Admin\BackgroundDeploymentFailureMonitor::class => new \RAN\Admin\BackgroundDeploymentFailureMonitor( $activity, $plugins, $themes, $providers ),
			\RAN\Admin\ProviderTabLinks::class            => new \RAN\Admin\ProviderTabLinks( static fn (): \RAN\Admin\AdminTabRegistry => new \RAN\Admin\AdminTabRegistry( $providers ) ),
			\RAN\Deployment\DeploymentCoordinator::class  => $coordinator,
			\RAN\PackageRemoval\PackageRemovalService::class => $removals,
			\RAN\PackageOperationService::class           => new \RAN\PackageOperationService( $plugins, $themes, $coordinator, $removals, $updater_lock ),
			\RAN\Admin\ProviderSettingsPresenter::class   => new \RAN\Admin\ProviderSettingsPresenter( $providers, $secrets, $credential_usage, $public_profiles, $expiry_obs ),
			\RAN\Troubleshooting\TroubleshootingService::class => new \RAN\Troubleshooting\TroubleshootingService( new \RAN\Troubleshooting\LocalTroubleshootingService( $secrets, $attempts, database: $database ), $providers ),
			\RAN\PackageRepositoryRequestResolver::class  => new \RAN\PackageRepositoryRequestResolver( $providers ),
			\RAN\Admin\BulkPackageActionService::class    => new \RAN\Admin\BulkPackageActionService( $plugins, $themes, $providers, $secrets, $coordinator, $updater_lock ),
			\RAN\Admin\ManagedPackageWebhookAuthorityResolver::class => $webhook_authority,
			\RAN\Logging\TemporaryDebugCapture::class     => new \RAN\Logging\TemporaryDebugCapture( null ),
			\RAN\Secrets\SecretsStorageProvisioner::class => $secrets_storage,
			\RAN\Admin\NoticePreference::class            => new \RAN\Admin\NoticePreference(),
		);
		foreach ( $instances as $id => $instance ) {
			$container->bind( $id, $instance );
		}

		$shared_factories = array(
			\RAN\Admin\ProviderProfileAdminController::class => static fn ( CoreContainer $c ): \RAN\Admin\ProviderProfileAdminController => new \RAN\Admin\ProviderProfileAdminController(
				$c->make( \RAN\Dashboard::class ),
				$providers,
				$secrets,
				$webhook_authority,
				$updater_lock,
				$credential_usage,
				$public_profiles,
				$expiry_obs,
				activity: $activity,
				secrets_storage: $secrets_storage
			),
			\RAN\Admin\DeploymentAdminPresenter::class  => static fn ( CoreContainer $c ): \RAN\Admin\DeploymentAdminPresenter => new \RAN\Admin\DeploymentAdminPresenter(
				$c->make( \RAN\Admin\BackgroundDeploymentFailureMonitor::class ),
				$c->make( \RAN\Deployment\DeploymentAttemptRepository::class ),
				$c->make( \RAN\Storage\PluginRepository::class ),
				$c->make( \RAN\Storage\ThemeRepository::class ),
				$c->make( \RAN\Activity\ActivityStore::class ),
				$c->make( \RAN\Admin\ProviderTabLinks::class )
			),
			\RAN\Admin\PackageAdminController::class    => static fn ( CoreContainer $c ): \RAN\Admin\PackageAdminController => new \RAN\Admin\PackageAdminController(
				$c->make( \RAN\PackageOperationService::class ),
				$c->make( \RAN\PackageRepositoryRequestResolver::class ),
				$c->make( \RAN\Storage\PluginRepository::class ),
				$c->make( \RAN\Storage\ThemeRepository::class ),
				$c->make( \RAN\RepositoryProvider\ProviderRegistry::class ),
				$c->make( \RAN\Admin\DeploymentAdminPresenter::class ),
				$c->make( \RAN\Admin\BulkPackageActionService::class ),
				$c->make( \RAN\PackageRemoval\PackageRemovalService::class ),
				$c->make( \RAN\Settings\PublicRepositoryLookupProfileStore::class )
			),
			\RAN\Admin\DeploymentAdminController::class => static fn ( CoreContainer $c ): \RAN\Admin\DeploymentAdminController => new \RAN\Admin\DeploymentAdminController(
				$c->make( \RAN\Dashboard::class ),
				$c->make( \RAN\Deployment\DeploymentCoordinator::class ),
				$c->make( \RAN\Deployment\DeploymentAttemptRepository::class ),
				$c->make( \RAN\Admin\BackgroundDeploymentFailureMonitor::class ),
				$c->make( \RAN\Admin\NoticePreference::class ),
				$c->make( \RAN\WordPress\WordPressUpdaterLock::class )
			),
			\RAN\Dashboard::class                       => static fn ( CoreContainer $c ): \RAN\Dashboard => new \RAN\Dashboard(
				$c->make( \RAN\Storage\Database::class ),
				$c->make( \RAN\Storage\PluginRepository::class ),
				$booster,
				$c->make( \RAN\Storage\ThemeRepository::class ),
				$c->make( \RAN\Admin\ProviderSettingsPresenter::class ),
				$c->make( \RAN\Troubleshooting\TroubleshootingService::class ),
				deployment_admin: $c->make( \RAN\Admin\DeploymentAdminPresenter::class ),
				package_admin: $c->make( \RAN\Admin\PackageAdminController::class )
			),
		);
		foreach ( $shared_factories as $id => $factory ) {
			$container->bind( $id, $factory, shared: true );
		}

		$dashboard  = $container->make( \RAN\Dashboard::class );
		$dispatcher = $container->make( \RAN\Dispatcher::class );

		$dashboard_package_admin  = ( new \ReflectionProperty( \RAN\Dashboard::class, 'package_admin' ) )->getValue( $dashboard );
		$dispatcher_package_admin = ( new \ReflectionProperty( \RAN\Dispatcher::class, 'package_admin' ) )->getValue( $dispatcher );
		self::assertInstanceOf( \RAN\Admin\PackageAdminController::class, $dashboard_package_admin );
		self::assertSame( $dashboard_package_admin, $dispatcher_package_admin );
		self::assertSame( $dashboard_package_admin, $container->make( \RAN\Admin\PackageAdminController::class ) );

		$dashboard_deployments = ( new \ReflectionProperty( \RAN\Dashboard::class, 'deployment_admin' ) )->getValue( $dashboard );
		self::assertSame( $dashboard_deployments, $container->make( \RAN\Admin\DeploymentAdminPresenter::class ) );

		$dispatcher_deployments = ( new \ReflectionProperty( \RAN\Dispatcher::class, 'deployment_admin' ) )->getValue( $dispatcher );
		self::assertSame( $dispatcher_deployments, $container->make( \RAN\Admin\DeploymentAdminController::class ) );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Named middle-layer fixture required for 2-level nested constructor reflection.
final class ContainerNestedDependencyFixture {
	public function __construct( public \stdClass $first, public \EmptyIterator $second ) {
	}
}
