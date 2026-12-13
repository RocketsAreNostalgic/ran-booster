<?php
/**
 * Administrator facade over Core-owned release tracking state and transitions.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\AddOn\ReleaseTracking;

use RAN\Internal\AnonymousLookupCooldown;
use RAN\UpdaterSupport\V1\PackageDirectory;
use InvalidArgumentException;
use RAN\Deployment\AdmittedBranchHostAdapter;
use RAN\Deployment\CredentialShapedRef;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Deployment\PackageInstalledAction;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\PackageSourceGate;
use RAN\Admin\CredentialAuthority;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\Admin\ReleaseManagement\SwitchToReleasesCheckStore;
use RAN\Logging\BoosterLogger;
use RAN\Package;
use RAN\PackageArtifactLimit;
use RAN\PackageSource;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\GitReferenceSyntax;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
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
use RAN\WordPress\ReleaseRecheck;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchStageFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentDeclaration;
use RAN\WPBranchUpdater\V1\Runtime\BranchUpdater;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use RuntimeException;
use Throwable;

/**
 * Administrator facade over Core-owned source state and native update runtime.
 *
 * @phpstan-import-type StoredSwitchCheckRecord from SwitchToReleasesCheckStore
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

	/** @var \Closure(string, string): void */
	private \Closure $invalidate_native;

	private bool $invalidate_native_overridden = false;

	/** @var \Closure(string): ?string */
	private \Closure $public_lookup_profile;
	private WordPressUpdaterLock $updater_lock;
	private RepositorySourceGuard $source_guard;
	private ?string $anonymous_rate_limit_provider = null;
	/** @var array{provider:string,retry_at:int|null}|null */
	private ?array $lookup_rate_limit        = null;
	private ?string $lookup_provider_failure = null;

	/** @var \Closure(string, string): mixed */
	private \Closure $check_without_offer;

	/** The default read-only check is throttled; an injected one is not. */
	private bool $check_cooldown;

	private bool $bypass_check_cooldown = false;

	/** @var \Closure(string, string, string, string, bool, string, ?array{artifact_identity:string,artifact_sha256:string,installed_version:string}): string */
	private \Closure $switch_install;

	private WordPressCorePackageExecutor $branch_executor;

	private string $maintenance_path;

	private ?SwitchToReleasesCheckStore $switch_check_store;

	/**
	 * @param callable(string): bool|null         $can_manage
	 * @param callable(string, string): bool|null $verify_nonce
	 * @param callable(string, string): mixed|null $refresh_target
	 * @param callable(): bool|null $metadata_eligible
	 * @param callable(string, string): void|null $invalidate_native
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
		?string $maintenance_path = null,
		?SwitchToReleasesCheckStore $switch_check_store = null
	) {
		$this->switch_install     = null === $switch_install ? \Closure::fromCallable( array( ManagedReleaseTargetRegistrar::class, 'install_release' ) ) : \Closure::fromCallable( $switch_install );
		$this->branch_executor    = $branch_executor ?? new WordPressCorePackageExecutor();
		$this->maintenance_path   = null !== $maintenance_path && '' !== trim( $maintenance_path )
			? $maintenance_path
			: ( ( defined( 'ABSPATH' ) ? ABSPATH : sys_get_temp_dir() . '/' ) . '.maintenance' );
		$this->switch_check_store = $switch_check_store;

		$this->updater_lock = $updater_lock;

		// One completed read-only check per package a minute: each call does full discovery and keeps no cache.
		$this->check_cooldown      = null === $check_without_offer;
		$this->check_without_offer = null === $check_without_offer
			? function ( string $type, string $identifier ): mixed {
				if ( ! $this->bypass_check_cooldown && false !== get_transient( self::check_cooldown_key( $type, $identifier ) ) ) {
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

		$this->invalidate_native_overridden = null !== $invalidate_native;

		$this->invalidate_native = null === $invalidate_native
			? static function ( string $type, string $identifier ): void {
				ReleaseRecheck::request( $type, $identifier );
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
		$preflight = in_array( $operation, array( 'preflight', 'list_candidates', 'inspect_candidate' ), true );
		if ( ! in_array( $operation, array( 'preflight', 'list_candidates', 'inspect_candidate', 'enable', 'refresh', 'change_channel', 'return_to_branch', 'return_preflight' ), true )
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
		// A request that ran no check falls back to the offer WordPress persisted from an earlier one (#1643).
		if ( '' === $failure_code && null === $preflight && true === $target_status?->active && '' === $native_relationship && '' === $latest_version
			&& $eligibility->eligible() && DeploymentPolicy::DISABLED !== $package->get_deployment_policy() ) {
			$latest_version       = ManagedReleaseTargetRegistrar::cached_offer_version( $type, $identifier, $package->get_version() );
			$version_relationship = '' !== $latest_version ? 'newer' : $version_relationship;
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
				RepositoryReleaseSupport::class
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


	public function list_candidates(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $channel,
		string $nonce
	): ?\RAN\RepositoryProvider\RepositoryReleaseCandidateList {
		$this->reset_lookup_failure();
		$package = $this->authorized( 'list_candidates', $type, $identifier, $expected_source_revision, $nonce, $channel );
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
			$listing = $this->providers->require_capability( (string) $package->get_provider_code(), RepositoryReleaseSupport::class );

			foreach ( $this->release_browser_repositories( $package ) as $repository ) {
				$this->reset_lookup_failure();
				if ( $this->cooling_down( $repository, (string) $package->get_provider_code(), 'list_release_candidates' ) ) {
					continue;
				}
				try {
					$candidates = $listing->list_release_candidates( $type, $repository, $channel );
					$this->reset_lookup_failure();
					return $candidates;
				} catch ( Throwable $unavailable ) {
					if ( ! self::is_provider_read_failure( $unavailable ) ) {
						throw $unavailable;
					}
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
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'managed release candidate listing failed',
				$failure,
				array(
					'operation' => 'list_release_candidates',
					'step'      => 'release_tracking_list',
				)
			);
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

	/** The closed ProviderFailure reason of the last failed listing, inspection, or preflight lookup, if any. */
	public function lookup_provider_failure(): ?string {
		return $this->lookup_provider_failure;
	}

	/** Whether a throwable is a typed provider read failure or maps to a closed ProviderFailure request reason. */
	private static function is_provider_read_failure( Throwable $failure ): bool {
		return $failure instanceof ProviderRequestFailed
			|| null !== ProviderFailure::within( ProviderFailure::from_throwable( $failure ), ProviderFailure::REQUEST_REASONS );
	}

	private function reset_lookup_failure(): void {
		$this->lookup_rate_limit             = null;
		$this->lookup_provider_failure       = null;
		$this->anonymous_rate_limit_provider = null;
	}

	private function record_lookup_failure( Throwable $unavailable, RepositoryReference $repository, string $provider ): void {
		$failure                       = ProviderFailure::from_throwable( $unavailable );
		$this->lookup_provider_failure = $failure?->reason;
		// A provider that reports a rate limit only by its HTTP status is named too.
		$this->lookup_rate_limit             = $failure?->rate_limit( $this->providers->metadata()[ $provider ]->label ?? '', time() );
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
		$this->lookup_provider_failure       = 'rate_limited';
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
		$this->reset_lookup_failure();
		$package = $this->authorized( 'inspect_candidate', $type, $identifier, $expected_source_revision, $nonce, $channel );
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
			$releases   = $this->providers->require_capability( $provider, RepositoryReleaseSupport::class );
			$inspection = null;
			$repository = null;
			foreach ( $this->release_browser_repositories( $package ) as $repository ) {
				$this->reset_lookup_failure();
				if ( $this->cooling_down( $repository, $provider, 'inspect_release' ) ) {
					continue;
				}
				try {
					$inspection = $releases->inspect_release( $type, $repository, $release_id, $tag, $channel );
					break;
				} catch ( RepositoryReleaseRejected $rejection ) {
					$primary = $rejection->primary_reason();
					if ( in_array( $primary, array( 'no_releases', 'release_invalid', 'release_changed', 'cleanup_failed' ), true ) ) {
						return null;
					}
					$allowed = array();
					foreach ( $rejection->reasons() as $candidate_reason ) {
						if ( ( in_array( $candidate_reason, NativeProspectiveReleaseFacade::INSPECTION_REJECTION_REASONS, true )
								|| in_array( $candidate_reason, array( 'archive_php_requirement_incompatible', 'archive_wordpress_requirement_incompatible' ), true ) )
							&& in_array( $candidate_reason, ReleaseTrackingPreflight::reason_codes(), true ) ) {
							$allowed[] = $candidate_reason;
						}
					}

					return array() !== $allowed
						? new ReleaseTrackingPreflight(
							ReleaseTrackingPreflight::RELEASE_UNAVAILABLE,
							$configuration->package_root(),
							reason_code: $allowed[0],
							rejection_reasons: $allowed
						)
						: null;
				} catch ( Throwable $failure ) {
					if ( self::is_provider_read_failure( $failure ) ) {
						BoosterLogger::log_provider_failure(
							'release read failed',
							$failure,
							array(
								'operation' => 'inspect_release',
								'provider'  => $provider,
							)
						);
						if ( 'repository_identity_changed' === ProviderFailure::from_throwable( $failure )?->reason ) {
							$this->lookup_provider_failure = 'repository_identity_changed';
							return new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $configuration->package_root(), reason_code: 'repository_identity_changed' );
						}
						$this->record_lookup_failure( $failure, $repository, $provider );
						continue;
					}
					BoosterLogger::log_exception(
						'managed release candidate inspection failed',
						$failure,
						array(
							'operation' => 'inspect_release',
							'provider'  => $provider,
							'step'      => 'release_tracking_inspect',
						)
					);
					return null;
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
			$url = $releases->release_details_url( $repository, $inspection->tag );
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
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'managed release candidate inspection failed',
				$failure,
				array(
					'operation' => 'inspect_release',
					'step'      => 'release_tracking_inspect',
				)
			);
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
		$early_blocker = PackageMutationGuard::pre_install_blocker( $type, '', PackageSource::RELEASE_ASSET, check_file_mods: true );
		if ( null !== $early_blocker ) {
			return $this->enable_blocker_result( $early_blocker );
		}
		if ( DeploymentPolicy::DISABLED === $package->get_deployment_policy() ) {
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
			$blocker = PackageMutationGuard::pre_install_blocker( $type, $package_root, PackageSource::RELEASE_ASSET, $identifier, check_file_mods: true, unresolved_attempt: $this->registrar->has_unresolved_attempt( ... ), check_maintenance: true, maintenance_path: $this->maintenance_path );
			if ( null !== $blocker ) {
				return $this->enable_blocker_result( $blocker );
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
				// Recheck right before WP_Upgrader enters its own maintenance mode for active plugins/themes.
				if ( PackageMutationGuard::maintenance_active( $this->maintenance_path ) ) {
					return $this->enable_blocker_result( 'maintenance_active' );
				}
				try {
					$installed = ( $this->switch_install )( $type, $identifier, $confirmed_release['identity'], $confirmed_release['tag'], $allow_older, $confirmed_release['version'], $confirmed_release['confirmation'] ?? null );
				} catch ( Throwable $failure ) {
					BoosterLogger::log_exception(
						'Release switch installation failed unexpectedly.',
						$failure,
						array(
							'operation' => $type,
							'step'      => 'release_switch_install',
						)
					);
					// Pending native completion owns any recovery after an interrupted upgrade.
					$installed = 'uncertain';
				}
			} finally {
				if ( 'installed' !== $installed ) {
					if ( 'uncertain' !== $installed ) {
						$this->registrar->withdraw_switch( $type, $identifier );
					}
					if ( in_array( $installed, array( 'failed', 'uncertain' ), true ) ) {
						$this->schedule_native_recheck( $type, $identifier );
					}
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

			if ( 'release_enabled' === $code ) {
				try {
					$this->switch_check_store?->clear( $type, $live );
				// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The committed source switch is authoritative; kept check cleanup is best effort.
				} catch ( Throwable ) {
				}
			}

			return 'release_enabled' === $code
				? ReleaseTrackingResult::succeeded( $code, 'Release tracking enabled' )
				: ReleaseTrackingResult::failed( $code, 'Release tracking could not be enabled.' );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'Release switch failed unexpectedly.',
				$failure,
				array(
					'operation' => $type,
					'step'      => 'release_switch',
				)
			);
			return ReleaseTrackingResult::failed( 'release_unavailable', 'Release tracking could not be enabled.' );
		}
	}

	private function enable_blocker_result( string $blocker ): ReleaseTrackingResult {
		return match ( $blocker ) {
			'self_update_blocked' => ReleaseTrackingResult::failed( 'forbidden', 'Release tracking could not be enabled.' ),
			'maintenance_active' => ReleaseTrackingResult::failed( 'operation_in_progress', 'A WordPress maintenance file is present.' ),
			default => $this->return_failure_result( ReturnToBranchHostAdapter::blocker_code( $blocker ) ),
		};
	}

	private function schedule_native_recheck( string $type, string $identifier ): void {
		add_action( 'shutdown', fn () => ( $this->invalidate_native )( $type, $identifier ), PHP_INT_MAX - 1, 0 );
	}


	/**
	 * Switch a release-managed package between Stable and Preview tracks under the updater lock.
	 *
	 * Fails closed with management_state_uncertain whenever the updater lock cannot be released,
	 * even if the storage change committed, so callers never treat an occupied lock as clean success.
	 */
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
		if ( PackageSourceGate::pauses( PackageSource::RELEASE_ASSET, fresh: true ) ) {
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
						ManagedReleaseTargetRegistrar::invalidate_cached_offers( $type );
						try {
							( $this->invalidate_native )( $type, $identifier );
						// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The committed channel change is authoritative; cache cleanup is best effort.
						} catch ( Throwable ) {
						}
					}

					return $changed;
				},
				'release_channel_change'
			);
			if ( $changed instanceof ManagedReleaseSubdirectoryNotSupported ) {
				return $this->subdirectory_not_supported();
			}
			if ( 'management_state_uncertain' === $changed ) {
				return ReleaseTrackingResult::failed(
					'management_state_uncertain',
					'Booster could not confirm the final installation or management state.'
				);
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
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'Release track change failed unexpectedly.',
				$failure,
				array(
					'operation' => $type,
					'step'      => 'release_change_channel',
				)
			);
			return ReleaseTrackingResult::failed( 'release_unavailable', 'The release track could not be changed.' );
		}
	}

	/**
	 * Save only the package deployment policy as Manual under the updater lock,
	 * then register its native target for the chosen-release install in this request.
	 *
	 * Fails closed with management_state_uncertain and skips native Manual target registration
	 * whenever the updater lock cannot be released.
	 *
	 * @internal Used only by the confirmed Set-to-Manual-and-install path (#1427).
	 */
	public function set_deployment_policy_manual( string $type, string $identifier, int $expected_source_revision, string $expected_channel ): string {
		if ( ! RuntimeSupport::current()->allows_managed_operations()
			|| ! in_array( $type, array( 'plugin', 'theme' ), true )
			|| '' === $identifier
			|| $expected_source_revision < 1
			|| ! $this->valid_channel( $expected_channel ) ) {
			return 'failed';
		}

		$outcome = 'failed';
		$locked  = $this->mutate_with_updater_lock(
			function () use ( $type, $identifier, $expected_source_revision, $expected_channel, &$outcome ): bool {
				$package       = $this->package( $type, $identifier );
				$token         = \RAN\AdoptionIdentity::of( $package );
				$configuration = $this->store->configuration( $type, $identifier );
				if ( null === $token
					|| PackageSource::RELEASE_ASSET !== $package->get_source()
					|| $expected_source_revision !== $package->get_source_revision()
					|| null === $configuration
					|| $expected_channel !== $configuration->channel() ) {
					$outcome = 'source_changed';
					return false;
				}
				if ( ! $this->release_source_supported( $package ) || ! $this->eligibility( $type, $identifier, $package )->eligible() ) {
					$outcome = 'ineligible';
					return false;
				}
				if ( true !== $this->release_source_available( $type, $package ) ) {
					$outcome = 'blocked';
					return false;
				}
				$previous_policy = $package->get_deployment_policy();
				if ( DeploymentPolicy::MANUAL === $previous_policy ) {
					$outcome = 'unchanged';
					return true;
				}
				$snapshot = array(
					'package'                => (string) $package->get_identifier(),
					'repository'             => (string) $package->get_repository(),
					'branch'                 => (string) $package->get_branch(),
					'deployment_policy'      => $previous_policy->value,
					'provider'               => (string) $package->get_provider_code(),
					'provider_repository_id' => (string) $package->get_provider_repository_id(),
					'private'                => $package->get_private() ? 1 : 0,
					'credential_id'          => '' === $package->get_credential_id() ? null : $package->get_credential_id(),
					'subdirectory'           => $package->get_subdirectory(),
					'source'                 => $package->get_source()->value,
					'source_revision'        => $package->get_source_revision(),
					'adoption_token'         => $token,
				);
				$saved    = 'plugin' === $type
					? $this->plugins->set_plugin_deployment_policies( array( $snapshot ), DeploymentPolicy::MANUAL )
					: $this->themes->set_theme_deployment_policies( array( $snapshot ), DeploymentPolicy::MANUAL );
				if ( $saved['changed'] > 0 ) {
					ManagedReleaseTargetRegistrar::invalidate_cached_offers( $type );
				}
				if ( $saved['changed'] > 0 && ReleaseRecheck::would_reset( $package->get_source(), $previous_policy, DeploymentPolicy::MANUAL ) ) {
					try {
						( $this->invalidate_native )( $type, $identifier );
					// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The committed policy change is authoritative; cache cleanup is best effort.
					} catch ( Throwable ) {
					}
				}
				$outcome = $saved['changed'] > 0 ? 'changed' : 'unchanged';
				return true;
			},
			'release_policy_change'
		);

		$result = match ( true ) {
			DeploymentOutcome::CODE_LOCK_UNAVAILABLE === $locked => 'lock_unavailable',
			'management_state_uncertain' === $locked             => 'management_state_uncertain',
			true === $locked                                     => $outcome,
			in_array( $outcome, array( 'source_changed', 'ineligible', 'blocked' ), true ) => $outcome,
			default                                              => 'failed',
		};

		if ( in_array( $result, array( 'changed', 'unchanged' ), true ) ) {
			if ( ! $this->registrar->register_manual_target( $type, $identifier ) ) {
				$result = 'changed' === $result ? 'registration_failed' : 'failed';
			}
		}

		BoosterLogger::log(
			'chosen release policy update',
			array(
				'event'        => 'chosen_release_policy_manual',
				'outcome_code' => $result,
			)
		);

		return $result;
	}

	/** @internal Refresh releases right after a non-skipped settings save, bypassing the standalone read-only cooldown. */
	public function refresh_after_save(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $nonce
	): ReleaseTrackingResult {
		$this->bypass_check_cooldown = true;
		try {
			return $this->refresh( $type, $identifier, $expected_source_revision, $nonce );
		} finally {
			$this->bypass_check_cooldown = false;
		}
	}

	public function refresh(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $nonce
	): ReleaseTrackingResult {
		// The updater loop and this result come before any ran_booster_activity_recorded listener.
		return \RAN\Activity\ActivityStore::announce_after( fn (): ReleaseTrackingResult => $this->checked_refresh( $type, $identifier, $expected_source_revision, $nonce ) );
	}

	private function checked_refresh( string $type, string $identifier, int $expected_source_revision, string $nonce ): ReleaseTrackingResult {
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
				in_array( $reason, array( 'update_available', 'no_newer_candidate', 'no_candidates' ), true )
					&& ( ( $observed['reason'] ?? null ) === $reason || ( 'no_newer_candidate' === $reason && 'candidate_not_newer' === ( $observed['reason'] ?? null ) ) ) => array(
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
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'Release refresh failed unexpectedly.',
				$failure,
				array(
					'operation' => $type,
					'step'      => 'release_refresh',
				)
			);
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
		$matched  = null !== $observed && $observed['status'] === $status
			&& ( $observed['reason'] === $reason || ( 'no_newer_candidate' === $reason && 'candidate_not_newer' === $observed['reason'] ) );
		if ( $claimed && ! $matched ) {
			$status = 'skipped';
			$reason = 'check_not_observed';
		}
		// The v1 report keeps its original failure code; newer runtimes qualify its matching observation.
		$limited   = 'failed' === $status && ( 'rate_limited' === $reason || ( in_array( $reason, array( 'release_list_failed', 'candidate_inspection_failed' ), true ) && 'rate_limited' === ( $observed['reason'] ?? null ) ) );
		$qualified = 'failed' === $status && in_array( $reason, array( 'release_list_failed', 'candidate_inspection_failed' ), true ) && 'repository_identity_changed' === ( $observed['reason'] ?? null ) ? 'repository_identity_changed' : $reason;
		$version   = is_string( $report['candidate_version'] ?? null ) ? ReleaseTrackingPreflight::detail( explode( '+', $report['candidate_version'], 2 )[0] ) : '';
		$code      = match ( true ) {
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
			check_reason: $limited ? 'rate_limited' : $qualified
		);
	}

	private static function check_cooldown_key( string $type, string $identifier ): string {
		return 'ran_booster_check_off_' . md5( $type . "\0" . $identifier );
	}

	private static function switch_check_cooldown_key( string $type, string $identifier, string $channel ): string {
		return 'ran_booster_switch_check_' . md5( $type . "\0" . $identifier . "\0" . $channel );
	}

	/**
	 * Read the kept Switch to releases check result for a Branch package without any provider requests (#1476).
	 *
	 * @return StoredSwitchCheckRecord|null
	 */
	public function read_switch_readiness_check( string $type, string $identifier ): ?array {
		if ( null === $this->switch_check_store ) {
			return null;
		}
		try {
			$package = $this->package( $type, $identifier );
			if ( PackageSource::BRANCH !== $package->get_source() ) {
				return null;
			}

			return $this->switch_check_store->find( $type, $package, $this->effective_lookup_profile_id( $package ) );
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Persist a validated Switch to releases readiness check record for a Branch package (#1476).
	 * Refuses to persist if the package's source revision or pre-remote target/credential context
	 * changed while the check was running.
	 *
	 * @param array<string, mixed>                        $record
	 * @param array{target: string, profile: string}|null $expected_context
	 */
	public function save_switch_readiness_check(
		string $type,
		string $identifier,
		array $record,
		?int $expected_source_revision = null,
		?array $expected_context = null
	): void {
		if ( null === $this->switch_check_store ) {
			return;
		}
		try {
			$package = $this->package( $type, $identifier );
			if ( PackageSource::BRANCH !== $package->get_source() ) {
				return;
			}
			if ( null !== $expected_source_revision && $expected_source_revision !== $package->get_source_revision() ) {
				return;
			}
			$this->switch_check_store->record( $type, $package, $this->effective_lookup_profile_id( $package ), $record, $expected_context );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'switch-to-releases check persistence failed',
				$failure,
				array(
					'event' => 'switch_check_store_failed',
				)
			);
		}
	}

	/**
	 * Run a live read-only Switch to releases readiness check across all 8 gates
	 * (respecting per-package cooldown on completed remote checks) and return structured
	 * gate facts for PackageStatusProjection::release_readiness('switch_panel', ...).
	 *
	 * @return array{
	 *   successful: bool,
	 *   code: string,
	 *   checked: bool,
	 *   checked_at: int,
	 *   channel: 'stable'|'prerelease',
	 *   cooldown_active: bool,
	 *   release_tag: string,
	 *   release_version: string,
	 *   failure_code: string,
	 *   failure_reason: string,
	 *   failure_reasons: list<string>,
	 *   failure_detail: string,
	 *   provider_access_reason: ?string,
	 *   provider_code: string,
	 *   check_context?: array{target: string, profile: string},
	 *   rate_limit?: array{provider:string,retry_at:int|null},
	 *   rate_limited_provider?: string
	 * }
	 */
	public function check_switch_readiness(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $channel,
		string $nonce
	): array {
		$result = $this->evaluate_switch_readiness( $type, $identifier, $expected_source_revision, $channel, $nonce );
		$code   = match ( true ) {
			'ready' === $result['code'] => 'ready',
			'' !== $result['failure_reason'] => $result['failure_reason'],
			'' !== $result['failure_code'] => $result['failure_code'],
			default => $result['code'],
		};
		BoosterLogger::log(
			'switch readiness check',
			array(
				'event'        => 'switch_readiness_check',
				'outcome_code' => $code,
			)
		);

		return $result;
	}

	/**
	 * @return array{
	 *   successful: bool,
	 *   code: string,
	 *   checked: bool,
	 *   checked_at: int,
	 *   channel: 'stable'|'prerelease',
	 *   cooldown_active: bool,
	 *   release_tag: string,
	 *   release_version: string,
	 *   failure_code: string,
	 *   failure_reason: string,
	 *   failure_reasons: list<string>,
	 *   failure_detail: string,
	 *   provider_access_reason: ?string,
	 *   provider_code: string,
	 *   check_context?: array{target: string, profile: string},
	 *   rate_limit?: array{provider:string,retry_at:int|null},
	 *   rate_limited_provider?: string
	 * }
	 */
	private function evaluate_switch_readiness(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $channel,
		string $nonce
	): array {
		$this->reset_lookup_failure();
		$now                = time();
		$normalized_channel = 'prerelease' === $channel ? 'prerelease' : 'stable';
		$base               = array(
			'successful'             => false,
			'code'                   => 'unable_to_check',
			'checked'                => false,
			'checked_at'             => $now,
			'channel'                => $normalized_channel,
			'cooldown_active'        => false,
			'release_tag'            => '',
			'release_version'        => '',
			'failure_code'           => '',
			'failure_reason'         => '',
			'failure_reasons'        => array(),
			'failure_detail'         => '',
			'provider_access_reason' => null,
			'provider_code'          => '',
		);

		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return array_merge( $base, array( 'code' => UnsupportedRuntimeException::ERROR_CODE ) );
		}
		if ( ! $this->valid_channel( $channel ) ) {
			return array_merge( $base, array( 'code' => 'invalid_request' ) );
		}
		$package = $this->authorized( 'preflight', $type, $identifier, $expected_source_revision, $nonce, $channel );
		if ( null === $package ) {
			return array_merge( $base, array( 'code' => 'forbidden' ) );
		}
		if ( PackageSource::BRANCH !== $package->get_source() || $expected_source_revision !== $package->get_source_revision() ) {
			return array_merge( $base, array( 'code' => 'source_changed' ) );
		}
		$base['provider_code'] = (string) ( $package->get_provider_code() ?? '' );
		$check_context         = $this->switch_check_store?->capture_context( $type, $package, $this->effective_lookup_profile_id( $package ) );
		if ( null !== $check_context ) {
			$base['check_context'] = $check_context;
		}

		$cooldown_key = self::switch_check_cooldown_key( $type, $identifier, $channel );
		if ( $this->check_cooldown
			&& ! $this->bypass_check_cooldown
			&& function_exists( 'get_transient' )
			&& false !== get_transient( $cooldown_key ) ) {
			return array_merge(
				$base,
				array(
					'successful'      => true,
					'code'            => 'cooldown_active',
					'cooldown_active' => true,
				)
			);
		}

		$record_cooldown = function () use ( $cooldown_key ): void {
			if ( $this->check_cooldown && function_exists( 'set_transient' ) ) {
				set_transient( $cooldown_key, 1, defined( 'MINUTE_IN_SECONDS' ) ? MINUTE_IN_SECONDS : 60 );
			}
		};

		try {
			$availability = $this->release_source_available( $type, $package );
			if ( false === $availability ) {
				return array_merge(
					$base,
					array(
						'successful'   => true,
						'code'         => 'checked',
						'checked'      => true,
						'failure_code' => 'release_repository_conflict',
					)
				);
			}
			if ( null === $availability ) {
				return array_merge(
					$base,
					array(
						'successful'   => true,
						'code'         => 'checked',
						'checked'      => true,
						'failure_code' => 'repository_source_unavailable',
					)
				);
			}
			if ( $this->registrar->has_unresolved_attempt( $type, $identifier ) ) {
				return array_merge(
					$base,
					array(
						'successful'     => true,
						'code'           => 'checked',
						'checked'        => true,
						'failure_code'   => ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE,
						'failure_reason' => 'operation_in_progress',
					)
				);
			}

			$provider_code = $package->get_provider_code();
			if ( null === $provider_code || '' === $provider_code ) {
				return array_merge(
					$base,
					array(
						'successful'     => true,
						'code'           => 'checked',
						'checked'        => true,
						'failure_code'   => 'provider_unavailable',
						'failure_reason' => 'provider_unavailable',
					)
				);
			}

			try {
				$releases = $this->providers->require_capability( $provider_code, RepositoryReleaseSupport::class );
			} catch ( UnsupportedProviderCapability | UnknownProvider ) {
				return array_merge(
					$base,
					array(
						'successful'     => true,
						'code'           => 'checked',
						'checked'        => true,
						'failure_code'   => 'provider_unavailable',
						'failure_reason' => 'provider_unavailable',
					)
				);
			}

			$repositories = $this->release_browser_repositories( $package );
			if ( array() === $repositories ) {
				return array_merge(
					$base,
					array(
						'successful'     => true,
						'code'           => 'checked',
						'checked'        => true,
						'failure_reason' => 'provider_credential_unavailable',
					)
				);
			}

			$listed_candidates = null;
			$used_repository   = null;
			$list_failure_code = '';
			$list_failure_rsn  = 'release_list_failed';
			foreach ( $repositories as $repository ) {
				$this->reset_lookup_failure();
				if ( $this->cooling_down( $repository, $provider_code, 'switch_readiness_check' ) ) {
					$list_failure_rsn = 'rate_limited';
					continue;
				}
				try {
					$listed_candidates = $releases->list_release_candidates( $type, $repository, $channel )->candidates;
					$used_repository   = $repository;
					$this->reset_lookup_failure();
					break;
				} catch ( ProviderRequestFailed $unavailable ) {
					BoosterLogger::log_provider_failure(
						'release read failed',
						$unavailable,
						array(
							'operation' => 'switch_readiness_check',
							'provider'  => $provider_code,
						)
					);
					$this->record_lookup_failure( $unavailable, $repository, $provider_code );
					[ $list_failure_code, $list_failure_rsn ] = self::switch_check_access_failure( $unavailable );
					continue;
				}
			}

			if ( null === $listed_candidates || null === $used_repository ) {
				return $this->switch_check_access_error_payload( $base, $list_failure_code, $list_failure_rsn );
			}

			// Gate 2 (local installed identity and Update URI) is independent of remote checks:
			// record any local eligibility failure, then continue running remote gates 3–8 (#1493).
			$eligibility        = $this->eligibility( $type, $identifier, $package );
			$local_failure_code = $eligibility->eligible() ? '' : $eligibility->code();
			$effective_root     = $eligibility->package_root();
			$check_layout       = true;
			if ( '' === $effective_root ) {
				$identifier_root = explode( '/', $identifier )[0];
				$slug_root       = (string) $package->get_slug();
				if ( PackageDirectory::is_valid_name( $identifier_root ) ) {
					$effective_root = $identifier_root;
				} elseif ( PackageDirectory::is_valid_name( $slug_root ) ) {
					$effective_root = $slug_root;
				} else {
					$effective_root = 'unknown';
					$check_layout   = false;
				}
				if ( in_array( $local_failure_code, array( ReleaseTrackingEligibility::INVALID_PACKAGE_IDENTITY, ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED ), true ) ) {
					$check_layout = false;
				}
			}

			// Gates 3–8: reuse the exact candidate selection and inspection rules as repository_preflight().
			try {
				$inspected = $this->inspect_release_candidates(
					$type,
					$used_repository,
					$effective_root,
					$this->header_file( $type, $identifier ),
					$channel,
					$package,
					$listed_candidates,
					$releases,
					$check_layout
				);
			} catch ( ProviderRequestFailed $unavailable ) {
				BoosterLogger::log_provider_failure(
					'release read failed',
					$unavailable,
					array(
						'operation' => 'switch_readiness_check',
						'provider'  => $provider_code,
					)
				);
				$this->record_lookup_failure( $unavailable, $used_repository, $provider_code );
				[ $inspect_code, $inspect_rsn ] = self::switch_check_access_failure( $unavailable );

				return $this->switch_check_access_error_payload(
					$base,
					$inspect_code,
					$inspect_rsn,
					isset( $listed_candidates[0] ) ? ReleaseTrackingPreflight::detail( $listed_candidates[0]->tag ) : '',
					isset( $listed_candidates[0] ) ? ReleaseTrackingPreflight::detail( $listed_candidates[0]->version ) : ''
				);
			}

			$preflight = $inspected['preflight'];
			if ( $preflight->ready() ) {
				$record_cooldown();

				return array_merge(
					$base,
					array(
						'successful'      => true,
						'code'            => '' === $local_failure_code ? 'ready' : 'checked',
						'checked'         => true,
						'release_tag'     => $inspected['release_tag'],
						'release_version' => $inspected['release_version'],
						'failure_code'    => $local_failure_code,
					)
				);
			}

			if ( $inspected['release_url_missing'] || ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE === $preflight->code() ) {
				return array_merge(
					$base,
					array(
						'successful'      => true,
						'code'            => 'checked',
						'checked'         => true,
						'release_tag'     => $inspected['release_tag'],
						'release_version' => $inspected['release_version'],
						'failure_code'    => '' !== $local_failure_code ? $local_failure_code : ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE,
						'failure_reason'  => 'unable_to_check',
						'failure_reasons' => array( 'unable_to_check' ),
					)
				);
			}

			$record_cooldown();
			$primary_reason = '' !== $inspected['raw_rejection_reason']
				? $inspected['raw_rejection_reason']
				: ( '' !== $preflight->reason_code() ? $preflight->reason_code() : 'unable_to_check' );
			$all_reasons    = array() !== $inspected['raw_rejection_reasons']
				? $inspected['raw_rejection_reasons']
				: ( array() !== $preflight->rejection_reasons() ? $preflight->rejection_reasons() : array( $primary_reason ) );

			return array_merge(
				$base,
				array(
					'successful'      => true,
					'code'            => 'checked',
					'checked'         => true,
					'release_tag'     => $inspected['release_tag'],
					'release_version' => $inspected['release_version'],
					'failure_code'    => $local_failure_code,
					'failure_reason'  => $primary_reason,
					'failure_reasons' => $all_reasons,
					'failure_detail'  => $preflight->detail_text(),
				)
			);
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'Release switch readiness check failed unexpectedly.',
				$failure,
				array(
					'operation' => $type,
					'step'      => 'release_switch_check',
				)
			);
			return array_merge(
				$base,
				array(
					'successful'     => true,
					'code'           => 'checked',
					'checked'        => true,
					'failure_reason' => 'unable_to_check',
				)
			);
		}
	}

	/**
	 * @param array{
	 *   successful: bool,
	 *   code: string,
	 *   checked: bool,
	 *   checked_at: int,
	 *   channel: 'stable'|'prerelease',
	 *   cooldown_active: bool,
	 *   release_tag: string,
	 *   release_version: string,
	 *   failure_code: string,
	 *   failure_reason: string,
	 *   failure_reasons: list<string>,
	 *   failure_detail: string,
	 *   provider_access_reason: ?string,
	 *   provider_code: string,
	 *   check_context?: array{target: string, profile: string}
	 * } $base
	 * @return array{
	 *   successful: bool,
	 *   code: string,
	 *   checked: bool,
	 *   checked_at: int,
	 *   channel: 'stable'|'prerelease',
	 *   cooldown_active: bool,
	 *   release_tag: string,
	 *   release_version: string,
	 *   failure_code: string,
	 *   failure_reason: string,
	 *   failure_reasons: list<string>,
	 *   failure_detail: string,
	 *   provider_access_reason: ?string,
	 *   provider_code: string,
	 *   check_context?: array{target: string, profile: string},
	 *   rate_limit?: array{provider:string,retry_at:int|null},
	 *   rate_limited_provider?: string
	 * }
	 */
	private function switch_check_access_error_payload(
		array $base,
		string $failure_code,
		string $failure_reason,
		string $release_tag = '',
		string $release_version = ''
	): array {
		$failed = array_merge(
			$base,
			array(
				'successful'             => true,
				'code'                   => 'checked',
				'checked'                => true,
				'release_tag'            => $release_tag,
				'release_version'        => $release_version,
				'failure_code'           => $failure_code,
				'failure_reason'         => null !== $this->lookup_rate_limit ? 'rate_limited' : $failure_reason,
				'provider_access_reason' => null !== $this->lookup_rate_limit ? ProviderFailure::rate_limit_message( $this->lookup_rate_limit ) : null,
			)
		);
		if ( null !== $this->lookup_rate_limit ) {
			$failed['rate_limit'] = $this->lookup_rate_limit;
		}
		if ( null !== $this->anonymous_rate_limit_provider ) {
			$failed['rate_limited_provider'] = $this->anonymous_rate_limit_provider;
		}

		return $failed;
	}

	private function effective_lookup_profile_id( Package $package ): ?string {
		$repository = $package->get_repository()->reference;
		if ( null !== $repository->credential_id ) {
			return $repository->credential_id;
		}
		if ( ! $repository->private && CredentialAuthority::held() ) {
			$profile_id = ( $this->public_lookup_profile )( (string) $package->get_provider_code() );

			return is_string( $profile_id ) && '' !== $profile_id ? $profile_id : null;
		}

		return null;
	}

	/** @return array{0: string, 1: string} Tuple of [failure_code, failure_reason] for Gate 1 access failures. */
	private static function switch_check_access_failure( ProviderRequestFailed $unavailable ): array {
		$reason = $unavailable->failure->reason;

		return match ( $reason ) {
			'rate_limited', 'rate_limited_secondary' => array( '', 'rate_limited' ),
			'credential_rejected', 'credential_format_invalid', 'credential_expired' => array( '', 'credential_rejected' ),
			'credential_missing', 'credential_store_unavailable' => array( '', 'credential_unavailable' ),
			'permission_denied' => array( '', 'access_denied' ),
			'repository_not_found_or_no_access', 'repository_not_found', 'owner_not_found' => array( '', 'not_found_or_no_access' ),
			'repository_identity_changed' => array( 'provider_repository_changed', '' ),
			default => array( '', 'release_list_failed' ),
		};
	}

	/** Report whether the package's provider is available with Archive API v2+ support for Return to Branch. */
	public function return_provider_available( string $type, string $identifier ): bool {
		try {
			return $this->has_v2_branch_provider( $this->package( $type, $identifier ) );
		} catch ( Throwable ) {
			return false;
		}
	}

	/** @internal Report whether the target currently owns an unresolved branch deployment attempt. */
	public function has_unresolved_attempt( string $type, string $identifier ): bool {
		return $this->registrar->has_unresolved_attempt( $type, $identifier );
	}

	private function has_v2_branch_provider( Package $package ): bool {
		$provider_code = $package->get_provider_code();
		if ( null === $provider_code || '' === $provider_code ) {
			return false;
		}
		try {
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
	 * @return array{successful:bool,code:string,branch?:string,commit?:string,branch_version?:string,installed_version?:string,relationship?:'newer'|'same'|'older',rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string}
	 */
	public function preview_return_to_branch( string $type, string $identifier, int $expected_source_revision, string $target_branch, string $nonce ): array {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return self::preview_error( UnsupportedRuntimeException::ERROR_CODE );
		}
		$package = $this->authorized( 'return_preflight', $type, $identifier, $expected_source_revision, $nonce );
		if ( null === $package ) {
			return self::preview_error( 'forbidden' );
		}
		$live = $this->recheck_return_package( $type, $identifier, $expected_source_revision, $package );
		if ( null === $live ) {
			return self::preview_error( 'source_changed' );
		}
		$blocker = $this->return_preflight_blocker( $type, $identifier, $expected_source_revision, $live );
		return '' !== $blocker ? self::preview_error( $blocker ) : $this->resolve_and_preview_branch( $type, $identifier, $live, $target_branch, true );
	}

	/**
	 * Resolve and verify a target branch (or repository default branch when empty) for the
	 * Switch to branch panel's Look up action via PackageRepositoryRequestResolver::resolve_branch()
	 * (which verifies the branch through provider archive preparation and immediately discards
	 * the temporary archive without installing or mutating package state).
	 *
	 * @return array{successful:bool,code:string,branch?:string,commit?:string,short_commit?:string,is_default?:bool,rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string}
	 */
	public function lookup_return_branch( string $type, string $identifier, int $expected_source_revision, string $target_branch, string $nonce ): array {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return self::preview_error( UnsupportedRuntimeException::ERROR_CODE );
		}
		$package = $this->authorized( 'return_preflight', $type, $identifier, $expected_source_revision, $nonce );
		if ( null === $package ) {
			return self::preview_error( 'forbidden' );
		}
		$live = $this->recheck_return_package( $type, $identifier, $expected_source_revision, $package );
		if ( null === $live ) {
			return self::preview_error( 'source_changed' );
		}
		$trimmed_branch = trim( $target_branch );
		if ( '' !== $trimmed_branch && ! self::is_valid_branch_ref( $trimmed_branch ) ) {
			return self::preview_error( 'invalid_branch' );
		}
		$stored_repo_id = (string) $live->get_provider_repository_id();
		if ( '' === $stored_repo_id || ! $this->has_v2_branch_provider( $live ) ) {
			return self::preview_error( 'provider_unavailable' );
		}
		$provider_code_str = (string) $live->get_provider_code();
		$repository        = $live->get_repository()->reference;
		if ( $repository->private && null === $repository->credential_id ) {
			return self::preview_error( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_UNAVAILABLE );
		}

		$trusted_public_lookup = null;
		$lookup_reference      = $repository;
		if ( ! $repository->private && null === $repository->credential_id && CredentialAuthority::held() ) {
			$profile_id = ( $this->public_lookup_profile )( $provider_code_str );
			if ( is_string( $profile_id ) && '' !== $profile_id ) {
				try {
					$browser = $this->providers->require_capability( $provider_code_str, RepositoryBrowser::class );
					if ( true === $browser->get_public_repository_browse_metadata()?->supports_provider_default_profile ) {
						$trusted_public_lookup = array( 'profile_id' => $profile_id );
						$lookup_reference      = $this->repository_with_credential( $repository, $profile_id );
					}
				} catch ( Throwable ) {
					$trusted_public_lookup = null;
				}
			}
		}

		$raw_subdir = $live->get_subdirectory();
		$request    = array(
			'provider'               => wp_slash( $provider_code_str ),
			'repository'             => wp_slash( (string) $live->get_repository() ),
			'credential_id'          => wp_slash( (string) ( $repository->credential_id ?? '' ) ),
			'provider_repository_id' => wp_slash( $stored_repo_id ),
			'subdirectory'           => wp_slash( is_string( $raw_subdir ) ? $raw_subdir : '' ),
			'branch'                 => wp_slash( $trimmed_branch ),
			'deployment_policy'      => DeploymentPolicy::MANUAL->value,
		);

		try {
			$resolved = ( new PackageRepositoryRequestResolver( $this->providers ) )->resolve_branch( $request, $trusted_public_lookup );
		} catch ( Throwable $failure ) {
			if ( $failure instanceof RuntimeException
				&& PackageRepositoryRequestResolver::CODE_REPOSITORY_IDENTITY_MISMATCH === $failure->getCode() ) {
				return self::preview_error( DeploymentOutcome::CODE_PROVIDER_REPOSITORY_CHANGED );
			}

			return $this->branch_preview_provider_failure( $failure, $lookup_reference, $provider_code_str );
		}

		$branch   = is_string( $resolved['branch'] ?? null ) ? trim( $resolved['branch'] ) : '';
		$revision = is_string( $resolved['resolved_ref'] ?? null ) ? trim( $resolved['resolved_ref'] ) : '';
		if ( ! self::is_valid_branch_ref( $branch ) || '' === $revision ) {
			return self::preview_error( 'unable_to_check' );
		}

		return array(
			'successful'   => true,
			'code'         => 'ready',
			'branch'       => $branch,
			'commit'       => $revision,
			'short_commit' => substr( $revision, 0, 7 ),
			'is_default'   => '' === $trimmed_branch,
		);
	}

	/**
	 * @param array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool}|null $confirmed_return
	 */
	public function return_to_branch( string $type, string $identifier, int $expected_source_revision, string $nonce, ?array $confirmed_return = null ): ReleaseTrackingResult {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return ReleaseTrackingResult::failed( UnsupportedRuntimeException::ERROR_CODE, 'Release tracking is unavailable on WordPress Multisite.' );
		}

		$package = $this->authorized( 'return_to_branch', $type, $identifier, $expected_source_revision, $nonce );
		if ( null === $package ) {
			return $this->return_failure_result( 'forbidden' );
		}
		$package = $this->recheck_return_package( $type, $identifier, $expected_source_revision, $package );
		if ( null === $package ) {
			return $this->return_failure_result( 'source_changed' );
		}
		$blocker = $this->return_preflight_blocker( $type, $identifier, $expected_source_revision, $package, include_expired_lock: false );
		if ( '' !== $blocker ) {
			return $this->return_failure_result( $blocker );
		}
		$adoption_token = \RAN\AdoptionIdentity::of( $package );
		if ( null !== $this->registrar->target( $type, $identifier ) || null === $adoption_token ) {
			return $this->return_failure_result( 'branch_switch_unavailable' );
		}

		// O1: Run programmatic fallback preview before acquiring the global updater lock.
		if ( null === $confirmed_return ) {
			$preview = $this->resolve_and_preview_branch( $type, $identifier, $package, (string) $package->get_branch(), false );
			if ( ! $preview['successful'] ) {
				return $this->return_failure_result( $preview['code'] );
			}
			if ( 'older' === ( $preview['relationship'] ?? '' ) ) {
				return $this->return_failure_result( DeploymentOutcome::CODE_DOWNGRADE_BLOCKED );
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

		try {
			$lock_token = $this->updater_lock->acquire( 'return_to_branch' );
		} catch ( Throwable $failure ) {
			if ( ! $failure instanceof DeploymentStorageFailure && $failure instanceof RuntimeException ) {
				return $this->return_failure_result( DeploymentOutcome::CODE_LOCK_UNAVAILABLE );
			}
			BoosterLogger::log_exception(
				'Return-to-branch updater lock acquisition failed.',
				$failure,
				array(
					'operation' => $type,
					'step'      => 'return_to_branch_lock_acquire',
				)
			);
			return $this->return_failure_result( 'branch_switch_unavailable' );
		}

		$deployed     = false;
		$transitioned = false;
		$released     = false;
		$failure_code = null;
		try {
			do {
				if ( $this->updater_lock->current_token() !== $lock_token || ! $this->registrar->admit_return_to_branch( $type, $identifier, $lock_token ) ) {
					$failure_code = 'branch_switch_unavailable';
					break;
				}

				$outcome = $this->execute_confirmed_return( $type, $identifier, $expected_source_revision, $package, $adoption_token, $lock_token, $validated );
				if ( 'deployed' !== $outcome ) {
					$failure_code = $outcome;
					break;
				}
				$deployed = true;

				if ( $this->updater_lock->current_token() !== $lock_token ) {
					$failure_code = 'management_state_uncertain';
					break;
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
				} catch ( Throwable $failure ) {
					BoosterLogger::log_exception(
						'Return-to-branch storage transition failed after deployment.',
						$failure,
						array(
							'operation' => $type,
							'step'      => 'return_to_branch_transition',
						)
					);
					$transitioned = false;
				}
				if ( ! $transitioned ) {
					$failure_code = 'management_state_uncertain';
				}
			} while ( false );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'Return-to-branch failed unexpectedly.',
				$failure,
				array(
					'operation' => $type,
					'step'      => 'return_to_branch',
				)
			);
			$failure_code = $deployed ? 'management_state_uncertain' : 'branch_switch_unavailable';
		} finally {
			$this->registrar->withdraw_return_to_branch( $type, $identifier );
			try {
				$released = $this->updater_lock->release( $lock_token );
				if ( ! $released ) {
					BoosterLogger::log( 'Managed release mutation lock could not be released.' );
				}
			} catch ( Throwable $failure ) {
				BoosterLogger::log_exception( 'Managed release mutation lock release failed.', $failure );
			}
		}

		if ( $transitioned ) {
			try {
				if ( $this->invalidate_native_overridden ) {
					( $this->invalidate_native )( $type, $identifier );
				} else {
					ReleaseRecheck::evict( $type, $identifier );
				}
			// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The committed source transition is authoritative; cache cleanup is best effort.
			} catch ( Throwable ) {
			}
			try {
				if ( 'plugin' === $type && function_exists( 'wp_clean_plugins_cache' ) ) {
					wp_clean_plugins_cache( false );
				} elseif ( 'theme' === $type && function_exists( 'wp_clean_themes_cache' ) ) {
					wp_clean_themes_cache( false );
				}
			// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The committed source transition is authoritative; WordPress package cache cleanup is best effort.
			} catch ( Throwable ) {
			}
		}

		if ( ! $released ) {
			return $this->return_failure_result( 'management_state_uncertain' );
		}
		if ( null !== $failure_code ) {
			return $this->return_failure_result( $failure_code );
		}

		// The branch runner verified the confirmed commit and version; announce only once the updater lock is released.
		PackageInstalledAction::announce( $type, $identifier, 'branch', 'switch', $validated['branch_version'], $validated['installed_version'], $validated['branch'], $validated['commit'] );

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
		return null !== $authorized_token && null !== $live_token
			&& hash_equals( $authorized_token, $live_token )
			&& PackageSource::RELEASE_ASSET === $live->get_source()
			&& $expected_source_revision === $live->get_source_revision()
			? $live
			: null;
	}

	private function return_preflight_blocker( string $type, string $identifier, int $expected_source_revision, Package $package, bool $include_expired_lock = true ): string {
		$slug = (string) $package->get_slug();
		if ( PackageSource::RELEASE_ASSET !== $package->get_source() || $expected_source_revision !== $package->get_source_revision() ) {
			return 'source_changed';
		}
		try {
			$blocker = PackageMutationGuard::pre_install_blocker( $type, $slug, PackageSource::BRANCH, $identifier, check_file_mods: true, unresolved_attempt: $this->registrar->has_unresolved_attempt( ... ), check_maintenance: true, maintenance_path: $this->maintenance_path );
			if ( null !== $blocker ) {
				return ReturnToBranchHostAdapter::blocker_code( $blocker );
			}
			$locked = $this->updater_lock->is_occupied( $include_expired_lock );
		} catch ( Throwable ) {
			return 'branch_switch_unavailable';
		}

		return match ( true ) {
			DeploymentPolicy::DISABLED === $package->get_deployment_policy() => 'policy_disabled',
			! PackageDirectory::is_valid_name( $slug ) => 'invalid_request',
			'plugin' === $type && ! str_contains( $identifier, '/' ) => DeploymentOutcome::CODE_PACKAGE_SINGLE_FILE_UNSUPPORTED,
			$locked => DeploymentOutcome::CODE_LOCK_UNAVAILABLE,
			'' === (string) $package->get_provider_repository_id() || ! $this->has_v2_branch_provider( $package ) => 'provider_unavailable',
			default => '',
		};
	}

	/** @return array{successful:false,code:string} */
	private static function preview_error( string $code ): array {
		return array(
			'successful' => false,
			'code'       => $code,
		);
	}

	private static function is_valid_branch_ref( string $branch ): bool {
		if ( ! GitReferenceSyntax::is_valid_named_reference( $branch ) ) {
			return false;
		}
		try {
			CredentialShapedRef::assert_safe( $branch );
			return true;
		} catch ( CredentialShapedRef ) {
			return false;
		}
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
			return self::preview_error( 'version_comparison_unavailable' );
		}
		$trimmed_branch = trim( $target_branch );
		if ( '' !== $trimmed_branch && ! self::is_valid_branch_ref( $trimmed_branch ) ) {
			return self::preview_error( 'invalid_branch' );
		}

		$subdirectory = null;
		$raw_subdir   = $package->get_subdirectory();
		if ( is_string( $raw_subdir ) && '' !== trim( $raw_subdir ) ) {
			try {
				$subdirectory = PackageDirectory::normalize( $raw_subdir );
			} catch ( InvalidArgumentException ) {
				return self::preview_error( 'invalid_request' );
			}
		}

		try {
			$provider_code = ProviderCode::parse( $provider_code_str );
			$provider      = $this->providers->get( $provider_code );
		} catch ( Throwable ) {
			return self::preview_error( 'provider_unavailable' );
		}

		$repositories = $allow_public_lookup_profile
			? $this->release_browser_repositories( $package )
			: array( $package->get_repository()->reference );
		if ( array() === $repositories ) {
			return self::preview_error( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_UNAVAILABLE );
		}

		$maximum_artifact_bytes = PackageArtifactLimit::resolve();
		$last_failure           = self::preview_error( 'unable_to_check' );

		foreach ( $repositories as $repository ) {
			if ( $repository->private && null === $repository->credential_id ) {
				return self::preview_error( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_UNAVAILABLE );
			}
			$branch = $trimmed_branch;
			if ( '' === $branch ) {
				try {
					$descriptor = $provider->resolve_repository(
						new RepositoryLookupRequest( $repository->locator, $repository->credential_id, ! $repository->private )
					);
				} catch ( Throwable $failure ) {
					$last_failure = $this->branch_preview_provider_failure( $failure, $repository, $provider_code->value );
					continue;
				}
				if ( ! hash_equals( $stored_repo_id, $descriptor->provider_repository_id ) ) {
					return self::preview_error( DeploymentOutcome::CODE_PROVIDER_REPOSITORY_CHANGED );
				}
				$branch = trim( $descriptor->default_branch );
				if ( ! self::is_valid_branch_ref( $branch ) ) {
					return self::preview_error( 'invalid_branch' );
				}
			}

			$declaration               = new BranchDeploymentDeclaration( 'return-preview', $type, $slug, $repository->locator, $stored_repo_id, $branch, null, 'update', $subdirectory, $identifier );
			$captured_provider_failure = null;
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

				return self::preview_error( $stage->outcome_code );
			} catch ( Throwable ) {
				return self::preview_error( 'unable_to_check' );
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
				return self::preview_error( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED );
			}
			if ( 1 !== preg_match( '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $resolved_ref ) ) {
				return self::preview_error( DeploymentOutcome::CODE_ARCHIVE_REVISION_INVALID );
			}

			$cmp = version_compare( $branch_version, $installed_version );

			return array(
				'successful'        => true,
				'code'              => 'ready',
				'branch'            => $branch,
				'commit'            => $resolved_ref,
				'branch_version'    => $branch_version,
				'installed_version' => $installed_version,
				'relationship'      => $cmp > 0 ? 'newer' : ( $cmp < 0 ? 'older' : 'same' ),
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
		$result     = self::preview_error( null !== $rate_limit ? 'rate_limited' : $code );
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

		if ( ! self::is_valid_branch_ref( $branch ) ) {
			return 'invalid_branch';
		}
		if ( 1 !== preg_match( '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $commit )
			|| '' === $branch_version || strlen( $branch_version ) > 64
			|| '' === $installed_version || strlen( $installed_version ) > 64
			|| ! hash_equals( $installed_version, $package->get_version() ) ) {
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
		$provider_code  = ProviderCode::parse( (string) $package->get_provider_code() );
		$stored_repo_id = (string) $package->get_provider_repository_id();
		$reference      = $package->get_repository()->reference;
		$raw_subdir     = $package->get_subdirectory();
		$subdirectory   = is_string( $raw_subdir ) && '' !== trim( $raw_subdir ) ? PackageDirectory::normalize( $raw_subdir ) : null;
		$declaration    = new BranchDeploymentDeclaration(
			'return-' . $expected_source_revision,
			$type,
			(string) $package->get_slug(),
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
		$adapter = new ReturnToBranchHostAdapter(
			$this->plugins,
			$this->themes,
			$this->registrar,
			$this->updater_lock,
			$this->providers,
			$this->branch_executor,
			$this->maintenance_path,
			$type,
			$identifier,
			$expected_source_revision,
			$adoption_token,
			$lock_token,
			$package,
			$provider_code,
			$reference,
			$confirmed,
			PackageArtifactLimit::resolve()
		);

		try {
			$branches = BranchUpdater::for_admitted_attempt( $declaration, $adapter, $adapter, $adapter, $adapter, $adapter );
			$outcome  = 'plugin' === $type
				? $branches->plugin( $reference->locator, $stored_repo_id, $confirmed['branch'], plugin_file: $identifier, subdirectory: $subdirectory )->deploy()
				: $branches->theme( $reference->locator, $stored_repo_id, $confirmed['branch'], $identifier, $subdirectory )->deploy();
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'Return-to-branch deployment execution failed unexpectedly.',
				$failure,
				array(
					'operation' => $type,
					'step'      => 'return_to_branch_deploy',
				)
			);
			return $adapter->fenced() ? 'management_state_uncertain' : 'branch_switch_unavailable';
		}

		return match ( $outcome ) {
			'deployed' => 'deployed',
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
			DeploymentOutcome::CODE_DEPLOYMENT_MAINTENANCE_ACTIVE => 'A WordPress maintenance file is present.',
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
	 * @return bool|ManagedReleaseSubdirectoryNotSupported|'lock_unavailable'|'management_state_uncertain'|null
	 */
	private function mutate_with_updater_lock( callable $mutation, string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): bool|ManagedReleaseSubdirectoryNotSupported|string|null {
		try {
			$token = $this->updater_lock->acquire( $owner_operation );
		} catch ( Throwable $failure ) {
			if ( ! $failure instanceof DeploymentStorageFailure && $failure instanceof RuntimeException ) {
				return DeploymentOutcome::CODE_LOCK_UNAVAILABLE;
			}
			BoosterLogger::log_exception(
				'Managed release mutation lock acquisition failed.',
				$failure,
				array( 'step' => 'managed_release_lock_acquire' )
			);
			return null;
		}

		$result   = null;
		$released = false;
		try {
			if ( $this->updater_lock->current_token() === $token ) {
				$result = $mutation();
			}
		} catch ( ManagedReleaseSubdirectoryNotSupported $failure ) {
			$result = $failure;
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'Managed release mutation failed under updater lock.',
				$failure,
				array( 'step' => 'managed_release_mutation' )
			);
			$result = null;
		} finally {
			try {
				$released = $this->updater_lock->release( $token );
				if ( ! $released ) {
					BoosterLogger::log( 'Managed release mutation lock could not be released.' );
				}
			} catch ( Throwable $failure ) {
				BoosterLogger::log_exception( 'Managed release mutation lock release failed.', $failure );
			}
		}

		if ( ! $released ) {
			return 'management_state_uncertain';
		}

		return $result;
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
			$releases = $this->providers->require_capability( $provider_code, RepositoryReleaseSupport::class );
			$expected = $releases->expected_update_uri( $package->get_repository()->reference );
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
			return $this->eligible_or_self_managed_target( $type, $identifier, $package, $expected, $package_root, $releases );
		}
		$update_uri = $this->update_uri( $type, $identifier );
		if ( '' === $update_uri ) {
			return new ReleaseTrackingEligibility( ReleaseTrackingEligibility::MISSING_UPDATE_URI, $expected, $package_root );
		}
		if ( ! hash_equals( $expected, $update_uri ) || ! ( $this->metadata_eligible )() ) {
			return new ReleaseTrackingEligibility( ReleaseTrackingEligibility::MISMATCHED_UPDATE_URI, $expected, $package_root );
		}

		return $this->eligible_or_self_managed_target( $type, $identifier, $package, $expected, $package_root, $releases );
	}

	private function eligible_or_self_managed_target(
		string $type,
		string $identifier,
		Package $package,
		string $expected_update_uri,
		string $package_root,
		RepositoryReleaseSupport $releases
	): ReleaseTrackingEligibility {
		$target_identity = ManagedReleaseTargetRegistrar::target_identity( $type, $identifier );
		if ( PackageSource::BRANCH === $package->get_source()
			&& ( $this->registrar->has_reserved_core_self_update_target( $type, $target_identity )
				|| $this->has_registered_target( $releases, $type, $target_identity ) ) ) {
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

	private function has_registered_target( RepositoryReleaseSupport $releases, string $type, string $identity ): bool {
		try {
			return $releases->has_registered_native_target( $type, $identity );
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
		if ( '' === $root ) {
			return '';
		}
		$prefix = function_exists( 'trailingslashit' ) ? trailingslashit( $root ) : rtrim( $root, '/\\' ) . '/';
		$file   = 'plugin' === $type
			? $prefix . $identifier
			: $prefix . $identifier . '/style.css';
		if ( ! is_file( $file ) ) {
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
		if ( $this->registrar->has_unresolved_attempt( $type, $identifier ) ) {
			return new ReleaseTrackingPreflight(
				ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE,
				$eligibility->package_root(),
				reason_code: 'operation_in_progress'
			);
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
		$this->reset_lookup_failure();
		$provider_code = $package->get_provider_code();
		if ( null === $provider_code ) {
			return new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $package_root, reason_code: 'provider_unavailable' );
		}

		try {
			$releases     = $this->providers->require_capability( $provider_code, RepositoryReleaseSupport::class );
			$repositories = $allow_public_lookup_profile
				? $this->release_browser_repositories( $package )
				: array( $package->get_repository()->reference );

			foreach ( $repositories as $repository ) {
				$this->reset_lookup_failure();
				try {
					return $this->repository_preflight( $type, $repository, $package_root, $header_file, $channel, $package, $releases );
				} catch ( Throwable $unavailable ) {
					if ( ! self::is_provider_read_failure( $unavailable ) ) {
						throw $unavailable;
					}
					BoosterLogger::log_provider_failure(
						'release read failed',
						$unavailable,
						array(
							'operation' => 'release_preflight',
							'provider'  => $provider_code,
						)
					);
					if ( 'repository_identity_changed' === ProviderFailure::from_throwable( $unavailable )?->reason ) {
						$this->lookup_provider_failure = 'repository_identity_changed';
						return new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $package_root, reason_code: 'repository_identity_changed' );
					}
					$this->record_lookup_failure( $unavailable, $repository, $provider_code );
					continue;
				}
			}

			$preflight_reason = match ( true ) {
				null !== $this->lookup_rate_limit => 'rate_limited',
				null !== $this->lookup_provider_failure && in_array( $this->lookup_provider_failure, ReleaseTrackingPreflight::reason_codes(), true ) => $this->lookup_provider_failure,
				default => 'provider_unavailable',
			};
			return new ReleaseTrackingPreflight(
				ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE,
				$package_root,
				reason_code: $preflight_reason
			);
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'release preflight failed',
				$failure,
				array(
					'operation' => 'release_preflight',
					'provider'  => $provider_code,
					'step'      => 'release_preflight',
				)
			);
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
		RepositoryReleaseSupport $releases
	): ReleaseTrackingPreflight {
		$candidates = $releases->list_release_candidates( $type, $repository, $channel )->candidates;
		$inspected  = $this->inspect_release_candidates(
			$type,
			$repository,
			$package_root,
			$header_file,
			$channel,
			$package,
			$candidates,
			$releases
		);
		if ( $inspected['release_url_missing'] ) {
			throw new InvalidArgumentException( 'The release details URL is unavailable.' );
		}

		return $inspected['preflight'];
	}

	/**
	 * Shared candidate selection and inspection rules used by both branch preflight and
	 * Switch to releases readiness checks so kept check results never contradict enable().
	 *
	 * @param list<RepositoryReleaseCandidate> $candidates
	 * @return array{
	 *   preflight: ReleaseTrackingPreflight,
	 *   release_tag: string,
	 *   release_version: string,
	 *   raw_rejection_reason: string,
	 *   raw_rejection_reasons: list<string>,
	 *   release_url_missing: bool
	 * }
	 */
	private function inspect_release_candidates(
		string $type,
		RepositoryReference $repository,
		string $package_root,
		string $header_file,
		string $channel,
		Package $package,
		array $candidates,
		RepositoryReleaseSupport $releases,
		bool $check_layout = true
	): array {
		if ( array() === $candidates ) {
			return self::inspected_candidate_result(
				new ReleaseTrackingPreflight( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $package_root, reason_code: 'no_releases' ),
				raw_rejection_reason: 'no_releases'
			);
		}

		$inspected   = 0;
		$newest      = null;
		$detail      = null;
		$raw_reason  = '';
		$raw_reasons = array();
		// The newest release's layout rejection, kept apart from its display text, which is empty when too long to show.
		$layout = null;
		foreach ( $candidates as $candidate ) {
			$candidate_tag     = ReleaseTrackingPreflight::detail( $candidate->tag );
			$candidate_version = ReleaseTrackingPreflight::detail( $candidate->version );
			if ( 'stable' === $channel && $candidate->prerelease ) {
				return self::inspected_candidate_result(
					new ReleaseTrackingPreflight( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, $package_root, reason_code: 'invalid_release' ),
					$candidate_tag,
					$candidate_version,
					'invalid_release'
				);
			}
			++$inspected;

			try {
				$inspection = $releases->inspect_release(
					$type,
					$repository,
					$candidate->provider_release_id,
					$candidate->tag,
					$channel
				);
			} catch ( RepositoryReleaseRejected $failure ) {
				$primary = $failure->primary_reason();
				if ( in_array( $primary, array( 'no_releases', 'release_invalid', 'release_changed', 'cleanup_failed' ), true ) ) {
					$is_no_releases = 'no_releases' === $primary;

					return self::inspected_candidate_result(
						new ReleaseTrackingPreflight(
							$is_no_releases
								? ReleaseTrackingPreflight::RELEASE_UNAVAILABLE
								: ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS,
							$package_root,
							reason_code: $is_no_releases ? 'no_releases' : 'invalid_release'
						),
						$candidate_tag,
						$candidate_version,
						$is_no_releases ? 'no_releases' : 'invalid_release'
					);
				}

				// Look past the newest release once, then stop. The newest release is the one named,
				// even when the older one failed differently: it is the release the maintainer last published.
				if ( null === $newest ) {
					$newest          = $candidate;
					$allowed_reasons = ReleaseTrackingPreflight::reason_codes();
					$collected       = array();
					foreach ( $failure->reasons() as $candidate_reason ) {
						if ( in_array( $candidate_reason, $allowed_reasons, true ) && ! in_array( $candidate_reason, $collected, true ) ) {
							$collected[] = $candidate_reason;
							if ( ReleaseTrackingPreflight::MAX_REJECTION_REASONS === count( $collected ) ) {
								break;
							}
						}
					}
					$raw_reasons = $collected;
					$raw_reason  = $collected[0] ?? $primary;
					$detail      = $collected[0] ?? null;
				}
				if ( 2 === $inspected ) {
					break;
				}
				continue;
			}

			if ( ! hash_equals( $candidate->provider_release_id, $inspection->provider_release_id )
				|| ! hash_equals( $candidate->tag, $inspection->tag )
				|| ! hash_equals( $candidate->version, $inspection->version ) ) {
				// Listing and inspection disagree about which release this is: stop.
				return self::inspected_candidate_result(
					new ReleaseTrackingPreflight( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, $package_root, reason_code: 'release_identity_mismatch' ),
					$candidate_tag,
					$candidate_version,
					'release_identity_mismatch'
				);
			}
			if ( $check_layout && ( ! hash_equals( $package_root, $inspection->package_root ) || ! hash_equals( $header_file, $inspection->main_file ) ) ) {
				// A faithfully identified release built for another folder or main file does not fit this target: look past it as for a provider rejection.
				BoosterLogger::log(
					'release layout mismatch',
					array(
						'event'        => 'release_layout_mismatch',
						'outcome_code' => 'release_identity_mismatch',
					)
				);
				if ( null === $newest ) {
					$newest      = $candidate;
					$detail      = 'release_identity_mismatch';
					$raw_reason  = 'release_identity_mismatch';
					$raw_reasons = array( 'release_identity_mismatch' );
					$layout      = ReleaseTrackingPreflight::detail( $inspection->package_root . '/' . $inspection->main_file );
				}
				if ( 2 === $inspected ) {
					break;
				}
				continue;
			}

			$relationship = class_exists( ReleaseVersion::class, false ) ? ReleaseVersion::relationship( $inspection->version, $package->get_version() ) : '';
			if ( ! in_array( $relationship, array( 'newer', 'same', 'older' ), true ) ) {
				return self::inspected_candidate_result(
					new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $package_root ),
					$candidate_tag,
					$candidate_version,
					'unable_to_check'
				);
			}
			$release_url = $releases->release_details_url( $repository, $inspection->tag );
			if ( '' === $release_url ) {
				return self::inspected_candidate_result(
					new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $package_root ),
					$candidate_tag,
					$candidate_version,
					'unable_to_check',
					release_url_missing: true
				);
			}

			return self::inspected_candidate_result(
				new ReleaseTrackingPreflight(
					ReleaseTrackingPreflight::READY,
					$package_root,
					$inspection->version,
					$release_url,
					$inspection->tag,
					$inspection->version,
					$relationship,
					reason_code: null === $newest ? '' : (
						in_array( $detail, ReleaseTrackingPreflight::reason_codes(), true )
							? $detail : $this->rejected_release_preflight( $package_root, $newest, $detail, $layout, $raw_reasons )->reason_code()
					),
					detail: $newest->version ?? '',
					release_identity: $inspection->provider_release_id,
					rejection_reasons: null === $newest ? array() : $raw_reasons
				),
				ReleaseTrackingPreflight::detail( $inspection->tag ),
				ReleaseTrackingPreflight::detail( $inspection->version )
			);
		}

		$rejected = $this->rejected_release_preflight( $package_root, $newest, $detail, $layout, $raw_reasons );

		return self::inspected_candidate_result(
			$rejected,
			null === $newest ? '' : ReleaseTrackingPreflight::detail( $newest->tag ),
			null === $newest ? '' : ReleaseTrackingPreflight::detail( $newest->version ),
			'' !== $raw_reason ? $raw_reason : $rejected->reason_code(),
			array() !== $raw_reasons ? $raw_reasons : $rejected->rejection_reasons()
		);
	}

	/**
	 * @param list<string> $raw_rejection_reasons
	 * @return array{
	 *   preflight: ReleaseTrackingPreflight,
	 *   release_tag: string,
	 *   release_version: string,
	 *   raw_rejection_reason: string,
	 *   raw_rejection_reasons: list<string>,
	 *   release_url_missing: bool
	 * }
	 */
	private static function inspected_candidate_result(
		ReleaseTrackingPreflight $preflight,
		string $release_tag = '',
		string $release_version = '',
		string $raw_rejection_reason = '',
		array $raw_rejection_reasons = array(),
		bool $release_url_missing = false
	): array {
		return array(
			'preflight'             => $preflight,
			'release_tag'           => $release_tag,
			'release_version'       => $release_version,
			'raw_rejection_reason'  => $raw_rejection_reason,
			'raw_rejection_reasons' => array() !== $raw_rejection_reasons
				? $raw_rejection_reasons
				: ( '' !== $raw_rejection_reason ? array( $raw_rejection_reason ) : array() ),
			'release_url_missing'   => $release_url_missing,
		);
	}

	/**
	 * The provider's own reason for the newest rejection wins when Core knows it. Otherwise the listing's
	 * ZIP count chooses the wording, after inspection has rejected the release. One ZIP means the cause is
	 * inside the archive, which only the provider can name. A newest release built for another folder or
	 * main file is named by the layout its ZIP holds, or by no detail when that layout is too long to show.
	 *
	 * @param list<string> $all_reasons Ordered closed rejection reasons from the newest candidate.
	 */
	private function rejected_release_preflight( string $package_root, ?RepositoryReleaseCandidate $newest, ?string $provider_reason, ?string $layout = null, array $all_reasons = array() ): ReleaseTrackingPreflight {
		if ( null !== $layout ) {
			return new ReleaseTrackingPreflight( ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS, $package_root, reason_code: 'release_identity_mismatch', detail: $layout );
		}
		$zips        = null === $newest ? 1 : count( $newest->expected_asset_names );
		$reason_code = match ( true ) {
			'digest_missing' === $provider_reason => 'digest_missing',
			null !== $provider_reason && in_array( $provider_reason, self::EXPLAINED_PROVIDER_REASONS, true ) => $provider_reason,
			0 === $zips => 'package_asset_missing',
			$zips > 1 => 'package_asset_ambiguous',
			default => 'release_incompatible',
		};

		return new ReleaseTrackingPreflight(
			ReleaseTrackingPreflight::RELEASE_UNAVAILABLE,
			$package_root,
			reason_code: $reason_code,
			detail: null === $newest ? '' : ReleaseTrackingPreflight::detail( $newest->tag ),
			rejection_reasons: $all_reasons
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
			$releases = $this->providers->require_capability( $provider_code, RepositoryReleaseSupport::class );

			return $releases->release_details_url( $package->get_repository()->reference, $tag );
		} catch ( Throwable ) {
			return '';
		}
	}
}
