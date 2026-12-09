<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Dashboard;
use RAN\Plugin;
use RAN\Storage\PluginRepository;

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
}
