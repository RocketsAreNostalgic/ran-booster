<?php
/**
 * Unit tests for ManagedReleaseSourceBridge Protocol 13 closure translation, non-GitHub native targets, and B2 digestless/commitless releases.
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
use RAN\WordPress\ManagedReleaseArtifact;
use RAN\WordPress\ManagedReleaseNativeTarget;
use RAN\WordPress\ManagedReleaseSourceBridge;
use RAN\WordPress\ManagedReleaseUpdaterRegistrar;
use RuntimeException;

#[CoversClass( ManagedReleaseSourceBridge::class )]
#[CoversClass( ManagedReleaseNativeTarget::class )]
#[CoversClass( ManagedReleaseArtifact::class )]
final class ManagedReleaseSourceBridgeTest extends TestCase {

	public function test_translate_exception_to_envelope_preserves_rate_limit_credentials_plan_and_multi_rejections(): void {
		$rate_limited = ManagedReleaseSourceBridge::translate_exception_to_envelope(
			new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 3600 ) ),
			false
		);
		self::assertSame( false, $rate_limited['ok'] );
		self::assertSame( 'rate_limited', $rate_limited['code'] );
		self::assertSame( 3600, $rate_limited['retry_after'] ?? null );
		self::assertSame( 429, $rate_limited['fault']['http_status'] ?? null );

		$credential_missing = ManagedReleaseSourceBridge::translate_exception_to_envelope(
			new ProviderRequestFailed( new ProviderFailure( 'credential_missing' ) ),
			false
		);
		self::assertSame( 'credential_unavailable', $credential_missing['code'] );
		self::assertSame( 'credential_missing', $credential_missing['fault']['reason'] ?? null );

		$plan_unavailable = ManagedReleaseSourceBridge::translate_exception_to_envelope(
			new ProviderRequestFailed( new ProviderFailure( 'plan_feature_unavailable', 402 ) ),
			true
		);
		self::assertSame( 'plan_feature_unavailable', $plan_unavailable['code'] );
		self::assertSame( 402, $plan_unavailable['fault']['http_status'] ?? null );

		$multi_rejection = ManagedReleaseSourceBridge::translate_exception_to_envelope(
			RepositoryReleaseRejected::from_failures(
				array(
					new ProviderFailure( 'package_archive_too_large' ),
					new ProviderFailure( 'digest_missing' ),
				)
			),
			true
		);
		self::assertSame( 'package_incompatible', $multi_rejection['code'] );
		self::assertSame(
			array(
				array(
					'reason' => 'asset_too_large',
					'detail' => null,
				),
				array(
					'reason' => 'digest_missing',
					'detail' => null,
				),
			),
			$multi_rejection['rejections'] ?? null
		);

		$list_rejection = ManagedReleaseSourceBridge::translate_exception_to_envelope(
			RepositoryReleaseRejected::for_reason( 'release_invalid' ),
			false
		);
		self::assertSame( 'release_unavailable', $list_rejection['code'] );
		self::assertSame(
			array(
				array(
					'reason' => 'asset_metadata_invalid',
					'detail' => null,
				),
			),
			$list_rejection['rejections'] ?? null
		);

		$list_cleanup = ManagedReleaseSourceBridge::translate_exception_to_envelope(
			RepositoryReleaseRejected::for_reason( 'cleanup_failed' ),
			false
		);
		self::assertSame( 'operation_failed', $list_cleanup['code'] );
		self::assertArrayNotHasKey( 'rejections', $list_cleanup );

		$release_changed = ManagedReleaseSourceBridge::translate_exception_to_envelope(
			RepositoryReleaseRejected::for_reason( 'release_changed' ),
			true
		);
		self::assertSame( 'package_incompatible', $release_changed['code'] );
		self::assertSame(
			array(
				array(
					'reason' => 'tag_mismatch',
					'detail' => null,
				),
			),
			$release_changed['rejections'] ?? null
		);

		$cleanup_failed = ManagedReleaseSourceBridge::translate_exception_to_envelope(
			RepositoryReleaseRejected::for_reason( 'cleanup_failed' ),
			true
		);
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
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/runtime.php';

		$envelope = ManagedReleaseSourceBridge::translate_exception_to_envelope(
			new ProviderRequestFailed( new ProviderFailure( $provider_reason, $http_status ) ),
			false
		);
		self::assertFalse( $envelope['ok'] );
		self::assertSame( $expected_code, $envelope['code'] );
		self::assertSame( $expected_fault_reason, $envelope['fault']['reason'] ?? null );
		self::assertTrue( \RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure::valid_fault_reason( $expected_fault_reason ) );

		$normalized = \RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure::normalize_fault( $envelope['fault'] ?? null, $envelope['code'] );
		self::assertSame( $expected_fault_reason, $normalized['reason'] ?? null );
		self::assertSame( $http_status, $normalized['http_status'] ?? null );
	}

	public function test_every_request_provider_failure_reason_maps_into_release_failure_fault_reasons(): void {
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/runtime.php';

		foreach ( ProviderFailure::REQUEST_REASONS as $reason ) {
			$envelope = ManagedReleaseSourceBridge::translate_exception_to_envelope(
				new ProviderRequestFailed( new ProviderFailure( $reason ) ),
				false
			);
			$mapped   = $envelope['fault']['reason'] ?? null;
			self::assertIsString( $mapped, $reason );
			self::assertTrue( \RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure::valid_fault_reason( $mapped ), $reason . ' -> ' . $mapped );
		}
	}

	public function test_bridge_round_trips_release_changed_on_resolve_and_ref_not_found_on_list(): void {
		$fake_bridge = ( new \RAN\Tests\Support\FakeProtocol13ReleaseBridge() )->bridge();
		$reference   = new RepositoryReference( 'acme/plugin', 'bb-uuid-1', false, null );

		$resolve_provider = $this->release_provider(
			'https://bitbucket.org/acme/plugin',
			null,
			static function (): never {
				throw RepositoryReleaseRejected::for_reason( 'release_changed' );
			}
		);
		try {
			$fake_bridge->inspect_release( 'bb', $resolve_provider, 'plugin', $reference, 'tag:v1.0.0', 'v1.0.0', 'stable' );
			self::fail( 'Expected RepositoryReleaseRejected for release_changed.' );
		} catch ( RepositoryReleaseRejected $rejected ) {
			self::assertSame( 'release_changed', $rejected->primary_reason() );
		}

		$list_provider = $this->release_provider(
			'https://bitbucket.org/acme/plugin',
			static function (): never {
				throw new ProviderRequestFailed( new ProviderFailure( 'ref_not_found', 404 ) );
			}
		);
		try {
			$fake_bridge->list_release_candidates( 'bb', $list_provider, 'plugin', $reference, 'stable' );
			self::fail( 'Expected ProviderRequestFailed for ref_not_found.' );
		} catch ( ProviderRequestFailed $failed ) {
			self::assertSame( 'ref_not_found', $failed->failure->reason );
		}
	}

	public function test_list_release_candidates_preserves_closed_rejection_reasons_across_protocol_13(): void {
		$reference = new RepositoryReference( 'acme/plugin', 'bb-uuid-1', false, null );
		$bridges   = array(
			'fake'    => ( new \RAN\Tests\Support\FakeProtocol13ReleaseBridge() )->bridge(),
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

		$previous_fs = $this->install_direct_filesystem();
		try {
			foreach ( $bridges as $bridge ) {
				foreach ( $cases as $case ) {
					$thrown   = $case[0];
					$provider = $this->release_provider(
						'https://bitbucket.org/acme/plugin',
						static function () use ( $thrown ): never {
							throw $thrown;
						}
					);
					try {
						$bridge->list_release_candidates( 'bb', $provider, 'plugin', $reference, 'stable' );
						self::fail( 'Expected RepositoryReleaseRejected to preserve closed list rejection reasons.' );
					} catch ( RepositoryReleaseRejected $rejected ) {
						self::assertSame( $case[1], $rejected->reasons() );
					}
				}
			}
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore filesystem double.
			$GLOBALS['wp_filesystem'] = $previous_fs;
		}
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
			'details_url'           => 'https://bitbucket.org/acme/plugin/releases/tag/v' . $version,
			'expected_asset_names'  => array( 'plugin.zip' ),
		);
		$reference   = new RepositoryReference( 'acme/plugin', 'bb-uuid-1', false, null );
		$provider    = $this->release_provider(
			'https://bitbucket.org/acme/plugin',
			static fn (): array => array(
				'candidates' => array(
					$candidate( '65', $version_65, true, true, '2026-08-17T12:00:00Z' ),
					$candidate( '100', $version_100, true, false, '2026-08-18T12:00:00Z' ),
					$candidate( '101', $version_101, true, true, '2026-08-19T12:00:00Z' ),
					$candidate( 'null-imm', '1.0.1', false, null, '2026-08-20T12:00:00Z' ),
				),
			)
		);

		$previous_fs = $this->install_direct_filesystem();
		try {
			$list = $this->real_custody_bridge()->list_release_candidates( 'bb', $provider, 'plugin', $reference, 'prerelease' );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore filesystem double.
			$GLOBALS['wp_filesystem'] = $previous_fs;
		}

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
		$recorder = new class() {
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
			'https://bitbucket.org/acme/plugin',
			static function (): never {
				throw new OperationRefused( 'Guard revoked.' );
			},
			static function (): never {
				throw new ProviderRequestFailed( new ProviderFailure( 'plan_feature_unavailable', 402 ) );
			}
		);
		$allow_mutable = true;
		$bridge        = new ManagedReleaseSourceBridge(
			new ManagedReleaseUpdaterRegistrar( $recorder ),
			static fn (): int => 52428800,
			static fn (): bool => true,
			static function () use ( &$allow_mutable ): bool {
				return $allow_mutable;
			},
			static fn ( string $type, string $id ): string => 'token-' . $type . '-' . $id,
			static function (): void {}
		);
		$reference     = new RepositoryReference( 'acme/plugin', 'bb-uuid-1', false, null );

		$first  = $bridge->create_native_target(
			'bb',
			$provider,
			'plugin',
			$reference,
			'plugin/plugin.php',
			'plugin/plugin.php',
			'stable',
			'automatic'
		);
		$second = $bridge->create_native_target(
			'bb',
			$provider,
			'plugin',
			$reference,
			'plugin/plugin.php',
			'plugin/plugin.php',
			'stable',
			'automatic'
		);

		self::assertTrue( $first->matches_check_source( 'bb', 'bb-uuid-1', 'stable' ) );
		self::assertFalse( $first->matches_check_source( 'github', 'bb-uuid-1', 'stable' ) );
		self::assertCount( 2, $recorder->sources );
		self::assertSame( 'bb', $recorder->sources[0]['source_identity'] );
		self::assertSame( 'https://bitbucket.org', $recorder->sources[0]['web_origin'] );
		self::assertSame( 'https://bitbucket.org/acme/plugin', $recorder->sources[0]['canonical_update_uri'] );
		self::assertSame( $recorder->sources[0]['list_releases'], $recorder->sources[1]['list_releases'] );
		self::assertSame( $recorder->sources[0]['resolve_release'], $recorder->sources[1]['resolve_release'] );

		// Closures catch OperationRefused -> runtime_unavailable and ProviderRequestFailed -> plan_feature_unavailable.
		$list_envelope    = ( $recorder->sources[0]['list_releases'] )( array(), true );
		$resolve_envelope = ( $recorder->sources[0]['resolve_release'] )( 'rel-1', 'v1.0.0' );
		self::assertSame(
			array(
				'ok'   => false,
				'code' => 'runtime_unavailable',
			),
			$list_envelope
		);
		self::assertSame( 'plan_feature_unavailable', $resolve_envelope['code'] );

		self::assertTrue( $first->register() );
		$allow_mutable = false;
		self::assertTrue( $second->register() );
		self::assertSame( array( true, false ), $recorder->mutable_flags );
		self::assertSame( 'bb', $recorder->plugin_args[0][3] );
	}

	public function test_digestless_and_commitless_inspection_and_acquisition_fall_back_resolved_ref_to_tag(): void {
		$fingerprint                      = 'v2:' . str_repeat( 'a', 64 );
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
				$this->was_discarded = $this->discarded;
				return true;
			}
		};
		$facts                            = array(
			'target_type'            => 'plugin',
			'channel'                => 'stable',
			'canonical_update_uri'   => 'https://bitbucket.org/acme/plugin',
			'repository_locator'     => 'acme/plugin',
			'repository_identity'    => 'bb-uuid-1',
			'release_identity'       => 'tag:v1.2.0',
			'tag'                    => 'v1.2.0',
			'version'                => '1.2.0',
			'commit_identity'        => null,
			'package_root'           => 'plugin',
			'main_file'              => 'plugin.php',
			'fingerprint'            => $fingerprint,
			'artifact_identity'      => 'plugin-1.2.0.zip',
			'artifact_sha256'        => '',
			'artifact_size'          => 1024,
			'maximum_artifact_bytes' => 52428800,
			'assurance_facts'        => array(
				'publication_immutable' => false,
				'provenance_verified'   => false,
			),
		);
		$acquire_facts                    = $facts;
		$acquire_facts['artifact_sha256'] = $measured_hash;

		$registrar = new class( $facts, $acquire_facts, $artifact_stub ) {
			/**
			 * @param array<string, mixed> $inspect_facts
			 * @param array<string, mixed> $acquire_facts
			 */
			public function __construct(
				private array $inspect_facts,
				private array $acquire_facts,
				private object $artifact
			) {}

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
				unset( $source_identity, $web_origin, $list_releases, $resolve_release, $canonical_update_uri );
				return $this;
			}

			public function releases( mixed ...$arguments ): object {
				unset( $arguments );
				$inspect_facts = $this->inspect_facts;
				$acquire_facts = $this->acquire_facts;
				$artifact      = $this->artifact;
				return new class( $inspect_facts, $acquire_facts, $artifact ) {
					/**
					 * @param array<string, mixed> $inspect_facts
					 * @param array<string, mixed> $acquire_facts
					 */
					public function __construct(
						private array $inspect_facts,
						private array $acquire_facts,
						private object $artifact
					) {}

					/** @return array<string, mixed> */
					public function inspect( string $release_id, string $tag ): array {
						unset( $release_id, $tag );
						return array(
							'ok'             => true,
							'code'           => 'release_inspected',
							'value'          => $this->inspect_facts,
							'retry_after'    => null,
							'cleanup_status' => 'complete',
							'rejections'     => null,
							'fault'          => null,
						);
					}

					/** @return array<string, mixed> */
					public function acquire( string $release_id, string $tag, ?string $expected_fingerprint ): array {
						unset( $release_id, $tag, $expected_fingerprint );
						return array(
							'ok'             => true,
							'code'           => 'release_acquired',
							'value'          => array(
								'inspection' => $this->acquire_facts,
								'artifact'   => $this->artifact,
							),
							'retry_after'    => null,
							'cleanup_status' => 'retained',
							'rejections'     => null,
							'fault'          => null,
						);
					}
				};
			}
		};

		$previous_fs = $this->install_direct_filesystem();

		try {
			$bridge    = new ManagedReleaseSourceBridge(
				new ManagedReleaseUpdaterRegistrar( $registrar ),
				static fn (): int => 52428800,
				static fn (): bool => true
			);
			$provider  = $this->release_provider( 'https://bitbucket.org/acme/plugin' );
			$reference = new RepositoryReference( 'acme/plugin', 'bb-uuid-1', false, null );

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
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore filesystem double.
			$GLOBALS['wp_filesystem'] = $previous_fs;
		}
	}

	private function install_direct_filesystem(): mixed {
		$previous = $GLOBALS['wp_filesystem'] ?? null;
		if ( ! class_exists( 'WP_Filesystem_Direct', false ) ) {
			require_once dirname( __DIR__ ) . '/RepositoryProvider/GitHubExternalExtensionWordPressFunctions.php';
		}
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test-scoped direct filesystem marker.
		$GLOBALS['wp_filesystem'] = new \WP_Filesystem_Direct( null );

		return $previous;
	}

	private function real_custody_bridge(): ManagedReleaseSourceBridge {
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/runtime.php';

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
				int $maximum_artifact_bytes = 52_428_800
			): object {
				unset( $conditional );
				$provider ??= 'github';
				$source     = $this->sources[ $provider ];
				$service    = new \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService(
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
					public function __construct( private \RAN\WPReleaseUpdater\V1\Provider\ReleaseCustodyService $service ) {}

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
						} catch ( \RAN\WPReleaseUpdater\V1\Runtime\ReleaseFailure $failure ) {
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
			static fn (): int => 52_428_800,
			static fn (): bool => true
		);
	}

	public function test_protocol_closures_filter_eight_key_assurance_facts_to_protocol_16_two_key_set(): void {
		$captured_raw = null;
		$bridge       = ( new \RAN\Tests\Support\FakeProtocol13ReleaseBridge(
			inspect_override: static function ( string $provider, string $type, string $locator, string $release_id, string $tag, string $channel, array $context, mixed $raw ) use ( &$captured_raw ): array {
				unset( $provider, $type, $locator, $release_id, $tag, $channel, $context );
				$captured_raw = $raw;
				return array(
					'ok'             => false,
					'code'           => 'filesystem_unsupported',
					'value'          => null,
					'retry_after'    => null,
					'cleanup_status' => 'not_applicable',
					'rejections'     => null,
					'fault'          => null,
				);
			}
		) )->bridge();
		$provider     = $this->release_provider(
			'https://github.com/acme/plugin',
			null,
			static fn (): array => array(
				'repository_identity' => '12345',
				'release_identity'    => '42',
				'tag'                 => 'v1.0.0',
				'draft'               => false,
				'prerelease'          => false,
				'details_url'         => 'https://github.com/acme/plugin/releases/tag/v1.0.0',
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
					'url'             => 'https://github.com/acme/plugin/releases/download/v1.0.0/plugin.zip',
					'allowed_origins' => array( 'https://github.com' ),
				),
			)
		);
		$previous_fs  = $this->install_direct_filesystem();
		try {
			try {
				$bridge->inspect_release( 'gh', $provider, 'plugin', new RepositoryReference( 'acme/plugin', '12345', false, null ), '42', 'v1.0.0', 'stable' );
				self::fail( 'Expected filesystem_unsupported envelope to map to site_filesystem_unsupported.' );
			} catch ( ProviderRequestFailed $failed ) {
				self::assertSame( 'site_filesystem_unsupported', $failed->failure->reason );
			}
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore filesystem double.
			$GLOBALS['wp_filesystem'] = $previous_fs;
		}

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
		$provider = $this->release_provider( 'https://github.com/acme/plugin' );
		$ref      = new RepositoryReference( 'acme/plugin', '12345', false, null );

		foreach ( array( 'dns_failed', 'blocked_by_site' ) as $fault_reason ) {
			$bridge      = ( new \RAN\Tests\Support\FakeProtocol13ReleaseBridge(
				inspect_override: static fn (): array => array(
					'ok'             => false,
					'code'           => 'operation_failed',
					'value'          => null,
					'retry_after'    => null,
					'cleanup_status' => 'not_applicable',
					'rejections'     => null,
					'fault'          => array(
						'reason'             => $fault_reason,
						'detail'             => null,
						'http_status'        => null,
						'retry_after'        => null,
						'reset_at'           => null,
						'remaining'          => null,
						'credential_present' => false,
					),
				)
			) )->bridge();
			$previous_fs = $this->install_direct_filesystem();
			try {
				try {
					$bridge->inspect_release( 'gh', $provider, 'plugin', $ref, '42', 'v1.0.0', 'stable' );
					self::fail( 'Expected ProviderRequestFailed for ' . $fault_reason );
				} catch ( ProviderRequestFailed $failed ) {
					self::assertSame( $fault_reason, $failed->failure->reason );
					self::assertSame( 'release_updater.operation_failed', $failed->failure->source_code );
				}
			} finally {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore filesystem double.
				$GLOBALS['wp_filesystem'] = $previous_fs;
			}
		}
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
