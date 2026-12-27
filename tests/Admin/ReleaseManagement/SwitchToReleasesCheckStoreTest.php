<?php
/**
 * Unit tests for the bounded Switch-to-releases check evidence store.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Tests\Support\AssertsExceptions;
use RAN\WordPress\SwitchToReleasesCheckStore;
use RuntimeException;

require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';

final class SwitchToReleasesCheckStoreTest extends TestCase {
	use AssertsExceptions;

	public function test_record_and_find_preserve_eight_gates_unreached_states_and_strip_warnings(): void {
		$store     = self::memory_store( self::branch_evidence() );
		$package   = self::package();
		$checked_t = gmmktime( 12, 0, 0, 12, 2, 2026 );
		self::assertIsInt( $checked_t );

		$store->record(
			'plugin',
			$package,
			'profile-a',
			self::payload(
				7,
				$checked_t,
				'v1.4.0',
				'1.4.0',
				array(
					'warnings' => array(
						array(
							'key'     => 'ignored_warning',
							'label'   => 'Should never persist',
							'state'   => 'is-warning',
							'message' => 'Warnings never appear in switch panel.',
						),
					),
				)
			)
		);

		$found = $store->find( 'plugin', $package, 'profile-a' );
		self::assertNotNull( $found );
		self::assertSame( $checked_t, $found['checked_at'] );
		self::assertSame( 'stable', $found['channel'] );
		self::assertSame( 'v1.4.0', $found['release_tag'] );
		self::assertSame( '1.4.0', $found['release_version'] );
		self::assertSame( 7, $found['passed_count'] );
		self::assertSame( 8, $found['total_count'] );
		self::assertFalse( $found['is_ready'] );
		self::assertCount( 8, $found['gates'] );
		self::assertSame( 'is-pending', $found['gates'][7]['state'] );
		self::assertSame( 'Checked once version header matches.', $found['gates'][7]['message'] );
		self::assertArrayNotHasKey( 'rejections', $found );
		self::assertArrayNotHasKey( 'warnings', $found );
	}

	public function test_record_persists_ordered_rejections_and_reads_legacy_records_without_rejections(): void {
		$store   = self::memory_store( self::branch_evidence() );
		$package = self::package();

		$store->record(
			'plugin',
			$package,
			null,
			self::payload(
				5,
				release_tag: 'v1.4.0',
				extra: array(
					'rejections' => array(
						'package_update_uri_invalid',
						'release_version_mismatch',
						'package_update_uri_invalid',
						'Bad Reason!',
						'archive_php_requirement_incompatible',
					),
				)
			)
		);

		$found = $store->find( 'plugin', $package, null );
		self::assertNotNull( $found );
		self::assertSame(
			array( 'package_update_uri_invalid', 'release_version_mismatch', 'archive_php_requirement_incompatible' ),
			$found['rejections'] ?? null
		);

		// Legacy stored record without a `rejections` key reads back cleanly without one.
		$legacy = SwitchToReleasesCheckStore::normalize_record( self::payload( 4 ) );
		self::assertNotNull( $legacy );
		self::assertArrayNotHasKey( 'rejections', $legacy );
	}

	public function test_kept_result_is_invalidated_when_repository_subdirectory_credential_source_or_generation_changes(): void {
		$branch_evidence = self::branch_evidence();
		$store           = self::memory_store( $branch_evidence );
		$package         = self::package();

		$store->record( 'plugin', $package, 'profile-a', self::payload( 8, release_tag: 'v1.0.0', release_version: '1.0.0' ) );
		self::assertNotNull( $store->find( 'plugin', $package, 'profile-a' ) );

		foreach ( array(
			'credential profile'     => array( $package, 'profile-b' ),
			'repository locator'     => array( self::package( locator: 'owner/renamed' ), 'profile-a' ),
			'provider repository id' => array( self::package( repo_id: '99' ), 'profile-a' ),
			'subdirectory'           => array( self::package( subdirectory: 'packages/sub' ), 'profile-a' ),
			'package source'         => array( self::package( source: PackageSource::RELEASE_ASSET ), 'profile-a' ),
		) as $label => [$candidate, $profile] ) {
			self::assertNull( $store->find( 'plugin', $candidate, $profile ), $label );
		}

		// Credential mutation bumped via RepositoryBranchCheckEvidenceStore invalidates automatically.
		$branch_evidence->bump_profile_generation( 'gh', 'profile-a' );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ), 'profile generation' );
	}

	public function test_find_reads_option_once_and_record_skips_stale_pre_remote_context(): void {
		$branch_evidence = self::branch_evidence();
		$state           = null;
		$store           = self::memory_store( $branch_evidence, $state );
		$package         = self::package();

		$context = $store->capture_context( 'plugin', $package, 'profile-a' );
		self::assertNotNull( $context );
		$store->record( 'plugin', $package, 'profile-a', self::payload( 8, release_tag: 'v1.0.0', release_version: '1.0.0' ), $context );

		$state['reads'] = 0;
		self::assertNotNull( $store->find( 'plugin', $package, 'profile-a' ) );
		self::assertSame( 1, $state['reads'], 'find() must read the option only once.' );

		// Capture context, then rotate credentials before saving: stale write must be skipped.
		$stale_context = $store->capture_context( 'plugin', $package, 'profile-a' );
		self::assertNotNull( $stale_context );
		$branch_evidence->bump_profile_generation( 'gh', 'profile-a' );
		$state['writes'] = 0;
		$store->record( 'plugin', $package, 'profile-a', self::payload( 8, 1796212805, 'v1.1.0', '1.1.0' ), $stale_context );
		self::assertSame( 0, $state['writes'], 'Stale context must not write to the store.' );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
	}

	public function test_record_rejects_non_branch_packages_and_invalid_gate_lists(): void {
		$store      = self::memory_store();
		$non_branch = self::assert_throws(
			InvalidArgumentException::class,
			static fn () => $store->record( 'plugin', self::package( source: PackageSource::RELEASE_ASSET ), null, self::payload() ),
			'Non-branch package cannot store switch-to-releases checks.'
		);
		self::assertStringContainsString( 'Branch packages', $non_branch->getMessage() );

		$incomplete = self::assert_throws(
			InvalidArgumentException::class,
			static fn () => $store->record(
				'plugin',
				self::package(),
				null,
				self::payload( extra: array( 'gates' => array_slice( self::sample_gates( 8 ), 0, 5 ) ) )
			),
			'Incomplete gate list must be rejected.'
		);
		self::assertStringContainsString( 'invalid', $incomplete->getMessage() );
	}

	public function test_clear_and_bounded_eviction_limit_records_to_two_hundred(): void {
		$state = null;
		$store = self::memory_store( null, $state );
		$first = self::package( locator: 'owner/pkg-0', repo_id: '0', identifier: 'pkg-0/pkg-0.php' );
		$store->record( 'plugin', $first, null, self::payload() );
		$store->clear( 'plugin', $first );
		self::assertNull( $store->find( 'plugin', $first, null ) );

		for ( $i = 0; $i < 205; ++$i ) {
			$pkg = self::package(
				locator: 'owner/pkg-' . $i,
				repo_id: (string) $i,
				identifier: 'pkg-' . $i . '/pkg-' . $i . '.php',
				token: sprintf( 'gh:%d:11111111-1111-4111-8111-%012d', $i, $i )
			);
			$store->record( 'plugin', $pkg, null, self::payload( 8, 1796212800 + $i ) );
		}
		self::assertIsArray( $state['records']['records'] ?? null );
		self::assertCount( 200, $state['records']['records'] );
	}

	public function test_format_closed_summary_uses_wp_date_and_site_date_format(): void {
		$ts = gmmktime( 12, 0, 0, 12, 2, 2026 );
		self::assertIsInt( $ts );
		$record = SwitchToReleasesCheckStore::normalize_record( self::payload( 7, $ts, 'v1.4.0' ) );
		self::assertNotNull( $record );
		self::assertSame( '7 of 8 ready · checked 2026-12-02', ReleaseManagementDisplay::format_closed_summary( $record ) );
		self::assertSame( 'Checked release v1.4.0', ReleaseManagementDisplay::format_release_line( $record ) );
	}

	public function test_native_cas_persists_without_advisory_locks_and_retries_contention(): void {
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
			$store           = new class( $database ) extends SwitchToReleasesCheckStore {
				public function __construct( private readonly object $database ) {
					parent::__construct();
				}

				protected function read_option(): mixed {
					$raw = property_exists( $this->database, 'stored' ) ? $this->database->stored : null;
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Decodes only this fixture-owned stored snapshot.
					return is_string( $raw ) ? unserialize( $raw, array( 'allowed_classes' => false ) ) : null;
				}
			};
			$package         = self::package();
			$payload         = self::payload();

			$store->record( 'plugin', $package, null, $payload );
			self::assertNotNull( $store->find( 'plugin', $package, null ) );
			$store->clear( 'plugin', $package );
			self::assertNull( $store->find( 'plugin', $package, null ) );
			self::assertStringContainsString( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $database->queries[0] );
			self::assertStringContainsString( "UPDATE %i SET option_value = %s, autoload = 'no' WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)", $database->queries[1] );
			foreach ( $database->queries as $sql ) {
				self::assertStringNotContainsString( 'GET_LOCK', $sql );
				self::assertStringNotContainsString( 'RELEASE_LOCK', $sql );
			}

			$database->fail_writes = true;
			self::assert_throws(
				RuntimeException::class,
				static fn () => $store->record( 'plugin', $package, null, $payload ),
				'Exhausted CAS failure must throw.',
				'Booster could not save switch-to-releases check evidence.'
			);
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore isolated test database double.
			$GLOBALS['wpdb'] = $original;
		}
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private static function payload(
		int $passed = 8,
		int $checked_at = 1796212800,
		string $release_tag = '',
		string $release_version = '',
		array $extra = array()
	): array {
		$payload = array(
			'checked_at' => $checked_at,
			'channel'    => 'stable',
			'gates'      => self::sample_gates( $passed ),
		);
		if ( '' !== $release_tag ) {
			$payload['release_tag'] = $release_tag;
		}
		if ( '' !== $release_version ) {
			$payload['release_version'] = $release_version;
		}

		return array_merge( $payload, $extra );
	}

	/** @return list<array{key:string,label:string,state:'is-ok'|'is-warning'|'is-error'|'is-pending'|'is-neutral',passed:bool,message:string,fix_url:?string,fix_label:?string}> */
	private static function sample_gates( int $passed ): array {
		$gates = array();
		foreach ( SwitchToReleasesCheckStore::GATE_KEYS as $index => $key ) {
			$ok      = $index < $passed;
			$gates[] = array(
				'key'       => $key,
				'label'     => ucfirst( str_replace( '_', ' ', $key ) ),
				'state'     => $ok ? 'is-ok' : 'is-pending',
				'passed'    => $ok,
				'message'   => $ok ? 'Passed.' : 'Checked once version header matches.',
				'fix_url'   => null,
				'fix_label' => null,
			);
		}

		return $gates;
	}

	private static function branch_evidence(): RepositoryBranchCheckEvidenceStore {
		return new class() extends RepositoryBranchCheckEvidenceStore {
			/** @var array<string, mixed> */
			private array $records = array();

			/** @return array<array-key, mixed> */
			protected function read_option(): array {
				return $this->records;
			}

			protected function write_option( mixed $expected, array $records ): bool {
				if ( $expected !== $this->records ) {
					return false;
				}
				$this->records = $records;
				return true;
			}
		};
	}

	/**
	 * @param array{records: array<string, mixed>, reads: int, writes: int}|null $state
	 * @param-out array{records: array<string, mixed>, reads: int, writes: int} $state
	 */
	private static function memory_store(
		?RepositoryBranchCheckEvidenceStore $branch_evidence = null,
		?array &$state = null
	): SwitchToReleasesCheckStore {
		$state = array(
			'records' => array(),
			'reads'   => 0,
			'writes'  => 0,
		);

		return new class( $branch_evidence, $state ) extends SwitchToReleasesCheckStore {
			/** @var array{records: array<string, mixed>, reads: int, writes: int} */
			private array $state;

			/** @param array{records: array<string, mixed>, reads: int, writes: int} $state */
			public function __construct( ?RepositoryBranchCheckEvidenceStore $branch_evidence, array &$state ) {
				parent::__construct( $branch_evidence );
				$this->state = &$state;
			}

			/** @return array<array-key, mixed> */
			protected function read_option(): array {
				++$this->state['reads'];
				return $this->state['records'];
			}

			protected function write_option( mixed $expected, array $records ): bool {
				++$this->state['writes'];
				if ( $expected !== $this->state['records'] ) {
					return false;
				}
				$this->state['records'] = $records;
				return true;
			}
		};
	}

	private static function package(
		string $locator = 'owner/example',
		string $repo_id = '42',
		string $subdirectory = '',
		PackageSource $source = PackageSource::BRANCH,
		string $identifier = 'example/example.php',
		string $token = 'gh:42:11111111-1111-4111-8111-111111111111'
	): AbstractPackage {
		$package = new class( $identifier ) extends AbstractPackage {
			public function __construct( private readonly string $identifier = '' ) {
			}

			public function get_identifier(): string {
				return $this->identifier;
			}

			protected function runtime_slug(): string {
				return 'example';
			}
		};
		$package->set_repository( new ManagedRepository( 'gh', $locator, $repo_id, 'main' ) );
		$package->set_subdirectory( $subdirectory );
		$package->set_source( $source, 3 );
		$package->set_adoption_token( $token );

		return $package;
	}
}
