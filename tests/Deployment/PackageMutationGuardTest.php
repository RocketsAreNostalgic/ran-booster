<?php

declare(strict_types=1);

namespace RAN\Tests\Deployment;

require_once __DIR__ . '/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Portability/WpPusherCoexistenceWordPressFunctions.php';

use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentCheckFailure;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\PackageMutationGuard;
use RuntimeException;

final class PackageMutationGuardTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_package_mutation_guard_contexts']  = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts'],
			$GLOBALS['ran_booster_wp_pusher_active_plugins']
		);
	}

	public function test_multisite_rejects_every_manual_package_action(): void {
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = true;

		foreach ( array( 'install-plugin', 'install-theme', 'edit-plugin', 'edit-theme', 'update-plugin', 'update-theme', 'unlink-plugin', 'unlink-theme', 'unlink-delete-plugin', 'unlink-delete-theme' ) as $action ) {
			try {
				PackageMutationGuard::assert_admin_action_allowed( action: $action, request: array() );
				self::fail( 'Expected multisite package operations to be rejected.' );
			} catch ( RuntimeException $exception ) {
				self::assertSame(
					'RAN Booster managed operations are unavailable on WordPress Multisite.',
					$exception->getMessage()
				);
			}
		}
	}

	public function test_only_the_exact_booster_plugin_file_is_rejected(): void {
		foreach ( array( 'ran-booster/ran-booster.php', 'ran-booster\\ran-booster.php' ) as $identifier ) {
			try {
				PackageMutationGuard::assert_admin_action_allowed( 'update-plugin', array( 'file' => $identifier ) );
				self::fail( 'Expected Booster to reject its exact plugin file.' );
			} catch ( RuntimeException $exception ) {
				self::assertStringContainsString( 'own plugin files', $exception->getMessage() );
			}
		}
	}

	public function test_active_wp_pusher_blocks_package_mutations(): void {
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Deactivate WP Pusher' );
		PackageMutationGuard::assert_webhook_dispatch_allowed();
	}

	public function test_similar_plugin_file_names_remain_allowed(): void {
		PackageMutationGuard::assert_bulk_admin_allowed( package_type: 'plugin', identifiers: array( 'other/plugin.php' ) );

		foreach ( array( 'ran-booster/ran-booster-extra.php', 'ran-booster-extra/ran-booster.php', 'other/ran-booster.php' ) as $identifier ) {
			PackageMutationGuard::assert_admin_action_allowed( 'update-plugin', array( 'file' => $identifier ) );
		}

		$this->addToAssertionCount( 1 );
	}

	public function test_installed_plugin_link_guard_rejects_only_the_exact_booster_file(): void {
		$this->expectException( RuntimeException::class );
		PackageMutationGuard::assert_plugin_file_allowed( 'ran-booster/ran-booster.php' );
	}

	public function test_installed_plugin_link_guard_allows_a_similar_name(): void {
		PackageMutationGuard::assert_plugin_file_allowed( 'ran-booster-extra/ran-booster.php' );

		$this->addToAssertionCount( 1 );
	}

	public function test_target_cap_allows_sixty_four_targets_and_rejects_the_sixty_fifth(): void {
		PackageMutationGuard::assert_deployment_target_count( 64 );
		$this->expectException( RuntimeException::class );
		PackageMutationGuard::assert_deployment_target_count( 65 );
	}

	public function test_filesystem_mutation_requires_the_word_press_policy_to_allow_booster(): void {
		PackageMutationGuard::assert_filesystem_mutation_allowed();
		self::assertSame( array( 'ran-booster' ), $GLOBALS['ran_booster_package_mutation_guard_contexts'] );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		try {
			PackageMutationGuard::assert_filesystem_mutation_allowed();
			self::fail( 'Disabled WordPress file modifications must refuse the mutation.' );
		} catch ( DeploymentCheckFailure $failure ) {
			// A closed code, so the administrator sees its copy instead of the generic notice.
			self::assertSame( DeploymentOutcome::CODE_DEPLOYMENT_FILE_MODS_DISABLED, $failure->outcome_code );
			self::assertInstanceOf( RuntimeException::class, $failure );
		}
	}

	public function test_only_a_plugin_folder_that_folds_to_booster_is_booster_folder(): void {
		self::assertTrue( PackageMutationGuard::is_booster_folder( 'plugin', 'ran-booster' ) );
		self::assertTrue( PackageMutationGuard::is_booster_folder( 'plugin', 'RAN-Booster' ) );
		self::assertFalse( PackageMutationGuard::is_booster_folder( 'plugin', 'ran-booster-pro' ) );
		self::assertFalse( PackageMutationGuard::is_booster_folder( 'theme', 'ran-booster' ) );
	}

	public function test_any_entry_at_a_plugin_install_destination_counts_as_existing(): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/ran-booster-guard-plugins' );
		}
		$root = (string) constant( 'WP_PLUGIN_DIR' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Provide the disposable plugin root when no earlier suite did.
		self::assertTrue( is_dir( $root ) || mkdir( $root, 0700, true ) );
		$prefix  = 'ran-booster-guard-' . bin2hex( random_bytes( 6 ) );
		$entries = array(
			'folder' => $prefix . '-folder',
			'file'   => $prefix . '-file',
			'link'   => $prefix . '-link',
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable empty folder owned by this test.
		mkdir( $root . '/' . $entries['folder'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable file owned by this test.
		file_put_contents( $root . '/' . $entries['file'], '' );
		symlink( $root . '/' . $prefix . '-missing', $root . '/' . $entries['link'] );
		try {
			foreach ( $entries as $kind => $folder ) {
				self::assertTrue( PackageMutationGuard::install_destination_exists( 'plugin', $folder ), $kind );
			}
			self::assertFalse( PackageMutationGuard::install_destination_exists( 'plugin', $prefix . '-absent' ) );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable folder owned by this test.
			rmdir( $root . '/' . $entries['folder'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable entries owned by this test.
			unlink( $root . '/' . $entries['file'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable entries owned by this test.
			unlink( $root . '/' . $entries['link'] );
		}
	}

	public function test_mixed_case_plugin_destination_entries_collide_on_case_sensitive_scan(): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/ran-booster-guard-plugins' );
		}
		$root = (string) constant( 'WP_PLUGIN_DIR' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Provide the disposable plugin root when no earlier suite did.
		self::assertTrue( is_dir( $root ) || mkdir( $root, 0700, true ) );
		$prefix  = 'Ran-Booster-Case-' . bin2hex( random_bytes( 6 ) );
		$entries = array(
			'folder' => $prefix . '-Folder',
			'file'   => $prefix . '-File',
			'link'   => $prefix . '-Link',
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable mixed-case folder owned by this test.
		mkdir( $root . '/' . $entries['folder'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable mixed-case file owned by this test.
		file_put_contents( $root . '/' . $entries['file'], '' );
		symlink( $root . '/' . $prefix . '-Missing', $root . '/' . $entries['link'] );
		$scan = new \ReflectionMethod( PackageMutationGuard::class, 'directory_has_colliding_entry' );
		try {
			foreach ( $entries as $kind => $entry ) {
				$lower = strtolower( $entry );
				self::assertTrue( PackageMutationGuard::install_destination_exists( 'plugin', $lower ), $kind );
				// Exercise the directory scan directly so case-insensitive hosts also verify the ext4 code path.
				self::assertTrue( (bool) $scan->invoke( null, $root, $lower ), 'scan ' . $kind );
			}
			self::assertFalse( PackageMutationGuard::install_destination_exists( 'plugin', strtolower( $prefix ) . '-folder-extra' ) );
			self::assertFalse( (bool) $scan->invoke( null, $root, strtolower( $prefix ) . '-folder-extra' ) );
			self::assertFalse( (bool) $scan->invoke( null, $root, strtolower( $prefix ) . '-absent' ) );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable folder owned by this test.
			rmdir( $root . '/' . $entries['folder'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable entries owned by this test.
			unlink( $root . '/' . $entries['file'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable entries owned by this test.
			unlink( $root . '/' . $entries['link'] );
		}
	}
}
