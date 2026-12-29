<?php
/**
 * Runtime integration tests for persisted/stale managed offer authority fences, native diagnostics refresh, and read-only check throttling.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RAN\Activity\ActivityStore;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\Admin\PastReleaseObservation;
use RAN\Deployment\DeploymentPolicy;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

final class ManagedReleaseOfferAndRefreshTest extends ManagedReleaseRuntimeTestCase {

	private const array THEME_EXTRA = array(
		'theme'  => 'example-theme',
		'action' => 'update',
		'type'   => 'theme',
	);

	public function test_stale_managed_offers_fail_closed_when_target_registration_fails(): void {
		$registrar = $this->dual_package_registrar( $this->release_metadata_registry( target_factory: static fn (): never => throw new \RuntimeException( 'target rejected' ) ) );
		$incoming  = new \WP_Error( 'download_failed', 'Download already failed.' );
		self::assertSame( $incoming, $registrar->authorize_native_download( $incoming, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		foreach ( array( self::NATIVE_EXTRA, self::THEME_EXTRA ) as $extra ) {
			$this->assert_native_fenced( $registrar, $extra );
		}
	}

	#[TestWith( array( 'returned_to_branch' ), 'returned to branch' )]
	#[TestWith( array( 'branch_companion' ), 'branch companion recorded' )]
	#[TestWith( array( 'row_disappeared' ), 'management row disappeared' )]
	#[TestWith( array( 'read_uncertain' ), 'repository read uncertain' )]
	public function test_native_download_and_mutation_fail_closed_when_authority_is_lost( string $scenario ): void {
		if ( 'branch_companion' === $scenario ) {
			[ $registrar ] = $this->native_plugin_registrar( $this->manual_plugin() );
			$this->package( 'theme', 'branch-theme', 'branch-theme', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		} else {
			$registrar = match ( $scenario ) {
				'returned_to_branch' => $this->native_plugin_registrar( $this->manual_plugin(), $this->manual_plugin( PackageSource::BRANCH ) )[0],
				'row_disappeared'    => $this->native_plugin_registrar( $this->manual_plugin(), static fn (): Package => throw new PluginNotFound() )[0],
				'read_uncertain'     => $this->build_registrar( $this->stub_plugins( single: new \RuntimeException( 'read failed' ) ), register: true ),
				default              => throw new \InvalidArgumentException( $scenario ),
			};
		}
		$this->assert_native_fenced( $registrar );
	}

	public function test_branch_managed_and_unmanaged_targets_remain_outside_native_release_fence(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar( $this->manual_plugin( PackageSource::BRANCH ) );
		$incoming             = '/tmp/branch-artifact.zip';
		self::assertSame( array( $incoming, $incoming, 0, array() ), array( $registrar->authorize_native_download( $incoming, $incoming, new \stdClass(), self::NATIVE_EXTRA ), $registrar->fence_native_mutation( $incoming, self::NATIVE_EXTRA ), $lock->acquires, $lock->releases ) );

		$unmanaged = $this->build_registrar( $this->stub_plugins( single: new PluginNotFound() ), $this->stub_themes( single: new ThemeNotFound() ), register: true );
		foreach ( array( self::NATIVE_EXTRA, self::THEME_EXTRA ) as $extra ) {
			self::assertSame( array( false, false ), array( $unmanaged->authorize_native_download( false, 'package.zip', new \stdClass(), $extra ), $unmanaged->fence_native_mutation( false, $extra ) ) );
		}
	}

	#[TestWith( array( false ), 'inactive diagnostics' )]
	#[TestWith( array( true ), 'throwing diagnostics' )]
	public function test_inactive_or_throwing_target_diagnostics_fence_native_update( bool $throws ): void {
		$package = $this->manual_plugin();
		$break   = static fn ( RuntimeUpdaterFacade $facade ) => $throws ? $facade->fail_diagnostics() : $facade->replace_diagnostics( array( 'state' => 'inactive' ) );

		[ $registrar, , $facade ] = $this->native_plugin_registrar( $package );
		$break( $facade );
		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );

		[ $registrar, , $facade ] = $this->native_plugin_registrar( $package );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		$break( $facade );
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
	}

	public function test_persisted_managed_offer_requires_active_target_and_unavailable_state_retains_ownership(): void {
		[ $registrar, , $target ] = $this->native_plugin_registrar( $this->manual_plugin() );
		$target->replace_diagnostics( array( 'state' => 'unavailable' ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );

		$target->replace_diagnostics( array( 'state' => 'active' ) );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, self::filter_offers( $registrar, array( self::NATIVE_PLUGIN ), array( self::NATIVE_PLUGIN ) )->response );

		$target->replace_diagnostics( array( 'state' => 'inactive' ) );
		$filtered = self::filter_offers( $registrar, array( self::NATIVE_PLUGIN ), array( self::NATIVE_PLUGIN ) );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $filtered->no_update );

		$target->fail_diagnostics();
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, self::filter_offers( $registrar, array( self::NATIVE_PLUGIN ) )->response );

		$no_cap = $this->dual_package_registrar( $this->metadata_only_registry() );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, self::filter_offers( $no_cap, array( self::NATIVE_PLUGIN ) )->response );
		self::assertArrayNotHasKey( 'example-theme', self::filter_offers( $no_cap, array( 'example-theme' ), type: 'theme' )->response );
	}

	public function test_persisted_managed_offers_fail_closed_after_source_change_repository_failure_or_absent_offer(): void {
		$branch = self::filter_offers( $this->build_registrar( $this->stub_plugins( array( self::NATIVE_PLUGIN => $this->manual_plugin( PackageSource::BRANCH ) ) ) ), array( self::NATIVE_PLUGIN, 'unmanaged/other.php' ), array( self::NATIVE_PLUGIN ) );
		self::assertSame( array( array( 'unmanaged/other.php' ), array( self::NATIVE_PLUGIN ) ), array( array_keys( $branch->response ), array_keys( $branch->no_update ) ) );

		$failed = self::filter_offers( $this->build_registrar( $this->stub_plugins( new \RuntimeException( 'read failed' ) ) ), array( self::NATIVE_PLUGIN, 'unmanaged/other.php' ), array( self::NATIVE_PLUGIN ) );
		self::assertSame( array( array( self::NATIVE_PLUGIN, 'unmanaged/other.php' ), array( self::NATIVE_PLUGIN ) ), array( array_keys( $failed->response ), array_keys( $failed->no_update ) ) );

		$package   = $this->manual_plugin();
		$reads     = 0;
		$registrar = $this->build_registrar(
			$this->stub_plugins(
				array( self::NATIVE_PLUGIN => $package ),
				static function () use ( &$reads, $package ): Package {
					++$reads;
					return $package;
				}
			)
		);
		self::assertArrayHasKey( 'unmanaged/other.php', self::filter_offers( $registrar, array( 'unmanaged/other.php' ) )->response );
		self::assertSame( 0, $reads );

		$present = self::filter_offers( $registrar, array( self::NATIVE_PLUGIN, 'unmanaged/other.php' ) );
		self::assertSame( array( 1, array( 'unmanaged/other.php' ) ), array( $reads, array_keys( $present->response ) ) );
	}

	#[TestWith( array( null, '' ), 'registered target' )]
	#[TestWith( array( 'packages/example', 'subdirectory_not_supported' ), 'quarantined nested target' )]
	public function test_repository_failure_suppresses_core_tracked_release_offers( ?string $subdirectory, string $expected_failure ): void {
		$package   = $this->manual_plugin( subdirectory: $subdirectory );
		$reads     = 0;
		$registrar = $this->build_registrar(
			$this->stub_plugins(
				static function () use ( &$reads, $package ): array {
					return 0 < $reads++ ? throw new \RuntimeException( 'read failed' ) : array( self::NATIVE_PLUGIN => $package );
				},
				null === $subdirectory ? $package : null
			),
			store: self::release_store(),
			register: true
		);
		$filtered  = self::filter_offers( $registrar, array( self::NATIVE_PLUGIN, 'unmanaged/other.php' ) );
		self::assertSame( array( $expected_failure, array( 'unmanaged/other.php' ) ), array( $registrar->failure_code( 'plugin', self::NATIVE_PLUGIN ), array_keys( $filtered->response ) ) );
	}

	public function test_previously_registered_target_becoming_nested_loses_offer_and_authority_and_default_target_accepts_named_args(): void {
		$registered    = $this->manual_plugin();
		$live          = $registered;
		[ $registrar ] = $this->native_plugin_registrar(
			$registered,
			static function () use ( &$live ): Package {
				return $live;
			}
		);
		$live          = $this->manual_plugin( subdirectory: 'packages/example' );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, self::filter_offers( $registrar, array( self::NATIVE_PLUGIN ) )->response );
		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );

		$providers = $this->release_metadata_registry();
		$target    = RuntimeReleaseProvider::bridge( $providers )->create_native_target( 'gh', $providers->require_capability( 'gh', RepositoryReleaseSupport::class ), 'plugin', new RepositoryReference( 'owner/example', '123456789', false, null ), '/tmp/example/example.php', self::NATIVE_PLUGIN, 'stable', 'manual' );
		self::assertInstanceOf( RepositoryReleaseNativeTarget::class, $target );
		self::assertTrue( $target->register() );
	}

	public function test_facade_projects_native_diagnostics_and_refreshes_only_exact_release_revision(): void {
		$package   = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::AUTOMATIC );
		$plugins   = $this->stub_plugins();
		$themes    = $this->stub_themes( array( 'example-theme' => $package ), $package );
		$store     = self::release_store( 'theme', 'example-theme', 'example-theme', 'style.css' );
		$updater   = new RuntimeUpdaterFacade(
			diagnostics: array(
				'state'                => 'ready',
				'code'                 => 'release_available',
				'offered_version'      => '2.0.0',
				'last_check'           => 1_700_000_000,
				'installed_version'    => '1.0.0',
				'version_relationship' => 'newer',
			)
		);
		$registrar = $this->build_registrar( $plugins, $themes, $store, $this->release_metadata_registry( target_factory: self::fixed_target_factory( $updater ) ), register: true );
		$refreshes = array();
		$answer    = (object) array( 'value' => self::scoped_report() );
		$lock      = new RuntimeUpdaterLock();
		$this->stub_filter(
			'ran_wp_release_updater_refresh_target_v1',
			static function ( mixed $value, string $type, string $identifier ) use ( &$refreshes, $answer ): mixed {
				unset( $value );
				$refreshes[] = array( $type, $identifier );
				return $answer->value;
			}
		);
		$facade = $this->build_facade( $plugins, $themes, $store, lock: $lock, registrar: $registrar );
		$status = $facade->status( 'theme', 'example-theme' );

		self::assertSame( array( '123456789', '2.0.0', 'stable', true ), array( $status->provider_repository_id(), $status->latest_version(), $status->channel(), $status->update_available() ) );
		self::assertSame( array( 'refresh_unchecked', array( array( 'theme', 'example-theme' ) ), 0 ), array( $facade->refresh( 'theme', 'example-theme', 1 )->code(), $refreshes, $updater->refreshes() ) );
		self::assertInstanceOf( RepositoryReleaseNativeTarget::class, $registrar->target( 'theme', 'example-theme' ) );

		foreach ( array( null, 'yes', array( 'status' => 'succeeded' ), array( 'reason' => 'update_available' ) ) as $unanswered ) {
			$answer->value = $unanswered;
			self::assertSame( 'refresh_failed', $facade->refresh( 'theme', 'example-theme', 1 )->code() );
		}
		self::assertFalse( $facade->refresh( 'theme', 'example-theme', 2 )->successful() );
		self::assertSame( array( 5, 0, 0, array() ), array( count( $refreshes ), $updater->refreshes(), $lock->acquires, $lock->releases ) );
	}

	#[TestWith( array( 'skipped', 'policy_disabled', 'refresh_skipped_disabled' ), 'disabled' )]
	#[TestWith( array( 'skipped', 'policy_forced_off', 'refresh_skipped_forced_off' ), 'forced off' )]
	#[TestWith( array( 'skipped', 'discovery_not_admitted', 'refresh_unchecked' ), 'not admitted' )]
	#[TestWith( array( 'rejected', 'candidate_rejected', 'refresh_rejected' ), 'rejected' )]
	#[TestWith( array( 'failed', 'release_list_failed', 'refresh_check_failed' ), 'failed' )]
	#[TestWith( array( 'failed', 'release_list_failed', 'refresh_rate_limited', true ), 'rate limited' )]
	#[TestWith( array( 'failed', 'candidate_inspection_failed', 'refresh_rate_limited', true ), 'inspect limit' )]
	public function test_refresh_never_reports_success_for_a_check_that_did_not_succeed( string $status, string $reason, string $code, bool $rate_limited = false ): void {
		[ $facade, $registrar ] = $this->native_plugin_facade();
		$this->stub_filter(
			'ran_wp_release_updater_refresh_target_v1',
			static function () use ( $registrar, $status, $reason, $rate_limited ): array {
				self::emit_observed_check( $registrar, $status, $reason, str_repeat( 'c', 32 ), rate_limited: $rate_limited );
				return self::scoped_report( $status, $reason );
			}
		);
		$result = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
		self::assertSame( array( false, $code, $rate_limited ? 'rate_limited' : $reason ), array( $result->successful(), $result->code(), $result->check_reason() ) );
	}

	public function test_a_refresh_that_observes_no_check_does_not_reuse_the_previous_outcome(): void {
		[ $facade, $registrar ] = $this->native_plugin_facade();
		$updater                = (object) array(
			'observed' => array( 'skipped', 'policy_disabled' ),
			'report'   => self::scoped_report( 'skipped', 'policy_disabled' ),
		);
		$this->stub_filter(
			'ran_wp_release_updater_refresh_target_v1',
			static function () use ( $registrar, $updater ): array {
				if ( null !== $updater->observed ) {
					self::emit_observed_check( $registrar, $updater->observed[0], $updater->observed[1], str_repeat( 'd', 32 ) );
				}
				return $updater->report;
			}
		);

		self::assertSame( 'refresh_skipped_disabled', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code() );
		foreach ( array( 'update_available', 'no_newer_candidate', 'no_candidates' ) as $success ) {
			$updater->observed = array( 'succeeded', $success );
			$updater->report   = self::scoped_report( 'succeeded', $success );
			self::assertSame( 'release_refreshed', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code(), $success );
		}
		foreach ( array(
			'unobserved' => array( null, 'update_available' ),
			'mismatched' => array( array( 'succeeded', 'no_candidates' ), 'update_available' ),
			'unknown'    => array( array( 'succeeded', 'something_new' ), 'something_new' ),
		) as $case => [ $observed, $reported ] ) {
			$updater->observed = $observed;
			$updater->report   = self::scoped_report( 'succeeded', $reported );
			$unchecked         = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
			self::assertSame( array( 'refresh_unchecked', 'check_not_observed' ), array( $unchecked->code(), $unchecked->check_reason() ), $case );
		}
		foreach ( array( array( null, 'runtime_busy' ), array( array( 'succeeded', 'no_newer_candidate' ), 'runtime_liveness_lost' ) ) as [ $observed, $reported ] ) {
			$updater->observed = $observed;
			$updater->report   = self::scoped_report( 'failed', $reported );
			$outcome           = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
			self::assertSame( array( 'refresh_check_failed', $reported ), array( $outcome->code(), $outcome->check_reason() ) );
		}
	}

	/** @return array<string, array{0: DeploymentPolicy, 1: ?array<string, mixed>, 2: string, 3: string, 4: bool, 5?: bool}> */
	public static function read_only_check_answers(): array {
		$report = static fn ( string $status, string $reason, ?string $candidate = null, array $extra = array() ): array => self::scoped_report(
			$status,
			$reason,
			array_replace(
				array(
					'policy'            => 'disabled',
					'relationship'      => null === $candidate ? null : 'newer',
					'candidate_version' => $candidate,
				),
				$extra
			)
		);

		return array(
			'newer release'          => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'newer_release_observed', '2.0.0' ), 'refresh_newer_while_off', 'newer_release_observed', true ),
			'no newer release'       => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'no_newer_candidate' ), 'refresh_current_while_off', 'no_newer_candidate', true ),
			'no candidates'          => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'no_candidates' ), 'refresh_current_while_off', 'no_candidates', true ),
			'rejected'               => array( DeploymentPolicy::DISABLED, $report( 'rejected', 'candidate_rejected' ), 'refresh_rejected', 'candidate_rejected', true ),
			'failed'                 => array( DeploymentPolicy::DISABLED, $report( 'failed', 'release_list_failed' ), 'refresh_check_failed', 'release_list_failed', true ),
			'rate limited'           => array( DeploymentPolicy::DISABLED, $report( 'failed', 'release_list_failed' ), 'refresh_rate_limited', 'rate_limited', true, true ),
			'inspect limit'          => array( DeploymentPolicy::DISABLED, $report( 'failed', 'candidate_inspection_failed' ), 'refresh_rate_limited', 'rate_limited', true, true ),
			'busy'                   => array( DeploymentPolicy::DISABLED, $report( 'failed', 'runtime_busy' ), 'refresh_check_failed', 'runtime_busy', true ),
			'forced off'             => array( DeploymentPolicy::DISABLED, $report( 'skipped', 'policy_forced_off' ), 'refresh_skipped_forced_off', 'policy_forced_off', true ),
			'older runtime'          => array( DeploymentPolicy::DISABLED, null, 'release_refreshed', '', false ),
			'offer claimed'          => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'newer_release_observed', '2.0.0', array( 'offered' => true ) ), 'release_refreshed', '', false ),
			'unobserved claim'       => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'no_newer_candidate', null, array( 'unobserved' => true ) ), 'refresh_unchecked', 'check_not_observed', true ),
			'bad reason'             => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'Bad Reason' ), 'release_refreshed', '', false ),
			'unknown reason'         => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'something_new' ), 'refresh_unchecked', 'something_new', true ),
			'manual is not asked'    => array( DeploymentPolicy::MANUAL, $report( 'succeeded', 'newer_release_observed', '2.0.0' ), 'release_refreshed', '', false ),
			'automatic is not asked' => array( DeploymentPolicy::AUTOMATIC, $report( 'succeeded', 'newer_release_observed', '2.0.0' ), 'release_refreshed', '', false ),
		);
	}

	/** @param array<string, mixed>|null $report */
	#[DataProvider( 'read_only_check_answers' )]
	public function test_check_releases_asks_the_read_only_check_only_while_updates_are_off( DeploymentPolicy $policy, ?array $report, string $code, string $check_reason, bool $answered, bool $rate_limited = false ): void {
		$connection                      = new ActivityConnection();
		[ $facade, $registrar, $target ] = $this->native_plugin_facade( $policy, $this->activity_store( $connection ) );
		$asked                           = 0;
		$native                          = 0;
		$this->seed_update_transient( 'plugin', self::NATIVE_PLUGIN );
		$this->stub_filter(
			'ran_wp_release_updater_refresh_target_v1',
			static function () use ( &$native, $registrar ): array {
				++$native;
				return ( self::observed_refresh( $registrar ) )();
			}
		);
		$this->stub_filter(
			'ran_wp_release_updater_check_releases_v1',
			static function () use ( &$asked, $registrar, $report, $rate_limited ): ?array {
				++$asked;
				if ( null !== $report && ! isset( $report['unobserved'] ) && ! in_array( $report['reason'], array( 'policy_forced_off', 'runtime_busy', 'Bad Reason', 'something_new' ), true ) ) {
					self::emit_observed_check( $registrar, (string) $report['status'], (string) $report['reason'], str_repeat( 'e', 32 ), is_string( $report['relationship'] ) ? $report['relationship'] : null, is_string( $report['candidate_version'] ) ? $report['candidate_version'] : null, $rate_limited );
				}
				return $report;
			}
		);

		$result = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
		self::assertSame( array( $code, $check_reason, DeploymentPolicy::DISABLED === $policy ? 1 : 0, $answered ? 0 : 1, 0 ), array( $result->code(), $result->check_reason(), $asked, $native, $target->refreshes() ) );
		$this->assert_recheck_not_requested( 'plugin', self::NATIVE_PLUGIN );
		if ( 'release_refreshed' === $code ) {
			self::assertTrue( $result->successful() );
			return;
		}
		self::assertSame( array( false, 'refresh_newer_while_off' === $code ? '2.0.0' : '' ), array( $result->successful(), $result->detail() ) );
		if ( 'newer_release_observed' !== $check_reason ) {
			return;
		}
		$completions = array_values( array_filter( $connection->prepared, static fn ( array $query ): bool => str_starts_with( $query['sql'], 'UPDATE' ) ) );
		self::assertCount( 1, $completions );
		self::assertSame( array( 'succeeded', 'newer_release_observed', 'established' ), array( $completions[0]['args'][0], $completions[0]['args'][1], $completions[0]['args'][5] ) );
		self::assertSame(
			array(
				'version' => '2.0.0',
				'at'      => '2026-11-13 10:00:00',
			),
			PastReleaseObservation::from_record(
				array(
					'facts'   => $completions[0]['args'][4],
					'sort_at' => '2026-11-13 10:00:00',
				)
			)
		);
	}

	public function test_the_default_read_only_check_throttles_once_a_minute_and_refresh_targets_only_self(): void {
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'      => array(),
			'transients' => array(),
			'answer'     => null,
		);
		[ $facade, $registrar ]                 = $this->native_plugin_facade( DeploymentPolicy::DISABLED );
		$this->stub_filter( 'ran_wp_release_updater_refresh_target_v1', static fn (): array => ( self::observed_refresh( $registrar ) )() );
		$state = &$GLOBALS['ran_booster_read_only_check'];

		foreach ( array(
			null,
			'yes',
			true,
			array(
				'reason'  => 'no_newer_candidate',
				'offered' => false,
			),
		) as $answer ) {
			$state['answer'] = $answer;
			self::assertSame( 'release_refreshed', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code() );
		}
		self::assertSame( array( 4, array(), array( 'ran_wp_release_updater_check_releases_v1', null, 'plugin', self::NATIVE_PLUGIN ) ), array( count( $state['calls'] ), $state['transients'], $state['calls'][0] ) );

		foreach ( array(
			array( 'failed', 'release_list_failed', 'refresh_check_failed' ),
			array( 'skipped', 'discovery_not_admitted', 'refresh_unchecked' ),
			array( 'succeeded', 'no_newer_candidate', 'refresh_unchecked' ),
			array( 'skipped', 'policy_forced_off', 'refresh_skipped_forced_off' ),
		) as [ $status, $reason, $code ] ) {
			$state['answer'] = self::scoped_report( $status, $reason );
			self::assertSame( array( $code, $code ), array( $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code(), $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code() ) );
		}
		self::assertSame( array( 12, array() ), array( count( $state['calls'] ), $state['transients'] ) );

		foreach ( array(
			array( 'succeeded', 'newer_release_observed', 'newer', '2.0.0', 'refresh_newer_while_off' ),
			array( 'succeeded', 'no_newer_candidate', null, null, 'refresh_current_while_off' ),
			array( 'rejected', 'candidate_rejected', null, null, 'refresh_rejected' ),
		) as $index => [ $status, $reason, $relationship, $candidate, $code ] ) {
			$state['transients'] = array();
			$state['answer']     = static function () use ( $registrar, $status, $reason, $relationship, $candidate ): array {
				self::emit_observed_check( $registrar, $status, $reason, str_repeat( 'e', 32 ), $relationship, $candidate );
				return self::scoped_report( $status, $reason, array( 'candidate_version' => $candidate ) );
			};

			self::assertSame( $code, $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code() );
			$second = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
			self::assertSame( array( 13 + ( 2 * $index ), 1, 60, 'refresh_recent', 'cooldown_active' ), array( count( $state['calls'] ), count( $state['transients'] ), current( $state['transients'] ), $second->code(), $second->check_reason() ) );

			self::assertSame( $code, $facade->refresh_after_save( 'plugin', self::NATIVE_PLUGIN, 1 )->code() );
			$third = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
			self::assertSame( array( 14 + ( 2 * $index ), 'refresh_recent', 'cooldown_active' ), array( count( $state['calls'] ), $third->code(), $third->check_reason() ) );
		}

		// Default refresh asks updater to refresh only its target and fails closed on null.
		$this->reset_scenario_state();
		[ $manual_facade, $manual_reg ]         = $this->native_plugin_facade();
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'      => array(),
			'transients' => array(),
			'answer'     => self::observed_refresh( $manual_reg ),
		);
		self::assertSame( 'release_refreshed', $manual_facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code() );
		self::assertSame( array( array( 'ran_wp_release_updater_refresh_target_v1', null, 'plugin', self::NATIVE_PLUGIN ) ), $GLOBALS['ran_booster_read_only_check']['calls'] );
		$GLOBALS['ran_booster_read_only_check']['answer'] = null;
		self::assertSame( 'refresh_failed', $manual_facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code() );
		self::assertCount( 2, $GLOBALS['ran_booster_read_only_check']['calls'] );
	}

	public function test_malformed_refresh_reports_refused_read_only_answers_and_vendored_updater_contract(): void {
		[ $facade ] = $this->native_plugin_facade();
		$answer     = (object) array( 'value' => null );
		$this->stub_filter( 'ran_wp_release_updater_refresh_target_v1', static fn (): mixed => $answer->value );
		$reports = array(
			'empty reason'        => self::scoped_report( 'failed', '' ),
			'empty success'       => self::scoped_report( 'succeeded', '' ),
			'non-identifier'      => self::scoped_report( 'failed', 'Bad Reason' ),
			'unknown status'      => self::scoped_report( 'bogus', 'bogus' ),
			'missing offered'     => array_diff_key( self::scoped_report(), array( 'offered' => true ) ),
			'non-boolean offered' => self::scoped_report( overrides: array( 'offered' => 'yes' ) ),
		);

		self::assertSame( array(), $this->captured_log_lines() );
		foreach ( $reports as $case => $report ) {
			$answer->value = $report;
			self::assertSame( 'refresh_failed', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code(), $case );
		}
		self::assertSame( array_fill( 0, count( $reports ), '[ran-booster] scoped release refresh unanswered {"event":"release_refresh_unanswered"}' ), $this->captured_log_lines() );

		// A refused read-only answer never vouches for the refresh.
		$this->reset_scenario_state();
		[ $disabled_facade, $disabled_reg ] = $this->native_plugin_facade( DeploymentPolicy::DISABLED );
		$this->stub_filter( 'ran_wp_release_updater_refresh_target_v1', static fn (): array => self::scoped_report( 'succeeded', 'no_newer_candidate' ) );
		$this->stub_filter( 'ran_wp_release_updater_check_releases_v1', static fn (): array => array_replace( ( self::observed_refresh( $disabled_reg ) )(), array( 'offered' => true ) ) );
		$result = $disabled_facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
		self::assertSame( array( 'refresh_unchecked', 'check_not_observed' ), array( $result->code(), $result->check_reason() ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a vendored local source file, not a remote URL.
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/WordPress/NativePackageUpdater.php' );
		self::assertIsString( $source );
		foreach ( array( "add_filter( 'ran_wp_release_updater_check_releases_v1'", "add_filter( 'ran_wp_release_updater_refresh_target_v1'", '$report[\'offered\']', "'status'", "'reason'", "'policy'", "'relationship'", "'installed_version'", "'candidate_version'", "'candidate_validation_code'", "'offered_version'", "'newer_release_observed'", "'runtime_busy'", "'policy_forced_off'", "'runtime_liveness_lost'" ) as $needle ) {
			self::assertStringContainsString( $needle, $source );
		}
		if ( 1 !== preg_match( '/public function refresh\(\): bool \{.*?\n\t\}/s', $source, $refresh ) ) {
			self::fail( 'The vendored updater no longer declares refresh().' );
		}
		self::assertSame( array( 1, 0 ), array( substr_count( $refresh[0], 'evict_for_refresh(' ), substr_count( $source, 'delete_site_transient(' ) ) );
	}

	private function manual_plugin( PackageSource $source = PackageSource::RELEASE_ASSET, ?string $subdirectory = null ): Package {
		return $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: $source, subdirectory: $subdirectory );
	}

	private function build_registrar( ?PluginRepository $plugins = null, ?ThemeRepository $themes = null, ?RuntimeReleaseStore $store = null, ?ProviderRegistry $providers = null, bool $register = false ): ManagedReleaseTargetRegistrar {
		$registrar = $this->registrar( $plugins ?? $this->stub_plugins(), $themes ?? $this->stub_themes(), $store ?? new RuntimeReleaseStore(), new RuntimeUpdaterLock(), $providers ?? $this->release_metadata_registry() );
		if ( $register ) {
			$registrar->register();
		}

		return $registrar;
	}

	private function dual_package_registrar( ProviderRegistry $providers ): ManagedReleaseTargetRegistrar {
		$plugin = $this->manual_plugin();
		$theme  = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );

		return $this->build_registrar(
			$this->stub_plugins( array( self::NATIVE_PLUGIN => $plugin ), $plugin ),
			$this->stub_themes( array( 'example-theme' => $theme ), $theme ),
			new RuntimeReleaseStore(
				array(
					"plugin\0" . self::NATIVE_PLUGIN => self::release_config(),
					"theme\0example-theme"           => self::release_config( 'example-theme', 'style.css' ),
				)
			),
			$providers,
			register: true
		);
	}

	/** @return array{NativeReleaseTrackingFacade, ManagedReleaseTargetRegistrar, RuntimeUpdaterFacade} */
	private function native_plugin_facade( DeploymentPolicy $policy = DeploymentPolicy::MANUAL, ?ActivityStore $activity = null ): array {
		$package                          = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', $policy );
		[ $registrar, , $target, $store ] = $this->native_plugin_registrar( $package, activity: $activity );
		return array( $this->build_facade( $this->stub_plugins( single: $package ), store: $store, registrar: $registrar ), $registrar, $target );
	}

	/** @return \Closure(): array<string, mixed> */
	private static function observed_refresh( ManagedReleaseTargetRegistrar $registrar, string $status = 'succeeded', string $reason = 'no_newer_candidate' ): \Closure {
		return static function () use ( $registrar, $status, $reason ): array {
			self::emit_observed_check( $registrar, $status, $reason, str_repeat( 'f', 32 ) );
			return self::scoped_report( $status, $reason );
		};
	}
}
