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
use RAN\WordPress\ManagedReleaseTargetRegistrar;

final class ManagedReleaseMutationBoundaryTest extends ManagedReleaseRuntimeTestCase {

	public function test_registrar_skips_target_registration_on_return_to_branch_post_requests(): void {
		$original_method = $_SERVER['REQUEST_METHOD'] ?? null;
		$original_script = $_SERVER['SCRIPT_NAME'] ?? null;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Isolated test saves and restores request superglobals around bootstrap routing verification.
		$original_post = $_POST;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Isolated test saves and restores request superglobals around bootstrap routing verification.
		$original_request = $_REQUEST;

		try {
			$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
			$plugins = $this->createStub( PluginRepository::class );
			$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $package ) );
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
			$themes = $this->createStub( ThemeRepository::class );
			$themes->method( 'all_deployment_themes' )->willReturn( array() );
			$store = new RuntimeReleaseStore(
				array( 'plugin' . "\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
			);

			// POST admin-post.php?action=ran_booster_release_return_to_branch skips native target registration.
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_SERVER['SCRIPT_NAME']    = '/wp-admin/admin-post.php';
			$_POST                     = array( 'action' => 'ran_booster_release_return_to_branch' );
			$_REQUEST                  = array();

			$post_registrar = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $this->release_metadata_registry() );
			$post_registrar->register();
			self::assertNull( $post_registrar->target( 'plugin', self::NATIVE_PLUGIN ) );

			// GET requests and other admin-post actions still register targets normally.
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$get_registrar             = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $this->release_metadata_registry() );
			$get_registrar->register();
			self::assertNotNull( $get_registrar->target( 'plugin', self::NATIVE_PLUGIN ) );

			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST                     = array( 'action' => 'ran_booster_release_enable' );
			$other_registrar           = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $this->release_metadata_registry() );
			$other_registrar->register();
			self::assertNotNull( $other_registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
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

	public function test_registrar_return_admission_passes_native_hooks_only_with_matching_lock_token_and_no_registered_target(): void {
		$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $package ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$store = new RuntimeReleaseStore(
			array( 'plugin' . "\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);
		$lock  = new RuntimeUpdaterLock();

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
		$bulk_upgrader       = new \stdClass();
		$bulk_upgrader->bulk = true;
		$this->assert_native_authority_error( $registrar->authorize_native_download( $staged, 'package.zip', $bulk_upgrader, self::NATIVE_EXTRA ) );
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
		$theme_package = $this->package( 'theme', 'example-theme', 'example-theme', DeploymentPolicy::MANUAL );
		$theme_repo    = $this->createStub( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturn( array( 'example-theme' => $theme_package ) );
		$theme_repo->method( 'booster_theme_from_stylesheet' )->willReturn( $theme_package );
		$theme_store     = new RuntimeReleaseStore(
			array( 'theme' . "\0" . 'example-theme' => new ManagedReleaseConfiguration( 'example-theme', 'style.css' ) )
		);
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
				array(
					'theme' => 'example-theme',
				)
			)
		);
	}

	public function test_return_to_branch_and_preview_refuse_disabled_v1_provider_unresolved_attempt_and_busy_lock(): void {
		$disabled = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED );
		$manual   = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL );
		$store    = new RuntimeReleaseStore(
			array( 'plugin' . "\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);

		$v2_provider = new class() implements RepositoryProvider {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', archive_api_version: 2 );
			}
		};
		$v2_registry = new ProviderRegistry( array( $v2_provider ) );
		$v2_registry->seal();

		// 1. Disabled policy is refused by both preview and return_to_branch (Option A).
		$plugins_disabled = $this->createStub( PluginRepository::class );
		$plugins_disabled->method( 'booster_plugin_from_file' )->willReturn( $disabled );
		$themes        = $this->createStub( ThemeRepository::class );
		$lock_disabled = new RuntimeUpdaterLock();
		$facade_dis    = $this->facade(
			$plugins_disabled,
			$themes,
			$store,
			$this->registrar( $plugins_disabled, $themes, $store, $lock_disabled, $v2_registry ),
			$lock_disabled,
			$v2_registry,
			static fn (): bool => true,
		);
		$preview_dis   = $facade_dis->preview_return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1, 'main' );
		self::assertFalse( $preview_dis['successful'] );
		self::assertSame( 'policy_disabled', $preview_dis['code'] );
		$return_dis = $facade_dis->return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1 );
		self::assertFalse( $return_dis->successful() );
		self::assertSame( 'policy_disabled', $return_dis->code() );
		self::assertSame( 0, $lock_disabled->acquires );

		// 2. Provider with archive_api_version < 2 is refused.
		$plugins_manual = $this->createStub( PluginRepository::class );
		$plugins_manual->method( 'booster_plugin_from_file' )->willReturn( $manual );
		$v1_registry = $this->release_metadata_registry();
		$lock_v1     = new RuntimeUpdaterLock();
		$facade_v1   = $this->facade(
			$plugins_manual,
			$themes,
			$store,
			$this->registrar( $plugins_manual, $themes, $store, $lock_v1, $v1_registry ),
			$lock_v1,
			$v1_registry,
			static fn (): bool => true,
		);
		self::assertFalse( $facade_v1->return_provider_available( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertSame( 'provider_unavailable', $facade_v1->preview_return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1, 'main' )['code'] );
		self::assertSame( 'provider_unavailable', $facade_v1->return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1 )->code() );

		// 3. Unresolved deployment attempt is refused.
		$request_json   = ( new DeploymentRequest(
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
			(string) \RAN\AdoptionIdentity::of( $manual )
		) )->to_json();
		$attempt_row    = (object) array(
			'id'                      => '7',
			'correlation_id'          => str_repeat( 'a', 32 ),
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
		$attempt_db     = new class( $attempt_row ) extends \wpdb {
			public function __construct( private object $attempt_row ) {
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
			public function get_row( $query = null, $output = 'OBJECT', $y = 0 ): object {
				unset( $query, $output, $y );
				return $this->attempt_row;
			}
			/**
			 * @param string|null $query
			 * @param string      $output
			 * @return list<object>
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): array {
				unset( $query, $output );
				return array( $this->attempt_row );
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
		$attempts       = new DeploymentAttemptRepository(
			$attempt_db,
			'wp_ran_booster_deployment_attempts',
			null,
			null,
			$this->createStub( Database::class )
		);
		$registrar_busy = new ManagedReleaseTargetRegistrar(
			$plugins_manual,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$v2_registry,
			attempts: $attempts,
			source_guard: $this->repository_guard()
		);
		self::assertTrue( $registrar_busy->has_unresolved_attempt( 'plugin', self::NATIVE_PLUGIN ) );
		$facade_busy = $this->facade(
			$plugins_manual,
			$themes,
			$store,
			$registrar_busy,
			new RuntimeUpdaterLock(),
			$v2_registry,
			static fn (): bool => true,
		);
		self::assertSame( 'operation_in_progress', $facade_busy->preview_return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1, 'main' )['code'] );
		self::assertSame( 'operation_in_progress', $facade_busy->return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1 )->code() );

		// 4. Busy updater lock fails closed on both preview and execution without reclaiming (R1).
		$busy_lock                   = new RuntimeUpdaterLock();
		$busy_lock->try_acquire_busy = true;
		$facade_lock                 = $this->facade(
			$plugins_manual,
			$themes,
			$store,
			$this->registrar( $plugins_manual, $themes, $store, $busy_lock, $v2_registry ),
			$busy_lock,
			$v2_registry,
			static fn (): bool => true,
		);
		$lock_preview                = $facade_lock->preview_return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1, 'main' );
		self::assertFalse( $lock_preview['successful'] );
		self::assertSame( 'lock_unavailable', $lock_preview['code'] );
		$lock_res = $facade_lock->return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1 );
		self::assertFalse( $lock_res->successful() );
		self::assertSame( 'lock_unavailable', $lock_res->code() );
		self::assertSame( array(), $store->transitions );
		self::assertSame( 0, $busy_lock->acquires );
	}

	public function test_preflight_blocks_zip_inspection_on_unresolved_branch_attempt_and_mutation_boundary_rechecks(): void {
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$branch                                      = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$plugins                                     = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $branch );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$themes       = $this->createStub( ThemeRepository::class );
		$store        = new RuntimeReleaseStore();
		$listings     = 0;
		$inspections  = 0;
		$installs     = 0;
		$invalidated  = array();
		$providers    = $this->release_metadata_registry(
			list_releases: static function () use ( &$listings ): RepositoryReleaseCandidateList {
				++$listings;

				return new RepositoryReleaseCandidateList(
					array(
						new RepositoryReleaseCandidate(
							'101',
							'v2.0.0',
							'2.0.0',
							false,
							'2026-08-17T12:00:00Z',
							array( 'example.zip' )
						),
					)
				);
			},
			inspect: static function () use ( &$inspections ): RepositoryReleaseInspection {
				++$inspections;

				return new RepositoryReleaseInspection(
					'101',
					'v2.0.0',
					'2.0.0',
					str_repeat( 'a', 40 ),
					'example',
					'example.php',
					'v2:' . str_repeat( 'b', 64 )
				);
			}
		);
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
			(string) \RAN\AdoptionIdentity::of( $branch )
		) )->to_json();
		$attempt_row  = (object) array(
			'id'                      => '9',
			'correlation_id'          => str_repeat( 'b', 32 ),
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
		$has_attempt  = true;
		$attempt_db   = new class( $attempt_row, $has_attempt ) extends \wpdb {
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
		$attempts     = new DeploymentAttemptRepository(
			$attempt_db,
			'wp_ran_booster_deployment_attempts',
			null,
			null,
			$this->createStub( Database::class )
		);
		$registrar    = new ManagedReleaseTargetRegistrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$providers,
			attempts: $attempts,
			source_guard: $this->repository_guard(),
			release_bridge: RuntimeReleaseProvider::bridge( $providers )
		);
		$facade       = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			new RuntimeUpdaterLock(),
			$providers,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true,
			invalidate_native: static function ( string $type, string $identifier = '' ) use ( &$invalidated ): void {
				$invalidated[] = array( $type, $identifier );
			},
			switch_install: static function () use ( &$installs ): string {
				++$installs;
				return 'installed';
			}
		);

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
		self::assertSame( array(), $invalidated );
		self::assertSame( array(), $this->shutdown_rechecks() );
		self::assertFalse( $registrar->admit_switch( 'plugin', $branch, new ManagedReleaseConfiguration( 'example', 'example.php' ), 1 ) );
	}

	public function test_stale_release_offer_cannot_be_used_after_return_to_branch_even_if_cache_cleanup_fails(): void {
		$returned = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $returned ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $returned );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$store     = new RuntimeReleaseStore();
		$registrar = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $this->release_metadata_registry() );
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

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_registrar_skips_target_registration_on_switch_to_manual_chosen_install_post_requests(): void {
		$original_method = $_SERVER['REQUEST_METHOD'] ?? null;
		$original_script = $_SERVER['SCRIPT_NAME'] ?? null;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Isolated test saves and restores request superglobals around bootstrap routing verification.
		$original_post = $_POST;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Isolated test saves and restores request superglobals around bootstrap routing verification.
		$original_request = $_REQUEST;

		try {
			$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::DISABLED );
			$plugins = $this->createStub( PluginRepository::class );
			$plugins->method( 'all_deployment_plugins' )->willReturnCallback(
				static function () use ( &$package ): array {
					return array( self::NATIVE_PLUGIN => $package );
				}
			);
			$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
				static function () use ( &$package ): Package {
					return $package;
				}
			);
			$themes = $this->createStub( ThemeRepository::class );
			$themes->method( 'all_deployment_themes' )->willReturn( array() );
			$store = new RuntimeReleaseStore(
				array( 'plugin' . "\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
			);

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
			self::assertContains( 'upgrader_pre_download', $hooks );
			self::assertContains( 'upgrader_pre_install', $hooks );
			self::assertContains( 'upgrader_process_complete', $hooks );
			self::assertContains( 'site_transient_update_plugins', $hooks );
			self::assertContains( 'site_transient_update_themes', $hooks );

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
			foreach ( array(
				array( 'action' => 'ran_booster_release_install_chosen' ),
				array(
					'action'           => 'ran_booster_release_install_chosen',
					'switch_to_manual' => '0',
				),
			) as $post_body ) {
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

	public function test_set_deployment_policy_manual_enforces_lock_saves_policy_and_registers_manual_target(): void {
		$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::DISABLED, source_revision: 3 );
		$spy     = new class() {
			/** @var list<array{0: array<mixed>, 1: DeploymentPolicy}> */
			private array $saved_policies = array();

			/** @var list<array<int|string, mixed>> */
			private array $registered = array();

			/** @param array<mixed> $snapshots */
			public function record_policy( array $snapshots, DeploymentPolicy $policy ): void {
				$this->saved_policies[] = array( $snapshots, $policy );
			}

			/** @param array<int|string, mixed> $options */
			public function record_target( array $options ): void {
				$this->registered[] = $options;
			}

			/** @return list<array{0: array<mixed>, 1: DeploymentPolicy}> */
			public function saved_policies(): array {
				return $this->saved_policies;
			}

			/** @return list<array<int|string, mixed>> */
			public function registered(): array {
				return $this->registered;
			}
		};
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( &$package ): Package {
				return $package;
			}
		);
		$plugins->method( 'set_plugin_deployment_policies' )->willReturnCallback(
			function ( array $snapshots, DeploymentPolicy $policy ) use ( &$package, $spy ): array {
				$spy->record_policy( $snapshots, $policy );
				$package = $this->package( 'plugin', 'example/example.php', 'example', $policy, source_revision: 3 );

				return array(
					'selected'  => 1,
					'changed'   => 1,
					'unchanged' => 0,
				);
			}
		);
		$themes      = $this->createStub( ThemeRepository::class );
		$store       = new RuntimeReleaseStore(
			array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);
		$lock        = new RuntimeUpdaterLock();
		$providers   = $this->release_metadata_registry(
			target_factory: static function ( mixed ...$options ) use ( $spy ): object {
				$spy->record_target( $options );

				return new RuntimeUpdaterFacade();
			}
		);
		$registrar   = $this->registrar( $plugins, $themes, $store, $lock, $providers );
		$invalidated = array();
		$facade      = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true,
			invalidate_native: static function ( string $type, string $identifier ) use ( &$invalidated ): void {
				$invalidated[] = array( $type, $identifier );
			}
		);

		// Busy updater lock refuses without saving policy or registering a target.
		$lock->try_acquire_busy = true;
		self::assertSame( 'lock_unavailable', $facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 3, 'stable' ) );
		self::assertSame( array(), $spy->saved_policies() );
		self::assertSame( array(), $spy->registered() );
		self::assertSame( DeploymentPolicy::DISABLED, $package->get_deployment_policy() );

		// Revision mismatch, channel drift, and invalid channel refuse without saving policy.
		$lock->try_acquire_busy = false;
		self::assertSame( 'source_changed', $facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 2, 'stable' ) );
		self::assertSame( 'source_changed', $facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 3, 'prerelease' ) );
		self::assertSame( 'failed', $facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 3, 'invalid' ) );
		self::assertSame( array(), $spy->saved_policies() );
		self::assertSame( DeploymentPolicy::DISABLED, $package->get_deployment_policy() );

		// Valid call saves only deployment_policy=manual under the lock, invalidates cache, and registers the manual target.
		self::assertSame( 'changed', $facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 3, 'stable' ) );
		self::assertSame( array( DeploymentPolicy::MANUAL ), array_column( $spy->saved_policies(), 1 ) );
		self::assertSame( DeploymentPolicy::MANUAL, $package->get_deployment_policy() );
		self::assertSame( array( array( 'plugin', 'example/example.php' ) ), $invalidated );
		self::assertSame( array( 'plugin' ), array_column( $spy->registered(), 'targetType' ) );
		self::assertSame( array( 'manual' ), array_column( $spy->registered(), 'autoUpdatePolicy' ) );
		self::assertSame( 'unchanged', $facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 3, 'stable' ) );
		self::assertCount( 1, $spy->registered(), 'Already-registered manual target is not registered twice.' );

		// If register_manual_target() fails after saving Manual, report registration_failed so callers refuse honestly.
		$failing_package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::DISABLED, source_revision: 3 );
		$failing_plugins = $this->createStub( PluginRepository::class );
		$failing_plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( &$failing_package ): Package {
				return $failing_package;
			}
		);
		$failing_plugins->method( 'set_plugin_deployment_policies' )->willReturnCallback(
			function ( array $snapshots, DeploymentPolicy $policy ) use ( &$failing_package ): array {
				$failing_package = $this->package( 'plugin', 'example/example.php', 'example', $policy, source_revision: 3 );

				return array(
					'selected'  => count( $snapshots ),
					'changed'   => 1,
					'unchanged' => 0,
				);
			}
		);
		$failing_providers = $this->release_metadata_registry(
			target_factory: static function (): object {
				throw new \RuntimeException( 'target registration failed' );
			}
		);
		$failing_registrar = $this->registrar( $failing_plugins, $themes, $store, $lock, $failing_providers );
		$failing_facade    = $this->facade(
			$failing_plugins,
			$themes,
			$store,
			$failing_registrar,
			$lock,
			$failing_providers,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);
		self::assertSame( 'registration_failed', $failing_facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 3, 'stable' ) );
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
			$uncertain_package                = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::DISABLED, source_revision: 3 );
			$uncertain_plugins                = $this->createStub( PluginRepository::class );
			$uncertain_plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
				static function () use ( &$uncertain_package ): Package {
					return $uncertain_package;
				}
			);
			$uncertain_plugins->method( 'set_plugin_deployment_policies' )->willReturnCallback(
				function ( array $snapshots, DeploymentPolicy $policy ) use ( &$uncertain_package ): array {
					$uncertain_package = $this->package( 'plugin', 'example/example.php', 'example', $policy, source_revision: 3 );

					return array(
						'selected'  => count( $snapshots ),
						'changed'   => 1,
						'unchanged' => 0,
					);
				}
			);
			$registered_calls    = 0;
			$uncertain_providers = $this->release_metadata_registry(
				target_factory: static function () use ( &$registered_calls ): RuntimeUpdaterFacade {
					++$registered_calls;
					return new RuntimeUpdaterFacade();
				}
			);
			$uncertain_registrar = $this->registrar( $uncertain_plugins, $themes, $store, $uncertain_lock, $uncertain_providers );
			$uncertain_facade    = $this->facade(
				$uncertain_plugins,
				$themes,
				$store,
				$uncertain_registrar,
				$uncertain_lock,
				$uncertain_providers,
				static fn (): bool => true,
				metadata_eligible: static fn (): bool => true
			);
			self::assertSame( 'management_state_uncertain', $uncertain_facade->set_deployment_policy_manual( 'plugin', 'example/example.php', 3, 'stable' ), $release_mode );
			self::assertSame( 0, $registered_calls, $release_mode . ': must not register manual target when lock release fails.' );
			self::assertNull( $uncertain_registrar->target( 'plugin', 'example/example.php' ), $release_mode );
		}
	}

	public function test_release_mutation_boundaries_log_secret_free_exceptions(): void {
		$secret    = 'ghp_facadeboundarysecret12345678901234567890';
		$directory = sys_get_temp_dir() . '/ran-booster-facade-logs-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700, true ) );
		$capture = new \RAN\Logging\TemporaryDebugCapture( $directory . '/capture.json', static fn (): int => strtotime( '2026-11-28T12:00:00Z' ) );
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			$themes    = $this->createStub( ThemeRepository::class );
			$providers = $this->release_metadata_registry();

			// 1. enable() switch_install catch logs step=release_switch_install.
			$branch_pkg = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 1 );
			$plugins_1  = $this->createStub( PluginRepository::class );
			$plugins_1->method( 'booster_plugin_from_file' )->willReturn( $branch_pkg );
			$store_1              = new RuntimeReleaseStore();
			$registrar_1          = $this->registrar( $plugins_1, $themes, $store_1, new RuntimeUpdaterLock(), $providers );
			$facade_1             = $this->facade(
				$plugins_1,
				$themes,
				$store_1,
				$registrar_1,
				new RuntimeUpdaterLock(),
				$providers,
				static fn (): bool => true,
				metadata_eligible: static fn (): bool => true,
				switch_install: static function () use ( $secret ): string {
					throw new \RuntimeException( 'switch install threw ' . $secret );
				}
			);
			$enable_switch_result = $facade_1->enable(
				'plugin',
				'example/example.php',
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
			$enable_read_count = 0;
			$plugins_2         = $this->createStub( PluginRepository::class );
			$plugins_2->method( 'booster_plugin_from_file' )->willReturnCallback(
				static function () use ( &$enable_read_count, $branch_pkg, $secret ): Package {
					++$enable_read_count;
					if ( 1 === $enable_read_count ) {
						return $branch_pkg;
					}
					throw new \RuntimeException( 'enable outer threw ' . $secret );
				}
			);
			$registrar_2         = $this->registrar( $plugins_2, $themes, $store_1, new RuntimeUpdaterLock(), $providers );
			$facade_2            = $this->facade(
				$plugins_2,
				$themes,
				$store_1,
				$registrar_2,
				new RuntimeUpdaterLock(),
				$providers,
				static fn (): bool => true,
				metadata_eligible: static fn (): bool => true
			);
			$enable_outer_result = $facade_2->enable( 'plugin', 'example/example.php', 1, 'stable' );
			self::assertFalse( $enable_outer_result->successful() );
			self::assertSame( 'release_unavailable', $enable_outer_result->code() );

			// 3. change_channel() outer catch logs step=release_change_channel and mutate_with_updater_lock logs step=managed_release_mutation.
			$release_pkg = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::RELEASE_ASSET, source_revision: 1 );
			$plugins_3   = $this->createStub( PluginRepository::class );
			$plugins_3->method( 'booster_plugin_from_file' )->willReturn( $release_pkg );
			$throwing_config_store = new class( $secret ) extends \RAN\WordPress\ManagedReleaseStore {
				public function __construct( private string $secret ) {}

				public function configuration( string $type, string $identifier ): ?ManagedReleaseConfiguration {
					unset( $type, $identifier );
					throw new \RuntimeException( 'config threw ' . $this->secret );
				}
			};
			$facade_3              = $this->facade(
				$plugins_3,
				$themes,
				$throwing_config_store,
				$this->registrar( $plugins_3, $themes, $throwing_config_store, new RuntimeUpdaterLock(), $providers ),
				new RuntimeUpdaterLock(),
				$providers,
				static fn (): bool => true,
				metadata_eligible: static fn (): bool => true
			);
			self::assertSame( 'release_unavailable', $facade_3->change_channel( 'plugin', 'example/example.php', 1, 'stable' )->code() );

			$store_4 = new RuntimeReleaseStore();
			$store_4->replace_configuration( 'plugin', 'example/example.php', new ManagedReleaseConfiguration( 'example', 'example.php', 'prerelease' ) );
			$store_4->channel_change_failure = new \RuntimeException( 'channel mutation threw ' . $secret );
			$facade_4                        = $this->facade(
				$plugins_3,
				$themes,
				$store_4,
				$this->registrar( $plugins_3, $themes, $store_4, new RuntimeUpdaterLock(), $providers ),
				new RuntimeUpdaterLock(),
				$providers,
				static fn (): bool => true,
				metadata_eligible: static fn (): bool => true
			);
			self::assertSame( 'release_unavailable', $facade_4->change_channel( 'plugin', 'example/example.php', 1, 'stable' )->code() );

			// 4. refresh() outer catch logs step=release_refresh.
			$plugins_5 = $this->createStub( PluginRepository::class );
			$plugins_5->method( 'all_deployment_plugins' )->willReturn( array( 'example/example.php' => $release_pkg ) );
			$plugins_5->method( 'booster_plugin_from_file' )->willReturn( $release_pkg );
			$registrar_5 = $this->registrar( $plugins_5, $themes, $store_4, new RuntimeUpdaterLock(), $providers );
			$registrar_5->register();
			$facade_5 = $this->facade(
				$plugins_5,
				$themes,
				$store_4,
				$registrar_5,
				new RuntimeUpdaterLock(),
				$providers,
				static fn (): bool => true,
				metadata_eligible: static fn (): bool => true,
				refresh_target: static function () use ( $secret ): ?array {
					throw new \RuntimeException( 'refresh threw ' . $secret );
				}
			);
			self::assertSame( 'refresh_failed', $facade_5->refresh( 'plugin', 'example/example.php', 1 )->code() );

			// 5. check_switch_readiness() outer catch logs step=release_switch_check.
			$facade_6  = $this->facade(
				$plugins_1,
				$themes,
				$store_1,
				$this->registrar( $plugins_1, $themes, $store_1, new RuntimeUpdaterLock(), $providers ),
				new RuntimeUpdaterLock(),
				$providers,
				static fn (): bool => true,
				metadata_eligible: static function () use ( $secret ): bool {
					throw new \RuntimeException( 'readiness check threw ' . $secret );
				}
			);
			$readiness = $facade_6->check_switch_readiness( 'plugin', 'example/example.php', 1, 'stable' );
			self::assertSame( 'unable_to_check', $readiness['failure_reason'] );

			$logged = implode( "\n", array_column( $capture->snapshot()['entries'], 'line' ) );
			foreach ( array( 'release_switch_install', 'release_switch', 'release_change_channel', 'managed_release_mutation', 'release_refresh', 'release_switch_check' ) as $step ) {
				self::assertStringContainsString( '"step":"' . $step . '"', $logged, 'Missing log for step ' . $step );
			}
			self::assertStringContainsString( '"exception_class":"RuntimeException"', $logged );
			self::assertStringNotContainsString( $secret, $logged );
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			foreach ( (array) glob( $directory . '/*' ) as $path ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
				unlink( (string) $path );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
	}

	public function test_enable_refuses_unreserved_booster_folder_and_active_maintenance_via_shared_guard(): void {
		$store     = new RuntimeReleaseStore();
		$providers = $this->release_metadata_registry();
		$themes    = $this->createStub( ThemeRepository::class );

		$booster_id      = 'RAN-Booster/other.php';
		$booster_package = $this->package( 'plugin', $booster_id, 'RAN-Booster', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$booster_plugins = $this->createStub( PluginRepository::class );
		$booster_plugins->method( 'booster_plugin_from_file' )->willReturn( $booster_package );
		$booster_registrar = $this->registrar( $booster_plugins, $themes, $store, new RuntimeUpdaterLock(), $providers );
		$switch_calls      = 0;
		$booster_facade    = $this->facade(
			$booster_plugins,
			$themes,
			$store,
			$booster_registrar,
			new RuntimeUpdaterLock(),
			$providers,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true,
			switch_install: static function () use ( &$switch_calls ): string {
				++$switch_calls;
				return 'installed';
			}
		);
		$booster_nonce     = $booster_facade->nonce_action( 'enable', 'plugin', $booster_id, 1 );
		$booster_result    = $booster_facade->enable( 'plugin', $booster_id, 1, 'stable' );
		self::assertFalse( $booster_result->successful() );
		self::assertSame( 'forbidden', $booster_result->code() );
		self::assertSame( 0, $switch_calls );

		$this->repository_rows = array();
		$maintenance           = sys_get_temp_dir() . '/ran-booster-switch-maint-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable maintenance fixture owned by this test.
		file_put_contents( $maintenance, '<?php $upgrading = time();' );
		try {
			$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
			$plugins = $this->createStub( PluginRepository::class );
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
			$registrar = $this->registrar( $plugins, $themes, $store, new RuntimeUpdaterLock(), $providers );
			$facade    = $this->facade(
				$plugins,
				$themes,
				$store,
				$registrar,
				new RuntimeUpdaterLock(),
				$providers,
				static fn (): bool => true,
				metadata_eligible: static fn (): bool => true,
				switch_install: static function () use ( &$switch_calls ): string {
					++$switch_calls;
					return 'installed';
				},
				maintenance_path: $maintenance
			);
			$nonce     = $facade->nonce_action( 'enable', 'plugin', 'example/example.php', 1 );
			$result    = $facade->enable( 'plugin', 'example/example.php', 1, 'stable' );

			self::assertFalse( $result->successful() );
			self::assertSame( 'operation_in_progress', $result->code() );
			self::assertSame( 0, $switch_calls );
			self::assertSame( array(), $store->transitions );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable maintenance fixture owned by this test.
			unlink( $maintenance );
		}
	}

	public function test_switch_rechecks_maintenance_before_upgrader_and_allows_wordpress_owned_maintenance(): void {
		$maintenance = sys_get_temp_dir() . '/ran-booster-switch-late-maint-' . bin2hex( random_bytes( 6 ) );
		try {
			// Part A: external .maintenance appearing after release discovery/inspection refuses before WP_Upgrader runs.
			$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
			$plugins = $this->createStub( PluginRepository::class );
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
			$themes       = $this->createStub( ThemeRepository::class );
			$store        = new RuntimeReleaseStore();
			$lock         = new RuntimeUpdaterLock();
			$switch_calls = 0;
			$providers    = $this->release_metadata_registry(
				list_releases: static fn (): RepositoryReleaseCandidateList => new RepositoryReleaseCandidateList(
					array( new RepositoryReleaseCandidate( 'rel-1', 'v1.5.0', '1.5.0', false, '2026-12-01T00:00:00Z', array( 'example-1.5.0.zip' ) ) )
				),
				// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Fixture callback retains provider inspect signature.
				inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag, string $channel ) use ( $maintenance ): RepositoryReleaseInspection {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate external .maintenance appearing after inspection and before WP_Upgrader.
					file_put_contents( $maintenance, '<?php $upgrading = time();' );

					return new RepositoryReleaseInspection( $release_id, $tag, '1.5.0', str_repeat( 'a', 40 ), 'example', 'example.php', 'v2:' . str_repeat( 'b', 64 ) );
				}
			);
			$registrar = $this->registrar( $plugins, $themes, $store, $lock, $providers );
			$facade    = $this->facade(
				$plugins,
				$themes,
				$store,
				$registrar,
				$lock,
				$providers,
				static fn (): bool => true,
				metadata_eligible: static fn (): bool => true,
				switch_install: static function () use ( &$switch_calls ): string {
					++$switch_calls;
					return 'installed';
				},
				maintenance_path: $maintenance
			);
			$nonce     = $facade->nonce_action( 'enable', 'plugin', self::NATIVE_PLUGIN, 1 );
			$result    = $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );

			self::assertFalse( $result->successful() );
			self::assertSame( 'operation_in_progress', $result->code() );
			self::assertSame( 0, $switch_calls );
			self::assertSame( 0, $lock->acquires );
			self::assertSame( array(), $store->transitions );
			self::assertInstanceOf( \WP_Error::class, $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );

			// Part B: once WP_Upgrader owns .maintenance for an active plugin (bulk_upgrade) or active theme (current_before),
			// fence_native_mutation() and begin_provider_native_mutation() must not falsely reject WordPress's own upgrade.
			foreach ( array( 'plugin', 'theme' ) as $type ) {
				if ( file_exists( $maintenance ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clear disposable fixture between active-package cases.
					unlink( $maintenance );
				}
				$this->repository_rows = array();
				$identifier            = 'plugin' === $type ? self::NATIVE_PLUGIN : 'example-theme';
				$slug                  = 'plugin' === $type ? 'example' : 'example-theme';
				$header_file           = 'plugin' === $type ? 'example.php' : 'style.css';
				$active_package        = $this->package( $type, $identifier, $slug, DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
				$active_plugins        = $this->createStub( PluginRepository::class );
				$active_themes         = $this->createStub( ThemeRepository::class );
				if ( 'plugin' === $type ) {
					$active_plugins->method( 'booster_plugin_from_file' )->willReturn( $active_package );
					$active_plugins->method( 'all_deployment_plugins' )->willReturn( array() );
				} else {
					$active_themes->method( 'booster_theme_from_stylesheet' )->willReturn( $active_package );
					$active_themes->method( 'all_deployment_themes' )->willReturn( array() );
				}
				$active_store     = new RuntimeReleaseStore();
				$active_lock      = new RuntimeUpdaterLock();
				$active_providers = $this->release_metadata_registry(
					list_releases: static fn (): RepositoryReleaseCandidateList => new RepositoryReleaseCandidateList(
						array( new RepositoryReleaseCandidate( 'rel-1', 'v1.5.0', '1.5.0', false, '2026-12-01T00:00:00Z', array( $slug . '-1.5.0.zip' ) ) )
					),
					// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Fixture callback retains provider inspect signature.
					inspect: static fn ( string $pkg_type, RepositoryReference $repository, string $release_id, string $tag, string $channel ): RepositoryReleaseInspection => new RepositoryReleaseInspection( $release_id, $tag, '1.5.0', str_repeat( 'a', 40 ), $slug, $header_file, 'v2:' . str_repeat( 'b', 64 ) )
				);
				$active_registrar = $this->registrar( $active_plugins, $active_themes, $active_store, $active_lock, $active_providers );
				$extra            = array(
					'action' => 'update',
					'type'   => $type,
					$type    => $identifier,
				);
				$active_facade    = $this->facade(
					$active_plugins,
					$active_themes,
					$active_store,
					$active_registrar,
					$active_lock,
					$active_providers,
					static fn (): bool => true,
					metadata_eligible: static fn (): bool => true,
					switch_install: static function () use ( $active_registrar, $type, $identifier, $extra, $maintenance ): string {
						self::assertFalse( $active_registrar->authorize_native_download( false, 'package.zip', new \stdClass(), $extra ) );
						if ( 'plugin' === $type ) {
							// Active plugin: Plugin_Upgrader::bulk_upgrade() enters maintenance before fence_native_mutation().
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate WP Core entering maintenance for an active plugin upgrade.
							file_put_contents( $maintenance, '<?php $upgrading = time();' );
						}
						self::assertFalse( $active_registrar->fence_native_mutation( false, $extra ) );
						if ( 'theme' === $type ) {
							// Active theme: Theme_Upgrader::current_before() enters maintenance between fence_native_mutation() and begin_provider_native_mutation().
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate WP Core entering maintenance for an active theme upgrade.
							file_put_contents( $maintenance, '<?php $upgrading = time();' );
						}
						$owner = $active_registrar->begin_provider_native_mutation( $type, $identifier );
						self::assertNotSame( '', $owner );
						$active_registrar->complete_provider_native_mutation( $owner, $type, $identifier, 'verified_success' );

						return 'installed';
					},
					maintenance_path: $maintenance
				);
				$active_nonce     = $active_facade->nonce_action( 'enable', $type, $identifier, 1 );
				$active_result    = $active_facade->enable( $type, $identifier, 1, 'stable' );

				self::assertTrue( $active_result->successful() );
				self::assertCount( 1, $active_store->transitions );
				self::assertSame( array( '1700000002' ), $active_lock->releases );
			}
		} finally {
			if ( file_exists( $maintenance ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable maintenance fixture owned by this test.
				unlink( $maintenance );
			}
		}
	}
}
