<?php
/**
 * Regression tests for semantic ReleaseVersion comparison with two-part installed headers (#1824).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

require_once __DIR__ . '/ManagedReleaseRuntimeWordPressFunctions.php';
require_once __DIR__ . '/RuntimeReleaseStore.php';
require_once __DIR__ . '/RuntimeUpdaterFacade.php';
require_once __DIR__ . '/RuntimeReleaseProvider.php';
require_once __DIR__ . '/../Support/WPError.php';
require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';
require_once __DIR__ . '/../Support/WordPressTestStubs.php';
require_once __DIR__ . '/../Deployment/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/../Portability/WpPusherCoexistenceWordPressFunctions.php';
require_once __DIR__ . '/../Support/PackageInstalledActionRecorder.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\AbstractPackage;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\PackageRepositoryRequestResolver;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticRequest;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseArtifactCustody;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquisition;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\FakeProtocol13ReleaseBridge;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;

final class TwoPartReleaseVersionComparisonTest extends TestCase {
	use \RAN\Tests\Support\CapturesBoosterLog;

	private const FINGERPRINT   = 'v2:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
	private const NATIVE_PLUGIN = 'example/example.php';
	private const NATIVE_EXTRA  = array(
		'plugin' => self::NATIVE_PLUGIN,
		'action' => 'update',
		'type'   => 'plugin',
	);

	/** @var list<string> */
	private array $temp_files = array();

	/** @var array<string, \stdClass> */
	private array $repository_rows = array();

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/src/Contract/ReleaseVersion.php';
		$this->repository_rows                                   = array();
		$GLOBALS['ran_booster_runtime_actions']                  = array();
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_package_mutation_guard_contexts']  = array();
		$this->start_log_capture();
		Recorder::reset();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
		foreach ( $this->temp_files as $path ) {
			if ( file_exists( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove test-only temporary artifact file.
				unlink( $path );
			}
		}
		$this->temp_files = array();
		unset( $GLOBALS['ran_booster_runtime_action'], $GLOBALS['ran_booster_runtime_actions'], $GLOBALS['ran_booster_wp_pusher_active_plugins'] );
		Recorder::reset();
	}

	public function test_new_release_install_adopts_two_part_installed_header(): void {
		$plugins                    = new TwoPartPluginRepository();
		$plugins->installed_version = '1.2';
		$executor                   = new TwoPartPackageExecutor( $plugins );
		$facade                     = $this->prospective_facade( $plugins, $executor, 'v1.2', '1.2.0' );

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2',
			self::FINGERPRINT,
			'stable'
		);

		self::assertTrue( $result->successful() );
		self::assertSame( 'installed', $result->code() );
		self::assertSame( 'example/example.php', $result->data()['identifier'] ?? null );
		self::assertSame( '1.2.0', $result->data()['version'] ?? null );
		self::assertSame( 1, $executor->install_calls );
		self::assertSame( 1, $plugins->adoption_calls );
		self::assertSame( PackageSource::RELEASE_ASSET, $plugins->adopted_package?->get_source() );
		self::assertCount( 1, Recorder::fired() );
		self::assertSame( 'v1.2', Recorder::fired()[0]['release_tag'] ?? null );
	}

	public function test_one_shot_release_install_adopts_two_part_installed_header(): void {
		$plugins                    = new TwoPartPluginRepository();
		$plugins->installed_version = '1.2';
		$executor                   = new TwoPartPackageExecutor( $plugins );
		$facade                     = $this->prospective_facade( $plugins, $executor, 'v1.2', '1.2.0' );

		$result = $facade->install_one_shot(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2',
			'stable'
		);

		self::assertTrue( $result->successful() );
		self::assertSame( 'installed', $result->code() );
		self::assertSame( 1, $executor->install_calls );
		self::assertSame( 1, $plugins->adoption_calls );
		self::assertCount( 1, Recorder::fired() );
		self::assertSame( 'v1.2', Recorder::fired()[0]['release_tag'] ?? null );
	}

	public function test_blueprint_release_apply_adopts_two_part_installed_header(): void {
		$plugins                    = new TwoPartPluginRepository();
		$plugins->installed_version = '1.2';
		$executor                   = new TwoPartPackageExecutor( $plugins );
		$facade                     = $this->prospective_facade( $plugins, $executor, 'v1.2', '1.2.0' );

		$result = $facade->install_for_repository(
			'plugin',
			'gh',
			'owner/example',
			'42',
			'v1.2',
			self::FINGERPRINT,
			'stable',
			null,
			'123456789',
			'example/example.php',
			DeploymentPolicy::DISABLED
		);

		self::assertTrue( $result->successful() );
		self::assertSame( 'installed', $result->code() );
		self::assertSame( 1, $executor->install_calls );
		self::assertSame( 1, $plugins->adoption_calls );
		self::assertSame( DeploymentPolicy::DISABLED, $plugins->adopted_package?->get_deployment_policy() );
		self::assertCount( 1, Recorder::fired() );
		self::assertSame( 'v1.2', Recorder::fired()[0]['release_tag'] ?? null );
	}

	/** @return array<string, array{string, string}> */
	public static function connect_two_part_cases(): array {
		return array(
			'upgrade from two-part 1.0 to two-part 1.2' => array( '1.0', '1.2' ),
			'reinstall same two-part 1.2 header'        => array( '1.2', '1.2' ),
		);
	}

	#[DataProvider( 'connect_two_part_cases' )]
	public function test_connect_installed_copy_adopts_two_part_installed_header(
		string $prior_installed_version,
		string $updated_installed_version
	): void {
		$plugins                    = new TwoPartPluginRepository();
		$plugins->installed         = true;
		$plugins->installed_version = $prior_installed_version;
		$executor                   = new TwoPartPackageExecutor( $plugins, $updated_installed_version );
		$facade                     = $this->prospective_facade(
			$plugins,
			$executor,
			'v1.2',
			'1.2.0',
			connect_facts: static fn (): array => array(
				'update_uri'   => 'https://github.com/owner/example',
				'version'      => $prior_installed_version,
				'working_copy' => false,
			)
		);

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2',
			self::FINGERPRINT,
			'stable',
			'example/example.php',
			DeploymentPolicy::MANUAL,
			true,
			false,
			true
		);

		self::assertTrue( $result->successful() );
		self::assertSame( 'connected', $result->code() );
		self::assertSame( 'example/example.php', $result->data()['identifier'] ?? null );
		self::assertSame( '1.2.0', $result->data()['version'] ?? null );
		self::assertSame( 1, $executor->update_calls );
		self::assertSame( 1, $plugins->adoption_calls );
		self::assertCount( 1, Recorder::fired() );
		self::assertSame( 'v1.2', Recorder::fired()[0]['release_tag'] ?? null );
	}

	/** @return array<string, array{string, string}> */
	public static function fail_closed_version_mismatch_cases(): array {
		return array(
			'different patch version'      => array( '1.2.0', '1.2.1' ),
			'different minor version'      => array( '1.2.0', '1.3' ),
			'prerelease instead of stable' => array( '1.2.0', '1.2.0-beta.1' ),
			'empty installed header'       => array( '1.2.0', '' ),
			'invalid installed header'     => array( '1.2.0', 'invalid' ),
			'tag-prefixed header'          => array( '1.2.0', 'v1.2' ),
			'whitespace-padded header'     => array( '1.2.0', ' 1.2 ' ),
			'identical invalid versions'   => array( 'invalid', 'invalid' ),
		);
	}

	#[DataProvider( 'fail_closed_version_mismatch_cases' )]
	public function test_new_install_and_blueprint_apply_fail_closed_on_mismatched_or_invalid_headers(
		string $release_version,
		string $installed_version
	): void {
		$plugins                    = new TwoPartPluginRepository();
		$plugins->installed_version = $installed_version;
		$executor                   = new TwoPartPackageExecutor( $plugins );
		$facade                     = $this->prospective_facade( $plugins, $executor, 'v1.2', $release_version );

		$install = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2',
			self::FINGERPRINT,
			'stable'
		);

		self::assertFalse( $install->successful() );
		self::assertSame( 'installed_but_unmanaged', $install->code() );
		self::assertSame( $installed_version, $install->data()['version'] ?? null );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertSame( array(), Recorder::fired() );

		$blueprint_plugins                    = new TwoPartPluginRepository();
		$blueprint_plugins->installed_version = $installed_version;
		$blueprint_executor                   = new TwoPartPackageExecutor( $blueprint_plugins );
		$blueprint_facade                     = $this->prospective_facade( $blueprint_plugins, $blueprint_executor, 'v1.2', $release_version );

		$blueprint = $blueprint_facade->install_for_repository(
			'plugin',
			'gh',
			'owner/example',
			'42',
			'v1.2',
			self::FINGERPRINT,
			'stable',
			null,
			'123456789',
			'example/example.php',
			DeploymentPolicy::DISABLED
		);

		self::assertFalse( $blueprint->successful() );
		self::assertSame( 'installed_but_unmanaged', $blueprint->code() );
		self::assertSame( $installed_version, $blueprint->data()['version'] ?? null );
		self::assertSame( 0, $blueprint_plugins->adoption_calls );
		self::assertSame( array(), Recorder::fired() );
	}

	#[DataProvider( 'fail_closed_version_mismatch_cases' )]
	public function test_connect_installed_copy_fails_closed_on_mismatched_or_invalid_headers(
		string $release_version,
		string $installed_version
	): void {
		$plugins                    = new TwoPartPluginRepository();
		$plugins->installed         = true;
		$plugins->installed_version = '1.0';
		$executor                   = new TwoPartPackageExecutor( $plugins, $installed_version );
		$facade                     = $this->prospective_facade(
			$plugins,
			$executor,
			'v1.2',
			$release_version,
			connect_facts: static fn (): array => array(
				'update_uri'   => 'https://github.com/owner/example',
				'version'      => '1.0',
				'working_copy' => false,
			)
		);

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2',
			self::FINGERPRINT,
			'stable',
			'example/example.php',
			DeploymentPolicy::MANUAL,
			true,
			true,
			true
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installed_but_unmanaged', $result->code() );
		self::assertSame( $installed_version, $result->data()['version'] ?? null );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertSame( array(), Recorder::fired() );
	}

	/** @return array<string, array{string, string, string}> */
	public static function registrar_matching_release_tag_cases(): array {
		return array(
			'normalized offer 1.2.0 matches two-part installed header 1.2' => array( '1.2.0', 'v1.2', '1.2' ),
			'two-part offer 1.2 matches normalized installed header 1.2.0' => array( '1.2', 'v1.2', '1.2.0' ),
		);
	}

	#[DataProvider( 'registrar_matching_release_tag_cases' )]
	public function test_registrar_announces_release_tag_for_semantically_equal_two_part_headers(
		string $offer_header_version,
		string $release_tag,
		string $installed_header_version
	): void {
		$installed              = new \ArrayObject( array( 'version' => '1.0' ) );
		[ $registrar, $facade ] = $this->native_plugin_registrar( $installed );
		$upgrader               = new \stdClass();
		$facade->replace_diagnostics(
			array(
				'candidate_validation' => array(
					'code'                   => 'release_identity_verified',
					'release_tag'            => $release_tag,
					'release_version'        => '1.2.0',
					'package_header_version' => $offer_header_version,
				),
			)
		);

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner                = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$installed['version'] = $installed_header_version;
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );

		self::assertCount( 1, Recorder::fired() );
		self::assertSame( $installed_header_version, Recorder::fired()[0]['version'] ?? null );
		self::assertSame( '1.0', Recorder::fired()[0]['previous_version'] ?? null );
		self::assertSame( $release_tag, Recorder::fired()[0]['release_tag'] ?? null );
	}

	/** @return array<string, array{string, string, ?string}> */
	public static function registrar_mismatched_release_tag_cases(): array {
		return array(
			'different patch version'  => array( '1.2.0', '1.2.1', '1.2.1' ),
			'different minor version'  => array( '1.2.0', '1.3', '1.3' ),
			'invalid installed header' => array( '1.2.0', 'invalid', 'invalid' ),
			'empty installed header'   => array( '1.2.0', '', null ),
			'tag-prefixed header'      => array( '1.2.0', 'v1.2', 'v1.2' ),
		);
	}

	#[DataProvider( 'registrar_mismatched_release_tag_cases' )]
	public function test_registrar_omits_release_tag_for_mismatched_or_invalid_installed_headers(
		string $offer_header_version,
		string $installed_header_version,
		?string $expected_announced_version
	): void {
		$installed              = new \ArrayObject( array( 'version' => '1.0' ) );
		[ $registrar, $facade ] = $this->native_plugin_registrar( $installed );
		$upgrader               = new \stdClass();
		$facade->replace_diagnostics(
			array(
				'candidate_validation' => array(
					'code'                   => 'release_identity_verified',
					'release_tag'            => 'v1.2',
					'release_version'        => '1.2.0',
					'package_header_version' => $offer_header_version,
				),
			)
		);

		self::assertFalse( $registrar->authorize_native_download( false, 'package.zip', $upgrader, self::NATIVE_EXTRA ) );
		self::assertFalse( $registrar->fence_native_mutation( false, self::NATIVE_EXTRA ) );
		$owner                = $registrar->begin_provider_native_mutation( 'plugin', self::NATIVE_PLUGIN );
		$installed['version'] = $installed_header_version;
		$registrar->complete_provider_native_mutation( $owner, 'plugin', self::NATIVE_PLUGIN, 'verified_success' );

		self::assertCount( 1, Recorder::fired() );
		self::assertSame( $expected_announced_version, Recorder::fired()[0]['version'] ?? null );
		self::assertArrayHasKey( 'release_tag', Recorder::fired()[0] );
		self::assertNull( Recorder::fired()[0]['release_tag'] );
	}

	/** @return array<string, string> */
	private function repository_request(): array {
		return array(
			'provider'               => 'gh',
			'repository'             => 'owner/example',
			'provider_repository_id' => '123456789',
		);
	}

	/**
	 * @param (\Closure(string, string, bool): (array{update_uri: string, version: ?string, working_copy: bool}|null))|null $connect_facts
	 */
	private function prospective_facade(
		TwoPartPluginRepository $plugins,
		TwoPartPackageExecutor $executor,
		string $tag,
		string $release_version,
		?\Closure $connect_facts = null
	): NativeProspectiveReleaseFacade {
		$artifact_path = tempnam( sys_get_temp_dir(), 'ran-booster-two-part-' );
		if ( false === $artifact_path ) {
			throw new RuntimeException( 'The test release artifact could not be created.' );
		}
		$this->temp_files[] = $artifact_path;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only temporary artifact.
		file_put_contents( $artifact_path, 'verified-release-archive' );

		$provider = new TwoPartReleaseProvider(
			$artifact_path,
			$tag,
			$release_version,
			self::FINGERPRINT
		);
		$registry = new ProviderRegistry( array( $provider ) );
		$bridge   = ( new FakeProtocol13ReleaseBridge(
			inspect_override: static function (
				string $provider_code,
				string $target_type,
				string $locator,
				string $release_id,
				string $tag_name,
				string $channel,
				array $context
			) use ( $provider ): array {
				unset( $provider_code );
				$inspection = $provider->inspect_fixture( $target_type, new RepositoryReference( $locator, (string) $context['repository_id'], false, null ), $release_id, $tag_name, $channel );

				return array(
					'ok'             => true,
					'code'           => 'release_inspected',
					'value'          => FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $inspection ),
					'retry_after'    => null,
					'cleanup_status' => 'complete',
					'rejections'     => null,
					'fault'          => null,
				);
			},
			acquire_override: static function (
				string $provider_code,
				string $target_type,
				string $locator,
				string $release_id,
				string $tag_name,
				string $channel,
				?string $expected_fingerprint,
				array $context
			) use (
				$provider,
				$artifact_path
			): array {
				unset( $provider_code, $expected_fingerprint );
				$reference  = new RepositoryReference( $locator, (string) $context['repository_id'], false, null );
				$inspection = $provider->inspect_fixture( $target_type, $reference, $release_id, $tag_name, $channel );
				$artifact   = $provider->acquire_fixture();

				return array(
					'ok'             => true,
					'code'           => 'release_acquired',
					'value'          => array(
						'inspection' => FakeProtocol13ReleaseBridge::inspection_to_facts( $context, $inspection, $artifact, $artifact_path ),
						'artifact'   => FakeProtocol13ReleaseBridge::wrap_artifact( $artifact ),
					),
					'retry_after'    => null,
					'cleanup_status' => 'retained',
					'rejections'     => null,
					'fault'          => null,
				);
			}
		) )->bridge();

		return new NativeProspectiveReleaseFacade(
			new PackageRepositoryRequestResolver( $registry ),
			$executor,
			$plugins,
			new TwoPartThemeRepository(),
			new TwoPartUpdaterLock(),
			$registry,
			static fn ( string $type ): bool => in_array( $type, array( 'plugin', 'theme' ), true ),
			static fn (): int => 7,
			$this->source_guard(),
			static fn (): bool => false,
			static fn (): bool => false,
			$connect_facts,
			static fn (): bool => false,
			release_bridge: $bridge
		);
	}

	/**
	 * @param \ArrayObject<string, string> $installed
	 * @return array{ManagedReleaseTargetRegistrar, RuntimeUpdaterFacade}
	 */
	private function native_plugin_registrar( \ArrayObject $installed ): array {
		$package = $this->createStub( AbstractPackage::class );
		$package->method( 'get_adoption_token' )->willReturn( 'gh:123456789:11111111-1111-4111-8111-111111111111' );
		$package->method( 'get_identifier' )->willReturn( self::NATIVE_PLUGIN );
		$package->method( 'get_slug' )->willReturn( 'example' );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::MANUAL );
		$package->method( 'get_source' )->willReturn( PackageSource::RELEASE_ASSET );
		$package->method( 'get_source_revision' )->willReturn( 1 );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_repository' )->willReturn(
			new ManagedRepository( 'gh', 'owner/example', '123456789', 'main', false, '' )
		);
		$package->method( 'get_provider_repository_id' )->willReturn( '123456789' );
		$package->method( 'get_credential_id' )->willReturn( '' );
		$package->method( 'get_private' )->willReturn( false );
		$package->method( 'get_version' )->willReturn( '1.0' );
		$package->method( 'get_subdirectory' )->willReturn( null );

		$this->repository_rows[ "plugin\0" . self::NATIVE_PLUGIN ] = (object) array(
			'type'                   => '1',
			'package'                => self::NATIVE_PLUGIN,
			'source'                 => PackageSource::RELEASE_ASSET->value,
			'provider'               => 'gh',
			'provider_repository_id' => '123456789',
		);

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( self::NATIVE_PLUGIN => $package ) );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$plugins->method( 'installed_plugin_from_file' )->willReturnCallback(
			static fn ( string $file ): Plugin => Plugin::from_wp_array(
				$file,
				array(
					'Name'        => 'Example',
					'PluginURI'   => '',
					'Version'     => $installed['version'] ?? '',
					'Description' => '',
					'Author'      => '',
					'AuthorURI'   => '',
					'TextDomain'  => '',
					'DomainPath'  => '',
					'Network'     => false,
					'Title'       => 'Example',
					'AuthorName'  => '',
				)
			)
		);

		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$facade   = new RuntimeUpdaterFacade();
		$provider = new RuntimeReleaseProvider(
			target_factory: static function ( mixed ...$options ) use ( $facade ): RepositoryReleaseNativeTarget {
				unset( $options );

				return $facade;
			}
		);
		$registry = new ProviderRegistry( array( $provider ) );
		$registry->seal();
		$store     = new RuntimeReleaseStore(
			array(
				"plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ),
			)
		);
		$registrar = new ManagedReleaseTargetRegistrar(
			$plugins,
			$themes,
			$store,
			new TwoPartUpdaterLock(),
			$registry,
			source_guard: $this->source_guard(),
			release_bridge: RuntimeReleaseProvider::bridge( $registry )
		);
		$registrar->register();

		return array( $registrar, $facade );
	}

	private function source_guard(): RepositorySourceGuard {
		$database = new class( fn (): array => $this->repository_rows ) {
			public string $last_error = '';

			/** @param \Closure(): array<string, \stdClass> $rows */
			public function __construct( private \Closure $rows ) {
			}

			/** @return array<array-key, mixed> */
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed -- Fixture retains wpdb::prepare signature.
			public function prepare( string $query, mixed ...$arguments ): array {
				return $arguments;
			}

			/**
			 * @param array<array-key, mixed> $arguments
			 * @return list<object>
			 */
			public function get_results( array $arguments ): array {
				return array_values(
					array_filter(
						( $this->rows )(),
						static fn ( \stdClass $row ): bool => ( $arguments[1] ?? null ) === $row->provider
							&& ( $arguments[2] ?? null ) === $row->provider_repository_id
					)
				);
			}
		};

		return new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside its test class.
final class TwoPartReleaseProvider implements RepositoryProvider, RepositoryReleaseSupport {
	public function __construct(
		private string $artifact_path,
		private string $tag,
		private string $release_version,
		private string $fingerprint
	) {
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata(
			ProviderCode::parse( 'gh' ),
			'GitHub two-part fixture',
			'https://github.com/',
			'Owner'
		);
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
		return new RepositoryDescriptor(
			ProviderCode::parse( 'gh' ),
			$request->locator,
			'example',
			'123456789',
			false,
			'main',
			null
		);
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		unset( $request );

		throw new RuntimeException( 'Branch archive preparation is outside this test.' );
	}

	public function expected_update_uri( RepositoryReference $repository ): string {
		return 'https://github.com/' . $repository->locator;
	}

	public function release_details_url( RepositoryReference $repository, string $tag ): string {
		return $this->expected_update_uri( $repository ) . '/releases/tag/' . rawurlencode( $tag );
	}

	public function list_releases( RepositoryReference $repository, array $conditional = array(), bool $asset_binding = false ): array {
		unset( $conditional, $asset_binding );

		return array(
			'candidates' => array(
				array(
					'release_identity'      => '42',
					'tag'                   => $this->tag,
					'version'               => $this->release_version,
					'draft'                 => false,
					'prerelease'            => false,
					'publication_immutable' => true,
					'provenance_verified'   => true,
					'published_at'          => '2026-08-17T12:00:00Z',
					'details_url'           => $this->release_details_url( $repository, $this->tag ),
					'expected_asset_names'  => array( 'example.zip' ),
				),
			),
		);
	}

	public function resolve_release( RepositoryReference $repository, string $provider_release_id, ?string $expected_tag = null ): array {
		$tag = $expected_tag ?? $this->tag;

		return array(
			'repository_identity' => (string) ( $repository->provider_repository_id ?? '123456789' ),
			'release_identity'    => $provider_release_id,
			'tag'                 => $tag,
			'draft'               => false,
			'prerelease'          => false,
			'details_url'         => $this->release_details_url( $repository, $tag ),
			'commit_identity'     => str_repeat( 'a', 40 ),
			'artifact_filename'   => 'example.zip',
			'artifact_identity'   => '101',
			'artifact_size'       => 1024,
			'artifact_sha256'     => str_repeat( 'b', 64 ),
			'assurance_facts'     => array(
				'exact_artifact_identity'       => true,
				'exact_commit_identity'         => true,
				'exact_reacquisition_supported' => true,
				'exact_release_identity'        => true,
				'provenance_verified'           => true,
				'publication_immutable'         => true,
				'repository_identity_stable'    => true,
				'trusted_digest_source'         => true,
			),
			'download'            => array(
				'url'             => 'https://github.com/owner/example/releases/download/' . rawurlencode( $tag ) . '/example.zip',
				'allowed_origins' => array( 'https://github.com' ),
			),
		);
	}

	public function inspect_fixture(
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $channel
	): RepositoryReleaseInspection {
		unset( $package_type, $repository, $channel );

		return new RepositoryReleaseInspection(
			$provider_release_id,
			$tag,
			$this->release_version,
			str_repeat( 'a', 40 ),
			'example',
			'example.php',
			$this->fingerprint
		);
	}

	public function acquire_fixture(): RepositoryReleaseArtifact {
		return new TwoPartReleaseArtifact( $this->artifact_path, $this->release_version );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside its test class.
final class TwoPartReleaseArtifact implements RepositoryReleaseArtifact {
	private bool $handed_off = false;
	private bool $discarded  = false;

	public function __construct(
		private string $path,
		private string $release_version
	) {
	}

	public function discard(): bool {
		if ( $this->handed_off || $this->discarded ) {
			return true;
		}
		if ( file_exists( $this->path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only temporary artifact cleanup.
			$this->discarded = unlink( $this->path );
		} else {
			$this->discarded = true;
		}

		return $this->discarded;
	}

	public function handoff_to_core(): RepositoryReleaseArtifactCustody {
		$custody          = \RAN\Tests\Support\TestReleaseArtifactCustody::from_path( $this->path, str_repeat( 'a', 40 ), $this->release_version );
		$this->handed_off = true;

		return $custody;
	}

	public function version(): string {
		return $this->release_version;
	}

	public function provider_commit_id(): string {
		return str_repeat( 'a', 40 );
	}

	public function package_root(): string {
		return 'example';
	}

	public function main_file(): string {
		return 'example.php';
	}

	public function identifier( string $package_type ): string {
		return 'theme' === $package_type ? 'example' : 'example/example.php';
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside its test class.
final class TwoPartPackageExecutor extends WordPressCorePackageExecutor {
	public int $install_calls = 0;
	public int $update_calls  = 0;

	public function __construct(
		private TwoPartPluginRepository $plugins,
		private ?string $updated_version = null
	) {
		parent::__construct();
	}

	public function preflight( \RAN\WPBranchUpdater\V1\Runtime\BranchTarget $target, PreparedPackageArtifact $artifact ): void {
		unset( $target, $artifact );
	}

	public function install_plugin(
		PreparedPackageArtifact $artifact,
		string $package_slug,
		?string $subdirectory
	): CorePackageExecutionResult {
		unset( $artifact, $package_slug, $subdirectory );
		++$this->install_calls;
		$this->plugins->installed = true;

		return CorePackageExecutionResult::succeeded();
	}

	public function install_theme(
		PreparedPackageArtifact $artifact,
		string $package_slug,
		?string $subdirectory
	): CorePackageExecutionResult {
		return $this->install_plugin( $artifact, $package_slug, $subdirectory );
	}

	public function update_plugin(
		PreparedPackageArtifact $artifact,
		string $package_slug,
		?string $subdirectory,
		string $plugin_file
	): CorePackageExecutionResult {
		unset( $artifact, $package_slug, $subdirectory, $plugin_file );
		++$this->update_calls;
		if ( null !== $this->updated_version ) {
			$this->plugins->installed_version = $this->updated_version;
		}

		return CorePackageExecutionResult::succeeded();
	}

	public function update_theme(
		PreparedPackageArtifact $artifact,
		string $package_slug,
		?string $subdirectory,
		string $stylesheet
	): CorePackageExecutionResult {
		return $this->update_plugin( $artifact, $package_slug, $subdirectory, $stylesheet );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside its test class.
final class TwoPartPluginRepository extends PluginRepository {
	public int $adoption_calls       = 0;
	public ?Plugin $adopted_package  = null;
	public bool $installed           = false;
	public string $installed_version = '1.2';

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
		return new TwoPartInstalledPlugin( $file, $this->installed_version );
	}

	public function adopt_release(
		Plugin $plugin,
		ManagedReleaseConfiguration $configuration,
		int $user_id
	): PackageMutationResult {
		unset( $configuration, $user_id );
		++$this->adoption_calls;
		$this->adopted_package = $plugin;

		return PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside its test class.
final class TwoPartThemeRepository extends ThemeRepository {
	public function __construct() {
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside its test class.
final class TwoPartInstalledPlugin extends Plugin {
	public function __construct( string $file = '', string $version = '' ) {
		$this->file    = $file;
		$this->name    = 'Example';
		$this->version = $version;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Test collaborator stays beside its test class.
final class TwoPartUpdaterLock extends WordPressUpdaterLock {
	private ?string $active_token = null;

	public function current_token(): ?string {
		return $this->active_token;
	}

	public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
		unset( $owner_operation );
		$this->active_token = '1700000004';

		return '1700000004';
	}

	public function release( string $token ): bool {
		if ( $this->active_token === $token ) {
			$this->active_token = null;
		}

		return true;
	}
}
