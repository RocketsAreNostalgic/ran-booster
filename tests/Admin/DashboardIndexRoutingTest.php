<?php
/**
 * Dashboard tab routing, navigation, overview notices, GitHub visibility, add-on tabs, and portability projection tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Admin\AdminAddOnRegistry;
use RAN\Admin\AdminAddOnTab;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\DevelopmentSafetyNoticeController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Dashboard;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Admin\DashboardRouting\DashboardIndexRoutingTestCase;
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use ReflectionMethod;

final class DashboardIndexRoutingTest extends DashboardIndexRoutingTestCase {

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
}
