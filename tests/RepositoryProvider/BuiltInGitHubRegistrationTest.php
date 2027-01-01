<?php
/**
 * Integration tests for bundled GitHub provider registration, capabilities, and fixed-host compliance.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use Composer\InstalledVersions;
use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\Activity\{ActivityRequest, ActivityStore};
use RAN\AddOn\ReleaseTracking\{NativeProspectiveReleaseFacade, NativeReleaseTrackingFacade, ReleaseTrackingStatus};
use RAN\Admin\{AdminTabRegistry, BulkPackageActionService, CredentialSelfDestructPurger, GitHubSupplierNotice, PackageStatusProjection, PackageUpdateProgressController, PortabilityController, ProviderProfileAdminController, ProviderSettingsPresenter};
use RAN\Admin\ReleaseManagement\{ReleaseManagementControls, ReleaseManagementDisplay};
use RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls;
use RAN\{AdoptionIdentity, Booster, BoosterServiceProvider, Dashboard, ManagedRepository, PackageArtifactLimit, PackageRepositoryRequestResolver, PackageSource, Plugin};
use RAN\BoosterGitHubProvider\V1\{CredentialPolicy as GitHubCredentialPolicy, Diagnostics as GitHubDiagnostics, GitHubProvider, WebhookPolicy as GitHubWebhookPolicy};
use RAN\Deployment\{DeploymentPolicy, DeploymentWorker, RepositoryBranchCheckEvidenceStore, WordPressWorkerWakeup};
use RAN\Extension\ExtensionMetadata;
use RAN\Internal\CoreContainer;
use RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader;
use RAN\Portability\{BlueprintRepositoryVerifier, BlueprintReviewer, ManagedPackageBlueprintExporter, PortabilityApplicationService};
use RAN\RepositoryProvider\Admin\{ProviderAdminMetadata, ProviderNavigationPlacement};
use RAN\RepositoryProvider\{CredentialValidator, ProviderCredentialPolicySupplier, ProviderCredentialStore, ProviderRegistry, ProviderRequestFailed, ProviderSecretPolicyCatalog, RepositoryBranchLister, RepositoryBranchListRequest, RepositoryBrowser, RepositoryLookupRequest, RepositoryReference, RepositoryReleaseRejected, RepositoryReleaseSupport, RepositoryWebhookLifecycle, WebhookNormalizer};
use RAN\Secrets\SecretsFile;
use RAN\Storage\{Database, PluginRepository, RepositorySourceGuard, ThemeRepository};
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\Tests\Admin\ReleaseManagement\Support\PackageProjection;
use RAN\Tests\RepositoryProvider\Support\{EmptyAuthenticatedWebhookDeliveryEvidenceReader, RepositoryResolverSecretsStub};
use RAN\Tests\Support\{AssertsExceptions, InMemoryWpdb, TempDirectoryTrait};
use RAN\WordPress\{ManagedReleaseConfiguration, ManagedReleaseSourceBridge, ManagedReleaseStore, ManagedReleaseTargetRegistrar, ManagedReleaseUpdaterRegistrar, SwitchToReleasesCheckStore, WordPressUpdaterLock};
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Contract\{IdentityDescriptor, ReleaseAdapter};
use RAN\WPReleaseUpdater\V1\Provider\GitHub\GitHubReleaseSource;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater;

require_once dirname( __DIR__ ) . '/Admin/Interaction/AdminInteractionWordPressFunctions.php';
require_once __DIR__ . '/Support/RepositoryResolverWordPressFunctions.php';

if ( ! defined( 'ABSPATH' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
	define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
}

/** Verifies bundled GitHub provider wiring, capability contracts, fixed-host policy, and release-updater E2E flows. */
final class BuiltInGitHubRegistrationTest extends TestCase {
	use AssertsExceptions;
	use TempDirectoryTrait;

	private const DEFAULT_MAX_ARTIFACT_BYTES = 52_428_800;
	private const EXAMPLE_PLUGIN_FILE        = 'example/example.php';
	private const EXAMPLE_REPO               = 'owner/example';
	private const EXAMPLE_REPO_ID            = '123456';
	private const EXAMPLE_UPDATE_URI         = 'https://github.com/owner/example';

	private const HEADER_MULTI_REJECTIONS = array(
		'package_update_uri_invalid',
		'release_version_mismatch',
		'archive_php_requirement_incompatible',
		'archive_wordpress_requirement_incompatible',
	);

	private const HEADER_MULTI_REJECTION_HTML_GATES = array(
		'zip_folder'         => 'is-pending',
		'update_uri_header'  => 'is-error',
		'version_header'     => 'is-error',
		'site_compatibility' => 'is-error',
	);

	public function test_core_composition_preserves_fresh_services_shared_stores_and_late_dependencies(): void {
		[ $container ] = $this->boot_core_container();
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
		$notice    = self::read_property( $presenter, 'github_supplier' );
		self::assertInstanceOf( GitHubSupplierNotice::class, $notice );
		self::assertSame( $registry, self::read_property( $notice, 'providers' ) );
		$verifier = $container->make( BlueprintRepositoryVerifier::class );
		$purger   = $container->make( CredentialSelfDestructPurger::class );
		foreach ( array( $presenter, $container->make( ProviderProfileAdminController::class ), $verifier, $purger ) as $consumer ) {
			self::assertSame( $secrets, self::read_property( $consumer, 'secrets' ) );
		}
		self::assertTrue( $container->make( AdminTabRegistry::class )->resolve( 'gh' )->is_provider() );
		self::assertSame( $registry, self::read_property( $verifier, 'providers' ) );

		$application = self::read_property( $container->make( PortabilityController::class ), 'application' );
		self::assertInstanceOf( PortabilityApplicationService::class, $application );
		self::assertInstanceOf( BlueprintRepositoryVerifier::class, self::read_property( $application, 'verifier' ) );
		self::assertNotSame(
			self::read_property( $container->make( PackageUpdateProgressController::class ), 'attempts' ),
			self::read_property( $container->make( WordPressWorkerWakeup::class ), 'attempts' )
		);

		$replacement = new SecretsFile( '/unused/composition-test.php' );
		$container->bind( SecretsFile::class, $replacement );
		self::assertSame( $replacement, self::read_property( $container->make( CredentialSelfDestructPurger::class ), 'secrets' ) );
		self::assertNotSame( $replacement, self::read_property( $purger, 'secrets' ) );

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
		self::assert_throws( \RuntimeException::class, static fn (): mixed => $container->make( BlueprintReviewer::class ), 'A dependency construction failure must propagate.', 'Composition dependency unavailable: ' . PluginRepository::class );
		self::assertSame( array( PluginRepository::class ), $resolved );
	}

	public function test_activity_resolver_keeps_provider_repository_and_managed_subjects_distinct(): void {
		[ $container ] = $this->boot_core_container();
		$container->make( ProviderRegistry::class )->seal();
		$capture = self::read_property( $container->make( ProviderRegistry::class )->activity_reporter( 'gh' ), 'capture' );
		self::assertInstanceOf( \Closure::class, $capture );

		$provider = $capture( new ActivityRequest( 'gh.inspect' ) );
		self::assertIsArray( $provider );
		self::assertSame( array( 'provider', 'gh', null ), array( $provider['subject_type'], $provider['subject_identity'], $provider['adoption_token'] ) );

		$repository = new RepositoryReference( self::EXAMPLE_REPO, '123', false, null );
		$unmanaged  = $capture( new ActivityRequest( 'gh.inspect', $repository ) );
		self::assertIsArray( $unmanaged );
		self::assertSame( array( 'repository', '123', null ), array( $unmanaged['subject_type'], $unmanaged['subject_identity'], $unmanaged['adoption_token'] ) );
		self::assertNull( $capture( new ActivityRequest( 'gh.inspect', new RepositoryReference( 'owner/unresolved', null, false, null ) ) ) );

		$token   = AdoptionIdentity::create( 'gh', '123' );
		$package = $this->createMock( Plugin::class );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_provider_repository_id' )->willReturn( '123' );
		$package->method( 'get_adoption_token' )->willReturn( $token );
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->with( self::EXAMPLE_PLUGIN_FILE )->willReturn( $package );
		$container->bind( PluginRepository::class, $plugins );

		$context  = self::assoc( subject_type: 'plugin', subject_identity: self::EXAMPLE_PLUGIN_FILE, adoption_token: $token, context: 'source-and-access', purpose: 'branch.check', provenance: 'core' );
		$evidence = $this->createMock( RepositoryBranchCheckEvidenceStore::class );
		$evidence->expects( self::once() )->method( 'activity_context' )->with( 'plugin', $package, 'branch.check' )->willReturn( $context );
		$container->bind( RepositoryBranchCheckEvidenceStore::class, $evidence );

		self::assertSame( $context, $capture( new ActivityRequest( 'gh.inspect', $repository, 'plugin', self::EXAMPLE_PLUGIN_FILE ) ) );
		self::assertNull( $capture( new ActivityRequest( 'gh.inspect', new RepositoryReference( 'owner/other', '124', false, null ), 'plugin', self::EXAMPLE_PLUGIN_FILE ) ) );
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

		foreach ( array( GitHubProvider::class, CredentialValidator::class, RepositoryBrowser::class, RepositoryBranchLister::class, ProviderCredentialPolicySupplier::class, WebhookNormalizer::class, RepositoryWebhookLifecycle::class, RepositoryReleaseSupport::class ) as $capability ) {
			self::assertInstanceOf( $capability, $provider );
		}
		self::assertSame( $provider, $registry->require_capability( 'gh', RepositoryBranchLister::class ) );
		self::assertSame( $provider, $registry->require_capability( 'gh', RepositoryReleaseSupport::class ) );
		$prospective = $container->make( NativeProspectiveReleaseFacade::class );
		self::assertSame( array( 'gh' ), $prospective->one_shot_provider_codes( 'plugin' ) );
		self::assertSame( array( 'gh' ), $prospective->one_shot_provider_codes( 'theme' ) );
		self::assertTrue( is_callable( array( $updater, 'releases' ) ) );
		self::assertIsObject( $updater->releases( 'plugin', self::EXAMPLE_REPO, self::EXAMPLE_REPO_ID, 'github', 'stable', null, PackageArtifactLimit::resolve() ) );
		self::assertInstanceOf( GitHubDiagnostics::class, $provider->get_provider_diagnostics() );
		self::assertInstanceOf( GitHubCredentialPolicy::class, $provider->get_credential_policy() );
		self::assertInstanceOf( GitHubWebhookPolicy::class, $provider->get_webhook_policy() );
		self::assertSame( array( 'gh', 'GitHub', 'https://github.com/' ), array( $metadata->code->value, $metadata->label, $metadata->repository_url_base ) );
		self::assertSame( array( ProviderNavigationPlacement::GIT_HOST, 100 ), array( $metadata->admin?->navigation?->group, $metadata->admin?->navigation?->slot ) );
		self::assertSame( 'https://docs.github.com/en/repositories/releasing-projects-on-github/managing-releases-in-a-repository', $metadata->admin?->setup?->releases_documentation_url );
		self::assertInstanceOf( ExtensionMetadata::class, $metadata->extension );
		self::assertSame(
			array(
				ltrim( (string) InstalledVersions::getPrettyVersion( 'rocketsarenostalgic/booster-github' ), 'v' ),
				'https://github.com/RocketsAreNostalgic/ran-booster-github',
				'https://github.com/RocketsAreNostalgic/ran-booster-github/issues',
				false,
				null,
				'0 0 24 24',
				'#1f2328',
				'#526576',
			),
			array(
				$metadata->extension->version,
				$metadata->extension->homepage_url,
				$metadata->extension->support_url,
				property_exists( $metadata->extension, 'short_label' ),
				$metadata->extension->icon_paths,
				$metadata->extension->icon_view_box,
				$metadata->extension->primary_color,
				$metadata->extension->secondary_color,
			)
		);
		self::assertSame( 0, $wpdb->site_key_reads, 'Sealing and inspecting the bundled GitHub provider must perform zero credential store lookups.' );

		// Positive control: a real credential lookup through the registered SecretsFile hits SiteKeyStore.
		self::assertNull( $container->make( SecretsFile::class )->credentials_for( 'gh' )->credential_material( 'cred-1' ) );
		self::assertGreaterThan( 0, $wpdb->site_key_reads, 'Positive control: credential material lookup must increment site_key_reads.' );
		self::assertSame( PackageArtifactLimit::resolve(), $this->artifact_limit_supplier( $container )() );
		self::assertSame( $container->make( RepositoryWebhookManagementControls::class ), $container->make( RepositoryWebhookManagementControls::class ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_core_supplies_configured_artifact_limit_to_bundled_git_hub(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', 67_108_864 );
		[ $container ] = $this->boot_core_container();
		$container->make( ProviderRegistry::class )->seal();
		self::assertSame( 67_108_864, $this->artifact_limit_supplier( $container )() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_invalid_configured_artifact_limit_does_not_abort_core_registration(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', 512 );
		[ $container ] = $this->boot_core_container();
		$container->make( ProviderRegistry::class )->seal();
		self::assertInstanceOf( GitHubProvider::class, $container->make( ProviderRegistry::class )->get( 'gh' ) );
		$supplier = $this->artifact_limit_supplier( $container );
		self::assert_throws( \InvalidArgumentException::class, static fn (): int => $supplier() );
	}

	public function test_bundled_git_hub_lists_branches_via_live_branch_lister_capability(): void {
		$provider   = self::create_github_provider();
		$repository = new RepositoryReference( self::EXAMPLE_REPO, self::EXAMPLE_REPO_ID, false, null );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array( self::http_response( 200, self::github_repo_json() ), self::http_response( 200, '[{"name":"main"},{"name":"release/beta"}]' ) )
		);
		$result = $provider->list_branches( new RepositoryBranchListRequest( $repository ) );
		self::assertSame( array( array( 'main', 'release/beta' ), 'main' ), array( $result->branches, $result->default_branch ) );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array( self::http_response( 200, self::github_repo_json( self::EXAMPLE_REPO, 999999 ) ) ) );
		$failure = self::assert_throws( ProviderRequestFailed::class, static fn (): mixed => $provider->list_branches( new RepositoryBranchListRequest( $repository ) ), 'Changed repository identity must fail branch listing.' );
		self::assertSame( array( 409, 'repository_identity_changed' ), array( $failure->getCode(), $failure->failure->reason ) );
	}

	public function test_bundled_git_hub_complies_with_fixed_api_host_contract(): void {
		$github   = self::create_github_provider();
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

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array( self::http_response( 200, self::github_repo_json( 'owner/repo', 42 ) ) ) );
		$github->resolve_repository( new RepositoryLookupRequest( 'owner/repo', null ) );
		$requests = \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests();
		self::assertCount( 1, $requests );
		self::assertStringStartsWith( 'https://api.github.com/', $requests[0]['url'] );
		self::assertSame( 0, $requests[0]['arguments']['redirection'] ?? null );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array() );
		self::assert_throws(
			\RuntimeException::class,
			static fn (): mixed => $github->resolve_repository( new RepositoryLookupRequest( 'https://attacker.example/owner/repo', 'cred_1' ) ),
			'Fixed-host GitHub provider must reject URL-form repository locators.',
			'Enter a valid GitHub repository in owner/repository form.'
		);
		self::assertSame( array(), \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_bundled_git_hub_preserves_one_shot_assurance_type_mismatch_and_identity_changed(): void {
		$updater     = $this->boot_real_broker( self::release_management_support_files() );
		$provider    = self::create_github_provider();
		$bridge      = self::managed_release_bridge( $updater );
		$listed_zip  = $this->zip_bytes( self::EXAMPLE_PLUGIN_FILE, self::plugin_header( 'Example Plugin', '1.2.3' ) );
		$listed_sha  = hash( 'sha256', $listed_zip );
		$swapped_zip = $this->zip_bytes( self::EXAMPLE_PLUGIN_FILE, self::plugin_header( 'Example Plugin Swapped', '1.2.3' ) );
		$swapped_sha = hash( 'sha256', $swapped_zip );
		self::assertNotSame( $listed_sha, $swapped_sha );

		$theme_zip    = $this->zip_bytes( 'example/style.css', "/*\nTheme Name: Example Theme\nVersion: 1.2.3\nUpdate URI: " . self::EXAMPLE_UPDATE_URI . "\n*/\n" );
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

		$facade       = new NativeProspectiveReleaseFacade( $resolver, $executor, $plugins, $this->createStub( ThemeRepository::class ), $lock, $registry, can_manage: static fn (): bool => true, current_user_id: static fn (): int => 7, source_guard: $this->create_empty_source_guard(), unresolved_attempt: static fn (): bool => false, destination_exists: static fn (): bool => false, release_bridge: $bridge );
		$controls     = new ReleaseManagementControls( $this->createStub( NativeReleaseTrackingFacade::class ), $facade, array( $reader, 'read' ) );
		$repo_request = self::assoc( provider: 'gh', repository: self::EXAMPLE_REPO, provider_repository_id: self::EXAMPLE_REPO_ID );
		$repo_json    = self::github_repo_json();

		// 1. Real listing emits publication_immutable (true|false), provenance_verified (null), and asset binding.
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array( self::http_response( 200, $repo_json ) ) );
		$listed_v123                                     = self::github_release_json( 'example.zip', strlen( $listed_zip ), 'sha256:' . $listed_sha, 55, 42, 'v1.2.3', false );
		$listed_v122                                     = self::github_release_json( 'example.zip', strlen( $listed_zip ), 'sha256:' . $listed_sha, 54, 41, 'v1.2.2', true );
		$GLOBALS['ran_booster_test_safe_http_responses'] = array( self::http_response( 200, '[' . $listed_v123 . ',' . $listed_v122 . ']' ) );

		$listed = $controls->process_prospective_request( 'list_candidates', self::assoc( expected_type: 'plugin', release_channel: 'stable', ran_booster: $repo_request, _wpnonce: 'nonce-for-' . $facade->nonce_action( 'list_candidates', 'plugin' ) ) );
		self::assertTrue( $listed['successful'], $listed['code'] );
		$candidates = $listed['data']['candidates'] ?? null;
		self::assertIsArray( $candidates );
		self::assertCount( 2, $candidates );
		self::assertSame( array( '42', '55', $listed_sha, false, null, true, null ), array( $candidates[0]['release_id'], $candidates[0]['artifact_identity'], $candidates[0]['artifact_sha256'], $candidates[0]['publication_immutable'], $candidates[0]['provenance_verified'], $candidates[1]['publication_immutable'], $candidates[1]['provenance_verified'] ) );
		self::assertNotEmpty( $candidates[0]['listing_proof'] ?? '' );

		// Mutable listing triggers the non-immutable Automatic warning; immutable listing with null provenance does not.
		self::assertSame( 'not_immutable', PackageStatusProjection::release_not_immutable_warning( PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC, $candidates[0]['publication_immutable'], $candidates[0]['provenance_verified'], $candidates[0]['version'] )['reason'] ?? null );
		self::assertNull( PackageStatusProjection::release_not_immutable_warning( PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC, $candidates[1]['publication_immutable'], $candidates[1]['provenance_verified'], $candidates[1]['version'] ) );

		// 2. Stripped artifact evidence fails closed with 0 downloads; swapped asset refuses with release_changed and deletes temp ZIP.
		$base_install = self::assoc(
			expected_type: 'plugin',
			ran_booster: $repo_request + array( 'deployment_policy' => DeploymentPolicy::MANUAL->value ),
			release_id: '42',
			release_tag: 'v1.2.3',
			release_channel: 'stable',
			release_listing_proof: $candidates[0]['listing_proof'],
			ran_booster_release_install_nonce: 'nonce-for-' . $facade->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL )
		);
		self::reset_safe_http();
		$stripped = $controls->process_prospective_request( 'install_one_shot', $base_install );
		self::assertSame( array( false, 'invalid_request', array() ), array( $stripped['successful'], $stripped['code'], $GLOBALS['ran_booster_test_safe_http_requests'] ) );

		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array( self::http_response( 200, $repo_json ) ) );
		$swapped_release = self::github_release_json( 'example.zip', strlen( $swapped_zip ), 'sha256:' . $swapped_sha, 56, 42, 'v1.2.3', false );
		self::reset_safe_http( self::release_inspect_responses( $repo_json, $swapped_release, $swapped_zip ) );
		$swapped = $controls->process_prospective_request( 'install_one_shot', $base_install + self::assoc( release_artifact_identity: $candidates[0]['artifact_identity'], release_artifact_sha256: $candidates[0]['artifact_sha256'] ) );
		self::assertSame( array( false, 'release_changed', 0 ), array( $swapped['successful'], $swapped['code'], $install_call ) );
		self::assertCount( 1, $GLOBALS['ran_booster_test_temp_files'] );
		self::assert_temp_files_deleted();
		self::assertCount( 1, array_filter( $GLOBALS['ran_booster_test_safe_http_requests'], static fn ( array $req ): bool => ! empty( $req['args']['stream'] ) ) );

		// 3. Real updater preserves package_type_mismatch and 409 repository_identity_changed on both inspect and one-shot acquire.
		$repository = new RepositoryReference( self::EXAMPLE_REPO, self::EXAMPLE_REPO_ID, false, null );
		$theme_body = self::github_release_json( 'example.zip', strlen( $theme_zip ), 'sha256:' . hash( 'sha256', $theme_zip ), 57 );
		$changed    = array( self::http_response( 200, self::github_repo_json( self::EXAMPLE_REPO, 999999 ) ) );
		foreach ( array( 'inspect_release', 'acquire_release_one_shot' ) as $method ) {
			$GLOBALS['ran_booster_test_safe_http_responses'] = self::release_inspect_responses( $repo_json, $theme_body, $theme_zip );
			$rejected                                        = self::assert_throws( RepositoryReleaseRejected::class, static fn (): mixed => $bridge->$method( 'gh', $provider, 'plugin', $repository, '42', 'v1.2.3', 'stable' ), $method . ' must preserve package_type_mismatch.' );
			self::assertSame( 'package_type_mismatch', $rejected->primary_reason(), $method );

			$GLOBALS['ran_booster_test_safe_http_responses'] = $changed;
			$unavailable                                     = self::assert_throws( ProviderRequestFailed::class, static fn (): mixed => $bridge->$method( 'gh', $provider, 'plugin', $repository, '42', 'v1.2.3', 'stable' ), $method . ' must report 409 repository_identity_changed.' );
			self::assertSame( array( 409, 'repository_identity_changed' ), array( $unavailable->getCode(), $unavailable->failure->reason ), $method );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_bundled_git_hub_switch_readiness_multi_rejection_flows_end_to_end(): void {
		[ $provider, $facade, $bridge ] = $this->real_github_switch_world( $this->make_temp_dir( 'ran-switch-e2e-' ) );
		$repo_json                      = self::github_repo_json();
		$repository                     = new RepositoryReference( self::EXAMPLE_REPO, self::EXAMPLE_REPO_ID, false, null );

		// 1. Real inspect_release() and switch check preserve all four header/compatibility rejections with runtime requirements.
		$bad_zip      = $this->multi_failing_plugin_zip( self::EXAMPLE_PLUGIN_FILE );
		$release_json = self::github_release_json( 'example.zip', strlen( $bad_zip ), 'sha256:' . hash( 'sha256', $bad_zip ) );

		$GLOBALS['ran_booster_test_safe_http_responses'] = self::release_inspect_responses( $repo_json, $release_json, $bad_zip );
		$rejected                                        = self::assert_throws( RepositoryReleaseRejected::class, static fn (): mixed => $bridge->inspect_release( 'gh', $provider, 'plugin', $repository, '42', 'v1.2.3', 'stable' ), 'inspect_release must report all four header/compatibility rejections together.' );
		self::assertSame( self::HEADER_MULTI_REJECTIONS, $rejected->reasons() );

		$GLOBALS['ran_booster_test_safe_http_responses'] = array_merge( array( self::http_response( 200, '[' . $release_json . ']' ) ), self::release_inspect_responses( $repo_json, $release_json, $bad_zip ) );
		[ $result, $status, $readiness ]                 = self::run_switch_readiness_projection( $facade, array( 'requires_php', 'requires_wordpress' ) );
		self::assertSame( array( 'package_update_uri_invalid', self::HEADER_MULTI_REJECTIONS, '99.0', '99.0' ), array( $result['failure_reason'], $result['failure_reasons'], $result['requires_php'] ?? null, $result['requires_wordpress'] ?? null ) );

		$stored = self::persist_and_read_switch_check( $facade, $result, $readiness );
		self::assertSame( array( self::HEADER_MULTI_REJECTIONS, false, 4 ), array( $stored['rejections'] ?? null, $stored['is_ready'], $stored['passed_count'] ) );
		self::assert_readiness_gate( $readiness, 4, 'zip_folder', 'is-pending', false );
		$html = self::render_release_settings( 'branch', $status, kept_switch_check: $stored, switch_releases_open: true );
		self::assertStringContainsString( '4 of 8 ready', $html );
		self::assert_rendered_readiness_gates( $html, self::HEADER_MULTI_REJECTION_HTML_GATES );
		self::assertStringContainsString( 'The release ZIP requires WordPress 99.0 (this site runs WordPress 6.8.0). The release ZIP requires PHP 99.0 (this site runs PHP ', $html );
		self::assertStringContainsString( 'Fix the 3 failed items, then Recheck.', $html );

		// 2. Wrong top-level folder combined with header failures never marks zip_folder passed.
		$wrong_zip                                       = $this->multi_failing_plugin_zip( 'wrong/wrong.php', 'Wrong Folder Plugin' );
		$wrong_release                                   = self::github_release_json( 'wrong.zip', strlen( $wrong_zip ), 'sha256:' . hash( 'sha256', $wrong_zip ) );
		$GLOBALS['ran_booster_test_safe_http_responses'] = array_merge( array( self::http_response( 200, '[' . $wrong_release . ']' ) ), self::release_inspect_responses( $repo_json, $wrong_release, $wrong_zip ) );
		[ $wrong_result, , $wrong_readiness ]            = self::run_switch_readiness_projection( $facade );
		self::assertSame( self::HEADER_MULTI_REJECTIONS, $wrong_result['failure_reasons'] );
		self::assert_header_multi_rejection_readiness( $wrong_readiness );

		// 3. Terminal invalid asset size (0) preserves sibling digest_missing through persistence and display.
		$zero_release                                    = self::github_release_json( 'example.zip', 0, 'sha256:malformed' );
		$GLOBALS['ran_booster_test_safe_http_responses'] = array( self::http_response( 200, '[' . $zero_release . ']' ), self::http_response( 200, $repo_json ), self::http_response( 200, $zero_release ) );
		[ $size_result, $size_status, $size_readiness ]  = self::run_switch_readiness_projection( $facade );
		self::assertSame( array( 'invalid_release', array( 'invalid_release', 'digest_missing' ) ), array( $size_result['failure_reason'], $size_result['failure_reasons'] ) );
		self::assert_readiness_gate( $size_readiness, 3, 'single_zip', 'is-error', null, 'The release ZIP has no published digest.' );
		$size_stored = self::persist_and_read_switch_check( $facade, $size_result, $size_readiness );
		self::assertSame( array( 'invalid_release', 'digest_missing' ), $size_stored['rejections'] ?? null );
		self::assertStringContainsString( 'The release ZIP has no published digest.', self::render_release_settings( 'branch', $size_status, kept_switch_check: $size_stored, switch_releases_open: true ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_bundled_git_hub_managed_check_multi_rejection_flows_end_to_end(): void {
		$plugin_dir                            = $this->make_temp_dir( 'ran-managed-e2e-' );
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

		// 1. Real managed update check persists asset_too_large + digest_missing and renders with zero extra HTTP calls.
		$repo_json                                       = self::github_repo_json();
		$oversized_release                               = self::github_release_json( 'example.zip', 60_000_000, 'sha256:malformed' );
		$GLOBALS['ran_booster_test_safe_http_responses'] = array( self::http_response( 200, '[' . $oversized_release . ']' ), self::http_response( 200, $repo_json ), self::http_response( 200, $oversized_release ) );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise the real pinned wp-release-updater scoped refresh hook.
		$report = apply_filters( 'ran_wp_release_updater_refresh_target_v1', null, 'plugin', self::EXAMPLE_PLUGIN_FILE );
		self::assertIsArray( $report );
		self::assertSame( array( 'rejected', 'candidate_rejected', array( 'asset_too_large', 'digest_missing' ), array() ), array( $report['status'] ?? null, $report['reason'] ?? null, $observed_rejections, $GLOBALS['ran_booster_test_safe_http_responses'] ) );
		self::assertCount( 3, $GLOBALS['ran_booster_test_safe_http_requests'] );

		self::assertCount( 1, $connection->rows );
		self::assertSame( 'rejected', $connection->rows[0]['status'] );
		$stored_facts = json_decode( (string) $connection->rows[0]['facts'], true );
		self::assertIsArray( $stored_facts );
		self::assertSame( 'package_archive_too_large,digest_missing', $stored_facts['rejections'] ?? null );

		$last_check = $registrar->last_check( 'plugin', self::EXAMPLE_PLUGIN_FILE );
		self::assertIsArray( $last_check );
		self::assertSame( array( 'rejected', 'candidate_rejected', array( 'package_archive_too_large', 'digest_missing' ) ), array( $last_check['status'], $last_check['reason'], $last_check['rejections'] ?? null ) );

		$status    = $facade->status( 'plugin', self::EXAMPLE_PLUGIN_FILE );
		$readiness = self::project_release_readiness( 'package_page', $status, $last_check );
		self::assertSame( array( false, '3 of 8 ready' ), array( $readiness['is_ready'], $readiness['badge_label'] ) );
		self::assert_readiness_gate( $readiness, 3, 'single_zip', 'is-error', null, 'The latest release does not have one valid package ZIP asset.' );
		self::assert_readiness_gate( $readiness, 4, 'zip_folder', 'is-pending', false );
		$html = self::render_release_settings( 'release_asset', $status, last_check: $last_check );
		self::assertStringContainsString( '3 of 4 ready', $html );
		self::assert_rendered_readiness_gates( $html, self::assoc( single_zip: 'is-error' ) );
		self::assertStringNotContainsString( 'data-ran-booster-readiness-gate="zip_folder"', $html );
		self::assertStringContainsString( 'The latest release does not have one valid package ZIP asset.', $html );
		self::assertCount( 3, $GLOBALS['ran_booster_test_safe_http_requests'] );

		// 2. Real GitHubReleaseService::inspect() 4-header ReleaseFailure flows through NativePackageUpdater and renders all gates without marking zip_folder passed.
		$connection->rows = array();
		$bad_zip          = $this->multi_failing_plugin_zip( 'wrong/wrong.php', 'Wrong Folder Plugin' );
		$bad_release      = self::github_release_json( 'wrong.zip', strlen( $bad_zip ), 'sha256:' . hash( 'sha256', $bad_zip ) );
		self::reset_safe_http( self::release_inspect_responses( $repo_json, $bad_release, $bad_zip ) );

		$php_runtime  = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
		$service      = GitHubReleaseSource::create_service( self::assoc( canonical_repository_locator: self::EXAMPLE_REPO, canonical_update_uri: self::EXAMPLE_UPDATE_URI, maximum_artifact_bytes: self::DEFAULT_MAX_ARTIFACT_BYTES, php_runtime_version: $php_runtime, release_channel: 'stable', stable_repository_identity: self::EXAMPLE_REPO_ID, target_type: 'plugin', wordpress_runtime_version: '6.8.0' ) );
		$live_failure = self::assert_throws( ReleaseFailure::class, static fn (): mixed => $service->inspect( '42', 'v1.2.3' ), 'inspect must reject all four header/compatibility failures together.' );
		self::assertSame( array( 'header_update_uri_mismatch', 'header_version_mismatch', 'header_requires_php_unmet', 'header_requires_wp_unmet' ), array_column( $live_failure->rejections, 'reason' ) );

		$adapter       = new class( $live_failure ) implements ReleaseAdapter {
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
		$header_report = self::create_managed_updater( $plugin_dir, $php_runtime, $adapter )->filter_refresh_target( null, 'plugin', self::EXAMPLE_PLUGIN_FILE );
		self::assertIsArray( $header_report );
		self::assertSame( array( 'rejected', 'candidate_rejected', 4, 2 ), array( $header_report['status'] ?? null, $header_report['reason'] ?? null, count( $GLOBALS['ran_booster_test_safe_http_requests'] ), $adapter->calls ) );
		self::assertCount( 1, $connection->rows );

		$header_check = $registrar->last_check( 'plugin', self::EXAMPLE_PLUGIN_FILE );
		self::assertIsArray( $header_check );
		self::assertSame( array( 'rejected', 'candidate_rejected', self::HEADER_MULTI_REJECTIONS ), array( $header_check['status'], $header_check['reason'], $header_check['rejections'] ?? null ) );

		$header_status    = $facade->status( 'plugin', self::EXAMPLE_PLUGIN_FILE );
		$header_readiness = self::project_release_readiness( 'package_page', $header_status, $header_check );
		self::assert_header_multi_rejection_readiness( $header_readiness );
		$header_html = self::render_release_settings( 'release_asset', $header_status, last_check: $header_check );
		self::assertStringContainsString( '4 of 7 ready', $header_html );
		self::assert_rendered_readiness_gates(
			$header_html,
			self::assoc(
				update_uri_header: 'is-error',
				version_header: 'is-error',
				site_compatibility: 'is-error'
			)
		);
		self::assertStringNotContainsString( 'data-ran-booster-readiness-gate="zip_folder"', $header_html );
		self::assertStringContainsString( 'The release ZIP requires a different WordPress and PHP version.', $header_html );
		self::assertSame( array( 4, 2 ), array( count( $GLOBALS['ran_booster_test_safe_http_requests'] ), $adapter->calls ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_real_github_provider_release_descriptor_follows_cross_host_302_and_strips_auth_through_bundled_updater(): void {
		$updater = $this->boot_real_broker();
		\WP_Filesystem();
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
		$provider    = self::create_github_provider( $credentials );
		$bridge      = self::managed_release_bridge( $updater );
		$ref         = new RepositoryReference( 'acme/plugin', '12345', true, 'cred_private' );
		$zip_bytes   = $this->zip_bytes( 'plugin/plugin.php', self::plugin_header( 'Acme Plugin', '1.2.3', 'https://github.com/acme/plugin', "Requires at least: 6.5\n * Requires PHP: 8.2" ) );
		$zip_sha256  = hash( 'sha256', $zip_bytes );
		$meta        = array(
			self::http_response( 200, self::github_repo_json( 'acme/plugin', 12345, true ) ),
			self::http_response( 200, self::github_release_json( 'plugin.zip', strlen( $zip_bytes ), 'sha256:' . $zip_sha256, 99, 42, 'v1.2.3', true, 'acme/plugin' ) ),
			self::http_response( 200, str_repeat( 'a', 40 ) ),
		);

		self::reset_safe_http( $meta );
		$resolved = $provider->resolve_release( $ref, '42', 'v1.2.3' );
		self::assertSame( array( 'https://api.github.com' ), $resolved['download']['allowed_origins'] );
		self::assertArrayNotHasKey( 'redirect_origins', $resolved['download'] );

		$redirect_url = 'https://release-assets.githubusercontent.com/github-production-release-asset/plugin.zip?sig=fixture';
		self::reset_safe_http( array_merge( $meta, array( self::http_response( 302, '', array( 'Location' => $redirect_url ) ), self::http_stream_response( $zip_bytes ) ) ) );
		$inspection = $bridge->inspect_release( 'gh', $provider, 'plugin', $ref, '42', 'v1.2.3', 'stable' );
		self::assertSame( array( '1.2.3', $zip_sha256, true ), array( $inspection->version, $inspection->artifact_sha256, $inspection->publication_immutable ) );

		$requests = $GLOBALS['ran_booster_test_safe_http_requests'];
		self::assertCount( 5, $requests );
		self::assertSame(
			array( 'https://api.github.com/repos/acme/plugin/releases/assets/99', 0, 'Bearer ' . $token, 'application/octet-stream', $redirect_url, 0 ),
			array( $requests[3]['url'], $requests[3]['args']['redirection'] ?? null, $requests[3]['args']['headers']['Authorization'] ?? null, $requests[3]['args']['headers']['Accept'] ?? null, $requests[4]['url'], $requests[4]['args']['redirection'] ?? null )
		);
		$hop2_headers = array_keys( array_change_key_case( $requests[4]['args']['headers'] ?? array(), CASE_LOWER ) );
		self::assertSame( array(), array_values( array_intersect( $hop2_headers, array( 'authorization', 'private-token', 'accept', 'x-github-api-version' ) ) ) );
		self::assert_temp_files_deleted();

		foreach ( array(
			'http_downgrade' => array( array( self::http_response( 302, '', array( 'Location' => 'http://release-assets.githubusercontent.com/plugin.zip' ) ) ), 4 ),
			'loopback_ip'    => array( array( self::http_response( 302, '', array( 'Location' => 'https://127.0.0.1/plugin.zip' ) ) ), 4 ),
			'too_many_hops'  => array( array_map( static fn ( int $hop ): array => self::http_response( 302, '', array( 'Location' => 'https://release-assets.githubusercontent.com/hop/' . $hop ) ), range( 1, 6 ) ), 9 ),
		) as $label => [ $responses, $expected_requests ] ) {
			self::reset_safe_http( array_merge( $meta, $responses ) );
			$failed = self::assert_throws( ProviderRequestFailed::class, static fn (): mixed => $bridge->inspect_release( 'gh', $provider, 'plugin', $ref, '42', 'v1.2.3', 'stable' ), 'Expected redirect_blocked for ' . $label );
			self::assertSame( 'redirect_blocked', $failed->failure->reason, $label );
			self::assertCount( $expected_requests, $GLOBALS['ran_booster_test_safe_http_requests'], $label );
			self::assert_temp_files_deleted( $label );
		}
	}

	/** @return array<string, mixed> */
	private static function assoc( mixed ...$fields ): array {
		$result = array();
		foreach ( $fields as $key => $value ) {
			$result[ (string) $key ] = $value;
		}
		return $result;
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

	private static function create_github_provider( ?ProviderCredentialStore $credentials = null ): GitHubProvider {
		$provider = GitHubProvider::create( $credentials ?? new RepositoryResolverSecretsStub(), new EmptyAuthenticatedWebhookDeliveryEvidenceReader(), static fn (): bool => true, static fn (): int => self::DEFAULT_MAX_ARTIFACT_BYTES );
		self::assertInstanceOf( GitHubProvider::class, $provider );
		return $provider;
	}

	private function create_empty_source_guard(): RepositorySourceGuard {
		return new RepositorySourceGuard( new InMemoryWpdb(), $this->createStub( Database::class ) );
	}

	/** @return list<string> */
	private static function release_management_support_files(): array {
		$root = dirname( __DIR__ );
		return array(
			$root . '/Admin/ReleaseManagement/Support/ReleaseManagementWordPressFunctions.php',
			$root . '/Deployment/PackageMutationGuardWordPressFunctions.php',
			$root . '/Settings/GeneralPreferenceStoreWordPressFunctions.php',
			$root . '/Support/RepositoryAdminWordPressFunctions.php',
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
		self::reset_safe_http();
		$GLOBALS['ran_booster_prospective_options']              = array();
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$updater = require dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/bootstrap.php';
		self::assertIsObject( $updater );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise the WordPress core after_setup_theme hook that activates the release-updater broker.
		do_action( 'after_setup_theme' );
		return $updater;
	}

	private static function read_property( object $instance, string $property ): mixed {
		return ( new \ReflectionProperty( $instance, $property ) )->getValue( $instance );
	}

	private function artifact_limit_supplier( CoreContainer $container ): \Closure {
		$supplier = self::read_property( $container->make( ManagedReleaseSourceBridge::class ), 'maximum_artifact_bytes' );
		self::assertInstanceOf( \Closure::class, $supplier );
		return $supplier;
	}

	private static function managed_release_bridge( object $updater, ?\Closure $native_mutation_begin = null, ?\Closure $native_mutation_complete = null ): ManagedReleaseSourceBridge {
		return new ManagedReleaseSourceBridge( new ManagedReleaseUpdaterRegistrar( $updater ), static fn (): int => self::DEFAULT_MAX_ARTIFACT_BYTES, static fn (): bool => true, native_mutation_begin: $native_mutation_begin, native_mutation_complete: $native_mutation_complete );
	}

	/** @return array{0: GitHubProvider, 1: NativeReleaseTrackingFacade, 2: ManagedReleaseSourceBridge} */
	private function real_github_switch_world( string $plugin_dir ): array {
		[ $provider, $bridge, , $plugins, $themes, $lock, $registry, $guard ] = $this->boot_github_world_base( $plugin_dir, PackageSource::BRANCH );
		$store     = new ManagedReleaseStore();
		$registrar = new ManagedReleaseTargetRegistrar( $plugins, $themes, $store, $lock, $registry, $guard, release_bridge: $bridge );
		$checks    = new class() extends SwitchToReleasesCheckStore {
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
		return array( $provider, new NativeReleaseTrackingFacade( $plugins, $themes, $store, $registrar, $lock, $registry, source_guard: $guard, switch_check_store: $checks, release_bridge: $bridge ), $bridge );
	}

	/** @return array{0: GitHubProvider, 1: ManagedReleaseTargetRegistrar, 2: NativeReleaseTrackingFacade, 3: InMemoryActivityConnection} */
	private function real_github_managed_world( string $plugin_dir ): array {
		[ $provider, $bridge, $package, $plugins, $themes, $lock, $registry, $guard ] = $this->boot_github_world_base(
			$plugin_dir,
			PackageSource::RELEASE_ASSET,
			array( dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php' ),
			static fn (): string => '1700000001',
			static function (): void {}
		);

		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( $package ) );
		$plugins->method( 'installed_plugin_from_file' )->willReturn( $package );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$store      = new class( new ManagedReleaseConfiguration( 'example', 'example.php', 'stable' ) ) extends ManagedReleaseStore {
			public function __construct( private ManagedReleaseConfiguration $config ) {}
			public function configuration( string $type, string $identifier ): ?ManagedReleaseConfiguration {
				return 'plugin' === $type && 'example/example.php' === $identifier ? $this->config : null;
			}
		};
		$connection = new InMemoryActivityConnection();
		$registrar  = new ManagedReleaseTargetRegistrar( $plugins, $themes, $store, $lock, $registry, $guard, activity: new ActivityStore( $connection ), release_bridge: $bridge );
		$registrar->register();
		self::assertTrue( true === $registrar->status( 'plugin', self::EXAMPLE_PLUGIN_FILE )?->active );

		return array( $provider, $registrar, new NativeReleaseTrackingFacade( $plugins, $themes, $store, $registrar, $lock, $registry, source_guard: $guard, release_bridge: $bridge ), $connection );
	}

	/**
	 * @param list<string> $extra_support_files
	 * @return array{0: GitHubProvider, 1: ManagedReleaseSourceBridge, 2: Plugin, 3: PluginRepository&\PHPUnit\Framework\MockObject\Stub, 4: ThemeRepository&\PHPUnit\Framework\MockObject\Stub, 5: WordPressUpdaterLock, 6: ProviderRegistry, 7: RepositorySourceGuard}
	 */
	private function boot_github_world_base( string $plugin_dir, PackageSource $source, array $extra_support_files = array(), ?\Closure $native_mutation_begin = null, ?\Closure $native_mutation_complete = null ): array {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process defines WordPress plugin root for the fixture.
			define( 'WP_PLUGIN_DIR', $plugin_dir );
		}
		self::make_dir( $plugin_dir . '/example' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create isolated installed plugin header fixture.
		file_put_contents( $plugin_dir . '/' . self::EXAMPLE_PLUGIN_FILE, self::plugin_header( 'Example Plugin', '1.0.0' ) );

		$updater  = $this->boot_real_broker( array_merge( self::release_management_support_files(), $extra_support_files ) );
		$provider = self::create_github_provider();
		$bridge   = self::managed_release_bridge( $updater, $native_mutation_begin, $native_mutation_complete );
		$package  = Plugin::from_wp_array(
			self::EXAMPLE_PLUGIN_FILE,
			array(
				'Name'    => 'Example Plugin',
				'Version' => '1.0.0',
			)
		);
		$package->set_repository( new ManagedRepository( 'gh', self::EXAMPLE_REPO, self::EXAMPLE_REPO_ID, 'main' ) );
		$package->set_source( $source, 3 );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		$package->set_adoption_token( 'gh:123456:11111111-1111-4111-8111-111111111111' );

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$registry = new ProviderRegistry( array( $provider ) );
		$registry->seal();

		return array( $provider, $bridge, $package, $plugins, $this->createStub( ThemeRepository::class ), $this->createStub( WordPressUpdaterLock::class ), $registry, $this->create_empty_source_guard() );
	}

	private static function create_managed_updater( string $plugin_dir, string $php_runtime, ReleaseAdapter $adapter ): NativePackageUpdater {
		$common  = self::assoc( canonical_update_uri: self::EXAMPLE_UPDATE_URI, installed_package_identity: self::EXAMPLE_PLUGIN_FILE, maximum_artifact_bytes: self::DEFAULT_MAX_ARTIFACT_BYTES, php_runtime_version: $php_runtime, provider_code: 'github', target_type: 'plugin', theme_template: '', wordpress_runtime_version: '6.8.0' );
		$headers = array(
			'Author'      => '',
			'Description' => '',
			'Name'        => 'Example Plugin',
			'PluginURI'   => '',
			'RequiresPHP' => '',
			'RequiresWP'  => '',
			'UpdateURI'   => self::EXAMPLE_UPDATE_URI,
			'Version'     => '1.0.0',
		);
		$updater = NativePackageUpdater::from_configuration(
			self::assoc( installed_directory: $plugin_dir . '/example', headers: $headers, installed_package_identity: self::EXAMPLE_PLUGIN_FILE, policy: 'manual', target_type: 'plugin', update_uri: self::EXAMPLE_UPDATE_URI ),
			$common + self::assoc( canonical_repository_locator: self::EXAMPLE_REPO, network_id: 1, release_channel: 'stable', stable_repository_identity: self::EXAMPLE_REPO_ID, update_policy: 'manual' ),
			$adapter,
			$GLOBALS['wpdb'],
			$common + self::assoc( archive_root: 'example', header_file: 'example.php', metadata_name: 'Example Plugin', repository_identity: self::EXAMPLE_REPO_ID, repository_locator: self::EXAMPLE_REPO )
		);
		self::assertInstanceOf( NativePackageUpdater::class, $updater );
		return $updater;
	}

	/**
	 * @param list<'requires_php'|'requires_wordpress'> $runtime_requirement_keys
	 * @return array{0: array<string, mixed>, 1: ReleaseTrackingStatus, 2: array{is_ready: bool, passed_count: int, total_count: int, badge_label: string, gates: list<array{key: string, label: string, state: 'is-error'|'is-neutral'|'is-ok'|'is-pending'|'is-warning', passed: bool, message: string, fix_url: string|null, fix_label: string|null}>}}
	 */
	private static function run_switch_readiness_projection( NativeReleaseTrackingFacade $facade, array $runtime_requirement_keys = array() ): array {
		$GLOBALS['ran_booster_dashboard_test_transients'] = array();

		$result = $facade->check_switch_readiness( 'plugin', self::EXAMPLE_PLUGIN_FILE, 3, 'stable' );
		self::assertSame( array( true, 'checked' ), array( $result['successful'], $result['code'] ) );
		$switch_check = array(
			'checked'         => true,
			'failure_reason'  => $result['failure_reason'],
			'failure_reasons' => $result['failure_reasons'],
		);
		foreach ( $runtime_requirement_keys as $key ) {
			$switch_check[ $key ] = is_string( $result[ $key ] ?? null ) ? $result[ $key ] : '';
		}
		$status = $facade->status( 'plugin', self::EXAMPLE_PLUGIN_FILE );
		return array( $result, $status, self::project_release_readiness( 'switch_panel', $status, switch_check: $switch_check ) );
	}

	/** @param array{is_ready: bool, badge_label: string, gates: list<array{key: string, label: string, state: string, passed: bool, message: string, fix_url: string|null, fix_label: string|null}>} $readiness */
	private static function assert_header_multi_rejection_readiness( array $readiness ): void {
		self::assertSame( array( false, '4 of 8 ready' ), array( $readiness['is_ready'], $readiness['badge_label'] ) );
		self::assert_readiness_gate( $readiness, 4, 'zip_folder', 'is-pending', false );
		self::assert_readiness_gate( $readiness, 5, 'update_uri_header', 'is-error' );
		self::assert_readiness_gate( $readiness, 6, 'version_header', 'is-error' );
		self::assert_readiness_gate( $readiness, 7, 'site_compatibility', 'is-error', null, 'The release ZIP requires a different WordPress and PHP version.' );
	}

	/** @param list<array<string, mixed>> $responses */
	private static function reset_safe_http( array $responses = array() ): void {
		$GLOBALS['ran_booster_test_temp_files']          = array();
		$GLOBALS['ran_booster_test_safe_http_requests']  = array();
		$GLOBALS['ran_booster_test_safe_http_responses'] = $responses;
	}

	private static function assert_temp_files_deleted( string $context = '' ): void {
		foreach ( $GLOBALS['ran_booster_test_temp_files'] as $temp_file ) {
			self::assertFileDoesNotExist( $temp_file, $context );
		}
	}

	/** @param array{gates: list<array{key: string, label: string, state: string, passed: bool, message: string, fix_url: string|null, fix_label: string|null}>} $readiness */
	private static function assert_readiness_gate( array $readiness, int $index, string $key, string $state, ?bool $passed = null, ?string $message = null ): void {
		self::assertArrayHasKey( $index, $readiness['gates'] );
		$gate = $readiness['gates'][ $index ];
		self::assertSame( array( $key, $state ), array( $gate['key'], $gate['state'] ) );
		if ( null !== $passed ) {
			self::assertSame( $passed, $gate['passed'] );
		}
		if ( null !== $message ) {
			self::assertSame( $message, $gate['message'] );
		}
	}

	/** @param array<string, string> $expected_gates */
	private static function assert_rendered_readiness_gates( string $html, array $expected_gates ): void {
		foreach ( $expected_gates as $gate => $state ) {
			self::assertStringContainsString( 'class="ran-booster-readiness-item ' . $state . '" data-ran-booster-readiness-gate="' . $gate . '"', $html );
		}
	}

	/**
	 * @param array<string, string> $headers
	 * @return array{response: array{code: int}, headers: array<string, string>, body: string}
	 */
	private static function http_response( int $code, string $body = '', array $headers = array() ): array {
		return array(
			'response' => array( 'code' => $code ),
			'headers'  => $headers,
			'body'     => $body,
		);
	}

	/** @return array{response: array{code: int}, headers: array<string, string>, body: string, stream_bytes: string} */
	private static function http_stream_response( string $bytes ): array {
		return self::http_response( 200 ) + array( 'stream_bytes' => $bytes );
	}

	private static function github_repo_json( string $full_name = self::EXAMPLE_REPO, int $id = 123456, bool $is_private = false ): string {
		$encoded = wp_json_encode( self::assoc( id: $id, full_name: $full_name, private: $is_private, default_branch: 'main' ) );
		self::assertIsString( $encoded );
		return $encoded;
	}

	private static function github_release_json( string $asset_name, int $asset_size, string $digest, int $asset_id = 55, int $release_id = 42, string $tag = 'v1.2.3', bool $immutable = true, string $repo = self::EXAMPLE_REPO ): string {
		$encoded = wp_json_encode(
			self::assoc(
				id: $release_id,
				tag_name: $tag,
				html_url: 'https://github.com/' . $repo . '/releases/tag/' . $tag,
				draft: false,
				prerelease: false,
				published_at: '2026-12-10T00:00:00Z',
				immutable: $immutable,
				assets: array( self::assoc( id: $asset_id, name: $asset_name, state: 'uploaded', size: $asset_size, digest: $digest, url: 'https://api.github.com/repos/' . $repo . '/releases/assets/' . $asset_id, browser_download_url: 'https://github.com/' . $repo . '/releases/download/' . $tag . '/' . $asset_name ) )
			)
		);
		self::assertIsString( $encoded );
		return $encoded;
	}

	/** @return list<array<string, mixed>> */
	private static function release_inspect_responses( string $repo_json, string $release_json, string $zip_bytes ): array {
		return array( self::http_response( 200, $repo_json ), self::http_response( 200, $release_json ), self::http_response( 200, str_repeat( 'b', 40 ) ), self::http_stream_response( $zip_bytes ) );
	}

	/**
	 * @param 'package_page'|'switch_panel'                                                                   $surface
	 * @param array{id: int, status: string, reason: string, checked_at: int, rejections?: list<string>}|null $last_check
	 * @param array{checked?: bool, failure_reason?: string, failure_reasons?: list<string>, requires_php?: string, requires_wordpress?: string} $switch_check
	 * @return array{is_ready: bool, passed_count: int, total_count: int, badge_label: string, gates: list<array{key: string, label: string, state: 'is-error'|'is-neutral'|'is-ok'|'is-pending'|'is-warning', passed: bool, message: string, fix_url: string|null, fix_label: string|null}>}
	 */
	private static function project_release_readiness( string $surface, ReleaseTrackingStatus $status, ?array $last_check = null, array $switch_check = array() ): array {
		return PackageStatusProjection::release_readiness( $surface, 'plugin', $status->eligibility(), $status, $last_check, DeploymentPolicy::MANUAL, null, $switch_check );
	}

	/**
	 * @param array<string, mixed> $result
	 * @param array<string, mixed> $readiness
	 * @return array{checked_at: int, channel: 'prerelease'|'stable', release_tag: string, release_version: string, passed_count: int, total_count: int, is_ready: bool, gates: list<array{key: string, label: string, state: 'is-error'|'is-neutral'|'is-ok'|'is-pending'|'is-warning', passed: bool, message: string, fix_url: string|null, fix_label: string|null}>, rejections?: list<string>}
	 */
	private static function persist_and_read_switch_check( NativeReleaseTrackingFacade $facade, array $result, array $readiness ): array {
		$record = SwitchToReleasesCheckStore::normalize_record(
			self::assoc( checked_at: 1796212800, channel: 'stable', release_tag: $result['release_tag'], release_version: $result['release_version'], passed_count: $readiness['passed_count'], total_count: $readiness['total_count'], is_ready: $readiness['is_ready'], gates: $readiness['gates'], rejections: $result['failure_reasons'] )
		);
		self::assertNotNull( $record );
		$facade->save_switch_readiness_check( 'plugin', self::EXAMPLE_PLUGIN_FILE, $record, 3, $result['check_context'] ?? null );
		$stored = $facade->read_switch_readiness_check( 'plugin', self::EXAMPLE_PLUGIN_FILE );
		self::assertNotNull( $stored );
		return $stored;
	}

	/**
	 * @param array{checked_at: int, channel: 'prerelease'|'stable', release_tag: string, release_version: string, passed_count: int, total_count: int, is_ready: bool, gates: list<array{key: string, label: string, state: 'is-error'|'is-neutral'|'is-ok'|'is-pending'|'is-warning', passed: bool, message: string, fix_url: string|null, fix_label: string|null}>, rejections?: list<string>}|null $kept_switch_check
	 * @param array{id: int, status: string, reason: string, checked_at: int, rejections?: list<string>}|null $last_check
	 */
	private static function render_release_settings( string $source, ReleaseTrackingStatus $status, ?array $kept_switch_check = null, ?array $last_check = null, bool $switch_releases_open = false ): string {
		$projection = new PackageProjection( $source, 'plugin', 3, '', 'main' );
		ob_start();
		( new ReleaseManagementDisplay() )->render_settings( $projection, $status, $projection->settings_url(), 'stable', last_check: $last_check, kept_switch_check: $kept_switch_check, switch_releases_open: $switch_releases_open );
		return (string) ob_get_clean();
	}

	private static function plugin_header( string $name, string $version, string $update_uri = self::EXAMPLE_UPDATE_URI, string $extra_headers = '' ): string {
		$extra = '' === $extra_headers ? '' : "\n * " . $extra_headers;
		return "<?php\n/*\n * Plugin Name: " . $name . "\n * Version: " . $version . "\n * Update URI: " . $update_uri . $extra . "\n */\n";
	}

	private function multi_failing_plugin_zip( string $entry_path, string $plugin_name = 'Example Plugin' ): string {
		return $this->zip_bytes( $entry_path, self::plugin_header( $plugin_name, '9.9.9', 'https://github.com/other/example', "Requires at least: 99.0\n * Requires PHP: 99.0" ) );
	}

	private function zip_bytes( string $entry_path, string $contents ): string {
		$path = $this->make_temp_dir( 'ran-zip-' ) . '/archive.zip';
		$zip  = new \ZipArchive();
		self::assertTrue( true === $zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );
		self::assertTrue( $zip->addFromString( $entry_path, $contents ) );
		self::assertTrue( $zip->close() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read local test-owned ZIP bytes.
		$bytes = file_get_contents( $path );
		self::assertIsString( $bytes );
		return $bytes;
	}
}
