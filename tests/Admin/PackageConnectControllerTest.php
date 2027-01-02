<?php
/**
 * Focused controller coverage for Branch Connect admission (#1424) and pinned older-build retry (#903).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackagePagePresenter;
use RAN\Dashboard;
use RAN\Deployment\BranchArchiveTransfer;
use RAN\Deployment\DeploymentCheckFailure;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Package;
use RAN\PackageConnectionEligibility;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\PackageRepositoryRequestResolver;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\InMemoryWpdb;
use RAN\Tests\Support\StubRepositoryProvider;
use RAN\Tests\Support\TempDirectoryTrait;
use RAN\Theme;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Archive\ArchiveValidator;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RuntimeException;
use Throwable;
use WP_Error;
use ZipArchive;

/**
 * Focused controller coverage for Branch Connect admission (#1424) and pinned older-build retry (#903).
 */
#[RunTestsInSeparateProcesses]
final class PackageConnectControllerTest extends TestCase {

	use AssertsExceptions;
	use TempDirectoryTrait;

	private const string ALREADY_MANAGED_MESSAGE = 'That plugin or theme is already installed or managed. No package was overwritten.';

	#[Before]
	protected function set_up(): void {
		require_once dirname( __DIR__ ) . '/Support/WPError.php';
		require_once __DIR__ . '/PackageConnectControllerWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process defines WordPress plugin directory for connect_facts().
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/ran-booster-connect-controller-nonexistent' );
		}
		$this->reset_controller_globals();
	}

	#[After]
	protected function tear_down(): void {
		unset(
			$GLOBALS['ran_booster_connect_controller'],
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_theme_repository_test_themes'],
			$GLOBALS['ran_booster_theme_repository_test_installed'],
			$GLOBALS['ran_booster_test_environment_type'],
			$GLOBALS['ran_booster_test_home_url'],
			$GLOBALS['ran_booster_admin_view_filters'],
			$GLOBALS['wpdb']
		);
	}

	public function test_manage_requires_update_capability_for_connect_but_not_fresh_install(): void {
		foreach ( array(
			'plugin connect without update_plugins'       => array( 'install-plugin', 'example/example.php', 'update_plugins', true, false ),
			'theme connect without update_themes'         => array( 'install-theme', 'example-theme', 'update_themes', true, false ),
			'plugin fresh install without update_plugins' => array( 'install-plugin', '', 'update_plugins', false, false ),
			'theme fresh install without update_themes'   => array( 'install-theme', '', 'update_themes', false, false ),
			'plugin raw dry-run without update_plugins'   => array( 'install-plugin', '', 'update_plugins', false, true ),
			'theme raw dry-run without update_themes'     => array( 'install-theme', '', 'update_themes', false, true ),
		) as $label => [ $action, $connect, $missing_capability, $should_refuse, $forged_dry_run ] ) {
			$this->reset_controller_globals();
			$GLOBALS['ran_booster_connect_controller']['capabilities'][ $missing_capability ] = false;
			$request = $this->connect_request( $connect );
			if ( $forged_dry_run ) {
				$target                      = 'install-plugin' === $action ? 'example/example.php' : 'example-theme';
				$field                       = 'install-plugin' === $action ? 'file' : 'stylesheet';
				$request['dry-run']          = '1';
				$request['exact_identifier'] = '1';
				$request['connect_verified'] = $target;
				$request['connect_existing'] = '1';
				$request[ $field ]           = $target;
			}
			$captured  = null;
			$dashboard = $this->capturing_dashboard( $action, $captured, ! $should_refuse );
			if ( $should_refuse ) {
				self::assert_throws(
					RuntimeException::class,
					fn () => $this->controller( str_repeat( 'a', 40 ) )->manage( $dashboard, $action, $request, true ),
					$label,
					'wp_die:You do not have sufficient permissions to access this page.'
				);
				continue;
			}
			self::assertSame( 'https://example.test/redirect', $this->controller( str_repeat( 'a', 40 ) )->manage( $dashboard, $action, $request, true ), $label );
			self::assertIsArray( $captured, $label );
			self::assertArrayNotHasKey( 'connect_verified', $captured, $label );
			self::assertArrayNotHasKey( 'connect_existing', $captured, $label );
			$operation = PackageOperation::from_input( $action, $captured );
			self::assertFalse( $operation->connect_existing, $label );
			self::assertNull( $operation->identifier, $label );
		}
	}

	public function test_admit_connect_still_sets_connect_existing_for_working_copy_with_update_capability(): void {
		$identifier = 'wc-example/wc-example.php';
		$this->track_temp_path( WP_PLUGIN_DIR );
		self::make_dir( rtrim( WP_PLUGIN_DIR, '/\\' ) . '/wc-example/.git' );

		$this->seed_plugin( $identifier, 'Working Copy' );
		$captured  = null;
		$dashboard = $this->capturing_dashboard( 'install-plugin', $captured );

		$request = $this->connect_request( $identifier, array( 'deployment_policy' => 'disabled' ) );
		unset( $request['confirm_replace'] );
		$result = $this->controller( str_repeat( 'a', 40 ) )->manage( $dashboard, 'install-plugin', $request, true );

		self::assertSame( 'https://example.test/redirect', $result );
		self::assertIsArray( $captured );
		self::assertArrayNotHasKey( 'dry-run', $captured );
		self::assertArrayNotHasKey( 'exact_identifier', $captured );
		self::assertSame( $identifier, $captured['connect_verified'] ?? null );
		self::assertTrue( $captured['connect_existing'] ?? null );
		$operation = PackageOperation::from_input( 'install-plugin', $captured, true, $identifier );
		self::assertTrue( $operation->connect_existing );
		self::assertSame( $identifier, $operation->identifier );
	}

	public function test_admit_connect_enforces_safe_identifier_and_booster_self_protection_policies(): void {
		$long_identifier = 'example/' . str_repeat( 'a', 190 ) . '.php';
		self::assertGreaterThan( 191, strlen( $long_identifier ) );

		foreach ( array( 'MixedCase/Main.php', 'my-plugin/v1.0_main-file.php', $long_identifier ) as $identifier ) {
			$this->seed_plugin( $identifier );
			$captured  = null;
			$dashboard = $this->capturing_dashboard( 'install-plugin', $captured );
			self::assertSame( 'https://example.test/redirect', $this->controller( str_repeat( 'a', 40 ) )->manage( $dashboard, 'install-plugin', $this->connect_request( $identifier ), true ), $identifier );
			self::assertIsArray( $captured, $identifier );
			self::assertSame( $identifier, $captured['connect_verified'] ?? null, $identifier );
		}

		foreach ( array( 'my-plugin/a&b.php', 'my-plugin/m%20ain.php', 'my-plugin/a&amp;b.php', 'my-plugin/_bootstrap.php' ) as $identifier ) {
			$GLOBALS['ran_booster_connect_controller']['status'] = 200;
			$this->seed_plugin( $identifier, 'Unsafe Connect Target' );

			$captured_error = null;
			$result         = $this->controller( str_repeat( 'a', 40 ) )->manage( $this->refusing_dashboard( $captured_error ), 'install-plugin', $this->connect_request( $identifier ), true );
			self::assertFalse( $result, $identifier );
			self::assertSame( 400, $GLOBALS['ran_booster_connect_controller']['status'], $identifier );
			self::assertInstanceOf( WP_Error::class, $captured_error, $identifier );
			self::assertSame( 'ran_booster_connect_refused', $captured_error->get_error_code(), $identifier );
			self::assertSame( 'This plugin can\'t be connected. Choose another plugin, or refresh the page.', $captured_error->get_error_message(), $identifier );
		}

		foreach ( array(
			'ran-booster/ran-booster.php',
			'RAN-Booster/ran-booster.php',
			'ran-booster/extra.php',
			'ran-booster-bitbucket/ran-booster-bitbucket.php',
			'RAN-Booster-Bitbucket/ran-booster-bitbucket.php',
			'ran-booster-bitbucket/extra.php',
			'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php',
			'RAN-Booster-WP-Pusher-Migrator/extra.php',
		) as $identifier ) {
			$GLOBALS['ran_booster_connect_controller']['status'] = 200;
			$this->seed_plugin( $identifier, 'Booster Extension', '1.0.0', 'false' );
			self::assertNull( PackageConnectionEligibility::connect_facts( 'plugin', $identifier ), $identifier );

			$captured_error = null;
			$result         = $this->controller( str_repeat( 'a', 40 ) )->manage( $this->refusing_dashboard( $captured_error ), 'install-plugin', $this->connect_request( $identifier ), true );
			self::assertFalse( $result, $identifier );
			self::assertSame( 400, $GLOBALS['ran_booster_connect_controller']['status'], $identifier );
			self::assertInstanceOf( WP_Error::class, $captured_error, $identifier );
			self::assertSame( 'ran_booster_connect_refused', $captured_error->get_error_code(), $identifier );
		}
	}

	public function test_downgrade_blocked_records_the_exact_commit_and_pinned_retry_fails_closed_if_branch_moved(): void {
		$blocked_commit = str_repeat( 'a', 40 );
		$moved_commit   = str_repeat( 'b', 40 );
		$identifier     = 'example/example.php';
		$this->seed_plugin( $identifier, 'Example', '2.0.0' );

		$coordinator = new class( $blocked_commit ) extends DeploymentCoordinator {
			public function __construct( private readonly string $commit ) {
			}

			public function execute_connect( PackageOperation $command, string $identifier, \Closure $ready ): array {
				unset( $command, $identifier, $ready );
				return array(
					'status'         => 'failed',
					'correlation_id' => str_repeat( 'c', 32 ),
					'outcome_code'   => DeploymentOutcome::CODE_DOWNGRADE_BLOCKED,
					'resolved_ref'   => $this->commit,
				);
			}
		};
		$controller  = $this->controller( $blocked_commit, $this->operations_service( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ), $coordinator ) );

		$performed = $controller->perform( $this->createStub( Dashboard::class ), 'install-plugin', $this->perform_input( array( 'connect_verified' => $identifier ) ), array(), static function (): void {} );

		self::assertFalse( $performed );
		self::assertSame( 409, $GLOBALS['ran_booster_connect_controller']['status'] );
		self::assertSame( $blocked_commit, PackagePagePresenter::plugin()->take_connect_older() );
		self::assertNull( PackagePagePresenter::plugin()->take_connect_older() );

		self::assertSame( $blocked_commit, $this->run_manage_retry( $blocked_commit, $blocked_commit )['selected_commit'] ?? null );
		self::assertArrayNotHasKey( 'selected_commit', $this->run_manage_retry( $moved_commit, $blocked_commit ) );
		self::assertArrayNotHasKey( 'selected_commit', $this->run_manage_retry( $blocked_commit, '' ) );
		self::assertArrayNotHasKey( 'selected_commit', $this->run_manage_retry( $blocked_commit, 'not-a-sha' ) );
	}

	public function test_direct_install_refusal_includes_escaped_connect_link_for_unmanaged_plugin_and_theme(): void {
		$this->seed_plugin( 'example/example.php', 'Example <Widget> & Co' );
		$plugins              = $this->createStub( PluginRepository::class );
		$themes               = $this->createStub( ThemeRepository::class );
		$controller           = $this->controller(
			str_repeat( 'a', 40 ),
			$this->operations_service( $plugins, $themes, $this->throwing_coordinator( new DeploymentCheckFailure( DeploymentOutcome::CODE_DEPLOYMENT_DESTINATION_EXISTS, 'Destination already exists.' ) ) ),
			$plugins,
			$themes
		);
		$folder_controller    = $this->controller(
			str_repeat( 'a', 40 ),
			$this->operations_service( $plugins, $themes, $this->throwing_coordinator( DeploymentStorageFailure::folder_managed() ) ),
			$plugins,
			$themes
		);
		$expected_plugin_link = '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create&amp;connect=example%2Fexample.php&amp;provider=gh&amp;repository=owner%2Fexample">Connect Example &lt;Widget&gt; &amp; Co instead</a>';

		$result   = true;
		$captured = $this->perform_capturing_error( $controller, 'install-plugin', $this->perform_input(), $result );
		self::assertFalse( $result );
		self::assertInstanceOf( WP_Error::class, $captured );
		self::assertSame( 'ran_booster_refused_deployment_destination_exists', $captured->get_error_code() );
		self::assertStringContainsString( $expected_plugin_link, $captured->get_error_message() );

		$already_captured = $this->perform_capturing_error( $folder_controller, 'install-plugin', $this->perform_input() );
		self::assertInstanceOf( WP_Error::class, $already_captured );
		self::assertSame( 'ran_booster_refused_package_already_exists', $already_captured->get_error_code() );
		self::assertStringContainsString( self::ALREADY_MANAGED_MESSAGE, $already_captured->get_error_message() );
		self::assertStringContainsString( $expected_plugin_link, $already_captured->get_error_message() );

		// Multisite network admin Connect URL.
		$GLOBALS['ran_booster_package_view_multisite'] = true;
		$multisite_captured                            = $this->perform_capturing_error( $controller, 'install-plugin', $this->perform_input() );
		$GLOBALS['ran_booster_package_view_multisite'] = false;
		self::assertInstanceOf( WP_Error::class, $multisite_captured );
		self::assertStringContainsString( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins-create&amp;connect=example%2Fexample.php', $multisite_captured->get_error_message() );

		// Unmanaged theme refusal links to themes-create.
		$GLOBALS['ran_booster_theme_repository_test_themes'] = array( 'example-theme' => $this->theme_stub( 'Example Theme' ) );
		$theme_captured                                      = $this->perform_capturing_error(
			$controller,
			'install-theme',
			$this->perform_input(
				array(
					'repository'             => 'owner/example-theme',
					'package_slug'           => 'example-theme',
					'provider_repository_id' => 'R_theme',
				)
			)
		);
		self::assertInstanceOf( WP_Error::class, $theme_captured );
		self::assertStringContainsString(
			'<a href="https://example.test/wp-admin/admin.php?page=ran-booster-themes-create&amp;connect=example-theme&amp;provider=gh&amp;repository=owner%2Fexample-theme">Connect Example Theme instead</a>',
			$theme_captured->get_error_message()
		);

		// Listed Booster extension destination collision omits Connect link.
		$this->seed_plugin( 'ran-booster-bitbucket/ran-booster-bitbucket.php', 'RAN Booster for Bitbucket Cloud', '0.1.0-beta.24', 'false' );
		$extension_captured = $this->perform_capturing_error(
			$controller,
			'install-plugin',
			$this->perform_input(
				array(
					'repository'             => 'RocketsAreNostalgic/ran-booster-bitbucket',
					'package_slug'           => 'ran-booster-bitbucket',
					'provider_repository_id' => '1312284489',
				)
			)
		);
		self::assertInstanceOf( WP_Error::class, $extension_captured );
		self::assertStringNotContainsString( 'connect=ran-booster-bitbucket', $extension_captured->get_error_message() );
		self::assertStringNotContainsString( 'Connect RAN Booster for Bitbucket Cloud instead', $extension_captured->get_error_message() );

		// Update URI mismatch omits Connect link.
		$mismatch_captured = $this->perform_capturing_error(
			$folder_controller,
			'install-plugin',
			$this->perform_input(
				array(
					'repository'             => 'other/example',
					'provider_repository_id' => 'R_other',
				)
			)
		);
		self::assertInstanceOf( WP_Error::class, $mismatch_captured );
		self::assertSame( self::ALREADY_MANAGED_MESSAGE, $mismatch_captured->get_error_message() );

		// Missing install or update capability omits Connect link.
		foreach ( array( 'install_plugins', 'update_plugins' ) as $missing_capability ) {
			$GLOBALS['ran_booster_connect_controller']['capabilities']['install_plugins']     = true;
			$GLOBALS['ran_booster_connect_controller']['capabilities']['update_plugins']      = true;
			$GLOBALS['ran_booster_connect_controller']['capabilities'][ $missing_capability ] = false;
			$no_cap_captured = $this->perform_capturing_error( $folder_controller, 'install-plugin', $this->perform_input() );
			self::assertInstanceOf( WP_Error::class, $no_cap_captured, $missing_capability );
			self::assertSame( self::ALREADY_MANAGED_MESSAGE, $no_cap_captured->get_error_message(), $missing_capability );
		}
	}

	public function test_direct_install_refusal_omits_connect_link_when_managed_folder_has_renamed_main_file_or_theme_dirs_collide(): void {
		$coordinator = $this->throwing_coordinator( DeploymentStorageFailure::folder_managed() );

		$this->seed_plugin( 'example/new-main.php', 'Renamed Example' );
		$wpdb                     = new InMemoryWpdb();
		$wpdb->handle_get_results = static fn (): array => array(
			(object) array(
				'package'      => 'example/old-main.php',
				'package_type' => 1,
			),
		);
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test process supplies an InMemoryWpdb double for persisted-row folder checks.
		$GLOBALS['wpdb']    = $wpdb;
		$real_plugins       = new PluginRepository(
			new class() extends Database {
				public function ensure_ready(): void {
				}
			}
		);
		$unmanaged_themes   = $this->createStub( ThemeRepository::class );
		$renamed_controller = $this->controller( str_repeat( 'a', 40 ), $this->operations_service( $real_plugins, $unmanaged_themes, $coordinator ), $real_plugins, $unmanaged_themes );
		$renamed_captured   = $this->perform_capturing_error( $renamed_controller, 'install-plugin', $this->perform_input() );
		self::assertInstanceOf( WP_Error::class, $renamed_captured );
		self::assertSame( self::ALREADY_MANAGED_MESSAGE, $renamed_captured->get_error_message() );

		$colliding_themes                                       = array(
			'example-theme' => $this->theme_stub( 'Example Theme Lower' ),
			'Example-Theme' => $this->theme_stub( 'Example Theme Upper' ),
		);
		$GLOBALS['ran_booster_theme_repository_test_installed'] = $colliding_themes;
		$GLOBALS['ran_booster_theme_repository_test_themes']    = $colliding_themes;
		$unmanaged_plugins                                      = $this->createStub( PluginRepository::class );
		$theme_controller                                       = $this->controller( str_repeat( 'a', 40 ), $this->operations_service( $unmanaged_plugins, $unmanaged_themes, $coordinator ), $unmanaged_plugins, $unmanaged_themes );
		$colliding_theme_captured                               = $this->perform_capturing_error(
			$theme_controller,
			'install-theme',
			$this->perform_input(
				array(
					'repository'             => 'owner/example-theme',
					'package_slug'           => 'example-theme',
					'provider_repository_id' => 'R_theme',
				)
			)
		);
		self::assertInstanceOf( WP_Error::class, $colliding_theme_captured );
		self::assertSame( self::ALREADY_MANAGED_MESSAGE, $colliding_theme_captured->get_error_message() );
	}

	public function test_wordpress_org_branch_connect_enforces_source_gate_cache_refresh_transient_drift_and_main_file_match(): void {
		$plugin_id = 'akismet/akismet.php';
		$theme_id  = 'twentytwentyfive';
		$wporg_p   = (object) array(
			'id'          => 'w.org/plugins/akismet',
			'plugin'      => $plugin_id,
			'new_version' => '5.4',
			'url'         => 'https://wordpress.org/plugins/akismet/',
			'package'     => 'https://downloads.wordpress.org/plugin/akismet.5.4.zip',
		);
		$wporg_t   = array(
			'theme'       => $theme_id,
			'new_version' => '1.1',
			'url'         => 'https://wordpress.org/themes/twentytwentyfive/',
			'package'     => '',
		);

		$this->seed_plugin( $plugin_id, 'Akismet', '5.0', '' );
		$GLOBALS['ran_booster_connect_controller']['plugin_transient'] = $this->update_transient( array( $plugin_id => '5.0' ), array( $plugin_id => $wporg_p ) );
		$GLOBALS['ran_booster_connect_controller']['theme_transient']  = $this->update_transient( array( $theme_id => '1.1' ), array(), array( $theme_id => $wporg_t ) );
		$GLOBALS['ran_booster_theme_repository_test_themes']           = array( $theme_id => $this->theme_stub( 'Twenty Twenty-Five', '1.1', '' ) );

		// 1. Allowed branch sources admit both WordPress.org plugin and theme and refresh DB option caches.
		foreach ( array(
			array( 'install-plugin', $plugin_id, '_site_transient_update_plugins' ),
			array( 'install-theme', $theme_id, '_site_transient_update_themes' ),
		) as [ $action, $id, $option_key ] ) {
			$GLOBALS['ran_booster_connect_controller']['cache_deletes'] = array();
			$captured  = null;
			$dashboard = $this->capturing_dashboard( $action, $captured );
			self::assertSame( 'https://example.test/redirect', $this->controller( str_repeat( 'a', 40 ) )->manage( $dashboard, $action, $this->connect_request( $id ), true ), $action );
			self::assertSame( $id, $captured['connect_verified'] ?? null, $action );
			self::assertSame( array( array( 'options', $option_key ), array( 'options', 'alloptions' ), array( 'options', 'notoptions' ) ), $GLOBALS['ran_booster_connect_controller']['cache_deletes'], $action );
		}

		// 2. Capture connect_ready() for theme and plugin: cache refresh, external object cache + filters, rival drift, paused gate.
		$ready_closure = null;
		$coordinator   = new class( $ready_closure ) extends DeploymentCoordinator {
			/** @param (\Closure(Package): bool)|null $captured */
			public function __construct( private ?\Closure &$captured ) {
			}

			public function execute_connect( PackageOperation $command, string $identifier, \Closure $ready ): array {
				unset( $command, $identifier );
				$this->captured = $ready;
				return array(
					'status'         => 'failed',
					'correlation_id' => str_repeat( 'c', 32 ),
					'outcome_code'   => DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED,
				);
			}
		};
		$controller    = $this->controller( str_repeat( 'a', 40 ), $this->operations_service( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ), $coordinator ) );

		$controller->perform(
			$this->createStub( Dashboard::class ),
			'install-theme',
			$this->perform_input(
				array(
					'package_slug'     => $theme_id,
					'connect_verified' => $theme_id,
				)
			),
			array(),
			static function (): void {}
		);
		self::assertInstanceOf( \Closure::class, $ready_closure );
		$theme_pkg = $this->createConfiguredStub( Theme::class, array( 'get_identifier' => $theme_id ) );
		$GLOBALS['ran_booster_connect_controller']['cache_deletes'] = array();
		self::assertTrue( $ready_closure( $theme_pkg ) );
		self::assertSame( array( array( 'options', '_site_transient_update_themes' ), array( 'options', 'alloptions' ), array( 'options', 'notoptions' ) ), $GLOBALS['ran_booster_connect_controller']['cache_deletes'] );

		$GLOBALS['ran_booster_connect_controller']['cache_deletes']    = array();
		$GLOBALS['ran_booster_connect_controller']['cache_gets']       = array();
		$GLOBALS['ran_booster_connect_controller']['ext_object_cache'] = true;
		self::assertTrue( $ready_closure( $theme_pkg ) );
		self::assertSame( array(), $GLOBALS['ran_booster_connect_controller']['cache_deletes'] );
		self::assertSame( array( array( 'site-transient', 'update_themes', true ) ), $GLOBALS['ran_booster_connect_controller']['cache_gets'] );

		$rival_theme = $this->update_transient( array( $theme_id => '1.1' ), array( $theme_id => array( 'url' => 'https://vendor.example/t/' ) ) );
		$GLOBALS['ran_booster_connect_controller']['ext_cache_value'] = $rival_theme;
		$GLOBALS['ran_booster_connect_controller']['cache_gets']      = array();
		self::assertFalse( $ready_closure( $theme_pkg ) );
		self::assertSame( array( array( 'site-transient', 'update_themes', true ) ), $GLOBALS['ran_booster_connect_controller']['cache_gets'] );

		$valid_theme                               = $GLOBALS['ran_booster_connect_controller']['theme_transient'];
		$GLOBALS['ran_booster_admin_view_filters'] = array( 'site_transient_update_themes' => array( static fn (): object => $valid_theme ) );
		self::assertTrue( $ready_closure( $theme_pkg ) );

		$GLOBALS['ran_booster_connect_controller']['cache_gets'] = array();
		$GLOBALS['ran_booster_admin_view_filters']               = array( 'pre_site_transient_update_themes' => array( static fn (): object => $rival_theme ) );
		self::assertFalse( $ready_closure( $theme_pkg ) );
		self::assertSame( array(), $GLOBALS['ran_booster_connect_controller']['cache_gets'] );
		self::assertSame( array(), $GLOBALS['ran_booster_connect_controller']['cache_deletes'] );

		unset( $GLOBALS['ran_booster_connect_controller']['ext_cache_value'], $GLOBALS['ran_booster_admin_view_filters'] );
		$GLOBALS['ran_booster_connect_controller']['ext_object_cache'] = false;

		$controller->perform(
			$this->createStub( Dashboard::class ),
			'install-plugin',
			$this->perform_input(
				array(
					'package_slug'     => 'akismet',
					'connect_verified' => $plugin_id,
				)
			),
			array(),
			static function (): void {}
		);
		self::assertInstanceOf( \Closure::class, $ready_closure );
		$plugin_pkg = $this->createConfiguredStub( Plugin::class, array( 'get_identifier' => $plugin_id ) );
		$GLOBALS['ran_booster_connect_controller']['cache_deletes'] = array();
		$GLOBALS['ran_booster_package_view_multisite']              = true;
		self::assertTrue( $ready_closure( $plugin_pkg ) );
		self::assertSame( array( array( 'site-options', '1:_site_transient_update_plugins' ), array( 'site-options', '1:notoptions' ) ), $GLOBALS['ran_booster_connect_controller']['cache_deletes'] );
		$GLOBALS['ran_booster_package_view_multisite'] = false;

		// Rival transient drift under lock refuses connect_ready().
		$GLOBALS['ran_booster_connect_controller']['plugin_transient']->response[ $plugin_id ] = (object) array(
			'id'      => 'w.org/plugins/akismet',
			'url'     => 'https://wordpress.org/plugins/akismet/',
			'package' => 'https://vendor.example/akismet-pro.zip',
		);
		self::assertFalse( $ready_closure( $plugin_pkg ) );

		// Restored transient + paused PackageSourceGate refuses both connect_ready() and admit_connect().
		$GLOBALS['ran_booster_connect_controller']['plugin_transient']->response[ $plugin_id ] = $wporg_p;
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
		self::assertFalse( $ready_closure( $plugin_pkg ) );
		$paused_error = null;
		self::assertFalse( $this->controller( str_repeat( 'a', 40 ) )->manage( $this->refusing_dashboard( $paused_error ), 'install-plugin', $this->connect_request( $plugin_id ), true ) );
		self::assertSame( 400, $GLOBALS['ran_booster_connect_controller']['status'] );
		self::assertInstanceOf( WP_Error::class, $paused_error );
		self::assertSame( 'ran_booster_connect_refused', $paused_error->get_error_code() );

		// 3. Main-file mismatch on WordPress.org branch connect is rejected by ArchiveValidator.
		$zip_path = $this->make_temp_dir( 'ran-wporg-connect-' ) . '/plugin.zip';
		$zip      = new ZipArchive();
		self::assertTrue( true === $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		$zip->addFromString( 'owner-akismet-abc1234/wrong-main.php', "<?php\n/**\n * Plugin Name: Akismet\n * Version: 5.5\n */\n" );
		$zip->close();
		$failure = self::assert_throws(
			BranchFailure::class,
			static fn () => ( new ArchiveValidator() )->validate( $zip_path, new BranchTarget( 'plugin', 'akismet', 'update', null, $plugin_id ), 10 * 1024 * 1024, 50 * 1024 * 1024, '6.5', '8.3' ),
			'ArchiveValidator must reject a mismatched main file.'
		);
		$reason  = null !== $failure->reason ? $failure->reason->value : '';
		self::assertSame( DeploymentOutcome::CODE_PACKAGE_IDENTITY_MISMATCH, BranchArchiveTransfer::REASON_OUTCOMES[ $reason ] ?? null );
	}

	private function reset_controller_globals(): void {
		$GLOBALS['ran_booster_connect_controller'] = array(
			'status'       => 200,
			'capabilities' => array(
				'install_plugins' => true,
				'install_themes'  => true,
				'update_plugins'  => true,
				'update_themes'   => true,
				'manage_options'  => true,
			),
			'plugins'      => array(),
			'checked'      => array(),
		);
	}

	private function seed_plugin(
		string $identifier,
		string $name = 'Connect Target',
		string $version = '1.0.0',
		string $update_uri = 'https://example.test/owner/example'
	): void {
		$GLOBALS['ran_booster_connect_controller']['plugins'] = array(
			$identifier => array(
				'Name'      => $name,
				'Version'   => $version,
				'UpdateURI' => $update_uri,
			),
		);
		$GLOBALS['ran_booster_connect_controller']['checked'] = array( $identifier => $version );
	}

	private function theme_stub(
		string $name,
		string $version = '1.0.0',
		string $update_uri = 'https://example.test/owner/example-theme'
	): object {
		return new class( $name, $version, $update_uri ) {
			public function __construct(
				private readonly string $name,
				private readonly string $version,
				private readonly string $update_uri
			) {
			}

			public function exists(): bool {
				return true;
			}

			public function errors(): false {
				return false;
			}

			public function get( string $header ): string {
				return match ( $header ) {
					'Name'      => $this->name,
					'UpdateURI' => $this->update_uri,
					'Version'   => $this->version,
					default     => '',
				};
			}
		};
	}

	/**
	 * @param array<string, string> $checked
	 * @param array<string, mixed>  $response
	 * @param array<string, mixed>  $no_update
	 */
	private function update_transient( array $checked, array $response = array(), array $no_update = array() ): object {
		return (object) array(
			'last_checked' => 1700000000,
			'checked'      => $checked,
			'response'     => $response,
			'no_update'    => $no_update,
		);
	}

	/**
	 * @param array<string, string> $overrides
	 * @return array<string, string>
	 */
	private function connect_request( string $connect = '', array $overrides = array() ): array {
		$request = array(
			'provider'          => 'gh',
			'repository'        => 'owner/example',
			'branch'            => 'main',
			'deployment_policy' => 'manual',
		);
		if ( '' !== $connect ) {
			$request['connect']         = $connect;
			$request['confirm_replace'] = '1';
		}

		return array_merge( $request, $overrides );
	}

	/**
	 * @param array<string, string> $overrides
	 * @return array<string, string>
	 */
	private function perform_input( array $overrides = array() ): array {
		return array_merge(
			array(
				'provider'                            => 'gh',
				'repository'                          => 'owner/example',
				'branch'                              => 'main',
				'package_slug'                        => 'example',
				'provider_repository_id'              => 'R_example',
				'provider_repository_identity_source' => 'resolved',
				'deployment_policy'                   => 'manual',
			),
			$overrides
		);
	}

	private function capturing_dashboard( string $action, mixed &$captured, bool $expect_call = true ): Dashboard {
		$dashboard = $this->createMock( Dashboard::class );
		if ( $expect_call ) {
			$dashboard->expects( self::never() )->method( 'add_message' );
		}
		$dashboard->expects( $expect_call ? self::once() : self::never() )
			->method( 'post_package_operation' )
			->with(
				$action,
				self::callback(
					static function ( array $resolved ) use ( &$captured ): bool {
						$captured = $resolved;
						return true;
					}
				)
			)
			->willReturn( 'https://example.test/redirect' );

		return $dashboard;
	}

	private function refusing_dashboard( mixed &$captured_error ): Dashboard {
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'post_package_operation' );
		$dashboard->expects( self::once() )
			->method( 'add_message' )
			->with(
				self::callback(
					static function ( mixed $message ) use ( &$captured_error ): bool {
						$captured_error = $message;
						return $message instanceof WP_Error;
					}
				)
			);

		return $dashboard;
	}

	/**
	 * @param array<string, string> $input
	 * @param-out bool|string       $performed
	 */
	private function perform_capturing_error(
		PackageAdminController $controller,
		string $action,
		array $input,
		bool|string &$performed = false
	): mixed {
		$captured  = null;
		$performed = $controller->perform(
			$this->createStub( Dashboard::class ),
			$action,
			$input,
			array(),
			static function ( mixed $message ) use ( &$captured ): void {
				$captured = $message;
			}
		);

		return $captured;
	}

	private function throwing_coordinator( Throwable $failure ): DeploymentCoordinator {
		return new class( $failure ) extends DeploymentCoordinator {
			public function __construct( private readonly Throwable $failure ) {
			}

			public function execute_manual( PackageOperation $command ): array {
				unset( $command );
				throw $this->failure;
			}
		};
	}

	private function operations_service(
		PluginRepository $plugins,
		ThemeRepository $themes,
		DeploymentCoordinator $coordinator
	): PackageOperationService {
		$lock = $this->createStub( WordPressUpdaterLock::class );
		return new PackageOperationService(
			$plugins,
			$themes,
			$coordinator,
			new PackageRemovalService( $plugins, $themes, $this->createStub( PackageRemovalGateway::class ), null, $lock ),
			$lock
		);
	}

	/** @return array<string, mixed> */
	private function run_manage_retry( string $current_head, string $submitted_commit ): array {
		$captured  = null;
		$dashboard = $this->capturing_dashboard( 'install-plugin', $captured );
		$result    = $this->controller( $current_head )->manage(
			$dashboard,
			'install-plugin',
			$this->connect_request(
				'example/example.php',
				array(
					'confirm_older'        => '1',
					'connect_older_commit' => $submitted_commit,
				)
			),
			true
		);

		self::assertSame( 'https://example.test/redirect', $result );
		self::assertIsArray( $captured );

		return $captured;
	}

	private function controller(
		string $head_commit,
		?PackageOperationService $operations = null,
		?PluginRepository $plugins = null,
		?ThemeRepository $themes = null
	): PackageAdminController {
		$provider  = new StubRepositoryProvider(
			new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://example.test/', 'Owner' ),
			resolve_repository: static fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => new RepositoryDescriptor(
				ProviderCode::parse( 'gh' ),
				$request->locator,
				'example',
				'R_example',
				false,
				'main',
				$request->credential_id
			),
			prepare_archive: new ExternalFixturePreparedArchive( 'https://example.test/archive.zip', $head_commit )
		);
		$providers = new ProviderRegistry( array( $provider ) );

		return new PackageAdminController(
			operations: $operations,
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: $plugins,
			themes: $themes,
			providers: $providers
		);
	}

	public function test_build_connect_branch_dialog_htmx_response_renders_working_copy_replace_and_refusals(): void {
		$this->seed_plugin( 'widget/widget.php', 'Widget <Pro>' );
		$controller = $this->controller( str_repeat( 'a', 40 ) );

		// 1. Replace mode renders mist dialog, disabled confirm button, consent checkbox, escaped title, and double-encoded literal entities.
		$replace = $controller->build_connect_branch_dialog_htmx_response(
			'install-plugin',
			$this->connect_request(
				'widget/widget.php',
				array(
					'branch'       => 'feature/a&amp;b',
					'subdirectory' => 'packages/a&amp;b',
				)
			)
		);
		self::assertSame( 200, $replace['status'] );
		self::assertStringContainsString( 'data-ran-booster-dialog-tone="mist"', $replace['html'] );
		self::assertStringContainsString( 'id="ran-booster-connect-branch-form"', $replace['html'] );
		self::assertStringContainsString( 'data-ran-booster-suppresses-leave-guard', $replace['html'] );
		self::assertStringContainsString( 'data-ran-booster-connect-branch-consent="replace"', $replace['html'] );
		self::assertStringContainsString( 'data-ran-booster-connect-branch-confirm', $replace['html'] );
		self::assertStringContainsString( 'name="ran_booster[branch]" value="feature/a&amp;amp;b"', $replace['html'] );
		self::assertStringContainsString( 'name="ran_booster[subdirectory]" value="packages/a&amp;amp;b"', $replace['html'] );
		self::assertStringContainsString( ' disabled>', $replace['html'] );
		self::assertStringNotContainsString( 'Widget <Pro>', $replace['html'] );

		// 2. Working copy renders sage dialog, disabled deployment policy, no consent checkbox, and enabled submit.
		$this->track_temp_path( WP_PLUGIN_DIR );
		self::make_dir( rtrim( WP_PLUGIN_DIR, '/\\' ) . '/wc-plugin/.git' );
		$this->seed_plugin( 'wc-plugin/wc-plugin.php', 'WC Plugin' );
		$working = $controller->build_connect_branch_dialog_htmx_response(
			'install-plugin',
			$this->connect_request( 'wc-plugin/wc-plugin.php' )
		);
		self::assertSame( 200, $working['status'] );
		self::assertStringContainsString( 'data-ran-booster-dialog-tone="sage"', $working['html'] );
		self::assertStringContainsString( 'name="ran_booster[deployment_policy]" value="disabled"', $working['html'] );
		self::assertStringNotContainsString( 'data-ran-booster-connect-branch-consent', $working['html'] );
		self::assertStringNotContainsString( ' disabled>', $working['html'] );

		// 3. Ineligible or Update URI mismatch fails closed with HTTP 400 retargeted to #ran-booster-package-mutation-error.
		$refused = $controller->build_connect_branch_dialog_htmx_response(
			'install-plugin',
			$this->connect_request( 'ran-booster/ran-booster.php' )
		);
		self::assertSame( 400, $refused['status'] );
		self::assertSame(
			array(
				'HX-Retarget' => '#ran-booster-package-mutation-error',
				'HX-Reswap'   => 'outerHTML',
				'HX-Reselect' => '#ran-booster-package-mutation-error',
			),
			$refused['headers']
		);
		self::assertStringContainsString( 'id="ran-booster-package-mutation-error"', $refused['html'] );
	}
}
