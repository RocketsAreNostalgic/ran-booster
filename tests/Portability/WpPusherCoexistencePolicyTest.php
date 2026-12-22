<?php
/**
 * Tests for blocking package changes while WP Pusher is active.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Portability;

require_once __DIR__ . '/WpPusherCoexistenceWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/DeploymentWorkerPhpFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\BoosterNoticeScope;
use RAN\Booster;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentWorker;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Portability\WpPusherCoexistencePolicy;
use RAN\Storage\Database;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RuntimeException;

final class WpPusherCoexistencePolicyTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_worker_doing_cron']                    = true;
		$GLOBALS['ran_booster_repository_admin_allowed']             = true;
		$GLOBALS['ran_booster_notice_scope_screen']                  = (object) array( 'id' => 'toplevel_page_ran-booster' );
		$GLOBALS['ran_booster_runtime_actions']                      = array();
		$GLOBALS['ran_booster_wp_pusher_active_plugins']             = array();
		$GLOBALS['ran_booster_wp_pusher_network_plugins']            = array();
		$GLOBALS['ran_booster_wp_pusher_conflicting_plugins_filter'] = null;
		$GLOBALS['ran_booster_wp_pusher_current_booster_basename']   = 'ran-booster/ran-booster.php';
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		ob_start();
		BoosterNoticeScope::render_shell_notices();
		ob_end_clean();

		unset(
			$GLOBALS['ran_booster_worker_doing_cron'],
			$GLOBALS['ran_booster_repository_admin_allowed'],
			$GLOBALS['ran_booster_notice_scope_screen'],
			$GLOBALS['ran_booster_runtime_actions'],
			$GLOBALS['ran_booster_wp_pusher_active_plugins'],
			$GLOBALS['ran_booster_wp_pusher_network_plugins'],
			$GLOBALS['ran_booster_wp_pusher_conflicting_plugins_filter'],
			$GLOBALS['ran_booster_wp_pusher_current_booster_basename']
		);
	}

	/** @return iterable<string, array{array<mixed>, array<mixed>, bool}> */
	public static function state_provider(): iterable {
		yield 'inactive' => array( array(), array(), false );
		yield 'site-active WP Pusher' => array( array( WpPusherCoexistencePolicy::WP_PUSHER_PLUGIN ), array(), true );
		yield 'network-active WP Pusher' => array( array(), array( WpPusherCoexistencePolicy::WP_PUSHER_PLUGIN => 1 ), true );
		yield 'similar basename ignored' => array( array( 'wppusher-copy/wppusher.php' ), array(), false );
	}

	/**
	 * @param array<mixed> $site_active
	 * @param array<mixed> $network_active
	 */
	#[DataProvider( 'state_provider' )]
	public function test_reports_only_exact_active_word_press_inventory_state(
		array $site_active,
		array $network_active,
		bool $expected_conflict
	): void {
		$GLOBALS['ran_booster_wp_pusher_active_plugins']  = $site_active;
		$GLOBALS['ran_booster_wp_pusher_network_plugins'] = $network_active;

		self::assertSame( $expected_conflict, WpPusherCoexistencePolicy::conflict_active() );
	}

	public function test_malformed_active_inventory_fails_closed(): void {
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = 'malformed';

		self::assertTrue( WpPusherCoexistencePolicy::conflict_active() );
		self::assertSame( array(), WpPusherCoexistencePolicy::active_conflicts() );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'active plugin state could not be verified' );
		WpPusherCoexistencePolicy::assert_package_mutation_allowed();
	}

	public function test_inactive_wp_pusher_allows_package_mutation(): void {
		WpPusherCoexistencePolicy::assert_package_mutation_allowed();
		$this->addToAssertionCount( 1 );
	}

	public function test_blocks_only_exact_wp_pusher_activation_while_core_is_active(): void {
		WpPusherCoexistencePolicy::block_wp_pusher_activation( 'wppusher-copy/wppusher.php' );
		$this->addToAssertionCount( 1 );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'cannot be activated while Booster is active' );
		WpPusherCoexistencePolicy::block_wp_pusher_activation( WpPusherCoexistencePolicy::WP_PUSHER_PLUGIN );
	}

	/** @return iterable<string, array{array<int, string>, array<string, int>, array<string, string>, ?string}> */
	public static function filter_active_provider(): iterable {
		$legacy = array( 'legacy-tool/legacy-tool.php' => 'Legacy Tool & Co.' );
		yield 'inactive' => array( array(), array(), array(), null );
		yield 'site-active' => array( array( 'legacy-tool/legacy-tool.php' ), array(), $legacy, 'while Legacy Tool & Co. is active' );
		yield 'network-active' => array( array(), array( 'legacy-tool/legacy-tool.php' => 1 ), $legacy, 'while Legacy Tool & Co. is active' );
		yield 'multiple' => array(
			array( WpPusherCoexistencePolicy::WP_PUSHER_PLUGIN ),
			array( 'legacy-tool/legacy-tool.php' => 1 ),
			array( WpPusherCoexistencePolicy::WP_PUSHER_PLUGIN => 'WP Pusher' ) + $legacy,
			'(WP Pusher, Legacy Tool & Co.)',
		);
	}

	/**
	 * @param array<int, string>    $site_active
	 * @param array<string, int>    $network_active
	 * @param array<string, string> $expected_conflicts
	 */
	#[DataProvider( 'filter_active_provider' )]
	public function test_filter_declared_conflict_enforces_mutations_and_worker(
		array $site_active,
		array $network_active,
		array $expected_conflicts,
		?string $expected_message
	): void {
		$GLOBALS['ran_booster_wp_pusher_conflicting_plugins_filter'] = static fn ( array $p ): array => $p + array( 'legacy-tool/legacy-tool.php' => '  Legacy Tool & Co.  ' );
		$GLOBALS['ran_booster_wp_pusher_active_plugins']             = $site_active;
		$GLOBALS['ran_booster_wp_pusher_network_plugins']            = $network_active;

		self::assertSame( $expected_conflicts, WpPusherCoexistencePolicy::active_conflicts() );
		self::assertSame( null !== $expected_message, WpPusherCoexistencePolicy::conflict_active() );

		$attempts = new DeploymentAttemptRepository(
			new AttemptRepositoryDatabase(),
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-07-19 00:00:00 UTC' ),
			static fn ( int $length ): string => str_repeat( 'a', $length ),
			$this->createStub( Database::class )
		);
		$worker   = new DeploymentWorker( $attempts, $this->createStub( DeploymentCoordinator::class ), new WordPressWorkerWakeup( $attempts ) );
		self::assertSame( null === $expected_message ? 'empty' : 'unavailable', $worker->run_once()['status'] );

		if ( null === $expected_message ) {
			PackageMutationGuard::assert_webhook_dispatch_allowed();
			return;
		}
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( $expected_message );
		PackageMutationGuard::assert_webhook_dispatch_allowed();
	}

	public function test_filter_validates_entries_ignores_booster_escapes_activation_and_caps_registry(): void {
		$exact_utf8 = str_repeat( 'é', 80 );

		$GLOBALS['ran_booster_wp_pusher_current_booster_basename']   = 'custom-booster/ran-booster.php';
		$GLOBALS['ran_booster_wp_pusher_active_plugins']             = array( 'ran-booster/ran-booster.php', 'custom-booster/ran-booster.php' );
		$GLOBALS['ran_booster_wp_pusher_conflicting_plugins_filter'] = static function () use ( $exact_utf8 ): array {
			$entries = array(
				0                                => 'Int Key',
				'wppusher/wppusher.php'          => 'Spoofed',
				'WPPusher/wppusher.php'          => 'Case Variant',
				'ran-booster/ran-booster.php'    => 'Booster',
				'custom-booster/ran-booster.php' => 'Custom Booster',
				'single-file.php'                => 'Single',
				'a/b/c.php'                      => 'Nested',
				'../evil/plugin.php'             => 'Traversal',
				'foo..bar/plugin.php'            => 'Dots',
				'evil\\plugin.php'               => 'Slash',
				'evil/plugin.PHP'                => 'Upper PHP',
				'con/plugin.php'                 => 'Reserved',
				'bad-label/empty.php'            => "\u{00A0}",
				'bad-label/ctrl.php'             => "A\nB",
				'bad-label/sep.php'              => "A\u{2028}B",
				'bad-label/html.php'             => '<script>x</script>',
				'bad-label/overlong.php'         => str_repeat( 'é', 81 ),
				'bad-label/bad-utf8.php'         => "\xFF\xFE",
				'legacy-tool/legacy-tool.php'    => 'Legacy Tool & Co.',
				'exact-utf8/plugin.php'          => $exact_utf8,
			);
			for ( $i = 1; $i <= 16; ++$i ) {
				$entries[ sprintf( 'cap-%02d/plugin.php', $i ) ] = sprintf( 'Cap %02d', $i );
			}
			return $entries;
		};

		$resolved = WpPusherCoexistencePolicy::conflicting_plugins();
		self::assertCount( 16, $resolved );
		self::assertSame( 'WP Pusher', $resolved[ WpPusherCoexistencePolicy::WP_PUSHER_PLUGIN ] );
		self::assertSame( $exact_utf8, $resolved['exact-utf8/plugin.php'] );
		self::assertArrayHasKey( 'cap-13/plugin.php', $resolved );
		self::assertArrayNotHasKey( 'cap-14/plugin.php', $resolved );
		self::assertArrayNotHasKey( 'bad-label/html.php', $resolved );
		self::assertFalse( WpPusherCoexistencePolicy::conflict_active() );
		WpPusherCoexistencePolicy::block_wp_pusher_activation( 'custom-booster/ran-booster.php' );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Legacy Tool &amp; Co. cannot be activated while Booster is active.' );
		WpPusherCoexistencePolicy::block_wp_pusher_activation( 'legacy-tool/legacy-tool.php' );
	}

	/** @return iterable<string, array{callable}> */
	public static function failing_filter_provider(): iterable {
		yield 'non-array' => array( static fn (): mixed => 'invalid' );
		yield 'RuntimeException' => array( static fn (): never => throw new RuntimeException( 'Broken.' ) );
		yield 'Error' => array( static fn (): never => throw new \TypeError( 'Fatal.' ) );
	}

	#[DataProvider( 'failing_filter_provider' )]
	public function test_failing_filter_fails_safe_and_preserves_wp_pusher( callable $filter ): void {
		$GLOBALS['ran_booster_wp_pusher_conflicting_plugins_filter'] = $filter;
		$GLOBALS['ran_booster_wp_pusher_active_plugins']             = array( WpPusherCoexistencePolicy::WP_PUSHER_PLUGIN );

		self::assertSame( array( WpPusherCoexistencePolicy::WP_PUSHER_PLUGIN => 'WP Pusher' ), WpPusherCoexistencePolicy::active_conflicts() );
		self::assertTrue( WpPusherCoexistencePolicy::conflict_active() );
	}

	/** @return iterable<string, array{mixed, string, bool, ?string}> */
	public static function notice_scenario_provider(): iterable {
		yield 'inactive' => array( array(), 'toplevel_page_ran-booster', true, null );
		yield 'non-booster screen' => array( array( WpPusherCoexistencePolicy::WP_PUSHER_PLUGIN ), 'plugins', true, null );
		yield 'unauthorized' => array( array( WpPusherCoexistencePolicy::WP_PUSHER_PLUGIN ), 'toplevel_page_ran-booster', false, null );
		yield 'wp pusher active' => array( array( WpPusherCoexistencePolicy::WP_PUSHER_PLUGIN ), 'booster_page_ran-booster-plugins', true, 'WP Pusher and Booster are both active.' );
		yield 'single filter escaped' => array( array( 'legacy-tool/legacy-tool.php' ), 'booster_page_ran-booster-transporter', true, 'Legacy &amp; &quot;Deploy&quot; Tool and Booster are both active.' );
		yield 'multi filter escaped' => array( array( WpPusherCoexistencePolicy::WP_PUSHER_PLUGIN, 'legacy-tool/legacy-tool.php' ), 'toplevel_page_ran-booster', true, 'Conflicting deployment plugins (WP Pusher, Legacy &amp; &quot;Deploy&quot; Tool)' );
		yield 'malformed fails closed' => array( 'malformed', 'toplevel_page_ran-booster', true, 'could not verify the list of active WordPress plugins' );
	}

	#[DataProvider( 'notice_scenario_provider' )]
	public function test_coexistence_notice_visibility_persistence_and_escaping(
		mixed $active_plugins,
		string $screen_id,
		bool $allowed,
		?string $expected_text
	): void {
		$GLOBALS['ran_booster_repository_admin_allowed']             = $allowed;
		$GLOBALS['ran_booster_wp_pusher_active_plugins']             = $active_plugins;
		$GLOBALS['ran_booster_wp_pusher_conflicting_plugins_filter'] = static fn ( array $p ): array => $p + array( 'legacy-tool/legacy-tool.php' => 'Legacy & "Deploy" Tool' );

		$booster = new Booster();
		ob_start();
		$booster->render_coexistence_notice( $screen_id );
		$booster->render_coexistence_notice( $screen_id );
		$html = (string) ob_get_clean();

		if ( null === $expected_text ) {
			self::assertSame( '', $html );
			return;
		}
		self::assertSame( 1, substr_count( $html, 'data-ran-booster-coexistence-notice' ) );
		self::assertStringNotContainsString( 'is-dismissible', $html );
		self::assertStringContainsString( $expected_text, $html );
		self::assertStringNotContainsString( 'Legacy & "Deploy"', $html );
		self::assertStringContainsString( 'href="https://example.test/wp-admin/plugins.php">', $html );
	}

	public function test_init_buffers_coexistence_notice_into_booster_shell(): void {
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( WpPusherCoexistencePolicy::WP_PUSHER_PLUGIN );
		( new Booster() )->init();

		$hooks = array_values( array_filter( $GLOBALS['ran_booster_runtime_actions'], static fn ( array $a ): bool => 'admin_notices' === $a['hook'] ) );
		$hook  = end( $hooks );
		self::assertIsArray( $hook );

		ob_start();
		( $hook['callback'] )();
		self::assertSame( '', (string) ob_get_clean() );

		ob_start();
		BoosterNoticeScope::render_shell_notices();
		self::assertSame( 1, substr_count( (string) ob_get_clean(), 'data-ran-booster-coexistence-notice' ) );
	}
}
