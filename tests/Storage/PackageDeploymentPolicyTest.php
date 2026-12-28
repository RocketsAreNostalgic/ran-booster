<?php
/**
 * Storage contract tests for package deployment policy persistence and bulk updates.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Storage;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use RAN\AbstractPackage;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Storage\AbstractPackageRepository;
use RAN\Storage\Database;
use RAN\Storage\PackageModel;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageFailure;
use RAN\Tests\RANBoosterTestCase;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/StorageTestEnvironment.php';

/** Contracts for deployment-policy persistence, package-model validation, and transactional bulk policy updates. */
final class PackageDeploymentPolicyTest extends RANBoosterTestCase {

	#[Before]
	protected function set_up(): void {
		global $wpdb;

		unset(
			$GLOBALS['ran_booster_storage_test_options'],
			$GLOBALS['ran_booster_attempt_cache_deletes'],
			$GLOBALS['ran_booster_storage_test_persistent_cache']
		);
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Focused WordPress database test double.
		$wpdb = StorageTestWpdb::create();
	}

	#[After]
	protected function tear_down(): void {
		unset(
			$GLOBALS['wpdb'],
			$GLOBALS['ran_booster_storage_test_options'],
			$GLOBALS['ran_booster_attempt_cache_deletes'],
			$GLOBALS['ran_booster_storage_test_persistent_cache']
		);
	}

	public function test_packages_default_to_manual_and_use_the_shared_policy_enum(): void {
		$package = $this->package();

		self::assertSame( DeploymentPolicy::MANUAL, $package->get_deployment_policy() );

		foreach ( DeploymentPolicy::cases() as $policy ) {
			$package->set_deployment_policy( $policy );
			self::assertSame( $policy, $package->get_deployment_policy() );
		}

		self::assertNull( DeploymentPolicy::tryFrom( 'enabled' ) );
	}

	public function test_storage_persists_and_hydrates_one_deployment_policy_without_legacy_fields(): void {
		global $wpdb;

		$package = $this->package();
		$package->set_deployment_policy( DeploymentPolicy::AUTOMATIC );

		$result = $this->storage()->adopt_for_test( $package );

		self::assertTrue( $result->is_successful() );
		self::assertSame( DeploymentPolicy::AUTOMATIC->value, $wpdb->inserts[0][1]['deployment_policy'] );
		self::assertArrayNotHasKey( 'ptd', $wpdb->inserts[0][1] );
		self::assertArrayNotHasKey( 'status', $wpdb->inserts[0][1] );

		$hydrated = $this->storage()->find_for_test( 'example/example.php' );
		self::assertSame( DeploymentPolicy::AUTOMATIC, $hydrated->get_deployment_policy() );
	}

	public function test_package_model_rejects_unknown_policies(): void {
		$this->expectException( \InvalidArgumentException::class );
		new PackageModel( array( 'deployment_policy' => 'enabled' ) );
	}

	public function test_package_model_accepts_only_canonical_source_state(): void {
		self::assertSame( 'branch', ( new PackageModel( array() ) )->source );
		self::assertSame( 1, ( new PackageModel( array() ) )->source_revision );
		self::assertSame(
			'release_asset',
			( new PackageModel( array( 'source' => PackageSource::RELEASE_ASSET->value ) ) )->source
		);
		self::assertSame( 12, ( new PackageModel( array( 'source_revision' => '12' ) ) )->source_revision );

		foreach ( array( '', 'tag', 1, null ) as $source ) {
			try {
				new PackageModel( array( 'source' => $source ) );
				self::fail( 'Expected an invalid package source to be rejected.' );
			} catch ( \InvalidArgumentException ) {
				self::addToAssertionCount( 1 );
			}
		}
		foreach ( array( 0, -1, '01', '1.0', true, PHP_INT_MAX . '0' ) as $revision ) {
			try {
				new PackageModel( array( 'source_revision' => $revision ) );
				self::fail( 'Expected an invalid package source revision to be rejected.' );
			} catch ( \InvalidArgumentException ) {
				self::addToAssertionCount( 1 );
			}
		}
	}

	public function test_bulk_policy_can_enable_native_automatic_updates_for_arelease_source(): void {
		global $wpdb;

		$row                    = $this->stored_row( 1, 'alpha/alpha.php', DeploymentPolicy::MANUAL );
		$row['source']          = PackageSource::RELEASE_ASSET->value;
		$row['source_revision'] = 4;
		$wpdb->rows             = array( $row );

		$result = $this->storage()->set_policies_for_test(
			array( $this->snapshot( $row ) ),
			DeploymentPolicy::AUTOMATIC
		);

		self::assertSame( 1, $result['changed'] );
		self::assertSame( DeploymentPolicy::AUTOMATIC->value, $wpdb->rows[0]['deployment_policy'] );
		self::assertSame( PackageSource::RELEASE_ASSET->value, $wpdb->rows[0]['source'] );
		self::assertSame( 4, $wpdb->rows[0]['source_revision'] );
	}

	public function test_bulk_policy_does_not_mutate_aquarantined_nested_release(): void {
		global $wpdb;

		$row                    = $this->stored_row( 1, 'alpha/alpha.php', DeploymentPolicy::MANUAL );
		$row['source']          = PackageSource::RELEASE_ASSET->value;
		$row['source_revision'] = 4;
		$row['subdirectory']    = 'packages/alpha';
		$wpdb->rows             = array( $row );

		$this->expectException( PackageStorageFailure::class );
		try {
			$this->storage()->set_policies_for_test( array( $this->snapshot( $row ) ), DeploymentPolicy::AUTOMATIC );
		} finally {
			self::assertSame( array(), $wpdb->updates );
			self::assertSame( DeploymentPolicy::MANUAL->value, $wpdb->rows[0]['deployment_policy'] );
		}
	}

	public function test_package_model_normalizes_package_privacy_values(): void {
		foreach ( array( false, 0, '0' ) as $value ) {
			self::assertSame( 0, ( new PackageModel( array( 'private' => $value ) ) )->private );
		}

		foreach ( array( true, 1, '1' ) as $value ) {
			self::assertSame( 1, ( new PackageModel( array( 'private' => $value ) ) )->private );
		}
	}

	public function test_package_model_rejects_ambiguous_package_privacy_values(): void {
		$this->expectException( \InvalidArgumentException::class );

		new PackageModel( array( 'private' => '' ) );
	}

	public function test_bulk_policy_writes_only_the_policy_and_counts_changed_rows(): void {
		global $wpdb;

		$wpdb->rows = array(
			$this->stored_row( 1, 'alpha/alpha.php', DeploymentPolicy::MANUAL ),
			$this->stored_row( 2, 'beta/beta.php', DeploymentPolicy::DISABLED ),
		);

		$result = $this->storage()->set_policies_for_test(
			array(
				$this->snapshot( $wpdb->rows[0] ),
				$this->snapshot( $wpdb->rows[1] ),
			),
			DeploymentPolicy::DISABLED
		);

		self::assertSame(
			array(
				'selected'  => 2,
				'changed'   => 1,
				'unchanged' => 1,
			),
			$result
		);
		self::assertCount( 1, $wpdb->updates );
		self::assertSame( array( 'deployment_policy' => 'disabled' ), $wpdb->updates[0][1] );
		self::assertSame( array( 'disabled', 'disabled' ), array_column( $wpdb->rows, 'deployment_policy' ) );
		self::assertSame( 'COMMIT', $wpdb->queries[ array_key_last( $wpdb->queries ) ] );
	}

	public function test_bulk_policy_rolls_back_every_write_when_alater_update_fails(): void {
		global $wpdb;

		$wpdb->rows               = array(
			$this->stored_row( 1, 'alpha/alpha.php', DeploymentPolicy::MANUAL ),
			$this->stored_row( 2, 'beta/beta.php', DeploymentPolicy::MANUAL ),
		);
		$snapshots                = array( $this->snapshot( $wpdb->rows[0] ), $this->snapshot( $wpdb->rows[1] ) );
		$wpdb->fail_update_number = 2;

		try {
			$this->storage()->set_policies_for_test( $snapshots, DeploymentPolicy::AUTOMATIC );
			self::fail( 'A partial bulk policy change must not survive.' );
		} catch ( PackageStorageFailure ) {
			self::assertSame( array( 'manual', 'manual' ), array_column( $wpdb->rows, 'deployment_policy' ) );
			self::assertSame( 'ROLLBACK', $wpdb->queries[ array_key_last( $wpdb->queries ) ] );
		}
	}

	public function test_bulk_policy_rejects_astale_snapshot_before_writing(): void {
		global $wpdb;

		$wpdb->rows         = array( $this->stored_row( 1, 'alpha/alpha.php', DeploymentPolicy::MANUAL ) );
		$snapshot           = $this->snapshot( $wpdb->rows[0] );
		$snapshot['branch'] = 'stale-branch';

		$this->expectException( PackageStorageFailure::class );
		try {
			$this->storage()->set_policies_for_test( array( $snapshot ), DeploymentPolicy::DISABLED );
		} finally {
			self::assertSame( array(), $wpdb->updates );
			self::assertSame( 'manual', $wpdb->rows[0]['deployment_policy'] );
		}
	}

	public function test_locked_policy_read_rejects_a_non_object_after_a_valid_row_without_writing(): void {
		global $wpdb;

		$row                  = $this->stored_row( 1, 'alpha/alpha.php', DeploymentPolicy::MANUAL );
		$wpdb->rows           = array( $row );
		$wpdb->forced_results = array( (object) $row, 'not-a-row' );
		try {
			$this->storage()->set_policies_for_test( array( $this->snapshot( $row ) ), DeploymentPolicy::DISABLED );
			self::fail( 'A malformed locked result must abort before policy writes.' );
		} catch ( PackageStorageFailure $failure ) {
			self::assertSame( 'ran_booster_storage_query_failed', $failure->get_diagnostic_id() );
		}
		self::assertSame( array(), $wpdb->updates );
		self::assertSame( 'manual', $wpdb->rows[0]['deployment_policy'] );
		self::assertContains( 'ROLLBACK', $wpdb->queries );
	}

	public function test_bulk_policy_rejects_duplicate_and_malformed_snapshots_before_transaction(): void {
		global $wpdb;

		$row        = $this->stored_row( 1, 'alpha/alpha.php', DeploymentPolicy::MANUAL );
		$snapshot   = $this->snapshot( $row );
		$wpdb->rows = array( $row );

		$invalid_batches = array(
			'duplicate'        => array( $snapshot, $snapshot ),
			'invalid-policy'   => array( array_replace( $snapshot, array( 'deployment_policy' => 'enabled' ) ) ),
			'invalid-source'   => array( array_replace( $snapshot, array( 'source' => 'tag' ) ) ),
			'invalid-revision' => array( array_replace( $snapshot, array( 'source_revision' => 0 ) ) ),
		);

		foreach ( $invalid_batches as $label => $batch ) {
			try {
				$this->storage()->set_policies_for_test( $batch, DeploymentPolicy::DISABLED );
				self::fail( 'Expected invalid bulk snapshot batch to fail closed: ' . $label );
			} catch ( \InvalidArgumentException ) {
				self::addToAssertionCount( 1 );
			}
		}

		self::assertSame( array(), $wpdb->queries );
		self::assertSame( array(), $wpdb->updates );
	}

	private function storage(): DeploymentPolicyTestRepository {
		$lifecycle = new class() extends Database {
			public function require_ready(): void {
			}
		};

		return new DeploymentPolicyTestRepository( $lifecycle );
	}

	private function package(): Package {
		$package    = new class() extends AbstractPackage {

			public function get_identifier(): string {
				return 'example/example.php';
			}
		};
		$repository = new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'main' );
		$package->set_repository( $repository );

		return $package;
	}

	/** @return array<string, mixed> */
	private function stored_row( int $id, string $identifier, DeploymentPolicy $policy ): array {
		return array(
			'id'                     => $id,
			'package'                => $identifier,
			'repository'             => 'owner/' . dirname( $identifier ),
			'branch'                 => 'main',
			'package_type'           => 1,
			'deployment_policy'      => $policy->value,
			'source'                 => 'branch',
			'source_revision'        => 1,
			'provider'               => 'gh',
			'provider_repository_id' => 'R_' . $id,
			'adoption_token'         => 'gh:R_' . $id . ':12345678-1234-4234-8234-123456789abc',
			'private'                => 0,
			'credential_id'          => null,
			'subdirectory'           => null,
		);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function snapshot( array $row ): array {
		unset( $row['id'], $row['package_type'] );

		return $row;
	}
}

/** @extends AbstractPackageRepository<Package> */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class DeploymentPolicyTestRepository extends AbstractPackageRepository {

	public function adopt_for_test( Package $package ): PackageMutationResult {
		return $this->adopt_package( $package );
	}

	public function find_for_test( string $identifier ): Package {
		return $this->managed_package( $identifier );
	}

	/**
	 * @param list<array<string, mixed>> $snapshots
	 * @return array{selected: int, changed: int, unchanged: int}
	 */
	public function set_policies_for_test( array $snapshots, DeploymentPolicy $policy ): array {
		return $this->set_deployment_policies( $snapshots, $policy );
	}

	protected function package_type(): int {
		return 1;
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of package_exists retains the production method contract; these inputs do not affect this controlled result.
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
