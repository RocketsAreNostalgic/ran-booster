<?php
/**
 * Unit tests for passive repository support-snapshot reads.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Storage;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RANBoosterTestCase;
use wpdb;

require_once __DIR__ . '/StorageTestEnvironment.php';

/** Verifies passive support-snapshot query bounds, column allowlisting, and fail-closed read handling. */
final class SupportSnapshotTest extends RANBoosterTestCase {

	private wpdb $connection;

	#[Before]
	protected function set_up(): void {
		$this->tear_down();
		$this->connection = StorageTestWpdb::create();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Focused passive-reader database fixture.
		$GLOBALS['wpdb'] = $this->connection;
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

	public function test_passive_window_excludes_sensitive_columns_without_hydration(): void {
		$this->connection->forced_results = array_fill(
			0,
			101,
			(object) array(
				'package'               => str_repeat( 'p', 300 ),
				'repository'            => 'private/repository',
				'branch'                => 'private-branch',
				'package_type'          => '1',
				'provider'              => 'gh',
				'deployment_policy'     => 'disabled',
				'source'                => 'branch',
				'private'               => '1',
				'has_subdirectory'      => '1',
				'subdirectory'          => 'packages/private-monorepo-dir',
				'credential_id'         => 'private credential',
				'release_configuration' => 'private config',
				'adoption_token'        => 'private adoption',
			)
		);
		$snapshot                         = ( new PluginRepository( $this->passive_database() ) )->support_snapshot();
		self::assertTrue( $snapshot['available'] );
		self::assertTrue( $snapshot['truncated'] );
		self::assertCount( 100, $snapshot['records'] );
		self::assertSame( str_repeat( 'p', 255 ), $snapshot['records'][0]['package'] );
		self::assertSame( array( 'package', 'repository', 'branch', 'package_type', 'provider', 'deployment_policy', 'source', 'private', 'has_subdirectory' ), array_keys( $snapshot['records'][0] ) );
		self::assertSame( '1', $snapshot['records'][0]['has_subdirectory'] );
		self::assertArrayNotHasKey( 'subdirectory', $snapshot['records'][0] );
		$query = $this->connection->read_queries[0];
		self::assertStringContainsString( 'LEFT(repository,512) AS repository', $query );
		self::assertStringContainsString( 'AS has_subdirectory', $query );
		self::assertStringEndsWith( 'WHERE package_type = 1 ORDER BY id LIMIT 101', $query );
		foreach ( array( '*', 'credential_id', 'release_configuration', 'adoption_token', 'provider_repository_id' ) as $excluded ) {
			self::assertStringNotContainsString( $excluded, $query );
		}
		self::assertSame( array(), $this->connection->queries );
		self::assertSame( array(), $this->connection->inserts );
		self::assertSame( array(), $this->connection->updates );
		self::assertSame( array(), $this->connection->schemas );
	}

	public function test_shared_detail_budget_includes_zero_and_honest_empty_state(): void {
		$themes                           = new ThemeRepository( $this->passive_database() );
		$this->connection->forced_results = array(
			(object) array(
				'package'      => 'one',
				'package_type' => '2',
			),
		);
		$snapshot                         = $themes->support_snapshot( 0 );
		self::assertTrue( $snapshot['available'] );
		self::assertTrue( $snapshot['truncated'] );
		self::assertSame( array(), $snapshot['records'] );
		self::assertStringEndsWith( 'WHERE package_type = 2 ORDER BY id LIMIT 1', $this->connection->read_queries[0] );

		$this->connection->forced_results = array();
		self::assertSame(
			array(
				'available' => true,
				'records'   => array(),
				'truncated' => false,
			),
			$themes->support_snapshot( 23 )
		);
		self::assertStringEndsWith( 'LIMIT 24', $this->connection->read_queries[1] );
	}

	public function test_unknown_schema_and_invalid_limits_never_query_or_prepare_schema(): void {
		$repository = new PluginRepository( $this->passive_database( false ) );
		foreach ( array( -1, 0, 100, 101 ) as $limit ) {
			self::assertFalse( $repository->support_snapshot( $limit )['available'] );
		}
		self::assertSame( array(), $this->connection->read_queries );
		self::assertSame( array(), $this->connection->queries );
	}

	public function test_failed_and_malformed_reads_are_unavailable_instead_of_empty(): void {
		$repository                     = new PluginRepository( $this->passive_database() );
		$this->connection->read_failure = true;
		self::assertFalse( $repository->support_snapshot()['available'] );

		$this->connection->read_failure   = false;
		$this->connection->last_error     = '';
		$this->connection->forced_results = array( (object) array( 'package' => array( 'malformed' ) ) );
		self::assertFalse( $repository->support_snapshot()['available'] );
	}

	private function passive_database( bool $ready = true ): Database {
		return new class( $ready ) extends Database {
			public function __construct( private readonly bool $ready ) {
			}

			public function is_ready(): bool {
				return $this->ready;
			}

			public function require_ready(): void {
				throw new \RuntimeException( 'A passive read must not prepare schema.' );
			}
		};
	}
}
