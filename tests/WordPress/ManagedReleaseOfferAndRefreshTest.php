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

	private const THEME_EXTRA = array(
		'theme'  => 'example-theme',
		'action' => 'update',
		'type'   => 'theme',
	);

	public function test_stale_managed_offers_fail_closed_when_target_registration_fails(): void {
		$registrar = $this->dual_package_registrar(
			$this->release_metadata_registry(
				target_factory: static function (): never {
					throw new \RuntimeException( 'target rejected' );
				}
			)
		);
		$incoming  = new \WP_Error( 'download_failed', 'Download already failed.' );
		self::assertSame(
			$incoming,
			$registrar->authorize_native_download( $incoming, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);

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
				'returned_to_branch' => $this->native_plugin_registrar(
					$this->manual_plugin(),
					$this->manual_plugin( PackageSource::BRANCH )
				)[0],
				'row_disappeared'    => $this->native_plugin_registrar(
					$this->manual_plugin(),
					static function (): Package {
						throw new PluginNotFound();
					}
				)[0],
				'read_uncertain'     => $this->build_registrar(
					$this->plugin_repository( single: new \RuntimeException( 'read failed' ) ),
					register: true
				),
				default              => throw new \InvalidArgumentException( $scenario ),
			};
		}

		$this->assert_native_fenced( $registrar );
	}

	public function test_branch_managed_target_never_enters_native_release_mutation_fence(): void {
		[ $registrar, $lock ] = $this->native_plugin_registrar( $this->manual_plugin( PackageSource::BRANCH ) );
		$incoming             = '/tmp/branch-artifact.zip';

		self::assertSame(
			$incoming,
			$registrar->authorize_native_download( $incoming, $incoming, new \stdClass(), self::NATIVE_EXTRA )
		);
		self::assertSame( $incoming, $registrar->fence_native_mutation( $incoming, self::NATIVE_EXTRA ) );
		self::assertSame( 0, $lock->acquires );
		self::assertSame( array(), $lock->releases );
	}

	public function test_unmanaged_plugin_and_theme_offers_remain_word_press_owned(): void {
		$registrar = $this->build_registrar(
			$this->plugin_repository( single: new PluginNotFound() ),
			$this->theme_repository( single: new ThemeNotFound() ),
			register: true
		);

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
		$break   = static function ( RuntimeUpdaterFacade $facade ) use ( $throws ): void {
			if ( $throws ) {
				$facade->fail_diagnostics();
			} else {
				$facade->replace_diagnostics( array( 'state' => 'inactive' ) );
			}
		};

		[ $registrar, , $facade ] = $this->native_plugin_registrar( $package );
		$break( $facade );
		$this->assert_native_authority_error(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);

		[ $registrar, , $facade ] = $this->native_plugin_registrar( $package );
		self::assertFalse(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
		$break( $facade );
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
	}

	public function test_selected_target_with_unavailable_release_state_still_owns_its_offer(): void {
		[ $registrar, , $facade ] = $this->native_plugin_registrar( $this->manual_plugin() );
		$facade->replace_diagnostics( array( 'state' => 'unavailable' ) );

		self::assertFalse(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
	}

	public function test_persisted_managed_offer_requires_an_active_exact_native_target(): void {
		[ $registrar, , $target ] = $this->native_plugin_registrar( $this->manual_plugin() );
		$active                   = self::offers( array( self::NATIVE_PLUGIN ), array( self::NATIVE_PLUGIN ) );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( $active )->response );

		$target->replace_diagnostics( array( 'state' => 'inactive' ) );
		$filtered = $registrar->suppress_unauthorized_plugin_offers(
			self::offers( array( self::NATIVE_PLUGIN ), array( self::NATIVE_PLUGIN ) )
		);
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $filtered->no_update );

		$target->fail_diagnostics();
		$throwing = self::offers( array( self::NATIVE_PLUGIN ) );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( $throwing )->response );
	}

	public function test_persisted_plugin_and_theme_offers_are_suppressed_without_native_capability(): void {
		$registrar = $this->dual_package_registrar( $this->metadata_only_registry() );
		self::assertArrayNotHasKey(
			self::NATIVE_PLUGIN,
			$registrar->suppress_unauthorized_plugin_offers( self::offers( array( self::NATIVE_PLUGIN ) ) )->response
		);
		self::assertArrayNotHasKey(
			'example-theme',
			$registrar->suppress_unauthorized_theme_offers( self::offers( array( 'example-theme' ) ) )->response
		);
	}

	public function test_persisted_managed_offers_fail_closed_after_source_change_or_repository_failure(): void {
		$branch   = $this->manual_plugin( PackageSource::BRANCH );
		$filtered = $this->build_registrar( $this->plugin_repository( array( self::NATIVE_PLUGIN => $branch ) ) )
			->suppress_unauthorized_plugin_offers(
				self::offers( array( self::NATIVE_PLUGIN, 'unmanaged/other.php' ), array( self::NATIVE_PLUGIN ) )
			);
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $filtered->response );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $filtered->no_update );

		$filtered = $this->build_registrar( $this->plugin_repository( new \RuntimeException( 'read failed' ) ) )
			->suppress_unauthorized_plugin_offers(
				self::offers( array( self::NATIVE_PLUGIN, 'unmanaged/other.php' ), array( self::NATIVE_PLUGIN ) )
			);
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $filtered->response );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $filtered->no_update );
	}

	public function test_absent_offer_costs_no_authority_read_but_present_unauthorized_offer_is_removed(): void {
		$package = $this->manual_plugin();
		$reads   = 0;
		// No managed release configuration, so the package has no authority and its offer is unauthorized.
		$registrar = $this->build_registrar(
			$this->plugin_repository(
				array( self::NATIVE_PLUGIN => $package ),
				static function () use ( &$reads, $package ): Package {
					++$reads;

					return $package;
				}
			)
		);

		$absent = $registrar->suppress_unauthorized_plugin_offers( self::offers( array( 'unmanaged/other.php' ) ) );
		self::assertSame( 0, $reads );
		self::assertArrayHasKey( 'unmanaged/other.php', $absent->response );

		$present = $registrar->suppress_unauthorized_plugin_offers(
			self::offers( array( self::NATIVE_PLUGIN, 'unmanaged/other.php' ) )
		);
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
	public function test_repository_failure_suppresses_core_tracked_release_offers(
		?string $subdirectory,
		string $expected_failure
	): void {
		$package   = $this->manual_plugin( subdirectory: $subdirectory );
		$reads     = 0;
		$registrar = $this->build_registrar(
			$this->plugin_repository(
				static function () use ( &$reads, $package ): array {
					if ( 0 < $reads++ ) {
						throw new \RuntimeException( 'read failed' );
					}

					return array( self::NATIVE_PLUGIN => $package );
				},
				null === $subdirectory ? $package : null
			),
			store: new RuntimeReleaseStore(
				array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
			),
			register: true
		);

		$filtered = $registrar->suppress_unauthorized_plugin_offers(
			self::offers( array( self::NATIVE_PLUGIN, 'unmanaged/other.php' ) )
		);

		self::assertSame( $expected_failure, $registrar->failure_code( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( 'unmanaged/other.php', $filtered->response );
	}

	public function test_previously_registered_target_becoming_nested_loses_its_offer_and_native_mutation_authority(): void {
		$registered    = $this->manual_plugin();
		$nested        = $this->manual_plugin( subdirectory: 'packages/example' );
		$live          = $registered;
		[ $registrar ] = $this->native_plugin_registrar(
			$registered,
			static function () use ( &$live ): Package {
				return $live;
			}
		);
		$live          = $nested;

		self::assertArrayNotHasKey(
			self::NATIVE_PLUGIN,
			$registrar->suppress_unauthorized_plugin_offers( self::offers( array( self::NATIVE_PLUGIN ) ) )->response
		);
		$this->assert_native_authority_error(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
	}

	public function test_runtime_release_provider_default_target_accepts_the_named_contract_arguments(): void {
		$providers = $this->release_metadata_registry();
		$provider  = $providers->require_capability( 'gh', RepositoryReleaseSupport::class );
		$target    = RuntimeReleaseProvider::bridge( $providers )->create_native_target(
			'gh',
			$provider,
			'plugin',
			new RepositoryReference( 'owner/example', '123456789', false, null ),
			'/tmp/example/example.php',
			self::NATIVE_PLUGIN,
			'stable',
			'manual'
		);

		self::assertInstanceOf( RepositoryReleaseNativeTarget::class, $target );
		self::assertTrue( $target->register() );
	}

	public function test_facade_projects_native_diagnostics_and_refreshes_only_exact_release_revision(): void {
		$package       = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::AUTOMATIC );
		$plugins       = $this->plugin_repository();
		$themes        = $this->theme_repository( array( 'example-theme' => $package ), $package );
		$store         = new RuntimeReleaseStore(
			array( "theme\0example-theme" => new ManagedReleaseConfiguration( 'example-theme', 'style.css' ) )
		);
		$updater       = new RuntimeUpdaterFacade(
			diagnostics: array(
				'state'                => 'ready',
				'code'                 => 'release_available',
				'offered_version'      => '2.0.0',
				'last_check'           => 1_700_000_000,
				'installed_version'    => '1.0.0',
				'version_relationship' => 'newer',
			)
		);
		$registrar     = $this->build_registrar(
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
		$refreshes     = array();
		$answer        = new \stdClass();
		$answer->value = self::scoped_report();
		$lock          = new RuntimeUpdaterLock();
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

		self::assertSame( '123456789', $status->provider_repository_id() );
		self::assertSame( '2.0.0', $status->latest_version() );
		self::assertSame( 'stable', $status->channel() );
		self::assertTrue( $status->update_available() );
		// This fixture's updater emits no observation, so even its success report is not a completed check.
		self::assertSame( 'refresh_unchecked', $facade->refresh( 'theme', 'example-theme', 1 )->code() );
		self::assertSame( array( array( 'theme', 'example-theme' ) ), $refreshes );
		self::assertInstanceOf( RepositoryReleaseNativeTarget::class, $registrar->target( 'theme', 'example-theme' ) );
		// The scoped filter resets only its own target, so the whole-type target refresh never runs.
		self::assertSame( 0, $updater->refreshes() );
		// An updater that does not answer, or answers without a report, fails with no type-wide fallback.
		foreach ( array( null, 'yes', array( 'status' => 'succeeded' ), array( 'reason' => 'update_available' ) ) as $unanswered ) {
			$answer->value = $unanswered;
			self::assertSame( 'refresh_failed', $facade->refresh( 'theme', 'example-theme', 1 )->code() );
		}
		self::assertCount( 5, $refreshes );
		self::assertFalse( $facade->refresh( 'theme', 'example-theme', 2 )->successful() );
		self::assertCount( 5, $refreshes );
		self::assertSame( 0, $updater->refreshes() );
		self::assertSame( 0, $lock->acquires );
		self::assertSame( array(), $lock->releases );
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
	public function test_refresh_never_reports_success_for_a_check_that_did_not_succeed(
		string $status,
		string $reason,
		string $code,
		bool $rate_limited = false
	): void {
		// No Activity store: the outcome must not depend on Activity recording.
		[ $facade, $registrar ] = $this->native_plugin_facade();
		$this->stub_filter(
			'ran_wp_release_updater_refresh_target_v1',
			static function () use ( $registrar, $status, $reason, $rate_limited ): array {
				self::emit_observed_check( $registrar, $status, $reason, 'c', rate_limited: $rate_limited );

				return self::scoped_report( $status, $reason );
			}
		);

		$result = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );

		self::assertFalse( $result->successful() );
		self::assertSame( $code, $result->code() );
		self::assertSame( $rate_limited ? 'rate_limited' : $reason, $result->check_reason() );
	}

	public function test_a_refresh_that_observes_no_check_does_not_reuse_the_previous_outcome(): void {
		[ $facade, $registrar ] = $this->native_plugin_facade();
		$updater                = new \stdClass();
		$updater->observed      = array( 'skipped', 'policy_disabled' );
		$updater->report        = self::scoped_report( 'skipped', 'policy_disabled' );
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

		// A success the updater observed completes the check.
		foreach ( array( 'update_available', 'no_newer_candidate', 'no_candidates' ) as $success ) {
			$updater->observed = array( 'succeeded', $success );
			$updater->report   = self::scoped_report( 'succeeded', $success );
			self::assertSame( 'release_refreshed', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code(), $success );
		}

		// An unobserved, mismatched or unknown success never reads as a completed check, and the previous outcome is not reused.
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

		// A busy runtime emits no observation; its report is the answer.
		$updater->observed = null;
		$updater->report   = self::scoped_report( 'failed', 'runtime_busy' );
		$busy              = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
		self::assertSame( array( 'refresh_check_failed', 'runtime_busy' ), array( $busy->code(), $busy->check_reason() ) );

		// A runtime displaced after observing a success reports the loss, which wins.
		$updater->observed = array( 'succeeded', 'no_newer_candidate' );
		$updater->report   = self::scoped_report( 'failed', 'runtime_liveness_lost' );
		$lost              = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
		self::assertSame( array( 'refresh_check_failed', 'runtime_liveness_lost' ), array( $lost->code(), $lost->check_reason() ) );
	}

	/** @return array<string, array{0: DeploymentPolicy, 1: ?array<string, mixed>, 2: string, 3: string, 4: bool, 5?: bool}> */
	public static function read_only_check_answers(): array {
		$report = static fn ( string $status, string $reason, ?string $candidate = null ): array => array(
			'status'                    => $status,
			'reason'                    => $reason,
			'policy'                    => 'disabled',
			'relationship'              => null === $candidate ? null : 'newer',
			'installed_version'         => '1.0.0',
			'candidate_version'         => $candidate,
			'candidate_validation_code' => null,
			'offered'                   => false,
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
			'offer claimed'          => array( DeploymentPolicy::DISABLED, array_replace( $report( 'succeeded', 'newer_release_observed', '2.0.0' ), array( 'offered' => true ) ), 'release_refreshed', '', false ),
			'not an array'           => array( DeploymentPolicy::DISABLED, null, 'release_refreshed', '', false ),
			'unobserved claim'       => array( DeploymentPolicy::DISABLED, array_replace( $report( 'succeeded', 'no_newer_candidate' ), array( 'unobserved' => true ) ), 'refresh_unchecked', 'check_not_observed', true ),
			'bad reason'             => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'Bad Reason' ), 'release_refreshed', '', false ),
			'unknown reason'         => array( DeploymentPolicy::DISABLED, $report( 'succeeded', 'something_new' ), 'refresh_unchecked', 'something_new', true ),
			'manual is not asked'    => array( DeploymentPolicy::MANUAL, $report( 'succeeded', 'newer_release_observed', '2.0.0' ), 'release_refreshed', '', false ),
			'automatic is not asked' => array( DeploymentPolicy::AUTOMATIC, $report( 'succeeded', 'newer_release_observed', '2.0.0' ), 'release_refreshed', '', false ),
		);
	}

	/** @param array<string, mixed>|null $report What the updater's read-only check filter answered. */
	#[DataProvider( 'read_only_check_answers' )]
	public function test_check_releases_asks_the_read_only_check_only_while_updates_are_off(
		DeploymentPolicy $policy,
		?array $report,
		string $code,
		string $check_reason,
		bool $answered,
		bool $rate_limited = false
	): void {
		$connection                                  = new ActivityConnection();
		$activity                                    = new ActivityStore( $connection );
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$GLOBALS['ran_booster_activity_options']     = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		[ $facade, $registrar, $target ]             = $this->native_plugin_facade( $policy, $activity );
		$asked                                       = 0;
		$native                                      = 0;
		$this->seed_update_transient( 'plugin', self::NATIVE_PLUGIN );
		$this->stub_filter(
			'ran_wp_release_updater_refresh_target_v1',
			static function () use ( &$native, $registrar ): array {
				++$native;
				// The scoped refresh emits its own observation, as a native check does.
				return ( self::observed_refresh( $registrar ) )();
			}
		);
		$this->stub_filter(
			'ran_wp_release_updater_check_releases_v1',
			static function () use ( &$asked, $registrar, $report, $rate_limited ): ?array {
				++$asked;
				// The updater emits the same observation actions as a native check.
				if (
					null !== $report
					&& ! isset( $report['unobserved'] )
					&& ! in_array( $report['reason'], array( 'policy_forced_off', 'runtime_busy', 'Bad Reason', 'something_new' ), true )
				) {
					self::emit_observed_check(
						$registrar,
						(string) $report['status'],
						(string) $report['reason'],
						'e',
						is_string( $report['relationship'] ) ? $report['relationship'] : null,
						is_string( $report['candidate_version'] ) ? $report['candidate_version'] : null,
						$rate_limited
					);
				}

				return $report;
			}
		);

		$result = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );

		self::assertSame( $code, $result->code() );
		self::assertSame( $check_reason, $result->check_reason() );
		self::assertSame( DeploymentPolicy::DISABLED === $policy ? 1 : 0, $asked );
		// An answered check never also runs the scoped refresh, so Activity records it once.
		self::assertSame( $answered ? 0 : 1, $native );
		// Check releases never refreshes the whole target, whose refresh clears WordPress's cached
		// update check, nor uses the facade's own cache invalidation on any path.
		self::assertSame( 0, $target->refreshes() );
		$this->assert_recheck_not_requested( 'plugin', self::NATIVE_PLUGIN );
		if ( 'release_refreshed' === $code ) {
			// Nothing answered, or updates are on: the scoped refresh, never an up-to-date claim.
			self::assertTrue( $result->successful() );
			return;
		}
		self::assertFalse( $result->successful(), 'A check made while updates are off is never a success.' );
		self::assertSame( 'refresh_newer_while_off' === $code ? '2.0.0' : '', $result->detail() );
		if ( 'newer_release_observed' !== $check_reason ) {
			return;
		}
		$completions = array_values( array_filter( $connection->prepared, static fn ( array $query ): bool => str_starts_with( $query['sql'], 'UPDATE' ) ) );
		self::assertCount( 1, $completions );
		self::assertSame( 'succeeded', $completions[0]['args'][0] );
		self::assertSame( 'newer_release_observed', $completions[0]['args'][1] );
		self::assertSame( 'established', $completions[0]['args'][5] );
		// The Activity facts feed the past-observation row, which is never an offer.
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
		$report                                 = array(
			'status'            => 'succeeded',
			'reason'            => 'no_newer_candidate',
			'offered'           => false,
			'candidate_version' => null,
		);
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'      => array(),
			'transients' => array(),
			'answer'     => null,
		);
		[ $facade, $registrar ]                 = $this->native_plugin_facade( DeploymentPolicy::DISABLED );
		$this->stub_filter( 'ran_wp_release_updater_refresh_target_v1', static fn (): array => ( self::observed_refresh( $registrar ) )() );
		$state = &$GLOBALS['ran_booster_read_only_check'];

		// An updater that does not answer, or answers with something that is not a report, is not
		// throttled, and falls back to the scoped refresh.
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

		// A failed, unadmitted, unobserved or forced-off check starts no cooldown, so each retry reaches the updater again.
		foreach ( array(
			array( 'failed', 'release_list_failed', 'refresh_check_failed' ),
			array( 'skipped', 'discovery_not_admitted', 'refresh_unchecked' ),
			array( 'succeeded', 'no_newer_candidate', 'refresh_unchecked' ),
			array( 'skipped', 'policy_forced_off', 'refresh_skipped_forced_off' ),
		) as [ $status, $reason, $code ] ) {
			$state['answer'] = array_replace(
				$report,
				array(
					'status' => $status,
					'reason' => $reason,
				)
			);
			$failed          = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
			$retry           = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
			self::assertSame( $code, $failed->code() );
			self::assertSame( $code, $retry->code() );
		}
		self::assertCount( 12, $state['calls'] );
		self::assertSame( array(), $state['transients'] );

		// Each completed check, observed as the updater observes it, starts the cooldown.
		foreach ( array(
			array( 'succeeded', 'newer_release_observed', 'newer', '2.0.0', 'refresh_newer_while_off' ),
			array( 'succeeded', 'no_newer_candidate', null, null, 'refresh_current_while_off' ),
			array( 'rejected', 'candidate_rejected', null, null, 'refresh_rejected' ),
		) as $index => [ $status, $reason, $relationship, $candidate, $code ] ) {
			$state['transients'] = array();
			$state['answer']     = static function () use ( $registrar, $report, $status, $reason, $relationship, $candidate ): array {
				self::emit_observed_check( $registrar, $status, $reason, 'e', $relationship, $candidate );

				return array_replace(
					$report,
					array(
						'status'            => $status,
						'reason'            => $reason,
						'candidate_version' => $candidate,
					)
				);
			};

			$first  = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
			$second = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );

			self::assertSame( $code, $first->code() );
			self::assertCount( 13 + ( 2 * $index ), $state['calls'], 'The second click inside the minute never reaches the updater.' );
			self::assertCount( 1, $state['transients'] );
			self::assertSame( 60, current( $state['transients'] ) );
			self::assertSame( 'refresh_recent', $second->code() );
			self::assertSame( 'cooldown_active', $second->check_reason() );

			// A non-skipped settings save bypasses the standalone cooldown to verify its saved inputs, then keeps the standalone cooldown active.
			$after_save  = $facade->refresh_after_save( 'plugin', self::NATIVE_PLUGIN, 1 );
			$third_click = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );

			self::assertSame( $code, $after_save->code() );
			self::assertCount( 14 + ( 2 * $index ), $state['calls'], 'A post-save refresh must bypass the updates-off cooldown and reach the updater.' );
			self::assertSame( 'refresh_recent', $third_click->code() );
			self::assertSame( 'cooldown_active', $third_click->check_reason() );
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

		// An older or absent updater leaves the filter unanswered: a failure, never a whole-type check.
		$GLOBALS['ran_booster_read_only_check']['answer'] = null;
		self::assertSame( 'refresh_failed', $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 )->code() );
		self::assertCount( 2, $GLOBALS['ran_booster_read_only_check']['calls'] );
	}

	public function test_check_releases_fails_closed_on_a_malformed_refresh_report(): void {
		[ $facade ] = $this->native_plugin_facade();
		$answer     = new \stdClass();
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
		// Each refusal writes one line holding only its code.
		self::assertSame(
			array_fill( 0, count( $reports ), '[ran-booster] scoped release refresh unanswered {"event":"release_refresh_unanswered"}' ),
			$this->captured_log_lines()
		);
	}

	public function test_a_refused_read_only_answer_never_vouches_for_the_refresh(): void {
		[ $facade, $registrar ] = $this->native_plugin_facade( DeploymentPolicy::DISABLED );
		// The scoped refresh claims the same success but emits no observation of its own.
		$this->stub_filter( 'ran_wp_release_updater_refresh_target_v1', static fn (): array => self::scoped_report( 'succeeded', 'no_newer_candidate' ) );
		// The read-only check is observed, but its answer claims an offer, so it is refused.
		$this->stub_filter( 'ran_wp_release_updater_check_releases_v1', static fn (): array => array_replace( ( self::observed_refresh( $registrar ) )(), array( 'offered' => true ) ) );

		$result = $facade->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );

		self::assertSame( array( 'refresh_unchecked', 'check_not_observed' ), array( $result->code(), $result->check_reason() ) );
	}

	public function test_the_vendored_updater_still_registers_the_read_only_check_this_adoption_consumes(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a vendored local source file, not a remote URL.
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/WordPress/NativePackageUpdater.php' );
		self::assertIsString( $source );

		self::assertStringContainsString( "add_filter( 'ran_wp_release_updater_check_releases_v1'", $source );
		foreach ( array( 'status', 'reason', 'policy', 'relationship', 'installed_version', 'candidate_version', 'candidate_validation_code' ) as $key ) {
			self::assertStringContainsString( "'$key'", $source );
		}
		self::assertStringContainsString( '$report[\'offered\']', $source );
		foreach ( array( 'newer_release_observed', 'runtime_busy', 'policy_forced_off', 'runtime_liveness_lost' ) as $reason ) {
			self::assertStringContainsString( "'$reason'", $source );
		}
		// Check releases on an enabled target uses the scoped refresh (#1267).
		self::assertStringContainsString( "add_filter( 'ran_wp_release_updater_refresh_target_v1'", $source );
		self::assertStringContainsString( "'offered_version'", $source );
		// Target refresh evicts only this target's cached offer without deleting the shared site transient.
		if ( 1 !== preg_match( '/public function refresh\(\): bool \{.*?\n\t\}/s', $source, $refresh ) ) {
			self::fail( 'The vendored updater no longer declares refresh().' );
		}
		self::assertSame( 1, substr_count( $refresh[0], 'evict_for_refresh(' ) );
		self::assertSame( 0, substr_count( $source, 'delete_site_transient(' ) );
	}

	private function manual_plugin( PackageSource $source = PackageSource::RELEASE_ASSET, ?string $subdirectory = null ): Package {
		return $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: $source, subdirectory: $subdirectory );
	}

	/**
	 * @param array<string, Package>|callable(): array<string, Package>|\Throwable $all
	 * @param Package|callable(): Package|\Throwable|null                          $single
	 */
	private function plugin_repository( array|callable|\Throwable $all = array(), Package|callable|\Throwable|null $single = null ): PluginRepository {
		$plugins = $this->createStub( PluginRepository::class );
		self::bind_stub( $plugins, 'all_deployment_plugins', $all );
		if ( null !== $single ) {
			self::bind_stub( $plugins, 'booster_plugin_from_file', $single );
		}

		return $plugins;
	}

	/**
	 * @param array<string, Package>|callable(): array<string, Package>|\Throwable $all
	 * @param Package|callable(): Package|\Throwable|null                          $single
	 */
	private function theme_repository( array|callable|\Throwable $all = array(), Package|callable|\Throwable|null $single = null ): ThemeRepository {
		$themes = $this->createStub( ThemeRepository::class );
		self::bind_stub( $themes, 'all_deployment_themes', $all );
		if ( null !== $single ) {
			self::bind_stub( $themes, 'booster_theme_from_stylesheet', $single );
		}

		return $themes;
	}

	private static function bind_stub( \PHPUnit\Framework\MockObject\Stub $stub, string $method, mixed $behavior ): void {
		if ( $behavior instanceof \Throwable ) {
			$stub->method( $method )->willThrowException( $behavior );
		} elseif ( is_callable( $behavior ) ) {
			$stub->method( $method )->willReturnCallback( $behavior );
		} else {
			$stub->method( $method )->willReturn( $behavior );
		}
	}

	private function build_registrar(
		?PluginRepository $plugins = null,
		?ThemeRepository $themes = null,
		?RuntimeReleaseStore $store = null,
		?ProviderRegistry $providers = null,
		bool $register = false
	): ManagedReleaseTargetRegistrar {
		$registrar = $this->registrar(
			$plugins ?? $this->plugin_repository(),
			$themes ?? $this->theme_repository(),
			$store ?? new RuntimeReleaseStore(),
			new RuntimeUpdaterLock(),
			$providers ?? $this->release_metadata_registry()
		);
		if ( $register ) {
			$registrar->register();
		}

		return $registrar;
	}

	private function dual_package_registrar( ProviderRegistry $providers ): ManagedReleaseTargetRegistrar {
		$plugin = $this->manual_plugin();
		$theme  = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );

		return $this->build_registrar(
			$this->plugin_repository( array( self::NATIVE_PLUGIN => $plugin ), $plugin ),
			$this->theme_repository( array( 'example-theme' => $theme ), $theme ),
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
	private function native_plugin_facade(
		DeploymentPolicy $policy = DeploymentPolicy::MANUAL,
		?ActivityStore $activity = null
	): array {
		$package                          = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', $policy );
		[ $registrar, , $target, $store ] = $this->native_plugin_registrar( $package, activity: $activity );
		$facade                           = $this->facade(
			$this->plugin_repository( single: $package ),
			$this->theme_repository(),
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);

		return array( $facade, $registrar, $target );
	}

	/** @param array<string, string> $extra */
	private function assert_native_fenced( ManagedReleaseTargetRegistrar $registrar, array $extra = self::NATIVE_EXTRA ): void {
		$this->assert_native_authority_error(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), $extra )
		);
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, $extra ) );
	}

	/**
	 * @param list<string> $response
	 * @param list<string> $no_update
	 */
	private static function offers( array $response, array $no_update = array() ): \stdClass {
		$map    = static fn ( array $keys ): array => array_combine(
			$keys,
			array_map( static fn (): \stdClass => new \stdClass(), $keys )
		);
		$offers = array( 'response' => $map( $response ) );
		if ( array() !== $no_update ) {
			$offers['no_update'] = $map( $no_update );
		}

		return (object) $offers;
	}

	/** @return array<string, mixed> A scoped refresh report as the updater's refresh_target_v1 filter answers. */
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

	private static function emit_observed_check(
		ManagedReleaseTargetRegistrar $registrar,
		string $status,
		string $reason,
		string $check_char = 'f',
		?string $relationship = null,
		?string $candidate_version = null,
		bool $rate_limited = false
	): void {
		$check_id = str_repeat( $check_char, 32 );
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
				'status'                    => $status,
				'reason'                    => $reason,
				'relationship'              => $relationship,
				'installed_version'         => '1.0.0',
				'candidate_version'         => $candidate_version,
				'offered_version'           => null,
				'candidate_validation_code' => null,
				'rejections'                => array(),
				'fault'                     => $rate_limited ? array(
					'reason'      => 'rate_limited',
					'retry_after' => null,
					'http_status' => 429,
				) : null,
			)
		);
	}

	/**
	 * A scoped refresh as the updater runs it: it emits its check observation, then answers its report.
	 *
	 * @return \Closure(): array<string, mixed>
	 */
	private static function observed_refresh(
		ManagedReleaseTargetRegistrar $registrar,
		string $status = 'succeeded',
		string $reason = 'no_newer_candidate'
	): \Closure {
		return static function () use ( $registrar, $status, $reason ): array {
			self::emit_observed_check( $registrar, $status, $reason );

			return self::scoped_report( $status, $reason );
		};
	}
}
