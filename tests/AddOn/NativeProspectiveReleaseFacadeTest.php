<?php
/**
 * Unit tests for NativeProspectiveReleaseFacade provider capabilities, placement, candidate listing, reader projections, rate limits, and secret authority.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\Deployment\ReleaseArtifactCustodian;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Storage\Database;
use RAN\Storage\RepositorySourceGuard;
use RAN\Tests\AddOn\ProspectiveRelease\NativeProspectiveReleaseFacadeTestCase;
use RAN\Tests\AddOn\ProspectiveRelease\ProspectiveAcquisitionOnlyProvider;
use RAN\Tests\AddOn\ProspectiveRelease\ProspectiveExecutor;
use RAN\Tests\AddOn\ProspectiveRelease\ProspectiveListingOnlyProvider;
use RAN\Tests\AddOn\ProspectiveRelease\ProspectivePluginRepository;
use RAN\Tests\AddOn\ProspectiveRelease\ProspectiveProviderWithoutAcquisition;
use RAN\Tests\AddOn\ProspectiveRelease\ProspectiveRepositoryProvider;
use RAN\Tests\AddOn\ProspectiveRelease\ProspectiveRepositoryProviderWithoutListing;
use RAN_Booster_ReleaseCapabilityFixture\PartialProvider as ReleaseFixturePartialProvider;
use RAN_Booster_ReleaseCapabilityFixture\ReleaseProvider as ReleaseFixtureCompleteProvider;
use RAN_Booster_ReleaseCapabilityFixture\ZeroProvider as ReleaseFixtureZeroProvider;
use RuntimeException;

final class NativeProspectiveReleaseFacadeTest extends NativeProspectiveReleaseFacadeTestCase {

	public function test_installed_fixture_hands_the_exact_artifact_to_core_once(): void {
		$this->set_ready_release();
		$path    = (string) $this->artifact_path;
		$release = new \RAN_Booster_ReleaseCapabilityFixture\FixtureReleaseArtifact( $path, 'example', 'example.php' );

		$custody = $release->handoff_to_core();
		self::assertSame( '2.0.0', $custody->version() );
		self::assertSame(
			hash( 'sha256', 'verified-release-archive' ),
			$custody->inspect(
				static function ( string $owned_path ): string {
					$digest = hash_file( 'sha256', $owned_path );
					self::assertIsString( $digest );
					return $digest;
				}
			)
		);
		self::assertTrue( $release->discard() );
		self::assertFileExists( $path );
		$artifact = ReleaseArtifactCustodian::claim( $custody );
		self::assertFileDoesNotExist( $path );
		self::assertSame( '2.0.0', $artifact->get_expected_version() );
		$artifact->cleanup();
		self::assertFileDoesNotExist( $artifact->get_path() );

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

	public function test_complete_product_placement_requires_consolidated_release_support_capability(): void {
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
		foreach ( array( $listing, $inspection, $acquisition, $partial, $zero ) as $unsupported ) {
			self::assertFalse( ( new \ReflectionClass( $unsupported ) )->implementsInterface( RepositoryReleaseSupport::class ) );
		}
		self::assertSame( $complete, $registry->require_capability( 'p2-release', RepositoryReleaseSupport::class ) );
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
			$provider = new ProspectiveRepositoryProvider(
				candidate_list: null === $failure ? new RuntimeException( 'listing-failure' ) : new ProviderRequestFailed( $failure )
			);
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
				candidate_list: new ProviderRequestFailed( new ProviderFailure( $reason ) )
			);
			$facade   = $this->facade( new ProspectivePluginRepository(), new ProspectiveExecutor(), provider: $provider );
			$result   = $facade->list_candidates( 'plugin', $this->repository_request(), 'stable', 'valid-nonce' );

			self::assertFalse( $result->successful(), $reason );
			self::assertSame( 'unable_to_check', $result->code(), $reason );
			self::assertSame( array( 'provider_failure' => $reason ), $result->data(), $reason );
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
			$provider = new ProspectiveRepositoryProvider( candidate_list: new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 3540 ) ) );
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
}
