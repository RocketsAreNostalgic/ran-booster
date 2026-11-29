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
use RAN\Deployment\DeploymentPolicy;
use RAN\Internal\CoreContainer;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\Database;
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
		self::assertContains( 'rest_api_init', $hooks );
		self::assertNotContains( 'site_transient_update_plugins', $hooks );
		self::assertNotContains( 'site_transient_update_themes', $hooks );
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

		// Core self bulk-update guard remains enforced even when target registration was skipped.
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
		self::assertInstanceOf( \WP_Error::class, $core_bulk );
		self::assertSame( 'ran_booster_native_update_unsupported_context', $core_bulk->get_error_code() );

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

	public function test_deferred_rest_api_init_registers_targets_only_when_rest_request_is_active(): void {
		$this->load_runtime_shims( is_admin: false, doing_cron: false, doing_ajax: false );

		$harness = $this->build_harness( 4 );
		$harness['registrar']->register();

		$rest_listeners = array_values(
			array_filter(
				$GLOBALS['ran_booster_runtime_actions'],
				static fn ( array $entry ): bool => 'rest_api_init' === ( $entry['hook'] ?? null )
			)
		);
		self::assertCount( 1, $rest_listeners );
		self::assertSame( 1, $rest_listeners[0]['priority'] );
		self::assertSame( 0, $rest_listeners[0]['acceptedArgs'] );

		// Firing rest_api_init without REST_REQUEST defined (e.g. internal server preload) stays zero-query.
		$rest_listeners[0]['callback']();
		self::assertSame( 0, $harness['counts']['plugin_list'] );
		self::assertSame( 0, $harness['counts']['theme_list'] );
		self::assertSame( 0, $harness['counts']['guard_queries'] );
		self::assertSame( 0, $harness['counts']['config_reads'] );
		self::assertSame( 0, $harness['counts']['created_targets'] );

		// Once WordPress defines REST_REQUEST during rest_api_loaded(), rest_api_init registers all targets once.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress's own REST request constant.
		define( 'REST_REQUEST', true );
		$rest_listeners[0]['callback']();
		self::assertSame( 1, $harness['counts']['plugin_list'] );
		self::assertSame( 1, $harness['counts']['theme_list'] );
		self::assertSame( 4, $harness['counts']['guard_queries'] );
		self::assertSame( 4, $harness['counts']['config_reads'] );
		self::assertSame( 4, $harness['counts']['created_targets'] );

		$hooks = array_column( $GLOBALS['ran_booster_runtime_actions'], 'hook' );
		self::assertContains( 'site_transient_update_plugins', $hooks );
		self::assertContains( 'site_transient_update_themes', $hooks );
		self::assertContains( 'ran_wp_release_updater_check_started_v1', $hooks );
		self::assertContains( 'ran_wp_release_updater_check_completed_v1', $hooks );

		// Repeat invocations are idempotent.
		$rest_listeners[0]['callback']();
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

		require_once dirname( __DIR__ ) . '/Admin/AdminViewWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/FeedbackWordPressFunctions.php';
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
	 * @return array{
	 *   registrar: ManagedReleaseTargetRegistrar,
	 *   counts: array{plugin_list:int,theme_list:int,guard_queries:int,config_reads:int,created_targets:int}
	 * }
	 */
	private function build_harness( int $target_count ): array {
		$counts  = array(
			'plugin_list'     => 0,
			'theme_list'      => 0,
			'guard_queries'   => 0,
			'config_reads'    => 0,
			'created_targets' => 0,
		);
		$plugins = array();
		$themes  = array();
		$configs = array();
		$rows    = array();

		for ( $index = 1; $index <= $target_count; ++$index ) {
			$is_plugin  = 1 === $index % 2;
			$type       = $is_plugin ? 'plugin' : 'theme';
			$slug       = $is_plugin ? 'plugin-' . $index : 'theme-' . $index;
			$identifier = $is_plugin ? $slug . '/' . $slug . '.php' : $slug;
			$repo_id    = (string) ( 100000 + $index );
			$package    = $this->stub_package( $identifier, $slug, $repo_id, $index );
			if ( $is_plugin ) {
				$plugins[ $identifier ]              = $package;
				$configs[ "plugin\0" . $identifier ] = new ManagedReleaseConfiguration( $slug, $slug . '.php' );
			} else {
				$themes[ $identifier ]              = $package;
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

		$plugin_repo = $this->createStub( PluginRepository::class );
		$plugin_repo->method( 'all_deployment_plugins' )->willReturnCallback(
			static function () use ( &$counts, $plugins ): array {
				++$counts['plugin_list'];
				return $plugins;
			}
		);
		$plugin_repo->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function ( string $identifier ) use ( $plugins ): Package {
				if ( isset( $plugins[ $identifier ] ) ) {
					return $plugins[ $identifier ];
				}
				throw new PluginNotFound( 'Not found' );
			}
		);

		$theme_repo = $this->createStub( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturnCallback(
			static function () use ( &$counts, $themes ): array {
				++$counts['theme_list'];
				return $themes;
			}
		);
		$theme_repo->method( 'booster_theme_from_stylesheet' )->willReturnCallback(
			static function ( string $identifier ) use ( $themes ): Package {
				if ( isset( $themes[ $identifier ] ) ) {
					return $themes[ $identifier ];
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
					target_factory: static function ( mixed ...$options ) use ( &$counts ): object {
						unset( $options );
						++$counts['created_targets'];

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
			bulk_forbidden_plugin_identifier: 'ran-booster/ran-booster.php'
		);

		return array(
			'registrar' => $registrar,
			'counts'    => &$counts,
		);
	}

	private function stub_package( string $identifier, string $slug, string $repository_id, int $index ): Package {
		$package = $this->createStub( \RAN\AbstractPackage::class );
		$uuid    = sprintf( '11111111-1111-4111-8111-%012d', $index );
		$package->method( 'get_adoption_token' )->willReturn( 'gh:' . $repository_id . ':' . $uuid );
		$package->method( 'get_identifier' )->willReturn( $identifier );
		$package->method( 'get_slug' )->willReturn( $slug );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::MANUAL );
		$package->method( 'get_source' )->willReturn( PackageSource::RELEASE_ASSET );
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
