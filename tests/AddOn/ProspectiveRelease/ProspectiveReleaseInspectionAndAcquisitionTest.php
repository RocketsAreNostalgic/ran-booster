<?php
/**
 * Unit tests for prospective release inspection, acquisition, custody handoff, cleanup failures, and carried provider failures.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\ReleaseArtifactCleanupFailure;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RuntimeException;
use Throwable;

final class ProspectiveReleaseInspectionAndAcquisitionTest extends NativeProspectiveReleaseFacadeTestCase {

	public function test_prospective_facade_preserves_carried_provider_failure_and_rate_limit_across_inspect_and_install(): void {
		$GLOBALS['ran_booster_cooldown_transients'] = array();
		try {
			// 1. run_inspect() preserves non-rate-limit ProviderFailure reasons.
			$inspect_provider = new ProspectiveRepositoryProvider(
				inspection: new ProviderRequestFailed( new ProviderFailure( 'site_filesystem_unsupported' ) )
			);
			$inspect_facade   = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: $inspect_provider );
			$inspect_result   = $inspect_facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable' );
			self::assertSame( 'unable_to_check', $inspect_result->code() );
			self::assertSame( array( 'provider_failure' => 'site_filesystem_unsupported' ), $inspect_result->data() );

			// 2. run_inspect() preserves rate_limited cooldown metadata and records anonymous cooldown.
			$rate_provider = new ProspectiveRepositoryProvider(
				inspection: new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 300 ) )
			);
			$rate_facade   = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: $rate_provider );
			$rate_result   = $rate_facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable' );
			self::assertSame( 'unable_to_check', $rate_result->code() );
			self::assertSame( 'rate_limited', $rate_result->data()['provider_failure'] ?? null );
			self::assertSame( 'gh', $rate_result->data()['rate_limited_provider'] ?? null );
			self::assertSame( 'Prospective provider', $rate_result->data()['rate_limit']['provider'] ?? null );
			self::assertIsInt( $rate_result->data()['rate_limit']['retry_at'] ?? null );
			self::assertSame(
				$rate_result->data()['rate_limit']['retry_at'],
				$GLOBALS['ran_booster_cooldown_transients']['ran_booster_anonymous_cooldown_gh']['value'] ?? null
			);

			// 3. inspect() decode_request() failure path preserves derived HTTP ProviderFailure reason.
			$decode_result = $inspect_facade->inspect(
				'plugin',
				array(
					'provider'   => 'gh',
					'repository' => array( 'not-a-string' ),
				),
				'42',
				'v1.2.3',
				'stable'
			);
			self::assertSame( 'unable_to_check', $decode_result->code() );
			self::assertSame( array(), $decode_result->data() );

			// 4. run_install() preserves carried ProviderFailure (including rate_limited cooldown metadata).
			ProspectiveRepositoryProvider::$acquisition = new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 180 ) );
			$install_facade                             = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor() );
			$install_result                             = $install_facade->install(
				'plugin',
				$this->repository_request(),
				'42',
				'v1.2.3',
				self::FINGERPRINT,
				'stable'
			);
			self::assertSame( 'unable_to_check', $install_result->code() );
			self::assertSame( 'rate_limited', $install_result->data()['provider_failure'] ?? null );
			self::assertSame( 'gh', $install_result->data()['rate_limited_provider'] ?? null );
			self::assertIsInt( $install_result->data()['rate_limit']['retry_at'] ?? null );

			ProspectiveRepositoryProvider::$acquisition = new ProviderRequestFailed( new ProviderFailure( 'credential_expired' ) );
			$expired_result                             = $install_facade->install(
				'plugin',
				$this->repository_request(),
				'42',
				'v1.2.3',
				self::FINGERPRINT,
				'stable'
			);
			self::assertSame( 'unable_to_check', $expired_result->code() );
			self::assertSame( array( 'provider_failure' => 'credential_expired' ), $expired_result->data() );

			// 5. Repository resolution during install() and install_one_shot() preserves closed ProviderFailure and rate-limit metadata.
			ProspectiveRepositoryProvider::$acquisition = null;
			$rate_resolve_facade                        = $this->facade(
				new ProspectivePluginRepository(),
				new ProspectiveExecutor(),
				provider: new ProspectiveRepositoryProvider( resolve_failure: new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 240 ) ) )
			);
			$resolve_rate_result                        = $rate_resolve_facade->install(
				'plugin',
				$this->repository_request(),
				'42',
				'v1.2.3',
				self::FINGERPRINT,
				'stable'
			);
			self::assertSame( 'unable_to_check', $resolve_rate_result->code() );
			self::assertSame( 'rate_limited', $resolve_rate_result->data()['provider_failure'] ?? null );
			self::assertSame( 'gh', $resolve_rate_result->data()['rate_limited_provider'] ?? null );
			self::assertIsInt( $resolve_rate_result->data()['rate_limit']['retry_at'] ?? null );

			$expired_resolve_facade = $this->facade(
				new ProspectivePluginRepository(),
				new ProspectiveExecutor(),
				provider: new ProspectiveRepositoryProvider( resolve_failure: new ProviderRequestFailed( new ProviderFailure( 'credential_expired' ) ) )
			);
			$resolve_expired_result = $expired_resolve_facade->install(
				'plugin',
				$this->repository_request(),
				'42',
				'v1.2.3',
				self::FINGERPRINT,
				'stable'
			);
			self::assertSame( 'unable_to_check', $resolve_expired_result->code() );
			self::assertSame( array( 'provider_failure' => 'credential_expired' ), $resolve_expired_result->data() );
		} finally {
			unset( $GLOBALS['ran_booster_cooldown_transients'] );
		}
	}

	public function test_failed_exact_validation_does_not_execute_or_persist_anything(): void {
		ProspectiveRepositoryProvider::$acquisition = RepositoryReleaseRejected::for_reason( 'release_invalid' );
		$plugins                                    = new ProspectivePluginRepository();
		$executor                                   = new ProspectiveExecutor();
		$facade                                     = $this->facade( $plugins, $executor );

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'release_invalid', $result->code() );
		self::assertSame( 1, ProspectiveRepositoryProvider::$acquisition_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_operational_acquisition_failure_returns_unable_before_install(): void {
		ProspectiveRepositoryProvider::$acquisition = new RuntimeException( 'provider-secret-message' );
		$plugins                                    = new ProspectivePluginRepository();
		$executor                                   = new ProspectiveExecutor();
		$facade                                     = $this->facade( $plugins, $executor );

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'unable_to_check', $result->code() );
		self::assertSame( array(), $result->data() );
		self::assertSame( 1, ProspectiveRepositoryProvider::$resolve_calls );
		self::assertSame( 1, ProspectiveRepositoryProvider::$acquisition_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_a_changed_release_at_acquisition_is_reported_as_changed_before_install(): void {
		ProspectiveRepositoryProvider::$acquisition = RepositoryReleaseRejected::for_reason( 'release_changed' );
		$plugins                                    = new ProspectivePluginRepository();
		$executor                                   = new ProspectiveExecutor();
		$facade                                     = $this->facade( $plugins, $executor );

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'release_changed', $result->code() );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_an_acquisition_provider_failure_keeps_the_closed_code_and_logs_only_its_reason(): void {
		ProspectiveRepositoryProvider::$acquisition = new ProviderRequestFailed( new ProviderFailure( 'credential_expired' ) );
		$facade                                     = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor() );

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable'
		);

		self::assertSame( 'unable_to_check', $result->code() );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"reason":"credential_expired","operation":"acquire_release"', $lines[0] );
		self::assertStringContainsString( '"exception_code":"401"', $lines[0] );
		self::assertStringContainsString( '"operation":"acquire_release","provider":"gh"', $lines[0] );
	}

	public function test_an_inspection_read_failure_is_logged_with_its_reason_and_keeps_the_closed_code(): void {
		$provider = new ProspectiveRepositoryProvider(
			inspection: new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 90 ) )
		);
		$facade   = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: $provider );

		$result = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable' );

		self::assertFalse( $result->successful() );
		self::assertSame( 'unable_to_check', $result->code() );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"reason":"rate_limited","http_status":429,"retry_after":90', $lines[0] );
		self::assertStringContainsString( '"operation":"inspect_release","provider":"gh"', $lines[0] );
		self::assertStringNotContainsString( 'sentinel-provider-message', $lines[0] );
		self::assertStringNotContainsString( 'ghp_', $lines[0] );
	}

	public function test_provider_acquisition_cleanup_failure_is_preserved_before_install(): void {
		ProspectiveRepositoryProvider::$acquisition = RepositoryReleaseRejected::for_reason( 'cleanup_failed' );
		$plugins                                    = new ProspectivePluginRepository();
		$executor                                   = new ProspectiveExecutor();
		$facade                                     = $this->facade( $plugins, $executor );

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installation_cleanup_failed', $result->code() );
		self::assertSame( array(), Recorder::fired() );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_core_custody_cleanup_failure_is_preserved_through_install_facade(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$lock     = new ProspectiveUpdaterLock();
		$facade   = $this->facade( $plugins, $executor, 7, $lock );
		$this->set_ready_release();
		self::assertNotNull( $this->acquisition );
		$this->acquisition->handoff_failure = new ReleaseArtifactCleanupFailure();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installation_cleanup_failed', $result->code() );
		self::assertSame( array(), Recorder::fired() );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertSame( 1, $this->ready_acquisition()->handoff_calls );
		self::assertSame( 1, $this->ready_acquisition()->discard_calls );
		self::assertSame( 1, $lock->release_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_handoff_source_conflict_refuses_before_executor_and_cleans_custody(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$lock     = new ProspectiveUpdaterLock();
		$facade   = $this->facade( $plugins, $executor, updater_lock: $lock );
		$this->set_ready_release();
		self::assertNotNull( $this->acquisition );
		$this->acquisition->on_handoff = function (): void {
			self::assertNotNull( $this->source_guard_database );
			$this->source_guard_database->rows = array(
				(object) array(
					'type'                   => 2,
					'package'                => 'other-theme',
					'source'                 => PackageSource::RELEASE_ASSET->value,
					'provider'               => 'gh',
					'provider_repository_id' => '123456789',
				),
			);
		};
		$result                        = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable' );
		self::assertSame( 'release_repository_conflict', $result->code() );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertSame( 1, $lock->release_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_handoff_target_creation_refuses_before_executor_and_cleans_custody(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$lock     = new ProspectiveUpdaterLock();
		$facade   = $this->facade( $plugins, $executor, updater_lock: $lock );
		$this->set_ready_release();
		self::assertNotNull( $this->acquisition );
		$this->acquisition->on_handoff = static function () use ( $plugins ): void {
			$plugins->installed = true;
		};
		$result                        = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable' );
		self::assertSame( 'package_already_exists', $result->code() );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertSame( 1, $lock->release_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	// Its own process, so the plugin root it defines for the announced path never leaks into other test worlds.
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_successful_install_uses_core_executor_and_adopts_release_asset_with_manual_policy(): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/ran-booster-prospective-plugins' );
		}
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$lock     = new ProspectiveUpdaterLock();
		$facade   = $this->facade( $plugins, $executor, 17, $lock );
		$this->set_ready_release();
		$lock_held = array();
		Recorder::listen(
			static function () use ( $lock, &$lock_held ): void {
				$lock_held[] = $lock->acquire_calls > $lock->release_calls;
			}
		);

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'prerelease'
		);

		self::assertTrue( $result->successful() );
		self::assertSame( 'installed', $result->code() );
		self::assertSame(
			array(
				'identifier' => 'example/example.php',
				'version'    => '1.2.3',
			),
			$result->data()
		);
		self::assertSame( 1, $executor->install_calls );
		self::assertSame( 'example', $executor->package_slug );
		self::assertNull( $executor->subdirectory );
		self::assertSame( 1, $plugins->adoption_calls );
		self::assertSame( 17, $plugins->adoption_user_id );
		self::assertInstanceOf( Plugin::class, $plugins->adopted_package );
		self::assertSame( PackageSource::RELEASE_ASSET, $plugins->adopted_package->get_source() );
		self::assertSame( 1, $plugins->adopted_package->get_source_revision() );
		self::assertSame( DeploymentPolicy::MANUAL, $plugins->adopted_package->get_deployment_policy() );
		self::assertSame( 'gh', $plugins->adopted_package->get_provider_code() );
		self::assertSame( 'owner/example', (string) $plugins->adopted_package->get_repository() );
		self::assertSame( '123456789', $plugins->adopted_package->get_provider_repository_id() );
		self::assertSame( 'main', $plugins->adopted_package->get_branch() );
		self::assertSame( 'example', $plugins->adopted_configuration?->package_root() );
		self::assertSame( 'example.php', $plugins->adopted_configuration->metadata_file() );
		self::assertSame( 'prerelease', $plugins->adopted_configuration->channel() );
		self::assertSame( 'plugin', ProspectiveRepositoryProvider::$acquisition_input['package_type'] ?? null );
		if ( ! isset( ProspectiveRepositoryProvider::$acquisition_input['repository'] ) ) {
			self::fail( 'Expected the repository in the recorded release request.' );
		}
		self::assertSame( 'owner/example', ProspectiveRepositoryProvider::$acquisition_input['repository']->locator );
		self::assertSame( '123456789', ProspectiveRepositoryProvider::$acquisition_input['repository']->provider_repository_id );
		self::assertSame( '42', ProspectiveRepositoryProvider::$acquisition_input['release_id'] ?? null );
		self::assertSame( 'v1.2.3', ProspectiveRepositoryProvider::$acquisition_input['tag'] ?? null );
		self::assertSame( self::FINGERPRINT, ProspectiveRepositoryProvider::$acquisition_input['fingerprint'] ?? null );
		self::assertSame( 'prerelease', ProspectiveRepositoryProvider::$acquisition_input['channel'] ?? null );
		self::assertSame( 1, $this->acquisition?->handoff_calls );
		self::assertSame( 0, $this->acquisition->discard_calls );
		self::assertSame( 1, $lock->acquire_calls );
		self::assertSame( 1, $lock->release_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
		self::assertSame( array( false ), $lock_held, 'Announced once, after the updater lock is released.' );
		self::assertSame(
			array(
				array(
					'package_type'     => 'plugin',
					'identifier'       => 'example/example.php',
					'slug'             => 'example',
					'path'             => rtrim( WP_PLUGIN_DIR, '/\\' ) . '/example',
					'source'           => 'release_asset',
					'trigger'          => 'manual',
					'version'          => '1.2.3',
					'previous_version' => null,
					'branch'           => null,
					'commit'           => null,
					'release_tag'      => 'v1.2.3',
				),
			),
			Recorder::fired()
		);
	}

	public function test_opaque_release_id_propagates_exactly_through_facade_inspection_and_installation(): void {
		$opaque_id = 'gid://forge/release/{042}:leading-000';
		$plugins   = new ProspectivePluginRepository();
		$executor  = new ProspectiveExecutor();
		$facade    = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$inspection = $facade->inspect(
			'plugin',
			$this->repository_request(),
			$opaque_id,
			'v1.2.3',
			'stable'
		);

		self::assertTrue( $inspection->successful() );
		self::assertSame( $opaque_id, $inspection->data()['release_id'] ?? null );
		self::assertSame( $opaque_id, ProspectiveRepositoryProvider::$inspection_input['release_id'] ?? null );

		$installation = $facade->install(
			'plugin',
			$this->repository_request(),
			$opaque_id,
			'v1.2.3',
			(string) ( $inspection->data()['fingerprint'] ?? '' ),
			'stable'
		);

		self::assertTrue( $installation->successful() );
		self::assertSame( 'installed', $installation->code() );
		self::assertSame( $opaque_id, ProspectiveRepositoryProvider::$acquisition_input['release_id'] ?? null );
	}

	public function test_inspect_returns_the_fingerprint_required_for_install_continuity(): void {
		$plugins = new ProspectivePluginRepository();
		$facade  = $this->facade( $plugins, new ProspectiveExecutor() );

		$result = $facade->inspect(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			'stable'
		);

		self::assertTrue( $result->successful() );
		self::assertSame( 'release_ready', $result->code() );
		self::assertSame(
			array(
				'release_id'   => '42',
				'tag'          => 'v1.2.3',
				'version'      => '1.2.3',
				'commit'       => str_repeat( 'a', 40 ),
				'details_url'  => 'https://github.com/owner/example/releases/tag/v1.2.3',
				'package_root' => 'example',
				'main_file'    => 'example.php',
				'fingerprint'  => self::FINGERPRINT,
				'channel'      => 'stable',
			),
			$result->data()
		);
		self::assertSame( 1, ProspectiveRepositoryProvider::$inspection_calls );
		self::assertSame( 1, ProspectiveRepositoryProvider::$metadata_calls );
		self::assertSame( 'plugin', ProspectiveRepositoryProvider::$inspection_input['package_type'] ?? null );
		if ( ! isset( ProspectiveRepositoryProvider::$inspection_input['repository'] ) ) {
			self::fail( 'Expected the repository in the recorded release request.' );
		}
		self::assertSame( 'owner/example', ProspectiveRepositoryProvider::$inspection_input['repository']->locator );
		self::assertSame( '123456789', ProspectiveRepositoryProvider::$inspection_input['repository']->provider_repository_id );
		self::assertSame( '42', ProspectiveRepositoryProvider::$inspection_input['release_id'] ?? null );
		self::assertSame( 'v1.2.3', ProspectiveRepositoryProvider::$inspection_input['tag'] ?? null );
		self::assertSame( 'stable', ProspectiveRepositoryProvider::$inspection_input['channel'] ?? null );
	}

	public function test_inspect_requires_release_support_before_repository_resolution(): void {
		$provider = new class() extends ProspectivePartialReleaseProvider {};
		$facade   = $this->facade(
			new ProspectivePluginRepository(),
			new ProspectiveExecutor(),
			provider: $provider
		);
		$result   = $facade->inspect(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			'stable'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'unsupported_provider', $result->code() );
		self::assertSame( 0, $provider->resolve_calls );
	}

	public function test_inspect_maps_only_closed_provider_rejections(): void {
		$cases = array(
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'release_invalid' ), array() ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'release_incompatible' ), array() ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'digest_missing' ), array( 'rejection_reason' => 'digest_missing' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'download_digest_mismatch' ), array( 'rejection_reason' => 'download_digest_mismatch' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'package_asset_missing' ), array( 'rejection_reason' => 'package_asset_missing' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'package_asset_ambiguous' ), array( 'rejection_reason' => 'package_asset_ambiguous' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'package_header_missing' ), array( 'rejection_reason' => 'package_header_missing' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'package_header_invalid' ), array( 'rejection_reason' => 'package_header_invalid' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'package_header_ambiguous' ), array( 'rejection_reason' => 'package_header_ambiguous' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'release_version_mismatch' ), array( 'rejection_reason' => 'release_version_mismatch' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'release_version_invalid' ), array( 'rejection_reason' => 'release_version_invalid' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'package_update_uri_missing' ), array( 'rejection_reason' => 'package_update_uri_missing' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'package_update_uri_invalid' ), array( 'rejection_reason' => 'package_update_uri_invalid' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'archive_php_requirement_incompatible' ), array( 'rejection_reason' => 'package_compatibility_invalid' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'archive_wordpress_requirement_incompatible' ), array( 'rejection_reason' => 'package_compatibility_invalid' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'package_archive_too_large' ), array( 'rejection_reason' => 'package_archive_too_large' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'package_archive_size_invalid' ), array( 'rejection_reason' => 'package_archive_size_invalid' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'package_archive_unreadable' ), array( 'rejection_reason' => 'package_archive_unreadable' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'package_archive_entry_limit' ), array( 'rejection_reason' => 'package_archive_entry_limit' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'package_archive_path_unsafe' ), array( 'rejection_reason' => 'package_archive_path_unsafe' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'package_archive_path_duplicate' ), array( 'rejection_reason' => 'package_archive_path_duplicate' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'package_archive_root_invalid' ), array( 'rejection_reason' => 'package_archive_root_invalid' ) ),
			array( 'unable_to_check', new RuntimeException( 'provider-secret-message' ), array() ),
		);

		foreach ( $cases as [ $expected_code, $failure, $expected_data ] ) {
			$provider = new ProspectiveRepositoryProvider( inspection: $failure );
			$facade   = $this->facade(
				new ProspectivePluginRepository(),
				new ProspectiveExecutor(),
				provider: $provider
			);
			$result   = $facade->inspect(
				'plugin',
				$this->repository_request(),
				'42',
				'v1.2.3',
				'stable'
			);

			self::assertFalse( $result->successful() );
			self::assertSame( $expected_code, $result->code() );
			self::assertSame( $expected_data, $result->data() );
		}
		self::assertSame( 0, ProspectiveRepositoryProvider::$metadata_calls );
	}

	public function test_install_check_names_a_release_that_holds_the_other_package_type(): void {
		$header_missing = array( 'rejection_reason' => 'package_header_missing' );
		$cases          = array(
			'theme release on Install a plugin'          => array( 'plugin', ProspectiveRepositoryProvider::default_inspection(), array( 'rejection_reason' => 'package_type_mismatch' ) ),
			'plugin release with a later header failure' => array( 'theme', RepositoryReleaseRejected::for_reason( 'package_update_uri_invalid' ), array( 'rejection_reason' => 'package_type_mismatch' ) ),
			'neither type keeps the missing header'      => array( 'plugin', RepositoryReleaseRejected::for_reason( 'package_header_missing' ), $header_missing ),
			'an unexplained other-type rejection'        => array( 'theme', RepositoryReleaseRejected::for_reason( 'release_incompatible' ), $header_missing ),
			'a failed other-type read'                   => array( 'plugin', new RuntimeException( 'provider-secret-message' ), $header_missing ),
			'a different release from the other read'    => array( 'plugin', ProspectiveRepositoryProvider::default_inspection( '43' ), $header_missing ),
		);

		foreach ( $cases as $label => [ $type, $other, $expected_data ] ) {
			$types = array();
			ProspectiveRepositoryProvider::$inspect_by_type = static function ( string $inspected ) use ( $type, $other, &$types ): RepositoryReleaseInspection|Throwable {
				$types[] = $inspected;

				return $inspected === $type ? RepositoryReleaseRejected::for_reason( 'package_header_missing' ) : $other;
			};
			$facade = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: new ProspectiveRepositoryProvider() );
			$result = $facade->inspect( $type, $this->repository_request(), '42', 'v1.2.3', 'stable' );

			self::assertFalse( $result->successful(), $label );
			self::assertSame( 'release_invalid', $result->code(), $label );
			self::assertSame( $expected_data, $result->data(), $label );
			self::assertSame( array( $type, 'theme' === $type ? 'plugin' : 'theme' ), $types, $label );
		}

		// Only a header rejection looks for the other type, and Core's internal inspection never does.
		$types = array();
		ProspectiveRepositoryProvider::$inspect_by_type = static function ( string $inspected ) use ( &$types ): Throwable {
			$types[] = $inspected;

			return RepositoryReleaseRejected::for_reason( 'plugin' === $inspected ? 'digest_missing' : 'package_header_missing' );
		};
		$facade = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: new ProspectiveRepositoryProvider() );
		self::assertSame( array( 'rejection_reason' => 'digest_missing' ), $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable' )->data() );
		self::assertSame( array( 'rejection_reason' => 'package_header_missing' ), $facade->inspect_for_repository( 'theme', 'gh', 'owner/example', '42', 'v1.2.3', 'stable' )->data() );
		self::assertSame( array( 'plugin', 'theme' ), $types );
		self::assertSame( 0, ProspectiveRepositoryProvider::$metadata_calls );
	}

	public function test_inspect_rejects_provider_identity_drift_before_metadata_projection(): void {
		$cases = array(
			new RepositoryReleaseInspection(
				'43',
				'v1.2.3',
				'1.2.3',
				str_repeat( 'a', 40 ),
				'example',
				'example.php',
				self::FINGERPRINT
			),
			new RepositoryReleaseInspection(
				'42',
				'v1.2.4',
				'1.2.4',
				str_repeat( 'b', 40 ),
				'example',
				'example.php',
				self::FINGERPRINT
			),
		);

		foreach ( $cases as $inspection ) {
			$provider = new ProspectiveRepositoryProvider( inspection: $inspection );
			$facade   = $this->facade(
				new ProspectivePluginRepository(),
				new ProspectiveExecutor(),
				provider: $provider
			);
			$result   = $facade->inspect(
				'plugin',
				$this->repository_request(),
				'42',
				'v1.2.3',
				'stable'
			);

			self::assertFalse( $result->successful() );
			self::assertSame( 'release_invalid', $result->code() );
		}
		self::assertSame( 0, ProspectiveRepositoryProvider::$metadata_calls );
	}

	public function test_inspection_bounds_the_complete_type_specific_identity_before_readiness(): void {
		foreach ( array( array( 'plugin', 150, str_repeat( 'b', 100 ) . '.php', true ), array( 'plugin', 151, str_repeat( 'b', 100 ) . '.php', false ), array( 'plugin', 100, 'style.css', false ), array( 'theme', 191, 'style.css', true ), array( 'theme', 100, 'example.php', false ) ) as [$type, $root_length, $main_file, $accepted] ) {
			$inspection = new RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'a', 40 ), str_repeat( 'A', $root_length ), $main_file, self::FINGERPRINT );
			$provider   = new ProspectiveRepositoryProvider( inspection: $inspection );
			$facade     = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: $provider );
			$result     = $facade->inspect( $type, $this->repository_request(), '42', 'v1.2.3', 'stable' );
			self::assertSame( $accepted, $result->successful(), $type . ':' . strlen( $inspection->package_root . '/' . $main_file ) );
			self::assertSame( $accepted ? 'release_ready' : 'release_invalid', $result->code() );
			if ( ! $accepted ) {
				self::assertSame( array( 'rejection_reason' => 'package_identity_mismatch' ), $result->data() );
			}
			self::assertSame( $accepted ? 1 : 0, ProspectiveRepositoryProvider::$metadata_calls );
			ProspectiveRepositoryProvider::$metadata_calls = 0;
		}
		self::assertSame( 0, ProspectiveRepositoryProvider::$acquisition_calls );
	}

	public function test_acquired_type_and_complete_identity_are_checked_without_an_expected_identifier(): void {
		foreach ( array( array( 'plugin', 150, str_repeat( 'b', 100 ) . '.php', true ), array( 'plugin', 151, str_repeat( 'b', 100 ) . '.php', false ), array( 'plugin', 100, 'style.css', false ), array( 'theme', 191, 'style.css', true ), array( 'theme', 100, 'example.php', false ) ) as [$type, $root_length, $main_file, $accepted] ) {
			$plugins  = new ProspectivePluginRepository();
			$executor = new ProspectiveExecutor();
			$lock     = new ProspectiveUpdaterLock();
			$facade   = $this->facade( $plugins, $executor, updater_lock: $lock );
			$this->set_ready_release();
			self::assertNotNull( $this->artifact_path );
			$acquisition                                = new ProspectiveRepositoryReleaseArtifact( $this->artifact_path, '1.2.3', str_repeat( 'a', 40 ), str_repeat( 'A', $root_length ), $main_file );
			ProspectiveRepositoryProvider::$acquisition = $acquisition;
			$result                                     = $facade->install( $type, $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable' );
			if ( $accepted ) {
				self::assertNotSame( 'package_identity_mismatch', $result->code() );
				self::assertSame( 1, $lock->acquire_calls );
			} else {
				self::assertSame( 'package_identity_mismatch', $result->code() );
				self::assertSame( 0, $lock->acquire_calls );
				self::assertSame( 0, $executor->install_calls );
				self::assertSame( 0, $plugins->adoption_calls );
				self::assertSame( 0, $acquisition->handoff_calls );
				self::assertSame( 1, $acquisition->discard_calls );
			}
		}
	}

	public function test_fingerprint_mismatch_cannot_reach_core(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$facade   = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			'v2:' . str_repeat( 'b', 64 ),
			'stable'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'release_invalid', $result->code() );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_fresh_inspect_and_install_reject_non_target_positional_arguments_as_forbidden(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$facade   = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		// Passing a nonce-shaped string into the 6th inspect() / 7th install() slot shifts it into
		// $connect_identifier / $expected_identifier and must fail closed as forbidden.
		$shifted_inspect = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'a1b2c3d4e5' );
		self::assertFalse( $shifted_inspect->successful() );
		self::assertSame( 'forbidden', $shifted_inspect->code() );

		$shifted_install = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'a1b2c3d4e5' );
		self::assertFalse( $shifted_install->successful() );
		self::assertSame( 'forbidden', $shifted_install->code() );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );

		// Omitting optional target identifiers completes a fresh prospective inspect-then-install cleanly.
		$review = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable' );
		self::assertTrue( $review->successful() );
		self::assertSame( 'release_ready', $review->code() );
		$fingerprint = $review->data()['fingerprint'] ?? '';
		self::assertIsString( $fingerprint );

		$install = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', $fingerprint, 'stable' );
		self::assertTrue( $install->successful() );
		self::assertSame( 'installed', $install->code() );
		self::assertSame( 1, $executor->install_calls );
		self::assertSame( 1, $plugins->adoption_calls );
	}

	/** @return iterable<string, array{string, bool, string}> */
	public static function fingerprint_parity_cases(): iterable {
		yield 'valid v2 lowercase hex' => array( self::FINGERPRINT, true, 'release_ready' );
		yield 'wrong prefix' => array( 'v1:' . str_repeat( 'a', 64 ), false, 'unable_to_check' );
		yield 'uppercase hex' => array( 'v2:' . str_repeat( 'A', 64 ), false, 'unable_to_check' );
		yield 'too short' => array( 'v2:' . str_repeat( 'a', 63 ), false, 'unable_to_check' );
		yield 'too long' => array( 'v2:' . str_repeat( 'a', 65 ), false, 'unable_to_check' );
		yield 'trailing newline' => array( self::FINGERPRINT . "\n", false, 'unable_to_check' );
		yield 'empty' => array( '', false, 'unable_to_check' );
	}

	#[DataProvider( 'fingerprint_parity_cases' )]
	public function test_inspect_and_install_enforce_identical_fingerprint_contract( string $fingerprint, bool $valid, string $expected_inspect_code ): void {
		self::assertSame( $valid, NativeProspectiveReleaseFacade::is_valid_fingerprint( $fingerprint ) );

		$plugins                                        = new ProspectivePluginRepository();
		$executor                                       = new ProspectiveExecutor();
		$request                                        = array(
			'provider'   => 'gl',
			'repository' => 'owner/example',
		);
		ProspectiveRepositoryProvider::$inspect_by_type = static fn (): RepositoryReleaseInspection => new RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'a', 40 ), 'example', 'example.php', $fingerprint );
		$facade = $this->facade( $plugins, $executor, provider: new ProspectiveRepositoryProvider( code: 'gl' ) );
		$this->set_ready_release();

		foreach ( array(
			$facade->inspect( 'plugin', $request, '42', 'v1.2.3', 'stable' ),
			$facade->inspect_for_repository( 'plugin', 'gl', 'owner/example', '42', 'v1.2.3', 'stable' ),
		) as $inspected ) {
			self::assertSame( $valid, $inspected->successful() );
			self::assertSame( $expected_inspect_code, $inspected->code() );
			self::assertSame( $valid ? $fingerprint : null, $inspected->data()['fingerprint'] ?? null );
			if ( ! $valid ) {
				self::assertSame( array(), $inspected->data() );
			}
		}
		self::assertSame( $valid ? 2 : 0, ProspectiveRepositoryProvider::$metadata_calls );

		$install = $facade->install( 'plugin', $request, '42', 'v1.2.3', $fingerprint, 'stable' );
		self::assertSame( $valid, $install->successful() );
		self::assertSame( $valid ? 'installed' : 'forbidden', $install->code() );
		self::assertSame( $valid ? 1 : 0, ProspectiveRepositoryProvider::$acquisition_calls );
		self::assertSame( $valid ? 1 : 0, $executor->install_calls );
		if ( ! $valid ) {
			$internal_install = $facade->install_for_repository( 'plugin', 'gl', 'owner/example', '42', 'v1.2.3', $fingerprint, 'stable' );
			self::assertFalse( $internal_install->successful() );
			self::assertSame( 'forbidden', $internal_install->code() );
			self::assertSame( 0, ProspectiveRepositoryProvider::$acquisition_calls );
		}
	}

	public function test_prospective_compatibility_versions_flow_end_to_end_to_rendered_field_error(): void {
		require_once dirname( __DIR__, 2 ) . '/Admin/ReleaseManagement/Support/ReleaseManagementWordPressFunctions.php';
		/** @var list<array{reason:string,detail:?string}> $rejections */
		$rejections = array();
		$bridge     = ( new \RAN\Tests\Support\FakeProtocol13ReleaseBridge(
			inspect_override: static function () use ( &$rejections ): array {
				return array(
					'ok'             => false,
					'code'           => 'package_incompatible',
					'value'          => null,
					'retry_after'    => null,
					'cleanup_status' => 'complete',
					'rejections'     => $rejections,
					'fault'          => null,
				);
			}
		) )->bridge();
		$registry   = new \RAN\RepositoryProvider\ProviderRegistry( array( new ProspectiveRepositoryProvider() ) );
		$facade     = new NativeProspectiveReleaseFacade(
			new \RAN\PackageRepositoryRequestResolver( $registry ),
			new ProspectiveExecutor(),
			new ProspectivePluginRepository(),
			new ProspectiveThemeRepository(),
			new ProspectiveUpdaterLock(),
			$registry,
			static fn ( string $type ): bool => in_array( $type, array( 'plugin', 'theme' ), true ),
			static fn (): int => 7,
			$this->source_guard(),
			static fn (): bool => false,
			static fn (): bool => false,
			release_bridge: $bridge
		);
		$display    = new \RAN\Admin\ReleaseManagement\ReleaseManagementDisplay();
		$site_php   = 1 === preg_match( '/\A(\d+(?:\.\d+){1,3}(?:-(?:alpha|beta|rc)\d*(?:\.\d+)*)?)/i', trim( PHP_VERSION ), $m ) ? $m[1] : PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
		$had_wp     = array_key_exists( 'wp_version', $GLOBALS );
		$prev_wp    = $GLOBALS['wp_version'] ?? null;

		$entry  = static fn ( string $reason, ?string $detail ): array => array(
			'reason' => $reason,
			'detail' => $detail,
		);
		$render = function ( array $entries ) use ( &$rejections, $facade, $display ): string {
			$rejections = $entries;
			$result     = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v2.0.0', 'stable' );
			ob_start();
			$display->render_prospective_inspect_fragment(
				array(
					'type'       => 'plugin',
					'identifier' => '',
					'code'       => $result->code(),
					'successful' => $result->successful(),
					'data'       => $result->data(),
				),
				'plugin',
				'v2.0.0',
				false,
				false,
				'',
				'GitHub',
				'',
				'',
				''
			);
			return (string) ob_get_clean();
		};

		try {
			$GLOBALS['wp_version'] = '6.7.2'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Pins simulated site WordPress version for prospective field error assertions.

			$php_html = $render( array( $entry( 'header_requires_php_unmet', '9.0' ) ) );
			self::assertStringContainsString( 'The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . ').', $php_html );
			self::assertStringNotContainsString( 'WordPress', $php_html );

			$wp_html = $render( array( $entry( 'header_requires_wp_unmet', '9.9' ) ) );
			self::assertStringContainsString( 'The release ZIP requires WordPress 9.9 (this site runs WordPress 6.7.2).', $wp_html );
			self::assertStringNotContainsString( 'PHP', $wp_html );

			$both_html = $render( array( $entry( 'header_requires_php_unmet', '9.0' ), $entry( 'header_requires_wp_unmet', '9.9' ) ) );
			self::assertStringContainsString( 'The release ZIP requires WordPress 9.9 (this site runs WordPress 6.7.2). The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . ').', $both_html );

			$evil_html = $render( array( $entry( 'header_requires_php_unmet', '9.0-visit.evil.example' ) ) );
			self::assertStringContainsString( 'The published release is not compatible with this WordPress site.', $evil_html );
			self::assertStringNotContainsString( 'visit.evil.example', $evil_html );

			unset( $GLOBALS['wp_version'] );
			$no_site_wp = $render( array( $entry( 'header_requires_wp_unmet', '9.9' ) ) );
			self::assertStringContainsString( 'The release ZIP requires WordPress 9.9. No files were changed.', $no_site_wp );
		} finally {
			if ( $had_wp ) {
				$GLOBALS['wp_version'] = $prev_wp; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores prior WordPress version fixture.
			} else {
				unset( $GLOBALS['wp_version'] );
			}
		}
	}
}
