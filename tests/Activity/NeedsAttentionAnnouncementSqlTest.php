<?php
/**
 * SQLite-backed SQL proof that same-second needs-attention revisions announce once.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Activity;

use PDO;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Tests\Support\InMemoryWpdb;

require_once __DIR__ . '/ActivityWordPressFunctions.php';
require_once __DIR__ . '/ActivityConnection.php';

final class NeedsAttentionAnnouncementSqlTest extends TestCase {
	public function test_a_same_second_revision_of_a_needs_attention_row_is_announced_once(): void {
		if ( ! extension_loaded( 'pdo_sqlite' ) ) {
			self::markTestSkipped( 'SQLite is required for the needs-attention SQL proof.' );
		}
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$database                                = new PDO( 'sqlite::memory:' );
		$database->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$database->exec( 'CREATE TABLE activity (id INTEGER PRIMARY KEY, correlation TEXT, operation TEXT, provider TEXT, subject_type TEXT, subject_identity TEXT, status TEXT, stage TEXT, reason TEXT, message TEXT, actor INTEGER, started_at TEXT, completed_at TEXT, facts TEXT, provenance TEXT, deployment_attempt_id INTEGER, deployment_state TEXT, deployment_resolved_at TEXT)' );
		$correlation = str_repeat( 'a', 32 );
		$database->exec( "INSERT INTO activity VALUES (1, '$correlation', 'install', 'gh', 'plugin', 'example/example.php', 'incomplete', 'deployment.mutating', '', '', 7, '2026-12-03 10:00:00', NULL, '[]', 'core', NULL, NULL, NULL)" );

		// SQLite runs the store's own reads and writes; only MySQL's catalog checks are answered here, as InnoDB with Booster's schema.
		$connection                     = InMemoryWpdb::from_pdo( $database );
		$sqlite_get_results             = $connection->handle_get_results;
		$connection->handle_get_row     = static fn ( string $query ): ?object => 1 === preg_match( "/^SHOW TABLE STATUS WHERE Name = '([^']+)'$/", $query, $match )
			? (object) array(
				'Name'   => $match[1],
				'Engine' => 'InnoDB',
			)
			: null;
		$connection->handle_get_results = static function ( string $query, string $output ) use ( $sqlite_get_results ): mixed {
			if ( str_starts_with( $query, 'SHOW COLUMNS ' ) ) {
				return array_map( static fn ( array $row ): object => (object) $row, ActivityConnection::default_columns() );
			}
			if ( str_starts_with( $query, 'SHOW INDEX ' ) ) {
				return array_map( static fn ( array $row ): object => (object) $row, ActivityConnection::default_indexes() );
			}
			return null === $sqlite_get_results ? array() : $sqlite_get_results( $query, $output );
		};
		$connection->handle_insert      = static function (): never {
			throw new \LogicException( 'The needs-attention proof does not insert through this adapter.' );
		};

		$store = new ActivityStore( $connection, 'activity' );
		$heard = new \ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $heard ): void {
			$heard->append( array( $record['correlation'], $record['status'], $record['reason'], $record['completed_at'] ) );
		};
		$facts = array(
			'deployment_outcome' => 'interrupted',
			'deployment_state'   => 'needs_attention',
		);
		// Both writes fall in one second of the completion clock, as a same-second retry does.
		while ( (int) ( microtime( true ) * 1000 ) % 1000 > 500 ) {
			usleep( 10000 );
		}
		try {
			self::assertTrue( $store->progress_by_correlation( $correlation, 'deployment.needs_attention', 'The first diagnosis.', $facts ) );
			$store->settle_transaction( true );
			self::assertTrue( $store->progress_by_correlation( $correlation, 'deployment.needs_attention', 'A revised diagnosis.', $facts ) );
			$store->settle_transaction( true );
		} finally {
			unset( $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_fired'] );
		}

		$stored = $database->query( 'SELECT message, completed_at, deployment_state FROM activity WHERE id = 1' );
		self::assertNotFalse( $stored );
		$row = $stored->fetch( PDO::FETCH_ASSOC );
		self::assertIsArray( $row );
		// The revision is stored on the one row, which keeps its first completion time and is announced once.
		self::assertSame( 'A revised diagnosis.', $row['message'] );
		self::assertSame( 'needs_attention', $row['deployment_state'] );
		self::assertSame( array( array( $correlation, 'needs_attention', 'interrupted', $row['completed_at'] ) ), $heard->getArrayCopy() );
	}
}
