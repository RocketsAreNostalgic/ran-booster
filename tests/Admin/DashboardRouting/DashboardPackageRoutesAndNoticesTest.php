<?php
/**
 * Dashboard package connect preselection, create/edit/index routing, capability gates, list filters, and credential scoping tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\Admin\{AdminPackageProjection, PackageAdminController};
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\{Dashboard, Package, PackageSource};
use RAN\Deployment\DeploymentPolicy;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\{Database, PluginNotFound, PluginRepository, ThemeNotFound, ThemeRepository};
use RAN\Tests\Admin\ReleaseManagement\Support\{ProspectiveReleaseFacadeDouble, ReleaseManagementFixture};
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Support\DomXPathTrait;
use ReflectionMethod;

final class DashboardPackageRoutesAndNoticesTest extends DashboardIndexRoutingTestCase {
	use DomXPathTrait;

	public function test_connect_preselection_gates_capabilities_multisite_and_validates_inputs(): void {
		$read      = new ReflectionMethod( Dashboard::class, 'requested_connection' );
		$dashboard = $this->dashboard( $this->throwing_secrets() );
		$_GET      = array_combine( array( 'connect', 'repository' ), array( 'my-plugin/my-plugin.php', 'Owner/my-plugin' ) );

		// Isolate manage_options, install_plugins, and update_plugins individually.
		foreach ( array( array( true, false, true ), array( false, true, true ), array( true, true, false ) ) as $flags ) {
			$GLOBALS['ran_booster_test_capabilities'] = array_combine( array( 'manage_options', 'install_plugins', 'update_plugins' ), $flags );
			self::assertSame( array(), $read->invoke( $dashboard ) );
		}

		$GLOBALS['ran_booster_test_capabilities'] = array_fill_keys( array( 'manage_options', 'install_plugins', 'install_themes', 'update_plugins', 'update_themes' ), true );
		$this->set_multisite( true );
		self::assertSame( array(), $read->invoke( $dashboard ) );
		$this->set_multisite( false );

		self::assertSame( array_combine( array( 'connect_identifier', 'connect_repository' ), array( 'my-plugin/my-plugin.php', 'Owner/my-plugin' ) ), $read->invoke( $dashboard ) );
		$_GET = array_combine( array( 'connect', 'repository' ), array( 'my-plugin/v1.0_main-file.php', 'github/.github' ) );
		self::assertSame( array_combine( array( 'connect_identifier', 'connect_repository' ), array( 'my-plugin/v1.0_main-file.php', 'github/.github' ) ), $read->invoke( $dashboard ) );

		foreach ( array( 'my-plugin/main.php', 'my-plugin/0_bootstrap.php' ) as $exact_plugin ) {
			$_GET = array( 'connect' => $exact_plugin );
			self::assertSame( array( 'connect_identifier' => $exact_plugin ), $read->invoke( $dashboard ) );
		}

		$long_plugin = str_repeat( 'a', 101 ) . '/main.php';
		$_GET        = array_combine( array( 'connect', 'repository' ), array( $long_plugin, 'Owner/' . str_repeat( 'a', 101 ) ) );
		self::assertSame( array_combine( array( 'connect_identifier', 'connect_repository' ), array( $long_plugin, 'Owner/' . str_repeat( 'a', 101 ) ) ), $read->invoke( $dashboard ) );

		// Valid provider & normalized subdirectory for plugin & theme re-adoption.
		$_GET = array_combine( array( 'connect', 'repository', 'provider', 'subdirectory' ), array( 'my-plugin/my-plugin.php', 'workspace/my-repo', 'bb', 'packages/my-plugin/' ) );
		self::assertSame( array_combine( array( 'connect_identifier', 'connect_repository', 'connect_provider', 'connect_subdirectory' ), array( 'my-plugin/my-plugin.php', 'workspace/my-repo', 'bb', 'packages/my-plugin' ) ), $read->invoke( $dashboard, 'plugin' ) );
		$_GET = array_combine( array( 'connect', 'repository', 'provider', 'subdirectory' ), array( 'my-theme', 'workspace/theme-repo', 'bb', 'themes/my-theme' ) );
		self::assertSame( array_combine( array( 'connect_identifier', 'connect_repository', 'connect_provider', 'connect_subdirectory' ), array( 'my-theme', 'workspace/theme-repo', 'bb', 'themes/my-theme' ) ), $read->invoke( $dashboard, 'theme' ) );

		// Malicious / malformed repo, plugin file, provider, and subdirectory values are dropped safely.
		$_GET = array_combine( array( 'connect', 'repository' ), array( 'my-plugin/my-plugin.php', 'owner/"><script>alert(1)</script>' ) );
		self::assertSame( array( 'connect_identifier' => 'my-plugin/my-plugin.php' ), $read->invoke( $dashboard ) );

		foreach ( array( 'my-plugin/_bootstrap.php', 'my-plugin/m%20ain.php', 'my-plugin/a&amp;b.php', 'my-plugin/a&b.php', 'hello.php', '../../wp-config.php', 'x/"><svg onload=alert(1)>.php', 'my-plugin/ leading.php', "my-plugin/bad\x80.php", "my-plugin/bad\xFF.php", str_repeat( 'a', 192 ) . '/main.php', array( 'x/x.php' ) ) as $bad_connect ) {
			$_GET = array_combine( array( 'connect', 'repository' ), array( $bad_connect, 'owner/repo' ) );
			self::assertSame( array(), $read->invoke( $dashboard ) );
		}
		foreach ( array( 'overview', 'gh<script>', '../bad', 'UPPER', array( 'bb' ) ) as $bad_provider ) {
			$_GET = array_combine( array( 'connect', 'repository', 'provider' ), array( 'my-plugin/my-plugin.php', 'workspace/my-repo', $bad_provider ) );
			self::assertSame( array_combine( array( 'connect_identifier', 'connect_repository' ), array( 'my-plugin/my-plugin.php', 'workspace/my-repo' ) ), $read->invoke( $dashboard, 'plugin' ) );
		}
		foreach ( array( '/leading', '../escape', 'a/../b', 'a\\\\b', 'packages/<script>', "bad\x80/sub", "sub\nline", array( 'packages/a' ) ) as $bad_sub ) {
			$_GET = array_combine( array( 'connect', 'repository', 'provider', 'subdirectory' ), array( 'my-plugin/my-plugin.php', 'workspace/my-repo', 'gh', $bad_sub ) );
			self::assertSame( array_combine( array( 'connect_identifier', 'connect_repository', 'connect_provider' ), array( 'my-plugin/my-plugin.php', 'workspace/my-repo', 'gh' ) ), $read->invoke( $dashboard, 'plugin' ) );
		}
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_package_edit_route_gates_readopt_and_renders_shared_payload_and_network_base( string $type ): void {
		$id      = 'plugin' === $type ? 'example/example.php' : 'example-theme';
		$package = $this->managed_package( $id, 'Example Package', 'example-repository' );
		$plugins = $this->createMock( PluginRepository::class );
		$themes  = $this->createMock( ThemeRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->with( $id )->willReturn( $package );
		$themes->method( 'booster_theme_from_stylesheet' )->with( $id )->willReturn( $package );
		$plugins->method( 'all_booster_plugins' )->willReturn( 'plugin' === $type ? array( $package ) : array() );
		$themes->method( 'all_booster_themes' )->willReturn( 'theme' === $type ? array( $package ) : array() );

		$update_cap  = 'plugin' === $type ? 'update_plugins' : 'update_themes';
		$install_cap = 'plugin' === $type ? 'install_plugins' : 'install_themes';
		$dashboard   = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, themes: $themes, database: $this->ready_database() );

		// Isolate all 3 capabilities for readopt=1.
		$_GET = array_combine( array( 'package', 'readopt' ), array( $id, '1' ) );
		foreach ( array( array( true, true, true, true ), array( false, true, true, false ), array( true, false, true, false ), array( true, true, false, false ) ) as list( $m, $u, $i, $expected ) ) {
			$GLOBALS['ran_booster_test_capabilities'] = array_combine( array( 'manage_options', $update_cap, $install_cap ), array( $m, $u, $i ) );
			$res                                      = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();
			self::assertSame( $expected, $res['data']['package_readopt'] );
		}

		// Standard edit payload keys and defaults.
		$_GET   = array( 'package' => $id );
		$result = 'plugin' === $type ? $dashboard->get_plugins() : $dashboard->get_themes();
		self::assertSame( 'packages/edit', $result['view'] );
		self::assertSame( array( 'package_provider_settings', 'package_branch_readiness', 'package', 'package_view', 'package_extension_panels', 'package_source', 'package_paused', 'package_working_copy', 'package_confirm_action', 'package_edit_projection', 'repository_branch_check_outcome', 'repository_branch_check_replayed', 'repository_branch_check_replayed_at', 'repository_branch_check_evidence', 'package_branch_check_evidence_projection', 'repository_branch_check_args', 'repository_confirm_result', 'is_save_landing', 'package_readopt' ), array_keys( $result['data'] ) );
		self::assertFalse( $result['data']['package_readopt'] );
		self::assertSame( $package, $result['data']['package'] );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{16}$/D', $result['data']['repository_branch_check_args']['ran_booster_repository_branch_check'] ?? '' );
		self::assertNotFalse( \RAN\wp_verify_nonce( $result['data']['repository_branch_check_args']['_ran_booster_repository_branch_nonce'] ?? '', PackageAdminController::repository_branch_check_action( $package, $type ) ) );

		// Network admin base shared across create, edit, index, and settings section hooks.
		$this->set_multisite( true );
		$settings_urls = array();
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_admin_package_settings_sections'][] = static function ( AdminPackageProjection $projection, string $settings_url ) use ( &$settings_urls ): void {
			$settings_urls[] = array( $projection->settings_url(), $settings_url );
		};
		$base   = 'https://example.test/wp-admin/network/admin.php';
		$_GET   = array();
		$create = 'plugin' === $type ? $dashboard->get_plugins_create()['data'] : $dashboard->get_themes_create()['data'];
		$_GET   = array( 'package' => $id );
		$edit   = 'plugin' === $type ? $dashboard->get_plugins()['data'] : $dashboard->get_themes()['data'];
		$_GET   = array();
		$index  = 'plugin' === $type ? $dashboard->get_plugins()['data'] : $dashboard->get_themes()['data'];
		self::assertSame( array( $base, $base, $base ), array( $create['package_view']->get_admin_url(), $edit['package_view']->get_admin_url(), $index['package_view']->get_admin_url() ) );
		self::assertStringStartsWith( $base . '?page=', $create['package_source']['choices']['branch']['url'] );
		self::assertSame( array( array( $settings_urls[0][0], $settings_urls[0][0] ) ), $settings_urls );
		self::assertStringStartsWith( $base . '?page=', $settings_urls[0][0] );
	}

	public function test_exact_filenames_relink_missing_fallback_restore_args_and_incompatible_db(): void {
		$packages = array(
			'my-plugin/m%20ain.php' => $this->managed_package( 'my-plugin/m%20ain.php', 'Percent', 'r1' ),
			'my-plugin/main.php'    => $this->managed_package( 'my-plugin/main.php', 'Main', 'r2' ),
			'my-plugin/a&amp;b.php' => $this->managed_package( 'my-plugin/a&amp;b.php', 'Entity', 'r3' ),
			'my-plugin/a&b.php'     => $this->managed_package( 'my-plugin/a&b.php', 'Amp', 'r4' ),
		);
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback( static fn ( string $file ): Package => $packages[ $file ] ?? throw new PluginNotFound( $file ) );
		$dashboard = $this->dashboard( $this->throwing_secrets(), plugins: $plugins, database: $this->ready_database() );
		foreach ( array_keys( $packages ) as $id ) {
			$_GET = array( 'package' => $id );
			$res  = $dashboard->get_plugins();
			self::assertSame( 'packages/edit', $res['view'] );
			self::assertSame( $id, $res['data']['package']->get_identifier() );
		}

		// Relink maps to connect_identifier and rejects malformed UTF-8.
		$GLOBALS['ran_booster_test_capabilities'] = array_fill_keys( array( 'manage_options', 'install_plugins', 'update_plugins' ), true );
		$_GET                                     = array( 'relink' => "my-plugin/bad\x80.php" );
		$bad_relink                               = $dashboard->get_plugins_create()['data'];
		self::assertArrayNotHasKey( 'connect_identifier', $bad_relink );
		$_GET = array( 'relink' => 'recovered/recovered.php' );
		self::assertSame( 'recovered/recovered.php', $dashboard->get_plugins_create()['data']['connect_identifier'] );

		// Missing selected package falls back to matching index (plugin & theme).
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$id       = 'plugin' === $type ? 'missing/missing.php' : 'missing-theme';
			$fallback = $this->managed_package( 'plugin' === $type ? 'avail/avail.php' : 'avail-theme', 'Avail', 'r' );
			$p_mock   = $this->createMock( PluginRepository::class );
			$t_mock   = $this->createMock( ThemeRepository::class );
			if ( 'plugin' === $type ) {
				$p_mock->expects( self::once() )->method( 'booster_plugin_from_file' )->with( $id )->willThrowException( new PluginNotFound( 'Missing' ) );
				$p_mock->expects( self::once() )->method( 'all_booster_plugins' )->willReturn( array( $fallback ) );
				$t_mock->expects( self::never() )->method( 'all_booster_themes' );
			} else {
				$t_mock->expects( self::once() )->method( 'booster_theme_from_stylesheet' )->with( $id )->willThrowException( new ThemeNotFound( 'Missing' ) );
				$t_mock->expects( self::once() )->method( 'all_booster_themes' )->willReturn( array( $fallback ) );
				$p_mock->expects( self::never() )->method( 'all_booster_plugins' );
			}
			$_GET = array( 'package' => $id );
			$res  = 'plugin' === $type ? $this->dashboard( $this->throwing_secrets(), plugins: $p_mock, themes: $t_mock )->get_plugins() : $this->dashboard( $this->throwing_secrets(), plugins: $p_mock, themes: $t_mock )->get_themes();
			self::assertSame( 'packages/index', $res['view'] );
			self::assertSame( array( $fallback ), $res['data']['packages'] );
		}

		// Unregistered provider restore args & incompatible DB disabled create screen.
		$p_stub = $this->createStub( PluginRepository::class );
		$p_stub->method( 'all_booster_plugins' )->willReturn( array( $this->managed_package( 'off/off.php', 'Off', 'r' ) ) );
		$_GET = array();
		self::assertSame( array( 'gh' => array( 'page' => 'ran-booster-extensions' ) ), $this->dashboard( $this->throwing_secrets(), providers: new ProviderRegistry(), plugins: $p_stub )->get_plugins()['data']['provider_restore_args'] );

		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$db_dash = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ), database: $this->incompatible_database() );
			$res     = 'plugin' === $type ? $db_dash->get_plugins_create() : $db_dash->get_themes_create();
			self::assertFalse( $res['data']['package_mutation_available'] );
			self::assertFalse( $res['data']['open_repository_picker'] );
			self::assertSame( 'ran_booster_storage_database_unsupported', $db_dash->messages[0]['code'] );
		}
	}

	public function test_package_list_filters_fresh_readback_and_credential_choice_authority_scoping(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$branch  = $this->managed_package( 'plugin' === $type ? 'a/a.php' : 'a-t', 'Alpha', 'r1' );
			$release = $this->managed_package( 'plugin' === $type ? 'rel/rel.php' : 'rel-t', 'Release Pkg', 'r2', PackageSource::RELEASE_ASSET, 'bb', DeploymentPolicy::AUTOMATIC, 'studio/rel', 'stable' );
			$other   = $this->managed_package( 'plugin' === $type ? 'o/o.php' : 'o-t', 'Other', 'r3', PackageSource::BRANCH, 'gh', DeploymentPolicy::AUTOMATIC );
			$p_stub  = $this->createStub( PluginRepository::class );
			$t_stub  = $this->createStub( ThemeRepository::class );
			$p_stub->method( 'all_booster_plugins' )->willReturn( 'plugin' === $type ? array( $branch, $release, $other ) : array() );
			$t_stub->method( 'all_booster_themes' )->willReturn( 'theme' === $type ? array( $branch, $release, $other ) : array() );
			$dash = $this->dashboard( new SecretsFile( '/path/that/does/not/exist.php', array(), ShippedSecretPolicyCatalog::create() ), plugins: $p_stub, themes: $t_stub );

			$_GET = array_combine( array( 's', 'provider', 'source', 'policy', 'attention' ), array( ' release ', 'BB', 'release_asset', 'automatic', 'stale' ) );
			$data = 'plugin' === $type ? $dash->get_plugins()['data'] : $dash->get_themes()['data'];
			self::assertSame( 3, $data['package_list_total'] );
			self::assertSame( array_combine( array( 'search', 'provider', 'source', 'policy', 'attention' ), array( 'release', 'bb', 'release_asset', 'automatic', '' ) ), $data['package_list_state'] );
			self::assertSame( array( $release->get_identifier() ), array_map( static fn ( Package $p ): mixed => $p->get_identifier(), $data['packages'] ) );

			$_GET   = array( 'attention' => 'paused' );
			$paused = 'plugin' === $type ? $dash->get_plugins()['data'] : $dash->get_themes()['data'];
			self::assertSame( 'paused', $paused['package_list_state']['attention'] );
			self::assertSame( array(), $paused['packages'] );

			$_GET      = array_combine( array( 's', 'provider', 'source', 'policy', 'attention' ), array( array( 'bad' ), 'missing', 'archive', 'sometimes', array( 'failed' ) ) );
			$malformed = 'plugin' === $type ? $dash->get_plugins()['data'] : $dash->get_themes()['data'];
			self::assertSame( array_fill_keys( array( 'search', 'provider', 'source', 'policy', 'attention' ), '' ), $malformed['package_list_state'] );
			self::assertCount( 3, $malformed['packages'] );
		}

		// Repeated render reads fresh repository state.
		$first  = $this->managed_package( 'f/f.php', 'First', 'r1' );
		$second = $this->managed_package( 's/s.php', 'Second', 'r2' );
		$p_mock = $this->createMock( PluginRepository::class );
		$p_mock->expects( self::exactly( 2 ) )->method( 'all_booster_plugins' )->willReturnOnConsecutiveCalls( array( $first ), array( $second ) );
		$fresh_dash = $this->dashboard( $this->throwing_secrets(), plugins: $p_mock );
		$_GET       = array();
		self::assertSame( array( $first ), $fresh_dash->get_plugins()['data']['packages'] );
		self::assertSame( array( $second ), $fresh_dash->get_plugins()['data']['packages'] );

		// Create & edit pages expose only credential choices the user can save.
		$pkg    = $this->managed_package( 'ex/ex.php', 'Ex', 'r', credential_id: 'saved' );
		$p_cred = $this->createStub( PluginRepository::class );
		$p_cred->method( 'booster_plugin_from_file' )->willReturn( $pkg );
		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn(
			array(
				'saved' => array_combine( array( 'id', 'label', 'kind', 'configuration', 'source', 'configured' ), array( 'saved', 'Saved', 'api-key', array(), 'file', true ) ),
				'other' => array_combine( array( 'id', 'label', 'kind', 'configuration', 'source', 'configured' ), array( 'other', 'Other', 'api-key', array(), 'file', true ) ),
			)
		);
		$secrets->method( 'webhook_profiles' )->willReturn( array() );
		foreach ( array( true, false ) as $authority ) {
			$GLOBALS['ran_booster_test_capabilities'] = array_combine( array( 'manage_options', 'activate_plugins' ), array( true, $authority ) );
			$d                                        = $this->dashboard( $secrets, plugins: $p_cred, database: $this->ready_database(), provider_credentials: true );
			$_GET                                     = array();
			$create                                   = $d->get_plugins_create()['data'];
			$_GET                                     = array( 'package' => 'ex/ex.php' );
			$edit                                     = $d->get_plugins()['data'];
			$_GET                                     = array();
			$disabled                                 = $this->dashboard( $secrets, database: $this->incompatible_database(), provider_credentials: true )->get_plugins_create()['data'];
			foreach ( array( $create, $edit, $disabled ) as $page_data ) {
				$urls = array_column( $page_data['package_provider_settings']['providers'], 'credentials_url' );
				self::assertSame( ! $authority, array( '' ) === array_unique( $urls ) );
			}
			$ids = static fn ( array $d_arr ): array => array_map( static fn ( array $pr ): array => array_column( $pr['credential_profiles'], 'id' ), $d_arr['package_provider_settings']['providers'] );
			self::assertSame( $authority ? array( array( 'saved', 'other' ), array( 'saved', 'other' ) ) : array( array(), array() ), $ids( $create ) );
			self::assertSame( $authority ? array( array( 'saved', 'other' ), array( 'saved', 'other' ) ) : array( array( 'saved' ), array() ), $ids( $edit ) );
		}
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_failed_prospective_release_install_restores_validated_create_form_inputs_and_enables_branch_switch( string $type ): void {
		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturnCallback(
			static fn ( string $provider ): array => 'bb' === $provider
				? array( 'bb_cred' => array_combine( array( 'id', 'label', 'kind', 'configuration', 'source', 'configured' ), array( 'bb_cred', 'Bitbucket PAT', 'api-key', array(), 'file', true ) ) )
				: array( 'gh_cred' => array_combine( array( 'id', 'label', 'kind', 'configuration', 'source', 'configured' ), array( 'gh_cred', 'GitHub PAT', 'api-key', array(), 'file', true ) ) )
		);
		$secrets->method( 'webhook_profiles' )->willReturn( array() );

		$GLOBALS['ran_booster_test_capabilities'] = array_fill_keys( array( 'manage_options', 'activate_plugins', 'install_plugins', 'install_themes', 'update_plugins', 'update_themes' ), true );

		$prospective                     = new ProspectiveReleaseFacadeDouble();
		$prospective->results['install'] = ProspectiveReleaseResult::failure( 'release_invalid', array( 'rejection_reason' => 'package_asset_missing' ) );
		$controls                        = ReleaseManagementFixture::controls( prospective: $prospective );
		$make_nonce                      = static fn ( string $action ): string => function_exists( 'RAN\Admin\ReleaseManagement\wp_create_nonce' )
			? \RAN\Admin\ReleaseManagement\wp_create_nonce( $action )
			: wp_create_nonce( $action );
		$redirect                        = $controls->process_prospective_install_redirect(
			array(
				'expected_type'                     => $type,
				'release_id'                        => '42',
				'release_tag'                       => 'v0.1.3',
				'release_fingerprint'               => 'v2:' . str_repeat( 'a', 64 ),
				'release_channel'                   => 'prerelease',
				'ran_booster_release_install_nonce' => $make_nonce( $prospective->nonce_action( 'install', $type, null, DeploymentPolicy::AUTOMATIC ) ),
				'ran_booster'                       => array(
					'provider'          => 'bb',
					'repository'        => 'workspace/demo-pkg',
					'credential_id'     => 'bb_cred',
					'deployment_policy' => DeploymentPolicy::AUTOMATIC->value,
				),
			)
		);
		$query                           = $this->query_params( $redirect );

		$dash   = $this->dashboard( $secrets, database: $this->ready_database(), provider_credentials: true );
		$_GET   = $query;
		$result = 'plugin' === $type ? $dash->get_plugins_create() : $dash->get_themes_create();
		$data   = $result['data'];
		self::assertSame( 'bb', $data['package_provider_settings']['default_provider'] );
		self::assertTrue( $data['explicit_provider'] );
		self::assertSame( 'bb_cred', $data['return_credential_id'] ?? null );
		self::assertSame( 'workspace/demo-pkg', $data['return_repository'] ?? null );
		self::assertSame( DeploymentPolicy::AUTOMATIC->value, $data['return_deployment_policy'] ?? null );
		self::assertTrue( $data['release_install_failed'] ?? false );
		self::assertSame( 'prerelease', $data['return_release_channel'] ?? null );

		// Render create view and verify escaped values, enabled Branch controls, and canonical form action.
		$render      = static function ( array $view_data ): string {
			$package_provider_settings = $view_data['package_provider_settings'];
			$package_view              = $view_data['package_view'];
			$explicit_provider         = $view_data['explicit_provider'];
			$open_repository_picker    = $view_data['open_repository_picker'];
			$return_credential_id      = $view_data['return_credential_id'] ?? '';
			$return_repository         = $view_data['return_repository'] ?? '';
			$return_deployment_policy  = $view_data['return_deployment_policy'] ?? '';
			$release_install_failed    = $view_data['release_install_failed'] ?? false;
			$return_release_channel    = $view_data['return_release_channel'] ?? '';
			ob_start();
			require dirname( __DIR__, 3 ) . '/views/packages/create.php';
			return (string) ob_get_clean();
		};
		$xpath       = self::dom_xpath( $render( $data ) );
		$query_nodes = static function ( string $expr ) use ( $xpath ): \DOMNodeList {
			$list = $xpath->query( $expr );
			self::assertInstanceOf( \DOMNodeList::class, $list );
			return $list;
		};
		$form        = $query_nodes( '//form[@id="ran-booster-package-create-form"]' )->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $form );
		self::assertSame( '1', $form->getAttribute( 'data-ran-booster-repository-found' ) );
		self::assertSame( '1', $form->getAttribute( 'data-ran-booster-release-install-failed' ) );
		self::assertSame( 'prerelease', $form->getAttribute( 'data-ran-booster-return-release-channel' ) );
		self::assertStringNotContainsString( 'return_repository', $form->getAttribute( 'action' ) );
		self::assertStringNotContainsString( 'ran_booster_release_', $form->getAttribute( 'action' ) );
		self::assertSame( 1, $query_nodes( '//select[@name="ran_booster[provider]"]/option[@value="bb" and @selected]' )->length );
		self::assertSame( 1, $query_nodes( '//select[@name="ran_booster[credential_id]"]/option[@value="bb_cred" and @selected]' )->length );
		self::assertSame( 0, $query_nodes( '//*[@data-ran-booster-missing-credential]' )->length );
		$repo_input = $query_nodes( '//input[@id="ran-booster-repository-name"]' )->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $repo_input );
		self::assertSame( 'workspace/demo-pkg', $repo_input->getAttribute( 'value' ) );
		self::assertSame( 1, $query_nodes( '//select[@name="ran_booster[deployment_policy]"]/option[@value="automatic" and @selected]' )->length );
		self::assertSame( 0, $query_nodes( '//fieldset[@data-ran-booster-source-controls and @disabled]' )->length );
		self::assertSame( 0, $query_nodes( '//fieldset[@data-ran-booster-source-panes and @disabled]' )->length );
		self::assertSame( 0, $query_nodes( '//button[contains(@class,"ran-booster-source-choice__trigger") and @disabled]' )->length );
		self::assertSame( 0, $query_nodes( '//button[@data-ran-booster-install-submit="primary" and @disabled]' )->length );

		// Cross-provider or missing credential, revoked CredentialAuthority, and tampered nonce are rejected cleanly.
		$cross_redirect = $controls->process_prospective_install_redirect(
			array(
				'expected_type'                     => $type,
				'release_id'                        => '42',
				'release_tag'                       => 'v0.1.3',
				'release_fingerprint'               => 'v2:' . str_repeat( 'a', 64 ),
				'release_channel'                   => 'stable',
				'ran_booster_release_install_nonce' => $make_nonce( $prospective->nonce_action( 'install', $type, null, DeploymentPolicy::MANUAL ) ),
				'ran_booster'                       => array(
					'provider'          => 'bb',
					'repository'        => 'workspace/demo-pkg',
					'credential_id'     => 'gh_cred',
					'deployment_policy' => DeploymentPolicy::MANUAL->value,
				),
			)
		);
		$_GET           = $this->query_params( $cross_redirect );
		$cross_data     = ( 'plugin' === $type ? $dash->get_plugins_create() : $dash->get_themes_create() )['data'];
		self::assertArrayNotHasKey( 'return_credential_id', $cross_data );

		$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = false;
		$_GET         = $query;
		$no_auth_data = ( 'plugin' === $type ? $dash->get_plugins_create() : $dash->get_themes_create() )['data'];
		self::assertArrayNotHasKey( 'return_credential_id', $no_auth_data );

		$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = true;
		$_GET        = array( 'ran_booster_release_result_nonce' => 'forged' ) + $query;
		$forged_data = ( 'plugin' === $type ? $dash->get_plugins_create() : $dash->get_themes_create() )['data'];
		self::assertArrayNotHasKey( 'release_install_failed', $forged_data );
		self::assertArrayNotHasKey( 'return_credential_id', $forged_data );
		self::assertArrayNotHasKey( 'return_deployment_policy', $forged_data );
		self::assertArrayNotHasKey( 'return_release_channel', $forged_data );
	}

	/** @return array<int|string, mixed> */
	private function query_params( string $url ): array {
		$parts = wp_parse_url( $url );
		parse_str( is_array( $parts ) && is_string( $parts['query'] ?? null ) ? $parts['query'] : '', $query );
		return $query;
	}

	private function incompatible_database(): Database {
		return new Database(
			new class() {
				public string $last_error = '';
				public function db_server_info(): string {
					return 'PostgreSQL 17.5';
				}
			}
		);
	}
}
