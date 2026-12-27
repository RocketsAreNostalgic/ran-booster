<?php
/**
 * Isolated hook-wiring and asset-loading tests for the native Plugins-screen update error adapter.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Booster;
use RAN\Internal\CoreContainer;

/** The Plugins-screen update error adapter (#501) loads only where WordPress renders plugin update rows. */
final class NativeUpdateErrorScriptTest extends TestCase {

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_plugins_screen_adapter_hooks_and_notice_scope(): void {
		require_once __DIR__ . '/NativeUpdateErrorWordPressFunctions.php';
		require_once __DIR__ . '/BoosterAssetsWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		$GLOBALS['ran_booster_native_warning_capabilities']    = array( 'update_plugins' => true );
		$GLOBALS['ran_booster_test_capabilities']              = $GLOBALS['ran_booster_native_warning_capabilities'];
		$GLOBALS['ran_booster_native_warning_screen']          = (object) array( 'id' => 'plugins' );
		$GLOBALS['ran_booster_native_warning_multisite']       = false;
		$GLOBALS['ran_booster_asset_test_registered_scripts']  = array();
		$GLOBALS['ran_booster_asset_test_enqueued_scripts']    = array();
		$GLOBALS['ran_booster_asset_test_script_translations'] = array();

		$rendered = new \ArrayObject();
		$booster  = $this->booster( $rendered );

		$this->load_assets( $booster, 'plugins.php' );
		self::assertSame( array( 'ran-booster-native-update-error' ), $GLOBALS['ran_booster_asset_test_enqueued_scripts'], 'plugins screen' );
		self::assertSame( array( 'jquery', 'updates', 'wp-i18n', 'wp-a11y' ), $GLOBALS['ran_booster_asset_test_registered_scripts']['ran-booster-native-update-error']['dependencies'] );
		self::assertSame(
			array(
				array(
					'handle' => 'ran-booster-native-update-error',
					'domain' => 'ran-booster',
					'path'   => dirname( __DIR__, 2 ) . '/languages',
				),
			),
			$GLOBALS['ran_booster_asset_test_script_translations']
		);

		$GLOBALS['ran_booster_asset_test_enqueued_scripts'] = array();
		$this->load_assets( $booster, 'index.php' );
		self::assertSame( array(), $GLOBALS['ran_booster_asset_test_enqueued_scripts'], 'non-plugins screen' );

		$GLOBALS['ran_booster_native_warning_capabilities']['update_plugins'] = false;
		$GLOBALS['ran_booster_test_capabilities']['update_plugins']           = false;
		$this->load_assets( $booster, 'plugins.php' );
		self::assertSame( array(), $GLOBALS['ran_booster_asset_test_enqueued_scripts'], 'without update_plugins' );

		$GLOBALS['ran_booster_native_warning_actions'] = array();
		$booster->init();
		self::assertNotSame( array(), $GLOBALS['ran_booster_native_warning_actions'], 'init registers hooks' );
		self::assertSame(
			array(),
			array_filter( $GLOBALS['ran_booster_native_warning_actions'], static fn ( array $action ): bool => 'heartbeat_received' === $action['hook'] ),
			'no heartbeat callback'
		);

		foreach ( array(
			'admin_notices'         => 1,
			'network_admin_notices' => 0,
		) as $hook => $expected ) {
			$rendered->exchangeArray( array() );
			foreach ( $GLOBALS['ran_booster_native_warning_actions'] as $action ) {
				if ( $hook === $action['hook'] ) {
					$action['callback']();
				}
			}
			self::assertCount( $expected, $rendered, $hook );
		}
	}

	/** @param \ArrayObject<int, string> $supplier_renders Records each GitHub supplier notice render. */
	private function booster( \ArrayObject $supplier_renders ): Booster {
		$container = new CoreContainer();
		$noop      = new class() {
			/** @param array<int, mixed> $arguments */
			public function __call( string $method, array $arguments ): void {
				unset( $method, $arguments );
			}
		};
		foreach ( array(
			'RAN\\Admin\\CredentialExpiryNotice',
			'RAN\\Admin\\DeploymentAdminPresenter',
			'RAN\\Admin\\SecretsRuntimeAvailabilityNotice',
			'RAN\\Admin\\DatabaseCompatibilityNotice',
		) as $service ) {
			$container->bind( $service, $noop );
		}
		$container->bind(
			'RAN\\Admin\\GitHubSupplierNotice',
			new class( $supplier_renders ) {
				/** @param \ArrayObject<int, string> $renders */
				public function __construct( private \ArrayObject $renders ) {}

				public function render(): void {
					$this->renders->append( 'render' );
				}
			}
		);
		$booster               = new Booster( $container );
		$booster->booster_path = dirname( __DIR__, 2 );
		$booster->booster_url  = 'https://example.test/wp-content/plugins/ran-booster';

		return $booster;
	}

	private function load_assets( Booster $booster, string $hook ): void {
		$GLOBALS['ran_booster_native_warning_actions'] = array();
		$booster->init();
		foreach ( $GLOBALS['ran_booster_native_warning_actions'] as $action ) {
			if ( 'admin_enqueue_scripts' === $action['hook'] && $action['callback'] instanceof \Closure ) {
				$action['callback']( $hook );
				return;
			}
		}
		self::fail( 'Expected asset hook was not registered.' );
	}
}
