<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\ManagedRepository;
use RAN\PackageSource;

require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';

final class RepositoryBranchCheckEvidenceStoreTest extends TestCase {

	public function test_native_cas_persists_without_advisory_locks_and_rejects_unusable_or_failing_databases(): void {
		$original = $GLOBALS['wpdb'] ?? null;
		try {
			$database = new class() {
				public string $options    = 'wp_options';
				public string $last_error = '';
				public ?string $stored    = null;
				/** @var list<string> */
				public array $queries    = array();
				public bool $fail_writes = false;

				/** @return array{string, list<mixed>} */
				public function prepare( string $query, mixed ...$args ): array {
					return array( $query, array_values( $args ) );
				}

				/** @param array{string, list<mixed>} $prepared */
				public function query( array $prepared ): int|false {
					[$sql, $args]    = $prepared;
					$this->queries[] = $sql;
					if ( $this->fail_writes ) {
						$this->last_error = 'SQL failure';
						return false;
					}
					if ( str_starts_with( $sql, 'INSERT IGNORE' ) ) {
						if ( null !== $this->stored ) {
							return 0;
						}
						$this->stored = is_string( $args[2] ?? null ) ? $args[2] : null;
						return 1;
					}
					if ( str_starts_with( $sql, 'UPDATE' ) ) {
						if ( ( $args[3] ?? null ) !== $this->stored ) {
							return 0;
						}
						$this->stored = is_string( $args[1] ?? null ) ? $args[1] : null;
						return 1;
					}
					return 0;
				}
			};
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated SQLite-compatible database double without GET_LOCK.
			$GLOBALS['wpdb'] = $database;
			$store           = new NativeBranchEvidenceOptionStore( $database );
			$store->bump_provider_generation( 'gh' );
			self::assertSame( 1, $store->current_generation() );
			$store->bump_profile_generation( 'gh', 'profile-a' );
			self::assertSame( 2, $store->current_generation() );
			self::assertStringContainsString( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $database->queries[0] );
			self::assertStringContainsString( "UPDATE %i SET option_value = %s, autoload = 'no' WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)", $database->queries[1] );
			foreach ( $database->queries as $sql ) {
				self::assertStringNotContainsString( 'GET_LOCK', $sql );
				self::assertStringNotContainsString( 'RELEASE_LOCK', $sql );
			}

			$database->fail_writes = true;
			try {
				$store->bump_provider_generation( 'gh' );
				self::fail( 'Failed CAS writes must throw after exhausting retries.' );
			} catch ( \RuntimeException $failure ) {
				self::assertSame( 'Booster could not save repository branch check evidence.', $failure->getMessage() );
			}

			foreach ( array( null, new \stdClass(), new class() { public function prepare(): void {} } ) as $broken ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Verify unusable database connections fail closed.
				$GLOBALS['wpdb'] = $broken;
				try {
					$store->bump_profile_generation( 'gh', 'profile-a' );
					self::fail( 'Unusable database must not report successful mutation.' );
				} catch ( \RuntimeException $failure ) {
					self::assertSame( 'Booster could not save repository branch check evidence.', $failure->getMessage() );
				}
			}
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore test database connection.
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_cas_retries_on_contention_and_throws_when_retries_are_exhausted(): void {
		$store               = new InMemoryRepositoryBranchCheckEvidenceStore();
		$store->before_write = static function () use ( $store ): void {
			$store->records = array(
				'records'    => array(),
				'generation' => 5,
			);
		};
		$store->bump_provider_generation( 'gh' );
		self::assertSame( 6, $store->records['generation'] );

		$store->fail_writes = true;
		try {
			$store->bump_provider_generation( 'gh' );
			self::fail( 'Exhausted CAS retries must throw.' );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( 'Booster could not save repository branch check evidence.', $failure->getMessage() );
		}
		self::assertSame( 6, $store->records['generation'] );
	}

	public function test_verified_evidence_is_returned_only_for_the_exact_current_target_and_profile_generation(): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );

		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->record( 'plugin', $package, 'profile-a', 'verified' );

		$evidence = $store->find( 'plugin', $package, 'profile-a' );
		self::assertNotNull( $evidence );
		self::assertSame( 'verified', $evidence['outcome'] );
		self::assertNull( $store->find( 'plugin', $package, 'profile-b' ) );

		$store->bump_profile_generation( provider: 'gh', profile_id: 'profile-a' );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
	}

	public function test_fresh_failure_replaces_earlier_verified_evidence(): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );

		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->record( 'plugin', $package, 'profile-a', 'verified' );
		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->record( 'plugin', $package, 'profile-a', 'unable_to_check' );

		self::assertSame( 'unable_to_check', $store->find( 'plugin', $package, 'profile-a' )['outcome'] ?? null );
		self::assertCount( 1, $store->records['records'] );
	}

	public function test_a_failed_result_is_stored_with_its_time_and_applies_only_to_the_checked_target(): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );

		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->record( 'plugin', $package, 'profile-a', 'branch_unavailable' );

		$evidence = $store->find( 'plugin', $package, 'profile-a' );
		self::assertSame( 'branch_unavailable', $evidence['outcome'] ?? null );
		self::assertMatchesRegularExpression( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/', (string) ( $evidence['checked_at'] ?? '' ) );
		self::assertNull( $store->find( 'plugin', $package, 'profile-b' ) );

		$package->set_subdirectory( 'inner' );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ), 'A changed subfolder is not what was checked.' );
		$package->set_subdirectory( '' );
		self::assertNotNull( $store->find( 'plugin', $package, 'profile-a' ) );
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', '42', 'gone' ) );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ), 'A changed branch is not what was checked.' );
	}

	public function test_clear_invalidates_an_in_flight_check_before_it_can_record_stale_evidence(): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
		$stale   = $store->profile_fingerprint_for( $package, 'profile-a' );

		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->clear( 'plugin', $package );
		$store->record( 'plugin', $package, 'profile-a', 'verified', $stale );

		$package = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ), token: 'gh:42:22222222-2222-4222-8222-222222222222' );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );

		$fresh = $store->profile_fingerprint_for( $package, 'profile-a' );
		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->record( 'plugin', $package, 'profile-a', 'verified', $fresh );

		$evidence = $store->find( 'plugin', $package, 'profile-a' );
		self::assertNotNull( $evidence );
		self::assertSame( 'verified', $evidence['outcome'] );
	}

	public function test_a_save_that_changes_nothing_checked_keeps_the_stored_result_and_its_time(): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->record( 'plugin', $package, 'profile-a', 'verified' );
		$before = $store->find( 'plugin', $package, 'profile-a' );
		self::assertNotNull( $before );

		// Every save, including Save and reinstall and a save with no change, raises the source revision.
		$package->set_source( PackageSource::BRANCH, 2 );
		$package->set_source( PackageSource::BRANCH, 3 );

		self::assertSame( $before, $store->find( 'plugin', $package, 'profile-a' ) );
	}

	/** @param callable(BranchEvidencePackage): void $change */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'changes_to_what_was_checked' )]
	public function test_a_change_to_what_was_checked_drops_the_stored_result( callable $change ): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main', true, 'cred-a' ) );
		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->record( 'plugin', $package, 'profile-a', 'branch_unavailable' );
		self::assertNotNull( $store->find( 'plugin', $package, 'profile-a' ) );

		$change( $package );

		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
	}

	/** @return array<string, array{callable(BranchEvidencePackage): void}> */
	public static function changes_to_what_was_checked(): array {
		return array(
			'branch'     => array( static fn ( BranchEvidencePackage $package ) => $package->set_repository( new ManagedRepository( 'gh', 'owner/example', '42', 'other', true, 'cred-a' ) ) ),
			'subfolder'  => array( static fn ( BranchEvidencePackage $package ) => $package->set_subdirectory( 'inner' ) ),
			'repository' => array( static fn ( BranchEvidencePackage $package ) => $package->set_repository( new ManagedRepository( 'gh', 'owner/elsewhere', '42', 'main', true, 'cred-a' ) ) ),
			'credential' => array( static fn ( BranchEvidencePackage $package ) => $package->set_repository( new ManagedRepository( 'gh', 'owner/example', '42', 'main', true, 'cred-b' ) ) ),
			'source'     => array( static fn ( BranchEvidencePackage $package ) => $package->set_source( PackageSource::RELEASE_ASSET, 2 ) ),
		);
	}

	public function test_a_provider_generation_change_invalidates_evidence(): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->record( 'plugin', $package, 'profile-a', 'verified' );
		$store->bump_provider_generation( 'gh' );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
	}

	public function test_evidence_written_after_profile_mutation_retains_the_original_profile_generation(): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
		$profile = $store->profile_fingerprint_for( $package, 'profile-a' );

		$store->bump_profile_generation( 'gh', 'profile-a' );
		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->record( 'plugin', $package, 'profile-a', 'verified', $profile );

		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
	}

	public function test_anonymous_access_does_not_collide_with_aprofile_named_anonymous(): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );

		$store->begin_check( 'plugin', $package, null );
		$store->record( 'plugin', $package, null, 'verified' );

		self::assertNotNull( $store->find( 'plugin', $package, null ) );
		self::assertNull( $store->find( 'plugin', $package, 'anonymous' ) );
	}

	public function test_deferred_subdirectory_check_records_the_branch_as_verified(): void {
		$store    = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package  = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
		$activity = new \RAN\Activity\ActivityStore( $store->database, 'test_activity' );
		$capture  = $store->activity_context( 'plugin', $package, 'branch.check' );
		self::assertNotNull( $capture['adoption_token'] );

		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->record( 'plugin', $package, 'profile-a', 'subdirectory_deferred' );
		$summary = $activity->summary( 'plugin', $capture['subject_identity'], $capture['adoption_token'], $capture['context'], 'branch.check' );

		self::assertNotNull( $store->find( 'plugin', $package, 'profile-a' ) );
		self::assertSame( 'verified', $summary['latest']['reason'] ?? null );
		self::assertSame( 'succeeded', $summary['observation']['status'] ?? null );
	}

	public function test_confirmed_missing_path_replaces_positive_observation_across_later_uncertain_checks(): void {
		$store    = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package  = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
		$activity = new \RAN\Activity\ActivityStore( $store->database, 'test_activity' );
		$capture  = $store->activity_context( 'plugin', $package, 'branch.check' );
		self::assertNotNull( $capture['adoption_token'] );
		foreach ( array( 'verified', 'subdirectory_unavailable', 'unable_to_check', 'subdirectory_unverified', 'provider_unavailable' ) as $outcome ) {
			$store->begin_check( 'plugin', $package, 'profile-a' );
			$store->record( 'plugin', $package, 'profile-a', $outcome );
			$summary = $activity->summary( 'plugin', $capture['subject_identity'], $capture['adoption_token'], $capture['context'], 'branch.check' );
			self::assertTrue( $summary['available'] );
			self::assertSame( $outcome, $summary['latest']['reason'] ?? null );
			self::assertSame( 'verified' === $outcome ? 'verified' : 'subdirectory_unavailable', $summary['observation']['reason'] ?? null );
			self::assertSame( 'verified' === $outcome ? 'succeeded' : 'rejected', $summary['observation']['status'] ?? null );
			self::assertSame( $outcome, $store->find( 'plugin', $package, 'profile-a' )['outcome'] ?? null );
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'specific_branch_failures' )]
	public function test_specific_branch_failures_are_rejected_without_verification_evidence( string $outcome, string $reason, string $expected_status = 'rejected' ): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->record( 'plugin', $package, 'profile-a', 'verified' );
		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->record( 'plugin', $package, 'profile-a', $outcome );

		self::assertSame( $outcome, $store->find( 'plugin', $package, 'profile-a' )['outcome'] ?? null );
		self::assertCount( 1, $store->records['records'] );
		self::assertSame( $expected_status, $store->database->records[2]['status'] );
		self::assertSame( 'none', $store->database->records[2]['effect'] );
		self::assertSame( $reason, $store->database->records[2]['reason'] );
	}

	/** @return array<string, array{0: string, 1: string, 2?: string}> */
	public static function specific_branch_failures(): array {
		return array(
			'missing'                => array( 'branch_unavailable', 'ref_not_found' ),
			'redirected'             => array( 'branch_redirected', 'redirect_blocked' ),
			'credential rejected'    => array( 'credential_rejected', 'credential_rejected' ),
			'credential expired'     => array( 'credential_expired', 'credential_expired' ),
			'credential unavailable' => array( 'credential_unavailable', 'credential_store_unavailable', 'failed' ),
			'access denied'          => array( 'access_denied', 'permission_denied' ),
			'not found or no access' => array( 'not_found_or_no_access', 'repository_not_found_or_no_access' ),
			'repository changed'     => array( 'repository_changed', 'repository_identity_changed' ),
			'rate limited'           => array( 'rate_limited', 'rate_limited', 'failed' ),
			'provider unreachable'   => array( 'provider_unreachable', 'provider_unreachable', 'failed' ),
		);
	}

	public function test_utc_timestamp_parses_only_canonical_utc_iso_timestamps(): void {
		self::assertSame( ( new \DateTimeImmutable( '2026-11-21T10:00:00Z', new \DateTimeZone( 'UTC' ) ) )->getTimestamp(), RepositoryBranchCheckEvidenceStore::utc_timestamp( '2026-11-21T10:00:00Z' ) );
		self::assertNull( RepositoryBranchCheckEvidenceStore::utc_timestamp( null ) );
		self::assertNull( RepositoryBranchCheckEvidenceStore::utc_timestamp( '' ) );
		self::assertNull( RepositoryBranchCheckEvidenceStore::utc_timestamp( '2026-11-21 10:00:00' ) );
		self::assertNull( RepositoryBranchCheckEvidenceStore::utc_timestamp( '2026-02-30T10:00:00Z' ) );
	}

	public function test_optional_history_failures_do_not_suppress_fresh_verification(): void {
		foreach ( array( 'fail_insert', 'fail_complete', 'fail_read' ) as $failure ) {
			$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
			$package = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
			$store->begin_check( 'plugin', $package, 'profile-a' );
			$store->record( 'plugin', $package, 'profile-a', 'verified' );
			self::assertNotNull( $store->find( 'plugin', $package, 'profile-a' ) );
			$store->database->$failure = true;
			$store->begin_check( 'plugin', $package, 'profile-a' );
			self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
			$store->record( 'plugin', $package, 'profile-a', 'verified' );
			self::assertNotNull( $store->find( 'plugin', $package, 'profile-a' ) );
			$store->begin_check( 'plugin', $package, 'profile-a' );
			$store->record( 'plugin', $package, 'profile-a', 'unable_to_check' );
			self::assertSame( 'unable_to_check', $store->find( 'plugin', $package, 'profile-a' )['outcome'] ?? null );
		}
	}

	public function test_check_start_freezes_context_before_credential_changes_for_operational_verification(): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->bump_profile_generation( 'gh', 'profile-a' );
		$store->record( 'plugin', $package, 'profile-a', 'verified' );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
		self::assertCount( 1, $store->database->records );
		self::assertSame( 'verified', $store->database->records[1]['reason'] );
		$records = $store->records['records'];
		self::assertIsArray( $records );
		self::assertSame( array( 'nonce', 'outcome', 'checked_at', 'target', 'profile' ), array_keys( array_values( $records )[0] ) );
	}

	public function test_the_store_caps_distinct_package_records_at_two_hundred(): void {
		$store = new InMemoryRepositoryBranchCheckEvidenceStore();
		for ( $index = 0; $index < 201; ++$index ) {
			$package = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ), 'example/' . $index . '.php' );
			$store->begin_check( 'plugin', $package, 'profile-a' );
			$store->record(
				'plugin',
				new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ), 'example/' . $index . '.php' ),
				'profile-a',
				'verified'
			);
		}

		self::assertCount( 200, $store->records['records'] );
		self::assertNull( $store->find( 'plugin', new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ), 'example/0.php' ), 'profile-a' ) );
	}

	public function test_credential_and_provider_mutations_use_one_bounded_generation_value(): void {
		$store = new InMemoryRepositoryBranchCheckEvidenceStore();
		$store->bump_profile_generation( 'gh', 'profile-a' );
		$store->bump_provider_generation( 'gh' );

		self::assertSame( 2, $store->records['generation'] );
		self::assertArrayNotHasKey( 'profile_generations', $store->records );
		self::assertArrayNotHasKey( 'provider_generations', $store->records );
	}

	public function test_cas_prevents_a_stale_record_from_undoing_a_concurrent_generation_bump(): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
		$profile = $store->profile_fingerprint_for( $package, 'profile-a' );
		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->after_read = static function () use ( $store ): void {
			$store->bump_profile_generation( 'gh', 'profile-a' );
		};

		$store->record( 'plugin', $package, 'profile-a', 'verified', $profile );

		self::assertSame( 1, $store->records['generation'] );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
	}

	public function test_late_completion_cannot_replace_a_newer_pending_completed_or_failed_check(): void {
		foreach ( array( null, 'verified', 'unable_to_check' ) as $newer_outcome ) {
			$older          = new InMemoryRepositoryBranchCheckEvidenceStore();
			$newer          = new InMemoryRepositoryBranchCheckEvidenceStore();
			$newer->records =& $older->records;
			$package        = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
			$older->begin_check( 'plugin', $package, 'profile-a' );
			$newer->begin_check( 'plugin', $package, 'profile-a' );
			if ( null !== $newer_outcome ) {
				$newer->record( 'plugin', $package, 'profile-a', $newer_outcome );
			}
			$before = $newer->records;
			$older->record( 'plugin', $package, 'profile-a', 'verified' );
			self::assertSame( $before, $newer->records );
			self::assertSame( null !== $newer_outcome, null !== $older->find( 'plugin', $package, 'profile-a' ) );
			self::assertSame( 'verified', $older->database->records[1]['reason'] );
		}
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_cached_older_nonce_is_discarded_before_completion_comparison(): void {
		require_once __DIR__ . '/BranchEvidenceCacheWordPressFunctions.php';
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$store                                   = new class(new \RAN\Activity\ActivityStore( new \RAN\Tests\Support\BranchActivityConnection(), 'test_activity' )) extends RepositoryBranchCheckEvidenceStore {
			protected function write_option( mixed $expected, array $records ): bool {
				unset( $expected );
				$GLOBALS['ran_booster_branch_database'][ self::OPTION_NAME ] = $records;
				return true;
			}
		};
		$package                                 = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
		$store->begin_check( 'plugin', $package, 'profile-a' );
		$older = $GLOBALS['ran_booster_branch_database'][ RepositoryBranchCheckEvidenceStore::OPTION_NAME ];
		self::assertIsArray( $older );
		$newer = $older;
		self::assertIsArray( $newer['records'] );
		$key = array_key_first( $newer['records'] );
		self::assertNotNull( $key );
		$newer['records'][ $key ] = array( 'nonce' => str_repeat( 'b', 32 ) );
		$GLOBALS['ran_booster_branch_database'][ RepositoryBranchCheckEvidenceStore::OPTION_NAME ] = $newer;
		$GLOBALS['ran_booster_branch_cache'][ RepositoryBranchCheckEvidenceStore::OPTION_NAME ]    = $older;
		$GLOBALS['ran_booster_branch_cache_deletes'] = array();
		$store->record( 'plugin', $package, 'profile-a', 'verified' );
		self::assertSame( $newer, $GLOBALS['ran_booster_branch_database'][ RepositoryBranchCheckEvidenceStore::OPTION_NAME ] );
		self::assertContains( array( RepositoryBranchCheckEvidenceStore::OPTION_NAME, 'options' ), $GLOBALS['ran_booster_branch_cache_deletes'] );
		self::assertContains( array( 'alloptions', 'options' ), $GLOBALS['ran_booster_branch_cache_deletes'] );
		self::assertContains( array( 'notoptions', 'options' ), $GLOBALS['ran_booster_branch_cache_deletes'] );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
	}

	public function test_cas_retry_resets_last_recorded_checked_at_when_concurrent_check_supersedes_nonce(): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->before_write = static function () use ( $store ): void {
			$records = is_array( $store->records['records'] ?? null ) ? $store->records['records'] : array();
			$key     = array_key_first( $records );
			if ( null !== $key ) {
				$records[ $key ]           = array( 'nonce' => str_repeat( 'c', 32 ) );
				$store->records['records'] = $records;
			}
		};
		$store->record( 'plugin', $package, 'profile-a', 'verified' );
		self::assertNull( $store->last_recorded_checked_at() );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
	}

	public function test_completion_requires_a_pre_work_capture(): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'The repository branch check was not started.' );
		$store->record( 'plugin', $package, 'profile-a', 'verified' );
	}

	public function test_source_change_during_check_does_not_verify_the_replacement_source(): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
		$store->begin_check( 'plugin', $package, 'profile-a' );
		$package->set_source( PackageSource::RELEASE_ASSET, 2 );
		$store->record( 'plugin', $package, 'profile-a', 'verified' );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
	}

	public function test_malformed_stored_record_is_ignored_without_warnings(): void {
		$store          = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package        = new BranchEvidencePackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
		$store->records = array(
			'records' => array(
				hash( 'sha256', "plugin\\0example/example.php" ) => array(
					'outcome'    => 'verified',
					'checked_at' => '2026-08-22T00:00:00Z',
					'target'     => array(),
					'profile'    => array(),
				),
			),
		);

		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
	}
}


// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Local fixtures keep the cache contract self-contained.
final class InMemoryRepositoryBranchCheckEvidenceStore extends RepositoryBranchCheckEvidenceStore {

	/** @var array<string, mixed> */
	public array $records = array();
	public \RAN\Tests\Support\BranchActivityConnection $database;
	public ?\Closure $after_read   = null;
	public ?\Closure $before_write = null;
	public bool $fail_writes       = false;

	public function __construct() {
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$this->database                          = new \RAN\Tests\Support\BranchActivityConnection();
		parent::__construct( new \RAN\Activity\ActivityStore( $this->database, 'test_activity' ) );
	}

	/** @return array<array-key, mixed> */
	protected function read_option(): array {
		$records = $this->records;
		if ( null !== $this->after_read ) {
			$after_read       = $this->after_read;
			$this->after_read = null;
			$after_read();
		}

		return $records;
	}

	protected function write_option( mixed $expected, array $records ): bool {
		if ( null !== $this->before_write ) {
			$callback           = $this->before_write;
			$this->before_write = null;
			$callback();
		}
		if ( $this->fail_writes || $expected !== $this->records ) {
			return false;
		}
		$this->records = $records;
		return true;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Local fixtures keep the cache contract self-contained.
final class BranchEvidencePackage extends AbstractPackage {

	public function __construct( ?ManagedRepository $repository = null, private string $identifier = 'example/example.php', string $token = 'gh:42:11111111-1111-4111-8111-111111111111' ) {
		TestCase::assertNotNull( $repository );
		$this->repository = $repository;
		$this->set_adoption_token( $token );
	}

	public function get_identifier(): string {
		return $this->identifier;
	}

	protected function runtime_slug(): string {
		return 'example';
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Explicit option seam exercises the real wp_options CAS write path.
final class NativeBranchEvidenceOptionStore extends RepositoryBranchCheckEvidenceStore {
	public function __construct( private readonly object $database ) {
		parent::__construct();
	}

	protected function read_option(): mixed {
		$raw = property_exists( $this->database, 'stored' ) ? $this->database->stored : null;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Decodes only this fixture-owned stored snapshot.
		return is_string( $raw ) ? unserialize( $raw, array( 'allowed_classes' => false ) ) : null;
	}
}
