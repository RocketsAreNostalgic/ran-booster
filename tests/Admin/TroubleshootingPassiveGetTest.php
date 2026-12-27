<?php
/**
 * Contract tests for passive troubleshooting GET request bootstrap deferral and admin_init hook isolation.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Booster;
use RAN\BoosterServiceProvider;
use RAN\Internal\CoreContainer;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\AssertsMarkupStrings;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';

if ( ! defined( 'ABSPATH' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise the WordPress-owned constant without changing its runtime identity.
	define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
}

/** Verifies passive troubleshooting GET deferral, report POST authorization, and optional action-link failure isolation. */
final class TroubleshootingPassiveGetTest extends TestCase {
	use AssertsExceptions;
	use AssertsMarkupStrings;

	private \RAN\Tests\RepositoryProvider\HostSelectionDatabase $wpdb;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$_GET  = array();
		$_POST = array();
		unset( $_SERVER['REQUEST_METHOD'], $GLOBALS['ran_booster_get_test_actions'], $GLOBALS['wpdb'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_passive_guard_matches_only_the_exact_get_request(): void {
		$troubleshooting = array(
			'page' => 'ran-booster',
			'tab'  => 'troubleshooting',
		);
		$cases           = array(
			'settings GET'               => array( 'GET', array( 'page' => 'ran-booster-settings' ), true ),
			'troubleshooting GET'        => array( 'GET', $troubleshooting, true ),
			'diagnostics panel GET'      => array( 'GET', $troubleshooting + array( 'panel' => 'diagnostics' ), true ),
			'logging panel GET'          => array( 'GET', $troubleshooting + array( 'panel' => 'logging' ), true ),
			'activity panel GET'         => array( 'GET', $troubleshooting + array( 'panel' => 'activity' ), false ),
			'troubleshooting POST'       => array( 'POST', $troubleshooting, false ),
			'missing request method'     => array( null, $troubleshooting, false ),
			'provider tab GET'           => array(
				'GET',
				array(
					'page' => 'ran-booster',
					'tab'  => 'gh',
				),
				false,
			),
			'plugins page GET'           => array(
				'GET',
				array(
					'page' => 'ran-booster-plugins',
					'tab'  => 'troubleshooting',
				),
				false,
			),
			'non-scalar page array'      => array(
				'GET',
				array(
					'page' => array( 'ran-booster' ),
					'tab'  => 'troubleshooting',
				),
				false,
			),
			'non-scalar tab array'       => array(
				'GET',
				array(
					'page' => 'ran-booster',
					'tab'  => array( 'troubleshooting' ),
				),
				false,
			),
			'non-scalar panel array GET' => array( 'GET', $troubleshooting + array( 'panel' => array( 'activity' ) ), true ),
		);

		$booster = new Booster();
		foreach ( $cases as $label => list( $method, $query, $expected ) ) {
			if ( null === $method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $method;
			}
			$_GET  = $query;
			$_POST = array();

			self::assertSame( $expected, $booster->is_passive_troubleshooting_request(), $label );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_admin_init_defers_or_runs_bootstrap_by_request_route_and_method(): void {
		$this->init_admin_hook_doubles();

		// Diagnostics GET defers sidecar validation and withholds release listing details in the view.
		$fixture = $this->reset_and_register();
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
		self::assert_omits_all( $html, array( 'Why published releases may be skipped', 'withheld-listing-canary', 'ran_booster_release_list_candidates' ) );
		$this->assert_bootstrap_state( $fixture, false, 'diagnostics GET' );

		// Settings GET defers sidecar validation, schema upgrades, and plugin reads.
		$fixture                   = $this->reset_and_register();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array( 'page' => 'ran-booster-settings' );
		$this->run_admin_init();
		$this->assert_bootstrap_state( $fixture, false, 'settings GET' );

		// POST and other Booster pages retain sidecar validation and schema reads without plugin inventory reads.
		foreach ( array(
			'POST troubleshooting' => array( 'POST', 'troubleshooting', null ),
			'GET gh'               => array( 'GET', 'gh', null ),
			'GET activity panel'   => array( 'GET', 'troubleshooting', 'activity' ),
		) as $label => list( $method, $tab, $panel ) ) {
			$fixture = $this->reset_and_register();
			$this->request( $method, $tab );
			if ( null !== $panel ) {
				$_GET['panel'] = $panel;
			}
			$this->run_admin_init();
			$this->assert_bootstrap_state( $fixture, true, $label );
		}

		// Support-report POST defers bootstrap before dispatch authorization across valid and rejected requests.
		$report_cases = array(
			'valid report POST'   => array( array( 'action' => 'generate-support-report' ), true, true ),
			'missing capability'  => array( array( 'action' => 'generate-support-report' ), false, true ),
			'forged extra fields' => array(
				array(
					'action'  => 'generate-support-report',
					'results' => array( 'forged' ),
				),
				true,
				true,
			),
			'invalid nonce'       => array( array( 'action' => 'generate-support-report' ), true, false ),
		);
		foreach ( $report_cases as $label => list( $payload, $capability, $nonce ) ) {
			$fixture = $this->reset_and_register( true );
			$this->request( 'POST', 'troubleshooting' );
			$_GET['panel']        = 'support-report';
			$_POST['ran_booster'] = $payload;
			$GLOBALS['ran_booster_test_capabilities']['manage_options'] = $capability;
			$GLOBALS['ran_booster_test_nonce_valid']                    = $nonce;
			$valid        = $capability && $nonce && array_keys( $payload ) === array( 'action' );
			$report_calls = 0;
			$run_calls    = 0;
			$fixture['dashboard']->method( 'post_generate_support_report' )->willReturnCallback(
				static function () use ( &$report_calls ): void {
					++$report_calls;
				}
			);
			$fixture['dashboard']->method( 'post_run_troubleshooting' )->willReturnCallback(
				static function () use ( &$run_calls ): void {
					++$run_calls;
				}
			);
			try {
				$this->run_admin_init();
				self::assertTrue( $valid, $label );
			} catch ( \RuntimeException $exception ) {
				self::assertFalse( $valid, $label . ': ' . $exception->getMessage() );
			}
			self::assertSame( $valid ? 1 : 0, $report_calls, $label );
			self::assertSame( 0, $run_calls, $label );
			$this->assert_bootstrap_state( $fixture, false, $label );
			self::assertContains( 'manage_options', $GLOBALS['ran_booster_test_capability_checks'], $label );
			self::assertSame( $capability ? array( 'ran-booster-generate-support-report' ) : array(), $GLOBALS['ran_booster_test_nonce_checks'], $label );
		}

		// Forged report route is denied without operational bootstrap.
		$fixture = $this->reset_and_register( true );
		$this->request( 'POST', 'overview' );
		$_POST['ran_booster'] = array( 'action' => 'generate-support-report' );
		$fixture['dashboard']->expects( self::never() )->method( 'post_generate_support_report' );
		$exception = self::assert_throws( \RuntimeException::class, fn () => $this->run_admin_init(), 'The obsolete report destination must be rejected.' );
		self::assertStringContainsString( 'Invalid diagnostic report request', $exception->getMessage() );
		$this->assert_bootstrap_state( $fixture, false, 'forged report route' );

		// Scalar POST is safely classified and retains operational bootstrap.
		$fixture = $this->reset_and_register( true );
		$this->request( 'POST', 'troubleshooting' );
		$_GET['panel']        = 'support-report';
		$_POST['ran_booster'] = 'malformed';
		$fixture['dashboard']->expects( self::never() )->method( 'post_generate_support_report' );
		$this->run_admin_init();
		$this->assert_bootstrap_state( $fixture, true, 'scalar POST' );

		// Credential physical cleanup runs only on the admin lifecycle.
		$fixture = $this->reset_and_register();
		self::assertArrayNotHasKey( 'init', $GLOBALS['ran_booster_get_test_actions'] );
		self::assertNotEmpty( $GLOBALS['ran_booster_get_test_actions']['admin_init'] ?? array() );
		self::assertSame( 0, $fixture['secrets']->purges );
		$this->run_admin_init();
		self::assertSame( 1, $fixture['secrets']->purges );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_optional_action_links_and_typed_storage_failure_isolation(): void {
		$this->init_admin_hook_doubles();

		// Unreadable optional action links do not stop later admin hooks and leave Plugins screen links untouched.
		$failures = array(
			'invalid'  => new \InvalidArgumentException( 'The managed package source revision is invalid.' ),
			'query'    => \RAN\Storage\PackageStorageFailure::query_failed(),
			'identity' => \RAN\Storage\PackageStorageFailure::invalid_provider_identity(),
		);
		foreach ( $failures as $kind => $failure ) {
			$fixture                          = $this->reset_and_register();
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

			self::assertTrue( $continued, $kind );
			$this->assert_bootstrap_state( $fixture, true, $kind );

			// On the Plugins screen an unreadable inventory leaves every row's links as they were.
			self::assertSame( array( 'keep' ), $fixture['booster']->filter_plugin_action_links( array( 'keep' ), 'managed/managed.php', array(), 'all' ), $kind );
			self::assertSame( 1, $fixture['plugins']->reads, $kind );
		}

		// Optional action links do not mask unrelated failures.
		$fixture                          = $this->reset_and_register();
		$unrelated                        = new \LogicException( 'Unrelated inventory programming failure.' );
		$fixture['plugins']->read_failure = $unrelated;
		$this->run_admin_init();
		$actual = self::assert_throws(
			\LogicException::class,
			static fn () => $fixture['booster']->filter_plugin_action_links( array(), 'managed/managed.php', array(), 'all' ),
			'An unrelated failure must propagate.'
		);
		self::assertSame( $unrelated, $actual );

		// Typed storage failure uses the dedicated notice without a generic duplicate.
		$fixture = $this->reset_and_register( typed_storage_failure: true );
		// Positive control: confirm the registered SecretsFile actually throws a typed SecretsStorageUnavailable failure.
		$storage_failure = self::assert_throws(
			SecretsStorageUnavailable::class,
			static fn () => $fixture['real_secrets']->verify_and_secure(),
			'Expected verify_and_secure() to fail with SecretsStorageUnavailable when a site key exists without configured storage.'
		);
		self::assertSame( SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED, $storage_failure->reason() );

		$this->wpdb->site_key_reads = 0;
		$fixture['dashboard']->expects( self::never() )->method( 'add_failure_message' );
		$this->request( 'GET', 'overview' );
		$this->run_admin_init();
		self::assertTrue( $this->secrets_validated() );
	}

	private function init_admin_hook_doubles(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once __DIR__ . '/BoosterPluginRowWordPressFunctions.php';
	}

	/** @param array{database: TrackingDatabase, plugins: TrackingPluginRepository} $fixture */
	private function assert_bootstrap_state( array $fixture, bool $ran, string $label ): void {
		self::assertSame( $ran, $this->secrets_validated(), $label );
		self::assertSame( $ran ? 1 : 0, $fixture['database']->upgrades, $label );
		self::assertSame( 0, $fixture['plugins']->reads, $label . ': Plugin row links read the inventory only on the Plugins screen (#959).' );
	}

	private function secrets_validated(): bool {
		return $this->wpdb->site_key_reads > 0;
	}

	/** @return array{secrets: TrackingSecretsFile, real_secrets: SecretsFile, database: TrackingDatabase, plugins: TrackingPluginRepository, dashboard: \RAN\Dashboard&\PHPUnit\Framework\MockObject\MockObject, booster: Booster} */
	private function reset_and_register( bool $real_dispatcher = false, bool $typed_storage_failure = false ): array {
		$_GET                                    = array();
		$_POST                                   = array();
		$_SERVER['REQUEST_METHOD']               = 'GET';
		$GLOBALS['ran_booster_get_test_actions'] = array();
		$GLOBALS['ran_booster_test_capability_checks'] = array();
		$GLOBALS['ran_booster_test_nonce_checks']      = array();
		$GLOBALS['ran_booster_test_capabilities']      = array();
		$GLOBALS['ran_booster_test_nonce_valid']       = true;
		$this->wpdb                                    = new \RAN\Tests\RepositoryProvider\HostSelectionDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The integration fixture must provide WordPress's global database prefix and observe site-key reads.
		$GLOBALS['wpdb'] = $this->wpdb;
		if ( $typed_storage_failure ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Canonical serialized 32-byte SiteKeyStore fixture value.
			$this->wpdb->site_key_option_value = 'a:1:{s:3:"key";s:44:"' . base64_encode( str_repeat( "\x42", 32 ) ) . '";}';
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

		( new BoosterServiceProvider() )->register( $container, $booster, new \stdClass(), $this->wpdb->basename );
		$real_secrets = $container->make( SecretsFile::class );
		$secrets      = new TrackingSecretsFile( new ProviderSecretPolicyCatalog() );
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
			'real_secrets' => $real_secrets,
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
