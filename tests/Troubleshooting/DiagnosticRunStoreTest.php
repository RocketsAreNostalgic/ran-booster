<?php
/**
 * Unit tests for DiagnosticRunStore scope isolation, CAS retries, saturation, and schema bounds.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use PHPUnit\Framework\TestCase;
use RAN\Troubleshooting\DiagnosticRunStore;

/** Verifies scoped diagnostic retention, non-sliding expiry, compare-and-swap conflict handling, and closed-schema validation. */
final class DiagnosticRunStoreTest extends TestCase {
	public function test_initiating_scope_cannot_be_reassigned_to_another_administrator(): void {
		$memory = new DiagnosticRunMemory();
		$store  = new DiagnosticRunFixture( $memory );
		$scope  = $store->scope_key();
		self::assertSame( '1:1', $scope );
		$store->identity = self::scope( 1, 2 );
		self::assertFalse( $store->save( 'gh', TroubleshootingTestFixtures::diagnostic_run(), $scope ) );
		self::assertNull( $memory->raw );
		self::assertSame( 0, $memory->writes );
	}

	public function test_navigation_independent_providers_administrators_and_sites(): void {
		$memory = new DiagnosticRunMemory();
		$first  = new DiagnosticRunFixture( $memory );
		self::assertTrue( $first->save( 'gh', TroubleshootingTestFixtures::diagnostic_run() ) );
		self::assertTrue( $first->save( 'bb', TroubleshootingTestFixtures::diagnostic_run( 1001.0 ) ) );

		$reloaded = new DiagnosticRunFixture( $memory );
		self::assertSame( array( 'gh', 'bb' ), array_column( $reloaded->available()['runs'], 'provider' ) );
		foreach ( array( self::scope( 1, 2 ), self::scope( 2, 1 ) ) as $other_scope ) {
			$reloaded->identity = $other_scope;
			self::assertSame( array(), $reloaded->available()['runs'] );
			self::assertTrue( $reloaded->save( 'gh', TroubleshootingTestFixtures::diagnostic_run() ) );
		}
		self::assertCount( 2, $first->available()['runs'] );
		$reloaded->identity = null;
		self::assertFalse( $reloaded->available()['available'] );
		self::assertFalse( $reloaded->save( 'gh', TroubleshootingTestFixtures::diagnostic_run() ) );
	}

	public function test_exact_expiry_does_not_slide_and_cleanup_is_bounded(): void {
		$memory = new DiagnosticRunMemory();
		$store  = new DiagnosticRunFixture( $memory );
		self::assertTrue( $store->save( 'gh', TroubleshootingTestFixtures::diagnostic_run( 1000.25 ) ) );
		$original    = $memory->raw;
		$store->time = 4600.249;
		self::assertCount( 1, $store->available()['runs'] );
		self::assertSame( 4600.25, $store->available()['runs'][0]['expires_at'] );
		self::assertSame( $original, $memory->raw );
		$store->time = 4600.25;
		self::assertSame( array(), $store->available()['runs'] );
		self::assertSame( $original, $memory->raw );
		$store->cleanup();
		self::assertIsString( $memory->raw );
		self::assertSame( array(), TroubleshootingTestFixtures::decode_json( $memory->raw )['entries'] );
	}

	public function test_later_completed_run_wins_even_when_older_write_arrives_last(): void {
		$store = new DiagnosticRunFixture( new DiagnosticRunMemory() );
		self::assertTrue( $store->save( 'gh', TroubleshootingTestFixtures::diagnostic_run( 1002.0 ) ) );
		self::assertTrue( $store->save( 'gh', TroubleshootingTestFixtures::diagnostic_run( 1001.0 ) ) );
		self::assertSame( 1002.0, $store->available()['runs'][0]['completed_at'] );
		$failure = TroubleshootingTestFixtures::diagnostic_run( 1003.0, array( TroubleshootingTestFixtures::diagnostic_row( status: 'fail' ) ), true, 'provider_unavailable' );
		self::assertTrue( $store->save( 'gh', $failure ) );
		self::assertTrue( $store->available()['runs'][0]['partial'] );
		self::assertSame( 'fail', $store->available()['runs'][0]['results'][0]['status'] );
	}

	public function test_compare_and_swap_retries_preserve_concurrent_provider_and_newer_completion(): void {
		$memory           = new DiagnosticRunMemory();
		$first            = new DiagnosticRunFixture( $memory );
		$second           = new DiagnosticRunFixture( $memory );
		$memory->conflict = static function () use ( $second ): void {
			self::assertTrue( $second->save( 'bb', TroubleshootingTestFixtures::diagnostic_run( 1002.0 ) ) );
			self::assertTrue( $second->save( 'gh', TroubleshootingTestFixtures::diagnostic_run( 1003.0 ) ) );
		};
		self::assertTrue( $first->save( 'gh', TroubleshootingTestFixtures::diagnostic_run( 1001.0 ) ) );
		self::assertSame( array( 'bb', 'gh' ), array_column( $first->available()['runs'], 'provider' ) );
		self::assertSame( 1003.0, $first->available()['runs'][1]['completed_at'] );
	}

	public function test_saturation_refuses_new_slots_preserves_other_evidence_and_reclaims_expired_slots(): void {
		$memory = new DiagnosticRunMemory();
		$store  = new DiagnosticRunFixture( $memory );
		for ( $user = 1; $user <= 64; ++$user ) {
			$store->identity = self::scope( 1, $user );
			self::assertTrue( $store->save( 'gh', TroubleshootingTestFixtures::diagnostic_run() ) );
		}
		$before          = $memory->raw;
		$store->identity = self::scope( 1, 65 );
		self::assertFalse( $store->save( 'gh', TroubleshootingTestFixtures::diagnostic_run() ) );
		self::assertSame( $before, $memory->raw );
		$store->time = 4600.0;
		self::assertTrue( $store->save( 'gh', TroubleshootingTestFixtures::diagnostic_run( 4600.0 ) ) );
		self::assertIsString( $memory->raw );
		self::assertCount( 1, TroubleshootingTestFixtures::decode_json( $memory->raw )['entries'] );
	}

	public function test_failures_invalid_storage_and_conflicts_are_unavailable_without_throwing(): void {
		$memory = new DiagnosticRunMemory();
		$store  = new DiagnosticRunFixture( $memory );
		foreach ( array( '{invalid', str_repeat( 'x', 524289 ), '{"schema":1,"entries":[],"secret":"canary"}' ) as $raw ) {
			$memory->raw = $raw;
			self::assertFalse( $store->available()['available'] );
			self::assertFalse( $store->save( 'gh', TroubleshootingTestFixtures::diagnostic_run() ) );
			$store->cleanup();
			self::assertSame( $raw, $memory->raw );
		}
		$memory->raw    = null;
		$memory->refuse = true;
		$before         = $memory->writes;
		self::assertFalse( $store->save( 'gh', TroubleshootingTestFixtures::diagnostic_run() ) );
		self::assertSame( 5, $memory->writes - $before );
		$memory->broken = true;
		self::assertFalse( $store->save( 'gh', TroubleshootingTestFixtures::diagnostic_run() ) );
		self::assertFalse( $store->available()['available'] );
	}

	public function test_only_the_fixed_scalar_input_schema_enters_storage(): void {
		$store   = new DiagnosticRunFixture( new DiagnosticRunMemory() );
		$base    = TroubleshootingTestFixtures::diagnostic_run();
		$invalid = array(
			$base + array( 'credential_id' => 'private-canary' ),
			array_replace( $base, array( 'results' => array( $base['results'][0] + array( 'raw' => 'private-canary' ) ) ) ),
			array_replace( $base, array( 'results' => array_fill( 0, 9, $base['results'][0] ) ) ),
		);
		foreach ( array( NAN, INF, -1.0, 2000.0 ) as $timestamp ) {
			$invalid[] = TroubleshootingTestFixtures::diagnostic_run( $timestamp );
		}
		foreach ( array( "unsafe\ntext", "invalid\xff", str_repeat( 'a', 513 ) ) as $text ) {
			$invalid[] = TroubleshootingTestFixtures::diagnostic_run( results: array( TroubleshootingTestFixtures::diagnostic_row( message: $text ) ) );
		}
		foreach ( $invalid as $run ) {
			self::assertFalse( $this->save_unchecked( $store, 'gh', $run ) );
		}
		self::assertFalse( $store->save( '../private', $base ) );
		self::assertTrue( $store->save( 'gh', $base ) );
		$public = $store->available()['runs'][0];
		foreach ( array( 'site', 'user', 'nonce' ) as $private_key ) {
			self::assertArrayNotHasKey( $private_key, $public );
		}
	}

	public function test_equal_completion_tie_and_stored_field_tampering(): void {
		$memory = new DiagnosticRunMemory();
		$store  = new DiagnosticRunFixture( $memory );
		self::assertTrue( $store->save( 'gh', TroubleshootingTestFixtures::diagnostic_run() ) );
		self::assertIsString( $memory->raw );
		$document                               = TroubleshootingTestFixtures::decode_json( $memory->raw );
		$document['entries']['1:1:gh']['nonce'] = str_repeat( 'f', 32 );
		$memory->raw                            = self::encode_document( $document );
		$tied                                   = TroubleshootingTestFixtures::diagnostic_run( results: array( TroubleshootingTestFixtures::diagnostic_row( status: 'fail' ) ) );
		self::assertTrue( $store->save( 'gh', $tied ) );
		self::assertSame( 'pass', $store->available()['runs'][0]['results'][0]['status'] );
		$document['entries']['1:1:gh']['run']['actor'] = 'private-canary';
		$memory->raw                                   = self::encode_document( $document );
		self::assertFalse( $store->available()['available'] );
	}

	public function test_entry_size_and_authorization_changes_refuse_writes(): void {
		$memory = new DiagnosticRunMemory();
		$store  = new DiagnosticRunFixture( $memory );
		$large  = TroubleshootingTestFixtures::diagnostic_run( results: array_fill( 0, 8, TroubleshootingTestFixtures::diagnostic_row( message: str_repeat( 'a', 512 ), remediation: str_repeat( 'a', 512 ) ) ) );
		self::assertFalse( $store->save( 'gh', $large ) );
		self::assertNull( $memory->raw );
		$memory->conflict = static function () use ( $store ): void {
			$store->identity = self::scope( 1, 2 );
		};
		self::assertFalse( $store->save( 'gh', TroubleshootingTestFixtures::diagnostic_run() ) );
		self::assertNull( $memory->raw );
	}

	/**
	 * Exercise malformed boundary input without weakening the production contract.
	 *
	 * @param array<string,mixed> $run
	 */
	private function save_unchecked( DiagnosticRunStore $store, string $provider, array $run ): bool {
		$result = ( new \ReflectionMethod( DiagnosticRunStore::class, 'save' ) )->invoke( $store, $provider, $run );
		self::assertIsBool( $result );
		return $result;
	}

	/** @return array{site: int, user: int} */
	private static function scope( int $site, int $user ): array {
		return array(
			'site' => $site,
			'user' => $user,
		);
	}

	/** @param array<string, mixed> $document */
	private static function encode_document( array $document ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Exact boundary fixture JSON preserves fractional completion timestamps.
		return json_encode( $document, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION );
	}
}
