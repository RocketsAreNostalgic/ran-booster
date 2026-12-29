<?php
/**
 * Runtime integration tests for persisted/stale managed offer authority fences, native diagnostics refresh, and read-only check throttling.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\DataProvider;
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
use RAN\WordPress\ManagedReleaseConfiguration;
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

	/** @return array<string, array{0: string}> */
	public static function provide_lost_native_authority_cases(): array {
		return array(
			'returned to branch'         => array( 'returned_to_branch' ),
			'branch companion recorded'  => array( 'branch_companion' ),
			'management row disappeared' => array( 'row_disappeared' ),
			'repository read uncertain'  => array( 'read_uncertain' ),
		);
	}

	#[DataProvider( 'provide_lost_native_authority_cases' )]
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

	public function test_branch_managed_target_never_enters_native_release_mutation_fence(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar( $this->manual_plugin( PackageSource::BRANCH ) );
		$incoming             = '/tmp/branch-artifact.zip';
		self::assertSame( $incoming, $registrar->authorize_native_download( $incoming, $incoming, new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertSame( $incoming, $registrar->fence_native_mutation( $incoming, self::NATIVE_EXTRA ) );
		self::assertSame( 0, $lock->acquires );
		self::assertSame( array(), $lock->releases );
	}

	public function test_unmanaged_plugin_and_theme_offers_remain_word_press_owned(): void {
		$registrar = $this->build_registrar( $this->stub_plugins( single: new PluginNotFound() ), $this->stub_themes( single: new ThemeNotFound() ), register: true );
		foreach ( array( self::NATIVE_EXTRA, self::THEME_EXTRA ) as $extra ) {
			self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), $extra ) );
			self::assertFalse( $registrar->fence_native_mutation( false, $extra ) );
		}
	}

	/** @return array<string, array{0: bool}> */
	public static function provide_fencing_diagnostics_states(): array {
		return array(
			'inactive diagnostics' => array( false ),
			'throwing diagnostics' => array( true ),
		);
	}

	#[DataProvider( 'provide_fencing_diagnostics_states' )]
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

	public function test_selected_target_with_unavailable_release_state_still_owns_its_offer(): void {
		[ $registrar, , $facade ] = $this->native_plugin_registrar( $this->manual_plugin() );
		$facade->replace_diagnostics( array( 'state' => 'unavailable' ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
	}

	public function test_persisted_managed_offer_requires_an_active_exact_native_target(): void {
		[ $registrar, , $target ] = $this->native_plugin_registrar( $this->manual_plugin() );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $this->filter_offers( $registrar, array( self::NATIVE_PLUGIN ), array( self::NATIVE_PLUGIN ) )->response );

		$target->replace_diagnostics( array( 'state' => 'inactive' ) );
		$filtered = $this->filter_offers( $registrar, array( self::NATIVE_PLUGIN ), array( self::NATIVE_PLUGIN ) );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $filtered->no_update );

		$target->fail_diagnostics();
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $this->filter_offers( $registrar, array( self::NATIVE_PLUGIN ) )->response );
	}

	public function test_persisted_plugin_and_theme_offers_are_suppressed_without_native_capability(): void {
		$registrar = $this->dual_package_registrar( $this->metadata_only_registry() );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $this->filter_offers( $registrar, array( self::NATIVE_PLUGIN ) )->response );
		self::assertArrayNotHasKey( 'example-theme', $this->filter_offers( $registrar, array( 'example-theme' ), type: 'theme' )->response );
	}

	public function test_persisted_managed_offers_fail_closed_after_source_change_or_repository_failure(): void {
		$branch = $this->filter_offers( $this->build_registrar( $this->stub_plugins( array( self::NATIVE_PLUGIN => $this->manual_plugin( PackageSource::BRANCH ) ) ) ), array( self::NATIVE_PLUGIN, 'unmanaged/other.php' ), array( self::NATIVE_PLUGIN ) );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $branch->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $branch->response );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $branch->no_update );

		$failed = $this->filter_offers( $this->build_registrar( $this->stub_plugins( new \RuntimeException( 'read failed' ) ) ), array( self::NATIVE_PLUGIN, 'unmanaged/other.php' ), array( self::NATIVE_PLUGIN ) );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $failed->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $failed->response );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $failed->no_update );
	}

	public function test_absent_offer_costs_no_authority_read_but_present_unauthorized_offer_is_removed(): void {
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
		self::assertArrayHasKey( 'unmanaged/other.php', $this->filter_offers( $registrar, array( 'unmanaged/other.php' ) )->response );
		self::assertSame( 0, $reads );

		$present = $this->filter_offers( $registrar, array( self::NATIVE_PLUGIN, 'unmanaged/other.php' ) );
		self::assertSame( 1, $reads );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $present->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $present->response );
	}

	/** @return array<string, array{0: ?string, 1: string}> */
	public static function provide_repository_failure_suppression_cases(): array {
		return array(
			'registered target'         => array( null, '' ),
			'quarantined nested target' => array( 'packages/example', 'subdirectory_not_supported' ),
		);
	}

	#[DataProvider( 'provide_repository_failure_suppression_cases' )]
	public function test_repository_failure_suppresses_core_tracked_release_offers( ?string $subdirectory, string $expected_failure ): void {
		$package   = $this->manual_plugin( subdirectory: $subdirectory );
		$reads     = 0;
		$registrar = $this->build_registrar(
			$this->stub_plugins(
				static function () use ( &$reads, $package ): array {
					if ( 0 < $reads++ ) {
						throw new \RuntimeException( 'read failed' );
					}

					return array( self::NATIVE_PLUGIN => $package );
				},
				null === $subdirectory ? $package : null
			),
			store: new RuntimeReleaseStore( array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) ),
			register: true
		);
		$filtered  = $this->filter_offers( $registrar, array( self::NATIVE_PLUGIN, 'unmanaged/other.php' ) );
		self::assertSame( $expected_failure, $registrar->failure_code( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $filtered->response );
	}

	public function test_previously_registered_target_becoming_nested_loses_its_offer_and_native_mutation_authority(): void {
		$registered    = $this->manual_plugin();
		$live          = $registered;
		[ $registrar ] = $this->native_plugin_registrar(
			$registered,
			static function () use ( &$live ): Package {
				return $live;
			}
		);
		$live          = $this->manual_plugin( subdirectory: 'packages/example' );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $this->filter_offers( $registrar, array( self::NATIVE_PLUGIN ) )->response );
		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
	}

	public function test_runtime_release_provider_default_target_accepts_the_named_contract_arguments(): void {
		$providers = $this->release_metadata_registry();
		$target    = RuntimeReleaseProvider::bridge( $providers )->create_native_target( 'gh', $providers->require_capability( 'gh', RepositoryReleaseSupport::class ), 'plugin', new RepositoryReference( 'owner/example', '123456789', false, null ), '/tmp/example/example.php', self::NATIVE_PLUGIN, 'stable', 'manual' );
		self::assertInstanceOf( RepositoryReleaseNativeTarget::class, $target );
		self::assertTrue( $target->register() );
	}

	public function test_facade_projects_native_diagnostics_and_refreshes_only_exact_release_revision(): void {
		$package   = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::AUTOMATIC );
		$plugins   = $this->stub_plugins();
		$themes    = $this->stub_themes( array( 'example-theme' => $package ), $package );
		$store     = new RuntimeReleaseStore( array( "theme\0example-theme" => new ManagedReleaseConfiguration( 'example-theme', 'style.css' ) ) );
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
		$registrar = $this->build_registrar(
			$plugins,
			$themes,
			$store,
			$this->release_metadata_registry(
				target_factory: static function ( mixed ...$options ) use ( $updater ): object {
					unset( $options );

					return $updater;
				}
			),
			register: true
		);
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
		$facade = $this->facade( $plugins, $themes, $store, $registrar, $lock, $this->release_metadata_registry() );
		$status = $facade->status( 'theme', 'example-theme' );

		self::assertSame( array( '123456789', '2.0.0', 'stable', true ), array( $status->provider_repository_id(), $status->latest_version(), $status->channel(), $status->update_available() ) );
		self::assertSame( 'refresh_unchecked', $facade->refresh( 'theme', 'example-theme', 1 )->code() );
		self::assertSame( array( array( 'theme', 'example-theme' ) ), $refreshes );
		self::assertInstanceOf( RepositoryReleaseNativeTarget::class, $registrar->target( 'theme', 'example-theme' ) );
		self::assertSame( 0, $updater->refreshes() );

		foreach ( array( null, 'yes', array( 'status' => 'succeeded' ), array( 'reason' => 'update_available' ) ) as $unanswered ) {
			$answer->value = $unanswered;
			self::assertSame( 'refresh_failed', $facade->refresh( 'theme', 'example-theme', 1 )->code() );
		}
		self::assertCount( 5, $refreshes );
		self::assertFalse( $facade->refresh( 'theme', 'example-theme', 2 )->successful() );
		self::assertSame( array( 5, 0, 0, array() ), array( count( $refreshes ), $updater->refreshes(), $lock->acquires, $lock->releases ) );
	}

	/** @return array<string, array{0: string, 1: string, 2: string, 3?: bool}> */
	public static function observed_check_outcomes(): array {
		return array(
			'disabled'      => array( 'skipped', 'policy_disabled', 'refresh_skipped_disabled' ),
			'forced off'    => array( 'skipped', 'policy_forced_off', 'refresh_skipped_forced_off' ),
			'not admitted'  => array( 'skipped', 'discovery_not_admitted', 'refresh_unchecked' ),
			'rejected'      => array( 'rejected', 'candidate_rejected', 'refresh_rejected' ),
			'failed'        => array( 'failed', 'release_list_failed', 'refresh_check_failed' ),
			'rate limited'  => array( 'failed', 'release_list_failed', 'refresh_rate_limited', true ),
			'inspect limit' => array( 'failed', 'candidate_inspection_failed', 'refresh_rate_limited', true ),
		);
	}

	#[DataProvider( 'observed_check_outcomes' )]
	public function test_refresh_never_reports_success_for_a_check_that_did_not_succeed( string $status, string $reason, string $code, bool $rate_limited = false ): void {
		[ $facade, $registrar ] = $this->native_plugin_facade();
		$this->stub_filter(
			'ran_wp_release_updater_refresh_target_v1',
			static function () use ( $registrar, $status, $reason, $rate_limited ): array {
				self::emit_observed_check( $registrar, $status, $reason, 'c', rate_limited: $rate_limited );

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
					self::emit_observed_check( $registrar, $updater->observed[0], $updater->observed[1], 'd' );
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
		$report = static fn ( string $status, string $reason, ?string $candidate = null, array $extra = array() ): array => array_replace(
			self::scoped_report( $status, $reason ),
			array(
				'policy'            => 'disabled',
				'relationship'      => null === $candidate ? null : 'newer',
				'candidate_version' => $candidate,
			),
			$extra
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
			'not an array'           => array( DeploymentPolicy::DISABLED, null, 'release_refreshed', '', false ),
			'unobserved claim'       => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'no_newer_candidate', null, array( 'unobserved' => true ) ), 'refresh_unchecked', 'check_not_observed', true ),
			'bad reason'             => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'Bad Reason' ), 'release_refreshed', '', false ),
			'unknown reason'         => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'something_new' ), 'refresh_unchecked', 'something_new', true ),
			'manual is not asked'    => array( DeploymentPolicy::MANUAL, $report( 'succeeded', 'newer_release_observed', '2.0.0' ), 'release_refreshed', '', false ),
			'automatic is not asked' => array( DeploymentPolicy::AUTOMATIC, $report( 'succeeded', 'newer_release_observed', '2.0.0' ), 'release_refreshed', '', false ),
		);
	}

	/** @param array<string, mixed>|null $report What the updater's read-only check filter answered. */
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
					self::emit_observed_check( $registrar, (string) $report['status'], (string) $report['reason'], 'e', is_string( $report['relationship'] ) ? $report['relationship'] : null, is_string( $report['candidate_version'] ) ? $report['candidate_version'] : null, $rate_limited );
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

	public function test_the_default_read_only_check_calls_the_updater_filter_once_a_minute_per_package(): void {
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
		self::assertCount( 4, $state['calls'] );
		self::assertSame( array(), $state['transients'] );
		self::assertSame( array( 'ran_wp_release_updater_check_releases_v1', null, 'plugin', self::NATIVE_PLUGIN ), $state['calls'][0] );

		foreach ( array(
			array( 'failed', 'release_list_failed', 'refresh_check_failed' ),
			array( 'skipped', 'discovery_not_admitted', 'refresh_unchecked' ),
			array( 'succeeded', 'no_newer_candidate', 'refresh_unchecked' ),
			array( 'skipped', 'policy_forced_off', 'refresh_skipped_forced_off' ),
		) as [ $status, $reason, $code ] ) {
			$state['answer'] = self::scoped_report( $status, $reason );
			$failed          = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
			$retry           = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
			self::assertSame( array( $code, $code ), array( $failed->code(), $retry->code() ) );
		}
		self::assertCount( 12, $state['calls'] );
		self::assertSame( array(), $state['transients'] );

		foreach ( array(
			array( 'succeeded', 'newer_release_observed', 'newer', '2.0.0', 'refresh_newer_while_off' ),
			array( 'succeeded', 'no_newer_candidate', null, null, 'refresh_current_while_off' ),
			array( 'rejected', 'candidate_rejected', null, null, 'refresh_rejected' ),
		) as $index => [ $status, $reason, $relationship, $candidate, $code ] ) {
			$state['transients'] = array();
			$state['answer']     = static function () use ( $registrar, $status, $reason, $relationship, $candidate ): array {
				self::emit_observed_check( $registrar, $status, $reason, 'e', $relationship, $candidate );

				return array_replace( self::scoped_report( $status, $reason ), array( 'candidate_version' => $candidate ) );
			};

			self::assertSame( $code, $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code() );
			$second = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
			self::assertCount( 13 + ( 2 * $index ), $state['calls'] );
			self::assertCount( 1, $state['transients'] );
			self::assertSame( array( 60, 'refresh_recent', 'cooldown_active' ), array( current( $state['transients'] ), $second->code(), $second->check_reason() ) );

			self::assertSame( $code, $facade->refresh_after_save( 'plugin', self::NATIVE_PLUGIN, 1 )->code() );
			$third = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
			self::assertCount( 14 + ( 2 * $index ), $state['calls'] );
			self::assertSame( array( 'refresh_recent', 'cooldown_active' ), array( $third->code(), $third->check_reason() ) );
		}
	}

	public function test_the_default_check_releases_asks_the_updater_to_refresh_only_its_target(): void {
		[ $facade, $registrar ]                 = $this->native_plugin_facade();
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'      => array(),
			'transients' => array(),
			'answer'     => self::observed_refresh( $registrar ),
		);
		self::assertSame( 'release_refreshed', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code() );
		self::assertSame( array( array( 'ran_wp_release_updater_refresh_target_v1', null, 'plugin', self::NATIVE_PLUGIN ) ), $GLOBALS['ran_booster_read_only_check']['calls'] );

		$GLOBALS['ran_booster_read_only_check']['answer'] = null;
		self::assertSame( 'refresh_failed', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code() );
		self::assertCount( 2, $GLOBALS['ran_booster_read_only_check']['calls'] );
	}

	public function test_check_releases_fails_closed_on_a_malformed_refresh_report(): void {
		[ $facade ] = $this->native_plugin_facade();
		$answer     = (object) array( 'value' => null );
		$this->stub_filter( 'ran_wp_release_updater_refresh_target_v1', static fn (): mixed => $answer->value );
		$reports = array(
			'empty reason'        => array_replace( self::scoped_report( 'failed' ), array( 'reason' => '' ) ),
			'empty success'       => array_replace( self::scoped_report(), array( 'reason' => '' ) ),
			'non-identifier'      => self::scoped_report( 'failed', 'Bad Reason' ),
			'unknown status'      => self::scoped_report( 'bogus', 'bogus' ),
			'missing offered'     => array_diff_key( self::scoped_report(), array( 'offered' => true ) ),
			'non-boolean offered' => array_replace( self::scoped_report(), array( 'offered' => 'yes' ) ),
		);

		self::assertSame( array(), $this->captured_log_lines() );
		foreach ( $reports as $case => $report ) {
			$answer->value = $report;
			self::assertSame( 'refresh_failed', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code(), $case );
		}
		self::assertSame( array_fill( 0, count( $reports ), '[ran-booster] scoped release refresh unanswered {"event":"release_refresh_unanswered"}' ), $this->captured_log_lines() );
	}

	public function test_a_refused_read_only_answer_never_vouches_for_the_refresh(): void {
		[ $facade, $registrar ] = $this->native_plugin_facade( DeploymentPolicy::DISABLED );
		$this->stub_filter( 'ran_wp_release_updater_refresh_target_v1', static fn (): array => self::scoped_report( 'succeeded', 'no_newer_candidate' ) );
		$this->stub_filter( 'ran_wp_release_updater_check_releases_v1', static fn (): array => array_replace( ( self::observed_refresh( $registrar ) )(), array( 'offered' => true ) ) );
		$result = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
		self::assertSame( array( 'refresh_unchecked', 'check_not_observed' ), array( $result->code(), $result->check_reason() ) );
	}

	public function test_the_vendored_updater_still_registers_the_read_only_check_this_adoption_consumes(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a vendored local source file, not a remote URL.
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/WordPress/NativePackageUpdater.php' );
		self::assertIsString( $source );

		foreach ( array( "add_filter( 'ran_wp_release_updater_check_releases_v1'", "add_filter( 'ran_wp_release_updater_refresh_target_v1'", '$report[\'offered\']', "'status'", "'reason'", "'policy'", "'relationship'", "'installed_version'", "'candidate_version'", "'candidate_validation_code'", "'offered_version'", "'newer_release_observed'", "'runtime_busy'", "'policy_forced_off'", "'runtime_liveness_lost'" ) as $needle ) {
			self::assertStringContainsString( $needle, $source );
		}
		if ( 1 !== preg_match( '/public function refresh\(\): bool \{.*?\n\t\}/s', $source, $refresh ) ) {
			self::fail( 'The vendored updater no longer declares refresh().' );
		}
		self::assertSame( 1, substr_count( $refresh[0], 'evict_for_refresh(' ) );
		self::assertSame( 0, substr_count( $source, 'delete_site_transient(' ) );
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
					"plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ),
					"theme\0example-theme"           => new ManagedReleaseConfiguration( 'example-theme', 'style.css' ),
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

		return array( $this->facade( $this->stub_plugins( single: $package ), $this->stub_themes(), $store, $registrar, new RuntimeUpdaterLock(), $this->release_metadata_registry() ), $registrar, $target );
	}

	/** @param array<string, string> $extra */
	private function assert_native_fenced( ManagedReleaseTargetRegistrar $registrar, array $extra = self::NATIVE_EXTRA ): void {
		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), $extra ) );
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, $extra ) );
	}

	/**
	 * @param list<string> $response
	 * @param list<string> $no_update
	 */
	private function filter_offers( ManagedReleaseTargetRegistrar $registrar, array $response, array $no_update = array(), string $type = 'plugin' ): \stdClass {
		$map    = static fn ( array $keys ): array => array_combine( $keys, array_map( static fn (): \stdClass => new \stdClass(), $keys ) );
		$offers = (object) ( array() === $no_update ? array( 'response' => $map( $response ) ) : array(
			'response'  => $map( $response ),
			'no_update' => $map( $no_update ),
		) );

		return 'plugin' === $type ? $registrar->suppress_unauthorized_plugin_offers( $offers ) : $registrar->suppress_unauthorized_theme_offers( $offers );
	}

	/** @return array<string, mixed> */
	private static function scoped_report( string $status = 'succeeded', string $reason = 'update_available' ): array {
		return array(
			'status'                    => $status,
			'reason'                    => $reason,
			'policy'                    => 'manual',
			'relationship'              => null,
			'installed_version'         => '1.0.0',
			'candidate_version'         => null,
			'offered_version'           => null,
			'candidate_validation_code' => null,
			'offered'                   => false,
		);
	}

	private static function emit_observed_check( ManagedReleaseTargetRegistrar $registrar, string $status, string $reason, string $check_char = 'f', ?string $relationship = null, ?string $candidate_version = null, bool $rate_limited = false ): void {
		self::record_native_check(
			$registrar,
			str_repeat( $check_char, 32 ),
			array(
				'status'            => $status,
				'reason'            => $reason,
				'relationship'      => $relationship,
				'candidate_version' => $candidate_version,
				'fault'             => $rate_limited ? array(
					'reason'      => 'rate_limited',
					'retry_after' => null,
					'http_status' => 429,
				) : null,
			)
		);
	}

	/** @return \Closure(): array<string, mixed> */
	private static function observed_refresh( ManagedReleaseTargetRegistrar $registrar, string $status = 'succeeded', string $reason = 'no_newer_candidate' ): \Closure {
		return static function () use ( $registrar, $status, $reason ): array {
			self::emit_observed_check( $registrar, $status, $reason );

			return self::scoped_report( $status, $reason );
		};
	}
}
