<?php
/**
 * Runtime integration tests for managed release public lookup profiles, anonymous rate limits, private preflight, and candidate/facet boundaries.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\Deployment\DeploymentPolicy;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\WordPress\ManagedReleaseConfiguration;

/**
 * Verifies managed release public lookup profiles, anonymous rate-limit handling, private preflight, and candidate/facet fail-closed boundaries.
 */
final class ManagedReleasePreflightLookupTest extends ManagedReleaseRuntimeTestCase {

	public function test_managed_release_reads_without_secret_authority_skip_the_default_lookup_profile(): void {
		$packages   = array(
			'public'   => $this->plugin_package(),
			'explicit' => $this->plugin_package( credential_id: 'package-profile' ),
		);
		$current    = 'public';
		$references = array();
		$record     = static function ( RepositoryReference $repository ) use ( &$references ): void {
			$references[] = $repository->credential_id;
			if ( 'package-profile' === $repository->credential_id ) {
				throw self::request_failed( 'http_5xx', 503 );
			}
		};
		$providers  = $this->release_metadata_registry(
			list_releases: static function ( string $type, RepositoryReference $repository ) use ( $record ): RepositoryReleaseCandidateList {
				unset( $type );
				$record( $repository );
				return self::candidate_list();
			},
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag ) use ( $record ): RepositoryReleaseInspection {
				unset( $type );
				$record( $repository );
				return self::inspection( $release_id, $tag );
			}
		);
		[ $facade ] = $this->lookup_facade(
			static function () use ( &$packages, &$current ): Package {
				return $packages[ $current ];
			},
			$providers,
			configured: true,
			public_lookup_profile: static fn (): string => 'public-profile'
		);

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		try {
			self::assertInstanceOf( RepositoryReleaseCandidateList::class, self::list_candidates( $facade ) );
			self::assertTrue( self::inspect_candidate( $facade )?->ready() );

			// A failed read under the package's own credential never falls back to the default lookup profile.
			$current = 'explicit';
			self::assertNull( self::list_candidates( $facade ) );
			self::assertNull( self::inspect_candidate( $facade ) );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_capability_checks'] );
		}

		self::assertSame( array( null, null, 'package-profile', 'package-profile' ), $references );
	}

	public function test_managed_release_reads_use_the_configured_public_lookup_profile_without_replacing_package_credentials(): void {
		$packages           = array(
			'public'          => $this->plugin_package(),
			'explicit'        => $this->plugin_package( credential_id: 'package-profile' ),
			'private'         => $this->plugin_package( is_private: true, credential_id: 'private-profile' ),
			'private_lookup'  => $this->plugin_package( is_private: true ),
			'branch_public'   => $this->plugin_package( source: PackageSource::BRANCH ),
			'branch_explicit' => $this->plugin_package( credential_id: 'package-profile', source: PackageSource::BRANCH ),
		);
		$current            = 'public';
		$profiles           = new InMemoryPublicRepositoryLookupProfileStore();
		$profiles->profiles = array( 'gh' => 'public-profile' );
		$references         = array();
		$failure_mode       = new class() {
			public string $value = 'typed';
		};
		$maybe_fail         = static function ( RepositoryReference $repository ) use ( $failure_mode ): void {
			if ( ! in_array( $repository->credential_id, array( 'package-profile', 'private-profile' ), true ) ) {
				return;
			}
			if ( 'typed' === $failure_mode->value ) {
				throw self::request_failed( 'http_5xx', 503 );
			}
			if ( 'domain' === $failure_mode->value ) {
				throw new \RuntimeException( 'Fixture domain failure.' );
			}
		};
		$providers          = $this->release_metadata_registry(
			list_releases: static function ( string $type, RepositoryReference $repository ) use ( &$references, $maybe_fail ): RepositoryReleaseCandidateList {
				unset( $type );
				$references[] = $repository;
				$maybe_fail( $repository );
				return self::candidate_list();
			},
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag ) use ( &$references, $failure_mode, $maybe_fail ): RepositoryReleaseInspection {
				unset( $type );
				$references[] = $repository;
				if ( in_array( $failure_mode->value, array( 'digest_missing', 'release_incompatible' ), true ) ) {
					throw RepositoryReleaseRejected::for_reason( $failure_mode->value );
				}
				$maybe_fail( $repository );
				return self::inspection( $release_id, $tag );
			}
		);
		[ $facade ]         = $this->lookup_facade(
			static function () use ( &$packages, &$current ): Package {
				return $packages[ $current ];
			},
			$providers,
			configured: true,
			public_lookup_profile: static fn ( string $provider ): ?string => $profiles->get( $provider )
		);
		$switch             = static function ( string $pkg, ?string $mode = null ) use ( &$current, $failure_mode, &$references ): void {
			$current    = $pkg;
			$references = array();
			if ( null !== $mode ) {
				$failure_mode->value = $mode;
			}
		};

		foreach ( array( 'public', 'explicit' ) as $current ) {
			self::assertInstanceOf( RepositoryReleaseCandidateList::class, self::list_candidates( $facade ) );
			self::assertTrue( self::inspect_candidate( $facade )?->ready() );
		}
		self::assertSame( array( 'public-profile', 'public-profile', 'package-profile', 'public-profile', 'package-profile', 'public-profile' ), self::credential_ids( $references ) );
		self::assertSame( array_fill( 0, 6, false ), array_map( static fn ( RepositoryReference $reference ): bool => $reference->private, $references ) );

		$failure_mode->value = 'digest_missing';
		$inspection          = self::inspect_candidate( $facade, '102' );
		self::assertInstanceOf( ReleaseTrackingPreflight::class, $inspection );
		self::assertSame( array( 'digest_missing', false ), array( $inspection->reason_code(), $inspection->ready() ) );
		$failure_mode->value = 'release_incompatible';
		self::assertNull( self::inspect_candidate( $facade, '102' ) );

		$switch( 'private', 'typed' );
		self::assertNull( self::list_candidates( $facade ) );
		self::assertNull( self::inspect_candidate( $facade ) );
		self::assertSame( array( 'private-profile', 'private-profile' ), self::credential_ids( $references ) );
		self::assertSame( array( true, true ), array_map( static fn ( RepositoryReference $reference ): bool => $reference->private, $references ) );

		// Every unreadable release read was logged by operation with the exception class and code only, never its message.
		$lines = $this->captured_log_lines();
		self::assertNotSame( array(), $lines );
		foreach ( $lines as $line ) {
			self::assertStringStartsWith( '[ran-booster] release read failed ', $line );
			self::assertStringContainsString( '"operation":"', $line );
			self::assertStringContainsString( '"provider":"gh"', $line );
			self::assertStringContainsString( 'ProviderRequestFailed', $line );
			self::assertStringNotContainsString( 'Fixture access failure', $line );
		}
		self::assertSame( array( 'list_release_candidates', 'inspect_release' ), array_slice( array_map( static fn ( string $line ): string => (string) preg_replace( '/\A.*"operation":"([a-z_]+)".*\z/', '$1', $line ), $lines ), -2 ) );

		$switch( 'explicit', 'none' );
		self::assertInstanceOf( RepositoryReleaseCandidateList::class, self::list_candidates( $facade ) );
		self::assertTrue( self::inspect_candidate( $facade, '103' )?->ready() );
		self::assertSame( array( 'package-profile', 'package-profile' ), self::credential_ids( $references ) );

		$switch( 'explicit', 'domain' );
		self::assertNull( self::list_candidates( $facade ) );
		self::assertSame( array( 'package-profile' ), self::credential_ids( $references ) );

		$switch( 'private_lookup', 'none' );
		self::assertNull( self::list_candidates( $facade ) );
		self::assertNull( self::inspect_candidate( $facade ) );
		self::assertSame( array(), $references );
		self::assertNull( $packages['private_lookup']->get_repository()->reference->credential_id );

		$switch( 'branch_public' );
		self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, self::preflight( $facade )->code() );
		self::assertSame( array( 'public-profile' ), self::credential_ids( $references ) );
		self::assertNull( $packages['branch_public']->get_repository()->reference->credential_id );

		$switch( 'branch_explicit', 'typed' );
		self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, self::preflight( $facade )->code() );
		self::assertSame( array( 'package-profile', 'public-profile' ), self::credential_ids( $references ) );
		self::assertSame( 'package-profile', $packages['branch_explicit']->get_repository()->reference->credential_id );

		$references = array();
		self::assertNull( self::list_candidates( $facade, 2 ) );
		self::assertSame( array(), $references );
		self::assertInstanceOf( RepositoryReleaseCandidateList::class, self::list_candidates( $facade ) );
		self::assertSame( array( 'package-profile', 'public-profile' ), self::credential_ids( $references ) );
		self::assertSame( PackageSource::BRANCH, $packages['branch_explicit']->get_source() );
	}

	public function test_only_an_anonymous_rate_limited_public_listing_reports_a_lookup_hint_provider(): void {
		$packages   = array(
			'public'   => $this->plugin_package(),
			'explicit' => $this->plugin_package( credential_id: 'package-profile' ),
		);
		$current    = 'public';
		$profiles   = new InMemoryPublicRepositoryLookupProfileStore();
		$reason     = new class() {
			public string $value     = 'rate_limited';
			public ?string $fallback = null;
			public int $inspections  = 0;
		};
		$providers  = $this->release_metadata_registry(
			list_releases: static function () use ( $reason ): RepositoryReleaseCandidateList {
				if ( 'none' === $reason->value ) {
					return self::candidate_list();
				}
				$code = 'status_only' === $reason->value ? 'rate_limited' : $reason->value;
				throw self::request_failed( $code, 'http_5xx' === $code ? 502 : 429 );
			},
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag ) use ( $reason ): RepositoryReleaseInspection {
				++$reason->inspections;
				$failure = 'public-profile' === $repository->credential_id ? ( $reason->fallback ?? $reason->value ) : $reason->value;
				return 'none' === $failure && 'plugin' === $type ? self::inspection( $release_id, $tag ) : throw self::request_failed( $failure, 'http_5xx' === $failure ? 502 : 429 );
			}
		);
		[ $facade ] = $this->lookup_facade(
			static function () use ( &$packages, &$current ): Package {
				return $packages[ $current ];
			},
			$providers,
			configured: true,
			public_lookup_profile: static fn ( string $provider ): ?string => $profiles->get( $provider )
		);

		// Anonymous public lookup that was rate-limited: the provider is reported, secondary throttling included.
		foreach ( array( 'rate_limited', 'rate_limited_secondary', 'status_only' ) as $reason->value ) {
			self::assertNull( self::list_candidates( $facade ), $reason->value );
			self::assertSame( 'gh', $facade->anonymous_rate_limit_provider(), $reason->value );
		}
		// A limit reported only by its HTTP status still names the provider, with no time.
		self::assertSame(
			array(
				'provider' => $providers->metadata()['gh']->label,
				'retry_at' => null,
			),
			$facade->lookup_rate_limit()
		);

		// Outages, selected lookup credentials, and package credentials do not report an anonymous hint.
		foreach ( array(
			array( 'http_5xx', 'public', array(), false ),
			array( 'rate_limited', 'public', array( 'gh' => 'public-profile' ), false ),
			array( 'rate_limited', 'explicit', array(), true ),
		) as [ $reason->value, $current, $profiles->profiles, $expect_limit ] ) {
			self::assertNull( self::list_candidates( $facade ) );
			self::assertNull( $facade->anonymous_rate_limit_provider() );
			if ( $expect_limit ) {
				self::assertNotNull( $facade->lookup_rate_limit() );
			}
		}

		// A successful listing clears the previous report.
		$current = 'public';
		self::assertNull( self::list_candidates( $facade ) );
		self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
		$reason->value = 'none';
		self::assertInstanceOf( RepositoryReleaseCandidateList::class, self::list_candidates( $facade ) );
		self::assertNull( $facade->anonymous_rate_limit_provider() );

		$results = array();
		foreach ( array( 'rate_limited', 'rate_limited_secondary' ) as $reason->value ) {
			$results[] = self::inspect_candidate( $facade )?->reason_code();
			self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
		}
		$reason->value = 'http_5xx';
		$results[]     = self::inspect_candidate( $facade );
		self::assertNull( $facade->anonymous_rate_limit_provider() );
		$current            = 'explicit';
		$profiles->profiles = array( 'gh' => 'public-profile' );
		$reason->value      = 'rate_limited';
		$results[]          = self::inspect_candidate( $facade )?->reason_code();
		self::assertNull( $facade->anonymous_rate_limit_provider() );
		self::assertSame( 5, $reason->inspections );

		$reason->fallback = 'none';
		$results[]        = self::inspect_candidate( $facade )?->ready();
		self::assertNull( $facade->lookup_rate_limit() );
		$reason->fallback = 'http_5xx';
		$results[]        = self::inspect_candidate( $facade );
		self::assertNull( $facade->lookup_rate_limit() );
		self::assertSame( array( 9, array( 'rate_limited', 'rate_limited', null, 'rate_limited', true, null ) ), array( $reason->inspections, $results ) );
	}

	public function test_an_anonymous_rate_limit_with_a_retry_time_pauses_anonymous_lookups_only(): void {
		$GLOBALS['ran_booster_cooldown_transients'] = array();
		try {
			$profiles    = new InMemoryPublicRepositoryLookupProfileStore();
			$credentials = array();
			$providers   = $this->release_metadata_registry(
				list_releases: static function ( string $type, RepositoryReference $repository ) use ( &$credentials ): RepositoryReleaseCandidateList {
					unset( $type );
					$credentials[] = $repository->credential_id;
					throw self::request_failed( 'rate_limited', 429, 3540 );
				}
			);
			[ $facade ]  = $this->lookup_facade( $this->plugin_package(), $providers, configured: true, public_lookup_profile: static fn ( string $provider ): ?string => $profiles->get( $provider ) );

			$before = time();
			self::assertNull( self::list_candidates( $facade ) );
			$retry_at = $facade->lookup_rate_limit()['retry_at'] ?? null;
			self::assertIsInt( $retry_at );
			self::assertGreaterThanOrEqual( $before + 3540, $retry_at );
			self::assertSame( $retry_at, $GLOBALS['ran_booster_cooldown_transients']['ran_booster_anonymous_cooldown_gh']['value'] ?? null );

			// While it lasts, an anonymous lookup is not sent and reports the same limit and retry time.
			self::assertNull( self::list_candidates( $facade ) );
			self::assertSame( array( array( null ), 'gh', $retry_at ), array( $credentials, $facade->anonymous_rate_limit_provider(), $facade->lookup_rate_limit()['retry_at'] ?? null ) );

			// A lookup credential is never paused by the anonymous cooldown.
			$profiles->profiles = array( 'gh' => 'public-profile' );
			self::assertNull( self::list_candidates( $facade ) );
			self::assertSame( array( array( null, 'public-profile' ), null ), array( $credentials, $facade->anonymous_rate_limit_provider() ) );
		} finally {
			unset( $GLOBALS['ran_booster_cooldown_transients'] );
		}
	}

	public function test_private_enable_preflight_uses_only_the_saved_package_credential(): void {
		$references         = array();
		$providers          = $this->release_metadata_registry(
			list_releases: static function ( string $type, RepositoryReference $repository ) use ( &$references ): RepositoryReleaseCandidateList {
				unset( $type );
				$references[] = $repository;
				return 'package-profile' === $repository->credential_id ? throw self::request_failed( 'permission_denied', 403 ) : self::candidate_list();
			}
		);
		[ $facade, $store ] = $this->lookup_facade( $this->plugin_package( is_private: true, credential_id: 'package-profile', source: PackageSource::BRANCH ), $providers, public_lookup_profile: static fn (): string => 'public-profile' );

		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, self::preflight( $facade )->code() );
		self::assertSame( array( 'package-profile' ), self::credential_ids( $references ) );

		$references = array();
		$result     = $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertSame( array( false, ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, array( 'package-profile' ), array() ), array( $result->successful(), $result->code(), self::credential_ids( $references ), $store->transitions ) );
	}

	public function test_provider_preflight_fails_closed_across_identity_channel_and_operational_boundaries(): void {
		$mode                      = new class() {
			public string $value = 'release_id';
		};
		$inspection_calls          = 0;
		$providers                 = $this->release_metadata_registry(
			list_releases: static function () use ( $mode ): RepositoryReleaseCandidateList {
				return match ( $mode->value ) {
					'operational'         => throw new \RuntimeException( 'token=must-not-escape' ),
					'none'                => self::candidate_list(),
					'fallback'            => self::candidate_list( self::candidate( '101', 'v3.0.0', '3.0.0', '2026-08-17T12:00:00Z', array() ), self::candidate( '102', 'v2.0.0', '2.0.0', '2026-08-16T12:00:00Z' ) ),
					'incompatible_budget' => self::candidate_list( self::candidate( '101', 'v3.0.0', '3.0.0', '2026-08-17T12:00:00Z' ), self::candidate( '102', 'v2.5.0', '2.5.0', '2026-08-16T12:00:00Z' ), self::candidate( '103', 'v2.0.0', '2.0.0', '2026-08-15T12:00:00Z' ) ),
					'channel'             => self::candidate_list( self::candidate( '101', 'v2.0.0-beta', '2.0.0-beta', '2026-08-17T12:00:00Z', prerelease: true ) ),
					'hyphenated_stable'   => self::candidate_list( self::candidate( '101', 'v2026-08', '2026-08', '2026-08-17T12:00:00Z' ) ),
					default               => self::candidate_list( self::candidate( '101', 'v2.0.0', '2.0.0', '2026-08-17T12:00:00Z' ) ),
				};
			},
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag ) use ( $mode, &$inspection_calls ): RepositoryReleaseInspection {
				unset( $type, $repository );
				++$inspection_calls;
				if ( 'incompatible_budget' === $mode->value || ( 'fallback' === $mode->value && '101' === $release_id ) ) {
					throw RepositoryReleaseRejected::for_reason( 'fallback' === $mode->value ? 'package_asset_missing' : 'release_incompatible' );
				}

				return self::inspection( 'release_id' === $mode->value ? '999' : $release_id, 'tag' === $mode->value ? 'v2.0.1' : $tag, 'version' === $mode->value ? '2.0.1' : ( 'hyphenated_stable' === $mode->value ? '2026-08' : '2.0.0' ), 'package_root' === $mode->value ? 'other' : 'example', 'main_file' === $mode->value ? 'other.php' : 'example.php' );
			}
		);
		[ $facade, $store, $lock ] = $this->lookup_facade( $this->plugin_package( source: PackageSource::BRANCH ), $providers );

		foreach ( array(
			'release_id'   => '',
			'tag'          => '',
			'version'      => '',
			'package_root' => 'other/example.php',
			'main_file'    => 'example/other.php',
		) as $mode->value => $expected_detail ) {
			$result = self::preflight( $facade );
			// The ZIP's layout is named only when that is what differs.
			self::assertSame( array( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, 'release_identity_mismatch', $expected_detail ), array( $result->code(), $result->reason_code(), $result->detail_text() ), $mode->value );
		}

		$calls_before_fallback = $inspection_calls;
		$mode->value           = 'fallback';
		$result                = self::preflight( $facade );
		self::assertSame( array( ReleaseTrackingPreflight::READY, 'v2.0.0', '3.0.0', 'package_asset_missing', 2 ), array( $result->code(), $result->release_tag(), $result->detail_text(), $result->reason_code(), $inspection_calls - $calls_before_fallback ) );

		foreach ( array(
			'channel'           => array( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, 'invalid_release' ),
			'none'              => array( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, 'no_releases' ),
			'operational'       => array( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, 'provider_unavailable' ),
			'hyphenated_stable' => array( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, null ),
		) as $mode->value => [ $expected_code, $expected_reason ] ) {
			$result = self::preflight( $facade );
			self::assertSame( $expected_code, $result->code(), $mode->value );
			if ( null !== $expected_reason ) {
				self::assertSame( $expected_reason, $result->reason_code(), $mode->value );
			}
			if ( 'operational' === $mode->value ) {
				self::assertStringNotContainsString( 'token', $result->reason_code() );
			}
		}

		$calls_before_budget = $inspection_calls;
		$mode->value         = 'incompatible_budget';
		$result              = self::preflight( $facade );
		self::assertSame( array( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, 'release_incompatible', 'v3.0.0', 2, array(), 0 ), array( $result->code(), $result->reason_code(), $result->detail_text(), $inspection_calls - $calls_before_budget, $store->transitions, $lock->acquires ) );
	}

	public function test_preflight_looks_past_one_release_built_for_another_folder_or_main_file(): void {
		$plan                      = new class() {
			/** @var array<string, string> */
			public array $shapes = array();
			public int $releases = 3;
		};
		$inspected                 = array();
		$all_candidates            = array( self::candidate( '101', 'v3.0.0', '3.0.0', '2026-08-17T12:00:00Z' ), self::candidate( '102', 'v2.5.0', '2.5.0', '2026-08-16T12:00:00Z' ), self::candidate( '103', 'v2.0.0', '2.0.0', '2026-08-15T12:00:00Z' ) );
		$providers                 = $this->release_metadata_registry(
			list_releases: static fn (): RepositoryReleaseCandidateList => new RepositoryReleaseCandidateList( array_slice( $all_candidates, 0, $plan->releases ) ),
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag ) use ( $plan, &$inspected ): RepositoryReleaseInspection {
				unset( $type, $repository );
				$inspected[] = $release_id;
				$shape       = $plan->shapes[ $release_id ] ?? 'ok';
				if ( 'incompatible' === $shape ) {
					throw RepositoryReleaseRejected::for_reason( 'release_incompatible' );
				}

				return self::inspection(
					'id' === $shape ? '999' : $release_id,
					'tag' === $shape ? 'v9.9.9' : $tag,
					'version' === $shape ? '9.9.9' : ltrim( $tag, 'v' ),
					match ( $shape ) {
						'root'  => 'other',
						// A valid folder whose layout is too long to show as detail.
						'long'  => str_repeat( 'a', 150 ),
						default => 'example',
					},
					'main' === $shape ? 'other.php' : 'example.php'
				);
			}
		);
		[ $facade, $store, $lock ] = $this->lookup_facade( $this->plugin_package( source: PackageSource::BRANCH ), $providers );
		$run                       = static function ( array $case_shapes, int $case_releases = 3 ) use ( $facade, $plan, &$inspected ): ReleaseTrackingPreflight {
			$plan->shapes   = $case_shapes;
			$plan->releases = $case_releases;
			$inspected      = array();

			return self::preflight( $facade );
		};

		// A newest release built for another folder or main file is skipped; the next compatible release is offered.
		foreach ( array( 'root', 'main' ) as $shape ) {
			$result = $run( array( '101' => $shape ) );
			self::assertSame( array( ReleaseTrackingPreflight::READY, 'v2.5.0', '102', 'release_identity_mismatch', '3.0.0', array( '101', '102' ) ), array( $result->code(), $result->release_tag(), $result->release_identity(), $result->reason_code(), $result->detail_text(), $inspected ), $shape );
		}
		// Each skip writes one line holding only its codes.
		self::assertSame( array_fill( 0, 2, '[ran-booster] release layout mismatch {"event":"release_layout_mismatch","outcome_code":"release_identity_mismatch"}' ), $this->captured_log_lines() );

		// Disagreement after skip, exhausted two-inspection budget, overly long layout, and provider rejection.
		$pair = static fn ( string $first, string $second ): array => array(
			'101' => $first,
			'102' => $second,
		);
		foreach ( array(
			'skip then id mismatch'      => array( $pair( 'root', 'id' ), 3, ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, 'release_identity_mismatch', '', array( '101', '102' ) ),
			'skip then tag mismatch'     => array( $pair( 'root', 'tag' ), 3, ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, 'release_identity_mismatch', '', array( '101', '102' ) ),
			'skip then version mismatch' => array( $pair( 'root', 'version' ), 3, ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, 'release_identity_mismatch', '', array( '101', '102' ) ),
			'two layout skips'           => array( $pair( 'root', 'main' ), 3, ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, 'release_identity_mismatch', 'other/example.php', array( '101', '102' ) ),
			'layout then incompatible'   => array( $pair( 'root', 'incompatible' ), 3, ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, 'release_identity_mismatch', 'other/example.php', array( '101', '102' ) ),
			'single long layout'         => array( array( '101' => 'long' ), 1, ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, 'release_identity_mismatch', '', array( '101' ) ),
			'long then layout'           => array( $pair( 'long', 'root' ), 3, ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, 'release_identity_mismatch', '', array( '101', '102' ) ),
			'long then incompatible'     => array( $pair( 'long', 'incompatible' ), 3, ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, 'release_identity_mismatch', '', array( '101', '102' ) ),
			'incompatible then layout'   => array( $pair( 'incompatible', 'root' ), 3, ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, 'release_incompatible', 'v3.0.0', array( '101', '102' ) ),
		) as $case => [ $case_shapes, $case_releases, $expected_code, $expected_reason, $expected_detail, $expected_inspected ] ) {
			$result = $run( $case_shapes, $case_releases );
			self::assertSame( array( $expected_code, $expected_reason, $expected_detail, $expected_inspected ), array( $result->code(), $result->reason_code(), $result->detail_text(), $inspected ), $case );
		}
		self::assertSame( array( array(), 0 ), array( $store->transitions, $lock->acquires ) );
	}

	/** @return array<string, array{0: list<string>, 1: list<string>, 2: string, 3: string, 4?: bool, 5?: int, 6?: string, 7?: string}> */
	public static function provide_ineligible_enable_cases(): array {
		$one = array( 'example.zip' );
		$two = array( 'a.zip', 'b.zip' );

		return array(
			'none'                => array( array(), array(), 'release_incompatible', 'no_releases', true, 0, '' ),
			// The listing's asset names are not trusted to be complete, so a release listed without a ZIP is still inspected.
			'no_zip'              => array( array(), array(), 'package_asset_missing', 'package_asset_missing' ),
			'two_zips'            => array( $two, $two, 'package_asset_ambiguous', 'package_asset_ambiguous' ),
			'incompatible'        => array( $one, $one, 'release_incompatible', 'release_incompatible' ),
			'newest_one'          => array( $one, array(), 'release_incompatible', 'release_incompatible' ),
			'newest_none'         => array( array(), $two, 'package_asset_missing', 'package_asset_missing' ),
			'detail_explained'    => array( $one, array(), 'package_asset_ambiguous', 'package_asset_ambiguous' ),
			'digest_missing'      => array( array(), array(), 'digest_missing', 'digest_missing' ),
			'digest_failure_wins' => array( array(), array(), 'release_incompatible', 'release_incompatible' ),
			'detail_known'        => array( $one, array(), 'package_header_missing', 'release_incompatible' ),
			// A tag with a character a redirect cannot carry gives no detail, so the generic copy is used.
			'plus_tag'            => array( array(), array(), 'package_asset_missing', 'package_asset_missing', false, 2, '', 'v3.0.0+build.1' ),
			'detail_other'        => array( $one, array(), 'release_incompatible', 'release_incompatible' ),
			'detail_bad'          => array( $two, array(), 'package_asset_ambiguous', 'package_asset_ambiguous' ),
			'failure_missing'     => array( $two, array(), 'package_asset_missing', 'package_asset_missing' ),
			'failure_generic'     => array( $two, array(), 'release_incompatible', 'release_incompatible' ),
			'failure_wins'        => array( $one, array(), 'package_asset_missing', 'package_asset_missing' ),
			'failure_other'       => array( $two, array(), 'package_asset_ambiguous', 'package_asset_ambiguous' ),
		);
	}

	/**
	 * @param list<string> $newest_assets
	 * @param list<string> $second_assets
	 */
	#[DataProvider( 'provide_ineligible_enable_cases' )]
	public function test_enable_reports_why_no_release_was_eligible_and_inspects_zip_less_releases(
		array $newest_assets,
		array $second_assets,
		string $inspect_reason,
		string $expected_reason,
		bool $empty_list = false,
		int $expected_inspections = 2,
		string $expected_detail = 'v3.0.0',
		string $newest_tag = 'v3.0.0'
	): void {
		$inspections        = 0;
		$providers          = $this->release_metadata_registry(
			list_releases: static fn (): RepositoryReleaseCandidateList => $empty_list
				? self::candidate_list()
				: self::candidate_list( self::candidate( '101', $newest_tag, '3.0.0', '2026-08-17T12:00:00Z', $newest_assets ), self::candidate( '102', 'v2.0.0', '2.0.0', '2026-08-16T12:00:00Z', $second_assets ), self::candidate( '103', 'v1.0.0', '1.0.0', '2026-08-15T12:00:00Z', $newest_assets ) ),
			inspect: static function () use ( &$inspections, $inspect_reason ): never {
				++$inspections;
				throw RepositoryReleaseRejected::for_reason( $inspect_reason );
			}
		);
		[ $facade, $store ] = $this->lookup_facade( $this->plugin_package( source: PackageSource::BRANCH ), $providers );

		$result = $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertSame( array( false, 'release_unavailable', $expected_reason, $expected_detail, $expected_inspections, array() ), array( $result->successful(), $result->code(), $result->reason(), $result->detail(), $inspections, $store->transitions ) );
	}

	public function test_enable_refuses_unknown_repository_source_without_reporting_a_release_reason(): void {
		[ $facade ] = $this->lookup_facade( $this->plugin_package( source: PackageSource::BRANCH ), $this->release_metadata_registry() );
		$this->repository_rows[ "plugin\0" . self::NATIVE_PLUGIN ]->source = 'unknown';

		$guard = $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertSame( array( 'release_unavailable', '' ), array( $guard->code(), $guard->reason() ) );
	}

	public function test_provider_preflight_requires_the_complete_read_facet_set_before_remote_work(): void {
		[ $facade, $store, $lock ] = $this->lookup_facade( $this->plugin_package( provider: 'partial', source: PackageSource::BRANCH ), $this->metadata_only_registry( 'partial', 'https://partial.example/' ) );

		self::assertSame( array( ReleaseTrackingEligibility::UNSUPPORTED_PROVIDER, null, array(), 0 ), array( $facade->status( 'plugin', self::NATIVE_PLUGIN )->eligibility()->code(), $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ), $store->transitions, $lock->acquires ) );
	}

	public function test_complete_external_provider_can_preflight_after_native_target_ownership_lands(): void {
		$list_calls                = 0;
		[ $facade, $store, $lock ] = $this->lookup_facade(
			$this->plugin_package( provider: 'bb', source: PackageSource::BRANCH ),
			$this->release_metadata_registry(
				'bb',
				'https://bitbucket.example/',
				static function () use ( &$list_calls ): RepositoryReleaseCandidateList {
					++$list_calls;
					return self::candidate_list();
				}
			),
			registrar_providers: $this->release_metadata_registry(),
			update_uri: 'https://bitbucket.example/owner/example'
		);

		$result = self::preflight( $facade );
		self::assertSame( array( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, 'no_releases', 1, array(), 0 ), array( $result->code(), $result->reason_code(), $list_calls, $store->transitions, $lock->acquires ) );
	}

	private function plugin_package( bool $is_private = false, string $credential_id = '', string $provider = 'gh', PackageSource $source = PackageSource::RELEASE_ASSET ): Package {
		return $this->package( 'plugin', self::NATIVE_PLUGIN, 'example', DeploymentPolicy::MANUAL, is_private: $is_private, credential_id: $credential_id, provider: $provider, source: $source );
	}

	/**
	 * Wire a plugin-backed release tracking facade with isolated store, lock, and Update URI fixture.
	 *
	 * @param Package|\Closure(): Package $package
	 * @return array{NativeReleaseTrackingFacade, RuntimeReleaseStore, RuntimeUpdaterLock}
	 */
	private function lookup_facade(
		Package|\Closure $package,
		ProviderRegistry $providers,
		bool $configured = false,
		?callable $public_lookup_profile = null,
		?ProviderRegistry $registrar_providers = null,
		string $update_uri = 'https://github.com/owner/example'
	): array {
		$plugins = $this->createStub( PluginRepository::class );
		$stub    = $plugins->method( 'booster_plugin_from_file' );
		$package instanceof \Closure ? $stub->willReturnCallback( $package ) : $stub->willReturn( $package );
		$themes = $this->createStub( ThemeRepository::class );
		$store  = new RuntimeReleaseStore( $configured ? array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) : array() );
		$lock   = new RuntimeUpdaterLock();
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN, $update_uri );

		return array(
			$this->facade( $plugins, $themes, $store, $this->registrar( $plugins, $themes, $store, $lock, $registrar_providers ?? $providers ), $lock, $providers, public_lookup_profile: $public_lookup_profile ),
			$store,
			$lock,
		);
	}

	private static function list_candidates( NativeReleaseTrackingFacade $facade, int $revision = 1 ): ?RepositoryReleaseCandidateList {
		return $facade->list_candidates( 'plugin', self::NATIVE_PLUGIN, $revision, 'stable' );
	}

	private static function inspect_candidate( NativeReleaseTrackingFacade $facade, string $release_id = '101', string $tag = 'v2.0.0' ): ?ReleaseTrackingPreflight {
		return $facade->inspect_candidate( 'plugin', self::NATIVE_PLUGIN, 1, $release_id, $tag, 'stable' );
	}

	private static function preflight( NativeReleaseTrackingFacade $facade ): ReleaseTrackingPreflight {
		$result = $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertNotNull( $result );

		return $result;
	}

	private static function request_failed( string $reason, int $status = 429, ?int $retry_after = null ): ProviderRequestFailed {
		return new ProviderRequestFailed( new ProviderFailure( $reason, $status, $retry_after ) );
	}

	private static function candidate_list( RepositoryReleaseCandidate ...$candidates ): RepositoryReleaseCandidateList {
		return new RepositoryReleaseCandidateList( array_values( $candidates ) );
	}

	/** @param list<string> $assets */
	private static function candidate( string $id, string $tag, string $version, string $published_at, array $assets = array( 'example.zip' ), bool $prerelease = false ): RepositoryReleaseCandidate {
		return new RepositoryReleaseCandidate( $id, $tag, $version, $prerelease, $published_at, $assets );
	}

	private static function inspection( string $release_id = '101', string $tag = 'v2.0.0', string $version = '2.0.0', string $package_root = 'example', string $main_file = 'example.php' ): RepositoryReleaseInspection {
		return new RepositoryReleaseInspection( $release_id, $tag, $version, str_repeat( 'a', 40 ), $package_root, $main_file, 'v2:' . str_repeat( 'b', 64 ) );
	}

	/**
	 * @param list<RepositoryReference> $references
	 * @return list<?string>
	 */
	private static function credential_ids( array $references ): array {
		return array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references );
	}
}
