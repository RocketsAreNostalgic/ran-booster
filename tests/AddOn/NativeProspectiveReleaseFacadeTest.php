<?php
/**
 * Unit tests for NativeProspectiveReleaseFacade provider capabilities, placement, candidate listing, reader projections, rate limits, and secret authority.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\Deployment\ReleaseArtifactCustodian;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Tests\AddOn\ProspectiveRelease\NativeProspectiveReleaseFacadeTestCase;
use RAN\Tests\AddOn\ProspectiveRelease\ProspectivePartialReleaseProvider;
use RAN\Tests\AddOn\ProspectiveRelease\ProspectiveRepositoryProvider;
use RAN\Tests\Support\AssertsExceptions;
use RAN\WordPress\ManagedReleaseArtifact;
use RAN_Booster_ReleaseCapabilityFixture\PartialProvider as ReleaseFixturePartialProvider;
use RAN_Booster_ReleaseCapabilityFixture\ReleaseProvider as ReleaseFixtureCompleteProvider;
use RAN_Booster_ReleaseCapabilityFixture\ZeroProvider as ReleaseFixtureZeroProvider;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

final class NativeProspectiveReleaseFacadeTest extends NativeProspectiveReleaseFacadeTestCase {
	use AssertsExceptions;

	public function test_managed_release_artifact_hands_the_exact_artifact_to_core_once(): void {
		$this->set_ready_release();
		$sha256  = hash( 'sha256', 'verified-release-archive' );
		$handle  = new class( (string) $this->artifact_path ) {
			public bool $discarded = false;

			public function __construct( private readonly string $path ) {
			}

			/** @param callable(string): mixed $callback */
			public function inspect( callable $callback ): mixed {
				return $callback( $this->path );
			}

			public function discard(): bool {
				$this->discarded = true;
				return true;
			}
		};
		$release = new ManagedReleaseArtifact( $handle, '2.0.0', str_repeat( 'a', 40 ), 'example', 'example.php', strlen( 'verified-release-archive' ), 52428800, $sha256 );

		$custody = $release->handoff_to_core();
		self::assertSame( '2.0.0', $custody->version() );
		self::assertSame(
			$sha256,
			$custody->inspect(
				static function ( string $owned_path ): string {
					$digest = hash_file( 'sha256', $owned_path );
					self::assertIsString( $digest );
					return $digest;
				}
			)
		);
		$artifact = ReleaseArtifactCustodian::claim( $custody );
		self::assertTrue( $handle->discarded );
		self::assertSame( '2.0.0', $artifact->get_expected_version() );
		$artifact->cleanup();
		self::assertFileDoesNotExist( $artifact->get_path() );
		self::assert_throws( RuntimeException::class, static fn () => $release->handoff_to_core(), expected_message: 'The managed release artifact is unavailable.' );
	}

	public function test_the_prospective_install_records_the_repository_default_branch_by_name(): void {
		$facade     = ( new ReflectionClass( NativeProspectiveReleaseFacade::class ) )->newInstanceWithoutConstructor();
		$repository = ( new ReflectionMethod( NativeProspectiveReleaseFacade::class, 'managed_repository' ) )->invoke(
			$facade,
			new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/example', 'example', 'repo-42', false, 'develop', null )
		);

		self::assertSame( 'develop', $repository->branch );
	}

	public function test_supported_provider_codes_are_bounded_and_ordered_by_complete_capability(): void {
		$facade = $this->facade();
		self::assertSame( array( array( 'gh' ), array( 'gh' ), array() ), array( $facade->supported_provider_codes( 'plugin' ), $facade->supported_provider_codes( 'theme' ), $facade->supported_provider_codes( 'invalid' ) ) );
		$this->assert_no_mutation();

		$ordered = $this->facade( provider: array( new ProspectiveRepositoryProvider( 'zeta' ), self::partial_provider( 'middle', 'listing' ), new ProspectiveRepositoryProvider( 'alpha' ) ) );
		self::assertSame( array( 'alpha', 'zeta' ), $ordered->supported_provider_codes( 'plugin' ) );

		$unsupported = array(
			self::partial_provider( 'listing', 'listing' ),
			self::partial_provider( 'gh', 'without_acquisition' ),
			self::partial_provider( 'acquisition', 'acquisition' ),
			new ReleaseFixturePartialProvider(),
			new ReleaseFixtureZeroProvider(),
		);
		$complete    = new ReleaseFixtureCompleteProvider();
		$providers   = array_merge( $unsupported, array( $complete ) );
		$registry    = new ProviderRegistry( $providers );

		self::assertSame( array( 'p2-release' ), $this->facade( provider: $providers )->supported_provider_codes( 'plugin' ) );
		foreach ( $unsupported as $provider ) {
			self::assertFalse( ( new ReflectionClass( $provider ) )->implementsInterface( RepositoryReleaseSupport::class ) );
		}
		self::assertSame( $complete, $registry->require_capability( 'p2-release', RepositoryReleaseSupport::class ) );
	}

	public function test_retired_discover_operation_has_no_nonce_scope(): void {
		$facade = $this->facade();
		self::assert_throws( InvalidArgumentException::class, static fn (): string => $facade->nonce_action( 'discover', 'plugin' ) );
	}

	/** @param list<object> $rows */
	#[DataProvider( 'source_guard_refusal_cases' )]
	public function test_source_guard_refusal_stops_prospective_acquisition_before_filesystem_mutation( array $rows, string $last_error, string $expected_code ): void {
		$facade = $this->facade();
		self::assertNotNull( $this->source_guard_database );
		$this->source_guard_database->rows       = $rows;
		$this->source_guard_database->last_error = $last_error;

		self::assertSame( $expected_code, $this->install_release( $facade )->code() );
		self::assertSame( 0, ProspectiveRepositoryProvider::$acquisition_calls );
		$this->assert_no_mutation();
	}

	/** @return iterable<string, array{list<object>, string, string}> */
	public static function source_guard_refusal_cases(): iterable {
		yield 'existing release owner' => array( array( self::conflict_row( 'existing-theme' ) ), '', 'release_repository_conflict' );
		yield 'unavailable relationship' => array( array(), 'read failed', 'release_unavailable' );
	}

	/** @param list<string> $expected_codes */
	#[DataProvider( 'unsupported_provider_cases' )]
	public function test_unsupported_or_incomplete_provider_fails_before_resolution_or_mutation( ?RepositoryProvider $provider, string $request_provider, array $expected_codes ): void {
		$facade     = $this->facade( provider: $provider );
		$repository = $this->repository_request( provider: $request_provider );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		self::assertSame( $expected_codes, $facade->supported_provider_codes( 'plugin' ) );

		foreach ( array(
			$this->candidate_reader( $provider )->read( 'plugin', $repository, 'stable' ),
			$this->inspect_release( $facade, request: $repository ),
			$this->install_release( $facade, request: $repository ),
		) as $result ) {
			self::assert_refused( $result, 'unsupported_provider', array() );
		}
		if ( $provider instanceof ProspectivePartialReleaseProvider ) {
			self::assertSame( 0, $provider->resolve_calls );
		}
		self::assertSame( array( 0, 0, 0 ), array( ProspectiveRepositoryProvider::$resolve_calls, ProspectiveRepositoryProvider::$listing_calls, ProspectiveRepositoryProvider::$acquisition_calls ) );
		self::assertSame( array(), $GLOBALS['ran_booster_package_mutation_guard_contexts'] );
		$this->assert_no_mutation();
	}

	/** @return iterable<string, array{?RepositoryProvider, string, list<string>}> */
	public static function unsupported_provider_cases(): iterable {
		yield 'unregistered provider' => array( null, 'bb', array( 'gh' ) );
		yield 'without listing facet' => array( new ProspectivePartialReleaseProvider(), 'gh', array() );
		yield 'listing only'          => array( self::partial_provider( 'forge', 'listing' ), 'forge', array() );
		yield 'without acquisition'   => array( self::partial_provider( 'gh', 'without_acquisition' ), 'gh', array() );
	}

	public function test_opaque_repository_identity_expectation_reaches_prospective_candidate_listing_unchanged(): void {
		$provider   = self::provider_with_candidate( self::candidate(), "opaque\\id'42" );
		$facade     = $this->facade( provider: $provider );
		$repository = $this->repository_request( expected_repository_id: "opaque\\\\id\\'42" );

		self::assertTrue( $this->candidate_reader( $provider )->read( 'plugin', $repository, 'stable' )->successful() );
		self::assertTrue( $facade->list_candidates_for_repository( 'plugin', 'gh', 'owner/example', 'stable', null, "opaque\\id'42" )->successful() );
		self::assertSame( 2, ProspectiveRepositoryProvider::$listing_calls );
	}

	public function test_reassigned_opaque_repository_locator_refuses_each_prospective_stage_before_release_activity(): void {
		$provider   = new ProspectiveRepositoryProvider( repository_id: "opaqueid'42" );
		$facade     = $this->facade( provider: $provider );
		$repository = $this->repository_request( expected_repository_id: "opaque\\\\id\\'42" );

		self::assertSame(
			array( 'unable_to_check', 'unable_to_check', 'install_failed', 'unable_to_check', 'unable_to_check', 'install_failed' ),
			array(
				$this->candidate_reader( $provider )->read( 'plugin', $repository, 'stable' )->code(),
				$this->inspect_release( $facade, request: $repository )->code(),
				$this->install_release( $facade, request: $repository )->code(),
				$facade->list_candidates_for_repository( 'plugin', 'gh', 'owner/example', 'stable', null, "opaque\\id'42" )->code(),
				$facade->inspect_for_repository( 'plugin', 'gh', 'owner/example', '42', 'v1.2.3', 'stable', null, "opaque\\id'42" )->code(),
				$facade->install_for_repository( 'plugin', 'gh', 'owner/example', '42', 'v1.2.3', self::FINGERPRINT, 'stable', null, "opaque\\id'42" )->code(),
			)
		);
		self::assertSame( array( 6, 0, 0, 0 ), array( ProspectiveRepositoryProvider::$resolve_calls, ProspectiveRepositoryProvider::$listing_calls, ProspectiveRepositoryProvider::$inspection_calls, ProspectiveRepositoryProvider::$acquisition_calls ) );
		$this->assert_no_mutation();
	}

	#[TestWith( array( '9999999999999999999' ), 'formerly overflowing numeric string' )]
	#[TestWith( array( 'release:opaque/42' ), 'opaque provider release identity' )]
	public function test_candidate_projection_preserves_provider_release_identities( string $release_id ): void {
		$provider = self::provider_with_candidate( self::candidate( release_id: $release_id ) );
		$listed   = $provider->list_releases( new RepositoryReference( 'owner/example', '123456789', false, null ) );
		$result   = $this->candidate_reader( $provider )->read( 'plugin', $this->repository_request(), 'stable' );

		self::assertSame( array( $release_id, true, 'release_candidates_available', $release_id ), array( $listed['candidates'][0]['release_identity'] ?? null, $result->successful(), $result->code(), $result->data()['candidates'][0]['release_id'] ?? null ) );
		self::assertSame( array( 1, 0, 0 ), array( ProspectiveRepositoryProvider::$resolve_calls, ProspectiveRepositoryProvider::$inspection_calls, ProspectiveRepositoryProvider::$acquisition_calls ) );
	}

	#[TestWith( array( 'v2.0.0-beta.2', '2.0.0-beta.2', true, '2026-08-17T12:00:00.123Z', false, 'unable_to_check', null ), 'rejects prerelease evidence' )]
	#[TestWith( array( 'v2026-08', '2026-08', false, '2026-08-17T12:00:00Z', true, 'release_candidates_available', '2026-08' ), 'accepts hyphenated version' )]
	public function test_stable_candidate_projection_enforces_prerelease_and_version_rules(
		string $tag,
		string $version,
		bool $prerelease,
		string $published_at,
		bool $expected_success,
		string $expected_code,
		?string $expected_version
	): void {
		$provider = self::provider_with_candidate( self::candidate( tag: $tag, version: $version, prerelease: $prerelease, published_at: $published_at, assets: array( 'example-' . $version . '.zip' ) ) );
		$result   = $this->candidate_reader( $provider )->read( 'plugin', $this->repository_request(), 'stable' );

		self::assertSame( array( $expected_success, $expected_code, 1 ), array( $result->successful(), $result->code(), ProspectiveRepositoryProvider::$resolve_calls ) );
		self::assertSame( null === $expected_version ? array() : $expected_version, null === $expected_version ? $result->data() : ( $result->data()['candidates'][0]['version'] ?? null ) );
	}

	public function test_candidate_list_maps_bounded_display_data_without_inspecting_or_installing(): void {
		$provider = new ProspectiveRepositoryProvider(
			candidate_list: new RepositoryReleaseCandidateList(
				array(
					self::candidate( '52', 'v2.0.0-beta.2', '2.0.0-beta.2', true, '2026-07-28T08:00:00Z', array( 'example-2.0.0-beta.2.zip' ) ),
					self::candidate( '42', 'v1.2.3', '1.2.3', false, '2026-07-27T08:00:00Z', array( 'example-1.2.3.zip' ) ),
				)
			)
		);
		$facade   = $this->facade( provider: $provider );
		self::assertSame( array( 'gh' ), $facade->supported_provider_codes( 'plugin' ) );
		self::assertSame( 'ran-booster-prospective-release-list_candidates-plugin', $facade->nonce_action( 'list_candidates', 'plugin' ) );

		$result = $this->candidate_reader( $provider )->read( 'plugin', $this->repository_request(), 'prerelease' );

		self::assertTrue( $result->successful() );
		self::assertSame( 'release_candidates_available', $result->code() );
		self::assertSame(
			array(
				'candidates'       => array(
					self::expected_candidate_row( '52', 'v2.0.0-beta.2', '2.0.0-beta.2', true, '2026-07-28T08:00:00Z', 'example-2.0.0-beta.2.zip' ),
					self::expected_candidate_row( '42', 'v1.2.3', '1.2.3', false, '2026-07-27T08:00:00Z', 'example-1.2.3.zip' ),
				),
				'channel'          => 'prerelease',
				'search_exhausted' => null,
				'diagnostics'      => null,
			),
			$result->data()
		);
		self::assertSame( 1, ProspectiveRepositoryProvider::$listing_calls );
		$this->assert_no_mutation();
	}

	/** @param 'stable'|'prerelease' $channel */
	#[DataProvider( 'listing_observation_cases' )]
	public function test_listing_observations_survive_the_real_reader_including_empty_results( string $type, string $channel, int $count, ?bool $search ): void {
		$observed   = null !== $search;
		$candidates = array_map( static fn ( int $i ): RepositoryReleaseCandidate => self::candidate( (string) ( 42 + $i ), published_at: '2026-07-27T08:00:00Z', assets: array( 'example.zip' ) ), range( 0, $count - 1 ) );
		if ( 0 === $count ) {
			$candidates = array();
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
		$result   = $this->candidate_reader( $provider )->read( $type, $this->repository_request(), $channel );

		self::assertSame( array( $count > 0, 0 === $count ? 'no_releases' : 'release_candidates_available', $channel, $search ), array( $result->successful(), $result->code(), $result->data()['channel'] ?? null, $result->data()['search_exhausted'] ) );
		self::assertCount( $count, $result->data()['candidates'] ?? array() );
		self::assertArrayHasKey( 'search_exhausted', $result->data() );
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
		self::assertSame( array( 1, 0, 0 ), array( ProspectiveRepositoryProvider::$listing_calls, ProspectiveRepositoryProvider::$inspection_calls, ProspectiveRepositoryProvider::$acquisition_calls ) );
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
		foreach ( array(
			'resolver' => new ProspectiveRepositoryProvider( resolve_failure: new RuntimeException( 'resolver-failure' ) ),
			'listing'  => new ProspectiveRepositoryProvider( candidate_list: new RuntimeException( 'listing-failure' ) ),
		) as $name => $provider ) {
			self::assert_refused( $this->candidate_reader( $provider )->read( 'plugin', $this->repository_request(), 'stable' ), 'unable_to_check', array(), $name );
		}
	}

	public function test_candidate_reader_marks_only_an_anonymous_rate_limited_listing_for_the_lookup_hint(): void {
		foreach ( array(
			'rate limited'    => array( new ProviderFailure( 'rate_limited', 429, 90 ), 90 ),
			'throttled'       => array( new ProviderFailure( 'rate_limited_secondary', 403, 60 ), 60 ),
			'no time'         => array( new ProviderFailure( 'rate_limited', 429 ), null ),
			'unrelated'       => array( new ProviderFailure( 'http_5xx', 502 ), false ),
			'no typed reason' => array( null, false ),
		) as $name => [ $failure, $delay ] ) {
			$provider = new ProspectiveRepositoryProvider( candidate_list: null === $failure ? new RuntimeException( 'listing-failure' ) : new ProviderRequestFailed( $failure ) );
			$before   = time();
			$result   = $this->candidate_reader( $provider )->read( 'plugin', $this->repository_request(), 'stable' );
			$after    = time();

			self::assert_refused( $result, 'unable_to_check', message: $name );
			if ( false === $delay ) {
				self::assertSame( null === $failure ? array() : array( 'provider_failure' => $failure->reason ), $result->data(), $name );
				continue;
			}
			$data = $result->data();
			self::assertInstanceOf( ProviderFailure::class, $failure, $name );
			self::assertSame( array( 'provider_failure', 'rate_limit', 'rate_limited_provider' ), array_keys( $data ), $name );
			self::assertSame( array( $failure->reason, 'gh', 'Prospective provider' ), array( $data['provider_failure'], $data['rate_limited_provider'], $data['rate_limit']['provider'] ), $name );
			if ( null === $delay ) {
				self::assertNull( $data['rate_limit']['retry_at'], $name );
				continue;
			}
			self::assertGreaterThanOrEqual( $before + $delay, $data['rate_limit']['retry_at'], $name );
			self::assertLessThanOrEqual( $after + $delay, $data['rate_limit']['retry_at'], $name );
		}
	}

	public function test_candidate_reader_preserves_every_carried_provider_failure_reason(): void {
		foreach ( array( 'credential_rejected', 'credential_expired', 'permission_denied', 'repository_not_found_or_no_access', 'http_timeout', 'dns_failed', 'tls_failed', 'blocked_by_site', 'site_filesystem_unsupported' ) as $reason ) {
			$provider = new ProspectiveRepositoryProvider( candidate_list: new ProviderRequestFailed( new ProviderFailure( $reason ) ) );
			self::assert_refused( $this->candidate_reader( $provider )->read( 'plugin', $this->repository_request(), 'stable' ), 'unable_to_check', array( 'provider_failure' => $reason ), $reason );
		}
	}

	public function test_candidate_list_catches_log_unexpected_throwables_without_leaking_secrets(): void {
		$secret   = 'ghp_secret_listing_token_1234567890';
		$provider = new ProspectiveRepositoryProvider( candidate_list: new RuntimeException( 'upstream failed with ' . $secret ) );

		self::assertSame( 'unable_to_check', $this->candidate_reader( $provider )->read( 'plugin', $this->repository_request(), 'stable' )->code() );
		self::assertSame( 'unable_to_check', $this->facade( provider: $provider )->list_candidates_for_repository( 'plugin', 'gh', 'owner/example', 'stable' )->code() );
		$logged = array_values( array_filter( $this->captured_log_lines(), static fn ( string $line ): bool => str_contains( $line, 'release candidate read failed' ) ) );
		self::assertCount( 2, $logged );
		foreach ( $logged as $line ) {
			self::assertStringContainsString( '"operation":"list_release_candidates"', $line );
			self::assertStringContainsString( '"provider":"gh"', $line );
			self::assertStringContainsString( '"exception_class":"RuntimeException"', $line );
			self::assertStringNotContainsString( $secret, $line );
		}
	}

	public function test_anonymous_rate_limits_record_cooldown_and_pause_anonymous_but_not_credentialed_lookups(): void {
		$GLOBALS['ran_booster_cooldown_transients'] = array();
		try {
			// 1. Listing rate limit pauses subsequent anonymous listings and returns cached limit metadata.
			$listing_reader = $this->candidate_reader( new ProspectiveRepositoryProvider( candidate_list: new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 3540 ) ) ) );
			$retry_at       = $listing_reader->read( 'plugin', $this->repository_request(), 'stable' )->data()['rate_limit']['retry_at'] ?? null;
			self::assertIsInt( $retry_at );
			self::assertSame( $retry_at, $GLOBALS['ran_booster_cooldown_transients']['ran_booster_anonymous_cooldown_gh']['value'] ?? null );
			self::assertSame( array( 1, 1 ), array( ProspectiveRepositoryProvider::$resolve_calls, ProspectiveRepositoryProvider::$listing_calls ) );

			$second = $listing_reader->read( 'plugin', $this->repository_request(), 'stable' );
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
			self::assertSame( array( 1, 1 ), array( ProspectiveRepositoryProvider::$resolve_calls, ProspectiveRepositoryProvider::$listing_calls ) );

			// 2. Repository resolution rate limit pauses anonymous & slashed-blank requests, while credentialed lookups bypass the pause.
			ProspectiveRepositoryProvider::reset();
			$GLOBALS['ran_booster_cooldown_transients'] = array();
			$resolve_reader                             = $this->candidate_reader( new ProspectiveRepositoryProvider( resolve_failure: new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 3540 ) ) ) );
			$first                                      = $resolve_reader->read( 'plugin', $this->repository_request(), 'stable' );
			$resolve_retry_at                           = $first->data()['rate_limit']['retry_at'] ?? null;
			self::assertSame( array( 'unable_to_check', 'gh', 'Prospective provider' ), array( $first->code(), $first->data()['rate_limited_provider'] ?? null, $first->data()['rate_limit']['provider'] ?? null ) );
			self::assertIsInt( $resolve_retry_at );
			self::assertSame( $resolve_retry_at, $GLOBALS['ran_booster_cooldown_transients']['ran_booster_anonymous_cooldown_gh']['value'] ?? null );

			$resolve_reader->read( 'plugin', $this->repository_request(), 'stable' );
			$resolve_reader->read( 'plugin', $this->repository_request( credential_id: '\\' ), 'stable' );
			self::assertSame( array( 1, 0 ), array( ProspectiveRepositoryProvider::$resolve_calls, ProspectiveRepositoryProvider::$listing_calls ) );

			$resolve_reader->read( 'plugin', $this->repository_request( credential_id: 'profile' ), 'stable' );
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
		foreach ( array( 'credential_id', '' ) as $field ) {
			$facade  = $this->facade();
			$cred_id = '' !== $field ? 'profile_1' : null;
			$request = $this->repository_request( credential_id: $cred_id ?? '' );
			foreach ( array(
				$facade->list_candidates_for_repository( 'plugin', 'gh', 'owner/example', 'stable', $cred_id ),
				$this->inspect_release( $facade, request: $request ),
				$this->install_release( $facade, request: $request ),
			) as $result ) {
				self::assertSame( '' === $field, 'forbidden' !== $result->code(), $field );
			}
			if ( '' !== $field ) {
				self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls, $field );
				self::assertSame( 0, ProspectiveRepositoryProvider::$listing_calls + ProspectiveRepositoryProvider::$inspection_calls + ProspectiveRepositoryProvider::$acquisition_calls, $field );
				$this->assert_no_mutation();
			}
		}
	}

	public function test_invalid_channel_fails_before_any_prospective_release_work(): void {
		$facade = $this->facade();
		foreach ( array(
			$facade->list_candidates_for_repository( 'plugin', 'gh', 'owner/example', 'preview' ), // @phpstan-ignore argument.type (Deliberately invalid channel proves rejection before prospective release work.)
			$facade->inspect( 'plugin', $this->repository_request(), '42', 'v1.2.3', 'preview' ), // @phpstan-ignore argument.type (Deliberately invalid channel proves rejection before prospective release work.)
			$facade->install( 'plugin', $this->repository_request(), '42', 'v1.2.3', self::FINGERPRINT, 'preview' ), // @phpstan-ignore argument.type (Deliberately invalid channel proves rejection before prospective release work.)
		) as $result ) {
			self::assert_refused( $result, 'forbidden' );
		}
		self::assertSame( 0, ProspectiveRepositoryProvider::$resolve_calls );
	}

	/** Build a non-RepositoryReleaseSupport provider that exposes duck-typed release methods. */
	private static function partial_provider( string $code, string $shape ): ProspectivePartialReleaseProvider {
		return match ( $shape ) {
			'listing' => new class( $code ) extends ProspectivePartialReleaseProvider {
				/** @return array<string, mixed> */
				public function list_releases(): array {
					return array( 'candidates' => array() );
				}
			},
			'acquisition' => new class( $code ) extends ProspectivePartialReleaseProvider {
				/** @return array<string, mixed> */
				public function resolve_release(): array {
					return array();
				}
			},
			default => new class( $code ) extends ProspectivePartialReleaseProvider {
				/** @return array<string, mixed> */
				public function list_releases(): array {
					return array( 'candidates' => array() );
				}

				public function expected_update_uri( RepositoryReference $repository ): string {
					return 'https://github.com/' . $repository->locator;
				}

				public function release_details_url( RepositoryReference $repository, string $tag ): string {
					return 'https://github.com/' . $repository->locator . '/releases/tag/' . rawurlencode( $tag );
				}
			},
		};
	}

	/** @return array<string, mixed> */
	private static function expected_candidate_row( string $id, string $tag, string $version, bool $prerelease, string $published_at, string $asset ): array {
		return array(
			'release_id'            => $id,
			'tag'                   => $tag,
			'version'               => $version,
			'prerelease'            => $prerelease,
			'published_at'          => $published_at,
			'expected_asset_names'  => array( $asset ),
			'artifact_identity'     => '',
			'artifact_sha256'       => '',
			'publication_immutable' => false,
			'provenance_verified'   => false,
		);
	}

	/** @param list<string> $assets */
	private static function candidate( string $release_id = '42', string $tag = 'v1.2.3', string $version = '1.2.3', bool $prerelease = false, string $published_at = '2026-08-17T12:00:00Z', array $assets = array( 'example-1.2.3.zip' ) ): RepositoryReleaseCandidate {
		return new RepositoryReleaseCandidate( $release_id, $tag, $version, $prerelease, $published_at, $assets );
	}

	private static function provider_with_candidate( RepositoryReleaseCandidate $candidate, string $repository_id = '123456789' ): ProspectiveRepositoryProvider {
		return new ProspectiveRepositoryProvider( candidate_list: new RepositoryReleaseCandidateList( array( $candidate ) ), repository_id: $repository_id );
	}
}
