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
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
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
use RAN\Tests\Support\PackageStorageTestRepository;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/StorageTestEnvironment.php';

/** Contracts for package provider identity, source-revision CAS, hydration, and recovery unlinking. */
final class PackageProviderIdentityTest extends RANBoosterTestCase {

	private const string DEFAULT_PACKAGE = 'example/example.php';

	/** @var list<string> */
	private const array GUARD_ROLLBACK_QUERIES = array(
		'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE',
		'START TRANSACTION',
		'SAVEPOINT ran_booster_recovery_guard',
		'ROLLBACK',
	);

	private function install_fixture(): void {
		$GLOBALS['ran_booster_storage_test_options'][ Database::VERSION_OPTION ] = false;
		( new Database() )->install();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$ran_booster_storage_test_options = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Focused WordPress database test double.
		$wpdb = StorageTestWpdb::create();
	}

	public function test_provider_identity_round_trips_through_insert_and_hydration(): void {
		global $wpdb;

		$storage            = $this->storage();
		$package            = $this->package( self::DEFAULT_PACKAGE );
		$opaque_locator     = 'RocketsAreNostalgic/%2Fexample<tag>';
		$opaque_provider_id = '000123456789';
		$package->set_repository( new ManagedRepository( 'gh', $opaque_locator, $opaque_provider_id, 'main', false, 'credential-one' ) );
		$package->set_deployment_policy( DeploymentPolicy::AUTOMATIC );

		self::assertSame( PackageMutationStatus::CHANGED, $storage->adopt_for_test( $package )->get_status() );
		self::assertSame( 'gh', $wpdb->inserts[0][1]['provider'] );
		self::assertSame( 'branch', $wpdb->inserts[0][1]['source'] );
		self::assertSame( 1, $wpdb->inserts[0][1]['source_revision'] );
		self::assertArrayNotHasKey( 'host', $wpdb->inserts[0][1] );
		self::assertSame( $opaque_locator, $wpdb->inserts[0][1]['repository'] );
		self::assertSame( $opaque_provider_id, $wpdb->inserts[0][1]['provider_repository_id'], 'Stable IDs must remain opaque strings.' );

		$edit_result = $storage->edit_for_test(
			self::DEFAULT_PACKAGE,
			array(
				'repository'               => new ManagedRepository( 'gh', $opaque_locator, $opaque_provider_id, 'release', false, 'credential-one' ),
				'deployment_policy'        => DeploymentPolicy::AUTOMATIC->value,
				'subdirectory'             => null,
				'expected_source'          => PackageSource::BRANCH->value,
				'expected_source_revision' => 1,
				'expected_adoption_token'  => AdoptionIdentity::of( $package ),
			)
		);

		self::assertSame( PackageMutationStatus::CHANGED, $edit_result->get_status() );
		self::assertSame( 'gh', $wpdb->updates[0][1]['provider'] );
		self::assertSame( 'branch', $wpdb->updates[0][1]['source'] );
		self::assertSame( 2, $wpdb->updates[0][1]['source_revision'] );
		self::assertSame( 'branch', $wpdb->updates[0][2]['source'] );
		self::assertSame( 1, $wpdb->updates[0][2]['source_revision'] );
		self::assertArrayNotHasKey( 'host', $wpdb->updates[0][1] );
		self::assertSame( $opaque_provider_id, $wpdb->updates[0][1]['provider_repository_id'] );

		$wpdb->row = (object) $wpdb->rows[0];
		$hydrated  = $storage->find_for_test( self::DEFAULT_PACKAGE );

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
			$wpdb->row = (object) array_replace( $row, array( 'private' => $value ) );
			self::assertSame( in_array( $value, array( true, 1, '1', ' 1 ' ), true ), $storage->find_for_test( self::DEFAULT_PACKAGE )->is_private() );
		}

		foreach ( array( array( 'private' => 2 ), array( 'private' => '255' ), array( 'private' => null ), array() ) as $privacy ) {
			$without_privacy = $row;
			unset( $without_privacy['private'] );
			$wpdb->row = (object) array_merge( $without_privacy, $privacy );

			$failure = self::assert_throws(
				PackageStorageFailure::class,
				static fn () => $storage->find_for_test( self::DEFAULT_PACKAGE ),
				'Invalid stored privacy must not hydrate a managed package.'
			);
			self::assertSame( 'ran_booster_storage_invalid_provider_identity', $failure->get_diagnostic_id() );
		}
	}

	public function test_release_source_and_revision_hydrate_without_branch_fallback(): void {
		global $wpdb;

		$wpdb->row = (object) PackageStorageTestRepository::stored_row(
			array(
				'deployment_policy' => DeploymentPolicy::MANUAL->value,
				'source'            => PackageSource::RELEASE_ASSET->value,
				'source_revision'   => '7',
				'private'           => 0,
			)
		);

		$package = $this->storage()->find_for_test( self::DEFAULT_PACKAGE );

		self::assertSame( PackageSource::RELEASE_ASSET, $package->get_source() );
		self::assertSame( 7, $package->get_source_revision() );
	}

	#[TestWith( array( 'source', 'tag' ), 'unknown source' )]
	#[TestWith( array( 'source_revision', 0 ), 'zero revision' )]
	#[TestWith( array( 'source_revision', '01' ), 'leading-zero revision' )]
	public function test_malformed_stored_source_state_fails_closed( string $column, int|string $value ): void {
		global $wpdb;

		$wpdb->row = (object) PackageStorageTestRepository::stored_row(
			array(
				'deployment_policy' => DeploymentPolicy::MANUAL->value,
				'source_revision'   => 1,
				'private'           => 0,
				$column             => $value,
			)
		);

		$failure = self::assert_throws(
			InvalidArgumentException::class,
			fn () => $this->storage()->find_for_test( self::DEFAULT_PACKAGE ),
			'Expected malformed package source state to fail closed.'
		);
		self::assertStringNotContainsString( (string) $value, $failure->getMessage() );
	}

	public function test_adoption_and_branch_edit_cannot_overwrite_arelease_managed_row(): void {
		global $wpdb;

		$wpdb->rows[] = PackageStorageTestRepository::stored_row(
			array(
				'deployment_policy' => DeploymentPolicy::MANUAL->value,
				'source'            => PackageSource::RELEASE_ASSET->value,
				'source_revision'   => 4,
				'private'           => 0,
			)
		);

		$package = $this->package( self::DEFAULT_PACKAGE );
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'main' ) );

		$adopt_result = $this->storage()->adopt_for_test( $package );
		self::assertSame( PackageMutationStatus::CONFLICT, $adopt_result->get_status() );
		self::assertSame( 'ran_booster_storage_adoption_conflict', $adopt_result->get_diagnostic_id() );

		$non_branch = $this->package( 'other/other.php' );
		$non_branch->set_repository( new ManagedRepository( 'gh', 'owner/other', 'other-id', 'main' ) );
		$non_branch->set_source( PackageSource::RELEASE_ASSET, 1 );
		$source_result = $this->storage()->adopt_for_test( $non_branch );
		self::assertSame( PackageMutationStatus::CONFLICT, $source_result->get_status() );
		self::assertSame( 'ran_booster_storage_source_conflict', $source_result->get_diagnostic_id() );

		$edit_result = $this->storage()->edit_for_test(
			self::DEFAULT_PACKAGE,
			array(
				'repository'               => new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'main' ),
				'deployment_policy'        => DeploymentPolicy::AUTOMATIC->value,
				'subdirectory'             => null,
				'expected_source'          => PackageSource::BRANCH->value,
				'expected_source_revision' => 4,
				'expected_adoption_token'  => $wpdb->rows[0]['adoption_token'],
			)
		);
		self::assertSame( PackageMutationStatus::CONFLICT, $edit_result->get_status() );
		self::assertSame( 'ran_booster_storage_verification_conflict', $edit_result->get_diagnostic_id() );
		self::assertSame( array(), $wpdb->inserts );
		self::assertSame( PackageSource::RELEASE_ASSET->value, $wpdb->rows[0]['source'] );
		self::assertSame( 4, $wpdb->rows[0]['source_revision'] );
	}

	public function test_release_managed_edit_preserves_its_source_while_changing_access_and_policy(): void {
		global $wpdb;

		$wpdb->rows[] = $this->release_managed_row();

		$result = $this->storage()->edit_for_test(
			self::DEFAULT_PACKAGE,
			$this->release_managed_edit_input( $wpdb->rows[0]['adoption_token'] )
		);

		self::assertSame( PackageMutationStatus::CHANGED, $result->get_status() );
		self::assertSame( PackageSource::RELEASE_ASSET->value, $wpdb->updates[0][1]['source'] );
		self::assertSame( 5, $wpdb->updates[0][1]['source_revision'] );
		self::assertSame( PackageSource::RELEASE_ASSET->value, $wpdb->updates[0][2]['source'] );
		self::assertSame( 4, $wpdb->updates[0][2]['source_revision'] );
		self::assertSame( 'new-access', $wpdb->updates[0][1]['credential_id'] );
		self::assertSame( DeploymentPolicy::AUTOMATIC->value, $wpdb->updates[0][1]['deployment_policy'] );
		self::assertSame( 'owner/example', $wpdb->rows[0]['repository'] );
		self::assertSame( 'repository-id', $wpdb->rows[0]['provider_repository_id'] );
		self::assertSame( 'stable', $wpdb->rows[0]['branch'] );
		self::assertNull( $wpdb->rows[0]['subdirectory'] );
	}

	public function test_policy_only_and_noop_edits_keep_source_revision_and_enforce_expected_policy_and_revision_cas(): void {
		global $wpdb;

		$row          = PackageStorageTestRepository::stored_row(
			array(
				'credential_id'   => 'cred-one',
				'source_revision' => '4',
			)
		);
		$wpdb->rows[] = $row;
		$base_input   = array(
			'repository'               => new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'main', false, 'cred-one' ),
			'subdirectory'             => null,
			'expected_source'          => PackageSource::BRANCH->value,
			'expected_source_revision' => 4,
			'expected_adoption_token'  => $row['adoption_token'],
		);
		$storage      = $this->storage();

		foreach ( array( DeploymentPolicy::MANUAL, DeploymentPolicy::AUTOMATIC, DeploymentPolicy::AUTOMATIC ) as $policy ) {
			$result = $storage->edit_for_test( self::DEFAULT_PACKAGE, $base_input + array( 'deployment_policy' => $policy->value ) );
			self::assertTrue( $result->is_successful() );
			self::assertSame( 4, $wpdb->rows[0]['source_revision'] );
			self::assertSame( $policy->value, $wpdb->rows[0]['deployment_policy'] );
		}

		// Optional expected_deployment_policy rejects a lockless rollback against a concurrent policy-only edit.
		$updates_before_policy_conflict = count( $wpdb->updates );
		$policy_conflict                = $storage->edit_for_test(
			self::DEFAULT_PACKAGE,
			$base_input + array(
				'deployment_policy'          => DeploymentPolicy::MANUAL->value,
				'expected_deployment_policy' => DeploymentPolicy::DISABLED->value,
			)
		);
		self::assertSame( PackageMutationStatus::CONFLICT, $policy_conflict->get_status() );
		self::assertCount( $updates_before_policy_conflict, $wpdb->updates );
		self::assertSame( DeploymentPolicy::AUTOMATIC->value, $wpdb->rows[0]['deployment_policy'] );

		// A stale expected_source_revision still conflicts once a non-policy edit advances the revision.
		$wpdb->rows[0]['source_revision'] = '5';
		$stale                            = $storage->edit_for_test( self::DEFAULT_PACKAGE, $base_input + array( 'deployment_policy' => DeploymentPolicy::MANUAL->value ) );
		self::assertSame( PackageMutationStatus::CONFLICT, $stale->get_status() );
		self::assertSame( '5', $wpdb->rows[0]['source_revision'] );
		self::assertSame( DeploymentPolicy::AUTOMATIC->value, $wpdb->rows[0]['deployment_policy'] );
	}

	/** @return iterable<string, array{ManagedRepository, ?string}> */
	public static function non_policy_edit_changes(): iterable {
		yield 'branch' => array( new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'develop', false, 'cred-one' ), null );
		yield 'subdirectory' => array( new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'main', false, 'cred-one' ), 'packages/example' );
		yield 'private' => array( new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'main', true, 'cred-one' ), null );
		yield 'credential_id' => array( new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'main', false, 'cred-two' ), null );
	}

	#[DataProvider( 'non_policy_edit_changes' )]
	public function test_non_policy_field_edits_advance_source_revision( ManagedRepository $repository, ?string $subdirectory ): void {
		global $wpdb;

		$row          = PackageStorageTestRepository::stored_row(
			array(
				'credential_id'   => 'cred-one',
				'source_revision' => '4',
			)
		);
		$wpdb->rows[] = $row;

		$result = $this->storage()->edit_for_test(
			self::DEFAULT_PACKAGE,
			array(
				'repository'               => $repository,
				'deployment_policy'        => DeploymentPolicy::AUTOMATIC->value,
				'subdirectory'             => $subdirectory,
				'expected_source'          => PackageSource::BRANCH->value,
				'expected_source_revision' => 4,
				'expected_adoption_token'  => $row['adoption_token'],
			)
		);

		self::assertSame( PackageMutationStatus::CHANGED, $result->get_status() );
		self::assertSame( 5, $wpdb->rows[0]['source_revision'] );
	}

	public function test_release_managed_edit_accepts_legacy_empty_root_subdirectory(): void {
		global $wpdb;

		$wpdb->rows[] = $this->release_managed_row( '' );

		// Intentionally omit branch, private, and credential_id to verify they derive from the ManagedRepository.
		$result = $this->storage()->edit_for_test(
			self::DEFAULT_PACKAGE,
			array(
				'repository'               => new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'stable', true, 'new-access' ),
				'deployment_policy'        => DeploymentPolicy::AUTOMATIC->value,
				'subdirectory'             => null,
				'expected_source'          => PackageSource::RELEASE_ASSET->value,
				'expected_source_revision' => 4,
				'expected_adoption_token'  => $wpdb->rows[0]['adoption_token'],
			)
		);

		self::assertSame( PackageMutationStatus::CHANGED, $result->get_status() );
		self::assertSame( '', $wpdb->updates[0][2]['subdirectory'] );
		self::assertSame( PackageSource::RELEASE_ASSET->value, $wpdb->updates[0][2]['source'] );
		self::assertSame( 4, $wpdb->updates[0][2]['source_revision'] );
		self::assertNull( $wpdb->rows[0]['subdirectory'] );
	}

	#[TestWith( array( 'packages/example' ), 'preserved subdirectory' )]
	#[TestWith( array( null ), 'silently cleared subdirectory' )]
	public function test_legacy_release_managed_edit_with_subdirectory_conflicts_without_writing( ?string $requested_subdirectory ): void {
		global $wpdb;

		$wpdb->rows[] = $this->release_managed_row( 'packages/example' );

		$result = $this->storage()->edit_for_test(
			self::DEFAULT_PACKAGE,
			$this->release_managed_edit_input( $wpdb->rows[0]['adoption_token'], $requested_subdirectory )
		);

		self::assertSame( PackageMutationStatus::CONFLICT, $result->get_status() );
		self::assertSame( 'ran_booster_storage_source_conflict', $result->get_diagnostic_id() );
		self::assertSame( array(), $wpdb->updates );
		self::assertSame( 'packages/example', $wpdb->rows[0]['subdirectory'] );
	}

	public function test_hydration_retains_an_unavailable_provider_without_falling_back_to_git_hub(): void {
		global $wpdb;

		$wpdb->row = (object) PackageStorageTestRepository::stored_row(
			array(
				'repository'             => 'group/subgroup/package',
				'deployment_policy'      => DeploymentPolicy::MANUAL->value,
				'source_revision'        => 1,
				'provider'               => 'external-offline',
				'provider_repository_id' => 'opaque-external-id',
				'adoption_token'         => 'external-offline:opaque-external-id:12345678-1234-4234-8234-123456789abc',
				'private'                => 1,
				'credential_id'          => 'external-credential',
			)
		);

		$package = $this->storage()->find_for_test( self::DEFAULT_PACKAGE );

		self::assertSame( 'external-offline', $package->get_provider_code() );
		self::assertSame( 'group/subgroup/package', (string) $package->get_repository() );
		self::assertSame( 'opaque-external-id', $package->get_provider_repository_id() );
		self::assertSame( 'external-credential', $package->get_credential_id() );
		self::assertTrue( $package->is_private() );
	}

	#[TestWith( array( 'INVALID', PackageSource::BRANCH->value, 'INVALID' ), 'invalid provider code' )]
	#[TestWith( array( 'gh', PackageSource::RELEASE_ASSET->value, 'owner/example' ), 'legacy release row without stable repository id' )]
	public function test_invalid_stored_provider_identity_fails_closed_without_leaking_values(
		string $provider,
		string $source,
		string $forbidden_fragment
	): void {
		global $wpdb;

		// Intentionally omit id, package_type, and adoption_token to exercise legacy minimal stored rows.
		$wpdb->row = (object) array(
			'package'                => self::DEFAULT_PACKAGE,
			'repository'             => 'owner/example',
			'branch'                 => 'main',
			'provider'               => $provider,
			'provider_repository_id' => '',
			'private'                => 0,
			'credential_id'          => '',
			'deployment_policy'      => DeploymentPolicy::MANUAL->value,
			'source'                 => $source,
			'source_revision'        => 1,
			'subdirectory'           => null,
		);

		$failure = self::assert_throws(
			PackageStorageFailure::class,
			fn () => $this->storage()->find_for_test( self::DEFAULT_PACKAGE ),
			'Expected invalid stored provider identity to fail closed.'
		);
		self::assertSame( 'ran_booster_storage_invalid_provider_identity', $failure->get_diagnostic_id() );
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
		$base_input = array(
			'branch'                  => 'main',
			'deployment_policy'       => DeploymentPolicy::MANUAL->value,
			'subdirectory'            => '',
			'private'                 => '0',
			'credential_id'           => '',
			'expected_source'         => 'branch',
			'expected_adoption_token' => $wpdb->rows[0]['adoption_token'],
		);

		$storage->edit_for_test(
			self::DEFAULT_PACKAGE,
			$base_input + array(
				'repository'               => $repository,
				'type'                     => 'bb',
				'expected_source_revision' => 1,
			)
		);

		self::assertSame( 'gh', $wpdb->updates[0][1]['provider'], 'The repository owns provider identity; the old type alias is ignored.' );
		self::assertArrayNotHasKey( 'host', $wpdb->updates[0][1] );
		self::assertSame( '{new-opaque-id}', $wpdb->updates[0][1]['provider_repository_id'] );
		self::assertSame( 2, $wpdb->updates[0][1]['source_revision'] );
		self::assertSame( 1, $wpdb->updates[0][2]['source_revision'] );

		$result = $storage->edit_for_test(
			self::DEFAULT_PACKAGE,
			$base_input + array(
				'repository'               => 'owner/manual',
				'type'                     => 'gh',
				'provider_repository_id'   => 'obsolete-alias-id',
				'expected_source_revision' => 2,
			)
		);

		self::assertSame( PackageMutationStatus::FAILED, $result->get_status() );
		self::assertSame( 'ran_booster_storage_invalid_provider_identity', $result->get_diagnostic_id() );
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
		$failure                         = self::assert_throws(
			PackageStorageFailure::class,
			static fn () => $storage->native_recovery_record( self::DEFAULT_PACKAGE ),
			'Malformed management was interpreted as absence.'
		);
		self::assertSame( 'ran_booster_storage_invalid_provider_identity', $failure->get_diagnostic_id() );
	}

	#[TestWith( array( 'target/other.php' ), 'same-directory sibling' )]
	#[TestWith( array( 'target/nested/other.php' ), 'nested sibling' )]
	#[TestWith( array( 'TARGET/other.php' ), 'case-variant sibling' )]
	public function test_native_recovery_refuses_initial_and_late_directory_siblings( string $sibling ): void {
		global $wpdb;

		$storage = $this->storage();
		self::assertNull( $storage->native_recovery_record( 'target/main.php' ) );

		$this->adopt_managed_package( $storage, $sibling, 'bb' );
		self::assert_throws(
			PackageStorageFailure::class,
			static fn () => $storage->native_recovery_record( 'target/main.php' ),
			'Unreviewed sibling management was interpreted as absence.'
		);
		self::assertCount( 1, $wpdb->stored_rows() );
		self::assertNull( $storage->native_recovery_record( 'target-other/main.php' ) );

		// Seed a legacy/corrupt state where both a sibling and the exact row exist simultaneously.
		$wpdb->rows[] = PackageStorageTestRepository::stored_row(
			array(
				'id'                     => 2,
				'package'                => 'target/main.php',
				'repository'             => 'owner/exact',
				'provider'               => 'gh',
				'provider_repository_id' => '456',
				'adoption_token'         => AdoptionIdentity::create( 'gh', '456' ),
			)
		);
		self::assert_throws(
			PackageStorageFailure::class,
			static fn () => $storage->native_recovery_record( 'target/main.php' ),
			'The exact row concealed ambiguous sibling management.'
		);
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

		$storage = $this->storage();
		$this->adopt_managed_package( $storage );
		$snapshot                = $storage->recovery_record( self::DEFAULT_PACKAGE );
		$wpdb->rows[0]['branch'] = 'changed';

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
		self::assert_throws(
			RuntimeException::class,
			fn () => $this->unlink_snapshot(
				$storage,
				$snapshot,
				static function (): void {
					throw new RuntimeException( 'unresolved work' );
				}
			),
			'Unresolved work must abort deletion.',
			'unresolved work'
		);
		self::assertCount( 1, $wpdb->stored_rows() );
		self::assertSame( 'ROLLBACK', $wpdb->queries[ array_key_last( $wpdb->queries ) ] );
	}

	public function test_recovery_rolls_back_before_deleting_when_guard_changes_the_table_prefix(): void {
		global $wpdb;

		$storage = $this->storage();
		$this->adopt_managed_package( $storage );
		$snapshot      = $storage->recovery_record( self::DEFAULT_PACKAGE );
		$rows          = $wpdb->stored_rows();
		$prefix        = $wpdb->prefix;
		$wpdb->queries = array();

		try {
			$result = $this->unlink_snapshot(
				$storage,
				$snapshot,
				static function () use ( $wpdb, $prefix ): void {
					self::assertStringContainsString( 'FROM `test_db`.`' . $prefix . 'ran_booster_packages`', (string) end( $wpdb->read_queries ) );
					$wpdb->prefix = 'other_';
				}
			);
			self::assertSame( 'other_', $wpdb->prefix );
		} finally {
			$wpdb->prefix = $prefix;
		}

		self::assertSame( PackageMutationStatus::CONFLICT, $result->get_status() );
		self::assertSame( self::GUARD_ROLLBACK_QUERIES, $wpdb->queries );
		self::assertSame( array(), $wpdb->deletes );
		self::assertSame( $rows, $wpdb->stored_rows() );
	}

	#[TestWith( array( 'guard' ), 'during guard' )]
	#[TestWith( array( 'commit' ), 'during commit' )]
	#[TestWith( array( 'failure' ), 'commit failure' )]
	public function test_recovery_rejects_a_replaced_database_handle_or_failed_commit( string $phase ): void {
		global $wpdb;

		$storage = $this->storage();
		$this->adopt_managed_package( $storage );
		$snapshot      = $storage->recovery_record( self::DEFAULT_PACKAGE );
		$rows          = $wpdb->stored_rows();
		$original      = new StorageTestMysqli( $wpdb );
		$wpdb->dbh     = $original;
		$wpdb->queries = array();
		$replacement   = new StorageTestMysqli( $wpdb );
		$swap          = static function () use ( $wpdb, $replacement ): void {
			$wpdb->dbh = $replacement;
		};
		if ( 'commit' === $phase ) {
			$wpdb->before_commit = $swap;
		}
		$wpdb->fail_commit = 'failure' === $phase;

		$result = $this->unlink_snapshot( $storage, $snapshot, 'guard' === $phase ? $swap : null );

		if ( 'failure' === $phase ) {
			self::assertSame( $original, $wpdb->dbh );
			self::assertSame( PackageMutationStatus::FAILED, $result->get_status() );
			self::assertSame( array( 'COMMIT', 'ROLLBACK' ), array_slice( $wpdb->queries, -2 ) );
			self::assertSame( $rows, $wpdb->stored_rows() );
			return;
		}

		self::assertSame( $replacement, $wpdb->dbh );
		if ( 'commit' === $phase ) {
			self::assertSame( PackageMutationStatus::FAILED, $result->get_status() );
			self::assertCount( 7, $wpdb->queries );
			self::assertSame( array( 'COMMIT', 'ROLLBACK' ), array_slice( $wpdb->queries, -2 ) );
			return;
		}

		self::assertSame( PackageMutationStatus::CONFLICT, $result->get_status() );
		self::assertSame( self::GUARD_ROLLBACK_QUERIES, $wpdb->queries );
		self::assertSame( array(), $wpdb->deletes );
		self::assertSame( $rows, $wpdb->stored_rows() );
	}

	#[TestWith( array( 'before transaction' ), 'before transaction' )]
	#[TestWith( array( 'during guard' ), 'during guard' )]
	#[TestWith( array( 'release' ), 'failed savepoint release' )]
	public function test_recovery_refuses_database_drift_and_failed_guard_release( string $phase ): void {
		global $wpdb;

		$storage = $this->storage();
		$this->adopt_managed_package( $storage );
		$snapshot      = $storage->recovery_record( self::DEFAULT_PACKAGE );
		$wpdb->queries = array();
		$wpdb->deletes = array();

		if ( 'before transaction' === $phase ) {
			$wpdb->before_database_read = static function () use ( $wpdb ): void {
				$wpdb->database_name = 'other';
			};
		}
		if ( 'release' === $phase ) {
			$wpdb->query_failure_contains = 'RELEASE SAVEPOINT';
		}

		$result = $this->unlink_snapshot(
			$storage,
			$snapshot,
			static function () use ( $wpdb, $phase ): void {
				if ( 'during guard' === $phase ) {
					$wpdb->database_name = 'other';
				}
			}
		);

		self::assertSame( 'before transaction' === $phase ? PackageMutationStatus::FAILED : PackageMutationStatus::CONFLICT, $result->get_status(), $phase );
		self::assertSame( array(), $wpdb->deletes, $phase );
		self::assertSame( array(), array_values( array_filter( $wpdb->queries, static fn ( string $query ): bool => str_starts_with( $query, 'DELETE ' ) ) ), $phase );
		if ( 'before transaction' === $phase ) {
			self::assertNotContains( 'START TRANSACTION', $wpdb->queries );
		}
		if ( 'release' === $phase ) {
			self::assertContains( 'RELEASE SAVEPOINT ran_booster_recovery_guard', $wpdb->queries );
		}
		self::assertNotContains( 'COMMIT', $wpdb->queries, $phase );
		self::assertCount( 1, $wpdb->stored_rows(), $phase );
	}

	public function test_recovery_refuses_unknown_or_malformed_token_and_identity_disagreement(): void {
		global $wpdb;

		$storage = $this->storage();
		$this->adopt_managed_package( $storage );

		foreach ( array( null, '', 'gh:123:bad', AdoptionIdentity::create( 'gh', '456' ) ) as $token ) {
			$wpdb->rows[0]['adoption_token'] = $token;
			$failure                         = self::assert_throws(
				PackageStorageFailure::class,
				static fn () => $storage->recovery_record( self::DEFAULT_PACKAGE ),
				'Invalid lifetime must be explicitly refused.'
			);
			self::assertSame( 'ran_booster_storage_invalid_provider_identity', $failure->get_diagnostic_id() );
			self::assertSame( $token, $wpdb->stored_rows()[0]['adoption_token'] );
		}
	}

	public function test_repository_replacement_cannot_adopt_or_edit_with_old_lifetime(): void {
		global $wpdb;

		$storage = $this->storage();
		$package = $this->adopt_managed_package( $storage );
		$token   = AdoptionIdentity::of( $package );

		$package->set_repository( new ManagedRepository( 'gh', 'owner/replacement', '456', 'main' ) );
		$adopt_conflict = $storage->adopt_for_test( $package );
		self::assertSame( PackageMutationStatus::CONFLICT, $adopt_conflict->get_status() );
		self::assertSame( 'ran_booster_storage_adoption_conflict', $adopt_conflict->get_diagnostic_id() );

		$result = $storage->edit_for_test(
			self::DEFAULT_PACKAGE,
			array(
				'repository'               => $package->get_repository(),
				'subdirectory'             => null,
				'expected_source'          => 'branch',
				'expected_source_revision' => 1,
				'expected_adoption_token'  => $token,
			)
		);
		self::assertSame( PackageMutationStatus::CONFLICT, $result->get_status() );
		self::assertSame( 'ran_booster_storage_source_conflict', $result->get_diagnostic_id() );
		self::assertSame( '123', $wpdb->stored_rows()[0]['provider_repository_id'] );
		self::assertSame( $token, $wpdb->stored_rows()[0]['adoption_token'] );

		// A package still carrying a stale adoption token cannot be re-adopted even after the row is removed.
		$wpdb->rows         = array();
		$stale_token_result = $storage->adopt_for_test( $package );
		self::assertSame( PackageMutationStatus::CONFLICT, $stale_token_result->get_status() );
		self::assertSame( 'ran_booster_storage_adoption_conflict', $stale_token_result->get_diagnostic_id() );
		self::assertSame( array(), $wpdb->stored_rows() );
	}

	#[TestWith( array( 'delete' ), 'delete failure' )]
	#[TestWith( array( 'readback' ), 'readback failure' )]
	#[TestWith( array( 'commit' ), 'commit failure' )]
	public function test_recovery_delete_and_readback_failures_rollback_without_success( string $failure ): void {
		global $wpdb;

		$storage = $this->storage();
		$this->adopt_managed_package( $storage );
		$snapshot = $storage->recovery_record( self::DEFAULT_PACKAGE );

		if ( 'delete' === $failure ) {
			$wpdb->delete_result = false;
		} elseif ( 'readback' === $failure ) {
			$wpdb->successful_reads_before_failure = 1;
		} else {
			$wpdb->query_failure_contains = 'COMMIT';
		}

		$result = $this->unlink_snapshot( $storage, $snapshot );

		self::assertFalse( $result->is_successful() );
		self::assertCount( 1, $wpdb->stored_rows() );
		self::assertSame( $snapshot['adoption_token'], $wpdb->stored_rows()[0]['adoption_token'] );
		self::assertSame( 'ROLLBACK', $wpdb->queries[ array_key_last( $wpdb->queries ) ] );
	}

	#[TestWith( array( 'case' ), 'case-variant collation alias' )]
	#[TestWith( array( 'duplicate' ), 'duplicate rows' )]
	public function test_recovery_rejects_collation_alias_and_duplicate_rows_without_interpreting_corruption( string $failure_mode ): void {
		global $wpdb;

		$storage = $this->storage();
		$this->adopt_managed_package( $storage );

		$row = (object) $wpdb->rows[0];
		if ( 'case' === $failure_mode ) {
			$row->package         = 'Example/example.php';
			$wpdb->forced_results = array( $row );
		} else {
			$wpdb->forced_results = array( $row, clone $row );
		}

		$error = self::assert_throws(
			PackageStorageFailure::class,
			static fn () => $storage->recovery_record( self::DEFAULT_PACKAGE ),
			'An inexact target must not receive recovery confirmation.'
		);
		self::assertSame( 'ran_booster_storage_duplicate_package', $error->get_diagnostic_id() );
		self::assertCount( 1, $wpdb->stored_rows() );
	}

	#[TestWith( array( 'SHOW ENGINES' ), 'capability probe' )]
	#[TestWith( array( 'SHOW INDEX FROM `test_db`.`wp_ran_booster_deployment_attempts`' ), 'schema read' )]
	public function test_recovery_refuses_prefix_change_during_admission_before_transaction( string $change_prefix_query ): void {
		global $wpdb;

		$this->install_fixture();
		$connection                 = StorageTestWpdb::create();
		$prefix_state               = new ArrayObject( array( 'change' => false ) );
		$connection->on_get_results = static function ( string $query, Closure $fallback ) use ( $connection, $prefix_state, $change_prefix_query ): ?array {
			$rows = $fallback( $query );
			if ( (bool) $prefix_state['change'] && $change_prefix_query === $query ) {
				$connection->prefix = 'other_';
			}

			return $rows;
		};
		$connection->schema_tables  = $wpdb->schema_tables;
		$connection->schema_tables['other_ran_booster_packages']            = $wpdb->schema_tables['wp_ran_booster_packages'];
		$connection->schema_tables['other_ran_booster_deployment_attempts'] = $wpdb->schema_tables['wp_ran_booster_deployment_attempts'];
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Recovery must inspect the schema through the live fixture connection.
		$wpdb    = $connection;
		$storage = new PackageStorageTestRepository( new Database() );
		$this->adopt_managed_package( $storage );
		$snapshot                 = $storage->recovery_record( self::DEFAULT_PACKAGE );
		$storage                  = new PackageStorageTestRepository( new Database() );
		$rows                     = $connection->stored_rows();
		$connection->queries      = array();
		$connection->read_queries = array();
		$prefix_state['change']   = true;

		$this->assert_unlink_fails_before_guard(
			$storage,
			$snapshot,
			'Recovery admission must reject a changed prefix.',
			'A changed prefix must never reach the recovery guard.'
		);
		self::assertSame( 'other_', $connection->prefix );
		if ( 'SHOW ENGINES' === $change_prefix_query ) {
			self::assertSame( array( 'SELECT DATABASE() AS db_name', 'SHOW ENGINES' ), $connection->read_queries );
		}
		self::assertSame( array(), $connection->queries );
		self::assertSame( array(), $connection->deletes );
		self::assertSame( $rows, $connection->stored_rows() );
	}

	public function test_unhealthy_schema_refuses_recovery_before_guard_or_deletion(): void {
		global $wpdb;

		$this->install_fixture();
		$storage = new PackageStorageTestRepository( new Database() );
		$this->adopt_managed_package( $storage );
		$snapshot = $storage->recovery_record( self::DEFAULT_PACKAGE );
		unset( $wpdb->schema_tables[ ran_booster_table_name() ]['indexes']['package_type'] );

		$read_failure = self::assert_throws(
			PackageStorageFailure::class,
			static fn () => $storage->recovery_record( self::DEFAULT_PACKAGE ),
			'The unhealthy uniqueness contract must fail closed.'
		);
		self::assertTrue( $read_failure->is_database_unsupported() );

		$this->assert_unlink_fails_before_guard(
			$storage,
			$snapshot,
			'The unhealthy uniqueness contract must fail closed.',
			'Unhealthy storage must never reach the recovery guard.'
		);
		self::assertCount( 1, $wpdb->stored_rows() );
		self::assertArrayNotHasKey( 'package_type', $wpdb->schema_tables[ ran_booster_table_name() ]['indexes'] );
	}

	private function adopt_managed_package(
		PackageStorageTestRepository $storage,
		string $identifier = self::DEFAULT_PACKAGE,
		string $provider = 'gh',
		string $provider_repository_id = '123'
	): Package {
		$package = $this->package( $identifier );
		$package->set_repository( new ManagedRepository( $provider, 'owner/example', $provider_repository_id, 'main' ) );
		self::assertTrue( $storage->adopt_for_test( $package )->is_successful() );

		return $package;
	}

	/** @return array<string, mixed> */
	private function release_managed_row( ?string $subdirectory = null ): array {
		return PackageStorageTestRepository::stored_row(
			array(
				'branch'            => 'stable',
				'private'           => 1,
				'credential_id'     => 'old-access',
				'subdirectory'      => $subdirectory,
				'deployment_policy' => DeploymentPolicy::MANUAL->value,
				'source'            => PackageSource::RELEASE_ASSET->value,
				'source_revision'   => 4,
			)
		);
	}

	/** @return array<string, mixed> */
	private function release_managed_edit_input( mixed $adoption_token, ?string $subdirectory = null ): array {
		return array(
			'repository'               => new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'stable', true, 'new-access' ),
			'branch'                   => 'stable',
			'deployment_policy'        => DeploymentPolicy::AUTOMATIC->value,
			'subdirectory'             => $subdirectory,
			'private'                  => true,
			'credential_id'            => 'new-access',
			'expected_source'          => PackageSource::RELEASE_ASSET->value,
			'expected_source_revision' => 4,
			'expected_adoption_token'  => $adoption_token,
		);
	}

	/** @param array{adoption_token: string, digest: string, ...} $snapshot */
	private function unlink_snapshot( PackageStorageTestRepository $storage, array $snapshot, ?callable $guard = null ): PackageMutationResult {
		return $storage->recover_unlink( self::DEFAULT_PACKAGE, $snapshot['adoption_token'], $snapshot['digest'], $guard ?? static function (): void {} );
	}

	/** @param array{adoption_token: string, digest: string, ...} $snapshot */
	private function assert_unlink_fails_before_guard(
		PackageStorageTestRepository $storage,
		array $snapshot,
		string $exception_message,
		string $guard_message
	): void {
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

	/**
	 * Assert that a callable throws the expected exception and return it for follow-up assertions.
	 *
	 * @template T of Throwable
	 * @param class-string<T>   $expected_class
	 * @param callable(): mixed $callback
	 * @return T
	 */
	private static function assert_throws( string $expected_class, callable $callback, string $failure_message, ?string $expected_message = null ): Throwable {
		$caught = null;
		try {
			$callback();
		} catch ( Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof $expected_class ) {
				throw $failure;
			}
			$caught = $failure;
		}

		self::assertInstanceOf( $expected_class, $caught, $failure_message );
		if ( null !== $expected_message ) {
			self::assertSame( $expected_message, $caught->getMessage(), $failure_message );
		}

		return $caught;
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

	private function package( string $identifier ): Package {
		return new class( $identifier ) extends AbstractPackage {

			public function __construct( private readonly string $identifier = '' ) {
			}

			public function get_identifier(): string {
				return $this->identifier;
			}
		};
	}
}
