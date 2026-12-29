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

	/**
	 * Read live disk and update state on each check, including after handoff.
	 *
	 * @return array{NativeProspectiveReleaseFacade, ProspectivePluginRepository, ProspectiveExecutor, ProspectiveUpdaterLock}
	 */
	private function connect_fixture(
		?ThemeRepository $themes = null,
		?ProspectiveRepositoryProvider $provider = null,
		?RepositorySourceGuard $source_guard = null
	): array {
		$plugins                    = new ProspectivePluginRepository();
		$plugins->installed         = true;
		$plugins->installed_version = $this->installed_version ?? '';
		$executor                   = new ProspectiveExecutor();
		$lock                       = new ProspectiveUpdaterLock();
		$facade                     = $this->facade(
			$plugins,
			$executor,
			updater_lock: $lock,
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
		return array( $facade, $plugins, $executor, $lock );
	}

	/** Inspect the selected release against an installed Connect target. */
	private function inspect_target(
		NativeProspectiveReleaseFacade $facade,
		DeploymentPolicy $policy = DeploymentPolicy::MANUAL,
		string $identifier = self::PLUGIN,
		string $type = 'plugin',
		string $version = '1.2.3'
	): ProspectiveReleaseResult {
		$channel = str_contains( $version, '-' ) ? 'prerelease' : 'stable';
		return $facade->inspect( $type, $this->repository_request(), '42', 'v' . $version, $channel, $identifier, $policy );
	}

	/** Pin the Connect request to the selected release and its inspected fingerprint. */
	private function connect_plugin(
		NativeProspectiveReleaseFacade $facade,
		DeploymentPolicy $policy = DeploymentPolicy::MANUAL,
		bool $confirm_older = false,
		bool $confirm_replace = true,
		string $version = '1.2.3'
	): ProspectiveReleaseResult {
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
	private function assert_plugin_adopted( ProspectivePluginRepository $plugins, DeploymentPolicy $policy ): void {
		self::assertSame( 1, $plugins->adoption_calls );
		self::assertNotNull( $plugins->adopted_package );
		self::assertSame( $policy, $plugins->adopted_package->get_deployment_policy() );
		self::assertSame( PackageSource::RELEASE_ASSET, $plugins->adopted_package->get_source() );
		self::assertSame( 1, $plugins->adopted_package->get_source_revision() );
	}

	public function test_releases_connect_inspect_reports_connect_state_older_flag_and_refusals(): void {
		require_once dirname( __DIR__, 3 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'is_installed' )->willReturn( true );
		$themes->method( 'has_management_record' )->willReturn( false );
		[ $facade, $plugins ] = $this->connect_fixture( themes: $themes );

		$newer = $this->inspect_target( $facade );
		self::assertTrue( $newer->successful() );
		self::assertSame( 'release_ready', $newer->code() );
		self::assertFalse( $newer->data()['working_copy'] ?? null );
		self::assertFalse( $newer->data()['is_older'] ?? null );
		self::assertSame( '1.0.0', $newer->data()['installed_version'] ?? null );

		// Older release version sets is_older = true.
		$this->installed_version = '2.0.0';
		$older                   = $this->inspect_target( $facade );
		self::assertTrue( $older->successful() );
		self::assertTrue( $older->data()['is_older'] ?? null );
		self::assertSame( '2.0.0', $older->data()['installed_version'] ?? null );

		// Folder / main-file mismatch is refused with connect_folder_mismatch.
		$mismatch = $this->inspect_target( $facade, identifier: 'other/other.php' );
		self::assertFalse( $mismatch->successful() );
		self::assertSame( 'release_invalid', $mismatch->code() );
		self::assertSame( 'connect_folder_mismatch', $mismatch->data()['rejection_reason'] ?? null );

		// WordPress.org-listed installed plugin and theme (response and no_update) remain refused with connect_ineligible before provider inspection.
		$before_inspects         = ProspectiveRepositoryProvider::$inspection_calls;
		$this->update_uri        = '';
		$this->installed_version = '1.0.0';
		$wporg_plugin            = (object) json_decode( '{"id":"w.org/plugins/example","plugin":"example/example.php","url":"https://wordpress.org/plugins/example/","package":"https://downloads.wordpress.org/plugin/example.1.2.3.zip"}', true, 512, JSON_THROW_ON_ERROR );
		$wporg_theme             = json_decode( '{"theme":"example","url":"https://wordpress.org/themes/example/","package":"https://downloads.wordpress.org/theme/example.1.2.3.zip"}', true, 512, JSON_THROW_ON_ERROR );
		foreach ( array(
			array( 'plugin', self::PLUGIN, 'response', $wporg_plugin ),
			array( 'plugin', self::PLUGIN, 'no_update', $wporg_plugin ),
			array( 'theme', 'example', 'response', $wporg_theme ),
			array( 'theme', 'example', 'no_update', $wporg_theme ),
		) as [ $wporg_type, $wporg_id, $bucket, $entry ] ) {
			$this->update_record = (object) array_replace( array_fill_keys( array( 'response', 'no_update' ), array() ), array( $bucket => array( $wporg_id => $entry ) ) );
			$wporg               = $this->inspect_target( $facade, identifier: $wporg_id, type: $wporg_type );
			self::assertFalse( $wporg->successful(), $wporg_type . ' ' . $bucket );
			self::assertSame( 'connect_ineligible', $wporg->code(), $wporg_type . ' ' . $bucket );
		}
		self::assertSame( $before_inspects, ProspectiveRepositoryProvider::$inspection_calls );

		// Already-managed package is refused with package_already_exists.
		$this->update_record = false;
		$plugins->managed    = true;
		$managed             = $this->inspect_target( $facade );
		self::assertFalse( $managed->successful() );
		self::assertSame( 'package_already_exists', $managed->code() );
	}

	/** @return array<string, array{string, string, string, bool, DeploymentPolicy}> */
	public static function releases_connect_replace_cases(): array {
		return array(
			'active plugin manual'      => array( 'plugin', self::PLUGIN, 'example.php', true, DeploymentPolicy::MANUAL ),
			'inactive plugin automatic' => array( 'plugin', self::PLUGIN, 'example.php', false, DeploymentPolicy::AUTOMATIC ),
			'active theme disabled'     => array( 'theme', 'example', 'style.css', true, DeploymentPolicy::DISABLED ),
			'inactive theme manual'     => array( 'theme', 'example', 'style.css', false, DeploymentPolicy::MANUAL ),
		);
	}

	#[DataProvider( 'releases_connect_replace_cases' )]
	public function test_releases_connect_replaces_package_preserving_activation_and_announces_after_cleanup(
		string $type,
		string $identifier,
		string $main_file,
		bool $was_active,
		DeploymentPolicy $policy
	): void {
		require_once dirname( __DIR__, 3 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/ran-booster-prospective-plugins' );
		}
		$this->set_ready_release( $main_file, 'example', '1.2.3' );
		$theme_adoptions        = 0;
		$adopted_theme_policy   = null;
		$adopted_theme_source   = null;
		$adopted_theme_revision = null;
		$theme_version          = '1.0.0';
		$themes                 = $this->createStub( ThemeRepository::class );
		$theme                  = $this->createPartialMock( \RAN\Theme::class, array( 'get_identifier', 'get_version' ) );
		$theme->method( 'get_identifier' )->willReturn( 'example' );
		$theme->method( 'get_version' )->willReturnCallback(
			static function () use ( &$theme_version ): string {
				return $theme_version;
			}
		);
		$themes->method( 'is_installed' )->willReturn( true );
		$themes->method( 'has_management_record' )->willReturn( false );
		$themes->method( 'installed_theme_from_stylesheet' )->willReturn( $theme );
		$themes->method( 'adopt_release' )->willReturnCallback(
			static function ( \RAN\Theme $adopted_theme ) use ( &$theme_adoptions, &$adopted_theme_policy, &$adopted_theme_source, &$adopted_theme_revision ): PackageMutationResult {
				++$theme_adoptions;
				$adopted_theme_policy   = $adopted_theme->get_deployment_policy();
				$adopted_theme_source   = $adopted_theme->get_source();
				$adopted_theme_revision = $adopted_theme->get_source_revision();
				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);
		[ $facade, $plugins, $executor, $lock ] = $this->connect_fixture( themes: $themes );
		$lock_held                              = array();
		Recorder::listen(
			static function () use ( $lock, &$lock_held ): void {
				$lock_held[] = $lock->acquire_calls > $lock->release_calls;
			}
		);
		$executor->on_update = static function () use ( $type, &$theme_version, $lock ): void {
			self::assertSame( '1700000004', $lock->current_token(), 'File replacement must run while holding the updater lock.' );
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

		$result = $facade->install(
			$type,
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			$identifier,
			$policy,
			connect: true,
			confirm_replace: true
		);

		self::assertTrue( $result->successful() );
		self::assertSame( 'connected', $result->code() );
		self::assertSame( $identifier, $result->data()['identifier'] ?? null );
		self::assertSame( '1.2.3', $result->data()['version'] ?? null );
		self::assertSame( 0, $executor->install_calls, 'Connect must use update_plugin/update_theme, never install.' );
		self::assertSame( 1, $executor->update_calls );
		self::assertSame( $identifier, $executor->updated_identifier );
		self::assertSame( 1, $lock->acquire_calls );
		self::assertSame( 1, $lock->release_calls );
		self::assertNull( $lock->current_token() );
		self::assertNotNull( $this->artifact_path );
		self::assertFileDoesNotExist( $this->artifact_path );
		if ( 'plugin' === $type ) {
			$this->assert_plugin_adopted( $plugins, $policy );
			$fired = Recorder::fired();
			self::assertSame( array( false ), $lock_held, 'Announced once, after cleanup and lock release.' );
			self::assertCount( 1, $fired );
			self::assertSame( $identifier, $fired[0]['identifier'] );
			self::assertSame( 'release_asset', $fired[0]['source'] );
			self::assertSame( 'v1.2.3', $fired[0]['release_tag'] );
		} else {
			self::assertSame( 1, $theme_adoptions );
			self::assertSame( $policy, $adopted_theme_policy );
			self::assertSame( PackageSource::RELEASE_ASSET, $adopted_theme_source );
			self::assertSame( 1, $adopted_theme_revision );
		}
	}

	public function test_releases_connect_enforces_replace_consent_and_older_backup_confirmation(): void {
		require_once dirname( __DIR__, 3 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
		$this->installed_version         = '2.0.0';
		[ $facade, $plugins, $executor ] = $this->connect_fixture();

		// Default confirm_replace fails closed to false in Connect mode.
		$this->set_ready_release();
		$default_unconfirmed = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			self::PLUGIN,
			DeploymentPolicy::MANUAL,
			connect: true,
			confirm_older: true
		);
		self::assertFalse( $default_unconfirmed->successful() );
		self::assertSame( 'connect_not_confirmed', $default_unconfirmed->code() );
		self::assertSame( 0, $this->acquisition?->handoff_calls );
		self::assertSame( 0, $executor->update_calls );

		// Connect nonce action is distinct from fresh-install nonce action even with identical target & policy.
		self::assertNotSame(
			$facade->nonce_action( 'install', 'plugin', self::PLUGIN, DeploymentPolicy::MANUAL, false ),
			$facade->nonce_action( 'install', 'plugin', self::PLUGIN, DeploymentPolicy::MANUAL, true )
		);

		// Missing replace consent refuses before artifact handoff or filesystem mutation.
		$this->set_ready_release();
		$unconfirmed = $this->connect_plugin( $facade, confirm_older: true, confirm_replace: false );
		self::assertFalse( $unconfirmed->successful() );
		self::assertSame( 'connect_not_confirmed', $unconfirmed->code() );
		self::assertSame( 0, $this->acquisition?->handoff_calls );
		self::assertSame( 0, $executor->update_calls );

		// Older release without confirm_older refuses with connect_release_older before handoff.
		$this->set_ready_release();
		$older_blocked = $this->connect_plugin( $facade );
		self::assertFalse( $older_blocked->successful() );
		self::assertSame( 'connect_release_older', $older_blocked->code() );
		self::assertSame( 0, $this->acquisition?->handoff_calls );
		self::assertSame( 0, $executor->update_calls );

		// Older release WITH confirm_older = true succeeds.
		$this->set_ready_release();
		$older_confirmed = $this->connect_plugin( $facade, confirm_older: true );
		self::assertTrue( $older_confirmed->successful() );
		self::assertSame( 'connected', $older_confirmed->code() );
		self::assertSame( 1, $executor->update_calls );
		self::assertSame( 1, $plugins->adoption_calls );
	}

	/** @return array<string, array{string, ?string, bool}> */
	public static function releases_connect_version_consent_cases(): array {
		return array(
			'missing installed version fails closed'      => array( '2.0.0', null, true ),
			'empty installed version fails closed'        => array( '2.0.0', '', true ),
			'uncomparable installed version fails closed' => array( '2.0.0', 'custom-dev', true ),
			'prerelease of two-part installed is older'   => array( '2.0.0-beta.1', '2.0', true ),
			'same two-part installed does not need older' => array( '2.0.0', '2.0', false ),
			'newer release does not need older'           => array( '2.1.0', '2.0.0', false ),
		);
	}

	#[DataProvider( 'releases_connect_version_consent_cases' )]
	public function test_releases_connect_fails_closed_when_version_comparison_is_not_clearly_newer_or_same(
		string $release_version,
		?string $installed_version,
		bool $expects_older_consent
	): void {
		require_once dirname( __DIR__, 3 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
		$this->installed_version = $installed_version;
		$provider                = new ProspectiveRepositoryProvider(
			inspection: new RepositoryReleaseInspection(
				'42',
				'v' . $release_version,
				$release_version,
				str_repeat( 'a', 40 ),
				'example',
				'example.php',
				self::FINGERPRINT
			)
		);
		[ $facade, , $executor ] = $this->connect_fixture( provider: $provider );
		$inspected               = $this->inspect_target( $facade, version: $release_version );
		self::assertTrue( $inspected->successful() );
		self::assertSame( $expects_older_consent, $inspected->data()['is_older'] ?? null );

		$this->set_ready_release( version: $release_version );
		$result = $this->connect_plugin( $facade, version: $release_version );
		if ( $expects_older_consent ) {
			self::assertFalse( $result->successful() );
			self::assertSame( 'connect_release_older', $result->code() );
			self::assertSame( 0, $executor->update_calls );

			$this->set_ready_release( version: $release_version );
			$result = $this->connect_plugin( $facade, confirm_older: true, version: $release_version );
		}
		self::assertTrue( $result->successful() );
		self::assertSame( 'connected', $result->code() );
		self::assertSame( 1, $executor->update_calls );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_releases_connect_fails_closed_when_release_version_runtime_is_unloaded(): void {
		self::assertFalse( class_exists( \RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion::class, false ) );
		[ $facade, , $executor ] = $this->connect_fixture();
		$inspected               = $this->inspect_target( $facade );
		self::assertTrue( $inspected->successful() );
		self::assertTrue( $inspected->data()['is_older'] ?? null );

		$this->set_ready_release();
		$blocked = $this->connect_plugin( $facade );
		self::assertFalse( $blocked->successful() );
		self::assertSame( 'connect_release_older', $blocked->code() );
		self::assertSame( 0, $executor->update_calls );
		self::assertFalse( class_exists( \RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion::class, false ) );
	}

	/** @return array<string, array{string, string}> */
	public static function releases_connect_post_handoff_drift_cases(): array {
		return array(
			'lock token changed'  => array( 'lock_drift', 'install_failed' ),
			'became managed'      => array( 'became_managed', 'package_already_exists' ),
			'uninstalled'         => array( 'uninstalled', 'connect_ineligible' ),
			'became working copy' => array( 'became_working_copy', 'connect_ineligible' ),
			'listed on wporg'     => array( 'listed_wporg', 'connect_ineligible' ),
			'repository conflict' => array( 'repository_conflict', 'release_repository_conflict' ),
			'unresolved attempt'  => array( 'unresolved_attempt', 'operation_in_progress' ),
			'disallow file mods'  => array( 'disallow_file_mods', 'install_failed' ),
		);
	}

	#[DataProvider( 'releases_connect_post_handoff_drift_cases' )]
	public function test_releases_connect_rechecks_state_after_artifact_handoff_before_mutating_files(
		string $drift,
		string $expected_code
	): void {
		require_once dirname( __DIR__, 3 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
		$this->set_ready_release();
		$source_guard_db                        = new ProspectiveSourceGuardDatabase();
		[ $facade, $plugins, $executor, $lock ] = $this->connect_fixture(
			source_guard: new RepositorySourceGuard( $source_guard_db, $this->createStub( Database::class ) )
		);
		self::assertNotNull( $this->acquisition );
		$this->acquisition->on_handoff = function () use ( $drift, $lock, $plugins, $source_guard_db ): void {
			match ( $drift ) {
				'lock_drift'          => $lock->active_token                                      = '9999999999',
				'became_managed'      => $plugins->managed                                        = true,
				'uninstalled'         => $plugins->installed                                      = false,
				'became_working_copy' => $this->working_copy                                      = true,
				'listed_wporg'        => $this->update_record                                     = (object) array(
					'response' => array(
						self::PLUGIN => (object) array( 'plugin' => self::PLUGIN ),
					),
				),
				'repository_conflict' => $source_guard_db->rows                                   = array(
					(object) array(
						'type'                   => 2,
						'package'                => 'other-theme',
						'source'                 => PackageSource::RELEASE_ASSET->value,
						'provider'               => 'gh',
						'provider_repository_id' => '123456789',
					),
				),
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

		self::assertFalse( $result->successful() );
		self::assertSame( $expected_code, $result->code() );
		self::assertSame( 0, $executor->update_calls, 'Post-handoff drift must stop before any filesystem mutation.' );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertSame( 1, $lock->release_calls );
		self::assertNotNull( $this->artifact_path );
		self::assertFileDoesNotExist( $this->artifact_path );
		self::assertCount( 0, Recorder::fired() );
	}

	public function test_releases_connect_reports_identity_partial_and_cleanup_failures_without_claiming_adoption(): void {
		require_once dirname( __DIR__, 3 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
		// 1. Folder/main-file mismatch on install refuses with package_identity_mismatch.
		$this->set_ready_release( 'different.php', 'example', '1.2.3' );
		[ $facade, $plugins, $executor, $lock ] = $this->connect_fixture();
		$mismatch                               = $this->connect_plugin( $facade );
		self::assertSame( 'package_identity_mismatch', $mismatch->code() );
		self::assertSame( 0, $executor->update_calls );

		// 2. Executor failure leaves package unmanaged.
		$this->set_ready_release();
		$executor->result = CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_FAILED, 'copy_failed' );
		$exec_fail        = $this->connect_plugin( $facade );
		self::assertSame( 'installed_but_unmanaged', $exec_fail->code() );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertCount( 0, Recorder::fired() );

		// 3. Post-update version mismatch returns installed_but_unmanaged.
		$this->set_ready_release();
		$executor->result           = CorePackageExecutionResult::succeeded();
		$executor->update_version   = false;
		$plugins->installed_version = '1.0.0';
		$version_fail               = $this->connect_plugin( $facade );
		self::assertSame( 'installed_but_unmanaged', $version_fail->code() );
		self::assertSame( 0, $plugins->adoption_calls );

		// 4. Activation drift during update returns installed_but_unmanaged.
		$this->set_ready_release();
		$executor->update_version                                     = true;
		$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array( self::PLUGIN );
		$executor->on_update = static function (): void {
			$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array();
		};
		$active_fail         = $this->connect_plugin( $facade );
		self::assertSame( 'installed_but_unmanaged', $active_fail->code() );
		self::assertSame( 0, $plugins->adoption_calls );

		// 5. Missing package after update returns management_state_uncertain.
		$this->set_ready_release();
		$executor->on_update = static function () use ( $plugins ): void {
			$plugins->installed = false;
		};
		$missing_fail        = $this->connect_plugin( $facade );
		self::assertSame( 'management_state_uncertain', $missing_fail->code() );
		$plugins->installed  = true;
		$executor->on_update = null;

		// 6. Adoption failure returns installed_but_unmanaged.
		$this->set_ready_release();
		$plugins->adoption_result = PackageMutationResult::failed(
			PackageStorageOperation::INSERT,
			'ran_booster_storage_write_failed',
			'The release management record could not be saved.',
			true
		);
		$adopt_fail               = $this->connect_plugin( $facade );
		self::assertSame( 'installed_but_unmanaged', $adopt_fail->code() );
		self::assertCount( 0, Recorder::fired() );

		// 7. Lock release failure returns installation_cleanup_failed and does NOT announce.
		$this->set_ready_release();
		$plugins->adoption_result = PackageMutationResult::changed( PackageStorageOperation::INSERT );
		$lock->release_result     = false;
		$cleanup_fail             = $this->connect_plugin( $facade );
		self::assertFalse( $cleanup_fail->successful() );
		self::assertSame( 'installation_cleanup_failed', $cleanup_fail->code() );
		self::assertCount( 0, Recorder::fired() );
	}

	public function test_releases_connect_working_copy_links_without_filesystem_writes_and_enforces_disabled_policy_and_update_uri(): void {
		$this->installed_version                = '2.0.0';
		$this->working_copy                     = true;
		$this->update_record                    = (object) array(
			'last_checked' => 1700000000,
			'response'     => array(),
			'no_update'    => array(),
			'checked'      => array(
				self::PLUGIN => '2.0.0',
			),
		);
		[ $facade, $plugins, $executor, $lock ] = $this->connect_fixture();

		// Inspect refuses non-DISABLED policy on working copy.
		$bad_policy_inspect = $this->inspect_target( $facade, DeploymentPolicy::MANUAL );
		self::assertFalse( $bad_policy_inspect->successful() );
		self::assertSame( 'working_copy_policy_required', $bad_policy_inspect->code() );

		// Inspect refuses missing or false installed Update URI on working copy.
		$this->update_uri    = '';
		$missing_uri_inspect = $this->inspect_target( $facade, DeploymentPolicy::DISABLED );
		self::assertSame( 'installed_update_uri_missing', $missing_uri_inspect->data()['rejection_reason'] ?? null );

		$this->update_uri  = 'false';
		$false_uri_inspect = $this->inspect_target( $facade, DeploymentPolicy::DISABLED );
		self::assertSame( 'installed_update_uri_mismatch', $false_uri_inspect->data()['rejection_reason'] ?? null );

		$this->update_uri     = 'https://github.com/owner/other';
		$mismatch_uri_inspect = $this->inspect_target( $facade, DeploymentPolicy::DISABLED );
		self::assertSame( 'connect_ineligible', $mismatch_uri_inspect->code() );

		// Inspect succeeds with matching disk Update URI + DISABLED; working copy never flags is_older.
		$this->update_uri = self::UPDATE_URI;
		$ok_inspect       = $this->inspect_target( $facade, DeploymentPolicy::DISABLED );
		self::assertTrue( $ok_inspect->successful() );
		self::assertTrue( $ok_inspect->data()['working_copy'] ?? null );
		self::assertFalse( $ok_inspect->data()['is_older'] ?? null );

		// Install refuses non-DISABLED policy on working copy before acquisition or lock.
		$this->set_ready_release();
		$bad_policy_install = $this->connect_plugin( $facade, DeploymentPolicy::AUTOMATIC, confirm_replace: false );
		self::assertFalse( $bad_policy_install->successful() );
		self::assertSame( 'working_copy_policy_required', $bad_policy_install->code() );
		self::assertSame( 0, $executor->update_calls );
		self::assertSame( 0, $plugins->adoption_calls );

		// Install with DISABLED links without filesystem writes, discards artifact, and does not announce install.
		Recorder::listen( static function (): void {} );
		$this->set_ready_release();
		$linked = $this->connect_plugin( $facade, DeploymentPolicy::DISABLED, confirm_replace: false );
		self::assertTrue( $linked->successful() );
		self::assertSame( 'connected_unchanged', $linked->code() );
		self::assertSame( self::PLUGIN, $linked->data()['identifier'] ?? null );
		self::assertSame( '2.0.0', $linked->data()['version'] ?? null );
		self::assertNotNull( $this->acquisition );
		self::assertSame( 0, $this->ready_acquisition()->handoff_calls, 'Working-copy link-only must not claim/write the ZIP.' );
		self::assertGreaterThanOrEqual( 1, $this->ready_acquisition()->discard_calls );
		self::assertNotNull( $this->artifact_path );
		self::assertFileDoesNotExist( $this->artifact_path );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $executor->update_calls );
		self::assertSame( 1, $lock->acquire_calls );
		self::assertSame( 1, $lock->release_calls );
		$this->assert_plugin_adopted( $plugins, DeploymentPolicy::DISABLED );
		self::assertCount( 0, Recorder::fired(), 'Working-copy link-only must not fire PackageInstalledAction.' );
	}

	public function test_releases_connect_retains_lock_and_fails_closed_when_temp_backup_restore_fails(): void {
		require_once dirname( __DIR__, 3 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
		$this->set_ready_release();
		[ $facade, $plugins, $executor, $lock ] = $this->connect_fixture();
		$executor->result                       = CorePackageExecutionResult::failed(
			FailureReason::CORE_WORDPRESS_UNCERTAIN,
			'temp_backup_restore_failed'
		);
		$executor->on_update                    = static function (): void {
			\RAN\WordPress\WordPressUpdaterLock::retain_lock();
		};
		try {
			$result = $this->connect_plugin( $facade );
			self::assertFalse( $result->successful() );
			self::assertSame( 'management_state_uncertain', $result->code() );
			self::assertSame( 1, $executor->update_calls );
			self::assertSame( 1, $lock->acquire_calls );
			self::assertSame( 0, $lock->release_calls, 'Updater lock must stay retained after failed temp-backup restore.' );
			self::assertSame( 0, $plugins->adoption_calls );
		} finally {
			\RAN\WordPress\WordPressUpdaterLock::clear_retained_lock();
		}
	}
}
