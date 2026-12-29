<?php
/**
 * Unit tests verifying Validate treats mismatched or incomplete webhook configuration fields as drift/invalid rather than confirmed.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\WebhookManagement;

use PHPUnit\Framework\Attributes\TestWith;
use RAN\Activity\ActivityStore;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RAN\Tests\Activity\InMemoryActivityConnection;

/** Verifies Validate drift detection, unknown-field rejection, absence handling, and ping-absent activity parity. */
final class WebhookValidateConfigurationDriftTest extends WebhookManagementControllerTestCase {

	/** @param 'endpoint'|'events'|'content_type'|'active'|null $override_field */
	#[TestWith( array( 'endpoint', 'mismatched', 'unverified', 'configuration_drift', 'webhook.operation_succeeded', 'configuration_drift' ), 'endpoint mismatched' )]
	#[TestWith( array( 'events', 'mismatched', 'unverified', 'configuration_drift', 'webhook.operation_succeeded', 'configuration_drift' ), 'events mismatched' )]
	#[TestWith( array( 'content_type', 'mismatched', 'unverified', 'configuration_drift', 'webhook.operation_succeeded', 'configuration_drift' ), 'content_type mismatched' )]
	#[TestWith( array( 'active', 'mismatched', 'unverified', 'configuration_drift', 'webhook.operation_succeeded', 'configuration_drift' ), 'active mismatched' )]
	#[TestWith( array( 'events', 'unknown', 'unverified', 'configuration_readback_invalid', 'webhook.operation_failed', 'configuration_readback_invalid' ), 'unknown field readback invalid' )]
	#[TestWith( array( null, 'matched', 'absent', 'hook_absent', 'webhook.operation_succeeded', 'configuration_confirmed' ), 'delivery confirms absence' )]
	public function test_validate_refuses_confirmation_and_skips_ping_on_drift_unknown_or_absent_readback(
		?string $override_field,
		string $override_value,
		string $delivery,
		string $expected_result,
		string $expected_reason,
		string $expected_fact_code
	): void {
		$configuration = array(
			'endpoint'     => 'matched',
			'events'       => 'matched',
			'content_type' => 'matched',
			'active'       => 'matched',
		);
		if ( null !== $override_field ) {
			$configuration[ $override_field ] = $override_value;
		}

		$provider = new ControllerTestLifecycleProvider(
			check_result: new RepositoryWebhookOperationResult(
				'succeeded',
				'configuration_confirmed',
				'2026-09-05T12:00:00Z',
				'absent' === $delivery ? null : '77',
				$configuration,
				$delivery,
				''
			)
		);

		self::with_globals(
			array( 'ran_booster_activity_options' => array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION ) ),
			function () use ( $provider, $expected_result, $expected_reason, $expected_fact_code ): void {
				$db      = new InMemoryActivityConnection();
				$harness = $this->harness( $provider, activity: new ActivityStore( $db ) );
				$query   = $this->post_query( $harness['controller'], 'validate' );

				self::assertSame( array( 'check' ), $provider->calls );
				self::assertSame( $expected_result, $query['webhook_management_result'] ?? null );
				self::assertSame( 'succeeded', $query['webhook_management_state'] ?? null );
				self::assertSame( 'skipped', $query['webhook_management_ping'] ?? null );
				self::assertSame( 'validate', $query['webhook_management_operation'] ?? null );

				self::assertCount( 1, $db->rows );
				self::assertSame( $expected_reason, $db->rows[0]['reason'] ?? null );
				$facts = json_decode( (string) ( $db->rows[0]['facts'] ?? '{}' ), true );
				self::assertIsArray( $facts );
				self::assertSame( $expected_fact_code, $facts['webhook_local_code'] ?? null );
			}
		);
	}

	public function test_validate_confirms_and_pings_only_when_every_configuration_field_matches(): void {
		$provider = new ControllerTestLifecycleProvider();
		$query    = $this->post_query( $this->harness( $provider )['controller'], 'validate' );

		self::assertSame( array( 'check', 'ping' ), $provider->calls );
		self::assertSame( 'configuration_confirmed', $query['webhook_management_result'] ?? null );
		self::assertSame( 'ping_requested', $query['webhook_management_ping'] ?? null );
	}

	public function test_validate_and_upsert_handle_ping_absent_result_consistently_with_check(): void {
		$provider = new ControllerTestLifecycleProvider(
			ping_result: RepositoryWebhookOperationResult::absent(
				'hook_absent',
				null,
				'No webhook for this site is configured on the provider.',
				'2026-09-05T12:00:00Z'
			)
		);

		self::with_globals(
			array( 'ran_booster_activity_options' => array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION ) ),
			function () use ( $provider ): void {
				$db      = new InMemoryActivityConnection();
				$harness = $this->harness( $provider, activity: new ActivityStore( $db ) );

				$validate_query = $this->post_query( $harness['controller'], 'validate' );
				self::assertSame( array( 'check', 'ping' ), $provider->calls );
				self::assertSame( 'configuration_confirmed', $validate_query['webhook_management_result'] ?? null );
				self::assertSame( 'hook_absent', $validate_query['webhook_management_ping'] ?? null );
				self::assertArrayNotHasKey( 'webhook_management_listen_since', $validate_query );

				$upsert_query = $this->post_query( $harness['controller'], 'upsert', profile_id: self::SECRET_ID );
				self::assertSame( array( 'check', 'ping', 'upsert', 'ping' ), $provider->calls );
				self::assertSame( 'configured_pending_delivery', $upsert_query['webhook_management_result'] ?? null );
				self::assertSame( 'hook_absent', $upsert_query['webhook_management_ping'] ?? null );
				self::assertArrayNotHasKey( 'webhook_management_listen_since', $upsert_query );

				self::assertCount( 4, $db->rows );
				foreach ( array( 1, 3 ) as $ping_index ) {
					self::assertSame( 'webhook.ping', $db->rows[ $ping_index ]['operation'] ?? null );
					self::assertSame( 'failed', $db->rows[ $ping_index ]['status'] ?? null );
					self::assertSame( 'webhook.operation_failed', $db->rows[ $ping_index ]['reason'] ?? null );
					$facts = json_decode( (string) ( $db->rows[ $ping_index ]['facts'] ?? '{}' ), true );
					self::assertIsArray( $facts );
					self::assertSame( 'absent', $facts['webhook_delivery'] ?? null );
					self::assertSame( 'hook_absent', $facts['webhook_local_code'] ?? null );
				}
			}
		);
	}
}
