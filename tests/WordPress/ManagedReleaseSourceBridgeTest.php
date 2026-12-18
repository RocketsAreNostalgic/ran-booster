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
		self::assertSame( 'operation_failed', $list_rejection['code'] );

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
		self::assertSame( 'bb', $recorder->plugin_args[0][0] );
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
						);
					}
				};
			}
		};

		$previous_fs = $GLOBALS['wp_filesystem'] ?? null;
		if ( ! class_exists( 'WP_Filesystem_Direct', false ) ) {
			require_once dirname( __DIR__ ) . '/RepositoryProvider/GitHubExternalExtensionWordPressFunctions.php';
		}
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test-scoped direct filesystem marker.
		$GLOBALS['wp_filesystem'] = new \WP_Filesystem_Direct( null );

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
