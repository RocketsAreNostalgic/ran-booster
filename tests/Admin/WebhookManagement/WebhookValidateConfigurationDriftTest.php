<?php
/**
 * Unit tests verifying Validate treats mismatched or incomplete webhook configuration fields as drift/invalid rather than confirmed.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\WebhookManagement;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Activity\ActivityStore;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RAN\Tests\Activity\InMemoryActivityConnection;

final class WebhookValidateConfigurationDriftTest extends WebhookManagementControllerTestCase {

	/** @param 'endpoint'|'events'|'content_type'|'active' $field */
	#[DataProvider( 'mismatched_configuration_field_provider' )]
	public function test_validate_never_confirms_when_any_configuration_field_is_mismatched( string $field ): void {
		$configuration = array(
			'endpoint'     => 'endpoint' === $field ? 'mismatched' : 'matched',
			'events'       => 'events' === $field ? 'mismatched' : 'matched',
			'content_type' => 'content_type' === $field ? 'mismatched' : 'matched',
			'active'       => 'active' === $field ? 'mismatched' : 'matched',
		);

		$provider                                = new ControllerTestLifecycleProvider(
			check_result: new RepositoryWebhookOperationResult(
				'succeeded',
				'configuration_confirmed',
				'2026-09-05T12:00:00Z',
				'77',
				$configuration,
				'unverified',
				''
			)
		);
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			$db       = new InMemoryActivityConnection();
			$activity = new ActivityStore( $db );
			$harness  = $this->harness( $provider, activity: $activity );

			$redirect = $harness['controller']->handle_admin_post(
				$this->post_request( 'validate', 'cred_1', '' ),
				$this->nonce( 'validate' )
			);
			$query    = $this->query_of( $redirect );

			self::assertSame( array( 'check' ), $provider->calls, 'Validate must skip ping when configuration field "' . $field . '" is mismatched.' );
			self::assertSame( 'configuration_drift', $query['webhook_management_result'] ?? null );
			self::assertSame( 'succeeded', $query['webhook_management_state'] ?? null );
			self::assertSame( 'skipped', $query['webhook_management_ping'] ?? null );
			self::assertSame( 'validate', $query['webhook_management_operation'] ?? null );

			self::assertCount( 1, $db->rows );
			self::assertSame( 'webhook.operation_succeeded', $db->rows[0]['reason'] ?? null );
			$facts = json_decode( (string) ( $db->rows[0]['facts'] ?? '{}' ), true );
			self::assertIsArray( $facts );
			self::assertSame( 'configuration_drift', $facts['webhook_local_code'] ?? null );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	/** @return iterable<string, array{'endpoint'|'events'|'content_type'|'active'}> */
	public static function mismatched_configuration_field_provider(): iterable {
		yield 'endpoint mismatched' => array( 'endpoint' );
		yield 'events mismatched' => array( 'events' );
		yield 'content_type mismatched' => array( 'content_type' );
		yield 'active mismatched' => array( 'active' );
	}

	public function test_validate_never_confirms_when_configuration_contains_unknown_field(): void {
		$provider                                = new ControllerTestLifecycleProvider(
			check_result: new RepositoryWebhookOperationResult(
				'succeeded',
				'configuration_confirmed',
				'2026-09-05T12:00:00Z',
				'77',
				array(
					'endpoint'     => 'matched',
					'events'       => 'unknown',
					'content_type' => 'matched',
					'active'       => 'matched',
				),
				'unverified',
				''
			)
		);
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			$db       = new InMemoryActivityConnection();
			$activity = new ActivityStore( $db );
			$harness  = $this->harness( $provider, activity: $activity );

			$redirect = $harness['controller']->handle_admin_post(
				$this->post_request( 'validate', 'cred_1', '' ),
				$this->nonce( 'validate' )
			);
			$query    = $this->query_of( $redirect );

			self::assertSame( array( 'check' ), $provider->calls );
			self::assertSame( 'configuration_readback_invalid', $query['webhook_management_result'] ?? null );
			self::assertSame( 'skipped', $query['webhook_management_ping'] ?? null );

			self::assertCount( 1, $db->rows );
			self::assertSame( 'webhook.operation_failed', $db->rows[0]['reason'] ?? null );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	public function test_validate_never_confirms_when_delivery_confirms_absence(): void {
		$provider = new ControllerTestLifecycleProvider(
			check_result: self::op_result( 'succeeded', 'configuration_confirmed', 'absent', 'matched', null )
		);
		$harness  = $this->harness( $provider );

		$redirect = $harness['controller']->handle_admin_post(
			$this->post_request( 'validate', 'cred_1', '' ),
			$this->nonce( 'validate' )
		);
		$query    = $this->query_of( $redirect );

		self::assertSame( array( 'check' ), $provider->calls );
		self::assertSame( 'hook_absent', $query['webhook_management_result'] ?? null );
		self::assertSame( 'skipped', $query['webhook_management_ping'] ?? null );
	}

	public function test_validate_confirms_and_pings_only_when_every_configuration_field_matches(): void {
		$provider = new ControllerTestLifecycleProvider(
			check_result: self::op_result( 'succeeded', 'configuration_confirmed', 'unverified', 'matched' ),
			ping_result: self::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' )
		);
		$harness  = $this->harness( $provider );

		$redirect = $harness['controller']->handle_admin_post(
			$this->post_request( 'validate', 'cred_1', '' ),
			$this->nonce( 'validate' )
		);
		$query    = $this->query_of( $redirect );

		self::assertSame( array( 'check', 'ping' ), $provider->calls );
		self::assertSame( 'configuration_confirmed', $query['webhook_management_result'] ?? null );
		self::assertSame( 'ping_requested', $query['webhook_management_ping'] ?? null );
	}

	public function test_validate_and_upsert_handle_ping_absent_result_consistently_with_check(): void {
		$absent_ping = RepositoryWebhookOperationResult::absent(
			'hook_absent',
			null,
			'No webhook for this site is configured on the provider.',
			'2026-09-05T12:00:00Z'
		);
		$provider    = new ControllerTestLifecycleProvider(
			upsert_result: self::op_result( 'succeeded', 'configured_pending_delivery', 'configured_pending_delivery', 'matched' ),
			check_result: self::op_result( 'succeeded', 'configuration_confirmed', 'unverified', 'matched' ),
			ping_result: $absent_ping
		);

		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			$db       = new InMemoryActivityConnection();
			$activity = new ActivityStore( $db );
			$harness  = $this->harness( $provider, activity: $activity );

			$validate_redirect = $harness['controller']->handle_admin_post(
				$this->post_request( 'validate', 'cred_1', '' ),
				$this->nonce( 'validate' )
			);
			$validate_query    = $this->query_of( $validate_redirect );

			self::assertSame( array( 'check', 'ping' ), $provider->calls );
			self::assertSame( 'configuration_confirmed', $validate_query['webhook_management_result'] ?? null );
			self::assertSame( 'hook_absent', $validate_query['webhook_management_ping'] ?? null );
			self::assertArrayNotHasKey( 'webhook_management_listen_since', $validate_query );

			$upsert_redirect = $harness['controller']->handle_admin_post(
				$this->post_request( 'upsert', 'cred_1', self::SECRET_ID ),
				$this->nonce( 'upsert' )
			);
			$upsert_query    = $this->query_of( $upsert_redirect );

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
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}
}
