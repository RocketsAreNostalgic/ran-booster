<?php
/**
 * Unit tests for ManagedReleaseSourceBridge Protocol 13/16 closure translation, non-GitHub native targets, and B2 digestless/commitless releases.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\RepositoryProvider\Support\OperationRefused;
use RAN\Tests\Support\FakeProtocol13ReleaseBridge;
use RAN\WordPress\ManagedReleaseArtifact;
use RAN\WordPress\ManagedReleaseNativeTarget;
use RAN\WordPress\ManagedReleaseSourceBridge;
use RAN\WordPress\ManagedReleaseUpdaterRegistrar;
use RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService;
use RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure;
use RuntimeException;
use Throwable;

#[CoversClass( ManagedReleaseSourceBridge::class )]
#[CoversClass( ManagedReleaseNativeTarget::class )]
#[CoversClass( ManagedReleaseArtifact::class )]
final class ManagedReleaseSourceBridgeTest extends TestCase {

	private const string BITBUCKET_URI = 'https://bitbucket.org/acme/plugin';
	private const string GITHUB_URI    = 'https://github.com/acme/plugin';

	public function test_translate_exception_to_envelope_preserves_rate_limit_credentials_plan_and_multi_rejections(): void {
		$translate = ManagedReleaseSourceBridge::translate_exception_to_envelope( ... );
		$rejection = static fn ( string $reason ): array => array(
			'reason' => $reason,
			'detail' => null,
		);

		$rate_limited = $translate( new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 3600 ) ), false );
		self::assertFalse( $rate_limited['ok'] );
		self::assertSame( 'rate_limited', $rate_limited['code'] );
		self::assertSame( 3600, $rate_limited['retry_after'] ?? null );
		self::assertSame( 429, $rate_limited['fault']['http_status'] ?? null );

		$credential_missing = $translate( new ProviderRequestFailed( new ProviderFailure( 'credential_missing' ) ), false );
		self::assertSame( 'credential_unavailable', $credential_missing['code'] );
		self::assertSame( 'credential_missing', $credential_missing['fault']['reason'] ?? null );

		$plan_unavailable = $translate( new ProviderRequestFailed( new ProviderFailure( 'plan_feature_unavailable', 402 ) ), true );
		self::assertSame( 'plan_feature_unavailable', $plan_unavailable['code'] );
		self::assertSame( 402, $plan_unavailable['fault']['http_status'] ?? null );

		$multi_rejection = $translate(
			RepositoryReleaseRejected::from_failures(
				array( new ProviderFailure( 'package_archive_too_large' ), new ProviderFailure( 'digest_missing' ) )
			),
			true
		);
		self::assertSame( 'package_incompatible', $multi_rejection['code'] );
		self::assertSame( array( $rejection( 'asset_too_large' ), $rejection( 'digest_missing' ) ), $multi_rejection['rejections'] ?? null );

		$list_rejection = $translate( RepositoryReleaseRejected::for_reason( 'release_invalid' ), false );
		self::assertSame( 'release_unavailable', $list_rejection['code'] );
		self::assertSame( array( $rejection( 'asset_metadata_invalid' ) ), $list_rejection['rejections'] ?? null );

		$list_cleanup = $translate( RepositoryReleaseRejected::for_reason( 'cleanup_failed' ), false );
		self::assertSame( 'operation_failed', $list_cleanup['code'] );
		self::assertArrayNotHasKey( 'rejections', $list_cleanup );

		$release_changed = $translate( RepositoryReleaseRejected::for_reason( 'release_changed' ), true );
		self::assertSame( 'package_incompatible', $release_changed['code'] );
		self::assertSame( array( $rejection( 'tag_mismatch' ) ), $release_changed['rejections'] ?? null );

		$cleanup_failed = $translate( RepositoryReleaseRejected::for_reason( 'cleanup_failed' ), true );
		self::assertSame( 'operation_failed', $cleanup_failed['code'] );
	}

	/**
	 * @return array<string, array{0: string, 1: ?int, 2: string, 3: string}>
	 */
	public static function provider_failure_fault_reason_cases(): array {
		return array(
			'credential_missing'                => array( 'credential_missing', null, 'credential_unavailable', 'credential_missing' ),
			'credential_store_unavailable'      => array( 'credential_store_unavailable', null, 'credential_unavailable', 'credential_resolver_failed' ),
			'credential_format_invalid'         => array( 'credential_format_invalid', null, 'credential_unavailable', 'credential_format_invalid' ),
			'credential_rejected'               => array( 'credential_rejected', 401, 'repository_access_unavailable', 'http_401' ),
			'credential_expired'                => array( 'credential_expired', 401, 'repository_access_unavailable', 'http_401' ),
			'permission_denied'                 => array( 'permission_denied', 403, 'repository_access_unavailable', 'http_403' ),
			'repository_not_found_or_no_access' => array( 'repository_not_found_or_no_access', 404, 'repository_access_unavailable', 'http_404' ),
			'repository_not_found'              => array( 'repository_not_found', 404, 'repository_access_unavailable', 'http_404' ),
			'owner_not_found'                   => array( 'owner_not_found', 404, 'repository_access_unavailable', 'http_404' ),
			'ref_not_found'                     => array( 'ref_not_found', 404, 'release_unavailable', 'http_404' ),
			'blocked_by_site'                   => array( 'blocked_by_site', null, 'operation_failed', 'blocked_by_site' ),
			'http_4xx_other_422'                => array( 'http_4xx_other', 422, 'operation_failed', 'http_422' ),
			'http_4xx_other_400'                => array( 'http_4xx_other', 400, 'operation_failed', 'operation_failed' ),
			'repository_no_default_branch_422'  => array( 'repository_no_default_branch', 422, 'operation_failed', 'http_422' ),
			'repository_no_default_branch_null' => array( 'repository_no_default_branch', null, 'operation_failed', 'operation_failed' ),
			'operation_superseded'              => array( 'operation_superseded', null, 'operation_failed', 'operation_failed' ),
			'site_filesystem_unsupported'       => array( 'site_filesystem_unsupported', null, 'operation_failed', 'operation_failed' ),
			'site_zip_unavailable'              => array( 'site_zip_unavailable', null, 'operation_failed', 'operation_failed' ),
			'http_timeout'                      => array( 'http_timeout', null, 'operation_failed', 'http_timeout' ),
			'dns_failed'                        => array( 'dns_failed', null, 'operation_failed', 'dns_failed' ),
			'tls_failed'                        => array( 'tls_failed', null, 'operation_failed', 'tls_failed' ),
			'transport_other'                   => array( 'transport_other', null, 'operation_failed', 'transport_other' ),
			'redirect_blocked'                  => array( 'redirect_blocked', null, 'operation_failed', 'redirect_blocked' ),
			'http_5xx'                          => array( 'http_5xx', 502, 'operation_failed', 'http_5xx' ),
			'rate_limited'                      => array( 'rate_limited', 429, 'rate_limited', 'rate_limited' ),
			'rate_limited_secondary'            => array( 'rate_limited_secondary', 403, 'rate_limited', 'rate_limited_secondary' ),
			'plan_feature_unavailable'          => array( 'plan_feature_unavailable', 402, 'plan_feature_unavailable', 'plan_feature_unavailable' ),
			'repository_identity_changed'       => array( 'repository_identity_changed', null, 'repository_identity_changed', 'repository_identity_changed' ),
			'response_invalid'                  => array( 'response_invalid', null, 'operation_failed', 'response_invalid' ),
			'response_too_large'                => array( 'response_too_large', 413, 'operation_failed', 'response_too_large' ),
		);
	}

	#[DataProvider( 'provider_failure_fault_reason_cases' )]
	public function test_translate_exception_to_envelope_maps_provider_failures_to_closed_updater_fault_reasons(
		string $provider_reason,
		?int $http_status,
		string $expected_code,
		string $expected_fault_reason
	): void {
		$this->load_updater_runtime();

		$envelope = ManagedReleaseSourceBridge::translate_exception_to_envelope(
			new ProviderRequestFailed( new ProviderFailure( $provider_reason, $http_status ) ),
			false
		);
		self::assertFalse( $envelope['ok'] );
		self::assertSame( $expected_code, $envelope['code'] );
		self::assertSame( $expected_fault_reason, $envelope['fault']['reason'] ?? null );
		self::assertTrue( ReleaseFailure::valid_fault_reason( $expected_fault_reason ) );

		$normalized = ReleaseFailure::normalize_fault( $envelope['fault'] ?? null, $envelope['code'] );
		self::assertSame( $expected_fault_reason, $normalized['reason'] ?? null );
		self::assertSame( $http_status, $normalized['http_status'] ?? null );
	}

	public function test_every_request_provider_failure_reason_maps_into_release_failure_fault_reasons(): void {
		$this->load_updater_runtime();

		foreach ( ProviderFailure::REQUEST_REASONS as $reason ) {
			$envelope = ManagedReleaseSourceBridge::translate_exception_to_envelope(
				new ProviderRequestFailed( new ProviderFailure( $reason ) ),
				false
			);
			$mapped   = $envelope['fault']['reason'] ?? null;
			self::assertIsString( $mapped, $reason );
			self::assertTrue( ReleaseFailure::valid_fault_reason( $mapped ), $reason . ' -> ' . $mapped );
		}
	}

	public function test_bridge_round_trips_release_changed_on_resolve_and_ref_not_found_on_list(): void {
		$fake_bridge = ( new FakeProtocol13ReleaseBridge() )->bridge();
		$reference   = $this->reference();

		$resolve_provider = $this->release_provider(
			self::BITBUCKET_URI,
			null,
			static fn (): never => throw RepositoryReleaseRejected::for_reason( 'release_changed' )
		);
		$rejected         = $this->expect_throwable(
			RepositoryReleaseRejected::class,
			static fn (): mixed => $fake_bridge->inspect_release( 'bb', $resolve_provider, 'plugin', $reference, 'tag:v1.0.0', 'v1.0.0', 'stable' ),
			'Expected RepositoryReleaseRejected for release_changed.'
		);
		self::assertSame( 'release_changed', $rejected->primary_reason() );

		$list_provider = $this->release_provider(
			self::BITBUCKET_URI,
			static fn (): never => throw new ProviderRequestFailed( new ProviderFailure( 'ref_not_found', 404 ) )
		);
		$failed        = $this->expect_throwable(
			ProviderRequestFailed::class,
			static fn (): mixed => $fake_bridge->list_release_candidates( 'bb', $list_provider, 'plugin', $reference, 'stable' ),
			'Expected ProviderRequestFailed for ref_not_found.'
		);
		self::assertSame( 'ref_not_found', $failed->failure->reason );
	}

	public function test_list_release_candidates_preserves_closed_rejection_reasons_across_protocol_13(): void {
		$reference = $this->reference();
		$bridges   = array(
			'fake'    => ( new FakeProtocol13ReleaseBridge() )->bridge(),
			'custody' => $this->real_custody_bridge(),
		);
		$cases     = array(
			array( RepositoryReleaseRejected::for_reason( 'no_releases' ), array( 'no_releases' ) ),
			array(
				RepositoryReleaseRejected::from_failures(
					array(
						new ProviderFailure( 'release_invalid' ),
						new ProviderFailure( 'package_asset_missing' ),
					)
				),
				array( 'release_invalid', 'package_asset_missing' ),
			),
			array( RepositoryReleaseRejected::for_reason( 'cleanup_failed' ), array( 'cleanup_failed' ) ),
		);

		$this->with_direct_filesystem(
			function () use ( $bridges, $cases, $reference ): void {
				foreach ( $bridges as $bridge ) {
					foreach ( $cases as [ $thrown, $expected_reasons ] ) {
						$provider = $this->release_provider(
							self::BITBUCKET_URI,
							static fn (): never => throw $thrown
						);
						$rejected = $this->expect_throwable(
							RepositoryReleaseRejected::class,
							static fn (): mixed => $bridge->list_release_candidates( 'bb', $provider, 'plugin', $reference, 'stable' ),
							'Expected RepositoryReleaseRejected to preserve closed list rejection reasons.'
						);
						self::assertSame( $expected_reasons, $rejected->reasons() );
					}
				}
			}
		);
	}

	public function test_list_release_candidates_matches_protocol_13_immutability_and_100_char_version_cap(): void {
		$version_65  = '1.0.0-' . str_repeat( 'a', 59 );
		$version_100 = '1.0.0-' . str_repeat( 'b', 94 );
		$version_101 = '1.0.0-' . str_repeat( 'c', 95 );
		$candidate   = static fn ( string $id, string $version, bool $prerelease, ?bool $immutable, string $published_at ): array => array(
			'release_identity'      => $id,
			'tag'                   => 'v' . $version,
			'version'               => $version,
			'draft'                 => false,
			'prerelease'            => $prerelease,
			'publication_immutable' => $immutable,
			'published_at'          => $published_at,
			'details_url'           => self::BITBUCKET_URI . '/releases/tag/v' . $version,
			'expected_asset_names'  => array( 'plugin.zip' ),
		);
		$reference   = $this->reference();
		$provider    = $this->release_provider(
			self::BITBUCKET_URI,
			static fn (): array => array(
				'candidates' => array(
					$candidate( '65', $version_65, true, true, '2026-08-17T12:00:00Z' ),
					$candidate( '100', $version_100, true, false, '2026-08-18T12:00:00Z' ),
					$candidate( '101', $version_101, true, true, '2026-08-19T12:00:00Z' ),
					$candidate( 'null-imm', '1.0.1', false, null, '2026-08-20T12:00:00Z' ),
				),
			)
		);

		$list = $this->with_direct_filesystem(
			fn () => $this->real_custody_bridge()->list_release_candidates( 'bb', $provider, 'plugin', $reference, 'prerelease' )
		);

		self::assertCount( 2, $list->candidates );
		self::assertSame( '100', $list->candidates[0]->provider_release_id );
		self::assertSame( 'v' . $version_100, $list->candidates[0]->tag );
		self::assertSame( $version_100, $list->candidates[0]->version );
		self::assertFalse( $list->candidates[0]->publication_immutable );
		self::assertNull( $list->candidates[0]->provenance_verified );
		self::assertSame( '65', $list->candidates[1]->provider_release_id );
		self::assertSame( $version_65, $list->candidates[1]->version );
		self::assertTrue( $list->candidates[1]->publication_immutable );
		self::assertNull( $list->candidates[1]->provenance_verified );
		self::assertIsArray( $list->diagnostics );
		self::assertSame( 4, $list->diagnostics['scanned_count'] );
		self::assertSame( 2, $list->diagnostics['dropped_count'] );
		self::assertSame(
			array( 'tag_not_version', 'release_immutable_invalid' ),
			array_column( $list->diagnostics['drops'], 'reason' )
		);
	}

	public function test_non_github_native_target_reuses_closure_identity_and_propagates_mutable_auto_update_opt_in(): void {
		$recorder      = new class() {
			/** @var list<array<string, mixed>> */
			public array $sources = array();
			/** @var list<bool> */
			public array $mutable_flags = array();
			/** @var list<array<int|string, mixed>> */
			public array $plugin_args = array();

			public function with_operation_guard( callable $guard ): self {
				unset( $guard );
				return $this;
			}

			public function with_native_mutation_callbacks( callable $begin, callable $complete ): self {
				unset( $begin, $complete );
				return $this;
			}

			public function with_allow_mutable_automatic_updates( bool $allow = true ): self {
				$this->mutable_flags[] = $allow;
				return $this;
			}

			public function with_release_source(
				string $source_identity,
				string $web_origin,
				callable $list_releases,
				callable $resolve_release,
				?string $canonical_update_uri = null
			): self {
				$this->sources[] = array(
					'source_identity'      => $source_identity,
					'web_origin'           => $web_origin,
					'list_releases'        => $list_releases,
					'resolve_release'      => $resolve_release,
					'canonical_update_uri' => $canonical_update_uri,
				);
				return $this;
			}

			public function plugin( mixed ...$arguments ): object {
				$this->plugin_args[] = $arguments;
				return new class() {
					public function register(): bool {
						return true;
					}
				};
			}
		};
		$provider      = $this->release_provider(
			self::BITBUCKET_URI,
			static fn (): never => throw new OperationRefused( 'Guard revoked.' ),
			static fn (): never => throw new ProviderRequestFailed( new ProviderFailure( 'plan_feature_unavailable', 402 ) )
		);
		$allow_mutable = true;
		$bridge        = new ManagedReleaseSourceBridge(
			new ManagedReleaseUpdaterRegistrar( $recorder ),
			static fn (): int => FakeProtocol13ReleaseBridge::DEFAULT_MAX_BYTES,
			static fn (): bool => true,
			static function () use ( &$allow_mutable ): bool {
				return $allow_mutable;
			},
			static fn ( string $type, string $id ): string => 'token-' . $type . '-' . $id,
			static function (): void {}
		);
		$reference     = $this->reference();

		$first  = $bridge->create_native_target( 'bb', $provider, 'plugin', $reference, 'plugin/plugin.php', 'plugin/plugin.php', 'stable', 'automatic' );
		$second = $bridge->create_native_target( 'bb', $provider, 'plugin', $reference, 'plugin/plugin.php', 'plugin/plugin.php', 'stable', 'automatic' );

		self::assertTrue( $first->matches_check_source( 'bb', 'bb-uuid-1', 'stable' ) );
		self::assertFalse( $first->matches_check_source( 'github', 'bb-uuid-1', 'stable' ) );
		self::assertCount( 2, $recorder->sources );
		self::assertSame( 'bb', $recorder->sources[0]['source_identity'] );
		self::assertSame( 'https://bitbucket.org', $recorder->sources[0]['web_origin'] );
		self::assertSame( self::BITBUCKET_URI, $recorder->sources[0]['canonical_update_uri'] );
		self::assertSame( $recorder->sources[0]['list_releases'], $recorder->sources[1]['list_releases'] );
		self::assertSame( $recorder->sources[0]['resolve_release'], $recorder->sources[1]['resolve_release'] );

		// Closures catch OperationRefused -> runtime_unavailable and ProviderRequestFailed -> plan_feature_unavailable.
		self::assertSame(
			array(
				'ok'   => false,
				'code' => 'runtime_unavailable',
			),
			( $recorder->sources[0]['list_releases'] )( array(), true )
		);
		self::assertSame( 'plan_feature_unavailable', ( $recorder->sources[0]['resolve_release'] )( 'rel-1', 'v1.0.0' )['code'] );

		self::assertTrue( $first->register() );
		$allow_mutable = false;
		self::assertTrue( $second->register() );
		self::assertSame( array( true, false ), $recorder->mutable_flags );
		self::assertSame( 'bb', $recorder->plugin_args[0][3] );
	}

	public function test_digestless_and_commitless_inspection_and_acquisition_fall_back_resolved_ref_to_tag(): void {
		$measured_hash                    = str_repeat( 'b', 64 );
		$discarded                        = false;
		$artifact_stub                    = new class( $discarded ) {
			public bool $was_discarded = false;

			public function __construct( private bool &$discarded ) {}

			public function inspect( callable $callback ): mixed {
				return $callback( '/tmp/fake.zip' );
			}

			public function discard(): bool {
				$this->discarded     = true;
				$this->was_discarded = true;
				return true;
			}
		};
		$facts                            = array(
			'target_type'            => 'plugin',
			'channel'                => 'stable',
			'canonical_update_uri'   => self::BITBUCKET_URI,
			'repository_locator'     => 'acme/plugin',
			'repository_identity'    => 'bb-uuid-1',
			'release_identity'       => 'tag:v1.2.0',
			'tag'                    => 'v1.2.0',
			'version'                => '1.2.0',
			'commit_identity'        => null,
			'package_root'           => 'plugin',
			'main_file'              => 'plugin.php',
			'fingerprint'            => 'v2:' . str_repeat( 'a', 64 ),
			'artifact_identity'      => 'plugin-1.2.0.zip',
			'artifact_sha256'        => '',
			'artifact_size'          => 1024,
			'maximum_artifact_bytes' => FakeProtocol13ReleaseBridge::DEFAULT_MAX_BYTES,
			'assurance_facts'        => array(
				'publication_immutable' => false,
				'provenance_verified'   => false,
			),
		);
		$acquire_facts                    = $facts;
		$acquire_facts['artifact_sha256'] = $measured_hash;

		$bridge    = ( new FakeProtocol13ReleaseBridge(
			inspect_override: static fn (): array => self::success_envelope( 'release_inspected', $facts, 'complete' ),
			acquire_override: static fn (): array => self::success_envelope(
				'release_acquired',
				array(
					'inspection' => $acquire_facts,
					'artifact'   => $artifact_stub,
				),
				'retained'
			)
		) )->bridge();
		$provider  = $this->release_provider( self::BITBUCKET_URI );
		$reference = $this->reference();

		$this->with_direct_filesystem(
			static function () use ( $bridge, $provider, $reference, $measured_hash, $artifact_stub, &$discarded ): void {
				$inspection = $bridge->inspect_release( 'bb', $provider, 'plugin', $reference, 'tag:v1.2.0', 'v1.2.0', 'stable' );
				self::assertNull( $inspection->provider_commit_id );
				self::assertSame( '', $inspection->artifact_sha256 );
				self::assertFalse( $inspection->publication_immutable );

				$acquired = $bridge->acquire_release_one_shot( 'bb', $provider, 'plugin', $reference, 'tag:v1.2.0', 'v1.2.0', 'stable' );
				self::assertNull( $acquired->inspection->provider_commit_id );
				self::assertInstanceOf( ManagedReleaseArtifact::class, $acquired->artifact );
				self::assertSame( 'v1.2.0', $acquired->artifact->resolved_ref() );
				self::assertSame( $measured_hash, $acquired->artifact->sha256() );
				self::assertTrue( $acquired->artifact->discard() );
				self::assertTrue( $discarded );
				self::assertTrue( $artifact_stub->was_discarded );
			}
		);
	}

	public function test_protocol_closures_filter_eight_key_assurance_facts_to_protocol_16_two_key_set(): void {
		$captured_raw = null;
		$bridge       = ( new FakeProtocol13ReleaseBridge(
			inspect_override: static function ( string $provider, string $type, string $locator, string $release_id, string $tag, string $channel, array $context, mixed $raw ) use ( &$captured_raw ): array {
				unset( $provider, $type, $locator, $release_id, $tag, $channel, $context );
				$captured_raw = $raw;
				return FakeProtocol13ReleaseBridge::failure_envelope( array( 'code' => 'filesystem_unsupported' ), 'not_applicable' );
			}
		) )->bridge();
		$provider     = $this->release_provider(
			self::GITHUB_URI,
			null,
			static fn (): array => array(
				'repository_identity' => '12345',
				'release_identity'    => '42',
				'tag'                 => 'v1.0.0',
				'draft'               => false,
				'prerelease'          => false,
				'details_url'         => self::GITHUB_URI . '/releases/tag/v1.0.0',
				'commit_identity'     => str_repeat( 'a', 40 ),
				'artifact_filename'   => 'plugin.zip',
				'artifact_identity'   => 'asset-42',
				'artifact_size'       => 1024,
				'artifact_sha256'     => str_repeat( 'b', 64 ),
				'assurance_facts'     => array(
					'exact_artifact_identity'       => true,
					'exact_commit_identity'         => true,
					'exact_reacquisition_supported' => true,
					'exact_release_identity'        => true,
					'provenance_verified'           => false,
					'publication_immutable'         => true,
					'repository_identity_stable'    => true,
					'trusted_digest_source'         => true,
				),
				'download'            => array(
					'url'             => self::GITHUB_URI . '/releases/download/v1.0.0/plugin.zip',
					'allowed_origins' => array( 'https://github.com' ),
				),
			)
		);

		$failed = $this->with_direct_filesystem(
			fn () => $this->expect_throwable(
				ProviderRequestFailed::class,
				fn (): mixed => $bridge->inspect_release( 'gh', $provider, 'plugin', $this->reference( '12345' ), '42', 'v1.0.0', 'stable' ),
				'Expected filesystem_unsupported envelope to map to site_filesystem_unsupported.'
			)
		);
		self::assertSame( 'site_filesystem_unsupported', $failed->failure->reason );
		self::assertIsArray( $captured_raw );
		self::assertTrue( $captured_raw['ok'] ?? false );
		self::assertSame(
			array(
				'provenance_verified'   => false,
				'publication_immutable' => true,
			),
			$captured_raw['assurance_facts'] ?? null
		);
	}

	public function test_inspect_release_surfaces_dns_failed_and_blocked_by_site_fault_reasons(): void {
		$provider = $this->release_provider( self::GITHUB_URI );
		$ref      = $this->reference( '12345' );

		foreach ( array( 'dns_failed', 'blocked_by_site' ) as $fault_reason ) {
			$bridge = ( new FakeProtocol13ReleaseBridge(
				inspect_override: static fn (): array => FakeProtocol13ReleaseBridge::failure_envelope(
					array(
						'code'  => 'operation_failed',
						'fault' => array(
							'reason'             => $fault_reason,
							'detail'             => null,
							'http_status'        => null,
							'retry_after'        => null,
							'reset_at'           => null,
							'remaining'          => null,
							'credential_present' => false,
						),
					),
					'not_applicable'
				)
			) )->bridge();

			$failed = $this->with_direct_filesystem(
				fn () => $this->expect_throwable(
					ProviderRequestFailed::class,
					static fn (): mixed => $bridge->inspect_release( 'gh', $provider, 'plugin', $ref, '42', 'v1.0.0', 'stable' ),
					'Expected ProviderRequestFailed for ' . $fault_reason
				)
			);
			self::assertSame( $fault_reason, $failed->failure->reason );
			self::assertSame( 'release_updater.operation_failed', $failed->failure->source_code );
		}
	}

	private function load_updater_runtime(): void {
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/runtime.php';
	}

	/** @return array<string, mixed> */
	private static function success_envelope( string $code, mixed $value, string $cleanup_status = 'not_applicable' ): array {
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

	private function reference( string $repository_id = 'bb-uuid-1' ): RepositoryReference {
		return new RepositoryReference( 'acme/plugin', $repository_id, false, null );
	}

	/**
	 * Execute a callback expecting a specific Throwable type and return the caught instance.
	 *
	 * @template T of Throwable
	 * @param class-string<T>  $expected_class
	 * @param callable():mixed $operation
	 * @return T
	 */
	private function expect_throwable( string $expected_class, callable $operation, string $message ): Throwable {
		try {
			$operation();
			self::fail( $message );
		} catch ( Throwable $caught ) {
			if ( ! $caught instanceof $expected_class ) {
				throw $caught;
			}

			return $caught;
		}
	}

	/**
	 * Run a callback with a direct WordPress filesystem double installed and restore prior state.
	 *
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	private function with_direct_filesystem( callable $operation ): mixed {
		if ( ! class_exists( 'WP_Filesystem_Direct', false ) ) {
			require_once dirname( __DIR__ ) . '/RepositoryProvider/GitHubExternalExtensionWordPressFunctions.php';
		}

		$had_previous = array_key_exists( 'wp_filesystem', $GLOBALS );
		$previous     = $GLOBALS['wp_filesystem'] ?? null;
		$this->set_wp_filesystem( true, new \WP_Filesystem_Direct( null ) );
		try {
			return $operation();
		} finally {
			$this->set_wp_filesystem( $had_previous, $previous );
		}
	}

	private function set_wp_filesystem( bool $present, mixed $filesystem = null ): void {
		if ( ! $present ) {
			unset( $GLOBALS['wp_filesystem'] );
			return;
		}
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test-scoped direct filesystem marker.
		$GLOBALS['wp_filesystem'] = $filesystem;
	}

	private function real_custody_bridge(): ManagedReleaseSourceBridge {
		$this->load_updater_runtime();

		$registrar = new class() {
			/** @var array<string, array{web_origin: string, list: Closure, resolve: Closure, canonical_update_uri: ?string}> */
			private array $sources = array();

			public function with_operation_guard( callable $guard ): self {
				unset( $guard );
				return $this;
			}

			public function with_release_source(
				string $source_identity,
				string $web_origin,
				callable $list_releases,
				callable $resolve_release,
				?string $canonical_update_uri = null
			): self {
				$clone                              = clone $this;
				$clone->sources[ $source_identity ] = array(
					'web_origin'           => $web_origin,
					'list'                 => Closure::fromCallable( $list_releases ),
					'resolve'              => Closure::fromCallable( $resolve_release ),
					'canonical_update_uri' => $canonical_update_uri,
				);
				return $clone;
			}

			public function releases(
				string $target_type,
				string $locator,
				string $repository_id,
				?string $provider = null,
				string $channel = 'stable',
				mixed $conditional = null,
				int $maximum_artifact_bytes = FakeProtocol13ReleaseBridge::DEFAULT_MAX_BYTES
			): object {
				unset( $conditional );
				$provider ??= 'github';
				$source     = $this->sources[ $provider ];
				$service    = new ReleaseCustodyService(
					array(
						'canonical_repository_locator' => $locator,
						'canonical_update_uri'         => $source['canonical_update_uri'] ?? ( $source['web_origin'] . '/' . $locator ),
						'maximum_artifact_bytes'       => $maximum_artifact_bytes,
						'php_runtime_version'          => '8.3.0',
						'provider_code'                => $provider,
						'release_channel'              => $channel,
						'source_identity'              => 'custom:' . $provider,
						'stable_repository_identity'   => $repository_id,
						'target_type'                  => $target_type,
						'web_origin'                   => $source['web_origin'],
						'wordpress_runtime_version'    => '6.8.0',
					),
					$source['list'],
					$source['resolve']
				);

				return new class( $service ) {
					public function __construct( private ReleaseCustodyService $service ) {}

					/**
					 * @param array{etag?: string, last_modified?: string} $conditional
					 * @return array<string, mixed>
					 */
					public function list( array $conditional = array() ): array {
						try {
							return array(
								'ok'             => true,
								'code'           => 'releases_listed',
								'value'          => $this->service->list( $conditional, true ),
								'retry_after'    => null,
								'cleanup_status' => 'not_applicable',
								'rejections'     => null,
								'fault'          => null,
							);
						} catch ( ReleaseFailure $failure ) {
							return array(
								'ok'             => false,
								'code'           => $failure->release_code,
								'value'          => null,
								'retry_after'    => $failure->retry_after,
								'cleanup_status' => $failure->cleanup_status,
								'rejections'     => array() !== $failure->rejections ? $failure->rejections : null,
								'fault'          => $failure->fault,
							);
						}
					}
				};
			}
		};

		return new ManagedReleaseSourceBridge(
			new ManagedReleaseUpdaterRegistrar( $registrar ),
			static fn (): int => FakeProtocol13ReleaseBridge::DEFAULT_MAX_BYTES,
			static fn (): bool => true
		);
	}

	private function release_provider(
		string $update_uri,
		?callable $list_callback = null,
		?callable $resolve_callback = null
	): RepositoryReleaseSupport {
		$list_fn    = null === $list_callback ? static fn (): array => array(
			'not_modified' => false,
			'releases'     => array(),
		) : Closure::fromCallable( $list_callback );
		$resolve_fn = null === $resolve_callback ? static fn (): never => throw new RuntimeException( 'Unused.' ) : Closure::fromCallable( $resolve_callback );

		return new class( $update_uri, $list_fn, $resolve_fn ) implements RepositoryReleaseSupport {
			public function __construct(
				private string $update_uri,
				private Closure $list_fn,
				private Closure $resolve_fn
			) {}

			public function expected_update_uri( RepositoryReference $repository ): string {
				unset( $repository );
				return $this->update_uri;
			}

			public function release_details_url( RepositoryReference $repository, string $tag ): string {
				unset( $repository );
				return $this->update_uri . '/releases/tag/' . rawurlencode( $tag );
			}

			public function list_releases( RepositoryReference $repository, array $conditional = array(), bool $asset_binding = false ): array {
				return ( $this->list_fn )( $repository, $conditional, $asset_binding );
			}

			public function resolve_release( RepositoryReference $repository, string $release_identity, ?string $expected_tag = null ): array {
				return ( $this->resolve_fn )( $repository, $release_identity, $expected_tag );
			}
		};
	}
}
