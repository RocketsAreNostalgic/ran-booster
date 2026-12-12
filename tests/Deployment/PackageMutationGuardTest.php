<?php

declare(strict_types=1);

namespace RAN\Tests\Deployment;

require_once __DIR__ . '/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Portability/WpPusherCoexistenceWordPressFunctions.php';

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentCheckFailure;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\PackageSnapshotMatcher;
use RAN\ManagedRepository;
use RAN\PackageOperation;
use RAN\PackageSource;
use RAN\Plugin;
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
					'Booster managed operations are unavailable on WordPress Multisite.',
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

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_install_destination_state_returns_null_for_unreadable_plugin_root_containing_partial_directory(): void {
		$root = sys_get_temp_dir() . '/ran-booster-guard-unreadable-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable plugin root owned by this isolated test.
		self::assertTrue( mkdir( $root, 0700, true ) );
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', $root );
		}
		$partial = $root . '/partial-plugin';
		try {
			self::assertFalse( PackageMutationGuard::install_destination_state( 'plugin', 'partial-plugin' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable partial directory owned by this isolated test.
			self::assertTrue( mkdir( $partial, 0700, true ) );
			self::assertTrue( PackageMutationGuard::install_destination_state( 'plugin', 'partial-plugin' ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Make plugin root unreadable and unsearchable.
			self::assertTrue( chmod( $root, 0000 ) );
			if ( is_readable( $root ) ) {
				self::markTestSkipped( 'chmod 0000 remains readable under the current user (e.g. root).' );
			}
			self::assertNull( PackageMutationGuard::install_destination_state( 'plugin', 'partial-plugin' ) );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore permissions before cleanup.
			chmod( $root, 0700 );
			if ( is_dir( $partial ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable partial directory.
				rmdir( $partial );
			}
			if ( is_dir( $root ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable plugin root.
				rmdir( $root );
			}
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

	public function test_pre_install_blocker_enforces_shared_local_checks_in_priority_order(): void {
		$maintenance = sys_get_temp_dir() . '/ran-booster-guard-maint-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable maintenance fixture owned by this test.
		file_put_contents( $maintenance, '<?php $upgrading = time();' );
		$dangling = sys_get_temp_dir() . '/ran-booster-guard-dangling-' . bin2hex( random_bytes( 6 ) );
		symlink( sys_get_temp_dir() . '/ran-booster-missing-' . bin2hex( random_bytes( 6 ) ), $dangling );
		try {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
			self::assertSame(
				'file_mods_disabled',
				PackageMutationGuard::pre_install_blocker( 'plugin', 'RAN-Booster', PackageSource::RELEASE_ASSET, 'ran-booster/ran-booster.php', check_file_mods: true, check_destination: true, destination_exists: static fn (): bool => true, unresolved_attempt: static fn (): bool => true, check_maintenance: true, maintenance_path: $maintenance )
			);
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

			self::assertSame(
				'self_update_blocked',
				PackageMutationGuard::pre_install_blocker( 'plugin', 'RAN-Booster', PackageSource::RELEASE_ASSET, 'RAN-Booster/other.php', check_file_mods: true, check_destination: true, destination_exists: static fn (): bool => true, unresolved_attempt: static fn (): bool => true, check_maintenance: true, maintenance_path: $maintenance )
			);
			self::assertSame(
				'self_update_blocked',
				PackageMutationGuard::pre_install_blocker( 'plugin', 'other', PackageSource::RELEASE_ASSET, 'ran-booster/ran-booster.php' )
			);
			self::assertSame(
				'destination_exists',
				PackageMutationGuard::pre_install_blocker( 'plugin', 'example', PackageSource::RELEASE_ASSET, 'example/example.php', check_destination: true, destination_exists: static fn (): bool => true, unresolved_attempt: static fn (): bool => true, check_maintenance: true, maintenance_path: $maintenance )
			);
			self::assertSame(
				'unresolved_attempt',
				PackageMutationGuard::pre_install_blocker( 'plugin', 'example', PackageSource::RELEASE_ASSET, 'example/example.php', check_destination: true, destination_exists: static fn (): bool => false, unresolved_attempt: static fn (): bool => true, check_maintenance: true, maintenance_path: $maintenance )
			);
			self::assertSame(
				'maintenance_active',
				PackageMutationGuard::pre_install_blocker( 'plugin', 'example', PackageSource::RELEASE_ASSET, 'example/example.php', check_destination: true, destination_exists: static fn (): bool => false, unresolved_attempt: static fn (): bool => false, check_maintenance: true, maintenance_path: $maintenance )
			);
			self::assertTrue( PackageMutationGuard::maintenance_active( $dangling ) );
			self::assertNull(
				PackageMutationGuard::pre_install_blocker( 'plugin', 'example', PackageSource::RELEASE_ASSET, 'example/example.php', check_file_mods: true, check_destination: true, destination_exists: static fn (): bool => false, unresolved_attempt: static fn (): bool => false, check_maintenance: true, maintenance_path: $maintenance . '-absent' )
			);
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable maintenance fixtures owned by this test.
			unlink( $maintenance );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable maintenance fixtures owned by this test.
			unlink( $dangling );
		}
	}

	public function test_package_snapshot_matcher_matches_and_rejects_every_field_across_all_three_shapes(): void {
		$token     = 'gh:42:11111111-1111-4111-8111-111111111111';
		$alt_token = 'gh:42:22222222-2222-4222-8222-222222222222';
		$package   = Plugin::from_wp_array(
			'example/example.php',
			array(
				'Name'        => 'Example',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Example',
				'AuthorName'  => '',
			)
		);
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', '42', 'main', true, 'cred-1' ) );
		$package->set_subdirectory( 'plugins/example' );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		$package->set_source( PackageSource::BRANCH, 3 );
		$package->set_adoption_token( $token );

		$operation_input = array(
			'file'                            => 'example/example.php',
			'repository'                      => 'owner/example',
			'expected_provider'               => 'gh',
			'expected_provider_repository_id' => '42',
			'expected_repository'             => 'owner/example',
			'expected_branch'                 => 'main',
			'expected_credential_id'          => 'cred-1',
			'expected_subdirectory'           => 'plugins/example',
			'expected_private'                => '1',
			'expected_package_slug'           => 'example',
			'expected_deployment_policy'      => 'manual',
			'expected_source'                 => 'branch',
			'expected_adoption_token'         => $token,
			'expected_source_revision'        => '3',
		);
		$operation       = PackageOperation::from_input( 'update-plugin', $operation_input );
		$request         = new DeploymentRequest( 'owner/example', 'cred-1', true, 'main', 'example', 'plugins/example', DeploymentPolicy::MANUAL, 7, 1048576, 'example/example.php', $token );
		$data            = array(
			'provider'                => 'gh',
			'provider_repository_id'  => '42',
			'package_source'          => 'branch',
			'package_source_revision' => 3,
		);
		$row             = (object) array(
			'package'                => 'example/example.php',
			'adoption_token'         => $token,
			'provider'               => 'gh',
			'provider_repository_id' => '42',
			'repository'             => 'owner/example',
			'branch'                 => 'main',
			'private'                => '1',
			'credential_id'          => 'cred-1',
			'subdirectory'           => 'plugins/example',
			'deployment_policy'      => 'manual',
			'source'                 => 'branch',
			'source_revision'        => '3',
		);

		self::assertTrue( PackageSnapshotMatcher::matches_operation( $operation, $package ) );
		self::assertTrue( PackageSnapshotMatcher::matches_attempt( $package, $data, $request ) );
		self::assertTrue( PackageSnapshotMatcher::matches_database_row( $row, 'gh', '42', $request, 'branch', 3 ) );

		$operation_mutations = array(
			'expected_provider'               => 'bb',
			'expected_provider_repository_id' => '99',
			'expected_repository'             => 'owner/other',
			'expected_branch'                 => 'develop',
			'expected_credential_id'          => 'cred-2',
			'expected_subdirectory'           => 'plugins/other',
			'expected_private'                => '0',
			'expected_package_slug'           => 'other',
			'expected_deployment_policy'      => 'automatic',
			'expected_source'                 => 'release_asset',
			'expected_adoption_token'         => $alt_token,
			'expected_source_revision'        => '4',
		);
		foreach ( $operation_mutations as $field => $mutated_value ) {
			$mutated_operation = PackageOperation::from_input( 'update-plugin', array( $field => $mutated_value ) + $operation_input );
			self::assertFalse( PackageSnapshotMatcher::matches_operation( $mutated_operation, $package ), 'operation field ' . $field );
		}

		$attempt_mutations = array(
			'installed_identifier'    => array( $data, new DeploymentRequest( 'owner/example', 'cred-1', true, 'main', 'example', 'plugins/example', DeploymentPolicy::MANUAL, 7, 1048576, 'example/other.php', $token ) ),
			'adoption_token'          => array( $data, new DeploymentRequest( 'owner/example', 'cred-1', true, 'main', 'example', 'plugins/example', DeploymentPolicy::MANUAL, 7, 1048576, 'example/example.php', $alt_token ) ),
			'provider'                => array( array( 'provider' => 'bb' ) + $data, $request ),
			'provider_repository_id'  => array( array( 'provider_repository_id' => '99' ) + $data, $request ),
			'repository'              => array( $data, new DeploymentRequest( 'owner/other', 'cred-1', true, 'main', 'example', 'plugins/example', DeploymentPolicy::MANUAL, 7, 1048576, 'example/example.php', $token ) ),
			'branch'                  => array( $data, new DeploymentRequest( 'owner/example', 'cred-1', true, 'develop', 'example', 'plugins/example', DeploymentPolicy::MANUAL, 7, 1048576, 'example/example.php', $token ) ),
			'credential_id'           => array( $data, new DeploymentRequest( 'owner/example', 'cred-2', true, 'main', 'example', 'plugins/example', DeploymentPolicy::MANUAL, 7, 1048576, 'example/example.php', $token ) ),
			'subdirectory'            => array( $data, new DeploymentRequest( 'owner/example', 'cred-1', true, 'main', 'example', 'plugins/other', DeploymentPolicy::MANUAL, 7, 1048576, 'example/example.php', $token ) ),
			'private'                 => array( $data, new DeploymentRequest( 'owner/example', 'cred-1', false, 'main', 'example', 'plugins/example', DeploymentPolicy::MANUAL, 7, 1048576, 'example/example.php', $token ) ),
			'package_slug'            => array( $data, new DeploymentRequest( 'owner/example', 'cred-1', true, 'main', 'other', 'plugins/example', DeploymentPolicy::MANUAL, 7, 1048576, 'example/example.php', $token ) ),
			'deployment_policy'       => array( $data, new DeploymentRequest( 'owner/example', 'cred-1', true, 'main', 'example', 'plugins/example', DeploymentPolicy::AUTOMATIC, 7, 1048576, 'example/example.php', $token ) ),
			'package_source'          => array( array( 'package_source' => 'release_asset' ) + $data, $request ),
			'package_source_revision' => array( array( 'package_source_revision' => 4 ) + $data, $request ),
		);
		foreach ( $attempt_mutations as $field => list( $mutated_data, $mutated_request ) ) {
			self::assertFalse( PackageSnapshotMatcher::matches_attempt( $package, $mutated_data, $mutated_request ), 'attempt field ' . $field );
		}

		$row_mutations = array(
			'package'                => 'example/other.php',
			'adoption_token'         => $alt_token,
			'provider'               => 'bb',
			'provider_repository_id' => '99',
			'repository'             => 'owner/other',
			'branch'                 => 'develop',
			'private'                => '0',
			'credential_id'          => 'cred-2',
			'subdirectory'           => 'plugins/other',
			'deployment_policy'      => 'automatic',
			'source'                 => 'release_asset',
			'source_revision'        => '4',
		);
		foreach ( $row_mutations as $column => $mutated_value ) {
			$mutated_row            = clone $row;
			$mutated_row->{$column} = $mutated_value;
			self::assertFalse( PackageSnapshotMatcher::matches_database_row( $mutated_row, 'gh', '42', $request, 'branch', 3 ), 'row column ' . $column );
		}
	}

	public function test_is_package_active_reads_raw_plugin_and_theme_options(): void {
		$previous = $GLOBALS['ran_booster_prospective_options'] ?? null;
		try {
			$GLOBALS['ran_booster_prospective_options'] = array(
				'active_plugins' => array( 'active-plugin/active-plugin.php' ),
				'stylesheet'     => 'child-theme',
				'template'       => 'parent-theme',
			);
			self::assertTrue( PackageMutationGuard::is_package_active( 'plugin', 'active-plugin/active-plugin.php' ) );
			self::assertFalse( PackageMutationGuard::is_package_active( 'plugin', 'inactive-plugin/inactive-plugin.php' ) );
			self::assertTrue( PackageMutationGuard::is_package_active( 'theme', 'child-theme' ) );
			self::assertTrue( PackageMutationGuard::is_package_active( 'theme', 'parent-theme' ) );
			self::assertFalse( PackageMutationGuard::is_package_active( 'theme', 'other-theme' ) );
		} finally {
			if ( null === $previous ) {
				unset( $GLOBALS['ran_booster_prospective_options'] );
			} else {
				$GLOBALS['ran_booster_prospective_options'] = $previous;
			}
		}
	}
}
