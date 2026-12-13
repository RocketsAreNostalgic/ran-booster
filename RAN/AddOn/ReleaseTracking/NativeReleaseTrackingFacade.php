<?php
/**
 * Administrator facade over Core-owned release tracking state and transitions.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\AddOn\ReleaseTracking;

use InvalidArgumentException;
use RAN\Activity\ActivityStore;
use RAN\Admin\CredentialAuthority;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\Admin\ReleaseManagement\SwitchToReleasesCheckStore;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentOutcome;
use RAN\Logging\BoosterLogger;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\Runtime\RuntimeSupport;
use RAN\Runtime\UnsupportedRuntimeException;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\ReleaseRecheck;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;
use Throwable;

/**
 * Administrator facade over Core-owned source state and native update runtime.
 *
 * Enforces capability/nonce authorization and delegates read projection, release mutations,
 * and return-to-branch workflows to HTTP-free internal collaborators.
 *
 * @phpstan-import-type StoredSwitchCheckRecord from SwitchToReleasesCheckStore
 * @phpstan-import-type LookupFailure from ReleaseTrackingReadService
 * @phpstan-import-type SwitchReadinessResult from ReleaseTrackingReadService
 */
final class NativeReleaseTrackingFacade implements ReleaseTrackingFacade {
	/** @var \Closure(string): bool */
	private readonly \Closure $can_manage;

	/** @var \Closure(string, string): bool */
	private readonly \Closure $verify_nonce;

	/** @var \Closure(string): ?string */
	private readonly \Closure $public_lookup_profile;

	private readonly ManagedReleaseTargetRegistrar $registrar;
	private readonly ?SwitchToReleasesCheckStore $switch_check_store;
	private readonly ReleaseTrackingReadService $reader;
	private readonly ReleaseTrackingMutationService $mutations;
	private readonly ReleaseReturnToBranchService $return_service;

	private ?string $anonymous_rate_limit_provider = null;
	/** @var array{provider:string,retry_at:int|null}|null */
	private ?array $lookup_rate_limit        = null;
	private ?string $lookup_provider_failure = null;

	/**
	 * @param callable(string): bool|null                                                                                                         $can_manage
	 * @param callable(string, string): bool|null                                                                                                 $verify_nonce
	 * @param callable(string, string): mixed|null                                                                                                $refresh_target
	 * @param callable(): bool|null                                                                                                               $metadata_eligible
	 * @param callable(string, string): void|null                                                                                                 $invalidate_native
	 * @param callable(string): ?string|null                                                                                                      $public_lookup_profile
	 * @param callable(string, string): mixed|null                                                                                                $check_without_offer
	 * @param callable(string, string, string, string, bool, string, ?array{artifact_identity:string,artifact_sha256:string,installed_version:string}): string|null $switch_install Installs one exact release.
	 */
	public function __construct(
		PluginRepository $plugins,
		ThemeRepository $themes,
		ManagedReleaseStore $store,
		ManagedReleaseTargetRegistrar $registrar,
		WordPressUpdaterLock $updater_lock,
		ProviderRegistry $providers,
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
		$this->registrar          = $registrar;
		$this->switch_check_store = $switch_check_store;
		$resolved_source_guard    = $source_guard ?? new RepositorySourceGuard();
		$resolved_maintenance     = null !== $maintenance_path && '' !== trim( $maintenance_path )
			? $maintenance_path
			: ( ( defined( 'ABSPATH' ) ? ABSPATH : sys_get_temp_dir() . '/' ) . '.maintenance' );

		$this->can_manage = null === $can_manage
			? static fn ( string $type ): bool => current_user_can( 'manage_options' )
				&& current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' )
			: \Closure::fromCallable( $can_manage );

		$this->verify_nonce = null === $verify_nonce
			? static fn ( string $nonce, string $action ): bool => false !== wp_verify_nonce( $nonce, $action )
			: \Closure::fromCallable( $verify_nonce );

		$this->public_lookup_profile = null === $public_lookup_profile
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The public lookup resolver callback receives a provider code; the default resolver deliberately returns no profile.
			? static fn ( string $provider ): ?string => null
			: \Closure::fromCallable( $public_lookup_profile );

		// Checks one target and updates only its cached offer; the rest of WordPress's update check stays (#1267).
		$resolved_refresh_target = null === $refresh_target
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The shared release updater owns this documented scoped refresh filter.
			? static fn ( string $type, string $identifier ): mixed => apply_filters( 'ran_wp_release_updater_refresh_target_v1', null, $type, $identifier )
			: \Closure::fromCallable( $refresh_target );

		$resolved_metadata_eligible = null === $metadata_eligible
			? static fn (): bool => true
			: \Closure::fromCallable( $metadata_eligible );

		$resolved_invalidate_native = null === $invalidate_native
			? static function ( string $type, string $identifier ): void {
				ReleaseRecheck::request( $type, $identifier );
			}
			: \Closure::fromCallable( $invalidate_native );

		$resolved_switch_install = null === $switch_install
			? \Closure::fromCallable( array( ManagedReleaseTargetRegistrar::class, 'install_release' ) )
			: \Closure::fromCallable( $switch_install );

		// One completed read-only check per package a minute: each call does full discovery and keeps no cache.
		$check_cooldown = null === $check_without_offer;

		$this->reader = new ReleaseTrackingReadService(
			$plugins,
			$themes,
			$store,
			$registrar,
			$providers,
			$resolved_source_guard,
			$resolved_metadata_eligible,
			null !== $metadata_eligible,
			$check_cooldown,
			$this->release_browser_repositories( ... )
		);

		$this->mutations = new ReleaseTrackingMutationService(
			$plugins,
			$themes,
			$store,
			$registrar,
			$updater_lock,
			$this->reader,
			$resolved_refresh_target,
			$resolved_invalidate_native,
			$check_without_offer,
			$check_cooldown,
			$resolved_switch_install,
			$resolved_maintenance
		);

		$this->return_service = new ReleaseReturnToBranchService(
			$plugins,
			$themes,
			$store,
			$registrar,
			$updater_lock,
			$providers,
			$branch_executor ?? new WordPressCorePackageExecutor(),
			$resolved_maintenance,
			$this->reader,
			$this->release_browser_repositories( ... ),
			$resolved_invalidate_native,
			null !== $invalidate_native,
			$this->public_lookup_profile,
			static fn (): bool => CredentialAuthority::held(),
			static function ( array $request, ?array $trusted_public_lookup ) use ( $providers ): array|string {
				try {
					return ( new PackageRepositoryRequestResolver( $providers ) )->resolve_branch( $request, $trusted_public_lookup );
				} catch ( RuntimeException $failure ) {
					if ( PackageRepositoryRequestResolver::CODE_REPOSITORY_IDENTITY_MISMATCH === $failure->getCode() ) {
						return DeploymentOutcome::CODE_PROVIDER_REPOSITORY_CHANGED;
					}

					throw $failure;
				}
			}
		);
	}

	#[\Override]
	public function nonce_action(
		string $operation,
		string $type,
		string $identifier,
		int $source_revision,
		string $channel = ''
	): string {
		return $this->nonce_scope( $operation, $type, $identifier, $source_revision, $channel, $this->reader->package( $type, $identifier ) );
	}

	#[\Override]
	public function status( string $type, string $identifier ): ReleaseTrackingStatus {
		RuntimeSupport::assert_managed_operations_allowed();

		return $this->reader->project_status( $type, $identifier );
	}

	#[\Override]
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
			$statuses[ $identifier ] = $this->reader->project_status( $type, $identifier );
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
		return $this->reader->release_adoption_ready( $type, $package, $configuration );
	}

	#[\Override]
	public function preflight(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $channel,
		string $nonce
	): ?ReleaseTrackingPreflight {
		$this->reset_lookup_failure();
		$package = $this->authorized( 'preflight', $type, $identifier, $expected_source_revision, $nonce, $channel );
		if ( ! RuntimeSupport::current()->allows_managed_operations()
			|| ! $this->reader->valid_channel( $channel )
			|| null === $package ) {
			return null;
		}

		try {
			$outcome = $this->reader->branch_preflight(
				$type,
				$identifier,
				$expected_source_revision,
				$channel,
				$package,
				$this->reader->eligibility( $type, $identifier, $package )
			);
			$this->apply_lookup_failure( $outcome['failure'] );

			return $outcome['preflight'];
		} catch ( Throwable ) {
			return null;
		}
	}

	/** List published release candidates for an authorized managed package. */
	public function list_candidates(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $channel,
		string $nonce
	): ?RepositoryReleaseCandidateList {
		$this->reset_lookup_failure();
		$package = $this->authorized( 'list_candidates', $type, $identifier, $expected_source_revision, $nonce, $channel );
		if ( ! RuntimeSupport::current()->allows_managed_operations()
			|| ! $this->reader->valid_channel( $channel )
			|| null === $package ) {
			return null;
		}

		$outcome = $this->reader->list_candidates( $type, $package, $expected_source_revision, $channel );
		$this->apply_lookup_failure( $outcome['failure'] );

		return $outcome['candidates'];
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

	/** Inspect one chosen published release candidate for an authorized managed package. */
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
			|| ! $this->reader->valid_channel( $channel )
			|| null === $package ) {
			return null;
		}

		$outcome = $this->reader->inspect_candidate( $type, $identifier, $package, $expected_source_revision, $release_id, $tag, $channel );
		$this->apply_lookup_failure( $outcome['failure'] );

		return $outcome['preflight'];
	}

	/** @param array{identity:string,tag:string,version:string,installed_version?:string,confirmation?:array{artifact_identity:string,artifact_sha256:string,installed_version:string}}|null $confirmed_release Core confirmation, bound by the admin nonce. */
	#[\Override]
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
			return self::multisite_unavailable();
		}

		$package = $this->authorized( 'enable', $type, $identifier, $expected_source_revision, $nonce );
		if ( ! $this->reader->valid_channel( $channel ) || null === $package ) {
			return ReleaseTrackingResult::failed( 'forbidden', 'Release tracking could not be enabled.' );
		}

		return $this->mutations->enable(
			$type,
			$identifier,
			$expected_source_revision,
			$channel,
			$package,
			$confirmed_older_release_identity,
			$confirmed_older_release_tag,
			$confirmed_release,
			self::current_actor_user_id(),
			null === $this->switch_check_store
				? null
				: fn ( string $enabled_type, Package $enabled_package ) => $this->switch_check_store->clear( $enabled_type, $enabled_package )
		);
	}

	/**
	 * Switch a release-managed package between Stable and Preview tracks under the updater lock.
	 *
	 * Fails closed with management_state_uncertain whenever the updater lock cannot be released,
	 * even if the storage change committed, so callers never treat an occupied lock as clean success.
	 */
	#[\Override]
	public function change_channel(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $channel,
		string $nonce
	): ReleaseTrackingResult {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return self::multisite_unavailable();
		}

		$package = $this->authorized( 'change_channel', $type, $identifier, $expected_source_revision, $nonce );
		if ( ! $this->reader->valid_channel( $channel ) || null === $package ) {
			return ReleaseTrackingResult::failed( 'forbidden', 'The release track could not be changed.' );
		}

		return $this->mutations->change_channel(
			$type,
			$identifier,
			$expected_source_revision,
			$channel,
			$package,
			self::current_actor_user_id()
		);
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
			|| ! ( $this->can_manage )( $type ) ) {
			return 'failed';
		}

		return $this->mutations->set_deployment_policy_manual( $type, $identifier, $expected_source_revision, $expected_channel );
	}

	/** @internal Refresh releases right after a non-skipped settings save, bypassing the standalone read-only cooldown. */
	public function refresh_after_save(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $nonce
	): ReleaseTrackingResult {
		return ActivityStore::announce_after(
			fn (): ReleaseTrackingResult => $this->checked_refresh( $type, $identifier, $expected_source_revision, $nonce, true )
		);
	}

	#[\Override]
	public function refresh(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $nonce
	): ReleaseTrackingResult {
		// The updater loop and this result come before any ran_booster_activity_recorded listener.
		return ActivityStore::announce_after(
			fn (): ReleaseTrackingResult => $this->checked_refresh( $type, $identifier, $expected_source_revision, $nonce, false )
		);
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
			$package = $this->reader->package( $type, $identifier );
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
			$package = $this->reader->package( $type, $identifier );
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
	 * @return SwitchReadinessResult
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

	/** Report whether the package's provider is available with Archive API v2+ support for Return to Branch. */
	public function return_provider_available( string $type, string $identifier ): bool {
		return $this->return_service->return_provider_available( $type, $identifier );
	}

	/** @internal Report whether the target currently owns an unresolved branch deployment attempt. */
	public function has_unresolved_attempt( string $type, string $identifier ): bool {
		return $this->registrar->has_unresolved_attempt( $type, $identifier );
	}

	/**
	 * Preview switching a release-managed package to a target branch by downloading,
	 * validating, and unconditionally discarding the branch archive (PU-024).
	 *
	 * @return array{successful:bool,code:string,branch?:string,commit?:string,branch_version?:string,installed_version?:string,relationship?:'newer'|'same'|'older',rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string}
	 */
	public function preview_return_to_branch( string $type, string $identifier, int $expected_source_revision, string $target_branch, string $nonce ): array {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return ReleaseReturnToBranchService::preview_error( UnsupportedRuntimeException::ERROR_CODE );
		}
		$package = $this->authorized( 'return_preflight', $type, $identifier, $expected_source_revision, $nonce );
		if ( null === $package ) {
			return ReleaseReturnToBranchService::preview_error( 'forbidden' );
		}

		return $this->return_service->preview( $type, $identifier, $expected_source_revision, $package, $target_branch );
	}

	/**
	 * Resolve and verify a target branch (or repository default branch when empty) for the
	 * Switch to branch panel's Look up action without mutating package state.
	 *
	 * @return array{successful:bool,code:string,branch?:string,commit?:string,short_commit?:string,is_default?:bool,rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string}
	 */
	public function lookup_return_branch( string $type, string $identifier, int $expected_source_revision, string $target_branch, string $nonce ): array {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return ReleaseReturnToBranchService::preview_error( UnsupportedRuntimeException::ERROR_CODE );
		}
		$package = $this->authorized( 'return_preflight', $type, $identifier, $expected_source_revision, $nonce );
		if ( null === $package ) {
			return ReleaseReturnToBranchService::preview_error( 'forbidden' );
		}

		return $this->return_service->lookup_branch( $type, $identifier, $expected_source_revision, $package, $target_branch );
	}

	/**
	 * @param array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool}|null $confirmed_return
	 */
	#[\Override]
	public function return_to_branch( string $type, string $identifier, int $expected_source_revision, string $nonce, ?array $confirmed_return = null ): ReleaseTrackingResult {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return self::multisite_unavailable();
		}

		$package = $this->authorized( 'return_to_branch', $type, $identifier, $expected_source_revision, $nonce );
		if ( null === $package ) {
			return ReleaseReturnToBranchService::failure_result( 'forbidden' );
		}

		return $this->return_service->execute_return(
			$type,
			$identifier,
			$expected_source_revision,
			$package,
			$confirmed_return,
			self::current_actor_user_id()
		);
	}

	private function checked_refresh( string $type, string $identifier, int $expected_source_revision, string $nonce, bool $bypass_check_cooldown ): ReleaseTrackingResult {
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return self::multisite_unavailable();
		}

		$package = $this->authorized( 'refresh', $type, $identifier, $expected_source_revision, $nonce );
		if ( null === $package ) {
			return ReleaseTrackingResult::failed( 'forbidden', 'Release tracking could not be refreshed.' );
		}

		return $this->mutations->refresh( $type, $identifier, $expected_source_revision, $package, $bypass_check_cooldown );
	}

	/** @return SwitchReadinessResult */
	private function evaluate_switch_readiness(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $channel,
		string $nonce
	): array {
		$this->reset_lookup_failure();
		$base = ReleaseTrackingReadService::switch_readiness_base( $channel );

		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return array_merge( $base, array( 'code' => UnsupportedRuntimeException::ERROR_CODE ) );
		}
		if ( ! $this->reader->valid_channel( $channel ) ) {
			return array_merge( $base, array( 'code' => 'invalid_request' ) );
		}
		$package = $this->authorized( 'preflight', $type, $identifier, $expected_source_revision, $nonce, $channel );
		if ( null === $package ) {
			return array_merge( $base, array( 'code' => 'forbidden' ) );
		}
		if ( PackageSource::BRANCH !== $package->get_source() || $expected_source_revision !== $package->get_source_revision() ) {
			return array_merge( $base, array( 'code' => 'source_changed' ) );
		}
		$check_context = $this->switch_check_store?->capture_context( $type, $package, $this->effective_lookup_profile_id( $package ) );
		$outcome       = $this->reader->evaluate_switch_readiness(
			$type,
			$identifier,
			$package,
			$expected_source_revision,
			$channel,
			$check_context
		);
		$this->apply_lookup_failure( $outcome['failure'] );

		return $outcome['result'];
	}

	private function nonce_scope( string $operation, string $type, string $identifier, int $source_revision, string $channel, Package $package ): string {
		$token     = AdoptionIdentity::of( $package ) ?? throw new InvalidArgumentException( 'The adoption identity is unavailable.' );
		$preflight = in_array( $operation, array( 'preflight', 'list_candidates', 'inspect_candidate' ), true );
		if ( ! in_array( $operation, array( 'preflight', 'list_candidates', 'inspect_candidate', 'enable', 'refresh', 'change_channel', 'return_to_branch', 'return_preflight' ), true )
			|| ! in_array( $type, array( 'plugin', 'theme' ), true )
			|| '' === $identifier
			|| $source_revision < 1
			|| ( $preflight && ! $this->reader->valid_channel( $channel ) )
			|| ( ! $preflight && '' !== $channel ) ) {
			throw new InvalidArgumentException( 'The release tracking nonce scope is invalid.' );
		}

		$action = 'ran-booster-release-tracking-' . $operation . '-' . $type . '-' . $identifier . '-' . $source_revision . '-' . $token;

		return $preflight ? $action . '-' . $channel : $action;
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
			$package = $this->reader->package( $type, $identifier );

			return ( $this->verify_nonce )(
				$nonce,
				$this->nonce_scope( $operation, $type, $identifier, $source_revision, $channel, $package )
			) ? $package : null;
		} catch ( Throwable ) {
			return null;
		}
	}

	private function reset_lookup_failure(): void {
		$this->lookup_rate_limit             = null;
		$this->lookup_provider_failure       = null;
		$this->anonymous_rate_limit_provider = null;
	}

	/** @param LookupFailure $failure */
	private function apply_lookup_failure( array $failure ): void {
		$this->lookup_rate_limit             = $failure['rate_limit'];
		$this->lookup_provider_failure       = $failure['provider_failure'];
		$this->anonymous_rate_limit_provider = $failure['anonymous_rate_limit_provider'];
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
				: array( $repository, $repository->with_credential( $profile_id ) );
		}
		if ( null !== $profile_id ) {
			return array( $repository->with_credential( $profile_id ) );
		}

		return array( $repository );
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

	private static function multisite_unavailable(): ReleaseTrackingResult {
		return ReleaseTrackingResult::failed(
			UnsupportedRuntimeException::ERROR_CODE,
			'Release tracking is unavailable on WordPress Multisite.'
		);
	}

	private static function current_actor_user_id(): int {
		return function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	}
}
