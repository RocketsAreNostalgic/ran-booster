<?php
/**
 * Stateless read-only status, eligibility, candidate browsing, and preflight projector for release tracking.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\AddOn\ReleaseTracking;

use InvalidArgumentException;
use RAN\AdoptionIdentity;
use RAN\Deployment\BranchArchiveTransfer;
use RAN\Deployment\CredentialShapedRef;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageMutationGuard;
use RAN\Internal\AnonymousLookupCooldown;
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
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\RepositoryProvider\UnknownProvider;
use RAN\RepositoryProvider\UnsupportedProviderCapability;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseSourceBridge;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use Throwable;

/**
 * Projects read-only release status, eligibility, candidate inspection, and switch readiness without HTTP or nonce coupling.
 *
 * @internal Core release-tracking read collaborator; returns self-contained lookup outcomes so no state leaks across reads.
 * @phpstan-type LookupFailure array{
 *   rate_limit: array{provider:string,retry_at:int|null}|null,
 *   provider_failure: ?string,
 *   anonymous_rate_limit_provider: ?string
 * }
 * @phpstan-type SwitchReadinessResult array{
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
 *   requires_php?: string,
 *   requires_wordpress?: string,
 *   provider_access_reason: ?string,
 *   provider_code: string,
 *   branch?: string,
 *   subdirectory?: string,
 *   check_context?: array{target: string, profile: string},
 *   rate_limit?: array{provider:string,retry_at:int|null},
 *   rate_limited_provider?: string
 * }
 */
final readonly class ReleaseTrackingReadService {
	/**
	 * Provider-supplied rejection reasons Core has specific copy for. A reason without copy would show the
	 * generic text, which is less helpful than the listing-derived reason, so it is not accepted yet.
	 */
	private const array EXPLAINED_PROVIDER_REASONS = array( 'package_asset_missing', 'package_asset_ambiguous', 'release_incompatible' );

	/** @var LookupFailure */
	private const array EMPTY_LOOKUP_FAILURE = array(
		'rate_limit'                    => null,
		'provider_failure'              => null,
		'anonymous_rate_limit_provider' => null,
	);

	/** @var (\Closure(): bool)|null */
	private ?\Closure $metadata_eligible;

	/** @var (\Closure(string): ?string)|null */
	private ?\Closure $public_lookup_profile;

	/** @var (\Closure(array<string, mixed>, ?array{profile_id: string}): (array<string, mixed>|string))|null */
	private ?\Closure $resolve_branch;

	private ?ManagedReleaseSourceBridge $release_bridge;

	/**
	 * @param (callable(): bool)|null                                                                          $metadata_eligible
	 * @param (callable(string): ?string)|null                                                                 $public_lookup_profile
	 * @param (callable(array<string, mixed>, ?array{profile_id: string}): (array<string, mixed>|string))|null $resolve_branch
	 */
	public function __construct(
		private PluginRepository $plugins,
		private ThemeRepository $themes,
		private ManagedReleaseStore $store,
		private ManagedReleaseTargetRegistrar $registrar,
		private WordPressUpdaterLock $updater_lock,
		private ProviderRegistry $providers,
		private RepositorySourceGuard $source_guard,
		private string $maintenance_path,
		?callable $metadata_eligible = null,
		private bool $check_cooldown = true,
		?callable $public_lookup_profile = null,
		?callable $resolve_branch = null,
		?ManagedReleaseSourceBridge $release_bridge = null
	) {
		$this->metadata_eligible     = null === $metadata_eligible ? null : \Closure::fromCallable( $metadata_eligible );
		$this->public_lookup_profile = null === $public_lookup_profile ? null : \Closure::fromCallable( $public_lookup_profile );
		$this->resolve_branch        = null === $resolve_branch ? null : \Closure::fromCallable( $resolve_branch );
		$this->release_bridge        = $release_bridge ?? $registrar->release_bridge();
	}

	/** Load the managed package record for a plugin file or theme stylesheet. */
	public function package( string $type, string $identifier ): Package {
		if ( 'plugin' === $type ) {
			return $this->plugins->booster_plugin_from_file( $identifier );
		}
		if ( 'theme' === $type ) {
			return $this->themes->booster_theme_from_stylesheet( $identifier );
		}

		throw new InvalidArgumentException( 'The release tracking package type is invalid.' );
	}

	/** Whether a package has no configured subdirectory and can use published releases. */
	public function release_source_supported( Package $package ): bool {
		return null === $package->get_subdirectory();
	}

	/** @phpstan-assert-if-true 'stable'|'prerelease' $channel */
	public function valid_channel( string $channel ): bool {
		return in_array( $channel, array( 'stable', 'prerelease' ), true );
	}

	/** Derive the package metadata header filename relative to its root directory. */
	public function header_file( string $type, string $identifier ): string {
		return 'theme' === $type ? 'style.css' : basename( $identifier );
	}

	/** Assess whether exclusive published-release ownership is available for this package's repository. */
	public function release_source_available( string $type, Package $package ): ?bool {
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

	/** Project secret-free release tracking status for one managed package. */
	public function project_status( string $type, string $identifier ): ReleaseTrackingStatus {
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
			'',
			$failure_code,
			$configuration?->channel() ?? 'stable',
			$target_status->candidate_provider_release_id ?? ''
		);
	}

	/** Check whether an in-memory adoption target satisfies all native release gates. */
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
			$this->providers->require_capability(
				(string) $package->get_provider_code(),
				RepositoryReleaseSupport::class
			);
			$target_identity = ManagedReleaseTargetRegistrar::target_identity( $type, $identifier );
			if ( null === $this->release_bridge
				|| $this->registrar->has_reserved_core_self_update_target( $type, $target_identity )
				|| $this->release_bridge->has_registered_target( $type, $target_identity ) ) {
				return false;
			}
			[ $preflight ] = $this->provider_preflight( $type, $package, $configuration->package_root(), $configuration->metadata_file(), $configuration->channel(), false );

			return $preflight->ready();
		} catch ( Throwable ) {
			return false;
		}
	}

	/** Evaluate local package identity, Update URI, provider capability, and updater exclusivity. */
	public function eligibility( string $type, string $identifier, Package $package ): ReleaseTrackingEligibility {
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
		} catch ( ProviderRequestFailed $failure ) {
			return new ReleaseTrackingEligibility(
				ReleaseTrackingEligibility::PROVIDER_ACCESS_UNAVAILABLE,
				provider_failure_reason: $failure->failure->reason
			);
		} catch ( Throwable ) {
			return new ReleaseTrackingEligibility( ReleaseTrackingEligibility::INVALID_REPOSITORY );
		}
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

		if ( null !== $this->metadata_eligible && ( $this->metadata_eligible )() ) {
			return $this->eligible_or_self_managed_target( $type, $identifier, $package, $expected, $package_root );
		}
		$update_uri = $this->update_uri( $type, $identifier );
		if ( '' === $update_uri ) {
			return new ReleaseTrackingEligibility( ReleaseTrackingEligibility::MISSING_UPDATE_URI, $expected, $package_root );
		}
		if ( ! hash_equals( $expected, $update_uri ) || ( null !== $this->metadata_eligible && ! ( $this->metadata_eligible )() ) ) {
			return new ReleaseTrackingEligibility( ReleaseTrackingEligibility::MISMATCHED_UPDATE_URI, $expected, $package_root );
		}

		return $this->eligible_or_self_managed_target( $type, $identifier, $package, $expected, $package_root );
	}

	/**
	 * Run read-only branch-to-release preflight and return both preflight and self-contained lookup failure facts.
	 *
	 * @return array{0: ?ReleaseTrackingPreflight, 1: LookupFailure}
	 */
	public function branch_preflight( string $type, string $identifier, int $expected_source_revision, string $channel, Package $package, ReleaseTrackingEligibility $eligibility, bool $allow_public_lookup_profile = true ): array {
		if ( PackageSource::BRANCH !== $package->get_source()
			|| $expected_source_revision !== $package->get_source_revision()
			|| ! $eligibility->eligible() ) {
			return array( null, self::EMPTY_LOOKUP_FAILURE );
		}
		if ( $this->registrar->has_unresolved_attempt( $type, $identifier ) ) {
			return array( new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $eligibility->package_root(), reason_code: 'operation_in_progress' ), self::EMPTY_LOOKUP_FAILURE );
		}

		return $this->provider_preflight( $type, $package, $eligibility->package_root(), $this->header_file( $type, $identifier ), $channel, $allow_public_lookup_profile );
	}

	/**
	 * List published release candidates for an authorized managed package, returning a self-contained outcome.
	 *
	 * @return array{0: ?RepositoryReleaseCandidateList, 1: LookupFailure}
	 */
	public function list_candidates( string $type, Package $package, int $expected_source_revision, string $channel ): array {
		$failure = self::EMPTY_LOOKUP_FAILURE;
		try {
			if ( ! in_array( $package->get_source(), array( PackageSource::BRANCH, PackageSource::RELEASE_ASSET ), true )
				|| $expected_source_revision !== $package->get_source_revision()
				|| ! $this->release_source_supported( $package ) ) {
				return array( null, $failure );
			}
			$provider = (string) $package->get_provider_code();
			$listing  = $this->providers->require_capability( $provider, RepositoryReleaseSupport::class );

			foreach ( $this->release_browser_repositories( $package ) as $repository ) {
				$failure  = self::EMPTY_LOOKUP_FAILURE;
				$cooldown = $this->cooling_down( $repository, $provider, 'list_release_candidates' );
				if ( null !== $cooldown ) {
					$failure = $cooldown;
					continue;
				}
				try {
					return array( $this->require_release_bridge()->list_release_candidates( $provider, $listing, $type, $repository, $channel ), self::EMPTY_LOOKUP_FAILURE );
				} catch ( Throwable $unavailable ) {
					if ( ! self::is_provider_read_failure( $unavailable ) ) {
						throw $unavailable;
					}
					$this->log_read_failure( $unavailable, 'list_release_candidates', $provider );
					$failure = $this->record_lookup_failure( $unavailable, $repository, $provider );
					continue;
				}
			}

			return array( null, $failure );
		} catch ( Throwable $exception ) {
			BoosterLogger::log_exception(
				'managed release candidate listing failed',
				$exception,
				array(
					'operation' => 'list_release_candidates',
					'step'      => 'release_tracking_list',
				)
			);

			return array( null, $failure );
		}
	}

	/**
	 * Inspect one chosen published release candidate for an authorized managed package, returning a self-contained outcome.
	 *
	 * @return array{0: ?ReleaseTrackingPreflight, 1: LookupFailure}
	 */
	public function inspect_candidate( string $type, string $identifier, Package $package, int $expected_source_revision, string $release_id, string $tag, string $channel, bool $on_branch = false ): array {
		$failure = self::EMPTY_LOOKUP_FAILURE;
		try {
			if ( $on_branch ) {
				if ( PackageSource::BRANCH !== $package->get_source()
					|| $expected_source_revision !== $package->get_source_revision()
					|| ! $this->release_source_supported( $package ) ) {
					return array( null, $failure );
				}
				$eligibility = $this->eligibility( $type, $identifier, $package );
				if ( ! $eligibility->eligible() ) {
					return array( null, $failure );
				}
				$expected_root      = $eligibility->package_root();
				$expected_main_file = $this->header_file( $type, $identifier );
			} else {
				$package = $this->managed_package_for_browser( $package, $expected_source_revision );
				if ( null === $package ) {
					return array( null, $failure );
				}
				$configuration = $this->store->configuration( $type, $identifier );
				if ( null === $configuration || $channel !== $configuration->channel() ) {
					return array( null, $failure );
				}
				$expected_root      = $configuration->package_root();
				$expected_main_file = $configuration->metadata_file();
			}
			$provider   = (string) $package->get_provider_code();
			$releases   = $this->providers->require_capability( $provider, RepositoryReleaseSupport::class );
			$inspection = null;
			$repository = null;
			foreach ( $this->release_browser_repositories( $package ) as $repository ) {
				$failure  = self::EMPTY_LOOKUP_FAILURE;
				$cooldown = $this->cooling_down( $repository, $provider, 'inspect_release' );
				if ( null !== $cooldown ) {
					$failure = $cooldown;
					continue;
				}
				try {
					$inspection = $this->require_release_bridge()->inspect_release( $provider, $releases, $type, $repository, $release_id, $tag, $channel );
					break;
				} catch ( RepositoryReleaseRejected $rejection ) {
					$compat  = $this->require_release_bridge()->last_compatibility_requirements();
					$primary = $rejection->primary_reason();
					if ( in_array( $primary, array( 'no_releases', 'release_invalid', 'release_changed', 'cleanup_failed' ), true ) ) {
						return array( null, $failure );
					}
					$allowed       = ReleaseTrackingPreflight::filter_rejection_reasons(
						$rejection->reasons(),
						allowed: array_values(
							array_intersect(
								array( ...NativeProspectiveReleaseFacade::INSPECTION_REJECTION_REASONS, 'archive_php_requirement_incompatible', 'archive_wordpress_requirement_incompatible' ),
								ReleaseTrackingPreflight::reason_codes()
							)
						)
					);
					$compat_detail = ManagedReleaseSourceBridge::encode_compatibility_requirements(
						in_array( 'archive_php_requirement_incompatible', $allowed, true ) ? ( $compat['requires_php'] ?? '' ) : '',
						in_array( 'archive_wordpress_requirement_incompatible', $allowed, true ) ? ( $compat['requires_wordpress'] ?? '' ) : ''
					);

					return array(
						array() !== $allowed ? new ReleaseTrackingPreflight( ReleaseTrackingPreflight::RELEASE_UNAVAILABLE, $expected_root, reason_code: $allowed[0], detail: $compat_detail, rejection_reasons: $allowed ) : null,
						$failure,
					);
				} catch ( Throwable $exception ) {
					if ( self::is_provider_read_failure( $exception ) ) {
						$this->log_read_failure( $exception, 'inspect_release', $provider );
						if ( 'repository_identity_changed' === ProviderFailure::from_throwable( $exception )?->reason ) {
							$failure['provider_failure'] = 'repository_identity_changed';

							return array( new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $expected_root, reason_code: 'repository_identity_changed' ), $failure );
						}
						$failure = $this->record_lookup_failure( $exception, $repository, $provider );
						continue;
					}
					BoosterLogger::log_exception(
						'managed release candidate inspection failed',
						$exception,
						array(
							'operation' => 'inspect_release',
							'provider'  => $provider,
							'step'      => 'release_tracking_inspect',
						)
					);

					return array( null, $failure );
				}
			}
			if ( null === $inspection || null === $repository ) {
				return array(
					null !== $failure['rate_limit'] ? new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $expected_root, reason_code: 'rate_limited' ) : null,
					$failure,
				);
			}

			if ( ! hash_equals( $release_id, $inspection->provider_release_id )
				|| ! hash_equals( $tag, $inspection->tag )
				|| ! hash_equals( $expected_root, $inspection->package_root )
				|| ! hash_equals( $expected_main_file, $inspection->main_file ) ) {
				return array( null, $failure );
			}
			$url = $releases->release_details_url( $repository, $inspection->tag );
			if ( '' === $url ) {
				return array( null, $failure );
			}

			return array(
				new ReleaseTrackingPreflight( ReleaseTrackingPreflight::READY, $inspection->package_root, $inspection->version, $url, $inspection->tag, $inspection->version, release_identity: $inspection->provider_release_id, artifact_identity: $inspection->artifact_identity, artifact_sha256: $inspection->artifact_sha256 ),
				$failure,
			);
		} catch ( Throwable $exception ) {
			BoosterLogger::log_exception(
				'managed release candidate inspection failed',
				$exception,
				array(
					'operation' => 'inspect_release',
					'step'      => 'release_tracking_inspect',
				)
			);

			return array( null, $failure );
		}
	}

	/**
	 * Evaluate all 8 Switch-to-Releases readiness gates for an authorized Branch package without HTTP or nonce coupling.
	 *
	 * @param 'stable'|'prerelease'                       $channel
	 * @param array{target: string, profile: string}|null $check_context
	 * @return array{0: SwitchReadinessResult, 1: LookupFailure}
	 */
	public function evaluate_switch_readiness( string $type, string $identifier, Package $package, int $expected_source_revision, string $channel, ?array $check_context = null, bool $bypass_check_cooldown = false ): array {
		$failure = self::EMPTY_LOOKUP_FAILURE;
		$base    = self::switch_readiness_base( $channel );

		if ( PackageSource::BRANCH !== $package->get_source() || $expected_source_revision !== $package->get_source_revision() ) {
			return array( array_merge( $base, array( 'code' => 'source_changed' ) ), $failure );
		}
		$base['provider_code'] = (string) ( $package->get_provider_code() ?? '' );
		$base['branch']        = (string) ( $package->get_branch() ?? '' );
		$base['subdirectory']  = (string) ( $package->get_subdirectory() ?? '' );
		if ( null !== $check_context ) {
			$base['check_context'] = $check_context;
		}
		$checked_base = array_merge(
			$base,
			array(
				'successful' => true,
				'code'       => 'checked',
				'checked'    => true,
			)
		);

		$cooldown_key = self::switch_check_cooldown_key( $type, $identifier, $channel );
		if ( $this->check_cooldown && ! $bypass_check_cooldown && function_exists( 'get_transient' ) && false !== get_transient( $cooldown_key ) ) {
			return array(
				array_merge(
					$base,
					array(
						'successful'      => true,
						'code'            => 'cooldown_active',
						'cooldown_active' => true,
					)
				),
				$failure,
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
				return array( array_merge( $checked_base, array( 'failure_code' => 'release_repository_conflict' ) ), $failure );
			}
			if ( null === $availability ) {
				return array( array_merge( $checked_base, array( 'failure_code' => 'repository_source_unavailable' ) ), $failure );
			}
			if ( $this->registrar->has_unresolved_attempt( $type, $identifier ) ) {
				return array(
					array_merge(
						$checked_base,
						array(
							'failure_code'   => ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE,
							'failure_reason' => 'operation_in_progress',
						)
					),
					$failure,
				);
			}

			$provider_code = $package->get_provider_code();
			try {
				if ( null === $provider_code || '' === $provider_code ) {
					throw new UnknownProvider( 'Provider unavailable.' );
				}
				$releases = $this->providers->require_capability( $provider_code, RepositoryReleaseSupport::class );
			} catch ( UnsupportedProviderCapability | UnknownProvider ) {
				return array(
					array_merge(
						$checked_base,
						array(
							'failure_code'   => 'provider_unavailable',
							'failure_reason' => 'provider_unavailable',
						)
					),
					$failure,
				);
			}

			$repositories = $this->release_browser_repositories( $package );
			if ( array() === $repositories ) {
				return array( array_merge( $checked_base, array( 'failure_reason' => 'provider_credential_unavailable' ) ), $failure );
			}

			$listed_candidates = null;
			$used_repository   = null;
			$list_failure_code = '';
			$list_failure_rsn  = 'release_list_failed';
			foreach ( $repositories as $repository ) {
				$failure  = self::EMPTY_LOOKUP_FAILURE;
				$cooldown = $this->cooling_down( $repository, $provider_code, 'switch_readiness_check' );
				if ( null !== $cooldown ) {
					$failure          = $cooldown;
					$list_failure_rsn = 'rate_limited';
					continue;
				}
				try {
					$listed_candidates = $this->require_release_bridge()->list_release_candidates( $provider_code, $releases, $type, $repository, $channel )->candidates;
					$used_repository   = $repository;
					$failure           = self::EMPTY_LOOKUP_FAILURE;
					break;
				} catch ( ProviderRequestFailed $unavailable ) {
					$this->log_read_failure( $unavailable, 'switch_readiness_check', $provider_code );
					$failure                                  = $this->record_lookup_failure( $unavailable, $repository, $provider_code );
					[ $list_failure_code, $list_failure_rsn ] = self::switch_check_access_failure( $unavailable );
					continue;
				}
			}

			if ( null === $listed_candidates || null === $used_repository ) {
				return array( self::switch_check_access_error_payload( $checked_base, $failure, $list_failure_code, $list_failure_rsn ), $failure );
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
				$inspected = $this->inspect_release_candidates( $type, $used_repository, $effective_root, $this->header_file( $type, $identifier ), $channel, $package, $listed_candidates, $releases, $check_layout );
			} catch ( ProviderRequestFailed $unavailable ) {
				$this->log_read_failure( $unavailable, 'switch_readiness_check', $provider_code );
				$failure                        = $this->record_lookup_failure( $unavailable, $used_repository, $provider_code );
				[ $inspect_code, $inspect_rsn ] = self::switch_check_access_failure( $unavailable );

				return array(
					self::switch_check_access_error_payload(
						$checked_base,
						$failure,
						$inspect_code,
						$inspect_rsn,
						isset( $listed_candidates[0] ) ? ReleaseTrackingPreflight::detail( $listed_candidates[0]->tag ) : '',
						isset( $listed_candidates[0] ) ? ReleaseTrackingPreflight::detail( $listed_candidates[0]->version ) : ''
					),
					$failure,
				);
			}

			$preflight = $inspected['preflight'];
			if ( $preflight->ready() ) {
				$record_cooldown();

				return array(
					array_merge(
						$checked_base,
						array(
							'code'            => '' === $local_failure_code ? 'ready' : 'checked',
							'release_tag'     => $inspected['release_tag'],
							'release_version' => $inspected['release_version'],
							'failure_code'    => $local_failure_code,
						)
					),
					$failure,
				);
			}

			if ( $inspected['release_url_missing'] || ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE === $preflight->code() ) {
				return array(
					array_merge(
						$checked_base,
						array(
							'release_tag'     => $inspected['release_tag'],
							'release_version' => $inspected['release_version'],
							'failure_code'    => '' !== $local_failure_code ? $local_failure_code : ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE,
							'failure_reason'  => 'unable_to_check',
							'failure_reasons' => array( 'unable_to_check' ),
						)
					),
					$failure,
				);
			}

			$record_cooldown();
			$primary_reason = '' !== $inspected['raw_rejection_reason']
				? $inspected['raw_rejection_reason']
				: ( '' !== $preflight->reason_code() ? $preflight->reason_code() : 'unable_to_check' );
			$all_reasons    = array() !== $inspected['raw_rejection_reasons']
				? $inspected['raw_rejection_reasons']
				: ( array() !== $preflight->rejection_reasons() ? $preflight->rejection_reasons() : array( $primary_reason ) );

			return array(
				array_merge(
					$checked_base,
					array(
						'release_tag'     => $inspected['release_tag'],
						'release_version' => $inspected['release_version'],
						'failure_code'    => $local_failure_code,
						'failure_reason'  => $primary_reason,
						'failure_reasons' => $all_reasons,
						'failure_detail'  => $preflight->detail_text(),
					),
					array_filter(
						array(
							'requires_php'       => $inspected['requires_php'],
							'requires_wordpress' => $inspected['requires_wordpress'],
						),
						static fn ( string $value ): bool => '' !== $value
					)
				),
				$failure,
			);
		} catch ( Throwable $exception ) {
			BoosterLogger::log_exception(
				'Release switch readiness check failed unexpectedly.',
				$exception,
				array(
					'operation' => $type,
					'step'      => 'release_switch_check',
				)
			);

			return array( array_merge( $checked_base, array( 'failure_reason' => 'unable_to_check' ) ), $failure );
		}
	}

	/** Report whether the package's provider is available with Archive API v2+ support for Return to Branch. */
	public function return_provider_available( string $type, string $identifier ): bool {
		try {
			return $this->has_v2_branch_provider( $this->package( $type, $identifier ) );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Preview switching an authorized release-managed package to a target branch by downloading,
	 * validating, and unconditionally discarding the branch archive (PU-024).
	 *
	 * @return array{successful:bool,code:string,branch?:string,commit?:string,branch_version?:string,installed_version?:string,relationship?:'newer'|'same'|'older',rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string}
	 */
	public function preview_return( string $type, string $identifier, int $expected_source_revision, Package $authorized_package, string $target_branch ): array {
		$live = $this->recheck_return_package( $type, $identifier, $expected_source_revision, $authorized_package );
		if ( null === $live ) {
			$this->log_return_preview_refusal( $authorized_package, 'source_changed' );

			return self::preview_error( 'source_changed' );
		}
		$blocker = $this->return_preflight_blocker( $type, $identifier, $expected_source_revision, $live );
		if ( '' !== $blocker ) {
			$this->log_return_preview_refusal( $live, $blocker );

			return self::preview_error( $blocker );
		}

		return $this->resolve_and_preview_branch( $type, $identifier, $live, $target_branch, true );
	}

	private function log_return_preview_refusal( Package $package, string $outcome_code ): void {
		BoosterLogger::log(
			'return to branch refused',
			array_filter(
				array(
					'event'        => 'return_to_branch',
					'operation'    => 'return_to_branch_preview',
					'step'         => 'return_to_branch_preflight',
					'outcome_code' => $outcome_code,
					'package_slug' => (string) $package->get_slug(),
					'provider'     => (string) ( $package->get_provider_code() ?? '' ),
				),
				static fn ( string $value ): bool => '' !== $value
			)
		);
	}

	/**
	 * Resolve and verify a target branch (or repository default branch when empty) for the
	 * Switch to branch panel's Look up action without mutating package state.
	 *
	 * @return array{successful:bool,code:string,branch?:string,commit?:string,short_commit?:string,is_default?:bool,rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string}
	 */
	public function lookup_return_branch( string $type, string $identifier, int $expected_source_revision, Package $authorized_package, string $target_branch ): array {
		$live = $this->recheck_return_package( $type, $identifier, $expected_source_revision, $authorized_package );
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
		if ( ! $repository->private && null === $repository->credential_id && null !== $this->public_lookup_profile ) {
			$profile_id = ( $this->public_lookup_profile )( $provider_code_str );
			if ( is_string( $profile_id ) && '' !== $profile_id ) {
				try {
					$browser = $this->providers->require_capability( $provider_code_str, RepositoryBrowser::class );
					if ( true === $browser->get_public_repository_browse_metadata()?->supports_provider_default_profile ) {
						$trusted_public_lookup = array( 'profile_id' => $profile_id );
						$lookup_reference      = $repository->with_credential( $profile_id );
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
			$resolved = null === $this->resolve_branch ? 'unable_to_check' : ( $this->resolve_branch )( $request, $trusted_public_lookup );
		} catch ( Throwable $failure ) {
			return $this->branch_preview_provider_failure( $failure, $lookup_reference, $provider_code_str );
		}
		if ( is_string( $resolved ) ) {
			return self::preview_error( $resolved );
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

	/** Re-read and verify a release-managed package still matches its authorized identity and revision. */
	public function recheck_return_package( string $type, string $identifier, int $expected_source_revision, Package $authorized_package ): ?Package {
		try {
			$live = $this->package( $type, $identifier );
		} catch ( Throwable ) {
			return null;
		}
		$authorized_token = AdoptionIdentity::of( $authorized_package );
		$live_token       = AdoptionIdentity::of( $live );

		return null !== $authorized_token && null !== $live_token
			&& hash_equals( $authorized_token, $live_token )
			&& PackageSource::RELEASE_ASSET === $live->get_source()
			&& $expected_source_revision === $live->get_source_revision()
			? $live
			: null;
	}

	/** Evaluate pre-install, policy, layout, updater-lock, and provider blockers before switching to Branch. */
	public function return_preflight_blocker( string $type, string $identifier, int $expected_source_revision, Package $package, bool $include_expired_lock = true ): string {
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

	/**
	 * Download, validate, and unconditionally discard a target branch archive to verify its version and commit.
	 *
	 * @return array{successful:bool,code:string,branch?:string,commit?:string,branch_version?:string,installed_version?:string,relationship?:'newer'|'same'|'older',rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string}
	 */
	public function resolve_and_preview_branch( string $type, string $identifier, Package $package, string $target_branch, bool $allow_public_lookup_profile ): array {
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

		$repositories = $allow_public_lookup_profile ? $this->release_browser_repositories( $package ) : array( $package->get_repository()->reference );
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
					$descriptor = $provider->resolve_repository( new RepositoryLookupRequest( $repository->locator, $repository->credential_id, ! $repository->private ) );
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

			$target                    = new BranchTarget( $type, $slug, 'update', $subdirectory, $identifier, allow_parent_vcs_checkout: true );
			$captured_provider_failure = null;
			try {
				$prepared = BranchArchiveTransfer::prepare_validated_archive(
					$this->providers,
					$provider_code,
					new ArchiveRequest( $repository, $branch ),
					$target,
					$maximum_artifact_bytes,
					array(
						'operation' => 'return_to_branch_preview',
						'provider'  => $provider_code->value,
					),
					static function ( Throwable $failure ) use ( &$captured_provider_failure ): never {
						$captured_provider_failure = $failure;
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Only the closed outcome code is transported.
						throw BranchFailure::host_outcome( DeploymentOutcome::from_provider_failure( $failure )->get_code() );
					},
					false
				);
				$artifact = $prepared['artifact'];
			} catch ( BranchFailure $stage ) {
				if ( null !== $captured_provider_failure ) {
					$last_failure = $this->branch_preview_provider_failure( $captured_provider_failure, $repository, $provider_code->value );
					continue;
				}
				$stage_code = $stage->outcome instanceof Outcome ? $stage->outcome->value : ( is_string( $stage->outcome ) ? $stage->outcome : 'unable_to_check' );

				return self::preview_error( $stage_code );
			} catch ( Throwable ) {
				return self::preview_error( 'unable_to_check' );
			}

			$cleanup_failed = false;
			try {
				$resolved_ref   = $artifact->resolved_ref;
				$branch_version = $artifact->version;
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

	/** Resolve the effective credential or default public lookup profile ID for a package's reads. */
	public function effective_lookup_profile_id( Package $package ): ?string {
		$repository = $package->get_repository()->reference;
		if ( null !== $repository->credential_id ) {
			return $repository->credential_id;
		}
		if ( ! $repository->private && null !== $this->public_lookup_profile ) {
			$profile_id = ( $this->public_lookup_profile )( (string) $package->get_provider_code() );

			return is_string( $profile_id ) && '' !== $profile_id ? $profile_id : null;
		}

		return null;
	}

	/** Validate a target branch reference against Git ref syntax and credential-shaped ref rejection rules. */
	public static function is_valid_branch_ref( string $branch ): bool {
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

	/** @return array{successful:false,code:string} */
	public static function preview_error( string $code ): array {
		return array(
			'successful' => false,
			'code'       => $code,
		);
	}

	/**
	 * Build the default empty Switch-to-Releases readiness payload for early refusal paths.
	 *
	 * @return SwitchReadinessResult
	 */
	public static function switch_readiness_base( string $channel ): array {
		return array(
			'successful'             => false,
			'code'                   => 'unable_to_check',
			'checked'                => false,
			'checked_at'             => time(),
			'channel'                => 'prerelease' === $channel ? 'prerelease' : 'stable',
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
	}

	/** @return list<RepositoryReference> */
	private function release_browser_repositories( Package $package ): array {
		$repository = $package->get_repository()->reference;
		if ( $repository->private ) {
			return null === $repository->credential_id ? array() : array( $repository );
		}
		$profile_id = null === $this->public_lookup_profile ? null : ( $this->public_lookup_profile )( (string) $package->get_provider_code() );
		if ( null !== $repository->credential_id ) {
			return $profile_id === $repository->credential_id || null === $profile_id
				? array( $repository )
				: array( $repository, $repository->with_credential( $profile_id ) );
		}

		return null !== $profile_id ? array( $repository->with_credential( $profile_id ) ) : array( $repository );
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

	/** @return array{successful:false,code:string,rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string} */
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

	private function managed_package_for_browser( Package $package, int $revision ): ?Package {
		if ( PackageSource::RELEASE_ASSET !== $package->get_source()
			|| $revision !== $package->get_source_revision()
			|| ! $this->release_source_supported( $package ) ) {
			return null;
		}

		return $package;
	}

	/** Whether a throwable is a typed provider read failure or maps to a closed ProviderFailure request reason. */
	private static function is_provider_read_failure( Throwable $failure ): bool {
		return $failure instanceof ProviderRequestFailed
			|| null !== ProviderFailure::within( ProviderFailure::from_throwable( $failure ), ProviderFailure::REQUEST_REASONS );
	}

	/** @return LookupFailure */
	private function record_lookup_failure( Throwable $unavailable, RepositoryReference $repository, string $provider ): array {
		$failure          = ProviderFailure::from_throwable( $unavailable );
		$provider_failure = $failure?->reason;
		// A provider that reports a rate limit only by its HTTP status is named too.
		$rate_limit                    = $failure?->rate_limit( $this->providers->metadata()[ $provider ]->label ?? '', time() );
		$anonymous_rate_limit_provider = null !== $rate_limit && ! $repository->private && null === $repository->credential_id ? $provider : null;
		if ( null !== $anonymous_rate_limit_provider ) {
			AnonymousLookupCooldown::record( $provider, $rate_limit );
		}

		return array(
			'rate_limit'                    => $rate_limit,
			'provider_failure'              => $provider_failure,
			'anonymous_rate_limit_provider' => $anonymous_rate_limit_provider,
		);
	}

	/**
	 * Skips an anonymous lookup while the provider's recorded rate limit lasts, returning the cooldown failure.
	 * A credentialed lookup is never skipped.
	 *
	 * @return LookupFailure|null
	 */
	private function cooling_down( RepositoryReference $repository, string $provider, string $operation ): ?array {
		$retry_at = ! $repository->private && null === $repository->credential_id ? AnonymousLookupCooldown::until( $provider ) : null;
		if ( null === $retry_at ) {
			return null;
		}
		BoosterLogger::log(
			'anonymous release lookup skipped during rate limit',
			array(
				'event'     => 'anonymous_lookup_cooldown',
				'operation' => $operation,
				'provider'  => $provider,
			)
		);

		return array(
			'rate_limit'                    => array(
				'provider' => $this->providers->metadata()[ $provider ]->label ?? '',
				'retry_at' => $retry_at,
			),
			'provider_failure'              => 'rate_limited',
			'anonymous_rate_limit_provider' => $provider,
		);
	}

	private static function switch_check_cooldown_key( string $type, string $identifier, string $channel ): string {
		return 'ran_booster_switch_check_' . md5( $type . "\0" . $identifier . "\0" . $channel );
	}

	/**
	 * @param SwitchReadinessResult $checked_base
	 * @param LookupFailure         $failure
	 * @return SwitchReadinessResult
	 */
	private static function switch_check_access_error_payload(
		array $checked_base,
		array $failure,
		string $failure_code,
		string $failure_reason,
		string $release_tag = '',
		string $release_version = ''
	): array {
		$rate_limit = $failure['rate_limit'];
		$failed     = array_merge(
			$checked_base,
			array(
				'release_tag'            => $release_tag,
				'release_version'        => $release_version,
				'failure_code'           => $failure_code,
				'failure_reason'         => null !== $rate_limit ? 'rate_limited' : $failure_reason,
				'provider_access_reason' => null !== $rate_limit ? ProviderFailure::rate_limit_message( $rate_limit ) : null,
			)
		);
		if ( null !== $rate_limit ) {
			$failed['rate_limit'] = $rate_limit;
		}
		if ( null !== $failure['anonymous_rate_limit_provider'] ) {
			$failed['rate_limited_provider'] = $failure['anonymous_rate_limit_provider'];
		}

		return $failed;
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

	private function eligible_or_self_managed_target(
		string $type,
		string $identifier,
		Package $package,
		string $expected_update_uri,
		string $package_root
	): ReleaseTrackingEligibility {
		$target_identity = ManagedReleaseTargetRegistrar::target_identity( $type, $identifier );
		if ( PackageSource::BRANCH === $package->get_source()
			&& ( $this->registrar->has_reserved_core_self_update_target( $type, $target_identity )
				|| $this->has_registered_target( $type, $target_identity ) ) ) {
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

	private function has_registered_target( string $type, string $identity ): bool {
		if ( null === $this->release_bridge ) {
			return false;
		}
		try {
			return $this->release_bridge->has_registered_target( $type, $identity );
		} catch ( Throwable ) {
			return false;
		}
	}

	private function require_release_bridge(): ManagedReleaseSourceBridge {
		if ( null === $this->release_bridge ) {
			throw new \RuntimeException( 'Managed release source bridge is unavailable.' );
		}

		return $this->release_bridge;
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

	private function log_read_failure( Throwable $failure, string $operation, string $provider ): void {
		BoosterLogger::log_provider_failure(
			'release read failed',
			$failure,
			array(
				'operation' => $operation,
				'provider'  => $provider,
			)
		);
	}

	/** @return array{0: ReleaseTrackingPreflight, 1: LookupFailure} */
	private function provider_preflight( string $type, Package $package, string $package_root, string $header_file, string $channel, bool $allow_public_lookup_profile = true ): array {
		$failure       = self::EMPTY_LOOKUP_FAILURE;
		$provider_code = $package->get_provider_code();
		if ( null === $provider_code ) {
			return array( new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $package_root, reason_code: 'provider_unavailable' ), $failure );
		}

		try {
			$releases     = $this->providers->require_capability( $provider_code, RepositoryReleaseSupport::class );
			$repositories = $allow_public_lookup_profile ? $this->release_browser_repositories( $package ) : array( $package->get_repository()->reference );

			foreach ( $repositories as $repository ) {
				$failure = self::EMPTY_LOOKUP_FAILURE;
				try {
					return array( $this->repository_preflight( $type, $repository, $package_root, $header_file, $channel, $package, $releases ), self::EMPTY_LOOKUP_FAILURE );
				} catch ( Throwable $unavailable ) {
					if ( ! self::is_provider_read_failure( $unavailable ) ) {
						throw $unavailable;
					}
					$this->log_read_failure( $unavailable, 'release_preflight', $provider_code );
					if ( 'repository_identity_changed' === ProviderFailure::from_throwable( $unavailable )?->reason ) {
						$failure['provider_failure'] = 'repository_identity_changed';

						return array( new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $package_root, reason_code: 'repository_identity_changed' ), $failure );
					}
					$failure = $this->record_lookup_failure( $unavailable, $repository, $provider_code );
					continue;
				}
			}

			$preflight_reason = match ( true ) {
				null !== $failure['rate_limit'] => 'rate_limited',
				null !== $failure['provider_failure'] && in_array( $failure['provider_failure'], ReleaseTrackingPreflight::reason_codes(), true ) => $failure['provider_failure'],
				default => 'provider_unavailable',
			};

			return array( new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $package_root, reason_code: $preflight_reason ), $failure );
		} catch ( Throwable $exception ) {
			BoosterLogger::log_exception(
				'release preflight failed',
				$exception,
				array(
					'operation' => 'release_preflight',
					'provider'  => $provider_code,
					'step'      => 'release_preflight',
				)
			);

			return array( new ReleaseTrackingPreflight( ReleaseTrackingPreflight::PREFLIGHT_UNAVAILABLE, $package_root, reason_code: 'provider_unavailable' ), $failure );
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
		$candidates = $this->require_release_bridge()->list_release_candidates( (string) $package->get_provider_code(), $releases, $type, $repository, $channel )->candidates;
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
	 *   release_url_missing: bool,
	 *   requires_php: string,
	 *   requires_wordpress: string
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

		$inspected                 = 0;
		$newest                    = null;
		$detail                    = null;
		$raw_reason                = '';
		$raw_reasons               = array();
		$newest_requires_php       = '';
		$newest_requires_wordpress = '';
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
				$inspection = $this->require_release_bridge()->inspect_release(
					(string) $package->get_provider_code(),
					$releases,
					$type,
					$repository,
					$candidate->provider_release_id,
					$candidate->tag,
					$channel
				);
			} catch ( RepositoryReleaseRejected $failure ) {
				$primary       = $failure->primary_reason();
				$is_terminal   = in_array( $primary, array( 'no_releases', 'release_invalid', 'release_identity_mismatch', 'release_changed', 'cleanup_failed' ), true );
				$terminal_code = match ( $primary ) {
					'no_releases' => 'no_releases',
					'release_identity_mismatch' => 'release_identity_mismatch',
					default => 'invalid_release',
				};
				$collected = ReleaseTrackingPreflight::filter_rejection_reasons(
					$failure->reasons(),
					$is_terminal ? $terminal_code : ''
				);

				if ( $is_terminal ) {
					$is_no_releases = 'no_releases' === $primary;

					return self::inspected_candidate_result(
						new ReleaseTrackingPreflight(
							$is_no_releases
								? ReleaseTrackingPreflight::RELEASE_UNAVAILABLE
								: ReleaseTrackingPreflight::INVALID_RELEASE_ASSETS,
							$package_root,
							reason_code: $terminal_code,
							rejection_reasons: $collected
						),
						$candidate_tag,
						$candidate_version,
						$terminal_code,
						$collected
					);
				}

				// Look past the newest release once, then stop. The newest release is the one named,
				// even when the older one failed differently: it is the release the maintainer last published.
				if ( null === $newest ) {
					$compat                    = $this->require_release_bridge()->last_compatibility_requirements();
					$newest                    = $candidate;
					$raw_reasons               = $collected;
					$raw_reason                = $collected[0] ?? $primary;
					$detail                    = $collected[0] ?? null;
					$newest_requires_php       = in_array( 'archive_php_requirement_incompatible', $collected, true ) ? ( $compat['requires_php'] ?? '' ) : '';
					$newest_requires_wordpress = in_array( 'archive_wordpress_requirement_incompatible', $collected, true ) ? ( $compat['requires_wordpress'] ?? '' ) : '';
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
			array() !== $raw_reasons ? $raw_reasons : $rejected->rejection_reasons(),
			requires_php: $newest_requires_php,
			requires_wordpress: $newest_requires_wordpress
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
	 *   release_url_missing: bool,
	 *   requires_php: string,
	 *   requires_wordpress: string
	 * }
	 */
	private static function inspected_candidate_result(
		ReleaseTrackingPreflight $preflight,
		string $release_tag = '',
		string $release_version = '',
		string $raw_rejection_reason = '',
		array $raw_rejection_reasons = array(),
		bool $release_url_missing = false,
		string $requires_php = '',
		string $requires_wordpress = ''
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
			'requires_php'          => $requires_php,
			'requires_wordpress'    => $requires_wordpress,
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
			'archive_php_requirement_incompatible',
			'archive_wordpress_requirement_incompatible',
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
