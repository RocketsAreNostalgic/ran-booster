<?php
/**
 * Composition tests projecting CoreSelfUpdateCheck records into InstallationFacts and SupportReport.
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
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;
use RAN\Secrets\SecretsFile;
use RAN\Troubleshooting\CoreSelfUpdateStatus;
use RAN\Troubleshooting\InstallationFacts;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\SupportReport;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\WordPress\CoreSelfUpdateCheck;
use RAN\WordPress\CoreSelfUpdatePolicy;

/**
 * Verifies CoreSelfUpdateCheck state projections through CoreSelfUpdateStatus,
 * InstallationFacts, and SupportReport under the enabled Core self-update policy.
 */
final class CoreSelfUpdateProjectionCompositionTest extends TestCase {

	#[BeforeClass]
	public static function load_shims(): void {
		require_once __DIR__ . '/CoreSelfUpdateCheckWordPressFunctions.php';
		require_once __DIR__ . '/CoreSelfUpdateProjectionCompositionWordPressFunctions.php';
	}

	#[Before]
	protected function prepare(): void {
		$this->reset_state();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This isolated composition fixture supplies the Core-check CAS database boundary.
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
	public function test_core_self_update_outcomes_and_validation_codes_project_through_public_reports(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- The exact Core configuration constant is required to exercise its enabled policy projection.
		define( CoreSelfUpdatePolicy::CONFIGURATION, 'enabled' );

		// 1. Observed success then missing observation preserves last_successful_check through public projections.
		$target                               = $this->target( 1700000000 );
		[ $success_payload, $success_update ] = $this->run_check_and_project(
			$target,
			true,
			static function (): void {
				self::fire_observation( 'succeeded', 'no_candidates' );
			},
			1000,
			'success',
			'no_candidates',
			'observed success'
		);
		self::assertSame( 1000, $success_payload['core_self_update']['last_successful_check'] );
		self::assertSame( 'success', $success_payload['core_self_update']['last_check_outcome'] );
		self::assertSame( gmdate( 'c', 1000 ), $success_update['last_successful_check'] );
		self::assertSame( 'success', $success_update['last_check_outcome'] );

		$failure = $this->make_check( $target, true, static function (): void {}, 1400 );
		self::assertSame(
			array(
				'outcome' => 'unknown',
				'code'    => 'check_not_observed',
			),
			$failure->check()
		);

		$status  = $this->make_status( $target, $failure );
		$details = $status->diagnostics();
		self::assertSame( 1000, $details['last_successful_check'] );
		self::assertSame( 'unknown', $details['last_check_outcome'] );
		self::assertSame( 'check_not_observed', $details['last_check_code'] );
		self::assertSame( 1700000000, $details['last_check'] );
		self::assertArrayNotHasKey( 'next_check', $details );

		[ $payload, $update ] = $this->projections( $status );
		self::assertSame( '1.0.0-beta.41', $payload['core_self_update']['installed_version'] );
		foreach ( $details as $key => $value ) {
			self::assertSame( $value, $payload['core_self_update'][ $key ], 'core_self_update.' . $key );
		}
		self::assertSame( gmdate( 'c', 1000 ), $payload['installation_details']['Core updates']['Last successful operator check (UTC)'] );
		self::assertSame( 'unknown', $payload['installation_details']['Core updates']['Last operator check outcome'] );
		self::assertSame( gmdate( 'c', 1700000000 ), $update['last_check'] );
		self::assertArrayNotHasKey( 'next_check', $update );
		self::assertSame( gmdate( 'c', 1000 ), $update['last_successful_check'] );
		self::assertSame( 'check_not_observed', $update['last_check_code'] );

		// 2. Skipped, active claim, and past cooldown keep operator and target state distinct.
		$this->reset_state();
		$target                                 = $this->target( 1700000100 );
		[ $disabled_payload, $disabled_update ] = $this->run_check_and_project( $target, false, static function (): void {}, 1000, 'skipped', 'native_discovery_disabled', 'native_discovery_disabled' );
		$this->assert_missing_operator_observation( $disabled_payload, $disabled_update, 1700000100, 'native_discovery_disabled' );

		$this->seed_option(
			array(
				'claim'      => str_repeat( 'a', 32 ),
				'claimed_at' => 1100,
			)
		);
		[ $active_payload, $active_update ] = $this->run_check_and_project( $target, true, static function (): void {}, 1150, 'skipped', 'cooldown_active', 'cooldown_active' );
		$this->assert_missing_operator_observation( $active_payload, $active_update, 1700000100, 'cooldown_active' );

		$this->seed_option( array( 'cooldown_until' => 1000 ) );
		[ $past_payload, $past_update ] = $this->run_check_and_project(
			$target,
			true,
			static function (): void {
				self::fire_observation( 'failed', 'bounded_unreviewed_code' );
			},
			1001,
			'failed',
			'bounded_unreviewed_code',
			'past cooldown'
		);
		self::assertSame( 'failed', $past_payload['core_self_update']['last_check_outcome'] );
		self::assertSame( 'bounded_unreviewed_code', $past_payload['core_self_update']['last_check_code'] );
		self::assertSame( gmdate( 'c', 1700000100 ), $past_payload['installation_details']['Core updates']['Last check (UTC)'] );
		self::assertArrayNotHasKey( 'Next check (UTC)', $past_payload['installation_details']['Core updates'] );
		self::assertSame( 'bounded_unreviewed_code', $past_payload['installation_details']['Core updates']['Last operator check code'] );
		self::assertSame( gmdate( 'c', 1700000100 ), $past_update['last_check'] );
		self::assertArrayNotHasKey( 'next_check', $past_update );
		self::assertSame( 'Unknown', $past_update['last_check_code'] );

		// 3. Producer-shaped candidate validation codes project through Core update lines.
		$cases = array(
			'candidate_admission_rejected' => array( 'rejected', 'candidate_rejected', 'candidate_admission_rejected', 'rejected', 'candidate_admission_rejected', false ),
			'candidate_list_invalid'       => array( 'failed', 'candidate_invalid', 'candidate_list_invalid', 'failed', 'candidate_list_invalid', false ),
			'candidate_not_newer'          => array( 'succeeded', 'no_newer_candidate', 'candidate_not_newer', 'success', 'candidate_not_newer', true ),
		);
		$now   = 1000;
		foreach ( $cases as $label => [ $obs_status, $reason, $validation_code, $expected_outcome, $expected_code, $records_success ] ) {
			$this->reset_state();
			$now                           += 400;
			[ $case_payload, $case_update ] = $this->run_check_and_project(
				$this->target( 1700000100 ),
				true,
				static function () use ( $obs_status, $reason, $validation_code ): void {
					self::fire_observation( $obs_status, $reason, $validation_code );
				},
				$now,
				$expected_outcome,
				$expected_code,
				$label
			);
			self::assertSame( $expected_outcome, $case_payload['core_self_update']['last_check_outcome'], $label );
			self::assertSame( $expected_code, $case_payload['core_self_update']['last_check_code'], $label );
			self::assertSame( $expected_outcome, $case_update['last_check_outcome'], $label );
			self::assertSame( $expected_code, $case_update['last_check_code'], $label );
			self::assertSame( $records_success ? gmdate( 'c', $now ) : 'Unknown', $case_update['last_successful_check'], $label );
		}
	}

	/** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
	private function run_check_and_project(
		RepositoryReleaseNativeTarget $target,
		bool $native_enabled,
		callable $trigger,
		int $now,
		string $expected_outcome,
		string $expected_code,
		string $label
	): array {
		$check = $this->make_check( $target, $native_enabled, $trigger, $now );
		self::assertSame(
			array(
				'outcome' => $expected_outcome,
				'code'    => $expected_code,
			),
			$check->check(),
			$label
		);

		return $this->projections( $this->make_status( $target, $check ) );
	}

	private function reset_state(): void {
		$GLOBALS['ran_booster_core_check_options'] = array();
		$GLOBALS['ran_booster_core_check_actions'] = array();
	}

	/** @param array<string, mixed> $state */
	private function seed_option( array $state ): void {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Seed the Core-check shim with its exact serialized option representation.
		$GLOBALS['ran_booster_core_check_options'][ CoreSelfUpdateCheck::OPTION_NAME ] = serialize( $state );
	}

	private function make_check( RepositoryReleaseNativeTarget $target, bool $native_enabled, callable $trigger, int $now ): CoreSelfUpdateCheck {
		return new CoreSelfUpdateCheck(
			$target,
			static fn (): bool => $native_enabled,
			'ran-booster/ran-booster.php',
			'stable',
			$trigger,
			static fn (): int => $now
		);
	}

	private function make_status( RepositoryReleaseNativeTarget $target, CoreSelfUpdateCheck $check ): CoreSelfUpdateStatus {
		return new CoreSelfUpdateStatus(
			static fn (): CoreSelfUpdatePolicy => CoreSelfUpdatePolicy::detect( '/unused/ran-booster.php', '1.0.0-beta.41' ),
			$target,
			$check
		);
	}

	/** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
	private function projections( CoreSelfUpdateStatus $status ): array {
		$facts   = new InstallationFacts( new ProviderRegistry(), $status );
		$report  = new SupportReport( $facts );
		$service = new TroubleshootingService(
			new LocalTroubleshootingService( new SecretsFile( '/unused/core-self-update-projection.json' ) ),
			new ProviderRegistry(),
			core_self_update: $status,
			support_report: $report,
			installation_facts: $facts
		);
		$decoded = json_decode( $service->generate_support_report( array( 'state' => 'unknown' ) )['text'], true, 512, JSON_THROW_ON_ERROR );

		return array(
			$service->installation_payload( array( 'message' => null ), array( 'state' => 'unknown' ) ),
			$decoded['sections']['installation']['data']['update'],
		);
	}

	/** @return RepositoryReleaseNativeTarget&object{refreshes: int} */
	private function target( int $last_check ): RepositoryReleaseNativeTarget {
		return new class( $last_check ) implements RepositoryReleaseNativeTarget {

			public int $refreshes = 0;

			public function __construct( private readonly int $last_check ) {
			}

			public function matches_check_source( string $runtime_provider, string $repository_identity, string $channel ): bool {
				unset( $runtime_provider, $repository_identity, $channel );

				return false;
			}

			public function register(): bool {
				return true;
			}

			public function status(): RepositoryReleaseNativeTargetStatus {
				return new RepositoryReleaseNativeTargetStatus( true, '1.0.0-beta.42', 'newer', $this->last_check );
			}

			public function refresh(): bool {
				++$this->refreshes;

				return true;
			}
		};
	}

	/**
	 * @param array<string, mixed> $payload
	 * @param array<string, mixed> $update_section
	 */
	private function assert_missing_operator_observation( array $payload, array $update_section, int $target_last_check, string $label ): void {
		foreach ( array( 'last_successful_check', 'last_check_outcome', 'last_check_code', 'check_cooldown_until' ) as $key ) {
			self::assertNull( $payload['core_self_update'][ $key ], $label . ': payload.' . $key );
		}
		self::assertSame( gmdate( 'c', $target_last_check ), $payload['installation_details']['Core updates']['Last check (UTC)'], $label );
		self::assertArrayNotHasKey( 'Next check (UTC)', $payload['installation_details']['Core updates'], $label );
		foreach ( array( 'last_successful_check', 'last_check_outcome', 'last_check_code', 'check_cooldown_until' ) as $key ) {
			self::assertSame( 'Unknown', $update_section[ $key ], $label . ': report.' . $key );
		}
	}

	private static function fire_observation( string $status, string $reason, ?string $candidate_validation_code = null ): void {
		foreach ( $GLOBALS['ran_booster_core_check_actions']['ran_wp_release_updater_check_started_v1'] ?? array() as $callback ) {
			$callback(
				array(
					'check_id'            => str_repeat( 'a', 32 ),
					'target_type'         => 'plugin',
					'provider_code'       => 'github',
					'repository_identity' => '1319710173',
					'installed_identity'  => 'ran-booster/ran-booster.php',
					'channel'             => 'stable',
				)
			);
		}
		foreach ( $GLOBALS['ran_booster_core_check_actions']['ran_wp_release_updater_check_completed_v1'] ?? array() as $callback ) {
			$callback(
				array(
					'check_id'                  => str_repeat( 'a', 32 ),
					'status'                    => $status,
					'reason'                    => $reason,
					'relationship'              => null,
					'installed_version'         => '1.0.0-beta.41',
					'candidate_version'         => null,
					'offered_version'           => null,
					'candidate_validation_code' => $candidate_validation_code,
				)
			);
		}
	}
}
