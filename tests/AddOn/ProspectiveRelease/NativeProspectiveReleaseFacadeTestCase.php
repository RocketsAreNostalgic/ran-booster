<?php
/**
 * Shared test harness for NativeProspectiveReleaseFacade and ProspectiveReleaseCandidateReader suites.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

require_once dirname( __DIR__, 2 ) . '/Support/WPError.php';
require_once dirname( __DIR__, 2 ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Portability/WpPusherCoexistenceWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/fixtures/ran-booster-release-capability-provider/src/Providers.php';
require_once dirname( __DIR__, 2 ) . '/Support/PackageInstalledActionRecorder.php';
require_once dirname( __DIR__, 2 ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__, 2 ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';

use Closure;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\ReleaseArtifactCleanupFailure;
use RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader;
use RAN\PackageRepositoryRequestResolver;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseArtifactCustody;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\AddOn\TempFixtureFiles;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Tests\Support\FakeProtocol13ReleaseBridge;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\Theme;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseSourceBridge;
use RuntimeException;
use Throwable;

/**
 * Provides WordPress test stubs, log capture lifecycle, and shared prospective release facade builders.
 */
abstract class NativeProspectiveReleaseFacadeTestCase extends TestCase {
	use CapturesBoosterLog {
		start_log_capture as protected;
		captured_log_lines as protected;
		stop_log_capture as protected;
	}

	protected const FINGERPRINT = 'v2:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	protected ProspectivePluginRepository $plugins;
	protected ProspectiveExecutor $executor;
	protected ProspectiveUpdaterLock $lock;
	protected ?string $artifact_path                                 = null;
	protected ?ProspectiveRepositoryReleaseArtifact $acquisition     = null;
	protected ?ProspectiveSourceGuardDatabase $source_guard_database = null;

	/** @var list<string> */
	private array $artifact_paths = array();

	#[Before]
	protected function set_up(): void {
		ProspectiveRepositoryProvider::reset();
		$this->plugins               = new ProspectivePluginRepository();
		$this->executor              = new ProspectiveExecutor();
		$this->lock                  = new ProspectiveUpdaterLock();
		$this->source_guard_database = null;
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
		ProspectiveRepositoryProvider::reset();
		foreach ( $this->artifact_paths as $path ) {
			TempFixtureFiles::remove_path( $path );
		}
		$this->artifact_paths = array();
		$this->artifact_path  = null;
		$this->acquisition    = null;
		unset(
			$GLOBALS['ran_booster_prospective_options'],
			$GLOBALS['ran_booster_wp_pusher_active_plugins'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_capability_checks'],
			$GLOBALS['ran_booster_test_general_preferences']
		);
		Recorder::reset();
	}

	/** Build a partial Theme stub returning the requested identifier and (optionally mutable) version. */
	protected function theme_stub( string $identifier = 'example', string $version = '1.2.3', ?string &$dynamic_version = null ): Theme {
		$theme = $this->createPartialMock( Theme::class, array( 'get_identifier', 'get_version' ) );
		$theme->method( 'get_identifier' )->willReturn( $identifier );
		if ( null !== $dynamic_version ) {
			$theme->method( 'get_version' )->willReturnCallback(
				static function () use ( &$dynamic_version ): string {
					return (string) $dynamic_version;
				}
			);
		} else {
			$theme->method( 'get_version' )->willReturn( $version );
		}

		return $theme;
	}

	/** A theme repository whose target appears once the executor runs, counting release adoptions. */
	protected function themes_installed_by(
		ProspectiveExecutor $executor,
		int &$adoptions,
		string $identifier = 'example',
		string $version = '1.2.3',
		?Closure $on_adopt = null,
		bool $already_installed = false,
		?string &$dynamic_version = null
	): ThemeRepository {
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'is_installed' )->willReturnCallback( static fn (): bool => $already_installed || $executor->install_calls > 0 );
		$themes->method( 'has_management_record' )->willReturn( false );
		$themes->method( 'installed_theme_from_stylesheet' )->willReturn( $this->theme_stub( $identifier, $version, $dynamic_version ) );
		$themes->method( 'adopt_release' )->willReturnCallback(
			static function ( Theme $package, ManagedReleaseConfiguration $configuration, int $user_id ) use ( &$adoptions, $on_adopt ): PackageMutationResult {
				++$adoptions;
				if ( null !== $on_adopt ) {
					$on_adopt( $package, $configuration, $user_id );
				}
				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);

		return $themes;
	}

	protected function ready_acquisition(): ProspectiveRepositoryReleaseArtifact {
		if ( ! $this->acquisition instanceof ProspectiveRepositoryReleaseArtifact ) {
			throw new RuntimeException( 'Expected a prepared release artifact fixture.' );
		}

		return $this->acquisition;
	}

	protected function create_release_artifact(
		string $main_file = 'example.php',
		string $root = 'example',
		string $version = '1.2.3',
		bool $discard_result = true,
		?Closure $on_handoff = null
	): ProspectiveRepositoryReleaseArtifact {
		$artifact_path = tempnam( sys_get_temp_dir(), 'ran-booster-prospective-' );
		if ( false === $artifact_path ) {
			throw new RuntimeException( 'The test release artifact could not be created.' );
		}
		TempFixtureFiles::write_file( $artifact_path, 'verified-release-archive' );
		$this->artifact_path      = $artifact_path;
		$this->artifact_paths[]   = $artifact_path;
		$artifact                 = new ProspectiveRepositoryReleaseArtifact( $artifact_path, $version, str_repeat( 'a', 40 ), $root, $main_file );
		$artifact->discard_result = $discard_result;
		$artifact->on_handoff     = $on_handoff;
		$this->acquisition        = $artifact;

		return $artifact;
	}

	protected function set_ready_release( string $main_file = 'example.php', string $root = 'example', string $version = '1.2.3' ): ProspectiveRepositoryReleaseArtifact {
		$artifact                                   = $this->create_release_artifact( $main_file, $root, $version );
		ProspectiveRepositoryProvider::$acquisition = $artifact;

		return $artifact;
	}

	/** @param RepositoryProvider|iterable<RepositoryProvider>|null $provider */
	protected function candidate_reader( RepositoryProvider|iterable|null $provider = null ): ProspectiveReleaseCandidateReader {
		$registry = new ProviderRegistry( self::normalize_providers( $provider ) );

		return new ProspectiveReleaseCandidateReader( new PackageRepositoryRequestResolver( $registry ), $registry, $this->prospective_release_bridge( $registry ) );
	}

	/** @param RepositoryProvider|iterable<RepositoryProvider>|null $provider */
	protected function facade(
		?ProspectivePluginRepository $plugins = null,
		?ProspectiveExecutor $executor = null,
		int $user_id = 7,
		?ProspectiveUpdaterLock $updater_lock = null,
		RepositoryProvider|iterable|null $provider = null,
		?RepositorySourceGuard $source_guard = null,
		?ThemeRepository $themes = null,
		?Closure $unresolved_attempt = null,
		?Closure $destination_exists = null,
		bool $attempt_check = true,
		?Closure $connect_facts = null,
		?Closure $update_record = null,
		?string $maintenance_path = null,
		?ActivityStore $activity = null,
		bool $use_default_destination_probe = false,
		?Closure $can_manage = null,
		?ManagedReleaseSourceBridge $release_bridge = null
	): NativeProspectiveReleaseFacade {
		$plugins         ??= $this->plugins;
		$executor        ??= $this->executor;
		$registry          = new ProviderRegistry( self::normalize_providers( $provider ) );
		$executor->plugins = $plugins;

		return new NativeProspectiveReleaseFacade(
			new PackageRepositoryRequestResolver( $registry ),
			$executor,
			$plugins,
			$themes ?? $this->createStub( ThemeRepository::class ),
			$updater_lock ?? $this->lock,
			$registry,
			$can_manage ?? static fn ( string $type ): bool => in_array( $type, array( 'plugin', 'theme' ), true ),
			static fn (): int => $user_id,
			$source_guard ?? $this->source_guard(),
			$attempt_check ? ( $unresolved_attempt ?? static fn (): bool => false ) : null,
			$use_default_destination_probe ? null : ( $destination_exists ?? static fn (): bool => false ),
			$connect_facts,
			$update_record,
			$maintenance_path,
			$activity,
			release_bridge: $release_bridge ?? $this->prospective_release_bridge( $registry )
		);
	}

	protected function prospective_release_bridge( ProviderRegistry $registry ): ManagedReleaseSourceBridge {
		$lookup = static function ( string $runtime_provider ) use ( $registry ): ?ProspectiveRepositoryProvider {
			try {
				$instance = $registry->get( 'github' === $runtime_provider ? 'gh' : $runtime_provider );
			} catch ( Throwable ) {
				return null;
			}
			return $instance instanceof ProspectiveRepositoryProvider ? $instance : null;
		};

		return ( new FakeProtocol13ReleaseBridge(
			inspect_override: static function ( string $provider_code, string $target_type, string $locator, string $release_id, string $tag, string $channel, array $context, mixed $raw ) use ( $lookup ): array {
				$prospective = $lookup( $provider_code );
				if ( null === $prospective ) {
					return is_array( $raw ) && true === ( $raw['ok'] ?? null )
						? self::ok_envelope( 'release_inspected', FakeProtocol13ReleaseBridge::inspection_facts( $context, $raw ), 'complete' )
						: FakeProtocol13ReleaseBridge::failure_envelope( is_array( $raw ) ? $raw : array(), 'complete' );
				}
				try {
					$inspection = $prospective->inspect_fixture( $target_type, new RepositoryReference( $locator, (string) $context['repository_id'], false, null ), $release_id, $tag, $channel );
					return self::ok_envelope( 'release_inspected', FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $inspection ), 'complete' );
				} catch ( ProviderRequestFailed $failure ) {
					throw $failure;
				} catch ( Throwable $failure ) {
					return self::failure_envelope( $failure );
				}
			},
			acquire_override: static function ( string $provider_code, string $target_type, string $locator, string $release_id, string $tag, string $channel, ?string $expected_fingerprint, array $context, mixed $raw ) use ( $lookup ): array {
				$prospective = $lookup( $provider_code );
				if ( null === $prospective ) {
					return FakeProtocol13ReleaseBridge::failure_envelope(
						is_array( $raw ) && true !== ( $raw['ok'] ?? null ) ? $raw : array( 'code' => 'operation_failed' ),
						'complete'
					);
				}
				try {
					$reference = new RepositoryReference( $locator, (string) $context['repository_id'], false, null );
					if ( null === $expected_fingerprint && null !== ProspectiveRepositoryProvider::$one_shot ) {
						$acquired   = $prospective->acquire_one_shot_fixture( $target_type, $reference, $release_id, $tag, $channel );
						$inspection = $acquired->inspection;
						$artifact   = $acquired->artifact;
					} else {
						$inspection = null === $expected_fingerprint
							? $prospective->inspect_fixture( $target_type, $reference, $release_id, $tag, $channel )
							: ProspectiveRepositoryProvider::default_inspection( $release_id, $tag );
						$artifact   = $prospective->acquire_fixture( $target_type, $reference, $release_id, $tag, $expected_fingerprint ?? $inspection->fingerprint, $channel );
					}
					$facts = FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $inspection, $artifact, $artifact instanceof ProspectiveRepositoryReleaseArtifact ? $artifact->path() : null );

					return self::ok_envelope(
						'release_acquired',
						array(
							'inspection' => $facts,
							'artifact'   => self::wrap_custody_artifact( $artifact ),
						),
						'retained'
					);
				} catch ( ProviderRequestFailed $failure ) {
					throw $failure;
				} catch ( Throwable $failure ) {
					return self::failure_envelope( $failure );
				}
			}
		) )->bridge();
	}

	protected function source_guard(): RepositorySourceGuard {
		$this->source_guard_database ??= new ProspectiveSourceGuardDatabase();

		return new RepositorySourceGuard( $this->source_guard_database, $this->createStub( Database::class ) );
	}

	/** @return array<string, string> */
	protected function repository_request( string $branch = 'main', string $credential_id = '', string $expected_repository_id = '', string $provider = 'gh' ): array {
		$request = array(
			'provider'      => $provider,
			'repository'    => 'owner/example',
			'credential_id' => $credential_id,
			'branch'        => $branch,
		);
		if ( '' !== $expected_repository_id ) {
			$request['provider_repository_id'] = $expected_repository_id;
		}

		return $request;
	}

	/** @param ?array<string, mixed> $request */
	protected function inspect_release( ?NativeProspectiveReleaseFacade $facade = null, string $type = 'plugin', ?array $request = null, string $release_id = '42', string $tag = 'v1.2.3', ?string $connect_identifier = null ): ProspectiveReleaseResult {
		return ( $facade ?? $this->facade() )->inspect( $type, $request ?? $this->repository_request(), $release_id, $tag, 'stable', $connect_identifier );
	}

	/**
	 * @param ?array<string, mixed> $request
	 * @param 'stable'|'prerelease' $channel
	 */
	protected function install_release( ?NativeProspectiveReleaseFacade $facade = null, string $type = 'plugin', ?string $identifier = null, DeploymentPolicy $policy = DeploymentPolicy::MANUAL, string $channel = 'stable', ?array $request = null, bool $connect = false, string $release_id = '42', string $fingerprint = self::FINGERPRINT ): ProspectiveReleaseResult {
		return ( $facade ?? $this->facade() )->install( $type, $request ?? $this->repository_request(), $release_id, 'v1.2.3', $fingerprint, $channel, $identifier, $policy, $connect );
	}

	/** @param array<string, mixed>|null $expected_data */
	protected static function assert_refused( ProspectiveReleaseResult $result, string $expected_code, ?array $expected_data = null, string $message = '' ): void {
		self::assertFalse( $result->successful(), $message );
		self::assertSame( $expected_code, $result->code(), $message );
		if ( null !== $expected_data ) {
			self::assertSame( $expected_data, $result->data(), $message );
		}
	}

	protected function assert_no_mutation(): void {
		self::assertSame( 0, $this->executor->install_calls );
		self::assertSame( 0, $this->executor->update_calls );
		self::assertSame( 0, $this->plugins->adoption_calls );
		self::assertSame( array(), Recorder::fired() );
	}

	protected static function conflict_row( string $package = 'other-theme', string $repository_id = '123456789' ): object {
		return (object) array(
			'type'                   => 2,
			'package'                => $package,
			'source'                 => PackageSource::RELEASE_ASSET->value,
			'provider'               => 'gh',
			'provider_repository_id' => $repository_id,
		);
	}

	/**
	 * @param RepositoryProvider|iterable<RepositoryProvider>|null $provider
	 * @return iterable<RepositoryProvider>
	 */
	private static function normalize_providers( RepositoryProvider|iterable|null $provider ): iterable {
		return null === $provider ? array( new ProspectiveRepositoryProvider() ) : ( $provider instanceof RepositoryProvider ? array( $provider ) : $provider );
	}

	/**
	 * @param array<string, mixed> $value
	 * @return array<string, mixed>
	 */
	private static function ok_envelope( string $code, array $value, string $cleanup_status ): array {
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
	private static function failure_envelope( Throwable $failure ): array {
		$cleanup_status = $failure instanceof RepositoryReleaseRejected && 'cleanup_failed' === $failure->primary_reason() ? 'failed' : 'complete';

		return FakeProtocol13ReleaseBridge::failure_envelope( ManagedReleaseSourceBridge::translate_exception_to_envelope( $failure, true ), $cleanup_status );
	}

	private static function wrap_custody_artifact( RepositoryReleaseArtifact $artifact ): object {
		return new class( $artifact ) {
			private ?RepositoryReleaseArtifactCustody $custody = null;
			private bool $handoff_cleanup_failed               = false;

			public function __construct( private readonly RepositoryReleaseArtifact $inner ) {
			}

			/** @param callable(string): mixed $callback */
			public function inspect( callable $callback ): mixed {
				try {
					$this->custody = $this->inner->handoff_to_core();
				} catch ( ReleaseArtifactCleanupFailure $failure ) {
					$this->handoff_cleanup_failed = true;
					throw $failure;
				}
				return $this->custody->inspect( $callback );
			}

			public function discard(): bool {
				if ( null !== $this->custody ) {
					return $this->custody->discard();
				}
				$discarded = $this->inner->discard();
				return $this->handoff_cleanup_failed ? false : $discarded;
			}
		};
	}
}
