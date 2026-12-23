<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Booster;
use RAN\BoosterServiceProvider;
use RAN\Admin\CredentialSelfDestructPurger;
use RAN\Internal\CoreContainer;
use RAN\Logging\TemporaryDebugCapture;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Storage\Database;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\PluginRepository;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';

if ( ! defined( 'ABSPATH' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
	define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
}

#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
final class TroubleshootingPassiveGetTest extends TestCase {

	private int $site_key_reads = 0;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once __DIR__ . '/BoosterPluginRowWordPressFunctions.php';
		$_GET                                    = array();
		$_POST                                   = array();
		$_SERVER['REQUEST_METHOD']               = 'GET';
		$this->site_key_reads                    = 0;
		$GLOBALS['ran_booster_get_test_actions'] = array();
		$GLOBALS['ran_booster_test_capability_checks'] = array();
		$GLOBALS['ran_booster_test_nonce_checks']      = array();
		$GLOBALS['ran_booster_test_capabilities']      = array();
		$GLOBALS['ran_booster_test_nonce_valid']       = true;
		$inner_wpdb                                    = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();
		$site_key_reads                                = &$this->site_key_reads;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The integration fixture must provide WordPress's global database prefix and observe site-key reads.
		$GLOBALS['wpdb'] = new class( $inner_wpdb, $site_key_reads ) extends \wpdb {
			public string $prefix  = 'wp_';
			public string $options = 'wp_options';
			public string $basename;

			public function __construct(
				private \RAN\Tests\RepositoryProvider\HostSelectionDatabase $inner,
				private int &$site_key_reads
			) {
				$this->basename = $inner->basename;
			}

			/**
			 * @param string $query
			 * @param mixed  ...$arguments
			 */
			public function prepare( $query, ...$arguments ): string {
				if ( in_array( \RAN\Secrets\SiteKeyStore::OPTION_NAME, $arguments, true ) ) {
					++$this->site_key_reads;
				}
				return $this->inner->prepare( $query, ...$arguments );
			}

			/**
			 * @param string $query
			 * @return int|bool
			 */
			public function query( $query ) {
				return $this->inner->query( $query );
			}

			public function get_charset_collate(): string {
				return $this->inner->get_charset_collate();
			}

			/** @param string $value */
			public function esc_like( $value ): string {
				return $this->inner->esc_like( $value );
			}

			/**
			 * @param string|null $query
			 * @param int         $x
			 * @param int         $y
			 */
			public function get_var( $query = null, $x = 0, $y = 0 ): string {
				return $this->inner->get_var( $query, $x, $y );
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @param int         $y
			 */
			public function get_row( $query = null, $output = 'OBJECT', $y = 0 ): object {
				return $this->inner->get_row( $query, $output, $y );
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @return list<object>
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): array {
				return $this->inner->get_results( $query, $output );
			}
		};
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		unset( $_SERVER['REQUEST_METHOD'], $GLOBALS['ran_booster_get_test_actions'], $GLOBALS['wpdb'] );
	}

	/** @return list<array{string|null, array<string, mixed>, bool}> */
	public static function exact_request_provider(): array {
		return array(
			array(
				'GET',
				array( 'page' => 'ran-booster-settings' ),
				true,
			),
			array(
				'GET',
				array(
					'page' => 'ran-booster',
					'tab'  => 'troubleshooting',
				),
				true,
			),
			array(
				'GET',
				array(
					'page'  => 'ran-booster',
					'tab'   => 'troubleshooting',
					'panel' => 'diagnostics',
				),
				true,
			),
			array(
				'GET',
				array(
					'page'  => 'ran-booster',
					'tab'   => 'troubleshooting',
					'panel' => 'logging',
				),
				true,
			),
			array(
				'GET',
				array(
					'page'  => 'ran-booster',
					'tab'   => 'troubleshooting',
					'panel' => 'activity',
				),
				false,
			),
			array(
				'POST',
				array(
					'page' => 'ran-booster',
					'tab'  => 'troubleshooting',
				),
				false,
			),
			array(
				null,
				array(
					'page' => 'ran-booster',
					'tab'  => 'troubleshooting',
				),
				false,
			),
			array(
				'GET',
				array(
					'page' => 'ran-booster',
					'tab'  => 'gh',
				),
				false,
			),
			array(
				'GET',
				array(
					'page' => 'ran-booster-plugins',
					'tab'  => 'troubleshooting',
				),
				false,
			),
			array(
				'GET',
				array(
					'page' => array( 'ran-booster' ),
					'tab'  => 'troubleshooting',
				),
				false,
			),
			array(
				'GET',
				array(
					'page' => 'ran-booster',
					'tab'  => array( 'troubleshooting' ),
				),
				false,
			),
			array(
				'GET',
				array(
					'page'  => 'ran-booster',
					'tab'   => 'troubleshooting',
					'panel' => array( 'activity' ),
				),
				true,
			),
		);
	}

	/** @param array<string, mixed> $query */
	#[DataProvider( 'exact_request_provider' )]
	public function test_passive_guard_matches_only_the_exact_get_request( ?string $method, array $query, bool $expected ): void {
		if ( null === $method ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		} else {
			$_SERVER['REQUEST_METHOD'] = $method;
		}
		$_GET = $query;

		self::assertSame( $expected, ( new Booster() )->is_passive_troubleshooting_request() );
	}

	public function test_real_admin_init_hooks_defer_sidecar_validation_for_diagnostics_get(): void {
		$fixture = $this->registered_fixture();
		$this->request( 'GET', 'troubleshooting' );

		$this->run_admin_init();
		$troubleshooting_panel = 'diagnostics';
		$troubleshooting       = array(
			'providers'       => array(),
			'ran'             => false,
			'release_listing' => array( 'tag' => 'withheld-listing-canary' ),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Why published releases may be skipped', $html );
		self::assertStringNotContainsString( 'withheld-listing-canary', $html );
		self::assertStringNotContainsString( 'ran_booster_release_list_candidates', $html );

		self::assertFalse( $this->secrets_validated( $fixture['secrets_path'] ) );
		self::assertSame( 0, $fixture['database']->upgrades );
		self::assertSame( 0, $fixture['plugins']->reads );
	}

	public function test_real_admin_init_hooks_defer_sidecar_validation_for_settings_get(): void {
		$fixture                   = $this->registered_fixture();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array( 'page' => 'ran-booster-settings' );

		$this->run_admin_init();

		self::assertFalse( $this->secrets_validated( $fixture['secrets_path'] ) );
		self::assertSame( 0, $fixture['database']->upgrades );
		self::assertSame( 0, $fixture['plugins']->reads );
	}

	/** @return list<array{string, string}> */
	public static function active_request_provider(): array {
		return array(
			array( 'POST', 'troubleshooting' ),
			array( 'GET', 'gh' ),
		);
	}

	#[DataProvider( 'active_request_provider' )]
	public function test_post_and_other_booster_pages_retain_sidecar_validation_and_schema_reads_without_plugin_inventory( string $method, string $tab ): void {
		$fixture = $this->registered_fixture();
		$this->request( $method, $tab );

		$this->run_admin_init();

		self::assertTrue( $this->secrets_validated( $fixture['secrets_path'] ) );
		self::assertSame( 1, $fixture['database']->upgrades );
		self::assertSame( 0, $fixture['plugins']->reads, 'Plugin row links read the inventory only on the Plugins screen (#959).' );
	}

	public function test_deployment_activity_get_retains_durable_bootstrap_reads(): void {
		$fixture = $this->registered_fixture();
		$this->request( 'GET', 'troubleshooting' );
		$_GET['panel'] = 'activity';

		$this->run_admin_init();

		self::assertTrue( $this->secrets_validated( $fixture['secrets_path'] ) );
		self::assertSame( 1, $fixture['database']->upgrades );
		self::assertSame( 0, $fixture['plugins']->reads, 'Plugin row links read the inventory only on the Plugins screen (#959).' );
	}

	/** @return list<array{mixed,bool,bool}> */
	public static function report_post_provider(): array {
		return array(
			array( array( 'action' => 'generate-support-report' ), true, true ),
			array( array( 'action' => 'generate-support-report' ), false, true ),
			array(
				array(
					'action'  => 'generate-support-report',
					'results' => array( 'forged' ),
				),
				true,
				true,
			),
			array( array( 'action' => 'generate-support-report' ), true, false ),
		);
	}

	#[DataProvider( 'report_post_provider' )]
	public function test_report_post_defers_bootstrap_before_dispatch_authorization( mixed $payload, bool $capability, bool $nonce ): void {
		$fixture = $this->registered_fixture( true );
		$this->request( 'POST', 'troubleshooting' );
		$_GET['panel']        = 'support-report';
		$_POST['ran_booster'] = $payload;
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = $capability;
		$GLOBALS['ran_booster_test_nonce_valid']                    = $nonce;
		$valid = $capability && $nonce && array_keys( $payload ) === array( 'action' );
		$fixture['dashboard']->expects( $valid ? self::once() : self::never() )->method( 'post_generate_support_report' );
		$fixture['dashboard']->expects( self::never() )->method( 'post_run_troubleshooting' );
		try {
			$this->run_admin_init();
			self::assertTrue( $valid );
		} catch ( \RuntimeException $exception ) {
			self::assertFalse( $valid, $exception->getMessage() );
		}
		self::assertFalse( $this->secrets_validated( $fixture['secrets_path'] ) );
		self::assertSame( 0, $fixture['database']->upgrades );
		self::assertSame( 0, $fixture['plugins']->reads );
		self::assertContains( 'manage_options', $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( $capability ? array( 'ran-booster-generate-support-report' ) : array(), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	public function test_forged_report_route_is_denied_without_operational_bootstrap(): void {
		$fixture = $this->registered_fixture( true );
		$this->request( 'POST', 'overview' );
		$_POST['ran_booster'] = array( 'action' => 'generate-support-report' );
		$fixture['dashboard']->expects( self::never() )->method( 'post_generate_support_report' );
		try {
			$this->run_admin_init();
			self::fail( 'The obsolete report destination must be rejected.' );
		} catch ( \RuntimeException $exception ) {
			self::assertStringContainsString( 'Invalid diagnostic report request', $exception->getMessage() );
		}
		self::assertFalse( $this->secrets_validated( $fixture['secrets_path'] ) );
		self::assertSame( 0, $fixture['database']->upgrades );
		self::assertSame( 0, $fixture['plugins']->reads );
	}

	public function test_scalar_post_is_safely_classified_and_retains_operational_bootstrap(): void {
		$fixture = $this->registered_fixture( true );
		$this->request( 'POST', 'troubleshooting' );
		$_GET['panel']        = 'support-report';
		$_POST['ran_booster'] = 'malformed';
		$fixture['dashboard']->expects( self::never() )->method( 'post_generate_support_report' );
		$this->run_admin_init();
		self::assertTrue( $this->secrets_validated( $fixture['secrets_path'] ) );
		self::assertSame( 1, $fixture['database']->upgrades );
		self::assertSame( 0, $fixture['plugins']->reads );
	}

	public function test_credential_physical_cleanup_runs_only_on_the_admin_lifecycle(): void {
		$fixture = $this->registered_fixture();

		self::assertArrayNotHasKey( 'init', $GLOBALS['ran_booster_get_test_actions'] );
		self::assertNotEmpty( $GLOBALS['ran_booster_get_test_actions']['admin_init'] ?? array() );
		self::assertSame( 0, $fixture['secrets']->purges );
		$this->run_admin_init();
		self::assertSame( 1, $fixture['secrets']->purges );
	}

	/** @return list<array{string}> */
	public static function unreadable_inventory_provider(): array {
		return array( array( 'invalid' ), array( 'query' ), array( 'identity' ) );
	}

	#[DataProvider( 'unreadable_inventory_provider' )]
	public function test_unreadable_optional_action_links_do_not_stop_later_admin_hooks( string $kind ): void {
		$failure = match ( $kind ) {
			'query' => \RAN\Storage\PackageStorageFailure::query_failed(),
			'identity' => \RAN\Storage\PackageStorageFailure::invalid_provider_identity(),
			default => new \InvalidArgumentException( 'The managed package source revision is invalid.' ),
		};
		$fixture                          = $this->registered_fixture();
		$fixture['plugins']->read_failure = $failure;
		$_GET                             = array(
			'page'     => 'ran-booster-plugins',
			'recovery' => '1',
		);
		$continued                        = false;
		$GLOBALS['ran_booster_get_test_actions']['admin_init'][] = static function () use ( &$continued ): void {
			$continued = true;
		};

		$this->run_admin_init();

		self::assertTrue( $continued );
		self::assertSame( 0, $fixture['plugins']->reads );
		self::assertSame( 1, $fixture['database']->upgrades );
		self::assertTrue( $this->secrets_validated( $fixture['secrets_path'] ) );

		// On the Plugins screen an unreadable inventory leaves every row's links as they were.
		self::assertSame( array( 'keep' ), $fixture['booster']->filter_plugin_action_links( array( 'keep' ), 'managed/managed.php', array(), 'all' ) );
		self::assertSame( 1, $fixture['plugins']->reads );
	}

	public function test_optional_action_links_do_not_mask_unrelated_failures(): void {
		$fixture                          = $this->registered_fixture();
		$failure                          = new \LogicException( 'Unrelated inventory programming failure.' );
		$fixture['plugins']->read_failure = $failure;
		$this->run_admin_init();

		try {
			$fixture['booster']->filter_plugin_action_links( array(), 'managed/managed.php', array(), 'all' );
			self::fail( 'An unrelated failure must propagate.' );
		} catch ( \LogicException $actual ) {
			self::assertSame( $failure, $actual );
		}
	}

	public function test_typed_storage_failure_uses_the_dedicated_notice_without_ageneric_duplicate(): void {
		$fixture = $this->registered_fixture();
		$fixture['dashboard']->expects( self::never() )->method( 'add_failure_message' );
		$this->request( 'GET', 'overview' );

		$this->run_admin_init();

		self::assertTrue( $this->secrets_validated( $fixture['secrets_path'] ) );
	}

	private function secrets_validated( string $secrets_path ): bool {
		unset( $secrets_path );

		return $this->site_key_reads > 0;
	}

	/** @return array{secrets: TrackingSecretsFile, secrets_path: string, database: TrackingDatabase, plugins: TrackingPluginRepository, dashboard: \RAN\Dashboard&\PHPUnit\Framework\MockObject\MockObject, booster: Booster} */
	private function registered_fixture( bool $real_dispatcher = false ): array {
		$secrets_path = sys_get_temp_dir() . '/ran-booster-passive-get-' . bin2hex( random_bytes( 6 ) ) . '.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated temporary secrets fixture triggers real verify_and_secure() lock/validation.
		file_put_contents( $secrets_path, '{}' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Pre-create lock sidecar at 0644 so verify_and_secure() tightening to 0600 is observable.
		file_put_contents( $secrets_path . '.lock', '' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Controlled fixture permissions.
		chmod( $secrets_path, 0644 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Controlled fixture permissions.
		chmod( $secrets_path . '.lock', 0644 );
		if ( ! defined( 'RAN_BOOSTER_SECRETS_FILE' ) ) {
			define( 'RAN_BOOSTER_SECRETS_FILE', $secrets_path );
		}
		$database  = new TrackingDatabase();
		$plugins   = new TrackingPluginRepository();
		$container = new CoreContainer();
		$booster   = new Booster( $container );
		$dashboard = $this->createMock( \RAN\Dashboard::class );
		$container->bind( \RAN\Dashboard::class, $dashboard );
		$container->bind( 'RAN\\Storage\\Database', $database );
		$container->bind( 'RAN\\Storage\\PluginRepository', $plugins );
		$container->bind(
			'RAN\\Dispatcher',
			new class() {
				public function dispatch_post_requests(): void {
				}
			}
		);
		$container->bind(
			'RAN\\Admin\\RepositoryPickerController',
			new class() {
				public function handle(): void {
				}
			}
		);
		$container->bind(
			'RAN\\Webhook\\WebhookController',
			new class() {
				public function register_routes(): void {
				}
			}
		);

		( new BoosterServiceProvider() )->register( $container, $booster, new \stdClass(), $GLOBALS['wpdb']->basename );
		$secrets = new TrackingSecretsFile( new ProviderSecretPolicyCatalog() );
		$container->bind( SecretsFile::class, $secrets );
		$container->bind( 'RAN\\Storage\\Database', $database );
		$container->bind( 'RAN\\Storage\\PluginRepository', $plugins );
		self::assertInstanceOf( CredentialUsageReader::class, $container->make( CredentialUsageReader::class ) );
		self::assertInstanceOf( TemporaryDebugCapture::class, $container->make( TemporaryDebugCapture::class ) );
		if ( $real_dispatcher ) {
			$providers = new \RAN\RepositoryProvider\ProviderRegistry();
			$themes    = new class() extends \RAN\Storage\ThemeRepository { public function __construct() {} };
			$container->bind(
				'RAN\\Dispatcher',
				new \RAN\Dispatcher(
					$dashboard,
					$providers,
					$secrets,
					new \RAN\Admin\ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
					new \RAN\Admin\PackageAdminController( repositories: new \RAN\PackageRepositoryRequestResolver( $providers ), plugins: $plugins, themes: $themes, providers: $providers ),
					$this->createStub( \RAN\WordPress\WordPressUpdaterLock::class )
				)
			);
		}
		$booster->init();

		return array(
			'secrets'      => $secrets,
			'secrets_path' => $secrets_path,
			'database'     => $database,
			'plugins'      => $plugins,
			'dashboard'    => $dashboard,
			'booster'      => $booster,
		);
	}

	private function request( string $method, string $tab ): void {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_GET                      = array(
			'page' => 'ran-booster',
			'tab'  => $tab,
		);
		$_POST                     = 'POST' === $method ? array( 'ran_booster' => array() ) : array();
	}

	private function run_admin_init(): void {
		foreach ( $GLOBALS['ran_booster_get_test_actions']['admin_init'] ?? array() as $callback ) {
			$callback();
		}
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Private hook spies belong with this full-flow isolation test.
final class TrackingSecretsFile extends SecretsFile {
	public int $purges = 0;

	public function __construct( ProviderSecretPolicyCatalog $policies ) {
		parent::__construct( '/unused/troubleshooting-get-secrets.php', array(), $policies );
	}

	public function purge_expired_credentials(): array {
		++$this->purges;

		return array();
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Private hook spies belong with this full-flow isolation test.
final class TrackingDatabase extends Database {
	public int $upgrades = 0;

	public function require_supported(): void {
	}

	public function maybe_upgrade(): void {
		++$this->upgrades;
	}

	public function require_ready(): void {
	}

	public function is_ready(): bool {
		return true;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Private hook spies belong with this full-flow isolation test.
final class TrackingPluginRepository extends PluginRepository {
	public int $reads                = 0;
	public ?\Throwable $read_failure = null;

	public function __construct() {
	}

	/** @return array{} */
	public function all_booster_plugins(): array {
		++$this->reads;
		if ( null !== $this->read_failure ) {
			throw $this->read_failure;
		}

		return array();
	}
}
