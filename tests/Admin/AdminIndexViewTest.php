<?php
/**
 * Compact release-asset, escaping, and add-on tab output-isolation tests for the Admin base shell.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\AdminAddOnContext;
use RAN\Admin\AdminAddOnTab;
use RAN\Tests\Support\CapturesBoosterLog;

final class AdminIndexViewTest extends TestCase {
	use CapturesBoosterLog;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
		unset(
			$GLOBALS['ran_booster_admin_view_year'],
			$GLOBALS['ran_booster_admin_view_plugin_headers'],
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_test_capabilities']
		);
	}

	public function test_nozzle_artwork_is_the_expected_release_asset(): void {
		$root  = dirname( __DIR__, 2 );
		$asset = $root . '/assets/booster-nozzle-10364e-cream-transparent.svg';
		self::assertFileExists( $asset );
		self::assertSame( 'c2552a033fb2b62e5151755a746de0be56942430fba8bc501443739155fddbac', hash_file( 'sha256', $asset ) );
		$manifest = file( $root . '/release-files.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file -- Inspect the release manifest in this local contract test.
		self::assertIsArray( $manifest );
		self::assertContains( 'assets', $manifest );
	}

	public function test_base_shell_escapes_untrusted_plugin_header_version_and_breadcrumb_labels(): void {
		$GLOBALS['ran_booster_admin_view_year']           = '2042';
		$GLOBALS['ran_booster_admin_view_plugin_headers'] = array(
			'author'     => 'Header Author',
			'author_uri' => 'https://example.test/header-author',
			'version'    => '<script>&',
		);
		$messages = array();
		$view     = 'index';
		$tab      = 'documentation';
		$tab_view = 'documentation.php';
		$tabs     = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/base.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( '<script>&', $html );
		self::assertStringContainsString( 'Booster &lt;script&gt;&amp;', $html );

		$view                  = 'packages/recovery';
		$package_view          = \RAN\Admin\PackagePagePresenter::plugin();
		$package_return_list   = array(
			's'        => 'release',
			'provider' => 'gh',
			'paged'    => '2',
		);
		$recovery_identifier   = 'example/example.php';
		$recovery_name         = 'Example <package>';
		$recovery_state        = 'blocked';
		$recovery_reason       = 'A safely bounded explanation.';
		$recovery_blocker      = null;
		$recovery_confirmation = null;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/base.php';
		$recovery_html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'Example <package>', $recovery_html );
		self::assertStringContainsString( 'Example &lt;package&gt;', $recovery_html );
	}

	public function test_throwing_add_on_tab_discards_partial_output_before_rendering_error_notice(): void {
		$this->start_log_capture();
		$add_on_tab     = new AdminAddOnTab(
			'ran-booster-fixture',
			'fixture',
			'Fixture',
			static function (): never {
				echo '<div class="partial-leak">Partial markup before throw';
				ob_start();
				echo '<span>Nested leaked buffer</span>';
				throw new \RuntimeException( 'add-on-render-boom' );
			},
			18,
			18
		);
		$add_on_context = AdminAddOnContext::for_current_administrator(
			'fixture',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture',
			'site',
			18
		);

		$buffer_level = ob_get_level();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/index.php';
		$html = (string) ob_get_clean();

		self::assertSame( $buffer_level, ob_get_level() );
		self::assertStringNotContainsString( 'partial-leak', $html );
		self::assertStringNotContainsString( 'Partial markup before throw', $html );
		self::assertStringNotContainsString( 'Nested leaked buffer', $html );
		self::assertStringContainsString( 'This Booster add-on could not render its tab. Check the <a href="https://example.test/wp-admin/plugins.php">plugin compatibility</a> and error log.', $html );
		self::assertSame(
			array(
				'[ran-booster] add-on tab rendering failed {"step":"admin_add_on_render","exception_class":"RuntimeException","exception_code":"0"}',
			),
			$this->captured_log_lines()
		);

		$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/index.php';
		$denied_html = (string) ob_get_clean();
		self::assertStringContainsString( 'This Booster add-on could not render its tab. Check the plugin compatibility and error log.', $denied_html );
		self::assertStringNotContainsString( '<a ', $denied_html );

		$GLOBALS['ran_booster_package_view_multisite'] = true;
		$GLOBALS['ran_booster_test_capabilities']      = array( 'manage_network_plugins' => true );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/index.php';
		$multisite_html = (string) ob_get_clean();
		self::assertStringContainsString( 'Check the <a href="https://example.test/wp-admin/network/plugins.php">plugin compatibility</a> and error log.', $multisite_html );

		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_network_plugins' => false );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/index.php';
		$multisite_denied_html = (string) ob_get_clean();
		self::assertStringContainsString( 'This Booster add-on could not render its tab. Check the plugin compatibility and error log.', $multisite_denied_html );
		self::assertStringNotContainsString( '<a ', $multisite_denied_html );

		$add_on_tab = new AdminAddOnTab(
			'ran-booster-fixture',
			'fixture',
			'Fixture',
			static function (): void {
				echo '<section class="fixture-tab">Healthy add-on tab</section>';
			},
			18,
			18
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/index.php';
		$healthy_html = (string) ob_get_clean();

		self::assertSame( $buffer_level, ob_get_level() );
		self::assertStringContainsString( '<section class="fixture-tab">Healthy add-on tab</section>', $healthy_html );
		self::assertStringNotContainsString( 'This Booster add-on could not render its tab.', $healthy_html );
	}
}
