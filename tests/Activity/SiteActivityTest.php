<?php

declare(strict_types=1);

namespace RAN\Tests\Activity;

use RAN\Activity\ActivityRequest;
use RAN\Activity\ActivityStore;
use RAN\Tests\RANBoosterTestCase;

require_once __DIR__ . '/ActivityWordPressFunctions.php';
require_once __DIR__ . '/ActivityConnection.php';
require_once __DIR__ . '/InMemoryActivityConnection.php';

/** Booster's own site-level events: a site row names no provider, and only a site row may omit one. */
final class SiteActivityTest extends RANBoosterTestCase {
	use \RAN\Tests\Support\CapturesBoosterLog;

	private ActivityConnection $connection;
	private ActivityStore $store;

	#[\PHPUnit\Framework\Attributes\Before]
	protected function prepare_store(): void {
		$this->connection                        = new ActivityConnection();
		$this->store                             = new ActivityStore( $this->connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
	}

	/** @return array{subject_type:string,subject_identity:string,adoption_token:null,context:string,purpose:null,provenance:string} */
	private static function site(): array {
		return array(
			'subject_type'     => 'site',
			'subject_identity' => 'site',
			'adoption_token'   => null,
			'context'          => '',
			'purpose'          => null,
			'provenance'       => 'core',
		);
	}

	public function test_only_a_site_row_omits_the_provider_and_a_site_row_never_names_one(): void {
		$request = new ActivityRequest( 'blueprint.export' );

		self::assertNull( $this->store->begin( 'gh', $request, self::site() ) );
		self::assertNull(
			$this->store->begin(
				'',
				$request,
				array(
					'subject_type'     => 'provider',
					'subject_identity' => 'gh',
				) + self::site()
			)
		);
		self::assertSame( array(), $this->connection->inserted );

		self::assertSame( 1, $this->store->begin( '', $request, self::site() ) );
		self::assertSame( array( '', 'site', 'site' ), array( $this->inserted_rows()[0]['provider'], $this->inserted_rows()[0]['subject_type'], $this->inserted_rows()[0]['subject_identity'] ) );
	}

	public function test_export_name_lists_refuse_control_characters_empty_names_secret_shapes_and_oversize_lists(): void {
		$id = $this->store->begin( '', new ActivityRequest( 'blueprint.export' ), self::site() );
		foreach ( array( 'exported_plugins', 'exported_themes', 'exported_credentials' ) as $key ) {
			foreach ( array( '', "Alpha\x01Beta", "Alpha\x1F\x1FBeta", "\x1FAlpha", "Alpha\x1F", "Alpha\nBeta", "\xFF", 'token: abc', 'https://user:pass@example.com/x', str_repeat( 'z', 1299 ), str_repeat( '名', 217 ), 3, null ) as $invalid ) {
				self::assertFalse( $this->store->complete( $id, 'succeeded', 'blueprint.exported', facts: array( $key => $invalid ) ), $key );
			}
		}
		self::assertTrue( $this->store->complete( $id, 'succeeded', 'blueprint.exported', facts: array( 'exported_plugins' => "Ünïcödé\x1FBeta" . str_repeat( 'z', 1250 ) ) ) );
		// Each name is checked on its own: a URL in one name and an @ in the next are not credentials in a URL.
		self::assertTrue( $this->store->complete( $id, 'succeeded', 'blueprint.exported', facts: array( 'exported_credentials' => "Docs https://example.com\x1Fteam@example.com" ) ) );
		self::assertTrue( $this->store->complete( $id, 'succeeded', 'blueprint.exported', facts: array( 'exported_plugins' => "Health Check & Troubleshooting\x1FA/B Testing\x1FPlugin | Pro" ) ) );
		foreach ( array( 'ghp_abcdefghijklmnopqrstuvwxyz0123456789', 'ATBB0123456789abcdef', str_repeat( 'ab12', 10 ) ) as $token ) {
			self::assertFalse( $this->store->complete( $id, 'succeeded', 'blueprint.exported', facts: array( 'exported_plugins' => "Alpha\x1F" . $token ) ), $token );
		}
	}

	public function test_export_counts_are_whole_numbers_from_zero_to_999999(): void {
		$id = $this->store->begin( '', new ActivityRequest( 'blueprint.export' ), self::site() );
		foreach ( array( 'plugin_count', 'theme_count', 'credential_count' ) as $key ) {
			foreach ( array( -1, 1000000, 1.5, '2', null, true ) as $invalid ) {
				self::assertFalse( $this->store->complete( $id, 'succeeded', 'blueprint.exported', facts: array( $key => $invalid ) ), $key );
			}
		}
		self::assertTrue(
			$this->store->complete(
				$id,
				'succeeded',
				'blueprint.exported',
				facts: array(
					'plugin_count'     => 0,
					'theme_count'      => 999999,
					'credential_count' => 0,
				)
			)
		);
	}

	public function test_addon_failure_reports_record_closed_wp_pusher_migrator_cases_and_guard_repeats(): void {
		$memory = new InMemoryActivityConnection();
		$store  = new ActivityStore( $memory );
		$heard  = new \ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $heard ): void {
			$heard->append( $record );
		};
		$this->start_log_capture();
		try {
			self::assertTrue( $store->record_addon_failure( 'wp-pusher-migrator', 'addon.source_tables_missing', null, 7 ) );
			self::assertTrue( $store->record_addon_failure( 'wp-pusher-migrator', 'addon.source_schema_unsupported', null, 7 ) );
			self::assertTrue( $store->record_addon_failure( 'wp-pusher-migrator', 'addon.source_read_failed', 1146, 7 ) );
			// Repeats for the same add-on and reason within the hour are discarded, even with a different error code.
			self::assertFalse( $store->record_addon_failure( 'wp-pusher-migrator', 'addon.source_read_failed', 1054, 7 ) );
			// Another add-on slug records independently in the same hour.
			self::assertTrue( $store->record_addon_failure( 'other-first-party-addon', 'addon.source_tables_missing' ) );
			$lines = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
			unset( $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_fired'] );
			ActivityStore::announce_held();
		}

		self::assertCount( 4, $memory->rows );
		self::assertCount( 4, $heard );
		self::assertSame(
			array( 'addon.source_tables_missing', 'addon.source_schema_unsupported', 'addon.source_read_failed', 'addon.source_tables_missing' ),
			array_column( $memory->rows, 'reason' )
		);
		self::assertSame( array_fill( 0, 4, 'addon.report' ), array_column( $memory->rows, 'operation' ) );
		self::assertSame( array_fill( 0, 4, 'addon.report' ), array_column( $memory->rows, 'purpose' ) );
		self::assertSame( array_fill( 0, 4, 'site' ), array_column( $memory->rows, 'subject_type' ) );
		self::assertSame( array_fill( 0, 4, '' ), array_column( $memory->rows, 'provider' ) );
		self::assertSame( array_fill( 0, 4, 'failed' ), array_column( $memory->rows, 'status' ) );
		self::assertSame( array_fill( 0, 4, '' ), array_column( $memory->rows, 'message' ) );
		self::assertSame( '{"addon_slug":"wp-pusher-migrator","reason":"addon.source_tables_missing"}', $memory->rows[0]['facts'] );
		self::assertSame( '{"addon_slug":"wp-pusher-migrator","reason":"addon.source_schema_unsupported"}', $memory->rows[1]['facts'] );
		self::assertSame( '{"addon_slug":"wp-pusher-migrator","error_code":1146,"reason":"addon.source_read_failed"}', $memory->rows[2]['facts'] );
		self::assertSame(
			'[ran-booster] Add-on failure reported. {"operation":"addon.report","source":"wp-pusher-migrator","outcome_code":"addon.source_read_failed","exception_code":"1146"}',
			$lines[2]
		);
		// Adoption summary readers refuse the site-scoped addon.report purpose.
		self::assertFalse( $store->summary( 'plugin', 'example/example.php', \RAN\AdoptionIdentity::create( 'gh', '123' ), '', ActivityStore::ADDON_REPORT_PURPOSE )['available'] );
		self::assertFalse( $store->latest_for_adoption( 'plugin', 'example/example.php', \RAN\AdoptionIdentity::create( 'gh', '123' ), ActivityStore::ADDON_REPORT_PURPOSE )['available'] );
	}

	public function test_addon_failure_reports_reject_unknown_reasons_invalid_slugs_and_out_of_range_codes(): void {
		$this->start_log_capture();
		try {
			foreach ( array( '', 'custom_failure', 'Table wp_wppusher_packages missing', "addon.source_read_failed\n", 'SELECT * FROM wp_users' ) as $bad_reason ) {
				self::assertFalse( $this->store->record_addon_failure( 'wp-pusher-migrator', $bad_reason ) );
			}
			foreach ( array( '', 'WP-Pusher', 'wp pusher', 'wp-pusher-', 'wp--pusher', '../wp-pusher', "wp-pusher\n", 'ghp-0123456789abcdef', str_repeat( 'a', 65 ) ) as $bad_slug ) {
				self::assertFalse( $this->store->record_addon_failure( $bad_slug, 'addon.source_tables_missing' ) );
			}
			foreach ( array( -1, -1146, 1000000, '1146', false, 12.0, 'SELECT * FROM wp_users' ) as $bad_code ) {
				self::assertFalse( $this->store->record_addon_failure( 'wp-pusher-migrator', 'addon.source_read_failed', $bad_code ) );
			}
			self::assertFalse( $this->store->record_addon_failure( 'wp-pusher-migrator', 'addon.source_tables_missing', null, -1 ) );
			$lines = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}

		self::assertSame( array(), $this->connection->inserted );
		self::assertSame( array(), $this->connection->queries );
		self::assertSame( array(), $lines );
	}

	/**
	 * Read the inserted rows again; store calls add to them.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function inserted_rows(): array {
		return $this->connection->inserted;
	}
}
