<?php
/**
 * Core Protocol-16 bridge connecting thin 4-method RepositoryReleaseSupport providers to rocketsarenostalgic/wp-release-updater.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\WordPress;

use Closure;
use InvalidArgumentException;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquisition;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\RepositoryProvider\Support\BoundedHttpClient;
use RAN\RepositoryProvider\Support\OperationRefused;
use RuntimeException;
use Throwable;

/**
 * Centralizes Protocol 16 custom-source wiring, closure exception-to-envelope translation,
 * prospective listing/inspection/acquisition, and native target construction for every release provider.
 *
 * @internal Core release-custody orchestrator; never exposed on the Provider API surface.
 */
final class ManagedReleaseSourceBridge {

	private const int MAX_RETRY_AFTER = 86400;

	/** @var array<string, true> Closed 7-key public envelope keys emitted by Protocol 16 release sources. */
	private const array ENVELOPE_KEYS = array(
		'ok'             => true,
		'code'           => true,
		'value'          => true,
		'retry_after'    => true,
		'cleanup_status' => true,
		'rejections'     => true,
		'fault'          => true,
	);

	/** @var Closure(): int */
	private Closure $maximum_artifact_bytes;

	/** @var (Closure(): bool)|null */
	private ?Closure $operation_allowed;

	/** @var array{requires_php?: string, requires_wordpress?: string} */
	private array $last_compatibility_requirements = array();

	/** @var (Closure(): bool)|null */
	private ?Closure $allow_mutable_auto_updates;

	/** @var (Closure(string, string): string)|null */
	private ?Closure $native_mutation_begin;

	/** @var (Closure(string, string, string, string): void)|null */
	private ?Closure $native_mutation_complete;

	/** @var array<string, array{0: Closure, 1: Closure}> Per-request stable closure pairs preserving Protocol 16 same_declaration() identity. */
	private array $native_closures = array();

	/**
	 * @param callable(): int                                         $maximum_artifact_bytes
	 * @param (callable(): bool)|null                                 $operation_allowed
	 * @param (callable(): bool)|null                                 $allow_mutable_auto_updates
	 * @param (callable(string, string): string)|null                 $native_mutation_begin
	 * @param (callable(string, string, string, string): void)|null   $native_mutation_complete
	 */
	public function __construct(
		private readonly ManagedReleaseUpdaterRegistrar $registrar,
		callable $maximum_artifact_bytes,
		?callable $operation_allowed = null,
		?callable $allow_mutable_auto_updates = null,
		?callable $native_mutation_begin = null,
		?callable $native_mutation_complete = null
	) {
		if ( ( null === $native_mutation_begin ) !== ( null === $native_mutation_complete ) ) {
			throw new InvalidArgumentException( 'Native release mutation callbacks must be supplied together.' );
		}
		$this->maximum_artifact_bytes     = Closure::fromCallable( $maximum_artifact_bytes );
		$this->operation_allowed          = null === $operation_allowed ? null : Closure::fromCallable( $operation_allowed );
		$this->allow_mutable_auto_updates = null === $allow_mutable_auto_updates ? null : Closure::fromCallable( $allow_mutable_auto_updates );
		$this->native_mutation_begin      = null === $native_mutation_begin ? null : Closure::fromCallable( $native_mutation_begin );
		$this->native_mutation_complete   = null === $native_mutation_complete ? null : Closure::fromCallable( $native_mutation_complete );
	}

	/** Map Booster's provider code to the updater runtime's canonical provider identifier (`gh` -> `github`). */
	public static function runtime_provider_code( string $provider_code ): string {
		return 'gh' === $provider_code ? 'github' : $provider_code;
	}

	/** Report whether the selected updater runtime already registered a native target for this installed package. */
	public function has_registered_target( string $package_type, string $installed_identifier ): bool {
		return $this->registrar->has_registered_target( $package_type, $installed_identifier );
	}

	/**
	 * Build one native release target backed by Protocol 16 closures, Core's operation guard, and Core's mutation callbacks.
	 */
	public function create_native_target(
		string $provider_code,
		RepositoryReleaseSupport $provider,
		string $package_type,
		RepositoryReference $repository,
		string $metadata_file,
		string $installed_identifier,
		string $channel,
		string $deployment_policy
	): RepositoryReleaseNativeTarget {
		$repository_id = $repository->provider_repository_id;
		if ( null === $repository_id || '' === trim( $repository_id ) ) {
			throw new RuntimeException( 'The managed release native target repository identity is invalid.' );
		}
		if ( null === $this->operation_allowed || null === $this->native_mutation_begin || null === $this->native_mutation_complete ) {
			throw new RuntimeException( 'Managed release native mutation coordination is unavailable.' );
		}
		[ $runtime_provider, $web_origin, $canonical_update_uri ] = $this->resolve_source_binding( $provider_code, $provider, $repository );

		$closure_key = implode(
			"\0",
			array(
				(string) spl_object_id( $provider ),
				$package_type,
				strtolower( str_replace( '\\', '/', $installed_identifier ) ),
				$runtime_provider,
				$repository->locator,
				$repository_id,
				$repository->credential_id ?? '',
				$repository->private ? '1' : '0',
				$canonical_update_uri,
			)
		);
		if ( ! isset( $this->native_closures[ $closure_key ] ) ) {
			$ignored_failure                       = null;
			$this->native_closures[ $closure_key ] = $this->build_protocol_closures( $provider, $repository, $ignored_failure );
		}
		[ $list_closure, $resolve_closure ] = $this->native_closures[ $closure_key ];

		$bound_registrar = $this->registrar
			->with_operation_guard( $this->operation_allowed )
			->with_native_mutation_callbacks( $this->native_mutation_begin, $this->native_mutation_complete )
			->with_release_source(
				$runtime_provider,
				$web_origin,
				$list_closure,
				$resolve_closure,
				$canonical_update_uri
			);

		return new ManagedReleaseNativeTarget(
			$bound_registrar,
			$runtime_provider,
			$package_type,
			$metadata_file,
			$repository->locator,
			$repository_id,
			$channel,
			$deployment_policy,
			$this->maximum_artifact_bytes,
			$this->allow_mutable_auto_updates
		);
	}

	/**
	 * List bounded candidate releases through Protocol 16 custody and return Core's candidate projection.
	 *
	 * @throws InvalidArgumentException  When repository identity or candidate asset names are malformed.
	 * @throws ProviderRequestFailed     When filesystem, credentials, plan limits, rate limits, or host access fail.
	 * @throws RepositoryReleaseRejected When the provider reports a closed release-level rejection during listing.
	 * @throws RuntimeException          When the operation guard aborts or the updater response is invalid.
	 */
	public function list_release_candidates(
		string $provider_code,
		RepositoryReleaseSupport $provider,
		string $package_type,
		RepositoryReference $repository,
		string $channel
	): RepositoryReleaseCandidateList {
		$this->assert_operation_allowed();
		if ( ! $this->ensure_direct_filesystem() ) {
			$this->filesystem_unsupported();
		}

		$provider_failure        = null;
		$release_rejection       = null;
		[ $source, $web_origin ] = $this->prospective_source( $provider_code, $provider, $package_type, $repository, $channel, $provider_failure, $release_rejection );
		if ( ! is_callable( array( $source, 'list' ) ) ) {
			throw new RuntimeException( 'The public release source is incompatible.' );
		}
		$result = $this->invoke_release_source(
			static fn (): mixed => $source->list( array() ),
			'Release candidate listing is unavailable.'
		);
		$this->assert_operation_allowed();
		$this->handle_listing_failure( $result, $provider_failure, $release_rejection );
		if ( ! $this->is_success_envelope( $result, 'releases_listed', 'not_applicable' )
			|| ! is_array( $result['value']['candidates'] ?? null )
			|| ! empty( $result['value']['not_modified'] ) ) {
			throw new RuntimeException( 'The provider returned invalid release candidates.', 502 );
		}

		$candidates = array();
		foreach ( $result['value']['candidates'] as $release ) {
			if ( ! is_array( $release )
				|| ! is_string( $release['release_identity'] ?? null )
				|| ! is_string( $release['tag'] ?? null )
				|| ! is_string( $release['version'] ?? null )
				|| ! is_bool( $release['prerelease'] ?? null )
				|| ! is_string( $release['published_at'] ?? null )
				|| ! is_array( $release['expected_asset_names'] ?? null )
				|| ! is_string( $release['details_url'] ?? null )
				|| ! str_starts_with( strtolower( $release['details_url'] ), $web_origin . '/' ) ) {
				throw new RuntimeException( 'The provider returned invalid release candidates.', 502 );
			}
			if ( ! array_is_list( $release['expected_asset_names'] ) ) {
				throw new InvalidArgumentException( 'The repository release candidate is invalid.' );
			}
			foreach ( $release['expected_asset_names'] as $asset_name ) {
				if ( ! is_string( $asset_name ) ) {
					throw new InvalidArgumentException( 'The repository release candidate is invalid.' );
				}
			}
			if ( ( array_key_exists( 'publication_immutable', $release ) && ! is_bool( $release['publication_immutable'] ) && null !== $release['publication_immutable'] )
				|| ( array_key_exists( 'provenance_verified', $release ) && ! is_bool( $release['provenance_verified'] ) && null !== $release['provenance_verified'] ) ) {
				throw new RuntimeException( 'The provider returned invalid release candidates.', 502 );
			}
			[ $artifact_identity, $artifact_sha256 ] = $this->artifact_evidence( $release );
			$candidates[]                            = new RepositoryReleaseCandidate(
				$release['release_identity'],
				$release['tag'],
				$release['version'],
				$release['prerelease'],
				$release['published_at'],
				$release['expected_asset_names'],
				$artifact_identity,
				$artifact_sha256,
				$release['publication_immutable'] ?? null,
				$release['provenance_verified'] ?? null
			);
		}

		if ( array_key_exists( 'search_exhausted', $result['value'] ) && array_key_exists( 'diagnostics', $result['value'] ) ) {
			return new RepositoryReleaseCandidateList(
				$candidates,
				$result['value']['search_exhausted'],
				$result['value']['diagnostics']
			);
		}

		return new RepositoryReleaseCandidateList( $candidates );
	}

	/**
	 * Inspect one exact release without retaining its temporary archive bytes.
	 *
	 * @throws InvalidArgumentException  When repository identity is missing.
	 * @throws RepositoryReleaseRejected When the release is invalid, changed, incompatible, or cleanup fails.
	 * @throws ProviderRequestFailed     When filesystem, repository identity, credentials, plan limits, or host access fail.
	 * @throws RuntimeException          When the operation guard aborts or inspection evidence is invalid.
	 */
	public function inspect_release(
		string $provider_code,
		RepositoryReleaseSupport $provider,
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $channel
	): RepositoryReleaseInspection {
		$this->last_compatibility_requirements = array();
		if ( ! self::bounded_opaque_value( $provider_release_id, 191 )
			|| ! self::bounded_opaque_value( $tag, 100 ) ) {
			throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
		}
		$this->assert_operation_allowed();
		if ( ! $this->ensure_direct_filesystem() ) {
			$this->filesystem_unsupported();
		}

		$provider_failure                    = null;
		[ $source, , $canonical_update_uri ] = $this->prospective_source( $provider_code, $provider, $package_type, $repository, $channel, $provider_failure );
		if ( ! is_callable( array( $source, 'inspect' ) ) ) {
			throw new RuntimeException( 'The public release source is incompatible.' );
		}
		$result = $this->invoke_release_source(
			static fn (): mixed => $source->inspect( $provider_release_id, $tag ),
			'Release inspection is unavailable.'
		);
		$this->assert_operation_allowed();
		$rejections = is_array( $result ) ? ( $result['rejections'] ?? null ) : null;
		if ( $this->cleanup_failed( $result ) || $this->is_failure_envelope( $result, 'inspect', 'cleanup_failed' ) ) {
			throw RepositoryReleaseRejected::for_reason( 'cleanup_failed' );
		}
		if ( $this->is_read_unavailable( $result, 'inspect' ) ) {
			$this->throw_read_unavailable( $result, $provider_failure );
		}
		if ( ! $this->is_success_envelope( $result, 'release_inspected', 'complete' ) || ! is_array( $result['value'] ) ) {
			if ( $this->is_failure_envelope( $result, 'inspect', 'filesystem_unsupported' ) ) {
				$this->filesystem_unsupported();
			}
			if ( $this->is_failure_envelope( $result, 'inspect', 'repository_identity_changed' ) ) {
				$this->repository_identity_changed();
			}
			if ( $this->is_failure_envelope( $result, 'inspect', 'package_incompatible' ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed internal release rejection; callers render bounded messages.
				throw $this->incompatible_release_rejection( $rejections );
			}
			if ( $this->is_failure_envelope( $result, 'inspect', 'invalid_release' )
				|| $this->is_failure_envelope( $result, 'inspect', 'release_unavailable' )
				|| $this->is_failure_envelope( $result, 'inspect', 'release_changed' ) ) {
				throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
			}
			throw new RuntimeException( 'Could not inspect the selected release.', 502 );
		}

		try {
			$maximum_artifact_bytes = $this->maximum_artifact_bytes();
			$facts                  = $result['value'];
			if ( ! is_string( $facts['release_identity'] ?? null ) || ! hash_equals( $provider_release_id, $facts['release_identity'] )
				|| ! is_string( $facts['tag'] ?? null ) || ! hash_equals( $tag, $facts['tag'] ) ) {
				throw RepositoryReleaseRejected::for_reason( 'release_identity_mismatch' );
			}
			if ( ! is_string( $facts['target_type'] ?? null ) || ! hash_equals( $package_type, $facts['target_type'] )
				|| ! is_string( $facts['channel'] ?? null ) || ! hash_equals( $channel, $facts['channel'] )
				|| ! is_string( $facts['canonical_update_uri'] ?? null ) || ! hash_equals( $canonical_update_uri, $facts['canonical_update_uri'] )
				|| ! is_string( $facts['repository_locator'] ?? null ) || ! hash_equals( $repository->locator, $facts['repository_locator'] )
				|| ( $facts['maximum_artifact_bytes'] ?? null ) !== $maximum_artifact_bytes ) {
				throw new RuntimeException();
			}
			$actual_repository_id = $facts['repository_identity'] ?? null;
			if ( ! is_string( $actual_repository_id ) || ! self::bounded_opaque_value( $actual_repository_id, 191 ) ) {
				throw new RuntimeException();
			}
			$commit_identity = $facts['commit_identity'] ?? null;
			if ( null !== $commit_identity && ( ! is_string( $commit_identity ) || ! self::bounded_opaque_value( $commit_identity, 191 ) ) ) {
				throw new RuntimeException();
			}
			[ $artifact_identity, $artifact_sha256 ]         = $this->artifact_evidence( $facts );
			[ $publication_immutable, $provenance_verified ] = $this->immutability_evidence( $facts );
			$inspection                                      = new RepositoryReleaseInspection(
				$facts['release_identity'],
				$facts['tag'],
				(string) ( $facts['version'] ?? '' ),
				$commit_identity,
				(string) ( $facts['package_root'] ?? '' ),
				(string) ( $facts['main_file'] ?? '' ),
				(string) ( $facts['fingerprint'] ?? '' ),
				$artifact_identity,
				$artifact_sha256,
				$publication_immutable,
				$provenance_verified
			);
			if ( ! hash_equals( (string) $repository->provider_repository_id, $actual_repository_id ) ) {
				$this->repository_identity_changed();
			}

			return $inspection;
		} catch ( ProviderRequestFailed | RepositoryReleaseRejected $failure ) {
			throw $failure;
		} catch ( Throwable ) {
			throw new RuntimeException( 'The provider returned invalid release inspection evidence.', 502 );
		}
	}

	/**
	 * Acquire a previously inspected release matching an exact v2 fingerprint.
	 *
	 * @throws InvalidArgumentException  When repository identity is missing.
	 * @throws RepositoryReleaseRejected When the release is invalid, changed, incompatible, or cleanup fails.
	 * @throws ProviderRequestFailed     When filesystem, repository identity, credentials, plan limits, or host access fail.
	 * @throws RuntimeException          When the operation guard aborts or acquisition evidence is invalid.
	 */
	public function acquire_release(
		string $provider_code,
		RepositoryReleaseSupport $provider,
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $expected_fingerprint,
		string $channel
	): RepositoryReleaseArtifact {
		if ( ! self::bounded_opaque_value( $provider_release_id, 191 )
			|| ! self::bounded_opaque_value( $tag, 100 )
			|| 1 !== preg_match( '/\Av2:[a-f0-9]{64}\z/D', $expected_fingerprint ) ) {
			throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
		}

		return $this->acquire_release_envelope(
			$provider_code,
			$provider,
			$package_type,
			$repository,
			$provider_release_id,
			$tag,
			$channel,
			$expected_fingerprint
		)->artifact;
	}

	/**
	 * Inspect and acquire one release in a single download pass.
	 *
	 * @throws InvalidArgumentException  When repository identity is missing.
	 * @throws RepositoryReleaseRejected When the release is invalid, changed, incompatible, or cleanup fails.
	 * @throws ProviderRequestFailed     When filesystem, repository identity, credentials, plan limits, or host access fail.
	 * @throws RuntimeException          When the operation guard aborts or acquisition evidence is invalid.
	 */
	public function acquire_release_one_shot(
		string $provider_code,
		RepositoryReleaseSupport $provider,
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $channel
	): RepositoryReleaseOneShotAcquisition {
		if ( ! self::bounded_opaque_value( $provider_release_id, 191 )
			|| ! self::bounded_opaque_value( $tag, 100 ) ) {
			throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
		}

		return $this->acquire_release_envelope(
			$provider_code,
			$provider,
			$package_type,
			$repository,
			$provider_release_id,
			$tag,
			$channel,
			null
		);
	}

	/**
	 * Translate one caught provider failure or rejection into Protocol 16's `['ok' => false, ...]` array envelope.
	 *
	 * @internal Exposed for direct closure-bridge contract testing.
	 * @return array{ok: false, code: string, retry_after?: ?int, rejections?: list<array{reason: string, detail: ?string}>, fault?: array<string, mixed>}
	 */
	public static function translate_exception_to_envelope( Throwable $failure, bool $allow_resolve_codes ): array {
		if ( $failure instanceof RepositoryReleaseRejected ) {
			$rejections = array();
			foreach ( $failure->failures() as $item ) {
				$rejections[] = array(
					'reason' => self::reverse_rejection_reason( $item->reason ),
					'detail' => null,
				);
			}
			$primary = $failure->failure->reason;
			if ( 1 === count( $rejections ) && 'cleanup_failed' === $primary ) {
				return array(
					'ok'   => false,
					'code' => 'operation_failed',
				);
			}
			if ( ! $allow_resolve_codes ) {
				return array(
					'ok'         => false,
					'code'       => 'release_unavailable',
					'rejections' => $rejections,
				);
			}
			if ( 1 === count( $rejections ) && 'release_invalid' === $primary ) {
				return array(
					'ok'   => false,
					'code' => 'invalid_release',
				);
			}
			if ( 1 === count( $rejections ) && 'release_unavailable' === $primary ) {
				return array(
					'ok'   => false,
					'code' => 'release_unavailable',
				);
			}

			return array(
				'ok'         => false,
				'code'       => 'package_incompatible',
				'rejections' => $rejections,
			);
		}

		if ( $failure instanceof ProviderRequestFailed ) {
			$reason = $failure->failure->reason;
			$fault  = array( 'reason' => $reason );
			if ( null !== $failure->failure->http_status ) {
				$fault['http_status'] = $failure->failure->http_status;
			}
			if ( null !== $failure->failure->retry_after ) {
				$fault['retry_after'] = min( self::MAX_RETRY_AFTER, $failure->failure->retry_after );
			}
			if ( null !== $failure->failure->reset_at ) {
				$fault['reset_at'] = $failure->failure->reset_at;
			}
			if ( in_array( $reason, array( 'rate_limited', 'rate_limited_secondary' ), true ) ) {
				return array(
					'ok'          => false,
					'code'        => 'rate_limited',
					'retry_after' => null !== $failure->failure->retry_after
						? min( self::MAX_RETRY_AFTER, max( 1, $failure->failure->retry_after ) )
						: null,
					'fault'       => $fault,
				);
			}

			$code = match ( $reason ) {
				'credential_missing',
				'credential_store_unavailable',
				'credential_format_invalid' => 'credential_unavailable',
				'credential_rejected',
				'credential_expired',
				'permission_denied',
				'repository_not_found_or_no_access',
				'repository_not_found',
				'owner_not_found' => 'repository_access_unavailable',
				'repository_identity_changed' => 'repository_identity_changed',
				'plan_feature_unavailable' => 'plan_feature_unavailable',
				'ref_not_found' => 'release_unavailable',
				default => 'operation_failed',
			};

			return array(
				'ok'    => false,
				'code'  => $code,
				'fault' => $fault,
			);
		}

		return array(
			'ok'   => false,
			'code' => 'operation_failed',
		);
	}

	private function acquire_release_envelope(
		string $provider_code,
		RepositoryReleaseSupport $provider,
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $channel,
		?string $expected_fingerprint
	): RepositoryReleaseOneShotAcquisition {
		$this->last_compatibility_requirements = array();
		$this->assert_operation_allowed();
		if ( ! $this->ensure_direct_filesystem() ) {
			$this->filesystem_unsupported();
		}

		$provider_failure                    = null;
		[ $source, , $canonical_update_uri ] = $this->prospective_source( $provider_code, $provider, $package_type, $repository, $channel, $provider_failure );
		if ( ! is_callable( array( $source, 'acquire' ) ) ) {
			throw new RuntimeException( 'The public release source is incompatible.' );
		}
		$result = $this->invoke_release_source(
			static fn (): mixed => $source->acquire( $provider_release_id, $tag, $expected_fingerprint ),
			'Release acquisition is unavailable.'
		);
		$this->assert_operation_for_acquisition( $result );
		$rejections = is_array( $result ) ? ( $result['rejections'] ?? null ) : null;
		if ( $this->cleanup_failed( $result ) || $this->is_failure_envelope( $result, 'acquire', 'cleanup_failed' ) ) {
			throw RepositoryReleaseRejected::for_reason( 'cleanup_failed' );
		}
		if ( $this->is_read_unavailable( $result, 'acquire' ) ) {
			$this->throw_read_unavailable( $result, $provider_failure );
		}
		if ( ! $this->is_success_envelope( $result, 'release_acquired', 'retained' )
			|| ! is_array( $result['value'] ?? null )
			|| 2 !== count( $result['value'] )
			|| array() !== array_diff( array_keys( $result['value'] ), array( 'inspection', 'artifact' ) )
			|| ! is_array( $result['value']['inspection'] ?? null )
			|| ! is_object( $result['value']['artifact'] ?? null ) ) {
			if ( ! $this->discard_rejected_artifact( $result ) ) {
				throw RepositoryReleaseRejected::for_reason( 'cleanup_failed' );
			}
			if ( $this->is_failure_envelope( $result, 'acquire', 'filesystem_unsupported' ) ) {
				$this->filesystem_unsupported();
			}
			if ( $this->is_failure_envelope( $result, 'acquire', 'repository_identity_changed' ) ) {
				$this->repository_identity_changed();
			}
			if ( $this->is_failure_envelope( $result, 'acquire', 'package_incompatible' ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed internal release rejection; callers render bounded messages.
				throw $this->incompatible_release_rejection( $rejections );
			}
			if ( $this->is_failure_envelope( $result, 'acquire', 'release_changed' ) ) {
				throw RepositoryReleaseRejected::for_reason( 'release_changed' );
			}
			if ( $this->is_failure_envelope( $result, 'acquire', 'invalid_release' )
				|| $this->is_failure_envelope( $result, 'acquire', 'release_unavailable' ) ) {
				throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
			}
			throw new RuntimeException( 'Could not acquire the selected release.', 502 );
		}

		return $this->validate_acquisition_evidence(
			$package_type,
			$repository,
			$canonical_update_uri,
			$provider_release_id,
			$tag,
			$channel,
			$expected_fingerprint,
			$result['value']
		);
	}

	/** @param array<array-key, mixed> $value */
	private function validate_acquisition_evidence(
		string $package_type,
		RepositoryReference $repository,
		string $canonical_update_uri,
		string $provider_release_id,
		string $tag,
		string $channel,
		?string $expected_fingerprint,
		array $value
	): RepositoryReleaseOneShotAcquisition {
		try {
			$maximum_artifact_bytes = $this->maximum_artifact_bytes();
			$facts                  = $value['inspection'];
			if ( ! is_array( $facts ) ) {
				throw new RuntimeException();
			}
			if ( ! is_string( $facts['release_identity'] ?? null ) || ! hash_equals( $provider_release_id, $facts['release_identity'] )
				|| ! is_string( $facts['tag'] ?? null ) || ! hash_equals( $tag, $facts['tag'] ) ) {
				throw RepositoryReleaseRejected::for_reason( 'release_identity_mismatch' );
			}
			if ( ! is_string( $facts['target_type'] ?? null ) || ! hash_equals( $package_type, $facts['target_type'] )
				|| ! is_string( $facts['fingerprint'] ?? null )
				|| ( null === $expected_fingerprint
					? 1 !== preg_match( '/\Av2:[a-f0-9]{64}\z/D', $facts['fingerprint'] )
					: ! hash_equals( $expected_fingerprint, $facts['fingerprint'] ) )
				|| ! is_string( $facts['channel'] ?? null ) || ! hash_equals( $channel, $facts['channel'] )
				|| ! is_string( $facts['canonical_update_uri'] ?? null ) || ! hash_equals( $canonical_update_uri, $facts['canonical_update_uri'] )
				|| ! is_string( $facts['repository_locator'] ?? null ) || ! hash_equals( $repository->locator, $facts['repository_locator'] )
				|| ( $facts['maximum_artifact_bytes'] ?? null ) !== $maximum_artifact_bytes ) {
				throw new RuntimeException();
			}
			$actual_repository_id = $facts['repository_identity'] ?? null;
			$commit_identity      = $facts['commit_identity'] ?? null;
			if ( ! is_string( $actual_repository_id ) || ! self::bounded_opaque_value( $actual_repository_id, 191 )
				|| ! is_string( $facts['version'] ?? null )
				|| 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,63}\z/D', $facts['version'] )
				|| ( null !== $commit_identity && ( ! is_string( $commit_identity ) || ! self::bounded_opaque_value( $commit_identity, 191 ) ) )
				|| ! is_string( $facts['package_root'] ?? null )
				|| 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,190}\z/D', $facts['package_root'] )
				|| ! is_string( $facts['main_file'] ?? null )
				|| 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,190}\z/D', $facts['main_file'] )
				|| ! is_int( $facts['artifact_size'] ?? null )
				|| ! is_int( $facts['maximum_artifact_bytes'] ?? null )
				|| $facts['artifact_size'] < 1
				|| $facts['maximum_artifact_bytes'] < $facts['artifact_size']
				|| ! is_string( $facts['artifact_sha256'] ?? null )
				|| 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $facts['artifact_sha256'] )
				|| ! is_object( $value['artifact'] ?? null )
				|| ! method_exists( $value['artifact'], 'inspect' )
				|| ! method_exists( $value['artifact'], 'discard' ) ) {
				throw new RuntimeException();
			}
			[ $artifact_identity, $artifact_sha256 ]         = $this->artifact_evidence( $facts );
			[ $publication_immutable, $provenance_verified ] = $this->immutability_evidence( $facts );
			$inspection                                      = new RepositoryReleaseInspection(
				$facts['release_identity'],
				$facts['tag'],
				$facts['version'],
				$commit_identity,
				$facts['package_root'],
				$facts['main_file'],
				$facts['fingerprint'],
				$artifact_identity,
				$artifact_sha256,
				$publication_immutable,
				$provenance_verified
			);
			if ( ! hash_equals( (string) $repository->provider_repository_id, $actual_repository_id ) ) {
				$this->repository_identity_changed();
			}

			return new RepositoryReleaseOneShotAcquisition(
				$inspection,
				new ManagedReleaseArtifact(
					$value['artifact'],
					$facts['version'],
					$commit_identity ?? $facts['tag'],
					$facts['package_root'],
					$facts['main_file'],
					$facts['artifact_size'],
					$facts['maximum_artifact_bytes'],
					$facts['artifact_sha256']
				)
			);
		} catch ( Throwable $failure ) {
			try {
				$artifact       = $value['artifact'] ?? null;
				$cleanup_failed = ! is_object( $artifact ) || ! is_callable( array( $artifact, 'discard' ) ) || ! $artifact->discard();
			} catch ( Throwable ) {
				$cleanup_failed = true;
			}
			if ( $cleanup_failed ) {
				throw RepositoryReleaseRejected::for_reason( 'cleanup_failed' );
			}
			if ( $failure instanceof ProviderRequestFailed || $failure instanceof RepositoryReleaseRejected ) {
				throw $failure;
			}
			throw new RuntimeException( 'The provider returned invalid release acquisition evidence.', 502 );
		}
	}

	/**
	 * @return array{0: string, 1: string, 2: string} Tuple of runtime provider code, canonical web origin, and canonical Update URI.
	 */
	private function resolve_source_binding( string $provider_code, RepositoryReleaseSupport $provider, RepositoryReference $repository ): array {
		$canonical_update_uri = $provider->expected_update_uri( $repository );
		$web_origin           = BoundedHttpClient::extract_https_origin( $canonical_update_uri );
		if ( null === $web_origin ) {
			throw new RuntimeException( 'The provider expected Update URI is invalid.' );
		}
		$authority = substr( $web_origin, strlen( 'https://' ) );
		if ( str_contains( $authority, ':' ) || ! str_contains( $authority, '.' ) || ! str_starts_with( strtolower( $canonical_update_uri ), $web_origin . '/' ) ) {
			throw new RuntimeException( 'The provider expected Update URI must use a standard HTTPS host.' );
		}

		return array(
			self::runtime_provider_code( $provider_code ),
			$web_origin,
			$canonical_update_uri,
		);
	}

	/**
	 * @return array{0: object, 1: string, 2: string}
	 */
	private function prospective_source(
		string $provider_code,
		RepositoryReleaseSupport $provider,
		string $package_type,
		RepositoryReference $repository,
		string $channel,
		?ProviderFailure &$last_provider_failure,
		?RepositoryReleaseRejected &$last_release_rejection = null
	): array {
		$repository_id = $repository->provider_repository_id;
		if ( null === $repository_id || '' === trim( $repository_id ) ) {
			throw new InvalidArgumentException( 'The release service repository identity is unavailable.' );
		}
		[ $runtime_provider, $web_origin, $canonical_update_uri ] = $this->resolve_source_binding( $provider_code, $provider, $repository );
		[ $list_closure, $resolve_closure ]                       = $this->build_protocol_closures( $provider, $repository, $last_provider_failure, $last_release_rejection );

		$registrar = $this->registrar;
		if ( null !== $this->operation_allowed ) {
			$registrar = $registrar->with_operation_guard( $this->operation_allowed );
		}
		$registrar = $registrar->with_release_source(
			$runtime_provider,
			$web_origin,
			$list_closure,
			$resolve_closure,
			$canonical_update_uri
		);

		$maximum_artifact_bytes = $this->maximum_artifact_bytes();
		$source                 = $registrar->releases(
			$package_type,
			$repository->locator,
			$repository_id,
			$runtime_provider,
			$channel,
			null,
			$maximum_artifact_bytes
		);

		return array( $source, $web_origin, $canonical_update_uri );
	}

	/**
	 * Build the pair of Protocol 16 closures wrapping `RepositoryReleaseSupport` with mandatory
	 * exception-to-envelope translation so provider errors never collapse into `operation_failed`.
	 *
	 * @return array{0: Closure, 1: Closure}
	 */
	private function build_protocol_closures(
		RepositoryReleaseSupport $provider,
		RepositoryReference $repository,
		?ProviderFailure &$last_provider_failure,
		?RepositoryReleaseRejected &$last_release_rejection = null
	): array {
		$list_closure = function ( array $conditional, bool $asset_binding ) use ( $provider, $repository, &$last_provider_failure, &$last_release_rejection ): array {
			$last_provider_failure  = null;
			$last_release_rejection = null;
			if ( ! $this->is_operation_allowed() ) {
				return array(
					'ok'   => false,
					'code' => 'runtime_unavailable',
				);
			}
			try {
				$clean_conditional = array(
					'etag'          => is_string( $conditional['etag'] ?? null ) ? $conditional['etag'] : null,
					'last_modified' => is_string( $conditional['last_modified'] ?? null ) ? $conditional['last_modified'] : null,
				);
				$result            = $provider->list_releases( $repository, $clean_conditional, $asset_binding );
				if ( ! $this->is_operation_allowed() ) {
					return array(
						'ok'   => false,
						'code' => 'runtime_unavailable',
					);
				}

				return array( 'ok' => true ) + $result;
			} catch ( OperationRefused ) {
				return array(
					'ok'   => false,
					'code' => 'runtime_unavailable',
				);
			} catch ( ProviderRequestFailed $failure ) {
				$last_provider_failure = $failure->failure;
				return self::translate_exception_to_envelope( $failure, false );
			} catch ( RepositoryReleaseRejected $failure ) {
				$last_release_rejection = $failure;
				return self::translate_exception_to_envelope( $failure, false );
			} catch ( Throwable $failure ) {
				return self::translate_exception_to_envelope( $failure, false );
			}
		};

		$resolve_closure = function ( string $release_identity, ?string $expected_tag ) use ( $provider, $repository, &$last_provider_failure ): array {
			$last_provider_failure = null;
			if ( ! $this->is_operation_allowed() ) {
				return array(
					'ok'   => false,
					'code' => 'runtime_unavailable',
				);
			}
			try {
				$result = $provider->resolve_release( $repository, $release_identity, $expected_tag );
				if ( ! $this->is_operation_allowed() ) {
					return array(
						'ok'   => false,
						'code' => 'runtime_unavailable',
					);
				}
				// Protocol 16 ReleaseCustodyService accepts only the two host-owned assurance keys.
				if ( is_array( $result['assurance_facts'] ?? null ) ) {
					$result['assurance_facts'] = array_intersect_key(
						$result['assurance_facts'],
						array(
							'publication_immutable' => true,
							'provenance_verified'   => true,
						)
					);
				}

				return array( 'ok' => true ) + $result;
			} catch ( OperationRefused ) {
				return array(
					'ok'   => false,
					'code' => 'runtime_unavailable',
				);
			} catch ( ProviderRequestFailed $failure ) {
				$last_provider_failure = $failure->failure;
				return self::translate_exception_to_envelope( $failure, true );
			} catch ( Throwable $failure ) {
				return self::translate_exception_to_envelope( $failure, true );
			}
		};

		return array( $list_closure, $resolve_closure );
	}

	/** @phpstan-impure */
	private function is_operation_allowed(): bool {
		if ( null === $this->operation_allowed ) {
			return true;
		}
		try {
			return true === ( $this->operation_allowed )();
		} catch ( Throwable ) {
			return false;
		}
	}

	private function assert_operation_allowed(): void {
		if ( ! $this->is_operation_allowed() ) {
			throw new OperationRefused( 'The release operation is unavailable.' );
		}
	}

	private function assert_operation_for_acquisition( mixed $result ): void {
		if ( $this->is_operation_allowed() ) {
			return;
		}
		if ( ! $this->discard_rejected_artifact( $result ) ) {
			throw RepositoryReleaseRejected::for_reason( 'cleanup_failed' );
		}
		throw new OperationRefused( 'The release operation is unavailable.' );
	}

	private function maximum_artifact_bytes(): int {
		$this->assert_operation_allowed();
		$maximum = ( $this->maximum_artifact_bytes )();
		$this->assert_operation_allowed();

		return $maximum;
	}

	/** @param callable(): mixed $call */
	private function invoke_release_source( callable $call, string $unavailable_message ): mixed {
		try {
			return $call();
		} catch ( Throwable $exception ) {
			$this->assert_operation_allowed();
			if ( $exception instanceof ProviderRequestFailed
				|| $exception instanceof InvalidArgumentException
				|| $exception instanceof OperationRefused ) {
				throw $exception;
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal diagnostic copy; callers never render raw exception text.
			throw new RuntimeException( $unavailable_message, 503 );
		}
	}

	private function handle_listing_failure( mixed $result, ?ProviderFailure $provider_failure, ?RepositoryReleaseRejected $release_rejection = null ): void {
		if ( ! is_array( $result ) ) {
			return;
		}
		$code = $result['code'] ?? null;
		if ( ! is_string( $code ) || ! $this->is_failure_envelope( $result, 'list', $code ) ) {
			return;
		}
		if ( 'filesystem_unsupported' === $code ) {
			$this->filesystem_unsupported();
		}
		if ( 'repository_identity_changed' === $code ) {
			$this->repository_identity_changed();
		}
		if ( null !== $release_rejection && ( 'release_unavailable' === $code || 'operation_failed' === $code ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed internal release rejection; callers render bounded messages.
			throw $release_rejection;
		}
		if ( $this->is_read_unavailable( $result, 'list' ) || $this->is_failure_envelope( $result, 'list', 'release_unavailable' ) ) {
			$this->throw_read_unavailable( $result, $provider_failure );
		}

		throw new RuntimeException( 'Release candidate listing failed.', 502 );
	}

	private function throw_read_unavailable( mixed $result, ?ProviderFailure $provider_failure ): never {
		$code = is_array( $result ) && is_string( $result['code'] ?? null ) ? $result['code'] : '';
		if ( null !== $provider_failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed internal provider failure; never rendered as HTML.
			throw new ProviderRequestFailed( $provider_failure );
		}
		$fault = is_array( $result ) && is_array( $result['fault'] ?? null ) ? $result['fault'] : null;
		if ( null !== $fault && is_string( $fault['reason'] ?? null ) && in_array( $fault['reason'], ProviderFailure::REASONS, true ) ) {
			$http_status = is_int( $fault['http_status'] ?? null ) && 100 <= $fault['http_status'] && 599 >= $fault['http_status'] ? $fault['http_status'] : null;
			$retry_after = is_int( $fault['retry_after'] ?? null ) && 1 <= $fault['retry_after'] ? min( self::MAX_RETRY_AFTER, $fault['retry_after'] ) : null;
			$reset_at    = is_int( $fault['reset_at'] ?? null ) && 1 <= $fault['reset_at'] ? $fault['reset_at'] : null;
			$failure     = new ProviderFailure(
				$fault['reason'],
				$http_status,
				$retry_after,
				$reset_at,
				source_code: '' !== $code ? 'release_updater.' . $code : null
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed internal provider failure; never rendered as HTML.
			throw new ProviderRequestFailed( $failure );
		}
		if ( 'plan_feature_unavailable' === $code ) {
			$failure = new ProviderFailure( 'plan_feature_unavailable', 402, source_code: 'release_updater.plan_feature_unavailable' );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed internal provider failure; never rendered as HTML.
			throw new ProviderRequestFailed( $failure );
		}
		if ( 'rate_limited' === $code && is_array( $result ) ) {
			$retry_after = is_int( $result['retry_after'] ?? null ) ? min( self::MAX_RETRY_AFTER, $result['retry_after'] ) : null;
			$failure     = new ProviderFailure( 'rate_limited', retry_after: $retry_after, source_code: 'release_updater.rate_limited' );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed internal provider failure; never rendered as HTML.
			throw new ProviderRequestFailed( $failure );
		}
		if ( 'credential_unavailable' === $code ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed internal provider failure; never rendered as HTML.
			throw new ProviderRequestFailed( new ProviderFailure( 'credential_missing' ) );
		}
		if ( 'repository_access_unavailable' === $code ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed internal provider failure; never rendered as HTML.
			throw new ProviderRequestFailed( new ProviderFailure( 'repository_not_found_or_no_access' ) );
		}
		if ( 'release_unavailable' === $code ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed internal provider failure; never rendered as HTML.
			throw new ProviderRequestFailed( new ProviderFailure( 'ref_not_found' ) );
		}
		if ( 'operation_failed' === $code ) {
			throw new RuntimeException( 'The release operation failed.' );
		}

		$failure = new ProviderFailure( 'transport_other', source_code: '' !== $code ? 'release_updater.' . $code : null );
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed internal provider failure; never rendered as HTML.
		throw new ProviderRequestFailed( $failure );
	}

	private function is_read_unavailable( mixed $result, string $operation ): bool {
		return $this->is_failure_envelope( $result, $operation, 'credential_unavailable' )
			|| $this->is_failure_envelope( $result, $operation, 'repository_access_unavailable' )
			|| $this->is_failure_envelope( $result, $operation, 'rate_limited' )
			|| $this->is_failure_envelope( $result, $operation, 'plan_feature_unavailable' )
			|| $this->is_failure_envelope( $result, $operation, 'operation_failed' )
			|| $this->is_failure_envelope( $result, $operation, 'unsupported_provider' )
			|| $this->is_failure_envelope( $result, $operation, 'runtime_not_ready' )
			|| $this->is_failure_envelope( $result, $operation, 'runtime_unavailable' );
	}

	/** @internal Validated required PHP/WP versions from the latest release rejection.
	 * @return array{requires_php?: string, requires_wordpress?: string} */
	public function last_compatibility_requirements(): array {
		return $this->last_compatibility_requirements;
	}

	/** @internal Strict numeric PHP/WordPress version allow-list (rejects prose suffixes and tags). */
	public static function valid_compatibility_version( mixed $value ): string {
		$trimmed = is_string( $value ) ? trim( $value ) : '';
		return '' !== $trimmed && strlen( $trimmed ) <= 24 && 1 === preg_match( '/\A\d+(?:\.\d+){1,3}(?:-(?:alpha|beta|rc)\d*(?:\.\d+)*)?\z/iD', $trimmed ) ? $trimmed : '';
	}

	/** @internal Encode validated required PHP/WP versions into a bounded preflight detail token. */
	public static function encode_compatibility_requirements( string $requires_php, string $requires_wordpress ): string {
		$php = self::valid_compatibility_version( $requires_php );
		$wp  = self::valid_compatibility_version( $requires_wordpress );
		return implode( ',', array_filter( array( '' !== $php ? 'php:' . $php : '', '' !== $wp ? 'wp:' . $wp : '' ) ) );
	}

	/** @internal Decode validated `php:<ver>` / `wp:<ver>` tokens from a bounded detail string.
	 * @return array{requires_php: string, requires_wordpress: string} */
	public static function decode_compatibility_requirements( string $detail ): array {
		$php = '';
		$wp  = '';
		foreach ( '' === $detail ? array() : explode( ',', $detail ) as $segment ) {
			if ( str_starts_with( $segment, 'php:' ) && '' === $php ) {
				$php = self::valid_compatibility_version( substr( $segment, 4 ) );
			} elseif ( str_starts_with( $segment, 'wp:' ) && '' === $wp ) {
				$wp = self::valid_compatibility_version( substr( $segment, 3 ) );
			}
		}
		return array(
			'requires_php'       => $php,
			'requires_wordpress' => $wp,
		);
	}

	private function incompatible_release_rejection( mixed $rejections ): RepositoryReleaseRejected {
		$failures     = array();
		$requirements = array();
		if ( is_array( $rejections ) && array_is_list( $rejections ) ) {
			foreach ( $rejections as $entry ) {
				if ( ! is_array( $entry ) || 2 !== count( $entry ) || ! is_string( $entry['reason'] ?? null )
					|| 1 !== preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/D', $entry['reason'] )
					|| ! array_key_exists( 'detail', $entry )
					|| ( null !== $entry['detail'] && ( ! is_string( $entry['detail'] ) || 1 !== preg_match( '/\A[\x20-\x7E]{1,120}\z/D', $entry['detail'] ) ) ) ) {
					continue;
				}
				$version = self::valid_compatibility_version( $entry['detail'] );
				if ( '' !== $version && 'header_requires_php_unmet' === $entry['reason'] ) {
					$requirements['requires_php'] = $version;
				} elseif ( '' !== $version && 'header_requires_wp_unmet' === $entry['reason'] ) {
					$requirements['requires_wordpress'] = $version;
				}
				$failures[] = new ProviderFailure(
					self::map_rejection_reason( $entry['reason'] ),
					source_code: 'release_updater.' . $entry['reason']
				);
			}
		}
		$this->last_compatibility_requirements = $requirements;

		return array() === $failures
			? RepositoryReleaseRejected::for_reason( 'release_incompatible' )
			: RepositoryReleaseRejected::from_failures( $failures );
	}

	private static function map_rejection_reason( string $reason ): string {
		return match ( $reason ) {
			'release_draft', 'asset_metadata_invalid' => 'release_invalid',
			'tag_not_version' => 'release_version_invalid',
			'tag_mismatch' => 'release_changed',
			'prerelease_not_allowed' => 'release_incompatible',
			'no_package_zip', 'asset_not_uploaded' => 'package_asset_missing',
			'multiple_package_zips' => 'package_asset_ambiguous',
			'digest_missing' => 'digest_missing',
			'download_digest_mismatch' => 'download_digest_mismatch',
			'asset_too_large', 'archive_size_limit' => 'package_archive_too_large',
			'download_size_mismatch' => 'package_archive_size_invalid',
			'archive_unreadable', 'archive_encrypted' => 'package_archive_unreadable',
			'archive_entry_limit' => 'package_archive_entry_limit',
			'archive_path_unsafe' => 'package_archive_path_unsafe',
			'archive_path_duplicate' => 'package_archive_path_duplicate',
			'archive_root_mismatch', 'archive_root_not_single' => 'package_archive_root_invalid',
			'no_package_header', 'header_name_missing', 'header_version_missing' => 'package_header_missing',
			'package_type_mismatch' => 'package_type_mismatch',
			'header_plugin_ambiguous', 'header_duplicate' => 'package_header_ambiguous',
			'header_invalid' => 'package_header_invalid',
			'header_update_uri_missing' => 'package_update_uri_missing',
			'header_update_uri_mismatch' => 'package_update_uri_invalid',
			'header_version_mismatch' => 'release_version_mismatch',
			'header_requires_php_unmet' => 'archive_php_requirement_incompatible',
			'header_requires_wp_unmet' => 'archive_wordpress_requirement_incompatible',
			'package_compatibility_invalid' => 'package_compatibility_invalid',
			'package_identity_mismatch' => 'package_identity_mismatch',
			'release_identity_mismatch' => 'release_identity_mismatch',
			default => 'release_incompatible',
		};
	}

	private static function reverse_rejection_reason( string $core_reason ): string {
		return match ( $core_reason ) {
			'package_asset_missing' => 'no_package_zip',
			'package_asset_ambiguous' => 'multiple_package_zips',
			'package_archive_too_large' => 'asset_too_large',
			'package_archive_size_invalid' => 'download_size_mismatch',
			'package_archive_unreadable' => 'archive_unreadable',
			'package_archive_entry_limit' => 'archive_entry_limit',
			'package_archive_path_unsafe' => 'archive_path_unsafe',
			'package_archive_path_duplicate' => 'archive_path_duplicate',
			'package_archive_root_invalid' => 'archive_root_mismatch',
			'package_header_missing' => 'no_package_header',
			'package_type_mismatch' => 'package_type_mismatch',
			'package_header_ambiguous' => 'header_plugin_ambiguous',
			'package_header_invalid' => 'header_invalid',
			'package_update_uri_missing' => 'header_update_uri_missing',
			'package_update_uri_invalid' => 'header_update_uri_mismatch',
			'release_version_mismatch' => 'header_version_mismatch',
			'package_compatibility_invalid' => 'package_compatibility_invalid',
			'package_identity_mismatch' => 'package_identity_mismatch',
			'release_identity_mismatch' => 'release_identity_mismatch',
			'archive_php_requirement_incompatible' => 'header_requires_php_unmet',
			'archive_wordpress_requirement_incompatible' => 'header_requires_wp_unmet',
			'digest_missing' => 'digest_missing',
			'download_digest_mismatch' => 'download_digest_mismatch',
			'release_version_invalid' => 'tag_not_version',
			'release_changed' => 'tag_mismatch',
			'release_invalid' => 'asset_metadata_invalid',
			default => 'release_incompatible',
		};
	}

	/**
	 * @param array<array-key, mixed> $facts
	 * @return array{0: string, 1: string}
	 */
	private function artifact_evidence( array $facts ): array {
		$identity = $facts['artifact_identity'] ?? '';
		$sha256   = $facts['artifact_sha256'] ?? '';
		if ( ! is_string( $identity ) || ! is_string( $sha256 )
			|| ( '' !== $sha256 && 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $sha256 ) ) ) {
			throw new RuntimeException( 'The provider returned invalid release artifact evidence.', 502 );
		}

		return array( $identity, $sha256 );
	}

	/**
	 * @param array<array-key, mixed> $facts
	 * @return array{0: ?bool, 1: ?bool}
	 */
	private function immutability_evidence( array $facts ): array {
		if ( ! array_key_exists( 'assurance_facts', $facts ) ) {
			return array( null, null );
		}
		$assurance = $facts['assurance_facts'];
		if ( ! is_array( $assurance )
			|| ( array_key_exists( 'publication_immutable', $assurance ) && ! is_bool( $assurance['publication_immutable'] ) )
			|| ( array_key_exists( 'provenance_verified', $assurance ) && ! is_bool( $assurance['provenance_verified'] ) ) ) {
			throw new RuntimeException( 'The provider returned invalid release assurance evidence.', 502 );
		}

		return array(
			$assurance['publication_immutable'] ?? null,
			$assurance['provenance_verified'] ?? null,
		);
	}

	private function has_envelope_shape( mixed $result ): bool {
		return is_array( $result )
			&& count( self::ENVELOPE_KEYS ) === count( $result )
			&& array() === array_diff_key( $result, self::ENVELOPE_KEYS )
			&& ( null === $result['rejections'] || is_array( $result['rejections'] ) )
			&& ( null === $result['fault'] || is_array( $result['fault'] ) );
	}

	private function is_success_envelope( mixed $result, string $code, string $cleanup_status ): bool {
		return $this->has_envelope_shape( $result )
			&& true === $result['ok']
			&& $code === $result['code']
			&& null === $result['retry_after']
			&& $cleanup_status === $result['cleanup_status']
			&& null === $result['rejections']
			&& null === $result['fault'];
	}

	private function cleanup_failed( mixed $result ): bool {
		if ( ! $this->has_envelope_shape( $result )
			|| false !== $result['ok']
			|| ! is_string( $result['code'] ) || 1 !== preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/D', $result['code'] )
			|| null !== $result['value']
			|| 'failed' !== $result['cleanup_status'] ) {
			return false;
		}

		return 'rate_limited' === $result['code']
			? ( null === $result['retry_after'] || ( is_int( $result['retry_after'] ) && 1 <= $result['retry_after'] ) )
			: null === $result['retry_after'];
	}

	private function is_failure_envelope( mixed $result, string $operation, string $code ): bool {
		if ( ! $this->has_envelope_shape( $result )
			|| false !== $result['ok'] || $code !== $result['code'] || null !== $result['value']
			|| ! in_array( $result['cleanup_status'], array( 'not_applicable', 'complete', 'failed' ), true )
			|| ( 'list' === $operation && 'not_applicable' !== $result['cleanup_status'] )
			|| 'failed' === $result['cleanup_status'] ) {
			return false;
		}

		return 'rate_limited' === $code
			? ( null === $result['retry_after'] || ( is_int( $result['retry_after'] ) && 1 <= $result['retry_after'] ) )
			: null === $result['retry_after'];
	}

	private function discard_rejected_artifact( mixed $result ): bool {
		$artifact = is_array( $result ) && is_array( $result['value'] ?? null ) ? ( $result['value']['artifact'] ?? null ) : null;
		if ( ! is_object( $artifact ) || ! method_exists( $artifact, 'discard' ) ) {
			return true;
		}
		try {
			return true === $artifact->discard();
		} catch ( Throwable ) {
			return false;
		}
	}

	private function ensure_direct_filesystem(): bool {
		if ( ! function_exists( 'get_filesystem_method' ) || ! function_exists( 'WP_Filesystem' ) ) {
			if ( ! defined( 'ABSPATH' ) ) {
				return false;
			}
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		global $wp_filesystem;
		if ( defined( 'FS_METHOD' ) && 'direct' !== constant( 'FS_METHOD' ) ) {
			return false;
		}
		if ( $wp_filesystem instanceof \WP_Filesystem_Direct ) {
			return true;
		}
		if ( is_object( $wp_filesystem ) || 'direct' !== get_filesystem_method() ) {
			return false;
		}

		return WP_Filesystem() && ( $GLOBALS['wp_filesystem'] ?? null ) instanceof \WP_Filesystem_Direct;
	}

	private function filesystem_unsupported(): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed internal provider failure; never rendered as HTML.
		throw new ProviderRequestFailed( new ProviderFailure( 'site_filesystem_unsupported' ) );
	}

	private function repository_identity_changed(): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Typed internal provider failure; never rendered as HTML.
		throw new ProviderRequestFailed( new ProviderFailure( 'repository_identity_changed' ) );
	}

	private static function bounded_opaque_value( string $value, int $maximum_bytes ): bool {
		return '' !== $value
			&& strlen( $value ) <= $maximum_bytes
			&& 1 !== preg_match( '/[\x00-\x1F\x7F]/', $value );
	}
}
