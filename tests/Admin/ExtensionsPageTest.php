<?php
/**
 * Compact routing, capability, nonce, XSS, and API-compatibility tests for the Extensions page.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ExtensionsController;
use RAN\Booster;
use RAN\Internal\CoreContainer;

require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
require_once __DIR__ . '/BoosterAssetsWordPressFunctions.php';
require_once __DIR__ . '/ExtensionsPageWordPressFunctions.php';
require_once __DIR__ . '/ExtensionsControllerWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class ExtensionsPageTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_dashboard_test_multisite']          = false;
		$GLOBALS['ran_booster_dashboard_test_actions']            = array();
		$GLOBALS['ran_booster_extensions_page_menus']             = array();
		$GLOBALS['ran_booster_extensions_page_submenus']          = array();
		$GLOBALS['ran_booster_extensions_page_filters']           = array();
		$GLOBALS['ran_booster_test_capabilities']                 = array( 'manage_options' => true );
		$GLOBALS['ran_booster_test_capability_checks']            = array();
		$GLOBALS['ran_booster_extensions_plugins']                = array();
		$GLOBALS['ran_booster_extensions_active_plugins']         = array();
		$GLOBALS['ran_booster_extensions_network_active_plugins'] = array();
		$GLOBALS['ran_booster_extensions_plugins_failure']        = null;
		$GLOBALS['ran_booster_admin_test_translations']           = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_dashboard_test_multisite'],
			$GLOBALS['ran_booster_dashboard_test_actions'],
			$GLOBALS['ran_booster_extensions_page_menus'],
			$GLOBALS['ran_booster_extensions_page_submenus'],
			$GLOBALS['ran_booster_extensions_page_filters'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_capability_checks'],
			$GLOBALS['ran_booster_extensions_plugins'],
			$GLOBALS['ran_booster_extensions_active_plugins'],
			$GLOBALS['ran_booster_extensions_network_active_plugins'],
			$GLOBALS['ran_booster_extensions_plugins_failure'],
			$GLOBALS['ran_booster_admin_test_translations']
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_registers_admin_routes_capabilities_and_troubleshooting_submenu_selection(): void {
		$this->booster()->admin_menu();

		self::assertSame(
			array(
				'ran-booster',
				'ran-booster-plugins-create',
				'ran-booster-plugins',
				'ran-booster-themes-create',
				'ran-booster-themes',
				'ran-booster-transporter',
				'ran-booster-extensions',
				'ran-booster-settings',
				'admin.php?page=ran-booster&tab=troubleshooting',
			),
			array_column( $GLOBALS['ran_booster_extensions_page_submenus'], 'menu_slug' )
		);
		self::assertSame(
			array_fill( 0, 9, 'manage_options' ),
			array_column( $GLOBALS['ran_booster_extensions_page_submenus'], 'capability' )
		);

		$select = $GLOBALS['ran_booster_extensions_page_filters']['submenu_file'];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the test's simulated request.
		$original = $_GET;
		try {
			$_GET = array(
				'page'  => 'ran-booster',
				'tab'   => '  TROUBLESHOOTING  ',
				'panel' => 'diagnostics',
			);
			self::assertSame( 'admin.php?page=ran-booster&tab=troubleshooting', $select( 'ran-booster' ) );

			foreach ( array(
				array(
					'page' => 'other',
					'tab'  => 'troubleshooting',
				),
				array(
					'page' => 'ran-booster',
					'tab'  => array( 'troubleshooting' ),
				),
				array(
					'page' => array( 'ran-booster' ),
					'tab'  => 'troubleshooting',
				),
			) as $non_matching ) {
				$_GET = $non_matching;
				self::assertSame( 'existing-menu', $select( 'existing-menu' ) );
			}
		} finally {
			$_GET = $original;
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_install_and_activate_forms_require_capabilities_and_target_bound_nonces(): void {
		$this->define_apis( 15, 17, 5, 3 );

		$output = $this->render();
		self::assertStringContainsString( 'RAN Booster for Bitbucket Cloud', $output );
		self::assertStringContainsString( 'RAN Booster Migrator for WP Pusher', $output );
		self::assertStringContainsString( 'ran-booster-extension-card__compatibility--compatible', $output );
		self::assertStringNotContainsString( 'compatibility-compatible', $output );
		self::assertStringContainsString( 'name="action" value="ran_booster_extension_install"', $output );
		self::assertStringContainsString( 'name="_wpnonce" value="ran_booster_extension_install_ran-booster-bitbucket"', $output );
		self::assertStringContainsString( 'name="_wpnonce" value="ran_booster_extension_install_ran-booster-wp-pusher-migrator"', $output );

		$GLOBALS['ran_booster_test_capabilities']['install_plugins'] = false;
		$no_install = $this->render();
		self::assertStringNotContainsString( 'name="action" value="ran_booster_extension_install"', $no_install );
		self::assertStringContainsString( 'You do not have permission to install plugins.', $no_install );

		$GLOBALS['ran_booster_test_capabilities']['install_plugins']                                  = true;
		$GLOBALS['ran_booster_extensions_plugins']['ran-booster-bitbucket/ran-booster-bitbucket.php'] = array(
			'Name'    => 'RAN Booster Bitbucket Cloud',
			'Version' => '0.1.0-beta.21',
		);
		$inactive = $this->render();
		self::assertStringContainsString( 'name="action" value="ran_booster_extension_activate"', $inactive );
		self::assertStringContainsString( 'name="_wpnonce" value="activate-plugin_ran-booster-bitbucket/ran-booster-bitbucket.php"', $inactive );

		$GLOBALS['ran_booster_test_capabilities']['activate_plugin'] = false;
		$no_activate = $this->render();
		self::assertStringNotContainsString( 'name="action" value="ran_booster_extension_activate"', $no_activate );
		self::assertStringContainsString( 'You do not have permission to activate this plugin.', $no_activate );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_result_notices_require_verified_wp_state_and_reject_untrusted_query_values(): void {
		$this->define_apis( 15, 17, 5, 3 );
		$plugin = 'ran-booster-bitbucket/ran-booster-bitbucket.php';

		// Install success requires matching inactive version.
		$_GET['ran_booster_extension_id']     = 'ran-booster-bitbucket';
		$_GET['ran_booster_extension_result'] = 'installed';
		self::assertStringNotContainsString( 'Extension installed.', $this->render() );

		$GLOBALS['ran_booster_extensions_plugins'][ $plugin ] = array( 'Version' => '0.1.0-beta.20' );
		self::assertStringNotContainsString( 'Extension installed.', $this->render() );

		$GLOBALS['ran_booster_extensions_plugins'][ $plugin ] = array( 'Version' => '0.1.0-beta.21' );
		self::assertStringContainsString( 'Extension installed.', $this->render() );

		// Activation success requires active WP state.
		$_GET['ran_booster_extension_result'] = 'activated';
		self::assertStringNotContainsString( 'Extension activated.', $this->render() );

		$GLOBALS['ran_booster_extensions_active_plugins'] = array( $plugin );
		self::assertStringContainsString( 'Extension activated.', $this->render() );

		// Result notices link Plugins only when the user can manage plugins.
		$GLOBALS['ran_booster_extensions_active_plugins'] = array();
		$_GET['ran_booster_extension_result']             = 'activation_failed';
		self::assertStringContainsString( 'Check its status in <a href="https://example.test/wp-admin/plugins.php">Plugins</a> and try again.', $this->render() );
		$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = false;
		$denied_result = $this->render();
		self::assertStringContainsString( 'Check its status in Plugins and try again.', $denied_result );
		self::assertStringNotContainsString( 'href="https://example.test/wp-admin/plugins.php"', $denied_result );
		$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = true;

		// Render failure notice links Booster installation.
		$failing_container = new CoreContainer();
		$failing_container->bind(
			'RAN\\Dashboard',
			new class() {
				public function get_extensions(): never {
					throw new \RuntimeException( 'Catalogue unavailable.' );
				}
			}
		);
		ob_start();
		( new ExtensionsController( $failing_container, dirname( __DIR__, 2 ), 'https://example.test/wp-content/plugins/ran-booster' ) )->render_page();
		$broken = (string) ob_get_clean();
		self::assertStringContainsString( 'check the <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">Booster installation</a>.', $broken );

		// Untrusted/XSS or non-scalar query values are rejected without reflection.
		$_GET['ran_booster_extension_id']     = '<script>alert(1)</script>';
		$_GET['ran_booster_extension_result'] = '<script>alert(1)</script>';
		$xss_output                           = $this->render();
		self::assertStringNotContainsString( '<script>alert(1)</script>', $xss_output );
		self::assertStringNotContainsString( 'data-feedback-key="extension_result"', $xss_output );

		$_GET['ran_booster_extension_id']     = 'ran-booster-bitbucket';
		$_GET['ran_booster_extension_result'] = array( 'failed' );
		self::assertStringNotContainsString( 'The extension could not be installed.', $this->render() );
	}

	/** @return array<string, array{int, int, int, int, array<string, array<string, string>>, list<string>, list<string>, list<string>}> */
	public static function api_compatibility_and_version_cases(): array {
		$bitbucket = 'ran-booster-bitbucket/ran-booster-bitbucket.php';
		$migrator  = 'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php';

		return array(
			'provider api 12 rejects api 15 bitbucket' => array(
				12,
				17,
				5,
				3,
				array( $bitbucket => array( 'Name' => 'Bitbucket' ) ),
				array( $bitbucket ),
				array( 'disabled aria-describedby="ran-booster-extension-compatibility-ran-booster-bitbucket">Incompatible</button>', 'Active in WordPress. The listed release 0.1.0-beta.21 is incompatible with this version of Booster.' ),
				array( '>Active<', 'name="action" value="ran_booster_extension_activate"' ),
			),
			'portability api 3 rejects api 5 migrator' => array(
				15,
				17,
				3,
				3,
				array( $migrator => array( 'Name' => 'Migrator' ) ),
				array( $migrator ),
				array( 'disabled aria-describedby="ran-booster-extension-compatibility-ran-booster-wp-pusher-migrator">Incompatible</button>', 'Active in WordPress. The listed release 0.1.0-beta.13 is incompatible with this version of Booster.' ),
				array( '>Active<' ),
			),
			'portability api 6 hides install for api 5 migrator' => array(
				15,
				17,
				6,
				3,
				array(),
				array(),
				array( 'name="extension_id" value="ran-booster-bitbucket"', 'ran-booster-extension-card__compatibility--incompatible' ),
				array( 'name="extension_id" value="ran-booster-wp-pusher-migrator"', 'compatibility-incompatible' ),
			),
			'older installed migrator is not presented as selected' => array(
				15,
				17,
				5,
				3,
				array(
					$migrator => array(
						'Name'    => 'WP Pusher Migrator',
						'Version' => '0.1.0-beta.10',
					),
				),
				array( $migrator ),
				array( 'Your installed version 0.1.0-beta.10 is older; update it in <a href="https://example.test/wp-admin/plugins.php?s=WP%20Pusher%20Migrator">Plugins<span class="screen-reader-text">: RAN Booster Migrator for WP Pusher</span></a>.' ),
				array( 'Manage plugin' ),
			),
			'newer or unverified versions never offer downgrade' => array(
				15,
				17,
				5,
				3,
				array(
					$migrator  => array(
						'Name'    => 'WP Pusher Migrator',
						'Version' => '0.1.0-beta.13-dev',
					),
					$bitbucket => array(
						'Name'    => 'Bitbucket',
						'Version' => '0.1.0-beta.21+local',
					),
				),
				array(),
				array(
					'Your installed version 0.1.0-beta.13-dev is newer and has not been qualified for this catalogue. Review it in <a href="https://example.test/wp-admin/plugins.php?s=WP%20Pusher%20Migrator">Plugins<span class="screen-reader-text">: RAN Booster Migrator for WP Pusher</span></a>.',
					'The installed extension version could not be verified; review it in <a href="https://example.test/wp-admin/plugins.php?s=Bitbucket">Plugins<span class="screen-reader-text">: RAN Booster for Bitbucket Cloud</span></a> before updating.',
				),
				array( 'update it in', 'Manage plugin' ),
			),
		);
	}

	/**
	 * @param array<string, array<string, string>> $plugins
	 * @param list<string>                         $active_plugins
	 * @param list<string>                         $contains
	 * @param list<string>                         $excludes
	 */
	#[DataProvider( 'api_compatibility_and_version_cases' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_api_compatibility_and_version_comparison_matrix(
		int $provider_api,
		int $addon_api,
		int $portability_api,
		int $interaction_api,
		array $plugins,
		array $active_plugins,
		array $contains,
		array $excludes
	): void {
		$this->define_apis( $provider_api, $addon_api, $portability_api, $interaction_api );
		$GLOBALS['ran_booster_extensions_plugins']        = $plugins;
		$GLOBALS['ran_booster_extensions_active_plugins'] = $active_plugins;

		$output = $this->render();

		foreach ( $contains as $expected ) {
			self::assertStringContainsString( $expected, $output );
		}
		foreach ( $excludes as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $output );
		}
	}

	public function test_denied_request_renders_nothing_and_inventory_failure_redacts_details(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		self::assertSame( '', $this->render() );
		self::assertSame( array( 'manage_options' ), $GLOBALS['ran_booster_test_capability_checks'] );

		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$GLOBALS['ran_booster_extensions_plugins_failure']          = new \RuntimeException( 'private path' );
		$output = $this->render();
		self::assertStringContainsString( 'Extensions are temporarily unavailable.', $output );
		self::assertStringNotContainsString( 'private path', $output );
		self::assertStringNotContainsString( 'plugin-card', $output );
	}

	public function test_active_provider_extension_renders_contrast_guarded_booster_tile_without_vendor_paths(): void {
		$extensions          = array(
			array(
				'id'                            => 'ran-booster-bitbucket',
				'provider_code'                 => 'bb',
				'name'                          => 'Bitbucket Cloud',
				'title'                         => 'RAN Booster for Bitbucket Cloud',
				'description'                   => 'Deploy from Bitbucket Cloud repositories.',
				'details'                       => '',
				'features'                      => array(),
				'requirements'                  => array(),
				'plugin'                        => 'ran-booster-bitbucket/ran-booster-bitbucket.php',
				'image_url'                     => 'https://example.test/assets/extensions/bitbucket-cloud.svg',
				'banner_url'                    => '',
				'banner_2x_url'                 => '',
				'availability'                  => 'Free',
				'state'                         => 'Active',
				'state_kind'                    => 'ok',
				'installed'                     => true,
				'installed_name'                => 'Bitbucket Cloud',
				'active'                        => true,
				'compatible'                    => true,
				'compatibility_label'           => 'Compatible with your version of Booster',
				'selected_release_is_installed' => true,
				'support_url'                   => 'https://example.test/issues',
				'docs_url'                      => 'https://example.test/docs',
				'manual_install_url'            => '',
			),
		);
		$plugins_url         = 'https://example.test/wp-admin/plugins.php';
		$provider_extensions = array(
			'bb' => new \RAN\Extension\ExtensionMetadata(
				primary_color: '#0052CC',
				icon_view_box: '0 0 16 16',
				icon_paths: array( 'M1 2h14v12H1z' ),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/extensions.php';
		$active_html = (string) ob_get_clean();

		self::assertStringContainsString( '<svg class="plugin-icon ran-booster-extension-tile" style="--ran-ext-accent: #0052cc;"', $active_html );
		self::assertStringContainsString( '<svg class="ran-booster-extension-banner__icon ran-booster-extension-tile" style="--ran-ext-accent: #0052cc;"', $active_html );
		self::assertStringContainsString( 'RAN Booster for Bitbucket Cloud', $active_html );
		self::assertStringNotContainsString( 'd="M1 2h14v12H1z"', $active_html );
		self::assertStringNotContainsString( 'ran-booster-extension-icon--live', $active_html );

		// Low-contrast primary_color falls back to Booster Navy (#10364e).
		$provider_extensions = array(
			'bb' => new \RAN\Extension\ExtensionMetadata(
				primary_color: '#facc15',
				icon_view_box: '0 0 16 16',
				icon_paths: array( 'M1 2h14v12H1z' ),
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/extensions.php';
		$fallback_html = (string) ob_get_clean();
		self::assertStringContainsString( '<svg class="plugin-icon ran-booster-extension-tile" style="--ran-ext-accent: #10364e;"', $fallback_html );
		self::assertStringNotContainsString( '#facc15', $fallback_html );

		// Inactive extensions keep the bundled static 128x128 SVG artwork.
		$extensions[0]['active'] = false;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/extensions.php';
		$inactive_html = (string) ob_get_clean();
		self::assertStringContainsString( '<img class="plugin-icon" src="https://example.test/assets/extensions/bitbucket-cloud.svg" alt="">', $inactive_html );
		self::assertStringContainsString( '<img class="ran-booster-extension-banner__icon" src="https://example.test/assets/extensions/bitbucket-cloud.svg" width="128" height="128" alt="">', $inactive_html );
	}

	private function define_apis( int $provider, int $addon, int $portability, int $interaction ): void {
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', $provider );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', $addon );
		define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', $portability );
		define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', $interaction );
	}

	private function render( ?string $booster_path = null ): string {
		$controller = new ExtensionsController(
			$this->container(),
			$booster_path ?? dirname( __DIR__, 2 ),
			'https://example.test/wp-content/plugins/ran-booster'
		);
		ob_start();
		$controller->render_page();

		return (string) ob_get_clean();
	}

	private function booster(): Booster {
		$booster               = new Booster( $this->container() );
		$booster->booster_path = dirname( __DIR__, 2 );
		$booster->booster_url  = 'https://example.test/wp-content/plugins/ran-booster';

		return $booster;
	}

	private function container(): CoreContainer {
		$container = new CoreContainer();
		$container->bind(
			'RAN\\Dashboard',
			new class() {
				public function get_index(): string {
					return 'get_index';
				}
				public function get_transporter(): string {
					return 'get_transporter';
				}
				public function get_settings(): string {
					return 'get_settings';
				}
				public function get_plugins_create(): string {
					return 'get_plugins_create';
				}
				public function get_plugins(): string {
					return 'get_plugins';
				}
				public function get_themes_create(): string {
					return 'get_themes_create';
				}
				public function get_themes(): string {
					return 'get_themes';
				}
				/** @param list<array<string, mixed>> $extensions */
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The included extensions.php template reads both parameters as local variables.
				public function get_extensions( array $extensions, string $plugins_url ): void {
					require dirname( __DIR__, 2 ) . '/views/extensions.php';
				}
			}
		);

		return $container;
	}
}
