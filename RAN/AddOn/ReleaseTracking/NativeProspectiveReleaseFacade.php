<?php

declare(strict_types=1);

namespace RAN\AddOn\ReleaseTracking;

use InvalidArgumentException;
use RAN\Admin\CredentialAuthority;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\ReleaseArtifactCleanupFailure;
use RAN\Deployment\ReleaseArtifactCustodian;
use RAN\Deployment\PackageInstalledAction;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\PackageSourceGate;
use RAN\Logging\BoosterLogger;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseAcquirer;
use RAN\RepositoryProvider\RepositoryReleaseAcquisitionRejected;
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseInspectionRejected;
use RAN\RepositoryProvider\RepositoryReleaseInspector;
use RAN\RepositoryProvider\RepositoryReleaseMetadata;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquirer;
use RAN\Runtime\RuntimeSupport;
use RAN\Runtime\UnsupportedRuntimeException;
use RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Theme;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\UpdaterSupport\V1\PackageDirectory;
use Throwable;

/**
 * Core-owned prospective release validation, installation and adoption.
 *
 * @phpstan-import-type DecodedRepositoryRequest from PackageRepositoryRequestResolver
 */
final class NativeProspectiveReleaseFacade implements ProspectiveReleaseFacade {
	/**
	 * Closed set of prospective inspection rejection reasons surfaced to the Install UI.
	 *
	 * @internal
	 * @var list<string>
	 */
	public const INSPECTION_REJECTION_REASONS = array(
		'digest_missing',
		'package_asset_missing',
		'package_asset_ambiguous',
		'package_header_missing',
		'package_header_invalid',
		'package_header_ambiguous',
		'release_version_mismatch',
		'package_identity_mismatch',
		'release_identity_mismatch',
		'package_type_mismatch',
	);

	/**
	 * Closed set of verification rejection reasons surfaced by one-shot prospective install.
	 *
	 * @internal
	 * @var list<string>
	 */
	public const ONE_SHOT_REJECTION_REASONS = array(
		'digest_missing',
		'download_digest_mismatch',
		'package_asset_missing',
		'package_asset_ambiguous',
		'package_archive_too_large',
		'package_archive_size_invalid',
		'package_archive_unreadable',
		'package_archive_entry_limit',
		'package_archive_path_unsafe',
		'package_archive_path_duplicate',
		'package_archive_root_invalid',
		'package_header_missing',
		'package_header_invalid',
		'package_header_ambiguous',
		'package_update_uri_missing',
		'package_update_uri_invalid',
		'package_compatibility_invalid',
		'release_version_invalid',
		'release_version_mismatch',
		'package_identity_mismatch',
		'release_identity_mismatch',
		'package_type_mismatch',
	);

	private readonly ProspectiveReleaseCandidateReader $candidate_reader;
	private RepositorySourceGuard $source_guard;

	/** @var \Closure(string): bool */
	private \Closure $can_manage;

	/** @var \Closure(string, string): bool */
	private \Closure $verify_nonce;

	/** @var \Closure(): int */
	private \Closure $current_user_id;

	/** @var \Closure(string, string): bool */
	private \Closure $unresolved_attempt;

	/** @var \Closure(string, string): bool */
	private \Closure $destination_exists;

	/**
	 * @param callable(string): bool|null         $can_manage
	 * @param callable(string, string): bool|null $verify_nonce
	 * @param callable(): int|null                $current_user_id
	 * @param callable(string, string): bool|null $unresolved_attempt Whether unresolved Branch work blocks this type and identifier; none refuses.
	 * @param callable(string, string): bool|null $destination_exists Whether anything occupies this type's install folder.
	 */
	public function __construct(
		private PackageRepositoryRequestResolver $repositories,
		private WordPressCorePackageExecutor $executor,
		private PluginRepository $plugins,
		private ThemeRepository $themes,
		private WordPressUpdaterLock $updater_lock,
		private ProviderRegistry $providers,
		?callable $can_manage = null,
		?callable $verify_nonce = null,
		?callable $current_user_id = null,
		?RepositorySourceGuard $source_guard = null,
		?callable $unresolved_attempt = null,
		?callable $destination_exists = null
	) {
		$this->candidate_reader = new ProspectiveReleaseCandidateReader( $repositories, $providers );

		$this->source_guard = $source_guard ?? new RepositorySourceGuard();

		$this->can_manage = null === $can_manage
			? static fn ( string $type ): bool => current_user_can( 'manage_options' )
				&& current_user_can( 'plugin' === $type ? 'install_plugins' : 'install_themes' )

			: \Closure::fromCallable( $can_manage );

		$this->verify_nonce = null === $verify_nonce
			? static fn ( string $nonce, string $action ): bool => false !== wp_verify_nonce( $nonce, $action )

			: \Closure::fromCallable( $verify_nonce );

		$this->current_user_id = null === $current_user_id
			? static fn (): int => get_current_user_id()

			: \Closure::fromCallable( $current_user_id );

		$this->unresolved_attempt = null === $unresolved_attempt ? static fn (): bool => true : \Closure::fromCallable( $unresolved_attempt );
		$this->destination_exists = null === $destination_exists
			? static fn ( string $type, string $folder ): bool => PackageMutationGuard::install_destination_exists( $type, $folder )
			: \Closure::fromCallable( $destination_exists );
	}


	public function nonce_action( string $operation, string $type, ?string $expected_identifier = null, DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL ): string {
		if ( ! in_array( $operation, array( 'list_candidates', 'inspect', 'install', 'install_one_shot' ), true )
			|| ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			throw new InvalidArgumentException( 'The prospective release nonce scope is invalid.' );
		}

		$this->assert_install_intent( $type, $expected_identifier );
		$is_install = in_array( $operation, array( 'install', 'install_one_shot' ), true );
		if ( ! $is_install && ( null !== $expected_identifier || DeploymentPolicy::MANUAL !== $initial_policy ) ) {
			throw new InvalidArgumentException( 'The prospective review scope is invalid.' );
		}
		return 'ran-booster-prospective-release-' . $operation . '-' . $type . ( $is_install ? '-' . hash( 'sha256', (string) wp_json_encode( array( $expected_identifier, $initial_policy->value ) ) ) : '' );
	}


	public function supported_provider_codes( string $type ): array {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return array();
		}

		$supported = array();
		foreach ( $this->providers->ordered_metadata() as $metadata ) {
			$provider = $metadata->code->value;
			if ( ! $this->candidate_reader->supports_provider_code( $provider ) ) {
				continue;
			}

			$supported[] = $provider;
		}

		return $supported;
	}


	public function list_candidates(
		string $type,
		array $repository_request,
		string $channel,
		string $nonce
	): ProspectiveReleaseResult {
		$refusal = $this->admit( 'list_candidates', $type, $channel, PackageRepositoryRequestResolver::chooses_credential( $repository_request, null ), $nonce );
		if ( null !== $refusal ) {
			return $refusal;
		}
		try {
			return $this->candidate_reader->read( $type, $repository_request, $channel );
		} catch ( Throwable ) {
			return ProspectiveReleaseResult::failure( 'unable_to_check' );
		}
	}

	/**
	 * Internal typed candidate read for Core callers without browser CSRF nonces or form arrays.
	 *
	 * @internal
	 * @param 'stable'|'prerelease' $channel
	 */
	public function list_candidates_for_repository(
		string $type,
		string $provider,
		string $repository,
		string $channel,
		?string $credential_id = null,
		?string $expected_repository_id = null,
		bool $public_picker = false
	): ProspectiveReleaseResult {
		$refusal = $this->admit( 'list_candidates', $type, $channel, self::uses_credential( $credential_id ) );
		if ( null !== $refusal ) {
			return $refusal;
		}
		try {
			return $this->candidate_reader->read_repository( $type, $provider, $repository, $channel, $credential_id, $expected_repository_id, $public_picker );
		} catch ( Throwable ) {
			return ProspectiveReleaseResult::failure( 'unable_to_check' );
		}
	}

	public function inspect(
		string $type,
		array $repository_request,
		string $release_id,
		string $tag,
		string $channel,
		string $nonce
	): ProspectiveReleaseResult {
		$refusal = $this->admit( 'inspect', $type, $channel, PackageRepositoryRequestResolver::chooses_credential( $repository_request, null ), $nonce, $release_id, $tag );
		if ( null !== $refusal ) {
			return $refusal;
		}
		$provider     = $repository_request['provider'] ?? null;
		$capabilities = is_string( $provider ) ? $this->release_inspection_capabilities( $provider ) : null;
		if ( ! is_string( $provider ) || null === $capabilities ) {
			return ProspectiveReleaseResult::failure( 'unsupported_provider' );
		}
		try {
			$decoded = PackageRepositoryRequestResolver::decode_request( $repository_request );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_provider_failure(
				'release inspection failed',
				$failure,
				array(
					'operation' => 'inspect_release',
					'provider'  => $provider,
				)
			);
			return ProspectiveReleaseResult::failure( 'unable_to_check' );
		}

		return $this->run_inspect( $capabilities, $type, $decoded, $release_id, $tag, $channel, true );
	}

	/**
	 * Internal typed release inspection for Core callers without browser CSRF nonces or form arrays.
	 *
	 * @internal
	 * @param 'stable'|'prerelease' $channel
	 */
	public function inspect_for_repository(
		string $type,
		string $provider,
		string $repository,
		string $release_id,
		string $tag,
		string $channel,
		?string $credential_id = null,
		?string $expected_repository_id = null,
		bool $public_picker = false
	): ProspectiveReleaseResult {
		$refusal = $this->admit( 'inspect', $type, $channel, self::uses_credential( $credential_id ), null, $release_id, $tag );
		if ( null !== $refusal ) {
			return $refusal;
		}
		$capabilities = $this->release_inspection_capabilities( $provider );
		if ( null === $capabilities ) {
			return ProspectiveReleaseResult::failure( 'unsupported_provider' );
		}

		return $this->run_inspect( $capabilities, $type, self::target( $provider, $repository, $credential_id, $expected_repository_id, $public_picker ), $release_id, $tag, $channel );
	}

	/**
	 * @param array{inspector: RepositoryReleaseInspector, metadata: RepositoryReleaseMetadata} $capabilities
	 * @param DecodedRepositoryRequest                                                          $target
	 * @param 'stable'|'prerelease'                                                             $channel
	 * @param bool                                                                              $name_other_type Whether a missing header is checked against the other package type, for the Install form.
	 */
	private function run_inspect( array $capabilities, string $type, array $target, string $release_id, string $tag, string $channel, bool $name_other_type = false ): ProspectiveReleaseResult {
		try {
			$reference  = RepositoryReference::from_descriptor(
				$this->repositories->resolve_repository(
					$target['provider'],
					$target['repository'],
					$target['credential_id'],
					$target['expected_repository_id'],
					DeploymentPolicy::MANUAL,
					$target['public_picker']
				)
			);
			$inspection = $capabilities['inspector']->inspect_release(
				$type,
				$reference,
				$release_id,
				$tag,
				$channel
			);

			if ( $release_id !== $inspection->provider_release_id
				|| ! hash_equals( $tag, $inspection->tag ) ) {
				throw RepositoryReleaseInspectionRejected::invalid_release();
			}
			if ( ! $this->valid_package_identity( $type, $inspection->package_root, $inspection->main_file ) ) {
				throw RepositoryReleaseInspectionRejected::incompatible( 'package_identity_mismatch' );
			}

			$details_url = $capabilities['metadata']->release_details_url( $reference, $inspection->tag );
			return ProspectiveReleaseResult::success(
				'release_ready',
				array(
					'release_id'   => $release_id,
					'tag'          => $inspection->tag,
					'version'      => $inspection->version,
					'commit'       => $inspection->provider_commit_id,
					'details_url'  => $details_url,
					'package_root' => $inspection->package_root,
					'main_file'    => $inspection->main_file,
					'fingerprint'  => $inspection->fingerprint,
					'channel'      => $channel,
				)
			);
		} catch ( RepositoryReleaseInspectionRejected $rejection ) {
			$detail = RepositoryReleaseInspectionRejected::INCOMPATIBLE === $rejection->reason
				&& is_string( $rejection->detail )
				&& in_array( $rejection->detail, self::INSPECTION_REJECTION_REASONS, true )
					? $rejection->detail
					: null;
			if ( $name_other_type && 'package_header_missing' === $detail
				&& $this->holds_other_type( $capabilities['inspector'], $type, $reference, $release_id, $tag, $channel ) ) {
				$detail = 'package_type_mismatch';
				BoosterLogger::log(
					'release inspection found the other package type',
					array(
						'operation'    => 'inspect_release',
						'outcome_code' => $detail,
						'provider'     => $target['provider'],
					)
				);
			}
			return ProspectiveReleaseResult::failure(
				match ( $rejection->reason ) {
					RepositoryReleaseInspectionRejected::NO_RELEASES => 'no_releases',
					RepositoryReleaseInspectionRejected::INVALID_RELEASE,
					RepositoryReleaseInspectionRejected::INCOMPATIBLE => 'release_invalid',
					default => 'unable_to_check',
				},
				null === $detail ? array() : array( 'rejection_reason' => $detail )
			);
		} catch ( Throwable $failure ) {
			BoosterLogger::log_provider_failure(
				'release inspection failed',
				$failure,
				array(
					'operation' => 'inspect_release',
					'provider'  => $target['provider'],
				)
			);
			return ProspectiveReleaseResult::failure( 'unable_to_check' );
		}
	}

	/**
	 * Whether the provider's inspection of the same release as the other package type finds that type's header (#1534).
	 *
	 * Runs only after a missing-header rejection, so the provider's own validator stays the one definition of each type.
	 * A rejection that names a later header check (Update URI, version, compatibility) still means the header was found.
	 */
	private function holds_other_type( RepositoryReleaseInspector $inspector, string $type, RepositoryReference $reference, string $release_id, string $tag, string $channel ): bool {
		try {
			$inspection = $inspector->inspect_release( 'theme' === $type ? 'plugin' : 'theme', $reference, $release_id, $tag, $channel );
		} catch ( RepositoryReleaseInspectionRejected $rejection ) {
			return RepositoryReleaseInspectionRejected::INCOMPATIBLE === $rejection->reason
				&& in_array( $rejection->detail, array( 'package_update_uri_missing', 'package_update_uri_invalid', 'release_version_mismatch', 'package_compatibility_invalid', 'package_header_ambiguous' ), true );
		} catch ( Throwable ) {
			return false;
		}

		return $release_id === $inspection->provider_release_id && hash_equals( $tag, $inspection->tag );
	}

	/**
	 * @param array<string, mixed>  $repository_request
	 * @param 'stable'|'prerelease' $channel
	 */
	public function install(
		string $type,
		array $repository_request,
		string $release_id,
		string $tag,
		string $expected_fingerprint,
		string $channel,
		string $nonce,
		?string $expected_identifier = null,
		DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL
	): ProspectiveReleaseResult {
		$refusal = $this->admit( 'install', $type, $channel, PackageRepositoryRequestResolver::chooses_credential( $repository_request, null ), $nonce, $release_id, $tag, $expected_fingerprint, $expected_identifier, $initial_policy );
		if ( null !== $refusal ) {
			return $refusal;
		}
		$acquirer = $this->admit_install_provider( $repository_request['provider'] ?? null );
		if ( $acquirer instanceof ProspectiveReleaseResult ) {
			return $acquirer;
		}
		try {
			$decoded = PackageRepositoryRequestResolver::decode_request( $repository_request );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception( 'prospective release install failed', $failure, array( 'step' => 'prospective_release_admission' ) );
			return ProspectiveReleaseResult::failure( 'install_failed' );
		}

		return $this->run_install( $acquirer, $type, $decoded, $release_id, $tag, $expected_fingerprint, $channel, $expected_identifier, $initial_policy );
	}

	/**
	 * Internal typed release installation for Core callers without browser CSRF nonces or form arrays.
	 *
	 * @internal
	 * @param 'stable'|'prerelease' $channel
	 */
	public function install_for_repository(
		string $type,
		string $provider,
		string $repository,
		string $release_id,
		string $tag,
		string $expected_fingerprint,
		string $channel,
		?string $credential_id = null,
		?string $expected_repository_id = null,
		?string $expected_identifier = null,
		DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL,
		bool $public_picker = false
	): ProspectiveReleaseResult {
		$refusal = $this->admit( 'install', $type, $channel, self::uses_credential( $credential_id ), null, $release_id, $tag, $expected_fingerprint, $expected_identifier, $initial_policy );
		if ( null !== $refusal ) {
			return $refusal;
		}
		$acquirer = $this->admit_install_provider( $provider );
		if ( $acquirer instanceof ProspectiveReleaseResult ) {
			return $acquirer;
		}

		return $this->run_install( $acquirer, $type, self::target( $provider, $repository, $credential_id, $expected_repository_id, $public_picker ), $release_id, $tag, $expected_fingerprint, $channel, $expected_identifier, $initial_policy );
	}

	/**
	 * Acquire, verify and install one exact release in a single request without prior inspection.
	 *
	 * @param array<string, mixed>  $repository_request
	 * @param 'stable'|'prerelease' $channel
	 */
	public function install_one_shot(
		string $type,
		array $repository_request,
		string $release_id,
		string $tag,
		string $channel,
		string $nonce,
		?string $expected_identifier = null,
		DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL
	): ProspectiveReleaseResult {
		$refusal = $this->admit( 'install_one_shot', $type, $channel, PackageRepositoryRequestResolver::chooses_credential( $repository_request, null ), $nonce, $release_id, $tag, null, $expected_identifier, $initial_policy );
		if ( null !== $refusal ) {
			return $refusal;
		}
		$acquirer = $this->admit_one_shot_install_provider( $repository_request['provider'] ?? null );
		if ( $acquirer instanceof ProspectiveReleaseResult ) {
			return $acquirer;
		}
		try {
			$decoded = PackageRepositoryRequestResolver::decode_request( $repository_request );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception( 'prospective release install failed', $failure, array( 'step' => 'prospective_release_admission' ) );
			return ProspectiveReleaseResult::failure( 'install_failed' );
		}

		return $this->run_install_one_shot( $acquirer, $type, $decoded, $release_id, $tag, $channel, $expected_identifier, $initial_policy, true );
	}

	/**
	 * Internal typed one-shot release installation for Core callers without browser CSRF nonces or form arrays.
	 *
	 * @internal
	 * @param 'stable'|'prerelease' $channel
	 */
	public function install_one_shot_for_repository(
		string $type,
		string $provider,
		string $repository,
		string $release_id,
		string $tag,
		string $channel,
		?string $credential_id = null,
		?string $expected_repository_id = null,
		?string $expected_identifier = null,
		DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL,
		bool $public_picker = false
	): ProspectiveReleaseResult {
		$refusal = $this->admit( 'install_one_shot', $type, $channel, self::uses_credential( $credential_id ), null, $release_id, $tag, null, $expected_identifier, $initial_policy );
		if ( null !== $refusal ) {
			return $refusal;
		}
		$acquirer = $this->admit_one_shot_install_provider( $provider );
		if ( $acquirer instanceof ProspectiveReleaseResult ) {
			return $acquirer;
		}

		return $this->run_install_one_shot( $acquirer, $type, self::target( $provider, $repository, $credential_id, $expected_repository_id, $public_picker ), $release_id, $tag, $channel, $expected_identifier, $initial_policy, false );
	}

	/**
	 * @param DecodedRepositoryRequest $target
	 * @param 'stable'|'prerelease'    $channel
	 */
	private function run_install(
		RepositoryReleaseAcquirer $acquirer,
		string $type,
		array $target,
		string $release_id,
		string $tag,
		string $expected_fingerprint,
		string $channel,
		?string $expected_identifier,
		DeploymentPolicy $initial_policy
	): ProspectiveReleaseResult {
		$descriptor = $this->resolve_install_descriptor( $type, $target );
		if ( $descriptor instanceof ProspectiveReleaseResult ) {
			return $descriptor;
		}

		try {
			$release = $acquirer->acquire_release(
				$type,
				RepositoryReference::from_descriptor( $descriptor ),
				$release_id,
				$tag,
				$expected_fingerprint,
				$channel
			);
		} catch ( RepositoryReleaseAcquisitionRejected $rejection ) {
			return $this->refused(
				$type,
				match ( $rejection->reason ) {
					RepositoryReleaseAcquisitionRejected::CLEANUP_FAILED => 'installation_cleanup_failed',
					RepositoryReleaseAcquisitionRejected::CHANGED => 'release_changed',
					default => 'release_invalid',
				}
			);
		} catch ( Throwable $failure ) {
			BoosterLogger::log_provider_failure(
				'release acquisition failed',
				$failure,
				array(
					'operation' => 'acquire_release',
					'provider'  => $target['provider'],
				)
			);
			return ProspectiveReleaseResult::failure( 'unable_to_check' );
		}

		return $this->finish_install( $type, $descriptor, $release, $tag, $channel, $expected_identifier, $initial_policy );
	}

	/**
	 * @param DecodedRepositoryRequest $target
	 * @param 'stable'|'prerelease'    $channel
	 */
	private function run_install_one_shot(
		RepositoryReleaseOneShotAcquirer $acquirer,
		string $type,
		array $target,
		string $release_id,
		string $tag,
		string $channel,
		?string $expected_identifier,
		DeploymentPolicy $initial_policy,
		bool $name_other_type
	): ProspectiveReleaseResult {
		$descriptor = $this->resolve_install_descriptor( $type, $target );
		if ( $descriptor instanceof ProspectiveReleaseResult ) {
			return $descriptor;
		}
		$repository_reference = RepositoryReference::from_descriptor( $descriptor );

		try {
			$acquired = $acquirer->acquire_release_one_shot(
				$type,
				$repository_reference,
				$release_id,
				$tag,
				$channel
			);
		} catch ( RepositoryReleaseAcquisitionRejected $rejection ) {
			return $this->one_shot_acquisition_rejected( $type, $target['provider'], $repository_reference, $release_id, $tag, $channel, $rejection, $name_other_type );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_provider_failure(
				'release acquisition failed',
				$failure,
				array(
					'operation' => 'acquire_release_one_shot',
					'provider'  => $target['provider'],
				)
			);
			return ProspectiveReleaseResult::failure( 'unable_to_check' );
		}

		return $this->finish_install( $type, $descriptor, $acquired->artifact, $tag, $channel, $expected_identifier, $initial_policy, $acquired->inspection, $release_id );
	}

	/** @param DecodedRepositoryRequest $target */
	private function resolve_install_descriptor( string $type, array $target ): RepositoryDescriptor|ProspectiveReleaseResult {
		try {
			PackageMutationGuard::assert_filesystem_mutation_allowed();

			$descriptor   = $this->repositories->resolve_repository(
				$target['provider'],
				$target['repository'],
				$target['credential_id'],
				$target['expected_repository_id'],
				DeploymentPolicy::MANUAL,
				$target['public_picker']
			);
			$availability = $this->prospective_release_source_available( $type, $descriptor );
			if ( true !== $availability ) {
				return $this->refused( $type, false === $availability ? 'release_repository_conflict' : 'release_unavailable' );
			}
			// Validate repository reference bounds before provider acquisition.
			RepositoryReference::from_descriptor( $descriptor );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception( 'prospective release install failed', $failure, array( 'step' => 'prospective_release_admission' ) );
			return ProspectiveReleaseResult::failure( 'install_failed' );
		}

		return $descriptor;
	}

	private function one_shot_acquisition_rejected(
		string $type,
		string $provider,
		RepositoryReference $reference,
		string $release_id,
		string $tag,
		string $channel,
		RepositoryReleaseAcquisitionRejected $rejection,
		bool $name_other_type
	): ProspectiveReleaseResult {
		if ( RepositoryReleaseAcquisitionRejected::CLEANUP_FAILED === $rejection->reason ) {
			return $this->refused( $type, 'installation_cleanup_failed' );
		}
		if ( RepositoryReleaseAcquisitionRejected::CHANGED === $rejection->reason ) {
			return $this->refused( $type, 'release_changed' );
		}
		if ( RepositoryReleaseAcquisitionRejected::INCOMPATIBLE !== $rejection->reason ) {
			return $this->refused( $type, 'release_invalid' );
		}

		$carried = $rejection->failure?->reason;
		$detail  = null;
		if ( in_array( $carried, array( 'package_asset_missing', 'package_asset_ambiguous' ), true ) ) {
			$detail = $carried;
		} elseif ( is_string( $rejection->detail ) && in_array( $rejection->detail, self::ONE_SHOT_REJECTION_REASONS, true ) ) {
			$detail = $rejection->detail;
		}

		if ( $name_other_type && 'package_header_missing' === $detail ) {
			$inspector = $this->release_inspector( $provider );
			if ( null !== $inspector && $this->holds_other_type( $inspector, $type, $reference, $release_id, $tag, $channel ) ) {
				$detail = 'package_type_mismatch';
			}
		}

		return $this->refused(
			$type,
			'release_invalid',
			$detail ?? 'release_invalid',
			null === $detail ? array() : array( 'rejection_reason' => $detail )
		);
	}

	private function finish_install(
		string $type,
		RepositoryDescriptor $descriptor,
		RepositoryReleaseArtifact $release,
		string $tag,
		string $channel,
		?string $expected_identifier,
		DeploymentPolicy $initial_policy,
		?RepositoryReleaseInspection $one_shot_inspection = null,
		?string $expected_release_id = null
	): ProspectiveReleaseResult {
		$result = $this->install_exact( $type, $descriptor, $release, $channel, $expected_identifier, $initial_policy, $one_shot_inspection, $expected_release_id, $tag );
		$data   = $result->data();
		// Success means the release is installed, adopted and cleaned up, and the updater lock is released.
		if ( $result->successful() && 'installed' === $result->code() && is_string( $data['identifier'] ?? null ) ) {
			PackageInstalledAction::announce( $type, $data['identifier'], 'releases', 'manual', is_string( $data['version'] ?? null ) ? $data['version'] : null, null, release_tag: $tag );
		}

		return $result;
	}

	private function paused_refusal(): ?ProspectiveReleaseResult {
		if ( ! PackageSourceGate::pauses( PackageSource::RELEASE_ASSET, fresh: true ) ) {
			return null;
		}
		BoosterLogger::log(
			'release operation refused',
			array(
				'event'        => 'release_operation_refused',
				'outcome_code' => DeploymentOutcome::CODE_SOURCE_PAUSED,
			)
		);

		return ProspectiveReleaseResult::failure( DeploymentOutcome::CODE_SOURCE_PAUSED );
	}

	private function valid_package_identity( string $type, string $root, string $main_file ): bool {
		return PackageDirectory::is_valid_name( $root )
			&& ( 'plugin' === $type
				? strlen( $root . '/' . $main_file ) <= 255 && 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,99}\.php\z/D', $main_file )
				: 'theme' === $type && 'style.css' === $main_file );
	}

	private function install_exact(
		string $type,
		RepositoryDescriptor $descriptor,
		RepositoryReleaseArtifact $release,
		string $channel,
		?string $expected_identifier,
		DeploymentPolicy $initial_policy,
		?RepositoryReleaseInspection $one_shot_inspection = null,
		?string $expected_release_id = null,
		?string $expected_tag = null
	): ProspectiveReleaseResult {
		$artifact            = null;
		$lock_token          = null;
		$outcome             = ProspectiveReleaseResult::failure( 'install_failed' );
		$finalization_failed = false;

		try {
			$identifier    = $release->identifier( $type );
			$package_root  = $release->package_root();
			$metadata_file = $release->main_file();
			$version       = $release->version();
			$repository    = $this->managed_repository( $descriptor );
			do {
				if ( null !== $one_shot_inspection ) {
					if ( null === $expected_release_id
						|| null === $expected_tag
						|| $expected_release_id !== $one_shot_inspection->provider_release_id
						|| ! hash_equals( $expected_tag, $one_shot_inspection->tag ) ) {
						$outcome = $this->refused( $type, 'release_invalid', 'release_identity_mismatch', array( 'rejection_reason' => 'release_identity_mismatch' ) );
						break;
					}
					if ( ! $this->valid_fingerprint( $one_shot_inspection->fingerprint ) ) {
						$outcome = $this->refused( $type, 'release_invalid', 'invalid_fingerprint' );
						break;
					}
					if ( ! hash_equals( $one_shot_inspection->version, $version ) ) {
						$outcome = $this->refused( $type, 'release_invalid', 'release_version_mismatch', array( 'rejection_reason' => 'release_version_mismatch' ) );
						break;
					}
					if ( ! hash_equals( $one_shot_inspection->package_root, $package_root )
						|| ! hash_equals( $one_shot_inspection->main_file, $metadata_file ) ) {
						$outcome = $this->refused( $type, 'release_invalid', 'package_identity_mismatch', array( 'rejection_reason' => 'package_identity_mismatch' ) );
						break;
					}
				}
				if ( ! $this->valid_package_identity( $type, $package_root, $metadata_file )
					|| ! hash_equals( $identifier, 'plugin' === $type ? $package_root . '/' . $metadata_file : $package_root )
					|| ( null !== $expected_identifier && ! hash_equals( $expected_identifier, $identifier ) ) ) {
					$outcome = $this->refused( $type, 'package_identity_mismatch' );
					break;
				}
				$availability = $this->release_source_available( $type, $identifier, $repository );
				if ( true !== $availability ) {
					$outcome = $this->refused( $type, false === $availability ? 'release_repository_conflict' : 'release_unavailable' );
					break;
				}
				$configuration = new ManagedReleaseConfiguration(
					$package_root,
					$metadata_file,
					$channel
				);
				$user_id       = ( $this->current_user_id )();

				$lock_token   = $this->updater_lock->acquire();
				$availability = $this->release_source_available( $type, $identifier, $repository );
				if ( true !== $availability ) {
					$outcome = $this->refused( $type, false === $availability ? 'release_repository_conflict' : 'release_unavailable' );
					break;
				}
				$was_active = $this->is_active( $type, $identifier );
				if ( $this->is_installed( $type, $identifier )
					|| $this->has_management_record( $type, $identifier )
					|| $was_active ) {
					$outcome = $this->refused( $type, 'package_already_exists' );
				} else {
					$refusal = $this->install_refusal( $type, $identifier, $package_root );
					if ( null !== $refusal ) {
						$outcome = $refusal;
						break;
					}
					PackageMutationGuard::assert_filesystem_mutation_allowed();
					$artifact = ReleaseArtifactCustodian::claim( $release->handoff_to_core() );
					// Handoff is foreign code: repeat admission after custody with only captured scalars.
					if ( $lock_token !== $this->updater_lock->current_token() ) {
						throw new \RuntimeException( 'The prospective release updater lock changed.' );
					}
					PackageMutationGuard::assert_filesystem_mutation_allowed();
					$availability = $this->release_source_available( $type, $identifier, $repository );
					if ( true !== $availability ) {
						$outcome = $this->refused( $type, false === $availability ? 'release_repository_conflict' : 'release_unavailable' );
						break;
					}
					if ( $this->is_installed( $type, $identifier ) || $this->has_management_record( $type, $identifier ) || $this->is_active( $type, $identifier ) ) {
						$outcome = $this->refused( $type, 'package_already_exists' );
						break;
					}
					// Read again after foreign handoff code, including the saved preference, so a pause saved since the first check is honoured.
					$refusal = $this->install_refusal( $type, $identifier, $package_root );
					if ( null !== $refusal ) {
						$outcome = $refusal;
						break;
					}
					try {
						$result = 'plugin' === $type
							? $this->executor->install_plugin( $artifact, $package_root, null )
							: $this->executor->install_theme( $artifact, $package_root, null );
					} finally {
						// Also after a throw, so later reads in this request, such as a Blueprint's next item, see the disk.
						$this->clean_package_cache( $type );
					}
					$exists               = $this->installed_state_or_null( $type, $identifier );
					$package              = true === $exists ? $this->installed_package_or_null( $type, $identifier ) : null;
					$is_active            = $this->active_state_or_null( $type, $identifier );
					$activation_unchanged = null !== $is_active && $was_active === $is_active;
					if ( null === $exists || ( true === $exists && null === $package ) ) {
						$outcome = ProspectiveReleaseResult::failure(
							'management_state_uncertain',
							array( 'identifier' => $identifier )
						);
					} elseif ( null !== $package ) {
						$actual_version = $package->get_version();
						if ( ! $result->is_successful()
							|| ! hash_equals( $version, $actual_version )
							|| ! $activation_unchanged ) {
							$outcome = $this->installed_but_unmanaged( $identifier, $actual_version );
						} else {
							$package->set_repository( $repository );
							$package->set_subdirectory( null );
							$package->set_deployment_policy( $initial_policy );
							$package->set_source( PackageSource::RELEASE_ASSET, 1 );
							$adoption       = $this->adopt_release(
								$type,
								$package,
								$configuration,
								$user_id
							);
							$installed_data = array(
								'identifier' => $identifier,
								'version'    => $version,
							);
							if ( null !== $one_shot_inspection ) {
								$installed_data['fingerprint'] = $one_shot_inspection->fingerprint;
							}
							$outcome = $adoption
								? ProspectiveReleaseResult::success( 'installed', $installed_data )
								: $this->installed_but_unmanaged( $identifier, $actual_version );
						}
					} elseif ( ! $activation_unchanged ) {
						$outcome = ProspectiveReleaseResult::failure(
							'management_state_uncertain',
							array( 'identifier' => $identifier )
						);
					} elseif ( ! $result->is_successful() ) {
						$failure_code = $result->get_failure()->value ?? 'wordpress_failed';
						BoosterLogger::log(
							'prospective release install failed',
							array_filter(
								array(
									'step'         => 'prospective_release_install',
									'operation'    => $type,
									'outcome_code' => $failure_code,
									'event'        => $result->get_detail(),
								)
							)
						);
						$outcome = ProspectiveReleaseResult::failure( $failure_code );
					} else {
						$outcome = ProspectiveReleaseResult::failure(
							'management_state_uncertain',
							array(
								'identifier' => $identifier,
								'version'    => $version,
							)
						);
					}
				}
			} while ( false );
		} catch ( ReleaseArtifactCleanupFailure $failure ) {
			$finalization_failed = true;
			$outcome             = ProspectiveReleaseResult::failure( 'install_failed' );
			BoosterLogger::log_exception(
				'prospective release Core artifact cleanup failed',
				$failure,
				array( 'step' => 'prospective_release_cleanup' )
			);
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception( 'prospective release install failed', $failure, array( 'step' => 'prospective_release_install' ) );
			$outcome = ProspectiveReleaseResult::failure( 'install_failed' );
		} finally {
			try {
				if ( null !== $artifact ) {
					$artifact->cleanup();
				} elseif ( ! $release->discard() ) {
					$finalization_failed = true;
					BoosterLogger::log(
						'prospective release artifact cleanup failed',
						array( 'step' => 'prospective_release_cleanup' )
					);
				}
			} catch ( Throwable $failure ) {
				$finalization_failed = true;
				BoosterLogger::log_exception(
					'prospective release artifact cleanup failed',
					$failure,
					array( 'step' => 'prospective_release_cleanup' )
				);
			}

			if ( null !== $lock_token ) {
				try {
					if ( ! $this->updater_lock->release( $lock_token ) ) {
						$finalization_failed = true;
						BoosterLogger::log(
							'prospective release updater lock release failed',
							array( 'step' => 'prospective_release_lock_release' )
						);
					}
				} catch ( Throwable $failure ) {
					$finalization_failed = true;
					BoosterLogger::log_exception(
						'prospective release updater lock release failed',
						$failure,
						array( 'step' => 'prospective_release_lock_release' )
					);
				}
			}
		}

		if ( $finalization_failed ) {
			return ProspectiveReleaseResult::failure(
				'installation_cleanup_failed',
				$outcome->data()
			);
		}

		return $outcome;
	}

	/** The local refusals Branch install shares; null when none applies. */
	private function install_refusal( string $type, string $identifier, string $package_root ): ?ProspectiveReleaseResult {
		$refusal = match ( true ) {
			PackageSourceGate::pauses( PackageSource::RELEASE_ASSET, fresh: true ) => array( DeploymentOutcome::CODE_SOURCE_PAUSED, 'source_paused' ),
			PackageMutationGuard::is_booster_folder( $type, $package_root ) => array( 'package_already_exists', 'self_update_blocked' ),
			( $this->destination_exists )( $type, $package_root ) => array( 'package_already_exists', 'destination_exists' ),
			( $this->unresolved_attempt )( $type, $identifier ) => array( 'operation_in_progress', 'unresolved_deployment' ),
			default => null,
		};

		return null === $refusal ? null : $this->refused( $type, $refusal[0], $refusal[1] );
	}

	/**
	 * A refused install, logged by its closed code and the check that refused it.
	 *
	 * @param array<string, mixed> $data
	 */
	private function refused( string $type, string $code, ?string $event = null, array $data = array() ): ProspectiveReleaseResult {
		BoosterLogger::log(
			'prospective release install refused',
			array(
				'step'         => 'prospective_release_admission',
				'operation'    => $type,
				'outcome_code' => $code,
				'event'        => $event ?? $code,
			)
		);

		return ProspectiveReleaseResult::failure( $code, $data );
	}

	/** WordPress keeps its package lists when an install fails, so state is read from disk again. */
	private function clean_package_cache( string $type ): void {
		if ( 'plugin' === $type && ( function_exists( __NAMESPACE__ . '\\wp_clean_plugins_cache' ) || function_exists( 'wp_clean_plugins_cache' ) ) ) {
			wp_clean_plugins_cache( false );
		} elseif ( 'theme' === $type && ( function_exists( __NAMESPACE__ . '\\wp_clean_themes_cache' ) || function_exists( 'wp_clean_themes_cache' ) ) ) {
			wp_clean_themes_cache( false );
		}
	}

	private function managed_repository( RepositoryDescriptor $repository ): ManagedRepository {
		return new ManagedRepository(
			$repository->provider,
			$repository->locator,
			$repository->provider_repository_id,
			$repository->default_branch,
			$repository->private,
			$repository->credential_id
		);
	}

	private function installed_package_or_null( string $type, string $identifier ): ?Package {
		try {
			return $this->installed_package( $type, $identifier );
		} catch ( Throwable ) {
			return null;
		}
	}

	private function installed_state_or_null( string $type, string $identifier ): ?bool {
		try {
			return $this->is_installed( $type, $identifier );
		} catch ( Throwable ) {
			return null;
		}
	}

	private function is_active( string $type, string $identifier ): bool {
		if ( 'plugin' === $type ) {
			return in_array( $identifier, (array) get_option( 'active_plugins', array() ), true );
		}

		return in_array(
			$identifier,
			array( (string) get_option( 'stylesheet', '' ), (string) get_option( 'template', '' ) ),
			true
		);
	}

	private function active_state_or_null( string $type, string $identifier ): ?bool {
		try {
			return $this->is_active( $type, $identifier );
		} catch ( Throwable ) {
			return null;
		}
	}

	private function installed_but_unmanaged( string $identifier, string $version ): ProspectiveReleaseResult {
		return ProspectiveReleaseResult::failure(
			'installed_but_unmanaged',
			array(
				'identifier' => $identifier,
				'version'    => $version,
			)
		);
	}

	private function installed_package( string $type, string $identifier ): Package {
		return 'plugin' === $type
			? $this->plugins->installed_plugin_from_file( $identifier )
			: $this->themes->installed_theme_from_stylesheet( $identifier );
	}

	/** @phpstan-impure Current installed state can change during foreign artifact callbacks. */
	private function is_installed( string $type, string $identifier ): bool {
		return 'plugin' === $type
			? $this->plugins->is_installed( $identifier )
			: $this->themes->is_installed( $identifier );
	}

	/** @phpstan-impure Current adoption state can change during foreign artifact callbacks. */
	private function has_management_record( string $type, string $identifier ): bool {
		return 'plugin' === $type
			? $this->plugins->has_management_record( $identifier )
			: $this->themes->has_management_record( $identifier );
	}

	private function prospective_release_source_available( string $type, RepositoryDescriptor $repository ): ?bool {
		try {
			$assessment = $this->source_guard->assess(
				$repository->provider->value,
				$repository->provider_repository_id,
				'plugin' === $type ? 1 : 2,
				'__ran_booster_prospective_release__',
				PackageSource::RELEASE_ASSET
			);

			// A retry's package identifier is not trusted until the archive is
			// verified. Permit that read for a sole same-type Release record;
			// installExact must match its identifier before any filesystem work.
			if ( $assessment['allowed'] || (
				1 === $assessment['relationship_count']
				&& 1 === $assessment['release_count']
				&& ( 'plugin' === $type ? 1 : 2 ) === $assessment['owner_type']
			) ) {
				return true;
			}

			return 'repository_source_unavailable' === $assessment['code'] ? null : false;
		} catch ( Throwable ) {
			return null;
		}
	}

	private function release_source_available( string $type, string $identifier, ManagedRepository $repository ): ?bool {
		try {
			$assessment = $this->source_guard->assess(
				$repository->provider->value,
				$repository->reference->provider_repository_id,
				'plugin' === $type ? 1 : 2,
				$identifier,
				PackageSource::RELEASE_ASSET
			);

			if ( $assessment['allowed'] ) {
				return true;
			}

			return 'repository_source_unavailable' === $assessment['code'] ? null : false;
		} catch ( Throwable ) {
			return null;
		}
	}

	private function adopt_release(
		string $type,
		Package $package,
		ManagedReleaseConfiguration $configuration,
		int $user_id
	): bool {
		if ( 'plugin' === $type && $package instanceof Plugin ) {
			return $this->plugins->adopt_release( $package, $configuration, $user_id )->is_successful();
		}
		if ( 'theme' === $type && $package instanceof Theme ) {
			return $this->themes->adopt_release( $package, $configuration, $user_id )->is_successful();
		}

		return false;
	}

	/** @return DecodedRepositoryRequest */
	private static function target(
		string $provider,
		string $repository,
		?string $credential_id,
		?string $expected_repository_id,
		bool $public_picker
	): array {
		return array(
			'provider'               => $provider,
			'repository'             => $repository,
			'credential_id'          => $credential_id,
			'expected_repository_id' => $expected_repository_id,
			'public_picker'          => $public_picker,
		);
	}

	private static function uses_credential( ?string $credential_id ): bool {
		return null !== $credential_id && '' !== trim( $credential_id );
	}

	private function admit(
		string $operation,
		string $type,
		string $channel,
		bool $uses_credential,
		?string $nonce = null,
		?string $release_id = null,
		?string $tag = null,
		?string $expected_fingerprint = null,
		?string $expected_identifier = null,
		DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL
	): ?ProspectiveReleaseResult {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return ProspectiveReleaseResult::failure( UnsupportedRuntimeException::ERROR_CODE );
		}
		// Any saved credential or lookup profile needs secret authority before resolution (#1329).
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true )
			|| ! $this->valid_channel( $channel )
			|| ! ( $this->can_manage )( $type )
			|| ( $uses_credential && ! CredentialAuthority::held() )
			|| ( null !== $release_id && ( null === $tag || ! $this->valid_exact_release( $release_id, $tag ) ) )
			|| ( null !== $expected_fingerprint && ! $this->valid_fingerprint( $expected_fingerprint ) ) ) {
			return ProspectiveReleaseResult::failure( 'forbidden' );
		}
		try {
			$this->assert_install_intent( $type, $expected_identifier );
			if ( null !== $nonce && ( '' === $nonce || ! ( $this->verify_nonce )( $nonce, $this->nonce_action( $operation, $type, $expected_identifier, $initial_policy ) ) ) ) {
				return ProspectiveReleaseResult::failure( 'forbidden' );
			}
		} catch ( InvalidArgumentException ) {
			return ProspectiveReleaseResult::failure( 'forbidden' );
		}

		return null;
	}

	private function admit_install_provider( mixed $provider ): RepositoryReleaseAcquirer|ProspectiveReleaseResult {
		$paused = $this->paused_refusal();
		if ( null !== $paused ) {
			return $paused;
		}
		$acquirer = is_string( $provider ) ? $this->release_acquirer( $provider ) : null;

		return $acquirer ?? ProspectiveReleaseResult::failure( 'unsupported_provider' );
	}

	private function admit_one_shot_install_provider( mixed $provider ): RepositoryReleaseOneShotAcquirer|ProspectiveReleaseResult {
		$paused = $this->paused_refusal();
		if ( null !== $paused ) {
			return $paused;
		}
		$acquirer = is_string( $provider ) ? $this->release_one_shot_acquirer( $provider ) : null;

		return $acquirer ?? ProspectiveReleaseResult::failure( 'unsupported_provider' );
	}

	private function release_acquirer( string $provider ): ?RepositoryReleaseAcquirer {
		try {
			$capability = $this->providers->require_capability( $provider, RepositoryReleaseAcquirer::class );
		} catch ( Throwable ) {
			return null;
		}

		return $capability instanceof RepositoryReleaseAcquirer ? $capability : null;
	}

	private function release_one_shot_acquirer( string $provider ): ?RepositoryReleaseOneShotAcquirer {
		try {
			$capability = $this->providers->require_capability( $provider, RepositoryReleaseOneShotAcquirer::class );
		} catch ( Throwable ) {
			return null;
		}

		return $capability instanceof RepositoryReleaseOneShotAcquirer ? $capability : null;
	}

	private function release_inspector( string $provider ): ?RepositoryReleaseInspector {
		try {
			$capability = $this->providers->require_capability( $provider, RepositoryReleaseInspector::class );
		} catch ( Throwable ) {
			return null;
		}

		return $capability instanceof RepositoryReleaseInspector ? $capability : null;
	}

	/**
	 * @return array{inspector: RepositoryReleaseInspector, metadata: RepositoryReleaseMetadata}|null
	 */
	private function release_inspection_capabilities( string $provider ): ?array {
		try {
			$inspector = $this->providers->require_capability( $provider, RepositoryReleaseInspector::class );
			$metadata  = $this->providers->require_capability( $provider, RepositoryReleaseMetadata::class );
		} catch ( Throwable ) {
			return null;
		}

		return $inspector instanceof RepositoryReleaseInspector
			&& $metadata instanceof RepositoryReleaseMetadata
			? array(
				'inspector' => $inspector,
				'metadata'  => $metadata,
			)
			: null;
	}

	private function assert_install_intent( string $type, ?string $identifier ): void {
		if ( null === $identifier ) {
			return;
		}
		$parts = explode( '/', $identifier );
		if ( strlen( $identifier ) > ( 'plugin' === $type ? 255 : 191 )
			|| ( 'plugin' === $type && ( 2 !== count( $parts ) || ! str_ends_with( $parts[1], '.php' ) ) )
			|| ( 'theme' === $type && 1 !== count( $parts ) ) ) {
			throw new InvalidArgumentException( 'The expected package identity is invalid.' );
		}
		new ManagedReleaseConfiguration( $parts[0], 'plugin' === $type ? $parts[1] : 'style.css' );
	}

	private function valid_exact_release( string $release_id, string $tag ): bool {
		return 1 === preg_match( '/\A[^\x00-\x1F\x7F]{1,191}\z/D', $release_id )
			&& 1 === preg_match( '/\A[^\x00-\x1F\x7F]{1,100}\z/D', $tag );
	}

	private function valid_fingerprint( string $fingerprint ): bool {
		return 1 === preg_match( '/\Av2:[a-f0-9]{64}\z/D', $fingerprint );
	}

	private function valid_channel( string $channel ): bool {
		return in_array( $channel, array( 'stable', 'prerelease' ), true );
	}
}
