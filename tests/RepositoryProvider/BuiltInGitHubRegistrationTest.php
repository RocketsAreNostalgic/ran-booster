<?php
/**
 * Integration tests for bundled GitHub provider registration, capabilities, and fixed-host compliance.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Activity\ActivityStore;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\PackageRepositoryRequestResolver;
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\WordPress\SwitchToReleasesCheckStore;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Booster;
use RAN\BoosterServiceProvider;
use RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls;
use RAN\Deployment\DeploymentPolicy;
use RAN\Extension\ExtensionMetadata;
use RAN\Internal\CoreContainer;
use RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader;
use RAN\ManagedRepository;
use RAN\PackageArtifactLimit;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\ProviderNavigationPlacement;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\CredentialValidator;
use RAN\BoosterGitHubProvider\V1\CredentialPolicy as GitHubCredentialPolicy;
use RAN\BoosterGitHubProvider\V1\Diagnostics as GitHubDiagnostics;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\BoosterGitHubProvider\V1\WebhookPolicy as GitHubWebhookPolicy;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderRegistrationContext;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\RepositoryBranchLister;
use RAN\RepositoryProvider\RepositoryBranchListRequest;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\Tests\Admin\ReleaseManagement\Support\PackageProjection;
use RAN\Tests\RepositoryProvider\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader;
use RAN\Tests\RepositoryProvider\Support\RepositoryResolverSecretsStub;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseAdapter;
use RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseSourceBridge;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\ManagedReleaseUpdaterRegistrar;
use RAN\WordPress\WordPressUpdaterLock;

require_once dirname( __DIR__ ) . '/Admin/Interaction/AdminInteractionWordPressFunctions.php';
require_once __DIR__ . '/Support/RepositoryResolverWordPressFunctions.php';

if ( ! defined( 'ABSPATH' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
	define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
}

final class BuiltInGitHubRegistrationTest extends TestCase {

	public function test_core_composition_preserves_fresh_services_shared_stores_and_late_dependencies(): void {
		$container = new CoreContainer();
		$runtime   = new Booster( $container );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core composition requires the WordPress table prefix.
		$GLOBALS['wpdb'] = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();
		( new BoosterServiceProvider() )->register( $container, $runtime, ( require dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php' ), $GLOBALS['wpdb']->basename );
		// Production seals the registry at plugins_loaded, before any consumer resolves.
		$container->make( ProviderRegistry::class )->seal();

		foreach ( array(
			\RAN\Admin\CredentialSelfDestructPurger::class,
			\RAN\Portability\ManagedPackageBlueprintExporter::class,
			\RAN\Portability\BlueprintReviewer::class,
			\RAN\Portability\BlueprintRepositoryVerifier::class,
			\RAN\Admin\PackageUpdateProgressController::class,
			\RAN\Deployment\WordPressWorkerWakeup::class,
			\RAN\Deployment\DeploymentWorker::class,
			\RAN\Admin\BulkPackageActionService::class,
			\RAN\Portability\PortabilityApplicationService::class,
			\RAN\Admin\PortabilityController::class,
		) as $type ) {
			$first = $container->make( $type );
			self::assertInstanceOf( $type, $first );
			self::assertNotSame( $first, $container->make( $type ), $type );
		}

		$registry = $container->make( ProviderRegistry::class );
		$secrets  = $container->make( SecretsFile::class );
		$container->bind( \RAN\Dashboard::class, $this->createStub( \RAN\Dashboard::class ) );
		$presenter = $container->make( \RAN\Admin\ProviderSettingsPresenter::class );
		$notice    = ( new \ReflectionProperty( $presenter, 'github_supplier' ) )->getValue( $presenter );
		self::assertInstanceOf( \RAN\Admin\GitHubSupplierNotice::class, $notice );
		self::assertSame( $registry, ( new \ReflectionProperty( $notice, 'providers' ) )->getValue( $notice ) );
		foreach ( array( $presenter, $container->make( \RAN\Admin\ProviderProfileAdminController::class ) ) as $consumer ) {
			self::assertSame( $secrets, ( new \ReflectionProperty( $consumer, 'secrets' ) )->getValue( $consumer ) );
		}
		self::assertTrue( $container->make( \RAN\Admin\AdminTabRegistry::class )->resolve( 'gh' )->is_provider() );
		$verifier = $container->make( \RAN\Portability\BlueprintRepositoryVerifier::class );
		self::assertSame( $secrets, ( new \ReflectionProperty( $verifier, 'secrets' ) )->getValue( $verifier ) );
		self::assertSame( $registry, ( new \ReflectionProperty( $verifier, 'providers' ) )->getValue( $verifier ) );
		$controller  = $container->make( \RAN\Admin\PortabilityController::class );
		$application = ( new \ReflectionProperty( $controller, 'application' ) )->getValue( $controller );
		self::assertInstanceOf( \RAN\Portability\PortabilityApplicationService::class, $application );
		$consumer_verifier = ( new \ReflectionProperty( $application, 'verifier' ) )->getValue( $application );
		self::assertInstanceOf( \RAN\Portability\BlueprintRepositoryVerifier::class, $consumer_verifier );

		$purger = $container->make( \RAN\Admin\CredentialSelfDestructPurger::class );
		self::assertInstanceOf( \RAN\Admin\CredentialSelfDestructPurger::class, $purger );
		$secrets_property = new \ReflectionProperty( $purger, 'secrets' );
		self::assertSame( $container->make( SecretsFile::class ), $secrets_property->getValue( $purger ) );
		$progress = $container->make( \RAN\Admin\PackageUpdateProgressController::class );
		$wakeup   = $container->make( \RAN\Deployment\WordPressWorkerWakeup::class );
		self::assertInstanceOf( \RAN\Admin\PackageUpdateProgressController::class, $progress );
		self::assertInstanceOf( \RAN\Deployment\WordPressWorkerWakeup::class, $wakeup );
		self::assertNotSame( ( new \ReflectionProperty( $progress, 'attempts' ) )->getValue( $progress ), ( new \ReflectionProperty( $wakeup, 'attempts' ) )->getValue( $wakeup ) );

		$replacement = new SecretsFile( '/unused/composition-test.php' );
		$container->bind( SecretsFile::class, $replacement );
		$changed = $container->make( \RAN\Admin\CredentialSelfDestructPurger::class );
		self::assertInstanceOf( \RAN\Admin\CredentialSelfDestructPurger::class, $changed );
		self::assertSame( $replacement, $secrets_property->getValue( $changed ) );
		self::assertNotSame( $replacement, $secrets_property->getValue( $purger ) );

		$resolved = array();
		foreach ( array( \RAN\Storage\PluginRepository::class, \RAN\Storage\ThemeRepository::class ) as $type ) {
			$container->bind(
				$type,
				static function () use ( $type, &$resolved ): never {
					$resolved[] = $type;
					throw new \RuntimeException( 'Composition dependency unavailable: ' . $type );
				}
			);
		}
		try {
			$container->make( \RAN\Portability\BlueprintReviewer::class );
			self::fail( 'A dependency construction failure must propagate.' );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( 'Composition dependency unavailable: ' . \RAN\Storage\PluginRepository::class, $failure->getMessage() );
			self::assertSame( array( \RAN\Storage\PluginRepository::class ), $resolved );
		}
	}

	public function test_activity_resolver_keeps_provider_repository_and_managed_subjects_distinct(): void {
		$container = new CoreContainer();
		$runtime   = new Booster( $container );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core composition requires the WordPress table prefix.
		$GLOBALS['wpdb'] = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();
		( new BoosterServiceProvider() )->register( $container, $runtime, ( require dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php' ), $GLOBALS['wpdb']->basename );
		$container->make( ProviderRegistry::class )->seal();
		$reporter = $container->make( ProviderRegistry::class )->activity_reporter( 'gh' );
		$capture  = ( new \ReflectionProperty( \RAN\Activity\BoundActivityReporter::class, 'capture' ) )->getValue( $reporter );
		self::assertInstanceOf( \Closure::class, $capture );
		$provider = $capture( new \RAN\Activity\ActivityRequest( 'gh.inspect' ) );
		self::assertSame( 'provider', $provider['subject_type'] );
		self::assertSame( 'gh', $provider['subject_identity'] );
		self::assertNull( $provider['adoption_token'] );
		$repository = new \RAN\RepositoryProvider\RepositoryReference( 'owner/example', '123', false, null );
		$unmanaged  = $capture( new \RAN\Activity\ActivityRequest( 'gh.inspect', $repository ) );
		self::assertSame( 'repository', $unmanaged['subject_type'] );
		self::assertSame( '123', $unmanaged['subject_identity'] );
		self::assertNull( $unmanaged['adoption_token'] );
		self::assertNull( $capture( new \RAN\Activity\ActivityRequest( 'gh.inspect', new \RAN\RepositoryProvider\RepositoryReference( 'owner/unresolved', null, false, null ) ) ) );

		$package = $this->createMock( \RAN\Plugin::class );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_provider_repository_id' )->willReturn( '123' );
		$plugins = $this->createMock( \RAN\Storage\PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->with( 'example/example.php' )->willReturn( $package );
		$container->bind( \RAN\Storage\PluginRepository::class, $plugins );
		$token = \RAN\AdoptionIdentity::create( 'gh', '123' );
		$package->method( 'get_adoption_token' )->willReturn( $token );
		$context  = array(
			'subject_type'     => 'plugin',
			'subject_identity' => 'example/example.php',
			'adoption_token'   => $token,
			'context'          => 'source-and-access',
			'purpose'          => 'branch.check',
			'provenance'       => 'core',
		);
		$evidence = $this->createMock( \RAN\Deployment\RepositoryBranchCheckEvidenceStore::class );
		$evidence->expects( self::once() )->method( 'activity_context' )->with( 'plugin', $package, 'branch.check' )->willReturn( $context );
		$container->bind( \RAN\Deployment\RepositoryBranchCheckEvidenceStore::class, $evidence );
		self::assertSame( $context, $capture( new \RAN\Activity\ActivityRequest( 'gh.inspect', $repository, 'plugin', 'example/example.php' ) ) );
		self::assertNull( $capture( new \RAN\Activity\ActivityRequest( 'gh.inspect', new \RAN\RepositoryProvider\RepositoryReference( 'owner/other', '124', false, null ), 'plugin', 'example/example.php' ) ) );
	}

	public function test_core_registers_the_bundled_git_hub_aggregate_without_reading_credentials(): void {
		$container = new CoreContainer();
		$runtime   = new Booster( $container );
		$wpdb      = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core composition requires the WordPress table prefix.
		$GLOBALS['wpdb'] = $wpdb;

		$updater = require dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';
		self::assertIsObject( $updater );
		( new BoosterServiceProvider() )->register( $container, $runtime, $updater, $wpdb->basename );
		self::assertSame( 0, $wpdb->site_key_reads, 'Registration must not read stored credentials or site keys.' );

		self::assertSame( array(), $container->make( ProviderRegistry::class )->all() );
		$registry = $container->make( ProviderRegistry::class );
		$registry->seal();
		self::assertSame( ProviderRegistry::GITHUB_BUNDLED, $registry->github_supplier() );
		$provider = $registry->get( 'gh' );
		$metadata = $provider->get_metadata();

		self::assertInstanceOf( GitHubProvider::class, $provider );
		self::assertInstanceOf( CredentialValidator::class, $provider );
		self::assertInstanceOf( RepositoryBrowser::class, $provider );
		self::assertInstanceOf( RepositoryBranchLister::class, $provider );
		self::assertInstanceOf( ProviderCredentialPolicySupplier::class, $provider );
		self::assertInstanceOf( WebhookNormalizer::class, $provider );
		self::assertInstanceOf( RepositoryWebhookLifecycle::class, $provider );
		self::assertInstanceOf( RepositoryReleaseSupport::class, $provider );
		self::assertSame( $provider, $registry->require_capability( 'gh', RepositoryBranchLister::class ) );
		self::assertSame( $provider, $registry->require_capability( 'gh', RepositoryReleaseSupport::class ) );
		self::assertSame( array( 'gh' ), $container->make( NativeProspectiveReleaseFacade::class )->one_shot_provider_codes( 'plugin' ) );
		self::assertSame( array( 'gh' ), $container->make( NativeProspectiveReleaseFacade::class )->one_shot_provider_codes( 'theme' ) );
		self::assertTrue( is_callable( array( $updater, 'releases' ) ) );
		$source = $updater->releases(
			'plugin',
			'owner/example',
			'123456',
			'github',
			'stable',
			null,
			PackageArtifactLimit::resolve()
		);
		self::assertIsObject( $source );
		self::assertInstanceOf( GitHubDiagnostics::class, $provider->get_provider_diagnostics() );
		self::assertInstanceOf( GitHubCredentialPolicy::class, $provider->get_credential_policy() );
		self::assertInstanceOf( GitHubWebhookPolicy::class, $provider->get_webhook_policy() );
		self::assertSame( 'gh', $metadata->code->value );
		self::assertSame( 'GitHub', $metadata->label );
		self::assertSame( 'https://github.com/', $metadata->repository_url_base );
		self::assertSame( ProviderNavigationPlacement::GIT_HOST, $metadata->admin?->navigation?->group );
		self::assertSame( 100, $metadata->admin->navigation->slot );
		self::assertSame(
			'https://docs.github.com/en/repositories/releasing-projects-on-github/managing-releases-in-a-repository',
			$metadata->admin->setup?->releases_documentation_url
		);
		self::assertInstanceOf( ExtensionMetadata::class, $metadata->extension );
		self::assertSame(
			ltrim( (string) \Composer\InstalledVersions::getPrettyVersion( 'rocketsarenostalgic/booster-github' ), 'v' ),
			$metadata->extension->version
		);
		self::assertSame( 0, $wpdb->site_key_reads, 'Sealing and inspecting the bundled GitHub provider must perform zero credential store lookups.' );

		// Positive control: a real credential lookup through the registered SecretsFile hits SiteKeyStore.
		self::assertNull( $container->make( \RAN\Secrets\SecretsFile::class )->credentials_for( 'gh' )->credential_material( 'cred-1' ) );
		self::assertGreaterThan( 0, $wpdb->site_key_reads, 'Positive control: credential material lookup must increment site_key_reads.' );
		self::assertSame( 'https://github.com/RocketsAreNostalgic/ran-booster-github', $metadata->extension->homepage_url );
		self::assertSame( 'https://github.com/RocketsAreNostalgic/ran-booster-github/issues', $metadata->extension->support_url );
		self::assertSame( 'GitHub', $metadata->extension->short_label );
		self::assertIsArray( $metadata->extension->icon_paths );
		self::assertNotSame( array(), $metadata->extension->icon_paths );
		self::assertSame( '0 0 16 16', $metadata->extension->icon_view_box );
		self::assertSame( '#24292f', $metadata->extension->primary_color );
		self::assertSame( '#57606a', $metadata->extension->secondary_color );

		$bridge                  = $container->make( ManagedReleaseSourceBridge::class );
		$artifact_limit_supplier = ( new \ReflectionProperty( ManagedReleaseSourceBridge::class, 'maximum_artifact_bytes' ) )->getValue( $bridge );
		self::assertInstanceOf( \Closure::class, $artifact_limit_supplier );
		self::assertSame( PackageArtifactLimit::resolve(), $artifact_limit_supplier() );

		$first_controls  = $container->make( RepositoryWebhookManagementControls::class );
		$second_controls = $container->make( RepositoryWebhookManagementControls::class );
		self::assertSame( $first_controls, $second_controls );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_core_supplies_configured_artifact_limit_to_bundled_git_hub(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$configured_limit = 67_108_864;
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', $configured_limit );

		$container = new CoreContainer();
		$runtime   = new Booster( $container );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core composition requires the WordPress table prefix.
		$GLOBALS['wpdb'] = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();

		( new BoosterServiceProvider() )->register( $container, $runtime, ( require dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php' ), $GLOBALS['wpdb']->basename );

		$container->make( ProviderRegistry::class )->seal();
		$bridge                  = $container->make( ManagedReleaseSourceBridge::class );
		$artifact_limit_supplier = ( new \ReflectionProperty( ManagedReleaseSourceBridge::class, 'maximum_artifact_bytes' ) )->getValue( $bridge );

		self::assertInstanceOf( \Closure::class, $artifact_limit_supplier );
		self::assertSame( $configured_limit, $artifact_limit_supplier() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_invalid_configured_artifact_limit_does_not_abort_core_registration(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', 512 );

		$container = new CoreContainer();
		$runtime   = new Booster( $container );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core composition requires the WordPress table prefix.
		$GLOBALS['wpdb'] = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();

		( new BoosterServiceProvider() )->register( $container, $runtime, ( require dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php' ), $GLOBALS['wpdb']->basename );

		$container->make( ProviderRegistry::class )->seal();
		$provider                = $container->make( ProviderRegistry::class )->get( 'gh' );
		$bridge                  = $container->make( ManagedReleaseSourceBridge::class );
		$artifact_limit_supplier = ( new \ReflectionProperty( ManagedReleaseSourceBridge::class, 'maximum_artifact_bytes' ) )->getValue( $bridge );

		self::assertInstanceOf( GitHubProvider::class, $provider );
		self::assertInstanceOf( \Closure::class, $artifact_limit_supplier );

		$this->expectException( \InvalidArgumentException::class );
		$artifact_limit_supplier();
	}

	public function test_bundled_git_hub_lists_branches_via_live_branch_lister_capability(): void {
		$provider   = GitHubProvider::create(
			new RepositoryResolverSecretsStub(),
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			static fn (): bool => true,
			static fn (): int => 52_428_800
		);
		$repository = new RepositoryReference( 'owner/example', '123456', false, null );
		self::assertInstanceOf( RepositoryBranchLister::class, $provider );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"id":123456,"full_name":"owner/example","private":false,"default_branch":"main"}',
				),
				array(
					'response' => array( 'code' => 200 ),
					'body'     => '[{"name":"main"},{"name":"release/beta"}]',
				),
			)
		);
		$result = $provider->list_branches( new RepositoryBranchListRequest( $repository ) );
		self::assertSame( array( 'main', 'release/beta' ), $result->branches );
		self::assertSame( 'main', $result->default_branch );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"id":999999,"full_name":"owner/example","private":false,"default_branch":"main"}',
				),
			)
		);
		try {
			$provider->list_branches( new RepositoryBranchListRequest( $repository ) );
			self::fail( 'Changed repository identity must fail branch listing.' );
		} catch ( ProviderRequestFailed $failure ) {
			self::assertSame( 409, $failure->getCode() );
			self::assertSame( 'repository_identity_changed', $failure->failure->reason );
		}
	}

	public function test_bundled_git_hub_complies_with_fixed_api_host_contract(): void {
		$github   = GitHubProvider::create(
			new RepositoryResolverSecretsStub(),
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			static fn (): bool => true,
			static fn (): int => 52_428_800
		);
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array(), $catalog );
		$registry->register( $github );

		$admin = $github->get_metadata()->admin;
		self::assertInstanceOf( ProviderAdminMetadata::class, $admin );
		foreach ( $admin->credential_kinds as $kind ) {
			self::assertSame( array(), $catalog->host_determining_fields( 'gh', $kind->code ) );
			foreach ( $kind->fields as $field ) {
				self::assertFalse( $field->host_determining );
			}
		}

		// Outbound API requests target the fixed GitHub API host with redirects disabled.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => '{"id":42,"full_name":"owner/repo","private":false,"default_branch":"main"}',
				),
			)
		);
		$github->resolve_repository( new RepositoryLookupRequest( 'owner/repo', null ) );
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
		self::assertCount( 1, $requests );
		self::assertStringStartsWith( 'https://api.github.com/', $requests[0]['url'] );
		self::assertSame( 0, $requests[0]['arguments']['redirection'] ?? null );

		// URL-form repository locators are rejected before any outbound HTTP request.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array() );
		try {
			$github->resolve_repository( new RepositoryLookupRequest( 'https://attacker.example/owner/repo', 'cred_1' ) );
			self::fail( 'Fixed-host GitHub provider must reject URL-form repository locators.' );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( 'Enter a valid GitHub repository in owner/repository form.', $failure->getMessage() );
			self::assertSame( array(), \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_bundled_git_hub_preserves_one_shot_assurance_type_mismatch_and_identity_changed(): void {
		define( 'RAN_BOOSTER_GITHUB_REAL_BROKER_TEST', true );
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once dirname( __DIR__ ) . '/Admin/ReleaseManagement/Support/ReleaseManagementWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
		require __DIR__ . '/GitHubExternalExtensionWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated broker activation and source guard require WordPress globals.
		$GLOBALS['wp_version'] = '6.8.0';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated source guard requires the WordPress table prefix.
		$GLOBALS['wpdb']                                 = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();
		$GLOBALS['ran_booster_test_temp_files']          = array();
		$GLOBALS['ran_booster_test_safe_http_requests']  = array();
		$GLOBALS['ran_booster_test_safe_http_responses'] = array();
		$GLOBALS['ran_booster_prospective_options']      = array();
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$updater = require dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';
		self::assertIsObject( $updater );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise the WordPress core after_setup_theme hook that activates the release-updater broker.
		do_action( 'after_setup_theme' );

		$provider = GitHubProvider::create(
			new RepositoryResolverSecretsStub(),
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			static fn (): bool => true,
			static fn (): int => 52_428_800
		);
		self::assertInstanceOf( GitHubProvider::class, $provider );
		$bridge = new ManagedReleaseSourceBridge(
			new ManagedReleaseUpdaterRegistrar( $updater ),
			static fn (): int => 52_428_800,
			static fn (): bool => true
		);

		$listed_zip  = $this->zip_bytes(
			'example/example.php',
			"<?php\n/*\n * Plugin Name: Example Plugin\n * Version: 1.2.3\n * Update URI: https://github.com/owner/example\n */\n"
		);
		$listed_sha  = hash( 'sha256', $listed_zip );
		$swapped_zip = $this->zip_bytes(
			'example/example.php',
			"<?php\n/*\n * Plugin Name: Example Plugin Swapped\n * Version: 1.2.3\n * Update URI: https://github.com/owner/example\n */\n"
		);
		$swapped_sha = hash( 'sha256', $swapped_zip );
		self::assertNotSame( $listed_sha, $swapped_sha );

		$theme_zip = $this->zip_bytes(
			'example/style.css',
			"/*\nTheme Name: Example Theme\nVersion: 1.2.3\nUpdate URI: https://github.com/owner/example\n*/\n"
		);
		$theme_sha = hash( 'sha256', $theme_zip );

		$registry     = new ProviderRegistry( array( $provider ) );
		$resolver     = new PackageRepositoryRequestResolver( $registry );
		$reader       = new ProspectiveReleaseCandidateReader( $resolver, $registry, $bridge );
		$install_call = 0;
		$executor     = $this->createStub( WordPressCorePackageExecutor::class );
		$executor->method( 'install_plugin' )->willReturnCallback(
			static function () use ( &$install_call ): never {
				++$install_call;
				throw new \RuntimeException( 'Installer must not run for a swapped release asset.' );
			}
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$lock = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'lock-1' );
		$lock->method( 'current_token' )->willReturn( 'lock-1' );
		$lock->method( 'release' )->willReturn( true );
		$source_guard_db = new class() {
			public string $last_error = '';

			public function prepare( string $query, mixed ...$arguments ): string {
				unset( $arguments );
				return $query;
			}

			/** @return list<object> */
			public function get_results( string $query ): array {
				unset( $query );
				return array();
			}
		};
		$facade          = new NativeProspectiveReleaseFacade(
			$resolver,
			$executor,
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$lock,
			$registry,
			can_manage: static fn (): bool => true,
			current_user_id: static fn (): int => 7,
			source_guard: new RepositorySourceGuard( $source_guard_db, $this->createStub( Database::class ) ),
			unresolved_attempt: static fn (): bool => false,
			destination_exists: static fn (): bool => false,
			release_bridge: $bridge
		);

		$repo_request = array(
			'provider'               => 'gh',
			'repository'             => 'owner/example',
			'provider_repository_id' => '123456',
		);
		$repo_json    = '{"id":123456,"full_name":"owner/example","private":false,"default_branch":"main"}';

		// 1. Real beta.27 + beta.33 listing emits publication_immutable (true|false), provenance_verified (null), and asset binding.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => $repo_json,
				),
			)
		);
		$GLOBALS['ran_booster_test_safe_http_responses'] = array(
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => sprintf(
					'[{"id":42,"tag_name":"v1.2.3","html_url":"https://github.com/owner/example/releases/tag/v1.2.3","draft":false,"prerelease":false,"published_at":"2026-12-10T00:00:00Z","immutable":false,"assets":[{"id":55,"name":"example.zip","state":"uploaded","size":%d,"digest":"sha256:%s","url":"https://api.github.com/repos/owner/example/releases/assets/55","browser_download_url":"https://github.com/owner/example/releases/download/v1.2.3/example.zip"}]},{"id":41,"tag_name":"v1.2.2","html_url":"https://github.com/owner/example/releases/tag/v1.2.2","draft":false,"prerelease":false,"published_at":"2026-12-01T00:00:00Z","immutable":true,"assets":[{"id":54,"name":"example.zip","state":"uploaded","size":%d,"digest":"sha256:%s","url":"https://api.github.com/repos/owner/example/releases/assets/54","browser_download_url":"https://github.com/owner/example/releases/download/v1.2.2/example.zip"}]}]',
					strlen( $listed_zip ),
					$listed_sha,
					strlen( $listed_zip ),
					$listed_sha
				),
			),
		);

		$controls = new ReleaseManagementControls(
			$this->createStub( NativeReleaseTrackingFacade::class ),
			$facade,
			array( $reader, 'read' )
		);
		$listed   = $controls->process_prospective_request(
			'list_candidates',
			array(
				'expected_type'   => 'plugin',
				'release_channel' => 'stable',
				'ran_booster'     => $repo_request,
				'_wpnonce'        => 'nonce-for-' . $facade->nonce_action( 'list_candidates', 'plugin' ),
			)
		);
		self::assertTrue( $listed['successful'], $listed['code'] );
		$candidates = $listed['data']['candidates'] ?? null;
		self::assertIsArray( $candidates );
		self::assertCount( 2, $candidates );
		self::assertIsArray( $candidates[0] );
		self::assertIsArray( $candidates[1] );
		self::assertSame( '42', $candidates[0]['release_id'] );
		self::assertSame( '55', $candidates[0]['artifact_identity'] );
		self::assertSame( $listed_sha, $candidates[0]['artifact_sha256'] );
		self::assertIsString( $candidates[0]['listing_proof'] ?? null );
		self::assertNotSame( '', $candidates[0]['listing_proof'] );
		self::assertFalse( $candidates[0]['publication_immutable'] );
		self::assertNull( $candidates[0]['provenance_verified'] );
		self::assertTrue( $candidates[1]['publication_immutable'] );
		self::assertNull( $candidates[1]['provenance_verified'] );

		// #890: Mutable listing triggers the non-immutable Automatic warning; immutable listing with null provenance does not.
		$mutable_warning = PackageStatusProjection::release_not_immutable_warning(
			PackageSource::RELEASE_ASSET,
			DeploymentPolicy::AUTOMATIC,
			$candidates[0]['publication_immutable'],
			$candidates[0]['provenance_verified'],
			$candidates[0]['version']
		);
		self::assertIsArray( $mutable_warning );
		self::assertSame( 'not_immutable', $mutable_warning['reason'] );
		self::assertNull(
			PackageStatusProjection::release_not_immutable_warning(
				PackageSource::RELEASE_ASSET,
				DeploymentPolicy::AUTOMATIC,
				$candidates[1]['publication_immutable'],
				$candidates[1]['provenance_verified'],
				$candidates[1]['version']
			)
		);

		// 2. #1434: Stripped listing proof or stripped artifact evidence fails closed with 0 downloads.
		$nonce = 'nonce-for-' . $facade->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL );
		$GLOBALS['ran_booster_test_safe_http_requests'] = array();
		$stripped                                       = $controls->process_prospective_request(
			'install_one_shot',
			array(
				'expected_type'                     => 'plugin',
				'ran_booster'                       => $repo_request + array( 'deployment_policy' => DeploymentPolicy::MANUAL->value ),
				'release_id'                        => '42',
				'release_tag'                       => 'v1.2.3',
				'release_channel'                   => 'stable',
				'release_listing_proof'             => $candidates[0]['listing_proof'],
				'ran_booster_release_install_nonce' => $nonce,
			)
		);
		self::assertFalse( $stripped['successful'] );
		self::assertSame( 'invalid_request', $stripped['code'] );
		self::assertSame( array(), $GLOBALS['ran_booster_test_safe_http_requests'] );

		// Swapping asset 55 -> 56 (different digest) under same release_id + tag refuses with release_changed, discards temp ZIP, never installs.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				array(
					'response' => array( 'code' => 200 ),
					'body'     => $repo_json,
				),
			)
		);
		$GLOBALS['ran_booster_test_safe_http_requests']  = array();
		$GLOBALS['ran_booster_test_temp_files']          = array();
		$GLOBALS['ran_booster_test_safe_http_responses'] = array(
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => $repo_json,
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => sprintf(
					'{"id":42,"tag_name":"v1.2.3","html_url":"https://github.com/owner/example/releases/tag/v1.2.3","draft":false,"prerelease":false,"published_at":"2026-12-10T00:00:00Z","immutable":false,"assets":[{"id":56,"name":"example.zip","state":"uploaded","size":%d,"digest":"sha256:%s","url":"https://api.github.com/repos/owner/example/releases/assets/56","browser_download_url":"https://github.com/owner/example/releases/download/v1.2.3/example.zip"}]}',
					strlen( $swapped_zip ),
					$swapped_sha
				),
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => str_repeat( 'b', 40 ),
			),
			array(
				'response'     => array( 'code' => 200 ),
				'headers'      => array(),
				'body'         => '',
				'stream_bytes' => $swapped_zip,
			),
		);
		$swapped = $controls->process_prospective_request(
			'install_one_shot',
			array(
				'expected_type'                     => 'plugin',
				'ran_booster'                       => $repo_request + array( 'deployment_policy' => DeploymentPolicy::MANUAL->value ),
				'release_id'                        => '42',
				'release_tag'                       => 'v1.2.3',
				'release_channel'                   => 'stable',
				'release_artifact_identity'         => $candidates[0]['artifact_identity'],
				'release_artifact_sha256'           => $candidates[0]['artifact_sha256'],
				'release_listing_proof'             => $candidates[0]['listing_proof'],
				'ran_booster_release_install_nonce' => $nonce,
			)
		);
		self::assertFalse( $swapped['successful'] );
		self::assertSame( 'release_changed', $swapped['code'] );
		self::assertSame( 0, $install_call );
		self::assertCount( 1, $GLOBALS['ran_booster_test_temp_files'] );
		self::assertFileDoesNotExist( $GLOBALS['ran_booster_test_temp_files'][0] );
		$stream_calls = array_values(
			array_filter(
				$GLOBALS['ran_booster_test_safe_http_requests'],
				static fn ( array $req ): bool => ! empty( $req['args']['stream'] )
			)
		);
		self::assertCount( 1, $stream_calls );

		// 3. #1534: Real beta.27 + beta.33 preserves package_type_mismatch on inspect_release and acquire_release_one_shot.
		$repository  = new RepositoryReference( 'owner/example', '123456', false, null );
		$theme_body  = sprintf(
			'{"id":42,"tag_name":"v1.2.3","html_url":"https://github.com/owner/example/releases/tag/v1.2.3","draft":false,"prerelease":false,"published_at":"2026-12-10T00:00:00Z","immutable":true,"assets":[{"id":57,"name":"example.zip","state":"uploaded","size":%d,"digest":"sha256:%s","url":"https://api.github.com/repos/owner/example/releases/assets/57","browser_download_url":"https://github.com/owner/example/releases/download/v1.2.3/example.zip"}]}',
			strlen( $theme_zip ),
			$theme_sha
		);
		$queue_theme = static function () use ( $repo_json, $theme_body, $theme_zip ): void {
			$GLOBALS['ran_booster_test_safe_http_responses'] = array(
				array(
					'response' => array( 'code' => 200 ),
					'headers'  => array(),
					'body'     => $repo_json,
				),
				array(
					'response' => array( 'code' => 200 ),
					'headers'  => array(),
					'body'     => $theme_body,
				),
				array(
					'response' => array( 'code' => 200 ),
					'headers'  => array(),
					'body'     => str_repeat( 'b', 40 ),
				),
				array(
					'response'     => array( 'code' => 200 ),
					'headers'      => array(),
					'body'         => '',
					'stream_bytes' => $theme_zip,
				),
			);
		};
		$queue_theme();
		try {
			$bridge->inspect_release( 'gh', $provider, 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'inspect_release must preserve package_type_mismatch.' );
		} catch ( RepositoryReleaseRejected $rejected ) {
			self::assertSame( 'package_type_mismatch', $rejected->primary_reason() );
		}
		$queue_theme();
		try {
			$bridge->acquire_release_one_shot( 'gh', $provider, 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'acquire_release_one_shot must preserve package_type_mismatch.' );
		} catch ( RepositoryReleaseRejected $rejected ) {
			self::assertSame( 'package_type_mismatch', $rejected->primary_reason() );
		}

		// 4. #1662: Real updater propagates 409 repository_identity_changed on inspect_release and acquire_release_one_shot.
		$changed_repo                                    = array(
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => '{"id":999999,"full_name":"owner/example","private":false,"default_branch":"main"}',
			),
		);
		$GLOBALS['ran_booster_test_safe_http_responses'] = $changed_repo;
		try {
			$bridge->inspect_release( 'gh', $provider, 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'inspect_release must report 409 repository_identity_changed.' );
		} catch ( ProviderRequestFailed $unavailable ) {
			self::assertSame( 409, $unavailable->getCode() );
			self::assertSame( 'repository_identity_changed', $unavailable->failure->reason );
		}
		$GLOBALS['ran_booster_test_safe_http_responses'] = $changed_repo;
		try {
			$bridge->acquire_release_one_shot( 'gh', $provider, 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'acquire_release_one_shot must report 409 repository_identity_changed.' );
		} catch ( \RuntimeException $unavailable ) {
			self::assertInstanceOf( ProviderRequestFailed::class, $unavailable );
			self::assertSame( 409, $unavailable->getCode() );
			self::assertSame( 'repository_identity_changed', $unavailable->failure->reason );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_bundled_git_hub_multi_rejection_flows_end_to_end_through_switch_check_and_display(): void {
		[ $provider, $facade, $bridge ] = $this->real_github_switch_world();

		$bad_zip = $this->zip_bytes(
			'example/example.php',
			"<?php\n/*\n * Plugin Name: Example Plugin\n * Version: 9.9.9\n * Update URI: https://github.com/other/example\n * Requires at least: 99.0\n * Requires PHP: 99.0\n */\n"
		);
		$bad_sha = hash( 'sha256', $bad_zip );

		$repo_json    = '{"id":123456,"full_name":"owner/example","private":false,"default_branch":"main"}';
		$release_json = sprintf(
			'{"id":42,"tag_name":"v1.2.3","html_url":"https://github.com/owner/example/releases/tag/v1.2.3","draft":false,"prerelease":false,"published_at":"2026-12-10T00:00:00Z","immutable":true,"assets":[{"id":55,"name":"example.zip","state":"uploaded","size":%d,"digest":"sha256:%s","url":"https://api.github.com/repos/owner/example/releases/assets/55","browser_download_url":"https://github.com/owner/example/releases/download/v1.2.3/example.zip"}]}',
			strlen( $bad_zip ),
			$bad_sha
		);

		$repository = new RepositoryReference( 'owner/example', '123456', false, null );
		$expected   = array(
			'package_update_uri_invalid',
			'release_version_mismatch',
			'archive_php_requirement_incompatible',
			'archive_wordpress_requirement_incompatible',
		);

		// 1. Real GitHubProvider::inspect_release() preserves every rejection from ran/wp-release-updater in check order.
		$GLOBALS['ran_booster_test_safe_http_responses'] = array(
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => $repo_json,
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => $release_json,
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => str_repeat( 'b', 40 ),
			),
			array(
				'response'     => array( 'code' => 200 ),
				'headers'      => array(),
				'body'         => '',
				'stream_bytes' => $bad_zip,
			),
		);
		try {
			$bridge->inspect_release( 'gh', $provider, 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'inspect_release must report all four header/compatibility rejections together.' );
		} catch ( RepositoryReleaseRejected $rejected ) {
			self::assertSame( $expected, $rejected->reasons() );
		}

		// 2. Real GitHubProvider -> NativeReleaseTrackingFacade -> SwitchToReleasesCheckStore -> ReleaseManagementDisplay.
		$GLOBALS['ran_booster_test_safe_http_responses'] = array(
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => '[' . $release_json . ']',
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => $repo_json,
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => $release_json,
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => str_repeat( 'b', 40 ),
			),
			array(
				'response'     => array( 'code' => 200 ),
				'headers'      => array(),
				'body'         => '',
				'stream_bytes' => $bad_zip,
			),
		);

		$result = $facade->check_switch_readiness( 'plugin', 'example/example.php', 3, 'stable' );
		self::assertTrue( $result['successful'] );
		self::assertSame( 'checked', $result['code'] );
		self::assertSame( 'package_update_uri_invalid', $result['failure_reason'] );
		self::assertSame( $expected, $result['failure_reasons'] );
		self::assertSame( '99.0', $result['requires_php'] ?? null );
		self::assertSame( '99.0', $result['requires_wordpress'] ?? null );

		$status    = $facade->status( 'plugin', 'example/example.php' );
		$readiness = PackageStatusProjection::release_readiness(
			'switch_panel',
			'plugin',
			$status->eligibility(),
			$status,
			null,
			DeploymentPolicy::MANUAL,
			null,
			array(
				'checked'            => true,
				'failure_reason'     => $result['failure_reason'],
				'failure_reasons'    => $result['failure_reasons'],
				'requires_php'       => $result['requires_php'] ?? '',
				'requires_wordpress' => $result['requires_wordpress'] ?? '',
			)
		);
		$record    = SwitchToReleasesCheckStore::normalize_record(
			array(
				'checked_at'      => 1796212800,
				'channel'         => 'stable',
				'release_tag'     => $result['release_tag'],
				'release_version' => $result['release_version'],
				'passed_count'    => $readiness['passed_count'],
				'total_count'     => $readiness['total_count'],
				'is_ready'        => $readiness['is_ready'],
				'gates'           => $readiness['gates'],
				'rejections'      => $result['failure_reasons'],
			)
		);
		self::assertNotNull( $record );
		$facade->save_switch_readiness_check( 'plugin', 'example/example.php', $record, 3, $result['check_context'] ?? null );

		$stored = $facade->read_switch_readiness_check( 'plugin', 'example/example.php' );
		self::assertNotNull( $stored );
		self::assertSame( $expected, $stored['rejections'] ?? null );
		self::assertFalse( $stored['is_ready'] );
		self::assertSame( 4, $stored['passed_count'] );
		self::assertSame( 'zip_folder', $readiness['gates'][4]['key'] );
		self::assertSame( 'is-pending', $readiness['gates'][4]['state'] );
		self::assertFalse( $readiness['gates'][4]['passed'] );

		$projection = new PackageProjection( 'branch', 'plugin', 3, '', 'main' );
		$display    = new ReleaseManagementDisplay();
		ob_start();
		$display->render_settings(
			$projection,
			$status,
			$projection->settings_url(),
			'stable',
			kept_switch_check: $stored,
			switch_releases_open: true
		);
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '4 of 8 ready', $html );
		self::assertStringContainsString( 'class="ran-booster-readiness-item is-pending" data-ran-booster-readiness-gate="zip_folder"', $html );
		self::assertStringContainsString( 'class="ran-booster-readiness-item is-error" data-ran-booster-readiness-gate="update_uri_header"', $html );
		self::assertStringContainsString( 'class="ran-booster-readiness-item is-error" data-ran-booster-readiness-gate="version_header"', $html );
		self::assertStringContainsString( 'class="ran-booster-readiness-item is-error" data-ran-booster-readiness-gate="site_compatibility"', $html );
		self::assertStringContainsString( 'The release ZIP requires WordPress 99.0 (this site runs WordPress 6.8.0). The release ZIP requires PHP 99.0 (this site runs PHP ', $html );
		self::assertStringContainsString( 'Fix the 3 failed items, then Recheck.', $html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_bundled_git_hub_wrong_folder_with_header_failures_does_not_mark_zip_folder_passed(): void {
		[ , $facade ] = $this->real_github_switch_world();

		$wrong_zip = $this->zip_bytes(
			'wrong/wrong.php',
			"<?php\n/*\n * Plugin Name: Wrong Folder Plugin\n * Version: 9.9.9\n * Update URI: https://github.com/other/example\n * Requires at least: 99.0\n * Requires PHP: 99.0\n */\n"
		);
		$wrong_sha = hash( 'sha256', $wrong_zip );

		$repo_json    = '{"id":123456,"full_name":"owner/example","private":false,"default_branch":"main"}';
		$release_json = sprintf(
			'{"id":42,"tag_name":"v1.2.3","html_url":"https://github.com/owner/example/releases/tag/v1.2.3","draft":false,"prerelease":false,"published_at":"2026-12-10T00:00:00Z","immutable":true,"assets":[{"id":55,"name":"wrong.zip","state":"uploaded","size":%d,"digest":"sha256:%s","url":"https://api.github.com/repos/owner/example/releases/assets/55","browser_download_url":"https://github.com/owner/example/releases/download/v1.2.3/wrong.zip"}]}',
			strlen( $wrong_zip ),
			$wrong_sha
		);

		$GLOBALS['ran_booster_test_safe_http_responses'] = array(
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => '[' . $release_json . ']',
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => $repo_json,
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => $release_json,
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => str_repeat( 'b', 40 ),
			),
			array(
				'response'     => array( 'code' => 200 ),
				'headers'      => array(),
				'body'         => '',
				'stream_bytes' => $wrong_zip,
			),
		);

		$expected = array(
			'package_update_uri_invalid',
			'release_version_mismatch',
			'archive_php_requirement_incompatible',
			'archive_wordpress_requirement_incompatible',
		);

		$result = $facade->check_switch_readiness( 'plugin', 'example/example.php', 3, 'stable' );
		self::assertTrue( $result['successful'] );
		self::assertSame( 'checked', $result['code'] );
		self::assertSame( $expected, $result['failure_reasons'] );

		$status    = $facade->status( 'plugin', 'example/example.php' );
		$readiness = PackageStatusProjection::release_readiness(
			'switch_panel',
			'plugin',
			$status->eligibility(),
			$status,
			null,
			DeploymentPolicy::MANUAL,
			null,
			array(
				'checked'         => true,
				'failure_reason'  => $result['failure_reason'],
				'failure_reasons' => $result['failure_reasons'],
			)
		);

		self::assertFalse( $readiness['is_ready'] );
		self::assertSame( '4 of 8 ready', $readiness['badge_label'] );
		self::assertSame( 'zip_folder', $readiness['gates'][4]['key'] );
		self::assertSame( 'is-pending', $readiness['gates'][4]['state'] );
		self::assertFalse( $readiness['gates'][4]['passed'] );
		self::assertSame( 'is-error', $readiness['gates'][5]['state'] );
		self::assertSame( 'is-error', $readiness['gates'][6]['state'] );
		self::assertSame( 'is-error', $readiness['gates'][7]['state'] );
		self::assertSame( 'The release ZIP requires a different WordPress and PHP version.', $readiness['gates'][7]['message'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_bundled_git_hub_terminal_invalid_asset_size_preserves_sibling_digest_missing_end_to_end(): void {
		[ , $facade ] = $this->real_github_switch_world();

		$repo_json    = '{"id":123456,"full_name":"owner/example","private":false,"default_branch":"main"}';
		$release_json = '{"id":42,"tag_name":"v1.2.3","html_url":"https://github.com/owner/example/releases/tag/v1.2.3","draft":false,"prerelease":false,"published_at":"2026-12-10T00:00:00Z","immutable":true,"assets":[{"id":55,"name":"example.zip","state":"uploaded","size":0,"digest":"sha256:malformed","url":"https://api.github.com/repos/owner/example/releases/assets/55","browser_download_url":"https://github.com/owner/example/releases/download/v1.2.3/example.zip"}]}';

		$GLOBALS['ran_booster_test_safe_http_responses'] = array(
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => '[' . $release_json . ']',
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => $repo_json,
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => $release_json,
			),
		);

		$result = $facade->check_switch_readiness( 'plugin', 'example/example.php', 3, 'stable' );
		self::assertTrue( $result['successful'] );
		self::assertSame( 'checked', $result['code'] );
		self::assertSame( 'invalid_release', $result['failure_reason'] );
		self::assertSame( array( 'invalid_release', 'digest_missing' ), $result['failure_reasons'] );

		$status    = $facade->status( 'plugin', 'example/example.php' );
		$readiness = PackageStatusProjection::release_readiness(
			'switch_panel',
			'plugin',
			$status->eligibility(),
			$status,
			null,
			DeploymentPolicy::MANUAL,
			null,
			array(
				'checked'         => true,
				'failure_reason'  => $result['failure_reason'],
				'failure_reasons' => $result['failure_reasons'],
			)
		);
		self::assertSame( 'single_zip', $readiness['gates'][3]['key'] );
		self::assertSame( 'is-error', $readiness['gates'][3]['state'] );
		self::assertSame( 'The release ZIP has no published digest.', $readiness['gates'][3]['message'] );

		$record = SwitchToReleasesCheckStore::normalize_record(
			array(
				'checked_at'      => 1796212800,
				'channel'         => 'stable',
				'release_tag'     => $result['release_tag'],
				'release_version' => $result['release_version'],
				'passed_count'    => $readiness['passed_count'],
				'total_count'     => $readiness['total_count'],
				'is_ready'        => $readiness['is_ready'],
				'gates'           => $readiness['gates'],
				'rejections'      => $result['failure_reasons'],
			)
		);
		self::assertNotNull( $record );
		$facade->save_switch_readiness_check( 'plugin', 'example/example.php', $record, 3, $result['check_context'] ?? null );
		$stored = $facade->read_switch_readiness_check( 'plugin', 'example/example.php' );
		self::assertNotNull( $stored );
		self::assertSame( array( 'invalid_release', 'digest_missing' ), $stored['rejections'] ?? null );

		$projection = new PackageProjection( 'branch', 'plugin', 3, '', 'main' );
		$display    = new ReleaseManagementDisplay();
		ob_start();
		$display->render_settings(
			$projection,
			$status,
			$projection->settings_url(),
			'stable',
			kept_switch_check: $stored,
			switch_releases_open: true
		);
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'The release ZIP has no published digest.', $html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_bundled_git_hub_managed_check_multi_rejection_persists_and_renders_without_extra_http(): void {
		$plugin_dir = sys_get_temp_dir() . '/ran-managed-e2e-' . bin2hex( random_bytes( 6 ) );
		try {
			[ , $registrar, $facade, $connection ] = $this->real_github_managed_world( $plugin_dir );

			$observed_rejections = null;
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Observe the real pinned wp-release-updater 1-arg 10-key completion hook.
			add_action(
				'ran_wp_release_updater_check_completed_v1',
				static function ( array $event ) use ( &$observed_rejections ): void {
					$observed_rejections = $event['rejections'] ?? array();
				},
				2,
				1
			);

			$repo_json    = '{"id":123456,"full_name":"owner/example","private":false,"default_branch":"main"}';
			$release_json = '{"id":42,"tag_name":"v1.2.3","html_url":"https://github.com/owner/example/releases/tag/v1.2.3","draft":false,"prerelease":false,"published_at":"2026-12-10T00:00:00Z","immutable":true,"assets":[{"id":55,"name":"example.zip","state":"uploaded","size":60000000,"digest":"sha256:malformed","url":"https://api.github.com/repos/owner/example/releases/assets/55","browser_download_url":"https://github.com/owner/example/releases/download/v1.2.3/example.zip"}]}';

			$GLOBALS['ran_booster_test_safe_http_responses'] = array(
				array(
					'response' => array( 'code' => 200 ),
					'headers'  => array(),
					'body'     => '[' . $release_json . ']',
				),
				array(
					'response' => array( 'code' => 200 ),
					'headers'  => array(),
					'body'     => $repo_json,
				),
				array(
					'response' => array( 'code' => 200 ),
					'headers'  => array(),
					'body'     => $release_json,
				),
			);

			// 1. Execute a real managed update check through the actual pinned NativePackageUpdater (v1.0.0-beta.32) + real GitHubReleaseService.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise the real pinned wp-release-updater scoped refresh hook.
			$report = apply_filters( 'ran_wp_release_updater_refresh_target_v1', null, 'plugin', 'example/example.php' );
			self::assertIsArray( $report );
			self::assertSame( 'rejected', $report['status'] ?? null );
			self::assertSame( 'candidate_rejected', $report['reason'] ?? null );
			self::assertSame( array( 'asset_too_large', 'digest_missing' ), $observed_rejections );
			self::assertSame( array(), $GLOBALS['ran_booster_test_safe_http_responses'] );

			$http_calls_after_check = count( $GLOBALS['ran_booster_test_safe_http_requests'] );
			self::assertSame( 3, $http_calls_after_check );

			// 2. Verify real 3-arg firing persisted mapped multi-rejections to ActivityStore and reads back via ManagedReleaseTargetRegistrar::last_check().
			self::assertCount( 1, $connection->rows );
			self::assertSame( 'rejected', $connection->rows[0]['status'] );
			$stored_facts = json_decode( (string) $connection->rows[0]['facts'], true );
			self::assertIsArray( $stored_facts );
			self::assertSame( 'package_archive_too_large,digest_missing', $stored_facts['rejections'] ?? null );

			$last_check = $registrar->last_check( 'plugin', 'example/example.php' );
			self::assertIsArray( $last_check );
			self::assertSame( 'rejected', $last_check['status'] );
			self::assertSame( 'candidate_rejected', $last_check['reason'] );
			self::assertSame( array( 'package_archive_too_large', 'digest_missing' ), $last_check['rejections'] ?? null );

			// 3. Fresh package-page projection and ReleaseManagementDisplay render must make ZERO additional provider/HTTP calls.
			$status    = $facade->status( 'plugin', 'example/example.php' );
			$readiness = PackageStatusProjection::release_readiness(
				'package_page',
				'plugin',
				$status->eligibility(),
				$status,
				$last_check,
				DeploymentPolicy::MANUAL
			);
			self::assertFalse( $readiness['is_ready'] );
			self::assertSame( '3 of 8 ready', $readiness['badge_label'] );
			self::assertSame( 'single_zip', $readiness['gates'][3]['key'] );
			self::assertSame( 'is-error', $readiness['gates'][3]['state'] );
			self::assertSame( 'The latest release does not have one valid package ZIP asset.', $readiness['gates'][3]['message'] );
			self::assertSame( 'zip_folder', $readiness['gates'][4]['key'] );
			self::assertSame( 'is-pending', $readiness['gates'][4]['state'] );
			self::assertFalse( $readiness['gates'][4]['passed'] );

			$projection = new PackageProjection( 'release_asset', 'plugin', 3, '', 'main' );
			$display    = new ReleaseManagementDisplay();
			ob_start();
			$display->render_settings(
				$projection,
				$status,
				$projection->settings_url(),
				'stable',
				last_check: $last_check
			);
			$html = (string) ob_get_clean();

			self::assertStringContainsString( '3 of 8 ready', $html );
			self::assertStringContainsString( 'class="ran-booster-readiness-item is-error" data-ran-booster-readiness-gate="single_zip"', $html );
			self::assertStringContainsString( 'The latest release does not have one valid package ZIP asset.', $html );
			self::assertStringContainsString( 'class="ran-booster-readiness-item is-pending" data-ran-booster-readiness-gate="zip_folder"', $html );
			self::assertCount( $http_calls_after_check, $GLOBALS['ran_booster_test_safe_http_requests'] );
		} finally {
			$this->remove_temp_tree( $plugin_dir );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_bundled_git_hub_managed_check_header_multi_rejection_renders_all_gates_without_marking_zip_folder_passed(): void {
		$plugin_dir = sys_get_temp_dir() . '/ran-managed-headers-e2e-' . bin2hex( random_bytes( 6 ) );
		try {
			[ , $registrar, $facade, $connection ] = $this->real_github_managed_world( $plugin_dir );

			// 1. Exercise real GitHubReleaseService::inspect_prospective() on a multi-failing ZIP to capture the exact live ReleaseFailure with all 4 header rejection codes.
			$bad_zip      = $this->zip_bytes(
				'wrong/wrong.php',
				"<?php\n/*\n * Plugin Name: Wrong Folder Plugin\n * Version: 9.9.9\n * Update URI: https://github.com/other/example\n * Requires at least: 99.0\n * Requires PHP: 99.0\n */\n"
			);
			$bad_sha      = hash( 'sha256', $bad_zip );
			$repo_json    = '{"id":123456,"full_name":"owner/example","private":false,"default_branch":"main"}';
			$release_json = sprintf(
				'{"id":42,"tag_name":"v1.2.3","html_url":"https://github.com/owner/example/releases/tag/v1.2.3","draft":false,"prerelease":false,"published_at":"2026-12-10T00:00:00Z","immutable":true,"assets":[{"id":55,"name":"wrong.zip","state":"uploaded","size":%d,"digest":"sha256:%s","url":"https://api.github.com/repos/owner/example/releases/assets/55","browser_download_url":"https://github.com/owner/example/releases/download/v1.2.3/wrong.zip"}]}',
				strlen( $bad_zip ),
				$bad_sha
			);
			$GLOBALS['ran_booster_test_safe_http_responses'] = array(
				array(
					'response' => array( 'code' => 200 ),
					'headers'  => array(),
					'body'     => $repo_json,
				),
				array(
					'response' => array( 'code' => 200 ),
					'headers'  => array(),
					'body'     => $release_json,
				),
				array(
					'response' => array( 'code' => 200 ),
					'headers'  => array(),
					'body'     => str_repeat( 'b', 40 ),
				),
				array(
					'response'     => array( 'code' => 200 ),
					'headers'      => array(),
					'body'         => '',
					'stream_bytes' => $bad_zip,
				),
			);

			$service      = GitHubReleaseSource::create_service(
				array(
					'canonical_repository_locator' => 'owner/example',
					'canonical_update_uri'         => 'https://github.com/owner/example',
					'maximum_artifact_bytes'       => 52_428_800,
					'php_runtime_version'          => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
					'release_channel'              => 'stable',
					'stable_repository_identity'   => '123456',
					'target_type'                  => 'plugin',
					'wordpress_runtime_version'    => '6.8.0',
				)
			);
			$live_failure = null;
			try {
				$service->inspect( '42', 'v1.2.3' );
				self::fail( 'inspect must reject all four header/compatibility failures together.' );
			} catch ( ReleaseFailure $caught ) {
				$live_failure = $caught;
			}
			self::assertInstanceOf( ReleaseFailure::class, $live_failure );
			self::assertSame(
				array(
					'header_update_uri_mismatch',
					'header_version_mismatch',
					'header_requires_php_unmet',
					'header_requires_wp_unmet',
				),
				array_column( $live_failure->rejections, 'reason' )
			);

			// 2. Drive the actual pinned NativePackageUpdater (v1.0.0-beta.32) through a managed check emitting that exact live ReleaseFailure via 3-arg ran_wp_release_updater_check_completed_v1.
			$adapter = new class( $live_failure ) implements ReleaseAdapter {
				public int $calls = 0;

				public function __construct( private ReleaseFailure $failure ) {}

				/** @return array<string, mixed> */
				public function list_releases( array $conditional = array() ): array {
					unset( $conditional );
					++$this->calls;

					return array(
						'candidates'       => array(
							array(
								'release_identity' => '42',
								'tag'              => 'v1.2.3',
								'version'          => '1.2.3',
							),
						),
						'not_modified'     => false,
						'search_exhausted' => false,
					);
				}

				public function inspect( string $release_identity, ?string $expected_tag = null ): IdentityDescriptor {
					unset( $release_identity, $expected_tag );
					++$this->calls;
					throw $this->failure;
				}

				public function acquire( IdentityDescriptor $descriptor ): TemporaryArtifact {
					unset( $descriptor );
					throw new \LogicException( 'Acquire must not run for a rejected candidate.' );
				}
			};

			$php_runtime = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
			$updater     = NativePackageUpdater::from_configuration(
				array(
					'installed_directory'        => $plugin_dir . '/example',
					'headers'                    => array(
						'Author'      => '',
						'Description' => '',
						'Name'        => 'Example Plugin',
						'PluginURI'   => '',
						'RequiresPHP' => '',
						'RequiresWP'  => '',
						'UpdateURI'   => 'https://github.com/owner/example',
						'Version'     => '1.0.0',
					),
					'installed_package_identity' => 'example/example.php',
					'policy'                     => 'manual',
					'target_type'                => 'plugin',
					'update_uri'                 => 'https://github.com/owner/example',
				),
				array(
					'canonical_repository_locator' => 'owner/example',
					'canonical_update_uri'         => 'https://github.com/owner/example',
					'installed_package_identity'   => 'example/example.php',
					'maximum_artifact_bytes'       => 52_428_800,
					'network_id'                   => 1,
					'php_runtime_version'          => $php_runtime,
					'provider_code'                => 'github',
					'release_channel'              => 'stable',
					'stable_repository_identity'   => '123456',
					'target_type'                  => 'plugin',
					'theme_template'               => '',
					'update_policy'                => 'manual',
					'wordpress_runtime_version'    => '6.8.0',
				),
				$adapter,
				$GLOBALS['wpdb'],
				array(
					'archive_root'               => 'example',
					'canonical_update_uri'       => 'https://github.com/owner/example',
					'header_file'                => 'example.php',
					'installed_package_identity' => 'example/example.php',
					'maximum_artifact_bytes'     => 52_428_800,
					'metadata_name'              => 'Example Plugin',
					'php_runtime_version'        => $php_runtime,
					'provider_code'              => 'github',
					'repository_identity'        => '123456',
					'repository_locator'         => 'owner/example',
					'target_type'                => 'plugin',
					'theme_template'             => '',
					'wordpress_runtime_version'  => '6.8.0',
				)
			);
			self::assertInstanceOf( NativePackageUpdater::class, $updater );

			$report = $updater->filter_refresh_target( null, 'plugin', 'example/example.php' );
			self::assertIsArray( $report );
			self::assertSame( 'rejected', $report['status'] ?? null );
			self::assertSame( 'candidate_rejected', $report['reason'] ?? null );

			$http_calls_after_check    = count( $GLOBALS['ran_booster_test_safe_http_requests'] );
			$adapter_calls_after_check = $adapter->calls;
			self::assertSame( 4, $http_calls_after_check );
			self::assertSame( 2, $adapter_calls_after_check );

			$expected_rejections = array(
				'package_update_uri_invalid',
				'release_version_mismatch',
				'archive_php_requirement_incompatible',
				'archive_wordpress_requirement_incompatible',
			);

			self::assertCount( 1, $connection->rows );
			$last_check = $registrar->last_check( 'plugin', 'example/example.php' );
			self::assertIsArray( $last_check );
			self::assertSame( 'rejected', $last_check['status'] );
			self::assertSame( 'candidate_rejected', $last_check['reason'] );
			self::assertSame( $expected_rejections, $last_check['rejections'] ?? null );

			// 3. Fresh package-page render from stored last_check makes ZERO additional provider/HTTP calls, displays all Group 6 failures together, and never marks Gate 5 (zip_folder) passed.
			$status    = $facade->status( 'plugin', 'example/example.php' );
			$readiness = PackageStatusProjection::release_readiness(
				'package_page',
				'plugin',
				$status->eligibility(),
				$status,
				$last_check,
				DeploymentPolicy::MANUAL
			);
			self::assertFalse( $readiness['is_ready'] );
			self::assertSame( '4 of 8 ready', $readiness['badge_label'] );
			self::assertSame( 'zip_folder', $readiness['gates'][4]['key'] );
			self::assertSame( 'is-pending', $readiness['gates'][4]['state'] );
			self::assertFalse( $readiness['gates'][4]['passed'] );
			self::assertSame( 'update_uri_header', $readiness['gates'][5]['key'] );
			self::assertSame( 'is-error', $readiness['gates'][5]['state'] );
			self::assertSame( 'version_header', $readiness['gates'][6]['key'] );
			self::assertSame( 'is-error', $readiness['gates'][6]['state'] );
			self::assertSame( 'site_compatibility', $readiness['gates'][7]['key'] );
			self::assertSame( 'is-error', $readiness['gates'][7]['state'] );
			self::assertSame( 'The release ZIP requires a different WordPress and PHP version.', $readiness['gates'][7]['message'] );

			$projection = new PackageProjection( 'release_asset', 'plugin', 3, '', 'main' );
			$display    = new ReleaseManagementDisplay();
			ob_start();
			$display->render_settings(
				$projection,
				$status,
				$projection->settings_url(),
				'stable',
				last_check: $last_check
			);
			$html = (string) ob_get_clean();

			self::assertStringContainsString( '4 of 8 ready', $html );
			self::assertStringContainsString( 'class="ran-booster-readiness-item is-pending" data-ran-booster-readiness-gate="zip_folder"', $html );
			self::assertStringContainsString( 'class="ran-booster-readiness-item is-error" data-ran-booster-readiness-gate="update_uri_header"', $html );
			self::assertStringContainsString( 'class="ran-booster-readiness-item is-error" data-ran-booster-readiness-gate="version_header"', $html );
			self::assertStringContainsString( 'class="ran-booster-readiness-item is-error" data-ran-booster-readiness-gate="site_compatibility"', $html );
			self::assertStringContainsString( 'The release ZIP requires a different WordPress and PHP version.', $html );
			self::assertCount( $http_calls_after_check, $GLOBALS['ran_booster_test_safe_http_requests'] );
			self::assertSame( $adapter_calls_after_check, $adapter->calls );
		} finally {
			$this->remove_temp_tree( $plugin_dir );
		}
	}

	/** @return array{0: GitHubProvider, 1: NativeReleaseTrackingFacade, 2: ManagedReleaseSourceBridge} */
	private function real_github_switch_world(): array {
		if ( ! defined( 'RAN_BOOSTER_GITHUB_REAL_BROKER_TEST' ) ) {
			define( 'RAN_BOOSTER_GITHUB_REAL_BROKER_TEST', true );
		}
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once dirname( __DIR__ ) . '/Admin/ReleaseManagement/Support/ReleaseManagementWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
		require __DIR__ . '/GitHubExternalExtensionWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated broker activation requires WordPress globals.
		$GLOBALS['wp_version'] = '6.8.0';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated source guard requires the WordPress table prefix.
		$GLOBALS['wpdb']                                 = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();
		$GLOBALS['ran_booster_test_temp_files']          = array();
		$GLOBALS['ran_booster_test_safe_http_requests']  = array();
		$GLOBALS['ran_booster_test_safe_http_responses'] = array();
		$GLOBALS['ran_booster_prospective_options']      = array();
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$updater = require dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';
		self::assertIsObject( $updater );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise the WordPress core after_setup_theme hook that activates the release-updater broker.
		do_action( 'after_setup_theme' );

		$provider = GitHubProvider::create(
			new RepositoryResolverSecretsStub(),
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			static fn (): bool => true,
			static fn (): int => 52_428_800
		);
		self::assertInstanceOf( GitHubProvider::class, $provider );
		$bridge = new ManagedReleaseSourceBridge(
			new ManagedReleaseUpdaterRegistrar( $updater ),
			static fn (): int => 52_428_800,
			static fn (): bool => true
		);

		$package = new class() extends AbstractPackage {
			public function __construct() {
				$this->repository = new ManagedRepository( 'gh', 'owner/example', '123456', 'main' );
				$this->set_source( PackageSource::BRANCH, 3 );
				$this->set_deployment_policy( DeploymentPolicy::MANUAL );
				$this->set_adoption_token( 'gh:123456:11111111-1111-4111-8111-111111111111' );
			}

			public function get_identifier(): string {
				return 'example/example.php';
			}

			public function get_version(): string {
				return '1.0.0';
			}

			protected function runtime_slug(): string {
				return 'example';
			}
		};

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes   = $this->createStub( ThemeRepository::class );
		$store    = new ManagedReleaseStore();
		$lock     = $this->createStub( WordPressUpdaterLock::class );
		$registry = new ProviderRegistry( array( $provider ) );
		$registry->seal();
		$source_guard_db = new class() {
			public string $last_error = '';

			public function prepare( string $query, mixed ...$arguments ): string {
				unset( $arguments );
				return $query;
			}

			/** @return list<object> */
			public function get_results( string $query ): array {
				unset( $query );
				return array();
			}
		};
		$guard           = new RepositorySourceGuard( $source_guard_db, $this->createStub( Database::class ) );
		$registrar       = new ManagedReleaseTargetRegistrar( $plugins, $themes, $store, $lock, $registry, $guard, release_bridge: $bridge );
		$branch_evidence = new class() extends RepositoryBranchCheckEvidenceStore {
			/** @var array<string, mixed> */
			public array $records = array();

			/** @return array<array-key, mixed> */
			protected function read_option(): array {
				return $this->records;
			}

			protected function write_option( mixed $expected, array $records ): bool {
				if ( $expected !== $this->records ) {
					return false;
				}
				$this->records = $records;
				return true;
			}
		};
		$check_store     = new class( $branch_evidence ) extends SwitchToReleasesCheckStore {
			/** @var array<string, mixed> */
			public array $records = array();

			/** @return array<array-key, mixed> */
			protected function read_option(): array {
				return $this->records;
			}

			protected function write_option( mixed $expected, array $records ): bool {
				if ( $expected !== $this->records ) {
					return false;
				}
				$this->records = $records;
				return true;
			}
		};
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process defines WordPress plugin root for the fixture.
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/ran-booster-github-switch-plugins' );
		}
		if ( ! is_dir( WP_PLUGIN_DIR . '/example' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp plugin fixture directory.
			mkdir( WP_PLUGIN_DIR . '/example', 0700, true );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create isolated installed plugin header fixture.
		file_put_contents(
			WP_PLUGIN_DIR . '/example/example.php',
			"<?php\n/*\n * Plugin Name: Example Plugin\n * Version: 1.0.0\n * Update URI: https://github.com/owner/example\n */\n"
		);
		$facade = new NativeReleaseTrackingFacade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$registry,
			source_guard: $guard,
			switch_check_store: $check_store,
			release_bridge: $bridge
		);

		return array( $provider, $facade, $bridge );
	}

	/**
	 * Wire a real release-managed plugin package, real wp-release-updater broker, real GitHubProvider,
	 * real ActivityStore, and registered ManagedReleaseTargetRegistrar in an isolated process.
	 *
	 * @return array{0: GitHubProvider, 1: ManagedReleaseTargetRegistrar, 2: NativeReleaseTrackingFacade, 3: InMemoryActivityConnection}
	 */
	private function real_github_managed_world( string $plugin_dir ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp plugin fixture directory.
		mkdir( $plugin_dir . '/example', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create isolated installed plugin header fixture.
		file_put_contents(
			$plugin_dir . '/example/example.php',
			"<?php\n/*\n * Plugin Name: Example Plugin\n * Version: 1.0.0\n * Update URI: https://github.com/owner/example\n */\n"
		);
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process defines WordPress plugin root for the fixture.
			define( 'WP_PLUGIN_DIR', $plugin_dir );
		}
		if ( ! defined( 'RAN_BOOSTER_GITHUB_REAL_BROKER_TEST' ) ) {
			define( 'RAN_BOOSTER_GITHUB_REAL_BROKER_TEST', true );
		}
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Admin/ReleaseManagement/Support/ReleaseManagementWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
		require __DIR__ . '/GitHubExternalExtensionWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated broker activation requires WordPress globals.
		$GLOBALS['wp_version'] = '6.8.0';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated hook registry requires WordPress globals.
		$GLOBALS['wp_filter'] = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated hook registry requires WordPress globals.
		$GLOBALS['wp_actions'] = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated hook registry requires WordPress globals.
		$GLOBALS['wp_current_filter'] = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated source guard requires the WordPress table prefix.
		$GLOBALS['wpdb']                                 = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();
		$GLOBALS['ran_booster_test_temp_files']          = array();
		$GLOBALS['ran_booster_test_safe_http_requests']  = array();
		$GLOBALS['ran_booster_test_safe_http_responses'] = array();
		$GLOBALS['ran_booster_prospective_options']      = array();
		$GLOBALS['ran_booster_activity_options']         = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$updater = require dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';
		self::assertIsObject( $updater );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise the WordPress core after_setup_theme hook that activates the release-updater broker.
		do_action( 'after_setup_theme' );

		$provider = GitHubProvider::create(
			new RepositoryResolverSecretsStub(),
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			static fn (): bool => true,
			static fn (): int => 52_428_800
		);
		self::assertInstanceOf( GitHubProvider::class, $provider );
		$bridge = new ManagedReleaseSourceBridge(
			new ManagedReleaseUpdaterRegistrar( $updater ),
			static fn (): int => 52_428_800,
			static fn (): bool => true,
			native_mutation_begin: static fn (): string => '1700000001',
			native_mutation_complete: static function (): void {
			}
		);

		$package = new class() extends Plugin {
			public function __construct() {
				$this->file       = 'example/example.php';
				$this->version    = '1.0.0';
				$this->repository = new ManagedRepository( 'gh', 'owner/example', '123456', 'main' );
				$this->set_source( PackageSource::RELEASE_ASSET, 3 );
				$this->set_deployment_policy( DeploymentPolicy::MANUAL );
				$this->set_adoption_token( 'gh:123456:11111111-1111-4111-8111-111111111111' );
			}
		};

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( $package ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$plugins->method( 'installed_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$configuration = new ManagedReleaseConfiguration( 'example', 'example.php', 'stable' );
		$store         = new class( $configuration ) extends ManagedReleaseStore {
			public function __construct( private ManagedReleaseConfiguration $config ) {
			}

			public function configuration( string $type, string $identifier ): ?ManagedReleaseConfiguration {
				return 'plugin' === $type && 'example/example.php' === $identifier ? $this->config : null;
			}
		};

		$lock     = $this->createStub( WordPressUpdaterLock::class );
		$registry = new ProviderRegistry( array( $provider ) );
		$registry->seal();
		$source_guard_db = new class() {
			public string $last_error = '';

			public function prepare( string $query, mixed ...$arguments ): string {
				unset( $arguments );
				return $query;
			}

			/** @return list<object> */
			public function get_results( string $query ): array {
				unset( $query );
				return array();
			}
		};
		$guard           = new RepositorySourceGuard( $source_guard_db, $this->createStub( Database::class ) );
		$connection      = new InMemoryActivityConnection();
		$activity        = new ActivityStore( $connection );
		$registrar       = new ManagedReleaseTargetRegistrar( $plugins, $themes, $store, $lock, $registry, $guard, activity: $activity, release_bridge: $bridge );
		$registrar->register();
		self::assertTrue( true === $registrar->status( 'plugin', 'example/example.php' )?->active );

		$facade = new NativeReleaseTrackingFacade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$registry,
			source_guard: $guard,
			release_bridge: $bridge
		);

		return array( $provider, $registrar, $facade, $connection );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_real_github_provider_release_descriptor_follows_cross_host_302_and_strips_auth_through_bundled_updater(): void {
		if ( ! defined( 'RAN_BOOSTER_GITHUB_REAL_BROKER_TEST' ) ) {
			define( 'RAN_BOOSTER_GITHUB_REAL_BROKER_TEST', true );
		}
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once __DIR__ . '/GitHubExternalExtensionWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated broker activation requires WordPress globals.
		$GLOBALS['wp_version'] = '6.8.0';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated release-updater custody requires the direct filesystem double.
		$GLOBALS['wp_filesystem'] = new \WP_Filesystem_Direct();
		$updater                  = require dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';
		self::assertIsObject( $updater );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise the WordPress core hook that activates the release-updater broker.
		do_action( 'after_setup_theme' );

		$token       = 'ghp_' . str_repeat( 't', 36 );
		$credentials = new class( $token ) implements ProviderCredentialStore {
			public function __construct( private string $token ) {}

			public function credential_profiles(): array {
				return array();
			}

			public function credential_material( ?string $id = null ): array {
				return array(
					'id'            => $id ?? 'cred_private',
					'kind'          => 'classic',
					'configuration' => array(),
					'secret'        => $this->token,
				);
			}
		};
		$provider    = GitHubProvider::create(
			$credentials,
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			static fn (): bool => true,
			static fn (): int => 52_428_800
		);
		self::assertInstanceOf( GitHubProvider::class, $provider );

		$bridge = new ManagedReleaseSourceBridge(
			new ManagedReleaseUpdaterRegistrar( $updater ),
			static fn (): int => 52_428_800,
			static fn (): bool => true
		);
		$ref    = new RepositoryReference( 'acme/plugin', '12345', true, 'cred_private' );

		$zip_bytes  = $this->zip_bytes(
			'plugin/plugin.php',
			"<?php\n/*\nPlugin Name: Acme Plugin\nVersion: 1.2.3\nRequires at least: 6.5\nRequires PHP: 8.2\nUpdate URI: https://github.com/acme/plugin\n*/\n"
		);
		$zip_sha256 = hash( 'sha256', $zip_bytes );

		$metadata_responses = static fn (): array => array(
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => (string) wp_json_encode(
					array(
						'id'             => 12345,
						'full_name'      => 'acme/plugin',
						'private'        => true,
						'default_branch' => 'main',
					)
				),
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => (string) wp_json_encode(
					array(
						'id'         => 42,
						'tag_name'   => 'v1.2.3',
						'draft'      => false,
						'prerelease' => false,
						'immutable'  => true,
						'html_url'   => 'https://github.com/acme/plugin/releases/tag/v1.2.3',
						'assets'     => array(
							array(
								'id'     => 99,
								'name'   => 'plugin.zip',
								'state'  => 'uploaded',
								'size'   => strlen( $zip_bytes ),
								'digest' => 'sha256:' . $zip_sha256,
							),
						),
					)
				),
			),
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => str_repeat( 'a', 40 ),
			),
		);

		// Confirm the real GitHubProvider descriptor omits redirect_origins (the exact beta.60 failure trigger).
		$GLOBALS['ran_booster_test_safe_http_requests']  = array();
		$GLOBALS['ran_booster_test_safe_http_responses'] = $metadata_responses();
		$resolved                                        = $provider->resolve_release( $ref, '42', 'v1.2.3' );
		self::assertSame( array( 'https://api.github.com' ), $resolved['download']['allowed_origins'] );
		self::assertArrayNotHasKey( 'redirect_origins', $resolved['download'] );

		// 1. Happy path: real GitHubProvider -> ManagedReleaseSourceBridge -> bundled updater follows 302 to release-assets.githubusercontent.com and strips auth/provider headers.
		$redirect_url                                    = 'https://release-assets.githubusercontent.com/github-production-release-asset/plugin.zip?sig=fixture';
		$GLOBALS['ran_booster_test_temp_files']          = array();
		$GLOBALS['ran_booster_test_safe_http_requests']  = array();
		$GLOBALS['ran_booster_test_safe_http_responses'] = array_merge(
			$metadata_responses(),
			array(
				array(
					'response' => array( 'code' => 302 ),
					'headers'  => array( 'Location' => $redirect_url ),
					'body'     => '',
				),
				array(
					'response'     => array( 'code' => 200 ),
					'headers'      => array(),
					'body'         => '',
					'stream_bytes' => $zip_bytes,
				),
			)
		);

		$inspection = $bridge->inspect_release( 'gh', $provider, 'plugin', $ref, '42', 'v1.2.3', 'stable' );
		self::assertSame( '1.2.3', $inspection->version );
		self::assertSame( $zip_sha256, $inspection->artifact_sha256 );
		self::assertTrue( $inspection->publication_immutable );

		$requests = $GLOBALS['ran_booster_test_safe_http_requests'];
		self::assertCount( 5, $requests );
		self::assertSame( 'https://api.github.com/repos/acme/plugin/releases/assets/99', $requests[3]['url'] );
		self::assertSame( 0, $requests[3]['args']['redirection'] ?? null );
		self::assertSame( 'Bearer ' . $token, $requests[3]['args']['headers']['Authorization'] ?? null );
		self::assertSame( 'application/octet-stream', $requests[3]['args']['headers']['Accept'] ?? null );

		self::assertSame( $redirect_url, $requests[4]['url'] );
		self::assertSame( 0, $requests[4]['args']['redirection'] ?? null );
		$hop2_header_names = array_keys( array_change_key_case( $requests[4]['args']['headers'] ?? array(), CASE_LOWER ) );
		self::assertSame(
			array(),
			array_values( array_intersect( $hop2_header_names, array( 'authorization', 'private-token', 'accept', 'x-github-api-version' ) ) )
		);
		foreach ( $GLOBALS['ran_booster_test_temp_files'] as $temp_file ) {
			self::assertFileDoesNotExist( $temp_file );
		}

		// 2. Negative controls: http:// downgrade, loopback IP, and >5 hops all fail closed with redirect_blocked.
		$redirect_response = static fn ( string $location ): array => array(
			'response' => array( 'code' => 302 ),
			'headers'  => array( 'Location' => $location ),
			'body'     => '',
		);
		$negative_cases    = array(
			'http_downgrade' => array(
				'responses'         => array( $redirect_response( 'http://release-assets.githubusercontent.com/plugin.zip' ) ),
				'expected_requests' => 4,
			),
			'loopback_ip'    => array(
				'responses'         => array( $redirect_response( 'https://127.0.0.1/plugin.zip' ) ),
				'expected_requests' => 4,
			),
			'too_many_hops'  => array(
				'responses'         => array_map(
					static fn ( int $hop ): array => $redirect_response( 'https://release-assets.githubusercontent.com/hop/' . $hop ),
					range( 1, 6 )
				),
				'expected_requests' => 9,
			),
		);

		foreach ( $negative_cases as $label => $case ) {
			$GLOBALS['ran_booster_test_temp_files']          = array();
			$GLOBALS['ran_booster_test_safe_http_requests']  = array();
			$GLOBALS['ran_booster_test_safe_http_responses'] = array_merge( $metadata_responses(), $case['responses'] );
			try {
				$bridge->inspect_release( 'gh', $provider, 'plugin', $ref, '42', 'v1.2.3', 'stable' );
				self::fail( 'Expected redirect_blocked for ' . $label );
			} catch ( ProviderRequestFailed $failed ) {
				self::assertSame( 'redirect_blocked', $failed->failure->reason, $label );
			}
			self::assertCount( $case['expected_requests'], $GLOBALS['ran_booster_test_safe_http_requests'], $label );
			foreach ( $GLOBALS['ran_booster_test_temp_files'] as $temp_file ) {
				self::assertFileDoesNotExist( $temp_file, $label );
			}
		}
	}

	private function remove_temp_tree( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			return;
		}
		$items = scandir( $directory );
		if ( is_array( $items ) ) {
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$path = $directory . '/' . $item;
				if ( is_dir( $path ) ) {
					$this->remove_temp_tree( $path );
				} else {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up test-owned temp fixture file.
					unlink( $path );
				}
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up test-owned temp fixture directory.
		rmdir( $directory );
	}

	private function zip_bytes( string $entry_path, string $contents ): string {
		$path = tempnam( sys_get_temp_dir(), 'ran-zip-' );
		self::assertIsString( $path );
		$zip = new \ZipArchive();
		self::assertTrue( true === $zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );
		self::assertTrue( $zip->addFromString( $entry_path, $contents ) );
		self::assertTrue( $zip->close() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local test-owned ZIP bytes.
		$bytes = file_get_contents( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up local test-owned ZIP fixture.
		unlink( $path );
		self::assertIsString( $bytes );

		return $bytes;
	}
}
