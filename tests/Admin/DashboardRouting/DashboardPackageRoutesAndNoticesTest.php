<?php
/**
 * Dashboard package connect preselection, create/edit/index routing, list filters, and signed install/edit/bulk notices tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Admin\BulkPackageAction;
use RAN\Admin\BulkPackageResult;
use RAN\Dashboard;
use RAN\Package;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use ReflectionMethod;

final class DashboardPackageRoutesAndNoticesTest extends DashboardIndexRoutingTestCase {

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
			'update_plugins'  => false,
		);
		self::assertSame( array(), $read->invoke( $dashboard ), 'Preselection requires update_plugins.' );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'  => true,
			'install_plugins' => true,
			'update_plugins'  => true,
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
			'update_plugins'  => true,
			'update_themes'   => true,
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
			'update_plugins'  => true,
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
				'is_save_landing',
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
					if ( $valid_nonce && in_array( $operation, array( 'unlink', 'unlink-and-delete' ), true ) ) {
						$expected = 'unlink' === $operation
							? ( 'plugin' === $type ? 'Plugin is no longer managed by Booster.' : 'Theme is no longer managed by Booster.' )
							: ( 'plugin' === $type ? 'Plugin was deleted and is no longer managed by Booster.' : 'Theme was deleted and is no longer managed by Booster.' );
						self::assertCount( 1, $dashboard->messages );
						self::assertSame( $expected, $dashboard->messages[0]['message'] );
						self::assertSame( 'package_' . str_replace( '-', '_', $operation ), $dashboard->messages[0]['feedback'] );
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
}
