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
use RAN\Secrets\SecretsFile;
use RAN\Troubleshooting\CoreSelfUpdateStatus;
use RAN\Troubleshooting\InstallationFacts;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\SupportReport;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\WordPress\CoreSelfUpdateCheck;
use RAN\WordPress\CoreSelfUpdatePolicy;

/** Verifies CoreSelfUpdateCheck state projections through CoreSelfUpdateStatus, InstallationFacts, and SupportReport. */
final class CoreSelfUpdateProjectionCompositionTest extends TestCase {

	#[BeforeClass]
	public static function load_shims(): void {
		require_once __DIR__ . '/CoreSelfUpdateCheckWordPressFunctions.php';
		require_once __DIR__ . '/CoreSelfUpdateProjectionCompositionWordPressFunctions.php';
	}

	#[Before]
	protected function prepare(): void {
		CoreSelfUpdateTestFixtures::reset_check_state();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This isolated composition fixture supplies the Core-check CAS database boundary.
		$GLOBALS['wpdb'] = CoreSelfUpdateTestFixtures::cas_wpdb();
	}

	#[After]
	protected function restore(): void {
		unset( $GLOBALS['wpdb'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_core_self_update_outcomes_and_validation_codes_project_through_public_reports(): void {
		self::assertSame( 'RAN_BOOSTER_SELF_UPDATE_MODE', CoreSelfUpdatePolicy::CONFIGURATION );
		define( 'RAN_BOOSTER_SELF_UPDATE_MODE', CoreSelfUpdatePolicy::MODE_ENABLED );

		// 1. Observed success then missing observation preserves last_successful_check through public projections.
		$target                               = CoreSelfUpdateTestFixtures::target( 1700000000 );
		[ $success_payload, $success_update ] = $this->run_check_and_project( $target, true, static fn () => self::fire_observation( 'succeeded', 'no_candidates' ), 1000, 'success', 'no_candidates', 'observed success' );
		self::assertSame( array( 1000, 'success', gmdate( 'c', 1000 ), 'success' ), array( $success_payload['core_self_update']['last_successful_check'], $success_payload['core_self_update']['last_check_outcome'], $success_update['last_successful_check'], $success_update['last_check_outcome'] ) );

		[ $payload, $update, $status ] = $this->run_check_and_project( $target, true, static function (): void {}, 1400, 'unknown', 'check_not_observed', 'missing observation' );
		$details                       = $status->diagnostics();
		self::assertSame( array( 1000, 'unknown', 'check_not_observed', 1700000000, '1.0.0-beta.41' ), array( $details['last_successful_check'], $details['last_check_outcome'], $details['last_check_code'], $details['last_check'], $payload['core_self_update']['installed_version'] ) );
		self::assertArrayNotHasKey( 'next_check', $details );
		self::assertArrayNotHasKey( 'next_check', $update );
		foreach ( $details as $key => $value ) {
			self::assertSame( $value, $payload['core_self_update'][ $key ], 'core_self_update.' . $key );
		}
		self::assertSame(
			array( gmdate( 'c', 1000 ), 'unknown', gmdate( 'c', 1700000000 ), gmdate( 'c', 1000 ), 'check_not_observed' ),
			array( $payload['installation_details']['Core updates']['Last successful operator check (UTC)'], $payload['installation_details']['Core updates']['Last operator check outcome'], $update['last_check'], $update['last_successful_check'], $update['last_check_code'] )
		);

		// 2. Skipped, active claim, and past cooldown keep operator and target state distinct.
		CoreSelfUpdateTestFixtures::reset_check_state();
		$target = CoreSelfUpdateTestFixtures::target( 1700000100 );
		foreach ( array(
			'native_discovery_disabled' => array( null, false, 1000, 'native_discovery_disabled' ),
			'cooldown_active'           => array(
				array(
					'claim'      => str_repeat( 'a', 32 ),
					'claimed_at' => 1100,
				),
				true,
				1150,
				'cooldown_active',
			),
		) as $label => [ $seeded, $enabled, $at, $expected_code ] ) {
			if ( null !== $seeded ) {
				CoreSelfUpdateTestFixtures::seed_option( $seeded );
			}
			[ $skip_payload, $skip_update ] = $this->run_check_and_project( $target, $enabled, static function (): void {}, $at, 'skipped', $expected_code, $label );
			foreach ( array( 'last_successful_check', 'last_check_outcome', 'last_check_code', 'check_cooldown_until' ) as $key ) {
				self::assertNull( $skip_payload['core_self_update'][ $key ], $label . ': payload.' . $key );
				self::assertSame( 'Unknown', $skip_update[ $key ], $label . ': report.' . $key );
			}
			self::assertSame( gmdate( 'c', 1700000100 ), $skip_payload['installation_details']['Core updates']['Last check (UTC)'], $label );
			self::assertArrayNotHasKey( 'Next check (UTC)', $skip_payload['installation_details']['Core updates'], $label );
		}

		CoreSelfUpdateTestFixtures::seed_option( array( 'cooldown_until' => 1000 ) );
		[ $past_payload, $past_update ] = $this->run_check_and_project( $target, true, static fn () => self::fire_observation( 'failed', 'bounded_unreviewed_code' ), 1001, 'failed', 'bounded_unreviewed_code', 'past cooldown' );
		self::assertSame(
			array( 'failed', 'bounded_unreviewed_code', gmdate( 'c', 1700000100 ), 'bounded_unreviewed_code', gmdate( 'c', 1700000100 ), 'Unknown' ),
			array( $past_payload['core_self_update']['last_check_outcome'], $past_payload['core_self_update']['last_check_code'], $past_payload['installation_details']['Core updates']['Last check (UTC)'], $past_payload['installation_details']['Core updates']['Last operator check code'], $past_update['last_check'], $past_update['last_check_code'] )
		);
		self::assertArrayNotHasKey( 'Next check (UTC)', $past_payload['installation_details']['Core updates'] );
		self::assertArrayNotHasKey( 'next_check', $past_update );

		// 3. Producer-shaped candidate validation codes project through Core update lines.
		$now = 1000;
		foreach ( array(
			'candidate_admission_rejected' => array( 'rejected', 'candidate_rejected', 'candidate_admission_rejected', 'rejected', 'candidate_admission_rejected', false ),
			'candidate_list_invalid'       => array( 'failed', 'candidate_invalid', 'candidate_list_invalid', 'failed', 'candidate_list_invalid', false ),
			'candidate_not_newer'          => array( 'succeeded', 'no_newer_candidate', 'candidate_not_newer', 'success', 'candidate_not_newer', true ),
		) as $label => [ $obs_status, $reason, $validation_code, $expected_outcome, $expected_code, $records_success ] ) {
			CoreSelfUpdateTestFixtures::reset_check_state();
			$now                           += 400;
			[ $case_payload, $case_update ] = $this->run_check_and_project( CoreSelfUpdateTestFixtures::target( 1700000100 ), true, static fn () => self::fire_observation( $obs_status, $reason, $validation_code ), $now, $expected_outcome, $expected_code, $label );
			self::assertSame(
				array( $expected_outcome, $expected_code, $expected_outcome, $expected_code, $records_success ? gmdate( 'c', $now ) : 'Unknown' ),
				array( $case_payload['core_self_update']['last_check_outcome'], $case_payload['core_self_update']['last_check_code'], $case_update['last_check_outcome'], $case_update['last_check_code'], $case_update['last_successful_check'] ),
				$label
			);
		}
	}

	/** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: CoreSelfUpdateStatus} */
	private function run_check_and_project( RepositoryReleaseNativeTarget $target, bool $native_enabled, callable $trigger, int $now, string $expected_outcome, string $expected_code, string $label ): array {
		$check = new CoreSelfUpdateCheck( $target, static fn (): bool => $native_enabled, 'ran-booster/ran-booster.php', 'stable', $trigger, static fn (): int => $now );
		self::assertSame(
			array(
				'outcome' => $expected_outcome,
				'code'    => $expected_code,
			),
			$check->check(),
			$label
		);
		$status  = new CoreSelfUpdateStatus( static fn (): CoreSelfUpdatePolicy => CoreSelfUpdatePolicy::detect( '/unused/ran-booster.php', '1.0.0-beta.41' ), $target, $check );
		$facts   = new InstallationFacts( new ProviderRegistry(), $status );
		$service = new TroubleshootingService( new LocalTroubleshootingService( new SecretsFile( '/unused/core-self-update-projection.json' ) ), new ProviderRegistry(), core_self_update: $status, support_report: new SupportReport( $facts ), installation_facts: $facts );
		$decoded = json_decode( $service->generate_support_report( array( 'state' => 'unknown' ) )['text'], true, 512, JSON_THROW_ON_ERROR );

		return array( $service->installation_payload( array( 'message' => null ), array( 'state' => 'unknown' ) ), $decoded['sections']['installation']['data']['update'], $status );
	}

	private static function fire_observation( string $status, string $reason, ?string $candidate_validation_code = null ): void {
		CoreSelfUpdateTestFixtures::dispatch_events(
			array( CoreSelfUpdateTestFixtures::start_event() ),
			array(
				CoreSelfUpdateTestFixtures::completion_event(
					status: $status,
					reason: $reason,
					overrides: array(
						'relationship'              => null,
						'installed_version'         => '1.0.0-beta.41',
						'candidate_version'         => null,
						'offered_version'           => null,
						'candidate_validation_code' => $candidate_validation_code,
					)
				),
			)
		);
	}
}
