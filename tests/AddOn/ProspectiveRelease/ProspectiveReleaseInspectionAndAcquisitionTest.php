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
use PHPUnit\Framework\Attributes\TestWith;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\ReleaseArtifactCleanupFailure;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\Tests\Support\FakeProtocol13ReleaseBridge;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RuntimeException;
use Throwable;

final class ProspectiveReleaseInspectionAndAcquisitionTest extends NativeProspectiveReleaseFacadeTestCase {

	private static function assert_rate_limited( ProspectiveReleaseResult $result ): void {
		self::assertSame( array( 'unable_to_check', 'rate_limited', 'gh' ), array( $result->code(), $result->data()['provider_failure'] ?? null, $result->data()['rate_limited_provider'] ?? null ) );
		self::assertIsInt( $result->data()['rate_limit']['retry_at'] ?? null );
	}

	private function assert_install_refused_and_cleaned( ProspectiveReleaseResult $result, string $expected_code ): void {
		self::assert_refused( $result, $expected_code );
		$this->assert_no_mutation();
		self::assertSame( 1, $this->lock->release_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_prospective_facade_preserves_carried_provider_failure_and_rate_limit_across_inspect_and_install(): void {
		$GLOBALS['ran_booster_cooldown_transients'] = array();
		try {
			$inspect_facade = $this->facade( provider: new ProspectiveRepositoryProvider( inspection: new ProviderRequestFailed( new ProviderFailure( 'site_filesystem_unsupported' ) ) ) );
			self::assert_refused( $this->inspect_release( $inspect_facade ), 'unable_to_check', array( 'provider_failure' => 'site_filesystem_unsupported' ) );

			$rate_result = $this->inspect_release( $this->facade( provider: new ProspectiveRepositoryProvider( inspection: new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 300 ) ) ) ) );
			self::assert_rate_limited( $rate_result );
			self::assertSame( 'Prospective provider', $rate_result->data()['rate_limit']['provider'] ?? null );
			self::assertSame( $rate_result->data()['rate_limit']['retry_at'], $GLOBALS['ran_booster_cooldown_transients']['ran_booster_anonymous_cooldown_gh']['value'] ?? null );

			self::assert_refused(
				$this->inspect_release(
					$inspect_facade,
					request: array(
						'provider'   => 'gh',
						'repository' => array( 'not-a-string' ),
					)
				),
				'unable_to_check',
				array()
			);

			$install_facade                             = $this->facade();
			ProspectiveRepositoryProvider::$acquisition = new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 180 ) );
			self::assert_rate_limited( $this->install_release( $install_facade ) );

			ProspectiveRepositoryProvider::$acquisition = new ProviderRequestFailed( new ProviderFailure( 'credential_expired' ) );
			self::assert_refused( $this->install_release( $install_facade ), 'unable_to_check', array( 'provider_failure' => 'credential_expired' ) );

			ProspectiveRepositoryProvider::$acquisition = null;
			self::assert_rate_limited( $this->install_release( $this->facade( provider: new ProspectiveRepositoryProvider( resolve_failure: new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 240 ) ) ) ) ) );
			self::assert_refused(
				$this->install_release( $this->facade( provider: new ProspectiveRepositoryProvider( resolve_failure: new ProviderRequestFailed( new ProviderFailure( 'credential_expired' ) ) ) ) ),
				'unable_to_check',
				array( 'provider_failure' => 'credential_expired' )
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

		self::assert_refused( $this->install_release( $this->facade() ), $expected_code, array() );
		self::assertSame( array( 1, 1 ), array( ProspectiveRepositoryProvider::$resolve_calls, ProspectiveRepositoryProvider::$acquisition_calls ) );
		$this->assert_no_mutation();
	}

	public function test_an_acquisition_provider_failure_keeps_the_closed_code_and_logs_only_its_reason(): void {
		ProspectiveRepositoryProvider::$acquisition = new ProviderRequestFailed( new ProviderFailure( 'credential_expired' ) );
		self::assertSame( 'unable_to_check', $this->install_release()->code() );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"reason":"credential_expired","operation":"acquire_release"', $lines[0] );
		self::assertStringContainsString( '"exception_code":"401"', $lines[0] );
		self::assertStringContainsString( '"operation":"acquire_release","provider":"gh"', $lines[0] );
	}

	public function test_an_inspection_read_failure_is_logged_with_its_reason_and_keeps_the_closed_code(): void {
		$result = $this->inspect_release( $this->facade( provider: new ProspectiveRepositoryProvider( inspection: new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 90 ) ) ) ) );
		self::assert_refused( $result, 'unable_to_check' );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"reason":"rate_limited","http_status":429,"retry_after":90', $lines[0] );
		self::assertStringContainsString( '"operation":"inspect_release","provider":"gh"', $lines[0] );
		self::assertStringNotContainsString( 'sentinel-provider-message', $lines[0] );
		self::assertStringNotContainsString( 'ghp_', $lines[0] );
	}

	public function test_core_custody_cleanup_failure_is_preserved_through_install_facade(): void {
		$artifact                  = $this->set_ready_release();
		$artifact->handoff_failure = new ReleaseArtifactCleanupFailure();

		$this->assert_install_refused_and_cleaned( $this->install_release( $this->facade() ), 'installation_cleanup_failed' );
		self::assertSame( array( 1, 1 ), array( $artifact->handoff_calls, $artifact->discard_calls ) );
	}

	#[TestWith( array( 'source_conflict', 'release_repository_conflict' ), 'source conflict during handoff' )]
	#[TestWith( array( 'target_created', 'package_already_exists' ), 'target created during handoff' )]
	public function test_handoff_race_refuses_before_executor_and_cleans_custody( string $race, string $expected_code ): void {
		$facade                                = $this->facade();
		$this->set_ready_release()->on_handoff = function () use ( $race ): void {
			if ( 'source_conflict' === $race ) {
				self::assertNotNull( $this->source_guard_database );
				$this->source_guard_database->rows = array( self::conflict_row() );
			} else {
				$this->plugins->installed = true;
			}
		};

		$this->assert_install_refused_and_cleaned( $this->install_release( $facade ), $expected_code );
	}

	// Its own process, so the plugin root it defines for the announced path never leaks into other test worlds.
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_successful_install_uses_core_executor_and_adopts_release_asset_with_manual_policy(): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/ran-booster-prospective-plugins' );
		}
		$facade    = $this->facade( user_id: 17 );
		$artifact  = $this->set_ready_release();
		$lock_held = array();
		Recorder::listen(
			function () use ( &$lock_held ): void {
				$lock_held[] = $this->lock->acquire_calls > $this->lock->release_calls;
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
		self::assertSame( array( 1, 'example', null, 1, 17 ), array( $this->executor->install_calls, $this->executor->package_slug, $this->executor->subdirectory, $this->plugins->adoption_calls, $this->plugins->adoption_user_id ) );
		self::assertInstanceOf( Plugin::class, $this->plugins->adopted_package );
		self::assertSame(
			array( PackageSource::RELEASE_ASSET, 1, DeploymentPolicy::MANUAL, 'gh', 'owner/example', '123456789', 'main' ),
			array( $this->plugins->adopted_package->get_source(), $this->plugins->adopted_package->get_source_revision(), $this->plugins->adopted_package->get_deployment_policy(), $this->plugins->adopted_package->get_provider_code(), (string) $this->plugins->adopted_package->get_repository(), $this->plugins->adopted_package->get_provider_repository_id(), $this->plugins->adopted_package->get_branch() )
		);
		self::assertSame( array( 'example', 'example.php', 'prerelease' ), array( $this->plugins->adopted_configuration?->package_root(), $this->plugins->adopted_configuration?->metadata_file(), $this->plugins->adopted_configuration?->channel() ) );
		if ( ! isset( ProspectiveRepositoryProvider::$acquisition_input['repository'] ) ) {
			self::fail( 'Expected the repository in the recorded release request.' );
		}
		self::assertSame(
			array( 'plugin', 'owner/example', '123456789', '42', 'v1.2.3', self::FINGERPRINT, 'prerelease' ),
			array( ProspectiveRepositoryProvider::$acquisition_input['package_type'] ?? null, ProspectiveRepositoryProvider::$acquisition_input['repository']->locator, ProspectiveRepositoryProvider::$acquisition_input['repository']->provider_repository_id, ProspectiveRepositoryProvider::$acquisition_input['release_id'] ?? null, ProspectiveRepositoryProvider::$acquisition_input['tag'] ?? null, ProspectiveRepositoryProvider::$acquisition_input['fingerprint'] ?? null, ProspectiveRepositoryProvider::$acquisition_input['channel'] ?? null )
		);
		self::assertSame( array( 1, 0, 1, 1 ), array( $artifact->handoff_calls, $artifact->discard_calls, $this->lock->acquire_calls, $this->lock->release_calls ) );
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
		$facade    = $this->facade();
		$this->set_ready_release();

		$inspection = $this->inspect_release( $facade, release_id: $opaque_id );
		self::assertTrue( $inspection->successful() );
		self::assertSame( array( $opaque_id, $opaque_id ), array( $inspection->data()['release_id'] ?? null, ProspectiveRepositoryProvider::$inspection_input['release_id'] ?? null ) );

		$installation = $this->install_release( $facade, release_id: $opaque_id, fingerprint: (string) ( $inspection->data()['fingerprint'] ?? '' ) );
		self::assertTrue( $installation->successful() );
		self::assertSame( array( 'installed', $opaque_id ), array( $installation->code(), ProspectiveRepositoryProvider::$acquisition_input['release_id'] ?? null ) );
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
		if ( ! isset( ProspectiveRepositoryProvider::$inspection_input['repository'] ) ) {
			self::fail( 'Expected the repository in the recorded release request.' );
		}
		self::assertSame(
			array( 1, 1, 'plugin', 'owner/example', '123456789', '42', 'v1.2.3', 'stable' ),
			array( ProspectiveRepositoryProvider::$inspection_calls, ProspectiveRepositoryProvider::$metadata_calls, ProspectiveRepositoryProvider::$inspection_input['package_type'] ?? null, ProspectiveRepositoryProvider::$inspection_input['repository']->locator, ProspectiveRepositoryProvider::$inspection_input['repository']->provider_repository_id, ProspectiveRepositoryProvider::$inspection_input['release_id'] ?? null, ProspectiveRepositoryProvider::$inspection_input['tag'] ?? null, ProspectiveRepositoryProvider::$inspection_input['channel'] ?? null )
		);
	}

	public function test_inspect_requires_release_support_before_repository_resolution(): void {
		$provider = new ProspectivePartialReleaseProvider();
		self::assert_refused( $this->inspect_release( $this->facade( provider: $provider ) ), 'unsupported_provider' );
		self::assertSame( 0, $provider->resolve_calls );
	}

	public function test_inspect_maps_only_closed_provider_rejections(): void {
		$cases = array(
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'release_invalid' ), array() ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'release_incompatible' ), array() ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'archive_php_requirement_incompatible' ), array( 'rejection_reason' => 'package_compatibility_invalid' ) ),
			array( 'release_invalid', RepositoryReleaseRejected::for_reason( 'archive_wordpress_requirement_incompatible' ), array( 'rejection_reason' => 'package_compatibility_invalid' ) ),
			array( 'unable_to_check', new RuntimeException( 'provider-secret-message' ), array() ),
		);
		foreach ( array( 'digest_missing', 'download_digest_mismatch', 'package_asset_missing', 'package_asset_ambiguous', 'package_header_missing', 'package_header_invalid', 'package_header_ambiguous', 'release_version_mismatch', 'release_version_invalid', 'package_update_uri_missing', 'package_update_uri_invalid', 'package_archive_too_large', 'package_archive_size_invalid', 'package_archive_unreadable', 'package_archive_entry_limit', 'package_archive_path_unsafe', 'package_archive_path_duplicate', 'package_archive_root_invalid' ) as $reason ) {
			$cases[] = array( 'release_invalid', RepositoryReleaseRejected::for_reason( $reason ), array( 'rejection_reason' => $reason ) );
		}

		foreach ( $cases as [ $expected_code, $failure, $expected_data ] ) {
			self::assert_refused( $this->inspect_release( $this->facade( provider: new ProspectiveRepositoryProvider( inspection: $failure ) ) ), $expected_code, $expected_data );
		}
		self::assertSame( 0, ProspectiveRepositoryProvider::$metadata_calls );
	}

	public function test_install_check_names_a_release_that_holds_the_other_package_type(): void {
		$header_missing = array( 'rejection_reason' => 'package_header_missing' );
		foreach ( array(
			'theme release on Install a plugin'          => array( 'plugin', ProspectiveRepositoryProvider::default_inspection(), array( 'rejection_reason' => 'package_type_mismatch' ) ),
			'plugin release with a later header failure' => array( 'theme', RepositoryReleaseRejected::for_reason( 'package_update_uri_invalid' ), array( 'rejection_reason' => 'package_type_mismatch' ) ),
			'neither type keeps the missing header'      => array( 'plugin', RepositoryReleaseRejected::for_reason( 'package_header_missing' ), $header_missing ),
			'an unexplained other-type rejection'        => array( 'theme', RepositoryReleaseRejected::for_reason( 'release_incompatible' ), $header_missing ),
			'a failed other-type read'                   => array( 'plugin', new RuntimeException( 'provider-secret-message' ), $header_missing ),
			'a different release from the other read'    => array( 'plugin', ProspectiveRepositoryProvider::default_inspection( '43' ), $header_missing ),
		) as $label => [ $type, $other, $expected_data ] ) {
			$types = array();
			ProspectiveRepositoryProvider::$inspect_by_type = static function ( string $inspected ) use ( $type, $other, &$types ): RepositoryReleaseInspection|Throwable {
				$types[] = $inspected;
				return $inspected === $type ? RepositoryReleaseRejected::for_reason( 'package_header_missing' ) : $other;
			};
			self::assert_refused( $this->inspect_release( $this->facade(), type: $type ), 'release_invalid', $expected_data, $label );
			self::assertSame( array( $type, 'theme' === $type ? 'plugin' : 'theme' ), $types, $label );
		}

		// Only a header rejection looks for the other type, and Core's internal inspection never does.
		$types = array();
		ProspectiveRepositoryProvider::$inspect_by_type = static function ( string $inspected ) use ( &$types ): Throwable {
			$types[] = $inspected;
			return RepositoryReleaseRejected::for_reason( 'plugin' === $inspected ? 'digest_missing' : 'package_header_missing' );
		};
		$facade = $this->facade();
		self::assertSame( array( 'rejection_reason' => 'digest_missing' ), $this->inspect_release( $facade )->data() );
		self::assertSame( array( 'rejection_reason' => 'package_header_missing' ), $facade->inspect_for_repository( 'theme', 'gh', 'owner/example', '42', 'v1.2.3', 'stable' )->data() );
		self::assertSame( array( 'plugin', 'theme' ), $types );
		self::assertSame( 0, ProspectiveRepositoryProvider::$metadata_calls );
	}

	public function test_inspect_rejects_provider_identity_drift_before_metadata_projection(): void {
		foreach ( array(
			array( '43', 'v1.2.3', '1.2.3', 'a' ),
			array( '42', 'v1.2.4', '1.2.4', 'b' ),
		) as [ $release_id, $tag, $version, $commit_char ] ) {
			$inspection = new RepositoryReleaseInspection( $release_id, $tag, $version, str_repeat( $commit_char, 40 ), 'example', 'example.php', self::FINGERPRINT );
			self::assert_refused( $this->inspect_release( $this->facade( provider: new ProspectiveRepositoryProvider( inspection: $inspection ) ) ), 'release_invalid' );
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
		$inspection = ProspectiveRepositoryProvider::default_inspection( root: str_repeat( 'A', $root_length ), main_file: $main_file );
		$result     = $this->inspect_release( $this->facade( provider: new ProspectiveRepositoryProvider( inspection: $inspection ) ), type: $type );

		self::assertSame( $accepted, $result->successful(), $type . ':' . strlen( $inspection->package_root . '/' . $main_file ) );
		self::assertSame( $accepted ? 'release_ready' : 'release_invalid', $result->code() );
		if ( ! $accepted ) {
			self::assertSame( array( 'rejection_reason' => 'package_identity_mismatch' ), $result->data() );
		}
		self::assertSame( array( $accepted ? 1 : 0, 0 ), array( ProspectiveRepositoryProvider::$metadata_calls, ProspectiveRepositoryProvider::$acquisition_calls ) );
	}

	#[DataProvider( 'type_specific_identity_bound_cases' )]
	public function test_acquired_type_and_complete_identity_are_checked_without_an_expected_identifier( string $type, int $root_length, string $main_file, bool $accepted ): void {
		$acquisition = $this->set_ready_release( $main_file, str_repeat( 'A', $root_length ) );
		$result      = $this->install_release( $this->facade(), type: $type );

		if ( $accepted ) {
			self::assertNotSame( 'package_identity_mismatch', $result->code() );
			self::assertSame( 1, $this->lock->acquire_calls );
		} else {
			self::assertSame( array( 'package_identity_mismatch', 0, 0, 1 ), array( $result->code(), $this->lock->acquire_calls, $acquisition->handoff_calls, $acquisition->discard_calls ) );
			$this->assert_no_mutation();
		}
	}

	public function test_fingerprint_mismatch_cannot_reach_core(): void {
		$this->set_ready_release();
		self::assert_refused( $this->install_release( $this->facade(), fingerprint: 'v2:' . str_repeat( 'b', 64 ) ), 'release_invalid' );
		$this->assert_no_mutation();
	}

	public function test_fresh_inspect_and_install_reject_non_target_positional_arguments_as_forbidden(): void {
		$facade = $this->facade();
		$this->set_ready_release();

		// Passing a nonce-shaped string into the 6th inspect() / 7th install() slot shifts it into target identifier and fails closed.
		self::assert_refused( $this->inspect_release( $facade, connect_identifier: 'a1b2c3d4e5' ), 'forbidden' );
		self::assert_refused( $this->install_release( $facade, identifier: 'a1b2c3d4e5' ), 'forbidden' );
		$this->assert_no_mutation();

		$review = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable' );
		self::assertTrue( $review->successful() );
		self::assertSame( 'release_ready', $review->code() );
		$fingerprint = $review->data()['fingerprint'] ?? '';
		self::assertIsString( $fingerprint );

		$install = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', $fingerprint, 'stable' );
		self::assertTrue( $install->successful() );
		self::assertSame( array( 'installed', 1, 1 ), array( $install->code(), $this->executor->install_calls, $this->plugins->adoption_calls ) );
	}

	#[TestWith( array( self::FINGERPRINT, true, 'release_ready' ), 'valid v2 lowercase hex' )]
	#[TestWith( array( 'v1:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', false, 'unable_to_check' ), 'wrong prefix' )]
	#[TestWith( array( 'v2:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', false, 'unable_to_check' ), 'uppercase hex' )]
	#[TestWith( array( 'v2:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', false, 'unable_to_check' ), 'too short' )]
	#[TestWith( array( 'v2:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', false, 'unable_to_check' ), 'too long' )]
	#[TestWith( array( self::FINGERPRINT . "\n", false, 'unable_to_check' ), 'trailing newline' )]
	#[TestWith( array( '', false, 'unable_to_check' ), 'empty' )]
	public function test_inspect_and_install_enforce_identical_fingerprint_contract( string $fingerprint, bool $valid, string $expected_inspect_code ): void {
		self::assertSame( $valid, NativeProspectiveReleaseFacade::is_valid_fingerprint( $fingerprint ) );

		$request                                        = array(
			'provider'   => 'gl',
			'repository' => 'owner/example',
		);
		ProspectiveRepositoryProvider::$inspect_by_type = static fn (): RepositoryReleaseInspection => ProspectiveRepositoryProvider::default_inspection( fingerprint: $fingerprint );
		$facade = $this->facade( provider: new ProspectiveRepositoryProvider( code: 'gl' ) );
		$this->set_ready_release();

		foreach ( array( $this->inspect_release( $facade, request: $request ), $facade->inspect_for_repository( 'plugin', 'gl', 'owner/example', '42', 'v1.2.3', 'stable' ) ) as $inspected ) {
			self::assertSame( array( $valid, $expected_inspect_code, $valid ? $fingerprint : null ), array( $inspected->successful(), $inspected->code(), $inspected->data()['fingerprint'] ?? null ) );
			if ( ! $valid ) {
				self::assertSame( array(), $inspected->data() );
			}
		}
		self::assertSame( $valid ? 2 : 0, ProspectiveRepositoryProvider::$metadata_calls );

		$install = $this->install_release( $facade, request: $request, fingerprint: $fingerprint );
		self::assertSame( array( $valid, $valid ? 'installed' : 'forbidden', $valid ? 1 : 0, $valid ? 1 : 0 ), array( $install->successful(), $install->code(), ProspectiveRepositoryProvider::$acquisition_calls, $this->executor->install_calls ) );
		if ( ! $valid ) {
			self::assert_refused( $facade->install_for_repository( 'plugin', 'gl', 'owner/example', '42', 'v1.2.3', $fingerprint, 'stable' ), 'forbidden' );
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
		$facade     = $this->facade( release_bridge: $bridge );
		$display    = new ReleaseManagementDisplay();
		$site_php   = 1 === preg_match( '/\A(\d+(?:\.\d+){1,3}(?:-(?:alpha|beta|rc)\d*(?:\.\d+)*)?)/i', trim( PHP_VERSION ), $m ) ? $m[1] : PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
		$had_wp     = array_key_exists( 'wp_version', $GLOBALS );
		$prev_wp    = $GLOBALS['wp_version'] ?? null;
		$entry      = static fn ( string $reason, ?string $detail ): array => array(
			'reason' => $reason,
			'detail' => $detail,
		);
		$render     = function ( array $entries ) use ( &$rejections, $facade, $display ): string {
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
			self::set_wp_version( '6.7.2' );
			foreach ( array(
				array( array( $entry( 'header_requires_php_unmet', '9.0' ) ), 'The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . ').', 'WordPress' ),
				array( array( $entry( 'header_requires_wp_unmet', '9.9' ) ), 'The release ZIP requires WordPress 9.9 (this site runs WordPress 6.7.2).', 'PHP' ),
				array( array( $entry( 'header_requires_php_unmet', '9.0' ), $entry( 'header_requires_wp_unmet', '9.9' ) ), 'The release ZIP requires WordPress 9.9 (this site runs WordPress 6.7.2). The release ZIP requires PHP 9.0 (this site runs PHP ' . $site_php . ').', null ),
				array( array( $entry( 'header_requires_php_unmet', '9.0-visit.evil.example' ) ), 'The published release is not compatible with this WordPress site.', 'visit.evil.example' ),
			) as [ $entries, $expected, $forbidden ] ) {
				$html = $render( $entries );
				self::assertStringContainsString( $expected, $html );
				if ( null !== $forbidden ) {
					self::assertStringNotContainsString( $forbidden, $html );
				}
			}
			unset( $GLOBALS['wp_version'] );
			self::assertStringContainsString( 'The release ZIP requires WordPress 9.9. No files were changed.', $render( array( $entry( 'header_requires_wp_unmet', '9.9' ) ) ) );
		} finally {
			if ( $had_wp ) {
				self::set_wp_version( $prev_wp );
			} else {
				unset( $GLOBALS['wp_version'] );
			}
		}
	}

	private static function set_wp_version( mixed $version ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Pins and restores simulated site WordPress version for compatibility error assertions.
		$GLOBALS['wp_version'] = $version;
	}
}
