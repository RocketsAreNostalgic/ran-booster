<?php
/**
 * Storage contract tests for package deployment policy persistence and bulk updates.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Storage;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\TestWith;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Storage\Database;
use RAN\Storage\PackageModel;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;
use RAN\Tests\RANBoosterTestCase;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\PackageStorageTestRepository;

require_once __DIR__ . '/StorageTestEnvironment.php';

/** Contracts for deployment-policy persistence, package-model validation, and transactional bulk policy updates. */
final class PackageDeploymentPolicyTest extends RANBoosterTestCase {
	use AssertsExceptions;

	#[Before]
	protected function set_up(): void {
		$this->tear_down();

		global $wpdb;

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
		$storage = new PackageStorageTestRepository( $this->createStub( Database::class ) );

		self::assertTrue( $storage->adopt_for_test( $package )->is_successful() );
		self::assertSame( DeploymentPolicy::AUTOMATIC->value, $wpdb->inserts[0][1]['deployment_policy'] );
		self::assertArrayNotHasKey( 'ptd', $wpdb->inserts[0][1] );
		self::assertArrayNotHasKey( 'status', $wpdb->inserts[0][1] );
		self::assertSame( DeploymentPolicy::AUTOMATIC, $storage->find_for_test( 'example/example.php' )->get_deployment_policy() );
	}

	public function test_package_model_accepts_only_canonical_policy_and_source_state(): void {
		self::assertSame( 'branch', ( new PackageModel( array() ) )->source );
		self::assertSame( 1, ( new PackageModel( array() ) )->source_revision );
		self::assertSame( 'release_asset', ( new PackageModel( array( 'source' => PackageSource::RELEASE_ASSET->value ) ) )->source );
		self::assertSame( 12, ( new PackageModel( array( 'source_revision' => '12' ) ) )->source_revision );

		foreach ( array(
			array( 'deployment_policy' => 'enabled' ),
			array( 'source' => '' ),
			array( 'source' => 'tag' ),
			array( 'source' => 1 ),
			array( 'source' => null ),
			array( 'source_revision' => 0 ),
			array( 'source_revision' => -1 ),
			array( 'source_revision' => '01' ),
			array( 'source_revision' => '1.0' ),
			array( 'source_revision' => true ),
			array( 'source_revision' => PHP_INT_MAX . '0' ),
		) as $attributes ) {
			self::assert_throws( InvalidArgumentException::class, static fn (): PackageModel => new PackageModel( $attributes ), 'Expected invalid PackageModel state to be rejected.' );
		}
	}

	public function test_bulk_policy_can_enable_native_automatic_updates_for_arelease_source(): void {
		global $wpdb;

		$row        = $this->stored_row(
			array(
				'source'          => PackageSource::RELEASE_ASSET->value,
				'source_revision' => 4,
			)
		);
		$wpdb->rows = array( $row );

		$result = $this->set_policies( array( $this->snapshot( $row ) ), DeploymentPolicy::AUTOMATIC );

		self::assertSame( 1, $result['changed'] );
		self::assertSame( DeploymentPolicy::AUTOMATIC->value, $wpdb->rows[0]['deployment_policy'] );
		self::assertSame( PackageSource::RELEASE_ASSET->value, $wpdb->rows[0]['source'] );
		self::assertSame( 4, $wpdb->rows[0]['source_revision'] );
	}

	public function test_bulk_policy_writes_only_the_policy_and_counts_changed_rows(): void {
		global $wpdb;

		$wpdb->rows = array(
			$this->stored_row(),
			$this->stored_row( id: 2, identifier: 'beta/beta.php', policy: DeploymentPolicy::DISABLED ),
		);

		$result = $this->set_policies(
			array( $this->snapshot( $wpdb->rows[0] ), $this->snapshot( $wpdb->rows[1] ) ),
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
			$this->stored_row(),
			$this->stored_row( id: 2, identifier: 'beta/beta.php' ),
		);
		$snapshots                = array( $this->snapshot( $wpdb->rows[0] ), $this->snapshot( $wpdb->rows[1] ) );
		$wpdb->fail_update_number = 2;

		self::assert_throws( PackageStorageFailure::class, fn (): array => $this->set_policies( $snapshots, DeploymentPolicy::AUTOMATIC ), 'A partial bulk policy change must not survive.' );
		self::assertSame( array( 'manual', 'manual' ), array_column( $wpdb->rows, 'deployment_policy' ) );
		self::assertSame( 'ROLLBACK', $wpdb->queries[ array_key_last( $wpdb->queries ) ] );
	}

	#[TestWith( array( 'quarantined_nested_release' ), 'quarantined nested release' )]
	#[TestWith( array( 'stale_snapshot' ), 'stale snapshot' )]
	#[TestWith( array( 'malformed_locked_read' ), 'malformed locked read' )]
	public function test_bulk_policy_rejects_quarantined_stale_or_malformed_rows_without_writing( string $scenario ): void {
		global $wpdb;

		$row        = 'quarantined_nested_release' === $scenario
			? $this->stored_row(
				array(
					'source'          => PackageSource::RELEASE_ASSET->value,
					'source_revision' => 4,
					'subdirectory'    => 'packages/alpha',
				)
			)
			: $this->stored_row();
		$wpdb->rows = array( $row );
		$snapshot   = $this->snapshot( $row );
		$policy     = 'quarantined_nested_release' === $scenario ? DeploymentPolicy::AUTOMATIC : DeploymentPolicy::DISABLED;

		if ( 'stale_snapshot' === $scenario ) {
			$snapshot['branch'] = 'stale-branch';
		} elseif ( 'malformed_locked_read' === $scenario ) {
			$wpdb->forced_results = array( (object) $row, 'not-a-row' );
		}

		$failure = self::assert_throws( PackageStorageFailure::class, fn (): array => $this->set_policies( array( $snapshot ), $policy ) );
		self::assertSame( array(), $wpdb->updates );
		self::assertSame( DeploymentPolicy::MANUAL->value, $wpdb->rows[0]['deployment_policy'] );
		if ( 'malformed_locked_read' === $scenario ) {
			self::assertSame( 'ran_booster_storage_query_failed', $failure->get_diagnostic_id() );
			self::assertContains( 'ROLLBACK', $wpdb->queries );
		}
	}

	public function test_bulk_policy_rejects_duplicate_and_malformed_snapshots_before_transaction(): void {
		global $wpdb;

		$row        = $this->stored_row();
		$snapshot   = $this->snapshot( $row );
		$wpdb->rows = array( $row );

		$invalid_batches = array(
			'duplicate'        => array( $snapshot, $snapshot ),
			'invalid-policy'   => array( array_replace( $snapshot, array( 'deployment_policy' => 'enabled' ) ) ),
			'invalid-source'   => array( array_replace( $snapshot, array( 'source' => 'tag' ) ) ),
			'invalid-revision' => array( array_replace( $snapshot, array( 'source_revision' => 0 ) ) ),
		);

		foreach ( $invalid_batches as $label => $batch ) {
			self::assert_throws( InvalidArgumentException::class, fn (): array => $this->set_policies( $batch, DeploymentPolicy::DISABLED ), 'Expected invalid bulk snapshot batch to fail closed: ' . $label );
		}

		self::assertSame( array(), $wpdb->queries );
		self::assertSame( array(), $wpdb->updates );
	}

	/**
	 * @param list<array<string, mixed>> $snapshots
	 * @return array{selected: int, changed: int, unchanged: int}
	 */
	private function set_policies( array $snapshots, DeploymentPolicy $policy ): array {
		return ( new PluginRepository( $this->createStub( Database::class ) ) )->set_plugin_deployment_policies( $snapshots, $policy );
	}

	private function package(): Plugin {
		$package = Plugin::from_wp_array( 'example/example.php', array() );
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'main' ) );

		return $package;
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function stored_row( array $overrides = array(), int $id = 1, string $identifier = 'alpha/alpha.php', DeploymentPolicy $policy = DeploymentPolicy::MANUAL ): array {
		return PackageStorageTestRepository::stored_row(
			array_replace(
				array(
					'id'                     => $id,
					'package'                => $identifier,
					'repository'             => 'owner/' . dirname( $identifier ),
					'deployment_policy'      => $policy->value,
					'source_revision'        => 1,
					'provider_repository_id' => 'R_' . $id,
					'adoption_token'         => 'gh:R_' . $id . ':12345678-1234-4234-8234-123456789abc',
					'private'                => 0,
				),
				$overrides
			)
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
