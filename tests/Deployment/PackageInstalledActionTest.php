<?php

declare(strict_types=1);

namespace RAN\Tests\Deployment;

require_once __DIR__ . '/DeploymentCoordinatorWordPressFunctions.php';
require_once __DIR__ . '/../Support/PackageInstalledActionRecorder.php';
require_once __DIR__ . '/../Support/CapturesBoosterLog.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\PackageInstalledAction;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;

final class PackageInstalledActionTest extends TestCase {
	use CapturesBoosterLog;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		Recorder::reset();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		Recorder::reset();
		$this->stop_log_capture();
	}

	public function test_a_branch_plugin_context_names_its_package_source_and_commit_only(): void {
		PackageInstalledAction::announce( 'plugin', 'example/example.php', 'branch', 'push', '2.0.0', '1.0.0', 'main', str_repeat( 'a', 40 ), 'v9.9.9' );

		self::assertSame(
			array(
				array(
					'package_type'     => 'plugin',
					'identifier'       => 'example/example.php',
					'slug'             => 'example',
					'path'             => rtrim( WP_PLUGIN_DIR, '/\\' ) . '/example',
					'source'           => 'branch',
					'trigger'          => 'push',
					'version'          => '2.0.0',
					'previous_version' => '1.0.0',
					'branch'           => 'main',
					'commit'           => str_repeat( 'a', 40 ),
					'release_tag'      => null,
				),
			),
			Recorder::fired()
		);
	}

	public function test_a_release_theme_context_names_its_tag_and_never_branch_facts(): void {
		PackageInstalledAction::announce( 'theme', 'example-theme', 'release_asset', 'update', '3.1.0', null, 'main', str_repeat( 'b', 40 ), 'v3.1.0' );

		$context = Recorder::fired()[0] ?? array();
		self::assertSame( 'theme', $context['package_type'] );
		self::assertSame( 'example-theme', $context['slug'] );
		self::assertSame( rtrim( Recorder::theme_root( 'example-theme' ), '/\\' ) . '/example-theme', $context['path'] );
		self::assertSame( 'release_asset', $context['source'] );
		self::assertNull( $context['previous_version'] );
		self::assertNull( $context['branch'] );
		self::assertNull( $context['commit'] );
		self::assertSame( 'v3.1.0', $context['release_tag'] );
	}

	/** @return iterable<string, array{string, string, string, string}> */
	public static function refused_contexts(): iterable {
		yield 'unknown type' => array( 'mu-plugin', 'example/example.php', 'branch', 'manual' );
		yield 'unknown source' => array( 'plugin', 'example/example.php', 'zip', 'manual' );
		yield 'legacy releases source' => array( 'plugin', 'example/example.php', 'releases', 'manual' );
		yield 'unknown trigger' => array( 'plugin', 'example/example.php', 'branch', 'cron' );
		yield 'legacy reinstall trigger' => array( 'plugin', 'example/example.php', 'branch', 'reinstall' );
		yield 'single-file plugin' => array( 'plugin', 'example.php', 'branch', 'manual' );
		yield 'control character' => array( 'theme', "example\ntheme", 'release_asset', 'manual' );
	}

	#[DataProvider( 'refused_contexts' )]
	public function test_a_context_outside_the_contract_fires_nothing( string $type, string $identifier, string $source, string $trigger ): void {
		PackageInstalledAction::announce( $type, $identifier, $source, $trigger, '1.0.0', null );

		self::assertSame( array(), Recorder::fired() );
	}

	public function test_values_that_fail_the_screen_are_omitted_without_suppressing_the_action(): void {
		PackageInstalledAction::announce( 'plugin', 'example/example.php', 'branch', 'manual', "1.0\n", str_repeat( 'v', 256 ), '', 'refs/heads/main' );

		$context = Recorder::fired()[0] ?? array();
		self::assertNull( $context['version'] );
		self::assertNull( $context['previous_version'] );
		self::assertNull( $context['branch'] );
		self::assertNull( $context['commit'] );
	}

	public function test_a_throwing_listener_is_logged_by_class_and_leaves_the_caller_and_filter_stack_intact(): void {
		$this->start_log_capture();
		$seen = 0;
		Recorder::listen(
			static function () use ( &$seen ): void {
				++$seen;
				throw new \DomainException( 'token=listener-secret-sentinel', 13 );
			}
		);
		$stack = $GLOBALS['wp_current_filter'] ?? array();

		PackageInstalledAction::announce( 'plugin', 'example/example.php', 'branch', 'manual', '2.0.0', null, 'main', str_repeat( 'a', 40 ) );

		self::assertSame( 1, $seen );
		self::assertSame( $stack, $GLOBALS['wp_current_filter'] ?? array() );
		$lines = implode( "\n", $this->captured_log_lines() );
		self::assertStringContainsString( 'package installed listener failed', $lines );
		self::assertStringContainsString( 'DomainException', $lines );
		self::assertStringContainsString( '"exception_code":"13"', $lines );
		self::assertStringNotContainsString( 'listener-secret-sentinel', $lines );
	}

	public function test_a_listener_whose_nested_hook_throws_leaves_the_filter_stack_as_it_found_it(): void {
		$this->start_log_capture();
		Recorder::listen(
			static function (): void {
				\RAN\Deployment\do_action( 'example_nested_build_hook' );
			}
		);
		\RAN\Deployment\add_action(
			'example_nested_build_hook',
			static function (): void {
				throw new \RuntimeException( 'nested failure', 7 );
			}
		);
		$GLOBALS['wp_current_filter'] = array( 'outer_hook' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- No WordPress runtime is loaded; the test owns the filter stack.

		PackageInstalledAction::announce( 'plugin', 'example/example.php', 'branch', 'manual', '2.0.0', null );

		self::assertSame( array( 'outer_hook' ), $GLOBALS['wp_current_filter'] );
		self::assertStringContainsString( '"exception_code":"7"', implode( "\n", $this->captured_log_lines() ) );
		unset( $GLOBALS['wp_current_filter'], $GLOBALS['ran_booster_package_installed_listeners']['example_nested_build_hook'] );
	}

	public function test_an_automatic_update_that_is_no_longer_installed_when_wordpress_deletes_its_lock_fires_nothing(): void {
		$this->start_log_capture();
		PackageInstalledAction::announce_after_wordpress_lock(
			array(
				'type'             => 'plugin',
				'identifier'       => 'example/example.php',
				'source'           => 'release_asset',
				'trigger'          => 'update',
				'version'          => '2.0.0',
				'previous_version' => '1.0.0',
			),
			static fn (): bool => false
		);

		Recorder::delete_option( 'auto_updater.lock' );
		$fired = Recorder::fired();

		self::assertSame( array(), $fired );
		$lines = implode( "\n", $this->captured_log_lines() );
		self::assertStringContainsString( 'package installed action withheld', $lines );
		self::assertStringContainsString( '"outcome_code":"install_not_kept"', $lines );
	}

	public function test_an_automatic_update_waits_for_wordpress_to_delete_its_lock_and_fires_once(): void {
		PackageInstalledAction::announce_after_wordpress_lock(
			array(
				'type'             => 'plugin',
				'identifier'       => 'example/example.php',
				'source'           => 'release_asset',
				'trigger'          => 'update',
				'version'          => '2.0.0',
				'previous_version' => '1.0.0',
				'release_tag'      => 'v2.0.0',
			),
			static fn (): bool => true
		);

		$while_locked = Recorder::fired();
		Recorder::delete_option( 'some_other_option' );
		$other_option = Recorder::fired();
		Recorder::delete_option( 'auto_updater.lock' );
		Recorder::delete_option( 'auto_updater.lock' );
		$fired = Recorder::fired();

		self::assertSame( array(), $while_locked );
		self::assertSame( array(), $other_option );
		self::assertCount( 1, $fired );
		self::assertSame( 'update', $fired[0]['trigger'] );
		self::assertSame( 'v2.0.0', $fired[0]['release_tag'] );
	}
}
