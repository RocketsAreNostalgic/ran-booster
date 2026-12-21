<?php
/**
 * Dashboard tab routing, add-on collision, closed not-found views, local dev safety notice, and overview projection tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Admin\{AdminAddOnRegistry, AdminAddOnTab, CredentialExpiryNotice, CredentialExpiryReminder, DevelopmentSafetyNoticeController, NoticePreference};
use RAN\Dashboard;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\{SecretsFile, SecretsStorageProvisioner, SecretsStorageProvisioningResult};
use RAN\Tests\Admin\DashboardRouting\DashboardIndexRoutingTestCase;
use RAN\Tests\RepositoryProvider\Support\{ExternalFixtureProvider, ShippedSecretPolicyCatalog};
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use ReflectionMethod;

final class DashboardIndexRoutingTest extends DashboardIndexRoutingTestCase {

	public function test_development_safety_notice_dismissal_legacy_acks_and_canonical_predicates(): void {
		$dashboard = $this->dashboard( $this->throwing_secrets() );
		$show      = new ReflectionMethod( Dashboard::class, 'should_show_local_development_notice' );

		$GLOBALS['ran_booster_dashboard_test_environment_type'] = 'local';
		$GLOBALS['ran_booster_repository_admin_user_meta'][7][ DevelopmentSafetyNoticeController::USER_META_KEY ] = array(
			'events' => array(
				DevelopmentSafetyNoticeController::SURFACE_ONBOARDING => array_combine( array( 'event', 'mode' ), array( DevelopmentSafetyNoticeController::ONBOARDING_NOTICE_STATE, NoticePreference::MODE_DISMISS ) ),
			),
		);
		self::assertFalse( $show->invoke( $dashboard, true, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
		self::assertFalse( $show->invoke( $dashboard, false, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
		self::assertTrue( $show->invoke( $dashboard, true, DevelopmentSafetyNoticeController::SURFACE_INSTALL ) );

		$GLOBALS['ran_booster_dashboard_test_user_id'] = 8;
		self::assertTrue( $show->invoke( $dashboard, true, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
		self::assertFalse( $show->invoke( $dashboard, false, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );

		$GLOBALS['ran_booster_dashboard_test_user_id'] = 7;
		foreach ( array( '1', 'local-development-v2' ) as $legacy ) {
			$GLOBALS['ran_booster_repository_admin_user_meta'][7][ DevelopmentSafetyNoticeController::USER_META_KEY ] = $legacy;
			self::assertTrue( $show->invoke( $dashboard, true, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
			self::assertTrue( $show->invoke( $dashboard, true, DevelopmentSafetyNoticeController::SURFACE_INSTALL ) );
			self::assertFalse( $show->invoke( $dashboard, false, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
		}

		$onboarding_predicate = new ReflectionMethod( Dashboard::class, 'is_local_development_onboarding' );
		$install_predicate    = new ReflectionMethod( Dashboard::class, 'is_local_development_install' );
		$onboarding           = array_combine( array( 'tab', 'onboarding' ), array( 'overview', array( 'view' => 'onboarding' ) ) );
		try {
			$GLOBALS['ran_booster_test_home_url'] = 'https://site.test';
			self::assertTrue( $onboarding_predicate->invoke( $dashboard, 'index', $onboarding ) );
			self::assertFalse( $onboarding_predicate->invoke( $dashboard, 'index', array_combine( array( 'tab', 'onboarding' ), array( 'overview', array( 'view' => 'dashboard' ) ) ) ) );
			self::assertFalse( $onboarding_predicate->invoke( $dashboard, 'index', array( 'tab' => 'documentation' ) ) );
			self::assertFalse( $onboarding_predicate->invoke( $dashboard, 'index', array( 'tab' => 'overview' ) ) );
			self::assertFalse( $onboarding_predicate->invoke( $dashboard, 'packages/index', $onboarding ) );
			self::assertTrue( $install_predicate->invoke( $dashboard, 'packages/create' ) );
			self::assertFalse( $install_predicate->invoke( $dashboard, 'packages/index' ) );
			self::assertFalse( $install_predicate->invoke( $dashboard, 'packages/edit' ) );
			$GLOBALS['ran_booster_test_environment_type'] = 'production';
			self::assertFalse( $onboarding_predicate->invoke( $dashboard, 'index', $onboarding ) );
			self::assertFalse( $install_predicate->invoke( $dashboard, 'packages/create' ) );
		} finally {
			unset( $GLOBALS['ran_booster_test_home_url'], $GLOBALS['ran_booster_test_environment_type'] );
		}
	}

	public function test_overview_uses_request_snapshot_for_expiry_and_pathless_storage_summary(): void {
		$_GET['tab'] = 'overview';
		$providers   = new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ) ) );
		$secrets     = $this->createMock( SecretsFile::class );
		$secrets->expects( self::once() )->method( 'credential_profiles' )->with( 'gh' )->willReturn( array() );
		$notice    = new CredentialExpiryNotice( new CredentialExpiryReminder( $providers, $secrets, new InMemoryCredentialExpiryObservationStore() ) );
		$dashboard = $this->dashboard( $this->throwing_secrets(), credential_expiry_notice: $notice );
		$unknown   = array_combine( array( 'status', 'total', 'items' ), array( 'unknown', null, array() ) );
		self::assertSame( $unknown, $this->dashboard( $this->throwing_secrets() )->get_index()['data']['onboarding']['credential_expiry'] );
		self::assertSame( $unknown, $dashboard->get_index()['data']['onboarding']['credential_expiry'] );
		self::assertFalse( $notice->should_render() );
		self::assertSame( array_combine( array( 'status', 'total', 'items' ), array( 'captured', 0, array() ) ), $dashboard->get_index()['data']['onboarding']['credential_expiry'] );

		foreach ( array(
			'setup_available'      => SecretsStorageProvisioningResult::setup_available( '/canary-private/secrets.json' ),
			'storage_healthy'      => SecretsStorageProvisioningResult::storage_healthy( '/canary-private/secrets.json', 'manual' ),
			'pending_verification' => SecretsStorageProvisioningResult::pending_verification( '/canary-private/secrets.json' ),
		) as $expected_status => $result ) {
			$provisioner = $this->createStub( SecretsStorageProvisioner::class );
			$provisioner->method( 'status' )->willReturn( $result );
			$summary = $this->dashboard( $this->throwing_secrets(), secrets_storage: $provisioner )->get_index()['data']['onboarding']['storage_summary'];
			self::assertSame( $expected_status, $summary['status'], $expected_status );
			self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage', $summary['url'] );
			self::assertArrayHasKey( 'file_mods_disabled', $summary );
			self::assertArrayNotHasKey( 'can_provision', $summary );
			self::assertArrayNotHasKey( 'action_url', $summary );
			$encoded = (string) wp_json_encode( $summary );
			self::assertStringNotContainsString( 'canary-private', $encoded );
			self::assertStringNotContainsString( 'secrets.json', $encoded );
			if ( 'setup_available' === $expected_status ) {
				self::assertSame( 'Credentials and secure storage are only needed for private repositories or Push-to-Deploy.', $summary['message'] );
			}
		}
	}

	public function test_static_default_forced_transporter_and_network_admin_tab_routing(): void {
		// No tab defaults to overview; static tabs never touch secrets.
		$default = $this->dashboard( $this->throwing_secrets() )->get_index()['data'];
		self::assertSame( 'overview', $default['tab'] );
		self::assertSame( 'onboarding.php', $default['tab_view'] );
		self::assertArrayNotHasKey( 'route_not_found', $default );
		self::assertArrayNotHasKey( 'selected_provider', $default );
		self::assertSame( array( 'GitHub', 'Bitbucket' ), array_column( $default['onboarding']['provider_links'], 'label' ) );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-transporter', $default['onboarding']['portability_url'] );

		foreach ( array(
			'overview'        => 'onboarding.php',
			'documentation'   => 'documentation.php',
			'troubleshooting' => 'troubleshooting.php',
		) as $key => $view ) {
			$_GET['tab'] = $key;
			$data        = $this->dashboard( $this->throwing_secrets() )->get_index()['data'];
			self::assertSame( $key, $data['tab'] );
			self::assertSame( $view, $data['tab_view'] );
			self::assertArrayNotHasKey( 'provider', $data );
			self::assertSame( 1, count( array_filter( $data['tabs'], static fn ( array $tab ): bool => $tab['active'] ) ) );
			self::assertSame( 'documentation' === $key, array_key_exists( 'provider_documentation', $data ) );
			self::assertSame( 'overview' === $key, array_key_exists( 'onboarding', $data ) );
			if ( 'documentation' === $key ) {
				self::assertSame( array( 'gh', 'bb' ), array_column( $data['provider_documentation'], 'code' ) );
			}
		}

		// Empty WP action arg keeps canonical tab; get_transporter forces portability without mutating $_GET; forced tab ignores $_GET.
		$_GET      = array( 'tab' => 'documentation' );
		$empty_arg = $this->dashboard( $this->throwing_secrets() )->get_index( '' )['data'];
		$transport = $this->dashboard( $this->throwing_secrets() )->get_transporter()['data'];
		self::assertSame( array( 'tab' => 'documentation' ), $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Asserts non-mutation.
		self::assertSame( 'documentation', $empty_arg['tab'] );
		self::assertSame( 'portability', $transport['tab'] );
		self::assertSame( 'portability.php', $transport['tab_view'] );
		self::assertSame( array( false, false, false, true, false, false ), array_column( $transport['tabs'], 'active' ) );

		$_GET['tab'] = 'nonexistent';
		$forced      = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ) )->get_index( 'portability' )['data'];
		self::assertSame( 'portability', $forced['tab'] );
		self::assertArrayNotHasKey( 'route_not_found', $forced );

		// Single vs network admin base URLs.
		$_GET['tab'] = 'documentation';
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview', $this->dashboard( $this->throwing_secrets() )->get_index()['data']['tabs'][0]['url'] );
		$this->set_multisite( true );
		self::assertSame( 'https://example.test/wp-admin/network/admin.php?page=ran-booster&tab=overview', $this->dashboard( $this->throwing_secrets() )->get_index()['data']['tabs'][0]['url'] );
		$_GET['tab'] = 'overview';
		self::assertSame( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins-create', $this->dashboard( $this->throwing_secrets() )->get_index()['data']['onboarding']['install_plugin_url'] );
	}

	public function test_registered_addon_tab_resolves_with_safe_context_and_core_github_wins_collision(): void {
		$registry = new AdminAddOnRegistry( 7 );
		$registry->register( new AdminAddOnTab( 'ran-booster-fixture', 'fixture', 'Fixture', static function (): void {}, 7, 7 ) );
		$registry->seal();

		$_GET['tab'] = 'fixture';
		$addon_data  = $this->dashboard( $this->throwing_secrets(), admin_add_ons: $registry )->get_index()['data'];
		self::assertSame( 'fixture', $addon_data['tab'] );
		self::assertArrayNotHasKey( 'tab_view', $addon_data );
		self::assertInstanceOf( AdminAddOnTab::class, $addon_data['add_on_tab'] );
		self::assertSame( 'fixture', $addon_data['add_on_context']->tab_key() );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture', $addon_data['add_on_context']->booster_url() );
		self::assertSame( array( false, false, false, false, false, false, true ), array_column( $addon_data['tabs'], 'active' ) );

		foreach ( array( 'overview', 'OVERVIEW ', 'gh', 'bb', 'documentation', 'troubleshooting', 'portability', 'fixture' ) as $tab ) {
			$_GET['tab'] = $tab;
			$data        = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ), admin_add_ons: $registry, provider_credentials: true )->get_index()['data'];
			self::assertArrayNotHasKey( 'route_not_found', $data, $tab );
			self::assertSame( strtolower( trim( $tab ) ), $data['tab'], $tab );
		}

		// Core GitHub tab wins over colliding add-on registration for gh / " GH ".
		$colliding = new AdminAddOnRegistry( 7 );
		$colliding->register(
			new AdminAddOnTab(
				'ran-booster-collision',
				'gh',
				'Colliding Add-On',
				static function (): void {
					self::fail( 'Colliding add-on must never override Core GitHub routing.' );
				},
				7,
				7
			)
		);
		$colliding->seal();
		$directory = sys_get_temp_dir() . '/ran-booster-gh-collision-' . bin2hex( random_bytes( 8 ) );
		mkdir( $directory, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable sidecar fixture.
		$dashboard = $this->dashboard( new SecretsFile( $directory . '/secrets', array(), ShippedSecretPolicyCatalog::create() ), admin_add_ons: $colliding, provider_credentials: true, providers: $this->providers( true ) );
		try {
			foreach ( array( 'gh', ' GH ' ) as $tab ) {
				$_GET = array( 'tab' => $tab );
				$data = $dashboard->get_index()['data'];
				self::assertArrayNotHasKey( 'route_not_found', $data, $tab );
				self::assertArrayNotHasKey( 'add_on_tab', $data, $tab );
				self::assertSame( 'gh', $data['tab'], $tab );
				self::assertSame( 'provider.php', $data['tab_view'], $tab );
				$gh_tabs = array_values( array_filter( $data['tabs'], static fn ( array $entry ): bool => 'gh' === $entry['key'] ) );
				self::assertCount( 1, $gh_tabs, $tab );
				self::assertTrue( $gh_tabs[0]['provider'], $tab );
			}
		} finally {
			if ( is_file( $directory . '/secrets.lock' ) ) {
				unlink( $directory . '/secrets.lock' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Disposable lock cleanup.
			}
			rmdir( $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Disposable fixture cleanup.
		}
	}

	/** @return array<string, array{mixed}> */
	public static function unavailable_tab_requests(): array {
		return array(
			'unknown key'    => array( 'nonexistent' ),
			'retired add-on' => array( 'assisted-hooks' ),
			'unregistered'   => array( 'fixture-gone' ),
			'empty key'      => array( '' ),
			'whitespace key' => array( '   ' ),
			'array value'    => array( array( 'overview' ) ),
			'xss markup'     => array( '<script>alert(1)</script>' ),
			'retired page'   => array( 'transporter' ),
		);
	}

	#[DataProvider( 'unavailable_tab_requests' )]
	public function test_unavailable_tab_returns_closed_not_found_and_escapes_view( mixed $tab ): void {
		$registry = new AdminAddOnRegistry( 7 );
		$registry->seal();
		$_GET['tab'] = $tab;
		$data        = $this->dashboard( $this->throwing_secrets(), admin_add_ons: $registry )->get_index()['data'];

		self::assertTrue( $data['route_not_found'] );
		self::assertSame( '', $data['tab'] );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview', $data['route_not_found_url'] );
		foreach ( array( 'tab_view', 'add_on_tab', 'add_on_context', 'onboarding', 'provider_view', 'provider_task', 'repository_view' ) as $key ) {
			self::assertArrayNotHasKey( $key, $data, $key );
		}
		self::assertNotContains( true, array_column( $data['tabs'], 'active' ) );

		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind Dashboard route model to production index view.
		extract( $data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/index.php';
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'class="notice notice-error inline ', $html );
		self::assertStringContainsString( '<p>Page not found.</p>', $html );
		self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=overview">Back to Overview</a>', $html );
		foreach ( array( '<script', 'alert(1)', 'nonexistent', 'fixture-gone', 'assisted-hooks' ) as $echo ) {
			self::assertStringNotContainsString( $echo, $html );
		}
	}

	public function test_network_admin_unavailable_tab_links_back_to_network_overview(): void {
		$GLOBALS['ran_booster_dashboard_test_multisite'] = true;
		$_GET['tab']                                     = 'nonexistent';
		$data = $this->dashboard( $this->throwing_secrets() )->get_index()['data'];
		self::assertTrue( $data['route_not_found'] );
		self::assertSame( 'https://example.test/wp-admin/network/admin.php?page=ran-booster&tab=overview', $data['route_not_found_url'] );
	}
}
