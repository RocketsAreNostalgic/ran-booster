<?php
/**
 * Request-context, deferred registration, offer-cache invalidation, and post-self-update guard tests for ManagedReleaseTargetRegistrar.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use FilesystemIterator;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Admin\ExtensionsController;
use RAN\Booster;
use RAN\BoosterServiceProvider;
use RAN\Dashboard;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageMutationGuard;
use RAN\Internal\CoreContainer;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Portability\WpPusherCoexistencePolicy;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SiteKeyStore;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\Troubleshooting\InstallationFacts;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\ReleaseRecheck;
use RAN\WordPress\ReleaseUpdaterBootstrap;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPReleaseUpdater\V1\Archive\TemporaryArtifact;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseAdapter;
use RAN\WPReleaseUpdater\V1\Dependency\TemporaryArchive;
use RAN\WPReleaseUpdater\V1\WordPress\InstallAttempt;
use RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use stdClass;
use WP_Error;
use ZipArchive;

/** Verifies ManagedReleaseTargetRegistrar request-context gating, deferred registration, offer caching, and self-update guards. */
final class ManagedReleaseTargetRegistrarContextTest extends TestCase {

	private const string SELF_PLUGIN     = 'ran-booster/ran-booster.php';
	private const string SELF_REPO       = 'RocketsAreNostalgic/ran-booster';
	private const string SELF_UPDATE_URI = 'https://github.com/RocketsAreNostalgic/ran-booster';
	private const array SELF_HOOK_EXTRA  = array(
		'plugin'      => self::SELF_PLUGIN,
		'action'      => 'update',
		'type'        => 'plugin',
		'temp_backup' => array(
			'slug' => 'ran-booster',
			'dir'  => 'plugins',
		),
	);

	/** @return iterable<string, array{string, string, bool, bool}> */
	public static function constant_update_context_provider(): iterable {
		yield 'cron constant' => array( 'cron_constant', 'DOING_CRON', false, true );
		yield 'ajax constant' => array( 'ajax_constant', 'DOING_AJAX', true, false );
		yield 'wp-cli' => array( 'wp_cli', 'WP_CLI', true, true );
		yield 'xmlrpc' => array( 'xmlrpc', 'XMLRPC_REQUEST', true, true );
		yield 'alternate cron' => array( 'alternate_cron', 'ALTERNATE_WP_CRON', true, true );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_public_frontend_defers_registration_until_transient_or_rest_request(): void {
		$this->load_runtime_shims( is_admin: false, doing_cron: false, doing_ajax: false );

		// 1) Front-end requests skip target DB reads across target scales while keeping mutation fences active.
		foreach ( array(
			'zero targets' => 0,
			'one target'   => 1,
			'ten targets'  => 10,
		) as $label => $target_count ) {
			$GLOBALS['ran_booster_runtime_actions'] = array();
			$harness                                = $this->build_harness( $target_count );
			$harness['registrar']->register();

			$this->assert_zero_registration_counts( $harness, $label );

			$hooks = array_column( $GLOBALS['ran_booster_runtime_actions'], 'hook' );
			foreach ( array(
				'upgrader_pre_download',
				'upgrader_pre_install',
				'upgrader_process_complete',
				'site_transient_update_plugins',
				'site_transient_update_themes',
				'rest_pre_dispatch',
				'rest_api_init',
			) as $required_hook ) {
				self::assertContains( $required_hook, $hooks, $label );
			}
			self::assertNotContains( 'ran_wp_release_updater_check_started_v1', $hooks, $label );
			self::assertNotContains( 'ran_wp_release_updater_check_completed_v1', $hooks, $label );

			$unmanaged_extra = array(
				'action' => 'update',
				'type'   => 'plugin',
				'plugin' => 'unmanaged/unmanaged.php',
			);
			self::assertFalse( $harness['registrar']->authorize_native_download( false, 'unmanaged.zip', new stdClass(), $unmanaged_extra ), $label );
			self::assertTrue( $harness['registrar']->fence_native_mutation( true, $unmanaged_extra ), $label );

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
					'plugin' => self::SELF_PLUGIN,
				)
			);
			self::assertFalse( $core_bulk, $label );

			if ( 0 < $target_count ) {
				$managed_extra = array(
					'action' => 'update',
					'type'   => 'plugin',
					'plugin' => 'plugin-1/plugin-1.php',
				);
				$download      = $harness['registrar']->authorize_native_download( false, 'managed.zip', new stdClass(), $managed_extra );
				$install       = $harness['registrar']->fence_native_mutation( true, $managed_extra );
				self::assertInstanceOf( WP_Error::class, $download, $label );
				self::assertSame( 'ran_booster_native_update_authority_changed', $download->get_error_code(), $label );
				self::assertInstanceOf( WP_Error::class, $install, $label );
				self::assertSame( 'ran_booster_native_update_authority_changed', $install->get_error_code(), $label );
			}
		}

		// 2) Lazy transient read registers targets once before priority 10 and suppresses branch/unauthorized offers.
		$GLOBALS['ran_booster_runtime_actions'] = array();
		$updater_filter_runs                    = array(
			'registered'  => 0,
			'plugin_runs' => 0,
			'theme_runs'  => 0,
		);
		$register_offer_blocker                 = static function ( string $hook, string $counter_key, string $blocked_key ) use ( &$updater_filter_runs ): void {
			add_filter(
				$hook,
				static function ( mixed $transient ) use ( &$updater_filter_runs, $counter_key, $blocked_key ): mixed {
					++$updater_filter_runs[ $counter_key ];
					if ( is_object( $transient ) && isset( $transient->response ) && is_array( $transient->response ) ) {
						unset( $transient->response[ $blocked_key ] );
					}

					return $transient;
				},
				10
			);
		};
		$lazy_harness                           = $this->build_harness(
			2,
			include_branch_packages: true,
			include_unauthorized_release: true,
			on_target_created: static function () use ( &$updater_filter_runs, $register_offer_blocker ): void {
				if ( 0 !== $updater_filter_runs['registered'] ) {
					return;
				}
				$updater_filter_runs['registered'] = 1;
				$register_offer_blocker( 'site_transient_update_plugins', 'plugin_runs', 'updater-blocked/updater-blocked.php' );
				$register_offer_blocker( 'site_transient_update_themes', 'theme_runs', 'updater-blocked-theme' );
			}
		);
		$lazy_harness['registrar']->register();
		$this->assert_zero_registration_counts( $lazy_harness, 'lazy before read' );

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
		self::assertArrayNotHasKey( 'updater-blocked/updater-blocked.php', $filtered_plugins->response );
		self::assertArrayNotHasKey( 'branch-plugin/branch-plugin.php', $filtered_plugins->response );
		self::assertArrayNotHasKey( 'unauthorized-release/unauthorized-release.php', $filtered_plugins->response );
		self::assertArrayHasKey( 'plugin-1/plugin-1.php', $filtered_plugins->response );
		self::assertArrayHasKey( 'unrelated/unrelated.php', $filtered_plugins->response );
		self::assertSame( 1, $lazy_harness['counts']['plugin_list'] );
		self::assertSame( 1, $lazy_harness['counts']['theme_list'] );
		self::assertSame( 2, $lazy_harness['counts']['created_targets'] );

		$lazy_hooks = array_column( $GLOBALS['ran_booster_runtime_actions'], 'hook' );
		self::assertContains( 'ran_wp_release_updater_check_started_v1', $lazy_hooks );
		self::assertContains( 'ran_wp_release_updater_check_completed_v1', $lazy_hooks );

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
		self::assertArrayNotHasKey( 'branch-theme', $filtered_themes->response );
		self::assertArrayHasKey( 'theme-2', $filtered_themes->response );
		self::assertArrayHasKey( 'unrelated-theme', $filtered_themes->response );
		self::assertSame( 1, $lazy_harness['counts']['plugin_list'] );
		self::assertSame( 1, $lazy_harness['counts']['theme_list'] );
		self::assertSame( 2, $lazy_harness['counts']['created_targets'] );

		// 3) Deferred REST hooks stay zero-query before REST_REQUEST and register once after REST_REQUEST is defined.
		$GLOBALS['ran_booster_runtime_actions'] = array();
		$rest_dispatch_harness                  = $this->build_harness( 4 );
		$rest_dispatch_harness['registrar']->register();
		$rest_init_a     = $this->hook_entry( 'rest_api_init', 1 );
		$rest_dispatch_a = $this->hook_entry( 'rest_pre_dispatch', PHP_INT_MIN );
		self::assertSame( 0, $rest_init_a['acceptedArgs'] );

		$sentinel = new stdClass();
		$rest_init_a['callback']();
		self::assertSame( $sentinel, $rest_dispatch_a['callback']( $sentinel ) );
		$this->assert_zero_registration_counts( $rest_dispatch_harness, 'early rest_api_init' );

		// Register a second deferred registrar before defining REST_REQUEST to exercise direct rest_api_init activation.
		$GLOBALS['ran_booster_runtime_actions'] = array();
		$rest_init_harness                      = $this->build_harness( 4 );
		$rest_init_harness['registrar']->register();
		$rest_init_b     = $this->hook_entry( 'rest_api_init', 1 );
		$rest_dispatch_b = $this->hook_entry( 'rest_pre_dispatch', PHP_INT_MIN );

		self::define_runtime_constant( 'REST_REQUEST', true );

		$GLOBALS['ran_booster_runtime_actions'] = array();
		self::assertSame( $sentinel, $rest_dispatch_a['callback']( $sentinel ) );
		self::assertSame( 1, $rest_dispatch_harness['counts']['plugin_list'], 'rest_pre_dispatch recovery' );
		self::assertSame( 1, $rest_dispatch_harness['counts']['theme_list'], 'rest_pre_dispatch recovery' );
		self::assertSame( 4, $rest_dispatch_harness['guard_db']->reads, 'rest_pre_dispatch recovery' );
		self::assertSame( 4, $rest_dispatch_harness['counts']['config_reads'], 'rest_pre_dispatch recovery' );
		self::assertSame( 4, $rest_dispatch_harness['counts']['created_targets'], 'rest_pre_dispatch recovery' );

		$rest_hooks = array_column( $GLOBALS['ran_booster_runtime_actions'], 'hook' );
		self::assertContains( 'ran_wp_release_updater_check_started_v1', $rest_hooks );
		self::assertContains( 'ran_wp_release_updater_check_completed_v1', $rest_hooks );

		self::assertSame( $sentinel, $rest_dispatch_a['callback']( $sentinel ) );
		$rest_init_a['callback']();
		self::assertSame( 1, $rest_dispatch_harness['counts']['plugin_list'], 'rest_pre_dispatch idempotent' );
		self::assertSame( 4, $rest_dispatch_harness['counts']['created_targets'], 'rest_pre_dispatch idempotent' );

		$rest_init_b['callback']();
		self::assertSame( 1, $rest_init_harness['counts']['plugin_list'], 'rest_api_init' );
		self::assertSame( 1, $rest_init_harness['counts']['theme_list'], 'rest_api_init' );
		self::assertSame( 4, $rest_init_harness['counts']['created_targets'], 'rest_api_init' );
		self::assertSame( $sentinel, $rest_dispatch_b['callback']( $sentinel ) );
		self::assertSame( 1, $rest_init_harness['counts']['plugin_list'], 'rest_api_init idempotent' );
		self::assertSame( 4, $rest_init_harness['counts']['created_targets'], 'rest_api_init idempotent' );

		// 4) With REST_REQUEST already defined at register(), targets register eagerly without deferred REST hooks.
		$GLOBALS['ran_booster_runtime_actions'] = array();
		$eager_rest_harness                     = $this->build_harness( 2 );
		$eager_rest_harness['registrar']->register();
		$this->assert_eager_update_capable_registration( $eager_rest_harness, 'rest_constant' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_update_capable_function_contexts_and_service_provider_database_wiring(): void {
		$this->load_runtime_shims( is_admin: false, doing_cron: false, doing_ajax: false );

		// BoosterServiceProvider shares its request-local Database lifecycle with the registrar's RepositorySourceGuard.
		$this->set_wpdb_global( (object) array( 'prefix' => 'wp_' ) );
		$container = new CoreContainer();
		$runtime   = new Booster( $container );
		( new BoosterServiceProvider() )->register( $container, $runtime, new stdClass(), self::SELF_PLUGIN, array( 'version' => '1.0.0-beta.51' ) );

		$database     = $container->make( Database::class );
		$registrar    = $container->make( ManagedReleaseTargetRegistrar::class );
		$source_guard = ( new ReflectionProperty( ManagedReleaseTargetRegistrar::class, 'source_guard' ) )->getValue( $registrar );
		self::assertInstanceOf( RepositorySourceGuard::class, $source_guard );
		self::assertSame( $database, ( new ReflectionProperty( RepositorySourceGuard::class, 'lifecycle' ) )->getValue( $source_guard ) );
		unset( $GLOBALS['wpdb'] );

		// Function-backed update-capable contexts each register all eligible targets independently.
		foreach ( array(
			'admin'         => array( true, false, false ),
			'cron_function' => array( false, true, false ),
			'ajax_function' => array( false, false, true ),
		) as $context => list( $is_admin, $doing_cron, $doing_ajax ) ) {
			$GLOBALS['ran_booster_runtime_actions'] = array();
			$GLOBALS['ran_booster_ctx_is_admin']    = $is_admin;
			$GLOBALS['ran_booster_ctx_doing_cron']  = $doing_cron;
			$GLOBALS['ran_booster_ctx_doing_ajax']  = $doing_ajax;

			$harness = $this->build_harness( 2 );
			$harness['registrar']->register();
			$this->assert_eager_update_capable_registration( $harness, $context );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'constant_update_context_provider' )]
	public function test_update_capable_constant_contexts_register_all_eligible_targets(
		string $context,
		string $constant,
		bool $define_cron_function,
		bool $define_ajax_function
	): void {
		$this->load_runtime_shims(
			is_admin: false,
			doing_cron: false,
			doing_ajax: false,
			define_cron_function: $define_cron_function,
			define_ajax_function: $define_ajax_function
		);
		self::define_runtime_constant( $constant, true );

		$harness = $this->build_harness( 2 );
		$harness['registrar']->register();
		$this->assert_eager_update_capable_registration( $harness, $context );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_unsupported_multisite_bootstrap_skips_plugin_header_reads(): void {
		self::define_runtime_constant( 'WPINC', 'wp-includes' );
		self::define_runtime_constant( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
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

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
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

		$dashboard = ( new ReflectionClass( Dashboard::class ) )->newInstanceWithoutConstructor();
		$dashboard->set_plugin_headers( $plugin_headers );
		$version_method = new ReflectionMethod( Dashboard::class, 'plugin_version' );
		self::assertSame( '1.0.0-beta.51', $version_method->invoke( $dashboard ) );

		// Partial headers lacking a non-empty version fall back to get_file_data().
		$dashboard->set_plugin_headers( array( 'author' => 'Partial Only' ) );
		self::assertSame( '9.9.9-disk', $version_method->invoke( $dashboard ) );
		$dashboard->set_plugin_headers( array( 'version' => '' ) );
		self::assertSame( '9.9.9-disk', $version_method->invoke( $dashboard ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_offer_suppression_caches_reads_invalidates_on_mutations_and_recovers_from_guard_outage(): void {
		$this->load_runtime_shims( is_admin: true, doing_cron: false, doing_ajax: false );
		$this->load_offer_cache_shims();

		$this->assert_offer_cache_skip_memoize_and_failure_recovery();
		$this->assert_release_recheck_invalidates_offer_cache_paths();
		$this->assert_connect_existing_adoption_invalidates_offer_cache();
		$this->assert_credential_reassignment_invalidates_offer_cache();
		$this->assert_transient_source_guard_outage_fails_closed_without_caching();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_public_frontend_self_update_short_circuits_deferred_hooks_and_fails_closed_for_managed_targets(): void {
		$this->load_runtime_shims( is_admin: false, doing_cron: false, doing_ajax: false );

		$harness = $this->build_harness( 2 );
		$harness['registrar']->register();

		$self_extra = array(
			'plugin'      => self::SELF_PLUGIN,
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

		$autoloaded_after_replace = self::capture_ran_autoloads(
			function () use ( $harness, $upgrader, $self_extra ): void {
				$ordinary_extra = array(
					'plugin'      => 'unmanaged/unmanaged.php',
					'temp_backup' => array(
						'slug' => 'unmanaged',
						'dir'  => 'plugins',
					),
				);
				self::assertFalse( $harness['registrar']->authorize_native_download( false, 'unmanaged.zip', $upgrader, $ordinary_extra ) );
				self::assertTrue( $harness['registrar']->fence_native_mutation( true, $ordinary_extra ) );

				$managed_download = $harness['registrar']->authorize_native_download(
					false,
					'managed.zip',
					$upgrader,
					array( 'plugin' => 'plugin-1/plugin-1.php' )
				);
				$repeat_self      = $harness['registrar']->authorize_native_download( false, 'ran-booster.zip', $upgrader, $self_extra );
				self::assertInstanceOf( WP_Error::class, $managed_download );
				self::assertSame( 'ran_booster_native_update_unsupported_context', $managed_download->get_error_code() );
				self::assertInstanceOf( WP_Error::class, $repeat_self );
				self::assertSame( 'ran_booster_native_update_unsupported_context', $repeat_self->get_error_code() );

				self::define_runtime_constant( 'REST_REQUEST', true );
				$this->hook_entry( 'rest_api_init', 1 )['callback']();
				$sentinel = new stdClass();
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
			}
		);

		self::assertSame( array(), $autoloaded_after_replace );
		self::assertSame( 0, $harness['counts']['created_targets'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_self_update_gates_managed_provider_discovery_during_upgrader_process_complete_with_zero_credential_lookups_or_autoloads(): void {
		$this->assert_post_latch_discovery_for_managed_and_extension_targets( true );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_first_party_extension_discovery_runs_and_produces_offer_without_self_update_latch(): void {
		$this->assert_post_latch_discovery_for_managed_and_extension_targets( false );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_self_update_preserves_staging_verification_and_shutdown_finalization(): void {
		$plugin_root = sys_get_temp_dir() . '/ran-booster-self-update-pending-' . bin2hex( random_bytes( 6 ) );
		$booster_dir = $plugin_root . '/ran-booster';
		$other_dir   = $plugin_root . '/other-plugin';
		$this->write_fixture_file( $booster_dir . '/ran-booster.php', self::plugin_header( 'RAN Booster', '1.0.0', self::SELF_UPDATE_URI ) );
		$this->write_fixture_file( $other_dir . '/other-plugin.php', self::plugin_header( 'Other Plugin', '1.0.0', 'https://github.com/owner/other-plugin' ) );

		try {
			$this->load_wp_hook_runtime_shims( $plugin_root );
			$this->reset_wp_hook_globals( $this->create_recording_lock_wpdb() );
			ReleaseUpdaterBootstrap::register();
			$this->do_wp_action( 'after_setup_theme' );

			$release_zip = $this->create_fixture_plugin_zip(
				$plugin_root . '/release-ran-booster-2.0.0.zip',
				self::SELF_PLUGIN,
				self::plugin_header( 'RAN Booster', '2.0.0', self::SELF_UPDATE_URI )
			);

			// 1) Repeated Booster self-update fails closed while preserving first install's staging verification and shutdown lock release.
			$valid = $this->begin_self_update_attempt(
				$booster_dir,
				$release_zip,
				$plugin_root . '/staged',
				'2.0.0',
				update_count: 2,
				other_dir: $other_dir
			);

			$pending = ( new ReflectionProperty( $valid['self_updater'], 'attempt' ) )->getValue( $valid['self_updater'] );
			self::assertInstanceOf( InstallAttempt::class, $pending );
			self::assertTrue( $pending->extraction_admitted );
			self::assertFalse( $pending->staging_verified(), 'Staging verification must not occur before upgrader_source_selection.' );

			self::assertTrue( $this->apply_wp_filter( 'upgrader_pre_install', true, self::SELF_HOOK_EXTRA ) );
			self::assertFalse( $pending->staging_verified(), 'upgrader_pre_install must not skip or pre-mark staging verification.' );

			$selected_source = $this->apply_wp_filter( 'upgrader_source_selection', $valid['staged_dir'], $valid['staged_root'], $valid['upgrader'], self::SELF_HOOK_EXTRA );
			self::assertSame( $valid['staged_dir'], $selected_source );
			self::assertTrue( $pending->staging_verified(), 'Standalone NativePackageUpdater::filter_source_selection must verify staging after upgrader_pre_install.' );

			// WordPress replaces Booster's files on disk after upgrader_source_selection succeeds.
			$this->write_fixture_file( $booster_dir . '/ran-booster.php', self::plugin_header( 'RAN Booster', '2.0.0', self::SELF_UPDATE_URI ) );

			$repeat_download = $this->apply_wp_filter( 'upgrader_pre_download', false, 'ran-wp-release-updater:v1:repeat', $valid['upgrader'], self::SELF_HOOK_EXTRA );
			self::assertInstanceOf( WP_Error::class, $repeat_download );
			self::assertSame( 'ran_booster_native_update_unsupported_context', $repeat_download->get_error_code() );

			$repeat_install = $this->apply_wp_filter( 'upgrader_pre_install', true, self::SELF_HOOK_EXTRA );
			self::assertInstanceOf( WP_Error::class, $repeat_install );
			self::assertSame( 'ran_booster_native_update_unsupported_context', $repeat_install->get_error_code() );

			$repeat_source = $this->apply_wp_filter( 'upgrader_source_selection', new WP_Error( 'repeat_source', 'repeat' ), '/tmp', $valid['upgrader'], self::SELF_HOOK_EXTRA );
			self::assertInstanceOf( WP_Error::class, $repeat_source );
			self::assertSame( 'repeat_source', $repeat_source->get_error_code() );

			self::assertTrue( $pending->active, 'Repeated Booster attempt must not clear pending_install.' );
			self::assertTrue( $pending->staging_verified(), 'Verified staging evidence must survive repeated attempt.' );
			self::assertSame( $valid['lock_token'], $valid['wpdb']->lock_value, 'Updater lock must stay held until shutdown verification.' );
			self::assertSame( 0, $valid['wpdb']->delete_count, 'Repeated Booster attempt must not release the updater lock prematurely.' );

			$install_result = array(
				'source'             => $valid['staged_dir'],
				'source_files'       => array( 'ran-booster.php' ),
				'destination'        => $booster_dir,
				'destination_name'   => 'ran-booster',
				'local_destination'  => $plugin_root,
				'remote_destination' => $booster_dir,
				'clear_destination'  => true,
			);
			self::assertSame( $install_result, $this->apply_wp_filter( 'upgrader_install_package_result', $install_result, self::SELF_HOOK_EXTRA ) );
			self::assertTrue( $pending->install_result_captured, 'First install result must be captured cleanly.' );

			$this->do_wp_action(
				'upgrader_process_complete',
				$valid['upgrader'],
				array(
					'action'  => 'update',
					'type'    => 'plugin',
					'bulk'    => true,
					'plugins' => array( self::SELF_PLUGIN ),
				)
			);
			self::assertTrue( $pending->completion_observed, 'First install completion must be observed cleanly.' );
			$status_before_shutdown = $valid['self_updater']->status();
			self::assertNull( $status_before_shutdown['last_native_outcome'] );

			$other_pre_download = $this->apply_wp_filter(
				'upgrader_pre_download',
				false,
				'invalid-token',
				$valid['upgrader'],
				array(
					'plugin' => 'other-plugin/other-plugin.php',
					'action' => 'update',
					'type'   => 'plugin',
				)
			);
			self::assertInstanceOf( WP_Error::class, $other_pre_download );
			self::assertSame( 'ran_wp_release_updater_unverified_pre_download', $other_pre_download->get_error_code() );

			$this->do_wp_action( 'shutdown' );
			$status_after_shutdown = $valid['self_updater']->status();
			$outcome               = $status_after_shutdown['last_native_outcome'];
			self::assertIsArray( $outcome );
			self::assertSame( 'verified_success', $outcome['outcome'] );
			self::assertSame( '2.0.0', $outcome['version'] );
			self::assertNull( $valid['wpdb']->lock_value, 'Shutdown verification must release the updater lock.' );
			self::assertSame( 1, $valid['wpdb']->delete_count );

			// 2) Tampered staged package is rejected during upgrader_source_selection after upgrader_pre_install and releases the lock.
			$tampered = $this->begin_self_update_attempt(
				$booster_dir,
				$release_zip,
				$plugin_root . '/staged-tampered',
				'9.9.9',
				update_count: 1
			);

			self::assertTrue( $this->apply_wp_filter( 'upgrader_pre_install', true, self::SELF_HOOK_EXTRA ), 'tampered stage' );
			$rejected_source = $this->apply_wp_filter( 'upgrader_source_selection', $tampered['staged_dir'], $tampered['staged_root'], $tampered['upgrader'], self::SELF_HOOK_EXTRA );
			self::assertInstanceOf( WP_Error::class, $rejected_source, 'Tampered staged package must be rejected during upgrader_source_selection after upgrader_pre_install.' );
			self::assertSame( 'ran_wp_release_updater_staged_package_identity_invalid', $rejected_source->get_error_code() );

			$tampered_pending = ( new ReflectionProperty( $tampered['self_updater'], 'attempt' ) )->getValue( $tampered['self_updater'] );
			self::assertInstanceOf( InstallAttempt::class, $tampered_pending );
			self::assertFalse( $tampered_pending->staging_verified() );
			self::assertFalse( $tampered_pending->active );
			self::assertNull( $tampered['wpdb']->lock_value, 'Failed staging verification must release the updater lock.' );
			self::assertSame( 1, $tampered['wpdb']->delete_count );
		} finally {
			$this->remove_directory_recursive( $plugin_root );
		}
	}

	private function assert_offer_cache_skip_memoize_and_failure_recovery(): void {
		$GLOBALS['ran_booster_runtime_actions'] = array();
		$plugin_reads                           = 0;
		$theme_reads                            = 0;
		$authority_reads                        = 0;
		/** @var bool $fail_inventory */
		$fail_inventory = false;
		$branch_plugin  = $this->stub_package( 'branch-plugin/branch-plugin.php', 'branch-plugin', '300001', 1, PackageSource::BRANCH );
		$stale_release  = $this->stub_package( 'stale-plugin/stale-plugin.php', 'stale-plugin', '300002', 2, PackageSource::RELEASE_ASSET );
		$plugins_map    = array(
			'branch-plugin/branch-plugin.php' => $branch_plugin,
			'stale-plugin/stale-plugin.php'   => $stale_release,
		);

		$plugin_repo = $this->stub_plugin_repository(
			$plugins_map,
			release_plugins: static fn (): array => array( 'stale-plugin/stale-plugin.php' => $stale_release ),
			inventory_reads: $plugin_reads,
			authority_reads: $authority_reads,
			fail_inventory: $fail_inventory
		);
		$theme_repo  = $this->stub_theme_repository(
			array(),
			release_themes: static fn (): array => array(),
			inventory_reads: $theme_reads
		);

		$registrar = $this->build_offer_registrar( $plugin_repo, $theme_repo )['registrar'];

		$registrar->suppress_unauthorized_plugin_offers( self::offer_transient( array() ) );
		$registrar->suppress_unauthorized_theme_offers( self::offer_transient( array() ) );
		self::assertSame( 0, $plugin_reads, 'empty responses' );
		self::assertSame( 0, $theme_reads, 'empty responses' );
		self::assertSame( 0, $authority_reads, 'empty responses' );

		$unmanaged_first  = $registrar->suppress_unauthorized_plugin_offers( self::offer_transient( array( 'unmanaged/other.php' ) ) );
		$unmanaged_second = $registrar->suppress_unauthorized_plugin_offers( self::offer_transient( array( 'unmanaged/other.php' ) ) );
		self::assertArrayHasKey( 'unmanaged/other.php', $unmanaged_first->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $unmanaged_second->response );
		self::assertSame( 1, $plugin_reads );
		self::assertSame( 0, $authority_reads );

		$mixed_keys   = array( 'branch-plugin/branch-plugin.php', 'stale-plugin/stale-plugin.php', 'unmanaged/other.php' );
		$mixed_first  = $registrar->suppress_unauthorized_plugin_offers( self::offer_transient( $mixed_keys ) );
		$mixed_second = $registrar->suppress_unauthorized_plugin_offers( self::offer_transient( $mixed_keys ) );
		self::assertArrayNotHasKey( 'branch-plugin/branch-plugin.php', $mixed_first->response );
		self::assertArrayNotHasKey( 'stale-plugin/stale-plugin.php', $mixed_first->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $mixed_first->response );
		self::assertArrayNotHasKey( 'branch-plugin/branch-plugin.php', $mixed_second->response );
		self::assertArrayNotHasKey( 'stale-plugin/stale-plugin.php', $mixed_second->response );
		self::assertSame( 1, $plugin_reads );
		self::assertSame( 1, $authority_reads );

		$registrar->withdraw_switch( 'plugin', 'stale-plugin/stale-plugin.php' );
		$fail_inventory = true;
		$failed_read    = $registrar->suppress_unauthorized_plugin_offers(
			self::offer_transient( array( 'stale-plugin/stale-plugin.php', 'unmanaged/other.php' ) )
		);
		self::assertSame( 2, $plugin_reads );
		self::assertArrayNotHasKey( 'stale-plugin/stale-plugin.php', $failed_read->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $failed_read->response );

		$fail_inventory = false;
		$registrar->suppress_unauthorized_plugin_offers( self::offer_transient( array( 'unmanaged/other.php' ) ) );
		self::assertSame( 3, $plugin_reads );
	}

	private function assert_release_recheck_invalidates_offer_cache_paths(): void {
		$GLOBALS['ran_booster_runtime_actions']   = array();
		$GLOBALS['ran_booster_recheck_ext_cache'] = false;
		$GLOBALS['ran_booster_recheck_writes']    = array();
		$identifier                               = 'plugin-1/plugin-1.php';
		$GLOBALS['ran_booster_recheck_raw']       = self::offer_transient( array( $identifier ), 1700000000 );

		$active_package  = $this->stub_package( $identifier, 'plugin-1', '100001', 1 );
		$changed_package = $this->stub_package( $identifier, 'plugin-1', '100001', 1, source_revision: 2 );
		$live            = $active_package;
		$inventory_reads = 0;
		$authority_reads = 0;

		$plugin_repo = $this->stub_plugin_repository(
			static function () use ( &$live, $identifier ): array {
				return array( $identifier => $live );
			},
			inventory_reads: $inventory_reads,
			authority_reads: $authority_reads
		);
		$registrar   = $this->build_offer_registrar(
			$plugin_repo,
			$this->stub_theme_repository(),
			array( "plugin\0" . $identifier => new ManagedReleaseConfiguration( 'plugin-1', 'plugin-1.php' ) ),
			array( self::guard_row( 'plugin', $identifier, '100001' ) )
		)['registrar'];

		$allowed = $registrar->suppress_unauthorized_plugin_offers( self::offer_transient( array( $identifier ) ) );
		self::assertArrayHasKey( $identifier, $allowed->response );
		self::assertSame( 1, $inventory_reads );
		self::assertSame( 1, $authority_reads );

		// 1) Raw update_site_option() path (no set_site_transient hook).
		$live = $changed_package;
		ReleaseRecheck::request( 'plugin', $identifier );
		$after_site_option = $registrar->suppress_unauthorized_plugin_offers( self::offer_transient( array( $identifier ) ) );
		self::assertContains( 'site_option:_site_transient_update_plugins', $GLOBALS['ran_booster_recheck_writes'] );
		self::assertArrayNotHasKey( $identifier, $after_site_option->response, 'Stale offer must be suppressed immediately after raw update_site_option recheck.' );
		self::assertSame( 2, $inventory_reads );
		self::assertSame( 2, $authority_reads );

		// 2) Re-prime cache, then verify the external object-cache (wp_cache_set) path.
		$live = $active_package;
		ReleaseRecheck::evict( 'plugin', $identifier );
		$reallowed = $registrar->suppress_unauthorized_plugin_offers( self::offer_transient( array( $identifier ) ) );
		self::assertArrayHasKey( $identifier, $reallowed->response );

		$GLOBALS['ran_booster_recheck_ext_cache'] = true;
		$GLOBALS['ran_booster_recheck_raw']       = self::offer_transient( array( $identifier ), 1700000001 );
		$live                                     = $changed_package;
		ReleaseRecheck::request( 'plugin', $identifier );
		$after_object_cache = $registrar->suppress_unauthorized_plugin_offers( self::offer_transient( array( $identifier ) ) );
		self::assertContains( 'cache:site-transient:update_plugins', $GLOBALS['ran_booster_recheck_writes'] );
		self::assertArrayNotHasKey( $identifier, $after_object_cache->response, 'Stale offer must be suppressed immediately after wp_cache_set recheck.' );
		self::assertSame( 4, $inventory_reads );
		self::assertSame( 4, $authority_reads );
	}

	private function assert_connect_existing_adoption_invalidates_offer_cache(): void {
		$GLOBALS['ran_booster_runtime_actions'] = array();
		$identifier                             = 'linked-plugin/linked-plugin.php';
		$installed                              = Plugin::from_wp_array(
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

		$plugin_repo = $this->stub_plugin_repository(
			static function () use ( &$managed ): array {
				return $managed;
			},
			release_plugins: static fn (): array => array(),
			inventory_reads: $inventory_reads,
			installed: $installed,
			on_adopt: static function ( Plugin $plugin ) use ( &$managed, $identifier ): PackageMutationResult {
				$managed[ $identifier ] = $plugin;

				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);
		$theme_repo  = $this->stub_theme_repository();
		$lock        = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'lock-token' );
		$lock->method( 'release' )->willReturn( true );

		$built     = $this->build_offer_registrar( $plugin_repo, $theme_repo, lock: $lock );
		$registrar = $built['registrar'];

		$before = $registrar->suppress_unauthorized_plugin_offers( self::offer_transient( array( $identifier ) ) );
		self::assertArrayHasKey( $identifier, $before->response );
		self::assertSame( 1, $inventory_reads );

		$removals   = new PackageRemovalService( $plugin_repo, $theme_repo, $this->createStub( PackageRemovalGateway::class ), null, $lock );
		$operations = new PackageOperationService( $plugin_repo, $theme_repo, $this->createStub( DeploymentCoordinator::class ), $removals, $lock, $built['guard'] );
		$outcome    = $operations->execute(
			PackageOperation::for_package_install(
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
			)
		);
		self::assertSame( 'linked', $outcome['status'] );

		$after = $registrar->suppress_unauthorized_plugin_offers( self::offer_transient( array( $identifier ) ) );
		self::assertArrayNotHasKey( $identifier, $after->response, 'Adopted branch plugin offer must be suppressed immediately after link-only adoption.' );
		self::assertSame( 2, $inventory_reads );
	}

	private function assert_credential_reassignment_invalidates_offer_cache(): void {
		$GLOBALS['ran_booster_runtime_actions'] = array();
		$plugin_id                              = 'cred-plugin/cred-plugin.php';
		$theme_id                               = 'cred-theme';
		$live_plugin                            = $this->stub_package( $plugin_id, 'cred-plugin', '400001', 1 );
		$live_theme                             = $this->stub_package( $theme_id, 'cred-theme', '400002', 2 );
		$plugin_revising                        = $this->stub_package( $plugin_id, 'cred-plugin', '400001', 1, source_revision: 2, credential_id: 'cred_new', is_private: true );
		$theme_revising                         = $this->stub_package( $theme_id, 'cred-theme', '400002', 2, source_revision: 2, credential_id: 'cred_new', is_private: true );
		$plugin_reads                           = 0;
		$theme_reads                            = 0;

		$plugin_repo = $this->stub_plugin_repository(
			static function () use ( &$live_plugin, $plugin_id ): array {
				return array( $plugin_id => $live_plugin );
			},
			inventory_reads: $plugin_reads
		);
		$theme_repo  = $this->stub_theme_repository(
			static function () use ( &$live_theme, $theme_id ): array {
				return array( $theme_id => $live_theme );
			},
			inventory_reads: $theme_reads
		);

		$registrar = $this->build_offer_registrar(
			$plugin_repo,
			$theme_repo,
			array(
				"plugin\0" . $plugin_id => new ManagedReleaseConfiguration( 'cred-plugin', 'cred-plugin.php' ),
				"theme\0" . $theme_id   => new ManagedReleaseConfiguration( 'cred-theme', 'style.css' ),
			),
			array(
				self::guard_row( 'plugin', $plugin_id, '400001' ),
				self::guard_row( 'theme', $theme_id, '400002' ),
			)
		)['registrar'];

		$plugin_before = $registrar->suppress_unauthorized_plugin_offers( self::offer_transient( array( $plugin_id ) ) );
		$theme_before  = $registrar->suppress_unauthorized_theme_offers( self::offer_transient( array( $theme_id ) ) );
		self::assertArrayHasKey( $plugin_id, $plugin_before->response );
		self::assertArrayHasKey( $theme_id, $theme_before->response );
		self::assertSame( 1, $plugin_reads );
		self::assertSame( 1, $theme_reads );

		$live_plugin             = $plugin_revising;
		$live_theme              = $theme_revising;
		$usage_db                = new CredentialUsageDatabase( '', '', '', '' );
		$usage_db->update_result = 2;
		$reader                  = new CredentialUsageReader( $usage_db, 'wp_ran_booster_packages', $this->createStub( Database::class ) );
		self::assertSame( 2, $reader->reassign( 'gh', 'cred_old', 'cred_new' ) );

		$plugin_after = $registrar->suppress_unauthorized_plugin_offers( self::offer_transient( array( $plugin_id ) ) );
		$theme_after  = $registrar->suppress_unauthorized_theme_offers( self::offer_transient( array( $theme_id ) ) );
		self::assertArrayNotHasKey( $plugin_id, $plugin_after->response, 'Stale plugin offer must be suppressed after committed credential reassignment.' );
		self::assertArrayNotHasKey( $theme_id, $theme_after->response, 'Stale theme offer must be suppressed after committed credential reassignment.' );
		self::assertSame( 2, $plugin_reads );
		self::assertSame( 2, $theme_reads );
	}

	private function assert_transient_source_guard_outage_fails_closed_without_caching(): void {
		$GLOBALS['ran_booster_runtime_actions'] = array();
		$identifier                             = 'guard-plugin/guard-plugin.php';
		$package                                = $this->stub_package( $identifier, 'guard-plugin', '500001', 1 );
		$authority_reads                        = 0;

		$plugin_repo = $this->stub_plugin_repository( array( $identifier => $package ), authority_reads: $authority_reads );
		$built       = $this->build_offer_registrar(
			$plugin_repo,
			$this->stub_theme_repository(),
			array( "plugin\0" . $identifier => new ManagedReleaseConfiguration( 'guard-plugin', 'guard-plugin.php' ) ),
			array( self::guard_row( 'plugin', $identifier, '500001' ) )
		);
		$registrar   = $built['registrar'];
		$guard_db    = $built['guard_db'];

		$guard_db->last_error = 'MySQL server has gone away';
		$during_outage        = $registrar->suppress_unauthorized_plugin_offers( self::offer_transient( array( $identifier ) ) );
		self::assertArrayNotHasKey( $identifier, $during_outage->response );
		self::assertSame( 1, $authority_reads );

		$guard_db->last_error = '';
		$after_recovery       = $registrar->suppress_unauthorized_plugin_offers( self::offer_transient( array( $identifier ) ) );
		$cached_followup      = $registrar->suppress_unauthorized_plugin_offers( self::offer_transient( array( $identifier ) ) );
		self::assertArrayHasKey( $identifier, $after_recovery->response );
		self::assertArrayHasKey( $identifier, $cached_followup->response );
		self::assertSame( 2, $authority_reads, 'Recovered authority snapshot should be read once and cached for subsequent reads.' );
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

		$this->write_fixture_file( $plugin_root . '/managed-private/managed-private.php', self::plugin_header( 'Managed Private', '1.0.0', 'https://github.com/owner/managed-private' ) );
		$this->write_fixture_file( $plugin_root . '/ran-booster/ran-booster.php', self::plugin_header( 'RAN Booster', '1.0.0', self::SELF_UPDATE_URI ) );
		$this->write_fixture_file( $plugin_root . '/ran-booster-bitbucket/ran-booster-bitbucket.php', self::plugin_header( 'Bitbucket Cloud', '0.0.1', $bitbucket_uri ) );

		try {
			$this->load_wp_hook_runtime_shims( $plugin_root );
			foreach ( $bitbucket_required as $marker => $api_version ) {
				if ( is_string( $marker ) ) {
					self::define_runtime_constant( $marker, $api_version );
				}
			}
			$this->load_extension_http_shims( $bitbucket_repo, $bitbucket_repo_id, $bitbucket_version, $bitbucket_sha256, $bitbucket_uri );
			$wpdb = $this->create_recording_lock_wpdb();
			$this->reset_wp_hook_globals( $wpdb );

			$secrets_dir = $plugin_root . '/secrets';
			self::ensure_directory( $secrets_dir );
			self::define_runtime_constant( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $secrets_dir );
			$container       = new CoreContainer();
			$runtime         = new Booster( $container );
			$release_updater = ReleaseUpdaterBootstrap::register();
			( new BoosterServiceProvider() )->register( $container, $runtime, $release_updater, self::SELF_PLUGIN, array( 'version' => '1.0.0' ) );

			$managed_package = $this->stub_package( 'managed-private/managed-private.php', 'managed-private', '555001', 1, credential_id: 'cred-1', is_private: true );
			$plugin_repo     = $this->stub_plugin_repository( array( 'managed-private/managed-private.php' => $managed_package ) );
			$plugin_repo->method( 'native_recovery_record' )->willReturn( null );
			$store = new class() extends ManagedReleaseStore {
				public function __construct() {
				}

				public function configuration( string $type, string $identifier ): ManagedReleaseConfiguration {
					if ( 'plugin' === $type && 'managed-private/managed-private.php' === $identifier ) {
						return new ManagedReleaseConfiguration( 'managed-private', 'managed-private.php' );
					}

					throw new LogicException( 'Unexpected ManagedReleaseStore::configuration() call.' );
				}
			};
			$container->bind( PluginRepository::class, $plugin_repo );
			$container->bind( ThemeRepository::class, $this->stub_theme_repository() );
			$container->bind( ManagedReleaseStore::class, $store );
			$container->make( ProviderRegistry::class )->seal();

			$registrar      = $container->make( ManagedReleaseTargetRegistrar::class );
			$guard_db       = new RepositorySourceGuardDatabase();
			$guard_db->rows = array( self::guard_row( 'plugin', 'managed-private/managed-private.php', '555001' ) );
			// Keep BoosterServiceProvider's on_self_update wiring while supplying in-memory store and guard rows.
			( new ReflectionProperty( ManagedReleaseTargetRegistrar::class, 'store' ) )->setValue( $registrar, $store );
			( new ReflectionProperty( ManagedReleaseTargetRegistrar::class, 'source_guard' ) )->setValue(
				$registrar,
				new RepositorySourceGuard( $guard_db, $this->createStub( Database::class ) )
			);

			$registrar->register();
			( new ExtensionsController( $container, (string) $runtime->booster_path, (string) $runtime->booster_url ) )->register_updates();
			$this->do_wp_action( 'after_setup_theme' );

			self::assertTrue( $registrar->status( 'plugin', 'managed-private/managed-private.php' )?->active );
			self::assertArrayHasKey( 'update_plugins_github.com', $GLOBALS['wp_filter'] );

			$check_github_offer = fn ( string $version, string $uri, string $plugin ): mixed => $this->apply_wp_filter(
				'update_plugins_github.com',
				false,
				array(
					'Version'   => $version,
					'UpdateURI' => $uri,
				),
				$plugin,
				array( 'en_US' )
			);

			if ( ! $latch_self_update ) {
				$this->apply_wp_filter( 'plugins_update_check_locales', array( 'en_US' ) );
				$extension_offer = $check_github_offer( '0.0.1', $bitbucket_uri, 'ran-booster-bitbucket/ran-booster-bitbucket.php' );
				self::assertIsArray( $extension_offer, 'Without self-update latch, first-party extension discovery must produce an admitted update offer.' );
				self::assertSame( $bitbucket_version, $extension_offer['version'] ?? null );
				self::assertCount( 3, $GLOBALS['ran_booster_test_http_requests'], 'Negative control confirms extension discovery issues its 3 GitHub HTTP requests when unlatched.' );
				return;
			}

			self::assertFalse( class_exists( PackageMutationGuard::class, false ) );
			self::assertFalse( class_exists( WpPusherCoexistencePolicy::class, false ) );

			$self_extra = array(
				'plugin'      => self::SELF_PLUGIN,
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
			self::assertFalse( $this->apply_wp_filter( 'upgrader_pre_download', false, 'ran-booster.zip', $upgrader, $self_extra ) );
			self::assertTrue( $this->apply_wp_filter( 'upgrader_pre_install', true, $self_extra ) );

			$check_auto_update       = fn ( string $plugin ): mixed => $this->apply_wp_filter(
				'auto_update_plugin',
				true,
				(object) array(
					'plugin'  => $plugin,
					'package' => 'ran-wp-release-updater:v1:stub',
				)
			);
			$refresh_update_result   = 'unset';
			$extension_update_result = 'unset';
			$refresh_transient       = null;
			$refresh_auto_update     = null;
			$extension_auto_update   = null;
			add_action(
				'upgrader_process_complete',
				function () use ( $bitbucket_uri, $check_github_offer, $check_auto_update, &$refresh_update_result, &$extension_update_result, &$refresh_transient, &$refresh_auto_update, &$extension_auto_update ): void {
					$this->apply_wp_filter( 'plugins_update_check_locales', array( 'en_US' ) );
					$refresh_update_result   = $check_github_offer( '1.0.0', 'https://github.com/owner/managed-private', 'managed-private/managed-private.php' );
					$extension_update_result = $check_github_offer( '0.0.1', $bitbucket_uri, 'ran-booster-bitbucket/ran-booster-bitbucket.php' );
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
					$refresh_auto_update   = $check_auto_update( 'managed-private/managed-private.php' );
					$extension_auto_update = $check_auto_update( 'ran-booster-bitbucket/ran-booster-bitbucket.php' );
				},
				10,
				0
			);

			$autoloaded_after_replace = self::capture_ran_autoloads(
				function () use ( $upgrader ): void {
					$this->do_wp_action(
						'upgrader_process_complete',
						$upgrader,
						array(
							'action'  => 'update',
							'type'    => 'plugin',
							'bulk'    => true,
							'plugins' => array( self::SELF_PLUGIN ),
						)
					);
				}
			);

			self::assertFalse( $refresh_update_result, 'Managed NativePackageUpdater::filter_update must short-circuit after self-update latches.' );
			self::assertFalse( $extension_update_result, 'First-party extension NativePackageUpdater::filter_update must short-circuit after self-update latches.' );
			self::assertInstanceOf( stdClass::class, $refresh_transient );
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
			self::assertNull( $container->make( SecretsFile::class )->credentials_for( 'gh' )->credential_material( 'cred-1' ) );
			self::assertGreaterThan( 0, $wpdb->site_key_reads, 'Positive control: a real credential lookup must increment site_key_reads.' );
		} finally {
			$this->remove_directory_recursive( $plugin_root );
		}
	}

	/**
	 * Runs the genuine pre-install WordPress hook sequence up through pre_unzip_file for one standalone self-update attempt.
	 *
	 * @return array{
	 *   wpdb: object{prefix:string,options:string,last_error:string,last_result:list<object>,lock_value:?string,delete_count:int,site_key_reads:int},
	 *   self_updater: NativePackageUpdater,
	 *   staged_root: string,
	 *   staged_dir: string,
	 *   upgrader: stdClass,
	 *   lock_token: string
	 * }
	 */
	private function begin_self_update_attempt(
		string $booster_dir,
		string $release_zip,
		string $staged_root,
		string $staged_version,
		int $update_count,
		?string $other_dir = null
	): array {
		$this->write_fixture_file( $booster_dir . '/ran-booster.php', self::plugin_header( 'RAN Booster', '1.0.0', self::SELF_UPDATE_URI ) );
		$wpdb = $this->create_recording_lock_wpdb();
		$this->reset_wp_hook_globals( $wpdb );

		$providers = new ProviderRegistry();
		$providers->seal();
		$registrar = new ManagedReleaseTargetRegistrar(
			$this->stub_plugin_repository( array() ),
			$this->stub_theme_repository(),
			new class() extends ManagedReleaseStore {
				public function __construct() {
				}
			},
			$this->createStub( WordPressUpdaterLock::class ),
			$providers,
			new RepositorySourceGuard( $wpdb, $this->createStub( Database::class ) ),
			self_plugin_identifier: self::SELF_PLUGIN
		);
		$registrar->reserve_core_self_update_target( self::SELF_PLUGIN );
		$registrar->register();

		$self_updater = $this->create_standalone_native_updater( $booster_dir, self::SELF_PLUGIN, self::SELF_REPO, '1319710173', 'RAN Booster', $wpdb, $release_zip );
		$self_updater->register();
		if ( null !== $other_dir ) {
			$this->create_standalone_native_updater( $other_dir, 'other-plugin/other-plugin.php', 'owner/other-plugin', '999001', 'Other Plugin', $wpdb )->register();
		}

		$offer = $this->apply_wp_filter(
			'update_plugins_github.com',
			false,
			array(
				'Version'   => '1.0.0',
				'UpdateURI' => self::SELF_UPDATE_URI,
			),
			self::SELF_PLUGIN,
			array( 'en_US' )
		);
		self::assertIsArray( $offer );
		self::assertIsString( $offer['package'] ?? null );

		$upgrader = (object) array(
			'bulk'           => true,
			'update_count'   => $update_count,
			'update_current' => 1,
		);
		$this->apply_wp_filter(
			'upgrader_package_options',
			array(
				'is_multi'   => true,
				'hook_extra' => self::SELF_HOOK_EXTRA,
			)
		);
		$owned_archive = $this->apply_wp_filter( 'upgrader_pre_download', false, $offer['package'], $upgrader, self::SELF_HOOK_EXTRA );
		self::assertIsString( $owned_archive );
		self::assertFileExists( $owned_archive );
		$lock_token = $wpdb->lock_value;
		self::assertIsString( $lock_token );

		$staged_dir = $staged_root . '/ran-booster';
		$this->write_fixture_file( $staged_dir . '/ran-booster.php', self::plugin_header( 'RAN Booster', $staged_version, self::SELF_UPDATE_URI ) );
		self::assertNull( $this->apply_wp_filter( 'pre_unzip_file', null, $owned_archive, $staged_root, array(), 0.0 ) );

		return array(
			'wpdb'         => $wpdb,
			'self_updater' => $self_updater,
			'staged_root'  => $staged_root,
			'staged_dir'   => $staged_dir,
			'upgrader'     => $upgrader,
			'lock_token'   => $lock_token,
		);
	}

	/**
	 * @param array{
	 *   registrar: ManagedReleaseTargetRegistrar,
	 *   guard_db: RepositorySourceGuardDatabase,
	 *   counts: array{plugin_list:int,theme_list:int,config_reads:int,created_targets:int}
	 * } $harness
	 */
	private function assert_zero_registration_counts( array $harness, string $label ): void {
		self::assertSame( 0, $harness['counts']['plugin_list'], $label . ': must not list release plugins.' );
		self::assertSame( 0, $harness['counts']['theme_list'], $label . ': must not list release themes.' );
		self::assertSame( 0, $harness['guard_db']->reads, $label . ': must not query repository exclusivity.' );
		self::assertSame( 0, $harness['counts']['config_reads'], $label . ': must not read release configurations.' );
		self::assertSame( 0, $harness['counts']['created_targets'], $label . ': must not register native targets.' );
	}

	/**
	 * @param array{
	 *   registrar: ManagedReleaseTargetRegistrar,
	 *   guard_db: RepositorySourceGuardDatabase,
	 *   counts: array{plugin_list:int,theme_list:int,config_reads:int,created_targets:int}
	 * } $harness
	 */
	private function assert_eager_update_capable_registration( array $harness, string $context ): void {
		self::assertSame( 1, $harness['counts']['plugin_list'], $context );
		self::assertSame( 1, $harness['counts']['theme_list'], $context );
		self::assertSame( 2, $harness['guard_db']->reads, $context );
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

	/**
	 * @param array<string, Package>|callable(): array<string, Package> $all_plugins
	 * @param (callable(): array<string, Package>)|null                 $release_plugins
	 * @param (callable(Plugin): PackageMutationResult)|null            $on_adopt
	 * @return PluginRepository&Stub
	 */
	private function stub_plugin_repository(
		array|callable $all_plugins,
		?callable $release_plugins = null,
		?int &$inventory_reads = null,
		?int &$authority_reads = null,
		bool &$fail_inventory = false,
		?Plugin $installed = null,
		?callable $on_adopt = null
	): PluginRepository {
		$repo = $this->createStub( PluginRepository::class );
		$repo->method( 'all_deployment_plugins' )->willReturnCallback(
			static function ( ?PackageSource $source = null ) use ( $all_plugins, $release_plugins, &$inventory_reads, &$fail_inventory ): array {
				if ( PackageSource::RELEASE_ASSET === $source && null !== $release_plugins ) {
					return $release_plugins();
				}
				if ( PackageSource::RELEASE_ASSET !== $source && null !== $inventory_reads ) {
					++$inventory_reads;
				}
				if ( PackageSource::RELEASE_ASSET !== $source && $fail_inventory ) {
					throw new RuntimeException( 'inventory read failed' );
				}

				return is_callable( $all_plugins ) ? $all_plugins() : $all_plugins;
			}
		);
		$repo->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function ( string $identifier ) use ( $all_plugins, &$authority_reads ): Package {
				if ( null !== $authority_reads ) {
					++$authority_reads;
				}
				$map = is_callable( $all_plugins ) ? $all_plugins() : $all_plugins;
				if ( isset( $map[ $identifier ] ) ) {
					return $map[ $identifier ];
				}
				throw new PluginNotFound( 'Not found' );
			}
		);
		if ( null !== $installed ) {
			$repo->method( 'installed_plugin_from_file' )->willReturn( $installed );
		}
		if ( null !== $on_adopt ) {
			$repo->method( 'adopt' )->willReturnCallback( $on_adopt );
		}

		return $repo;
	}

	/**
	 * @param array<string, Package>|callable(): array<string, Package> $all_themes
	 * @param (callable(): array<string, Package>)|null                 $release_themes
	 */
	private function stub_theme_repository(
		array|callable $all_themes = array(),
		?callable $release_themes = null,
		?int &$inventory_reads = null
	): ThemeRepository {
		$repo = $this->createStub( ThemeRepository::class );
		$repo->method( 'all_deployment_themes' )->willReturnCallback(
			static function ( ?PackageSource $source = null ) use ( $all_themes, $release_themes, &$inventory_reads ): array {
				if ( PackageSource::RELEASE_ASSET === $source && null !== $release_themes ) {
					return $release_themes();
				}
				if ( PackageSource::RELEASE_ASSET !== $source && null !== $inventory_reads ) {
					++$inventory_reads;
				}

				return is_callable( $all_themes ) ? $all_themes() : $all_themes;
			}
		);
		$repo->method( 'booster_theme_from_stylesheet' )->willReturnCallback(
			static function ( string $identifier ) use ( $all_themes ): Package {
				$map = is_callable( $all_themes ) ? $all_themes() : $all_themes;
				if ( isset( $map[ $identifier ] ) ) {
					return $map[ $identifier ];
				}
				throw new ThemeNotFound( 'Not found' );
			}
		);

		return $repo;
	}

	/**
	 * @param array<string, ManagedReleaseConfiguration>                 $configs
	 * @param list<object{provider:string,provider_repository_id:string}> $guard_rows
	 * @return array{registrar: ManagedReleaseTargetRegistrar, guard_db: RepositorySourceGuardDatabase, guard: RepositorySourceGuard}
	 */
	private function build_offer_registrar(
		PluginRepository $plugin_repo,
		ThemeRepository $theme_repo,
		array $configs = array(),
		array $guard_rows = array(),
		?WordPressUpdaterLock $lock = null
	): array {
		$providers = new ProviderRegistry( array( new RuntimeReleaseProvider() ) );
		$providers->seal();
		$guard_db       = new RepositorySourceGuardDatabase();
		$guard_db->rows = $guard_rows;
		$guard          = new RepositorySourceGuard( $guard_db, $this->createStub( Database::class ) );
		$registrar      = new ManagedReleaseTargetRegistrar(
			$plugin_repo,
			$theme_repo,
			new RuntimeReleaseStore( $configs ),
			$lock ?? $this->createStub( WordPressUpdaterLock::class ),
			$providers,
			$guard,
			release_bridge: RuntimeReleaseProvider::bridge( $providers )
		);
		$registrar->register();

		return array(
			'registrar' => $registrar,
			'guard_db'  => $guard_db,
			'guard'     => $guard,
		);
	}

	/**
	 * @param list<string> $identifiers
	 */
	private static function offer_transient( array $identifiers, ?int $last_checked = null ): stdClass {
		$response = array();
		foreach ( $identifiers as $identifier ) {
			$response[ $identifier ] = (object) array( 'new_version' => '2.0.0' );
		}
		$payload = array( 'response' => $response );
		if ( null !== $last_checked ) {
			$payload['last_checked'] = $last_checked;
		}

		return (object) $payload;
	}

	/**
	 * @param callable(): void $callback
	 * @return list<string>
	 */
	private static function capture_ran_autoloads( callable $callback ): array {
		$autoloaded = array();
		$spy        = static function ( string $class_name ) use ( &$autoloaded ): void {
			if ( str_starts_with( $class_name, 'RAN\\' ) ) {
				$autoloaded[] = $class_name;
			}
		};
		spl_autoload_register( $spy, true, true );
		try {
			$callback();
		} finally {
			spl_autoload_unregister( $spy );
		}

		return $autoloaded;
	}

	private function load_offer_cache_shims(): void {
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated process supplies ReleaseRecheck raw storage shims and minimal translation shim.
		eval(
			'function __( string $text, string $domain = "default" ): string { unset( $domain ); return $text; }'
			. 'function wp_using_ext_object_cache(): bool { return true === ( $GLOBALS["ran_booster_recheck_ext_cache"] ?? false ); }'
			. 'function get_site_option( string $option, mixed $default_value = false ): mixed { return str_starts_with( $option, "_site_transient_" ) ? $GLOBALS["ran_booster_recheck_raw"] : $default_value; }'
			. 'function update_site_option( string $option, mixed $value ): bool { $GLOBALS["ran_booster_recheck_writes"][] = "site_option:" . $option; $GLOBALS["ran_booster_recheck_raw"] = $value; return true; }'
			. 'function wp_cache_get( string $key, string $group = "" ): mixed { unset( $key, $group ); return $GLOBALS["ran_booster_recheck_raw"]; }'
			. 'function wp_cache_set( string $key, mixed $value, string $group = "", int $expire = 0 ): bool { unset( $expire ); $GLOBALS["ran_booster_recheck_writes"][] = "cache:" . $group . ":" . $key; $GLOBALS["ran_booster_recheck_raw"] = $value; return true; }'
		);
	}

	private function load_wp_hook_runtime_shims( string $plugin_root ): void {
		require_once dirname( __DIR__ ) . '/Support/WPError.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
		self::define_runtime_constant( 'WP_PLUGIN_DIR', $plugin_root );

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

	private function set_wpdb_global( object $wpdb ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated process supplies the required WordPress database global.
		$GLOBALS['wpdb'] = $wpdb;
	}

	private function reset_wp_hook_globals( object $wpdb ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated process initializes WordPress hook globals.
		$GLOBALS['wp_filter'] = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated process initializes WordPress action counts.
		$GLOBALS['wp_actions'] = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated process initializes WordPress filter stack.
		$GLOBALS['wp_current_filter'] = array();
		$this->set_wpdb_global( $wpdb );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated process supplies the required WordPress version for release-updater activation.
		$GLOBALS['wp_version'] = '7.0';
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
				if ( in_array( SiteKeyStore::OPTION_NAME, $args, true ) ) {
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
				if ( str_contains( $sql, SiteKeyStore::OPTION_NAME ) ) {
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
		$bodies      = array(
			$base_url . '/releases?per_page=20&page=1'     => array( $release_obj ),
			$base_url                                      => array(
				'id'        => (int) $repo_id,
				'full_name' => $repo_locator,
				'html_url'  => $canonical_uri,
			),
			$base_url . '/releases/9001'                   => $release_obj,
			$base_url . '/commits/' . rawurlencode( $tag ) => str_repeat( 'c', 40 ),
		);
		$responses   = array();
		foreach ( $bodies as $url => $body ) {
			$responses[ $url ] = array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Isolated process builds deterministic GitHub API fixture payloads without wp_json_encode().
				'body'     => is_string( $body ) ? $body : (string) json_encode( $body ),
			);
		}
		$GLOBALS['ran_booster_test_http_requests']  = array();
		$GLOBALS['ran_booster_test_http_responses'] = $responses;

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
		$zip = new ZipArchive();
		self::assertTrue( $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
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
	): NativePackageUpdater {
		$canonical_uri = 'https://github.com/' . $repo_locator;
		$descriptor    = null;
		if ( is_string( $release_zip ) ) {
			$sha256 = hash_file( 'sha256', $release_zip );
			$size   = filesize( $release_zip );
			self::assertIsString( $sha256 );
			self::assertIsInt( $size );
			$descriptor = IdentityDescriptor::create(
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
		$adapter = new class( $release_zip, $descriptor ) implements ReleaseAdapter {
			public function __construct(
				private ?string $release_zip,
				private ?IdentityDescriptor $descriptor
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

			public function inspect( string $release_identity, ?string $expected_tag = null ): IdentityDescriptor {
				unset( $release_identity, $expected_tag );
				if ( null === $this->descriptor ) {
					throw new RuntimeException( 'Not used in this test.' );
				}

				return $this->descriptor;
			}

			public function acquire( IdentityDescriptor $descriptor ): TemporaryArtifact {
				if ( null === $this->release_zip ) {
					throw new RuntimeException( 'Not used in this test.' );
				}
				$copy = dirname( $this->release_zip ) . '/acquired-' . bin2hex( random_bytes( 6 ) ) . '.zip';
				copy( $this->release_zip, $copy );
				$identity = TemporaryArchive::read_stat( $copy );
				if ( null === $identity ) {
					throw new RuntimeException( 'Unable to stat acquired fixture archive.' );
				}

				return new TemporaryArtifact(
					$copy,
					$descriptor->to_array()['artifact_sha256'],
					$identity
				);
			}
		};

		$shared_runtime = array(
			'canonical_update_uri'       => $canonical_uri,
			'installed_package_identity' => $installed_identity,
			'maximum_artifact_bytes'     => 52428800,
			'php_runtime_version'        => PHP_VERSION,
			'provider_code'              => 'github',
			'target_type'                => 'plugin',
			'theme_template'             => '',
			'wordpress_runtime_version'  => '7.0',
		);
		$updater        = NativePackageUpdater::from_configuration(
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
			$shared_runtime + array(
				'canonical_repository_locator' => $repo_locator,
				'network_id'                   => 1,
				'release_channel'              => 'stable',
				'stable_repository_identity'   => $repo_id,
				'update_policy'                => 'manual',
			),
			$adapter,
			$wpdb,
			$shared_runtime + array(
				'archive_root'        => basename( $installed_dir ),
				'header_file'         => basename( $installed_identity ),
				'metadata_name'       => $plugin_name,
				'repository_identity' => $repo_id,
				'repository_locator'  => $repo_locator,
			),
			operation_guard: static fn (): bool => true
		);
		self::assertInstanceOf( NativePackageUpdater::class, $updater );

		return $updater;
	}

	private static function define_runtime_constant( string $name, mixed $value ): void {
		if ( ! defined( $name ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- Isolated process defines WordPress/Booster runtime constants under test.
			define( $name, $value );
		}
	}

	private static function plugin_header( string $name, string $version, string $update_uri ): string {
		return "<?php\n/**\n * Plugin Name: {$name}\n * Version: {$version}\n * Update URI: {$update_uri}\n */\n";
	}

	private static function ensure_directory( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated fixture directory in sys_get_temp_dir().
			self::assertTrue( mkdir( $directory, 0700, true ) );
		}
	}

	private function write_fixture_file( string $path, string $contents ): void {
		self::ensure_directory( dirname( $path ) );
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
		$directories = array();
		$iterator    = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			if ( $item->isDir() ) {
				$directories[] = $item->getPathname();
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup in sys_get_temp_dir().
				unlink( $item->getPathname() );
			}
		}
		$directories[] = $directory;
		foreach ( $directories as $dir_path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test fixture cleanup in sys_get_temp_dir().
			rmdir( $dir_path );
		}
	}

	/** @return array{hook:string,callback:callable,priority:int,acceptedArgs:int} */
	private function hook_entry( string $hook, int $priority ): array {
		$matches = array_values(
			array_filter(
				$GLOBALS['ran_booster_runtime_actions'],
				static fn ( array $entry ): bool => ( $entry['hook'] ?? null ) === $hook && ( $entry['priority'] ?? null ) === $priority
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
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
		$GLOBALS['ran_booster_runtime_actions'] = array();
		$GLOBALS['ran_booster_ctx_is_admin']    = $is_admin;
		$GLOBALS['ran_booster_ctx_doing_cron']  = $doing_cron;
		$GLOBALS['ran_booster_ctx_doing_ajax']  = $doing_ajax;

		$shim_code = 'function is_admin(): bool { return true === ( $GLOBALS["ran_booster_ctx_is_admin"] ?? false ); }';
		if ( $define_cron_function ) {
			$shim_code .= 'function wp_doing_cron(): bool { return true === ( $GLOBALS["ran_booster_ctx_doing_cron"] ?? false ); }';
		}
		if ( $define_ajax_function ) {
			$shim_code .= 'function wp_doing_ajax(): bool { return true === ( $GLOBALS["ran_booster_ctx_doing_ajax"] ?? false ); }';
		}
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated process defines the exact WordPress context predicates under test.
		eval( $shim_code );
	}

	/**
	 * @param callable():void|null $on_target_created
	 * @return array{
	 *   registrar: ManagedReleaseTargetRegistrar,
	 *   guard_db: RepositorySourceGuardDatabase,
	 *   counts: array{plugin_list:int,theme_list:int,config_reads:int,created_targets:int}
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
			$rows[] = self::guard_row( $type, $identifier, $repo_id );
		}
		if ( $include_branch_packages ) {
			$all_plugins['branch-plugin/branch-plugin.php'] = $this->stub_package( 'branch-plugin/branch-plugin.php', 'branch-plugin', '200001', 901, PackageSource::BRANCH );
			$all_themes['branch-theme']                     = $this->stub_package( 'branch-theme', 'branch-theme', '200002', 902, PackageSource::BRANCH );

			$rows[] = self::guard_row( 'plugin', 'branch-plugin/branch-plugin.php', '200001', PackageSource::BRANCH );
			$rows[] = self::guard_row( 'theme', 'branch-theme', '200002', PackageSource::BRANCH );
		}
		if ( $include_unauthorized_release ) {
			$all_plugins['unauthorized-release/unauthorized-release.php'] = $this->stub_package( 'unauthorized-release/unauthorized-release.php', 'unauthorized-release', '200003', 903 );

			$rows[] = self::guard_row( 'plugin', 'unauthorized-release/unauthorized-release.php', '200003' );
		}

		$plugin_repo = $this->stub_plugin_repository(
			all_plugins: $all_plugins,
			release_plugins: static function () use ( &$counts, $plugins ): array {
				++$counts['plugin_list'];

				return $plugins;
			}
		);
		$theme_repo  = $this->stub_theme_repository(
			all_themes: $all_themes,
			release_themes: static function () use ( &$counts, $themes ): array {
				++$counts['theme_list'];

				return $themes;
			}
		);
		$store       = new class( $configs, $counts ) extends ManagedReleaseStore {
			/**
			 * @param array<string, ManagedReleaseConfiguration>                                 $configurations
			 * @param array{plugin_list:int,theme_list:int,config_reads:int,created_targets:int} $counts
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

		$guard_db       = new RepositorySourceGuardDatabase();
		$guard_db->rows = $rows;
		$providers      = new ProviderRegistry(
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
			self_plugin_identifier: self::SELF_PLUGIN,
			release_bridge: RuntimeReleaseProvider::bridge( $providers )
		);

		return array(
			'registrar' => $registrar,
			'guard_db'  => $guard_db,
			'counts'    => &$counts,
		);
	}

	/** @return object{type:string,package:string,source:string,provider:string,provider_repository_id:string} */
	private static function guard_row(
		string $type,
		string $identifier,
		string $repository_id,
		PackageSource $source = PackageSource::RELEASE_ASSET
	): object {
		return (object) array(
			'type'                   => 'plugin' === $type ? '1' : '2',
			'package'                => $identifier,
			'source'                 => $source->value,
			'provider'               => 'gh',
			'provider_repository_id' => $repository_id,
		);
	}

	private function stub_package(
		string $identifier,
		string $slug,
		string $repository_id,
		int $index,
		PackageSource $source = PackageSource::RELEASE_ASSET,
		int $source_revision = 1,
		string $credential_id = '',
		bool $is_private = false
	): Package {
		$package = $this->createStub( AbstractPackage::class );
		$uuid    = sprintf( '11111111-1111-4111-8111-%012d', $index );
		$package->method( 'get_adoption_token' )->willReturn( 'gh:' . $repository_id . ':' . $uuid );
		$package->method( 'get_identifier' )->willReturn( $identifier );
		$package->method( 'get_slug' )->willReturn( $slug );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::MANUAL );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_source_revision' )->willReturn( $source_revision );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_repository' )->willReturn(
			new ManagedRepository( 'gh', 'owner/' . $slug, $repository_id, 'main', $is_private, '' === $credential_id ? null : $credential_id )
		);
		$package->method( 'get_provider_repository_id' )->willReturn( $repository_id );
		$package->method( 'get_credential_id' )->willReturn( $credential_id );
		$package->method( 'get_private' )->willReturn( $is_private );
		$package->method( 'get_version' )->willReturn( '1.0.0' );
		$package->method( 'get_subdirectory' )->willReturn( null );

		return $package;
	}
}
