<?php

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\Admin\ReleaseManagement\SwitchToReleasesCheckStore;
use RAN\Admin\RepositoryBranchCheckEvidenceStore;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RuntimeException;

require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';

final class SwitchToReleasesCheckStoreTest extends TestCase {

	public function test_record_and_find_preserve_eight_gates_unreached_states_and_strip_warnings(): void {
		$branch_evidence = new InMemoryBranchEvidenceForSwitchTest();
		$store           = new InMemorySwitchToReleasesCheckStore( $branch_evidence );
		$package         = new SwitchCheckTestPackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );

		$gates     = self::sample_gates( 7 );
		$checked_t = gmmktime( 12, 0, 0, 12, 2, 2026 );
		self::assertIsInt( $checked_t );

		$store->record(
			'plugin',
			$package,
			'profile-a',
			array(
				'checked_at'      => $checked_t,
				'channel'         => 'stable',
				'release_tag'     => 'v1.4.0',
				'release_version' => '1.4.0',
				'gates'           => $gates,
				'warnings'        => array(
					array(
						'key'     => 'ignored_warning',
						'label'   => 'Should never persist',
						'state'   => 'is-warning',
						'message' => 'Warnings never appear in switch panel.',
					),
				),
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
		self::assertArrayNotHasKey( 'warnings', $found );
	}

	public function test_kept_result_is_invalidated_when_repository_subdirectory_credential_source_or_generation_changes(): void {
		$branch_evidence = new InMemoryBranchEvidenceForSwitchTest();
		$store           = new InMemorySwitchToReleasesCheckStore( $branch_evidence );
		$package         = new SwitchCheckTestPackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ), '' );

		$store->record(
			'plugin',
			$package,
			'profile-a',
			array(
				'checked_at'      => 1796212800,
				'channel'         => 'stable',
				'release_tag'     => 'v1.0.0',
				'release_version' => '1.0.0',
				'gates'           => self::sample_gates( 8 ),
			)
		);
		self::assertNotNull( $store->find( 'plugin', $package, 'profile-a' ) );

		// Different credential profile invalidates.
		self::assertNull( $store->find( 'plugin', $package, 'profile-b' ) );

		// Different repository locator invalidates.
		$renamed = new SwitchCheckTestPackage( new ManagedRepository( 'gh', 'owner/renamed', '42', 'main' ), '' );
		self::assertNull( $store->find( 'plugin', $renamed, 'profile-a' ) );

		// Different provider repository ID invalidates.
		$replaced_repo = new SwitchCheckTestPackage( new ManagedRepository( 'gh', 'owner/example', '99', 'main' ), '' );
		self::assertNull( $store->find( 'plugin', $replaced_repo, 'profile-a' ) );

		// Subdirectory change invalidates.
		$nested = new SwitchCheckTestPackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ), 'packages/sub' );
		self::assertNull( $store->find( 'plugin', $nested, 'profile-a' ) );

		// Source change (branch -> release_asset) invalidates.
		$release_pkg = new SwitchCheckTestPackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ), '', PackageSource::RELEASE_ASSET );
		self::assertNull( $store->find( 'plugin', $release_pkg, 'profile-a' ) );

		// Credential mutation bumped via RepositoryBranchCheckEvidenceStore invalidates automatically.
		$branch_evidence->bump_profile_generation( 'gh', 'profile-a' );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
	}

	public function test_find_reads_option_once_and_record_skips_stale_pre_remote_context(): void {
		$branch_evidence = new InMemoryBranchEvidenceForSwitchTest();
		$store           = new InMemorySwitchToReleasesCheckStore( $branch_evidence );
		$package         = new SwitchCheckTestPackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ), '' );

		$context = $store->capture_context( 'plugin', $package, 'profile-a' );
		self::assertNotNull( $context );

		$store->record(
			'plugin',
			$package,
			'profile-a',
			array(
				'checked_at'      => 1796212800,
				'channel'         => 'stable',
				'release_tag'     => 'v1.0.0',
				'release_version' => '1.0.0',
				'gates'           => self::sample_gates( 8 ),
			),
			$context
		);

		$store->read_option_calls = 0;
		$found                    = $store->find( 'plugin', $package, 'profile-a' );
		self::assertNotNull( $found );
		self::assertSame( 1, $store->read_option_calls, 'find() must read the option only once.' );

		// Capture context, then rotate credentials before saving: stale write must be skipped.
		$stale_context = $store->capture_context( 'plugin', $package, 'profile-a' );
		self::assertNotNull( $stale_context );
		$branch_evidence->bump_profile_generation( 'gh', 'profile-a' );
		$store->write_option_calls = 0;
		$store->record(
			'plugin',
			$package,
			'profile-a',
			array(
				'checked_at'      => 1796212805,
				'channel'         => 'stable',
				'release_tag'     => 'v1.1.0',
				'release_version' => '1.1.0',
				'gates'           => self::sample_gates( 8 ),
			),
			$stale_context
		);
		self::assertSame( 0, $store->write_option_calls, 'Stale context must not write to the store.' );
		self::assertNull( $store->find( 'plugin', $package, 'profile-a' ) );
	}

	public function test_record_rejects_non_branch_packages_and_invalid_gate_lists(): void {
		$store       = new InMemorySwitchToReleasesCheckStore();
		$release_pkg = new SwitchCheckTestPackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ), '', PackageSource::RELEASE_ASSET );
		try {
			$store->record(
				'plugin',
				$release_pkg,
				null,
				array(
					'checked_at' => 1796212800,
					'channel'    => 'stable',
					'gates'      => self::sample_gates( 8 ),
				)
			);
			self::fail( 'Non-branch package cannot store switch-to-releases checks.' );
		} catch ( InvalidArgumentException $failure ) {
			self::assertStringContainsString( 'Branch packages', $failure->getMessage() );
		}

		$branch_pkg = new SwitchCheckTestPackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
		try {
			$store->record(
				'plugin',
				$branch_pkg,
				null,
				array(
					'checked_at' => 1796212800,
					'channel'    => 'stable',
					'gates'      => array_slice( self::sample_gates( 8 ), 0, 5 ),
				)
			);
			self::fail( 'Incomplete gate list must be rejected.' );
		} catch ( InvalidArgumentException $failure ) {
			self::assertStringContainsString( 'invalid', $failure->getMessage() );
		}
	}

	public function test_clear_and_bounded_eviction_limit_records_to_two_hundred(): void {
		$store = new InMemorySwitchToReleasesCheckStore();
		$first = new SwitchCheckTestPackage( new ManagedRepository( 'gh', 'owner/pkg-0', '0', 'main' ), '', PackageSource::BRANCH, 'pkg-0/pkg-0.php' );
		$store->record(
			'plugin',
			$first,
			null,
			array(
				'checked_at' => 1796212800,
				'channel'    => 'stable',
				'gates'      => self::sample_gates( 8 ),
			)
		);
		$store->clear( 'plugin', $first );
		self::assertNull( $store->find( 'plugin', $first, null ) );

		for ( $i = 0; $i < 205; ++$i ) {
			$pkg = new SwitchCheckTestPackage(
				new ManagedRepository( 'gh', 'owner/pkg-' . $i, (string) $i, 'main' ),
				'',
				PackageSource::BRANCH,
				'pkg-' . $i . '/pkg-' . $i . '.php',
				sprintf( 'gh:%d:11111111-1111-4111-8111-%012d', $i, $i )
			);
			$store->record(
				'plugin',
				$pkg,
				null,
				array(
					'checked_at' => 1796212800 + $i,
					'channel'    => 'stable',
					'gates'      => self::sample_gates( 8 ),
				)
			);
		}
		self::assertCount( 200, $store->records['records'] );
	}

	public function test_format_closed_summary_uses_wp_date_and_site_date_format(): void {
		$ts = gmmktime( 12, 0, 0, 12, 2, 2026 );
		self::assertIsInt( $ts );
		$record = SwitchToReleasesCheckStore::normalize_record(
			array(
				'checked_at'  => $ts,
				'channel'     => 'stable',
				'release_tag' => 'v1.4.0',
				'gates'       => self::sample_gates( 7 ),
			)
		);
		self::assertNotNull( $record );
		self::assertSame( '7 of 8 ready · checked 2026-12-02', SwitchToReleasesCheckStore::format_closed_summary( $record ) );
		self::assertSame( 'Checked release v1.4.0', SwitchToReleasesCheckStore::format_release_line( $record ) );
	}

	public function test_native_advisory_lock_rejects_sql_failures_and_always_releases(): void {
		$original = $GLOBALS['wpdb'] ?? null;
		try {
			$database = new class() {
				public string $options    = 'wp_options';
				public string $last_error = '';
				/** @var list<array{string, string}> */
				public array $queries      = array();
				public mixed $result       = '1';
				public bool $release_fails = false;
				/** @return array{string, string} */
				public function prepare( string $query, string $name ): array {
					return array( $query, $name );
				}
				/** @param array{string, string} $query */
				public function get_var( array $query ): mixed {
					$this->queries[] = $query;
					return $this->release_fails && str_contains( $query[0], 'RELEASE_LOCK' ) ? null : $this->result;
				}
			};
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test database double.
			$GLOBALS['wpdb'] = $database;
			$store           = new NativeSwitchCheckOptionStore();
			$package         = new SwitchCheckTestPackage( new ManagedRepository( 'gh', 'owner/example', '42', 'main' ) );
			$payload         = array(
				'checked_at' => 1796212800,
				'channel'    => 'stable',
				'gates'      => self::sample_gates( 8 ),
			);
			$store->record( 'plugin', $package, null, $payload );
			self::assertCount( 1, $store->records['records'] );
			self::assertSame( 'SELECT GET_LOCK(%s, 5)', $database->queries[0][0] );
			self::assertSame( 'SELECT RELEASE_LOCK(%s)', $database->queries[1][0] );
			self::assertSame( $database->queries[0][1], $database->queries[1][1] );

			$database->result = '0';
			try {
				$store->clear( 'plugin', $package );
				self::fail( 'Lock acquisition failure must throw.' );
			} catch ( RuntimeException $failure ) {
				self::assertSame( 'Booster could not coordinate switch-to-releases check evidence.', $failure->getMessage() );
			}
			self::assertCount( 1, $store->records['records'] );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore isolated test database double.
			$GLOBALS['wpdb'] = $original;
		}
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
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Local fixtures keep the cache contract self-contained.
final class InMemoryBranchEvidenceForSwitchTest extends RepositoryBranchCheckEvidenceStore {
	/** @var array<string, mixed> */
	public array $records = array();

	protected function read_option(): array {
		return $this->records;
	}

	protected function write_option( array $records ): bool {
		$this->records = $records;
		return true;
	}

	protected function acquire_mutation_lock(): bool {
		return true;
	}

	protected function release_mutation_lock(): bool {
		return true;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Local fixtures keep the cache contract self-contained.
final class InMemorySwitchToReleasesCheckStore extends SwitchToReleasesCheckStore {
	/** @var array<string, mixed> */
	public array $records          = array();
	public int $read_option_calls  = 0;
	public int $write_option_calls = 0;

	protected function read_option(): array {
		++$this->read_option_calls;
		return $this->records;
	}

	protected function write_option( array $records ): bool {
		++$this->write_option_calls;
		$this->records = $records;
		return true;
	}

	protected function acquire_mutation_lock(): bool {
		return true;
	}

	protected function release_mutation_lock(): bool {
		return true;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Explicit option seam retains the real structural database lock methods.
final class NativeSwitchCheckOptionStore extends SwitchToReleasesCheckStore {
	/** @var array<string, mixed> */
	public array $records = array();

	protected function read_option(): array {
		return $this->records;
	}

	protected function write_option( array $records ): bool {
		$this->records = $records;
		return true;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Local fixtures keep the cache contract self-contained.
final class SwitchCheckTestPackage extends AbstractPackage {
	public function __construct(
		?ManagedRepository $repository = null,
		string $subdirectory = '',
		PackageSource $source = PackageSource::BRANCH,
		private string $identifier = 'example/example.php',
		string $token = 'gh:42:11111111-1111-4111-8111-111111111111'
	) {
		TestCase::assertNotNull( $repository );
		$this->repository = $repository;
		$this->set_subdirectory( $subdirectory );
		$this->set_source( $source, 3 );
		$this->set_adoption_token( $token );
	}

	public function get_identifier(): mixed {
		return $this->identifier;
	}

	protected function runtime_slug(): string {
		return 'example';
	}
}
