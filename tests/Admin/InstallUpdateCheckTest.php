<?php
/**
 * Tests that the install form triggers WordPress's update check only for unrecorded unmanaged packages.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;

/**
 * The Add a plugin screen runs WordPress's own update check only when Connect would otherwise judge an
 * installed, unmanaged package without its update record (#1424). Each method runs in its own process
 * so these unguarded WordPress doubles never meet another test's.
 */
final class InstallUpdateCheckTest extends TestCase {

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_update_check_runs_only_for_an_unrecorded_unmanaged_package(): void {
		foreach ( array(
			'missing from the record'             => array( array(), true ),
			'version-stale checked entry'         => array( array( 'checked' => array( 'plain/plain.php' => '0.9.0' ) ), true ),
			'already checked'                     => array( array( 'checked' => array( 'plain/plain.php' => '1.0.0' ) ), false ),
			'names its own Update URI'            => array( array( 'update_uri' => 'https://github.com/owner/plain' ), false ),
			'managed by Booster'                  => array( array( 'managed' => true ), false ),
			'not a GET'                           => array( array( 'method' => 'POST' ), false ),
			'an AJAX request'                     => array( array( 'ajax' => true ), false ),
			'without manage_options'              => array( array( 'capable' => false ), false ),
			'a subsite outside the network admin' => array( array( 'subsite' => true ), false ),
		) as $case => [ $state, $expected ] ) {
			$this->prepare_request( $state );

			$plugins = $this->createStub( PluginRepository::class );
			$plugins->method( 'all_booster_plugins' )->willReturn(
				true === ( $state['managed'] ?? false )
					? array( 'plain/plain.php' => Plugin::from_wp_array( 'plain/plain.php', array() ) )
					: array()
			);

			$this->build_dashboard( $plugins )->refresh_install_update_record( 'plugin' );

			self::assertSame( $expected ? 1 : 0, $GLOBALS['ran_booster_install_check']['runs'], $case );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_multiple_dashboard_constructions_during_admin_menu_register_each_refresh_hook_once(): void {
		$this->prepare_request(
			array(
				'theme_runs' => 0,
				'action'     => 'admin_menu',
				'hooks'      => array(),
			)
		);

		for ( $index = 0; $index < 7; ++$index ) {
			$this->build_dashboard();
		}

		foreach ( array(
			'load-ran-booster_page_ran-booster-plugins-create',
			'load-ran-booster_page_ran-booster-themes-create',
		) as $hook ) {
			$callbacks = $GLOBALS['ran_booster_install_check']['hooks'][ $hook ] ?? array();
			self::assertCount( 1, $callbacks, $hook );
			foreach ( $callbacks as $callback ) {
				$callback();
			}
		}

		self::assertSame( 1, $GLOBALS['ran_booster_install_check']['runs'] );
		self::assertSame( 1, $GLOBALS['ran_booster_install_check']['theme_runs'] );
	}

	/** @param array<string, mixed> $state */
	private function prepare_request( array $state ): void {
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
	}

	private function build_dashboard( ?PluginRepository $plugins = null ): Dashboard {
		$secrets  = new SecretsFile( null, array() );
		$registry = new ProviderRegistry( array() );

		return new Dashboard(
			$this->createStub( Database::class ),
			$plugins ?? $this->createStub( PluginRepository::class ),
			$this->createStub( Booster::class ),
			$this->createStub( ThemeRepository::class ),
			new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader() ),
			new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $registry )
		);
	}
}
