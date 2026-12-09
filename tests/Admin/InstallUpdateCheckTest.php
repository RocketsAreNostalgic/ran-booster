<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Plugin;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Theme;
use RAN\Troubleshooting\TroubleshootingService;

/**
 * The Add a plugin screen runs WordPress's own update check only when Connect would otherwise judge an
 * installed, unmanaged package without its update record (#1424). Each case runs in its own process
 * so these WordPress doubles never meet another test's.
 */
#[RunTestsInSeparateProcesses]
final class InstallUpdateCheckTest extends TestCase {

	/** @return iterable<string, array{array<string, mixed>, bool}> */
	public static function cases(): iterable {
		yield 'missing from the record' => array( array(), true );
		yield 'version-stale checked entry' => array( array( 'checked' => array( 'plain/plain.php' => '0.9.0' ) ), true );
		yield 'already checked' => array( array( 'checked' => array( 'plain/plain.php' => '1.0.0' ) ), false );
		yield 'names its own Update URI' => array( array( 'update_uri' => 'https://github.com/owner/plain' ), false );
		yield 'managed by Booster' => array( array( 'managed' => true ), false );
		yield 'not a GET' => array( array( 'method' => 'POST' ), false );
		yield 'an AJAX request' => array( array( 'ajax' => true ), false );
		yield 'without manage_options' => array( array( 'capable' => false ), false );
		yield 'a subsite outside the network admin' => array( array( 'subsite' => true ), false );
	}

	/** @param array<string, mixed> $state */
	#[DataProvider( 'cases' )]
	public function test_the_update_check_runs_only_for_an_unrecorded_unmanaged_package( array $state, bool $expected ): void {
		$GLOBALS['ran_booster_install_check'] = $state + array(
			'checked'    => array(),
			'update_uri' => '',
			'ajax'       => false,
			'capable'    => true,
			'subsite'    => false,
			'runs'       => 0,
		);
		$_SERVER['REQUEST_METHOD']            = $state['method'] ?? 'GET';
		require_once __DIR__ . '/InstallUpdateCheckWordPressFunctions.php';

		$plugins   = new class() extends PluginRepository {
			public function __construct() {}
			/** @return array<string, Plugin> */
			public function all_booster_plugins(): array {
				return true === ( $GLOBALS['ran_booster_install_check']['managed'] ?? false )
					? array( 'plain/plain.php' => ( new \ReflectionClass( Plugin::class ) )->newInstanceWithoutConstructor() )
					: array();
			}
		};
		$dashboard = ( new \ReflectionClass( Dashboard::class ) )->newInstanceWithoutConstructor();
		( new \ReflectionProperty( Dashboard::class, 'plugins' ) )->setValue( $dashboard, $plugins );

		$dashboard->refresh_install_update_record( 'plugin' );

		self::assertSame( $expected ? 1 : 0, $GLOBALS['ran_booster_install_check']['runs'] );
	}

	public function test_multiple_dashboard_constructions_during_admin_menu_register_each_refresh_hook_once(): void {
		$GLOBALS['ran_booster_install_check'] = array(
			'checked'    => array(),
			'update_uri' => '',
			'ajax'       => false,
			'capable'    => true,
			'subsite'    => false,
			'runs'       => 0,
			'theme_runs' => 0,
			'action'     => 'admin_menu',
			'hooks'      => array(),
		);
		$_SERVER['REQUEST_METHOD']            = 'GET';
		require_once __DIR__ . '/InstallUpdateCheckWordPressFunctions.php';

		$plugins = new class() extends PluginRepository {
			public function __construct() {}
			/** @return array<string, Plugin> */
			public function all_booster_plugins(): array {
				return array();
			}
		};
		$themes  = new class() extends ThemeRepository {
			public function __construct() {}
			/** @return array<string, Theme> */
			public function all_booster_themes(): array {
				return array();
			}
		};
		$db      = $this->createStub( Database::class );
		$booster = $this->createStub( Booster::class );
		$present = ( new \ReflectionClass( ProviderSettingsPresenter::class ) )->newInstanceWithoutConstructor();
		$trouble = ( new \ReflectionClass( TroubleshootingService::class ) )->newInstanceWithoutConstructor();

		for ( $index = 0; $index < 7; ++$index ) {
			new Dashboard( $db, $plugins, $booster, $themes, $present, $trouble );
		}

		$plugin_hook = 'load-ran-booster_page_ran-booster-plugins-create';
		$theme_hook  = 'load-ran-booster_page_ran-booster-themes-create';
		self::assertCount( 1, $GLOBALS['ran_booster_install_check']['hooks'][ $plugin_hook ] ?? array() );
		self::assertCount( 1, $GLOBALS['ran_booster_install_check']['hooks'][ $theme_hook ] ?? array() );

		foreach ( $GLOBALS['ran_booster_install_check']['hooks'][ $plugin_hook ] as $callback ) {
			$callback();
		}
		foreach ( $GLOBALS['ran_booster_install_check']['hooks'][ $theme_hook ] as $callback ) {
			$callback();
		}

		self::assertSame( 1, $GLOBALS['ran_booster_install_check']['runs'] );
		self::assertSame( 1, $GLOBALS['ran_booster_install_check']['theme_runs'] );
	}
}
