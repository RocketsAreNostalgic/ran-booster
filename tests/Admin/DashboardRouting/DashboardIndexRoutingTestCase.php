<?php
/**
 * Shared test harness for Dashboard index routing, branch check, package, provider, and activity suites.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use PHPUnit\Framework\TestCase;
use RAN\Admin\AdminAddOnRegistry;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\ProviderDocumentationPresenter;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Booster;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Logging\TemporaryDebugCapture;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\WebhookScopeMetadata;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Admin\RoutingDashboard;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;

require_once dirname( __DIR__ ) . '/DevelopmentEnvironmentDetectorWordPressFunctions.php';
require_once dirname( __DIR__, 3 ) . '/vendor/ran/wp-release-updater/src/Contract/ReleaseVersion.php';
require_once dirname( __DIR__, 2 ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Support/WPError.php';
require_once dirname( __DIR__, 2 ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once dirname( __DIR__ ) . '/DashboardRoutingWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/ReleaseManagement/Support/ReleaseManagementFixtures.php';
if ( ! class_exists( \RAN\Dashboard::class, false ) ) {
	require_once dirname( __DIR__, 3 ) . '/RAN/Dashboard.php';
}

require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';

/**
 * Provides WordPress test global resets and bounded Dashboard builders shared across routing test classes.
 */
abstract class DashboardIndexRoutingTestCase extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$_GET = array();
		$GLOBALS['ran_booster_dashboard_test_multisite']         = false;
		$GLOBALS['ran_booster_package_view_multisite']           = false;
		$GLOBALS['ran_booster_dashboard_test_environment_type']  = 'production';
		$GLOBALS['ran_booster_dashboard_test_development_modes'] = array();
		$GLOBALS['ran_booster_dashboard_test_user_id']           = 7;
		$GLOBALS['ran_booster_dashboard_test_user_meta']         = array();
		$GLOBALS['ran_booster_dashboard_test_transients']        = array();
		$GLOBALS['ran_booster_dashboard_test_actions']           = array();
		$GLOBALS['ran_booster_dashboard_test_filters']           = array();
		$GLOBALS['ran_booster_admin_view_actions']               = array();
		$GLOBALS['ran_booster_admin_view_filters']               = array();
		$GLOBALS['ran_booster_documentation_test_filters']       = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$_GET = array();
		unset(
			$GLOBALS['ran_booster_dashboard_test_multisite'],
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_dashboard_test_environment_type'],
			$GLOBALS['ran_booster_dashboard_test_development_modes'],
			$GLOBALS['ran_booster_dashboard_test_user_id'],
			$GLOBALS['ran_booster_dashboard_test_user_meta'],
			$GLOBALS['ran_booster_dashboard_test_transients'],
			$GLOBALS['ran_booster_dashboard_test_actions'],
			$GLOBALS['ran_booster_dashboard_test_filters'],
			$GLOBALS['ran_booster_admin_view_actions'],
			$GLOBALS['ran_booster_admin_view_filters'],
			$GLOBALS['ran_booster_documentation_test_filters']
		);
		unset( $GLOBALS['ran_booster_repository_admin_user_id'] );
		unset( $GLOBALS['ran_booster_test_capabilities'] );
	}

	/** @return list<array{string}> */
	public static function package_type_provider(): array {
		return array(
			array( 'plugin' ),
			array( 'theme' ),
		);
	}

	protected function canonical_query_url( string $url ): string {
		$parts = wp_parse_url( $url );
		self::assertIsArray( $parts );
		$query = array();
		wp_parse_str( $parts['query'] ?? '', $query );
		return ( $parts['scheme'] ?? '' ) . '://' . ( $parts['host'] ?? '' ) . ( $parts['path'] ?? '' ) . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}

	protected function set_multisite( bool $multisite ): void {
		$GLOBALS['ran_booster_dashboard_test_multisite'] = $multisite;
		$GLOBALS['ran_booster_package_view_multisite']   = $multisite;
	}

	protected function deployment_attempts( DashboardActivityWpdb $database ): DeploymentAttemptRepository {
		return new DeploymentAttemptRepository(
			$database,
			'wp_ran_booster_deployment_attempts',
			database_lifecycle: new ReadyDashboardDatabase()
		);
	}

	protected function dashboard(
		SecretsFile $secrets,
		?TroubleshootingService $troubleshooting = null,
		?\RAN\PackageOperationService $package_operations = null,
		?DeploymentAttemptRepository $deployment_attempts = null,
		?PluginRepository $plugins = null,
		?ThemeRepository $themes = null,
		?TemporaryDebugCapture $debug_capture = null,
		?Database $database = null,
		?AdminAddOnRegistry $admin_add_ons = null,
		bool $provider_credentials = false,
		?ProviderRegistry $providers = null,
		?PublicRepositoryLookupProfileStore $public_lookup_profiles = null,
		?RepositoryBranchCheckEvidenceStore $branch_check_evidence = null,
		?WebhookReadiness $webhook_assistance = null,
		?WordPressUpdaterLock $branch_check_lock = null,
		?\RAN\Admin\GitHubSupplierNotice $github_supplier = null,
		?PackageRemovalService $removals = null,
		?\RAN\Admin\CredentialExpiryNotice $credential_expiry_notice = null,
		?\RAN\Secrets\SecretsStorageProvisioner $secrets_storage = null,
		?\RAN\Admin\GitHubVisibility $github_visibility = null,
		?\RAN\Admin\ReleaseManagement\ReleaseManagementControls $release_management = null
	): RoutingDashboard {
		$providers         = $providers ?? $this->providers( $provider_credentials );
		$branch_check_lock = $branch_check_lock ?? new DashboardBranchCheckUpdaterLock();
		$plugin_repository = $plugins ?? new class() extends PluginRepository {

			public function __construct() {
			}

			/** @return array{} */
			public function all_booster_plugins(): array {
				return array();
			}

			/** @return array{} */
			public function unavailable_managed_records(): array {
				return array();
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of all_deployment_plugins retains the production method contract; these inputs do not affect this controlled result.
			public function all_deployment_plugins( ?\RAN\PackageSource $source = null ): array {
				return array();
			}
		};
		$theme_repository  = $themes ?? new class() extends ThemeRepository {

			public function __construct() {
			}

			public function all_booster_themes(): array {
				return array();
			}

			/** @return array{} */
			public function unavailable_managed_records(): array {
				return array();
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of all_deployment_themes retains the production method contract; these inputs do not affect this controlled result.
			public function all_deployment_themes( ?\RAN\PackageSource $source = null ): array {
				return array();
			}
		};

		return new RoutingDashboard(
			$database ?? new Database(),
			$plugin_repository,
			new Booster(),
			$theme_repository,
			new ProviderSettingsPresenter( $providers, $secrets, new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ), $public_lookup_profiles ?? new InMemoryPublicRepositoryLookupProfileStore(), new \RAN\Tests\Support\InMemoryCredentialExpiryObservationStore(), null, $plugin_repository, $theme_repository, $webhook_assistance, $branch_check_evidence ?? new DashboardBranchCheckEvidenceStore(), $branch_check_lock, $github_supplier, deployment_attempts: $deployment_attempts ),
			$troubleshooting ?? new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $providers ),
			new AdminTabRegistry( $providers ),
			new ProviderDocumentationPresenter( $providers ),
			$package_operations,
			$deployment_attempts,
			$debug_capture,
			$secrets_storage,
			$admin_add_ons,
			removals: $removals,
			activity: $this->empty_activity_store(),
			github_visibility: $github_visibility,
			credential_expiry_notice: $credential_expiry_notice,
			release_management: $release_management
		);
	}

	protected function empty_activity_store(): \RAN\Activity\ActivityStore {
		require_once dirname( __DIR__, 2 ) . '/Activity/ActivityWordPressFunctions.php';
		$GLOBALS['ran_booster_activity_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ] = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		return new \RAN\Activity\ActivityStore( new DashboardActivityWpdb(), 'wp_ran_booster_activity' );
	}

	protected function throwing_secrets(): SecretsFile {
		return new class() extends SecretsFile {

			public function __construct() {
				parent::__construct( '/unused/test-secrets.php', array() );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of credential_profiles retains the production method contract; these inputs do not affect this controlled result.
			public function credential_profiles( ProviderCode|string $provider ): array {
				throw new RuntimeException( 'Static tabs must not read credential profiles.' );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of webhook_profiles retains the production method contract; these inputs do not affect this controlled result.
			public function webhook_profiles( ProviderCode|string $provider ): array {
				throw new RuntimeException( 'Static tabs must not read webhook profiles.' );
			}
		};
	}

	protected function managed_package(
		string $identifier,
		string $name,
		string $provider_repository_id,
		\RAN\PackageSource $source = \RAN\PackageSource::BRANCH,
		string $provider = 'gh',
		\RAN\Deployment\DeploymentPolicy $policy = \RAN\Deployment\DeploymentPolicy::MANUAL,
		string $repository = 'owner/repository',
		string $branch = 'main',
		string $credential_id = '',
		bool $is_private = false,
		?string $subdirectory = null
	): Package {
		$package = $this->createStub( \RAN\AbstractPackage::class );
		$package->method( 'get_identifier' )->willReturn( $identifier );
		$package->method( 'get_adoption_token' )->willReturn( $provider . ':' . rawurlencode( $provider_repository_id ) . ':11111111-1111-4111-8111-111111111111' );
		$package->method( 'get_display_name' )->willReturn( $name );
		$package->method( 'get_slug' )->willReturn( 'example' );
		$package->method( 'get_provider_code' )->willReturn( $provider );
		$package->method( 'get_provider_repository_id' )->willReturn( $provider_repository_id );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( $provider, $repository, $provider_repository_id, $branch, $is_private, $credential_id ) );
		$package->method( 'get_branch' )->willReturn( $branch );
		$package->method( 'get_subdirectory' )->willReturn( $subdirectory );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_source_revision' )->willReturn( 1 );
		$package->method( 'get_deployment_policy' )->willReturn( $policy );
		$package->method( 'get_credential_id' )->willReturn( $credential_id );

		return $package;
	}

	protected function providers( bool $with_credentials = false ): ProviderRegistry {
		return new ProviderRegistry(
			array(
				$this->provider( ProviderCode::parse( 'gh' ), 'GitHub', $with_credentials ),
				$this->provider( ProviderCode::parse( 'bb' ), 'Bitbucket', $with_credentials ),
			)
		);
	}

	protected function provider( ProviderCode $code, string $label, bool $with_credentials = false ): RepositoryProvider {
		return new class( $code, $label, $with_credentials ) implements RepositoryProvider, ProviderCredentialPolicySupplier, \RAN\RepositoryProvider\WebhookNormalizer {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function __construct(
				private ProviderCode $code,
				private string $label,
				private bool $with_credentials
			) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata(
					$this->code,
					$this->label,
					'https://example.test/',
					'Owner',
					new ProviderAdminMetadata(
						$this->with_credentials ? array( new CredentialKindMetadata( 'api-key', 'API key', 'API key' ) ) : array(),
						$this->with_credentials ? array( new WebhookScopeMetadata( 'repository', 'Repository', true, 'Repository' ) ) : array(),
						navigation: new \RAN\RepositoryProvider\Admin\ProviderNavigationPlacement(
							\RAN\RepositoryProvider\Admin\ProviderNavigationPlacement::GIT_HOST,
							'gh' === $this->code->value ? 100 : 200
						)
					)
				);
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return ShippedSecretPolicyCatalog::create()->credential_policy( $this->code );
			}

			public function get_webhook_policy(): \RAN\RepositoryProvider\ProviderWebhookPolicy {
				$inner = ShippedSecretPolicyCatalog::create()->webhook_policy( $this->code );
				return new class( $inner ) implements \RAN\RepositoryProvider\ProviderWebhookPolicy {
					public function __construct( private \RAN\RepositoryProvider\ProviderWebhookPolicy $inner ) {}
					public function get_provider(): ProviderCode {
						return $this->inner->get_provider(); }
					public function get_retained_headers(): array {
						return $this->inner->get_retained_headers(); }
					public function get_signature_header(): string {
						return $this->inner->get_signature_header(); }
					public function normalize_webhook( array $metadata, #[\SensitiveParameter] mixed $secret ): array {
						return $this->inner->normalize_webhook( $metadata, $secret ); }
					public function get_constant_names(): array {
						return $this->inner->get_constant_names(); }
					public function webhook_from_constants( array $constants ): ?array {
						return $this->inner->webhook_from_constants( $constants ); }
					public function authorize_webhook( \RAN\RepositoryProvider\SignedWebhookVerification $verification, string $repository_authority_id, string $repository ): bool {
						return $this->inner->authorize_webhook( $verification, $repository_authority_id, $repository ); }
					public function repository_target_matches( string $target, string $repository_locator ): bool {
						return $this->inner->repository_target_matches( $target, $repository_locator ); }
					public function repository_webhook_settings_url( string $locator ): string {
						return 'https://example.test/' . trim( $locator, '/' ) . '/settings/hooks'; }
				};
			}

			public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
				throw new RuntimeException( 'Unused provider-route fixture method.' );
			}

			public function normalize_webhook( \RAN\RepositoryProvider\WebhookRequest $request ): \RAN\RepositoryProvider\WebhookEnvelope {
				unset( $request );
				return \RAN\RepositoryProvider\WebhookEnvelope::ignored();
			}
		};
	}
}
