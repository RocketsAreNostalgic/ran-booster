<?php
/**
 * Runtime integration tests for native check envelopes, candidate rejection diagnostics, two-credential preflight, secret-free fence logging, and activity replay.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\Deployment\DeploymentPolicy;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

final class ManagedReleaseActivityAndCheckEnvelopeTest extends ManagedReleaseRuntimeTestCase {

	public function test_native_check_envelopes_capture_before_work_and_reject_foreign_or_malformed_reports(): void {
		$package                                     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$connection                                  = new \RAN\Tests\Activity\ActivityConnection();
		$activity                                    = new \RAN\Activity\ActivityStore( $connection );
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$GLOBALS['ran_booster_activity_options']     = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		[$registrar]                                 = $this->native_plugin_registrar( $package, activity: $activity );
		self::assertNotNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		$context = ( new \RAN\Deployment\RepositoryBranchCheckEvidenceStore() )->activity_context( 'plugin', $package, 'release.check' );
		self::assertNotNull( $context['adoption_token'] );
		$started = array(
			'check_id'            => str_repeat( 'a', 32 ),
			'network_id'          => 1,
			'blog_id'             => 1,
			'target_type'         => 'plugin',
			'installed_identity'  => self::NATIVE_PLUGIN,
			'provider_code'       => 'github',
			'repository_identity' => '123456789',
			'channel'             => 'stable',
			'binding_hash'        => str_repeat( 'b', 64 ),
		);
		foreach ( array( array( 'blog_id' => 2 ), array( 'repository_identity' => 'foreign' ), array( 'channel' => 'prerelease' ), array( 'binding_hash' => 'bad' ) ) as $wrong ) {
			$registrar->activity_check_started( array_replace( $started, $wrong ) );
		}
		self::assertCount( 0, $connection->inserted );
		$registrar->activity_check_started( $started );
		$registrar->activity_check_started( $started );
		self::assertCount( 1, $connection->inserted );
		self::assertSame( \RAN\AdoptionIdentity::of( $package ), $connection->inserted[0]['adoption_token'] );
		$completed = array(
			'check_id'                  => $started['check_id'],
			'status'                    => 'succeeded',
			'reason'                    => 'candidate_rejected',
			'relationship'              => 'newer',
			'installed_version'         => '1.0.0',
			'candidate_version'         => '2.0.0',
			'offered_version'           => null,
			'candidate_validation_code' => 'candidate_validation_failed',
			'rejections'                => array(),
			'fault'                     => null,
		);
		$count     = count( $connection->queries );
		$registrar->activity_check_completed( $completed );
		self::assertCount( $count, $connection->queries );
		$completed['status'] = 'rejected';
		$registrar->activity_check_completed( $completed );
		$completion = end( $connection->prepared );
		self::assertIsArray( $completion );
		self::assertSame( 'rejected', $completion['args'][0] );
		self::assertSame( 'none', $completion['args'][5] );
		self::assertSame( 1, $completion['args'][7] );
		$missing = $completed;
		unset( $missing['offered_version'] );
		$missing['extra'] = null;
		$count            = count( $connection->queries );
		$registrar->activity_check_completed( $missing );
		self::assertCount( $count, $connection->queries );
	}

	public function test_producer_shaped_candidate_validation_codes_complete_activity_and_project_into_messages_and_support_report(): void {
		[$registrar, , $connection] = $this->recording_world();
		$cases                      = array(
			array(
				'check_id'                  => str_repeat( '1', 32 ),
				'status'                    => 'rejected',
				'reason'                    => 'candidate_rejected',
				'relationship'              => 'newer',
				'installed_version'         => '1.0.0',
				'candidate_version'         => '2.0.0',
				'offered_version'           => null,
				'candidate_validation_code' => 'candidate_admission_rejected',
				'expected_reason'           => 'candidate_admission_rejected',
				'expected_message'          => 'The release candidate was not admitted for installation.',
				'expected_check_code'       => 'refresh_rejected',
			),
			array(
				'check_id'                  => str_repeat( '2', 32 ),
				'status'                    => 'failed',
				'reason'                    => 'candidate_invalid',
				'relationship'              => null,
				'installed_version'         => '1.0.0',
				'candidate_version'         => null,
				'offered_version'           => null,
				'candidate_validation_code' => 'candidate_list_invalid',
				'expected_reason'           => 'candidate_list_invalid',
				'expected_message'          => 'The available release list could not be validated.',
				'expected_check_code'       => 'refresh_check_failed',
			),
			array(
				'check_id'                  => str_repeat( '3', 32 ),
				'status'                    => 'succeeded',
				'reason'                    => 'no_newer_candidate',
				'relationship'              => 'same',
				'installed_version'         => '1.0.0',
				'candidate_version'         => '1.0.0',
				'offered_version'           => null,
				'candidate_validation_code' => 'candidate_not_newer',
				'expected_reason'           => 'candidate_not_newer',
				'expected_message'          => 'The release candidate is not newer than the installed version.',
				'expected_check_code'       => 'release_current',
			),
		);

		foreach ( $cases as $index => $case ) {
			$registrar->activity_check_started(
				array(
					'check_id'            => $case['check_id'],
					'network_id'          => 1,
					'blog_id'             => 1,
					'target_type'         => 'plugin',
					'installed_identity'  => self::NATIVE_PLUGIN,
					'provider_code'       => 'github',
					'repository_identity' => '123456789',
					'channel'             => 'stable',
					'binding_hash'        => str_repeat( 'b', 64 ),
				)
			);
			$registrar->activity_check_completed(
				array(
					'check_id'                  => $case['check_id'],
					'status'                    => $case['status'],
					'reason'                    => $case['reason'],
					'relationship'              => $case['relationship'],
					'installed_version'         => $case['installed_version'],
					'candidate_version'         => $case['candidate_version'],
					'offered_version'           => $case['offered_version'],
					'candidate_validation_code' => $case['candidate_validation_code'],
					'rejections'                => array(),
					'fault'                     => null,
				)
			);

			self::assertSame(
				array(
					'status' => $case['status'],
					'reason' => $case['expected_reason'],
				),
				$registrar->check_outcome( 'plugin', self::NATIVE_PLUGIN )
			);
			$row = $connection->rows[ $index ];
			self::assertSame( $case['status'], $row['status'] );
			self::assertSame( $case['expected_reason'], $row['reason'] );
			self::assertSame( $case['expected_message'], \RAN\Admin\DeploymentOutcomeMessage::for_activity( (string) $row['status'], (string) $row['reason'] ) );
			self::assertSame(
				$case['expected_check_code'],
				\RAN\Admin\ReleaseManagement\ReleaseTrackingOperations::check_code(
					array(
						'status' => (string) $row['status'],
						'reason' => (string) $row['reason'],
					)
				)
			);
		}

		$read_connection               = new \RAN\Tests\Activity\ActivityConnection();
		$read_connection->read_results = array(
			array_map( static fn ( array $row ): object => (object) $row, $connection->rows ),
		);
		$report                        = new \RAN\Troubleshooting\SupportReport(
			new \RAN\Troubleshooting\InstallationFacts( new \RAN\RepositoryProvider\ProviderRegistry() ),
			activity: new \RAN\Activity\ActivityStore( $read_connection )
		);
		$decoded                       = json_decode( $report->generate( array() )['text'], true, 512, JSON_THROW_ON_ERROR );
		$records                       = $decoded['sections']['activity']['data']['records'];
		self::assertSame(
			array( 'candidate_admission_rejected', 'candidate_list_invalid', 'candidate_not_newer' ),
			array_column( $records, 'reason' )
		);
		self::assertSame(
			array( 'rejected', 'failed', 'succeeded' ),
			array_column( $records, 'status' )
		);
	}

	public function test_direct_candidate_admission_rejected_reason_completes_activity_and_records_outcome(): void {
		[$registrar, , $connection] = $this->recording_world();
		$check_id                   = str_repeat( '4', 32 );
		$registrar->activity_check_started(
			array(
				'check_id'            => $check_id,
				'network_id'          => 1,
				'blog_id'             => 1,
				'target_type'         => 'plugin',
				'installed_identity'  => self::NATIVE_PLUGIN,
				'provider_code'       => 'github',
				'repository_identity' => '123456789',
				'channel'             => 'stable',
				'binding_hash'        => str_repeat( 'b', 64 ),
			)
		);
		$registrar->activity_check_completed(
			array(
				'check_id'                  => $check_id,
				'status'                    => 'rejected',
				'reason'                    => 'candidate_admission_rejected',
				'relationship'              => 'newer',
				'installed_version'         => '1.0.0',
				'candidate_version'         => '2.0.0',
				'offered_version'           => null,
				'candidate_validation_code' => 'candidate_admission_rejected',
				'rejections'                => array(),
				'fault'                     => null,
			)
		);

		self::assertSame(
			array(
				'status' => 'rejected',
				'reason' => 'candidate_admission_rejected',
			),
			$registrar->check_outcome( 'plugin', self::NATIVE_PLUGIN )
		);
		self::assertCount( 1, $connection->rows );
		self::assertSame( 'rejected', $connection->rows[0]['status'] );
		self::assertSame( 'candidate_admission_rejected', $connection->rows[0]['reason'] );
	}

	public function test_inspect_candidate_preserves_all_20_concrete_rejection_details_and_provider_failures(): void {
		$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore(
			array(
				"plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ),
			)
		);
		$lock      = new RuntimeUpdaterLock();
		$rejection = new class() {
			public ?\Throwable $throwable = null;
		};
		$providers = $this->release_metadata_registry(
			list_releases: static function () use ( $rejection ): RepositoryReleaseCandidateList {
				if ( $rejection->throwable instanceof \Throwable ) {
					throw $rejection->throwable;
				}
				return new RepositoryReleaseCandidateList(
					array(
						new RepositoryReleaseCandidate( '101', 'v2.0.0', '2.0.0', false, '2026-01-01T00:00:00Z', array( 'example.zip' ) ),
					)
				);
			},
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The release-runtime fixture callback retains the registered inspect callable signature.
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag ) use ( $rejection ): RepositoryReleaseInspection {
				unset( $type, $repository );
				if ( $rejection->throwable instanceof \Throwable ) {
					throw $rejection->throwable;
				}
				return new RepositoryReleaseInspection( $release_id, $tag, '2.0.0', str_repeat( 'a', 40 ), 'example', 'example.php', 'v2:' . str_repeat( 'b', 64 ) );
			}
		);
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);
		$scope  = $facade->nonce_action( 'inspect_candidate', 'plugin', 'example/example.php', 1, 'stable' );

		$details = array(
			'digest_missing',
			'download_digest_mismatch',
			'package_asset_missing',
			'package_asset_ambiguous',
			'package_type_mismatch',
			'package_header_missing',
			'package_header_invalid',
			'package_header_ambiguous',
			'release_version_mismatch',
			'release_version_invalid',
			'package_update_uri_missing',
			'package_update_uri_invalid',
			'package_compatibility_invalid',
			'package_archive_too_large',
			'package_archive_size_invalid',
			'package_archive_unreadable',
			'package_archive_entry_limit',
			'package_archive_path_unsafe',
			'package_archive_path_duplicate',
			'package_archive_root_invalid',
		);
		self::assertCount( 20, $details );

		foreach ( $details as $detail ) {
			$rejection->throwable = RepositoryReleaseRejected::for_reason( $detail );
			$preflight            = $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '101', 'v2.0.0', 'stable' );

			self::assertNotNull( $preflight, $detail );
			self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $preflight->code(), $detail );
			self::assertSame( $detail, $preflight->reason_code(), $detail );
		}

		// Generic release_incompatible without a gate-specific code still fails closed to null.
		$rejection->throwable = RepositoryReleaseRejected::for_reason( 'release_incompatible' );
		self::assertNull( $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '102', 'v2.0.0', 'stable' ) );

		// PHP-only and WordPress-only incompatibility stay distinct through both inspect_candidate() and ManagedReleaseBrowserOperations::inspect().
		$operations = new \RAN\Admin\ReleaseManagement\ManagedReleaseBrowserOperations( $facade );
		foreach ( array( 'archive_php_requirement_incompatible', 'archive_wordpress_requirement_incompatible' ) as $compat_reason ) {
			$rejection->throwable = RepositoryReleaseRejected::for_reason( $compat_reason );

			$preflight = $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '104', 'v2.0.0', 'stable' );
			self::assertNotNull( $preflight, $compat_reason );
			self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $preflight->code(), $compat_reason );
			self::assertSame( $compat_reason, $preflight->reason_code(), $compat_reason );

			$inspected = $operations->inspect( 'plugin', 'example/example.php', 1, '104', 'v2.0.0', 'stable', $scope );
			self::assertFalse( $inspected['successful'], $compat_reason );
			self::assertSame( 'unable_to_check', $inspected['code'], $compat_reason );
			self::assertSame( array( 'rejection_reason' => $compat_reason ), $inspected['data'], $compat_reason );
		}

		// Non-rate-limit ProviderFailure reasons are preserved across managed list, inspect, and browser operations.
		foreach ( array( 'credential_expired', 'permission_denied', 'http_5xx' ) as $reason ) {
			$rejection->throwable = new \RAN\RepositoryProvider\ProviderRequestFailed( new ProviderFailure( $reason ) );

			$listed = $operations->list_candidates( 'plugin', 'example/example.php', 1, 'stable' );
			self::assertSame( 'unable_to_check', $listed['code'], $reason );
			self::assertSame( array( 'provider_failure' => $reason ), $listed['data'], $reason );
			self::assertSame( $reason, $facade->lookup_provider_failure(), $reason );

			$inspected = $operations->inspect( 'plugin', 'example/example.php', 1, '103', 'v2.0.0', 'stable', $scope );
			self::assertSame( 'unable_to_check', $inspected['code'], $reason );
			self::assertSame( array( 'provider_failure' => $reason ), $inspected['data'], $reason );
			self::assertSame( $reason, $facade->lookup_provider_failure(), $reason );
		}

		// Branch preflight also preserves closed non-rate-limit ProviderFailure reasons.
		$branch_package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 2 );
		$branch_plugins = $this->createStub( PluginRepository::class );
		$branch_plugins->method( 'booster_plugin_from_file' )->willReturn( $branch_package );
		$branch_facade        = $this->facade(
			$branch_plugins,
			$themes,
			$store,
			$this->registrar( $branch_plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);
		$rejection->throwable = new \RAN\RepositoryProvider\ProviderRequestFailed( new ProviderFailure( 'credential_expired' ) );
		$branch_preflight     = $branch_facade->preflight( 'plugin', 'example/example.php', 2, 'stable' );
		self::assertNotNull( $branch_preflight );
		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $branch_preflight->code() );
		self::assertSame( 'credential_expired', $branch_preflight->reason_code() );
		self::assertSame( 'credential_expired', $branch_facade->lookup_provider_failure() );

		// ProviderRequestFailed with rate_limited preserves cooldown metadata and returns rate_limited preflight.
		$GLOBALS['ran_booster_cooldown_transients'] = array();
		try {
			$rejection->throwable = new \RAN\RepositoryProvider\ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 180 ) );
			$rate_limited         = $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '103', 'v2.0.0', 'stable' );

			self::assertNotNull( $rate_limited );
			self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $rate_limited->code() );
			self::assertSame( 'rate_limited', $rate_limited->reason_code() );
			self::assertSame( 'rate_limited', $facade->lookup_provider_failure() );
			self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
			self::assertIsInt( $facade->lookup_rate_limit()['retry_at'] ?? null );
		} finally {
			unset( $GLOBALS['ran_booster_cooldown_transients'] );
		}

		// Plain legacy provider exceptions (e.g., locked GitHub provider RuntimeException with HTTP status code 502/503)
		// preserve closed ProviderFailure reasons across managed list, inspect, and branch preflight without synthesizing cooldowns.
		$GLOBALS['ran_booster_cooldown_transients'] = array();
		try {
			foreach ( array(
				401 => 'credential_rejected',
				403 => 'permission_denied',
				404 => 'repository_not_found_or_no_access',
				502 => 'http_5xx',
				503 => 'http_5xx',
			) as $status_code => $expected_reason ) {
				$rejection->throwable = new \RuntimeException( 'Upstream failed', $status_code );

				$listed = $operations->list_candidates( 'plugin', 'example/example.php', 1, 'stable' );
				self::assertSame( 'unable_to_check', $listed['code'], (string) $status_code );
				self::assertSame( array( 'provider_failure' => $expected_reason ), $listed['data'], (string) $status_code );
				self::assertSame( $expected_reason, $facade->lookup_provider_failure(), (string) $status_code );
				self::assertNull( $facade->lookup_rate_limit(), (string) $status_code );
				self::assertNull( $facade->anonymous_rate_limit_provider(), (string) $status_code );
				self::assertSame( array(), $GLOBALS['ran_booster_cooldown_transients'], (string) $status_code );

				$inspected = $operations->inspect( 'plugin', 'example/example.php', 1, '103', 'v2.0.0', 'stable', $scope );
				self::assertSame( 'unable_to_check', $inspected['code'], (string) $status_code );
				self::assertSame( array( 'provider_failure' => $expected_reason ), $inspected['data'], (string) $status_code );
				self::assertSame( $expected_reason, $facade->lookup_provider_failure(), (string) $status_code );
				self::assertNull( $facade->lookup_rate_limit(), (string) $status_code );
				self::assertNull( $facade->anonymous_rate_limit_provider(), (string) $status_code );
				self::assertSame( array(), $GLOBALS['ran_booster_cooldown_transients'], (string) $status_code );

				$legacy_preflight = $branch_facade->preflight( 'plugin', 'example/example.php', 2, 'stable' );
				self::assertNotNull( $legacy_preflight, (string) $status_code );
				self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $legacy_preflight->code(), (string) $status_code );
				self::assertSame( $expected_reason, $legacy_preflight->reason_code(), (string) $status_code );
				self::assertSame( $expected_reason, $branch_facade->lookup_provider_failure(), (string) $status_code );
				self::assertNull( $branch_facade->lookup_rate_limit(), (string) $status_code );
				self::assertNull( $branch_facade->anonymous_rate_limit_provider(), (string) $status_code );
				self::assertSame( array(), $GLOBALS['ran_booster_cooldown_transients'], (string) $status_code );
			}

			// Plain legacy 429 RuntimeException classifies as rate_limited without inventing a cooldown timestamp.
			$rejection->throwable = new \RuntimeException( 'Rate limited', 429 );
			$listed_429           = $operations->list_candidates( 'plugin', 'example/example.php', 1, 'stable' );
			self::assertSame( 'unable_to_check', $listed_429['code'] );
			self::assertSame( 'rate_limited', $listed_429['data']['provider_failure'] ?? null );
			self::assertSame( 'rate_limited', $listed_429['data']['rejection_reason'] ?? null );
			self::assertSame( 'gh', $listed_429['data']['rate_limited_provider'] ?? null );
			$rate_limit_429 = $listed_429['data']['rate_limit'] ?? null;
			self::assertIsArray( $rate_limit_429 );
			self::assertNull( $rate_limit_429['retry_at'] );
			self::assertSame( array(), $GLOBALS['ran_booster_cooldown_transients'] );

			// Unrecognized plain RuntimeException (code 0) is never misclassified as a provider failure.
			$rejection->throwable = new \RuntimeException( 'Unexpected internal error', 0 );
			$listed_unrecognized  = $operations->list_candidates( 'plugin', 'example/example.php', 1, 'stable' );
			self::assertSame( 'unable_to_check', $listed_unrecognized['code'] );
			self::assertSame( array(), $listed_unrecognized['data'] );
			self::assertNull( $facade->lookup_provider_failure() );

			$inspected_unrecognized = $operations->inspect( 'plugin', 'example/example.php', 1, '103', 'v2.0.0', 'stable', $scope );
			self::assertSame( 'unable_to_check', $inspected_unrecognized['code'] );
			self::assertSame( array(), $inspected_unrecognized['data'] );
			self::assertNull( $facade->lookup_provider_failure() );

			$preflight_unrecognized = $branch_facade->preflight( 'plugin', 'example/example.php', 2, 'stable' );
			self::assertNotNull( $preflight_unrecognized );
			self::assertSame( 'provider_unavailable', $preflight_unrecognized->reason_code() );
			self::assertNull( $branch_facade->lookup_provider_failure() );
		} finally {
			unset( $GLOBALS['ran_booster_cooldown_transients'] );
		}
	}

	public function test_two_credential_branch_preflight_resets_lookup_failure_before_each_attempt(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			credential_id: 'package-profile',
			source: PackageSource::BRANCH,
			source_revision: 2
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$store  = new RuntimeReleaseStore();
		$lock   = new RuntimeUpdaterLock();
		$state  = new class() {
			/** @var list<string|null> */
			public array $attempts             = array();
			public bool $succeed_second_lookup = false;
		};

		$providers = $this->release_metadata_registry(
			list_releases: static function ( string $type, RepositoryReference $repository, string $channel ) use ( $state ): RepositoryReleaseCandidateList {
				unset( $type, $channel );
				$state->attempts[] = $repository->credential_id;
				if ( 'package-profile' === $repository->credential_id ) {
					throw new \RuntimeException( 'Upstream', 503 );
				}
				if ( ! $state->succeed_second_lookup ) {
					throw new \RuntimeException( 'Unexpected', 0 );
				}
				return new RepositoryReleaseCandidateList(
					array(
						new RepositoryReleaseCandidate( '101', 'v2.0.0', '2.0.0', false, '2026-01-01T00:00:00Z', array( 'example.zip' ) ),
					)
				);
			},
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The release-runtime fixture callback retains the registered inspect callable signature.
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag ): RepositoryReleaseInspection {
				unset( $type, $repository );
				return new RepositoryReleaseInspection( $release_id, $tag, '2.0.0', str_repeat( 'a', 40 ), 'example', 'example.php', 'v2:' . str_repeat( 'b', 64 ) );
			}
		);
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true,
			public_lookup_profile: static fn (): string => 'public-profile'
		);

		// Attempt 1 fails with legacy HTTP 503, Attempt 2 fails with unclassified code-0 exception -> lookup_provider_failure() is cleared to null.
		$preflight = $facade->preflight( 'plugin', 'example/example.php', 2, 'stable' );
		self::assertNotNull( $preflight );
		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $preflight->code() );
		self::assertSame( 'provider_unavailable', $preflight->reason_code() );
		self::assertNull( $facade->lookup_provider_failure() );
		self::assertNull( $facade->lookup_rate_limit() );
		self::assertNull( $facade->anonymous_rate_limit_provider() );
		self::assertSame( array( 'package-profile', 'public-profile' ), $state->attempts );

		// Attempt 1 fails with legacy HTTP 503, Attempt 2 succeeds -> READY with cleared lookup failure state.
		$state->attempts              = array();
		$state->succeed_second_lookup = true;
		$recovered                    = $facade->preflight( 'plugin', 'example/example.php', 2, 'stable' );
		self::assertNotNull( $recovered );
		self::assertTrue( $recovered->ready() );
		self::assertNull( $facade->lookup_provider_failure() );
		self::assertNull( $facade->lookup_rate_limit() );
		self::assertNull( $facade->anonymous_rate_limit_provider() );
		self::assertSame( array( 'package-profile', 'public-profile' ), $state->attempts );
	}

	public function test_native_download_and_mutation_fence_catches_log_secret_free_exceptions(): void {
		$directory = sys_get_temp_dir() . '/ran-registrar-catches-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new \RAN\Logging\TemporaryDebugCapture( $directory . '/secrets.json' );
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			$throwing_plugins = $this->createStub( PluginRepository::class );
			$throwing_plugins->method( 'booster_plugin_from_file' )->willThrowException( new \RuntimeException( 'ghp_secret_snapshot_failure_1234567890' ) );
			$registrar  = new ManagedReleaseTargetRegistrar(
				$throwing_plugins,
				$this->createStub( ThemeRepository::class ),
				new RuntimeReleaseStore(),
				new RuntimeUpdaterLock(),
				new ProviderRegistry()
			);
			$hook_extra = array(
				'action' => 'update',
				'type'   => 'plugin',
				'plugin' => self::NATIVE_PLUGIN,
			);

			$download_reply = $registrar->authorize_native_download( false, 'token', new \stdClass(), $hook_extra );
			$fence_reply    = $registrar->fence_native_mutation( true, $hook_extra );

			self::assertInstanceOf( \WP_Error::class, $download_reply );
			self::assertSame( 'ran_booster_native_update_authority_changed', $download_reply->get_error_code() );
			self::assertInstanceOf( \WP_Error::class, $fence_reply );
			self::assertSame( 'ran_booster_native_update_authority_changed', $fence_reply->get_error_code() );

			$lines = array_column( $capture->snapshot()['entries'], 'line' );
			self::assertCount( 2, $lines );
			self::assertStringContainsString( '"step":"authorize_native_download"', $lines[0] );
			self::assertStringContainsString( '"step":"fence_native_mutation"', $lines[1] );
			foreach ( $lines as $line ) {
				self::assertStringContainsString( '"operation":"plugin"', $line );
				self::assertStringContainsString( '"exception_class":"RuntimeException"', $line );
				self::assertStringNotContainsString( 'ghp_secret_snapshot_failure', $line );
			}
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			foreach ( (array) glob( $directory . '/*' ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
				unlink( (string) $file );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
	}

	public function test_unmanaged_and_removed_targets_do_not_create_native_check_history(): void {
		$package                                 = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$connection                              = new \RAN\Tests\Activity\ActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$removed                                 = false;
		$reads                                   = 0;
		[$registrar]                             = $this->native_plugin_registrar(
			$package,
			static function () use ( $package, &$removed, &$reads ): Package {
				++$reads;
				// @phpstan-ignore if.alwaysFalse (This callback runs again after the captured flag changes below.)
				if ( $removed ) {
					throw new \RAN\Storage\PluginNotFound();
				}
				return $package;
			},
			new \RAN\Activity\ActivityStore( $connection )
		);
		$event                                   = array(
			'check_id'            => str_repeat( 'a', 32 ),
			'network_id'          => 1,
			'blog_id'             => 1,
			'target_type'         => 'plugin',
			'installed_identity'  => 'unmanaged/plugin.php',
			'provider_code'       => 'github',
			'repository_identity' => '123456789',
			'channel'             => 'stable',
			'binding_hash'        => str_repeat( 'b', 64 ),
		);
		$before                                  = $reads;
		$registrar->activity_check_started( $event );
		self::assertSame( $before, $reads );
		$removed                     = true;
		$event['installed_identity'] = self::NATIVE_PLUGIN;
		$registrar->activity_check_started( $event );
		self::assertSame( array(), $connection->inserted );
	}

	public function test_native_refresh_and_stale_registration_do_not_invent_check_history(): void {
		$package                                     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$replacement                                 = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, uuid: '22222222-2222-4222-8222-222222222222' );
		$connection                                  = new \RAN\Tests\Activity\ActivityConnection();
		$activity                                    = new \RAN\Activity\ActivityStore( $connection );
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$GLOBALS['ran_booster_activity_options']     = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		[$registrar, , $target]                      = $this->native_plugin_registrar( $package, $replacement, $activity );
		$target->refresh();
		$registrar->activity_check_started(
			array(
				'check_id'            => str_repeat( 'a', 32 ),
				'network_id'          => 1,
				'blog_id'             => 1,
				'target_type'         => 'plugin',
				'installed_identity'  => self::NATIVE_PLUGIN,
				'provider_code'       => 'github',
				'repository_identity' => '123456789',
				'channel'             => 'stable',
				'binding_hash'        => str_repeat( 'b', 64 ),
			)
		);
		self::assertSame( array(), $connection->inserted );
	}

	public function test_activity_check_completed_persists_multi_rejections_and_replays_readiness_without_provider_calls(): void {
		[$registrar, , $connection, $package] = $this->recording_world();
		$check_id                             = str_repeat( 'c', 32 );
		$start_event                          = array(
			'check_id'            => $check_id,
			'network_id'          => 1,
			'blog_id'             => 1,
			'target_type'         => 'plugin',
			'installed_identity'  => self::NATIVE_PLUGIN,
			'provider_code'       => 'github',
			'repository_identity' => '123456789',
			'channel'             => 'stable',
			'binding_hash'        => str_repeat( 'b', 64 ),
		);
		$registrar->activity_check_started( $start_event );
		$registrar->activity_check_completed(
			array(
				'check_id'                  => $check_id,
				'status'                    => 'rejected',
				'reason'                    => 'candidate_rejected',
				'relationship'              => 'newer',
				'installed_version'         => '1.0.0',
				'candidate_version'         => '2.0.0',
				'offered_version'           => null,
				'candidate_validation_code' => null,
				'rejections'                => array(
					'header_update_uri_mismatch',
					'header_version_mismatch',
					'header_requires_php_unmet',
					'header_requires_wp_unmet',
					'header_update_uri_mismatch',
					'unclosed_ignored_code',
					42,
				),
				'fault'                     => null,
			)
		);

		$expected_reasons = array(
			'package_update_uri_invalid',
			'release_version_mismatch',
			'archive_php_requirement_incompatible',
			'archive_wordpress_requirement_incompatible',
		);

		$last_check = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $last_check );
		self::assertSame( 'rejected', $last_check['status'] );
		self::assertSame( 'candidate_rejected', $last_check['reason'] );
		self::assertSame( $expected_reasons, $last_check['rejections'] ?? null );

		// Fresh package-page readiness projection reads every stored rejection with zero provider calls.
		$status    = new \RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus(
			'plugin',
			self::NATIVE_PLUGIN,
			'release_asset',
			1,
			'123456789',
			'manual',
			new \RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility(
				\RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility::ELIGIBLE,
				'https://github.com/example/example',
				'example'
			),
			null,
			'example',
			'1.0.0',
			'',
			false,
			'',
			'',
			'',
			'stable'
		);
		$readiness = \RAN\Admin\PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			$last_check,
			DeploymentPolicy::MANUAL
		);
		self::assertFalse( $readiness['is_ready'] );
		self::assertSame( '4 of 8 ready', $readiness['badge_label'] );
		self::assertSame( 'is-pending', $readiness['gates'][4]['state'] );
		self::assertFalse( $readiness['gates'][4]['passed'] );
		self::assertSame( 'is-error', $readiness['gates'][5]['state'] );
		self::assertSame( 'is-error', $readiness['gates'][6]['state'] );
		self::assertSame( 'is-error', $readiness['gates'][7]['state'] );
		self::assertSame( 'The release ZIP requires a different WordPress and PHP version.', $readiness['gates'][7]['message'] );

		// Negative control 1: non-rejected status ignores any passed rejections list.
		$ok_check_id             = str_repeat( 'd', 32 );
		$start_event['check_id'] = $ok_check_id;
		$registrar->activity_check_started( $start_event );
		$registrar->activity_check_completed(
			array(
				'check_id'                  => $ok_check_id,
				'status'                    => 'succeeded',
				'reason'                    => 'no_newer_candidate',
				'relationship'              => 'same',
				'installed_version'         => '1.0.0',
				'candidate_version'         => '1.0.0',
				'offered_version'           => null,
				'candidate_validation_code' => null,
				'rejections'                => array( 'header_update_uri_mismatch', 'digest_missing' ),
				'fault'                     => null,
			)
		);
		$ok_last = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $ok_last );
		self::assertSame( 'succeeded', $ok_last['status'] );
		self::assertArrayNotHasKey( 'rejections', $ok_last );
		$ok_row = end( $connection->rows );
		self::assertIsArray( $ok_row );
		$ok_facts = json_decode( (string) $ok_row['facts'], true );
		self::assertIsArray( $ok_facts );
		self::assertArrayNotHasKey( 'rejections', $ok_facts );

		// Negative control 2: malformed / unclosed rejections are never stored.
		$bad_check_id            = str_repeat( 'e', 32 );
		$start_event['check_id'] = $bad_check_id;
		$registrar->activity_check_started( $start_event );
		$registrar->activity_check_completed(
			array(
				'check_id'                  => $bad_check_id,
				'status'                    => 'rejected',
				'reason'                    => 'candidate_rejected',
				'relationship'              => 'newer',
				'installed_version'         => '1.0.0',
				'candidate_version'         => '2.0.0',
				'offered_version'           => null,
				'candidate_validation_code' => null,
				'rejections'                => array( 'not_a_closed_code', '<script>alert(1)</script>', '' ),
				'fault'                     => null,
			)
		);
		$bad_last = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $bad_last );
		self::assertSame( 'rejected', $bad_last['status'] );
		self::assertArrayNotHasKey( 'rejections', $bad_last );

		// Negative control 3: already-mapped Core preflight codes persist and deduplicate cleanly alongside updater codes.
		$mapped_id               = str_repeat( '0', 31 ) . '9';
		$start_event['check_id'] = $mapped_id;
		$registrar->activity_check_started( $start_event );
		$registrar->activity_check_completed(
			array(
				'check_id'                  => $mapped_id,
				'status'                    => 'rejected',
				'reason'                    => 'candidate_rejected',
				'relationship'              => null,
				'installed_version'         => null,
				'candidate_version'         => null,
				'offered_version'           => null,
				'candidate_validation_code' => null,
				'rejections'                => array( 'package_update_uri_invalid', 'header_update_uri_mismatch', 'digest_missing' ),
				'fault'                     => null,
			)
		);
		$mapped_last = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $mapped_last );
		self::assertSame( array( 'package_update_uri_invalid', 'digest_missing' ), $mapped_last['rejections'] ?? null );

		// Negative control 4: empty rejections list remains green.
		$one_arg_id              = str_repeat( 'f', 32 );
		$start_event['check_id'] = $one_arg_id;
		$registrar->activity_check_started( $start_event );
		$registrar->activity_check_completed(
			array(
				'check_id'                  => $one_arg_id,
				'status'                    => 'rejected',
				'reason'                    => 'candidate_rejected',
				'relationship'              => null,
				'installed_version'         => null,
				'candidate_version'         => null,
				'offered_version'           => null,
				'candidate_validation_code' => null,
				'rejections'                => array(),
				'fault'                     => null,
			)
		);
		$one_arg_last = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $one_arg_last );
		self::assertSame( 'rejected', $one_arg_last['status'] );
		self::assertArrayNotHasKey( 'rejections', $one_arg_last );
		unset( $package );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_native_release_updates_and_switches_record_activity_and_secret_free_boundary_logs(): void {
		$package                                     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$connection                                  = new \RAN\Tests\Activity\ActivityConnection();
		$activity                                    = new \RAN\Activity\ActivityStore( $connection );
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$GLOBALS['ran_booster_activity_options']     = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		[$registrar]                                 = $this->native_plugin_registrar( $package, activity: $activity );
		$directory                                   = sys_get_temp_dir() . '/ran-native-release-log-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new \RAN\Logging\TemporaryDebugCapture( $directory . '/secrets.json' );
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			$hook_extra = self::NATIVE_EXTRA + array(
				'temp_backup' => array( 'slug' => 'example' ),
			);
			$upgrader   = (object) array(
				'bulk'   => false,
				'skin'   => (object) array( 'result' => null ),
				'result' => null,
			);

			// 1. Authorized download -> fenced mutation -> verified GitHub provider completion records package.update succeeded.
			self::assertFalse( $registrar->authorize_native_download( false, 'https://example.test/release.zip', $upgrader, $hook_extra ) );
			self::assertFalse( $registrar->fence_native_mutation( false, $hook_extra ) );
			$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
			$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );

			// 2. Uncertain GitHub completion keeps package.update incomplete with release_update.unconfirmed.
			self::assertFalse( $registrar->authorize_native_download( false, 'https://example.test/release.zip', $upgrader, $hook_extra ) );
			self::assertFalse( $registrar->fence_native_mutation( false, $hook_extra ) );
			$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
			$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'uncertain' );

			// 3. WP_Error upgrader failure with temp_backup schedules deferred restore and never logs raw error text.
			self::assertFalse( $registrar->authorize_native_download( false, 'https://example.test/release.zip', $upgrader, $hook_extra ) );
			self::assertFalse( $registrar->fence_native_mutation( false, $hook_extra ) );
			$failed_upgrader = (object) array(
				'bulk'   => false,
				'skin'   => (object) array( 'result' => new \WP_Error( 'copy_failed', 'ghp_secret_upgrader_canary_1234567890' ) ),
				'result' => null,
			);
			$registrar->complete_native_mutation( $failed_upgrader, $hook_extra );
			foreach ( $this->shutdown_rechecks() as $action ) {
				( $action['callback'] )();
			}

			self::assertCount( 3, $connection->inserted );
			self::assertSame( array( 'package.update', 'package.update', 'package.update' ), array_column( $connection->inserted, 'operation' ) );
			$lines  = array_column( $capture->snapshot()['entries'], 'line' );
			$joined = implode( "\n", $lines );
			self::assertStringContainsString( 'native release download authorized', $joined );
			self::assertStringContainsString( 'native release mutation handoff', $joined );
			self::assertStringContainsString( '"outcome_code":"update_completed"', $joined );
			self::assertStringContainsString( '"outcome_code":"outcome_uncertain"', $joined );
			self::assertStringContainsString( '"outcome_code":"shutdown_restore_deferred"', $joined );
			self::assertStringContainsString( '"source_code":"copy_failed"', $joined );
			self::assertStringContainsString( 'native release deferred lock released', $joined );
			self::assertStringContainsString( '"package_slug":"example"', $joined );
			self::assertStringContainsString( '"provider":"gh"', $joined );
			self::assertStringNotContainsString( 'ghp_secret_upgrader_canary', $joined );
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			unset( $GLOBALS['ran_booster_activity_options'] );
			foreach ( (array) glob( $directory . '/*' ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
				unlink( (string) $file );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
	}

	/** @return iterable<string, array{string, string, bool, mixed, string}> */
	public static function native_release_failure_recording_cases(): iterable {
		yield 'single upgrade pre-download shutdown fallback' => array( 'gh', 'shutdown', false, null, 'upgrader_failed' );
		yield 'automatic upgrade pre-download shutdown fallback' => array( 'gh', 'shutdown', true, null, 'upgrader_failed' );
		yield 'single-target bulk pre-download skin errors' => array( 'gh', 'bulk_skin_error', false, null, 'upgrader_failed' );
		yield 'non-github false result fails' => array( 'xp', 'fenced_complete', false, false, 'upgrader_failed' );
		yield 'non-github null result fails' => array( 'xp', 'fenced_complete', false, null, 'upgrader_failed' );
	}

	#[DataProvider( 'native_release_failure_recording_cases' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_native_download_unpack_and_non_array_upgrader_failures_record_failed_activity(
		string $provider,
		string $mode,
		bool $automatic,
		mixed $result,
		string $expected_reason
	): void {
		$package                                     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', $automatic ? DeploymentPolicy::AUTOMATIC : DeploymentPolicy::MANUAL, provider: $provider );
		$connection                                  = new \RAN\Tests\Activity\InMemoryActivityConnection();
		$activity                                    = new \RAN\Activity\ActivityStore( $connection );
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$GLOBALS['ran_booster_activity_options']     = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		[$registrar, $lock]                          = $this->native_plugin_registrar( $package, activity: $activity, provider: $provider );
		try {
			if ( $automatic ) {
				$GLOBALS['ran_booster_runtime_action'] = 'wp_maybe_auto_update';
			}
			$skin = 'bulk_skin_error' === $mode
				? new class() {
					public mixed $result = null;

					public function get_errors(): \WP_Error {
						return new \WP_Error( 'download_failed', 'ghp_secret_skin_error_canary_1234567890' );
					}
				}
				: ( $automatic ? new \Automatic_Upgrader_Skin() : (object) array( 'result' => null ) );

			$upgrader = (object) array(
				'bulk'           => 'bulk_skin_error' === $mode,
				'update_count'   => 1,
				'update_current' => 1,
				'skin'           => $skin,
				'result'         => $result,
			);
			$extra    = 'bulk_skin_error' === $mode
				? array( 'plugin' => self::NATIVE_PLUGIN )
				: self::NATIVE_EXTRA;

			self::assertFalse( $registrar->authorize_native_download( false, 'https://example.test/release.zip', $upgrader, $extra ) );
			if ( 'fenced_complete' === $mode ) {
				self::assertFalse( $registrar->fence_native_mutation( false, $extra ) );
				$registrar->complete_native_mutation( $upgrader, $extra );
				self::assertSame( array( '1700000002' ), $lock->releases );
			} elseif ( 'bulk_skin_error' === $mode ) {
				$registrar->complete_native_mutation(
					$upgrader,
					array(
						'action'  => 'update',
						'type'    => 'plugin',
						'bulk'    => true,
						'plugins' => array( self::NATIVE_PLUGIN ),
					)
				);
			}

			foreach ( $this->shutdown_rechecks() as $action ) {
				( $action['callback'] )();
			}

			self::assertCount( 1, $connection->rows );
			self::assertSame( 'package.update', $connection->rows[0]['operation'] );
			self::assertSame( 'failed', $connection->rows[0]['status'] );
			self::assertSame( $expected_reason, $connection->rows[0]['reason'] );
			$captured_logs = implode( "\n", $this->captured_log_lines() );
			if ( 'bulk_skin_error' === $mode ) {
				self::assertStringContainsString( '"source_code":"download_failed"', $captured_logs );
			}
			self::assertStringNotContainsString( 'ghp_secret_skin_error_canary', $captured_logs );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_runtime_action'] );
		}
	}

	/** @return iterable<string, array{bool, string, string, string, string, string}> */
	public static function pre_upgrader_install_cases(): iterable {
		yield 'chosen release pre-upgrader failure' => array( false, 'failed', 'acquisition_failed', 'package.update', 'failed', 'install_failed' );
		yield 'chosen release pre-upgrader uncertain' => array( false, 'failed', 'unverified_install_result', 'package.update', 'incomplete', 'release_update.unconfirmed' );
		yield 'switch pre-upgrader refusal' => array( true, 'refused', 'confirmation_changed', 'package.switch', 'rejected', 'release_switch_refused' );
		yield 'switch pre-upgrader uncertain' => array( true, 'failed', 'unverified_install_result', 'package.switch', 'incomplete', 'release_switch.unconfirmed' );
		yield 'switch withdrawn before install' => array( true, 'withdraw_only', '', 'package.switch', 'rejected', 'release_switch_refused' );
	}

	#[DataProvider( 'pre_upgrader_install_cases' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_pre_upgrader_install_release_and_withdraw_switch_record_activity_once(
		bool $switching,
		string $report_status,
		string $report_code,
		string $expected_operation,
		string $expected_status,
		string $expected_reason
	): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$package    = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: $switching ? PackageSource::BRANCH : PackageSource::RELEASE_ASSET );
		$connection = new \RAN\Tests\Activity\InMemoryActivityConnection();
		$activity   = new \RAN\Activity\ActivityStore( $connection );
		/** @var list<array<string, mixed>> $heard */
		$heard                                       = array();
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$GLOBALS['ran_booster_activity_options']     = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( &$heard ): void {
			$heard[] = $record;
		};
		try {
			[$registrar] = $this->native_plugin_registrar( $package, activity: $activity );
			if ( $switching ) {
				self::assertTrue( $registrar->admit_switch( 'plugin', $package, new ManagedReleaseConfiguration( 'example', 'example.php' ), 7 ) );
			}
			if ( 'withdraw_only' === $report_status ) {
				$registrar->withdraw_switch( 'plugin', self::NATIVE_PLUGIN );
			} else {
				$GLOBALS['ran_booster_read_only_check'] = array(
					'calls'  => array(),
					'answer' => array(
						'status'               => $report_status,
						'code'                 => $report_code,
						'finalization_pending' => false,
					),
				);
				ManagedReleaseTargetRegistrar::install_release( 'plugin', self::NATIVE_PLUGIN, '101', 'v2.0.0', false, '2.0.0' );
				if ( $switching ) {
					// Subsequent withdraw_switch() must not double-record the same switch failure.
					$registrar->withdraw_switch( 'plugin', self::NATIVE_PLUGIN );
				}
			}

			self::assertCount( 1, $connection->rows );
			self::assertSame( $expected_operation, $connection->rows[0]['operation'] );
			self::assertSame( $expected_status, $connection->rows[0]['status'] );
			self::assertSame( $expected_reason, 'incomplete' === $expected_status ? $connection->rows[0]['stage'] : $connection->rows[0]['reason'] );
			self::assertCount( 1, $heard );
			self::assertSame( array( $expected_operation, 'incomplete' === $expected_status ? 'needs_attention' : $expected_status, $expected_reason ), array( $heard[0]['operation'] ?? null, $heard[0]['status'] ?? null, $heard[0]['reason'] ?? null ) );
		} finally {
			unset( $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_fired'] );
		}
	}

	public function test_managed_release_compatibility_versions_flow_end_to_end_to_rendered_review_dialog(): void {
		require_once dirname( __DIR__ ) . '/Admin/ReleaseManagement/Support/ReleaseManagementWordPressFunctions.php';
		$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore( array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$lock      = new RuntimeUpdaterLock();
		$providers = $this->release_metadata_registry();
		/** @var list<array{reason:string,detail:?string}> $rejections */
		$rejections = array();
		$bridge     = ( new \RAN\Tests\Support\FakeProtocol13ReleaseBridge(
			inspect_override: static function () use ( &$rejections ): array {
				return array(
					'ok'             => false,
					'code'           => 'package_incompatible',
					'value'          => null,
					'retry_after'    => null,
					'cleanup_status' => 'complete',
					'rejections'     => $rejections,
					'fault'          => null,
				);
			}
		) )->bridge();
		$facade     = new \RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true,
			release_bridge: $bridge
		);
		$operations = new \RAN\Admin\ReleaseManagement\ManagedReleaseBrowserOperations( $facade );
		$display    = new \RAN\Admin\ReleaseManagement\ReleaseManagementDisplay();
		$scope      = $facade->nonce_action( 'inspect_candidate', 'plugin', 'example/example.php', 1, 'stable' );
		$site_php   = 1 === preg_match( '/\A(\d+(?:\.\d+){1,3}(?:-(?:alpha|beta|rc)\d*(?:\.\d+)*)?)/i', trim( PHP_VERSION ), $m ) ? $m[1] : PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
		$had_wp     = array_key_exists( 'wp_version', $GLOBALS );
		$prev_wp    = $GLOBALS['wp_version'] ?? null;

		$entry  = static fn ( string $reason, ?string $detail ): array => array(
			'reason' => $reason,
			'detail' => $detail,
		);
		$render = static function ( array $entries ) use ( &$rejections, $operations, $display, $scope ): string {
			$rejections = $entries;
			$outcome    = $operations->inspect( 'plugin', 'example/example.php', 1, '104', 'v2.0.0', 'stable', $scope );
			ob_start();
			$display->render_managed_release_review_dialog( $outcome, 'plugin', 'example/example.php', 1, 'stable', '', 'manual', 'v2.0.0' );
			return (string) ob_get_clean();
		};

		try {
			$GLOBALS['wp_version'] = '6.7.2'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Pins simulated site WordPress version for compatibility dialog assertions.

			$php_only = $render( array( $entry( 'header_requires_php_unmet', '9.0' ) ) );
			self::assertStringContainsString( 'The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . '). Update the package’s Requires PHP header or upgrade PHP on this site, then check again.', $php_only );
			self::assertStringNotContainsString( 'WordPress', $php_only );

			$wp_only = $render( array( $entry( 'header_requires_wp_unmet', '9.9' ) ) );
			self::assertStringContainsString( 'The release ZIP requires WordPress 9.9 (this site runs WordPress 6.7.2). Update the package’s Requires at least header or upgrade WordPress on this site, then check again.', $wp_only );
			self::assertStringNotContainsString( 'PHP', $wp_only );

			$both = $render( array( $entry( 'header_requires_php_unmet', '9.0' ), $entry( 'header_requires_wp_unmet', '9.9' ) ) );
			self::assertStringContainsString( 'The release ZIP requires WordPress 9.9 (this site runs WordPress 6.7.2). The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . '). Adjust the package’s Requires at least or Requires PHP headers, or upgrade this site before checking again.', $both );

			$evil = $render( array( $entry( 'header_requires_php_unmet', '9.0-visit.evil.example' ) ) );
			self::assertStringContainsString( 'The published release requires a different PHP version than this site runs.', $evil );
			self::assertStringNotContainsString( 'visit.evil.example', $evil );
		} finally {
			if ( $had_wp ) {
				$GLOBALS['wp_version'] = $prev_wp; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores prior WordPress version fixture.
			} else {
				unset( $GLOBALS['wp_version'] );
			}
		}
	}

	public function test_activity_check_completed_records_every_release_failure_code_and_completes_activity(): void {
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Runtime/ReleaseFailure.php';
		$codes = ( new \ReflectionClass( \RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure::class ) )->getConstant( 'CODES' );
		self::assertIsArray( $codes );
		self::assertCount( 16, $codes );

		[$registrar, , $connection] = $this->recording_world();
		foreach ( $codes as $index => $code ) {
			self::assertIsString( $code );
			$check_id = sprintf( '%032x', $index + 1 );
			$registrar->activity_check_started(
				array(
					'check_id'            => $check_id,
					'network_id'          => 1,
					'blog_id'             => 1,
					'target_type'         => 'plugin',
					'installed_identity'  => self::NATIVE_PLUGIN,
					'provider_code'       => 'github',
					'repository_identity' => '123456789',
					'channel'             => 'stable',
					'binding_hash'        => str_repeat( 'b', 64 ),
				)
			);
			$registrar->activity_check_completed(
				array(
					'check_id'                  => $check_id,
					'status'                    => 'failed',
					'reason'                    => $code,
					'relationship'              => null,
					'installed_version'         => '1.0.0',
					'candidate_version'         => null,
					'offered_version'           => null,
					'candidate_validation_code' => null,
					'rejections'                => array(),
					'fault'                     => null,
				)
			);
			self::assertSame(
				array(
					'status' => 'failed',
					'reason' => $code,
				),
				$registrar->check_outcome( 'plugin', self::NATIVE_PLUGIN ),
				'check_outcome must record ReleaseFailure code ' . $code
			);
			self::assertCount( $index + 1, $connection->rows, 'Activity row must exist for ' . $code );
			self::assertSame( 'failed', $connection->rows[ $index ]['status'] ?? null, $code );
			self::assertSame( $code, $connection->rows[ $index ]['reason'] ?? null, $code );
		}
	}

	public function test_check_completed_v1_preserves_failure_causes_not_modified_and_readiness_secret_free(): void {
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Runtime/ReleaseFailure.php';
		self::assertSame(
			array_values( array_diff( \RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure::FAULT_REASONS, array( 'not_modified' ) ) ),
			ManagedReleaseTargetRegistrar::CHECK_FAULT_REASONS
		);
		foreach ( ManagedReleaseTargetRegistrar::CHECK_FAULT_REASONS as $fault_code ) {
			$projected = \RAN\Admin\DeploymentOutcomeMessage::activity_facts( (string) wp_json_encode( array( 'diagnostic_code' => $fault_code ) ) );
			self::assertArrayHasKey( 'Failure cause', $projected, $fault_code );
			self::assertNotSame( $fault_code, $projected['Failure cause'], $fault_code );
		}

		[$registrar, , $connection] = $this->recording_world();
		$secret                     = sprintf( '%s %s%s', 'Bearer', 'canary_', str_repeat( 'z', 24 ) );
		$status                     = new \RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus(
			'plugin',
			self::NATIVE_PLUGIN,
			'release_asset',
			1,
			'123456789',
			'manual',
			new \RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility( \RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility::ELIGIBLE, 'https://github.com/example/example', 'example' ),
			null,
			'example',
			'1.0.0',
			'',
			false,
			'',
			'',
			'',
			'stable'
		);

		$start = static fn ( string $id ): array => array(
			'check_id'            => $id,
			'network_id'          => 1,
			'blog_id'             => 1,
			'target_type'         => 'plugin',
			'installed_identity'  => self::NATIVE_PLUGIN,
			'provider_code'       => 'github',
			'repository_identity' => '123456789',
			'channel'             => 'stable',
			'binding_hash'        => str_repeat( 'b', 64 ),
		);

		// [in_status, in_reason, validation_code, fault_reason, exp_status, exp_reason, exp_fault, exp_label, gate_idx, gate_state]
		$cases = array(
			array( 'failed', 'repository_access_unavailable', 'repository_access_unavailable', 'http_401', 'failed', 'repository_access_unavailable', 'http_401', 'Authentication rejected (HTTP 401)', 0, 'is-error' ),
			array( 'failed', 'repository_access_unavailable', 'repository_access_unavailable', 'http_404', 'failed', 'repository_access_unavailable', 'http_404', 'Repository or release not found (HTTP 404)', 0, 'is-error' ),
			array( 'failed', 'credential_unavailable', 'credential_unavailable', 'credential_resolver_failed', 'failed', 'credential_unavailable', 'credential_resolver_failed', 'Saved credential could not be read', 0, 'is-error' ),
			array( 'failed', 'operation_failed', 'release_list_failed', 'http_timeout', 'failed', 'operation_failed', 'http_timeout', 'Request timed out', 0, 'is-warning' ),
			array( 'failed', 'rate_limited', 'rate_limited', 'rate_limited_secondary', 'failed', 'rate_limited', 'rate_limited_secondary', 'Secondary rate limit', 0, 'is-warning' ),
			array( 'failed', 'operation_failed', 'release_list_failed', 'rate_limited', 'failed', 'rate_limited', 'rate_limited', 'Rate limited', 0, 'is-warning' ),
			array( 'failed', 'search_exhausted', 'search_exhausted', 'search_exhausted', 'failed', 'search_exhausted', 'search_exhausted', 'Release search limit reached', 2, 'is-warning' ),
			array( 'skipped', 'not_modified', null, 'not_modified', 'skipped', 'not_modified', null, null, 0, 'is-pending' ),
			array( 'failed', 'operation_failed', 'release_list_failed', 'unclosed_' . $secret, 'failed', 'operation_failed', null, null, 0, 'is-warning' ),
		);

		foreach ( $cases as $index => [$in_status, $in_reason, $val_code, $in_fault, $exp_status, $exp_reason, $exp_fault, $exp_label, $gate_idx, $gate_state] ) {
			$check_id = sprintf( '%032x', $index + 1 );
			$registrar->activity_check_started( $start( $check_id ) );
			$registrar->activity_check_completed(
				array(
					'check_id'                  => $check_id,
					'status'                    => $in_status,
					'reason'                    => $in_reason,
					'relationship'              => null,
					'installed_version'         => '1.0.0',
					'candidate_version'         => null,
					'offered_version'           => null,
					'candidate_validation_code' => $val_code,
					'rejections'                => array(),
					'fault'                     => array(
						'code'   => $in_reason,
						'reason' => $in_fault,
						'detail' => $secret,
					),
				)
			);
			self::assertSame(
				array(
					'status' => $exp_status,
					'reason' => $exp_reason,
				),
				$registrar->check_outcome( 'plugin', self::NATIVE_PLUGIN )
			);
			$row       = $connection->rows[ $index ];
			$raw_facts = (string) ( $row['facts'] ?? '' );
			self::assertSame( $exp_status, $row['status'] );
			self::assertSame( $exp_reason, $row['reason'] );
			self::assertStringNotContainsString( $secret, $raw_facts );
			$decoded = json_decode( $raw_facts, true );
			self::assertIsArray( $decoded );
			self::assertSame( $exp_fault, $decoded['diagnostic_code'] ?? null );
			self::assertSame( $exp_label, \RAN\Admin\DeploymentOutcomeMessage::activity_facts( $raw_facts )['Failure cause'] ?? null );

			$readiness = \RAN\Admin\PackageStatusProjection::release_readiness(
				'package_page',
				'plugin',
				$status->eligibility(),
				$status,
				array(
					'id'         => $index + 1,
					'status'     => $exp_status,
					'reason'     => $exp_reason,
					'checked_at' => 1700000000,
				),
				DeploymentPolicy::MANUAL
			);
			self::assertFalse( $readiness['is_ready'] );
			self::assertSame( $gate_state, $readiness['gates'][ $gate_idx ]['state'] );
		}

		// Conditional 304 not_modified preserves prior no_candidates (including across intervening failures and repeated 304s)
		// and only establishes Ready when a prior established check found releases.
		$record             = static function ( string $id, string $in_status, string $in_reason, ?string $fault_reason = null ) use ( $registrar, $start ): void {
			$registrar->activity_check_started( $start( $id ) );
			$registrar->activity_check_completed(
				array(
					'check_id'                  => $id,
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
						'detail' => null,
					),
				)
			);
		};
		$readiness_for_last = static fn (): array => \RAN\Admin\PackageStatusProjection::release_readiness(
			'package_page',
			'plugin',
			$status->eligibility(),
			$status,
			$registrar->last_check( 'plugin', self::NATIVE_PLUGIN ),
			DeploymentPolicy::MANUAL
		);

		$record( str_repeat( '1', 32 ), 'succeeded', 'no_candidates' );
		$record( str_repeat( '2', 32 ), 'failed', 'operation_failed', 'http_timeout' );
		$record( str_repeat( '3', 32 ), 'skipped', 'not_modified', 'not_modified' );
		$after_first_304 = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $after_first_304 );
		self::assertSame( 'succeeded', $after_first_304['status'] );
		self::assertSame( 'no_candidates', $after_first_304['reason'] );
		$no_candidates_readiness = $readiness_for_last();
		self::assertFalse( $no_candidates_readiness['is_ready'] );
		self::assertSame( 'is-error', $no_candidates_readiness['gates'][2]['state'] );

		// A second consecutive 304 keeps no_candidates in place.
		$record( str_repeat( '4', 32 ), 'skipped', 'not_modified', 'not_modified' );
		$after_second_304 = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $after_second_304 );
		self::assertSame( 'no_candidates', $after_second_304['reason'] );
		self::assertFalse( $readiness_for_last()['is_ready'] );

		// Once an established check finds releases (no_newer_candidate or update_available), a later 304 restores Ready.
		$record( str_repeat( '5', 32 ), 'succeeded', 'no_newer_candidate' );
		$record( str_repeat( '6', 32 ), 'failed', 'operation_failed', 'http_timeout' );
		$record( str_repeat( '7', 32 ), 'skipped', 'not_modified', 'not_modified' );
		$after_ready_304 = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $after_ready_304 );
		self::assertSame( 'succeeded', $after_ready_304['status'] );
		self::assertSame( 'not_modified', $after_ready_304['reason'] );
		$ready_304_readiness = $readiness_for_last();
		self::assertTrue( $ready_304_readiness['is_ready'] );
		self::assertIsInt( $ready_304_readiness['checked_at'] );

		$record( str_repeat( '8', 32 ), 'succeeded', 'update_available' );
		$record( str_repeat( 'a', 32 ), 'skipped', 'not_modified', 'not_modified' );
		$after_offer_304 = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $after_offer_304 );
		self::assertSame( 'succeeded', $after_offer_304['status'] );
		self::assertSame( 'not_modified', $after_offer_304['reason'] );
		self::assertTrue( $readiness_for_last()['is_ready'] );

		// Protocol 16 archive_root_mismatch rejection maps to package_archive_root_invalid.
		$root_id = str_repeat( '9', 32 );
		$registrar->activity_check_started( $start( $root_id ) );
		$registrar->activity_check_completed(
			array(
				'check_id'                  => $root_id,
				'status'                    => 'rejected',
				'reason'                    => 'candidate_rejected',
				'relationship'              => 'newer',
				'installed_version'         => '1.0.0',
				'candidate_version'         => '2.0.0',
				'offered_version'           => null,
				'candidate_validation_code' => null,
				'rejections'                => array( 'archive_root_mismatch' ),
				'fault'                     => null,
			)
		);
		$last = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $last );
		self::assertSame( array( 'package_archive_root_invalid' ), $last['rejections'] ?? null );
	}
}
