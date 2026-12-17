<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Booster;
use RAN\Deployment\DeploymentPolicy;
use RAN\Internal\CoreContainer;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\Database;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Theme;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class WordPressAutoUpdateColumnTest extends TestCase {

	private const NATIVE_PLUGIN_TOGGLE = '<a href="plugins.php?action=enable-auto-update" class="toggle-auto-update aria-button-if-js" data-wp-action="enable"><span class="label">Enable auto-updates</span></a>';
	private const NATIVE_THEME_TOGGLE  = '<a href="themes.php?action=enable-auto-update" class="toggle-auto-update aria-button-if-js" data-wp-action="enable"><span class="label">Enable auto-updates</span></a>';
	private const NATIVE_THEME_TMPL    = '<div class="theme-autoupdate"><# if ( data.autoupdate.supported ) { #><button type="button" class="toggle-auto-update button-link">Enable auto-updates</button><# } #></div>';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/Support/WpThemeStub.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once __DIR__ . '/BoosterPluginRowWordPressFunctions.php';
		require_once __DIR__ . '/BoosterPluginRowRuntimeFunctions.php';
		require_once __DIR__ . '/ThemeScreensParityWordPressFunctions.php';

		$GLOBALS['ran_booster_plugin_row_hooks']             = array();
		$GLOBALS['ran_booster_plugin_row_capability_checks'] = array();
		$GLOBALS['ran_booster_plugin_row_capabilities']      = array(
			'manage_options'  => true,
			'install_plugins' => true,
			'install_themes'  => true,
			'update_plugins'  => true,
			'update_themes'   => true,
		);
		$GLOBALS['ran_booster_plugin_row_multisite']         = false;
		$GLOBALS['ran_booster_plugin_row_basename']          = 'ran-booster/ran-booster.php';
		$GLOBALS['ran_booster_plugin_row_basename_inputs']   = array();
		$GLOBALS['ran_booster_plugin_row_admin_url_inputs']  = array();
		$GLOBALS['ran_booster_plugin_row_transient_reads']   = array();
		$GLOBALS['ran_booster_plugin_row_transients']        = array();
		$GLOBALS['ran_booster_plugin_row_reads']             = array();
		$GLOBALS['ran_booster_wp_theme_stub_data']           = array();
		$GLOBALS['ran_booster_theme_parity_installed']       = array();
	}

	public function test_hook_registration_and_manage_options_capability_gate(): void {
		$booster = $this->booster( 'ready' );

		$booster->register_plugin_action_links();
		$booster->register_theme_action_links();

		self::assertSame(
			array( 'load-plugins.php', 'wp_ajax_search-plugins', 'load-themes.php' ),
			array_column( $GLOBALS['ran_booster_plugin_row_hooks'], 'hook' )
		);
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'] );

		// Without manage_options, neither Plugins nor Themes registers auto-update filters.
		$GLOBALS['ran_booster_plugin_row_hooks']                          = array();
		$GLOBALS['ran_booster_plugin_row_capabilities']['manage_options'] = false;

		$booster->prepare_plugin_action_links();
		$booster->prepare_theme_action_links();

		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_hooks'] );
		self::assertSame( array( 'manage_options', 'manage_options' ), $GLOBALS['ran_booster_plugin_row_capability_checks'] );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'] );

		// Single-site with manage_options registers plugin HTML + single-site theme template filters.
		$GLOBALS['ran_booster_plugin_row_capabilities']['manage_options'] = true;
		$booster->prepare_plugin_action_links();
		$booster->prepare_theme_action_links();

		$plugin_filter = $this->hook( 'plugin_auto_update_setting_html' );
		self::assertSame( 2, $plugin_filter['accepted_args'] );
		self::assertNotNull( $this->hook_or_null( 'theme_auto_update_setting_template' ) );
		self::assertNull( $this->hook_or_null( 'theme_auto_update_setting_html' ) );
		self::assertSame( array(), $GLOBALS['ran_booster_plugin_row_reads'], 'Preparing reads no inventory until a row renders.' );

		// Multisite with manage_options registers network themes HTML filter instead of single-site template.
		$GLOBALS['ran_booster_plugin_row_hooks']     = array();
		$GLOBALS['ran_booster_plugin_row_multisite'] = true;
		$booster->prepare_plugin_action_links();
		$booster->prepare_theme_action_links();

		self::assertSame( 2, $this->hook( 'plugin_auto_update_setting_html' )['accepted_args'] );
		self::assertSame( 2, $this->hook( 'theme_auto_update_setting_html' )['accepted_args'] );
		self::assertNull( $this->hook_or_null( 'theme_auto_update_setting_template' ) );
	}

	public function test_plugins_screen_replaces_auto_update_column_for_managed_branch_and_release_plugins(): void {
		$booster = $this->booster( 'ready' );
		$booster->prepare_plugin_action_links();

		$auto_update_filter = $this->hook( 'plugin_auto_update_setting_html' )['callback'];
		$action_links       = $this->hook( 'plugin_action_links' )['callback'];

		// Render action links first, then auto-update cells: inventory is read only once.
		$action_links( array(), 'branch-auto/branch-auto.php', array(), 'all' );

		self::assertSame(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=branch-auto%2Fbranch-auto.php">Automatic in Booster</a>',
			$auto_update_filter( self::NATIVE_PLUGIN_TOGGLE, 'branch-auto/branch-auto.php' )
		);
		self::assertSame(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=branch-manual%2Fbranch-manual.php">Manual in Booster</a>',
			$auto_update_filter( self::NATIVE_PLUGIN_TOGGLE, 'branch-manual/branch-manual.php' )
		);
		self::assertSame(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=branch-disabled%2Fbranch-disabled.php">Disabled in Booster</a>',
			$auto_update_filter( self::NATIVE_PLUGIN_TOGGLE, 'branch-disabled/branch-disabled.php' )
		);
		self::assertSame(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=release-auto%2Frelease-auto.php">Automatic in Booster</a>',
			$auto_update_filter( self::NATIVE_PLUGIN_TOGGLE, 'release-auto/release-auto.php' )
		);
		self::assertSame(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=release-manual%2Frelease-manual.php">Manual in Booster</a>',
			$auto_update_filter( self::NATIVE_PLUGIN_TOGGLE, 'release-manual/release-manual.php' )
		);
		self::assertSame(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=release-disabled%2Frelease-disabled.php">Disabled in Booster</a>',
			$auto_update_filter( self::NATIVE_PLUGIN_TOGGLE, 'release-disabled/release-disabled.php' )
		);
		self::assertSame(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins">Manual in Booster</a>',
			$auto_update_filter( self::NATIVE_PLUGIN_TOGGLE, 'Unresolved/unresolved.php' ),
			'Mismatched managed identity falls back to Managed Plugins list.'
		);

		// No WordPress toggle markup leaks into managed rows.
		$rendered = (string) $auto_update_filter( self::NATIVE_PLUGIN_TOGGLE, 'branch-auto/branch-auto.php' );
		self::assertStringNotContainsString( 'toggle-auto-update', $rendered );
		self::assertStringNotContainsString( 'data-wp-action', $rendered );

		// Unmanaged plugins, Booster itself, and invalid inputs return original HTML unchanged.
		self::assertSame( self::NATIVE_PLUGIN_TOGGLE, $auto_update_filter( self::NATIVE_PLUGIN_TOGGLE, 'akismet/akismet.php' ) );
		self::assertSame( self::NATIVE_PLUGIN_TOGGLE, $auto_update_filter( self::NATIVE_PLUGIN_TOGGLE, 'ran-booster/ran-booster.php' ) );
		self::assertSame( self::NATIVE_PLUGIN_TOGGLE, $auto_update_filter( self::NATIVE_PLUGIN_TOGGLE, '' ) );
		self::assertSame( self::NATIVE_PLUGIN_TOGGLE, $auto_update_filter( self::NATIVE_PLUGIN_TOGGLE, null ) );
		self::assertSame( self::NATIVE_PLUGIN_TOGGLE, $auto_update_filter( self::NATIVE_PLUGIN_TOGGLE, 42 ) );
		self::assertSame( self::NATIVE_PLUGIN_TOGGLE, $auto_update_filter( self::NATIVE_PLUGIN_TOGGLE, array( 'branch-auto/branch-auto.php' ) ) );

		self::assertSame(
			array( 'database', 'plugin_inventory', 'providers' ),
			$GLOBALS['ran_booster_plugin_row_reads'],
			'Action links and auto-update column share one per-request inventory read.'
		);
	}

	public function test_multisite_plugins_auto_update_column_uses_network_admin_url(): void {
		$GLOBALS['ran_booster_plugin_row_multisite'] = true;
		$booster                                     = $this->booster( 'ready' );
		$booster->prepare_plugin_action_links();

		$filter = $this->hook( 'plugin_auto_update_setting_html' )['callback'];

		self::assertSame(
			'<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins&amp;package=release-auto%2Frelease-auto.php">Automatic in Booster</a>',
			$filter( self::NATIVE_PLUGIN_TOGGLE, 'release-auto/release-auto.php' )
		);
		self::assertSame(
			self::NATIVE_PLUGIN_TOGGLE,
			$filter( self::NATIVE_PLUGIN_TOGGLE, 'akismet/akismet.php' )
		);
	}

	public function test_single_site_themes_screen_supplies_auto_update_data_and_escaped_template(): void {
		$booster = $this->booster( 'ready' );
		$booster->prepare_theme_action_links();

		$prepare_filter  = $this->hook( 'wp_prepare_themes_for_js' )['callback'];
		$template_filter = $this->hook( 'theme_auto_update_setting_template' )['callback'];

		$prepared = $prepare_filter(
			array(
				'branch-auto-theme'      => array(
					'id'          => 'branch-auto-theme',
					'description' => 'Branch auto.',
				),
				'branch-manual-theme'    => array(
					'id'          => 'branch-manual-theme',
					'description' => 'Branch manual.',
				),
				'branch-disabled-theme'  => array(
					'id'          => 'branch-disabled-theme',
					'description' => 'Branch disabled.',
				),
				'release-auto-theme'     => array(
					'id'          => 'release-auto-theme',
					'description' => 'Release auto.',
				),
				'release-manual-theme'   => array(
					'id'          => 'release-manual-theme',
					'description' => 'Release manual.',
				),
				'release-disabled-theme' => array(
					'id'          => 'release-disabled-theme',
					'description' => 'Release disabled.',
				),
				'UnresolvedTheme'        => array(
					'id'          => 'UnresolvedTheme',
					'description' => 'Unresolved.',
				),
				'twentytwentyfive'       => array(
					'id'          => 'twentytwentyfive',
					'description' => 'Unmanaged theme.',
				),
			)
		);

		self::assertSame(
			array(
				'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=branch-auto-theme',
				'label' => 'Automatic in Booster',
			),
			$prepared['branch-auto-theme']['ranBoosterAutoUpdate'] ?? null
		);
		self::assertSame(
			array(
				'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=branch-manual-theme',
				'label' => 'Manual in Booster',
			),
			$prepared['branch-manual-theme']['ranBoosterAutoUpdate'] ?? null
		);
		self::assertSame(
			array(
				'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=branch-disabled-theme',
				'label' => 'Disabled in Booster',
			),
			$prepared['branch-disabled-theme']['ranBoosterAutoUpdate'] ?? null
		);
		self::assertSame(
			array(
				'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=release-auto-theme',
				'label' => 'Automatic in Booster',
			),
			$prepared['release-auto-theme']['ranBoosterAutoUpdate'] ?? null
		);
		self::assertSame(
			array(
				'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=release-manual-theme',
				'label' => 'Manual in Booster',
			),
			$prepared['release-manual-theme']['ranBoosterAutoUpdate'] ?? null
		);
		self::assertSame(
			array(
				'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=release-disabled-theme',
				'label' => 'Disabled in Booster',
			),
			$prepared['release-disabled-theme']['ranBoosterAutoUpdate'] ?? null
		);
		self::assertSame(
			array(
				'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes',
				'label' => 'Manual in Booster',
			),
			$prepared['UnresolvedTheme']['ranBoosterAutoUpdate'] ?? null,
			'Mismatched managed theme identity falls back to Managed Themes list.'
		);
		self::assertArrayNotHasKey( 'ranBoosterAutoUpdate', $prepared['twentytwentyfive'], 'Unmanaged theme stays untouched.' );

		$template = $template_filter( self::NATIVE_THEME_TMPL );
		self::assertIsString( $template );
		self::assertSame(
			'<# if ( data.ranBoosterAutoUpdate ) { #>'
			. '<div class="theme-autoupdate"><a href="{{ data.ranBoosterAutoUpdate.url }}">{{ data.ranBoosterAutoUpdate.label }}</a></div>'
			. '<# } else { #>'
			. self::NATIVE_THEME_TMPL
			. '<# } #>',
			$template
		);
		self::assertStringNotContainsString( '{{{', $template, 'Template must use HTML-escaped Backbone interpolation only.' );

		// Non-string template input is returned unchanged.
		self::assertNull( $template_filter( null ) );
		self::assertSame( 123, $template_filter( 123 ) );

		// Template filter performs no extra inventory reads.
		self::assertSame(
			array( 'database', 'theme_inventory', 'providers', 'wp_get_themes' ),
			$GLOBALS['ran_booster_plugin_row_reads']
		);
	}

	public function test_multisite_network_themes_replaces_auto_update_column_for_managed_themes(): void {
		$GLOBALS['ran_booster_plugin_row_multisite'] = true;
		$booster                                     = $this->booster( 'ready' );
		$booster->prepare_theme_action_links();

		$action_filter      = $this->hook( 'theme_action_links' )['callback'];
		$auto_update_filter = $this->hook( 'theme_auto_update_setting_html' )['callback'];

		// Render theme_action_links first to verify theme_row_state reuse.
		$action_filter( array(), new \WP_Theme( 'branch-auto-theme' ), 'all' );

		self::assertSame(
			'<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster-themes&amp;package=branch-auto-theme">Automatic in Booster</a>',
			$auto_update_filter( self::NATIVE_THEME_TOGGLE, 'branch-auto-theme' )
		);
		self::assertSame(
			'<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster-themes&amp;package=branch-manual-theme">Manual in Booster</a>',
			$auto_update_filter( self::NATIVE_THEME_TOGGLE, 'branch-manual-theme' )
		);
		self::assertSame(
			'<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster-themes&amp;package=branch-disabled-theme">Disabled in Booster</a>',
			$auto_update_filter( self::NATIVE_THEME_TOGGLE, 'branch-disabled-theme' )
		);
		self::assertSame(
			'<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster-themes&amp;package=release-auto-theme">Automatic in Booster</a>',
			$auto_update_filter( self::NATIVE_THEME_TOGGLE, 'release-auto-theme' )
		);
		self::assertSame(
			'<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster-themes&amp;package=release-manual-theme">Manual in Booster</a>',
			$auto_update_filter( self::NATIVE_THEME_TOGGLE, 'release-manual-theme' )
		);
		self::assertSame(
			'<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster-themes&amp;package=release-disabled-theme">Disabled in Booster</a>',
			$auto_update_filter( self::NATIVE_THEME_TOGGLE, 'release-disabled-theme' )
		);

		// Unmanaged theme and invalid inputs return original HTML unchanged.
		self::assertSame( self::NATIVE_THEME_TOGGLE, $auto_update_filter( self::NATIVE_THEME_TOGGLE, 'twentytwentyfive' ) );
		self::assertSame( self::NATIVE_THEME_TOGGLE, $auto_update_filter( self::NATIVE_THEME_TOGGLE, '' ) );
		self::assertSame( self::NATIVE_THEME_TOGGLE, $auto_update_filter( self::NATIVE_THEME_TOGGLE, null ) );
		self::assertSame( self::NATIVE_THEME_TOGGLE, $auto_update_filter( self::NATIVE_THEME_TOGGLE, 99 ) );

		self::assertSame(
			array( 'database', 'theme_inventory' ),
			$GLOBALS['ran_booster_plugin_row_reads'],
			'Action links and auto-update column share one per-request theme inventory read.'
		);
	}

	public function test_unready_database_and_damaged_inventory_leave_auto_update_columns_unchanged(): void {
		foreach ( array( 'unready', 'damaged' ) as $storage ) {
			$GLOBALS['ran_booster_plugin_row_hooks']     = array();
			$GLOBALS['ran_booster_plugin_row_multisite'] = false;
			$booster                                     = $this->booster( $storage );
			$booster->prepare_plugin_action_links();
			$booster->prepare_theme_action_links();

			$plugin_filter = $this->hook( 'plugin_auto_update_setting_html' )['callback'];
			self::assertSame( self::NATIVE_PLUGIN_TOGGLE, $plugin_filter( self::NATIVE_PLUGIN_TOGGLE, 'branch-auto/branch-auto.php' ), $storage );

			$prepared = $this->hook( 'wp_prepare_themes_for_js' )['callback'](
				array(
					'branch-auto-theme' => array(
						'id'          => 'branch-auto-theme',
						'description' => 'Managed.',
					),
				)
			);
			self::assertArrayNotHasKey( 'ranBoosterAutoUpdate', $prepared['branch-auto-theme'], $storage );

			$GLOBALS['ran_booster_plugin_row_hooks']     = array();
			$GLOBALS['ran_booster_plugin_row_multisite'] = true;
			$booster->prepare_theme_action_links();
			$ms_theme_filter = $this->hook( 'theme_auto_update_setting_html' )['callback'];
			self::assertSame( self::NATIVE_THEME_TOGGLE, $ms_theme_filter( self::NATIVE_THEME_TOGGLE, 'branch-auto-theme' ), $storage );
		}
	}

	private function booster( string $storage ): Booster {
		$container = new CoreContainer();
		$container->bind(
			'RAN\\Storage\\Database',
			new class( $storage ) extends Database {
				public function __construct( private string $storage ) {
				}

				public function require_ready(): void {
					$GLOBALS['ran_booster_plugin_row_reads'][] = 'database';
					if ( 'unready' === $this->storage ) {
						throw new DatabaseCompatibilityFailure( 'test_failure' );
					}
				}
			}
		);
		$container->bind(
			'RAN\\Storage\\PluginRepository',
			new class( $storage ) extends PluginRepository {
				public function __construct( private string $storage ) {
				}

				/** @return array<string, Plugin> */
				public function all_booster_plugins(): array {
					$GLOBALS['ran_booster_plugin_row_reads'][] = 'plugin_inventory';
					if ( 'damaged' === $this->storage ) {
						throw new \InvalidArgumentException( 'Damaged plugin inventory.' );
					}

					return array(
						'branch-auto/branch-auto.php'     => $this->make_plugin( 'branch-auto/branch-auto.php', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC ),
						'branch-manual/branch-manual.php' => $this->make_plugin( 'branch-manual/branch-manual.php', PackageSource::BRANCH, DeploymentPolicy::MANUAL ),
						'branch-disabled/branch-disabled.php' => $this->make_plugin( 'branch-disabled/branch-disabled.php', PackageSource::BRANCH, DeploymentPolicy::DISABLED ),
						'release-auto/release-auto.php'   => $this->make_plugin( 'release-auto/release-auto.php', PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC ),
						'release-manual/release-manual.php' => $this->make_plugin( 'release-manual/release-manual.php', PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL ),
						'release-disabled/release-disabled.php' => $this->make_plugin( 'release-disabled/release-disabled.php', PackageSource::RELEASE_ASSET, DeploymentPolicy::DISABLED ),
						'Unresolved/unresolved.php'       => $this->make_plugin( 'unresolved/unresolved.php', PackageSource::BRANCH, DeploymentPolicy::MANUAL ),
					);
				}

				private function make_plugin( string $file, PackageSource $source, DeploymentPolicy $policy ): Plugin {
					$plugin = ( new class() extends Plugin {
						public function with_file( string $file ): Plugin {
							$this->file = $file;

							return $this;
						}
					} )->with_file( $file );
					$plugin->set_source( $source, 1 );
					$plugin->set_deployment_policy( $policy );

					return $plugin;
				}
			}
		);
		$container->bind(
			'RAN\\Storage\\ThemeRepository',
			new class( $storage ) extends ThemeRepository {
				public function __construct( private string $storage ) {
				}

				/** @return array<string, Theme> */
				public function all_booster_themes(): array {
					$GLOBALS['ran_booster_plugin_row_reads'][] = 'theme_inventory';
					if ( 'damaged' === $this->storage ) {
						throw new \InvalidArgumentException( 'Damaged theme inventory.' );
					}

					return array(
						'branch-auto-theme'      => $this->make_theme( 'branch-auto-theme', PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC ),
						'branch-manual-theme'    => $this->make_theme( 'branch-manual-theme', PackageSource::BRANCH, DeploymentPolicy::MANUAL ),
						'branch-disabled-theme'  => $this->make_theme( 'branch-disabled-theme', PackageSource::BRANCH, DeploymentPolicy::DISABLED ),
						'release-auto-theme'     => $this->make_theme( 'release-auto-theme', PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC ),
						'release-manual-theme'   => $this->make_theme( 'release-manual-theme', PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL ),
						'release-disabled-theme' => $this->make_theme( 'release-disabled-theme', PackageSource::RELEASE_ASSET, DeploymentPolicy::DISABLED ),
						'UnresolvedTheme'        => $this->make_theme( 'unresolved-theme', PackageSource::BRANCH, DeploymentPolicy::MANUAL ),
					);
				}

				private function make_theme( string $stylesheet, PackageSource $source, DeploymentPolicy $policy ): Theme {
					$theme = ( new class() extends Theme {
						public function with_stylesheet( string $stylesheet ): Theme {
							$this->stylesheet = $stylesheet;

							return $this;
						}
					} )->with_stylesheet( $stylesheet );
					$theme->set_source( $source, 1 );
					$theme->set_deployment_policy( $policy );

					return $theme;
				}
			}
		);
		$container->bind(
			ProviderRegistry::class,
			new class() {
				/** @return array<string, ProviderMetadata> */
				public function metadata(): array {
					$GLOBALS['ran_booster_plugin_row_reads'][] = 'providers';

					return array(
						'gh' => new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ),
					);
				}
			}
		);

		return new Booster( $container );
	}

	/** @return array{hook: string, callback: callable, priority: int, accepted_args: int} */
	private function hook( string $name ): array {
		$hook = $this->hook_or_null( $name );
		self::assertNotNull( $hook );

		return $hook;
	}

	/** @return array{hook: string, callback: callable, priority: int, accepted_args: int}|null */
	private function hook_or_null( string $name ): ?array {
		foreach ( $GLOBALS['ran_booster_plugin_row_hooks'] as $hook ) {
			if ( $name === $hook['hook'] ) {
				return $hook;
			}
		}

		return null;
	}
}
