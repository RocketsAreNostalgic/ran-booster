<?php
/**
 * Core-owned prospective release inspection, installation, and adoption facade.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\AddOn\ReleaseTracking;

use InvalidArgumentException;
use RAN\Activity\ActivityRequest;
use RAN\Activity\ActivityStore;
use RAN\Secrets\CredentialAuthority;
use RAN\PackageConnectionEligibility;
use RAN\PackageRepositoryRequestResolver;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PreparedArtifact;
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
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Runtime\RuntimeSupport;
use RAN\Runtime\UnsupportedRuntimeException;
use RAN\Internal\ReleaseManagement\ProspectiveReleaseCandidateReader;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Theme;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseSourceBridge;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use Throwable;

/**
 * Core-owned prospective release validation, installation and adoption.
 *
 * Enforces capability, secret-authority, and runtime guards. HTTP/CSRF nonces are
 * verified once at the Admin controller boundary using {@see self::nonce_action()}.
 *
 * @internal Core-owned service; not published to external add-ons.
 * @phpstan-import-type DecodedRepositoryRequest from PackageRepositoryRequestResolver
 */
class NativeProspectiveReleaseFacade {
	/**
	 * Closed set of prospective inspection rejection reasons surfaced to the Install UI.
	 *
	 * @internal
	 * @var list<string>
	 */
	public const INSPECTION_REJECTION_REASONS = array(
		'digest_missing',
		'download_digest_mismatch',
		'package_asset_missing',
		'package_asset_ambiguous',
		'package_header_missing',
		'package_header_invalid',
		'package_header_ambiguous',
		'release_version_mismatch',
		'release_version_invalid',
		'package_identity_mismatch',
		'release_identity_mismatch',
		'package_type_mismatch',
		'package_update_uri_missing',
		'package_update_uri_invalid',
		'package_compatibility_invalid',
		'package_archive_too_large',
		'package_archive_size_invalid',
		'package_archive_unreadable',
		'package_archive_entry_limit',
		'package_archive_path_unsafe',
		'package_archive_path_duplicate',
		'package_archive_root_invalid',
		'connect_folder_mismatch',
		'installed_update_uri_missing',
		'installed_update_uri_mismatch',
	);

	private readonly ProspectiveReleaseCandidateReader $candidate_reader;
	private RepositorySourceGuard $source_guard;

	/** @var \Closure(string): bool */
	private \Closure $can_manage;

	/** @var \Closure(string): bool */
	private \Closure $can_manage_connect;

	/** @var \Closure(): int */
	private \Closure $current_user_id;

	/** @var \Closure(string, string): bool */
	private \Closure $unresolved_attempt;

	/** @var \Closure(string, string): ?bool */
	private \Closure $destination_exists;

	/** @var \Closure(string, string, bool): (array{update_uri: string, version: ?string, working_copy: bool}|null) */
	private \Closure $connect_facts_reader;

	/** @var \Closure(string): mixed */
	private \Closure $update_record_reader;

	/**
	 * @param callable(string): bool|null                                                                    $can_manage
	 * @param callable(): int|null                                                                           $current_user_id
	 * @param callable(string, string): bool|null                                                            $unresolved_attempt Whether unresolved Branch work blocks this type and identifier; none refuses.
	 * @param (callable(string, string): (?bool))|null                                                       $destination_exists Whether anything occupies this type's install folder, or null when unverifiable.
	 * @param (callable(string, string, bool): (array{update_uri: string, version: ?string, working_copy: bool}|null))|null $connect_facts Installed package facts for Connect mode.
	 * @param (callable(string): mixed)|null                                                                 $update_record WordPress update transient reader for Connect eligibility.
	 */
	public function __construct(
		private PackageRepositoryRequestResolver $repositories,
		private WordPressCorePackageExecutor $executor,
		private PluginRepository $plugins,
		private ThemeRepository $themes,
		private WordPressUpdaterLock $updater_lock,
		private ProviderRegistry $providers,
		?callable $can_manage = null,
		?callable $current_user_id = null,
		?RepositorySourceGuard $source_guard = null,
		?callable $unresolved_attempt = null,
		?callable $destination_exists = null,
		?callable $connect_facts = null,
		?callable $update_record = null,
		private ?string $maintenance_path = null,
		private ?ActivityStore $activity = null,
		?ProspectiveReleaseCandidateReader $candidate_reader = null,
		private readonly ?ManagedReleaseSourceBridge $release_bridge = null
	) {
		$this->candidate_reader = $candidate_reader ?? new ProspectiveReleaseCandidateReader( $repositories, $providers, $release_bridge );

		$this->source_guard = $source_guard ?? new RepositorySourceGuard();

		$this->can_manage = null === $can_manage
			? static fn ( string $type ): bool => current_user_can( 'manage_options' )
				&& current_user_can( 'plugin' === $type ? 'install_plugins' : 'install_themes' )
			: \Closure::fromCallable( $can_manage );

		$this->can_manage_connect = null === $can_manage
			? static fn ( string $type ): bool => current_user_can( 'manage_options' )
				&& current_user_can( 'plugin' === $type ? 'install_plugins' : 'install_themes' )
				&& current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' )
			: \Closure::fromCallable( $can_manage );

		$this->current_user_id = null === $current_user_id
			? static fn (): int => get_current_user_id()
			: \Closure::fromCallable( $current_user_id );

		$this->unresolved_attempt = null === $unresolved_attempt ? static fn (): bool => true : \Closure::fromCallable( $unresolved_attempt );
		$this->destination_exists = null === $destination_exists
			? static fn ( string $type, string $folder ): ?bool => PackageMutationGuard::install_destination_state( $type, $folder )
			: \Closure::fromCallable( $destination_exists );

		$this->connect_facts_reader = null === $connect_facts
			? static fn ( string $type, string $identifier, bool $fresh ): ?array => PackageConnectionEligibility::connect_facts( $type, $identifier, $fresh )
			: \Closure::fromCallable( $connect_facts );

		$this->update_record_reader = null === $update_record
			? static fn ( string $type ): mixed => function_exists( 'get_site_transient' ) ? get_site_transient( 'plugin' === $type ? 'update_plugins' : 'update_themes' ) : false
			: \Closure::fromCallable( $update_record );
	}


	public function nonce_action( string $operation, string $type, ?string $expected_identifier = null, DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL, bool $connect = false ): string {
		if ( ! in_array( $operation, array( 'list_candidates', 'inspect', 'install', 'install_one_shot' ), true )
			|| ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			throw new InvalidArgumentException( 'The prospective release nonce scope is invalid.' );
		}

		$this->assert_install_intent( $type, $expected_identifier );
		$is_install = in_array( $operation, array( 'install', 'install_one_shot' ), true );
		if ( ! $is_install && ( null !== $expected_identifier || DeploymentPolicy::MANUAL !== $initial_policy || $connect ) ) {
			throw new InvalidArgumentException( 'The prospective review scope is invalid.' );
		}
		if ( $connect && 'install' !== $operation ) {
			throw new InvalidArgumentException( 'The prospective connect nonce scope is invalid.' );
		}
		$scope = $connect
			? array( $expected_identifier, $initial_policy->value, 'connect' )
			: array( $expected_identifier, $initial_policy->value );
		return 'ran-booster-prospective-release-' . $operation . '-' . $type . ( $is_install ? '-' . hash( 'sha256', (string) wp_json_encode( $scope ) ) : '' );
	}


	/** @return list<string> */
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

	/**
	 * Return the bounded provider codes supporting the complete prospective workflow plus one-shot acquisition.
	 *
	 * @return list<string>
	 */
	public function one_shot_provider_codes( string $type ): array {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return array();
		}

		$supported = array();
		foreach ( $this->providers->ordered_metadata() as $metadata ) {
			$provider = $metadata->code->value;
			if ( null === $this->release_one_shot_acquirer( $provider ) ) {
				continue;
			}

			$supported[] = $provider;
		}

		return $supported;
	}


	/**
	 * @param array<string, mixed>  $repository_request
	 * @param 'stable'|'prerelease' $channel
	 */
	public function list_candidates(
		string $type,
		array $repository_request,
		string $channel
	): ProspectiveReleaseResult {
		$refusal = $this->admit( $type, $channel, PackageRepositoryRequestResolver::chooses_credential( $repository_request, null ) );
		if ( null !== $refusal ) {
			return $refusal;
		}
		try {
			return $this->candidate_reader->read( $type, $repository_request, $channel );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'prospective release candidate read failed',
				$failure,
				array(
					'operation' => 'list_release_candidates',
					'step'      => 'prospective_release_list',
				)
			);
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
		$refusal = $this->admit( $type, $channel, self::uses_credential( $credential_id ) );
		if ( null !== $refusal ) {
			return $refusal;
		}
		try {
			return $this->candidate_reader->read_repository( $type, $provider, $repository, $channel, $credential_id, $expected_repository_id, $public_picker );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'prospective release candidate read failed',
				$failure,
				array(
					'operation' => 'list_release_candidates',
					'provider'  => $provider,
					'step'      => 'prospective_release_list',
				)
			);
			return ProspectiveReleaseResult::failure( 'unable_to_check' );
		}
	}

	/**
	 * @param array<string, mixed>  $repository_request
	 * @param 'stable'|'prerelease' $channel
	 */
	public function inspect(
		string $type,
		array $repository_request,
		string $release_id,
		string $tag,
		string $channel,
		?string $connect_identifier = null,
		DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL
	): ProspectiveReleaseResult {
		$connecting = null !== $connect_identifier;
		if ( $connecting && ! $this->valid_connect_target_identifier( $type, $connect_identifier ) ) {
			return ProspectiveReleaseResult::failure( 'forbidden' );
		}
		$refusal = $this->admit( $type, $channel, PackageRepositoryRequestResolver::chooses_credential( $repository_request, null ), $release_id, $tag, connect: $connecting );
		if ( null !== $refusal ) {
			return $refusal;
		}
		$provider = $repository_request['provider'] ?? null;
		$releases = is_string( $provider ) ? $this->release_support( $provider ) : null;
		if ( ! is_string( $provider ) || null === $releases ) {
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
			return $this->candidate_reader->provider_failure_result( $provider, $failure, PackageRepositoryRequestResolver::anonymous_lookup( $repository_request ) );
		}

		return $this->run_inspect( $releases, $type, $decoded, $release_id, $tag, $channel, true, $connect_identifier, $initial_policy );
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
		$refusal = $this->admit( $type, $channel, self::uses_credential( $credential_id ), $release_id, $tag );
		if ( null !== $refusal ) {
			return $refusal;
		}
		$releases = $this->release_support( $provider );
		if ( null === $releases ) {
			return ProspectiveReleaseResult::failure( 'unsupported_provider' );
		}

		return $this->run_inspect( $releases, $type, self::target( $provider, $repository, $credential_id, $expected_repository_id, $public_picker ), $release_id, $tag, $channel );
	}

	/**
	 * @param DecodedRepositoryRequest $target
	 * @param 'stable'|'prerelease'    $channel
	 * @param bool                     $name_other_type Whether a missing header is checked against the other package type, for the Install form.
	 */
	private function run_inspect(
		RepositoryReleaseSupport $releases,
		string $type,
		array $target,
		string $release_id,
		string $tag,
		string $channel,
		bool $name_other_type = false,
		?string $connect_identifier = null,
		DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL
	): ProspectiveReleaseResult {
		$anonymous = null === $target['credential_id'] || '' === trim( $target['credential_id'] );

		try {
			$descriptor    = $this->repositories->resolve_repository(
				$target['provider'],
				$target['repository'],
				$target['credential_id'],
				$target['expected_repository_id'],
				DeploymentPolicy::MANUAL,
				$target['public_picker']
			);
			$reference     = RepositoryReference::from_descriptor( $descriptor );
			$anonymous     = ! $reference->private && null === $reference->credential_id;
			$connect_facts = null;
			if ( null !== $connect_identifier ) {
				$precheck = $this->precheck_connect_target(
					$releases,
					$type,
					$connect_identifier,
					$descriptor,
					$reference,
					$initial_policy
				);
				if ( $precheck instanceof ProspectiveReleaseResult ) {
					return $precheck;
				}
				$connect_facts = $precheck;
			}
			if ( null === $this->release_bridge ) {
				throw new \RuntimeException( 'Managed release source bridge is unavailable.' );
			}
			$inspection = $this->release_bridge->inspect_release(
				$target['provider'],
				$releases,
				$type,
				$reference,
				$release_id,
				$tag,
				$channel
			);

			if ( $release_id !== $inspection->provider_release_id
				|| ! hash_equals( $tag, $inspection->tag ) ) {
				throw RepositoryReleaseRejected::for_reason( 'release_invalid' );
			}
			if ( ! $this->valid_package_identity( $type, $inspection->package_root, $inspection->main_file ) ) {
				throw RepositoryReleaseRejected::for_reason( 'package_identity_mismatch' );
			}

			$connect_data = array();
			if ( null !== $connect_identifier && null !== $connect_facts ) {
				$release_identifier = 'plugin' === $type ? $inspection->package_root . '/' . $inspection->main_file : $inspection->package_root;
				if ( ! hash_equals( $connect_identifier, $release_identifier ) ) {
					return ProspectiveReleaseResult::failure(
						'release_invalid',
						array( 'rejection_reason' => 'connect_folder_mismatch' )
					);
				}
				$installed_version = is_string( $connect_facts['version'] ) ? trim( $connect_facts['version'] ) : '';
				$connect_data      = array(
					'working_copy' => $connect_facts['working_copy'],
					'is_older'     => ! $connect_facts['working_copy'] && $this->requires_older_consent( $inspection->version, $connect_facts['version'] ),
				);
				if ( '' !== $installed_version ) {
					$connect_data['installed_version'] = $installed_version;
				}
			}

			$details_url = $releases->release_details_url( $reference, $inspection->tag );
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
				) + $connect_data
			);
		} catch ( RepositoryReleaseRejected $rejection ) {
			$compat  = $this->release_bridge->last_compatibility_requirements();
			$primary = $rejection->primary_reason();
			if ( 'no_releases' === $primary ) {
				return ProspectiveReleaseResult::failure( 'no_releases' );
			}
			$reasons = self::extract_prospective_rejection_reasons( $rejection );
			$detail  = $reasons[0] ?? null;
			if ( $name_other_type && 'package_header_missing' === $detail
				&& $this->holds_other_type( $target['provider'], $releases, $type, $reference, $release_id, $tag, $channel ) ) {
				$detail     = 'package_type_mismatch';
				$reasons[0] = 'package_type_mismatch';
				BoosterLogger::log(
					'release inspection found the other package type',
					array(
						'operation'    => 'inspect_release',
						'outcome_code' => $detail,
						'provider'     => $target['provider'],
					)
				);
			}
			$data = self::prospective_rejection_data( $detail, $reasons, $rejection, $compat );
			return ProspectiveReleaseResult::failure( 'release_invalid', $data );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_provider_failure(
				'release inspection failed',
				$failure,
				array(
					'operation' => 'inspect_release',
					'provider'  => $target['provider'],
				)
			);
			return $this->candidate_reader->provider_failure_result( $target['provider'], $failure, $anonymous );
		}
	}

	/**
	 * Whether the provider's inspection of the same release as the other package type finds that type's header (#1534).
	 *
	 * Runs only after a missing-header rejection, so the provider's own validator stays the one definition of each type.
	 * A rejection that names a later header check (Update URI, version, compatibility) still means the header was found.
	 */
	private function holds_other_type( string $provider_code, RepositoryReleaseSupport $releases, string $type, RepositoryReference $reference, string $release_id, string $tag, string $channel ): bool {
		if ( null === $this->release_bridge ) {
			return false;
		}
		try {
			$inspection = $this->release_bridge->inspect_release( $provider_code, $releases, 'theme' === $type ? 'plugin' : 'theme', $reference, $release_id, $tag, $channel );
		} catch ( RepositoryReleaseRejected $rejection ) {
			return array() !== array_intersect(
				$rejection->reasons(),
				array(
					'package_update_uri_missing',
					'package_update_uri_invalid',
					'release_version_mismatch',
					'package_compatibility_invalid',
					'archive_php_requirement_incompatible',
					'archive_wordpress_requirement_incompatible',
					'package_header_ambiguous',
				)
			);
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
		?string $expected_identifier = null,
		DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL,
		bool $connect = false,
		bool $confirm_older = false,
		bool $confirm_replace = false
	): ProspectiveReleaseResult {
		if ( $connect && ( null === $expected_identifier || ! $this->valid_connect_target_identifier( $type, $expected_identifier ) ) ) {
			return ProspectiveReleaseResult::failure( 'forbidden' );
		}
		$refusal = $this->admit( $type, $channel, PackageRepositoryRequestResolver::chooses_credential( $repository_request, null ), $release_id, $tag, $expected_fingerprint, $expected_identifier, $connect );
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

		return $this->run_install( $acquirer, $type, $decoded, $release_id, $tag, $expected_fingerprint, $channel, $expected_identifier, $initial_policy, $connect, $confirm_older, $confirm_replace );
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
		$refusal = $this->admit( $type, $channel, self::uses_credential( $credential_id ), $release_id, $tag, $expected_fingerprint, $expected_identifier );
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
		?string $expected_identifier = null,
		DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL,
		?string $expected_artifact_identity = null,
		?string $expected_artifact_sha256 = null
	): ProspectiveReleaseResult {
		$refusal = $this->admit( $type, $channel, PackageRepositoryRequestResolver::chooses_credential( $repository_request, null ), $release_id, $tag, null, $expected_identifier );
		if ( null !== $refusal ) {
			return $refusal;
		}
		if ( ( null !== $expected_artifact_identity && '' !== $expected_artifact_identity && 1 !== preg_match( '/\A[^\x00-\x1F\x7F]{1,191}\z/D', $expected_artifact_identity ) )
			|| ( null !== $expected_artifact_sha256 && '' !== $expected_artifact_sha256 && 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $expected_artifact_sha256 ) ) ) {
			return $this->refused( $type, 'release_invalid' );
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

		return $this->run_install_one_shot(
			$acquirer,
			$type,
			$decoded,
			$release_id,
			$tag,
			$channel,
			$expected_identifier,
			$initial_policy,
			$expected_artifact_identity,
			$expected_artifact_sha256
		);
	}

	/**
	 * @param DecodedRepositoryRequest $target
	 * @param 'stable'|'prerelease'    $channel
	 */
	private function run_install(
		RepositoryReleaseSupport $acquirer,
		string $type,
		array $target,
		string $release_id,
		string $tag,
		string $expected_fingerprint,
		string $channel,
		?string $expected_identifier,
		DeploymentPolicy $initial_policy,
		bool $connect = false,
		bool $confirm_older = false,
		bool $confirm_replace = false
	): ProspectiveReleaseResult {
		$descriptor = $this->resolve_install_descriptor( $type, $target, $connect, $expected_identifier, $initial_policy, $confirm_replace );
		if ( $descriptor instanceof ProspectiveReleaseResult ) {
			if ( null !== $expected_identifier ) {
				$this->record_target_install_activity( $type, $target['provider'], $expected_identifier, $descriptor );
			}
			return $descriptor;
		}

		try {
			if ( null === $this->release_bridge ) {
				throw new \RuntimeException( 'Managed release source bridge is unavailable.' );
			}
			$release = $this->release_bridge->acquire_release(
				$descriptor->provider->value,
				$acquirer,
				$type,
				RepositoryReference::from_descriptor( $descriptor ),
				$release_id,
				$tag,
				$expected_fingerprint,
				$channel
			);
		} catch ( RepositoryReleaseRejected $rejection ) {
			$refusal = $this->refused(
				$type,
				match ( $rejection->primary_reason() ) {
					'cleanup_failed' => 'installation_cleanup_failed',
					'release_changed' => 'release_changed',
					default => 'release_invalid',
				}
			);
			if ( null !== $expected_identifier ) {
				$this->record_target_install_activity( $type, $descriptor->provider->value, $expected_identifier, $refusal );
			}
			return $refusal;
		} catch ( Throwable $failure ) {
			BoosterLogger::log_provider_failure(
				'release acquisition failed',
				$failure,
				array(
					'operation' => 'acquire_release',
					'provider'  => $target['provider'],
				)
			);
			$result = $this->candidate_reader->provider_failure_result( $target['provider'], $failure, ! $descriptor->private && null === $descriptor->credential_id );
			if ( null !== $expected_identifier ) {
				$this->record_target_install_activity( $type, $descriptor->provider->value, $expected_identifier, $result );
			}
			return $result;
		}

		return $this->finish_install( $type, $descriptor, $release, $tag, $channel, $expected_identifier, $initial_policy, connect: $connect, confirm_older: $confirm_older, confirm_replace: $confirm_replace );
	}

	/**
	 * @param DecodedRepositoryRequest $target
	 * @param 'stable'|'prerelease'    $channel
	 */
	private function run_install_one_shot(
		RepositoryReleaseSupport $acquirer,
		string $type,
		array $target,
		string $release_id,
		string $tag,
		string $channel,
		?string $expected_identifier,
		DeploymentPolicy $initial_policy,
		?string $expected_artifact_identity = null,
		?string $expected_artifact_sha256 = null
	): ProspectiveReleaseResult {
		$descriptor = $this->resolve_install_descriptor( $type, $target );
		if ( $descriptor instanceof ProspectiveReleaseResult ) {
			if ( null !== $expected_identifier ) {
				$this->record_target_install_activity( $type, $target['provider'], $expected_identifier, $descriptor );
			}
			return $descriptor;
		}
		$repository_reference = RepositoryReference::from_descriptor( $descriptor );

		try {
			if ( null === $this->release_bridge ) {
				throw new \RuntimeException( 'Managed release source bridge is unavailable.' );
			}
			$acquired = $this->release_bridge->acquire_release_one_shot(
				$descriptor->provider->value,
				$acquirer,
				$type,
				$repository_reference,
				$release_id,
				$tag,
				$channel
			);
		} catch ( RepositoryReleaseRejected $rejection ) {
			$refusal = $this->one_shot_acquisition_rejected( $descriptor->provider->value, $type, $acquirer, $repository_reference, $release_id, $tag, $channel, $rejection );
			if ( null !== $expected_identifier ) {
				$this->record_target_install_activity( $type, $descriptor->provider->value, $expected_identifier, $refusal );
			}
			return $refusal;
		} catch ( Throwable $failure ) {
			BoosterLogger::log_provider_failure(
				'release acquisition failed',
				$failure,
				array(
					'operation' => 'acquire_release_one_shot',
					'provider'  => $target['provider'],
				)
			);
			$result = $this->candidate_reader->provider_failure_result( $target['provider'], $failure, ! $repository_reference->private && null === $repository_reference->credential_id );
			if ( null !== $expected_identifier ) {
				$this->record_target_install_activity( $type, $descriptor->provider->value, $expected_identifier, $result );
			}
			return $result;
		}

		$artifact_identity_mismatch = null !== $expected_artifact_identity
			&& '' !== $expected_artifact_identity
			&& ! hash_equals( $expected_artifact_identity, $acquired->inspection->artifact_identity );
		$artifact_sha256_mismatch   = null !== $expected_artifact_sha256
			&& '' !== $expected_artifact_sha256
			&& ! hash_equals( $expected_artifact_sha256, $acquired->inspection->artifact_sha256 );
		if ( $artifact_identity_mismatch || $artifact_sha256_mismatch ) {
			try {
				$discarded = $acquired->artifact->discard();
			} catch ( Throwable ) {
				$discarded = false;
			}
			if ( ! $discarded ) {
				BoosterLogger::log(
					'prospective release artifact cleanup failed',
					array( 'step' => 'prospective_release_cleanup' )
				);
				$refusal = $this->refused( $type, 'installation_cleanup_failed' );
				if ( null !== $expected_identifier ) {
					$this->record_target_install_activity( $type, $descriptor->provider->value, $expected_identifier, $refusal );
				}
				return $refusal;
			}

			$refusal = $this->refused( $type, 'release_changed' );
			if ( null !== $expected_identifier ) {
				$this->record_target_install_activity( $type, $descriptor->provider->value, $expected_identifier, $refusal );
			}
			return $refusal;
		}

		return $this->finish_install( $type, $descriptor, $acquired->artifact, $tag, $channel, $expected_identifier, $initial_policy, $acquired->inspection, $release_id );
	}

	/** @param DecodedRepositoryRequest $target */
	private function resolve_install_descriptor(
		string $type,
		array $target,
		bool $connect = false,
		?string $expected_identifier = null,
		DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL,
		bool $confirm_replace = false
	): RepositoryDescriptor|ProspectiveReleaseResult {
		$anonymous = null === $target['credential_id'] || '' === trim( $target['credential_id'] );
		try {
			$working_copy = false;
			$facts        = null;
			if ( $connect ) {
				PackageMutationGuard::assert_package_mutation_allowed();
				if ( null === $expected_identifier ) {
					return $this->refused( $type, 'forbidden' );
				}
				if ( $this->has_management_record( $type, $expected_identifier ) ) {
					return $this->refused( $type, 'package_already_exists' );
				}
				$facts = $this->is_installed( $type, $expected_identifier ) ? $this->connect_facts( $type, $expected_identifier, false ) : null;
				if ( null === $facts ) {
					return $this->refused( $type, 'connect_ineligible' );
				}
				$working_copy   = $facts['working_copy'];
				$policy_refusal = $this->connect_policy_refusal( $type, $working_copy, $initial_policy, $confirm_replace );
				if ( null !== $policy_refusal ) {
					return $policy_refusal;
				}
			} else {
				PackageMutationGuard::assert_filesystem_mutation_allowed();
			}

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
			$reference = RepositoryReference::from_descriptor( $descriptor );
			if ( $connect && null !== $expected_identifier && null !== $facts ) {
				if ( ! $this->connect_eligibility_matches_descriptor( $type, $expected_identifier, $facts, $descriptor ) ) {
					return $this->refused( $type, 'connect_ineligible' );
				}
				if ( $working_copy ) {
					$uri_refusal = $this->working_copy_update_uri_refusal( $type, $descriptor, $reference, $facts );
					if ( null !== $uri_refusal ) {
						return $uri_refusal;
					}
				}
			}
		} catch ( Throwable $failure ) {
			if ( null !== ProviderFailure::from_throwable( $failure ) ) {
				BoosterLogger::log_provider_failure(
					'prospective release repository resolution failed',
					$failure,
					array(
						'operation' => 'resolve_repository',
						'provider'  => $target['provider'],
					)
				);
				return $this->candidate_reader->provider_failure_result( $target['provider'], $failure, $anonymous );
			}
			BoosterLogger::log_exception( 'prospective release install failed', $failure, array( 'step' => 'prospective_release_admission' ) );
			return ProspectiveReleaseResult::failure( 'install_failed' );
		}

		return $descriptor;
	}

	private function one_shot_acquisition_rejected(
		string $provider_code,
		string $type,
		RepositoryReleaseSupport $releases,
		RepositoryReference $reference,
		string $release_id,
		string $tag,
		string $channel,
		RepositoryReleaseRejected $rejection
	): ProspectiveReleaseResult {
		$compat  = $this->release_bridge?->last_compatibility_requirements() ?? array();
		$primary = $rejection->primary_reason();
		if ( 'cleanup_failed' === $primary ) {
			return $this->refused( $type, 'installation_cleanup_failed' );
		}
		if ( 'release_changed' === $primary ) {
			return $this->refused( $type, 'release_changed' );
		}
		if ( in_array( $primary, array( 'no_releases', 'release_invalid' ), true ) ) {
			return $this->refused( $type, 'release_invalid' );
		}

		$reasons = self::extract_prospective_rejection_reasons( $rejection );
		$detail  = $reasons[0] ?? null;

		if ( 'package_header_missing' === $detail
			&& $this->holds_other_type( $provider_code, $releases, $type, $reference, $release_id, $tag, $channel ) ) {
			$detail     = 'package_type_mismatch';
			$reasons[0] = 'package_type_mismatch';
		}

		$data = self::prospective_rejection_data( $detail, $reasons, $rejection, $compat );

		return $this->refused(
			$type,
			'release_invalid',
			$detail ?? 'release_invalid',
			$data
		);
	}

	/**
	 * @param list<string>                                              $reasons
	 * @param array{requires_php?: string, requires_wordpress?: string} $compat
	 * @return array<string, mixed>
	 */
	private static function prospective_rejection_data( ?string $detail, array $reasons, RepositoryReleaseRejected $rejection, array $compat ): array {
		$data = null === $detail ? array() : array( 'rejection_reason' => $detail );
		if ( count( $reasons ) > 1 ) {
			$data['rejection_reasons'] = $reasons;
		}
		if ( in_array( 'archive_php_requirement_incompatible', $rejection->reasons(), true ) && '' !== ( $compat['requires_php'] ?? '' ) ) {
			$data['requires_php'] = $compat['requires_php'];
		}
		if ( in_array( 'archive_wordpress_requirement_incompatible', $rejection->reasons(), true ) && '' !== ( $compat['requires_wordpress'] ?? '' ) ) {
			$data['requires_wordpress'] = $compat['requires_wordpress'];
		}
		return $data;
	}

	/**
	 * Map a RepositoryReleaseRejected list into ordered prospective UI rejection reasons.
	 *
	 * @return list<string>
	 */
	private static function extract_prospective_rejection_reasons( RepositoryReleaseRejected $rejection ): array {
		$mapped = array();
		foreach ( $rejection->reasons() as $reason ) {
			$normalized = in_array( $reason, array( 'archive_php_requirement_incompatible', 'archive_wordpress_requirement_incompatible' ), true )
				? 'package_compatibility_invalid'
				: $reason;
			if ( in_array( $normalized, self::INSPECTION_REJECTION_REASONS, true ) && ! in_array( $normalized, $mapped, true ) ) {
				$mapped[] = $normalized;
			}
		}

		return $mapped;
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
		?string $expected_release_id = null,
		bool $connect = false,
		bool $confirm_older = false,
		bool $confirm_replace = false
	): ProspectiveReleaseResult {
		$adopted_package      = null;
		$validated_identifier = null;
		$lock_released        = true;
		$result               = $this->install_exact( $type, $descriptor, $release, $channel, $expected_identifier, $initial_policy, $one_shot_inspection, $expected_release_id, $tag, $connect, $confirm_older, $confirm_replace, $adopted_package, $validated_identifier, $lock_released );
		$data                 = $result->data();
		if ( $lock_released ) {
			$this->record_install_activity( $type, $descriptor, $validated_identifier, $expected_identifier, $result, $adopted_package );
		}
		// Success means the release is installed, adopted and cleaned up, and the updater lock is released.
		if ( $result->successful() && in_array( $result->code(), array( 'installed', 'connected' ), true ) && is_string( $data['identifier'] ?? null ) ) {
			PackageInstalledAction::announce( $type, $data['identifier'], PackageSource::RELEASE_ASSET->value, 'manual', is_string( $data['version'] ?? null ) ? $data['version'] : null, null, release_tag: $tag );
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

	private function valid_package_identifier( string $type, string $identifier ): bool {
		if ( 'plugin' === $type ) {
			$parts = explode( '/', $identifier );
			return 2 === count( $parts ) && $this->valid_package_identity( 'plugin', $parts[0], $parts[1] );
		}

		return 'theme' === $type && $this->valid_package_identity( 'theme', $identifier, 'style.css' );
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
		?string $expected_tag = null,
		bool $connect = false,
		bool $confirm_older = false,
		bool $confirm_replace = false,
		?Package &$adopted_package = null,
		?string &$validated_identifier = null,
		bool &$lock_released = true
	): ProspectiveReleaseResult {
		$artifact             = null;
		$lock_token           = null;
		$outcome              = ProspectiveReleaseResult::failure( 'install_failed' );
		$finalization_failed  = false;
		$lock_retained        = false;
		$validated_identifier = null;
		$lock_released        = true;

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
				$validated_identifier = $identifier;
				$availability         = $this->release_source_available( $type, $identifier, $repository );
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

				$lock_token = $this->updater_lock->acquire( $connect ? 'release_connect' : 'release_install' );
				WordPressUpdaterLock::clear_retained_lock();
				$lock_released = false;
				if ( $connect ) {
					$outcome = $this->connect_under_lock(
						$type,
						$identifier,
						$package_root,
						$version,
						$descriptor,
						$repository,
						$release,
						$configuration,
						$user_id,
						$initial_policy,
						$confirm_older,
						$confirm_replace,
						$lock_token,
						$artifact,
						$adopted_package
					);
					break;
				}
				$refusal = $this->install_admission_check( $type, $identifier, $package_root, $repository );
				if ( null !== $refusal ) {
					$outcome = $refusal;
					break;
				}
				$artifact = ReleaseArtifactCustodian::claim( $release->handoff_to_core() );
				// Handoff is foreign code: repeat admission after custody with only captured scalars.
				if ( $lock_token !== $this->updater_lock->current_token() ) {
					throw new \RuntimeException( 'The prospective release updater lock changed.' );
				}
				$refusal = $this->install_admission_check( $type, $identifier, $package_root, $repository );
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
				$activation_unchanged = false === $is_active;
				if ( null === $exists || ( true === $exists && null === $package ) ) {
					$outcome = ProspectiveReleaseResult::failure(
						'management_state_uncertain',
						array( 'identifier' => $identifier )
					);
				} elseif ( null !== $package ) {
					$actual_version = $package->get_version();
					if ( ! $result->is_successful()
						|| ! self::installed_version_matches( $version, $actual_version )
						|| ! $activation_unchanged ) {
						$outcome = $this->installed_but_unmanaged( $identifier, $actual_version );
					} else {
						$package->set_repository( $repository );
						$package->set_subdirectory( null );
						$package->set_deployment_policy( $initial_policy );
						$package->set_source( PackageSource::RELEASE_ASSET, 1 );
						$adoption = $this->adopt_release(
							$type,
							$package,
							$configuration,
							$user_id
						);
						if ( $adoption ) {
							$adopted_package = $package;
						}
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
					$failure             = $result->get_failure();
					$failure_code        = self::core_execution_failure_code( $failure );
					$destination_remains = $this->destination_exists_or_null( $type, $package_root );
					$uncertain_event     = match ( true ) {
						FailureReason::CORE_WORDPRESS_UNCERTAIN === $failure => 'wordpress_uncertain',
						true === $destination_remains                        => 'destination_exists',
						null === $destination_remains                        => 'destination_check_failed',
						default                                              => null,
					};
					BoosterLogger::log(
						'prospective release install failed',
						array_filter(
							array(
								'step'         => 'prospective_release_install',
								'operation'    => $type,
								'outcome_code' => null !== $uncertain_event ? 'management_state_uncertain' : $failure_code,
								'event'        => $uncertain_event ?? $result->get_detail(),
							)
						)
					);
					$outcome = null !== $uncertain_event
						? ProspectiveReleaseResult::failure(
							'management_state_uncertain',
							array( 'identifier' => $identifier )
						)
						: ProspectiveReleaseResult::failure( $failure_code );
				} else {
					$outcome = ProspectiveReleaseResult::failure(
						'management_state_uncertain',
						array(
							'identifier' => $identifier,
							'version'    => $version,
						)
					);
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
				if ( WordPressUpdaterLock::take_retained_lock() ) {
					$lock_retained = true;
					BoosterLogger::log(
						'prospective release updater lock retained after failed backup restore',
						array(
							'step'         => 'prospective_release_lock_release',
							'outcome_code' => 'lock_retained',
						)
					);
				} else {
					try {
						if ( $this->updater_lock->release( $lock_token ) ) {
							$lock_released = true;
						} else {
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
		}

		if ( $lock_retained ) {
			return ProspectiveReleaseResult::failure(
				'management_state_uncertain',
				$outcome->data()
			);
		}

		if ( $finalization_failed ) {
			return ProspectiveReleaseResult::failure(
				'installation_cleanup_failed',
				$outcome->data()
			);
		}

		return $outcome;
	}

	private function install_admission_check( string $type, string $identifier, string $package_root, ManagedRepository $repository ): ?ProspectiveReleaseResult {
		$availability = $this->release_source_available( $type, $identifier, $repository );
		if ( true !== $availability ) {
			return $this->refused( $type, false === $availability ? 'release_repository_conflict' : 'release_unavailable' );
		}
		if ( $this->is_installed( $type, $identifier ) || $this->has_management_record( $type, $identifier ) || PackageMutationGuard::is_package_active( $type, $identifier ) ) {
			return $this->refused( $type, 'package_already_exists' );
		}
		$refusal = $this->install_refusal( $type, $identifier, $package_root );
		if ( null !== $refusal ) {
			return $refusal;
		}
		PackageMutationGuard::assert_filesystem_mutation_allowed();

		return null;
	}

	/** The local refusals Branch install shares; null when none applies. */
	private function install_refusal( string $type, string $identifier, string $package_root, bool $check_destination = true, bool $check_maintenance = true ): ?ProspectiveReleaseResult {
		$blocker = PackageMutationGuard::pre_install_blocker( $type, $package_root, PackageSource::RELEASE_ASSET, $identifier, check_destination: $check_destination, destination_exists: $this->destination_exists, unresolved_attempt: $this->unresolved_attempt, check_maintenance: $check_maintenance, maintenance_path: $this->maintenance_path );

		return match ( $blocker ) {
			'source_paused' => $this->refused( $type, DeploymentOutcome::CODE_SOURCE_PAUSED, 'source_paused' ),
			'self_update_blocked' => $this->refused( $type, 'package_already_exists', 'self_update_blocked' ),
			'destination_exists' => $this->refused( $type, 'package_already_exists', 'destination_exists' ),
			'unresolved_attempt' => $this->refused( $type, 'operation_in_progress', 'unresolved_deployment' ),
			'maintenance_active' => $this->refused( $type, 'operation_in_progress', 'maintenance_active' ),
			default => null,
		};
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

	private function destination_exists_or_null( string $type, string $package_root ): ?bool {
		try {
			return ( $this->destination_exists )( $type, $package_root );
		} catch ( Throwable ) {
			return null;
		}
	}

	private function active_state_or_null( string $type, string $identifier ): ?bool {
		try {
			return PackageMutationGuard::is_package_active( $type, $identifier );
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
		return $this->assess_release_source( $type, $repository->provider->value, $repository->provider_repository_id, '__ran_booster_prospective_release__', true );
	}

	private function release_source_available( string $type, string $identifier, ManagedRepository $repository ): ?bool {
		return $this->assess_release_source( $type, $repository->provider->value, $repository->reference->provider_repository_id, $identifier, false );
	}

	private function assess_release_source( string $type, string $provider, string $repository_id, string $identifier, bool $allow_sole_same_type ): ?bool {
		try {
			$owner_type = 'plugin' === $type ? 1 : 2;
			$assessment = $this->source_guard->assess( $provider, $repository_id, $owner_type, $identifier, PackageSource::RELEASE_ASSET );
			if ( $assessment['allowed'] || ( $allow_sole_same_type && 1 === $assessment['relationship_count'] && 1 === $assessment['release_count'] && $owner_type === $assessment['owner_type'] ) ) {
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
			$adopted = $this->plugins->adopt_release( $package, $configuration, $user_id )->is_successful();
			if ( $adopted ) {
				ManagedReleaseTargetRegistrar::invalidate_cached_offers( 'plugin' );
			}
			return $adopted;
		}
		if ( 'theme' === $type && $package instanceof Theme ) {
			$adopted = $this->themes->adopt_release( $package, $configuration, $user_id )->is_successful();
			if ( $adopted ) {
				ManagedReleaseTargetRegistrar::invalidate_cached_offers( 'theme' );
			}
			return $adopted;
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
		string $type,
		string $channel,
		bool $uses_credential,
		?string $release_id = null,
		?string $tag = null,
		?string $expected_fingerprint = null,
		?string $expected_identifier = null,
		bool $connect = false
	): ?ProspectiveReleaseResult {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return ProspectiveReleaseResult::failure( UnsupportedRuntimeException::ERROR_CODE );
		}
		$allowed_user = $connect ? ( $this->can_manage_connect )( $type ) : ( $this->can_manage )( $type );
		// Any saved credential or lookup profile needs secret authority before resolution (#1329).
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true )
			|| ! $this->valid_channel( $channel )
			|| ! $allowed_user
			|| ( $uses_credential && ! CredentialAuthority::held() )
			|| ( null !== $release_id && ( null === $tag || ! $this->valid_exact_release( $release_id, $tag ) ) )
			|| ( null !== $expected_fingerprint && ! self::is_valid_fingerprint( $expected_fingerprint ) ) ) {
			return ProspectiveReleaseResult::failure( 'forbidden' );
		}
		try {
			$this->assert_install_intent( $type, $expected_identifier );
		} catch ( InvalidArgumentException ) {
			return ProspectiveReleaseResult::failure( 'forbidden' );
		}

		return null;
	}

	/**
	 * @return array{update_uri: string, version: ?string, working_copy: bool}|ProspectiveReleaseResult
	 */
	private function precheck_connect_target(
		RepositoryReleaseSupport $metadata,
		string $type,
		string $connect_identifier,
		RepositoryDescriptor $descriptor,
		RepositoryReference $reference,
		DeploymentPolicy $initial_policy
	): array|ProspectiveReleaseResult {
		if ( $this->has_management_record( $type, $connect_identifier ) ) {
			return ProspectiveReleaseResult::failure( 'package_already_exists' );
		}
		if ( ! $this->is_installed( $type, $connect_identifier ) ) {
			return ProspectiveReleaseResult::failure( 'connect_ineligible' );
		}
		$facts = $this->connect_facts( $type, $connect_identifier, false );
		if ( null === $facts || ! $this->connect_eligibility_matches_descriptor( $type, $connect_identifier, $facts, $descriptor ) ) {
			return ProspectiveReleaseResult::failure( 'connect_ineligible' );
		}
		if ( $facts['working_copy'] ) {
			if ( DeploymentPolicy::DISABLED !== $initial_policy ) {
				return ProspectiveReleaseResult::failure( 'working_copy_policy_required' );
			}
			$uri_reason = self::working_copy_update_uri_reason( $metadata, $reference, $facts['update_uri'] );
			if ( null !== $uri_reason ) {
				return ProspectiveReleaseResult::failure( 'release_invalid', array( 'rejection_reason' => $uri_reason ) );
			}
		}

		return $facts;
	}

	/**
	 * Execute Releases Connect under an acquired WordPressUpdaterLock:
	 * - Working copy (Scenario 2): link-only adopt_release() with Updates = Disabled and zero filesystem writes.
	 * - Normal target (Scenario 3): recheck before and after ReleaseArtifactCustodian::claim(), replace files via
	 *   executor->update_plugin()/update_theme() preserving activation state, then adopt_release() under the same lock.
	 */
	private function connect_under_lock(
		string $type,
		string $identifier,
		string $package_root,
		string $version,
		RepositoryDescriptor $descriptor,
		ManagedRepository $repository,
		RepositoryReleaseArtifact $release,
		ManagedReleaseConfiguration $configuration,
		int $user_id,
		DeploymentPolicy $initial_policy,
		bool $confirm_older,
		bool $confirm_replace,
		string $lock_token,
		?PreparedArtifact &$artifact,
		?Package &$adopted_package = null
	): ProspectiveReleaseResult {
		if ( $lock_token !== $this->updater_lock->current_token() ) {
			throw new \RuntimeException( 'The prospective release updater lock changed.' );
		}
		$first_check = $this->connect_admission_check(
			$type,
			$identifier,
			$package_root,
			$descriptor,
			$repository,
			$version,
			$initial_policy,
			$confirm_older,
			$confirm_replace,
			null
		);
		if ( $first_check instanceof ProspectiveReleaseResult ) {
			return $first_check;
		}

		if ( $first_check['working_copy'] ) {
			if ( $lock_token !== $this->updater_lock->current_token() ) {
				throw new \RuntimeException( 'The prospective release updater lock changed.' );
			}
			$package = $this->installed_package_or_null( $type, $identifier );
			if ( null === $package || ! hash_equals( $identifier, (string) $package->get_identifier() ) ) {
				return $this->refused( $type, 'connect_ineligible' );
			}
			$package->set_repository( $repository );
			$package->set_subdirectory( null );
			$package->set_deployment_policy( DeploymentPolicy::DISABLED );
			$package->set_source( PackageSource::RELEASE_ASSET, 1 );
			$adopted = $this->adopt_release( $type, $package, $configuration, $user_id );
			if ( $adopted ) {
				$adopted_package = $package;
			}
			BoosterLogger::log(
				'release_adoption',
				array(
					'operation'    => 'adopt_release',
					'outcome_code' => $adopted ? 'linked' : 'uncertain',
				)
			);

			return $adopted
				? ProspectiveReleaseResult::success(
					'connected_unchanged',
					array(
						'identifier' => $identifier,
						'version'    => $package->get_version(),
					)
				)
				: ProspectiveReleaseResult::failure( 'install_failed' );
		}

		PackageMutationGuard::assert_filesystem_mutation_allowed();
		$artifact = ReleaseArtifactCustodian::claim( $release->handoff_to_core() );
		// Handoff is foreign code: repeat every admission check after custody with fresh disk/DB state.
		if ( $lock_token !== $this->updater_lock->current_token() ) {
			throw new \RuntimeException( 'The prospective release updater lock changed.' );
		}
		$second_check = $this->connect_admission_check(
			$type,
			$identifier,
			$package_root,
			$descriptor,
			$repository,
			$version,
			$initial_policy,
			$confirm_older,
			$confirm_replace,
			false
		);
		if ( $second_check instanceof ProspectiveReleaseResult ) {
			return $second_check;
		}
		$was_active = PackageMutationGuard::is_package_active( $type, $identifier );

		try {
			$result = 'plugin' === $type
				? $this->executor->update_plugin( $artifact, $package_root, null, $identifier )
				: $this->executor->update_theme( $artifact, $package_root, null, $identifier );
		} finally {
			$this->clean_package_cache( $type );
		}

		$exists               = $this->installed_state_or_null( $type, $identifier );
		$package              = true === $exists ? $this->installed_package_or_null( $type, $identifier ) : null;
		$is_active            = $this->active_state_or_null( $type, $identifier );
		$activation_unchanged = null !== $is_active && $was_active === $is_active;
		if ( true !== $exists || null === $package ) {
			return ProspectiveReleaseResult::failure(
				'management_state_uncertain',
				array( 'identifier' => $identifier )
			);
		}

		$actual_version = $package->get_version();
		if ( ! $result->is_successful() ) {
			$failure_code = self::core_execution_failure_code( $result->get_failure() );
			BoosterLogger::log(
				'prospective release connect update failed',
				array_filter(
					array(
						'step'         => 'prospective_release_connect',
						'operation'    => $type,
						'outcome_code' => $failure_code,
						'event'        => $result->get_detail(),
					)
				)
			);

			return $this->installed_but_unmanaged( $identifier, $actual_version );
		}
		if ( ! self::installed_version_matches( $version, $actual_version ) || ! $activation_unchanged ) {
			return $this->installed_but_unmanaged( $identifier, $actual_version );
		}

		$package->set_repository( $repository );
		$package->set_subdirectory( null );
		$package->set_deployment_policy( $initial_policy );
		$package->set_source( PackageSource::RELEASE_ASSET, 1 );
		$adopted = $this->adopt_release( $type, $package, $configuration, $user_id );
		if ( $adopted ) {
			$adopted_package = $package;
		}

		return $adopted
			? ProspectiveReleaseResult::success(
				'connected',
				array(
					'identifier' => $identifier,
					'version'    => $version,
				)
			)
			: $this->installed_but_unmanaged( $identifier, $actual_version );
	}

	/**
	 * @return array{working_copy: bool, facts: array{update_uri: string, version: ?string, working_copy: bool}}|ProspectiveReleaseResult
	 */
	private function connect_admission_check(
		string $type,
		string $identifier,
		string $package_root,
		RepositoryDescriptor $descriptor,
		ManagedRepository $repository,
		string $version,
		DeploymentPolicy $initial_policy,
		bool $confirm_older,
		bool $confirm_replace,
		?bool $expected_working_copy
	): array|ProspectiveReleaseResult {
		$refusal = $this->install_refusal( $type, $identifier, $package_root, check_destination: false, check_maintenance: false );
		if ( null !== $refusal ) {
			return $refusal;
		}
		if ( $this->has_management_record( $type, $identifier ) ) {
			return $this->refused( $type, 'package_already_exists', 'already_managed' );
		}
		if ( ! $this->is_installed( $type, $identifier ) ) {
			return $this->refused( $type, 'connect_ineligible', 'target_missing' );
		}
		$availability = $this->release_source_available( $type, $identifier, $repository );
		if ( true !== $availability ) {
			return $this->refused( $type, false === $availability ? 'release_repository_conflict' : 'release_unavailable' );
		}
		$facts = $this->connect_facts( $type, $identifier, true );
		if ( null === $facts || ! $this->connect_eligibility_matches_descriptor( $type, $identifier, $facts, $descriptor ) ) {
			return $this->refused( $type, 'connect_ineligible', 'ineligible' );
		}
		if ( null !== $expected_working_copy && $facts['working_copy'] !== $expected_working_copy ) {
			return $this->refused( $type, 'connect_ineligible', 'working_copy_changed' );
		}
		$policy_refusal = $this->connect_policy_refusal( $type, $facts['working_copy'], $initial_policy, $confirm_replace );
		if ( null !== $policy_refusal ) {
			return $policy_refusal;
		}
		if ( $facts['working_copy'] ) {
			$uri_refusal = $this->working_copy_update_uri_refusal( $type, $descriptor, RepositoryReference::from_descriptor( $descriptor ), $facts );
			if ( null !== $uri_refusal ) {
				return $uri_refusal;
			}
		} else {
			if ( PackageMutationGuard::maintenance_active( $this->maintenance_path ) ) {
				return $this->refused( $type, 'operation_in_progress', 'maintenance_active' );
			}
			if ( $this->requires_older_consent( $version, $facts['version'] ) && ! $confirm_older ) {
				return $this->refused( $type, 'connect_release_older', 'downgrade_blocked' );
			}
		}

		return array(
			'working_copy' => $facts['working_copy'],
			'facts'        => $facts,
		);
	}

	private function connect_policy_refusal( string $type, bool $working_copy, DeploymentPolicy $initial_policy, bool $confirm_replace ): ?ProspectiveReleaseResult {
		if ( $working_copy ) {
			PackageMutationGuard::assert_package_mutation_allowed();

			return DeploymentPolicy::DISABLED !== $initial_policy ? $this->refused( $type, 'working_copy_policy_required' ) : null;
		}
		PackageMutationGuard::assert_filesystem_mutation_allowed();

		return ! $confirm_replace ? $this->refused( $type, 'connect_not_confirmed' ) : null;
	}

	/** @param array{update_uri: string, version: ?string, working_copy: bool} $facts */
	private function working_copy_update_uri_refusal( string $type, RepositoryDescriptor $descriptor, RepositoryReference $reference, array $facts ): ?ProspectiveReleaseResult {
		$metadata = $this->release_support( $descriptor->provider->value );
		if ( null === $metadata ) {
			return $this->refused( $type, 'unsupported_provider' );
		}
		$reason = self::working_copy_update_uri_reason( $metadata, $reference, $facts['update_uri'] );

		return null === $reason ? null : $this->refused( $type, 'release_invalid', $reason, array( 'rejection_reason' => $reason ) );
	}

	private static function working_copy_update_uri_reason( RepositoryReleaseSupport $metadata, RepositoryReference $reference, string $installed_update_uri ): ?string {
		$expected_uri  = rtrim( trim( $metadata->expected_update_uri( $reference ) ), '/' );
		$installed_uri = rtrim( trim( $installed_update_uri ), '/' );
		if ( '' === $installed_uri ) {
			return 'installed_update_uri_missing';
		}

		return '' === $expected_uri || ! hash_equals( $expected_uri, $installed_uri ) ? 'installed_update_uri_mismatch' : null;
	}

	/**
	 * @return array{update_uri: string, version: ?string, working_copy: bool}|null
	 */
	private function connect_facts( string $type, string $identifier, bool $fresh ): ?array {
		return ( $this->connect_facts_reader )( $type, $identifier, $fresh );
	}

	/**
	 * @param array{update_uri: string, version: ?string, working_copy: bool} $facts
	 */
	private function connect_eligibility_matches_descriptor(
		string $type,
		string $identifier,
		array $facts,
		RepositoryDescriptor $descriptor
	): bool {
		$eligibility = new PackageConnectionEligibility(
			array_values( $this->providers->metadata() ),
			( $this->update_record_reader )( $type )
		);
		$connection  = $eligibility->connection( $identifier, $facts['update_uri'], $facts['version'] );
		if ( null === $connection ) {
			return false;
		}
		if ( '' === $connection['repository'] ) {
			return true;
		}

		return $connection['provider'] === $descriptor->provider->value
			&& 0 === strcasecmp( $connection['repository'], $descriptor->locator );
	}

	private function valid_connect_target_identifier( string $type, string $identifier ): bool {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true )
			|| ! PackageConnectionEligibility::is_supported_identifier( $type, $identifier ) ) {
			return false;
		}
		$folder = 'plugin' === $type ? explode( '/', $identifier )[0] : $identifier;

		return ! PackageMutationGuard::is_booster_folder( $type, $folder );
	}

	private static function installed_version_matches( string $expected, string $actual ): bool {
		return class_exists( ReleaseVersion::class, false )
			? 0 === ReleaseVersion::compare( $expected, $actual )
			: '' !== $expected && '' !== $actual && hash_equals( $expected, $actual );
	}

	private function requires_older_consent( string $release_version, ?string $installed_version ): bool {
		if ( null === $installed_version ) {
			return true;
		}
		$installed = trim( $installed_version );
		if ( '' === $installed || ! class_exists( ReleaseVersion::class, false ) ) {
			return true;
		}
		$relationship = ReleaseVersion::relationship( $release_version, $installed );

		return ! in_array( $relationship, array( ReleaseVersion::RELATIONSHIP_NEWER, ReleaseVersion::RELATIONSHIP_SAME ), true );
	}

	private function admit_install_provider( mixed $provider ): RepositoryReleaseSupport|ProspectiveReleaseResult {
		return $this->paused_refusal()
			?? ( is_string( $provider ) ? $this->release_support( $provider ) : null )
			?? ProspectiveReleaseResult::failure( 'unsupported_provider' );
	}

	private function admit_one_shot_install_provider( mixed $provider ): RepositoryReleaseSupport|ProspectiveReleaseResult {
		return $this->paused_refusal()
			?? ( is_string( $provider ) ? $this->release_one_shot_acquirer( $provider ) : null )
			?? ProspectiveReleaseResult::failure( 'unsupported_provider' );
	}

	private function release_one_shot_acquirer( string $provider ): ?RepositoryReleaseSupport {
		return $this->candidate_reader->supports_provider_code( $provider )
			? $this->release_support( $provider )
			: null;
	}

	private function release_support( string $provider ): ?RepositoryReleaseSupport {
		return $this->provider_capability( $provider, RepositoryReleaseSupport::class );
	}

	/**
	 * @template T of object
	 * @param class-string<T> $capability
	 * @return T|null
	 */
	private function provider_capability( string $provider, string $capability ): ?object {
		try {
			$instance = $this->providers->require_capability( $provider, $capability );
		} catch ( Throwable ) {
			return null;
		}

		return $instance instanceof $capability ? $instance : null;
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

	/**
	 * Validate the canonical release inspection and installation fingerprint (`v2:<64 lowercase hex>`).
	 *
	 * @internal
	 */
	public static function is_valid_fingerprint( string $fingerprint ): bool {
		return 1 === preg_match( '/\Av2:[a-f0-9]{64}\z/D', $fingerprint );
	}

	private function valid_channel( string $channel ): bool {
		return in_array( $channel, array( 'stable', 'prerelease' ), true );
	}

	/**
	 * Record finalized prospective release install or link-only connect Activity once
	 * updater lock release is confirmed. Uses only Core-validated identities.
	 */
	private function record_install_activity(
		string $type,
		RepositoryDescriptor $descriptor,
		?string $validated_identifier,
		?string $expected_identifier,
		ProspectiveReleaseResult $result,
		?Package $adopted_package = null
	): void {
		$store = $this->available_activity_store();
		if ( null === $store ) {
			return;
		}
		$identifier = is_string( $validated_identifier ) && '' !== $validated_identifier
			? $validated_identifier
			: ( is_string( $expected_identifier ) && $this->valid_package_identifier( $type, $expected_identifier )
				? $expected_identifier
				: null );
		if ( ! $result->successful() ) {
			if ( null !== $identifier ) {
				$this->record_target_install_activity( $type, $descriptor->provider->value, $identifier, $result, $store );
			} else {
				$this->record_target_install_activity( 'provider', $descriptor->provider->value, $descriptor->provider->value, $result, $store );
			}
			return;
		}
		if ( null === $identifier ) {
			return;
		}
		$code = $result->code();
		if ( ! in_array( $code, array( 'installed', 'connected', 'connected_unchanged' ), true ) ) {
			return;
		}
		$connect_existing = 'connected_unchanged' === $code;
		$operation        = $connect_existing ? 'package.adopt' : 'package.install';
		$reason           = $connect_existing ? 'package_adopted' : 'package_installed';
		$message          = $connect_existing
			? __( 'Installed package connected for published releases.', 'ran-booster' )
			: __( 'Published release installed and managed by Booster.', 'ran-booster' );
		$token            = null !== $adopted_package ? AdoptionIdentity::of( $adopted_package ) : null;
		$reference        = null;
		if ( null !== $token && AdoptionIdentity::matches( $token, $descriptor->provider->value, $descriptor->provider_repository_id ) ) {
			try {
				$reference = RepositoryReference::from_descriptor( $descriptor );
			} catch ( Throwable ) {
				$token = null;
			}
		} else {
			$token = null;
		}

		$this->write_install_activity( $store, $descriptor->provider->value, $operation, $type, $identifier, $token, $reference, 'succeeded', $reason, $message );
	}

	private function record_target_install_activity( string $type, string $provider, string $identifier, ProspectiveReleaseResult $result, ?ActivityStore $store = null ): void {
		$store ??= $this->available_activity_store();
		if ( null === $store ) {
			return;
		}
		$code = $result->code();
		if ( DeploymentOutcome::CODE_SOURCE_PAUSED === $code ) {
			return;
		}
		if ( in_array( $type, array( 'plugin', 'theme' ), true ) && ! $this->valid_package_identifier( $type, $identifier ) ) {
			$type       = 'provider';
			$identifier = $provider;
		}
		if ( in_array( $code, array( 'installed_but_unmanaged', 'management_state_uncertain', 'installation_cleanup_failed' ), true ) ) {
			$message = match ( $code ) {
				'installed_but_unmanaged' => __( 'Release files may have been installed, but Booster management was not established.', 'ran-booster' ),
				'installation_cleanup_failed' => __( 'Booster could not confirm cleanup after installing the published release.', 'ran-booster' ),
				default => __( 'Booster could not confirm the published release management state.', 'ran-booster' ),
			};
			$this->write_install_activity( $store, $provider, 'package.install', $type, $identifier, null, null, null, 'release_install.unconfirmed', $message );
			return;
		}
		$classification = match ( $code ) {
			'package_already_exists' => array( 'rejected', 'package_already_exists', __( 'The target package already exists and could not be installed.', 'ran-booster' ) ),
			'release_repository_conflict' => array( 'rejected', 'release_repository_conflict', __( 'This repository conflicts with another managed package source.', 'ran-booster' ) ),
			'release_invalid' => array( 'rejected', 'release_invalid', __( 'The selected release candidate is not valid for installation.', 'ran-booster' ) ),
			'release_changed' => array( 'rejected', 'release_changed', __( 'The selected release changed before installation.', 'ran-booster' ) ),
			'package_identity_mismatch' => array( 'rejected', DeploymentOutcome::CODE_PACKAGE_IDENTITY_MISMATCH, __( 'The release package identity did not match the expected target.', 'ran-booster' ) ),
			'connect_ineligible', 'working_copy_policy_required', 'confirm_older_required', 'confirm_replace_required', 'forbidden' => array( 'rejected', 'install_rejected', __( 'The published release installation was rejected.', 'ran-booster' ) ),
			'operation_in_progress' => array( 'failed', 'operation_in_progress', __( 'Another package operation is in progress.', 'ran-booster' ) ),
			'release_unavailable' => array( 'failed', 'release_unavailable', __( 'The published release source is unavailable.', 'ran-booster' ) ),
			'unable_to_check' => array( 'failed', 'unable_to_check', __( 'Booster could not acquire the published release from the Git provider.', 'ran-booster' ) ),
			'wordpress_failed' => array( 'failed', DeploymentOutcome::CODE_UPGRADER_FAILED, __( 'WordPress could not install the published release.', 'ran-booster' ) ),
			default => array( 'failed', 'install_failed', __( 'Published release installation failed.', 'ran-booster' ) ),
		};

		$this->write_install_activity( $store, $provider, 'package.install', $type, $identifier, null, null, $classification[0], $classification[1], $classification[2] );
	}

	private function available_activity_store(): ?ActivityStore {
		try {
			$store = $this->activity ?? new ActivityStore();
			return $store->available() ? $store : null;
		} catch ( Throwable ) {
			return null;
		}
	}

	private function write_install_activity(
		ActivityStore $store,
		string $provider,
		string $operation,
		string $type,
		string $identifier,
		?string $adoption_token,
		?RepositoryReference $reference,
		?string $status,
		string $code,
		string $message
	): void {
		try {
			ProviderCode::parse( $provider );
			$actor           = max( 0, ( $this->current_user_id )() );
			$package_subject = in_array( $type, array( 'plugin', 'theme' ), true );
			$id              = $store->begin(
				$provider,
				new ActivityRequest(
					$operation,
					$reference,
					$package_subject ? $type : null,
					$package_subject ? $identifier : null
				),
				array(
					'subject_type'     => $type,
					'subject_identity' => $identifier,
					'adoption_token'   => $adoption_token,
					'context'          => '',
					'purpose'          => null,
					'provenance'       => 'core',
					'actor'            => $actor,
				)
			);
			if ( null === $status ) {
				$store->needs_attention( $id, $code, $message );
			} else {
				$store->complete( $id, $status, $code, $message );
			}
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'Prospective release Activity not recorded.',
				$failure,
				array(
					'operation' => $operation,
					'step'      => 'activity',
				)
			);
		}
	}

	private static function core_execution_failure_code( ?FailureReason $failure ): string {
		return match ( $failure ) {
			FailureReason::CORE_INVALID_REQUEST     => 'invalid_request',
			FailureReason::CORE_WORDPRESS_REFUSED   => 'wordpress_refused',
			FailureReason::CORE_WORDPRESS_UNCERTAIN => 'wordpress_uncertain',
			FailureReason::CORE_OPERATION_MISMATCH  => 'operation_mismatch',
			FailureReason::FILESYSTEM_UNSUPPORTED   => 'service_unavailable',
			default                                 => 'wordpress_failed',
		};
	}
}
