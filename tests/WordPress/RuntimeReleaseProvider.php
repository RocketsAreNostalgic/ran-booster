<?php

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquisition;
use RAN\RepositoryProvider\RepositoryReleaseSupport;

final class RuntimeReleaseProvider implements RepositoryProvider, RepositoryReleaseSupport {
	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

	private \Closure $list_releases;
	private \Closure $inspect;
	/** @var \Closure(mixed ...): mixed */
	private \Closure $target_factory;

	private ?RepositoryReference $last_repository = null;

	public function __construct(
		private string $code = 'gh',
		private string $base_url = 'https://github.com/',
		?callable $list_releases = null,
		?callable $inspect = null,
		?callable $target_factory = null,
		private bool|\Throwable $collision = false
	) {
		$this->list_releases = null === $list_releases
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The release-runtime fixture callback retains the registered factory or provider callable signature while returning a controlled result.
			? static fn ( string $type, RepositoryReference $repository, string $channel ): RepositoryReleaseCandidateList => new RepositoryReleaseCandidateList(
				array( new RepositoryReleaseCandidate( '101', 'v2.0.0', '2.0.0', false, '2026-08-17T12:00:00Z', array( 'example.zip' ) ) )
			)
			: \Closure::fromCallable( $list_releases );
		$this->inspect = null === $inspect
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed,Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The release-runtime fixture callback retains the registered factory or provider callable signature while returning a controlled result.
			? static fn ( string $type, RepositoryReference $repository, string $release_id, string $tag, string $channel ): RepositoryReleaseInspection => new RepositoryReleaseInspection(
				$release_id,
				$tag,
				'2.0.0',
				str_repeat( 'a', 40 ),
				'plugin' === $type ? 'example' : 'example-theme',
				'plugin' === $type ? 'example.php' : 'style.css',
				'v2:' . str_repeat( 'b', 64 )
			)
			: \Closure::fromCallable( $inspect );
		$this->target_factory = null === $target_factory
			? static fn ( mixed ...$options ): RepositoryReleaseNativeTarget => new RuntimeUpdaterFacade( $options )
			: \Closure::fromCallable( $target_factory );
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( $this->code ), 'Release fixture', $this->base_url, 'Owner' );
	}

	public function expected_update_uri( RepositoryReference $repository ): string {
		return $this->base_url . $repository->locator;
	}

	public function release_details_url( RepositoryReference $repository, string $tag ): string {
		return '' === $tag ? '' : $this->expected_update_uri( $repository ) . '/releases/tag/' . rawurlencode( $tag );
	}

	public function list_releases(
		RepositoryReference $repository,
		array $conditional = array(),
		bool $asset_binding = false
	): array {
		unset( $conditional, $asset_binding );
		$this->last_repository = $repository;

		return array(
			'candidates' => array(
				array(
					'release_identity'      => '101',
					'tag'                   => 'v2.0.0',
					'version'               => '2.0.0',
					'draft'                 => false,
					'prerelease'            => false,
					'publication_immutable' => true,
					'published_at'          => '2026-08-17T12:00:00Z',
					'details_url'           => $this->release_details_url( $repository, 'v2.0.0' ),
					'expected_asset_names'  => array( 'example.zip' ),
				),
			),
		);
	}

	public function resolve_release(
		RepositoryReference $repository,
		string $provider_release_id,
		?string $expected_tag = null
	): array {
		$this->last_repository = $repository;
		$tag                   = $expected_tag ?? 'v2.0.0';

		return array(
			'repository_identity' => (string) ( $repository->provider_repository_id ?? '123456789' ),
			'release_identity'    => $provider_release_id,
			'tag'                 => $tag,
			'draft'               => false,
			'prerelease'          => false,
			'details_url'         => $this->release_details_url( $repository, $tag ),
			'commit_identity'     => str_repeat( 'a', 40 ),
			'artifact_filename'   => 'example.zip',
			'artifact_identity'   => 'asset-' . $provider_release_id,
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
				'url'             => $this->expected_update_uri( $repository ) . '/releases/download/' . rawurlencode( $tag ) . '/example.zip',
				'allowed_origins' => array( rtrim( $this->base_url, '/' ) ),
			),
		);
	}

	public function list_fixture( string $package_type, RepositoryReference $repository, string $channel ): RepositoryReleaseCandidateList {
		return ( $this->list_releases )( $package_type, $repository, $channel );
	}

	public function inspect_fixture(
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $channel
	): RepositoryReleaseInspection {
		return ( $this->inspect )( $package_type, $repository, $provider_release_id, $tag, $channel );
	}

	public function has_collision(): bool {
		if ( $this->collision instanceof \Throwable ) {
			throw $this->collision;
		}

		return $this->collision;
	}

	/** @param array<string, mixed> $options */
	public function target_fixture( string $package_type, array $options ): RepositoryReleaseNativeTarget {
		$metadata_file = (string) ( $options['metadata_file'] ?? '' );
		$package_root  = basename( dirname( $metadata_file ) );
		$installed     = 'theme' === $package_type ? $package_root : $package_root . '/' . basename( $metadata_file );
		$mapped        = array(
			'targetType'        => $package_type,
			'repository'        => new RepositoryReference(
				(string) ( $options['repository'] ?? 'owner/example' ),
				(string) ( $options['provider_repository_id'] ?? '123456789' ),
				false,
				null
			),
			'plugin_file'       => $metadata_file,
			'pluginSlug'        => $package_root,
			'installedIdentity' => $installed,
			'channel'           => (string) ( $options['channel'] ?? 'stable' ),
			'autoUpdatePolicy'  => (string) ( $options['deployment_policy'] ?? 'manual' ),
		);
		if ( 'theme' === $package_type ) {
			$mapped['stylesheet'] = $installed;
		}
		$target = ( $this->target_factory )( ...$mapped );
		if ( ! $target instanceof RepositoryReleaseNativeTarget ) {
			throw new \RuntimeException( 'The fixture native target is invalid.' );
		}

		return $target;
	}

	/**
	 * Build a real ManagedReleaseSourceBridge wired to any RuntimeReleaseProvider instances in $providers.
	 */
	public static function bridge( \RAN\RepositoryProvider\ProviderRegistry $providers ): \RAN\WordPress\ManagedReleaseSourceBridge {
		$find = static function ( string $runtime_provider ) use ( $providers ): ?self {
			$code = 'github' === $runtime_provider ? 'gh' : $runtime_provider;
			try {
				$provider = $providers->get( $code );
			} catch ( \Throwable ) {
				return null;
			}

			return $provider instanceof self ? $provider : null;
		};

		$runtime = new \RAN\Tests\Support\FakeProtocol13ReleaseBridge(
			list_override: static function (
				string $provider_code,
				string $target_type,
				string $locator,
				string $channel,
				array $context,
				mixed $raw
			) use ( $find ): array {
				$provider = $find( $provider_code );
				if ( null === $provider ) {
					if ( ! is_array( $raw ) || true !== ( $raw['ok'] ?? null ) ) {
						return \RAN\Tests\Support\FakeProtocol13ReleaseBridge::failure_envelope( is_array( $raw ) ? $raw : array(), 'not_applicable' );
					}

					return array(
						'ok'             => true,
						'code'           => 'releases_listed',
						'value'          => array(
							'candidates'   => is_array( $raw['candidates'] ?? null ) ? $raw['candidates'] : array(),
							'not_modified' => false,
						),
						'retry_after'    => null,
						'cleanup_status' => 'not_applicable',
						'rejections'     => null,
						'fault'          => null,
					);
				}
				try {
					$reference  = $provider->last_repository ?? new RepositoryReference( $locator, (string) $context['repository_id'], false, null );
					$list       = $provider->list_fixture( $target_type, $reference, $channel );
					$candidates = array();
					foreach ( $list->candidates as $candidate ) {
						$candidates[] = array(
							'release_identity'      => $candidate->provider_release_id,
							'tag'                   => $candidate->tag,
							'version'               => $candidate->version,
							'prerelease'            => $candidate->prerelease,
							'published_at'          => $candidate->published_at,
							'expected_asset_names'  => $candidate->expected_asset_names,
							'details_url'           => $provider->release_details_url( $reference, $candidate->tag ),
							'artifact_identity'     => $candidate->artifact_identity,
							'artifact_sha256'       => $candidate->artifact_sha256,
							'publication_immutable' => $candidate->publication_immutable,
							'provenance_verified'   => $candidate->provenance_verified,
						);
					}
					$value = array(
						'candidates'   => $candidates,
						'not_modified' => false,
					);
					if ( null !== $list->search_exhausted || null !== $list->diagnostics ) {
						$value['search_exhausted'] = $list->search_exhausted;
						if ( is_array( $list->diagnostics ) ) {
							$wire_drops = array();
							foreach ( $list->diagnostics['drops'] as $drop ) {
								$wire_drops[] = array(
									'release_identity' => null,
									'reason'           => $drop['reason'],
									'tag'              => $drop['tag'],
								);
							}
							$value['diagnostics'] = array(
								'scanned_count' => $list->diagnostics['scanned_count'],
								'dropped_count' => $list->diagnostics['dropped_count'],
								'drops'         => $wire_drops,
								'truncated'     => $list->diagnostics['truncated'],
							);
						} else {
							$value['diagnostics'] = null;
						}
					}

					return array(
						'ok'             => true,
						'code'           => 'releases_listed',
						'value'          => $value,
						'retry_after'    => null,
						'cleanup_status' => 'not_applicable',
						'rejections'     => null,
						'fault'          => null,
					);
				} catch ( \RAN\RepositoryProvider\ProviderRequestFailed $failure ) {
					throw $failure;
				} catch ( \RAN\RepositoryProvider\RepositoryReleaseRejected $failure ) {
					return \RAN\Tests\Support\FakeProtocol13ReleaseBridge::failure_envelope(
						\RAN\WordPress\ManagedReleaseSourceBridge::translate_exception_to_envelope( $failure, true ),
						'complete'
					);
				} catch ( \RuntimeException $failure ) {
					if ( 0 !== $failure->getCode() ) {
						$code   = (int) $failure->getCode();
						$reason = match ( $code ) {
							401 => 'credential_rejected',
							403 => 'permission_denied',
							404 => 'repository_not_found_or_no_access',
							429 => 'rate_limited',
							default => 'http_5xx',
						};
						throw new \RAN\RepositoryProvider\ProviderRequestFailed(
							new \RAN\RepositoryProvider\ProviderFailure( $reason, $code >= 400 && $code <= 599 ? $code : null ),
							$failure
						);
					}

					return \RAN\Tests\Support\FakeProtocol13ReleaseBridge::failure_envelope(
						\RAN\WordPress\ManagedReleaseSourceBridge::translate_exception_to_envelope( $failure, false ),
						'not_applicable'
					);
				} catch ( \Throwable $failure ) {
					return \RAN\Tests\Support\FakeProtocol13ReleaseBridge::failure_envelope(
						\RAN\WordPress\ManagedReleaseSourceBridge::translate_exception_to_envelope( $failure, false ),
						'not_applicable'
					);
				}
			},
			inspect_override: static function (
				string $provider_code,
				string $target_type,
				string $locator,
				string $release_id,
				string $tag,
				string $channel,
				array $context,
				mixed $raw
			) use ( $find ): array {
				$provider = $find( $provider_code );
				if ( null === $provider ) {
					if ( ! is_array( $raw ) || true !== ( $raw['ok'] ?? null ) ) {
						return \RAN\Tests\Support\FakeProtocol13ReleaseBridge::failure_envelope( is_array( $raw ) ? $raw : array(), 'complete' );
					}

					return array(
						'ok'             => true,
						'code'           => 'release_inspected',
						'value'          => \RAN\Tests\Support\FakeProtocol13ReleaseBridge::inspection_facts( $context, $raw ),
						'retry_after'    => null,
						'cleanup_status' => 'complete',
						'rejections'     => null,
						'fault'          => null,
					);
				}
				try {
					$reference  = $provider->last_repository ?? new RepositoryReference( $locator, (string) $context['repository_id'], false, null );
					$inspection = $provider->inspect_fixture( $target_type, $reference, $release_id, $tag, $channel );

					return array(
						'ok'             => true,
						'code'           => 'release_inspected',
						'value'          => array(
							'release_identity'       => $inspection->provider_release_id,
							'tag'                    => $inspection->tag,
							'version'                => $inspection->version,
							'commit_identity'        => $inspection->provider_commit_id,
							'target_type'            => $target_type,
							'channel'                => $channel,
							'canonical_update_uri'   => (string) $context['canonical_update_uri'],
							'repository_locator'     => $locator,
							'repository_identity'    => (string) $context['repository_id'],
							'package_root'           => $inspection->package_root,
							'main_file'              => $inspection->main_file,
							'fingerprint'            => $inspection->fingerprint,
							'artifact_identity'      => $inspection->artifact_identity,
							'artifact_sha256'        => $inspection->artifact_sha256,
							'artifact_size'          => 1024,
							'maximum_artifact_bytes' => (int) $context['maximum_artifact_bytes'],
							'assurance_facts'        => array_filter(
								array(
									'publication_immutable' => $inspection->publication_immutable,
									'provenance_verified' => $inspection->provenance_verified,
								),
								static fn ( mixed $value ): bool => null !== $value
							),
						),
						'retry_after'    => null,
						'cleanup_status' => 'complete',
						'rejections'     => null,
						'fault'          => null,
					);
				} catch ( \RAN\RepositoryProvider\ProviderRequestFailed $failure ) {
					throw $failure;
				} catch ( \RAN\RepositoryProvider\RepositoryReleaseRejected $failure ) {
					return \RAN\Tests\Support\FakeProtocol13ReleaseBridge::failure_envelope(
						\RAN\WordPress\ManagedReleaseSourceBridge::translate_exception_to_envelope( $failure, true ),
						'complete'
					);
				} catch ( \RuntimeException $failure ) {
					if ( 0 !== $failure->getCode() ) {
						$code   = (int) $failure->getCode();
						$reason = match ( $code ) {
							401 => 'credential_rejected',
							403 => 'permission_denied',
							404 => 'repository_not_found_or_no_access',
							429 => 'rate_limited',
							default => 'http_5xx',
						};
						throw new \RAN\RepositoryProvider\ProviderRequestFailed(
							new \RAN\RepositoryProvider\ProviderFailure( $reason, $code >= 400 && $code <= 599 ? $code : null ),
							$failure
						);
					}

					return \RAN\Tests\Support\FakeProtocol13ReleaseBridge::failure_envelope(
						\RAN\WordPress\ManagedReleaseSourceBridge::translate_exception_to_envelope( $failure, false ),
						'not_applicable'
					);
				} catch ( \Throwable $failure ) {
					return \RAN\Tests\Support\FakeProtocol13ReleaseBridge::failure_envelope(
						\RAN\WordPress\ManagedReleaseSourceBridge::translate_exception_to_envelope( $failure, true ),
						'complete'
					);
				}
			},
			target_factory: static function ( string $type, array $options ) use ( $find ): object {
				$provider = $find( (string) ( $options['runtime_provider'] ?? '' ) );
				if ( null !== $provider ) {
					return $provider->target_fixture( $type, $options );
				}

				return new RuntimeUpdaterFacade( $options );
			},
			has_registered_target: static function () use ( $providers ): bool {
				foreach ( $providers->all() as $provider ) {
					if ( $provider instanceof self && $provider->has_collision() ) {
						return true;
					}
				}

				return false;
			}
		);

		return $runtime->bridge(
			native_mutation_begin: static fn ( string $type, string $id ): string => $type . ':' . $id,
			native_mutation_complete: static function (): void {
			}
		);
	}
}
