<?php

declare(strict_types=1);

namespace RAN\AddOn\ReleaseTracking;

use RAN\Internal\AnonymousLookupCooldown;
use RAN\UpdaterSupport\V1\PackageDirectory;
use InvalidArgumentException;
use RAN\Deployment\AdmittedBranchHostAdapter;
use RAN\Deployment\CredentialShapedRef;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\PackageSourceGate;
use RAN\Admin\CredentialAuthority;
use RAN\Logging\BoosterLogger;
use RAN\Package;
use RAN\PackageArtifactLimit;
use RAN\PackageSource;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\GitReferenceSyntax;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateListing;
use RAN\RepositoryProvider\RepositoryReleaseInspectionRejected;
use RAN\RepositoryProvider\RepositoryReleaseInspector;
use RAN\RepositoryProvider\RepositoryReleaseMetadata;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargets;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;
use RAN\RepositoryProvider\RepositoryReleaseReadUnavailable;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\UnsupportedProviderCapability;
use RAN\RepositoryProvider\UnknownProvider;
use RAN\Runtime\RuntimeSupport;
use RAN\Runtime\UnsupportedRuntimeException;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseSubdirectoryNotSupported;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\AdmittedArchiveSource;
use RAN\WPBranchUpdater\V1\Contract\AdmittedAttemptJournal;
use RAN\WPBranchUpdater\V1\Contract\AdmittedBranchArtifact;
use RAN\WPBranchUpdater\V1\Contract\AdmittedPackageExecutor;
use RAN\WPBranchUpdater\V1\Contract\AdmittedTargetFacts;
use RAN\WPBranchUpdater\V1\Contract\MutationLock;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchStageFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentDeclaration;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentLockStorageFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchUpdater;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RuntimeException;
use Throwable;

/**
 * Administrator facade over Core-owned source state and native update runtime.
 */
final class NativeReleaseTrackingFacade implements ReleaseTrackingFacade {
	/**
	 * Provider-supplied rejection reasons Core has specific copy for. A reason without copy would show the
	 * generic text, which is less helpful than the listing-derived reason, so it is not accepted yet.
	 */
	private const EXPLAINED_PROVIDER_REASONS = array( 'package_asset_missing', 'package_asset_ambiguous', 'release_incompatible' );

	private const SOURCE_CHANGED_MESSAGE = 'Package settings changed after this browser page was opened. Refresh this browser page, review the current settings, then try again.';
	private const SUBDIRECTORY_MESSAGE   = 'Published releases require this plugin or theme to be at the repository root. Return to Branch to keep using its configured repository subdirectory.';

	/** @var \Closure(string): bool */
	private \Closure $can_manage;

	/** @var \Closure(string, string): bool */
	private \Closure $verify_nonce;

	/** @var \Closure(string, string): mixed */
	private \Closure $refresh_target;

	/** @var \Closure(): bool */
	private \Closure $metadata_eligible;
	private bool $metadata_eligibility_overridden;

	/** @var \Closure(string): void */
	private \Closure $invalidate_native;

	/** @var \Closure(string): ?string */
	private \Closure $public_lookup_profile;
	private WordPressUpdaterLock $updater_lock;
	private RepositorySourceGuard $source_guard;
	private ?string $anonymous_rate_limit_provider = null;
	/** @var array{provider:string,retry_at:int|null}|null */
	private ?array $lookup_rate_limit = null;

	/** @var \Closure(string, string): mixed */
	private \Closure $check_without_offer;

	/** The default read-only check is throttled; an injected one is not. */
	private bool $check_cooldown;

	/** @var \Closure(string, string, string, string, bool, string, ?array{artifact_identity:string,artifact_sha256:string,installed_version:string}): string */
	private \Closure $switch_install;

	private WordPressCorePackageExecutor $branch_executor;

	private string $maintenance_path;

	/**
	 * @param callable(string): bool|null         $can_manage
	 * @param callable(string, string): bool|null $verify_nonce
	 * @param callable(string, string): mixed|null $refresh_target
	 * @param callable(): bool|null $metadata_eligible
	 * @param callable(string): void|null         $invalidate_native
	 * @param callable(string): ?string|null      $public_lookup_profile
	 * @param callable(string, string): mixed|null $check_without_offer
	 * @param callable(string, string, string, string, bool, string, ?array{artifact_identity:string,artifact_sha256:string,installed_version:string}): string|null $switch_install Installs one exact release.
	 */
	public function __construct(
		private PluginRepository $plugins,
		private ThemeRepository $themes,
		private ManagedReleaseStore $store,
		private ManagedReleaseTargetRegistrar $registrar,
		WordPressUpdaterLock $updater_lock,
		private ProviderRegistry $providers,
		?callable $can_manage = null,
		?callable $verify_nonce = null,
		?callable $refresh_target = null,
		?callable $metadata_eligible = null,
		?callable $invalidate_native = null,
		?callable $public_lookup_profile = null,
		?RepositorySourceGuard $source_guard = null,
		?callable $check_without_offer = null,
		?callable $switch_install = null,
		?WordPressCorePackageExecutor $branch_executor = null,
		?string $maintenance_path = null
	) {
		$this->switch_install   = null === $switch_install ? \Closure::fromCallable( array( ManagedReleaseTargetRegistrar::class, 'install_release' ) ) : \Closure::fromCallable( $switch_install );
		$this->branch_executor  = $branch_executor ?? new WordPressCorePackageExecutor();
		$this->maintenance_path = null !== $maintenance_path && '' !== trim( $maintenance_path )
			? $maintenance_path
			: ( ( defined( 'ABSPATH' ) ? ABSPATH : sys_get_temp_dir() . '/' ) . '.maintenance' );

		$this->updater_lock = $updater_lock;

		// One completed read-only check per package a minute: each call does full discovery and keeps no cache.
		$this->check_cooldown      = null === $check_without_offer;
		$this->check_without_offer = null === $check_without_offer
			? static function ( string $type, string $identifier ): mixed {
				if ( false !== get_transient( self::check_cooldown_key( $type, $identifier ) ) ) {
					return array(
						'status'  => 'skipped',
						'reason'  => 'cooldown_active',
						'offered' => false,
					);
				}
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The shared release updater owns this documented read-only check filter.
				return apply_filters( 'ran_wp_release_updater_check_releases_v1', null, $type, $identifier );
			}

			: \Closure::fromCallable( $check_without_offer );

		$this->source_guard = $source_guard ?? new RepositorySourceGuard();

		$this->can_manage = null === $can_manage
			? static fn ( string $type ): bool => current_user_can( 'manage_options' )
				&& current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' )

			: \Closure::fromCallable( $can_manage );

		$this->verify_nonce = null === $verify_nonce
			? static fn ( string $nonce, string $action ): bool => false !== wp_verify_nonce( $nonce, $action )

			: \Closure::fromCallable( $verify_nonce );

		// Checks one target and updates only its cached offer; the rest of WordPress's update check stays (#1267).
		$this->refresh_target = null === $refresh_target
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The shared release updater owns this documented scoped refresh filter.
			? static fn ( string $type, string $identifier ): mixed => apply_filters( 'ran_wp_release_updater_refresh_target_v1', null, $type, $identifier )

			: \Closure::fromCallable( $refresh_target );

		$this->metadata_eligible = null === $metadata_eligible
			? static fn (): bool => true

			: \Closure::fromCallable( $metadata_eligible );

		$this->metadata_eligibility_overridden = null !== $metadata_eligible;

		$this->invalidate_native = null === $invalidate_native
			? static function ( string $type ): void {
				delete_site_transient( 'plugin' === $type ? 'update_plugins' : 'update_themes' );
			}

			: \Closure::fromCallable( $invalidate_native );

		$this->public_lookup_profile = null === $public_lookup_profile
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The public lookup resolver callback receives a provider code; the default resolver deliberately returns no profile.
			? static fn ( string $provider ): ?string => null

			: \Closure::fromCallable( $public_lookup_profile );
	}


	public function nonce_action(
		string $operation,
		string $type,
		string $identifier,
		int $source_revision,
		string $channel = ''
	): string {
		return $this->nonce_scope( $operation, $type, $identifier, $source_revision, $channel, $this->package( $type, $identifier ) );
	}

	private function nonce_scope( string $operation, string $type, string $identifier, int $source_revision, string $channel, Package $package ): string {
		$token     = \RAN\AdoptionIdentity::of( $package ) ?? throw new InvalidArgumentException( 'The adoption identity is unavailable.' );
		$preflight = in_array( $operation, array( 'preflight', 'assessment_preflight', 'list_candidates', 'inspect_candidate' ), true );
		if ( ! in_array( $operation, array( 'preflight', 'assessment_preflight', 'list_candidates', 'inspect_candidate', 'enable', 'refresh', 'change_channel', 'return_to_branch', 'return_preflight' ), true )
			|| ! in_array( $type, array( 'plugin', 'theme' ), true )
			|| '' === $identifier

			|| $source_revision < 1
			|| ( $preflight && ! $this->valid_channel( $channel ) )
			|| ( ! $preflight && '' !== $channel ) ) {
			throw new InvalidArgumentException( 'The release tracking nonce scope is invalid.' );
		}

		$action = 'ran-booster-release-tracking-' . $operation . '-' . $type . '-' . $identifier . '-' . $source_revision . '-' . $token;

		return $preflight ? $action . '-' . $channel : $action;
	}

	public function status( string $type, string $identifier ): ReleaseTrackingStatus {
		RuntimeSupport::assert_managed_operations_allowed();

		return $this->project_status( $type, $identifier );
	}

	private function project_status(
		string $type,
		string $identifier
	): ReleaseTrackingStatus {
		$package       = $this->package( $type, $identifier );
		$eligibility   = $this->eligibility( $type, $identifier, $package );
		$incompatible  = in_array( $eligibility->code(), array( ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED, ReleaseTrackingEligibility::INVALID_PACKAGE_IDENTITY ), true );
		$configuration = null;
		$failure_code  = $incompatible ? $eligibility->code() : '';
		if ( ! $incompatible && PackageSource::BRANCH === $package->get_source() ) {
			$availability = $this->release_source_available( $type, $package );
			if ( false === $availability ) {
				$failure_code = 'release_repository_conflict';
			} elseif ( null === $availability ) {
				$failure_code = 'release_unavailable';
			}
		}
		if ( PackageSource::RELEASE_ASSET === $package->get_source() ) {
			try {
				$configuration = $this->store->configuration( $type, $identifier );
				if ( null === $configuration ) {
					$failure_code = $incompatible ? $failure_code : 'release_configuration_invalid';
				}
			} catch ( Throwable ) {
				$failure_code = $incompatible ? $failure_code : 'release_configuration_invalid';
			}
		}
		$package_root  = $configuration?->package_root() ?? $eligibility->package_root();
		$preflight     = null;
		$target_status = $incompatible || null === $configuration
			? null
			: $this->registrar->status( $type, $identifier );

		$latest_version = $target_status->offered_version ?? '';
		if ( ! $incompatible && PackageSource::RELEASE_ASSET === $package->get_source() && null !== $configuration ) {
			$preflight = $this->project_candidate_validation(
				$package_root,
				$package,
				$target_status
			);
			if ( '' === $latest_version && null !== $preflight ) {
				$latest_version = $preflight->latest_version();
			}
		}
		if ( null !== $configuration && '' === $failure_code ) {
			$failure_code = $this->registrar->failure_code( $type, $identifier );
		}
		if ( null !== $preflight && ! $preflight->ready() ) {
			$failure_code = $preflight->code();
		}

		$native_relationship  = $target_status->version_relationship ?? '';
		$version_relationship = $preflight?->version_relationship()
			?? ( '' !== $native_relationship ? $native_relationship : 'invalid' );
		if ( '' === $failure_code && null !== $target_status ) {

			$failure_code = $target_status->failure_code;
		}

		return new ReleaseTrackingStatus(
			$type,
			$identifier,
			$package->get_source()->value,
			$package->get_source_revision(),
			(string) $package->get_provider_repository_id(),
			$package->get_deployment_policy()->value,
			$eligibility,
			$preflight,
			$package_root,
			$package->get_version(),
			$latest_version,
			'newer' === $version_relationship
				&& '' !== $latest_version
				&& ( null === $preflight || $preflight->ready() ),
			$this->diagnostic_time( $target_status?->last_check ),
			$this->diagnostic_time( $target_status?->next_check ),
			$failure_code,
			$configuration?->channel() ?? 'stable',
			$target_status->candidate_provider_release_id ?? ''
		);
	}

	public function statuses( string $type, array $identifiers ): array {
		RuntimeSupport::assert_managed_operations_allowed();
		if ( count( $identifiers ) > 100 ) {
			throw new InvalidArgumentException( 'Too many release tracking statuses were requested.' );
		}
		$statuses = array();
		foreach ( $identifiers as $identifier ) {
			if ( ! is_string( $identifier ) || isset( $statuses[ $identifier ] ) ) {
				throw new InvalidArgumentException( 'The release tracking status selection is invalid.' );
			}
			$statuses[ $identifier ] = $this->project_status( $type, $identifier );
		}

		return $statuses;
	}

	/**
	 * Check an in-memory adoption target using the same native release gates as
	 * the management UI. This is deliberately concrete: Transporter must not
	 * widen the add-on interface with a package-mutation capability.
	 */
	public function release_adoption_ready(
		string $type,
		Package $package,
		ManagedReleaseConfiguration $configuration
	): bool {
		try {
			$identifier  = (string) $package->get_identifier();
			$eligibility = $this->eligibility( $type, $identifier, $package );
			if ( ! $eligibility->eligible()
				|| true !== $this->release_source_available( $type, $package ) ) {
				return false;
			}
			// Do not use the ordinary helper here: an unavailable native-target
			// probe must never be treated as an available target during adoption.
			$targets = $this->providers->require_capability(
				(string) $package->get_provider_code(),
				RepositoryReleaseNativeTargets::class
			);
			if ( $this->registrar->has_reserved_core_self_update_target( $type, ManagedReleaseTargetRegistrar::target_identity( $type, $identifier ) )
				|| $targets->has_registered_native_target( $type, ManagedReleaseTargetRegistrar::target_identity( $type, $identifier ) ) ) {
				return false;
			}
			$preflight = $this->provider_preflight(
				$type,
				$package,
				$configuration->package_root(),
				$configuration->metadata_file(),
				$configuration->channel(),
				false
			);

			return $preflight->ready();
		} catch ( Throwable ) {
			return false;
		}
	}


	public function preflight(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $channel,
		string $nonce
	): ?ReleaseTrackingPreflight {
		$package = $this->authorized( 'preflight', $type, $identifier, $expected_source_revision, $nonce, $channel );
		if ( ! RuntimeSupport::current()->allows_managed_operations()
			|| ! $this->valid_channel( $channel )

			|| null === $package ) {
			return null;
		}

		try {

			return $this->branch_preflight(
				$type,
				$identifier,
				$expected_source_revision,
				$channel,
				$package,
				$this->eligibility( $type, $identifier, $package )
			);
		} catch ( Throwable ) {
			return null;
		}
	}


	public function assessment_preflight(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $channel,
		string $nonce
	): ?ReleaseTrackingPreflight {
		$package = $this->authorized( 'assessment_preflight', $type, $identifier, $expected_source_revision, $nonce, $channel );
		if ( ! RuntimeSupport::current()->allows_managed_operations()
			|| ! $this->valid_channel( $channel )

			|| null === $package ) {
			return null;
		}

		try {
			if ( true !== $this->release_source_available( $type, $package ) ) {
				return null;
			}
			$eligibility = $this->eligibility( $type, $identifier, $package );
			if ( ! in_array( $package->get_source(), array( PackageSource::BRANCH, PackageSource::RELEASE_ASSET ), true )

				|| $expected_source_revision !== $package->get_source_revision()
				|| ! $eligibility->eligible() ) {
				return null;
			}

			return $this->provider_preflight(
				$type,
				$package,
				$eligibility->package_root(),
				$this->header_file( $type, $identifier ),
				$channel
			);
		} catch ( Throwable ) {
			return null;
		}
	}


	public function list_candidates(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $channel,
		string $nonce
	): ?\RAN\RepositoryProvider\RepositoryReleaseCandidateList {
		$this->anonymous_rate_limit_provider = null;
		$this->lookup_rate_limit             = null;
		$package                             = $this->authorized( 'list_candidates', $type, $identifier, $expected_source_revision, $nonce, $channel );
		if ( ! RuntimeSupport::current()->allows_managed_operations()
			|| ! $this->valid_channel( $channel )

			|| null === $package ) {
			return null;
		}

		try {

			if ( ! in_array( $package->get_source(), array( PackageSource::BRANCH, PackageSource::RELEASE_ASSET ), true )
				|| $expected_source_revision !== $package->get_source_revision()
				|| ! $this->release_source_supported( $package ) ) {
				return null;
			}
			$listing = $this->providers->require_capability( (string) $package->get_provider_code(), RepositoryReleaseCandidateListing::class );

			foreach ( $this->release_browser_repositories( $package ) as $repository ) {
				if ( $this->cooling_down( $repository, (string) $package->get_provider_code(), 'list_release_candidates' ) ) {
					continue;
				}
				try {
					$candidates                          = $listing->list_release_candidates( $type, $repository, $channel );
					$this->lookup_rate_limit             = null;
					$this->anonymous_rate_limit_provider = null;
					return $candidates;
				} catch ( RepositoryReleaseReadUnavailable $unavailable ) {
					BoosterLogger::log_provider_failure(
						'release read failed',
						$unavailable,
						array(
							'operation' => 'list_release_candidates',
							'provider'  => (string) $package->get_provider_code(),
						)
					);
					$this->record_lookup_failure( $unavailable, $repository, (string) $package->get_provider_code() );
					continue;
				}
			}

			return null;
		} catch ( Throwable ) {
			return null;
		}
	}


	/** The provider whose anonymous public lookup was rate-limited in the last candidate listing or inspection, if any. */
	public function anonymous_rate_limit_provider(): ?string {
		return $this->anonymous_rate_limit_provider;
	}

	/**
	 * The provider label and retry time of the last rate-limited listing or inspection, if any.
	 *
	 * @return array{provider:string,retry_at:int|null}|null
	 */
	public function lookup_rate_limit(): ?array {
		return $this->lookup_rate_limit;
	}

	private function record_lookup_failure( RepositoryReleaseReadUnavailable $unavailable, RepositoryReference $repository, string $provider ): void {
		// A provider that reports a rate limit only by its HTTP status is named too.
		$this->lookup_rate_limit             = ProviderFailure::from_throwable( $unavailable )?->rate_limit( $this->providers->metadata()[ $provider ]->label ?? '', time() );
		$this->anonymous_rate_limit_provider = null !== $this->lookup_rate_limit && ! $repository->private && null === $repository->credential_id ? $provider : null;
		if ( null !== $this->anonymous_rate_limit_provider ) {
			AnonymousLookupCooldown::record( $provider, $this->lookup_rate_limit );
		}
	}

	/**
	 * Skips an anonymous lookup while the provider's recorded rate limit lasts, reporting it as that
	 * rate limit. A credentialed lookup is never skipped.
	 */
	private function cooling_down( RepositoryReference $repository, string $provider, string $operation ): bool {
		$retry_at = ! $repository->private && null === $repository->credential_id ? AnonymousLookupCooldown::until( $provider ) : null;
		if ( null === $retry_at ) {
			return false;
		}
		$this->lookup_rate_limit             = array(
			'provider' => $this->providers->metadata()[ $provider ]->label ?? '',
			'retry_at' => $retry_at,
		);
		$this->anonymous_rate_limit_provider = $provider;
		BoosterLogger::log(
			'anonymous release lookup skipped during rate limit',
			array(
				'event'     => 'anonymous_lookup_cooldown',
				'operation' => $operation,
				'provider'  => $provider,
			)
		);

		return true;
	}

	public function inspect_candidate(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $release_id,
		string $tag,
		string $channel,
		string $nonce
	): ?ReleaseTrackingPreflight {
		$this->anonymous_rate_limit_provider = null;
		$this->lookup_rate_limit             = null;
		$package                             = $this->authorized( 'inspect_candidate', $type, $identifier, $expected_source_revision, $nonce, $channel );
		if ( ! RuntimeSupport::current()->allows_managed_operations()

			|| '' === $release_id
			|| '' === $tag
			|| ! $this->valid_channel( $channel )

			|| null === $package ) {
			return null;
		}

		try {

			$package = $this->managed_package_for_browser( $package, $expected_source_revision );
			if ( null === $package ) {
				return null;
			}
			$configuration = $this->store->configuration( $type, $identifier );
			if ( null === $configuration || $channel !== $configuration->channel() ) {
				return null;
			}
			$provider   = (string) $package->get_provider_code();
			$inspector  = $this->providers->require_capability( $provider, RepositoryReleaseInspector::class );
			$metadata   = $this->providers->require_capability( $provider, RepositoryReleaseMetadata::class );
			$inspection = null;
			$repository = null;
			foreach ( $this->release_browser_repositories( $package ) as $repository ) {
				$this->lookup_rate_limit             = null;
				$this->anonymous_rate_limit_provider = null;
				if ( $this->cooling_down( $repository, $provider, 'inspect_release' ) ) {
					continue;
				}
				try {
					$inspection = $inspector->inspect_release( $type, $repository, $release_id, $tag, $channel );
					break;
				} catch ( RepositoryReleaseReadUnavailable $unavailable ) {
					BoosterLogger::log_provider_failure(
						'release read failed',
						$unavailable,
						array(
							'operation' => 'inspect_release',
							'provider'  => (string) $package->get_provider_code(),
						)
					);
					$this->record_lookup_failure( $unavailable, $repository, $provider );
					continue;
				} catch ( RepositoryReleaseInspectionRejected $rejection ) {
					return RepositoryReleaseInspectionRejected::INCOMPATIBLE === $rejection->reason && in_array( $rejection->detail, array( 'digest_missing', 'package_asset_missing', 'package_asset_ambiguous', 'package_header_missing', 'package_header_invalid', 'package_header_ambiguous', 'release_version_mismatch' ), true )
						? new ReleaseTrackingPreflight( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $configuration->package_root(), reason_code: $rejection->detail ) : null;
				}
			}
			if ( null === $inspection || null === $repository ) {
				return null !== $this->lookup_rate_limit
					? new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $configuration->package_root(), reason_code: 'rate_limited' )
					: null;
			}

			if ( ! hash_equals( $release_id, $inspection->provider_release_id )
				|| ! hash_equals( $tag, $inspection->tag )

				|| ! hash_equals( $configuration->package_root(), $inspection->package_root )

				|| ! hash_equals( $configuration->metadata_file(), $inspection->main_file ) ) {
				return null;
			}
			$url = $metadata->release_details_url( $repository, $inspection->tag );
			if ( '' === $url ) {
				return null;
			}
			return new ReleaseTrackingPreflight(
				ReleaseTrackingPreflight::READY,
				$inspection->package_root,
				$inspection->version,
				$url,
				$inspection->tag,
				$inspection->version,
				release_identity: $inspection->provider_release_id,
				artifact_identity: $inspection->artifact_identity,
				artifact_sha256: $inspection->artifact_sha256
			);
		} catch ( Throwable ) {
			return null;
		}
	}

	private function managed_package_for_browser( Package $package, int $revision ): ?Package {
		if ( PackageSource::RELEASE_ASSET !== $package->get_source()
			|| $revision !== $package->get_source_revision()
			|| ! $this->release_source_supported( $package ) ) {
			return null;
		}

		return $package;
	}

	/** @return list<RepositoryReference> */
	private function release_browser_repositories( Package $package ): array {
		$repository = $package->get_repository()->reference;
		if ( $repository->private ) {

			return null === $repository->credential_id ? array() : array( $repository );
		}
		// The default lookup profile is a saved credential: without secret authority, reads stay anonymous (#1329).
		$profile_id = CredentialAuthority::held() ? ( $this->public_lookup_profile )( (string) $package->get_provider_code() ) : null;

		if ( null !== $repository->credential_id ) {

			return $profile_id === $repository->credential_id || null === $profile_id
				? array( $repository )
				: array( $repository, $this->repository_with_credential( $repository, $profile_id ) );
		}
		if ( null !== $profile_id ) {
			return array( $this->repository_with_credential( $repository, $profile_id ) );
		}
		return array( $repository );
	}

	private function repository_with_credential( RepositoryReference $repository, string $credential_id ): RepositoryReference {
		return $repository->with_credential( $credential_id );
	}

	/** @param array{identity:string,tag:string,version:string,installed_version?:string,confirmation?:array{artifact_identity:string,artifact_sha256:string,installed_version:string}}|null $confirmed_release Core confirmation, bound by the admin nonce. */
	public function enable(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $channel,
		string $nonce,
		string $confirmed_older_release_identity = '',
		string $confirmed_older_release_tag = '',
		?array $confirmed_release = null
	): ReleaseTrackingResult {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return ReleaseTrackingResult::failed(
				UnsupportedRuntimeException::ERROR_CODE,
				'Release tracking is unavailable on WordPress Multisite.'
			);
		}

		$package = $this->authorized( 'enable', $type, $identifier, $expected_source_revision, $nonce );
		if ( ! $this->valid_channel( $channel )

			|| null === $package ) {
			return ReleaseTrackingResult::failed( 'forbidden', 'Release tracking could not be enabled.' );
		}
		if ( PackageSourceGate::pauses( PackageSource::RELEASE_ASSET, $channel, fresh: true ) ) {
			return self::source_paused();
		}
		if ( PackageMutationGuard::file_mods_disabled() ) {
			$this->schedule_native_recheck( $type );

			return ReleaseTrackingResult::failed( 'policy_forced_off', 'Updates are turned off by this site configuration.' );
		}
		if ( DeploymentPolicy::DISABLED === $package->get_deployment_policy() ) {
			$this->schedule_native_recheck( $type );

			return ReleaseTrackingResult::failed( 'policy_disabled', 'Updates are disabled for this package.' );
		}
		try {
			$availability = $this->release_source_available( $type, $package );
			if ( false === $availability ) {
				return ReleaseTrackingResult::failed( 'release_repository_conflict', 'Published releases require exclusive use of this provider repository.' );
			}
			if ( null === $availability ) {
				return ReleaseTrackingResult::failed( 'release_unavailable', 'Release tracking could not be enabled.' );
			}
			$eligibility = $this->eligibility( $type, $identifier, $package );
			if ( ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED === $eligibility->code() ) {
				return $this->subdirectory_not_supported();
			}
			if ( ReleaseTrackingEligibility::TARGET_ALREADY_USES_RAN_UPDATER === $eligibility->code() ) {
				return ReleaseTrackingResult::failed(
					'target_already_uses_ran_updater',
					'This package already uses the RAN GitHub release updater. Use either its own updater or Booster release tracking, not both.'
				);
			}
			if ( PackageSource::BRANCH !== $package->get_source() || ! $eligibility->eligible() ) {
				return ReleaseTrackingResult::failed( 'source_changed', self::SOURCE_CHANGED_MESSAGE );
			}
			$package_root  = $eligibility->package_root();
			$header_file   = $this->header_file( $type, $identifier );
			$configuration = $this->configuration_for(
				$package_root,
				$header_file,
				$channel
			);
			$live          = $this->package( $type, $identifier );
			if ( null === \RAN\AdoptionIdentity::of( $live ) || \RAN\AdoptionIdentity::of( $live ) !== \RAN\AdoptionIdentity::of( $package ) || $expected_source_revision !== $live->get_source_revision() ) {
				return ReleaseTrackingResult::failed( 'source_changed', self::SOURCE_CHANGED_MESSAGE );
			}
			if ( isset( $confirmed_release['installed_version'] ) && $confirmed_release['installed_version'] !== $live->get_version() ) {
				return ReleaseTrackingResult::failed( 'release_selection_changed', 'The installed version changed.' );
			}
			if ( ! $this->registrar->admit_switch( $type, $live, $configuration, function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0, $confirmed_release['installed_version'] ?? '' ) ) {
				return ReleaseTrackingResult::failed( 'release_unavailable', 'Release tracking could not be enabled.' );
			}

			$installed = 'unsupported';
			try {
				// Existing facade callers can still ask Core to select a release. A Core
				// form already supplies the release the operator chose.
				if ( null === $confirmed_release ) {
					$preflight = $this->branch_preflight(
						$type,
						$identifier,
						$expected_source_revision,
						$channel,
						$package,
						$eligibility,
						false
					);
					if ( null === $preflight ) {
						return ReleaseTrackingResult::failed( 'source_changed', self::SOURCE_CHANGED_MESSAGE );
					}
					if ( ! $preflight->ready() ) {
						return ReleaseTrackingResult::failed(
							$preflight->code(),
							'Published release assets could not be validated.',
							$preflight->reason_code(),
							$preflight->detail_text()
						);
					}
					$confirmed_release = array(
						'identity' => $preflight->release_identity(),
						'tag'      => $preflight->release_tag(),
						'version'  => $preflight->latest_version(),
					);
				}
				$allow_older = '' !== $confirmed_older_release_identity || '' !== $confirmed_older_release_tag;
				if ( $allow_older && ( ! hash_equals( $confirmed_older_release_identity, $confirmed_release['identity'] )
					|| ! hash_equals( $confirmed_older_release_tag, $confirmed_release['tag'] ) ) ) {
					return ReleaseTrackingResult::failed( 'release_older', 'The eligible release changed after older-release confirmation.' );
				}
				try {
					$installed = ( $this->switch_install )( $type, $identifier, $confirmed_release['identity'], $confirmed_release['tag'], $allow_older, $confirmed_release['version'], $confirmed_release['confirmation'] ?? null );
				} catch ( Throwable ) {
					// Pending native completion owns any recovery after an interrupted upgrade.
					$installed = 'uncertain';
				}
			} finally {
				if ( 'installed' !== $installed ) {
					if ( 'uncertain' !== $installed ) {
						$this->registrar->withdraw_switch( $type, $identifier );
					}
					$this->schedule_native_recheck( $type );
				}
			}
			$code = match ( $installed ) {
				'installed' => 'release_enabled',
				'failed' => 'wordpress_failed',
				'refused' => 'switch_refused',
				'uncertain' => 'management_state_uncertain',
				'unsupported', 'runtime_busy', 'filesystem_unavailable', 'discovery_not_admitted', 'offer_token_unavailable', 'runtime_liveness_lost' => 'service_unavailable',
				'release_older' => 'release_older',
				'confirmation_changed', 'candidate_descriptor_mismatch' => 'release_selection_changed',
				'policy_disabled' => 'policy_disabled',
				'policy_forced_off' => 'policy_forced_off',
				default => 'release_unavailable',
			};
			BoosterLogger::log(
				'release switch',
				array(
					'event'        => 'release_switch',
					'outcome_code' => $code,
					'reason'       => $installed,
				)
			);

			return 'release_enabled' === $code
				? ReleaseTrackingResult::succeeded( $code, 'Release tracking enabled' )
				: ReleaseTrackingResult::failed( $code, 'Release tracking could not be enabled.' );
		} catch ( Throwable ) {
			return ReleaseTrackingResult::failed( 'release_unavailable', 'Release tracking could not be enabled.' );
		}
	}

	private function schedule_native_recheck( string $type ): void {
		add_action( 'shutdown', fn () => ( $this->invalidate_native )( $type ), PHP_INT_MAX, 0 );
	}


	public function change_channel(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $channel,
		string $nonce
	): ReleaseTrackingResult {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return ReleaseTrackingResult::failed(
				UnsupportedRuntimeException::ERROR_CODE,
				'Release tracking is unavailable on WordPress Multisite.'
			);
		}

		$package = $this->authorized( 'change_channel', $type, $identifier, $expected_source_revision, $nonce );
		if ( ! $this->valid_channel( $channel )

			|| null === $package ) {
			return ReleaseTrackingResult::failed( 'forbidden', 'The release track could not be changed.' );
		}
		if ( PackageSourceGate::pauses( PackageSource::RELEASE_ASSET, $channel, fresh: true ) ) {
			return self::source_paused();
		}
		try {
			if ( ! $this->release_source_supported( $package ) ) {
				return $this->subdirectory_not_supported();
			}
			$configuration = $this->store->configuration( $type, $identifier );
			if ( PackageSource::RELEASE_ASSET !== $package->get_source()

				|| $expected_source_revision !== $package->get_source_revision()
				|| null === $configuration ) {
				return ReleaseTrackingResult::failed( 'source_changed', self::SOURCE_CHANGED_MESSAGE );
			}
			if ( $channel === $configuration->channel() ) {
				$track = 'stable' === $channel ? 'Stable' : 'Preview';
				return ReleaseTrackingResult::succeeded( 'release_channel_current', $track . ' is already the active release track. No settings were changed.' );
			}
			$incompatible = false;
			$changed      = $this->mutate_with_updater_lock(
				function () use ( $type, $identifier, $expected_source_revision, $channel, $package, &$incompatible ): bool {
					$token   = \RAN\AdoptionIdentity::of( $package );
					$current = $this->package( $type, $identifier );
					if ( null === $token || \RAN\AdoptionIdentity::of( $current ) !== $token ) {
						return false;
					}
					if ( ! $this->release_source_supported( $current ) ) {
						$incompatible = true;

						return false;
					}
					$changed = $this->store->change_channel(
						$type,
						$identifier,
						$expected_source_revision,
						$channel,
						function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
						$token
					);
					if ( $changed ) {
						( $this->invalidate_native )( $type );
					}

					return $changed;
				}
			);
			if ( $changed instanceof ManagedReleaseSubdirectoryNotSupported ) {
				return $this->subdirectory_not_supported();
			}
			if ( ! is_bool( $changed ) ) {
				return ReleaseTrackingResult::failed( 'release_unavailable', 'The release track could not be changed.' );
			}
			if ( $incompatible ) {
				return $this->subdirectory_not_supported();
			}

			return $changed
				? ReleaseTrackingResult::succeeded(
					'release_channel_changed',
					'Release track changed. The installed package was not changed.'
				)
				: ReleaseTrackingResult::failed( 'source_changed', self::SOURCE_CHANGED_MESSAGE );
		} catch ( Throwable ) {
			return ReleaseTrackingResult::failed( 'release_unavailable', 'The release track could not be changed.' );
		}
	}

	public function refresh(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $nonce
	): ReleaseTrackingResult {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return ReleaseTrackingResult::failed(
				UnsupportedRuntimeException::ERROR_CODE,
				'Release tracking is unavailable on WordPress Multisite.'
			);
		}

		$package = $this->authorized( 'refresh', $type, $identifier, $expected_source_revision, $nonce );
		if ( null === $package ) {
			return ReleaseTrackingResult::failed( 'forbidden', 'Release tracking could not be refreshed.' );
		}
		try {
			if ( ! $this->release_source_supported( $package ) ) {
				return $this->subdirectory_not_supported();
			}
			try {
				$configuration = $this->store->configuration( $type, $identifier );
			} catch ( InvalidArgumentException ) {
				return ReleaseTrackingResult::failed( 'release_configuration_invalid', 'Saved release tracking settings are invalid.' );
			}
			if ( PackageSource::RELEASE_ASSET !== $package->get_source()

				|| $expected_source_revision !== $package->get_source_revision()
				|| null === $configuration ) {
				return ReleaseTrackingResult::failed( 'source_changed', self::SOURCE_CHANGED_MESSAGE );
			}
			if ( null === $this->registrar->target( $type, $identifier ) ) {
				return ReleaseTrackingResult::failed( 'source_changed', self::SOURCE_CHANGED_MESSAGE );
			}
			$this->registrar->forget_check_outcome( $type, $identifier );
			$this->registrar->mark_manual_check( $type, $identifier );
			// Updates are off: the scoped refresh would only skip as disabled, so the read-only check answers first.
			if ( DeploymentPolicy::DISABLED === $package->get_deployment_policy() ) {
				$answer = $this->answer_without_offer( $type, $identifier );
				if ( null !== $answer ) {
					return $answer;
				}
				// An unusable read-only answer leaves no observation that could vouch for the refresh.
				$this->registrar->forget_check_outcome( $type, $identifier );
			}
			$report = ( $this->refresh_target )( $type, $identifier );
			$status = is_array( $report ) ? ( $report['status'] ?? null ) : null;
			$reason = is_array( $report ) ? ( $report['reason'] ?? null ) : null;
			if ( ! in_array( $status, array( 'succeeded', 'rejected', 'skipped', 'failed' ), true ) || ! is_string( $reason )
				|| 1 !== preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/', $reason ) || ! is_bool( $report['offered'] ?? null ) ) {
				// Null is an updater that did not answer; there is no type-wide fallback.
				BoosterLogger::log( 'scoped release refresh unanswered', array( 'event' => 'release_refresh_unanswered' ) );

				return ReleaseTrackingResult::failed( 'refresh_failed', 'Published release information could not be refreshed.' );
			}
			// A failure always wins: the observation qualifies it (rate limits), and the report covers a busy or displaced runtime.
			// A success counts only when the observation the updater emitted says the same.
			$observed = $this->registrar->check_outcome( $type, $identifier );
			$check    = match ( true ) {
				null !== $observed && 'succeeded' !== $observed['status'] => $observed,
				'succeeded' !== $status => array(
					'status' => $status,
					'reason' => $reason,
				),
				in_array( $reason, array( 'update_available', 'no_newer_candidate', 'no_candidates' ), true ) && ( $observed['reason'] ?? null ) === $reason => array(
					'status' => 'succeeded',
					'reason' => $reason,
				),
				default => array(
					'status' => 'skipped',
					'reason' => 'check_not_observed',
				),
			};
			if ( 'succeeded' !== $check['status'] ) {
				return ReleaseTrackingResult::failed(
					match ( $check['reason'] ) {
						'policy_disabled' => 'refresh_skipped_disabled',
						'rate_limited' => 'refresh_rate_limited',
						'policy_forced_off' => 'refresh_skipped_forced_off',
						default => match ( $check['status'] ) {
							'skipped' => 'refresh_unchecked',
							'rejected' => 'refresh_rejected',
							default => 'refresh_check_failed',
						},
					},
					'Published release information was not checked.',
					check_reason: $check['reason']
				);
			}

			return ReleaseTrackingResult::succeeded( 'release_refreshed', 'Published release information was refreshed.' );
		} catch ( Throwable ) {
			return ReleaseTrackingResult::failed( 'refresh_failed', 'Published release information could not be refreshed.' );
		}
	}


	/**
	 * Updates are off: ask the updater for a result that is never an offer. Null means it did not
	 * answer (an older runtime), which is unsupported and never up to date.
	 */
	private function answer_without_offer( string $type, string $identifier ): ?ReleaseTrackingResult {
		$report = ( $this->check_without_offer )( $type, $identifier );
		$status = is_array( $report ) ? ( $report['status'] ?? null ) : null;
		$reason = is_array( $report ) ? ( $report['reason'] ?? null ) : null;
		if ( ! is_string( $status ) || ! is_string( $reason ) || false !== ( $report['offered'] ?? null )
			|| 1 !== preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/', $reason ) ) {
			return null;
		}
		// A claimed result counts only when the observation the updater emitted says the same.
		$observed = $this->registrar->check_outcome( $type, $identifier );
		$claimed  = 'succeeded' === $status && in_array( $reason, array( 'newer_release_observed', 'no_newer_candidate', 'no_candidates' ), true );
		if ( $claimed && ( null === $observed || $observed['status'] !== $status || $observed['reason'] !== $reason ) ) {
			$status = 'skipped';
			$reason = 'check_not_observed';
		}
		// The v1 report keeps its original failure code; newer runtimes qualify its matching observation.
		$limited = 'failed' === $status && in_array( $reason, array( 'release_list_failed', 'candidate_inspection_failed' ), true ) && 'rate_limited' === ( $observed['reason'] ?? null );
		$version = is_string( $report['candidate_version'] ?? null ) ? ReleaseTrackingPreflight::detail( explode( '+', $report['candidate_version'], 2 )[0] ) : '';
		$code    = match ( true ) {
			'cooldown_active' === $reason => 'refresh_recent',
			'policy_forced_off' === $reason => 'refresh_skipped_forced_off',
			'policy_disabled' === $reason => 'refresh_skipped_disabled',
			'succeeded' === $status && 'newer_release_observed' === $reason => 'refresh_newer_while_off',
			'succeeded' === $status && in_array( $reason, array( 'no_newer_candidate', 'no_candidates' ), true ) => 'refresh_current_while_off',
			'rejected' === $status => 'refresh_rejected',
			$limited => 'refresh_rate_limited',
			'failed' === $status => 'refresh_check_failed',
			default => 'refresh_unchecked',
		};
		// Only a completed check starts the cooldown; any other answer can be retried at once.
		if ( $this->check_cooldown && in_array( $code, array( 'refresh_newer_while_off', 'refresh_current_while_off', 'refresh_rejected' ), true ) ) {
			set_transient( self::check_cooldown_key( $type, $identifier ), 1, MINUTE_IN_SECONDS );
		}

		return ReleaseTrackingResult::failed(
			$code,
			'Published release information was not offered.',
			detail: 'refresh_newer_while_off' === $code ? $version : '',
			check_reason: $limited ? 'rate_limited' : $reason
		);
	}

	private static function check_cooldown_key( string $type, string $identifier ): string {
		return 'ran_booster_check_off_' . md5( $type . "\0" . $identifier );
	}

	/** Report whether the package's provider is available with Archive API v2+ support for Return to Branch. */
	public function return_provider_available( string $type, string $identifier ): bool {
		try {
			$package       = $this->package( $type, $identifier );
			$provider_code = $package->get_provider_code();
			if ( null === $provider_code || '' === $provider_code ) {
				return false;
			}
			$code = ProviderCode::parse( $provider_code );
			$this->providers->get( $code );
			$meta = $this->providers->metadata()[ $code->value ] ?? null;

			return null !== $meta && $meta->archive_api_version >= 2;
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Preview switching a release-managed package to a target branch by downloading,
	 * validating, and unconditionally discarding the branch archive (PU-024).
	 *
	 * @return array{
	 *   successful: bool,
	 *   code: string,
	 *   branch?: string,
	 *   commit?: string,
	 *   branch_version?: string,
	 *   installed_version?: string,
	 *   relationship?: 'newer'|'same'|'older',
	 *   rate_limit?: array{provider:string,retry_at:int|null},
	 *   rate_limited_provider?: string
	 * }
	 */
	public function preview_return_to_branch(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $target_branch,
		string $nonce
	): array {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return array(
				'successful' => false,
				'code'       => UnsupportedRuntimeException::ERROR_CODE,
			);
		}
		$package = $this->authorized( 'return_preflight', $type, $identifier, $expected_source_revision, $nonce );
		if ( null === $package ) {
			return array(
				'successful' => false,
				'code'       => 'forbidden',
			);
		}
		$live = $this->recheck_return_package( $type, $identifier, $expected_source_revision, $package );
		if ( null === $live ) {
			return array(
				'successful' => false,
				'code'       => 'source_changed',
			);
		}
		$preflight_blocker = $this->return_preflight_blocker( $type, $identifier, $expected_source_revision, $live );
		if ( '' !== $preflight_blocker ) {
			return array(
				'successful' => false,
				'code'       => $preflight_blocker,
			);
		}

		return $this->resolve_and_preview_branch( $type, $identifier, $live, $target_branch, true );
	}

	/**
	 * @param array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool}|null $confirmed_return
	 */
	public function return_to_branch(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $nonce,
		?array $confirmed_return = null
	): ReleaseTrackingResult {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return ReleaseTrackingResult::failed(
				UnsupportedRuntimeException::ERROR_CODE,
				'Release tracking is unavailable on WordPress Multisite.'
			);
		}

		$package = $this->authorized( 'return_to_branch', $type, $identifier, $expected_source_revision, $nonce );
		if ( null === $package ) {
			return ReleaseTrackingResult::failed( 'forbidden', 'The package source could not be changed.' );
		}
		$live = $this->recheck_return_package( $type, $identifier, $expected_source_revision, $package );
		if ( null === $live ) {
			return ReleaseTrackingResult::failed( 'source_changed', self::SOURCE_CHANGED_MESSAGE );
		}
		$package = $live;
		$blocker = $this->return_preflight_blocker( $type, $identifier, $expected_source_revision, $package );
		if ( '' !== $blocker ) {
			return $this->return_failure_result( $blocker );
		}
		if ( null !== $this->registrar->target( $type, $identifier ) ) {
			return ReleaseTrackingResult::failed( 'branch_switch_unavailable', 'Booster could not verify the switch to Branch.' );
		}
		$adoption_token = \RAN\AdoptionIdentity::of( $package );
		if ( null === $adoption_token ) {
			return ReleaseTrackingResult::failed( 'branch_switch_unavailable', 'Booster could not verify the switch to Branch.' );
		}

		try {
			$lock_token = $this->updater_lock->try_acquire_without_reclaim( 'return_to_branch' );
		} catch ( Throwable ) {
			return ReleaseTrackingResult::failed( 'branch_switch_unavailable', 'Booster could not verify the switch to Branch.' );
		}
		if ( null === $lock_token ) {
			return ReleaseTrackingResult::failed( DeploymentOutcome::CODE_LOCK_UNAVAILABLE, 'The WordPress package updater lock is occupied.' );
		}

		$deployed     = false;
		$transitioned = false;
		try {
			if ( $this->updater_lock->current_token() !== $lock_token ) {
				return ReleaseTrackingResult::failed( 'branch_switch_unavailable', 'Booster could not verify the switch to Branch.' );
			}

			if ( null === $confirmed_return ) {
				$preview = $this->resolve_and_preview_branch( $type, $identifier, $package, (string) $package->get_branch(), false );
				if ( ! $preview['successful'] ) {
					return $this->return_failure_result( $preview['code'] );
				}
				if ( 'older' === ( $preview['relationship'] ?? '' ) ) {
					return ReleaseTrackingResult::failed( DeploymentOutcome::CODE_DOWNGRADE_BLOCKED, 'The branch build is older than the installed version.' );
				}
				$confirmed_return = array(
					'branch'            => $preview['branch'] ?? '',
					'commit'            => $preview['commit'] ?? '',
					'branch_version'    => $preview['branch_version'] ?? '',
					'installed_version' => $preview['installed_version'] ?? '',
					'allow_older'       => false,
				);
			}

			$validated = $this->validate_confirmed_return( $confirmed_return, $package );
			if ( is_string( $validated ) ) {
				return $this->return_failure_result( $validated );
			}

			if ( ! $this->registrar->admit_return_to_branch( $type, $identifier, $lock_token ) ) {
				return ReleaseTrackingResult::failed( 'branch_switch_unavailable', 'Booster could not verify the switch to Branch.' );
			}

			$outcome = $this->execute_confirmed_return(
				$type,
				$identifier,
				$expected_source_revision,
				$package,
				$adoption_token,
				$lock_token,
				$validated
			);
			if ( 'deployed' !== $outcome ) {
				return $this->return_failure_result( $outcome );
			}
			$deployed = true;

			if ( $this->updater_lock->current_token() !== $lock_token ) {
				return ReleaseTrackingResult::failed( 'management_state_uncertain', 'Booster could not confirm the final installation or management state.' );
			}

			try {
				$this->store->require_transition_ready();
				$transitioned = $this->store->transition(
					$type,
					$identifier,
					PackageSource::RELEASE_ASSET,
					$expected_source_revision,
					PackageSource::BRANCH,
					null,
					function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
					$adoption_token,
					$validated['branch']
				);
			} catch ( Throwable ) {
				$transitioned = false;
			}
			if ( ! $transitioned ) {
				return ReleaseTrackingResult::failed( 'management_state_uncertain', 'Booster could not confirm the final installation or management state.' );
			}
		} catch ( Throwable ) {
			return ReleaseTrackingResult::failed(
				$deployed ? 'management_state_uncertain' : 'branch_switch_unavailable',
				$deployed
					? 'Booster could not confirm the final installation or management state.'
					: 'Booster could not verify the switch to Branch.'
			);
		} finally {
			$this->registrar->withdraw_return_to_branch( $type, $identifier );
			try {
				if ( ! $this->updater_lock->release( $lock_token ) ) {
					BoosterLogger::log( 'Managed release mutation lock could not be released.' );
				}
			} catch ( Throwable $failure ) {
				BoosterLogger::log_exception( 'Managed release mutation lock release failed.', $failure );
			}
		}

		try {
			( $this->invalidate_native )( $type );
		// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The committed source transition is authoritative; cache cleanup is best effort.
		} catch ( Throwable ) {
		}
		try {
			if ( 'plugin' === $type && function_exists( 'wp_clean_plugins_cache' ) ) {
				wp_clean_plugins_cache( true );
			} elseif ( 'theme' === $type && function_exists( 'wp_clean_themes_cache' ) ) {
				wp_clean_themes_cache( true );
			}
		// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The committed source transition is authoritative; WordPress package cache cleanup is best effort.
		} catch ( Throwable ) {
		}

		return ReleaseTrackingResult::succeeded( 'branch_restored', 'Branch-based package management is restored.' );
	}

	private function recheck_return_package( string $type, string $identifier, int $expected_source_revision, Package $authorized_package ): ?Package {
		try {
			$live = $this->package( $type, $identifier );
		} catch ( Throwable ) {
			return null;
		}
		$authorized_token = \RAN\AdoptionIdentity::of( $authorized_package );
		$live_token       = \RAN\AdoptionIdentity::of( $live );
		if ( null === $authorized_token
			|| null === $live_token
			|| ! hash_equals( $authorized_token, $live_token )
			|| PackageSource::RELEASE_ASSET !== $live->get_source()
			|| $expected_source_revision !== $live->get_source_revision() ) {
			return null;
		}

		return $live;
	}

	private function return_preflight_blocker( string $type, string $identifier, int $expected_source_revision, Package $package ): string {
		if ( PackageSource::RELEASE_ASSET !== $package->get_source() || $expected_source_revision !== $package->get_source_revision() ) {
			return 'source_changed';
		}
		if ( PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true ) ) {
			return DeploymentOutcome::CODE_SOURCE_PAUSED;
		}
		if ( PackageMutationGuard::file_mods_disabled() ) {
			return 'policy_forced_off';
		}
		if ( DeploymentPolicy::DISABLED === $package->get_deployment_policy() ) {
			return 'policy_disabled';
		}
		$slug = (string) $package->get_slug();
		if ( PackageMutationGuard::is_booster_folder( $type, $slug ) || PackageMutationGuard::is_booster_plugin_file( $identifier ) ) {
			return 'forbidden';
		}
		if ( ! PackageDirectory::is_valid_name( $slug ) ) {
			return 'invalid_request';
		}
		if ( 'plugin' === $type && ! str_contains( $identifier, '/' ) ) {
			return DeploymentOutcome::CODE_PACKAGE_SINGLE_FILE_UNSUPPORTED;
		}
		try {
			if ( $this->registrar->has_unresolved_attempt( $type, $identifier ) ) {
				return 'operation_in_progress';
			}
		} catch ( Throwable ) {
			return 'branch_switch_unavailable';
		}
		$provider_code = $package->get_provider_code();
		$stored_repo   = (string) $package->get_provider_repository_id();
		if ( null === $provider_code || '' === $provider_code || '' === $stored_repo ) {
			return 'provider_unavailable';
		}
		try {
			$code = ProviderCode::parse( $provider_code );
			$this->providers->get( $code );
			$meta = $this->providers->metadata()[ $code->value ] ?? null;
			if ( null === $meta || $meta->archive_api_version < 2 ) {
				return 'provider_unavailable';
			}
		} catch ( Throwable ) {
			return 'provider_unavailable';
		}

		return '';
	}

	/**
	 * @return array{
	 *   successful: bool,
	 *   code: string,
	 *   branch?: string,
	 *   commit?: string,
	 *   branch_version?: string,
	 *   installed_version?: string,
	 *   relationship?: 'newer'|'same'|'older',
	 *   rate_limit?: array{provider:string,retry_at:int|null},
	 *   rate_limited_provider?: string
	 * }
	 */
	private function resolve_and_preview_branch(
		string $type,
		string $identifier,
		Package $package,
		string $target_branch,
		bool $allow_public_lookup_profile
	): array {
		$provider_code_str = (string) $package->get_provider_code();
		$stored_repo_id    = (string) $package->get_provider_repository_id();
		$slug              = (string) $package->get_slug();
		$installed_version = trim( $package->get_version() );
		if ( '' === $installed_version ) {
			return array(
				'successful' => false,
				'code'       => 'version_comparison_unavailable',
			);
		}

		$trimmed_branch = trim( $target_branch );
		if ( '' !== $trimmed_branch ) {
			if ( ! GitReferenceSyntax::is_valid_named_reference( $trimmed_branch ) ) {
				return array(
					'successful' => false,
					'code'       => 'invalid_branch',
				);
			}
			try {
				CredentialShapedRef::assert_safe( $trimmed_branch );
			} catch ( CredentialShapedRef ) {
				return array(
					'successful' => false,
					'code'       => 'invalid_branch',
				);
			}
		}

		$subdirectory = null;
		$raw_subdir   = $package->get_subdirectory();
		if ( is_string( $raw_subdir ) && '' !== trim( $raw_subdir ) ) {
			try {
				$subdirectory = PackageDirectory::normalize( $raw_subdir );
			} catch ( InvalidArgumentException ) {
				return array(
					'successful' => false,
					'code'       => 'invalid_request',
				);
			}
		}

		try {
			$provider_code = ProviderCode::parse( $provider_code_str );
			$provider      = $this->providers->get( $provider_code );
		} catch ( Throwable ) {
			return array(
				'successful' => false,
				'code'       => 'provider_unavailable',
			);
		}

		$repositories = $allow_public_lookup_profile
			? $this->release_browser_repositories( $package )
			: array( $package->get_repository()->reference );
		if ( array() === $repositories ) {
			return array(
				'successful' => false,
				'code'       => DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_UNAVAILABLE,
			);
		}

		$maximum_artifact_bytes = PackageArtifactLimit::resolve();
		$last_failure           = array(
			'successful' => false,
			'code'       => 'unable_to_check',
		);

		foreach ( $repositories as $repository ) {
			if ( $repository->private && null === $repository->credential_id ) {
				return array(
					'successful' => false,
					'code'       => DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_UNAVAILABLE,
				);
			}
			$branch = $trimmed_branch;
			if ( '' === $branch ) {
				try {
					$descriptor = $provider->resolve_repository(
						new RepositoryLookupRequest(
							$repository->locator,
							$repository->credential_id,
							! $repository->private
						)
					);
				} catch ( Throwable $failure ) {
					$last_failure = $this->branch_preview_provider_failure( $failure, $repository, $provider_code->value );
					continue;
				}
				if ( ! hash_equals( $stored_repo_id, $descriptor->provider_repository_id ) ) {
					return array(
						'successful' => false,
						'code'       => DeploymentOutcome::CODE_PROVIDER_REPOSITORY_CHANGED,
					);
				}
				$branch = trim( $descriptor->default_branch );
				if ( ! GitReferenceSyntax::is_valid_named_reference( $branch ) ) {
					return array(
						'successful' => false,
						'code'       => 'invalid_branch',
					);
				}
				try {
					CredentialShapedRef::assert_safe( $branch );
				} catch ( CredentialShapedRef ) {
					return array(
						'successful' => false,
						'code'       => 'invalid_branch',
					);
				}
			}

			$declaration = new BranchDeploymentDeclaration(
				'return-preview',
				$type,
				$slug,
				$repository->locator,
				$stored_repo_id,
				$branch,
				null,
				'update',
				$subdirectory,
				$identifier
			);

			$captured_provider_failure = null;
			$artifact                  = null;
			try {
				$prepared = AdmittedBranchHostAdapter::prepare_validated_archive(
					$this->providers,
					$provider_code,
					new ArchiveRequest( $repository, $branch ),
					$declaration,
					$maximum_artifact_bytes,
					array(
						'operation' => 'return_to_branch_preview',
						'provider'  => $provider_code->value,
					),
					static function ( Throwable $failure ) use ( &$captured_provider_failure ): never {
						$captured_provider_failure = $failure;
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Only the closed outcome code is transported.
						throw new AdmittedBranchStageFailure( DeploymentOutcome::from_provider_failure( $failure )->get_code() );
					},
					false
				);
				$artifact = $prepared['artifact'];
			} catch ( AdmittedBranchStageFailure $stage ) {
				if ( null !== $captured_provider_failure ) {
					$last_failure = $this->branch_preview_provider_failure( $captured_provider_failure, $repository, $provider_code->value );
					continue;
				}

				return array(
					'successful' => false,
					'code'       => $stage->outcome_code,
				);
			} catch ( Throwable ) {
				return array(
					'successful' => false,
					'code'       => 'unable_to_check',
				);
			}

			$cleanup_failed = false;
			try {
				$resolved_ref   = $artifact->resolved_ref();
				$branch_version = $artifact->expected_version();
			} finally {
				try {
					$artifact->cleanup();
				} catch ( Throwable ) {
					$cleanup_failed = true;
				}
			}
			if ( $cleanup_failed ) {
				return array(
					'successful' => false,
					'code'       => DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED,
				);
			}
			if ( 1 !== preg_match( '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $resolved_ref ) ) {
				return array(
					'successful' => false,
					'code'       => DeploymentOutcome::CODE_ARCHIVE_REVISION_INVALID,
				);
			}

			$cmp          = version_compare( $branch_version, $installed_version );
			$relationship = $cmp > 0 ? 'newer' : ( $cmp < 0 ? 'older' : 'same' );

			return array(
				'successful'        => true,
				'code'              => 'ready',
				'branch'            => $branch,
				'commit'            => $resolved_ref,
				'branch_version'    => $branch_version,
				'installed_version' => $installed_version,
				'relationship'      => $relationship,
			);
		}

		return $last_failure;
	}

	/**
	 * @return array{successful:false,code:string,rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string}
	 */
	private function branch_preview_provider_failure( Throwable $failure, RepositoryReference $repository, string $provider ): array {
		$code       = DeploymentOutcome::from_provider_failure( $failure )->get_code();
		$rate_limit = ProviderFailure::from_throwable( $failure )?->rate_limit( $this->providers->metadata()[ $provider ]->label ?? '', time() );
		$result     = array(
			'successful' => false,
			'code'       => null !== $rate_limit ? 'rate_limited' : $code,
		);
		if ( null !== $rate_limit ) {
			$result['rate_limit'] = $rate_limit;
			if ( ! $repository->private && null === $repository->credential_id ) {
				$result['rate_limited_provider'] = $provider;
			}
		}

		return $result;
	}

	/**
	 * @param array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool} $confirmed_return
	 * @return array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool}|string
	 */
	private function validate_confirmed_return( array $confirmed_return, Package $package ): array|string {
		$branch            = trim( $confirmed_return['branch'] );
		$commit            = $confirmed_return['commit'];
		$branch_version    = $confirmed_return['branch_version'];
		$installed_version = $confirmed_return['installed_version'];
		$allow_older       = $confirmed_return['allow_older'];

		if ( ! GitReferenceSyntax::is_valid_named_reference( $branch ) ) {
			return 'invalid_branch';
		}
		try {
			CredentialShapedRef::assert_safe( $branch );
		} catch ( CredentialShapedRef ) {
			return 'invalid_branch';
		}
		if ( 1 !== preg_match( '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $commit )
			|| '' === $branch_version || strlen( $branch_version ) > 64
			|| '' === $installed_version || strlen( $installed_version ) > 64 ) {
			return 'branch_selection_changed';
		}
		if ( ! hash_equals( $installed_version, $package->get_version() ) ) {
			return 'branch_selection_changed';
		}
		if ( ! $allow_older && version_compare( $branch_version, $installed_version, '<' ) ) {
			return DeploymentOutcome::CODE_DOWNGRADE_BLOCKED;
		}

		return array(
			'branch'            => $branch,
			'commit'            => $commit,
			'branch_version'    => $branch_version,
			'installed_version' => $installed_version,
			'allow_older'       => $allow_older,
		);
	}

	/**
	 * @param array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool} $confirmed
	 */
	private function execute_confirmed_return(
		string $type,
		string $identifier,
		int $expected_source_revision,
		Package $package,
		string $adoption_token,
		string $lock_token,
		array $confirmed
	): string {
		$provider_code_str      = (string) $package->get_provider_code();
		$provider_code          = ProviderCode::parse( $provider_code_str );
		$stored_repo_id         = (string) $package->get_provider_repository_id();
		$slug                   = (string) $package->get_slug();
		$reference              = $package->get_repository()->reference;
		$raw_subdir             = $package->get_subdirectory();
		$subdirectory           = is_string( $raw_subdir ) && '' !== trim( $raw_subdir ) ? PackageDirectory::normalize( $raw_subdir ) : null;
		$maximum_artifact_bytes = PackageArtifactLimit::resolve();

		$declaration = new BranchDeploymentDeclaration(
			'return-' . $expected_source_revision,
			$type,
			$slug,
			$reference->locator,
			$stored_repo_id,
			$confirmed['branch'],
			null,
			'update',
			$subdirectory,
			$identifier,
			// Double defense-in-depth: declaration selected_commit is set ONLY when operator confirmed downgrade.
			selected_commit: $confirmed['allow_older'] ? $confirmed['commit'] : null
		);

		$journal = new class() implements AdmittedAttemptJournal {
			private bool $fenced = false;
			public function record_resolved_ref( string $ref ): void {
				unset( $ref );
			}
			public function mark_mutation_started(): void {
				$this->fenced = true;
			}
			public function finish( string $code ): void {
				unset( $code );
			}
			public function fenced(): bool {
				return $this->fenced;
			}
		};

		$archives = new class( $this->providers, $provider_code, $reference, $confirmed, $maximum_artifact_bytes ) implements AdmittedArchiveSource {
			private ?\RAN\RepositoryProvider\PreparedArchive $provider_archive = null;

			/** @param array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool} $confirmed */
			public function __construct(
				private readonly ProviderRegistry $providers,
				private readonly ProviderCode $provider_code,
				private readonly RepositoryReference $reference,
				private readonly array $confirmed,
				private readonly int $maximum_artifact_bytes
			) {}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterfaceAfterLastUsed -- AdmittedArchiveSource requires the baseline parameter.
			public function prepare( BranchDeploymentDeclaration $deployment, ?array $baseline ): AdmittedBranchArtifact {
				// Step 3 execution uses strictly the package's own repository reference and pins the exact confirmed commit.
				$prepared               = AdmittedBranchHostAdapter::prepare_validated_archive(
					$this->providers,
					$this->provider_code,
					new ArchiveRequest( $this->reference, $this->confirmed['commit'], null, selected_commit: $this->confirmed['commit'] ),
					$deployment,
					$this->maximum_artifact_bytes,
					array(
						'operation' => 'return_to_branch',
						'provider'  => $this->provider_code->value,
					),
					null,
					true
				);
				$this->provider_archive = $prepared['provider_archive'];
				$artifact               = $prepared['artifact'];

				if ( ! hash_equals( $this->confirmed['commit'], $artifact->resolved_ref() ) ) {
					$this->cleanup_on_mismatch( $artifact );
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed outcome code.
					throw new AdmittedBranchStageFailure( DeploymentOutcome::CODE_ARCHIVE_REVISION_INVALID );
				}
				if ( ! hash_equals( $this->confirmed['branch_version'], $artifact->expected_version() ) ) {
					$this->cleanup_on_mismatch( $artifact );
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed outcome code.
					throw new AdmittedBranchStageFailure( 'branch_selection_changed' );
				}

				return $artifact;
			}

			public function verify_current_head(): void {
				if ( null === $this->provider_archive ) {
					return;
				}
				try {
					$this->provider_archive->verify_current_head();
				} catch ( AdmittedBranchStageFailure $failure ) {
					throw $failure;
				} catch ( Throwable $failure ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed outcome code.
					throw new AdmittedBranchStageFailure( DeploymentOutcome::from_provider_failure( $failure )->get_code() );
				}
			}

			private function cleanup_on_mismatch( PreparedArchive $artifact ): void {
				try {
					$artifact->cleanup();
				} catch ( Throwable ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed outcome code.
					throw new AdmittedBranchStageFailure( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED );
				}
			}
		};

		$target_facts = new class(
			$this->plugins,
			$this->themes,
			$this->registrar,
			$this->updater_lock,
			$this->maintenance_path,
			$type,
			$identifier,
			$expected_source_revision,
			$adoption_token,
			$lock_token,
			$package,
			$confirmed['installed_version']
		) implements AdmittedTargetFacts {
			public function __construct(
				private readonly PluginRepository $plugins,
				private readonly ThemeRepository $themes,
				private readonly ManagedReleaseTargetRegistrar $registrar,
				private readonly WordPressUpdaterLock $updater_lock,
				private readonly string $maintenance_path,
				private readonly string $type,
				private readonly string $identifier,
				private readonly int $expected_source_revision,
				private readonly string $adoption_token,
				private readonly string $lock_token,
				private readonly Package $snapshot,
				private readonly string $confirmed_installed_version
			) {}

			public function target_directory( BranchDeploymentDeclaration $deployment ): string {
				$root = 'plugin' === $deployment->package_type ? WP_PLUGIN_DIR : get_theme_root( $deployment->installed_identifier ?? $deployment->slug );
				return rtrim( $root, '/\\' ) . '/' . $deployment->slug;
			}

			public function assert_mutation_allowed(): void {
				PackageMutationGuard::assert_filesystem_mutation_allowed();
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterfaceAfterLastUsed -- AdmittedTargetFacts requires defer_existing for installs.
			public function frozen_target( BranchDeploymentDeclaration $deployment, bool $defer_existing ): array {
				$this->assert_invariants();
				$live = $this->live_package();
				return array( 'identifier' => (string) $live->get_identifier() ) + $this->runtime_state( $live );
			}

			public function maintenance_active(): bool {
				return file_exists( $this->maintenance_path );
			}

			public function recheck_managed( BranchDeploymentDeclaration $deployment ): void {
				unset( $deployment );
				$this->assert_invariants( check_installed_version: false );
			}

			public function installed( BranchDeploymentDeclaration $deployment ): array {
				$known      = $deployment->installed_identifier ?? $this->identifier;
				$installed  = 'plugin' === $deployment->package_type
					? $this->plugins->installed_plugin_from_file( $known )
					: $this->themes->installed_theme_from_stylesheet( $known );
				$identifier = (string) $installed->get_identifier();
				if ( '' === $identifier || ! hash_equals( $known, $identifier ) ) {
					throw new RuntimeException( 'The installed package identity is unavailable.' );
				}

				return array( 'identifier' => $identifier ) + $this->runtime_state( $installed );
			}

			public function baseline_now( BranchDeploymentDeclaration $deployment, array $baseline ): ?array {
				try {
					$current = 'plugin' === $deployment->package_type
						? $this->plugins->installed_plugin_from_file( $baseline['identifier'] )
						: $this->themes->installed_theme_from_stylesheet( $baseline['identifier'] );
					return array( 'identifier' => (string) $current->get_identifier() ) + $this->runtime_state( $current );
				} catch ( Throwable ) {
					return null;
				}
			}

			public function adopt( BranchDeploymentDeclaration $deployment ): bool {
				unset( $deployment );
				return false;
			}

			private function assert_invariants( bool $check_installed_version = true ): void {
				if ( $this->updater_lock->current_token() !== $this->lock_token ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed outcome code.
					throw new AdmittedBranchStageFailure( DeploymentOutcome::CODE_LOCK_UNAVAILABLE );
				}
				if ( PackageMutationGuard::file_mods_disabled() ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed outcome code.
					throw new AdmittedBranchStageFailure( 'policy_forced_off' );
				}
				if ( PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed outcome code.
					throw new AdmittedBranchStageFailure( DeploymentOutcome::CODE_SOURCE_PAUSED );
				}
				if ( null !== $this->registrar->target( $this->type, $this->identifier ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed outcome code.
					throw new AdmittedBranchStageFailure( 'branch_switch_unavailable' );
				}
				if ( $this->registrar->has_unresolved_attempt( $this->type, $this->identifier ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed outcome code.
					throw new AdmittedBranchStageFailure( 'operation_in_progress' );
				}
				try {
					$live = $this->live_package();
				} catch ( Throwable ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed outcome code.
					throw new AdmittedBranchStageFailure( 'source_changed' );
				}
				if ( DeploymentPolicy::DISABLED === $live->get_deployment_policy() ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed outcome code.
					throw new AdmittedBranchStageFailure( 'policy_disabled' );
				}
				if ( PackageMutationGuard::is_booster_folder( $this->type, (string) $live->get_slug() ) || PackageMutationGuard::is_booster_plugin_file( $this->identifier ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed outcome code.
					throw new AdmittedBranchStageFailure( 'forbidden' );
				}
				if ( PackageSource::RELEASE_ASSET !== $live->get_source()
					|| $this->expected_source_revision !== $live->get_source_revision()
					|| \RAN\AdoptionIdentity::of( $live ) !== $this->adoption_token
					|| $live->get_provider_code() !== $this->snapshot->get_provider_code()
					|| ! hash_equals( (string) $live->get_provider_repository_id(), (string) $this->snapshot->get_provider_repository_id() )
					|| ! hash_equals( (string) $live->get_repository(), (string) $this->snapshot->get_repository() )
					|| ! hash_equals( $live->get_credential_id(), $this->snapshot->get_credential_id() )
					|| ! hash_equals( (string) $live->get_subdirectory(), (string) $this->snapshot->get_subdirectory() )
					|| (bool) $live->get_private() !== (bool) $this->snapshot->get_private()
					|| ! hash_equals( (string) $live->get_slug(), (string) $this->snapshot->get_slug() ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed outcome code.
					throw new AdmittedBranchStageFailure( 'source_changed' );
				}
				if ( $check_installed_version && ! hash_equals( $this->confirmed_installed_version, $live->get_version() ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed outcome code.
					throw new AdmittedBranchStageFailure( 'branch_selection_changed' );
				}
			}

			private function live_package(): Package {
				return 'plugin' === $this->type
					? $this->plugins->booster_plugin_from_file( $this->identifier )
					: $this->themes->booster_theme_from_stylesheet( $this->identifier );
			}

			/** @return array{version:string,active:bool} */
			private function runtime_state( Package $package ): array {
				$identifier = (string) $package->get_identifier();
				$active     = $package instanceof \RAN\Plugin
					? in_array( $identifier, (array) get_option( 'active_plugins', array() ), true )
					: in_array( $identifier, array( (string) get_option( 'stylesheet', '' ), (string) get_option( 'template', '' ) ), true );

				return array(
					'version' => $package->get_version(),
					'active'  => $active,
				);
			}
		};

		$executor = new class( $this->branch_executor ) implements AdmittedPackageExecutor {
			public function __construct( private readonly WordPressCorePackageExecutor $executor ) {}

			public function preflight( BranchDeploymentDeclaration $deployment, AdmittedBranchArtifact $artifact ): void {
				unset( $deployment );
				if ( ! $artifact instanceof PreparedArchive ) {
					throw new RuntimeException( 'The admitted branch artifact is not a prepared package archive.' );
				}
				$artifact->assert_unchanged();
			}

			public function execute( BranchDeploymentDeclaration $deployment, ?array $baseline, AdmittedBranchArtifact $artifact ): CorePackageExecutionResult {
				if ( ! $artifact instanceof PreparedArchive ) {
					throw new RuntimeException( 'The admitted branch artifact is not a prepared package archive.' );
				}
				if ( null === $baseline ) {
					throw new RuntimeException( 'The managed package baseline is unavailable.' );
				}

				return 'plugin' === $deployment->package_type
					? $this->executor->update_plugin( $artifact, $deployment->slug, $deployment->subdirectory, $baseline['identifier'] )
					: $this->executor->update_theme( $artifact, $deployment->slug, $deployment->subdirectory, $baseline['identifier'] );
			}
		};

		$lock = new class( $this->updater_lock, $lock_token ) implements MutationLock {
			public function __construct(
				private readonly WordPressUpdaterLock $updater_lock,
				private readonly string $lock_token
			) {}

			public function run( callable $operation ): mixed {
				if ( $this->updater_lock->current_token() !== $this->lock_token ) {
					throw new BranchDeploymentLockStorageFailure( 'The WordPress updater lock ownership was lost.' );
				}

				return $operation();
			}
		};

		try {
			$branches = BranchUpdater::for_admitted_attempt(
				$declaration,
				$journal,
				$archives,
				$target_facts,
				$executor,
				$lock
			);
			$outcome  = 'plugin' === $type
				? $branches->plugin( $reference->locator, $stored_repo_id, $confirmed['branch'], plugin_file: $identifier, subdirectory: $subdirectory )->deploy()
				: $branches->theme( $reference->locator, $stored_repo_id, $confirmed['branch'], $identifier, $subdirectory )->deploy();
		} catch ( Throwable ) {
			return $journal->fenced() ? 'management_state_uncertain' : 'branch_switch_unavailable';
		}

		if ( 'deployed' === $outcome ) {
			return 'deployed';
		}

		return match ( $outcome ) {
			'interrupted', 'restoration_uncertain', 'maintenance_remaining', 'installed_version_mismatch', 'activation_state_changed', 'persistence_uncertain' => 'management_state_uncertain',
			'upgrader_failed' => 'wordpress_failed',
			'provider_rate_limited' => 'rate_limited',
			'deployment_file_mods_disabled' => 'policy_forced_off',
			default => $outcome,
		};
	}

	private function return_failure_result( string $code ): ReleaseTrackingResult {
		if ( DeploymentOutcome::CODE_SOURCE_PAUSED === $code ) {
			return self::source_paused();
		}

		$message = match ( $code ) {
			'source_changed' => self::SOURCE_CHANGED_MESSAGE,
			'policy_forced_off' => 'Updates are turned off by this site configuration.',
			'policy_disabled' => 'Updates are disabled for this package.',
			DeploymentOutcome::CODE_LOCK_UNAVAILABLE => 'The WordPress package updater lock is occupied.',
			DeploymentOutcome::CODE_DOWNGRADE_BLOCKED => 'The branch build is older than the installed version.',
			'management_state_uncertain' => 'Booster could not confirm the final installation or management state.',
			'operation_in_progress' => 'Another deployment is still running or needs attention.',
			'invalid_branch' => 'The target branch name is invalid.',
			'branch_selection_changed' => 'The branch build or installed version changed after confirmation.',
			'provider_unavailable' => 'The Git provider or branch archive support is unavailable.',
			'forbidden' => 'The package source could not be changed.',
			default => 'Booster could not switch this package to Branch.',
		};

		return ReleaseTrackingResult::failed( $code, $message );
	}

	/**
	 * @param callable(): bool $mutation
	 * @return bool|ManagedReleaseSubdirectoryNotSupported|'lock_unavailable'|null
	 */
	private function mutate_with_updater_lock( callable $mutation ): bool|ManagedReleaseSubdirectoryNotSupported|string|null {
		try {
			$token = $this->updater_lock->try_acquire_without_reclaim();
		} catch ( Throwable ) {
			return null;
		}
		if ( null === $token ) {
			return DeploymentOutcome::CODE_LOCK_UNAVAILABLE;
		}

		try {
			if ( $this->updater_lock->current_token() !== $token ) {
				return null;
			}

			return $mutation();
		} catch ( ManagedReleaseSubdirectoryNotSupported $failure ) {
			return $failure;
		} catch ( Throwable ) {
			return null;
		} finally {
			try {
				if ( ! $this->updater_lock->release( $token ) ) {
					BoosterLogger::log( 'Managed release mutation lock could not be released.' );
				}
			} catch ( Throwable $failure ) {
				BoosterLogger::log_exception( 'Managed release mutation lock release failed.', $failure );
			}
		}
	}


	private function package( string $type, string $identifier ): Package {
		if ( 'plugin' === $type ) {
			return $this->plugins->booster_plugin_from_file( $identifier );
		}
		if ( 'theme' === $type ) {
			return $this->themes->booster_theme_from_stylesheet( $identifier );
		}

		throw new InvalidArgumentException( 'The release tracking package type is invalid.' );
	}

	private function eligibility( string $type, string $identifier, Package $package ): ReleaseTrackingEligibility {
		$parts = explode( '/', $identifier );
		if ( $identifier !== (string) $package->get_identifier()
			|| ( 'plugin' === $type && ( 2 !== count( $parts ) || strlen( $identifier ) > 255 || ! preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,99}\.php\z/D', $parts[1] ) ) )
			|| ( 'theme' === $type && 1 !== count( $parts ) )
			|| ! PackageDirectory::is_valid_name( $parts[0] ) ) {
			return new ReleaseTrackingEligibility( ReleaseTrackingEligibility::INVALID_PACKAGE_IDENTITY );
		}
		if ( ! $this->release_source_supported( $package ) ) {
			return new ReleaseTrackingEligibility( ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED );
		}
		$provider_code = $package->get_provider_code();
		if ( null === $provider_code ) {
			return new ReleaseTrackingEligibility( ReleaseTrackingEligibility::UNSUPPORTED_PROVIDER );
		}
		try {
			$metadata       = $this->providers->require_capability( $provider_code, RepositoryReleaseMetadata::class );
			$native_targets = $this->providers->require_capability( $provider_code, RepositoryReleaseNativeTargets::class );
			$expected       = $metadata->expected_update_uri( $package->get_repository()->reference );
		} catch ( UnsupportedProviderCapability | UnknownProvider ) {
			return new ReleaseTrackingEligibility( ReleaseTrackingEligibility::UNSUPPORTED_PROVIDER );
		} catch ( Throwable ) {
			return new ReleaseTrackingEligibility( ReleaseTrackingEligibility::INVALID_REPOSITORY );
		}
		$repository = (string) $package->get_repository();
		if ( '' === $expected ) {
			return new ReleaseTrackingEligibility( ReleaseTrackingEligibility::INVALID_REPOSITORY );
		}
		if ( 'theme' === $type ) {
			if ( $identifier !== (string) $package->get_slug() ) {
				return new ReleaseTrackingEligibility( ReleaseTrackingEligibility::INVALID_PACKAGE_IDENTITY );
			}
			$package_root = $identifier;
		} else {
			$package_root = $parts[0];
		}

		if ( $this->metadata_eligibility_overridden && ( $this->metadata_eligible )() ) {
			return $this->eligible_or_self_managed_target( $type, $identifier, $package, $expected, $package_root, $native_targets );
		}
		$update_uri = $this->update_uri( $type, $identifier );
		if ( '' === $update_uri ) {
			return new ReleaseTrackingEligibility( ReleaseTrackingEligibility::MISSING_UPDATE_URI, $expected, $package_root );
		}
		if ( ! hash_equals( $expected, $update_uri ) || ! ( $this->metadata_eligible )() ) {
			return new ReleaseTrackingEligibility( ReleaseTrackingEligibility::MISMATCHED_UPDATE_URI, $expected, $package_root );
		}

		return $this->eligible_or_self_managed_target( $type, $identifier, $package, $expected, $package_root, $native_targets );
	}

	private function eligible_or_self_managed_target(
		string $type,
		string $identifier,
		Package $package,
		string $expected_update_uri,
		string $package_root,
		RepositoryReleaseNativeTargets $native_targets
	): ReleaseTrackingEligibility {
		$target_identity = ManagedReleaseTargetRegistrar::target_identity( $type, $identifier );
		if ( PackageSource::BRANCH === $package->get_source()
			&& ( $this->registrar->has_reserved_core_self_update_target( $type, $target_identity )
				|| $this->has_registered_target( $native_targets, $type, $target_identity ) ) ) {
			return new ReleaseTrackingEligibility(
				ReleaseTrackingEligibility::TARGET_ALREADY_USES_RAN_UPDATER,
				$expected_update_uri,
				$package_root
			);
		}

		return new ReleaseTrackingEligibility(
			ReleaseTrackingEligibility::ELIGIBLE,
			$expected_update_uri,
			$package_root
		);
	}

	private function has_registered_target( RepositoryReleaseNativeTargets $native_targets, string $type, string $identity ): bool {
		try {
			return $native_targets->has_registered_native_target( $type, $identity );
		} catch ( Throwable ) {
			return false;
		}
	}

	private function release_source_supported( Package $package ): bool {
		return null === $package->get_subdirectory();
	}

	private function release_source_available( string $type, Package $package ): ?bool {
		try {
			$assessment = $this->source_guard->assess(
				(string) $package->get_provider_code(),
				(string) $package->get_provider_repository_id(),
				'plugin' === $type ? 1 : 2,
				(string) $package->get_identifier(),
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

	private static function source_paused(): ReleaseTrackingResult {
		BoosterLogger::log(
			'release operation refused',
			array(
				'event'        => 'release_operation_refused',
				'outcome_code' => DeploymentOutcome::CODE_SOURCE_PAUSED,
			)
		);

		return ReleaseTrackingResult::failed( DeploymentOutcome::CODE_SOURCE_PAUSED, 'Updates are paused by a site setting.' );
	}

	private function subdirectory_not_supported(): ReleaseTrackingResult {
		return ReleaseTrackingResult::failed(
			ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED,
			self::SUBDIRECTORY_MESSAGE
		);
	}

	private function update_uri( string $type, string $identifier ): string {
		if ( ! function_exists( 'get_file_data' ) ) {
			return '';
		}
		$root = 'plugin' === $type
			? ( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '' )
			// A theme in a secondary registered directory lives under its own root.
			: ( function_exists( 'get_theme_root' ) ? get_theme_root( $identifier ) : '' );
		$file = 'plugin' === $type
			? trailingslashit( $root ) . $identifier
			: trailingslashit( $root ) . $identifier . '/style.css';
		if ( '' === $root || ! is_file( $file ) ) {
			return '';
		}
		$data       = get_file_data( $file, array( 'UpdateURI' => 'Update URI' ) );
		$update_uri = is_string( $data['UpdateURI'] ?? null )
			? rtrim( $data['UpdateURI'], '/' )
			: '';

		return $update_uri;
	}

	private function header_file( string $type, string $identifier ): string {
		return 'theme' === $type ? 'style.css' : basename( $identifier );
	}

	private function branch_preflight(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $channel,
		Package $package,
		ReleaseTrackingEligibility $eligibility,
		bool $allow_public_lookup_profile = true
	): ?ReleaseTrackingPreflight {
		if ( PackageSource::BRANCH !== $package->get_source()
			|| $expected_source_revision !== $package->get_source_revision()
			|| ! $eligibility->eligible() ) {
			return null;
		}

		return $this->provider_preflight(
			$type,
			$package,
			$eligibility->package_root(),
			$this->header_file( $type, $identifier ),
			$channel,
			$allow_public_lookup_profile
		);
	}

	private function provider_preflight(
		string $type,
		Package $package,
		string $package_root,
		string $header_file,
		string $channel,
		bool $allow_public_lookup_profile = true
	): ReleaseTrackingPreflight {
		$provider_code = $package->get_provider_code();
		if ( null === $provider_code ) {
			return new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $package_root, reason_code: 'provider_unavailable' );
		}

		try {
			$this->providers->require_capability( $provider_code, RepositoryReleaseNativeTargets::class );
			$listing      = $this->providers->require_capability( $provider_code, RepositoryReleaseCandidateListing::class );
			$inspector    = $this->providers->require_capability( $provider_code, RepositoryReleaseInspector::class );
			$metadata     = $this->providers->require_capability( $provider_code, RepositoryReleaseMetadata::class );
			$repositories = $allow_public_lookup_profile
				? $this->release_browser_repositories( $package )
				: array( $package->get_repository()->reference );
			foreach ( $repositories as $repository ) {
				try {
					return $this->repository_preflight( $type, $repository, $package_root, $header_file, $channel, $package, $listing, $inspector, $metadata );
				} catch ( RepositoryReleaseReadUnavailable $unavailable ) {
					BoosterLogger::log_provider_failure(
						'release read failed',
						$unavailable,
						array(
							'operation' => 'release_preflight',
							'provider'  => (string) $package->get_provider_code(),
						)
					);
					continue;
				}
			}

			return new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $package_root, reason_code: 'provider_unavailable' );
		} catch ( Throwable ) {
			return new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $package_root, reason_code: 'provider_unavailable' );
		}
	}

	private function repository_preflight(
		string $type,
		RepositoryReference $repository,
		string $package_root,
		string $header_file,
		string $channel,
		Package $package,
		RepositoryReleaseCandidateListing $listing,
		RepositoryReleaseInspector $inspector,
		RepositoryReleaseMetadata $metadata
	): ReleaseTrackingPreflight {
		$candidates = $listing->list_release_candidates( $type, $repository, $channel )->candidates;
		if ( array() === $candidates ) {
			return new ReleaseTrackingPreflight( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $package_root, reason_code: 'no_releases' );
		}

		$inspected = 0;
		$newest    = null;
		$detail    = null;
		// The newest release's layout rejection, kept apart from its display text, which is empty when too long to show.
		$layout = null;
		foreach ( $candidates as $candidate ) {
			if ( 'stable' === $channel && $candidate->prerelease ) {
				return new ReleaseTrackingPreflight( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, $package_root, reason_code: 'invalid_release' );
			}
			++$inspected;

			try {
				$inspection = $inspector->inspect_release(
					$type,
					$repository,
					$candidate->provider_release_id,
					$candidate->tag,
					$channel
				);
			} catch ( RepositoryReleaseInspectionRejected $failure ) {
				if ( RepositoryReleaseInspectionRejected::INCOMPATIBLE === $failure->reason ) {
					// Look past the newest release once, then stop. The newest release is the one named,
					// even when the older one failed differently: it is the release the maintainer last published.
					if ( null === $newest ) {
						$newest = $candidate;
						// The provider's failure reason wins over its legacy detail.
						$detail = null !== $failure->failure && in_array( $failure->failure->reason, ReleaseTrackingPreflight::reason_codes(), true )
							? $failure->failure->reason
							: $failure->detail;
					}
					if ( 2 === $inspected ) {
						return $this->rejected_release_preflight( $package_root, $newest, $detail, $layout );
					}
					continue;
				}

				return new ReleaseTrackingPreflight(
					RepositoryReleaseInspectionRejected::NO_RELEASES === $failure->reason
						? ReleaseTrackingPreflight::RELEASE_UNAVAILABLE
						: ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS,
					$package_root,
					reason_code: RepositoryReleaseInspectionRejected::NO_RELEASES === $failure->reason
						? 'no_releases'
						: 'invalid_release'
				);
			}

			if ( ! hash_equals( $candidate->provider_release_id, $inspection->provider_release_id )
				|| ! hash_equals( $candidate->tag, $inspection->tag )
				|| ! hash_equals( $candidate->version, $inspection->version ) ) {
				// Listing and inspection disagree about which release this is: stop.
				return new ReleaseTrackingPreflight( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, $package_root, reason_code: 'release_identity_mismatch' );
			}
			if ( ! hash_equals( $package_root, $inspection->package_root ) || ! hash_equals( $header_file, $inspection->main_file ) ) {
				// A faithfully identified release built for another folder or main file does not fit this target: look past it as for a provider rejection.
				BoosterLogger::log(
					'release layout mismatch',
					array(
						'event'        => 'release_layout_mismatch',
						'outcome_code' => 'release_identity_mismatch',
					)
				);
				if ( null === $newest ) {
					$newest = $candidate;
					$detail = 'release_identity_mismatch';
					$layout = ReleaseTrackingPreflight::detail( $inspection->package_root . '/' . $inspection->main_file );
				}
				if ( 2 === $inspected ) {
					return $this->rejected_release_preflight( $package_root, $newest, $detail, $layout );
				}
				continue;
			}

			$relationship = class_exists( ReleaseVersion::class ) ? ReleaseVersion::relationship( $inspection->version, $package->get_version() ) : '';
			if ( ! in_array( $relationship, array( 'newer', 'same', 'older' ), true ) ) {
				return new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $package_root );
			}
			$release_url = $metadata->release_details_url( $repository, $inspection->tag );
			if ( '' === $release_url ) {
				throw new InvalidArgumentException( 'The release details URL is unavailable.' );
			}

			return new ReleaseTrackingPreflight(
				ReleaseTrackingPreflight::READY,
				$package_root,
				$inspection->version,
				$release_url,
				$inspection->tag,
				$inspection->version,
				$relationship,
				reason_code: null === $newest ? '' : (
					in_array( $detail, ReleaseTrackingPreflight::reason_codes(), true )
						? $detail : $this->rejected_release_preflight( $package_root, $newest, $detail )->reason_code()
				),
				detail: $newest->version ?? '',
				release_identity: $inspection->provider_release_id
			);
		}

		return $this->rejected_release_preflight( $package_root, $newest, $detail, $layout );
	}

	/**
	 * The provider's own reason for the newest rejection wins when Core knows it. Otherwise the listing's
	 * ZIP count chooses the wording, after inspection has rejected the release. One ZIP means the cause is
	 * inside the archive, which only the provider can name. A newest release built for another folder or
	 * main file is named by the layout its ZIP holds, or by no detail when that layout is too long to show.
	 */
	private function rejected_release_preflight( string $package_root, ?RepositoryReleaseCandidate $newest, ?string $provider_reason, ?string $layout = null ): ReleaseTrackingPreflight {
		if ( null !== $layout ) {
			return new ReleaseTrackingPreflight( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, $package_root, reason_code: 'release_identity_mismatch', detail: $layout );
		}
		$zips = null === $newest ? 1 : count( $newest->expected_asset_names );

		return new ReleaseTrackingPreflight(
			ReleaseTrackingPreflight::RELEASE_UNAVAILABLE,
			$package_root,
			reason_code: match ( true ) {
				'digest_missing' === $provider_reason => 'digest_missing',
				null !== $provider_reason && in_array( $provider_reason, self::EXPLAINED_PROVIDER_REASONS, true ) => $provider_reason,
				0 === $zips => 'package_asset_missing',
				$zips > 1 => 'package_asset_ambiguous',
				default => 'release_incompatible',
			},
			detail: null === $newest ? '' : ReleaseTrackingPreflight::detail( $newest->tag )
		);
	}

	private function configuration_for(
		string $package_root,
		string $header_file,
		string $channel
	): ManagedReleaseConfiguration {
		return new ManagedReleaseConfiguration( $package_root, $header_file, $channel );
	}

	/** @phpstan-assert-if-true 'stable'|'prerelease' $channel */
	private function valid_channel( string $channel ): bool {
		return in_array( $channel, array( 'stable', 'prerelease' ), true );
	}

	private function authorized(
		string $operation,
		string $type,
		string $identifier,
		int $source_revision,
		string $nonce,
		string $channel = ''
	): ?Package {
		try {
			if ( ! RuntimeSupport::current()->allows_managed_operations() || ! ( $this->can_manage )( $type ) ) {
				return null;
			}
			$package = $this->package( $type, $identifier );
			return ( $this->verify_nonce )(
				$nonce,
				$this->nonce_scope( $operation, $type, $identifier, $source_revision, $channel, $package )
			) ? $package : null;
		} catch ( Throwable ) {
			return null;
		}
	}

	private function diagnostic_time( mixed $value ): string {
		return is_int( $value ) && $value > 0 ? gmdate( DATE_ATOM, $value ) : '';
	}

	private function project_candidate_validation(
		string $package_root,
		Package $package,
		?RepositoryReleaseNativeTargetStatus $target_status
	): ?ReleaseTrackingPreflight {

		if ( null === $target_status || '' === $target_status->candidate_code ) {
			return null;
		}

		// The provider reports a candidate that is not newer than the installed version with the generic incompatible code. That is a completed check with nothing to offer, not a rejected release.
		if ( 'github_updater_release_incompatible' === $target_status->candidate_code
			&& in_array( $target_status->version_relationship, array( 'same', 'older' ), true ) ) {
			return null;
		}

		$code = match ( $target_status->candidate_code ) {
			'release_identity_verified' => ReleaseTrackingPreflight::READY,
			'release_version_mismatch' => ReleaseTrackingPreflight::RELEASE_VERSION_MISMATCH,
			'package_header_missing' => ReleaseTrackingPreflight::RELEASE_HEADER_MISSING,
			'package_header_invalid' => ReleaseTrackingPreflight::RELEASE_HEADER_INVALID,
			'package_archive_unreadable' => ReleaseTrackingPreflight::RELEASE_ARCHIVE_UNREADABLE,
			'github_updater_release_incompatible' => ReleaseTrackingPreflight::RELEASE_UNAVAILABLE,
			default => ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS,
		};

		$reason_code = match ( $target_status->candidate_code ) {
			'release_identity_verified' => '',
			'release_version_mismatch',
			'package_header_missing',
			'package_header_invalid',
			'package_archive_unreadable',
			'package_zip_extension_unavailable',
			'package_archive_size_invalid',
			'package_archive_too_large',
			'package_archive_path_unsafe',
			'package_archive_path_duplicate',
			'package_archive_root_invalid',
			'package_archive_entry_duplicate',
			'package_archive_entry_limit',
			'release_version_invalid',
			'package_update_uri_missing',
			'package_update_uri_invalid',
			'package_compatibility_missing',
			'package_compatibility_invalid',

			'package_header_ambiguous' => $target_status->candidate_code,
			'github_updater_release_incompatible' => 'release_incompatible',
			default => 'invalid_release',
		};

		try {
			return new ReleaseTrackingPreflight(
				$code,
				$package_root,
				$target_status->candidate_release_version,
				$this->release_url( $package, $target_status->candidate_release_tag ),
				$target_status->candidate_release_tag,
				$target_status->candidate_package_header_version,
				'' !== $target_status->version_relationship ? $target_status->version_relationship : 'invalid',
				$reason_code
			);
		} catch ( InvalidArgumentException ) {
			return null;
		}
	}

	private function release_url( Package $package, string $tag ): string {
		$provider_code = $package->get_provider_code();
		if ( null === $provider_code ) {
			return '';
		}
		try {
			$metadata = $this->providers->require_capability( $provider_code, RepositoryReleaseMetadata::class );

			return $metadata->release_details_url( $package->get_repository()->reference, $tag );
		} catch ( Throwable ) {
			return '';
		}
	}
}
