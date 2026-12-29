<?php
/**
 * Storage contract tests for package provider identity, source revision CAS, and hydration.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Storage;

use ArrayObject;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\TestWith;
use RAN\AbstractPackage;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageMutationStatus;
use RAN\Storage\PackageStorageFailure;
use RAN\Tests\RANBoosterTestCase;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\PackageStorageTestRepository;
use RuntimeException;

require_once __DIR__ . '/StorageTestEnvironment.php';

/** Contracts for package provider identity, source-revision CAS, hydration, and recovery unlinking. */
final class PackageProviderIdentityTest extends RANBoosterTestCase {

	use AssertsExceptions;

	private const string DEFAULT_PACKAGE = 'example/example.php';

	/** @var list<string> */
	private const array GUARD_ROLLBACK_QUERIES = array(
		'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE',
		'START TRANSACTION',
		'SAVEPOINT ran_booster_recovery_guard',
		'ROLLBACK',
	);

	#[Before]
	protected function set_up(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$ran_booster_storage_test_options = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Focused WordPress database test double.
		$wpdb = StorageTestWpdb::create();
	}

	#[After]
	protected function tear_down(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['ran_booster_storage_test_options'], $GLOBALS['ran_booster_attempt_cache_deletes'] );
	}

	public function test_provider_identity_round_trips_through_insert_and_hydration(): void {
		global $wpdb;

		$storage            = $this->storage();
		$opaque_locator     = 'RocketsAreNostalgic/%2Fexample<tag>';
		$opaque_provider_id = '000123456789';
		$package            = $this->managed_package( new ManagedRepository( 'gh', $opaque_locator, $opaque_provider_id, 'main', false, 'credential-one' ) );
		$package->set_deployment_policy( DeploymentPolicy::AUTOMATIC );

		self::assertSame( PackageMutationStatus::CHANGED, $storage->adopt_for_test( $package )->get_status() );
		$insert = $wpdb->inserts[0][1];
		self::assert_source_cas( $insert, 'branch', 1 );
		self::assertArrayNotHasKey( 'host', $insert );
		self::assertSame( 'gh', $insert['provider'] );
		self::assertSame( $opaque_locator, $insert['repository'] );
		self::assertSame( $opaque_provider_id, $insert['provider_repository_id'], 'Stable IDs must remain opaque strings.' );

		$edit_repo   = new ManagedRepository( 'gh', $opaque_locator, $opaque_provider_id, 'release', false, 'credential-one' );
		$edit_result = $storage->edit_for_test( self::DEFAULT_PACKAGE, $this->edit_input( $edit_repo, AdoptionIdentity::of( $package ) ) );

		self::assertSame( PackageMutationStatus::CHANGED, $edit_result->get_status() );
		list( , $update_data, $update_where ) = $wpdb->updates[0];
		self::assert_source_cas( $update_data, 'branch', 2 );
		self::assert_source_cas( $update_where, 'branch', 1 );
		self::assertArrayNotHasKey( 'host', $update_data );
		self::assertSame( 'gh', $update_data['provider'] );
		self::assertSame( $opaque_provider_id, $update_data['provider_repository_id'] );

		$hydrated = $this->hydrate_row( $wpdb->rows[0], $storage );
		self::assertInstanceOf( ManagedRepository::class, $hydrated->get_repository() );
		self::assertSame( 'gh', $hydrated->get_provider_code() );
		self::assertSame( $opaque_provider_id, $hydrated->get_provider_repository_id() );
		self::assertSame( $opaque_locator, (string) $hydrated->get_repository() );
		self::assertSame( 'credential-one', $hydrated->get_credential_id() );
		self::assertSame( 'release', $hydrated->get_branch() );
		self::assertSame( PackageSource::BRANCH, $hydrated->get_source() );
		self::assertSame( 2, $hydrated->get_source_revision() );
	}

	public function test_stored_privacy_uses_the_same_canonical_values_as_package_writes(): void {
		global $wpdb;

		$storage = $this->storage();
		$this->adopt_managed_package( $storage, self::DEFAULT_PACKAGE, 'gh', 'repository-id' );
		$row = $wpdb->rows[0];

		foreach ( array( false, 0, '0', ' 0 ', true, 1, '1', ' 1 ' ) as $value ) {
			self::assertSame(
				in_array( $value, array( true, 1, '1', ' 1 ' ), true ),
				$this->hydrate_row( array_replace( $row, array( 'private' => $value ) ), $storage )->is_private()
			);
		}

		$without_privacy = $row;
		unset( $without_privacy['private'] );
		foreach ( array( array( 'private' => 2 ), array( 'private' => '255' ), array( 'private' => null ), array() ) as $privacy ) {
			self::assert_storage_failure(
				fn () => $this->hydrate_row( array_merge( $without_privacy, $privacy ), $storage ),
				'ran_booster_storage_invalid_provider_identity',
				'Invalid stored privacy must not hydrate a managed package.'
			);
		}
	}

	public function test_release_source_and_revision_hydrate_without_branch_fallback(): void {
		$package = $this->hydrate_row( self::row( PackageSource::RELEASE_ASSET->value, '7', deployment_policy: DeploymentPolicy::MANUAL->value, is_private: 0 ) );

		self::assertSame( PackageSource::RELEASE_ASSET, $package->get_source() );
		self::assertSame( 7, $package->get_source_revision() );
	}

	#[TestWith( array( 'source', 'tag' ), 'unknown source' )]
	#[TestWith( array( 'source_revision', 0 ), 'zero revision' )]
	#[TestWith( array( 'source_revision', '01' ), 'leading-zero revision' )]
	public function test_malformed_stored_source_state_fails_closed( string $column, int|string $value ): void {
		$row     = self::row( source_revision: 1, deployment_policy: DeploymentPolicy::MANUAL->value, is_private: 0, extra: array( $column => $value ) );
		$failure = self::assert_throws( InvalidArgumentException::class, fn () => $this->hydrate_row( $row ), 'Expected malformed package source state to fail closed.' );
		self::assertStringNotContainsString( (string) $value, $failure->getMessage() );
	}

	public function test_adoption_and_branch_edit_cannot_overwrite_a_release_managed_row(): void {
		global $wpdb;

		$row     = $this->seed_row( self::row( PackageSource::RELEASE_ASSET->value, 4, deployment_policy: DeploymentPolicy::MANUAL->value, is_private: 0 ) );
		$storage = $this->storage();

		self::assert_mutation_outcome( $storage->adopt_for_test( $this->managed_package( self::repo() ) ), PackageMutationStatus::CONFLICT, 'ran_booster_storage_adoption_conflict' );

		$non_branch = $this->managed_package( new ManagedRepository( 'gh', 'owner/other', 'other-id', 'main' ), 'other/other.php' );
		$non_branch->set_source( PackageSource::RELEASE_ASSET, 1 );
		self::assert_mutation_outcome( $storage->adopt_for_test( $non_branch ), PackageMutationStatus::CONFLICT, 'ran_booster_storage_source_conflict' );

		$edit_result = $storage->edit_for_test( self::DEFAULT_PACKAGE, $this->edit_input( self::repo(), $row['adoption_token'], 4 ) );
		self::assert_mutation_outcome( $edit_result, PackageMutationStatus::CONFLICT, 'ran_booster_storage_verification_conflict' );
		self::assertSame( array(), $wpdb->inserts );
		self::assert_source_cas( $wpdb->rows[0], PackageSource::RELEASE_ASSET->value, 4 );
	}

	public function test_release_managed_edit_preserves_its_source_while_changing_access_and_policy(): void {
		global $wpdb;

		$row    = $this->seed_release_row();
		$result = $this->storage()->edit_for_test( self::DEFAULT_PACKAGE, $this->release_managed_edit_input( $row['adoption_token'] ) );

		self::assertSame( PackageMutationStatus::CHANGED, $result->get_status() );
		list( , $update_data, $update_where ) = $wpdb->updates[0];
		self::assert_source_cas( $update_data, PackageSource::RELEASE_ASSET->value, 5 );
		self::assert_source_cas( $update_where, PackageSource::RELEASE_ASSET->value, 4 );
		self::assertSame( 'new-access', $update_data['credential_id'] );
		self::assertSame( DeploymentPolicy::AUTOMATIC->value, $update_data['deployment_policy'] );
		self::assertSame( 'owner/example', $wpdb->rows[0]['repository'] );
		self::assertSame( 'repository-id', $wpdb->rows[0]['provider_repository_id'] );
		self::assertSame( 'stable', $wpdb->rows[0]['branch'] );
		self::assert_row_field( $wpdb->rows[0], 'subdirectory', null );
	}

	public function test_policy_only_and_noop_edits_keep_source_revision_and_enforce_expected_policy_and_revision_cas(): void {
		global $wpdb;

		$row        = $this->seed_row( self::row( source_revision: '4', credential_id: 'cred-one' ) );
		$base_input = $this->edit_input( self::repo( credential_id: 'cred-one' ), $row['adoption_token'], 4 );
		$storage    = $this->storage();

		foreach ( array( DeploymentPolicy::MANUAL, DeploymentPolicy::AUTOMATIC, DeploymentPolicy::AUTOMATIC ) as $policy ) {
			$result = $storage->edit_for_test( self::DEFAULT_PACKAGE, array_replace( $base_input, array( 'deployment_policy' => $policy->value ) ) );
			self::assertTrue( $result->is_successful() );
			self::assertSame( 4, $wpdb->rows[0]['source_revision'] );
			self::assertSame( $policy->value, $wpdb->rows[0]['deployment_policy'] );
		}

		// Optional expected_deployment_policy rejects a lockless rollback against a concurrent policy-only edit.
		$updates_before_policy_conflict = count( $wpdb->updates );
		$policy_conflict                = $storage->edit_for_test(
			self::DEFAULT_PACKAGE,
			$this->edit_input( self::repo( credential_id: 'cred-one' ), $row['adoption_token'], 4, deployment_policy: DeploymentPolicy::MANUAL->value, extra: array( 'expected_deployment_policy' => DeploymentPolicy::DISABLED->value ) )
		);
		self::assertSame( PackageMutationStatus::CONFLICT, $policy_conflict->get_status() );
		self::assertCount( $updates_before_policy_conflict, $wpdb->updates );
		self::assertSame( DeploymentPolicy::AUTOMATIC->value, $wpdb->rows[0]['deployment_policy'] );

		// A stale expected_source_revision still conflicts once a non-policy edit advances the revision.
		$wpdb->rows[0]['source_revision'] = '5';
		$stale                            = $storage->edit_for_test( self::DEFAULT_PACKAGE, array_replace( $base_input, array( 'deployment_policy' => DeploymentPolicy::MANUAL->value ) ) );
		self::assertSame( PackageMutationStatus::CONFLICT, $stale->get_status() );
		self::assertSame( '5', $wpdb->rows[0]['source_revision'] );
		self::assertSame( DeploymentPolicy::AUTOMATIC->value, $wpdb->rows[0]['deployment_policy'] );
	}

	#[TestWith( array( 'develop', false, 'cred-one', null ), 'branch' )]
	#[TestWith( array( 'main', false, 'cred-one', 'packages/example' ), 'subdirectory' )]
	#[TestWith( array( 'main', true, 'cred-one', null ), 'private' )]
	#[TestWith( array( 'main', false, 'cred-two', null ), 'credential_id' )]
	public function test_non_policy_field_edits_advance_source_revision( string $branch, bool $is_private, string $credential_id, ?string $subdirectory ): void {
		global $wpdb;

		$row   = $this->seed_row( self::row( source_revision: '4', credential_id: 'cred-one' ) );
		$input = $this->edit_input( self::repo( $branch, $is_private, $credential_id ), $row['adoption_token'], 4, subdirectory: $subdirectory );

		self::assertSame( PackageMutationStatus::CHANGED, $this->storage()->edit_for_test( self::DEFAULT_PACKAGE, $input )->get_status() );
		self::assertSame( 5, $wpdb->rows[0]['source_revision'] );
	}

	public function test_release_managed_edit_accepts_legacy_empty_root_subdirectory(): void {
		global $wpdb;

		$row = $this->seed_release_row( '' );

		// Intentionally omit branch, private, and credential_id to verify they derive from the ManagedRepository.
		$input  = $this->edit_input( self::repo( 'stable', true, 'new-access' ), $row['adoption_token'], 4, PackageSource::RELEASE_ASSET->value );
		$result = $this->storage()->edit_for_test( self::DEFAULT_PACKAGE, $input );

		self::assertSame( PackageMutationStatus::CHANGED, $result->get_status() );
		self::assert_row_field( $wpdb->updates[0][2], 'subdirectory', '' );
		self::assert_source_cas( $wpdb->updates[0][2], PackageSource::RELEASE_ASSET->value, 4 );
		self::assert_row_field( $wpdb->rows[0], 'subdirectory', null );
	}

	#[TestWith( array( 'packages/example' ), 'preserved subdirectory' )]
	#[TestWith( array( null ), 'silently cleared subdirectory' )]
	public function test_legacy_release_managed_edit_with_subdirectory_conflicts_without_writing( ?string $requested_subdirectory ): void {
		global $wpdb;

		$row    = $this->seed_release_row( 'packages/example' );
		$result = $this->storage()->edit_for_test( self::DEFAULT_PACKAGE, $this->release_managed_edit_input( $row['adoption_token'], $requested_subdirectory ) );

		self::assert_mutation_outcome( $result, PackageMutationStatus::CONFLICT, 'ran_booster_storage_source_conflict' );
		self::assertSame( array(), $wpdb->updates );
		self::assertSame( 'packages/example', $wpdb->rows[0]['subdirectory'] );
	}

	public function test_hydration_retains_an_unavailable_provider_without_falling_back_to_git_hub(): void {
		$package = $this->hydrate_row(
			self::row(
				source_revision: 1,
				credential_id: 'external-credential',
				deployment_policy: DeploymentPolicy::MANUAL->value,
				is_private: 1,
				extra: array(
					'repository'             => 'group/subgroup/package',
					'provider'               => 'external-offline',
					'provider_repository_id' => 'opaque-external-id',
					'adoption_token'         => 'external-offline:opaque-external-id:12345678-1234-4234-8234-123456789abc',
				)
			)
		);

		self::assertSame( 'external-offline', $package->get_provider_code() );
		self::assertSame( 'group/subgroup/package', (string) $package->get_repository() );
		self::assertSame( 'opaque-external-id', $package->get_provider_repository_id() );
		self::assertSame( 'external-credential', $package->get_credential_id() );
		self::assertTrue( $package->is_private() );
	}

	#[TestWith( array( 'INVALID', PackageSource::BRANCH->value, 'INVALID' ), 'invalid provider code' )]
	#[TestWith( array( 'gh', PackageSource::RELEASE_ASSET->value, 'owner/example' ), 'legacy release row without stable repository id' )]
	public function test_invalid_stored_provider_identity_fails_closed_without_leaking_values( string $provider, string $source, string $forbidden_fragment ): void {
		// Intentionally omit id, package_type, and adoption_token to exercise legacy minimal stored rows.
		$row = array_diff_key(
			self::row(
				$source,
				1,
				'',
				null,
				DeploymentPolicy::MANUAL->value,
				0,
				'main',
				array(
					'provider'               => $provider,
					'provider_repository_id' => '',
				)
			),
			array_flip( array( 'id', 'package_type', 'adoption_token' ) )
		);

		$failure = self::assert_storage_failure( fn () => $this->hydrate_row( $row ), 'ran_booster_storage_invalid_provider_identity', 'Expected invalid stored provider identity to fail closed.' );
		self::assertStringNotContainsString( $forbidden_fragment, $failure->getMessage() );
	}

	public function test_managed_repository_normalizes_empty_local_settings(): void {
		$repository = new ManagedRepository( 'external-offline', 'group/package', 'stable-id', '', false, '   ' );

		self::assertSame( 'main', $repository->branch );
		self::assertNull( $repository->reference->credential_id );
	}

	public function test_edit_persists_explicit_provider_identity_and_rejects_missing_identity(): void {
		global $wpdb;

		$storage = $this->storage();
		// Intentionally minimal row omitting optional columns to verify identity-only CAS updates.
		$wpdb->rows[] = array(
			'package'                => self::DEFAULT_PACKAGE,
			'package_type'           => 1,
			'provider'               => 'gh',
			'provider_repository_id' => '{new-opaque-id}',
			'adoption_token'         => 'gh:%7Bnew-opaque-id%7D:12345678-1234-4234-8234-123456789abc',
			'source'                 => 'branch',
			'source_revision'        => 1,
		);

		$repository = new ManagedRepository( 'gh', 'RocketsAreNostalgic/replacement', '{new-opaque-id}', 'main' );
		$base_input = $this->edit_input(
			$repository,
			$wpdb->rows[0]['adoption_token'],
			subdirectory: '',
			deployment_policy: DeploymentPolicy::MANUAL->value,
			extra: array(
				'branch'        => 'main',
				'private'       => '0',
				'credential_id' => '',
			)
		);

		$storage->edit_for_test( self::DEFAULT_PACKAGE, $base_input + array( 'type' => 'bb' ) );

		self::assertSame( 'gh', $wpdb->updates[0][1]['provider'], 'The repository owns provider identity; the old type alias is ignored.' );
		self::assertArrayNotHasKey( 'host', $wpdb->updates[0][1] );
		self::assertSame( '{new-opaque-id}', $wpdb->updates[0][1]['provider_repository_id'] );
		self::assertSame( 2, $wpdb->updates[0][1]['source_revision'] );
		self::assertSame( 1, $wpdb->updates[0][2]['source_revision'] );

		$result = $storage->edit_for_test(
			self::DEFAULT_PACKAGE,
			array_replace(
				$base_input,
				array(
					'repository'               => 'owner/manual',
					'type'                     => 'gh',
					'provider_repository_id'   => 'obsolete-alias-id',
					'expected_source_revision' => 2,
				)
			)
		);

		self::assert_mutation_outcome( $result, PackageMutationStatus::FAILED, 'ran_booster_storage_invalid_provider_identity' );
		self::assertCount( 1, $wpdb->updates );
	}

	#[TestWith( array( 1, 'branch' ), 'plugin branch' )]
	#[TestWith( array( 1, 'release_asset' ), 'plugin release asset' )]
	#[TestWith( array( 2, 'branch' ), 'theme branch' )]
	#[TestWith( array( 2, 'release_asset' ), 'theme release asset' )]
	public function test_recovery_removes_only_confirmed_record_and_readoption_changes_lifetime( int $type, string $source ): void {
		global $wpdb;

		$storage = $this->storage( $type );
		$package = $this->adopt_managed_package( $storage, self::DEFAULT_PACKAGE, 'gh', '001:opaque' );
		$token   = AdoptionIdentity::of( $package );
		self::assertIsString( $token );

		$wpdb->rows[0]['source']          = $source;
		$wpdb->rows[0]['private']         = 'corrupt';
		$wpdb->rows[0]['source_revision'] = 'corrupt';
		$wpdb->rows[]                     = array(
			'id'             => 2,
			'package_type'   => $type,
			'package'        => 'unrelated',
			'adoption_token' => 'historical-untouched',
		);

		$table  = '`test_db`.`wp_ran_booster_packages`';
		$before = $storage->recovery_record( self::DEFAULT_PACKAGE );
		self::assertStringContainsString( 'FROM ' . $table, (string) end( $wpdb->read_queries ) );

		$guarded            = false;
		$wpdb->read_queries = array();
		$query_offset       = count( $wpdb->queries );
		$result             = $storage->recover_unlink(
			self::DEFAULT_PACKAGE,
			$token,
			$before['digest'],
			static function () use ( &$guarded, $wpdb ): void {
				$guarded = true;
				self::assertSame( 'SAVEPOINT ran_booster_recovery_guard', end( $wpdb->queries ) );
			}
		);

		self::assertTrue( $guarded );
		self::assertTrue( $result->is_successful() );
		self::assertCount( 2, array_filter( $wpdb->read_queries, static fn ( string $query ): bool => str_contains( $query, 'FROM ' . $table ) ) );
		self::assertNotEmpty( array_filter( $wpdb->read_queries, static fn ( string $query ): bool => str_contains( $query, 'FROM ' . $table ) && str_contains( $query, 'FOR UPDATE' ) ) );
		self::assertNotEmpty( array_filter( array_slice( $wpdb->queries, $query_offset ), static fn ( string $query ): bool => str_starts_with( $query, 'DELETE FROM ' . $table ) ) );
		self::assertCount( 1, $wpdb->stored_rows() );
		self::assertSame( 'historical-untouched', $wpdb->stored_rows()[0]['adoption_token'] );

		$replacement = $this->adopt_managed_package( $storage, self::DEFAULT_PACKAGE, 'gh', '001:opaque' );
		self::assertNotSame( $token, AdoptionIdentity::of( $replacement ) );
	}

	public function test_native_recovery_inventory_distinguishes_absence_from_invalid_management(): void {
		global $wpdb;

		$storage = $this->storage();
		self::assertNull( $storage->native_recovery_record( self::DEFAULT_PACKAGE ) );

		$this->adopt_managed_package( $storage );
		self::assertSame( $storage->recovery_record( self::DEFAULT_PACKAGE ), $storage->native_recovery_record( self::DEFAULT_PACKAGE ) );

		$wpdb->rows[0]['adoption_token'] = 'invalid';
		self::assert_storage_failure( static fn () => $storage->native_recovery_record( self::DEFAULT_PACKAGE ), 'ran_booster_storage_invalid_provider_identity', 'Malformed management was interpreted as absence.' );
	}

	#[TestWith( array( 'target/other.php' ), 'same-directory sibling' )]
	#[TestWith( array( 'target/nested/other.php' ), 'nested sibling' )]
	#[TestWith( array( 'TARGET/other.php' ), 'case-variant sibling' )]
	public function test_native_recovery_refuses_initial_and_late_directory_siblings( string $sibling ): void {
		global $wpdb;

		$storage = $this->storage();
		self::assertNull( $storage->native_recovery_record( 'target/main.php' ) );

		$this->adopt_managed_package( $storage, $sibling, 'bb' );
		self::assert_throws( PackageStorageFailure::class, static fn () => $storage->native_recovery_record( 'target/main.php' ), 'Unreviewed sibling management was interpreted as absence.' );
		self::assertCount( 1, $wpdb->stored_rows() );
		self::assertNull( $storage->native_recovery_record( 'target-other/main.php' ) );

		// Seed a legacy/corrupt state where both a sibling and the exact row exist simultaneously.
		$this->seed_row(
			self::row(
				extra: array(
					'id'                     => 2,
					'package'                => 'target/main.php',
					'repository'             => 'owner/exact',
					'provider'               => 'gh',
					'provider_repository_id' => '456',
					'adoption_token'         => AdoptionIdentity::create( 'gh', '456' ),
				)
			)
		);
		self::assert_throws( PackageStorageFailure::class, static fn () => $storage->native_recovery_record( 'target/main.php' ), 'The exact row concealed ambiguous sibling management.' );
		self::assertCount( 2, $wpdb->stored_rows() );
	}

	public function test_native_recovery_inventory_fails_closed_when_storage_is_unready(): void {
		$GLOBALS['ran_booster_storage_test_options'][ Database::VERSION_OPTION ] = 'stale';
		$unready_storage = new PackageStorageTestRepository( new Database() );

		$this->expectException( PackageStorageFailure::class );
		$unready_storage->native_recovery_record( self::DEFAULT_PACKAGE );
	}

	public function test_recovery_rejects_changed_confirmation_and_guard_failure_without_deletion(): void {
		global $wpdb;

		list( $storage, $snapshot ) = $this->recovery_fixture();
		$wpdb->rows[0]['branch']    = 'changed';

		$guard_called = false;
		$result       = $this->unlink_snapshot(
			$storage,
			$snapshot,
			static function () use ( &$guard_called ): void {
				$guard_called = true;
			}
		);
		self::assertFalse( $guard_called, 'A stale confirmation must not reach the guard.' );
		self::assertFalse( $result->is_successful() );
		self::assertCount( 1, $wpdb->stored_rows() );

		$snapshot = $storage->recovery_record( self::DEFAULT_PACKAGE );
		self::assert_throws( RuntimeException::class, fn () => $this->unlink_snapshot( $storage, $snapshot, static fn (): never => throw new RuntimeException( 'unresolved work' ) ), 'Unresolved work must abort deletion.', 'unresolved work' );
		self::assertCount( 1, $wpdb->stored_rows() );
		self::assertSame( 'ROLLBACK', $wpdb->queries[ array_key_last( $wpdb->queries ) ] );
	}

	#[TestWith( array( 'prefix_in_guard', PackageMutationStatus::CONFLICT ), 'guard changes table prefix' )]
	#[TestWith( array( 'handle_in_guard', PackageMutationStatus::CONFLICT ), 'guard replaces database handle' )]
	#[TestWith( array( 'db_before_tx', PackageMutationStatus::FAILED ), 'database drifts before transaction' )]
	#[TestWith( array( 'db_in_guard', PackageMutationStatus::CONFLICT ), 'database drifts during guard' )]
	#[TestWith( array( 'release_failure', PackageMutationStatus::CONFLICT ), 'guard savepoint release fails' )]
	public function test_recovery_aborts_before_deleting_on_guard_or_database_drift( string $scenario, PackageMutationStatus $expected_status ): void {
		global $wpdb;

		list( $storage, $snapshot ) = $this->recovery_fixture();
		$rows                       = $wpdb->stored_rows();
		$prefix                     = $wpdb->prefix;
		$wpdb->queries              = array();
		$wpdb->deletes              = array();
		$guard                      = null;
		$replacement                = null;
		$drift                      = static function () use ( $wpdb ): void {
			$wpdb->database_name = 'other';
		};

		if ( 'prefix_in_guard' === $scenario ) {
			$guard = static function () use ( $wpdb, $prefix ): void {
				self::assertStringContainsString( 'FROM `test_db`.`' . $prefix . 'ran_booster_packages`', (string) end( $wpdb->read_queries ) );
				$wpdb->prefix = 'other_';
			};
		} elseif ( 'handle_in_guard' === $scenario ) {
			$wpdb->dbh   = new StorageTestMysqli( $wpdb );
			$replacement = new StorageTestMysqli( $wpdb );
			$guard       = static function () use ( $wpdb, $replacement ): void {
				$wpdb->dbh = $replacement;
			};
		} elseif ( 'db_before_tx' === $scenario ) {
			$wpdb->before_database_read = $drift;
		} elseif ( 'db_in_guard' === $scenario ) {
			$guard = $drift;
		} else {
			$wpdb->query_failure_contains = 'RELEASE SAVEPOINT';
		}

		try {
			$result = $this->unlink_snapshot( $storage, $snapshot, $guard );
			if ( 'prefix_in_guard' === $scenario ) {
				self::assertSame( 'other_', $wpdb->prefix );
			}
		} finally {
			$wpdb->prefix = $prefix;
		}

		self::assertSame( $expected_status, $result->get_status(), $scenario );
		self::assertSame( array(), $wpdb->deletes, $scenario );
		self::assertSame( array(), array_values( array_filter( $wpdb->queries, static fn ( string $query ): bool => str_starts_with( $query, 'DELETE ' ) ) ), $scenario );
		self::assertNotContains( 'COMMIT', $wpdb->queries, $scenario );
		self::assertSame( $rows, $wpdb->stored_rows(), $scenario );
		if ( 'prefix_in_guard' === $scenario || 'handle_in_guard' === $scenario ) {
			self::assertSame( self::GUARD_ROLLBACK_QUERIES, $wpdb->queries );
		}
		if ( null !== $replacement ) {
			self::assertSame( $replacement, $wpdb->dbh );
		}
		if ( 'db_before_tx' === $scenario ) {
			self::assertNotContains( 'START TRANSACTION', $wpdb->queries );
		} elseif ( 'release_failure' === $scenario ) {
			self::assertContains( 'RELEASE SAVEPOINT ran_booster_recovery_guard', $wpdb->queries );
		}
	}

	#[TestWith( array( 'handle_on_commit' ), 'database handle replaced during commit' )]
	#[TestWith( array( 'mysqli_commit_failure' ), 'mysqli commit failure' )]
	#[TestWith( array( 'delete_failure' ), 'delete query failure' )]
	#[TestWith( array( 'readback_failure' ), 'readback failure' )]
	#[TestWith( array( 'commit_query_failure' ), 'commit query failure' )]
	public function test_recovery_rolls_back_on_post_guard_delete_readback_or_commit_failure( string $scenario ): void {
		global $wpdb;

		list( $storage, $snapshot ) = $this->recovery_fixture();
		$rows                       = $wpdb->stored_rows();
		$original                   = new StorageTestMysqli( $wpdb );
		$replacement                = new StorageTestMysqli( $wpdb );
		$wpdb->queries              = array();

		if ( 'handle_on_commit' === $scenario ) {
			$wpdb->dbh           = $original;
			$wpdb->before_commit = static function () use ( $wpdb, $replacement ): void {
				$wpdb->dbh = $replacement;
			};
		} elseif ( 'mysqli_commit_failure' === $scenario ) {
			$wpdb->dbh         = $original;
			$wpdb->fail_commit = true;
		} elseif ( 'delete_failure' === $scenario ) {
			$wpdb->delete_result = false;
		} elseif ( 'readback_failure' === $scenario ) {
			$wpdb->successful_reads_before_failure = 1;
		} else {
			$wpdb->query_failure_contains = 'COMMIT';
		}

		$result = $this->unlink_snapshot( $storage, $snapshot );

		self::assertFalse( $result->is_successful() );
		self::assertSame( array( 'ROLLBACK' ), array_slice( $wpdb->queries, -1 ) );
		if ( 'handle_on_commit' === $scenario || 'mysqli_commit_failure' === $scenario ) {
			self::assertSame( PackageMutationStatus::FAILED, $result->get_status() );
			self::assertSame( 'mysqli_commit_failure' === $scenario ? $original : $replacement, $wpdb->dbh );
			self::assertSame( array( 'COMMIT', 'ROLLBACK' ), array_slice( $wpdb->queries, -2 ) );
			if ( 'handle_on_commit' === $scenario ) {
				self::assertCount( 7, $wpdb->queries );
			} else {
				self::assertSame( $rows, $wpdb->stored_rows() );
			}
			return;
		}

		self::assertCount( 1, $wpdb->stored_rows() );
		self::assertSame( $snapshot['adoption_token'], $wpdb->stored_rows()[0]['adoption_token'] );
	}

	public function test_recovery_refuses_unknown_or_malformed_token_and_identity_disagreement(): void {
		global $wpdb;

		$storage = $this->storage();
		$this->adopt_managed_package( $storage );

		foreach ( array( null, '', 'gh:123:bad', AdoptionIdentity::create( 'gh', '456' ) ) as $token ) {
			$wpdb->rows[0]['adoption_token'] = $token;
			self::assert_storage_failure( static fn () => $storage->recovery_record( self::DEFAULT_PACKAGE ), 'ran_booster_storage_invalid_provider_identity', 'Invalid lifetime must be explicitly refused.' );
			self::assert_row_field( $wpdb->stored_rows()[0], 'adoption_token', $token );
		}
	}

	public function test_repository_replacement_cannot_adopt_or_edit_with_old_lifetime(): void {
		global $wpdb;

		$storage = $this->storage();
		$package = $this->adopt_managed_package( $storage );
		$token   = AdoptionIdentity::of( $package );

		$package->set_repository( new ManagedRepository( 'gh', 'owner/replacement', '456', 'main' ) );
		self::assert_mutation_outcome( $storage->adopt_for_test( $package ), PackageMutationStatus::CONFLICT, 'ran_booster_storage_adoption_conflict' );

		$edit_input = $this->edit_input( $package->get_repository(), $token );
		unset( $edit_input['deployment_policy'] );
		self::assert_mutation_outcome( $storage->edit_for_test( self::DEFAULT_PACKAGE, $edit_input ), PackageMutationStatus::CONFLICT, 'ran_booster_storage_source_conflict' );
		self::assertSame( '123', $wpdb->stored_rows()[0]['provider_repository_id'] );
		self::assert_row_field( $wpdb->stored_rows()[0], 'adoption_token', $token );

		// A package still carrying a stale adoption token cannot be re-adopted even after the row is removed.
		$wpdb->rows = array();
		self::assert_mutation_outcome( $storage->adopt_for_test( $package ), PackageMutationStatus::CONFLICT, 'ran_booster_storage_adoption_conflict' );
		self::assertSame( array(), $wpdb->stored_rows() );
	}

	#[TestWith( array( 'case' ), 'case-variant collation alias' )]
	#[TestWith( array( 'duplicate' ), 'duplicate rows' )]
	public function test_recovery_rejects_collation_alias_and_duplicate_rows_without_interpreting_corruption( string $failure_mode ): void {
		global $wpdb;

		$storage = $this->storage();
		$this->adopt_managed_package( $storage );

		$row                  = (object) $wpdb->rows[0];
		$wpdb->forced_results = 'case' === $failure_mode
			? array( (object) array_replace( (array) $row, array( 'package' => 'Example/example.php' ) ) )
			: array( $row, clone $row );

		self::assert_storage_failure( static fn () => $storage->recovery_record( self::DEFAULT_PACKAGE ), 'ran_booster_storage_duplicate_package', 'An inexact target must not receive recovery confirmation.' );
		self::assertCount( 1, $wpdb->stored_rows() );
	}

	#[TestWith( array( 'SHOW ENGINES' ), 'capability probe' )]
	#[TestWith( array( 'SHOW INDEX FROM `test_db`.`wp_ran_booster_deployment_attempts`' ), 'schema read' )]
	public function test_recovery_refuses_prefix_change_during_admission_before_transaction( string $change_prefix_query ): void {
		global $wpdb;

		list( , $snapshot ) = $this->recovery_fixture( true );

		$wpdb->schema_tables['other_ran_booster_packages']            = $wpdb->schema_tables['wp_ran_booster_packages'];
		$wpdb->schema_tables['other_ran_booster_deployment_attempts'] = $wpdb->schema_tables['wp_ran_booster_deployment_attempts'];

		$storage              = new PackageStorageTestRepository( new Database() );
		$rows                 = $wpdb->stored_rows();
		$wpdb->queries        = array();
		$wpdb->read_queries   = array();
		$wpdb->on_get_results = static function ( string $query, Closure $fallback ) use ( $wpdb, $change_prefix_query ): ?array {
			$result_rows = $fallback( $query );
			if ( $change_prefix_query === $query ) {
				$wpdb->prefix = 'other_';
			}

			return $result_rows;
		};

		$this->assert_unlink_fails_before_guard( $storage, $snapshot, 'Recovery admission must reject a changed prefix.', 'A changed prefix must never reach the recovery guard.' );
		self::assertSame( 'other_', $wpdb->prefix );
		if ( 'SHOW ENGINES' === $change_prefix_query ) {
			self::assertSame( array( 'SELECT DATABASE() AS db_name', 'SHOW ENGINES' ), $wpdb->read_queries );
		}
		self::assertSame( array(), $wpdb->queries );
		self::assertSame( array(), $wpdb->deletes );
		self::assertSame( $rows, $wpdb->stored_rows() );
	}

	public function test_unhealthy_schema_refuses_recovery_before_guard_or_deletion(): void {
		global $wpdb;

		list( $storage, $snapshot ) = $this->recovery_fixture( true );
		unset( $wpdb->schema_tables[ ran_booster_table_name() ]['indexes']['package_type'] );

		$read_failure = self::assert_throws( PackageStorageFailure::class, static fn () => $storage->recovery_record( self::DEFAULT_PACKAGE ), 'The unhealthy uniqueness contract must fail closed.' );
		self::assertTrue( $read_failure->is_database_unsupported() );

		$this->assert_unlink_fails_before_guard( $storage, $snapshot, 'The unhealthy uniqueness contract must fail closed.', 'Unhealthy storage must never reach the recovery guard.' );
		self::assertCount( 1, $wpdb->stored_rows() );
		self::assertArrayNotHasKey( 'package_type', $wpdb->schema_tables[ ran_booster_table_name() ]['indexes'] );
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private static function row( string $source = PackageSource::BRANCH->value, int|string $source_revision = '1', ?string $credential_id = null, ?string $subdirectory = null, string $deployment_policy = DeploymentPolicy::AUTOMATIC->value, int|string $is_private = '0', string $branch = 'main', array $extra = array() ): array {
		return PackageStorageTestRepository::stored_row(
			array_replace(
				array(
					'branch'            => $branch,
					'private'           => $is_private,
					'credential_id'     => $credential_id,
					'subdirectory'      => $subdirectory,
					'deployment_policy' => $deployment_policy,
					'source'            => $source,
					'source_revision'   => $source_revision,
				),
				$extra
			)
		);
	}

	/** @param array<string, mixed> $row */
	private function hydrate_row( array $row, ?PackageStorageTestRepository $storage = null ): Package {
		global $wpdb;

		$wpdb->row = (object) $row;
		return ( $storage ?? $this->storage() )->find_for_test( self::DEFAULT_PACKAGE );
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function seed_row( array $row ): array {
		global $wpdb;

		$wpdb->rows[] = $row;
		return $row;
	}

	/** @return array<string, mixed> */
	private function seed_release_row( ?string $subdirectory = null ): array {
		return $this->seed_row( self::row( PackageSource::RELEASE_ASSET->value, 4, 'old-access', $subdirectory, DeploymentPolicy::MANUAL->value, 1, 'stable' ) );
	}

	/** @return array{0: PackageStorageTestRepository, 1: array{id:string,package:string,type:int,adoption_token:string,source:string,digest:string}} */
	private function recovery_fixture( bool $installed = false ): array {
		if ( $installed ) {
			$GLOBALS['ran_booster_storage_test_options'][ Database::VERSION_OPTION ] = false;
			( new Database() )->install();
		}
		$storage = $installed ? new PackageStorageTestRepository( new Database() ) : $this->storage();
		$this->adopt_managed_package( $storage );

		return array( $storage, $storage->recovery_record( self::DEFAULT_PACKAGE ) );
	}

	private static function repo( string $branch = 'main', bool $is_private = false, ?string $credential_id = null ): ManagedRepository {
		return new ManagedRepository( 'gh', 'owner/example', 'repository-id', $branch, $is_private, $credential_id );
	}

	private function adopt_managed_package( PackageStorageTestRepository $storage, string $identifier = self::DEFAULT_PACKAGE, string $provider = 'gh', string $provider_repository_id = '123' ): Package {
		$package = $this->managed_package( new ManagedRepository( $provider, 'owner/example', $provider_repository_id, 'main' ), $identifier );
		self::assertTrue( $storage->adopt_for_test( $package )->is_successful() );

		return $package;
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function edit_input( ManagedRepository $repository, mixed $adoption_token, int $expected_source_revision = 1, string $expected_source = PackageSource::BRANCH->value, ?string $subdirectory = null, string $deployment_policy = DeploymentPolicy::AUTOMATIC->value, array $extra = array() ): array {
		return array_replace(
			array(
				'repository'               => $repository,
				'deployment_policy'        => $deployment_policy,
				'subdirectory'             => $subdirectory,
				'expected_source'          => $expected_source,
				'expected_source_revision' => $expected_source_revision,
				'expected_adoption_token'  => $adoption_token,
			),
			$extra
		);
	}

	/** @return array<string, mixed> */
	private function release_managed_edit_input( mixed $adoption_token, ?string $subdirectory = null ): array {
		return $this->edit_input(
			self::repo( 'stable', true, 'new-access' ),
			$adoption_token,
			4,
			PackageSource::RELEASE_ASSET->value,
			$subdirectory,
			extra: array(
				'branch'        => 'stable',
				'private'       => true,
				'credential_id' => 'new-access',
			)
		);
	}

	/** @param array<string, mixed> $row */
	private static function assert_row_field( array $row, string $key, mixed $expected ): void {
		self::assertArrayHasKey( $key, $row );
		self::assertSame( $expected, $row[ $key ] );
	}

	/** @param array<string, mixed> $row */
	private static function assert_source_cas( array $row, string $source, int|string $revision ): void {
		self::assert_row_field( $row, 'source', $source );
		self::assert_row_field( $row, 'source_revision', $revision );
	}

	private static function assert_mutation_outcome( PackageMutationResult $result, PackageMutationStatus $status, string $diagnostic_id ): void {
		self::assertSame( $status, $result->get_status() );
		self::assertSame( $diagnostic_id, $result->get_diagnostic_id() );
	}

	private static function assert_storage_failure( callable $operation, string $diagnostic_id, string $message ): PackageStorageFailure {
		$failure = self::assert_throws( PackageStorageFailure::class, $operation, $message );
		self::assertSame( $diagnostic_id, $failure->get_diagnostic_id() );

		return $failure;
	}

	/** @param array{adoption_token: string, digest: string, ...} $snapshot */
	private function unlink_snapshot( PackageStorageTestRepository $storage, array $snapshot, ?callable $guard = null ): PackageMutationResult {
		return $storage->recover_unlink( self::DEFAULT_PACKAGE, $snapshot['adoption_token'], $snapshot['digest'], $guard ?? static function (): void {} );
	}

	/** @param array{adoption_token: string, digest: string, ...} $snapshot */
	private function assert_unlink_fails_before_guard( PackageStorageTestRepository $storage, array $snapshot, string $exception_message, string $guard_message ): void {
		$guard_called = new ArrayObject( array( 'called' => false ) );
		$failure      = self::assert_throws(
			PackageStorageFailure::class,
			fn () => $this->unlink_snapshot(
				$storage,
				$snapshot,
				static function () use ( $guard_called ): void {
					$guard_called['called'] = true;
				}
			),
			$exception_message
		);
		self::assertTrue( $failure->is_database_unsupported() );
		self::assertFalse( $guard_called['called'], $guard_message );
	}

	private function storage( int $type = 1 ): PackageStorageTestRepository {
		$lifecycle = new class() extends Database {
			public function require_ready(): void {
			}

			/** @return array{connection: \wpdb, table: string, prefix: string, database: string, handle: mixed, thread_id: string} */
			public function require_recovery_ready( ?object $expected_connection = null ): array {
				global $wpdb;
				$connection = $expected_connection instanceof \wpdb ? $expected_connection : $wpdb;
				return array(
					'connection' => $connection,
					'table'      => ran_booster_table_name(),
					'prefix'     => $connection->prefix,
					'database'   => $connection->database_name,
					'handle'     => $connection->dbh,
					'thread_id'  => '41',
				);
			}
		};

		return new PackageStorageTestRepository( $lifecycle, $type );
	}

	private function managed_package( ManagedRepository $repository, string $identifier = self::DEFAULT_PACKAGE ): Package {
		$package = new class( $identifier ) extends AbstractPackage {
			public function __construct( private readonly string $identifier = '' ) {
			}

			public function get_identifier(): string {
				return $this->identifier;
			}
		};
		$package->set_repository( $repository );

		return $package;
	}
}
