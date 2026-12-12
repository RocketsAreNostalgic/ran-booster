<?php
/**
 * Unit tests for one-shot prospective release acquisition and installation.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ReleaseTracking;

require_once dirname( __DIR__, 2 ) . '/Support/WPError.php';
require_once dirname( __DIR__, 2 ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Portability/WpPusherCoexistenceWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Support/PackageInstalledActionRecorder.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PreparedArtifact;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseAcquirer;
use RAN\RepositoryProvider\RepositoryReleaseAcquisitionRejected;
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseCandidateListing;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseInspectionRejected;
use RAN\RepositoryProvider\RepositoryReleaseInspector;
use RAN\RepositoryProvider\RepositoryReleaseMetadata;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargets;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquirer;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquisition;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\Theme;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionFailure;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;
use Throwable;

require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';

final class ProspectiveReleaseOneShotInstallTest extends TestCase {
	use \RAN\Tests\Support\CapturesBoosterLog;

	private const FINGERPRINT = 'v2:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

	private ?string $artifact_path                = null;
	private ?OneShotReleaseArtifact $artifact     = null;
	private ?OneShotSourceGuardDatabase $guard_db = null;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->guard_db = null;
		$this->start_log_capture();
		$GLOBALS['ran_booster_prospective_options']              = array();
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_package_mutation_guard_contexts']  = array();
		Recorder::reset();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
		if ( null !== $this->artifact_path && file_exists( $this->artifact_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only temporary artifact cleanup.
			unlink( $this->artifact_path );
		}
		$this->artifact_path = null;
		$this->artifact      = null;
		unset( $GLOBALS['ran_booster_prospective_options'] );
		unset( $GLOBALS['ran_booster_wp_pusher_active_plugins'] );
		unset( $GLOBALS['ran_booster_test_capabilities'] );
		unset( $GLOBALS['ran_booster_test_general_preferences'] );
		Recorder::reset();
	}

	// Its own process, so the plugin root it defines for the announced path never leaks into other test worlds.
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_one_shot_install_acquires_once_verifies_installs_returns_fingerprint_and_leaves_target_inactive(): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', '/tmp/wp-content/plugins' );
		}
		$plugins  = new OneShotPluginRepository();
		$executor = new OneShotExecutor( $plugins );
		$lock     = new OneShotUpdaterLock();
		$provider = new OneShotReleaseProvider();
		$artifact = $this->create_artifact( 'example', 'example.php', '1.2.3' );

		$provider->one_shot_result = new RepositoryReleaseOneShotAcquisition(
			$this->inspection( '42', 'v1.2.3', '1.2.3', 'example', 'example.php', self::FINGERPRINT ),
			$artifact
		);

		$expected_action = '';
		$facade          = $this->facade(
			$plugins,
			$executor,
			$provider,
			$lock,
			verify_nonce: static function ( string $nonce, string $action ) use ( &$expected_action ): bool {
				return 'one-shot-nonce' === $nonce && $action === $expected_action;
			}
		);
		$expected_action = $facade->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::AUTOMATIC );

		$result = $facade->install_one_shot(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			'stable',
			'one-shot-nonce',
			null,
			DeploymentPolicy::AUTOMATIC
		);

		self::assertTrue( $result->successful() );
		self::assertSame( 'installed', $result->code() );
		self::assertSame(
			array(
				'identifier'  => 'example/example.php',
				'version'     => '1.2.3',
				'fingerprint' => self::FINGERPRINT,
			),
			$result->data()
		);
		self::assertSame( 1, $provider->resolve_calls );
		self::assertSame( 0, $provider->inspection_calls );
		self::assertSame( 0, $provider->reviewed_acquire_calls );
		self::assertSame( 1, $provider->one_shot_acquire_calls );
		self::assertSame( 'plugin', $provider->one_shot_input['package_type'] ?? null );
		self::assertSame( '42', $provider->one_shot_input['release_id'] ?? null );
		self::assertSame( 'v1.2.3', $provider->one_shot_input['tag'] ?? null );
		self::assertSame( 'stable', $provider->one_shot_input['channel'] ?? null );
		self::assertSame( 1, $lock->acquire_calls );
		self::assertSame( 1, $lock->release_calls );
		self::assertSame( 1, $artifact->handoff_calls );
		self::assertSame( 1, $executor->install_calls );
		self::assertSame( 1, $plugins->adoption_calls );
		self::assertSame( DeploymentPolicy::AUTOMATIC, $plugins->adopted_package?->get_deployment_policy() );
		self::assertSame( PackageSource::RELEASE_ASSET, $plugins->adopted_package->get_source() );
		self::assertSame( array(), $GLOBALS['ran_booster_prospective_options']['active_plugins'] ?? array() );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
		self::assertCount( 1, Recorder::fired() );
		self::assertSame( 'v1.2.3', Recorder::fired()[0]['release_tag'] ?? null );
	}

	public function test_one_shot_theme_install_succeeds_with_fingerprint(): void {
		$plugins  = new OneShotPluginRepository();
		$executor = new OneShotExecutor();
		$lock     = new OneShotUpdaterLock();
		$provider = new OneShotReleaseProvider();
		$artifact = $this->create_artifact( 'example-theme', 'style.css', '2.0.0-beta.1' );

		$provider->one_shot_result = new RepositoryReleaseOneShotAcquisition(
			$this->inspection( '99', 'v2.0.0-beta.1', '2.0.0-beta.1', 'example-theme', 'style.css', self::FINGERPRINT ),
			$artifact
		);

		$adoptions = 0;
		$themes    = $this->createMock( ThemeRepository::class );
		$theme     = $this->createPartialMock( Theme::class, array( 'get_identifier', 'get_version' ) );
		$theme->method( 'get_identifier' )->willReturn( 'example-theme' );
		$theme->method( 'get_version' )->willReturn( '2.0.0-beta.1' );
		$themes->method( 'is_installed' )->willReturnCallback( static fn (): bool => $executor->install_calls > 0 );
		$themes->method( 'has_management_record' )->willReturn( false );
		$themes->method( 'installed_theme_from_stylesheet' )->willReturn( $theme );
		$themes->expects( self::once() )->method( 'adopt_release' )->willReturnCallback(
			static function ( Theme $package, ManagedReleaseConfiguration $configuration, int $user_id ) use ( &$adoptions ): PackageMutationResult {
				++$adoptions;
				self::assertSame( DeploymentPolicy::DISABLED, $package->get_deployment_policy() );
				self::assertSame( 'style.css', $configuration->metadata_file() );
				self::assertSame( 'prerelease', $configuration->channel() );
				self::assertSame( 7, $user_id );
				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);

		$facade = $this->facade( $plugins, $executor, $provider, $lock, themes: $themes );
		$result = $facade->install_one_shot(
			'theme',
			$this->repository_request( expected_repository_id: '123456789' ),
			'99',
			'v2.0.0-beta.1',
			'prerelease',
			'valid-nonce',
			'example-theme',
			DeploymentPolicy::DISABLED
		);

		self::assertTrue( $result->successful() );
		self::assertSame( 'installed', $result->code() );
		self::assertSame(
			array(
				'identifier'  => 'example-theme',
				'version'     => '2.0.0-beta.1',
				'fingerprint' => self::FINGERPRINT,
			),
			$result->data()
		);
		self::assertSame( 1, $adoptions );
		self::assertSame( 0, $provider->inspection_calls );
		self::assertSame( 1, $provider->one_shot_acquire_calls );
		self::assertSame( 1, $lock->acquire_calls );
		self::assertSame( 1, $lock->release_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_one_shot_nonce_scope_is_isolated_from_reviewed_install_and_refuses_replay(): void {
		$plugins         = new OneShotPluginRepository();
		$executor        = new OneShotExecutor( $plugins );
		$provider        = new OneShotReleaseProvider();
		$accepted_action = '';
		$facade          = $this->facade(
			$plugins,
			$executor,
			$provider,
			verify_nonce: static function ( string $nonce, string $action ) use ( &$accepted_action ): bool {
				return 'valid-nonce' === $nonce && $action === $accepted_action;
			}
		);

		$reviewed_action = $facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::MANUAL );
		$one_shot_action = $facade->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL );
		self::assertNotSame( $reviewed_action, $one_shot_action );
		self::assertNotSame( $one_shot_action, $facade->nonce_action( 'install_one_shot', 'theme', null, DeploymentPolicy::MANUAL ) );
		self::assertNotSame( $one_shot_action, $facade->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::AUTOMATIC ) );
		self::assertNotSame( $one_shot_action, $facade->nonce_action( 'install_one_shot', 'plugin', 'example/example.php', DeploymentPolicy::MANUAL ) );

		// A reviewed-install nonce cannot bypass expected-fingerprint verification via install_one_shot().
		$accepted_action = $reviewed_action;
		$replay_one_shot = $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );
		self::assertFalse( $replay_one_shot->successful() );
		self::assertSame( 'forbidden', $replay_one_shot->code() );

		// Conversely, a one-shot nonce cannot be replayed on reviewed install().
		$accepted_action = $one_shot_action;
		$replay_reviewed = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
		self::assertFalse( $replay_reviewed->successful() );
		self::assertSame( 'forbidden', $replay_reviewed->code() );

		self::assertSame( 0, $provider->resolve_calls );
		self::assertSame( 0, $provider->one_shot_acquire_calls );
		self::assertSame( 0, $provider->reviewed_acquire_calls );
		self::assertSame( 0, $executor->install_calls );
	}

	public function test_one_shot_enforces_multisite_capability_credential_authority_and_file_mod_guards(): void {
		$plugins  = new OneShotPluginRepository();
		$executor = new OneShotExecutor( $plugins );
		$provider = new OneShotReleaseProvider();
		$facade   = $this->facade( $plugins, $executor, $provider );

		// Multisite / unsupported runtime refuses before any provider call.
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = true;
		$multisite = $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );
		self::assertFalse( $multisite->successful() );
		self::assertSame( 'runtime_unsupported', $multisite->code() );
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;

		// Credentialed request without CredentialAuthority::held() fails closed.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		$credentialed                             = $facade->install_one_shot(
			'plugin',
			$this->repository_request( credential_id: 'saved-profile' ),
			'42',
			'v1.2.3',
			'stable',
			'valid-nonce'
		);
		self::assertFalse( $credentialed->successful() );
		self::assertSame( 'forbidden', $credentialed->code() );
		unset( $GLOBALS['ran_booster_test_capabilities'] );

		// Disallowed file modifications refuse before repository resolution or acquisition.
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$file_mods = $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );
		self::assertFalse( $file_mods->successful() );
		self::assertSame( 'install_failed', $file_mods->code() );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		// Invalid release_id / tag / channel / expected_identifier fail closed.
		self::assertSame( 'forbidden', $facade->install_one_shot( 'plugin', $this->repository_request(), '', 'v1.2.3', 'stable', 'valid-nonce' )->code() );
		self::assertSame( 'forbidden', $facade->install_one_shot( 'plugin', $this->repository_request(), '42', "v1\nbad", 'stable', 'valid-nonce' )->code() );
		$invalid_channel = ( new \ReflectionMethod( $facade, 'install_one_shot' ) )->invoke( $facade, 'plugin', $this->repository_request(), '42', 'v1.2.3', 'beta', 'valid-nonce' );
		self::assertInstanceOf( \RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult::class, $invalid_channel );
		self::assertSame( 'forbidden', $invalid_channel->code() );
		self::assertSame( 'forbidden', $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce', '../bad.php' )->code() );

		self::assertSame( 0, $provider->resolve_calls );
		self::assertSame( 0, $provider->one_shot_acquire_calls );
		self::assertSame( 0, $executor->install_calls );
	}

	public function test_api_15_provider_without_one_shot_capability_fails_closed_while_reviewed_install_works(): void {
		$plugins  = new OneShotPluginRepository();
		$executor = new OneShotExecutor( $plugins );
		$provider = new Api15OnlyReleaseProvider();
		$facade   = $this->facade( $plugins, $executor, $provider );

		$one_shot = $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );

		self::assertFalse( $one_shot->successful() );
		self::assertSame( 'unsupported_provider', $one_shot->code() );
		self::assertSame( array(), $one_shot->data() );
		self::assertSame( 0, $provider->resolve_calls );
		self::assertSame( 0, $executor->install_calls );

		// Existing inspect-then-install remains supported on the same API 15 provider.
		$provider->artifact = $this->create_artifact( 'example', 'example.php', '1.2.3' );
		$reviewed           = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
		self::assertTrue( $reviewed->successful() );
		self::assertSame( 'installed', $reviewed->code() );
		self::assertSame(
			array(
				'identifier' => 'example/example.php',
				'version'    => '1.2.3',
			),
			$reviewed->data()
		);
	}

	public function test_reassigned_repository_identity_and_source_conflicts_fail_closed_before_one_shot_acquisition(): void {
		$plugins  = new OneShotPluginRepository();
		$executor = new OneShotExecutor( $plugins );
		$provider = new OneShotReleaseProvider( repository_id: 'repo-current' );
		$facade   = $this->facade( $plugins, $executor, $provider );

		$reassigned = $facade->install_one_shot(
			'plugin',
			$this->repository_request( expected_repository_id: 'repo-expected' ),
			'42',
			'v1.2.3',
			'stable',
			'valid-nonce'
		);
		self::assertFalse( $reassigned->successful() );
		self::assertSame( 'install_failed', $reassigned->code() );
		self::assertSame( 0, $provider->one_shot_acquire_calls );
		self::assertSame( 0, $executor->install_calls );

		$conflict_db       = new OneShotSourceGuardDatabase();
		$conflict_db->rows = array(
			(object) array(
				'type'                   => 2,
				'package'                => 'existing-theme',
				'source'                 => PackageSource::RELEASE_ASSET->value,
				'provider'               => 'gh',
				'provider_repository_id' => 'repo-current',
			),
		);
		$conflict_facade   = $this->facade( $plugins, $executor, $provider, source_guard: new RepositorySourceGuard( $conflict_db, $this->createStub( Database::class ) ) );
		$conflict          = $conflict_facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );
		self::assertFalse( $conflict->successful() );
		self::assertSame( 'release_repository_conflict', $conflict->code() );
		self::assertSame( 0, $provider->one_shot_acquire_calls );
		self::assertSame( 0, $executor->install_calls );
	}

	/**
	 * @return iterable<string, array{RepositoryReleaseInspection, string, array<string, string>}>
	 */
	public static function drifted_one_shot_evidence(): iterable {
		yield 'mismatched release id' => array(
			new RepositoryReleaseInspection( '43', 'v1.2.3', '1.2.3', str_repeat( 'a', 40 ), 'example', 'example.php', self::FINGERPRINT ),
			'release_invalid',
			array( 'rejection_reason' => 'release_identity_mismatch' ),
		);
		yield 'mismatched tag' => array(
			new RepositoryReleaseInspection( '42', 'v1.2.4', '1.2.3', str_repeat( 'a', 40 ), 'example', 'example.php', self::FINGERPRINT ),
			'release_invalid',
			array( 'rejection_reason' => 'release_identity_mismatch' ),
		);
		yield 'non-v2 fingerprint' => array(
			new RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'a', 40 ), 'example', 'example.php', 'v1:' . str_repeat( 'a', 64 ) ),
			'release_invalid',
			array(),
		);
		yield 'version mismatch between inspection and artifact' => array(
			new RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.4', str_repeat( 'a', 40 ), 'example', 'example.php', self::FINGERPRINT ),
			'release_invalid',
			array( 'rejection_reason' => 'release_version_mismatch' ),
		);
		yield 'package root mismatch between inspection and artifact' => array(
			new RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'a', 40 ), 'other-root', 'example.php', self::FINGERPRINT ),
			'release_invalid',
			array( 'rejection_reason' => 'package_identity_mismatch' ),
		);
		yield 'main file mismatch between inspection and artifact' => array(
			new RepositoryReleaseInspection( '42', 'v1.2.3', '1.2.3', str_repeat( 'a', 40 ), 'example', 'other.php', self::FINGERPRINT ),
			'release_invalid',
			array( 'rejection_reason' => 'package_identity_mismatch' ),
		);
	}

	/** @param array<string, string> $expected_data */
	#[DataProvider( 'drifted_one_shot_evidence' )]
	public function test_drifted_one_shot_evidence_discards_artifact_without_lock_or_writes(
		RepositoryReleaseInspection $inspection,
		string $expected_code,
		array $expected_data
	): void {
		$plugins                   = new OneShotPluginRepository();
		$executor                  = new OneShotExecutor( $plugins );
		$lock                      = new OneShotUpdaterLock();
		$provider                  = new OneShotReleaseProvider();
		$artifact                  = $this->create_artifact( 'example', 'example.php', '1.2.3' );
		$provider->one_shot_result = new RepositoryReleaseOneShotAcquisition( $inspection, $artifact );

		$facade = $this->facade( $plugins, $executor, $provider, $lock );
		$result = $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );

		self::assertFalse( $result->successful() );
		self::assertSame( $expected_code, $result->code() );
		self::assertSame( $expected_data, $result->data() );
		self::assertSame( 1, $artifact->discard_calls );
		self::assertSame( 0, $artifact->handoff_calls );
		self::assertSame( 0, $lock->acquire_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_failed_discard_after_drifted_evidence_reports_cleanup_failure(): void {
		$plugins                   = new OneShotPluginRepository();
		$executor                  = new OneShotExecutor( $plugins );
		$lock                      = new OneShotUpdaterLock();
		$provider                  = new OneShotReleaseProvider();
		$artifact                  = $this->create_artifact( 'example', 'example.php', '1.2.3' );
		$artifact->discard_result  = false;
		$provider->one_shot_result = new RepositoryReleaseOneShotAcquisition(
			$this->inspection( '99', 'v1.2.3', '1.2.3', 'example', 'example.php', self::FINGERPRINT ),
			$artifact
		);

		$facade = $this->facade( $plugins, $executor, $provider, $lock );
		$result = $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );

		self::assertFalse( $result->successful() );
		self::assertSame( 'installation_cleanup_failed', $result->code() );
		self::assertSame( 1, $artifact->discard_calls );
		self::assertSame( 0, $lock->acquire_calls );
		self::assertSame( 0, $executor->install_calls );
	}

	/**
	 * @return iterable<string, array{Throwable, string, array<string, string>}>
	 */
	public static function verification_failure_cases(): iterable {
		yield 'missing digest' => array(
			RepositoryReleaseAcquisitionRejected::incompatible( 'digest_missing' ),
			'release_invalid',
			array( 'rejection_reason' => 'digest_missing' ),
		);
		yield 'digest mismatch' => array(
			RepositoryReleaseAcquisitionRejected::incompatible( 'download_digest_mismatch' ),
			'release_invalid',
			array( 'rejection_reason' => 'download_digest_mismatch' ),
		);
		yield 'unsafe archive path' => array(
			RepositoryReleaseAcquisitionRejected::incompatible( 'package_archive_path_unsafe' ),
			'release_invalid',
			array( 'rejection_reason' => 'package_archive_path_unsafe' ),
		);
		yield 'header version mismatch' => array(
			RepositoryReleaseAcquisitionRejected::incompatible( 'release_version_mismatch' ),
			'release_invalid',
			array( 'rejection_reason' => 'release_version_mismatch' ),
		);
		yield 'carried package_asset_missing takes precedence' => array(
			RepositoryReleaseAcquisitionRejected::incompatible( 'package_header_missing', new ProviderFailure( 'package_asset_missing' ) ),
			'release_invalid',
			array( 'rejection_reason' => 'package_asset_missing' ),
		);
		yield 'unknown detail dropped' => array(
			RepositoryReleaseAcquisitionRejected::incompatible( 'unlisted_provider_reason' ),
			'release_invalid',
			array(),
		);
		yield 'release changed' => array(
			RepositoryReleaseAcquisitionRejected::changed(),
			'release_changed',
			array(),
		);
		yield 'cleanup failed' => array(
			RepositoryReleaseAcquisitionRejected::cleanup_failed(),
			'installation_cleanup_failed',
			array(),
		);
		yield 'invalid release' => array(
			RepositoryReleaseAcquisitionRejected::invalid_release(),
			'release_invalid',
			array(),
		);
		yield 'unexpected provider throwable hides raw text' => array(
			new RuntimeException( 'ghp_secret_raw_upstream_message' ),
			'unable_to_check',
			array(),
		);
	}

	/** @param array<string, string> $expected_data */
	#[DataProvider( 'verification_failure_cases' )]
	public function test_verification_failures_install_nothing_report_bounded_checks_and_log_codes_only(
		Throwable $failure,
		string $expected_code,
		array $expected_data
	): void {
		$plugins                   = new OneShotPluginRepository();
		$executor                  = new OneShotExecutor( $plugins );
		$lock                      = new OneShotUpdaterLock();
		$provider                  = new OneShotReleaseProvider();
		$provider->one_shot_result = $failure;

		$facade = $this->facade( $plugins, $executor, $provider, $lock );
		$result = $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );

		self::assertFalse( $result->successful() );
		self::assertSame( $expected_code, $result->code() );
		self::assertSame( $expected_data, $result->data() );
		self::assertSame( 0, $lock->acquire_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertSame( array(), Recorder::fired() );
		foreach ( $this->captured_log_lines() as $line ) {
			self::assertStringNotContainsString( 'ghp_secret_raw_upstream_message', $line );
		}
	}

	public function test_one_shot_acquisition_preserves_carried_provider_failure_and_rate_limit_cooldown(): void {
		$GLOBALS['ran_booster_cooldown_transients'] = array();
		try {
			$plugins  = new OneShotPluginRepository();
			$executor = new OneShotExecutor( $plugins );
			$lock     = new OneShotUpdaterLock();
			$provider = new OneShotReleaseProvider();

			$provider->one_shot_result = new \RAN\RepositoryProvider\ProviderRequestFailed( new ProviderFailure( 'permission_denied', 403 ) );
			$facade                    = $this->facade( $plugins, $executor, $provider, $lock );
			$denied                    = $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );
			self::assertFalse( $denied->successful() );
			self::assertSame( 'unable_to_check', $denied->code() );
			self::assertSame( array( 'provider_failure' => 'permission_denied' ), $denied->data() );

			$provider->one_shot_result = new \RAN\RepositoryProvider\ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 240 ) );
			$rate_limited              = $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );
			self::assertFalse( $rate_limited->successful() );
			self::assertSame( 'unable_to_check', $rate_limited->code() );
			self::assertSame( 'rate_limited', $rate_limited->data()['provider_failure'] ?? null );
			self::assertSame( 'gh', $rate_limited->data()['rate_limited_provider'] ?? null );
			self::assertSame( 'One-shot provider', $rate_limited->data()['rate_limit']['provider'] ?? null );
			self::assertIsInt( $rate_limited->data()['rate_limit']['retry_at'] ?? null );
			self::assertSame(
				$rate_limited->data()['rate_limit']['retry_at'],
				$GLOBALS['ran_booster_cooldown_transients']['ran_booster_anonymous_cooldown_gh']['value'] ?? null
			);
		} finally {
			unset( $GLOBALS['ran_booster_cooldown_transients'] );
		}
	}

	public function test_one_shot_missing_header_identifies_other_package_type(): void {
		$plugins                   = new OneShotPluginRepository();
		$executor                  = new OneShotExecutor( $plugins );
		$provider                  = new OneShotReleaseProvider();
		$provider->one_shot_result = RepositoryReleaseAcquisitionRejected::incompatible( 'package_header_missing' );
		$provider->inspect_result  = $this->inspection( '42', 'v1.2.3', '1.2.3', 'example', 'style.css', self::FINGERPRINT );

		$facade  = $this->facade( $plugins, $executor, $provider );
		$browser = $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );
		self::assertFalse( $browser->successful() );
		self::assertSame( 'release_invalid', $browser->code() );
		self::assertSame( array( 'rejection_reason' => 'package_type_mismatch' ), $browser->data() );
		self::assertSame( 1, $provider->inspection_calls );
		self::assertSame( 0, $executor->install_calls );
	}

	public function test_one_shot_lock_contention_discards_artifact_without_reclaiming_or_installing(): void {
		$plugins                   = new OneShotPluginRepository();
		$executor                  = new OneShotExecutor( $plugins );
		$lock                      = new OneShotUpdaterLock();
		$lock->lock_held           = true;
		$provider                  = new OneShotReleaseProvider();
		$artifact                  = $this->create_artifact( 'example', 'example.php', '1.2.3' );
		$provider->one_shot_result = new RepositoryReleaseOneShotAcquisition(
			$this->inspection( '42', 'v1.2.3', '1.2.3', 'example', 'example.php', self::FINGERPRINT ),
			$artifact
		);

		$facade = $this->facade( $plugins, $executor, $provider, $lock );
		$result = $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );

		self::assertFalse( $result->successful() );
		self::assertSame( 'install_failed', $result->code() );
		self::assertSame( 1, $lock->acquire_calls );
		self::assertSame( 0, $lock->release_calls );
		self::assertTrue( $lock->lock_held );
		self::assertSame( 1, $artifact->discard_calls );
		self::assertSame( 0, $artifact->handoff_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_one_shot_partial_and_uncertain_outcomes_never_claim_adoption(): void {
		// Case 1: WordPress executor fails while files are present -> installed_but_unmanaged.
		$plugins                   = new OneShotPluginRepository();
		$executor                  = new OneShotExecutor( $plugins );
		$executor->result          = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED );
		$provider                  = new OneShotReleaseProvider();
		$provider->one_shot_result = new RepositoryReleaseOneShotAcquisition(
			$this->inspection( '42', 'v1.2.3', '1.2.3', 'example', 'example.php', self::FINGERPRINT ),
			$this->create_artifact( 'example', 'example.php', '1.2.3' )
		);

		$facade  = $this->facade( $plugins, $executor, $provider );
		$partial = $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );
		self::assertFalse( $partial->successful() );
		self::assertSame( 'installed_but_unmanaged', $partial->code() );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertSame( array(), Recorder::fired() );

		// Case 2: Installed package unreadable after executor -> management_state_uncertain.
		$plugins                              = new OneShotPluginRepository();
		$plugins->installed_package_available = false;
		$executor                             = new OneShotExecutor( $plugins );
		$provider->one_shot_result            = new RepositoryReleaseOneShotAcquisition(
			$this->inspection( '42', 'v1.2.3', '1.2.3', 'example', 'example.php', self::FINGERPRINT ),
			$this->create_artifact( 'example', 'example.php', '1.2.3' )
		);
		$facade                               = $this->facade( $plugins, $executor, $provider );
		$uncertain                            = $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );
		self::assertFalse( $uncertain->successful() );
		self::assertSame( 'management_state_uncertain', $uncertain->code() );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertSame( array(), Recorder::fired() );

		// Case 3: Target becomes active during install -> installed_but_unmanaged.
		$plugins                   = new OneShotPluginRepository();
		$executor                  = new OneShotExecutor( $plugins );
		$executor->on_install      = static function (): void {
			$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array( 'example/example.php' );
		};
		$provider->one_shot_result = new RepositoryReleaseOneShotAcquisition(
			$this->inspection( '42', 'v1.2.3', '1.2.3', 'example', 'example.php', self::FINGERPRINT ),
			$this->create_artifact( 'example', 'example.php', '1.2.3' )
		);
		$facade                    = $this->facade( $plugins, $executor, $provider );
		$activated                 = $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );
		self::assertFalse( $activated->successful() );
		self::assertSame( 'installed_but_unmanaged', $activated->code() );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertSame( array(), Recorder::fired() );
	}

	public function test_one_shot_refuses_when_lock_replaced_during_handoff_or_when_lock_release_fails(): void {
		$plugins                    = new OneShotPluginRepository();
		$executor                   = new OneShotExecutor( $plugins );
		$lock                       = new OneShotUpdaterLock();
		$lock->strict_release_token = true;
		$provider                   = new OneShotReleaseProvider();
		$artifact                   = $this->create_artifact( 'example', 'example.php', '1.2.3' );
		$artifact->on_handoff       = static function () use ( $lock ): void {
			$lock->active_token = '1700009999';
		};
		$provider->one_shot_result  = new RepositoryReleaseOneShotAcquisition(
			$this->inspection( '42', 'v1.2.3', '1.2.3', 'example', 'example.php', self::FINGERPRINT ),
			$artifact
		);

		$facade   = $this->facade( $plugins, $executor, $provider, $lock );
		$replaced = $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );
		self::assertFalse( $replaced->successful() );
		self::assertSame( 'installation_cleanup_failed', $replaced->code() );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( array(), Recorder::fired() );
		self::assertFileDoesNotExist( (string) $this->artifact_path );

		// Lock release failure after install converts outcome to installation_cleanup_failed and withholds announcement.
		$plugins                   = new OneShotPluginRepository();
		$executor                  = new OneShotExecutor( $plugins );
		$lock                      = new OneShotUpdaterLock();
		$lock->release_result      = false;
		$provider->one_shot_result = new RepositoryReleaseOneShotAcquisition(
			$this->inspection( '42', 'v1.2.3', '1.2.3', 'example', 'example.php', self::FINGERPRINT ),
			$this->create_artifact( 'example', 'example.php', '1.2.3' )
		);
		$facade                    = $this->facade( $plugins, $executor, $provider, $lock );
		$release_failed            = $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );
		self::assertFalse( $release_failed->successful() );
		self::assertSame( 'installation_cleanup_failed', $release_failed->code() );
		self::assertSame( self::FINGERPRINT, $release_failed->data()['fingerprint'] ?? null );
		self::assertSame( array(), Recorder::fired() );
	}

	/**
	 * @param callable(string, string): bool|null $verify_nonce
	 */
	private function facade(
		OneShotPluginRepository $plugins,
		OneShotExecutor $executor,
		RepositoryProvider $provider,
		?OneShotUpdaterLock $lock = null,
		?callable $verify_nonce = null,
		?RepositorySourceGuard $source_guard = null,
		?ThemeRepository $themes = null
	): NativeProspectiveReleaseFacade {
		$registry         = new ProviderRegistry( array( $provider ) );
		$this->guard_db ??= new OneShotSourceGuardDatabase();

		return new NativeProspectiveReleaseFacade(
			new PackageRepositoryRequestResolver( $registry ),
			$executor,
			$plugins,
			$themes ?? new OneShotThemeRepository(),
			$lock ?? new OneShotUpdaterLock(),
			$registry,
			can_manage: static fn (): bool => true,
			verify_nonce: $verify_nonce ?? static fn ( string $nonce ): bool => '' !== $nonce,
			current_user_id: static fn (): int => 7,
			source_guard: $source_guard ?? new RepositorySourceGuard( $this->guard_db, $this->createStub( Database::class ) ),
			unresolved_attempt: static fn (): bool => false,
			destination_exists: static fn (): bool => false
		);
	}

	private function create_artifact( string $root, string $main_file, string $version ): OneShotReleaseArtifact {
		$path = tempnam( sys_get_temp_dir(), 'ran-one-shot-' );
		self::assertIsString( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only temporary archive payload.
		file_put_contents( $path, 'verified-one-shot-release-archive' );
		$this->artifact_path = $path;
		$this->artifact      = new OneShotReleaseArtifact( $path, $version, str_repeat( 'a', 40 ), $root, $main_file );

		return $this->artifact;
	}

	private function inspection(
		string $release_id,
		string $tag,
		string $version,
		string $root,
		string $main_file,
		string $fingerprint
	): RepositoryReleaseInspection {
		return new RepositoryReleaseInspection(
			$release_id,
			$tag,
			$version,
			str_repeat( 'a', 40 ),
			$root,
			$main_file,
			$fingerprint,
			'asset-42',
			str_repeat( 'c', 64 ),
			true,
			true
		);
	}

	/** @return array<string, string> */
	private function repository_request( string $credential_id = '', string $expected_repository_id = '' ): array {
		$request = array(
			'provider'      => 'gh',
			'repository'    => 'owner/example',
			'credential_id' => $credential_id,
			'branch'        => 'main',
		);
		if ( '' !== $expected_repository_id ) {
			$request['provider_repository_id'] = $expected_repository_id;
		}

		return $request;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the contract it exercises.
final class OneShotReleaseProvider implements RepositoryProvider, RepositoryReleaseCandidateListing, RepositoryReleaseInspector, RepositoryReleaseAcquirer, RepositoryReleaseOneShotAcquirer, RepositoryReleaseMetadata, RepositoryReleaseNativeTargets {
	public int $resolve_calls          = 0;
	public int $inspection_calls       = 0;
	public int $reviewed_acquire_calls = 0;
	public int $one_shot_acquire_calls = 0;
	public RepositoryReleaseOneShotAcquisition|Throwable|null $one_shot_result = null;
	public RepositoryReleaseInspection|Throwable|null $inspect_result          = null;

	/** @var array{package_type?: string, repository?: RepositoryReference, release_id?: string, tag?: string, channel?: string} */
	public array $one_shot_input = array();

	public function __construct( private readonly string $repository_id = '123456789' ) {
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'One-shot provider', 'https://github.com/', 'Owner' );
	}

	public function get_provider_diagnostics(): ProviderDiagnostics {
		return new class() implements ProviderDiagnostics {
			public function diagnose( ProviderDiagnosticRequest $request ): array {
				unset( $request );
				return array();
			}
		};
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		++$this->resolve_calls;
		return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), $request->locator, 'example', $this->repository_id, false, 'main', null );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		unset( $request );
		throw new RuntimeException( 'Unused in one-shot test.' );
	}

	public function list_release_candidates( string $package_type, RepositoryReference $repository, string $channel ): RepositoryReleaseCandidateList {
		unset( $package_type, $repository, $channel );
		return new RepositoryReleaseCandidateList( array() );
	}

	public function inspect_release( string $package_type, RepositoryReference $repository, string $provider_release_id, string $tag, string $channel ): RepositoryReleaseInspection {
		++$this->inspection_calls;
		unset( $package_type, $repository, $provider_release_id, $tag, $channel );
		if ( $this->inspect_result instanceof Throwable ) {
			throw $this->inspect_result;
		}
		if ( $this->inspect_result instanceof RepositoryReleaseInspection ) {
			return $this->inspect_result;
		}
		throw RepositoryReleaseInspectionRejected::incompatible( 'package_header_missing' );
	}

	public function acquire_release( string $package_type, RepositoryReference $repository, string $provider_release_id, string $tag, string $expected_fingerprint, string $channel ): RepositoryReleaseArtifact {
		++$this->reviewed_acquire_calls;
		unset( $package_type, $repository, $provider_release_id, $tag, $expected_fingerprint, $channel );
		throw new RuntimeException( 'Reviewed acquire should not be called by one-shot.' );
	}

	public function acquire_release_one_shot( string $package_type, RepositoryReference $repository, string $provider_release_id, string $tag, string $channel ): RepositoryReleaseOneShotAcquisition {
		++$this->one_shot_acquire_calls;
		$this->one_shot_input = array(
			'package_type' => $package_type,
			'repository'   => $repository,
			'release_id'   => $provider_release_id,
			'tag'          => $tag,
			'channel'      => $channel,
		);
		if ( $this->one_shot_result instanceof Throwable ) {
			throw $this->one_shot_result;
		}
		if ( ! $this->one_shot_result instanceof RepositoryReleaseOneShotAcquisition ) {
			throw new RuntimeException( 'One-shot acquisition fixture is unavailable.' );
		}
		return $this->one_shot_result;
	}

	public function expected_update_uri( RepositoryReference $repository ): string {
		return 'https://github.com/' . $repository->locator;
	}

	public function release_details_url( RepositoryReference $repository, string $tag ): string {
		return 'https://github.com/' . $repository->locator . '/releases/tag/' . rawurlencode( $tag );
	}

	public function has_registered_native_target( string $package_type, string $installed_identifier ): bool {
		unset( $package_type, $installed_identifier );
		return false;
	}

	public function create_native_target( string $package_type, RepositoryReference $repository, string $metadata_file, string $package_root, string $installed_identifier, string $channel, string $deployment_policy ): RepositoryReleaseNativeTarget {
		unset( $package_type, $repository, $metadata_file, $package_root, $installed_identifier, $channel, $deployment_policy );
		return new class() implements RepositoryReleaseNativeTarget {
			public function matches_check_source( string $runtime_provider, string $repository_identity, string $channel ): bool {
				return false;
			}
			public function register(): bool {
				return true;
			}
			public function status(): RepositoryReleaseNativeTargetStatus {
				return new RepositoryReleaseNativeTargetStatus( true );
			}
			public function refresh(): bool {
				return true;
			}
		};
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the contract it exercises.
final class Api15OnlyReleaseProvider implements RepositoryProvider, RepositoryReleaseAcquirer {
	public int $resolve_calls                   = 0;
	public ?RepositoryReleaseArtifact $artifact = null;

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'API 15 provider', 'https://github.com/', 'Owner' );
	}

	public function get_provider_diagnostics(): ProviderDiagnostics {
		return new class() implements ProviderDiagnostics {
			public function diagnose( ProviderDiagnosticRequest $request ): array {
				unset( $request );
				return array();
			}
		};
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		++$this->resolve_calls;
		return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), $request->locator, 'example', '123456789', false, 'main', null );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		unset( $request );
		throw new RuntimeException( 'Unused.' );
	}

	public function acquire_release( string $package_type, RepositoryReference $repository, string $provider_release_id, string $tag, string $expected_fingerprint, string $channel ): RepositoryReleaseArtifact {
		unset( $package_type, $repository, $provider_release_id, $tag, $expected_fingerprint, $channel );
		if ( null === $this->artifact ) {
			throw new RuntimeException( 'No artifact configured.' );
		}
		return $this->artifact;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the contract it exercises.
final class OneShotReleaseArtifact implements RepositoryReleaseArtifact {
	public int $handoff_calls    = 0;
	public int $discard_calls    = 0;
	public bool $discard_result  = true;
	public ?\Closure $on_handoff = null;
	private bool $handed_off     = false;
	private bool $discarded      = false;

	public function __construct(
		private string $path,
		private string $release_version,
		private string $commit,
		private string $root,
		private string $metadata_file
	) {
	}

	public function discard(): bool {
		++$this->discard_calls;
		if ( $this->handed_off || $this->discarded ) {
			return true;
		}
		if ( ! $this->discard_result ) {
			return false;
		}
		if ( file_exists( $this->path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only temporary artifact cleanup.
			$this->discarded = unlink( $this->path );
		} else {
			$this->discarded = true;
		}
		return $this->discarded;
	}

	public function handoff_to_core(): PreparedArtifact {
		if ( $this->handed_off || $this->discarded ) {
			throw new RuntimeException( 'The release artifact is unavailable.' );
		}
		++$this->handoff_calls;
		if ( null !== $this->on_handoff ) {
			( $this->on_handoff )();
		}
		$identity = PreparedArtifact::regular_file_identity( $this->path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_hash_file -- Test-only immutable artifact evidence.
		$digest = hash_file( 'sha256', $this->path );
		if ( null === $identity || ! is_string( $digest ) ) {
			throw new RuntimeException( 'The release artifact could not be prepared.' );
		}
		$this->handed_off = true;
		return new PreparedArtifact(
			$this->path,
			$this->commit,
			$this->release_version,
			$digest,
			$identity['device'],
			$identity['inode'],
			$identity['size'],
			$identity['permissions'],
			$identity['links']
		);
	}

	public function version(): string {
		return $this->release_version;
	}

	public function package_root(): string {
		return $this->root;
	}

	public function main_file(): string {
		return $this->metadata_file;
	}

	public function identifier( string $package_type ): string {
		return match ( $package_type ) {
			'plugin' => $this->root . '/' . $this->metadata_file,
			'theme' => $this->root,
			default => throw new RuntimeException( 'The package type is invalid.' ),
		};
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the contract it exercises.
final class OneShotExecutor extends WordPressCorePackageExecutor {
	public int $install_calls = 0;
	public CorePackageExecutionResult $result;
	public ?\Closure $on_install = null;

	public function __construct( private ?OneShotPluginRepository $plugins = null ) {
		$this->result = CorePackageExecutionResult::succeeded();
	}

	public function install_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory ): CorePackageExecutionResult {
		unset( $artifact, $package_slug, $subdirectory );
		++$this->install_calls;
		if ( null !== $this->plugins ) {
			$this->plugins->installed = true;
		}
		if ( null !== $this->on_install ) {
			( $this->on_install )();
		}
		return $this->result;
	}

	public function install_theme( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory ): CorePackageExecutionResult {
		return $this->install_plugin( $artifact, $package_slug, $subdirectory );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the contract it exercises.
final class OneShotPluginRepository extends PluginRepository {
	public int $adoption_calls               = 0;
	public ?Plugin $adopted_package          = null;
	public bool $installed                   = false;
	public bool $installed_package_available = true;
	public string $installed_version         = '1.2.3';

	public function __construct() {
	}

	public function is_installed( string $identifier ): bool {
		unset( $identifier );
		return $this->installed;
	}

	/** @phpstan-pure */
	public function has_management_record( mixed $identifier ): bool {
		unset( $identifier );
		return false;
	}

	public function installed_plugin_from_file( string $file ): Plugin {
		if ( ! $this->installed_package_available ) {
			throw new RuntimeException( 'Installed plugin unavailable.' );
		}
		return new OneShotInstalledPlugin( $file, $this->installed_version );
	}

	public function adopt_release( Plugin $plugin, ManagedReleaseConfiguration $configuration, int $user_id ): PackageMutationResult {
		unset( $configuration, $user_id );
		++$this->adoption_calls;
		$this->adopted_package = $plugin;
		return PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the contract it exercises.
final class OneShotThemeRepository extends ThemeRepository {
	public function __construct() {
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the contract it exercises.
final class OneShotInstalledPlugin extends Plugin {
	public function __construct( string $file = '', string $version = '' ) {
		$this->file    = $file;
		$this->name    = 'Example';
		$this->version = $version;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the contract it exercises.
final class OneShotUpdaterLock extends WordPressUpdaterLock {
	public int $acquire_calls         = 0;
	public int $release_calls         = 0;
	public bool $release_result       = true;
	public bool $lock_held            = false;
	public bool $strict_release_token = false;
	public ?string $active_token      = null;

	public function current_token(): ?string {
		if ( null !== $this->active_token ) {
			return $this->active_token;
		}
		return ! $this->lock_held && $this->acquire_calls > $this->release_calls ? '1700000004' : null;
	}

	public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
		unset( $owner_operation );
		++$this->acquire_calls;
		if ( $this->lock_held ) {
			throw new RuntimeException( 'Lock held.' );
		}
		$this->active_token = '1700000004';
		return '1700000004';
	}

	public function release( string $token ): bool {
		++$this->release_calls;
		if ( $this->strict_release_token && $this->active_token !== $token ) {
			return false;
		}
		if ( $this->active_token === $token ) {
			$this->active_token = null;
		}
		return $this->release_result;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside the contract it exercises.
final class OneShotSourceGuardDatabase {
	public string $last_error = '';

	/** @var list<object> */
	public array $rows = array();

	public function prepare( string $query, mixed ...$arguments ): string {
		unset( $arguments );
		return $query;
	}

	/** @return list<object> */
	public function get_results( string $query ): array {
		unset( $query );
		return $this->rows;
	}
}
