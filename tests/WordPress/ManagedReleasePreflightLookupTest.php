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
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseTargetRegistrar;

final class ManagedReleasePreflightLookupTest extends ManagedReleaseRuntimeTestCase {

	public function test_managed_release_reads_without_secret_authority_skip_the_default_lookup_profile(): void {
		$packages = array(
			'public'   => $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL ),
			'explicit' => $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, credential_id: 'package-profile' ),
		);
		$current  = 'public';
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( &$packages, &$current ): Package {
				return $packages[ $current ];
			}
		);
		$themes     = $this->createStub( ThemeRepository::class );
		$store      = new RuntimeReleaseStore( array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		$lock       = new RuntimeUpdaterLock();
		$references = array();
		$providers  = $this->release_metadata_registry(
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The release-runtime fixture callback retains the registered provider callable signature while returning a controlled result.
			list_releases: static function ( string $type, RepositoryReference $repository, string $channel ) use ( &$references ): RepositoryReleaseCandidateList {
				$references[] = $repository->credential_id;
				if ( 'package-profile' === $repository->credential_id ) {
					throw new ProviderRequestFailed( new ProviderFailure( 'http_5xx', 503 ) );
				}
				return new RepositoryReleaseCandidateList( array() );
			},
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The release-runtime fixture callback retains the registered provider callable signature while returning a controlled result.
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag, string $channel ) use ( &$references ): RepositoryReleaseInspection {
				$references[] = $repository->credential_id;
				if ( 'package-profile' === $repository->credential_id ) {
					throw new ProviderRequestFailed( new ProviderFailure( 'http_5xx', 503 ) );
				}
				return new RepositoryReleaseInspection( $release_id, $tag, '2.0.0', str_repeat( 'a', 40 ), 'example', 'example.php', 'v1:' . str_repeat( 'b', 64 ) );
			}
		);
		$facade                                   = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true,
			public_lookup_profile: static fn (): string => 'public-profile'
		);
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		try {
			$nonce = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' );
			self::assertInstanceOf( RepositoryReleaseCandidateList::class, $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $nonce ) );
			$nonce = $facade->nonce_action( 'inspect_candidate', 'plugin', 'example/example.php', 1, 'stable' );
			self::assertTrue( $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '101', 'v2.0.0', 'stable', $nonce )?->ready() );

			// A failed read under the package's own credential never falls back to the default lookup profile.
			$current = 'explicit';
			$nonce   = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' );
			self::assertNull( $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $nonce ) );
			$nonce = $facade->nonce_action( 'inspect_candidate', 'plugin', 'example/example.php', 1, 'stable' );
			self::assertNull( $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '101', 'v2.0.0', 'stable', $nonce ) );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_capability_checks'] );
		}

		self::assertSame( array( null, null, 'package-profile', 'package-profile' ), $references );
	}

	public function test_managed_release_reads_use_the_configured_public_lookup_profile_without_replacing_package_credentials(): void {
		$packages = array(
			'public'         => $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL ),
			'explicit'       => $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, credential_id: 'package-profile' ),
			'private'        => $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, is_private: true, credential_id: 'private-profile' ),
			'private_lookup' => $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, is_private: true ),
		);
		$current  = 'public';
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( &$packages, &$current ): Package {
				return $packages[ $current ];
			}
		);
		$themes             = $this->createStub( ThemeRepository::class );
		$store              = new RuntimeReleaseStore(
			array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);
		$lock               = new RuntimeUpdaterLock();
		$profiles           = new InMemoryPublicRepositoryLookupProfileStore();
		$profiles->profiles = array( 'gh' => 'public-profile' );
		$references         = array();
		$failure_mode       = new class() {
			public string $value = 'typed';
		};
		$providers          = $this->release_metadata_registry(
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The release-runtime fixture callback retains the registered factory or provider callable signature while returning a controlled result.
			list_releases: static function ( string $type, RepositoryReference $repository, string $channel ) use ( &$references, &$failure_mode ): RepositoryReleaseCandidateList {
				$references[] = $repository;
				if ( in_array( $repository->credential_id, array( 'package-profile', 'private-profile' ), true ) ) {
					if ( 'typed' === $failure_mode->value ) {
						throw new ProviderRequestFailed( new ProviderFailure( 'http_5xx', 503 ) );
					}
					if ( 'domain' === $failure_mode->value ) {
						throw new \RuntimeException( 'Fixture domain failure.' );
					}
				}

				return new RepositoryReleaseCandidateList( array() );
			},
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The release-runtime fixture callback retains the registered factory or provider callable signature while returning a controlled result.
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag, string $channel ) use ( &$references, &$failure_mode ): RepositoryReleaseInspection {
				$references[] = $repository;
				if ( in_array( $failure_mode->value, array( 'digest_missing', 'release_incompatible' ), true ) ) {
					throw RepositoryReleaseRejected::for_reason( $failure_mode->value );
				}
				if ( in_array( $repository->credential_id, array( 'package-profile', 'private-profile' ), true ) ) {
					if ( 'typed' === $failure_mode->value ) {
						throw new ProviderRequestFailed( new ProviderFailure( 'http_5xx', 503 ) );
					}
					if ( 'domain' === $failure_mode->value ) {
						throw new \RuntimeException( 'Fixture domain failure.' );
					}
				}

				return new RepositoryReleaseInspection( $release_id, $tag, '2.0.0', str_repeat( 'a', 40 ), 'example', 'example.php', 'v1:' . str_repeat( 'b', 64 ) );
			}
		);
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true,
			public_lookup_profile: static fn ( string $provider ): ?string => $profiles->get( $provider )
		);

		foreach ( array( 'public', 'explicit' ) as $current ) {
			$nonce = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' );
			self::assertInstanceOf( RepositoryReleaseCandidateList::class, $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $nonce ) );
			$nonce = $facade->nonce_action( 'inspect_candidate', 'plugin', 'example/example.php', 1, 'stable' );
			self::assertTrue( $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '101', 'v2.0.0', 'stable', $nonce )?->ready() );
		}

		self::assertSame( array( 'public-profile', 'public-profile', 'package-profile', 'public-profile', 'package-profile', 'public-profile' ), array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references ) );
		self::assertSame( array( false, false, false, false, false, false ), array_map( static fn ( RepositoryReference $reference ): bool => $reference->private, $references ) );

		foreach ( array( 'digest_missing', 'release_incompatible' ) as $mode ) {
			$failure_mode->value = $mode;
			$inspection          = $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '102', 'v2.0.0', 'stable', $nonce );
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
		$nonce      = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' );
		self::assertNull( $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $nonce ) );
		$nonce = $facade->nonce_action( 'inspect_candidate', 'plugin', 'example/example.php', 1, 'stable' );
		self::assertNull( $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '101', 'v2.0.0', 'stable', $nonce ) );
		self::assertSame( array( 'private-profile', 'private-profile' ), array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references ) );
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
		$nonce               = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' );
		self::assertInstanceOf( RepositoryReleaseCandidateList::class, $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $nonce ) );
		$nonce = $facade->nonce_action( 'inspect_candidate', 'plugin', 'example/example.php', 1, 'stable' );
		self::assertTrue( $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '101', 'v2.0.0', 'stable', $nonce )?->ready() );
		self::assertSame( array( 'package-profile', 'package-profile' ), array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references ) );

		$failure_mode->value = 'domain';
		$references          = array();
		$nonce               = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' );
		self::assertNull( $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $nonce ) );
		self::assertSame( array( 'package-profile' ), array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references ) );

		$failure_mode->value = 'none';
		$current             = 'private_lookup';
		$references          = array();
		$nonce               = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' );
		self::assertNull( $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $nonce ) );
		$nonce = $facade->nonce_action( 'inspect_candidate', 'plugin', 'example/example.php', 1, 'stable' );
		self::assertNull( $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '101', 'v2.0.0', 'stable', $nonce ) );
		self::assertSame( array(), $references );
		self::assertNull( $packages['private_lookup']->get_repository()->reference->credential_id );

		$packages['branch_public'] = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);
		$current                   = 'branch_public';
		$profiles->profiles        = array( 'gh' => 'public-profile' );
		$references                = array();
		$nonce                     = $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 1, 'stable' );
		$preflight                 = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
		self::assertNotNull( $preflight );
		self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $preflight->code() );
		self::assertSame( array( 'public-profile' ), array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references ) );
		self::assertNull( $packages['branch_public']->get_repository()->reference->credential_id );

		$packages['branch_explicit'] = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			credential_id: 'package-profile',
			source: PackageSource::BRANCH
		);
		$current                     = 'branch_explicit';
		$references                  = array();
		$failure_mode->value         = 'typed';
		$nonce                       = $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 1, 'stable' );
		$preflight                   = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
		self::assertNotNull( $preflight );
		self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $preflight->code() );
		self::assertSame( array( 'package-profile', 'public-profile' ), array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references ) );
		self::assertSame( 'package-profile', $packages['branch_explicit']->get_repository()->reference->credential_id );

		$references = array();
		$nonce      = $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' );
		self::assertNull( $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', 'invalid' ) );
		self::assertNull( $facade->list_candidates( 'plugin', 'example/example.php', 2, 'stable', $nonce ) );
		self::assertSame( array(), $references );
		self::assertInstanceOf( RepositoryReleaseCandidateList::class, $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $nonce ) );
		self::assertSame( array( 'package-profile', 'public-profile' ), array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references ) );
		self::assertSame( PackageSource::BRANCH, $packages['branch_explicit']->get_source() );
	}

	public function test_only_an_anonymous_rate_limited_public_listing_reports_a_lookup_hint_provider(): void {
		$packages = array(
			'public'   => $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL ),
			'explicit' => $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, credential_id: 'package-profile' ),
		);
		$current  = 'public';
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static function () use ( &$packages, &$current ): Package {
				return $packages[ $current ];
			}
		);
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore(
			array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);
		$lock      = new RuntimeUpdaterLock();
		$profiles  = new InMemoryPublicRepositoryLookupProfileStore();
		$reason    = new class() {
			public string $value     = 'rate_limited';
			public int $inspections  = 0;
			public ?string $fallback = null;
		};
		$providers = $this->release_metadata_registry(
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The release-runtime fixture callback retains the registered factory or provider callable signature while returning a controlled result.
			list_releases: static function ( string $type, RepositoryReference $repository, string $channel ) use ( $reason ): RepositoryReleaseCandidateList {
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
				$failure = 'public-profile' === $repository->credential_id ? $reason->fallback ?? $reason->value : $reason->value;
				if ( 'none' === $failure && 'plugin' === $type ) {
					return new RepositoryReleaseInspection( $release_id, $tag, '2.0.0', str_repeat( 'a', 40 ), 'example', 'example.php', 'v1:' . str_repeat( 'b', 64 ) );
				}
				throw new ProviderRequestFailed( new ProviderFailure( $failure, 'http_5xx' === $failure ? 502 : 429 ) );
			}
		);
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true,
			public_lookup_profile: static fn ( string $provider ): ?string => $profiles->get( $provider )
		);
		$list   = static function () use ( $facade ): ?RepositoryReleaseCandidateList {
			return $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' ) );
		};

		// Anonymous public lookup that was rate-limited: the provider is reported, secondary throttling included.
		self::assertNull( $list() );
		self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
		$reason->value = 'rate_limited_secondary';
		self::assertNull( $list() );
		self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
		// A limit reported only by its HTTP status still names the provider, with no time.
		$reason->value = 'status_only';
		self::assertNull( $list() );
		self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
		self::assertSame(
			array(
				'provider' => $providers->metadata()['gh']->label,
				'retry_at' => null,
			),
			$facade->lookup_rate_limit()
		);
		$reason->value = 'rate_limited_secondary';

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
		$inspect = static fn (): ?ReleaseTrackingPreflight => $facade->inspect_candidate( 'plugin', 'example/example.php', 1, '101', 'v2.0.0', 'stable', $facade->nonce_action( 'inspect_candidate', 'plugin', 'example/example.php', 1, 'stable' ) );
		$results = array();
		foreach ( array( 'rate_limited', 'rate_limited_secondary' ) as $rate_limit ) {
			$reason->value = $rate_limit;
			$results[]     = $inspect()?->reason_code();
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
		$plugins                                    = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL ) );
		$themes    = $this->createStub( ThemeRepository::class );
		$store     = new RuntimeReleaseStore(
			array( "plugin\0example/example.php" => new ManagedReleaseConfiguration( 'example', 'example.php' ) )
		);
		$lock      = new RuntimeUpdaterLock();
		$profiles  = new InMemoryPublicRepositoryLookupProfileStore();
		$calls     = new class() {
			/** @var list<?string> */
			public array $credentials = array();
		};
		$providers = $this->release_metadata_registry(
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The release-runtime fixture callback retains the registered provider callable signature while returning a controlled result.
			list_releases: static function ( string $type, RepositoryReference $repository, string $channel ) use ( $calls ): RepositoryReleaseCandidateList {
				$calls->credentials[] = $repository->credential_id;

				throw new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 3540 ) );
			}
		);
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true,
			public_lookup_profile: static fn ( string $provider ): ?string => $profiles->get( $provider )
		);
		$list   = static fn (): ?RepositoryReleaseCandidateList => $facade->list_candidates( 'plugin', 'example/example.php', 1, 'stable', $facade->nonce_action( 'list_candidates', 'plugin', 'example/example.php', 1, 'stable' ) );

		$before = time();
		self::assertNull( $list() );
		$retry_at = $facade->lookup_rate_limit()['retry_at'] ?? null;
		self::assertIsInt( $retry_at );
		self::assertGreaterThanOrEqual( $before + 3540, $retry_at );
		self::assertSame( $retry_at, $GLOBALS['ran_booster_cooldown_transients']['ran_booster_anonymous_cooldown_gh']['value'] ?? null );

		// While it lasts, an anonymous lookup is not sent and reports the same limit and retry time.
		self::assertNull( $list() );
		self::assertSame( array( null ), $calls->credentials );
		self::assertSame( 'gh', $facade->anonymous_rate_limit_provider() );
		self::assertSame( $retry_at, $facade->lookup_rate_limit()['retry_at'] ?? null );

		// A lookup credential is never paused by the anonymous cooldown.
		$profiles->profiles = array( 'gh' => 'public-profile' );
		self::assertNull( $list() );
		self::assertSame( array( null, 'public-profile' ), $calls->credentials );
		self::assertNull( $facade->anonymous_rate_limit_provider() );
		unset( $GLOBALS['ran_booster_cooldown_transients'] );
	}

	public function test_private_enable_preflight_uses_only_the_saved_package_credential(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			is_private: true,
			credential_id: 'package-profile',
			source: PackageSource::BRANCH
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes     = $this->createStub( ThemeRepository::class );
		$store      = new RuntimeReleaseStore();
		$lock       = new RuntimeUpdaterLock();
		$references = array();
		$providers  = $this->release_metadata_registry(
			list_releases: static function ( string $type, RepositoryReference $repository, string $channel ) use ( &$references ): RepositoryReleaseCandidateList {
				unset( $type, $channel );
				$references[] = $repository;
				if ( 'package-profile' === $repository->credential_id ) {
					throw new ProviderRequestFailed( new ProviderFailure( 'permission_denied', 403 ) );
				}

				return new RepositoryReleaseCandidateList( array() );
			}
		);
		$facade     = $this->facade(
			$plugins,
			$themes,
			$store,
			new ManagedReleaseTargetRegistrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool => hash_equals( $action, $nonce ),
			metadata_eligible: static fn (): bool => true,
			public_lookup_profile: static fn (): string => 'public-profile'
		);

		$preflight_nonce = $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 1, 'stable' );
		$preflight       = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $preflight_nonce );
		self::assertNotNull( $preflight );
		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $preflight->code() );
		self::assertSame(
			array( 'package-profile' ),
			array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references )
		);

		$references   = array();
		$enable_nonce = $facade->nonce_action( 'enable', 'plugin', 'example/example.php', 1 );
		$result       = $facade->enable( 'plugin', 'example/example.php', 1, 'stable', $enable_nonce );

		self::assertFalse( $result->successful() );
		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $result->code() );
		self::assertSame(
			array( 'package-profile' ),
			array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $references )
		);
		self::assertSame( array(), $store->transitions );
	}

	public function test_provider_preflight_fails_closed_across_identity_channel_and_operational_boundaries(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes           = $this->createStub( ThemeRepository::class );
		$store            = new RuntimeReleaseStore();
		$lock             = new RuntimeUpdaterLock();
		$mode             = new class() {
			public string $value = 'release_id';
		};
		$inspection_calls = 0;
		$providers        = $this->release_metadata_registry(
			list_releases: static function () use ( &$mode ): RepositoryReleaseCandidateList {
				if ( 'operational' === $mode->value ) {
					throw new \RuntimeException( 'token=must-not-escape' );
				}
				if ( 'none' === $mode->value ) {
					return new RepositoryReleaseCandidateList( array() );
				}
				if ( 'fallback' === $mode->value ) {
					return new RepositoryReleaseCandidateList(
						array(
							new RepositoryReleaseCandidate( '101', 'v3.0.0', '3.0.0', false, '2026-08-17T12:00:00Z', array() ),
							new RepositoryReleaseCandidate( '102', 'v2.0.0', '2.0.0', false, '2026-08-16T12:00:00Z', array( 'example.zip' ) ),
						)
					);
				}
				if ( 'incompatible_budget' === $mode->value ) {
					return new RepositoryReleaseCandidateList(
						array(
							new RepositoryReleaseCandidate( '101', 'v3.0.0', '3.0.0', false, '2026-08-17T12:00:00Z', array( 'example.zip' ) ),
							new RepositoryReleaseCandidate( '102', 'v2.5.0', '2.5.0', false, '2026-08-16T12:00:00Z', array( 'example.zip' ) ),
							new RepositoryReleaseCandidate( '103', 'v2.0.0', '2.0.0', false, '2026-08-15T12:00:00Z', array( 'example.zip' ) ),
						)
					);
				}

				$prerelease = 'channel' === $mode->value;
				$version    = 'hyphenated_stable' === $mode->value ? '2026-08' : ( $prerelease ? '2.0.0-beta' : '2.0.0' );
				return new RepositoryReleaseCandidateList(
					array(
						new RepositoryReleaseCandidate(
							'101',
							$prerelease ? 'v2.0.0-beta' : ( 'hyphenated_stable' === $mode->value ? 'v2026-08' : 'v2.0.0' ),
							$version,
							$prerelease,
							'2026-08-17T12:00:00Z',
							array( 'example.zip' )
						),
					)
				);
			},
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag, string $channel ) use ( &$mode, &$inspection_calls ): RepositoryReleaseInspection {
				++$inspection_calls;
				unset( $type, $repository, $channel );
				if ( 'incompatible_budget' === $mode->value || ( 'fallback' === $mode->value && '101' === $release_id ) ) {
					throw RepositoryReleaseRejected::for_reason( 'fallback' === $mode->value ? 'package_asset_missing' : 'release_incompatible' );
				}

				return new RepositoryReleaseInspection(
					'release_id' === $mode->value ? '999' : $release_id,
					'tag' === $mode->value ? 'v2.0.1' : $tag,
					'version' === $mode->value ? '2.0.1' : ( 'hyphenated_stable' === $mode->value ? '2026-08' : '2.0.0' ),
					str_repeat( 'a', 40 ),
					'package_root' === $mode->value ? 'other' : 'example',
					'main_file' === $mode->value ? 'other.php' : 'example.php',
					'v1:' . str_repeat( 'b', 64 )
				);
			}
		);
		$facade           = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar(
				$plugins,
				$themes,
				$store,
				$lock,
				$providers
			),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);
		$nonce            = $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 1, 'stable' );

		foreach ( array( 'release_id', 'tag', 'version', 'package_root', 'main_file' ) as $mode->value ) {
			$result = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
			self::assertNotNull( $result );
			self::assertSame( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, $result->code(), $mode->value );
			self::assertSame( 'release_identity_mismatch', $result->reason_code(), $mode->value );
			// The ZIP's layout is named only when that is what differs.
			self::assertSame(
				array(
					'package_root' => 'other/example.php',
					'main_file'    => 'example/other.php',
				)[ $mode->value ] ?? '',
				$result->detail_text(),
				$mode->value
			);
		}

		$calls_before_fallback = $inspection_calls;
		$mode->value           = 'fallback';
		$result                = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
		self::assertNotNull( $result );
		self::assertSame( ReleaseTrackingPreflight::READY, $result->code() );
		self::assertSame( 'v2.0.0', $result->release_tag() );
		self::assertSame( '3.0.0', $result->detail_text() );
		self::assertSame( 'package_asset_missing', $result->reason_code() );
		self::assertSame( 2, $inspection_calls - $calls_before_fallback );

		$mode->value = 'channel';
		$result      = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
		self::assertNotNull( $result );
		self::assertSame( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, $result->code() );
		self::assertSame( 'invalid_release', $result->reason_code() );

		$mode->value = 'none';
		$result      = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
		self::assertNotNull( $result );
		self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $result->code() );
		self::assertSame( 'no_releases', $result->reason_code() );

		$mode->value = 'operational';
		$result      = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
		self::assertNotNull( $result );
		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $result->code() );
		self::assertSame( 'provider_unavailable', $result->reason_code() );
		self::assertStringNotContainsString( 'token', $result->reason_code() );

		$mode->value = 'hyphenated_stable';
		$result      = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
		self::assertNotNull( $result );
		self::assertSame( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $result->code() );

		$calls_before_budget = $inspection_calls;
		$mode->value         = 'incompatible_budget';
		$result              = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
		self::assertNotNull( $result );
		self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $result->code() );
		self::assertSame( 'release_incompatible', $result->reason_code() );
		self::assertSame( 'v3.0.0', $result->detail_text() );
		self::assertSame( 2, $inspection_calls - $calls_before_budget );
		self::assertSame( array(), $store->transitions );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_preflight_looks_past_one_release_built_for_another_folder_or_main_file(): void {
		$package = $this->package( 'plugin', 'example/example.php', 'example', DeploymentPolicy::MANUAL, source: PackageSource::BRANCH );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$store     = new RuntimeReleaseStore();
		$lock      = new RuntimeUpdaterLock();
		$plan      = new \stdClass();
		$inspected = array();
		$providers = $this->release_metadata_registry(
			list_releases: static fn (): RepositoryReleaseCandidateList => new RepositoryReleaseCandidateList(
				array_slice(
					array(
						new RepositoryReleaseCandidate( '101', 'v3.0.0', '3.0.0', false, '2026-08-17T12:00:00Z', array( 'example.zip' ) ),
						new RepositoryReleaseCandidate( '102', 'v2.5.0', '2.5.0', false, '2026-08-16T12:00:00Z', array( 'example.zip' ) ),
						new RepositoryReleaseCandidate( '103', 'v2.0.0', '2.0.0', false, '2026-08-15T12:00:00Z', array( 'example.zip' ) ),
					),
					0,
					$plan->releases ?? 3
				)
			),
			inspect: static function ( string $type, RepositoryReference $repository, string $release_id, string $tag, string $channel ) use ( $plan, &$inspected ): RepositoryReleaseInspection {
				unset( $type, $repository, $channel );
				$inspected[] = $release_id;
				$shape       = $plan->value[ $release_id ] ?? 'ok';
				if ( 'incompatible' === $shape ) {
					throw RepositoryReleaseRejected::for_reason( 'release_incompatible' );
				}

				return new RepositoryReleaseInspection(
					'id' === $shape ? '999' : $release_id,
					'tag' === $shape ? 'v9.9.9' : $tag,
					'version' === $shape ? '9.9.9' : ltrim( $tag, 'v' ),
					str_repeat( 'a', 40 ),
					match ( $shape ) {
						'root' => 'other',
						// A valid folder whose layout is too long to show as detail.
						'long' => str_repeat( 'a', 150 ),
						default => 'example',
					},
					'main' === $shape ? 'other.php' : 'example.php',
					'v1:' . str_repeat( 'b', 64 )
				);
			}
		);
		$facade    = $this->facade( $plugins, $this->createStub( ThemeRepository::class ), $store, $this->registrar( $plugins, $this->createStub( ThemeRepository::class ), $store, $lock, $providers ), $lock, $providers, static fn (): bool => true, static fn (): bool => true, metadata_eligible: static fn (): bool => true );
		$nonce     = $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 1, 'stable' );
		$run       = static function ( array $shapes, int $releases = 3 ) use ( $facade, $nonce, $plan, &$inspected ): ReleaseTrackingPreflight {
			$plan->value    = $shapes;
			$plan->releases = $releases;
			$inspected      = array();
			$result         = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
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
				self::assertSame( ReleaseTrackingPreflight::READY, $result->code(), $shape );
				self::assertSame( array( 'v2.5.0', '102', 'release_identity_mismatch', '3.0.0' ), array( $result->release_tag(), $result->release_identity(), $result->reason_code(), $result->detail_text() ), $shape );
				self::assertSame( array( '101', '102' ), $inspected, $shape );
			}
			$entries = array_column( $capture->snapshot()['entries'], 'line' );
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			foreach ( (array) glob( $directory . '/*' ) as $path ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
				unlink( (string) $path );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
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
		) as $case => [ $shapes, $releases, $expected ] ) {
			$result = $run( $shapes, $releases );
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
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			source: PackageSource::BRANCH
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes      = $this->createStub( ThemeRepository::class );
		$store       = new RuntimeReleaseStore();
		$lock        = new RuntimeUpdaterLock();
		$mode        = new class() {
			public string $value = 'none';
		};
		$inspections = 0;
		$providers   = $this->release_metadata_registry(
			list_releases: static function () use ( &$mode ): RepositoryReleaseCandidateList {
				// The asset names the listing shows for the newest release and for the one before it.
				$names = array(
					'no_zip'           => array( array(), array() ),
					'two_zips'         => array( array( 'a.zip', 'b.zip' ), array( 'a.zip', 'b.zip' ) ),
					'incompatible'     => array( array( 'example.zip' ), array( 'example.zip' ) ),
					'newest_one'       => array( array( 'example.zip' ), array() ),
					'newest_none'      => array( array(), array( 'a.zip', 'b.zip' ) ),
					'detail_known'     => array( array( 'example.zip' ), array() ),
					'detail_explained' => array( array( 'example.zip' ), array() ),
					'plus_tag'         => array( array(), array() ),
					'detail_other'     => array( array( 'example.zip' ), array() ),
					'detail_bad'       => array( array( 'a.zip', 'b.zip' ), array() ),
					'failure_missing'  => array( array( 'a.zip', 'b.zip' ), array() ),
					'failure_generic'  => array( array( 'a.zip', 'b.zip' ), array() ),
					'failure_wins'     => array( array( 'example.zip' ), array() ),
					'failure_other'    => array( array( 'a.zip', 'b.zip' ), array() ),
				)[ $mode->value ] ?? array( array(), array() );
				return new RepositoryReleaseCandidateList(
					'none' === $mode->value
						? array()
						: array(
							new RepositoryReleaseCandidate( '101', 'plus_tag' === $mode->value ? 'v3.0.0+build.1' : 'v3.0.0', '3.0.0', false, '2026-08-17T12:00:00Z', $names[0] ),
							new RepositoryReleaseCandidate( '102', 'v2.0.0', '2.0.0', false, '2026-08-16T12:00:00Z', $names[1] ),
							new RepositoryReleaseCandidate( '103', 'v1.0.0', '1.0.0', false, '2026-08-15T12:00:00Z', $names[0] ),
						)
				);
			},
			inspect: static function () use ( &$inspections, &$mode ): RepositoryReleaseInspection {
				++$inspections;
				throw RepositoryReleaseRejected::for_reason(
					array(
						'no_zip'              => 'package_asset_missing',
						'two_zips'            => 'package_asset_ambiguous',
						'newest_none'         => 'package_asset_missing',
						'plus_tag'            => 'package_asset_missing',
						'detail_known'        => 'package_header_missing',
						'detail_explained'    => 'package_asset_ambiguous',
						'digest_missing'      => 'digest_missing',
						'digest_failure_wins' => 'release_incompatible',
						'detail_other'        => 'release_incompatible',
						'detail_bad'          => 'package_asset_ambiguous',
						'failure_missing'     => 'package_asset_missing',
						'failure_generic'     => 'release_incompatible',
						'failure_wins'        => 'package_asset_missing',
						'failure_other'       => 'package_asset_ambiguous',
					)[ $mode->value ] ?? 'release_incompatible'
				);
			}
		);
		$facade      = fn (): NativeReleaseTrackingFacade => $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar( $plugins, $themes, $store, $lock, $providers ),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);

		foreach ( array(
			'none'                => array( 'no_releases', 0, '' ),
			// The listing's asset names are not trusted to be complete, so a release listed without a ZIP is still inspected.
			// They only choose the wording after inspection has rejected the release.
			'no_zip'              => array( 'package_asset_missing', 2, 'v3.0.0' ),
			'two_zips'            => array( 'package_asset_ambiguous', 2, 'v3.0.0' ),
			'incompatible'        => array( 'release_incompatible', 2, 'v3.0.0' ),
			// The newest release names the reason even when the one before it was rejected differently.
			'newest_one'          => array( 'release_incompatible', 2, 'v3.0.0' ),
			'newest_none'         => array( 'package_asset_missing', 2, 'v3.0.0' ),
			// A provider's own reason wins only when Core has copy for it; a known code without copy, an unknown
			// one and a malformed one fall back to the reason the listing shows.
			'detail_explained'    => array( 'package_asset_ambiguous', 2, 'v3.0.0' ),
			'digest_missing'      => array( 'digest_missing', 2, 'v3.0.0' ),
			'digest_failure_wins' => array( 'release_incompatible', 2, 'v3.0.0' ),
			'detail_known'        => array( 'release_incompatible', 2, 'v3.0.0' ),
			// A tag with a character a redirect cannot carry gives no detail, so the generic copy is used.
			'plus_tag'            => array( 'package_asset_missing', 2, '' ),
			'detail_other'        => array( 'release_incompatible', 2, 'v3.0.0' ),
			'detail_bad'          => array( 'package_asset_ambiguous', 2, 'v3.0.0' ),
			// A failure the provider carries wins over its legacy detail and over the listing's ZIP count; one Core has
			// no wording for falls back to the listing.
			'failure_missing'     => array( 'package_asset_missing', 2, 'v3.0.0' ),
			'failure_generic'     => array( 'release_incompatible', 2, 'v3.0.0' ),
			'failure_wins'        => array( 'package_asset_missing', 2, 'v3.0.0' ),
			'failure_other'       => array( 'package_asset_ambiguous', 2, 'v3.0.0' ),
		) as $case => $expected ) {
			$mode->value                                = $case;
			[ $reason, $expected_inspections, $detail ] = $expected;
			$inspections                                = 0;
			$result                                     = $facade()->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );

			self::assertFalse( $result->successful(), $case );
			self::assertSame( 'release_unavailable', $result->code(), $case );
			self::assertSame( $reason, $result->reason(), $case );
			self::assertSame( $detail, $result->detail(), $case );
			self::assertSame( $expected_inspections, $inspections, $case );
		}
		self::assertSame( array(), $store->transitions );

		$this->repository_rows["plugin\0example/example.php"]->source = 'unknown';
		$guard = $facade()->enable( 'plugin', 'example/example.php', 1, 'stable', 'valid' );
		self::assertSame( 'release_unavailable', $guard->code() );
		self::assertSame( '', $guard->reason() );
	}

	public function test_provider_preflight_requires_the_complete_read_facet_set_before_remote_work(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			provider: 'partial',
			source: PackageSource::BRANCH
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes    = $this->createStub( ThemeRepository::class );
		$provider  = new class() implements RepositoryProvider {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'partial' ), 'Non-release fixture', 'https://partial.example/', 'Owner' );
			}
		};
		$store     = new RuntimeReleaseStore();
		$lock      = new RuntimeUpdaterLock();
		$providers = new ProviderRegistry( array( $provider ) );
		$providers->seal();
		$facade = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar(
				$plugins,
				$themes,
				$store,
				$lock,
				$providers
			),
			$lock,
			$providers,
			static fn (): bool => true,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);
		$nonce  = $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 1, 'stable' );

		self::assertSame(
			ReleaseTrackingEligibility::UNSUPPORTED_PROVIDER,
			$facade->status( 'plugin', 'example/example.php' )->eligibility()->code()
		);
		self::assertNull( $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce ) );
		self::assertSame( array(), $store->transitions );
		self::assertSame( 0, $lock->acquires );
	}

	public function test_complete_external_provider_can_preflight_after_native_target_ownership_lands(): void {
		$package = $this->package(
			'plugin',
			'example/example.php',
			'example',
			DeploymentPolicy::MANUAL,
			provider: 'bb',
			source: PackageSource::BRANCH
		);
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		$themes     = $this->createStub( ThemeRepository::class );
		$list_calls = 0;
		$store      = new RuntimeReleaseStore();
		$lock       = new RuntimeUpdaterLock();
		$facade     = $this->facade(
			$plugins,
			$themes,
			$store,
			$this->registrar(
				$plugins,
				$themes,
				$store,
				$lock,
				$this->release_metadata_registry()
			),
			$lock,
			$this->release_metadata_registry(
				'bb',
				'https://bitbucket.example/',
				static function () use ( &$list_calls ): RepositoryReleaseCandidateList {
					++$list_calls;

					return new RepositoryReleaseCandidateList( array() );
				}
			),
			static fn (): bool => true,
			static fn (): bool => true,
			metadata_eligible: static fn (): bool => true
		);
		$nonce      = $facade->nonce_action( 'preflight', 'plugin', 'example/example.php', 1, 'stable' );

		$result = $facade->preflight( 'plugin', 'example/example.php', 1, 'stable', $nonce );
		self::assertNotNull( $result );

		self::assertSame( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $result->code() );
		self::assertSame( 'no_releases', $result->reason_code() );
		self::assertSame( 1, $list_calls );
		self::assertSame( array(), $store->transitions );
		self::assertSame( 0, $lock->acquires );
	}
}
