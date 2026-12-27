<?php

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Storage/StorageTestEnvironment.php';
require_once dirname( __DIR__, 2 ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/WordPress/RuntimeUpdaterFacade.php';
require_once dirname( __DIR__, 3 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\BeforeClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\Admin\PackageStatusProjection;
use RAN\WordPress\SwitchToReleasesCheckStore;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquisition;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\FakeProtocol13ReleaseBridge;
use RAN\Tests\WordPress\RuntimeUpdaterFacade;
use RAN\WordPress\ManagedReleaseSourceBridge;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;

require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';

final class NativeReleaseTrackingFacadeSwitchCheckTest extends TestCase {

	private const PLUGIN_ID = 'example/example.php';

	#[BeforeClass]
	public static function load_release_version(): void {
		// Ensure ReleaseVersion is loaded so class_exists(ReleaseVersion::class, false) matches runtime behavior.
		class_exists( ReleaseVersion::class );
	}

	#[Before]
	protected function reset_storage_options(): void {
		$GLOBALS['ran_booster_storage_test_options']      = array();
		$GLOBALS['ran_booster_dashboard_test_transients'] = array();
		$GLOBALS['ran_booster_dashboard_test_filters']    = array();
	}

	public function test_ready_path_saves_and_reads_back_with_zero_provider_calls_and_logs_outcome(): void {
		$package        = new SwitchFacadeTestPackage(
			new ManagedRepository( 'gh', 'owner/example', '42', 'main', true, 'cred-1' )
		);
		$provider_calls = 0;
		$provider       = new SwitchFacadeReleaseProvider(
			list_releases: static function () use ( &$provider_calls ): RepositoryReleaseCandidateList {
				++$provider_calls;

				return new RepositoryReleaseCandidateList(
					array( new RepositoryReleaseCandidate( 'rel-2', 'v2.0.0', '2.0.0', false, '2026-12-01T12:00:00Z', array( 'example.zip' ) ) )
				);
			},
			inspect: static function () use ( &$provider_calls ): RepositoryReleaseInspection {
				++$provider_calls;

				return new RepositoryReleaseInspection( 'rel-2', 'v2.0.0', '2.0.0', str_repeat( 'a', 40 ), 'example', 'example.php', 'v2:' . str_repeat( 'b', 64 ) );
			}
		);
		$branch_store   = new SwitchFacadeInMemoryBranchEvidence();
		$check_store    = new SwitchFacadeInMemoryCheckStore( $branch_store );
		$facade         = $this->make_facade( $package, $provider, $check_store );

		$capture_dir = sys_get_temp_dir() . '/ran-booster-switch-check-log-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary debug capture directory.
		mkdir( $capture_dir, 0700, true );
		$capture = new TemporaryDebugCapture( $capture_dir . '/secrets.json' );
		$capture->start();
		BoosterLogger::configure_capture( $capture );
		try {
			$result = $facade->check_switch_readiness( 'plugin', self::PLUGIN_ID, 3, 'stable' );
			$lines  = array_column( $capture->snapshot()['entries'], 'line' );
		} finally {
			BoosterLogger::configure_capture( null );
			foreach ( array( 'ran-booster-debug.php', 'ran-booster-debug.php.lock' ) as $name ) {
				if ( is_file( $capture_dir . '/' . $name ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up isolated capture fixture.
					unlink( $capture_dir . '/' . $name );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up isolated capture directory.
			rmdir( $capture_dir );
		}
		self::assertTrue( $result['successful'] );
		self::assertSame( 'ready', $result['code'] );
		self::assertTrue( $result['checked'] );
		self::assertSame( 'v2.0.0', $result['release_tag'] );
		self::assertSame( '2.0.0', $result['release_version'] );
		self::assertSame( '', $result['failure_code'] );
		self::assertSame( '', $result['failure_reason'] );
		self::assertArrayHasKey( 'check_context', $result );
		self::assertSame( 2, $provider_calls );
		self::assertNotEmpty(
			array_filter(
				$lines,
				static fn ( string $line ): bool => str_contains( $line, '"event":"switch_readiness_check"' ) && str_contains( $line, '"outcome_code":"ready"' )
			)
		);

		$record        = self::sample_record( 'stable', 'v2.0.0', '2.0.0', 8 );
		$check_context = $result['check_context'] ?? null;
		self::assertIsArray( $check_context );
		$facade->save_switch_readiness_check( 'plugin', self::PLUGIN_ID, $record, 3, $check_context );

		$read_back = $facade->read_switch_readiness_check( 'plugin', self::PLUGIN_ID );
		self::assertNotNull( $read_back );
		self::assertTrue( $read_back['is_ready'] );
		self::assertSame( 'v2.0.0', $read_back['release_tag'] );
		self::assertSame( 2, $provider_calls, 'read_switch_readiness_check() must make zero provider calls.' );
	}

	public function test_effective_lookup_profile_id_uses_package_credential_or_public_lookup_profile(): void {
		$package_with_cred = new SwitchFacadeTestPackage(
			new ManagedRepository( 'gh', 'owner/example', '42', 'main', true, 'pkg-cred' )
		);
		$check_store       = new SwitchFacadeInMemoryCheckStore( new SwitchFacadeInMemoryBranchEvidence() );
		$facade            = $this->make_facade(
			$package_with_cred,
			new SwitchFacadeReleaseProvider(),
			$check_store,
			public_lookup_profile: static fn (): string => 'default-public-cred'
		);
		$record            = self::sample_record( 'stable', 'v2.0.0', '2.0.0', 8 );
		$facade->save_switch_readiness_check( 'plugin', self::PLUGIN_ID, $record );
		// Package's own credential takes precedence over provider public lookup profile.
		self::assertNotNull( $check_store->find( 'plugin', $package_with_cred, 'pkg-cred' ) );
		self::assertNull( $check_store->find( 'plugin', $package_with_cred, 'default-public-cred' ) );

		$public_package = new SwitchFacadeTestPackage(
			new ManagedRepository( 'gh', 'owner/example', '42', 'main', false, null )
		);
		$public_store   = new SwitchFacadeInMemoryCheckStore( new SwitchFacadeInMemoryBranchEvidence() );
		$public_facade  = $this->make_facade(
			$public_package,
			new SwitchFacadeReleaseProvider(),
			$public_store,
			public_lookup_profile: static fn (): string => 'default-public-cred'
		);
		$public_facade->save_switch_readiness_check( 'plugin', self::PLUGIN_ID, $record );
		self::assertNotNull( $public_facade->read_switch_readiness_check( 'plugin', self::PLUGIN_ID ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_cooldown_prevents_second_remote_check_within_sixty_seconds(): void {
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'      => array(),
			'transients' => array(),
			'answer'     => null,
		);

		$package        = new SwitchFacadeTestPackage(
			new ManagedRepository( 'gh', 'owner/example', '42', 'main', true, 'cred-1' )
		);
		$provider_calls = 0;
		$provider       = new SwitchFacadeReleaseProvider(
			list_releases: static function () use ( &$provider_calls ): RepositoryReleaseCandidateList {
				++$provider_calls;

				return new RepositoryReleaseCandidateList(
					array( new RepositoryReleaseCandidate( 'rel-2', 'v2.0.0', '2.0.0', false, '2026-12-01T12:00:00Z', array( 'example.zip' ) ) )
				);
			}
		);
		// The default 60s check cooldown is active in production.
		$facade = $this->make_facade( $package, $provider, new SwitchFacadeInMemoryCheckStore(), enable_cooldown: true );

		$first = $facade->check_switch_readiness( 'plugin', self::PLUGIN_ID, 3, 'stable' );
		self::assertSame( 'ready', $first['code'] );
		self::assertFalse( $first['cooldown_active'] );
		self::assertSame( 1, $provider_calls );

		$second = $facade->check_switch_readiness( 'plugin', self::PLUGIN_ID, 3, 'stable' );
		self::assertTrue( $second['successful'] );
		self::assertSame( 'cooldown_active', $second['code'] );
		self::assertTrue( $second['cooldown_active'] );
		self::assertSame( 1, $provider_calls, 'Cooldown must skip remote provider calls.' );
	}

	/** @return array<string, array{ProviderFailure, string, string}> */
	public static function access_failure_cases(): array {
		return array(
			'credential_rejected'        => array( new ProviderFailure( 'credential_rejected', 401 ), '', 'credential_rejected' ),
			'permission_denied'          => array( new ProviderFailure( 'permission_denied', 403 ), '', 'access_denied' ),
			'not_found_or_no_access'     => array( new ProviderFailure( 'repository_not_found_or_no_access', 404 ), '', 'not_found_or_no_access' ),
			'rate_limited'               => array( new ProviderFailure( 'rate_limited', 429, 120 ), '', 'rate_limited' ),
			'repository_identity_change' => array( new ProviderFailure( 'repository_identity_changed', 409 ), 'provider_repository_changed', '' ),
		);
	}

	#[DataProvider( 'access_failure_cases' )]
	public function test_provider_access_auth_rate_limit_404_and_identity_failures_map_accurately(
		ProviderFailure $failure,
		string $expected_code,
		string $expected_reason
	): void {
		$package  = new SwitchFacadeTestPackage();
		$provider = new SwitchFacadeReleaseProvider(
			list_releases: static function () use ( $failure ): never {
				throw new ProviderRequestFailed( $failure );
			}
		);
		$facade   = $this->make_facade( $package, $provider );

		$result = $facade->check_switch_readiness( 'plugin', self::PLUGIN_ID, 3, 'stable' );
		self::assertTrue( $result['successful'] );
		self::assertSame( 'checked', $result['code'] );
		self::assertSame( $expected_code, $result['failure_code'] );
		self::assertSame( $expected_reason, $result['failure_reason'] );
		if ( 'rate_limited' === $expected_reason ) {
			self::assertArrayHasKey( 'rate_limit', $result );
			self::assertIsString( $result['provider_access_reason'] );
		}
	}

	public function test_looks_past_rejected_newest_release_to_next_eligible_candidate(): void {
		$package  = new SwitchFacadeTestPackage();
		$provider = new SwitchFacadeReleaseProvider(
			list_releases: static fn (): RepositoryReleaseCandidateList => new RepositoryReleaseCandidateList(
				array(
					new RepositoryReleaseCandidate( 'rel-bad', 'v2.1.0', '2.1.0', false, '2026-12-02T12:00:00Z', array() ),
					new RepositoryReleaseCandidate( 'rel-ok', 'v2.0.0', '2.0.0', false, '2026-12-01T12:00:00Z', array( 'example.zip' ) ),
				)
			),
			inspect: static function ( string $type, RepositoryReference $repo, string $release_id, string $tag ): RepositoryReleaseInspection {
				unset( $type, $repo );
				if ( 'rel-bad' === $release_id ) {
					throw RepositoryReleaseRejected::for_reason( 'package_asset_missing' );
				}

				return new RepositoryReleaseInspection( $release_id, $tag, '2.0.0', str_repeat( 'a', 40 ), 'example', 'example.php', 'v2:' . str_repeat( 'b', 64 ) );
			}
		);
		$facade   = $this->make_facade( $package, $provider );

		$result = $facade->check_switch_readiness( 'plugin', self::PLUGIN_ID, 3, 'stable' );
		self::assertSame( 'ready', $result['code'] );
		self::assertSame( 'v2.0.0', $result['release_tag'] );
		self::assertSame( '2.0.0', $result['release_version'] );
	}

	public function test_release_rejection_identity_mismatch_layout_mismatch_unresolved_attempt_and_bad_version_fail_closed(): void {
		$package = new SwitchFacadeTestPackage();

		// 1. Unresolved deployment attempt blocks before provider calls.
		$provider_calls = 0;
		$attempts       = new DeploymentAttemptRepository(
			new SwitchFacadeUnresolvedAttemptDatabase(),
			'wp_ran_booster_attempts',
			database_lifecycle: $this->createStub( Database::class )
		);
		$provider       = new SwitchFacadeReleaseProvider(
			list_releases: static function () use ( &$provider_calls ): RepositoryReleaseCandidateList {
				++$provider_calls;

				return new RepositoryReleaseCandidateList( array() );
			}
		);
		$facade         = $this->make_facade( $package, $provider, attempts: $attempts );
		$busy           = $facade->check_switch_readiness( 'plugin', self::PLUGIN_ID, 3, 'stable' );
		self::assertSame( 'checked', $busy['code'] );
		self::assertSame( 'preflight_unavailable', $busy['failure_code'] );
		self::assertSame( 'operation_in_progress', $busy['failure_reason'] );
		self::assertSame( 0, $provider_calls );

		// 2. Rejected candidate preserves granular gate reason (e.g. package_update_uri_missing).
		$rejected_provider = new SwitchFacadeReleaseProvider(
			inspect: static function (): never {
				throw RepositoryReleaseRejected::for_reason( 'package_update_uri_missing' );
			}
		);
		$rejected_facade   = $this->make_facade( $package, $rejected_provider );
		$rejected          = $rejected_facade->check_switch_readiness( 'plugin', self::PLUGIN_ID, 3, 'stable' );
		self::assertSame( 'checked', $rejected['code'] );
		self::assertSame( 'package_update_uri_missing', $rejected['failure_reason'] );
		self::assertSame( array( 'package_update_uri_missing' ), $rejected['failure_reasons'] );

		// 3. Listing vs inspection identity mismatch fails closed.
		$mismatch_provider = new SwitchFacadeReleaseProvider(
			inspect: static fn (): RepositoryReleaseInspection => new RepositoryReleaseInspection( 'different-id', 'v2.0.0', '2.0.0', str_repeat( 'a', 40 ), 'example', 'example.php', 'v2:' . str_repeat( 'b', 64 ) )
		);
		$mismatch          = $this->make_facade( $package, $mismatch_provider )->check_switch_readiness( 'plugin', self::PLUGIN_ID, 3, 'stable' );
		self::assertSame( 'checked', $mismatch['code'] );
		self::assertSame( 'release_identity_mismatch', $mismatch['failure_reason'] );

		// 4. Layout mismatch (wrong ZIP folder/main file) carries layout detail.
		$layout_provider = new SwitchFacadeReleaseProvider(
			inspect: static fn (): RepositoryReleaseInspection => new RepositoryReleaseInspection( 'rel-2', 'v2.0.0', '2.0.0', str_repeat( 'a', 40 ), 'other-folder', 'other.php', 'v2:' . str_repeat( 'b', 64 ) )
		);
		$layout          = $this->make_facade( $package, $layout_provider )->check_switch_readiness( 'plugin', self::PLUGIN_ID, 3, 'stable' );
		self::assertSame( 'checked', $layout['code'] );
		self::assertSame( 'release_identity_mismatch', $layout['failure_reason'] );
		self::assertSame( 'other-folder/other.php', $layout['failure_detail'] );

		// 5. Uncomparable installed version fails closed via ReleaseVersion::relationship().
		$uncomparable_pkg = new SwitchFacadeTestPackage( version: '' );
		$uncomparable     = $this->make_facade( $uncomparable_pkg, new SwitchFacadeReleaseProvider() )->check_switch_readiness( 'plugin', self::PLUGIN_ID, 3, 'stable' );
		self::assertSame( 'checked', $uncomparable['code'] );
		self::assertSame( 'preflight_unavailable', $uncomparable['failure_code'] );
		self::assertSame( 'unable_to_check', $uncomparable['failure_reason'] );
	}

	public function test_empty_release_details_url_fails_closed(): void {
		$package  = new SwitchFacadeTestPackage();
		$provider = new SwitchFacadeReleaseProvider( release_url: '' );
		$facade   = $this->make_facade( $package, $provider );

		$result = $facade->check_switch_readiness( 'plugin', self::PLUGIN_ID, 3, 'stable' );
		self::assertSame( 'checked', $result['code'] );
		self::assertSame( 'preflight_unavailable', $result['failure_code'] );
		self::assertSame( 'unable_to_check', $result['failure_reason'] );
	}

	public function test_missing_provider_capability_and_unknown_provider_fail_closed_and_never_render_eight_of_eight_ready(): void {
		$package = new SwitchFacadeTestPackage();

		// Case 1: Provider registered without release capabilities (UnsupportedProviderCapability).
		$partial_provider = new SwitchFacadeNonReleaseProvider();
		$partial_facade   = $this->make_facade( $package, $partial_provider );

		$partial = $partial_facade->check_switch_readiness( 'plugin', self::PLUGIN_ID, 3, 'stable' );
		self::assertTrue( $partial['successful'] );
		self::assertSame( 'checked', $partial['code'] );
		self::assertSame( 'provider_unavailable', $partial['failure_code'] );
		self::assertSame( 'provider_unavailable', $partial['failure_reason'] );

		$readiness = PackageStatusProjection::release_readiness(
			'switch_panel',
			'plugin',
			new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE, 'https://github.com/owner/example', 'example' ),
			null,
			null,
			DeploymentPolicy::MANUAL,
			null,
			array(
				'checked'        => true,
				'failure_code'   => $partial['failure_code'],
				'failure_reason' => $partial['failure_reason'],
			)
		);
		self::assertFalse( $readiness['is_ready'] );
		self::assertSame( 1, $readiness['passed_count'] );
		self::assertSame( 'is-error', $readiness['gates'][0]['state'] );
		self::assertSame( 'is-ok', $readiness['gates'][1]['state'] );

		// Case 2: Unregistered provider (UnknownProvider).
		$unknown_facade = $this->make_facade( $package, null );
		$unknown        = $unknown_facade->check_switch_readiness( 'plugin', self::PLUGIN_ID, 3, 'stable' );
		self::assertTrue( $unknown['successful'] );
		self::assertSame( 'checked', $unknown['code'] );
		self::assertSame( 'provider_unavailable', $unknown['failure_code'] );
		self::assertSame( 'provider_unavailable', $unknown['failure_reason'] );
	}

	public function test_save_refuses_to_persist_when_source_revision_or_credential_generation_changes_in_flight(): void {
		$package      = new SwitchFacadeTestPackage(
			new ManagedRepository( 'gh', 'owner/example', '42', 'main', true, 'profile-a' )
		);
		$branch_store = new SwitchFacadeInMemoryBranchEvidence();
		$check_store  = new SwitchFacadeInMemoryCheckStore( $branch_store );
		$facade       = $this->make_facade( $package, new SwitchFacadeReleaseProvider(), $check_store );

		// 1. Source revision changes while check is in flight -> save refused.
		$first = $facade->check_switch_readiness( 'plugin', self::PLUGIN_ID, 3, 'stable' );
		self::assertSame( 'ready', $first['code'] );
		$first_context = $first['check_context'] ?? null;
		self::assertIsArray( $first_context );
		$package->bump_source_revision( 4 );
		$facade->save_switch_readiness_check(
			'plugin',
			self::PLUGIN_ID,
			self::sample_record( 'stable', 'v2.0.0', '2.0.0', 8 ),
			3,
			$first_context
		);
		self::assertNull( $facade->read_switch_readiness_check( 'plugin', self::PLUGIN_ID ) );

		// 2. Credential replacement bumps generation while check is in flight -> save refused, never stamps new generation.
		$GLOBALS['ran_booster_dashboard_test_transients'] = array();
		$in_flight                                        = $facade->check_switch_readiness( 'plugin', self::PLUGIN_ID, 4, 'stable' );
		self::assertSame( 'ready', $in_flight['code'] );
		$in_flight_context = $in_flight['check_context'] ?? null;
		self::assertIsArray( $in_flight_context );
		$branch_store->bump_profile_generation( 'gh', 'profile-a' );

		$facade->save_switch_readiness_check(
			'plugin',
			self::PLUGIN_ID,
			self::sample_record( 'stable', 'v2.0.0', '2.0.0', 8 ),
			4,
			$in_flight_context
		);
		self::assertNull( $facade->read_switch_readiness_check( 'plugin', self::PLUGIN_ID ) );
		self::assertSame( array(), $check_store->records, 'Stale in-flight check must not write to the option store.' );

		// 3. Positive control: matching revision and unchanged generation persists cleanly.
		$GLOBALS['ran_booster_dashboard_test_transients'] = array();
		$fresh = $facade->check_switch_readiness( 'plugin', self::PLUGIN_ID, 4, 'stable' );
		self::assertSame( 'ready', $fresh['code'] );
		$fresh_context = $fresh['check_context'] ?? null;
		self::assertIsArray( $fresh_context );
		$facade->save_switch_readiness_check(
			'plugin',
			self::PLUGIN_ID,
			self::sample_record( 'stable', 'v2.0.0', '2.0.0', 8 ),
			4,
			$fresh_context
		);
		self::assertNotNull( $facade->read_switch_readiness_check( 'plugin', self::PLUGIN_ID ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_enable_clears_stored_switch_check_record(): void {
		require_once dirname( __DIR__, 2 ) . '/WordPress/ManagedReleaseRuntimeWordPressFunctions.php';
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		$package     = new SwitchFacadeTestPackage();
		$check_store = new SwitchFacadeInMemoryCheckStore( new SwitchFacadeInMemoryBranchEvidence() );
		$facade      = $this->make_facade(
			$package,
			new SwitchFacadeReleaseProvider(),
			$check_store
		);
		$GLOBALS['ran_booster_dashboard_test_filters']['ran_wp_release_updater_install_exact_release_v1'] = array(
			static fn (): array => array(
				'status'               => 'installed',
				'code'                 => 'update_completed',
				'finalization_pending' => false,
				'finalization'         => array(
					'commit'          => 'completed',
					'host_completion' => 'completed',
				),
			),
		);

		$facade->save_switch_readiness_check( 'plugin', self::PLUGIN_ID, self::sample_record( 'stable', 'v2.0.0', '2.0.0', 8 ) );
		self::assertNotNull( $facade->read_switch_readiness_check( 'plugin', self::PLUGIN_ID ) );

		$enabled = $facade->enable(
			'plugin',
			self::PLUGIN_ID,
			3,
			'stable',
			confirmed_release: array(
				'identity'          => 'rel-2',
				'tag'               => 'v2.0.0',
				'version'           => '2.0.0',
				'installed_version' => '1.0.0',
				'confirmation'      => array(
					'artifact_identity' => 'asset-2',
					'artifact_sha256'   => str_repeat( 'a', 64 ),
					'installed_version' => '1.0.0',
				),
			)
		);
		self::assertTrue( $enabled->successful(), $enabled->code() . ': ' . $enabled->message() );
		self::assertSame( 'release_enabled', $enabled->code() );
		self::assertNull( $facade->read_switch_readiness_check( 'plugin', self::PLUGIN_ID ) );
	}

	public function test_local_installed_identity_failure_still_runs_remote_checks_and_preserves_multi_rejections(): void {
		$package        = new SwitchFacadeTestPackage();
		$provider_calls = 0;
		$provider       = new SwitchFacadeReleaseProvider(
			list_releases: static function () use ( &$provider_calls ): RepositoryReleaseCandidateList {
				++$provider_calls;

				return new RepositoryReleaseCandidateList(
					array( new RepositoryReleaseCandidate( 'rel-2', 'v2.0.0', '2.0.0', false, '2026-12-01T12:00:00Z', array( 'example.zip' ) ) )
				);
			},
			inspect: static function () use ( &$provider_calls ): never {
				++$provider_calls;
				throw RepositoryReleaseRejected::from_failures(
					array(
						new ProviderFailure( 'package_update_uri_invalid' ),
						new ProviderFailure( 'release_version_mismatch' ),
						new ProviderFailure( 'archive_php_requirement_incompatible' ),
					)
				);
			}
		);
		$facade         = $this->make_facade( $package, $provider, metadata_eligible: false );

		$result = $facade->check_switch_readiness( 'plugin', self::PLUGIN_ID, 3, 'stable' );
		self::assertTrue( $result['successful'] );
		self::assertSame( 'checked', $result['code'] );
		self::assertTrue( $result['checked'] );
		self::assertSame( 2, $provider_calls, 'Local installed-identity failure must not skip remote release inspection.' );
		self::assertSame( 'package_update_uri_invalid', $result['failure_reason'] );
		self::assertSame(
			array( 'package_update_uri_invalid', 'release_version_mismatch', 'archive_php_requirement_incompatible' ),
			$result['failure_reasons']
		);
	}

	private function make_facade(
		SwitchFacadeTestPackage $package,
		?RepositoryProvider $provider,
		?SwitchToReleasesCheckStore $check_store = null,
		?callable $public_lookup_profile = null,
		?DeploymentAttemptRepository $attempts = null,
		bool $enable_cooldown = false,
		bool $metadata_eligible = true
	): NativeReleaseTrackingFacade {
		require_once dirname( __DIR__, 2 ) . '/WordPress/ManagedReleaseRuntimeWordPressFunctions.php';
		$plugin_path = rtrim( WP_PLUGIN_DIR, '/\\' ) . '/' . self::PLUGIN_ID;
		if ( $metadata_eligible ) {
			if ( ! is_dir( dirname( $plugin_path ) ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create per-test temp header fixture directory.
				mkdir( dirname( $plugin_path ), 0700, true );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write per-test temp Update URI header fixture.
			file_put_contents( $plugin_path, "<?php\n/*\nPlugin Name: Example\nUpdate URI: https://github.com/owner/example\n*/\n" );
		} elseif ( is_file( $plugin_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove temp header fixture to exercise ineligible path.
			unlink( $plugin_path );
		}
		if ( ! $enable_cooldown ) {
			$GLOBALS['ran_booster_dashboard_test_transients'] = array();
		}
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new ManagedReleaseStore();
		$lock      = $this->createStub( WordPressUpdaterLock::class );
		$providers = null === $provider ? new ProviderRegistry() : new ProviderRegistry( array( $provider ) );
		$providers->seal();
		$guard          = new RepositorySourceGuard( new SwitchFacadeSourceGuardDatabase(), $this->createStub( Database::class ) );
		$release_bridge = $provider instanceof SwitchFacadeReleaseProvider
			? $provider->bridge()
			: ( new FakeProtocol13ReleaseBridge() )->bridge();
		$registrar      = new ManagedReleaseTargetRegistrar( $plugins, $themes, $store, $lock, $providers, $guard, attempts: $attempts, release_bridge: $release_bridge );

		return new NativeReleaseTrackingFacade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			public_lookup_profile: $public_lookup_profile,
			source_guard: $guard,
			switch_check_store: $check_store,
			release_bridge: $release_bridge
		);
	}

	/** @return array<string, mixed> */
	private static function sample_record( string $channel, string $tag, string $version, int $passed ): array {
		$gates = array();
		foreach ( SwitchToReleasesCheckStore::GATE_KEYS as $index => $key ) {
			$ok      = $index < $passed;
			$gates[] = array(
				'key'       => $key,
				'label'     => ucfirst( str_replace( '_', ' ', $key ) ),
				'state'     => $ok ? 'is-ok' : 'is-error',
				'passed'    => $ok,
				'message'   => $ok ? 'Passed.' : 'Failed.',
				'fix_url'   => null,
				'fix_label' => null,
			);
		}

		return array(
			'checked_at'      => 1796212800,
			'channel'         => $channel,
			'release_tag'     => $tag,
			'release_version' => $version,
			'gates'           => $gates,
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Local test doubles keep the facade suite self-contained.
final class SwitchFacadeTestPackage extends AbstractPackage {
	public function __construct(
		?ManagedRepository $repository = null,
		private string $version = '1.0.0'
	) {
		$this->repository = $repository ?? new ManagedRepository( 'gh', 'owner/example', '42', 'main' );
		$this->set_source( PackageSource::BRANCH, 3 );
		$this->set_deployment_policy( DeploymentPolicy::MANUAL );
		$this->set_adoption_token( 'gh:42:11111111-1111-4111-8111-111111111111' );
	}

	public function get_identifier(): string {
		return 'example/example.php';
	}

	public function get_version(): string {
		return $this->version;
	}

	public function bump_source_revision( int $revision ): void {
		$this->set_source( PackageSource::BRANCH, $revision );
	}

	protected function runtime_slug(): string {
		return 'example';
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Local test doubles keep the facade suite self-contained.
final class SwitchFacadeSourceGuardDatabase {
	public string $last_error = '';

	public function prepare( string $query, mixed ...$args ): string {
		unset( $args );

		return $query;
	}

	/** @return list<object> */
	public function get_results( string $query ): array {
		unset( $query );

		return array();
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Local test doubles keep the facade suite self-contained.
final class SwitchFacadeUnresolvedAttemptDatabase extends \wpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';

	/** @param mixed ...$args */
	public function prepare( $query, ...$args ): mixed {
		unset( $args );

		return $query;
	}

	/**
	 * @param mixed $query
	 * @param mixed $output
	 * @return list<object>
	 */
	public function get_results( $query = null, $output = 'OBJECT' ): array {
		unset( $query, $output );
		$request = new DeploymentRequest(
			'owner/example',
			null,
			false,
			'main',
			'example',
			null,
			DeploymentPolicy::MANUAL,
			1,
			1048576,
			'example/example.php',
			'gh:42:11111111-1111-4111-8111-111111111111'
		);

		return array(
			(object) array(
				'id'                      => 1,
				'correlation_id'          => str_repeat( 'a', 32 ),
				'source'                  => 'manual',
				'operation'               => 'update',
				'package_type'            => 'plugin',
				'package_slug'            => 'example',
				'package_source'          => 'branch',
				'package_source_revision' => 3,
				'provider'                => 'gh',
				'provider_repository_id'  => '42',
				'requested_ref'           => 'main',
				'resolved_ref'            => null,
				'delivery_id'             => null,
				'delivery_digest'         => null,
				'state'                   => 'running',
				'mutation_started_at'     => null,
				'outcome_code'            => null,
				'request_json'            => $request->to_json(),
				'created_at'              => '2026-12-07 09:00:00',
				'finished_at'             => null,
				'resolved_at'             => null,
				'resolved_by'             => null,
			),
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Local test doubles keep the facade suite self-contained.
final class SwitchFacadeInMemoryBranchEvidence extends RepositoryBranchCheckEvidenceStore {
	/** @var array<string, mixed> */
	public array $records = array();

	/** @return array<array-key, mixed> */
	protected function read_option(): array {
		return $this->records;
	}

	protected function write_option( mixed $expected, array $records ): bool {
		if ( $expected !== $this->records ) {
			return false;
		}
		$this->records = $records;

		return true;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Local test doubles keep the facade suite self-contained.
final class SwitchFacadeInMemoryCheckStore extends SwitchToReleasesCheckStore {
	/** @var array<string, mixed> */
	public array $records = array();

	/** @return array<array-key, mixed> */
	protected function read_option(): array {
		return $this->records;
	}

	protected function write_option( mixed $expected, array $records ): bool {
		if ( $expected !== $this->records ) {
			return false;
		}
		$this->records = $records;

		return true;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Local test doubles keep the facade suite self-contained.
final class SwitchFacadeNonReleaseProvider implements RepositoryProvider {
	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'Non-release fixture', 'https://github.com/', 'Owner' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Local test doubles keep the facade suite self-contained.
final class SwitchFacadeReleaseProvider implements RepositoryProvider, RepositoryReleaseSupport {
	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

	private \Closure $list_releases;
	private \Closure $inspect;
	/** @var array<string, bool> */
	private array $registered_targets = array();

	public function __construct(
		?callable $list_releases = null,
		?callable $inspect = null,
		private ?string $release_url = null
	) {
		$this->list_releases = null === $list_releases
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Fixture callback retains provider method signature.
			? static fn ( string $type, RepositoryReference $repository, string $channel ): RepositoryReleaseCandidateList => new RepositoryReleaseCandidateList(
				array( new RepositoryReleaseCandidate( 'rel-2', 'v2.0.0', '2.0.0', false, '2026-12-01T12:00:00Z', array( 'example.zip' ) ) )
			)
			: \Closure::fromCallable( $list_releases );
		$this->inspect = null === $inspect
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Fixture callback retains provider method signature.
			? static fn ( string $type, RepositoryReference $repository, string $release_id, string $tag, string $channel ): RepositoryReleaseInspection => new RepositoryReleaseInspection(
				$release_id,
				$tag,
				'2.0.0',
				str_repeat( 'a', 40 ),
				'example',
				'example.php',
				'v2:' . str_repeat( 'b', 64 )
			)
			: \Closure::fromCallable( $inspect );
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
	}

	public function expected_update_uri( RepositoryReference $repository ): string {
		return 'https://github.com/' . $repository->locator;
	}

	public function release_details_url( RepositoryReference $repository, string $tag ): string {
		if ( null !== $this->release_url ) {
			return $this->release_url;
		}

		return '' === $tag ? '' : 'https://github.com/' . $repository->locator . '/releases/tag/' . rawurlencode( $tag );
	}

	public function list_releases( RepositoryReference $repository, array $conditional = array(), bool $asset_binding = false ): array {
		unset( $conditional, $asset_binding );
		$listed     = ( $this->list_releases )( 'plugin', $repository, 'stable' );
		$candidates = array();
		foreach ( $listed->candidates as $candidate ) {
			$candidates[] = array(
				'release_identity'      => $candidate->provider_release_id,
				'tag'                   => $candidate->tag,
				'version'               => $candidate->version,
				'draft'                 => false,
				'prerelease'            => $candidate->prerelease,
				'publication_immutable' => $candidate->publication_immutable ?? false,
				'provenance_verified'   => $candidate->provenance_verified ?? false,
				'published_at'          => $candidate->published_at,
				'details_url'           => 'https://github.com/' . $repository->locator . '/releases/tag/' . rawurlencode( $candidate->tag ),
				'expected_asset_names'  => $candidate->expected_asset_names,
				'artifact_identity'     => $candidate->artifact_identity,
				'artifact_sha256'       => $candidate->artifact_sha256,
			);
		}
		$envelope = array(
			'candidates' => $candidates,
		);
		if ( true === $listed->search_exhausted ) {
			$envelope['search_exhausted'] = true;
		}
		if ( null !== $listed->diagnostics ) {
			$envelope['diagnostics'] = $listed->diagnostics;
		}

		return $envelope;
	}

	public function resolve_release( RepositoryReference $repository, string $provider_release_id, ?string $expected_tag = null ): array {
		$tag = $expected_tag ?? 'v2.0.0';

		return array(
			'repository_identity' => (string) ( $repository->provider_repository_id ?? '123456789' ),
			'release_identity'    => $provider_release_id,
			'tag'                 => $tag,
			'draft'               => false,
			'prerelease'          => str_contains( $tag, '-' ),
			'details_url'         => $this->release_details_url( $repository, $tag ),
			'commit_identity'     => str_repeat( 'a', 40 ),
			'artifact_filename'   => 'example.zip',
			'artifact_identity'   => '101',
			'artifact_size'       => 1024,
			'artifact_sha256'     => str_repeat( 'b', 64 ),
			'assurance_facts'     => array(
				'exact_artifact_identity'       => true,
				'exact_commit_identity'         => true,
				'exact_reacquisition_supported' => true,
				'exact_release_identity'        => true,
				'provenance_verified'           => true,
				'publication_immutable'         => true,
				'repository_identity_stable'    => true,
				'trusted_digest_source'         => true,
			),
			'download'            => array(
				'url'             => 'https://github.com/' . $repository->locator . '/releases/download/' . rawurlencode( $tag ) . '/example.zip',
				'allowed_origins' => array( 'https://github.com' ),
			),
		);
	}

	public function bridge(): ManagedReleaseSourceBridge {
		$provider = $this;
		$runtime  = new FakeProtocol13ReleaseBridge(
			inspect_override: static function (
				string $provider_code,
				string $target_type,
				string $locator,
				string $release_id,
				string $tag,
				string $channel,
				array $context
			) use ( $provider ): array {
				unset( $provider_code );
				try {
					$reference  = new RepositoryReference( $locator, (string) $context['repository_id'], false, null );
					$inspection = ( $provider->inspect )( $target_type, $reference, $release_id, $tag, $channel );

					return array(
						'ok'             => true,
						'code'           => 'release_inspected',
						'value'          => FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $inspection ),
						'retry_after'    => null,
						'cleanup_status' => 'complete',
						'rejections'     => null,
						'fault'          => null,
					);
				} catch ( ProviderRequestFailed $failure ) {
					throw $failure;
				} catch ( \Throwable $failure ) {
					return FakeProtocol13ReleaseBridge::failure_envelope(
						ManagedReleaseSourceBridge::translate_exception_to_envelope( $failure, true ),
						'complete'
					);
				}
			},
			acquire_override: static fn (): array => FakeProtocol13ReleaseBridge::failure_envelope(
				ManagedReleaseSourceBridge::translate_exception_to_envelope( RepositoryReleaseRejected::for_reason( 'release_invalid' ), true ),
				'complete'
			),
			target_factory: static function ( string $target_type, array $options ) use ( $provider ): RuntimeUpdaterFacade {
				$metadata_file = is_string( $options['metadata_file'] ?? null ) ? $options['metadata_file'] : '';
				$installed_id  = 'theme' === $target_type ? basename( dirname( $metadata_file ) ) : basename( dirname( $metadata_file ) ) . '/' . basename( $metadata_file );
				$provider->registered_targets[ $target_type . ':' . $installed_id ] = true;

				return new RuntimeUpdaterFacade( $options );
			},
			has_registered_target: static fn ( string $target_type, string $installed_id ): bool => true === ( $provider->registered_targets[ $target_type . ':' . $installed_id ] ?? false )
		);

		return $runtime->bridge();
	}
}
