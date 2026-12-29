<?php
/**
 * Unit tests for prospective release install intents, policies, lock reclamation, maintenance/local guards, typed internal operations, and activity rows.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use RAN\Activity\ActivityStore;
use RAN\Deployment\DeploymentPolicy;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\Tests\AddOn\TempFixtureFiles;
use RAN\Tests\Support\AssertsExceptions;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\Theme;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RuntimeException;

final class ProspectiveReleaseIntentPoliciesAndGuardsTest extends NativeProspectiveReleaseFacadeTestCase {
	use AssertsExceptions;

	#[TestWith( array( 'plugin', 'example.php', 'example/example.php' ), 'plugin' )]
	#[TestWith( array( 'theme', 'style.css', 'example' ), 'theme' )]
	public function test_disabled_initial_install_preserves_plugin_and_theme_identity( string $type, string $main_file, string $identifier ): void {
		$adoptions = 0;
		$themes    = $this->themes_installed_by(
			$this->executor,
			$adoptions,
			on_adopt: static function ( Theme $package, ManagedReleaseConfiguration $configuration, int $user_id ): void {
				self::assertSame( array( DeploymentPolicy::DISABLED, 'example', 'style.css', 7 ), array( $package->get_deployment_policy(), $package->get_identifier(), $configuration->metadata_file(), $user_id ) );
			}
		);
		$facade    = $this->facade( themes: $themes );
		$this->set_ready_release( $main_file );

		$result = $this->install_release( $facade, $type, $identifier, DeploymentPolicy::DISABLED );

		self::assertTrue( $result->successful() );
		self::assertSame( array( 1, $identifier, 1, 'theme' === $type ? 1 : 0 ), array( $this->lock->token_reads, $result->data()['identifier'], $this->executor->install_calls, $adoptions ) );
		if ( 'plugin' === $type ) {
			self::assertSame( DeploymentPolicy::DISABLED, $this->plugins->adopted_package?->get_deployment_policy() );
		}
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_requested_identity_mismatch_discards_before_lock_or_mutation(): void {
		$facade   = $this->facade();
		$artifact = $this->set_ready_release();
		self::assert_refused( $this->install_release( $facade, identifier: 'other/other.php', policy: DeploymentPolicy::DISABLED ), 'package_identity_mismatch' );
		self::assertSame( array( 0, 0, 1 ), array( $this->lock->acquire_calls, $artifact->handoff_calls, $artifact->discard_calls ) );
		$this->assert_no_mutation();

		$this->set_ready_release()->discard_result = false;
		self::assert_refused( $this->install_release( $facade, identifier: 'other/other.php', policy: DeploymentPolicy::DISABLED ), 'installation_cleanup_failed' );
		self::assertSame( 0, $this->executor->install_calls );
	}

	#[TestWith( array( 'Example' ) )]
	#[TestWith( array( 'different' ) )]
	public function test_acquired_identity_mismatch_is_discarded_before_lock_or_handoff( string $root ): void {
		$acquisition = $this->set_ready_release( root: $root );
		self::assert_refused( $this->install_release( $this->facade(), identifier: 'example/example.php' ), 'package_identity_mismatch' );
		self::assertSame( array( 0, 0, 1 ), array( $this->lock->acquire_calls, $acquisition->handoff_calls, $acquisition->discard_calls ) );
		$this->assert_no_mutation();
	}

	public function test_install_intent_nonce_changes_and_invalid_intent_refuses_before_provider_reads(): void {
		$facade = $this->facade();
		$manual = $facade->nonce_action( 'install', 'plugin', 'example/example.php' );
		self::assertCount(
			4,
			array_unique(
				array(
					$manual,
					$facade->nonce_action( 'install', 'plugin', 'example/example.php', DeploymentPolicy::DISABLED ),
					$facade->nonce_action( 'install', 'plugin', 'example/example.php', DeploymentPolicy::AUTOMATIC ),
					$facade->nonce_action( 'install', 'plugin', 'other/other.php' ),
				)
			)
		);
		self::assertCount(
			3,
			array_unique(
				array(
					$facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::MANUAL ),
					$facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::DISABLED ),
					$facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::AUTOMATIC ),
				)
			)
		);

		self::assert_refused( $this->install_release( $facade, identifier: '../bad.php', policy: DeploymentPolicy::DISABLED ), 'forbidden' );
		self::assertSame( array( 0, 0 ), array( ProspectiveRepositoryProvider::$resolve_calls, ProspectiveRepositoryProvider::$acquisition_calls ) );
		self::assert_throws( InvalidArgumentException::class, static fn (): string => $facade->nonce_action( 'inspect', 'plugin', 'example/example.php', DeploymentPolicy::DISABLED ) );
	}

	#[TestWith( array( DeploymentPolicy::DISABLED ), 'disabled' )]
	#[TestWith( array( DeploymentPolicy::AUTOMATIC ), 'automatic' )]
	public function test_prospective_install_persists_disabled_and_automatic_policies_with_null_identifier( DeploymentPolicy $policy ): void {
		$this->set_ready_release();
		$result = $this->install_release( $this->facade(), policy: $policy );

		self::assertTrue( $result->successful(), $policy->value );
		self::assertSame( 'installed', $result->code(), $policy->value );
		self::assertSame( $policy, $this->plugins->adopted_package?->get_deployment_policy() );
		self::assertSame( 1, $this->executor->install_calls );
	}

	public function test_install_intent_bounds_complete_plugin_identifier(): void {
		$facade = $this->facade();
		foreach ( array(
			195 => str_repeat( 'A', 100 ) . '/' . str_repeat( 'b', 90 ) . '.php',
			255 => str_repeat( 'A', 150 ) . '/' . str_repeat( 'b', 100 ) . '.php',
		) as $length => $identity ) {
			self::assertSame( $length, strlen( $identity ) );
			self::assertNotSame( '', $facade->nonce_action( 'install', 'plugin', $identity, DeploymentPolicy::MANUAL ) );
		}
		self::assert_throws(
			InvalidArgumentException::class,
			static fn (): string => $facade->nonce_action( 'install', 'plugin', str_repeat( 'A', 151 ) . '/' . str_repeat( 'b', 100 ) . '.php', DeploymentPolicy::MANUAL )
		);
	}

	public function test_install_refuses_without_reclaiming_or_releasing_held_updater_lock(): void {
		$this->lock->lock_held = true;
		$artifact              = $this->set_ready_release();

		self::assert_refused( $this->install_release( $this->facade() ), 'install_failed' );
		self::assertTrue( $this->lock->lock_held );
		self::assertSame( array( 1, 0, 0, 0, 1 ), array( $this->lock->acquire_calls, $this->lock->reclaim_calls, $this->lock->release_calls, $artifact->handoff_calls, $artifact->discard_calls ) );
		$this->assert_no_mutation();
	}

	public function test_install_reclaims_expired_updater_lock(): void {
		$this->lock->expired_lock_held = true;
		$this->set_ready_release();

		$result = $this->install_release( $this->facade() );

		self::assertTrue( $result->successful() );
		self::assertFalse( $this->lock->expired_lock_held );
		self::assertSame( array( 'installed', 1, 1, 1 ), array( $result->code(), $this->lock->reclaim_calls, $this->executor->install_calls, $this->lock->release_calls ) );
	}

	public function test_install_refuses_when_handoff_replaces_updater_lock(): void {
		$this->lock->strict_release_token = true;
		$artifact                         = $this->set_ready_release();
		$artifact->on_handoff             = function (): void {
			$this->lock->active_token = '1700009999';
		};

		self::assert_refused( $this->install_release( $this->facade( provider: new ProspectiveRepositoryProvider( 'bb' ) ), request: $this->repository_request( provider: 'bb' ) ), 'installation_cleanup_failed' );
		$this->assert_no_mutation();
		self::assertSame( array( 1, 1, '1700009999' ), array( $artifact->handoff_calls, $this->lock->release_calls, $this->lock->current_token() ) );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	/**
	 * Published releases (Stable and Preview) are never paused by PackageSourceGate on production sites.
	 *
	 * @param 'stable'|'prerelease' $channel
	 */
	#[TestWith( array( 'plugin', 'prerelease' ), 'Preview plugin' )]
	#[TestWith( array( 'theme', 'prerelease' ), 'Preview theme' )]
	#[TestWith( array( 'plugin', 'stable' ), 'Stable plugin' )]
	#[TestWith( array( 'theme', 'stable' ), 'Stable theme' )]
	public function test_production_site_allows_both_stable_and_preview_prospective_installs( string $type, string $channel ): void {
		$adoptions                                    = 0;
		$facade                                       = $this->facade( themes: $this->themes_installed_by( $this->executor, $adoptions ) );
		$artifact                                     = $this->set_ready_release( 'theme' === $type ? 'style.css' : 'example.php' );
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
		try {
			$result = $this->install_release( $facade, $type, channel: $channel );
		} finally {
			unset( $GLOBALS['ran_booster_test_environment_type'], $GLOBALS['ran_booster_test_home_url'] );
		}

		self::assertSame( array( 'installed', 1, 1, 1, 1 ), array( $result->code(), $artifact->handoff_calls, $this->executor->install_calls, $this->plugins->adoption_calls + $adoptions, $this->lock->release_calls ) );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	#[TestWith( array( 'booster_folder', false, 'package_already_exists', 'self_update_blocked' ), 'Booster folder in another case' )]
	#[TestWith( array( 'destination', false, 'package_already_exists', 'destination_exists' ), 'occupied folder' )]
	#[TestWith( array( 'destination', true, 'package_already_exists', 'destination_exists' ), 'occupied folder during handoff' )]
	#[TestWith( array( 'attempt', false, 'operation_in_progress', 'unresolved_deployment' ), 'unresolved deployment' )]
	#[TestWith( array( 'attempt', true, 'operation_in_progress', 'unresolved_deployment' ), 'unresolved deployment during handoff' )]
	public function test_a_local_conflict_refuses_the_install_before_wordpress( string $conflict, bool $during_handoff, string $code, string $event ): void {
		$blocked              = ! $during_handoff;
		$checked              = array();
		$check                = static function ( string $kind ) use ( $conflict, &$blocked, &$checked ): \Closure {
			return static function ( string $type, string $target ) use ( $kind, $conflict, &$blocked, &$checked ): bool {
				$checked[ $kind ] = array( $type, $target );
				return $conflict === $kind && $blocked;
			};
		};
		$facade               = $this->facade( unresolved_attempt: $check( 'attempt' ), destination_exists: $check( 'destination' ) );
		$artifact             = $this->set_ready_release( 'booster_folder' === $conflict ? 'ran-booster.php' : 'example.php', 'booster_folder' === $conflict ? 'RAN-Booster' : 'example' );
		$artifact->on_handoff = static function () use ( &$blocked ): void {
			$blocked = true;
		};

		self::assertSame( $code, $this->install_release( $facade )->code() );
		self::assertSame( array( $during_handoff ? 1 : 0, 1 ), array( $artifact->handoff_calls, $this->lock->release_calls ) );
		$this->assert_no_mutation();
		self::assertFileDoesNotExist( (string) $this->artifact_path );
		self::assertContains( '[ran-booster] prospective release install refused {"step":"prospective_release_admission","operation":"plugin","outcome_code":"' . $code . '","event":"' . $event . '"}', $this->captured_log_lines() );
		if ( 'booster_folder' !== $conflict ) {
			self::assertSame( array( 'plugin', 'example' ), $checked['destination'] );
			self::assertSame( array( 'plugin', 'example/example.php' ), $checked['attempt'] ?? array( 'plugin', 'example/example.php' ) );
		}
	}

	public function test_a_facade_built_without_an_attempt_check_refuses_every_install(): void {
		$artifact = $this->set_ready_release();
		self::assertSame( 'operation_in_progress', $this->install_release( $this->facade( attempt_check: false ) )->code() );
		self::assertSame( array( 0, 1 ), array( $artifact->handoff_calls, $this->lock->release_calls ) );
		$this->assert_no_mutation();
	}

	#[TestWith( array( false ), 'before handoff' )]
	#[TestWith( array( true ), 'during handoff' )]
	public function test_active_maintenance_refuses_prospective_install_before_and_during_handoff( bool $during_handoff ): void {
		$maintenance = sys_get_temp_dir() . '/ran-booster-prospective-maint-' . bin2hex( random_bytes( 6 ) );
		$write_flag  = static fn () => TempFixtureFiles::write_file( $maintenance, '<?php $upgrading = time();' );
		if ( ! $during_handoff ) {
			$write_flag();
		}
		try {
			$artifact = $this->set_ready_release();
			if ( $during_handoff ) {
				$artifact->on_handoff = $write_flag;
			}

			self::assert_refused( $this->install_release( $this->facade( maintenance_path: $maintenance ) ), 'operation_in_progress' );
			self::assertSame( array( $during_handoff ? 1 : 0, 1 ), array( $artifact->handoff_calls, $this->lock->release_calls ) );
			$this->assert_no_mutation();
			self::assertFileDoesNotExist( (string) $this->artifact_path );
			self::assertContains( '[ran-booster] prospective release install refused {"step":"prospective_release_admission","operation":"plugin","outcome_code":"operation_in_progress","event":"maintenance_active"}', $this->captured_log_lines() );
		} finally {
			TempFixtureFiles::remove_path( $maintenance );
		}
	}

	/** A partial write that ends in a throw still clears the cache, so the rest of the request reads the disk. */
	public function test_the_package_cache_is_cleared_when_the_executor_throws(): void {
		$this->executor->on_install = static function (): void {
			throw new RuntimeException( 'The upgrader stopped after writing files.' );
		};
		$cleared                    = array();
		$GLOBALS['ran_booster_prospective_cache_cleaned'] = static function ( string $type, bool $clear_update_cache ) use ( &$cleared ): void {
			$cleared[] = array( $type, $clear_update_cache );
		};
		$this->set_ready_release();
		try {
			$result = $this->install_release( $this->facade() );
		} finally {
			unset( $GLOBALS['ran_booster_prospective_cache_cleaned'] );
		}

		self::assertSame( 'install_failed', $result->code() );
		self::assertSame( array( array( 'plugin', false ) ), $cleared );
		self::assertSame( 0, $this->plugins->adoption_calls );
	}

	/** WordPress keeps its package list when an install fails, so a partly written package must not read as absent. */
	#[TestWith( array( 'plugin' ), 'plugin' )]
	#[TestWith( array( 'theme' ), 'theme' )]
	public function test_a_failed_install_reads_installed_state_after_clearing_the_package_cache( string $type ): void {
		$cleaned = false;
		$themes  = $this->createStub( ThemeRepository::class );
		$themes->method( 'is_installed' )->willReturnCallback(
			static function () use ( &$cleaned ): bool {
				return $cleaned;
			}
		);
		$themes->method( 'has_management_record' )->willReturn( false );
		$themes->method( 'installed_theme_from_stylesheet' )->willReturn( $this->theme_stub() );
		$this->executor->mark_installed                   = false;
		$this->executor->result                           = CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_FAILED );
		$GLOBALS['ran_booster_prospective_cache_cleaned'] = function ( string $cleared, bool $clear_update_cache ) use ( $type, &$cleaned ): void {
			self::assertSame( $type, $cleared );
			self::assertFalse( $clear_update_cache );
			$cleaned                  = true;
			$this->plugins->installed = true;
		};
		$this->set_ready_release( 'theme' === $type ? 'style.css' : 'example.php' );
		try {
			$result = $this->install_release( $this->facade( themes: $themes ), $type );
		} finally {
			unset( $GLOBALS['ran_booster_prospective_cache_cleaned'] );
		}

		self::assertTrue( $cleaned );
		self::assertSame( array( 1, 'installed_but_unmanaged', 0 ), array( $this->executor->install_calls, $result->code(), $this->plugins->adoption_calls ) );
	}

	public function test_typed_internal_operations_and_standard_entrypoints_enforce_capability_and_credential_authority_guards(): void {
		$this->set_ready_release();
		$actor_allowed = false;
		$provider      = new ProspectiveRepositoryProvider(
			candidate_list: new RepositoryReleaseCandidateList( array( new RepositoryReleaseCandidate( '42', 'v1.2.3', '1.2.3', false, '2026-08-17T12:00:00Z', array( 'example-1.2.3.zip' ) ) ) ),
			repository_id: "opaque\\id'42"
		);
		$facade        = $this->facade(
			provider: $provider,
			can_manage: static function () use ( &$actor_allowed ): bool {
				return $actor_allowed;
			}
		);
		$repo          = "owner\\team/repo'name";
		$repo_id       = "opaque\\id'42";
		$public        = array(
			'provider'               => 'gh',
			'repository'             => "owner\\\\team/repo\\'name",
			'provider_repository_id' => "opaque\\\\id\\'42",
		);
		$typed_calls   = static fn ( ?string $credential_id ): array => array(
			$facade->list_candidates_for_repository( 'plugin', 'gh', $repo, 'stable', $credential_id, $repo_id ),
			$facade->inspect_for_repository( 'plugin', 'gh', $repo, '42', 'v1.2.3', 'stable', $credential_id, $repo_id ),
			$facade->install_for_repository( 'plugin', 'gh', $repo, '42', 'v1.2.3', self::FINGERPRINT, 'stable', $credential_id, $repo_id, 'example/example.php', DeploymentPolicy::DISABLED ),
		);

		foreach ( array_merge( array( $facade->inspect( 'plugin', $public, '42', 'v1.2.3', 'stable' ), $this->install_release( $facade, request: $public ) ), $typed_calls( null ) ) as $refused ) {
			self::assertSame( 'forbidden', $refused->code() );
		}
		self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls );
		$this->assert_no_mutation();

		$actor_allowed                            = true;
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		foreach ( $typed_calls( 'saved-profile' ) as $refused ) {
			self::assertSame( 'forbidden', $refused->code() );
		}
		self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls );
		unset( $GLOBALS['ran_booster_test_capabilities'] );

		[ $listed, $inspected, $installed ] = $typed_calls( null );
		self::assertTrue( $listed->successful() );
		self::assertSame( '42', $listed->data()['candidates'][0]['release_id'] ?? null );
		self::assertTrue( $inspected->successful() );
		self::assertSame( self::FINGERPRINT, $inspected->data()['fingerprint'] ?? null );
		self::assertTrue( $installed->successful() );
		self::assertSame( array( 'installed', 1, 1, DeploymentPolicy::DISABLED ), array( $installed->code(), $this->executor->install_calls, $this->plugins->adoption_calls, $this->plugins->adopted_package?->get_deployment_policy() ) );
	}

	public function test_typed_internal_install_refuses_when_repository_identity_or_fingerprint_changes(): void {
		$facade = $this->facade( provider: new ProspectiveRepositoryProvider( repository_id: 'repo-current' ) );

		self::assert_refused( $facade->install_for_repository( 'plugin', 'gh', 'owner/example', '42', 'v1.2.3', self::FINGERPRINT, 'stable', null, 'repo-reviewed', 'example/example.php', DeploymentPolicy::DISABLED ), 'install_failed' );
		self::assertSame( 0, ProspectiveRepositoryProvider::$acquisition_calls );

		ProspectiveRepositoryProvider::$acquisition = RepositoryReleaseRejected::for_reason( 'release_changed' );
		self::assert_refused( $facade->install_for_repository( 'plugin', 'gh', 'owner/example', '42', 'v1.2.3', 'v2:' . str_repeat( 'b', 64 ), 'stable', null, 'repo-current', 'example/example.php', DeploymentPolicy::DISABLED ), 'release_changed' );
		$this->assert_no_mutation();
	}

	public function test_prospective_release_install_records_one_package_aware_activity_row_and_classifies_failures(): void {
		$connection = new InMemoryActivityConnection();
		$activity   = new ActivityStore( $connection );
		/** @var list<array<string, mixed>> $heard */
		$heard                                   = array();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( &$heard ): void {
			$heard[] = $record;
		};
		try {
			$this->set_ready_release();
			self::assertSame( 'installed', $this->install_release( $this->facade( activity: $activity ) )->code() );

			$partial_plugins                  = new ProspectivePluginRepository();
			$partial_plugins->adoption_result = PackageMutationResult::failed( PackageStorageOperation::INSERT, 'ran_booster_storage_write_failed', 'Write failed.' );
			$this->set_ready_release();
			self::assertSame( 'installed_but_unmanaged', $this->install_release( $this->facade( $partial_plugins, new ProspectiveExecutor(), activity: $activity ) )->code() );

			$failed_executor                 = new ProspectiveExecutor();
			$failed_executor->mark_installed = false;
			$failed_executor->result         = CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_FAILED );
			$this->set_ready_release();
			self::assertSame( 'wordpress_failed', $this->install_release( $this->facade( new ProspectivePluginRepository(), $failed_executor, activity: $activity ) )->code() );

			$existing_plugins            = new ProspectivePluginRepository();
			$existing_plugins->installed = true;
			$this->set_ready_release();
			self::assertSame( 'package_already_exists', $this->install_release( $this->facade( $existing_plugins, new ProspectiveExecutor(), activity: $activity ) )->code() );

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
			self::assertSame( 'connected_unchanged', $this->install_release( $wc_facade, identifier: 'example/example.php', policy: DeploymentPolicy::DISABLED, connect: true )->code() );

			self::assertCount( 5, $connection->rows );
			self::assertSame( array( 'package.install', 'package.install', 'package.install', 'package.install', 'package.adopt' ), array_column( $connection->rows, 'operation' ) );
			self::assertSame( array_fill( 0, 5, 'plugin' ), array_column( $connection->rows, 'subject_type' ) );
			self::assertSame( array_fill( 0, 5, 'example/example.php' ), array_column( $connection->rows, 'subject_identity' ) );
			self::assertSame( array_fill( 0, 5, 'core' ), array_column( $connection->rows, 'provenance' ) );
			self::assertSame( array( 'succeeded', 'incomplete', 'failed', 'rejected', 'succeeded' ), array_column( $connection->rows, 'status' ) );
			self::assertSame( array( 'package_installed', '', 'upgrader_failed', 'package_already_exists', 'package_adopted' ), array_column( $connection->rows, 'reason' ) );
			self::assertSame( 'release_install.unconfirmed', $connection->rows[1]['stage'] );
			self::assertCount( 5, $heard );
			self::assertSame( array( 'package.install', 'needs_attention', 'release_install.unconfirmed' ), array( $heard[1]['operation'] ?? null, $heard[1]['status'] ?? null, $heard[1]['reason'] ?? null ) );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_fired'] );
		}
	}

	public function test_prospective_release_activity_never_persists_rejected_identity_and_requires_confirmed_lock_release(): void {
		$connection                              = new class( $this->lock ) extends \wpdb {
			/** @var list<array{sql:string,args:list<mixed>}> */
			public array $prepared = array();
			/** @var list<array<string,mixed>> */
			public array $inserted = array();
			/** @var list<bool> */
			public array $lock_released_at_insert = array();

			public function __construct( private ProspectiveUpdaterLock $lock ) {
			}

			/** @param string $query @param mixed ...$arguments */
			public function prepare( $query, ...$arguments ): string {
				$this->prepared[] = array(
					'sql'  => (string) $query,
					'args' => array_values( $arguments ),
				);
				return (string) $query;
			}

			/** @param string|null $query @param string $output */
			public function get_results( $query = null, $output = 'OBJECT' ): mixed {
				unset( $output );
				return str_starts_with( (string) $query, 'SELECT id FROM ' ) && str_contains( (string) $query, 'correlation =' ) ? array( (object) array( 'id' => count( $this->inserted ) ) ) : array();
			}

			/**
			 * @param string $query
			 * @return int
			 */
			public function query( $query ) {
				unset( $query );
				return 1;
			}

			/** @param string $table @param array<string, mixed> $data @param array<string>|string|null $format */
			public function insert( $table, $data, $format = null ): int {
				unset( $table, $format );
				$this->lock_released_at_insert[] = null === $this->lock->current_token() && $this->lock->acquire_calls === $this->lock->release_calls;
				$this->inserted[]                = $data;
				return 1;
			}
		};
		$activity                                = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			// 1. Faulty provider returning a credentialed URL as artifact root/identity must NEVER reach retained Activity.
			$this->set_ready_release( root: 'https://user:ghp_secret1234567890abcdef1234567890abcd@evil.test/pkg.zip' );
			$facade   = $this->facade( activity: $activity );
			$rejected = $this->install_release( $facade );
			self::assertFalse( $rejected->successful() );
			self::assertContains( $rejected->code(), array( 'package_identity_mismatch', 'unable_to_check' ) );
			self::assertLessThanOrEqual( 1, count( $connection->inserted ) );
			if ( 1 === count( $connection->inserted ) ) {
				self::assertSame( array( 'provider', 'gh' ), array( $connection->inserted[0]['subject_type'], $connection->inserted[0]['subject_identity'] ) );
			}
			$serialized = wp_json_encode( array( $connection->inserted, $connection->prepared ) );
			self::assertIsString( $serialized );
			self::assertStringNotContainsString( 'ghp_secret', $serialized );
			self::assertStringNotContainsString( 'evil.test', $serialized );

			// 2. Confirmed install writes Activity strictly AFTER updater lock release.
			$count_before_ok = count( $connection->inserted );
			$this->set_ready_release();
			self::assertTrue( $this->install_release( $facade )->successful() );
			self::assertCount( $count_before_ok + 1, $connection->inserted );
			self::assertTrue( end( $connection->lock_released_at_insert ) );

			// 3. Failed (false) and throwing updater lock release MUST suppress Activity writes.
			$count_before_lock_fail     = count( $connection->inserted );
			$this->lock->release_result = false;
			$this->set_ready_release();
			self::assertSame( 'installation_cleanup_failed', $this->install_release( $facade )->code() );
			self::assertCount( $count_before_lock_fail, $connection->inserted, 'False lock release must suppress Activity write.' );

			$this->lock->release_result   = true;
			$this->lock->throw_on_release = true;
			$this->set_ready_release();
			self::assertSame( 'installation_cleanup_failed', $this->install_release( $facade )->code() );
			self::assertCount( $count_before_lock_fail, $connection->inserted, 'Throwing lock release must suppress Activity write.' );

			// 4. Artifact cleanup failure WITH confirmed lock release still records release_install.unconfirmed.
			$this->lock->throw_on_release              = false;
			$this->plugins->installed                  = true;
			$this->set_ready_release()->discard_result = false;
			self::assertSame( 'installation_cleanup_failed', $this->install_release( $facade )->code() );
			self::assertCount( $count_before_lock_fail + 1, $connection->inserted );
			self::assertSame( array_fill( 0, $count_before_lock_fail + 1, true ), $connection->lock_released_at_insert );
			$progress = array_values( array_filter( $connection->prepared, static fn ( array $p ): bool => str_contains( $p['sql'], 'SET stage = %s' ) ) );
			self::assertCount( 1, $progress );
			self::assertSame( 'release_install.unconfirmed', $progress[0]['args'][0] );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}
}
