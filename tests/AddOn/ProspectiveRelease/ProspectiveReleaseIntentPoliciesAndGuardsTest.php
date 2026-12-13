<?php
/**
 * Unit tests for prospective release install intents, policies, lock reclamation, maintenance/local guards, typed internal operations, and activity rows.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Activity\ActivityStore;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\Deployment\DeploymentPolicy;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionFailure;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionResult;
use RuntimeException;

final class ProspectiveReleaseIntentPoliciesAndGuardsTest extends NativeProspectiveReleaseFacadeTestCase {

	public function test_disabled_initial_install_preserves_plugin_and_theme_identity(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$plugins  = new ProspectivePluginRepository();
			$executor = new ProspectiveExecutor();
			$themes   = $this->createMock( ThemeRepository::class );
			$theme    = $this->createPartialMock( \RAN\Theme::class, array( 'get_identifier', 'get_version' ) );
			$theme->method( 'get_identifier' )->willReturn( 'example' );
			$theme->method( 'get_version' )->willReturn( '1.2.3' );
			$themes->method( 'is_installed' )->willReturnCallback( static fn (): bool => $executor->install_calls > 0 );
			$themes->method( 'has_management_record' )->willReturn( false );
			$themes->method( 'installed_theme_from_stylesheet' )->willReturn( $theme );
			$themes->expects( 'theme' === $type ? self::once() : self::never() )->method( 'adopt_release' )->willReturnCallback(
				static function ( \RAN\Theme $package, ManagedReleaseConfiguration $configuration, int $user_id ): PackageMutationResult {
					self::assertSame( DeploymentPolicy::DISABLED, $package->get_deployment_policy() );
					self::assertSame( 'example', $package->get_identifier() );
					self::assertSame( 'style.css', $configuration->metadata_file() );
					self::assertSame( 7, $user_id );
					return PackageMutationResult::changed( PackageStorageOperation::INSERT );
				}
			);
			$facade = $this->facade( $plugins, $executor, themes: $themes, updater_lock: $lock = new ProspectiveUpdaterLock() );
			$this->set_ready_release( 'theme' === $type ? 'style.css' : 'example.php' );
			$identifier = 'theme' === $type ? 'example' : 'example/example.php';
			$result     = $facade->install( $type, $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', $identifier, DeploymentPolicy::DISABLED );
			self::assertTrue( $result->successful() );
			self::assertSame( 1, $lock->token_reads );
			self::assertSame( $identifier, $result->data()['identifier'] );
			self::assertSame( 1, $executor->install_calls );
			if ( 'plugin' === $type ) {
				self::assertSame( DeploymentPolicy::DISABLED, $plugins->adopted_package?->get_deployment_policy() );
			}
			self::assertFileDoesNotExist( (string) $this->artifact_path );
		}
	}

	public function test_requested_identity_mismatch_discards_before_lock_or_mutation(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$lock     = new ProspectiveUpdaterLock();
		$facade   = $this->facade( $plugins, $executor, updater_lock: $lock );
		$this->set_ready_release();
		$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', 'other/other.php', DeploymentPolicy::DISABLED );
		self::assertSame( 'package_identity_mismatch', $result->code() );
		self::assertSame( 0, $lock->acquire_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertSame( 0, $this->acquisition?->handoff_calls );
		self::assertSame( 1, $this->acquisition->discard_calls );
		$this->set_ready_release();
		self::assertNotNull( $this->acquisition );
		$this->acquisition->discard_result = false;
		$failed_cleanup                    = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', 'other/other.php', DeploymentPolicy::DISABLED );
		self::assertSame( 'installation_cleanup_failed', $failed_cleanup->code() );
		self::assertSame( 0, $executor->install_calls );
	}

	public function test_acquired_identity_mismatch_is_discarded_before_lock_or_handoff(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$lock     = new ProspectiveUpdaterLock();
		$facade   = $this->facade( $plugins, $executor, updater_lock: $lock );
		foreach ( array( 'Example/example.php', 'different/example.php', str_repeat( 'a', 151 ) . '/' . str_repeat( 'b', 100 ) . '.php' ) as $identity ) {
			$this->set_ready_release();
			$acquisition = $this->acquisition;
			self::assertNotNull( $acquisition );
			$acquisition->identifier_override = $identity;
			$result                           = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertSame( 'package_identity_mismatch', $result->code() );
			self::assertSame( 0, $lock->acquire_calls );
			self::assertSame( 0, $executor->install_calls );
			self::assertSame( 0, $acquisition->handoff_calls );
			self::assertSame( 1, $acquisition->discard_calls );
		}
	}

	public function test_install_intent_nonce_changes_and_invalid_intent_refuses_before_provider_reads(): void {
		$facade = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor() );
		$manual = $facade->nonce_action( 'install', 'plugin', 'example/example.php' );
		self::assertNotSame( $manual, $facade->nonce_action( 'install', 'plugin', 'example/example.php', DeploymentPolicy::DISABLED ) );
		self::assertNotSame( $manual, $facade->nonce_action( 'install', 'plugin', 'example/example.php', DeploymentPolicy::AUTOMATIC ) );
		self::assertNotSame(
			$facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::MANUAL ),
			$facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::DISABLED )
		);
		self::assertNotSame(
			$facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::MANUAL ),
			$facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::AUTOMATIC )
		);
		self::assertNotSame(
			$facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::DISABLED ),
			$facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::AUTOMATIC )
		);
		self::assertNotSame( $manual, $facade->nonce_action( 'install', 'plugin', 'other/other.php' ) );
		$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', '../bad.php', DeploymentPolicy::DISABLED );
		self::assertSame( 'forbidden', $result->code() );
		self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls );
		self::assertSame( 0, ProspectiveRepositoryProvider::$acquisition_calls );
		$this->expectException( \InvalidArgumentException::class );
		$facade->nonce_action( 'inspect', 'plugin', 'example/example.php', DeploymentPolicy::DISABLED );
	}

	public function test_prospective_install_persists_disabled_and_automatic_policies_with_null_identifier_and_rejects_mismatched_policy_nonce(): void {
		foreach ( array( DeploymentPolicy::DISABLED, DeploymentPolicy::AUTOMATIC ) as $policy ) {
			$plugins         = new ProspectivePluginRepository();
			$executor        = new ProspectiveExecutor();
			$expected_action = '';
			$facade          = $this->facade(
				$plugins,
				$executor,
				verify_nonce: static function ( string $nonce, string $action ) use ( &$expected_action ): bool {
					return 'valid-nonce' === $nonce && $action === $expected_action;
				}
			);
			$expected_action = $facade->nonce_action( 'install', 'plugin', null, $policy );
			$this->set_ready_release();
			$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', null, $policy );
			self::assertTrue( $result->successful(), $policy->value );
			self::assertSame( 'installed', $result->code(), $policy->value );
			self::assertSame( $policy, $plugins->adopted_package?->get_deployment_policy() );
			self::assertSame( 1, $executor->install_calls );

			// Submitting the nonce minted for $policy under a different policy is refused before provider reads.
			$other_policy   = DeploymentPolicy::DISABLED === $policy ? DeploymentPolicy::AUTOMATIC : DeploymentPolicy::DISABLED;
			$resolve_before = ProspectiveRepositoryProvider::$resolve_calls;
			$acquire_before = ProspectiveRepositoryProvider::$acquisition_calls;
			$mismatched     = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', null, $other_policy );
			self::assertSame( 'forbidden', $mismatched->code() );
			self::assertSame( $resolve_before, ProspectiveRepositoryProvider::$resolve_calls );
			self::assertSame( $acquire_before, ProspectiveRepositoryProvider::$acquisition_calls );
		}
	}

	public function test_install_intent_bounds_complete_plugin_identifier(): void {
		$facade = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor() );
		foreach ( array( 195, 255 ) as $length ) {
			$identity = 195 === $length ? str_repeat( 'A', 100 ) . '/' . str_repeat( 'b', 90 ) . '.php' : str_repeat( 'A', 150 ) . '/' . str_repeat( 'b', 100 ) . '.php';
			self::assertSame( $length, strlen( $identity ) );
			self::assertNotSame( '', $facade->nonce_action( 'install', 'plugin', $identity, DeploymentPolicy::MANUAL ) );
		}
		$this->expectException( \InvalidArgumentException::class );
		$facade->nonce_action( 'install', 'plugin', str_repeat( 'A', 151 ) . '/' . str_repeat( 'b', 100 ) . '.php', DeploymentPolicy::MANUAL );
	}

	public function test_changed_install_intent_nonce_refuses_before_repository_resolution(): void {
		$expected_action = '';
		$facade          = $this->facade(
			new ProspectivePluginRepository(),
			new ProspectiveExecutor(),
			verify_nonce: static function ( string $nonce, string $action ) use ( &$expected_action ): bool {
				return 'valid-nonce' === $nonce && $action === $expected_action;
			}
		);
		$expected_action = $facade->nonce_action( 'install', 'plugin', 'example/example.php', DeploymentPolicy::DISABLED );
		foreach ( array( array( 'other/other.php', DeploymentPolicy::DISABLED ), array( 'example/example.php', DeploymentPolicy::MANUAL ) ) as [$identifier, $policy] ) {
			$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', $identifier, $policy );
			self::assertSame( 'forbidden', $result->code() );
		}
		self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls );
		self::assertSame( 0, ProspectiveRepositoryProvider::$acquisition_calls );
	}

	public function test_install_refuses_without_reclaiming_or_releasing_held_updater_lock(): void {
		$plugins         = new ProspectivePluginRepository();
		$executor        = new ProspectiveExecutor();
		$lock            = new ProspectiveUpdaterLock();
		$lock->lock_held = true;
		$facade          = $this->facade( $plugins, $executor, updater_lock: $lock );
		$this->set_ready_release();
		self::assertNotNull( $this->acquisition );

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'install_failed', $result->code() );
		self::assertSame( 1, $lock->acquire_calls );
		self::assertSame( 0, $lock->reclaim_calls );
		self::assertTrue( $lock->lock_held );
		self::assertSame( 0, $lock->release_calls );
		self::assertSame( 0, $this->ready_acquisition()->handoff_calls );
		self::assertSame( 1, $this->ready_acquisition()->discard_calls );
		self::assertSame( 0, $executor->install_calls );
	}

	public function test_install_reclaims_expired_updater_lock(): void {
		$plugins                 = new ProspectivePluginRepository();
		$executor                = new ProspectiveExecutor();
		$lock                    = new ProspectiveUpdaterLock();
		$lock->expired_lock_held = true;
		$facade                  = $this->facade( $plugins, $executor, updater_lock: $lock );
		$this->set_ready_release();

		$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );

		self::assertTrue( $result->successful() );
		self::assertSame( 'installed', $result->code() );
		self::assertSame( 1, $lock->reclaim_calls );
		self::assertFalse( $lock->expired_lock_held );
		self::assertSame( 1, $executor->install_calls );
		self::assertSame( 1, $lock->release_calls );
	}

	public function test_install_refuses_when_handoff_replaces_updater_lock(): void {
		$plugins                    = new ProspectivePluginRepository();
		$executor                   = new ProspectiveExecutor();
		$lock                       = new ProspectiveUpdaterLock();
		$lock->strict_release_token = true;
		$facade                     = $this->facade( $plugins, $executor, updater_lock: $lock, provider: new ProspectiveRepositoryProvider( 'bb' ) );
		$this->set_ready_release();
		self::assertNotNull( $this->acquisition );
		$this->acquisition->on_handoff = static function () use ( $lock ): void {
			$lock->active_token = '1700009999';
		};

		$request = array(
			'provider'      => 'bb',
			'repository'    => 'owner/example',
			'credential_id' => '',
			'branch'        => 'main',
		);
		$result  = $facade->install( 'plugin', $request, '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );

		self::assertFalse( $result->successful() );
		self::assertSame( 'installation_cleanup_failed', $result->code() );
		self::assertSame( array(), Recorder::fired() );
		self::assertSame( 1, $this->ready_acquisition()->handoff_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 1, $lock->release_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
		self::assertSame( '1700009999', $lock->current_token() );
	}

	/** @return iterable<string, array{string, 'stable'|'prerelease'}> */
	public static function production_release_channels(): iterable {
		yield 'Preview plugin' => array( 'plugin', 'prerelease' );
		yield 'Preview theme' => array( 'theme', 'prerelease' );
		yield 'Stable plugin' => array( 'plugin', 'stable' );
		yield 'Stable theme' => array( 'theme', 'stable' );
	}

	/**
	 * Published releases (Stable and Preview) are never paused by PackageSourceGate on production sites.
	 *
	 * @param 'stable'|'prerelease' $channel
	 */
	#[DataProvider( 'production_release_channels' )]
	public function test_production_site_allows_both_stable_and_preview_prospective_installs( string $type, string $channel ): void {
		$plugins   = new ProspectivePluginRepository();
		$executor  = new ProspectiveExecutor();
		$lock      = new ProspectiveUpdaterLock();
		$adoptions = 0;
		$themes    = $this->themes_installed_by( $executor, $adoptions );
		$facade    = $this->facade( $plugins, $executor, updater_lock: $lock, themes: $themes );
		$this->set_ready_release( 'theme' === $type ? 'style.css' : 'example.php' );
		self::assertNotNull( $this->acquisition );
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
		try {
			$result = $facade->install( $type, $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, $channel, 'valid-nonce' );
		} finally {
			unset( $GLOBALS['ran_booster_test_environment_type'], $GLOBALS['ran_booster_test_home_url'] );
		}

		self::assertSame( 'installed', $result->code() );
		self::assertSame( 1, $this->ready_acquisition()->handoff_calls );
		self::assertSame( 1, $executor->install_calls );
		self::assertSame( 1, $plugins->adoption_calls + $adoptions );
		self::assertSame( 1, $lock->release_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	/** @return iterable<string, array{string, bool, string, string}> */
	public static function local_install_conflicts(): iterable {
		yield 'Booster folder in another case' => array( 'booster_folder', false, 'package_already_exists', 'self_update_blocked' );
		yield 'occupied folder' => array( 'destination', false, 'package_already_exists', 'destination_exists' );
		yield 'occupied folder during handoff' => array( 'destination', true, 'package_already_exists', 'destination_exists' );
		yield 'unresolved deployment' => array( 'attempt', false, 'operation_in_progress', 'unresolved_deployment' );
		yield 'unresolved deployment during handoff' => array( 'attempt', true, 'operation_in_progress', 'unresolved_deployment' );
	}

	#[DataProvider( 'local_install_conflicts' )]
	public function test_a_local_conflict_refuses_the_install_before_wordpress( string $conflict, bool $during_handoff, string $code, string $event ): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$lock     = new ProspectiveUpdaterLock();
		$blocked  = ! $during_handoff;
		$checked  = array();
		$check    = static function ( string $kind ) use ( $conflict, &$blocked, &$checked ): \Closure {
			return static function ( string $type, string $target ) use ( $kind, $conflict, &$blocked, &$checked ): bool {
				$checked[ $kind ] = array( $type, $target );
				return $conflict === $kind && $blocked;
			};
		};
		$facade   = $this->facade( $plugins, $executor, updater_lock: $lock, unresolved_attempt: $check( 'attempt' ), destination_exists: $check( 'destination' ) );
		$this->set_ready_release( 'booster_folder' === $conflict ? 'ran-booster.php' : 'example.php', 'booster_folder' === $conflict ? 'RAN-Booster' : 'example' );
		self::assertNotNull( $this->acquisition );
		$this->acquisition->on_handoff = static function () use ( &$blocked ): void {
			$blocked = true;
		};

		$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );

		self::assertSame( $code, $result->code() );
		self::assertSame( $during_handoff ? 1 : 0, $this->ready_acquisition()->handoff_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertSame( 1, $lock->release_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
		self::assertContains( '[ran-booster] prospective release install refused {"step":"prospective_release_admission","operation":"plugin","outcome_code":"' . $code . '","event":"' . $event . '"}', $this->captured_log_lines() );
		if ( 'booster_folder' !== $conflict ) {
			// The folder check reads the package root; the attempt check reads the full plugin identifier.
			self::assertSame( array( 'plugin', 'example' ), $checked['destination'] );
			self::assertSame( array( 'plugin', 'example/example.php' ), $checked['attempt'] ?? array( 'plugin', 'example/example.php' ) );
		}
	}

	public function test_a_facade_built_without_an_attempt_check_refuses_every_install(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$lock     = new ProspectiveUpdaterLock();
		$facade   = $this->facade( $plugins, $executor, updater_lock: $lock, attempt_check: false );
		$this->set_ready_release();
		self::assertNotNull( $this->acquisition );

		$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );

		self::assertSame( 'operation_in_progress', $result->code() );
		self::assertSame( 0, $this->ready_acquisition()->handoff_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 1, $lock->release_calls );
	}

	public function test_active_maintenance_refuses_prospective_install_before_and_during_handoff(): void {
		foreach ( array( false, true ) as $during_handoff ) {
			$maintenance = sys_get_temp_dir() . '/ran-booster-prospective-maint-' . bin2hex( random_bytes( 6 ) );
			if ( ! $during_handoff ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable maintenance fixture owned by this test.
				file_put_contents( $maintenance, '<?php $upgrading = time();' );
			}
			try {
				$plugins  = new ProspectivePluginRepository();
				$executor = new ProspectiveExecutor();
				$lock     = new ProspectiveUpdaterLock();
				$facade   = $this->facade( $plugins, $executor, updater_lock: $lock, maintenance_path: $maintenance );
				$this->set_ready_release();
				self::assertNotNull( $this->acquisition );
				if ( $during_handoff ) {
					$this->acquisition->on_handoff = static function () use ( $maintenance ): void {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate a maintenance file created during foreign handoff.
						file_put_contents( $maintenance, '<?php $upgrading = time();' );
					};
				}

				$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );

				self::assertFalse( $result->successful() );
				self::assertSame( 'operation_in_progress', $result->code() );
				self::assertSame( $during_handoff ? 1 : 0, $this->ready_acquisition()->handoff_calls );
				self::assertSame( 0, $executor->install_calls );
				self::assertSame( 0, $plugins->adoption_calls );
				self::assertSame( 1, $lock->release_calls );
				self::assertFileDoesNotExist( (string) $this->artifact_path );
				self::assertContains( '[ran-booster] prospective release install refused {"step":"prospective_release_admission","operation":"plugin","outcome_code":"operation_in_progress","event":"maintenance_active"}', $this->captured_log_lines() );
			} finally {
				if ( file_exists( $maintenance ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable maintenance fixture owned by this test.
					unlink( $maintenance );
				}
			}
		}
	}

	/** A partial write that ends in a throw still clears the cache, so the rest of the request reads the disk. */
	public function test_the_package_cache_is_cleared_when_the_executor_throws(): void {
		$plugins              = new ProspectivePluginRepository();
		$executor             = new ProspectiveExecutor();
		$executor->on_install = static function (): void {
			throw new RuntimeException( 'The upgrader stopped after writing files.' );
		};
		$cleared              = array();
		$GLOBALS['ran_booster_prospective_cache_cleaned'] = static function ( string $type, bool $clear_update_cache ) use ( &$cleared ): void {
			$cleared[] = array( $type, $clear_update_cache );
		};
		$facade = $this->facade( $plugins, $executor );
		$this->set_ready_release();
		try {
			$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
		} finally {
			unset( $GLOBALS['ran_booster_prospective_cache_cleaned'] );
		}

		self::assertSame( 'install_failed', $result->code() );
		self::assertSame( array( array( 'plugin', false ) ), $cleared );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	/** @return iterable<string, array{string}> */
	public static function package_types(): iterable {
		yield 'plugin' => array( 'plugin' );
		yield 'theme' => array( 'theme' );
	}

	/** WordPress keeps its package list when an install fails, so a partly written package must not read as absent. */
	#[DataProvider( 'package_types' )]
	public function test_a_failed_install_reads_installed_state_after_clearing_the_package_cache( string $type ): void {
		$plugins                  = new ProspectivePluginRepository();
		$executor                 = new ProspectiveExecutor();
		$executor->mark_installed = false;
		$executor->result         = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED );
		$cleaned                  = false;
		$themes                   = $this->createStub( ThemeRepository::class );
		$theme                    = $this->createPartialMock( \RAN\Theme::class, array( 'get_identifier', 'get_version' ) );
		$theme->method( 'get_identifier' )->willReturn( 'example' );
		$theme->method( 'get_version' )->willReturn( '1.2.3' );
		$themes->method( 'is_installed' )->willReturnCallback(
			static function () use ( &$cleaned ): bool {
				return $cleaned;
			}
		);
		$themes->method( 'has_management_record' )->willReturn( false );
		$themes->method( 'installed_theme_from_stylesheet' )->willReturn( $theme );
		// The cached list still says absent after WordPress wrote files; only a cleared cache sees them.
		$GLOBALS['ran_booster_prospective_cache_cleaned'] = static function ( string $cleared, bool $clear_update_cache ) use ( $type, $plugins, &$cleaned ): void {
			self::assertSame( $type, $cleared );
			// Clearing the update cache too would drop update offers for every other package.
			self::assertFalse( $clear_update_cache );
			$cleaned            = true;
			$plugins->installed = true;
		};
		$facade = $this->facade( $plugins, $executor, themes: $themes );
		$this->set_ready_release( 'theme' === $type ? 'style.css' : 'example.php' );
		try {
			$result = $facade->install( $type, $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
		} finally {
			unset( $GLOBALS['ran_booster_prospective_cache_cleaned'] );
		}

		self::assertTrue( $cleaned );
		self::assertSame( 1, $executor->install_calls );
		self::assertSame( 'installed_but_unmanaged', $result->code() );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_typed_internal_operations_execute_without_csrf_nonce_while_public_facade_refuses_unauthorized_requests(): void {
		$this->set_ready_release();
		$plugins           = new ProspectivePluginRepository();
		$executor          = new ProspectiveExecutor();
		$executor->plugins = $plugins;
		$provider          = new ProspectiveRepositoryProvider(
			candidate_list: new RepositoryReleaseCandidateList(
				array( new RepositoryReleaseCandidate( '42', 'v1.2.3', '1.2.3', false, '2026-08-17T12:00:00Z', array( 'example-1.2.3.zip' ) ) )
			),
			repository_id: "opaque\\id'42"
		);
		$registry          = new ProviderRegistry( array( $provider ) );
		$actor_allowed     = false;
		$facade            = new NativeProspectiveReleaseFacade(
			new PackageRepositoryRequestResolver( $registry ),
			$executor,
			$plugins,
			new ProspectiveThemeRepository(),
			new ProspectiveUpdaterLock(),
			$registry,
			can_manage: static function () use ( &$actor_allowed ): bool {
				return $actor_allowed;
			},
			verify_nonce: static fn (): bool => false,
			current_user_id: static fn (): int => 7,
			source_guard: $this->source_guard(),
			unresolved_attempt: static fn (): bool => false,
			destination_exists: static fn (): bool => false
		);

		$public_request = array(
			'provider'               => 'gh',
			'repository'             => "owner\\\\team/repo\\'name",
			'provider_repository_id' => "opaque\\\\id\\'42",
		);
		// Unauthorized actors (can_manage = false) are refused on BOTH public and typed internal methods.
		self::assertSame( 'forbidden', $facade->list_candidates( 'plugin', $public_request, 'stable', '' )->code() );
		self::assertSame( 'forbidden', $facade->inspect( 'plugin', $public_request, '42', 'v1.2.3', 'stable', 'invalid-nonce' )->code() );
		self::assertSame( 'forbidden', $facade->install( 'plugin', $public_request, '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'invalid-nonce' )->code() );
		self::assertSame( 'forbidden', $facade->list_candidates_for_repository( 'plugin', 'gh', "owner\\team/repo'name", 'stable', null, "opaque\\id'42" )->code() );
		self::assertSame( 'forbidden', $facade->inspect_for_repository( 'plugin', 'gh', "owner\\team/repo'name", '42', 'v1.2.3', 'stable', null, "opaque\\id'42" )->code() );
		self::assertSame( 'forbidden', $facade->install_for_repository( 'plugin', 'gh', "owner\\team/repo'name", '42', 'v1.2.3', self::FINGERPRINT, 'stable', null, "opaque\\id'42", 'example/example.php', DeploymentPolicy::DISABLED )->code() );
		self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );

		// Even with an authorized actor, public add-on calls still require a valid CSRF nonce.
		$actor_allowed = true;
		self::assertSame( 'forbidden', $facade->list_candidates( 'plugin', $public_request, 'stable', '' )->code() );
		self::assertSame( 'forbidden', $facade->inspect( 'plugin', $public_request, '42', 'v1.2.3', 'stable', 'invalid-nonce' )->code() );
		self::assertSame( 'forbidden', $facade->install( 'plugin', $public_request, '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'invalid-nonce' )->code() );
		self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls );

		// Credentialed typed internal calls still enforce CredentialAuthority::held() (#1329).
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		try {
			self::assertSame( 'forbidden', $facade->list_candidates_for_repository( 'plugin', 'gh', "owner\\team/repo'name", 'stable', 'saved-profile', "opaque\\id'42" )->code() );
			self::assertSame( 'forbidden', $facade->inspect_for_repository( 'plugin', 'gh', "owner\\team/repo'name", '42', 'v1.2.3', 'stable', 'saved-profile', "opaque\\id'42" )->code() );
			self::assertSame( 'forbidden', $facade->install_for_repository( 'plugin', 'gh', "owner\\team/repo'name", '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'saved-profile', "opaque\\id'42", 'example/example.php', DeploymentPolicy::DISABLED )->code() );
			self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
		}

		// Authorized typed internal entrypoints operate on normalized values without minting/verifying a CSRF nonce.
		$listed = $facade->list_candidates_for_repository( 'plugin', 'gh', "owner\\team/repo'name", 'stable', null, "opaque\\id'42" );
		self::assertTrue( $listed->successful() );
		self::assertSame( '42', $listed->data()['candidates'][0]['release_id'] ?? null );

		$inspected = $facade->inspect_for_repository( 'plugin', 'gh', "owner\\team/repo'name", '42', 'v1.2.3', 'stable', null, "opaque\\id'42" );
		self::assertTrue( $inspected->successful() );
		self::assertSame( self::FINGERPRINT, $inspected->data()['fingerprint'] ?? null );

		$installed = $facade->install_for_repository(
			'plugin',
			'gh',
			"owner\\team/repo'name",
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			null,
			"opaque\\id'42",
			'example/example.php',
			DeploymentPolicy::DISABLED
		);
		self::assertTrue( $installed->successful() );
		self::assertSame( 'installed', $installed->code() );
		self::assertSame( 1, $executor->install_calls );
		self::assertSame( 1, $plugins->adoption_calls );
		self::assertSame( DeploymentPolicy::DISABLED, $plugins->adopted_package?->get_deployment_policy() );
	}

	public function test_typed_internal_install_refuses_when_repository_identity_or_fingerprint_changes(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$provider = new ProspectiveRepositoryProvider( repository_id: 'repo-current' );
		$facade   = $this->facade( $plugins, $executor, provider: $provider );

		// Stale provider repository identity is refused before acquisition or filesystem mutation.
		$stale_repo = $facade->install_for_repository(
			'plugin',
			'gh',
			'owner/example',
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			null,
			'repo-reviewed',
			'example/example.php',
			DeploymentPolicy::DISABLED
		);
		self::assertFalse( $stale_repo->successful() );
		self::assertSame( 'install_failed', $stale_repo->code() );
		self::assertSame( 0, ProspectiveRepositoryProvider::$acquisition_calls );
		self::assertSame( 0, $executor->install_calls );

		// Changed fingerprint is rejected by acquisition before any Core install or adoption.
		ProspectiveRepositoryProvider::$acquisition = RepositoryReleaseRejected::for_reason( 'release_changed' );
		$changed_fingerprint                        = $facade->install_for_repository(
			'plugin',
			'gh',
			'owner/example',
			'42',
			'v1.2.3',
			'v2:' . str_repeat( 'b', 64 ),
			'stable',
			null,
			'repo-current',
			'example/example.php',
			DeploymentPolicy::DISABLED
		);
		self::assertFalse( $changed_fingerprint->successful() );
		self::assertSame( 'release_changed', $changed_fingerprint->code() );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_prospective_release_install_records_one_package_aware_activity_row_and_classifies_failures(): void {
		$connection                              = new \RAN\Tests\Activity\ActivityConnection();
		$activity                                = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			// 1. Fresh install succeeds: one package.install row, zero duplicate adoption rows.
			$plugins  = new ProspectivePluginRepository();
			$executor = new ProspectiveExecutor();
			$facade   = $this->facade( $plugins, $executor, activity: $activity );
			$this->set_ready_release();
			$installed = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertTrue( $installed->successful() );
			self::assertSame( 'installed', $installed->code() );

			// 2. Installed-but-unmanaged records unconfirmed incomplete stage.
			$partial_plugins                  = new ProspectivePluginRepository();
			$partial_plugins->adoption_result = PackageMutationResult::failed( PackageStorageOperation::INSERT, 'ran_booster_storage_write_failed', 'Write failed.' );
			$partial_facade                   = $this->facade( $partial_plugins, new ProspectiveExecutor(), activity: $activity );
			$this->set_ready_release();
			$partial = $partial_facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertSame( 'installed_but_unmanaged', $partial->code() );

			// 3. WordPress install failure records failed/upgrader_failed.
			$failed_executor                 = new ProspectiveExecutor();
			$failed_executor->mark_installed = false;
			$failed_executor->result         = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED );
			$failed_facade                   = $this->facade( new ProspectivePluginRepository(), $failed_executor, activity: $activity );
			$this->set_ready_release();
			$failed = $failed_facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertSame( 'wordpress_failed', $failed->code() );

			// 4. Existing target refusal records rejected/package_already_exists.
			$existing_plugins            = new ProspectivePluginRepository();
			$existing_plugins->installed = true;
			$existing_facade             = $this->facade( $existing_plugins, new ProspectiveExecutor(), activity: $activity );
			$this->set_ready_release();
			$refused = $existing_facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertSame( 'package_already_exists', $refused->code() );

			// 5. Working-copy connect (link-only) records package.adopt / package_adopted.
			$wc_plugins            = new ProspectivePluginRepository();
			$wc_plugins->installed = true;
			$wc_facade             = $this->facade(
				$wc_plugins,
				new ProspectiveExecutor(),
				connect_facts: static fn (): array => array(
					'update_uri'   => 'https://github.com/owner/example',
					'version'      => '2.0.0',
					'working_copy' => true,
				),
				activity: $activity
			);
			$this->set_ready_release( 'example.php', 'example', '1.2.3' );
			$connected_wc = $wc_facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', 'example/example.php', DeploymentPolicy::DISABLED, true, false, false );
			self::assertSame( 'connected_unchanged', $connected_wc->code() );

			self::assertCount( 5, $connection->inserted );
			self::assertSame(
				array( 'package.install', 'package.install', 'package.install', 'package.install', 'package.adopt' ),
				array_column( $connection->inserted, 'operation' )
			);
			self::assertSame( array_fill( 0, 5, 'plugin' ), array_column( $connection->inserted, 'subject_type' ) );
			self::assertSame( array_fill( 0, 5, 'example/example.php' ), array_column( $connection->inserted, 'subject_identity' ) );
			self::assertSame( array_fill( 0, 5, 'core' ), array_column( $connection->inserted, 'provenance' ) );

			$completions = array_values( array_filter( $connection->prepared, static fn ( array $p ): bool => str_contains( $p['sql'], 'SET status = %s' ) ) );
			self::assertCount( 4, $completions );
			self::assertSame( array( 'succeeded', 'package_installed' ), array( $completions[0]['args'][0], $completions[0]['args'][1] ) );
			self::assertSame( array( 'failed', 'upgrader_failed' ), array( $completions[1]['args'][0], $completions[1]['args'][1] ) );
			self::assertSame( array( 'rejected', 'package_already_exists' ), array( $completions[2]['args'][0], $completions[2]['args'][1] ) );
			self::assertSame( array( 'succeeded', 'package_adopted' ), array( $completions[3]['args'][0], $completions[3]['args'][1] ) );

			$progress = array_values( array_filter( $connection->prepared, static fn ( array $p ): bool => str_contains( $p['sql'], 'SET stage = %s' ) ) );
			self::assertCount( 1, $progress );
			self::assertSame( 'release_install.unconfirmed', $progress[0]['args'][0] );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	public function test_prospective_release_activity_never_persists_rejected_identity_and_requires_confirmed_lock_release(): void {
		$lock                                    = new ProspectiveUpdaterLock();
		$inner                                   = new \RAN\Tests\Activity\ActivityConnection();
		$lock_released_at_insert                 = array();
		$connection                              = new class( $inner, $lock, $lock_released_at_insert ) extends \RAN\Storage\SchemaConnection implements \RAN\Storage\DeploymentWriteConnection {
			/** @param list<bool> $lock_released_at_insert */
			public function __construct(
				private \RAN\Tests\Activity\ActivityConnection $inner,
				private ProspectiveUpdaterLock $lock,
				public array &$lock_released_at_insert
			) {
			}

			public function prepare( string $query, mixed ...$arguments ): mixed {
				return $this->inner->prepare( $query, ...$arguments );
			}

			public function get_results( string $query ): mixed {
				return $this->inner->get_results( $query );
			}

			public function get_var( string $query ): mixed {
				return $this->inner->get_var( $query );
			}

			public function get_charset_collate(): string {
				return $this->inner->get_charset_collate();
			}

			public function esc_like( string $value ): string {
				return $this->inner->esc_like( $value );
			}

			public function get_row( string $query ): mixed {
				return $this->inner->get_row( $query );
			}

			public function query( string $query ): int|bool {
				return $this->inner->query( $query );
			}

			/** @param array<string, mixed> $data */
			public function insert( string $table, array $data ): mixed {
				$this->lock_released_at_insert[] = null === $this->lock->current_token() && $this->lock->acquire_calls === $this->lock->release_calls;
				return $this->inner->insert( $table, $data );
			}
		};
		$activity                                = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			// 1. Faulty provider returning a credentialed URL as artifact identity must NEVER reach retained Activity.
			$secret_url = 'https://user:ghp_secret1234567890abcdef1234567890abcd@evil.test/pkg.zip';
			$this->set_ready_release();
			self::assertNotNull( $this->acquisition );
			$this->acquisition->identifier_override = $secret_url;
			$facade                                 = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), updater_lock: $lock, activity: $activity );
			$rejected                               = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertFalse( $rejected->successful() );
			self::assertSame( 'package_identity_mismatch', $rejected->code() );
			self::assertCount( 1, $inner->inserted );
			self::assertSame( 'provider', $inner->inserted[0]['subject_type'] );
			self::assertSame( 'gh', $inner->inserted[0]['subject_identity'] );
			$serialized = wp_json_encode( array( $inner->inserted, $inner->prepared ) );
			self::assertIsString( $serialized );
			self::assertStringNotContainsString( 'ghp_secret', $serialized );
			self::assertStringNotContainsString( 'evil.test', $serialized );

			// 2. Confirmed install writes Activity strictly AFTER updater lock release.
			$this->set_ready_release();
			$ok = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertTrue( $ok->successful() );
			self::assertCount( 2, $inner->inserted );
			self::assertSame( array( true, true ), $connection->lock_released_at_insert );

			// 3. Failed (false) and throwing updater lock release MUST suppress Activity writes.
			$lock->release_result = false;
			$this->set_ready_release();
			$lock_false = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertSame( 'installation_cleanup_failed', $lock_false->code() );
			self::assertCount( 2, $inner->inserted, 'False lock release must suppress Activity write.' );

			$lock->release_result   = true;
			$lock->throw_on_release = true;
			$this->set_ready_release();
			$lock_throw = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertSame( 'installation_cleanup_failed', $lock_throw->code() );
			self::assertCount( 2, $inner->inserted, 'Throwing lock release must suppress Activity write.' );

			// 4. Artifact cleanup failure WITH confirmed lock release still records release_install.unconfirmed.
			$lock->throw_on_release      = false;
			$existing_plugins            = new ProspectivePluginRepository();
			$existing_plugins->installed = true;
			$cleanup_facade              = $this->facade( $existing_plugins, new ProspectiveExecutor(), updater_lock: $lock, activity: $activity );
			$this->set_ready_release();
			self::assertNotNull( $this->acquisition );
			$this->acquisition->discard_result = false;
			$cleanup_failed                    = $cleanup_facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertSame( 'installation_cleanup_failed', $cleanup_failed->code() );
			self::assertCount( 3, $inner->inserted );
			self::assertSame( array( true, true, true ), $connection->lock_released_at_insert );
			$progress = array_values( array_filter( $inner->prepared, static fn ( array $p ): bool => str_contains( $p['sql'], 'SET stage = %s' ) ) );
			self::assertCount( 1, $progress );
			self::assertSame( 'release_install.unconfirmed', $progress[0]['args'][0] );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}
}
