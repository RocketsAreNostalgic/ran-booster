<?php
/**
 * Core admin asset enqueuing, dependency cascade, versioning, manifest fail-closed, and security contracts.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\AdminRoutes;
use RAN\Admin\PackageUpdateProgressController;
use RAN\Booster;
use RAN\Internal\CoreContainer;
use RAN\RepositoryProvider\ProviderRegistry;

require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
require_once __DIR__ . '/BoosterAssetsWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Contracts for Booster route asset enqueuing, stylesheet cascade, versions, manifest safety, and picker redaction. */
final class BoosterAssetsTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$_GET = array();
		$GLOBALS['ran_booster_asset_test_theme_registered']    = true;
		$GLOBALS['ran_booster_asset_test_registered_styles']   = array();
		$GLOBALS['ran_booster_asset_test_enqueued_styles']     = array();
		$GLOBALS['ran_booster_asset_test_registered_scripts']  = array();
		$GLOBALS['ran_booster_asset_test_enqueued_scripts']    = array();
		$GLOBALS['ran_booster_asset_test_enqueued_modules']    = array();
		$GLOBALS['ran_booster_asset_test_localized_scripts']   = array();
		$GLOBALS['ran_booster_asset_test_script_events']       = array();
		$GLOBALS['ran_booster_asset_test_script_translations'] = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$_GET = array();
		unset( $GLOBALS['ran_booster_asset_test_theme_registered'], $GLOBALS['ran_booster_asset_test_registered_styles'], $GLOBALS['ran_booster_asset_test_enqueued_styles'], $GLOBALS['ran_booster_asset_test_registered_scripts'], $GLOBALS['ran_booster_asset_test_enqueued_scripts'], $GLOBALS['ran_booster_asset_test_enqueued_modules'], $GLOBALS['ran_booster_asset_test_localized_scripts'], $GLOBALS['ran_booster_asset_test_script_events'], $GLOBALS['ran_booster_asset_test_script_translations'], $GLOBALS['ran_booster_test_capabilities'] );
	}

	public function test_submenu_hook_prefix_asset_locations_and_invalid_type_rejection(): void {
		$expected = strtolower( (string) preg_replace( '/[^a-z0-9]+/i', '-', trim( ( new Booster() )->get_name() ) ) );
		self::assertSame( $expected . '_page_ran-booster-plugins', AdminRoutes::submenu_hook( 'ran-booster-plugins' ) );

		foreach ( array(
			array( null, null, '/' ),
			array( '', '', '/' ),
			array( '/missing-booster-location', 'https://assets.example.test/booster', 'https://assets.example.test/booster/' ),
			array( '/missing-booster-location/', 'https://assets.example.test/booster/', 'https://assets.example.test/booster/' ),
		) as [ $path, $url, $expected_url ] ) {
			$this->setUp();
			$booster               = $this->booster();
			$booster->booster_path = $path;
			$booster->booster_url  = $url;
			$booster->load_scripts( 'booster_page_ran-booster-extensions' );
			self::assertSame( $path, $booster->booster_path );
			self::assertSame( $url, $booster->booster_url );
			self::assertSame( $expected_url . 'assets/ran-admin-shell.css', $GLOBALS['ran_booster_asset_test_registered_styles']['ran-booster-admin-shell']['source'] );
			self::assertNull( $GLOBALS['ran_booster_asset_test_registered_styles']['ran-booster-admin-shell']['version'] );
		}

		foreach ( array( 'booster_path', 'booster_url' ) as $property ) {
			$booster = $this->booster();
			( new \ReflectionProperty( Booster::class, $property ) )->setValue( $booster, array( 'invalid-location' ) );
			try {
				$booster->load_scripts( 'booster_page_ran-booster-extensions' );
				self::fail( 'Expected TypeError for ' . $property );
			} catch ( \TypeError ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	public function test_invalid_ui_manifest_menu_capability_and_unrelated_hooks_fail_closed(): void {
		foreach ( array( null, '{invalid', '{"foundation":"../bad.js","overlay":"ran-booster-ui-overlay-valid.js"}', '{"foundation":"ran-booster-ui-foundation-valid.js"}' ) as $contents ) {
			$this->setUp();
			$root = sys_get_temp_dir() . '/booster-ui-manifest-' . bin2hex( random_bytes( 8 ) );
			$dir  = $root . '/assets/lib';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated local test fixture.
			self::assertTrue( mkdir( $dir, 0700, true ) );
			try {
				if ( null !== $contents ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated local test fixture.
					file_put_contents( $dir . '/ran-booster-ui-manifest.json', $contents );
				}
				$booster               = $this->booster();
				$booster->booster_path = $root;
				$booster->load_scripts( 'booster_page_ran-booster-plugins' );
				self::assertSame( array(), $GLOBALS['ran_booster_asset_test_enqueued_modules'] );
				self::assertNotContains( 'wp-element', $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );
				self::assertNotContains( 'react-jsx-runtime', $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );
			} finally {
				if ( is_file( $dir . '/ran-booster-ui-manifest.json' ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove isolated fixture.
					unlink( $dir . '/ran-booster-ui-manifest.json' );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove isolated fixture.
				rmdir( $dir );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove isolated fixture.
				rmdir( $root . '/assets' );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove isolated fixture.
				rmdir( $root );
			}
		}

		$this->setUp();
		$this->booster()->load_scripts( null );
		self::assertSame( array(), $GLOBALS['ran_booster_asset_test_registered_styles'] );
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		$this->booster()->load_scripts( 'plugins.php' );
		self::assertSame( array(), $GLOBALS['ran_booster_asset_test_enqueued_styles'] );
		unset( $GLOBALS['ran_booster_test_capabilities'] );

		foreach ( array( 'index.php', 'plugins.php', 'themes.php', 'settings_page_ran-booster', 'booster_page_unrelated', 'ran-booster_page_ran-booster-plugins' ) as $hook ) {
			$this->setUp();
			$this->booster()->load_scripts( $hook );
			self::assertSame( array( 'ran-booster-menu' ), $GLOBALS['ran_booster_asset_test_enqueued_styles'], $hook );
			self::assertSame( (string) filemtime( dirname( __DIR__, 2 ) . '/assets/ran-booster-menu.css' ), $GLOBALS['ran_booster_asset_test_registered_styles']['ran-booster-menu']['version'] );
			self::assertSame( array(), $GLOBALS['ran_booster_asset_test_enqueued_scripts'], $hook );
		}
	}

	public function test_picker_strips_credentials_for_package_only_user_and_handles_empty_providers(): void {
		$provider                                 = json_decode( '{"code":"gh","credentials_url":"https://example.test/credentials","default_credential_id":"credential_1","public_lookup":{"supports_default":true,"configured_id":"credential_1","configured_label":"Lookup","stale":false},"credential_profiles":[{"id":"credential_1"}]}', true, 512, JSON_THROW_ON_ERROR );
		$GLOBALS['ran_booster_test_capabilities'] = array_combine( array( 'manage_options', 'activate_plugins' ), array( true, false ) );
		$this->booster( array( 'gh' => $provider ) )->load_scripts( 'booster_page_ran-booster-plugins-create' );
		self::assertSame(
			json_decode( '{"code":"gh","credentials_url":"","default_credential_id":"","public_lookup":null,"credential_profiles":[]}', true, 512, JSON_THROW_ON_ERROR ),
			$GLOBALS['ran_booster_asset_test_localized_scripts']['ran-booster-repository-picker']['ranBoosterRepoPicker']['providers']['gh']
		);

		unset( $GLOBALS['ran_booster_test_capabilities'] );
		$this->setUp();
		$this->booster( array() )->load_scripts( 'booster_page_ran-booster-themes' );
		$picker = $GLOBALS['ran_booster_asset_test_localized_scripts']['ran-booster-repository-picker']['ranBoosterRepoPicker'];
		self::assertSame( '', $picker['defaultProvider'] );
		self::assertSame( array(), $picker['providers'] );
	}

	public function test_common_stylesheets_preserve_cascade_and_filemtime_versions(): void {
		$this->booster()->load_scripts( 'booster_page_ran-booster-themes' );
		$styles = $GLOBALS['ran_booster_asset_test_registered_styles'];
		self::assertSame( array(), $styles['ran-booster-menu']['dependencies'] );
		self::assertSame( array( 'wp-theme' ), $styles['ran-booster-wp-ui-static']['dependencies'] );
		self::assertSame( array( 'ran-booster-admin-shell' ), $styles['ran-booster-admin-shell-transitions']['dependencies'] );
		self::assertSame( (string) filemtime( dirname( __DIR__, 2 ) . '/assets/ran-admin-shell-transitions.css' ), $styles['ran-booster-admin-shell-transitions']['version'] );
		unset( $styles['ran-booster-menu'], $styles['ran-booster-wp-ui-static'], $styles['ran-booster-admin-shell-transitions'] );

		$expected = array(
			'ran-booster-admin-shell'                     => 'ran-admin-shell.css',
			'ran-booster-00-foundations'                  => '00-foundations.css',
			'ran-booster-10-buttons'                      => '10-buttons.css',
			'ran-booster-15-enhanced-mutations'           => '15-enhanced-mutations.css',
			'ran-booster-20-repository-picker'            => '20-repository-picker.css',
			'ran-booster-25-admin-primitives'             => '25-admin-primitives.css',
			'ran-booster-40-tables-and-pills'             => '40-tables-and-pills.css',
			'ran-booster-30-provider-cards'               => '30-provider-cards.css',
			'ran-booster-50-troubleshooting-and-activity' => '50-troubleshooting-and-activity.css',
			'ran-booster-55-extensions'                   => '55-extensions.css',
			'ran-booster-60-packages'                     => '60-packages.css',
			'ran-booster-65-package-settings'             => '65-package-settings.css',
			'ran-booster-styles'                          => '80-responsive.css',
		);
		self::assertSame( array_keys( $expected ), array_keys( $styles ) );
		$prev = null;
		foreach ( $expected as $handle => $file ) {
			$path = dirname( __DIR__, 2 ) . '/assets/' . ( 'ran-booster-admin-shell' === $handle ? $file : 'ran-booster/' . $file );
			self::assertSame( (string) filemtime( $path ), $styles[ $handle ]['version'], $handle );
			$deps = null === $prev ? array() : array( $prev );
			if ( 'ran-booster-00-foundations' === $handle ) {
				$deps[] = 'ran-booster-wp-ui-static';
				$deps[] = 'wp-components';
			}
			self::assertSame( $deps, $styles[ $handle ]['dependencies'], $handle );
			$prev = $handle;
		}

		$version = new \ReflectionMethod( Booster::class, 'asset_version' );
		$js_path = dirname( __DIR__, 2 ) . '/assets/ran-booster.js';
		self::assertSame( (string) filemtime( $js_path ), $version->invoke( $this->booster(), $js_path ) );
		self::assertNull( $version->invoke( $this->booster(), $js_path . '.missing' ) );
	}

	/** @return list<array{string, mixed, bool, bool, bool}> */
	public static function route_matrix_provider(): array {
		return array(
			array( 'toplevel_page_ran-booster', null, false, false, false ),
			array( 'toplevel_page_ran-booster', 'overview', false, false, false ),
			array( 'toplevel_page_ran-booster', 'unknown', false, false, false ),
			array( 'toplevel_page_ran-booster', array( 'gh' ), false, false, false ),
			array( 'toplevel_page_ran-booster', 'documentation', false, false, false ),
			array( 'toplevel_page_ran-booster', 'troubleshooting', true, true, true ),
			array( 'toplevel_page_ran-booster', 'gh', true, true, false ),
			array( 'toplevel_page_ran-booster', 'bb', true, true, false ),
			array( 'toplevel_page_ran-booster', 'portability', false, true, false ),
			array( 'booster_page_ran-booster-extensions', null, true, false, false ),
			array( 'booster_page_ran-booster-settings', 'portability', true, true, true ),
			array( 'booster_page_ran-booster-transporter', null, true, true, true ),
			array( 'booster_page_ran-booster-plugins', null, true, true, false ),
			array( 'booster_page_ran-booster-plugins-create', null, true, true, false ),
			array( 'booster_page_ran-booster-themes', null, true, true, false ),
			array( 'booster_page_ran-booster-themes-create', null, true, true, false ),
		);
	}

	#[DataProvider( 'route_matrix_provider' )]
	public function test_routes_enqueue_expected_modules_htmx_dependencies_translations_and_nonces( string $hook, mixed $tab, bool $overlay, bool $htmx, bool $popover ): void {
		if ( null !== $tab ) {
			$_GET['tab'] = $tab;
		}
		$this->booster()->load_scripts( $hook );
		$styles  = $GLOBALS['ran_booster_asset_test_enqueued_styles'];
		$scripts = $GLOBALS['ran_booster_asset_test_enqueued_scripts'];
		$reg     = $GLOBALS['ran_booster_asset_test_registered_scripts'];
		$modules = $GLOBALS['ran_booster_asset_test_enqueued_modules'];

		self::assertArrayHasKey( 'ran-booster-ui', $modules );
		self::assertSame( $overlay, isset( $modules['ran-booster-ui-overlay'] ) );
		self::assertSame( $overlay, isset( $reg['ran-booster-dialog'] ) );
		self::assertSame( $htmx, in_array( 'ran-booster-htmx', $scripts, true ) );
		self::assertSame( $popover, in_array( 'ran-booster-popover', $scripts, true ) );
		self::assertContains( 'wp-components', $styles );
		$expects_transitions = ! in_array( $hook, array( 'booster_page_ran-booster-plugins-create', 'booster_page_ran-booster-themes-create' ), true );
		self::assertSame( $expects_transitions, in_array( 'ran-booster-admin-shell-transitions', $styles, true ) );

		// Translations always target a registered script, registered before wp_set_script_translations().
		foreach ( array_column( $GLOBALS['ran_booster_asset_test_script_translations'], 'handle' ) as $handle ) {
			self::assertArrayHasKey( $handle, $reg );
			if ( 'ran-booster-settings' === $handle ) {
				continue;
			}
			$reg_at = array_search( array_combine( array( 'function', 'handle' ), array( 'wp_register_script', $handle ) ), $GLOBALS['ran_booster_asset_test_script_events'], true );
			$tr_at  = array_search( array_combine( array( 'function', 'handle' ), array( 'wp_set_script_translations', $handle ) ), $GLOBALS['ran_booster_asset_test_script_events'], true );
			self::assertIsInt( $reg_at );
			self::assertIsInt( $tr_at );
			self::assertLessThan( $tr_at, $reg_at );
		}

		if ( 'booster_page_ran-booster-settings' === $hook ) {
			self::assertContains( 'ran-booster-settings', $scripts );
			self::assertNotContains( 'ran-booster-portability', $scripts );
			self::assertSame( array( 'wp-i18n', 'ran-booster-cards', 'ran-booster-announce' ), $reg['ran-booster-settings']['dependencies'] );
		}
		if ( 'booster_page_ran-booster-extensions' === $hook ) {
			self::assertSame( array( 'ran-booster-dialog', 'ran-booster-announce', 'ran-booster-feedback' ), $reg['ran-booster-extensions']['dependencies'] );
			self::assertSame( array( 'wp-a11y', 'wp-dom-ready', 'wp-i18n', 'wp-element', 'wp-components' ), $reg['ran-booster-feedback']['dependencies'] );
		}
		if ( 'booster_page_ran-booster-transporter' === $hook || ( 'portability' === $tab && 'toplevel_page_ran-booster' === $hook ) ) {
			self::assertSame( 'https://example.test/wp-admin/admin-ajax.php', $GLOBALS['ran_booster_asset_test_localized_scripts']['ran-booster-portability']['ranBoosterPortability']['ajaxUrl'] );
		}
		if ( 'documentation' === $tab ) {
			self::assertContains( 'ran-booster-documentation', $styles );
		}
		if ( str_ends_with( $hook, '-plugins' ) || str_ends_with( $hook, '-themes' ) ) {
			$prog = $GLOBALS['ran_booster_asset_test_localized_scripts']['ran-booster-packages']['ranBoosterPackageProgress'];
			self::assertSame( PackageUpdateProgressController::AJAX_ACTION, $prog['action'] );
			self::assertSame( 'nonce-for-' . hash( 'sha256', PackageUpdateProgressController::NONCE_ACTION ), $prog['nonce'] );
		}
	}

	public function test_shell_transitions_stylesheet_skips_breadcrumb_sub_pages(): void {
		$breadcrumb_cases = array(
			array( 'booster_page_ran-booster-plugins', array( 'recovery' => '1' ) ),
			array( 'booster_page_ran-booster-themes', array( 'package' => 'twentytwentyfive' ) ),
			array(
				'toplevel_page_ran-booster',
				array(
					'tab'  => 'gh',
					'view' => 'credentials',
				),
			),
			array(
				'toplevel_page_ran-booster',
				array(
					'tab'  => 'gh',
					'view' => 'signing-secrets',
				),
			),
			array(
				'toplevel_page_ran-booster',
				array(
					'tab'        => 'gh',
					'repository' => 'owner/repo',
				),
			),
		);

		foreach ( $breadcrumb_cases as [ $hook, $query ] ) {
			$this->setUp();
			$_GET = $query;
			$this->booster()->load_scripts( $hook );
			self::assertNotContains( 'ran-booster-admin-shell-transitions', $GLOBALS['ran_booster_asset_test_enqueued_styles'], $hook );
			self::assertArrayNotHasKey( 'ran-booster-admin-shell-transitions', $GLOBALS['ran_booster_asset_test_registered_styles'], $hook );
		}

		$this->setUp();
		$_GET = array(
			'tab'        => 'gh',
			'view'       => 'overview',
			'repository' => '   ',
		);
		$this->booster()->load_scripts( 'toplevel_page_ran-booster' );
		self::assertContains( 'ran-booster-admin-shell-transitions', $GLOBALS['ran_booster_asset_test_enqueued_styles'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_translated_menu_hook_prefix_and_provider_tab_metadata_detection(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_test_plugin_page_hookname'] = static fn ( string $slug, string $parent_page ): string => 'ran-booster' === $parent_page ? 'propulseur_page_' . $slug : 'admin_page_' . $slug;
		$booster = $this->booster();
		$booster->load_scripts( 'booster_page_ran-booster-plugins' );
		self::assertSame( array( 'ran-booster-menu' ), $GLOBALS['ran_booster_asset_test_enqueued_styles'] );
		$booster->load_scripts( 'propulseur_page_ran-booster-plugins' );
		self::assertContains( 'ran-booster-packages', $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );

		$container = new CoreContainer();
		$container->bind(
			ProviderRegistry::class,
			new class() {
				/** @return list<object> */
				public function administration_metadata(): array {
					return array( (object) array( 'code' => \RAN\RepositoryProvider\ProviderCode::parse( 'gh' ) ) );
				}
			}
		);
		$probe = new class( $container ) extends Booster {
			public function provider_tab( ?string $tab ): bool {
				return $this->is_provider_admin_tab( $tab );
			}
		};
		self::assertTrue( $probe->provider_tab( 'gh' ) );
		self::assertFalse( $probe->provider_tab( 'unknown' ) );
		self::assertFalse( $probe->provider_tab( null ) );
	}

	/** @param array<string, mixed> $package_providers */
	private function booster( array $package_providers = array( 'gh' => array( 'label' => 'GitHub' ) ) ): Booster {
		$container     = new CoreContainer();
		$booster       = new class( $container ) extends Booster {
			protected function is_provider_admin_tab( ?string $tab ): bool {
				return in_array( $tab, array( 'gh', 'bb' ), true );
			}
		};
		$hidden_notice = new class() {
			public function should_render(): bool {
				return false;
			}
			public function should_show(): bool {
				return false;
			}
			public function should_load_dismissal_script(): bool {
				return false;
			}
			public function shows_rate_limit_retry_time(): bool {
				return false;
			}
		};
		foreach ( array( \RAN\Admin\CredentialExpiryNotice::class, \RAN\Admin\DeploymentAdminPresenter::class, \RAN\Admin\SecretsRuntimeAvailabilityNotice::class, \RAN\Admin\DatabaseCompatibilityNotice::class, \RAN\Admin\CoreSelfUpdateDevelopmentNotice::class, \RAN\Admin\GitHubSupplierNotice::class ) as $notice_class ) {
			$container->bind( $notice_class, $hidden_notice );
		}
		$container->bind(
			'RAN\\Admin\\ProviderSettingsPresenter',
			new class( $package_providers ) {
				/** @param array<string, mixed> $providers */
				public function __construct( private readonly array $providers ) {}
				/** @return array{default_provider: string, providers: array<string, mixed>} */
				public function build_package_form(): array {
					return array(
						'default_provider' => array() === $this->providers ? '' : 'gh',
						'providers'        => $this->providers,
					);
				}
			}
		);
		$booster->booster_path = dirname( __DIR__, 2 );
		$booster->booster_url  = 'https://example.test/wp-content/plugins/ran-booster';
		return $booster;
	}
}
