<?php
/**
 * Unit tests for NativeProspectiveReleaseFacade and ProspectiveReleaseCandidateReader.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn;

	require_once __DIR__ . '/../Support/WPError.php';
	require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';
	require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
	require_once __DIR__ . '/../Deployment/PackageMutationGuardWordPressFunctions.php';
	require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
	require_once __DIR__ . '/../Portability/WpPusherCoexistenceWordPressFunctions.php';
	require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
	require_once __DIR__ . '/../Settings/GeneralPreferenceStoreWordPressFunctions.php';
	require_once __DIR__ . '/../fixtures/ran-booster-release-capability-provider/src/Providers.php';
	require_once __DIR__ . '/../Support/PackageInstalledActionRecorder.php';
	require_once __DIR__ . '/../Activity/ActivityConnection.php';
	require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';

	use PHPUnit\Framework\Attributes\DataProvider;
	use PHPUnit\Framework\Attributes\PreserveGlobalState;
	use PHPUnit\Framework\Attributes\RunInSeparateProcess;
	use PHPUnit\Framework\TestCase;
	use RAN\Activity\ActivityStore;
	use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
	use RAN\AddOn\ReleaseTracking\ProspectiveReleaseFacade;
	use RAN\Admin\PackageRepositoryRequestResolver;
	use RAN\Deployment\DeploymentPolicy;
	use RAN\Deployment\PreparedArtifact;
use RAN\Deployment\ReleaseArtifactCleanupFailure;
	use RAN\PackageSource;
	use RAN\Plugin;
	use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
	use RAN\RepositoryProvider\ArchiveRequest;
	use RAN\RepositoryProvider\PreparedArchive;
	use RAN\RepositoryProvider\ProviderCode;
	use RAN\RepositoryProvider\ProviderDiagnosticRequest;
	use RAN\RepositoryProvider\ProviderDiagnostics;
	use RAN\RepositoryProvider\ProviderFailure;
	use RAN\RepositoryProvider\ProviderRequestFailed;
	use RAN\RepositoryProvider\ProviderMetadata;
	use RAN\RepositoryProvider\ProviderRegistry;
	use RAN\RepositoryProvider\RepositoryDescriptor;
	use RAN\RepositoryProvider\RepositoryLookupRequest;
	use RAN\RepositoryProvider\RepositoryProvider;
	use RAN\RepositoryProvider\RepositoryReference;
	use RAN\RepositoryProvider\RepositoryReleaseAcquirer;
	use RAN\RepositoryProvider\RepositoryReleaseAcquisitionRejected;
	use RAN\RepositoryProvider\RepositoryReleaseArtifact;
	use RAN\RepositoryProvider\RepositoryReleaseCandidate;
	use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
	use RAN\RepositoryProvider\RepositoryReleaseCandidateListing;
	use RAN\RepositoryProvider\RepositoryReleaseInspection;
	use RAN\RepositoryProvider\RepositoryReleaseInspectionRejected;
	use RAN\RepositoryProvider\RepositoryReleaseInspector;
	use RAN\RepositoryProvider\RepositoryReleaseMetadata;
	use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
	use RAN\RepositoryProvider\RepositoryReleaseNativeTargets;
	use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;
	use RAN\RepositoryProvider\RepositoryReleaseReadUnavailable;
	use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
	use RAN\Storage\ThemeRepository;
	use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
	use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionResult;
	use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionFailure;
	use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
	use RAN\WordPress\ManagedReleaseConfiguration;
	use RAN\WordPress\WordPressUpdaterLock;
	use RAN_Booster_ReleaseCapabilityFixture\PartialProvider as ReleaseFixturePartialProvider;
	use RAN_Booster_ReleaseCapabilityFixture\ReleaseProvider as ReleaseFixtureCompleteProvider;
	use RAN_Booster_ReleaseCapabilityFixture\ZeroProvider as ReleaseFixtureZeroProvider;
	use RuntimeException;
	use Throwable;


final class NativeProspectiveReleaseFacadeTest extends TestCase {
	use \RAN\Tests\Support\CapturesBoosterLog;


	private const FINGERPRINT = 'v2:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	private ?string $artifact_path                                 = null;
	private ?ProspectiveRepositoryReleaseArtifact $acquisition     = null;
	private ?ProspectiveSourceGuardDatabase $source_guard_database = null;

	public function test_prospective_facade_api_version_tracks_the_opaque_release_id_contract(): void {
		self::assertSame( 11, ProspectiveReleaseFacade::API_VERSION );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		ProspectiveRepositoryProvider::$resolve_calls     = 0;
		ProspectiveRepositoryProvider::$listing_calls     = 0;
		ProspectiveRepositoryProvider::$inspection_calls  = 0;
		ProspectiveRepositoryProvider::$acquisition_calls = 0;
		ProspectiveRepositoryProvider::$metadata_calls    = 0;
		ProspectiveRepositoryProvider::$on_inspect        = null;
		ProspectiveRepositoryProvider::$inspect_by_type   = null;
		ProspectiveRepositoryProvider::$inspection_input  = array();
		ProspectiveRepositoryProvider::$acquisition_input = array();
		ProspectiveRepositoryProvider::$acquisition       = null;
		$this->source_guard_database                      = null;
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
		ProspectiveRepositoryProvider::$acquisition = null;
		if ( null !== $this->artifact_path && file_exists( $this->artifact_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only temporary artifact cleanup.
			unlink( $this->artifact_path );
		}
		$this->artifact_path = null;
		$this->acquisition   = null;
		unset( $GLOBALS['ran_booster_prospective_options'] );
		unset( $GLOBALS['ran_booster_wp_pusher_active_plugins'] );
		Recorder::reset();
	}

	public function test_installed_fixture_hands_the_exact_artifact_to_core_once(): void {
		$this->set_ready_release();
		$path    = (string) $this->artifact_path;
		$release = new \RAN_Booster_ReleaseCapabilityFixture\FixtureReleaseArtifact( $path, 'example', 'example.php' );

		$artifact = $release->handoff_to_core();
		self::assertSame( $path, $artifact->get_path() );
		self::assertSame( '2.0.0', $artifact->get_expected_version() );
		self::assertSame(
			hash( 'sha256', 'verified-release-archive' ),
			$artifact->inspect(
				static function ( string $owned_path ): string {
					$digest = hash_file( 'sha256', $owned_path );
					self::assertIsString( $digest );
					return $digest;
				}
			)
		);
		self::assertTrue( $release->discard() );
		self::assertFileExists( $path );
		$artifact->cleanup();
		self::assertFileDoesNotExist( $path );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'The fixture artifact was already handed off.' );
		$release->handoff_to_core();
	}

	public function test_the_prospective_install_records_the_repository_default_branch_by_name(): void {
		$facade     = ( new \ReflectionClass( NativeProspectiveReleaseFacade::class ) )->newInstanceWithoutConstructor();
		$repository = ( new \ReflectionMethod( NativeProspectiveReleaseFacade::class, 'managed_repository' ) )->invoke(
			$facade,
			new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/example', 'example', 'repo-42', false, 'develop', null )
		);

		self::assertSame( 'develop', $repository->branch );
	}

	public function test_supported_provider_codes_are_bounded_and_local(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$facade   = $this->facade( $plugins, $executor );

		self::assertSame( array( 'gh' ), $facade->supported_provider_codes( 'plugin' ) );
		self::assertSame( array( 'gh' ), $facade->supported_provider_codes( 'theme' ) );
		self::assertSame( array(), $facade->supported_provider_codes( 'invalid' ) );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_supported_provider_codes_derive_from_every_complete_provider_in_stable_order(): void {
		$facade = $this->facade(
			new ProspectivePluginRepository(),
			new ProspectiveExecutor(),
			provider: array(
				new ProspectiveRepositoryProvider( 'zeta' ),
				new ProspectiveListingOnlyProvider( 'middle' ),
				new ProspectiveRepositoryProvider( 'alpha' ),
			)
		);

		self::assertSame( array( 'alpha', 'zeta' ), $facade->supported_provider_codes( 'plugin' ) );
	}

	public function test_complete_product_placement_requires_all_five_release_facets_on_one_provider(): void {
		$listing     = new ProspectiveListingOnlyProvider( 'listing' );
		$inspection  = new ProspectiveProviderWithoutAcquisition();
		$acquisition = new ProspectiveAcquisitionOnlyProvider( 'acquisition' );
		$partial     = new ReleaseFixturePartialProvider();
		$zero        = new ReleaseFixtureZeroProvider();
		$complete    = new ReleaseFixtureCompleteProvider();
		$facade      = $this->facade(
			new ProspectivePluginRepository(),
			new ProspectiveExecutor(),
			provider: array( $listing, $inspection, $acquisition, $partial, $zero, $complete )
		);
		$registry    = new ProviderRegistry( array( $listing, $inspection, $acquisition, $partial, $zero, $complete ) );

		self::assertSame( array( 'p2-release' ), $facade->supported_provider_codes( 'plugin' ) );
		self::assertSame( $listing, $registry->require_capability( 'listing', RepositoryReleaseCandidateListing::class ) );
		self::assertSame( $inspection, $registry->require_capability( 'gh', RepositoryReleaseInspector::class ) );
		self::assertSame( $inspection, $registry->require_capability( 'gh', RepositoryReleaseMetadata::class ) );
		self::assertSame( $acquisition, $registry->require_capability( 'acquisition', RepositoryReleaseAcquirer::class ) );
		self::assertSame( $partial, $registry->require_capability( 'p2-partial', RepositoryReleaseCandidateListing::class ) );
		self::assertSame( $partial, $registry->require_capability( 'p2-partial', RepositoryReleaseMetadata::class ) );
		self::assertSame( $partial, $registry->require_capability( 'p2-partial', RepositoryReleaseNativeTargets::class ) );
		foreach ( array( RepositoryReleaseCandidateListing::class, RepositoryReleaseInspector::class, RepositoryReleaseAcquirer::class, RepositoryReleaseMetadata::class, RepositoryReleaseNativeTargets::class ) as $capability ) {
			self::assertFalse( ( new \ReflectionClass( $zero ) )->implementsInterface( $capability ) );
			self::assertSame( $complete, $registry->require_capability( 'p2-release', $capability ) );
		}
	}

	public function test_retired_discover_operation_has_no_nonce_scope(): void {
		$facade = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor() );

		$this->expectException( \InvalidArgumentException::class );
		$facade->nonce_action( 'discover', 'plugin' );
	}

	public function test_existing_release_owner_stops_prospective_acquisition_before_filesystem_mutation(): void {
		$database = new class() {
			public string $last_error = '';

			public function prepare( string $query, mixed ...$arguments ): string {
				unset( $arguments );

				return $query;
			}

			/** @return list<object> */
			public function get_results( string $query ): array {
				unset( $query );

				return array(
					(object) array(
						'type'                   => 2,
						'package'                => 'existing-theme',
						'source'                 => PackageSource::RELEASE_ASSET->value,
						'provider'               => 'gh',
						'provider_repository_id' => '123456789',
					),
				);
			}
		};
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$facade   = $this->facade(
			$plugins,
			$executor,
			source_guard: new RepositorySourceGuard( $database, $this->createStub( Database::class ) )
		);

		$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );

		self::assertSame( 'release_repository_conflict', $result->code() );
		self::assertSame( 0, ProspectiveRepositoryProvider::$acquisition_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_unavailable_repository_relationship_stops_prospective_acquisition_before_filesystem_mutation(): void {
		$database = new class() {
			public string $last_error = 'read failed';

			public function prepare( string $query, mixed ...$arguments ): string {
				unset( $arguments );

				return $query;
			}

			/** @return list<object> */
			public function get_results( string $query ): array {
				unset( $query );

				return array();
			}
		};
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$facade   = $this->facade(
			$plugins,
			$executor,
			source_guard: new RepositorySourceGuard( $database, $this->createStub( Database::class ) )
		);

		$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );

		self::assertSame( 'release_unavailable', $result->code() );
		self::assertSame( 0, ProspectiveRepositoryProvider::$acquisition_calls );
		self::assertSame( 0, $executor->install_calls );
	}

	public function test_unsupported_provider_fails_before_repository_resolution_or_preflight(): void {
		$plugins    = new ProspectivePluginRepository();
		$executor   = new ProspectiveExecutor();
		$facade     = $this->facade( $plugins, $executor );
		$repository = $this->repository_request();

		$repository['provider'] = 'bb';

		$results = array(
			$facade->list_candidates( 'plugin', $repository, 'stable', 'valid-nonce' ),
			$facade->inspect( 'plugin', $repository, '42', 'v1.2.3', 'stable', 'valid-nonce' ),
			$facade->install(
				'plugin',
				$repository,
				'42',
				'v1.2.3',
				self::FINGERPRINT,
				'stable',
				'valid-nonce'
			),
		);

		foreach ( $results as $result ) {
			self::assertFalse( $result->successful() );
			self::assertSame( 'unsupported_provider', $result->code() );
			self::assertSame( array(), $result->data() );
		}
		self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_opaque_repository_identity_expectation_reaches_prospective_candidate_listing_unchanged(): void {
		$provider   = new ProspectiveRepositoryProvider(
			candidate_list: new RepositoryReleaseCandidateList(
				array( new RepositoryReleaseCandidate( '42', 'v1.2.3', '1.2.3', false, '2026-08-17T12:00:00Z', array( 'example-1.2.3.zip' ) ) )
			),
			repository_id: "opaque\\id'42"
		);
		$facade     = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: $provider );
		$repository = array_merge( $this->repository_request(), array( 'provider_repository_id' => "opaque\\\\id\\'42" ) );

		$browser = $facade->list_candidates( 'plugin', $repository, 'stable', 'valid-nonce' );
		$typed   = $facade->list_candidates_for_repository( 'plugin', 'gh', 'owner/example', 'stable', null, "opaque\\id'42" );

		self::assertTrue( $browser->successful() );
		self::assertTrue( $typed->successful() );
		self::assertSame( 2, ProspectiveRepositoryProvider::$listing_calls );
	}

	public function test_reassigned_opaque_repository_locator_refuses_each_prospective_stage_before_release_activity(): void {
		$plugins    = new ProspectivePluginRepository();
		$executor   = new ProspectiveExecutor();
		$facade     = $this->facade( $plugins, $executor, provider: new ProspectiveRepositoryProvider( repository_id: "opaqueid'42" ) );
		$repository = array_merge( $this->repository_request(), array( 'provider_repository_id' => "opaque\\\\id\\'42" ) );

		$listing      = $facade->list_candidates( 'plugin', $repository, 'stable', 'valid-nonce' );
		$inspection   = $facade->inspect( 'plugin', $repository, '42', 'v1.2.3', 'stable', 'valid-nonce' );
		$installation = $facade->install( 'plugin', $repository, '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );

		self::assertSame( 'unable_to_check', $listing->code() );
		self::assertSame( 'unable_to_check', $inspection->code() );
		self::assertSame( 'install_failed', $installation->code() );
		self::assertSame( 'unable_to_check', $facade->list_candidates_for_repository( 'plugin', 'gh', 'owner/example', 'stable', null, "opaque\\id'42" )->code() );
		self::assertSame( 'unable_to_check', $facade->inspect_for_repository( 'plugin', 'gh', 'owner/example', '42', 'v1.2.3', 'stable', null, "opaque\\id'42" )->code() );
		self::assertSame( 'install_failed', $facade->install_for_repository( 'plugin', 'gh', 'owner/example', '42', 'v1.2.3', self::FINGERPRINT, 'stable', null, "opaque\\id'42" )->code() );
		self::assertSame( 6, ProspectiveRepositoryProvider::$resolve_calls );
		self::assertSame( 0, ProspectiveRepositoryProvider::$listing_calls );
		self::assertSame( 0, ProspectiveRepositoryProvider::$inspection_calls );
		self::assertSame( 0, ProspectiveRepositoryProvider::$acquisition_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_registered_provider_without_listing_facet_fails_before_repository_resolution_or_remote_work(): void {
		$provider = new ProspectiveRepositoryProviderWithoutListing();
		$facade   = $this->facade(
			new ProspectivePluginRepository(),
			new ProspectiveExecutor(),
			provider: $provider
		);

		self::assertSame( array(), $facade->supported_provider_codes( 'plugin' ) );
		$result = $facade->list_candidates(
			'plugin',
			$this->repository_request(),
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'unsupported_provider', $result->code() );
		self::assertSame( array(), $result->data() );
		self::assertSame( 0, $provider->resolve_calls );
	}

	public function test_listing_only_provider_fails_before_repository_resolution_or_candidate_listing(): void {
		$provider               = new ProspectiveListingOnlyProvider( 'forge' );
		$plugins                = new ProspectivePluginRepository();
		$executor               = new ProspectiveExecutor();
		$facade                 = $this->facade( $plugins, $executor, provider: $provider );
		$repository             = $this->repository_request();
		$repository['provider'] = 'forge';

		self::assertSame( array(), $facade->supported_provider_codes( 'plugin' ) );

		$listing = $facade->list_candidates( 'plugin', $repository, 'stable', 'valid-nonce' );
		self::assertFalse( $listing->successful() );
		self::assertSame( 'unsupported_provider', $listing->code() );
		self::assertSame( array(), $listing->data() );

		$results = array(
			$facade->inspect( 'plugin', $repository, '42', 'v1.2.3', 'stable', 'valid-nonce' ),
			$facade->install(
				'plugin',
				$repository,
				'42',
				'v1.2.3',
				self::FINGERPRINT,
				'stable',
				'valid-nonce'
			),
		);

		foreach ( $results as $result ) {
			self::assertFalse( $result->successful() );
			self::assertSame( 'unsupported_provider', $result->code() );
		}
		self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls );
		self::assertSame( 0, ProspectiveRepositoryProvider::$listing_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_partial_provider_fails_before_repository_resolution_or_candidate_listing(): void {
		$provider   = new ProspectiveProviderWithoutAcquisition();
		$facade     = $this->facade(
			new ProspectivePluginRepository(),
			new ProspectiveExecutor(),
			provider: $provider
		);
		$repository = $this->repository_request();

		self::assertSame( array(), $facade->supported_provider_codes( 'plugin' ) );

		$result = $facade->list_candidates( 'plugin', $repository, 'stable', 'valid-nonce' );

		self::assertFalse( $result->successful() );
		self::assertSame( 'unsupported_provider', $result->code() );
		self::assertSame( array(), $result->data() );
		self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls );
		self::assertSame( 0, ProspectiveRepositoryProvider::$listing_calls );
	}

	public function test_provider_without_acquisition_fails_install_before_mutation_or_repository_resolution(): void {
		$provider = new ProspectiveProviderWithoutAcquisition();
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$facade   = $this->facade( $plugins, $executor, provider: $provider );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		self::assertSame( array(), $facade->supported_provider_codes( 'plugin' ) );
		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'unsupported_provider', $result->code() );
		self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls );
		self::assertSame( 0, ProspectiveRepositoryProvider::$acquisition_calls );
		self::assertSame( array(), $GLOBALS['ran_booster_package_mutation_guard_contexts'] );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_candidate_projection_preserves_a_formerly_overflowing_provider_identity(): void {
		$provider = new ProspectiveRepositoryProvider(
			'gh',
			new RepositoryReleaseCandidateList(
				array(
					new RepositoryReleaseCandidate(
						'9999999999999999999',
						'v1.2.3',
						'1.2.3',
						false,
						'2026-08-17T12:00:00Z',
						array( 'example-1.2.3.zip' )
					),
				)
			)
		);
		$facade   = $this->facade(
			new ProspectivePluginRepository(),
			new ProspectiveExecutor(),
			provider: $provider
		);

		$result = $facade->list_candidates(
			'plugin',
			$this->repository_request(),
			'stable',
			'valid-nonce'
		);

		self::assertTrue( $result->successful() );
		self::assertSame( 'release_candidates_available', $result->code() );
		self::assertSame( '9999999999999999999', $result->data()['candidates'][0]['release_id'] ?? null );
		self::assertSame( 1, ProspectiveRepositoryProvider::$resolve_calls );
	}

	public function test_opaque_provider_release_identity_survives_the_prospective_facade(): void {
		$opaque_id  = 'release:opaque/42';
		$provider   = new ProspectiveRepositoryProvider(
			'gh',
			new RepositoryReleaseCandidateList(
				array(
					new RepositoryReleaseCandidate(
						$opaque_id,
						'v1.2.3',
						'1.2.3',
						false,
						'2026-08-17T12:00:00Z',
						array( 'example-1.2.3.zip' )
					),
				)
			)
		);
		$reference  = new RepositoryReference( 'owner/example', '123456789', false, null );
		$candidate  = $provider->list_release_candidates( 'plugin', $reference, 'stable' )->candidates[0];
		$inspection = $provider->inspect_release( 'plugin', $reference, $candidate->provider_release_id, $candidate->tag, 'stable' );
		$plugins    = new ProspectivePluginRepository();
		$executor   = new ProspectiveExecutor();
		$facade     = $this->facade( $plugins, $executor, provider: $provider );

		self::assertSame( $opaque_id, $candidate->provider_release_id );
		self::assertSame( $opaque_id, $inspection->provider_release_id );

		$result = $facade->list_candidates(
			'plugin',
			$this->repository_request(),
			'stable',
			'valid-nonce'
		);

		self::assertTrue( $result->successful() );
		self::assertSame( 'release_candidates_available', $result->code() );
		self::assertSame( $opaque_id, $result->data()['candidates'][0]['release_id'] ?? null );
		self::assertSame( 1, ProspectiveRepositoryProvider::$resolve_calls );
		self::assertSame( 1, ProspectiveRepositoryProvider::$inspection_calls );
		self::assertSame( 0, ProspectiveRepositoryProvider::$acquisition_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_stable_candidate_projection_rejects_prerelease_evidence(): void {
		$provider = new ProspectiveRepositoryProvider(
			'gh',
			new RepositoryReleaseCandidateList(
				array(
					new RepositoryReleaseCandidate(
						'42',
						'v2.0.0-beta.2',
						'2.0.0-beta.2',
						true,
						'2026-08-17T12:00:00.123Z',
						array( 'example-2.0.0-beta.2.zip' )
					),
				)
			)
		);
		$facade   = $this->facade(
			new ProspectivePluginRepository(),
			new ProspectiveExecutor(),
			provider: $provider
		);

		$result = $facade->list_candidates(
			'plugin',
			$this->repository_request(),
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'unable_to_check', $result->code() );
		self::assertSame( array(), $result->data() );
		self::assertSame( 1, ProspectiveRepositoryProvider::$resolve_calls );
	}

	public function test_stable_candidate_projection_accepts_provider_owned_hyphenated_version(): void {
		$provider = new ProspectiveRepositoryProvider(
			'gh',
			new RepositoryReleaseCandidateList(
				array(
					new RepositoryReleaseCandidate(
						'42',
						'v2026-08',
						'2026-08',
						false,
						'2026-08-17T12:00:00Z',
						array( 'example-2026-08.zip' )
					),
				)
			)
		);
		$facade   = $this->facade(
			new ProspectivePluginRepository(),
			new ProspectiveExecutor(),
			provider: $provider
		);

		$result = $facade->list_candidates(
			'plugin',
			$this->repository_request(),
			'stable',
			'valid-nonce'
		);

		self::assertTrue( $result->successful() );
		self::assertSame( 'release_candidates_available', $result->code() );
		self::assertSame( '2026-08', $result->data()['candidates'][0]['version'] ?? null );
		self::assertSame( 1, ProspectiveRepositoryProvider::$resolve_calls );
	}

	public function test_candidate_list_maps_bounded_display_data_without_inspecting_or_installing(): void {
		$provider = new ProspectiveRepositoryProvider(
			candidate_list: new RepositoryReleaseCandidateList(
				array(
					new RepositoryReleaseCandidate( '52', 'v2.0.0-beta.2', '2.0.0-beta.2', true, '2026-07-28T08:00:00Z', array( 'example-2.0.0-beta.2.zip' ) ),
					new RepositoryReleaseCandidate( '42', 'v1.2.3', '1.2.3', false, '2026-07-27T08:00:00Z', array( 'example-1.2.3.zip' ) ),
				)
			)
		);
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$facade   = $this->facade( $plugins, $executor, provider: $provider );

		self::assertSame( array( 'gh' ), $facade->supported_provider_codes( 'plugin' ) );
		self::assertSame(
			'ran-booster-prospective-release-list_candidates-plugin',
			$facade->nonce_action( 'list_candidates', 'plugin' )
		);
		$result = $facade->list_candidates(
			'plugin',
			$this->repository_request(),
			'prerelease',
			'valid-nonce'
		);

		self::assertTrue( $result->successful() );
		self::assertSame( 'release_candidates_available', $result->code() );
		self::assertSame(
			array(
				'candidates'       => array(
					array(
						'release_id'            => '52',
						'tag'                   => 'v2.0.0-beta.2',
						'version'               => '2.0.0-beta.2',
						'prerelease'            => true,
						'published_at'          => '2026-07-28T08:00:00Z',
						'expected_asset_names'  => array( 'example-2.0.0-beta.2.zip' ),
						'artifact_identity'     => '',
						'artifact_sha256'       => '',
						'publication_immutable' => null,
						'provenance_verified'   => null,
					),
					array(
						'release_id'            => '42',
						'tag'                   => 'v1.2.3',
						'version'               => '1.2.3',
						'prerelease'            => false,
						'published_at'          => '2026-07-27T08:00:00Z',
						'expected_asset_names'  => array( 'example-1.2.3.zip' ),
						'artifact_identity'     => '',
						'artifact_sha256'       => '',
						'publication_immutable' => null,
						'provenance_verified'   => null,
					),
				),
				'channel'          => 'prerelease',
				'search_exhausted' => null,
				'diagnostics'      => null,
			),
			$result->data()
		);
		self::assertSame( 1, ProspectiveRepositoryProvider::$listing_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	/** @param 'stable'|'prerelease' $channel */
	#[DataProvider( 'listing_observation_cases' )]
	public function test_listing_observations_survive_the_real_reader_including_empty_results( string $type, string $channel, int $count, ?bool $search ): void {
		$observed   = null !== $search;
		$candidates = array();
		for ( $index = 0; $index < $count; ++$index ) {
			$candidates[] = new RepositoryReleaseCandidate( (string) ( 42 + $index ), 'v1.2.3', '1.2.3', false, '2026-07-27T08:00:00Z', array( 'example.zip' ) );
		}
		$report   = array(
			'scanned_count' => 4,
			'dropped_count' => 1,
			'drops'         => array(
				array(
					'release_identity' => '41',
					'tag'              => 'V1.2+RC.1',
					'reason'           => 'tag_not_version',
				),
			),
			'truncated'     => false,
		);
		$provider = new ProspectiveRepositoryProvider( candidate_list: new RepositoryReleaseCandidateList( $candidates, $search, $observed ? $report : null ) );
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$facade   = $this->facade( $plugins, $executor, provider: $provider );
		$result   = $facade->list_candidates( $type, $this->repository_request(), $channel, 'valid-nonce' );
		self::assertSame( $count > 0, $result->successful() );
		self::assertSame( 0 === $count ? 'no_releases' : 'release_candidates_available', $result->code() );
		self::assertSame( $channel, $result->data()['channel'] ?? null );
		self::assertCount( $count, $result->data()['candidates'] ?? array() );
		self::assertArrayHasKey( 'search_exhausted', $result->data() );
		self::assertSame( $search, $result->data()['search_exhausted'] );
		self::assertSame(
			$observed ? array(
				'scanned_count' => 4,
				'dropped_count' => 1,
				'drops'         => array(
					array(
						'reason' => 'tag_not_version',
						'tag'    => 'V1.2+RC.1',
					),
				),
				'truncated'     => false,
			) : null,
			$result->data()['diagnostics'] ?? null
		);
		self::assertSame( 1, ProspectiveRepositoryProvider::$listing_calls );
		self::assertSame( 0, ProspectiveRepositoryProvider::$inspection_calls );
		self::assertSame( 0, ProspectiveRepositoryProvider::$acquisition_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	/** @return iterable<string,array{string,string,int,?bool}> */
	public static function listing_observation_cases(): iterable {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( 'stable', 'prerelease' ) as $channel ) {
				foreach ( array( 0, 1, 3 ) as $count ) {
					foreach ( array( null, false, true ) as $search ) {
						yield $type . '-' . $channel . '-' . $count . '-' . ( null === $search ? 'legacy' : ( $search ? 'stopped' : 'not-stopped' ) ) => array( $type, $channel, $count, $search );
					}
				}
			}
		}
	}

	public function test_internal_candidate_reader_closes_resolver_and_listing_failures(): void {
		$failures = array(
			'resolver' => new ProspectiveRepositoryProvider( resolve_failure: new RuntimeException( 'resolver-failure' ) ),
			'listing'  => new ProspectiveRepositoryProvider( candidate_list: new RuntimeException( 'listing-failure' ) ),
		);

		foreach ( $failures as $name => $provider ) {
			$facade = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: $provider );
			$result = $facade->list_candidates( 'plugin', $this->repository_request(), 'stable', 'valid-nonce' );

			self::assertFalse( $result->successful(), $name );
			self::assertSame( 'unable_to_check', $result->code(), $name );
			self::assertSame( array(), $result->data(), $name );
		}
	}

	public function test_candidate_reader_marks_only_an_anonymous_rate_limited_listing_for_the_lookup_hint(): void {
		$cases = array(
			'rate limited'    => array( new ProviderFailure( 'rate_limited', 429, 90 ), 90 ),
			'throttled'       => array( new ProviderFailure( 'rate_limited_secondary', 403, 60 ), 60 ),
			'no time'         => array( new ProviderFailure( 'rate_limited', 429 ), null ),
			'unrelated'       => array( new ProviderFailure( 'http_5xx', 502 ), false ),
			'no typed reason' => array( null, false ),
		);

		foreach ( $cases as $name => [ $failure, $delay ] ) {
			$provider = new ProspectiveRepositoryProvider( candidate_list: new RepositoryReleaseReadUnavailable( 'listing-failure', 0, null, $failure ) );
			$facade   = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: $provider );
			$before   = time();
			$result   = $facade->list_candidates( 'plugin', $this->repository_request(), 'stable', 'valid-nonce' );
			$after    = time();

			self::assertFalse( $result->successful(), $name );
			self::assertSame( 'unable_to_check', $result->code(), $name );
			if ( false === $delay ) {
				self::assertSame(
					null === $failure ? array() : array( 'provider_failure' => $failure->reason ),
					$result->data(),
					$name
				);
				continue;
			}
			$data = $result->data();
			self::assertInstanceOf( ProviderFailure::class, $failure, $name );
			self::assertSame( array( 'provider_failure', 'rate_limit', 'rate_limited_provider' ), array_keys( $data ), $name );
			self::assertSame( $failure->reason, $data['provider_failure'], $name );
			self::assertSame( 'gh', $data['rate_limited_provider'], $name );
			self::assertSame( 'Prospective provider', $data['rate_limit']['provider'], $name );
			if ( null === $delay ) {
				self::assertNull( $data['rate_limit']['retry_at'], $name );
				continue;
			}
			self::assertGreaterThanOrEqual( $before + $delay, $data['rate_limit']['retry_at'], $name );
			self::assertLessThanOrEqual( $after + $delay, $data['rate_limit']['retry_at'], $name );
		}
	}

	public function test_candidate_reader_preserves_every_carried_provider_failure_reason(): void {
		$reasons = array(
			'credential_rejected',
			'credential_expired',
			'permission_denied',
			'repository_not_found_or_no_access',
			'http_timeout',
			'dns_failed',
			'tls_failed',
			'blocked_by_site',
			'site_filesystem_unsupported',
		);

		foreach ( $reasons as $reason ) {
			$provider = new ProspectiveRepositoryProvider(
				candidate_list: new RepositoryReleaseReadUnavailable( 'provider-error', 0, null, new ProviderFailure( $reason ) )
			);
			$facade   = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: $provider );
			$result   = $facade->list_candidates( 'plugin', $this->repository_request(), 'stable', 'valid-nonce' );

			self::assertFalse( $result->successful(), $reason );
			self::assertSame( 'unable_to_check', $result->code(), $reason );
			self::assertSame( array( 'provider_failure' => $reason ), $result->data(), $reason );
		}
	}

	public function test_prospective_facade_preserves_carried_provider_failure_and_rate_limit_across_inspect_and_install(): void {
		$GLOBALS['ran_booster_cooldown_transients'] = array();
		try {
			// 1. run_inspect() preserves non-rate-limit ProviderFailure reasons.
			$inspect_provider = new ProspectiveRepositoryProvider(
				inspection: new RepositoryReleaseReadUnavailable( 'provider-error', 0, null, new ProviderFailure( 'site_filesystem_unsupported' ) )
			);
			$inspect_facade   = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: $inspect_provider );
			$inspect_result   = $inspect_facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );
			self::assertSame( 'unable_to_check', $inspect_result->code() );
			self::assertSame( array( 'provider_failure' => 'site_filesystem_unsupported' ), $inspect_result->data() );

			// 2. run_inspect() preserves rate_limited cooldown metadata and records anonymous cooldown.
			$rate_provider = new ProspectiveRepositoryProvider(
				inspection: new RepositoryReleaseReadUnavailable( 'provider-error', 0, null, new ProviderFailure( 'rate_limited', 429, 300 ) )
			);
			$rate_facade   = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: $rate_provider );
			$rate_result   = $rate_facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );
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
				'stable',
				'valid-nonce'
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
				'stable',
				'valid-nonce'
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
				'stable',
				'valid-nonce'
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
				'stable',
				'valid-nonce'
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
				'stable',
				'valid-nonce'
			);
			self::assertSame( 'unable_to_check', $resolve_expired_result->code() );
			self::assertSame( array( 'provider_failure' => 'credential_expired' ), $resolve_expired_result->data() );
		} finally {
			unset( $GLOBALS['ran_booster_cooldown_transients'] );
		}
	}

	public function test_candidate_list_catches_log_unexpected_throwables_without_leaking_secrets(): void {
		$secret   = 'ghp_secret_listing_token_1234567890';
		$provider = new ProspectiveRepositoryProvider( candidate_list: new RuntimeException( 'upstream failed with ' . $secret ) );
		$facade   = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: $provider );

		$browser_result = $facade->list_candidates( 'plugin', $this->repository_request(), 'stable', 'valid-nonce' );
		$repo_result    = $facade->list_candidates_for_repository( 'plugin', 'gh', 'owner/example', 'stable' );

		self::assertSame( 'unable_to_check', $browser_result->code() );
		self::assertSame( 'unable_to_check', $repo_result->code() );
		$lines  = $this->captured_log_lines();
		$logged = array_values(
			array_filter(
				$lines,
				static fn ( string $line ): bool => str_contains( $line, 'release candidate read failed' )
			)
		);
		self::assertCount( 2, $logged );
		foreach ( $logged as $line ) {
			self::assertStringContainsString( '"operation":"list_release_candidates"', $line );
			self::assertStringContainsString( '"provider":"gh"', $line );
			self::assertStringContainsString( '"exception_class":"RuntimeException"', $line );
			self::assertStringNotContainsString( $secret, $line );
		}
	}

	public function test_an_anonymous_rate_limit_with_a_retry_time_pauses_the_next_anonymous_listing(): void {
		$GLOBALS['ran_booster_cooldown_transients'] = array();
		try {
			$provider = new ProspectiveRepositoryProvider( candidate_list: new RepositoryReleaseReadUnavailable( 'listing-failure', 0, null, new ProviderFailure( 'rate_limited', 429, 3540 ) ) );
			$facade   = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: $provider );
			$first    = $facade->list_candidates( 'plugin', $this->repository_request(), 'stable', 'valid-nonce' )->data();
			$retry_at = $first['rate_limit']['retry_at'] ?? null;
			self::assertIsInt( $retry_at );
			self::assertSame( $retry_at, $GLOBALS['ran_booster_cooldown_transients']['ran_booster_anonymous_cooldown_gh']['value'] ?? null );
			self::assertSame( 1, ProspectiveRepositoryProvider::$resolve_calls );
			self::assertSame( 1, ProspectiveRepositoryProvider::$listing_calls );

			// The next anonymous listing sends neither the repository resolution nor the listing, and reports the same limit.
			$second = $facade->list_candidates( 'plugin', $this->repository_request(), 'stable', 'valid-nonce' );
			self::assertSame( 'unable_to_check', $second->code() );
			self::assertSame(
				array(
					'provider_failure'      => 'rate_limited',
					'rate_limit'            => array(
						'provider' => 'Prospective provider',
						'retry_at' => $retry_at,
					),
					'rate_limited_provider' => 'gh',
				),
				$second->data()
			);
			self::assertSame( 1, ProspectiveRepositoryProvider::$resolve_calls );
			self::assertSame( 1, ProspectiveRepositoryProvider::$listing_calls );
		} finally {
			unset( $GLOBALS['ran_booster_cooldown_transients'] );
		}
	}

	public function test_a_rate_limited_anonymous_repository_resolution_names_the_provider_and_pauses_lookups(): void {
		$GLOBALS['ran_booster_cooldown_transients'] = array();
		try {
			$provider = new ProspectiveRepositoryProvider( resolve_failure: new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 3540 ) ) );
			$facade   = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: $provider );
			$first    = $facade->list_candidates( 'plugin', $this->repository_request(), 'stable', 'valid-nonce' );
			$retry_at = $first->data()['rate_limit']['retry_at'] ?? null;

			self::assertSame( 'unable_to_check', $first->code() );
			self::assertIsInt( $retry_at );
			self::assertSame( 'gh', $first->data()['rate_limited_provider'] ?? null );
			self::assertSame( 'Prospective provider', $first->data()['rate_limit']['provider'] ?? null );
			self::assertSame( $retry_at, $GLOBALS['ran_booster_cooldown_transients']['ran_booster_anonymous_cooldown_gh']['value'] ?? null );

			$facade->list_candidates( 'plugin', $this->repository_request(), 'stable', 'valid-nonce' );
			self::assertSame( 1, ProspectiveRepositoryProvider::$resolve_calls );
			self::assertSame( 0, ProspectiveRepositoryProvider::$listing_calls );

			// A slashed blank credential is anonymous to the resolver, so it waits too.
			$facade->list_candidates( 'plugin', array( 'credential_id' => '\\' ) + $this->repository_request(), 'stable', 'valid-nonce' );
			self::assertSame( 1, ProspectiveRepositoryProvider::$resolve_calls );

			// A credentialed lookup still reaches the provider during the anonymous pause.
			$facade->list_candidates( 'plugin', array( 'credential_id' => 'profile' ) + $this->repository_request(), 'stable', 'valid-nonce' );
			self::assertSame( 2, ProspectiveRepositoryProvider::$resolve_calls );
		} finally {
			unset( $GLOBALS['ran_booster_cooldown_transients'] );
		}
	}

	public function test_a_saved_credential_or_lookup_profile_needs_secret_authority_before_resolution(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		try {
			foreach ( array( 'credential_id', '' ) as $field ) {
				$executor = new ProspectiveExecutor();
				$facade   = $this->facade( new ProspectivePluginRepository(), $executor );
				$request  = $this->repository_request();
				if ( '' !== $field ) {
					$request[ $field ] = 'profile_1';
				}
				$results = array(
					$facade->list_candidates( 'plugin', $request, 'stable', 'valid-nonce' ),
					$facade->inspect( 'plugin', $request, '42', 'v1.2.3', 'stable', 'valid-nonce' ),
					$facade->install( 'plugin', $request, '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' ),
				);

				self::assertSame( '' === $field, 'forbidden' !== $results[0]->code(), $field );
				self::assertSame( '' === $field, 'forbidden' !== $results[1]->code(), $field );
				self::assertSame( '' === $field, 'forbidden' !== $results[2]->code(), $field );
				if ( '' !== $field ) {
					self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls, $field );
					self::assertSame( 0, ProspectiveRepositoryProvider::$listing_calls + ProspectiveRepositoryProvider::$inspection_calls + ProspectiveRepositoryProvider::$acquisition_calls, $field );
					self::assertSame( 0, $executor->install_calls, $field );
				}
			}
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_capability_checks'] );
		}
	}

	public function test_invalid_channel_fails_before_any_prospective_release_work(): void {
		$facade = $this->facade(
			new ProspectivePluginRepository(),
			new ProspectiveExecutor()
		);

		$results = array(
			$facade->list_candidates(
				'plugin',
				$this->repository_request(),
				'preview', // @phpstan-ignore argument.type (Deliberately invalid channel proves rejection before prospective release work.)
				'valid-nonce'
			),
			$facade->inspect(
				'plugin',
				$this->repository_request(),
				'42',
				'v1.2.3',
				'preview', // @phpstan-ignore argument.type (Deliberately invalid channel proves rejection before prospective release work.)
				'valid-nonce'
			),
			$facade->install(
				'plugin',
				$this->repository_request(),
				'42',
				'v1.2.3',
				self::FINGERPRINT,
				'preview', // @phpstan-ignore argument.type (Deliberately invalid channel proves rejection before prospective release work.)
				'valid-nonce'
			),
		);

		foreach ( $results as $result ) {
			self::assertFalse( $result->successful() );
			self::assertSame( 'forbidden', $result->code() );
		}
	}

	public function test_failed_exact_validation_does_not_execute_or_persist_anything(): void {
		ProspectiveRepositoryProvider::$acquisition = RepositoryReleaseAcquisitionRejected::invalid_release();
		$plugins                                    = new ProspectivePluginRepository();
		$executor                                   = new ProspectiveExecutor();
		$facade                                     = $this->facade( $plugins, $executor );

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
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
			'stable',
			'valid-nonce'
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
		ProspectiveRepositoryProvider::$acquisition = RepositoryReleaseAcquisitionRejected::changed();
		$plugins                                    = new ProspectivePluginRepository();
		$executor                                   = new ProspectiveExecutor();
		$facade                                     = $this->facade( $plugins, $executor );

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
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
			'stable',
			'valid-nonce'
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
			inspection: new RepositoryReleaseReadUnavailable( 'sentinel-provider-message ghp_abcdefghijklmnop1234', 0, null, new ProviderFailure( 'rate_limited', 429, 90 ) )
		);
		$facade   = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: $provider );

		$result = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );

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
		ProspectiveRepositoryProvider::$acquisition = RepositoryReleaseAcquisitionRejected::cleanup_failed();
		$plugins                                    = new ProspectivePluginRepository();
		$executor                                   = new ProspectiveExecutor();
		$facade                                     = $this->facade( $plugins, $executor );

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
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
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installation_cleanup_failed', $result->code() );
		self::assertSame( array(), Recorder::fired() );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertSame( 1, $this->acquisition->handoff_calls );
		self::assertSame( 1, $this->acquisition->discard_calls );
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
		$result                        = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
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
		$result                        = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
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
			'prerelease',
			'valid-nonce'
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
					'source'           => 'releases',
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
			'stable',
			'valid-nonce'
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
			'stable',
			'valid-nonce'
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
			'stable',
			'valid-nonce'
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

	public function test_inspect_requires_both_provider_facets_before_repository_resolution(): void {
		$metadata_only  = new class() extends ProspectivePartialReleaseProvider implements RepositoryReleaseMetadata {
			public int $metadata_calls = 0;

			public function expected_update_uri( RepositoryReference $repository ): string {
				unset( $repository );
				++$this->metadata_calls;

				return 'https://example.com/owner/example';
			}

			public function release_details_url( RepositoryReference $repository, string $tag ): string {
				unset( $repository, $tag );
				++$this->metadata_calls;

				return 'https://example.com/owner/example/releases/tag/v1.2.3';
			}
		};
		$inspector_only = new class() extends ProspectivePartialReleaseProvider implements RepositoryReleaseInspector {
			public int $inspection_calls = 0;

			public function inspect_release(
				string $package_type,
				RepositoryReference $repository,
				string $provider_release_id,
				string $tag,
				string $channel
			): RepositoryReleaseInspection {
				unset( $package_type, $repository, $provider_release_id, $tag, $channel );
				++$this->inspection_calls;

				return ProspectiveRepositoryProvider::default_inspection();
			}
		};

		foreach ( array( $metadata_only, $inspector_only ) as $provider ) {
			$facade = $this->facade(
				new ProspectivePluginRepository(),
				new ProspectiveExecutor(),
				provider: $provider
			);
			$result = $facade->inspect(
				'plugin',
				$this->repository_request(),
				'42',
				'v1.2.3',
				'stable',
				'valid-nonce'
			);

			self::assertFalse( $result->successful() );
			self::assertSame( 'unsupported_provider', $result->code() );
			self::assertSame( 0, $provider->resolve_calls );
		}
		self::assertSame( 0, $metadata_only->metadata_calls );
		self::assertSame( 0, $inspector_only->inspection_calls );
	}

	public function test_inspect_maps_only_closed_provider_rejections(): void {
		$cases = array(
			array( 'no_releases', RepositoryReleaseInspectionRejected::no_releases(), array() ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::invalid_release(), array() ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible(), array() ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'digest_missing' ), array( 'rejection_reason' => 'digest_missing' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'download_digest_mismatch' ), array( 'rejection_reason' => 'download_digest_mismatch' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'package_asset_missing' ), array( 'rejection_reason' => 'package_asset_missing' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'package_asset_ambiguous' ), array( 'rejection_reason' => 'package_asset_ambiguous' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'package_header_missing' ), array( 'rejection_reason' => 'package_header_missing' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'package_header_invalid' ), array( 'rejection_reason' => 'package_header_invalid' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'package_header_ambiguous' ), array( 'rejection_reason' => 'package_header_ambiguous' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'release_version_mismatch' ), array( 'rejection_reason' => 'release_version_mismatch' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'release_version_invalid' ), array( 'rejection_reason' => 'release_version_invalid' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'package_identity_mismatch' ), array( 'rejection_reason' => 'package_identity_mismatch' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'release_identity_mismatch' ), array( 'rejection_reason' => 'release_identity_mismatch' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'package_update_uri_missing' ), array( 'rejection_reason' => 'package_update_uri_missing' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'package_update_uri_invalid' ), array( 'rejection_reason' => 'package_update_uri_invalid' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'package_compatibility_invalid' ), array( 'rejection_reason' => 'package_compatibility_invalid' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'package_archive_too_large' ), array( 'rejection_reason' => 'package_archive_too_large' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'package_archive_size_invalid' ), array( 'rejection_reason' => 'package_archive_size_invalid' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'package_archive_unreadable' ), array( 'rejection_reason' => 'package_archive_unreadable' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'package_archive_entry_limit' ), array( 'rejection_reason' => 'package_archive_entry_limit' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'package_archive_path_unsafe' ), array( 'rejection_reason' => 'package_archive_path_unsafe' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'package_archive_path_duplicate' ), array( 'rejection_reason' => 'package_archive_path_duplicate' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'package_archive_root_invalid' ), array( 'rejection_reason' => 'package_archive_root_invalid' ) ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'future_reason' ), array() ),
			array( 'release_invalid', RepositoryReleaseInspectionRejected::incompatible( 'digest_missing_remote_suffix' ), array() ),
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
				'stable',
				'valid-nonce'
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
			'plugin release with a later header failure' => array( 'theme', RepositoryReleaseInspectionRejected::incompatible( 'package_update_uri_invalid' ), array( 'rejection_reason' => 'package_type_mismatch' ) ),
			'neither type keeps the missing header'      => array( 'plugin', RepositoryReleaseInspectionRejected::incompatible( 'package_header_missing' ), $header_missing ),
			'an unexplained other-type rejection'        => array( 'theme', RepositoryReleaseInspectionRejected::incompatible(), $header_missing ),
			'a failed other-type read'                   => array( 'plugin', new RuntimeException( 'provider-secret-message' ), $header_missing ),
			'a different release from the other read'    => array( 'plugin', ProspectiveRepositoryProvider::default_inspection( '43' ), $header_missing ),
		);

		foreach ( $cases as $label => [ $type, $other, $expected_data ] ) {
			$types = array();
			ProspectiveRepositoryProvider::$inspect_by_type = static function ( string $inspected ) use ( $type, $other, &$types ): RepositoryReleaseInspection|Throwable {
				$types[] = $inspected;

				return $inspected === $type ? RepositoryReleaseInspectionRejected::incompatible( 'package_header_missing' ) : $other;
			};
			$facade = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: new ProspectiveRepositoryProvider() );
			$result = $facade->inspect( $type, $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );

			self::assertFalse( $result->successful(), $label );
			self::assertSame( 'release_invalid', $result->code(), $label );
			self::assertSame( $expected_data, $result->data(), $label );
			self::assertSame( array( $type, 'theme' === $type ? 'plugin' : 'theme' ), $types, $label );
		}

		// Only a header rejection looks for the other type, and Core's internal inspection never does.
		$types = array();
		ProspectiveRepositoryProvider::$inspect_by_type = static function ( string $inspected ) use ( &$types ): Throwable {
			$types[] = $inspected;

			return RepositoryReleaseInspectionRejected::incompatible( 'plugin' === $inspected ? 'digest_missing' : 'package_header_missing' );
		};
		$facade = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: new ProspectiveRepositoryProvider() );
		self::assertSame( array( 'rejection_reason' => 'digest_missing' ), $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' )->data() );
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
				'stable',
				'valid-nonce'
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
			$result     = $facade->inspect( $type, $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce' );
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
			$result                                     = $facade->install( $type, $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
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
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'release_invalid', $result->code() );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_identity_that_appears_after_lock_acquisition_stops_before_handoff(): void {
		$plugins          = new ProspectivePluginRepository();
		$executor         = new ProspectiveExecutor();
		$lock             = new ProspectiveUpdaterLock();
		$lock->on_acquire = static function () use ( $plugins ): void {
			$plugins->installed = true;
		};
		$facade           = $this->facade( $plugins, $executor, 7, $lock );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'package_already_exists', $result->code() );
		self::assertSame( 0, $this->acquisition?->handoff_calls );
		self::assertSame( 1, $this->acquisition->discard_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 1, $lock->release_calls );
	}

	public function test_wp_pusher_activated_after_lock_acquisition_stops_before_handoff(): void {
		$plugins          = new ProspectivePluginRepository();
		$executor         = new ProspectiveExecutor();
		$lock             = new ProspectiveUpdaterLock();
		$lock->on_acquire = static function (): void {
			$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );
		};
		$facade           = $this->facade( $plugins, $executor, 7, $lock );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'install_failed', $result->code() );
		self::assertSame( 0, $this->acquisition?->handoff_calls );
		self::assertSame( 1, $this->acquisition->discard_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 1, $lock->release_calls );
	}

	public function test_conflict_discovered_after_lock_acquisition_returns_cleanup_failure_when_lock_release_fails(): void {
		$plugins              = new ProspectivePluginRepository();
		$executor             = new ProspectiveExecutor();
		$lock                 = new ProspectiveUpdaterLock();
		$lock->release_result = false;
		$database             = new SequencedSourceGuardDatabase(
			array(
				array(),
				array(),
				array(
					(object) array(
						'type'                   => 2,
						'package'                => 'other/other.php',
						'source'                 => PackageSource::RELEASE_ASSET->value,
						'provider'               => 'gh',
						'provider_repository_id' => '123456789',
					),
				),
			)
		);
		$source_guard         = new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
		$this->set_ready_release();
		$facade = $this->facade( $plugins, $executor, 7, $lock, null, $source_guard );

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installation_cleanup_failed', $result->code() );
		self::assertSame( array(), Recorder::fired() );
		self::assertSame( array(), $result->data() );
		self::assertSame( 1, $lock->acquire_calls );
		self::assertSame( 1, $lock->release_calls );
		self::assertSame( 3, $database->reads );
		self::assertSame( 1, $this->acquisition?->discard_calls );
	}

	public function test_conflict_discovered_before_lock_acquisition_returns_cleanup_failure_when_discard_fails(): void {
		$plugins      = new ProspectivePluginRepository();
		$executor     = new ProspectiveExecutor();
		$database     = new SequencedSourceGuardDatabase(
			array(
				array(),
				array(
					(object) array(
						'type'                   => 2,
						'package'                => 'other/other.php',
						'source'                 => PackageSource::RELEASE_ASSET->value,
						'provider'               => 'gh',
						'provider_repository_id' => '123456789',
					),
				),
			)
		);
		$lock         = new ProspectiveUpdaterLock();
		$source_guard = new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
		$this->set_ready_release();
		self::assertNotNull( $this->acquisition );
		$this->acquisition->discard_result = false;
		$facade                            = $this->facade( $plugins, $executor, 7, $lock, null, $source_guard );

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installation_cleanup_failed', $result->code() );
		self::assertSame( array(), Recorder::fired() );
		self::assertSame( array(), $result->data() );
		self::assertSame( 0, $lock->acquire_calls );
		self::assertSame( 0, $lock->release_calls );
		self::assertSame( 0, $this->acquisition->handoff_calls );
		self::assertSame( 1, $this->acquisition->discard_calls );
		self::assertSame( 2, $database->reads );
		self::assertSame( 0, $executor->install_calls );
	}

	public function test_unavailable_relationship_before_lock_acquisition_stops_without_mutation(): void {
		$plugins      = new ProspectivePluginRepository();
		$executor     = new ProspectiveExecutor();
		$database     = new SequencedSourceGuardDatabase( array( array(), array( (object) array() ) ) );
		$lock         = new ProspectiveUpdaterLock();
		$source_guard = new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
		$this->set_ready_release();
		$facade = $this->facade( $plugins, $executor, 7, $lock, null, $source_guard );

		$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );

		self::assertSame( 'release_unavailable', $result->code() );
		self::assertSame( 0, $lock->acquire_calls );
		self::assertSame( 0, $executor->install_calls );
	}

	public function test_unavailable_relationship_after_lock_acquisition_stops_without_mutation(): void {
		$plugins      = new ProspectivePluginRepository();
		$executor     = new ProspectiveExecutor();
		$database     = new SequencedSourceGuardDatabase( array( array(), array(), array( (object) array() ) ) );
		$lock         = new ProspectiveUpdaterLock();
		$source_guard = new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
		$this->set_ready_release();
		$facade = $this->facade( $plugins, $executor, 7, $lock, null, $source_guard );

		$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );

		self::assertSame( 'release_unavailable', $result->code() );
		self::assertSame( 1, $lock->acquire_calls );
		self::assertSame( 1, $lock->release_calls );
		self::assertSame( 0, $executor->install_calls );
	}

	public function test_unrelated_concurrent_activation_does_not_block_adoption(): void {
		$plugins              = new ProspectivePluginRepository();
		$executor             = new ProspectiveExecutor();
		$executor->on_install = static function (): void {
			$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array( 'unrelated/unrelated.php' );
		};
		$facade               = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertTrue( $result->successful() );
		self::assertSame( 'installed', $result->code() );
		self::assertSame( 1, $plugins->adoption_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_target_activation_change_reports_installed_but_unmanaged_without_adoption(): void {
		$plugins              = new ProspectivePluginRepository();
		$executor             = new ProspectiveExecutor();
		$executor->on_install = static function (): void {
			$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array( 'example/example.php' );
		};
		$facade               = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installed_but_unmanaged', $result->code() );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
		self::assertSame( array(), Recorder::fired(), 'An install Booster could not adopt is not a managed install.' );
	}

	public function test_wrong_installed_version_is_reported_with_its_actual_identity(): void {
		$plugins                    = new ProspectivePluginRepository();
		$plugins->installed_version = '9.9.9';
		$executor                   = new ProspectiveExecutor();
		$facade                     = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installed_but_unmanaged', $result->code() );
		self::assertSame(
			array(
				'identifier' => 'example/example.php',
				'version'    => '9.9.9',
			),
			$result->data()
		);
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_lock_acquisition_exception_reports_updater_cleanup_failure(): void {
		$plugins                = new ProspectivePluginRepository();
		$executor               = new ProspectiveExecutor();
		$lock                   = new ProspectiveUpdaterLock();
		$lock->throw_on_acquire = true;
		$facade                 = $this->facade( $plugins, $executor, 7, $lock );
		$this->set_ready_release();
		self::assertNotNull( $this->acquisition );
		$this->acquisition->discard_result = false;

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installation_cleanup_failed', $result->code() );
		self::assertSame( array(), Recorder::fired() );
		self::assertSame( 1, $this->acquisition->discard_calls );
		self::assertSame( 0, $lock->release_calls );
		self::assertFileExists( (string) $this->artifact_path );
	}

	public function test_core_failure_with_exact_package_present_reports_installed_but_unmanaged(): void {
		$plugins          = new ProspectivePluginRepository();
		$executor         = new ProspectiveExecutor();
		$executor->result = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED );
		$facade           = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installed_but_unmanaged', $result->code() );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_core_failure_returns_ordinary_failure_only_when_target_is_proven_absent(): void {
		$plugins                  = new ProspectivePluginRepository();
		$executor                 = new ProspectiveExecutor();
		$executor->mark_installed = false;
		$executor->result         = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED, 'incompatible_archive' );
		$facade                   = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'wordpress_failed', $result->code() );
		self::assertSame( 0, $plugins->adoption_calls );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"step":"prospective_release_install","operation":"plugin","outcome_code":"wordpress_failed","event":"incompatible_archive"', $lines[0] );
	}

	public function test_absent_target_ignores_unrelated_activation_side_effect(): void {
		$plugins                  = new ProspectivePluginRepository();
		$executor                 = new ProspectiveExecutor();
		$executor->mark_installed = false;
		$executor->result         = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED );
		$executor->on_install     = static function (): void {
			$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array( 'unrelated/unrelated.php' );
		};
		$facade                   = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'wordpress_failed', $result->code() );
		self::assertSame( array(), $result->data() );
		self::assertSame( 0, $plugins->adoption_calls );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"outcome_code":"wordpress_failed"', $lines[0] );
		self::assertStringNotContainsString( '"event"', $lines[0] );
	}

	public function test_wordpress_uncertain_failure_escalates_to_management_state_uncertain_with_identifier(): void {
		$plugins                  = new ProspectivePluginRepository();
		$executor                 = new ProspectiveExecutor();
		$executor->mark_installed = false;
		$executor->result         = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_UNCERTAIN );
		$facade                   = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'management_state_uncertain', $result->code() );
		self::assertSame( array( 'identifier' => 'example/example.php' ), $result->data() );
		self::assertSame( 0, $plugins->adoption_calls );
		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines );
		self::assertStringContainsString( '"outcome_code":"management_state_uncertain"', $lines[0] );
		self::assertStringContainsString( '"event":"wordpress_uncertain"', $lines[0] );
	}

	public function test_failed_install_with_remaining_or_unreadable_destination_escalates_to_management_state_uncertain(): void {
		foreach ( array( 'remaining', 'unreadable' ) as $mode ) {
			$this->stop_log_capture();
			$this->start_log_capture();
			$plugins                  = new ProspectivePluginRepository();
			$executor                 = new ProspectiveExecutor();
			$executor->mark_installed = false;
			$executor->result         = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED, 'copy_failed' );
			$installed_called         = false;
			$executor->on_install     = static function () use ( &$installed_called ): void {
				$installed_called = true;
			};
			$destination_exists       = static function () use ( &$installed_called, $mode ): bool {
				if ( ! $installed_called ) {
					return false;
				}
				if ( 'unreadable' === $mode ) {
					throw new \RuntimeException( 'stat failed' );
				}

				return true;
			};
			$facade                   = $this->facade( $plugins, $executor, destination_exists: $destination_exists );
			$this->set_ready_release();

			$result = $facade->install(
				'plugin',
				$this->repository_request(),
				'42',
				'v1.2.3',
				self::FINGERPRINT,
				'stable',
				'valid-nonce'
			);

			self::assertFalse( $result->successful(), $mode );
			self::assertSame( 'management_state_uncertain', $result->code(), $mode );
			self::assertSame( array( 'identifier' => 'example/example.php' ), $result->data(), $mode );
			self::assertSame( 0, $plugins->adoption_calls, $mode );
			$lines = $this->captured_log_lines();
			self::assertCount( 1, $lines, $mode );
			self::assertStringContainsString( '"outcome_code":"management_state_uncertain"', $lines[0], $mode );
			self::assertStringContainsString(
				'remaining' === $mode ? '"event":"destination_exists"' : '"event":"destination_check_failed"',
				$lines[0],
				$mode
			);
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_real_production_destination_probe_fails_closed_when_plugin_root_is_unreadable_with_partial_directory(): void {
		$plugin_root = sys_get_temp_dir() . '/ran-booster-prospective-unreadable-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable plugin root owned by this isolated test.
		self::assertTrue( mkdir( $plugin_root, 0700, true ) );
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', $plugin_root );
		}

		$partial_dir = $plugin_root . '/example';
		try {
			$plugins                  = new ProspectivePluginRepository();
			$executor                 = new ProspectiveExecutor();
			$executor->mark_installed = false;
			$executor->result         = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED, 'copy_failed' );
			$locked_root              = false;
			$executor->on_install     = static function () use ( $plugin_root, $partial_dir, &$locked_root ): void {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Simulate headerless partial target directory left behind by a failed install.
				mkdir( $partial_dir, 0700, true );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Simulate an unreadable/unsearchable plugin root after install failure.
				$locked_root = chmod( $plugin_root, 0000 );
			};
			$facade                   = $this->facade( $plugins, $executor, use_default_destination_probe: true );
			$this->set_ready_release();

			$result = $facade->install(
				'plugin',
				$this->repository_request(),
				'42',
				'v1.2.3',
				self::FINGERPRINT,
				'stable',
				'valid-nonce'
			);

			self::assertTrue( $locked_root );
			if ( is_readable( $plugin_root ) ) {
				self::markTestSkipped( 'chmod 0000 remains readable under the current user (e.g. root).' );
			}
			self::assertFalse( $result->successful() );
			self::assertSame( 'management_state_uncertain', $result->code() );
			self::assertSame( array( 'identifier' => 'example/example.php' ), $result->data() );
			self::assertSame( 0, $plugins->adoption_calls );
			$lines = $this->captured_log_lines();
			self::assertCount( 1, $lines );
			self::assertStringContainsString( '"outcome_code":"management_state_uncertain"', $lines[0] );
			self::assertStringContainsString( '"event":"destination_check_failed"', $lines[0] );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore permissions before removing the disposable plugin root.
			chmod( $plugin_root, 0700 );
			if ( is_dir( $partial_dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable partial target directory.
				rmdir( $partial_dir );
			}
			if ( is_dir( $plugin_root ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove disposable plugin root.
				rmdir( $plugin_root );
			}
		}
	}

	public function test_unreadable_installed_target_reports_bounded_uncertainty(): void {
		$plugins                              = new ProspectivePluginRepository();
		$plugins->installed_package_available = false;
		$executor                             = new ProspectiveExecutor();
		$facade                               = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'management_state_uncertain', $result->code() );
		self::assertSame( array( 'identifier' => 'example/example.php' ), $result->data() );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_release_exception_converts_installed_outcome_to_cleanup_failure(): void {
		$plugins                = new ProspectivePluginRepository();
		$executor               = new ProspectiveExecutor();
		$lock                   = new ProspectiveUpdaterLock();
		$lock->throw_on_release = true;
		$facade                 = $this->facade( $plugins, $executor, 7, $lock );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installation_cleanup_failed', $result->code() );
		self::assertSame( array(), Recorder::fired() );
		self::assertSame(
			array(
				'identifier' => 'example/example.php',
				'version'    => '1.2.3',
			),
			$result->data()
		);
		self::assertSame( 1, $lock->release_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_false_lock_release_converts_installed_outcome_to_cleanup_failure(): void {
		$plugins              = new ProspectivePluginRepository();
		$executor             = new ProspectiveExecutor();
		$lock                 = new ProspectiveUpdaterLock();
		$lock->release_result = false;
		$facade               = $this->facade( $plugins, $executor, 7, $lock );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installation_cleanup_failed', $result->code() );
		self::assertSame( array(), Recorder::fired() );
		self::assertSame(
			array(
				'identifier' => 'example/example.php',
				'version'    => '1.2.3',
			),
			$result->data()
		);
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_persistence_failure_after_install_reports_management_state_uncertain(): void {
		$plugins                  = new ProspectivePluginRepository();
		$plugins->adoption_result = PackageMutationResult::failed(
			PackageStorageOperation::INSERT,
			'ran_booster_storage_write_failed',
			'The release management record could not be saved.',
			true
		);
		$executor                 = new ProspectiveExecutor();
		$facade                   = $this->facade( $plugins, $executor );
		$this->set_ready_release();

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'installed_but_unmanaged', $result->code() );
		self::assertSame(
			array(
				'identifier' => 'example/example.php',
				'version'    => '1.2.3',
			),
			$result->data()
		);
		self::assertSame( 1, $executor->install_calls );
		self::assertSame( 1, $plugins->adoption_calls );
		self::assertSame( PackageSource::RELEASE_ASSET, $plugins->adopted_package?->get_source() );
		self::assertSame( DeploymentPolicy::MANUAL, $plugins->adopted_package->get_deployment_policy() );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	public function test_disabled_initial_install_preserves_plugin_and_theme_identity(): void {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			$plugins  = new ProspectivePluginRepository();
			$executor = new ProspectiveExecutor();
			$themes   = $this->createMock( ThemeRepository::class );
			$theme    = $this->createPartialMock( \RAN\Theme::class, array( 'get_identifier', 'get_version' ) );
			$theme->method( 'get_identifier' )->willReturn( 'example' );
			$theme->method( 'get_version' )->willReturn( '1.2.3' );
			$themes->method( 'is_installed' )->willReturnCallback( static fn (): bool => $executor->install_calls > 0 );
			$themes->method( 'has_management_record' )->willReturn( false );
			$themes->method( 'installed_theme_from_stylesheet' )->willReturn( $theme );
			$themes->expects( 'theme' === $type ? self::once() : self::never() )->method( 'adopt_release' )->willReturnCallback(
				static function ( \RAN\Theme $package, ManagedReleaseConfiguration $configuration, int $user_id ): PackageMutationResult {
					self::assertSame( DeploymentPolicy::DISABLED, $package->get_deployment_policy() );
					self::assertSame( 'example', $package->get_identifier() );
					self::assertSame( 'style.css', $configuration->metadata_file() );
					self::assertSame( 7, $user_id );
					return PackageMutationResult::changed( PackageStorageOperation::INSERT );
				}
			);
			$facade = $this->facade( $plugins, $executor, themes: $themes, updater_lock: $lock = new ProspectiveUpdaterLock() );
			$this->set_ready_release( 'theme' === $type ? 'style.css' : 'example.php' );
			$identifier = 'theme' === $type ? 'example' : 'example/example.php';
			$result     = $facade->install( $type, $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', $identifier, DeploymentPolicy::DISABLED );
			self::assertTrue( $result->successful() );
			self::assertSame( 1, $lock->token_reads );
			self::assertSame( $identifier, $result->data()['identifier'] );
			self::assertSame( 1, $executor->install_calls );
			if ( 'plugin' === $type ) {
				self::assertSame( DeploymentPolicy::DISABLED, $plugins->adopted_package?->get_deployment_policy() );
			}
			self::assertFileDoesNotExist( (string) $this->artifact_path );
		}
	}

	public function test_requested_identity_mismatch_discards_before_lock_or_mutation(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$lock     = new ProspectiveUpdaterLock();
		$facade   = $this->facade( $plugins, $executor, updater_lock: $lock );
		$this->set_ready_release();
		$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', 'other/other.php', DeploymentPolicy::DISABLED );
		self::assertSame( 'package_identity_mismatch', $result->code() );
		self::assertSame( 0, $lock->acquire_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertSame( 0, $this->acquisition?->handoff_calls );
		self::assertSame( 1, $this->acquisition->discard_calls );
		$this->set_ready_release();
		self::assertNotNull( $this->acquisition );
		$this->acquisition->discard_result = false;
		$failed_cleanup                    = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', 'other/other.php', DeploymentPolicy::DISABLED );
		self::assertSame( 'installation_cleanup_failed', $failed_cleanup->code() );
		self::assertSame( 0, $executor->install_calls );
	}

	public function test_acquired_identity_mismatch_is_discarded_before_lock_or_handoff(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$lock     = new ProspectiveUpdaterLock();
		$facade   = $this->facade( $plugins, $executor, updater_lock: $lock );
		foreach ( array( 'Example/example.php', 'different/example.php', str_repeat( 'a', 151 ) . '/' . str_repeat( 'b', 100 ) . '.php' ) as $identity ) {
			$this->set_ready_release();
			$acquisition = $this->acquisition;
			self::assertNotNull( $acquisition );
			$acquisition->identifier_override = $identity;
			$result                           = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertSame( 'package_identity_mismatch', $result->code() );
			self::assertSame( 0, $lock->acquire_calls );
			self::assertSame( 0, $executor->install_calls );
			self::assertSame( 0, $acquisition->handoff_calls );
			self::assertSame( 1, $acquisition->discard_calls );
		}
	}

	public function test_install_intent_nonce_changes_and_invalid_intent_refuses_before_provider_reads(): void {
		$facade = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor() );
		$manual = $facade->nonce_action( 'install', 'plugin', 'example/example.php' );
		self::assertNotSame( $manual, $facade->nonce_action( 'install', 'plugin', 'example/example.php', DeploymentPolicy::DISABLED ) );
		self::assertNotSame( $manual, $facade->nonce_action( 'install', 'plugin', 'example/example.php', DeploymentPolicy::AUTOMATIC ) );
		self::assertNotSame(
			$facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::MANUAL ),
			$facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::DISABLED )
		);
		self::assertNotSame(
			$facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::MANUAL ),
			$facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::AUTOMATIC )
		);
		self::assertNotSame(
			$facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::DISABLED ),
			$facade->nonce_action( 'install', 'plugin', null, DeploymentPolicy::AUTOMATIC )
		);
		self::assertNotSame( $manual, $facade->nonce_action( 'install', 'plugin', 'other/other.php' ) );
		$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', '../bad.php', DeploymentPolicy::DISABLED );
		self::assertSame( 'forbidden', $result->code() );
		self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls );
		self::assertSame( 0, ProspectiveRepositoryProvider::$acquisition_calls );
		$this->expectException( \InvalidArgumentException::class );
		$facade->nonce_action( 'inspect', 'plugin', 'example/example.php', DeploymentPolicy::DISABLED );
	}

	public function test_prospective_install_persists_disabled_and_automatic_policies_with_null_identifier_and_rejects_mismatched_policy_nonce(): void {
		foreach ( array( DeploymentPolicy::DISABLED, DeploymentPolicy::AUTOMATIC ) as $policy ) {
			$plugins         = new ProspectivePluginRepository();
			$executor        = new ProspectiveExecutor();
			$expected_action = '';
			$facade          = $this->facade(
				$plugins,
				$executor,
				verify_nonce: static function ( string $nonce, string $action ) use ( &$expected_action ): bool {
					return 'valid-nonce' === $nonce && $action === $expected_action;
				}
			);
			$expected_action = $facade->nonce_action( 'install', 'plugin', null, $policy );
			$this->set_ready_release();
			$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', null, $policy );
			self::assertTrue( $result->successful(), $policy->value );
			self::assertSame( 'installed', $result->code(), $policy->value );
			self::assertSame( $policy, $plugins->adopted_package?->get_deployment_policy() );
			self::assertSame( 1, $executor->install_calls );

			// Submitting the nonce minted for $policy under a different policy is refused before provider reads.
			$other_policy   = DeploymentPolicy::DISABLED === $policy ? DeploymentPolicy::AUTOMATIC : DeploymentPolicy::DISABLED;
			$resolve_before = ProspectiveRepositoryProvider::$resolve_calls;
			$acquire_before = ProspectiveRepositoryProvider::$acquisition_calls;
			$mismatched     = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', null, $other_policy );
			self::assertSame( 'forbidden', $mismatched->code() );
			self::assertSame( $resolve_before, ProspectiveRepositoryProvider::$resolve_calls );
			self::assertSame( $acquire_before, ProspectiveRepositoryProvider::$acquisition_calls );
		}
	}

	public function test_install_intent_bounds_complete_plugin_identifier(): void {
		$facade = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor() );
		foreach ( array( 195, 255 ) as $length ) {
			$identity = 195 === $length ? str_repeat( 'A', 100 ) . '/' . str_repeat( 'b', 90 ) . '.php' : str_repeat( 'A', 150 ) . '/' . str_repeat( 'b', 100 ) . '.php';
			self::assertSame( $length, strlen( $identity ) );
			self::assertNotSame( '', $facade->nonce_action( 'install', 'plugin', $identity, DeploymentPolicy::MANUAL ) );
		}
		$this->expectException( \InvalidArgumentException::class );
		$facade->nonce_action( 'install', 'plugin', str_repeat( 'A', 151 ) . '/' . str_repeat( 'b', 100 ) . '.php', DeploymentPolicy::MANUAL );
	}

	public function test_changed_install_intent_nonce_refuses_before_repository_resolution(): void {
		$expected_action = '';
		$facade          = $this->facade(
			new ProspectivePluginRepository(),
			new ProspectiveExecutor(),
			verify_nonce: static function ( string $nonce, string $action ) use ( &$expected_action ): bool {
				return 'valid-nonce' === $nonce && $action === $expected_action;
			}
		);
		$expected_action = $facade->nonce_action( 'install', 'plugin', 'example/example.php', DeploymentPolicy::DISABLED );
		foreach ( array( array( 'other/other.php', DeploymentPolicy::DISABLED ), array( 'example/example.php', DeploymentPolicy::MANUAL ) ) as [$identifier, $policy] ) {
			$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', $identifier, $policy );
			self::assertSame( 'forbidden', $result->code() );
		}
		self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls );
		self::assertSame( 0, ProspectiveRepositoryProvider::$acquisition_calls );
	}

	public function test_install_refuses_without_reclaiming_or_releasing_held_updater_lock(): void {
		$plugins         = new ProspectivePluginRepository();
		$executor        = new ProspectiveExecutor();
		$lock            = new ProspectiveUpdaterLock();
		$lock->lock_held = true;
		$facade          = $this->facade( $plugins, $executor, updater_lock: $lock );
		$this->set_ready_release();
		self::assertNotNull( $this->acquisition );

		$result = $facade->install(
			'plugin',
			$this->repository_request(),
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			'valid-nonce'
		);

		self::assertFalse( $result->successful() );
		self::assertSame( 'install_failed', $result->code() );
		self::assertSame( 1, $lock->acquire_calls );
		self::assertSame( 0, $lock->reclaim_calls );
		self::assertTrue( $lock->lock_held );
		self::assertSame( 0, $lock->release_calls );
		self::assertSame( 0, $this->acquisition->handoff_calls );
		self::assertSame( 1, $this->acquisition->discard_calls );
		self::assertSame( 0, $executor->install_calls );
	}

	public function test_install_reclaims_expired_updater_lock(): void {
		$plugins                 = new ProspectivePluginRepository();
		$executor                = new ProspectiveExecutor();
		$lock                    = new ProspectiveUpdaterLock();
		$lock->expired_lock_held = true;
		$facade                  = $this->facade( $plugins, $executor, updater_lock: $lock );
		$this->set_ready_release();

		$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );

		self::assertTrue( $result->successful() );
		self::assertSame( 'installed', $result->code() );
		self::assertSame( 1, $lock->reclaim_calls );
		self::assertFalse( $lock->expired_lock_held );
		self::assertSame( 1, $executor->install_calls );
		self::assertSame( 1, $lock->release_calls );
	}

	public function test_install_refuses_when_handoff_replaces_updater_lock(): void {
		$plugins                    = new ProspectivePluginRepository();
		$executor                   = new ProspectiveExecutor();
		$lock                       = new ProspectiveUpdaterLock();
		$lock->strict_release_token = true;
		$facade                     = $this->facade( $plugins, $executor, updater_lock: $lock, provider: new ProspectiveRepositoryProvider( 'bb' ) );
		$this->set_ready_release();
		self::assertNotNull( $this->acquisition );
		$this->acquisition->on_handoff = static function () use ( $lock ): void {
			$lock->active_token = '1700009999';
		};

		$request = array(
			'provider'      => 'bb',
			'repository'    => 'owner/example',
			'credential_id' => '',
			'branch'        => 'main',
		);
		$result  = $facade->install( 'plugin', $request, '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );

		self::assertFalse( $result->successful() );
		self::assertSame( 'installation_cleanup_failed', $result->code() );
		self::assertSame( array(), Recorder::fired() );
		self::assertSame( 1, $this->acquisition->handoff_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 1, $lock->release_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
		self::assertSame( '1700009999', $lock->current_token() );
	}







	/** @return iterable<string, array{string, 'stable'|'prerelease'}> */
	public static function production_release_channels(): iterable {
		yield 'Preview plugin' => array( 'plugin', 'prerelease' );
		yield 'Preview theme' => array( 'theme', 'prerelease' );
		yield 'Stable plugin' => array( 'plugin', 'stable' );
		yield 'Stable theme' => array( 'theme', 'stable' );
	}

	/**
	 * Published releases (Stable and Preview) are never paused by PackageSourceGate on production sites.
	 *
	 * @param 'stable'|'prerelease' $channel
	 */
	#[DataProvider( 'production_release_channels' )]
	public function test_production_site_allows_both_stable_and_preview_prospective_installs( string $type, string $channel ): void {
		$plugins   = new ProspectivePluginRepository();
		$executor  = new ProspectiveExecutor();
		$lock      = new ProspectiveUpdaterLock();
		$adoptions = 0;
		$themes    = $this->themes_installed_by( $executor, $adoptions );
		$facade    = $this->facade( $plugins, $executor, updater_lock: $lock, themes: $themes );
		$this->set_ready_release( 'theme' === $type ? 'style.css' : 'example.php' );
		self::assertNotNull( $this->acquisition );
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
		try {
			$result = $facade->install( $type, $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, $channel, 'valid-nonce' );
		} finally {
			unset( $GLOBALS['ran_booster_test_environment_type'], $GLOBALS['ran_booster_test_home_url'] );
		}

		self::assertSame( 'installed', $result->code() );
		self::assertSame( 1, $this->acquisition->handoff_calls );
		self::assertSame( 1, $executor->install_calls );
		self::assertSame( 1, $plugins->adoption_calls + $adoptions );
		self::assertSame( 1, $lock->release_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
	}

	/** @return iterable<string, array{string, bool, string, string}> */
	public static function local_install_conflicts(): iterable {
		yield 'Booster folder in another case' => array( 'booster_folder', false, 'package_already_exists', 'self_update_blocked' );
		yield 'occupied folder' => array( 'destination', false, 'package_already_exists', 'destination_exists' );
		yield 'occupied folder during handoff' => array( 'destination', true, 'package_already_exists', 'destination_exists' );
		yield 'unresolved deployment' => array( 'attempt', false, 'operation_in_progress', 'unresolved_deployment' );
		yield 'unresolved deployment during handoff' => array( 'attempt', true, 'operation_in_progress', 'unresolved_deployment' );
	}

	#[DataProvider( 'local_install_conflicts' )]
	public function test_a_local_conflict_refuses_the_install_before_wordpress( string $conflict, bool $during_handoff, string $code, string $event ): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$lock     = new ProspectiveUpdaterLock();
		$blocked  = ! $during_handoff;
		$checked  = array();
		$check    = static function ( string $kind ) use ( $conflict, &$blocked, &$checked ): \Closure {
			return static function ( string $type, string $target ) use ( $kind, $conflict, &$blocked, &$checked ): bool {
				$checked[ $kind ] = array( $type, $target );
				return $conflict === $kind && $blocked;
			};
		};
		$facade   = $this->facade( $plugins, $executor, updater_lock: $lock, unresolved_attempt: $check( 'attempt' ), destination_exists: $check( 'destination' ) );
		$this->set_ready_release( 'booster_folder' === $conflict ? 'ran-booster.php' : 'example.php', 'booster_folder' === $conflict ? 'RAN-Booster' : 'example' );
		self::assertNotNull( $this->acquisition );
		$this->acquisition->on_handoff = static function () use ( &$blocked ): void {
			$blocked = true;
		};

		$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );

		self::assertSame( $code, $result->code() );
		self::assertSame( $during_handoff ? 1 : 0, $this->acquisition->handoff_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertSame( 1, $lock->release_calls );
		self::assertFileDoesNotExist( (string) $this->artifact_path );
		self::assertContains( '[ran-booster] prospective release install refused {"step":"prospective_release_admission","operation":"plugin","outcome_code":"' . $code . '","event":"' . $event . '"}', $this->captured_log_lines() );
		if ( 'booster_folder' !== $conflict ) {
			// The folder check reads the package root; the attempt check reads the full plugin identifier.
			self::assertSame( array( 'plugin', 'example' ), $checked['destination'] );
			self::assertSame( array( 'plugin', 'example/example.php' ), $checked['attempt'] ?? array( 'plugin', 'example/example.php' ) );
		}
	}

	public function test_a_facade_built_without_an_attempt_check_refuses_every_install(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$lock     = new ProspectiveUpdaterLock();
		$facade   = $this->facade( $plugins, $executor, updater_lock: $lock, attempt_check: false );
		$this->set_ready_release();
		self::assertNotNull( $this->acquisition );

		$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );

		self::assertSame( 'operation_in_progress', $result->code() );
		self::assertSame( 0, $this->acquisition->handoff_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 1, $lock->release_calls );
	}

	public function test_active_maintenance_refuses_prospective_install_before_and_during_handoff(): void {
		foreach ( array( false, true ) as $during_handoff ) {
			$maintenance = sys_get_temp_dir() . '/ran-booster-prospective-maint-' . bin2hex( random_bytes( 6 ) );
			if ( ! $during_handoff ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable maintenance fixture owned by this test.
				file_put_contents( $maintenance, '<?php $upgrading = time();' );
			}
			try {
				$plugins  = new ProspectivePluginRepository();
				$executor = new ProspectiveExecutor();
				$lock     = new ProspectiveUpdaterLock();
				$facade   = $this->facade( $plugins, $executor, updater_lock: $lock, maintenance_path: $maintenance );
				$this->set_ready_release();
				self::assertNotNull( $this->acquisition );
				if ( $during_handoff ) {
					$this->acquisition->on_handoff = static function () use ( $maintenance ): void {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Simulate a maintenance file created during foreign handoff.
						file_put_contents( $maintenance, '<?php $upgrading = time();' );
					};
				}

				$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );

				self::assertFalse( $result->successful() );
				self::assertSame( 'operation_in_progress', $result->code() );
				self::assertSame( $during_handoff ? 1 : 0, $this->acquisition->handoff_calls );
				self::assertSame( 0, $executor->install_calls );
				self::assertSame( 0, $plugins->adoption_calls );
				self::assertSame( 1, $lock->release_calls );
				self::assertFileDoesNotExist( (string) $this->artifact_path );
				self::assertContains( '[ran-booster] prospective release install refused {"step":"prospective_release_admission","operation":"plugin","outcome_code":"operation_in_progress","event":"maintenance_active"}', $this->captured_log_lines() );
			} finally {
				if ( file_exists( $maintenance ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the disposable maintenance fixture owned by this test.
					unlink( $maintenance );
				}
			}
		}
	}

	/** A partial write that ends in a throw still clears the cache, so the rest of the request reads the disk. */
	public function test_the_package_cache_is_cleared_when_the_executor_throws(): void {
		$plugins              = new ProspectivePluginRepository();
		$executor             = new ProspectiveExecutor();
		$executor->on_install = static function (): void {
			throw new RuntimeException( 'The upgrader stopped after writing files.' );
		};
		$cleared              = array();
		$GLOBALS['ran_booster_prospective_cache_cleaned'] = static function ( string $type, bool $clear_update_cache ) use ( &$cleared ): void {
			$cleared[] = array( $type, $clear_update_cache );
		};
		$facade = $this->facade( $plugins, $executor );
		$this->set_ready_release();
		try {
			$result = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
		} finally {
			unset( $GLOBALS['ran_booster_prospective_cache_cleaned'] );
		}

		self::assertSame( 'install_failed', $result->code() );
		self::assertSame( array( array( 'plugin', false ) ), $cleared );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	/** @return iterable<string, array{string}> */
	public static function package_types(): iterable {
		yield 'plugin' => array( 'plugin' );
		yield 'theme' => array( 'theme' );
	}

	/** WordPress keeps its package list when an install fails, so a partly written package must not read as absent. */
	#[DataProvider( 'package_types' )]
	public function test_a_failed_install_reads_installed_state_after_clearing_the_package_cache( string $type ): void {
		$plugins                  = new ProspectivePluginRepository();
		$executor                 = new ProspectiveExecutor();
		$executor->mark_installed = false;
		$executor->result         = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED );
		$cleaned                  = false;
		$themes                   = $this->createStub( ThemeRepository::class );
		$theme                    = $this->createPartialMock( \RAN\Theme::class, array( 'get_identifier', 'get_version' ) );
		$theme->method( 'get_identifier' )->willReturn( 'example' );
		$theme->method( 'get_version' )->willReturn( '1.2.3' );
		$themes->method( 'is_installed' )->willReturnCallback(
			static function () use ( &$cleaned ): bool {
				return $cleaned;
			}
		);
		$themes->method( 'has_management_record' )->willReturn( false );
		$themes->method( 'installed_theme_from_stylesheet' )->willReturn( $theme );
		// The cached list still says absent after WordPress wrote files; only a cleared cache sees them.
		$GLOBALS['ran_booster_prospective_cache_cleaned'] = static function ( string $cleared, bool $clear_update_cache ) use ( $type, $plugins, &$cleaned ): void {
			self::assertSame( $type, $cleared );
			// Clearing the update cache too would drop update offers for every other package.
			self::assertFalse( $clear_update_cache );
			$cleaned            = true;
			$plugins->installed = true;
		};
		$facade = $this->facade( $plugins, $executor, themes: $themes );
		$this->set_ready_release( 'theme' === $type ? 'style.css' : 'example.php' );
		try {
			$result = $facade->install( $type, $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
		} finally {
			unset( $GLOBALS['ran_booster_prospective_cache_cleaned'] );
		}

		self::assertTrue( $cleaned );
		self::assertSame( 1, $executor->install_calls );
		self::assertSame( 'installed_but_unmanaged', $result->code() );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	/** A theme repository whose target appears once the executor runs, counting release adoptions. */
	private function themes_installed_by( ProspectiveExecutor $executor, int &$adoptions ): ThemeRepository {
		$themes = $this->createStub( ThemeRepository::class );
		$theme  = $this->createPartialMock( \RAN\Theme::class, array( 'get_identifier', 'get_version' ) );
		$theme->method( 'get_identifier' )->willReturn( 'example' );
		$theme->method( 'get_version' )->willReturn( '1.2.3' );
		$themes->method( 'is_installed' )->willReturnCallback( static fn (): bool => $executor->install_calls > 0 );
		$themes->method( 'has_management_record' )->willReturn( false );
		$themes->method( 'installed_theme_from_stylesheet' )->willReturn( $theme );
		$themes->method( 'adopt_release' )->willReturnCallback(
			static function () use ( &$adoptions ): PackageMutationResult {
				++$adoptions;
				return PackageMutationResult::changed( PackageStorageOperation::INSERT );
			}
		);
		return $themes;
	}

	private function set_ready_release( string $main_file = 'example.php', string $root = 'example', string $version = '1.2.3' ): void {
		$artifact_path = tempnam( sys_get_temp_dir(), 'ran-booster-prospective-' );
		if ( false === $artifact_path ) {
			throw new RuntimeException( 'The test release artifact could not be created.' );
		}
		$this->artifact_path = $artifact_path;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only temporary artifact.
		file_put_contents( $this->artifact_path, 'verified-release-archive' );
		$this->acquisition                          = new ProspectiveRepositoryReleaseArtifact(
			$this->artifact_path,
			$version,
			str_repeat( 'a', 40 ),
			$root,
			$main_file
		);
		ProspectiveRepositoryProvider::$acquisition = $this->acquisition;
	}

	/** @param RepositoryProvider|iterable<RepositoryProvider>|null $provider */
	private function facade(
		ProspectivePluginRepository $plugins,
		ProspectiveExecutor $executor,
		int $user_id = 7,
		?ProspectiveUpdaterLock $updater_lock = null,
		RepositoryProvider|iterable|null $provider = null,
		?RepositorySourceGuard $source_guard = null,
		?ThemeRepository $themes = null,
		?\Closure $verify_nonce = null,
		?\Closure $unresolved_attempt = null,
		?\Closure $destination_exists = null,
		bool $attempt_check = true,
		?\Closure $connect_facts = null,
		?\Closure $update_record = null,
		?string $maintenance_path = null,
		?ActivityStore $activity = null,
		bool $use_default_destination_probe = false
	): NativeProspectiveReleaseFacade {
		$providers         = null === $provider
			? array( new ProspectiveRepositoryProvider() )
			: ( $provider instanceof RepositoryProvider ? array( $provider ) : $provider );
		$registry          = new ProviderRegistry( $providers );
		$resolver          = new PackageRepositoryRequestResolver( $registry );
		$executor->plugins = $plugins;
		$source_guard    ??= $this->source_guard();

		return new NativeProspectiveReleaseFacade(
			$resolver,
			$executor,
			$plugins,
			$themes ?? new ProspectiveThemeRepository(),
			$updater_lock ?? new ProspectiveUpdaterLock(),
			$registry,
			static fn ( string $type ): bool => in_array( $type, array( 'plugin', 'theme' ), true ),
			$verify_nonce ?? static fn ( string $nonce, string $action ): bool => 'valid-nonce' === $nonce
					&& str_starts_with( $action, 'ran-booster-prospective-release-' ),
			static fn (): int => $user_id,
			$source_guard,
			$attempt_check ? ( $unresolved_attempt ?? static fn (): bool => false ) : null,
			$use_default_destination_probe ? null : ( $destination_exists ?? static fn (): bool => false ),
			$connect_facts,
			$update_record,
			$maintenance_path,
			$activity
		);
	}

	public function test_typed_internal_operations_execute_without_csrf_nonce_while_public_facade_refuses_unauthorized_requests(): void {
		$this->set_ready_release();
		$plugins           = new ProspectivePluginRepository();
		$executor          = new ProspectiveExecutor();
		$executor->plugins = $plugins;
		$provider          = new ProspectiveRepositoryProvider(
			candidate_list: new RepositoryReleaseCandidateList(
				array( new RepositoryReleaseCandidate( '42', 'v1.2.3', '1.2.3', false, '2026-08-17T12:00:00Z', array( 'example-1.2.3.zip' ) ) )
			),
			repository_id: "opaque\\id'42"
		);
		$registry          = new ProviderRegistry( array( $provider ) );
		$actor_allowed     = false;
		$facade            = new NativeProspectiveReleaseFacade(
			new PackageRepositoryRequestResolver( $registry ),
			$executor,
			$plugins,
			new ProspectiveThemeRepository(),
			new ProspectiveUpdaterLock(),
			$registry,
			can_manage: static function () use ( &$actor_allowed ): bool {
				return $actor_allowed;
			},
			verify_nonce: static fn (): bool => false,
			current_user_id: static fn (): int => 7,
			source_guard: $this->source_guard(),
			unresolved_attempt: static fn (): bool => false,
			destination_exists: static fn (): bool => false
		);

		$public_request = array(
			'provider'               => 'gh',
			'repository'             => "owner\\\\team/repo\\'name",
			'provider_repository_id' => "opaque\\\\id\\'42",
		);
		// Unauthorized actors (can_manage = false) are refused on BOTH public and typed internal methods.
		self::assertSame( 'forbidden', $facade->list_candidates( 'plugin', $public_request, 'stable', '' )->code() );
		self::assertSame( 'forbidden', $facade->inspect( 'plugin', $public_request, '42', 'v1.2.3', 'stable', 'invalid-nonce' )->code() );
		self::assertSame( 'forbidden', $facade->install( 'plugin', $public_request, '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'invalid-nonce' )->code() );
		self::assertSame( 'forbidden', $facade->list_candidates_for_repository( 'plugin', 'gh', "owner\\team/repo'name", 'stable', null, "opaque\\id'42" )->code() );
		self::assertSame( 'forbidden', $facade->inspect_for_repository( 'plugin', 'gh', "owner\\team/repo'name", '42', 'v1.2.3', 'stable', null, "opaque\\id'42" )->code() );
		self::assertSame( 'forbidden', $facade->install_for_repository( 'plugin', 'gh', "owner\\team/repo'name", '42', 'v1.2.3', self::FINGERPRINT, 'stable', null, "opaque\\id'42", 'example/example.php', DeploymentPolicy::DISABLED )->code() );
		self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );

		// Even with an authorized actor, public add-on calls still require a valid CSRF nonce.
		$actor_allowed = true;
		self::assertSame( 'forbidden', $facade->list_candidates( 'plugin', $public_request, 'stable', '' )->code() );
		self::assertSame( 'forbidden', $facade->inspect( 'plugin', $public_request, '42', 'v1.2.3', 'stable', 'invalid-nonce' )->code() );
		self::assertSame( 'forbidden', $facade->install( 'plugin', $public_request, '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'invalid-nonce' )->code() );
		self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls );

		// Credentialed typed internal calls still enforce CredentialAuthority::held() (#1329).
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		try {
			self::assertSame( 'forbidden', $facade->list_candidates_for_repository( 'plugin', 'gh', "owner\\team/repo'name", 'stable', 'saved-profile', "opaque\\id'42" )->code() );
			self::assertSame( 'forbidden', $facade->inspect_for_repository( 'plugin', 'gh', "owner\\team/repo'name", '42', 'v1.2.3', 'stable', 'saved-profile', "opaque\\id'42" )->code() );
			self::assertSame( 'forbidden', $facade->install_for_repository( 'plugin', 'gh', "owner\\team/repo'name", '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'saved-profile', "opaque\\id'42", 'example/example.php', DeploymentPolicy::DISABLED )->code() );
			self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
		}

		// Authorized typed internal entrypoints operate on normalized values without minting/verifying a CSRF nonce.
		$listed = $facade->list_candidates_for_repository( 'plugin', 'gh', "owner\\team/repo'name", 'stable', null, "opaque\\id'42" );
		self::assertTrue( $listed->successful() );
		self::assertSame( '42', $listed->data()['candidates'][0]['release_id'] ?? null );

		$inspected = $facade->inspect_for_repository( 'plugin', 'gh', "owner\\team/repo'name", '42', 'v1.2.3', 'stable', null, "opaque\\id'42" );
		self::assertTrue( $inspected->successful() );
		self::assertSame( self::FINGERPRINT, $inspected->data()['fingerprint'] ?? null );

		$installed = $facade->install_for_repository(
			'plugin',
			'gh',
			"owner\\team/repo'name",
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			null,
			"opaque\\id'42",
			'example/example.php',
			DeploymentPolicy::DISABLED
		);
		self::assertTrue( $installed->successful() );
		self::assertSame( 'installed', $installed->code() );
		self::assertSame( 1, $executor->install_calls );
		self::assertSame( 1, $plugins->adoption_calls );
		self::assertSame( DeploymentPolicy::DISABLED, $plugins->adopted_package?->get_deployment_policy() );
	}

	public function test_typed_internal_install_refuses_when_repository_identity_or_fingerprint_changes(): void {
		$plugins  = new ProspectivePluginRepository();
		$executor = new ProspectiveExecutor();
		$provider = new ProspectiveRepositoryProvider( repository_id: 'repo-current' );
		$facade   = $this->facade( $plugins, $executor, provider: $provider );

		// Stale provider repository identity is refused before acquisition or filesystem mutation.
		$stale_repo = $facade->install_for_repository(
			'plugin',
			'gh',
			'owner/example',
			'42',
			'v1.2.3',
			self::FINGERPRINT,
			'stable',
			null,
			'repo-reviewed',
			'example/example.php',
			DeploymentPolicy::DISABLED
		);
		self::assertFalse( $stale_repo->successful() );
		self::assertSame( 'install_failed', $stale_repo->code() );
		self::assertSame( 0, ProspectiveRepositoryProvider::$acquisition_calls );
		self::assertSame( 0, $executor->install_calls );

		// Changed fingerprint is rejected by acquisition before any Core install or adoption.
		ProspectiveRepositoryProvider::$acquisition = RepositoryReleaseAcquisitionRejected::changed();
		$changed_fingerprint                        = $facade->install_for_repository(
			'plugin',
			'gh',
			'owner/example',
			'42',
			'v1.2.3',
			'v2:' . str_repeat( 'b', 64 ),
			'stable',
			null,
			'repo-current',
			'example/example.php',
			DeploymentPolicy::DISABLED
		);
		self::assertFalse( $changed_fingerprint->successful() );
		self::assertSame( 'release_changed', $changed_fingerprint->code() );
		self::assertSame( 0, $executor->install_calls );
		self::assertSame( 0, $plugins->adoption_calls );
	}

	public function test_releases_connect_inspect_reports_connect_state_older_flag_and_refusals(): void {
		require_once dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/src/Contract/ReleaseVersion.php';
		$plugins            = new ProspectivePluginRepository();
		$plugins->installed = true;
		$executor           = new ProspectiveExecutor();
		$facts              = array(
			'update_uri'   => 'https://github.com/owner/example',
			'version'      => '1.0.0',
			'working_copy' => false,
		);
		$update_record      = false;
		$facade             = $this->facade(
			$plugins,
			$executor,
			connect_facts: static function () use ( &$facts ): array {
				return $facts;
			},
			update_record: static function () use ( &$update_record ): mixed {
				return $update_record;
			}
		);

		$newer = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce', 'example/example.php' );
		self::assertTrue( $newer->successful() );
		self::assertSame( 'release_ready', $newer->code() );
		self::assertFalse( $newer->data()['working_copy'] ?? null );
		self::assertFalse( $newer->data()['is_older'] ?? null );
		self::assertSame( '1.0.0', $newer->data()['installed_version'] ?? null );

		// Older release version sets is_older = true.
		$facts['version'] = '2.0.0';
		$older            = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce', 'example/example.php' );
		self::assertTrue( $older->successful() );
		self::assertTrue( $older->data()['is_older'] ?? null );
		self::assertSame( '2.0.0', $older->data()['installed_version'] ?? null );

		// Folder / main-file mismatch is refused with connect_folder_mismatch.
		$mismatch = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce', 'other/other.php' );
		self::assertFalse( $mismatch->successful() );
		self::assertSame( 'release_invalid', $mismatch->code() );
		self::assertSame( 'connect_folder_mismatch', $mismatch->data()['rejection_reason'] ?? null );

		// WordPress.org-listed installed package is refused with connect_ineligible before provider inspection.
		$before_inspects = ProspectiveRepositoryProvider::$inspection_calls;
		$update_record   = (object) array(
			'response' => array(
				'example/example.php' => (object) array( 'plugin' => 'example/example.php' ),
			),
		);
		$wporg           = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce', 'example/example.php' );
		self::assertFalse( $wporg->successful() );
		self::assertSame( 'connect_ineligible', $wporg->code() );
		self::assertSame( $before_inspects, ProspectiveRepositoryProvider::$inspection_calls );

		// Already-managed package is refused with package_already_exists.
		$update_record    = false;
		$plugins->managed = true;
		$managed          = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce', 'example/example.php' );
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
		require_once dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/src/Contract/ReleaseVersion.php';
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
			'valid-nonce',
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
			self::assertSame( 'releases', $fired[0]['source'] );
			self::assertSame( 'v1.2.3', $fired[0]['release_tag'] );
		} else {
			self::assertSame( 1, $theme_adoptions );
			self::assertSame( $policy, $adopted_theme_policy );
			self::assertSame( PackageSource::RELEASE_ASSET, $adopted_theme_source );
			self::assertSame( 1, $adopted_theme_revision );
		}
	}

	public function test_releases_connect_enforces_replace_consent_and_older_backup_confirmation(): void {
		require_once dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/src/Contract/ReleaseVersion.php';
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
			'valid-nonce',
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
			'valid-nonce',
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
			'valid-nonce',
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
			'valid-nonce',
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
		require_once dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/src/Contract/ReleaseVersion.php';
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
			'valid-nonce',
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
			'valid-nonce',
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
				'valid-nonce',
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
			'valid-nonce',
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
			'valid-nonce',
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
		require_once dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/src/Contract/ReleaseVersion.php';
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
				'valid-nonce',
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
		require_once dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/src/Contract/ReleaseVersion.php';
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
		$mismatch           = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', 'example/example.php', DeploymentPolicy::MANUAL, true, false, true );
		self::assertSame( 'package_identity_mismatch', $mismatch->code() );
		self::assertSame( 0, $executor->update_calls );

		// 2. Executor failure leaves package unmanaged.
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$executor->result = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED, 'copy_failed' );
		$exec_fail        = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', 'example/example.php', DeploymentPolicy::MANUAL, true, false, true );
		self::assertSame( 'installed_but_unmanaged', $exec_fail->code() );
		self::assertSame( 0, $plugins->adoption_calls );
		self::assertCount( 0, Recorder::fired() );

		// 3. Post-update version mismatch returns installed_but_unmanaged.
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$executor->result           = CorePackageExecutionResult::succeeded();
		$executor->update_version   = false;
		$plugins->installed_version = '1.0.0';
		$version_fail               = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', 'example/example.php', DeploymentPolicy::MANUAL, true, false, true );
		self::assertSame( 'installed_but_unmanaged', $version_fail->code() );
		self::assertSame( 0, $plugins->adoption_calls );

		// 4. Activation drift during update returns installed_but_unmanaged.
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$executor->update_version                                     = true;
		$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array( 'example/example.php' );
		$executor->on_update = static function (): void {
			$GLOBALS['ran_booster_prospective_options']['active_plugins'] = array();
		};
		$active_fail         = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', 'example/example.php', DeploymentPolicy::MANUAL, true, false, true );
		self::assertSame( 'installed_but_unmanaged', $active_fail->code() );
		self::assertSame( 0, $plugins->adoption_calls );
		$executor->on_update = null;

		// 5. Missing package after update returns management_state_uncertain.
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$executor->on_update = static function () use ( $plugins ): void {
			$plugins->installed = false;
		};
		$missing_fail        = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', 'example/example.php', DeploymentPolicy::MANUAL, true, false, true );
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
		$adopt_fail               = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', 'example/example.php', DeploymentPolicy::MANUAL, true, false, true );
		self::assertSame( 'installed_but_unmanaged', $adopt_fail->code() );
		self::assertCount( 0, Recorder::fired() );

		// 7. Lock release failure returns installation_cleanup_failed and does NOT announce.
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$plugins->adoption_result     = PackageMutationResult::changed( PackageStorageOperation::INSERT );
		$failing_lock                 = new ProspectiveUpdaterLock();
		$failing_lock->release_result = false;
		$cleanup_facade               = $this->facade( $plugins, $executor, updater_lock: $failing_lock, connect_facts: $facts, update_record: static fn (): bool => false );
		$cleanup_fail                 = $cleanup_facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', 'example/example.php', DeploymentPolicy::MANUAL, true, false, true );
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
		$bad_policy_inspect = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce', 'example/example.php', DeploymentPolicy::MANUAL );
		self::assertFalse( $bad_policy_inspect->successful() );
		self::assertSame( 'working_copy_policy_required', $bad_policy_inspect->code() );

		// Inspect refuses missing or false installed Update URI on working copy.
		$facts['update_uri'] = '';
		$missing_uri_inspect = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce', 'example/example.php', DeploymentPolicy::DISABLED );
		self::assertSame( 'installed_update_uri_missing', $missing_uri_inspect->data()['rejection_reason'] ?? null );

		$facts['update_uri'] = 'false';
		$false_uri_inspect   = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce', 'example/example.php', DeploymentPolicy::DISABLED );
		self::assertSame( 'installed_update_uri_mismatch', $false_uri_inspect->data()['rejection_reason'] ?? null );

		$facts['update_uri']  = 'https://github.com/owner/other';
		$mismatch_uri_inspect = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce', 'example/example.php', DeploymentPolicy::DISABLED );
		self::assertSame( 'connect_ineligible', $mismatch_uri_inspect->code() );

		// Inspect succeeds with matching disk Update URI + DISABLED; working copy never flags is_older.
		$facts['update_uri'] = 'https://github.com/owner/example';
		$ok_inspect          = $facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'stable', 'valid-nonce', 'example/example.php', DeploymentPolicy::DISABLED );
		self::assertTrue( $ok_inspect->successful() );
		self::assertTrue( $ok_inspect->data()['working_copy'] ?? null );
		self::assertFalse( $ok_inspect->data()['is_older'] ?? null );

		// Install refuses non-DISABLED policy on working copy before acquisition or lock.
		$this->set_ready_release( 'example.php', 'example', '1.2.3' );
		$bad_policy_install = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', 'example/example.php', DeploymentPolicy::AUTOMATIC, true, false, false );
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
			'valid-nonce',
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
		self::assertSame( 0, $this->acquisition->handoff_calls, 'Working-copy link-only must not claim/write the ZIP.' );
		self::assertGreaterThanOrEqual( 1, $this->acquisition->discard_calls );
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

	public function test_prospective_release_install_records_one_package_aware_activity_row_and_classifies_failures(): void {
		$connection                              = new \RAN\Tests\Activity\ActivityConnection();
		$activity                                = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			// 1. Fresh install succeeds: one package.install row, zero duplicate adoption rows.
			$plugins  = new ProspectivePluginRepository();
			$executor = new ProspectiveExecutor();
			$facade   = $this->facade( $plugins, $executor, activity: $activity );
			$this->set_ready_release();
			$installed = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertTrue( $installed->successful() );
			self::assertSame( 'installed', $installed->code() );

			// 2. Installed-but-unmanaged records unconfirmed incomplete stage.
			$partial_plugins                  = new ProspectivePluginRepository();
			$partial_plugins->adoption_result = PackageMutationResult::failed( PackageStorageOperation::INSERT, 'ran_booster_storage_write_failed', 'Write failed.' );
			$partial_facade                   = $this->facade( $partial_plugins, new ProspectiveExecutor(), activity: $activity );
			$this->set_ready_release();
			$partial = $partial_facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertSame( 'installed_but_unmanaged', $partial->code() );

			// 3. WordPress install failure records failed/upgrader_failed.
			$failed_executor                 = new ProspectiveExecutor();
			$failed_executor->mark_installed = false;
			$failed_executor->result         = CorePackageExecutionResult::failed( CorePackageExecutionFailure::WORDPRESS_FAILED );
			$failed_facade                   = $this->facade( new ProspectivePluginRepository(), $failed_executor, activity: $activity );
			$this->set_ready_release();
			$failed = $failed_facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertSame( 'wordpress_failed', $failed->code() );

			// 4. Existing target refusal records rejected/package_already_exists.
			$existing_plugins            = new ProspectivePluginRepository();
			$existing_plugins->installed = true;
			$existing_facade             = $this->facade( $existing_plugins, new ProspectiveExecutor(), activity: $activity );
			$this->set_ready_release();
			$refused = $existing_facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertSame( 'package_already_exists', $refused->code() );

			// 5. Working-copy connect (link-only) records package.adopt / package_adopted.
			$wc_plugins            = new ProspectivePluginRepository();
			$wc_plugins->installed = true;
			$wc_facade             = $this->facade(
				$wc_plugins,
				new ProspectiveExecutor(),
				connect_facts: static fn (): array => array(
					'update_uri'   => 'https://github.com/owner/example',
					'version'      => '2.0.0',
					'working_copy' => true,
				),
				activity: $activity
			);
			$this->set_ready_release( 'example.php', 'example', '1.2.3' );
			$connected_wc = $wc_facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce', 'example/example.php', DeploymentPolicy::DISABLED, true, false, false );
			self::assertSame( 'connected_unchanged', $connected_wc->code() );

			self::assertCount( 5, $connection->inserted );
			self::assertSame(
				array( 'package.install', 'package.install', 'package.install', 'package.install', 'package.adopt' ),
				array_column( $connection->inserted, 'operation' )
			);
			self::assertSame( array_fill( 0, 5, 'plugin' ), array_column( $connection->inserted, 'subject_type' ) );
			self::assertSame( array_fill( 0, 5, 'example/example.php' ), array_column( $connection->inserted, 'subject_identity' ) );
			self::assertSame( array_fill( 0, 5, 'core' ), array_column( $connection->inserted, 'provenance' ) );

			$completions = array_values( array_filter( $connection->prepared, static fn ( array $p ): bool => str_contains( $p['sql'], 'SET status = %s' ) ) );
			self::assertCount( 4, $completions );
			self::assertSame( array( 'succeeded', 'package_installed' ), array( $completions[0]['args'][0], $completions[0]['args'][1] ) );
			self::assertSame( array( 'failed', 'upgrader_failed' ), array( $completions[1]['args'][0], $completions[1]['args'][1] ) );
			self::assertSame( array( 'rejected', 'package_already_exists' ), array( $completions[2]['args'][0], $completions[2]['args'][1] ) );
			self::assertSame( array( 'succeeded', 'package_adopted' ), array( $completions[3]['args'][0], $completions[3]['args'][1] ) );

			$progress = array_values( array_filter( $connection->prepared, static fn ( array $p ): bool => str_contains( $p['sql'], 'SET stage = %s' ) ) );
			self::assertCount( 1, $progress );
			self::assertSame( 'release_install.unconfirmed', $progress[0]['args'][0] );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	public function test_prospective_release_activity_never_persists_rejected_identity_and_requires_confirmed_lock_release(): void {
		$lock                                    = new ProspectiveUpdaterLock();
		$inner                                   = new \RAN\Tests\Activity\ActivityConnection();
		$lock_released_at_insert                 = array();
		$connection                              = new class( $inner, $lock, $lock_released_at_insert ) extends \RAN\Storage\SchemaConnection implements \RAN\Storage\DeploymentWriteConnection {
			/** @param list<bool> $lock_released_at_insert */
			public function __construct(
				private \RAN\Tests\Activity\ActivityConnection $inner,
				private ProspectiveUpdaterLock $lock,
				public array &$lock_released_at_insert
			) {
			}

			public function prepare( string $query, mixed ...$arguments ): mixed {
				return $this->inner->prepare( $query, ...$arguments );
			}

			public function get_results( string $query ): mixed {
				return $this->inner->get_results( $query );
			}

			public function get_var( string $query ): mixed {
				return $this->inner->get_var( $query );
			}

			public function get_charset_collate(): string {
				return $this->inner->get_charset_collate();
			}

			public function esc_like( string $value ): string {
				return $this->inner->esc_like( $value );
			}

			public function get_row( string $query ): mixed {
				return $this->inner->get_row( $query );
			}

			public function query( string $query ): int|bool {
				return $this->inner->query( $query );
			}

			/** @param array<string, mixed> $data */
			public function insert( string $table, array $data ): mixed {
				$this->lock_released_at_insert[] = null === $this->lock->current_token() && $this->lock->acquire_calls === $this->lock->release_calls;
				return $this->inner->insert( $table, $data );
			}
		};
		$activity                                = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			// 1. Faulty provider returning a credentialed URL as artifact identity must NEVER reach retained Activity.
			$secret_url = 'https://user:ghp_secret1234567890abcdef1234567890abcd@evil.test/pkg.zip';
			$this->set_ready_release();
			self::assertNotNull( $this->acquisition );
			$this->acquisition->identifier_override = $secret_url;
			$facade                                 = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), updater_lock: $lock, activity: $activity );
			$rejected                               = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertFalse( $rejected->successful() );
			self::assertSame( 'package_identity_mismatch', $rejected->code() );
			self::assertCount( 1, $inner->inserted );
			self::assertSame( 'provider', $inner->inserted[0]['subject_type'] );
			self::assertSame( 'gh', $inner->inserted[0]['subject_identity'] );
			$serialized = wp_json_encode( array( $inner->inserted, $inner->prepared ) );
			self::assertIsString( $serialized );
			self::assertStringNotContainsString( 'ghp_secret', $serialized );
			self::assertStringNotContainsString( 'evil.test', $serialized );

			// 2. Confirmed install writes Activity strictly AFTER updater lock release.
			$this->set_ready_release();
			$ok = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertTrue( $ok->successful() );
			self::assertCount( 2, $inner->inserted );
			self::assertSame( array( true, true ), $connection->lock_released_at_insert );

			// 3. Failed (false) and throwing updater lock release MUST suppress Activity writes.
			$lock->release_result = false;
			$this->set_ready_release();
			$lock_false = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertSame( 'installation_cleanup_failed', $lock_false->code() );
			self::assertCount( 2, $inner->inserted, 'False lock release must suppress Activity write.' );

			$lock->release_result   = true;
			$lock->throw_on_release = true;
			$this->set_ready_release();
			$lock_throw = $facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertSame( 'installation_cleanup_failed', $lock_throw->code() );
			self::assertCount( 2, $inner->inserted, 'Throwing lock release must suppress Activity write.' );

			// 4. Artifact cleanup failure WITH confirmed lock release still records release_install.unconfirmed.
			$lock->throw_on_release      = false;
			$existing_plugins            = new ProspectivePluginRepository();
			$existing_plugins->installed = true;
			$cleanup_facade              = $this->facade( $existing_plugins, new ProspectiveExecutor(), updater_lock: $lock, activity: $activity );
			$this->set_ready_release();
			self::assertNotNull( $this->acquisition );
			$this->acquisition->discard_result = false;
			$cleanup_failed                    = $cleanup_facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'stable', 'valid-nonce' );
			self::assertSame( 'installation_cleanup_failed', $cleanup_failed->code() );
			self::assertCount( 3, $inner->inserted );
			self::assertSame( array( true, true, true ), $connection->lock_released_at_insert );
			$progress = array_values( array_filter( $inner->prepared, static fn ( array $p ): bool => str_contains( $p['sql'], 'SET stage = %s' ) ) );
			self::assertCount( 1, $progress );
			self::assertSame( 'release_install.unconfirmed', $progress[0]['args'][0] );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	private function source_guard(): RepositorySourceGuard {
		$this->source_guard_database ??= new ProspectiveSourceGuardDatabase();

		return new RepositorySourceGuard( $this->source_guard_database, $this->createStub( Database::class ) );
	}

	/** @return array<string, string> */
	private function repository_request( string $branch = 'main' ): array {
		return array(
			'provider'      => 'gh',
			'repository'    => 'owner/example',
			'credential_id' => '',
			'branch'        => $branch,
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class ProspectiveRepositoryProvider implements RepositoryProvider, RepositoryReleaseCandidateListing, RepositoryReleaseInspector, RepositoryReleaseAcquirer, RepositoryReleaseMetadata, RepositoryReleaseNativeTargets {
	private const EXPECTED_FINGERPRINT = 'v2:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	public static ?\Closure $on_inspect = null;
	/** @var (\Closure(string): (RepositoryReleaseInspection|Throwable))|null Per-type inspection result. */
	public static ?\Closure $inspect_by_type                            = null;
	public static int $resolve_calls                                    = 0;
	public static int $listing_calls                                    = 0;
	public static int $inspection_calls                                 = 0;
	public static int $acquisition_calls                                = 0;
	public static int $metadata_calls                                   = 0;
	public static RepositoryReleaseArtifact|Throwable|null $acquisition = null;

	/** @var array{package_type?: string, repository?: RepositoryReference, release_id?: string, tag?: string, channel?: string} */
	public static array $inspection_input = array();

	/** @var array{package_type?: string, repository?: RepositoryReference, release_id?: string, tag?: string, fingerprint?: string, channel?: string} */
	public static array $acquisition_input = array();

	public function __construct(
		private readonly string $code = 'gh',
		private readonly RepositoryReleaseCandidateList|Throwable|null $candidate_list = null,
		private readonly RepositoryReleaseInspection|Throwable|null $inspection = null,
		private readonly ?Throwable $resolve_failure = null,
		private readonly string $repository_id = '123456789'
	) {
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata(
			ProviderCode::parse( $this->code ),
			'Prospective provider',
			'gh' === $this->code ? 'https://github.com/' : 'https://example.com/',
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

	public function has_registered_native_target( string $package_type, string $installed_identifier ): bool {
		unset( $package_type, $installed_identifier );

		return false;
	}

	public function create_native_target(
		string $package_type,
		RepositoryReference $repository,
		string $metadata_file,
		string $package_root,
		string $installed_identifier,
		string $channel,
		string $deployment_policy
	): RepositoryReleaseNativeTarget {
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

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		++self::$resolve_calls;
		if ( null !== $this->resolve_failure ) {
			throw $this->resolve_failure;
		}

		return new RepositoryDescriptor(
			ProviderCode::parse( $this->code ),
			$request->locator,
			'example',
			$this->repository_id,
			false,
			'main',
			null
		);
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		unset( $request );

		throw new RuntimeException( 'Branch archive preparation is outside this test.' );
	}

	public function list_release_candidates(
		string $package_type,
		RepositoryReference $repository,
		string $channel
	): RepositoryReleaseCandidateList {
		++self::$listing_calls;
		unset( $package_type, $repository, $channel );
		if ( $this->candidate_list instanceof Throwable ) {
			throw $this->candidate_list;
		}

		return $this->candidate_list ?? new RepositoryReleaseCandidateList( array() );
	}

	public function inspect_release(
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $channel
	): RepositoryReleaseInspection {
		++self::$inspection_calls;
		self::$on_inspect?->__invoke();
		self::$inspection_input = array(
			'package_type' => $package_type,
			'repository'   => $repository,
			'release_id'   => $provider_release_id,
			'tag'          => $tag,
			'channel'      => $channel,
		);
		$inspection             = null === self::$inspect_by_type ? $this->inspection : ( self::$inspect_by_type )( $package_type );
		if ( $inspection instanceof Throwable ) {
			throw $inspection;
		}

		return $inspection ?? self::default_inspection( $provider_release_id, $tag );
	}

	public function acquire_release(
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $expected_fingerprint,
		string $channel
	): RepositoryReleaseArtifact {
		++self::$acquisition_calls;
		self::$acquisition_input = array(
			'package_type' => $package_type,
			'repository'   => $repository,
			'release_id'   => $provider_release_id,
			'tag'          => $tag,
			'fingerprint'  => $expected_fingerprint,
			'channel'      => $channel,
		);
		if ( self::$acquisition instanceof Throwable ) {
			throw self::$acquisition;
		}
		if ( self::EXPECTED_FINGERPRINT !== $expected_fingerprint ) {
			throw RepositoryReleaseAcquisitionRejected::invalid_release();
		}
		if ( ! self::$acquisition instanceof RepositoryReleaseArtifact ) {
			throw new RuntimeException( 'Release acquisition fixture is unavailable.' );
		}

		return self::$acquisition;
	}

	public function expected_update_uri( RepositoryReference $repository ): string {
		++self::$metadata_calls;

		return ( 'gh' === $this->code ? 'https://github.com/' : 'https://example.com/' ) . $repository->locator;
	}

	public function release_details_url( RepositoryReference $repository, string $tag ): string {
		++self::$metadata_calls;

		return $this->expected_update_uri_without_tracking( $repository ) . '/releases/tag/' . rawurlencode( $tag );
	}

	public static function default_inspection( string $provider_release_id = '42', string $tag = 'v1.2.3' ): RepositoryReleaseInspection {
		return new RepositoryReleaseInspection(
			$provider_release_id,
			$tag,
			'1.2.3',
			str_repeat( 'a', 40 ),
			'example',
			'example.php',
			'v2:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'
		);
	}

	private function expected_update_uri_without_tracking( RepositoryReference $repository ): string {
		return ( 'gh' === $this->code ? 'https://github.com/' : 'https://example.com/' ) . $repository->locator;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class ProspectiveListingOnlyProvider implements RepositoryProvider, RepositoryReleaseCandidateListing {
	private ProspectiveRepositoryProvider $provider;

	public function __construct( string $code ) {
		$this->provider = new ProspectiveRepositoryProvider( $code );
	}

	public function get_metadata(): ProviderMetadata {
		return $this->provider->get_metadata();
	}

	public function get_provider_diagnostics(): ProviderDiagnostics {
		return $this->provider->get_provider_diagnostics();
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		return $this->provider->resolve_repository( $request );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		return $this->provider->prepare_archive( $request );
	}

	public function list_release_candidates(
		string $package_type,
		RepositoryReference $repository,
		string $channel
	): RepositoryReleaseCandidateList {
		return $this->provider->list_release_candidates( $package_type, $repository, $channel );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class ProspectiveProviderWithoutAcquisition implements RepositoryProvider, RepositoryReleaseCandidateListing, RepositoryReleaseInspector, RepositoryReleaseMetadata {
	private ProspectiveRepositoryProvider $provider;

	public function __construct() {
		$this->provider = new ProspectiveRepositoryProvider();
	}

	public function get_metadata(): ProviderMetadata {
		return $this->provider->get_metadata();
	}

	public function get_provider_diagnostics(): ProviderDiagnostics {
		return $this->provider->get_provider_diagnostics();
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		return $this->provider->resolve_repository( $request );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		return $this->provider->prepare_archive( $request );
	}

	public function list_release_candidates(
		string $package_type,
		RepositoryReference $repository,
		string $channel
	): RepositoryReleaseCandidateList {
		return $this->provider->list_release_candidates( $package_type, $repository, $channel );
	}

	public function inspect_release(
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $channel
	): RepositoryReleaseInspection {
		return $this->provider->inspect_release( $package_type, $repository, $provider_release_id, $tag, $channel );
	}

	public function expected_update_uri( RepositoryReference $repository ): string {
		return $this->provider->expected_update_uri( $repository );
	}

	public function release_details_url( RepositoryReference $repository, string $tag ): string {
		return $this->provider->release_details_url( $repository, $tag );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
abstract class ProspectivePartialReleaseProvider implements RepositoryProvider {
	public int $resolve_calls = 0;

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata(
			ProviderCode::parse( 'gh' ),
			'Partial release provider',
			'https://example.com/',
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
		++$this->resolve_calls;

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
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class ProspectiveAcquisitionOnlyProvider implements RepositoryProvider, RepositoryReleaseAcquirer {
	private ProspectiveRepositoryProvider $provider;

	public function __construct( string $code ) {
		$this->provider = new ProspectiveRepositoryProvider( $code );
	}

	public function get_metadata(): ProviderMetadata {
		return $this->provider->get_metadata();
	}

	public function get_provider_diagnostics(): ProviderDiagnostics {
		return $this->provider->get_provider_diagnostics();
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		return $this->provider->resolve_repository( $request );
	}

	public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
		return $this->provider->prepare_archive( $request );
	}

	public function acquire_release(
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $expected_fingerprint,
		string $channel
	): RepositoryReleaseArtifact {
		return $this->provider->acquire_release( $package_type, $repository, $provider_release_id, $tag, $expected_fingerprint, $channel );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class ProspectiveRepositoryProviderWithoutListing implements RepositoryProvider {

	public int $resolve_calls = 0;

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata(
			ProviderCode::parse( 'gh' ),
			'GitHub without release listing',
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
		++$this->resolve_calls;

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
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class ProspectiveRepositoryReleaseArtifact implements RepositoryReleaseArtifact {
	public ?string $identifier_override = null;
	public int $handoff_calls           = 0;
	public int $discard_calls           = 0;
	public bool $discard_result         = true;
	public ?Throwable $handoff_failure  = null;
	public ?\Closure $on_handoff        = null;
	private bool $handed_off            = false;
	private bool $discarded             = false;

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
		if ( null !== $this->handoff_failure ) {
			throw $this->handoff_failure;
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

	public function provider_commit_id(): string {
		return $this->commit;
	}

	public function package_root(): string {
		return $this->root;
	}

	public function main_file(): string {
		return $this->metadata_file;
	}

	public function identifier( string $package_type ): string {
		if ( null !== $this->identifier_override ) {
			return $this->identifier_override;
		}
		return match ( $package_type ) {
			'plugin' => $this->root . '/' . $this->metadata_file,
			'theme' => $this->root,
			default => throw new RuntimeException( 'The package type is invalid.' ),
		};
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class ProspectiveExecutor extends WordPressCorePackageExecutor {

	public int $install_calls                 = 0;
	public int $update_calls                  = 0;
	public string $package_slug               = '';
	public string $updated_identifier         = '';
	public ?string $subdirectory              = null;
	public ?PreparedPackageArtifact $artifact = null;
	public CorePackageExecutionResult $result;
	public ?\Closure $on_install                 = null;
	public ?\Closure $on_update                  = null;
	public ?ProspectivePluginRepository $plugins = null;
	public bool $mark_installed                  = true;
	public bool $update_version                  = true;

	public function __construct() {
		$this->result = CorePackageExecutionResult::succeeded();
	}

	public function install_plugin(
		PreparedPackageArtifact $artifact,
		string $package_slug,
		?string $subdirectory
	): CorePackageExecutionResult {
		++$this->install_calls;
		$this->artifact     = $artifact;
		$this->package_slug = $package_slug;
		$this->subdirectory = $subdirectory;
		if ( $this->mark_installed && null !== $this->plugins ) {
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

	public function update_plugin(
		PreparedPackageArtifact $artifact,
		string $package_slug,
		?string $subdirectory,
		string $plugin_file
	): CorePackageExecutionResult {
		++$this->update_calls;
		$this->artifact           = $artifact;
		$this->package_slug       = $package_slug;
		$this->subdirectory       = $subdirectory;
		$this->updated_identifier = $plugin_file;
		if ( $this->update_version && null !== $this->plugins && $this->result->is_successful() ) {
			$this->plugins->installed_version = $artifact->get_expected_version();
		}
		if ( null !== $this->on_update ) {
			( $this->on_update )();
		}

		return $this->result;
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

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class ProspectivePluginRepository extends PluginRepository {

	public int $adoption_calls                                 = 0;
	public int $adoption_user_id                               = 0;
	public ?Plugin $adopted_package                            = null;
	public ?ManagedReleaseConfiguration $adopted_configuration = null;
	public PackageMutationResult $adoption_result;
	public bool $installed                   = false;
	public bool $managed                     = false;
	public bool $installed_package_available = true;
	public string $installed_version         = '1.2.3';

	public function __construct() {
		$this->adoption_result = PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}

	public function is_installed( string $identifier ): bool {
		unset( $identifier );

		return $this->installed;
	}

	/** @phpstan-pure */
	public function has_management_record( mixed $identifier ): bool {
		unset( $identifier );

		return $this->managed;
	}

	public function installed_plugin_from_file( string $file ): Plugin {
		if ( ! $this->installed_package_available ) {
			throw new RuntimeException( 'The installed plugin is unavailable.' );
		}

		return new ProspectiveInstalledPlugin( $file, $this->installed_version );
	}

	public function adopt_release(
		Plugin $plugin,
		ManagedReleaseConfiguration $configuration,
		int $user_id
	): PackageMutationResult {
		++$this->adoption_calls;
		$this->adopted_package       = $plugin;
		$this->adopted_configuration = $configuration;
		$this->adoption_user_id      = $user_id;

		return $this->adoption_result;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class ProspectiveThemeRepository extends ThemeRepository {

	public function __construct() {
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class ProspectiveUpdaterLock extends WordPressUpdaterLock {

	public int $acquire_calls         = 0;
	public int $reclaim_calls         = 0;
	public int $release_calls         = 0;
	public int $token_reads           = 0;
	public bool $release_result       = true;
	public bool $lock_held            = false;
	public bool $expired_lock_held    = false;
	public bool $strict_release_token = false;
	public ?string $active_token      = null;
	public bool $throw_on_acquire     = false;
	public bool $throw_on_release     = false;
	public ?\Closure $on_acquire      = null;

	public function current_token(): ?string {
		++$this->token_reads;
		if ( null !== $this->active_token ) {
			return $this->active_token;
		}

		return ! $this->lock_held && ! $this->expired_lock_held && $this->acquire_calls > $this->release_calls ? '1700000004' : null;
	}

	public function acquire( string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): string {
		unset( $owner_operation );
		++$this->acquire_calls;
		if ( $this->throw_on_acquire || $this->lock_held ) {
			throw new RuntimeException( 'The test lock could not be acquired.' );
		}
		if ( $this->expired_lock_held ) {
			$this->expired_lock_held = false;
			++$this->reclaim_calls;
		}
		$this->active_token = '1700000004';
		if ( null !== $this->on_acquire ) {
			( $this->on_acquire )();
		}

		return '1700000004';
	}

	public function release( string $token ): bool {
		++$this->release_calls;
		if ( $this->throw_on_release ) {
			throw new RuntimeException( 'The test lock could not be released.' );
		}
		if ( $this->strict_release_token && $this->active_token !== $token ) {
			return false;
		}
		if ( $this->active_token === $token ) {
			$this->active_token = null;
		}

		return $this->release_result;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class SequencedSourceGuardDatabase {
	/** @param list<list<object>> $rows_by_read */
	public function __construct( public array $rows_by_read ) {
	}

	public int $reads             = 0;
	public string $prepared_query = '';

	public function prepare( string $query, mixed ...$arguments ): string {
		unset( $arguments );
		$this->prepared_query = $query;

		return $query;
	}

	/** @return list<object> */
	public function get_results( string $query ): array {
		unset( $query );
		$read = $this->rows_by_read[ $this->reads ] ?? array();
		++$this->reads;

		return $read;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class ProspectiveSourceGuardDatabase {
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

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the contract it exercises.
final class ProspectiveInstalledPlugin extends Plugin {

	public function __construct( string $file = '', string $version = '' ) {
		$this->file    = $file;
		$this->name    = 'Example';
		$this->version = $version;
	}
}
