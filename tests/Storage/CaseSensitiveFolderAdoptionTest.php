<?php
/**
 * Storage contract tests for case-insensitive folder collision guards during package adoption.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Storage;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageMutationStatus;
use RAN\Storage\PluginRepository;
use RAN\Tests\Support\PackageStorageTestRepository;
use RAN\WordPress\ManagedReleaseConfiguration;

/** Verifies case-colliding plugin/theme folder adoption conflicts across branch, release, and race paths. */
final class CaseSensitiveFolderAdoptionTest extends TestCase {

	#[Before]
	protected function set_up(): void {
		$GLOBALS['ran_booster_storage_test_options']          = array();
		$GLOBALS['ran_booster_storage_test_schema_unset']     = false;
		$GLOBALS['ran_booster_attempt_cache_deletes']         = array();
		$GLOBALS['ran_booster_storage_test_persistent_cache'] = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replace the database global with the isolated storage double for this test.
		$GLOBALS['wpdb'] = StorageTestWpdb::create();
	}

	#[After]
	protected function tear_down(): void {
		unset(
			$GLOBALS['wpdb'],
			$GLOBALS['ran_booster_storage_test_options'],
			$GLOBALS['ran_booster_storage_test_schema_unset'],
			$GLOBALS['ran_booster_attempt_cache_deletes'],
			$GLOBALS['ran_booster_storage_test_persistent_cache']
		);
	}

	public function test_plugin_adoption_blocks_a_second_plugin_in_a_managed_folder_regardless_of_case(): void {
		/** @var \wpdb $wpdb */
		$wpdb    = $GLOBALS['wpdb'];
		$storage = $this->repository( 1 );

		self::assertSame( PackageMutationStatus::CHANGED, $storage->adopt( $this->package( 'my-plugin/main.php', 'owner/my-plugin', 'R_one' ) )->get_status() );
		self::assertCount( 1, $wpdb->rows );

		foreach ( array( 'My-Plugin/other.php', 'My-Plugin/main.php', 'my-plugin/other.php' ) as $colliding ) {
			self::assert_conflict( $storage->adopt( $this->package( $colliding, 'owner/other-repo', 'R_two' ) ), $wpdb, 1, $colliding );
		}

		// Release adoption enforces the same folder-collision guard inside the transaction.
		self::assert_conflict(
			$storage->adopt_release(
				$this->release_package( 'My-Plugin/other.php', 'owner/other-repo', 'R_two' ),
				new ManagedReleaseConfiguration( 'My-Plugin', 'other.php' ),
				1
			),
			$wpdb,
			1
		);

		// A distinct sibling folder remains allowed.
		self::assertSame( PackageMutationStatus::CHANGED, $storage->adopt( $this->package( 'my-plugin-extra/main.php', 'owner/my-plugin-extra', 'R_three' ) )->get_status() );
		self::assertCount( 2, $wpdb->rows );
	}

	public function test_theme_adoption_blocks_a_case_colliding_theme_folder_but_allows_same_name_plugin(): void {
		/** @var \wpdb $wpdb */
		$wpdb   = $GLOBALS['wpdb'];
		$themes = $this->repository( 2 );

		self::assertSame( PackageMutationStatus::CHANGED, $themes->adopt( $this->package( 'my-theme', 'owner/my-theme', 'R_theme' ) )->get_status() );
		self::assertCount( 1, $wpdb->rows );

		self::assert_conflict( $themes->adopt( $this->package( 'My-Theme', 'owner/other-theme', 'R_other_theme' ) ), $wpdb, 1 );
		self::assert_conflict(
			$themes->adopt_release(
				$this->release_package( 'My-Theme', 'owner/other-theme', 'R_other_theme' ),
				new ManagedReleaseConfiguration( 'My-Theme', 'style.css' ),
				1
			),
			$wpdb,
			1
		);

		// A sibling theme folder and a plugin sharing the theme folder name both remain allowed.
		self::assertSame( PackageMutationStatus::CHANGED, $themes->adopt( $this->package( 'my-theme-child', 'owner/my-theme-child', 'R_child' ) )->get_status() );
		self::assertSame( PackageMutationStatus::CHANGED, $this->repository( 1 )->adopt( $this->package( 'my-theme/my-theme.php', 'owner/my-theme-plugin', 'R_plugin' ) )->get_status() );
		self::assertCount( 3, $wpdb->rows );
	}

	#[TestWith( array( 'adopt' ), 'branch adopt' )]
	#[TestWith( array( 'release_adopt' ), 'release adopt' )]
	public function test_concurrent_case_colliding_insert_race_reports_adoption_conflict_after_rollback( string $path ): void {
		/** @var \wpdb $wpdb */
		$wpdb                  = $GLOBALS['wpdb'];
		$wpdb->insert_result   = false;
		$wpdb->insert_race_row = PackageStorageTestRepository::stored_row(
			array(
				'package'                => 'My-Plugin/other.php',
				'repository'             => 'owner/other',
				'provider_repository_id' => 'R_other',
				'adoption_token'         => 'gh:R_other:12345678-1234-4234-8234-123456789abc',
				'private'                => 0,
				'deployment_policy'      => DeploymentPolicy::MANUAL->value,
				'subdirectory'           => '',
				'credential_id'          => '',
				'source_revision'        => 1,
			)
		);
		$storage               = $this->repository( 1 );

		$result = 'adopt' === $path
			? $storage->adopt( $this->package( 'my-plugin/main.php', 'owner/my-plugin', 'R_one' ) )
			: $storage->adopt_release(
				$this->release_package( 'my-plugin/main.php', 'owner/my-plugin', 'R_one' ),
				new ManagedReleaseConfiguration( 'my-plugin', 'main.php' ),
				1
			);

		self::assert_conflict( $result, $wpdb, 1, $path );
	}

	private static function assert_conflict( PackageMutationResult $result, \wpdb $wpdb, int $expected_rows, string $context = '' ): void {
		self::assertSame( PackageMutationStatus::CONFLICT, $result->get_status(), $context );
		self::assertSame( 'ran_booster_storage_adoption_conflict', $result->get_diagnostic_id(), $context );
		self::assertFalse( $wpdb->in_transaction, $context );
		self::assertCount( $expected_rows, $wpdb->rows, $context );
	}

	private function repository( int $type ): PluginRepository {
		return new class( $type ) extends PluginRepository {
			public function __construct( private readonly int $type ) {
				parent::__construct();
			}

			protected function package_type(): int {
				return $this->type;
			}

			protected function package_exists( string $identifier ): bool {
				unset( $identifier );
				return true;
			}

			protected function package_from_installation( string $identifier ): Plugin {
				return Plugin::from_wp_array( $identifier, array() );
			}
		};
	}

	private function package( string $identifier, string $repository, string $repository_id ): Plugin {
		$package = Plugin::from_wp_array( $identifier, array() );
		$package->set_repository( new ManagedRepository( 'gh', $repository, $repository_id, 'main' ) );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		$package->set_subdirectory( '' );

		return $package;
	}

	private function release_package( string $identifier, string $repository, string $repository_id ): Plugin {
		$package = $this->package( $identifier, $repository, $repository_id );
		$package->set_source( PackageSource::RELEASE_ASSET, 1 );
		$package->set_subdirectory( null );

		return $package;
	}
}
