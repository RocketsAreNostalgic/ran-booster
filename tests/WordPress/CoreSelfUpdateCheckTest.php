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
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;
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
		$this->reset_state();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The isolated process supplies the database double required by the production CAS boundary.
		$GLOBALS['wpdb'] = new class() {
			public string $options    = 'wp_options';
			public string $last_error = '';
			/** @var array<string, array{0: string, 1: array<int|string, mixed>}> */
			private array $prepared = array();

			public function prepare( string $query, mixed ...$arguments ): string {
				$key                    = 'prepared:' . count( $this->prepared );
				$this->prepared[ $key ] = array( $query, $arguments );
				return $key;
			}

			public function query( string $prepared ): int {
				TestCase::assertArrayHasKey( $prepared, $this->prepared, 'Unprepared query.' );
				[ $query, $arguments ] = $this->prepared[ $prepared ];
				if ( $GLOBALS['ran_booster_core_check_write_fails'] ) {
					return 0;
				}
				if ( str_starts_with( $query, 'INSERT' ) ) {
					[ $table, $name, $new ] = $arguments;
					if ( $this->options !== $table || isset( $GLOBALS['ran_booster_core_check_options'][ $name ] ) ) {
						return 0;
					}
					$GLOBALS['ran_booster_core_check_options'][ $name ] = $new;
					return 1;
				}
				[ $table, $new, $name, $old ] = $arguments;
				if ( $this->options !== $table || ( $GLOBALS['ran_booster_core_check_options'][ $name ] ?? null ) !== $old ) {
					return 0;
				}
				$GLOBALS['ran_booster_core_check_options'][ $name ] = $new;
				return 1;
			}
		};
	}

	#[After]
	protected function restore(): void {
		unset( $GLOBALS['wpdb'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_policy_claims_cooldowns_and_orchestration_failures(): void {
		// Disabled policy skips before refresh or orchestration.
		$target = $this->target();
		$runs   = 0;
		$check  = $this->make_check(
			$target,
			allowed: static fn (): bool => false,
			update_plugins: static function () use ( &$runs ): void {
				++$runs;
			}
		);
		self::assertSame(
			array(
				'outcome' => 'skipped',
				'code'    => 'native_discovery_disabled',
			),
			$check->check()
		);
		self::assertSame( 0, $target->refreshes );
		self::assertSame( 0, $runs );

		// Persists success only from matching completed event and keeps it after an unobserved failure.
		$this->reset_state();
		$times = array( 1000, 1025 );
		$clock = static function () use ( &$times ): int {
			$time = array_shift( $times );
			return is_int( $time ) ? $time : 1025;
		};
		$check = $this->make_check(
			update_plugins: static fn () => self::dispatch_events( array( self::start( 'b', 'theme' ), self::start() ), array( self::completion() ) ),
			clock: $clock
		);
		self::assertSame(
			array(
				'outcome' => 'success',
				'code'    => 'no_candidates',
			),
			$check->check()
		);
		self::assertSame( 1025, $check->diagnostics()['last_successful_check'] );
		$second = $this->make_check( clock: static fn (): int => 1400 );
		self::assertSame(
			array(
				'outcome' => 'unknown',
				'code'    => 'check_not_observed',
			),
			$second->check()
		);
		self::assertSame( 1025, $second->diagnostics()['last_successful_check'] );

		// Current claim blocks a concurrent check and an expired claim can be recovered.
		$this->reset_state();
		$this->seed_claim( str_repeat( 'a', 32 ), 1000 );
		$blocked   = $this->make_check( clock: static fn (): int => 1100 );
		$recovered = $this->make_check( clock: static fn (): int => 1121 );
		self::assertSame( 'cooldown_active', $blocked->check()['code'] );
		self::assertSame( 'check_not_observed', $recovered->check()['code'] );

		// Unrelated start does not erase the Core observation and cooldown blocks a second request.
		$this->reset_state();
		$check = $this->make_check(
			update_plugins: static fn () => self::dispatch_events(
				array( self::start(), self::start( 'b', 'plugin', 'other', 'other/other.php' ) ),
				array( self::completion() )
			)
		);
		self::assertSame( 'success', $check->check()['outcome'] );
		self::assertSame( 'cooldown_active', $check->check()['code'] );

		// Failed CAS write reports claim_unavailable.
		$this->reset_state();
		$GLOBALS['ran_booster_core_check_write_fails'] = true;
		self::assertSame(
			array(
				'outcome' => 'failed',
				'code'    => 'claim_unavailable',
			),
			$this->make_check()->check()
		);

		// Policy change during orchestration prevents persisting a success.
		$this->reset_state();
		$allowed = true;
		$check   = $this->make_check(
			allowed: static function () use ( &$allowed ): bool {
				return $allowed;
			},
			update_plugins: static function () use ( &$allowed ): void {
				self::dispatch_events( array( self::start() ) );
				$allowed = false;
				self::dispatch_events( array(), array( self::completion() ) );
			}
		);
		self::assertSame(
			array(
				'outcome' => 'skipped',
				'code'    => 'native_discovery_disabled',
			),
			$check->check()
		);
		self::assertNull( $check->diagnostics()['last_successful_check'] );

		// Stale claim cannot finalize after another request replaces it.
		$this->reset_state();
		$check = $this->make_check(
			update_plugins: function (): void {
				self::dispatch_events( array( self::start() ), array( self::completion() ) );
				$this->seed_claim( str_repeat( 'b', 32 ), 1000 );
			}
		);
		self::assertSame(
			array(
				'outcome' => 'unknown',
				'code'    => 'claim_lost',
			),
			$check->check()
		);

		// Orchestration exception logs secret-free structured metadata and finishes as failed.
		$this->reset_state();
		$this->start_log_capture();
		try {
			$result = $this->make_check(
				update_plugins: static function (): void {
					throw new \RuntimeException( 'ghp_secret_orchestration_failure_1234567890' );
				}
			)->check();

			self::assertSame(
				array(
					'outcome' => 'failed',
					'code'    => 'orchestration_failed',
				),
				$result
			);
			$lines = $this->captured_log_lines();
			self::assertCount( 1, $lines );
			self::assertStringContainsString( '"operation":"core_self_update_check"', $lines[0] );
			self::assertStringContainsString( '"step":"core_self_update_orchestration"', $lines[0] );
			self::assertStringContainsString( '"exception_class":"RuntimeException"', $lines[0] );
			self::assertStringNotContainsString( 'ghp_secret_orchestration_failure', $lines[0] );
		} finally {
			$this->stop_log_capture();
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_completion_validation_codes_and_failure_causes(): void {
		// [status, reason, candidate_validation_code, expected_outcome, expected_code, records_success_time]
		$validation_cases = array(
			'rejected admission' => array( 'rejected', 'candidate_rejected', 'candidate_admission_rejected', 'rejected', 'candidate_admission_rejected', false ),
			'invalid list'       => array( 'failed', 'candidate_invalid', 'candidate_list_invalid', 'failed', 'candidate_list_invalid', false ),
			'not newer'          => array( 'succeeded', 'no_newer_candidate', 'candidate_not_newer', 'success', 'candidate_not_newer', true ),
			'unlisted code'      => array( 'rejected', 'candidate_rejected', 'unlisted_validation_code', 'rejected', 'candidate_rejected', false ),
		);

		$now = 1000;
		foreach ( $validation_cases as $label => list( $status, $reason, $validation_code, $expected_outcome, $expected_code, $records_success ) ) {
			$this->reset_state();
			$now  += 400;
			$check = $this->make_check(
				update_plugins: static fn () => self::dispatch_events(
					array( self::start() ),
					array(
						array(
							'check_id'                  => str_repeat( 'a', 32 ),
							'status'                    => $status,
							'reason'                    => $reason,
							'relationship'              => 'succeeded' === $status ? 'same' : 'newer',
							'installed_version'         => '1.0.0',
							'candidate_version'         => '1.0.0',
							'offered_version'           => null,
							'candidate_validation_code' => $validation_code,
						),
					)
				),
				clock: static fn (): int => $now
			);
			self::assertSame(
				array(
					'outcome' => $expected_outcome,
					'code'    => $expected_code,
				),
				$check->check(),
				$label
			);
			$diagnostics = $check->diagnostics();
			self::assertSame( $expected_outcome, $diagnostics['last_outcome'], $label );
			self::assertSame( $expected_code, $diagnostics['last_code'], $label );
			self::assertSame( $records_success ? $now : null, $diagnostics['last_successful_check'], $label );
		}

		$secret        = sprintf( '%s %s%s', 'Bearer', 'core_canary_', str_repeat( 'x', 20 ) );
		$failure_cases = array(
			'not modified'               => array( 'skipped', 'not_modified', 'not_modified', 'success', 'not_modified', true ),
			'secondary rate limit'       => array( 'failed', 'rate_limited', 'rate_limited_secondary', 'failed', 'rate_limited', false ),
			'operation rate limit'       => array( 'failed', 'operation_failed', 'rate_limited', 'failed', 'rate_limited', false ),
			'credential unavailable'     => array( 'failed', 'credential_unavailable', 'credential_resolver_failed', 'failed', 'credential_unavailable', false ),
			'repository access 404'      => array( 'failed', 'repository_access_unavailable', 'http_404', 'failed', 'repository_access_unavailable', false ),
			'search exhausted'           => array( 'failed', 'search_exhausted', 'search_exhausted', 'failed', 'search_exhausted', false ),
			'operation timeout'          => array( 'failed', 'operation_failed', 'http_timeout', 'failed', 'operation_failed', false ),
			'hostile reason with secret' => array( 'failed', 'hostile ' . $secret, null, 'unknown', 'check_not_observed', false ),
		);

		$now = 2000;
		foreach ( $failure_cases as $label => list( $in_status, $in_reason, $fault_reason, $exp_outcome, $exp_code, $records_success ) ) {
			$this->reset_state();
			$now  += 400;
			$check = $this->make_check(
				update_plugins: static fn () => self::dispatch_events(
					array( self::start() ),
					array(
						array(
							'check_id'                  => str_repeat( 'a', 32 ),
							'status'                    => $in_status,
							'reason'                    => $in_reason,
							'relationship'              => null,
							'installed_version'         => '1.0.0',
							'candidate_version'         => null,
							'offered_version'           => null,
							'candidate_validation_code' => null,
							'rejections'                => array(),
							'fault'                     => null === $fault_reason ? null : array(
								'code'   => $in_reason,
								'reason' => $fault_reason,
								'detail' => $secret,
							),
						),
					)
				),
				clock: static fn (): int => $now
			);
			self::assertSame(
				array(
					'outcome' => $exp_outcome,
					'code'    => $exp_code,
				),
				$check->check(),
				$label
			);
			self::assertSame( $records_success ? $now : null, $check->diagnostics()['last_successful_check'], $label );
			self::assertStringNotContainsString( $secret, (string) ( $GLOBALS['ran_booster_core_check_options'][ CoreSelfUpdateCheck::OPTION_NAME ] ?? '' ), $label );
		}
	}

	private function reset_state(): void {
		$GLOBALS['ran_booster_core_check_options']     = array();
		$GLOBALS['ran_booster_core_check_actions']     = array();
		$GLOBALS['ran_booster_core_check_write_fails'] = false;
	}

	private function seed_claim( string $claim, int $claimed_at ): void {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Seed exact option data in the isolated fake.
		$GLOBALS['ran_booster_core_check_options'][ CoreSelfUpdateCheck::OPTION_NAME ] = serialize(
			array(
				'claim'      => $claim,
				'claimed_at' => $claimed_at,
			)
		);
	}

	/**
	 * @param (callable(): bool)|null $allowed
	 * @param (callable(): void)|null $update_plugins
	 * @param (callable(): int)|null  $clock
	 */
	private function make_check(
		?RepositoryReleaseNativeTarget $target = null,
		?callable $allowed = null,
		?callable $update_plugins = null,
		?callable $clock = null
	): CoreSelfUpdateCheck {
		return new CoreSelfUpdateCheck(
			$target ?? $this->target(),
			$allowed ?? static fn (): bool => true,
			'ran-booster/ran-booster.php',
			'stable',
			$update_plugins ?? static function (): void {},
			$clock ?? static fn (): int => 1000
		);
	}

	/**
	 * @param list<array<string, mixed>> $starts
	 * @param list<array<string, mixed>> $completions
	 */
	private static function dispatch_events( array $starts, array $completions = array() ): void {
		foreach ( $starts as $payload ) {
			foreach ( $GLOBALS['ran_booster_core_check_actions']['ran_wp_release_updater_check_started_v1'] ?? array() as $callback ) {
				$callback( $payload );
			}
		}
		foreach ( $completions as $payload ) {
			foreach ( $GLOBALS['ran_booster_core_check_actions']['ran_wp_release_updater_check_completed_v1'] ?? array() as $callback ) {
				$callback( $payload );
			}
		}
	}

	/** @return RepositoryReleaseNativeTarget&object{refreshes: int} */
	private function target(): RepositoryReleaseNativeTarget {
		return new class() implements RepositoryReleaseNativeTarget {
			public int $refreshes = 0;
			public function matches_check_source( string $runtime_provider, string $repository_identity, string $channel ): bool {
				unset( $runtime_provider, $repository_identity, $channel );
				return false;
			}
			public function register(): bool {
				return true;
			}
			public function status(): RepositoryReleaseNativeTargetStatus {
				return new RepositoryReleaseNativeTargetStatus( true );
			}
			public function refresh(): bool {
				++$this->refreshes;
				return true;
			}
		};
	}

	/** @return array<string, string> */
	private static function start( string $check = 'a', string $type = 'plugin', string $repository = '1319710173', string $plugin = 'ran-booster/ran-booster.php' ): array {
		return array(
			'check_id'            => str_repeat( $check, 32 ),
			'target_type'         => $type,
			'provider_code'       => 'github',
			'repository_identity' => $repository,
			'installed_identity'  => $plugin,
			'channel'             => 'stable',
		);
	}

	/** @return array<string, string> */
	private static function completion( string $check = 'a' ): array {
		return array(
			'check_id' => str_repeat( $check, 32 ),
			'status'   => 'succeeded',
			'reason'   => 'no_candidates',
		);
	}
}
