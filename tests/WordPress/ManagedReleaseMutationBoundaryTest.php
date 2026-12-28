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
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

final class ManagedReleaseMutationBoundaryTest extends ManagedReleaseRuntimeTestCase {

	public function test_registrar_skips_target_registration_on_return_to_branch_post_requests(): void {
		$this->with_request_superglobals(
			function (): void {
				$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
				$plugins = $this->plugin_repo( $package, array( self::NATIVE_PLUGIN => $package ) );
				$themes  = $this->theme_repo();
				$store   = $this->release_store();

				$_SERVER['SCRIPT_NAME'] = '/wp-admin/admin-post.php';
				$_REQUEST               = array();

				foreach (
					array(
						array( 'POST', array( 'action' => 'ran_booster_release_return_to_branch' ), false ),
						array( 'GET', array( 'action' => 'ran_booster_release_return_to_branch' ), true ),
						array( 'POST', array( 'action' => 'ran_booster_release_enable' ), true ),
					) as [$method, $post, $should_register]
				) {
					$_SERVER['REQUEST_METHOD'] = $method;
					$_POST                     = $post;

					$registrar = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $this->release_metadata_registry() );
					$registrar->register();
					if ( $should_register ) {
						self::assertNotNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
					} else {
						self::assertNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
					}
				}
			}
		);
	}

	public function test_registrar_return_admission_passes_native_hooks_only_with_matching_lock_token_and_no_registered_target(): void {
		$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$plugins = $this->plugin_repo( $package, array( self::NATIVE_PLUGIN => $package ) );
		$themes  = $this->theme_repo();
		$store   = $this->release_store();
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
		$staged               = '/tmp/ran-branch-return.zip';
		$single_bulk_upgrader = (object) array(
			'bulk'           => true,
			'update_count'   => 1,
			'update_current' => 1,
		);
		self::assertSame( $staged, $registrar->authorize_native_download( $staged, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertSame( $staged, $registrar->authorize_native_download( $staged, 'package.zip', $single_bulk_upgrader, array( 'plugin' => self::NATIVE_PLUGIN ) ) );
		self::assertSame( false, $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		self::assertSame( false, $registrar->fence_native_mutation( false, array( 'plugin' => self::NATIVE_PLUGIN ) ) );

		// Unbounded or multi-target bulk actions are never passed through via return admission.
		$this->assert_native_authority_error( $registrar->authorize_native_download( $staged, 'package.zip', (object) array( 'bulk' => true ), self::NATIVE_EXTRA ) );
		$multi_bulk_upgrader = (object) array(
			'bulk'           => true,
			'update_count'   => 2,
			'update_current' => 1,
		);
		$this->assert_native_authority_error( $registrar->authorize_native_download( $staged, 'package.zip', $multi_bulk_upgrader, array( 'plugin' => self::NATIVE_PLUGIN ) ) );

		// Token change or withdrawal immediately restores strict fencing.
		$lock->token = 'different-token';
		$this->assert_native_authority_error( $registrar->authorize_native_download( $staged, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );

		$lock->token = '1700000001';
		$registrar->withdraw_return_to_branch( 'plugin', self::NATIVE_PLUGIN );
		$this->assert_native_authority_error( $registrar->authorize_native_download( $staged, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );

		// Count-one bulk_upgrade() is NEVER passed through for themes (only single non-bulk theme upgrade is admitted).
		$theme_package   = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );
		$theme_repo      = $this->theme_repo( $theme_package, array( 'example-theme' => $theme_package ) );
		$theme_store     = $this->release_store( 'theme', 'example-theme', 'example-theme', 'style.css' );
		$theme_registrar = $this->registrar( $plugins, $theme_repo, $theme_store, $lock, $this->release_metadata_registry() );
		self::assertTrue( $theme_registrar->admit_return_to_branch( 'theme', 'example-theme', (string) $lock->token ) );
		self::assertSame(
			$staged,
			$theme_registrar->authorize_native_download(
				$staged,
				'package.zip',
				new \stdClass(),
				array(
					'action' => 'update',
					'type'   => 'theme',
					'theme'  => 'example-theme',
				)
			)
		);
		$this->assert_native_authority_error(
			$theme_registrar->authorize_native_download(
				$staged,
				'package.zip',
				$single_bulk_upgrader,
				array( 'theme' => 'example-theme' )
			)
		);
	}

	public function test_return_to_branch_and_preview_refuse_disabled_v1_provider_unresolved_attempt_and_busy_lock(): void {
		$disabled    = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED );
		$manual      = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$store       = $this->release_store();
		$themes      = $this->theme_repo();
		$v2_registry = $this->v2_provider_registry();

		// 1. Disabled policy is refused by both preview and return_to_branch (Option A).
		$lock_disabled = new RuntimeUpdaterLock();
		$this->assert_return_to_branch_refused(
			$this->build_facade( $this->plugin_repo( $disabled ), $themes, $store, $v2_registry, $lock_disabled ),
			'policy_disabled'
		);
		self::assertSame( 0, $lock_disabled->acquires );

		// 2. Provider with archive_api_version < 2 is refused.
		$plugins_manual = $this->plugin_repo( $manual );
		$facade_v1      = $this->build_facade( $plugins_manual, $themes, $store, $this->release_metadata_registry() );
		self::assertFalse( $facade_v1->return_provider_available( 'plugin', self::NATIVE_PLUGIN ) );
		$this->assert_return_to_branch_refused( $facade_v1, 'provider_unavailable' );

		// 3. Unresolved deployment attempt is refused.
		$has_attempt    = true;
		$attempts       = $this->unresolved_attempts( $manual, $has_attempt );
		$registrar_busy = $this->registrar( $plugins_manual, $themes, $store, new RuntimeUpdaterLock(), $v2_registry, attempts: $attempts );
		self::assertTrue( $registrar_busy->has_unresolved_attempt( 'plugin', self::NATIVE_PLUGIN ) );
		$this->assert_return_to_branch_refused(
			$this->build_facade( $plugins_manual, $themes, $store, $v2_registry, registrar: $registrar_busy ),
			'operation_in_progress'
		);

		// 4. Busy updater lock fails closed on both preview and execution without reclaiming (R1).
		$busy_lock                   = new RuntimeUpdaterLock();
		$busy_lock->try_acquire_busy = true;
		$this->assert_return_to_branch_refused(
			$this->build_facade( $plugins_manual, $themes, $store, $v2_registry, $busy_lock ),
			'lock_unavailable'
		);
		self::assertSame( array(), $store->transitions );
		self::assertSame( 0, $busy_lock->acquires );
	}

	public function test_preflight_blocks_zip_inspection_on_unresolved_branch_attempt_and_mutation_boundary_rechecks(): void {
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$branch                                      = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$plugins                                     = $this->plugin_repo( $branch );
		$themes                                      = $this->theme_repo();
		$store                                       = new RuntimeReleaseStore();
		$listings                                    = 0;
		$inspections                                 = 0;
		$installs                                    = 0;
		$providers                                   = $this->release_metadata_registry(
			list_releases: static function () use ( &$listings ): RepositoryReleaseCandidateList {
				++$listings;

				return new RepositoryReleaseCandidateList(
					array( new RepositoryReleaseCandidate( '101', 'v2.0.0', '2.0.0', false, '2026-08-17T12:00:00Z', array( 'example.zip' ) ) )
				);
			},
			inspect: static function () use ( &$inspections ): RepositoryReleaseInspection {
				++$inspections;

				return new RepositoryReleaseInspection( '101', 'v2.0.0', '2.0.0', str_repeat( 'a', 40 ), 'example', 'example.php', 'v2:' . str_repeat( 'b', 64 ) );
			}
		);
		$has_attempt                                 = true;
		$attempts                                    = $this->unresolved_attempts( $branch, $has_attempt, '9', 'b' );
		$registrar                                   = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $providers, attempts: $attempts );
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
		$this->seed_update_transient( 'plugin', self::NATIVE_PLUGIN );
		$this->stub_exact_install(
			static function () use ( &$installs ): string {
				++$installs;
				return 'installed';
			}
		);
		$facade = $this->build_facade( $plugins, $themes, $store, $providers, registrar: $registrar );

		// 1. Known unresolved Branch attempt blocks preflight before any release listing or ZIP inspection.
		$blocked = $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertNotNull( $blocked );
		self::assertFalse( $blocked->ready() );
		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $blocked->code() );
		self::assertSame( 'operation_in_progress', $blocked->reason_code() );
		self::assertSame( 0, $listings );
		self::assertSame( 0, $inspections );

		// 2. When no attempt exists at preflight, inspection succeeds; an attempt admitted afterwards is still refused at the mutation boundary.
		$has_attempt = false;
		$ready       = $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertNotNull( $ready );
		self::assertTrue( $ready->ready() );
		self::assertSame( 1, $listings );
		self::assertSame( 1, $inspections );

		$has_attempt = true;
		$enable      = $facade->enable(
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
		self::assertFalse( $enable->successful() );
		self::assertSame( 'operation_in_progress', $enable->code() );
		self::assertSame( 0, $installs );
		$this->assert_recheck_not_requested( 'plugin', self::NATIVE_PLUGIN );
		self::assertSame( array(), $this->shutdown_rechecks() );
		self::assertFalse( $registrar->admit_switch( 'plugin', $branch, new ManagedReleaseConfiguration( 'example', 'example.php' ), 1 ) );
	}

	public function test_stale_release_offer_cannot_be_used_after_return_to_branch_even_if_cache_cleanup_fails(): void {
		$returned  = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$registrar = $this->registrar(
			$this->plugin_repo( $returned, array( self::NATIVE_PLUGIN => $returned ) ),
			$this->theme_repo(),
			new RuntimeReleaseStore(),
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry()
		);
		$registrar->register();

		// Stale release offer survived in the update transient after return_to_branch cache cleanup failed.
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
				$plugins = $this->plugin_repo(
					static function () use ( &$package ): Package {
						return $package;
					},
					static function () use ( &$package ): array {
						return array( self::NATIVE_PLUGIN => $package );
					}
				);
				$themes  = $this->theme_repo();
				$store   = $this->release_store();

				// POST admin-post.php?action=ran_booster_release_install_chosen with switch_to_manual=1 skips eager
				// target registration while keeping all mutation-boundary fences registered.
				$_SERVER['REQUEST_METHOD']              = 'POST';
				$_SERVER['SCRIPT_NAME']                 = '/wp-admin/admin-post.php';
				$_POST                                  = array(
					'action'           => 'ran_booster_release_install_chosen',
					'switch_to_manual' => '1',
				);
				$_REQUEST                               = array();
				$GLOBALS['ran_booster_runtime_actions'] = array();

				$post_registrar = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $this->release_metadata_registry() );
				$post_registrar->register();
				self::assertNull( $post_registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
				$hooks = array_column( $GLOBALS['ran_booster_runtime_actions'], 'hook' );
				foreach ( array( 'upgrader_pre_download', 'upgrader_pre_install', 'upgrader_process_complete', 'site_transient_update_plugins', 'site_transient_update_themes' ) as $hook ) {
					self::assertContains( $hook, $hooks );
				}

				// Transient offer filters also avoid eager target registration during the switch_to_manual POST.
				foreach ( $GLOBALS['ran_booster_runtime_actions'] as $entry ) {
					if ( 'site_transient_update_plugins' === $entry['hook'] && PHP_INT_MIN === $entry['priority'] ) {
						( $entry['callback'] )( new \stdClass() );
					}
				}
				self::assertNull( $post_registrar->target( 'plugin', self::NATIVE_PLUGIN ) );

				// Once policy is saved as Manual, register_manual_target() succeeds on the deferred registrar.
				$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
				self::assertTrue( $post_registrar->register_manual_target( 'plugin', self::NATIVE_PLUGIN ) );
				self::assertNotNull( $post_registrar->target( 'plugin', self::NATIVE_PLUGIN ) );

				// Without switch_to_manual=1 (or with switch_to_manual=0), install_chosen still registers targets eagerly.
				$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED );
				foreach (
					array(
						array( 'action' => 'ran_booster_release_install_chosen' ),
						array(
							'action'           => 'ran_booster_release_install_chosen',
							'switch_to_manual' => '0',
						),
					) as $post_body
				) {
					$_POST                = $post_body;
					$non_switch_registrar = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $this->release_metadata_registry() );
					$non_switch_registrar->register();
					self::assertNotNull( $non_switch_registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
				}

				// When a non-Manual target was already registered on the registrar, register_manual_target() refuses (returns false).
				$_POST              = array( 'action' => 'ran_booster_release_install_chosen' );
				$already_registered = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $this->release_metadata_registry() );
				$already_registered->register();
				self::assertNotNull( $already_registered->target( 'plugin', self::NATIVE_PLUGIN ) );
				$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
				self::assertFalse( $already_registered->register_manual_target( 'plugin', self::NATIVE_PLUGIN ) );
			}
		);
	}

	public function test_set_deployment_policy_manual_enforces_lock_saves_policy_and_registers_manual_target(): void {
		$package        = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED, source_revision: 3 );
		$saved_policies = array();
		$registered     = array();
		$plugins        = $this->policy_updating_plugin_repo(
			$package,
			static function ( array $snapshots, DeploymentPolicy $policy ) use ( &$saved_policies ): void {
				$saved_policies[] = array( $snapshots, $policy );
			}
		);
		$themes         = $this->theme_repo();
		$store          = $this->release_store();
		$lock           = new RuntimeUpdaterLock();
		$providers      = $this->release_metadata_registry(
			target_factory: static function ( mixed ...$options ) use ( &$registered ): object {
				$registered[] = $options;

				return new RuntimeUpdaterFacade();
			}
		);
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
		$this->seed_update_transient( 'plugin', self::NATIVE_PLUGIN );
		$facade = $this->build_facade( $plugins, $themes, $store, $providers, $lock );

		// Busy updater lock refuses without saving policy or registering a target.
		$lock->try_acquire_busy = true;
		self::assertSame( 'lock_unavailable', $facade->set_deployment_policy_manual( 'plugin', self::NATIVE_PLUGIN, 3, 'stable' ) );
		self::assertSame( array(), $saved_policies );
		self::assertSame( array(), $registered );
		self::assertSame( DeploymentPolicy::DISABLED, $package->get_deployment_policy() );

		// Revision mismatch, channel drift, and invalid channel refuse without saving policy.
		$lock->try_acquire_busy = false;
		foreach (
			array(
				array( 2, 'stable', 'source_changed' ),
				array( 3, 'prerelease', 'source_changed' ),
				array( 3, 'invalid', 'failed' ),
			) as [$revision, $channel, $expected_code]
		) {
			self::assertSame( $expected_code, $facade->set_deployment_policy_manual( 'plugin', self::NATIVE_PLUGIN, $revision, $channel ) );
		}
		self::assertSame( array(), $saved_policies );
		self::assertSame( DeploymentPolicy::DISABLED, $package->get_deployment_policy() );

		// Valid call saves only deployment_policy=manual under the lock, invalidates cache, and registers the manual target.
		self::assertSame( 'changed', $facade->set_deployment_policy_manual( 'plugin', self::NATIVE_PLUGIN, 3, 'stable' ) );
		self::assertSame( array( DeploymentPolicy::MANUAL ), array_column( $saved_policies, 1 ) );
		self::assertSame( DeploymentPolicy::MANUAL, $package->get_deployment_policy() );
		$this->assert_recheck_requested( 'plugin', self::NATIVE_PLUGIN );
		self::assertSame( array( 'plugin' ), array_column( $registered, 'targetType' ) );
		self::assertSame( array( 'manual' ), array_column( $registered, 'autoUpdatePolicy' ) );
		self::assertSame( 'unchanged', $facade->set_deployment_policy_manual( 'plugin', self::NATIVE_PLUGIN, 3, 'stable' ) );
		self::assertCount( 1, $registered, 'Already-registered manual target is not registered twice.' );

		// If register_manual_target() fails after saving Manual, report registration_failed so callers refuse honestly.
		$failing_package   = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED, source_revision: 3 );
		$failing_providers = $this->release_metadata_registry(
			target_factory: static function (): object {
				throw new \RuntimeException( 'target registration failed' );
			}
		);
		$failing_facade    = $this->build_facade( $this->policy_updating_plugin_repo( $failing_package ), $themes, $store, $failing_providers, $lock );
		self::assertSame( 'registration_failed', $failing_facade->set_deployment_policy_manual( 'plugin', self::NATIVE_PLUGIN, 3, 'stable' ) );
		self::assertSame( DeploymentPolicy::MANUAL, $failing_package->get_deployment_policy() );

		// If lock release returns false or throws after mutating policy, fail closed without registering a target.
		foreach ( array( 'refused', 'thrown' ) as $release_mode ) {
			$uncertain_lock                   = new RuntimeUpdaterLock();
			$uncertain_lock->release_succeeds = 'refused' !== $release_mode;
			$uncertain_lock->on_release       = 'thrown' === $release_mode
				? static function (): void {
					throw new \RuntimeException( 'lock release failed' );
				}
				: null;
			$uncertain_package                = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED, source_revision: 3 );
			$uncertain_plugins                = $this->policy_updating_plugin_repo( $uncertain_package );
			$registered_calls                 = 0;
			$uncertain_providers              = $this->release_metadata_registry(
				target_factory: static function () use ( &$registered_calls ): RuntimeUpdaterFacade {
					++$registered_calls;
					return new RuntimeUpdaterFacade();
				}
			);
			$uncertain_registrar              = $this->registrar( $uncertain_plugins, $themes, $store, $uncertain_lock, $uncertain_providers );
			$uncertain_facade                 = $this->build_facade( $uncertain_plugins, $themes, $store, $uncertain_providers, $uncertain_lock, $uncertain_registrar );

			self::assertSame( 'management_state_uncertain', $uncertain_facade->set_deployment_policy_manual( 'plugin', self::NATIVE_PLUGIN, 3, 'stable' ), $release_mode );
			self::assertSame( 0, $registered_calls, $release_mode . ': must not register manual target when lock release fails.' );
			self::assertNull( $uncertain_registrar->target( 'plugin', self::NATIVE_PLUGIN ), $release_mode );
		}
	}

	public function test_release_mutation_boundaries_log_secret_free_exceptions(): void {
		$secret    = 'ghp_facadeboundarysecret12345678901234567890';
		$themes    = $this->theme_repo();
		$providers = $this->release_metadata_registry();
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );

		// 1. enable() switch_install catch logs step=release_switch_install.
		$branch_pkg = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 1 );
		$plugins_1  = $this->plugin_repo( $branch_pkg );
		$store_1    = new RuntimeReleaseStore();
		$this->stub_exact_install(
			static function () use ( $secret ): string {
				throw new \RuntimeException( 'switch install threw ' . $secret );
			}
		);
		$enable_switch_result = $this->build_facade( $plugins_1, $themes, $store_1, $providers )->enable(
			'plugin',
			self::NATIVE_PLUGIN,
			1,
			'stable',
			confirmed_release: array(
				'identity'          => '42',
				'tag'               => 'v2.0.0',
				'version'           => '2.0.0',
				'installed_version' => '1.0.0',
			)
		);
		self::assertFalse( $enable_switch_result->successful() );
		self::assertSame( 'management_state_uncertain', $enable_switch_result->code() );

		// 2. enable() outer catch logs step=release_switch when live package lookup throws inside try.
		$enable_read_count   = 0;
		$plugins_2           = $this->plugin_repo(
			static function () use ( &$enable_read_count, $branch_pkg, $secret ): Package {
				++$enable_read_count;
				if ( 1 === $enable_read_count ) {
					return $branch_pkg;
				}
				throw new \RuntimeException( 'enable outer threw ' . $secret );
			}
		);
		$enable_outer_result = $this->build_facade( $plugins_2, $themes, $store_1, $providers )->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertFalse( $enable_outer_result->successful() );
		self::assertSame( 'release_unavailable', $enable_outer_result->code() );

		// 3. change_channel() outer catch logs step=release_change_channel and mutate_with_updater_lock logs step=managed_release_mutation.
		$release_pkg           = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::RELEASE_ASSET, source_revision: 1 );
		$plugins_3             = $this->plugin_repo( $release_pkg );
		$throwing_config_store = new class( $secret ) extends ManagedReleaseStore {
			public function __construct( private string $secret ) {}

			public function configuration( string $type, string $identifier ): ?ManagedReleaseConfiguration {
				unset( $type, $identifier );
				throw new \RuntimeException( 'config threw ' . $this->secret );
			}
		};
		$config_change_result  = $this->build_facade( $plugins_3, $themes, $throwing_config_store, $providers )->change_channel( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertFalse( $config_change_result->successful() );
		self::assertSame( 'release_unavailable', $config_change_result->code() );

		$store_4                         = $this->release_store( channel: 'prerelease' );
		$store_4->channel_change_failure = new \RuntimeException( 'channel mutation threw ' . $secret );
		$channel_mutation_result         = $this->build_facade( $plugins_3, $themes, $store_4, $providers )->change_channel( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertFalse( $channel_mutation_result->successful() );
		self::assertSame( 'release_unavailable', $channel_mutation_result->code() );

		// 4. refresh() outer catch logs step=release_refresh.
		$plugins_5   = $this->plugin_repo( $release_pkg, array( self::NATIVE_PLUGIN => $release_pkg ) );
		$registrar_5 = $this->registrar( $plugins_5, $themes, $store_4, new RuntimeUpdaterLock(), $providers );
		$registrar_5->register();
		$this->stub_filter(
			'ran_wp_release_updater_refresh_target_v1',
			static function () use ( $secret ): ?array {
				throw new \RuntimeException( 'refresh threw ' . $secret );
			}
		);
		$refresh_result = $this->build_facade( $plugins_5, $themes, $store_4, $providers, registrar: $registrar_5 )->refresh( 'plugin', self::NATIVE_PLUGIN, 1 );
		self::assertFalse( $refresh_result->successful() );
		self::assertSame( 'refresh_failed', $refresh_result->code() );

		// 5. check_switch_readiness() outer catch logs step=release_switch_check.
		$facade_6  = $this->build_facade(
			$plugins_1,
			$themes,
			$store_1,
			$providers,
			public_lookup_profile: static function () use ( $secret ): never {
				throw new \RuntimeException( 'readiness check threw ' . $secret );
			}
		);
		$readiness = $facade_6->check_switch_readiness( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertSame( 'unable_to_check', $readiness['failure_reason'] );

		$lines = $this->captured_log_lines();
		self::assertNotEmpty( $lines );
		$logged = implode( "\n", $lines );
		foreach ( array( 'release_switch_install', 'release_switch', 'release_change_channel', 'managed_release_mutation', 'release_refresh', 'release_switch_check' ) as $step ) {
			self::assertStringContainsString( '"step":"' . $step . '"', $logged, 'Missing log for step ' . $step );
		}
		self::assertStringContainsString( '"exception_class":"RuntimeException"', $logged );
		self::assertStringNotContainsString( $secret, $logged );
	}

	public function test_enable_refuses_unreserved_booster_folder_and_active_maintenance_via_shared_guard(): void {
		$store        = new RuntimeReleaseStore();
		$providers    = $this->release_metadata_registry();
		$themes       = $this->theme_repo();
		$switch_calls = 0;
		$this->stub_exact_install(
			static function () use ( &$switch_calls ): string {
				++$switch_calls;
				return 'installed';
			}
		);

		$booster_id      = 'RAN-Booster/other.php';
		$booster_package = $this->package( 'plugin', $booster_id, 'RAN-Booster', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$this->install_update_uri_fixture( 'plugin', $booster_id );
		$booster_result = $this->build_facade( $this->plugin_repo( $booster_package ), $themes, $store, $providers )->enable( 'plugin', $booster_id, 1, 'stable' );
		self::assertFalse( $booster_result->successful() );
		self::assertSame( 'forbidden', $booster_result->code() );
		self::assertSame( 0, $switch_calls );

		$this->repository_rows = array();
		$maintenance           = sys_get_temp_dir() . '/ran-booster-switch-maint-' . bin2hex( random_bytes( 6 ) );
		$this->write_maintenance_file( $maintenance );
		try {
			$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
			$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
			$result = $this->build_facade( $this->plugin_repo( $package ), $themes, $store, $providers, maintenance_path: $maintenance )->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );

			self::assertFalse( $result->successful() );
			self::assertSame( 'operation_in_progress', $result->code() );
			self::assertSame( 0, $switch_calls );
			self::assertSame( array(), $store->transitions );
		} finally {
			$this->remove_maintenance_file( $maintenance );
		}
	}

	public function test_switch_rechecks_maintenance_before_upgrader_and_allows_wordpress_owned_maintenance(): void {
		$maintenance = sys_get_temp_dir() . '/ran-booster-switch-late-maint-' . bin2hex( random_bytes( 6 ) );
		try {
			// Part A: external .maintenance appearing after release discovery/inspection refuses before WP_Upgrader runs.
			$package      = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
			$plugins      = $this->plugin_repo( $package );
			$themes       = $this->theme_repo();
			$store        = new RuntimeReleaseStore();
			$lock         = new RuntimeUpdaterLock();
			$switch_calls = 0;
			$providers    = $this->single_release_registry(
				'example',
				'example.php',
				function () use ( $maintenance ): void {
					$this->write_maintenance_file( $maintenance );
				}
			);
			$registrar    = $this->registrar( $plugins, $themes, $store, $lock, $providers );
			$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
			$this->stub_exact_install(
				static function () use ( &$switch_calls ): string {
					++$switch_calls;
					return 'installed';
				}
			);
			$result = $this->build_facade( $plugins, $themes, $store, $providers, $lock, $registrar, $maintenance )->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );

			self::assertFalse( $result->successful() );
			self::assertSame( 'operation_in_progress', $result->code() );
			self::assertSame( 0, $switch_calls );
			self::assertSame( 0, $lock->acquires );
			self::assertSame( array(), $store->transitions );
			self::assertInstanceOf( \WP_Error::class, $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );

			// Part B: once WP_Upgrader owns .maintenance for an active plugin (bulk_upgrade) or active theme (current_before),
			// fence_native_mutation() and begin_provider_native_mutation() must not falsely reject WordPress's own upgrade.
			foreach (
				array(
					array( 'plugin', self::NATIVE_PLUGIN, 'example', 'example.php' ),
					array( 'theme', 'example-theme', 'example-theme', 'style.css' ),
				) as [$type, $identifier, $slug, $header_file]
			) {
				$this->remove_maintenance_file( $maintenance );
				$this->repository_rows = array();
				$active_package        = $this->package( $type, $identifier, $slug, DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
				$active_plugins        = 'plugin' === $type ? $this->plugin_repo( $active_package ) : $this->plugin_repo();
				$active_themes         = 'theme' === $type ? $this->theme_repo( $active_package ) : $this->theme_repo();
				$active_store          = new RuntimeReleaseStore();
				$active_lock           = new RuntimeUpdaterLock();
				$active_providers      = $this->single_release_registry( $slug, $header_file );
				$active_registrar      = $this->registrar( $active_plugins, $active_themes, $active_store, $active_lock, $active_providers );
				$extra                 = array(
					'action' => 'update',
					'type'   => $type,
					$type    => $identifier,
				);
				$this->install_update_uri_fixture( $type, $identifier );
				$this->stub_exact_install(
					function () use ( $active_registrar, $type, $identifier, $extra, $maintenance ): string {
						self::assertFalse( $active_registrar->authorize_native_download( false, 'package.zip', new \stdClass(), $extra ) );
						if ( 'plugin' === $type ) {
							// Active plugin: Plugin_Upgrader::bulk_upgrade() enters maintenance before fence_native_mutation().
							$this->write_maintenance_file( $maintenance );
						}
						self::assertFalse( $active_registrar->fence_native_mutation( false, $extra ) );
						if ( 'theme' === $type ) {
							// Active theme: Theme_Upgrader::current_before() enters maintenance between fence_native_mutation() and begin_provider_native_mutation().
							$this->write_maintenance_file( $maintenance );
						}
						$owner = $active_registrar->begin_provider_native_mutation( $type, $identifier );
						self::assertNotSame( '', $owner );
						$active_registrar->complete_provider_native_mutation( $owner, $type, $identifier, 'verified_success' );

						return 'installed';
					}
				);
				$active_result = $this->build_facade( $active_plugins, $active_themes, $active_store, $active_providers, $active_lock, $active_registrar, $maintenance )->enable( $type, $identifier, 1, 'stable' );

				self::assertTrue( $active_result->successful() );
				self::assertCount( 1, $active_store->transitions );
				self::assertSame( array( '1700000002' ), $active_lock->releases );
			}
		} finally {
			$this->remove_maintenance_file( $maintenance );
		}
	}

	/** @param callable(): void $callback */
	private function with_request_superglobals( callable $callback ): void {
		$original_method = $_SERVER['REQUEST_METHOD'] ?? null;
		$original_script = $_SERVER['SCRIPT_NAME'] ?? null;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Isolated test saves and restores request superglobals around bootstrap routing verification.
		$original_post = $_POST;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Isolated test saves and restores request superglobals around bootstrap routing verification.
		$original_request = $_REQUEST;

		try {
			$callback();
		} finally {
			if ( null === $original_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $original_method;
			}
			if ( null === $original_script ) {
				unset( $_SERVER['SCRIPT_NAME'] );
			} else {
				$_SERVER['SCRIPT_NAME'] = $original_script;
			}
			$_POST    = $original_post;
			$_REQUEST = $original_request;
		}
	}

	/**
	 * @param Package|(callable(): Package)|null                $single
	 * @param array<string, Package>|(callable(): array<string, Package>) $deployment
	 */
	private function plugin_repo( Package|callable|null $single = null, array|callable $deployment = array() ): PluginRepository {
		$plugins = $this->createStub( PluginRepository::class );
		if ( is_callable( $deployment ) ) {
			$plugins->method( 'all_deployment_plugins' )->willReturnCallback( $deployment );
		} else {
			$plugins->method( 'all_deployment_plugins' )->willReturn( $deployment );
		}
		if ( is_callable( $single ) ) {
			$plugins->method( 'booster_plugin_from_file' )->willReturnCallback( $single );
		} elseif ( null !== $single ) {
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $single );
		}

		return $plugins;
	}

	/**
	 * @param (callable(array<mixed>, DeploymentPolicy): void)|null $on_save
	 */
	private function policy_updating_plugin_repo( Package &$package, ?callable $on_save = null ): PluginRepository {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( &$package ): Package {
				return $package;
			}
		);
		$plugins->method( 'set_plugin_deployment_policies' )->willReturnCallback(
			function ( array $snapshots, DeploymentPolicy $policy ) use ( &$package, $on_save ): array {
				if ( null !== $on_save ) {
					$on_save( $snapshots, $policy );
				}
				$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', $policy, source_revision: 3 );

				return array(
					'selected'  => count( $snapshots ),
					'changed'   => 1,
					'unchanged' => 0,
				);
			}
		);

		return $plugins;
	}

	/** @param array<string, Package> $deployment */
	private function theme_repo( ?Package $single = null, array $deployment = array() ): ThemeRepository {
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( $deployment );
		if ( null !== $single ) {
			$themes->method( 'booster_theme_from_stylesheet' )->willReturn( $single );
		}

		return $themes;
	}

	private function release_store(
		string $type = 'plugin',
		string $identifier = self::NATIVE_PLUGIN,
		string $slug = 'example',
		string $main_file = 'example.php',
		string $channel = 'stable'
	): RuntimeReleaseStore {
		return new RuntimeReleaseStore(
			array( $type . "\0" . $identifier => new ManagedReleaseConfiguration( $slug, $main_file, $channel ) )
		);
	}

	/** @param (callable(string): ?string)|null $public_lookup_profile */
	private function build_facade(
		PluginRepository $plugins,
		ThemeRepository $themes,
		ManagedReleaseStore $store,
		ProviderRegistry $providers,
		?RuntimeUpdaterLock $lock = null,
		?ManagedReleaseTargetRegistrar $registrar = null,
		?string $maintenance_path = null,
		?callable $public_lookup_profile = null
	): NativeReleaseTrackingFacade {
		$lock      ??= new RuntimeUpdaterLock();
		$registrar ??= $this->registrar( $plugins, $themes, $store, $lock, $providers );

		return $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			public_lookup_profile: $public_lookup_profile,
			maintenance_path: $maintenance_path
		);
	}

	private function v2_provider_registry(): ProviderRegistry {
		$provider = new class() implements RepositoryProvider {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', archive_api_version: 2 );
			}
		};
		$registry = new ProviderRegistry( array( $provider ) );
		$registry->seal();

		return $registry;
	}

	private function unresolved_attempts(
		Package $package,
		bool &$active,
		string $id = '7',
		string $correlation_char = 'a'
	): DeploymentAttemptRepository {
		$request_json = ( new DeploymentRequest(
			'owner/example',
			null,
			false,
			'main',
			'example',
			null,
			DeploymentPolicy::MANUAL,
			1,
			null,
			self::NATIVE_PLUGIN,
			(string) \RAN\AdoptionIdentity::of( $package )
		) )->to_json();
		$attempt_row  = (object) array(
			'id'                      => $id,
			'correlation_id'          => str_repeat( $correlation_char, 32 ),
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => '1',
			'provider'                => 'gh',
			'provider_repository_id'  => '123456789',
			'requested_ref'           => 'main',
			'resolved_ref'            => null,
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'state'                   => 'queued',
			'mutation_started_at'     => null,
			'outcome_code'            => null,
			'request_json'            => $request_json,
			'created_at'              => '2026-11-29 12:00:00',
			'finished_at'             => null,
			'resolved_at'             => null,
			'resolved_by'             => null,
		);
		$attempt_db   = new class( $attempt_row, $active ) extends \wpdb {
			public function __construct( private object $attempt_row, private bool &$active ) {
			}

			/**
			 * @param string $query
			 * @param mixed  ...$args
			 */
			public function prepare( $query, ...$args ): string {
				unset( $args );
				return (string) $query;
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @param int         $y
			 */
			public function get_row( $query = null, $output = 'OBJECT', $y = 0 ): ?object {
				unset( $query, $output, $y );
				return $this->active ? $this->attempt_row : null;
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @return list<object>
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): array {
				unset( $query, $output );
				return $this->active ? array( $this->attempt_row ) : array();
			}

			/**
			 * @param string|null $query
			 * @param int         $x
			 * @param int         $y
			 */
			public function get_var( $query = null, $x = 0, $y = 0 ): string {
				unset( $query, $x, $y );
				return 'wp_ran_booster_deployment_attempts';
			}
		};

		return new DeploymentAttemptRepository(
			$attempt_db,
			'wp_ran_booster_deployment_attempts',
			null,
			null,
			$this->createStub( Database::class )
		);
	}

	/** @param (callable(): void)|null $on_inspect */
	private function single_release_registry( string $slug, string $header_file, ?callable $on_inspect = null ): ProviderRegistry {
		return $this->release_metadata_registry(
			list_releases: static fn (): RepositoryReleaseCandidateList => new RepositoryReleaseCandidateList(
				array( new RepositoryReleaseCandidate( 'rel-1', 'v1.5.0', '1.5.0', false, '2026-12-01T00:00:00Z', array( $slug . '-1.5.0.zip' ) ) )
			),
			inspect: static function ( string $pkg_type, RepositoryReference $repository, string $release_id, string $tag, string $channel ) use ( $slug, $header_file, $on_inspect ): RepositoryReleaseInspection {
				unset( $pkg_type, $repository, $channel );
				if ( null !== $on_inspect ) {
					$on_inspect();
				}

				return new RepositoryReleaseInspection( $release_id, $tag, '1.5.0', str_repeat( 'a', 40 ), $slug, $header_file, 'v2:' . str_repeat( 'b', 64 ) );
			}
		);
	}

	private function assert_return_to_branch_refused( NativeReleaseTrackingFacade $facade, string $expected_code ): void {
		$preview = $facade->preview_return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1, 'main' );
		self::assertFalse( $preview['successful'] );
		self::assertSame( $expected_code, $preview['code'] );
		$result = $facade->return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1 );
		self::assertFalse( $result->successful() );
		self::assertSame( $expected_code, $result->code() );
	}

	private function write_maintenance_file( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable maintenance fixture owned by this test.
		file_put_contents( $path, '<?php $upgrading = time();' );
	}

	private function remove_maintenance_file( string $path ): void {
		if ( file_exists( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable maintenance fixture owned by this test.
			unlink( $path );
		}
	}
}
