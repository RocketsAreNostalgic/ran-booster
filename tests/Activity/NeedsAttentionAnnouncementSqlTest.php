<?php

declare(strict_types=1);

namespace RAN\Tests\Activity;

use PDO;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Storage\DeploymentWriteConnection;

require_once __DIR__ . '/ActivityWordPressFunctions.php';

final class NeedsAttentionAnnouncementSqlTest extends TestCase {
	public function test_a_same_second_revision_of_a_needs_attention_row_is_announced_once(): void {
		if ( ! extension_loaded( 'pdo_sqlite' ) ) {
			self::markTestSkipped( 'SQLite is required for the needs-attention SQL proof.' );
		}
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => '1' );
		$connection                              = new NeedsAttentionSqlConnection();
		$connection->database->exec( 'CREATE TABLE activity (id INTEGER PRIMARY KEY, correlation TEXT, operation TEXT, provider TEXT, subject_type TEXT, subject_identity TEXT, status TEXT, stage TEXT, reason TEXT, message TEXT, actor INTEGER, started_at TEXT, completed_at TEXT, facts TEXT, provenance TEXT)' );
		$correlation = str_repeat( 'a', 32 );
		$connection->database->exec( "INSERT INTO activity VALUES (1, '$correlation', 'install', 'gh', 'plugin', 'example/example.php', 'incomplete', 'deployment.mutating', '', '', 7, '2026-12-03 10:00:00', NULL, '[]', 'core')" );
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

		$stored = $connection->database->query( 'SELECT message, completed_at FROM activity WHERE id = 1' );
		self::assertNotFalse( $stored );
		$row = $stored->fetch( PDO::FETCH_ASSOC );
		self::assertIsArray( $row );
		// The revision is stored on the one row, which keeps its first completion time and is announced once.
		self::assertSame( 'A revised diagnosis.', $row['message'] );
		self::assertSame( array( array( $correlation, 'needs_attention', 'interrupted', $row['completed_at'] ) ), $heard->getArrayCopy() );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- SQL adapter is private to the needs-attention proof.
final class NeedsAttentionSqlConnection implements DeploymentWriteConnection {
	public PDO $database;

	public function __construct() {
		$this->database = new PDO( 'sqlite::memory:' );
		$this->database->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
	}

	public function prepare( string $query, mixed ...$arguments ): mixed {
		foreach ( $arguments as $argument ) {
			$value = is_int( $argument ) ? (string) $argument : $this->database->quote( (string) $argument );
			$query = (string) preg_replace( '/%[sd]/', str_replace( array( '\\', '$' ), array( '\\\\', '\\$' ), $value ), $query, 1 );
		}
		return $query;
	}

	/** SQLite runs the store's own reads and writes; only MySQL's catalog checks are answered here, as InnoDB with Booster's indexes. */
	public function get_results( string $query ): mixed {
		if ( str_contains( $query, 'information_schema.TABLES' ) ) {
			return array( array( 'engine' => 'InnoDB' ) );
		}
		if ( str_contains( $query, 'information_schema.STATISTICS' ) ) {
			return array(
				array(
					'index_name' => 'PRIMARY',
					'non_unique' => 0,
					'columns'    => 'id',
					'prefixes'   => 0,
				),
				array(
					'index_name' => 'correlation',
					'non_unique' => 0,
					'columns'    => 'correlation',
					'prefixes'   => 0,
				),
				array(
					'index_name' => 'history',
					'non_unique' => 1,
					'columns'    => 'sort_at,id',
					'prefixes'   => 0,
				),
				array(
					'index_name' => 'summary',
					'non_unique' => 1,
					'columns'    => 'context_key,purpose,id',
					'prefixes'   => 0,
				),
			);
		}
		$result = $this->database->query( $query );
		return false === $result ? false : $result->fetchAll( PDO::FETCH_ASSOC );
	}

	public function query( string $query ): mixed {
		return $this->database->exec( $query );
	}

	public function insert( string $table, array $data ): mixed {
		throw new \LogicException( 'The needs-attention proof does not insert through this adapter.' );
	}
}
