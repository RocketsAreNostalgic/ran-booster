<?php

declare(strict_types=1);

namespace RAN\Tests\Activity;

use RAN\Activity\ActivityRequest;
use RAN\Activity\ActivityStore;
use RAN\Tests\RANBoosterTestCase;

require_once __DIR__ . '/ActivityWordPressFunctions.php';
require_once __DIR__ . '/ActivityConnection.php';

/** Booster's own site-level events: a site row names no provider, and only a site row may omit one. */
final class SiteActivityTest extends RANBoosterTestCase {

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
		self::assertSame( array( '', 'site', 'site' ), array( $this->connection->inserted[0]['provider'], $this->connection->inserted[0]['subject_type'], $this->connection->inserted[0]['subject_identity'] ) );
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
}
