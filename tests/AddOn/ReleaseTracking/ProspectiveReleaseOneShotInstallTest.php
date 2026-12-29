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

use Closure;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\Deployment\DeploymentPolicy;
use RAN\PackageRepositoryRequestResolver;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseArtifactCustody;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquisition;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Tests\Support\FakeProtocol13ReleaseBridge;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\Tests\Support\TestReleaseArtifactCustody;
use RAN\Theme;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseSourceBridge;
use RAN\WordPress\WordPressUpdaterLock;
use ReflectionMethod;
use RuntimeException;
use Throwable;

require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';

/** Covers one-shot prospective release acquisition, guardrails, lock custody, and adoption invariants. */
final class ProspectiveReleaseOneShotInstallTest extends TestCase {
	use CapturesBoosterLog;

	private const FINGERPRINT = 'v2:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

	private ?string $artifact_path = null;

	/** @var list<string> */
	private array $artifact_paths = array();

	private int $resolve_calls          = 0;
	private int $inspection_calls       = 0;
	private int $reviewed_acquire_calls = 0;
	private int $one_shot_acquire_calls = 0;
	private int $handoff_calls          = 0;
	private int $discard_calls          = 0;
	private int $install_calls          = 0;
	private int $adoption_calls         = 0;
	private int $lock_acquire_calls     = 0;
	private int $lock_release_calls     = 0;
	private bool $plugin_installed      = false;
	private bool $lock_held             = false;
	private ?string $active_token       = null;
	private ?Plugin $adopted_package    = null;

	private ?RepositoryReference $last_reference                                = null;
	private ?RepositoryReleaseInspection $inspect_result                        = null;
	private RepositoryReleaseOneShotAcquisition|Throwable|null $one_shot_result = null;

	/** @var array{package_type?: string, repository?: RepositoryReference, release_id?: string, tag?: string, channel?: string} */
	private array $one_shot_input = array();

	#[Before]
	protected function set_up(): void {
		$this->start_log_capture();
		$GLOBALS['ran_booster_prospective_options']              = array();
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_package_mutation_guard_contexts']  = array();
		Recorder::reset();
	}

	#[After]
	protected function tear_down(): void {
		$this->stop_log_capture();
		foreach ( $this->artifact_paths as $path ) {
			self::remove_artifact_file( $path );
		}
		$this->artifact_path  = null;
		$this->artifact_paths = array();
		unset(
			$GLOBALS['ran_booster_prospective_options'],
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts'],
			$GLOBALS['ran_booster_wp_pusher_active_plugins'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_general_preferences']
		);
		Recorder::reset();
	}

	// Its own process, so the plugin root it defines for the announced path never leaks into other test worlds.
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_one_shot_install_acquires_once_verifies_installs_returns_fingerprint_and_leaves_target_inactive(): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', '/tmp/wp-content/plugins' );
		}
		$this->one_shot_result = new RepositoryReleaseOneShotAcquisition( $this->inspection(), $this->create_artifact() );

		$result = $this->facade()->install_one_shot(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			'stable',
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
		self::assertSame( 1, $this->resolve_calls );
		self::assertSame( 0, $this->inspection_calls );
		self::assertSame( 0, $this->reviewed_acquire_calls );
		self::assertSame( 1, $this->one_shot_acquire_calls );
		self::assertSame( 'plugin', $this->one_shot_input['package_type'] ?? null );
		self::assertSame( '42', $this->one_shot_input['release_id'] ?? null );
		self::assertSame( 'v1.2.3', $this->one_shot_input['tag'] ?? null );
		self::assertSame( 'stable', $this->one_shot_input['channel'] ?? null );
		self::assertSame( 1, $this->lock_acquire_calls );
		self::assertSame( 1, $this->lock_release_calls );
		self::assertSame( 1, $this->handoff_calls );
		self::assertSame( 1, $this->install_calls );
		self::assertSame( 1, $this->adoption_calls );
		self::assertSame( DeploymentPolicy::AUTOMATIC, $this->adopted_package?->get_deployment_policy() );
		self::assertSame( PackageSource::RELEASE_ASSET, $this->adopted_package->get_source() );
		self::assertSame( array(), $GLOBALS['ran_booster_prospective_options']['active_plugins'] ?? array() );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
		self::assertCount( 1, Recorder::fired() );
		self::assertSame( 'v1.2.3', Recorder::fired()[0]['release_tag'] ?? null );
	}

	public function test_one_shot_theme_install_succeeds_with_fingerprint(): void {
		$this->one_shot_result = new RepositoryReleaseOneShotAcquisition(
			$this->inspection( '99', 'v2.0.0-beta.1', '2.0.0-beta.1', 'example-theme', 'style.css' ),
			$this->create_artifact( 'example-theme', 'style.css', '2.0.0-beta.1' )
		);

		$adoptions = 0;
		$themes    = $this->createMock( ThemeRepository::class );
		$theme     = $this->createPartialMock( Theme::class, array( 'get_identifier', 'get_version' ) );
		$theme->method( 'get_identifier' )->willReturn( 'example-theme' );
		$theme->method( 'get_version' )->willReturn( '2.0.0-beta.1' );
		$themes->method( 'is_installed' )->willReturnCallback( fn (): bool => $this->install_calls > 0 );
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

		$result = $this->facade( themes: $themes )->install_one_shot(
			'theme',
			$this->repository_request( expected_repository_id: '123456789' ),
			'99',
			'v2.0.0-beta.1',
			'prerelease',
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
		self::assertSame( 0, $this->inspection_calls );
		self::assertSame( 1, $this->one_shot_acquire_calls );
		self::assertSame( 1, $this->lock_acquire_calls );
		self::assertSame( 1, $this->lock_release_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_one_shot_nonce_scope_is_isolated_from_reviewed_install(): void {
		$facade          = $this->facade();
		$reviewed_action = $facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::MANUAL );
		$one_shot_action = $facade->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::MANUAL );

		self::assertNotSame( $reviewed_action, $one_shot_action );
		self::assertNotSame( $one_shot_action, $facade->nonce_action( 'install_one_shot', 'theme', null, DeploymentPolicy::MANUAL ) );
		self::assertNotSame( $one_shot_action, $facade->nonce_action( 'install_one_shot', 'plugin', null, DeploymentPolicy::AUTOMATIC ) );
		self::assertNotSame( $one_shot_action, $facade->nonce_action( 'install_one_shot', 'plugin', 'example/example.php', DeploymentPolicy::MANUAL ) );
	}

	public function test_one_shot_enforces_multisite_capability_credential_authority_and_file_mod_guards(): void {
		$facade = $this->facade();

		// Multisite / unsupported runtime refuses before any provider call.
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = true;
		$multisite = $this->install_default_plugin( $facade );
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
			'stable'
		);
		self::assertFalse( $credentialed->successful() );
		self::assertSame( 'forbidden', $credentialed->code() );
		unset( $GLOBALS['ran_booster_test_capabilities'] );

		// Disallowed file modifications refuse before repository resolution or acquisition.
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$file_mods = $this->install_default_plugin( $facade );
		self::assertFalse( $file_mods->successful() );
		self::assertSame( 'install_failed', $file_mods->code() );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		// Invalid release_id / tag / channel / expected_identifier fail closed.
		self::assertSame( 'forbidden', $facade->install_one_shot( 'plugin', $this->repository_request(), '', 'v1.2.3', 'stable' )->code() );
		self::assertSame( 'forbidden', $facade->install_one_shot( 'plugin', $this->repository_request(), '42', "v1\nbad", 'stable' )->code() );
		$invalid_channel = ( new ReflectionMethod( $facade, 'install_one_shot' ) )->invoke( $facade, 'plugin', $this->repository_request(), '42', 'v1.2.3', 'beta' );
		self::assertInstanceOf( ProspectiveReleaseResult::class, $invalid_channel );
		self::assertSame( 'forbidden', $invalid_channel->code() );
		self::assertSame( 'forbidden', $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', '../bad.php' )->code() );

		self::assertSame( 0, $this->resolve_calls );
		self::assertSame( 0, $this->one_shot_acquire_calls );
		self::assertSame( 0, $this->install_calls );
	}

	public function test_provider_without_release_support_fails_closed_for_one_shot_and_reviewed_install(): void {
		$on_resolve = function (): void {
			++$this->resolve_calls;
		};
		$provider   = new class( $on_resolve ) implements RepositoryProvider {
			use SuppliesProviderDiagnostics;

			/** @param Closure(): void $on_resolve */
			public function __construct( private readonly Closure $on_resolve ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'Non-release provider', 'https://github.com/', 'Owner' );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				( $this->on_resolve )();
				return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), $request->locator, 'example', '123456789', false, 'main', null );
			}
		};
		$facade     = $this->facade( provider: $provider );

		$one_shot = $this->install_default_plugin( $facade );
		self::assertFalse( $one_shot->successful() );
		self::assertSame( 'unsupported_provider', $one_shot->code() );
		self::assertSame( array(), $one_shot->data() );
		self::assertSame( 0, $this->resolve_calls );
		self::assertSame( 0, $this->install_calls );

		$reviewed = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable' );
		self::assertFalse( $reviewed->successful() );
		self::assertSame( 'unsupported_provider', $reviewed->code() );
		self::assertSame( 0, $this->resolve_calls );
		self::assertSame( 0, $this->install_calls );
	}

	public function test_reassigned_repository_identity_and_source_conflicts_fail_closed_before_one_shot_acquisition(): void {
		$provider   = $this->release_provider( 'repo-current' );
		$reassigned = $this->facade( provider: $provider )->install_one_shot(
			'plugin',
			$this->repository_request( expected_repository_id: 'repo-expected' ),
			'42',
			'v1.2.3',
			'stable'
		);
		self::assertFalse( $reassigned->successful() );
		self::assertSame( 'install_failed', $reassigned->code() );
		self::assertSame( 0, $this->one_shot_acquire_calls );
		self::assertSame( 0, $this->install_calls );

		$conflict_guard = $this->source_guard(
			array(
				(object) array(
					'type'                   => 2,
					'package'                => 'existing-theme',
					'source'                 => PackageSource::RELEASE_ASSET->value,
					'provider'               => 'gh',
					'provider_repository_id' => 'repo-current',
				),
			)
		);
		$conflict       = $this->install_default_plugin( $this->facade( provider: $provider, source_guard: $conflict_guard ) );
		self::assertFalse( $conflict->successful() );
		self::assertSame( 'release_repository_conflict', $conflict->code() );
		self::assertSame( 0, $this->one_shot_acquire_calls );
		self::assertSame( 0, $this->install_calls );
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
	}

	/** @param array<string, string> $expected_data */
	#[DataProvider( 'drifted_one_shot_evidence' )]
	public function test_drifted_one_shot_evidence_discards_artifact_without_lock_or_writes(
		RepositoryReleaseInspection $inspection,
		string $expected_code,
		array $expected_data
	): void {
		$this->one_shot_result = new RepositoryReleaseOneShotAcquisition( $inspection, $this->create_artifact() );

		$result = $this->install_default_plugin( $this->facade() );

		self::assertFalse( $result->successful() );
		self::assertSame( $expected_code, $result->code() );
		self::assertSame( $expected_data, $result->data() );
		self::assertSame( 1, $this->discard_calls );
		self::assertSame( 0, $this->handoff_calls );
		self::assertSame( 0, $this->lock_acquire_calls );
		self::assertSame( 0, $this->install_calls );
		self::assertSame( 0, $this->adoption_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_failed_discard_after_drifted_evidence_reports_cleanup_failure(): void {
		$this->one_shot_result = new RepositoryReleaseOneShotAcquisition(
			$this->inspection( release_id: '99' ),
			$this->create_artifact( discard_result: false )
		);

		$result = $this->install_default_plugin( $this->facade() );

		self::assertFalse( $result->successful() );
		self::assertSame( 'installation_cleanup_failed', $result->code() );
		self::assertSame( 1, $this->discard_calls );
		self::assertSame( 0, $this->lock_acquire_calls );
		self::assertSame( 0, $this->install_calls );
	}

	/**
	 * @return iterable<string, array{Throwable, string, array<string, mixed>}>
	 */
	public static function verification_failure_cases(): iterable {
		yield 'missing digest' => array(
			RepositoryReleaseRejected::for_reason( 'digest_missing' ),
			'release_invalid',
			array( 'rejection_reason' => 'digest_missing' ),
		);
		yield 'digest mismatch' => array(
			RepositoryReleaseRejected::for_reason( 'download_digest_mismatch' ),
			'release_invalid',
			array( 'rejection_reason' => 'download_digest_mismatch' ),
		);
		yield 'unsafe archive path' => array(
			RepositoryReleaseRejected::for_reason( 'package_archive_path_unsafe' ),
			'release_invalid',
			array( 'rejection_reason' => 'package_archive_path_unsafe' ),
		);
		yield 'header version mismatch' => array(
			RepositoryReleaseRejected::for_reason( 'release_version_mismatch' ),
			'release_invalid',
			array( 'rejection_reason' => 'release_version_mismatch' ),
		);
		yield 'primary failure leads ordered multi-rejection list' => array(
			RepositoryReleaseRejected::from_failures(
				array(
					new ProviderFailure( 'package_asset_missing' ),
					new ProviderFailure( 'package_header_missing' ),
				)
			),
			'release_invalid',
			array(
				'rejection_reason'  => 'package_asset_missing',
				'rejection_reasons' => array( 'package_asset_missing', 'package_header_missing' ),
			),
		);
		yield 'generic release incompatible has no detail key' => array(
			RepositoryReleaseRejected::for_reason( 'release_incompatible' ),
			'release_invalid',
			array(),
		);
		yield 'release changed' => array(
			RepositoryReleaseRejected::for_reason( 'release_changed' ),
			'release_changed',
			array(),
		);
		yield 'cleanup failed' => array(
			RepositoryReleaseRejected::for_reason( 'cleanup_failed' ),
			'installation_cleanup_failed',
			array(),
		);
		yield 'invalid release' => array(
			RepositoryReleaseRejected::for_reason( 'release_invalid' ),
			'release_invalid',
			array(),
		);
		yield 'unexpected provider throwable hides raw text' => array(
			new RuntimeException( 'ghp_secret_raw_upstream_message' ),
			'unable_to_check',
			array(),
		);
	}

	/** @param array<string, mixed> $expected_data */
	#[DataProvider( 'verification_failure_cases' )]
	public function test_verification_failures_install_nothing_report_bounded_checks_and_log_codes_only(
		Throwable $failure,
		string $expected_code,
		array $expected_data
	): void {
		$this->one_shot_result = $failure;

		$result = $this->install_default_plugin( $this->facade() );

		self::assertFalse( $result->successful() );
		self::assertSame( $expected_code, $result->code() );
		self::assertSame( $expected_data, $result->data() );
		self::assertSame( 0, $this->lock_acquire_calls );
		self::assertSame( 0, $this->install_calls );
		self::assertSame( 0, $this->adoption_calls );
		self::assertSame( array(), Recorder::fired() );
		foreach ( $this->captured_log_lines() as $line ) {
			self::assertStringNotContainsString( 'ghp_secret_raw_upstream_message', $line );
		}
	}

	public function test_one_shot_acquisition_preserves_carried_provider_failure_and_rate_limit_cooldown(): void {
		$GLOBALS['ran_booster_cooldown_transients'] = array();
		try {
			$facade                = $this->facade();
			$this->one_shot_result = new ProviderRequestFailed( new ProviderFailure( 'permission_denied', 403 ) );
			$denied                = $this->install_default_plugin( $facade );
			self::assertFalse( $denied->successful() );
			self::assertSame( 'unable_to_check', $denied->code() );
			self::assertSame( array( 'provider_failure' => 'permission_denied' ), $denied->data() );

			$this->one_shot_result = new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 240 ) );
			$rate_limited          = $this->install_default_plugin( $facade );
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
		$this->one_shot_result = RepositoryReleaseRejected::for_reason( 'package_header_missing' );
		$this->inspect_result  = $this->inspection( main_file: 'style.css' );

		$browser = $this->install_default_plugin( $this->facade() );
		self::assertFalse( $browser->successful() );
		self::assertSame( 'release_invalid', $browser->code() );
		self::assertSame( array( 'rejection_reason' => 'package_type_mismatch' ), $browser->data() );
		self::assertSame( 1, $this->inspection_calls );
		self::assertSame( 0, $this->install_calls );
	}

	public function test_one_shot_lock_contention_discards_artifact_without_reclaiming_or_installing(): void {
		$this->one_shot_result = new RepositoryReleaseOneShotAcquisition( $this->inspection(), $this->create_artifact() );

		$result = $this->install_default_plugin( $this->facade( lock: $this->updater_lock( lock_held: true ) ) );

		self::assertFalse( $result->successful() );
		self::assertSame( 'install_failed', $result->code() );
		self::assertSame( 1, $this->lock_acquire_calls );
		self::assertSame( 0, $this->lock_release_calls );
		self::assertTrue( $this->lock_held );
		self::assertSame( 1, $this->discard_calls );
		self::assertSame( 0, $this->handoff_calls );
		self::assertSame( 0, $this->install_calls );
		self::assertSame( 0, $this->adoption_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_one_shot_partial_and_uncertain_outcomes_never_claim_adoption(): void {
		// Case 1: WordPress executor fails while files are present -> installed_but_unmanaged.
		$this->one_shot_result = new RepositoryReleaseOneShotAcquisition( $this->inspection(), $this->create_artifact() );
		$partial               = $this->install_default_plugin(
			$this->facade( executor: $this->executor( CorePackageExecutionResult::failed( FailureReason::CORE_WORDPRESS_FAILED ) ) )
		);
		self::assertFalse( $partial->successful() );
		self::assertSame( 'installed_but_unmanaged', $partial->code() );
		self::assertSame( 0, $this->adoption_calls );
		self::assertSame( array(), Recorder::fired() );

		// Case 2: Installed package unreadable after executor -> management_state_uncertain.
		$this->one_shot_result = new RepositoryReleaseOneShotAcquisition( $this->inspection(), $this->create_artifact() );
		$uncertain             = $this->install_default_plugin(
			$this->facade( plugins: $this->plugin_repository( installed_package_available: false ) )
		);
		self::assertFalse( $uncertain->successful() );
		self::assertSame( 'management_state_uncertain', $uncertain->code() );
		self::assertSame( 0, $this->adoption_calls );
		self::assertSame( array(), Recorder::fired() );

		// Case 3: Target becomes active during install -> installed_but_unmanaged.
		$this->one_shot_result = new RepositoryReleaseOneShotAcquisition( $this->inspection(), $this->create_artifact() );
		$activated             = $this->install_default_plugin(
			$this->facade(
				executor: $this->executor(
					on_install: static function (): void {
						$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array( 'example/example.php' );
					}
				)
			)
		);
		self::assertFalse( $activated->successful() );
		self::assertSame( 'installed_but_unmanaged', $activated->code() );
		self::assertSame( 0, $this->adoption_calls );
		self::assertSame( array(), Recorder::fired() );
	}

	public function test_one_shot_refuses_when_lock_replaced_during_handoff_or_when_lock_release_fails(): void {
		$this->one_shot_result = new RepositoryReleaseOneShotAcquisition(
			$this->inspection(),
			$this->create_artifact(
				on_handoff: function (): void {
					$this->active_token = '1700009999';
				}
			)
		);
		$replaced              = $this->install_default_plugin( $this->facade( lock: $this->updater_lock( strict_release_token: true ) ) );
		self::assertFalse( $replaced->successful() );
		self::assertSame( 'installation_cleanup_failed', $replaced->code() );
		self::assertSame( 0, $this->install_calls );
		self::assertSame( array(), Recorder::fired() );
		self::assertFileDoesNotExist( (string) $this->artifact_path );

		// Lock release failure after install converts outcome to installation_cleanup_failed and withholds announcement.
		$this->one_shot_result = new RepositoryReleaseOneShotAcquisition( $this->inspection(), $this->create_artifact() );
		$release_failed        = $this->install_default_plugin( $this->facade( lock: $this->updater_lock( release_result: false ) ) );
		self::assertFalse( $release_failed->successful() );
		self::assertSame( 'installation_cleanup_failed', $release_failed->code() );
		self::assertSame( self::FINGERPRINT, $release_failed->data()['fingerprint'] ?? null );
		self::assertSame( array(), Recorder::fired() );
	}

	private function facade(
		?PluginRepository $plugins = null,
		?WordPressCorePackageExecutor $executor = null,
		?RepositoryProvider $provider = null,
		?WordPressUpdaterLock $lock = null,
		?RepositorySourceGuard $source_guard = null,
		?ThemeRepository $themes = null
	): NativeProspectiveReleaseFacade {
		$provider     ??= $this->release_provider();
		$registry       = new ProviderRegistry( array( $provider ) );
		$release_bridge = ( new FakeProtocol13ReleaseBridge(
			inspect_override: function ( string $provider_code, string $target_type, string $locator, string $release_id, string $tag, string $channel, array $context ) use ( $provider ): array {
				unset( $provider_code, $target_type, $locator, $release_id, $tag, $channel );
				if ( ! $provider instanceof RepositoryReleaseSupport ) {
					return FakeProtocol13ReleaseBridge::failure_envelope( array( 'code' => 'operation_failed' ), 'complete' );
				}
				++$this->inspection_calls;
				if ( null === $this->inspect_result ) {
					return self::bridge_failure_envelope( RepositoryReleaseRejected::for_reason( 'package_header_missing' ) );
				}

				return self::bridge_ok_envelope(
					'release_inspected',
					FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $this->inspect_result ),
					'complete'
				);
			},
			acquire_override: function ( string $provider_code, string $target_type, string $locator, string $release_id, string $tag, string $channel, ?string $expected_fingerprint, array $context ) use ( $provider ): array {
				unset( $provider_code );
				if ( ! $provider instanceof RepositoryReleaseSupport ) {
					return FakeProtocol13ReleaseBridge::failure_envelope( array( 'code' => 'operation_failed' ), 'complete' );
				}
				try {
					$reference = $this->last_reference ?? new RepositoryReference( $locator, (string) $context['repository_id'], false, null );
					if ( null !== $expected_fingerprint ) {
						++$this->reviewed_acquire_calls;
						throw new RuntimeException( 'Reviewed acquire should not be called by one-shot.' );
					}
					++$this->one_shot_acquire_calls;
					$this->one_shot_input = array(
						'package_type' => $target_type,
						'repository'   => $reference,
						'release_id'   => $release_id,
						'tag'          => $tag,
						'channel'      => $channel,
					);
					if ( $this->one_shot_result instanceof Throwable ) {
						throw $this->one_shot_result;
					}
					if ( ! $this->one_shot_result instanceof RepositoryReleaseOneShotAcquisition ) {
						throw new RuntimeException( 'One-shot acquisition fixture is unavailable.' );
					}
					$acquired = $this->one_shot_result;

					return self::bridge_ok_envelope(
						'release_acquired',
						array(
							'inspection' => FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $acquired->inspection, $acquired->artifact, $this->artifact_path ),
							'artifact'   => FakeProtocol13ReleaseBridge::wrap_artifact( $acquired->artifact ),
						),
						'retained'
					);
				} catch ( ProviderRequestFailed $failure ) {
					throw $failure;
				} catch ( Throwable $failure ) {
					return self::bridge_failure_envelope( $failure );
				}
			}
		) )->bridge();

		return new NativeProspectiveReleaseFacade(
			new PackageRepositoryRequestResolver( $registry ),
			$executor ?? $this->executor(),
			$plugins ?? $this->plugin_repository(),
			$themes ?? $this->createStub( ThemeRepository::class ),
			$lock ?? $this->updater_lock(),
			$registry,
			can_manage: static fn (): bool => true,
			current_user_id: static fn (): int => 7,
			source_guard: $source_guard ?? $this->source_guard(),
			unresolved_attempt: static fn (): bool => false,
			destination_exists: static fn (): bool => false,
			release_bridge: $release_bridge
		);
	}

	/**
	 * @param array<string, mixed> $value
	 * @return array<string, mixed>
	 */
	private static function bridge_ok_envelope( string $code, array $value, string $cleanup_status ): array {
		return array(
			'ok'             => true,
			'code'           => $code,
			'value'          => $value,
			'retry_after'    => null,
			'cleanup_status' => $cleanup_status,
			'rejections'     => null,
			'fault'          => null,
		);
	}

	/** @return array<string, mixed> */
	private static function bridge_failure_envelope( Throwable $failure ): array {
		$cleanup_status = $failure instanceof RepositoryReleaseRejected && 'cleanup_failed' === $failure->primary_reason()
			? 'failed'
			: 'complete';

		return FakeProtocol13ReleaseBridge::failure_envelope(
			ManagedReleaseSourceBridge::translate_exception_to_envelope( $failure, true ),
			$cleanup_status
		);
	}

	private function release_provider( string $repository_id = '123456789' ): RepositoryProvider {
		$on_resolve = function (): void {
			++$this->resolve_calls;
		};
		$on_ref     = function ( RepositoryReference $reference ): void {
			$this->last_reference = $reference;
		};

		return new class( $repository_id, $on_resolve, $on_ref ) implements RepositoryProvider, RepositoryReleaseSupport {
			use SuppliesProviderDiagnostics;

			/**
			 * @param Closure(): void                    $on_resolve
			 * @param Closure(RepositoryReference): void $on_ref
			 */
			public function __construct(
				private readonly string $repository_id,
				private readonly Closure $on_resolve,
				private readonly Closure $on_ref
			) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'One-shot provider', 'https://github.com/', 'Owner' );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				( $this->on_resolve )();
				return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), $request->locator, 'example', $this->repository_id, false, 'main', null );
			}

			public function expected_update_uri( RepositoryReference $repository ): string {
				( $this->on_ref )( $repository );
				return 'https://github.com/' . $repository->locator;
			}

			public function release_details_url( RepositoryReference $repository, string $tag ): string {
				return 'https://github.com/' . $repository->locator . '/releases/tag/' . rawurlencode( $tag );
			}

			public function list_releases( RepositoryReference $repository, array $conditional = array(), bool $asset_binding = false ): array {
				( $this->on_ref )( $repository );
				unset( $conditional, $asset_binding );
				return array(
					'ok'         => true,
					'candidates' => array(),
				);
			}

			public function resolve_release( RepositoryReference $repository, string $provider_release_id, ?string $expected_tag = null ): array {
				unset( $repository, $provider_release_id, $expected_tag );
				throw new RuntimeException( 'Unused in one-shot test.' );
			}
		};
	}

	/** @param (Closure(): void)|null $on_handoff */
	private function create_artifact(
		string $root = 'example',
		string $main_file = 'example.php',
		string $version = '1.2.3',
		bool $discard_result = true,
		?Closure $on_handoff = null
	): RepositoryReleaseArtifact {
		$path = tempnam( sys_get_temp_dir(), 'ran-one-shot-' );
		self::assertIsString( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only temporary archive payload.
		file_put_contents( $path, 'verified-one-shot-release-archive' );
		$this->artifact_path    = $path;
		$this->artifact_paths[] = $path;
		$on_discard             = function ( bool $already_closed ) use ( $path, $discard_result ): bool {
			++$this->discard_calls;
			return $already_closed || ( $discard_result && self::remove_artifact_file( $path ) );
		};
		$on_handoff_call        = function () use ( $on_handoff ): void {
			++$this->handoff_calls;
			if ( null !== $on_handoff ) {
				$on_handoff();
			}
		};

		return new class( $path, $version, str_repeat( 'a', 40 ), $root, $main_file, $on_discard, $on_handoff_call ) implements RepositoryReleaseArtifact {
			private bool $handed_off = false;
			private bool $discarded  = false;

			/**
			 * @param Closure(bool): bool $on_discard
			 * @param Closure(): void     $on_handoff_call
			 */
			public function __construct(
				private readonly string $path,
				private readonly string $release_version,
				private readonly string $commit,
				private readonly string $root,
				private readonly string $metadata_file,
				private readonly Closure $on_discard,
				private readonly Closure $on_handoff_call
			) {
			}

			public function discard(): bool {
				$this->discarded = ( $this->on_discard )( $this->handed_off || $this->discarded );
				return $this->discarded;
			}

			public function handoff_to_core(): RepositoryReleaseArtifactCustody {
				if ( $this->handed_off || $this->discarded ) {
					throw new RuntimeException( 'The release artifact is unavailable.' );
				}
				( $this->on_handoff_call )();
				$this->handed_off = true;
				return TestReleaseArtifactCustody::from_path( $this->path, $this->commit, $this->release_version );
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
					'theme'  => $this->root,
					default  => throw new RuntimeException( 'The package type is invalid.' ),
				};
			}
		};
	}

	private function plugin_repository( bool $installed_package_available = true ): PluginRepository {
		$this->plugin_installed = false;
		$this->adoption_calls   = 0;
		$this->adopted_package  = null;
		$plugins                = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnCallback( fn (): bool => $this->plugin_installed );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$plugins->method( 'installed_plugin_from_file' )->willReturnCallback(
			static function ( string $file ) use ( $installed_package_available ): Plugin {
				if ( ! $installed_package_available ) {
					throw new RuntimeException( 'Installed plugin unavailable.' );
				}
				return new class( $file ) extends Plugin {
					public function __construct( string $file = '' ) {
						$this->file    = $file;
						$this->name    = 'Example';
						$this->version = '1.2.3';
					}
				};
			}
		);
		$plugins->method( 'adopt_release' )->willReturnCallback(
			function ( Plugin $plugin ): PackageMutationResult {
				++$this->adoption_calls;
				$this->adopted_package = $plugin;
				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);

		return $plugins;
	}

	/** @param (Closure(): void)|null $on_install */
	private function executor(
		?CorePackageExecutionResult $result = null,
		?Closure $on_install = null
	): WordPressCorePackageExecutor {
		$this->install_calls = 0;
		$executor            = $this->createStub( WordPressCorePackageExecutor::class );
		$install             = function () use ( $result, $on_install ): CorePackageExecutionResult {
			++$this->install_calls;
			$this->plugin_installed = true;
			if ( null !== $on_install ) {
				$on_install();
			}
			return $result ?? CorePackageExecutionResult::succeeded();
		};
		$executor->method( 'install_plugin' )->willReturnCallback( $install );
		$executor->method( 'install_theme' )->willReturnCallback( $install );

		return $executor;
	}

	private function updater_lock(
		bool $lock_held = false,
		bool $release_result = true,
		bool $strict_release_token = false
	): WordPressUpdaterLock {
		$this->lock_held          = $lock_held;
		$this->lock_acquire_calls = 0;
		$this->lock_release_calls = 0;
		$this->active_token       = null;
		$lock                     = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'current_token' )->willReturnCallback(
			fn (): ?string => $this->active_token ?? ( ! $this->lock_held && $this->lock_acquire_calls > $this->lock_release_calls ? '1700000004' : null )
		);
		$lock->method( 'acquire' )->willReturnCallback(
			function (): string {
				++$this->lock_acquire_calls;
				if ( $this->lock_held ) {
					throw new RuntimeException( 'Lock held.' );
				}
				$this->active_token = '1700000004';
				return '1700000004';
			}
		);
		$lock->method( 'release' )->willReturnCallback(
			function ( string $token ) use ( $release_result, $strict_release_token ): bool {
				++$this->lock_release_calls;
				if ( $strict_release_token && $this->active_token !== $token ) {
					return false;
				}
				if ( $this->active_token === $token ) {
					$this->active_token = null;
				}
				return $release_result;
			}
		);

		return $lock;
	}

	/** @param list<object> $rows */
	private function source_guard( array $rows = array() ): RepositorySourceGuard {
		$database = new class( $rows ) {
			public string $last_error = '';

			/** @param list<object> $rows */
			public function __construct( private readonly array $rows ) {
			}

			public function prepare( string $query, mixed ...$arguments ): string {
				unset( $arguments );
				return $query;
			}

			/** @return list<object> */
			public function get_results( string $query ): array {
				unset( $query );
				return $this->rows;
			}
		};

		return new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
	}

	private static function remove_artifact_file( string $path ): bool {
		if ( is_link( $path ) || is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only temporary artifact cleanup.
			return unlink( $path );
		}

		return true;
	}

	private function install_default_plugin( NativeProspectiveReleaseFacade $facade ): ProspectiveReleaseResult {
		return $facade->install_one_shot( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable' );
	}

	private function inspection(
		string $release_id = '42',
		string $tag = 'v1.2.3',
		string $version = '1.2.3',
		string $root = 'example',
		string $main_file = 'example.php',
		string $fingerprint = self::FINGERPRINT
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
