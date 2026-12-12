<?php

declare(strict_types=1);

namespace RAN\Tests\Storage;

use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Storage\AbstractPackageRepository;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageMutationStatus;
use RAN\Storage\PackageStorageOperation;
use RAN\WordPress\ManagedReleaseConfiguration;
use RuntimeException;
use Throwable;

final class CaseSensitiveFolderAdoptionTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_storage_test_options']          = array();
		$GLOBALS['ran_booster_storage_test_schema_unset']     = false;
		$GLOBALS['ran_booster_attempt_cache_deletes']         = array();
		$GLOBALS['ran_booster_storage_test_persistent_cache'] = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replace the database global with the isolated storage double for this test.
		$GLOBALS['wpdb'] = new StorageTestWpdb();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['wpdb'],
			$GLOBALS['ran_booster_storage_test_options'],
			$GLOBALS['ran_booster_storage_test_schema_unset'],
			$GLOBALS['ran_booster_attempt_cache_deletes'],
			$GLOBALS['ran_booster_storage_test_persistent_cache']
		);
	}

	public function test_plugin_adoption_blocks_a_second_plugin_in_a_managed_folder_regardless_of_case(): void {
		/** @var StorageTestWpdb $wpdb */
		$wpdb    = $GLOBALS['wpdb'];
		$storage = new CaseSensitiveAdoptionRepository( 1 );

		$first = $storage->adopt_for_test( $this->package( 'my-plugin/main.php', 'owner/my-plugin', 'R_one' ) );
		self::assertSame( PackageMutationStatus::CHANGED, $first->get_status() );
		self::assertCount( 1, $wpdb->rows );

		foreach ( array( 'My-Plugin/other.php', 'My-Plugin/main.php', 'my-plugin/other.php' ) as $colliding ) {
			$result = $storage->adopt_for_test( $this->package( $colliding, 'owner/other-repo', 'R_two' ) );
			self::assertSame( PackageMutationStatus::CONFLICT, $result->get_status(), $colliding );
			self::assertSame( 'ran_booster_storage_adoption_conflict', $result->get_diagnostic_id(), $colliding );
			self::assertFalse( $wpdb->in_transaction, $colliding );
			self::assertCount( 1, $wpdb->rows, $colliding );
		}

		// Release adoption enforces the same folder-collision guard inside the transaction.
		$release_conflict = $storage->adopt_release_for_test(
			$this->release_package( 'My-Plugin/other.php', 'owner/other-repo', 'R_two' ),
			new ManagedReleaseConfiguration( 'My-Plugin', 'other.php' )
		);
		self::assertSame( PackageMutationStatus::CONFLICT, $release_conflict->get_status() );
		self::assertSame( 'ran_booster_storage_adoption_conflict', $release_conflict->get_diagnostic_id() );
		self::assertFalse( $wpdb->in_transaction );
		self::assertCount( 1, $wpdb->rows );

		// A distinct sibling folder remains allowed.
		$sibling = $storage->adopt_for_test( $this->package( 'my-plugin-extra/main.php', 'owner/my-plugin-extra', 'R_three' ) );
		self::assertSame( PackageMutationStatus::CHANGED, $sibling->get_status() );
		self::assertCount( 2, $wpdb->rows );
	}

	public function test_theme_adoption_blocks_a_case_colliding_theme_folder_but_allows_same_name_plugin(): void {
		/** @var StorageTestWpdb $wpdb */
		$wpdb   = $GLOBALS['wpdb'];
		$themes = new CaseSensitiveAdoptionRepository( 2 );

		$first = $themes->adopt_for_test( $this->package( 'my-theme', 'owner/my-theme', 'R_theme' ) );
		self::assertSame( PackageMutationStatus::CHANGED, $first->get_status() );
		self::assertCount( 1, $wpdb->rows );

		$conflict = $themes->adopt_for_test( $this->package( 'My-Theme', 'owner/other-theme', 'R_other_theme' ) );
		self::assertSame( PackageMutationStatus::CONFLICT, $conflict->get_status() );
		self::assertSame( 'ran_booster_storage_adoption_conflict', $conflict->get_diagnostic_id() );
		self::assertFalse( $wpdb->in_transaction );
		self::assertCount( 1, $wpdb->rows );

		$release_conflict = $themes->adopt_release_for_test(
			$this->release_package( 'My-Theme', 'owner/other-theme', 'R_other_theme' ),
			new ManagedReleaseConfiguration( 'My-Theme', 'style.css' )
		);
		self::assertSame( PackageMutationStatus::CONFLICT, $release_conflict->get_status() );
		self::assertSame( 'ran_booster_storage_adoption_conflict', $release_conflict->get_diagnostic_id() );
		self::assertFalse( $wpdb->in_transaction );
		self::assertCount( 1, $wpdb->rows );

		// A sibling theme folder and a plugin sharing the theme folder name both remain allowed.
		$sibling = $themes->adopt_for_test( $this->package( 'my-theme-child', 'owner/my-theme-child', 'R_child' ) );
		self::assertSame( PackageMutationStatus::CHANGED, $sibling->get_status() );

		$plugins = new CaseSensitiveAdoptionRepository( 1 );
		$plugin  = $plugins->adopt_for_test( $this->package( 'my-theme/my-theme.php', 'owner/my-theme-plugin', 'R_plugin' ) );
		self::assertSame( PackageMutationStatus::CHANGED, $plugin->get_status() );
		self::assertCount( 3, $wpdb->rows );
	}

	public function test_concurrent_case_colliding_insert_race_reports_adoption_conflict_after_rollback(): void {
		foreach ( array( 'adopt', 'release_adopt' ) as $path ) {
			$wpdb = new StorageTestWpdb();
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated database double per adoption path.
			$GLOBALS['wpdb']       = $wpdb;
			$wpdb->insert_result   = false;
			$wpdb->insert_race_row = array(
				'id'                     => 1,
				'package'                => 'My-Plugin/other.php',
				'repository'             => 'owner/other',
				'branch'                 => 'main',
				'package_type'           => 1,
				'provider'               => 'gh',
				'provider_repository_id' => 'R_other',
				'adoption_token'         => 'gh:R_other:12345678-1234-4234-8234-123456789abc',
				'private'                => 0,
				'deployment_policy'      => DeploymentPolicy::MANUAL->value,
				'subdirectory'           => '',
				'credential_id'          => '',
				'source'                 => 'branch',
				'source_revision'        => 1,
			);
			$storage               = new CaseSensitiveAdoptionRepository( 1 );

			$result = 'adopt' === $path
				? $storage->adopt_for_test( $this->package( 'my-plugin/main.php', 'owner/my-plugin', 'R_one' ) )
				: $storage->adopt_release_for_test(
					$this->release_package( 'my-plugin/main.php', 'owner/my-plugin', 'R_one' ),
					new ManagedReleaseConfiguration( 'my-plugin', 'main.php' )
				);

			self::assertSame( PackageMutationStatus::CONFLICT, $result->get_status(), $path );
			self::assertSame( 'ran_booster_storage_adoption_conflict', $result->get_diagnostic_id(), $path );
			self::assertFalse( $wpdb->in_transaction, $path );
		}
	}

	private function package( string $identifier, string $repository, string $repository_id ): AbstractPackage {
		$package = new class( $identifier ) extends AbstractPackage {
			public function __construct( private readonly string $identifier = '' ) {
			}

			public function get_identifier(): string {
				return $this->identifier;
			}
		};
		$package->set_repository( new ManagedRepository( 'gh', $repository, $repository_id, 'main' ) );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		$package->set_subdirectory( '' );

		return $package;
	}

	private function release_package( string $identifier, string $repository, string $repository_id ): AbstractPackage {
		$package = $this->package( $identifier, $repository, $repository_id );
		$package->set_source( PackageSource::RELEASE_ASSET, 1 );
		$package->set_subdirectory( null );

		return $package;
	}
}

/** @extends AbstractPackageRepository<Package> */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Concrete storage test collaborator stays beside the only test that exercises it.
final class CaseSensitiveAdoptionRepository extends AbstractPackageRepository {

	public function __construct( private readonly int $type ) {
		parent::__construct();
	}

	public function adopt_for_test( Package $package ): PackageMutationResult {
		return $this->adopt_package( $package );
	}

	public function adopt_release_for_test( Package $package, ManagedReleaseConfiguration $configuration ): PackageMutationResult {
		return $this->adopt_release_package( $package, $configuration, 1 );
	}

	protected function package_type(): int {
		return $this->type;
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Every fixture identifier exists in this isolated storage test.
	protected function package_exists( string $identifier ): bool {
		return true;
	}

	protected function package_from_installation( string $identifier ): Package {
		return new class( $identifier ) extends AbstractPackage {
			public function __construct( private readonly string $identifier = '' ) {
			}

			public function get_identifier(): string {
				return $this->identifier;
			}
		};
	}

	protected function not_found_exception(): Throwable {
		return new RuntimeException( 'Package not found.' );
	}
}
