<?php
/**
 * Runtime integration tests for branch-to-release switch permits, confirmed installs, shutdown invalidation, return-to-branch, and channel CAS changes.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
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
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquisition;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseRepositorySourceUnavailable;
use RAN\WordPress\ManagedReleaseSubdirectoryNotSupported;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

final class ManagedReleaseSwitchAndChannelLifecycleTest extends ManagedReleaseRuntimeTestCase {

	public function test_switch_permit_admits_one_branch_package_for_this_request_only(): void {
		$branch        = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 3 );
		$configuration = new ManagedReleaseConfiguration( 'example', 'example.php', 'prerelease' );
		[ $registrar ] = $this->native_plugin_registrar( $branch );
		$offers        = (object) array( 'response' => array( self::NATIVE_PLUGIN => (object) array( 'new_version' => '1.0.0' ) ) );

		self::assertNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( clone $offers )->response );
		self::assertTrue( $registrar->admit_switch( 'plugin', $branch, $configuration, 7 ) );
		self::assertNotNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		self::assertFalse( $registrar->admit_switch( 'plugin', $branch, $configuration, 7 ) );
		self::assertArrayHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( clone $offers )->response );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		self::assertNotSame( '', $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN ) );
	}

	public function test_switch_refuses_a_deferred_target_and_leaves_its_refusal_fence(): void {
		$package                   = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		[ $registrar, , $updater ] = $this->native_plugin_registrar( $package );
		$updater->replace_diagnostics( array( 'state' => 'inactive' ) );
		self::assertFalse( $registrar->admit_switch( 'plugin', $package, new ManagedReleaseConfiguration( 'example', 'example.php' ), 7 ) );
		self::assertNotNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );
		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
	}

	public function test_branch_attempt_blocks_switch_registration_and_native_custody(): void {
		$GLOBALS['ran_booster_storage_test_options'] = array();
		$database                                    = new \RAN\Tests\RepositoryProvider\SelectionContextDatabase();
		$attempts                                    = new DeploymentAttemptRepository( $database, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( Database::class ) );
		$package                                     = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$request                                     = new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 7, installed_identifier: 'example/other.php', adoption_token: (string) \RAN\AdoptionIdentity::of( $package ) );
		$row                    = (object) array(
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
		$configuration          = new ManagedReleaseConfiguration( 'example', 'example.php' );
		[ $registrar, $lock ]   = $this->native_plugin_registrar( $package, attempts: $attempts );
		$database->attempt_rows = array( $row );
		self::assertFalse( $registrar->admit_switch( 'plugin', $package, $configuration, 7 ) );
		self::assertNull( $registrar->target( 'plugin', self::NATIVE_PLUGIN ) );

		$database->attempt_rows = array();
		self::assertTrue( $registrar->admit_switch( 'plugin', $package, $configuration, 7 ) );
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

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_switch_owns_one_lock_before_unpack_and_releases_only_its_invocation(): void {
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
	}

	public function test_switch_permit_refuses_release_subdirectory_and_reserved_packages(): void {
		$configuration = new ManagedReleaseConfiguration( 'example', 'example.php' );
		foreach ( array(
			'release'      => $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ),
			'subdirectory' => $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, subdirectory: 'packages/example' ),
			'reserved'     => $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH ),
		) as $case => $package ) {
			[ $registrar ] = $this->native_plugin_registrar( $package );
			if ( 'reserved' === $case ) {
				$registrar->reserve_core_self_update_target( self::NATIVE_PLUGIN );
			}
			self::assertFalse( $registrar->admit_switch( 'plugin', $package, $configuration, 7 ), $case );
		}
	}

	public function test_withdrawn_or_changed_switch_refuses_the_download_and_the_offer(): void {
		$branch        = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 3 );
		$changed       = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 4 );
		$configuration = new ManagedReleaseConfiguration( 'example', 'example.php' );
		$offers        = (object) array( 'response' => array( self::NATIVE_PLUGIN => (object) array( 'new_version' => '1.0.0' ) ) );

		[ $registrar ] = $this->native_plugin_registrar( $branch );
		self::assertTrue( $registrar->admit_switch( 'plugin', $branch, $configuration, 7 ) );
		$registrar->withdraw_switch( 'plugin', self::NATIVE_PLUGIN );
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( clone $offers )->response );
		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );

		$current       = $branch;
		[ $registrar ] = $this->native_plugin_registrar(
			$branch,
			static function () use ( &$current ): Package {
				return $current;
			}
		);
		self::assertTrue( $registrar->admit_switch( 'plugin', $branch, $configuration, 7 ) );
		$current = $changed;
		self::assertArrayNotHasKey( self::NATIVE_PLUGIN, $registrar->suppress_unauthorized_plugin_offers( clone $offers )->response );
		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
	}

	public function test_switch_source_changes_only_with_verified_native_completion(): void {
		$configuration = new ManagedReleaseConfiguration( 'example', 'example.php', 'prerelease' );
		foreach ( array( 'verified_success', 'uncertain' ) as $outcome ) {
			$branch                         = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::AUTOMATIC, source: PackageSource::BRANCH, source_revision: 3 );
			[ $registrar, $lock, , $store ] = $this->native_plugin_registrar( $branch );
			self::assertTrue( $registrar->admit_switch( 'plugin', $branch, $configuration, 7 ) );
			self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
			self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
			$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
			self::assertSame( array(), $store->transitions );
			$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, $outcome );
			self::assertSame( array( '1700000002' ), $lock->releases );
			if ( 'uncertain' === $outcome ) {
				self::assertSame( array(), $store->transitions );
				$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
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
						'adoption_token'    => (string) \RAN\AdoptionIdentity::of( $branch ),
						'branch'            => null,
					),
				),
				$store->transitions
			);
			// The permit ends with the request's one completion.
			$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		}
	}

	public function test_switch_completion_releases_manual_lock_and_keeps_branch_source_when_commit_fails(): void {
		$configuration                  = new ManagedReleaseConfiguration( 'example', 'example.php', 'prerelease' );
		$branch                         = $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH, source_revision: 3 );
		[ $registrar, $lock, , $store ] = $this->native_plugin_registrar( $branch );
		self::assertTrue( $registrar->admit_switch( 'plugin', $branch, $configuration, 7 ) );
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );

		$store->transition_failure = new \RuntimeException( 'Source commit failed.' );
		$lock->release_succeeds    = false;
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
		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_enable_installs_the_confirmed_release_without_selecting_the_newest_again(): void {
		$expected_action                       = 'ran-booster-release-tracking-enable-plugin-example/example.php-1-gh:123456789:11111111-1111-4111-8111-111111111111';
		$installs                              = array();
		[ $facade, $store, $registrar, $lock ] = $this->switch_facade(
			static function ( string $type, string $identifier, string $identity, string $tag, bool $allow_older, string $version ) use ( &$installs ): string {
				$installs[] = array( $type, $identifier, $identity, $tag, $allow_older, $version );

				return 'installed';
			},
			static fn ( string $nonce, string $action ): bool => 'valid' === $nonce && $expected_action === $action
		);

		self::assertSame( $expected_action, $facade->nonce_action( 'enable', 'plugin', 'example/example.php', 1 ) );
		$denied = $facade->enable( 'plugin', 'example/example.php', 1, 'prerelease', 'wrong' );
		self::assertSame( 'forbidden', $denied->code() );
		self::assertCount( 0, $installs );

		$stale = $facade->enable(
			'plugin',
			'example/example.php',
			1,
			'prerelease',
			'valid',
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
			'example/example.php',
			1,
			'prerelease',
			'valid',
			confirmed_release: array(
				'identity' => '99',
				'tag'      => 'v1.0.0',
				'version'  => '1.0.0',
			)
		);
		self::assertTrue( $result->successful() );
		self::assertSame( 'release_enabled', $result->code() );
		self::assertSame( array( array( 'plugin', 'example/example.php', '99', 'v1.0.0', false, '1.0.0' ) ), $installs );
		// The injected updater stands in for the native completion that owns the source write.
		self::assertCount( 0, $store->transitions );
		self::assertSame( 0, $lock->acquires );
		self::assertNotNull( $registrar->target( 'plugin', 'example/example.php' ) );
		self::assertCount( 0, $this->shutdown_rechecks() );
	}

	/** @return iterable<string, array{string, string}> */
	public static function clean_refused_switches(): iterable {
		yield 'older release' => array( 'release_older', 'release_older' );
		yield 'updates off' => array( 'policy_disabled', 'policy_disabled' );
		yield 'forced off' => array( 'policy_forced_off', 'policy_forced_off' );
		yield 'updater refusal' => array( 'candidate_not_eligible', 'release_unavailable' );
		yield 'older updater copy' => array( 'unsupported', 'service_unavailable' );
		yield 'updater busy' => array( 'runtime_busy', 'service_unavailable' );
		yield 'confirmation changed' => array( 'confirmation_changed', 'release_selection_changed' );
		yield 'pre-install refusal' => array( 'refused', 'switch_refused' );
	}

	#[DataProvider( 'clean_refused_switches' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_clean_refused_switch_withdraws_without_invalidating_unrelated_offers( string $install, string $code ): void {
		$invalidated                    = array();
		[ $facade, $store, $registrar ] = $this->switch_facade(
			static fn (): string => $install,
			invalidate_native: static function ( string $type, string $identifier = '' ) use ( &$invalidated ): void {
				$invalidated[] = array( $type, $identifier );
			}
		);

		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
		self::assertFalse( $result->successful() );
		self::assertSame( $code, $result->code() );
		self::assertSame( array(), $store->transitions );
		self::assertSame( array(), $invalidated );
		self::assertSame( array(), $this->shutdown_rechecks() );
		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
	}

	/** @return iterable<string, array{string, string}> */
	public static function failed_or_uncertain_switches(): iterable {
		yield 'install failed' => array( 'failed', 'wordpress_failed' );
		yield 'install uncertain' => array( 'uncertain', 'management_state_uncertain' );
	}

	#[DataProvider( 'failed_or_uncertain_switches' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_failed_or_uncertain_switch_schedules_single_target_invalidation_at_shutdown( string $install, string $code ): void {
		$invalidated                    = array();
		[ $facade, $store, $registrar ] = $this->switch_facade(
			static fn (): string => $install,
			invalidate_native: static function ( string $type, string $identifier = '' ) use ( &$invalidated ): void {
				$invalidated[] = array( $type, $identifier );
			}
		);

		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
		self::assertFalse( $result->successful() );
		self::assertSame( $code, $result->code() );
		self::assertSame( array(), $store->transitions );
		self::assertSame( array(), $invalidated );
		$rechecks = $this->shutdown_rechecks();
		self::assertCount( 1, $rechecks );
		self::assertSame( PHP_INT_MAX - 1, $rechecks[0]['priority'] );
		( $rechecks[0]['callback'] )();
		self::assertSame( array( array( 'plugin', 'example/example.php' ) ), $invalidated );
		if ( 'failed' === $install ) {
			$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_throw_during_the_install_leaves_the_source_to_shutdown_verification(): void {
		[ $facade, $store, $registrar ] = $this->switch_facade(
			static function (): string {
				throw new \RuntimeException( 'A hook threw after the upgrader ran.' );
			}
		);

		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
		self::assertFalse( $result->successful() );
		self::assertSame( 'management_state_uncertain', $result->code() );
		self::assertSame( array(), $store->transitions );
		self::assertCount( 1, $this->shutdown_rechecks() );
		// The permit stays: WordPress may have installed, and only a verified install commits the source.
		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
	}

	/** @return iterable<string, array{mixed, string}> */
	public static function exact_install_answers(): iterable {
		yield 'older updater copy' => array( null, 'service_unavailable' );
		yield 'refusal' => array(
			array(
				'status'               => 'refused',
				'code'                 => 'release_older',
				'finalization_pending' => false,
			),
			'release_older',
		);
		yield 'verified pre-install refusal' => array(
			array(
				'status'               => 'refused',
				'code'                 => 'candidate_not_eligible',
				'finalization_pending' => false,
			),
			'switch_refused',
		);
		yield 'refusal spelled as an outcome' => array(
			array(
				'status' => 'refused',
				'code'   => 'installed',
			),
			'service_unavailable',
		);
		foreach ( array( 'not_applicable', 'failed', null ) as $host ) {
			yield 'unconfirmed host ' . ( $host ?? 'missing' ) => array(
				array(
					'status'               => 'installed',
					'code'                 => 'update_completed',
					'finalization_pending' => false,
					'finalization'         => array(
						'commit'          => 'completed',
						'host_completion' => $host,
					),
				),
				'management_state_uncertain',
			);
		}
		yield 'shutdown pending' => array(
			array(
				'status'               => 'pending',
				'code'                 => 'backup_restore_pending',
				'finalization_pending' => true,
			),
			'management_state_uncertain',
		);
		yield 'host callback threw' => array(
			array(
				'status' => 'failed',
				'code'   => 'host_completion_failed',
			),
			'management_state_uncertain',
		);
	}

	#[DataProvider( 'exact_install_answers' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_default_install_requires_finalized_host_completion( mixed $answer, string $code ): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'      => array(),
			'transients' => array(),
			'answer'     => $answer,
		);
		[ $facade, $store ]                     = $this->switch_facade( null );

		$result = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
		self::assertFalse( $result->successful() );
		self::assertSame( $code, $result->code() );
		self::assertSame( array(), $store->transitions );
		// One exact-install call, with its listed version and downgrade consent.
		self::assertSame( array( array( 'ran_wp_release_updater_install_exact_release_v1', null, 'plugin', 'example/example.php', '101', 'v2.0.0', '2.0.0', false ) ), $GLOBALS['ran_booster_read_only_check']['calls'] );
	}

	/** @return array<string,array{string,string}> */
	public static function late_confirmation_cleanup(): array {
		return array(
			'clean'  => array( 'clean', 'release_selection_changed' ),
			'failed' => array( 'failed', 'management_state_uncertain' ),
		);
	}

	#[DataProvider( 'late_confirmation_cleanup' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_switch_surfaces_late_confirmation_change_after_verified_cleanup( string $cleanup, string $expected ): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'  => array(),
			'answer' => array(
				'status'               => 'failed',
				'code'                 => 'confirmation_changed',
				'finalization_pending' => false,
				'finalization'         => array(
					'commit'          => 'not_attempted',
					'host_completion' => 'completed',
					'lease'           => 'released',
					'archive_cleanup' => $cleanup,
				),
			),
		);
		[ $facade, $store ]                     = $this->switch_facade( null );
		$result                                 = $facade->enable(
			'plugin',
			'example/example.php',
			1,
			'stable',
			'valid',
			confirmed_release: array(
				'identity'          => '101',
				'tag'               => 'v2.0.0',
				'version'           => '2.0.0',
				'installed_version' => '1.0.0',
				'confirmation'      => array(
					'artifact_identity' => '77',
					'artifact_sha256'   => str_repeat( 'a', 64 ),
					'installed_version' => '1.0.0',
				),
			)
		);
		self::assertSame( $expected, $result->code() );
		self::assertSame( array(), $store->transitions );
		self::assertSame( array( 'ran_wp_release_updater_install_confirmed_release_v1' ), array_column( $GLOBALS['ran_booster_read_only_check']['calls'], 0 ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_confirmed_install_rechecks_chosen_permission_under_lock_and_reports_replaced_assets(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		[ $registrar, $lock ]                   = $this->native_plugin_registrar( $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL ) );
		$allowed                                = true;
		$confirmation                           = array(
			'artifact_identity' => '77',
			'artifact_sha256'   => str_repeat( 'a', 64 ),
			'installed_version' => '1.0.0',
		);
		$GLOBALS['ran_booster_read_only_check'] = array(
			'calls'  => array(),
			'answer' => function () use ( $registrar, &$allowed ): array {
				self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
				$allowed = false;
				$this->assert_native_authority_error( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
				return array(
					'status'               => 'refused',
					'code'                 => 'confirmation_changed',
					'finalization_pending' => false,
				);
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
		self::assertSame( array( array( 'ran_wp_release_updater_install_confirmed_release_v1', null, 'plugin', self::NATIVE_PLUGIN, '101', 'v2.0.0', '2.0.0', false, $confirmation ) ), $GLOBALS['ran_booster_read_only_check']['calls'] );
	}

	/** @return iterable<string, array{string}> */
	public static function unfinished_switches(): iterable {
		yield 'install failed' => array( 'failed' );
		yield 'updater refused' => array( 'release_older' );
	}

	#[DataProvider( 'unfinished_switches' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_unfinished_switch_blocks_a_second_attempt_in_its_request_and_leaves_the_next_request_clean( string $install ): void {
		$installs                       = 0;
		[ $facade, $store, $registrar ] = $this->switch_facade(
			static function () use ( &$installs, $install ): string {
				++$installs;

				return $install;
			}
		);
		self::assertFalse( $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' )->successful() );
		$again = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
		self::assertFalse( $again->successful() );
		self::assertSame( 'release_unavailable', $again->code() );
		self::assertSame( 1, $installs );
		$this->assert_native_authority_error( $registrar->authorize_native_download( false, 'package.zip', new \stdClass(), self::NATIVE_EXTRA ) );
		self::assertSame( array(), $store->transitions );

		// Nothing about the switch is stored, so the next request admits it again.
		[ $next ] = $this->switch_facade(
			static function () use ( &$installs ): string {
				++$installs;

				return 'installed';
			},
			store: $store
		);
		self::assertSame( 'release_enabled', $next->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' )->code() );
		self::assertSame( 2, $installs );
	}

	public function test_returning_to_branch_fails_closed_when_native_release_target_is_registered(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( 'example/example.php' => $package ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$store     = new RuntimeReleaseStore(
			array(
				"plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ),
			)
		);
		$provider  = new class() extends \stdClass implements RepositoryProvider, RepositoryReleaseSupport {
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

			public function list_release_candidates( string $package_type, RepositoryReference $repository, string $channel ): RepositoryReleaseCandidateList {
				unset( $package_type, $repository, $channel );
				return new RepositoryReleaseCandidateList( array() );
			}

			public function inspect_release( string $package_type, RepositoryReference $repository, string $provider_release_id, string $tag, string $channel ): RepositoryReleaseInspection {
				unset( $package_type, $repository, $provider_release_id, $tag, $channel );
				throw RepositoryReleaseRejected::for_reason( 'no_releases' );
			}

			public function acquire_release( string $package_type, RepositoryReference $repository, string $provider_release_id, string $tag, string $expected_fingerprint, string $channel ): RepositoryReleaseArtifact {
				unset( $package_type, $repository, $provider_release_id, $tag, $expected_fingerprint, $channel );
				throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
			}

			public function acquire_release_one_shot( string $package_type, RepositoryReference $repository, string $provider_release_id, string $tag, string $channel ): RepositoryReleaseOneShotAcquisition {
				unset( $package_type, $repository, $provider_release_id, $tag, $channel );
				throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
			}

			public function has_registered_native_target( string $package_type, string $installed_identifier ): bool {
				unset( $package_type, $installed_identifier );
				return false;
			}

			public function create_native_target(
				string $package_type,
				RepositoryReference $repository,
				string $metadata_file,
				string $package_root,
				string $installed_identifier,
				string $channel,
				string $deployment_policy
			): RepositoryReleaseNativeTarget {
				return new RuntimeUpdaterFacade(
					array(
						'targetType'        => $package_type,
						'repository'        => $repository,
						'plugin_file'       => $metadata_file,
						'pluginSlug'        => $package_root,
						'installedIdentity' => $installed_identifier,
						'channel'           => $channel,
						'autoUpdatePolicy'  => $deployment_policy,
					)
				);
			}
		};
		$providers = new ProviderRegistry( array( $provider ) );
		$providers->seal();
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$providers
		);
		$registrar->register();
		$target = $registrar->target( 'plugin', 'example/example.php' );
		self::assertInstanceOf( RuntimeUpdaterFacade::class, $target );
		$invalidated = array();
		$lock        = new RuntimeUpdaterLock();
		$facade      = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$providers,
			static fn (): bool => true,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true,
			invalidate_native: static function ( string $type ) use ( &$invalidated ): void {
				$invalidated[] = $type;
			}
		);

		$result = $facade->return_to_branch( 'plugin', 'example/example.php', 1, 'nonce' );

		self::assertFalse( $result->successful() );
		self::assertSame( 'branch_switch_unavailable', $result->code() );
		self::assertSame( array(), $store->transitions );
		self::assertSame( array(), $invalidated );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_changing_release_channel_uses_same_source_cas_and_only_invalidates_native_state(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::AUTOMATIC
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( 'example/example.php' => $package ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$store     = new RuntimeReleaseStore(
			array(
				"plugin\0example/example.php" => new ManagedReleaseConfiguration(
					'example',
					'example.php',
					'prerelease'
				),
			)
		);
		$registrar = $this->registrar(
			$plugins,
			$themes,
			$store,
			new RuntimeUpdaterLock(),
			$this->release_metadata_registry(
				target_factory: static fn ( mixed ...$options ): object => new RuntimeUpdaterFacade( $options )
			)
		);
		$registrar->register();
		$invalidated    = array();
		$expected_nonce = 'ran-booster-release-tracking-change_channel-plugin-example/example.php-1-gh:123456789:11111111-1111-4111-8111-111111111111';
		$lock           = new RuntimeUpdaterLock();
		$facade         = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$this->release_metadata_registry(),
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool =>
				'valid' === $nonce && $expected_nonce === $action,
			invalidate_native: static function ( string $type, string $identifier = '' ) use ( &$invalidated ): void {
				$invalidated[] = array( $type, $identifier );
			},
			metadata_eligible: static fn (): bool => true
		);

		self::assertSame( 'prerelease', $facade->status( 'plugin', 'example/example.php' )->channel() );
		$result = $facade->change_channel(
			'plugin',
			'example/example.php',
			1,
			'stable',
			'valid'
		);

		self::assertTrue( $result->successful() );
		self::assertSame( 'release_channel_changed', $result->code() );
		$expected_user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		self::assertSame(
			array(
				array(
					'type'              => 'plugin',
					'identifier'        => 'example/example.php',
					'expected_revision' => 1,
					'channel'           => 'stable',
					'user_id'           => $expected_user_id,
					'adoption_token'    => 'gh:123456789:11111111-1111-4111-8111-111111111111',
				),
			),
			$store->channel_changes
		);
		self::assertSame( array( array( 'plugin', 'example/example.php' ) ), $invalidated );
		$target = $registrar->target( 'plugin', 'example/example.php' );
		self::assertInstanceOf( RuntimeUpdaterFacade::class, $target );
		self::assertSame( 0, $target->refreshes() );
		self::assertSame( array(), $store->transitions );
		self::assertSame( 1, $lock->acquires );
		self::assertSame( array( '1700000002' ), $lock->releases );

		$store->channel_change_failure = new ManagedReleaseSubdirectoryNotSupported();
		$store->replace_configuration(
			'plugin',
			'example/example.php',
			new ManagedReleaseConfiguration( 'example', 'example.php', 'stable' )
		);
		$preview_rejected = $facade->change_channel( 'plugin', 'example/example.php', 1, 'prerelease', 'valid' );
		self::assertFalse( $preview_rejected->successful() );
		self::assertSame( 'subdirectory_not_supported', $preview_rejected->code() );
		$store->replace_configuration(
			'plugin',
			'example/example.php',
			new ManagedReleaseConfiguration( 'example', 'example.php', 'prerelease' )
		);
		$stable_rejected = $facade->change_channel( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
		self::assertFalse( $stable_rejected->successful() );
		self::assertSame( 'subdirectory_not_supported', $stable_rejected->code() );
		self::assertCount( 1, $store->channel_changes );
		$store->channel_change_failure = null;

		$store->channel_change_failure = new ManagedReleaseRepositorySourceUnavailable();
		$unavailable                   = $facade->change_channel( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
		self::assertFalse( $unavailable->successful() );
		self::assertSame( 'release_unavailable', $unavailable->code() );
		self::assertCount( 1, $store->channel_changes );
		$store->channel_change_failure = null;

		$lock->release_succeeds = false;
		$release_failed         = $facade->change_channel(
			'plugin',
			'example/example.php',
			1,
			'stable',
			'valid'
		);
		// Lock release failure leaves auto_updater.lock occupied and must fail closed as uncertain.
		self::assertFalse( $release_failed->successful() );
		self::assertSame( 'management_state_uncertain', $release_failed->code() );
		self::assertCount( 2, $store->channel_changes );
		self::assertSame( 5, $lock->acquires );
		self::assertSame( array( '1700000002', '1700000002', '1700000002', '1700000002', '1700000002' ), $lock->releases );

		$store->replace_configuration(
			'plugin',
			'example/example.php',
			new ManagedReleaseConfiguration( 'example', 'example.php', 'prerelease' )
		);
		$lock->release_succeeds = true;
		$lock->on_release       = static function (): void {
			throw new \RuntimeException( 'lock release threw' );
		};
		$release_threw          = $facade->change_channel(
			'plugin',
			'example/example.php',
			1,
			'stable',
			'valid'
		);
		self::assertFalse( $release_threw->successful() );
		self::assertSame( 'management_state_uncertain', $release_threw->code() );
		$lock->on_release = null;
		self::assertCount( 3, $store->channel_changes );
		self::assertSame( 6, $lock->acquires );

		$invalid = $facade->change_channel(
			'plugin',
			'example/example.php',
			1,
			'preview',
			'valid'
		);
		self::assertFalse( $invalid->successful() );
		self::assertSame( 'forbidden', $invalid->code() );
		self::assertCount( 3, $store->channel_changes );
	}

	public function test_changing_to_current_release_channel_is_anoop_but_stale_revision_still_fails(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( 'example/example.php' => $package ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$store       = new RuntimeReleaseStore(
			array(
				"plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ),
			)
		);
		$lock        = new RuntimeUpdaterLock();
		$invalidated = array();
		$registrar   = $this->registrar(
			$plugins,
			$themes,
			$store,
			$lock,
			$this->release_metadata_registry()
		);
		$facade      = $this->facade(
			$plugins,
			$themes,
			$store,
			$registrar,
			$lock,
			$this->release_metadata_registry(),
			static fn (): bool => true,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true,
			invalidate_native: static function ( string $type ) use ( &$invalidated ): void {
				$invalidated[] = $type;
			}
		);

		$current = $facade->change_channel( 'plugin', 'example/example.php', 1, 'stable', 'valid' );

		self::assertTrue( $current->successful() );
		self::assertSame( 'release_channel_current', $current->code() );
		self::assertSame( 'Stable is already the active release track. No settings were changed.', $current->message() );
		self::assertSame( array(), $store->channel_changes );
		self::assertSame( array(), $invalidated );
		self::assertSame( 0, $lock->acquires );

		$stale = $facade->change_channel( 'plugin', 'example/example.php', 2, 'prerelease', 'valid' );

		self::assertFalse( $stale->successful() );
		self::assertSame( 'source_changed', $stale->code() );
		self::assertStringContainsString( 'Refresh this browser page', $stale->message() );
		self::assertSame( array(), $store->channel_changes );
		self::assertSame( array(), $invalidated );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_recreated_native_adoption_rejects_registration_and_pending_download_for_both_types(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( false, true ) as $download_started ) {
				$this->repository_rows = array();
				$identifier            = 'plugin' === $type ? self::NATIVE_PLUGIN : 'example-theme';
				$registered            = $this->package( $type, $identifier, 'example', DeploymentPolicy::MANUAL );
				$replacement           = $this->package( $type, $identifier, 'example', DeploymentPolicy::MANUAL, uuid: '22222222-2222-4222-8222-222222222222' );
				$live                  = $registered;
				$plugins               = $this->createStub( PluginRepository::class );
				$themes                = $this->createStub( ThemeRepository::class );
				$plugins->method( 'all_deployment_plugins' )->willReturn( 'plugin' === $type ? array( $identifier => $registered ) : array() );
				$themes->method( 'all_deployment_themes' )->willReturn( 'theme' === $type ? array( $identifier => $registered ) : array() );
				$read = static function () use ( &$live ): Package {
					return $live;
				};
				$plugins->method( 'booster_plugin_from_file' )->willReturnCallback( $read );
				$themes->method( 'booster_theme_from_stylesheet' )->willReturnCallback( $read );
				$store     = new RuntimeReleaseStore( array( $type . "\0" . $identifier => new ManagedReleaseConfiguration( 'plugin' === $type ? 'example' : 'example-theme', 'plugin' === $type ? 'example.php' : 'style.css' ) ) );
				$lock      = new RuntimeUpdaterLock();
				$registrar = $this->registrar( $plugins, $themes, $store, $lock, $this->release_metadata_registry() );
				$registrar->register();
				$extra = array(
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
		}
	}

	public function test_recreated_adoption_rejects_old_release_settings_forms_and_replacement_during_authorization(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( PackageSource::BRANCH, PackageSource::RELEASE_ASSET ) as $source ) {
				foreach ( array( false, true ) as $replace_after_nonce ) {
					$this->repository_rows = array();
					$identifier            = 'plugin' === $type ? self::NATIVE_PLUGIN : 'example-theme';
					$old                   = $this->package( $type, $identifier, 'example', DeploymentPolicy::MANUAL, source: $source );
					$new                   = $this->package( $type, $identifier, 'example', DeploymentPolicy::MANUAL, source: $source, uuid: '22222222-2222-4222-8222-222222222222' );
					$live                  = $old;
					$plugins               = $this->createStub( PluginRepository::class );
					$themes                = $this->createStub( ThemeRepository::class );
					$read                  = static function () use ( &$live ): Package {
						return $live;
					};
					$plugins->method( 'booster_plugin_from_file' )->willReturnCallback( $read );
					$themes->method( 'booster_theme_from_stylesheet' )->willReturnCallback( $read );
					$store     = new RuntimeReleaseStore( array( $type . "\0" . $identifier => new ManagedReleaseConfiguration( 'plugin' === $type ? 'example' : 'example-theme', 'plugin' === $type ? 'example.php' : 'style.css' ) ) );
					$lock      = new RuntimeUpdaterLock();
					$providers = $this->release_metadata_registry();
					$facade    = $this->facade(
						$plugins,
						$themes,
						$store,
						$this->registrar( $plugins, $themes, $store, $lock, $providers ),
						$lock,
						$providers,
						static fn (): bool => true,
						static function ( string $nonce, string $action ) use ( &$live, $new, $replace_after_nonce ): bool {
							$valid = $nonce === $action;
							if ( $valid && $replace_after_nonce ) {
								$live = $new;
							}
							return $valid;
						},
						metadata_eligible: static fn (): bool => true
					);
					$operation = PackageSource::BRANCH === $source ? 'enable' : 'return_to_branch';
					$nonce     = $facade->nonce_action( $operation, $type, $identifier, 1 );
					$run       = static fn () => PackageSource::BRANCH === $source
					? $facade->enable( $type, $identifier, 1, 'stable', $nonce )
					: $facade->return_to_branch( $type, $identifier, 1, $nonce );
					$live      = $replace_after_nonce ? $old : $new;
					self::assertSame( $replace_after_nonce ? 'source_changed' : 'forbidden', $run()->code() );
					self::assertSame( array(), $store->transitions );
				}
			}
		}
	}
}
