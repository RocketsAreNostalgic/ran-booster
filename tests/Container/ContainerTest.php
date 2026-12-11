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
		$container = new CoreContainer();
		$booster   = new \RAN\Booster( $container );
		$container->bind( \RAN\Booster::class, $booster );
		$container->bind( \RAN\Storage\Database::class, $this->createStub( \RAN\Storage\Database::class ) );
		$container->bind( \RAN\Storage\PluginRepository::class, $this->createStub( \RAN\Storage\PluginRepository::class ) );
		$container->bind( \RAN\Storage\ThemeRepository::class, $this->createStub( \RAN\Storage\ThemeRepository::class ) );
		$container->bind( \RAN\Admin\ProviderSettingsPresenter::class, ( new \ReflectionClass( \RAN\Admin\ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Troubleshooting\TroubleshootingService::class, ( new \ReflectionClass( \RAN\Troubleshooting\TroubleshootingService::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\AdminTabRegistry::class, ( new \ReflectionClass( \RAN\Admin\AdminTabRegistry::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\ProviderDocumentationPresenter::class, ( new \ReflectionClass( \RAN\Admin\ProviderDocumentationPresenter::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\PackageOperationService::class, ( new \ReflectionClass( \RAN\PackageOperationService::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Deployment\DeploymentAttemptRepository::class, ( new \ReflectionClass( \RAN\Deployment\DeploymentAttemptRepository::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Logging\TemporaryDebugCapture::class, ( new \ReflectionClass( \RAN\Logging\TemporaryDebugCapture::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Secrets\SecretsStorageProvisioner::class, ( new \ReflectionClass( \RAN\Secrets\SecretsStorageProvisioner::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\AdminAddOnRegistry::class, ( new \ReflectionClass( \RAN\Admin\AdminAddOnRegistry::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls::class, ( new \ReflectionClass( \RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\CoreSelfUpdateDevelopmentNotice::class, ( new \ReflectionClass( \RAN\Admin\CoreSelfUpdateDevelopmentNotice::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\PackageRemoval\PackageRemovalService::class, ( new \ReflectionClass( \RAN\PackageRemoval\PackageRemovalService::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Activity\ActivityStore::class, ( new \ReflectionClass( \RAN\Activity\ActivityStore::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Settings\GeneralPreferenceStore::class, ( new \ReflectionClass( \RAN\Settings\GeneralPreferenceStore::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\GitHubVisibility::class, ( new \ReflectionClass( \RAN\Admin\GitHubVisibility::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Troubleshooting\CoreSelfUpdateStatus::class, ( new \ReflectionClass( \RAN\Troubleshooting\CoreSelfUpdateStatus::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\CredentialExpiryNotice::class, ( new \ReflectionClass( \RAN\Admin\CredentialExpiryNotice::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\RepositoryProvider\ProviderRegistry::class, ( new \ReflectionClass( \RAN\RepositoryProvider\ProviderRegistry::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\WebhookManagement\WebhookReadiness::class, ( new \ReflectionClass( \RAN\Admin\WebhookManagement\WebhookReadiness::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\ReleaseManagement\ReleaseManagementControls::class, ( new \ReflectionClass( \RAN\Admin\ReleaseManagement\ReleaseManagementControls::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\RepositoryPickerController::class, ( new \ReflectionClass( \RAN\Admin\RepositoryPickerController::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\BackgroundDeploymentFailureMonitor::class, ( new \ReflectionClass( \RAN\Admin\BackgroundDeploymentFailureMonitor::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\ProviderTabLinks::class, ( new \ReflectionClass( \RAN\Admin\ProviderTabLinks::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\PackageRepositoryRequestResolver::class, ( new \ReflectionClass( \RAN\Admin\PackageRepositoryRequestResolver::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\BulkPackageActionService::class, ( new \ReflectionClass( \RAN\Admin\BulkPackageActionService::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\PublicRepositoryLookupProfileStore::class, ( new \ReflectionClass( \RAN\Admin\PublicRepositoryLookupProfileStore::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Secrets\SecretsFile::class, ( new \ReflectionClass( \RAN\Secrets\SecretsFile::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\ManagedPackageWebhookAuthorityResolver::class, ( new \ReflectionClass( \RAN\Admin\ManagedPackageWebhookAuthorityResolver::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\WordPress\WordPressUpdaterLock::class, ( new \ReflectionClass( \RAN\WordPress\WordPressUpdaterLock::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Deployment\DeploymentCoordinator::class, ( new \ReflectionClass( \RAN\Deployment\DeploymentCoordinator::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Storage\CredentialUsageReader::class, ( new \ReflectionClass( \RAN\Storage\CredentialUsageReader::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\CredentialExpiryObservationStore::class, ( new \ReflectionClass( \RAN\Admin\CredentialExpiryObservationStore::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\ProviderProfileAdminController::class, ( new \ReflectionClass( \RAN\Admin\ProviderProfileAdminController::class ) )->newInstanceWithoutConstructor() );
		$container->bind( \RAN\Admin\NoticePreference::class, ( new \ReflectionClass( \RAN\Admin\NoticePreference::class ) )->newInstanceWithoutConstructor() );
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
				$c->make( \RAN\Admin\PublicRepositoryLookupProfileStore::class ),
				$c->make( \RAN\Admin\RepositoryPickerController::class )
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
				$c->make( \RAN\Admin\AdminTabRegistry::class ),
				$c->make( \RAN\Admin\ProviderDocumentationPresenter::class ),
				$c->make( \RAN\PackageOperationService::class ),
				$c->make( \RAN\Deployment\DeploymentAttemptRepository::class ),
				$c->make( \RAN\Logging\TemporaryDebugCapture::class ),
				$c->make( \RAN\Secrets\SecretsStorageProvisioner::class ),
				$c->make( \RAN\Admin\AdminAddOnRegistry::class ),
				$c->make( \RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls::class ),
				$c->make( \RAN\Admin\CoreSelfUpdateDevelopmentNotice::class ),
				$c->make( \RAN\PackageRemoval\PackageRemovalService::class ),
				$c->make( \RAN\Activity\ActivityStore::class ),
				$c->make( \RAN\Settings\GeneralPreferenceStore::class ),
				$c->make( \RAN\Admin\GitHubVisibility::class ),
				$c->make( \RAN\Troubleshooting\CoreSelfUpdateStatus::class ),
				$c->make( \RAN\Admin\CredentialExpiryNotice::class ),
				$c->make( \RAN\RepositoryProvider\ProviderRegistry::class ),
				$c->make( \RAN\Admin\WebhookManagement\WebhookReadiness::class ),
				$c->make( \RAN\Admin\ReleaseManagement\ReleaseManagementControls::class ),
				$c->make( \RAN\Admin\RepositoryPickerController::class ),
				$c->make( \RAN\Admin\DeploymentAdminPresenter::class ),
				$c->make( \RAN\Admin\PackageAdminController::class )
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
