<?php
/**
 * Unit tests for WebhookStateStore schema-6 persistence, CAS retries, and secret-scoped cleanup.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\WebhookManagement;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RAN\Webhook\WebhookStateStore;

/** Verifies schema-6 CRUD, legacy pruning, monotonic microsecond timestamps, CAS retries, and key validation. */
final class WebhookStateStoreTest extends TestCase {
	use WebhookManagementFixtures;

	private const string CREATED_ID = 'wh_0123456789abcdef01234567';

	public function test_schema6_crud_and_legacy_schema5_rows_are_ignored_and_dropped_on_write(): void {
		$storage = array(
			'exists' => true,
			'value'  => array(
				'gh:101' => array(
					'schema_version'          => 5,
					'last_verified_at'        => '2026-08-20T01:02:03Z',
					'created_secret_id'       => self::CREATED_ID,
					'created_secret_revision' => 1,
				),
				'gh:202' => self::state_row( '2026-09-01T00:00:00Z', 'owner_hook' ),
				'gh:999' => self::state_row( null, 'owner_hook', self::CREATED_ID, 1 ),
			),
		);
		$store   = self::memory_state_store( $storage );

		self::assertNull( $store->find( 'gh', '101' ) );
		self::assertNull( $store->find( 'gh', '999' ) );
		self::assertSame( array( 'gh:202' ), array_keys( $store->all() ) );

		self::assertSame( WebhookStateStore::WRITE_APPLIED, $store->record_upsert( 'gh', '303', self::CREATED_ID, 2 ) );
		self::assertArrayNotHasKey( 'gh:101', $storage['value'] );
		self::assertArrayNotHasKey( 'gh:999', $storage['value'] );
		self::assertArrayHasKey( 'gh:202', $storage['value'] );
		self::assertSame( self::state_row( null, null, self::CREATED_ID, 2 ), $store->find( 'gh', '303' ) );

		self::assertSame( WebhookStateStore::WRITE_APPLIED, $store->record_verified( 'gh', '303', '2026-09-02T12:34:56Z', self::CREATED_ID ) );
		self::assertSame( self::state_row( '2026-09-02T12:34:56Z', self::CREATED_ID, self::CREATED_ID, 2 ), $store->find( 'gh', '303' ) );

		self::assertSame( WebhookStateStore::WRITE_APPLIED, $store->record_upsert( 'gh', '303', self::CREATED_ID, 3 ) );
		self::assertSame( self::state_row( null, null, self::CREATED_ID, 3 ), $store->find( 'gh', '303' ) );

		self::assertSame( WebhookStateStore::WRITE_APPLIED, $store->record_upsert( 'gh', '303', null, null ) );
		self::assertNull( $store->find( 'gh', '303' ) );

		self::assertSame( WebhookStateStore::WRITE_APPLIED, $store->delete( 'gh', '202' ) );
		self::assertNull( $store->find( 'gh', '202' ) );
		self::assertSame( WebhookStateStore::WRITE_UNCHANGED, $store->delete( 'gh', '202' ) );
	}

	public function test_record_verified_handles_hand_made_webhooks_and_same_timestamp_is_unchanged(): void {
		$storage = array(
			'exists' => false,
			'value'  => array(),
		);
		$store   = self::memory_state_store( $storage );

		self::assertSame( WebhookStateStore::WRITE_APPLIED, $store->record_verified( 'gh', '505', '2026-09-03T10:00:00Z', 'owner_hook' ) );
		self::assertSame( self::state_row( '2026-09-03T10:00:00Z', 'owner_hook' ), $store->find( 'gh', '505' ) );
		self::assertSame( WebhookStateStore::WRITE_UNCHANGED, $store->record_verified( 'gh', '505', '2026-09-03T10:00:00Z', 'repo_hook' ) );
		self::assertSame( WebhookStateStore::WRITE_APPLIED, $store->record_verified( 'gh', '505', '2026-09-03T10:00:00.000001Z', 'repo_hook' ) );
		self::assertSame( WebhookStateStore::WRITE_UNCHANGED, $store->record_verified( 'gh', '505', '2026-09-03T10:00:00Z', 'owner_hook' ) );
		self::assertSame( WebhookStateStore::WRITE_APPLIED, $store->record_verified( 'gh', '505', '2026-09-03T10:00:00.500000Z' ) );
		self::assertSame( self::state_row( '2026-09-03T10:00:00.500000Z' ), $store->find( 'gh', '505' ) );
		self::assertTrue( WebhookStateStore::valid_timestamp( WebhookStateStore::now_utc() ) );
	}

	public function test_cas_retries_transient_conflict_and_returns_failed_when_exhausted(): void {
		$attempts = 0;
		$value    = array();
		$exists   = false;
		$retrying = new WebhookStateStore(
			static function ( string $option, mixed $expected, mixed $replacement, bool $was_present ) use ( &$attempts, &$value, &$exists ): bool {
				unset( $option, $expected, $was_present );
				++$attempts;
				if ( 1 === $attempts || ! is_array( $replacement ) ) {
					return false;
				}
				$exists = true;
				$value  = $replacement;

				return true;
			},
			static fn (): array => array(
				'exists' => $exists,
				'value'  => $value,
			)
		);

		self::assertSame( WebhookStateStore::WRITE_APPLIED, $retrying->record_verified( 'gh', '606', '2026-09-03T10:00:00Z' ) );
		self::assertSame( 2, $attempts );

		$failing = new WebhookStateStore(
			static fn (): bool => false,
			static fn (): array => array(
				'exists' => false,
				'value'  => array(),
			)
		);
		self::assertSame( WebhookStateStore::WRITE_FAILED, $failing->record_verified( 'gh', '606', '2026-09-03T10:00:00Z' ) );
	}

	public function test_clear_verified_for_secret_prunes_empty_rows_preserves_provenance_and_scopes_by_provider(): void {
		$storage = array(
			'exists' => true,
			'value'  => array(
				'gh:101' => self::state_row( '2026-09-01T00:00:00Z', 'owner_hook' ),
				'gh:202' => self::state_row( '2026-09-01T00:00:00Z', 'owner_hook', self::CREATED_ID, 2 ),
				'gh:303' => self::state_row( '2026-09-01T00:00:00Z', 'other_hook' ),
				'bb:101' => self::state_row( '2026-09-01T00:00:00Z', 'owner_hook' ),
			),
		);
		$store   = self::memory_state_store( $storage );

		self::assertSame( WebhookStateStore::WRITE_APPLIED, $store->clear_verified_for_secret( 'gh', 'owner_hook' ) );
		self::assertNull( $store->find( 'gh', '101' ) );
		self::assertSame( self::state_row( null, null, self::CREATED_ID, 2 ), $store->find( 'gh', '202' ) );
		self::assertSame( 'other_hook', $store->find( 'gh', '303' )['last_verified_secret_id'] ?? null );
		self::assertSame( 'owner_hook', $store->find( 'bb', '101' )['last_verified_secret_id'] ?? null );
		self::assertSame( WebhookStateStore::WRITE_UNCHANGED, $store->clear_verified_for_secret( 'gh', 'owner_hook' ) );
		self::assertSame( WebhookStateStore::WRITE_FAILED, $store->clear_verified_for_secret( '', 'owner_hook' ) );
		self::assertSame( WebhookStateStore::WRITE_FAILED, $store->clear_verified_for_secret( 'gh', 'bad id' ) );
	}

	public function test_invalid_keys_are_rejected(): void {
		$store = self::state_store_from_rows();

		self::assertNull( $store->find( 'gh', '' ) );
		self::assertSame( WebhookStateStore::WRITE_FAILED, $store->record_verified( 'gh', '', '2026-09-03T10:00:00Z' ) );
		self::assertSame( WebhookStateStore::WRITE_FAILED, $store->record_verified( 'gh', '707', 'not-a-timestamp' ) );
		self::assertSame( WebhookStateStore::WRITE_FAILED, $store->record_verified( 'gh', '707', '2026-09-03T10:00:00Z', 'bad id' ) );

		$this->expectException( InvalidArgumentException::class );
		WebhookStateStore::key( 'gh', "bad\nkey" );
	}
}
