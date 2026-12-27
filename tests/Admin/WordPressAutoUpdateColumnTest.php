<?php
/**
 * Unit tests for WordPress Plugins and Themes auto-update column replacements across single-site and multisite.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;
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
use RAN\Tests\Support\AssertsMarkupStrings;

#[RunClassInSeparateProcess]
#[PreserveGlobalState( false )]
final class WordPressAutoUpdateColumnTest extends TestCase {

	use AssertsMarkupStrings;

	private const NATIVE_PLUGIN_TOGGLE = '<a href="plugins.php?action=enable-auto-update" class="toggle-auto-update aria-button-if-js" data-wp-action="enable"><span class="label">Enable auto-updates</span></a>';
	private const NATIVE_THEME_TOGGLE  = '<a href="themes.php?action=enable-auto-update" class="toggle-auto-update aria-button-if-js" data-wp-action="enable"><span class="label">Enable auto-updates</span></a>';
	private const NATIVE_THEME_TMPL    = '<div class="theme-autoupdate"><# if ( data.autoupdate.supported ) { #><button type="button" class="toggle-auto-update button-link">Enable auto-updates</button><# } #></div>';

	/** @var array<string, array{PackageSource, DeploymentPolicy, string}> */
	private const POLICY_MATRIX = array(
		'branch-auto'      => array( PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC, 'Automatic in Booster' ),
		'branch-manual'    => array( PackageSource::BRANCH, DeploymentPolicy::MANUAL, 'Manual in Booster' ),
		'branch-disabled'  => array( PackageSource::BRANCH, DeploymentPolicy::DISABLED, 'Disabled in Booster' ),
		'release-auto'     => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC, 'Automatic in Booster' ),
		'release-manual'   => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL, 'Manual in Booster' ),
		'release-disabled' => array( PackageSource::RELEASE_ASSET, DeploymentPolicy::DISABLED, 'Disabled in Booster' ),
	);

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

		self::assertSame( 2, $this->hook( 'plugin_auto_update_setting_html' )['accepted_args'] );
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

		foreach ( self::POLICY_MATRIX as $slug => [ , , $label ] ) {
			$file = "{$slug}/{$slug}.php";
			self::assertSame(
				'<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=' . rawurlencode( $file ) . '">' . $label . '</a>',
				$auto_update_filter( self::NATIVE_PLUGIN_TOGGLE, $file ),
				$file
			);
		}
		self::assertSame(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins">Manual in Booster</a>',
			$auto_update_filter( self::NATIVE_PLUGIN_TOGGLE, 'Unresolved/unresolved.php' ),
			'Mismatched managed identity falls back to Managed Plugins list.'
		);

		// No WordPress toggle markup leaks into managed rows.
		self::assert_omits_all(
			(string) $auto_update_filter( self::NATIVE_PLUGIN_TOGGLE, 'branch-auto/branch-auto.php' ),
			array( 'toggle-auto-update', 'data-wp-action' )
		);

		// Unmanaged plugins, Booster itself, and invalid inputs return original HTML unchanged.
		foreach ( array(
			'unmanaged' => 'akismet/akismet.php',
			'booster'   => 'ran-booster/ran-booster.php',
			'empty'     => '',
			'null'      => null,
			'int'       => 42,
			'array'     => array( 'branch-auto/branch-auto.php' ),
		) as $case => $input ) {
			self::assertSame( self::NATIVE_PLUGIN_TOGGLE, $auto_update_filter( self::NATIVE_PLUGIN_TOGGLE, $input ), $case );
		}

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
		self::assertSame( self::NATIVE_PLUGIN_TOGGLE, $filter( self::NATIVE_PLUGIN_TOGGLE, 'akismet/akismet.php' ) );
	}

	public function test_single_site_themes_screen_supplies_auto_update_data_and_escaped_template(): void {
		$booster = $this->booster( 'ready' );
		$booster->prepare_theme_action_links();

		$prepare_filter  = $this->hook( 'wp_prepare_themes_for_js' )['callback'];
		$template_filter = $this->hook( 'theme_auto_update_setting_template' )['callback'];

		$slugs  = array_map( static fn ( string $slug ): string => "{$slug}-theme", array_keys( self::POLICY_MATRIX ) );
		$slugs  = array_merge( $slugs, array( 'UnresolvedTheme', 'twentytwentyfive' ) );
		$themes = array();
		foreach ( $slugs as $slug ) {
			$themes[ $slug ] = array(
				'id'          => $slug,
				'description' => "Theme {$slug}.",
			);
		}
		$prepared = $prepare_filter( $themes );

		foreach ( self::POLICY_MATRIX as $slug => [ , , $label ] ) {
			$theme = "{$slug}-theme";
			self::assertSame(
				array(
					'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=' . $theme,
					'label' => $label,
				),
				$prepared[ $theme ]['ranBoosterAutoUpdate'] ?? null,
				$theme
			);
		}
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

		foreach ( self::POLICY_MATRIX as $slug => [ , , $label ] ) {
			$theme = "{$slug}-theme";
			self::assertSame(
				'<a href="https://example.test/wp-admin/network/admin.php?page=ran-booster-themes&amp;package=' . $theme . '">' . $label . '</a>',
				$auto_update_filter( self::NATIVE_THEME_TOGGLE, $theme ),
				$theme
			);
		}

		// Unmanaged theme and invalid inputs return original HTML unchanged.
		foreach ( array(
			'unmanaged' => 'twentytwentyfive',
			'empty'     => '',
			'null'      => null,
			'int'       => 99,
		) as $case => $input ) {
			self::assertSame( self::NATIVE_THEME_TOGGLE, $auto_update_filter( self::NATIVE_THEME_TOGGLE, $input ), $case );
		}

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
		$matrix    = self::POLICY_MATRIX;
		$container = new CoreContainer();
		$container->bind(
			'RAN\\Storage\\Database',
			new class( $storage ) extends Database {
				public function __construct( private string $storage ) {}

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
			new class( $storage, $matrix ) extends PluginRepository {
				/** @param array<string, array{PackageSource, DeploymentPolicy, string}> $matrix */
				public function __construct( private string $storage, private array $matrix ) {}

				/** @return array<string, Plugin> */
				public function all_booster_plugins(): array {
					$GLOBALS['ran_booster_plugin_row_reads'][] = 'plugin_inventory';
					if ( 'damaged' === $this->storage ) {
						throw new \InvalidArgumentException( 'Damaged plugin inventory.' );
					}

					$plugins = array();
					foreach ( $this->matrix as $slug => [ $source, $policy ] ) {
						$file             = "{$slug}/{$slug}.php";
						$plugins[ $file ] = $this->make_plugin( $file, $source, $policy );
					}
					$plugins['Unresolved/unresolved.php'] = $this->make_plugin( 'unresolved/unresolved.php', PackageSource::BRANCH, DeploymentPolicy::MANUAL );

					return $plugins;
				}

				private function make_plugin( string $file, PackageSource $source, DeploymentPolicy $policy ): Plugin {
					$plugin = new class( $file ) extends Plugin {
						public function __construct( string $file = '' ) {
							$this->file = $file;
						}
					};
					$plugin->set_source( $source, 1 );
					$plugin->set_deployment_policy( $policy );

					return $plugin;
				}
			}
		);
		$container->bind(
			'RAN\\Storage\\ThemeRepository',
			new class( $storage, $matrix ) extends ThemeRepository {
				/** @param array<string, array{PackageSource, DeploymentPolicy, string}> $matrix */
				public function __construct( private string $storage, private array $matrix ) {}

				/** @return array<string, Theme> */
				public function all_booster_themes(): array {
					$GLOBALS['ran_booster_plugin_row_reads'][] = 'theme_inventory';
					if ( 'damaged' === $this->storage ) {
						throw new \InvalidArgumentException( 'Damaged theme inventory.' );
					}

					$themes = array();
					foreach ( $this->matrix as $slug => [ $source, $policy ] ) {
						$stylesheet            = "{$slug}-theme";
						$themes[ $stylesheet ] = $this->make_theme( $stylesheet, $source, $policy );
					}
					$themes['UnresolvedTheme'] = $this->make_theme( 'unresolved-theme', PackageSource::BRANCH, DeploymentPolicy::MANUAL );

					return $themes;
				}

				private function make_theme( string $stylesheet, PackageSource $source, DeploymentPolicy $policy ): Theme {
					$theme = new class( $stylesheet ) extends Theme {
						public function __construct( string $stylesheet = '' ) {
							$this->stylesheet = $stylesheet;
						}
					};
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
