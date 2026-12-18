<?php
/**
 * Unit tests for StatelessWebhookLifecycleRunner v4 preflight, verbatim matching, mutation, and compensation flows.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider\Support;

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
		$runner  = $this->runner(
			confirm_repository: static fn (): string => 'repo-other',
			list_hooks: static function () use ( &$listed ): array {
				$listed = true;
				return array();
			},
			create_hook: static function () use ( &$created ): string {
				$created = true;
				return 'h-1';
			}
		);

		$result = $runner->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );

		self::assertSame( 'failed', $result->state() );
		self::assertSame( 'repository_identity_mismatch', $result->code() );
		self::assertFalse( $listed );
		self::assertFalse( $created );
	}

	public function test_preflight_normalizes_non_failed_provider_refusal_to_failed_state(): void {
		$runner = $this->runner(
			confirm_repository: static fn (): RepositoryWebhookOperationResult => RepositoryWebhookOperationResult::ambiguous( 'assessment_unavailable', 'Try again.' )
		);

		$result = $runner->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );

		self::assertSame( 'failed', $result->state() );
		self::assertSame( 'assessment_unavailable', $result->code() );
	}

	public function test_callback_url_matching_is_strictly_byte_for_byte_without_normalization(): void {
		$runner = $this->runner(
			list_hooks: fn (): array => array(
				$this->hook( '1', self::CALLBACK . '/' ),
				$this->hook( '2', strtoupper( self::CALLBACK ) ),
				$this->hook( '3', 'https://site.example.test:443/?rest_route=/ran-booster/v1/webhook/example' ),
			)
		);

		$result = $runner->check( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );

		self::assertTrue( $result->confirms_absence() );
		self::assertSame( 'hook_absent', $result->code() );
	}

	public function test_multiple_matching_hooks_fail_closed_with_matching_hooks_ambiguous(): void {
		$runner = $this->runner(
			list_hooks: fn (): array => array(
				$this->hook( '1', self::CALLBACK ),
				$this->hook( '2', self::CALLBACK ),
			)
		);

		$result = $runner->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );

		self::assertSame( 'failed', $result->state() );
		self::assertSame( 'matching_hooks_ambiguous', $result->code() );
	}

	public function test_upsert_creates_verifies_readback_and_compensates_on_unreadable_readback(): void {
		$runner = $this->runner(
			list_hooks: static fn (): array => array(),
			create_hook: static fn (): string => 'hook-10',
			read_hook: fn (): array => $this->hook( 'hook-10', self::CALLBACK )
		);

		$created = $runner->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
		self::assertTrue( $created->succeeded() );
		self::assertSame( 'configured_pending_delivery', $created->code() );
		self::assertSame( 'hook-10', $created->hook_id() );

		// Unreadable readback followed by successful compensating delete + confirmed absence.
		$read_calls   = 0;
		$delete_calls = 0;
		$compensated  = $this->runner(
			list_hooks: static fn (): array => array(),
			create_hook: static fn (): string => 'hook-11',
			read_hook: static function () use ( &$read_calls ): false|null {
				++$read_calls;
				return 1 === $read_calls ? null : false;
			},
			delete_hook: static function () use ( &$delete_calls ): bool {
				++$delete_calls;
				return true;
			}
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );

		self::assertSame( 1, $delete_calls );
		self::assertSame( 2, $read_calls );
		self::assertSame( 'failed', $compensated->state() );
		self::assertSame( 'setup_compensated', $compensated->code() );
		self::assertSame( 'absent', $compensated->to_array()['delivery'] );

		// Incomplete compensation (delete fails or absence not confirmed) reports partial.
		$incomplete = $this->runner(
			list_hooks: static fn (): array => array(),
			create_hook: static fn (): string => 'hook-12',
			read_hook: static fn (): null => null,
			delete_hook: static fn (): bool => true
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );

		self::assertSame( 'partial', $incomplete->state() );
		self::assertSame( 'setup_compensation_incomplete', $incomplete->code() );
	}

	public function test_post_create_and_post_update_readback_exceptions_trigger_compensation_or_ambiguous(): void {
		// Post-create read_hook throws ProviderRequestFailed -> compensating delete still runs and confirms absence.
		$read_calls   = 0;
		$delete_calls = 0;
		$compensated  = $this->runner(
			list_hooks: static fn (): array => array(),
			create_hook: static fn (): string => 'hook-13',
			read_hook: static function () use ( &$read_calls ): false {
				++$read_calls;
				if ( 1 === $read_calls ) {
					throw new ProviderRequestFailed( new ProviderFailure( 'http_timeout' ) );
				}
				return false;
			},
			delete_hook: static function () use ( &$delete_calls ): bool {
				++$delete_calls;
				return true;
			}
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );

		self::assertSame( 1, $delete_calls );
		self::assertSame( 2, $read_calls );
		self::assertSame( 'failed', $compensated->state() );
		self::assertSame( 'setup_compensated', $compensated->code() );
		self::assertSame( 'hook-13', $compensated->hook_id() );
		self::assertSame( 'absent', $compensated->to_array()['delivery'] );

		// Post-create read_hook throws AND compensating delete throws -> partial instead of uncaught exception.
		$partial_on_delete_throw = $this->runner(
			list_hooks: static fn (): array => array(),
			create_hook: static fn (): string => 'hook-14',
			read_hook: static function (): never {
				throw new ProviderRequestFailed( new ProviderFailure( 'http_5xx', 502 ) );
			},
			delete_hook: static function (): never {
				throw new ProviderRequestFailed( new ProviderFailure( 'http_timeout' ) );
			}
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );

		self::assertSame( 'partial', $partial_on_delete_throw->state() );
		self::assertSame( 'setup_compensation_incomplete', $partial_on_delete_throw->code() );
		self::assertSame( 'hook-14', $partial_on_delete_throw->hook_id() );

		// Post-create read_hook throws, delete succeeds, post-delete confirmation read_hook throws -> partial.
		$partial_on_confirm_throw = $this->runner(
			list_hooks: static fn (): array => array(),
			create_hook: static fn (): string => 'hook-15',
			read_hook: static function (): never {
				throw new ProviderRequestFailed( new ProviderFailure( 'http_timeout' ) );
			},
			delete_hook: static fn (): bool => true
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );

		self::assertSame( 'partial', $partial_on_confirm_throw->state() );
		self::assertSame( 'setup_compensation_incomplete', $partial_on_confirm_throw->code() );
		self::assertSame( 'hook-15', $partial_on_confirm_throw->hook_id() );

		// Post-update read_hook throws -> ambiguous rather than uncaught exception after remote mutation.
		$reconfigure_ambiguous = $this->runner(
			list_hooks: fn (): array => array( $this->hook( 'hook-16', self::CALLBACK ) ),
			update_hook: static fn (): bool => true,
			read_hook: static function (): never {
				throw new ProviderRequestFailed( new ProviderFailure( 'http_timeout' ) );
			}
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );

		self::assertSame( 'ambiguous', $reconfigure_ambiguous->state() );
		self::assertSame( 'reconfigure_readback_unavailable', $reconfigure_ambiguous->code() );
		self::assertSame( 'hook-16', $reconfigure_ambiguous->hook_id() );
	}

	public function test_upsert_repairs_existing_hook_and_handles_readback_mismatch(): void {
		$repaired = $this->runner(
			list_hooks: fn (): array => array( $this->hook( 'hook-20', self::CALLBACK, events: 'mismatched' ) ),
			update_hook: static fn (): bool => true,
			read_hook: fn (): array => $this->hook( 'hook-20', self::CALLBACK )
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );

		self::assertTrue( $repaired->succeeded() );
		self::assertSame( 'repaired_pending_delivery', $repaired->code() );
		self::assertSame( 'hook-20', $repaired->hook_id() );

		$mismatched = $this->runner(
			list_hooks: fn (): array => array( $this->hook( 'hook-20', self::CALLBACK ) ),
			update_hook: static fn (): bool => true,
			read_hook: fn (): array => $this->hook( 'hook-20', self::CALLBACK, active: 'mismatched' )
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );

		self::assertSame( 'partial', $mismatched->state() );
		self::assertSame( 'configuration_readback_mismatch', $mismatched->code() );
	}

	public function test_check_reports_confirmed_drift_provider_extra_drift_and_unknown_failure(): void {
		$confirmed = $this->runner(
			list_hooks: fn (): array => array( $this->hook( 'hook-30', self::CALLBACK ) )
		)->check( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assertTrue( $confirmed->succeeded() );
		self::assertSame( 'configuration_confirmed', $confirmed->code() );

		$drift = $this->runner(
			list_hooks: fn (): array => array( $this->hook( 'hook-30', self::CALLBACK, events: 'mismatched' ) )
		)->check( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assertTrue( $drift->succeeded() );
		self::assertSame( 'configuration_drift', $drift->code() );

		$extra_drift = $this->runner(
			list_hooks: fn (): array => array( $this->hook( 'hook-30', self::CALLBACK, extra_state: 'mismatched' ) )
		)->check( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assertTrue( $extra_drift->succeeded() );
		self::assertSame( 'configuration_drift', $extra_drift->code() );

		$unknown = $this->runner(
			list_hooks: fn (): array => array( $this->hook( 'hook-30', self::CALLBACK, content_type: 'unknown' ) )
		)->check( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assertSame( 'failed', $unknown->state() );
		self::assertSame( 'hook_readback_invalid', $unknown->code() );
	}

	public function test_ping_fails_without_remote_calls_when_unsupported_and_validates_match_when_supported(): void {
		$preflight_called = false;
		$unsupported      = $this->runner(
			confirm_repository: static function () use ( &$preflight_called ): string {
				$preflight_called = true;
				return 'repo-100';
			},
			ping_hook: null
		);

		$no_ping = $unsupported->ping( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assertSame( 'failed', $no_ping->state() );
		self::assertSame( 'ping_unsupported', $no_ping->code() );
		self::assertFalse( $preflight_called );

		$absent_ping = $this->runner(
			list_hooks: static fn (): array => array(),
			ping_hook: static fn (): bool => true
		)->ping( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assertTrue( $absent_ping->confirms_absence() );
		self::assertSame( 'succeeded', $absent_ping->state() );
		self::assertSame( 'hook_absent', $absent_ping->code() );
		self::assertSame( 'absent', $absent_ping->to_array()['delivery'] );

		$ok_ping = $this->runner(
			list_hooks: fn (): array => array( $this->hook( 'hook-40', self::CALLBACK ) ),
			ping_hook: static fn (): bool => true
		)->ping( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assertTrue( $ok_ping->succeeded() );
		self::assertSame( 'ping_requested', $ok_ping->code() );
		self::assertSame( 'unknown', $ok_ping->to_array()['delivery'] );
	}

	public function test_delete_handles_already_absent_confirmed_removal_still_present_and_unreadable_readback(): void {
		$already_absent = $this->runner(
			list_hooks: static fn (): array => array()
		)->delete( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assertTrue( $already_absent->confirms_absence() );
		self::assertSame( 'absence_confirmed', $already_absent->code() );

		$list_calls = 0;
		$removed    = $this->runner(
			list_hooks: function ( string $repo, ?string $cred, bool $nothing_changed ) use ( &$list_calls ): array {
				unset( $repo, $cred );
				++$list_calls;
				return $nothing_changed ? array( $this->hook( 'hook-50', self::CALLBACK ) ) : array();
			},
			delete_hook: static fn (): bool => true
		)->delete( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assertSame( 2, $list_calls );
		self::assertTrue( $removed->confirms_absence() );
		self::assertSame( 'hook-50', $removed->hook_id() );

		$still_present = $this->runner(
			list_hooks: fn (): array => array( $this->hook( 'hook-51', self::CALLBACK ) ),
			delete_hook: static fn (): bool => true
		)->delete( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assertSame( 'partial', $still_present->state() );
		self::assertSame( 'hook_still_present', $still_present->code() );

		$readback_failed = $this->runner(
			list_hooks: function ( string $repo, ?string $cred, bool $nothing_changed ): array|RepositoryWebhookOperationResult {
				unset( $repo, $cred );
				return $nothing_changed
					? array( $this->hook( 'hook-52', self::CALLBACK ) )
					: RepositoryWebhookOperationResult::ambiguous( 'http_timeout', 'The provider took too long.' );
			},
			delete_hook: static fn (): bool => true
		)->delete( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assertSame( 'ambiguous', $readback_failed->state() );
		self::assertSame( 'remove_readback_unavailable', $readback_failed->code() );
		self::assertStringContainsString( 'The provider took too long.', $readback_failed->to_array()['remediation'] );

		$readback_threw = $this->runner(
			list_hooks: function ( string $repo, ?string $cred, bool $nothing_changed ): array {
				unset( $repo, $cred );
				if ( $nothing_changed ) {
					return array( $this->hook( 'hook-53', self::CALLBACK ) );
				}
				throw new ProviderRequestFailed( new ProviderFailure( 'http_timeout' ) );
			},
			delete_hook: static fn (): bool => true
		)->delete( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assertSame( 'ambiguous', $readback_threw->state() );
		self::assertSame( 'remove_readback_unavailable', $readback_threw->code() );
		self::assertSame( 'hook-53', $readback_threw->hook_id() );
	}

	public function test_operation_allowed_guard_aborts_before_remote_calls(): void {
		$runner = $this->runner( operation_allowed: static fn (): bool => false );

		$this->expectException( OperationRefused::class );
		$runner->check( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
	}

	public function test_catches_provider_request_failed_distinguishing_pre_mutation_4xx_vs_ambiguous_and_rethrows_operation_refused(): void {
		// Preflight ProviderRequestFailed -> failed with fixed safe remediation.
		$preflight = $this->runner(
			confirm_repository: static function (): never {
				throw new ProviderRequestFailed( new ProviderFailure( 'permission_denied', 403 ) );
			}
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
		self::assertSame( 'failed', $preflight->state() );
		self::assertSame( 'permission_denied', $preflight->code() );
		self::assertLessThanOrEqual( RepositoryWebhookOperationResult::MAX_REMEDIATION_BYTES, strlen( $preflight->to_array()['remediation'] ) );

		// Mutation clear 4xx host refusal -> failed so Core releases created signing secret.
		$refused = $this->runner(
			create_hook: static function (): never {
				throw new ProviderRequestFailed( new ProviderFailure( 'plan_feature_unavailable', 402 ) );
			}
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
		self::assertSame( 'failed', $refused->state() );
		self::assertSame( 'plan_feature_unavailable', $refused->code() );

		// Mutation timeout / TLS recv error / 408 / 303 redirect / rate-limit / 5xx -> ambiguous so Core does not roll back a secret that may have been applied.
		foreach ( array(
			new ProviderFailure( 'http_timeout' ),
			new ProviderFailure( 'http_timeout', 408 ),
			new ProviderFailure( 'http_4xx_other', 408 ),
			new ProviderFailure( 'tls_failed' ),
			new ProviderFailure( 'redirect_blocked', 303 ),
			new ProviderFailure( 'rate_limited', 429 ),
			new ProviderFailure( 'rate_limited_secondary', 403 ),
			new ProviderFailure( 'http_5xx', 502 ),
			new ProviderFailure( 'response_invalid' ),
		) as $failure ) {
			$ambiguous = $this->runner(
				create_hook: static function () use ( $failure ): never {
					throw new ProviderRequestFailed( $failure );
				}
			)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
			self::assertSame( 'ambiguous', $ambiguous->state(), $failure->reason );
			self::assertSame( $failure->reason, $ambiguous->code() );
		}

		// Invalid or explicit null extra_state fails closed as unknown (never configuration_confirmed).
		foreach ( array( 'mismatch', null ) as $invalid_extra_state ) {
			$invalid_extra = $this->runner(
				list_hooks: fn (): array => array(
					array(
						'id'            => 'hook-99',
						'url'           => self::CALLBACK,
						'configuration' => RepositoryWebhookOperationResult::configuration( 'matched', 'matched', 'matched', 'matched' ),
						'extra_state'   => $invalid_extra_state,
					),
				)
			)->check( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
			self::assertSame( 'failed', $invalid_extra->state() );
			self::assertSame( 'hook_readback_invalid', $invalid_extra->code() );
		}

		// OperationRefused propagates past generic readback/compensation catches.
		$this->expectException( OperationRefused::class );
		$this->runner(
			list_hooks: static fn (): array => array(),
			create_hook: static fn (): string => 'hook-90',
			read_hook: static function (): never {
				throw new OperationRefused( 'Operation revoked mid-readback.' );
			}
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
	}

	public function test_pre_mutation_remediation_non_success_bypass_guard_and_404_410_readback_absence(): void {
		// Pre-mutation failures and definite pre-mutation transport refusals never say "Inspect the provider state before retrying."
		foreach ( array( 'dns_failed', 'blocked_by_site' ) as $reason ) {
			$pre_mutation = $this->runner(
				confirm_repository: static function () use ( $reason ): never {
					throw new ProviderRequestFailed( new ProviderFailure( $reason ) );
				}
			)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
			self::assertSame( 'failed', $pre_mutation->state(), $reason );
			self::assertStringContainsString( 'No webhook changes were made', $pre_mutation->to_array()['remediation'], $reason );
			self::assertStringNotContainsString( 'Inspect the provider state before retrying.', $pre_mutation->to_array()['remediation'], $reason );
		}

		// Mutation-stage http_timeout keeps ambiguous inspection guidance.
		$mutation_timeout = $this->runner(
			create_hook: static function (): never {
				throw new ProviderRequestFailed( new ProviderFailure( 'http_timeout' ) );
			}
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
		self::assertSame( 'ambiguous', $mutation_timeout->state() );
		self::assertStringContainsString( 'Inspect the provider state before retrying.', $mutation_timeout->to_array()['remediation'] );

		// Mutation closure returning succeeded() cannot bypass runner-owned readback.
		$bypass_create = $this->runner(
			create_hook: static fn (): RepositoryWebhookOperationResult => RepositoryWebhookOperationResult::created( '42' )
		)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
		self::assertSame( 'ambiguous', $bypass_create->state() );
		self::assertSame( 'setup_failed_ambiguous', $bypass_create->code() );

		// Read-only preamble closure returning succeeded() fails closed.
		$bypass_confirm = $this->runner(
			confirm_repository: static fn (): RepositoryWebhookOperationResult => RepositoryWebhookOperationResult::confirmed( '42' )
		)->check( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1' );
		self::assertSame( 'failed', $bypass_confirm->state() );
		self::assertSame( 'operation_failed', $bypass_confirm->code() );

		// Post-compensating-delete read_hook 404 or default BoundedHttpClient 410 (ref_not_found) confirms absence -> setup_compensated.
		foreach ( array(
			array( 404, 'repository_not_found' ),
			array( 410, 'ref_not_found' ),
		) as [ $status, $reason ] ) {
			$read_calls  = 0;
			$compensated = $this->runner(
				create_hook: static fn (): string => 'hook-comp',
				read_hook: static function () use ( &$read_calls, $status, $reason ): ?array {
					++$read_calls;
					if ( 1 === $read_calls ) {
						return null;
					}
					throw new ProviderRequestFailed( new ProviderFailure( $reason, $status ) );
				},
				delete_hook: static fn (): bool => true
			)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
			self::assertSame( 'failed', $compensated->state(), $status . '/' . $reason );
			self::assertSame( 'setup_compensated', $compensated->code(), $status . '/' . $reason );
		}

		// Auth/server errors on post-compensating-delete readback never confirm absence -> setup_compensation_incomplete.
		foreach ( array(
			array( 401, 'credential_rejected' ),
			array( 403, 'permission_denied' ),
			array( 500, 'http_5xx' ),
		) as [ $status, $reason ] ) {
			$read_calls = 0;
			$incomplete = $this->runner(
				create_hook: static fn (): string => 'hook-inc',
				read_hook: static function () use ( &$read_calls, $status, $reason ): ?array {
					++$read_calls;
					if ( 1 === $read_calls ) {
						return null;
					}
					throw new ProviderRequestFailed( new ProviderFailure( $reason, $status ) );
				},
				delete_hook: static fn (): bool => true
			)->upsert( 'repo-100', 'acme/plugin', self::CALLBACK, 'cred-1', self::SECRET );
			self::assertSame( 'partial', $incomplete->state(), $status . '/' . $reason );
			self::assertSame( 'setup_compensation_incomplete', $incomplete->code(), $status . '/' . $reason );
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
		?callable $update_hook = null,
		?callable $read_hook = null,
		?callable $delete_hook = null,
		?callable $ping_hook = null,
		?callable $operation_allowed = null
	): StatelessWebhookLifecycleRunner {
		return new StatelessWebhookLifecycleRunner(
			$confirm_repository ?? static fn (): string => 'repo-100',
			$list_hooks ?? static fn (): array => array(),
			$create_hook ?? static fn (): string => 'hook-1',
			$update_hook ?? static fn (): bool => true,
			$read_hook ?? static fn (): null => null,
			$delete_hook ?? static fn (): bool => true,
			$ping_hook,
			$operation_allowed,
			static fn (): string => self::TIMESTAMP
		);
	}
}
