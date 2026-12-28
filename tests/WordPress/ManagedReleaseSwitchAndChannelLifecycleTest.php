<?php
/**
 * Runtime integration tests for branch-to-release switch permits, confirmed installs, shutdown invalidation, return-to-branch, and channel CAS changes.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AdoptionIdentity;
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
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\SelectionContextDatabase;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseNativeTarget;
use RAN\WordPress\ManagedReleaseSubdirectoryNotSupported;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

final class ManagedReleaseSwitchAndChannelLifecycleTest extends ManagedReleaseRuntimeTestCase {

	public function test_switch_permit_admission_refusals_withdrawal_and_attempt_blocks(): void {
		$configuration = new ManagedReleaseConfiguration( 'example', 'example.php', 'prerelease' );
		$stable_config = new ManagedReleaseConfiguration( 'example', 'example.php' );
		$offers        = (object) array( 'response' => array( self::NATIVE_PLUGIN => (object) array( 'new_version' => '1.0.0' ) ) );

		// 1. One branch package is admitted for this request only.
		$branch        = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 3 );
		[ $registrar ] = $this->native_plugin_registrar( $branch );
		self::assertNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( clone $offers )->response );
		self::assertTrue( $registrar->admit_switch( 'plugin', $branch, $configuration, 7 ) );
		self::assertNotNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertFalse( $registrar->admit_switch( 'plugin', $branch, $configuration, 7 ) );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( clone $offers )->response );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		self::assertNotSame( '', $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN ) );

		// 2. Deferred target is refused and leaves its refusal fence.
		$this->reset_switch_runtime_state();
		$deferred                  = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		[ $registrar, , $updater ] = $this->native_plugin_registrar( $deferred );
		$updater->replace_diagnostics( array( 'state' => 'inactive' ) );
		self::assertFalse( $registrar->admit_switch( 'plugin', $deferred, $stable_config, 7 ) );
		self::assertNotNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		$this->assert_native_download_refused( $registrar );

		// 3. Release, subdirectory, and reserved packages are refused.
		foreach ( array(
			'release'      => array( PackageSource::RELEASE_ASSET, null, false ),
			'subdirectory' => array( PackageSource::BRANCH, 'packages/example', false ),
			'reserved'     => array( PackageSource::BRANCH, null, true ),
		) as $case => [ $source, $subdirectory, $reserve ] ) {
			$this->reset_switch_runtime_state();
			$package       = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: $source, subdirectory: $subdirectory );
			[ $registrar ] = $this->native_plugin_registrar( $package );
			if ( $reserve ) {
				$registrar->reserve_core_self_update_target( self::NATIVE_PLUGIN );
			}
			self::assertFalse( $registrar->admit_switch( 'plugin', $package, $stable_config, 7 ), $case );
		}

		// 4. Withdrawn or changed switch refuses the download and suppresses the offer.
		$this->reset_switch_runtime_state();
		$branch        = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 3 );
		$changed       = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 4 );
		[ $registrar ] = $this->native_plugin_registrar( $branch );
		self::assertTrue( $registrar->admit_switch( 'plugin', $branch, $stable_config, 7 ) );
		$registrar->withdraw_switch( 'plugin', self::NATIVE_PLUGIN );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( clone $offers )->response );
		$this->assert_native_download_refused( $registrar );

		$current       = $branch;
		[ $registrar ] = $this->native_plugin_registrar(
			$branch,
			static function () use ( &$current ): Package {
				return $current;
			}
		);
		self::assertTrue( $registrar->admit_switch( 'plugin', $branch, $stable_config, 7 ) );
		$current = $changed;
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( clone $offers )->response );
		$this->assert_native_download_refused( $registrar );

		// 5. A queued Branch attempt blocks switch registration and native custody.
		$this->reset_switch_runtime_state();
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$database                                    = new SelectionContextDatabase();
		$attempts                                    = new DeploymentAttemptRepository( $database, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( Database::class ) );
		$package                                     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$request                                     = new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 7, installed_identifier: 'example/other.php', adoption_token: (string) AdoptionIdentity::of( $package ) );

		$row = (object) array(
			'id'                      => 1,
			'correlation_id'          => str_repeat( 'a', 32 ),
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'provider'                => 'gh',
			'provider_repository_id'  => '123456789',
			'requested_ref'           => 'main',
			'state'                   => 'queued',
			'request_json'            => $request->to_json(),
			'created_at'              => '2026-11-25 00:00:00',
		);

		[ $registrar, $lock ]   = $this->native_plugin_registrar( $package, attempts: $attempts );
		$database->attempt_rows = array( $row );
		self::assertFalse( $registrar->admit_switch( 'plugin', $package, $stable_config, 7 ) );
		self::assertNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );

		$database->attempt_rows = array();
		self::assertTrue( $registrar->admit_switch( 'plugin', $package, $stable_config, 7 ) );
		$upgrader = new \stdClass();
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$database->attempt_rows = array( $row );
		try {
			$registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
			self::fail( 'A Branch attempt queued before custody must prevent the filesystem mutation.' );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( 'A deployment attempt still owns the switched package.', $failure->getMessage() );
		}
		$registrar->complete_native_mutation( $upgrader, self::NATIVE_EXTRA );
		self::assertSame( array( '1700000002' ), $lock->releases );
	}

	public function test_switch_completion_commits_only_on_verified_success_and_releases_lock_on_commit_failure(): void {
		$configuration = new ManagedReleaseConfiguration( 'example', 'example.php', 'prerelease' );
		foreach ( array( 'verified_success', 'uncertain' ) as $outcome ) {
			[ $registrar, $lock, $store, $branch, $owner ] = $this->begin_admitted_switch_mutation( DeploymentPolicy::AUTOMATIC, $configuration );
			self::assertSame( array(), $store->transitions );
			$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, $outcome );
			self::assertSame( array( '1700000002' ), $lock->releases );
			if ( 'uncertain' === $outcome ) {
				self::assertSame( array(), $store->transitions );
				$this->assert_native_download_refused( $registrar );
				continue;
			}
			self::assertSame(
				array(
					array(
						'type'              => 'plugin',
						'identifier'        => self::NATIVE_PLUGIN,
						'expected_source'   => PackageSource::BRANCH,
						'expected_revision' => 3,
						'new_source'        => PackageSource::RELEASE_ASSET,
						'configuration'     => $configuration,
						'user_id'           => 7,
						'adoption_token'    => (string) AdoptionIdentity::of( $branch ),
						'branch'            => null,
					),
				),
				$store->transitions
			);
			// The permit ends with the request's one completion.
			$this->assert_native_download_refused( $registrar );
		}

		// Failed source commit throws the commit error, releases the manual lock, and announces nothing.
		[ $registrar, $lock, $store, , $owner ] = $this->begin_admitted_switch_mutation( DeploymentPolicy::MANUAL, $configuration );
		$store->transition_failure              = new \RuntimeException( 'Source commit failed.' );
		$lock->release_succeeds                 = false;
		try {
			$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );
			self::fail( 'A failed source commit must throw.' );
		} catch ( \RuntimeException $failure ) {
			// The commit failure is reported, not the failed lock release behind it.
			self::assertSame( 'Source commit failed.', $failure->getMessage() );
		}
		self::assertSame( array(), $store->transitions );
		self::assertSame( array( '1700000002' ), $lock->releases );
		self::assertSame( array(), Recorder::fired(), 'A switch whose source change rolled back announces nothing.' );
		$this->assert_native_download_refused( $registrar );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_switch_lock_ownership_confirmed_enable_and_shutdown_invalidation(): void {
		// 1. Switch owns one lock before unpack and releases only its admitted invocation.
		$package              = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		[ $registrar, $lock ] = $this->native_plugin_registrar( $package );
		self::assertTrue( $registrar->admit_switch( 'plugin', $package, new ManagedReleaseConfiguration( 'example', 'example.php' ), 7 ) );

		$upgrader = (object) array(
			'bulk'           => true,
			'update_count'   => 1,
			'update_current' => 1,
		);
		$other    = clone $upgrader;
		// Plugin_Upgrader's per-item bulk hook omits the operation action and type.
		$download = array(
			'plugin'      => self::NATIVE_PLUGIN,
			'temp_backup' => array( 'slug' => 'example' ),
		);
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, $download ) );
		self::assertSame( 1, $lock->acquires );
		self::assertInstanceOf( \WP_Error::class, $registrar->authorize_native_download( false, 'package.zip', $other, $download ) );
		self::assertFalse( $registrar->fence_native_mutation( false, $download ) );
		self::assertSame( 1, $lock->acquires );

		$registrar->complete_native_mutation( $other, self::NATIVE_EXTRA );
		self::assertSame( array(), $lock->releases );
		$fallback = $this->shutdown_rechecks();
		self::assertCount( 1, $fallback );
		( $fallback[0]['callback'] )();
		self::assertSame( array( '1700000002' ), $lock->releases, 'The admitted invocation releases its lock even without a completion event.' );
		$registrar->complete_native_mutation( $upgrader, self::NATIVE_EXTRA );
		self::assertSame( array( '1700000002' ), $lock->releases );

		// 2. Confirmed release enable validates installed version and installs without re-selecting newest.
		$this->reset_switch_runtime_state();
		$expected_action                       = 'ran-booster-release-tracking-enable-plugin-example/example.php-1-gh:123456789:11111111-1111-4111-8111-111111111111';
		$installs                              = array();
		[ $facade, $store, $registrar, $lock ] = $this->switch_facade(
			static function ( string $type, string $identifier, string $identity, string $tag, bool $allow_older, string $version ) use ( &$installs ): string {
				$installs[] = array( $type, $identifier, $identity, $tag, $allow_older, $version );

				return 'installed';
			}
		);
		self::assertSame( $expected_action, $facade->nonce_action( 'enable', 'plugin', self::NATIVE_PLUGIN, 1 ) );

		$stale = $facade->enable(
			'plugin',
			self::NATIVE_PLUGIN,
			1,
			'prerelease',
			confirmed_release: array(
				'identity'          => '99',
				'tag'               => 'v1.0.0',
				'version'           => '1.0.0',
				'installed_version' => 'different-header',
			)
		);
		self::assertSame( 'release_selection_changed', $stale->code() );
		self::assertCount( 0, $installs );
		self::assertCount( 0, $store->transitions );

		$result = $facade->enable(
			'plugin',
			self::NATIVE_PLUGIN,
			1,
			'prerelease',
			confirmed_release: array(
				'identity' => '99',
				'tag'      => 'v1.0.0',
				'version'  => '1.0.0',
			)
		);
		self::assertTrue( $result->successful() );
		self::assertSame( 'release_enabled', $result->code() );
		self::assertSame( array( array( 'plugin', self::NATIVE_PLUGIN, '99', 'v1.0.0', false, '1.0.0' ) ), $installs );
		// The injected updater stands in for the native completion that owns the source write.
		self::assertCount( 0, $store->transitions );
		self::assertSame( 0, $lock->acquires );
		self::assertNotNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertCount( 0, $this->shutdown_rechecks() );

		// 3. Clean refused switches withdraw without invalidating unrelated offers.
		foreach ( array(
			'release_older'          => 'release_older',
			'policy_disabled'        => 'policy_disabled',
			'policy_forced_off'      => 'policy_forced_off',
			'candidate_not_eligible' => 'switch_refused',
			'unsupported'            => 'service_unavailable',
			'runtime_busy'           => 'switch_refused',
			'confirmation_changed'   => 'release_selection_changed',
			'refused'                => 'switch_refused',
		) as $install => $code ) {
			$this->reset_switch_runtime_state();
			$this->seed_update_transient( 'plugin', self::NATIVE_PLUGIN );
			[ $facade, $store, $registrar ] = $this->switch_facade( static fn (): string => $install );

			$result = $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
			self::assertFalse( $result->successful(), $install );
			self::assertSame( $code, $result->code(), $install );
			self::assertSame( array(), $store->transitions, $install );
			$this->assert_recheck_not_requested( 'plugin', self::NATIVE_PLUGIN );
			self::assertSame( array(), $this->shutdown_rechecks(), $install );
			$this->assert_native_download_refused( $registrar );
		}

		// 4. Failed or uncertain switches schedule single-target invalidation at shutdown.
		foreach ( array(
			'failed'    => 'wordpress_failed',
			'uncertain' => 'management_state_uncertain',
		) as $install => $code ) {
			$this->reset_switch_runtime_state();
			$this->seed_update_transient( 'plugin', self::NATIVE_PLUGIN );
			[ $facade, $store, $registrar ] = $this->switch_facade( static fn (): string => $install );

			$result = $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
			self::assertFalse( $result->successful(), $install );
			self::assertSame( $code, $result->code(), $install );
			self::assertSame( array(), $store->transitions, $install );
			$this->assert_recheck_not_requested( 'plugin', self::NATIVE_PLUGIN );
			$rechecks = $this->shutdown_rechecks();
			self::assertCount( 1, $rechecks, $install );
			self::assertSame( PHP_INT_MAX - 1, $rechecks[0]['priority'], $install );
			( $rechecks[0]['callback'] )();
			$this->assert_recheck_requested( 'plugin', self::NATIVE_PLUGIN );
			if ( 'failed' === $install ) {
				$this->assert_native_download_refused( $registrar );
			}
		}

		// 5. A throw during install leaves source verification to shutdown and keeps the permit open.
		$this->reset_switch_runtime_state();
		[ $facade, $store, $registrar ] = $this->switch_facade(
			static function (): string {
				throw new \RuntimeException( 'A hook threw after the upgrader ran.' );
			}
		);
		$result                         = $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertFalse( $result->successful() );
		self::assertSame( 'management_state_uncertain', $result->code() );
		self::assertSame( array(), $store->transitions );
		self::assertCount( 1, $this->shutdown_rechecks() );
		// The permit stays: WordPress may have installed, and only a verified install commits the source.
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );

		// 6. Unfinished switch blocks a second attempt in the same request and leaves the next request clean.
		foreach ( array( 'failed', 'release_older' ) as $install ) {
			$this->reset_switch_runtime_state();
			$count                          = 0;
			[ $facade, $store, $registrar ] = $this->switch_facade(
				static function () use ( &$count, $install ): string {
					++$count;

					return $install;
				}
			);
			self::assertFalse( $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' )->successful(), $install );
			$again = $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
			self::assertFalse( $again->successful(), $install );
			self::assertSame( 'release_unavailable', $again->code(), $install );
			self::assertSame( 1, $count, $install );
			$this->assert_native_download_refused( $registrar );
			self::assertSame( array(), $store->transitions, $install );

			// Nothing about the switch is stored, so the next request admits it again.
			[ $next ] = $this->switch_facade(
				static function () use ( &$count ): string {
					++$count;

					return 'installed';
				},
				store: $store
			);
			self::assertSame( 'release_enabled', $next->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' )->code(), $install );
			self::assertSame( 2, $count, $install );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_default_exact_install_finalization_cleanup_and_chosen_lock_recheck(): void {
		$report = static fn ( string $status, string $code, ?bool $pending = null, ?array $finalization = null ): array => array_filter(
			array(
				'status'               => $status,
				'code'                 => $code,
				'finalization_pending' => $pending,
				'finalization'         => $finalization,
			),
			static fn ( mixed $value ): bool => null !== $value
		);

		// 1. Default exact-install filter requires finalized host completion across all refusal and uncertain shapes.
		$exact_answers = array(
			'older updater copy'           => array( null, 'service_unavailable' ),
			'refusal'                      => array( $report( 'refused', 'release_older', false ), 'release_older' ),
			'verified pre-install refusal' => array( $report( 'refused', 'candidate_not_eligible', false ), 'switch_refused' ),
			'refusal spelled as outcome'   => array( $report( 'refused', 'installed' ), 'service_unavailable' ),
			'shutdown pending'             => array( $report( 'pending', 'backup_restore_pending', true ), 'management_state_uncertain' ),
			'host callback threw'          => array( $report( 'failed', 'host_completion_failed' ), 'management_state_uncertain' ),
		);
		foreach ( array( 'not_applicable', 'failed', null ) as $host ) {
			$exact_answers[ 'unconfirmed host ' . ( $host ?? 'missing' ) ] = array(
				$report(
					'installed',
					'update_completed',
					false,
					array(
						'commit'          => 'completed',
						'host_completion' => $host,
					)
				),
				'management_state_uncertain',
			);
		}
		foreach ( $exact_answers as $label => [ $answer, $code ] ) {
			$this->reset_switch_runtime_state();
			$GLOBALS['ran_booster_read_only_check'] = array(
				'calls'      => array(),
				'transients' => array(),
				'answer'     => $answer,
			);
			[ $facade, $store ]                     = $this->switch_facade( null );
			$result                                 = $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
			self::assertFalse( $result->successful(), $label );
			self::assertSame( $code, $result->code(), $label );
			self::assertSame( array(), $store->transitions, $label );
			// One exact-install call, with its listed version and downgrade consent.
			self::assertSame( array( array( 'ran_wp_release_updater_install_exact_release_v1', null, 'plugin', self::NATIVE_PLUGIN, '101', 'v2.0.0', '2.0.0', false, null ) ), $GLOBALS['ran_booster_read_only_check']['calls'], $label );
		}

		// 2. Late confirmation change surfaces cleanly only after verified archive cleanup.
		$confirmation = array(
			'artifact_identity' => '77',
			'artifact_sha256'   => str_repeat( 'a', 64 ),
			'installed_version' => '1.0.0',
		);
		foreach ( array(
			'clean'  => 'release_selection_changed',
			'failed' => 'management_state_uncertain',
		) as $cleanup => $expected ) {
			$this->reset_switch_runtime_state();
			$GLOBALS['ran_booster_read_only_check'] = array(
				'calls'  => array(),
				'answer' => $report(
					'failed',
					'confirmation_changed',
					false,
					array(
						'commit'          => 'not_attempted',
						'host_completion' => 'completed',
						'lease'           => 'released',
						'archive_cleanup' => $cleanup,
					)
				),
			);
			[ $facade, $store ]                     = $this->switch_facade( null );
			$result                                 = $facade->enable(
				'plugin',
				self::NATIVE_PLUGIN,
				1,
				'stable',
				confirmed_release: array(
					'identity'          => '101',
					'tag'               => 'v2.0.0',
					'version'           => '2.0.0',
					'installed_version' => '1.0.0',
					'confirmation'      => $confirmation,
				)
			);
			self::assertSame( $expected, $result->code(), $cleanup );
			self::assertSame( array(), $store->transitions, $cleanup );
			self::assertSame( array( 'ran_wp_release_updater_install_exact_release_v1' ), array_column( $GLOBALS['ran_booster_read_only_check']['calls'], 0 ), $cleanup );
		}

		// 3. Confirmed install rechecks chosen permission under lock and reports replaced assets.
		$this->reset_switch_runtime_state();
		[ $registrar, $lock ]                   = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		$allowed                                = true;
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'  => array(),
			'answer' => function () use ( $registrar, &$allowed, $report ): array {
				self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
				$allowed = false;
				$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );

				return $report( 'refused', 'confirmation_changed', false );
			},
		);
		$result                                 = ManagedReleaseTargetRegistrar::install_release(
			'plugin',
			self::NATIVE_PLUGIN,
			'101',
			'v2.0.0',
			false,
			'2.0.0',
			$confirmation,
			static function () use ( &$allowed ): bool {
				return $allowed;
			}
		);
		self::assertSame( 'confirmation_changed', $result );
		self::assertSame( 1, $lock->acquires );
		self::assertSame( array( array( 'ran_wp_release_updater_install_exact_release_v1', null, 'plugin', self::NATIVE_PLUGIN, '101', 'v2.0.0', '2.0.0', false, $confirmation ) ), $GLOBALS['ran_booster_read_only_check']['calls'] );
	}

	public function test_return_to_branch_fail_closed_and_release_channel_cas_lifecycle(): void {
		// 1. Returning to branch fails closed when a native release target is already registered.
		$archive_v2_provider = new class() extends \stdClass implements RepositoryProvider, RepositoryReleaseSupport {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'Release fixture', 'https://github.com/', 'Owner', archive_api_version: 2 );
			}

			public function expected_update_uri( RepositoryReference $repository ): string {
				return 'https://github.com/' . $repository->locator;
			}

			public function release_details_url( RepositoryReference $repository, string $tag ): string {
				return '' === $tag ? '' : $this->expected_update_uri( $repository ) . '/releases/tag/' . rawurlencode( $tag );
			}

			public function list_releases( RepositoryReference $repository, array $conditional = array(), bool $asset_binding = false ): array {
				unset( $repository, $conditional, $asset_binding );

				return array( 'candidates' => array() );
			}

			public function resolve_release( RepositoryReference $repository, string $provider_release_id, ?string $expected_tag = null ): array {
				unset( $repository, $provider_release_id, $expected_tag );
				throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
			}
		};
		$archive_providers   = new ProviderRegistry( array( $archive_v2_provider ) );
		$archive_providers->seal();
		[ $facade, $store, $registrar, $lock ] = $this->release_plugin_world( DeploymentPolicy::MANUAL, providers: $archive_providers );
		self::assertInstanceOf( ManagedReleaseNativeTarget::class, $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		$this->seed_update_transient( 'plugin', self::NATIVE_PLUGIN );

		$result = $facade->return_to_branch( 'plugin', self::NATIVE_PLUGIN, 1 );
		self::assertFalse( $result->successful() );
		self::assertSame( 'branch_switch_unavailable', $result->code() );
		self::assertSame( array(), $store->transitions );
		$this->assert_recheck_not_requested( 'plugin', self::NATIVE_PLUGIN );
		self::assertSame( 0, $lock->acquires );

		// 2. Changing release channel uses same-source CAS, invalidates only native state, and fails closed on lock/store faults.
		$this->reset_switch_runtime_state();
		$created_facade                        = null;
		[ $facade, $store, $registrar, $lock ] = $this->release_plugin_world(
			DeploymentPolicy::AUTOMATIC,
			channel: 'prerelease',
			providers: $this->release_metadata_registry(
				target_factory: static function ( mixed ...$options ) use ( &$created_facade ): object {
					$created_facade = new RuntimeUpdaterFacade( $options );

					return $created_facade;
				}
			),
			facade_providers: $this->release_metadata_registry()
		);
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
		$this->seed_update_transient( 'plugin', self::NATIVE_PLUGIN );

		self::assertSame( 'ran-booster-release-tracking-change_channel-plugin-example/example.php-1-gh:123456789:11111111-1111-4111-8111-111111111111', $facade->nonce_action( 'change_channel', 'plugin', self::NATIVE_PLUGIN, 1 ) );
		self::assertSame( 'prerelease', $facade->status( 'plugin', self::NATIVE_PLUGIN )->channel() );
		$result = $facade->change_channel( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertTrue( $result->successful() );
		self::assertSame( 'release_channel_changed', $result->code() );
		$expected_user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		self::assertSame(
			array(
				array(
					'type'              => 'plugin',
					'identifier'        => self::NATIVE_PLUGIN,
					'expected_revision' => 1,
					'channel'           => 'stable',
					'user_id'           => $expected_user_id,
					'adoption_token'    => 'gh:123456789:11111111-1111-4111-8111-111111111111',
				),
			),
			$store->channel_changes
		);
		$this->assert_recheck_requested( 'plugin', self::NATIVE_PLUGIN );
		self::assertInstanceOf( ManagedReleaseNativeTarget::class, $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertInstanceOf( RuntimeUpdaterFacade::class, $created_facade );
		self::assertSame( 0, $created_facade->refreshes() );
		self::assertSame( array(), $store->transitions );
		self::assertSame( 1, $lock->acquires );
		self::assertSame( array( '1700000002' ), $lock->releases );

		$assert_channel_failed = static function ( string $channel, string $expected_code, int $expected_changes ) use ( $facade, $store ): void {
			$attempt = $facade->change_channel( 'plugin', self::NATIVE_PLUGIN, 1, $channel );
			self::assertFalse( $attempt->successful(), $expected_code );
			self::assertSame( $expected_code, $attempt->code(), $expected_code );
			self::assertCount( $expected_changes, $store->channel_changes, $expected_code );
		};

		$store->channel_change_failure = new ManagedReleaseSubdirectoryNotSupported();
		$store->replace_configuration( 'plugin', self::NATIVE_PLUGIN, new ManagedReleaseConfiguration( 'example', 'example.php', 'stable' ) );
		$assert_channel_failed( 'prerelease', 'subdirectory_not_supported', 1 );
		$store->replace_configuration( 'plugin', self::NATIVE_PLUGIN, new ManagedReleaseConfiguration( 'example', 'example.php', 'prerelease' ) );
		$assert_channel_failed( 'stable', 'subdirectory_not_supported', 1 );

		$store->channel_change_failure = new \RuntimeException( 'The repository source relationship is unavailable.' );
		$assert_channel_failed( 'stable', 'release_unavailable', 1 );
		$store->channel_change_failure = null;

		$lock->release_succeeds = false;
		// Lock release failure leaves auto_updater.lock occupied and must fail closed as uncertain.
		$assert_channel_failed( 'stable', 'management_state_uncertain', 2 );
		self::assertSame( 5, $lock->acquires );
		self::assertSame( array_fill( 0, 5, '1700000002' ), $lock->releases );

		$store->replace_configuration( 'plugin', self::NATIVE_PLUGIN, new ManagedReleaseConfiguration( 'example', 'example.php', 'prerelease' ) );
		$lock->release_succeeds = true;
		$lock->on_release       = static function (): void {
			throw new \RuntimeException( 'lock release threw' );
		};
		$assert_channel_failed( 'stable', 'management_state_uncertain', 3 );
		$lock->on_release = null;
		self::assertSame( 6, $lock->acquires );

		$assert_channel_failed( 'preview', 'forbidden', 3 );

		// 3. Changing to the active channel is a no-op, while a stale revision fails with source_changed.
		$this->reset_switch_runtime_state();
		[ $facade, $store, , $lock ] = $this->release_plugin_world( DeploymentPolicy::MANUAL, register: false );
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN );
		$this->seed_update_transient( 'plugin', self::NATIVE_PLUGIN );

		$current = $facade->change_channel( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertTrue( $current->successful() );
		self::assertSame( 'release_channel_current', $current->code() );
		self::assertSame( 'Stable is already the active release track. No settings were changed.', $current->message() );
		self::assertSame( array(), $store->channel_changes );
		$this->assert_recheck_not_requested( 'plugin', self::NATIVE_PLUGIN );
		self::assertSame( 0, $lock->acquires );

		$stale = $facade->change_channel( 'plugin', self::NATIVE_PLUGIN, 2, 'prerelease' );
		self::assertFalse( $stale->successful() );
		self::assertSame( 'source_changed', $stale->code() );
		self::assertStringContainsString( 'Refresh this browser page', $stale->message() );
		self::assertSame( array(), $store->channel_changes );
		$this->assert_recheck_not_requested( 'plugin', self::NATIVE_PLUGIN );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_recreated_adoption_rejects_native_downloads_forms_and_concurrent_replacement(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$identifier = 'plugin' === $type ? self::NATIVE_PLUGIN : 'example-theme';

			// 1. Recreated native adoption rejects registration and pending download for both package types.
			foreach ( array( false, true ) as $download_started ) {
				$this->reset_switch_runtime_state();
				$registered               = $this->package( $type, $identifier, 'example', DeploymentPolicy::MANUAL );
				$replacement              = $this->package( $type, $identifier, 'example', DeploymentPolicy::MANUAL, uuid: '22222222-2222-4222-8222-222222222222' );
				$live                     = $registered;
				[ , , $registrar, $lock ] = $this->recreated_adoption_world(
					$type,
					$identifier,
					$registered,
					static function () use ( &$live ): Package {
						return $live;
					},
					register: true
				);
				$extra                    = array(
					$type    => $identifier,
					'action' => 'update',
					'type'   => $type,
				);
				if ( $download_started ) {
					self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), $extra ) );
				}
				$live = $replacement;
				$this->assert_native_authority_error(
					$download_started
						? $registrar->fence_native_mutation( false, $extra )
						: $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), $extra )
				);
				self::assertSame( $download_started ? 1 : 0, $lock->acquires );
				self::assertSame( $download_started ? array( '1700000002' ) : array(), $lock->releases );
			}

			// 2. Recreated adoption invalidates old release settings forms and rejects concurrent replacement during authorization.
			foreach ( array( PackageSource::BRANCH, PackageSource::RELEASE_ASSET ) as $source ) {
				$this->reset_switch_runtime_state();
				$old   = $this->package( $type, $identifier, 'example', DeploymentPolicy::MANUAL, source: $source );
				$new   = $this->package( $type, $identifier, 'example', DeploymentPolicy::MANUAL, source: $source, uuid: '22222222-2222-4222-8222-222222222222' );
				$state = new class( $old ) {
					public int $reads = 0;
					public bool $swap = false;

					public function __construct( public Package $live ) {
					}
				};
				$this->install_update_uri_fixture( $type, $identifier );
				[ $facade, $store ] = $this->recreated_adoption_world(
					$type,
					$identifier,
					$old,
					static function () use ( $state, $new ): Package {
						++$state->reads;
						if ( $state->swap && $state->reads >= 2 ) {
							$state->live = $new;
						}

						return $state->live;
					}
				);

				$operation   = PackageSource::BRANCH === $source ? 'enable' : 'return_to_branch';
				$old_scope   = $facade->nonce_action( $operation, $type, $identifier, 1 );
				$state->live = $new;
				self::assertNotSame( $old_scope, $facade->nonce_action( $operation, $type, $identifier, 1 ) );

				// Concurrent re-adoption between initial authorization read and locked mutation fails closed with source_changed.
				$state->live  = $old;
				$state->reads = 0;
				$state->swap  = true;
				$result       = PackageSource::BRANCH === $source
					? $facade->enable( $type, $identifier, 1, 'stable' )
					: $facade->return_to_branch( $type, $identifier, 1 );
				self::assertSame( 'source_changed', $result->code() );
				self::assertSame( array(), $store->transitions );
			}
		}
	}

	/** Reset per-scenario runtime globals and recorder state between consolidated cases. */
	private function reset_switch_runtime_state(): void {
		$this->repository_rows                            = array();
		$GLOBALS['ran_booster_runtime_actions']           = array();
		$GLOBALS['ran_booster_dashboard_test_filters']    = array();
		$GLOBALS['ran_booster_dashboard_test_transients'] = array();
		$GLOBALS['ran_booster_recheck_transients']        = array();
		$GLOBALS['ran_booster_recheck_set']               = array();
		$GLOBALS['ran_booster_recheck_deleted']           = array();
		unset( $GLOBALS['ran_booster_read_only_check'] );
		Recorder::reset();
	}

	/** Assert that a native plugin download is refused because native update authority changed. */
	private function assert_native_download_refused( ManagedReleaseTargetRegistrar $registrar ): void {
		$this->assert_native_authority_error(
			$registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA )
		);
	}

	/**
	 * Admit a Branch plugin switch, authorize and fence its native mutation, and return the active custody owner.
	 *
	 * @return array{ManagedReleaseTargetRegistrar, RuntimeUpdaterLock, RuntimeReleaseStore, Package, string}
	 */
	private function begin_admitted_switch_mutation(
		DeploymentPolicy $policy,
		ManagedReleaseConfiguration $configuration
	): array {
		$this->reset_switch_runtime_state();
		$branch                         = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', $policy, source: PackageSource::BRANCH, source_revision: 3 );
		[ $registrar, $lock, , $store ] = $this->native_plugin_registrar( $branch );
		self::assertTrue( $registrar->admit_switch( 'plugin', $branch, $configuration, 7 ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );

		return array( $registrar, $lock, $store, $branch, $owner );
	}

	/**
	 * Build a release-managed plugin fixture with its store, registrar, lock, and facade.
	 *
	 * @return array{NativeReleaseTrackingFacade, RuntimeReleaseStore, ManagedReleaseTargetRegistrar, RuntimeUpdaterLock}
	 */
	private function release_plugin_world(
		DeploymentPolicy $policy,
		string $channel = 'stable',
		?ProviderRegistry $providers = null,
		?ProviderRegistry $facade_providers = null,
		bool $register = true
	): array {
		$package = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', $policy );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $package ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$store     = new RuntimeReleaseStore(
			array(
				"plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php', $channel ),
			)
		);
		$lock      = new RuntimeUpdaterLock();
		$registry  = $providers ?? $this->release_metadata_registry();
		$registrar = $this->registrar( $plugins, $themes, $store, $register ? new RuntimeUpdaterLock() : $lock, $registry );
		if ( $register ) {
			$registrar->register();
		}
		$facade = $this->facade( $plugins, $themes, $store, $registrar, $lock, $facade_providers ?? $registry );

		return array( $facade, $store, $registrar, $lock );
	}

	/**
	 * Build a plugin or theme fixture with a mutable live-package reader for re-adoption checks.
	 *
	 * @param callable(): Package $read
	 * @return array{NativeReleaseTrackingFacade, RuntimeReleaseStore, ManagedReleaseTargetRegistrar, RuntimeUpdaterLock}
	 */
	private function recreated_adoption_world(
		string $type,
		string $identifier,
		Package $registered,
		callable $read,
		bool $register = false
	): array {
		$plugins = $this->createStub( PluginRepository::class );
		$themes  = $this->createStub( ThemeRepository::class );
		if ( $register ) {
			$plugins->method( 'all_deployment_plugins' )->willReturn( 'plugin' === $type ? array( $identifier => $registered ) : array() );
			$themes->method( 'all_deployment_themes' )->willReturn( 'theme' === $type ? array( $identifier => $registered ) : array() );
		}
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback( $read );
		$themes->method( 'booster_theme_from_stylesheet' )->willReturnCallback( $read );
		$store     = new RuntimeReleaseStore(
			array(
				$type . "\0" . $identifier => new ManagedReleaseConfiguration(
					'plugin' === $type ? 'example' : 'example-theme',
					'plugin' === $type ? 'example.php' : 'style.css'
				),
			)
		);
		$lock      = new RuntimeUpdaterLock();
		$providers = $this->release_metadata_registry();
		$registrar = $this->registrar( $plugins, $themes, $store, $lock, $providers );
		if ( $register ) {
			$registrar->register();
		}
		$facade = $this->facade( $plugins, $themes, $store, $registrar, $lock, $providers );

		return array( $facade, $store, $registrar, $lock );
	}
}
