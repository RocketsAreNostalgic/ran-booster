<?php
/**
 * Unit tests for CoreSelfUpdateCheck CAS claiming, cooldowns, and completion observations.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\BeforeClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\WordPress\CoreSelfUpdateCheck;

/** Verifies CAS claim ownership, cooldown enforcement, completion observation, and secret-free error logging. */
final class CoreSelfUpdateCheckTest extends TestCase {
	use CapturesBoosterLog;

	#[BeforeClass]
	public static function load_shims(): void {
		require_once __DIR__ . '/CoreSelfUpdateCheckWordPressFunctions.php';
	}

	#[Before]
	protected function prepare(): void {
		CoreSelfUpdateTestFixtures::reset_check_state();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The isolated process supplies the database double required by the production CAS boundary.
		$GLOBALS['wpdb'] = CoreSelfUpdateTestFixtures::cas_wpdb();
	}

	#[After]
	protected function restore(): void {
		unset( $GLOBALS['wpdb'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_policy_claims_cooldowns_and_orchestration_failures(): void {
		// Disabled policy skips before refresh or orchestration.
		$target = CoreSelfUpdateTestFixtures::target();
		$runs   = 0;
		$this->assert_result(
			$this->make_check(
				$target,
				allowed: static fn (): bool => false,
				update_plugins: static function () use ( &$runs ): void {
					++$runs;
				}
			),
			'skipped',
			'native_discovery_disabled'
		);
		self::assertSame( array( 0, 0 ), array( $target->refreshes, $runs ) );

		// Persists success only from matching completed event and keeps it after an unobserved failure.
		CoreSelfUpdateTestFixtures::reset_check_state();
		$times = array( 1000, 1025 );
		$check = $this->make_check(
			update_plugins: static fn () => CoreSelfUpdateTestFixtures::dispatch_events( array( CoreSelfUpdateTestFixtures::start_event( 'b', 'theme' ), CoreSelfUpdateTestFixtures::start_event() ), array( CoreSelfUpdateTestFixtures::completion_event() ) ),
			clock: static function () use ( &$times ): int {
				return (int) ( array_shift( $times ) ?? 1025 );
			}
		);
		$this->assert_result( $check, 'success', 'no_candidates' );
		self::assertSame( 1025, $check->diagnostics()['last_successful_check'] );
		$second = $this->make_check( clock: static fn (): int => 1400 );
		$this->assert_result( $second, 'unknown', 'check_not_observed' );
		self::assertSame( 1025, $second->diagnostics()['last_successful_check'] );

		// Current claim blocks a concurrent check and an expired claim can be recovered.
		CoreSelfUpdateTestFixtures::reset_check_state();
		CoreSelfUpdateTestFixtures::seed_option(
			array(
				'claim'      => str_repeat( 'a', 32 ),
				'claimed_at' => 1000,
			)
		);
		self::assertSame( 'cooldown_active', $this->make_check( clock: static fn (): int => 1100 )->check()['code'] );
		self::assertSame( 'check_not_observed', $this->make_check( clock: static fn (): int => 1121 )->check()['code'] );

		// Unrelated start does not erase the Core observation and cooldown blocks a second request.
		CoreSelfUpdateTestFixtures::reset_check_state();
		$check = $this->make_check(
			update_plugins: static fn () => CoreSelfUpdateTestFixtures::dispatch_events( array( CoreSelfUpdateTestFixtures::start_event(), CoreSelfUpdateTestFixtures::start_event( 'b', 'plugin', 'other', 'other/other.php' ) ), array( CoreSelfUpdateTestFixtures::completion_event() ) )
		);
		self::assertSame( array( 'success', 'cooldown_active' ), array( $check->check()['outcome'], $check->check()['code'] ) );

		// Failed CAS write reports claim_unavailable.
		CoreSelfUpdateTestFixtures::reset_check_state();
		$GLOBALS['ran_booster_core_check_write_fails'] = true;
		$this->assert_result( $this->make_check(), 'failed', 'claim_unavailable' );

		// Policy change during orchestration prevents persisting a success.
		CoreSelfUpdateTestFixtures::reset_check_state();
		$allowed = true;
		$check   = $this->make_check(
			allowed: static function () use ( &$allowed ): bool {
				return $allowed;
			},
			update_plugins: static function () use ( &$allowed ): void {
				CoreSelfUpdateTestFixtures::dispatch_events( array( CoreSelfUpdateTestFixtures::start_event() ) );
				$allowed = false;
				CoreSelfUpdateTestFixtures::dispatch_events( array(), array( CoreSelfUpdateTestFixtures::completion_event() ) );
			}
		);
		$this->assert_result( $check, 'skipped', 'native_discovery_disabled' );
		self::assertNull( $check->diagnostics()['last_successful_check'] );

		// Stale claim cannot finalize after another request replaces it.
		CoreSelfUpdateTestFixtures::reset_check_state();
		$this->assert_result(
			$this->make_check(
				update_plugins: static function (): void {
					CoreSelfUpdateTestFixtures::dispatch_events( array( CoreSelfUpdateTestFixtures::start_event() ), array( CoreSelfUpdateTestFixtures::completion_event() ) );
					CoreSelfUpdateTestFixtures::seed_option(
						array(
							'claim'      => str_repeat( 'b', 32 ),
							'claimed_at' => 1000,
						)
					);
				}
			),
			'unknown',
			'claim_lost'
		);

		// Orchestration exception logs secret-free structured metadata and finishes as failed.
		CoreSelfUpdateTestFixtures::reset_check_state();
		$this->start_log_capture();
		try {
			$this->assert_result( $this->make_check( update_plugins: static fn (): never => throw new \RuntimeException( 'ghp_secret_orchestration_failure_1234567890' ) ), 'failed', 'orchestration_failed' );
			$lines = $this->captured_log_lines();
			self::assertCount( 1, $lines );
			foreach ( array( '"operation":"core_self_update_check"', '"step":"core_self_update_orchestration"', '"exception_class":"RuntimeException"' ) as $fragment ) {
				self::assertStringContainsString( $fragment, $lines[0] );
			}
			self::assertStringNotContainsString( 'ghp_secret_orchestration_failure', $lines[0] );
		} finally {
			$this->stop_log_capture();
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_completion_validation_codes_and_failure_causes(): void {
		$secret = sprintf( '%s %s%s', 'Bearer', 'core_canary_', str_repeat( 'x', 20 ) );
		$cases  = array(
			'rejected admission'         => array( 'rejected', 'candidate_rejected', 'candidate_admission_rejected', null, 'rejected', 'candidate_admission_rejected', false ),
			'invalid list'               => array( 'failed', 'candidate_invalid', 'candidate_list_invalid', null, 'failed', 'candidate_list_invalid', false ),
			'not newer'                  => array( 'succeeded', 'no_newer_candidate', 'candidate_not_newer', null, 'success', 'candidate_not_newer', true ),
			'unlisted code'              => array( 'rejected', 'candidate_rejected', 'unlisted_validation_code', null, 'rejected', 'candidate_rejected', false ),
			'not modified'               => array( 'skipped', 'not_modified', null, 'not_modified', 'success', 'not_modified', true ),
			'secondary rate limit'       => array( 'failed', 'rate_limited', null, 'rate_limited_secondary', 'failed', 'rate_limited', false ),
			'operation rate limit'       => array( 'failed', 'operation_failed', null, 'rate_limited', 'failed', 'rate_limited', false ),
			'credential unavailable'     => array( 'failed', 'credential_unavailable', null, 'credential_resolver_failed', 'failed', 'credential_unavailable', false ),
			'repository access 404'      => array( 'failed', 'repository_access_unavailable', null, 'http_404', 'failed', 'repository_access_unavailable', false ),
			'search exhausted'           => array( 'failed', 'search_exhausted', null, 'search_exhausted', 'failed', 'search_exhausted', false ),
			'operation timeout'          => array( 'failed', 'operation_failed', null, 'http_timeout', 'failed', 'operation_failed', false ),
			'hostile reason with secret' => array( 'failed', 'hostile ' . $secret, null, null, 'unknown', 'check_not_observed', false ),
		);

		$now = 1000;
		foreach ( $cases as $label => [ $status, $reason, $validation_code, $fault_reason, $expected_outcome, $expected_code, $records_success ] ) {
			CoreSelfUpdateTestFixtures::reset_check_state();
			$now        += 400;
			$is_val_case = null !== $validation_code;
			$payload     = CoreSelfUpdateTestFixtures::completion_event(
				status: $status,
				reason: $reason,
				overrides: array(
					'relationship'              => $is_val_case ? ( 'succeeded' === $status ? 'same' : 'newer' ) : null,
					'installed_version'         => '1.0.0',
					'candidate_version'         => $is_val_case ? '1.0.0' : null,
					'offered_version'           => null,
					'candidate_validation_code' => $validation_code,
					'rejections'                => array(),
					'fault'                     => null === $fault_reason ? null : array(
						'code'   => $reason,
						'reason' => $fault_reason,
						'detail' => $secret,
					),
				)
			);
			$check       = $this->make_check(
				update_plugins: static fn () => CoreSelfUpdateTestFixtures::dispatch_events( array( CoreSelfUpdateTestFixtures::start_event() ), array( $payload ) ),
				clock: static fn (): int => $now
			);
			$this->assert_result( $check, $expected_outcome, $expected_code, $label );
			$diagnostics = $check->diagnostics();
			self::assertSame( array( $expected_outcome, $expected_code, $records_success ? $now : null ), array( $diagnostics['last_outcome'], $diagnostics['last_code'], $diagnostics['last_successful_check'] ), $label );
			self::assertStringNotContainsString( $secret, (string) ( $GLOBALS['ran_booster_core_check_options'][ CoreSelfUpdateCheck::OPTION_NAME ] ?? '' ), $label );
		}
	}

	private function assert_result( CoreSelfUpdateCheck $check, string $outcome, string $code, string $message = '' ): void {
		self::assertSame(
			array(
				'outcome' => $outcome,
				'code'    => $code,
			),
			$check->check(),
			$message
		);
	}

	/**
	 * @param (callable(): bool)|null $allowed
	 * @param (callable(): void)|null $update_plugins
	 * @param (callable(): int)|null  $clock
	 */
	private function make_check( ?RepositoryReleaseNativeTarget $target = null, ?callable $allowed = null, ?callable $update_plugins = null, ?callable $clock = null ): CoreSelfUpdateCheck {
		return new CoreSelfUpdateCheck(
			$target ?? CoreSelfUpdateTestFixtures::target(),
			$allowed ?? static fn (): bool => true,
			'ran-booster/ran-booster.php',
			'stable',
			$update_plugins ?? static function (): void {},
			$clock ?? static fn (): int => 1000
		);
	}
}
