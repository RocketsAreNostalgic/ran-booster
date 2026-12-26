<?php
/**
 * Unit tests for Releases Connect inspection, replacement consent, version guards, post-handoff drift, and working-copy linking.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

use PHPUnit\Framework\Attributes\DataProvider;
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

	public function test_releases_connect_inspect_reports_connect_state_older_flag_and_refusals(): void {
		require_once dirname( __DIR__, 3 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
		$plugins            = new ProspectivePluginRepository();
		$plugins->installed = true;
		$themes             = $this->createStub( ThemeRepository::class );
		$themes->method( 'is_installed' )->willReturn( true );
		$themes->method( 'has_management_record' )->willReturn( false );
		$executor      = new ProspectiveExecutor();
		$facts         = array(
			'update_uri'   => 'https://github.com/owner/example',
			'version'      => '1.0.0',
			'working_copy' => false,
		);
		$update_record = false;
		$facade        = $this->facade(
			$plugins,
			$executor,
			themes: $themes,
			connect_facts: static function () use ( &$facts ): array {
				return $facts;
			},
			update_record: static function () use ( &$update_record ): mixed {
				return $update_record;
			}
		);

		$newer = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'example/example.php' );
		self::assertTrue( $newer->successful() );
		self::assertSame( 'release_ready', $newer->code() );
		self::assertFalse( $newer->data()['working_copy'] ?? null );
		self::assertFalse( $newer->data()['is_older'] ?? null );
		self::assertSame( '1.0.0', $newer->data()['installed_version'] ?? null );

		// Older release version sets is_older = true.
		$facts['version'] = '2.0.0';
		$older            = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'example/example.php' );
		self::assertTrue( $older->successful() );
		self::assertTrue( $older->data()['is_older'] ?? null );
		self::assertSame( '2.0.0', $older->data()['installed_version'] ?? null );

		// Folder / main-file mismatch is refused with connect_folder_mismatch.
		$mismatch = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'other/other.php' );
		self::assertFalse( $mismatch->successful() );
		self::assertSame( 'release_invalid', $mismatch->code() );
		self::assertSame( 'connect_folder_mismatch', $mismatch->data()['rejection_reason'] ?? null );

		// WordPress.org-listed installed plugin and theme (response and no_update) remain refused with connect_ineligible before provider inspection.
		$before_inspects = ProspectiveRepositoryProvider::$inspection_calls;
		$facts           = array_combine( array( 'update_uri', 'version', 'working_copy' ), array( '', '1.0.0', false ) );
		$wporg_plugin    = (object) json_decode( '{"id":"w.org/plugins/example","plugin":"example/example.php","url":"https://wordpress.org/plugins/example/","package":"https://downloads.wordpress.org/plugin/example.1.2.3.zip"}', true, 512, JSON_THROW_ON_ERROR );
		$wporg_theme     = json_decode( '{"theme":"example","url":"https://wordpress.org/themes/example/","package":"https://downloads.wordpress.org/theme/example.1.2.3.zip"}', true, 512, JSON_THROW_ON_ERROR );
		foreach ( array(
			array( 'plugin', 'example/example.php', 'response', $wporg_plugin ),
			array( 'plugin', 'example/example.php', 'no_update', $wporg_plugin ),
			array( 'theme', 'example', 'response', $wporg_theme ),
			array( 'theme', 'example', 'no_update', $wporg_theme ),
		) as [ $wporg_type, $wporg_id, $bucket, $entry ] ) {
			$update_record = (object) array_merge( array_combine( array( 'response', 'no_update' ), array( array(), array() ) ), array( $bucket => array( $wporg_id => $entry ) ) );
			$wporg         = $facade->inspect( $wporg_type, $this->repository_request(), '42', 'v1.2.3', 'stable', $wporg_id );
			self::assertFalse( $wporg->successful(), $wporg_type . ' ' . $bucket );
			self::assertSame( 'connect_ineligible', $wporg->code(), $wporg_type . ' ' . $bucket );
		}
		self::assertSame( $before_inspects, ProspectiveRepositoryProvider::$inspection_calls );

		// Already-managed package is refused with package_already_exists.
		$update_record    = false;
		$plugins->managed = true;
		$managed          = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'example/example.php' );
		self::assertFalse( $managed->successful() );
		self::assertSame( 'package_already_exists', $managed->code() );
	}

	/** @return array<string, array{string, string, string, bool, DeploymentPolicy}> */
	public static function releases_connect_replace_cases(): array {
		return array(
			'active plugin manual'      => array( 'plugin', 'example/example.php', 'example.php', true, DeploymentPolicy::MANUAL ),
			'inactive plugin automatic' => array( 'plugin', 'example/example.php', 'example.php', false, DeploymentPolicy::AUTOMATIC ),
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
		$plugins                    = new ProspectivePluginRepository();
		$plugins->installed         = true;
		$plugins->installed_version = '1.0.0';
		$executor                   = new ProspectiveExecutor();
		$lock                       = new ProspectiveUpdaterLock();
		$lock_held                  = array();
		Recorder::listen(
			static function () use ( $lock, &$lock_held ): void {
				$lock_held[] = $lock->acquire_calls > $lock->release_calls;
			}
		);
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

		$facade = $this->facade(
			$plugins,
			$executor,
			updater_lock: $lock,
			themes: $themes,
			connect_facts: static fn (): array => array(
				'update_uri'   => 'https://github.com/owner/example',
				'version'      => '1.0.0',
				'working_copy' => false,
			),
			update_record: static fn (): bool => false
		);

		$result = $facade->install(
			$type,
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			$identifier,
			$policy,
			true,
			false,
			true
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
			self::assertSame( 1, $plugins->adoption_calls );
			self::assertNotNull( $plugins->adopted_package );
			self::assertSame( $policy, $plugins->adopted_package->get_deployment_policy() );
			self::assertSame( PackageSource::RELEASE_ASSET, $plugins->adopted_package->get_source() );
			self::assertSame( 1, $plugins->adopted_package->get_source_revision() );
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
		$plugins                    = new ProspectivePluginRepository();
		$plugins->installed         = true;
		$plugins->installed_version = '2.0.0';
		$executor                   = new ProspectiveExecutor();
		$facade                     = $this->facade(
			$plugins,
			$executor,
			connect_facts: static fn (): array => array(
				'update_uri'   => 'https://github.com/owner/example',
				'version'      => '2.0.0',
				'working_copy' => false,
			),
			update_record: static fn (): bool => false
		);

		// Default confirm_replace fails closed to false in Connect mode.
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$default_unconfirmed = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'example/example.php',
			DeploymentPolicy::MANUAL,
			true,
			true
		);
		self::assertFalse( $default_unconfirmed->successful() );
		self::assertSame( 'connect_not_confirmed', $default_unconfirmed->code() );
		self::assertSame( 0, $this->acquisition?->handoff_calls );
		self::assertSame( 0, $executor->update_calls );

		// Connect nonce action is distinct from fresh-install nonce action even with identical target & policy.
		self::assertNotSame(
			$facade->nonce_action( 'install', 'plugin', 'example/example.php', DeploymentPolicy::MANUAL, false ),
			$facade->nonce_action( 'install', 'plugin', 'example/example.php', DeploymentPolicy::MANUAL, true )
		);

		// Missing replace consent refuses before artifact handoff or filesystem mutation.
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$unconfirmed = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'example/example.php',
			DeploymentPolicy::MANUAL,
			true,
			true,
			false
		);
		self::assertFalse( $unconfirmed->successful() );
		self::assertSame( 'connect_not_confirmed', $unconfirmed->code() );
		self::assertSame( 0, $this->acquisition?->handoff_calls );
		self::assertSame( 0, $executor->update_calls );

		// Older release without confirm_older refuses with connect_release_older before handoff.
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$older_blocked = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'example/example.php',
			DeploymentPolicy::MANUAL,
			true,
			false,
			true
		);
		self::assertFalse( $older_blocked->successful() );
		self::assertSame( 'connect_release_older', $older_blocked->code() );
		self::assertSame( 0, $this->acquisition?->handoff_calls );
		self::assertSame( 0, $executor->update_calls );

		// Older release WITH confirm_older = true succeeds.
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$older_confirmed = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'example/example.php',
			DeploymentPolicy::MANUAL,
			true,
			true,
			true
		);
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
		$plugins                    = new ProspectivePluginRepository();
		$plugins->installed         = true;
		$plugins->installed_version = $installed_version ?? '';
		$executor                   = new ProspectiveExecutor();
		$channel                    = str_contains( $release_version, '-' ) ? 'prerelease' : 'stable';
		$tag                        = 'v' . $release_version;
		$provider                   = new ProspectiveRepositoryProvider(
			inspection: new RepositoryReleaseInspection(
				'42',
				$tag,
				$release_version,
				str_repeat( 'a', 40 ),
				'example',
				'example.php',
				self::FINGERPRINT
			)
		);
		$facade                     = $this->facade(
			$plugins,
			$executor,
			provider: $provider,
			connect_facts: static fn (): array => array(
				'update_uri'   => 'https://github.com/owner/example',
				'version'      => $installed_version,
				'working_copy' => false,
			),
			update_record: static fn (): bool => false
		);

		$inspected = $facade->inspect(
			'plugin',
			$this->repository_request(),
			'42',
			$tag,
			$channel,
			'example/example.php',
			DeploymentPolicy::MANUAL
		);
		self::assertTrue( $inspected->successful() );
		self::assertSame( $expects_older_consent, $inspected->data()['is_older'] ?? null );

		$this->set_ready_release( 'example.php', 'example', $release_version );
		$without_older = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			$tag,
			self::FINGERPRINT,
			$channel,
			'example/example.php',
			DeploymentPolicy::MANUAL,
			true,
			false,
			true
		);
		if ( $expects_older_consent ) {
			self::assertFalse( $without_older->successful() );
			self::assertSame( 'connect_release_older', $without_older->code() );
			self::assertSame( 0, $executor->update_calls );

			$this->set_ready_release( 'example.php', 'example', $release_version );
			$with_older = $facade->install(
				'plugin',
				$this->repository_request(),
				'42',
				$tag,
				self::FINGERPRINT,
				$channel,
				'example/example.php',
				DeploymentPolicy::MANUAL,
				true,
				true,
				true
			);
			self::assertTrue( $with_older->successful() );
			self::assertSame( 'connected', $with_older->code() );
			self::assertSame( 1, $executor->update_calls );
		} else {
			self::assertTrue( $without_older->successful() );
			self::assertSame( 'connected', $without_older->code() );
			self::assertSame( 1, $executor->update_calls );
		}
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_releases_connect_fails_closed_when_release_version_runtime_is_unloaded(): void {
		self::assertFalse( class_exists( \RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion::class, false ) );
		$plugins                    = new ProspectivePluginRepository();
		$plugins->installed         = true;
		$plugins->installed_version = '1.0.0';
		$executor                   = new ProspectiveExecutor();
		$facade                     = $this->facade(
			$plugins,
			$executor,
			connect_facts: static fn (): array => array(
				'update_uri'   => 'https://github.com/owner/example',
				'version'      => '1.0.0',
				'working_copy' => false,
			),
			update_record: static fn (): bool => false
		);

		$inspected = $facade->inspect(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			'stable',
			'example/example.php',
			DeploymentPolicy::MANUAL
		);
		self::assertTrue( $inspected->successful() );
		self::assertTrue( $inspected->data()['is_older'] ?? null );

		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$blocked = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'example/example.php',
			DeploymentPolicy::MANUAL,
			true,
			false,
			true
		);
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
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$plugins                    = new ProspectivePluginRepository();
		$plugins->installed         = true;
		$plugins->installed_version = '1.0.0';
		$executor                   = new ProspectiveExecutor();
		$lock                       = new ProspectiveUpdaterLock();
		$facts                      = array(
			'update_uri'   => 'https://github.com/owner/example',
			'version'      => '1.0.0',
			'working_copy' => false,
		);
		$update_record              = false;
		$unresolved                 = false;

		$source_guard_db = new ProspectiveSourceGuardDatabase();
		self::assertNotNull( $this->acquisition );
		$this->acquisition->on_handoff = static function () use ( $drift, $lock, $plugins, &$facts, &$update_record, &$unresolved, $source_guard_db ): void {
			match ( $drift ) {
				'lock_drift'          => $lock->active_token    = '9999999999',
				'became_managed'      => $plugins->managed      = true,
				'uninstalled'         => $plugins->installed    = false,
				'became_working_copy' => $facts['working_copy'] = true,
				'listed_wporg'        => $update_record         = (object) array(
					'response' => array(
						'example/example.php' => (object) array( 'plugin' => 'example/example.php' ),
					),
				),
				'repository_conflict' => $source_guard_db->rows = array(
					(object) array(
						'type'                   => 2,
						'package'                => 'other-theme',
						'source'                 => PackageSource::RELEASE_ASSET->value,
						'provider'               => 'gh',
						'provider_repository_id' => '123456789',
					),
				),
				'unresolved_attempt'  => $unresolved            = true,
				'disallow_file_mods'  => $GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false,
				default               => null,
			};
		};

		try {
			$facade = $this->facade(
				$plugins,
				$executor,
				updater_lock: $lock,
				source_guard: new RepositorySourceGuard( $source_guard_db, $this->createStub( Database::class ) ),
				unresolved_attempt: static function () use ( &$unresolved ): bool {
					return $unresolved;
				},
				connect_facts: static function () use ( &$facts ): array {
					return $facts;
				},
				update_record: static function () use ( &$update_record ): mixed {
					return $update_record;
				}
			);

			$result = $facade->install(
				'plugin',
				$this->repository_request(),
				'42',
				'v1.2.3',
				self::FINGERPRINT,
				'stable',
				'example/example.php',
				DeploymentPolicy::MANUAL,
				true,
				false,
				true
			);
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
		$facts = static fn (): array => array(
			'update_uri'   => 'https://github.com/owner/example',
			'version'      => '1.0.0',
			'working_copy' => false,
		);

		// 1. Folder/main-file mismatch on install refuses with package_identity_mismatch.
		$this->set_ready_release( 'different.php', 'example', '1.2.3' );
		$plugins            = new ProspectivePluginRepository();
		$plugins->installed = true;
		$executor           = new ProspectiveExecutor();
		$facade             = $this->facade( $plugins, $executor, connect_facts: $facts, update_record: static fn (): bool => false );
		$mismatch           = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'example/example.php', DeploymentPolicy::MANUAL, true, false, true );
		self::assertSame( 'package_identity_mismatch', $mismatch->code() );
		self::assertSame( 0, $executor->update_calls );

		// 2. Executor failure leaves package unmanaged.
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$executor->result = CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_FAILED, 'copy_failed' );
		$exec_fail        = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'example/example.php', DeploymentPolicy::MANUAL, true, false, true );
		self::assertSame( 'installed_but_unmanaged', $exec_fail->code() );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertCount( 0, Recorder::fired() );

		// 3. Post-update version mismatch returns installed_but_unmanaged.
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$executor->result           = CorePackageExecutionResult::succeeded();
		$executor->update_version   = false;
		$plugins->installed_version = '1.0.0';
		$version_fail               = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'example/example.php', DeploymentPolicy::MANUAL, true, false, true );
		self::assertSame( 'installed_but_unmanaged', $version_fail->code() );
		self::assertSame( 0, $plugins->adoption_calls );

		// 4. Activation drift during update returns installed_but_unmanaged.
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$executor->update_version                                     = true;
		$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array( 'example/example.php' );
		$executor->on_update = static function (): void {
			$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array();
		};
		$active_fail         = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'example/example.php', DeploymentPolicy::MANUAL, true, false, true );
		self::assertSame( 'installed_but_unmanaged', $active_fail->code() );
		self::assertSame( 0, $plugins->adoption_calls );
		$executor->on_update = null;

		// 5. Missing package after update returns management_state_uncertain.
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$executor->on_update = static function () use ( $plugins ): void {
			$plugins->installed = false;
		};
		$missing_fail        = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'example/example.php', DeploymentPolicy::MANUAL, true, false, true );
		self::assertSame( 'management_state_uncertain', $missing_fail->code() );
		$plugins->installed  = true;
		$executor->on_update = null;

		// 6. Adoption failure returns installed_but_unmanaged.
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$plugins->adoption_result = PackageMutationResult::failed(
			PackageStorageOperation::INSERT,
			'ran_booster_storage_write_failed',
			'The release management record could not be saved.',
			true
		);
		$adopt_fail               = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'example/example.php', DeploymentPolicy::MANUAL, true, false, true );
		self::assertSame( 'installed_but_unmanaged', $adopt_fail->code() );
		self::assertCount( 0, Recorder::fired() );

		// 7. Lock release failure returns installation_cleanup_failed and does NOT announce.
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$plugins->adoption_result     = PackageMutationResult::changed( PackageStorageOperation::INSERT );
		$failing_lock                 = new ProspectiveUpdaterLock();
		$failing_lock->release_result = false;
		$cleanup_facade               = $this->facade( $plugins, $executor, updater_lock: $failing_lock, connect_facts: $facts, update_record: static fn (): bool => false );
		$cleanup_fail                 = $cleanup_facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'example/example.php', DeploymentPolicy::MANUAL, true, false, true );
		self::assertFalse( $cleanup_fail->successful() );
		self::assertSame( 'installation_cleanup_failed', $cleanup_fail->code() );
		self::assertCount( 0, Recorder::fired() );
	}

	public function test_releases_connect_working_copy_links_without_filesystem_writes_and_enforces_disabled_policy_and_update_uri(): void {
		$plugins                    = new ProspectivePluginRepository();
		$plugins->installed         = true;
		$plugins->installed_version = '2.0.0';
		$executor                   = new ProspectiveExecutor();
		$lock                       = new ProspectiveUpdaterLock();
		$facts                      = array(
			'update_uri'   => 'https://github.com/owner/example',
			'version'      => '2.0.0',
			'working_copy' => true,
		);
		$update_record              = (object) array(
			'last_checked' => 1700000000,
			'response'     => array(),
			'no_update'    => array(),
			'checked'      => array(
				'example/example.php' => '2.0.0',
			),
		);
		$facade                     = $this->facade(
			$plugins,
			$executor,
			updater_lock: $lock,
			connect_facts: static function () use ( &$facts ): array {
				return $facts;
			},
			update_record: static fn (): object => $update_record
		);

		// Inspect refuses non-DISABLED policy on working copy.
		$bad_policy_inspect = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'example/example.php', DeploymentPolicy::MANUAL );
		self::assertFalse( $bad_policy_inspect->successful() );
		self::assertSame( 'working_copy_policy_required', $bad_policy_inspect->code() );

		// Inspect refuses missing or false installed Update URI on working copy.
		$facts['update_uri'] = '';
		$missing_uri_inspect = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'example/example.php', DeploymentPolicy::DISABLED );
		self::assertSame( 'installed_update_uri_missing', $missing_uri_inspect->data()['rejection_reason'] ?? null );

		$facts['update_uri'] = 'false';
		$false_uri_inspect   = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'example/example.php', DeploymentPolicy::DISABLED );
		self::assertSame( 'installed_update_uri_mismatch', $false_uri_inspect->data()['rejection_reason'] ?? null );

		$facts['update_uri']  = 'https://github.com/owner/other';
		$mismatch_uri_inspect = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'example/example.php', DeploymentPolicy::DISABLED );
		self::assertSame( 'connect_ineligible', $mismatch_uri_inspect->code() );

		// Inspect succeeds with matching disk Update URI + DISABLED; working copy never flags is_older.
		$facts['update_uri'] = 'https://github.com/owner/example';
		$ok_inspect          = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'example/example.php', DeploymentPolicy::DISABLED );
		self::assertTrue( $ok_inspect->successful() );
		self::assertTrue( $ok_inspect->data()['working_copy'] ?? null );
		self::assertFalse( $ok_inspect->data()['is_older'] ?? null );

		// Install refuses non-DISABLED policy on working copy before acquisition or lock.
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$bad_policy_install = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'example/example.php', DeploymentPolicy::AUTOMATIC, true, false, false );
		self::assertFalse( $bad_policy_install->successful() );
		self::assertSame( 'working_copy_policy_required', $bad_policy_install->code() );
		self::assertSame( 0, $executor->update_calls );
		self::assertSame( 0, $plugins->adoption_calls );

		// Install with DISABLED links without filesystem writes, discards artifact, and does not announce install.
		Recorder::listen( static function (): void {} );
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$linked = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'example/example.php',
			DeploymentPolicy::DISABLED,
			true,
			false,
			false
		);
		self::assertTrue( $linked->successful() );
		self::assertSame( 'connected_unchanged', $linked->code() );
		self::assertSame( 'example/example.php', $linked->data()['identifier'] ?? null );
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
		self::assertSame( 1, $plugins->adoption_calls );
		self::assertNotNull( $plugins->adopted_package );
		self::assertSame( DeploymentPolicy::DISABLED, $plugins->adopted_package->get_deployment_policy() );
		self::assertSame( PackageSource::RELEASE_ASSET, $plugins->adopted_package->get_source() );
		self::assertSame( 1, $plugins->adopted_package->get_source_revision() );
		self::assertCount( 0, Recorder::fired(), 'Working-copy link-only must not fire PackageInstalledAction.' );
	}

	public function test_releases_connect_retains_lock_and_fails_closed_when_temp_backup_restore_fails(): void {
		require_once dirname( __DIR__, 3 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$plugins                    = new ProspectivePluginRepository();
		$plugins->installed         = true;
		$plugins->installed_version = '1.0.0';
		$executor                   = new ProspectiveExecutor();
		$executor->result           = \RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult::failed(
			\RAN\WPBranchUpdater\V1\Runtime\FailureReason::CORE_WORDPRESS_UNCERTAIN,
			'temp_backup_restore_failed'
		);
		$executor->on_update        = static function (): void {
			\RAN\WordPress\WordPressUpdaterLock::retain_lock();
		};
		$lock                       = new ProspectiveUpdaterLock();
		$facade                     = $this->facade(
			$plugins,
			$executor,
			updater_lock: $lock,
			connect_facts: static fn (): array => array(
				'update_uri'   => 'https://github.com/owner/example',
				'version'      => '1.0.0',
				'working_copy' => false,
			),
			update_record: static fn (): bool => false
		);

		try {
			$result = $facade->install(
				'plugin',
				$this->repository_request(),
				'42',
				'v1.2.3',
				self::FINGERPRINT,
				'stable',
				'example/example.php',
				DeploymentPolicy::MANUAL,
				true,
				false,
				true
			);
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
