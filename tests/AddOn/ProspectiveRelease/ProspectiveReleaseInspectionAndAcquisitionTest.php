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
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\ReleaseArtifactCleanupFailure;
use RAN\PackageRepositoryRequestResolver;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\Tests\Support\FakeProtocol13ReleaseBridge;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RuntimeException;
use Throwable;

final class ProspectiveReleaseInspectionAndAcquisitionTest extends NativeProspectiveReleaseFacadeTestCase {

	private function default_facade( ?RepositoryProvider $provider = null ): NativeProspectiveReleaseFacade {
		return $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: $provider );
	}

	/** @param ?array<string, mixed> $request */
	private function inspect_release( ?NativeProspectiveReleaseFacade $facade = null, string $type = 'plugin', ?array $request = null, string $release_id = '42', string $tag = 'v1.2.3', ?string $connect_identifier = null ): ProspectiveReleaseResult {
		return ( $facade ?? $this->default_facade() )->inspect( $type, $request ?? $this->repository_request(), $release_id, $tag, 'stable', $connect_identifier );
	}

	/**
	 * @param ?array<string, mixed> $request
	 * @param 'stable'|'prerelease' $channel
	 */
	private function install_release( ?NativeProspectiveReleaseFacade $facade = null, string $type = 'plugin', ?array $request = null, string $release_id = '42', string $fingerprint = self::FINGERPRINT, string $channel = 'stable', ?string $expected_identifier = null ): ProspectiveReleaseResult {
		return ( $facade ?? $this->default_facade() )->install( $type, $request ?? $this->repository_request(), $release_id, 'v1.2.3', $fingerprint, $channel, $expected_identifier );
	}

	private static function assert_provider_failure( ProspectiveReleaseResult $result, string $reason ): void {
		self::assertSame( 'unable_to_check', $result->code() );
		self::assertSame( array( 'provider_failure' => $reason ), $result->data() );
	}

	private static function assert_rate_limited( ProspectiveReleaseResult $result ): void {
		self::assertSame( 'unable_to_check', $result->code() );
		self::assertSame( 'rate_limited', $result->data()['provider_failure'] ?? null );
		self::assertSame( 'gh', $result->data()['rate_limited_provider'] ?? null );
		self::assertIsInt( $result->data()['rate_limit']['retry_at'] ?? null );
	}

	private function assert_install_refused_and_cleaned(
		ProspectiveReleaseResult $result,
		string $expected_code,
		ProspectiveExecutor $executor,
		ProspectivePluginRepository $plugins,
		ProspectiveUpdaterLock $lock
	): void {
		self::assertFalse( $result->successful() );
		self::assertSame( $expected_code, $result->code() );
		self::assertSame( array(), Recorder::fired() );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertSame( 1, $lock->release_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_prospective_facade_preserves_carried_provider_failure_and_rate_limit_across_inspect_and_install(): void {
		$GLOBALS['ran_booster_cooldown_transients'] = array();
		try {
			// 1. run_inspect() preserves non-rate-limit ProviderFailure reasons.
			$inspect_facade = $this->default_facade(
				new ProspectiveRepositoryProvider( inspection: new ProviderRequestFailed( new ProviderFailure( 'site_filesystem_unsupported' ) ) )
			);
			self::assert_provider_failure( $this->inspect_release( $inspect_facade ), 'site_filesystem_unsupported' );

			// 2. run_inspect() preserves rate_limited cooldown metadata and records anonymous cooldown.
			$rate_result = $this->inspect_release(
				$this->default_facade(
					new ProspectiveRepositoryProvider( inspection: new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 300 ) ) )
				)
			);
			self::assert_rate_limited( $rate_result );
			self::assertSame( 'Prospective provider', $rate_result->data()['rate_limit']['provider'] ?? null );
			self::assertSame(
				$rate_result->data()['rate_limit']['retry_at'],
				$GLOBALS['ran_booster_cooldown_transients']['ran_booster_anonymous_cooldown_gh']['value'] ?? null
			);

			// 3. inspect() decode_request() failure path preserves empty closed failure payload.
			$decode_result = $this->inspect_release(
				$inspect_facade,
				request: array(
					'provider'   => 'gh',
					'repository' => array( 'not-a-string' ),
				)
			);
			self::assertSame( 'unable_to_check', $decode_result->code() );
			self::assertSame( array(), $decode_result->data() );

			// 4. run_install() preserves carried ProviderFailure (including rate_limited cooldown metadata).
			$install_facade                             = $this->default_facade();
			ProspectiveRepositoryProvider::$acquisition = new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 180 ) );
			self::assert_rate_limited( $this->install_release( $install_facade ) );

			ProspectiveRepositoryProvider::$acquisition = new ProviderRequestFailed( new ProviderFailure( 'credential_expired' ) );
			self::assert_provider_failure( $this->install_release( $install_facade ), 'credential_expired' );

			// 5. Repository resolution during install() preserves closed ProviderFailure and rate-limit metadata.
			ProspectiveRepositoryProvider::$acquisition = null;
			self::assert_rate_limited(
				$this->install_release(
					$this->default_facade(
						new ProspectiveRepositoryProvider( resolve_failure: new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 240 ) ) )
					)
				)
			);
			self::assert_provider_failure(
				$this->install_release(
					$this->default_facade(
						new ProspectiveRepositoryProvider( resolve_failure: new ProviderRequestFailed( new ProviderFailure( 'credential_expired' ) ) )
					)
				),
				'credential_expired'
			);
		} finally {
			unset( $GLOBALS['ran_booster_cooldown_transients'] );
		}
	}

	/** @return iterable<string, array{Throwable, string}> */
	public static function pre_install_acquisition_failure_cases(): iterable {
		yield 'failed exact validation' => array( RepositoryReleaseRejected::for_reason( 'release_invalid' ), 'release_invalid' );
		yield 'operational acquisition failure' => array( new RuntimeException( 'provider-secret-message' ), 'unable_to_check' );
		yield 'changed release at acquisition' => array( RepositoryReleaseRejected::for_reason( 'release_changed' ), 'release_changed' );
		yield 'provider acquisition cleanup failure' => array( RepositoryReleaseRejected::for_reason( 'cleanup_failed' ), 'installation_cleanup_failed' );
	}

	#[DataProvider( 'pre_install_acquisition_failure_cases' )]
	public function test_acquisition_failure_refuses_before_install_without_persisting( Throwable $failure, string $expected_code ): void {
		ProspectiveRepositoryProvider::$acquisition = $failure;
		$plugins                                    = new ProspectivePluginRepository();
		$executor                                   = new ProspectiveExecutor();
		$result                                     = $this->install_release( $this->facade( $plugins, $executor ) );

		self::assertFalse( $result->successful() );
		self::assertSame( $expected_code, $result->code() );
		self::assertSame( array(), $result->data() );
		self::assertSame( 1, ProspectiveRepositoryProvider::$resolve_calls );
		self::assertSame( 1, ProspectiveRepositoryProvider::$acquisition_calls );
		self::assertSame( array(), Recorder::fired() );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_an_acquisition_provider_failure_keeps_the_closed_code_and_logs_only_its_reason(): void {
		ProspectiveRepositoryProvider::$acquisition = new ProviderRequestFailed( new ProviderFailure( 'credential_expired' ) );
		$result                                     = $this->install_release();

		self::assertSame( 'unable_to_check', $result->code() );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"reason":"credential_expired","operation":"acquire_release"', $lines[0] );
		self::assertStringContainsString( '"exception_code":"401"', $lines[0] );
		self::assertStringContainsString( '"operation":"acquire_release","provider":"gh"', $lines[0] );
	}

	public function test_an_inspection_read_failure_is_logged_with_its_reason_and_keeps_the_closed_code(): void {
		$facade = $this->default_facade(
			new ProspectiveRepositoryProvider( inspection: new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 90 ) ) )
		);
		$result = $this->inspect_release( $facade );

		self::assertFalse( $result->successful() );
		self::assertSame( 'unable_to_check', $result->code() );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"reason":"rate_limited","http_status":429,"retry_after":90', $lines[0] );
		self::assertStringContainsString( '"operation":"inspect_release","provider":"gh"', $lines[0] );
		self::assertStringNotContainsString( 'sentinel-provider-message', $lines[0] );
		self::assertStringNotContainsString( 'ghp_', $lines[0] );
	}

	public function test_core_custody_cleanup_failure_is_preserved_through_install_facade(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$lock     = new ProspectiveUpdaterLock();
		$facade   = $this->facade( $plugins, $executor, 7, $lock );
		$this->set_ready_release();
		$this->ready_acquisition()->handoff_failure = new ReleaseArtifactCleanupFailure();

		$this->assert_install_refused_and_cleaned( $this->install_release( $facade ), 'installation_cleanup_failed', $executor, $plugins, $lock );
		self::assertSame( 1, $this->ready_acquisition()->handoff_calls );
		self::assertSame( 1, $this->ready_acquisition()->discard_calls );
	}

	public function test_handoff_source_conflict_refuses_before_executor_and_cleans_custody(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$lock     = new ProspectiveUpdaterLock();
		$facade   = $this->facade( $plugins, $executor, updater_lock: $lock );
		$this->set_ready_release();
		$this->ready_acquisition()->on_handoff = function (): void {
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

		$this->assert_install_refused_and_cleaned( $this->install_release( $facade ), 'release_repository_conflict', $executor, $plugins, $lock );
	}

	public function test_handoff_target_creation_refuses_before_executor_and_cleans_custody(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$lock     = new ProspectiveUpdaterLock();
		$facade   = $this->facade( $plugins, $executor, updater_lock: $lock );
		$this->set_ready_release();
		$this->ready_acquisition()->on_handoff = static function () use ( $plugins ): void {
			$plugins->installed = true;
		};

		$this->assert_install_refused_and_cleaned( $this->install_release( $facade ), 'package_already_exists', $executor, $plugins, $lock );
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

		$result = $this->install_release( $facade, channel: 'prerelease' );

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
		$facade    = $this->default_facade();
		$this->set_ready_release();

		$inspection = $this->inspect_release( $facade, release_id: $opaque_id );
		self::assertTrue( $inspection->successful() );
		self::assertSame( $opaque_id, $inspection->data()['release_id'] ?? null );
		self::assertSame( $opaque_id, ProspectiveRepositoryProvider::$inspection_input['release_id'] ?? null );

		$installation = $this->install_release(
			$facade,
			release_id: $opaque_id,
			fingerprint: (string) ( $inspection->data()['fingerprint'] ?? '' )
		);
		self::assertTrue( $installation->successful() );
		self::assertSame( 'installed', $installation->code() );
		self::assertSame( $opaque_id, ProspectiveRepositoryProvider::$acquisition_input['release_id'] ?? null );
	}

	public function test_inspect_returns_the_fingerprint_required_for_install_continuity(): void {
		$result = $this->inspect_release();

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
		$result   = $this->inspect_release( $this->default_facade( $provider ) );

		self::assertFalse( $result->successful() );
		self::assertSame( 'unsupported_provider', $result->code() );
		self::assertSame( 0, $provider->resolve_calls );
	}

	public function test_inspect_maps_only_closed_provider_rejections(): void {
		$passthrough_reasons = array(
			'digest_missing',
			'download_digest_mismatch',
			'package_asset_missing',
			'package_asset_ambiguous',
			'package_header_missing',
			'package_header_invalid',
			'package_header_ambiguous',
			'release_version_mismatch',
			'release_version_invalid',
			'package_update_uri_missing',
			'package_update_uri_invalid',
			'package_archive_too_large',
			'package_archive_size_invalid',
			'package_archive_unreadable',
			'package_archive_entry_limit',
			'package_archive_path_unsafe',
			'package_archive_path_duplicate',
			'package_archive_root_invalid',
		);
		$cases               = array(
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'release_invalid' ), array() ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'release_incompatible' ), array() ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'archive_php_requirement_incompatible' ), array( 'rejection_reason' => 'package_compatibility_invalid' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'archive_wordpress_requirement_incompatible' ), array( 'rejection_reason' => 'package_compatibility_invalid' ) ),
			array( 'unable_to_check', new RuntimeException( 'provider-secret-message' ), array() ),
		);
		foreach ( $passthrough_reasons as $reason ) {
			$cases[] = array( 'release_invalid', RepositoryReleaseRejected::for_reason( $reason ), array( 'rejection_reason' => $reason ) );
		}

		foreach ( $cases as [ $expected_code, $failure, $expected_data ] ) {
			$result = $this->inspect_release( $this->default_facade( new ProspectiveRepositoryProvider( inspection: $failure ) ) );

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
			$result = $this->inspect_release( $this->default_facade(), type: $type );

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
		$facade = $this->default_facade();
		self::assertSame( array( 'rejection_reason' => 'digest_missing' ), $this->inspect_release( $facade )->data() );
		self::assertSame( array( 'rejection_reason' => 'package_header_missing' ), $facade->inspect_for_repository( 'theme', 'gh', 'owner/example', '42', 'v1.2.3', 'stable' )->data() );
		self::assertSame( array( 'plugin', 'theme' ), $types );
		self::assertSame( 0, ProspectiveRepositoryProvider::$metadata_calls );
	}

	public function test_inspect_rejects_provider_identity_drift_before_metadata_projection(): void {
		$drifted = array(
			array( '43', 'v1.2.3', '1.2.3', 'a' ),
			array( '42', 'v1.2.4', '1.2.4', 'b' ),
		);

		foreach ( $drifted as [ $release_id, $tag, $version, $commit_char ] ) {
			$inspection = new RepositoryReleaseInspection( $release_id, $tag, $version, str_repeat( $commit_char, 40 ), 'example', 'example.php', self::FINGERPRINT );
			$result     = $this->inspect_release( $this->default_facade( new ProspectiveRepositoryProvider( inspection: $inspection ) ) );

			self::assertFalse( $result->successful() );
			self::assertSame( 'release_invalid', $result->code() );
		}
		self::assertSame( 0, ProspectiveRepositoryProvider::$metadata_calls );
	}

	/** @return iterable<string, array{string, int, string, bool}> */
	public static function type_specific_identity_bound_cases(): iterable {
		yield 'plugin at max identity length' => array( 'plugin', 150, str_repeat( 'b', 100 ) . '.php', true );
		yield 'plugin over max identity length' => array( 'plugin', 151, str_repeat( 'b', 100 ) . '.php', false );
		yield 'plugin with stylesheet main file' => array( 'plugin', 100, 'style.css', false );
		yield 'theme at max root length' => array( 'theme', 191, 'style.css', true );
		yield 'theme with php main file' => array( 'theme', 100, 'example.php', false );
	}

	#[DataProvider( 'type_specific_identity_bound_cases' )]
	public function test_inspection_bounds_the_complete_type_specific_identity_before_readiness( string $type, int $root_length, string $main_file, bool $accepted ): void {
		$inspection = new RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'a', 40 ), str_repeat( 'A', $root_length ), $main_file, self::FINGERPRINT );
		$result     = $this->inspect_release( $this->default_facade( new ProspectiveRepositoryProvider( inspection: $inspection ) ), type: $type );

		self::assertSame( $accepted, $result->successful(), $type . ':' . strlen( $inspection->package_root . '/' . $main_file ) );
		self::assertSame( $accepted ? 'release_ready' : 'release_invalid', $result->code() );
		if ( ! $accepted ) {
			self::assertSame( array( 'rejection_reason' => 'package_identity_mismatch' ), $result->data() );
		}
		self::assertSame( $accepted ? 1 : 0, ProspectiveRepositoryProvider::$metadata_calls );
		self::assertSame( 0, ProspectiveRepositoryProvider::$acquisition_calls );
	}

	#[DataProvider( 'type_specific_identity_bound_cases' )]
	public function test_acquired_type_and_complete_identity_are_checked_without_an_expected_identifier( string $type, int $root_length, string $main_file, bool $accepted ): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$lock     = new ProspectiveUpdaterLock();
		$facade   = $this->facade( $plugins, $executor, updater_lock: $lock );
		$this->set_ready_release();
		self::assertNotNull( $this->artifact_path );
		$acquisition                                = new ProspectiveRepositoryReleaseArtifact( $this->artifact_path, '1.2.3', str_repeat( 'a', 40 ), str_repeat( 'A', $root_length ), $main_file );
		ProspectiveRepositoryProvider::$acquisition = $acquisition;
		$result                                     = $this->install_release( $facade, type: $type );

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

	public function test_fingerprint_mismatch_cannot_reach_core(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$facade   = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $this->install_release( $facade, fingerprint: 'v2:' . str_repeat( 'b', 64 ) );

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
		$shifted_inspect = $this->inspect_release( $facade, connect_identifier: 'a1b2c3d4e5' );
		self::assertFalse( $shifted_inspect->successful() );
		self::assertSame( 'forbidden', $shifted_inspect->code() );

		$shifted_install = $this->install_release( $facade, expected_identifier: 'a1b2c3d4e5' );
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
			$this->inspect_release( $facade, request: $request ),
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

		$install = $this->install_release( $facade, request: $request, fingerprint: $fingerprint );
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
		$bridge     = ( new FakeProtocol13ReleaseBridge(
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
		$registry   = new ProviderRegistry( array( new ProspectiveRepositoryProvider() ) );
		$facade     = new NativeProspectiveReleaseFacade(
			new PackageRepositoryRequestResolver( $registry ),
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
		$display    = new ReleaseManagementDisplay();
		$site_php   = 1 === preg_match( '/\A(\d+(?:\.\d+){1,3}(?:-(?:alpha|beta|rc)\d*(?:\.\d+)*)?)/i', trim( PHP_VERSION ), $m ) ? $m[1] : PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
		$had_wp     = array_key_exists( 'wp_version', $GLOBALS );
		$prev_wp    = $GLOBALS['wp_version'] ?? null;

		$entry  = static fn ( string $reason, ?string $detail ): array => array(
			'reason' => $reason,
			'detail' => $detail,
		);
		$render = function ( array $entries ) use ( &$rejections, $facade, $display ): string {
			$rejections = $entries;
			$result     = $this->inspect_release( $facade, tag: 'v2.0.0' );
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

			$cases = array(
				array( array( $entry( 'header_requires_php_unmet', '9.0' ) ), 'The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . ').', 'WordPress' ),
				array( array( $entry( 'header_requires_wp_unmet', '9.9' ) ), 'The release ZIP requires WordPress 9.9 (this site runs WordPress 6.7.2).', 'PHP' ),
				array( array( $entry( 'header_requires_php_unmet', '9.0' ), $entry( 'header_requires_wp_unmet', '9.9' ) ), 'The release ZIP requires WordPress 9.9 (this site runs WordPress 6.7.2). The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . ').', null ),
				array( array( $entry( 'header_requires_php_unmet', '9.0-visit.evil.example' ) ), 'The published release is not compatible with this WordPress site.', 'visit.evil.example' ),
			);
			foreach ( $cases as [ $entries, $expected, $forbidden ] ) {
				$html = $render( $entries );
				self::assertStringContainsString( $expected, $html );
				if ( null !== $forbidden ) {
					self::assertStringNotContainsString( $forbidden, $html );
				}
			}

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
