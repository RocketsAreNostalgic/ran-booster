<?php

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
use RAN\Storage\CredentialUsageConnection;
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
		$provider  = new BoosterServiceProvider(
			static fn ( \RAN\RepositoryProvider\ProviderSecretPolicyCatalog $policies ): SecretsFile => new SecretsFile( '/tmp/ran-booster-unused-secrets.json', provider_policies: $policies )
		);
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
			new RepositorySourceGuard( $guard_db, $this->createStub( Database::class ) )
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
			new RepositorySourceGuard( $guard_db, $this->createStub( Database::class ) )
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

	public function test_link_only_adoption_invalidates_registrar_offer_cache_in_same_request(): void {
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
			$guard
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
			new RepositorySourceGuard( $guard_db, $this->createStub( Database::class ) )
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
		$usage_db    = new class() implements CredentialUsageConnection {
			public string $last_error = '';
			public function prepare( string $query, mixed ...$arguments ): mixed {
				unset( $arguments );
				return $query;
			}
			public function get_results( string $query ): mixed {
				unset( $query );
				return array();
			}
			public function get_var( string $query ): mixed {
				unset( $query );
				return '0';
			}
			public function query( string $query ): mixed {
				return str_starts_with( $query, 'UPDATE ' ) ? 2 : true;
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
			new RepositorySourceGuard( $guard_db, $this->createStub( Database::class ) )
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
			self_plugin_identifier: 'ran-booster/ran-booster.php'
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
