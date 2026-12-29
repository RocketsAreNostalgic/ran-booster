<?php
/**
 * Storage contract tests for package persistence failures, transactions, and post-commit options.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Storage;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\Storage\Database;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\Storage\PackageModel;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageMutationStatus;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RANBoosterTestCase;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\AssertsNoPhpWarnings;
use RAN\Tests\Support\PackageStorageTestRepository;
use RAN\WordPress\ManagedReleaseConfiguration;
use RuntimeException;

require_once __DIR__ . '/StorageTestEnvironment.php';
require_once __DIR__ . '/GitHubVisibilityCacheFunctions.php';
require_once dirname( __DIR__ ) . '/WordPress/disposable-management-cleanup.php';

/** Contracts for package storage failures, transactions, privacy validation, and post-commit option updates. */
final class PackagePersistenceFailureTest extends RANBoosterTestCase {

	use AssertsExceptions;
	use AssertsNoPhpWarnings;

	private const string DEFAULT_PACKAGE        = 'example/example.php';
	private const string DEFAULT_ADOPTION_TOKEN = 'gh:repository-id:12345678-1234-4234-8234-123456789abc';

	/** @var array<string, mixed> */
	private const array HIDE_GITHUB_SETTINGS = array(
		'hide_github'  => true,
		'history_days' => 11,
	);

	/** @var array<string, mixed> */
	private const array EXPECTED_CLEARED_GENERAL_SETTINGS = array(
		'hide_github'  => false,
		'history_days' => 11,
		'_revisions'   => array(
			'hide_github'           => 1,
			'self_update_discovery' => 0,
			'numeric'               => 0,
		),
	);

	#[Before]
	protected function set_up(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$ran_booster_storage_test_options                     = array();
		$GLOBALS['ran_booster_attempt_cache_deletes']         = array();
		$GLOBALS['ran_booster_storage_test_persistent_cache'] = array();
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

	private function install_fixture(): void {
		$GLOBALS['ran_booster_storage_test_options'][ Database::VERSION_OPTION ] = false;
		( new Database() )->install();
	}

	/** @return array<string, array{int, string}> */
	public static function direct_fixture_cleanup_cases(): array {
		$cases = array();
		foreach ( array(
			1 => 'plugin',
			2 => 'theme',
		) as $type => $label ) {
			foreach ( array( 'current', 'absent', 'read-failure', 'false-write', 'zero-write', 'readback-failure', 'replacement' ) as $state ) {
				$cases[ $label . ':' . $state ] = array( $type, $state );
			}
		}

		return $cases;
	}

	#[DataProvider( 'direct_fixture_cleanup_cases' )]
	public function test_direct_fixture_cleanup_preserves_exact_record_and_failures( int $type, string $state ): void {
		global $wpdb;

		$this->install_fixture();
		$id         = 1 === $type ? 'fixture/fixture.php' : 'fixture';
		$row        = $this->stored_row(
			array(
				'package'                => $id,
				'package_type'           => $type,
				'provider_repository_id' => 'repo',
				'adoption_token'         => 'gh:repo:12345678-1234-4234-8234-123456789abc',
			)
		);
		$unrelated  = array_replace(
			$row,
			array(
				'id'           => 2,
				'package'      => 'unrelated',
				'package_type' => 2,
			)
		);
		$wpdb->rows = 'absent' === $state ? array( $unrelated ) : array( $row, $unrelated );
		$lifecycle  = $this->ready_recovery_database();
		$repository = 1 === $type ? new PluginRepository( $lifecycle ) : new ThemeRepository( $lifecycle );

		match ( $state ) {
			'read-failure'     => $wpdb->read_failure                    = true,
			'false-write'      => $wpdb->query_failure_contains          = 'DELETE FROM',
			'zero-write'       => $wpdb->delete_result                   = 0,
			'readback-failure' => $wpdb->successful_reads_before_failure = 2,
			'replacement'      => $repository                            = new class( $lifecycle, $type ) extends PluginRepository {
				public function __construct( Database $db, private int $type ) {
					parent::__construct( $db );
				}

				protected function package_type(): int {
					return $this->type;
				}

				public function recovery_record( string $identifier ): array {
					$record                                     = parent::recovery_record( $identifier );
					$GLOBALS['wpdb']->rows[0]['adoption_token'] = 'gh:repo:22345678-1234-4234-8234-123456789abc';
					return $record;
				}
			},
			default            => null,
		};

		if ( in_array( $state, array( 'current', 'absent' ), true ) ) {
			ran_booster_cleanup_fixture_management( $repository, $id );
		} else {
			self::assert_throws(
				RuntimeException::class,
				static fn () => ran_booster_cleanup_fixture_management( $repository, $id ),
				'Cleanup failure state must throw RuntimeException: ' . $state
			);
		}

		self::assertContains( $unrelated, $wpdb->rows );
		if ( in_array( $state, array( 'current', 'absent', 'readback-failure' ), true ) ) {
			self::assertSame( array( $unrelated ), $wpdb->rows );
		} else {
			self::assertCount( 2, $wpdb->rows );
		}
		if ( 'replacement' === $state ) {
			self::assertSame( 'gh:repo:22345678-1234-4234-8234-123456789abc', $wpdb->rows[0]['adoption_token'] );
		}
	}

	public function test_empty_query_is_distinct_from_database_and_malformed_result_failures(): void {
		global $wpdb;

		$storage = $this->storage();
		self::assertSame( array(), $storage->all_deployment_plugins() );

		$wpdb->last_error = 'database details must not escape';
		$failure          = self::assert_throws( PackageStorageFailure::class, static fn () => $storage->all_deployment_plugins(), 'Expected a query failure.' );
		self::assertSame( 'ran_booster_storage_query_failed', $failure->get_diagnostic_id() );
		self::assertStringNotContainsString( 'database details', $failure->getMessage() );

		$wpdb->last_error = '';
		foreach ( array(
			array( 'not-a-row' ),
			array( (object) $this->stored_row(), 'not-a-row' ),
		) as $forced_results ) {
			$wpdb->forced_results = $forced_results;
			$malformed            = self::assert_throws( PackageStorageFailure::class, static fn () => $storage->all_deployment_plugins(), 'Malformed result rows must fail inventory hydration.' );
			self::assertSame( 'ran_booster_storage_query_failed', $malformed->get_diagnostic_id() );
		}
	}

	public function test_inventory_rejects_invalid_privacy_after_a_valid_installed_row(): void {
		global $wpdb;

		$wpdb->rows = array(
			$this->stored_row(),
			$this->stored_row(
				array(
					'package' => 'other/other.php',
					'private' => 2,
				)
			),
		);
		self::assert_throws( PackageStorageFailure::class, fn () => $this->storage()->all_deployment_plugins(), 'Invalid stored privacy must fail inventory hydration.' );
		self::assertSame( array(), $wpdb->updates );
		self::assertSame( array(), $wpdb->deletes );
	}

	#[TestWith( array( 'unsupported' ), 'unsupported MySQL version' )]
	#[TestWith( array( 'cached_failure' ), 'cached lifecycle failure' )]
	public function test_unavailable_database_blocks_package_reads_and_writes_before_table_access( string $mode ): void {
		global $ran_booster_storage_test_options, $wpdb;

		if ( 'unsupported' === $mode ) {
			$wpdb->server_info = '5.7.44';
			$storage           = $this->storage();
			$failure_message   = 'Unsupported package storage operations must fail closed.';
		} else {
			$lifecycle = new Database( $wpdb );
			$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = 'not-a-version';
			self::assert_throws( DatabaseLifecycleFailure::class, static fn () => $lifecycle->require_ready(), 'Expected the lifecycle to enter its safe state.' );
			$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = Database::$booster_db_version;
			$wpdb->read_failure = true;
			$storage            = $this->storage( true, $lifecycle );
			$failure_message    = 'Cached lifecycle failures must block package storage.';
		}

		foreach ( array(
			array( null, static fn () => $storage->all_deployment_plugins() ),
			array( PackageStorageOperation::UPDATE, fn (): PackageMutationResult => $storage->edit_plugin( self::DEFAULT_PACKAGE, $this->edit_input() ) ),
			array( PackageStorageOperation::INSERT, fn (): PackageMutationResult => $this->admit_for_path( $storage, 'adopt' ) ),
			array( PackageStorageOperation::INSERT, fn (): PackageMutationResult => $this->admit_for_path( $storage, 'release_adopt' ) ),
		) as [ $operation, $callback ] ) {
			$failure = self::assert_throws( PackageStorageFailure::class, $callback, $failure_message );
			self::assertSame( 'ran_booster_storage_database_unsupported', $failure->get_diagnostic_id() );
			if ( null !== $operation ) {
				self::assertSame( $operation, $failure->get_operation() );
			}
		}

		self::assertSame( array(), $wpdb->queries );
		self::assertSame( array(), $wpdb->updates );
		self::assertSame( array(), $wpdb->inserts );
		self::assertSame( array(), $wpdb->deletes );
		self::assertSame( '', $wpdb->last_error );
	}

	public function test_management_presence_uses_the_unhydrated_management_row(): void {
		global $wpdb;

		$storage = $this->storage();
		self::assertFalse( $storage->has_management_record( self::DEFAULT_PACKAGE ) );

		$wpdb->rows[] = array(
			'id'           => 12,
			'package'      => self::DEFAULT_PACKAGE,
			'package_type' => 1,
		);
		self::assertTrue( $storage->has_management_record( self::DEFAULT_PACKAGE ) );

		$wpdb->last_error = 'database details must not escape';
		$this->expectException( PackageStorageFailure::class );
		$storage->has_management_record( self::DEFAULT_PACKAGE );
	}

	public function test_insert_and_update_results_are_verified_against_authoritative_state(): void {
		global $wpdb;

		$storage = $this->storage();
		$package = $this->package();

		$wpdb->insert_result = false;
		self::assertSame( PackageMutationStatus::FAILED, $storage->adopt( $package )->get_status() );

		$wpdb->insert_result = null;
		self::assertSame( PackageMutationStatus::CHANGED, $storage->adopt( $package )->get_status() );
		$token = AdoptionIdentity::of( $package );
		self::assertIsString( $token );

		$edit_input = $this->edit_input(
			array(
				'expected_adoption_token' => $token,
				'repository'              => new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'next' ),
			)
		);

		$wpdb->update_result = 0;
		$wpdb->apply_writes  = false;
		self::assertSame( PackageMutationStatus::CONFLICT, $storage->edit_plugin( self::DEFAULT_PACKAGE, $edit_input )->get_status() );

		$wpdb->update_result = 1;
		$result              = $storage->edit_plugin( self::DEFAULT_PACKAGE, $edit_input );
		self::assertSame( PackageMutationStatus::CONFLICT, $result->get_status() );
		self::assertSame( PackageStorageOperation::UPDATE, $result->get_operation() );
		self::assertSame( 'ran_booster_storage_verification_conflict', $result->get_diagnostic_id() );

		$wpdb->rows          = array();
		$wpdb->update_result = 0;
		self::assertSame( PackageMutationStatus::CONFLICT, $storage->edit_plugin( 'missing/example.php', $this->edit_input() )->get_status() );
	}

	public function test_adoption_inserts_only_when_no_management_record_exists(): void {
		global $wpdb;

		$storage = $this->storage();
		$package = $this->package();

		$result = $storage->adopt( $package );
		self::assertSame( PackageMutationStatus::CHANGED, $result->get_status() );
		self::assertSame( PackageStorageOperation::INSERT, $result->get_operation() );
		self::assertCount( 1, $wpdb->inserts );

		$conflict = $storage->adopt( $package );
		self::assertSame( PackageMutationStatus::CONFLICT, $conflict->get_status() );
		self::assertSame( 'ran_booster_storage_adoption_conflict', $conflict->get_diagnostic_id() );
		self::assertCount( 1, $wpdb->inserts );
	}

	#[TestWith( array( true, '' ), 'empty identifier' )]
	#[TestWith( array( false, self::DEFAULT_PACKAGE ), 'uninstalled package' )]
	public function test_storage_rejects_an_empty_or_uninstalled_package_identity_before_any_write( bool $package_exists, string $identifier ): void {
		global $wpdb;

		$storage = $this->storage( $package_exists );
		$package = $this->package( $identifier );
		$adopt   = $storage->adopt( $package );
		$edit    = $storage->edit_plugin( (string) $package->get_identifier(), $this->edit_input() );

		self::assertSame( PackageMutationStatus::FAILED, $adopt->get_status() );
		self::assertSame( PackageMutationStatus::FAILED, $edit->get_status() );
		self::assertSame( 'ran_booster_storage_invalid_package_identity', $adopt->get_diagnostic_id() );
		self::assertSame( 'ran_booster_storage_invalid_package_identity', $edit->get_diagnostic_id() );
		self::assertSame( array(), $wpdb->inserts );
		self::assertSame( array(), $wpdb->updates );
	}

	public function test_edit_rejects_omitted_repository_key_without_php_warning_or_write(): void {
		global $wpdb;

		$input = $this->edit_input();
		unset( $input['repository'] );

		$result = self::assert_no_php_warnings(
			fn (): PackageMutationResult => $this->storage()->edit_plugin( self::DEFAULT_PACKAGE, $input )
		);

		self::assertSame( PackageMutationStatus::FAILED, $result->get_status() );
		self::assertSame( 'ran_booster_storage_invalid_provider_identity', $result->get_diagnostic_id() );
		self::assertSame( array(), $wpdb->updates );
	}

	/** @return array<string, array{string}> */
	public static function admission_paths(): array {
		return array(
			'branch adopt'  => array( 'adopt' ),
			'release adopt' => array( 'release_adopt' ),
		);
	}

	#[DataProvider( 'admission_paths' )]
	public function test_adoption_treats_alate_management_row_as_aconflict_rather_than_overwriting_it( string $path ): void {
		global $wpdb;

		$wpdb->insert_result   = false;
		$wpdb->insert_race_row = $this->stored_row();
		$result                = $this->admit_for_path( $this->storage(), $path );

		self::assertSame( PackageMutationStatus::CONFLICT, $result->get_status(), $path );
		self::assertSame( 'ran_booster_storage_adoption_conflict', $result->get_diagnostic_id(), $path );
		self::assertFalse( $wpdb->in_transaction, $path );

		$select              = 'read: SELECT p.*, p.package_type AS type FROM `wp_ran_booster_packages` p WHERE package_type = 1';
		$reversed_log        = array_reverse( $wpdb->statement_log, true );
		$insert_index        = array_search( 'insert: wp_ran_booster_packages', $wpdb->statement_log, true );
		$rollback_index      = array_search( 'query: ROLLBACK', $wpdb->statement_log, true );
		$locked_read_index   = array_search( $select . ' FOR UPDATE', $reversed_log, true );
		$conflict_read_index = array_search( $select, $reversed_log, true );

		self::assertIsInt( $insert_index, $path );
		self::assertIsInt( $rollback_index, $path );
		self::assertIsInt( $locked_read_index, $path );
		self::assertIsInt( $conflict_read_index, $path );
		self::assertLessThan( $insert_index, $locked_read_index, $path . ' must lock package rows FOR UPDATE before inserting.' );
		self::assertLessThan( $rollback_index, $insert_index, $path . ' must roll back after the failed insert.' );
		self::assertLessThan( $conflict_read_index, $rollback_index, $path . ' must roll back before reading package_rows() for conflict detection.' );
	}

	public function test_release_adoption_prepares_storage_before_starting_transaction(): void {
		global $wpdb;

		$lifecycle = new class( $wpdb ) extends Database {
			public bool $saw_transaction_on_first_check = false;
			public int $calls                           = 0;

			public function require_ready(): void {
				global $wpdb;
				++$this->calls;
				if ( 1 === $this->calls ) {
					$this->saw_transaction_on_first_check = $wpdb->in_transaction;
					$wpdb->statement_log[]                = 'lifecycle: require_ready';
				}
				parent::require_ready();
			}
		};

		$result = $this->admit_for_path( $this->storage( true, $lifecycle ), 'release_adopt' );
		self::assertSame( PackageMutationStatus::CHANGED, $result->get_status() );
		self::assertFalse( $lifecycle->saw_transaction_on_first_check );

		$ready_index = array_search( 'lifecycle: require_ready', $wpdb->statement_log, true );
		$iso_index   = array_search( 'query: SET TRANSACTION ISOLATION LEVEL SERIALIZABLE', $wpdb->statement_log, true );
		$start_index = array_search( 'query: START TRANSACTION', $wpdb->statement_log, true );
		self::assertIsInt( $ready_index );
		self::assertIsInt( $iso_index );
		self::assertIsInt( $start_index );
		self::assertLessThan( $iso_index, $ready_index );
		self::assertLessThan( $start_index, $ready_index );
	}

	#[DataProvider( 'admission_paths' )]
	public function test_adoption_failed_commit_rolls_back_and_leaves_connection_clean( string $path ): void {
		global $wpdb;

		$storage           = $this->storage();
		$wpdb->fail_commit = true;
		$this->assert_ambiguous_write( $this->admit_for_path( $storage, $path ), PackageStorageOperation::INSERT );
		self::assertFalse( $wpdb->in_transaction, $path );
		self::assertSame( array(), $wpdb->rows, $path );

		$commit_index   = array_search( 'COMMIT', $wpdb->queries, true );
		$rollback_index = array_search( 'ROLLBACK', $wpdb->queries, true );
		self::assertIsInt( $commit_index, $path );
		self::assertIsInt( $rollback_index, $path );
		self::assertGreaterThan( $commit_index, $rollback_index, $path );

		$wpdb->fail_commit = false;
		self::assertSame( PackageMutationStatus::CHANGED, $this->admit_for_path( $storage, $path )->get_status(), $path );
		self::assertFalse( $wpdb->in_transaction, $path );
		self::assertCount( 1, $wpdb->rows, $path );
	}

	public function test_package_privacy_matches_mysql_tinyint_scalars_after_public_and_private_writes(): void {
		global $wpdb;

		$wpdb->coerce_private_as_mysql_tinyint = true;
		$storage                               = $this->storage();
		$package                               = $this->package();

		self::assertSame( PackageMutationStatus::CHANGED, $storage->adopt( $package )->get_status() );
		self::assertSame( 0, $wpdb->inserts[0][1]['private'] );
		self::assertSame( '0', $wpdb->rows[0]['private'] );
		$token = AdoptionIdentity::of( $package );
		self::assertIsString( $token );

		$public_edit = $this->edit_input(
			array(
				'repository'              => new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'next' ),
				'expected_adoption_token' => $token,
			)
		);
		self::assertSame( PackageMutationStatus::CHANGED, $storage->edit_plugin( self::DEFAULT_PACKAGE, $public_edit )->get_status() );
		self::assertSame( 0, $wpdb->updates[0][1]['private'] );
		self::assertSame( '0', $wpdb->rows[0]['private'] );

		$private_edit = array_replace(
			$public_edit,
			array(
				'repository'               => new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'next', true, 'private-profile' ),
				'expected_source_revision' => 2,
			)
		);
		self::assertSame( PackageMutationStatus::CHANGED, $storage->edit_plugin( self::DEFAULT_PACKAGE, $private_edit )->get_status() );
		self::assertSame( 1, $wpdb->updates[1][1]['private'] );
		self::assertSame( '1', $wpdb->rows[0]['private'] );
	}

	public function test_package_privacy_accepts_only_canonical_boolean_and_database_forms(): void {
		foreach ( array( false, 0, '0', ' 0 ' ) as $value ) {
			self::assertSame( 0, ( new PackageModel( array( 'private' => $value ) ) )->private );
		}
		foreach ( array( true, 1, '1', ' 1 ' ) as $value ) {
			self::assertSame( 1, ( new PackageModel( array( 'private' => $value ) ) )->private );
		}
		foreach ( array( null, '', 2, 'false', array() ) as $value ) {
			self::assert_throws(
				InvalidArgumentException::class,
				static fn () => new PackageModel( array( 'private' => $value ) ),
				'Expected invalid repository privacy input to be rejected.',
				'The repository privacy setting is invalid.'
			);
		}
	}

	public function test_package_model_rejects_non_canonical_package_identities(): void {
		foreach ( array( '', ' example/example.php', 'example/example.php ', "example/\nexample.php", str_repeat( 'a', 256 ), 12 ) as $identifier ) {
			self::assert_throws(
				InvalidArgumentException::class,
				static fn () => new PackageModel( array( 'package' => $identifier ) ),
				'Expected an invalid package identity to be rejected.',
				'The managed package identity is invalid.'
			);
		}
	}

	public function test_guarded_delete_failure_and_unverified_delete_cannot_report_success(): void {
		global $wpdb;

		$this->install_fixture();
		$storage    = $this->storage();
		$wpdb->rows = array( $this->stored_row() );
		$snapshot   = $storage->recovery_record( self::DEFAULT_PACKAGE );

		foreach ( array( false, 0 ) as $delete_result ) {
			$wpdb->delete_result = $delete_result;
			$result              = $this->unlink_snapshot( $storage, $snapshot );
			self::assertSame( PackageMutationStatus::FAILED, $result->get_status() );
			self::assertFalse( $result->is_recovery_required() );
			self::assertCount( 1, $wpdb->rows );
			self::assertSame( 'ROLLBACK', end( $wpdb->queries ) );
		}

		$wpdb->delete_result = 1;
		$wpdb->apply_writes  = false;
		$result              = $this->unlink_snapshot( $storage, $snapshot );
		self::assertSame( PackageMutationStatus::FAILED, $result->get_status() );
		self::assertTrue( $result->is_recovery_required() );
		self::assertCount( 1, $wpdb->rows );

		$wpdb->rows = array();
		$failure    = self::assert_throws(
			PackageStorageFailure::class,
			fn () => $this->unlink_snapshot(
				$storage,
				$snapshot,
				static fn () => self::fail( 'Absent management must not reach the guard.' )
			),
			'Absent management is not a confirmed deletion.'
		);
		self::assertSame( 'ran_booster_storage_duplicate_package', $failure->get_diagnostic_id() );
	}

	public function test_package_lookups_and_recovery_delete_use_cast_as_binary(): void {
		global $wpdb;

		$this->install_fixture();
		$storage    = $this->storage();
		$wpdb->rows = array( $this->stored_row() );

		self::assertTrue( $storage->has_management_record( self::DEFAULT_PACKAGE ) );
		self::assertFalse( $storage->has_management_record( 'Example/Example.php' ) );

		$snapshot = $storage->recovery_record( self::DEFAULT_PACKAGE );
		$this->unlink_snapshot( $storage, $snapshot )->require_success();

		$binary_package = "package = 'example/example.php' AND CAST(package AS BINARY) = CAST('example/example.php' AS BINARY)";
		$package_reads  = array_values( array_filter( $wpdb->read_queries, static fn ( string $sql ): bool => str_contains( $sql, $binary_package ) ) );
		self::assertNotEmpty( $package_reads );
		self::assertNotEmpty( array_filter( $package_reads, static fn ( string $sql ): bool => str_ends_with( $sql, ' FOR UPDATE' ) ) );

		$delete_queries = array_values( array_filter( $wpdb->queries, static fn ( string $sql ): bool => str_starts_with( $sql, 'DELETE FROM ' ) ) );
		self::assertCount( 1, $delete_queries );
		self::assertStringContainsString( $binary_package, $delete_queries[0] );
		self::assertStringContainsString( "CAST(adoption_token AS BINARY) = CAST('" . $snapshot['adoption_token'] . "' AS BINARY)", $delete_queries[0] );
		foreach ( array_merge( $wpdb->read_queries, $wpdb->queries ) as $sql ) {
			self::assertStringNotContainsString( ' BINARY ', $sql );
		}
	}

	#[TestWith( array( 'adopt', PackageStorageOperation::INSERT ), 'branch adopt' )]
	#[TestWith( array( 'release_adopt', PackageStorageOperation::INSERT ), 'release adopt' )]
	#[TestWith( array( 'edit', PackageStorageOperation::UPDATE ), 'edit' )]
	#[TestWith( array( 'edit_zero_affected_rows', PackageStorageOperation::UPDATE ), 'edit with zero affected rows' )]
	#[TestWith( array( 'recover_unlink', PackageStorageOperation::DELETE ), 'recovery delete' )]
	public function test_post_write_verification_failures_require_recovery_for_every_mutation(
		string $scenario,
		PackageStorageOperation $expected_operation
	): void {
		global $wpdb;

		$storage = $this->storage();
		if ( 'recover_unlink' === $scenario ) {
			$wpdb->rows[] = $this->stored_row();
			$this->install_fixture();
			$snapshot = $storage->recovery_record( self::DEFAULT_PACKAGE );
			$result   = $this->unlink_snapshot(
				$storage,
				$snapshot,
				static function () use ( $wpdb ): void {
					$wpdb->successful_reads_before_failure = 0;
				}
			);
			$this->assert_ambiguous_write( $result, $expected_operation );
			return;
		}

		$wpdb->successful_reads_before_failure = 2;
		if ( 'edit' === $scenario || 'edit_zero_affected_rows' === $scenario ) {
			$wpdb->rows[] = $this->stored_row();
			if ( 'edit_zero_affected_rows' === $scenario ) {
				$wpdb->update_result = 0;
			}
			$this->assert_ambiguous_write( $storage->edit_plugin( self::DEFAULT_PACKAGE, $this->edit_input() ), $expected_operation );
			return;
		}

		$this->assert_ambiguous_write( $this->admit_for_path( $storage, $scenario ), $expected_operation );
	}

	public function test_missing_package_read_preserves_the_management_row(): void {
		global $wpdb;

		$storage      = $this->storage( false );
		$wpdb->rows[] = array(
			'id'           => 12,
			'package'      => 'missing/example.php',
			'package_type' => 1,
		);

		self::assertSame( array(), $storage->all_deployment_plugins() );
		self::assertCount( 1, $wpdb->rows );
		self::assertSame( array(), $wpdb->deletes );
	}

	public function test_package_read_can_filter_release_sources_before_hydration(): void {
		global $wpdb;

		$wpdb->rows = array(
			$this->stored_row(),
			$this->stored_row(
				array(
					'id'      => 2,
					'package' => 'release/release.php',
					'source'  => PackageSource::RELEASE_ASSET->value,
				)
			),
		);

		self::assertSame( array( 'release/release.php' ), array_keys( $this->storage()->all_deployment_plugins( PackageSource::RELEASE_ASSET ) ) );
	}

	#[DataProvider( 'admission_paths' )]
	public function test_confirmed_github_management_clears_a_true_hide_request_on_every_admission_path( string $path ): void {
		global $wpdb;

		$wpdb->general_settings_value = $this->serialize_general_settings( self::HIDE_GITHUB_SETTINGS );
		$result                       = $this->admit_for_path( $this->storage(), $path );

		self::assertTrue( $result->is_successful(), $path );
		self::assertSame( self::EXPECTED_CLEARED_GENERAL_SETTINGS, $this->unserialize_general_settings( $wpdb->general_settings_value ), $path );
	}

	/** @return array<string, array{string, ?string, ?string}> */
	public static function presentation_transition_cases(): array {
		$cases = array();
		foreach ( array( 'adopt', 'release_adopt' ) as $path ) {
			foreach ( array( 'automatic', 'onboarding', 'dashboard', null ) as $choice ) {
				$cases[ $path . ':' . ( $choice ?? 'null' ) ] = array( $path, $choice, 'automatic' === $choice ? 'dashboard' : $choice );
			}
		}

		return $cases;
	}

	#[DataProvider( 'presentation_transition_cases' )]
	public function test_managed_admission_transitions_only_automatic_presentation_on_commit( string $path, ?string $choice, ?string $expected ): void {
		global $wpdb;

		$wpdb->presentation_value = $choice;
		self::assertTrue( $this->admit_for_path( $this->storage(), $path )->is_successful(), $path );
		self::assertSame( $expected, $wpdb->presentation_value, $path );
	}

	#[TestWith( array( 'commit_failure', false, 'automatic' ), 'failed commit leaves automatic presentation and skips cache eviction' )]
	#[TestWith( array( 'query_failure', true, 'automatic' ), 'presentation query failure preserves committed admission' )]
	#[TestWith( array( 'myisam', true, 'dashboard' ), 'MyISAM options table transitions automatic presentation' )]
	#[TestWith( array( 'concurrent_change', true, 'onboarding' ), 'concurrent presentation edit wins over automatic transition' )]
	#[TestWith( array( 'throwing_update', true, 'automatic' ), 'throwing presentation update preserves committed admission' )]
	public function test_managed_admission_presentation_transition_handles_failures_and_concurrency(
		string $mode,
		bool $expected_success,
		string $expected_presentation
	): void {
		global $wpdb;

		$presentation_throws      = 0;
		$wpdb->presentation_value = 'automatic';
		match ( $mode ) {
			'commit_failure'    => $wpdb->query_failure_contains        = 'COMMIT',
			'query_failure'     => $wpdb->query_failure_contains        = 'ran_booster_overview_presentation',
			'myisam'            => $wpdb->options_engine                = 'MyISAM',
			'concurrent_change' => $wpdb->presentation_concurrent_value = 'onboarding',
			'throwing_update'   => $wpdb->on_query                      = static function ( string $query, Closure $fallback ) use ( &$presentation_throws ): int|false {
				if ( str_contains( $query, 'ran_booster_overview_presentation' ) ) {
					++$presentation_throws;
					throw new RuntimeException( 'Simulated presentation update failure.' );
				}

				return $fallback( $query );
			},
			default             => null,
		};

		$package = $this->package();
		self::assertSame( $expected_success, $this->storage()->adopt( $package )->is_successful() );
		self::assertSame( $expected_presentation, $wpdb->presentation_value );
		if ( 'commit_failure' === $mode ) {
			self::assertNotContains( array( 'ran_booster_overview_presentation', 'options' ), $GLOBALS['ran_booster_attempt_cache_deletes'] );
		}
		if ( 'throwing_update' === $mode ) {
			self::assertSame( 1, $presentation_throws );
			self::assertIsString( AdoptionIdentity::of( $package ) );
		}
	}

	#[TestWith( array( false ), 'absent option' )]
	#[TestWith( array( true ), 'hide_github false' )]
	public function test_confirmed_github_management_preserves_absent_and_false_preferences_without_seeding( bool $present ): void {
		global $wpdb;

		$saved                        = $present ? $this->serialize_general_settings( array_replace( self::HIDE_GITHUB_SETTINGS, array( 'hide_github' => false ) ) ) : null;
		$wpdb->general_settings_value = $saved;

		self::assertTrue( $this->storage()->adopt( $this->package() )->is_successful() );
		self::assertSame( $saved, $wpdb->general_settings_value );
	}

	#[DataProvider( 'admission_paths' )]
	public function test_failed_hide_preference_clear_does_not_roll_back_committed_github_management_record( string $path ): void {
		global $wpdb;

		$initial                           = $this->serialize_general_settings( array( 'hide_github' => true ) );
		$wpdb->general_settings_value      = $initial;
		$wpdb->fail_general_settings_write = true;

		self::assertTrue( $this->admit_for_path( $this->storage(), $path )->is_successful(), $path );
		self::assertCount( 1, $wpdb->rows, $path );
		self::assertSame( $initial, $wpdb->general_settings_value, $path );
	}

	public function test_confirmed_github_management_evicts_repopulated_precommit_cache_only_after_commit(): void {
		global $wpdb;

		$wpdb->general_settings_value = $this->serialize_general_settings( self::HIDE_GITHUB_SETTINGS );
		$precommit_deletes            = null;
		$wpdb->before_commit          = static function () use ( &$precommit_deletes ): void {
			$precommit_deletes                                    = $GLOBALS['ran_booster_attempt_cache_deletes'];
			$GLOBALS['ran_booster_storage_test_persistent_cache'] = array(
				'options:ran_booster_general_settings' => self::HIDE_GITHUB_SETTINGS,
				'options:alloptions'                   => array( 'ran_booster_general_settings' => array( 'hide_github' => true ) ),
				'options:notoptions'                   => array( 'ran_booster_general_settings' => true ),
			);
		};

		self::assertTrue( $this->storage()->adopt( $this->package() )->is_successful() );
		self::assertSame( array(), $precommit_deletes );
		self::assertSame( array(), $GLOBALS['ran_booster_storage_test_persistent_cache'] );
		self::assertSame( self::EXPECTED_CLEARED_GENERAL_SETTINGS, $this->unserialize_general_settings( $wpdb->general_settings_value ) );
	}

	public function test_failed_commit_preserves_general_settings_cache_without_eviction(): void {
		global $wpdb;

		$GLOBALS['ran_booster_storage_test_persistent_cache'] = array( 'options:alloptions' => array( 'stale' => true ) );
		$wpdb->fail_commit                                    = true;
		$wpdb->general_settings_value                         = $this->serialize_general_settings( self::HIDE_GITHUB_SETTINGS );

		self::assertFalse( $this->storage()->adopt( $this->package() )->is_successful() );
		self::assertSame( array(), $GLOBALS['ran_booster_attempt_cache_deletes'] );
		self::assertSame( array( 'options:alloptions' => array( 'stale' => true ) ), $GLOBALS['ran_booster_storage_test_persistent_cache'] );
	}

	private function admit_for_path( PluginRepository $storage, string $path ): PackageMutationResult {
		return match ( $path ) {
			'adopt'         => $storage->adopt( $this->package() ),
			'release_adopt' => $storage->adopt_release( $this->release_package(), new ManagedReleaseConfiguration( 'example', 'example.php' ), 1 ),
			default         => throw new InvalidArgumentException( 'Unknown admission path: ' . $path ),
		};
	}

	/** @param array{adoption_token: string, digest: string, ...} $snapshot */
	private function unlink_snapshot( PluginRepository $storage, array $snapshot, ?callable $guard = null ): PackageMutationResult {
		return $storage->recover_unlink( self::DEFAULT_PACKAGE, $snapshot['adoption_token'], $snapshot['digest'], $guard ?? static function (): void {} );
	}

	private function ready_recovery_database(): Database {
		return new class() extends Database {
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
	}

	/** @param array<string, mixed> $settings */
	private function serialize_general_settings( array $settings ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- The wpdb double stores the byte-for-byte option document used by this persistence boundary.
		return serialize( $settings );
	}

	private function unserialize_general_settings( mixed $value ): mixed {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Decodes only this fixture-owned option document.
		return unserialize( (string) $value, array( 'allowed_classes' => false ) );
	}

	private function storage( bool $package_exists = true, ?Database $database = null ): PluginRepository {
		return new class( $package_exists, $database ) extends PluginRepository {
			public function __construct( private readonly bool $exists, ?Database $database ) {
				parent::__construct( $database );
			}

			protected function package_exists( string $identifier ): bool {
				unset( $identifier );
				return $this->exists;
			}

			protected function package_from_installation( string $identifier ): Plugin {
				return Plugin::from_wp_array( $identifier, array() );
			}
		};
	}

	private function package( string $identifier = self::DEFAULT_PACKAGE ): Plugin {
		$package = Plugin::from_wp_array( $identifier, array() );
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'main' ) );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		$package->set_subdirectory( '' );

		return $package;
	}

	private function release_package(): Plugin {
		$package = $this->package();
		$package->set_source( PackageSource::RELEASE_ASSET, 1 );
		$package->set_subdirectory( null );
		return $package;
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function edit_input( array $overrides = array() ): array {
		return array_replace(
			array(
				'repository'               => new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'main' ),
				'deployment_policy'        => DeploymentPolicy::MANUAL->value,
				'subdirectory'             => '',
				'expected_source'          => PackageSource::BRANCH->value,
				'expected_source_revision' => 1,
				'expected_adoption_token'  => self::DEFAULT_ADOPTION_TOKEN,
			),
			$overrides
		);
	}

	private function assert_ambiguous_write( PackageMutationResult $result, PackageStorageOperation $operation ): void {
		self::assertSame( PackageMutationStatus::FAILED, $result->get_status() );
		self::assertSame( $operation, $result->get_operation() );
		self::assertSame( 'ran_booster_storage_verification_failed', $result->get_diagnostic_id() );
		self::assertTrue( $result->is_recovery_required() );
		self::assertStringContainsString( 'may have changed', $result->get_message() );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function stored_row( array $overrides = array() ): array {
		return PackageStorageTestRepository::stored_row(
			array_replace(
				array(
					'private'           => 0,
					'deployment_policy' => DeploymentPolicy::MANUAL->value,
					'subdirectory'      => '',
					'credential_id'     => '',
					'source_revision'   => 1,
				),
				$overrides
			)
		);
	}
}
