<?php
/**
 * Unit tests for RepositoryBranchCheckEvidenceStore CAS persistence, invalidation, and activity recording.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Activity\ActivityStore;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\BranchActivityConnection;
use RuntimeException;

require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';

/**
 * @phpstan-import-type BranchCheckOutcome from RepositoryBranchCheckEvidenceStore
 */
final class RepositoryBranchCheckEvidenceStoreTest extends TestCase {

	use AssertsExceptions;

	private const SAVE_ERROR = 'Booster could not save repository branch check evidence.';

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
			$store           = new class( $database ) extends RepositoryBranchCheckEvidenceStore {
				public function __construct( private readonly object $database ) {
					parent::__construct();
				}

				protected function read_option(): mixed {
					$raw = property_exists( $this->database, 'stored' ) ? $this->database->stored : null;
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Decodes only this fixture-owned stored snapshot.
					return is_string( $raw ) ? unserialize( $raw, array( 'allowed_classes' => false ) ) : null;
				}
			};
			$store->bump_provider_generation( 'gh' );
			self::assertSame( 1, $store->current_generation() );
			$store->bump_profile_generation( 'gh', 'profile-a' );
			self::assertSame( 2, $store->current_generation() );
			self::assertStringContainsString( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $database->queries[0] );
			self::assertStringContainsString( "UPDATE %i SET option_value = %s, autoload = 'no' WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)", $database->queries[1] );
			foreach ( $database->queries as $index => $sql ) {
				self::assertStringNotContainsString( 'GET_LOCK', $sql, "query {$index}" );
				self::assertStringNotContainsString( 'RELEASE_LOCK', $sql, "query {$index}" );
			}

			$database->fail_writes = true;
			self::assert_throws( RuntimeException::class, static fn () => $store->bump_provider_generation( 'gh' ), 'Failed CAS writes must throw after exhausting retries.', self::SAVE_ERROR );

			$prepare_only     = new class() {
				public function prepare(): void {}
			};
			$broken_databases = array(
				'null'         => null,
				'stdClass'     => new \stdClass(),
				'prepare-only' => $prepare_only,
			);
			foreach ( $broken_databases as $label => $broken ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Verify unusable database connections fail closed.
				$GLOBALS['wpdb'] = $broken;
				self::assert_throws( RuntimeException::class, static fn () => $store->bump_profile_generation( 'gh', 'profile-a' ), "Unusable database ({$label}) must fail closed.", self::SAVE_ERROR );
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
		self::assert_throws( RuntimeException::class, static fn () => $store->bump_provider_generation( 'gh' ), 'Exhausted CAS retries must throw.', self::SAVE_ERROR );
		self::assertSame( 6, $store->current_generation() );
	}

	public function test_verified_evidence_is_scoped_to_profile_and_invalidated_by_generation_or_source_changes(): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = self::package();

		self::record_check( $store, $package, 'verified' );
		$evidence = $store->find( 'plugin', $package, 'profile-a' );
		self::assertNotNull( $evidence );
		self::assertSame( 'verified', $evidence['outcome'] );
		self::assertNull( $store->find( 'plugin', $package, 'profile-b' ) );

		// Profile and provider generation bumps share one bounded generation counter and invalidate evidence.
		$store->bump_profile_generation( provider: 'gh', profile_id: 'profile-a' );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
		self::record_check( $store, $package, 'verified' );
		$store->bump_provider_generation( 'gh' );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
		self::assertSame( 2, $store->records['generation'] );
		self::assertArrayNotHasKey( 'profile_generations', $store->records );
		self::assertArrayNotHasKey( 'provider_generations', $store->records );

		// Evidence written with a pre-mutation profile fingerprint stays invalid after a profile bump.
		$profile = $store->profile_fingerprint_for( $package, 'profile-a' );
		$store->bump_profile_generation( 'gh', 'profile-a' );
		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->record( 'plugin', $package, 'profile-a', 'verified', $profile );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );

		// Anonymous (null) profile does not collide with a literal 'anonymous' profile ID.
		self::record_check( $store, $package, 'verified', null );
		self::assertNotNull( $store->find( 'plugin', $package, null ) );
		self::assertNull( $store->find( 'plugin', $package, 'anonymous' ) );

		// A source switch mid-check does not verify the replacement source.
		$source_store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$source_package = self::package();
		$source_store->begin_check( 'plugin', $source_package, 'profile-a' );
		$source_package->set_source( PackageSource::RELEASE_ASSET, 2 );
		$source_store->record( 'plugin', $source_package, 'profile-a', 'verified' );
		self::assertNull( $source_store->find( 'plugin', $source_package, 'profile-a' ) );
	}

	public function test_fresh_failure_replaces_verified_evidence_records_time_and_tracks_exact_target(): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = self::package();

		self::record_check( $store, $package, 'verified' );
		$before = $store->find( 'plugin', $package, 'profile-a' );
		self::assertNotNull( $before );
		// Every save, including Save and reinstall and a save with no change, raises the source revision.
		$package->set_source( PackageSource::BRANCH, 2 );
		$package->set_source( PackageSource::BRANCH, 3 );
		self::assertSame( $before, $store->find( 'plugin', $package, 'profile-a' ) );

		self::record_check( $store, $package, 'unable_to_check' );
		self::assertSame( 'unable_to_check', $store->find( 'plugin', $package, 'profile-a' )['outcome'] ?? null );
		self::assertCount( 1, $store->records['records'] );

		self::record_check( $store, $package, 'branch_unavailable' );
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
		$package = self::package();
		$stale   = $store->profile_fingerprint_for( $package, 'profile-a' );

		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->clear( 'plugin', $package );
		$store->record( 'plugin', $package, 'profile-a', 'verified', $stale );

		$package = self::package( token: 'gh:42:22222222-2222-4222-8222-222222222222' );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );

		$fresh = $store->profile_fingerprint_for( $package, 'profile-a' );
		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->record( 'plugin', $package, 'profile-a', 'verified', $fresh );

		$evidence = $store->find( 'plugin', $package, 'profile-a' );
		self::assertNotNull( $evidence );
		self::assertSame( 'verified', $evidence['outcome'] );
	}

	/** @param callable(AbstractPackage): void $change */
	#[DataProvider( 'changes_to_what_was_checked' )]
	public function test_a_change_to_what_was_checked_drops_the_stored_result( callable $change ): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = self::package( is_private: true, credential: 'cred-a' );
		self::record_check( $store, $package, 'branch_unavailable' );
		self::assertNotNull( $store->find( 'plugin', $package, 'profile-a' ) );

		$change( $package );

		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
	}

	/** @return array<string, array{callable(AbstractPackage): void}> */
	public static function changes_to_what_was_checked(): array {
		return array(
			'branch'     => array( static fn ( AbstractPackage $package ) => $package->set_repository( new ManagedRepository( 'gh', 'owner/example', '42', 'other', true, 'cred-a' ) ) ),
			'subfolder'  => array( static fn ( AbstractPackage $package ) => $package->set_subdirectory( 'inner' ) ),
			'repository' => array( static fn ( AbstractPackage $package ) => $package->set_repository( new ManagedRepository( 'gh', 'owner/elsewhere', '42', 'main', true, 'cred-a' ) ) ),
			'credential' => array( static fn ( AbstractPackage $package ) => $package->set_repository( new ManagedRepository( 'gh', 'owner/example', '42', 'main', true, 'cred-b' ) ) ),
			'source'     => array( static fn ( AbstractPackage $package ) => $package->set_source( PackageSource::RELEASE_ASSET, 2 ) ),
		);
	}

	public function test_deferred_subdirectory_and_missing_path_observations_update_activity_summary(): void {
		$deferred_store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$deferred_package = self::package();
		$deferred_act     = new ActivityStore( $deferred_store->database, 'test_activity' );
		$deferred_ctx     = $deferred_store->activity_context( 'plugin', $deferred_package, 'branch.check' );
		self::assertNotNull( $deferred_ctx['adoption_token'] );

		self::record_check( $deferred_store, $deferred_package, 'subdirectory_deferred' );
		$deferred_summary = $deferred_act->summary( 'plugin', $deferred_ctx['subject_identity'], $deferred_ctx['adoption_token'], $deferred_ctx['context'], 'branch.check' );
		self::assertNotNull( $deferred_store->find( 'plugin', $deferred_package, 'profile-a' ) );
		self::assertSame( 'verified', $deferred_summary['latest']['reason'] ?? null );
		self::assertSame( 'succeeded', $deferred_summary['observation']['status'] ?? null );

		$store    = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package  = self::package();
		$activity = new ActivityStore( $store->database, 'test_activity' );
		$capture  = $store->activity_context( 'plugin', $package, 'branch.check' );
		self::assertNotNull( $capture['adoption_token'] );
		foreach ( array( 'verified', 'subdirectory_unavailable', 'unable_to_check', 'subdirectory_unverified', 'provider_unavailable' ) as $outcome ) {
			self::record_check( $store, $package, $outcome );
			$summary = $activity->summary( 'plugin', $capture['subject_identity'], $capture['adoption_token'], $capture['context'], 'branch.check' );
			self::assertTrue( $summary['available'], $outcome );
			self::assertSame( $outcome, $summary['latest']['reason'] ?? null, $outcome );
			self::assertSame( 'verified' === $outcome ? 'verified' : 'subdirectory_unavailable', $summary['observation']['reason'] ?? null, $outcome );
			self::assertSame( 'verified' === $outcome ? 'succeeded' : 'rejected', $summary['observation']['status'] ?? null, $outcome );
			self::assertSame( $outcome, $store->find( 'plugin', $package, 'profile-a' )['outcome'] ?? null, $outcome );
		}
	}

	/** @param BranchCheckOutcome $outcome */
	#[DataProvider( 'specific_branch_failures' )]
	public function test_specific_branch_failures_are_rejected_without_verification_evidence( string $outcome, string $reason, string $expected_status = 'rejected' ): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = self::package();
		self::record_check( $store, $package, 'verified' );
		self::record_check( $store, $package, $outcome );

		self::assertSame( $outcome, $store->find( 'plugin', $package, 'profile-a' )['outcome'] ?? null );
		self::assertCount( 1, $store->records['records'] );
		self::assertSame( $expected_status, $store->database->records[2]['status'] );
		self::assertSame( 'none', $store->database->records[2]['effect'] );
		self::assertSame( $reason, $store->database->records[2]['reason'] );
	}

	/** @return array<string, array{0: BranchCheckOutcome, 1: string, 2?: string}> */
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
		self::assertSame( ( new DateTimeImmutable( '2026-11-21T10:00:00Z', new DateTimeZone( 'UTC' ) ) )->getTimestamp(), RepositoryBranchCheckEvidenceStore::utc_timestamp( '2026-11-21T10:00:00Z' ) );
		foreach ( array( null, '', '2026-11-21 10:00:00', '2026-02-30T10:00:00Z' ) as $index => $invalid ) {
			self::assertNull( RepositoryBranchCheckEvidenceStore::utc_timestamp( $invalid ), "invalid #{$index}" );
		}
	}

	public function test_optional_history_failures_do_not_suppress_fresh_verification(): void {
		foreach ( array( 'fail_insert', 'fail_complete', 'fail_read' ) as $failure ) {
			$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
			$package = self::package();
			self::record_check( $store, $package, 'verified' );
			self::assertNotNull( $store->find( 'plugin', $package, 'profile-a' ), $failure );
			$store->database->$failure = true;
			$store->begin_check( 'plugin', $package, 'profile-a' );
			self::assertNull( $store->find( 'plugin', $package, 'profile-a' ), $failure );
			$store->record( 'plugin', $package, 'profile-a', 'verified' );
			self::assertNotNull( $store->find( 'plugin', $package, 'profile-a' ), $failure );
			self::record_check( $store, $package, 'unable_to_check' );
			self::assertSame( 'unable_to_check', $store->find( 'plugin', $package, 'profile-a' )['outcome'] ?? null, $failure );
		}
	}

	public function test_check_start_freezes_context_and_store_caps_records_at_two_hundred(): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = self::package();
		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->bump_profile_generation( 'gh', 'profile-a' );
		$store->record( 'plugin', $package, 'profile-a', 'verified' );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
		self::assertCount( 1, $store->database->records );
		self::assertSame( 'verified', $store->database->records[1]['reason'] );
		$records = $store->records['records'];
		self::assertIsArray( $records );
		self::assertSame( array( 'nonce', 'outcome', 'checked_at', 'target', 'profile' ), array_keys( array_values( $records )[0] ) );

		$capped = new InMemoryRepositoryBranchCheckEvidenceStore();
		for ( $index = 0; $index < 201; ++$index ) {
			$identifier = 'example/' . $index . '.php';
			$capped->begin_check( 'plugin', self::package( identifier: $identifier ), 'profile-a' );
			$capped->record( 'plugin', self::package( identifier: $identifier ), 'profile-a', 'verified' );
		}
		self::assertCount( 200, $capped->records['records'] );
		self::assertNull( $capped->find( 'plugin', self::package( identifier: 'example/0.php' ), 'profile-a' ) );
	}

	public function test_concurrent_cas_races_preserve_newer_generations_and_nonces(): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = self::package();
		$profile = $store->profile_fingerprint_for( $package, 'profile-a' );
		$store->begin_check( 'plugin', $package, 'profile-a' );
		$store->after_read = static function () use ( $store ): void {
			$store->bump_profile_generation( 'gh', 'profile-a' );
		};
		$store->record( 'plugin', $package, 'profile-a', 'verified', $profile );
		self::assertSame( 1, $store->records['generation'] );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );

		$retry_store = new InMemoryRepositoryBranchCheckEvidenceStore();
		$retry_store->begin_check( 'plugin', $package, 'profile-a' );
		$retry_store->before_write = static function () use ( $retry_store ): void {
			$records = is_array( $retry_store->records['records'] ?? null ) ? $retry_store->records['records'] : array();
			$key     = array_key_first( $records );
			if ( null !== $key ) {
				$records[ $key ]                 = array( 'nonce' => str_repeat( 'c', 32 ) );
				$retry_store->records['records'] = $records;
			}
		};
		$retry_store->record( 'plugin', $package, 'profile-a', 'verified' );
		self::assertNull( $retry_store->last_recorded_checked_at() );
		self::assertNull( $retry_store->find( 'plugin', $package, 'profile-a' ) );

		foreach ( array( null, 'verified', 'unable_to_check' ) as $newer_outcome ) {
			$label          = $newer_outcome ?? 'pending';
			$older          = new InMemoryRepositoryBranchCheckEvidenceStore();
			$newer          = new InMemoryRepositoryBranchCheckEvidenceStore();
			$newer->records =& $older->records;
			$older->begin_check( 'plugin', $package, 'profile-a' );
			$newer->begin_check( 'plugin', $package, 'profile-a' );
			if ( null !== $newer_outcome ) {
				$newer->record( 'plugin', $package, 'profile-a', $newer_outcome );
			}
			$before = $newer->records;
			$older->record( 'plugin', $package, 'profile-a', 'verified' );
			self::assertSame( $before, $newer->records, $label );
			self::assertSame( null !== $newer_outcome, null !== $older->find( 'plugin', $package, 'profile-a' ), $label );
			self::assertSame( 'verified', $older->database->records[1]['reason'], $label );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_cached_older_nonce_is_discarded_before_completion_comparison(): void {
		require_once __DIR__ . '/BranchEvidenceCacheWordPressFunctions.php';
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$store                                   = new class( new ActivityStore( new BranchActivityConnection(), 'test_activity' ) ) extends RepositoryBranchCheckEvidenceStore {
			protected function write_option( mixed $expected, array $records ): bool {
				unset( $expected );
				$GLOBALS['ran_booster_branch_database'][ self::OPTION_NAME ] = $records;
				return true;
			}
		};
		$package                                 = self::package();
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

	public function test_completion_requires_a_pre_work_capture_and_ignores_malformed_stored_records(): void {
		$store   = new InMemoryRepositoryBranchCheckEvidenceStore();
		$package = self::package();
		self::assert_throws( RuntimeException::class, static fn () => $store->record( 'plugin', $package, 'profile-a', 'verified' ), 'Recording without begin_check must fail.', 'The repository branch check was not started.' );

		$store->records = array(
			'records' => array(
				hash( 'sha256', "plugin\\0example/example.php\\0gh:42:11111111-1111-4111-8111-111111111111" ) => array(
					'outcome'    => 'verified',
					'checked_at' => '2026-08-22T00:00:00Z',
					'target'     => array(),
					'profile'    => array(),
				),
			),
		);
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
	}

	private static function package( string $identifier = 'example/example.php', bool $is_private = false, string $credential = '', string $token = 'gh:42:11111111-1111-4111-8111-111111111111' ): AbstractPackage {
		$repository = new ManagedRepository( 'gh', 'owner/example', '42', 'main', $is_private, $credential );

		return new class( $repository, $identifier, $token ) extends AbstractPackage {
			public function __construct( ?ManagedRepository $repository = null, private string $identifier = 'example/example.php', string $token = '' ) {
				$this->repository = $repository;
				$this->set_adoption_token( $token );
			}

			public function get_identifier(): string {
				return $this->identifier;
			}

			protected function runtime_slug(): string {
				return 'example';
			}
		};
	}

	/** @param BranchCheckOutcome $outcome */
	private static function record_check( RepositoryBranchCheckEvidenceStore $store, AbstractPackage $package, string $outcome, ?string $profile = 'profile-a' ): void {
		$store->begin_check( 'plugin', $package, $profile );
		$store->record( 'plugin', $package, $profile, $outcome );
	}
}


// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Local fixture keeps the in-memory CAS contract self-contained.
final class InMemoryRepositoryBranchCheckEvidenceStore extends RepositoryBranchCheckEvidenceStore {

	/** @var array<string, mixed> */
	public array $records = array();
	public BranchActivityConnection $database;
	public ?\Closure $after_read   = null;
	public ?\Closure $before_write = null;
	public bool $fail_writes       = false;

	public function __construct() {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$this->database                          = new BranchActivityConnection();
		parent::__construct( new ActivityStore( $this->database, 'test_activity' ) );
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
