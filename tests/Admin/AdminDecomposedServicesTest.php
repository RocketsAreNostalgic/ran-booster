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
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RAN\Admin\GeneralSettingsAdminService;
use RAN\Admin\PackageEditCheckCoordinator;
use RAN\Admin\PackagePagePresenter;
use RAN\Admin\PackageRepositoryBranchCheckService;
use RAN\Admin\ProviderProfileListPresenter;
use RAN\Admin\ProviderRepositoryInventoryPresenter;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\SettingsAdminController;
use RAN\Admin\TroubleshootingAdminController;
use RAN\Dashboard;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryWebUrlResolver;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\WordPress\WordPressUpdaterLock;

final class AdminDecomposedServicesTest extends TestCase {
	use AssertsMarkupStrings;
	use CapturesBoosterLog;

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

	public function test_dashboard_static_route_helpers_bound_tab_keys_and_provider_routes(): void {
		self::assertSame( 'gh', Dashboard::normalize_tab_key( '  GH  ' ) );
		self::assertSame( '', Dashboard::normalize_tab_key( array( 'gh' ) ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test fixture preserves and restores read-only route query input.
		$previous_get = $_GET;
		try {
			$_GET = array();
			self::assertSame(
				array(
					'view' => 'overview',
					'task' => 'repositories',
				),
				Dashboard::requested_provider_route()
			);
			$_GET = array( 'view' => 'unknown' );
			self::assertNull( Dashboard::requested_provider_route() );
			$_GET = array( 'panel' => 'unknown' );
			self::assertNull( Dashboard::requested_provider_route() );
		} finally {
			$_GET = $previous_get;
		}
	}

	public function test_branch_check_service_refuses_release_packages_and_confirms_repository_identity(): void {
		$service = $this->branch_check_service( new ExternalFixtureProvider( 'gh' ) );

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

	public function test_branch_check_confirm_repository_logs_provider_failure_metadata_secret_free(): void {
		$canary = 'ghp_secret_confirm_canary_' . str_repeat( '1', 10 );
		$inner  = new ExternalFixtureProvider( 'gh' );
		/** @var RepositoryProvider&ProviderCredentialPolicySupplier&Stub $provider */
		$provider = $this->createStubForIntersectionOfInterfaces( array( RepositoryProvider::class, ProviderCredentialPolicySupplier::class ) );
		$provider->method( 'get_metadata' )->willReturn( $inner->get_metadata() );
		$provider->method( 'get_credential_policy' )->willReturn( $inner->get_credential_policy() );
		$provider->method( 'resolve_repository' )->willThrowException(
			new ProviderRequestFailed(
				new ProviderFailure( 'rate_limited', 429, 120, source_code: 'rate_limit_exceeded' ),
				new \RuntimeException( $canary )
			)
		);

		$service = $this->branch_check_service( $provider );
		$package = $this->package( 'cur/cur.php', 'gh', 'owner/repo', 'repo-1', PackageSource::BRANCH );

		$this->start_log_capture();
		try {
			self::assertSame( array( 'outcome' => 'unavailable' ), $service->confirm_repository( $package ) );
			$lines = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		$joined = implode( "\n", $lines );
		self::assert_contains_all(
			$joined,
			array(
				'repository identity confirmation failed',
				'"reason":"rate_limited"',
				'"http_status":429',
				'"retry_after":120',
				'"source_code":"rate_limit_exceeded"',
			)
		);
		self::assertStringNotContainsString( 'ghp_secret_confirm_canary', $joined );
	}

	public function test_repository_inventory_presenter_encodes_nested_group_repository_urls_per_segment(): void {
		$nested_pkg = $this->package( 'site/site.php', 'gl', 'group/subgroup/site', 'repo-gl-1', PackageSource::BRANCH );
		$provider   = new ExternalFixtureProvider( 'gl' );
		$inventory  = $this->inventory_presenter( array( $nested_pkg ), $provider );

		$all = $inventory->managed_repositories( 'gl', $provider, false );
		self::assertTrue( $all['available'] );
		self::assertCount( 1, $all['repositories'] );
		self::assertSame(
			rtrim( $provider->get_metadata()->repository_url_base, '/' ) . '/group/subgroup/site',
			$all['repositories'][0]['repository_url'] ?? null
		);
	}

	public function test_repository_inventory_presenter_resolves_default_credential_for_private_packages_and_omits_unresolved_urls(): void {
		$private_pkg      = $this->package( 'priv/priv.php', 'gl', 'group/team/priv', 'repo-gl-priv', PackageSource::BRANCH, DeploymentPolicy::MANUAL, true );
		$public_pkg       = $this->package( 'pub/pub.php', 'gl', 'group/team/pub', 'repo-gl-pub', PackageSource::BRANCH, DeploymentPolicy::MANUAL, false );
		$inner            = new ExternalFixtureProvider( 'gl' );
		$seen_credentials = array();
		/** @var RepositoryProvider&ProviderCredentialPolicySupplier&RepositoryWebUrlResolver&Stub $provider */
		$provider = $this->createStubForIntersectionOfInterfaces( array( RepositoryProvider::class, ProviderCredentialPolicySupplier::class, RepositoryWebUrlResolver::class ) );
		$provider->method( 'get_metadata' )->willReturn( $inner->get_metadata() );
		$provider->method( 'get_credential_policy' )->willReturn( $inner->get_credential_policy() );
		$provider->method( 'repository_web_url' )->willReturnCallback(
			static function ( string $locator, string $provider_repository_id = '', ?string $credential_id = null ) use ( &$seen_credentials ): ?string {
				unset( $provider_repository_id );
				$seen_credentials[ $locator ] = $credential_id;

				return SecretsFile::CONSTANT_PROFILE === $credential_id
					? 'https://git.internal.test/gitlab/' . $locator
					: null;
			}
		);
		$provider->method( 'repository_webhook_settings_url' )->willReturn( null );

		$profiles = array(
			'cred_default_gl' => array(
				'id'         => 'cred_default_gl',
				'configured' => true,
			),
		);
		$secrets  = $this->createStub( SecretsFile::class );
		$secrets->method( 'webhook_profiles' )->willReturn( array() );
		$secrets->method( 'credential_profiles' )->willReturnCallback(
			static function ( \RAN\RepositoryProvider\ProviderCode|string $code ) use ( &$profiles ): array {
				return 'gl' === (string) $code ? $profiles : array();
			}
		);

		$inventory = $this->inventory_presenter( array( $private_pkg, $public_pkg ), $provider, $secrets );

		// A sole saved file credential must not be resolved implicitly for a Default private package.
		$by_id = self::index_repositories_by_id( $inventory->managed_repositories( 'gl', $provider, false ) );
		self::assertArrayHasKey( 'group/team/priv', $seen_credentials );
		self::assertNull( $seen_credentials['group/team/priv'] );
		self::assertNull( $by_id['repo-gl-priv']['repository_url'] ?? null );

		// A configured deployment constant resolves as the default credential for private packages only.
		$profiles[ SecretsFile::CONSTANT_PROFILE ] = array(
			'id'         => SecretsFile::CONSTANT_PROFILE,
			'configured' => true,
		);
		$by_id                                     = self::index_repositories_by_id( $inventory->managed_repositories( 'gl', $provider, false ) );

		self::assertSame( SecretsFile::CONSTANT_PROFILE, $seen_credentials['group/team/priv'] ?? null );
		self::assertArrayHasKey( 'group/team/pub', $seen_credentials );
		self::assertNull( $seen_credentials['group/team/pub'] );
		self::assertSame( 'https://git.internal.test/gitlab/group/team/priv', $by_id['repo-gl-priv']['repository_url'] ?? null );
		self::assertNull( $by_id['repo-gl-pub']['repository_url'] ?? null );
	}

	public function test_repository_inventory_presenter_groups_repositories_conflicts_and_retention(): void {
		$branch_pkg  = $this->package( 'alpha/alpha.php', 'gh', 'Owner/Alpha', 'repo-1', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );
		$release_pkg = $this->package( 'beta/beta.php', 'gh', 'Owner/Alpha', 'repo-1', PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL );
		$conflict_a  = $this->package( 'one/one.php', 'gh', 'Owner/Conflict', 'repo-a', PackageSource::BRANCH );
		$conflict_b  = $this->package( 'two/two.php', 'gh', 'owner/conflict', 'repo-b', PackageSource::BRANCH );
		$provider    = new ExternalFixtureProvider( 'gh' );
		$inventory   = $this->inventory_presenter( array( $branch_pkg, $release_pkg, $conflict_a, $conflict_b ), $provider );

		$preloaded = $inventory->try_provider_packages( 'gh' );
		self::assertNotNull( $preloaded );
		$all    = $inventory->managed_repositories( 'gh', $provider, false, $preloaded );
		$branch = $inventory->managed_repositories( 'gh', $provider, true, $preloaded );

		self::assertTrue( $all['available'] );
		self::assertSame( array( 'owner' ), $all['owners'] );
		$by_id = self::index_repositories_by_id( $all );
		self::assertSame( 'mixed', $by_id['repo-1']['source'] ?? null );
		self::assertSame( 2, $by_id['repo-1']['package_count'] );
		self::assertTrue( (bool) ( $by_id['repo-1']['has_automatic_branch_consumer'] ?? false ) );
		self::assertTrue( (bool) ( $by_id['repo-a']['identity_conflict'] ?? false ) );

		$branch_by_id = self::index_repositories_by_id( $branch );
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
		$credential_profile = static fn ( string $id, string $label ): array => array(
			'id'            => $id,
			'label'         => $label,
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
		);

		$projection = ( new ProviderProfileListPresenter() )->project(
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
				'provider_list_state'   => array(
					'search'   => 'alpha',
					'kind'     => '',
					'scope'    => '',
					'status'   => '',
					'orderby'  => 'name',
					'order'    => 'asc',
					'paged'    => 1,
					'per_page' => 20,
				),
				'credential_profiles'   => array(
					$credential_profile( 'cred_alpha', 'Alpha Token' ),
					$credential_profile( 'cred_beta', 'Beta Token' ),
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
		$service = new GeneralSettingsAdminService(
			$this->createStub( PluginRepository::class ),
			$this->createStub( ThemeRepository::class )
		);

		$invalid = $service->save( array( 'scope' => 'unknown' ), dirname( __DIR__, 2 ) . '/ran-booster.php', '1.0.0' );
		self::assertFalse( $invalid['saved'] );
		self::assertTrue( $invalid['save_level_error'] );
		self::assertNotNull( $invalid['feedback'] );
		self::assertFalse( $service->check_core_updates() );

		$url        = 'https://example.test/settings#storage';
		$healthy    = SecretsStorageProvisioningResult::storage_healthy( '/tmp/secrets.json', SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL );
		$actionable = SecretsStorageProvisioningResult::setup_available( '/tmp/secrets.json' );
		$summary    = $service->storage_summary( $healthy, $url );
		self::assertNotNull( $summary );
		self::assertSame( 'storage_healthy', $summary['status'] );
		self::assertSame( 'healthy', $service->storage_installation_projection( $healthy, $url )['state'] );
		self::assertSame( $url, $service->storage_installation_projection( $actionable, $url )['url'] ?? null );
		self::assertSame( 'unknown', $service->storage_installation_projection( null, $url )['state'] );
	}

	public function test_package_edit_check_coordinator_validates_confirm_results_inventory_and_recovery(): void {
		$different = array(
			'outcome'       => 'different',
			'repository'    => 'owner/new',
			'repository_id' => '99',
		);
		self::assertNull( PackageEditCheckCoordinator::validated_confirm_result( 'not-an-array' ) );
		self::assertNull( PackageEditCheckCoordinator::validated_confirm_result( array( 'outcome' => 'bogus' ) ) );
		self::assertSame( $different, PackageEditCheckCoordinator::validated_confirm_result( $different ) );

		$presenter = new ProviderSettingsPresenter(
			new ProviderRegistry(),
			$this->createStub( SecretsFile::class ),
			new CredentialUsageReader()
		);
		$plugins   = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willThrowException( new \RAN\Storage\PluginNotFound() );
		$coordinator = new PackageEditCheckCoordinator(
			$presenter->branch_checks(),
			$presenter->inventory(),
			$plugins,
			$this->createStub( ThemeRepository::class )
		);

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

		$unexpected_calls = array();
		$record_transport = static function () use ( &$unexpected_calls ): never {
			$unexpected_calls[] = 'transport';
			throw new \LogicException( 'Transport callback must not run on non-POST requests.' );
		};
		$record_nonce     = static function () use ( &$unexpected_calls ): void {
			$unexpected_calls[] = 'nonce';
		};

		$settings = new SettingsAdminController( $dashboard, null, $record_transport, $record_nonce, $record_transport );
		$settings->handle( 'save-general-settings', array( 'action' => 'save-general-settings' ), false, false );
		$settings->handle( 'create-secure-storage', array( 'action' => 'create-secure-storage' ), false, false );
		$settings->handle( 'unknown-action', array( 'action' => 'unknown-action' ), true, false );

		$troubleshooting = new TroubleshootingAdminController( $dashboard, null, $record_transport, $record_nonce, $record_transport, $record_transport );
		$troubleshooting->handle( 'run-troubleshooting', array( 'action' => 'run-troubleshooting' ), false, false );
		$troubleshooting->handle( 'manage-debug-capture', array( 'action' => 'manage-debug-capture' ), false, false );
		$troubleshooting->handle( 'unknown-action', array( 'action' => 'unknown-action' ), true, false );

		self::assertSame( array(), $unexpected_calls );
	}

	public function test_troubleshooting_controller_accepts_omitted_or_empty_provider_and_rejects_invalid_provider(): void {
		$captured         = array();
		$unexpected_calls = array();
		$dashboard        = $this->createMock( Dashboard::class );
		$dashboard->expects( self::exactly( 2 ) )
			->method( 'post_run_troubleshooting' )
			->willReturnCallback(
				static function ( array $payload ) use ( &$captured ): void {
					$captured[] = $payload;
				}
			);
		$record_transport = static function () use ( &$unexpected_calls ): never {
			$unexpected_calls[] = 'transport';
			throw new \LogicException( 'Unexpected redirect or HTMX response.' );
		};
		$noop_nonce       = static function (): void {};

		$controller = new TroubleshootingAdminController( $dashboard, null, $record_transport, $noop_nonce, $record_transport, $record_transport );
		$payloads   = array(
			array( 'action' => 'run-troubleshooting' ),
			array(
				'action'   => 'run-troubleshooting',
				'provider' => '   ',
			),
			// Non-string, oversized, or control-character provider values remain rejected.
			array(
				'action'   => 'run-troubleshooting',
				'provider' => array( 'gh' ),
			),
			array(
				'action'   => 'run-troubleshooting',
				'provider' => str_repeat( 'a', 33 ),
			),
		);
		foreach ( $payloads as $payload ) {
			$controller->handle( 'run-troubleshooting', $payload, true, false );
		}

		self::assertSame( array(), $unexpected_calls );
		$expected_empty = array(
			'provider'      => null,
			'credential_id' => null,
			'repository'    => null,
		);
		self::assertSame( array( $expected_empty, $expected_empty ), $captured );
	}

	private function branch_check_service( RepositoryProvider $provider ): PackageRepositoryBranchCheckService {
		return new PackageRepositoryBranchCheckService(
			new ProviderRegistry( array( $provider ) ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new RepositoryBranchCheckEvidenceStore(),
			new WordPressUpdaterLock()
		);
	}

	/** @param list<Package> $plugins_list */
	private function inventory_presenter( array $plugins_list, RepositoryProvider $provider, ?SecretsFile $secrets = null ): ProviderRepositoryInventoryPresenter {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( $plugins_list );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		if ( null === $secrets ) {
			$secrets = $this->createStub( SecretsFile::class );
			$secrets->method( 'webhook_profiles' )->willReturn( array() );
		}

		return new ProviderRepositoryInventoryPresenter(
			new ProviderRegistry( array( $provider ) ),
			$secrets,
			$plugins,
			$themes
		);
	}

	/**
	 * @param array{repositories: list<array<string, mixed>>} $inventory
	 * @return array<string, array<string, mixed>>
	 */
	private static function index_repositories_by_id( array $inventory ): array {
		$by_id = array();
		foreach ( $inventory['repositories'] as $repo ) {
			$by_id[ (string) $repo['repository_id'] ] = $repo;
		}

		return $by_id;
	}

	private function package(
		string $identifier,
		string $provider,
		string $repository,
		string $repository_id,
		PackageSource $source,
		DeploymentPolicy $policy = DeploymentPolicy::MANUAL,
		bool $is_private = false
	): Package {
		$plugin = Plugin::from_wp_array(
			$identifier,
			array(
				'Name'    => 'Fixture ' . $identifier,
				'Version' => '1.0.0',
			)
		);
		$plugin->set_repository( new ManagedRepository( $provider, $repository, $repository_id, 'main', $is_private, null ) );
		if ( ! str_contains( $repository_id, ':' ) && ! str_contains( $repository_id, '/' ) ) {
			$plugin->set_adoption_token( $provider . ':' . $repository_id . ':11111111-1111-4111-8111-111111111111' );
		}
		$plugin->set_source( $source, 1 );
		$plugin->set_deployment_policy( $policy );

		return $plugin;
	}
}
