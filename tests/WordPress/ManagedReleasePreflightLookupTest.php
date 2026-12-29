<?php
/**
 * Runtime integration tests for managed release public lookup profiles, anonymous rate limits, private preflight, and candidate/facet boundaries.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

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
		$providers  = $this->release_metadata_registry(
			list_releases: static function ( string $type, RepositoryReference $repository ) use ( &$references ): RepositoryReleaseCandidateList {
				unset( $type );
				$references[] = $repository->credential_id;
				if ( 'package-profile' === $repository->credential_id ) {
					throw new ProviderRequestFailed( new ProviderFailure( 'http_5xx', 503 ) );
				}

				return new RepositoryReleaseCandidateList( array() );
			},
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag ) use ( &$references ): RepositoryReleaseInspection {
				unset( $type );
				$references[] = $repository->credential_id;
				if ( 'package-profile' === $repository->credential_id ) {
					throw new ProviderRequestFailed( new ProviderFailure( 'http_5xx', 503 ) );
				}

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
			self::assertInstanceOf( RepositoryReleaseCandidateList::class, $facade->list_candidates( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ) );
			self::assertTrue( $facade->inspect_candidate( 'plugin', self::NATIVE_PLUGIN, 1, '101', 'v2.0.0', 'stable' )?->ready() );

			// A failed read under the package's own credential never falls back to the default lookup profile.
			$current = 'explicit';
			self::assertNull( $facade->list_candidates( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ) );
			self::assertNull( $facade->inspect_candidate( 'plugin', self::NATIVE_PLUGIN, 1, '101', 'v2.0.0', 'stable' ) );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_capability_checks'] );
		}

		self::assertSame( array( null, null, 'package-profile', 'package-profile' ), $references );
	}

	public function test_managed_release_reads_use_the_configured_public_lookup_profile_without_replacing_package_credentials(): void {
		$packages           = array(
			'public'         => $this->plugin_package(),
			'explicit'       => $this->plugin_package( credential_id: 'package-profile' ),
			'private'        => $this->plugin_package( is_private: true, credential_id: 'private-profile' ),
			'private_lookup' => $this->plugin_package( is_private: true ),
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
				throw new ProviderRequestFailed( new ProviderFailure( 'http_5xx', 503 ) );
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

				return new RepositoryReleaseCandidateList( array() );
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

		foreach ( array( 'public', 'explicit' ) as $current ) {
			self::assertInstanceOf( RepositoryReleaseCandidateList::class, $facade->list_candidates( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ) );
			self::assertTrue( $facade->inspect_candidate( 'plugin', self::NATIVE_PLUGIN, 1, '101', 'v2.0.0', 'stable' )?->ready() );
		}

		self::assertSame( array( 'public-profile', 'public-profile', 'package-profile', 'public-profile', 'package-profile', 'public-profile' ), self::credential_ids( $references ) );
		self::assertSame( array_fill( 0, 6, false ), array_map( static fn ( RepositoryReference $reference ): bool => $reference->private, $references ) );

		foreach ( array( 'digest_missing', 'release_incompatible' ) as $mode ) {
			$failure_mode->value = $mode;
			$inspection          = $facade->inspect_candidate( 'plugin', self::NATIVE_PLUGIN, 1, '102', 'v2.0.0', 'stable' );
			if ( 'digest_missing' === $mode ) {
				self::assertInstanceOf( ReleaseTrackingPreflight::class, $inspection );
				self::assertSame( 'digest_missing', $inspection->reason_code() );
				self::assertFalse( $inspection->ready() );
			} else {
				self::assertNull( $inspection );
			}
		}
		$failure_mode->value = 'typed';

		$current    = 'private';
		$references = array();
		self::assertNull( $facade->list_candidates( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ) );
		self::assertNull( $facade->inspect_candidate( 'plugin', self::NATIVE_PLUGIN, 1, '101', 'v2.0.0', 'stable' ) );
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

		$failure_mode->value = 'none';
		$current             = 'explicit';
		$references          = array();
		self::assertInstanceOf( RepositoryReleaseCandidateList::class, $facade->list_candidates( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ) );
		self::assertTrue( $facade->inspect_candidate( 'plugin', self::NATIVE_PLUGIN, 1, '103', 'v2.0.0', 'stable' )?->ready() );
		self::assertSame( array( 'package-profile', 'package-profile' ), self::credential_ids( $references ) );

		$failure_mode->value = 'domain';
		$references          = array();
		self::assertNull( $facade->list_candidates( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ) );
		self::assertSame( array( 'package-profile' ), self::credential_ids( $references ) );

		$failure_mode->value = 'none';
		$current             = 'private_lookup';
		$references          = array();
		self::assertNull( $facade->list_candidates( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ) );
		self::assertNull( $facade->inspect_candidate( 'plugin', self::NATIVE_PLUGIN, 1, '101', 'v2.0.0', 'stable' ) );
		self::assertSame( array(), $references );
		self::assertNull( $packages['private_lookup']->get_repository()->reference->credential_id );

		$packages['branch_public'] = $this->plugin_package( source: PackageSource::BRANCH );
		$current                   = 'branch_public';
		$profiles->profiles        = array( 'gh' => 'public-profile' );
		$references                = array();
		$preflight                 = $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertNotNull( $preflight );
		self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $preflight->code() );
		self::assertSame( array( 'public-profile' ), self::credential_ids( $references ) );
		self::assertNull( $packages['branch_public']->get_repository()->reference->credential_id );

		$packages['branch_explicit'] = $this->plugin_package( credential_id: 'package-profile', source: PackageSource::BRANCH );
		$current                     = 'branch_explicit';
		$references                  = array();
		$failure_mode->value         = 'typed';
		$preflight                   = $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertNotNull( $preflight );
		self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $preflight->code() );
		self::assertSame( array( 'package-profile', 'public-profile' ), self::credential_ids( $references ) );
		self::assertSame( 'package-profile', $packages['branch_explicit']->get_repository()->reference->credential_id );

		$references = array();
		self::assertNull( $facade->list_candidates( 'plugin', self::NATIVE_PLUGIN, 2, 'stable' ) );
		self::assertSame( array(), $references );
		self::assertInstanceOf( RepositoryReleaseCandidateList::class, $facade->list_candidates( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ) );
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
					return new RepositoryReleaseCandidateList( array() );
				}
				if ( 'status_only' === $reason->value ) {
					throw new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429 ) );
				}

				throw new ProviderRequestFailed( new ProviderFailure( $reason->value, 'http_5xx' === $reason->value ? 502 : 429 ) );
			},
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag ) use ( $reason ): RepositoryReleaseInspection {
				++$reason->inspections;
				$failure = 'public-profile' === $repository->credential_id ? ( $reason->fallback ?? $reason->value ) : $reason->value;
				if ( 'none' === $failure && 'plugin' === $type ) {
					return self::inspection( $release_id, $tag );
				}

				throw new ProviderRequestFailed( new ProviderFailure( $failure, 'http_5xx' === $failure ? 502 : 429 ) );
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
		$list       = static fn (): ?RepositoryReleaseCandidateList => $facade->list_candidates( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );

		// Anonymous public lookup that was rate-limited: the provider is reported, secondary throttling included.
		foreach ( array( 'rate_limited', 'rate_limited_secondary', 'status_only' ) as $reason->value ) {
			self::assertNull( $list(), $reason->value );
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

		// An unrelated outage is not helped by a lookup credential.
		$reason->value = 'http_5xx';
		self::assertNull( $list() );
		self::assertNull( $facade->anonymous_rate_limit_provider() );

		// A selected lookup credential, or a package credential, is already in use.
		$reason->value      = 'rate_limited';
		$profiles->profiles = array( 'gh' => 'public-profile' );
		self::assertNull( $list() );
		self::assertNull( $facade->anonymous_rate_limit_provider() );
		$profiles->profiles = array();
		$current            = 'explicit';
		self::assertNull( $list() );
		self::assertNull( $facade->anonymous_rate_limit_provider() );
		self::assertNotNull( $facade->lookup_rate_limit() );

		// A successful listing clears the previous report.
		$current = 'public';
		self::assertNull( $list() );
		self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
		$reason->value = 'none';
		self::assertInstanceOf( RepositoryReleaseCandidateList::class, $list() );
		self::assertNull( $facade->anonymous_rate_limit_provider() );

		$inspect = static fn (): ?ReleaseTrackingPreflight => $facade->inspect_candidate( 'plugin', self::NATIVE_PLUGIN, 1, '101', 'v2.0.0', 'stable' );
		$results = array();
		foreach ( array( 'rate_limited', 'rate_limited_secondary' ) as $reason->value ) {
			$results[] = $inspect()?->reason_code();
			self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
		}
		$reason->value = 'http_5xx';
		$results[]     = $inspect();
		self::assertNull( $facade->anonymous_rate_limit_provider() );
		$current            = 'explicit';
		$profiles->profiles = array( 'gh' => 'public-profile' );
		$reason->value      = 'rate_limited';
		$results[]          = $inspect()?->reason_code();
		self::assertNull( $facade->anonymous_rate_limit_provider() );
		self::assertSame( 5, $reason->inspections );

		$reason->fallback = 'none';
		$results[]        = $inspect()?->ready();
		self::assertNull( $facade->lookup_rate_limit() );
		$reason->fallback = 'http_5xx';
		$results[]        = $inspect();
		self::assertNull( $facade->lookup_rate_limit() );
		self::assertSame( 9, $reason->inspections );
		self::assertSame( array( 'rate_limited', 'rate_limited', null, 'rate_limited', true, null ), $results );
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

					throw new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 3540 ) );
				}
			);
			[ $facade ]  = $this->lookup_facade(
				$this->plugin_package(),
				$providers,
				configured: true,
				public_lookup_profile: static fn ( string $provider ): ?string => $profiles->get( $provider )
			);
			$list        = static fn (): ?RepositoryReleaseCandidateList => $facade->list_candidates( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );

			$before = time();
			self::assertNull( $list() );
			$retry_at = $facade->lookup_rate_limit()['retry_at'] ?? null;
			self::assertIsInt( $retry_at );
			self::assertGreaterThanOrEqual( $before + 3540, $retry_at );
			self::assertSame( $retry_at, $GLOBALS['ran_booster_cooldown_transients']['ran_booster_anonymous_cooldown_gh']['value'] ?? null );

			// While it lasts, an anonymous lookup is not sent and reports the same limit and retry time.
			self::assertNull( $list() );
			self::assertSame( array( null ), $credentials );
			self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
			self::assertSame( $retry_at, $facade->lookup_rate_limit()['retry_at'] ?? null );

			// A lookup credential is never paused by the anonymous cooldown.
			$profiles->profiles = array( 'gh' => 'public-profile' );
			self::assertNull( $list() );
			self::assertSame( array( null, 'public-profile' ), $credentials );
			self::assertNull( $facade->anonymous_rate_limit_provider() );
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
				if ( 'package-profile' === $repository->credential_id ) {
					throw new ProviderRequestFailed( new ProviderFailure( 'permission_denied', 403 ) );
				}

				return new RepositoryReleaseCandidateList( array() );
			}
		);
		[ $facade, $store ] = $this->lookup_facade(
			$this->plugin_package( is_private: true, credential_id: 'package-profile', source: PackageSource::BRANCH ),
			$providers,
			public_lookup_profile: static fn (): string => 'public-profile'
		);

		$preflight = $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertNotNull( $preflight );
		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $preflight->code() );
		self::assertSame( array( 'package-profile' ), self::credential_ids( $references ) );

		$references = array();
		$result     = $facade->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertFalse( $result->successful() );
		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $result->code() );
		self::assertSame( array( 'package-profile' ), self::credential_ids( $references ) );
		self::assertSame( array(), $store->transitions );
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
					'none'                => new RepositoryReleaseCandidateList( array() ),
					'fallback'            => new RepositoryReleaseCandidateList(
						array(
							self::candidate( '101', 'v3.0.0', '3.0.0', '2026-08-17T12:00:00Z', array() ),
							self::candidate( '102', 'v2.0.0', '2.0.0', '2026-08-16T12:00:00Z' ),
						)
					),
					'incompatible_budget' => new RepositoryReleaseCandidateList(
						array(
							self::candidate( '101', 'v3.0.0', '3.0.0', '2026-08-17T12:00:00Z' ),
							self::candidate( '102', 'v2.5.0', '2.5.0', '2026-08-16T12:00:00Z' ),
							self::candidate( '103', 'v2.0.0', '2.0.0', '2026-08-15T12:00:00Z' ),
						)
					),
					'channel'             => new RepositoryReleaseCandidateList( array( self::candidate( '101', 'v2.0.0-beta', '2.0.0-beta', '2026-08-17T12:00:00Z', prerelease: true ) ) ),
					'hyphenated_stable'   => new RepositoryReleaseCandidateList( array( self::candidate( '101', 'v2026-08', '2026-08', '2026-08-17T12:00:00Z' ) ) ),
					default               => new RepositoryReleaseCandidateList( array( self::candidate( '101', 'v2.0.0', '2.0.0', '2026-08-17T12:00:00Z' ) ) ),
				};
			},
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag ) use ( $mode, &$inspection_calls ): RepositoryReleaseInspection {
				unset( $type, $repository );
				++$inspection_calls;
				if ( 'incompatible_budget' === $mode->value || ( 'fallback' === $mode->value && '101' === $release_id ) ) {
					throw RepositoryReleaseRejected::for_reason( 'fallback' === $mode->value ? 'package_asset_missing' : 'release_incompatible' );
				}

				return self::inspection(
					'release_id' === $mode->value ? '999' : $release_id,
					'tag' === $mode->value ? 'v2.0.1' : $tag,
					'version' === $mode->value ? '2.0.1' : ( 'hyphenated_stable' === $mode->value ? '2026-08' : '2.0.0' ),
					'package_root' === $mode->value ? 'other' : 'example',
					'main_file' === $mode->value ? 'other.php' : 'example.php'
				);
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
			$result = $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
			self::assertNotNull( $result, $mode->value );
			self::assertSame( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, $result->code(), $mode->value );
			self::assertSame( 'release_identity_mismatch', $result->reason_code(), $mode->value );
			// The ZIP's layout is named only when that is what differs.
			self::assertSame( $expected_detail, $result->detail_text(), $mode->value );
		}

		$calls_before_fallback = $inspection_calls;
		$mode->value           = 'fallback';
		$result                = $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertNotNull( $result );
		self::assertSame( array( ReleaseTrackingPreflight::READY, 'v2.0.0', '3.0.0', 'package_asset_missing' ), array( $result->code(), $result->release_tag(), $result->detail_text(), $result->reason_code() ) );
		self::assertSame( 2, $inspection_calls - $calls_before_fallback );

		foreach ( array(
			'channel'           => array( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, 'invalid_release' ),
			'none'              => array( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, 'no_releases' ),
			'operational'       => array( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, 'provider_unavailable' ),
			'hyphenated_stable' => array( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, null ),
		) as $mode->value => [ $expected_code, $expected_reason ] ) {
			$result = $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
			self::assertNotNull( $result, $mode->value );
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
		$result              = $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertNotNull( $result );
		self::assertSame( array( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, 'release_incompatible', 'v3.0.0' ), array( $result->code(), $result->reason_code(), $result->detail_text() ) );
		self::assertSame( 2, $inspection_calls - $calls_before_budget );
		self::assertSame( array(), $store->transitions );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_preflight_looks_past_one_release_built_for_another_folder_or_main_file(): void {
		$plan                      = new class() {
			/** @var array<string, string> */
			public array $shapes = array();
			public int $releases = 3;
		};
		$inspected                 = array();
		$providers                 = $this->release_metadata_registry(
			list_releases: static function () use ( $plan ): RepositoryReleaseCandidateList {
				return new RepositoryReleaseCandidateList(
					array_slice(
						array(
							self::candidate( '101', 'v3.0.0', '3.0.0', '2026-08-17T12:00:00Z' ),
							self::candidate( '102', 'v2.5.0', '2.5.0', '2026-08-16T12:00:00Z' ),
							self::candidate( '103', 'v2.0.0', '2.0.0', '2026-08-15T12:00:00Z' ),
						),
						0,
						$plan->releases
					)
				);
			},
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
			$result         = $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
			self::assertNotNull( $result );

			return $result;
		};

		$directory = sys_get_temp_dir() . '/ran-booster-layout-skip-log-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new \RAN\Logging\TemporaryDebugCapture( $directory . '/capture.json', static fn (): int => strtotime( '2026-11-28T12:00:00Z' ) );
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		try {
			// A newest release built for another folder or main file is skipped; the next compatible release is offered.
			foreach ( array( 'root', 'main' ) as $shape ) {
				$result = $run( array( '101' => $shape ) );
				self::assertSame( array( ReleaseTrackingPreflight::READY, 'v2.5.0', '102', 'release_identity_mismatch', '3.0.0' ), array( $result->code(), $result->release_tag(), $result->release_identity(), $result->reason_code(), $result->detail_text() ), $shape );
				self::assertSame( array( '101', '102' ), $inspected, $shape );
			}
			$entries = array_column( $capture->snapshot()['entries'], 'line' );
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			if ( ! is_link( $directory ) && is_dir( $directory ) ) {
				$files = scandir( $directory );
				if ( is_array( $files ) ) {
					foreach ( $files as $entry ) {
						if ( '.' === $entry || '..' === $entry ) {
							continue;
						}
						$path = $directory . '/' . $entry;
						if ( is_link( $path ) || is_file( $path ) ) {
							// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
							unlink( $path );
						}
					}
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
				rmdir( $directory );
			}
		}
		// Each skip writes one line holding only its codes.
		self::assertSame( array_fill( 0, 2, '[ran-booster] release layout mismatch {"event":"release_layout_mismatch","outcome_code":"release_identity_mismatch"}' ), $entries );

		// After a layout skip, a listing-versus-inspection disagreement still stops the check, without naming a layout.
		foreach ( array( 'id', 'tag', 'version' ) as $shape ) {
			$result = $run(
				array(
					'101' => 'root',
					'102' => $shape,
				)
			);
			self::assertSame( array( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, 'release_identity_mismatch', '' ), array( $result->code(), $result->reason_code(), $result->detail_text() ), $shape );
		}

		// Within the two-inspection bound, the newest release names the failure: its layout ...
		foreach ( array( 'main', 'incompatible' ) as $second ) {
			$result = $run(
				array(
					'101' => 'root',
					'102' => $second,
				)
			);
			self::assertSame( array( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, 'release_identity_mismatch', 'other/example.php' ), array( $result->code(), $result->reason_code(), $result->detail_text() ), $second );
			self::assertSame( array( '101', '102' ), $inspected, $second );
		}

		// A layout too long to show is still a layout rejection, never a provider-shaped result that workflow setup accepts.
		foreach ( array(
			'single release'           => array( array( '101' => 'long' ), 1, array( '101' ) ),
			'exhausted fallback'       => array(
				array(
					'101' => 'long',
					'102' => 'root',
				),
				3,
				array( '101', '102' ),
			),
			'before a provider reject' => array(
				array(
					'101' => 'long',
					'102' => 'incompatible',
				),
				3,
				array( '101', '102' ),
			),
		) as $case => [ $case_shapes, $case_releases, $expected ] ) {
			$result = $run( $case_shapes, $case_releases );
			self::assertSame( array( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, 'release_identity_mismatch', '' ), array( $result->code(), $result->reason_code(), $result->detail_text() ), $case );
			self::assertSame( $expected, $inspected, $case );
		}

		// ... or the provider's rejection, as before.
		$result = $run(
			array(
				'101' => 'incompatible',
				'102' => 'root',
			)
		);
		self::assertSame( array( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, 'release_incompatible', 'v3.0.0' ), array( $result->code(), $result->reason_code(), $result->detail_text() ) );
		self::assertSame( array( '101', '102' ), $inspected );
		self::assertSame( array(), $store->transitions );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_enable_reports_why_no_release_was_eligible_and_inspects_zip_less_releases(): void {
		$package = $this->plugin_package( source: PackageSource::BRANCH );
		$store   = new RuntimeReleaseStore();
		$lock    = new RuntimeUpdaterLock();
		$one     = array( 'example.zip' );
		$two     = array( 'a.zip', 'b.zip' );
		// Each row: [ newest_assets, second_assets, inspect_reason, expected_reason, expected_inspections, expected_detail, newest_tag ].
		$cases = array(
			'none'                => array( array(), array(), 'release_incompatible', 'no_releases', 0, '', 'v3.0.0' ),
			// The listing's asset names are not trusted to be complete, so a release listed without a ZIP is still inspected.
			// They only choose the wording after inspection has rejected the release.
			'no_zip'              => array( array(), array(), 'package_asset_missing', 'package_asset_missing', 2, 'v3.0.0', 'v3.0.0' ),
			'two_zips'            => array( $two, $two, 'package_asset_ambiguous', 'package_asset_ambiguous', 2, 'v3.0.0', 'v3.0.0' ),
			'incompatible'        => array( $one, $one, 'release_incompatible', 'release_incompatible', 2, 'v3.0.0', 'v3.0.0' ),
			// The newest release names the reason even when the one before it was rejected differently.
			'newest_one'          => array( $one, array(), 'release_incompatible', 'release_incompatible', 2, 'v3.0.0', 'v3.0.0' ),
			'newest_none'         => array( array(), $two, 'package_asset_missing', 'package_asset_missing', 2, 'v3.0.0', 'v3.0.0' ),
			// A provider's own reason wins only when Core has copy for it; a known code without copy, an unknown
			// one and a malformed one fall back to the reason the listing shows.
			'detail_explained'    => array( $one, array(), 'package_asset_ambiguous', 'package_asset_ambiguous', 2, 'v3.0.0', 'v3.0.0' ),
			'digest_missing'      => array( array(), array(), 'digest_missing', 'digest_missing', 2, 'v3.0.0', 'v3.0.0' ),
			'digest_failure_wins' => array( array(), array(), 'release_incompatible', 'release_incompatible', 2, 'v3.0.0', 'v3.0.0' ),
			'detail_known'        => array( $one, array(), 'package_header_missing', 'release_incompatible', 2, 'v3.0.0', 'v3.0.0' ),
			// A tag with a character a redirect cannot carry gives no detail, so the generic copy is used.
			'plus_tag'            => array( array(), array(), 'package_asset_missing', 'package_asset_missing', 2, '', 'v3.0.0+build.1' ),
			'detail_other'        => array( $one, array(), 'release_incompatible', 'release_incompatible', 2, 'v3.0.0', 'v3.0.0' ),
			'detail_bad'          => array( $two, array(), 'package_asset_ambiguous', 'package_asset_ambiguous', 2, 'v3.0.0', 'v3.0.0' ),
			// A failure the provider carries wins over its legacy detail and over the listing's ZIP count; one Core has
			// no wording for falls back to the listing.
			'failure_missing'     => array( $two, array(), 'package_asset_missing', 'package_asset_missing', 2, 'v3.0.0', 'v3.0.0' ),
			'failure_generic'     => array( $two, array(), 'release_incompatible', 'release_incompatible', 2, 'v3.0.0', 'v3.0.0' ),
			'failure_wins'        => array( $one, array(), 'package_asset_missing', 'package_asset_missing', 2, 'v3.0.0', 'v3.0.0' ),
			'failure_other'       => array( $two, array(), 'package_asset_ambiguous', 'package_asset_ambiguous', 2, 'v3.0.0', 'v3.0.0' ),
		);

		$mode         = new class() {
			public string $value = 'none';
		};
		$inspections  = 0;
		$providers    = $this->release_metadata_registry(
			list_releases: static function () use ( $mode, $cases ): RepositoryReleaseCandidateList {
				if ( 'none' === $mode->value ) {
					return new RepositoryReleaseCandidateList( array() );
				}
				[ $newest_assets, $second_assets, , , , , $newest_tag ] = $cases[ $mode->value ];

				return new RepositoryReleaseCandidateList(
					array(
						self::candidate( '101', $newest_tag, '3.0.0', '2026-08-17T12:00:00Z', $newest_assets ),
						self::candidate( '102', 'v2.0.0', '2.0.0', '2026-08-16T12:00:00Z', $second_assets ),
						self::candidate( '103', 'v1.0.0', '1.0.0', '2026-08-15T12:00:00Z', $newest_assets ),
					)
				);
			},
			inspect: static function () use ( &$inspections, $mode, $cases ): RepositoryReleaseInspection {
				++$inspections;
				throw RepositoryReleaseRejected::for_reason( $cases[ $mode->value ][2] );
			}
		);
		$build_facade = fn (): NativeReleaseTrackingFacade => $this->lookup_facade( $package, $providers, store: $store, lock: $lock )[0];

		foreach ( $cases as $case => [ , , , $reason, $expected_inspections, $detail ] ) {
			$mode->value = $case;
			$inspections = 0;
			$result      = $build_facade()->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );

			self::assertFalse( $result->successful(), $case );
			self::assertSame( 'release_unavailable', $result->code(), $case );
			self::assertSame( $reason, $result->reason(), $case );
			self::assertSame( $detail, $result->detail(), $case );
			self::assertSame( $expected_inspections, $inspections, $case );
		}
		self::assertSame( array(), $store->transitions );

		$this->repository_rows[ "plugin\0" . self::NATIVE_PLUGIN ]->source = 'unknown';
		$guard = $build_facade()->enable( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertSame( 'release_unavailable', $guard->code() );
		self::assertSame( '', $guard->reason() );
	}

	public function test_provider_preflight_requires_the_complete_read_facet_set_before_remote_work(): void {
		[ $facade, $store, $lock ] = $this->lookup_facade(
			$this->plugin_package( provider: 'partial', source: PackageSource::BRANCH ),
			$this->metadata_only_registry( 'partial', 'https://partial.example/' )
		);

		self::assertSame(
			ReleaseTrackingEligibility::UNSUPPORTED_PROVIDER,
			$facade->status( 'plugin', self::NATIVE_PLUGIN )->eligibility()->code()
		);
		self::assertNull( $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' ) );
		self::assertSame( array(), $store->transitions );
		self::assertSame( 0, $lock->acquires );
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

					return new RepositoryReleaseCandidateList( array() );
				}
			),
			registrar_providers: $this->release_metadata_registry(),
			update_uri: 'https://bitbucket.example/owner/example'
		);

		$result = $facade->preflight( 'plugin', self::NATIVE_PLUGIN, 1, 'stable' );
		self::assertNotNull( $result );
		self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $result->code() );
		self::assertSame( 'no_releases', $result->reason_code() );
		self::assertSame( 1, $list_calls );
		self::assertSame( array(), $store->transitions );
		self::assertSame( 0, $lock->acquires );
	}

	private function plugin_package(
		bool $is_private = false,
		string $credential_id = '',
		string $provider = 'gh',
		PackageSource $source = PackageSource::RELEASE_ASSET
	): Package {
		return $this->package(
			'plugin',
			self::NATIVE_PLUGIN,
			'example',
			DeploymentPolicy::MANUAL,
			is_private: $is_private,
			credential_id: $credential_id,
			provider: $provider,
			source: $source
		);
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
		string $update_uri = 'https://github.com/owner/example',
		?RuntimeReleaseStore $store = null,
		?RuntimeUpdaterLock $lock = null
	): array {
		$plugins = $this->createStub( PluginRepository::class );
		if ( $package instanceof \Closure ) {
			$plugins->method( 'booster_plugin_from_file' )->willReturnCallback( $package );
		} else {
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		}
		$themes  = $this->createStub( ThemeRepository::class );
		$store ??= new RuntimeReleaseStore(
			$configured ? array( "plugin\0" . self::NATIVE_PLUGIN => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) : array()
		);
		$lock  ??= new RuntimeUpdaterLock();
		$this->install_update_uri_fixture( 'plugin', self::NATIVE_PLUGIN, $update_uri );
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $registrar_providers ?? $providers ),
			$lock,
			$providers,
			public_lookup_profile: $public_lookup_profile
		);

		return array( $facade, $store, $lock );
	}

	/**
	 * @param list<string> $assets
	 */
	private static function candidate(
		string $id,
		string $tag,
		string $version,
		string $published_at,
		array $assets = array( 'example.zip' ),
		bool $prerelease = false
	): RepositoryReleaseCandidate {
		return new RepositoryReleaseCandidate( $id, $tag, $version, $prerelease, $published_at, $assets );
	}

	private static function inspection(
		string $release_id = '101',
		string $tag = 'v2.0.0',
		string $version = '2.0.0',
		string $package_root = 'example',
		string $main_file = 'example.php'
	): RepositoryReleaseInspection {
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
