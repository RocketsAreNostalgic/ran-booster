<?php
/**
 * Core admin asset enqueuing, dependency cascade, versioning, manifest fail-closed, and security contracts.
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
use RAN\Admin\AdminAddOnRegistry;
use RAN\Admin\AdminAddOnTab;
use RAN\Admin\AdminRoutes;
use RAN\Admin\DevelopmentSafetyNoticeController;
use RAN\Admin\GitHubSupplierNotice;
use RAN\Admin\NoticePreference;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Booster;
use RAN\Internal\CoreContainer;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Support\OptionsLeaseDatabase;
use RAN\Tests\Support\TempDirectoryTrait;

require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
require_once __DIR__ . '/BoosterAssetsWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Contracts for Booster route asset enqueuing, stylesheet cascade, versions, manifest safety, and picker redaction. */
final class BoosterAssetsTest extends TestCase {
	use TempDirectoryTrait;

	private const array ASSET_TEST_GLOBALS = array( 'registered_styles', 'enqueued_styles', 'registered_scripts', 'enqueued_scripts', 'enqueued_modules', 'localized_scripts', 'script_events', 'script_translations' );

	#[Before]
	protected function set_up(): void {
		$_GET = array();
		$GLOBALS['ran_booster_asset_test_theme_registered'] = true;
		unset( $GLOBALS['ran_booster_test_capabilities'] );
		foreach ( self::ASSET_TEST_GLOBALS as $suffix ) {
			$GLOBALS[ 'ran_booster_asset_test_' . $suffix ] = array();
		}
	}

	#[After]
	protected function tear_down(): void {
		$_GET = array();
		foreach ( self::ASSET_TEST_GLOBALS as $suffix ) {
			unset( $GLOBALS[ 'ran_booster_asset_test_' . $suffix ] );
		}
		unset( $GLOBALS['ran_booster_asset_test_theme_registered'], $GLOBALS['ran_booster_test_capabilities'] );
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
			$this->set_up();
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
		$root     = $this->make_temp_dir( 'booster-ui-manifest-' );
		$dir      = $root . '/assets/lib';
		$manifest = $dir . '/ran-booster-ui-manifest.json';
		self::make_dir( $dir );
		foreach ( array( null, '{invalid', '{"foundation":"../bad.js","overlay":"ran-booster-ui-overlay-valid.js"}', '{"foundation":"ran-booster-ui-foundation-valid.js"}' ) as $contents ) {
			$this->set_up();
			if ( null !== $contents ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated local test fixture.
				file_put_contents( $manifest, $contents );
			}
			$booster               = $this->booster();
			$booster->booster_path = $root;
			$booster->load_scripts( 'booster_page_ran-booster-plugins' );
			self::assertSame( array(), $GLOBALS['ran_booster_asset_test_enqueued_modules'] );
			self::assertNotContains( 'wp-element', $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );
			self::assertNotContains( 'react-jsx-runtime', $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );
		}

		$this->set_up();
		$this->booster()->load_scripts( null );
		self::assertSame( array(), $GLOBALS['ran_booster_asset_test_registered_styles'] );
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		$this->booster()->load_scripts( 'plugins.php' );
		self::assertSame( array(), $GLOBALS['ran_booster_asset_test_enqueued_styles'] );

		foreach ( array( 'index.php', 'plugins.php', 'themes.php', 'settings_page_ran-booster', 'booster_page_unrelated', 'ran-booster_page_ran-booster-plugins' ) as $hook ) {
			$this->set_up();
			$this->booster()->load_scripts( $hook );
			self::assertSame( array( 'ran-booster-menu' ), $GLOBALS['ran_booster_asset_test_enqueued_styles'], $hook );
			self::assertSame( (string) filemtime( dirname( __DIR__, 2 ) . '/assets/ran-booster-menu.css' ), $GLOBALS['ran_booster_asset_test_registered_styles']['ran-booster-menu']['version'] );
			self::assertSame( array(), $GLOBALS['ran_booster_asset_test_enqueued_scripts'], $hook );
		}
	}

	public function test_picker_strips_credentials_for_package_only_user_and_handles_empty_providers(): void {
		$provider                                 = json_decode( '{"code":"gh","credentials_url":"https://example.test/credentials","default_credential_id":"credential_1","public_lookup":{"supports_default":true,"configured_id":"credential_1","configured_label":"Lookup","stale":false},"credential_profiles":[{"id":"credential_1"}]}', true, 512, JSON_THROW_ON_ERROR );
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		$this->booster( array( 'gh' => $provider ) )->load_scripts( 'booster_page_ran-booster-plugins-create' );
		self::assertSame( json_decode( '{"code":"gh","credentials_url":"","default_credential_id":"","public_lookup":null,"credential_profiles":[]}', true, 512, JSON_THROW_ON_ERROR ), $GLOBALS['ran_booster_asset_test_localized_scripts']['ran-booster-repository-picker']['ranBoosterRepoPicker']['providers']['gh'] );

		$this->set_up();
		$_GET['package'] = 'twentytwentyfive';
		$this->booster( array() )->load_scripts( 'booster_page_ran-booster-themes' );
		$picker = $GLOBALS['ran_booster_asset_test_localized_scripts']['ran-booster-repository-picker']['ranBoosterRepoPicker'];
		self::assertSame( '', $picker['defaultProvider'] );
		self::assertSame( array(), $picker['providers'] );

		// Packages index and recovery do not enqueue or localize repository-picker or retired package-progress.
		foreach ( array( array(), array( 'recovery' => '1' ) ) as $query ) {
			$this->set_up();
			$_GET = $query;
			$this->booster( array( 'gh' => $provider ) )->load_scripts( 'booster_page_ran-booster-themes' );
			self::assertNotContains( 'ran-booster-repository-picker', $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );
			self::assertArrayNotHasKey( 'ran-booster-repository-picker', $GLOBALS['ran_booster_asset_test_localized_scripts'] );
			self::assertArrayNotHasKey( 'ran-booster-packages', $GLOBALS['ran_booster_asset_test_localized_scripts'] );
		}
	}

	public function test_common_stylesheets_preserve_cascade_and_filemtime_versions(): void {
		$this->booster()->load_scripts( 'booster_page_ran-booster-themes' );
		$styles = $GLOBALS['ran_booster_asset_test_registered_styles'];
		self::assertSame( array(), $styles['ran-booster-menu']['dependencies'] );
		self::assertSame( array( 'wp-theme' ), $styles['ran-booster-wp-ui-static']['dependencies'] );
		self::assertSame( array( 'ran-booster-admin-shell' ), $styles['ran-booster-admin-shell-transitions']['dependencies'] );
		self::assertSame( (string) filemtime( dirname( __DIR__, 2 ) . '/assets/ran-admin-shell-transitions.css' ), $styles['ran-booster-admin-shell-transitions']['version'] );
		self::assertSame( array( 'ran-booster-80-responsive' ), $styles['ran-booster-60-packages']['dependencies'] );
		self::assertSame( (string) filemtime( dirname( __DIR__, 2 ) . '/assets/ran-booster/60-packages.css' ), $styles['ran-booster-60-packages']['version'] );
		self::assertFalse( $styles['ran-booster-styles']['source'] );
		self::assertSame( array( 'ran-booster-60-packages' ), $styles['ran-booster-styles']['dependencies'] );
		unset( $styles['ran-booster-menu'], $styles['ran-booster-wp-ui-static'], $styles['ran-booster-admin-shell-transitions'], $styles['ran-booster-60-packages'], $styles['ran-booster-styles'] );

		$handles = array( 'ran-booster-admin-shell', 'ran-booster-00-foundations', 'ran-booster-10-buttons', 'ran-booster-15-enhanced-mutations', 'ran-booster-25-admin-primitives', 'ran-booster-40-tables-and-pills', 'ran-booster-80-responsive' );
		self::assertSame( $handles, array_keys( $styles ) );
		$prev = null;
		foreach ( $handles as $handle ) {
			$file = 'ran-booster-admin-shell' === $handle ? 'ran-admin-shell.css' : 'ran-booster/' . substr( $handle, 12 ) . '.css';
			self::assertSame( (string) filemtime( dirname( __DIR__, 2 ) . '/assets/' . $file ), $styles[ $handle ]['version'], $handle );
			$deps = null === $prev ? array() : array( $prev );
			if ( 'ran-booster-00-foundations' === $handle ) {
				$deps[] = 'ran-booster-wp-ui-static';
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
			array( 'toplevel_page_ran-booster', 'gh', true, true, true ),
			array( 'toplevel_page_ran-booster', 'bb', true, true, true ),
			array( 'toplevel_page_ran-booster', 'portability', false, true, false ),
			array( 'booster_page_ran-booster-extensions', null, true, false, false ),
			array( 'booster_page_ran-booster-settings', 'portability', true, true, true ),
			array( 'booster_page_ran-booster-transporter', null, true, true, true ),
			array( 'booster_page_ran-booster-plugins', null, true, true, true ),
			array( 'booster_page_ran-booster-plugins-create', null, true, true, true ),
			array( 'booster_page_ran-booster-themes', null, true, true, true ),
			array( 'booster_page_ran-booster-themes-create', null, true, true, true ),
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
		self::assertNotContains( 'wp-components', $styles );
		self::assertSame( ! in_array( $hook, array( 'booster_page_ran-booster-plugins-create', 'booster_page_ran-booster-themes-create' ), true ), in_array( 'ran-booster-admin-shell-transitions', $styles, true ) );

		// Translations always target a registered script, registered before wp_set_script_translations().
		$events = array_map( static fn ( array $event ): string => $event['function'] . ':' . $event['handle'], $GLOBALS['ran_booster_asset_test_script_events'] );
		foreach ( array_column( $GLOBALS['ran_booster_asset_test_script_translations'], 'handle' ) as $handle ) {
			self::assertArrayHasKey( $handle, $reg );
			$reg_at = array_search( 'wp_register_script:' . $handle, $events, true );
			$tr_at  = array_search( 'wp_set_script_translations:' . $handle, $events, true );
			self::assertIsInt( $reg_at );
			self::assertIsInt( $tr_at );
			self::assertLessThan( $tr_at, $reg_at );
		}

		if ( 'booster_page_ran-booster-settings' === $hook ) {
			self::assertContains( 'ran-booster-settings', $scripts );
			self::assertContains( 'ran-booster-utilities', $scripts );
			self::assertContains( 'ran-booster-65-package-settings', $styles );
			self::assertNotContains( 'ran-booster-onboarding', $styles );
			self::assertNotContains( 'ran-booster-secure-inputs', $scripts );
			self::assertNotContains( 'ran-booster-portability', $scripts );
			self::assertSame( array( 'wp-i18n', 'ran-booster-cards', 'ran-booster-announce' ), $reg['ran-booster-settings']['dependencies'] );
		}
		if ( 'booster_page_ran-booster-extensions' === $hook ) {
			self::assertContains( 'ran-booster-55-extensions', $styles );
			self::assertNotContains( 'ran-booster-60-packages', $styles );
			self::assertSame( array( 'ran-booster-dialog', 'ran-booster-announce', 'ran-booster-feedback' ), $reg['ran-booster-extensions']['dependencies'] );
			self::assertSame( array( 'wp-a11y', 'wp-dom-ready', 'wp-i18n' ), $reg['ran-booster-feedback']['dependencies'] );
		} else {
			self::assertContains( 'ran-booster-cards', $reg['ran-booster-js']['dependencies'] );
		}
		if ( in_array( $tab, array( 'gh', 'bb' ), true ) && 'toplevel_page_ran-booster' === $hook ) {
			$registered_styles = $GLOBALS['ran_booster_asset_test_registered_styles'];
			self::assertContains( 'ran-booster-section-tabs', $scripts );
			self::assertContains( 'ran-booster-secure-inputs', $scripts );
			self::assertContains( 'ran-booster-30-provider-cards', $styles );
			self::assertNotContains( 'ran-booster-onboarding', $styles );
			// M1: ran-booster-styles alias depends on the chained provider and package-settings stylesheets so webhook-management CSS prints after both.
			self::assertSame( array( 'ran-booster-30-provider-cards' ), $registered_styles['ran-booster-65-package-settings']['dependencies'] );
			self::assertSame( array( 'ran-booster-65-package-settings' ), $registered_styles['ran-booster-styles']['dependencies'] );
			self::assertSame( array( 'ran-booster-utilities', 'ran-booster-announce', 'ran-booster-notice', 'wp-dom-ready', 'wp-i18n' ), $reg['ran-booster-secure-inputs']['dependencies'] );
		}
		if ( 'troubleshooting' === $tab && 'toplevel_page_ran-booster' === $hook ) {
			self::assertContains( 'ran-booster-section-tabs', $scripts );
			self::assertContains( 'ran-booster-utilities', $scripts );
			self::assertContains( 'ran-booster-50-troubleshooting-and-activity', $styles );
			self::assertNotContains( 'ran-booster-secure-inputs', $scripts );
			self::assertNotContains( 'ran-booster-onboarding', $styles );
			self::assertNotContains( 'ran-booster-65-package-settings', $styles );
		}
		if ( 'toplevel_page_ran-booster' === $hook && ! in_array( $tab, array( 'gh', 'bb', 'troubleshooting', 'portability', 'documentation' ), true ) ) {
			self::assertContains( 'ran-booster-onboarding', $styles );
			self::assertNotContains( 'ran-booster-portability', $styles );
			self::assertNotContains( 'ran-booster-utilities', $scripts );
			self::assertNotContains( 'ran-booster-secure-inputs', $scripts );
			self::assertNotContains( 'ran-booster-enhanced-mutations', $scripts );
		}
		if ( $overlay ) {
			self::assertContains( 'ran-booster-cards', $reg['ran-booster-dialog']['dependencies'] );
		}
		if ( $popover ) {
			self::assertContains( 'ran-booster-cards', $reg['ran-booster-popover']['dependencies'] );
		}
		if ( 'booster_page_ran-booster-transporter' === $hook || ( 'portability' === $tab && 'toplevel_page_ran-booster' === $hook ) ) {
			$onboarding_alias = $GLOBALS['ran_booster_asset_test_registered_styles']['ran-booster-onboarding'] ?? null;
			self::assertContains( 'ran-booster-portability', $styles );
			self::assertNotContains( 'ran-booster-onboarding', $styles );
			self::assertIsArray( $onboarding_alias );
			self::assertFalse( $onboarding_alias['source'] );
			self::assertSame( array( 'ran-booster-portability' ), $onboarding_alias['dependencies'] );
			self::assertNotContains( 'ran-booster-secure-inputs', $scripts );
			self::assertSame( 'https://example.test/wp-admin/admin-ajax.php', $GLOBALS['ran_booster_asset_test_localized_scripts']['ran-booster-portability']['ranBoosterPortability']['ajaxUrl'] );
		}
		if ( 'documentation' === $tab ) {
			self::assertContains( 'ran-booster-documentation', $styles );
			self::assertContains( 'ran-booster-documentation', $scripts );
			self::assertNotContains( 'ran-booster-onboarding', $styles );
			self::assertNotContains( 'ran-booster-enhanced-mutations', $scripts );
		}
		if ( str_ends_with( $hook, '-plugins' ) || str_ends_with( $hook, '-themes' ) ) {
			self::assertContains( 'ran-booster-packages', $scripts );
			self::assertNotContains( 'ran-booster-repository-picker', $scripts );
			self::assertArrayNotHasKey( 'ran-booster-packages', $GLOBALS['ran_booster_asset_test_localized_scripts'] );
		}
		if ( str_ends_with( $hook, '-create' ) ) {
			self::assertContains( 'ran-booster-repository-picker', $scripts );
			self::assertContains( 'ran-booster-20-repository-picker', $styles );
			self::assertNotContains( 'ran-booster-secure-inputs', $scripts );
		}
	}

	public function test_package_edit_and_registered_addon_tabs_preserve_required_assets(): void {
		$_GET = array( 'package' => 'sample/sample.php' );
		$this->booster()->load_scripts( 'booster_page_ran-booster-plugins' );
		$edit_styles            = $GLOBALS['ran_booster_asset_test_enqueued_styles'];
		$edit_scripts           = $GLOBALS['ran_booster_asset_test_enqueued_scripts'];
		$edit_registered_styles = $GLOBALS['ran_booster_asset_test_registered_styles'];
		self::assertContains( 'ran-booster-20-repository-picker', $edit_styles );
		self::assertContains( 'ran-booster-30-provider-cards', $edit_styles );
		self::assertContains( 'ran-booster-60-packages', $edit_styles );
		self::assertContains( 'ran-booster-65-package-settings', $edit_styles );
		self::assertSame( array( 'ran-booster-20-repository-picker' ), $edit_registered_styles['ran-booster-30-provider-cards']['dependencies'] );
		self::assertSame( array( 'ran-booster-30-provider-cards' ), $edit_registered_styles['ran-booster-60-packages']['dependencies'] );
		self::assertSame( array( 'ran-booster-60-packages' ), $edit_registered_styles['ran-booster-65-package-settings']['dependencies'] );
		self::assertSame( array( 'ran-booster-65-package-settings' ), $edit_registered_styles['ran-booster-styles']['dependencies'] );
		self::assertContains( 'ran-booster-repository-picker', $edit_scripts );
		self::assertContains( 'ran-booster-secure-inputs', $edit_scripts );
		self::assertContains( 'ran-booster-dialog', $edit_scripts );

		$this->set_up();
		$registry = new AdminAddOnRegistry( AdminAddOnRegistry::API_VERSION );
		$registry->register( new AdminAddOnTab( 'sample-addon', 'sample-tab', 'Sample Tab', static function (): void {} ) );
		$registry->seal();
		$_GET = array( 'tab' => 'sample-tab' );
		$this->booster( add_ons: $registry )->load_scripts( 'toplevel_page_ran-booster' );
		$addon_styles     = $GLOBALS['ran_booster_asset_test_enqueued_styles'];
		$addon_scripts    = $GLOBALS['ran_booster_asset_test_enqueued_scripts'];
		$onboarding_alias = $GLOBALS['ran_booster_asset_test_registered_styles']['ran-booster-onboarding'] ?? null;
		foreach ( array( 'ran-booster-styles', 'ran-booster-30-provider-cards', 'ran-booster-65-package-settings', 'ran-booster-portability' ) as $handle ) {
			self::assertContains( $handle, $addon_styles );
		}
		self::assertNotContains( 'ran-booster-onboarding', $addon_styles );
		self::assertIsArray( $onboarding_alias );
		self::assertFalse( $onboarding_alias['source'] );
		self::assertSame( array( 'ran-booster-portability' ), $onboarding_alias['dependencies'] );
		foreach ( array( 'ran-booster-htmx', 'ran-booster-dialog', 'ran-booster-popover', 'ran-booster-js', 'ran-booster-utilities', 'ran-booster-secure-inputs', 'ran-booster-enhanced-mutations' ) as $handle ) {
			self::assertContains( $handle, $addon_scripts );
		}
	}

	public function test_shell_transitions_stylesheet_skips_breadcrumb_sub_pages(): void {
		foreach ( array(
			array( 'booster_page_ran-booster-plugins', 'recovery=1', false ),
			array( 'booster_page_ran-booster-themes', 'package=twentytwentyfive', false ),
			array( 'toplevel_page_ran-booster', 'tab=gh&view=credentials', false ),
			array( 'toplevel_page_ran-booster', 'tab=gh&view=signing-secrets', false ),
			array( 'toplevel_page_ran-booster', 'tab=gh&repository=owner/repo', false ),
			array( 'toplevel_page_ran-booster', 'tab=gh&view=overview&repository=%20%20%20', true ),
		) as [ $hook, $query, $expected ] ) {
			$this->set_up();
			$parsed = array();
			parse_str( $query, $parsed );
			$_GET = $parsed;
			$this->booster()->load_scripts( $hook );
			self::assertSame( $expected, in_array( 'ran-booster-admin-shell-transitions', $GLOBALS['ran_booster_asset_test_enqueued_styles'], true ), $hook );
			self::assertSame( $expected, isset( $GLOBALS['ran_booster_asset_test_registered_styles']['ran-booster-admin-shell-transitions'] ), $hook );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_translated_menu_hook_prefix_and_provider_tab_metadata_detection(): void {
		$GLOBALS['ran_booster_test_plugin_page_hookname'] = static fn ( string $slug, string $parent_page ): string => 'ran-booster' === $parent_page ? 'propulseur_page_' . $slug : 'admin_page_' . $slug;
		$booster = $this->booster();
		$booster->load_scripts( 'booster_page_ran-booster-plugins' );
		self::assertSame( array( 'ran-booster-menu' ), $GLOBALS['ran_booster_asset_test_enqueued_styles'] );
		$booster->load_scripts( 'propulseur_page_ran-booster-plugins' );
		self::assertContains( 'ran-booster-packages', $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );

		$container = new CoreContainer();
		$registry  = new class() {
			/** @return list<object> */
			public function administration_metadata(): array {
				return array( (object) array( 'code' => \RAN\RepositoryProvider\ProviderCode::parse( 'gh' ) ) );
			}
		};
		$container->bind( ProviderRegistry::class, $registry );
		$probe = new class( $container ) extends Booster {
			public function provider_tab( ?string $tab ): bool {
				return $this->is_provider_admin_tab( $tab );
			}
		};
		self::assertTrue( $probe->provider_tab( 'gh' ) );
		self::assertFalse( $probe->provider_tab( 'unknown' ) );
		self::assertFalse( $probe->provider_tab( null ) );
	}

	public function test_provider_trust_dismissal_script_enqueues_only_for_visible_non_bundled_provider_banners(): void {
		$previous_wpdb = $GLOBALS['wpdb'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install the isolated wp_options CAS lease database double for this test.
		$GLOBALS['wpdb']                                     = new OptionsLeaseDatabase();
		$GLOBALS['ran_booster_repository_admin_user_id']     = 17;
		$GLOBALS['ran_booster_repository_admin_user_meta']   = array();
		$GLOBALS['ran_booster_repository_admin_allowed']     = true;
		$GLOBALS['ran_booster_repository_admin_nonce_valid'] = true;

		try {
			$registry  = GitHubSupplierState::apply(
				new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ), new ExternalFixtureProvider( 'bb' ) ) ),
				ProviderRegistry::GITHUB_BUNDLED
			);
			$presenter = new ProviderSettingsPresenter( $registry, $this->createStub( SecretsFile::class ), new CredentialUsageReader(), github_supplier: new GitHubSupplierNotice( $registry ) );
			$booster   = $this->booster( presenter_override: $presenter );

			// Bundled GitHub tab does not enqueue notice-preference.js.
			$_GET = array( 'tab' => 'gh' );
			$booster->load_scripts( 'toplevel_page_ran-booster' );
			self::assertNotContains( 'ran-booster-notice-preference', $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );

			// Non-bundled provider tabs enqueue notice-preference.js with ranBoosterProviderTrustNotice.
			foreach ( array( 'overview', 'credentials', 'signing-secrets' ) as $view ) {
				$this->set_up();
				$_GET = array(
					'tab'  => 'bb',
					'view' => $view,
				);
				$booster->load_scripts( 'toplevel_page_ran-booster' );
				self::assertContains( 'ran-booster-notice-preference', $GLOBALS['ran_booster_asset_test_enqueued_scripts'], $view );
				$localized = $GLOBALS['ran_booster_asset_test_localized_scripts']['ran-booster-notice-preference']['ranBoosterProviderTrustNotice'] ?? null;
				self::assertIsArray( $localized, $view );
				self::assertSame( DevelopmentSafetyNoticeController::AJAX_ACTION, $localized['action'], $view );
				self::assertSame( 'nonce-for-' . hash( 'sha256', DevelopmentSafetyNoticeController::NONCE_ACTION ), $localized['nonce'], $view );
				self::assertSame( 'Notice dismissed.', $localized['dismissedMessage'], $view );
			}

			// Repository detail omits the trust banner, so notice-preference.js is not enqueued there.
			$this->set_up();
			$_GET = array(
				'tab'        => 'bb',
				'view'       => 'overview',
				'repository' => 'owner/repo',
			);
			$booster->load_scripts( 'toplevel_page_ran-booster' );
			self::assertNotContains( 'ran-booster-notice-preference', $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );

			// Non-repositories overview panels keep the banner even when ?repository= is present; unknown views 404 without enqueuing.
			$this->set_up();
			$_GET = array(
				'tab'        => 'bb',
				'panel'      => 'push-to-deploy',
				'repository' => 'owner/repo',
			);
			$booster->load_scripts( 'toplevel_page_ran-booster' );
			self::assertContains( 'ran-booster-notice-preference', $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );

			$this->set_up();
			$_GET = array(
				'tab'  => 'bb',
				'view' => 'unknown',
			);
			$booster->load_scripts( 'toplevel_page_ran-booster' );
			self::assertNotContains( 'ran-booster-notice-preference', $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );

			// Once dismissed for the current admin + supplier, non-bundled tabs stop enqueuing notice-preference.js.
			$state = $presenter->provider_trust_notice_state( 'bb' );
			self::assertIsString( $state );
			( new NoticePreference() )->save_events( 17, ProviderSettingsPresenter::TRUST_NOTICE_USER_META_KEY, array( 'bb' => $state ), NoticePreference::MODE_DISMISS, array( 'bb' => $state ) );
			$this->set_up();
			$_GET = array( 'tab' => 'bb' );
			$booster->load_scripts( 'toplevel_page_ran-booster' );
			self::assertNotContains( 'ran-booster-notice-preference', $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );
		} finally {
			if ( null === $previous_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore prior global database handle.
				$GLOBALS['wpdb'] = $previous_wpdb;
			}
			unset(
				$GLOBALS['ran_booster_repository_admin_user_id'],
				$GLOBALS['ran_booster_repository_admin_user_meta'],
				$GLOBALS['ran_booster_repository_admin_allowed'],
				$GLOBALS['ran_booster_repository_admin_nonce_valid']
			);
		}
	}

	/** @param array<string, mixed> $package_providers */
	private function booster( array $package_providers = array( 'gh' => array( 'label' => 'GitHub' ) ), ?ProviderSettingsPresenter $presenter_override = null, ?AdminAddOnRegistry $add_ons = null ): Booster {
		$container = new CoreContainer();
		if ( null !== $add_ons ) {
			$container->bind( AdminAddOnRegistry::class, $add_ons );
		}
		$booster       = new class( $container ) extends Booster {
			protected function is_provider_admin_tab( ?string $tab ): bool {
				return in_array( $tab, array( 'gh', 'bb' ), true );
			}
		};
		$hidden_notice = new class() {
			/** @param list<mixed> $args */
			public function __call( string $name, array $args ): bool {
				return false;
			}
		};
		foreach ( array( \RAN\Admin\CredentialExpiryNotice::class, \RAN\Admin\DeploymentAdminPresenter::class, \RAN\Admin\SecretsRuntimeAvailabilityNotice::class, \RAN\Admin\DatabaseCompatibilityNotice::class, \RAN\Admin\CoreSelfUpdateDevelopmentNotice::class, \RAN\Admin\GitHubSupplierNotice::class ) as $notice_class ) {
			$container->bind( $notice_class, $hidden_notice );
		}
		$presenter = new class( $package_providers ) {
			/** @param array<string, mixed> $providers */
			public function __construct( private readonly array $providers ) {}
			/** @return array{default_provider: string, providers: array<string, mixed>} */
			public function build_package_form(): array {
				return array(
					'default_provider' => array() === $this->providers ? '' : 'gh',
					'providers'        => $this->providers,
				);
			}
		};
		$container->bind( 'RAN\\Admin\\ProviderSettingsPresenter', $presenter_override ?? $presenter );
		$booster->booster_path = dirname( __DIR__, 2 );
		$booster->booster_url  = 'https://example.test/wp-content/plugins/ran-booster';
		return $booster;
	}
}
