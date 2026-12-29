<?php
/**
 * Unit tests for Releases Connect inspection, replacement consent, version guards, post-handoff drift, and working-copy linking.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\Deployment\DeploymentPolicy;
use RAN\PackageSource;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\Theme;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;

final class ProspectiveReleaseConnectTest extends NativeProspectiveReleaseFacadeTestCase {

	private const string PLUGIN     = 'example/example.php';
	private const string UPDATE_URI = 'https://github.com/owner/example';

	private ?string $installed_version  = '1.0.0';
	private string $update_uri          = self::UPDATE_URI;
	private bool $working_copy          = false;
	private object|false $update_record = false;
	private bool $unresolved            = false;

	/** Read live disk and update state on each check, including after handoff. */
	private function connect_facade( ?ThemeRepository $themes = null, ?ProspectiveRepositoryProvider $provider = null, ?RepositorySourceGuard $source_guard = null ): NativeProspectiveReleaseFacade {
		$this->plugins->installed         = true;
		$this->plugins->installed_version = $this->installed_version ?? '';

		return $this->facade(
			provider: $provider,
			source_guard: $source_guard,
			themes: $themes,
			unresolved_attempt: fn (): bool => $this->unresolved,
			connect_facts: fn (): array => array(
				'update_uri'   => $this->update_uri,
				'version'      => $this->installed_version,
				'working_copy' => $this->working_copy,
			),
			update_record: fn (): object|false => $this->update_record
		);
	}

	/** Inspect the selected release against an installed Connect target. */
	private function inspect_target( NativeProspectiveReleaseFacade $facade, DeploymentPolicy $policy = DeploymentPolicy::MANUAL, string $identifier = self::PLUGIN, string $type = 'plugin', string $version = '1.2.3' ): ProspectiveReleaseResult {
		return $facade->inspect( $type, $this->repository_request(), '42', 'v' . $version, str_contains( $version, '-' ) ? 'prerelease' : 'stable', $identifier, $policy );
	}

	/** Pin the Connect request to the selected release and its inspected fingerprint. */
	private function connect_plugin( NativeProspectiveReleaseFacade $facade, DeploymentPolicy $policy = DeploymentPolicy::MANUAL, bool $confirm_older = false, bool $confirm_replace = true, string $version = '1.2.3' ): ProspectiveReleaseResult {
		return $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v' . $version,
			self::FINGERPRINT,
			str_contains( $version, '-' ) ? 'prerelease' : 'stable',
			self::PLUGIN,
			$policy,
			connect: true,
			confirm_older: $confirm_older,
			confirm_replace: $confirm_replace
		);
	}

	/** Both replacement and link-only adoption start a single release management record. */
	private function assert_plugin_adopted( DeploymentPolicy $policy ): void {
		self::assertSame( 1, $this->plugins->adoption_calls );
		self::assertNotNull( $this->plugins->adopted_package );
		self::assertSame( array( $policy, PackageSource::RELEASE_ASSET, 1 ), array( $this->plugins->adopted_package->get_deployment_policy(), $this->plugins->adopted_package->get_source(), $this->plugins->adopted_package->get_source_revision() ) );
	}

	private static function load_release_version(): void {
		require_once dirname( __DIR__, 3 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
	}

	public function test_releases_connect_inspect_reports_connect_state_older_flag_and_refusals(): void {
		self::load_release_version();
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'is_installed' )->willReturn( true );
		$themes->method( 'has_management_record' )->willReturn( false );
		$facade = $this->connect_facade( themes: $themes );

		$newer = $this->inspect_target( $facade );
		self::assertTrue( $newer->successful() );
		self::assertSame( array( 'release_ready', false, false, '1.0.0' ), array( $newer->code(), $newer->data()['working_copy'] ?? null, $newer->data()['is_older'] ?? null, $newer->data()['installed_version'] ?? null ) );

		$this->installed_version = '2.0.0';
		$older                   = $this->inspect_target( $facade );
		self::assertTrue( $older->successful() );
		self::assertSame( array( true, '2.0.0' ), array( $older->data()['is_older'] ?? null, $older->data()['installed_version'] ?? null ) );

		$mismatch = $this->inspect_target( $facade, identifier: 'other/other.php' );
		self::assert_refused( $mismatch, 'release_invalid' );
		self::assertSame( 'connect_folder_mismatch', $mismatch->data()['rejection_reason'] ?? null );

		// WordPress.org-listed installed plugin and theme (response and no_update) remain refused with connect_ineligible before provider inspection.
		$before_inspects         = ProspectiveRepositoryProvider::$inspection_calls;
		$this->update_uri        = '';
		$this->installed_version = '1.0.0';
		$wporg_plugin            = (object) array(
			'id'      => 'w.org/plugins/example',
			'plugin'  => self::PLUGIN,
			'url'     => 'https://wordpress.org/plugins/example/',
			'package' => 'https://downloads.wordpress.org/plugin/example.1.2.3.zip',
		);
		$wporg_theme             = array(
			'theme'   => 'example',
			'url'     => 'https://wordpress.org/themes/example/',
			'package' => 'https://downloads.wordpress.org/theme/example.1.2.3.zip',
		);
		foreach ( array(
			array( 'plugin', self::PLUGIN, 'response', $wporg_plugin ),
			array( 'plugin', self::PLUGIN, 'no_update', $wporg_plugin ),
			array( 'theme', 'example', 'response', $wporg_theme ),
			array( 'theme', 'example', 'no_update', $wporg_theme ),
		) as [ $wporg_type, $wporg_id, $bucket, $entry ] ) {
			$this->update_record = (object) array_replace( array_fill_keys( array( 'response', 'no_update' ), array() ), array( $bucket => array( $wporg_id => $entry ) ) );
			self::assert_refused( $this->inspect_target( $facade, identifier: $wporg_id, type: $wporg_type ), 'connect_ineligible', message: $wporg_type . ' ' . $bucket );
		}
		self::assertSame( $before_inspects, ProspectiveRepositoryProvider::$inspection_calls );

		$this->update_record    = false;
		$this->plugins->managed = true;
		self::assert_refused( $this->inspect_target( $facade ), 'package_already_exists' );
	}

	#[TestWith( array( 'plugin', self::PLUGIN, 'example.php', true, DeploymentPolicy::MANUAL ), 'active plugin manual' )]
	#[TestWith( array( 'plugin', self::PLUGIN, 'example.php', false, DeploymentPolicy::AUTOMATIC ), 'inactive plugin automatic' )]
	#[TestWith( array( 'theme', 'example', 'style.css', true, DeploymentPolicy::DISABLED ), 'active theme disabled' )]
	#[TestWith( array( 'theme', 'example', 'style.css', false, DeploymentPolicy::MANUAL ), 'inactive theme manual' )]
	public function test_releases_connect_replaces_package_preserving_activation_and_announces_after_cleanup(
		string $type,
		string $identifier,
		string $main_file,
		bool $was_active,
		DeploymentPolicy $policy
	): void {
		self::load_release_version();
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/ran-booster-prospective-plugins' );
		}
		$this->set_ready_release( $main_file, 'example', '1.2.3' );
		$theme_adoptions = 0;
		$adopted_theme   = null;
		$theme_version   = '1.0.0';
		$themes          = $this->themes_installed_by(
			$this->executor,
			$theme_adoptions,
			on_adopt: static function ( Theme $theme ) use ( &$adopted_theme ): void {
				$adopted_theme = array( $theme->get_deployment_policy(), $theme->get_source(), $theme->get_source_revision() );
			},
			already_installed: true,
			dynamic_version: $theme_version
		);
		$facade          = $this->connect_facade( themes: $themes );
		$lock_held       = array();
		Recorder::listen(
			function () use ( &$lock_held ): void {
				$lock_held[] = $this->lock->acquire_calls > $this->lock->release_calls;
			}
		);
		$this->executor->on_update = function () use ( $type, &$theme_version ): void {
			self::assertSame( '1700000004', $this->lock->current_token(), 'File replacement must run while holding the updater lock.' );
			if ( 'theme' === $type ) {
				$theme_version = '1.2.3';
			}
		};

		if ( 'plugin' === $type ) {
			$GLOBALS['ran_booster_prospective_options']['active_plugins'] = $was_active ? array( $identifier ) : array();
		} else {
			$GLOBALS['ran_booster_prospective_options']['stylesheet'] = $was_active ? $identifier : 'twentytwentyfour';
			$GLOBALS['ran_booster_prospective_options']['template']   = $was_active ? $identifier : 'twentytwentyfour';
		}

		$result = $facade->install( $type, $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', $identifier, $policy, connect: true, confirm_replace: true );

		self::assertTrue( $result->successful() );
		self::assertSame( array( 'connected', $identifier, '1.2.3' ), array( $result->code(), $result->data()['identifier'] ?? null, $result->data()['version'] ?? null ) );
		self::assertSame( array( 0, 1, $identifier, 1, 1, null ), array( $this->executor->install_calls, $this->executor->update_calls, $this->executor->updated_identifier, $this->lock->acquire_calls, $this->lock->release_calls, $this->lock->current_token() ) );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
		if ( 'plugin' === $type ) {
			$this->assert_plugin_adopted( $policy );
			self::assertSame( array( false ), $lock_held, 'Announced once, after cleanup and lock release.' );
			self::assertCount( 1, Recorder::fired() );
			self::assertSame( array( $identifier, 'release_asset', 'v1.2.3' ), array( Recorder::fired()[0]['identifier'], Recorder::fired()[0]['source'], Recorder::fired()[0]['release_tag'] ) );
		} else {
			self::assertSame( 1, $theme_adoptions );
			self::assertSame( array( $policy, PackageSource::RELEASE_ASSET, 1 ), $adopted_theme );
		}
	}

	public function test_releases_connect_enforces_replace_consent_and_older_backup_confirmation(): void {
		self::load_release_version();
		$this->installed_version = '2.0.0';
		$facade                  = $this->connect_facade();

		self::assertNotSame(
			$facade->nonce_action( 'install', 'plugin', self::PLUGIN, DeploymentPolicy::MANUAL, false ),
			$facade->nonce_action( 'install', 'plugin', self::PLUGIN, DeploymentPolicy::MANUAL, true )
		);

		$default_artifact = $this->set_ready_release();
		self::assert_refused( $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', self::PLUGIN, DeploymentPolicy::MANUAL, connect: true, confirm_older: true ), 'connect_not_confirmed' );
		self::assertSame( 0, $default_artifact->handoff_calls );

		$unconfirmed_artifact = $this->set_ready_release();
		self::assert_refused( $this->connect_plugin( $facade, confirm_older: true, confirm_replace: false ), 'connect_not_confirmed' );
		self::assertSame( 0, $unconfirmed_artifact->handoff_calls );

		$older_artifact = $this->set_ready_release();
		self::assert_refused( $this->connect_plugin( $facade ), 'connect_release_older' );
		self::assertSame( 0, $older_artifact->handoff_calls );
		$this->assert_no_mutation();

		$this->set_ready_release();
		$older_confirmed = $this->connect_plugin( $facade, confirm_older: true );
		self::assertTrue( $older_confirmed->successful() );
		self::assertSame( 'connected', $older_confirmed->code() );
		self::assertSame( array( 1, 1 ), array( $this->executor->update_calls, $this->plugins->adoption_calls ) );
	}

	#[TestWith( array( '2.0.0', null, true ), 'missing installed version fails closed' )]
	#[TestWith( array( '2.0.0', '', true ), 'empty installed version fails closed' )]
	#[TestWith( array( '2.0.0', 'custom-dev', true ), 'uncomparable installed version fails closed' )]
	#[TestWith( array( '2.0.0-beta.1', '2.0', true ), 'prerelease of two-part installed is older' )]
	#[TestWith( array( '2.0.0', '2.0', false ), 'same two-part installed does not need older' )]
	#[TestWith( array( '2.1.0', '2.0.0', false ), 'newer release does not need older' )]
	public function test_releases_connect_fails_closed_when_version_comparison_is_not_clearly_newer_or_same( string $release_version, ?string $installed_version, bool $expects_older_consent ): void {
		self::load_release_version();
		$this->installed_version = $installed_version;
		$provider                = new ProspectiveRepositoryProvider( inspection: new RepositoryReleaseInspection( '42', 'v' . $release_version, $release_version, str_repeat( 'a', 40 ), 'example', 'example.php', self::FINGERPRINT ) );
		$facade                  = $this->connect_facade( provider: $provider );
		$inspected               = $this->inspect_target( $facade, version: $release_version );
		self::assertTrue( $inspected->successful() );
		self::assertSame( $expects_older_consent, $inspected->data()['is_older'] ?? null );

		$this->set_ready_release( version: $release_version );
		$result = $this->connect_plugin( $facade, version: $release_version );
		if ( $expects_older_consent ) {
			self::assert_refused( $result, 'connect_release_older' );
			self::assertSame( 0, $this->executor->update_calls );

			$this->set_ready_release( version: $release_version );
			$result = $this->connect_plugin( $facade, confirm_older: true, version: $release_version );
		}
		self::assertTrue( $result->successful() );
		self::assertSame( 'connected', $result->code() );
		self::assertSame( 1, $this->executor->update_calls );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_releases_connect_fails_closed_when_release_version_runtime_is_unloaded(): void {
		self::assertFalse( class_exists( \RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion::class, false ) );
		$facade    = $this->connect_facade();
		$inspected = $this->inspect_target( $facade );
		self::assertTrue( $inspected->successful() );
		self::assertTrue( $inspected->data()['is_older'] ?? null );

		$this->set_ready_release();
		self::assert_refused( $this->connect_plugin( $facade ), 'connect_release_older' );
		self::assertSame( 0, $this->executor->update_calls );
		self::assertFalse( class_exists( \RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion::class, false ) );
	}

	#[TestWith( array( 'lock_drift', 'install_failed' ), 'lock token changed' )]
	#[TestWith( array( 'became_managed', 'package_already_exists' ), 'became managed' )]
	#[TestWith( array( 'uninstalled', 'connect_ineligible' ), 'uninstalled' )]
	#[TestWith( array( 'became_working_copy', 'connect_ineligible' ), 'became working copy' )]
	#[TestWith( array( 'listed_wporg', 'connect_ineligible' ), 'listed on wporg' )]
	#[TestWith( array( 'repository_conflict', 'release_repository_conflict' ), 'repository conflict' )]
	#[TestWith( array( 'unresolved_attempt', 'operation_in_progress' ), 'unresolved attempt' )]
	#[TestWith( array( 'disallow_file_mods', 'install_failed' ), 'disallow file mods' )]
	public function test_releases_connect_rechecks_state_after_artifact_handoff_before_mutating_files( string $drift, string $expected_code ): void {
		self::load_release_version();
		$artifact             = $this->set_ready_release();
		$source_guard_db      = new ProspectiveSourceGuardDatabase();
		$facade               = $this->connect_facade( source_guard: new RepositorySourceGuard( $source_guard_db, $this->createStub( Database::class ) ) );
		$artifact->on_handoff = function () use ( $drift, $source_guard_db ): void {
			match ( $drift ) {
				'lock_drift'          => $this->lock->active_token                                = '9999999999',
				'became_managed'      => $this->plugins->managed                                  = true,
				'uninstalled'         => $this->plugins->installed                                = false,
				'became_working_copy' => $this->working_copy                                      = true,
				'listed_wporg'        => $this->update_record                                     = (object) array( 'response' => array( self::PLUGIN => (object) array( 'plugin' => self::PLUGIN ) ) ),
				'repository_conflict' => $source_guard_db->rows                                   = array( self::conflict_row() ),
				'unresolved_attempt'  => $this->unresolved                                        = true,
				'disallow_file_mods'  => $GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false,
				default               => null,
			};
		};

		try {
			$result = $this->connect_plugin( $facade );
		} finally {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		}

		self::assert_refused( $result, $expected_code );
		$this->assert_no_mutation();
		self::assertSame( 1, $this->lock->release_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	#[TestWith( array( 'mismatch', 'different.php', 'package_identity_mismatch', 0, 0 ), 'folder/main-file mismatch' )]
	#[TestWith( array( 'executor_fail', 'example.php', 'installed_but_unmanaged', 1, 0 ), 'executor failure' )]
	#[TestWith( array( 'version_drift', 'example.php', 'installed_but_unmanaged', 1, 0 ), 'post-update version drift' )]
	#[TestWith( array( 'activation_drift', 'example.php', 'installed_but_unmanaged', 1, 0 ), 'activation drift' )]
	#[TestWith( array( 'missing_after_update', 'example.php', 'management_state_uncertain', 1, 0 ), 'missing after update' )]
	#[TestWith( array( 'adoption_fail', 'example.php', 'installed_but_unmanaged', 1, 1 ), 'adoption failure' )]
	#[TestWith( array( 'lock_release_fail', 'example.php', 'installation_cleanup_failed', 1, 1 ), 'lock release failure' )]
	public function test_releases_connect_reports_identity_partial_and_cleanup_failures_without_claiming_adoption(
		string $scenario,
		string $main_file,
		string $expected_code,
		int $expected_updates,
		int $expected_adoptions
	): void {
		self::load_release_version();
		$this->set_ready_release( $main_file, 'example', '1.2.3' );
		$facade = $this->connect_facade();
		match ( $scenario ) {
			'executor_fail'        => $this->executor->result         = CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_FAILED, 'copy_failed' ),
			'version_drift'        => ( function (): void {
				$this->executor->update_version   = false;
				$this->plugins->installed_version = '1.0.0';
			} )(),
			'activation_drift'     => ( function (): void {
				$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array( self::PLUGIN );
				$this->executor->on_update                                    = static function (): void {
					$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array();
				};
			} )(),
			'missing_after_update' => $this->executor->on_update      = function (): void {
				$this->plugins->installed = false;
			},
			'adoption_fail'        => $this->plugins->adoption_result = PackageMutationResult::failed( PackageStorageOperation::INSERT, 'ran_booster_storage_write_failed', 'The release management record could not be saved.', true ),
			'lock_release_fail'    => $this->lock->release_result     = false,
			default                => null,
		};

		self::assert_refused( $this->connect_plugin( $facade ), $expected_code );
		self::assertSame( array( $expected_updates, $expected_adoptions ), array( $this->executor->update_calls, $this->plugins->adoption_calls ) );
		self::assertCount( 0, Recorder::fired() );
	}

	public function test_releases_connect_working_copy_links_without_filesystem_writes_and_enforces_disabled_policy_and_update_uri(): void {
		$this->installed_version = '2.0.0';
		$this->working_copy      = true;
		$this->update_record     = (object) array(
			'last_checked' => 1700000000,
			'response'     => array(),
			'no_update'    => array(),
			'checked'      => array( self::PLUGIN => '2.0.0' ),
		);
		$facade                  = $this->connect_facade();

		self::assert_refused( $this->inspect_target( $facade, DeploymentPolicy::MANUAL ), 'working_copy_policy_required' );

		$this->update_uri = '';
		self::assertSame( 'installed_update_uri_missing', $this->inspect_target( $facade, DeploymentPolicy::DISABLED )->data()['rejection_reason'] ?? null );
		$this->update_uri = 'false';
		self::assertSame( 'installed_update_uri_mismatch', $this->inspect_target( $facade, DeploymentPolicy::DISABLED )->data()['rejection_reason'] ?? null );
		$this->update_uri = 'https://github.com/owner/other';
		self::assertSame( 'connect_ineligible', $this->inspect_target( $facade, DeploymentPolicy::DISABLED )->code() );

		$this->update_uri = self::UPDATE_URI;
		$ok_inspect       = $this->inspect_target( $facade, DeploymentPolicy::DISABLED );
		self::assertTrue( $ok_inspect->successful() );
		self::assertSame( array( true, false ), array( $ok_inspect->data()['working_copy'] ?? null, $ok_inspect->data()['is_older'] ?? null ) );

		$this->set_ready_release();
		self::assert_refused( $this->connect_plugin( $facade, DeploymentPolicy::AUTOMATIC, confirm_replace: false ), 'working_copy_policy_required' );
		$this->assert_no_mutation();

		Recorder::listen( static function (): void {} );
		$artifact = $this->set_ready_release();
		$linked   = $this->connect_plugin( $facade, DeploymentPolicy::DISABLED, confirm_replace: false );
		self::assertTrue( $linked->successful() );
		self::assertSame( array( 'connected_unchanged', self::PLUGIN, '2.0.0' ), array( $linked->code(), $linked->data()['identifier'] ?? null, $linked->data()['version'] ?? null ) );
		self::assertSame( array( 0, 0, 0, 1, 1 ), array( $artifact->handoff_calls, $this->executor->install_calls, $this->executor->update_calls, $this->lock->acquire_calls, $this->lock->release_calls ) );
		self::assertGreaterThanOrEqual( 1, $artifact->discard_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
		$this->assert_plugin_adopted( DeploymentPolicy::DISABLED );
		self::assertCount( 0, Recorder::fired(), 'Working-copy link-only must not fire PackageInstalledAction.' );
	}

	public function test_releases_connect_retains_lock_and_fails_closed_when_temp_backup_restore_fails(): void {
		self::load_release_version();
		$this->set_ready_release();
		$facade                    = $this->connect_facade();
		$this->executor->result    = CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_UNCERTAIN, 'temp_backup_restore_failed' );
		$this->executor->on_update = static function (): void {
			\RAN\WordPress\WordPressUpdaterLock::retain_lock();
		};
		try {
			self::assert_refused( $this->connect_plugin( $facade ), 'management_state_uncertain' );
			self::assertSame( array( 1, 1, 0, 0 ), array( $this->executor->update_calls, $this->lock->acquire_calls, $this->lock->release_calls, $this->plugins->adoption_calls ) );
		} finally {
			\RAN\WordPress\WordPressUpdaterLock::clear_retained_lock();
		}
	}
}
