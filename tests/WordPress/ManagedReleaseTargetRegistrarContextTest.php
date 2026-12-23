<?php
/**
 * Request-context, deferred registration, and post-self-update guard tests for ManagedReleaseTargetRegistrar.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Booster;
use RAN\BoosterServiceProvider;
use RAN\Dashboard;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentPolicy;
use RAN\Internal\CoreContainer;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\Troubleshooting\InstallationFacts;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class ManagedReleaseTargetRegistrarContextTest extends TestCase {

	/** @return iterable<string, array{int}> */
	public static function target_scale_provider(): iterable {
		yield 'zero targets' => array( 0 );
		yield 'one target' => array( 1 );
		yield 'ten targets' => array( 10 );
	}

	/** @return iterable<string, array{string}> */
	public static function update_capable_context_provider(): iterable {
		yield 'admin' => array( 'admin' );
		yield 'cron function' => array( 'cron_function' );
		yield 'cron constant' => array( 'cron_constant' );
		yield 'ajax function' => array( 'ajax_function' );
		yield 'ajax constant' => array( 'ajax_constant' );
		yield 'wp-cli' => array( 'wp_cli' );
		yield 'xmlrpc' => array( 'xmlrpc' );
		yield 'rest constant' => array( 'rest_constant' );
		yield 'alternate cron' => array( 'alternate_cron' );
	}

	#[DataProvider( 'target_scale_provider' )]
	public function test_public_frontend_skips_target_registration_db_reads_and_keeps_mutation_fences( int $target_count ): void {
		$this->load_runtime_shims( is_admin: false, doing_cron: false, doing_ajax: false );

		$harness = $this->build_harness( $target_count );
		$harness['registrar']->register();

		self::assertSame( 0, $harness['counts']['plugin_list'], 'Front-end request must not list release plugins.' );
		self::assertSame( 0, $harness['counts']['theme_list'], 'Front-end request must not list release themes.' );
		self::assertSame( 0, $harness['counts']['guard_queries'], 'Front-end request must not query repository exclusivity.' );
		self::assertSame( 0, $harness['counts']['config_reads'], 'Front-end request must not read release configurations.' );
		self::assertSame( 0, $harness['counts']['created_targets'], 'Front-end request must not register native targets.' );

		$hooks = array_column( $GLOBALS['ran_booster_runtime_actions'], 'hook' );
		self::assertContains( 'upgrader_pre_download', $hooks );
		self::assertContains( 'upgrader_pre_install', $hooks );
		self::assertContains( 'upgrader_process_complete', $hooks );
		self::assertContains( 'site_transient_update_plugins', $hooks );
		self::assertContains( 'site_transient_update_themes', $hooks );
		self::assertContains( 'rest_pre_dispatch', $hooks );
		self::assertContains( 'rest_api_init', $hooks );
		self::assertNotContains( 'ran_wp_release_updater_check_started_v1', $hooks );
		self::assertNotContains( 'ran_wp_release_updater_check_completed_v1', $hooks );

		// Unmanaged packages still pass through mutation fences untouched.
		$unmanaged_extra = array(
			'action' => 'update',
			'type'   => 'plugin',
			'plugin' => 'unmanaged/unmanaged.php',
		);
		self::assertFalse( $harness['registrar']->authorize_native_download( false, 'unmanaged.zip', new \stdClass(), $unmanaged_extra ) );
		self::assertTrue( $harness['registrar']->fence_native_mutation( true, $unmanaged_extra ) );

		// Core self single-target bulk update passes through the registrar without triggering managed target registration.
		$core_bulk = $harness['registrar']->authorize_native_download(
			false,
			'ran-booster.zip',
			(object) array(
				'bulk'           => true,
				'update_count'   => 1,
				'update_current' => 1,
			),
			array(
				'action' => 'update',
				'type'   => 'plugin',
				'plugin' => 'ran-booster/ran-booster.php',
			)
		);
		self::assertFalse( $core_bulk );

		// Any managed release target fails closed on download and pre-install if an upgrader runs unexpectedly.
		if ( 0 < $target_count ) {
			$managed_extra = array(
				'action' => 'update',
				'type'   => 'plugin',
				'plugin' => 'plugin-1/plugin-1.php',
			);
			$download      = $harness['registrar']->authorize_native_download( false, 'managed.zip', new \stdClass(), $managed_extra );
			$install       = $harness['registrar']->fence_native_mutation( true, $managed_extra );
			self::assertInstanceOf( \WP_Error::class, $download );
			self::assertSame( 'ran_booster_native_update_authority_changed', $download->get_error_code() );
			self::assertInstanceOf( \WP_Error::class, $install );
			self::assertSame( 'ran_booster_native_update_authority_changed', $install->get_error_code() );
		}
	}

	public function test_public_frontend_transient_read_lazily_registers_targets_once_and_suppresses_branch_and_unauthorized_offers(): void {
		$this->load_runtime_shims( is_admin: false, doing_cron: false, doing_ajax: false );

		$updater_filter_runs = array(
			'registered'  => 0,
			'plugin_runs' => 0,
			'theme_runs'  => 0,
		);
		$harness             = $this->build_harness(
			2,
			include_branch_packages: true,
			include_unauthorized_release: true,
			on_target_created: static function () use ( &$updater_filter_runs ): void {
				if ( 0 !== $updater_filter_runs['registered'] ) {
					return;
				}
				$updater_filter_runs['registered'] = 1;
				add_filter(
					'site_transient_update_plugins',
					static function ( mixed $transient ) use ( &$updater_filter_runs ): mixed {
						++$updater_filter_runs['plugin_runs'];
						if ( is_object( $transient ) && isset( $transient->response ) && is_array( $transient->response ) ) {
							unset( $transient->response['updater-blocked/updater-blocked.php'] );
						}

						return $transient;
					},
					10
				);
				add_filter(
					'site_transient_update_themes',
					static function ( mixed $transient ) use ( &$updater_filter_runs ): mixed {
						++$updater_filter_runs['theme_runs'];
						if ( is_object( $transient ) && isset( $transient->response ) && is_array( $transient->response ) ) {
							unset( $transient->response['updater-blocked-theme'] );
						}

						return $transient;
					},
					10
				);
			}
		);
		$harness['registrar']->register();

		// Zero DB reads or target registrations before any transient is read.
		self::assertSame( 0, $harness['counts']['plugin_list'] );
		self::assertSame( 0, $harness['counts']['theme_list'] );
		self::assertSame( 0, $harness['counts']['guard_queries'] );
		self::assertSame( 0, $harness['counts']['config_reads'] );
		self::assertSame( 0, $harness['counts']['created_targets'] );

		// Lazy registration must run before priority 10 so NativePackageUpdater::filter_cached_update() executes on read 1.
		$plugin_register = $this->hook_entry( 'site_transient_update_plugins', PHP_INT_MIN );
		$theme_register  = $this->hook_entry( 'site_transient_update_themes', PHP_INT_MIN );
		$this->hook_entry( 'site_transient_update_plugins', PHP_INT_MAX );
		$this->hook_entry( 'site_transient_update_themes', PHP_INT_MAX );
		self::assertLessThan( 10, $plugin_register['priority'] );
		self::assertLessThan( 10, $theme_register['priority'] );

		$plugin_transient = (object) array(
			'response' => array(
				'branch-plugin/branch-plugin.php'     => (object) array( 'plugin' => 'branch-plugin/branch-plugin.php' ),
				'plugin-1/plugin-1.php'               => (object) array( 'plugin' => 'plugin-1/plugin-1.php' ),
				'updater-blocked/updater-blocked.php' => (object) array( 'plugin' => 'updater-blocked/updater-blocked.php' ),
				'unauthorized-release/unauthorized-release.php' => (object) array( 'plugin' => 'unauthorized-release/unauthorized-release.php' ),
				'unrelated/unrelated.php'             => (object) array( 'plugin' => 'unrelated/unrelated.php' ),
			),
		);
		$filtered_plugins = $this->apply_filters_in_priority_order( 'site_transient_update_plugins', $plugin_transient );

		self::assertSame( $plugin_transient, $filtered_plugins );
		self::assertSame( 1, $updater_filter_runs['plugin_runs'], 'Priority-10 updater offer filter must execute on the first transient read.' );
		self::assertArrayNotHasKey( 'updater-blocked/updater-blocked.php', $filtered_plugins->response, 'Priority-10 updater offer filter must strip blocked offers on read 1.' );
		self::assertArrayNotHasKey( 'branch-plugin/branch-plugin.php', $filtered_plugins->response, 'Foreign offer for a branch-sourced plugin must be suppressed.' );
		self::assertArrayNotHasKey( 'unauthorized-release/unauthorized-release.php', $filtered_plugins->response, 'Unauthorized release offer must be suppressed.' );
		self::assertArrayHasKey( 'plugin-1/plugin-1.php', $filtered_plugins->response, 'Valid active release offer must be preserved.' );
		self::assertArrayHasKey( 'unrelated/unrelated.php', $filtered_plugins->response, 'Unrelated WordPress.org offer must be preserved.' );

		self::assertSame( 1, $harness['counts']['plugin_list'] );
		self::assertSame( 1, $harness['counts']['theme_list'] );
		self::assertSame( 2, $harness['counts']['created_targets'] );
		$hooks = array_column( $GLOBALS['ran_booster_runtime_actions'], 'hook' );
		self::assertContains( 'ran_wp_release_updater_check_started_v1', $hooks );
		self::assertContains( 'ran_wp_release_updater_check_completed_v1', $hooks );

		// Repeat plugin transient read and theme transient read must not re-run target registration.
		$this->apply_filters_in_priority_order( 'site_transient_update_plugins', $plugin_transient );
		self::assertSame( 2, $updater_filter_runs['plugin_runs'] );

		$theme_transient = (object) array(
			'response' => array(
				'branch-theme'          => array( 'theme' => 'branch-theme' ),
				'theme-2'               => array( 'theme' => 'theme-2' ),
				'updater-blocked-theme' => array( 'theme' => 'updater-blocked-theme' ),
				'unrelated-theme'       => array( 'theme' => 'unrelated-theme' ),
			),
		);
		$filtered_themes = $this->apply_filters_in_priority_order( 'site_transient_update_themes', $theme_transient );

		self::assertSame( $theme_transient, $filtered_themes );
		self::assertSame( 1, $updater_filter_runs['theme_runs'], 'Priority-10 theme updater filter must execute on the first theme read.' );
		self::assertArrayNotHasKey( 'updater-blocked-theme', $filtered_themes->response );
		self::assertArrayNotHasKey( 'branch-theme', $filtered_themes->response, 'Foreign offer for a branch-sourced theme must be suppressed.' );
		self::assertArrayHasKey( 'theme-2', $filtered_themes->response, 'Valid active release theme offer must be preserved.' );
		self::assertArrayHasKey( 'unrelated-theme', $filtered_themes->response, 'Unrelated theme offer must be preserved.' );
		self::assertSame( 1, $harness['counts']['plugin_list'] );
		self::assertSame( 1, $harness['counts']['theme_list'] );
		self::assertSame( 2, $harness['counts']['created_targets'] );
	}

	public function test_deferred_rest_pre_dispatch_recovers_after_early_rest_api_init_without_rest_request(): void {
		$this->load_runtime_shims( is_admin: false, doing_cron: false, doing_ajax: false );

		$harness = $this->build_harness( 4 );
		$harness['registrar']->register();

		$rest_init     = $this->hook_entry( 'rest_api_init', 1 );
		$rest_dispatch = $this->hook_entry( 'rest_pre_dispatch', PHP_INT_MIN );
		self::assertSame( 0, $rest_init['acceptedArgs'] );

		// Early rest_api_init (e.g. a plugin calling rest_get_server() during init) stays zero-query.
		$rest_init['callback']();
		$sentinel = new \stdClass();
		self::assertSame( $sentinel, $rest_dispatch['callback']( $sentinel ) );
		self::assertSame( 0, $harness['counts']['plugin_list'] );
		self::assertSame( 0, $harness['counts']['theme_list'] );
		self::assertSame( 0, $harness['counts']['guard_queries'] );
		self::assertSame( 0, $harness['counts']['config_reads'] );
		self::assertSame( 0, $harness['counts']['created_targets'] );

		// Once WordPress defines REST_REQUEST during rest_api_loaded(), rest_pre_dispatch registers all targets once.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress's own REST request constant.
		define( 'REST_REQUEST', true );
		self::assertSame( $sentinel, $rest_dispatch['callback']( $sentinel ) );
		self::assertSame( 1, $harness['counts']['plugin_list'] );
		self::assertSame( 1, $harness['counts']['theme_list'] );
		self::assertSame( 4, $harness['counts']['guard_queries'] );
		self::assertSame( 4, $harness['counts']['config_reads'] );
		self::assertSame( 4, $harness['counts']['created_targets'] );

		$hooks = array_column( $GLOBALS['ran_booster_runtime_actions'], 'hook' );
		self::assertContains( 'ran_wp_release_updater_check_started_v1', $hooks );
		self::assertContains( 'ran_wp_release_updater_check_completed_v1', $hooks );

		// Repeat invocations remain idempotent.
		self::assertSame( $sentinel, $rest_dispatch['callback']( $sentinel ) );
		$rest_init['callback']();
		self::assertSame( 1, $harness['counts']['plugin_list'] );
		self::assertSame( 4, $harness['counts']['created_targets'] );
	}

	public function test_deferred_rest_api_init_registers_targets_once_when_rest_request_is_defined(): void {
		$this->load_runtime_shims( is_admin: false, doing_cron: false, doing_ajax: false );

		$harness = $this->build_harness( 4 );
		$harness['registrar']->register();

		$rest_init     = $this->hook_entry( 'rest_api_init', 1 );
		$rest_dispatch = $this->hook_entry( 'rest_pre_dispatch', PHP_INT_MIN );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress's own REST request constant.
		define( 'REST_REQUEST', true );
		$rest_init['callback']();
		self::assertSame( 1, $harness['counts']['plugin_list'] );
		self::assertSame( 1, $harness['counts']['theme_list'] );
		self::assertSame( 4, $harness['counts']['created_targets'] );

		$sentinel = new \stdClass();
		self::assertSame( $sentinel, $rest_dispatch['callback']( $sentinel ) );
		self::assertSame( 1, $harness['counts']['plugin_list'] );
		self::assertSame( 4, $harness['counts']['created_targets'] );
	}

	#[DataProvider( 'update_capable_context_provider' )]
	public function test_update_capable_request_contexts_register_all_eligible_targets( string $context ): void {
		$is_admin       = 'admin' === $context;
		$doing_cron     = 'cron_function' === $context;
		$doing_ajax     = 'ajax_function' === $context;
		$define_cron_fn = 'cron_constant' !== $context;
		$define_ajax_fn = 'ajax_constant' !== $context;
		$this->load_runtime_shims(
			is_admin: $is_admin,
			doing_cron: $doing_cron,
			doing_ajax: $doing_ajax,
			define_cron_function: $define_cron_fn,
			define_ajax_function: $define_ajax_fn
		);

		match ( $context ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress's own cron request constant.
			'cron_constant' => define( 'DOING_CRON', true ),
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress's own AJAX request constant.
			'ajax_constant' => define( 'DOING_AJAX', true ),
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WP-CLI's own runtime constant.
			'wp_cli' => define( 'WP_CLI', true ),
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress's own XML-RPC request constant.
			'xmlrpc' => define( 'XMLRPC_REQUEST', true ),
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress's own REST request constant.
			'rest_constant' => define( 'REST_REQUEST', true ),
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress's own alternate-cron constant.
			'alternate_cron' => define( 'ALTERNATE_WP_CRON', true ),
			default => null,
		};

		$harness = $this->build_harness( 2 );
		$harness['registrar']->register();

		self::assertSame( 1, $harness['counts']['plugin_list'], $context );
		self::assertSame( 1, $harness['counts']['theme_list'], $context );
		self::assertSame( 2, $harness['counts']['guard_queries'], $context );
		self::assertSame( 2, $harness['counts']['config_reads'], $context );
		self::assertSame( 2, $harness['counts']['created_targets'], $context );
		self::assertNotNull( $harness['registrar']->target( 'plugin', 'plugin-1/plugin-1.php' ), $context );
		self::assertNotNull( $harness['registrar']->target( 'theme', 'theme-2' ), $context );

		$hooks = array_column( $GLOBALS['ran_booster_runtime_actions'], 'hook' );
		self::assertNotContains( 'rest_api_init', $hooks, $context );
		self::assertNotContains( 'rest_pre_dispatch', $hooks, $context );
		self::assertContains( 'site_transient_update_plugins', $hooks, $context );
		self::assertContains( 'site_transient_update_themes', $hooks, $context );
	}

	public function test_service_provider_shares_request_local_database_lifecycle_with_registrar_source_guard(): void {
		require_once __DIR__ . '/ManagedReleaseRuntimeWordPressFunctions.php';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated process supplies the required wpdb object for BoosterServiceProvider.
		$GLOBALS['wpdb'] = (object) array( 'prefix' => 'wp_' );

		$container = new CoreContainer();
		$runtime   = new Booster( $container );
		$provider  = new BoosterServiceProvider();
		$provider->register( $container, $runtime, new \stdClass(), 'ran-booster/ran-booster.php', array( 'version' => '1.0.0-beta.51' ) );

		$database     = $container->make( Database::class );
		$registrar    = $container->make( ManagedReleaseTargetRegistrar::class );
		$source_guard = ( new \ReflectionProperty( ManagedReleaseTargetRegistrar::class, 'source_guard' ) )->getValue( $registrar );
		self::assertInstanceOf( RepositorySourceGuard::class, $source_guard );
		$lifecycle = ( new \ReflectionProperty( RepositorySourceGuard::class, 'lifecycle' ) )->getValue( $source_guard );

		self::assertSame( $database, $lifecycle );
	}

	public function test_unsupported_multisite_bootstrap_skips_plugin_header_reads(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'WPINC', 'wp-includes' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
		define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated process supplies a minimal counting WordPress shim for unsupported multisite bootstrap.
		eval(
			'function is_multisite(): bool { return true; }'
			. 'function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool { unset( $hook, $callback, $priority, $accepted_args ); return true; }'
			. 'function register_activation_hook( string $file, callable $callback ): void { unset( $file, $callback ); }'
			. 'function register_deactivation_hook( string $file, callable $callback ): void { unset( $file, $callback ); }'
			. 'function get_file_data( string $file, array $headers, string $context = "" ): array { unset( $file, $headers, $context ); $GLOBALS["ran_booster_header_read_count"] = ( $GLOBALS["ran_booster_header_read_count"] ?? 0 ) + 1; return array(); }'
		);

		$GLOBALS['ran_booster_header_read_count'] = 0;
		require dirname( __DIR__, 2 ) . '/ran-booster.php';

		self::assertSame( 'multisite_unsupported', constant( 'RAN_BOOSTER_RUNTIME_MODE' ) );
		self::assertSame( 0, $GLOBALS['ran_booster_header_read_count'] );
	}

	public function test_installation_facts_and_base_view_reuse_bootstrap_plugin_headers_without_disk_reads(): void {
		require_once dirname( __DIR__ ) . '/Troubleshooting/SupportReportWordPressFunctions.php';
		$GLOBALS['ran_booster_support_header_reads'] = array();

		$facts = new InstallationFacts( new ProviderRegistry(), installed_version: '1.0.0-beta.51' );
		self::assertSame( '1.0.0-beta.51', $facts->core()['installed_version'] );
		self::assertSame( array(), $GLOBALS['ran_booster_support_header_reads'] );

		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_admin_view_year']           = '2026';
		$GLOBALS['ran_booster_admin_view_plugin_headers'] = array(
			'author'     => 'Disk Fallback Author',
			'author_uri' => 'https://example.test/disk-fallback',
			'version'    => '9.9.9-disk',
		);

		$plugin_headers            = array(
			'author'     => 'Bootstrap Author',
			'author_uri' => 'https://example.test/bootstrap-author',
			'version'    => '1.0.0-beta.51',
		);
		$messages                  = array();
		$name                      = 'RAN Booster';
		$view                      = 'index';
		$tab                       = 'documentation';
		$tab_view                  = 'documentation.php';
		$tabs                      = array();
		$development_safety_notice = false;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/base.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Bootstrap Author', $html );
		self::assertStringContainsString( 'Booster 1.0.0-beta.51', $html );
		self::assertStringNotContainsString( 'Disk Fallback Author', $html );
		self::assertStringNotContainsString( '9.9.9-disk', $html );

		$dashboard = ( new \ReflectionClass( Dashboard::class ) )->newInstanceWithoutConstructor();
		$dashboard->set_plugin_headers( $plugin_headers );
		$version_method = new \ReflectionMethod( Dashboard::class, 'plugin_version' );
		self::assertSame( '1.0.0-beta.51', $version_method->invoke( $dashboard ) );

		// Partial headers lacking a non-empty version fall back to get_file_data().
		$dashboard->set_plugin_headers( array( 'author' => 'Partial Only' ) );
		self::assertSame( '9.9.9-disk', $version_method->invoke( $dashboard ) );
		$dashboard->set_plugin_headers( array( 'version' => '' ) );
		self::assertSame( '9.9.9-disk', $version_method->invoke( $dashboard ) );
	}

	public function test_suppress_unauthorized_offers_skips_empty_responses_caches_reads_and_refreshes_on_mutation(): void {
		$this->load_runtime_shims( is_admin: true, doing_cron: false, doing_ajax: false );

		$plugin_reads    = 0;
		$theme_reads     = 0;
		$authority_reads = 0;
		/** @var bool $fail_inventory */
		$fail_inventory = false;
		$branch_plugin  = $this->stub_package( 'branch-plugin/branch-plugin.php', 'branch-plugin', '300001', 1, PackageSource::BRANCH );
		$stale_release  = $this->stub_package( 'stale-plugin/stale-plugin.php', 'stale-plugin', '300002', 2, PackageSource::RELEASE_ASSET );
		$plugins_map    = array(
			'branch-plugin/branch-plugin.php' => $branch_plugin,
			'stale-plugin/stale-plugin.php'   => $stale_release,
		);

		$plugin_repo = $this->createStub( PluginRepository::class );
		$plugin_repo->method( 'all_deployment_plugins' )->willReturnCallback(
			static function ( ?PackageSource $source = null ) use ( &$plugin_reads, &$fail_inventory, $plugins_map, $stale_release ): array {
				if ( PackageSource::RELEASE_ASSET === $source ) {
					return array( 'stale-plugin/stale-plugin.php' => $stale_release );
				}
				++$plugin_reads;
				if ( $fail_inventory ) {
					throw new \RuntimeException( 'inventory read failed' );
				}
				return $plugins_map;
			}
		);
		$plugin_repo->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function ( string $identifier ) use ( &$authority_reads, $plugins_map ): Package {
				++$authority_reads;
				if ( isset( $plugins_map[ $identifier ] ) ) {
					return $plugins_map[ $identifier ];
				}
				throw new PluginNotFound( 'Not found' );
			}
		);
		$theme_repo = $this->createStub( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturnCallback(
			static function ( ?PackageSource $source = null ) use ( &$theme_reads ): array {
				if ( PackageSource::RELEASE_ASSET === $source ) {
					return array();
				}
				++$theme_reads;
				return array();
			}
		);

		$store     = new RuntimeReleaseStore();
		$providers = new ProviderRegistry( array( new RuntimeReleaseProvider() ) );
		$providers->seal();
		$guard_db  = new class() {
			public string $last_error = '';
			/** @return array<array-key, mixed> */
			public function prepare( string $query, mixed ...$arguments ): array {
				unset( $query );
				return $arguments;
			}
			/**
			 * @param array<array-key, mixed> $arguments
			 * @return list<object>
			 */
			public function get_results( array $arguments ): array {
				unset( $arguments );
				return array();
			}
		};
		$registrar = new ManagedReleaseTargetRegistrar(
			$plugin_repo,
			$theme_repo,
			$store,
			$this->createStub( WordPressUpdaterLock::class ),
			$providers,
			new RepositorySourceGuard( $guard_db, $this->createStub( Database::class ) ),
			release_bridge: RuntimeReleaseProvider::bridge( $providers )
		);
		$registrar->register();

		// Empty plugin and theme responses must perform zero inventory reads.
		$registrar->suppress_unauthorized_plugin_offers( (object) array( 'response' => array() ) );
		$registrar->suppress_unauthorized_theme_offers( (object) array( 'response' => array() ) );
		self::assertSame( 0, $plugin_reads );
		self::assertSame( 0, $theme_reads );
		self::assertSame( 0, $authority_reads );

		// Unmanaged offer reads inventory once across repeated calls and performs zero authority reads.
		$unmanaged_first  = $registrar->suppress_unauthorized_plugin_offers( (object) array( 'response' => array( 'unmanaged/other.php' => (object) array() ) ) );
		$unmanaged_second = $registrar->suppress_unauthorized_plugin_offers( (object) array( 'response' => array( 'unmanaged/other.php' => (object) array() ) ) );
		self::assertArrayHasKey( 'unmanaged/other.php', $unmanaged_first->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $unmanaged_second->response );
		self::assertSame( 1, $plugin_reads );
		self::assertSame( 0, $authority_reads );

		// Stale managed release offer and branch offer are suppressed and memoized across repeated calls.
		$mixed_first  = $registrar->suppress_unauthorized_plugin_offers(
			(object) array(
				'response' => array(
					'branch-plugin/branch-plugin.php' => (object) array(),
					'stale-plugin/stale-plugin.php'   => (object) array(),
					'unmanaged/other.php'             => (object) array(),
				),
			)
		);
		$mixed_second = $registrar->suppress_unauthorized_plugin_offers(
			(object) array(
				'response' => array(
					'branch-plugin/branch-plugin.php' => (object) array(),
					'stale-plugin/stale-plugin.php'   => (object) array(),
					'unmanaged/other.php'             => (object) array(),
				),
			)
		);
		self::assertArrayNotHasKey( 'branch-plugin/branch-plugin.php', $mixed_first->response );
		self::assertArrayNotHasKey( 'stale-plugin/stale-plugin.php', $mixed_first->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $mixed_first->response );
		self::assertArrayNotHasKey( 'branch-plugin/branch-plugin.php', $mixed_second->response );
		self::assertArrayNotHasKey( 'stale-plugin/stale-plugin.php', $mixed_second->response );
		self::assertSame( 1, $plugin_reads );
		self::assertSame( 1, $authority_reads );

		// Registrar state mutation invalidates the cached offer inventory and authority snapshot.
		$registrar->withdraw_switch( 'plugin', 'stale-plugin/stale-plugin.php' );
		$fail_inventory = true;
		$failed_read    = $registrar->suppress_unauthorized_plugin_offers(
			(object) array(
				'response' => array(
					'stale-plugin/stale-plugin.php' => (object) array(),
					'unmanaged/other.php'           => (object) array(),
				),
			)
		);
		self::assertSame( 2, $plugin_reads );
		self::assertArrayNotHasKey( 'stale-plugin/stale-plugin.php', $failed_read->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $failed_read->response );

		// Failed inventory read is never cached; recovery reads fresh state on the next call.
		$fail_inventory = false;
		$registrar->suppress_unauthorized_plugin_offers( (object) array( 'response' => array( 'unmanaged/other.php' => (object) array() ) ) );
		self::assertSame( 3, $plugin_reads );
	}

	public function test_release_recheck_invalidates_offer_cache_for_both_raw_site_option_and_object_cache_paths(): void {
		$this->load_runtime_shims( is_admin: true, doing_cron: false, doing_ajax: false );
		$GLOBALS['ran_booster_recheck_ext_cache'] = false;
		$GLOBALS['ran_booster_recheck_writes']    = array();
		$GLOBALS['ran_booster_recheck_raw']       = (object) array(
			'last_checked' => 1700000000,
			'response'     => array(
				'plugin-1/plugin-1.php' => (object) array( 'new_version' => '2.0.0' ),
			),
		);
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated process supplies exact raw site-option and external object-cache shims for ReleaseRecheck.
		eval(
			'function wp_using_ext_object_cache(): bool { return true === ( $GLOBALS["ran_booster_recheck_ext_cache"] ?? false ); }'
			. 'function get_site_option( string $option, mixed $default_value = false ): mixed { unset( $option, $default_value ); return $GLOBALS["ran_booster_recheck_raw"]; }'
			. 'function update_site_option( string $option, mixed $value ): bool { $GLOBALS["ran_booster_recheck_writes"][] = "site_option:" . $option; $GLOBALS["ran_booster_recheck_raw"] = $value; return true; }'
			. 'function wp_cache_get( string $key, string $group = "" ): mixed { unset( $key, $group ); return $GLOBALS["ran_booster_recheck_raw"]; }'
			. 'function wp_cache_set( string $key, mixed $value, string $group = "", int $expire = 0 ): bool { unset( $expire ); $GLOBALS["ran_booster_recheck_writes"][] = "cache:" . $group . ":" . $key; $GLOBALS["ran_booster_recheck_raw"] = $value; return true; }'
		);

		$identifier      = 'plugin-1/plugin-1.php';
		$active_package  = $this->stub_package( $identifier, 'plugin-1', '100001', 1, PackageSource::RELEASE_ASSET );
		$changed_package = $this->createStub( \RAN\AbstractPackage::class );
		$changed_package->method( 'get_adoption_token' )->willReturn( 'gh:100001:11111111-1111-4111-8111-000000000001' );
		$changed_package->method( 'get_identifier' )->willReturn( $identifier );
		$changed_package->method( 'get_slug' )->willReturn( 'plugin-1' );
		$changed_package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::MANUAL );
		$changed_package->method( 'get_source' )->willReturn( PackageSource::RELEASE_ASSET );
		$changed_package->method( 'get_source_revision' )->willReturn( 2 );
		$changed_package->method( 'get_provider_code' )->willReturn( 'gh' );
		$changed_package->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', 'owner/plugin-1', '100001', 'main' ) );
		$changed_package->method( 'get_provider_repository_id' )->willReturn( '100001' );
		$changed_package->method( 'get_credential_id' )->willReturn( '' );
		$changed_package->method( 'get_private' )->willReturn( false );
		$changed_package->method( 'get_version' )->willReturn( '1.0.0' );
		$changed_package->method( 'get_subdirectory' )->willReturn( null );

		$live            = $active_package;
		$inventory_reads = 0;
		$authority_reads = 0;
		$plugin_repo     = $this->createStub( PluginRepository::class );
		$plugin_repo->method( 'all_deployment_plugins' )->willReturnCallback(
			static function ( ?PackageSource $source = null ) use ( &$live, &$inventory_reads, $identifier ): array {
				if ( PackageSource::RELEASE_ASSET !== $source ) {
					++$inventory_reads;
				}
				return array( $identifier => $live );
			}
		);
		$plugin_repo->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( &$live, &$authority_reads ): Package {
				++$authority_reads;
				return $live;
			}
		);
		$theme_repo = $this->createStub( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturn( array() );

		$store     = new RuntimeReleaseStore(
			array( "plugin\0" . $identifier => new ManagedReleaseConfiguration( 'plugin-1', 'plugin-1.php' ) )
		);
		$providers = new ProviderRegistry( array( new RuntimeReleaseProvider() ) );
		$providers->seal();
		$guard_db  = new class( $identifier ) {
			public string $last_error = '';
			public function __construct( private string $identifier ) {}
			/** @return array<array-key, mixed> */
			public function prepare( string $query, mixed ...$arguments ): array {
				unset( $query );
				return $arguments;
			}
			/**
			 * @param array<array-key, mixed> $arguments
			 * @return list<object>
			 */
			public function get_results( array $arguments ): array {
				unset( $arguments );
				return array(
					(object) array(
						'type'                   => '1',
						'package'                => $this->identifier,
						'source'                 => PackageSource::RELEASE_ASSET->value,
						'provider'               => 'gh',
						'provider_repository_id' => '100001',
					),
				);
			}
		};
		$registrar = new ManagedReleaseTargetRegistrar(
			$plugin_repo,
			$theme_repo,
			$store,
			$this->createStub( WordPressUpdaterLock::class ),
			$providers,
			new RepositorySourceGuard( $guard_db, $this->createStub( Database::class ) ),
			release_bridge: RuntimeReleaseProvider::bridge( $providers )
		);
		$registrar->register();

		// Prime the offer cache with the authorized offer.
		$allowed = $registrar->suppress_unauthorized_plugin_offers( (object) array( 'response' => array( $identifier => (object) array( 'new_version' => '2.0.0' ) ) ) );
		self::assertArrayHasKey( $identifier, $allowed->response );
		self::assertSame( 1, $inventory_reads );
		self::assertSame( 1, $authority_reads );

		// 1) Release track changes and ReleaseRecheck writes via raw update_site_option() (no set_site_transient hook).
		$live = $changed_package;
		\RAN\WordPress\ReleaseRecheck::request( 'plugin', $identifier );
		$after_site_option = $registrar->suppress_unauthorized_plugin_offers( (object) array( 'response' => array( $identifier => (object) array( 'new_version' => '2.0.0' ) ) ) );
		self::assertContains( 'site_option:_site_transient_update_plugins', $GLOBALS['ran_booster_recheck_writes'] );
		self::assertArrayNotHasKey( $identifier, $after_site_option->response, 'Stale offer must be suppressed immediately after raw update_site_option recheck.' );
		self::assertSame( 2, $inventory_reads );
		self::assertSame( 2, $authority_reads );

		// Re-prime cache with the authorized package, then test the external object-cache (wp_cache_set) path.
		$live = $active_package;
		\RAN\WordPress\ReleaseRecheck::evict( 'plugin', $identifier );
		$reallowed = $registrar->suppress_unauthorized_plugin_offers( (object) array( 'response' => array( $identifier => (object) array( 'new_version' => '2.0.0' ) ) ) );
		self::assertArrayHasKey( $identifier, $reallowed->response );

		// 2) Release track changes and ReleaseRecheck writes via wp_cache_set() (zero WordPress hooks fired).
		$GLOBALS['ran_booster_recheck_ext_cache'] = true;
		$GLOBALS['ran_booster_recheck_raw']       = (object) array(
			'last_checked' => 1700000001,
			'response'     => array( $identifier => (object) array( 'new_version' => '2.0.0' ) ),
		);
		$live                                     = $changed_package;
		\RAN\WordPress\ReleaseRecheck::request( 'plugin', $identifier );
		$after_object_cache = $registrar->suppress_unauthorized_plugin_offers( (object) array( 'response' => array( $identifier => (object) array( 'new_version' => '2.0.0' ) ) ) );
		self::assertContains( 'cache:site-transient:update_plugins', $GLOBALS['ran_booster_recheck_writes'] );
		self::assertArrayNotHasKey( $identifier, $after_object_cache->response, 'Stale offer must be suppressed immediately after wp_cache_set recheck.' );
		self::assertSame( 4, $inventory_reads );
		self::assertSame( 4, $authority_reads );
	}

	public function test_connect_existing_adoption_invalidates_registrar_offer_cache_in_same_request(): void {
		$this->load_runtime_shims( is_admin: true, doing_cron: false, doing_ajax: false );
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated process supplies minimal translation shim for PackageMutationResult.
		eval( 'function __( string $text, string $domain = "default" ): string { unset( $domain ); return $text; }' );

		$identifier = 'linked-plugin/linked-plugin.php';
		$installed  = Plugin::from_wp_array(
			$identifier,
			array(
				'Name'        => 'Linked Plugin',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => 'RAN',
				'AuthorURI'   => '',
				'TextDomain'  => 'linked-plugin',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Linked Plugin',
				'AuthorName'  => 'RAN',
			)
		);
		/** @var array<string, Plugin> $managed */
		$managed         = array();
		$inventory_reads = 0;

		$plugin_repo = $this->createStub( PluginRepository::class );
		$plugin_repo->method( 'all_deployment_plugins' )->willReturnCallback(
			static function ( ?PackageSource $source = null ) use ( &$managed, &$inventory_reads ): array {
				if ( PackageSource::RELEASE_ASSET === $source ) {
					return array();
				}
				++$inventory_reads;
				return $managed;
			}
		);
		$plugin_repo->method( 'installed_plugin_from_file' )->willReturn( $installed );
		$plugin_repo->method( 'adopt' )->willReturnCallback(
			static function ( Plugin $plugin ) use ( &$managed, $identifier ): PackageMutationResult {
				$managed[ $identifier ] = $plugin;
				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);
		$plugin_repo->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function ( string $file ) use ( &$managed ): Plugin {
				if ( isset( $managed[ $file ] ) ) {
					return $managed[ $file ];
				}
				throw new PluginNotFound( 'Not found' );
			}
		);
		$theme_repo = $this->createStub( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturn( array() );

		$guard_db = new class() {
			public string $last_error = '';
			/** @return array<array-key, mixed> */
			public function prepare( string $query, mixed ...$arguments ): array {
				unset( $query );
				return $arguments;
			}
			/**
			 * @param array<array-key, mixed> $arguments
			 * @return list<object>
			 */
			public function get_results( array $arguments ): array {
				unset( $arguments );
				return array();
			}
		};
		$guard    = new RepositorySourceGuard( $guard_db, $this->createStub( Database::class ) );
		$lock     = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'lock-token' );
		$lock->method( 'release' )->willReturn( true );

		$providers = new ProviderRegistry( array( new RuntimeReleaseProvider() ) );
		$providers->seal();
		$registrar = new ManagedReleaseTargetRegistrar(
			$plugin_repo,
			$theme_repo,
			new RuntimeReleaseStore(),
			$lock,
			$providers,
			$guard,
			release_bridge: RuntimeReleaseProvider::bridge( $providers )
		);
		$registrar->register();

		// Prime the registrar offer cache while the plugin is still unmanaged.
		$before = $registrar->suppress_unauthorized_plugin_offers(
			(object) array( 'response' => array( $identifier => (object) array( 'new_version' => '2.0.0' ) ) )
		);
		self::assertArrayHasKey( $identifier, $before->response );
		self::assertSame( 1, $inventory_reads );

		// Link-only adoption via PackageOperationService::execute() must invalidate the cached inventory immediately.
		$removals   = new PackageRemovalService(
			$plugin_repo,
			$theme_repo,
			$this->createStub( PackageRemovalGateway::class ),
			null,
			$lock
		);
		$operations = new PackageOperationService(
			$plugin_repo,
			$theme_repo,
			$this->createStub( DeploymentCoordinator::class ),
			$removals,
			$lock,
			$guard
		);
		$operation  = PackageOperation::for_package_install(
			'plugin',
			'gh',
			'owner/linked-plugin',
			'main',
			'100042',
			'picker',
			null,
			false,
			DeploymentPolicy::MANUAL,
			'linked-plugin',
			null,
			true,
			$identifier
		);
		$outcome    = $operations->execute( $operation );
		self::assertSame( 'linked', $outcome['status'] );

		$after = $registrar->suppress_unauthorized_plugin_offers(
			(object) array( 'response' => array( $identifier => (object) array( 'new_version' => '2.0.0' ) ) )
		);
		self::assertArrayNotHasKey( $identifier, $after->response, 'Adopted branch plugin offer must be suppressed immediately after link-only adoption.' );
		self::assertSame( 2, $inventory_reads );
	}

	public function test_credential_reassignment_invalidates_registrar_offer_cache_for_plugins_and_themes(): void {
		$this->load_runtime_shims( is_admin: true, doing_cron: false, doing_ajax: false );

		$plugin_id       = 'cred-plugin/cred-plugin.php';
		$theme_id        = 'cred-theme';
		$plugin_initial  = $this->stub_package( $plugin_id, 'cred-plugin', '400001', 1, PackageSource::RELEASE_ASSET );
		$theme_initial   = $this->stub_package( $theme_id, 'cred-theme', '400002', 1, PackageSource::RELEASE_ASSET );
		$plugin_revising = $this->createStub( \RAN\AbstractPackage::class );
		$plugin_revising->method( 'get_adoption_token' )->willReturn( 'gh:400001:11111111-1111-4111-8111-000000000001' );
		$plugin_revising->method( 'get_identifier' )->willReturn( $plugin_id );
		$plugin_revising->method( 'get_slug' )->willReturn( 'cred-plugin' );
		$plugin_revising->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::MANUAL );
		$plugin_revising->method( 'get_source' )->willReturn( PackageSource::RELEASE_ASSET );
		$plugin_revising->method( 'get_source_revision' )->willReturn( 2 );
		$plugin_revising->method( 'get_provider_code' )->willReturn( 'gh' );
		$plugin_revising->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', 'owner/cred-plugin', '400001', 'main' ) );
		$plugin_revising->method( 'get_provider_repository_id' )->willReturn( '400001' );
		$plugin_revising->method( 'get_credential_id' )->willReturn( 'cred_new' );
		$plugin_revising->method( 'get_private' )->willReturn( true );
		$plugin_revising->method( 'get_version' )->willReturn( '1.0.0' );
		$plugin_revising->method( 'get_subdirectory' )->willReturn( null );

		$theme_revising = $this->createStub( \RAN\AbstractPackage::class );
		$theme_revising->method( 'get_adoption_token' )->willReturn( 'gh:400002:11111111-1111-4111-8111-000000000002' );
		$theme_revising->method( 'get_identifier' )->willReturn( $theme_id );
		$theme_revising->method( 'get_slug' )->willReturn( 'cred-theme' );
		$theme_revising->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::MANUAL );
		$theme_revising->method( 'get_source' )->willReturn( PackageSource::RELEASE_ASSET );
		$theme_revising->method( 'get_source_revision' )->willReturn( 2 );
		$theme_revising->method( 'get_provider_code' )->willReturn( 'gh' );
		$theme_revising->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', 'owner/cred-theme', '400002', 'main' ) );
		$theme_revising->method( 'get_provider_repository_id' )->willReturn( '400002' );
		$theme_revising->method( 'get_credential_id' )->willReturn( 'cred_new' );
		$theme_revising->method( 'get_private' )->willReturn( true );
		$theme_revising->method( 'get_version' )->willReturn( '1.0.0' );
		$theme_revising->method( 'get_subdirectory' )->willReturn( null );

		$live_plugin  = $plugin_initial;
		$live_theme   = $theme_initial;
		$plugin_reads = 0;
		$theme_reads  = 0;

		$plugin_repo = $this->createStub( PluginRepository::class );
		$plugin_repo->method( 'all_deployment_plugins' )->willReturnCallback(
			static function ( ?PackageSource $source = null ) use ( &$live_plugin, &$plugin_reads, $plugin_id ): array {
				if ( PackageSource::RELEASE_ASSET !== $source ) {
					++$plugin_reads;
				}
				return array( $plugin_id => $live_plugin );
			}
		);
		$plugin_repo->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( &$live_plugin ): Package {
				return $live_plugin;
			}
		);

		$theme_repo = $this->createStub( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturnCallback(
			static function ( ?PackageSource $source = null ) use ( &$live_theme, &$theme_reads, $theme_id ): array {
				if ( PackageSource::RELEASE_ASSET !== $source ) {
					++$theme_reads;
				}
				return array( $theme_id => $live_theme );
			}
		);
		$theme_repo->method( 'booster_theme_from_stylesheet' )->willReturnCallback(
			static function () use ( &$live_theme ): Package {
				return $live_theme;
			}
		);

		$store     = new RuntimeReleaseStore(
			array(
				"plugin\0" . $plugin_id => new ManagedReleaseConfiguration( 'cred-plugin', 'cred-plugin.php' ),
				"theme\0" . $theme_id   => new ManagedReleaseConfiguration( 'cred-theme', 'style.css' ),
			)
		);
		$providers = new ProviderRegistry( array( new RuntimeReleaseProvider() ) );
		$providers->seal();
		$guard_db  = new class( $plugin_id, $theme_id ) {
			public string $last_error = '';
			public function __construct( private string $plugin_id, private string $theme_id ) {}
			/** @return array<array-key, mixed> */
			public function prepare( string $query, mixed ...$arguments ): array {
				unset( $query );
				return $arguments;
			}
			/**
			 * @param array<array-key, mixed> $arguments
			 * @return list<object>
			 */
			public function get_results( array $arguments ): array {
				$repo_id = (string) ( $arguments[2] ?? '' );
				if ( '400001' === $repo_id ) {
					return array(
						(object) array(
							'type'                   => '1',
							'package'                => $this->plugin_id,
							'source'                 => PackageSource::RELEASE_ASSET->value,
							'provider'               => 'gh',
							'provider_repository_id' => '400001',
						),
					);
				}

				return array(
					(object) array(
						'type'                   => '2',
						'package'                => $this->theme_id,
						'source'                 => PackageSource::RELEASE_ASSET->value,
						'provider'               => 'gh',
						'provider_repository_id' => '400002',
					),
				);
			}
		};
		$registrar = new ManagedReleaseTargetRegistrar(
			$plugin_repo,
			$theme_repo,
			$store,
			$this->createStub( WordPressUpdaterLock::class ),
			$providers,
			new RepositorySourceGuard( $guard_db, $this->createStub( Database::class ) ),
			release_bridge: RuntimeReleaseProvider::bridge( $providers )
		);
		$registrar->register();

		// Prime cached plugin and theme offers with the initial authorized packages.
		$plugin_before = $registrar->suppress_unauthorized_plugin_offers( (object) array( 'response' => array( $plugin_id => (object) array( 'new_version' => '2.0.0' ) ) ) );
		$theme_before  = $registrar->suppress_unauthorized_theme_offers( (object) array( 'response' => array( $theme_id => (object) array( 'new_version' => '2.0.0' ) ) ) );
		self::assertArrayHasKey( $plugin_id, $plugin_before->response );
		self::assertArrayHasKey( $theme_id, $theme_before->response );
		self::assertSame( 1, $plugin_reads );
		self::assertSame( 1, $theme_reads );

		// Commit a credential reassignment via CredentialUsageReader::reassign(); both caches must invalidate immediately.
		$live_plugin = $plugin_revising;
		$live_theme  = $theme_revising;
		$usage_db    = new class() extends \wpdb {
			public function __construct() {
			}
			/**
			 * @param string $query
			 * @param mixed  ...$args
			 */
			public function prepare( $query, ...$args ): string {
				unset( $args );
				return (string) $query;
			}
			/**
			 * @param string|null $query
			 * @param string      $output
			 * @return list<object>
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): array {
				unset( $query, $output );
				return array();
			}
			/**
			 * @param string|null $query
			 * @param int         $x
			 * @param int         $y
			 */
			public function get_var( $query = null, $x = 0, $y = 0 ): string {
				unset( $query, $x, $y );
				return '0';
			}
			/**
			 * @param string $query
			 * @return int|bool
			 */
			public function query( $query ) {
				return str_starts_with( (string) $query, 'UPDATE ' ) ? 2 : true;
			}
		};
		$reader      = new CredentialUsageReader( $usage_db, 'wp_ran_booster_packages', $this->createStub( Database::class ) );
		self::assertSame( 2, $reader->reassign( 'gh', 'cred_old', 'cred_new' ) );

		$plugin_after = $registrar->suppress_unauthorized_plugin_offers( (object) array( 'response' => array( $plugin_id => (object) array( 'new_version' => '2.0.0' ) ) ) );
		$theme_after  = $registrar->suppress_unauthorized_theme_offers( (object) array( 'response' => array( $theme_id => (object) array( 'new_version' => '2.0.0' ) ) ) );
		self::assertArrayNotHasKey( $plugin_id, $plugin_after->response, 'Stale plugin offer must be suppressed after committed credential reassignment.' );
		self::assertArrayNotHasKey( $theme_id, $theme_after->response, 'Stale theme offer must be suppressed after committed credential reassignment.' );
		self::assertSame( 2, $plugin_reads );
		self::assertSame( 2, $theme_reads );
	}

	public function test_transient_source_guard_unavailability_fails_closed_without_caching(): void {
		$this->load_runtime_shims( is_admin: true, doing_cron: false, doing_ajax: false );

		$identifier      = 'guard-plugin/guard-plugin.php';
		$package         = $this->stub_package( $identifier, 'guard-plugin', '500001', 1, PackageSource::RELEASE_ASSET );
		$authority_reads = 0;

		$plugin_repo = $this->createStub( PluginRepository::class );
		$plugin_repo->method( 'all_deployment_plugins' )->willReturn( array( $identifier => $package ) );
		$plugin_repo->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( $package, &$authority_reads ): Package {
				++$authority_reads;
				return $package;
			}
		);
		$theme_repo = $this->createStub( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturn( array() );

		$store     = new RuntimeReleaseStore(
			array( "plugin\0" . $identifier => new ManagedReleaseConfiguration( 'guard-plugin', 'guard-plugin.php' ) )
		);
		$providers = new ProviderRegistry( array( new RuntimeReleaseProvider() ) );
		$providers->seal();
		$guard_db  = new class( $identifier ) {
			public string $last_error = '';
			public function __construct( private string $identifier ) {}
			/** @return array<array-key, mixed> */
			public function prepare( string $query, mixed ...$arguments ): array {
				unset( $query );
				return $arguments;
			}
			/**
			 * @param array<array-key, mixed> $arguments
			 * @return list<object>
			 */
			public function get_results( array $arguments ): array {
				unset( $arguments );
				return array(
					(object) array(
						'type'                   => '1',
						'package'                => $this->identifier,
						'source'                 => PackageSource::RELEASE_ASSET->value,
						'provider'               => 'gh',
						'provider_repository_id' => '500001',
					),
				);
			}
		};
		$registrar = new ManagedReleaseTargetRegistrar(
			$plugin_repo,
			$theme_repo,
			$store,
			$this->createStub( WordPressUpdaterLock::class ),
			$providers,
			new RepositorySourceGuard( $guard_db, $this->createStub( Database::class ) ),
			release_bridge: RuntimeReleaseProvider::bridge( $providers )
		);
		$registrar->register();

		// Force a transient RepositorySourceGuard read failure: offer must fail closed without poisoning the cache.
		$guard_db->last_error = 'MySQL server has gone away';
		$during_outage        = $registrar->suppress_unauthorized_plugin_offers( (object) array( 'response' => array( $identifier => (object) array( 'new_version' => '2.0.0' ) ) ) );
		self::assertArrayNotHasKey( $identifier, $during_outage->response );
		self::assertSame( 1, $authority_reads );

		// Once the guard DB recovers, the very next read restores the valid offer without explicit invalidation and caches it.
		$guard_db->last_error = '';
		$after_recovery       = $registrar->suppress_unauthorized_plugin_offers( (object) array( 'response' => array( $identifier => (object) array( 'new_version' => '2.0.0' ) ) ) );
		$cached_followup      = $registrar->suppress_unauthorized_plugin_offers( (object) array( 'response' => array( $identifier => (object) array( 'new_version' => '2.0.0' ) ) ) );
		self::assertArrayHasKey( $identifier, $after_recovery->response );
		self::assertArrayHasKey( $identifier, $cached_followup->response );
		self::assertSame( 2, $authority_reads, 'Recovered authority snapshot should be read once and cached for subsequent reads.' );
	}

	public function test_public_frontend_self_update_short_circuits_deferred_hooks_and_fails_closed_for_managed_targets(): void {
		$this->load_runtime_shims( is_admin: false, doing_cron: false, doing_ajax: false );

		$harness = $this->build_harness( 2 );
		$harness['registrar']->register();

		$self_extra = array(
			'plugin'      => 'ran-booster/ran-booster.php',
			'temp_backup' => array(
				'slug' => 'ran-booster',
				'dir'  => 'plugins',
			),
		);
		$upgrader   = (object) array(
			'bulk'           => true,
			'update_count'   => 2,
			'update_current' => 1,
		);

		self::assertFalse( $harness['registrar']->authorize_native_download( false, 'ran-booster.zip', $upgrader, $self_extra ) );
		self::assertTrue( $harness['registrar']->fence_native_mutation( true, $self_extra ) );

		$autoloaded_after_replace = array();
		$spy                      = static function ( string $class_name ) use ( &$autoloaded_after_replace ): void {
			if ( str_starts_with( $class_name, 'RAN\\' ) ) {
				$autoloaded_after_replace[] = $class_name;
			}
		};
		spl_autoload_register( $spy, true, true );
		try {
			// Ordinary plugin in the same bulk run passes through without autoloading any RAN\* class.
			$ordinary_extra = array(
				'plugin'      => 'unmanaged/unmanaged.php',
				'temp_backup' => array(
					'slug' => 'unmanaged',
					'dir'  => 'plugins',
				),
			);
			self::assertFalse( $harness['registrar']->authorize_native_download( false, 'unmanaged.zip', $upgrader, $ordinary_extra ) );
			self::assertTrue( $harness['registrar']->fence_native_mutation( true, $ordinary_extra ) );

			// Managed plugin and repeated Booster self-update fail closed with zero autoloads.
			$managed_download = $harness['registrar']->authorize_native_download(
				false,
				'managed.zip',
				$upgrader,
				array( 'plugin' => 'plugin-1/plugin-1.php' )
			);
			$repeat_self      = $harness['registrar']->authorize_native_download( false, 'ran-booster.zip', $upgrader, $self_extra );
			self::assertInstanceOf( \WP_Error::class, $managed_download );
			self::assertSame( 'ran_booster_native_update_unsupported_context', $managed_download->get_error_code() );
			self::assertInstanceOf( \WP_Error::class, $repeat_self );
			self::assertSame( 'ran_booster_native_update_unsupported_context', $repeat_self->get_error_code() );

			// Deferred transient and REST registration hooks stay short-circuited after self-update.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress's own REST request constant.
			define( 'REST_REQUEST', true );
			$this->hook_entry( 'rest_api_init', 1 )['callback']();
			$sentinel = new \stdClass();
			self::assertSame( $sentinel, $this->hook_entry( 'rest_pre_dispatch', PHP_INT_MIN )['callback']( $sentinel ) );

			$filtered = $this->apply_filters_in_priority_order(
				'site_transient_update_plugins',
				(object) array(
					'response' => array(
						'plugin-1/plugin-1.php'   => (object) array( 'plugin' => 'plugin-1/plugin-1.php' ),
						'unmanaged/unmanaged.php' => (object) array( 'plugin' => 'unmanaged/unmanaged.php' ),
					),
				)
			);
			self::assertArrayNotHasKey( 'plugin-1/plugin-1.php', $filtered->response );
			self::assertArrayHasKey( 'unmanaged/unmanaged.php', $filtered->response );
		} finally {
			spl_autoload_unregister( $spy );
		}

		self::assertSame( array(), $autoloaded_after_replace );
		self::assertSame( 0, $harness['counts']['created_targets'] );
	}

	public function test_self_update_gates_managed_provider_discovery_during_upgrader_process_complete_with_zero_credential_lookups_or_autoloads(): void {
		$this->assert_post_latch_discovery_for_managed_and_extension_targets( true );
	}

	public function test_first_party_extension_discovery_runs_and_produces_offer_without_self_update_latch(): void {
		$this->assert_post_latch_discovery_for_managed_and_extension_targets( false );
	}

	private function assert_post_latch_discovery_for_managed_and_extension_targets( bool $latch_self_update ): void {
		$plugin_root       = sys_get_temp_dir() . '/ran-booster-self-update-discovery-' . bin2hex( random_bytes( 6 ) );
		$bitbucket_catalog = null;
		foreach ( Booster::extension_declarations( false ) as $entry ) {
			if ( 'ran-booster-bitbucket/ran-booster-bitbucket.php' === ( $entry['plugin'] ?? null ) ) {
				$bitbucket_catalog = $entry;
				break;
			}
		}
		self::assertIsArray( $bitbucket_catalog );
		$bitbucket_version  = (string) $bitbucket_catalog['release_version'];
		$bitbucket_sha256   = (string) $bitbucket_catalog['asset_sha256'];
		$bitbucket_repo_id  = (string) $bitbucket_catalog['repository_id'];
		$bitbucket_repo     = (string) $bitbucket_catalog['repository'];
		$bitbucket_uri      = (string) $bitbucket_catalog['canonical_update_uri'];
		$bitbucket_required = is_array( $bitbucket_catalog['required_apis'] ?? null ) ? $bitbucket_catalog['required_apis'] : array();

		$this->write_fixture_file(
			$plugin_root . '/managed-private/managed-private.php',
			"<?php\n/**\n * Plugin Name: Managed Private\n * Version: 1.0.0\n * Update URI: https://github.com/owner/managed-private\n */\n"
		);
		$this->write_fixture_file(
			$plugin_root . '/ran-booster/ran-booster.php',
			"<?php\n/**\n * Plugin Name: RAN Booster\n * Version: 1.0.0\n * Update URI: https://github.com/RocketsAreNostalgic/ran-booster\n */\n"
		);
		$this->write_fixture_file(
			$plugin_root . '/ran-booster-bitbucket/ran-booster-bitbucket.php',
			"<?php\n/**\n * Plugin Name: Bitbucket Cloud\n * Version: 0.0.1\n * Update URI: {$bitbucket_uri}\n */\n"
		);

		try {
			$this->load_wp_hook_runtime_shims( $plugin_root );
			foreach ( $bitbucket_required as $marker => $api_version ) {
				if ( is_string( $marker ) && ! defined( $marker ) ) {
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- Isolated process defines Booster's API compatibility markers for catalogue extension admission.
					define( $marker, $api_version );
				}
			}
			$this->load_extension_http_shims(
				$bitbucket_repo,
				$bitbucket_repo_id,
				$bitbucket_version,
				$bitbucket_sha256,
				$bitbucket_uri
			);
			$wpdb = $this->create_recording_lock_wpdb();
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated process supplies the required WordPress database and version globals.
			$GLOBALS['wpdb'] = $wpdb;
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated process supplies the required WordPress version for release-updater activation.
			$GLOBALS['wp_version'] = '7.0';

			$secrets_dir = $plugin_root . '/secrets';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated private secrets directory for real SecretsFile resolution.
			self::assertTrue( mkdir( $secrets_dir, 0700 ) );
			define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $secrets_dir );
			$container       = new CoreContainer();
			$runtime         = new Booster( $container );
			$release_updater = \RAN\WordPress\ReleaseUpdaterBootstrap::register();
			$service         = new BoosterServiceProvider();
			$service->register( $container, $runtime, $release_updater, 'ran-booster/ran-booster.php', array( 'version' => '1.0.0' ) );

			$managed_package = $this->createStub( \RAN\AbstractPackage::class );
			$managed_package->method( 'get_adoption_token' )->willReturn( 'gh:555001:11111111-1111-4111-8111-000000000001' );
			$managed_package->method( 'get_identifier' )->willReturn( 'managed-private/managed-private.php' );
			$managed_package->method( 'get_slug' )->willReturn( 'managed-private' );
			$managed_package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::MANUAL );
			$managed_package->method( 'get_source' )->willReturn( PackageSource::RELEASE_ASSET );
			$managed_package->method( 'get_source_revision' )->willReturn( 1 );
			$managed_package->method( 'get_provider_code' )->willReturn( 'gh' );
			$managed_package->method( 'get_repository' )->willReturn(
				new ManagedRepository( 'gh', 'owner/managed-private', '555001', 'main', true, 'cred-1' )
			);
			$managed_package->method( 'get_provider_repository_id' )->willReturn( '555001' );
			$managed_package->method( 'get_credential_id' )->willReturn( 'cred-1' );
			$managed_package->method( 'get_private' )->willReturn( true );
			$managed_package->method( 'get_version' )->willReturn( '1.0.0' );
			$managed_package->method( 'get_subdirectory' )->willReturn( null );

			$plugin_repo = $this->createStub( PluginRepository::class );
			$plugin_repo->method( 'all_deployment_plugins' )->willReturn(
				array( 'managed-private/managed-private.php' => $managed_package )
			);
			$plugin_repo->method( 'native_recovery_record' )->willReturn( null );
			$plugin_repo->method( 'booster_plugin_from_file' )->willReturnCallback(
				static function ( string $identifier ) use ( $managed_package ): Package {
					if ( 'managed-private/managed-private.php' === $identifier ) {
						return $managed_package;
					}
					throw new PluginNotFound( 'Not found' );
				}
			);
			$theme_repo = $this->createStub( ThemeRepository::class );
			$theme_repo->method( 'all_deployment_themes' )->willReturn( array() );
			$theme_repo->method( 'booster_theme_from_stylesheet' )->willThrowException( new ThemeNotFound( 'Not found' ) );

			$container->bind( PluginRepository::class, $plugin_repo );
			$container->bind( ThemeRepository::class, $theme_repo );
			$container->bind(
				\RAN\WordPress\ManagedReleaseStore::class,
				new class() extends \RAN\WordPress\ManagedReleaseStore {
					public function __construct() {
					}

					public function configuration( string $type, string $identifier ): ?ManagedReleaseConfiguration {
						return 'plugin' === $type && 'managed-private/managed-private.php' === $identifier
							? new ManagedReleaseConfiguration( 'managed-private', 'managed-private.php' )
							: null;
					}
				}
			);

			$providers = $container->make( ProviderRegistry::class );
			$providers->seal();

			$registrar = $container->make( ManagedReleaseTargetRegistrar::class );
			// Replace the registrar's DB-backed store and source guard with in-memory test rows while keeping BoosterServiceProvider's on_self_update wiring.
			( new \ReflectionProperty( ManagedReleaseTargetRegistrar::class, 'store' ) )->setValue(
				$registrar,
				$container->make( \RAN\WordPress\ManagedReleaseStore::class )
			);
			$guard_db = new class() {
				public string $last_error = '';

				/** @return array<array-key, mixed> */
				public function prepare( string $query, mixed ...$arguments ): array {
					unset( $query );

					return $arguments;
				}

				/**
				 * @param array<array-key, mixed> $arguments
				 * @return list<object>
				 */
				public function get_results( array $arguments ): array {
					unset( $arguments );

					return array(
						(object) array(
							'type'                   => '1',
							'package'                => 'managed-private/managed-private.php',
							'source'                 => PackageSource::RELEASE_ASSET->value,
							'provider'               => 'gh',
							'provider_repository_id' => '555001',
						),
					);
				}
			};
			( new \ReflectionProperty( ManagedReleaseTargetRegistrar::class, 'source_guard' ) )->setValue(
				$registrar,
				new RepositorySourceGuard( $guard_db, $this->createStub( Database::class ) )
			);

			$registrar->register();
			( new \RAN\Admin\ExtensionsController( $container, (string) $runtime->booster_path, (string) $runtime->booster_url ) )->register_updates();
			$this->do_wp_action( 'after_setup_theme' );

			self::assertTrue( $registrar->status( 'plugin', 'managed-private/managed-private.php' )?->active );
			self::assertArrayHasKey( 'update_plugins_github.com', $GLOBALS['wp_filter'] );

			$self_extra = array(
				'plugin'      => 'ran-booster/ran-booster.php',
				'temp_backup' => array(
					'slug' => 'ran-booster',
					'dir'  => 'plugins',
				),
			);
			$upgrader   = (object) array(
				'bulk'           => true,
				'update_count'   => 1,
				'update_current' => 1,
			);

			if ( ! $latch_self_update ) {
				$this->apply_wp_filter( 'plugins_update_check_locales', array( 'en_US' ) );
				$extension_offer = $this->apply_wp_filter(
					'update_plugins_github.com',
					false,
					array(
						'Version'   => '0.0.1',
						'UpdateURI' => $bitbucket_uri,
					),
					'ran-booster-bitbucket/ran-booster-bitbucket.php',
					array( 'en_US' )
				);
				self::assertIsArray( $extension_offer, 'Without self-update latch, first-party extension discovery must produce an admitted update offer.' );
				self::assertSame( $bitbucket_version, $extension_offer['version'] ?? null );
				self::assertSame( 4, count( $GLOBALS['ran_booster_test_http_requests'] ), 'Negative control confirms extension discovery issues its 4 GitHub HTTP requests when unlatched.' );
				return;
			}

			self::assertFalse( class_exists( \RAN\Deployment\PackageMutationGuard::class, false ) );
			self::assertFalse( class_exists( \RAN\Portability\WpPusherCoexistencePolicy::class, false ) );

			self::assertFalse( $this->apply_wp_filter( 'upgrader_pre_download', false, 'ran-booster.zip', $upgrader, $self_extra ) );
			self::assertTrue( $this->apply_wp_filter( 'upgrader_pre_install', true, $self_extra ) );

			$refresh_update_result   = 'unset';
			$extension_update_result = 'unset';
			$refresh_transient       = null;
			$refresh_auto_update     = null;
			$extension_auto_update   = null;
			add_action(
				'upgrader_process_complete',
				function () use ( $bitbucket_uri, &$refresh_update_result, &$extension_update_result, &$refresh_transient, &$refresh_auto_update, &$extension_auto_update ): void {
					$this->apply_wp_filter( 'plugins_update_check_locales', array( 'en_US' ) );
					$refresh_update_result   = $this->apply_wp_filter(
						'update_plugins_github.com',
						false,
						array(
							'Version'   => '1.0.0',
							'UpdateURI' => 'https://github.com/owner/managed-private',
						),
						'managed-private/managed-private.php',
						array( 'en_US' )
					);
					$extension_update_result = $this->apply_wp_filter(
						'update_plugins_github.com',
						false,
						array(
							'Version'   => '0.0.1',
							'UpdateURI' => $bitbucket_uri,
						),
						'ran-booster-bitbucket/ran-booster-bitbucket.php',
						array( 'en_US' )
					);
					$transient               = (object) array(
						'response' => array(
							'managed-private/managed-private.php' => (object) array( 'plugin' => 'managed-private/managed-private.php' ),
							'ran-booster-bitbucket/ran-booster-bitbucket.php' => (object) array( 'plugin' => 'ran-booster-bitbucket/ran-booster-bitbucket.php' ),
							'ordinary/ordinary.php' => (object) array( 'plugin' => 'ordinary/ordinary.php' ),
						),
					);
					$transient               = $this->apply_wp_filter( 'pre_set_site_transient_update_plugins', $transient );
					$this->do_wp_action( 'set_site_transient_update_plugins' );
					$refresh_transient     = $this->apply_wp_filter( 'site_transient_update_plugins', $transient );
					$refresh_auto_update   = $this->apply_wp_filter(
						'auto_update_plugin',
						true,
						(object) array(
							'plugin'  => 'managed-private/managed-private.php',
							'package' => 'ran-wp-release-updater:v1:stub',
						)
					);
					$extension_auto_update = $this->apply_wp_filter(
						'auto_update_plugin',
						true,
						(object) array(
							'plugin'  => 'ran-booster-bitbucket/ran-booster-bitbucket.php',
							'package' => 'ran-wp-release-updater:v1:stub',
						)
					);
				},
				10,
				0
			);

			$autoloaded_after_replace = array();
			$spy                      = static function ( string $class_name ) use ( &$autoloaded_after_replace ): void {
				if ( str_starts_with( $class_name, 'RAN\\' ) ) {
					$autoloaded_after_replace[] = $class_name;
				}
			};
			spl_autoload_register( $spy, true, true );
			try {
				$this->do_wp_action(
					'upgrader_process_complete',
					$upgrader,
					array(
						'action'  => 'update',
						'type'    => 'plugin',
						'bulk'    => true,
						'plugins' => array( 'ran-booster/ran-booster.php' ),
					)
				);
			} finally {
				spl_autoload_unregister( $spy );
			}

			self::assertFalse( $refresh_update_result, 'Managed NativePackageUpdater::filter_update must short-circuit after self-update latches.' );
			self::assertFalse( $extension_update_result, 'First-party extension NativePackageUpdater::filter_update must short-circuit after self-update latches.' );
			self::assertInstanceOf( \stdClass::class, $refresh_transient );
			self::assertIsArray( $refresh_transient->response );
			self::assertArrayNotHasKey( 'managed-private/managed-private.php', $refresh_transient->response );
			self::assertArrayNotHasKey( 'ran-booster-bitbucket/ran-booster-bitbucket.php', $refresh_transient->response );
			self::assertArrayHasKey( 'ordinary/ordinary.php', $refresh_transient->response );
			self::assertFalse( $refresh_auto_update );
			self::assertFalse( $extension_auto_update );
			self::assertSame( 0, $wpdb->site_key_reads, 'Post-latch update refresh must perform zero managed credential lookups.' );
			self::assertSame( array(), $GLOBALS['ran_booster_test_http_requests'], 'Post-latch update refresh must perform zero HTTP requests for catalogue extensions.' );
			self::assertSame( array(), $autoloaded_after_replace, 'Post-latch update refresh must trigger zero uncached RAN\\* autoloads.' );

			// Positive control: verify the counter increments when a real managed credential lookup occurs.
			self::assertNull( $container->make( \RAN\Secrets\SecretsFile::class )->credentials_for( 'gh' )->credential_material( 'cred-1' ) );
			self::assertGreaterThan( 0, $wpdb->site_key_reads, 'Positive control: a real credential lookup must increment site_key_reads.' );
		} finally {
			$this->remove_directory_recursive( $plugin_root );
		}
	}

	public function test_repeated_self_update_returns_unsupported_context_and_preserves_first_install_pending_verification_through_shutdown(): void {
		$plugin_root = sys_get_temp_dir() . '/ran-booster-self-update-pending-' . bin2hex( random_bytes( 6 ) );
		$booster_dir = $plugin_root . '/ran-booster';
		$other_dir   = $plugin_root . '/other-plugin';
		$this->write_fixture_file(
			$booster_dir . '/ran-booster.php',
			"<?php\n/**\n * Plugin Name: RAN Booster\n * Version: 1.0.0\n * Update URI: https://github.com/RocketsAreNostalgic/ran-booster\n */\n"
		);
		$this->write_fixture_file(
			$other_dir . '/other-plugin.php',
			"<?php\n/**\n * Plugin Name: Other Plugin\n * Version: 1.0.0\n * Update URI: https://github.com/owner/other-plugin\n */\n"
		);

		try {
			$this->load_wp_hook_runtime_shims( $plugin_root );
			$wpdb = $this->create_recording_lock_wpdb();
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated process supplies the required WordPress database global.
			$GLOBALS['wpdb'] = $wpdb;
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated process supplies the required WordPress version for release-updater activation.
			$GLOBALS['wp_version'] = '7.0';
			\RAN\WordPress\ReleaseUpdaterBootstrap::register();
			$this->do_wp_action( 'after_setup_theme' );

			$plugin_repo = $this->createStub( PluginRepository::class );
			$plugin_repo->method( 'all_deployment_plugins' )->willReturn( array() );
			$plugin_repo->method( 'booster_plugin_from_file' )->willThrowException( new PluginNotFound( 'Not found' ) );
			$theme_repo = $this->createStub( ThemeRepository::class );
			$theme_repo->method( 'all_deployment_themes' )->willReturn( array() );
			$theme_repo->method( 'booster_theme_from_stylesheet' )->willThrowException( new ThemeNotFound( 'Not found' ) );

			$providers = new ProviderRegistry();
			$providers->seal();

			$registrar = new ManagedReleaseTargetRegistrar(
				$plugin_repo,
				$theme_repo,
				new class() extends \RAN\WordPress\ManagedReleaseStore {
					public function __construct() {
					}
				},
				$this->createStub( WordPressUpdaterLock::class ),
				$providers,
				new RepositorySourceGuard( $wpdb, $this->createStub( Database::class ) ),
				self_plugin_identifier: 'ran-booster/ran-booster.php'
			);
			$registrar->reserve_core_self_update_target( 'ran-booster/ran-booster.php' );
			$registrar->register();

			// Build a real self-update release archive and register real standalone NativePackageUpdater instances.
			$release_zip   = $this->create_fixture_plugin_zip(
				$plugin_root . '/release-ran-booster-2.0.0.zip',
				'ran-booster/ran-booster.php',
				"<?php\n/**\n * Plugin Name: RAN Booster\n * Version: 2.0.0\n * Update URI: https://github.com/RocketsAreNostalgic/ran-booster\n */\n"
			);
			$self_updater  = $this->create_standalone_native_updater(
				$booster_dir,
				'ran-booster/ran-booster.php',
				'RocketsAreNostalgic/ran-booster',
				'1319710173',
				'RAN Booster',
				$wpdb,
				$release_zip
			);
			$other_updater = $this->create_standalone_native_updater(
				$other_dir,
				'other-plugin/other-plugin.php',
				'owner/other-plugin',
				'999001',
				'Other Plugin',
				$wpdb
			);
			$self_updater->register();
			$other_updater->register();

			$offer = $this->apply_wp_filter(
				'update_plugins_github.com',
				false,
				array(
					'Version'   => '1.0.0',
					'UpdateURI' => 'https://github.com/RocketsAreNostalgic/ran-booster',
				),
				'ran-booster/ran-booster.php',
				array( 'en_US' )
			);
			self::assertIsArray( $offer );
			self::assertIsString( $offer['package'] ?? null );

			$self_extra = array(
				'plugin'      => 'ran-booster/ran-booster.php',
				'action'      => 'update',
				'type'        => 'plugin',
				'temp_backup' => array(
					'slug' => 'ran-booster',
					'dir'  => 'plugins',
				),
			);
			$upgrader   = (object) array(
				'bulk'           => true,
				'update_count'   => 2,
				'update_current' => 1,
			);

			// Exercise the genuine WordPress Core hook order:
			// upgrader_package_options -> upgrader_pre_download -> pre_unzip_file ->
			// upgrader_pre_install -> upgrader_source_selection -> repeated attempt ->
			// upgrader_install_package_result -> upgrader_process_complete -> shutdown.
			$this->apply_wp_filter(
				'upgrader_package_options',
				array(
					'is_multi'   => true,
					'hook_extra' => $self_extra,
				)
			);
			$owned_archive = $this->apply_wp_filter( 'upgrader_pre_download', false, $offer['package'], $upgrader, $self_extra );
			self::assertIsString( $owned_archive );
			self::assertFileExists( $owned_archive );
			$lock_token = $wpdb->lock_value;
			self::assertIsString( $lock_token );

			$staged_root = $plugin_root . '/staged';
			$staged_dir  = $staged_root . '/ran-booster';
			$this->write_fixture_file(
				$staged_dir . '/ran-booster.php',
				"<?php\n/**\n * Plugin Name: RAN Booster\n * Version: 2.0.0\n * Update URI: https://github.com/RocketsAreNostalgic/ran-booster\n */\n"
			);

			self::assertNull( $this->apply_wp_filter( 'pre_unzip_file', null, $owned_archive, $staged_root, array(), 0.0 ) );

			$pending = ( new \ReflectionProperty( $self_updater, 'pending_install' ) )->getValue( $self_updater );
			self::assertInstanceOf( \RAN\WPReleaseUpdater\V1\WordPress\PendingInstallState::class, $pending );
			self::assertTrue( $pending->extraction_admitted() );
			self::assertFalse( $pending->staging_verified(), 'Staging verification must not occur before upgrader_source_selection.' );

			// First self-update passes upgrader_pre_install (latching self-update) while retaining upgrader_source_selection.
			self::assertTrue( $this->apply_wp_filter( 'upgrader_pre_install', true, $self_extra ) );
			self::assertFalse( $pending->staging_verified(), 'upgrader_pre_install must not skip or pre-mark staging verification.' );

			// WordPress Core invokes upgrader_source_selection AFTER upgrader_pre_install; NativePackageUpdater verifies staged metadata here.
			$selected_source = $this->apply_wp_filter( 'upgrader_source_selection', $staged_dir, $staged_root, $upgrader, $self_extra );
			self::assertSame( $staged_dir, $selected_source );
			self::assertTrue( $pending->staging_verified(), 'Standalone NativePackageUpdater::filter_source_selection must verify staging after upgrader_pre_install.' );

			// WordPress replaces Booster's files on disk after upgrader_source_selection succeeds.
			$this->write_fixture_file(
				$booster_dir . '/ran-booster.php',
				"<?php\n/**\n * Plugin Name: RAN Booster\n * Version: 2.0.0\n * Update URI: https://github.com/RocketsAreNostalgic/ran-booster\n */\n"
			);

			// Repeated Booster attempts in the same request (even before install_package_result) must fail closed
			// without invoking NativePackageUpdater::clear_pending() or disturbing lock ownership.
			$repeat_download = $this->apply_wp_filter( 'upgrader_pre_download', false, 'ran-wp-release-updater:v1:repeat', $upgrader, $self_extra );
			self::assertInstanceOf( \WP_Error::class, $repeat_download );
			self::assertSame( 'ran_booster_native_update_unsupported_context', $repeat_download->get_error_code() );

			$repeat_install = $this->apply_wp_filter( 'upgrader_pre_install', true, $self_extra );
			self::assertInstanceOf( \WP_Error::class, $repeat_install );
			self::assertSame( 'ran_booster_native_update_unsupported_context', $repeat_install->get_error_code() );

			$repeat_source = $this->apply_wp_filter( 'upgrader_source_selection', new \WP_Error( 'repeat_source', 'repeat' ), '/tmp', $upgrader, $self_extra );
			self::assertInstanceOf( \WP_Error::class, $repeat_source );
			self::assertSame( 'repeat_source', $repeat_source->get_error_code() );

			// Pending installation evidence and updater lock must survive intact until completion and shutdown.
			self::assertTrue( $pending->active(), 'Repeated Booster attempt must not clear pending_install.' );
			self::assertTrue( $pending->staging_verified(), 'Verified staging evidence must survive repeated attempt.' );
			self::assertSame( $lock_token, $wpdb->lock_value, 'Updater lock must stay held until shutdown verification.' );
			self::assertSame( 0, $wpdb->delete_count, 'Repeated Booster attempt must not release the updater lock prematurely.' );

			$install_result = array(
				'source'             => $staged_dir,
				'source_files'       => array( 'ran-booster.php' ),
				'destination'        => $booster_dir,
				'destination_name'   => 'ran-booster',
				'local_destination'  => $plugin_root,
				'remote_destination' => $booster_dir,
				'clear_destination'  => true,
			);
			self::assertSame( $install_result, $this->apply_wp_filter( 'upgrader_install_package_result', $install_result, $self_extra ) );
			self::assertTrue( $pending->install_result_captured(), 'First install result must be captured cleanly.' );

			$this->do_wp_action(
				'upgrader_process_complete',
				$upgrader,
				array(
					'action'  => 'update',
					'type'    => 'plugin',
					'bulk'    => true,
					'plugins' => array( 'ran-booster/ran-booster.php' ),
				)
			);
			self::assertTrue( $pending->completion_observed(), 'First install completion must be observed cleanly.' );

			$status_before_shutdown = $self_updater->status();
			self::assertNull( $status_before_shutdown['last_native_outcome'] );

			// Unrelated plugin's NativePackageUpdater remains hooked on upgrader_pre_download.
			$other_pre_download = $this->apply_wp_filter(
				'upgrader_pre_download',
				false,
				'invalid-token',
				$upgrader,
				array(
					'plugin' => 'other-plugin/other-plugin.php',
					'action' => 'update',
					'type'   => 'plugin',
				)
			);
			self::assertInstanceOf( \WP_Error::class, $other_pre_download );
			self::assertSame( 'ran_wp_release_updater_unverified_pre_download', $other_pre_download->get_error_code() );

			// Shutdown verification completes the first self-update as verified_success and releases the updater lock once.
			$this->do_wp_action( 'shutdown' );

			$status_after_shutdown = $self_updater->status();
			$outcome               = $status_after_shutdown['last_native_outcome'];
			self::assertIsArray( $outcome );
			self::assertSame( 'verified_success', $outcome['outcome'] );
			self::assertSame( '2.0.0', $outcome['version'] );
			self::assertNull( $wpdb->lock_value, 'Shutdown verification must release the updater lock.' );
			self::assertSame( 1, $wpdb->delete_count );
		} finally {
			$this->remove_directory_recursive( $plugin_root );
		}
	}

	public function test_first_self_update_rejects_invalid_staged_package_during_upgrader_source_selection_after_pre_install(): void {
		$plugin_root = sys_get_temp_dir() . '/ran-booster-self-update-bad-stage-' . bin2hex( random_bytes( 6 ) );
		$booster_dir = $plugin_root . '/ran-booster';
		$this->write_fixture_file(
			$booster_dir . '/ran-booster.php',
			"<?php\n/**\n * Plugin Name: RAN Booster\n * Version: 1.0.0\n * Update URI: https://github.com/RocketsAreNostalgic/ran-booster\n */\n"
		);

		try {
			$this->load_wp_hook_runtime_shims( $plugin_root );
			$wpdb = $this->create_recording_lock_wpdb();
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated process supplies the required WordPress database global.
			$GLOBALS['wpdb'] = $wpdb;
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated process supplies the required WordPress version for release-updater activation.
			$GLOBALS['wp_version'] = '7.0';
			\RAN\WordPress\ReleaseUpdaterBootstrap::register();
			$this->do_wp_action( 'after_setup_theme' );

			$plugin_repo = $this->createStub( PluginRepository::class );
			$plugin_repo->method( 'all_deployment_plugins' )->willReturn( array() );
			$plugin_repo->method( 'booster_plugin_from_file' )->willThrowException( new PluginNotFound( 'Not found' ) );
			$theme_repo = $this->createStub( ThemeRepository::class );
			$theme_repo->method( 'all_deployment_themes' )->willReturn( array() );
			$theme_repo->method( 'booster_theme_from_stylesheet' )->willThrowException( new ThemeNotFound( 'Not found' ) );

			$providers = new ProviderRegistry();
			$providers->seal();

			$registrar = new ManagedReleaseTargetRegistrar(
				$plugin_repo,
				$theme_repo,
				new class() extends \RAN\WordPress\ManagedReleaseStore {
					public function __construct() {
					}
				},
				$this->createStub( WordPressUpdaterLock::class ),
				$providers,
				new RepositorySourceGuard( $wpdb, $this->createStub( Database::class ) ),
				self_plugin_identifier: 'ran-booster/ran-booster.php'
			);
			$registrar->reserve_core_self_update_target( 'ran-booster/ran-booster.php' );
			$registrar->register();

			$release_zip  = $this->create_fixture_plugin_zip(
				$plugin_root . '/release-ran-booster-2.0.0.zip',
				'ran-booster/ran-booster.php',
				"<?php\n/**\n * Plugin Name: RAN Booster\n * Version: 2.0.0\n * Update URI: https://github.com/RocketsAreNostalgic/ran-booster\n */\n"
			);
			$self_updater = $this->create_standalone_native_updater(
				$booster_dir,
				'ran-booster/ran-booster.php',
				'RocketsAreNostalgic/ran-booster',
				'1319710173',
				'RAN Booster',
				$wpdb,
				$release_zip
			);
			$self_updater->register();

			$offer = $this->apply_wp_filter(
				'update_plugins_github.com',
				false,
				array(
					'Version'   => '1.0.0',
					'UpdateURI' => 'https://github.com/RocketsAreNostalgic/ran-booster',
				),
				'ran-booster/ran-booster.php',
				array( 'en_US' )
			);
			self::assertIsArray( $offer );
			self::assertIsString( $offer['package'] ?? null );

			$self_extra = array(
				'plugin'      => 'ran-booster/ran-booster.php',
				'action'      => 'update',
				'type'        => 'plugin',
				'temp_backup' => array(
					'slug' => 'ran-booster',
					'dir'  => 'plugins',
				),
			);
			$upgrader   = (object) array(
				'bulk'           => true,
				'update_count'   => 1,
				'update_current' => 1,
			);

			$this->apply_wp_filter(
				'upgrader_package_options',
				array(
					'is_multi'   => true,
					'hook_extra' => $self_extra,
				)
			);
			$owned_archive = $this->apply_wp_filter( 'upgrader_pre_download', false, $offer['package'], $upgrader, $self_extra );
			self::assertIsString( $owned_archive );
			self::assertIsString( $wpdb->lock_value );

			$staged_root = $plugin_root . '/staged-tampered';
			$staged_dir  = $staged_root . '/ran-booster';
			$this->write_fixture_file(
				$staged_dir . '/ran-booster.php',
				"<?php\n/**\n * Plugin Name: RAN Booster\n * Version: 9.9.9\n * Update URI: https://github.com/RocketsAreNostalgic/ran-booster\n */\n"
			);

			self::assertNull( $this->apply_wp_filter( 'pre_unzip_file', null, $owned_archive, $staged_root, array(), 0.0 ) );
			self::assertTrue( $this->apply_wp_filter( 'upgrader_pre_install', true, $self_extra ) );

			$selected_source = $this->apply_wp_filter( 'upgrader_source_selection', $staged_dir, $staged_root, $upgrader, $self_extra );
			self::assertInstanceOf( \WP_Error::class, $selected_source, 'Tampered staged package must be rejected during upgrader_source_selection after upgrader_pre_install.' );
			self::assertSame( 'ran_wp_release_updater_staged_package_identity_invalid', $selected_source->get_error_code() );

			$pending = ( new \ReflectionProperty( $self_updater, 'pending_install' ) )->getValue( $self_updater );
			self::assertInstanceOf( \RAN\WPReleaseUpdater\V1\WordPress\PendingInstallState::class, $pending );
			self::assertFalse( $pending->staging_verified() );
			self::assertFalse( $pending->active() );
			self::assertNull( $wpdb->lock_value, 'Failed staging verification must release the updater lock.' );
			self::assertSame( 1, $wpdb->delete_count );
		} finally {
			$this->remove_directory_recursive( $plugin_root );
		}
	}

	private function load_wp_hook_runtime_shims( string $plugin_root ): void {
		require_once dirname( __DIR__ ) . '/Support/WPError.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/src/Contract/ReleaseVersion.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process defines the WordPress plugin root for the fixture.
		define( 'WP_PLUGIN_DIR', $plugin_root );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated process initializes WordPress hook globals.
		$GLOBALS['wp_filter'] = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated process initializes WordPress action counts.
		$GLOBALS['wp_actions'] = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated process initializes WordPress filter stack.
		$GLOBALS['wp_current_filter'] = array();

		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated process defines WordPress filter/environment doubles using the WP_Hook registry.
		eval(
			'function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool { return add_action( $hook, $callback, $priority, $accepted_args ); }'
			. 'function remove_filter( string $hook, callable $callback, int $priority = 10 ): bool { return remove_action( $hook, $callback, $priority ); }'
			. 'function apply_filters( string $hook, mixed $value, mixed ...$arguments ): mixed {'
			. '  $GLOBALS["wp_current_filter"][] = $hook;'
			. '  try {'
			. '    if ( ! isset( $GLOBALS["wp_filter"][ $hook ] ) ) { return $value; }'
			. '    $last = null;'
			. '    while ( true ) {'
			. '      $callbacks = $GLOBALS["wp_filter"][ $hook ]->callbacks ?? array();'
			. '      $pending = array_filter( array_keys( $callbacks ), static fn ( int $p ): bool => null === $last || $p > $last );'
			. '      if ( array() === $pending ) { return $value; }'
			. '      $last = min( $pending );'
			. '      foreach ( array_keys( $callbacks[ $last ] ) as $key ) {'
			. '        if ( ! isset( $GLOBALS["wp_filter"][ $hook ]->callbacks[ $last ][ $key ] ) ) { continue; }'
			. '        $entry = $GLOBALS["wp_filter"][ $hook ]->callbacks[ $last ][ $key ];'
			. '        $args = array_merge( array( $value ), $arguments );'
			. '        $value = call_user_func_array( $entry["function"], array_slice( $args, 0, (int) $entry["accepted_args"] ) );'
			. '      }'
			. '    }'
			. '  } finally { array_pop( $GLOBALS["wp_current_filter"] ); }'
			. '}'
			. 'function doing_filter( ?string $hook = null ): bool { return doing_action( $hook ); }'
			. 'function is_admin(): bool { return true; }'
			. 'function wp_doing_cron(): bool { return false; }'
			. 'function wp_doing_ajax(): bool { return false; }'
			. 'function is_multisite(): bool { return false; }'
			. 'function get_current_blog_id(): int { return 1; }'
			. 'function get_current_network_id(): int { return 1; }'
			. 'function get_theme_root(): string { return sys_get_temp_dir(); }'
			. 'function trailingslashit( string $value ): string { return rtrim( $value, "/\\\\" ) . "/"; }'
			. 'function ran_booster_table_name(): string { return "wp_ran_booster_packages"; }'
			. 'function get_filesystem_method(): string { return "direct"; }'
		);
	}

	/** @return object{prefix:string,options:string,last_error:string,last_result:list<object>,lock_value:?string,delete_count:int,site_key_reads:int} */
	private function create_recording_lock_wpdb(): object {
		return new class() {
			public string $prefix     = 'wp_';
			public string $options    = 'wp_options';
			public string $last_error = '';
			/** @var list<object> */
			public array $last_result  = array();
			public ?string $lock_value = null;
			public int $delete_count   = 0;
			public int $site_key_reads = 0;

			public function prepare( string $query, mixed ...$args ): string {
				if ( in_array( \RAN\Secrets\SiteKeyStore::OPTION_NAME, $args, true ) ) {
					++$this->site_key_reads;
				}
				$index = 0;
				return (string) preg_replace_callback(
					'/%[is]/',
					static function ( array $matches ) use ( $args, &$index ): string {
						$val = (string) ( $args[ $index++ ] ?? '' );

						return '%i' === $matches[0] ? $val : "'" . $val . "'";
					},
					$query
				);
			}

			public function query( string $sql ): int {
				if ( str_contains( $sql, \RAN\Secrets\SiteKeyStore::OPTION_NAME ) ) {
					$this->last_error  = '';
					$this->last_result = array();

					return 0;
				}
				if ( str_starts_with( $sql, 'INSERT IGNORE INTO ' ) && 1 === preg_match( "/VALUES \('auto_updater\.lock', '([^']+)', 'off'\)/", $sql, $match ) ) {
					if ( null !== $this->lock_value ) {
						return 0;
					}
					$this->lock_value = $match[1];

					return 1;
				}
				if ( str_starts_with( $sql, 'DELETE FROM ' ) && 1 === preg_match( "/CAST\(option_value AS BINARY\) = '([^']+)'/", $sql, $match ) ) {
					if ( null !== $this->lock_value && hash_equals( $this->lock_value, $match[1] ) ) {
						$this->lock_value = null;
						++$this->delete_count;

						return 1;
					}

					return 0;
				}

				return 0;
			}

			public function get_row( string $sql ): ?object {
				if ( str_contains( $sql, 'auto_updater.lock' ) && null !== $this->lock_value ) {
					return (object) array( 'option_value' => $this->lock_value );
				}

				return null;
			}

			/**
			 * @param mixed $sql
			 * @return list<object>
			 */
			public function get_results( mixed $sql ): array {
				unset( $sql );

				return array();
			}
		};
	}

	private function load_extension_http_shims(
		string $repo_locator,
		string $repo_id,
		string $release_version,
		string $asset_sha256,
		string $canonical_uri
	): void {
		$tag         = 'v' . $release_version;
		$release_obj = array(
			'id'           => 9001,
			'draft'        => false,
			'prerelease'   => str_contains( $release_version, '-' ),
			'immutable'    => true,
			'published_at' => '2026-01-01T00:00:00Z',
			'tag_name'     => $tag,
			'html_url'     => $canonical_uri . '/releases/tag/' . $tag,
			'assets'       => array(
				array(
					'id'           => 9002,
					'name'         => 'ran-booster-bitbucket-' . $release_version . '.zip',
					'size'         => 2048,
					'state'        => 'uploaded',
					'content_type' => 'application/zip',
					'digest'       => 'sha256:' . $asset_sha256,
				),
			),
		);
		$base_url    = 'https://api.github.com/repos/' . $repo_locator;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Isolated process records stubbed GitHub API traffic.
		$GLOBALS['ran_booster_test_http_requests'] = array();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Isolated process supplies deterministic GitHub API fixtures for extension discovery.
		$GLOBALS['ran_booster_test_http_responses'] = array(
			$base_url . '/releases?per_page=20&page=1'     => array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Isolated process builds deterministic GitHub API fixture payloads without wp_json_encode().
				'body'     => (string) json_encode( array( $release_obj ) ),
			),
			$base_url                                      => array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Isolated process builds deterministic GitHub API fixture payloads without wp_json_encode().
				'body'     => (string) json_encode(
					array(
						'id'        => (int) $repo_id,
						'full_name' => $repo_locator,
						'html_url'  => $canonical_uri,
					)
				),
			),
			$base_url . '/releases/9001'                   => array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Isolated process builds deterministic GitHub API fixture payloads without wp_json_encode().
				'body'     => (string) json_encode( $release_obj ),
			),
			$base_url . '/commits/' . rawurlencode( $tag ) => array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				'body'     => str_repeat( 'c', 40 ),
			),
		);

		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated process defines WordPress plugin-list and HTTP API doubles for extension discovery.
		eval(
			'function is_wp_error( mixed $thing ): bool { return $thing instanceof \WP_Error; }'
			. 'function get_plugins(): array { return array( "ran-booster-bitbucket/ran-booster-bitbucket.php" => array( "Name" => "Bitbucket Cloud", "Version" => "0.0.1" ) ); }'
			. 'function is_plugin_active( string $plugin ): bool { return "ran-booster-bitbucket/ran-booster-bitbucket.php" === $plugin; }'
			. 'function wp_safe_remote_get( string $url, array $args = array() ): array { unset( $args ); $GLOBALS["ran_booster_test_http_requests"][] = $url; return $GLOBALS["ran_booster_test_http_responses"][ $url ] ?? array( "response" => array( "code" => 404 ), "headers" => array(), "body" => "{}" ); }'
			. 'function wp_remote_retrieve_response_code( array $response ): int { return (int) ( $response["response"]["code"] ?? 0 ); }'
			. 'function wp_remote_retrieve_header( array $response, string $header ): string { return (string) ( $response["headers"][ strtolower( $header ) ] ?? "" ); }'
			. 'function wp_remote_retrieve_body( array $response ): string { return (string) ( $response["body"] ?? "" ); }'
		);
	}

	private function create_fixture_plugin_zip( string $zip_path, string $entry_path, string $contents ): string {
		$zip = new \ZipArchive();
		self::assertTrue( $zip->open( $zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );
		self::assertTrue( $zip->addFromString( $entry_path, $contents ) );
		self::assertTrue( $zip->close() );

		return $zip_path;
	}

	private function create_standalone_native_updater(
		string $installed_dir,
		string $installed_identity,
		string $repo_locator,
		string $repo_id,
		string $plugin_name,
		object $wpdb,
		?string $release_zip = null
	): \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater {
		$canonical_uri = 'https://github.com/' . $repo_locator;
		$descriptor    = null;
		if ( is_string( $release_zip ) ) {
			$sha256 = hash_file( 'sha256', $release_zip );
			$size   = filesize( $release_zip );
			self::assertIsString( $sha256 );
			self::assertIsInt( $size );
			$descriptor = \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor::create(
				array(
					'artifact_filename'          => basename( $release_zip ),
					'artifact_identity'          => 'asset-200',
					'artifact_sha256'            => $sha256,
					'artifact_size'              => $size,
					'assurance_facts'            => array(
						'exact_artifact_identity'       => true,
						'exact_commit_identity'         => true,
						'exact_reacquisition_supported' => true,
						'exact_release_identity'        => true,
						'publication_immutable'         => true,
						'provenance_verified'           => false,
						'repository_identity_stable'    => true,
						'trusted_digest_source'         => true,
					),
					'canonical_update_uri'       => $canonical_uri,
					'channel'                    => 'stable',
					'commit_identity'            => str_repeat( 'b', 40 ),
					'installed_package_identity' => $installed_identity,
					'prerelease'                 => false,
					'provider_code'              => 'github',
					'release_identity'           => 'rel-200',
					'repository_identity'        => $repo_id,
					'repository_locator'         => $repo_locator,
					'tag'                        => 'v2.0.0',
					'target_type'                => 'plugin',
					'version'                    => '2.0.0',
				)
			);
		}
		$adapter = new class( $release_zip, $descriptor ) implements \RAN\WPReleaseUpdater\V1\Contract\ReleaseAdapter {
			public function __construct(
				private ?string $release_zip,
				private ?\RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor $descriptor
			) {
			}

			public function list_releases( array $conditional = array() ): array {
				unset( $conditional );

				return array(
					'not_modified'     => false,
					'search_exhausted' => false,
					'candidates'       => null === $this->descriptor
						? array()
						: array(
							array(
								'release_identity' => 'rel-200',
								'tag'              => 'v2.0.0',
								'version'          => '2.0.0',
							),
						),
				);
			}

			public function inspect( string $release_identity, ?string $expected_tag = null ): \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor {
				unset( $release_identity, $expected_tag );
				if ( null === $this->descriptor ) {
					throw new \RuntimeException( 'Not used in this test.' );
				}

				return $this->descriptor;
			}

			public function acquire( \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor $descriptor ): \RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact {
				if ( null === $this->release_zip ) {
					throw new \RuntimeException( 'Not used in this test.' );
				}
				$copy = dirname( $this->release_zip ) . '/acquired-' . bin2hex( random_bytes( 6 ) ) . '.zip';
				copy( $this->release_zip, $copy );
				$identity = \RAN\WPReleaseUpdater\V1\Archive\FileCustody::identity( $copy );
				if ( null === $identity ) {
					throw new \RuntimeException( 'Unable to stat acquired fixture archive.' );
				}

				return new \RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact(
					$copy,
					$descriptor->to_array()['artifact_sha256'],
					$identity
				);
			}
		};

		$updater = \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::from_configuration(
			array(
				'headers'                    => array(
					'Author'      => 'Test Author',
					'Description' => 'Test plugin.',
					'Name'        => $plugin_name,
					'PluginURI'   => $canonical_uri,
					'RequiresPHP' => '8.2',
					'RequiresWP'  => '6.5',
					'UpdateURI'   => $canonical_uri,
					'Version'     => '1.0.0',
				),
				'installed_directory'        => $installed_dir,
				'installed_package_identity' => $installed_identity,
				'policy'                     => 'manual',
				'target_type'                => 'plugin',
				'update_uri'                 => $canonical_uri,
			),
			array(
				'canonical_repository_locator' => $repo_locator,
				'canonical_update_uri'         => $canonical_uri,
				'installed_package_identity'   => $installed_identity,
				'maximum_artifact_bytes'       => 52428800,
				'network_id'                   => 1,
				'php_runtime_version'          => PHP_VERSION,
				'provider_code'                => 'github',
				'release_channel'              => 'stable',
				'stable_repository_identity'   => $repo_id,
				'target_type'                  => 'plugin',
				'theme_template'               => '',
				'update_policy'                => 'manual',
				'wordpress_runtime_version'    => '7.0',
			),
			$adapter,
			$wpdb,
			array(
				'archive_root'               => basename( $installed_dir ),
				'configuration_update_uri'   => $canonical_uri,
				'header_file'                => basename( $installed_identity ),
				'installed_package_identity' => $installed_identity,
				'maximum_artifact_bytes'     => 52428800,
				'metadata_name'              => $plugin_name,
				'offer_update_uri'           => $canonical_uri,
				'php_runtime_version'        => PHP_VERSION,
				'provider_code'              => 'github',
				'repository_identity'        => $repo_id,
				'repository_locator'         => $repo_locator,
				'staged_package_update_uri'  => $canonical_uri,
				'target_type'                => 'plugin',
				'theme_template'             => '',
				'wordpress_runtime_version'  => '7.0',
			),
			operation_guard: static fn (): bool => true
		);
		self::assertInstanceOf( \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::class, $updater );

		return $updater;
	}

	private function write_fixture_file( string $path, string $contents ): void {
		$directory = dirname( $path );
		if ( ! is_dir( $directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated fixture directory in sys_get_temp_dir().
			mkdir( $directory, 0700, true );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated fixture file in sys_get_temp_dir().
		file_put_contents( $path, $contents );
	}

	/** @param non-empty-string $hook */
	private function apply_wp_filter( string $hook, mixed $value, mixed ...$args ): mixed {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Dispatches WordPress-owned lifecycle hooks in isolated test process.
		return apply_filters( $hook, $value, ...$args );
	}

	/** @param non-empty-string $hook */
	private function do_wp_action( string $hook, mixed ...$args ): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Dispatches WordPress-owned lifecycle hooks in isolated test process.
		do_action( $hook, ...$args );
	}

	private function remove_directory_recursive( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			if ( $item->isDir() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test fixture cleanup in sys_get_temp_dir().
				rmdir( $item->getPathname() );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup in sys_get_temp_dir().
				unlink( $item->getPathname() );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test fixture cleanup in sys_get_temp_dir().
		rmdir( $directory );
	}

	/** @return array{hook:string,callback:callable,priority:int,acceptedArgs:int} */
	private function hook_entry( string $hook, int $priority ): array {
		$matches = array_values(
			array_filter(
				$GLOBALS['ran_booster_runtime_actions'],
				static function ( array $entry ) use ( $hook, $priority ): bool {
					$entry_hook     = $entry['hook'] ?? null;
					$entry_priority = $entry['priority'] ?? null;

					return $entry_hook === $hook && $entry_priority === $priority;
				}
			)
		);
		self::assertCount( 1, $matches, 'Expected one registration for ' . $hook );

		return $matches[0];
	}

	/**
	 * Dispatches registered filter callbacks in ascending priority order, matching WP_Hook:
	 * callbacks added at a higher priority during dispatch run in the same pass, while
	 * callbacks added at a priority already passed do not.
	 */
	private function apply_filters_in_priority_order( string $hook, mixed $value ): mixed {
		$current_priority = null;
		while ( true ) {
			/** @var list<array{hook:string,callback:callable,priority:int,acceptedArgs:int}> $entries */
			$entries    = is_array( $GLOBALS['ran_booster_runtime_actions'] ?? null ) ? $GLOBALS['ran_booster_runtime_actions'] : array();
			$priorities = array();
			foreach ( $entries as $entry ) {
				if ( $hook !== $entry['hook'] ) {
					continue;
				}
				if ( null !== $current_priority && $entry['priority'] <= $current_priority ) {
					continue;
				}
				$priorities[ $entry['priority'] ] = $entry['priority'];
			}
			if ( array() === $priorities ) {
				return $value;
			}
			sort( $priorities, SORT_NUMERIC );
			$current_priority = $priorities[0];
			foreach ( $entries as $entry ) {
				if ( $hook === $entry['hook'] && $current_priority === $entry['priority'] ) {
					$value = ( $entry['callback'] )( $value );
				}
			}
		}
	}

	private function load_runtime_shims(
		bool $is_admin,
		bool $doing_cron,
		bool $doing_ajax,
		bool $define_cron_function = true,
		bool $define_ajax_function = true
	): void {
		require_once __DIR__ . '/ManagedReleaseRuntimeWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WPError.php';
		require_once dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/src/Contract/ReleaseVersion.php';
		$GLOBALS['ran_booster_runtime_actions'] = array();
		$GLOBALS['ran_booster_ctx_is_admin']    = $is_admin;
		$GLOBALS['ran_booster_ctx_doing_cron']  = $doing_cron;
		$GLOBALS['ran_booster_ctx_doing_ajax']  = $doing_ajax;

		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated process defines the exact WordPress context predicates under test.
		eval( 'function is_admin(): bool { return true === ( $GLOBALS["ran_booster_ctx_is_admin"] ?? false ); }' );
		if ( $define_cron_function ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated process defines the exact WordPress context predicates under test.
			eval( 'function wp_doing_cron(): bool { return true === ( $GLOBALS["ran_booster_ctx_doing_cron"] ?? false ); }' );
		}
		if ( $define_ajax_function ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated process defines the exact WordPress context predicates under test.
			eval( 'function wp_doing_ajax(): bool { return true === ( $GLOBALS["ran_booster_ctx_doing_ajax"] ?? false ); }' );
		}
	}

	/**
	 * @param callable():void|null $on_target_created
	 * @return array{
	 *   registrar: ManagedReleaseTargetRegistrar,
	 *   counts: array{plugin_list:int,theme_list:int,guard_queries:int,config_reads:int,created_targets:int}
	 * }
	 */
	private function build_harness(
		int $target_count,
		bool $include_branch_packages = false,
		bool $include_unauthorized_release = false,
		?callable $on_target_created = null
	): array {
		$counts      = array(
			'plugin_list'     => 0,
			'theme_list'      => 0,
			'guard_queries'   => 0,
			'config_reads'    => 0,
			'created_targets' => 0,
		);
		$plugins     = array();
		$themes      = array();
		$all_plugins = array();
		$all_themes  = array();
		$configs     = array();
		$rows        = array();

		for ( $index = 1; $index <= $target_count; ++$index ) {
			$is_plugin  = 1 === $index % 2;
			$type       = $is_plugin ? 'plugin' : 'theme';
			$slug       = $is_plugin ? 'plugin-' . $index : 'theme-' . $index;
			$identifier = $is_plugin ? $slug . '/' . $slug . '.php' : $slug;
			$repo_id    = (string) ( 100000 + $index );
			$package    = $this->stub_package( $identifier, $slug, $repo_id, $index );
			if ( $is_plugin ) {
				$plugins[ $identifier ]              = $package;
				$all_plugins[ $identifier ]          = $package;
				$configs[ "plugin\0" . $identifier ] = new ManagedReleaseConfiguration( $slug, $slug . '.php' );
			} else {
				$themes[ $identifier ]              = $package;
				$all_themes[ $identifier ]          = $package;
				$configs[ "theme\0" . $identifier ] = new ManagedReleaseConfiguration( $slug, 'style.css' );
			}
			$rows[ $type . "\0" . $identifier ] = (object) array(
				'type'                   => $is_plugin ? '1' : '2',
				'package'                => $identifier,
				'source'                 => PackageSource::RELEASE_ASSET->value,
				'provider'               => 'gh',
				'provider_repository_id' => $repo_id,
			);
		}
		if ( $include_branch_packages ) {
			$branch_plugin                                   = $this->stub_package( 'branch-plugin/branch-plugin.php', 'branch-plugin', '200001', 901, PackageSource::BRANCH );
			$branch_theme                                    = $this->stub_package( 'branch-theme', 'branch-theme', '200002', 902, PackageSource::BRANCH );
			$all_plugins['branch-plugin/branch-plugin.php']  = $branch_plugin;
			$all_themes['branch-theme']                      = $branch_theme;
			$rows["plugin\0branch-plugin/branch-plugin.php"] = (object) array(
				'type'                   => '1',
				'package'                => 'branch-plugin/branch-plugin.php',
				'source'                 => PackageSource::BRANCH->value,
				'provider'               => 'gh',
				'provider_repository_id' => '200001',
			);
			$rows["theme\0branch-theme"]                     = (object) array(
				'type'                   => '2',
				'package'                => 'branch-theme',
				'source'                 => PackageSource::BRANCH->value,
				'provider'               => 'gh',
				'provider_repository_id' => '200002',
			);
		}
		if ( $include_unauthorized_release ) {
			$unauthorized = $this->stub_package( 'unauthorized-release/unauthorized-release.php', 'unauthorized-release', '200003', 903 );
			$all_plugins['unauthorized-release/unauthorized-release.php']  = $unauthorized;
			$rows["plugin\0unauthorized-release/unauthorized-release.php"] = (object) array(
				'type'                   => '1',
				'package'                => 'unauthorized-release/unauthorized-release.php',
				'source'                 => PackageSource::RELEASE_ASSET->value,
				'provider'               => 'gh',
				'provider_repository_id' => '200003',
			);
		}

		$plugin_repo = $this->createStub( PluginRepository::class );
		$plugin_repo->method( 'all_deployment_plugins' )->willReturnCallback(
			static function ( ?PackageSource $source = null ) use ( &$counts, $plugins, $all_plugins ): array {
				if ( PackageSource::RELEASE_ASSET === $source ) {
					++$counts['plugin_list'];
					return $plugins;
				}
				return $all_plugins;
			}
		);
		$plugin_repo->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function ( string $identifier ) use ( $all_plugins ): Package {
				if ( isset( $all_plugins[ $identifier ] ) ) {
					return $all_plugins[ $identifier ];
				}
				throw new PluginNotFound( 'Not found' );
			}
		);

		$theme_repo = $this->createStub( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturnCallback(
			static function ( ?PackageSource $source = null ) use ( &$counts, $themes, $all_themes ): array {
				if ( PackageSource::RELEASE_ASSET === $source ) {
					++$counts['theme_list'];
					return $themes;
				}
				return $all_themes;
			}
		);
		$theme_repo->method( 'booster_theme_from_stylesheet' )->willReturnCallback(
			static function ( string $identifier ) use ( $all_themes ): Package {
				if ( isset( $all_themes[ $identifier ] ) ) {
					return $all_themes[ $identifier ];
				}
				throw new ThemeNotFound( 'Not found' );
			}
		);

		$store = new class( $configs, $counts ) extends \RAN\WordPress\ManagedReleaseStore {
			/**
			 * @param array<string, ManagedReleaseConfiguration> $configurations
			 * @param array{plugin_list:int,theme_list:int,guard_queries:int,config_reads:int,created_targets:int} $counts
			 */
			public function __construct(
				private array $configurations,
				private array &$counts
			) {
			}

			public function configuration( string $type, string $identifier ): ?ManagedReleaseConfiguration {
				++$this->counts['config_reads'];

				return $this->configurations[ $type . "\0" . $identifier ] ?? null;
			}
		};

		$guard_db = new class( $rows, $counts ) {
			public string $last_error = '';

			/**
			 * @param array<string, \stdClass> $rows
			 * @param array{plugin_list:int,theme_list:int,guard_queries:int,config_reads:int,created_targets:int} $counts
			 */
			public function __construct(
				private array $rows,
				private array &$counts
			) {
			}

			/** @return array<array-key, mixed> */
			public function prepare( string $query, mixed ...$arguments ): array {
				unset( $query );

				return $arguments;
			}

			/**
			 * @param array<array-key, mixed> $arguments
			 * @return list<object>
			 */
			public function get_results( array $arguments ): array {
				++$this->counts['guard_queries'];

				return array_values(
					array_filter(
						$this->rows,
						static fn ( \stdClass $row ): bool => $row->provider === $arguments[1] && $row->provider_repository_id === $arguments[2]
					)
				);
			}
		};

		$providers = new ProviderRegistry(
			array(
				new RuntimeReleaseProvider(
					target_factory: static function ( mixed ...$options ) use ( &$counts, $on_target_created ): object {
						unset( $options );
						++$counts['created_targets'];
						if ( null !== $on_target_created ) {
							$on_target_created();
						}

						return new RuntimeUpdaterFacade();
					}
				),
			)
		);
		$providers->seal();

		$registrar = new ManagedReleaseTargetRegistrar(
			$plugin_repo,
			$theme_repo,
			$store,
			$this->createStub( WordPressUpdaterLock::class ),
			$providers,
			new RepositorySourceGuard( $guard_db, $this->createStub( Database::class ) ),
			self_plugin_identifier: 'ran-booster/ran-booster.php',
			release_bridge: RuntimeReleaseProvider::bridge( $providers )
		);

		return array(
			'registrar' => $registrar,
			'counts'    => &$counts,
		);
	}

	private function stub_package(
		string $identifier,
		string $slug,
		string $repository_id,
		int $index,
		PackageSource $source = PackageSource::RELEASE_ASSET
	): Package {
		$package = $this->createStub( \RAN\AbstractPackage::class );
		$uuid    = sprintf( '11111111-1111-4111-8111-%012d', $index );
		$package->method( 'get_adoption_token' )->willReturn( 'gh:' . $repository_id . ':' . $uuid );
		$package->method( 'get_identifier' )->willReturn( $identifier );
		$package->method( 'get_slug' )->willReturn( $slug );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::MANUAL );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_source_revision' )->willReturn( 1 );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_repository' )->willReturn(
			new ManagedRepository( 'gh', 'owner/' . $slug, $repository_id, 'main' )
		);
		$package->method( 'get_provider_repository_id' )->willReturn( $repository_id );
		$package->method( 'get_credential_id' )->willReturn( '' );
		$package->method( 'get_private' )->willReturn( false );
		$package->method( 'get_version' )->willReturn( '1.0.0' );
		$package->method( 'get_subdirectory' )->willReturn( null );

		return $package;
	}
}
