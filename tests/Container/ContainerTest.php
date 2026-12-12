<?php

declare(strict_types=1);

namespace RAN\Tests\Container;

use RAN\Internal\CoreContainer;
use RAN\Tests\RANBoosterTestCase;

final class ContainerTest extends RANBoosterTestCase {

	private CoreContainer $container;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->container = new CoreContainer();
	}

	public function test_factory_results_remain_arbitrary_values(): void {
		foreach ( array( null, false, 7, 'fixture', array( 'value' => 1 ) ) as $value ) {
			$this->container->bind( 'arbitrary', static fn (): mixed => $value );
			self::assertSame( $value, $this->container->make( 'arbitrary' ) );
		}
	}

	public function test_untyped_parameter_still_receives_null(): void {
		$result = $this->container->make( UntypedDependency::class );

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
		$this->container->make( UserRepository::class );
	}

	public function test_union_dependency_is_rejected_without_selecting_an_alternative(): void {
		$this->expectException( \Error::class );
		$this->expectExceptionMessage( 'Core container cannot resolve union or intersection constructor parameter types.' );
		$this->container->make( UnionDependency::class );
	}

	public function test_intersection_dependency_is_rejected_without_selecting_a_component(): void {
		$this->expectException( \Error::class );
		$this->expectExceptionMessage( 'Core container cannot resolve union or intersection constructor parameter types.' );
		$this->container->make( IntersectionDependency::class );
	}

	public function test_it_can_resolve_a_class_with_no_dependencies(): void {
		$db = $this->container->make( DB::class );

		$this->assertInstanceOf( DB::class, $db );
	}

	public function test_it_can_resolve_a_class_with_nested_dependencies(): void {
		$manager = $this->container->make( UserManager::class );

		$this->assertInstanceOf( UserManager::class, $manager );
	}

	public function test_it_can_bind_a_closure(): void {
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The container factory receives CoreContainer; this fixture deliberately constructs an independent DB instance.
		$closure = function ( CoreContainer $container ): DB {
			return new DB();
		};

		$this->container->bind( DB::class, $closure );

		$db = $this->container->make( DB::class );

		$this->assertInstanceOf( DB::class, $db );
	}

	public function test_it_can_bind_an_instance(): void {
		$db_instance = new DB();

		$this->container->bind( DB::class, $db_instance );

		$db = $this->container->make( DB::class );

		$this->assertSame( $db_instance, $db );
		$this->assertSame( $db, $this->container->make( DB::class ) );
	}

	public function test_shared_factory_binding_is_memoized_including_null_and_invalidated_on_rebind(): void {
		$calls = 0;
		$this->container->bind(
			DB::class,
			static function () use ( &$calls ): DB {
				++$calls;

				return new DB();
			},
			shared: true
		);

		$first  = $this->container->make( DB::class );
		$second = $this->container->make( DB::class );
		self::assertSame( $first, $second );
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

		$replacement = new DB();
		$this->container->bind( DB::class, static fn (): DB => $replacement, shared: true );
		self::assertSame( $replacement, $this->container->make( DB::class ) );
	}

	public function test_unshared_factories_and_unbound_classes_remain_fresh(): void {
		$calls = 0;
		$this->container->bind(
			DB::class,
			static function () use ( &$calls ): DB {
				++$calls;

				return new DB();
			}
		);

		self::assertNotSame( $this->container->make( DB::class ), $this->container->make( DB::class ) );
		self::assertSame( 2, $calls );
		self::assertNotSame( $this->container->make( EntityMapper::class ), $this->container->make( EntityMapper::class ) );
	}

	public function test_dashboard_and_dispatcher_share_request_scoped_controllers(): void {
		$container          = new CoreContainer();
		$booster            = new \RAN\Booster( $container );
		$database           = $this->createStub( \RAN\Storage\Database::class );
		$plugins            = $this->createStub( \RAN\Storage\PluginRepository::class );
		$themes             = $this->createStub( \RAN\Storage\ThemeRepository::class );
		$providers          = new \RAN\RepositoryProvider\ProviderRegistry();
		$secrets            = new \RAN\Secrets\SecretsFile( path: '' );
		$credential_usage   = new \RAN\Storage\CredentialUsageReader( null, 'wp_ran_booster_packages', $database );
		$public_profiles    = new \RAN\Admin\PublicRepositoryLookupProfileStore();
		$expiry_obs         = new \RAN\Admin\CredentialExpiryObservationStore();
		$updater_lock       = new \RAN\WordPress\WordPressUpdaterLock();
		$attempts           = new \RAN\Deployment\DeploymentAttemptRepository( new \stdClass(), 'wp_ran_booster_deployment_attempts', database_lifecycle: $database );
		$activity           = new \RAN\Activity\ActivityStore( new \stdClass(), 'wp_ran_booster_activity' );
		$monitor            = new \RAN\Admin\BackgroundDeploymentFailureMonitor( $activity, $plugins, $themes, $providers );
		$tab_links          = new \RAN\Admin\ProviderTabLinks( static fn (): \RAN\Admin\AdminTabRegistry => new \RAN\Admin\AdminTabRegistry( $providers ) );
		$coordinator        = new \RAN\Deployment\DeploymentCoordinator(
			$attempts,
			$plugins,
			$themes,
			$providers,
			new \RAN\Deployment\WordPressWorkerWakeup( $attempts ),
			'/tmp/.maintenance',
			$updater_lock
		);
		$removals           = new \RAN\PackageRemoval\PackageRemovalService(
			$plugins,
			$themes,
			new \RAN\PackageRemoval\WordPressPackageRemovalGateway(),
			$attempts,
			$updater_lock
		);
		$package_operations = new \RAN\PackageOperationService(
			$plugins,
			$themes,
			$coordinator,
			$removals,
			$updater_lock
		);
		$provider_settings  = new \RAN\Admin\ProviderSettingsPresenter( $providers, $secrets, $credential_usage, $public_profiles, $expiry_obs );
		$troubleshooting    = new \RAN\Troubleshooting\TroubleshootingService(
			new \RAN\Troubleshooting\LocalTroubleshootingService( $secrets, $attempts, database: $database ),
			$providers
		);
		$request_resolver   = new \RAN\Admin\PackageRepositoryRequestResolver( $providers );
		$bulk_actions       = new \RAN\Admin\BulkPackageActionService( $plugins, $themes, $providers, $secrets, $coordinator, $updater_lock );
		$webhook_authority  = new \RAN\Admin\ManagedPackageWebhookAuthorityResolver( $plugins, $themes );
		$debug_capture      = new \RAN\Logging\TemporaryDebugCapture( null );
		$secrets_storage    = new \RAN\Secrets\SecretsStorageProvisioner( secrets: $secrets );
		$notice_preference  = new \RAN\Admin\NoticePreference();

		$container->bind( \RAN\Booster::class, $booster );
		$container->bind( \RAN\Storage\Database::class, $database );
		$container->bind( \RAN\Storage\PluginRepository::class, $plugins );
		$container->bind( \RAN\Storage\ThemeRepository::class, $themes );
		$container->bind( \RAN\RepositoryProvider\ProviderRegistry::class, $providers );
		$container->bind( \RAN\Secrets\SecretsFile::class, $secrets );
		$container->bind( \RAN\Storage\CredentialUsageReader::class, $credential_usage );
		$container->bind( \RAN\Admin\PublicRepositoryLookupProfileStore::class, $public_profiles );
		$container->bind( \RAN\Admin\CredentialExpiryObservationStore::class, $expiry_obs );
		$container->bind( \RAN\WordPress\WordPressUpdaterLock::class, $updater_lock );
		$container->bind( \RAN\Deployment\DeploymentAttemptRepository::class, $attempts );
		$container->bind( \RAN\Activity\ActivityStore::class, $activity );
		$container->bind( \RAN\Admin\BackgroundDeploymentFailureMonitor::class, $monitor );
		$container->bind( \RAN\Admin\ProviderTabLinks::class, $tab_links );
		$container->bind( \RAN\Deployment\DeploymentCoordinator::class, $coordinator );
		$container->bind( \RAN\PackageRemoval\PackageRemovalService::class, $removals );
		$container->bind( \RAN\PackageOperationService::class, $package_operations );
		$container->bind( \RAN\Admin\ProviderSettingsPresenter::class, $provider_settings );
		$container->bind( \RAN\Troubleshooting\TroubleshootingService::class, $troubleshooting );
		$container->bind( \RAN\Admin\PackageRepositoryRequestResolver::class, $request_resolver );
		$container->bind( \RAN\Admin\BulkPackageActionService::class, $bulk_actions );
		$container->bind( \RAN\Admin\ManagedPackageWebhookAuthorityResolver::class, $webhook_authority );
		$container->bind( \RAN\Logging\TemporaryDebugCapture::class, $debug_capture );
		$container->bind( \RAN\Secrets\SecretsStorageProvisioner::class, $secrets_storage );
		$container->bind( \RAN\Admin\NoticePreference::class, $notice_preference );
		$container->bind(
			\RAN\Admin\ProviderProfileAdminController::class,
			static fn ( CoreContainer $c ): \RAN\Admin\ProviderProfileAdminController => new \RAN\Admin\ProviderProfileAdminController(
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
			shared: true
		);
		$container->bind(
			\RAN\Admin\DeploymentAdminPresenter::class,
			static fn ( CoreContainer $c ): \RAN\Admin\DeploymentAdminPresenter => new \RAN\Admin\DeploymentAdminPresenter(
				$c->make( \RAN\Admin\BackgroundDeploymentFailureMonitor::class ),
				$c->make( \RAN\Deployment\DeploymentAttemptRepository::class ),
				$c->make( \RAN\Storage\PluginRepository::class ),
				$c->make( \RAN\Storage\ThemeRepository::class ),
				$c->make( \RAN\Activity\ActivityStore::class ),
				$c->make( \RAN\Admin\ProviderTabLinks::class )
			),
			shared: true
		);
		$container->bind(
			\RAN\Admin\PackageAdminController::class,
			static fn ( CoreContainer $c ): \RAN\Admin\PackageAdminController => new \RAN\Admin\PackageAdminController(
				$c->make( \RAN\PackageOperationService::class ),
				$c->make( \RAN\Admin\PackageRepositoryRequestResolver::class ),
				$c->make( \RAN\Storage\PluginRepository::class ),
				$c->make( \RAN\Storage\ThemeRepository::class ),
				$c->make( \RAN\RepositoryProvider\ProviderRegistry::class ),
				$c->make( \RAN\Admin\DeploymentAdminPresenter::class ),
				$c->make( \RAN\Admin\BulkPackageActionService::class ),
				$c->make( \RAN\PackageRemoval\PackageRemovalService::class ),
				$c->make( \RAN\Admin\PublicRepositoryLookupProfileStore::class )
			),
			shared: true
		);
		$container->bind(
			\RAN\Admin\DeploymentAdminController::class,
			static fn ( CoreContainer $c ): \RAN\Admin\DeploymentAdminController => new \RAN\Admin\DeploymentAdminController(
				$c->make( \RAN\Dashboard::class ),
				$c->make( \RAN\Deployment\DeploymentCoordinator::class ),
				$c->make( \RAN\Deployment\DeploymentAttemptRepository::class ),
				$c->make( \RAN\Admin\BackgroundDeploymentFailureMonitor::class ),
				$c->make( \RAN\Admin\NoticePreference::class ),
				$c->make( \RAN\WordPress\WordPressUpdaterLock::class )
			),
			shared: true
		);
		$container->bind(
			\RAN\Dashboard::class,
			static fn ( CoreContainer $c ): \RAN\Dashboard => new \RAN\Dashboard(
				$c->make( \RAN\Storage\Database::class ),
				$c->make( \RAN\Storage\PluginRepository::class ),
				$booster,
				$c->make( \RAN\Storage\ThemeRepository::class ),
				$c->make( \RAN\Admin\ProviderSettingsPresenter::class ),
				$c->make( \RAN\Troubleshooting\TroubleshootingService::class ),
				deployment_admin: $c->make( \RAN\Admin\DeploymentAdminPresenter::class ),
				package_admin: $c->make( \RAN\Admin\PackageAdminController::class )
			),
			shared: true
		);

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

// Fixtures:
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete dependency fixture stays beside the container reflection assertions.
class DB {

	// Class with no dependencies
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete dependency fixture stays beside the container reflection assertions.
class EntityMapper {

	// Class with no dependencies
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete dependency fixture stays beside the container reflection assertions.
interface UserRepository {

}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete dependency fixture stays beside the container reflection assertions.
class DBUserRepository {

	public function __construct( public DB $db, public EntityMapper $em ) {
		// Constructor stuff
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete dependency fixture stays beside the container reflection assertions.
class UserManager {

	public function __construct( public DBUserRepository $users ) {
		// Constructor stuff
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete dependency fixture stays beside the container reflection assertions.
class UntypedDependency {
	/** @param mixed $dependency Deliberately lacks a native type for the reflection failure test. */
	public function __construct( public $dependency ) {
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete dependency fixture stays beside the container reflection assertions.
class UnionDependency {
	public function __construct( public DB|EntityMapper $dependency ) {
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete dependency fixture stays beside the container reflection assertions.
class IntersectionDependency {
	public function __construct( public DB&UserRepository $dependency ) {
	}
}
