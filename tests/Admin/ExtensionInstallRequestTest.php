<?php
/**
 * Request-boundary tests for extension activation and install handlers.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ExtensionsController;
use RAN\Internal\CoreContainer;
use RAN\Tests\Support\AssertsExceptions;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;

/** Verifies capability, nonce, compatibility, and redirect boundaries for ExtensionsController mutations. */
final class ExtensionInstallRequestTest extends TestCase {
	use AssertsExceptions;

	private const string BITBUCKET_ID     = 'ran-booster-bitbucket';
	private const string BITBUCKET_PLUGIN = 'ran-booster-bitbucket/ran-booster-bitbucket.php';

	private string $root;

	#[Before]
	public function set_up_extension_request_fixture(): void {
		require_once __DIR__ . '/ExtensionInstallRequestWordPressFunctions.php';
		$this->root = sys_get_temp_dir() . '/ran-extension-request-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated test fixture setup and cleanup.
		mkdir( $this->root . '/wp-admin/includes', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated test fixture setup and cleanup.
		file_put_contents( $this->root . '/wp-admin/includes/plugin.php', '<?php' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated WordPress test root.
		define( 'ABSPATH', $this->root . '/' );
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$this->reset_request_state();
	}

	#[After]
	public function tear_down_extension_request_fixture(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated test fixture setup and cleanup.
		unlink( $this->root . '/wp-admin/includes/plugin.php' );
		foreach ( array( '/wp-admin/includes', '/wp-admin', '' ) as $subdir ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated test fixture setup and cleanup.
			rmdir( $this->root . $subdir );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_activation_guards_redirects_and_error_outcomes(): void {
		$this->define_api_versions( true );

		// Single-site and multisite happy paths verify catalogue basename, meta capability, and native nonce.
		foreach ( array(
			'single-site' => array( false, '/wp-admin/admin.php' ),
			'multisite'   => array( true, '/wp-admin/network/admin.php' ),
		) as $label => list( $multisite, $expected_path ) ) {
			$this->prepare_activation_request();
			$GLOBALS['ran_booster_extension_request_multisite'] = $multisite;
			$response = $this->dispatch( 'activate', $label );
			self::assertStringStartsWith( 'redirect:http://example.test' . $expected_path . '?page=ran-booster-extensions&', $response, $label );
			self::assertStringContainsString( 'ran_booster_extension_result=activated', $response, $label );
			self::assertSame( array( self::BITBUCKET_PLUGIN ), $GLOBALS['ran_booster_extension_request_capability_args'], $label );
			self::assertSame( 'activate-plugin_' . self::BITBUCKET_PLUGIN, $GLOBALS['ran_booster_extension_request_nonce_action'], $label );
			self::assertSame( self::BITBUCKET_PLUGIN, $GLOBALS['ran_booster_extension_request_activation'][0], $label );
			self::assertStringContainsString( 'ran_booster_extension_result=activation_failed', $GLOBALS['ran_booster_extension_request_activation'][1], $label );
			self::assertFalse( $GLOBALS['ran_booster_extension_request_activation'][2], $label );
		}

		// Method, capability, nonce, target, network-only, idempotency, and readback boundaries.
		$this->prepare_activation_request();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->assert_activation_outcome( 'GET activation', 'denied:', check_zero_reads: true );

		$this->prepare_activation_request();
		$GLOBALS['ran_booster_extension_request_capabilities']['manage_options'] = false;
		$this->assert_activation_outcome( 'missing manage_options', 'denied:', check_zero_reads: true );

		$this->prepare_activation_request();
		$GLOBALS['ran_booster_extension_request_capabilities']['activate_plugin'] = false;
		$this->assert_activation_outcome( 'missing activate_plugin', 'denied:' );

		$this->prepare_activation_request();
		$_POST['_wpnonce'] = 'wrong';
		$this->assert_activation_outcome( 'bad nonce', 'bad nonce' );

		$this->prepare_activation_request();
		$_POST['extension_id'] = 'unknown';
		$this->assert_activation_outcome( 'unknown id', 'denied:' );
		unset( $_POST['extension_id'] );
		$this->assert_activation_outcome( 'missing id', 'denied:' );

		$this->prepare_activation_request();
		unset( $GLOBALS['ran_booster_extension_request_plugins'][ self::BITBUCKET_PLUGIN ] );
		$this->assert_activation_outcome( 'absent target', 'ran_booster_extension_result=activation_failed' );

		$this->prepare_activation_request();
		$GLOBALS['ran_booster_extension_request_multisite']    = true;
		$GLOBALS['ran_booster_extension_request_network_only'] = true;
		$this->assert_activation_outcome( 'network-only plugin', 'ran_booster_extension_result=activation_failed' );

		$this->prepare_activation_request();
		$GLOBALS['ran_booster_extension_request_active'] = true;
		$this->assert_activation_outcome( 'already active', 'ran_booster_extension_result=activated' );

		$this->prepare_activation_request();
		$GLOBALS['ran_booster_extension_request_becomes_active'] = false;
		$this->assert_activation_outcome( 'no active readback', 'ran_booster_extension_result=activation_failed', expects_activation: true );

		// WP_Error responses preserve actual active state and map missing-dependency codes.
		foreach ( array(
			'unexpected output'    => array( 'unexpected_output', true, 'ran_booster_extension_result=activation_failed', true ),
			'missing dependencies' => array( 'plugin_missing_dependencies', false, 'ran_booster_extension_result=plugin_missing_dependencies', false ),
		) as $label => list( $code, $becomes_active, $expected_result, $expected_active ) ) {
			$this->prepare_activation_request();
			$GLOBALS['ran_booster_extension_request_becomes_active'] = $becomes_active;
			$GLOBALS['ran_booster_extension_request_error']          = new class( $code ) {
				public function __construct( private string $code ) {}
				public function get_error_code(): string {
					return $this->code;
				}
			};
			self::assertStringContainsString( $expected_result, $this->dispatch( 'activate', $label ), $label );
			self::assertSame( $expected_active, $GLOBALS['ran_booster_extension_request_active'], $label );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_activation_refuses_incompatible_target(): void {
		$this->define_api_versions( false );
		$this->prepare_activation_request();
		$this->assert_activation_outcome( 'incompatible target', 'ran_booster_extension_result=activation_failed' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_install_guards_nonce_binding_and_unknown_target_redirect(): void {
		foreach ( array( 'GET', 'install_plugins', 'manage_options' ) as $denial ) {
			$this->reset_request_state();
			if ( 'GET' === $denial ) {
				$_SERVER['REQUEST_METHOD'] = 'GET';
			} else {
				$GLOBALS['ran_booster_extension_request_capabilities'][ $denial ] = false;
			}
			self::assertStringStartsWith( 'denied:', $this->dispatch( 'install', $denial ), $denial );
			self::assertArrayNotHasKey( 'ran_booster_extension_request_nonce_action', $GLOBALS, $denial );
			self::assertSame( 0, $GLOBALS['ran_booster_extension_request_plugin_reads'], $denial );
		}

		$this->reset_request_state();
		$_POST['_wpnonce'] = 'good:ran_booster_extension_install_other';
		self::assertSame( 'bad nonce', $this->dispatch( 'install', 'nonce binding' ) );
		self::assertSame( 'ran_booster_extension_install_unknown', $GLOBALS['ran_booster_extension_request_nonce_action'] );
		self::assertSame( 0, $GLOBALS['ran_booster_extension_request_plugin_reads'] );

		foreach ( array(
			'single-site' => array( false, '/wp-admin/admin.php' ),
			'multisite'   => array( true, '/wp-admin/network/admin.php' ),
		) as $label => list( $multisite, $expected_path ) ) {
			$this->reset_request_state();
			$GLOBALS['ran_booster_extension_request_multisite'] = $multisite;
			$container = new CoreContainer();
			$container->bind( WordPressUpdaterLock::class, new WordPressUpdaterLock() );
			$container->bind( WordPressCorePackageExecutor::class, new WordPressCorePackageExecutor() );
			$response = $this->dispatch( 'install', $label, $container );
			self::assertStringStartsWith( 'redirect:http://example.test' . $expected_path . '?page=ran-booster-extensions&', $response, $label );
			self::assertStringContainsString( 'ran_booster_extension_result=failed', $response, $label );
			self::assertSame( 'ran_booster_extension_install_unknown', $GLOBALS['ran_booster_extension_request_nonce_action'], $label );
			self::assertSame( 1, $GLOBALS['ran_booster_extension_request_plugin_reads'], $label );
		}
	}

	private function assert_activation_outcome( string $label, string $expected, bool $expects_activation = false, bool $check_zero_reads = false ): void {
		$response = $this->dispatch( 'activate', $label );
		if ( 'bad nonce' === $expected ) {
			self::assertSame( $expected, $response, $label );
		} elseif ( str_starts_with( $expected, 'denied:' ) ) {
			self::assertStringStartsWith( $expected, $response, $label );
		} else {
			self::assertStringContainsString( $expected, $response, $label );
		}
		self::assertSame( $expects_activation, array_key_exists( 'ran_booster_extension_request_activation', $GLOBALS ), $label );
		if ( $check_zero_reads ) {
			self::assertSame( 0, $GLOBALS['ran_booster_extension_request_plugin_reads'], $label );
			self::assertArrayNotHasKey( 'ran_booster_extension_request_nonce_action', $GLOBALS, $label );
		}
	}

	private function define_api_versions( bool $compatible ): void {
		define( 'RAN_BOOSTER_PROVIDER_API_VERSION', $compatible ? 15 : 10 );
		define( 'RAN_BOOSTER_ADDON_API_VERSION', 17 );
	}

	private function reset_request_state(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array(
			'extension_id' => 'unknown',
			'_wpnonce'     => 'good:ran_booster_extension_install_unknown',
		);
		$GLOBALS['ran_booster_extension_request_capabilities'] = array(
			'manage_options'  => true,
			'install_plugins' => true,
		);
		$GLOBALS['ran_booster_extension_request_plugin_reads'] = 0;
		foreach ( array( 'plugins', 'multisite', 'network_only', 'active', 'becomes_active', 'error', 'capability_args', 'nonce_action', 'activation' ) as $suffix ) {
			unset( $GLOBALS[ 'ran_booster_extension_request_' . $suffix ] );
		}
	}

	private function prepare_activation_request(): void {
		$this->reset_request_state();
		$GLOBALS['ran_booster_extension_request_plugins'][ self::BITBUCKET_PLUGIN ] = array( 'Version' => '0.1.0-beta.21' );
		$GLOBALS['ran_booster_extension_request_capabilities']['activate_plugin']   = true;
		$_POST = array(
			'extension_id' => self::BITBUCKET_ID,
			'_wpnonce'     => 'good:activate-plugin_' . self::BITBUCKET_PLUGIN,
		);
	}

	private function dispatch( string $action, string $label, ?CoreContainer $container = null ): string {
		$controller = new ExtensionsController( $container ?? new CoreContainer() );
		return self::assert_throws(
			RuntimeException::class,
			static function () use ( $controller, $action ): void {
				'activate' === $action ? $controller->activate() : $controller->install();
			},
			'Expected denial or redirect for ' . $label
		)->getMessage();
	}
}
