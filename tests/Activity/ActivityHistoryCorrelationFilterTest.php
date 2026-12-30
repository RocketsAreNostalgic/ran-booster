<?php
/**
 * Focused unit tests for ActivityStore::activity_history() exact correlation filtering.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Activity;

use RAN\Activity\ActivityStore;
use RAN\Tests\RANBoosterTestCase;

require_once __DIR__ . '/ActivityWordPressFunctions.php';
require_once __DIR__ . '/ActivityConnection.php';

/** Verifies ActivityStore::activity_history() correlation SQL parameter binding and strict input bounds. */
final class ActivityHistoryCorrelationFilterTest extends RANBoosterTestCase {

	private ActivityConnection $connection;
	private ActivityStore $store;

	#[\PHPUnit\Framework\Attributes\Before]
	protected function prepare_store(): void {
		$this->connection                        = new ActivityConnection();
		$this->store                             = new ActivityStore( $this->connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
	}

	public function test_activity_history_binds_exact_32_hex_correlation_filter_via_prepare(): void {
		$correlation                    = str_repeat( 'a', 32 );
		$this->connection->read_results = array(
			array(
				(object) array(
					'id'               => '11',
					'correlation'      => $correlation,
					'sort_at'          => '2026-12-20 10:00:00',
					'status'           => 'failed',
					'provider'         => 'gh',
					'subject_type'     => 'plugin',
					'subject_identity' => 'demo/demo.php',
				),
			),
		);

		$page = $this->store->activity_history( array( 'correlation' => $correlation ) );

		self::assertTrue( $page['available'] );
		self::assertCount( 1, $page['records'] );
		self::assertSame( $correlation, $page['records'][0]['correlation'] );
		self::assertCount( 1, $this->connection->queries );
		self::assertStringContainsString( 'CAST(correlation AS BINARY) = CAST(%s AS BINARY)', $this->connection->queries[0] );
		$correlation_args = array_merge( ...array_column( $this->connection->prepared, 'args' ) );
		self::assertContains( $correlation, $correlation_args );
	}

	public function test_activity_history_rejects_malformed_correlation_filters_without_running_queries(): void {
		foreach ( array(
			'',
			'abc',
			str_repeat( 'a', 31 ),
			str_repeat( 'a', 33 ),
			strtoupper( str_repeat( 'a', 32 ) ),
			str_repeat( 'g', 32 ),
			"' OR 1=1 --",
			str_repeat( 'a', 32 ) . "\n",
		) as $invalid ) {
			$page = $this->store->activity_history( array( 'correlation' => $invalid ) );
			self::assertFalse( $page['available'], $invalid );
			self::assertSame( array(), $page['records'], $invalid );
		}

		self::assertSame( array(), $this->connection->queries );
	}
}
