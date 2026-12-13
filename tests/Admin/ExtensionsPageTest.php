<?php
/**
 * Covers Extensions page menu registration, catalogue card states, details dialogs, and notices.
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ExtensionsController;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Internal\CoreContainer;

require_once dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/src/Contract/ReleaseVersion.php';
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
	public function test_registers_the_overview_and_transporter_routes_before_extensions(): void {
		$booster = $this->booster();
		$booster->admin_menu();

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
			array(
				'parent_slug' => 'ran-booster',
				'page_title'  => 'Booster',
				'menu_title'  => 'Overview',
				'capability'  => 'manage_options',
				'menu_slug'   => 'ran-booster',
			),
			array_diff_key( $GLOBALS['ran_booster_extensions_page_submenus'][0], array( 'callback' => true ) )
		);
		self::assertSame( 'get_index', ( $GLOBALS['ran_booster_extensions_page_submenus'][0]['callback'] )() );
		self::assertSame( '', $GLOBALS['ran_booster_extensions_page_menus'][0]['callback'] );
		self::assertSame(
			array(
				'parent_slug' => 'ran-booster',
				'page_title'  => 'Transporter',
				'menu_title'  => 'Transporter',
				'capability'  => 'manage_options',
				'menu_slug'   => 'ran-booster-transporter',
			),
			array_diff_key( $GLOBALS['ran_booster_extensions_page_submenus'][5], array( 'callback' => true ) )
		);
		self::assertSame( 'get_transporter', ( $GLOBALS['ran_booster_extensions_page_submenus'][5]['callback'] )() );
		self::assertSame(
			array(
				'parent_slug' => 'ran-booster',
				'page_title'  => 'Extensions',
				'menu_title'  => 'Extensions',
				'capability'  => 'manage_options',
				'menu_slug'   => 'ran-booster-extensions',
			),
			array_diff_key( $GLOBALS['ran_booster_extensions_page_submenus'][6], array( 'callback' => true ) )
		);
		self::assertIsCallable( $GLOBALS['ran_booster_extensions_page_submenus'][6]['callback'] );
		ob_start();
		( $GLOBALS['ran_booster_extensions_page_submenus'][6]['callback'] )();
		self::assertStringContainsString( 'Bitbucket Cloud', (string) ob_get_clean() );
		self::assertSame(
			array(
				'parent_slug' => 'ran-booster',
				'page_title'  => 'Troubleshooting',
				'menu_title'  => 'Troubleshooting',
				'capability'  => 'manage_options',
				'menu_slug'   => 'admin.php?page=ran-booster&tab=troubleshooting',
				'callback'    => null,
			),
			$GLOBALS['ran_booster_extensions_page_submenus'][8]
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_registers_translated_menu_copy_without_changing_its_word_press_route_contract(): void {
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster'] = array(
			'Overview'        => 'Vue d’ensemble',
			'Install Plugin'  => 'Installer une extension',
			'Managed Plugins' => 'Extensions gérées',
			'Plugins'         => 'Extensions',
			'Install Theme'   => 'Installer une apparence',
			'Managed Themes'  => 'Apparences gérées',
			'Themes'          => 'Apparences',
			'Transporter'     => 'Transfert',
			'Extensions'      => 'Modules',
			'Troubleshooting' => 'Dépannage',
		);

		$booster = $this->booster();
		$booster->admin_menu();

		self::assertSame( 'Booster', $GLOBALS['ran_booster_extensions_page_menus'][0]['page_title'] );
		self::assertSame( 'Booster', $GLOBALS['ran_booster_extensions_page_menus'][0]['menu_title'] );
		self::assertSame( 'manage_options', $GLOBALS['ran_booster_extensions_page_menus'][0]['capability'] );
		self::assertSame( 'ran-booster', $GLOBALS['ran_booster_extensions_page_menus'][0]['menu_slug'] );

		self::assertSame(
			array(
				array( 'ran-booster', 'Booster', 'Vue d’ensemble', 'manage_options', 'ran-booster', 'get_index' ),
				array( 'ran-booster', 'Installer une extension', 'Installer une extension', 'manage_options', 'ran-booster-plugins-create', 'get_plugins_create' ),
				array( 'ran-booster', 'Extensions gérées', 'Extensions', 'manage_options', 'ran-booster-plugins', 'get_plugins' ),
				array( 'ran-booster', 'Installer une apparence', 'Installer une apparence', 'manage_options', 'ran-booster-themes-create', 'get_themes_create' ),
				array( 'ran-booster', 'Apparences gérées', 'Apparences', 'manage_options', 'ran-booster-themes', 'get_themes' ),
				array( 'ran-booster', 'Transfert', 'Transfert', 'manage_options', 'ran-booster-transporter', 'get_transporter' ),
				array( 'ran-booster', 'Modules', 'Modules', 'manage_options', 'ran-booster-extensions', 'extensions_page_callable' ),
				array( 'ran-booster', 'Settings', 'Settings', 'manage_options', 'ran-booster-settings', 'get_settings' ),
				array( 'ran-booster', 'Dépannage', 'Dépannage', 'manage_options', 'admin.php?page=ran-booster&tab=troubleshooting', null ),
			),
			array_map(
				static fn ( array $submenu ): array => array(
					$submenu['parent_slug'],
					$submenu['page_title'],
					$submenu['menu_title'],
					$submenu['capability'],
					$submenu['menu_slug'],
					'ran-booster-extensions' === $submenu['menu_slug'] && is_callable( $submenu['callback'] )
						? 'extensions_page_callable'
						: ( is_array( $submenu['callback'] )
							? ( $submenu['callback'][1] ?? null )
							: ( is_callable( $submenu['callback'] ) ? ( $submenu['callback'] )() : null ) ),
				),
				$GLOBALS['ran_booster_extensions_page_submenus']
			)
		);
	}

	public function test_menu_icon_preserves_source_geometry_for_word_press_recoloring(): void {
		$this->booster()->admin_menu();
		$icon = $GLOBALS['ran_booster_extensions_page_menus'][0]['icon_url'];
		self::assertStringStartsWith( 'data:image/svg+xml;base64,', $icon );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Inspect the registered SVG data URI.
		$svg = base64_decode( substr( $icon, strlen( 'data:image/svg+xml;base64,' ) ), true );
		self::assertIsString( $svg );
		$source   = simplexml_load_file( dirname( __DIR__, 2 ) . '/assets/nozzle-sm-menu-three-rings.svg' );
		$rendered = simplexml_load_string( $svg );
		self::assertNotFalse( $source );
		self::assertNotFalse( $rendered );
		self::assertSame( (string) $source['viewBox'], (string) $rendered['viewBox'] );
		$index = 0;
		foreach ( $rendered->path as $path ) {
			$circle   = $source->circle[ $index ];
			$cx       = (float) $circle['cx'];
			$cy       = (float) $circle['cy'];
			$outer    = (float) $circle['r'] + (float) $circle['stroke-width'] / 2;
			$inner    = (float) $circle['r'] - (float) $circle['stroke-width'] / 2;
			$expected = sprintf( 'M%s %sa%s %s 0 1 0 %s 0a%s %s 0 1 0 -%s 0M%s %sa%s %s 0 1 0 %s 0a%s %s 0 1 0 -%s 0', $cx - $outer, $cy, $outer, $outer, 2 * $outer, $outer, $outer, 2 * $outer, $cx - $inner, $cy, $inner, $inner, 2 * $inner, $inner, $inner, 2 * $inner );
			self::assertSame( $expected, (string) $path['d'] );
			self::assertSame( 'evenodd', (string) $path['fill-rule'] );
			self::assertSame( '#F2EFE5', (string) $path['fill'] );
			++$index;
		}
		self::assertCount( 3, $rendered->path );
		foreach ( array( 'cx', 'cy', 'r', 'fill' ) as $attribute ) {
			self::assertSame( (string) $source->circle[3][ $attribute ], (string) $rendered->circle[0][ $attribute ] );
		}
		self::assertStringNotContainsString( 'stroke=', $svg );
		self::assertStringNotContainsString( 'fill="none"', $svg );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_selects_troubleshooting_submenu_only_for_its_existing_route(): void {
		$this->booster()->admin_menu();
		$select = $GLOBALS['ran_booster_extensions_page_filters']['submenu_file'];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the test's simulated request.
		$original = $_GET;
		try {
			foreach ( array( null, 'installation', 'diagnostics', 'activity', 'logging', 'support-report', 'invalid' ) as $panel ) {
				$_GET = array(
					'page' => 'ran-booster',
					'tab'  => '  TROUBLESHOOTING  ',
				);
				if ( null !== $panel ) {
					$_GET['panel'] = $panel;
				}
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Capture the simulated request for the immutability assertion.
				$request = $_GET;
				self::assertSame( 'admin.php?page=ran-booster&tab=troubleshooting', $select( 'ran-booster' ) );
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verify menu selection does not mutate the simulated request.
				self::assertSame( $request, $_GET );
			}
			foreach ( array(
				array(
					'page' => 'other',
					'tab'  => 'troubleshooting',
				),
				array(
					'page' => 'ran-booster',
					'tab'  => 'overview',
				),
				array(
					'page' => 'ran-booster',
					'tab'  => array( 'troubleshooting' ),
				),
				array(
					'page' => array( 'ran-booster' ),
					'tab'  => 'troubleshooting',
				),
				array( 'page' => 'ran-booster' ),
			) as $request ) {
				$_GET = $request;
				self::assertSame( 'existing-menu', $select( 'existing-menu' ) );
			}
		} finally {
			$_GET = $original;
		}
	}

	public function test_dashboard_routes_extensions_through_the_shared_page_frame(): void {
		$dashboard = new class() extends Dashboard {
			/** @var array<string, mixed> */
			public array $captured = array();

			public function __construct() {}

			protected function render( $view, $data = array() ) {
				$this->captured = array(
					'view' => $view,
					'data' => $data,
				);

				return true;
			}
		};

		self::assertTrue( $dashboard->get_extensions( array( array( 'id' => 'example' ) ), '/plugins.php' ) );
		self::assertSame( 'extensions', $dashboard->captured['view'] );
		self::assertArrayNotHasKey( 'tabs', $dashboard->captured['data'] );
		self::assertSame( '/plugins.php', $dashboard->captured['data']['plugins_url'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_renders_release_specific_install_and_details_actions(): void {
		$this->define_apis_compatible_with_existing_extension_catalogue();

		$output = $this->render();

		self::assertStringContainsString( 'class="ran-booster-page-shell ran-booster-extensions plugin-install-php"', $output );
		self::assertSame( 2, substr_count( $output, 'class="plugin-card plugin-card-' ) );
		self::assertSame( 2, substr_count( $output, 'class="plugin-card-top"' ) );
		self::assertSame( 2, substr_count( $output, 'data-ran-booster-card="extensions"' ) );
		self::assertStringContainsString( 'data-extension="ran-booster-bitbucket" data-ran-booster-card="extensions"', $output );
		self::assertStringContainsString( 'data-extension="ran-booster-wp-pusher-migrator" data-ran-booster-card="extensions"', $output );
		self::assertSame( 2, substr_count( $output, 'class="name column-name"' ) );
		self::assertSame( 2, substr_count( $output, 'class="desc column-description"' ) );
		self::assertSame( 2, substr_count( $output, 'class="authors"' ) );
		self::assertSame( 2, substr_count( $output, 'class="plugin-card-bottom"' ) );
		self::assertSame( 2, substr_count( $output, 'class="vers column-rating ran-booster-extension-card__metadata"' ) );
		self::assertSame( 2, substr_count( $output, 'class="column-compatibility"' ) );
		self::assertStringNotContainsString( 'ran-booster-extension-card__body', $output );
		self::assertStringContainsString( 'class="ran-booster-page-heading__title">Extensions</h2>', $output );
		self::assertStringContainsString( 'class="ran-booster-page-heading__description">Add focused capabilities', $output );
		self::assertStringNotContainsString( '<h1', $output );
		self::assertSame( 2, substr_count( $output, '>Free<' ) );
		self::assertStringNotContainsString( '>Availability<', $output );
		self::assertStringNotContainsString( '>Maturity<', $output );
		self::assert_badge( $output, 'Free', 'none', 2 );
		self::assert_badge( $output, 'Beta', 'none', 2 );
		self::assert_badge( $output, 'Not installed', 'none', 2 );
		self::assertSame( 0, substr_count( $output, '>Sponsor<' ) );
		self::assertStringNotContainsString( 'Subscriber', $output );
		self::assertStringNotContainsString( 'Get access', $output );
		self::assertStringNotContainsString( 'Sponsor packages', $output );
		self::assertSame( 2, substr_count( $output, '>Beta<' ) );
		self::assertSame( 2, substr_count( $output, '>Install</button>' ) );
		self::assertSame( 2, substr_count( $output, 'name="action" value="ran_booster_extension_install"' ) );
		self::assertStringContainsString( 'name="extension_id" value="ran-booster-bitbucket"', $output );
		self::assertStringContainsString( 'name="extension_id" value="ran-booster-wp-pusher-migrator"', $output );
		self::assertStringContainsString( 'name="_wpnonce" value="ran_booster_extension_install_ran-booster-bitbucket"', $output );
		self::assertStringContainsString( 'name="_wpnonce" value="ran_booster_extension_install_ran-booster-wp-pusher-migrator"', $output );
		self::assertStringContainsString( 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/releases/tag/v0.1.0-beta.21', $output );
		self::assertStringContainsString( 'https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator/releases/tag/v0.1.0-beta.13', $output );
		self::assertSame( 2, substr_count( $output, '>Release page</a>' ) );
		self::assertStringNotContainsString( 'Download the attached plugin ZIP', $output );
		self::assertStringNotContainsString( '>Sponsor install<', $output );
		self::assertStringNotContainsString( '>Install unavailable<', $output );
		self::assertSame( 0, substr_count( $output, ' disabled aria-disabled="true"' ) );
		self::assertSame( 2, substr_count( $output, 'Compatible with your version of Booster' ) );
		self::assertSame( 2, substr_count( $output, 'class="compatibility-compatible"' ) );
		self::assertSame( 2, substr_count( $output, \RAN\Admin\Component\NoticeIcon::status_markup( 'success' ) ) );
		self::assertStringNotContainsString( '<span aria-hidden="true">✓</span>', $output );
		self::assertStringNotContainsString( '<span aria-hidden="true">×</span>', $output );
		self::assertSame( 4, substr_count( $output, 'with your version of Booster' ) );
		self::assertSame( 2, substr_count( $output, '>More details</a>' ) );
		self::assertSame( 2, substr_count( $output, '<ul class="plugin-action-buttons">' ) );
		self::assertSame( 4, substr_count( $output, '<a class="ran-booster-extension-details-link" href="#ran-booster-extension-details-ran-booster-' ) );
		self::assertSame( 2, substr_count( $output, 'href="#ran-booster-extension-details-ran-booster-bitbucket" data-ran-booster-extension-details="ran-booster-bitbucket" data-title="Bitbucket Cloud"' ) );
		self::assertSame( 4, substr_count( $output, 'aria-label="More details about ' ) );
		self::assertSame( 2, substr_count( $output, 'class="ran-booster-extension-details"' ) );
		self::assertStringContainsString( '<div id="ran-booster-extension-details-ran-booster-bitbucket-content" class="ran-booster-extension-details">', $output );
		self::assertSame( 1, substr_count( $output, '>About this extension<' ) );
		self::assertSame( 1, substr_count( $output, '>What it adds<' ) );
		self::assertSame( 2, substr_count( $output, '>Requirements<' ) );
		self::assertStringNotContainsString( 'Before you install', $output );
		self::assertStringNotContainsString( 'compatible with this extension', $output );
		self::assertSame( 2, substr_count( $output, 'WordPress 7.0 or later and PHP 8.3 or later.' ) );
		self::assertSame( 1, substr_count( $output, '<section id="ran-booster-extension-details-ran-booster-bitbucket" class="ran-booster-extension-details-host" aria-labelledby="ran-booster-extension-details-ran-booster-bitbucket-title" data-ran-booster-dialog-sections="details" hidden>' ) );
		self::assertSame( 2, substr_count( $output, 'data-ran-booster-dialog-sections="details" hidden>' ) );
		self::assertSame( 2, substr_count( $output, 'class="ran-booster-extension-details__section" data-ran-booster-dialog-section-label="Details">' ) );
		self::assertStringContainsString( '<div id="ran-booster-extension-details-ran-booster-bitbucket-section-details" class="ran-booster-extension-details__section"', $output );
		self::assertStringContainsString( '<div id="ran-booster-extension-details-ran-booster-bitbucket-aside" class="ran-booster-extension-details__sidebar">', $output );
		self::assertStringNotContainsString( '<aside', $output );
		self::assertSame( 2, substr_count( $output, '<li><div id="ran-booster-extension-action-ran-booster-' ) );
		self::assertStringContainsString( '<li><div id="ran-booster-extension-action-ran-booster-bitbucket" class="ran-booster-extension-card__action">', $output );
		self::assertSame( 2, substr_count( $output, 'class="ran-booster-extension-banner ran-booster-extension-banner--fallback"' ) );
		self::assertStringContainsString( '<img class="ran-booster-extension-banner__icon" src="https://example.test/wp-content/plugins/ran-booster/assets/extensions/bitbucket-cloud.svg" width="128" height="128" alt="">', $output );
		self::assertStringNotContainsString( 'ran-booster-extension-banner__image', $output );
		self::assertSame( 2, substr_count( $output, '>Version</dt>' ) );
		self::assertStringContainsString( '<dd>0.1.0-beta.21</dd>', $output );
		self::assertStringContainsString( '<dd>0.1.0-beta.13</dd>', $output );
		self::assertStringNotContainsString( 'Installed version', $output );
		self::assertStringContainsString( '<dd><a href="https://github.com/RocketsAreNostalgic/ran-booster-bitbucket">RocketsAreNostalgic/ran-booster-bitbucket</a></dd>', $output );
		self::assertStringNotContainsString( '>Author<', $output );
		self::assertStringNotContainsString( 'Requires WordPress', $output );
		self::assertSame( 2, substr_count( $output, 'class="ran-booster-extension-details-host__description"' ) );
		self::assertStringNotContainsString( 'thickbox', $output );
		self::assertStringNotContainsString( 'TB_inline', $output );
		self::assertStringNotContainsString( 'class="hidden"', $output );
		self::assertStringNotContainsString( 'ran-booster-extension-details__tabs', $output );
		self::assertStringNotContainsString( 'ran-booster-assisted-hooks', $output );
		self::assertStringContainsString( 'Move WP Pusher packages into Booster without reinstalling.', $output );
		self::assertStringContainsString( 'Deploy from Bitbucket Cloud repositories.', $output );
		self::assertStringContainsString( 'Adopted packages start with deployments disabled.', $output );
		self::assertStringContainsString( 'Migrator removes each WP Pusher entry only after Booster verifies the adopted package with deployments disabled.', $output );
		self::assertStringContainsString( '/assets/extensions/bitbucket-cloud.svg', $output );
		self::assertStringNotContainsString( 'Release Deployments', $output );
		self::assertStringNotContainsString( '/assets/extensions/release-deployments.svg', $output );
		self::assertStringNotContainsString( 'placehold.co', $output );
		self::assertStringNotContainsString( 'install-now', $output );
		self::assertStringNotContainsString( 'plugin-information?', $output );
		self::assertStringNotContainsString( '<iframe', $output );
		self::assertSame( 2, substr_count( $output, '<form method="post"' ) );
		self::assertStringNotContainsString( 'RAN_BOOSTER_', $output );
		self::assertLessThan( strpos( $output, 'WP Pusher Migrator' ), strpos( $output, 'Bitbucket Cloud' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_install_action_requires_plugin_install_capability(): void {
		$this->define_apis_compatible_with_existing_extension_catalogue();
		$GLOBALS['ran_booster_test_capabilities']['install_plugins'] = false;
		$output = $this->render();
		self::assertStringNotContainsString( 'name="action" value="ran_booster_extension_install"', $output );
		self::assertStringContainsString( 'You do not have permission to install plugins.', $output );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_install_success_notice_requires_matching_inactive_selected_release(): void {
		$this->define_apis_compatible_with_existing_extension_catalogue();
		$_GET['ran_booster_extension_result'] = 'installed';
		$_GET['ran_booster_extension_id']     = 'ran-booster-bitbucket';
		$output                               = $this->render();
		self::assertStringNotContainsString( 'Extension installed.', $output );
		self::assertStringContainsString( 'class="notice notice-info inline ran-wp-ui-notice ran-wp-ui-box-sizing is-info" data-feedback-key="extension_result"', $output );
		self::assertStringContainsString( 'data-ran-booster-ui-notice-intent="info"', $output );
		self::assertStringContainsString( '<p>Check the current extension status in Plugins.</p>', $output );
		$plugin = 'ran-booster-bitbucket/ran-booster-bitbucket.php';
		$GLOBALS['ran_booster_extensions_plugins'][ $plugin ] = array( 'Version' => '0.1.0-beta.20' );
		$output = $this->render();
		self::assertStringNotContainsString( 'Extension installed.', $output );
		self::assertStringContainsString( 'data-ran-booster-ui-notice-intent="info"', $output );
		$GLOBALS['ran_booster_extensions_plugins'][ $plugin ] = array( 'Version' => '0.1.0-beta.21' );
		$output = $this->render();
		self::assertStringContainsString( 'Extension installed.', $output );
		self::assertStringContainsString( 'data-feedback-key="extension_installed" data-intent="success" role="status">Extension installed.</div>', $output );
		self::assertStringNotContainsString( 'notice-success', $output );
		$_GET['ran_booster_extension_id'] = '<script>alert(1)</script>';
		$output                           = $this->render();
		self::assertStringNotContainsString( 'Extension installed.', $output );
		self::assertStringNotContainsString( 'data-feedback-key="extension_result"', $output );
		self::assertStringNotContainsString( '<script>alert(1)</script>', $output );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_install_result_uses_only_fixed_safe_messages(): void {
		$this->define_apis_compatible_with_existing_extension_catalogue();
		$_GET['ran_booster_extension_id']     = 'ran-booster-bitbucket';
		$_GET['ran_booster_extension_result'] = 'failed';
		$output                               = $this->render();
		self::assertStringContainsString( 'The extension could not be installed.', $output );
		self::assertStringContainsString( 'class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning"', $output );
		// The inline notice is the one element and the record; the host reads its key and text from it.
		self::assertStringContainsString( 'class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-feedback-key="extension_result"', $output );
		self::assertSame( 1, substr_count( $output, 'extension_result' ) );
		self::assertStringNotContainsString( 'data-intent="success"', $output );
		self::assertStringNotContainsString( 'data-ran-booster-feedback', $output );
		$_GET['ran_booster_extension_result'] = '<script>alert(1)</script>';
		$output                               = $this->render();
		self::assertStringNotContainsString( '<script>alert(1)</script>', $output );
		self::assertStringNotContainsString( 'The extension could not be installed.', $output );
		$_GET['ran_booster_extension_result'] = array( 'failed' );
		self::assertStringNotContainsString( 'The extension could not be installed.', $this->render() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_renders_translated_catalogue_copy_and_not_installed_state_without_changing_product_data(): void {
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Deploy from Bitbucket Cloud repositories.'] = 'Déployez depuis les dépôts Bitbucket Cloud.';

		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Adopted packages start with deployments disabled.'] = 'Les paquets adoptés démarrent avec les déploiements désactivés.';

		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['WordPress 7.0 or later and PHP 8.3 or later.'] = 'WordPress 7.0 ou version ultérieure et PHP 8.3 ou version ultérieure.';

		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Free'] = 'Gratuit';
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Beta'] = 'Bêta & "test"';

		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Not installed'] = 'Non installé';

		$output = $this->render();

		self::assertStringContainsString( 'Déployez depuis les dépôts Bitbucket Cloud.', $output );
		self::assertStringContainsString( 'Les paquets adoptés démarrent avec les déploiements désactivés.', $output );
		self::assertStringContainsString( 'WordPress 7.0 ou version ultérieure et PHP 8.3 ou version ultérieure.', $output );
		self::assertSame( 2, substr_count( $output, '>Gratuit<' ) );
		self::assert_badge( $output, 'Bêta & "test"', 'none', 2 );
		self::assertStringContainsString( '>Bêta &amp; &quot;test&quot;</span>', $output );
		self::assertSame( 4, substr_count( $output, '>Non installé<' ) );
		self::assertStringContainsString( 'Bitbucket Cloud', $output );
		self::assertStringContainsString( 'WP Pusher Migrator', $output );
		self::assertStringContainsString( 'data-extension="ran-booster-bitbucket"', $output );
		self::assertStringContainsString( 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket#readme', $output );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_installed_state_comes_only_from_local_word_press_plugin_state(): void {
		$this->define_apis_compatible_with_existing_extension_catalogue();
		$GLOBALS['ran_booster_extensions_plugins']                = array(
			'ran-booster-bitbucket/ran-booster-bitbucket.php' => array( 'Name' => 'Bitbucket' ),
			'ran-booster-release-deployments/ran-booster-release-deployments.php' => array( 'Name' => 'Releases' ),
		);
		$GLOBALS['ran_booster_extensions_active_plugins']         = array( 'ran-booster-bitbucket/ran-booster-bitbucket.php' );
		$GLOBALS['ran_booster_extensions_network_active_plugins'] = array( 'ran-booster-release-deployments/ran-booster-release-deployments.php' );

		$output = $this->render();

		self::assertSame( 3, substr_count( $output, '>Active<' ) );
		self::assertSame( 0, substr_count( $output, '>Inactive<' ) );
		self::assertSame( 0, substr_count( $output, '>Installed, inactive<' ) );
		self::assertSame( 1, substr_count( $output, 'https://example.test/wp-admin/plugins.php' ) );
		self::assertSame( 2, substr_count( $output, '>More details</a>' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_renders_translated_active_and_installed_inactive_state_labels_without_changing_state_controls(): void {
		$this->define_apis_compatible_with_existing_extension_catalogue();
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster'] = array(
			'Active'              => 'Actif',
			'Installed, inactive' => 'Installé, inactif',
		);

		$GLOBALS['ran_booster_extensions_plugins'] = array(
			'ran-booster-bitbucket/ran-booster-bitbucket.php'           => array( 'Name' => 'Bitbucket' ),
			'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php' => array( 'Name' => 'WP Pusher Migrator' ),
		);

		$GLOBALS['ran_booster_extensions_active_plugins'] = array( 'ran-booster-bitbucket/ran-booster-bitbucket.php' );

		$output = $this->render();

		self::assert_badge( $output, 'Actif', 'stable', 1 );
		self::assert_badge( $output, 'Installé, inactif', 'none', 1 );
		self::assertSame( 3, substr_count( $output, '>Actif<' ) );
		self::assertSame( 2, substr_count( $output, '>Installé, inactif<' ) );
		self::assertSame( 1, substr_count( $output, '>Activate</button>' ) );
		self::assertSame( 2, substr_count( $output, 'https://example.test/wp-admin/plugins.php' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_installed_migrator_beta_ten_is_not_presented_as_the_selected_release(): void {
		$this->define_apis_compatible_with_existing_extension_catalogue();
		$GLOBALS['ran_booster_extensions_plugins']['ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php'] = array(
			'Name'    => 'WP Pusher Migrator',
			'Version' => '0.1.0-beta.10',
		);
		$GLOBALS['ran_booster_extensions_active_plugins'] = array( 'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php' );

		$output = $this->render();

		self::assertStringContainsString( '>Active<', $output );
		self::assertStringContainsString( 'The selected version 0.1.0-beta.13 release is compatible with your version of Booster. Your installed version 0.1.0-beta.10 is older; update it in Plugins.', $output );
		self::assertSame( 1, substr_count( $output, 'https://example.test/wp-admin/plugins.php' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_newer_installed_migrator_is_not_offered_a_downgrade_to_the_selected_release(): void {
		$this->define_apis_compatible_with_existing_extension_catalogue();
		$GLOBALS['ran_booster_extensions_plugins']['ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php'] = array(
			'Name'    => 'WP Pusher Migrator',
			'Version' => '0.1.0-beta.14',
		);

		$output = $this->render();

		self::assertStringContainsString( 'The selected version 0.1.0-beta.13 release is compatible with your version of Booster. Your installed version 0.1.0-beta.14 is newer and has not been qualified for this catalogue. Review it in Plugins.', $output );
		self::assertStringNotContainsString( 'update it in Plugins', $output );
		self::assertSame( 1, substr_count( $output, 'https://example.test/wp-admin/plugins.php' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_installed_migrator_without_a_version_requires_plugin_review_before_updating(): void {
		$this->define_apis_compatible_with_existing_extension_catalogue();
		$GLOBALS['ran_booster_extensions_plugins']['ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php'] = array( 'Name' => 'WP Pusher Migrator' );

		$output = $this->render();

		self::assertStringContainsString( 'The selected version 0.1.0-beta.13 release is compatible with your version of Booster. The installed extension version could not be verified; review it in Plugins before updating.', $output );
		self::assertSame( 1, substr_count( $output, 'https://example.test/wp-admin/plugins.php' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_installed_extension_version_comparison_follows_the_release_updater_contract(): void {
		$this->define_apis_compatible_with_existing_extension_catalogue();
		$GLOBALS['ran_booster_extensions_plugins'] = array(
			'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php' => array(
				'Name'    => 'WP Pusher Migrator',
				'Version' => '0.1.0-beta.13-dev',
			),
			'ran-booster-bitbucket/ran-booster-bitbucket.php'                   => array(
				'Name'    => 'Bitbucket',
				'Version' => '0.1.0-beta.21+local',
			),
		);

		$output = $this->render();

		self::assertStringContainsString( 'The selected version 0.1.0-beta.13 release is compatible with your version of Booster. Your installed version 0.1.0-beta.13-dev is newer and has not been qualified for this catalogue. Review it in Plugins.', $output );
		self::assertStringContainsString( 'The selected version 0.1.0-beta.21 release is compatible with your version of Booster. The installed extension version could not be verified; review it in Plugins before updating.', $output );
		self::assertStringNotContainsString( 'update it in Plugins', $output );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_mismatched_required_api_marks_the_card_incompatible(): void {
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 10 );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', 16 );
		define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', 2 );
		define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', 2 );
		$GLOBALS['ran_booster_extensions_plugins']['ran-booster-bitbucket/ran-booster-bitbucket.php'] = array( 'Name' => 'Bitbucket' );

		$output = $this->render();

		self::assertSame( 3, substr_count( $output, '>Incompatible<' ) );
		self::assertSame( 1, substr_count( $output, 'disabled aria-describedby="ran-booster-extension-compatibility-ran-booster-bitbucket">Incompatible</button>' ) );
		self::assertStringContainsString( '<span id="ran-booster-extension-compatibility-ran-booster-bitbucket" class="compatibility-incompatible">', $output );
		self::assertSame( 1, substr_count( $output, '>Manage plugin</a>' ) );
		self::assert_badge( $output, 'Incompatible', 'high', 1 );
		self::assertStringContainsString( 'requires a different version of Booster. Review its documentation before installing or updating.', $output );
		self::assertStringNotContainsString( '>Inactive<', $output );
		self::assertStringNotContainsString( '>Active<', $output );
		self::assertStringNotContainsString( 'name="action" value="ran_booster_extension_activate"', $output );
		self::assertStringNotContainsString( 'Active in WordPress.', $output );
		self::assertStringNotContainsString( 'not loaded by Booster', $output );
		// Once in the card footer and once in the dialog per card; never also in the action area.
		self::assertSame( 4, substr_count( $output, 'requires a different version of Booster. Review its documentation before installing or updating.' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_renders_translated_incompatible_state_label_while_keeping_its_error_state(): void {
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 10 );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', 16 );
		define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', 2 );
		define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', 2 );
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Incompatible'] = 'Incompatible traduit';

		$GLOBALS['ran_booster_extensions_plugins']['ran-booster-bitbucket/ran-booster-bitbucket.php'] = array( 'Name' => 'Bitbucket' );

		$output = $this->render();

		self::assert_badge( $output, 'Incompatible traduit', 'high', 1 );
		self::assertSame( 3, substr_count( $output, '>Incompatible traduit<' ) );
		self::assertStringContainsString( 'disabled aria-describedby="ran-booster-extension-compatibility-ran-booster-bitbucket">Incompatible traduit</button>', $output );
		self::assertStringNotContainsString( '>Inactive<', $output );
		self::assertStringNotContainsString( '>Incompatible<', $output );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_api_twelve_host_does_not_claim_compatibility_with_api_fifteen_bitbucket(): void {
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 12 );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', 17 );
		define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', 5 );
		define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', 3 );
		$GLOBALS['ran_booster_extensions_plugins']['ran-booster-bitbucket/ran-booster-bitbucket.php'] = array( 'Name' => 'Bitbucket' );
		$GLOBALS['ran_booster_extensions_active_plugins'] = array( 'ran-booster-bitbucket/ran-booster-bitbucket.php' );

		$output = $this->render();

		self::assertSame( 3, substr_count( $output, '>Incompatible<' ) );
		self::assert_badge( $output, 'Incompatible', 'high', 1 );
		self::assertStringContainsString( 'disabled aria-describedby="ran-booster-extension-compatibility-ran-booster-bitbucket">Incompatible</button>', $output );
		self::assertStringContainsString( '<p class="description">Active in WordPress. The listed release 0.1.0-beta.21 is incompatible with this version of Booster.</p>', $output );
		self::assertStringNotContainsString( 'not loaded by Booster', $output );
		self::assertStringContainsString( '<span id="ran-booster-extension-compatibility-ran-booster-bitbucket" class="compatibility-incompatible">', $output );
		self::assertStringContainsString( 'requires a different version of Booster. Review its documentation before installing or updating.', $output );
		self::assertStringContainsString( '>Manage plugin</a>', $output );
		self::assertStringNotContainsString( '>Active</button>', $output );
		self::assertStringNotContainsString( '>Active<', $output );
		self::assertSame( 1, substr_count( $output, '>Install</button>' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_api_three_host_does_not_claim_compatibility_with_api_five_migrator(): void {
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 15 );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', 17 );
		define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', 3 );
		define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', 3 );
		$GLOBALS['ran_booster_extensions_plugins']['ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php'] = array( 'Name' => 'Migrator' );
		$GLOBALS['ran_booster_extensions_active_plugins'] = array( 'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php' );

		$output = $this->render();

		self::assertSame( 3, substr_count( $output, '>Incompatible<' ) );
		self::assert_badge( $output, 'Incompatible', 'high', 1 );
		self::assertStringContainsString( 'disabled aria-describedby="ran-booster-extension-compatibility-ran-booster-wp-pusher-migrator">Incompatible</button>', $output );
		self::assertStringContainsString( '<p class="description">Active in WordPress. The listed release 0.1.0-beta.13 is incompatible with this version of Booster.</p>', $output );
		self::assertStringNotContainsString( 'not loaded by Booster', $output );
		self::assertStringContainsString( '<span id="ran-booster-extension-compatibility-ran-booster-wp-pusher-migrator" class="compatibility-incompatible">', $output );
		self::assertStringContainsString( 'requires a different version of Booster. Review its documentation before installing or updating.', $output );
		self::assertStringContainsString( '>Manage plugin</a>', $output );
		self::assertStringNotContainsString( '>Active</button>', $output );
		self::assertStringNotContainsString( '>Active<', $output );
		self::assertSame( 1, substr_count( $output, '>Install</button>' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_active_incompatible_card_links_status_button_to_footer_explanation_and_preserves_healthy_active_card(): void {
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 15 );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', 17 );
		define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', 4 );
		define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', 3 );
		$bitbucket                                 = 'ran-booster-bitbucket/ran-booster-bitbucket.php';
		$migrator                                  = 'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php';
		$GLOBALS['ran_booster_extensions_plugins'] = array(
			$bitbucket => array(
				'Name'    => 'RAN Booster Bitbucket Cloud',
				'Version' => '0.1.0-beta.21',
			),
			$migrator  => array(
				'Name'    => 'RAN Booster WP Pusher Migrator',
				'Version' => '0.1.0-beta.13',
			),
		);
		$GLOBALS['ran_booster_extensions_active_plugins'] = array( $bitbucket, $migrator );
		$_GET['ran_booster_extension_result']             = 'activated';
		$_GET['ran_booster_extension_id']                 = 'ran-booster-wp-pusher-migrator';

		$output = $this->render();

		self::assert_badge( $output, 'Active', 'stable', 1 );
		self::assert_badge( $output, 'Incompatible', 'high', 1 );
		self::assertStringContainsString( 'data-feedback-key="extension_activated" data-intent="success" role="status">Extension activated.</div>', $output );
		self::assertStringNotContainsString( 'Check the current extension status in Plugins.', $output );
		self::assertStringNotContainsString( 'not loaded by Booster', $output );
		self::assert_plugin_search_link( $output, 'RAN Booster Bitbucket Cloud' );
		self::assert_plugin_search_link( $output, 'RAN Booster WP Pusher Migrator' );

		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		self::assertTrue( $document->loadHTML( '<?xml encoding="UTF-8">' . $output ) );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$xpath = new \DOMXPath( $document );

		$migrator_buttons = $xpath->query( '//div[@id="ran-booster-extension-action-ran-booster-wp-pusher-migrator"]//button' );
		self::assertInstanceOf( \DOMNodeList::class, $migrator_buttons );
		self::assertSame( 1, $migrator_buttons->length );
		$migrator_button = $migrator_buttons->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $migrator_button );
		self::assertSame( 'Incompatible', $xpath->evaluate( 'string(.)', $migrator_button ) );
		self::assertTrue( $migrator_button->hasAttribute( 'disabled' ) );
		self::assertFalse( $migrator_button->hasAttribute( 'aria-disabled' ) );
		$described_by = $migrator_button->getAttribute( 'aria-describedby' );
		self::assertSame( 'ran-booster-extension-compatibility-ran-booster-wp-pusher-migrator', $described_by );

		$descriptions = $xpath->query( '//*[@id="' . $described_by . '"]' );
		self::assertInstanceOf( \DOMNodeList::class, $descriptions );
		self::assertSame( 1, $descriptions->length );
		$description = $descriptions->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $description );
		self::assertSame( 'compatibility-incompatible', $description->getAttribute( 'class' ) );
		self::assertStringContainsString( 'requires a different version of Booster. Review its documentation before installing or updating.', (string) $xpath->evaluate( 'string(.)', $description ) );
		self::assertSame(
			0.0,
			$xpath->evaluate( 'count(//div[@data-extension="ran-booster-wp-pusher-migrator"]//div[contains(@class, "action-links")]//*[@class="description"])' )
		);
		self::assertSame(
			'Active in WordPress. The listed release 0.1.0-beta.13 is incompatible with this version of Booster.',
			$xpath->evaluate( 'string(//div[@data-extension="ran-booster-wp-pusher-migrator"]//div[contains(@class, "column-description")]/p[@class="description"])' )
		);

		$bitbucket_buttons = $xpath->query( '//div[@id="ran-booster-extension-action-ran-booster-bitbucket"]//button' );
		self::assertInstanceOf( \DOMNodeList::class, $bitbucket_buttons );
		self::assertSame( 1, $bitbucket_buttons->length );
		$bitbucket_button = $bitbucket_buttons->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $bitbucket_button );
		self::assertSame( 'Active', $xpath->evaluate( 'string(.)', $bitbucket_button ) );
		self::assertTrue( $bitbucket_button->hasAttribute( 'disabled' ) );
		self::assertSame( 'true', $bitbucket_button->getAttribute( 'aria-disabled' ) );
		self::assertFalse( $bitbucket_button->hasAttribute( 'aria-describedby' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//div[@data-extension="ran-booster-bitbucket"]//div[contains(@class, "column-description")]/p[@class="description"])' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_active_incompatible_note_translates_and_compatible_inactive_without_permission_preserves_inactive_state(): void {
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 15 );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', 17 );
		define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', 4 );
		define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', 3 );
		$GLOBALS['ran_booster_test_capabilities']['activate_plugin']   = false;
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster'] = array(
			'Incompatible' => 'Non compatible',
			'Active in WordPress. The listed release %s is incompatible with this version of Booster.' => 'Actif dans WordPress. La version listée %s est incompatible avec cette version de Booster.',
		);
		$bitbucket                                 = 'ran-booster-bitbucket/ran-booster-bitbucket.php';
		$migrator                                  = 'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php';
		$GLOBALS['ran_booster_extensions_plugins'] = array(
			$bitbucket => array(
				'Name'    => 'Bitbucket',
				'Version' => '0.1.0-beta.21',
			),
			$migrator  => array(
				'Name'    => 'Migrator',
				'Version' => '0.1.0-beta.13',
			),
		);
		$GLOBALS['ran_booster_extensions_active_plugins'] = array( $migrator );

		$output = $this->render();

		self::assertStringContainsString( 'disabled aria-describedby="ran-booster-extension-compatibility-ran-booster-wp-pusher-migrator">Non compatible</button>', $output );
		self::assertStringContainsString( '<p class="description">Actif dans WordPress. La version listée 0.1.0-beta.13 est incompatible avec cette version de Booster.</p>', $output );
		self::assertStringContainsString( 'disabled aria-disabled="true">Inactive</button>', $output );
		self::assertStringContainsString( '<span class="description">You do not have permission to activate this plugin.</span>', $output );
		self::assertStringNotContainsString( 'name="action" value="ran_booster_extension_activate"', $output );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_portability_api_six_host_hides_install_for_the_api_five_migrator(): void {
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 15 );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', 17 );
		define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', 6 );
		define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', 3 );

		$output = $this->render();

		self::assertSame( 1, substr_count( $output, 'class="compatibility-incompatible"' ) );
		self::assertSame( 1, substr_count( $output, \RAN\Admin\Component\NoticeIcon::status_markup( 'success' ) ) );
		self::assertSame( 1, substr_count( $output, \RAN\Admin\Component\NoticeIcon::status_markup( 'error' ) ) );
		self::assertStringNotContainsString( '<span aria-hidden="true">✓</span>', $output );
		self::assertStringNotContainsString( '<span aria-hidden="true">×</span>', $output );
		self::assertSame( 2, substr_count( $output, 'The selected version 0.1.0-beta.13 release requires a different version of Booster. Review its documentation before installing or updating.' ) );
		self::assertSame( 1, substr_count( $output, '>Install</button>' ) );
		self::assertStringContainsString( 'name="extension_id" value="ran-booster-bitbucket"', $output );
		self::assertStringNotContainsString( 'name="extension_id" value="ran-booster-wp-pusher-migrator"', $output );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_inactive_card_offers_nonce_bound_activation_and_plugin_search(): void {
		$this->define_apis_compatible_with_existing_extension_catalogue();
		$GLOBALS['ran_booster_extensions_plugins']['ran-booster-bitbucket/ran-booster-bitbucket.php'] = array(
			'Name'    => 'RAN Booster Bitbucket Cloud',
			'Version' => '0.1.0-beta.21',
		);
		$output = $this->render();
		self::assertStringContainsString( 'name="action" value="ran_booster_extension_activate"', $output );
		self::assertStringContainsString( 'name="_wpnonce" value="activate-plugin_ran-booster-bitbucket/ran-booster-bitbucket.php"', $output );
		self::assert_plugin_search_link( $output, 'RAN Booster Bitbucket Cloud' );
		self::assertSame( 2, substr_count( $output, '>More details</a>' ) );
		self::assertSame( 1, substr_count( $output, '>Installed version</dt>' ) );
		if ( 1 !== preg_match( '/<div id="ran-booster-extension-action-ran-booster-bitbucket" class="ran-booster-extension-card__action">(.*?)<\/div><\/li>/s', $output, $m ) ) {
			self::fail( 'The Bitbucket card action wrapper is missing.' );
		}
		self::assertStringContainsString( 'name="action" value="ran_booster_extension_activate"', $m[1] );
		self::assertSame( 1, substr_count( $output, 'name="action" value="ran_booster_extension_activate"' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_shipped_banner_artwork_replaces_the_fallback_for_that_extension_only(): void {
		$this->define_apis_compatible_with_existing_extension_catalogue();
		$output = $this->render_with_banners( array( 'ran-booster-bitbucket/banner-772x250.png', 'ran-booster-bitbucket/banner-1544x500.webp', 'ran-booster-bitbucket/banner-1544x500.png' ) );

		$url = 'https://example.test/wp-content/plugins/ran-booster/assets/extensions/ran-booster-bitbucket/';
		self::assertStringContainsString( '<div id="ran-booster-extension-details-ran-booster-bitbucket-banner" class="ran-booster-extension-banner">', $output );
		self::assertStringContainsString( '<img class="ran-booster-extension-banner__image" src="' . $url . 'banner-772x250.png" srcset="' . $url . 'banner-772x250.png 1x, ' . $url . 'banner-1544x500.webp 2x" width="772" height="250" alt="" decoding="async">', $output );
		self::assertSame( 1, substr_count( $output, 'ran-booster-extension-banner__image' ) );
		self::assertStringContainsString( '<div id="ran-booster-extension-details-ran-booster-wp-pusher-migrator-banner" class="ran-booster-extension-banner ran-booster-extension-banner--fallback">', $output );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_single_banner_size_renders_without_a_srcset(): void {
		$this->define_apis_compatible_with_existing_extension_catalogue();
		$output = $this->render_with_banners( array( 'ran-booster-wp-pusher-migrator/banner-772x250.jpg' ) );

		self::assertStringContainsString( '<img class="ran-booster-extension-banner__image" src="https://example.test/wp-content/plugins/ran-booster/assets/extensions/ran-booster-wp-pusher-migrator/banner-772x250.jpg" width="772" height="250" alt="" decoding="async">', $output );
		self::assertStringNotContainsString( 'srcset', $output );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_selected_active_releases_keep_details_and_plugin_management_available(): void {
		$this->define_apis_compatible_with_existing_extension_catalogue();
		$bitbucket                                 = 'ran-booster-bitbucket/ran-booster-bitbucket.php';
		$migrator                                  = 'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php';
		$GLOBALS['ran_booster_extensions_plugins'] = array(
			$bitbucket => array(
				'Name'    => 'RAN Booster Bitbucket Cloud',
				'Version' => '0.1.0-beta.21',
			),
			$migrator  => array(
				'Name'    => 'RAN Booster WP Pusher Migrator',
				'Version' => '0.1.0-beta.13',
			),
		);
		$GLOBALS['ran_booster_extensions_active_plugins'] = array( $bitbucket, $migrator );

		$output = $this->render();

		self::assertSame( 2, substr_count( $output, 'disabled aria-disabled="true">Active</button>' ) );
		self::assertSame( 2, substr_count( $output, '>Manage plugin</a>' ) );
		self::assertSame( 2, substr_count( $output, '>More details</a>' ) );
		self::assert_plugin_search_link( $output, 'RAN Booster Bitbucket Cloud' );
		self::assert_plugin_search_link( $output, 'RAN Booster WP Pusher Migrator' );
		self::assertStringNotContainsString( 'name="action" value="ran_booster_extension_install"', $output );
		self::assertStringNotContainsString( 'name="action" value="ran_booster_extension_activate"', $output );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_activation_success_notice_requires_active_word_press_state(): void {
		$this->define_apis_compatible_with_existing_extension_catalogue();
		$plugin = 'ran-booster-bitbucket/ran-booster-bitbucket.php';
		$GLOBALS['ran_booster_extensions_plugins'][ $plugin ] = array( 'Version' => '0.1.0-beta.21' );
		$_GET['ran_booster_extension_result']                 = 'activated';
		$_GET['ran_booster_extension_id']                     = 'ran-booster-bitbucket';
		$output = $this->render();
		self::assertStringNotContainsString( 'Extension activated.', $output );
		self::assertStringContainsString( 'class="notice notice-info inline ran-wp-ui-notice ran-wp-ui-box-sizing is-info" data-feedback-key="extension_result"', $output );
		self::assertStringContainsString( 'data-ran-booster-ui-notice-intent="info"', $output );
		self::assertStringContainsString( '<p>Check the current extension status in Plugins.</p>', $output );

		$GLOBALS['ran_booster_extensions_active_plugins'] = array( $plugin );
		$output = $this->render();
		self::assertStringContainsString( 'Extension activated.', $output );
		self::assertStringContainsString( 'data-feedback-key="extension_activated" data-intent="success" role="status">Extension activated.</div>', $output );
		self::assertStringNotContainsString( 'notice-success', $output );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_result_notices_use_the_trimmed_copy(): void {
		$this->define_apis_compatible_with_existing_extension_catalogue();
		$_GET['ran_booster_extension_id'] = 'ran-booster-bitbucket';
		$expected                         = array(
			'plugin_php_incompatible'     => 'Requires a different PHP version. Review in Plugins.',
			'plugin_wp_incompatible'      => 'Requires a different WordPress version. Review in Plugins.',
			'plugin_wp_php_incompatible'  => 'Requires different WordPress and PHP versions. Review in Plugins.',
			'plugin_missing_dependencies' => 'Requires other plugins to be installed and active. Review in Plugins.',
			'activation_failed'           => 'Activation could not be confirmed. Check its status in Plugins and try again.',
			'failed'                      => 'The extension could not be installed. Try again or use its release page.',
		);
		foreach ( $expected as $code => $message ) {
			$_GET['ran_booster_extension_result'] = $code;
			self::assertStringContainsString( '<p>' . $message . '</p>', $this->render() );
		}
	}

	public function test_denied_request_renders_nothing(): void {
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;

		self::assertSame( '', $this->render() );
		self::assertSame( array( 'manage_options' ), $GLOBALS['ran_booster_test_capability_checks'] );
	}

	public function test_plugin_inventory_failure_renders_only_the_safe_shell(): void {
		$GLOBALS['ran_booster_extensions_plugins_failure'] = new \RuntimeException( 'private path' );

		$output = $this->render();

		self::assertStringContainsString( 'Extensions are temporarily unavailable.', $output );
		self::assertStringNotContainsString( 'private path', $output );
		self::assertStringNotContainsString( 'plugin-card', $output );
	}

	private static function assert_badge( string $html, string $label, string $intent, int $count ): void {
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		self::assertTrue( $document->loadHTML( '<?xml encoding="UTF-8">' . $html ) );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$xpath  = new \DOMXPath( $document );
		$badges = $xpath->query( '//span[@data-ran-booster-badge]' );
		self::assertInstanceOf( \DOMNodeList::class, $badges );
		$matched = 0;
		foreach ( $badges as $badge ) {
			self::assertInstanceOf( \DOMElement::class, $badge );
			if ( $label !== $xpath->evaluate( 'string(.)', $badge ) ) {
				continue;
			}
			++$matched;
			self::assertSame( $intent, $badge->getAttribute( 'data-ran-booster-badge-intent' ) );
			$classes = preg_split( '/\s+/', $badge->getAttribute( 'class' ) );
			self::assertIsArray( $classes );
			self::assertContains( 'ran-wp-ui-badge', $classes );
			self::assertContains( 'is-' . $intent . '-intent', $classes );
			self::assertSame( 0.0, $xpath->evaluate( 'count(./*)', $badge ) );
		}
		self::assertSame( $count, $matched );
	}

	private function define_apis_compatible_with_existing_extension_catalogue(): void {
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 15 );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', 17 );
		define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', 5 );
		define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', 3 );
	}

	private static function assert_plugin_search_link( string $html, string $expected ): void {
		preg_match_all( '/href="([^"]*plugins\.php\?[^"]*)"/', $html, $matches );
		$searches = array();
		foreach ( $matches[1] as $attribute ) {
			$url   = html_entity_decode( $attribute, ENT_QUOTES, 'UTF-8' );
			$parts = wp_parse_url( $url );
			$query = is_array( $parts ) ? ( $parts['query'] ?? null ) : null;
			if ( is_string( $query ) ) {
				parse_str( $query, $args ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_str_parse_str -- Decode the rendered URL for this assertion.
				$searches[] = $args['s'] ?? null;
			}
		}
		self::assertContains( $expected, $searches );
	}

	/**
	 * Render with banner files under an isolated plugin root.
	 *
	 * @param list<string> $files Paths below assets/extensions/.
	 */
	private function render_with_banners( array $files ): string {
		$root        = sys_get_temp_dir() . '/ran-booster-banner-' . bin2hex( random_bytes( 8 ) );
		$directories = array();
		try {
			foreach ( $files as $file ) {
				$directory = dirname( $root . '/assets/extensions/' . $file );
				if ( ! is_dir( $directory ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create an isolated local test fixture.
					self::assertTrue( mkdir( $directory, 0700, true ) );
					$directories[] = $directory;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write the isolated local fixture only.
				self::assertNotFalse( file_put_contents( $root . '/assets/extensions/' . $file, 'banner' ) );
			}

			return $this->render( $root );
		} finally {
			foreach ( $files as $file ) {
				if ( is_file( $root . '/assets/extensions/' . $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove the isolated local fixture.
					unlink( $root . '/assets/extensions/' . $file );
				}
			}
			foreach ( array_merge( $directories, array( $root . '/assets/extensions', $root . '/assets', $root ) ) as $directory ) {
				if ( is_dir( $directory ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the isolated local fixture directory.
					rmdir( $directory );
				}
			}
		}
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
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The get_extensions override preserves the View contract; the included extensions.php template reads both parameters as local variables.
				public function get_extensions( array $extensions, string $plugins_url ): void {
					require dirname( __DIR__, 2 ) . '/views/extensions.php';
				}
			}
		);

		return $container;
	}
}
