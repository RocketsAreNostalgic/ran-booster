<?php
/**
 * Runtime integration tests for return-to-branch/switch POST registration skips, preflight/mutation rechecks, manual policy locks, and maintenance guards.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\Deployment\DeploymentPolicy;
use RAN\Package;
use RAN\PackageSource;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

final class ManagedReleaseMutationBoundaryTest extends ManagedReleaseRuntimeTestCase {

	/** @param array<string, string> $post */
	#[TestWith( array( 'POST', array( 'action' => 'ran_booster_release_return_to_branch' ), false ), 'return POST skips registration' )]
	#[TestWith( array( 'GET', array( 'action' => 'ran_booster_release_return_to_branch' ), true ), 'return GET registers target' )]
	#[TestWith( array( 'POST', array( 'action' => 'ran_booster_release_enable' ), true ), 'enable POST registers target' )]
	public function test_registrar_skips_target_registration_on_return_to_branch_post_requests( string $method, array $post, bool $should_register ): void {
		$this->with_request_superglobals(
			function () use ( $method, $post, $should_register ): void {
				$package                   = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
				$_SERVER['SCRIPT_NAME']    = '/wp-admin/admin-post.php';
				$_SERVER['REQUEST_METHOD'] = $method;
				$_POST                     = $post;
				$_REQUEST                  = array();

				$registrar = $this->registrar( $this->stub_plugins( array( self::NATIVE_PLUGIN => $package ), $package ), $this->stub_themes(), self::release_store(), new RuntimeUpdaterLock(), $this->release_metadata_registry() );
				$registrar->register();
				self::assertSame( $should_register, null !== $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
			}
		);
	}

	public function test_registrar_return_admission_passes_native_hooks_only_with_matching_lock_token_and_no_registered_target(): void {
		$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$plugins = $this->stub_plugins( array( self::NATIVE_PLUGIN => $package ), $package );
		$themes  = $this->stub_themes();
		$store   = self::release_store();
		$lock    = new RuntimeUpdaterLock();

		// Registered native target cannot be admitted for return-to-branch (PU-007).
		$registered = $this->registrar( $plugins, $themes, $store, $lock, $this->release_metadata_registry() );
		$registered->register();
		self::assertNotNull( $registered->target( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertFalse( $registered->admit_return_to_branch( 'plugin', self::NATIVE_PLUGIN, (string) $lock->token ) );

		// Unregistered target admits ONLY for the exact live lock token.
		$registrar = $this->registrar( $plugins, $themes, $store, $lock, $this->release_metadata_registry() );
		self::assertNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertFalse( $registrar->admit_return_to_branch( 'plugin', self::NATIVE_PLUGIN, 'wrong-token' ) );
		self::assertTrue( $registrar->admit_return_to_branch( 'plugin', self::NATIVE_PLUGIN, (string) $lock->token ) );

		// While admitted with matching lock token, single non-bulk and count-one plugin bulk_upgrade() pass $reply through.
		$staged            = '/tmp/ran-branch-return.zip';
		$single_bulk       = self::bulk_upgrader( 1, 1 );
		$plugin_only_extra = array( 'plugin' => self::NATIVE_PLUGIN );
		$download          = static fn ( ManagedReleaseTargetRegistrar $r, object $u, array $e ): mixed => $r->authorize_native_download( $staged, 'package.zip', $u, $e );
		self::assertSame( $staged, $download( $registrar, new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertSame( $staged, $download( $registrar, $single_bulk, $plugin_only_extra ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, $plugin_only_extra ) );

		// Unbounded or multi-target bulk actions are never passed through via return admission.
		foreach ( array(
			array( (object) array( 'bulk' => true ), self::NATIVE_EXTRA ),
			array( self::bulk_upgrader( 2, 1 ), $plugin_only_extra ),
		) as [ $upgrader, $extra ] ) {
			$this->assert_native_authority_error( $download( $registrar, $upgrader, $extra ) );
		}

		// Token change or withdrawal immediately restores strict fencing.
		$lock->token = 'different-token';
		$this->assert_native_fenced( $registrar );
		$lock->token = '1700000001';
		$registrar->withdraw_return_to_branch( 'plugin', self::NATIVE_PLUGIN );
		$this->assert_native_authority_error( $download( $registrar, new \stdClass(), self::NATIVE_EXTRA ) );

		// Count-one bulk_upgrade() is NEVER passed through for themes (only single non-bulk theme upgrade is admitted).
		$theme_package   = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );
		$theme_registrar = $this->registrar( $plugins, $this->stub_themes( array( 'example-theme' => $theme_package ), $theme_package ), self::release_store( 'theme', 'example-theme', 'example-theme', 'style.css' ), $lock, $this->release_metadata_registry() );
		self::assertTrue( $theme_registrar->admit_return_to_branch( 'theme', 'example-theme', (string) $lock->token ) );
		self::assertSame(
			$staged,
			$download(
				$theme_registrar,
				new \stdClass(),
				array(
					'action' => 'update',
					'type'   => 'theme',
					'theme'  => 'example-theme',
				)
			)
		);
		$this->assert_native_authority_error( $download( $theme_registrar, $single_bulk, array( 'theme' => 'example-theme' ) ) );
	}

	public function test_return_to_branch_and_preview_refuse_disabled_v1_provider_unresolved_attempt_and_busy_lock(): void {
		$disabled       = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED );
		$manual         = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$plugins_manual = $this->stub_plugins( single: $manual );
		$store          = self::release_store();
		$v2_registry    = $this->metadata_only_registry( archive_api_version: 2 );

		// 1. Disabled policy is refused by both preview and return_to_branch (Option A).
		$lock_disabled = new RuntimeUpdaterLock();
		$this->assert_return_to_branch_refused( $this->build_facade( $this->stub_plugins( single: $disabled ), store: $store, providers: $v2_registry, lock: $lock_disabled ), 'policy_disabled' );
		self::assertSame( 0, $lock_disabled->acquires );

		// 2. Provider with archive_api_version < 2 is refused.
		$facade_v1 = $this->build_facade( $plugins_manual, store: $store );
		self::assertFalse( $facade_v1->return_provider_available( 'plugin', self::NATIVE_PLUGIN ) );
		$this->assert_return_to_branch_refused( $facade_v1, 'provider_unavailable' );

		// 3. Unresolved deployment attempt is refused.
		[ $attempts ]   = $this->unresolved_attempts( $manual );
		$registrar_busy = $this->registrar( $plugins_manual, $this->stub_themes(), $store, new RuntimeUpdaterLock(), $v2_registry, attempts: $attempts );
		self::assertTrue( $registrar_busy->has_unresolved_attempt( 'plugin', self::NATIVE_PLUGIN ) );
		$this->assert_return_to_branch_refused( $this->build_facade( $plugins_manual, store: $store, providers: $v2_registry, registrar: $registrar_busy ), 'operation_in_progress' );

		// 4. Busy updater lock fails closed on both preview and execution without reclaiming (R1).
		$busy_lock                   = new RuntimeUpdaterLock();
		$busy_lock->try_acquire_busy = true;
		$this->assert_return_to_branch_refused( $this->build_facade( $plugins_manual, store: $store, providers: $v2_registry, lock: $busy_lock ), 'lock_unavailable' );
		self::assertSame( array( array(), 0 ), array( $store->transitions, $busy_lock->acquires ) );
	}

	public function test_preflight_blocks_zip_inspection_on_unresolved_branch_attempt_and_mutation_boundary_rechecks(): void {
		$branch             = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$plugins            = $this->stub_plugins( single: $branch );
		$store              = new RuntimeReleaseStore();
		$counts             = array( 0, 0, 0 );
		$providers          = $this->single_release_registry( 'example', 'example.php', '101', '2.0.0', 'example.zip', on_list: self::bump( $counts[0] ), on_inspect: self::bump( $counts[1] ) );
		[ $attempts, $set ] = $this->unresolved_attempts( $branch, '9', 'b' );
		$registrar          = $this->registrar( $plugins, $this->stub_themes(), $store, new RuntimeUpdaterLock(), $providers, attempts: $attempts );
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
		$this->seed_update_transient( 'plugin', self::NATIVE_PLUGIN );
		$this->stub_exact_install(
			static function () use ( &$counts ): string {
				++$counts[2];
				return 'installed';
			}
		);
		$facade = $this->build_facade( $plugins, store: $store, providers: $providers, registrar: $registrar );

		// 1. Known unresolved Branch attempt blocks preflight before any release listing or ZIP inspection.
		$blocked = $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertNotNull( $blocked );
		self::assertSame( array( false, ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, 'operation_in_progress', 0, 0 ), array( $blocked->ready(), $blocked->code(), $blocked->reason_code(), $counts[0], $counts[1] ) );

		// 2. When no attempt exists at preflight, inspection succeeds; an attempt admitted afterwards is still refused at the mutation boundary.
		$set( false );
		self::assertTrue( $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' )?->ready() );
		self::assertSame( array( 1, 1 ), array( $counts[0], $counts[1] ) );

		$set( true );
		$enable = $facade->enable(
			'plugin',
			self::NATIVE_PLUGIN,
			1,
			'stable',
			confirmed_release: array(
				'identity' => '101',
				'tag'      => 'v2.0.0',
				'version'  => '2.0.0',
			)
		);
		self::assert_refused( $enable, 'operation_in_progress' );
		self::assertSame( array( 0, array() ), array( $counts[2], $this->shutdown_rechecks() ) );
		$this->assert_recheck_not_requested( 'plugin', self::NATIVE_PLUGIN );
		self::assertFalse( $registrar->admit_switch( 'plugin', $branch, self::release_config(), 1 ) );
	}

	public function test_stale_release_offer_cannot_be_used_after_return_to_branch_even_if_cache_cleanup_fails(): void {
		$returned  = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$registrar = $this->registrar( $this->stub_plugins( array( self::NATIVE_PLUGIN => $returned ), $returned ), $this->stub_themes(), new RuntimeReleaseStore(), new RuntimeUpdaterLock(), $this->release_metadata_registry() );
		$registrar->register();

		$transient = (object) array(
			'checked'  => array(
				self::NATIVE_PLUGIN       => '2.1.0',
				'unrelated/unrelated.php' => '1.0.0',
			),
			'response' => array(
				self::NATIVE_PLUGIN       => (object) array(
					'plugin'      => self::NATIVE_PLUGIN,
					'new_version' => '3.0.0',
					'package'     => 'ran-wp-release-updater:v1:stale-token',
				),
				'unrelated/unrelated.php' => (object) array(
					'plugin'      => 'unrelated/unrelated.php',
					'new_version' => '1.5.0',
					'package'     => 'https://downloads.wordpress.org/plugin/unrelated.1.5.0.zip',
				),
			),
		);

		$filtered = $registrar->suppress_unauthorized_plugin_offers( $transient );
		self::assertInstanceOf( \stdClass::class, $filtered );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $filtered->response );
		self::assertArrayHasKey( 'unrelated/unrelated.php', $filtered->response );
		self::assertSame( '2.1.0', $filtered->checked[ self::NATIVE_PLUGIN ] );
	}

	// Isolated from CoreSelfUpdateCheckWordPressFunctions.php, which defines RAN\WordPress\add_action() in the shared process.
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_registrar_skips_target_registration_on_switch_to_manual_chosen_install_post_requests(): void {
		$this->with_request_superglobals(
			function (): void {
				$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED );
				$plugins = $this->stub_plugins(
					static function () use ( &$package ): array {
						return array( self::NATIVE_PLUGIN => $package );
					},
					static function () use ( &$package ): Package {
						return $package;
					}
				);
				$make    = fn (): ManagedReleaseTargetRegistrar => $this->registrar( $plugins, $this->stub_themes(), self::release_store(), new RuntimeUpdaterLock(), $this->release_metadata_registry() );

				$_SERVER['REQUEST_METHOD']              = 'POST';
				$_SERVER['SCRIPT_NAME']                 = '/wp-admin/admin-post.php';
				$_POST                                  = array(
					'action'           => 'ran_booster_release_install_chosen',
					'switch_to_manual' => '1',
				);
				$_REQUEST                               = array();
				$GLOBALS['ran_booster_runtime_actions'] = array();

				$post_registrar = $make();
				$post_registrar->register();
				self::assertNull( $post_registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
				$hooks = array_column( $GLOBALS['ran_booster_runtime_actions'], 'hook' );
				foreach ( array( 'upgrader_pre_download', 'upgrader_pre_install', 'upgrader_process_complete', 'site_transient_update_plugins', 'site_transient_update_themes' ) as $hook ) {
					self::assertContains( $hook, $hooks );
				}

				foreach ( $GLOBALS['ran_booster_runtime_actions'] as $entry ) {
					if ( 'site_transient_update_plugins' === $entry['hook'] && PHP_INT_MIN === $entry['priority'] ) {
						( $entry['callback'] )( new \stdClass() );
					}
				}
				self::assertNull( $post_registrar->target( 'plugin', self::NATIVE_PLUGIN ) );

				$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
				self::assertTrue( $post_registrar->register_manual_target( 'plugin', self::NATIVE_PLUGIN ) );
				self::assertNotNull( $post_registrar->target( 'plugin', self::NATIVE_PLUGIN ) );

				$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED );
				foreach ( array( null, '0' ) as $switch_flag ) {
					$_POST = null === $switch_flag ? array( 'action' => 'ran_booster_release_install_chosen' ) : array(
						'action'           => 'ran_booster_release_install_chosen',
						'switch_to_manual' => $switch_flag,
					);
					$r     = $make();
					$r->register();
					self::assertNotNull( $r->target( 'plugin', self::NATIVE_PLUGIN ) );
				}

				$_POST              = array( 'action' => 'ran_booster_release_install_chosen' );
				$already_registered = $make();
				$already_registered->register();
				self::assertNotNull( $already_registered->target( 'plugin', self::NATIVE_PLUGIN ) );
				$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
				self::assertFalse( $already_registered->register_manual_target( 'plugin', self::NATIVE_PLUGIN ) );
			}
		);
	}

	public function test_set_deployment_policy_manual_enforces_lock_saves_policy_and_registers_manual_target(): void {
		$store        = self::release_store();
		$policy_world = function ( ?callable $target_factory = null, ?RuntimeUpdaterLock $lock = null, ?callable $on_save = null ) use ( $store ): array {
			$package   = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED, source_revision: 3 );
			$plugins   = $this->policy_updating_plugin_repo( $package, 3, $on_save );
			$lock    ??= new RuntimeUpdaterLock();
			$providers = $this->release_metadata_registry( target_factory: $target_factory );
			$registrar = $this->registrar( $plugins, $this->stub_themes(), $store, $lock, $providers );
			return array( $this->build_facade( $plugins, store: $store, providers: $providers, lock: $lock, registrar: $registrar ), $registrar, $lock, &$package );
		};

		$saved_policies = array();
		$registered     = array();
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
		$this->seed_update_transient( 'plugin', self::NATIVE_PLUGIN );
		[ $facade, , $lock ] = $policy_world(
			self::recording_target_factory( $registered ),
			on_save: static function ( array $snapshots, DeploymentPolicy $policy ) use ( &$saved_policies ): void {
				$saved_policies[] = array( $snapshots, $policy );
			}
		);

		// Busy updater lock refuses without saving policy or registering a target.
		$lock->try_acquire_busy = true;
		self::assertSame( 'lock_unavailable', $facade->set_deployment_policy_manual( 'plugin', self::NATIVE_PLUGIN, 3, 'stable' ) );
		self::assertSame( array( array(), array() ), array( $saved_policies, $registered ) );

		// Revision mismatch, channel drift, and invalid channel refuse without saving policy.
		$lock->try_acquire_busy = false;
		foreach ( array( array( 2, 'stable', 'source_changed' ), array( 3, 'prerelease', 'source_changed' ), array( 3, 'invalid', 'failed' ) ) as [ $revision, $channel, $expected_code ] ) {
			self::assertSame( $expected_code, $facade->set_deployment_policy_manual( 'plugin', self::NATIVE_PLUGIN, $revision, $channel ) );
		}
		self::assertSame( array(), $saved_policies );

		// Valid call saves only deployment_policy=manual under the lock, invalidates cache, and registers the manual target.
		self::assertSame( 'changed', $facade->set_deployment_policy_manual( 'plugin', self::NATIVE_PLUGIN, 3, 'stable' ) );
		self::assertSame( array( DeploymentPolicy::MANUAL ), array_column( $saved_policies, 1 ) );
		$this->assert_recheck_requested( 'plugin', self::NATIVE_PLUGIN );
		self::assertSame( array( array( 'plugin' ), array( 'manual' ) ), array( array_column( $registered, 'targetType' ), array_column( $registered, 'autoUpdatePolicy' ) ) );
		self::assertSame( 'unchanged', $facade->set_deployment_policy_manual( 'plugin', self::NATIVE_PLUGIN, 3, 'stable' ) );
		self::assertCount( 1, $registered, 'Already-registered manual target is not registered twice.' );

		// If register_manual_target() fails after saving Manual, report registration_failed so callers refuse honestly.
		$failing = $policy_world( static fn (): never => throw new \RuntimeException( 'target registration failed' ), $lock );
		self::assertSame( 'registration_failed', $failing[0]->set_deployment_policy_manual( 'plugin', self::NATIVE_PLUGIN, 3, 'stable' ) );
		self::assertSame( DeploymentPolicy::MANUAL, $failing[3]->get_deployment_policy() );

		// If lock release returns false or throws after mutating policy, fail closed without registering a target.
		foreach ( array( 'refused', 'thrown' ) as $release_mode ) {
			$uncertain_lock                             = new RuntimeUpdaterLock();
			$uncertain_lock->release_succeeds           = 'refused' !== $release_mode;
			$uncertain_lock->on_release                 = 'thrown' === $release_mode ? static fn (): never => throw new \RuntimeException( 'lock release failed' ) : null;
			$registered_calls                           = array();
			[ $uncertain_facade, $uncertain_registrar ] = $policy_world( self::recording_target_factory( $registered_calls ), $uncertain_lock );
			self::assertSame( 'management_state_uncertain', $uncertain_facade->set_deployment_policy_manual( 'plugin', self::NATIVE_PLUGIN, 3, 'stable' ), $release_mode );
			self::assertSame( array( array(), null ), array( $registered_calls, $uncertain_registrar->target( 'plugin', self::NATIVE_PLUGIN ) ), $release_mode );
		}
	}

	public function test_release_mutation_boundaries_log_secret_free_exceptions(): void {
		$secret     = 'ghp_facadeboundarysecret12345678901234567890';
		$branch_pkg = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 1 );
		$plugins_1  = $this->stub_plugins( single: $branch_pkg );
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );

		// 1. enable() switch_install catch logs step=release_switch_install.
		$this->stub_exact_install( static fn (): never => throw new \RuntimeException( 'switch install threw ' . $secret ) );
		$confirmed = array(
			'identity'          => '42',
			'tag'               => 'v2.0.0',
			'version'           => '2.0.0',
			'installed_version' => '1.0.0',
		);
		self::assert_refused( $this->build_facade( $plugins_1 )->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable', confirmed_release: $confirmed ), 'management_state_uncertain' );

		// 2. enable() outer catch logs step=release_switch when live package lookup throws inside try.
		$reads     = 0;
		$plugins_2 = $this->stub_plugins(
			single: static function () use ( &$reads, $branch_pkg, $secret ): Package {
				return 1 === ++$reads ? $branch_pkg : throw new \RuntimeException( 'enable outer threw ' . $secret );
			}
		);
		self::assert_refused( $this->build_facade( $plugins_2 )->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ), 'release_unavailable' );

		// 3. change_channel() outer catch logs step=release_change_channel and mutate_with_updater_lock logs step=managed_release_mutation.
		$release_pkg                     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::RELEASE_ASSET, source_revision: 1 );
		$plugins_3                       = $this->stub_plugins( single: $release_pkg );
		$throwing_config_store           = new class( $secret ) extends ManagedReleaseStore {
			public function __construct( private string $secret ) {}
			public function configuration( string $type, string $identifier ): ?ManagedReleaseConfiguration {
				unset( $type, $identifier );
				throw new \RuntimeException( 'config threw ' . $this->secret );
			}
		};
		$store_4                         = self::release_store( channel: 'prerelease' );
		$store_4->channel_change_failure = new \RuntimeException( 'channel mutation threw ' . $secret );
		foreach ( array( $throwing_config_store, $store_4 ) as $failing_store ) {
			self::assert_refused( $this->build_facade( $plugins_3, store: $failing_store )->change_channel( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ), 'release_unavailable' );
		}

		// 4. refresh() outer catch logs step=release_refresh.
		$plugins_5   = $this->stub_plugins( array( self::NATIVE_PLUGIN => $release_pkg ), $release_pkg );
		$registrar_5 = $this->registrar( $plugins_5, $this->stub_themes(), $store_4, new RuntimeUpdaterLock(), $this->release_metadata_registry() );
		$registrar_5->register();
		$this->stub_filter( 'ran_wp_release_updater_refresh_target_v1', static fn (): never => throw new \RuntimeException( 'refresh threw ' . $secret ) );
		self::assert_refused( $this->build_facade( $plugins_5, store: $store_4, registrar: $registrar_5 )->refresh( 'plugin', self::NATIVE_PLUGIN, 1 ), 'refresh_failed' );

		// 5. check_switch_readiness() outer catch logs step=release_switch_check.
		self::assertSame( 'unable_to_check', $this->build_facade( $plugins_1, public_lookup_profile: static fn (): never => throw new \RuntimeException( 'readiness check threw ' . $secret ) )->check_switch_readiness( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' )['failure_reason'] );

		$logged = implode( "\n", $this->captured_log_lines() );
		foreach ( array( 'release_switch_install', 'release_switch', 'release_change_channel', 'managed_release_mutation', 'release_refresh', 'release_switch_check' ) as $step ) {
			self::assertStringContainsString( '"step":"' . $step . '"', $logged, 'Missing log for step ' . $step );
		}
		self::assertStringContainsString( '"exception_class":"RuntimeException"', $logged );
		self::assertStringNotContainsString( $secret, $logged );
	}

	public function test_enable_refuses_unreserved_booster_folder_and_active_maintenance_via_shared_guard(): void {
		$store        = new RuntimeReleaseStore();
		$switch_calls = 0;
		$this->stub_exact_install(
			static function () use ( &$switch_calls ): string {
				++$switch_calls;
				return 'installed';
			}
		);

		$booster_id = 'RAN-Booster/other.php';
		$this->install_update_uri_fixture( 'plugin', $booster_id );
		self::assert_refused( $this->build_facade( $this->stub_plugins( single: $this->package( 'plugin', $booster_id, 'RAN-Booster', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH ) ), store: $store )->enable( 'plugin', $booster_id, 1, 'stable' ), 'forbidden' );
		self::assertSame( 0, $switch_calls );

		$this->repository_rows = array();
		$maintenance           = $this->make_temp_dir( 'ran-booster-switch-maint-' ) . '/.maintenance';
		$this->write_maintenance_file( $maintenance );
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
		self::assert_refused( $this->build_facade( $this->stub_plugins( single: $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH ) ), store: $store, maintenance_path: $maintenance )->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ), 'operation_in_progress' );
		self::assertSame( array( 0, array() ), array( $switch_calls, $store->transitions ) );
	}

	public function test_switch_rechecks_maintenance_before_upgrader_and_allows_wordpress_owned_maintenance(): void {
		$maintenance = $this->make_temp_dir( 'ran-booster-switch-late-maint-' ) . '/.maintenance';

		// Part A: external .maintenance appearing after release discovery/inspection refuses before WP_Upgrader runs.
		$switch_calls                          = 0;
		[ $facade, $registrar, $store, $lock ] = $this->maintenance_switch_world( 'plugin', self::NATIVE_PLUGIN, 'example', 'example.php', $maintenance, fn () => $this->write_maintenance_file( $maintenance ) );
		$this->stub_exact_install(
			static function () use ( &$switch_calls ): string {
				++$switch_calls;
				return 'installed';
			}
		);
		self::assert_refused( $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ), 'operation_in_progress' );
		self::assertSame( array( 0, 0, array() ), array( $switch_calls, $lock->acquires, $store->transitions ) );
		self::assertInstanceOf( \WP_Error::class, $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );

		// Part B: once WP_Upgrader owns .maintenance for an active plugin or theme, native fences do not falsely reject WordPress's own upgrade.
		foreach ( array( array( 'plugin', self::NATIVE_PLUGIN, 'example', 'example.php' ), array( 'theme', 'example-theme', 'example-theme', 'style.css' ) ) as [ $type, $identifier, $slug, $header_file ] ) {
			self::remove_tree( $maintenance );
			$this->repository_rows = array();
			[ $active_facade, $active_registrar, $active_store, $active_lock ] = $this->maintenance_switch_world( $type, $identifier, $slug, $header_file, $maintenance );
			$extra = array(
				'action' => 'update',
				'type'   => $type,
				$type    => $identifier,
			);
			$this->stub_exact_install(
				function () use ( $active_registrar, $type, $identifier, $extra, $maintenance ): string {
					self::assertFalse( self::download_native( $active_registrar, null, $extra ) );
					if ( 'plugin' === $type ) {
						$this->write_maintenance_file( $maintenance );
					}
					self::assertFalse( $active_registrar->fence_native_mutation( false, $extra ) );
					if ( 'theme' === $type ) {
						$this->write_maintenance_file( $maintenance );
					}
					$owner = $active_registrar->begin_provider_native_mutation( $type, $identifier );
					self::assertNotSame( '', $owner );
					$active_registrar->complete_provider_native_mutation( $owner, $type, $identifier, 'verified_success' );
					return 'installed';
				}
			);
			self::assertSame( array( true, 1, array( '1700000002' ) ), array( $active_facade->enable( $type, $identifier, 1, 'stable' )->successful(), count( $active_store->transitions ), $active_lock->releases ) );
		}
	}

	/**
	 * @param (callable(): void)|null $on_inspect
	 * @return array{NativeReleaseTrackingFacade, ManagedReleaseTargetRegistrar, RuntimeReleaseStore, RuntimeUpdaterLock}
	 */
	private function maintenance_switch_world( string $type, string $identifier, string $slug, string $header_file, string $maintenance, ?callable $on_inspect = null ): array {
		$package   = $this->package( $type, $identifier, $slug, DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$plugins   = 'plugin' === $type ? $this->stub_plugins( single: $package ) : $this->stub_plugins();
		$themes    = 'theme' === $type ? $this->stub_themes( single: $package ) : $this->stub_themes();
		$store     = new RuntimeReleaseStore();
		$lock      = new RuntimeUpdaterLock();
		$providers = $this->single_release_registry( $slug, $header_file, on_inspect: $on_inspect );
		$registrar = $this->registrar( $plugins, $themes, $store, $lock, $providers );
		$this->install_update_uri_fixture( $type, $identifier );

		return array( $this->build_facade( $plugins, $themes, $store, $providers, $lock, $registrar, $maintenance ), $registrar, $store, $lock );
	}

	/** @return \Closure(): void */
	private static function bump( int &$counter ): \Closure {
		return static function () use ( &$counter ): void {
			++$counter;
		};
	}

	/** @param callable(): void $callback */
	private function with_request_superglobals( callable $callback ): void {
		$saved = array(
			'REQUEST_METHOD' => $_SERVER['REQUEST_METHOD'] ?? null,
			'SCRIPT_NAME'    => $_SERVER['SCRIPT_NAME'] ?? null,
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Isolated test saves and restores request superglobals around bootstrap routing verification.
		$original_post = $_POST;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Isolated test saves and restores request superglobals around bootstrap routing verification.
		$original_request = $_REQUEST;

		try {
			$callback();
		} finally {
			foreach ( $saved as $key => $value ) {
				if ( null === $value ) {
					unset( $_SERVER[ $key ] );
				} else {
					$_SERVER[ $key ] = $value;
				}
			}
			$_POST    = $original_post;
			$_REQUEST = $original_request;
		}
	}

	private function assert_return_to_branch_refused( NativeReleaseTrackingFacade $facade, string $expected_code ): void {
		$preview = $facade->preview_return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1, 'main' );
		self::assertSame( array( false, $expected_code ), array( $preview['successful'], $preview['code'] ) );
		self::assert_refused( $facade->return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1 ), $expected_code );
	}

	private function write_maintenance_file( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable maintenance fixture owned by this test.
		file_put_contents( $path, '<?php $upgrading = time();' );
	}
}
