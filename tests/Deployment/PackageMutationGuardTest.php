<?php
/**
 * Unit tests for PackageMutationGuard runtime, filesystem, and PackageSnapshotMatcher guards.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

require_once __DIR__ . '/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Portability/WpPusherCoexistenceWordPressFunctions.php';

use PHPUnit\Framework\Attributes\{After, Before, DataProvider, PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\{ManagedRepository, PackageOperation, PackageSource, Plugin};
use RAN\Deployment\{DeploymentCheckFailure, DeploymentOutcome, DeploymentPolicy, DeploymentRequest, PackageMutationGuard, PackageSnapshotMatcher};
use RAN\Tests\Support\{AssertsExceptions, TempDirectoryTrait};
use ReflectionMethod;
use RuntimeException;

/** Verifies PackageMutationGuard safety checks and PackageSnapshotMatcher field parity. */
final class PackageMutationGuardTest extends TestCase {

	use AssertsExceptions;
	use TempDirectoryTrait;

	private const ADOPTION_TOKEN     = 'gh:42:11111111-1111-4111-8111-111111111111';
	private const ALT_ADOPTION_TOKEN = 'gh:42:22222222-2222-4222-8222-222222222222';

	#[Before]
	protected function set_up_guard_stubs(): void {
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_package_mutation_guard_contexts']  = array();
	}

	#[After]
	protected function reset_guard_stubs(): void {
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
			self::assert_throws(
				RuntimeException::class,
				static fn () => PackageMutationGuard::assert_admin_action_allowed( action: $action, request: array() ),
				'Expected multisite package operations to be rejected: ' . $action,
				'Booster managed operations are unavailable on WordPress Multisite.'
			);
		}
	}

	public function test_only_the_exact_booster_plugin_file_is_rejected(): void {
		foreach ( array( 'edit-plugin', 'update-plugin', 'unlink-delete-plugin' ) as $action ) {
			foreach ( array(
				'ran-booster/ran-booster.php',
				'ran-booster\\ran-booster.php',
				'ran-booster-bitbucket/ran-booster-bitbucket.php',
				'ran-booster-bitbucket\\ran-booster-bitbucket.php',
				'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php',
			) as $identifier ) {
				$exception = self::assert_throws(
					RuntimeException::class,
					static fn () => PackageMutationGuard::assert_admin_action_allowed( $action, array( 'file' => $identifier ) ),
					'Expected Booster to reject Core and listed extension plugin files for ' . $action . ': ' . $identifier
				);
				self::assertStringContainsString( 'own plugin files', $exception->getMessage() );
			}
		}

		// Non-destructive unlink-plugin allows removing pre-existing managed extension records while keeping Core blocked.
		PackageMutationGuard::assert_admin_action_allowed( 'unlink-plugin', array( 'file' => 'ran-booster-bitbucket/ran-booster-bitbucket.php' ) );
		PackageMutationGuard::assert_admin_action_allowed( 'unlink-plugin', array( 'file' => 'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php' ) );
		PackageMutationGuard::assert_core_plugin_file_allowed( 'ran-booster-bitbucket/ran-booster-bitbucket.php' );
		self::assert_throws(
			RuntimeException::class,
			static fn () => PackageMutationGuard::assert_admin_action_allowed( 'unlink-plugin', array( 'file' => 'ran-booster/ran-booster.php' ) ),
			'Expected unlink-plugin to keep rejecting Booster Core.'
		);

		self::assertTrue( PackageMutationGuard::is_booster_extension_plugin_file( 'ran-booster-bitbucket/ran-booster-bitbucket.php' ) );
		self::assertTrue( PackageMutationGuard::is_booster_extension_plugin_file( 'ran-booster-bitbucket\\ran-booster-bitbucket.php' ) );
		self::assertTrue( PackageMutationGuard::is_booster_extension_plugin_file( 'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php' ) );
		self::assertFalse( PackageMutationGuard::is_booster_extension_plugin_file( 'ran-booster/ran-booster.php' ) );
		self::assertFalse( PackageMutationGuard::is_booster_extension_plugin_file( 'ran-booster-pro/ran-booster-pro.php' ) );
		self::assertFalse( PackageMutationGuard::is_booster_extension_plugin_file( null ) );
		self::assertTrue( PackageMutationGuard::is_protected_plugin_file( 'ran-booster/ran-booster.php' ) );
		self::assertTrue( PackageMutationGuard::is_protected_plugin_file( 'ran-booster-bitbucket/ran-booster-bitbucket.php' ) );
		self::assertTrue( PackageMutationGuard::is_protected_plugin_identifier( 'RAN-Booster-Bitbucket/other.php' ) );
		self::assertFalse( PackageMutationGuard::is_protected_plugin_identifier( 'ran-booster-pro/ran-booster-pro.php' ) );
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
		PackageMutationGuard::assert_plugin_file_allowed( 'ran-booster-extra/ran-booster.php' );
		$exception = self::assert_throws(
			RuntimeException::class,
			static fn () => PackageMutationGuard::assert_plugin_file_allowed( 'ran-booster/ran-booster.php' ),
			'Expected exact Booster plugin file to be rejected.'
		);
		self::assertStringContainsString( 'own plugin files', $exception->getMessage() );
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

		$failure = self::assert_throws(
			DeploymentCheckFailure::class,
			static fn () => PackageMutationGuard::assert_filesystem_mutation_allowed(),
			'Disabled WordPress file modifications must refuse the mutation.'
		);
		// A closed code, so the administrator sees its copy instead of the generic notice.
		self::assertSame( DeploymentOutcome::CODE_DEPLOYMENT_FILE_MODS_DISABLED, $failure->outcome_code );
		self::assertInstanceOf( RuntimeException::class, $failure );
	}

	/** @return array<string, array{string, string, bool}> */
	public static function booster_folder_cases(): array {
		return array(
			'exact plugin folder'         => array( 'plugin', 'ran-booster', true ),
			'mixed-case plugin'           => array( 'plugin', 'RAN-Booster', true ),
			'listed bitbucket extension'  => array( 'plugin', 'ran-booster-bitbucket', true ),
			'mixed-case bitbucket folder' => array( 'plugin', 'RAN-Booster-Bitbucket', true ),
			'listed migrator extension'   => array( 'plugin', 'ran-booster-wp-pusher-migrator', true ),
			'mixed-case migrator folder'  => array( 'plugin', 'RAN-Booster-WP-Pusher-Migrator', true ),
			'similar plugin slug'         => array( 'plugin', 'ran-booster-pro', false ),
			'theme with same slug'        => array( 'theme', 'ran-booster', false ),
			'theme with extension slug'   => array( 'theme', 'ran-booster-bitbucket', false ),
		);
	}

	#[DataProvider( 'booster_folder_cases' )]
	public function test_only_a_plugin_folder_that_folds_to_booster_is_booster_folder( string $type, string $folder, bool $expected ): void {
		self::assertSame( $expected, PackageMutationGuard::is_booster_folder( $type, $folder ) );
	}

	public function test_any_entry_at_a_plugin_install_destination_counts_as_existing(): void {
		self::with_plugin_entries(
			'ran-booster-guard',
			false,
			static function ( string $root, string $prefix, array $entries ): void {
				unset( $root );
				foreach ( $entries as $kind => $folder ) {
					self::assertTrue( PackageMutationGuard::install_destination_exists( 'plugin', $folder ), $kind );
				}
				self::assertFalse( PackageMutationGuard::install_destination_exists( 'plugin', $prefix . '-absent' ) );
			}
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_install_destination_state_returns_null_for_unreadable_plugin_root_containing_partial_directory(): void {
		self::assertFalse( defined( 'WP_PLUGIN_DIR' ) );
		$root    = $this->make_temp_dir( 'ran-booster-guard-unreadable-' );
		$partial = $root . '/partial-plugin';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process defines WP_PLUGIN_DIR under a disposable unreadable root.
		define( 'WP_PLUGIN_DIR', $root );
		self::assertFalse( PackageMutationGuard::install_destination_state( 'plugin', 'partial-plugin' ) );
		self::make_dir( $partial );
		self::assertTrue( PackageMutationGuard::install_destination_state( 'plugin', 'partial-plugin' ) );
		self::set_mode( $root, 0000 );
		if ( is_readable( $root ) ) {
			self::markTestSkipped( 'chmod 0000 remains readable under the current user (e.g. root).' );
		}
		self::assertNull( PackageMutationGuard::install_destination_state( 'plugin', 'partial-plugin' ) );
	}

	public function test_mixed_case_plugin_destination_entries_collide_on_case_sensitive_scan(): void {
		$scan = new ReflectionMethod( PackageMutationGuard::class, 'directory_has_colliding_entry' );
		self::with_plugin_entries(
			'Ran-Booster-Case',
			true,
			static function ( string $root, string $prefix, array $entries ) use ( $scan ): void {
				foreach ( $entries as $kind => $entry ) {
					$lower = strtolower( $entry );
					self::assertTrue( PackageMutationGuard::install_destination_exists( 'plugin', $lower ), $kind );
					// Exercise the directory scan directly so case-insensitive hosts also verify the ext4 code path.
					self::assertTrue( $scan->invoke( null, $root, $lower ), 'scan ' . $kind );
				}
				$lower_prefix = strtolower( $prefix );
				self::assertFalse( PackageMutationGuard::install_destination_exists( 'plugin', $lower_prefix . '-folder-extra' ) );
				self::assertFalse( $scan->invoke( null, $root, $lower_prefix . '-folder-extra' ) );
				self::assertFalse( $scan->invoke( null, $root, $lower_prefix . '-absent' ) );
			}
		);
	}

	public function test_pre_install_blocker_enforces_shared_local_checks_in_priority_order(): void {
		$dir         = $this->make_temp_dir( 'ran-booster-guard-maint-' );
		$maintenance = $dir . '/.maintenance';
		$dangling    = $dir . '/dangling';
		$yes         = static fn (): bool => true;
		$no          = static fn (): bool => false;
		self::write_file( $maintenance, '<?php $upgrading = time();' );
		self::assertTrue( symlink( $dir . '/missing', $dangling ) );
		foreach ( array(
			array( 'file_mods_disabled', false, 'RAN-Booster', 'ran-booster/ran-booster.php', true, true, $yes, $yes, true, $maintenance ),
			array( 'self_update_blocked', true, 'RAN-Booster', 'RAN-Booster/other.php', true, true, $yes, $yes, true, $maintenance ),
			array( 'self_update_blocked', true, 'other', 'ran-booster/ran-booster.php', false, false, null, null, false, null ),
			array( 'self_update_blocked', true, 'RAN-Booster-Bitbucket', 'RAN-Booster-Bitbucket/other.php', true, true, $yes, $yes, true, $maintenance ),
			array( 'self_update_blocked', true, 'other', 'ran-booster-bitbucket/ran-booster-bitbucket.php', false, false, null, null, false, null ),
			array( 'self_update_blocked', true, 'ran-booster-wp-pusher-migrator', 'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php', false, false, null, null, false, null ),
			array( 'destination_exists', true, 'example', 'example/example.php', false, true, $yes, $yes, true, $maintenance ),
			array( 'unresolved_attempt', true, 'example', 'example/example.php', false, true, $no, $yes, true, $maintenance ),
			array( 'maintenance_active', true, 'example', 'example/example.php', false, true, $no, $no, true, $maintenance ),
			array( null, true, 'example', 'example/example.php', true, true, $no, $no, true, $maintenance . '-absent' ),
		) as [ $expected, $file_mods, $folder, $identifier, $check_file_mods, $check_destination, $destination_exists, $unresolved_attempt, $check_maintenance, $maintenance_path ] ) {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $file_mods;
			self::assertSame( $expected, PackageMutationGuard::pre_install_blocker( 'plugin', $folder, PackageSource::RELEASE_ASSET, $identifier, $check_file_mods, $check_destination, $destination_exists, $unresolved_attempt, $check_maintenance, $maintenance_path ) );
		}
		self::assertTrue( PackageMutationGuard::maintenance_active( $dangling ) );
	}

	public function test_package_snapshot_matcher_matches_and_rejects_every_field_across_all_three_shapes(): void {
		$package = Plugin::from_wp_array(
			'example/example.php',
			array(
				'Name'    => 'Example',
				'Version' => '1.0.0',
			)
		);
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', '42', 'main', true, 'cred-1' ) );
		$package->set_subdirectory( 'plugins/example' );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		$package->set_source( PackageSource::BRANCH, 3 );
		$package->set_adoption_token( self::ADOPTION_TOKEN );

		$fields   = array(
			'package'                => array( 'example/example.php', 'example/other.php' ),
			'adoption_token'         => array( self::ADOPTION_TOKEN, self::ALT_ADOPTION_TOKEN ),
			'provider'               => array( 'gh', 'bb' ),
			'provider_repository_id' => array( '42', '99' ),
			'repository'             => array( 'owner/example', 'owner/other' ),
			'branch'                 => array( 'main', 'develop' ),
			'private'                => array( '1', '0' ),
			'credential_id'          => array( 'cred-1', 'cred-2' ),
			'subdirectory'           => array( 'plugins/example', 'plugins/other' ),
			'deployment_policy'      => array( 'manual', 'automatic' ),
			'source'                 => array( 'branch', 'release_asset' ),
			'source_revision'        => array( '3', '4' ),
		);
		$baseline = array_map( static fn ( array $pair ): string => $pair[0], $fields );
		$mutated  = array_map( static fn ( array $pair ): string => $pair[1], $fields );

		$operation_input = array(
			'file'                  => $baseline['package'],
			'repository'            => $baseline['repository'],
			'expected_package_slug' => 'example',
		);
		foreach ( array_diff_key( $baseline, array( 'package' => true ) ) as $field => $value ) {
			$operation_input[ 'expected_' . $field ] = $value;
		}
		$request = self::snapshot_request();
		$data    = array(
			'provider'                => 'gh',
			'provider_repository_id'  => '42',
			'package_source'          => 'branch',
			'package_source_revision' => 3,
		);

		self::assertTrue( PackageSnapshotMatcher::matches_operation( PackageOperation::from_input( 'update-plugin', $operation_input ), $package ) );
		self::assertTrue( PackageSnapshotMatcher::matches_attempt( $package, $data, $request ) );
		self::assertTrue( PackageSnapshotMatcher::matches_database_row( (object) $baseline, 'gh', '42', $request, 'branch', 3 ) );

		foreach ( array_replace( array_diff_key( $mutated, array( 'package' => true ) ), array( 'package_slug' => 'other' ) ) as $field => $value ) {
			$mutated_operation = PackageOperation::from_input( 'update-plugin', array_replace( $operation_input, array( 'expected_' . $field => $value ) ) );
			self::assertFalse( PackageSnapshotMatcher::matches_operation( $mutated_operation, $package ), 'operation field expected_' . $field );
		}

		foreach ( array(
			'provider'                => 'bb',
			'provider_repository_id'  => '99',
			'package_source'          => 'release_asset',
			'package_source_revision' => 4,
		) as $field => $value ) {
			self::assertFalse( PackageSnapshotMatcher::matches_attempt( $package, array_replace( $data, array( $field => $value ) ), $request ), 'attempt field ' . $field );
		}
		foreach ( array(
			'installed_identifier' => self::snapshot_request( installed_identifier: 'example/other.php' ),
			'adoption_token'       => self::snapshot_request( adoption_token: self::ALT_ADOPTION_TOKEN ),
			'repository'           => self::snapshot_request( repository: 'owner/other' ),
			'branch'               => self::snapshot_request( branch: 'develop' ),
			'credential_id'        => self::snapshot_request( credential_id: 'cred-2' ),
			'subdirectory'         => self::snapshot_request( subdirectory: 'plugins/other' ),
			'private'              => self::snapshot_request( is_private: false ),
			'package_slug'         => self::snapshot_request( package_slug: 'other' ),
			'deployment_policy'    => self::snapshot_request( deployment_policy: DeploymentPolicy::AUTOMATIC ),
		) as $field => $mutated_request ) {
			self::assertFalse( PackageSnapshotMatcher::matches_attempt( $package, $data, $mutated_request ), 'attempt field ' . $field );
		}

		foreach ( $mutated as $column => $value ) {
			$row = (object) array_replace( $baseline, array( $column => $value ) );
			self::assertFalse( PackageSnapshotMatcher::matches_database_row( $row, 'gh', '42', $request, 'branch', 3 ), 'row column ' . $column );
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

	private static function snapshot_request( string $repository = 'owner/example', string $credential_id = 'cred-1', bool $is_private = true, string $branch = 'main', string $package_slug = 'example', string $subdirectory = 'plugins/example', DeploymentPolicy $deployment_policy = DeploymentPolicy::MANUAL, string $installed_identifier = 'example/example.php', string $adoption_token = self::ADOPTION_TOKEN ): DeploymentRequest {
		return new DeploymentRequest( $repository, $credential_id, $is_private, $branch, $package_slug, $subdirectory, $deployment_policy, 7, 1048576, $installed_identifier, $adoption_token );
	}

	/**
	 * Seed disposable folder, file, and dangling-symlink entries under WP_PLUGIN_DIR and clean up on exit.
	 *
	 * @param callable(string, string, array<string, string>): void $callback
	 */
	private static function with_plugin_entries( string $prefix_base, bool $mixed_case, callable $callback ): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/ran-booster-guard-plugins' );
		}
		$root    = (string) constant( 'WP_PLUGIN_DIR' );
		$prefix  = $prefix_base . '-' . bin2hex( random_bytes( 6 ) );
		$entries = array(
			'folder' => $prefix . ( $mixed_case ? '-Folder' : '-folder' ),
			'file'   => $prefix . ( $mixed_case ? '-File' : '-file' ),
			'link'   => $prefix . ( $mixed_case ? '-Link' : '-link' ),
		);
		$paths   = array_map( static fn ( string $name ): string => $root . '/' . $name, $entries );
		try {
			self::make_dir( $root );
			self::make_dir( $paths['folder'] );
			self::write_file( $paths['file'] );
			self::assertTrue( symlink( $root . '/' . $prefix . ( $mixed_case ? '-Missing' : '-missing' ), $paths['link'] ) );
			$callback( $root, $prefix, $entries );
		} finally {
			foreach ( $paths as $path ) {
				self::remove_tree( $path );
			}
		}
	}

	private static function write_file( string $path, string $contents = '' ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable fixture file owned by this test.
		self::assertNotFalse( file_put_contents( $path, $contents ) );
	}

	private static function set_mode( string $path, int $mode ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restrict or restore disposable fixture permissions.
		self::assertTrue( chmod( $path, $mode ) );
	}
}
