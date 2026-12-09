<?php

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement\Support;

use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;

final class ReleaseManagementFixture {
	public static function controls(
		?ReleaseTrackingFacadeDouble $tracking = null,
		?ProspectiveReleaseFacadeDouble $prospective = null,
		?callable $read_candidates = null,
		?\RAN\Storage\RepositorySourceGuard $source_guard = null,
		?\RAN\Admin\ProviderTabLinks $links = null,
		?callable $updates_forced_off = null
	): ReleaseManagementControls {
		$prospective ??= new ProspectiveReleaseFacadeDouble();
		$tracking    ??= new ReleaseTrackingFacadeDouble( self::status() );
		return new ReleaseManagementControls(
			$tracking,
			$prospective,
			$read_candidates ?? static function ( string $type, array $repository, string $channel ) use ( $prospective ): \RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult {
				if ( ! in_array( $channel, array( 'stable', 'prerelease' ), true ) ) {
					\PHPUnit\Framework\Assert::fail( 'Release operations must validate the channel before invoking the reader.' );
				}
				return $prospective->list_candidates( $type, $repository, $channel, '' );
			},
			$tracking,
			$source_guard,
			$links,
			$updates_forced_off,
			array( $tracking, 'enable' ),
			array( $tracking, 'last_check' ),
			array( $tracking, 'return_to_branch' ),
			array( $tracking, 'preview_return_to_branch' ),
			array( $tracking, 'return_provider_available' ),
			array( $tracking, 'has_unresolved_attempt' ),
			array( $tracking, 'lookup_return_branch' ),
			array( $tracking, 'read_switch_check' ),
			array( $tracking, 'save_switch_check' ),
			array( $tracking, 'check_switch_readiness' ),
			array( $tracking, 'set_deployment_policy_manual' )
		);
	}

	public static function status(
		string $source = 'branch',
		string $type = 'plugin',
		string $eligibility_code = ReleaseTrackingEligibility::ELIGIBLE,
		bool $update_available = false,
		string $channel = 'stable',
		string $failure_code = '',
		string $deployment_policy = 'manual',
		string $last_checked_at = '2026-07-24T20:00:00+00:00',
		string $preflight_reason = '',
		int $revision = 3,
		string $installed_version = '1.0.0',
		string $repository_id = '101'
	): ReleaseTrackingStatus {
		$identifier = 'theme' === $type ? 'example-theme' : 'example/example.php';

		return new ReleaseTrackingStatus(
			$type,
			$identifier,
			$source,
			$revision,
			$repository_id,
			$deployment_policy,
			new ReleaseTrackingEligibility(
				$eligibility_code,
				'https://github.com/example/example',
				'example-plugin'
			),
			'' === $preflight_reason
				? new ReleaseTrackingPreflight(
					ReleaseTrackingPreflight::READY,
					'example-plugin',
					'1.1.0',
					'https://github.com/example/example/releases/tag/v1.1.0'
				)
				: new ReleaseTrackingPreflight( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, 'example-plugin', reason_code: $preflight_reason ),
			'example-plugin',
			$installed_version,
			'1.1.0',
			$update_available,
			$last_checked_at,
			'',
			$failure_code,
			$channel
		);
	}

	public static function reset_word_press(): void {
		foreach ( array(
			'actions',
			'filters',
			'scripts',
			'script_translations',
			'translations',
			'styles',
			'localized',
			'denied_capabilities',
			'nonce_age',
			'redirect',
			'header',
			'json',
			'multisite',
		) as $suffix ) {
			unset( $GLOBALS[ 'ran_booster_release_management_test_' . $suffix ] );
		}
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$_GET                                        = array();
		$_POST                                       = array();
	}
}
