<?php
/**
 * Request-context, deferred registration, offer-cache invalidation, and post-self-update guard tests for ManagedReleaseTargetRegistrar.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use FilesystemIterator;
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
	private const array SELF_PRE_INSTALL = array(
		'plugin'      => self::SELF_PLUGIN,
		'temp_backup' => array(
			'slug' => 'ran-booster',
			'dir'  => 'plugins',
		),
	);
	private const array SELF_HOOK_EXTRA  = self::SELF_PRE_INSTALL + array(
		'action' => 'update',
		'type'   => 'plugin',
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
	public function test_request_context_gating_deferral_and_offer_cache_lifecycle(): void {
		foreach ( array( 'DOING_CRON', 'DOING_AJAX', 'WP_CLI', 'XMLRPC_REQUEST', 'REST_REQUEST', 'ALTERNATE_WP_CRON' ) as $constant ) {
			self::assertFalse( defined( $constant ), $constant . ' must start undefined.' );
		}
		$this->load_runtime_shims( false, false, false );
		$this->assert_service_provider_wiring_and_function_contexts();

		$this->set_context_flags( false, false, false );
		$this->assert_public_frontend_defers_registration_until_transient_or_rest_request();

		$GLOBALS['ran_booster_ctx_is_admin'] = true;
		$this->load_offer_cache_shims();
		$this->assert_offer_cache_skip_memoize_and_failure_recovery();
		$this->assert_release_recheck_invalidates_offer_cache_paths();
		$this->assert_connect_existing_adoption_invalidates_offer_cache();
		$this->assert_credential_reassignment_invalidates_offer_cache();
		$this->assert_transient_source_guard_outage_fails_closed_without_caching();
	}

	private function assert_service_provider_wiring_and_function_contexts(): void {
		$this->set_wpdb_global( (object) array( 'prefix' => 'wp_' ) );
		$container = new CoreContainer();
		( new BoosterServiceProvider() )->register( $container, new Booster( $container ), new stdClass(), self::SELF_PLUGIN, array( 'version' => '1.0.0-beta.51' ) );
		$source_guard = ( new ReflectionProperty( ManagedReleaseTargetRegistrar::class, 'source_guard' ) )->getValue( $container->make( ManagedReleaseTargetRegistrar::class ) );
		self::assertInstanceOf( RepositorySourceGuard::class, $source_guard );
		self::assertSame( $container->make( Database::class ), ( new ReflectionProperty( RepositorySourceGuard::class, 'lifecycle' ) )->getValue( $source_guard ) );
		unset( $GLOBALS['wpdb'] );

		foreach ( array(
			'admin'         => array( true, false, false ),
			'cron_function' => array( false, true, false ),
			'ajax_function' => array( false, false, true ),
		) as $context => [ $is_admin, $doing_cron, $doing_ajax ] ) {
			$GLOBALS['ran_booster_runtime_actions'] = array();
			$this->set_context_flags( $is_admin, $doing_cron, $doing_ajax );
			$harness = $this->build_harness( 2 );
			$harness['registrar']->register();
			$this->assert_eager_update_capable_registration( $harness, $context );
		}
	}

	private function assert_public_frontend_defers_registration_until_transient_or_rest_request(): void {
		$required_hooks = array( 'upgrader_pre_download', 'upgrader_pre_install', 'upgrader_process_complete', 'site_transient_update_plugins', 'site_transient_update_themes', 'rest_pre_dispatch', 'rest_api_init' );
		foreach ( array(
			'zero targets' => 0,
			'one target'   => 1,
			'ten targets'  => 10,
		) as $label => $target_count ) {
			$GLOBALS['ran_booster_runtime_actions'] = array();
			$harness                                = $this->build_harness( $target_count );
			$harness['registrar']->register();
			$this->assert_registration_counts( $harness, 0, $label );

			$hooks = array_column( $GLOBALS['ran_booster_runtime_actions'], 'hook' );
			foreach ( $required_hooks as $required_hook ) {
				self::assertContains( $required_hook, $hooks, $label );
			}
			self::assertNotContains( 'ran_wp_release_updater_check_started_v1', $hooks, $label );
			self::assertNotContains( 'ran_wp_release_updater_check_completed_v1', $hooks, $label );

			$unmanaged = self::plugin_update_extra( 'unmanaged/unmanaged.php' );
			self::assertFalse( $harness['registrar']->authorize_native_download( false, 'unmanaged.zip', new stdClass(), $unmanaged ), $label );
			self::assertTrue( $harness['registrar']->fence_native_mutation( true, $unmanaged ), $label );
			self::assertFalse( $harness['registrar']->authorize_native_download( false, 'ran-booster.zip', self::bulk_upgrader( 1 ), self::plugin_update_extra( self::SELF_PLUGIN ) ), $label );
			if ( 0 < $target_count ) {
				$managed = self::plugin_update_extra( 'plugin-1/plugin-1.php' );
				self::assert_wp_error_code( $harness['registrar']->authorize_native_download( false, 'managed.zip', new stdClass(), $managed ), 'ran_booster_native_update_authority_changed', $label );
				self::assert_wp_error_code( $harness['registrar']->fence_native_mutation( true, $managed ), 'ran_booster_native_update_authority_changed', $label );
			}
		}

		// Lazy transient read registers targets once before priority 10 and suppresses branch/unauthorized offers.
		$GLOBALS['ran_booster_runtime_actions'] = array();
		$runs                                   = array_fill_keys( array( 'registered', 'plugin_runs', 'theme_runs' ), 0 );
		$add_blocker                            = static function ( string $hook, string $counter, string $blocked ) use ( &$runs ): void {
			add_filter(
				$hook,
				static function ( mixed $transient ) use ( &$runs, $counter, $blocked ): mixed {
					++$runs[ $counter ];
					if ( is_object( $transient ) && isset( $transient->response ) && is_array( $transient->response ) ) {
						unset( $transient->response[ $blocked ] );
					}

					return $transient;
				},
				10
			);
		};
		$lazy_harness                           = $this->build_harness(
			2,
			true,
			true,
			static function () use ( &$runs, $add_blocker ): void {
				if ( 0 === $runs['registered']++ ) {
					$add_blocker( 'site_transient_update_plugins', 'plugin_runs', 'updater-blocked/updater-blocked.php' );
					$add_blocker( 'site_transient_update_themes', 'theme_runs', 'updater-blocked-theme' );
				}
			}
		);
		$lazy_harness['registrar']->register();
		$this->assert_registration_counts( $lazy_harness, 0, 'lazy before read' );
		self::assertLessThan( 10, $this->hook_entry( 'site_transient_update_plugins', PHP_INT_MIN )['priority'] );
		self::assertLessThan( 10, $this->hook_entry( 'site_transient_update_themes', PHP_INT_MIN )['priority'] );
		$this->hook_entry( 'site_transient_update_plugins', PHP_INT_MAX );
		$this->hook_entry( 'site_transient_update_themes', PHP_INT_MAX );

		$plugin_transient = self::offer_transient( array( 'branch-plugin/branch-plugin.php', 'plugin-1/plugin-1.php', 'updater-blocked/updater-blocked.php', 'unauthorized-release/unauthorized-release.php', 'unrelated/unrelated.php' ) );
		$filtered_plugins = $this->apply_filters_in_priority_order( 'site_transient_update_plugins', $plugin_transient );
		self::assertSame( $plugin_transient, $filtered_plugins );
		self::assertSame( 1, $runs['plugin_runs'] );
		self::assert_offer_keys( $filtered_plugins->response, array( 'plugin-1/plugin-1.php', 'unrelated/unrelated.php' ), array( 'updater-blocked/updater-blocked.php', 'branch-plugin/branch-plugin.php', 'unauthorized-release/unauthorized-release.php' ) );
		$this->assert_registration_counts( $lazy_harness, 2, 'lazy plugin read' );
		$lazy_hooks = array_column( $GLOBALS['ran_booster_runtime_actions'], 'hook' );
		self::assertContains( 'ran_wp_release_updater_check_started_v1', $lazy_hooks );
		self::assertContains( 'ran_wp_release_updater_check_completed_v1', $lazy_hooks );

		$this->apply_filters_in_priority_order( 'site_transient_update_plugins', $plugin_transient );
		self::assertSame( 2, $runs['plugin_runs'] );

		$theme_transient = self::offer_transient( array( 'branch-theme', 'theme-2', 'updater-blocked-theme', 'unrelated-theme' ) );
		$filtered_themes = $this->apply_filters_in_priority_order( 'site_transient_update_themes', $theme_transient );
		self::assertSame( $theme_transient, $filtered_themes );
		self::assertSame( 1, $runs['theme_runs'] );
		self::assert_offer_keys( $filtered_themes->response, array( 'theme-2', 'unrelated-theme' ), array( 'updater-blocked-theme', 'branch-theme' ) );
		$this->assert_registration_counts( $lazy_harness, 2, 'lazy theme read' );

		$register_deferred = function (): array {
			$GLOBALS['ran_booster_runtime_actions'] = array();
			$harness                                = $this->build_harness( 4 );
			$harness['registrar']->register();

			return array( $harness, $this->hook_entry( 'rest_api_init', 1 ), $this->hook_entry( 'rest_pre_dispatch', PHP_INT_MIN ) );
		};
		[ $rest_dispatch_harness, $rest_init_a, $rest_dispatch_a ] = $register_deferred();
		self::assertSame( 0, $rest_init_a['acceptedArgs'] );

		$sentinel = new stdClass();
		$rest_init_a['callback']();
		self::assertSame( $sentinel, $rest_dispatch_a['callback']( $sentinel ) );
		$this->assert_registration_counts( $rest_dispatch_harness, 0, 'early rest_api_init' );

		[ $rest_init_harness, $rest_init_b, $rest_dispatch_b ] = $register_deferred();
		self::define_runtime_constant( 'REST_REQUEST', true );

		$GLOBALS['ran_booster_runtime_actions'] = array();
		self::assertSame( $sentinel, $rest_dispatch_a['callback']( $sentinel ) );
		$this->assert_registration_counts( $rest_dispatch_harness, 4, 'rest_pre_dispatch recovery', true );
		$rest_hooks = array_column( $GLOBALS['ran_booster_runtime_actions'], 'hook' );
		self::assertContains( 'ran_wp_release_updater_check_started_v1', $rest_hooks );
		self::assertContains( 'ran_wp_release_updater_check_completed_v1', $rest_hooks );

		self::assertSame( $sentinel, $rest_dispatch_a['callback']( $sentinel ) );
		$rest_init_a['callback']();
		$this->assert_registration_counts( $rest_dispatch_harness, 4, 'rest_pre_dispatch idempotent' );

		$rest_init_b['callback']();
		$this->assert_registration_counts( $rest_init_harness, 4, 'rest_api_init' );
		self::assertSame( $sentinel, $rest_dispatch_b['callback']( $sentinel ) );
		$this->assert_registration_counts( $rest_init_harness, 4, 'rest_api_init idempotent' );

		$GLOBALS['ran_booster_runtime_actions'] = array();
		$eager_rest_harness                     = $this->build_harness( 2 );
		$eager_rest_harness['registrar']->register();
		$this->assert_eager_update_capable_registration( $eager_rest_harness, 'rest_constant' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'constant_update_context_provider' )]
	public function test_update_capable_constant_contexts_register_all_eligible_targets( string $context, string $constant, bool $define_cron_function, bool $define_ajax_function ): void {
		$this->load_runtime_shims( false, false, false, $define_cron_function, $define_ajax_function );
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
		self::define_isolated_functions(
			'function is_multisite(): bool { return true; }'
			. 'function add_action( string $h, callable $c, int $p = 10, int $a = 1 ): bool { unset( $h, $c, $p, $a ); return true; }'
			. 'function register_activation_hook( string $f, callable $c ): void { unset( $f, $c ); } function register_deactivation_hook( string $f, callable $c ): void { unset( $f, $c ); }'
			. 'function get_file_data( string $f, array $h, string $c = "" ): array { unset( $f, $h, $c ); $GLOBALS["ran_booster_header_read_count"] = ( $GLOBALS["ran_booster_header_read_count"] ?? 0 ) + 1; return array(); }'
		);
		$GLOBALS['ran_booster_header_read_count'] = 0;
		require dirname( __DIR__, 2 ) . '/ran-booster.php';
		self::assertSame( 'multisite_unsupported', constant( 'RAN_BOOSTER_RUNTIME_MODE' ) );
		self::assertSame( 0, $GLOBALS['ran_booster_header_read_count'] );
	}

	public function test_installation_facts_and_base_view_reuse_bootstrap_plugin_headers_without_disk_reads(): void {
		$keys  = array( 'ran_booster_test_file_data_calls', 'ran_booster_support_header_reads', 'ran_booster_admin_view_year', 'ran_booster_admin_view_plugin_headers' );
		$saved = array();
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				$saved[ $key ] = $GLOBALS[ $key ];
			}
		}

		try {
			$GLOBALS['ran_booster_test_file_data_calls']      = array();
			$GLOBALS['ran_booster_support_header_reads']      = array();
			$GLOBALS['ran_booster_admin_view_year']           = '2026';
			$GLOBALS['ran_booster_admin_view_plugin_headers'] = array(
				'author'     => 'Disk Fallback Author',
				'author_uri' => 'https://example.test/disk-fallback',
				'version'    => '9.9.9-disk',
			);

			self::assertSame( '1.0.0-beta.51', ( new InstallationFacts( new ProviderRegistry(), installed_version: '1.0.0-beta.51' ) )->core()['installed_version'] );
			self::assertSame( array(), $GLOBALS['ran_booster_test_file_data_calls'] );
			self::assertSame( array(), $GLOBALS['ran_booster_support_header_reads'] );

			$plugin_headers = array(
				'author'     => 'Bootstrap Author',
				'author_uri' => 'https://example.test/bootstrap-author',
				'version'    => '1.0.0-beta.51',
			);
			$messages       = array();
			$view           = 'index';
			$tab_view       = 'documentation.php';
			$tabs           = array();
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/base.php';
			$html = (string) ob_get_clean();

			foreach ( array( 'class="ran-admin-shell-footer"', 'Rockets Are Nostalgic', 'Booster 1.0.0-beta.51' ) as $expected ) {
				self::assertStringContainsString( $expected, $html );
			}
			self::assertStringNotContainsString( 'Disk Fallback Author', $html );
			self::assertStringNotContainsString( '9.9.9-disk', $html );
			self::assertSame( array(), $GLOBALS['ran_booster_test_file_data_calls'] );

			$dashboard = ( new ReflectionClass( Dashboard::class ) )->newInstanceWithoutConstructor();
			$dashboard->set_plugin_headers( $plugin_headers );
			$version_method = new ReflectionMethod( Dashboard::class, 'plugin_version' );
			self::assertSame( '1.0.0-beta.51', $version_method->invoke( $dashboard ) );
			self::assertSame( array(), $GLOBALS['ran_booster_test_file_data_calls'] );
			foreach ( array( array( 'author' => 'Partial Only' ), array( 'version' => '' ) ) as $partial ) {
				$dashboard->set_plugin_headers( $partial );
				self::assertSame( '9.9.9-disk', $version_method->invoke( $dashboard ) );
			}
		} finally {
			foreach ( $keys as $key ) {
				unset( $GLOBALS[ $key ] );
			}
			if ( array_key_exists( 'ran_booster_test_file_data_calls', $saved ) ) {
				$GLOBALS['ran_booster_test_file_data_calls'] = $saved['ran_booster_test_file_data_calls'];
			}
			if ( array_key_exists( 'ran_booster_support_header_reads', $saved ) ) {
				$GLOBALS['ran_booster_support_header_reads'] = $saved['ran_booster_support_header_reads'];
			}
			if ( array_key_exists( 'ran_booster_admin_view_year', $saved ) ) {
				$GLOBALS['ran_booster_admin_view_year'] = $saved['ran_booster_admin_view_year'];
			}
			if ( array_key_exists( 'ran_booster_admin_view_plugin_headers', $saved ) ) {
				$GLOBALS['ran_booster_admin_view_plugin_headers'] = $saved['ran_booster_admin_view_plugin_headers'];
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_public_frontend_self_update_short_circuits_deferred_hooks_and_fails_closed_for_managed_targets(): void {
		self::assertFalse( defined( 'REST_REQUEST' ) );
		$this->load_runtime_shims( false, false, false );
		$harness  = $this->build_harness( 2 );
		$upgrader = self::bulk_upgrader( 2 );
		$harness['registrar']->register();
		self::assertFalse( $harness['registrar']->authorize_native_download( false, 'ran-booster.zip', $upgrader, self::SELF_PRE_INSTALL ) );
		self::assertTrue( $harness['registrar']->fence_native_mutation( true, self::SELF_PRE_INSTALL ) );

		$autoloaded = self::capture_ran_autoloads(
			function () use ( $harness, $upgrader ): void {
				$ordinary = array(
					'plugin'      => 'unmanaged/unmanaged.php',
					'temp_backup' => array(
						'slug' => 'unmanaged',
						'dir'  => 'plugins',
					),
				);
				self::assertFalse( $harness['registrar']->authorize_native_download( false, 'unmanaged.zip', $upgrader, $ordinary ) );
				self::assertTrue( $harness['registrar']->fence_native_mutation( true, $ordinary ) );
				self::assert_wp_error_code( $harness['registrar']->authorize_native_download( false, 'managed.zip', $upgrader, array( 'plugin' => 'plugin-1/plugin-1.php' ) ), 'ran_booster_native_update_unsupported_context' );
				self::assert_wp_error_code( $harness['registrar']->authorize_native_download( false, 'ran-booster.zip', $upgrader, self::SELF_PRE_INSTALL ), 'ran_booster_native_update_unsupported_context' );

				self::define_runtime_constant( 'REST_REQUEST', true );
				$this->hook_entry( 'rest_api_init', 1 )['callback']();
				$sentinel = new stdClass();
				self::assertSame( $sentinel, $this->hook_entry( 'rest_pre_dispatch', PHP_INT_MIN )['callback']( $sentinel ) );
				$filtered = $this->apply_filters_in_priority_order( 'site_transient_update_plugins', self::offer_transient( array( 'plugin-1/plugin-1.php', 'unmanaged/unmanaged.php' ) ) );
				self::assert_offer_keys( $filtered->response, array( 'unmanaged/unmanaged.php' ), array( 'plugin-1/plugin-1.php' ) );
			}
		);
		self::assertSame( array( array(), 0 ), array( $autoloaded, $harness['counts']['created_targets'] ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_self_update_gates_discovery_and_preserves_staging_verification_through_shutdown(): void {
		$plugin_root       = sys_get_temp_dir() . '/ran-booster-self-update-' . bin2hex( random_bytes( 6 ) );
		$bitbucket_catalog = array_values( array_filter( Booster::extension_declarations( false ), static fn ( array $entry ): bool => 'ran-booster-bitbucket/ran-booster-bitbucket.php' === ( $entry['plugin'] ?? null ) ) )[0] ?? null;
		self::assertIsArray( $bitbucket_catalog );
		$bitbucket_version = (string) $bitbucket_catalog['release_version'];
		$bitbucket_uri     = (string) $bitbucket_catalog['canonical_update_uri'];

		try {
			$this->write_fixture_file( $plugin_root . '/managed-private/managed-private.php', self::plugin_header( 'Managed Private', '1.0.0', 'https://github.com/owner/managed-private' ) );
			$this->write_fixture_file( $plugin_root . '/ran-booster/ran-booster.php', self::plugin_header( 'RAN Booster', '1.0.0', self::SELF_UPDATE_URI ) );
			$this->write_fixture_file( $plugin_root . '/ran-booster-bitbucket/ran-booster-bitbucket.php', self::plugin_header( 'Bitbucket Cloud', '0.0.1', $bitbucket_uri ) );
			self::ensure_directory( $plugin_root . '/secrets' );

			foreach ( (array) ( $bitbucket_catalog['required_apis'] ?? array() ) as $marker => $api_version ) {
				if ( is_string( $marker ) ) {
					self::define_runtime_constant( $marker, $api_version );
				}
			}
			self::define_runtime_constant( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $plugin_root . '/secrets' );
			$this->load_wp_hook_and_extension_shims( $plugin_root, (string) $bitbucket_catalog['repository'], (string) $bitbucket_catalog['repository_id'], $bitbucket_version, (string) $bitbucket_catalog['asset_sha256'], $bitbucket_uri );

			// Phase 1 MUST run first on a cold process before any unlatched discovery loads PackageMutationGuard or WpPusherCoexistencePolicy.
			$this->assert_post_latch_discovery_for_managed_and_extension_targets( $bitbucket_version, $bitbucket_uri, true );
			$this->assert_post_latch_discovery_for_managed_and_extension_targets( $bitbucket_version, $bitbucket_uri, false );
			$this->assert_self_update_preserves_staging_verification_and_shutdown_finalization( $plugin_root );
		} finally {
			self::remove_tree( $plugin_root );
		}
	}

	private function assert_self_update_preserves_staging_verification_and_shutdown_finalization( string $plugin_root ): void {
		$booster_dir = $plugin_root . '/ran-booster';
		$other_dir   = $plugin_root . '/other-plugin';
		$this->write_fixture_file( $other_dir . '/other-plugin.php', self::plugin_header( 'Other Plugin', '1.0.0', 'https://github.com/owner/other-plugin' ) );
		$release_zip = $this->create_fixture_plugin_zip( $plugin_root . '/release-ran-booster-2.0.0.zip', self::SELF_PLUGIN, self::plugin_header( 'RAN Booster', '2.0.0', self::SELF_UPDATE_URI ) );

		[ $wpdb, $self_updater, $staged_root, $staged_dir, $upgrader, $lock_token ] = $this->begin_self_update_attempt( $booster_dir, $release_zip, $plugin_root . '/staged', '2.0.0', 2, $other_dir );
		$pending = ( new ReflectionProperty( $self_updater, 'attempt' ) )->getValue( $self_updater );
		self::assertInstanceOf( InstallAttempt::class, $pending );
		self::assertTrue( $pending->extraction_admitted );
		self::assertFalse( $pending->staging_verified() );
		self::assertTrue( $this->apply_wp_filter( 'upgrader_pre_install', true, self::SELF_HOOK_EXTRA ) );
		self::assertFalse( $pending->staging_verified() );
		self::assertSame( $staged_dir, $this->apply_wp_filter( 'upgrader_source_selection', $staged_dir, $staged_root, $upgrader, self::SELF_HOOK_EXTRA ) );
		self::assertTrue( $pending->staging_verified() );

		$this->write_fixture_file( $booster_dir . '/ran-booster.php', self::plugin_header( 'RAN Booster', '2.0.0', self::SELF_UPDATE_URI ) );
		self::assert_wp_error_code( $this->apply_wp_filter( 'upgrader_pre_download', false, 'ran-wp-release-updater:v1:repeat', $upgrader, self::SELF_HOOK_EXTRA ), 'ran_booster_native_update_unsupported_context' );
		self::assert_wp_error_code( $this->apply_wp_filter( 'upgrader_pre_install', true, self::SELF_HOOK_EXTRA ), 'ran_booster_native_update_unsupported_context' );
		self::assert_wp_error_code( $this->apply_wp_filter( 'upgrader_source_selection', new WP_Error( 'repeat_source', 'repeat' ), '/tmp', $upgrader, self::SELF_HOOK_EXTRA ), 'repeat_source' );
		self::assertSame( array( true, true, $lock_token, 0 ), array( $pending->active, $pending->staging_verified(), $wpdb->lock_value, $wpdb->delete_count ) );

		$install_result = array(
			'source'             => $staged_dir,
			'source_files'       => array( 'ran-booster.php' ),
			'destination'        => $booster_dir,
			'destination_name'   => 'ran-booster',
			'local_destination'  => $plugin_root,
			'remote_destination' => $booster_dir,
			'clear_destination'  => true,
		);
		self::assertSame( $install_result, $this->apply_wp_filter( 'upgrader_install_package_result', $install_result, self::SELF_HOOK_EXTRA ) );
		self::assertTrue( $pending->install_result_captured );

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
		self::assertTrue( $pending->completion_observed );
		$status_before = $self_updater->status();
		self::assertNull( $status_before['last_native_outcome'] );
		self::assert_wp_error_code( $this->apply_wp_filter( 'upgrader_pre_download', false, 'invalid-token', $upgrader, self::plugin_update_extra( 'other-plugin/other-plugin.php' ) ), 'ran_wp_release_updater_unverified_pre_download' );

		$this->do_wp_action( 'shutdown' );
		$status_after = $self_updater->status();
		$outcome      = $status_after['last_native_outcome'];
		self::assertIsArray( $outcome );
		self::assertSame( array( 'verified_success', '2.0.0', null, 1 ), array( $outcome['outcome'], $outcome['version'], $wpdb->lock_value, $wpdb->delete_count ) );

		[ $t_wpdb, $t_updater, $t_root, $t_dir, $t_upgrader ] = $this->begin_self_update_attempt( $booster_dir, $release_zip, $plugin_root . '/staged-tampered', '9.9.9', 1 );
		self::assertTrue( $this->apply_wp_filter( 'upgrader_pre_install', true, self::SELF_HOOK_EXTRA ) );
		self::assert_wp_error_code( $this->apply_wp_filter( 'upgrader_source_selection', $t_dir, $t_root, $t_upgrader, self::SELF_HOOK_EXTRA ), 'ran_wp_release_updater_staged_package_identity_invalid' );

		$t_pending = ( new ReflectionProperty( $t_updater, 'attempt' ) )->getValue( $t_updater );
		self::assertInstanceOf( InstallAttempt::class, $t_pending );
		self::assertSame( array( false, false, null, 1 ), array( $t_pending->staging_verified(), $t_pending->active, $t_wpdb->lock_value, $t_wpdb->delete_count ) );
	}

	private function assert_offer_cache_skip_memoize_and_failure_recovery(): void {
		$plugin_reads    = 0;
		$theme_reads     = 0;
		$authority_reads = 0;
		/** @var bool $fail_inventory */
		$fail_inventory = false;
		$branch_plugin  = $this->stub_package( 'branch-plugin/branch-plugin.php', 'branch-plugin', '300001', 1, PackageSource::BRANCH );
		$stale_release  = $this->stub_package( 'stale-plugin/stale-plugin.php', 'stale-plugin', '300002', 2 );
		$registrar      = $this->make_registrar(
			$this->stub_plugin_repository(
				array(
					'branch-plugin/branch-plugin.php' => $branch_plugin,
					'stale-plugin/stale-plugin.php'   => $stale_release,
				),
				release_plugins: static fn (): array => array( 'stale-plugin/stale-plugin.php' => $stale_release ),
				inventory_reads: $plugin_reads,
				authority_reads: $authority_reads,
				fail_inventory: $fail_inventory
			),
			$this->stub_theme_repository( array(), release_themes: static fn (): array => array(), inventory_reads: $theme_reads ),
			register: true
		)['registrar'];

		$this->filter_offers( $registrar, array() );
		$this->filter_offers( $registrar, array(), 'theme' );
		self::assertSame( array( 0, 0, 0 ), array( $plugin_reads, $theme_reads, $authority_reads ) );

		foreach ( array( 1, 2 ) as $_ ) {
			self::assert_offer_keys( $this->filter_offers( $registrar, array( 'unmanaged/other.php' ) ), array( 'unmanaged/other.php' ) );
		}
		self::assertSame( array( 1, 0 ), array( $plugin_reads, $authority_reads ) );

		$mixed = array( 'branch-plugin/branch-plugin.php', 'stale-plugin/stale-plugin.php', 'unmanaged/other.php' );
		self::assert_offer_keys( $this->filter_offers( $registrar, $mixed ), array( 'unmanaged/other.php' ), array( 'branch-plugin/branch-plugin.php', 'stale-plugin/stale-plugin.php' ) );
		self::assert_offer_keys( $this->filter_offers( $registrar, $mixed ), array(), array( 'branch-plugin/branch-plugin.php', 'stale-plugin/stale-plugin.php' ) );
		self::assertSame( array( 1, 1 ), array( $plugin_reads, $authority_reads ) );

		$registrar->withdraw_switch( 'plugin', 'stale-plugin/stale-plugin.php' );
		$fail_inventory = true;
		self::assert_offer_keys( $this->filter_offers( $registrar, array( 'stale-plugin/stale-plugin.php', 'unmanaged/other.php' ) ), array( 'unmanaged/other.php' ), array( 'stale-plugin/stale-plugin.php' ) );
		self::assertSame( 2, $plugin_reads );

		$fail_inventory = false;
		$this->filter_offers( $registrar, array( 'unmanaged/other.php' ) );
		self::assertSame( 3, $plugin_reads );
	}

	private function assert_release_recheck_invalidates_offer_cache_paths(): void {
		$GLOBALS['ran_booster_recheck_ext_cache'] = false;
		$GLOBALS['ran_booster_recheck_writes']    = array();
		$id                                       = 'plugin-1/plugin-1.php';
		$GLOBALS['ran_booster_recheck_raw']       = self::offer_transient( array( $id ), 1700000000 );
		$active                                   = $this->stub_package( $id, 'plugin-1', '100001', 1 );
		$changed                                  = $this->stub_package( $id, 'plugin-1', '100001', 1, source_revision: 2 );
		$live                                     = $active;
		$inventory_reads                          = 0;
		$authority_reads                          = 0;
		$registrar                                = $this->make_registrar(
			$this->stub_plugin_repository( self::live_map( $id, $live ), inventory_reads: $inventory_reads, authority_reads: $authority_reads ),
			$this->stub_theme_repository(),
			new RuntimeReleaseStore( array( "plugin\0" . $id => new ManagedReleaseConfiguration( 'plugin-1', 'plugin-1.php' ) ) ),
			array( self::guard_row( 'plugin', $id, '100001' ) ),
			register: true
		)['registrar'];

		self::assertArrayHasKey( $id, $this->filter_offers( $registrar, array( $id ) ) );
		self::assertSame( array( 1, 1 ), array( $inventory_reads, $authority_reads ) );

		$live = $changed;
		ReleaseRecheck::request( 'plugin', $id );
		self::assertContains( 'site_option:_site_transient_update_plugins', $GLOBALS['ran_booster_recheck_writes'] );
		self::assertArrayNotHasKey( $id, $this->filter_offers( $registrar, array( $id ) ) );
		self::assertSame( array( 2, 2 ), array( $inventory_reads, $authority_reads ) );

		$live = $active;
		ReleaseRecheck::evict( 'plugin', $id );
		self::assertArrayHasKey( $id, $this->filter_offers( $registrar, array( $id ) ) );

		$GLOBALS['ran_booster_recheck_ext_cache'] = true;
		$GLOBALS['ran_booster_recheck_raw']       = self::offer_transient( array( $id ), 1700000001 );
		$live                                     = $changed;
		ReleaseRecheck::request( 'plugin', $id );
		self::assertContains( 'cache:site-transient:update_plugins', $GLOBALS['ran_booster_recheck_writes'] );
		self::assertArrayNotHasKey( $id, $this->filter_offers( $registrar, array( $id ) ) );
		self::assertSame( array( 4, 4 ), array( $inventory_reads, $authority_reads ) );
	}

	private function assert_connect_existing_adoption_invalidates_offer_cache(): void {
		$id = 'linked-plugin/linked-plugin.php';
		/** @var array<string, Plugin> $managed */
		$managed         = array();
		$inventory_reads = 0;
		$plugin_repo     = $this->stub_plugin_repository(
			static function () use ( &$managed ): array {
				return $managed;
			},
			release_plugins: static fn (): array => array(),
			inventory_reads: $inventory_reads,
			installed: Plugin::from_wp_array(
				$id,
				array(
					'Name'    => 'Linked Plugin',
					'Version' => '1.0.0',
				)
			),
			on_adopt: static function ( Plugin $plugin ) use ( &$managed, $id ): PackageMutationResult {
				$managed[ $id ] = $plugin;

				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);
		$theme_repo      = $this->stub_theme_repository();
		$lock            = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'lock-token' );
		$lock->method( 'release' )->willReturn( true );

		$built = $this->make_registrar( $plugin_repo, $theme_repo, lock: $lock, register: true );
		self::assertArrayHasKey( $id, $this->filter_offers( $built['registrar'], array( $id ) ) );
		self::assertSame( 1, $inventory_reads );

		$removals   = new PackageRemovalService( $plugin_repo, $theme_repo, $this->createStub( PackageRemovalGateway::class ), null, $lock );
		$operations = new PackageOperationService( $plugin_repo, $theme_repo, $this->createStub( DeploymentCoordinator::class ), $removals, $lock, $built['guard'] );
		self::assertSame( 'linked', $operations->execute( PackageOperation::for_package_install( 'plugin', 'gh', 'owner/linked-plugin', 'main', '100042', 'picker', null, false, DeploymentPolicy::MANUAL, 'linked-plugin', null, true, $id ) )['status'] );

		self::assertArrayNotHasKey( $id, $this->filter_offers( $built['registrar'], array( $id ) ) );
		self::assertSame( 2, $inventory_reads );
	}

	private function assert_credential_reassignment_invalidates_offer_cache(): void {
		$plugin_id    = 'cred-plugin/cred-plugin.php';
		$theme_id     = 'cred-theme';
		$live_plugin  = $this->stub_package( $plugin_id, 'cred-plugin', '400001', 1 );
		$live_theme   = $this->stub_package( $theme_id, 'cred-theme', '400002', 2 );
		$plugin_reads = 0;
		$theme_reads  = 0;
		$registrar    = $this->make_registrar(
			$this->stub_plugin_repository( self::live_map( $plugin_id, $live_plugin ), inventory_reads: $plugin_reads ),
			$this->stub_theme_repository( self::live_map( $theme_id, $live_theme ), inventory_reads: $theme_reads ),
			new RuntimeReleaseStore(
				array(
					"plugin\0" . $plugin_id => new ManagedReleaseConfiguration( 'cred-plugin', 'cred-plugin.php' ),
					"theme\0" . $theme_id   => new ManagedReleaseConfiguration( 'cred-theme', 'style.css' ),
				)
			),
			array( self::guard_row( 'plugin', $plugin_id, '400001' ), self::guard_row( 'theme', $theme_id, '400002' ) ),
			register: true
		)['registrar'];

		self::assertArrayHasKey( $plugin_id, $this->filter_offers( $registrar, array( $plugin_id ) ) );
		self::assertArrayHasKey( $theme_id, $this->filter_offers( $registrar, array( $theme_id ), 'theme' ) );
		self::assertSame( array( 1, 1 ), array( $plugin_reads, $theme_reads ) );

		$live_plugin             = $this->stub_package( $plugin_id, 'cred-plugin', '400001', 1, source_revision: 2, credential_id: 'cred_new', is_private: true );
		$live_theme              = $this->stub_package( $theme_id, 'cred-theme', '400002', 2, source_revision: 2, credential_id: 'cred_new', is_private: true );
		$usage_db                = new CredentialUsageDatabase( '', '', '', '' );
		$usage_db->update_result = 2;
		self::assertSame( 2, ( new CredentialUsageReader( $usage_db, 'wp_ran_booster_packages', $this->createStub( Database::class ) ) )->reassign( 'gh', 'cred_old', 'cred_new' ) );

		self::assertArrayNotHasKey( $plugin_id, $this->filter_offers( $registrar, array( $plugin_id ) ) );
		self::assertArrayNotHasKey( $theme_id, $this->filter_offers( $registrar, array( $theme_id ), 'theme' ) );
		self::assertSame( array( 2, 2 ), array( $plugin_reads, $theme_reads ) );
	}

	private function assert_transient_source_guard_outage_fails_closed_without_caching(): void {
		$id              = 'guard-plugin/guard-plugin.php';
		$authority_reads = 0;
		$built           = $this->make_registrar(
			$this->stub_plugin_repository( array( $id => $this->stub_package( $id, 'guard-plugin', '500001', 1 ) ), authority_reads: $authority_reads ),
			$this->stub_theme_repository(),
			new RuntimeReleaseStore( array( "plugin\0" . $id => new ManagedReleaseConfiguration( 'guard-plugin', 'guard-plugin.php' ) ) ),
			array( self::guard_row( 'plugin', $id, '500001' ) ),
			register: true
		);

		$built['guard_db']->last_error = 'MySQL server has gone away';
		self::assertArrayNotHasKey( $id, $this->filter_offers( $built['registrar'], array( $id ) ) );
		self::assertSame( 1, $authority_reads );

		$built['guard_db']->last_error = '';
		self::assertArrayHasKey( $id, $this->filter_offers( $built['registrar'], array( $id ) ) );
		self::assertArrayHasKey( $id, $this->filter_offers( $built['registrar'], array( $id ) ) );
		self::assertSame( 2, $authority_reads );
	}

	private function assert_post_latch_discovery_for_managed_and_extension_targets( string $bitbucket_version, string $bitbucket_uri, bool $latch_self_update ): void {
		$wpdb = $this->create_recording_lock_wpdb();
		$this->reset_wp_hook_globals( $wpdb );

		$container = new CoreContainer();
		$runtime   = new Booster( $container );
		( new BoosterServiceProvider() )->register( $container, $runtime, ReleaseUpdaterBootstrap::register(), self::SELF_PLUGIN, array( 'version' => '1.0.0' ) );

		$plugin_repo = $this->stub_plugin_repository( array( 'managed-private/managed-private.php' => $this->stub_package( 'managed-private/managed-private.php', 'managed-private', '555001', 1, credential_id: 'cred-1', is_private: true ) ) );
		$plugin_repo->method( 'native_recovery_record' )->willReturn( null );
		$store = new RuntimeReleaseStore( array( "plugin\0managed-private/managed-private.php" => new ManagedReleaseConfiguration( 'managed-private', 'managed-private.php' ) ) );
		$container->bind( PluginRepository::class, $plugin_repo );
		$container->bind( ThemeRepository::class, $this->stub_theme_repository() );
		$container->bind( ManagedReleaseStore::class, $store );
		$container->make( ProviderRegistry::class )->seal();

		$registrar      = $container->make( ManagedReleaseTargetRegistrar::class );
		$guard_db       = new RepositorySourceGuardDatabase();
		$guard_db->rows = array( self::guard_row( 'plugin', 'managed-private/managed-private.php', '555001' ) );
		( new ReflectionProperty( ManagedReleaseTargetRegistrar::class, 'store' ) )->setValue( $registrar, $store );
		( new ReflectionProperty( ManagedReleaseTargetRegistrar::class, 'source_guard' ) )->setValue( $registrar, new RepositorySourceGuard( $guard_db, $this->createStub( Database::class ) ) );

		$registrar->register();
		( new ExtensionsController( $container, (string) $runtime->booster_path, (string) $runtime->booster_url ) )->register_updates();
		$this->do_wp_action( 'after_setup_theme' );
		self::assertTrue( $registrar->status( 'plugin', 'managed-private/managed-private.php' )?->active );
		self::assertArrayHasKey( 'update_plugins_github.com', $GLOBALS['wp_filter'] );

		if ( ! $latch_self_update ) {
			$this->apply_wp_filter( 'plugins_update_check_locales', array( 'en_US' ) );
			$offer = $this->check_github_offer( '0.0.1', $bitbucket_uri, 'ran-booster-bitbucket/ran-booster-bitbucket.php' );
			self::assertIsArray( $offer );
			self::assertSame( $bitbucket_version, $offer['version'] ?? null );
			self::assertCount( 3, $GLOBALS['ran_booster_test_http_requests'] );
			return;
		}

		self::assertFalse( class_exists( PackageMutationGuard::class, false ) );
		self::assertFalse( class_exists( WpPusherCoexistencePolicy::class, false ) );

		$upgrader = self::bulk_upgrader( 1 );
		self::assertFalse( $this->apply_wp_filter( 'upgrader_pre_download', false, 'ran-booster.zip', $upgrader, self::SELF_PRE_INSTALL ) );
		self::assertTrue( $this->apply_wp_filter( 'upgrader_pre_install', true, self::SELF_PRE_INSTALL ) );

		$captured = (object) array(
			'managed'   => 'unset',
			'extension' => 'unset',
			'transient' => null,
			'auto_mgmt' => null,
			'auto_ext'  => null,
		);
		add_action(
			'upgrader_process_complete',
			function () use ( $bitbucket_uri, $captured ): void {
				$auto_update         = fn ( string $plugin ): mixed => $this->apply_wp_filter(
					'auto_update_plugin',
					true,
					(object) array(
						'plugin'  => $plugin,
						'package' => 'ran-wp-release-updater:v1:stub',
					)
				);
				$this->apply_wp_filter( 'plugins_update_check_locales', array( 'en_US' ) );
				$captured->managed   = $this->check_github_offer( '1.0.0', 'https://github.com/owner/managed-private', 'managed-private/managed-private.php' );
				$captured->extension = $this->check_github_offer( '0.0.1', $bitbucket_uri, 'ran-booster-bitbucket/ran-booster-bitbucket.php' );
				$transient           = $this->apply_wp_filter( 'pre_set_site_transient_update_plugins', self::offer_transient( array( 'managed-private/managed-private.php', 'ran-booster-bitbucket/ran-booster-bitbucket.php', 'ordinary/ordinary.php' ) ) );
				$this->do_wp_action( 'set_site_transient_update_plugins' );
				$captured->transient = $this->apply_wp_filter( 'site_transient_update_plugins', $transient );
				$captured->auto_mgmt = $auto_update( 'managed-private/managed-private.php' );
				$captured->auto_ext  = $auto_update( 'ran-booster-bitbucket/ran-booster-bitbucket.php' );
			},
			10,
			0
		);

		$autoloaded = self::capture_ran_autoloads(
			fn () => $this->do_wp_action(
				'upgrader_process_complete',
				$upgrader,
				array(
					'action'  => 'update',
					'type'    => 'plugin',
					'bulk'    => true,
					'plugins' => array( self::SELF_PLUGIN ),
				)
			)
		);

		self::assertInstanceOf( stdClass::class, $captured->transient );
		self::assertIsArray( $captured->transient->response );
		self::assert_offer_keys( $captured->transient->response, array( 'ordinary/ordinary.php' ), array( 'managed-private/managed-private.php', 'ran-booster-bitbucket/ran-booster-bitbucket.php' ) );
		self::assertSame( array( false, false, false, false, 0, array(), array() ), array( $captured->managed, $captured->extension, $captured->auto_mgmt, $captured->auto_ext, $wpdb->site_key_reads, $GLOBALS['ran_booster_test_http_requests'], $autoloaded ) );

		self::assertNull( $container->make( SecretsFile::class )->credentials_for( 'gh' )->credential_material( 'cred-1' ) );
		self::assertGreaterThan( 0, $wpdb->site_key_reads );
	}

	/**
	 * @return array{0:object{prefix:string,options:string,last_error:string,last_result:list<object>,lock_value:?string,delete_count:int,site_key_reads:int},1:NativePackageUpdater,2:string,3:string,4:stdClass,5:string}
	 */
	private function begin_self_update_attempt( string $booster_dir, string $release_zip, string $staged_root, string $staged_version, int $update_count, ?string $other_dir = null ): array {
		$this->write_fixture_file( $booster_dir . '/ran-booster.php', self::plugin_header( 'RAN Booster', '1.0.0', self::SELF_UPDATE_URI ) );
		$wpdb = $this->create_recording_lock_wpdb();
		$this->reset_wp_hook_globals( $wpdb );

		$providers = new ProviderRegistry();
		$providers->seal();
		$registrar = new ManagedReleaseTargetRegistrar( $this->stub_plugin_repository( array() ), $this->stub_theme_repository(), new RuntimeReleaseStore(), $this->createStub( WordPressUpdaterLock::class ), $providers, new RepositorySourceGuard( $wpdb, $this->createStub( Database::class ) ), self_plugin_identifier: self::SELF_PLUGIN );
		$registrar->reserve_core_self_update_target( self::SELF_PLUGIN );
		$registrar->register();

		$self_updater = $this->create_standalone_native_updater( $booster_dir, self::SELF_PLUGIN, self::SELF_REPO, '1319710173', 'RAN Booster', $wpdb, $release_zip );
		$self_updater->register();
		if ( null !== $other_dir ) {
			$this->create_standalone_native_updater( $other_dir, 'other-plugin/other-plugin.php', 'owner/other-plugin', '999001', 'Other Plugin', $wpdb )->register();
		}

		$offer = $this->check_github_offer( '1.0.0', self::SELF_UPDATE_URI, self::SELF_PLUGIN );
		self::assertIsArray( $offer );
		self::assertIsString( $offer['package'] ?? null );

		$upgrader = self::bulk_upgrader( $update_count );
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

		return array( $wpdb, $self_updater, $staged_root, $staged_dir, $upgrader, $lock_token );
	}

	private function set_context_flags( bool $is_admin, bool $doing_cron, bool $doing_ajax ): void {
		$GLOBALS['ran_booster_ctx_is_admin']   = $is_admin;
		$GLOBALS['ran_booster_ctx_doing_cron'] = $doing_cron;
		$GLOBALS['ran_booster_ctx_doing_ajax'] = $doing_ajax;
	}

	/**
	 * @param list<string> $identifiers
	 * @return array<string, mixed>
	 */
	private function filter_offers( ManagedReleaseTargetRegistrar $registrar, array $identifiers, string $type = 'plugin' ): array {
		$transient = self::offer_transient( $identifiers );

		return ( 'plugin' === $type ? $registrar->suppress_unauthorized_plugin_offers( $transient ) : $registrar->suppress_unauthorized_theme_offers( $transient ) )->response;
	}

	/** @return \Closure(): array<string, Package> */
	private static function live_map( string $id, Package &$live ): \Closure {
		return static function () use ( &$live, $id ): array {
			return array( $id => $live );
		};
	}

	/**
	 * @param array<string, mixed> $response
	 * @param list<string>         $present
	 * @param list<string>         $absent
	 */
	private static function assert_offer_keys( array $response, array $present = array(), array $absent = array() ): void {
		foreach ( $present as $key ) {
			self::assertArrayHasKey( $key, $response );
		}
		foreach ( $absent as $key ) {
			self::assertArrayNotHasKey( $key, $response );
		}
	}

	/** @param array{registrar: ManagedReleaseTargetRegistrar, guard_db: RepositorySourceGuardDatabase, counts: array{plugin_list:int,theme_list:int,config_reads:int,created_targets:int}} $harness */
	private function assert_registration_counts( array $harness, int $expected_targets, string $label, bool $check_guard_and_config = false ): void {
		$expected_lists = 0 === $expected_targets ? 0 : 1;
		self::assertSame( $expected_lists, $harness['counts']['plugin_list'], $label );
		self::assertSame( $expected_lists, $harness['counts']['theme_list'], $label );
		if ( 0 === $expected_targets || $check_guard_and_config ) {
			self::assertSame( $expected_targets, $harness['guard_db']->reads, $label );
			self::assertSame( $expected_targets, $harness['counts']['config_reads'], $label );
		}
		self::assertSame( $expected_targets, $harness['counts']['created_targets'], $label );
	}

	private static function assert_wp_error_code( mixed $actual, string $expected_code, string $message = '' ): void {
		self::assertInstanceOf( WP_Error::class, $actual, $message );
		self::assertSame( $expected_code, $actual->get_error_code(), $message );
	}

	/** @param array{registrar: ManagedReleaseTargetRegistrar, guard_db: RepositorySourceGuardDatabase, counts: array{plugin_list:int,theme_list:int,config_reads:int,created_targets:int}} $harness */
	private function assert_eager_update_capable_registration( array $harness, string $context ): void {
		$this->assert_registration_counts( $harness, 2, $context, true );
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
	private function stub_plugin_repository( array|callable $all_plugins, ?callable $release_plugins = null, ?int &$inventory_reads = null, ?int &$authority_reads = null, bool &$fail_inventory = false, ?Plugin $installed = null, ?callable $on_adopt = null ): PluginRepository {
		$repo = $this->createStub( PluginRepository::class );
		$repo->method( 'all_deployment_plugins' )->willReturnCallback( $this->inventory_callback( $all_plugins, $release_plugins, $inventory_reads, $fail_inventory ) );
		$repo->method( 'booster_plugin_from_file' )->willReturnCallback( self::lookup_callback( $all_plugins, PluginNotFound::class, $authority_reads ) );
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
	private function stub_theme_repository( array|callable $all_themes = array(), ?callable $release_themes = null, ?int &$inventory_reads = null ): ThemeRepository {
		$fail  = false;
		$reads = null;
		$repo  = $this->createStub( ThemeRepository::class );
		$repo->method( 'all_deployment_themes' )->willReturnCallback( $this->inventory_callback( $all_themes, $release_themes, $inventory_reads, $fail ) );
		$repo->method( 'booster_theme_from_stylesheet' )->willReturnCallback( self::lookup_callback( $all_themes, ThemeNotFound::class, $reads ) );

		return $repo;
	}

	/**
	 * @param array<string, Package>|callable(): array<string, Package> $all
	 * @param class-string<\Throwable>                                  $not_found
	 * @return \Closure(string): Package
	 */
	private static function lookup_callback( array|callable $all, string $not_found, ?int &$reads ): \Closure {
		return static function ( string $identifier ) use ( $all, $not_found, &$reads ): Package {
			if ( null !== $reads ) {
				++$reads;
			}
			$map = is_callable( $all ) ? $all() : $all;

			return $map[ $identifier ] ?? throw new $not_found( 'Not found' );
		};
	}

	/**
	 * @param array<string, Package>|callable(): array<string, Package> $all
	 * @param (callable(): array<string, Package>)|null                 $release
	 * @return \Closure(?PackageSource=): array<string, Package>
	 */
	private function inventory_callback( array|callable $all, ?callable $release, ?int &$reads, bool &$fail ): \Closure {
		return static function ( ?PackageSource $source = null ) use ( $all, $release, &$reads, &$fail ): array {
			if ( PackageSource::RELEASE_ASSET === $source && null !== $release ) {
				return $release();
			}
			if ( PackageSource::RELEASE_ASSET !== $source && null !== $reads ) {
				++$reads;
			}
			if ( PackageSource::RELEASE_ASSET !== $source && $fail ) {
				throw new RuntimeException( 'inventory read failed' );
			}

			return is_callable( $all ) ? $all() : $all;
		};
	}

	/**
	 * @param list<object{provider:string,provider_repository_id:string}> $guard_rows
	 * @return array{registrar: ManagedReleaseTargetRegistrar, guard_db: RepositorySourceGuardDatabase, guard: RepositorySourceGuard}
	 */
	private function make_registrar( PluginRepository $plugin_repo, ThemeRepository $theme_repo, ?ManagedReleaseStore $store = null, array $guard_rows = array(), ?callable $target_factory = null, ?WordPressUpdaterLock $lock = null, ?string $self_plugin = null, bool $register = false ): array {
		$providers = new ProviderRegistry( array( new RuntimeReleaseProvider( target_factory: $target_factory ) ) );
		$providers->seal();
		$guard_db       = new RepositorySourceGuardDatabase();
		$guard_db->rows = $guard_rows;
		$guard          = new RepositorySourceGuard( $guard_db, $this->createStub( Database::class ) );
		$registrar      = new ManagedReleaseTargetRegistrar( $plugin_repo, $theme_repo, $store ?? new RuntimeReleaseStore(), $lock ?? $this->createStub( WordPressUpdaterLock::class ), $providers, $guard, self_plugin_identifier: $self_plugin, release_bridge: RuntimeReleaseProvider::bridge( $providers ) );
		if ( $register ) {
			$GLOBALS['ran_booster_runtime_actions'] = array();
			$registrar->register();
		}

		return array(
			'registrar' => $registrar,
			'guard_db'  => $guard_db,
			'guard'     => $guard,
		);
	}

	/** @param list<string> $identifiers */
	private static function offer_transient( array $identifiers, ?int $last_checked = null ): stdClass {
		$response = array();
		foreach ( $identifiers as $identifier ) {
			$response[ $identifier ] = (object) array(
				'plugin'      => $identifier,
				'new_version' => '2.0.0',
			);
		}

		return (object) ( null === $last_checked ? array( 'response' => $response ) : array(
			'response'     => $response,
			'last_checked' => $last_checked,
		) );
	}

	private static function bulk_upgrader( int $update_count ): stdClass {
		return (object) array(
			'bulk'           => true,
			'update_count'   => $update_count,
			'update_current' => 1,
		);
	}

	/** @return array{action: string, type: string, plugin: string} */
	private static function plugin_update_extra( string $plugin ): array {
		return array(
			'action' => 'update',
			'type'   => 'plugin',
			'plugin' => $plugin,
		);
	}

	private function check_github_offer( string $version, string $uri, string $plugin ): mixed {
		return $this->apply_wp_filter(
			'update_plugins_github.com',
			false,
			array(
				'Version'   => $version,
				'UpdateURI' => $uri,
			),
			$plugin,
			array( 'en_US' )
		);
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
		self::define_isolated_functions(
			'function __( string $t, string $d = "default" ): string { unset( $d ); return $t; } function wp_using_ext_object_cache(): bool { return true === ( $GLOBALS["ran_booster_recheck_ext_cache"] ?? false ); }'
			. 'function get_site_option( string $o, mixed $d = false ): mixed { return str_starts_with( $o, "_site_transient_" ) ? $GLOBALS["ran_booster_recheck_raw"] : $d; }'
			. 'function update_site_option( string $o, mixed $v ): bool { $GLOBALS["ran_booster_recheck_writes"][] = "site_option:" . $o; $GLOBALS["ran_booster_recheck_raw"] = $v; return true; }'
			. 'function wp_cache_get( string $k, string $g = "" ): mixed { unset( $k, $g ); return $GLOBALS["ran_booster_recheck_raw"]; }'
			. 'function wp_cache_set( string $k, mixed $v, string $g = "", int $e = 0 ): bool { unset( $e ); $GLOBALS["ran_booster_recheck_writes"][] = "cache:" . $g . ":" . $k; $GLOBALS["ran_booster_recheck_raw"] = $v; return true; }'
		);
	}

	private function load_wp_hook_and_extension_shims( string $plugin_root, string $repo_locator, string $repo_id, string $release_version, string $asset_sha256, string $canonical_uri ): void {
		require_once dirname( __DIR__ ) . '/Support/WPError.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
		self::define_runtime_constant( 'WP_PLUGIN_DIR', $plugin_root );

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
		$responses   = array();
		foreach ( array(
			$base_url . '/releases?per_page=20&page=1'     => array( $release_obj ),
			$base_url                                      => array(
				'id'        => (int) $repo_id,
				'full_name' => $repo_locator,
				'html_url'  => $canonical_uri,
			),
			$base_url . '/releases/9001'                   => $release_obj,
			$base_url . '/commits/' . rawurlencode( $tag ) => str_repeat( 'c', 40 ),
		) as $url => $body ) {
			$responses[ $url ] = array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(),
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Isolated process builds deterministic GitHub API fixture payloads without wp_json_encode().
				'body'     => is_string( $body ) ? $body : (string) json_encode( $body ),
			);
		}
		$GLOBALS['ran_booster_test_http_requests']  = array();
		$GLOBALS['ran_booster_test_http_responses'] = $responses;

		self::define_isolated_functions(
			'function add_filter( string $h, callable $c, int $p = 10, int $a = 1 ): bool { return add_action( $h, $c, $p, $a ); } function remove_filter( string $h, callable $c, int $p = 10 ): bool { return remove_action( $h, $c, $p ); }'
			. 'function apply_filters( string $h, mixed $v, mixed ...$args ): mixed { $GLOBALS["wp_current_filter"][] = $h; try { if ( ! isset( $GLOBALS["wp_filter"][ $h ] ) ) { return $v; } $last = null; while ( true ) { $cbs = $GLOBALS["wp_filter"][ $h ]->callbacks ?? array(); $pending = array_filter( array_keys( $cbs ), static fn ( int $p ): bool => null === $last || $p > $last ); if ( array() === $pending ) { return $v; } $last = min( $pending ); foreach ( array_keys( $cbs[ $last ] ) as $k ) { if ( ! isset( $GLOBALS["wp_filter"][ $h ]->callbacks[ $last ][ $k ] ) ) { continue; } $e = $GLOBALS["wp_filter"][ $h ]->callbacks[ $last ][ $k ]; $v = call_user_func_array( $e["function"], array_slice( array_merge( array( $v ), $args ), 0, (int) $e["accepted_args"] ) ); } } } finally { array_pop( $GLOBALS["wp_current_filter"] ); } }'
			. 'function doing_filter( ?string $h = null ): bool { return doing_action( $h ); } function is_admin(): bool { return true; } function wp_doing_cron(): bool { return false; } function wp_doing_ajax(): bool { return false; } function is_multisite(): bool { return false; }'
			. 'function get_filesystem_method(): string { return "direct"; } function is_wp_error( mixed $t ): bool { return $t instanceof \WP_Error; } function get_plugins(): array { return array( "ran-booster-bitbucket/ran-booster-bitbucket.php" => array( "Name" => "Bitbucket Cloud", "Version" => "0.0.1" ) ); } function is_plugin_active( string $p ): bool { return "ran-booster-bitbucket/ran-booster-bitbucket.php" === $p; }'
			. 'function wp_safe_remote_get( string $u, array $a = array() ): array { unset( $a ); $GLOBALS["ran_booster_test_http_requests"][] = $u; return $GLOBALS["ran_booster_test_http_responses"][ $u ] ?? array( "response" => array( "code" => 404 ), "headers" => array(), "body" => "{}" ); }'
			. 'function wp_remote_retrieve_response_code( array $r ): int { return (int) ( $r["response"]["code"] ?? 0 ); } function wp_remote_retrieve_header( array $r, string $h ): string { return (string) ( $r["headers"][ strtolower( $h ) ] ?? "" ); } function wp_remote_retrieve_body( array $r ): string { return (string) ( $r["body"] ?? "" ); }'
		);
		require_once __DIR__ . '/ManagedReleaseRuntimeWordPressFunctions.php';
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
		$GLOBALS['wp_version']                     = '7.0';
		$GLOBALS['ran_booster_test_http_requests'] = array();
		foreach ( array( 'ran_wp_release_updater_v1_broker_p16', 'ran_wp_release_updater_conflict_health_registered', 'ran_wp_release_updater_preserved_transients_v1', 'ran_wp_release_updater_internal_transient_write_v1', 'ran_wp_release_updater_multi_run_locks_v1' ) as $key ) {
			unset( $GLOBALS[ $key ] );
		}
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
					static function ( array $m ) use ( $args, &$index ): string {
						$val = (string) ( $args[ $index++ ] ?? '' );

						return '%i' === $m[0] ? $val : "'" . $val . "'";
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
				if ( null === $this->lock_value && str_starts_with( $sql, 'INSERT IGNORE INTO ' ) && 1 === preg_match( "/VALUES \('auto_updater\.lock', '([^']+)', 'off'\)/", $sql, $m ) ) {
					$this->lock_value = $m[1];

					return 1;
				}
				if ( null !== $this->lock_value && str_starts_with( $sql, 'DELETE FROM ' ) && 1 === preg_match( "/CAST\(option_value AS BINARY\) = '([^']+)'/", $sql, $m ) && hash_equals( $this->lock_value, $m[1] ) ) {
					$this->lock_value = null;
					++$this->delete_count;

					return 1;
				}

				return 0;
			}

			public function get_row( string $sql ): ?object {
				return str_contains( $sql, 'auto_updater.lock' ) && null !== $this->lock_value ? (object) array( 'option_value' => $this->lock_value ) : null;
			}

			/** @return list<object> */
			public function get_results( mixed $sql ): array {
				unset( $sql );

				return array();
			}
		};
	}

	private function create_fixture_plugin_zip( string $zip_path, string $entry_path, string $contents ): string {
		$zip = new ZipArchive();
		self::assertTrue( $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		self::assertTrue( $zip->addFromString( $entry_path, $contents ) );
		self::assertTrue( $zip->close() );

		return $zip_path;
	}

	private function create_standalone_native_updater( string $installed_dir, string $installed_identity, string $repo_locator, string $repo_id, string $plugin_name, object $wpdb, ?string $release_zip = null ): NativePackageUpdater {
		$canonical_uri = 'https://github.com/' . $repo_locator;
		$identity      = array(
			'canonical_update_uri'       => $canonical_uri,
			'installed_package_identity' => $installed_identity,
			'provider_code'              => 'github',
			'target_type'                => 'plugin',
		);
		$descriptor    = null;
		if ( is_string( $release_zip ) ) {
			$sha256 = hash_file( 'sha256', $release_zip );
			$size   = filesize( $release_zip );
			self::assertIsString( $sha256 );
			self::assertIsInt( $size );
			$descriptor = IdentityDescriptor::create(
				$identity + array(
					'artifact_filename'   => basename( $release_zip ),
					'artifact_identity'   => 'asset-200',
					'artifact_sha256'     => $sha256,
					'artifact_size'       => $size,
					'assurance_facts'     => array_fill_keys( array( 'exact_artifact_identity', 'exact_commit_identity', 'exact_reacquisition_supported', 'exact_release_identity', 'publication_immutable', 'repository_identity_stable', 'trusted_digest_source' ), true ) + array( 'provenance_verified' => false ),
					'channel'             => 'stable',
					'commit_identity'     => str_repeat( 'b', 40 ),
					'prerelease'          => false,
					'release_identity'    => 'rel-200',
					'repository_identity' => $repo_id,
					'repository_locator'  => $repo_locator,
					'tag'                 => 'v2.0.0',
					'version'             => '2.0.0',
				)
			);
		}
		$adapter        = new class( $release_zip, $descriptor ) implements ReleaseAdapter {
			public function __construct( private ?string $release_zip, private ?IdentityDescriptor $descriptor ) {}
			public function list_releases( array $conditional = array() ): array {
				unset( $conditional );

				return array(
					'not_modified'     => false,
					'search_exhausted' => false,
					'candidates'       => null === $this->descriptor ? array() : array(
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

				return $this->descriptor ?? throw new RuntimeException( 'Not used in this test.' );
			}
			public function acquire( IdentityDescriptor $descriptor ): TemporaryArtifact {
				if ( null === $this->release_zip ) {
					throw new RuntimeException( 'Not used in this test.' );
				}
				$copy = dirname( $this->release_zip ) . '/acquired-' . bin2hex( random_bytes( 6 ) ) . '.zip';
				copy( $this->release_zip, $copy );

				return new TemporaryArtifact( $copy, $descriptor->to_array()['artifact_sha256'], TemporaryArchive::read_stat( $copy ) ?? throw new RuntimeException( 'Unable to stat acquired fixture archive.' ) );
			}
		};
		$shared_runtime = $identity + array(
			'maximum_artifact_bytes'    => 52428800,
			'php_runtime_version'       => PHP_VERSION,
			'theme_template'            => '',
			'wordpress_runtime_version' => '7.0',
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

	private static function define_isolated_functions( string $declarations ): void {
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Isolated process defines the exact WordPress function doubles under test.
		eval( $declarations );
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
		self::assertSame( strlen( $contents ), file_put_contents( $path, $contents ) );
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

	private static function remove_tree( string $directory ): void {
		if ( ! is_dir( $directory ) || is_link( $directory ) ) {
			return;
		}
		$directories = array();
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $item ) {
			if ( ! $item->isLink() && $item->isDir() ) {
				$directories[] = $item->getPathname();
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup in sys_get_temp_dir().
				self::assertTrue( unlink( $item->getPathname() ) );
			}
		}
		foreach ( array_merge( $directories, array( $directory ) ) as $dir_path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test fixture cleanup in sys_get_temp_dir().
			self::assertTrue( rmdir( $dir_path ) );
		}
	}

	/** @return array{hook:string,callback:callable,priority:int,acceptedArgs:int} */
	private function hook_entry( string $hook, int $priority ): array {
		$matches = array_values( array_filter( $GLOBALS['ran_booster_runtime_actions'], static fn ( array $entry ): bool => ( $entry['hook'] ?? null ) === $hook && ( $entry['priority'] ?? null ) === $priority ) );
		self::assertCount( 1, $matches, 'Expected one registration for ' . $hook );

		return $matches[0];
	}

	private function apply_filters_in_priority_order( string $hook, mixed $value ): mixed {
		$current_priority = null;
		while ( true ) {
			/** @var list<array{hook:string,callback:callable,priority:int,acceptedArgs:int}> $entries */
			$entries    = is_array( $GLOBALS['ran_booster_runtime_actions'] ?? null ) ? $GLOBALS['ran_booster_runtime_actions'] : array();
			$priorities = array();
			foreach ( $entries as $entry ) {
				if ( $hook === $entry['hook'] && ( null === $current_priority || $entry['priority'] > $current_priority ) ) {
					$priorities[ $entry['priority'] ] = $entry['priority'];
				}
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

	private function load_runtime_shims( bool $is_admin, bool $doing_cron, bool $doing_ajax, bool $define_cron_function = true, bool $define_ajax_function = true ): void {
		require_once __DIR__ . '/ManagedReleaseRuntimeWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WPError.php';
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
		$GLOBALS['ran_booster_runtime_actions'] = array();
		$this->set_context_flags( $is_admin, $doing_cron, $doing_ajax );

		self::define_isolated_functions(
			'function is_admin(): bool { return true === ( $GLOBALS["ran_booster_ctx_is_admin"] ?? false ); }'
			. ( $define_cron_function ? 'function wp_doing_cron(): bool { return true === ( $GLOBALS["ran_booster_ctx_doing_cron"] ?? false ); }' : '' )
			. ( $define_ajax_function ? 'function wp_doing_ajax(): bool { return true === ( $GLOBALS["ran_booster_ctx_doing_ajax"] ?? false ); }' : '' )
		);
	}

	/**
	 * @param callable():void|null $on_target_created
	 * @return array{registrar: ManagedReleaseTargetRegistrar, guard_db: RepositorySourceGuardDatabase, counts: array{plugin_list:int,theme_list:int,config_reads:int,created_targets:int}}
	 */
	private function build_harness( int $target_count, bool $include_branch_packages = false, bool $include_unauthorized_release = false, ?callable $on_target_created = null ): array {
		$counts  = array(
			'plugin_list'     => 0,
			'theme_list'      => 0,
			'config_reads'    => 0,
			'created_targets' => 0,
		);
		$plugins = array();
		$themes  = array();
		$configs = array();
		$rows    = array();

		for ( $index = 1; $index <= $target_count; ++$index ) {
			$is_plugin = 1 === $index % 2;
			$slug      = ( $is_plugin ? 'plugin-' : 'theme-' ) . $index;
			$id        = $is_plugin ? $slug . '/' . $slug . '.php' : $slug;
			$repo_id   = (string) ( 100000 + $index );
			$package   = $this->stub_package( $id, $slug, $repo_id, $index );
			if ( $is_plugin ) {
				$plugins[ $id ]              = $package;
				$configs[ "plugin\0" . $id ] = new ManagedReleaseConfiguration( $slug, $slug . '.php' );
			} else {
				$themes[ $id ]              = $package;
				$configs[ "theme\0" . $id ] = new ManagedReleaseConfiguration( $slug, 'style.css' );
			}
			$rows[] = self::guard_row( $is_plugin ? 'plugin' : 'theme', $id, $repo_id );
		}
		$all_plugins = $plugins;
		$all_themes  = $themes;
		if ( $include_branch_packages ) {
			$all_plugins['branch-plugin/branch-plugin.php'] = $this->stub_package( 'branch-plugin/branch-plugin.php', 'branch-plugin', '200001', 901, PackageSource::BRANCH );
			$all_themes['branch-theme']                     = $this->stub_package( 'branch-theme', 'branch-theme', '200002', 902, PackageSource::BRANCH );
			array_push( $rows, self::guard_row( 'plugin', 'branch-plugin/branch-plugin.php', '200001', PackageSource::BRANCH ), self::guard_row( 'theme', 'branch-theme', '200002', PackageSource::BRANCH ) );
		}
		if ( $include_unauthorized_release ) {
			$all_plugins['unauthorized-release/unauthorized-release.php'] = $this->stub_package( 'unauthorized-release/unauthorized-release.php', 'unauthorized-release', '200003', 903 );
			$rows[] = self::guard_row( 'plugin', 'unauthorized-release/unauthorized-release.php', '200003' );
		}

		$store = new class( $configs, $counts ) extends ManagedReleaseStore {
			/**
			 * @param array<string, ManagedReleaseConfiguration>                                 $configurations
			 * @param array{plugin_list:int,theme_list:int,config_reads:int,created_targets:int} $counts
			 */
			public function __construct( private array $configurations, private array &$counts ) {}
			public function configuration( string $type, string $identifier ): ?ManagedReleaseConfiguration {
				++$this->counts['config_reads'];

				return $this->configurations[ $type . "\0" . $identifier ] ?? null;
			}
		};
		$built = $this->make_registrar(
			$this->stub_plugin_repository(
				$all_plugins,
				release_plugins: static function () use ( &$counts, $plugins ): array {
					++$counts['plugin_list'];

					return $plugins;
				}
			),
			$this->stub_theme_repository(
				$all_themes,
				release_themes: static function () use ( &$counts, $themes ): array {
					++$counts['theme_list'];

					return $themes;
				}
			),
			$store,
			$rows,
			target_factory: static function ( mixed ...$options ) use ( &$counts, $on_target_created ): object {
				unset( $options );
				++$counts['created_targets'];
				if ( null !== $on_target_created ) {
					$on_target_created();
				}

				return new RuntimeUpdaterFacade();
			},
			self_plugin: self::SELF_PLUGIN
		);

		return array(
			'registrar' => $built['registrar'],
			'guard_db'  => $built['guard_db'],
			'counts'    => &$counts,
		);
	}

	/** @return object{type:string,package:string,source:string,provider:string,provider_repository_id:string} */
	private static function guard_row( string $type, string $identifier, string $repository_id, PackageSource $source = PackageSource::RELEASE_ASSET ): object {
		return (object) array(
			'type'                   => 'plugin' === $type ? '1' : '2',
			'package'                => $identifier,
			'source'                 => $source->value,
			'provider'               => 'gh',
			'provider_repository_id' => $repository_id,
		);
	}

	private function stub_package( string $identifier, string $slug, string $repository_id, int $index, PackageSource $source = PackageSource::RELEASE_ASSET, int $source_revision = 1, string $credential_id = '', bool $is_private = false ): Package {
		$package = $this->createStub( AbstractPackage::class );
		foreach ( array(
			'get_adoption_token'         => sprintf( 'gh:%s:11111111-1111-4111-8111-%012d', $repository_id, $index ),
			'get_identifier'             => $identifier,
			'get_slug'                   => $slug,
			'get_deployment_policy'      => DeploymentPolicy::MANUAL,
			'get_source'                 => $source,
			'get_source_revision'        => $source_revision,
			'get_provider_code'          => 'gh',
			'get_repository'             => new ManagedRepository( 'gh', 'owner/' . $slug, $repository_id, 'main', $is_private, '' === $credential_id ? null : $credential_id ),
			'get_provider_repository_id' => $repository_id,
			'get_credential_id'          => $credential_id,
			'get_private'                => $is_private,
			'get_version'                => '1.0.0',
			'get_subdirectory'           => null,
		) as $method => $value ) {
			$package->method( $method )->willReturn( $value );
		}

		return $package;
	}
}
