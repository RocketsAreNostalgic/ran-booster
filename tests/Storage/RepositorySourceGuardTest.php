<?php
/**
 * Unit tests for RepositorySourceGuard source-shape admission and storage failure boundaries.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Storage;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\PackageSource;
use RAN\Storage\Database;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\RepositorySourceGuard;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\RepositorySourceGuardDatabase;

require_once __DIR__ . '/StorageTestEnvironment.php';

final class RepositorySourceGuardTest extends TestCase {
	use AssertsExceptions;

	/** @param list<object> $rows */
	#[DataProvider( 'truth_matrix' )]
	public function test_assess_rows_enforces_the_exact_repository_source_shape( array $rows, PackageSource $proposed, bool $allowed, string $code, int $release_count ): void {
		$result = RepositorySourceGuard::assess_rows( $rows, 'gh', 'R_1', 1, 'self/self.php', $proposed );

		self::assertSame( $allowed, $result['allowed'] );
		self::assertSame( $code, $result['code'] );
		self::assertSame( $release_count, $result['release_count'] );
	}

	/** @return iterable<string, array{list<object>, PackageSource, bool, string, int}> */
	public static function truth_matrix(): iterable {
		yield 'empty branch admission' => array( array(), PackageSource::BRANCH, true, 'allowed', 0 );
		yield 'empty release admission' => array( array(), PackageSource::RELEASE_ASSET, true, 'allowed', 0 );
		yield 'shared branches remain branches' => array( array( self::source_row( '1', 'self/self.php' ), self::source_row( 2, 'theme' ) ), PackageSource::BRANCH, true, 'allowed', 0 );
		yield 'sole root branch may become release' => array( array( self::source_row( 1, 'self/self.php' ) ), PackageSource::RELEASE_ASSET, true, 'allowed', 0 );
		yield 'release rejects companion branch' => array( array( self::source_row( 1, 'self/self.php' ), self::source_row( 2, 'theme' ) ), PackageSource::RELEASE_ASSET, false, 'repository_source_conflict', 0 );
		yield 'new branch rejects release' => array( array( self::source_row( 2, 'theme', 'release_asset' ) ), PackageSource::BRANCH, false, 'repository_release_owner_exists', 1 );
		yield 'legacy branch self edit progresses' => array( array( self::source_row( 1, 'self/self.php' ), self::source_row( 2, 'theme', 'release_asset' ) ), PackageSource::BRANCH, true, 'allowed', 1 );
		yield 'legacy release return progresses' => array( array( self::source_row( 1, 'self/self.php', 'release_asset' ), self::source_row( 2, 'theme', 'release_asset' ) ), PackageSource::BRANCH, true, 'allowed', 2 );
		yield 'new branch remains blocked in multi release legacy' => array( array( self::source_row( 1, 'other/other.php', 'release_asset' ), self::source_row( 2, 'theme', 'release_asset' ) ), PackageSource::BRANCH, false, 'repository_release_owner_exists', 2 );
		yield 'unknown row fails closed' => array( array( self::source_row( 1, 'self/self.php', 'unknown' ) ), PackageSource::BRANCH, false, 'repository_source_unavailable', 0 );
	}

	public function test_assert_allowed_explains_shared_branch_conflict_without_inventing_release_owner(): void {
		$guard   = $this->guard( array( self::source_row( 1, 'self/self.php' ), self::source_row( 2, 'theme' ) ) );
		$failure = self::assert_throws(
			PackageStorageFailure::class,
			static fn () => $guard->assert_allowed( 'gh', 'R_1', 1, 'self/self.php', PackageSource::RELEASE_ASSET ),
			'A shared Branch repository must reject Release source.'
		);

		self::assertSame( 'ran_booster_repository_source_conflict', $failure->get_diagnostic_id() );
		self::assertSame( 'This repository is shared by managed packages. Releases require a repository used by only one managed package. Review the repository’s package settings before changing source.', $failure->getMessage() );
		self::assertStringNotContainsString( 'already supplies releases to', $failure->getMessage() );
	}

	public function test_assert_allowed_rejects_invalid_arguments_as_invalid_provider_identity(): void {
		$guard   = $this->guard();
		$failure = self::assert_throws(
			PackageStorageFailure::class,
			static fn () => $guard->assert_allowed( '', 'R_1', 1, 'self/self.php', PackageSource::RELEASE_ASSET ),
			'Expected invalid provider identity to throw storage invalid identity.'
		);

		self::assertSame( 'ran_booster_storage_invalid_provider_identity', $failure->get_diagnostic_id() );
	}

	public function test_unavailable_structural_connection_fails_closed_after_lifecycle_readiness(): void {
		$previous_database = $GLOBALS['wpdb'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolate the absent WordPress connection; the original global is restored in finally.
		$GLOBALS['wpdb'] = null;
		try {
			foreach ( array(
				null,
				new \stdClass(),
				new class() {
					public function prepare(): never {
						throw new \LogicException( 'Incomplete connections must not prepare a query.' );
					}
				},
				new class() {
					public function get_results(): never {
						throw new \LogicException( 'Incomplete connections must not read rows.' );
					}
				},
			) as $database ) {
				$lifecycle = $this->createMock( Database::class );
				$lifecycle->expects( self::exactly( 2 ) )->method( 'require_ready' );
				$guard  = new RepositorySourceGuard( $database, $lifecycle );
				$result = $guard->assess( 'gh', 'R_1', 1, 'self/self.php', PackageSource::BRANCH );
				self::assertFalse( $result['allowed'] );
				self::assertSame( 'repository_source_unavailable', $result['code'] );

				$failure = self::assert_throws(
					PackageStorageFailure::class,
					static fn () => $guard->assert_allowed( 'gh', 'R_1', 1, 'self/self.php', PackageSource::BRANCH ),
					'Unavailable connections must reject source admission.'
				);
				self::assertSame( 'ran_booster_storage_query_failed', $failure->get_diagnostic_id() );
			}
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the exact connection replaced by this missing-database regression.
			$GLOBALS['wpdb'] = $previous_database;
		}
	}

	public function test_assert_allowed_treats_database_read_failure_as_query_failure(): void {
		$guard   = $this->guard( array(), 'database down' );
		$failure = self::assert_throws(
			PackageStorageFailure::class,
			static fn () => $guard->assert_allowed( 'gh', 'R_1', 1, 'self/self.php', PackageSource::RELEASE_ASSET ),
			'Expected query failures to throw a storage query failure.'
		);

		self::assertSame( 'ran_booster_storage_query_failed', $failure->get_diagnostic_id() );
	}

	public function test_assert_allowed_treats_malformed_rows_as_query_failure(): void {
		$guard   = $this->guard( array( self::source_row( 1, 'self/self.php', 'not-a-source-shape' ) ) );
		$failure = self::assert_throws(
			PackageStorageFailure::class,
			static fn () => $guard->assert_allowed( 'gh', 'R_1', 1, 'self/self.php', PackageSource::RELEASE_ASSET ),
			'Expected malformed source rows to throw query failure.'
		);

		self::assertSame( 'ran_booster_storage_query_failed', $failure->get_diagnostic_id() );
	}

	public function test_assessment_queries_opaque_repository_ids_with_binary_comparison(): void {
		$database = new class() {
			public string $last_error = '';
			public int $reads         = 0;
			/** @var list<string> */
			public array $prepared_queries = array();
			/** @var list<list<mixed>> */
			public array $prepared_arguments = array();

			/** @return list<mixed> */
			public function prepare( string $query, mixed ...$arguments ): array {
				$this->prepared_queries[]   = $query;
				$this->prepared_arguments[] = array_values( $arguments );
				return array_values( $arguments );
			}

			/**
			 * @param list<mixed> $arguments
			 * @return list<object>
			 */
			public function get_results( array $arguments ): array {
				unset( $arguments );
				++$this->reads;
				return array();
			}
		};
		$guard    = new RepositorySourceGuard( $database, $this->createStub( Database::class ) );

		$guard->assess( 'gh', 'Repository_ID', 1, 'self/self.php', PackageSource::BRANCH );
		$guard->assess( 'gh', 'Repository_ID', 1, 'self/self.php', PackageSource::BRANCH, true );

		$base_sql           = 'SELECT package_type AS type, package, source, provider, provider_repository_id FROM %i WHERE provider = %s AND provider_repository_id = %s AND CAST(provider_repository_id AS BINARY) = CAST(%s AS BINARY)';
		$expected_arguments = array( ran_booster_table_name(), 'gh', 'Repository_ID', 'Repository_ID' );

		self::assertSame( array( $base_sql, $base_sql . ' FOR UPDATE' ), $database->prepared_queries );
		self::assertSame( array( $expected_arguments, $expected_arguments ), $database->prepared_arguments );
		self::assertSame( 2, $database->reads );
	}

	public function test_assessment_enforces_case_sensitive_repository_id_matching(): void {
		$row    = self::source_row( 2, 'other-theme', 'release_asset', 'gh', 'repository_id' );
		$result = $this->guard( array( $row ) )->assess( 'gh', 'Repository_ID', 1, 'self/self.php', PackageSource::RELEASE_ASSET );

		self::assertTrue( $result['allowed'] );
		self::assertSame( 'allowed', $result['code'] );
		self::assertSame( 0, $result['relationship_count'] );

		$case_insensitive_database = new class( $row ) {
			public string $last_error = '';

			public function __construct( private readonly object $row ) {}

			/** @return list<mixed> */
			public function prepare( string $query, mixed ...$arguments ): array {
				unset( $query );
				return array_values( $arguments );
			}

			/**
			 * @param list<mixed> $arguments
			 * @return list<object>
			 */
			public function get_results( array $arguments ): array {
				unset( $arguments );
				return array( $this->row );
			}
		};
		$mismatch                  = ( new RepositorySourceGuard( $case_insensitive_database, $this->createStub( Database::class ) ) )
			->assess( 'gh', 'Repository_ID', 1, 'self/self.php', PackageSource::BRANCH );

		self::assertFalse( $mismatch['allowed'] );
		self::assertSame( 'repository_source_unavailable', $mismatch['code'] );
	}

	public function test_conflict_projection_lists_other_packages_only_and_is_bounded(): void {
		$rows   = array(
			self::source_row( 1, 'self/self.php' ),
			self::source_row( 1, 'companion/companion.php' ),
			self::source_row( 2, 'companion-theme' ),
		);
		$result = RepositorySourceGuard::assess_rows( $rows, 'gh', 'R_1', 1, 'self/self.php', PackageSource::RELEASE_ASSET );

		self::assertSame( 3, $result['relationship_count'] );
		self::assertSame(
			array(
				array(
					'type'       => 1,
					'identifier' => 'companion/companion.php',
				),
				array(
					'type'       => 2,
					'identifier' => 'companion-theme',
				),
			),
			$result['other_packages']
		);
	}

	public function test_sources_conflict_enforces_single_release_exclusivity_without_synthetic_rows(): void {
		$cases = array(
			array( false, array() ),
			array( false, array( PackageSource::BRANCH ) ),
			array( false, array( PackageSource::BRANCH, PackageSource::BRANCH ) ),
			array( false, array( PackageSource::RELEASE_ASSET ) ),
			array( true, array( PackageSource::BRANCH, PackageSource::RELEASE_ASSET ) ),
			array( true, array( PackageSource::RELEASE_ASSET, PackageSource::BRANCH ) ),
			array( true, array( PackageSource::RELEASE_ASSET, PackageSource::RELEASE_ASSET ) ),
		);

		foreach ( $cases as $case ) {
			self::assertSame( $case[0], RepositorySourceGuard::sources_conflict( $case[1] ) );
		}
	}

	/** @return object{type: int|string, package: string, source: string, provider: string, provider_repository_id: string} */
	private static function source_row( int|string $type, string $package, string $source = 'branch', string $provider = 'gh', string $repository_id = 'R_1' ): object {
		return (object) array(
			'type'                   => $type,
			'package'                => $package,
			'source'                 => $source,
			'provider'               => $provider,
			'provider_repository_id' => $repository_id,
		);
	}

	/** @param list<object{type: int|string, package: string, source: string, provider: string, provider_repository_id: string}> $rows */
	private function guard( array $rows = array(), string $last_error = '' ): RepositorySourceGuard {
		$database             = new RepositorySourceGuardDatabase();
		$database->rows       = $rows;
		$database->last_error = $last_error;

		return new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
	}
}
