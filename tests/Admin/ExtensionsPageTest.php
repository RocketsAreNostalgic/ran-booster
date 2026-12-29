<?php
/**
 * Compact routing, capability, nonce, XSS, and API-compatibility tests for the Extensions page.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ExtensionsController;
use RAN\Booster;
use RAN\Extension\ExtensionMetadata;
use RAN\Internal\CoreContainer;
use RAN\Tests\Support\AssertsMarkupStrings;

require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
require_once __DIR__ . '/BoosterAssetsWordPressFunctions.php';
require_once __DIR__ . '/ExtensionsPageWordPressFunctions.php';
require_once __DIR__ . '/ExtensionsControllerWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class ExtensionsPageTest extends TestCase {
	use AssertsMarkupStrings;

	#[Before]
	public function set_up_extensions_globals(): void {
		$_GET = array();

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

	#[After]
	public function tear_down_extensions_globals(): void {
		$_GET = array();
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
		$_GET   = array(
			'page'  => 'ran-booster',
			'tab'   => '  TROUBLESHOOTING  ',
			'panel' => 'diagnostics',
		);
		self::assertSame( 'admin.php?page=ran-booster&tab=troubleshooting', $select( 'ran-booster' ) );

		$non_matching_cases = array(
			'other page' => array(
				'page' => 'other',
				'tab'  => 'troubleshooting',
			),
			'array tab'  => array(
				'page' => 'ran-booster',
				'tab'  => array( 'troubleshooting' ),
			),
			'array page' => array(
				'page' => array( 'ran-booster' ),
				'tab'  => 'troubleshooting',
			),
		);
		foreach ( $non_matching_cases as $label => $non_matching ) {
			$_GET = $non_matching;
			self::assertSame( 'existing-menu', $select( 'existing-menu' ), $label );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_install_and_activate_forms_require_capabilities_and_target_bound_nonces(): void {
		$this->define_apis( 15, 17, 6, 3 );

		$output = $this->render();
		self::assert_contains_all(
			$output,
			array(
				'RAN Booster for Bitbucket Cloud',
				'RAN Booster Migrator for WP Pusher',
				'ran-booster-extension-card__compatibility--compatible',
				'name="action" value="ran_booster_extension_install"',
				'name="_wpnonce" value="ran_booster_extension_install_ran-booster-bitbucket"',
				'name="_wpnonce" value="ran_booster_extension_install_ran-booster-wp-pusher-migrator"',
			)
		);
		self::assertStringNotContainsString( 'compatibility-compatible', $output );

		$GLOBALS['ran_booster_test_capabilities']['install_plugins'] = false;
		$no_install = $this->render();
		self::assertStringNotContainsString( 'name="action" value="ran_booster_extension_install"', $no_install );
		self::assertStringContainsString( 'You do not have permission to install plugins.', $no_install );

		$GLOBALS['ran_booster_test_capabilities']['install_plugins']                                  = true;
		$GLOBALS['ran_booster_extensions_plugins']['ran-booster-bitbucket/ran-booster-bitbucket.php'] = array(
			'Name'    => 'RAN Booster Bitbucket Cloud',
			'Version' => '0.1.0-beta.21',
		);
		self::assert_contains_all( $this->render(), array( 'name="action" value="ran_booster_extension_activate"', 'name="_wpnonce" value="activate-plugin_ran-booster-bitbucket/ran-booster-bitbucket.php"' ) );

		$GLOBALS['ran_booster_test_capabilities']['activate_plugin'] = false;
		$no_activate = $this->render();
		self::assertStringNotContainsString( 'name="action" value="ran_booster_extension_activate"', $no_activate );
		self::assertStringContainsString( 'You do not have permission to activate this plugin.', $no_activate );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_result_notices_require_verified_wp_state_and_reject_untrusted_query_values(): void {
		$this->define_apis( 15, 17, 6, 3 );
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
		self::assertStringContainsString( 'check the <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">Booster installation</a>.', $this->render( $failing_container ) );

		// Untrusted/XSS or non-scalar query values are rejected without reflection.
		$_GET['ran_booster_extension_id']     = '<script>alert(1)</script>';
		$_GET['ran_booster_extension_result'] = '<script>alert(1)</script>';
		self::assert_omits_all( $this->render(), array( '<script>alert(1)</script>', 'data-feedback-key="extension_result"' ) );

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
				6,
				3,
				array( $bitbucket => array( 'Name' => 'Bitbucket' ) ),
				array( $bitbucket ),
				array( 'disabled aria-describedby="ran-booster-extension-compatibility-ran-booster-bitbucket">Incompatible</button>', 'Active in WordPress. The listed release 0.1.0-beta.21 is incompatible with this version of Booster.' ),
				array( '>Active<', 'name="action" value="ran_booster_extension_activate"' ),
			),
			'portability api 3 rejects api 6 migrator' => array(
				15,
				17,
				3,
				3,
				array( $migrator => array( 'Name' => 'Migrator' ) ),
				array( $migrator ),
				array( 'disabled aria-describedby="ran-booster-extension-compatibility-ran-booster-wp-pusher-migrator">Incompatible</button>', 'Active in WordPress. The listed release 0.1.0-beta.15 is incompatible with this version of Booster.' ),
				array( '>Active<' ),
			),
			'portability api 5 hides install for api 6 migrator' => array(
				15,
				17,
				5,
				3,
				array(),
				array(),
				array( 'name="extension_id" value="ran-booster-bitbucket"', 'ran-booster-extension-card__compatibility--incompatible' ),
				array( 'name="extension_id" value="ran-booster-wp-pusher-migrator"', 'compatibility-incompatible' ),
			),
			'older installed migrator is not presented as selected' => array(
				15,
				17,
				6,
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
				6,
				3,
				array(
					$migrator  => array(
						'Name'    => 'WP Pusher Migrator',
						'Version' => '0.1.0-beta.15-dev',
					),
					$bitbucket => array(
						'Name'    => 'Bitbucket',
						'Version' => '0.1.0-beta.21+local',
					),
				),
				array(),
				array(
					'Your installed version 0.1.0-beta.15-dev is newer and has not been qualified for this catalogue. Review it in <a href="https://example.test/wp-admin/plugins.php?s=WP%20Pusher%20Migrator">Plugins<span class="screen-reader-text">: RAN Booster Migrator for WP Pusher</span></a>.',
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
		self::assert_contains_all( $output, $contains );
		self::assert_omits_all( $output, $excludes );
	}

	public function test_denied_request_renders_nothing_and_inventory_failure_redacts_details(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		self::assertSame( '', $this->render() );
		self::assertSame( array( 'manage_options' ), $GLOBALS['ran_booster_test_capability_checks'] );

		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$GLOBALS['ran_booster_extensions_plugins_failure']          = new \RuntimeException( 'private path' );
		$output = $this->render();
		self::assertStringContainsString( 'Extensions are temporarily unavailable.', $output );
		self::assert_omits_all( $output, array( 'private path', 'plugin-card' ) );
	}

	public function test_curated_artwork_stays_stable_when_active_and_fallback_tile_renders_only_without_image_url(): void {
		$curated_extension = array_fill_keys( array( 'details', 'banner_url', 'banner_2x_url', 'manual_install_url' ), '' )
			+ array_fill_keys( array( 'features', 'requirements' ), array() )
			+ array(
				'id'                            => 'ran-booster-bitbucket',
				'provider_code'                 => 'bb',
				'name'                          => 'Bitbucket Cloud',
				'title'                         => 'RAN Booster for Bitbucket Cloud',
				'description'                   => 'Deploy from Bitbucket Cloud repositories.',
				'plugin'                        => 'ran-booster-bitbucket/ran-booster-bitbucket.php',
				'image_url'                     => 'https://example.test/assets/extensions/bitbucket-cloud.svg',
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
			);

		// Curated static 128x128 SVG stays rendered in both active and inactive states (no active-state visual snap).
		$provider_extensions = array( 'bb' => $this->extension_metadata( '#1868DB', '#10364E' ) );
		$active_curated_html = $this->render_extensions_view( array( $curated_extension ), $provider_extensions );
		self::assert_contains_all(
			$active_curated_html,
			array(
				'<img class="plugin-icon" src="https://example.test/assets/extensions/bitbucket-cloud.svg" alt="">',
				'<img class="ran-booster-extension-banner__icon" src="https://example.test/assets/extensions/bitbucket-cloud.svg" width="128" height="128" alt="">',
				'RAN Booster for Bitbucket Cloud',
			)
		);
		self::assertStringNotContainsString( 'ran-booster-extension-tile', $active_curated_html );

		$inactive_curated           = $curated_extension;
		$inactive_curated['active'] = false;
		self::assert_contains_all(
			$this->render_extensions_view( array( $inactive_curated ), $provider_extensions ),
			array(
				'<img class="plugin-icon" src="https://example.test/assets/extensions/bitbucket-cloud.svg" alt="">',
				'<img class="ran-booster-extension-banner__icon" src="https://example.test/assets/extensions/bitbucket-cloud.svg" width="128" height="128" alt="">',
			)
		);

		// Extensions without a curated image_url render the Series 0100 fallback tile, resolving provider or add-on metadata without custom icon_paths.
		$no_artwork_provider              = $curated_extension;
		$no_artwork_provider['image_url'] = '';
		$provider_fallback_html           = $this->render_extensions_view( array( $no_artwork_provider ), $provider_extensions );
		self::assert_contains_all(
			$provider_fallback_html,
			array(
				'<svg class="plugin-icon ran-booster-extension-tile"',
				'<svg class="ran-booster-extension-banner__icon ran-booster-extension-tile"',
				'fill="#f2efe5"',
				'<path fill="#10364e" d="M5.63 8.55',
				'<path fill="#1868db" d="M4.85 13.00',
				'<rect class="ran-booster-extension-tile__band" x="0" y="98" width="128" height="30" fill="#1868db"/>',
			)
		);
		self::assertStringNotContainsString( 'd="M1 2h14v12H1z"', $provider_fallback_html );

		// Low-contrast primary_color falls back to Booster Navy (#10364e).
		$low_contrast_html = $this->render_extensions_view( array( $no_artwork_provider ), array( 'bb' => $this->extension_metadata( '#facc15' ) ) );
		self::assertStringContainsString( '<rect class="ran-booster-extension-tile__band" x="0" y="98" width="128" height="30" fill="#10364e"/>', $low_contrast_html );
		self::assertStringNotContainsString( '#facc15', $low_contrast_html );

		// Non-provider add-on without image_url resolves ExtensionMetadata from AdminAddOnRegistry ($add_on_extensions).
		$no_artwork_addon                  = $no_artwork_provider;
		$no_artwork_addon['id']            = 'ran-booster-custom-addon';
		$no_artwork_addon['provider_code'] = '';
		$addon_fallback_html               = $this->render_extensions_view(
			array( $no_artwork_addon ),
			array(),
			array( 'ran-booster-custom-addon' => $this->extension_metadata( '#428bca' ) )
		);
		self::assert_contains_all(
			$addon_fallback_html,
			array(
				'<svg class="plugin-icon ran-booster-extension-tile"',
				'class="ran-booster-extension-tile__mark ran-booster-extension-tile__mark--stroke" transform="translate(32 16) scale(2.6667)" fill="none" stroke="#428bca"',
				'<rect class="ran-booster-extension-tile__band" x="0" y="98" width="128" height="30" fill="#428bca"/>',
			)
		);
		self::assertStringNotContainsString( 'd="M1 2h14v12H1z"', $addon_fallback_html );
	}

	private function define_apis( int $provider, int $addon, int $portability, int $interaction ): void {
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', $provider );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', $addon );
		define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', $portability );
		define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', $interaction );
	}

	private function render( ?CoreContainer $container = null ): string {
		$resolved   = $container ?? $this->container();
		$controller = new ExtensionsController( $resolved, dirname( __DIR__, 2 ), 'https://example.test/wp-content/plugins/ran-booster' );
		ob_start();
		$controller->render_page();
		$output = (string) ob_get_clean();

		if ( null === $container ) {
			$dashboard = $resolved->make( 'RAN\\Dashboard' );
			foreach ( $dashboard->extension_calls as $call ) {
				self::assertNotEmpty( $call['extensions'] );
				self::assertNotSame( '', $call['plugins_url'] );
			}
		}

		return $output;
	}

	/**
	 * @param list<array<string, mixed>>       $extensions
	 * @param array<string, ExtensionMetadata> $provider_extensions
	 * @param array<string, ExtensionMetadata> $add_on_extensions
	 */
	private function render_extensions_view( array $extensions, array $provider_extensions, array $add_on_extensions = array() ): string {
		$plugins_url = 'https://example.test/wp-admin/plugins.php';
		self::assertNotEmpty( $extensions );
		self::assertTrue( array() !== $provider_extensions || array() !== $add_on_extensions );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/extensions.php';

		return (string) ob_get_clean();
	}

	private function extension_metadata( string $primary_color, ?string $secondary_color = null ): ExtensionMetadata {
		return new ExtensionMetadata( primary_color: $primary_color, secondary_color: $secondary_color, icon_view_box: '0 0 16 16', icon_paths: array( 'M1 2h14v12H1z' ) );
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
				/** @var list<array{extensions: list<array<string, mixed>>, plugins_url: string}> */
				public array $extension_calls = array();
				/** @param list<mixed> $arguments */
				public function __call( string $name, array $arguments ): string {
					unset( $arguments );
					return $name;
				}
				/** @param list<array<string, mixed>> $extensions */
				public function get_extensions( array $extensions, string $plugins_url ): void {
					$this->extension_calls[] = array(
						'extensions'  => $extensions,
						'plugins_url' => $plugins_url,
					);
					require dirname( __DIR__, 2 ) . '/views/extensions.php';
				}
			}
		);

		return $container;
	}
}
