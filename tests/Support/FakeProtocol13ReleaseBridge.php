<?php
/**
 * Shared Protocol-13 fake registrar/bridge harness for Core release-tracking unit tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Support;

use Closure;
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseArtifactCustody;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\WordPress\ManagedReleaseSourceBridge;
use RAN\WordPress\ManagedReleaseUpdaterRegistrar;
use RuntimeException;

require_once dirname( __DIR__ ) . '/RepositoryProvider/GitHubExternalExtensionWordPressFunctions.php';

/**
 * Builds a real ManagedReleaseSourceBridge over an in-memory Protocol-13 runtime double.
 *
 * Every test double provider implements only the 4-method API 17 RepositoryReleaseSupport interface;
 * this runtime invokes the real Protocol-13 closures produced by ManagedReleaseSourceBridge so
 * exception translation, identity checks, and custody envelopes are exercised end-to-end.
 */
final class FakeProtocol13ReleaseBridge {

	public const int DEFAULT_MAX_BYTES = 52_428_800;

	/** @var (Closure(string, string, string, string, array<string, mixed>, mixed): array<string, mixed>)|null */
	private ?Closure $list_override;

	/** @var (Closure(string, string, string, string, string, string, array<string, mixed>, mixed): array<string, mixed>)|null */
	private ?Closure $inspect_override;

	/** @var (Closure(string, string, string, string, string, string, ?string, array<string, mixed>, mixed): array<string, mixed>)|null */
	private ?Closure $acquire_override;

	/** @var (Closure(string, array<string, mixed>): object)|null */
	private ?Closure $target_factory;

	/** @var (Closure(string, string): bool)|null */
	private ?Closure $has_registered_target;

	/** @var array<string, array{web_origin: string, list: Closure, resolve: Closure, canonical_update_uri: ?string}> */
	private array $sources = array();

	/** @var list<array<string, mixed>> */
	public array $registered_targets = array();

	/** @var list<array<string, mixed>> */
	public array $release_calls = array();

	/** @var (Closure(): bool)|null */
	public ?Closure $operation_guard = null;

	/** @var (Closure(string, string): string)|null */
	public ?Closure $native_begin = null;

	/** @var (Closure(string, string, string, string): void)|null */
	public ?Closure $native_complete = null;

	public bool $allow_mutable_automatic_updates = false;

	/**
	 * @param (callable(string, string, string, string, array<string, mixed>, mixed): array<string, mixed>)|null               $list_override
	 * @param (callable(string, string, string, string, string, string, array<string, mixed>, mixed): array<string, mixed>)|null $inspect_override
	 * @param (callable(string, string, string, string, string, string, ?string, array<string, mixed>, mixed): array<string, mixed>)|null $acquire_override
	 * @param (callable(string, array<string, mixed>): object)|null                                                            $target_factory
	 * @param (callable(string, string): bool)|null                                                                            $has_registered_target
	 */
	public function __construct(
		?callable $list_override = null,
		?callable $inspect_override = null,
		?callable $acquire_override = null,
		?callable $target_factory = null,
		?callable $has_registered_target = null
	) {
		$this->list_override         = null === $list_override ? null : Closure::fromCallable( $list_override );
		$this->inspect_override      = null === $inspect_override ? null : Closure::fromCallable( $inspect_override );
		$this->acquire_override      = null === $acquire_override ? null : Closure::fromCallable( $acquire_override );
		$this->target_factory        = null === $target_factory ? null : Closure::fromCallable( $target_factory );
		$this->has_registered_target = null === $has_registered_target ? null : Closure::fromCallable( $has_registered_target );
	}

	/**
	 * Create a ManagedReleaseSourceBridge wired to this in-memory Protocol-13 runtime.
	 *
	 * @param (callable(): int)|null                              $maximum_artifact_bytes
	 * @param (callable(): bool)|null                             $operation_allowed
	 * @param (callable(): bool)|null                             $allow_mutable_auto_updates
	 * @param (callable(string, string): string)|null             $native_mutation_begin
	 * @param (callable(string, string, string, string): void)|null $native_mutation_complete
	 */
	public function bridge(
		?callable $maximum_artifact_bytes = null,
		?callable $operation_allowed = null,
		?callable $allow_mutable_auto_updates = null,
		?callable $native_mutation_begin = null,
		?callable $native_mutation_complete = null
	): ManagedReleaseSourceBridge {
		return new ManagedReleaseSourceBridge(
			new ManagedReleaseUpdaterRegistrar( $this ),
			$maximum_artifact_bytes ?? static fn (): int => self::DEFAULT_MAX_BYTES,
			$operation_allowed ?? static fn (): bool => true,
			$allow_mutable_auto_updates,
			$native_mutation_begin ?? static fn (): string => '1700000001',
			$native_mutation_complete ?? static function (): void {
			}
		);
	}

	public function with_operation_guard( callable $guard ): self {
		$clone                  = clone $this;
		$clone->operation_guard = Closure::fromCallable( $guard );

		return $clone;
	}

	public function with_native_mutation_callbacks( callable $begin, callable $complete ): self {
		$clone                  = clone $this;
		$clone->native_begin    = Closure::fromCallable( $begin );
		$clone->native_complete = Closure::fromCallable( $complete );

		return $clone;
	}

	public function with_allow_mutable_automatic_updates( bool $allow = true ): self {
		$clone                                  = clone $this;
		$clone->allow_mutable_automatic_updates = $allow;

		return $clone;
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

	public function has_registered_target( string $target_type, string $installed_package_identity ): bool {
		if ( null !== $this->has_registered_target ) {
			return ( $this->has_registered_target )( $target_type, $installed_package_identity );
		}

		return false;
	}

	public function plugin( mixed ...$arguments ): object {
		return $this->build_target( 'plugin', $arguments );
	}

	public function theme( mixed ...$arguments ): object {
		return $this->build_target( 'theme', $arguments );
	}

	public function releases(
		string $provider,
		string $target_type,
		string $locator,
		string $repository_id,
		string $channel,
		mixed $conditional = null,
		int $maximum_artifact_bytes = self::DEFAULT_MAX_BYTES,
		bool $rejection_reasons = false
	): object {
		unset( $conditional );
		$source = $this->sources[ $provider ] ?? null;
		if ( null === $source ) {
			throw new RuntimeException( 'Missing release source for provider: ' . $provider );
		}
		$context               = array(
			'provider'               => $provider,
			'target_type'            => $target_type,
			'locator'                => $locator,
			'repository_id'          => $repository_id,
			'channel'                => $channel,
			'maximum_artifact_bytes' => $maximum_artifact_bytes,
			'rejection_reasons'      => $rejection_reasons,
			'web_origin'             => $source['web_origin'],
			'canonical_update_uri'   => $source['canonical_update_uri'] ?? ( $source['web_origin'] . '/' . $locator ),
		);
		$this->release_calls[] = $context;

		$list_closure     = $source['list'];
		$resolve_closure  = $source['resolve'];
		$list_override    = $this->list_override;
		$inspect_override = $this->inspect_override;
		$acquire_override = $this->acquire_override;

		return new class( $context, $list_closure, $resolve_closure, $list_override, $inspect_override, $acquire_override ) {
			/**
			 * @param array<string, mixed> $context
			 * @param (Closure(string, string, string, string, array<string, mixed>, mixed): array<string, mixed>)|null               $list_override
			 * @param (Closure(string, string, string, string, string, string, array<string, mixed>, mixed): array<string, mixed>)|null $inspect_override
			 * @param (Closure(string, string, string, string, string, string, ?string, array<string, mixed>, mixed): array<string, mixed>)|null $acquire_override
			 */
			public function __construct(
				private readonly array $context,
				private readonly Closure $list_closure,
				private readonly Closure $resolve_closure,
				private readonly ?Closure $list_override,
				private readonly ?Closure $inspect_override,
				private readonly ?Closure $acquire_override
			) {
			}

			/**
			 * @param array<string, mixed> $conditional
			 * @return array<string, mixed>
			 */
			public function list( array $conditional = array(), bool $asset_binding = false ): array {
				$raw = ( $this->list_closure )( $conditional, $asset_binding );
				if ( null !== $this->list_override ) {
					return ( $this->list_override )(
						(string) $this->context['provider'],
						(string) $this->context['target_type'],
						(string) $this->context['locator'],
						(string) $this->context['channel'],
						$this->context,
						$raw
					);
				}
				if ( ! is_array( $raw ) || true !== ( $raw['ok'] ?? null ) ) {
					return FakeProtocol13ReleaseBridge::failure_envelope( is_array( $raw ) ? $raw : array(), 'not_applicable' );
				}
				$candidates = array();
				foreach ( is_array( $raw['candidates'] ?? null ) ? $raw['candidates'] : array() as $item ) {
					if ( ! is_array( $item ) ) {
						continue;
					}
					if ( true === ( $item['draft'] ?? false ) ) {
						continue;
					}
					$tag          = (string) ( $item['tag'] ?? '' );
					$version      = is_string( $item['version'] ?? null ) && '' !== $item['version'] ? $item['version'] : ltrim( $tag, 'vV' );
					$candidate    = array(
						'release_identity'      => (string) ( $item['release_identity'] ?? '' ),
						'tag'                   => $tag,
						'version'               => $version,
						'prerelease'            => (bool) ( $item['prerelease'] ?? false ),
						'published_at'          => (string) ( $item['published_at'] ?? '2026-08-17T12:00:00Z' ),
						'expected_asset_names'  => is_array( $item['expected_asset_names'] ?? null ) ? $item['expected_asset_names'] : array(),
						'details_url'           => (string) ( $item['details_url'] ?? ( $this->context['canonical_update_uri'] . '/releases/tag/' . rawurlencode( $tag ) ) ),
						'artifact_identity'     => (string) ( $item['artifact_identity'] ?? '' ),
						'artifact_sha256'       => is_string( $item['artifact_sha256'] ?? null ) ? $item['artifact_sha256'] : '',
						'publication_immutable' => $item['publication_immutable'] ?? null,
						'provenance_verified'   => $item['provenance_verified'] ?? ( $item['publication_immutable'] ?? null ),
					);
					$candidates[] = $candidate;
				}
				$value = array(
					'candidates'   => $candidates,
					'not_modified' => (bool) ( $raw['not_modified'] ?? false ),
				);
				if ( array_key_exists( 'search_exhausted', $raw ) ) {
					$value['search_exhausted'] = $raw['search_exhausted'];
				}
				if ( array_key_exists( 'diagnostics', $raw ) ) {
					$value['diagnostics'] = $raw['diagnostics'];
				}

				return array(
					'ok'             => true,
					'code'           => 'releases_listed',
					'value'          => $value,
					'retry_after'    => null,
					'cleanup_status' => 'not_applicable',
				);
			}

			/** @return array<string, mixed> */
			public function inspect( string $release_identity, string $tag ): array {
				$raw = ( $this->resolve_closure )( $release_identity, $tag );
				if ( null !== $this->inspect_override ) {
					return ( $this->inspect_override )(
						(string) $this->context['provider'],
						(string) $this->context['target_type'],
						(string) $this->context['locator'],
						$release_identity,
						$tag,
						(string) $this->context['channel'],
						$this->context,
						$raw
					);
				}
				if ( ! is_array( $raw ) || true !== ( $raw['ok'] ?? null ) ) {
					return FakeProtocol13ReleaseBridge::failure_envelope( is_array( $raw ) ? $raw : array(), 'complete' );
				}

				return array(
					'ok'             => true,
					'code'           => 'release_inspected',
					'value'          => FakeProtocol13ReleaseBridge::inspection_facts( $this->context, $raw ),
					'retry_after'    => null,
					'cleanup_status' => 'complete',
				);
			}

			/** @return array<string, mixed> */
			public function acquire( string $release_identity, string $tag, ?string $expected_fingerprint = null ): array {
				$raw = ( $this->resolve_closure )( $release_identity, $tag );
				if ( null !== $this->acquire_override ) {
					return ( $this->acquire_override )(
						(string) $this->context['provider'],
						(string) $this->context['target_type'],
						(string) $this->context['locator'],
						$release_identity,
						$tag,
						(string) $this->context['channel'],
						$expected_fingerprint,
						$this->context,
						$raw
					);
				}
				if ( ! is_array( $raw ) || true !== ( $raw['ok'] ?? null ) ) {
					return FakeProtocol13ReleaseBridge::failure_envelope( is_array( $raw ) ? $raw : array(), 'complete' );
				}
				$facts = FakeProtocol13ReleaseBridge::inspection_facts( $this->context, $raw );
				if ( null !== $expected_fingerprint && ! hash_equals( $expected_fingerprint, (string) $facts['fingerprint'] ) ) {
					return FakeProtocol13ReleaseBridge::failure_envelope(
						array(
							'ok'   => false,
							'code' => 'release_changed',
						),
						'complete'
					);
				}
				$temp_path = tempnam( sys_get_temp_dir(), 'ran-fake-p13-' );
				if ( false === $temp_path ) {
					throw new RuntimeException( 'Could not allocate temporary fake release artifact.' );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only artifact fixture.
				file_put_contents( $temp_path, 'fake-protocol-13-archive' );
				$artifact = new class( $temp_path ) {
					private bool $discarded = false;

					public function __construct( private readonly string $path ) {
					}

					/** @param callable(string): mixed $callback */
					public function inspect( callable $callback ): mixed {
						if ( $this->discarded || ! is_file( $this->path ) ) {
							throw new RuntimeException( 'Temporary fake artifact is unavailable.' );
						}

						return $callback( $this->path );
					}

					public function discard(): bool {
						if ( $this->discarded ) {
							return true;
						}
						// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only temporary artifact cleanup.
						$this->discarded = ! file_exists( $this->path ) || unlink( $this->path );

						return $this->discarded;
					}
				};

				return array(
					'ok'             => true,
					'code'           => 'release_acquired',
					'value'          => array(
						'inspection' => $facts,
						'artifact'   => $artifact,
					),
					'retry_after'    => null,
					'cleanup_status' => 'retained',
				);
			}
		};
	}

	/**
	 * Build a standard Protocol-13 failure envelope from a closure error array.
	 *
	 * @param array<array-key, mixed> $raw
	 * @return array<string, mixed>
	 */
	public static function failure_envelope( array $raw, string $cleanup_status ): array {
		$code     = is_string( $raw['code'] ?? null ) ? $raw['code'] : 'operation_failed';
		$envelope = array(
			'ok'             => false,
			'code'           => $code,
			'value'          => null,
			'retry_after'    => 'rate_limited' === $code && is_int( $raw['retry_after'] ?? null ) ? $raw['retry_after'] : null,
			'cleanup_status' => $cleanup_status,
		);
		if ( 'package_incompatible' === $code && is_array( $raw['rejections'] ?? null ) ) {
			$envelope['rejections'] = $raw['rejections'];
		}

		return $envelope;
	}

	/**
	 * Build verified Protocol-13 inspection facts from a resolved release payload.
	 *
	 * @param array<string, mixed>    $context
	 * @param array<array-key, mixed> $resolved
	 * @return array<string, mixed>
	 */
	public static function inspection_facts( array $context, array $resolved ): array {
		$tag         = (string) ( $resolved['tag'] ?? '' );
		$version     = is_string( $resolved['version'] ?? null ) && '' !== $resolved['version'] ? $resolved['version'] : ltrim( $tag, 'vV' );
		$target_type = (string) $context['target_type'];
		$sha256      = is_string( $resolved['artifact_sha256'] ?? null ) && '' !== $resolved['artifact_sha256']
			? $resolved['artifact_sha256']
			: hash( 'sha256', (string) ( $resolved['artifact_identity'] ?? $tag ) );
		$size        = is_int( $resolved['artifact_size'] ?? null ) && $resolved['artifact_size'] > 0
			? $resolved['artifact_size']
			: 24;

		return array(
			'release_identity'       => (string) ( $resolved['release_identity'] ?? '' ),
			'tag'                    => $tag,
			'version'                => $version,
			'commit_identity'        => $resolved['commit_identity'] ?? null,
			'target_type'            => $target_type,
			'channel'                => (string) $context['channel'],
			'canonical_update_uri'   => (string) $context['canonical_update_uri'],
			'repository_locator'     => (string) $context['locator'],
			'repository_identity'    => (string) ( $resolved['repository_identity'] ?? $context['repository_id'] ),
			'package_root'           => 'theme' === $target_type ? 'example-theme' : 'example',
			'main_file'              => 'theme' === $target_type ? 'style.css' : 'example.php',
			'fingerprint'            => 'v2:' . hash( 'sha256', $tag . '|' . $sha256 ),
			'artifact_identity'      => (string) ( $resolved['artifact_identity'] ?? '' ),
			'artifact_sha256'        => $sha256,
			'artifact_size'          => $size,
			'maximum_artifact_bytes' => (int) $context['maximum_artifact_bytes'],
			'assurance_facts'        => is_array( $resolved['assurance_facts'] ?? null ) ? $resolved['assurance_facts'] : array(),
		);
	}

	/**
	 * Convert a Core RepositoryReleaseInspection (+ optional test artifact) into Protocol-13 inspection facts.
	 *
	 * @param array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	public static function inspection_to_facts(
		array $context,
		RepositoryReleaseInspection $inspection,
		?RepositoryReleaseArtifact $artifact = null,
		?string $artifact_path = null
	): array {
		$size   = 24;
		$sha256 = '' !== $inspection->artifact_sha256 ? $inspection->artifact_sha256 : str_repeat( 'a', 64 );
		if ( is_string( $artifact_path ) && is_file( $artifact_path ) ) {
			$measured_size = filesize( $artifact_path );
			$measured_sha  = hash_file( 'sha256', $artifact_path );
			if ( is_int( $measured_size ) && $measured_size > 0 && is_string( $measured_sha ) ) {
				$size   = $measured_size;
				$sha256 = $measured_sha;
			}
		}

		$commit_identity = $inspection->provider_commit_id;
		if ( null !== $artifact && method_exists( $artifact, 'provider_commit_id' ) ) {
			$candidate_commit = $artifact->provider_commit_id();
			if ( is_string( $candidate_commit ) || null === $candidate_commit ) {
				$commit_identity = $candidate_commit;
			}
		}

		return array(
			'release_identity'       => $inspection->provider_release_id,
			'tag'                    => $inspection->tag,
			'version'                => null !== $artifact ? $artifact->version() : $inspection->version,
			'commit_identity'        => $commit_identity,
			'target_type'            => (string) $context['target_type'],
			'channel'                => (string) $context['channel'],
			'canonical_update_uri'   => (string) $context['canonical_update_uri'],
			'repository_locator'     => (string) $context['locator'],
			'repository_identity'    => (string) $context['repository_id'],
			'package_root'           => null !== $artifact ? $artifact->package_root() : $inspection->package_root,
			'main_file'              => null !== $artifact ? $artifact->main_file() : $inspection->main_file,
			'fingerprint'            => $inspection->fingerprint,
			'artifact_identity'      => $inspection->artifact_identity,
			'artifact_sha256'        => $sha256,
			'artifact_size'          => $size,
			'maximum_artifact_bytes' => (int) $context['maximum_artifact_bytes'],
			'assurance_facts'        => array_filter(
				array(
					'publication_immutable' => $inspection->publication_immutable,
					'provenance_verified'   => $inspection->provenance_verified,
				),
				static fn ( mixed $value ): bool => null !== $value
			),
		);
	}

	/**
	 * Wrap a test RepositoryReleaseArtifact into the Protocol-13 updater artifact handle shape.
	 */
	public static function wrap_artifact( RepositoryReleaseArtifact $artifact ): object {
		return new class( $artifact ) {
			private ?RepositoryReleaseArtifactCustody $custody = null;

			public function __construct( private readonly RepositoryReleaseArtifact $artifact ) {
			}

			/** @param callable(string): mixed $callback */
			public function inspect( callable $callback ): mixed {
				$this->custody ??= $this->artifact->handoff_to_core();

				return $this->custody->inspect( $callback );
			}

			public function discard(): bool {
				if ( null !== $this->custody ) {
					return $this->custody->discard();
				}

				return $this->artifact->discard();
			}
		};
	}

	/**
	 * Convert a Core RepositoryReleaseNativeTargetStatus into the exact broker outer status array.
	 *
	 * @return array<string, mixed>
	 */
	public static function status_to_broker_outer( \RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus $status ): array {
		if ( ! $status->active ) {
			return array(
				'state'                => 'inactive',
				'declaration_accepted' => false,
				'hooks_registered'     => false,
				'code'                 => '' !== $status->failure_code ? preg_replace( '/\Agithub_updater_/', '', $status->failure_code ) : 'target_inactive',
				'native'               => null,
			);
		}
		$reverse_candidate = match ( $status->candidate_code ) {
			'release_identity_verified' => 'archive_identity_verified',
			'release_version_mismatch' => 'archive_version_mismatch',
			'package_header_missing' => 'archive_header_missing',
			'package_header_ambiguous' => 'archive_header_duplicate',
			'package_header_invalid' => 'archive_metadata_identity_mismatch',
			'package_archive_unreadable' => 'archive_unreadable',
			'package_archive_entry_unreadable' => 'archive_entry_unreadable',
			'package_archive_header_unreadable' => 'archive_header_unreadable',
			'package_archive_encrypted' => 'archive_encrypted',
			'package_zip_extension_unavailable' => 'archive_zip_extension_unavailable',
			'package_archive_too_large' => 'archive_size_limit',
			'package_archive_path_unsafe' => 'archive_path_unsafe',
			'package_archive_identity_mismatch' => 'archive_file_identity_mismatch',
			'package_archive_policy_invalid' => 'archive_target_policy_invalid',
			'package_archive_changed' => 'archive_changed_before_extraction',
			'package_archive_path_duplicate' => 'archive_path_duplicate',
			'package_archive_root_invalid' => 'archive_root_not_single',
			'package_archive_entry_limit' => 'archive_entry_limit',
			'package_update_uri_invalid' => 'archive_update_uri_mismatch',
			'archive_php_requirement_incompatible' => 'archive_php_requirement_incompatible',
			'archive_wordpress_requirement_incompatible' => 'archive_wordpress_requirement_incompatible',
			'digest_missing' => 'digest_missing',
			'download_digest_mismatch' => 'download_digest_mismatch',
			'download_size_mismatch' => 'download_size_mismatch',
			'plan_feature_unavailable' => 'plan_feature_unavailable',
			'github_updater_release_incompatible' => 'candidate_not_newer',
			'github_updater_candidate_admission_rejected' => 'candidate_admission_rejected',
			'github_updater_candidate_descriptor_mismatch' => 'candidate_descriptor_mismatch',
			'github_updater_candidate_inspection_failed' => 'candidate_inspection_failed',
			'github_updater_candidate_invalid' => 'candidate_invalid',
			'github_updater_candidate_list_invalid' => 'candidate_list_invalid',
			'github_updater_candidate_validation_failed' => 'candidate_validation_failed',
			'github_updater_release_list_failed' => 'release_list_failed',
			'' => null,
			default => $status->candidate_code,
		};
		$offered_id = '' !== $status->candidate_provider_release_id
			? $status->candidate_provider_release_id
			: ( '' !== $status->offered_version ? '101' : null );
		$native     = array(
			'candidate_header_version'  => '' !== $status->candidate_package_header_version ? $status->candidate_package_header_version : null,
			'candidate_tag'             => '' !== $status->candidate_release_tag ? $status->candidate_release_tag : null,
			'candidate_validation_code' => $reverse_candidate,
			'candidate_version'         => '' !== $status->candidate_release_version ? $status->candidate_release_version : null,
			'failure_code'              => '' !== $status->failure_code ? $status->failure_code : null,
			'installed_version'         => '1.0.0',
			'last_check'                => $status->last_check,
			'last_native_outcome'       => null,
			'offered_release_identity'  => $offered_id,
			'offered_version'           => '' !== $status->offered_version ? $status->offered_version : null,
			'relationship'              => '' !== $status->version_relationship ? $status->version_relationship : null,
		);
		if ( null !== $status->next_check ) {
			$native['next_check'] = $status->next_check;
		}

		return array(
			'state'                => 'active',
			'declaration_accepted' => true,
			'hooks_registered'     => true,
			'code'                 => 'target_active',
			'native'               => $native,
		);
	}

	/** @param array<int|string, mixed> $arguments */
	private function build_target( string $type, array $arguments ): object {
		$options                    = array(
			'runtime_provider'       => $arguments[0] ?? '',
			'metadata_file'          => $arguments[1] ?? '',
			'repository'             => $arguments[2] ?? '',
			'provider_repository_id' => $arguments[3] ?? '',
			'channel'                => $arguments[4] ?? 'stable',
			'deployment_policy'      => $arguments[5] ?? 'manual',
			'maximum_artifact_bytes' => $arguments[7] ?? self::DEFAULT_MAX_BYTES,
		);
		$this->registered_targets[] = array(
			'type'                            => $type,
			'options'                         => $options,
			'allow_mutable_automatic_updates' => $this->allow_mutable_automatic_updates,
		);
		if ( null !== $this->target_factory ) {
			$target = ( $this->target_factory )( $type, $options );
			if ( $target instanceof \RAN\RepositoryProvider\RepositoryReleaseNativeTarget ) {
				return new class( $target ) {
					public function __construct( private readonly \RAN\RepositoryProvider\RepositoryReleaseNativeTarget $inner ) {
					}

					public function register(): bool {
						return $this->inner->register();
					}

					public function refresh(): bool {
						return $this->inner->refresh();
					}

					/** @return array<string, mixed> */
					public function status(): array {
						return FakeProtocol13ReleaseBridge::status_to_broker_outer( $this->inner->status() );
					}
				};
			}

			return $target;
		}

		return new class() {
			public function register(): bool {
				return true;
			}

			/** @return array<string, mixed> */
			public function status(): array {
				return FakeProtocol13ReleaseBridge::status_to_broker_outer(
					new \RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus( true )
				);
			}

			public function refresh(): bool {
				return true;
			}
		};
	}
}
