<?php
/**
 * Focused headless unit tests for collaborators extracted from Dashboard, Dispatcher, and ProviderSettingsPresenter.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\Admin\DashboardRequestNormalizer;
use RAN\Admin\GeneralSettingsAdminService;
use RAN\Admin\PackageEditCheckCoordinator;
use RAN\Admin\PackageInstallContextService;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\PackageRepositoryBranchCheckService;
use RAN\Admin\ProviderProfileListPresenter;
use RAN\Admin\ProviderRepositoryInventoryPresenter;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\RepositoryBranchCheckEvidenceStore;
use RAN\Admin\SettingsAdminController;
use RAN\Admin\TroubleshootingAdminController;
use RAN\Dashboard;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\WordPress\WordPressUpdaterLock;

final class AdminDecomposedServicesTest extends TestCase {
	#[Before]
	public function set_up_test_capabilities(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
			'update_plugins'   => true,
			'update_themes'    => true,
			'install_plugins'  => true,
			'install_themes'   => true,
		);
	}

	#[After]
	public function tear_down_test_capabilities(): void {
		unset( $GLOBALS['ran_booster_test_capabilities'] );
	}

	public function test_dashboard_request_normalizer_bounds_routes_filters_and_flags(): void {
		self::assertSame( 'gh', DashboardRequestNormalizer::normalize_tab_key( '  GH  ' ) );
		self::assertSame( '', DashboardRequestNormalizer::normalize_tab_key( array( 'gh' ) ) );

		self::assertSame(
			array(
				'view' => 'overview',
				'task' => 'repositories',
			),
			DashboardRequestNormalizer::requested_provider_route( array() )
		);
		self::assertNull( DashboardRequestNormalizer::requested_provider_route( array( 'view' => 'unknown' ) ) );
		self::assertNull( DashboardRequestNormalizer::requested_provider_route( array( 'panel' => 'unknown' ) ) );

		$provider_list = DashboardRequestNormalizer::requested_provider_list_state(
			array(
				's'        => '  token  ',
				'kind'     => 'pat',
				'scope'    => 'owner',
				'status'   => 'ready',
				'orderby'  => 'invalid-column',
				'order'    => 'DESC',
				'paged'    => '0',
				'per_page' => '999',
			)
		);
		self::assertSame( 'token', $provider_list['search'] );
		self::assertSame( 'name', $provider_list['orderby'] );
		self::assertSame( 'desc', $provider_list['order'] );
		self::assertSame( 1, $provider_list['paged'] );
		self::assertSame( 20, $provider_list['per_page'] );

		$pkg_args = DashboardRequestNormalizer::package_list_query_arguments(
			array(
				's'         => 'alpha',
				'provider'  => 'gh',
				'source'    => 'branch',
				'policy'    => 'automatic',
				'attention' => 'paused',
			)
		);
		self::assertSame(
			array(
				's'         => 'alpha',
				'provider'  => 'gh',
				'source'    => 'branch',
				'policy'    => 'automatic',
				'attention' => 'paused',
			),
			$pkg_args
		);
		self::assertSame(
			array(),
			DashboardRequestNormalizer::package_return_context(
				'plugin',
				array(
					'return_type' => 'theme',
					'return_s'    => 'alpha',
				)
			)
		);
		self::assertSame(
			array( 's' => 'alpha' ),
			DashboardRequestNormalizer::package_return_context(
				'plugin',
				array(
					'return_type' => 'plugin',
					'return_s'    => 'alpha',
				)
			)
		);

		self::assertSame( 'branch', DashboardRequestNormalizer::requested_package_source_view( array( 'source_view' => 'branch' ) ) );
		self::assertSame( '', DashboardRequestNormalizer::requested_package_source_view( array( 'source_view' => 'other' ) ) );
		self::assertTrue( DashboardRequestNormalizer::requested_advanced_settings_open( array( 'source_view' => 'release_asset' ) ) );
		self::assertSame( 'cred_01', DashboardRequestNormalizer::requested_credential_saved( array( 'credential_saved' => 'cred_01' ) ) );
		self::assertSame(
			'',
			DashboardRequestNormalizer::requested_credential_saved(
				array(
					'credential_saved' => 'cred_01',
					'return_mode'      => 'replace',
				)
			)
		);
		self::assertTrue( DashboardRequestNormalizer::requested_open_picker( array( 'open_picker' => '1' ), array() ) );
		self::assertFalse( DashboardRequestNormalizer::requested_open_picker( array( 'open_picker' => '1' ), array( 'ran_booster' => array() ) ) );

		self::assertTrue(
			DashboardRequestNormalizer::has_canonical_query_flag(
				'general_saved',
				'1',
				array( 'general_saved' => '1' ),
				array( 'QUERY_STRING' => 'page=ran-booster-settings&general_saved=1' )
			)
		);
		self::assertFalse(
			DashboardRequestNormalizer::has_canonical_query_flag(
				'general_saved',
				'1',
				array( 'general_saved' => '1' ),
				array( 'QUERY_STRING' => 'page=ran-booster-settings&general.saved=1' )
			)
		);
	}

	public function test_branch_check_service_refuses_release_packages_and_confirms_repository_identity(): void {
		$provider = new ExternalFixtureProvider( 'gh' );
		$registry = new ProviderRegistry( array( $provider ) );

		$service = new PackageRepositoryBranchCheckService(
			$registry,
			new InMemoryPublicRepositoryLookupProfileStore(),
			new RepositoryBranchCheckEvidenceStore(),
			new WordPressUpdaterLock()
		);

		$release_package = $this->package( 'rel/rel.php', 'gh', 'owner/repo', 'repo-1', PackageSource::RELEASE_ASSET );
		self::assertSame( 'unable_to_check', $service->check( 'plugin', $release_package ) );
		self::assertNull( $service->evidence( 'plugin', $release_package ) );

		$different_package = $this->package( 'diff/diff.php', 'gh', 'owner/repo', 'different-id', PackageSource::BRANCH );
		$confirmation      = $service->confirm_repository( $different_package );
		self::assertSame( 'different', $confirmation['outcome'] );
		self::assertSame( 'fixture:owner/repo', $confirmation['repository_id'] ?? null );

		$current_package = $this->package( 'cur/cur.php', 'gh', 'owner/repo', 'fixture:owner/repo', PackageSource::BRANCH );
		self::assertSame( array( 'outcome' => 'current' ), $service->confirm_repository( $current_package ) );

		$missing_provider_package = $this->package( 'miss/miss.php', 'missing', 'owner/repo', 'id-1', PackageSource::BRANCH );
		self::assertSame( array( 'outcome' => 'unavailable' ), $service->confirm_repository( $missing_provider_package ) );
	}

	public function test_repository_inventory_presenter_groups_repositories_conflicts_and_retention(): void {
		$branch_pkg  = $this->package( 'alpha/alpha.php', 'gh', 'Owner/Alpha', 'repo-1', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );
		$release_pkg = $this->package( 'beta/beta.php', 'gh', 'Owner/Alpha', 'repo-1', PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL );
		$conflict_a  = $this->package( 'one/one.php', 'gh', 'Owner/Conflict', 'repo-a', PackageSource::BRANCH );
		$conflict_b  = $this->package( 'two/two.php', 'gh', 'owner/conflict', 'repo-b', PackageSource::BRANCH );

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( $branch_pkg, $release_pkg, $conflict_a, $conflict_b ) );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$provider = new ExternalFixtureProvider( 'gh' );
		$secrets  = $this->createStub( SecretsFile::class );
		$secrets->method( 'webhook_profiles' )->willReturn( array() );

		$inventory = new ProviderRepositoryInventoryPresenter(
			new ProviderRegistry( array( $provider ) ),
			$secrets,
			$plugins,
			$themes
		);

		$preloaded = $inventory->try_provider_packages( 'gh' );
		self::assertNotNull( $preloaded );
		$all    = $inventory->managed_repositories( 'gh', $provider, false, $preloaded );
		$branch = $inventory->managed_repositories( 'gh', $provider, true, $preloaded );

		self::assertTrue( $all['available'] );
		self::assertSame( array( 'owner' ), $all['owners'] );
		$by_id = array();
		foreach ( $all['repositories'] as $repo ) {
			$by_id[ $repo['repository_id'] ] = $repo;
		}
		self::assertSame( 'mixed', $by_id['repo-1']['source'] ?? null );
		self::assertSame( 2, $by_id['repo-1']['package_count'] );
		self::assertTrue( (bool) ( $by_id['repo-1']['has_automatic_branch_consumer'] ?? false ) );
		self::assertTrue( (bool) ( $by_id['repo-a']['identity_conflict'] ?? false ) );

		$branch_by_id = array();
		foreach ( $branch['repositories'] as $repo ) {
			$branch_by_id[ $repo['repository_id'] ] = $repo;
		}
		self::assertSame( 'branch', $branch_by_id['repo-1']['source'] ?? null );
		self::assertSame( 1, $branch_by_id['repo-1']['package_count'] );

		self::assertTrue( $inventory->has_repository_identity_conflict( $conflict_a ) );
		self::assertFalse( $inventory->has_repository_identity_conflict( $branch_pkg ) );

		self::assertNull( $inventory->build_package_webhook_retention( $branch_pkg ) );
		$retention = $inventory->build_package_webhook_retention( $release_pkg );
		self::assertNotNull( $retention );
		self::assertTrue( $retention['available'] );
		self::assertSame( 'repo-1', $retention['repository_id'] );
	}

	public function test_profile_list_presenter_projects_filtered_tables_summaries_and_explicit_query_confirm(): void {
		$presenter  = new ProviderProfileListPresenter();
		$projection = $presenter->project(
			array(
				'provider'              => array(
					'code'             => 'gh',
					'label'            => 'GitHub',
					'owner_label'      => 'Owner',
					'credential_kinds' => array(
						array(
							'code'        => 'pat',
							'label'       => 'Personal access token',
							'short_label' => 'PAT',
							'fields'      => array(),
						),
					),
					'webhook_scopes'   => array(
						array(
							'code'  => 'repository',
							'label' => 'Repository',
						),
					),
					'capabilities'     => array(
						'webhooks'          => true,
						'webhook_lifecycle' => false,
					),
				),
				'provider_view'         => 'credentials',
				'provider_list_state'   => DashboardRequestNormalizer::requested_provider_list_state( array( 's' => 'alpha' ) ),
				'credential_profiles'   => array(
					array(
						'id'            => 'cred_alpha',
						'label'         => 'Alpha Token',
						'kind'          => 'pat',
						'configured'    => true,
						'editable'      => true,
						'source'        => 'file',
						'configuration' => array(),
						'expiry_status' => array(
							'stage'       => 'future',
							'badge_label' => 'Active',
							'badge_tone'  => 'neutral',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 0,
							'packages'  => array(),
						),
					),
					array(
						'id'            => 'cred_beta',
						'label'         => 'Beta Token',
						'kind'          => 'pat',
						'configured'    => true,
						'editable'      => true,
						'source'        => 'file',
						'configuration' => array(),
						'expiry_status' => array(
							'stage'       => 'future',
							'badge_label' => 'Active',
							'badge_tone'  => 'neutral',
						),
						'usage'         => array(
							'available' => true,
							'total'     => 0,
							'packages'  => array(),
						),
					),
				),
				'webhook_profiles'      => array(),
				'automaticPackageCount' => 1,
			),
			array(
				'ran_booster_confirm' => 'delete-credential',
				'confirm_id'          => 'cred_alpha',
			)
		);

		self::assertSame( 2, $projection['credential_row_count'] );
		self::assertCount( 1, $projection['credential_list']['rows'] );
		self::assertSame( 'cred_alpha', $projection['credential_list']['rows'][0]['id'] );
		self::assertSame( 'attention', $projection['webhook_summary']['tone'] );
		self::assertIsArray( $projection['provider_confirm_action'] );
		self::assertSame( 'delete-credential', $projection['provider_confirm_action']['kind'] );
		self::assertSame( 'Delete Alpha Token?', $projection['provider_confirm_action']['heading'] );
	}

	public function test_general_settings_admin_service_rejects_malformed_saves_and_projects_storage(): void {
		$service = new GeneralSettingsAdminService();

		$invalid = $service->save( array( 'scope' => 'unknown' ), dirname( __DIR__, 2 ) . '/ran-booster.php', '1.0.0' );
		self::assertFalse( $invalid['saved'] );
		self::assertTrue( $invalid['save_level_error'] );
		self::assertNotNull( $invalid['feedback'] );

		self::assertStringContainsString( 'did not complete successfully', $service->check_core_updates() );

		$healthy    = SecretsStorageProvisioningResult::storage_healthy( '/tmp/secrets.json', SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL );
		$actionable = SecretsStorageProvisioningResult::setup_available( '/tmp/secrets.json' );
		$summary    = $service->storage_summary( $healthy, 'https://example.test/settings#storage' );
		self::assertNotNull( $summary );
		self::assertSame( 'storage_healthy', $summary['status'] );
		self::assertSame( 'healthy', $service->storage_installation_projection( $healthy, 'https://example.test/settings#storage' )['state'] );
		self::assertSame( 'https://example.test/settings#storage', $service->storage_installation_projection( $actionable, 'https://example.test/settings#storage' )['url'] ?? null );
		self::assertSame( 'unknown', $service->storage_installation_projection( null, 'https://example.test/settings#storage' )['state'] );
	}

	public function test_package_install_context_service_resolves_connect_prefill_with_update_uri_precedence(): void {
		$service    = new PackageInstallContextService();
		$connection = $service->requested_connection(
			'plugin',
			array(
				array(
					'identifier' => 'acme/acme.php',
					'eligible'   => true,
					'provider'   => 'gh',
					'repository' => 'acme-org/canonical-repo',
				),
			),
			array(
				'connect'      => 'acme/acme.php',
				'provider'     => 'bb',
				'repository'   => 'other/repo',
				'subdirectory' => 'packages/acme',
			)
		);

		self::assertSame(
			array(
				'connect_identifier'   => 'acme/acme.php',
				'connect_repository'   => 'acme-org/canonical-repo',
				'connect_provider'     => 'gh',
				'connect_subdirectory' => 'packages/acme',
			),
			$connection
		);
		self::assertSame( array(), $service->requested_connection( 'plugin', array(), array( 'connect' => '../escape.php' ) ) );
	}

	public function test_package_edit_check_coordinator_validates_confirm_results_inventory_and_recovery(): void {
		self::assertNull( PackageEditCheckCoordinator::validated_confirm_result( 'not-an-array' ) );
		self::assertNull( PackageEditCheckCoordinator::validated_confirm_result( array( 'outcome' => 'bogus' ) ) );
		self::assertSame(
			array(
				'outcome'       => 'different',
				'repository'    => 'owner/new',
				'repository_id' => '99',
			),
			PackageEditCheckCoordinator::validated_confirm_result(
				array(
					'outcome'       => 'different',
					'repository'    => 'owner/new',
					'repository_id' => '99',
				)
			)
		);

		$presenter   = new ProviderSettingsPresenter(
			new ProviderRegistry(),
			$this->createStub( SecretsFile::class ),
			new CredentialUsageReader()
		);
		$coordinator = new PackageEditCheckCoordinator( $presenter );

		self::assertSame(
			array( 'repo-1', 'repo-3' ),
			$coordinator->repository_ids_from_inventory(
				array(
					'repositories' => array(
						array(
							'source'        => 'branch',
							'repository_id' => 'repo-1',
						),
						array(
							'source'        => 'release_asset',
							'repository_id' => 'repo-2',
						),
						array(
							'source'        => 'mixed',
							'repository_id' => 'repo-3',
						),
					),
				)
			)
		);

		$empty_recovery = $coordinator->recovery_view_data( PackagePagePresenter::plugin(), '' );
		self::assertSame( 'unknown', $empty_recovery['recovery_state'] );

		$blocked_recovery = $coordinator->recovery_view_data( PackagePagePresenter::plugin(), '../bad.php' );
		self::assertSame( 'blocked', $blocked_recovery['recovery_state'] );
		self::assertNotNull( $blocked_recovery['recovery_blocker'] );
	}

	public function test_settings_and_troubleshooting_controllers_ignore_non_post_requests(): void {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_save_general_settings' );
		$dashboard->expects( self::never() )->method( 'post_run_troubleshooting' );
		$dashboard->expects( self::never() )->method( 'post_generate_support_report' );

		$never_called = static function (): never {
			self::fail( 'Transport callback must not run on non-POST requests.' );
		};
		$noop_nonce   = static function (): void {
			self::fail( 'Nonce check must not run on non-POST requests.' );
		};

		$settings = new SettingsAdminController( $dashboard, null, $never_called, $noop_nonce, $never_called );
		$settings->handle( 'save-general-settings', array( 'action' => 'save-general-settings' ), false, false );
		$settings->handle( 'create-secure-storage', array( 'action' => 'create-secure-storage' ), false, false );
		$settings->handle( 'unknown-action', array( 'action' => 'unknown-action' ), true, false );

		$troubleshooting = new TroubleshootingAdminController( $dashboard, null, $never_called, $noop_nonce, $never_called, $never_called );
		$troubleshooting->handle( 'run-troubleshooting', array( 'action' => 'run-troubleshooting' ), false, false );
		$troubleshooting->handle( 'manage-debug-capture', array( 'action' => 'manage-debug-capture' ), false, false );
		$troubleshooting->handle( 'unknown-action', array( 'action' => 'unknown-action' ), true, false );
	}

	private function package(
		string $identifier,
		string $provider,
		string $repository,
		string $repository_id,
		PackageSource $source,
		DeploymentPolicy $policy = DeploymentPolicy::MANUAL
	): Package {
		$plugin = Plugin::from_wp_array(
			$identifier,
			array(
				'Name'        => 'Fixture ' . $identifier,
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => 'Fixture',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Fixture ' . $identifier,
				'AuthorName'  => 'Fixture',
			)
		);
		$plugin->set_repository( new ManagedRepository( $provider, $repository, $repository_id, 'main', false, null ) );
		if ( ! str_contains( $repository_id, ':' ) && ! str_contains( $repository_id, '/' ) ) {
			$plugin->set_adoption_token( $provider . ':' . $repository_id . ':11111111-1111-4111-8111-111111111111' );
		}
		$plugin->set_source( $source, 1 );
		$plugin->set_deployment_policy( $policy );

		return $plugin;
	}
}
