<?php
/**
 * Integration tests for bundled GitHub provider registration, capabilities, and fixed-host compliance.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use Composer\InstalledVersions;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Activity\ActivityRequest;
use RAN\Activity\ActivityStore;
use RAN\Activity\BoundActivityReporter;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\BulkPackageActionService;
use RAN\Admin\CredentialSelfDestructPurger;
use RAN\Admin\GitHubSupplierNotice;
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\PackageUpdateProgressController;
use RAN\Admin\PortabilityController;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls;
use RAN\AdoptionIdentity;
use RAN\Booster;
use RAN\BoosterGitHubProvider\V1\CredentialPolicy as GitHubCredentialPolicy;
use RAN\BoosterGitHubProvider\V1\Diagnostics as GitHubDiagnostics;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\BoosterGitHubProvider\V1\WebhookPolicy as GitHubWebhookPolicy;
use RAN\BoosterServiceProvider;
use RAN\Dashboard;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentWorker;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Extension\ExtensionMetadata;
use RAN\Internal\CoreContainer;
use RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader;
use RAN\ManagedRepository;
use RAN\PackageArtifactLimit;
use RAN\PackageRepositoryRequestResolver;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\ManagedPackageBlueprintExporter;
use RAN\Portability\PortabilityApplicationService;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\ProviderNavigationPlacement;
use RAN\RepositoryProvider\CredentialValidator;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\RepositoryBranchLister;
use RAN\RepositoryProvider\RepositoryBranchListRequest;
use RAN\RepositoryProvider\RepositoryBrowser;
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
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseSourceBridge;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\ManagedReleaseUpdaterRegistrar;
use RAN\WordPress\SwitchToReleasesCheckStore;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseAdapter;
use RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater;

require_once dirname( __DIR__ ) . '/Admin/Interaction/AdminInteractionWordPressFunctions.php';
require_once __DIR__ . '/Support/RepositoryResolverWordPressFunctions.php';

if ( ! defined( 'ABSPATH' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
	define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
}

final class BuiltInGitHubRegistrationTest extends TestCase {

	private const DEFAULT_MAX_ARTIFACT_BYTES = 52_428_800;

	private const HEADER_MULTI_REJECTIONS = array(
		'package_update_uri_invalid',
		'release_version_mismatch',
		'archive_php_requirement_incompatible',
		'archive_wordpress_requirement_incompatible',
	);

	public function test_core_composition_preserves_fresh_services_shared_stores_and_late_dependencies(): void {
		[ $container ] = $this->boot_core_container();
		// Production seals the registry at plugins_loaded, before any consumer resolves.
		$container->make( ProviderRegistry::class )->seal();

		foreach ( array(
			CredentialSelfDestructPurger::class,
			ManagedPackageBlueprintExporter::class,
			BlueprintReviewer::class,
			BlueprintRepositoryVerifier::class,
			PackageUpdateProgressController::class,
			WordPressWorkerWakeup::class,
			DeploymentWorker::class,
			BulkPackageActionService::class,
			PortabilityApplicationService::class,
			PortabilityController::class,
		) as $type ) {
			$first = $container->make( $type );
			self::assertInstanceOf( $type, $first );
			self::assertNotSame( $first, $container->make( $type ), $type );
		}

		$registry = $container->make( ProviderRegistry::class );
		$secrets  = $container->make( SecretsFile::class );
		$container->bind( Dashboard::class, $this->createStub( Dashboard::class ) );
		$presenter = $container->make( ProviderSettingsPresenter::class );
		$notice    = ( new \ReflectionProperty( $presenter, 'github_supplier' ) )->getValue( $presenter );
		self::assertInstanceOf( GitHubSupplierNotice::class, $notice );
		self::assertSame( $registry, ( new \ReflectionProperty( $notice, 'providers' ) )->getValue( $notice ) );
		foreach ( array( $presenter, $container->make( ProviderProfileAdminController::class ) ) as $consumer ) {
			self::assertSame( $secrets, ( new \ReflectionProperty( $consumer, 'secrets' ) )->getValue( $consumer ) );
		}
		self::assertTrue( $container->make( AdminTabRegistry::class )->resolve( 'gh' )->is_provider() );
		$verifier = $container->make( BlueprintRepositoryVerifier::class );
		self::assertSame( $secrets, ( new \ReflectionProperty( $verifier, 'secrets' ) )->getValue( $verifier ) );
		self::assertSame( $registry, ( new \ReflectionProperty( $verifier, 'providers' ) )->getValue( $verifier ) );
		$controller  = $container->make( PortabilityController::class );
		$application = ( new \ReflectionProperty( $controller, 'application' ) )->getValue( $controller );
		self::assertInstanceOf( PortabilityApplicationService::class, $application );
		$consumer_verifier = ( new \ReflectionProperty( $application, 'verifier' ) )->getValue( $application );
		self::assertInstanceOf( BlueprintRepositoryVerifier::class, $consumer_verifier );

		$purger = $container->make( CredentialSelfDestructPurger::class );
		self::assertInstanceOf( CredentialSelfDestructPurger::class, $purger );
		$secrets_property = new \ReflectionProperty( $purger, 'secrets' );
		self::assertSame( $secrets, $secrets_property->getValue( $purger ) );
		$progress = $container->make( PackageUpdateProgressController::class );
		$wakeup   = $container->make( WordPressWorkerWakeup::class );
		self::assertInstanceOf( PackageUpdateProgressController::class, $progress );
		self::assertInstanceOf( WordPressWorkerWakeup::class, $wakeup );
		self::assertNotSame(
			( new \ReflectionProperty( $progress, 'attempts' ) )->getValue( $progress ),
			( new \ReflectionProperty( $wakeup, 'attempts' ) )->getValue( $wakeup )
		);

		$replacement = new SecretsFile( '/unused/composition-test.php' );
		$container->bind( SecretsFile::class, $replacement );
		$changed = $container->make( CredentialSelfDestructPurger::class );
		self::assertInstanceOf( CredentialSelfDestructPurger::class, $changed );
		self::assertSame( $replacement, $secrets_property->getValue( $changed ) );
		self::assertNotSame( $replacement, $secrets_property->getValue( $purger ) );

		$resolved = array();
		foreach ( array( PluginRepository::class, ThemeRepository::class ) as $type ) {
			$container->bind(
				$type,
				static function () use ( $type, &$resolved ): never {
					$resolved[] = $type;
					throw new \RuntimeException( 'Composition dependency unavailable: ' . $type );
				}
			);
		}
		try {
			$container->make( BlueprintReviewer::class );
			self::fail( 'A dependency construction failure must propagate.' );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( 'Composition dependency unavailable: ' . PluginRepository::class, $failure->getMessage() );
			self::assertSame( array( PluginRepository::class ), $resolved );
		}
	}

	public function test_activity_resolver_keeps_provider_repository_and_managed_subjects_distinct(): void {
		[ $container ] = $this->boot_core_container();
		$container->make( ProviderRegistry::class )->seal();
		$reporter = $container->make( ProviderRegistry::class )->activity_reporter( 'gh' );
		$capture  = ( new \ReflectionProperty( BoundActivityReporter::class, 'capture' ) )->getValue( $reporter );
		self::assertInstanceOf( \Closure::class, $capture );

		$provider = $capture( new ActivityRequest( 'gh.inspect' ) );
		self::assertSame( 'provider', $provider['subject_type'] );
		self::assertSame( 'gh', $provider['subject_identity'] );
		self::assertNull( $provider['adoption_token'] );

		$repository = new RepositoryReference( 'owner/example', '123', false, null );
		$unmanaged  = $capture( new ActivityRequest( 'gh.inspect', $repository ) );
		self::assertSame( 'repository', $unmanaged['subject_type'] );
		self::assertSame( '123', $unmanaged['subject_identity'] );
		self::assertNull( $unmanaged['adoption_token'] );
		self::assertNull( $capture( new ActivityRequest( 'gh.inspect', new RepositoryReference( 'owner/unresolved', null, false, null ) ) ) );

		$package = $this->createMock( Plugin::class );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_provider_repository_id' )->willReturn( '123' );
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->with( 'example/example.php' )->willReturn( $package );
		$container->bind( PluginRepository::class, $plugins );

		$token = AdoptionIdentity::create( 'gh', '123' );
		$package->method( 'get_adoption_token' )->willReturn( $token );
		$context  = array(
			'subject_type'     => 'plugin',
			'subject_identity' => 'example/example.php',
			'adoption_token'   => $token,
			'context'          => 'source-and-access',
			'purpose'          => 'branch.check',
			'provenance'       => 'core',
		);
		$evidence = $this->createMock( RepositoryBranchCheckEvidenceStore::class );
		$evidence->expects( self::once() )->method( 'activity_context' )->with( 'plugin', $package, 'branch.check' )->willReturn( $context );
		$container->bind( RepositoryBranchCheckEvidenceStore::class, $evidence );

		self::assertSame( $context, $capture( new ActivityRequest( 'gh.inspect', $repository, 'plugin', 'example/example.php' ) ) );
		self::assertNull(
			$capture( new ActivityRequest( 'gh.inspect', new RepositoryReference( 'owner/other', '124', false, null ), 'plugin', 'example/example.php' ) )
		);
	}

	public function test_core_registers_the_bundled_git_hub_aggregate_without_reading_credentials(): void {
		[ $container, $wpdb, $updater ] = $this->boot_core_container();
		self::assertSame( 0, $wpdb->site_key_reads, 'Registration must not read stored credentials or site keys.' );

		$registry = $container->make( ProviderRegistry::class );
		self::assertSame( array(), $registry->all() );
		$registry->seal();
		self::assertSame( ProviderRegistry::GITHUB_BUNDLED, $registry->github_supplier() );
		$provider = $registry->get( 'gh' );
		$metadata = $provider->get_metadata();

		foreach ( array(
			GitHubProvider::class,
			CredentialValidator::class,
			RepositoryBrowser::class,
			RepositoryBranchLister::class,
			ProviderCredentialPolicySupplier::class,
			WebhookNormalizer::class,
			RepositoryWebhookLifecycle::class,
			RepositoryReleaseSupport::class,
		) as $capability ) {
			self::assertInstanceOf( $capability, $provider );
		}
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
			ltrim( (string) InstalledVersions::getPrettyVersion( 'rocketsarenostalgic/booster-github' ), 'v' ),
			$metadata->extension->version
		);
		self::assertSame( 0, $wpdb->site_key_reads, 'Sealing and inspecting the bundled GitHub provider must perform zero credential store lookups.' );

		// Positive control: a real credential lookup through the registered SecretsFile hits SiteKeyStore.
		self::assertNull( $container->make( SecretsFile::class )->credentials_for( 'gh' )->credential_material( 'cred-1' ) );
		self::assertGreaterThan( 0, $wpdb->site_key_reads, 'Positive control: credential material lookup must increment site_key_reads.' );
		self::assertSame( 'https://github.com/RocketsAreNostalgic/ran-booster-github', $metadata->extension->homepage_url );
		self::assertSame( 'https://github.com/RocketsAreNostalgic/ran-booster-github/issues', $metadata->extension->support_url );
		self::assertFalse( property_exists( $metadata->extension, 'short_label' ) );
		self::assertNull( $metadata->extension->icon_paths );
		self::assertSame( '0 0 24 24', $metadata->extension->icon_view_box );
		self::assertSame( '#1f2328', $metadata->extension->primary_color );
		self::assertSame( '#526576', $metadata->extension->secondary_color );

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

		[ $container ] = $this->boot_core_container();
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

		[ $container ] = $this->boot_core_container();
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
		$provider   = $this->create_github_provider();
		$repository = new RepositoryReference( 'owner/example', '123456', false, null );
		self::assertInstanceOf( RepositoryBranchLister::class, $provider );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->http_response( 200, $this->github_repo_json() ),
				$this->http_response( 200, '[{"name":"main"},{"name":"release/beta"}]' ),
			)
		);
		$result = $provider->list_branches( new RepositoryBranchListRequest( $repository ) );
		self::assertSame( array( 'main', 'release/beta' ), $result->branches );
		self::assertSame( 'main', $result->default_branch );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array( $this->http_response( 200, $this->github_repo_json( 'owner/example', 999999 ) ) )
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
		$github   = $this->create_github_provider();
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
			array( $this->http_response( 200, $this->github_repo_json( 'owner/repo', 42 ) ) )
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
		$updater  = $this->boot_real_broker( $this->release_management_support_files() );
		$provider = $this->create_github_provider();
		$bridge   = new ManagedReleaseSourceBridge(
			new ManagedReleaseUpdaterRegistrar( $updater ),
			static fn (): int => self::DEFAULT_MAX_ARTIFACT_BYTES,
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

		$facade = new NativeProspectiveReleaseFacade(
			$resolver,
			$executor,
			$plugins,
			$this->createStub( ThemeRepository::class ),
			$lock,
			$registry,
			can_manage: static fn (): bool => true,
			current_user_id: static fn (): int => 7,
			source_guard: $this->create_empty_source_guard(),
			unresolved_attempt: static fn (): bool => false,
			destination_exists: static fn (): bool => false,
			release_bridge: $bridge
		);

		$repo_request = array(
			'provider'               => 'gh',
			'repository'             => 'owner/example',
			'provider_repository_id' => '123456',
		);
		$repo_json    = $this->github_repo_json();

		// 1. Real listing emits publication_immutable (true|false), provenance_verified (null), and asset binding.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array( $this->http_response( 200, $repo_json ) ) );
		$listed_v123                                     = $this->github_release_json( 'example.zip', strlen( $listed_zip ), 'sha256:' . $listed_sha, 55, 42, 'v1.2.3', false );
		$listed_v122                                     = $this->github_release_json( 'example.zip', strlen( $listed_zip ), 'sha256:' . $listed_sha, 54, 41, 'v1.2.2', true );
		$GLOBALS['ran_booster_test_safe_http_responses'] = array(
			$this->http_response( 200, '[' . $listed_v123 . ',' . $listed_v122 . ']' ),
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

		// Mutable listing triggers the non-immutable Automatic warning; immutable listing with null provenance does not.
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

		// 2. Stripped listing proof or stripped artifact evidence fails closed with 0 downloads.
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
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array( $this->http_response( 200, $repo_json ) ) );
		$GLOBALS['ran_booster_test_safe_http_requests']  = array();
		$GLOBALS['ran_booster_test_temp_files']          = array();
		$swapped_release                                 = $this->github_release_json( 'example.zip', strlen( $swapped_zip ), 'sha256:' . $swapped_sha, 56, 42, 'v1.2.3', false );
		$GLOBALS['ran_booster_test_safe_http_responses'] = $this->release_inspect_responses( $repo_json, $swapped_release, $swapped_zip );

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

		// 3. Real updater preserves package_type_mismatch on inspect_release and acquire_release_one_shot.
		$repository                                      = new RepositoryReference( 'owner/example', '123456', false, null );
		$theme_body                                      = $this->github_release_json( 'example.zip', strlen( $theme_zip ), 'sha256:' . $theme_sha, 57 );
		$GLOBALS['ran_booster_test_safe_http_responses'] = $this->release_inspect_responses( $repo_json, $theme_body, $theme_zip );
		try {
			$bridge->inspect_release( 'gh', $provider, 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'inspect_release must preserve package_type_mismatch.' );
		} catch ( RepositoryReleaseRejected $rejected ) {
			self::assertSame( 'package_type_mismatch', $rejected->primary_reason() );
		}
		$GLOBALS['ran_booster_test_safe_http_responses'] = $this->release_inspect_responses( $repo_json, $theme_body, $theme_zip );
		try {
			$bridge->acquire_release_one_shot( 'gh', $provider, 'plugin', $repository, '42', 'v1.2.3', 'stable' );
			self::fail( 'acquire_release_one_shot must preserve package_type_mismatch.' );
		} catch ( RepositoryReleaseRejected $rejected ) {
			self::assertSame( 'package_type_mismatch', $rejected->primary_reason() );
		}

		// 4. Real updater propagates 409 repository_identity_changed on inspect_release and acquire_release_one_shot.
		$changed_repo                                    = array( $this->http_response( 200, $this->github_repo_json( 'owner/example', 999999 ) ) );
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
		$plugin_dir = sys_get_temp_dir() . '/ran-switch-e2e-' . bin2hex( random_bytes( 6 ) );
		try {
			[ $provider, $facade, $bridge ] = $this->real_github_switch_world( $plugin_dir );

			$bad_zip      = $this->multi_failing_plugin_zip( 'example/example.php' );
			$repo_json    = $this->github_repo_json();
			$release_json = $this->github_release_json( 'example.zip', strlen( $bad_zip ), 'sha256:' . hash( 'sha256', $bad_zip ) );
			$repository   = new RepositoryReference( 'owner/example', '123456', false, null );

			// 1. Real GitHubProvider::inspect_release() preserves every rejection from ran/wp-release-updater in check order.
			$GLOBALS['ran_booster_test_safe_http_responses'] = $this->release_inspect_responses( $repo_json, $release_json, $bad_zip );
			try {
				$bridge->inspect_release( 'gh', $provider, 'plugin', $repository, '42', 'v1.2.3', 'stable' );
				self::fail( 'inspect_release must report all four header/compatibility rejections together.' );
			} catch ( RepositoryReleaseRejected $rejected ) {
				self::assertSame( self::HEADER_MULTI_REJECTIONS, $rejected->reasons() );
			}

			// 2. Real GitHubProvider -> NativeReleaseTrackingFacade -> SwitchToReleasesCheckStore -> ReleaseManagementDisplay.
			$GLOBALS['ran_booster_test_safe_http_responses'] = array_merge(
				array( $this->http_response( 200, '[' . $release_json . ']' ) ),
				$this->release_inspect_responses( $repo_json, $release_json, $bad_zip )
			);

			$result = $facade->check_switch_readiness( 'plugin', 'example/example.php', 3, 'stable' );
			self::assertTrue( $result['successful'] );
			self::assertSame( 'checked', $result['code'] );
			self::assertSame( 'package_update_uri_invalid', $result['failure_reason'] );
			self::assertSame( self::HEADER_MULTI_REJECTIONS, $result['failure_reasons'] );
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
			$stored    = $this->persist_and_read_switch_check( $facade, $result, $readiness );
			self::assertSame( self::HEADER_MULTI_REJECTIONS, $stored['rejections'] ?? null );
			self::assertFalse( $stored['is_ready'] );
			self::assertSame( 4, $stored['passed_count'] );
			self::assertSame( 'zip_folder', $readiness['gates'][4]['key'] );
			self::assertSame( 'is-pending', $readiness['gates'][4]['state'] );
			self::assertFalse( $readiness['gates'][4]['passed'] );

			$html = $this->render_release_settings( 'branch', $status, kept_switch_check: $stored, switch_releases_open: true );
			self::assertStringContainsString( '4 of 8 ready', $html );
			self::assertStringContainsString( 'class="ran-booster-readiness-item is-pending" data-ran-booster-readiness-gate="zip_folder"', $html );
			self::assertStringContainsString( 'class="ran-booster-readiness-item is-error" data-ran-booster-readiness-gate="update_uri_header"', $html );
			self::assertStringContainsString( 'class="ran-booster-readiness-item is-error" data-ran-booster-readiness-gate="version_header"', $html );
			self::assertStringContainsString( 'class="ran-booster-readiness-item is-error" data-ran-booster-readiness-gate="site_compatibility"', $html );
			self::assertStringContainsString( 'The release ZIP requires WordPress 99.0 (this site runs WordPress 6.8.0). The release ZIP requires PHP 99.0 (this site runs PHP ', $html );
			self::assertStringContainsString( 'Fix the 3 failed items, then Recheck.', $html );
		} finally {
			$this->remove_temp_tree( $plugin_dir );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_bundled_git_hub_wrong_folder_with_header_failures_does_not_mark_zip_folder_passed(): void {
		$plugin_dir = sys_get_temp_dir() . '/ran-switch-wrong-e2e-' . bin2hex( random_bytes( 6 ) );
		try {
			[ , $facade ] = $this->real_github_switch_world( $plugin_dir );

			$wrong_zip    = $this->multi_failing_plugin_zip( 'wrong/wrong.php', 'Wrong Folder Plugin' );
			$repo_json    = $this->github_repo_json();
			$release_json = $this->github_release_json( 'wrong.zip', strlen( $wrong_zip ), 'sha256:' . hash( 'sha256', $wrong_zip ) );

			$GLOBALS['ran_booster_test_safe_http_responses'] = array_merge(
				array( $this->http_response( 200, '[' . $release_json . ']' ) ),
				$this->release_inspect_responses( $repo_json, $release_json, $wrong_zip )
			);

			$result = $facade->check_switch_readiness( 'plugin', 'example/example.php', 3, 'stable' );
			self::assertTrue( $result['successful'] );
			self::assertSame( 'checked', $result['code'] );
			self::assertSame( self::HEADER_MULTI_REJECTIONS, $result['failure_reasons'] );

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
		} finally {
			$this->remove_temp_tree( $plugin_dir );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_bundled_git_hub_terminal_invalid_asset_size_preserves_sibling_digest_missing_end_to_end(): void {
		$plugin_dir = sys_get_temp_dir() . '/ran-switch-size-e2e-' . bin2hex( random_bytes( 6 ) );
		try {
			[ , $facade ] = $this->real_github_switch_world( $plugin_dir );

			$repo_json    = $this->github_repo_json();
			$release_json = $this->github_release_json( 'example.zip', 0, 'sha256:malformed' );

			$GLOBALS['ran_booster_test_safe_http_responses'] = array(
				$this->http_response( 200, '[' . $release_json . ']' ),
				$this->http_response( 200, $repo_json ),
				$this->http_response( 200, $release_json ),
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

			$stored = $this->persist_and_read_switch_check( $facade, $result, $readiness );
			self::assertSame( array( 'invalid_release', 'digest_missing' ), $stored['rejections'] ?? null );

			$html = $this->render_release_settings( 'branch', $status, kept_switch_check: $stored, switch_releases_open: true );
			self::assertStringContainsString( 'The release ZIP has no published digest.', $html );
		} finally {
			$this->remove_temp_tree( $plugin_dir );
		}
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

			$repo_json    = $this->github_repo_json();
			$release_json = $this->github_release_json( 'example.zip', 60_000_000, 'sha256:malformed' );

			$GLOBALS['ran_booster_test_safe_http_responses'] = array(
				$this->http_response( 200, '[' . $release_json . ']' ),
				$this->http_response( 200, $repo_json ),
				$this->http_response( 200, $release_json ),
			);

			// 1. Execute a real managed update check through the actual pinned NativePackageUpdater + real GitHubReleaseService.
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

			$html = $this->render_release_settings( 'release_asset', $status, last_check: $last_check );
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

			// 1. Exercise real GitHubReleaseService::inspect() on a multi-failing ZIP to capture the exact live ReleaseFailure with all 4 header rejection codes.
			$bad_zip      = $this->multi_failing_plugin_zip( 'wrong/wrong.php', 'Wrong Folder Plugin' );
			$repo_json    = $this->github_repo_json();
			$release_json = $this->github_release_json( 'wrong.zip', strlen( $bad_zip ), 'sha256:' . hash( 'sha256', $bad_zip ) );
			$GLOBALS['ran_booster_test_safe_http_responses'] = $this->release_inspect_responses( $repo_json, $release_json, $bad_zip );

			$php_runtime  = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
			$service      = GitHubReleaseSource::create_service(
				array(
					'canonical_repository_locator' => 'owner/example',
					'canonical_update_uri'         => 'https://github.com/owner/example',
					'maximum_artifact_bytes'       => self::DEFAULT_MAX_ARTIFACT_BYTES,
					'php_runtime_version'          => $php_runtime,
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

			// 2. Drive the actual pinned NativePackageUpdater through a managed check emitting that exact live ReleaseFailure.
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

			$updater = NativePackageUpdater::from_configuration(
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
					'maximum_artifact_bytes'       => self::DEFAULT_MAX_ARTIFACT_BYTES,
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
					'maximum_artifact_bytes'     => self::DEFAULT_MAX_ARTIFACT_BYTES,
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

			self::assertCount( 1, $connection->rows );
			$last_check = $registrar->last_check( 'plugin', 'example/example.php' );
			self::assertIsArray( $last_check );
			self::assertSame( 'rejected', $last_check['status'] );
			self::assertSame( 'candidate_rejected', $last_check['reason'] );
			self::assertSame( self::HEADER_MULTI_REJECTIONS, $last_check['rejections'] ?? null );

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

			$html = $this->render_release_settings( 'release_asset', $status, last_check: $last_check );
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

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_real_github_provider_release_descriptor_follows_cross_host_302_and_strips_auth_through_bundled_updater(): void {
		$updater = $this->boot_real_broker();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated release-updater custody requires the direct filesystem double.
		$GLOBALS['wp_filesystem'] = new \WP_Filesystem_Direct();

		$token       = 'ghp_' . str_repeat( 't', 36 );
		$credentials = new class( $token ) implements ProviderCredentialStore {
			public function __construct( #[\SensitiveParameter] private string $token ) {}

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
		$provider    = $this->create_github_provider( $credentials );
		$bridge      = new ManagedReleaseSourceBridge(
			new ManagedReleaseUpdaterRegistrar( $updater ),
			static fn (): int => self::DEFAULT_MAX_ARTIFACT_BYTES,
			static fn (): bool => true
		);
		$ref         = new RepositoryReference( 'acme/plugin', '12345', true, 'cred_private' );

		$zip_bytes  = $this->zip_bytes(
			'plugin/plugin.php',
			"<?php\n/*\nPlugin Name: Acme Plugin\nVersion: 1.2.3\nRequires at least: 6.5\nRequires PHP: 8.2\nUpdate URI: https://github.com/acme/plugin\n*/\n"
		);
		$zip_sha256 = hash( 'sha256', $zip_bytes );
		$repo_json  = $this->github_repo_json( 'acme/plugin', 12345, true );
		$rel_json   = $this->github_release_json( 'plugin.zip', strlen( $zip_bytes ), 'sha256:' . $zip_sha256, 99, 42, 'v1.2.3', true, 'acme/plugin' );

		$metadata_responses = fn (): array => array(
			$this->http_response( 200, $repo_json ),
			$this->http_response( 200, $rel_json ),
			$this->http_response( 200, str_repeat( 'a', 40 ) ),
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
				$this->http_response( 302, '', array( 'Location' => $redirect_url ) ),
				$this->http_stream_response( $zip_bytes ),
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
		$negative_cases = array(
			'http_downgrade' => array(
				'responses'         => array( $this->http_response( 302, '', array( 'Location' => 'http://release-assets.githubusercontent.com/plugin.zip' ) ) ),
				'expected_requests' => 4,
			),
			'loopback_ip'    => array(
				'responses'         => array( $this->http_response( 302, '', array( 'Location' => 'https://127.0.0.1/plugin.zip' ) ) ),
				'expected_requests' => 4,
			),
			'too_many_hops'  => array(
				'responses'         => array_map(
					fn ( int $hop ): array => $this->http_response( 302, '', array( 'Location' => 'https://release-assets.githubusercontent.com/hop/' . $hop ) ),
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

	private function install_wpdb_prefix(): HostSelectionDatabase {
		$wpdb = new HostSelectionDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core composition and source guard require the WordPress table prefix.
		$GLOBALS['wpdb'] = $wpdb;

		return $wpdb;
	}

	/** @return array{0: CoreContainer, 1: HostSelectionDatabase, 2: object} */
	private function boot_core_container(): array {
		$container = new CoreContainer();
		$runtime   = new Booster( $container );
		$wpdb      = $this->install_wpdb_prefix();
		$updater   = require dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';
		self::assertIsObject( $updater );
		( new BoosterServiceProvider() )->register( $container, $runtime, $updater, $wpdb->basename );

		return array( $container, $wpdb, $updater );
	}

	private function create_github_provider( ?ProviderCredentialStore $credentials = null ): GitHubProvider {
		$provider = GitHubProvider::create(
			$credentials ?? new RepositoryResolverSecretsStub(),
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			static fn (): bool => true,
			static fn (): int => self::DEFAULT_MAX_ARTIFACT_BYTES
		);
		self::assertInstanceOf( GitHubProvider::class, $provider );

		return $provider;
	}

	private function create_empty_source_guard(): RepositorySourceGuard {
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

		return new RepositorySourceGuard( $source_guard_db, $this->createStub( Database::class ) );
	}

	/** @return list<string> */
	private function release_management_support_files(): array {
		$tests_root = dirname( __DIR__ );

		return array(
			$tests_root . '/Admin/ReleaseManagement/Support/ReleaseManagementWordPressFunctions.php',
			$tests_root . '/Deployment/PackageMutationGuardWordPressFunctions.php',
			$tests_root . '/Settings/GeneralPreferenceStoreWordPressFunctions.php',
			$tests_root . '/Support/RepositoryAdminWordPressFunctions.php',
		);
	}

	/** @param list<string> $extra_support_files */
	private function boot_real_broker( array $extra_support_files = array() ): object {
		if ( ! defined( 'RAN_BOOSTER_GITHUB_REAL_BROKER_TEST' ) ) {
			define( 'RAN_BOOSTER_GITHUB_REAL_BROKER_TEST', true );
		}
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		foreach ( $extra_support_files as $support_file ) {
			require_once $support_file;
		}
		require_once __DIR__ . '/GitHubExternalExtensionWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated broker activation requires WordPress globals.
		$GLOBALS['wp_version'] = '6.8.0';
		$this->install_wpdb_prefix();
		$GLOBALS['ran_booster_test_temp_files']                  = array();
		$GLOBALS['ran_booster_test_safe_http_requests']          = array();
		$GLOBALS['ran_booster_test_safe_http_responses']         = array();
		$GLOBALS['ran_booster_prospective_options']              = array();
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$updater = require dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';
		self::assertIsObject( $updater );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise the WordPress core after_setup_theme hook that activates the release-updater broker.
		do_action( 'after_setup_theme' );

		return $updater;
	}

	private function create_installed_plugin_fixture( string $plugin_dir ): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process defines WordPress plugin root for the fixture.
			define( 'WP_PLUGIN_DIR', $plugin_dir );
		}
		if ( ! is_dir( $plugin_dir . '/example' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp plugin fixture directory.
			mkdir( $plugin_dir . '/example', 0700, true );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create isolated installed plugin header fixture.
		file_put_contents(
			$plugin_dir . '/example/example.php',
			"<?php\n/*\n * Plugin Name: Example Plugin\n * Version: 1.0.0\n * Update URI: https://github.com/owner/example\n */\n"
		);
	}

	/** @return array{0: GitHubProvider, 1: NativeReleaseTrackingFacade, 2: ManagedReleaseSourceBridge} */
	private function real_github_switch_world( string $plugin_dir ): array {
		$this->create_installed_plugin_fixture( $plugin_dir );
		$updater  = $this->boot_real_broker( $this->release_management_support_files() );
		$provider = $this->create_github_provider();
		$bridge   = new ManagedReleaseSourceBridge(
			new ManagedReleaseUpdaterRegistrar( $updater ),
			static fn (): int => self::DEFAULT_MAX_ARTIFACT_BYTES,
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
		$guard           = $this->create_empty_source_guard();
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
		$facade          = new NativeReleaseTrackingFacade(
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
		$this->create_installed_plugin_fixture( $plugin_dir );
		$support_files   = $this->release_management_support_files();
		$support_files[] = dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
		$updater         = $this->boot_real_broker( $support_files );

		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );

		$provider = $this->create_github_provider();
		$bridge   = new ManagedReleaseSourceBridge(
			new ManagedReleaseUpdaterRegistrar( $updater ),
			static fn (): int => self::DEFAULT_MAX_ARTIFACT_BYTES,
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
			public function __construct( private ManagedReleaseConfiguration $config ) {}

			public function configuration( string $type, string $identifier ): ?ManagedReleaseConfiguration {
				return 'plugin' === $type && 'example/example.php' === $identifier ? $this->config : null;
			}
		};

		$lock     = $this->createStub( WordPressUpdaterLock::class );
		$registry = new ProviderRegistry( array( $provider ) );
		$registry->seal();
		$guard      = $this->create_empty_source_guard();
		$connection = new InMemoryActivityConnection();
		$activity   = new ActivityStore( $connection );
		$registrar  = new ManagedReleaseTargetRegistrar( $plugins, $themes, $store, $lock, $registry, $guard, activity: $activity, release_bridge: $bridge );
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

	/**
	 * @param array<string, string> $headers
	 * @return array{response: array{code: int}, headers: array<string, string>, body: string}
	 */
	private function http_response( int $code, string $body = '', array $headers = array() ): array {
		return array(
			'response' => array( 'code' => $code ),
			'headers'  => $headers,
			'body'     => $body,
		);
	}

	/** @return array{response: array{code: int}, headers: array<string, string>, body: string, stream_bytes: string} */
	private function http_stream_response( string $bytes ): array {
		return array(
			'response'     => array( 'code' => 200 ),
			'headers'      => array(),
			'body'         => '',
			'stream_bytes' => $bytes,
		);
	}

	private function github_repo_json( string $full_name = 'owner/example', int $id = 123456, bool $is_private = false ): string {
		$encoded = wp_json_encode(
			array(
				'id'             => $id,
				'full_name'      => $full_name,
				'private'        => $is_private,
				'default_branch' => 'main',
			)
		);
		self::assertIsString( $encoded );

		return $encoded;
	}

	private function github_release_json(
		string $asset_name,
		int $asset_size,
		string $digest,
		int $asset_id = 55,
		int $release_id = 42,
		string $tag = 'v1.2.3',
		bool $immutable = true,
		string $repo = 'owner/example'
	): string {
		$encoded = wp_json_encode(
			array(
				'id'           => $release_id,
				'tag_name'     => $tag,
				'html_url'     => 'https://github.com/' . $repo . '/releases/tag/' . $tag,
				'draft'        => false,
				'prerelease'   => false,
				'published_at' => '2026-12-10T00:00:00Z',
				'immutable'    => $immutable,
				'assets'       => array(
					array(
						'id'                   => $asset_id,
						'name'                 => $asset_name,
						'state'                => 'uploaded',
						'size'                 => $asset_size,
						'digest'               => $digest,
						'url'                  => 'https://api.github.com/repos/' . $repo . '/releases/assets/' . $asset_id,
						'browser_download_url' => 'https://github.com/' . $repo . '/releases/download/' . $tag . '/' . $asset_name,
					),
				),
			)
		);
		self::assertIsString( $encoded );

		return $encoded;
	}

	/** @return list<array<string, mixed>> */
	private function release_inspect_responses( string $repo_json, string $release_json, string $zip_bytes ): array {
		return array(
			$this->http_response( 200, $repo_json ),
			$this->http_response( 200, $release_json ),
			$this->http_response( 200, str_repeat( 'b', 40 ) ),
			$this->http_stream_response( $zip_bytes ),
		);
	}

	/**
	 * @param array<string, mixed> $result
	 * @param array<string, mixed> $readiness
	 * @return array{checked_at: int, channel: 'prerelease'|'stable', release_tag: string, release_version: string, passed_count: int, total_count: int, is_ready: bool, gates: list<array{key: string, label: string, state: 'is-error'|'is-neutral'|'is-ok'|'is-pending'|'is-warning', passed: bool, message: string, fix_url: string|null, fix_label: string|null}>, rejections?: list<string>}
	 */
	private function persist_and_read_switch_check( NativeReleaseTrackingFacade $facade, array $result, array $readiness ): array {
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

		return $stored;
	}

	/**
	 * @param array{checked_at: int, channel: 'prerelease'|'stable', release_tag: string, release_version: string, passed_count: int, total_count: int, is_ready: bool, gates: list<array{key: string, label: string, state: 'is-error'|'is-neutral'|'is-ok'|'is-pending'|'is-warning', passed: bool, message: string, fix_url: string|null, fix_label: string|null}>, rejections?: list<string>}|null $kept_switch_check
	 * @param array{id: int, status: string, reason: string, checked_at: int, rejections?: list<string>}|null $last_check
	 */
	private function render_release_settings(
		string $source,
		ReleaseTrackingStatus $status,
		?array $kept_switch_check = null,
		?array $last_check = null,
		bool $switch_releases_open = false
	): string {
		$projection = new PackageProjection( $source, 'plugin', 3, '', 'main' );
		$display    = new ReleaseManagementDisplay();
		ob_start();
		$display->render_settings(
			$projection,
			$status,
			$projection->settings_url(),
			'stable',
			last_check: $last_check,
			kept_switch_check: $kept_switch_check,
			switch_releases_open: $switch_releases_open
		);

		return (string) ob_get_clean();
	}

	private function multi_failing_plugin_zip( string $entry_path, string $plugin_name = 'Example Plugin' ): string {
		return $this->zip_bytes(
			$entry_path,
			"<?php\n/*\n * Plugin Name: " . $plugin_name . "\n * Version: 9.9.9\n * Update URI: https://github.com/other/example\n * Requires at least: 99.0\n * Requires PHP: 99.0\n */\n"
		);
	}

	private function remove_temp_tree( string $directory ): void {
		if ( ! is_link( $directory ) && is_dir( $directory ) ) {
			$items = scandir( $directory );
			if ( is_array( $items ) ) {
				foreach ( $items as $item ) {
					if ( '.' !== $item && '..' !== $item ) {
						$this->remove_temp_tree( $directory . '/' . $item );
					}
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up test-owned temp fixture directory.
			rmdir( $directory );
			return;
		}
		if ( is_link( $directory ) || is_file( $directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up test-owned temp fixture file or symlink.
			unlink( $directory );
		}
	}

	private function zip_bytes( string $entry_path, string $contents ): string {
		$path = tempnam( sys_get_temp_dir(), 'ran-zip-' );
		self::assertIsString( $path );
		try {
			$zip = new \ZipArchive();
			self::assertTrue( true === $zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );
			self::assertTrue( $zip->addFromString( $entry_path, $contents ) );
			self::assertTrue( $zip->close() );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local test-owned ZIP bytes.
			$bytes = file_get_contents( $path );
			self::assertIsString( $bytes );

			return $bytes;
		} finally {
			if ( is_link( $path ) || is_file( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up local test-owned ZIP fixture.
				unlink( $path );
			}
		}
	}
}
