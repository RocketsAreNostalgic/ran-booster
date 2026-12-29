<?php
/**
 * Unit tests for StatelessWebhookLifecycleRunner v4 preflight, verbatim matching, mutation, and compensation flows.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider\Support;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RAN\RepositoryProvider\Support\OperationRefused;
use RAN\RepositoryProvider\Support\StatelessWebhookLifecycleRunner;

#[CoversClass( StatelessWebhookLifecycleRunner::class )]
final class StatelessWebhookLifecycleRunnerTest extends TestCase {

	private const CALLBACK  = 'https://site.example.test/?rest_route=/ran-booster/v1/webhook/example';
	private const SECRET    = '0123456789abcdef0123456789abcdef';
	private const TIMESTAMP = '2026-08-02T20:00:00Z';

	public function test_preflight_identity_mismatch_stops_before_listing_or_sending_secret(): void {
		$listed  = false;
		$created = false;
		$result  = $this->runner(
			confirm_repository: static fn (): string => 'repo-other',
			list_hooks: static function () use ( &$listed ): array {
				$listed = true;
				return array();
			},
			create_hook: static function () use ( &$created ): string {
				$created = true;
				return 'h-1';
			}
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );

		self::assert_outcome( $result, 'failed', 'repository_identity_mismatch' );
		self::assertFalse( $listed );
		self::assertFalse( $created );
	}

	public function test_preflight_normalizes_non_failed_provider_refusal_to_failed_state(): void {
		$result = $this->runner(
			confirm_repository: static fn (): RepositoryWebhookOperationResult => RepositoryWebhookOperationResult::ambiguous( 'assessment_unavailable', 'Try again.' )
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );

		self::assert_outcome( $result, 'failed', 'assessment_unavailable' );
	}

	public function test_callback_url_matching_is_strictly_byte_for_byte_without_normalization(): void {
		$result = $this->runner(
			list_hooks: fn (): array => array(
				$this->hook( '1', self::CALLBACK . '/' ),
				$this->hook( '2', strtoupper( self::CALLBACK ) ),
				$this->hook( '3', 'https://site.example.test:443/?rest_route=/ran-booster/v1/webhook/example' ),
			)
		)->check( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );

		self::assertTrue( $result->confirms_absence() );
		self::assertSame( 'hook_absent', $result->code() );
	}

	public function test_multiple_matching_hooks_fail_closed_with_matching_hooks_ambiguous(): void {
		$result = $this->runner(
			list_hooks: fn (): array => array(
				$this->hook( '1', self::CALLBACK ),
				$this->hook( '2', self::CALLBACK ),
			)
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );

		self::assert_outcome( $result, 'failed', 'matching_hooks_ambiguous' );
	}

	public function test_upsert_creates_verifies_readback_and_compensates_on_unreadable_readback(): void {
		$created = $this->runner(
			create_hook: static fn (): string => 'hook-10',
			read_hook: fn (): array => $this->hook( 'hook-10', self::CALLBACK )
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
		self::assertTrue( $created->succeeded() );
		self::assert_outcome( $created, 'succeeded', 'configured_pending_delivery', 'hook-10' );

		// Unreadable readback followed by successful compensating delete + confirmed absence.
		$read_calls   = 0;
		$delete_calls = 0;
		$compensated  = $this->runner(
			create_hook: static fn (): string => 'hook-11',
			read_hook: static function () use ( &$read_calls ): false|null {
				return 1 === ++$read_calls ? null : false;
			},
			delete_hook: static function () use ( &$delete_calls ): bool {
				++$delete_calls;
				return true;
			}
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );

		self::assertSame( 1, $delete_calls );
		self::assertSame( 2, $read_calls );
		self::assert_outcome( $compensated, 'failed', 'setup_compensated', delivery: 'absent' );

		// Incomplete compensation (delete fails or absence not confirmed) reports partial.
		$incomplete = $this->runner( create_hook: static fn (): string => 'hook-12' )
			->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );

		self::assert_outcome( $incomplete, 'partial', 'setup_compensation_incomplete' );
	}

	public function test_post_create_and_post_update_readback_exceptions_trigger_compensation_or_ambiguous(): void {
		// Post-create read_hook throws ProviderRequestFailed -> compensating delete still runs and confirms absence.
		$read_calls   = 0;
		$delete_calls = 0;
		$compensated  = $this->runner(
			create_hook: static fn (): string => 'hook-13',
			read_hook: static function () use ( &$read_calls ): false {
				return 1 === ++$read_calls ? throw new ProviderRequestFailed( new ProviderFailure( 'http_timeout' ) ) : false;
			},
			delete_hook: static function () use ( &$delete_calls ): bool {
				++$delete_calls;
				return true;
			}
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );

		self::assertSame( 1, $delete_calls );
		self::assertSame( 2, $read_calls );
		self::assert_outcome( $compensated, 'failed', 'setup_compensated', 'hook-13', 'absent' );

		// Post-create read_hook throws AND compensating delete throws -> partial instead of uncaught exception.
		$partial_on_delete_throw = $this->runner(
			create_hook: static fn (): string => 'hook-14',
			read_hook: self::fail_with( 'http_5xx', 502 ),
			delete_hook: self::fail_with( 'http_timeout' )
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
		self::assert_outcome( $partial_on_delete_throw, 'partial', 'setup_compensation_incomplete', 'hook-14' );

		// Post-create read_hook throws, delete succeeds, post-delete confirmation read_hook throws -> partial.
		$partial_on_confirm_throw = $this->runner(
			create_hook: static fn (): string => 'hook-15',
			read_hook: self::fail_with( 'http_timeout' )
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
		self::assert_outcome( $partial_on_confirm_throw, 'partial', 'setup_compensation_incomplete', 'hook-15' );

		// Post-update read_hook throws -> ambiguous rather than uncaught exception after remote mutation.
		$reconfigure_ambiguous = $this->runner(
			list_hooks: fn (): array => array( $this->hook( 'hook-16', self::CALLBACK ) ),
			read_hook: self::fail_with( 'http_timeout' )
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
		self::assert_outcome( $reconfigure_ambiguous, 'ambiguous', 'reconfigure_readback_unavailable', 'hook-16' );
	}

	public function test_upsert_repairs_existing_hook_and_handles_readback_mismatch(): void {
		$repaired = $this->runner(
			list_hooks: fn (): array => array( $this->hook( 'hook-20', self::CALLBACK, events: 'mismatched' ) ),
			read_hook: fn (): array => $this->hook( 'hook-20', self::CALLBACK )
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
		self::assertTrue( $repaired->succeeded() );
		self::assert_outcome( $repaired, 'succeeded', 'repaired_pending_delivery', 'hook-20' );

		$mismatched = $this->runner(
			list_hooks: fn (): array => array( $this->hook( 'hook-20', self::CALLBACK ) ),
			read_hook: fn (): array => $this->hook( 'hook-20', self::CALLBACK, active: 'mismatched' )
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
		self::assert_outcome( $mismatched, 'partial', 'configuration_readback_mismatch' );
	}

	public function test_check_reports_confirmed_drift_provider_extra_drift_and_unknown_failure(): void {
		foreach ( array(
			array( $this->hook( 'hook-30', self::CALLBACK ), 'configuration_confirmed' ),
			array( $this->hook( 'hook-30', self::CALLBACK, events: 'mismatched' ), 'configuration_drift' ),
			array( $this->hook( 'hook-30', self::CALLBACK, extra_state: 'mismatched' ), 'configuration_drift' ),
		) as [ $hook, $expected_code ] ) {
			$result = $this->runner( list_hooks: static fn (): array => array( $hook ) )
				->check( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
			self::assertTrue( $result->succeeded() );
			self::assertSame( $expected_code, $result->code() );
		}

		$unknown = $this->runner(
			list_hooks: fn (): array => array( $this->hook( 'hook-30', self::CALLBACK, content_type: 'unknown' ) )
		)->check( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assert_outcome( $unknown, 'failed', 'hook_readback_invalid' );
	}

	public function test_ping_fails_without_remote_calls_when_unsupported_and_validates_match_when_supported(): void {
		$preflight_called = false;
		$no_ping          = $this->runner(
			confirm_repository: static function () use ( &$preflight_called ): string {
				$preflight_called = true;
				return 'repo-100';
			}
		)->ping( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assert_outcome( $no_ping, 'failed', 'ping_unsupported' );
		self::assertFalse( $preflight_called );

		$absent_ping = $this->runner( ping_hook: static fn (): bool => true )
			->ping( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assertTrue( $absent_ping->confirms_absence() );
		self::assert_outcome( $absent_ping, 'succeeded', 'hook_absent', delivery: 'absent' );

		$ok_ping = $this->runner(
			list_hooks: fn (): array => array( $this->hook( 'hook-40', self::CALLBACK ) ),
			ping_hook: static fn (): bool => true
		)->ping( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assertTrue( $ok_ping->succeeded() );
		self::assert_outcome( $ok_ping, 'succeeded', 'ping_requested', delivery: 'unknown' );
	}

	public function test_delete_handles_already_absent_confirmed_removal_still_present_and_unreadable_readback(): void {
		$already_absent = $this->runner()->delete( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assertTrue( $already_absent->confirms_absence() );
		self::assertSame( 'absence_confirmed', $already_absent->code() );

		$list_calls = 0;
		$removed    = $this->runner(
			list_hooks: function ( string $repo, ?string $cred, bool $nothing_changed ) use ( &$list_calls ): array {
				unset( $repo, $cred );
				++$list_calls;
				return $nothing_changed ? array( $this->hook( 'hook-50', self::CALLBACK ) ) : array();
			}
		)->delete( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assertSame( 2, $list_calls );
		self::assertTrue( $removed->confirms_absence() );
		self::assertSame( 'hook-50', $removed->hook_id() );

		$still_present = $this->runner( list_hooks: fn (): array => array( $this->hook( 'hook-51', self::CALLBACK ) ) )
			->delete( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assert_outcome( $still_present, 'partial', 'hook_still_present' );

		$readback_failed = $this->runner(
			list_hooks: function ( string $repo, ?string $cred, bool $nothing_changed ): array|RepositoryWebhookOperationResult {
				unset( $repo, $cred );
				return $nothing_changed
					? array( $this->hook( 'hook-52', self::CALLBACK ) )
					: RepositoryWebhookOperationResult::ambiguous( 'http_timeout', 'The provider took too long.' );
			}
		)->delete( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assert_outcome( $readback_failed, 'ambiguous', 'remove_readback_unavailable' );
		self::assertStringContainsString( 'The provider took too long.', $readback_failed->to_array()['remediation'] );

		$readback_threw = $this->runner(
			list_hooks: function ( string $repo, ?string $cred, bool $nothing_changed ): array {
				unset( $repo, $cred );
				return $nothing_changed
					? array( $this->hook( 'hook-53', self::CALLBACK ) )
					: throw new ProviderRequestFailed( new ProviderFailure( 'http_timeout' ) );
			}
		)->delete( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assert_outcome( $readback_threw, 'ambiguous', 'remove_readback_unavailable', 'hook-53' );
	}

	public function test_operation_allowed_guard_aborts_before_remote_calls(): void {
		$runner = $this->runner( operation_allowed: static fn (): bool => false );

		$this->expectException( OperationRefused::class );
		$runner->check( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
	}

	public function test_catches_provider_request_failed_distinguishing_pre_mutation_4xx_vs_ambiguous_and_rethrows_operation_refused(): void {
		// Preflight ProviderRequestFailed -> failed with fixed safe remediation.
		$preflight = $this->runner( confirm_repository: self::fail_with( 'permission_denied', 403 ) )
			->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
		self::assert_outcome( $preflight, 'failed', 'permission_denied' );
		self::assertLessThanOrEqual( RepositoryWebhookOperationResult::MAX_REMEDIATION_BYTES, strlen( $preflight->to_array()['remediation'] ) );

		// Mutation clear 4xx host refusal -> failed so Core releases created signing secret.
		$refused = $this->runner( create_hook: self::fail_with( 'plan_feature_unavailable', 402 ) )
			->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
		self::assert_outcome( $refused, 'failed', 'plan_feature_unavailable' );

		// Mutation timeout / TLS recv error / 408 / 303 redirect / rate-limit / 5xx -> ambiguous so Core does not roll back a secret that may have been applied.
		foreach ( array(
			array( 'http_timeout', null ),
			array( 'http_timeout', 408 ),
			array( 'http_4xx_other', 408 ),
			array( 'tls_failed', null ),
			array( 'redirect_blocked', 303 ),
			array( 'rate_limited', 429 ),
			array( 'rate_limited_secondary', 403 ),
			array( 'http_5xx', 502 ),
			array( 'response_invalid', null ),
		) as [ $reason, $status ] ) {
			$ambiguous = $this->runner( create_hook: self::fail_with( $reason, $status ) )
				->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
			self::assert_outcome( $ambiguous, 'ambiguous', $reason, message: $reason );
		}

		// Invalid or explicit null extra_state fails closed as unknown (never configuration_confirmed).
		foreach ( array( 'mismatch', null ) as $invalid_extra_state ) {
			$invalid_extra = $this->runner(
				list_hooks: fn (): array => array( $this->hook( 'hook-99', self::CALLBACK ) + array( 'extra_state' => $invalid_extra_state ) )
			)->check( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
			self::assert_outcome( $invalid_extra, 'failed', 'hook_readback_invalid' );
		}

		// OperationRefused propagates past generic readback/compensation catches.
		$this->expectException( OperationRefused::class );
		$this->runner(
			create_hook: static fn (): string => 'hook-90',
			read_hook: static fn (): never => throw new OperationRefused( 'Operation revoked mid-readback.' )
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
	}

	public function test_pre_mutation_remediation_non_success_bypass_guard_and_404_410_readback_absence(): void {
		// Pre-mutation failures and definite pre-mutation transport refusals never say "Inspect the provider state before retrying."
		foreach ( array( 'dns_failed', 'blocked_by_site' ) as $reason ) {
			$pre_mutation = $this->runner( confirm_repository: self::fail_with( $reason ) )
				->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
			self::assertSame( 'failed', $pre_mutation->state(), $reason );
			self::assertStringContainsString( 'No webhook changes were made', $pre_mutation->to_array()['remediation'], $reason );
			self::assertStringNotContainsString( 'Inspect the provider state before retrying.', $pre_mutation->to_array()['remediation'], $reason );
		}

		// Mutation-stage http_timeout keeps ambiguous inspection guidance.
		$mutation_timeout = $this->runner( create_hook: self::fail_with( 'http_timeout' ) )
			->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
		self::assertSame( 'ambiguous', $mutation_timeout->state() );
		self::assertStringContainsString( 'Inspect the provider state before retrying.', $mutation_timeout->to_array()['remediation'] );

		// Mutation closure returning succeeded() cannot bypass runner-owned readback.
		$bypass_create = $this->runner(
			create_hook: static fn (): RepositoryWebhookOperationResult => RepositoryWebhookOperationResult::created( '42' )
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
		self::assert_outcome( $bypass_create, 'ambiguous', 'setup_failed_ambiguous' );

		// Read-only preamble closure returning succeeded() fails closed.
		$bypass_confirm = $this->runner(
			confirm_repository: static fn (): RepositoryWebhookOperationResult => RepositoryWebhookOperationResult::confirmed( '42' )
		)->check( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assert_outcome( $bypass_confirm, 'failed', 'operation_failed' );

		// Post-compensating-delete read_hook 404/410 confirms absence (setup_compensated); auth/server errors report partial (setup_compensation_incomplete).
		foreach ( array(
			array( 404, 'repository_not_found', 'failed', 'setup_compensated' ),
			array( 410, 'ref_not_found', 'failed', 'setup_compensated' ),
			array( 401, 'credential_rejected', 'partial', 'setup_compensation_incomplete' ),
			array( 403, 'permission_denied', 'partial', 'setup_compensation_incomplete' ),
			array( 500, 'http_5xx', 'partial', 'setup_compensation_incomplete' ),
		) as [ $status, $reason, $expected_state, $expected_code ] ) {
			$read_calls = 0;
			$result     = $this->runner(
				read_hook: static function () use ( &$read_calls, $status, $reason ): null {
					return 1 === ++$read_calls ? null : throw new ProviderRequestFailed( new ProviderFailure( $reason, $status ) );
				}
			)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
			self::assert_outcome( $result, $expected_state, $expected_code, message: $status . '/' . $reason );
		}
	}

	/**
	 * @return Closure(): never
	 */
	private static function fail_with( string $reason, ?int $http_status = null ): Closure {
		return static fn (): never => throw new ProviderRequestFailed( new ProviderFailure( $reason, $http_status ) );
	}

	private static function assert_outcome(
		RepositoryWebhookOperationResult $result,
		string $state,
		string $code,
		?string $hook_id = null,
		?string $delivery = null,
		string $message = ''
	): void {
		self::assertSame( $state, $result->state(), $message );
		self::assertSame( $code, $result->code(), $message );
		if ( null !== $hook_id ) {
			self::assertSame( $hook_id, $result->hook_id(), $message );
		}
		if ( null !== $delivery ) {
			self::assertSame( $delivery, $result->to_array()['delivery'], $message );
		}
	}

	/**
	 * @param 'matched'|'mismatched'|'unknown'|null $extra_state
	 * @return array{
	 *     id: ?string,
	 *     url: ?string,
	 *     configuration: array{endpoint: string, events: string, content_type: string, active: string},
	 *     extra_state?: 'matched'|'mismatched'|'unknown'
	 * }
	 */
	private function hook(
		?string $id,
		?string $url,
		string $events = 'matched',
		string $content_type = 'matched',
		string $active = 'matched',
		?string $extra_state = null
	): array {
		$record = array(
			'id'            => $id,
			'url'           => $url,
			'configuration' => RepositoryWebhookOperationResult::configuration( 'matched', $events, $content_type, $active ),
		);
		if ( null !== $extra_state ) {
			$record['extra_state'] = $extra_state;
		}

		return $record;
	}

	private function runner(
		?callable $confirm_repository = null,
		?callable $list_hooks = null,
		?callable $create_hook = null,
		?callable $read_hook = null,
		?callable $delete_hook = null,
		?callable $ping_hook = null,
		?callable $operation_allowed = null
	): StatelessWebhookLifecycleRunner {
		return new StatelessWebhookLifecycleRunner(
			$confirm_repository ?? static fn (): string => 'repo-100',
			$list_hooks ?? static fn (): array => array(),
			$create_hook ?? static fn (): string => 'hook-1',
			static fn (): bool => true,
			$read_hook ?? static fn (): null => null,
			$delete_hook ?? static fn (): bool => true,
			$ping_hook,
			$operation_allowed,
			static fn (): string => self::TIMESTAMP
		);
	}
}
