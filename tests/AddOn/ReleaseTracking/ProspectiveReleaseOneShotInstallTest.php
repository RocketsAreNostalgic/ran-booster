<?php
/**
 * Unit tests for one-shot prospective release acquisition and installation.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ReleaseTracking;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\Deployment\DeploymentPolicy;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquisition;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\Tests\AddOn\ProspectiveRelease\NativeProspectiveReleaseFacadeTestCase;
use RAN\Tests\AddOn\ProspectiveRelease\ProspectivePartialReleaseProvider;
use RAN\Tests\AddOn\ProspectiveRelease\ProspectiveRepositoryProvider;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\Theme;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WordPress\ManagedReleaseConfiguration;
use ReflectionMethod;
use RuntimeException;
use Throwable;

/** Covers one-shot prospective release acquisition, guardrails, lock custody, and adoption invariants. */
final class ProspectiveReleaseOneShotInstallTest extends NativeProspectiveReleaseFacadeTestCase {

	private const ONE_SHOT_FINGERPRINT = 'v2:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

	// Its own process, so the plugin root it defines for the announced path never leaks into other test worlds.
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_one_shot_install_acquires_once_verifies_installs_returns_fingerprint_and_leaves_target_inactive(): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', '/tmp/wp-content/plugins' );
		}
		$artifact                                = $this->create_release_artifact();
		ProspectiveRepositoryProvider::$one_shot = new RepositoryReleaseOneShotAcquisition( self::one_shot_inspection(), $artifact );

		$result = $this->facade()->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', null, DeploymentPolicy::AUTOMATIC );

		self::assertTrue( $result->successful() );
		self::assertSame( 'installed', $result->code() );
		self::assertSame(
			array(
				'identifier'  => 'example/example.php',
				'version'     => '1.2.3',
				'fingerprint' => self::ONE_SHOT_FINGERPRINT,
			),
			$result->data()
		);
		self::assertSame( array( 1, 0, 0, 1 ), array( ProspectiveRepositoryProvider::$resolve_calls, ProspectiveRepositoryProvider::$inspection_calls, ProspectiveRepositoryProvider::$acquisition_calls, ProspectiveRepositoryProvider::$one_shot_calls ) );
		self::assertSame(
			array( 'plugin', '42', 'v1.2.3', 'stable' ),
			array( ProspectiveRepositoryProvider::$one_shot_input['package_type'] ?? null, ProspectiveRepositoryProvider::$one_shot_input['release_id'] ?? null, ProspectiveRepositoryProvider::$one_shot_input['tag'] ?? null, ProspectiveRepositoryProvider::$one_shot_input['channel'] ?? null )
		);
		self::assertSame( array( 1, 1, 1, 1, 1 ), array( $this->lock->acquire_calls, $this->lock->release_calls, $artifact->handoff_calls, $this->executor->install_calls, $this->plugins->adoption_calls ) );
		self::assertSame( DeploymentPolicy::AUTOMATIC, $this->plugins->adopted_package?->get_deployment_policy() );
		self::assertSame( PackageSource::RELEASE_ASSET, $this->plugins->adopted_package->get_source() );
		self::assertSame( array(), $GLOBALS['ran_booster_prospective_options']['active_plugins'] ?? array() );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
		self::assertCount( 1, Recorder::fired() );
		self::assertSame( 'v1.2.3', Recorder::fired()[0]['release_tag'] ?? null );
	}

	public function test_one_shot_theme_install_succeeds_with_fingerprint(): void {
		$artifact                                = $this->create_release_artifact( 'style.css', 'example-theme', '2.0.0-beta.1' );
		ProspectiveRepositoryProvider::$one_shot = new RepositoryReleaseOneShotAcquisition(
			self::one_shot_inspection( '99', 'v2.0.0-beta.1', '2.0.0-beta.1', 'example-theme', 'style.css' ),
			$artifact
		);
		$adoptions                               = 0;
		$themes                                  = $this->themes_installed_by(
			$this->executor,
			$adoptions,
			'example-theme',
			'2.0.0-beta.1',
			static function ( Theme $package, ManagedReleaseConfiguration $configuration, int $user_id ): void {
				self::assertSame( array( DeploymentPolicy::DISABLED, 'style.css', 'prerelease', 7 ), array( $package->get_deployment_policy(), $configuration->metadata_file(), $configuration->channel(), $user_id ) );
			}
		);

		$result = $this->facade( themes: $themes )->install_one_shot( 'theme', $this->repository_request( expected_repository_id: '123456789' ), '99', 'v2.0.0-beta.1', 'prerelease', 'example-theme', DeploymentPolicy::DISABLED );

		self::assertTrue( $result->successful() );
		self::assertSame( 'installed', $result->code() );
		self::assertSame(
			array(
				'identifier'  => 'example-theme',
				'version'     => '2.0.0-beta.1',
				'fingerprint' => self::ONE_SHOT_FINGERPRINT,
			),
			$result->data()
		);
		self::assertSame( array( 1, 0, 1, 1, 1 ), array( $adoptions, ProspectiveRepositoryProvider::$inspection_calls, ProspectiveRepositoryProvider::$one_shot_calls, $this->lock->acquire_calls, $this->lock->release_calls ) );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_one_shot_nonce_scope_is_isolated_from_reviewed_install(): void {
		$facade          = $this->facade();
		$one_shot_action = $facade->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL );
		$distinct        = array(
			$facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::MANUAL ),
			$one_shot_action,
			$facade->nonce_action( 'install_one_shot', 'theme', null, DeploymentPolicy::MANUAL ),
			$facade->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::AUTOMATIC ),
			$facade->nonce_action( 'install_one_shot', 'plugin', 'example/example.php', DeploymentPolicy::MANUAL ),
		);
		self::assertCount( 5, array_unique( $distinct ) );
	}

	public function test_one_shot_enforces_multisite_capability_credential_authority_and_file_mod_guards(): void {
		$facade = $this->facade();

		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = true;
		self::assert_refused( $this->install_default_plugin( $facade ), 'runtime_unsupported' );
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		self::assert_refused( $facade->install_one_shot( 'plugin', $this->repository_request( credential_id: 'saved-profile' ), '42', 'v1.2.3', 'stable' ), 'forbidden' );
		unset( $GLOBALS['ran_booster_test_capabilities'] );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		self::assert_refused( $this->install_default_plugin( $facade ), 'install_failed' );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		self::assertSame( 'forbidden', $facade->install_one_shot( 'plugin', $this->repository_request(), '', 'v1.2.3', 'stable' )->code() );
		self::assertSame( 'forbidden', $facade->install_one_shot( 'plugin', $this->repository_request(), '42', "v1\nbad", 'stable' )->code() );
		$invalid_channel = ( new ReflectionMethod( $facade, 'install_one_shot' ) )->invoke( $facade, 'plugin', $this->repository_request(), '42', 'v1.2.3', 'beta' );
		self::assertInstanceOf( ProspectiveReleaseResult::class, $invalid_channel );
		self::assertSame( 'forbidden', $invalid_channel->code() );
		self::assertSame( 'forbidden', $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', '../bad.php' )->code() );
		self::assertSame( array( 0, 0 ), array( ProspectiveRepositoryProvider::$resolve_calls, ProspectiveRepositoryProvider::$one_shot_calls ) );
		$this->assert_no_mutation();
	}

	public function test_provider_without_release_support_fails_closed_for_one_shot_and_reviewed_install(): void {
		$provider = new ProspectivePartialReleaseProvider();
		$facade   = $this->facade( provider: $provider );

		self::assert_refused( $this->install_default_plugin( $facade ), 'unsupported_provider', array() );
		self::assert_refused( $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::ONE_SHOT_FINGERPRINT, 'stable' ), 'unsupported_provider' );
		self::assertSame( 0, $provider->resolve_calls );
		$this->assert_no_mutation();
	}

	public function test_reassigned_repository_identity_and_source_conflicts_fail_closed_before_one_shot_acquisition(): void {
		$facade = $this->facade( provider: new ProspectiveRepositoryProvider( repository_id: 'repo-current' ) );

		self::assert_refused( $facade->install_one_shot( 'plugin', $this->repository_request( expected_repository_id: 'repo-expected' ), '42', 'v1.2.3', 'stable' ), 'install_failed' );
		self::assertNotNull( $this->source_guard_database );
		$this->source_guard_database->rows = array( self::conflict_row( 'existing-theme', 'repo-current' ) );
		self::assert_refused( $this->install_default_plugin( $facade ), 'release_repository_conflict' );
		self::assertSame( 0, ProspectiveRepositoryProvider::$one_shot_calls );
		$this->assert_no_mutation();
	}

	/** @param array<string, string>|null $expected_data */
	#[TestWith( array( '43', 'v1.2.3', true, 'release_invalid', array( 'rejection_reason' => 'release_identity_mismatch' ) ), 'mismatched release id' )]
	#[TestWith( array( '42', 'v1.2.4', true, 'release_invalid', array( 'rejection_reason' => 'release_identity_mismatch' ) ), 'mismatched tag' )]
	#[TestWith( array( '99', 'v1.2.3', false, 'installation_cleanup_failed', null ), 'failed discard after drift' )]
	public function test_drifted_one_shot_evidence_discards_artifact_without_lock_or_writes(
		string $release_id,
		string $tag,
		bool $discard_result,
		string $expected_code,
		?array $expected_data
	): void {
		$artifact                                = $this->create_release_artifact( discard_result: $discard_result );
		ProspectiveRepositoryProvider::$one_shot = new RepositoryReleaseOneShotAcquisition( self::one_shot_inspection( $release_id, $tag ), $artifact );

		self::assert_refused( $this->install_default_plugin( $this->facade() ), $expected_code, $expected_data );
		self::assertSame( array( 1, 0, 0 ), array( $artifact->discard_calls, $artifact->handoff_calls, $this->lock->acquire_calls ) );
		$this->assert_no_mutation();
		if ( $discard_result ) {
			self::assertFileDoesNotExist( (string) $this->artifact_path );
		}
	}

	/** @return iterable<string, array{Throwable, string, array<string, mixed>}> */
	public static function verification_failure_cases(): iterable {
		foreach ( array(
			'missing digest'          => 'digest_missing',
			'digest mismatch'         => 'download_digest_mismatch',
			'unsafe archive path'     => 'package_archive_path_unsafe',
			'header version mismatch' => 'release_version_mismatch',
		) as $label => $reason ) {
			yield $label => array( RepositoryReleaseRejected::for_reason( $reason ), 'release_invalid', array( 'rejection_reason' => $reason ) );
		}
		yield 'primary failure leads ordered multi-rejection list' => array(
			RepositoryReleaseRejected::from_failures( array( new ProviderFailure( 'package_asset_missing' ), new ProviderFailure( 'package_header_missing' ) ) ),
			'release_invalid',
			array(
				'rejection_reason'  => 'package_asset_missing',
				'rejection_reasons' => array( 'package_asset_missing', 'package_header_missing' ),
			),
		);
		yield 'generic release incompatible has no detail key' => array( RepositoryReleaseRejected::for_reason( 'release_incompatible' ), 'release_invalid', array() );
		yield 'release changed' => array( RepositoryReleaseRejected::for_reason( 'release_changed' ), 'release_changed', array() );
		yield 'cleanup failed' => array( RepositoryReleaseRejected::for_reason( 'cleanup_failed' ), 'installation_cleanup_failed', array() );
		yield 'invalid release' => array( RepositoryReleaseRejected::for_reason( 'release_invalid' ), 'release_invalid', array() );
		yield 'unexpected provider throwable hides raw text' => array( new RuntimeException( 'ghp_secret_raw_upstream_message' ), 'unable_to_check', array() );
	}

	/** @param array<string, mixed> $expected_data */
	#[DataProvider( 'verification_failure_cases' )]
	public function test_verification_failures_install_nothing_report_bounded_checks_and_log_codes_only(
		Throwable $failure,
		string $expected_code,
		array $expected_data
	): void {
		ProspectiveRepositoryProvider::$one_shot = $failure;

		self::assert_refused( $this->install_default_plugin( $this->facade() ), $expected_code, $expected_data );
		self::assertSame( 0, $this->lock->acquire_calls );
		$this->assert_no_mutation();
		foreach ( $this->captured_log_lines() as $line ) {
			self::assertStringNotContainsString( 'ghp_secret_raw_upstream_message', $line );
		}
	}

	public function test_one_shot_acquisition_preserves_carried_provider_failure_and_rate_limit_cooldown(): void {
		$GLOBALS['ran_booster_cooldown_transients'] = array();
		try {
			$facade = $this->facade( provider: new ProspectiveRepositoryProvider( display_name: 'One-shot provider' ) );

			ProspectiveRepositoryProvider::$one_shot = new ProviderRequestFailed( new ProviderFailure( 'permission_denied', 403 ) );
			self::assert_refused( $this->install_default_plugin( $facade ), 'unable_to_check', array( 'provider_failure' => 'permission_denied' ) );

			ProspectiveRepositoryProvider::$one_shot = new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 240 ) );
			$rate_limited                            = $this->install_default_plugin( $facade );
			self::assert_refused( $rate_limited, 'unable_to_check' );
			self::assertSame( array( 'rate_limited', 'gh', 'One-shot provider' ), array( $rate_limited->data()['provider_failure'] ?? null, $rate_limited->data()['rate_limited_provider'] ?? null, $rate_limited->data()['rate_limit']['provider'] ?? null ) );
			self::assertIsInt( $rate_limited->data()['rate_limit']['retry_at'] ?? null );
			self::assertSame( $rate_limited->data()['rate_limit']['retry_at'], $GLOBALS['ran_booster_cooldown_transients']['ran_booster_anonymous_cooldown_gh']['value'] ?? null );
		} finally {
			unset( $GLOBALS['ran_booster_cooldown_transients'] );
		}
	}

	public function test_one_shot_missing_header_identifies_other_package_type(): void {
		ProspectiveRepositoryProvider::$one_shot = RepositoryReleaseRejected::for_reason( 'package_header_missing' );
		$facade                                  = $this->facade( provider: new ProspectiveRepositoryProvider( inspection: self::one_shot_inspection( main_file: 'style.css' ) ) );

		self::assert_refused( $this->install_default_plugin( $facade ), 'release_invalid', array( 'rejection_reason' => 'package_type_mismatch' ) );
		self::assertSame( 1, ProspectiveRepositoryProvider::$inspection_calls );
		$this->assert_no_mutation();
	}

	public function test_one_shot_lock_contention_discards_artifact_without_reclaiming_or_installing(): void {
		$artifact                                = $this->create_release_artifact();
		ProspectiveRepositoryProvider::$one_shot = new RepositoryReleaseOneShotAcquisition( self::one_shot_inspection(), $artifact );
		$this->lock->lock_held                   = true;

		self::assert_refused( $this->install_default_plugin( $this->facade() ), 'install_failed' );
		self::assertTrue( $this->lock->lock_held );
		self::assertSame( array( 1, 0, 1, 0 ), array( $this->lock->acquire_calls, $this->lock->release_calls, $artifact->discard_calls, $artifact->handoff_calls ) );
		$this->assert_no_mutation();
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	#[TestWith( array( 'executor_failed', 'installed_but_unmanaged' ), 'executor failure with files present' )]
	#[TestWith( array( 'unreadable_plugin', 'management_state_uncertain' ), 'installed package unreadable after executor' )]
	#[TestWith( array( 'activated_during_install', 'installed_but_unmanaged' ), 'target becomes active during install' )]
	public function test_one_shot_partial_and_uncertain_outcomes_never_claim_adoption( string $scenario, string $expected_code ): void {
		ProspectiveRepositoryProvider::$one_shot = new RepositoryReleaseOneShotAcquisition( self::one_shot_inspection(), $this->create_release_artifact() );
		match ( $scenario ) {
			'executor_failed'          => $this->executor->result                     = CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_FAILED ),
			'unreadable_plugin'        => $this->plugins->installed_package_available = false,
			'activated_during_install' => $this->executor->on_install                 = static function (): void {
				$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array( 'example/example.php' );
			},
			default                    => null,
		};

		self::assert_refused( $this->install_default_plugin( $this->facade() ), $expected_code );
		self::assertSame( 0, $this->plugins->adoption_calls );
		self::assertSame( array(), Recorder::fired() );
	}

	public function test_one_shot_refuses_when_lock_replaced_during_handoff_or_when_lock_release_fails(): void {
		$this->lock->strict_release_token        = true;
		$artifact                                = $this->create_release_artifact(
			on_handoff: function (): void {
				$this->lock->active_token = '1700009999';
			}
		);
		ProspectiveRepositoryProvider::$one_shot = new RepositoryReleaseOneShotAcquisition( self::one_shot_inspection(), $artifact );

		self::assert_refused( $this->install_default_plugin( $this->facade() ), 'installation_cleanup_failed' );
		$this->assert_no_mutation();
		self::assertFileDoesNotExist( (string) $this->artifact_path );

		// Lock release failure after install converts outcome to installation_cleanup_failed and withholds announcement.
		$this->lock                              = new \RAN\Tests\AddOn\ProspectiveRelease\ProspectiveUpdaterLock();
		$this->lock->release_result              = false;
		ProspectiveRepositoryProvider::$one_shot = new RepositoryReleaseOneShotAcquisition( self::one_shot_inspection(), $this->create_release_artifact() );
		$release_failed                          = $this->install_default_plugin( $this->facade() );
		self::assert_refused( $release_failed, 'installation_cleanup_failed' );
		self::assertSame( self::ONE_SHOT_FINGERPRINT, $release_failed->data()['fingerprint'] ?? null );
		self::assertSame( array(), Recorder::fired() );
	}

	private function install_default_plugin( NativeProspectiveReleaseFacade $facade ): ProspectiveReleaseResult {
		return $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable' );
	}

	private static function one_shot_inspection( string $release_id = '42', string $tag = 'v1.2.3', string $version = '1.2.3', string $root = 'example', string $main_file = 'example.php' ): RepositoryReleaseInspection {
		return new RepositoryReleaseInspection( $release_id, $tag, $version, str_repeat( 'a', 40 ), $root, $main_file, self::ONE_SHOT_FINGERPRINT, 'asset-42', str_repeat( 'c', 64 ), true, true );
	}
}
