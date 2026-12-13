<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RAN\Admin\AdminAddOnRegistry;
use RAN\Admin\AdminAddOnTab;
use RAN\Admin\BulkPackageAction;
use RAN\Admin\BulkPackageResult;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Admin\DevelopmentSafetyNoticeController;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\ProviderDocumentationPresenter;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\PublicRepositoryLookupProfileStore;
use RAN\Admin\RepositoryBranchCheckEvidenceStore;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Logging\TemporaryDebugCapture;
use RAN\Logging\BoosterLogger;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\WebhookScopeMetadata;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;

require_once __DIR__ . '/DevelopmentEnvironmentDetectorWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/src/Contract/ReleaseVersion.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
require_once __DIR__ . '/ReleaseManagement/Support/ReleaseManagementFixtures.php';
if ( ! class_exists( \RAN\Dashboard::class, false ) ) {
	require_once dirname( __DIR__, 2 ) . '/RAN/Dashboard.php';
}

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class DashboardIndexRoutingTest extends TestCase {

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

	public function test_development_safety_notice_dismissal_is_scoped_to_the_current_administrator(): void {
		$GLOBALS['ran_booster_dashboard_test_environment_type'] = 'local';
		$GLOBALS['ran_booster_repository_admin_user_meta'][7][ DevelopmentSafetyNoticeController::USER_META_KEY ] = array(
			'events' => array(
				DevelopmentSafetyNoticeController::SURFACE_ONBOARDING => array(
					'event' => DevelopmentSafetyNoticeController::ONBOARDING_NOTICE_STATE,
					'mode'  => \RAN\Admin\NoticePreference::MODE_DISMISS,
				),
			),
		);
		$predicate = new ReflectionMethod( Dashboard::class, 'should_show_local_development_notice' );
		$dashboard = $this->dashboard( $this->throwing_secrets() );

		self::assertFalse( $predicate->invoke( $dashboard, true, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
		self::assertFalse( $predicate->invoke( $dashboard, false, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
		self::assertTrue( $predicate->invoke( $dashboard, true, DevelopmentSafetyNoticeController::SURFACE_INSTALL ) );

		$GLOBALS['ran_booster_dashboard_test_user_id'] = 8;

		self::assertTrue( $predicate->invoke( $dashboard, true, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
		self::assertTrue( $predicate->invoke( $dashboard, true, DevelopmentSafetyNoticeController::SURFACE_INSTALL ) );
		self::assertFalse( $predicate->invoke( $dashboard, false, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
	}

	public function test_connect_preselection_accepts_only_a_foldered_plugin_and_an_owner_repository(): void {
		$read      = new ReflectionMethod( Dashboard::class, 'requested_connection' );
		$dashboard = $this->dashboard( $this->throwing_secrets() );

		$_GET = array(
			'connect'    => 'my-plugin/my-plugin.php',
			'repository' => 'Owner/my-plugin',
		);

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'  => true,
			'install_plugins' => false,
		);
		self::assertSame( array(), $read->invoke( $dashboard ), 'Preselection requires install_plugins.' );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'  => false,
			'install_plugins' => true,
		);
		self::assertSame( array(), $read->invoke( $dashboard ), 'Preselection requires manage_options.' );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'  => true,
			'install_plugins' => true,
		);
		$this->set_multisite( true );
		self::assertSame( array(), $read->invoke( $dashboard ), 'Multisite suppresses Connect preselection even for a super admin.' );
		$this->set_multisite( false );

		self::assertSame(
			array(
				'connect_identifier' => 'my-plugin/my-plugin.php',
				'connect_repository' => 'Owner/my-plugin',
			),
			$read->invoke( $dashboard )
		);

		$_GET = array(
			'connect'    => 'my-plugin/v1.0_main-file.php',
			'repository' => 'github/.github',
		);
		self::assertSame(
			array(
				'connect_identifier' => 'my-plugin/v1.0_main-file.php',
				'connect_repository' => 'github/.github',
			),
			$read->invoke( $dashboard ),
			'Valid plugin basenames with safe punctuation and dot-prefixed provider repositories preselect cleanly.'
		);

		foreach ( array( 'my-plugin/main.php', 'my-plugin/0_bootstrap.php' ) as $exact_plugin ) {
			$_GET = array( 'connect' => $exact_plugin );
			self::assertSame(
				array( 'connect_identifier' => $exact_plugin ),
				$read->invoke( $dashboard ),
				'Connect preselection preserves exact identifier: ' . $exact_plugin
			);
		}

		foreach ( array( 'my-plugin/_bootstrap.php', 'my-plugin/m%20ain.php', 'my-plugin/a&amp;b.php', 'my-plugin/a&b.php' ) as $unsupported_plugin ) {
			$_GET = array( 'connect' => $unsupported_plugin );
			self::assertSame(
				array(),
				$read->invoke( $dashboard ),
				'Unsupported plugin filename must not preselect Connect: ' . $unsupported_plugin
			);
		}

		$long_plugin = str_repeat( 'a', 101 ) . '/main.php';
		$_GET        = array(
			'connect'    => $long_plugin,
			'repository' => 'Owner/' . str_repeat( 'a', 101 ),
		);
		self::assertSame(
			array(
				'connect_identifier' => $long_plugin,
				'connect_repository' => 'Owner/' . str_repeat( 'a', 101 ),
			),
			$read->invoke( $dashboard ),
			'Supported folders over 100 chars preselect cleanly.'
		);

		$_GET = array(
			'connect'    => 'my-plugin/my-plugin.php',
			'repository' => 'owner/"><script>alert(1)</script>',
		);
		self::assertSame( array( 'connect_identifier' => 'my-plugin/my-plugin.php' ), $read->invoke( $dashboard ), 'An unusable repository leaves the field empty.' );

		foreach ( array( 'hello.php', '../../wp-config.php', 'x/"><svg onload=alert(1)>.php', 'my-plugin/ leading.php', "my-plugin/bad\x80.php", "my-plugin/bad\xFF.php", str_repeat( 'a', 192 ) . '/main.php', array( 'x/x.php' ) ) as $connect ) {
			$_GET = array(
				'connect'    => $connect,
				'repository' => 'owner/repo',
			);
			self::assertSame( array(), $read->invoke( $dashboard ), 'An unusable plugin file prefills nothing.' );
		}
	}

	public function test_connect_preselection_carries_validated_provider_and_subdirectory_for_readoption(): void {
		$read      = new ReflectionMethod( Dashboard::class, 'requested_connection' );
		$dashboard = $this->dashboard( $this->throwing_secrets() );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'  => true,
			'install_plugins' => true,
			'install_themes'  => true,
		);

		$_GET = array(
			'connect'      => 'my-plugin/my-plugin.php',
			'repository'   => 'workspace/my-repo',
			'provider'     => 'bb',
			'subdirectory' => 'packages/my-plugin/',
		);
		self::assertSame(
			array(
				'connect_identifier'   => 'my-plugin/my-plugin.php',
				'connect_repository'   => 'workspace/my-repo',
				'connect_provider'     => 'bb',
				'connect_subdirectory' => 'packages/my-plugin',
			),
			$read->invoke( $dashboard, 'plugin' ),
			'Valid non-GitHub provider and normalized subdirectory are carried for plugin re-adoption.'
		);

		$_GET = array(
			'connect'      => 'my-theme',
			'repository'   => 'workspace/theme-repo',
			'provider'     => 'bb',
			'subdirectory' => 'themes/my-theme',
		);
		self::assertSame(
			array(
				'connect_identifier'   => 'my-theme',
				'connect_repository'   => 'workspace/theme-repo',
				'connect_provider'     => 'bb',
				'connect_subdirectory' => 'themes/my-theme',
			),
			$read->invoke( $dashboard, 'theme' ),
			'Valid non-GitHub provider and subdirectory are carried for theme re-adoption.'
		);

		foreach ( array( 'overview', 'gh<script>', '../bad', 'UPPER', array( 'bb' ) ) as $bad_provider ) {
			$_GET = array(
				'connect'    => 'my-plugin/my-plugin.php',
				'repository' => 'workspace/my-repo',
				'provider'   => $bad_provider,
			);
			self::assertSame(
				array(
					'connect_identifier' => 'my-plugin/my-plugin.php',
					'connect_repository' => 'workspace/my-repo',
				),
				$read->invoke( $dashboard, 'plugin' ),
				'Invalid provider prefill is dropped while keeping valid connect and repository.'
			);
		}

		foreach ( array( '/leading', '../escape', 'a/../b', 'a\\\\b', 'packages/<script>', "bad\x80/sub", "sub\nline", array( 'packages/a' ) ) as $bad_subdirectory ) {
			$_GET = array(
				'connect'      => 'my-plugin/my-plugin.php',
				'repository'   => 'workspace/my-repo',
				'provider'     => 'gh',
				'subdirectory' => $bad_subdirectory,
			);
			self::assertSame(
				array(
					'connect_identifier' => 'my-plugin/my-plugin.php',
					'connect_repository' => 'workspace/my-repo',
					'connect_provider'   => 'gh',
				),
				$read->invoke( $dashboard, 'plugin' ),
				'Invalid subdirectory prefill is dropped safely.'
			);
		}
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_package_edit_route_gates_readopt_query_flag_on_all_three_capabilities( string $type ): void {
		$identifier = 'plugin' === $type ? 'fixture/fixture.php' : 'fixture';
		$package    = $this->managed_package( $identifier, 'Fixture Package', 'fixture-package' );
		$plugins    = $this->createMock( PluginRepository::class );
		$themes     = $this->createMock( ThemeRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );

		$update_cap  = 'plugin' === $type ? 'update_plugins' : 'update_themes';
		$install_cap = 'plugin' === $type ? 'install_plugins' : 'install_themes';
		$_GET        = array(
			'package' => $identifier,
			'readopt' => '1',
		);

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			$update_cap      => true,
			$install_cap     => true,
		);
		$dashboard                                = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes );
		$allowed                                  = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();
		self::assertTrue( $allowed['data']['package_readopt'] );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			$update_cap      => true,
			$install_cap     => false,
		);
		$without_install                          = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();
		self::assertFalse( $without_install['data']['package_readopt'] );
	}

	public function test_manage_package_route_preserves_percent_and_entity_filenames_without_aliasing(): void {
		$packages = array(
			'my-plugin/m%20ain.php' => $this->managed_package( 'my-plugin/m%20ain.php', 'Percent Plugin', 'percent-repo' ),
			'my-plugin/main.php'    => $this->managed_package( 'my-plugin/main.php', 'Main Plugin', 'main-repo' ),
			'my-plugin/a&amp;b.php' => $this->managed_package( 'my-plugin/a&amp;b.php', 'Entity Plugin', 'entity-repo' ),
			'my-plugin/a&b.php'     => $this->managed_package( 'my-plugin/a&b.php', 'Ampersand Plugin', 'amp-repo' ),
		);
		$plugins  = $this->createMock( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )
			->willReturnCallback(
				static function ( string $file ) use ( $packages ): Package {
					if ( ! isset( $packages[ $file ] ) ) {
						throw new PluginNotFound( $file );
					}

					return $packages[ $file ];
				}
			);
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins );

		foreach ( array_keys( $packages ) as $identifier ) {
			$_GET   = array( 'package' => $identifier );
			$result = $dashboard->get_plugins();

			self::assertSame( 'packages/edit', $result['view'], $identifier );
			self::assertSame( $identifier, $result['data']['package']->get_identifier(), 'Manage route must select the exact clicked plugin.' );
		}
	}

	public function test_create_route_reads_relink_as_connect_and_rejects_malformed_utf8(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'  => true,
			'install_plugins' => true,
		);
		$dashboard                                = $this->dashboard( $this->throwing_secrets(), database: new ReadyDashboardDatabase() );

		// The recovery link is an ordinary Connect link (#1424).
		$_GET   = array( 'relink' => "my-plugin/bad\x80.php" );
		$result = $dashboard->get_plugins_create();
		self::assertSame( 'packages/create', $result['view'] );
		self::assertArrayNotHasKey( 'recovery_identifier', $result['data'] );
		self::assertArrayNotHasKey( 'connect_identifier', $result['data'] );

		$_GET  = array( 'relink' => 'recovered/recovered.php' );
		$valid = $dashboard->get_plugins_create();
		self::assertSame( 'recovered/recovered.php', $valid['data']['connect_identifier'] );
	}

	public function test_repository_branch_check_rejects_missing_and_stale_nonce_without_provider_work(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider();
		$evidence  = new DashboardBranchCheckEvidenceStore();
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) ),
			branch_check_evidence: $evidence
		);
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$check     = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );

		self::assertNull( $check->invoke( $dashboard, $package, 'plugin' ) );

		$_GET = array( 'ran_booster_repository_branch_check' => '1' );
		self::assertNull( $check->invoke( $dashboard, $package, 'plugin' ) );

		$_GET = array(
			'ran_booster_repository_branch_check'  => 'not-a-value',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);
		self::assertNull( $check->invoke( $dashboard, $package, 'plugin' ) );

		$_GET['_ran_booster_repository_branch_nonce'] = \RAN\wp_create_nonce(
			'ran-booster-repository-branch-check|plugin|different/example.php|branch|1'
		);
		self::assertNull( $check->invoke( $dashboard, $package, 'plugin' ) );

		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		$_GET['_ran_booster_repository_branch_nonce']               = \RAN\wp_create_nonce(
			\RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' )
		);
		self::assertNull( $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( 0, $provider->prepare_calls );
		self::assertSame( array(), $evidence->database->records, 'Only an explicit, nonce-checked check writes a record; a save or reinstall carries no check request.' );
	}

	public function test_a_check_that_never_starts_stores_nothing_and_keeps_the_earlier_result(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider();
		$evidence  = new DashboardBranchCheckEvidenceStore();
		$lock      = new DashboardBranchCheckUpdaterLock();
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ), branch_check_evidence: $evidence, branch_check_lock: $lock );
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$check     = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);
		self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
		$records = $evidence->database->records;

		$lock->acquire_fails                         = true;
		$_GET['ran_booster_repository_branch_check'] = '2';
		self::assertSame( 'unable_to_check', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( $records, $evidence->database->records );
		self::assertSame( 'verified', $evidence->find( 'plugin', $package, null )['outcome'] ?? null );
	}

	public function test_repository_branch_check_uses_exact_saved_target_and_cleans_prepared_authority(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider();
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) )
		);
		$package   = $this->managed_package(
			'example/example.php',
			'Example',
			'repo-42',
			repository: 'owner/example',
			branch: 'feature/test'
		);
		$check     = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce(
				\RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' )
			),
		);

		self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( 1, $provider->prepare_calls );
		self::assertSame( 1, $provider->resolved_ref_calls );
		self::assertSame( 1, $provider->cleanup_calls );
		self::assertSame( 'owner/example', $provider->request?->repository->locator );
		self::assertSame( 'repo-42', $provider->request->repository->provider_repository_id );
		self::assertSame( 'feature/test', $provider->request->ref );
		self::assertNull( $provider->request->expected_branch );
		self::assertFalse( $provider->request->repository->private );
		self::assertNull( $provider->request->repository->credential_id );
	}

	public function test_repository_branch_check_consumes_its_one_time_marker_before_repeating_remote_work(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider();
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) ),
			branch_check_evidence: new DashboardBranchCheckEvidenceStore()
		);
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$check     = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertThat( $check->invoke( $dashboard, $package, 'plugin' ), self::identicalTo( 'verified' ) );
		self::assertSame( 1, $provider->prepare_calls );

		// Check branch carries a fresh one-time value, so the same package and nonce ask the provider again.
		$args = \RAN\Admin\PackageAdminController::repository_branch_check_args( $package, 'plugin' );
		self::assertSame( \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ), $args['_ran_booster_repository_branch_nonce'] );
		$_GET = $args;
		self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertThat( $check->invoke( $dashboard, $package, 'plugin' ), self::identicalTo( 'verified' ) );
		self::assertSame( 2, $provider->prepare_calls, 'A reload of the same check reuses its result.' );
	}

	public function test_repository_branch_check_holds_the_shared_updater_lock_during_provider_access(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider                     = new DashboardBranchCheckProvider();
		$lock                         = new DashboardBranchCheckUpdaterLock();
		$dashboard                    = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) ),
			branch_check_lock: $lock
		);
		$provider->on_provider_access = static fn () => $lock->record_provider_access();
		$package                      = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$check                        = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET                         = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( array( 'acquire', 'release:branch-check-lock' ), $lock->events );
		self::assertTrue( $lock->was_held_during( 'provider_access' ) );
	}

	public function test_branch_history_completes_only_after_cleanup_and_lock_release(): void {
		foreach ( array( 'success', 'cleanup', 'release' ) as $failure ) {
			$GLOBALS['ran_booster_dashboard_test_user_meta']            = array();
			$GLOBALS['ran_booster_dashboard_test_transients']           = array();
			$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
			$provider                     = new DashboardBranchCheckProvider( cleanup_fails: 'cleanup' === $failure );
			$evidence                     = new DashboardBranchCheckEvidenceStore();
			$lock                         = new DashboardBranchCheckUpdaterLock();
			$lock->release_fails          = 'release' === $failure;
			$provider->on_provider_access = static function () use ( $evidence ): void {
				self::assertSame( 'incomplete', $evidence->database->records[1]['status'] );
			};
			$dashboard                    = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ), branch_check_evidence: $evidence, branch_check_lock: $lock );
			$package                      = $this->managed_package( 'example/example.php', 'Example', 'repo-42', repository: 'owner/example', branch: 'main' );
			$check                        = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
			$_GET                         = array(
				'ran_booster_repository_branch_check'  => '1',
				'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
			);
			self::assertSame( 'success' === $failure ? 'verified' : 'unable_to_check', $check->invoke( $dashboard, $package, 'plugin' ) );
			self::assertSame( 1, $provider->cleanup_calls );
			self::assertSame( array( 'acquire', 'release:branch-check-lock' ), $lock->events );
			self::assertSame( 'success' === $failure ? 'succeeded' : 'failed', $evidence->database->records[1]['status'] );
			self::assertInstanceOf( \RAN\Activity\ActivityProgress::class, $provider->request?->progress );
			self::assertNotInstanceOf( \RAN\Activity\ActivityOperation::class, $provider->request->progress );
		}
	}

	public function test_repository_branch_check_does_not_reuse_verified_marker_after_its_exact_evidence_is_cleared(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider();
		$evidence  = new DashboardBranchCheckEvidenceStore();
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) ),
			branch_check_evidence: $evidence
		);
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$check     = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
		$evidence->clear( 'plugin', $package );
		self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( 2, $provider->prepare_calls );
	}

	public function test_repository_branch_check_maps_advisory_evidence_write_failure_without_crashing_settings(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider();
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) ),
			branch_check_evidence: new ThrowingDashboardBranchCheckEvidenceStore()
		);
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$check     = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'unable_to_check', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( 0, $provider->prepare_calls );
	}

	public function test_repository_branch_check_does_not_reuse_its_marker_after_credential_or_default_access_generation_changes(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider         = new DashboardBranchCheckProvider();
		$lookup           = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->profiles = array( 'gh' => 'public-profile' );
		$evidence         = new DashboardBranchCheckEvidenceStore();
		$dashboard        = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) ),
			public_lookup_profiles: $lookup,
			branch_check_evidence: $evidence
		);
		$package          = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$check            = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET             = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
		$evidence->bump_profile_generation( 'gh', 'public-profile' );
		self::assertThat( $check->invoke( $dashboard, $package, 'plugin' ), self::identicalTo( 'verified' ) );
		$evidence->bump_provider_generation( 'gh' );
		self::assertThat( $check->invoke( $dashboard, $package, 'plugin' ), self::identicalTo( 'verified' ) );
		self::assertSame( 3, $provider->prepare_calls );
	}

	public function test_repository_branch_check_is_captured_as_sanitized_operational_evidence(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$directory = sys_get_temp_dir() . '/ran-booster-branch-check-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test-only private fixture directory.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json' );
		$capture->start();
		BoosterLogger::configure_capture( $capture );
		try {
			$provider  = new DashboardBranchCheckProvider();
			$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
			$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
			$_GET      = array(
				'ran_booster_repository_branch_check'  => '1',
				'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
			);
			( new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' ) )->invoke( $dashboard, $package, 'plugin' );
			$line = $capture->snapshot()['entries'][0]['line'];
			self::assertStringContainsString( 'repository branch check completed', $line );
			self::assertStringContainsString( '"event":"repository_branch_checked"', $line );
			self::assertStringNotContainsString( 'owner/repository', $line );
		} finally {
			BoosterLogger::configure_capture( null );
			foreach ( array( $directory . '/ran-booster-debug.php', $directory . '/ran-booster-debug.php.lock' ) as $path ) {
				if ( is_file( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only fixture cleanup.
					unlink( $path );
				}
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test-only fixture cleanup.
				rmdir( $directory );
			}
		}
	}

	public function test_repository_branch_check_uses_package_credential_before_provider_default_public_lookup_profile(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider         = new DashboardBranchCheckProvider();
		$lookup           = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->profiles = array( 'gh' => 'public-profile' );
		$dashboard        = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) ),
			public_lookup_profiles: $lookup
		);
		$check            = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		foreach ( array(
			'deployment-profile' => 'deployment-profile',
			''                   => 'public-profile',
		) as $package_credential => $expected ) {
			$package = $this->managed_package( 'example/example.php', 'Example', 'repo-42', credential_id: $package_credential );
			$_GET    = array(
				'ran_booster_repository_branch_check'  => '1',
				'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce(
					\RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' )
				),
			);

			self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
			self::assertSame( 'owner/repository', $provider->request?->repository->locator );
			self::assertSame( 'repo-42', $provider->request->repository->provider_repository_id );
			self::assertFalse( $provider->request->repository->private );
			self::assertSame( $expected, $provider->request->repository->credential_id );
		}
	}

	public function test_repository_branch_check_replaces_earlier_evidence_when_the_provider_is_unavailable(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$evidence = new DashboardBranchCheckEvidenceStore();
		$package  = $this->managed_package( 'provider-missing/example.php', 'Example', 'repo-42' );
		$evidence->begin_check( 'plugin', $package, null );
		$evidence->record( 'plugin', $package, null, 'verified' );
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry(),
			branch_check_evidence: $evidence
		);
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce(
				\RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' )
			),
		);

		$outcome = ( new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' ) )->invoke( $dashboard, $package, 'plugin' );

		self::assertSame( 'provider_unavailable', $outcome );
		self::assertSame( 'provider_unavailable', $evidence->find( 'plugin', $package, null )['outcome'] ?? null );
	}

	public function test_repository_branch_check_drops_astored_public_profile_without_the_declared_capability(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider         = new DashboardUncredentialedBranchCheckProvider();
		$lookup           = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->profiles = array( 'gh' => 'public-profile' );
		$dashboard        = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) ),
			public_lookup_profiles: $lookup
		);
		$package          = $this->managed_package( 'no-capability/example.php', 'Example', 'repo-42' );
		$_GET             = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce(
				\RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' )
			),
		);

		$outcome = ( new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' ) )->invoke( $dashboard, $package, 'plugin' );

		self::assertSame( 'verified', $outcome );
		self::assertNull( $provider->request?->repository->credential_id );
	}

	public function test_repository_branch_check_does_not_rewrite_private_package_access_as_public_lookup(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider         = new DashboardBranchCheckProvider();
		$lookup           = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->profiles = array( 'gh' => 'public-profile' );
		$dashboard        = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) ),
			public_lookup_profiles: $lookup
		);
		$package          = $this->managed_package( 'example/example.php', 'Example', 'repo-42', credential_id: 'deployment-profile', is_private: true );
		$check            = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET             = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce(
				\RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' )
			),
		);

		self::assertSame( 'verified', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertTrue( $provider->request?->repository->private );
		self::assertSame( 'deployment-profile', $provider->request->repository->credential_id );
	}

	public function test_repository_branch_check_verifies_aconfigured_subdirectory_when_the_provider_supports_it(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider();
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42', subdirectory: 'packages/example' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'verified', ( new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' ) )->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( 1, $provider->path_calls );
		self::assertSame( 'packages/example', $provider->path );
	}

	public function test_repository_branch_check_reports_amissing_configured_subdirectory_precisely(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider( path_exists: false );
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42', subdirectory: 'packages/missing' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'subdirectory_unavailable', ( new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' ) )->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( 1, $provider->path_calls );
		self::assertSame( 1, $provider->cleanup_calls );
	}

	public function test_repository_branch_check_reuses_missing_configured_subdirectory_outcome_without_provider_or_path_work(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider( path_exists: false );
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42', subdirectory: 'packages/missing' );
		$check     = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'subdirectory_unavailable', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertThat( $check->invoke( $dashboard, $package, 'plugin' ), self::identicalTo( 'subdirectory_unavailable' ) );
		self::assertSame( 1, $provider->prepare_calls );
		self::assertSame( 1, $provider->path_calls );
	}

	public function test_repository_branch_check_distinguishes_an_unavailable_path_check_from_amissing_path(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider( path_check_fails: true );
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42', subdirectory: 'packages/example' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'subdirectory_unverified', ( new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' ) )->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( 1, $provider->path_calls );
		self::assertSame( 1, $provider->cleanup_calls );
	}

	public function test_repository_branch_check_reuses_unavailable_configured_subdirectory_outcome_without_provider_or_path_work(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider( path_check_fails: true );
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42', subdirectory: 'packages/example' );
		$check     = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'subdirectory_unverified', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertThat( $check->invoke( $dashboard, $package, 'plugin' ), self::identicalTo( 'subdirectory_unverified' ) );
		self::assertSame( 1, $provider->prepare_calls );
		self::assertSame( 1, $provider->path_calls );
	}

	public function test_repository_branch_check_defers_the_subdirectory_when_the_provider_cannot_inspect_folders(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProviderWithoutPathInspector();
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42', subdirectory: 'packages/example' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		self::assertSame( 'subdirectory_deferred', ( new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' ) )->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( 0, $provider->path_calls );
	}

	/** @return array<string, array{string, string}> */
	public static function save_check_outcomes(): array {
		return array(
			'missing branch'           => array( 'branch_unavailable', '<a href="{href}">The saved branch could not be found.</a> Check the branch name on the provider.' ),
			'redirected branch'        => array( 'branch_redirected', '<a href="{href}">The branch lookup was redirected.</a> The branch may have been renamed or the repository moved. Check the current name on the provider.' ),
			'unavailable provider'     => array( 'provider_unavailable', '<a href="{href}">The saved Git provider is unavailable, so Booster could not check the repository and branch.</a>' ),
			'unable to check'          => array( 'unable_to_check', '<a href="{href}">Booster could not access the saved repository and branch.</a> Check the branch name and repository access, then try again.' ),
			'missing subdirectory'     => array( 'subdirectory_unavailable', '<a href="{href}">The saved branch is accessible, but Booster could not find the configured subdirectory.</a> Check the path and try again.' ),
			'unchecked subdirectory'   => array( 'subdirectory_unverified', '<a href="{href}">The saved branch is accessible, but Booster could not check the configured subdirectory.</a> Try again later.' ),
			'passing check'            => array( 'verified', '' ),
			'provider cannot check it' => array( 'subdirectory_deferred', '' ),
		);
	}

	#[DataProvider( 'save_check_outcomes' )]
	public function test_a_save_whose_branch_check_does_not_pass_says_so_beside_the_saved_notice( string $outcome, string $warning ): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider = match ( $outcome ) {
			'branch_unavailable' => new DashboardBranchCheckProvider( prepare_failure: 'ref_not_found' ),
			'branch_redirected' => new DashboardBranchCheckProvider( prepare_failure: 'redirect_blocked' ),
			'unable_to_check' => new DashboardBranchCheckProvider( cleanup_fails: true ),
			'subdirectory_unavailable' => new DashboardBranchCheckProvider( path_exists: false ),
			'subdirectory_unverified' => new DashboardBranchCheckProvider( path_check_fails: true ),
			'subdirectory_deferred' => new DashboardBranchCheckProviderWithoutPathInspector(),
			default => new DashboardBranchCheckProvider(),
		};
		$package = $this->managed_package( 'example/example.php', 'Example', 'repo-42', subdirectory: 'packages/example' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			plugins: $plugins,
			providers: new ProviderRegistry( 'provider_unavailable' === $outcome ? array() : array( $provider ) )
		);
		$check     = \RAN\Admin\PackageAdminController::repository_branch_check_args( $package, 'plugin' );
		$saved     = array(
			'package'                   => 'example/example.php',
			'ran_booster_result'        => 'edit',
			'ran_booster_package'       => 'example/example.php',
			'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|plugin|edit|example/example.php' ),
			'return_type'               => 'plugin',
			'return_s'                  => 'needle',
		);

		// The save returns with its result marker, its check and the list it came from.
		$_GET = $saved + $check;
		$data = $dashboard->get_plugins()['data'];

		self::assertSame( $outcome, $data['repository_branch_check_outcome'] );
		self::assertSame( 'Plugin was successfully saved.', $dashboard->messages[0]['message'] );
		self::assertSame( 'success', $dashboard->messages[0]['type'] );
		if ( '' === $warning ) {
			self::assertCount( 1, $dashboard->messages, 'A passing or deferred check adds nothing to the saved notice.' );
			self::assertFalse( $data['package_source']['advanced_open'] );
		} else {
			self::assertCount( 2, $dashboard->messages );
			if ( 1 !== preg_match( '/\A<a href="([^"]+)">/', $dashboard->messages[1]['message'], $link ) ) {
				self::fail( 'The warning starts with its link.' );
			}
			self::assertSame(
				array(
					'type'     => 'warning',
					'code'     => 'ran_booster_package_branch_check',
					'feedback' => 'package_branch_check',
					'message'  => str_replace( '{href}', $link[1], $warning ),
				),
				$dashboard->messages[1]
			);
			self::assertTrue( $data['package_source']['advanced_open'], 'Advanced settings open on the card the warning links to.' );

			// The link reopens this package's card with Advanced settings open, on the save's own check and without its result marker.
			$href = html_entity_decode( $link[1], ENT_QUOTES );
			self::assertSame( 1, preg_match( '/\A(.+\/admin\.php)\?([^#]+)#ran-booster-branch-readiness\z/', $href, $parts ) );
			parse_str( $parts[2] ?? '', $target );
			// WordPress leaves value encoding to the caller; this routing double encodes again, so undo one layer.
			$target = array_map( static fn ( mixed $value ): string => is_string( $value ) ? rawurldecode( $value ) : '', $target );
			self::assertSame(
				array(
					'page'                      => 'ran-booster-plugins',
					'package'                   => 'example/example.php',
					'source_view'               => 'branch',
					'ran_booster_open_advanced' => '1',
				) + $check + array(
					'return_type' => 'plugin',
					'return_s'    => 'needle',
				),
				$target
			);
			self::assertSame( \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ), $target['_ran_booster_repository_branch_nonce'], 'The same nonce as the Check branch form on the page.' );

			// Following it shows the same result from the cached check: no provider call, no saved notice, no top warning.
			self::assertInstanceOf( DashboardBranchCheckProvider::class, $provider );
			$calls               = $provider->prepare_calls;
			$dashboard->messages = array();
			$_GET                = $target;
			$data                = $dashboard->get_plugins()['data'];

			self::assertSame( $outcome, $data['repository_branch_check_outcome'] );
			self::assertSame( $calls, $provider->prepare_calls );
			self::assertSame( array(), $dashboard->messages );
			self::assertTrue( $data['package_source']['advanced_open'] );
		}

		// A result marker for another package does not carry this package's check result.
		$dashboard->messages = array();
		$_GET                = array(
			'ran_booster_package'       => 'other/other.php',
			'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|plugin|edit|other/other.php' ),
		) + $saved + $check;
		$dashboard->get_plugins();

		self::assertCount( 1, $dashboard->messages );

		// Check branch runs the same check without the save's result marker, so it adds no notice.
		$dashboard->messages = array();
		$_GET                = array(
			'package'     => 'example/example.php',
			'source_view' => 'branch',
		) + \RAN\Admin\PackageAdminController::repository_branch_check_args( $package, 'plugin' );
		$data                = $dashboard->get_plugins()['data'];

		self::assertSame( $outcome, $data['repository_branch_check_outcome'] );
		self::assertSame( array(), $dashboard->messages );
	}

	public function test_a_save_whose_branch_check_rejects_the_credential_links_credentials_only_with_authority(): void {
		$package = $this->managed_package( 'example/example.php', 'Example', 'repo-42', credential_id: 'cred-77' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );

		$run = function ( bool $activate_plugins ) use ( $package, $plugins ): string {
			$GLOBALS['ran_booster_dashboard_test_transients']             = array();
			$GLOBALS['ran_booster_test_capabilities']['manage_options']   = true;
			$GLOBALS['ran_booster_test_capabilities']['update_plugins']   = true;
			$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = $activate_plugins;
			$provider  = new DashboardBranchCheckProvider( prepare_failure: 'credential_rejected' );
			$registry  = GitHubSupplierState::apply( new ProviderRegistry( array( $provider ) ), ProviderRegistry::GITHUB_BUNDLED );
			$dashboard = $this->dashboard(
				$this->throwing_secrets(),
				plugins: $plugins,
				providers: $registry
			);
			$check     = \RAN\Admin\PackageAdminController::repository_branch_check_args( $package, 'plugin' );
			$_GET      = array(
				'package'                   => 'example/example.php',
				'ran_booster_result'        => 'edit',
				'ran_booster_package'       => 'example/example.php',
				'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|plugin|edit|example/example.php' ),
			) + $check;
			$dashboard->get_plugins();
			self::assertCount( 2, $dashboard->messages );
			return (string) $dashboard->messages[1]['message'];
		};

		try {
			$authorized = $run( true );
			self::assertStringContainsString(
				'Replace or update it. <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials&amp;replace_credential=cred-77">Check saved credentials</a>',
				$authorized
			);

			$unauthorized = $run( false );
			self::assertStringContainsString( 'Replace or update it.', $unauthorized );
			self::assertStringNotContainsString( 'view=credentials', $unauthorized );
			self::assertStringNotContainsString( 'cred-77', $unauthorized );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities']['activate_plugins'] );
		}
	}

	public function test_post_save_branch_check_links_unavailable_credential_and_survives_non_english_translations(): void {
		$package = $this->managed_package( 'example/example.php', 'Example', 'repo-42', credential_id: 'cred-88' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );

		$run = function ( string $prepare_failure, bool $activate_plugins ) use ( $package, $plugins ): string {
			$GLOBALS['ran_booster_dashboard_test_transients']             = array();
			$GLOBALS['ran_booster_test_capabilities']['manage_options']   = true;
			$GLOBALS['ran_booster_test_capabilities']['update_plugins']   = true;
			$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = $activate_plugins;
			$provider  = new DashboardBranchCheckProvider( prepare_failure: $prepare_failure );
			$registry  = GitHubSupplierState::apply( new ProviderRegistry( array( $provider ) ), ProviderRegistry::GITHUB_BUNDLED );
			$dashboard = $this->dashboard(
				$this->throwing_secrets(),
				plugins: $plugins,
				providers: $registry
			);
			$check     = \RAN\Admin\PackageAdminController::repository_branch_check_args( $package, 'plugin' );
			$_GET      = array(
				'package'                   => 'example/example.php',
				'ran_booster_result'        => 'edit',
				'ran_booster_package'       => 'example/example.php',
				'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|plugin|edit|example/example.php' ),
			) + $check;
			$dashboard->get_plugins();
			self::assertCount( 2, $dashboard->messages );
			return (string) $dashboard->messages[1]['message'];
		};

		$previous_translations = $GLOBALS['ran_booster_admin_test_translations'] ?? null;
		try {
			// Single-sentence credential_unavailable (from provider_credential_unavailable) still gets the link when authorized.
			$unavailable_authorized = $run( 'credential_store_unavailable', true );
			self::assertStringContainsString( 'Booster could not read the saved credential.', $unavailable_authorized );
			self::assertStringContainsString(
				'<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials&amp;replace_credential=cred-88">Check saved credentials</a>',
				$unavailable_authorized
			);

			$unavailable_unauthorized = $run( 'credential_store_unavailable', false );
			self::assertStringContainsString( 'Booster could not read the saved credential.', $unavailable_unauthorized );
			self::assertStringNotContainsString( 'view=credentials', $unavailable_unauthorized );
			self::assertStringNotContainsString( 'cred-88', $unavailable_unauthorized );

			// Non-English translated sentence without the English substring still renders the standalone link cleanly.
			$GLOBALS['ran_booster_admin_test_translations']['ran-booster'] = array(
				'Replace or update it.'   => 'Ersetzen oder aktualisieren Sie die Zugangsdaten.',
				'Check saved credentials' => 'Gespeicherte Zugangsdaten prüfen',
			);
			$translated_authorized = $run( 'credential_rejected', true );
			self::assertStringContainsString(
				'Ersetzen oder aktualisieren Sie die Zugangsdaten. <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials&amp;replace_credential=cred-88">Gespeicherte Zugangsdaten prüfen</a>',
				$translated_authorized
			);
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities']['activate_plugins'] );
			if ( null === $previous_translations ) {
				unset( $GLOBALS['ran_booster_admin_test_translations'] );
			} else {
				$GLOBALS['ran_booster_admin_test_translations'] = $previous_translations;
			}
		}
	}

	public function test_anonymous_public_package_not_found_save_and_check_notice_does_not_mention_selected_credential(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider = new DashboardBranchCheckProvider( prepare_failure: 'repository_not_found_or_no_access' );
		$package  = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			plugins: $plugins,
			providers: new ProviderRegistry( array( $provider ) )
		);
		$check     = \RAN\Admin\PackageAdminController::repository_branch_check_args( $package, 'plugin' );
		$_GET      = array(
			'package'                   => 'example/example.php',
			'ran_booster_result'        => 'edit',
			'ran_booster_package'       => 'example/example.php',
			'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|plugin|edit|example/example.php' ),
		) + $check;
		$data      = $dashboard->get_plugins()['data'];

		self::assertSame( 'not_found_or_no_access', $data['repository_branch_check_outcome'] );
		self::assertCount( 2, $dashboard->messages );
		$warning_message = (string) ( $dashboard->messages[1]['message'] ?? '' );
		self::assertStringContainsString( 'The repository was not found, or it is private and requires a credential.', $warning_message );
		self::assertStringContainsString( 'Check that the repository exists, or select a credential that can access it.', $warning_message );
		self::assertStringNotContainsString( 'selected credential', $warning_message );
	}

	public function test_reopening_superseded_save_and_check_url_suppresses_stale_branch_check_notice(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider = new DashboardBranchCheckProvider();
		$package  = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$check = \RAN\Admin\PackageAdminController::repository_branch_check_args( $package, 'plugin' );
		$saved = array(
			'package'                   => 'example/example.php',
			'ran_booster_result'        => 'edit',
			'ran_booster_package'       => 'example/example.php',
			'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|plugin|edit|example/example.php' ),
		);

		// Case 1: Reopening the signed save-and-check URL after a newer passing branch check suppresses the stale warning notice.
		$stored_evidence = $this->createStub( \RAN\Admin\RepositoryBranchCheckEvidenceStore::class );
		$stored_evidence->method( 'profile_fingerprint_for' )->willReturn( 'current-access' );
		$stored_evidence->method( 'find' )->willReturn(
			array(
				'outcome'    => 'verified',
				'checked_at' => '2026-11-21T10:10:00Z',
			)
		);
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			plugins: $plugins,
			providers: new ProviderRegistry( array( $provider ) ),
			branch_check_evidence: $stored_evidence
		);
		$action    = \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' );
		$marker    = 'ran_booster_branch_check_' . hash(
			'sha256',
			\RAN\get_current_user_id() . "\0" . $action . "\0" . $check['_ran_booster_repository_branch_nonce'] . "\0" . $check['ran_booster_repository_branch_check'] . "\0current-access"
		);
		$GLOBALS['ran_booster_dashboard_test_transients'][ $marker ] = array(
			'outcome'    => 'credential_rejected',
			'checked_at' => '2026-11-21T10:00:00Z',
		);

		$_GET = $saved + $check;
		$data = $dashboard->get_plugins()['data'];

		self::assertSame( 'credential_rejected', $data['repository_branch_check_outcome'] );
		self::assertTrue( $data['repository_branch_check_replayed'] );
		self::assertSame( '2026-11-21T10:00:00Z', $data['repository_branch_check_replayed_at'] );
		self::assertCount( 1, $dashboard->messages, 'A superseded replayed check must not emit ran_booster_package_branch_check.' );
		self::assertSame( 'success', $dashboard->messages[0]['type'] );
		self::assertFalse( $data['package_source']['advanced_open'] );

		// Case 2: Reopening the signed save-and-check URL after a newer passing update attempt also suppresses the stale warning notice.
		$failed_evidence = $this->createStub( \RAN\Admin\RepositoryBranchCheckEvidenceStore::class );
		$failed_evidence->method( 'profile_fingerprint_for' )->willReturn( 'current-access' );
		$failed_evidence->method( 'current_generation' )->willReturn( 0 );
		$failed_evidence->method( 'find' )->willReturn(
			array(
				'outcome'    => 'credential_rejected',
				'checked_at' => '2026-11-21T10:00:00Z',
			)
		);
		require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
		$attempt_db       = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$attempt_req      = new \RAN\Deployment\DeploymentRequest(
			(string) $package->get_repository(),
			null,
			false,
			(string) $package->get_branch(),
			(string) $package->get_slug(),
			null,
			\RAN\Deployment\DeploymentPolicy::MANUAL,
			1,
			50 * 1024 * 1024,
			'example/example.php',
			\RAN\AdoptionIdentity::of( $package )
		);
		$attempt_db->rows = array(
			9 => array(
				'id'                      => 9,
				'correlation_id'          => str_repeat( 'b', 32 ),
				'source'                  => 'manual',
				'operation'               => 'update',
				'package_type'            => 'plugin',
				'package_slug'            => (string) $package->get_slug(),
				'package_source'          => 'branch',
				'package_source_revision' => 1,
				'provider'                => 'gh',
				'provider_repository_id'  => 'repo-42',
				'requested_ref'           => (string) $package->get_branch(),
				'resolved_ref'            => null,
				'delivery_id'             => null,
				'delivery_digest'         => null,
				'state'                   => \RAN\Deployment\DeploymentState::SUCCEEDED->value,
				'mutation_started_at'     => null,
				'outcome_code'            => \RAN\Deployment\DeploymentOutcome::CODE_DEPLOYED,
				'request_json'            => $attempt_req->to_json(),
				'created_at'              => '2026-11-21 10:04:00',
				'finished_at'             => '2026-11-21 10:05:00',
				'resolved_at'             => null,
				'resolved_by'             => null,
			),
		);
		$attempts         = new DeploymentAttemptRepository(
			$attempt_db,
			'wp_ran_booster_deployment_attempts',
			static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-11-21 10:05:00', new \DateTimeZone( 'UTC' ) ),
			database_lifecycle: $this->createStub( Database::class )
		);
		$dashboard_update = $this->dashboard(
			$this->throwing_secrets(),
			deployment_attempts: $attempts,
			plugins: $plugins,
			providers: new ProviderRegistry( array( $provider ) ),
			branch_check_evidence: $failed_evidence
		);

		$_GET        = $saved + $check;
		$update_data = $dashboard_update->get_plugins()['data'];

		self::assertCount( 1, $dashboard_update->messages, 'A newer passing update must also suppress the replayed ran_booster_package_branch_check notice.' );
		self::assertSame( 'success', $dashboard_update->messages[0]['type'] );
		self::assertFalse( $update_data['package_source']['advanced_open'] );
	}

	public function test_repository_branch_check_fails_closed_when_cleanup_fails(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$provider  = new DashboardBranchCheckProvider( cleanup_fails: true );
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			providers: new ProviderRegistry( array( $provider ) )
		);
		$package   = $this->managed_package( 'example/example.php', 'Example', 'repo-42' );
		$check     = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce(
				\RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' )
			),
		);

		self::assertSame( 'unable_to_check', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( 1, $provider->prepare_calls );
		self::assertSame( 1, $provider->cleanup_calls );
	}

	public function test_a_release_save_runs_the_post_save_release_check_once_and_warns_on_failure_for_plugins_and_themes(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$GLOBALS['ran_booster_test_capabilities']['update_plugins'] = true;
		$GLOBALS['ran_booster_test_capabilities']['update_themes']  = true;

		/** @var list<array{0: 'plugin'|'theme', 1: string, 2: string, 3: string, 4: string}> $cases */
		$cases = array(
			array( 'plugin', 'example/example.php', 'release_current', '', '' ),
			array( 'theme', 'example-theme', 'refresh_rejected', 'warning', 'cannot be used' ),
			array( 'plugin', 'example/example.php', 'refresh_check_failed', 'error', 'release check failed' ),
			array( 'plugin', 'example/example.php', 'refresh_skipped_disabled', 'info', 'Check not run.' ),
			array( 'theme', 'example-theme', 'refresh_skipped_forced_off', 'info', 'Check not run.' ),
		);
		foreach ( $cases as [$type, $identifier, $outcome_code, $expected_notice_type, $expected_snippet] ) {
			$GLOBALS['ran_booster_dashboard_test_transients'] = array();
			$package = $this->managed_package(
				$identifier,
				'plugin' === $type ? 'Example' : 'Example Theme',
				'repo-42',
				source: \RAN\PackageSource::RELEASE_ASSET,
				credential_id: 'edited-cred'
			);

			$plugins = $this->createStub( PluginRepository::class );
			$themes  = $this->createStub( ThemeRepository::class );
			if ( 'plugin' === $type ) {
				$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
			} else {
				$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
			}

			$dashboard = $this->dashboard(
				$this->throwing_secrets(),
				plugins: $plugins,
				themes: $themes
			);
			$check     = \RAN\Admin\PackageAdminController::release_check_args( $package, $type );
			$saved     = array(
				'package'                   => $identifier,
				'ran_booster_result'        => 'edit',
				'ran_booster_package'       => $identifier,
				'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|' . $type . '|edit|' . $identifier ),
			);

			$calls             = array();
			$concurrent_checks = new \ArrayObject();
			$GLOBALS['ran_booster_dashboard_test_filters']['ran_booster_admin_package_save_release_check'] = array(
				function ( mixed $value, string $seen_type, string $seen_identifier, int $seen_revision ) use ( &$calls, $concurrent_checks, $outcome_code, $plugins, $themes, $saved, $check ): array {
					unset( $value );
					$calls[] = array( $seen_type, $seen_identifier, $seen_revision );
					if ( 0 === $concurrent_checks->count() ) {
						// A concurrent request arriving before the first writes its completion marker must not re-run the provider.
						$concurrent_checks->append( true );
						$concurrent = $this->dashboard(
							$this->throwing_secrets(),
							plugins: $plugins,
							themes: $themes
						);
						$_GET       = $saved + $check;
						'plugin' === $seen_type ? $concurrent->get_plugins() : $concurrent->get_themes();
					}
					return array(
						'type'       => $seen_type,
						'identifier' => $seen_identifier,
						'code'       => $outcome_code,
						'successful' => 'release_current' === $outcome_code,
					);
				},
			);

			try {
				$_GET = $saved + $check;
				$data = 'plugin' === $type ? $dashboard->get_plugins()['data'] : $dashboard->get_themes()['data'];

				self::assertSame( 1, $concurrent_checks->count() );
				self::assertSame( array( array( $type, $identifier, 1 ) ), $calls, 'Concurrent loads must not run the post-save release refresh twice.' );
				if ( '' === $expected_notice_type ) {
					self::assertCount( 1, $dashboard->messages );
					self::assertFalse( $data['package_source']['advanced_open'] );
				} else {
					self::assertCount( 2, $dashboard->messages );
					self::assertSame( $expected_notice_type, $dashboard->messages[1]['type'] );
					self::assertSame( 'ran_booster_package_release_check', $dashboard->messages[1]['code'] );
					self::assertSame( 'package_release_check', $dashboard->messages[1]['feedback'] );
					$release_notice_check = \RAN\Admin\Feedback\FeedbackFlash::check_result( $outcome_code );
					if ( is_array( $release_notice_check ) && '' !== $release_notice_check[2] ) {
						$expected_detail_html = \RAN\Admin\Feedback\FeedbackFlash::check_result_detail_html(
							$outcome_code,
							(string) ( $package->get_provider_code() ?? '' ),
							$type,
							$identifier
						);
						self::assertIsString( $dashboard->messages[1]['title'] ?? null );
						self::assertStringContainsString( '#ran-booster-advanced-source-settings', (string) $dashboard->messages[1]['title'] );
						self::assertStringContainsString( $expected_snippet, (string) $dashboard->messages[1]['title'] . ' ' . (string) $dashboard->messages[1]['message'] );
						self::assertSame( $expected_detail_html, $dashboard->messages[1]['message'] );
						if ( in_array( $outcome_code, array( 'refresh_rejected', 'refresh_check_failed' ), true ) ) {
							self::assertStringContainsString( 'panel=activity&amp;activity_package=', $dashboard->messages[1]['message'] );
							self::assertStringContainsString( '>Activity</a>', $dashboard->messages[1]['message'] );
						}

						ob_start();
						$messages = array( $dashboard->messages[1] );
						require dirname( __DIR__, 2 ) . '/views/notices.php';
						$rendered_notice = (string) ob_get_clean();
						self::assertMatchesRegularExpression(
							'/<div[^>]*class="notice notice-' . preg_quote( $expected_notice_type, '/' ) . ' inline ran-wp-ui-notice ran-wp-ui-box-sizing is-' . preg_quote( $expected_notice_type, '/' ) . '"[^>]*>\s*<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title"><a href="[^"]*#ran-booster-advanced-source-settings">' . preg_quote( $release_notice_check[1], '/' ) . '<\/a><\/div>\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p>' . preg_quote( $expected_detail_html, '/' ) . '<\/p>\s*<\/div>/',
							$rendered_notice
						);
					} else {
						self::assertArrayNotHasKey( 'title', $dashboard->messages[1] );
						self::assertStringContainsString( '#ran-booster-advanced-source-settings', (string) $dashboard->messages[1]['message'] );
						self::assertStringContainsString( $expected_snippet, (string) $dashboard->messages[1]['message'] );
					}
					self::assertTrue( $data['package_source']['advanced_open'] );
				}

				// Reloading the exact same URL reuses the stored completion marker without re-running the refresh.
				$dashboard->messages = array();
				$_GET                = array( 'package' => $identifier ) + $check;
				'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();
				self::assertCount( 1, $calls, 'Reloading the same check token must not re-run the release refresh.' );

				// After the completion marker expires, the same valid URL and nonce still cannot re-run the refresh because the pending ticket was claimed.
				$GLOBALS['ran_booster_dashboard_test_transients'] = array();
				$dashboard->messages                              = array();
				$_GET = $saved + $check;
				'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();
				self::assertCount( 1, $calls, 'An expired completion marker must not allow the consumed token to re-run the release refresh.' );

				// A mutated token or a forged nonce without an issued pending ticket cannot trigger a refresh either.
				$forged_token        = '0000000000000000' === $check['ran_booster_release_save_check']
					? '1111111111111111'
					: '0000000000000000';
				$dashboard->messages = array();
				$_GET                = $saved + array(
					'ran_booster_release_save_check'  => $forged_token,
					'_ran_booster_release_save_nonce' => $check['_ran_booster_release_save_nonce'],
				);
				'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();
				$_GET = $saved + array(
					'ran_booster_release_save_check'  => $forged_token,
					'_ran_booster_release_save_nonce' => \RAN\wp_create_nonce(
						\RAN\Admin\PackageAdminController::release_check_action( $package, $type, $forged_token )
					),
				);
				'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();
				self::assertCount( 1, $calls, 'Mutated or unissued tokens must never run the release refresh.' );
			} finally {
				unset( $GLOBALS['ran_booster_dashboard_test_filters']['ran_booster_admin_package_save_release_check'] );
			}
		}
	}

	public function test_a_failed_release_save_ticket_write_reports_that_the_release_check_could_not_start(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$GLOBALS['ran_booster_test_capabilities']['update_plugins'] = true;
		$GLOBALS['ran_booster_test_capabilities']['update_themes']  = true;

		/** @var list<array{0: 'plugin'|'theme', 1: string}> $cases */
		$cases = array(
			array( 'plugin', 'example/example.php' ),
			array( 'theme', 'example-theme' ),
		);
		foreach ( $cases as [$type, $identifier] ) {
			$GLOBALS['ran_booster_dashboard_test_transients'] = array();
			$package = $this->managed_package(
				$identifier,
				'plugin' === $type ? 'Example' : 'Example Theme',
				'repo-42',
				source: \RAN\PackageSource::RELEASE_ASSET,
				credential_id: 'edited-cred'
			);
			$plugins = $this->createStub( PluginRepository::class );
			$themes  = $this->createStub( ThemeRepository::class );
			if ( 'plugin' === $type ) {
				$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
			} else {
				$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
			}

			$calls = new \ArrayObject();
			$GLOBALS['ran_booster_dashboard_test_filters']['ran_booster_admin_package_save_release_check'] = array(
				static function () use ( $calls ): array {
					$calls->append( true );
					return array( 'code' => 'release_current' );
				},
			);

			try {
				$GLOBALS['ran_booster_dashboard_test_transient_write_failure'] = true;
				$check = \RAN\Admin\PackageAdminController::release_check_args( $package, $type );
				$GLOBALS['ran_booster_dashboard_test_transient_write_failure'] = false;

				self::assertSame( 'failed', $check['ran_booster_release_save_check'] );
				$saved     = array(
					'package'                   => $identifier,
					'ran_booster_result'        => 'edit',
					'ran_booster_package'       => $identifier,
					'_ran_booster_notice_nonce' => \RAN\wp_create_nonce( 'ran-booster-package-success|' . $type . '|edit|' . $identifier ),
				);
				$dashboard = $this->dashboard(
					$this->throwing_secrets(),
					plugins: $plugins,
					themes: $themes
				);
				$_GET      = $saved + $check;
				$data      = 'plugin' === $type ? $dashboard->get_plugins()['data'] : $dashboard->get_themes()['data'];

				self::assertSame( 0, $calls->count(), 'A failed ticket write must not invoke the provider.' );
				self::assertCount( 2, $dashboard->messages );
				self::assertSame( 'error', $dashboard->messages[1]['type'] );
				self::assertSame( 'ran_booster_package_release_check', $dashboard->messages[1]['code'] );
				self::assertSame( 'package_release_check', $dashboard->messages[1]['feedback'] );
				self::assertArrayNotHasKey( 'title', $dashboard->messages[1] );
				self::assertStringContainsString( 'The release check could not start.', $dashboard->messages[1]['message'] );
				self::assertStringContainsString( '#ran-booster-advanced-source-settings', $dashboard->messages[1]['message'] );
				self::assertTrue( $data['package_source']['advanced_open'] );

				// Unsigned or forged failed sentinel values must be ignored.
				$dashboard->messages = array();
				$_GET                = $saved + array(
					'ran_booster_release_save_check'  => 'failed',
					'_ran_booster_release_save_nonce' => 'forged-nonce',
				);
				$unsigned            = 'plugin' === $type ? $dashboard->get_plugins()['data'] : $dashboard->get_themes()['data'];
				self::assertSame( 0, $calls->count() );
				self::assertCount( 1, $dashboard->messages );
				self::assertFalse( $unsigned['package_source']['advanced_open'] );

				// A valid ticket evicted before the first redirect GET still makes zero provider calls
				// and reports an unconfirmed warning notice opening Advanced settings.
				$evicted_check                                    = \RAN\Admin\PackageAdminController::release_check_args( $package, $type );
				$GLOBALS['ran_booster_dashboard_test_transients'] = array();
				$evicted_dashboard                                = $this->dashboard(
					$this->throwing_secrets(),
					plugins: $plugins,
					themes: $themes
				);
				$_GET    = $saved + $evicted_check;
				$evicted = 'plugin' === $type ? $evicted_dashboard->get_plugins()['data'] : $evicted_dashboard->get_themes()['data'];
				self::assertSame( 0, $calls->count(), 'An evicted ticket must not invoke the provider.' );
				self::assertCount( 2, $evicted_dashboard->messages );
				self::assertSame( 'warning', $evicted_dashboard->messages[1]['type'] );
				self::assertSame( 'ran_booster_package_release_check', $evicted_dashboard->messages[1]['code'] );
				self::assertSame( 'package_release_check', $evicted_dashboard->messages[1]['feedback'] );
				self::assertArrayNotHasKey( 'title', $evicted_dashboard->messages[1] );
				self::assertStringContainsString( 'Releases were not checked.', $evicted_dashboard->messages[1]['message'] );
				self::assertStringContainsString( '#ran-booster-advanced-source-settings', $evicted_dashboard->messages[1]['message'] );
				self::assertTrue( $evicted['package_source']['advanced_open'] );
			} finally {
				$GLOBALS['ran_booster_dashboard_test_transient_write_failure'] = false;
				unset( $GLOBALS['ran_booster_dashboard_test_filters']['ran_booster_admin_package_save_release_check'] );
			}
		}
	}

	public function test_local_guidance_requires_the_canonical_overview_projection(): void {
		$onboarding_predicate = new ReflectionMethod( Dashboard::class, 'is_local_development_onboarding' );
		$install_predicate    = new ReflectionMethod( Dashboard::class, 'is_local_development_install' );
		$dashboard            = $this->dashboard( $this->throwing_secrets() );
		$onboarding           = array(
			'tab'        => 'overview',
			'onboarding' => array( 'view' => 'onboarding' ),
		);
		$overview_dashboard   = array(
			'tab'        => 'overview',
			'onboarding' => array( 'view' => 'dashboard' ),
		);
		try {
			$GLOBALS['ran_booster_test_home_url'] = 'https://site.test';
			self::assertTrue( $onboarding_predicate->invoke( $dashboard, 'index', $onboarding ) );
			self::assertFalse( $onboarding_predicate->invoke( $dashboard, 'index', $overview_dashboard ) );
			self::assertFalse( $onboarding_predicate->invoke( $dashboard, 'index', array( 'tab' => 'documentation' ) ) );
			self::assertFalse( $onboarding_predicate->invoke( $dashboard, 'index', array( 'tab' => 'overview' ) ) );
			self::assertFalse( $onboarding_predicate->invoke( $dashboard, 'packages/index', $onboarding ) );
			self::assertTrue( $install_predicate->invoke( $dashboard, 'packages/create' ) );
			self::assertFalse( $install_predicate->invoke( $dashboard, 'packages/index' ) );
			self::assertFalse( $install_predicate->invoke( $dashboard, 'packages/edit' ) );
			$GLOBALS['ran_booster_test_environment_type'] = 'production';
			self::assertFalse( $onboarding_predicate->invoke( $dashboard, 'index', $onboarding ), 'An explicit environment type decides alone, as for the source gate.' );
			self::assertFalse( $install_predicate->invoke( $dashboard, 'packages/create' ), 'Install reminder follows PackageSourceGate::is_development_site().' );
		} finally {
			unset( $GLOBALS['ran_booster_test_home_url'], $GLOBALS['ran_booster_test_environment_type'] );
		}
	}

	public function test_old_acknowledgement_does_not_suppress_new_notice(): void {
		$predicate = new ReflectionMethod( Dashboard::class, 'should_show_local_development_notice' );
		$dashboard = $this->dashboard( $this->throwing_secrets() );
		foreach ( array( '1', 'local-development-v2' ) as $legacy ) {
			$GLOBALS['ran_booster_repository_admin_user_meta'][7][ DevelopmentSafetyNoticeController::USER_META_KEY ] = $legacy;
			self::assertTrue( $predicate->invoke( $dashboard, true, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
			self::assertTrue( $predicate->invoke( $dashboard, true, DevelopmentSafetyNoticeController::SURFACE_INSTALL ) );
			self::assertFalse( $predicate->invoke( $dashboard, false, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
			self::assertFalse( $predicate->invoke( $dashboard, false, DevelopmentSafetyNoticeController::SURFACE_INSTALL ) );
		}
	}

	public function test_overview_uses_only_the_same_notice_request_snapshot(): void {
		$_GET['tab'] = 'overview';
		$provider    = new \RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider( 'gh' );
		$providers   = new ProviderRegistry( array( $provider ) );
		$secrets     = $this->createMock( SecretsFile::class );
		$secrets->expects( self::once() )->method( 'credential_profiles' )->with( 'gh' )->willReturn( array() );
		$reminders = new \RAN\Admin\CredentialExpiryReminder( $providers, $secrets, new \RAN\Tests\Support\InMemoryCredentialExpiryObservationStore() );
		$notice    = new \RAN\Admin\CredentialExpiryNotice( $reminders );
		$dashboard = $this->dashboard( $this->throwing_secrets(), credential_expiry_notice: $notice );
		$unknown   = array(
			'status' => 'unknown',
			'total'  => null,
			'items'  => array(),
		);
		self::assertSame( $unknown, $this->dashboard( $this->throwing_secrets() )->get_index()['data']['onboarding']['credential_expiry'] );
		self::assertSame( $unknown, $dashboard->get_index()['data']['onboarding']['credential_expiry'] );
		self::assertFalse( $notice->should_render() );
		self::assertSame(
			array(
				'status' => 'captured',
				'total'  => 0,
				'items'  => array(),
			),
			$dashboard->get_index()['data']['onboarding']['credential_expiry']
		);
	}

	/** @return iterable<string,array{string,list<string>,string}> */
	public static function unavailable_github_suppliers(): iterable {
		yield 'failed claim' => array( ProviderRegistry::GITHUB_SUPERSEDE_FAILED, array( 'supplier-fixture-a' ), 'GitHub is unavailable because supplier-fixture-a could not load.' );
		yield 'conflicting claims' => array( ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT, array( 'supplier-fixture-a', 'supplier-fixture-b' ), 'GitHub is unavailable because more than one plugin provides it: supplier-fixture-a, supplier-fixture-b.' );
	}

	/** @param list<string> $claimants */
	#[DataProvider( 'unavailable_github_suppliers' )]
	public function test_an_unavailable_github_renders_its_supplier_warning_and_preserves_bitbucket( string $supplier, array $claimants, string $sentence ): void {
		$registry = GitHubSupplierState::apply( new ProviderRegistry( array( new \RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider( 'bb' ) ) ), $supplier, $claimants );
		$registry->seal();
		$notice      = new \RAN\Admin\GitHubSupplierNotice( $registry );
		$dashboard   = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ), providers: $registry, github_supplier: $notice );
		$_GET['tab'] = 'gh';
		$data        = $dashboard->get_index()['data'];
		self::assertSame( 'gh', $data['selected_provider'] );
		self::assertSame( 'provider.php', $data['tab_view'] );
		self::assertSame(
			array(
				'message'   => $sentence,
				'available' => false,
			),
			$data['github_supplier']
		);
		self::assertSame( array(), $data['credential_profiles'] );
		self::assertArrayNotHasKey( 'gh', $registry->all() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed Dashboard model to its production view.
		extract( $data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertMatchesRegularExpression( '/<div class="notice notice-warning inline ran-booster-provider__notice [^"]*"[^>]*><div [^>]*data-ran-booster-ui-notice-content>\s*<p>' . preg_quote( $sentence, '/' ) . '<\/p>/', $html );
		self::assertStringNotContainsString( 'ran-booster-provider__supplier', $html );
		$_GET['tab'] = 'bb';
		self::assertSame( 'bb', $dashboard->get_index()['data']['selected_provider'] );
		$presenter = new ProviderSettingsPresenter( $registry, $this->throwing_secrets(), new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_packages' ), github_supplier: $notice );
		self::assertSame(
			array(
				'admitted'    => false,
				'message'     => $sentence,
				'source_kind' => null,
				'source_name' => null,
			),
			$presenter->overview_provider_facts()['gh']
		);
		// GitHub is restored on its own page, where the warning explains why; any other provider from Extensions.
		self::assertSame(
			array(
				'page' => 'ran-booster',
				'tab'  => 'gh',
			),
			$presenter->provider_restore_args( 'gh' )
		);
		self::assertSame( array( 'page' => 'ran-booster-extensions' ), $presenter->provider_restore_args( 'bb' ) );
		$_GET        = array(
			'tab'   => 'troubleshooting',
			'panel' => 'diagnostics',
		);
		$diagnostics = $dashboard->get_index()['data'];
		self::assertSame( $sentence, $diagnostics['troubleshooting']['github_supplier'] );
		self::assertArrayNotHasKey( 'github_supplier', $diagnostics );
	}

	public function test_a_failed_bundled_github_module_keeps_its_page_and_says_so(): void {
		$registry = new ProviderRegistry( array( new \RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider( 'bb' ) ) );
		( new \ReflectionProperty( ProviderRegistry::class, 'bundled_github_factory' ) )->setValue( $registry, static fn (): null => null );
		$registry->seal();
		$sentence    = "GitHub is unavailable because Booster's GitHub module could not load.";
		$notice      = new \RAN\Admin\GitHubSupplierNotice( $registry );
		$dashboard   = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ), providers: $registry, github_supplier: $notice );
		$_GET['tab'] = 'gh';
		$data        = $dashboard->get_index()['data'];
		self::assertSame( 'gh', $data['selected_provider'] );
		self::assertSame( 'provider.php', $data['tab_view'] );
		self::assertSame(
			array(
				'message'   => $sentence,
				'available' => false,
			),
			$data['github_supplier']
		);
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed Dashboard model to its production view.
		extract( $data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		self::assertStringContainsString( '<p>' . esc_html( $sentence ) . '</p>', (string) ob_get_clean() );
		$presenter = new ProviderSettingsPresenter( $registry, $this->throwing_secrets(), new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_packages' ), github_supplier: $notice );
		self::assertSame(
			array(
				'page' => 'ran-booster',
				'tab'  => 'gh',
			),
			$presenter->provider_restore_args( 'gh' )
		);
		$_GET         = array(
			'tab'   => 'troubleshooting',
			'panel' => 'installation',
		);
		$installation = $dashboard->get_index()['data'];
		self::assertSame( 'Included module failed to load', array_column( $installation['troubleshooting']['components'], null, 'Provider' )['gh']['Supplier'] ?? null );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed Dashboard model to its production view.
		extract( $installation );
		$core_self_update = $installation['troubleshooting']['core_self_update'];
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting-installation.php';
		self::assertStringContainsString( esc_html( $sentence ), (string) ob_get_clean() );
	}

	public function test_an_add_on_supplier_is_named_once_on_the_github_page(): void {
		$registry = GitHubSupplierState::apply( $this->providers( true ), 'supplier-fixture-a', array( 'supplier-fixture-a' ) );
		$registry->seal();
		$notice      = new \RAN\Admin\GitHubSupplierNotice( $registry );
		$secrets     = new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() );
		$_GET['tab'] = 'gh';
		$data        = $this->dashboard( $secrets, providers: $registry, github_supplier: $notice )->get_index()['data'];
		self::assertSame(
			array(
				'message'   => 'GitHub is provided by supplier-fixture-a.',
				'available' => true,
			),
			$data['github_supplier']
		);
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed Dashboard model to its production view.
		extract( $data );
		ob_start();
		try {
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$html = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
		self::assertSame( 1, substr_count( $html, '<p class="ran-booster-provider__supplier">GitHub is provided by supplier-fixture-a.</p>' ) );
		self::assertStringNotContainsString( 'ran-booster-provider__notice', $html );
		$this->assert_provider_markup_is_balanced( $html );
		$presenter = new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_packages' ), github_supplier: $notice );
		self::assertSame(
			array(
				'admitted'    => true,
				'message'     => null,
				'source_kind' => 'replacement',
				'source_name' => 'supplier-fixture-a',
			),
			$presenter->overview_provider_facts()['gh']
		);
		self::assertSame( array( 'page' => 'ran-booster-extensions' ), $presenter->provider_restore_args( 'gh' ) );
		$_GET['tab'] = 'bb';
		self::assertNull( $this->dashboard( $secrets, providers: $registry, github_supplier: $notice )->get_index()['data']['github_supplier'] );

		$bundled = GitHubSupplierState::apply( $this->providers( true ), ProviderRegistry::GITHUB_BUNDLED );
		$bundled->seal();
		$_GET['tab'] = 'gh';
		self::assertNull( $this->dashboard( $secrets, providers: $bundled, github_supplier: new \RAN\Admin\GitHubSupplierNotice( $bundled ) )->get_index()['data']['github_supplier'] );
		self::assertSame( 'bundled', ( new ProviderSettingsPresenter( $bundled, $secrets, new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_packages' ) ) )->overview_provider_facts()['gh']['source_kind'] );
	}

	/** Every element the provider view opens is closed inside it, so the shell footer stays outside the page content. */
	private function assert_provider_markup_is_balanced( string $html ): void {
		$depth = 0;
		$count = preg_match_all( '#<(/?)(div|section|details)\b[^>]*>#i', $html, $tags, PREG_SET_ORDER );
		self::assertGreaterThan( 0, $count );
		foreach ( $tags as $tag ) {
			$depth += '' === $tag[1] ? 1 : -1;
			if ( $depth < 0 ) {
				self::fail( 'The provider view closes a container it did not open.' );
			}
		}
		self::assertSame( 0, $depth, 'The provider view leaves a container open.' );
	}

	public function test_provider_tab_builds_only_the_selected_provider_settings(): void {
		$_GET['tab'] = 'bb';

		$data = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ) )->get_index()['data'];

		self::assertSame( 'bb', $data['tab'] );
		self::assertSame( 'provider.php', $data['tab_view'] );
		self::assertSame( 'bb', $data['selected_provider'] );
		self::assertSame( 'Bitbucket', $data['provider']['label'] );
		self::assertSame(
			array( false, false, true, false, false, false ),
			array_column( $data['tabs'], 'active' )
		);
		self::assertArrayNotHasKey( 'onboarding', $data );
	}

	public function test_provider_route_selects_focused_views_tasks_and_bounded_list_state(): void {
		$_GET = array(
			'tab'             => 'bb',
			'view'            => 'signing-secrets',
			'panel'           => 'push-to-deploy',
			'repository_view' => 'releases',
			's'               => ' workspace ',
			'scope'           => 'owner',
			'status'          => 'ready',
			'orderby'         => 'usage',
			'order'           => 'desc',
		);

		$data = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ) )->get_index()['data'];

		self::assertSame( 'signing-secrets', $data['provider_view'] );
		self::assertSame( 'push-to-deploy', $data['provider_task'] );
		self::assertArrayNotHasKey( 'repository_view', $data );
		self::assertSame(
			array(
				'search'   => 'workspace',
				'kind'     => '',
				'scope'    => 'owner',
				'status'   => 'ready',
				'orderby'  => 'usage',
				'order'    => 'desc',
				'paged'    => 1,
				'per_page' => 20,
			),
			$data['provider_list_state']
		);

		$_GET['orderby'] = 'unknown';
		unset( $_GET['view'], $_GET['panel'], $_GET['repository_view'] );

		$fallback = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ) )->get_index()['data'];

		self::assertSame( 'overview', $fallback['provider_view'] );
		self::assertSame( 'repositories', $fallback['provider_task'] );
		self::assertArrayNotHasKey( 'repository_view', $fallback );
		self::assertSame( 'name', $fallback['provider_list_state']['orderby'] );
	}

	/** @return array<string, array{string, array<string, mixed>}> */
	public static function unknown_route_requests(): array {
		return array(
			'old logging slug'               => array( 'troubleshooting', array( 'panel' => 'debug-capture' ) ),
			'retired activity alias'         => array( 'troubleshooting', array( 'panel' => 'deployment-activity' ) ),
			'guessed troubleshooting panel'  => array( 'troubleshooting', array( 'panel' => 'invalid' ) ),
			'empty troubleshooting panel'    => array( 'troubleshooting', array( 'panel' => '' ) ),
			'array troubleshooting panel'    => array( 'troubleshooting', array( 'panel' => array( 'diagnostics' ) ) ),
			'removed status provider panel'  => array( 'bb', array( 'panel' => 'status' ) ),
			'removed webhook-receiver panel' => array( 'bb', array( 'panel' => 'webhook-receiver' ) ),
			'old webhook receiver slug'      => array( 'bb', array( 'panel' => 'setup' ) ),
			'invalid provider panel'         => array( 'bb', array( 'panel' => 'secrets' ) ),
			'old signing secrets slug'       => array( 'bb', array( 'view' => 'secrets' ) ),
			'unknown provider view'          => array( 'bb', array( 'view' => 'unknown' ) ),
			'markup in the slug'             => array( 'bb', array( 'panel' => '<script>alert(1)</script>' ) ),
		);
	}

	/**
	 * @param array<string, mixed> $query
	 */
	#[DataProvider( 'unknown_route_requests' )]
	public function test_unknown_panel_or_view_is_a_closed_not_found_result( string $tab, array $query ): void {
		$_GET = array_merge( array( 'tab' => $tab ), $query );

		$data = $this->dashboard( $this->throwing_secrets(), provider_credentials: true )->get_index()['data'];

		self::assertTrue( $data['route_not_found'] );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview', $data['route_not_found_url'] );
		foreach ( array( 'tab_view', 'troubleshooting_panel', 'troubleshooting', 'provider_view', 'provider_task', 'repository_view' ) as $key ) {
			self::assertArrayNotHasKey( $key, $data, $key );
		}

		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed Dashboard route model as caller variables required by the production index view.
		extract( $data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p>Page not found.</p></div>', $html );
		self::assertStringContainsString( 'class="notice notice-error inline ', $html );
		self::assertStringContainsString( '<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions><a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=overview">Back to Overview</a></div>', $html );
		self::assertStringNotContainsString( '<script', $html );
		self::assertStringNotContainsString( 'alert(1)', $html );
		self::assertStringNotContainsString( 'debug-capture', $html );
	}

	public function test_known_panels_and_views_are_not_reported_as_not_found(): void {
		foreach ( array(
			array( 'troubleshooting', array( 'panel' => 'logging' ) ),
			array( 'bb', array( 'view' => 'signing-secrets' ) ),
			array( 'bb', array( 'view' => 'credentials' ) ),
			array( 'bb', array( 'panel' => 'push-to-deploy' ) ),
			array(
				'bb',
				array(
					'panel'           => 'repositories',
					'repository_view' => 'releases',
				),
			),
		) as list( $tab, $query ) ) {
			$_GET = array_merge( array( 'tab' => $tab ), $query );
			$data = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ), provider_credentials: true )->get_index()['data'];
			self::assertArrayNotHasKey( 'route_not_found', $data, (string) wp_json_encode( $query ) );
		}
	}

	public function test_native_credential_failure_is_rendered_once_with_the_open_form(): void {
		$_GET                      = array(
			'tab'  => 'bb',
			'view' => 'credentials',
		);
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['ran_booster']      = array(
			'action'   => 'save-access-profile',
			'provider' => 'bb',
			'id'       => '',
			'label'    => 'Draft label',
			'kind'     => 'api-key',
			'secret'   => 'NEVER-REDISPLAY',
		);
		$dashboard                 = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ), provider_credentials: true );
		$dashboard->messages       = array(
			array(
				'type'    => 'error',
				'code'    => 'ran_booster_credentials_error',
				'message' => 'Enter a label & try again.',
			),
			array(
				'type'    => 'warning',
				'message' => 'Unrelated warning.',
			),
			array(
				'type'     => 'success',
				'feedback' => 'credential_test',
				'message'  => 'Unrelated success.',
			),
		);
		try {
			foreach ( array( 'native', 'missing', 'htmx', 'no-error' ) as $scenario ) {
				$_POST['ran_booster']['id'] = 'missing' === $scenario ? 'missing' : '';
				if ( 'htmx' === $scenario ) {
					$_SERVER['HTTP_HX_REQUEST'] = 'true';
				} else {
					unset( $_SERVER['HTTP_HX_REQUEST'] );
				}
				$messages = $dashboard->messages;
				if ( 'no-error' === $scenario ) {
					array_shift( $dashboard->messages );
				}
				$data = $dashboard->get_index()['data'];
				ob_start();
				try {
					( new ReflectionMethod( Dashboard::class, 'render' ) )->invoke( $dashboard, 'index', $data );
					$html = (string) ob_get_contents();
				} finally {
					ob_end_clean();
				}
				$dashboard->messages = $messages;
				$document            = new \DOMDocument();
				$previous            = libxml_use_internal_errors( true );
				$document->loadHTML( $html );
				libxml_clear_errors();
				libxml_use_internal_errors( $previous );
				$xpath = new \DOMXPath( $document );
				$error = '//*[@id="ran-booster-access-profile-error"]';
				self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//form/*[1][@id="ran-booster-access-profile-error"])' ), $scenario );
				self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//*[@id="ran-booster-access-modal-title"]/../following-sibling::form/*[1][@id="ran-booster-access-profile-error"])' ), $scenario );
				self::assertSame( 'native' === $scenario ? 1.0 : 0.0, $xpath->evaluate( 'count(' . $error . '[not(@hidden)])' ), $scenario );
				self::assertSame( 'native' === $scenario ? 'Enter a label & try again.' : '', trim( (string) $xpath->evaluate( 'string(' . $error . ')' ) ), $scenario );
				self::assertSame( 'native' === $scenario ? 1.0 : 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//form[@aria-describedby="ran-booster-access-profile-error"])' ), $scenario );
				self::assertSame( 'no-error' === $scenario ? 0.0 : 1.0, $xpath->evaluate( 'count(//p[text()="Enter a label & try again."])' ), $scenario );
				self::assertStringContainsString( 'Unrelated warning.', $html );
				self::assertStringContainsString( 'Unrelated success.', $html );
				self::assertSame( 1.0, $xpath->evaluate( 'count(//div[contains(concat(" ", normalize-space(@class), " "), " notice-success ")]/descendant::p[text()="Unrelated success."])' ), $scenario );
				self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-feedback-key="credential_test"])' ), $scenario );
				self::assertStringNotContainsString( 'NEVER-REDISPLAY', $html );
				if ( 'native' === $scenario ) {
					self::assertSame( 'Draft label', $xpath->evaluate( 'string(//input[@name="ran_booster[label]"]/@value)' ) );
					self::assertSame( '', $xpath->evaluate( 'string(//input[@name="ran_booster[secret]"]/@value)' ) );
				}
			}
		} finally {
			$_POST = array();
			unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_HX_REQUEST'] );
		}
	}

	public function test_provider_route_renders_the_prepared_accessible_filtered_and_paginated_outcome(): void {
		$_GET     = array(
			'tab'      => 'bb',
			'view'     => 'credentials',
			's'        => 'Credential',
			'kind'     => 'api-key',
			'orderby'  => 'name',
			'order'    => 'asc',
			'per_page' => '20',
		);
		$profiles = array();
		for ( $index = 1; $index <= 21; ++$index ) {
			$profiles[ 'profile-' . $index ] = array(
				'id'            => 'profile-' . $index,
				'label'         => sprintf( 'Credential %02d', $index ),
				'kind'          => 'api-key',
				'configuration' => array(),
				'source'        => 'file',
				'configured'    => true,
			);
		}
		$profiles['filtered-canary'] = array(
			'id'            => 'filtered-canary',
			'label'         => 'Filtered canary',
			'kind'          => 'other',
			'configuration' => array(),
			'source'        => 'file',
			'configured'    => true,
		);
		$secrets                     = new class( $profiles ) extends SecretsFile {
			/** @param array<string, array<string,mixed>> $profiles */
			public function __construct( private array $profiles ) {
				parent::__construct( '/unused/test-secrets.php', array(), ShippedSecretPolicyCatalog::create() );
			}
			/** @return array<string, array<string, mixed>> */
			public function credential_profiles( ProviderCode|string $provider ): array {
				return 'bb' === (string) $provider ? $this->profiles : array();
			}
			public function webhook_profiles( ProviderCode|string $provider ): array {
				unset( $provider );
				return array();
			}
		};
		$dashboard                   = $this->dashboard( $secrets, provider_credentials: true );
		$dashboard->set_credential_validation_feedback( 'bb', 'profile-01', null, 'The repository provider rejected this credential.' );
		$data = $dashboard->get_index()['data'];
		self::assertSame(
			array(
				'provider' => 'bb',
				'id'       => 'profile-01',
				'message'  => null,
				'error'    => 'The repository provider rejected this credential.',
			),
			$data['credential_validation_feedback']
		);

		// Dashboard supplies a fixed provider-route model; the passive view only renders and escapes it.
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed Dashboard route model as caller variables required by the production provider view.
		extract( $data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<h2 id="ran-booster-provider-heading"', $html );
		self::assertStringContainsString( '>Credentials</h2>', $html );
		self::assertStringContainsString( 'aria-labelledby="ran-booster-provider-heading"', $html );
		self::assertStringContainsString( '<th scope="col">', $html );
		self::assertStringContainsString( 'Page 1 of 2', $html );
		self::assertStringContainsString( '>Credential 01</strong>', $html );
		self::assertStringContainsString( '>Credential 20</strong>', $html );
		self::assertStringNotContainsString( '>Credential 21</strong>', $html );
		self::assertStringNotContainsString( 'Filtered canary', $html );
		self::assertStringContainsString( 'paged=2', $html );
		self::assertStringNotContainsString( 'profile-21', $html );
		self::assertStringContainsString( 'data-ran-booster-card="provider"', $html );

		// Provider list views use the outer section as a Card host.
		foreach ( array( array( 'gh', 'credentials', true ), array( 'bb', 'credentials', true ), array( 'gh', 'signing-secrets', true ), array( 'bb', 'signing-secrets', true ), array( 'gh', 'overview', false ), array( 'other', 'credentials', true ) ) as list( $code, $view, $expected ) ) {
			$provider['code'] = $code;
			$provider_view    = $view;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$rendered = (string) ob_get_clean();
			self::assertSame( $expected ? 1 : 0, preg_match( '/<section class="ran-booster-page-shell ran-booster-provider[^>]*data-ran-booster-card="provider"/', $rendered ) );
			if ( in_array( $view, array( 'credentials', 'signing-secrets' ), true ) ) {
				if ( 1 !== preg_match( '/<div class="ran-booster-collection">\s*<div class="ran-booster-collection__toolbar">\s*<form class="ran-booster-provider-list-controls" method="get"[\s\S]*?<\/form>\s*<\/div>\s*<div class="ran-booster-data-table-wrap">\s*<table [\s\S]*?<\/table>\s*<\/div>\s*<div class="ran-booster-provider-table-navigation">/', $rendered ) ) {
					self::fail( 'The ' . $view . ' filters, table and pagination must share one collection frame.' );
				}
			}
			if ( 'credentials' === $view ) {
				self::assertStringContainsString( '<form class="ran-booster-provider-list-controls" method="get"', $rendered );
				self::assertStringContainsString( '<th scope="col">', $rendered );
				self::assertStringContainsString( 'Page 1 of 2', $rendered );
			}
		}

		$_GET['replace_credential'] = 'profile-21';
		$replacement_data           = $this->dashboard( $secrets, provider_credentials: true )->get_index()['data'];
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed Dashboard route model to its production view.
		extract( $replacement_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$replacement_html = (string) ob_get_clean();

		self::assertStringContainsString( 'Page 2 of 2', $replacement_html );
		self::assertStringContainsString( '>Credential 21</strong>', $replacement_html );
		self::assertStringContainsString( 'data-id="profile-21"', $replacement_html );

		$_GET['replace_credential'] = 'unknown-profile';
		$unknown_data               = $this->dashboard( $secrets, provider_credentials: true )->get_index()['data'];
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed Dashboard route model to its production view.
		extract( $unknown_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$unknown_html = (string) ob_get_clean();

		self::assertStringContainsString( 'Page 1 of 2', $unknown_html );
		self::assertStringNotContainsString( 'data-id="unknown-profile"', $unknown_html );
	}

	public function test_provider_route_renders_anormalized_repository_selection(): void {
		$_GET    = array(
			'tab'        => 'bb',
			'panel'      => 'repositories',
			'repository' => 'repo-route',
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				'plugin/route.php'     => $this->managed_package(
					'plugin/route.php',
					'Route Plugin',
					'repo-route',
					\RAN\PackageSource::RELEASE_ASSET,
					'bb',
					repository: 'workspace/route'
				),
				'plugin/automatic.php' => $this->managed_package(
					'plugin/automatic.php',
					'Automatic Plugin',
					'repo-automatic',
					provider: 'bb',
					policy: \RAN\Deployment\DeploymentPolicy::AUTOMATIC,
					repository: 'workspace/automatic'
				),
			)
		);

		$data = $this->dashboard(
			new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ),
			plugins: $plugins,
			provider_credentials: true
		)->get_index()['data'];

		self::assertSame( 'repo-route', $data['requested_repository_id'] );
		self::assertSame( 'repo-route', $data['selected_repository_row']['repository_id'] );
		self::assertSame( 'attention', $data['webhook_summary']['tone'] );
		self::assertStringContainsString( 'Automatic branch deployments require a webhook secret', $data['webhook_summary']['description'] );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed route model is rendered through the production view.
		extract( $data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'Integration status', $html );
		self::assertStringNotContainsString( 'data-ran-booster-repository-view=', $html );
		self::assertStringNotContainsString( 'Back to repositories', $html );
		self::assertStringContainsString( 'Packages (1)', $html );
		self::assertStringContainsString( 'Push-to-Deploy', $html );
		self::assertStringContainsString( 'ran-booster-repository-detail__layout', $html );
		self::assertStringContainsString( 'ran-booster-repository-detail__sidebar', $html );
		self::assertStringContainsString( 'Repository summary', $html );
		self::assertStringNotContainsString( 'Management history', $html );
		self::assertStringContainsString( 'workspace/route', $html );
		self::assertStringNotContainsString( 'data-ran-booster-provider-repository-filter', $html );
		self::assertStringNotContainsString( 'Repository access', $html );
		self::assertStringNotContainsString( 'Public repository lookup', $html );
		self::assertStringNotContainsString( 'data-ran-booster-provider-task="status"', $html );
		self::assertStringNotContainsString( 'ran-booster-provider__footer', $html );
	}

	/** @return iterable<string, array{string}> */
	public static function release_repository_route_ids(): iterable {
		yield 'trailing whitespace' => array( 'repo-id ' );
		yield 'query delimiters and surrounding whitespace' => array( ' repo&+=#%/ ' );
	}

	#[DataProvider( 'release_repository_route_ids' )]
	public function test_release_repository_manage_link_preserves_the_provider_id( string $repository_id ): void {
		$_GET    = array(
			'tab'   => 'bb',
			'panel' => 'repositories',
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				$this->managed_package( 'plugin/route.php', 'Route Plugin', $repository_id, \RAN\PackageSource::RELEASE_ASSET, 'bb', repository: 'workspace/route' ),
			)
		);
		$dashboard = $this->dashboard( $this->createStub( SecretsFile::class ), plugins: $plugins, provider_credentials: true );
		$list      = $dashboard->get_index()['data'];
		self::assertCount( 1, $list['repository_table_rows'] );
		$row = $list['repository_table_rows'][0];
		self::assertSame( 'release_asset', $row['source_key'] );
		self::assertNotSame( '', $row['detail_url'] );

		// Follow the generated link through the same query decoding as a GET request.
		$parts = wp_parse_url( $row['detail_url'] );
		self::assertIsArray( $parts );
		$query = array();
		wp_parse_str( $parts['query'] ?? '', $query );
		self::assertSame( $repository_id, $query['repository'] ?? null );

		$_GET   = $query;
		$detail = $dashboard->get_index()['data'];
		self::assertSame( $repository_id, $detail['requested_repository_id'] );
		self::assertSame( $repository_id, $detail['selected_repository_row']['repository_id'] ?? null );
		self::assertSame( 'workspace/route', $detail['selected_repository_row']['repository'] ?? null );

		foreach ( array( $detail['provider_return_url'] ) as $url ) {
			$parts = wp_parse_url( $url );
			self::assertIsArray( $parts );
			$query = array();
			wp_parse_str( $parts['query'] ?? '', $query );
			self::assertSame( $repository_id, $query['repository'] ?? null );
		}
	}

	/** @return iterable<string, array{string}> */
	public static function opaque_repository_link_ids(): iterable {
		yield 'padded id' => array( 'repo-id ' );
		yield 'query characters' => array( 'repo+id%20&view#part' );
	}

	#[DataProvider( 'opaque_repository_link_ids' )]
	public function test_package_push_link_selects_the_exact_repository_id( string $repository_id ): void {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				$this->managed_package( 'plugin/exact.php', 'Exact', $repository_id, provider: 'bb', repository: 'workspace/exact' ),
				$this->managed_package( 'plugin/other.php', 'Other', 'repo-id', provider: 'bb', repository: 'workspace/other' ),
			)
		);
		$url = \RAN\Admin\PackagePagePresenter::push_to_deploy_url( 'https://example.test/wp-admin/admin.php', 'bb', $repository_id );
		self::assertIsString( $url );
		$parts = wp_parse_url( $url );
		self::assertIsArray( $parts );
		self::assertSame( 'ran-booster-repository-webhook-heading', $parts['fragment'] ?? null );
		$query = array();
		wp_parse_str( $parts['query'] ?? '', $query );
		self::assertArrayNotHasKey( 'repository_view', $query );
		$_GET = $query;

		$data = $this->dashboard( $this->createStub( SecretsFile::class ), plugins: $plugins, provider_credentials: true )->get_index()['data'];
		self::assertSame( $repository_id, $data['selected_repository_row']['repository_id'] ?? null );
		self::assertSame( 'workspace/exact', $data['selected_repository_row']['repository'] ?? null );
		self::assertArrayNotHasKey( 'route_not_found', $data );
	}

	public function test_repository_detail_does_not_invoke_removed_release_sections_hook(): void {
		$_GET    = array(
			'tab'             => 'bb',
			'panel'           => 'repositories',
			'repository'      => 'repo-route',
			'repository_view' => 'releases',
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				'plugin/route.php' => $this->managed_package(
					'plugin/route.php',
					'Route Plugin',
					'repo-route',
					\RAN\PackageSource::RELEASE_ASSET,
					'bb',
					repository: 'workspace/route'
				),
			)
		);
		$data = $this->dashboard(
			new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ),
			plugins: $plugins,
			provider_credentials: true
		)->get_index()['data'];

		$release_hook_called = false;
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_repository_release_sections'][] = static function () use ( &$release_hook_called ): void {
			$release_hook_called = true;
		};
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed route model is rendered through the production view.
		extract( $data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertArrayNotHasKey( 'route_not_found', $data );
		self::assertArrayNotHasKey( 'repository_view', $data );
		self::assertFalse( $release_hook_called );
		self::assertStringContainsString( 'Packages (1)', $html );
		self::assertStringContainsString( 'Push-to-Deploy', $html );
	}

	public function test_provider_repository_projection_unifies_package_types_and_sources_by_stable_identity(): void {
		$_GET    = array(
			'tab'   => 'bb',
			'panel' => 'repositories',
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				$this->managed_package(
					'plugin/shared.php',
					'Shared Plugin',
					'repo-shared',
					provider: 'bb',
					repository: 'workspace/shared',
					subdirectory: 'packages/plugin'
				),
			)
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn(
			array(
				$this->managed_package(
					'shared-theme',
					'Shared Theme',
					'repo-shared',
					\RAN\PackageSource::RELEASE_ASSET,
					'bb',
					repository: 'workspace/shared'
				),
			)
		);

		$data = $this->dashboard(
			new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ),
			plugins: $plugins,
			themes: $themes,
			provider_credentials: true
		)->get_index()['data'];

		self::assertCount( 1, $data['provider_repositories']['repositories'] );
		$repository = $data['provider_repositories']['repositories'][0];
		self::assertSame( 'repo-shared', $repository['repository_id'] );
		self::assertSame( 'mixed', $repository['source'] );
		self::assertSame( array( 'plugin/shared.php' ), $repository['branch_package_references'] );
		self::assertSame( array( 'plugin', 'theme' ), array_column( $repository['package_summaries'], 'type' ) );
		self::assertSame( 'packages/plugin', $repository['package_summaries'][0]['subdirectory'] );
		self::assertCount( 1, $data['managed_webhook_repositories']['repositories'] );
		self::assertSame( 'branch', $data['managed_webhook_repositories']['repositories'][0]['source'] );
		self::assertSame( 'Conflicting sources', $data['repository_table_rows'][0]['source_label'] );
	}

	public function test_provider_repository_projection_uses_network_package_settings_urls_on_multisite(): void {
		$this->set_multisite( true );
		$_GET    = array(
			'tab'   => 'bb',
			'panel' => 'repositories',
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array( $this->managed_package( 'plugin/example.php', 'Example Plugin', 'repo-example', provider: 'bb' ) )
		);

		$data = $this->dashboard(
			new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ),
			plugins: $plugins,
			provider_credentials: true
		)->get_index()['data'];

		self::assertSame(
			'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php',
			$data['provider_repositories']['repositories'][0]['package_summaries'][0]['settings_url']
		);
	}

	public function test_provider_repository_projection_keeps_webhook_settings_url_when_release_precedes_branch(): void {
		$_GET             = array(
			'tab'   => 'bb',
			'panel' => 'repositories',
		);
		$release_packages = array();
		for ( $index = 1; $index <= 20; ++$index ) {
			$release_packages[] = $this->managed_package(
				'release-shared-' . $index . '.php',
				'Release Shared ' . $index,
				'repo-shared',
				\RAN\PackageSource::RELEASE_ASSET,
				'bb',
				repository: 'workspace/shared'
			);
		}
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( $release_packages );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn(
			array(
				$this->managed_package(
					'branch-shared',
					'Branch Shared',
					'repo-shared',
					policy: \RAN\Deployment\DeploymentPolicy::AUTOMATIC,
					provider: 'bb',
					repository: 'workspace/shared'
				),
			)
		);

		$data       = $this->dashboard(
			new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ),
			plugins: $plugins,
			themes: $themes,
			provider_credentials: true
		)->get_index()['data'];
		$repository = $data['provider_repositories']['repositories'][0];

		self::assertSame( 'mixed', $repository['source'] );
		self::assertSame( 'https://example.test/workspace/shared/settings/hooks', $repository['webhook_settings_url'] );
		self::assertTrue( $repository['has_automatic_branch_consumer'] );
		self::assertCount( 20, $repository['package_summaries'] );
		self::assertSame( 1, $repository['package_summaries_omitted'] );
		self::assertArrayNotHasKey( 'repository_integration_summary', $data );
	}

	public function test_provider_repository_projection_fails_closed_for_conflicting_stable_identity(): void {
		$_GET    = array(
			'tab'   => 'bb',
			'panel' => 'repositories',
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				$this->managed_package( 'plugin/one.php', 'One', 'repo-conflict', provider: 'bb', repository: 'workspace/one' ),
				$this->managed_package( 'plugin/two.php', 'Two', 'repo-conflict', provider: 'bb', repository: 'workspace/two' ),
				$this->managed_package( 'plugin/three.php', 'Three', 'repo-three', provider: 'bb', repository: 'workspace/shared-locator' ),
				$this->managed_package( 'plugin/four.php', 'Four', 'repo-four', provider: 'bb', repository: 'workspace/shared-locator' ),
			)
		);

		$data = $this->dashboard(
			new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ),
			plugins: $plugins,
			provider_credentials: true
		)->get_index()['data'];

		self::assertCount( 3, $data['repository_table_rows'] );
		$linked = array();
		$rows   = array_column( $data['repository_table_rows'], null, 'repository_id' );
		foreach ( $rows as $row ) {
			self::assertTrue( $row['historical'] );
			self::assertSame( array(), $row['actions'] );
			self::assertSame( '', $row['repository_url'] );
			self::assertSame( 'Repository identity conflict', $row['statuses'][0]['label'] );
			self::assertSame( 'These packages disagree about this repository\'s name or ID.', $row['consequence'] );
			$linked[ $row['repository_id'] ] = array_column( $row['identity_packages'], 'display_name' );
		}
		// One ID under two names lists both packages; two IDs under one name link each row to the other's package too.
		self::assertSame(
			array(
				'repo-conflict' => array( 'One', 'Two' ),
				'repo-four'     => array( 'Four', 'Three' ),
				'repo-three'    => array( 'Four', 'Three' ),
			),
			$linked
		);
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Ftwo.php', $rows['repo-conflict']['identity_packages'][1]['settings_url'] );

		ob_start();
		( new \RAN\Admin\Component\RepositoryTableRenderer() )->render( 'heading', array_values( $data['repository_table_rows'] ) );
		$html = (string) ob_get_clean();
		self::assertMatchesRegularExpression( '#<li><a href="[^"]+package=plugin%2Ftwo\.php">Two</a></li>#', $html );
		self::assertStringContainsString( 'id="' . \RAN\Admin\Component\RepositoryTableRenderer::anchor( 'repo-three' ) . '"', $html );
		self::assertStringNotContainsString( 'Manage repository', $html );
	}

	public function test_combined_check_now_runs_conditional_confirm_and_replays_from_transient(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$package = $this->managed_package( 'example/example.php', 'Example', 'repo-42', repository: 'owner/example' );
		$check   = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$confirm = new \ReflectionProperty( Dashboard::class, 'repository_branch_check_confirm' );
		$nonce   = \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) );

		// Healthy package with no conflict runs only the branch check and makes zero identity lookup requests.
		$healthy_provider = new DashboardRepositoryConfirmProvider( 'owner/example', 'repo-42' );
		$healthy_dash     = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $healthy_provider ) ) );
		$_GET             = array(
			'ran_booster_repository_branch_check'  => '0000000000000001',
			'_ran_booster_repository_branch_nonce' => $nonce,
		);
		self::assertSame( 'verified', $check->invoke( $healthy_dash, $package, 'plugin', false ) );
		self::assertNull( $confirm->getValue( $healthy_dash ) );
		self::assertSame( 1, $healthy_provider->prepare_calls );
		self::assertSame( 0, $healthy_provider->resolve_calls );

		// When identity conflict exists or branch check reports repository_changed, Check now runs confirm and replays from cache.
		$token_index = 2;
		foreach ( array(
			'current'           => array( new DashboardRepositoryConfirmProvider( 'Owner/Example', 'repo-42' ), true, 'verified', array( 'outcome' => 'current' ) ),
			'renamed same ID'   => array(
				new DashboardRepositoryConfirmProvider( 'owner/renamed', 'repo-42' ),
				true,
				'verified',
				array(
					'outcome'    => 'renamed',
					'repository' => 'owner/renamed',
				),
			),
			'recreated repo'    => array(
				new DashboardRepositoryConfirmProvider( 'owner/example', 'repo-99', 'repository_identity_changed' ),
				false,
				'repository_changed',
				array(
					'outcome'       => 'different',
					'repository'    => 'owner/example',
					'repository_id' => 'repo-99',
				),
			),
			'padded ID differs' => array(
				new DashboardRepositoryConfirmProvider( 'owner/example', 'repo-42 ', 'repository_identity_changed' ),
				false,
				'repository_changed',
				array(
					'outcome'       => 'different',
					'repository'    => 'owner/example',
					'repository_id' => 'repo-42 ',
				),
			),
			'lookup failure'    => array(
				new DashboardRepositoryConfirmProvider( null, null, 'repository_identity_changed' ),
				false,
				'repository_changed',
				array( 'outcome' => 'unavailable' ),
			),
		) as $case => list( $provider, $has_conflict, $expected_branch, $expected_confirm ) ) {
			$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
			$_GET      = array(
				'ran_booster_repository_branch_check'  => sprintf( '%016x', $token_index++ ),
				'_ran_booster_repository_branch_nonce' => $nonce,
			);

			self::assertSame( $expected_branch, $check->invoke( $dashboard, $package, 'plugin', $has_conflict ), $case );
			self::assertSame( $expected_confirm, $confirm->getValue( $dashboard ), $case );
			self::assertSame( 1, $provider->resolve_calls, $case );
			self::assertSame( 'owner/example', $provider->request?->locator, $case );

			// Reloading the exact same token replays both branch outcome and confirm result without repeating remote calls.
			self::assertSame( $expected_branch, $check->invoke( $dashboard, $package, 'plugin', $has_conflict ), $case . ' replay' );
			self::assertSame( $expected_confirm, $confirm->getValue( $dashboard ), $case . ' replay confirm' );
			self::assertSame( 1, $provider->prepare_calls, $case . ' replay prepare' );
			self::assertSame( 1, $provider->resolve_calls, $case . ' replay resolve' );
		}

		// Auth, rate-limit, unreachable, and 404 failures skip identity lookup even when a conflict exists.
		foreach ( array(
			'auth rejected' => 'credential_rejected',
			'rate limited'  => 'rate_limited',
			'unreachable'   => 'http_5xx',
			'not found 404' => 'repository_not_found_or_no_access',
		) as $case => $failure_code ) {
			$provider  = new DashboardRepositoryConfirmProvider( 'owner/example', 'repo-99', $failure_code );
			$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
			$_GET      = array(
				'ran_booster_repository_branch_check'  => sprintf( '%016x', $token_index++ ),
				'_ran_booster_repository_branch_nonce' => $nonce,
			);

			$check->invoke( $dashboard, $package, 'plugin', true );
			self::assertNull( $confirm->getValue( $dashboard ), $case );
			self::assertSame( 0, $provider->resolve_calls, $case );
		}
	}

	public function test_check_now_gates_args_on_manage_options_and_releases_identity_check_uses_signed_get_landing_and_replay_cache(): void {
		$provider  = new DashboardRepositoryConfirmProvider( 'owner/example', 'repo-99' );
		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry( array( $provider ) ) );
		$branch    = $this->managed_package( 'example/example.php', 'Example', 'repo-42', repository: 'owner/example' );
		$release   = $this->managed_package( 'example/example.php', 'Example', 'repo-42', \RAN\PackageSource::RELEASE_ASSET, repository: 'owner/example' );
		$identity  = new ReflectionMethod( Dashboard::class, 'requested_package_release_identity_check' );

		// Without manage_options the package page offers no Check now args and no removed confirm args.
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $branch );
		$_GET   = array( 'package' => 'example/example.php' );
		$result = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, providers: new ProviderRegistry( array( $provider ) ) )->get_plugins();
		self::assertSame( 'packages/edit', $result['view'] );
		self::assertArrayNotHasKey( 'repository_confirm_args', $result['data'] );
		self::assertNull( $result['data']['repository_branch_check_args'] );

		// Releases GET landing requires manage_options, RELEASE_ASSET source, valid signed nonce, and skips healthy packages.
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$identity_action = \RAN\Admin\ReleaseManagement\ReleaseManagementControls::release_identity_check_nonce_action( 'plugin', 'example/example.php', 1, 'aaaaaaaaaaaaaaaa' );
		$_GET            = array(
			'ran_booster_release_identity_check'  => 'aaaaaaaaaaaaaaaa',
			'_ran_booster_release_identity_nonce' => \RAN\wp_create_nonce( $identity_action ),
		);
		self::assertNull( $identity->invoke( $dashboard, $release, 'plugin', false ), 'Healthy Releases package makes zero identity lookup requests.' );
		self::assertNull( $identity->invoke( $dashboard, $branch, 'plugin', true ), 'Branch package ignores release identity check args.' );
		self::assertSame( 0, $provider->resolve_calls );

		// Releases with repository_identity_conflict runs lookup once and replays from the 1-hour cache.
		$expected_different = array(
			'outcome'       => 'different',
			'repository'    => 'owner/example',
			'repository_id' => 'repo-99',
		);
		self::assertSame( $expected_different, $identity->invoke( $dashboard, $release, 'plugin', true ) );
		self::assertThat( $identity->invoke( $dashboard, $release, 'plugin', true ), self::identicalTo( $expected_different ), 'Reload replays from cache.' );
		self::assertSame( 1, $provider->resolve_calls );

		// Without manage_options, Releases GET landing never runs lookup.
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		self::assertNull( $identity->invoke( $dashboard, $release, 'plugin', true ) );
		self::assertSame( 1, $provider->resolve_calls );
	}

	public function test_superseded_branch_check_replay_discards_cached_different_confirm_and_does_not_disable_actions(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$GLOBALS['ran_booster_test_capabilities']['update_plugins'] = true;
		$package = $this->managed_package( 'example/example.php', 'Example', 'repo-42', repository: 'owner/example' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( $package ) );
		$evidence = new DashboardBranchCheckEvidenceStore();
		$provider = new DashboardRepositoryConfirmProvider( 'owner/example', 'repo-99', 'repository_identity_changed' );
		$nonce    = \RAN\wp_create_nonce( \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, 'plugin' ) );

		// First request runs Check now -> repository_changed + confirm=different cached in the 1-hour replay transient.
		$release_controls = \RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture::controls(
			new \RAN\Tests\Admin\ReleaseManagement\Support\ReleaseTrackingFacadeDouble(
				\RAN\Tests\Admin\ReleaseManagement\Support\ReleaseManagementFixture::status( 'branch', revision: $package->get_source_revision() )
			)
		);
		$dashboard        = $this->dashboard(
			new SecretsFile( null, array(), ShippedSecretPolicyCatalog::create() ),
			plugins: $plugins,
			providers: new ProviderRegistry( array( $provider ) ),
			branch_check_evidence: $evidence,
			release_management: $release_controls
		);
		$_GET             = array(
			'page'                                 => 'ran-booster-plugins',
			'package'                              => 'example/example.php',
			'ran_booster_repository_branch_check'  => '000000000000abcd',
			'_ran_booster_repository_branch_nonce' => $nonce,
		);
		$initial          = $dashboard->get_plugins();
		self::assertSame( 'packages/edit', $initial['view'] );
		self::assertSame( 'different', $initial['data']['repository_confirm_result']['outcome'] ?? null );
		self::assertSame( 1, $provider->resolve_calls );

		// Newer stored verified evidence supersedes the earlier replayed check.
		$evidence->begin_check( 'plugin', $package, null );
		$evidence->record( 'plugin', $package, null, 'verified' );

		$replayed = $dashboard->get_plugins();
		self::assertSame( 'packages/edit', $replayed['view'] );
		self::assertTrue( $replayed['data']['package_branch_check_evidence_projection']['replay_superseded'] ?? false );
		self::assertNull( $replayed['data']['repository_confirm_result'], 'Superseded replay must discard the cached different confirmation.' );
		self::assertSame( 1, $provider->resolve_calls, 'Superseded replay must not trigger another remote lookup.' );

		// Render the edit view and Releases tab and verify neither the obsolete warning nor disabled Reinstall / Use releases appears.
		ob_start();
		( static function ( array $ran_booster_view_data ): void {
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Mirrors Dashboard::render() template extraction in test.
			extract( $ran_booster_view_data, EXTR_SKIP );
			require dirname( __DIR__, 2 ) . '/views/packages/edit.php';
		} )( $replayed['data'] );
		$html = (string) ob_get_clean();

		ob_start();
		$release_controls->render_advanced_source_section(
			'edit',
			'plugin',
			'release_asset',
			new \RAN\Tests\Admin\ReleaseManagement\Support\PackageProjection( 'branch', 'plugin', $package->get_source_revision() ),
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php'
		);
		$releases_tab_html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'id="ran-booster-repository-confirm-result"', $html );
		self::assertStringNotContainsString( 'data-ran-booster-repository-changed="1"', $html );
		self::assertStringContainsString( 'data-update-can-run="1"', $html );
		self::assertStringNotContainsString( 'data-ran-booster-repository-changed="1"', $releases_tab_html );
		self::assertStringContainsString( 'data-ran-booster-use-releases-ready="true"', $releases_tab_html );
	}

	public function test_branch_readiness_names_the_packages_that_disagree_about_the_repository(): void {
		$packages = array(
			$this->managed_package( 'plugin/old.php', 'Old Install', 'repo-old', repository: 'owner/repo' ),
			$this->managed_package( 'plugin/new.php', 'New Install', 'repo-new', repository: '/Owner/Repo/' ),
			$this->managed_package( 'plugin/elsewhere.php', 'Elsewhere', 'repo-old', \RAN\PackageSource::RELEASE_ASSET, repository: 'owner/moved' ),
			$this->managed_package( 'plugin/fine.php', 'Fine', 'repo-fine', repository: 'owner/fine' ),
		);
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( $packages );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$presenter = new ProviderSettingsPresenter( $this->providers(), $this->throwing_secrets(), new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ), new InMemoryPublicRepositoryLookupProfileStore(), new \RAN\Tests\Support\InMemoryCredentialExpiryObservationStore(), null, $plugins, $themes );
		$others    = new ReflectionMethod( ProviderSettingsPresenter::class, 'identity_conflict_packages' );

		self::assertSame(
			array(
				array(
					'display_name' => 'New Install',
					'settings_url' => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fnew.php',
				),
				array(
					'display_name' => 'Elsewhere',
					'settings_url' => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Felsewhere.php',
				),
			),
			$others->invoke( $presenter, 'gh', $packages[0] )
		);
		self::assertSame( array( 'Old Install' ), array_column( $others->invoke( $presenter, 'gh', $packages[1] ), 'display_name' ) );
		self::assertSame( array(), $others->invoke( $presenter, 'gh', $packages[3] ) );
	}

	public function test_repository_list_and_readiness_treat_case_spellings_of_one_id_as_one_ready_repository(): void {
		$projection = $this->repository_list_and_readiness(
			array(
				$this->managed_package( 'plugin/upper.php', 'Uppercase Locator', 'repo-shared', provider: 'bb', repository: 'Owner/Repo' ),
				$this->managed_package( 'plugin/lower.php', 'Lowercase Locator', 'repo-shared', provider: 'bb', repository: 'owner/repo' ),
			)
		);

		self::assertCount( 1, $projection['rows'] );
		self::assertFalse( $projection['rows'][0]['historical'] );
		self::assertNotSame( '', $projection['rows'][0]['detail_url'] );
		self::assertNotContains( 'Repository identity conflict', array_column( $projection['rows'][0]['statuses'], 'label' ) );
		self::assertCount( 1, $projection['readiness'] );
		self::assertSame( 'repo-shared', $projection['readiness'][0]['repository_id'] );
		self::assertSame( array(), $projection['readiness'][0]['reason_codes'] );
	}

	/** @return iterable<string,array{list<array{string,string,\RAN\PackageSource}>}> */
	public static function conflicting_repository_spellings(): iterable {
		yield 'slashed and plain branch locators with different ids' => array(
			array(
				array( '/Owner/Repo/', 'repo-old', \RAN\PackageSource::BRANCH ),
				array( 'owner/repo', 'repo-new', \RAN\PackageSource::BRANCH ),
			),
		);
		yield 'ids that differ only as numbers' => array(
			array(
				array( ' /Owner/Repo/ ', '01', \RAN\PackageSource::BRANCH ),
				array( 'owner/repo', '1', \RAN\PackageSource::BRANCH ),
			),
		);
		yield 'ids with different whitespace' => array(
			array(
				array( '/Owner/Repo/', 'repo-id ', \RAN\PackageSource::BRANCH ),
				array( 'owner/repo', 'repo-id', \RAN\PackageSource::BRANCH ),
			),
		);
		yield 'a published-release package with another id' => array(
			array(
				array( '/Owner/Repo/', 'repo-branch', \RAN\PackageSource::BRANCH ),
				array( 'owner/repo', 'repo-release', \RAN\PackageSource::RELEASE_ASSET ),
			),
		);
	}

	/** @param list<array{string,string,\RAN\PackageSource}> $spellings */
	#[DataProvider( 'conflicting_repository_spellings' )]
	public function test_repository_list_and_readiness_agree_on_each_conflict( array $spellings ): void {
		$packages = array();
		foreach ( $spellings as $index => list( $locator, $id, $source ) ) {
			$packages[] = $this->managed_package( 'plugin/conflict-' . $index . '.php', 'Conflict ' . $index, $id, $source, 'bb', repository: $locator );
		}
		$projection = $this->repository_list_and_readiness( $packages );

		self::assertCount( 2, $projection['rows'] );
		$expected_ids = array_column( $spellings, 1 );
		$row_ids      = array_column( $projection['rows'], 'repository_id' );
		sort( $expected_ids, SORT_STRING );
		sort( $row_ids, SORT_STRING );
		self::assertSame( $expected_ids, $row_ids );
		foreach ( $projection['rows'] as $row ) {
			self::assertTrue( $row['historical'] );
			self::assertSame( '', $row['detail_url'] );
			self::assertSame( array(), $row['actions'] );
			if ( 'branch' === $row['source_key'] ) {
				self::assertContains( 'Repository identity conflict', array_column( $row['statuses'], 'label' ) );
			}
		}
		self::assertCount( 1, $projection['readiness'] );
		self::assertNull( $projection['readiness'][0]['repository_id'] );
		self::assertSame( array( 'repository_identity_conflict' ), $projection['readiness'][0]['reason_codes'] );
	}

	public function test_signing_secret_usage_requires_a_locator_and_an_exact_authority_id(): void {
		$secrets  = $this->createStub( SecretsFile::class );
		$profiles = array();
		foreach ( array( '01', '1', '301', '301 ' ) as $index => $authority ) {
			$profile_id              = 'wh_' . str_repeat( (string) $index, 24 );
			$profiles[ $profile_id ] = array(
				'id'           => $profile_id,
				'label'        => 'Secret ' . $index,
				'scope'        => 'repository',
				'target'       => 'owner/saved',
				'authority_id' => $authority,
				'source'       => 'file',
				'configured'   => true,
			);
		}
		$secrets->method( 'webhook_profiles' )->willReturn( $profiles );
		$slash = $this->repository_list_and_readiness(
			array( $this->managed_package( 'plugin/slash.php', 'Slash', '301', provider: 'bb', repository: '///' ) ),
			$secrets
		);
		self::assertSame( array( 0, 0, 0, 0 ), array_column( $slash['webhook_rows'], 'usage_total' ) );
		self::assertSame( array( array(), array(), array(), array() ), array_column( $slash['webhook_rows'], 'push_repositories' ) );
		self::assertSame( WebhookReadiness::SECRET_NONE, $slash['readiness'][0]['local_secret_coverage'] );

		$packages = array();
		foreach ( array_values( $profiles ) as $index => $profile ) {
			$packages[] = $this->managed_package( 'plugin/pkg-' . $index . '.php', 'Package ' . $index, $profile['authority_id'], provider: 'bb', repository: 'owner/repo-' . $index );
		}
		$projection = $this->repository_list_and_readiness( $packages, $secrets );
		self::assertCount( 4, $projection['webhook_rows'] );
		foreach ( $projection['webhook_rows'] as $index => $row ) {
			self::assertSame( 1, $row['usage_total'] );
			self::assertSame( array( 'owner/repo-' . $index ), array_column( $row['usage']['repositories'], 'target' ) );
		}
	}

	public function test_signing_secret_lists_the_same_push_to_deploy_link_in_either_package_order(): void {
		$profile_id = 'wh_' . str_repeat( 'a', 24 );
		$secrets    = $this->createStub( SecretsFile::class );
		$secrets->method( 'webhook_profiles' )->willReturn(
			array(
				$profile_id => array(
					'id'         => $profile_id,
					'label'      => 'Owner secret',
					'scope'      => 'owner',
					'target'     => 'Owner',
					'source'     => 'file',
					'immutable'  => false,
					'configured' => true,
				),
			)
		);
		$padded   = $this->managed_package( 'plugin/padded.php', 'Padded', '101', provider: 'bb', repository: ' /Owner/Repo/ ' );
		$plain    = $this->managed_package( 'plugin/plain.php', 'Plain', '101', provider: 'bb', repository: 'owner/repo' );
		$expected = array(
			array(
				'repository' => 'owner/repo',
				'url'        => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=bb&panel=repositories&repository=101#ran-booster-repository-webhook-heading',
			),
		);

		foreach ( array( array( $padded, $plain ), array( $plain, $padded ) ) as $packages ) {
			$projection = $this->repository_list_and_readiness( $packages, $secrets );
			self::assertCount( 1, $projection['webhook_rows'] );
			self::assertSame( $expected, $projection['webhook_rows'][0]['push_repositories'] );
		}
	}

	/**
	 * @param list<Package> $packages
	 * @return array{rows:list<array<string,mixed>>,readiness:list<array<string,mixed>>,webhook_rows:list<array<string,mixed>>}
	 */
	private function repository_list_and_readiness( array $packages, ?SecretsFile $secrets = null ): array {
		$_GET      = array(
			'tab'   => 'bb',
			'panel' => 'repositories',
		);
		$secrets ??= new class() extends SecretsFile {
			public function __construct() {
				parent::__construct( '/unused/test-secrets.php', array(), ShippedSecretPolicyCatalog::create() );
			}

			public function assert_managed_storage_ready(): void {
				throw new RuntimeException( 'Signing secrets are outside these repository-matching proofs.' );
			}
		};
		$plugins   = $this->createStub( PluginRepository::class );
		$themes    = $this->createStub( ThemeRepository::class );
		$evaluator = new WebhookReadiness( $plugins, $themes, $secrets, new ReadyDashboardDatabase(), static fn (): bool => true );
		$plugins->method( 'all_deployment_plugins' )->willReturn( $packages );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$data = $this->dashboard( $secrets, plugins: $plugins, themes: $themes, provider_credentials: true, webhook_assistance: $evaluator )->get_index()['data'];

		return array(
			'rows'         => array_values( $data['repository_table_rows'] ),
			'readiness'    => $evaluator->evaluate( 'bb' )['repositories'],
			'webhook_rows' => $data['webhook_list']['rows'],
		);
	}

	public function test_selected_add_on_uses_the_registered_tab_and_safe_context(): void {
		$registry = new AdminAddOnRegistry( 7 );
		$registry->register(
			new AdminAddOnTab(
				'ran-booster-fixture',
				'fixture',
				'Fixture',
				static function (): void {},
				7,
				7
			)
		);
		$registry->seal();
		$_GET['tab'] = 'fixture';

		$data = $this->dashboard( $this->throwing_secrets(), admin_add_ons: $registry )->get_index()['data'];

		self::assertSame( 'fixture', $data['tab'] );
		self::assertArrayNotHasKey( 'tab_view', $data );
		self::assertInstanceOf( AdminAddOnTab::class, $data['add_on_tab'] );
		self::assertSame( 'fixture', $data['add_on_context']->tab_key() );
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture',
			$data['add_on_context']->booster_url()
		);
		self::assertSame( array( false, false, false, false, false, false, true ), array_column( $data['tabs'], 'active' ) );
	}

	#[DataProvider( 'portability_source_provider' )]
	public function test_portability_builds_display_safe_rows_from_the_non_cleaning_inventory( \RAN\PackageSource $source ): void {
		$_GET['tab'] = 'portability';
		$plugin      = $this->managed_package( 'plugin/example.php', 'Example Plugin', 'plugin-repository-id' );
		$theme       = $this->managed_package( 'example-theme', 'Example Theme', 'theme-repository-id', $source );
		$plugins     = $this->createStub( PluginRepository::class );
		$themes      = $this->createStub( ThemeRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( 'plugin/example.php' => $plugin ) );
		$themes->method( 'all_deployment_themes' )->willReturn( array( 'example-theme' => $theme ) );

		$secrets = new class() extends SecretsFile {
			public function __construct() {
				parent::__construct( '/unused/test-secrets.php', array() );
			}
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of credential_profiles retains the production method contract; these inputs do not affect this controlled result.
			public function credential_profiles( ProviderCode|string $provider ): array {
				return array();
			}
		};
		$data    = $this->dashboard( $secrets, null, null, null, $plugins, $themes )->get_index()['data'];

		self::assertFalse( $data['portability_export_unavailable'] );
		self::assertSame(
			array(
				array(
					'name'       => 'Example Plugin',
					'identifier' => 'plugin/example.php',
					'type'       => 'plugin',
				),
				array(
					'name'       => 'Example Theme',
					'identifier' => 'example-theme',
					'type'       => 'theme',
				),
			),
			$data['portability_export_rows']
		);
		self::assertSame( array(), $data['portability_export_credential_groups'] );
		self::assertFalse( $data['portability_export_credentials_unavailable'] );
	}

	/** @return list<array{\RAN\PackageSource}> */
	public static function portability_source_provider(): array {
		return array(
			array( \RAN\PackageSource::BRANCH ),
			array( \RAN\PackageSource::RELEASE_ASSET ),
		);
	}

	public function test_portability_lists_mixed_sources_without_requiring_release_export_configuration(): void {
		$_GET['tab'] = 'portability';
		$plugins     = $this->createMock( PluginRepository::class );
		$themes      = $this->createMock( ThemeRepository::class );
		$plugins->expects( self::never() )->method( 'all_booster_plugins' );
		$themes->expects( self::never() )->method( 'all_booster_themes' );
		$plugins->expects( self::once() )->method( 'all_deployment_plugins' )->willReturn(
			array(
				$this->managed_package( 'branch/branch.php', 'Branch Plugin', 'branch-repository' ),
				$this->managed_package( 'release/release.php', 'Release Plugin', 'release-repository', \RAN\PackageSource::RELEASE_ASSET, credential_id: 'shared-profile' ),
			)
		);
		$themes->expects( self::once() )->method( 'all_deployment_themes' )->willReturn(
			array( $this->managed_package( 'release-theme', 'Release Theme', 'theme-repository', \RAN\PackageSource::RELEASE_ASSET, credential_id: 'shared-profile' ) )
		);
		$dashboard  = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes );
		$projection = new ReflectionMethod( Dashboard::class, 'portability_export_data' );
		$data       = $projection->invoke( $dashboard );

		self::assertSame(
			array(
				array(
					'name'       => 'Branch Plugin',
					'identifier' => 'branch/branch.php',
					'type'       => 'plugin',
				),
				array(
					'name'       => 'Release Plugin',
					'identifier' => 'release/release.php',
					'type'       => 'plugin',
				),
				array(
					'name'       => 'Release Theme',
					'identifier' => 'release-theme',
					'type'       => 'theme',
				),
			),
			$data['rows']
		);
		self::assertSame(
			array(
				'gh' => array(
					'shared-profile' => array(
						array(
							'index' => 1,
							'name'  => 'Release Plugin',
							'type'  => 'plugin',
						),
						array(
							'index' => 2,
							'name'  => 'Release Theme',
							'type'  => 'theme',
						),
					),
				),
			),
			$data['credentials']
		);
	}

	public function test_native_transporter_route_forces_the_canonical_tab_without_mutating_the_request(): void {

		$_GET = array( 'tab' => 'documentation' );

		$data = $this->dashboard( $this->throwing_secrets() )->get_transporter()['data'];

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Fixture verifies the route leaves the request intact.
		self::assertSame( array( 'tab' => 'documentation' ), $_GET );

		self::assertSame( 'portability', $data['tab'] );
		self::assertSame( 'portability.php', $data['tab_view'] );
		self::assertSame( array( false, false, false, true, false, false ), array_column( $data['tabs'], 'active' ) );
	}

	public function test_empty_word_press_action_argument_leaves_canonical_tab_routing_intact(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Fixture models WordPress's empty action argument.
		$_GET = array( 'tab' => 'documentation' );

		$data = $this->dashboard( $this->throwing_secrets() )->get_index( '' )['data'];

		self::assertSame( 'documentation', $data['tab'] );
		self::assertSame( 'documentation.php', $data['tab_view'] );
	}

	public function test_portability_groups_only_display_safe_credential_metadata_and_keeps_package_only_fallback(): void {
		$_GET['tab'] = 'portability';
		$plugin      = $this->managed_package( 'plugin/example.php', 'Example Plugin', 'plugin-repository-id', credential_id: 'shared-profile' );
		$theme       = $this->managed_package( 'example-theme', 'Example Theme', 'theme-repository-id', credential_id: 'shared-profile' );
		$plugins     = $this->createStub( PluginRepository::class );
		$themes      = $this->createStub( ThemeRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( 'plugin/example.php' => $plugin ) );
		$themes->method( 'all_deployment_themes' )->willReturn( array( 'example-theme' => $theme ) );
		$secrets = new class() extends SecretsFile {
			public function __construct() {
				parent::__construct( '/unused/test-secrets.php', array() );
			}
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of credential_profiles retains the production method contract; these inputs do not affect this controlled result.
			public function credential_profiles( ProviderCode|string $provider ): array {
				return array(
					'shared-profile'              => array(
						'id'            => 'shared-profile',
						'provider'      => 'gh',
						'label'         => 'Shared credential',
						'kind'          => 'classic',
						'configuration' => array( 'secret_context' => 'configuration-canary' ),
						'source'        => 'file',
						'immutable'     => false,
						'destroy_on'    => null,
						'configured'    => true,
						'self_destruct' => false,
					),
					'unassociated-profile'        => array(
						'id'            => 'unassociated-profile',
						'provider'      => 'gh',
						'label'         => 'Unused credential',
						'kind'          => 'classic',
						'configuration' => array( 'secret_context' => 'unused-configuration-canary' ),
						'source'        => 'file',
						'immutable'     => false,
						'destroy_on'    => null,
						'configured'    => true,
						'self_destruct' => false,
					),
					'expiring-profile'            => array(
						'id'            => 'expiring-profile',
						'provider'      => 'gh',
						'label'         => 'Expiring credential',
						'kind'          => 'classic',
						'configuration' => array(),
						'source'        => 'file',
						'immutable'     => false,
						'destroy_on'    => '2099-12-31',
						'configured'    => true,
						'self_destruct' => true,
					),
					SecretsFile::CONSTANT_PROFILE => array(
						'id'            => SecretsFile::CONSTANT_PROFILE,
						'provider'      => 'gh',
						'label'         => 'Configured credential',
						'kind'          => 'classic',
						'configuration' => array(),
						'source'        => 'constant',
						'immutable'     => true,
						'destroy_on'    => null,
						'configured'    => true,
						'self_destruct' => false,
					),
				);
			}
		};

		$data = $this->dashboard( $secrets, null, null, null, $plugins, $themes )->get_index()['data'];

		self::assertFalse( $data['portability_export_credentials_unavailable'] );
		self::assertSame( array( 'code', 'label', 'credentials' ), array_keys( $data['portability_export_credential_groups'][0] ) );
		self::assertCount( 4, $data['portability_export_credential_groups'][0]['credentials'] );
		$credential = $data['portability_export_credential_groups'][0]['credentials'][0];
		self::assertSame( array( 'id', 'label', 'kind_label', 'available', 'reason', 'destroy_on', 'packages', 'public_lookup' ), array_keys( $credential ) );
		self::assertFalse( $credential['public_lookup'] );
		self::assertSame( array( 'Example Plugin', 'Example Theme' ), array_column( $credential['packages'], 'name' ) );
		self::assertArrayNotHasKey( 'configuration', $credential );
		$unassociated = $data['portability_export_credential_groups'][0]['credentials'][1];
		self::assertFalse( $unassociated['available'] );
		self::assertSame( 'unassociated', $unassociated['reason'] );
		self::assertSame( array(), $unassociated['packages'] );
		self::assertArrayNotHasKey( 'configuration', $unassociated );
		self::assertStringNotContainsString( 'unused-configuration-canary', (string) wp_json_encode( $data['portability_export_credential_groups'] ) );

		// Only a file-backed, lasting lookup profile becomes a candidate without a package.
		foreach ( array(
			'unassociated-profile'        => array( 1, true, '' ),
			'shared-profile'              => array( 0, true, '' ),
			'expiring-profile'            => array( 2, false, 'self_destruct' ),
			SecretsFile::CONSTANT_PROFILE => array( 3, false, 'configuration' ),
		) as $lookup_id => list( $index, $available, $reason ) ) {
			$lookups           = new InMemoryPublicRepositoryLookupProfileStore();
			$lookups->profiles = array( 'gh' => $lookup_id );
			$row               = $this->dashboard( $secrets, null, null, null, $plugins, $themes, public_lookup_profiles: $lookups )->get_index()['data']['portability_export_credential_groups'][0]['credentials'][ $index ];
			self::assertSame( array( $lookup_id, $available, $reason, true ), array( $row['id'], $row['available'], $row['reason'], $row['public_lookup'] ) );
		}

		$unavailable = $this->dashboard( $this->throwing_secrets(), null, null, null, $plugins, $themes )->get_index()['data'];
		self::assertFalse( $unavailable['portability_export_unavailable'] );
		self::assertCount( 2, $unavailable['portability_export_rows'] );
		self::assertTrue( $unavailable['portability_export_credentials_unavailable'] );
	}

	/** @return list<array{string, string}> */
	public static function static_tab_provider(): array {
		return array(
			array( 'overview', 'onboarding.php' ),
			array( 'documentation', 'documentation.php' ),
			array( 'troubleshooting', 'troubleshooting.php' ),
		);
	}

	#[DataProvider( 'static_tab_provider' )]
	public function test_static_tabs_do_not_read_credential_or_webhook_profiles( string $key, string $view ): void {
		$_GET['tab'] = $key;

		$data = $this->dashboard( $this->throwing_secrets() )->get_index()['data'];

		self::assertSame( $key, $data['tab'] );
		self::assertSame( $view, $data['tab_view'] );
		self::assertArrayNotHasKey( 'provider', $data );
		self::assertSame( 1, count( array_filter( $data['tabs'], static fn ( array $tab ): bool => $tab['active'] ) ) );
		self::assertSame( 'documentation' === $key, array_key_exists( 'provider_documentation', $data ) );
		self::assertSame( 'overview' === $key, array_key_exists( 'onboarding', $data ) );

		if ( 'documentation' === $key ) {
			self::assertSame( array( 'gh', 'bb' ), array_column( $data['provider_documentation'], 'code' ) );
		} elseif ( 'overview' === $key ) {
			self::assertSame( array( 'GitHub', 'Bitbucket' ), array_column( $data['onboarding']['provider_links'], 'label' ) );
		}
	}

	public function test_overview_storage_summary_projects_pathless_status_and_settings_url(): void {
		$_GET['tab'] = 'overview';
		foreach ( array(
			'setup_available' => array( \RAN\Secrets\SecretsStorageProvisioningResult::setup_available( '/canary-private/secrets.json' ), 'setup_available' ),
			'storage_healthy' => array( \RAN\Secrets\SecretsStorageProvisioningResult::storage_healthy( '/canary-private/secrets.json', 'manual' ), 'storage_healthy' ),
			'pending'         => array( \RAN\Secrets\SecretsStorageProvisioningResult::pending_verification( '/canary-private/secrets.json' ), 'pending_verification' ),
		) as $label => list( $result, $expected_status ) ) {
			$provisioner = $this->createStub( \RAN\Secrets\SecretsStorageProvisioner::class );
			$provisioner->method( 'status' )->willReturn( $result );
			$summary = $this->dashboard( $this->throwing_secrets(), secrets_storage: $provisioner )->get_index()['data']['onboarding']['storage_summary'];
			self::assertIsArray( $summary, $label );
			self::assertSame( $expected_status, $summary['status'], $label );
			self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage', $summary['url'], $label );
			self::assertArrayHasKey( 'file_mods_disabled', $summary, $label );
			self::assertArrayNotHasKey( 'can_provision', $summary, $label );
			self::assertArrayNotHasKey( 'action_url', $summary, $label );
			$encoded = (string) wp_json_encode( $summary );
			self::assertStringNotContainsString( 'canary-private', $encoded, $label );
			self::assertStringNotContainsString( 'secrets.json', $encoded, $label );
			if ( 'setup_available' === $expected_status ) {
				self::assertSame(
					'Credentials and secure storage are only needed for private repositories or Push-to-Deploy.',
					$summary['message'],
					$label
				);
			}
		}
	}

	public function test_navigation_uses_the_correct_single_and_network_admin_bases(): void {
		$_GET['tab'] = 'documentation';
		$single_site = $this->dashboard( $this->throwing_secrets() )->get_index()['data'];

		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview',
			$single_site['tabs'][0]['url']
		);

		$this->set_multisite( true );
		$network_site = $this->dashboard( $this->throwing_secrets() )->get_index()['data'];

		self::assertSame(
			'https://example.test/wp-admin/network/admin.php?page=ran-booster&tab=overview',
			$network_site['tabs'][0]['url']
		);

		$_GET['tab']      = 'overview';
		$network_overview = $this->dashboard( $this->throwing_secrets() )->get_index()['data'];
		self::assertSame(
			'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins-create',
			$network_overview['onboarding']['install_plugin_url']
		);
	}

	public function test_no_tab_selects_the_overview(): void {
		$data = $this->dashboard( $this->throwing_secrets() )->get_index()['data'];

		self::assertSame( 'overview', $data['tab'] );
		self::assertSame( 'onboarding.php', $data['tab_view'] );
		self::assertArrayNotHasKey( 'route_not_found', $data );
		self::assertArrayNotHasKey( 'selected_provider', $data );
		self::assertSame( array( 'GitHub', 'Bitbucket' ), array_column( $data['onboarding']['provider_links'], 'label' ) );
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster-transporter',
			$data['onboarding']['portability_url']
		);
	}

	/** @return array<string, array{mixed}> */
	public static function unavailable_tab_requests(): array {
		return array(
			'unknown key'                  => array( 'nonexistent' ),
			'retired add-on key'           => array( 'assisted-hooks' ),
			'unregistered add-on key'      => array( 'fixture-gone' ),
			'empty key'                    => array( '' ),
			'whitespace key'               => array( '   ' ),
			'array value'                  => array( array( 'overview' ) ),
			'markup in the key'            => array( '<script>alert(1)</script>' ),
			'retired transporter page key' => array( 'transporter' ),
		);
	}

	#[DataProvider( 'unavailable_tab_requests' )]
	public function test_a_present_unavailable_tab_is_a_closed_not_found_result( mixed $tab ): void {
		$registry = new AdminAddOnRegistry( 7 );
		$registry->seal();
		$_GET['tab'] = $tab;

		$data = $this->dashboard( $this->throwing_secrets(), admin_add_ons: $registry )->get_index()['data'];

		$this->assert_closed_tab_not_found( $data );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_a_hidden_provider_tab_remains_accessible(): void {
		define( 'RAN_BOOSTER_HIDE_GITHUB_UI', true );
		require_once __DIR__ . '/GitHubVisibilityConnection.php';
		$providers  = GitHubSupplierState::apply( $this->providers( true ), ProviderRegistry::GITHUB_BUNDLED );
		$visibility = new \RAN\Admin\GitHubVisibility( new \RAN\Settings\GeneralPreferenceStore(), $providers, new GitHubVisibilityConnection() );
		$providers->seal();
		self::assertSame( 'gh', $visibility->hidden_navigation_key() );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh', $this->dashboard( $this->throwing_secrets(), providers: $providers, github_visibility: $visibility )->provider_tab_url( 'gh' ), 'Post-action redirects target the provider.' );
		$links = new \RAN\Admin\ProviderTabLinks( static fn (): AdminTabRegistry => new AdminTabRegistry( $providers ) );
		$base  = 'https://example.test/wp-admin/admin.php';
		self::assertSame( $base . '?page=ran-booster&tab=gh&view=credentials', $links->url( $base, 'gh', '&view=credentials' ) );
		self::assertSame( $base . '?page=ran-booster&tab=overview', $links->url( $base, 'ghost', '&view=credentials' ) );
		self::assertSame( $base . '?page=ran-booster&tab=bb&view=credentials', $links->url( $base, 'bb', '&view=credentials' ) );
		$failure = array(
			'provider'      => 'gh',
			'credential_id' => 'saved',
		);
		foreach ( array( \RAN\Admin\ManagedPluginFailureRows::class, \RAN\Admin\DeploymentAdminPresenter::class ) as $emitter ) {
			$reflection = new \ReflectionClass( $emitter );
			$instance   = $reflection->newInstanceWithoutConstructor();
			$reflection->getProperty( 'links' )->setValue( $instance, $links );
			$credential_url = $reflection->getMethod( 'credential_url' );
			self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=saved', $credential_url->invoke( $instance, $failure ), $emitter );
			self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=bb&view=credentials&replace_credential=saved', $credential_url->invoke( $instance, array( 'provider' => 'bb' ) + $failure ), $emitter );
		}
		$hidden_dashboard = $this->dashboard( $this->throwing_secrets(), providers: $providers, github_visibility: $visibility );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh', $hidden_dashboard->provider_tab_url( 'gh' ) );
		$_GET = array( 'tab' => 'gh' );

		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn(
			array(
				'saved' => array(
					'id'            => 'saved',
					'label'         => 'Saved credential',
					'kind'          => 'api-key',
					'configuration' => array(),
					'source'        => 'file',
					'configured'    => true,
				),
			)
		);
		$secrets->method( 'webhook_profiles' )->willReturn( array() );
		foreach ( array( 'gh', ' GH ' ) as $tab ) {
			$_GET['tab'] = $tab;
			$data        = $this->dashboard( $secrets, providers: $providers, github_visibility: $visibility )->get_index()['data'];

			self::assertSame( 'gh', $data['selected_provider'] );
			self::assertSame( 'provider.php', $data['tab_view'] );
			self::assertNotEmpty( $data['credential_profiles'] );
			self::assertNotContains( 'gh', array_column( $data['tabs'], 'key' ) );
		}
	}

	/**
	 * While a plugin's claim on GitHub failed or conflicts, GitHubVisibility refuses
	 * to hide the GitHub tab, so the page that explains why stays reachable.
	 *
	 * @param list<string> $claimants
	 */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	#[DataProvider( 'unavailable_github_suppliers' )]
	public function test_an_unavailable_github_is_never_hidden_so_its_page_resolves( string $supplier, array $claimants ): void {
		define( 'RAN_BOOSTER_HIDE_GITHUB_UI', true );
		require_once __DIR__ . '/GitHubVisibilityConnection.php';
		$providers = GitHubSupplierState::apply( new ProviderRegistry( array( new \RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider( 'bb' ) ) ), $supplier, $claimants );
		$providers->seal();
		$visibility = new \RAN\Admin\GitHubVisibility( new \RAN\Settings\GeneralPreferenceStore(), $providers, new GitHubVisibilityConnection() );
		self::assertNull( $visibility->hidden_navigation_key() );
		self::assertSame( 'active_github_replacement', $visibility->projection()['reason'] );

		$dashboard = $this->dashboard( $this->throwing_secrets(), providers: $providers, github_supplier: new \RAN\Admin\GitHubSupplierNotice( $providers ), github_visibility: $visibility );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh', $dashboard->provider_tab_url( 'gh' ) );
		$_GET = array( 'tab' => 'gh' );
		$data = $dashboard->get_index()['data'];
		self::assertArrayNotHasKey( 'route_not_found', $data );
		self::assertSame( 'provider.php', $data['tab_view'] );
		self::assertSame( 'gh', $data['selected_provider'] );
		self::assertContains( 'gh', array_column( $data['tabs'], 'key' ) );
	}

	public function test_a_registered_add_on_tab_and_every_built_in_tab_still_resolve(): void {
		$registry = new AdminAddOnRegistry( 7 );
		$registry->register( new AdminAddOnTab( 'ran-booster-fixture', 'fixture', 'Fixture', static function (): void {}, 7, 7 ) );
		$registry->seal();

		foreach ( array( 'overview', 'OVERVIEW ', 'gh', 'bb', 'documentation', 'troubleshooting', 'portability', 'fixture' ) as $tab ) {
			$_GET['tab'] = $tab;
			$data        = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ), admin_add_ons: $registry, provider_credentials: true )->get_index()['data'];
			self::assertArrayNotHasKey( 'route_not_found', $data, $tab );
			self::assertSame( strtolower( trim( $tab ) ), $data['tab'], $tab );
		}
	}

	public function test_core_github_tab_wins_when_an_add_on_registers_gh(): void {
		$registry = new AdminAddOnRegistry( 7 );
		$registry->register(
			new AdminAddOnTab(
				'ran-booster-collision',
				'gh',
				'Colliding Add-On',
				static function (): void {
					self::fail( 'Colliding add-on tab must never override Core GitHub routing.' );
				},
				7,
				7
			)
		);
		$registry->seal();

		$providers = $this->providers( true );
		$directory = sys_get_temp_dir() . '/ran-booster-gh-collision-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable private sidecar fixture.
		mkdir( $directory, 0700 );
		$secrets = new SecretsFile( $directory . '/secrets', array(), ShippedSecretPolicyCatalog::create() );

		$dashboard = $this->dashboard(
			$secrets,
			admin_add_ons: $registry,
			provider_credentials: true,
			providers: $providers
		);
		try {
			foreach ( array( 'gh', ' GH ' ) as $tab ) {
				$_GET = array( 'tab' => $tab );
				$data = $dashboard->get_index()['data'];
				self::assertArrayNotHasKey( 'route_not_found', $data, $tab );
				self::assertArrayNotHasKey( 'add_on_tab', $data, $tab );
				self::assertSame( 'gh', $data['tab'], $tab );
				self::assertSame( 'provider.php', $data['tab_view'], $tab );
				$gh_tabs = array_values(
					array_filter(
						$data['tabs'],
						static fn ( array $entry ): bool => 'gh' === $entry['key']
					)
				);
				self::assertCount( 1, $gh_tabs, $tab );
				self::assertTrue( $gh_tabs[0]['provider'], $tab );
			}
		} finally {
			$_GET = array();
			if ( is_file( $directory . '/secrets.lock' ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Disposable fixture lock.
				unlink( $directory . '/secrets.lock' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Disposable private sidecar fixture.
			rmdir( $directory );
		}
	}

	public function test_a_forced_tab_is_unchanged_by_the_query_string(): void {
		$_GET['tab'] = 'nonexistent';
		$data        = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ) )->get_index( 'portability' )['data'];

		self::assertSame( 'portability', $data['tab'] );
		self::assertArrayNotHasKey( 'route_not_found', $data );
	}

	public function test_a_network_admin_unavailable_tab_links_back_to_the_network_overview(): void {
		$GLOBALS['ran_booster_dashboard_test_multisite'] = true;
		$_GET['tab']                                     = 'nonexistent';

		$data = $this->dashboard( $this->throwing_secrets() )->get_index()['data'];

		self::assertTrue( $data['route_not_found'] );
		self::assertSame( 'https://example.test/wp-admin/network/admin.php?page=ran-booster&tab=overview', $data['route_not_found_url'] );
	}

	public function test_multisite_provider_redirects_target_the_network_admin(): void {
		$GLOBALS['ran_booster_dashboard_test_multisite'] = true;
		$dashboard                                       = $this->dashboard( $this->throwing_secrets() );

		self::assertSame(
			'https://example.test/wp-admin/network/admin.php?page=ran-booster&tab=gh',
			$dashboard->provider_tab_url( 'gh' )
		);
	}

	/** @param array<string, mixed> $data */
	private function assert_closed_tab_not_found( array $data ): void {
		self::assertTrue( $data['route_not_found'] );
		self::assertSame( '', $data['tab'] );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview', $data['route_not_found_url'] );
		foreach ( array( 'tab_view', 'add_on_tab', 'add_on_context', 'onboarding', 'provider_view', 'provider_task', 'repository_view' ) as $key ) {
			self::assertArrayNotHasKey( $key, $data, $key );
		}
		self::assertNotContains( true, array_column( $data['tabs'], 'active' ) );

		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed Dashboard route model as caller variables required by the production index view.
		extract( $data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p>Page not found.</p></div>', $html );
		self::assertStringContainsString( 'class="notice notice-error inline ', $html );
		self::assertStringContainsString( '<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions><a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=overview">Back to Overview</a></div>', $html );
		foreach ( array( '<script', 'alert(1)', 'nonexistent', 'fixture-gone', 'assisted-hooks' ) as $echo ) {
			self::assertStringNotContainsString( $echo, $html );
		}
	}

	public function test_native_package_hooks_receive_bounded_projections_for_settings_rows_and_actions(): void {
		$settings_reads   = array();
		$management_reads = array();
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_package_settings_sections'][]          =
			static function ( \RAN\Admin\AdminPackageProjection $package, string $settings_url ) use ( &$settings_reads ): void {
				$settings_reads[] = array( $package->identifier(), $settings_url );
				echo '<section>Release settings</section>';
			};
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_rows'][]    =
			static function ( array $rows, string $surface, array $packages ) use ( &$management_reads ): array {
				$management_reads[] = array( $surface, array_keys( $packages ) );

				$rows['plugin/example.php'] = array(
					'badges' => array(
						array(
							'label' => 'Release',
							'tone'  => 'ok',
						),
					),
					'status' => 'Latest release: 1.1.0.',
				);

				return $rows;
			};
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_actions'][] =
			static function ( array $actions, string $surface, \RAN\Admin\AdminPackageProjection $package ): array {
				self::assertSame( 'plugin', $surface );

				return $actions + array(
					'fixture:manage' => array(
						'label' => 'Manage releases',
						'type'  => 'link',
						'url'   => $package->settings_url(),
					),
				);
			};
		$package = $this->managed_package( 'plugin/example.php', 'Example Plugin', 'plugin-repository-id' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$plugins->method( 'all_booster_plugins' )->willReturn( array( $package ) );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins );

		$_GET  = array( 'package' => 'plugin/example.php' );
		$edit  = $dashboard->get_plugins()['data'];
		$_GET  = array();
		$index = $dashboard->get_plugins()['data'];

		$settings_reads[0][1] = $this->canonical_query_url( $settings_reads[0][1] );
		self::assertSame(
			array(
				array(
					'plugin/example.php',
					'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php',
				),
			),
			$settings_reads
		);
		self::assertSame( array( array( 'plugin', array( 'plugin/example.php' ) ) ), $management_reads );
		self::assertSame( array( '<section>Release settings</section>' ), $edit['package_extension_panels'] );
		self::assertNull( $edit['repository_branch_check_outcome'] );
		self::assertArrayNotHasKey( 'repositoryBranchCheckNonce', $edit );
		self::assertSame( 'Latest release: 1.1.0.', $index['package_extension_rows']['plugin/example.php']['status'] );
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php',
			$this->canonical_query_url( $index['package_extension_actions']['plugin/example.php']['fixture:manage']['url'] )
		);
	}

	public function test_failing_native_package_hooks_do_not_break_core_package_pages(): void {
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_package_settings_sections'][]       =
			static function (): void {
				throw new RuntimeException( 'Settings unavailable.' );
			};
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_rows'][] =
			static function (): array {
				throw new RuntimeException( 'Management unavailable.' );
			};
		$package = $this->managed_package( 'plugin/example.php', 'Example Plugin', 'plugin-repository-id' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$plugins->method( 'all_booster_plugins' )->willReturn( array( $package ) );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins );

		$_GET = array( 'package' => 'plugin/example.php' );
		self::assertSame( array(), $dashboard->get_plugins()['data']['package_extension_panels'] );
		$_GET = array();
		self::assertSame( array(), $dashboard->get_plugins()['data']['package_extension_rows'] );
	}

	public function test_explicit_package_source_view_uses_only_shared_advanced_sections_for_plugins_and_themes(): void {
		$_GET['source_view'] = 'branch';
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_package_advanced_source_sections'][] =
			static function (): void {
				echo '<section>Advanced source settings</section>';
			};
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$identifier = 'plugin' === $type ? 'plugin/example.php' : 'example-theme';
			$package    = $this->managed_package( $identifier, 'Example Package', 'repository-id' );
			$plugins    = $this->createStub( PluginRepository::class );
			$themes     = $this->createStub( ThemeRepository::class );
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
			$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
			$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes );
			$_GET      = array(
				'package'     => $identifier,
				'source_view' => 'branch',
			);
			$data      = 'plugin' === $type ? $dashboard->get_plugins()['data'] : $dashboard->get_themes()['data'];

			self::assertTrue( $data['package_source']['advanced_open'], $type );
			self::assertSame( array( '<section>Advanced source settings</section>' ), $data['package_source']['advanced_sections'], $type );
			self::assertArrayNotHasKey( 'sections', $data['package_source'], $type );
		}
	}

	public function test_explicit_advanced_open_flag_opens_the_selected_source_view(): void {
		$package = $this->managed_package( 'plugin/example.php', 'Example Plugin', 'plugin-repository-id' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins );
		$_GET      = array(
			'package'                   => 'plugin/example.php',
			'source_view'               => 'branch',
			'ran_booster_open_advanced' => '1',
		);

		$data = $dashboard->get_plugins()['data'];

		self::assertTrue( $data['package_source']['advanced_open'] );
		self::assertSame( 'branch', $data['package_source']['selected'] );
	}

	public function test_advanced_source_summary_projection_includes_the_saved_branch_subdirectory(): void {
		$package = $this->managed_package(
			'plugin/example.php',
			'Example Plugin',
			'plugin-repository-id',
			subdirectory: 'packages/example'
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins );
		$_GET      = array( 'package' => 'plugin/example.php' );

		$data = $dashboard->get_plugins()['data'];

		self::assertSame(
			array(
				'heading' => 'Branch',
				'badges'  => array(
					array(
						'label' => 'packages/example',
					),
				),
				'status'  => 'Active',
			),
			$data['package_source']['advanced_summary_projection']
		);
		self::assertSame( 'Releases', $data['package_source']['choices']['release_asset']['heading'] );
	}

	public function test_release_deployment_hooks_receive_exact_outer_create_edit_and_index_arguments(): void {
		$source_calls  = array();
		$section_calls = array();
		$summary_calls = array();
		$row_calls     = array();
		$action_calls  = array();
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_source_choices'][]          =
			static function ( array $choices, string $mode, string $type, ?\RAN\Admin\AdminPackageProjection $package, string $page_url ) use ( &$source_calls ): array {
				$source_calls[]                       = array( $mode, $type, $package?->identifier(), $page_url );
				$choices['release_asset']['disabled'] = false;
				$choices['release_asset']['hydrated'] = true;
				$choices['release_asset']['url']      = add_query_arg( 'source_view', 'release_asset', $page_url );

				return $choices;
			};
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_package_advanced_source_sections'][]        =
			static function ( string $mode, string $type, string $selected, ?\RAN\Admin\AdminPackageProjection $package, string $page_url ) use ( &$section_calls ): void {
				$section_calls[] = array( $mode, $type, $selected, $package?->identifier(), $page_url );
				echo '<section>Release deployment source</section>';
			};
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_advanced_source_summary'][] =
			static function ( string $summary, string $mode, string $type, string $selected, ?\RAN\Admin\AdminPackageProjection $package ) use ( &$summary_calls ): string {
				$summary_calls[] = array( $summary, $mode, $type, $selected, $package?->identifier() );

				return 'Published release fixture';
			};
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_rows'][]         =
			static function ( array $rows, string $type, array $packages ) use ( &$row_calls ): array {
				$row_calls[] = array( array_keys( $rows ), $type, array_keys( $packages ) );

				return $rows;
			};
		$GLOBALS['ran_booster_documentation_test_filters']['ran_booster_admin_package_management_actions'][]      =
			static function ( array $actions, string $type, \RAN\Admin\AdminPackageProjection $package ) use ( &$action_calls ): array {
				$action_calls[] = array( $actions, $type, $package->identifier(), $package->settings_url() );

				return $actions;
			};

		$package = $this->managed_package(
			'plugin/example.php',
			'Example Plugin',
			'plugin-repository-id',
			\RAN\PackageSource::RELEASE_ASSET
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$plugins->method( 'all_booster_plugins' )->willReturn( array( $package ) );
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			plugins: $plugins,
			database: new ReadyDashboardDatabase()
		);

		$_GET   = array( 'source_view' => 'release_asset' );
		$create = $dashboard->get_plugins_create()['data'];
		$_GET   = array(
			'package'     => 'plugin/example.php',
			'source_view' => 'release_asset',
		);
		$edit   = $dashboard->get_plugins()['data'];
		$_GET   = array();
		$index  = $dashboard->get_plugins()['data'];

		$create_url          = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create';
		$edit_url            = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php';
		$source_calls[1][3]  = $this->canonical_query_url( $source_calls[1][3] );
		$section_calls[1][4] = $this->canonical_query_url( $section_calls[1][4] );
		$action_calls[0][3]  = $this->canonical_query_url( $action_calls[0][3] );
		self::assertSame(
			array(
				array( 'create', 'plugin', null, $create_url ),
				array( 'edit', 'plugin', 'plugin/example.php', $edit_url ),
			),
			$source_calls
		);
		self::assertSame(
			array(
				array( 'create', 'plugin', 'branch', null, $create_url ),
				array( 'edit', 'plugin', 'release_asset', 'plugin/example.php', $edit_url ),
			),
			$section_calls
		);
		self::assertSame( array( 'create', 'edit' ), array_column( $summary_calls, 1 ) );
		self::assertSame( array( 'branch', 'release_asset' ), array_column( $summary_calls, 3 ) );
		self::assertSame( array( array( array( 'plugin/example.php' ), 'plugin', array( 'plugin/example.php' ) ) ), $row_calls );
		self::assertSame( array( array( array(), 'plugin', 'plugin/example.php', $edit_url ) ), $action_calls );
		self::assertSame( 'branch', $create['package_source']['selected'] );
		self::assertSame( 'release_asset', $edit['package_source']['selected'] );
		self::assertSame( 'Published release fixture', $edit['package_source']['advanced_summary'] );
		self::assertArrayHasKey( 'plugin/example.php', $index['package_extension_rows'] );
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_saved_release_source_remains_unavailable_without_its_add_on_for_both_package_types( string $type ): void {
		$identifier = 'plugin' === $type ? 'release/release.php' : 'release-theme';
		$package    = $this->managed_package(
			$identifier,
			'Release Package',
			'release-repository',
			\RAN\PackageSource::RELEASE_ASSET
		);
		$plugins    = $this->createStub( PluginRepository::class );
		$themes     = $this->createStub( ThemeRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes );
		$_GET      = array(
			'package'     => $identifier,
			'source_view' => 'branch',
		);

		$data = 'plugin' === $type ? $dashboard->get_plugins()['data'] : $dashboard->get_themes()['data'];

		self::assertSame( 'release_asset', $data['package_source']['current'] );
		self::assertSame( 'release_asset', $data['package_source']['selected'] );
		self::assertTrue( $data['package_source']['unavailable'] );
	}

	/** @return list<array{bool}> */
	public static function retained_readiness_sidecar_provider(): array {
		return array( array( false ), array( true ) );
	}

	#[DataProvider( 'retained_readiness_sidecar_provider' )]
	public function test_release_package_retains_current_branch_readiness_without_provider_operations( bool $secrets_unavailable ): void {
		$package  = $this->managed_package(
			'release/release.php',
			'Release Package',
			'101',
			\RAN\PackageSource::RELEASE_ASSET,
			'gh',
			\RAN\Deployment\DeploymentPolicy::MANUAL,
			'owner/repository'
		);
		$plugins  = new class( $package ) extends PluginRepository {
			public int $inventory_reads = 0;

			public function __construct( private Package $package ) {
			}

			/** @return Package|null */
			public function booster_plugin_from_file( $file ) {
				return 'release/release.php' === $file ? $this->package : null;
			}

			/** @return list<Package> */
			public function all_booster_plugins(): array {
				return array( $this->package );
			}

			/** @return array{} */
			public function unavailable_managed_records(): array {
				return array();
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of all_deployment_plugins retains the production method contract; these inputs do not affect this controlled result.
			public function all_deployment_plugins( ?\RAN\PackageSource $source = null ): array {
				++$this->inventory_reads;
				return array( 'release/release.php' => $this->package );
			}
		};
		$themes   = new class() extends ThemeRepository {
			public int $inventory_reads = 0;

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
				++$this->inventory_reads;
				return array();
			}
		};
		$secrets  = new class( $secrets_unavailable ) extends SecretsFile {
			public function __construct( private bool $unavailable ) {
				parent::__construct( '/unused/test-secrets.php', array() );
			}

			public function assert_managed_storage_ready(): void {
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of webhook_profiles retains the production method contract; these inputs do not affect this controlled result.
			public function webhook_profiles( ProviderCode|string $provider ): array {
				if ( $this->unavailable ) {
					throw new RuntimeException( 'Controlled sidecar failure.' );
				}
				return array(
					'webhook-profile' => array(
						'scope'        => 'repository',
						'target'       => 'owner/repository',
						'authority_id' => '101',
						'configured'   => true,
					),
				);
			}
		};
		$provider = $this->createMockForIntersectionOfInterfaces(
			array(
				RepositoryProvider::class,
				ProviderCredentialPolicySupplier::class,
				\RAN\RepositoryProvider\WebhookNormalizer::class,
			)
		);
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner' ) );
		$policies = ShippedSecretPolicyCatalog::create();
		$provider->method( 'get_credential_policy' )->willReturn( $policies->credential_policy( ProviderCode::parse( 'gh' ) ) );
		$provider->method( 'get_webhook_policy' )->willReturn( $policies->webhook_policy( ProviderCode::parse( 'gh' ) ) );
		$provider->expects( self::never() )->method( 'resolve_repository' );
		$provider->expects( self::never() )->method( 'prepare_archive' );
		self::assertInstanceOf( \RAN\RepositoryProvider\WebhookNormalizer::class, $provider );
		self::assertInstanceOf( RepositoryProvider::class, $provider );
		$evaluator = new WebhookReadiness( $plugins, $themes, $secrets, new ReadyDashboardDatabase(), static fn (): bool => true );
		$dashboard = $this->dashboard(
			$secrets,
			plugins: $plugins,
			themes: $themes,
			database: new ReadyDashboardDatabase(),
			providers: new ProviderRegistry( array( $provider ) ),
			webhook_assistance: $evaluator
		);
		$_GET      = array(
			'package'     => 'release/release.php',
			'source_view' => 'branch',
		);

		$readiness = $dashboard->get_plugins()['data']['package_branch_readiness'];

		self::assertIsArray( $readiness );
		self::assertArrayHasKey( 'retained', $readiness );
		self::assertTrue( $readiness['retained'] );
		self::assertSame( $secrets_unavailable ? 'blocked' : 'ready', $readiness['site']['status'] );
		self::assertSame( '101', $readiness['repository']['repository_id'] );
		self::assertSame( $secrets_unavailable ? 'unknown' : 'repository', $readiness['repository']['local_secret_coverage'] );
		self::assertSame( 1, $plugins->inventory_reads, 'The receiver projection is the only inventory reader needed by this package page.' );
		self::assertSame( 1, $themes->inventory_reads );
	}

	public function test_troubleshooting_results_render_only_in_the_same_dashboard_request(): void {
		$_GET['tab'] = 'troubleshooting';
		$secrets     = new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() );
		$providers   = $this->providers();
		$local       = new class( $secrets ) extends LocalTroubleshootingService {
			public function diagnose(): array {
				$results = array();
				foreach ( array( 'one', 'two', 'three', 'four', 'five' ) as $code ) {
					$results[] = new ProviderDiagnosticResult(
						ProviderDiagnosticResult::PASSED,
						'local.' . $code,
						'The local check passed.',
						'No action is required.'
					);
				}

				return array(
					'results' => $results,
					'partial' => false,
				);
			}
		};
		$service     = new TroubleshootingService( $local, $providers );
		$dashboard   = $this->dashboard( $secrets, $service );

		self::assertFalse( $dashboard->get_index()['data']['troubleshooting']['ran'] );
		$dashboard->post_run_troubleshooting( array( 'provider' => 'gh' ) );
		self::assertTrue( $dashboard->get_index()['data']['troubleshooting']['ran'] );
		self::assertCount( 5, $dashboard->get_index()['data']['troubleshooting']['results'] );
		self::assertFalse( $this->dashboard( $secrets, $service )->get_index()['data']['troubleshooting']['ran'] );
	}

	/** @return iterable<string,array{string}> */
	public static function diagnostics_selection_states(): iterable {
		foreach ( array( 'bundled', 'add-on', 'unknown' ) as $state ) {
			yield $state => array( $state );
		}
	}

	#[DataProvider( 'diagnostics_selection_states' )]
	public function test_diagnostics_full_and_enhanced_submissions_preserve_one_safe_installation_snapshot( string $state ): void {
		$_GET      = array(
			'tab'   => 'troubleshooting',
			'panel' => 'diagnostics',
		);
		$secrets   = new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() );
		$providers = $this->providers();
		$supplier  = 'unknown' === $state ? null : new \RAN\Admin\GitHubSupplierNotice( GitHubSupplierState::apply( $providers, 'bundled' === $state ? ProviderRegistry::GITHUB_BUNDLED : 'supplier-fixture-a', 'bundled' === $state ? array() : array( 'supplier-fixture-a' ) ) );
		$providers->seal();
		$local   = new class( $secrets ) extends LocalTroubleshootingService {
			public int $runs = 0;
			public function diagnose(): array {
				++$this->runs;
				return array(
					'results' => array( new ProviderDiagnosticResult( ProviderDiagnosticResult::PASSED, 'local.submission_' . $this->runs, 'Current local result.', 'No action is required.' ) ),
					'partial' => false,
				);
			}
		};
		$service = new TroubleshootingService( $local, $providers );
		$initial = $this->dashboard( $secrets, $service, providers: $providers, github_supplier: $supplier )->get_index()['data'];
		$page    = $this->diagnostics_document( $this->render_diagnostics_page( $initial ) );
		$this->assert_diagnostics_snapshot( $page, null );

		for ( $submission = 1; $submission <= 3; ++$submission ) {
			$dashboard = $this->dashboard( $secrets, $service, providers: $providers, github_supplier: $supplier );
			$dashboard->post_run_troubleshooting( array( 'provider' => 'gh' ) );
			unset( $_GET['panel'] );
			$data = $dashboard->get_index()['data'];
			self::assertSame( 'diagnostics', $data['troubleshooting_panel'] );
			$page = $this->diagnostics_document( $this->render_diagnostics_page( $data ) );
			$this->assert_diagnostics_snapshot( $page, $submission );
		}

		for ( $submission = 4; $submission <= 6; ++$submission ) {
			$dashboard = $this->dashboard( $secrets, $service, providers: $providers, github_supplier: $supplier );
			$dashboard->post_run_troubleshooting( array( 'provider' => 'gh' ) );
			$response = $this->diagnostics_document( $dashboard->render_troubleshooting_diagnostics_region() );
			$target   = $this->diagnostics_nodes( new \DOMXPath( $page ), '//*[@id="ran-booster-troubleshooting-diagnostics-region"]' )->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $target );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns this property name; exercise the actual browser replacement document.
			$parent = $target->parentNode;
			self::assertNotNull( $parent );
			$body = $response->getElementsByTagName( 'body' )->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $body );
			// Apply the complete response, including any accidentally returned siblings.
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns this property name; exercise the actual browser replacement document.
			foreach ( iterator_to_array( $body->childNodes ) as $child ) {
				$parent->insertBefore( $page->importNode( $child, true ), $target );
			}
			$parent->removeChild( $target );
			$this->assert_diagnostics_snapshot( $page, $submission );
		}
	}

	/** @param array<string,mixed> $data */
	private function render_diagnostics_page( array $data ): string {
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the actual Dashboard payload to its production view.
		extract( $data );
		ob_start();
		try {
			require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	private function diagnostics_document( string $html ): \DOMDocument {
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		try {
			self::assertTrue( $document->loadHTML( '<!doctype html><html><body>' . $html . '</body></html>' ) );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
		return $document;
	}

	/** @return \DOMNodeList<\DOMNode|\DOMNameSpaceNode> */
	private function diagnostics_nodes( \DOMXPath $xpath, string $query ): \DOMNodeList {
		$nodes = $xpath->query( $query );
		self::assertNotFalse( $nodes );
		return $nodes;
	}

	private function assert_diagnostics_snapshot( \DOMDocument $page, ?int $submission ): void {
		$xpath = new \DOMXPath( $page );
		self::assertSame( 1, $this->diagnostics_nodes( $xpath, '//*[@id="ran-booster-troubleshooting-diagnostics-region"]' )->length );
		self::assertSame( 1, $this->diagnostics_nodes( $xpath, '//h3[normalize-space(.)="Run diagnostics"]' )->length );
		self::assertSame( 1, $this->diagnostics_nodes( $xpath, '//form[@hx-target="#ran-booster-troubleshooting-diagnostics-region"]' )->length );
		self::assertSame( 0, $this->diagnostics_nodes( $xpath, '//*[@id="ran-booster-installation-details" or @id="ran-booster-troubleshooting-report"]' )->length );
		self::assertSame( null === $submission ? 0 : 1, $this->diagnostics_nodes( $xpath, '//*[@id="ran-booster-troubleshooting-results"]' )->length );
		self::assertSame( null === $submission ? 1 : 2, $this->diagnostics_nodes( $xpath, '//*[@id="ran-booster-troubleshooting-diagnostics-region"]//*[@data-ran-booster-card="troubleshooting"]' )->length );
		self::assertSame( null === $submission ? 0 : 1, $this->diagnostics_nodes( $xpath, '//*[@id="ran-booster-troubleshooting-diagnostics-region"]//div[contains(@class, "ran-booster-troubleshooting__results-card")]//*[@id="ran-booster-troubleshooting-results"]' )->length );
		if ( null !== $submission ) {
			$results = $this->diagnostics_nodes( $xpath, '//*[@id="ran-booster-troubleshooting-results"]' )->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $results );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns this property name.
			self::assertStringContainsString( 'local.submission_' . $submission, $results->textContent );
			if ( $submission > 1 ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns this property name.
				self::assertStringNotContainsString( 'local.submission_' . ( $submission - 1 ), $page->textContent );
			}
		}
	}

	public function test_installation_health_check_is_capability_gated_cached_and_isolated(): void {
		$provisioner = $this->createMock( \RAN\Secrets\SecretsStorageProvisioner::class );
		$provisioner->expects( self::once() )->method( 'status' )->willReturn( \RAN\Secrets\SecretsStorageProvisioningResult::storage_healthy( '/private/secrets.json', 'manual' ) );
		$dashboard                 = $this->dashboard( $this->throwing_secrets(), secrets_storage: $provisioner );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array(
			'tab'   => 'troubleshooting',
			'panel' => 'installation',
		);
		self::assertSame( 'unknown', $dashboard->storage_installation_projection()['state'] );
		$initial_state = $dashboard->get_index()['data']['troubleshooting']['storage']['state'];
		$cached_state  = $dashboard->get_index()['data']['troubleshooting']['storage']['state'];
		self::assertSame( array( 'healthy', 'healthy' ), array( $initial_state, $cached_state ) );
	}

	public function test_installation_health_check_skips_other_requests_and_both_missing_capabilities(): void {
		foreach ( array( array( 'POST', 'installation', true, true ), array( 'GET', 'support-report', true, true ), array( 'GET', 'diagnostics', true, true ), array( 'GET', 'installation', false, true ), array( 'GET', 'installation', true, false ) ) as list( $method, $panel, $manage, $activate ) ) {
			$provisioner = $this->createMock( \RAN\Secrets\SecretsStorageProvisioner::class );
			$provisioner->expects( self::never() )->method( 'status' );
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => $manage,
				'activate_plugins' => $activate,
			);
			$_SERVER['REQUEST_METHOD']                = $method;
			$_GET                                     = array(
				'tab'   => 'troubleshooting',
				'panel' => $panel,
			);
			$this->dashboard( $this->throwing_secrets(), secrets_storage: $provisioner )->get_index();
		}
	}

	public function test_installation_health_check_does_not_write_to_capture(): void {
		$directory = sys_get_temp_dir() . '/ran-booster-storage-check-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json' );
		try {
			$capture->start();
			\RAN\Logging\BoosterLogger::configure_capture( $capture );
			$provisioner = $this->createMock( \RAN\Secrets\SecretsStorageProvisioner::class );
			$provisioner->expects( self::once() )->method( 'status' )->willReturn( \RAN\Secrets\SecretsStorageProvisioningResult::unsupported( 'test_unavailable', 'Unavailable.' ) );
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$_GET                      = array(
				'tab'   => 'troubleshooting',
				'panel' => 'installation',
			);
			$this->dashboard( $this->throwing_secrets(), secrets_storage: $provisioner )->get_index();
			self::assertSame( array(), $capture->snapshot()['entries'] );
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			$capture->delete();
			foreach ( array( $directory . '/ran-booster-debug.php.lock', $directory . '/ran-booster-debug.php' ) as $path ) {
				if ( is_file( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Disposable capture fixture cleanup.
					unlink( $path );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Disposable capture fixture cleanup.
			rmdir( $directory );
		}
	}

	public function test_installation_health_check_failure_does_not_hide_installation(): void {
		$provisioner = $this->createMock( \RAN\Secrets\SecretsStorageProvisioner::class );
		$provisioner->expects( self::once() )->method( 'status' )->willThrowException( new RuntimeException( 'private failure' ) );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array(
			'tab'   => 'troubleshooting',
			'panel' => 'installation',
		);
		$data                      = $this->dashboard( $this->throwing_secrets(), secrets_storage: $provisioner )->get_index()['data'];
		self::assertSame( 'unavailable', $data['troubleshooting']['storage']['state'] );
		self::assertStringNotContainsString( 'private failure', $data['troubleshooting']['storage']['message'] );
	}

	public function test_fixed_troubleshooting_routes_and_their_default(): void {
		$dashboard = $this->dashboard( $this->throwing_secrets() );
		foreach ( array(
			array( null, 'installation' ),
			array( 'installation', 'installation' ),
			array( 'diagnostics', 'diagnostics' ),
			array( 'activity', 'activity' ),
			array( 'logging', 'logging' ),
			array( 'support-report', 'support-report' ),
		) as list( $panel, $expected ) ) {
			$_GET = array( 'tab' => 'troubleshooting' );
			if ( null !== $panel ) {
				$_GET['panel'] = $panel;
			}
			self::assertSame( $expected, $dashboard->get_index()['data']['troubleshooting_panel'] );
		}
	}

	public function test_deployment_activity_uses_its_own_read_payload_without_diagnostics_results(): void {
		$_GET = array(
			'tab'   => 'troubleshooting',
			'panel' => 'activity',
		);

		$data = $this->dashboard( $this->throwing_secrets() )->get_index()['data'];

		self::assertSame( 'activity', $data['troubleshooting_panel'] );
		self::assertSame( array(), $data['troubleshooting'] );
		self::assertTrue( $data['deployment_activity']['unavailable'] );
		self::assertSame( 'list', $data['deployment_activity']['mode'] );
	}

	public function test_debug_capture_uses_only_its_bounded_file_payload(): void {
		$directory = sys_get_temp_dir() . '/ran-booster-dashboard-capture-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable focused fixture setup.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json' );

		try {
			$capture->start();
			self::assertTrue( $capture->append( '[ran-booster] safe dashboard event' ) );
			$_GET = array(
				'tab'   => 'troubleshooting',
				'panel' => 'logging',
			);

			$data = $this->dashboard( $this->throwing_secrets(), null, null, null, null, null, $capture )->get_index()['data'];

			self::assertSame( 'logging', $data['troubleshooting_panel'] );
			self::assertSame( array(), $data['troubleshooting'] );
			self::assertSame( 'active', $data['debug_capture']['state'] );
			self::assertSame( 'ran-booster-debug.php', $data['debug_capture']['filename'] );
			self::assertSame( $directory . '/ran-booster-debug.php', $data['debug_capture']['configured_path'] );
			$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = false;
			$limited = $this->dashboard( $this->throwing_secrets(), null, null, null, null, null, $capture )->get_index()['data'];
			self::assertNull( $limited['debug_capture']['configured_path'] );
			unset( $GLOBALS['ran_booster_test_capabilities']['activate_plugins'] );
			self::assertStringContainsString( '[ran-booster] safe dashboard event', $data['debug_capture']['content'] );
			self::assertArrayNotHasKey( 'deployment_activity', $data );
		} finally {
			$capture->delete();
			foreach ( array( $directory . '/ran-booster-debug.php.lock', $directory . '/ran-booster-debug.php' ) as $path ) {
				if ( is_file( $path ) || is_link( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Disposable focused fixture cleanup.
					unlink( $path );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Disposable focused fixture cleanup.
			rmdir( $directory );
		}
	}

	/** @return list<array{string, bool}> */
	public static function package_storage_read_provider(): array {
		return array(
			array( 'plugin', false ),
			array( 'plugin', true ),
			array( 'theme', false ),
			array( 'theme', true ),
		);
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_selected_package_routes_render_the_shared_edit_payload( string $type ): void {
		$identifier = 'plugin' === $type ? 'example/example.php' : 'example-theme';
		$package    = $this->managed_package( $identifier, 'Example Package', 'example-repository' );
		$plugins    = $this->createMock( PluginRepository::class );
		$themes     = $this->createMock( ThemeRepository::class );
		$_GET       = array( 'package' => $identifier );

		$plugins->expects( 'plugin' === $type ? self::once() : self::never() )
			->method( 'booster_plugin_from_file' )
			->with( $identifier )
			->willReturn( $package );
		$themes->expects( 'theme' === $type ? self::once() : self::never() )
			->method( 'booster_theme_from_stylesheet' )
			->with( $identifier )
			->willReturn( $package );

		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes );
		$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();

		self::assertSame( 'packages/edit', $result['view'] );
		self::assertSame(
			array(
				'package_provider_settings',
				'package_branch_readiness',
				'package',
				'package_view',
				'package_extension_panels',
				'package_source',
				'package_paused',
				'package_working_copy',
				'package_confirm_action',
				'package_edit_projection',
				'repository_branch_check_outcome',
				'repository_branch_check_replayed',
				'repository_branch_check_replayed_at',
				'repository_branch_check_evidence',
				'package_branch_check_evidence_projection',
				'repository_branch_check_args',
				'repository_confirm_result',
				'package_readopt',
			),
			array_keys( $result['data'] )
		);
		self::assertNull( $result['data']['repository_confirm_result'] );
		self::assertFalse( $result['data']['package_readopt'] );
		self::assertSame( $package, $result['data']['package'] );
		self::assertFalse( $result['data']['package_working_copy'] );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{16}$/D', $result['data']['repository_branch_check_args']['ran_booster_repository_branch_check'] ?? '' );
		self::assertNotFalse( \RAN\wp_verify_nonce( $result['data']['repository_branch_check_args']['_ran_booster_repository_branch_nonce'] ?? '', \RAN\Admin\PackageAdminController::repository_branch_check_action( $package, $type ) ) );
		self::assertSame( $type, $result['data']['package_view']->get_type() );
		self::assertSame( array(), $result['data']['package_extension_panels'] );
		self::assertSame( 'branch', $result['data']['package_source']['current'] );
		self::assertSame( 'branch', $result['data']['package_source']['selected'] );
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_network_create_edit_and_index_routes_share_the_canonical_package_admin_base( string $type ): void {
		$this->set_multisite( true );
		$identifier    = 'plugin' === $type ? 'example/example.php' : 'example-theme';
		$package       = $this->managed_package( $identifier, 'Example Package', 'example-repository' );
		$settings_urls = array();
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_package_settings_sections'][] =
			static function ( \RAN\Admin\AdminPackageProjection $projection, string $settings_url ) use ( &$settings_urls ): void {
				$settings_urls[] = array( $projection->settings_url(), $settings_url );
			};
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$plugins->method( 'all_booster_plugins' )->willReturn( 'plugin' === $type ? array( $package ) : array() );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
		$themes->method( 'all_booster_themes' )->willReturn( 'theme' === $type ? array( $package ) : array() );
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			plugins: $plugins,
			themes: $themes,
			database: new ReadyDashboardDatabase()
		);
		$base      = 'https://example.test/wp-admin/network/admin.php';

		$_GET   = array();
		$create = 'plugin' === $type ? $dashboard->get_plugins_create()['data'] : $dashboard->get_themes_create()['data'];
		$_GET   = array( 'package' => $identifier );
		$edit   = 'plugin' === $type ? $dashboard->get_plugins()['data'] : $dashboard->get_themes()['data'];
		$_GET   = array();
		$index  = 'plugin' === $type ? $dashboard->get_plugins()['data'] : $dashboard->get_themes()['data'];

		self::assertSame( $base, $create['package_view']->get_admin_url() );
		self::assertSame( $base, $edit['package_view']->get_admin_url() );
		self::assertSame( $base, $index['package_view']->get_admin_url() );
		self::assertStringStartsWith( $base . '?page=', $create['package_source']['choices']['branch']['url'] );
		self::assertSame( array( array( $settings_urls[0][0], $settings_urls[0][0] ) ), $settings_urls );
		self::assertStringStartsWith( $base . '?page=', $settings_urls[0][0] );
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_signed_install_notice_projects_the_managed_package_into_the_create_view( string $type ): void {
		$identifier = 'plugin' === $type ? 'example/example.php' : 'example-theme';
		$_GET       = array(
			'ran_booster_result'        => 'install',
			'ran_booster_package'       => $identifier,
			'_ran_booster_notice_nonce' => wp_create_nonce( 'ran-booster-package-success|' . $type . '|install|' . $identifier ),
		);
		$dashboard  = $this->dashboard(
			$this->throwing_secrets(),
			database: new ReadyDashboardDatabase()
		);

		$result = 'plugin' === $type ? $dashboard->get_plugins_create() : $dashboard->get_themes_create();

		self::assertSame( $identifier, $result['data']['managed_package_identifier'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( ucfirst( $type ) . ' was successfully installed.', $dashboard->messages[0]['message'] );
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_signed_success_notice_is_emitted_once_when_package_settings_fail_to_load( string $type ): void {
		$identifier = 'plugin' === $type ? 'example/example.php' : 'example-theme';
		foreach ( array(
			'edit'    => 'saved',
			'install' => 'installed',
		) as $operation => $completed ) {
			$_GET      = array(
				'package'                   => $identifier,
				'ran_booster_result'        => $operation,
				'ran_booster_package'       => $identifier,
				'_ran_booster_notice_nonce' => wp_create_nonce( 'ran-booster-package-success|' . $type . '|' . $operation . '|' . $identifier ),
			);
			$dashboard = $this->dashboard(
				$this->throwing_secrets(),
				plugins: new FailingDashboardPluginRepository(),
				themes: new FailingDashboardThemeRepository()
			);
			$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();
			$successes = array_values( array_filter( $dashboard->messages, static fn ( array $message ): bool => 'success' === $message['type'] ) );

			self::assertSame( 'packages/recovery', $result['view'] );
			self::assertSame( $identifier, $result['data']['recovery_identifier'] );
			self::assertSame( 'blocked', $result['data']['recovery_state'] );
			self::assertCount( 1, $successes );
			self::assertSame( ucfirst( $type ) . ' was successfully ' . $completed . '.', $successes[0]['message'] );
			if ( 'edit' === $operation ) {
				self::assertSame( $identifier, $successes[0]['saved_package'] );
				self::assertSame( $type, $successes[0]['saved_type'] );
			} else {
				self::assertArrayNotHasKey( 'saved_package', $successes[0] );
				self::assertArrayNotHasKey( 'saved_type', $successes[0] );
			}
		}
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_only_signed_edit_success_receives_save_metadata( string $type ): void {
		$identifier = 'plugin' === $type ? 'example/example.php' : 'example-theme';
		foreach ( array( 'edit', 'install', 'update', 'unlink', 'unlink-and-delete', 'already-managed', 'partialreinstall', 'check' ) as $operation ) {
			foreach ( array( true, false ) as $valid_nonce ) {
				$_GET      = array(
					'ran_booster_result'        => $operation,
					'ran_booster_package'       => $identifier,
					'_ran_booster_notice_nonce' => $valid_nonce ? wp_create_nonce( 'ran-booster-package-success|' . $type . '|' . $operation . '|' . $identifier ) : 'forged',
				);
				$dashboard = $this->dashboard( $this->throwing_secrets() );
				$notice    = ( new \RAN\Admin\PackageAdminController() )->add_success_notice( $dashboard, $type );
				if ( $valid_nonce && 'edit' === $operation ) {
					self::assertSame(
						array(
							'operation'  => 'edit',
							'identifier' => $identifier,
						),
						$notice
					);
					self::assertSame( $identifier, $dashboard->messages[0]['saved_package'] );
					self::assertSame( $type, $dashboard->messages[0]['saved_type'] );
				} else {
					foreach ( $dashboard->messages as $message ) {
						self::assertArrayNotHasKey( 'saved_package', $message );
						self::assertArrayNotHasKey( 'saved_type', $message );
					}
					if ( ! $valid_nonce || in_array( $operation, array( 'partialreinstall', 'check' ), true ) ) {
						self::assertNull( $notice );
						self::assertCount( 0, $dashboard->messages );
					}
				}
			}
		}
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_signed_already_managed_notice_projects_the_managed_package_into_the_create_view( string $type ): void {
		$identifier = 'plugin' === $type ? 'example/example.php' : 'example-theme';
		$_GET       = array(
			'ran_booster_result'        => 'already-managed',
			'ran_booster_package'       => $identifier,
			'_ran_booster_notice_nonce' => wp_create_nonce( 'ran-booster-package-success|' . $type . '|already-managed|' . $identifier ),
		);
		$dashboard  = $this->dashboard(
			$this->throwing_secrets(),
			database: new ReadyDashboardDatabase()
		);

		$result = 'plugin' === $type ? $dashboard->get_plugins_create() : $dashboard->get_themes_create();

		self::assertSame( $identifier, $result['data']['managed_package_identifier'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame(
			'plugin' === $type
				? 'Plugin is already installed and managed by Booster. No package settings were changed.'
				: 'Theme is already installed and managed by Booster. No package settings were changed.',
			$dashboard->messages[0]['message']
		);
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_forged_install_notice_does_not_change_the_create_actions( string $type ): void {
		$_GET      = array(
			'ran_booster_result'        => 'install',
			'ran_booster_package'       => 'forged-package',
			'_ran_booster_notice_nonce' => 'forged',
		);
		$dashboard = $this->dashboard(
			$this->throwing_secrets(),
			database: new ReadyDashboardDatabase()
		);

		$result = 'plugin' === $type ? $dashboard->get_plugins_create() : $dashboard->get_themes_create();

		self::assertNull( $result['data']['managed_package_identifier'] );
		self::assertSame( array(), $dashboard->messages );
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_missing_selected_packages_fall_back_to_the_matching_index( string $type ): void {
		$identifier = 'plugin' === $type ? 'missing/missing.php' : 'missing-theme';
		$fallback   = $this->managed_package(
			'plugin' === $type ? 'available/available.php' : 'available-theme',
			'Available Package',
			'available-repository'
		);
		$plugins    = $this->createMock( PluginRepository::class );
		$themes     = $this->createMock( ThemeRepository::class );
		$_GET       = array( 'package' => $identifier );

		if ( 'plugin' === $type ) {
			$plugins->expects( self::once() )
				->method( 'booster_plugin_from_file' )
				->with( $identifier )
				->willThrowException( new PluginNotFound( 'Missing fixture plugin.' ) );
			$plugins->expects( self::once() )->method( 'all_booster_plugins' )->willReturn( array( $fallback ) );
			$themes->expects( self::never() )->method( 'booster_theme_from_stylesheet' );
			$themes->expects( self::never() )->method( 'all_booster_themes' );
		} else {
			$themes->expects( self::once() )
				->method( 'booster_theme_from_stylesheet' )
				->with( $identifier )
				->willThrowException( new ThemeNotFound( 'Missing fixture theme.' ) );
			$themes->expects( self::once() )->method( 'all_booster_themes' )->willReturn( array( $fallback ) );
			$plugins->expects( self::never() )->method( 'booster_plugin_from_file' );
			$plugins->expects( self::never() )->method( 'all_booster_plugins' );
		}

		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes );
		$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();

		self::assertSame( 'packages/index', $result['view'] );
		self::assertSame( array( $fallback ), $result['data']['packages'] );
		self::assertSame( $type, $result['data']['package_view']->get_type() );
		self::assertSame( 1, $result['data']['package_list_total'] );
	}

	public function test_the_package_list_looks_up_a_restore_page_only_for_an_unregistered_provider(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$package = $this->managed_package( 'provider-missing/example.php', 'Example', 'repo-42' );
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->method( 'all_booster_plugins' )->willReturn( array( $package ) );
		$_GET = array();

		$data = $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry(), plugins: $plugins )->get_plugins()['data'];

		self::assertSame( array( (string) $package->get_provider_code() => array( 'page' => 'ran-booster-extensions' ) ), $data['provider_restore_args'] );
	}

	/** @return list<array{string, string}> */
	public static function package_list_filter_provider(): array {
		return array(
			array( 'plugin', 'Release Plugin' ),
			array( 'theme', 'Release Theme' ),
		);
	}

	#[DataProvider( 'package_list_filter_provider' )]
	public function test_package_indexes_apply_combined_normalized_filters_for_both_package_types( string $type, string $release_name ): void {
		$_GET    = array(
			's'         => ' release ',
			'provider'  => 'BB',
			'source'    => 'release_asset',
			'policy'    => 'automatic',
			'attention' => 'stale',
		);
		$branch  = $this->managed_package(
			'plugin' === $type ? 'alpha/alpha.php' : 'alpha-theme',
			'plugin' === $type ? 'Alpha Plugin' : 'Alpha Theme',
			'alpha-repository'
		);
		$release = $this->managed_package(
			'plugin' === $type ? 'release/release.php' : 'release-theme',
			$release_name,
			'release-repository',
			\RAN\PackageSource::RELEASE_ASSET,
			'bb',
			\RAN\Deployment\DeploymentPolicy::AUTOMATIC,
			'studio/release-package',
			'stable'
		);
		$other   = $this->managed_package(
			'plugin' === $type ? 'other/other.php' : 'other-theme',
			'plugin' === $type ? 'Other Plugin' : 'Other Theme',
			'other-repository',
			\RAN\PackageSource::BRANCH,
			'gh',
			\RAN\Deployment\DeploymentPolicy::AUTOMATIC
		);
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		$plugins->method( 'all_booster_plugins' )->willReturn( 'plugin' === $type ? array( $branch, $release, $other ) : array() );
		$themes->method( 'all_booster_themes' )->willReturn( 'theme' === $type ? array( $branch, $release, $other ) : array() );

		$result = $this->dashboard(
			new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ),
			plugins: $plugins,
			themes: $themes
		);
		$data   = 'plugin' === $type ? $result->get_plugins()['data'] : $result->get_themes()['data'];

		self::assertSame( 3, $data['package_list_total'] );
		self::assertSame(
			array(
				'search'    => 'release',
				'provider'  => 'bb',
				'source'    => 'release_asset',
				'policy'    => 'automatic',
				'attention' => '',
			),
			$data['package_list_state']
		);
		self::assertSame( array( 'Bitbucket', 'GitHub' ), array_column( $data['package_provider_options'], 'label' ) );
		self::assertSame( array( $release->get_identifier() ), array_map( static fn ( Package $package ): mixed => $package->get_identifier(), $data['packages'] ) );

		$_GET = array( 'attention' => 'paused' );
		$data = 'plugin' === $type ? $result->get_plugins()['data'] : $result->get_themes()['data'];
		self::assertSame( 'paused', $data['package_list_state']['attention'] );
		self::assertSame( array(), $data['packages'], 'A development site pauses nothing.' );
	}

	public function test_repeated_package_index_rendering_uses_fresh_repository_readback(): void {
		$first   = $this->managed_package( 'first/first.php', 'First Plugin', 'first-repository' );
		$second  = $this->managed_package( 'second/second.php', 'Second Plugin', 'second-repository' );
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::exactly( 2 ) )
			->method( 'all_booster_plugins' )
			->willReturnOnConsecutiveCalls( array( $first ), array( $second ) );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins );

		$initial = $dashboard->get_plugins()['data'];
		$fresh   = $dashboard->get_plugins()['data'];

		self::assertSame( array( $first ), $initial['packages'] );
		self::assertSame( array( $second ), $fresh['packages'] );
	}

	#[DataProvider( 'package_list_filter_provider' )]
	public function test_package_indexes_discard_malformed_and_unsupported_filter_values( string $type, string $release_name ): void {
		unset( $release_name );
		$_GET    = array(
			's'         => array( 'not-scalar' ),
			'provider'  => 'missing-provider',
			'source'    => 'archive',
			'policy'    => 'sometimes',
			'attention' => array( 'failed' ),
		);
		$package = $this->managed_package(
			'plugin' === $type ? 'example/example.php' : 'example-theme',
			'Example Package',
			'example-repository'
		);
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		$plugins->method( 'all_booster_plugins' )->willReturn( 'plugin' === $type ? array( $package ) : array() );
		$themes->method( 'all_booster_themes' )->willReturn( 'theme' === $type ? array( $package ) : array() );

		$dashboard = $this->dashboard(
			new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ),
			plugins: $plugins,
			themes: $themes
		);
		$data      = 'plugin' === $type ? $dashboard->get_plugins()['data'] : $dashboard->get_themes()['data'];

		self::assertSame(
			array(
				'search'    => '',
				'provider'  => '',
				'source'    => '',
				'policy'    => '',
				'attention' => '',
			),
			$data['package_list_state']
		);
		self::assertSame( array( $package ), $data['packages'] );
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_unidentified_recovery_url_never_reads_inventory_or_offers_unrelated_targets( string $type ): void {
		$GLOBALS['ran_booster_test_capabilities'][ 'update_' . $type . 's' ] = true;
		$_GET    = array( 'recovery' => '1' );
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::never() )->method( 'all_booster_plugins' );
		$plugins->expects( self::never() )->method( 'booster_plugin_from_file' );
		$themes = $this->createMock( ThemeRepository::class );
		$themes->expects( self::never() )->method( 'all_booster_themes' );
		$themes->expects( self::never() )->method( 'booster_theme_from_stylesheet' );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes );
		$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();

		self::assertSame( 'packages/recovery', $result['view'] );
		self::assertSame( 'unknown', $result['data']['recovery_state'] );
		self::assertSame( '', $result['data']['recovery_identifier'] );
		self::assertNull( $result['data']['recovery_confirmation'] );
		self::assertArrayNotHasKey( 'recovery_targets', $result['data'] );
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_healthy_direct_recovery_target_returns_to_normal_settings_without_removal_confirmation( string $type ): void {
		$GLOBALS['ran_booster_test_capabilities'][ 'update_' . $type . 's' ] = true;
		$identifier = 'plugin' === $type ? 'example/example.php' : 'example-theme';
		$_GET       = array(
			'recovery'        => '1',
			'recovery_target' => $identifier,
		);
		$package    = $this->managed_package( $identifier, 'Healthy package', 'repository-id' );
		$plugins    = $this->createMock( PluginRepository::class );
		$themes     = $this->createMock( ThemeRepository::class );
		$plugins->expects( self::never() )->method( 'all_booster_plugins' );
		$themes->expects( self::never() )->method( 'all_booster_themes' );
		$plugins->expects( 'plugin' === $type ? self::once() : self::never() )->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes->expects( 'theme' === $type ? self::once() : self::never() )->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
		$gateway = $this->createStub( PackageRemovalGateway::class );
		$gateway->method( 'installed_targets' )->willReturn( array( $identifier => 'Healthy package' ) );
		$removals  = new PackageRemovalService( $plugins, $themes, $gateway, null, $this->createStub( WordPressUpdaterLock::class ) );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes, removals: $removals );
		$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();

		self::assertSame( 'packages/recovery', $result['view'] );
		self::assertSame( 'healthy', $result['data']['recovery_state'] );
		self::assertSame( $identifier, $result['data']['recovery_identifier'] );
		self::assertNull( $result['data']['recovery_confirmation'] );
		self::assertSame( array(), $dashboard->messages );
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_missing_provider_keeps_the_ordinary_package_settings_and_its_saved_identity( string $type ): void {
		$identifier = 'plugin' === $type ? 'example/example.php' : 'example-theme';
		$_GET       = array( 'package' => $identifier );
		$package    = $this->managed_package( $identifier, 'Provider-dependent package', 'saved-provider-id', provider: 'temporarily-offline' );
		$plugins    = $this->createMock( PluginRepository::class );
		$themes     = $this->createMock( ThemeRepository::class );
		$plugins->expects( self::never() )->method( 'all_booster_plugins' );
		$themes->expects( self::never() )->method( 'all_booster_themes' );
		$plugins->expects( 'plugin' === $type ? self::once() : self::never() )->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes->expects( 'theme' === $type ? self::once() : self::never() )->method( 'booster_theme_from_stylesheet' )->willReturn( $package );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes, providers: new ProviderRegistry( array() ) );
		$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();

		self::assertSame( 'packages/edit', $result['view'] );
		self::assertSame( $package, $result['data']['package'] );
		self::assertFalse( $result['data']['package_working_copy'] );
		self::assertSame( 'temporarily-offline', $result['data']['package_provider_settings']['default_provider'] );
		self::assertFalse( $result['data']['package_provider_settings']['providers'][0]['available'] );
		self::assertSame( array(), $dashboard->messages );
	}

	#[DataProvider( 'package_storage_read_provider' )]
	public function test_invalid_storage_retains_known_detail_identity_but_never_guesses_an_inventory_target( string $type, bool $detail ): void {
		if ( $detail ) {
			$_GET['package'] = 'upstream-provider-canary';
		}
		$dashboard = $this->dashboard(
			new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ),
			plugins: new FailingDashboardPluginRepository(),
			themes: new FailingDashboardThemeRepository()
		);
		$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();

		self::assertSame( $detail ? 'packages/recovery' : 'packages/index', $result['view'] );
		if ( $detail ) {
			self::assertSame( 'upstream-provider-canary', $result['data']['recovery_identifier'] );
			self::assertSame( 'blocked', $result['data']['recovery_state'] );
			self::assertNull( $result['data']['recovery_confirmation'] );
		} else {
			self::assertSame( array(), $result['data']['packages'] );
			self::assertTrue( $result['data']['package_list_unavailable'] );
			self::assertFalse( $result['data']['management_removal_help'] ?? false );
		}
		if ( ! $detail ) {
			self::assertNotEmpty( $dashboard->messages );
			self::assertSame( 'error', $dashboard->messages[0]['type'] );
			self::assertStringNotContainsString( 'upstream-provider-canary', $dashboard->messages[0]['message'] );
		}
	}

	/** @return list<array{string, bool, bool}> */
	public static function package_recovery_review_provider(): array {
		$cases = array();
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( false, true ) as $detail ) {
				foreach ( array( false, true ) as $blocked ) {
					$cases[] = array( $type, $detail, $blocked );
				}
			}
		}
		return $cases;
	}

	#[DataProvider( 'package_recovery_review_provider' )]
	public function test_invalid_saved_settings_keep_exact_target_and_verify_eligibility_before_confirmation( string $type, bool $detail, bool $blocked ): void {
		$GLOBALS['ran_booster_test_capabilities'][ 'update_' . $type . 's' ] = true;
		$identifier = 'plugin' === $type ? 'example/example.php' : 'example-theme';
		$_GET       = $detail ? array( 'package' => $identifier ) : array(
			'recovery'        => '1',
			'recovery_target' => $identifier,
		);
		$plugins    = $this->createMock( PluginRepository::class );
		$themes     = $this->createMock( ThemeRepository::class );
		$plugins->expects( self::never() )->method( 'all_booster_plugins' );
		$themes->expects( self::never() )->method( 'all_booster_themes' );
		$plugins->expects( self::never() )->method( 'recover_unlink' );
		$themes->expects( self::never() )->method( 'recover_unlink' );
		$plugins->expects( 'plugin' === $type ? self::once() : self::never() )->method( 'booster_plugin_from_file' )->with( $identifier )->willThrowException( new \InvalidArgumentException( 'The managed package source revision is invalid.' ) );
		$themes->expects( 'theme' === $type ? self::once() : self::never() )->method( 'booster_theme_from_stylesheet' )->with( $identifier )->willThrowException( new \InvalidArgumentException( 'The managed package source revision is invalid.' ) );
		$record     = array(
			'id'             => '42',
			'package'        => $identifier,
			'type'           => 'plugin' === $type ? 1 : 2,
			'adoption_token' => 'lifetime-token',
			'source'         => 'branch',
			'digest'         => 'record-digest',
		);
		$repository = 'plugin' === $type ? $plugins : $themes;
		$repository->expects( self::once() )->method( 'recovery_record' )->with( $identifier )->willReturn( $record );
		$gateway = $this->createMock( PackageRemovalGateway::class );
		$gateway->method( 'installed_targets' )->with( $type )->willReturn(
			array(
				$identifier           => 'Installed package',
				'unrelated/other.php' => 'Unrelated installed package',
			)
		);
		$gateway->expects( self::once() )->method( 'installed_fingerprint' )->with( $type, $identifier )->willReturn( 'installed-digest' );
		$attempt_database = new AttemptRepositoryDatabase();
		if ( $blocked ) {
			$attempt                 = DashboardActivityWpdb::attempt( 1, 'running' );
			$attempt['package_type'] = $type;
			$attempt['outcome_code'] = null;
			$attempt['finished_at']  = null;
			$attempt_database->rows  = array( $attempt );
		}
		$attempts = new DeploymentAttemptRepository( $attempt_database, 'wp_ran_booster_attempts', database_lifecycle: $this->createStub( Database::class ) );
		$lock     = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::never() )->method( 'acquire' );
		$removals  = new PackageRemovalService( $plugins, $themes, $gateway, $attempts, $lock );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes, removals: $removals );
		$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();

		self::assertSame( 'packages/recovery', $result['view'] );
		self::assertSame( $blocked ? 'blocked' : 'damaged', $result['data']['recovery_state'] );
		self::assertSame( $identifier, $result['data']['recovery_identifier'] );
		self::assertSame( 'Installed package', $result['data']['recovery_name'] );
		self::assertStringContainsString( 'revision', $result['data']['recovery_reason'] );
		if ( $blocked ) {
			self::assertNull( $result['data']['recovery_confirmation'] );
			self::assertStringContainsString( 'unresolved deployment work', $result['data']['recovery_blocker'] );
		} else {
			self::assertSame( $record + array( 'installed_digest' => 'installed-digest' ), $result['data']['recovery_confirmation'] );
			self::assertNull( $result['data']['recovery_blocker'] );
		}
		self::assertArrayNotHasKey( 'recovery_targets', $result['data'] );
		self::assertNotEmpty( array_filter( $attempt_database->queries, static fn ( string $query ): bool => str_contains( $query, "state IN ('queued','running')" ) ) );
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_unregistered_managed_package_routes_to_recovery_and_indexes_unavailable_callout( string $type ): void {
		$GLOBALS['ran_booster_test_capabilities'][ 'update_' . $type . 's' ] = true;
		$identifier = 'plugin' === $type ? 'broken-plugin/broken-plugin.php' : 'broken-theme';
		$slug       = 'plugin' === $type ? 'broken-plugin' : 'broken-theme';
		$record     = array(
			'id'             => '42',
			'package'        => $identifier,
			'type'           => 'plugin' === $type ? 1 : 2,
			'adoption_token' => 'gh:repo-42:11111111-1111-4111-8111-111111111111',
			'source'         => 'release_asset',
			'digest'         => str_repeat( 'a', 64 ),
		);

		// 1. Package index projects unavailable_packages alongside strictly healthy rows.
		$_GET    = array();
		$plugins = $this->createMock( PluginRepository::class );
		$themes  = $this->createMock( ThemeRepository::class );
		$repo    = 'plugin' === $type ? $plugins : $themes;
		$repo->method( 'plugin' === $type ? 'all_booster_plugins' : 'all_booster_themes' )->willReturn( array() );
		$repo->method( 'unavailable_managed_records' )->willReturn(
			array(
				array(
					'identifier' => $identifier,
					'repository' => 'org/broken',
					'provider'   => 'gh',
					'source'     => 'release_asset',
				),
			)
		);
		$index_result = ( 'plugin' === $type
			? $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes )->get_plugins()
			: $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes )->get_themes() );
		self::assertSame( 'packages/index', $index_result['view'] );
		self::assertSame( array(), $index_result['data']['packages'] );
		self::assertCount( 1, $index_result['data']['unavailable_packages'] );
		self::assertSame( $identifier, $index_result['data']['unavailable_packages'][0]['identifier'] );

		// 2. Direct ?package=<id> and ?recovery=1&recovery_target=<id> route unregistered rows to recovery.php.
		foreach ( array(
			array( 'package' => $identifier ),
			array(
				'recovery'        => '1',
				'recovery_target' => $identifier,
			),
		) as $query ) {
			foreach ( array( true, false ) as $folder_absent ) {
				$_GET    = $query;
				$plugins = $this->createMock( PluginRepository::class );
				$themes  = $this->createMock( ThemeRepository::class );
				$repo    = 'plugin' === $type ? $plugins : $themes;
				$repo->expects( self::once() )->method( 'plugin' === $type ? 'booster_plugin_from_file' : 'booster_theme_from_stylesheet' )
					->with( $identifier )
					->willThrowException( 'plugin' === $type ? new PluginNotFound( 'Missing.' ) : new ThemeNotFound( 'Missing.' ) );
				$repo->expects( self::once() )->method( 'has_management_record' )->with( $identifier )->willReturn( true );
				$repo->expects( self::once() )->method( 'recovery_record' )->with( $identifier )->willReturn( $record );
				$gateway = $this->createMock( PackageRemovalGateway::class );
				$gateway->method( 'installed_targets' )->with( $type )->willReturn( array() );
				$gateway->method( 'deletion_postcondition' )->with( $type, $identifier, true )->willReturn( static fn (): bool => $folder_absent );
				$attempts  = new DeploymentAttemptRepository( new AttemptRepositoryDatabase(), 'wp_ran_booster_attempts', database_lifecycle: $this->createStub( Database::class ) );
				$removals  = new PackageRemovalService( $plugins, $themes, $gateway, $attempts, $this->createStub( WordPressUpdaterLock::class ) );
				$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes, removals: $removals );
				$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();

				self::assertSame( 'packages/recovery', $result['view'] );
				self::assertSame( 'unregistered', $result['data']['recovery_state'] );
				self::assertSame( $identifier, $result['data']['recovery_identifier'] );
				self::assertSame( $slug, $result['data']['recovery_name'] );
				self::assertSame( $record + array( 'folder_absent' => $folder_absent ), $result['data']['recovery_confirmation'] );
				self::assertNull( $result['data']['recovery_blocker'] );
			}
		}
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_signed_unregistered_unlink_notices_use_distinct_absent_and_on_disk_copy( string $type ): void {
		$identifier = 'plugin' === $type ? 'broken-plugin/broken-plugin.php' : 'broken-theme';
		$slug       = 'plugin' === $type ? 'broken-plugin' : 'broken-theme';
		foreach ( array(
			'unlink-absent'  => array(
				'success',
				'package_unlink_absent',
				'Booster stopped managing ' . $slug . '. You can install it again.',
			),
			'unlink-on-disk' => array(
				'warning',
				'package_unlink_on_disk',
				'Booster stopped managing ' . $slug . ' without deleting files. Remove its folder from disk before reinstalling.',
			),
		) as $operation => list( $expected_type, $expected_feedback, $expected_message ) ) {
			$_GET      = array(
				'ran_booster_result'        => $operation,
				'ran_booster_package'       => $identifier,
				'_ran_booster_notice_nonce' => wp_create_nonce( 'ran-booster-package-success|' . $type . '|' . $operation . '|' . $identifier ),
			);
			$dashboard = $this->dashboard( $this->throwing_secrets() );
			$notice    = ( new \RAN\Admin\PackageAdminController() )->add_success_notice( $dashboard, $type );

			self::assertSame(
				array(
					'operation'  => $operation,
					'identifier' => $identifier,
				),
				$notice
			);
			self::assertCount( 1, $dashboard->messages );
			self::assertSame( $expected_type, $dashboard->messages[0]['type'] );
			self::assertSame( $expected_feedback, $dashboard->messages[0]['feedback'] );
			self::assertSame( $expected_message, $dashboard->messages[0]['message'] );
			self::assertArrayNotHasKey( 'saved_package', $dashboard->messages[0] );

			$_GET['_ran_booster_notice_nonce'] = 'forged';
			$forged_dashboard                  = $this->dashboard( $this->throwing_secrets() );
			self::assertNull( ( new \RAN\Admin\PackageAdminController() )->add_success_notice( $forged_dashboard, $type ) );
			self::assertSame( array(), $forged_dashboard->messages );
		}
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_malformed_package_navigation_keeps_ahealthy_list_without_management_removal_help( string $type ): void {
		foreach ( array( '', array( 'corrupt' ), str_repeat( 'x', 256 ) ) as $identifier ) {
			$_GET    = array( 'package' => $identifier );
			$plugins = $this->createMock( PluginRepository::class );
			$themes  = $this->createMock( ThemeRepository::class );
			$plugins->expects( self::never() )->method( 'booster_plugin_from_file' );
			$themes->expects( self::never() )->method( 'booster_theme_from_stylesheet' );
			$plugins->expects( 'plugin' === $type ? self::once() : self::never() )->method( 'all_booster_plugins' )->willReturn( array() );
			$themes->expects( 'theme' === $type ? self::once() : self::never() )->method( 'all_booster_themes' )->willReturn( array() );
			$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes );
			$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();

			self::assertSame( 'packages/index', $result['view'] );
			self::assertSame( array(), $dashboard->messages );
			self::assertArrayNotHasKey( 'management_removal_help', $result['data'] );
			self::assertArrayNotHasKey( 'package_list_unavailable', $result['data'] );
			$package_view      = $result['data']['package_view'];
			$packages          = $result['data']['packages'];
			$package_providers = $result['data']['package_providers'];
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/index.php';
			$html = (string) ob_get_clean();
			self::assertStringNotContainsString( 'recovery=1', $html );
			self::assertStringNotContainsString( 'Review management removal', $html );
		}
	}

	#[DataProvider( 'package_storage_read_provider' )]
	public function test_presentation_validation_failure_is_not_diagnosed_as_unreadable_saved_package_settings( string $type, bool $detail ): void {
		$_GET    = $detail ? array( 'package' => 'example' ) : array();
		$package = $this->managed_package( 'example', 'Example package', 'repository-id' );
		$plugins = $this->createMock( PluginRepository::class );
		$themes  = $this->createMock( ThemeRepository::class );
		$plugins->expects( 'plugin' === $type ? self::once() : self::never() )
			->method( $detail ? 'booster_plugin_from_file' : 'all_booster_plugins' )->willReturn( $detail ? $package : array( $package ) );
		$themes->expects( 'theme' === $type ? self::once() : self::never() )
			->method( $detail ? 'booster_theme_from_stylesheet' : 'all_booster_themes' )->willReturn( $detail ? $package : array( $package ) );
		$failure = new \InvalidArgumentException( 'Presentation-only validation failure.' );
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::once() )->method( 'credential_profiles' )->willThrowException( $failure );
		$dashboard = $this->dashboard( $secrets, plugins: $plugins, themes: $themes, provider_credentials: true );

		try {
			'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();
			self::fail( 'Presentation validation must not become a saved-settings failure.' );
		} catch ( \InvalidArgumentException $actual ) {
			self::assertSame( $failure, $actual );
			self::assertSame( array(), $dashboard->messages );
		}
	}

	#[DataProvider( 'package_storage_read_provider' )]
	public function test_general_storage_failure_never_offers_management_removal( string $type, bool $detail ): void {
		foreach ( array( PackageStorageFailure::query_failed(), PackageStorageFailure::unsupported_database(), PackageStorageFailure::duplicate_package_rows() ) as $failure ) {
			$_GET    = $detail ? array( 'package' => 'corrupt' ) : array();
			$plugins = $this->createMock( PluginRepository::class );
			$themes  = $this->createMock( ThemeRepository::class );
			$plugins->expects( 'plugin' === $type ? self::once() : self::never() )->method( $detail ? 'booster_plugin_from_file' : 'all_booster_plugins' )->willThrowException( $failure );
			$themes->expects( 'theme' === $type ? self::once() : self::never() )->method( $detail ? 'booster_theme_from_stylesheet' : 'all_booster_themes' )->willThrowException( $failure );
			$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes );
			$result    = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();

			self::assertSame( $detail ? 'packages/recovery' : 'packages/index', $result['view'] );
			if ( $detail ) {
				self::assertSame( 'blocked', $result['data']['recovery_state'] );
				self::assertSame( 'corrupt', $result['data']['recovery_identifier'] );
				self::assertNull( $result['data']['recovery_confirmation'] );
			} else {
				self::assertSame( array(), $result['data']['packages'] );
				self::assertFalse( $result['data']['management_removal_help'] ?? false );
				self::assertTrue( $result['data']['package_list_unavailable'] );
			}
			if ( ! $detail ) {
				self::assertNotEmpty( $dashboard->messages );
			}
		}
	}

	public function test_create_and_edit_pages_receive_only_the_credential_choices_the_user_can_save(): void {
		$package = $this->managed_package( 'example/example.php', 'Example Package', 'example-repository', credential_id: 'saved' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$incompatible = new class() {
			public string $last_error = '';

			public function db_server_info(): string {
				return 'PostgreSQL 17.5';
			}
		};
		$secrets      = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn(
			array(
				'saved' => array(
					'id'            => 'saved',
					'label'         => 'Saved credential',
					'kind'          => 'api-key',
					'configuration' => array(),
					'source'        => 'file',
					'configured'    => true,
				),
				'other' => array(
					'id'            => 'other',
					'label'         => 'Other credential',
					'kind'          => 'api-key',
					'configuration' => array(),
					'source'        => 'file',
					'configured'    => true,
				),
			)
		);
		$secrets->method( 'webhook_profiles' )->willReturn( array() );
		foreach ( array( true, false ) as $authority ) {
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => $authority,
			);
			try {
				$dashboard = $this->dashboard( $secrets, plugins: $plugins, database: new ReadyDashboardDatabase(), provider_credentials: true );
				$_GET      = array();
				$create    = $dashboard->get_plugins_create()['data'];
				$_GET      = array( 'package' => 'example/example.php' );
				$edit      = $dashboard->get_plugins()['data'];
				$_GET      = array();
				$disabled  = $this->dashboard( $secrets, database: new Database( $incompatible ), provider_credentials: true )->get_plugins_create()['data'];
			} finally {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			}

			foreach ( array(
				'create'   => $create,
				'edit'     => $edit,
				'disabled' => $disabled,
			) as $page => $data ) {
				$urls = array_column( $data['package_provider_settings']['providers'], 'credentials_url' );
				self::assertNotSame( array(), $urls, $page );
				self::assertSame( ! $authority, array( '' ) === array_unique( $urls ), $page . ( $authority ? ' with authority' : ' package-only' ) );
			}
			$profile_ids = static fn ( array $data ): array => array_map( static fn ( array $provider ): array => array_column( $provider['credential_profiles'], 'id' ), $data['package_provider_settings']['providers'] );
			self::assertSame( $authority ? array( array( 'saved', 'other' ), array( 'saved', 'other' ) ) : array( array(), array() ), $profile_ids( $create ) );
			self::assertSame( $authority ? array( array( 'saved', 'other' ), array( 'saved', 'other' ) ) : array( array( 'saved' ), array() ), $profile_ids( $edit ) );
		}
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_incompatible_database_renders_adisabled_create_screen( string $type ): void {
		$connection = new class() {
			public string $last_error = '';

			public function db_server_info(): string {
				return 'PostgreSQL 17.5';
			}
		};
		$dashboard  = $this->dashboard(
			new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ),
			database: new Database( $connection )
		);

		$result = 'plugin' === $type ? $dashboard->get_plugins_create() : $dashboard->get_themes_create();

		self::assertSame( 'packages/create', $result['view'] );
		self::assertFalse( $result['data']['package_mutation_available'] );
		self::assertFalse( $result['data']['open_repository_picker'] );
		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'ran_booster_storage_database_unsupported', $dashboard->messages[0]['code'] );
	}

	/** @return list<array{string}> */
	public static function package_type_provider(): array {
		return array(
			array( 'plugin' ),
			array( 'theme' ),
		);
	}

	public function test_bulk_package_redirect_preserves_only_normalized_list_filters(): void {
		$_GET = array(
			's'         => ' release ',
			'provider'  => 'BB',
			'source'    => 'release_asset',
			'policy'    => 'automatic',
			'attention' => 'Failed',
			'unsafe'    => '<script>',
		);

		$url = $this->dashboard( $this->throwing_secrets() )->bulk_package_redirect(
			'theme',
			BulkPackageResult::policy(
				BulkPackageAction::POLICY_AUTOMATIC,
				array(
					'selected'  => 1,
					'changed'   => 1,
					'unchanged' => 0,
				)
			)
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Focused redirect-query assertion.
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );

		self::assertSame( 'ran-booster-themes', $query['page'] );
		self::assertSame( 'release', $query['s'] );
		self::assertSame( 'bb', $query['provider'] );
		self::assertSame( 'release_asset', $query['source'] );
		self::assertSame( 'automatic', $query['policy'] );
		self::assertSame( 'failed', $query['attention'] );
		self::assertArrayNotHasKey( 'unsafe', $query );
		self::assertArrayHasKey( '_ran_booster_bulk_notice_nonce', $query );
	}

	public function test_bulk_package_redirect_rejects_aplugin_activation_result_for_the_theme_list(): void {
		$this->expectException( \LogicException::class );

		$this->dashboard( $this->throwing_secrets() )->bulk_package_redirect(
			'theme',
			BulkPackageResult::plugin_activation(
				BulkPackageAction::ACTIVATE_PLUGINS,
				1,
				1,
				0,
				array()
			)
		);
	}

	public function test_signed_bulk_queue_notice_reports_partial_success_and_unavailable_runner(): void {
		$dashboard = $this->dashboard( $this->throwing_secrets() );
		$url       = $dashboard->bulk_package_redirect(
			'plugin',
			BulkPackageResult::queue(
				selected: 4,
				queued: 2,
				skipped_by_reason: array(
					'busy'     => 1,
					'disabled' => 1,
				),
				runner_status: 'unavailable'
			)
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The test reconstructs the signed redirect query.
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $_GET );

		$dashboard->get_plugins();

		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'warning', $dashboard->messages[0]['type'] );
		self::assertStringContainsString( 'Queued 2 plugins', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'branch reinstall', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'already queued, running, or needs attention: 1', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'deployment disabled: 1', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'could not schedule the deployment runner', $dashboard->messages[0]['message'] );
		self::assertSame( 'bulk_update_queue', $dashboard->messages[0]['code'] );
		self::assertArrayNotHasKey( 'feedback', $dashboard->messages[0] );
		self::assertSame( 2, $dashboard->messages[0]['queued_updates'] );
		self::assertSame( 2, $dashboard->messages[0]['skipped_updates'] );
	}

	public function test_signed_bulk_queue_notice_reports_when_every_selection_was_skipped(): void {
		$dashboard = $this->dashboard( $this->throwing_secrets() );
		$url       = $dashboard->bulk_package_redirect(
			'plugin',
			BulkPackageResult::queue(
				2,
				0,
				array( 'disabled' => 2 ),
				'not_required'
			)
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The test reconstructs the signed redirect query.
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $_GET );

		$dashboard->get_plugins();

		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'warning', $dashboard->messages[0]['type'] );
		self::assertStringContainsString( 'Queued 0 plugins', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'Skipped: 2', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'deployment disabled: 2', $dashboard->messages[0]['message'] );
		self::assertStringNotContainsString( 'could not schedule the deployment runner', $dashboard->messages[0]['message'] );
	}

	public function test_signed_bulk_policy_notice_reports_changed_and_unchanged_counts(): void {
		$dashboard = $this->dashboard( $this->throwing_secrets() );
		$url       = $dashboard->bulk_package_redirect(
			'theme',
			BulkPackageResult::policy(
				BulkPackageAction::POLICY_MANUAL,
				array(
					'selected'  => 3,
					'changed'   => 2,
					'unchanged' => 1,
				)
			)
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The test reconstructs the signed redirect query.
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $_GET );

		$dashboard->get_themes();

		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'success', $dashboard->messages[0]['type'] );
		self::assertSame(
			'Changed 2 themes to Manual. Already in that state: 1.',
			$dashboard->messages[0]['message']
		);
		self::assertSame( 'bulk_policy', $dashboard->messages[0]['feedback'] );
	}

	public function test_signed_bulk_policy_notice_reports_skipped_unavailable_providers_as_a_warning(): void {
		$dashboard = $this->dashboard( $this->throwing_secrets() );
		$url       = $dashboard->bulk_package_redirect(
			'theme',
			BulkPackageResult::policy(
				BulkPackageAction::POLICY_MANUAL,
				array(
					'selected'  => 2,
					'changed'   => 1,
					'unchanged' => 1,
				),
				array(
					'provider_unavailable' => 1,
				)
			)
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The test reconstructs the signed redirect query.
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $_GET );

		$dashboard->get_themes();

		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'warning', $dashboard->messages[0]['type'] );
		self::assertSame(
			'Changed 1 themes to Manual. Already in that state: 1. Skipped: 1. Git provider unavailable: 1.',
			$dashboard->messages[0]['message']
		);
		self::assertSame( 'bulk_policy', $dashboard->messages[0]['feedback'] );
		self::assertSame( 'bulk_policy', $dashboard->messages[0]['code'] );
	}

	public function test_signed_bulk_error_is_an_inline_record_with_a_feedback_pointer_code(): void {
		$dashboard = $this->dashboard( $this->throwing_secrets() );
		$url       = $dashboard->bulk_package_redirect( 'plugin', BulkPackageResult::error( BulkPackageAction::QUEUE_UPDATE, 2, 'stale' ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The test reconstructs the signed redirect query.
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $_GET );

		$dashboard->get_plugins();

		self::assertSame( 'error', $dashboard->messages[0]['type'] );
		self::assertSame( 'bulk_error', $dashboard->messages[0]['feedback'] );
	}

	public function test_signed_bulk_activation_notice_reports_partial_word_press_state_change(): void {
		$dashboard = $this->dashboard( $this->throwing_secrets() );
		$url       = $dashboard->bulk_package_redirect(
			'plugin',
			BulkPackageResult::plugin_activation(
				BulkPackageAction::DEACTIVATE_PLUGINS,
				4,
				1,
				1,
				array(
					'deactivation_failed' => 1,
					'self_deactivation'   => 1,
				)
			)
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The test reconstructs the signed redirect query.
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $_GET );

		$dashboard->get_plugins();

		self::assertCount( 1, $dashboard->messages );
		self::assertSame( 'warning', $dashboard->messages[0]['type'] );
		self::assertStringContainsString( 'Changed 1 plugins to Inactive in WordPress', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'Already in that state: 1', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'deactivation failed: 1', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'Booster cannot disable itself: 1', $dashboard->messages[0]['message'] );
		self::assertSame( 'bulk_plugin_state', $dashboard->messages[0]['feedback'] );
	}

	public function test_tampered_bulk_notice_is_ignored(): void {
		$dashboard = $this->dashboard( $this->throwing_secrets() );
		$url       = $dashboard->bulk_package_redirect(
			'plugin',
			BulkPackageResult::queue( 1, 1, array(), 'scheduled' )
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The test reconstructs the signed redirect query.
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $_GET );

		$_GET['ran_booster_bulk_queued'] = '20';

		$dashboard->get_plugins();

		self::assertSame( array(), $dashboard->messages );
	}

	public function test_bulk_notice_signature_cannot_be_replayed_across_package_types(): void {
		$dashboard = $this->dashboard( $this->throwing_secrets() );
		$url       = $dashboard->bulk_package_redirect(
			'plugin',
			BulkPackageResult::queue( 1, 1, array(), 'scheduled' )
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The test reconstructs the signed redirect query and deliberately presents it to the other package type.
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $_GET );

		$dashboard->get_themes();

		self::assertSame( array(), $dashboard->messages );
	}

	public function test_forged_bulk_notice_marker_is_ignored(): void {
		$dashboard = $this->dashboard( $this->throwing_secrets() );
		$url       = $dashboard->bulk_package_redirect(
			'plugin',
			BulkPackageResult::queue( 1, 1, array(), 'scheduled' )
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The test deliberately replaces the signed redirect marker.
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $_GET );

		$_GET['_ran_booster_bulk_notice_nonce'] = 'forged';

		$dashboard->get_plugins();

		self::assertSame( array(), $dashboard->messages );
	}

	public function test_package_overview_reads_branch_activity_only(): void {
		$database       = new DashboardActivityWpdb();
		$database->rows = array( DashboardActivityWpdb::attempt( 1, 'succeeded' ) );
		$attempts       = $this->deployment_attempts( $database );
		$branch         = $this->managed_package( 'plugin/branch.php', 'Branch Plugin', 'branch-repository' );
		$release        = $this->managed_package(
			'plugin/release.php',
			'Release Plugin',
			'release-repository',
			\RAN\PackageSource::RELEASE_ASSET
		);

		$activity = ( new DeploymentAdminPresenter( attempts: $attempts ) )->package_activity( array( $branch, $release ), 'plugin' );

		self::assertFalse( $activity['unavailable'] );
		self::assertArrayHasKey( 'plugin/branch.php', $activity['items'] );
		self::assertArrayNotHasKey( 'plugin/release.php', $activity['items'] );
	}

	/**
	 * @param list<mixed> $reads Scripted activity reads in the order the presenter issues them.
	 * @return array{0: array<string, mixed>, 1: list<string>}
	 */
	private function release_check_activity( array $reads, \RAN\Deployment\DeploymentPolicy $policy = \RAN\Deployment\DeploymentPolicy::DISABLED ): array {
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
		require_once __DIR__ . '/../Activity/ActivityConnection.php';
		$GLOBALS['ran_booster_activity_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ]     = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		$GLOBALS['ran_booster_storage_test_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ] = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		$connection               = new \RAN\Tests\Activity\ActivityConnection();
		$connection->read_results = $reads;
		$package                  = $this->managed_package( 'example/example.php', 'Example Plugin', 'repository-1', \RAN\PackageSource::RELEASE_ASSET, policy: $policy );
		$presenter                = new DeploymentAdminPresenter( attempts: $this->deployment_attempts( new DashboardActivityWpdb() ), activity_store: new \RAN\Activity\ActivityStore( $connection ) );
		$activity                 = $presenter->package_activity( array( $package ), 'plugin' );

		return array( $activity['items']['example/example.php']['check'] ?? array(), $connection->queries );
	}

	public function test_a_release_check_from_an_earlier_settings_revision_is_kept_beside_an_empty_exact_summary(): void {
		$earlier = (object) array(
			'id'      => '7',
			'status'  => 'succeeded',
			'sort_at' => '2026-07-20 10:00:00',
		);
		// Exact summary: latest and observation are empty; the cross-revision reads then find the earlier row.
		[ $check, $queries ] = $this->release_check_activity( array( array(), array(), array( $earlier ), array( $earlier ) ) );

		self::assertTrue( $check['available'] );
		self::assertNull( $check['latest'], 'The exact-context summary stays empty after the settings change.' );
		self::assertSame( '2026-07-20 10:00:00', $check['earlier']['sort_at'] ?? null );
		self::assertSame( '2026-07-20 10:00:00', $check['earlier_observation']['sort_at'] ?? null );
		self::assertCount( 4, $queries );
		self::assertStringContainsString( 'context_key', $queries[0] );
		self::assertStringContainsString( "effect <> 'none'", $queries[2] );
		self::assertStringNotContainsString( 'context', $queries[2], 'The cross-revision read ignores the settings context.' );
		self::assertStringNotContainsString( 'context', $queries[3], 'Only the passive fallback ignores the settings context.' );
	}

	public function test_an_enabled_release_package_never_reads_across_settings_revisions(): void {
		[ $check, $queries ] = $this->release_check_activity( array( array(), array(), array() ), \RAN\Deployment\DeploymentPolicy::MANUAL );

		self::assertArrayNotHasKey( 'earlier_observation', $check );
		self::assertCount( 3, $queries );
		self::assertStringNotContainsString( 'context', $queries[2], 'The third read is the ordinary fallback, not an established cross-revision read.' );
		self::assertStringNotContainsString( "effect <> 'none'", $queries[2] );
	}

	public function test_a_real_settings_revision_bump_keeps_the_established_release_observation(): void {
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
		require_once __DIR__ . '/../Activity/ActivityConnection.php';
		$GLOBALS['ran_booster_activity_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ]     = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		$GLOBALS['ran_booster_storage_test_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ] = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		$package = \RAN\Plugin::from_wp_array(
			'example/example.php',
			array(
				'Name'        => 'Example',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Example',
				'AuthorName'  => '',
			)
		);
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repository-1', 'main' ) );
		$package->set_adoption_token( 'gh:repository-1:11111111-1111-4111-8111-111111111111' );
		$package->set_source( \RAN\PackageSource::RELEASE_ASSET, 1 );
		$package->set_deployment_policy( \RAN\Deployment\DeploymentPolicy::DISABLED );
		$evidence = new \RAN\Admin\RepositoryBranchCheckEvidenceStore();
		$before   = $evidence->activity_context( 'plugin', $package, 'release.check' )['context'];

		// Saving settings advances the source revision, which is part of the Activity context.
		$package->set_source( \RAN\PackageSource::RELEASE_ASSET, 2 );
		$after = $evidence->activity_context( 'plugin', $package, 'release.check' )['context'];
		self::assertNotSame( $before, $after );

		$observed                 = (object) array(
			'id'      => '7',
			'status'  => 'succeeded',
			'sort_at' => '2026-07-20 10:00:00',
			'facts'   => '{"relationship":"newer","candidate_version":"1.2.0"}',
		);
		$connection               = new \RAN\Tests\Activity\ActivityConnection();
		$connection->read_results = array( array(), array(), array( $observed ), array( $observed ) );
		$presenter                = new DeploymentAdminPresenter( attempts: $this->deployment_attempts( new DashboardActivityWpdb() ), activity_store: new \RAN\Activity\ActivityStore( $connection ) );
		$check                    = $presenter->package_activity( array( $package ), 'plugin' )['items']['example/example.php']['check'] ?? array();

		self::assertContains( $after, $connection->prepared[0]['args'], 'The exact summary reads the new revision context.' );
		self::assertNull( $check['observation'] ?? null );
		self::assertSame(
			array(
				'version' => '1.2.0',
				'at'      => '2026-07-20 10:00:00',
			),
			\RAN\Admin\PastReleaseObservation::from_record( (array) ( $check['earlier_observation'] ?? null ) )
		);
	}

	public function test_an_unchanged_release_check_context_is_current_and_never_reads_the_fallback(): void {
		$current             = (object) array(
			'id'      => '8',
			'status'  => 'succeeded',
			'sort_at' => '2026-07-21 10:00:00',
		);
		[ $check, $queries ] = $this->release_check_activity( array( array( $current ), array( $current ) ) );

		self::assertTrue( $check['available'] );
		self::assertSame( '2026-07-21 10:00:00', $check['latest']['sort_at'] ?? null );
		self::assertArrayNotHasKey( 'earlier', $check );
		self::assertArrayNotHasKey( 'earlier_observation', $check );
		self::assertCount( 2, $queries );
	}

	public function test_a_failed_fallback_read_is_unavailable_not_an_empty_history(): void {
		[ $check ] = $this->release_check_activity( array( array(), array(), array(), false ) );

		self::assertFalse( $check['available'] );
		self::assertArrayNotHasKey( 'earlier', $check );
	}

	public function test_short_deployment_history_does_not_offer_an_older_page(): void {
		$database       = new DashboardActivityWpdb();
		$database->rows = array_map( static fn ( int $id ): array => DashboardActivityWpdb::attempt( $id, 'succeeded' ), range( 1, 9 ) );
		$_GET           = array(
			'tab'   => 'troubleshooting',
			'panel' => 'activity',
		);

		$data = $this->dashboard(
			$this->throwing_secrets(),
			null,
			null,
			$this->deployment_attempts( $database )
		)->get_index()['data']['deployment_activity'];

		self::assertSame( array(), $data['items'] );
		self::assertNull( $data['next_cursor'] );
		self::assertFalse( $data['has_cursor'] );
	}

	public function test_deployment_activity_provides_exact_managed_package_settings_urls(): void {
		$database       = new DashboardActivityWpdb();
		$database->rows = array( DashboardActivityWpdb::attempt( 1, 'failed' ) );
		$plugins        = $this->createStub( PluginRepository::class );
		$themes         = $this->createStub( ThemeRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				'plugin/example.php' => $this->managed_package( 'plugin/example.php', 'Example Plugin', 'repository-1' ),
			)
		);
		$themes->method( 'all_deployment_themes' )->willReturn(
			array(
				'example-theme' => $this->managed_package( 'example-theme', 'Example Theme', 'repository-2' ),
			)
		);
		$_GET = array(
			'tab'   => 'troubleshooting',
			'panel' => 'activity',
		);

		$data = $this->dashboard(
			$this->throwing_secrets(),
			null,
			null,
			$this->deployment_attempts( $database ),
			$plugins,
			$themes
		)->get_index()['data']['deployment_activity'];

		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php',
			$this->canonical_query_url( $data['package_settings_urls']['plugin']['example'] )
		);
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=example-theme',
			$data['package_settings_urls']['theme']['example']
		);
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php',
			$this->canonical_query_url( $data['package_settings_urls']['plugin']['plugin/example.php'] )
		);
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=example-theme',
			$data['package_settings_urls']['theme']['example-theme']
		);
		self::assertSame( 'Example Plugin', $data['package_display_names']['plugin']['plugin/example.php'] );
		self::assertSame( 'Example Plugin', $data['package_display_names']['plugin']['example'] );
		self::assertSame( 'Example Theme', $data['package_display_names']['theme']['example-theme'] );
	}

	public function test_activity_release_check_subjects_link_managed_packages_and_fall_back_for_unmanaged_packages(): void {
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
		$GLOBALS['ran_booster_activity_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ] = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		$database                = new DashboardActivityWpdb();
		$database->activity_rows = array(
			array(
				'id'               => 10,
				'sort_at'          => '2026-10-12 18:00:00',
				'provider'         => 'gh',
				'subject_type'     => 'plugin',
				'subject_identity' => 'ran-booster-github-example/ran-booster-github-example.php',
				'status'           => 'succeeded',
				'operation'        => 'release.check',
				'provenance'       => 'core',
				'correlation'      => str_repeat( 'a', 32 ),
			),
			array(
				'id'               => 9,
				'sort_at'          => '2026-10-12 17:59:00',
				'provider'         => 'gh',
				'subject_type'     => 'theme',
				'subject_identity' => 'example-theme',
				'status'           => 'succeeded',
				'operation'        => 'release.check',
				'provenance'       => 'core',
				'correlation'      => str_repeat( 'b', 32 ),
			),
			array(
				'id'               => 8,
				'sort_at'          => '2026-10-12 17:58:00',
				'provider'         => 'gh',
				'subject_type'     => 'plugin',
				'subject_identity' => 'removed-plugin/removed-plugin.php',
				'status'           => 'succeeded',
				'operation'        => 'release.check',
				'provenance'       => 'core',
				'correlation'      => str_repeat( 'c', 32 ),
			),
			array(
				'id'               => 7,
				'sort_at'          => '2026-10-12 17:57:00',
				'provider'         => 'gh',
				'subject_type'     => 'plugin',
				'subject_identity' => 'ran-booster/ran-booster.php',
				'status'           => 'succeeded',
				'operation'        => 'release.check',
				'provenance'       => 'core',
				'correlation'      => str_repeat( 'd', 32 ),
			),
		);
		$plugins                 = $this->createStub( PluginRepository::class );
		$themes                  = $this->createStub( ThemeRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				'ran-booster-github-example/ran-booster-github-example.php' => $this->managed_package( 'ran-booster-github-example/ran-booster-github-example.php', 'RAN Booster GitHub Example', 'repository-1' ),
			)
		);
		$themes->method( 'all_deployment_themes' )->willReturn(
			array(
				'example-theme' => $this->managed_package( 'example-theme', 'Example Theme', 'repository-2' ),
			)
		);
		$_GET = array();

		$presenter            = new DeploymentAdminPresenter( attempts: $this->deployment_attempts( $database ), plugins: $plugins, themes: $themes, activity_store: new \RAN\Activity\ActivityStore( $database, 'wp_ran_booster_activity' ) );
		$deployment_activity  = $presenter->activity( array( 'gh' => 'GitHub' ) );
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=ran-booster-github-example%2Fran-booster-github-example.php',
			$this->canonical_query_url( $deployment_activity['package_settings_urls']['plugin']['ran-booster-github-example/ran-booster-github-example.php'] )
		);
		self::assertStringContainsString( '>Plugin: RAN Booster GitHub Example</a>', $html );
		self::assertMatchesRegularExpression( '#<td class="ran-booster-attempt-row__package" data-label="Subject">\s*<a href="https://example\.test/wp-admin/admin\.php\?page=ran-booster-plugins&amp;package=ran-booster-github-example(?:/|%2F)ran-booster-github-example\.php">Plugin: RAN Booster GitHub Example</a>\s*</td>#', $html );
		self::assertStringNotContainsString( '>Plugin: ran-booster-github-example/ran-booster-github-example.php<', $html );
		self::assertStringContainsString( '>Theme: Example Theme</a>', $html );
		self::assertStringContainsString( 'page=ran-booster-themes&amp;package=example-theme', $html );
		self::assertMatchesRegularExpression( '#<td class="ran-booster-attempt-row__package" data-label="Subject">\s*Plugin: removed-plugin/removed-plugin\.php\s*</td>#', $html );
		self::assertMatchesRegularExpression( '#<td class="ran-booster-attempt-row__package" data-label="Subject">\s*Plugin: ran-booster/ran-booster\.php\s*</td>#', $html );
		self::assertStringNotContainsString( 'package=removed-plugin/', $html );
		self::assertStringNotContainsString( 'package=removed-plugin%2F', $html );
		self::assertStringNotContainsString( 'package=ran-booster/', $html );
		self::assertStringNotContainsString( 'package=ran-booster%2F', $html );
	}

	public function test_deployment_activity_links_fail_closed_for_ambiguous_or_unavailable_inventory(): void {
		$database       = new DashboardActivityWpdb();
		$database->rows = array( DashboardActivityWpdb::attempt( 1, 'failed' ) );
		$plugins        = $this->createStub( PluginRepository::class );
		$themes         = $this->createStub( ThemeRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn(
			array(
				'plugin/example.php'       => $this->managed_package( 'plugin/example.php', 'Example Plugin', 'repository-1' ),
				'other-example/plugin.php' => $this->managed_package( 'other-example/plugin.php', 'Other Example Plugin', 'repository-2' ),
			)
		);
		$themes->method( 'all_deployment_themes' )->willThrowException( PackageStorageFailure::invalid_provider_identity() );
		$_GET = array(
			'tab'   => 'troubleshooting',
			'panel' => 'activity',
		);

		$data = $this->dashboard(
			$this->throwing_secrets(),
			null,
			null,
			$this->deployment_attempts( $database ),
			$plugins,
			$themes
		)->get_index()['data']['deployment_activity'];

		self::assertFalse( $data['unavailable'] );
		self::assertSame( array(), $data['items'] );
		self::assertArrayNotHasKey( 'example', $data['package_settings_urls']['plugin'] );
		self::assertSame( array(), $data['package_settings_urls']['theme'] );
	}

	public function test_deployment_history_uses_lookahead_without_overlapping_pages(): void {
		$database       = new DashboardActivityWpdb();
		$database->rows = array_map( static fn ( int $id ): array => DashboardActivityWpdb::attempt( $id, 'succeeded' ), range( 1, 26 ) );
		$attempts       = $this->deployment_attempts( $database );
		$_GET           = array(
			'tab'   => 'troubleshooting',
			'panel' => 'activity',
		);

		$first_page = $this->dashboard( $this->throwing_secrets(), null, null, $attempts )->get_index()['data']['deployment_activity'];

		self::assertSame( array(), $first_page['items'] );
		self::assertNull( $first_page['next_cursor'] );

		$_GET['before'] = $first_page['next_cursor'];
		$last_page      = $this->dashboard( $this->throwing_secrets(), null, null, $attempts )->get_index()['data']['deployment_activity'];

		self::assertSame( array(), $last_page['items'] );
		self::assertNull( $last_page['next_cursor'] );
		self::assertTrue( $last_page['has_cursor'] );
	}

	public function test_exhausted_deployment_history_cursor_remains_an_older_page(): void {
		$database       = new DashboardActivityWpdb();
		$database->rows = array( DashboardActivityWpdb::attempt( 1, 'succeeded' ) );
		$_GET           = array(
			'tab'    => 'troubleshooting',
			'panel'  => 'activity',
			'before' => 'v1|' . hash( 'sha256', '' ) . '|2026-07-19 00:00:00|deployment|1',
		);

		$data = $this->dashboard(
			$this->throwing_secrets(),
			null,
			null,
			$this->deployment_attempts( $database )
		)->get_index()['data']['deployment_activity'];

		self::assertSame( array(), $data['items'] );
		self::assertTrue( $data['has_cursor'] );
		self::assertFalse( $data['unavailable'] );
	}

	public function test_malformed_deployment_history_cursor_fails_closed(): void {
		$_GET = array(
			'tab'    => 'troubleshooting',
			'panel'  => 'activity',
			'before' => '01',
		);

		$data = $this->dashboard( $this->throwing_secrets(), null, null, $this->deployment_attempts( new DashboardActivityWpdb() ) )
			->get_index()['data']['deployment_activity'];

		self::assertSame( array(), $data['items'] );
		self::assertTrue( $data['has_cursor'] );
		self::assertTrue( $data['unavailable'] );
	}

	public function test_malformed_activity_identity_does_not_fall_back_to_abroad_list(): void {
		$_GET = array(
			'tab'       => 'troubleshooting',
			'panel'     => 'activity',
			'attempt'   => '01',
			'reference' => str_repeat( 'a', 32 ),
		);

		$data = $this->dashboard( $this->throwing_secrets() )->get_index()['data']['deployment_activity'];

		self::assertSame( 'detail', $data['mode'] );
		self::assertSame( array(), $data['items'] );
		self::assertTrue( $data['unavailable'] );
	}

	public function test_array_activity_identity_does_not_fall_back_to_abroad_list(): void {
		$_GET = array(
			'tab'       => 'troubleshooting',
			'panel'     => 'activity',
			'attempt'   => array( '1' ),
			'reference' => array( str_repeat( 'a', 32 ) ),
		);

		$data = $this->dashboard( $this->throwing_secrets() )->get_index()['data']['deployment_activity'];

		self::assertSame( 'detail', $data['mode'] );
		self::assertSame( array(), $data['items'] );
		self::assertTrue( $data['unavailable'] );
	}

	public function test_invalid_activity_queries_with_available_storage_never_read_history_or_write(): void {
		$reference = str_repeat( 'a', 32 );
		$cases     = array(
			array(
				'attempt'   => '01',
				'reference' => $reference,
			),
			array( 'attempt' => '1' ),
			array( 'reference' => $reference ),
			array(
				'attempt'   => array( '1' ),
				'reference' => $reference,
			),
			array(
				'attempt'   => '1',
				'reference' => array( $reference ),
			),
			array(
				'attempt'   => (string) PHP_INT_MAX . '0',
				'reference' => $reference,
			),
			array(
				'attempt'   => '1',
				'reference' => strtoupper( $reference ),
			),
			array(
				'attempt'   => '1',
				'reference' => $reference . 'a',
			),
			array(
				'attempt'   => null,
				'reference' => $reference,
			),
			array( 'before' => '01' ),
			array( 'before' => array( '1' ) ),
			array( 'before' => (string) PHP_INT_MAX . '0' ),
			array( 'before' => '' ),
			array( 'before' => null ),
		);
		foreach ( $cases as $query ) {
			$database       = new DashboardActivityWpdb();
			$database->rows = array( DashboardActivityWpdb::attempt( 1, 'succeeded' ) );
			$presenter      = new DeploymentAdminPresenter( attempts: $this->deployment_attempts( $database ), activity_store: $this->empty_activity_store() );
			$_GET           = $query;
			$data           = $presenter->activity();
			$is_cursor      = array_key_exists( 'before', $query );
			self::assertSame( $is_cursor ? 'list' : 'detail', $data['mode'] );
			self::assertSame( array(), $data['items'] );
			self::assertSame( $is_cursor, $data['unavailable'] );
			self::assertSame( $is_cursor, $data['has_cursor'] );
			self::assertArrayNotHasKey( 'detail', $data );
			self::assertSame( array(), $database->reads );
			self::assertSame( 0, $database->writes );
		}
		// The same available repository must really service a valid passive history query.
		$_GET = array();
		$data = $presenter->activity();
		self::assertSame( array(), $data['items'] );
		self::assertSame( array(), $database->reads );
		self::assertSame( 0, $database->writes );
	}

	public function test_shared_activity_page_uses_the_activity_store_and_bounds_the_page(): void {
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
		$GLOBALS['ran_booster_activity_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ]     = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		$GLOBALS['ran_booster_storage_test_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ] = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		$database       = new DashboardActivityWpdb();
		$database->rows = array( DashboardActivityWpdb::attempt( 1, 'succeeded' ), DashboardActivityWpdb::attempt( 2, 'failed' ) );
		$time           = (string) $database->rows[0]['created_at'];
		for ( $id = 26; $id > 0; --$id ) {
			$database->activity_rows[] = array(
				'id'               => $id,
				'sort_at'          => $time,
				'status'           => 'failed',
				'provider'         => 'gh',
				'subject_type'     => 'plugin',
				'subject_identity' => 'example/example.php',
				'correlation'      => str_repeat( 'a', 32 ),
			);
		}
		$requested_ref = str_repeat( 'r', 255 );
		$facts         = wp_json_encode(
			array(
				'deployment_attempt_id'    => 42,
				'deployment_package_slug'  => 'example',
				'deployment_source'        => 'webhook',
				'deployment_state'         => 'running',
				'deployment_requested_ref' => $requested_ref,
				'deployment_resolved_at'   => '2026-10-12 18:00:00',
				'deployment_resolved_by'   => 7,
			)
		);
		self::assertIsString( $facts );
		$database->activity_rows[0]['facts'] = $facts;
		$plugins                             = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( 'example/example.php' => $this->managed_package( 'example/example.php', 'Example Plugin', 'repository-1' ) ) );
		$presenter = new DeploymentAdminPresenter( attempts: $this->deployment_attempts( $database ), plugins: $plugins, activity_store: new \RAN\Activity\ActivityStore( $database, 'wp_ran_booster_activity' ) );
		$page      = $presenter->activity();
		self::assertFalse( $page['unavailable'] );
		self::assertCount( 25, $page['items'] );
		self::assertSame( 'deployment', $page['items'][0]['record_source'] );
		self::assertSame( 42, $page['items'][0]['id'] );
		self::assertSame( 'example', $page['items'][0]['package_slug'] );
		self::assertSame( 'example/example.php', $page['items'][0]['subject_identity'] );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php', $this->canonical_query_url( $page['package_settings_urls']['plugin']['example'] ) );
		self::assertSame( 'GitHub · Plugin: Example Plugin (example/example.php)', $page['filter_options']['packages'][0]['label'] );
		self::assertSame( 'webhook', $page['items'][0]['source'] );
		self::assertSame( 'running', $page['items'][0]['state'] );
		self::assertSame( $requested_ref, $page['items'][0]['requested_ref'] );
		self::assertSame( '2026-10-12 18:00:00', $page['items'][0]['resolved_at'] );
		self::assertSame( 7, $page['items'][0]['resolved_by'] );
		self::assertSame( hash( 'sha256', '' ), $page['activity_filter_key'] );
		self::assertSame( 'v1|' . hash( 'sha256', '' ) . '|' . $time . '|activity|2', $page['next_cursor'] );
		self::assertStringNotContainsString( 'package_type IN', implode( "\n", $database->reads ) );
		$_GET  = array( 'before' => $page['next_cursor'] );
		$older = $presenter->activity();
		self::assertFalse( $older['unavailable'] );
		self::assertSame( $page['activity_filter_key'], $older['activity_filter_key'] );
		self::assertSame( array( 1 ), array_column( $older['items'], 'id' ) );
		self::assertNull( $older['next_cursor'] );
		foreach ( array(
			'activity_provider'         => 'bb',
			'activity_subject_identity' => 'example/other.php',
		) as $key => $value ) {
			$_GET            = array(
				'before' => $page['next_cursor'],
				$key     => $value,
			);
			$database->reads = array();
			$reset           = $presenter->activity();
			self::assertFalse( $reset['unavailable'] );
			self::assertFalse( $reset['has_cursor'] );
			self::assertStringNotContainsString( 'sort_at <', implode( "\n", $database->reads ) );
			self::assertStringNotContainsString( 'created_at <', implode( "\n", $database->reads ) );
		}
		$_GET = array( 'before' => str_replace( 'v1|', 'v2|', $page['next_cursor'] ) );
		self::assertTrue( $presenter->activity()['unavailable'] );
		self::assertSame( 0, $database->writes );
		unset( $GLOBALS['ran_booster_storage_test_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ] );
	}

	public function test_activity_history_filters_the_exact_installed_plugin_identifier(): void {
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
		$GLOBALS['ran_booster_activity_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ] = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		$database = new DashboardActivityWpdb();
		foreach ( array( 'example/first.php', 'example/second.php', 'example/Second.php' ) as $index => $identifier ) {
			$database->activity_rows[] = array(
				'id'               => $index + 1,
				'sort_at'          => '2026-10-12 17:00:00',
				'status'           => 'succeeded',
				'subject_type'     => 'plugin',
				'subject_identity' => $identifier,
				'correlation'      => str_repeat( 'a', 32 ),
			);
		}
		foreach ( $database->activity_rows as &$row ) {
			$row['provider'] = 'gh';
		}
		unset( $row );
		$_GET = array( 'activity_package' => wp_json_encode( array( 'gh', 'plugin', 'example/second.php' ) ) );
		$page = ( new DeploymentAdminPresenter( attempts: $this->deployment_attempts( $database ), activity_store: new \RAN\Activity\ActivityStore( $database, 'wp_ran_booster_activity' ) ) )->activity();
		self::assertFalse( $page['unavailable'] );
		self::assertCount( 1, $page['items'] );
		self::assertSame( 'example/second.php', $page['items'][0]['subject_identity'] );
		self::assertStringContainsString( "CAST(subject_identity AS BINARY) = CAST('example/second.php' AS BINARY)", implode( "\n", $database->reads ) );
		self::assertStringContainsString( 'SELECT DISTINCT CAST(provider AS BINARY) AS provider', implode( "\n", $database->reads ) );
		self::assertStringContainsString( 'SELECT DISTINCT CAST(provider AS BINARY) AS provider, CAST(subject_type AS BINARY) AS subject_type, CAST(subject_identity AS BINARY) AS subject_identity', implode( "\n", $database->reads ) );
		self::assertStringNotContainsString( 'SELECT * FROM wp_ran_booster_activity WHERE', implode( "\n", array_slice( $database->reads, 0, 2 ) ) );
		self::assertStringNotContainsString( 'package_type IN', implode( "\n", $database->reads ) );
	}

	public function test_site_rows_offer_non_package_events_and_show_only_without_a_provider_filter(): void {
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
		$GLOBALS['ran_booster_activity_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ] = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		$database                  = new DashboardActivityWpdb();
		$database->activity_rows[] = array(
			'id'               => 1,
			'sort_at'          => '2026-10-12 17:00:00',
			'provider'         => '',
			'subject_type'     => 'site',
			'subject_identity' => 'site',
			'status'           => 'succeeded',
			'correlation'      => str_repeat( 'a', 32 ),
			'operation'        => 'blueprint.export',
		);
		$presenter                 = new DeploymentAdminPresenter( attempts: $this->deployment_attempts( $database ), activity_store: new \RAN\Activity\ActivityStore( $database, 'wp_ran_booster_activity' ) );
		$_GET                      = array();
		$page                      = $presenter->activity( array( 'gh' => 'GitHub' ) );
		self::assertSame(
			array(
				array(
					'value' => DeploymentAdminPresenter::CORE_SYSTEM_PROVIDER_FILTER,
					'label' => 'Booster Core (system activity)',
				),
			),
			$page['filter_options']['providers']
		);
		self::assertSame( array( 'Non-package events' ), array_column( $page['filter_options']['packages'], 'label' ) );

		$database->activity_rows[] = array(
			'id'               => 2,
			'sort_at'          => '2026-10-12 17:00:00',
			'provider'         => 'gh',
			'subject_type'     => 'plugin',
			'subject_identity' => 'example/example.php',
			'status'           => 'succeeded',
			'correlation'      => str_repeat( 'b', 32 ),
			'operation'        => 'release.check',
		);
		$database->activity_rows[] = array(
			'id'               => 3,
			'sort_at'          => '2026-10-12 17:00:00',
			'provider'         => 'core',
			'subject_type'     => 'plugin',
			'subject_identity' => 'custom/custom.php',
			'status'           => 'succeeded',
			'correlation'      => str_repeat( 'c', 32 ),
			'operation'        => 'package.adopt',
		);
		$labels                    = array(
			'gh'   => 'GitHub',
			'core' => 'Custom Core Provider',
		);
		$page                      = $presenter->activity( $labels );
		self::assertSame( array( 'GitHub', 'Custom Core Provider', 'Booster Core (system activity)' ), array_column( $page['filter_options']['providers'], 'label' ) );
		self::assertSame( array( 'blueprint.export', 'release.check', 'package.adopt' ), array_column( $page['items'], 'operation' ) );
		$_GET = array( 'activity_package' => 'non-package' );
		self::assertSame( array( 'blueprint.export' ), array_column( $presenter->activity( $labels )['items'], 'operation' ) );
		$_GET = array( 'activity_provider' => 'gh' );
		self::assertSame( array( 'release.check' ), array_column( $presenter->activity( $labels )['items'], 'operation' ) );
		$_GET = array( 'activity_provider' => DeploymentAdminPresenter::CORE_SYSTEM_PROVIDER_FILTER );
		$core = $presenter->activity( $labels );
		self::assertSame( array( 'blueprint.export' ), array_column( $core['items'], 'operation' ) );
		self::assertSame( DeploymentAdminPresenter::CORE_SYSTEM_PROVIDER_FILTER, $core['filter_state']['provider'] );
		self::assertSame( array( 'Non-package events' ), array_column( $core['filter_options']['packages'], 'label' ) );
		$_GET = array( 'activity_provider' => 'core' );
		self::assertSame( array( 'package.adopt' ), array_column( $presenter->activity( $labels )['items'], 'operation' ) );
		$_GET = array();
	}

	public function test_activity_filter_choices_are_exact_retained_tuples_and_reset_stale_controls(): void {
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
		$GLOBALS['ran_booster_activity_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ] = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		$database = new DashboardActivityWpdb();
		foreach ( array(
			array( 'gh', 'plugin', 'same/package.php' ),
			array( 'gh', 'plugin', 'same/Package.php' ),
			array( 'bb', 'theme', 'same/package.php' ),
			array( 'bb', 'repository', 'org/example' ),
			array( 'bb', 'provider', 'bb' ),
			array( 'bb', 'provider', 'bb' ),
		) as $index => $row ) {
			$database->activity_rows[] = array(
				'id'               => $index + 1,
				'sort_at'          => '2026-10-12 17:00:00',
				'provider'         => $row[0],
				'subject_type'     => $row[1],
				'subject_identity' => $row[2],
				'status'           => 'succeeded',
				'correlation'      => str_repeat( 'a', 32 ),
				'operation'        => 4 === $index ? 'credential.validate' : ( 5 === $index ? 'diagnostics.run' : 'repository.check' ),
			);
		}
		$presenter = new DeploymentAdminPresenter( attempts: $this->deployment_attempts( $database ), activity_store: new \RAN\Activity\ActivityStore( $database, 'wp_ran_booster_activity' ) );
		$_GET      = array();
		$page      = $presenter->activity(
			array(
				'gh' => 'GitHub',
				'bb' => 'Bitbucket',
			)
		);
		self::assertSame( array( 'GitHub', 'Bitbucket' ), array_column( $page['filter_options']['providers'], 'label' ) );
		self::assertCount( 4, $page['filter_options']['packages'] );
		self::assertSame( 'Non-package events', $page['filter_options']['packages'][0]['label'] );
		self::assertSame( 'GitHub · Plugin: same/package.php', $page['filter_options']['packages'][1]['label'] );
		self::assertSame( array( 'same/package.php', 'same/Package.php', 'same/package.php', 'org/example', 'bb', 'bb' ), array_column( $page['items'], 'subject_identity' ) );
		self::assertSame( array( 'credential.validate', 'diagnostics.run' ), array_slice( array_column( $page['items'], 'operation' ), 4 ) );
		self::assertStringContainsString( 'SELECT CAST(provider AS BINARY) AS provider, MAX(CASE WHEN CAST(subject_type AS BINARY) IN', $database->reads[0] );
		self::assertStringNotContainsString( 'SELECT *', $database->reads[0] );
		$_GET = array( 'activity_package' => wp_json_encode( array( 'gh', 'plugin', 'same/Package.php' ) ) );
		$page = $presenter->activity();
		self::assertSame( 'gh', $page['filters']['provider'] );
		self::assertSame( 'plugin', $page['filters']['subject_type'] );
		self::assertSame( 'same/Package.php', $page['filters']['subject_identity'] );
		self::assertSame( array( 'same/Package.php' ), array_column( $page['items'], 'subject_identity' ) );
		$_GET = array(
			'activity_provider' => 'bb',
			'activity_package'  => wp_json_encode( array( 'gh', 'plugin', 'same/package.php' ) ),
			'before'            => 'v1|' . hash( 'sha256', '' ) . '|2026-10-12 17:00:00|activity|1',
		);
		$page = $presenter->activity();
		self::assertSame( array( 'provider' => 'bb' ), $page['filters'] );
		self::assertSame( '', $page['filter_state']['package'] );
		self::assertFalse( $page['has_cursor'] );
		self::assertStringContainsString( 'does not match', (string) $page['filter_notice'] );
		self::assertCount( 2, $page['filter_options']['packages'] );
		$_GET = array(
			'activity_provider' => 'bb',
			'activity_package'  => 'non-package',
			'before'            => 'v1|' . str_repeat( 'a', 64 ) . '|2026-10-12 17:00:00|activity|1',
		);
		$page = $presenter->activity();
		self::assertSame(
			array(
				'non_package' => '1',
				'provider'    => 'bb',
			),
			$page['filters']
		);
		self::assertSame( array( 'org/example', 'bb', 'bb' ), array_column( $page['items'], 'subject_identity' ) );
		self::assertFalse( $page['has_cursor'] );
		$_GET = array( 'activity_package' => 'non-package' );
		$page = $presenter->activity();
		self::assertSame( array( 'non_package' => '1' ), $page['filters'] );
		self::assertSame( array( 'org/example', 'bb', 'bb' ), array_column( $page['items'], 'subject_identity' ) );
		$_GET = array(
			'activity_provider' => 'gh',
			'activity_package'  => 'non-package',
			'before'            => 'v1|' . str_repeat( 'b', 64 ) . '|2026-10-12 17:00:00|activity|1',
		);
		$page = $presenter->activity();
		self::assertSame( array( 'provider' => 'gh' ), $page['filters'] );
		self::assertSame( '', $page['filter_state']['package'] );
		self::assertFalse( $page['has_cursor'] );
		self::assertStringContainsString( 'no longer available', (string) $page['filter_notice'] );
		$_GET = array( 'activity_package' => array( 'malformed' ) );
		$page = $presenter->activity();
		self::assertSame( array(), $page['filters'] );
		self::assertStringContainsString( 'cleared', (string) $page['filter_notice'] );
		foreach ( array( 'activity_subject_type', 'activity_subject_identity', 'activity_operation', 'activity_outcome' ) as $legacy ) {
			$_GET = array( $legacy => 'ignored' );
			$page = $presenter->activity();
			self::assertSame( array(), $page['filters'] );
			self::assertStringContainsString( 'Older activity filters were cleared', (string) $page['filter_notice'] );
		}
	}

	public function test_activity_filtered_to_a_package_with_zero_retained_rows_never_falls_through_to_other_packages(): void {
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
		$GLOBALS['ran_booster_activity_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ] = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		$database                  = new DashboardActivityWpdb();
		$database->activity_rows[] = array(
			'id'               => 1,
			'sort_at'          => '2026-10-12 17:00:00',
			'provider'         => 'gh',
			'subject_type'     => 'plugin',
			'subject_identity' => 'other/plugin.php',
			'status'           => 'succeeded',
			'correlation'      => str_repeat( 'a', 32 ),
			'operation'        => 'branch.check',
		);
		$quiet_plugin              = \RAN\Plugin::from_wp_array(
			'quiet/quiet.php',
			array(
				'Name'        => 'Quiet Plugin',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Quiet Plugin',
				'AuthorName'  => '',
			)
		);
		$quiet_plugin->set_repository( new \RAN\ManagedRepository( 'gh', 'org/quiet', 'R_quiet', 'main' ) );
		$plugins = $this->createStub( \RAN\Storage\PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( 'quiet/quiet.php' => $quiet_plugin ) );
		$themes = $this->createStub( \RAN\Storage\ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$presenter    = new DeploymentAdminPresenter(
			attempts: $this->deployment_attempts( $database ),
			plugins: $plugins,
			themes: $themes,
			activity_store: new \RAN\Activity\ActivityStore( $database, 'wp_ran_booster_activity' )
		);
		$quiet_filter = (string) wp_json_encode( array( 'gh', 'plugin', 'quiet/quiet.php' ) );
		$_GET         = array( 'activity_package' => $quiet_filter );
		$managed_page = $presenter->activity( array( 'gh' => 'GitHub' ) );

		self::assertFalse( $managed_page['unavailable'] );
		self::assertSame( array(), $managed_page['items'] );
		self::assertSame(
			array(
				'provider'         => 'gh',
				'subject_identity' => 'quiet/quiet.php',
				'subject_type'     => 'plugin',
			),
			$managed_page['filters']
		);
		self::assertSame( $quiet_filter, $managed_page['filter_state']['package'] );
		self::assertContains( $quiet_filter, array_column( $managed_page['filter_options']['packages'], 'value' ) );
		self::assertStringContainsString( 'No activity has been recorded for this package yet.', (string) $managed_page['filter_notice'] );
		self::assertStringNotContainsString( 'no longer available in retained activity', (string) $managed_page['filter_notice'] );

		$unknown_filter = (string) wp_json_encode( array( 'bb', 'theme', 'removed-theme' ) );
		$_GET           = array(
			'activity_provider' => 'bb',
			'activity_package'  => $unknown_filter,
		);
		$unknown_page   = $presenter->activity(
			array(
				'gh' => 'GitHub',
				'bb' => 'Bitbucket',
			)
		);
		self::assertSame( array(), $unknown_page['items'] );
		self::assertSame( 'removed-theme', $unknown_page['filters']['subject_identity'] );
		self::assertSame( $unknown_filter, $unknown_page['filter_state']['package'] );
		self::assertStringContainsString( 'No retained activity was found for that Activity subject.', (string) $unknown_page['filter_notice'] );

		foreach ( array(
			array( 'INVALID_PROVIDER', 'plugin', 'quiet/quiet.php' ),
			array( 'overview', 'plugin', 'quiet/quiet.php' ),
			array( 'gh', 'plugin', 'Not a plugin file!' ),
			array( 'gh', 'plugin', '../escape/plugin.php' ),
			array( 'bb', 'theme', '../escape' ),
			array( 'bb', 'theme', 'Arbitrary Theme Label' ),
		) as $malformed_subject ) {
			$malformed_filter = (string) wp_json_encode( $malformed_subject );
			$_GET             = array( 'activity_package' => $malformed_filter );
			$rejected_page    = $presenter->activity(
				array(
					'gh' => 'GitHub',
					'bb' => 'Bitbucket',
				)
			);
			self::assertSame( '', $rejected_page['filter_state']['package'], $malformed_filter );
			self::assertNotContains( $malformed_filter, array_column( $rejected_page['filter_options']['packages'], 'value' ), $malformed_filter );
			self::assertSame( 'That Activity subject is no longer available in retained activity.', $rejected_page['filter_notice'], $malformed_filter );
		}
		$_GET = array();
	}

	public function test_non_package_subject_keeps_a_matching_cursor_and_resets_when_changed(): void {
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
		$GLOBALS['ran_booster_activity_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ] = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		$database = new DashboardActivityWpdb();
		foreach ( range( 26, 1 ) as $id ) {
			$database->activity_rows[] = array(
				'id'               => $id,
				'sort_at'          => '2026-10-12 17:00:00',
				'provider'         => 'bb',
				'subject_type'     => 'provider',
				'subject_identity' => 'bb',
				'status'           => 'succeeded',
				'correlation'      => str_repeat( 'b', 32 ),
				'operation'        => 0 === $id % 2 ? 'credential.validate' : 'diagnostics.run',
			);
		}
		$database->activity_rows[] = array(
			'id'               => 27,
			'sort_at'          => '2026-10-12 17:00:00',
			'provider'         => 'bb',
			'subject_type'     => 'plugin',
			'subject_identity' => 'example/example.php',
			'status'           => 'succeeded',
			'correlation'      => str_repeat( 'c', 32 ),
		);
		$presenter                 = new DeploymentAdminPresenter( attempts: $this->deployment_attempts( $database ), activity_store: new \RAN\Activity\ActivityStore( $database, 'wp_ran_booster_activity' ) );
		$_GET                      = array( 'activity_package' => 'non-package' );
		$first                     = $presenter->activity();

		self::assertCount( 25, $first['items'] );
		self::assertNotNull( $first['next_cursor'] );
		self::assertContains( 'credential.validate', array_column( $first['items'], 'operation' ) );
		self::assertContains( 'diagnostics.run', array_column( $first['items'], 'operation' ) );
		$_GET  = array(
			'activity_package' => 'non-package',
			'before'           => $first['next_cursor'],
		);
		$older = $presenter->activity();
		self::assertFalse( $older['unavailable'] );
		self::assertTrue( $older['has_cursor'] );
		self::assertSame( array( 'bb' ), array_column( $older['items'], 'subject_identity' ) );
		$_GET    = array(
			'activity_package' => wp_json_encode( array( 'bb', 'plugin', 'example/example.php' ) ),
			'before'           => $first['next_cursor'],
		);
		$changed = $presenter->activity();
		self::assertFalse( $changed['unavailable'] );
		self::assertFalse( $changed['has_cursor'] );
		self::assertSame( array( 'example/example.php' ), array_column( $changed['items'], 'subject_identity' ) );
	}

	public function test_missing_activity_store_does_not_fall_back_to_deployment_only_history(): void {
		$database       = new DashboardActivityWpdb();
		$database->rows = array( DashboardActivityWpdb::attempt( 1, 'succeeded' ) );
		$page           = ( new DeploymentAdminPresenter( attempts: $this->deployment_attempts( $database ) ) )->activity();
		self::assertTrue( $page['unavailable'] );
		self::assertSame( array(), $page['items'] );
		self::assertSame( array(), $database->reads );
	}

	public function test_shared_activity_does_not_present_a_partial_page_when_record_storage_is_unavailable(): void {
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
		$GLOBALS['ran_booster_activity_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ] = '0';
		unset( $GLOBALS['ran_booster_storage_test_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ] );
		$database       = new DashboardActivityWpdb();
		$database->rows = array( DashboardActivityWpdb::attempt( 1, 'succeeded' ) );
		$page           = ( new DeploymentAdminPresenter( attempts: $this->deployment_attempts( $database ), activity_store: new \RAN\Activity\ActivityStore( $database, 'wp_ran_booster_activity' ) ) )->activity();
		self::assertTrue( $page['unavailable'] );
		self::assertSame( array(), $page['items'] );
		self::assertSame( array(), $database->reads );
	}

	public function test_attempt_detail_loads_only_the_requested_attempt(): void {
		$attempt        = DashboardActivityWpdb::attempt( 1, 'succeeded' );
		$database       = new DashboardActivityWpdb();
		$database->rows = array( $attempt, DashboardActivityWpdb::attempt( 2, 'failed' ) );
		$attempts       = $this->deployment_attempts( $database );
		$_GET           = array(
			'tab'       => 'troubleshooting',
			'panel'     => 'activity',
			'attempt'   => '1',
			'reference' => $attempt['correlation_id'],
		);

		$data = $this->dashboard( $this->throwing_secrets(), null, null, $attempts )->get_index()['data']['deployment_activity'];

		self::assertFalse( $data['unavailable'] );
		self::assertSame( 1, $data['detail']->get_id() );
		self::assertSame( 'deployed', $data['detail']->get_outcome()?->get_code() );
		self::assertArrayNotHasKey( 'actions', $data );
	}

	public function test_needs_attention_contention_refuses_mutation_until_acknowledged_then_allows_retry(): void {
		$attempt_database        = new AttemptRepositoryDatabase();
		$attempt                 = DashboardActivityWpdb::attempt( 43, 'failed' );
		$attempt['state']        = 'needs_attention';
		$attempt['outcome_code'] = DeploymentOutcome::CODE_INTERRUPTED;
		$attempt_database->rows  = array( $attempt );
		$attempts                = new DeploymentAttemptRepository(
			$attempt_database,
			'wp_ran_booster_deployment_attempts',
			static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-07-27 12:00:00 UTC' ),
			static fn ( int $length ): string => str_repeat( "\x0b", $length ),
			new ReadyDashboardDatabase()
		);
		$plugins                 = $this->createMock( PluginRepository::class );
		$plugins->expects( self::never() )->method( 'from_slug' );
		$themes       = $this->createStub( ThemeRepository::class );
		$updater_lock = $this->createStub( WordPressUpdaterLock::class );
		$coordinator  = new DashboardNeedsAttentionCoordinator( $attempts );
		$operations   = new PackageOperationService(
			$plugins,
			$themes,
			$coordinator,
			new PackageRemovalService(
				$plugins,
				$themes,
				$this->createStub( PackageRemovalGateway::class ),
				null,
				$updater_lock
			),
			$updater_lock
		);
		$dashboard    = $this->dashboard(
			$this->throwing_secrets(),
			package_operations: $operations,
			deployment_attempts: $attempts
		);
		$request      = array(
			'provider'                            => 'gh',
			'repository'                          => 'owner/example',
			'branch'                              => 'main',
			'package_slug'                        => 'example',
			'provider_repository_id'              => 'R_example',
			'provider_repository_identity_source' => 'manual',
		);
		self::assertFalse(
			$dashboard->post_package_operation(
				'install-plugin',
				$request
			)
		);
		self::assertSame( 1, $coordinator->calls );
		self::assertSame( 409, $GLOBALS['ran_booster_test_status_header'] );
		self::assertStringContainsString( 'attempt=43', $dashboard->messages[0]['message'] );
		self::assertStringContainsString( 'reference=' . $attempt['correlation_id'], $dashboard->messages[0]['message'] );
		self::assertThat( $attempt_database->rows, self::countOf( 1 ) );

		self::assertFalse( $dashboard->post_package_operation( 'install-plugin', $request ) );
		self::assertSame( 2, $coordinator->calls );
		self::assertThat( $attempt_database->rows, self::countOf( 1 ) );

		$attempts->resolve_needs_attention( 43, $attempt['correlation_id'], 7 );
		self::assertNotNull( $attempt_database->rows[0]['resolved_at'] );
		self::assertSame( '7', $attempt_database->rows[0]['resolved_by'] );

		self::assertFalse( $dashboard->post_package_operation( 'install-plugin', $request ) );
		self::assertSame( 3, $coordinator->calls );
		self::assertThat( $attempt_database->rows, self::countOf( 2 ) );
		// @phpstan-ignore offsetAccess.notFound (The injected coordinator appends the second row during the preceding retry; preserve its exact position assertion.)
		self::assertSame( 'failed', $attempt_database->rows[1]['state'] );

		$_GET     = array(
			'tab'       => 'troubleshooting',
			'panel'     => 'activity',
			'attempt'   => '43',
			'reference' => $attempt['correlation_id'],
		);
		$activity = $dashboard->get_index()['data']['deployment_activity'];
		self::assertSame( 43, $activity['detail']->get_id() );
		self::assertSame( $attempt['correlation_id'], $activity['detail']->get_correlation_id() );
		unset( $GLOBALS['ran_booster_test_status_header'] );
	}

	private function canonical_query_url( string $url ): string {
		$parts = wp_parse_url( $url );
		self::assertIsArray( $parts );
		$query = array();
		wp_parse_str( $parts['query'] ?? '', $query );
		return ( $parts['scheme'] ?? '' ) . '://' . ( $parts['host'] ?? '' ) . ( $parts['path'] ?? '' ) . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}

	private function set_multisite( bool $multisite ): void {
		$GLOBALS['ran_booster_dashboard_test_multisite'] = $multisite;
		$GLOBALS['ran_booster_package_view_multisite']   = $multisite;
	}

	private function deployment_attempts( DashboardActivityWpdb $database ): DeploymentAttemptRepository {
		return new DeploymentAttemptRepository(
			$database,
			'wp_ran_booster_deployment_attempts',
			database_lifecycle: new ReadyDashboardDatabase()
		);
	}

	private function dashboard(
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

	private function empty_activity_store(): \RAN\Activity\ActivityStore {
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
		$GLOBALS['ran_booster_activity_options'][ \RAN\Activity\ActivityStore::VERSION_OPTION ] = \RAN\Activity\ActivityStore::SCHEMA_VERSION;
		return new \RAN\Activity\ActivityStore( new DashboardActivityWpdb(), 'wp_ran_booster_activity' );
	}

	private function throwing_secrets(): SecretsFile {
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

	private function managed_package(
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

	private function providers( bool $with_credentials = false ): ProviderRegistry {
		return new ProviderRegistry(
			array(
				$this->provider( ProviderCode::parse( 'gh' ), 'GitHub', $with_credentials ),
				$this->provider( ProviderCode::parse( 'bb' ), 'Bitbucket', $with_credentials ),
			)
		);
	}

	private function provider( ProviderCode $code, string $label, bool $with_credentials = false ): RepositoryProvider {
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
					public function repository_webhook_settings_url( string $locator ): ?string {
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

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The bounded database fake belongs to its production-controller test.
final class FailingDashboardPluginRepository extends PluginRepository {
	/** @return never */
	public function all_booster_plugins(): array {
		throw PackageStorageFailure::invalid_provider_identity();
	}

	/** @return Package|null */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of booster_plugin_from_file retains the production method contract; these inputs do not affect this controlled result.
	public function booster_plugin_from_file( $file ) {
		throw PackageStorageFailure::invalid_provider_identity();
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The bounded database fake belongs to its production-controller test.
final class FailingDashboardThemeRepository extends ThemeRepository {
	public function all_booster_themes(): array {
		throw PackageStorageFailure::invalid_provider_identity();
	}

	/** @return Package|null */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of booster_theme_from_stylesheet retains the production method contract; these inputs do not affect this controlled result.
	public function booster_theme_from_stylesheet( $stylesheet ) {
		throw PackageStorageFailure::invalid_provider_identity();
	}
}

/** Bounded coordinator double that preserves the real package-operation boundary. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The bounded database fake belongs to its production-controller test.
final class DashboardNeedsAttentionCoordinator extends DeploymentCoordinator {
	public int $calls = 0;

	public function __construct( private DeploymentAttemptRepository $attempts ) {
	}

	public function execute_manual( PackageOperation $command ): array {
		++$this->calls;
		$request  = new DeploymentRequest(
			(string) $command->repository,
			$command->credential_id,
			$command->is_private,
			(string) $command->branch,
			(string) $command->package_slug,
			$command->subdirectory,
			$command->deployment_policy,
			7
		);
		$attempt  = $this->attempts->admit_and_claim_manual(
			$command->operation,
			$command->package_type,
			(string) $command->provider_code,
			(string) $command->provider_repository_id,
			$request,
			(string) $command->branch,
			'branch',
			1
		);
		$finished = $this->attempts->finish(
			$attempt->get_id(),
			DeploymentOutcome::from_code( DeploymentOutcome::CODE_PREFLIGHT_FAILED )
		);

		return array(
			'status'         => 'failed',
			'correlation_id' => $finished->get_correlation_id(),
			'outcome_code'   => (string) $finished->get_outcome()?->get_code(),
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The bounded database fake belongs to its production-controller test.
final class DashboardActivityWpdb implements \RAN\Storage\DeploymentWriteConnection {

	/** @var list<array<string, mixed>> */
	public array $rows = array();
	/** @var list<array<string, int|string|null>> */
	public array $activity_rows = array();
	/** @var list<string> */
	public array $reads       = array();
	public int $writes        = 0;
	public string $prefix     = 'wp_';
	public string $last_error = '';

	public function db_server_info(): string {
		return '8.4.6';
	}

	public function prepare( string $query, mixed ...$arguments ): string {
		foreach ( $arguments as $argument ) {
			$query = (string) preg_replace_callback(
				'/%[dis]/',
				static fn ( array $matches ): string => '%i' === $matches[0]
					? '`' . (string) $argument . '`'
					: ( '%d' === $matches[0] ? (string) (int) $argument : "'" . addslashes( (string) $argument ) . "'" ),
				$query,
				1
			);
		}

		return $query;
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface -- The wpdb fixture retains the query call signature while returning the controlled database result.
	public function query( string $query ): int {
		++$this->writes;
		return 0;
	}

	/** @param array<string, mixed> $data */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterfaceAfterLastUsed -- The wpdb fixture retains the insert call signature while returning the controlled database result.
	public function insert( string $table, array $data ): false {
		++$this->writes;
		return false;
	}

	/** @return list<object> */
	public function get_results( string $query ): array {
		$this->reads[] = $query;
		if ( str_contains( $query, 'FROM wp_ran_booster_activity ' ) ) {
			$rows = $this->activity_rows;
			if ( str_contains( $query, "NOT (CAST(subject_type AS BINARY) IN (CAST('plugin' AS BINARY),CAST('theme' AS BINARY)) AND CAST(subject_identity AS BINARY) <> CAST('' AS BINARY))" ) ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => ! in_array( $row['subject_type'], array( 'plugin', 'theme' ), true ) || '' === $row['subject_identity'] ) );
			}
			if ( preg_match( "/CAST\\(provider AS BINARY\\) = CAST\\('([^']*)' AS BINARY\\)/", $query, $filter ) ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => ( $row['provider'] ?? null ) === $filter[1] ) );
			}
			if ( preg_match( "/CAST\\(subject_type AS BINARY\\) = CAST\\('([^']+)' AS BINARY\\)/", $query, $filter ) ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => $row['subject_type'] === $filter[1] ) );
			}
			if ( preg_match( "/CAST\\(subject_identity AS BINARY\\) = CAST\\('([^']+)' AS BINARY\\)/", $query, $filter ) ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => $row['subject_identity'] === $filter[1] ) );
			}
			if ( str_contains( $query, 'SELECT DISTINCT CAST(provider AS BINARY) AS provider, CAST(subject_type AS BINARY) AS subject_type, CAST(subject_identity AS BINARY) AS subject_identity' ) ) {
				$packages = array();
				foreach ( $rows as $row ) {
					if ( ! in_array( $row['subject_type'], array( 'plugin', 'theme' ), true ) || '' === $row['subject_identity'] ) {
						continue;
					}
					$packages[ $row['provider'] . "\0" . $row['subject_type'] . "\0" . $row['subject_identity'] ] = array_intersect_key( $row, array_flip( array( 'provider', 'subject_type', 'subject_identity' ) ) );
				}
				return array_map( static fn ( array $row ): object => (object) $row, array_values( $packages ) );
			}
			if ( str_contains( $query, 'SELECT CAST(provider AS BINARY) AS provider, MAX(CASE WHEN CAST(subject_type AS BINARY) IN' ) ) {
				$providers = array();
				foreach ( $rows as $row ) {
					$key                 = (string) ( $row['provider'] ?? '' );
					$providers[ $key ] ??= array(
						'provider'        => $key,
						'has_non_package' => '0',
					);
					if ( ! in_array( $row['subject_type'], array( 'plugin', 'theme' ), true ) || '' === $row['subject_identity'] ) {
						$providers[ $key ]['has_non_package'] = '1';
					}
				}
				return array_map( static fn ( array $row ): object => (object) $row, array_values( $providers ) );
			}
			if ( preg_match( '/sort_at = \'([^\']+)\' AND id < (\d+)/', $query, $boundary ) ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => $row['sort_at'] < $boundary[1] || ( $row['sort_at'] === $boundary[1] && $row['id'] < (int) $boundary[2] ) ) );
			}
			return array_map( static fn ( array $row ): object => (object) $row, $rows );
		}
		if ( 'SHOW ENGINES' === $query ) {
			return array(
				(object) array(
					'Engine'  => 'InnoDB',
					'Support' => 'DEFAULT',
				),
			);
		}
		if ( preg_match( '/WHERE id = (\\d+)/', $query, $matches ) === 1 ) {
			return array_values(
				array_map(
					static fn ( array $row ): object => (object) $row,
					array_filter( $this->rows, static fn ( array $row ): bool => (int) $row['id'] === (int) $matches[1] )
				)
			);
		}
		if ( str_contains( $query, 'package_type IN' ) ) {
			$rows = $this->rows;
			if ( preg_match( '/AND `package_slug` = \'([^\']+)\'/', $query, $filter ) ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => $row['package_slug'] === $filter[1] ) );
			}
			if ( preg_match( '/JSON_EXTRACT\(request_json, \'\$\.installed_identifier\'\)\) = \'([^\']+)\'/', $query, $filter ) ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => DeploymentRequest::from_json( (string) $row['request_json'] )->installed_identifier === $filter[1] ) );
			}
			if ( preg_match( '/created_at < \'([^\']+)\'.*\(\'deployment\' < \'activity\'/', $query, $boundary ) ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => $row['created_at'] < $boundary[1] ) );
			}
			if ( preg_match( '/AND id < (\\d+)/', $query, $matches ) === 1 ) {
				$rows = array_values( array_filter( $rows, static fn ( array $row ): bool => (int) $row['id'] < (int) $matches[1] ) );
			}
			usort( $rows, static fn ( array $left, array $right ): int => (int) $right['id'] <=> (int) $left['id'] );
			$limit = preg_match( '/LIMIT (\\d+)/', $query, $matches ) === 1 ? (int) $matches[1] : count( $rows );

			return array_map( static fn ( array $row ): object => (object) $row, array_slice( $rows, 0, $limit ) );
		}
		return array();
	}

	/** @return array<string, mixed> */
	public static function attempt( int $id, string $state ): array {
		$outcome_code = 'succeeded' === $state ? 'deployed' : 'preflight_failed';

		return array(
			'id'                      => $id,
			'correlation_id'          => str_pad( dechex( $id ), 32, '0', STR_PAD_LEFT ),
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'release_identity'        => null,
			'provider'                => 'gh',
			'provider_repository_id'  => 'repository-1',
			'requested_ref'           => 'main',
			'resolved_ref'            => str_repeat( 'f', 40 ),
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'state'                   => $state,
			'mutation_started_at'     => null,
			'outcome_code'            => $outcome_code,
			'request_json'            => '{"repository":"org/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"automatic","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
			'created_at'              => '2026-07-19 00:00:00',
			'finished_at'             => '2026-07-19 00:00:00',
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The bounded database fake belongs to its production-controller test.
final class ReadyDashboardDatabase extends Database {
	public function __construct() {
	}

	public function require_ready(): void {
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The bounded database fake belongs to its production-controller test.
final class DashboardBranchCheckProvider implements RepositoryProvider, RepositoryBrowser, \RAN\RepositoryProvider\RepositoryPathInspector {

	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

	public int $prepare_calls       = 0;
	public int $resolved_ref_calls  = 0;
	public int $cleanup_calls       = 0;
	public int $path_calls          = 0;
	public ?ArchiveRequest $request = null;
	public ?string $path            = null;
	/** @var \Closure(): void|null */
	public ?\Closure $on_provider_access = null;

	public function __construct(
		public readonly bool $cleanup_fails = false,
		public readonly bool $path_exists = true,
		public readonly bool $path_check_fails = false,
		public readonly ?string $prepare_failure = null
	) {
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata(
			ProviderCode::parse( 'gh' ),
			'GitHub',
			'https://example.test/',
			'Owner'
		);
	}

	public function resolve_repository( \RAN\RepositoryProvider\RepositoryLookupRequest $request ): \RAN\RepositoryProvider\RepositoryDescriptor {
		unset( $request );
		throw new RuntimeException( 'Repository resolution is not used by the branch check.' );
	}

	public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
		unset( $request );
		throw new RuntimeException( 'Repository browsing is not used by the branch check.' );
	}

	public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
		return new PublicRepositoryBrowseMetadata( true );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		if ( null !== $this->on_provider_access ) {
			( $this->on_provider_access )();
		}
		++$this->prepare_calls;
		$this->request = $request;
		if ( null !== $this->prepare_failure ) {
			throw new \RAN\RepositoryProvider\ProviderRequestFailed( new \RAN\RepositoryProvider\ProviderFailure( $this->prepare_failure, 404 ) );
		}

		return new class( $this ) implements PreparedArchive {
			public function __construct( private DashboardBranchCheckProvider $provider ) {
			}

			public function get_url(): string {
				return 'https://example.test/archive.zip';
			}

			public function get_resolved_ref(): string {
				++$this->provider->resolved_ref_calls;

				return str_repeat( 'a', 40 );
			}

			public function verify_current_head(): void {
			}

			public function cleanup(): void {
				++$this->provider->cleanup_calls;
				if ( $this->provider->cleanup_fails ) {
					throw new RuntimeException( 'Cleanup fixture failure.' );
				}
			}
		};
	}

	public function repository_path_exists( \RAN\RepositoryProvider\RepositoryReference $repository, string $ref, string $path ): bool {
		unset( $repository, $ref );
		++$this->path_calls;
		$this->path = $path;
		if ( $this->path_check_fails ) {
			throw new RuntimeException( 'Path check fixture failure.' );
		}
		return $this->path_exists;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The bounded database fake belongs to its production-controller test.
final class DashboardBranchCheckProviderWithoutPathInspector implements RepositoryProvider, RepositoryBrowser {

	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

	public int $path_calls = 0;

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata(
			ProviderCode::parse( 'gh' ),
			'GitHub',
			'https://example.test/',
			'Owner'
		);
	}

	public function resolve_repository( \RAN\RepositoryProvider\RepositoryLookupRequest $request ): \RAN\RepositoryProvider\RepositoryDescriptor {
		unset( $request );
		throw new RuntimeException( 'Repository resolution is not used by the branch check.' );
	}

	public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
		unset( $request );
		throw new RuntimeException( 'Repository browsing is not used by the branch check.' );
	}

	public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
		return new PublicRepositoryBrowseMetadata( true );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		unset( $request );
		return new class() implements PreparedArchive {
			public function get_url(): string {
				return 'https://example.test/archive.zip';
			}

			public function get_resolved_ref(): string {
				return str_repeat( 'a', 40 );
			}

			public function verify_current_head(): void {
			}

			public function cleanup(): void {
			}
		};
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The bounded database fake belongs to its production-controller test.
final class DashboardBranchCheckUpdaterLock extends WordPressUpdaterLock {
	public bool $release_fails = false;
	public bool $acquire_fails = false;

	/** @var list<string> */
	public array $events               = array();
	private bool $held                 = false;
	private bool $provider_access_held = false;

	public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
		unset( $owner_operation );
		if ( $this->acquire_fails ) {
			throw new \RuntimeException( 'The package operation lock is busy.' );
		}
		$this->events[] = 'acquire';
		$this->held     = true;

		return 'branch-check-lock';
	}

	public function release( string $token ): bool {
		$this->events[] = 'release:' . $token;
		$this->held     = false;

		return ! $this->release_fails && 'branch-check-lock' === $token;
	}

	public function record_provider_access(): void {
		$this->provider_access_held = $this->held;
	}

	public function was_held_during( string $event ): bool {
		return 'provider_access' === $event && $this->provider_access_held;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The bounded database fake belongs to its production-controller test.
final class DashboardUncredentialedBranchCheckProvider implements RepositoryProvider {

	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

	public ?ArchiveRequest $request = null;

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata(
			ProviderCode::parse( 'gh' ),
			'GitHub',
			'https://example.test/',
			'Owner'
		);
	}

	public function resolve_repository( \RAN\RepositoryProvider\RepositoryLookupRequest $request ): \RAN\RepositoryProvider\RepositoryDescriptor {
		unset( $request );
		throw new RuntimeException( 'Repository resolution is not used by the branch check.' );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		$this->request = $request;

		return new class() implements PreparedArchive {
			public function get_url(): string {
				return 'https://example.test/archive.zip';
			}

			public function get_resolved_ref(): string {
				return str_repeat( 'a', 40 );
			}

			public function verify_current_head(): void {
			}

			public function cleanup(): void {
			}
		};
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The bounded database fake belongs to its production-controller test.
final class DashboardBranchCheckEvidenceStore extends RepositoryBranchCheckEvidenceStore {
	public \RAN\Tests\Support\BranchActivityConnection $database;

	public function __construct() {
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$this->database                          = new \RAN\Tests\Support\BranchActivityConnection();
		parent::__construct( new \RAN\Activity\ActivityStore( $this->database, 'test_activity' ) );
	}

	/** @var array<string, mixed> */
	private array $records = array();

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
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The bounded database fake belongs to its production-controller test.
final class ThrowingDashboardBranchCheckEvidenceStore extends RepositoryBranchCheckEvidenceStore {

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The fixture implementation of record retains the production method contract; these inputs do not affect this controlled result.
	public function record( string $type, \RAN\Package $package, ?string $profile_id, string $outcome, ?string $profile_fingerprint = null ): void {
		throw new RuntimeException( 'evidence unavailable' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The bounded provider fake belongs to its production-controller test.
final class DashboardRepositoryConfirmProvider implements RepositoryProvider, ProviderCredentialPolicySupplier {

	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

	public int $resolve_calls                                        = 0;
	public int $prepare_calls                                        = 0;
	public ?\RAN\RepositoryProvider\RepositoryLookupRequest $request = null;

	/** A null locator makes the lookup fail. */
	public function __construct(
		private readonly ?string $locator,
		private readonly ?string $repository_id,
		private readonly ?string $prepare_failure = null
	) {
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata(
			ProviderCode::parse( 'gh' ),
			'GitHub',
			'https://example.test/',
			'Owner',
			new ProviderAdminMetadata(
				array(),
				array(),
				navigation: new \RAN\RepositoryProvider\Admin\ProviderNavigationPlacement(
					\RAN\RepositoryProvider\Admin\ProviderNavigationPlacement::GIT_HOST,
					100
				)
			)
		);
	}

	public function get_credential_policy(): \RAN\RepositoryProvider\ProviderCredentialPolicy {
		return ShippedSecretPolicyCatalog::create()->credential_policy( ProviderCode::parse( 'gh' ) );
	}

	public function resolve_repository( \RAN\RepositoryProvider\RepositoryLookupRequest $request ): \RAN\RepositoryProvider\RepositoryDescriptor {
		++$this->resolve_calls;
		$this->request = $request;
		if ( null === $this->locator || null === $this->repository_id ) {
			throw new RuntimeException( 'Lookup fixture failure.', 503 );
		}

		return new \RAN\RepositoryProvider\RepositoryDescriptor( ProviderCode::parse( 'gh' ), $this->locator, 'example', $this->repository_id, false, 'main', null );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		unset( $request );
		++$this->prepare_calls;
		if ( null !== $this->prepare_failure ) {
			throw new \RAN\RepositoryProvider\ProviderRequestFailed( new \RAN\RepositoryProvider\ProviderFailure( $this->prepare_failure, 409 ) );
		}

		return new class() implements PreparedArchive {
			public function get_url(): string {
				return 'https://example.test/archive.zip';
			}

			public function get_resolved_ref(): string {
				return str_repeat( 'a', 40 );
			}

			public function verify_current_head(): void {
			}

			public function cleanup(): void {
			}
		};
	}
}
