<?php
/**
 * Unit tests for RepositoryWebhookOperationResult named factories and invalid-combination guards.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;

#[CoversClass( RepositoryWebhookOperationResult::class )]
final class RepositoryWebhookOperationResultTest extends TestCase {

	private const TIMESTAMP = '2026-08-02T20:00:00Z';

	public function test_configuration_helper_returns_canonical_key_order(): void {
		$configuration = RepositoryWebhookOperationResult::configuration(
			active: 'matched',
			content_type: 'mismatched',
			events: 'unknown',
			endpoint: 'matched'
		);

		self::assertSame(
			array(
				'endpoint'     => 'matched',
				'events'       => 'unknown',
				'content_type' => 'mismatched',
				'active'       => 'matched',
			),
			$configuration
		);
	}

	public function test_configuration_helper_rejects_invalid_value(): void {
		$this->expectException( InvalidArgumentException::class );

		RepositoryWebhookOperationResult::configuration( endpoint: 'verified' );
	}

	public function test_created_and_repaired_factories_produce_pending_delivery_outcomes(): void {
		$created  = RepositoryWebhookOperationResult::created( '42', observed_at: self::TIMESTAMP );
		$repaired = RepositoryWebhookOperationResult::repaired( '42', 'Check delivery next.', self::TIMESTAMP );

		self::assertTrue( $created->succeeded() );
		self::assertFalse( $created->confirms_absence() );
		self::assertSame( 'configured_pending_delivery', $created->code() );
		self::assertSame( 'configured_pending_delivery', $created->to_array()['delivery'] );
		self::assertSame( '42', $created->hook_id() );
		self::assertSame(
			array(
				'endpoint'     => 'matched',
				'events'       => 'matched',
				'content_type' => 'matched',
				'active'       => 'matched',
			),
			$created->to_array()['configuration']
		);

		self::assertTrue( $repaired->succeeded() );
		self::assertSame( 'repaired_pending_delivery', $repaired->code() );
		self::assertSame( 'configured_pending_delivery', $repaired->to_array()['delivery'] );
		self::assertSame( 'Check delivery next.', $repaired->to_array()['remediation'] );
	}

	public function test_confirmed_and_ping_requested_never_claim_verified_delivery(): void {
		$confirmed = RepositoryWebhookOperationResult::confirmed( '99', observed_at: self::TIMESTAMP );
		$pinged    = RepositoryWebhookOperationResult::ping_requested( '99', observed_at: self::TIMESTAMP );

		self::assertTrue( $confirmed->succeeded() );
		self::assertSame( 'configuration_confirmed', $confirmed->code() );
		self::assertSame( 'unknown', $confirmed->to_array()['delivery'] );

		self::assertTrue( $pinged->succeeded() );
		self::assertSame( 'ping_requested', $pinged->code() );
		self::assertSame( 'unknown', $pinged->to_array()['delivery'] );
	}

	public function test_drift_accepts_known_mismatched_configuration_and_optional_provider_mismatch(): void {
		$mismatched = RepositoryWebhookOperationResult::configuration( 'matched', 'mismatched', 'matched', 'matched' );
		$drift      = RepositoryWebhookOperationResult::drift( $mismatched, '77', observed_at: self::TIMESTAMP );

		self::assertTrue( $drift->succeeded() );
		self::assertSame( 'configuration_drift', $drift->code() );
		self::assertSame( 'unknown', $drift->to_array()['delivery'] );
		self::assertSame( $mismatched, $drift->to_array()['configuration'] );

		$matched       = RepositoryWebhookOperationResult::configuration( 'matched', 'matched', 'matched', 'matched' );
		$provider_only = RepositoryWebhookOperationResult::drift(
			$matched,
			'77',
			'Enable SSL verification on the webhook.',
			self::TIMESTAMP,
			true
		);
		self::assertSame( 'configuration_drift', $provider_only->code() );
	}

	public function test_drift_rejects_unknown_field_even_when_provider_setting_mismatched(): void {
		$this->expectException( InvalidArgumentException::class );

		RepositoryWebhookOperationResult::drift(
			RepositoryWebhookOperationResult::configuration( 'matched', 'mismatched', 'unknown', 'matched' ),
			'77',
			provider_setting_mismatched: true
		);
	}

	public function test_drift_rejects_all_matched_configuration_by_default(): void {
		$this->expectException( InvalidArgumentException::class );

		RepositoryWebhookOperationResult::drift(
			RepositoryWebhookOperationResult::configuration( 'matched', 'matched', 'matched', 'matched' ),
			'77'
		);
	}

	public function test_absent_confirms_absence_for_closed_absence_codes_only(): void {
		$check_absent  = RepositoryWebhookOperationResult::absent( observed_at: self::TIMESTAMP );
		$delete_absent = RepositoryWebhookOperationResult::absent( 'absence_confirmed', '77', 'The hook was removed.', self::TIMESTAMP );

		self::assertTrue( $check_absent->confirms_absence() );
		self::assertSame( 'hook_absent', $check_absent->code() );
		self::assertNull( $check_absent->hook_id() );

		self::assertTrue( $delete_absent->confirms_absence() );
		self::assertSame( 'absence_confirmed', $delete_absent->code() );
		self::assertSame( '77', $delete_absent->hook_id() );
	}

	public function test_absent_rejects_non_absence_code(): void {
		$this->expectException( InvalidArgumentException::class );

		RepositoryWebhookOperationResult::absent( 'configured_pending_delivery' );
	}

	public function test_failed_partial_and_ambiguous_enforce_state_and_delivery_invariants(): void {
		$failed = RepositoryWebhookOperationResult::failed(
			'setup_compensated',
			'The unusable hook was removed.',
			'55',
			delivery: 'absent',
			observed_at: self::TIMESTAMP
		);
		self::assertFalse( $failed->succeeded() );
		self::assertFalse( $failed->confirms_absence() );
		self::assertSame( 'failed', $failed->state() );
		self::assertSame( 'absent', $failed->to_array()['delivery'] );

		$partial = RepositoryWebhookOperationResult::partial(
			'hook_still_present',
			'Remove the hook manually.',
			'55',
			observed_at: self::TIMESTAMP
		);
		self::assertSame( 'partial', $partial->state() );
		self::assertSame( 'unknown', $partial->to_array()['delivery'] );

		$ambiguous = RepositoryWebhookOperationResult::ambiguous(
			'setup_response_invalid',
			'Inspect the provider before retrying.',
			observed_at: self::TIMESTAMP
		);
		self::assertSame( 'ambiguous', $ambiguous->state() );
		self::assertSame( 'unknown', $ambiguous->to_array()['delivery'] );
	}

	#[DataProvider( 'invalid_failed_deliveries' )]
	public function test_failed_rejects_non_failure_delivery_states( string $delivery ): void {
		$this->expectException( InvalidArgumentException::class );

		RepositoryWebhookOperationResult::failed( 'permission_denied', delivery: $delivery );
	}

	/** @return array<string, array{string}> */
	public static function invalid_failed_deliveries(): array {
		return array(
			'configured_pending_delivery' => array( 'configured_pending_delivery' ),
			'verified'                    => array( 'verified' ),
			'unverified'                  => array( 'unverified' ),
		);
	}

	public function test_legacy_seven_argument_constructor_remains_compatible(): void {
		$result = new RepositoryWebhookOperationResult(
			'succeeded',
			'configured_pending_delivery',
			self::TIMESTAMP,
			'12',
			RepositoryWebhookOperationResult::configuration( 'matched', 'matched', 'matched', 'matched' ),
			'configured_pending_delivery',
			'Send a push delivery to verify.'
		);

		self::assertTrue( $result->succeeded() );
		self::assertSame( '12', $result->hook_id() );

		$at_cap = RepositoryWebhookOperationResult::failed( 'permission_denied', rtrim( str_repeat( 'ok ', 85 ) ) . '.', observed_at: self::TIMESTAMP );
		self::assertSame( 255, strlen( $at_cap->to_array()['remediation'] ) );

		$this->expectException( InvalidArgumentException::class );
		RepositoryWebhookOperationResult::failed( 'permission_denied', str_repeat( 'ok ', 86 ), observed_at: self::TIMESTAMP );
	}
}
