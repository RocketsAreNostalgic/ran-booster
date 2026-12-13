<?php
/**
 * Focused unit tests for AtomicStorage::pinned_session().
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Storage;

use RAN\Storage\AtomicStorage;
use RAN\Storage\SchemaConnection;
use RAN\Tests\RANBoosterTestCase;
use RuntimeException;

require_once __DIR__ . '/StorageTestEnvironment.php';

final class AtomicStoragePinnedSessionTest extends RANBoosterTestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_storage_test_options'] = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Focused storage double for pinned-session tests.
		$GLOBALS['wpdb'] = new StorageTestWpdb();
	}

	public function test_pinned_session_routes_reads_and_writes_while_binding_is_unchanged(): void {
		/** @var StorageTestWpdb $wpdb */
		$wpdb             = $GLOBALS['wpdb'];
		$handle           = new \stdClass();
		$wpdb->dbh        = $handle;
		$fallback_queries = array();

		$session = AtomicStorage::pinned_session(
			$wpdb,
			$handle,
			null,
			static function ( \wpdb|SchemaConnection $connection, string $sql ) use ( &$fallback_queries ): array {
				$fallback_queries[] = array( $connection, $sql );
				return array( (object) array( 'db_name' => 'test_db' ) );
			}
		);
		self::assertNotNull( $session );

		$rows = $session( 'SELECT DATABASE() AS db_name', true );
		self::assertIsArray( $rows );
		self::assertCount( 1, $rows );
		self::assertSame( 'test_db', $rows[0]->db_name ?? null );
		self::assertCount( 1, $fallback_queries );
		self::assertSame( $wpdb, $fallback_queries[0][0] );

		self::assertNotFalse( $session( 'START TRANSACTION' ) );
		self::assertSame( array( 'START TRANSACTION' ), $wpdb->queries );
	}

	public function test_pinned_session_fails_closed_on_rebound_wpdb_replaced_handle_or_callback_throw(): void {
		/** @var StorageTestWpdb $wpdb */
		$wpdb      = $GLOBALS['wpdb'];
		$handle    = new \stdClass();
		$wpdb->dbh = $handle;

		$throwing_session = AtomicStorage::pinned_session(
			$wpdb,
			$handle,
			null,
			static function (): array {
				throw new RuntimeException( 'simulated read failure' );
			}
		);
		self::assertNotNull( $throwing_session );
		self::assertFalse( $throwing_session( 'SELECT 1', true ) );

		$session = AtomicStorage::pinned_session(
			$wpdb,
			$handle,
			null,
			static fn (): array => array( (object) array( 'ok' => 1 ) )
		);
		self::assertNotNull( $session );

		$wpdb->dbh = new \stdClass();
		self::assertFalse( $session( 'SELECT 1', true ) );
		self::assertFalse( $session( 'COMMIT' ) );

		$wpdb->dbh = $handle;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Verify pinned session rejects a swapped $GLOBALS['wpdb'] binding.
		$GLOBALS['wpdb'] = new StorageTestWpdb();
		self::assertFalse( $session( 'SELECT 1', true ) );
		self::assertFalse( $session( 'ROLLBACK' ) );
	}
}
