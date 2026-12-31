<?php
/**
 * Routing, capability, nonce, XSS, and API-compatibility tests for the Extensions page.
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
use RAN\Admin\Component\AdminIcon;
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

/** Verifies admin route capabilities, target-bound nonces, verified result notices, XSS rejection, and API compatibility. */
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
			array( 'ran-booster', 'ran-booster-plugins-create', 'ran-booster-plugins', 'ran-booster-themes-create', 'ran-booster-themes', 'ran-booster-transporter', 'ran-booster-extensions', 'ran-booster-settings', 'admin.php?page=ran-booster&tab=troubleshooting' ),
			array_column( $GLOBALS['ran_booster_extensions_page_submenus'], 'menu_slug' )
		);
		self::assertSame( array_fill( 0, 9, 'manage_options' ), array_column( $GLOBALS['ran_booster_extensions_page_submenus'], 'capability' ) );

		$select = $GLOBALS['ran_booster_extensions_page_filters']['submenu_file'];
		$_GET   = array(
			'page'  => 'ran-booster',
			'tab'   => '  TROUBLESHOOTING  ',
			'panel' => 'diagnostics',
		);
		self::assertSame( 'admin.php?page=ran-booster&tab=troubleshooting', $select( 'ran-booster' ) );

		foreach ( array(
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
		) as $label => $non_matching ) {
			$_GET = $non_matching;
			self::assertSame( 'existing-menu', $select( 'existing-menu' ), $label );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_install_and_activate_forms_require_capabilities_and_target_bound_nonces(): void {
		$this->define_apis( 17, 18, 6, 3 );

		$output = $this->render();
		self::assert_contains_all(
			$output,
			array(
				'name="action" value="ran_booster_extension_install"',
				'name="_wpnonce" value="ran_booster_extension_install_ran-booster-bitbucket"',
				'name="_wpnonce" value="ran_booster_extension_install_ran-booster-wp-pusher-migrator"',
			)
		);

		$GLOBALS['ran_booster_test_capabilities']['install_plugins'] = false;
		$no_install = $this->render();
		self::assertStringNotContainsString( 'name="action" value="ran_booster_extension_install"', $no_install );
		self::assertStringContainsString( 'You do not have permission to install plugins.', $no_install );

		$GLOBALS['ran_booster_test_capabilities']['install_plugins']                                  = true;
		$GLOBALS['ran_booster_extensions_plugins']['ran-booster-bitbucket/ran-booster-bitbucket.php'] = array(
			'Name'    => 'RAN Booster for Bitbucket Cloud',
			'Version' => '0.1.0-beta.24',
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
		$this->define_apis( 17, 18, 6, 3 );
		$plugin = 'ran-booster-bitbucket/ran-booster-bitbucket.php';

		// Install success requires matching inactive version.
		$_GET['ran_booster_extension_id']     = 'ran-booster-bitbucket';
		$_GET['ran_booster_extension_result'] = 'installed';
		self::assertStringNotContainsString( 'Extension installed.', $this->render() );

		$GLOBALS['ran_booster_extensions_plugins'][ $plugin ] = array( 'Version' => '0.1.0-beta.23' );
		self::assertStringNotContainsString( 'Extension installed.', $this->render() );

		$GLOBALS['ran_booster_extensions_plugins'][ $plugin ] = array( 'Version' => '0.1.0-beta.24' );
		self::assertStringContainsString( 'Extension installed.', $this->render() );

		// Activation success requires active WP state.
		$_GET['ran_booster_extension_result'] = 'activated';
		self::assertStringNotContainsString( 'Extension activated.', $this->render() );
		$GLOBALS['ran_booster_extensions_active_plugins'] = array( $plugin );
		self::assertStringContainsString( 'Extension activated.', $this->render() );

		// Plugins link is gated on activate_plugins.
		$GLOBALS['ran_booster_extensions_active_plugins'] = array();
		$_GET['ran_booster_extension_result']             = 'activation_failed';
		self::assertStringContainsString( 'href="https://example.test/wp-admin/plugins.php"', $this->render() );
		$GLOBALS['ran_booster_test_capabilities']['activate_plugins'] = false;
		self::assertStringNotContainsString( 'href="https://example.test/wp-admin/plugins.php"', $this->render() );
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
		self::assertStringContainsString( 'page=ran-booster&amp;tab=troubleshooting&amp;panel=installation', $this->render( $failing_container ) );

		// Untrusted XSS and non-scalar query values are rejected without reflection.
		$_GET['ran_booster_extension_id']     = '<script>alert(1)</script>';
		$_GET['ran_booster_extension_result'] = '<script>alert(1)</script>';
		self::assert_omits_all( $this->render(), array( '<script>alert(1)</script>', 'data-feedback-key="extension_result"' ) );

		$_GET['ran_booster_extension_id']     = 'ran-booster-bitbucket';
		$_GET['ran_booster_extension_result'] = 'failed';
		$failed_html                          = $this->render();
		$failed_xpath                         = $this->parse_html( $failed_html );
		self::assertSame( 1, $this->node_count( $failed_xpath, '//*[@data-feedback-key="extension_result"]//a[@href="https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/releases/tag/v0.1.0-beta.24" and @target="_blank" and @rel="noopener noreferrer"]' ) );
		self::assertStringContainsString( '<span aria-hidden="true">↗</span><span class="screen-reader-text"> (opens in a new tab)</span></a>', $failed_html );

		foreach ( array( '', 'http://example.test/release', 'javascript:alert(1)' ) as $invalid_release_url ) {
			$plain_failed = $this->render_extensions_view(
				array(
					array_fill_keys( array( 'details', 'banner_url', 'banner_2x_url' ), '' )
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
						'state'                         => 'Not installed',
						'state_kind'                    => 'neutral',
						'installed'                     => false,
						'installed_name'                => 'Bitbucket Cloud',
						'active'                        => false,
						'compatible'                    => true,
						'compatibility_label'           => 'Compatible with your version of Booster',
						'selected_release_is_installed' => true,
						'manual_install_url'            => $invalid_release_url,
						'support_url'                   => 'https://example.test/issues',
						'docs_url'                      => 'https://example.test/docs',
					),
				),
				array( 'bb' => $this->extension_metadata( '#1868DB', '#10364E' ) )
			);
			$plain_xpath  = $this->parse_html( $plain_failed );
			self::assertSame( 0, $this->node_count( $plain_xpath, '//*[@data-feedback-key="extension_result"]//a' ), $invalid_release_url );
			self::assertStringContainsString( 'The extension could not be installed. Try again or use its release page.', $this->node_text( $plain_xpath, '//*[@data-feedback-key="extension_result"]' ), $invalid_release_url );
		}

		$_GET['ran_booster_extension_id']     = 'ran-booster-bitbucket';
		$_GET['ran_booster_extension_result'] = array( 'failed' );
		self::assertStringNotContainsString( 'The extension could not be installed.', $this->render() );
	}

	/** @return array<string, array{int, int, int, int, array<string, array<string, string>>, list<string>, list<string>, list<string>}> */
	public static function api_compatibility_and_version_cases(): array {
		$bitbucket = 'ran-booster-bitbucket/ran-booster-bitbucket.php';
		$migrator  = 'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php';

		return array(
			'provider api 12 rejects api 17 bitbucket' => array( 12, 18, 6, 3, array( $bitbucket => array( 'Name' => 'Bitbucket' ) ), array( $bitbucket ), array( 'disabled aria-disabled="true">Incompatible</button>' ), array( 'ran-booster-extension-compatibility-', '>Active<', 'name="action" value="ran_booster_extension_activate"' ) ),
			'portability api 3 rejects api 6 migrator' => array( 17, 18, 3, 3, array( $migrator => array( 'Name' => 'Migrator' ) ), array( $migrator ), array( 'disabled aria-disabled="true">Incompatible</button>' ), array( 'ran-booster-extension-compatibility-', '>Active<' ) ),
			'portability api 5 hides install for api 6 migrator' => array( 17, 18, 5, 3, array(), array(), array( 'name="extension_id" value="ran-booster-bitbucket"' ), array( 'name="extension_id" value="ran-booster-wp-pusher-migrator"' ) ),
			'older installed migrator directs update in Plugins' => array(
				17,
				18,
				6,
				3,
				array(
					$migrator => array(
						'Name'    => 'WP Pusher Migrator',
						'Version' => '0.1.0-beta.10',
					),
				),
				array( $migrator ),
				array( 'Your installed version 0.1.0-beta.10 is older; update it in <a href="https://example.test/wp-admin/plugins.php?s=WP%20Pusher%20Migrator">' ),
				array( 'Manage plugin' ),
			),
			'newer or unverified versions never offer downgrade' => array(
				17,
				18,
				6,
				3,
				array(
					$migrator  => array(
						'Name'    => 'WP Pusher Migrator',
						'Version' => '0.1.0-beta.15-dev',
					),
					$bitbucket => array(
						'Name'    => 'Bitbucket',
						'Version' => '0.1.0-beta.24+local',
					),
				),
				array(),
				array( 'Your installed version 0.1.0-beta.15-dev is newer', 'The installed extension version could not be verified' ),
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

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_incompatible_cards_show_high_intent_badge_and_keep_full_warning_in_details_dialog(): void {
		$this->define_apis( 12, 18, 6, 3 );
		$bitbucket = 'ran-booster-bitbucket/ran-booster-bitbucket.php';
		$warning   = 'requires a different version of Booster. Review its documentation before installing or updating.';

		// Uninstalled incompatible card shows [Free] [Beta] [Not installed] [Incompatible] without footer sentence.
		$uninstalled = $this->parse_html( $this->render() );
		self::assertSame(
			array(
				array( 'Free', 'none' ),
				array( 'Beta', 'none' ),
				array( 'Not installed', 'none' ),
				array( 'Incompatible', 'high' ),
			),
			$this->card_badges( $uninstalled, 'ran-booster-bitbucket' )
		);
		self::assertSame( 0, $this->node_count( $uninstalled, '//*[@data-extension="ran-booster-bitbucket"]//*[contains(concat(" ", normalize-space(@class), " "), " column-compatibility ")]' ) );
		self::assertStringNotContainsString( $warning, $this->node_text( $uninstalled, '//*[@data-extension="ran-booster-bitbucket"]' ) );
		self::assertStringContainsString( $warning, $this->node_text( $uninstalled, '//*[@id="ran-booster-extension-details-ran-booster-bitbucket"]//*[contains(@class, "ran-booster-extension-details__compatibility--incompatible")]' ) );

		// Compatible card retains its footer compatibility presentation and never renders an Incompatible badge.
		self::assertSame(
			array(
				array( 'Free', 'none' ),
				array( 'Beta', 'none' ),
				array( 'Not installed', 'none' ),
			),
			$this->card_badges( $uninstalled, 'ran-booster-wp-pusher-migrator' )
		);
		self::assertStringContainsString( 'Compatible with your version of Booster', $this->node_text( $uninstalled, '//*[@data-extension="ran-booster-wp-pusher-migrator"]//*[contains(concat(" ", normalize-space(@class), " "), " column-compatibility ")]' ) );

		// Installed incompatible cards (inactive and active) show a single red Incompatible badge, omit the footer sentence, and keep valid button ARIA.
		$GLOBALS['ran_booster_extensions_plugins'][ $bitbucket ] = array( 'Name' => 'Bitbucket' );
		foreach ( array( array(), array( $bitbucket ) ) as $active_plugins ) {
			$GLOBALS['ran_booster_extensions_active_plugins'] = $active_plugins;
			$installed                                        = $this->parse_html( $this->render() );
			self::assertSame(
				array(
					array( 'Free', 'none' ),
					array( 'Beta', 'none' ),
					array( 'Incompatible', 'high' ),
				),
				$this->card_badges( $installed, 'ran-booster-bitbucket' )
			);
			self::assertSame( 0, $this->node_count( $installed, '//*[@data-extension="ran-booster-bitbucket"]//*[contains(concat(" ", normalize-space(@class), " "), " column-compatibility ")]' ) );
			self::assertStringNotContainsString( $warning, $this->node_text( $installed, '//*[@data-extension="ran-booster-bitbucket"]' ) );
			self::assertSame( 1, $this->node_count( $installed, '//*[@data-extension="ran-booster-bitbucket"]//button[@disabled and @aria-disabled="true" and not(@aria-describedby) and normalize-space(.)="Incompatible"]' ) );
			self::assertSame( 0, $this->node_count( $installed, '//*[@aria-describedby]' ) );
			self::assertStringContainsString( $warning, $this->node_text( $installed, '//*[@id="ran-booster-extension-details-ran-booster-bitbucket"]//*[contains(@class, "ran-booster-extension-details__compatibility--incompatible")]' ) );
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
		self::assert_omits_all( $output, array( 'private path', 'plugin-card' ) );
	}

	public function test_fallback_tile_ignores_untrusted_custom_icon_paths_and_low_contrast_colors(): void {
		$base = array_fill_keys( array( 'details', 'banner_url', 'banner_2x_url', 'manual_install_url' ), '' )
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

		$curated_html = $this->render_extensions_view( array( $base ), array( 'bb' => $this->extension_metadata( '#1868DB', '#10364E' ) ) );
		self::assertStringContainsString( 'https://example.test/assets/extensions/bitbucket-cloud.svg', $curated_html );
		self::assertStringNotContainsString( 'ran-booster-extension-tile', $curated_html );

		// Without curated image_url, custom icon_paths are never injected and low-contrast primary_color falls back to Booster Navy.
		$no_artwork = array_merge( $base, array( 'image_url' => '' ) );
		$low_html   = $this->render_extensions_view( array( $no_artwork ), array( 'bb' => $this->extension_metadata( '#facc15' ) ) );
		self::assert_contains_all( $low_html, array( 'ran-booster-extension-tile', 'fill="#10364e"' ) );
		self::assert_omits_all( $low_html, array( '#facc15', 'd="M1 2h14v12H1z"' ) );

		$addon_html = $this->render_extensions_view(
			array(
				array_merge(
					$no_artwork,
					array(
						'id'            => 'ran-booster-custom-addon',
						'provider_code' => '',
					)
				),
			),
			array(),
			array( 'ran-booster-custom-addon' => $this->extension_metadata( '#428bca' ) )
		);
		self::assertStringContainsString( 'fill="#428bca"', $addon_html );
		self::assertStringNotContainsString( 'd="M1 2h14v12H1z"', $addon_html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_extension_details_dialog_renders_changelog_tab_for_pinned_catalogue_releases(): void {
		$this->define_apis( 17, 18, 6, 3 );
		$output = $this->render();

		self::assert_contains_all(
			$output,
			array(
				'id="ran-booster-extension-details-ran-booster-bitbucket" class="ran-booster-extension-details-host" aria-labelledby="ran-booster-extension-details-ran-booster-bitbucket-title" data-ran-booster-dialog-sections="details changelog" hidden',
				'id="ran-booster-extension-details-ran-booster-bitbucket-section-details" class="ran-booster-extension-details__section" data-ran-booster-dialog-section-label="Details"',
				'id="ran-booster-extension-details-ran-booster-bitbucket-section-changelog" class="ran-booster-extension-details__section" data-ran-booster-dialog-section-label="Changelog"',
				'<h3>Changelog — 0.1.0-beta.24 (2026-12-30)</h3>',
				'<li>Adopt Provider API 17, the Bitbucket SDK, token authentication, and Bitbucket Cloud releases.</li>',
				'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/releases/tag/v0.1.0-beta.24',
				'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/blob/main/CHANGELOG.md',
				'id="ran-booster-extension-details-ran-booster-wp-pusher-migrator" class="ran-booster-extension-details-host" aria-labelledby="ran-booster-extension-details-ran-booster-wp-pusher-migrator-title" data-ran-booster-dialog-sections="details changelog" hidden',
				'id="ran-booster-extension-details-ran-booster-wp-pusher-migrator-section-changelog" class="ran-booster-extension-details__section" data-ran-booster-dialog-section-label="Changelog"',
				'<h3>Changelog — 0.1.0-beta.15 (2026-12-28)</h3>',
				'<li>Breaking: adopt Portability API 6 with the read-only migration flow and compatibility guards.</li>',
				'https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator/releases/tag/v0.1.0-beta.15',
				'https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator/blob/main/CHANGELOG.md',
				'<span class="screen-reader-text">: RAN Booster for Bitbucket Cloud</span></a>',
				'<span class="screen-reader-text">: RAN Booster Migrator for WP Pusher</span></a>',
			)
		);
	}

	public function test_extension_details_changelog_omits_empty_tab_and_escapes_untrusted_markup(): void {
		$base = array_fill_keys( array( 'details', 'banner_url', 'banner_2x_url', 'manual_install_url' ), '' )
			+ array_fill_keys( array( 'features', 'requirements' ), array() )
			+ array(
				'id'                            => 'ran-booster-sample',
				'provider_code'                 => '',
				'name'                          => 'Sample Extension',
				'title'                         => 'RAN Booster Sample',
				'description'                   => 'Sample description.',
				'plugin'                        => 'ran-booster-sample/ran-booster-sample.php',
				'image_url'                     => 'https://example.test/assets/extensions/sample.svg',
				'availability'                  => 'Free',
				'state'                         => 'Not installed',
				'state_kind'                    => 'neutral',
				'installed'                     => false,
				'installed_name'                => 'Sample Extension',
				'active'                        => false,
				'compatible'                    => true,
				'compatibility_label'           => 'Compatible with your version of Booster',
				'selected_release_is_installed' => true,
				'support_url'                   => 'https://example.test/issues',
				'docs_url'                      => 'https://example.test/docs',
			);

		$no_changelog = $this->render_extensions_view( array( $base ), array(), array( 'ran-booster-sample' => $this->extension_metadata( '#10364E' ) ) );
		self::assertStringContainsString( 'data-ran-booster-dialog-sections="details"', $no_changelog );
		self::assert_omits_all( $no_changelog, array( 'data-ran-booster-dialog-sections="details changelog"', '-section-changelog', 'data-ran-booster-dialog-section-label="Changelog"' ) );

		$untrusted = array_merge(
			$base,
			array(
				'manual_install_url' => 'javascript:alert(1)',
				'changelog_url'      => 'data:text/html,<script>alert(2)</script>',
				'changelog'          => array(
					array(
						'version' => '1.0.0<script>alert(3)</script>',
						'date'    => '2026-12-30<b>x</b>',
						'changes' => array( 'Added <img src=x onerror=alert(4)> support.' ),
					),
				),
			)
		);
		$escaped   = $this->render_extensions_view( array( $untrusted ), array(), array( 'ran-booster-sample' => $this->extension_metadata( '#10364E' ) ) );
		self::assert_contains_all(
			$escaped,
			array(
				'data-ran-booster-dialog-sections="details changelog"',
				'&lt;script&gt;alert(3)&lt;/script&gt;',
				'&lt;img src=x onerror=alert(4)&gt;',
			)
		);
		self::assert_omits_all( $escaped, array( '<script>alert(', '<img src=x', 'javascript:alert(1)', 'data:text/html', 'full release notes', 'CHANGELOG.md' ) );
	}

	public function test_extension_details_sidebar_links_render_decorative_admin_icons_and_omit_empty_or_unsafe_urls(): void {
		$base = array_fill_keys( array( 'details', 'banner_url', 'banner_2x_url' ), '' )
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
				'state'                         => 'Not installed',
				'state_kind'                    => 'neutral',
				'installed'                     => false,
				'installed_name'                => 'Bitbucket Cloud',
				'active'                        => false,
				'compatible'                    => true,
				'compatibility_label'           => 'Compatible with your version of Booster',
				'selected_release_is_installed' => true,
				'repository'                    => 'RocketsAreNostalgic/ran-booster-bitbucket',
				'canonical_update_uri'          => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket',
				'docs_url'                      => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket#readme',
				'manual_install_url'            => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/releases/tag/v0.1.0-beta.24',
				'support_url'                   => 'https://github.com/RocketsAreNostalgic/ran-booster-bitbucket/issues',
			);

		$html     = $this->render_extensions_view( array( $base ), array( 'bb' => $this->extension_metadata( '#1868DB', '#10364E' ) ) );
		$xpath    = $this->parse_html( $html );
		$aside_id = 'ran-booster-extension-details-ran-booster-bitbucket-aside';
		$expected = array(
			array( $base['canonical_update_uri'], 'RocketsAreNostalgic/ran-booster-bitbucket', 'repo' ),
			array( $base['docs_url'], 'Documentation', 'book' ),
			array( $base['manual_install_url'], 'Release page', 'tag' ),
			array( $base['support_url'], 'Issues', 'issue-opened' ),
		);

		self::assertSame( 4, $this->node_count( $xpath, '//*[@id="' . $aside_id . '"]//a[contains(concat(" ", normalize-space(@class), " "), " ran-booster-extension-details__link ")]' ) );

		foreach ( $expected as list( $href, $label, $icon ) ) {
			$icon_svg = AdminIcon::markup( $icon, 'ran-booster-extension-details__link-icon', 14 );
			self::assertStringContainsString( '<a class="ran-booster-extension-details__link" href="' . $href . '">' . $icon_svg . '<span>' . $label . '</span></a>', $html );

			$link_xpath = '//*[@id="' . $aside_id . '"]//a[@href="' . $href . '"]';
			self::assertSame( $label, $this->node_text( $xpath, $link_xpath ) );
			self::assertSame( 1, $this->node_count( $xpath, $link_xpath . '/*[local-name()="svg" and @aria-hidden="true" and @focusable="false" and @viewbox="0 0 16 16" and @width="14" and @height="14" and @fill="currentColor" and not(@role) and not(.//*[local-name()="title"])]' ) );
		}

		$unsafe_html = $this->render_extensions_view(
			array(
				array_merge(
					$base,
					array(
						'canonical_update_uri' => 'javascript:alert(1)',
						'docs_url'             => '',
						'manual_install_url'   => 'data:text/html,unsafe',
						'support_url'          => 'javascript:alert(2)',
					)
				),
			),
			array( 'bb' => $this->extension_metadata( '#1868DB', '#10364E' ) )
		);
		$unsafe_dom  = $this->parse_html( $unsafe_html );
		self::assertSame( 0, $this->node_count( $unsafe_dom, '//*[@id="' . $aside_id . '"]//a[contains(concat(" ", normalize-space(@class), " "), " ran-booster-extension-details__link ")]' ) );
		self::assertSame( 0, $this->node_count( $unsafe_dom, '//*[@id="' . $aside_id . '"]//dt[normalize-space(.)="Source"]' ) );
		self::assert_omits_all( $this->node_text( $unsafe_dom, '//*[@id="' . $aside_id . '"]' ), array( 'RocketsAreNostalgic/ran-booster-bitbucket', 'Documentation', 'Release page', 'Issues' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_shipped_extension_banners_resolve_1x_2x_assets_and_toggle_two_mode_headings(): void {
		$this->define_apis( 17, 18, 6, 3 );
		$expected = array(
			'ran-booster-bitbucket',
			'ran-booster-wp-pusher-migrator',
		);

		$html  = $this->render();
		$xpath = $this->parse_html( $html );
		foreach ( $expected as $extension_id ) {
			$details_id = 'ran-booster-extension-details-' . $extension_id;
			$banner_1x  = 'https://example.test/wp-content/plugins/ran-booster/assets/extensions/' . $extension_id . '/banner-772x250.png';
			$banner_2x  = 'https://example.test/wp-content/plugins/ran-booster/assets/extensions/' . $extension_id . '/banner-1544x500.png';

			self::assertSame( 1, $this->node_count( $xpath, '//*[@id="' . $details_id . '-banner" and @class="ran-booster-extension-banner"]' ), $extension_id );
			self::assertSame( 1, $this->node_count( $xpath, '//*[@id="' . $details_id . '-banner"]/img[@class="ran-booster-extension-banner__image" and @src="' . $banner_1x . '" and @srcset="' . $banner_1x . ' 1x, ' . $banner_2x . ' 2x" and @width="772" and @height="250" and @alt=""]' ), $extension_id );
			self::assertSame( 1, $this->node_count( $xpath, '//h2[@id="' . $details_id . '-title" and @class="ran-booster-extension-details-host__title screen-reader-text"]' ), $extension_id );
		}

		// Mode 1 fallback (Core-catalogued extension without bundled banner artwork) omits screen-reader-text and retains --fallback.
		$fallback_html  = $this->render_extensions_view(
			array(
				array_fill_keys( array( 'details', 'banner_url', 'banner_2x_url', 'manual_install_url' ), '' )
				+ array_fill_keys( array( 'features', 'requirements' ), array() )
				+ array(
					'id'                            => 'ran-booster-sample',
					'provider_code'                 => '',
					'name'                          => 'Sample Extension',
					'title'                         => 'RAN Booster Sample',
					'description'                   => 'Sample description.',
					'plugin'                        => 'ran-booster-sample/ran-booster-sample.php',
					'image_url'                     => '',
					'availability'                  => 'Free',
					'state'                         => 'Not installed',
					'state_kind'                    => 'neutral',
					'installed'                     => false,
					'installed_name'                => 'Sample Extension',
					'active'                        => false,
					'compatible'                    => true,
					'compatibility_label'           => 'Compatible with your version of Booster',
					'selected_release_is_installed' => true,
					'support_url'                   => 'https://example.test/issues',
					'docs_url'                      => 'https://example.test/docs',
				),
			),
			array(),
			array( 'ran-booster-sample' => $this->extension_metadata( '#10364E' ) )
		);
		$fallback_xpath = $this->parse_html( $fallback_html );
		self::assertSame( 1, $this->node_count( $fallback_xpath, '//*[@id="ran-booster-extension-details-ran-booster-sample-banner" and @class="ran-booster-extension-banner ran-booster-extension-banner--fallback"]' ) );
		self::assertSame( 1, $this->node_count( $fallback_xpath, '//h2[@id="ran-booster-extension-details-ran-booster-sample-title" and @class="ran-booster-extension-details-host__title"]' ) );
	}

	private function define_apis( int $provider, int $addon, int $portability, int $interaction ): void {
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', $provider );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', $addon );
		define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', $portability );
		define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', $interaction );
	}

	private function parse_html( string $html ): \DOMXPath {
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return new \DOMXPath( $document );
	}

	/** @return list<array{string, string}> */
	private function card_badges( \DOMXPath $xpath, string $extension_id ): array {
		$nodes  = $xpath->query( '//*[@data-extension="' . $extension_id . '"]//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-extension-card__metadata ")]//*[@data-ran-booster-badge]' );
		$badges = array();
		if ( false !== $nodes ) {
			foreach ( $nodes as $node ) {
				if ( $node instanceof \DOMElement ) {
					$badges[] = array( $this->xpath_text( $xpath, 'normalize-space(.)', $node ), $node->getAttribute( 'data-ran-booster-badge-intent' ) );
				}
			}
		}
		return $badges;
	}

	private function node_count( \DOMXPath $xpath, string $expression ): int {
		$nodes = $xpath->query( $expression );
		return false === $nodes ? 0 : $nodes->length;
	}

	private function node_text( \DOMXPath $xpath, string $expression ): string {
		return $this->xpath_text( $xpath, 'normalize-space(' . $expression . ')' );
	}

	private function xpath_text( \DOMXPath $xpath, string $expression, ?\DOMNode $context = null ): string {
		$value = $xpath->evaluate( $expression, $context );
		return is_string( $value ) ? $value : '';
	}

	private function render( ?CoreContainer $container = null ): string {
		$resolved   = $container ?? $this->container();
		$controller = new ExtensionsController( $resolved, dirname( __DIR__, 2 ), 'https://example.test/wp-content/plugins/ran-booster' );
		ob_start();
		$controller->render_page();
		return (string) ob_get_clean();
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
				/** @param list<mixed> $arguments */
				public function __call( string $name, array $arguments ): string {
					unset( $arguments );
					return $name;
				}
				/** @param list<array<string, mixed>> $extensions */
				public function get_extensions( array $extensions, string $plugins_url ): void {
					TestCase::assertNotEmpty( $extensions );
					TestCase::assertNotSame( '', $plugins_url );
					require dirname( __DIR__, 2 ) . '/views/extensions.php';
				}
			}
		);
		return $container;
	}
}
