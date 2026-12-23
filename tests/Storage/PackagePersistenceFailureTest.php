<?php

declare(strict_types=1);

namespace RAN\Tests\Storage;

use InvalidArgumentException;
use RAN\AbstractPackage;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Storage\AbstractPackageRepository;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageMutationStatus;
use RAN\Storage\PackageModel;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PackageStorageOperation;
use RAN\WordPress\ManagedReleaseConfiguration;
use RuntimeException;
use RAN\Tests\RANBoosterTestCase;
use Throwable;

require_once __DIR__ . '/StorageTestEnvironment.php';
require_once __DIR__ . '/GitHubVisibilityCacheFunctions.php';
require_once dirname( __DIR__ ) . '/WordPress/disposable-management-cleanup.php';

final class PackagePersistenceFailureTest extends RANBoosterTestCase {

	private function install_fixture(): void {
		$GLOBALS['ran_booster_storage_test_options'][ Database::VERSION_OPTION ] = false;
		( new Database() )->install();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$ran_booster_storage_test_options                     = array();
		$GLOBALS['ran_booster_attempt_cache_deletes']         = array();
		$GLOBALS['ran_booster_storage_test_persistent_cache'] = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Focused WordPress database test double.
		$wpdb = StorageTestWpdb::create();
	}

	public function test_direct_fixture_cleanup_preserves_exact_record_and_failures(): void {
		foreach ( array( 1, 2 ) as $type ) {
			foreach ( array( 'current', 'absent', 'read-failure', 'false-write', 'zero-write', 'readback-failure', 'replacement' ) as $state ) {
				$GLOBALS['ran_booster_storage_test_options'] = array();
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Focused WordPress database test double.
				$GLOBALS['wpdb'] = StorageTestWpdb::create();
				$wpdb            = $GLOBALS['wpdb'];
				$this->install_fixture();
				$id         = 1 === $type ? 'fixture/fixture.php' : 'fixture';
				$row        = array(
					'id'                     => 1,
					'package'                => $id,
					'package_type'           => $type,
					'provider'               => 'gh',
					'provider_repository_id' => 'repo',
					'adoption_token'         => 'gh:repo:12345678-1234-4234-8234-123456789abc',
					'source'                 => 'branch',
					'source_revision'        => 1,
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
				$lifecycle  = new class() extends Database {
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
				$repository = 1 === $type ? new PluginRepository( $lifecycle ) : new ThemeRepository( $lifecycle );
				if ( 'read-failure' === $state ) {
					$wpdb->read_failure = true;
				}
				if ( 'false-write' === $state ) {
					$wpdb->query_failure_contains = 'DELETE FROM';
				}
				if ( 'zero-write' === $state ) {
					$wpdb->delete_result = 0;
				}
				if ( 'readback-failure' === $state ) {
					$wpdb->successful_reads_before_failure = 2;
				}
				if ( 'replacement' === $state ) {
					$repository = new class( $lifecycle, $type ) extends PluginRepository {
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
					};
				}
				$caught = false;
				try {
					ran_booster_cleanup_fixture_management( $repository, $id );
				} catch ( RuntimeException ) {
					$caught = true;
				}
				self::assertSame( ! in_array( $state, array( 'current', 'absent' ), true ), $caught );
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
		}
	}


	public function test_empty_query_is_distinct_from_database_and_malformed_result_failures(): void {
		global $wpdb;

		$storage = $this->storage();
		self::assertSame( array(), $storage->all_for_test() );

		$wpdb->last_error = 'database details must not escape';

		try {
			$storage->all_for_test();
			self::fail( 'Expected a query failure.' );
		} catch ( PackageStorageFailure $failure ) {
			self::assertSame( 'ran_booster_storage_query_failed', $failure->get_diagnostic_id() );
			self::assertStringNotContainsString( 'database details', $failure->getMessage() );
		}

		$wpdb->last_error     = '';
		$wpdb->forced_results = array( 'not-a-row' );

		$this->expectException( PackageStorageFailure::class );
		$storage->all_for_test();
	}

	public function test_inventory_rejects_invalid_privacy_after_a_valid_installed_row(): void {
		global $wpdb;

		$valid      = $this->stored_row();
		$invalid    = array_replace(
			$valid,
			array(
				'package' => 'other/other.php',
				'private' => 2,
			)
		);
		$wpdb->rows = array( $valid, $invalid );
		$this->expectException( PackageStorageFailure::class );
		try {
			$this->storage()->all_for_test();
		} finally {
			self::assertSame( array(), $wpdb->updates );
			self::assertSame( array(), $wpdb->deletes );
		}
	}

	public function test_inventory_rejects_a_non_object_after_a_valid_row(): void {
		global $wpdb;

		$wpdb->forced_results = array( (object) $this->stored_row(), 'not-a-row' );
		try {
			$this->storage()->all_for_test();
			self::fail( 'A valid first row must not hide a malformed later row.' );
		} catch ( PackageStorageFailure $failure ) {
			self::assertSame( 'ran_booster_storage_query_failed', $failure->get_diagnostic_id() );
		}
	}

	public function test_unsupported_database_blocks_package_reads_and_writes_before_table_access(): void {
		global $wpdb;

		$wpdb->server_info = '5.7.44';
		$storage           = $this->storage();

		try {
			$storage->all_for_test();
			self::fail( 'Unsupported package reads must fail closed.' );
		} catch ( PackageStorageFailure $failure ) {
			self::assertSame( 'ran_booster_storage_database_unsupported', $failure->get_diagnostic_id() );
		}

		foreach ( array(
			array( PackageStorageOperation::UPDATE, fn (): PackageMutationResult => $storage->edit_for_test( 'example/example.php', $this->edit_input() ) ),
			array( PackageStorageOperation::INSERT, fn (): PackageMutationResult => $storage->store_for_test( $this->package() ) ),
			array( PackageStorageOperation::INSERT, fn (): PackageMutationResult => $storage->adopt_for_test( $this->package() ) ),
			array(
				PackageStorageOperation::INSERT,
				fn (): PackageMutationResult => $storage->adopt_release_for_test(
					$this->release_package(),
					new ManagedReleaseConfiguration( 'example', 'example.php' )
				),
			),
		) as $case ) {
			[ $operation, $write ] = $case;
			try {
				$write();
				self::fail( 'Unsupported package writes must fail closed.' );
			} catch ( PackageStorageFailure $failure ) {
				self::assertSame( 'ran_booster_storage_database_unsupported', $failure->get_diagnostic_id() );
				self::assertSame( $operation, $failure->get_operation() );
			}
		}

		self::assertSame( array(), $wpdb->queries );
		self::assertSame( array(), $wpdb->updates );
		self::assertSame( array(), $wpdb->inserts );
		self::assertSame( array(), $wpdb->deletes );
	}

	public function test_cached_lifecycle_failure_blocks_package_reads_and_writes_before_table_access(): void {
		global $ran_booster_storage_test_options, $wpdb;

		$lifecycle = new Database( $wpdb );
		$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = 'not-a-version';
		try {
			$lifecycle->require_ready();
			self::fail( 'Expected the lifecycle to enter its safe state.' );
		} catch ( DatabaseLifecycleFailure ) {
			$ran_booster_storage_test_options[ Database::VERSION_OPTION ] = Database::$booster_db_version;
		}

		$wpdb->read_failure = true;
		$storage            = $this->storage( true, $lifecycle );
		foreach ( array(
			static fn () => $storage->all_for_test(),
			fn () => $storage->edit_for_test( 'example/example.php', $this->edit_input() ),
			fn () => $storage->store_for_test( $this->package() ),
			fn () => $storage->adopt_for_test( $this->package() ),
			fn () => $storage->adopt_release_for_test(
				$this->release_package(),
				new ManagedReleaseConfiguration( 'example', 'example.php' )
			),
		) as $operation ) {
			try {
				$operation();
				self::fail( 'Cached lifecycle failures must block package storage.' );
			} catch ( PackageStorageFailure $failure ) {
				self::assertSame( 'ran_booster_storage_database_unsupported', $failure->get_diagnostic_id() );
			}
		}

		self::assertSame( '', $wpdb->last_error );
		self::assertSame( array(), $wpdb->queries );
		self::assertSame( array(), $wpdb->updates );
		self::assertSame( array(), $wpdb->inserts );
	}

	public function test_management_presence_uses_the_unhydrated_management_row(): void {
		global $wpdb;

		$storage = $this->storage();
		self::assertFalse( $storage->has_management_record_for_test( 'example/example.php' ) );

		$wpdb->rows[] = array(
			'id'           => 12,
			'package'      => 'example/example.php',
			'package_type' => 1,
		);
		self::assertTrue( $storage->has_management_record_for_test( 'example/example.php' ) );

		$wpdb->last_error = 'database details must not escape';
		$this->expectException( PackageStorageFailure::class );
		$storage->has_management_record_for_test( 'example/example.php' );
	}

	public function test_insert_and_update_results_are_verified_against_authoritative_state(): void {
		global $wpdb;

		$storage = $this->storage();
		$package = $this->package();

		$wpdb->insert_result = false;
		self::assertSame( PackageMutationStatus::FAILED, $storage->store_for_test( $package )->get_status() );

		$wpdb->insert_result = null;
		self::assertSame( PackageMutationStatus::CHANGED, $storage->store_for_test( $package )->get_status() );

		$wpdb->update_result = 0;
		self::assertSame( PackageMutationStatus::CONFLICT, $storage->store_for_test( $package )->get_status() );

		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'next' ) );
		self::assertSame( PackageMutationStatus::CONFLICT, $storage->store_for_test( $package )->get_status() );

		$wpdb->update_result = 1;
		$wpdb->apply_writes  = false;
		$result              = $storage->store_for_test( $package );

		self::assertSame( PackageMutationStatus::CONFLICT, $result->get_status() );
		self::assertSame( PackageStorageOperation::UPDATE, $result->get_operation() );
		self::assertSame( 'ran_booster_storage_verification_conflict', $result->get_diagnostic_id() );

		$wpdb->rows          = array();
		$wpdb->update_result = 0;
		self::assertSame(
			PackageMutationStatus::CONFLICT,
			$storage->edit_for_test( 'missing/example.php', $this->edit_input() )->get_status()
		);
	}

	public function test_adoption_inserts_only_when_no_management_record_exists(): void {
		global $wpdb;

		$storage = $this->storage();
		$package = $this->package();

		$result = $storage->adopt_for_test( $package );
		self::assertSame( PackageMutationStatus::CHANGED, $result->get_status() );
		self::assertSame( PackageStorageOperation::INSERT, $result->get_operation() );
		self::assertCount( 1, $wpdb->inserts );

		$conflict = $storage->adopt_for_test( $package );
		self::assertSame( PackageMutationStatus::CONFLICT, $conflict->get_status() );
		self::assertSame( 'ran_booster_storage_adoption_conflict', $conflict->get_diagnostic_id() );
		self::assertCount( 1, $wpdb->inserts );
	}

	public function test_storage_rejects_an_empty_or_uninstalled_package_identity_before_any_write(): void {
		global $wpdb;

		foreach ( array(
			array( $this->storage(), $this->package( '' ) ),
			array( $this->storage( false ), $this->package() ),
		) as $case ) {
			[$storage, $package] = $case;
			$store               = $storage->store_for_test( $package );
			$adopt               = $storage->adopt_for_test( $package );
			$edit                = $storage->edit_for_test( (string) $package->get_identifier(), $this->edit_input() );

			self::assertSame( PackageMutationStatus::FAILED, $store->get_status() );
			self::assertSame( PackageMutationStatus::FAILED, $adopt->get_status() );
			self::assertSame( PackageMutationStatus::FAILED, $edit->get_status() );
			self::assertSame( 'ran_booster_storage_invalid_package_identity', $store->get_diagnostic_id() );
			self::assertSame( 'ran_booster_storage_invalid_package_identity', $adopt->get_diagnostic_id() );
			self::assertSame( 'ran_booster_storage_invalid_package_identity', $edit->get_diagnostic_id() );
		}

		self::assertSame( array(), $wpdb->inserts );
		self::assertSame( array(), $wpdb->updates );
	}

	public function test_edit_rejects_omitted_repository_key_without_php_warning_or_write(): void {
		global $wpdb;

		$input = $this->edit_input();
		unset( $input['repository'] );

		$warnings = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Scoped warning capture verifies the omitted-key guard emits zero PHP warnings.
		set_error_handler(
			static function ( int $severity, string $message ) use ( &$warnings ): bool {
				$warnings[] = $severity . ':' . $message;
				return true;
			}
		);
		try {
			$result = $this->storage()->edit_for_test( 'example/example.php', $input );
		} finally {
			restore_error_handler();
		}

		self::assertSame( array(), $warnings );
		self::assertSame( PackageMutationStatus::FAILED, $result->get_status() );
		self::assertSame( 'ran_booster_storage_invalid_provider_identity', $result->get_diagnostic_id() );
		self::assertSame( array(), $wpdb->updates );
	}

	public function test_adoption_treats_alate_management_row_as_aconflict_rather_than_overwriting_it(): void {
		global $wpdb;

		foreach ( array( 'adopt', 'release_adopt' ) as $path ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated database double per adoption path.
			$wpdb                  = StorageTestWpdb::create();
			$storage               = $this->storage();
			$wpdb->insert_result   = false;
			$wpdb->insert_race_row = $this->stored_row();

			$result = 'adopt' === $path
				? $storage->adopt_for_test( $this->package() )
				: $storage->adopt_release_for_test(
					$this->release_package(),
					new ManagedReleaseConfiguration( 'example', 'example.php' )
				);

			self::assertSame( PackageMutationStatus::CONFLICT, $result->get_status(), $path );
			self::assertSame( 'ran_booster_storage_adoption_conflict', $result->get_diagnostic_id(), $path );
			self::assertFalse( $wpdb->in_transaction, $path );

			$insert_index        = array_search( 'insert: wp_ran_booster_packages', $wpdb->statement_log, true );
			$rollback_index      = array_search( 'query: ROLLBACK', $wpdb->statement_log, true );
			$locked_read_index   = null;
			$conflict_read_index = null;
			foreach ( $wpdb->statement_log as $index => $entry ) {
				if ( 'read: SELECT p.*, p.package_type AS type FROM `wp_ran_booster_packages` p WHERE package_type = 1 FOR UPDATE' === $entry ) {
					$locked_read_index = $index;
				} elseif ( 'read: SELECT p.*, p.package_type AS type FROM `wp_ran_booster_packages` p WHERE package_type = 1' === $entry ) {
					$conflict_read_index = $index;
				}
			}
			self::assertIsInt( $insert_index, $path );
			self::assertIsInt( $rollback_index, $path );
			self::assertIsInt( $locked_read_index, $path );
			self::assertIsInt( $conflict_read_index, $path );
			self::assertLessThan( $insert_index, $locked_read_index, $path . ' must lock package rows FOR UPDATE before inserting.' );
			self::assertLessThan( $rollback_index, $insert_index, $path . ' must roll back after the failed insert.' );
			self::assertLessThan( $conflict_read_index, $rollback_index, $path . ' must roll back before reading package_rows() for conflict detection.' );
		}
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

		$result = $this->storage( true, $lifecycle )->adopt_release_for_test(
			$this->release_package(),
			new ManagedReleaseConfiguration( 'example', 'example.php' )
		);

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

	public function test_adoption_failed_commit_rolls_back_and_leaves_connection_clean(): void {
		global $wpdb;

		foreach ( array( 'adopt', 'release_adopt' ) as $path ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated database double per adoption path.
			$wpdb              = StorageTestWpdb::create();
			$storage           = $this->storage();
			$wpdb->fail_commit = true;

			$failed = 'adopt' === $path
				? $storage->adopt_for_test( $this->package() )
				: $storage->adopt_release_for_test(
					$this->release_package(),
					new ManagedReleaseConfiguration( 'example', 'example.php' )
				);

			$this->assert_ambiguous_write( $failed, PackageStorageOperation::INSERT );
			self::assertFalse( $wpdb->in_transaction, $path );
			self::assertSame( array(), $wpdb->rows, $path );
			$commit_index   = array_search( 'COMMIT', $wpdb->queries, true );
			$rollback_index = array_search( 'ROLLBACK', $wpdb->queries, true );
			self::assertIsInt( $commit_index, $path );
			self::assertIsInt( $rollback_index, $path );
			self::assertGreaterThan( $commit_index, $rollback_index, $path );

			$wpdb->fail_commit = false;
			$retried           = 'adopt' === $path
				? $storage->adopt_for_test( $this->package() )
				: $storage->adopt_release_for_test(
					$this->release_package(),
					new ManagedReleaseConfiguration( 'example', 'example.php' )
				);
			self::assertSame( PackageMutationStatus::CHANGED, $retried->get_status(), $path );
			self::assertFalse( $wpdb->in_transaction, $path );
			self::assertCount( 1, $wpdb->rows, $path );
		}
	}

	public function test_package_privacy_matches_mysql_tinyint_scalars_after_public_and_private_writes(): void {
		global $wpdb;

		$wpdb->coerce_private_as_mysql_tinyint = true;
		$storage                               = $this->storage();
		$package                               = $this->package();

		self::assertSame( PackageMutationStatus::CHANGED, $storage->store_for_test( $package )->get_status() );
		self::assertSame( 0, $wpdb->inserts[0][1]['private'] );
		self::assertSame( '0', $wpdb->rows[0]['private'] );

		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'next' ) );
		self::assertSame( PackageMutationStatus::CHANGED, $storage->store_for_test( $package )->get_status() );
		self::assertSame( 0, $wpdb->updates[0][1]['private'] );
		self::assertSame( '0', $wpdb->rows[0]['private'] );

		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'next', true, 'private-profile' ) );
		$package->set_source( PackageSource::BRANCH, 2 );
		self::assertSame( PackageMutationStatus::CHANGED, $storage->store_for_test( $package )->get_status() );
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
			try {
				new PackageModel( array( 'private' => $value ) );
				self::fail( 'Expected invalid repository privacy input to be rejected.' );
			} catch ( InvalidArgumentException $exception ) {
				self::assertSame( 'The repository privacy setting is invalid.', $exception->getMessage() );
			}
		}
	}

	public function test_package_model_rejects_non_canonical_package_identities(): void {
		foreach ( array( '', ' example/example.php', 'example/example.php ', "example/\nexample.php", str_repeat( 'a', 256 ), 12 ) as $identifier ) {
			try {
				new PackageModel( array( 'package' => $identifier ) );
				self::fail( 'Expected an invalid package identity to be rejected.' );
			} catch ( InvalidArgumentException $exception ) {
				self::assertSame( 'The managed package identity is invalid.', $exception->getMessage() );
			}
		}
	}

	public function test_guarded_delete_failure_and_unverified_delete_cannot_report_success(): void {
		global $wpdb;
		$this->install_fixture();
		$storage    = $this->storage();
		$wpdb->rows = array( $this->stored_row() );
		$snapshot   = $storage->recovery_record( 'example/example.php' );
		foreach ( array( false, 0 ) as $delete_result ) {
			$wpdb->delete_result = $delete_result;
			$result              = $storage->recover_unlink( 'example/example.php', $snapshot['adoption_token'], $snapshot['digest'], static function (): void {} );
			self::assertSame( PackageMutationStatus::FAILED, $result->get_status() );
			self::assertCount( 1, $wpdb->rows );
			self::assertSame( 'ROLLBACK', end( $wpdb->queries ) );
		}
		$wpdb->delete_result = 1;
		$wpdb->apply_writes  = false;
		$result              = $storage->recover_unlink( 'example/example.php', $snapshot['adoption_token'], $snapshot['digest'], static function (): void {} );
		self::assertSame( PackageMutationStatus::FAILED, $result->get_status() );
		self::assertTrue( $result->is_recovery_required() );
		self::assertCount( 1, $wpdb->rows );
		$wpdb->rows = array();
		try {
			$storage->recover_unlink(
				'example/example.php',
				$snapshot['adoption_token'],
				$snapshot['digest'],
				static function (): void {
					self::fail( 'Absent management must not reach the guard.' );
				}
			);
			self::fail( 'Absent management is not a confirmed deletion.' );
		} catch ( PackageStorageFailure $failure ) {
			self::assertSame( 'ran_booster_storage_duplicate_package', $failure->get_diagnostic_id() );
		}
	}

	public function test_package_lookups_and_recovery_delete_use_cast_as_binary(): void {
		global $wpdb;
		$this->install_fixture();
		$storage    = $this->storage();
		$wpdb->rows = array( $this->stored_row() );

		self::assertTrue( $storage->has_management_record_for_test( 'example/example.php' ) );
		self::assertFalse( $storage->has_management_record_for_test( 'Example/Example.php' ) );

		$snapshot = $storage->recovery_record( 'example/example.php' );
		$storage->recover_unlink(
			'example/example.php',
			$snapshot['adoption_token'],
			$snapshot['digest'],
			static function (): void {}
		)->require_success();

		$package_reads = array_values(
			array_filter(
				$wpdb->read_queries,
				static fn ( string $sql ): bool => str_contains( $sql, "package = 'example/example.php' AND CAST(package AS BINARY) = CAST('example/example.php' AS BINARY)" )
			)
		);
		self::assertNotEmpty( $package_reads );
		$locked_reads = array_values(
			array_filter(
				$package_reads,
				static fn ( string $sql ): bool => str_ends_with( $sql, ' FOR UPDATE' )
			)
		);
		self::assertNotEmpty( $locked_reads );
		$delete_queries = array_values(
			array_filter(
				$wpdb->queries,
				static fn ( string $sql ): bool => str_starts_with( $sql, 'DELETE FROM ' )
			)
		);
		self::assertCount( 1, $delete_queries );
		self::assertStringContainsString( "package = 'example/example.php' AND CAST(package AS BINARY) = CAST('example/example.php' AS BINARY)", $delete_queries[0] );
		self::assertStringContainsString( "CAST(adoption_token AS BINARY) = CAST('" . $snapshot['adoption_token'] . "' AS BINARY)", $delete_queries[0] );
		foreach ( array_merge( $wpdb->read_queries, $wpdb->queries ) as $sql ) {
			self::assertStringNotContainsString( ' BINARY ', $sql );
		}
	}

	public function test_post_write_verification_failures_require_recovery_for_every_mutation(): void {
		global $wpdb;

		$storage = $this->storage();
		$package = $this->package();

		$wpdb->successful_reads_before_failure = 2;
		$insert_result                         = $storage->store_for_test( $package );
		$this->assert_ambiguous_write( $insert_result, PackageStorageOperation::INSERT );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated database double.
		$wpdb                                  = StorageTestWpdb::create();
		$wpdb->rows[]                          = $this->stored_row();
		$wpdb->successful_reads_before_failure = 2;
		$package->set_adoption_token( 'gh:repository-id:12345678-1234-4234-8234-123456789abc' );
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'next' ) );
		$update_result = $storage->store_for_test( $package );
		$this->assert_ambiguous_write( $update_result, PackageStorageOperation::UPDATE );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated database double.
		$wpdb                                  = StorageTestWpdb::create();
		$wpdb->rows[]                          = $this->stored_row();
		$wpdb->update_result                   = 0;
		$wpdb->successful_reads_before_failure = 2;
		$zero_update_result                    = $storage->store_for_test( $package );
		$this->assert_ambiguous_write( $zero_update_result, PackageStorageOperation::UPDATE );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated database double.
		$wpdb                                  = StorageTestWpdb::create();
		$wpdb->rows[]                          = $this->stored_row();
		$wpdb->successful_reads_before_failure = 2;
		$edit_result                           = $storage->edit_for_test( 'example/example.php', $this->edit_input() );
		$this->assert_ambiguous_write( $edit_result, PackageStorageOperation::UPDATE );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated database double.
		$wpdb                                  = StorageTestWpdb::create();
		$wpdb->rows[]                          = $this->stored_row();
		$wpdb->update_result                   = 0;
		$wpdb->successful_reads_before_failure = 2;
		$zero_edit_result                      = $storage->edit_for_test( 'example/example.php', $this->edit_input() );
		$this->assert_ambiguous_write( $zero_edit_result, PackageStorageOperation::UPDATE );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated database double.
		$wpdb         = StorageTestWpdb::create();
		$wpdb->rows[] = $this->stored_row();
		$this->install_fixture();
		$storage       = $this->storage();
		$snapshot      = $storage->recovery_record( 'example/example.php' );
		$delete_result = $storage->recover_unlink(
			'example/example.php',
			$snapshot['adoption_token'],
			$snapshot['digest'],
			static function () use ( $wpdb ): void {
				$wpdb->successful_reads_before_failure = 0;
			}
		);
		$this->assert_ambiguous_write( $delete_result, PackageStorageOperation::DELETE );

		// Zero affected rows is now rejected before readback, rather than an ambiguous idempotent raw delete.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset the focused WordPress database test double.
		$wpdb         = StorageTestWpdb::create();
		$wpdb->rows[] = $this->stored_row();
		$this->install_fixture();
		$storage             = $this->storage();
		$snapshot            = $storage->recovery_record( 'example/example.php' );
		$wpdb->delete_result = 0;
		$zero_delete_result  = $storage->recover_unlink( 'example/example.php', $snapshot['adoption_token'], $snapshot['digest'], static function (): void {} );
		self::assertSame( PackageMutationStatus::FAILED, $zero_delete_result->get_status() );
		self::assertFalse( $zero_delete_result->is_recovery_required() );
		self::assertCount( 1, $wpdb->rows );
		self::assertSame( 'ROLLBACK', end( $wpdb->queries ) );
	}

	public function test_missing_package_read_preserves_the_management_row(): void {
		global $wpdb;

		$storage      = $this->storage( false );
		$wpdb->rows[] = array(
			'id'           => 12,
			'package'      => 'missing/example.php',
			'package_type' => 1,
		);

		self::assertSame( array(), $storage->all_for_test() );
		self::assertCount( 1, $wpdb->rows );
		self::assertSame( array(), $wpdb->deletes );
	}

	public function test_package_read_can_filter_release_sources_before_hydration(): void {
		global $wpdb;

		$branch             = $this->stored_row();
		$release            = $this->stored_row();
		$release['id']      = 2;
		$release['package'] = 'release/release.php';
		$release['source']  = PackageSource::RELEASE_ASSET->value;
		$wpdb->rows         = array( $branch, $release );

		self::assertSame( array( 'release/release.php' ), array_keys( $this->storage()->all_for_test( PackageSource::RELEASE_ASSET ) ) );
	}

	public function test_confirmed_github_management_clears_a_true_hide_request_on_every_admission_path(): void {
		global $wpdb;

		foreach ( array( 'store', 'adopt', 'release_adopt' ) as $path ) {
			$wpdb->rows = array();
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- The wpdb double stores the byte-for-byte option document used by this persistence boundary.
			$wpdb->general_settings_value = serialize(
				array(
					'hide_github'  => true,
					'history_days' => 11,
				)
			);
			$package                      = $this->package();
			$result                       = match ( $path ) {
				'store' => $this->storage()->store_for_test( $package ),
				'adopt' => $this->storage()->adopt_for_test( $package ),
				'release_adopt' => $this->storage()->adopt_release_for_test(
					$this->release_package(),
					new ManagedReleaseConfiguration( 'example', 'example.php' )
				),
			};

			self::assertTrue( $result->is_successful(), $path );
			self::assertSame(
				array(
					'hide_github'  => false,
					'history_days' => 11,
					'_revisions'   => array(
						'hide_github'           => 1,
						'self_update_discovery' => 0,
						'numeric'               => 0,
					),
				),
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- The assertion decodes only this fixture-owned option document.
				unserialize( (string) $wpdb->general_settings_value ),
				$path
			);
		}
	}

	public function test_managed_admission_transitions_only_automatic_presentation_on_commit(): void {
		global $wpdb;
		foreach ( array( 'store', 'adopt', 'release_adopt' ) as $path ) {
			foreach ( array( 'automatic', 'onboarding', 'dashboard', null ) as $choice ) {
				$wpdb->rows               = array();
				$wpdb->presentation_value = $choice;
				$result                   = match ( $path ) {
					'store' => $this->storage()->store_for_test( $this->package() ),
					'adopt' => $this->storage()->adopt_for_test( $this->package() ),
					'release_adopt' => $this->storage()->adopt_release_for_test( $this->release_package(), new ManagedReleaseConfiguration( 'example', 'example.php' ) ),
				};
				self::assertTrue( $result->is_successful(), $path );
				self::assertSame( 'automatic' === $choice ? 'dashboard' : $choice, $wpdb->presentation_value, $path );
			}
		}
		$wpdb->rows                                   = array();
		$wpdb->presentation_value                     = 'automatic';
		$GLOBALS['ran_booster_attempt_cache_deletes'] = array();
		$wpdb->query_failure_contains                 = 'COMMIT';
		self::assertFalse( $this->storage()->store_for_test( $this->package() )->is_successful() );
		self::assertSame( 'automatic', $wpdb->presentation_value );
		self::assertNotContains( array( 'ran_booster_overview_presentation', 'options' ), $GLOBALS['ran_booster_attempt_cache_deletes'] );
		$wpdb->rows                   = array();
		$wpdb->query_failure_contains = 'ran_booster_overview_presentation';
		self::assertTrue( $this->storage()->store_for_test( $this->package() )->is_successful() );
		self::assertSame( 'automatic', $wpdb->presentation_value );
		$wpdb->query_failure_contains = null;

		$previous_wpdb                     = $wpdb;
		$presentation_throws               = 0;
		$throwing_wpdb                     = StorageTestWpdb::create();
		$throwing_wpdb->on_query           = static function ( string $query, \Closure $fallback ) use ( &$presentation_throws ): int|false {
			if ( str_contains( $query, 'ran_booster_overview_presentation' ) ) {
				++$presentation_throws;
				throw new RuntimeException( 'Simulated presentation update failure.' );
			}

			return $fallback( $query );
		};
		$throwing_wpdb->presentation_value = 'automatic';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replace only the focused database double to verify catch-block token attachment.
		$wpdb = $throwing_wpdb;
		try {
			$package_with_failed_pref = $this->package();
			self::assertTrue( $this->storage()->store_for_test( $package_with_failed_pref )->is_successful() );
			self::assertSame( 1, $presentation_throws );
			self::assertSame( 'automatic', $throwing_wpdb->presentation_value );
			self::assertIsString( \RAN\AdoptionIdentity::of( $package_with_failed_pref ) );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the shared test database double after the throwing assertion.
			$wpdb = $previous_wpdb;
		}
		$wpdb->rows           = array();
		$wpdb->options_engine = 'MyISAM';
		self::assertTrue( $this->storage()->store_for_test( $this->package() )->is_successful() );
		self::assertSame( 'dashboard', $wpdb->presentation_value );
		$wpdb->rows                          = array();
		$wpdb->presentation_value            = 'automatic';
		$wpdb->presentation_concurrent_value = 'onboarding';
		self::assertTrue( $this->storage()->store_for_test( $this->package() )->is_successful() );
		self::assertSame( 'onboarding', $wpdb->presentation_value );
	}

	public function test_confirmed_github_management_preserves_absent_and_false_preferences_without_seeding(): void {
		global $wpdb;

		foreach ( array(
			null,
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- The fixture explicitly covers an existing serialized option document.
			serialize(
				array(
					'hide_github'  => false,
					'history_days' => 11,
				)
			),
		) as $saved ) {
			$wpdb->rows                   = array();
			$wpdb->general_settings_value = $saved;
			$result                       = $this->storage()->adopt_for_test( $this->package() );

			self::assertTrue( $result->is_successful() );
			self::assertSame( $saved, $wpdb->general_settings_value );
		}
	}

	public function test_failed_hide_preference_clear_does_not_roll_back_committed_github_management_record(): void {
		global $wpdb;

		foreach ( array( 'store', 'adopt', 'release_adopt' ) as $path ) {
			$wpdb->rows = array();
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Fixture owns the exact serialized option precondition.
			$wpdb->general_settings_value      = serialize( array( 'hide_github' => true ) );
			$wpdb->fail_general_settings_write = true;
			$result                            = match ( $path ) {
				'store' => $this->storage()->store_for_test( $this->package() ),
				'adopt' => $this->storage()->adopt_for_test( $this->package() ),
				'release_adopt' => $this->storage()->adopt_release_for_test(
					$this->release_package(),
					new ManagedReleaseConfiguration( 'example', 'example.php' )
				),
			};

			self::assertTrue( $result->is_successful(), $path );
			self::assertCount( 1, $wpdb->rows, $path );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Verify the failed best-effort preference write left the option untouched without rolling back the committed row.
			self::assertSame( serialize( array( 'hide_github' => true ) ), $wpdb->general_settings_value, $path );
		}
		$wpdb->fail_general_settings_write = false;
	}

	public function test_confirmed_github_management_evicts_repopulated_precommit_cache_only_after_commit(): void {
		global $wpdb;

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Fixture owns the exact stored option value.
		$wpdb->general_settings_value = serialize(
			array(
				'hide_github'  => true,
				'history_days' => 11,
			)
		);
		$precommit_deletes            = null;
		$wpdb->before_commit          = static function () use ( &$precommit_deletes ): void {
			$precommit_deletes                                    = $GLOBALS['ran_booster_attempt_cache_deletes'];
			$GLOBALS['ran_booster_storage_test_persistent_cache'] = array(
				'options:ran_booster_general_settings' => array(
					'hide_github'  => true,
					'history_days' => 11,
				),
				'options:alloptions'                   => array( 'ran_booster_general_settings' => array( 'hide_github' => true ) ),
				'options:notoptions'                   => array( 'ran_booster_general_settings' => true ),
			);
		};

		self::assertTrue( $this->storage()->adopt_for_test( $this->package() )->is_successful() );
		self::assertSame( array(), $precommit_deletes );
		self::assertSame( array(), $GLOBALS['ran_booster_storage_test_persistent_cache'] );
		self::assertSame(
			array(
				'hide_github'  => false,
				'history_days' => 11,
				'_revisions'   => array(
					'hide_github'           => 1,
					'self_update_discovery' => 0,
					'numeric'               => 0,
				),
			),
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Decodes only this fixture-owned stored option.
			unserialize( (string) $wpdb->general_settings_value )
		);

		$GLOBALS['ran_booster_attempt_cache_deletes']         = array();
		$GLOBALS['ran_booster_storage_test_persistent_cache'] = array( 'options:alloptions' => array( 'stale' => true ) );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replace only the focused database double for failed-COMMIT coverage.
		$wpdb              = StorageTestWpdb::create();
		$wpdb->fail_commit = true;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Fixture owns the exact stored option value.
		$wpdb->general_settings_value = serialize(
			array(
				'hide_github'  => true,
				'history_days' => 11,
			)
		);

		self::assertFalse( $this->storage()->adopt_for_test( $this->package() )->is_successful() );
		self::assertSame( array(), $GLOBALS['ran_booster_attempt_cache_deletes'] );
		self::assertSame( array( 'options:alloptions' => array( 'stale' => true ) ), $GLOBALS['ran_booster_storage_test_persistent_cache'] );
	}

	private function storage( bool $package_exists = true, ?Database $database = null ): PersistenceFailureTestRepository {
		return new PersistenceFailureTestRepository( $package_exists, $database );
	}

	private function package( string $identifier = 'example/example.php' ): AbstractPackage {
		$package    = new class( $identifier ) extends AbstractPackage {

			public function __construct( private readonly string $identifier = '' ) {
			}

			public function get_identifier(): string {
				return $this->identifier;
			}
		};
		$repository = new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'main' );
		$package->set_repository( $repository );
		$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		$package->set_subdirectory( '' );

		return $package;
	}

	private function release_package(): AbstractPackage {
		$package = $this->package();
		$package->set_source( PackageSource::RELEASE_ASSET, 1 );
		$package->set_subdirectory( null );
		return $package;
	}

	/** @return array<string, mixed> */
	private function edit_input(): array {
		$repository = new ManagedRepository( 'gh', 'owner/example', 'repository-id', 'main' );

		return array(
			'repository'               => $repository,
			'branch'                   => 'main',
			'deployment_policy'        => DeploymentPolicy::MANUAL->value,
			'subdirectory'             => '',
			'private'                  => '0',
			'credential_id'            => '',
			'expected_source'          => 'branch',
			'expected_source_revision' => 1,
			'expected_adoption_token'  => 'gh:repository-id:12345678-1234-4234-8234-123456789abc',
		);
	}

	private function assert_ambiguous_write( PackageMutationResult $result, PackageStorageOperation $operation ): void {
		self::assertSame( PackageMutationStatus::FAILED, $result->get_status() );
		self::assertSame( $operation, $result->get_operation() );
		self::assertSame( 'ran_booster_storage_verification_failed', $result->get_diagnostic_id() );
		self::assertTrue( $result->is_recovery_required() );
		self::assertStringContainsString( 'may have changed', $result->get_message() );
	}

	/** @return array<string, mixed> */
	private function stored_row(): array {
		return array(
			'id'                     => 1,
			'package'                => 'example/example.php',
			'repository'             => 'owner/example',
			'branch'                 => 'main',
			'package_type'           => 1,
			'provider'               => 'gh',
			'provider_repository_id' => 'repository-id',
			'adoption_token'         => 'gh:repository-id:12345678-1234-4234-8234-123456789abc',
			'private'                => 0,
			'deployment_policy'      => DeploymentPolicy::MANUAL->value,
			'subdirectory'           => '',
			'credential_id'          => '',
			'source'                 => 'branch',
			'source_revision'        => 1,
		);
	}
}

/** @extends AbstractPackageRepository<Package> */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class PersistenceFailureTestRepository extends AbstractPackageRepository {

	public function __construct( private readonly bool $exists, ?Database $database ) {
		parent::__construct( $database );
	}

	/** @return array<string, Package> */
	public function all_for_test( ?PackageSource $source = null ): array {
		return $this->all_packages( $source );
	}

	public function has_management_record_for_test( string $identifier ): bool {
		return $this->has_management_record( $identifier );
	}

	public function store_for_test( Package $package ): PackageMutationResult {
		return $this->store_package( $package );
	}

	public function adopt_for_test( Package $package ): PackageMutationResult {
		return $this->adopt_package( $package );
	}

	public function adopt_release_for_test( Package $package, ManagedReleaseConfiguration $configuration ): PackageMutationResult {
		return $this->adopt_release_package( $package, $configuration, 1 );
	}

	/** @param array<string, mixed> $input */
	public function edit_for_test( string $identifier, array $input ): PackageMutationResult {
		return $this->edit_package( $identifier, $input );
	}

	protected function package_type(): int {
		return 1;
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of package_exists retains the production method contract; these inputs do not affect this controlled result.
	protected function package_exists( string $identifier ): bool {
		return $this->exists;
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
