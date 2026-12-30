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
use RAN\Activity\ActivityStore;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\DeploymentOutcomeMessage;
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\ReleaseManagement\ManagedReleaseBrowserOperations;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\Admin\ReleaseManagement\ReleaseTrackingOperations;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\Storage\PluginNotFound;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\Tests\Support\FakeProtocol13ReleaseBridge;
use RAN\Troubleshooting\InstallationFacts;
use RAN\Troubleshooting\SupportReport;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;

final class ManagedReleaseActivityAndCheckEnvelopeTest extends ManagedReleaseRuntimeTestCase {

	public function test_native_check_envelopes_capture_before_work_and_reject_foreign_or_malformed_reports(): void {
		[ $registrar, $connection, , $package ] = $this->activity_world();
		self::assertNotNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertNotNull( ( new RepositoryBranchCheckEvidenceStore() )->activity_context( 'plugin', $package, 'release.check' )['adoption_token'] );

		$check_id = str_repeat( 'a', 32 );
		$started  = self::check_started_event( $check_id );
		foreach ( array( array( 'blog_id' => 2 ), array( 'repository_identity' => 'foreign' ), array( 'channel' => 'prerelease' ), array( 'binding_hash' => 'bad' ) ) as $wrong ) {
			$registrar->activity_check_started( array_replace( $started, $wrong ) );
		}
		self::assertCount( 0, $connection->inserted );

		$registrar->activity_check_started( $started );
		$registrar->activity_check_started( $started );
		self::assertCount( 1, $connection->inserted );
		self::assertSame( AdoptionIdentity::of( $package ), $connection->inserted[0]['adoption_token'] );

		$completed = self::check_completed_event(
			$check_id,
			array(
				'status'                    => 'succeeded',
				'relationship'              => 'newer',
				'candidate_version'         => '2.0.0',
				'candidate_validation_code' => 'candidate_validation_failed',
			)
		);
		$count     = count( $connection->queries );
		$registrar->activity_check_completed( $completed );
		self::assertCount( $count, $connection->queries );

		$completed['status'] = 'rejected';
		$registrar->activity_check_completed( $completed );
		$completion = end( $connection->prepared );
		self::assertIsArray( $completion );
		self::assertSame( array( 'rejected', 'none', 1 ), array( $completion['args'][0], $completion['args'][5], $completion['args'][7] ) );

		$missing = $completed;
		unset( $missing['offered_version'] );
		$missing['extra'] = null;
		$count            = count( $connection->queries );
		$registrar->activity_check_completed( $missing );
		self::assertCount( $count, $connection->queries );
	}

	public function test_producer_shaped_candidate_validation_codes_complete_activity_and_project_into_messages_and_support_report(): void {
		[ $registrar, , $connection ] = $this->recording_world();
		$cases                        = array(
			array( str_repeat( '1', 32 ), 'rejected', 'candidate_rejected', 'newer', '2.0.0', 'candidate_admission_rejected', 'The release candidate was not admitted for installation.', 'refresh_rejected' ),
			array( str_repeat( '2', 32 ), 'failed', 'candidate_invalid', null, null, 'candidate_list_invalid', 'The available release list could not be validated.', 'refresh_check_failed' ),
			array( str_repeat( '3', 32 ), 'succeeded', 'no_newer_candidate', 'same', '1.0.0', 'candidate_not_newer', 'The release candidate is not newer than the installed version.', 'release_current' ),
			array( str_repeat( '4', 32 ), 'rejected', 'candidate_admission_rejected', 'newer', '2.0.0', 'candidate_admission_rejected', 'The release candidate was not admitted for installation.', 'refresh_rejected' ),
		);
		foreach ( $cases as $index => [ $check_id, $status, $reason, $relationship, $candidate_version, $validation_code, $expected_message, $expected_check_code ] ) {
			self::record_native_check(
				$registrar,
				$check_id,
				array(
					'status'                    => $status,
					'reason'                    => $reason,
					'relationship'              => $relationship,
					'candidate_version'         => $candidate_version,
					'candidate_validation_code' => $validation_code,
				)
			);
			$expected = self::outcome( $status, $validation_code );
			self::assertSame( $expected, $registrar->check_outcome( 'plugin', self::NATIVE_PLUGIN ) );
			$row = $connection->rows[ $index ];
			self::assertSame( array( $status, $validation_code ), array( $row['status'], $row['reason'] ) );
			self::assertSame( $expected_message, DeploymentOutcomeMessage::for_activity( (string) $row['status'], (string) $row['reason'] ) );
			self::assertSame( $expected_check_code, ReleaseTrackingOperations::check_code( $expected ) );
		}

		$read_connection               = new ActivityConnection();
		$read_connection->read_results = array( array_map( static fn ( array $row ): object => (object) $row, array_slice( $connection->rows, 0, 3 ) ) );
		$records                       = json_decode( ( new SupportReport( new InstallationFacts( new ProviderRegistry() ), activity: new ActivityStore( $read_connection ) ) )->generate( array() )['text'], true, 512, JSON_THROW_ON_ERROR )['sections']['activity']['data']['records'];
		self::assertSame( array( 'candidate_admission_rejected', 'candidate_list_invalid', 'candidate_not_newer' ), array_column( $records, 'reason' ) );
		self::assertSame( array( 'rejected', 'failed', 'succeeded' ), array_column( $records, 'status' ) );
	}

	public function test_inspect_candidate_preserves_all_20_concrete_rejection_details_and_provider_failures(): void {
		$package   = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$store     = self::release_store();
		$rejection = (object) array( 'throwable' => null );
		$throw_if  = static function () use ( $rejection ): void {
			if ( $rejection->throwable instanceof \Throwable ) {
				throw $rejection->throwable;
			}
		};
		$providers = $this->release_metadata_registry(
			list_releases: static function () use ( $throw_if ): RepositoryReleaseCandidateList {
				$throw_if();
				return self::candidate_list( self::candidate( published_at: '2026-01-01T00:00:00Z' ) );
			},
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag ) use ( $throw_if ): RepositoryReleaseInspection {
				unset( $type, $repository );
				$throw_if();
				return self::inspection( $release_id, $tag );
			}
		);
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
		$facade         = $this->runtime_plugin_facade( $package, $providers, $store );
		$operations     = new ManagedReleaseBrowserOperations( $facade );
		$scope          = $facade->nonce_action( 'inspect_candidate', 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		$browser_checks = array(
			'list_candidates' => static fn (): array => $operations->list_candidates( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ),
			'inspect'         => static fn (): array => $operations->inspect( 'plugin', self::NATIVE_PLUGIN, 1, '103', 'v2.0.0', 'stable', $scope ),
		);
		$assert_browser = static function ( array $expected_data, ?string $expected_failure, string $prefix, ?\Closure $extra = null ) use ( $browser_checks, $facade ): void {
			foreach ( $browser_checks as $operation => $run ) {
				$ctx    = '' === $prefix ? $operation : $prefix . ':' . $operation;
				$result = $run();
				self::assertSame( array( 'unable_to_check', $expected_data, $expected_failure ), array( $result['code'], $result['data'], $facade->lookup_provider_failure() ), $ctx );
				if ( null !== $extra ) {
					$extra( $facade, $ctx );
				}
			}
		};

		$details = array( 'digest_missing', 'download_digest_mismatch', 'package_asset_missing', 'package_asset_ambiguous', 'package_type_mismatch', 'package_header_missing', 'package_header_invalid', 'package_header_ambiguous', 'release_version_mismatch', 'release_version_invalid', 'package_update_uri_missing', 'package_update_uri_invalid', 'package_compatibility_invalid', 'package_archive_too_large', 'package_archive_size_invalid', 'package_archive_unreadable', 'package_archive_entry_limit', 'package_archive_path_unsafe', 'package_archive_path_duplicate', 'package_archive_root_invalid' );
		self::assertCount( 20, $details );
		foreach ( $details as $detail ) {
			$rejection->throwable = RepositoryReleaseRejected::for_reason( $detail );
			self::assert_preflight( $facade->inspect_candidate( 'plugin', self::NATIVE_PLUGIN, 1, '101', 'v2.0.0', 'stable' ), ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $detail, $detail );
		}

		$rejection->throwable = RepositoryReleaseRejected::for_reason( 'release_incompatible' );
		self::assertNull( $facade->inspect_candidate( 'plugin', self::NATIVE_PLUGIN, 1, '102', 'v2.0.0', 'stable' ) );

		foreach ( array( 'archive_php_requirement_incompatible', 'archive_wordpress_requirement_incompatible' ) as $compat_reason ) {
			$rejection->throwable = RepositoryReleaseRejected::for_reason( $compat_reason );
			self::assert_preflight( $facade->inspect_candidate( 'plugin', self::NATIVE_PLUGIN, 1, '104', 'v2.0.0', 'stable' ), ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $compat_reason, $compat_reason );
			$inspected = $operations->inspect( 'plugin', self::NATIVE_PLUGIN, 1, '104', 'v2.0.0', 'stable', $scope );
			self::assertSame( array( false, 'unable_to_check', array( 'rejection_reason' => $compat_reason ) ), array( $inspected['successful'], $inspected['code'], $inspected['data'] ), $compat_reason );
		}

		foreach ( array( 'credential_expired', 'permission_denied', 'http_5xx' ) as $reason ) {
			$rejection->throwable = new ProviderRequestFailed( new ProviderFailure( $reason ) );
			$assert_browser( array( 'provider_failure' => $reason ), $reason, $reason );
		}

		$branch_facade        = $this->runtime_plugin_facade( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 2 ), $providers, $store );
		$rejection->throwable = new ProviderRequestFailed( new ProviderFailure( 'credential_expired' ) );
		self::assert_preflight( $branch_facade->preflight( 'plugin', self::NATIVE_PLUGIN, 2, 'stable' ), ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, 'credential_expired' );
		self::assertSame( 'credential_expired', $branch_facade->lookup_provider_failure() );

		$GLOBALS['ran_booster_cooldown_transients'] = array();
		try {
			$rejection->throwable = new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 180 ) );
			self::assert_preflight( $facade->inspect_candidate( 'plugin', self::NATIVE_PLUGIN, 1, '103', 'v2.0.0', 'stable' ), ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, 'rate_limited' );
			self::assertSame( array( 'rate_limited', 'gh' ), array( $facade->lookup_provider_failure(), $facade->anonymous_rate_limit_provider() ) );
			self::assertIsInt( $facade->lookup_rate_limit()['retry_at'] ?? null );

			$GLOBALS['ran_booster_cooldown_transients'] = array();
			$assert_no_cooldown                         = static function ( NativeReleaseTrackingFacade $target, string $context ): void {
				self::assertSame( array( null, null, array() ), array( $target->lookup_rate_limit(), $target->anonymous_rate_limit_provider(), $GLOBALS['ran_booster_cooldown_transients'] ), $context );
			};

			foreach ( array(
				401 => 'credential_rejected',
				403 => 'permission_denied',
				404 => 'repository_not_found_or_no_access',
				502 => 'http_5xx',
				503 => 'http_5xx',
			) as $status_code => $expected_reason ) {
				$context              = (string) $status_code;
				$rejection->throwable = new \RuntimeException( 'Upstream failed', $status_code );
				$assert_browser( array( 'provider_failure' => $expected_reason ), $expected_reason, $context, $assert_no_cooldown );
				self::assert_preflight( $branch_facade->preflight( 'plugin', self::NATIVE_PLUGIN, 2, 'stable' ), ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $expected_reason, $context );
				self::assertSame( $expected_reason, $branch_facade->lookup_provider_failure(), $context );
				$assert_no_cooldown( $branch_facade, $context );
			}

			$rejection->throwable = new \RuntimeException( 'Rate limited', 429 );
			$listed_429           = $operations->list_candidates( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
			self::assertSame( array( 'unable_to_check', 'rate_limited', 'rate_limited', 'gh' ), array( $listed_429['code'], $listed_429['data']['provider_failure'] ?? null, $listed_429['data']['rejection_reason'] ?? null, $listed_429['data']['rate_limited_provider'] ?? null ) );
			self::assertIsArray( $listed_429['data']['rate_limit'] ?? null );
			self::assertSame( array( null, array() ), array( $listed_429['data']['rate_limit']['retry_at'], $GLOBALS['ran_booster_cooldown_transients'] ) );

			$rejection->throwable = new \RuntimeException( 'Unexpected internal error', 0 );
			$assert_browser( array(), null, '' );
			self::assert_preflight( $branch_facade->preflight( 'plugin', self::NATIVE_PLUGIN, 2, 'stable' ), ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, 'provider_unavailable' );
			self::assertNull( $branch_facade->lookup_provider_failure() );
		} finally {
			unset( $GLOBALS['ran_booster_cooldown_transients'] );
		}
	}

	public function test_two_credential_branch_preflight_resets_lookup_failure_before_each_attempt(): void {
		$package        = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, credential_id: 'package-profile', source: PackageSource::BRANCH, source_revision: 2 );
		$attempts       = array();
		$succeed_second = new \ArrayObject( array( false ) );
		$providers      = $this->release_metadata_registry(
			list_releases: static function ( string $type, RepositoryReference $repository, string $channel ) use ( &$attempts, $succeed_second ): RepositoryReleaseCandidateList {
				unset( $type, $channel );
				$attempts[] = $repository->credential_id;
				if ( 'package-profile' === $repository->credential_id ) {
					throw new \RuntimeException( 'Upstream', 503 );
				}
				if ( true === $succeed_second[0] ) {
					return self::candidate_list( self::candidate( published_at: '2026-01-01T00:00:00Z' ) );
				}
				throw new \RuntimeException( 'Unexpected', 0 );
			}
		);
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
		$facade              = $this->runtime_plugin_facade( $package, $providers, public_lookup_profile: static fn (): string => 'public-profile' );
		$assert_clean_lookup = static function () use ( $facade, &$attempts ): void {
			self::assertSame( array( null, null, null, array( 'package-profile', 'public-profile' ) ), array( $facade->lookup_provider_failure(), $facade->lookup_rate_limit(), $facade->anonymous_rate_limit_provider(), $attempts ) );
		};

		self::assert_preflight( $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 2, 'stable' ), ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, 'provider_unavailable' );
		$assert_clean_lookup();

		$attempts          = array();
		$succeed_second[0] = true;
		self::assertTrue( $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 2, 'stable' )?->ready() );
		$assert_clean_lookup();
	}

	public function test_native_download_and_mutation_fence_catches_log_secret_free_exceptions(): void {
		$registrar = new ManagedReleaseTargetRegistrar( $this->stub_plugins( single: new \RuntimeException( 'ghp_secret_snapshot_failure_1234567890' ) ), $this->stub_themes(), new RuntimeReleaseStore(), new RuntimeUpdaterLock(), new ProviderRegistry() );
		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'token', new \stdClass(), self::NATIVE_EXTRA ) );
		$this->assert_native_authority_error( $registrar->fence_native_mutation( true, self::NATIVE_EXTRA ) );
		$lines = $this->captured_log_lines();
		self::assertCount( 2, $lines );
		self::assertStringContainsString( '"step":"authorize_native_download"', $lines[0] );
		self::assertStringContainsString( '"step":"fence_native_mutation"', $lines[1] );
		foreach ( $lines as $line ) {
			self::assertStringContainsString( '"operation":"plugin"', $line );
			self::assertStringContainsString( '"exception_class":"RuntimeException"', $line );
			self::assertStringNotContainsString( 'ghp_secret_snapshot_failure', $line );
		}
	}

	public function test_unmanaged_removed_and_stale_targets_do_not_invent_check_history(): void {
		$package                    = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$removed                    = false;
		$reads                      = 0;
		[ $registrar, $connection ] = $this->activity_world(
			$package,
			static function () use ( $package, &$removed, &$reads ): Package {
				++$reads;
				// @phpstan-ignore if.alwaysFalse (Callback runs again after $removed flips below.)
				if ( $removed ) {
					throw new PluginNotFound();
				}
				return $package;
			}
		);
		$event                      = self::check_started_event( str_repeat( 'a', 32 ), array( 'installed_identity' => 'unmanaged/plugin.php' ) );
		$before                     = $reads;
		$registrar->activity_check_started( $event );
		self::assertSame( $before, $reads );

		$removed                     = true;
		$event['installed_identity'] = self::NATIVE_PLUGIN;
		$registrar->activity_check_started( $event );
		self::assertSame( array( $before + 1, array() ), array( $reads, $connection->inserted ) );

		$replacement                         = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, uuid: '22222222-2222-4222-8222-222222222222' );
		[ $stale_reg, $stale_conn, $target ] = $this->activity_world( $package, $replacement );
		$target->refresh();
		$stale_reg->activity_check_started( self::check_started_event( str_repeat( 'a', 32 ) ) );
		self::assertSame( array(), $stale_conn->inserted );
	}

	public function test_activity_check_completed_persists_multi_rejections_and_replays_readiness_without_provider_calls(): void {
		[ $registrar, , $connection ] = $this->recording_world();
		self::record_native_check(
			$registrar,
			str_repeat( 'c', 32 ),
			array(
				'relationship'      => 'newer',
				'candidate_version' => '2.0.0',
				'rejections'        => array( 'header_update_uri_mismatch', 'header_version_mismatch', 'header_requires_php_unmet', 'header_requires_wp_unmet', 'header_update_uri_mismatch', 'unclosed_ignored_code', 42 ),
			)
		);

		$last_check = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $last_check );
		self::assertSame( array( 'rejected', 'candidate_rejected', array( 'package_update_uri_invalid', 'release_version_mismatch', 'archive_php_requirement_incompatible', 'archive_wordpress_requirement_incompatible' ) ), array( $last_check['status'], $last_check['reason'], $last_check['rejections'] ?? null ) );

		$readiness = $this->project_readiness( $last_check );
		self::assertSame( array( false, '4 of 8 ready', 'is-pending', false, 'is-error', 'is-error', 'is-error', 'The release ZIP requires a different WordPress and PHP version.' ), array( $readiness['is_ready'], $readiness['badge_label'], $readiness['gates'][4]['state'], $readiness['gates'][4]['passed'], $readiness['gates'][5]['state'], $readiness['gates'][6]['state'], $readiness['gates'][7]['state'], $readiness['gates'][7]['message'] ) );

		self::record_native_check(
			$registrar,
			str_repeat( 'd', 32 ),
			array(
				'status'            => 'succeeded',
				'reason'            => 'no_newer_candidate',
				'relationship'      => 'same',
				'candidate_version' => '1.0.0',
				'rejections'        => array( 'header_update_uri_mismatch', 'digest_missing' ),
			)
		);
		$ok_last = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $ok_last );
		self::assertSame( 'succeeded', $ok_last['status'] );
		self::assertArrayNotHasKey( 'rejections', $ok_last );
		$ok_row   = end( $connection->rows );
		$ok_facts = is_array( $ok_row ) ? json_decode( (string) $ok_row['facts'], true ) : null;
		self::assertIsArray( $ok_facts );
		self::assertArrayNotHasKey( 'rejections', $ok_facts );

		foreach ( array(
			array(
				str_repeat( 'e', 32 ),
				array(
					'relationship'      => 'newer',
					'candidate_version' => '2.0.0',
					'rejections'        => array( 'not_a_closed_code', '<script>alert(1)</script>', '' ),
				),
				null,
			),
			array(
				str_repeat( '0', 31 ) . '9',
				array(
					'installed_version' => null,
					'rejections'        => array( 'package_update_uri_invalid', 'header_update_uri_mismatch', 'digest_missing' ),
				),
				array( 'package_update_uri_invalid', 'digest_missing' ),
			),
			array( str_repeat( 'f', 32 ), array( 'installed_version' => null ), null ),
		) as [ $check_id, $completed, $expected_rejections ] ) {
			self::record_native_check( $registrar, $check_id, $completed );
			$last = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
			self::assertIsArray( $last );
			self::assertSame( 'rejected', $last['status'] );
			null === $expected_rejections ? self::assertArrayNotHasKey( 'rejections', $last ) : self::assertSame( $expected_rejections, $last['rejections'] ?? null );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_native_release_updates_failures_and_secret_free_boundary_logs(): void {
		[ $registrar, $connection, , $package ] = $this->activity_world();
		$expected_token                         = AdoptionIdentity::of( $package );
		$log_offset                             = count( $this->captured_log_lines() );
		$hook_extra                             = self::NATIVE_EXTRA + array( 'temp_backup' => array( 'slug' => 'example' ) );
		$upgrader                               = (object) array(
			'bulk'   => false,
			'skin'   => (object) array( 'result' => null ),
			'result' => null,
		);
		foreach ( array( 'verified_success', 'uncertain' ) as $outcome ) {
			self::assertSame( array( false, false ), array( $registrar->authorize_native_download( false, 'https://example.test/release.zip', $upgrader, $hook_extra ), $registrar->fence_native_mutation( false, $hook_extra ) ), $outcome );
			$registrar->complete_provider_native_mutation( $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN ), 'plugin', self::NATIVE_PLUGIN, $outcome );
		}

		self::assertSame( array( false, false ), array( $registrar->authorize_native_download( false, 'https://example.test/release.zip', $upgrader, $hook_extra ), $registrar->fence_native_mutation( false, $hook_extra ) ) );
		$registrar->complete_native_mutation(
			(object) array(
				'bulk'   => false,
				'skin'   => (object) array( 'result' => new \WP_Error( 'copy_failed', 'ghp_secret_upgrader_canary_1234567890' ) ),
				'result' => null,
			),
			$hook_extra
		);
		$this->run_shutdown_rechecks();
		self::assertSame( array( 'package.update', 'package.update', 'package.update' ), array_column( $connection->inserted, 'operation' ) );
		self::assertSame( array( $expected_token, $expected_token, $expected_token ), array_column( $connection->inserted, 'adoption_token' ) );
		$joined = implode( "\n", array_slice( $this->captured_log_lines(), $log_offset ) );
		foreach ( array( 'native release download authorized', 'native release mutation handoff', '"outcome_code":"update_completed"', '"outcome_code":"outcome_uncertain"', '"outcome_code":"shutdown_restore_deferred"', '"source_code":"copy_failed"', 'native release deferred lock released', '"package_slug":"example"', '"provider":"gh"' ) as $expected_fragment ) {
			self::assertStringContainsString( $expected_fragment, $joined );
		}
		self::assertStringNotContainsString( 'ghp_secret_upgrader_canary', $joined );

		foreach ( array(
			'single upgrade pre-download shutdown fallback' => array( 'gh', 'shutdown', false, null ),
			'automatic upgrade pre-download shutdown fallback' => array( 'gh', 'shutdown', true, null ),
			'single-target bulk pre-download skin errors' => array( 'gh', 'bulk_skin_error', false, null ),
			'non-github false result fails'               => array( 'xp', 'fenced_complete', false, false ),
			'non-github null result fails'                => array( 'xp', 'fenced_complete', false, null ),
		) as $label => [ $provider, $mode, $automatic, $result ] ) {
			$this->repository_rows                       = array();
			$case_log_offset                             = count( $this->captured_log_lines() );
			$package                                     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', $automatic ? DeploymentPolicy::AUTOMATIC : DeploymentPolicy::MANUAL, provider: $provider );
			[ $case_registrar, $case_connection, $lock ] = $this->in_memory_activity_world( $package, $provider );
			try {
				if ( $automatic ) {
					$GLOBALS['ran_booster_runtime_action'] = 'wp_maybe_auto_update';
				}
				$skin          = 'bulk_skin_error' === $mode
					? new class() {
						public mixed $result = null;
						public function get_errors(): \WP_Error {
							return new \WP_Error( 'download_failed', 'ghp_secret_skin_error_canary_1234567890' );
						}
					}
					: ( $automatic ? new \Automatic_Upgrader_Skin() : (object) array( 'result' => null ) );
				$case_upgrader = self::bulk_upgrader(
					1,
					1,
					array(
						'bulk'   => 'bulk_skin_error' === $mode,
						'skin'   => $skin,
						'result' => $result,
					)
				);
				$extra         = 'bulk_skin_error' === $mode ? array( 'plugin' => self::NATIVE_PLUGIN ) : self::NATIVE_EXTRA;
				self::assertFalse( $case_registrar->authorize_native_download( false, 'https://example.test/release.zip', $case_upgrader, $extra ), $label );
				if ( 'fenced_complete' === $mode ) {
					self::assertFalse( $case_registrar->fence_native_mutation( false, $extra ), $label );
					$case_registrar->complete_native_mutation( $case_upgrader, $extra );
					self::assertSame( array( '1700000002' ), $lock->releases, $label );
				} elseif ( 'bulk_skin_error' === $mode ) {
					$case_registrar->complete_native_mutation(
						$case_upgrader,
						array(
							'action'  => 'update',
							'type'    => 'plugin',
							'bulk'    => true,
							'plugins' => array( self::NATIVE_PLUGIN ),
						)
					);
				}
				$this->run_shutdown_rechecks();
				self::assertSame( array( 1, 'package.update', 'failed', 'upgrader_failed', AdoptionIdentity::of( $package ) ), array( count( $case_connection->rows ), $case_connection->rows[0]['operation'], $case_connection->rows[0]['status'], $case_connection->rows[0]['reason'], $case_connection->rows[0]['adoption_token'] ), $label );
				$captured_logs = implode( "\n", array_slice( $this->captured_log_lines(), $case_log_offset ) );
				if ( 'bulk_skin_error' === $mode ) {
					self::assertStringContainsString( '"source_code":"download_failed"', $captured_logs, $label );
				}
				self::assertStringNotContainsString( 'ghp_secret_skin_error_canary', $captured_logs, $label );
			} finally {
				unset( $GLOBALS['ran_booster_runtime_action'] );
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_pre_upgrader_install_release_and_withdraw_switch_record_activity_once(): void {
		foreach ( array(
			'chosen release pre-upgrader failure'   => array( false, 'failed', 'acquisition_failed', 'package.update', 'failed', 'install_failed' ),
			'chosen release pre-upgrader maintenance refusal' => array( false, 'refused', 'maintenance_active', 'package.update', 'rejected', 'install_rejected' ),
			'chosen release pre-upgrader uncertain' => array( false, 'failed', 'unverified_install_result', 'package.update', 'incomplete', 'release_update.unconfirmed' ),
			'switch pre-upgrader refusal'           => array( true, 'refused', 'confirmation_changed', 'package.switch', 'rejected', 'release_switch_refused' ),
			'switch pre-upgrader uncertain'         => array( true, 'failed', 'unverified_install_result', 'package.switch', 'incomplete', 'release_switch.unconfirmed' ),
			'switch withdrawn before install'       => array( true, 'withdraw_only', '', 'package.switch', 'rejected', 'release_switch_refused' ),
		) as $label => [ $switching, $report_status, $report_code, $expected_operation, $expected_status, $expected_reason ] ) {
			$this->repository_rows = array();
			$package               = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: $switching ? PackageSource::BRANCH : PackageSource::RELEASE_ASSET );
			/** @var list<array<string, mixed>> $heard */
			$heard                                     = array();
			$GLOBALS['ran_booster_activity_listeners'] = array(
				'ran_booster_activity_recorded' => static function ( array $record ) use ( &$heard ): void {
					$heard[] = $record;
				},
			);
			unset( $GLOBALS['ran_booster_read_only_check'], $GLOBALS['ran_booster_activity_fired'] );
			try {
				[ $registrar, $connection ] = $this->in_memory_activity_world( $package );
				if ( $switching ) {
					self::assertTrue( $registrar->admit_switch( 'plugin', $package, self::release_config(), 7 ), $label );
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
						$registrar->withdraw_switch( 'plugin', self::NATIVE_PLUGIN );
					}
				}
				self::assertSame( array( 1, $expected_operation, $expected_status, $expected_reason, 1, $expected_operation, 'incomplete' === $expected_status ? 'needs_attention' : $expected_status, $expected_reason ), array( count( $connection->rows ), $connection->rows[0]['operation'], $connection->rows[0]['status'], 'incomplete' === $expected_status ? $connection->rows[0]['stage'] : $connection->rows[0]['reason'], count( $heard ), $heard[0]['operation'] ?? null, $heard[0]['status'] ?? null, $heard[0]['reason'] ?? null ), $label );
			} finally {
				unset( $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_fired'], $GLOBALS['ran_booster_read_only_check'] );
			}
		}
	}

	public function test_managed_release_compatibility_versions_flow_end_to_end_to_rendered_review_dialog(): void {
		require_once dirname( __DIR__ ) . '/Admin/ReleaseManagement/Support/ReleaseManagementWordPressFunctions.php';
		$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		/** @var list<array{reason:string,detail:?string}> $rejections */
		$rejections = array();
		$bridge     = ( new FakeProtocol13ReleaseBridge(
			inspect_override: static function () use ( &$rejections ): array {
				return FakeProtocol13ReleaseBridge::failure_envelope(
					array(
						'code'       => 'package_incompatible',
						'rejections' => $rejections,
					),
					'complete'
				);
			}
		) )->bridge();
		$facade     = $this->runtime_plugin_facade( $package, $this->release_metadata_registry(), self::release_store(), release_bridge: $bridge );
		$operations = new ManagedReleaseBrowserOperations( $facade );
		$display    = new ReleaseManagementDisplay();
		$scope      = $facade->nonce_action( 'inspect_candidate', 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		$site_php   = 1 === preg_match( '/\A(\d+(?:\.\d+){1,3}(?:-(?:alpha|beta|rc)\d*(?:\.\d+)*)?)/i', trim( PHP_VERSION ), $m ) ? $m[1] : PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
		$had_wp     = array_key_exists( 'wp_version', $GLOBALS );
		$prev_wp    = $GLOBALS['wp_version'] ?? null;
		$entry      = static fn ( string $reason, ?string $detail ): array => array(
			'reason' => $reason,
			'detail' => $detail,
		);

		try {
			$GLOBALS['wp_version'] = '6.7.2'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Pins simulated site WordPress version for compatibility dialog assertions.
			foreach ( array(
				array( array( $entry( 'header_requires_php_unmet', '9.0' ) ), 'The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . '). Update the package’s Requires PHP header or upgrade PHP on this site, then check again.', 'WordPress' ),
				array( array( $entry( 'header_requires_wp_unmet', '9.9' ) ), 'The release ZIP requires WordPress 9.9 (this site runs WordPress 6.7.2). Update the package’s Requires at least header or upgrade WordPress on this site, then check again.', 'PHP' ),
				array( array( $entry( 'header_requires_php_unmet', '9.0' ), $entry( 'header_requires_wp_unmet', '9.9' ) ), 'The release ZIP requires WordPress 9.9 (this site runs WordPress 6.7.2). The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . '). Adjust the package’s Requires at least or Requires PHP headers, or upgrade this site before checking again.', null ),
				array( array( $entry( 'header_requires_php_unmet', '9.0-visit.evil.example' ) ), 'The published release requires a different PHP version than this site runs.', 'visit.evil.example' ),
			) as [ $entries, $expected, $forbidden ] ) {
				$rejections = $entries;
				$outcome    = $operations->inspect( 'plugin', self::NATIVE_PLUGIN, 1, '104', 'v2.0.0', 'stable', $scope );
				ob_start();
				$display->render_managed_release_review_dialog( $outcome, 'plugin', self::NATIVE_PLUGIN, 1, 'stable', '', 'manual', 'v2.0.0' );
				$html = (string) ob_get_clean();
				self::assertStringContainsString( $expected, $html );
				if ( null !== $forbidden ) {
					self::assertStringNotContainsString( $forbidden, $html );
				}
			}
		} finally {
			if ( $had_wp ) {
				$GLOBALS['wp_version'] = $prev_wp; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores prior WordPress version fixture.
			} else {
				unset( $GLOBALS['wp_version'] );
			}
		}
	}

	public function test_activity_check_completed_records_every_release_failure_code_and_preserves_failure_causes_secret_free(): void {
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Runtime/ReleaseFailure.php';
		$codes = ( new \ReflectionClass( ReleaseFailure::class ) )->getConstant( 'CODES' );
		self::assertIsArray( $codes );
		self::assertCount( 16, $codes );
		self::assertSame( array_values( array_diff( ReleaseFailure::FAULT_REASONS, array( 'not_modified' ) ) ), ManagedReleaseTargetRegistrar::CHECK_FAULT_REASONS );
		foreach ( ManagedReleaseTargetRegistrar::CHECK_FAULT_REASONS as $fault_code ) {
			$projected = DeploymentOutcomeMessage::activity_facts( (string) wp_json_encode( array( 'diagnostic_code' => $fault_code ) ) );
			self::assertArrayHasKey( 'Failure cause', $projected, $fault_code );
			self::assertNotSame( $fault_code, $projected['Failure cause'], $fault_code );
		}

		[ $registrar, , $connection ] = $this->recording_world();
		foreach ( $codes as $index => $code ) {
			self::assertIsString( $code );
			self::record_native_check( $registrar, sprintf( '%032x', $index + 1 ), self::outcome( 'failed', $code ) );
			self::assertSame( self::outcome( 'failed', $code ), $registrar->check_outcome( 'plugin', self::NATIVE_PLUGIN ), $code );
			self::assertSame( array( 'failed', $code ), array( $connection->rows[ $index ]['status'] ?? null, $connection->rows[ $index ]['reason'] ?? null ), $code );
		}

		[ $registrar, , $connection ] = $this->recording_world();
		$secret                       = sprintf( '%s %s%s', 'Bearer', 'canary_', str_repeat( 'z', 24 ) );
		foreach ( array(
			array( 'failed', 'repository_access_unavailable', 'repository_access_unavailable', 'http_401', 'failed', 'repository_access_unavailable', 'http_401', 'Authentication rejected (HTTP 401)', 0, 'is-error' ),
			array( 'failed', 'repository_access_unavailable', 'repository_access_unavailable', 'http_404', 'failed', 'repository_access_unavailable', 'http_404', 'Repository or release not found (HTTP 404)', 0, 'is-error' ),
			array( 'failed', 'credential_unavailable', 'credential_unavailable', 'credential_missing', 'failed', 'credential_unavailable', 'credential_missing', 'No credential is saved for this request', 0, 'is-error' ),
			array( 'failed', 'credential_unavailable', 'credential_unavailable', 'credential_resolver_failed', 'failed', 'credential_unavailable', 'credential_resolver_failed', 'Saved credential could not be read', 0, 'is-error' ),
			array( 'failed', 'operation_failed', 'release_list_failed', 'blocked_by_site', 'failed', 'operation_failed', 'blocked_by_site', 'Outbound request blocked by this site', 0, 'is-warning' ),
			array( 'failed', 'operation_failed', 'release_list_failed', 'http_timeout', 'failed', 'operation_failed', 'http_timeout', 'Request timed out', 0, 'is-warning' ),
			array( 'failed', 'rate_limited', 'rate_limited', 'rate_limited_secondary', 'failed', 'rate_limited', 'rate_limited_secondary', 'Secondary rate limit', 0, 'is-warning' ),
			array( 'failed', 'operation_failed', 'release_list_failed', 'rate_limited', 'failed', 'rate_limited', 'rate_limited', 'Rate limited', 0, 'is-warning' ),
			array( 'failed', 'search_exhausted', 'search_exhausted', 'search_exhausted', 'failed', 'search_exhausted', 'search_exhausted', 'Release search limit reached', 2, 'is-warning' ),
			array( 'skipped', 'not_modified', null, 'not_modified', 'skipped', 'not_modified', null, null, 0, 'is-pending' ),
			array( 'failed', 'operation_failed', 'release_list_failed', 'unclosed_' . $secret, 'failed', 'operation_failed', null, null, 0, 'is-warning' ),
		) as $index => [ $in_status, $in_reason, $val_code, $in_fault, $exp_status, $exp_reason, $exp_fault, $exp_label, $gate_idx, $gate_state ] ) {
			self::record_native_check(
				$registrar,
				sprintf( '%032x', $index + 1 ),
				array(
					'status'                    => $in_status,
					'reason'                    => $in_reason,
					'candidate_validation_code' => $val_code,
					'fault'                     => array(
						'code'   => $in_reason,
						'reason' => $in_fault,
						'detail' => $secret,
					),
				)
			);
			self::assertSame( self::outcome( $exp_status, $exp_reason ), $registrar->check_outcome( 'plugin', self::NATIVE_PLUGIN ) );
			$row       = $connection->rows[ $index ];
			$raw_facts = (string) ( $row['facts'] ?? '' );
			self::assertSame( array( $exp_status, $exp_reason ), array( $row['status'], $row['reason'] ) );
			self::assertStringNotContainsString( $secret, $raw_facts );
			$decoded = json_decode( $raw_facts, true );
			self::assertIsArray( $decoded );
			self::assertSame( array( $exp_fault, $exp_label ), array( $decoded['diagnostic_code'] ?? null, DeploymentOutcomeMessage::activity_facts( $raw_facts )['Failure cause'] ?? null ) );

			$readiness = $this->project_readiness(
				array(
					'id'         => $index + 1,
					'status'     => $exp_status,
					'reason'     => $exp_reason,
					'checked_at' => 1700000000,
				)
			);
			self::assertSame( array( false, $gate_state ), array( $readiness['is_ready'], $readiness['gates'][ $gate_idx ]['state'] ) );
		}

		$record_fault    = static fn ( string $id, string $in_status, string $in_reason, ?string $fault_reason = null ) => self::record_native_check(
			$registrar,
			$id,
			array(
				'status' => $in_status,
				'reason' => $in_reason,
				'fault'  => null === $fault_reason ? null : array(
					'code'   => $in_reason,
					'reason' => $fault_reason,
					'detail' => null,
				),
			)
		);
		$assert_last_304 = function ( string $expected_reason, bool $expected_ready ) use ( $registrar ): array {
			$last = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
			self::assertIsArray( $last );
			self::assertSame( array( 'succeeded', $expected_reason ), array( $last['status'], $last['reason'] ) );
			$readiness = $this->project_readiness( $last );
			self::assertSame( $expected_ready, $readiness['is_ready'] );

			return $readiness;
		};

		$record_fault( str_repeat( '1', 32 ), 'succeeded', 'no_candidates' );
		$record_fault( str_repeat( '2', 32 ), 'failed', 'operation_failed', 'http_timeout' );
		$record_fault( str_repeat( '3', 32 ), 'skipped', 'not_modified', 'not_modified' );
		self::assertSame( 'is-error', $assert_last_304( 'no_candidates', false )['gates'][2]['state'] );

		$record_fault( str_repeat( '4', 32 ), 'skipped', 'not_modified', 'not_modified' );
		$assert_last_304( 'no_candidates', false );

		$record_fault( str_repeat( '5', 32 ), 'succeeded', 'no_newer_candidate' );
		$record_fault( str_repeat( '6', 32 ), 'failed', 'operation_failed', 'http_timeout' );
		$record_fault( str_repeat( '7', 32 ), 'skipped', 'not_modified', 'not_modified' );
		self::assertIsInt( $assert_last_304( 'not_modified', true )['checked_at'] );

		$record_fault( str_repeat( '8', 32 ), 'succeeded', 'update_available' );
		$record_fault( str_repeat( 'a', 32 ), 'skipped', 'not_modified', 'not_modified' );
		$assert_last_304( 'not_modified', true );

		self::record_native_check(
			$registrar,
			str_repeat( '9', 32 ),
			array(
				'relationship'      => 'newer',
				'candidate_version' => '2.0.0',
				'rejections'        => array( 'archive_root_mismatch' ),
			)
		);
		$last = $registrar->last_check( 'plugin', self::NATIVE_PLUGIN );
		self::assertIsArray( $last );
		self::assertSame( array( 'package_archive_root_invalid' ), $last['rejections'] ?? null );
	}

	/** @return iterable<string, array{string, string, ?string, string, string, string}> */
	public static function native_update_capture_and_refusal_provider(): iterable {
		yield 'single manual updater failure' => array( 'single', 'ran_wp_release_updater_download_digest_mismatch', null, 'failed', 'upgrader_failed', '{"diagnostic_code":"download_digest_mismatch","offered_version":"2.4.0"}' );
		yield 'ajax single-target bulk WP failure' => array( 'ajax', 'copy_failed', null, 'failed', 'upgrader_failed', '{"offered_version":"2.4.0","source_code":"copy_failed"}' );
		yield 'multi-target bulk refusal' => array( 'bulk_multi', '', null, 'rejected', 'unsupported_context', '{"offered_version":"2.4.0"}' );
		yield 'scheduled auto-update failure' => array( 'auto', 'ran_wp_release_updater_acquisition_failed', null, 'failed', 'upgrader_failed', '{"diagnostic_code":"acquisition_failed","offered_version":"2.4.0"}' );
		yield 'native refusal target_is_working_copy' => array( 'single', 'ran_wp_release_updater_target_is_working_copy', null, 'rejected', 'install_rejected', '{"diagnostic_code":"target_is_working_copy","offered_version":"2.4.0"}' );
		yield 'native refusal policy_blocked' => array( 'ajax', 'ran_wp_release_updater_policy_blocked', null, 'rejected', 'install_rejected', '{"diagnostic_code":"policy_blocked","offered_version":"2.4.0"}' );
		yield 'native refusal binding_fence_lost' => array( 'auto', 'ran_wp_release_updater_binding_fence_lost', null, 'rejected', 'install_rejected', '{"diagnostic_code":"binding_fence_lost","offered_version":"2.4.0"}' );
		yield 'native refusal maintenance_active' => array( 'single', 'ran_wp_release_updater_maintenance_active', null, 'rejected', 'install_rejected', '{"diagnostic_code":"maintenance_active","offered_version":"2.4.0"}' );
		yield 'post-source-selection working copy refusal' => array( 'provider_uncertain', 'target_is_working_copy', null, 'rejected', 'install_rejected', '{"diagnostic_code":"target_is_working_copy","offered_version":"2.4.0"}' );
		yield 'post-source-selection real uncertain' => array( 'provider_uncertain', 'unverified_install_result', null, 'incomplete', 'release_update.unconfirmed', '{"diagnostic_code":"unverified_install_result","offered_version":"2.4.0"}' );
		yield 'install_release failed working copy refusal' => array( 'exact', 'target_is_working_copy', 'failed', 'rejected', 'install_rejected', '{"diagnostic_code":"target_is_working_copy","offered_version":"2.4.0"}' );
		yield 'install_release failed policy_blocked refusal' => array( 'exact', 'policy_blocked', 'failed', 'rejected', 'install_rejected', '{"diagnostic_code":"policy_blocked","offered_version":"2.4.0"}' );
		yield 'install_release failed binding_fence_lost refusal' => array( 'exact', 'binding_fence_lost', 'failed', 'rejected', 'install_rejected', '{"diagnostic_code":"binding_fence_lost","offered_version":"2.4.0"}' );
		yield 'install_release refused maintenance_active' => array( 'exact', 'maintenance_active', 'refused', 'rejected', 'install_rejected', '{"diagnostic_code":"maintenance_active","offered_version":"2.4.0"}' );
		yield 'install_release real failure facts' => array( 'exact', 'acquisition_failed', 'failed', 'failed', 'install_failed', '{"diagnostic_code":"acquisition_failed","offered_version":"2.4.0"}' );
	}

	#[DataProvider( 'native_update_capture_and_refusal_provider' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_native_update_capture_paths_classify_refusals_and_store_facts( string $path, string $code, ?string $report_status, string $expected_status, string $expected_code, string $expected_facts ): void {
		$package                                = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', 'auto' === $path ? DeploymentPolicy::AUTOMATIC : DeploymentPolicy::MANUAL );
		$facade                                 = new RuntimeUpdaterFacade( diagnostics: array( 'offered_version' => '2.4.0' ) );
		$connection                             = new InMemoryActivityConnection();
		[ $registrar ]                          = $this->native_plugin_registrar( $package, activity: $this->activity_store( $connection ), facade: $facade );
		$GLOBALS['ran_booster_runtime_actions'] = array();
		try {
			if ( 'exact' === $path ) {
				$GLOBALS['ran_booster_read_only_check'] = array(
					'calls'  => array(),
					'answer' => array(
						'status'               => $report_status,
						'code'                 => $code,
						'finalization_pending' => false,
					),
				);
				ManagedReleaseTargetRegistrar::install_release( 'plugin', self::NATIVE_PLUGIN, '101', 'v2.4.0', false, '2.4.0' );
			} elseif ( 'bulk_multi' === $path ) {
				self::assertInstanceOf( \WP_Error::class, $registrar->authorize_native_download( false, 'https://example.test/release.zip', self::bulk_upgrader( 2, 1 ), array( 'plugin' => self::NATIVE_PLUGIN ) ) );
			} elseif ( 'provider_uncertain' === $path ) {
				$upgrader = (object) array(
					'bulk'   => false,
					'skin'   => (object) array( 'result' => null ),
					'result' => null,
				);
				self::assertFalse( $registrar->authorize_native_download( false, 'https://example.test/release.zip', $upgrader, self::NATIVE_EXTRA ) );
				self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
				$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
				$facade->replace_diagnostics(
					array(
						'offered_version' => '2.4.0',
						'state'           => 'failed',
						'code'            => $code,
					)
				);
				$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'uncertain' );
			} else {
				if ( 'auto' === $path ) {
					$GLOBALS['ran_booster_runtime_action'] = 'wp_maybe_auto_update';
				}
				$error    = new \WP_Error( $code, 'redacted' );
				$skin     = 'auto' === $path ? new \Automatic_Upgrader_Skin() : (object) array( 'result' => $error );
				$upgrader = 'ajax' === $path
					? self::bulk_upgrader(
						1,
						1,
						array(
							'skin'   => $skin,
							'result' => $error,
						)
					)
					: (object) array(
						'bulk'   => false,
						'skin'   => $skin,
						'result' => $error,
					);
				$extra    = 'ajax' === $path ? array( 'plugin' => self::NATIVE_PLUGIN ) : self::NATIVE_EXTRA;
				self::assertFalse( $registrar->authorize_native_download( false, 'https://example.test/release.zip', $upgrader, $extra ) );
				$complete = 'ajax' === $path
					? array(
						'action'  => 'update',
						'type'    => 'plugin',
						'bulk'    => true,
						'plugins' => array( self::NATIVE_PLUGIN ),
					)
					: $extra;
				$registrar->complete_native_mutation( $upgrader, $complete );
			}
			self::assertCount( 1, $connection->rows );
			$row = $connection->rows[0];
			self::assertSame( array( 'package.update', $expected_status, $expected_code, $expected_facts ), array( $row['operation'], $row['status'], 'incomplete' === $expected_status ? $row['stage'] : $row['reason'], $row['facts'] ) );
		} finally {
			unset( $GLOBALS['ran_booster_runtime_action'], $GLOBALS['ran_booster_read_only_check'] );
		}
	}

	public function test_block_working_copy_auto_update_stays_silent_out_of_activity(): void {
		$package                      = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::AUTOMATIC );
		[ $registrar, , $connection ] = $this->recording_world( DeploymentPolicy::AUTOMATIC, $package );
		$git_dir                      = rtrim( WP_PLUGIN_DIR, '/\\' ) . '/example/.git';
		self::make_dir( $git_dir );
		try {
			self::assertFalse( $registrar->block_working_copy_plugin_auto_update( true, (object) array( 'plugin' => self::NATIVE_PLUGIN ) ) );
			self::assertSame( array(), $connection->rows );
		} finally {
			@rmdir( $git_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean temporary working-copy marker.
		}
	}

	/** @return array{status: string, reason: string} */
	private static function outcome( string $status, string $reason ): array {
		return array(
			'status' => $status,
			'reason' => $reason,
		);
	}

	/**
	 * @param array{id?: int, status: string, reason: string, checked_at?: int, rejections?: list<string>}|null $last_check
	 * @return array<string, mixed>
	 */
	private function project_readiness( ?array $last_check ): array {
		$status = new ReleaseTrackingStatus( 'plugin', self::NATIVE_PLUGIN, 'release_asset', 1, '123456789', 'manual', new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE, 'https://github.com/example/example', 'example' ), null, 'example', '1.0.0', '', false, '', '', '', 'stable' );

		return PackageStatusProjection::release_readiness( 'package_page', 'plugin', $status->eligibility(), $status, $last_check, DeploymentPolicy::MANUAL );
	}

	/**
	 * @param Package|callable(): Package|null $live
	 * @return array{0: ManagedReleaseTargetRegistrar, 1: ActivityConnection, 2: RuntimeUpdaterFacade, 3: Package}
	 */
	private function activity_world( ?Package $package = null, Package|callable|null $live = null ): array {
		$package                ??= $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$connection               = new ActivityConnection();
		[ $registrar, , $target ] = $this->native_plugin_registrar( $package, $live, $this->activity_store( $connection ) );

		return array( $registrar, $connection, $target, $package );
	}

	/** @return array{0: ManagedReleaseTargetRegistrar, 1: InMemoryActivityConnection, 2: RuntimeUpdaterLock} */
	private function in_memory_activity_world( Package $package, string $provider = 'gh' ): array {
		$GLOBALS['ran_booster_runtime_actions'] = array();
		$connection                             = new InMemoryActivityConnection();
		[ $registrar, $lock ]                   = $this->native_plugin_registrar( $package, activity: $this->activity_store( $connection ), provider: $provider );

		return array( $registrar, $connection, $lock );
	}
}
