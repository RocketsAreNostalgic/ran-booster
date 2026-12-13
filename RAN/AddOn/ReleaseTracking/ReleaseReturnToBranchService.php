<?php
/**
 * Release-to-Branch preview, branch lookup, and confirmed branch-return orchestration service.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\AddOn\ReleaseTracking;

use InvalidArgumentException;
use RAN\AdoptionIdentity;
use RAN\Deployment\AdmittedBranchHostAdapter;
use RAN\Deployment\CredentialShapedRef;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Deployment\PackageInstalledAction;
use RAN\Deployment\PackageMutationGuard;
use RAN\Logging\BoosterLogger;
use RAN\Package;
use RAN\PackageArtifactLimit;
use RAN\PackageSource;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\GitReferenceSyntax;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\ReleaseRecheck;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchStageFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentDeclaration;
use RAN\WPBranchUpdater\V1\Runtime\BranchUpdater;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;
use Throwable;

/**
 * Coordinates Release-to-Branch readiness checks, archive preview, branch lookup, and confirmed branch replacement without HTTP or nonce coupling.
 *
 * @internal Core release-tracking return-to-branch collaborator.
 */
final readonly class ReleaseReturnToBranchService {
	public const string SOURCE_CHANGED_MESSAGE = 'Package settings changed after this browser page was opened. Refresh this browser page, review the current settings, then try again.';

	/** @var \Closure(Package): list<RepositoryReference> */
	private \Closure $resolve_repositories;

	/** @var \Closure(string, string): void */
	private \Closure $invalidate_native;

	/** @var \Closure(string): ?string */
	private \Closure $public_lookup_profile;

	/** @var \Closure(): bool */
	private \Closure $credential_authority_held;

	/** @var \Closure(array<string, mixed>, ?array{profile_id: string}): (array<string, mixed>|string) */
	private \Closure $resolve_branch;

	/**
	 * @param callable(Package): list<RepositoryReference>                                        $resolve_repositories
	 * @param callable(string, string): void                                                      $invalidate_native
	 * @param callable(string): ?string                                                           $public_lookup_profile
	 * @param callable(): bool                                                                    $credential_authority_held
	 * @param callable(array<string, mixed>, ?array{profile_id: string}): (array<string, mixed>|string) $resolve_branch
	 */
	public function __construct(
		private PluginRepository $plugins,
		private ThemeRepository $themes,
		private ManagedReleaseStore $store,
		private ManagedReleaseTargetRegistrar $registrar,
		private WordPressUpdaterLock $updater_lock,
		private ProviderRegistry $providers,
		private WordPressCorePackageExecutor $branch_executor,
		private string $maintenance_path,
		private ReleaseTrackingReadService $reader,
		callable $resolve_repositories,
		callable $invalidate_native,
		private bool $invalidate_native_overridden,
		callable $public_lookup_profile,
		callable $credential_authority_held,
		callable $resolve_branch
	) {
		$this->resolve_repositories      = \Closure::fromCallable( $resolve_repositories );
		$this->invalidate_native         = \Closure::fromCallable( $invalidate_native );
		$this->public_lookup_profile     = \Closure::fromCallable( $public_lookup_profile );
		$this->credential_authority_held = \Closure::fromCallable( $credential_authority_held );
		$this->resolve_branch            = \Closure::fromCallable( $resolve_branch );
	}

	/** Report whether the package's provider is available with Archive API v2+ support for Return to Branch. */
	public function return_provider_available( string $type, string $identifier ): bool {
		try {
			return $this->has_v2_branch_provider( $this->reader->package( $type, $identifier ) );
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
	public function preview(
		string $type,
		string $identifier,
		int $expected_source_revision,
		Package $authorized_package,
		string $target_branch
	): array {
		$live = $this->recheck_return_package( $type, $identifier, $expected_source_revision, $authorized_package );
		if ( null === $live ) {
			return self::preview_error( 'source_changed' );
		}
		$blocker = $this->return_preflight_blocker( $type, $identifier, $expected_source_revision, $live );

		return '' !== $blocker ? self::preview_error( $blocker ) : $this->resolve_and_preview_branch( $type, $identifier, $live, $target_branch, true );
	}

	/**
	 * Resolve and verify a target branch (or repository default branch when empty) for the
	 * Switch to branch panel's Look up action without mutating package state.
	 *
	 * @return array{successful:bool,code:string,branch?:string,commit?:string,short_commit?:string,is_default?:bool,rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string}
	 */
	public function lookup_branch(
		string $type,
		string $identifier,
		int $expected_source_revision,
		Package $authorized_package,
		string $target_branch
	): array {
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
		if ( ! $repository->private && null === $repository->credential_id && ( $this->credential_authority_held )() ) {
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
			$resolved = ( $this->resolve_branch )( $request, $trusted_public_lookup );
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

	/**
	 * Switch an authorized release-managed package back to Branch under the updater lock.
	 *
	 * @param array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool}|null $confirmed_return
	 */
	public function execute_return(
		string $type,
		string $identifier,
		int $expected_source_revision,
		Package $authorized_package,
		?array $confirmed_return,
		int $actor_user_id
	): ReleaseTrackingResult {
		$package = $this->recheck_return_package( $type, $identifier, $expected_source_revision, $authorized_package );
		if ( null === $package ) {
			return self::failure_result( 'source_changed' );
		}
		$blocker = $this->return_preflight_blocker( $type, $identifier, $expected_source_revision, $package, include_expired_lock: false );
		if ( '' !== $blocker ) {
			return self::failure_result( $blocker );
		}
		$adoption_token = AdoptionIdentity::of( $package );
		if ( null !== $this->registrar->target( $type, $identifier ) || null === $adoption_token ) {
			return self::failure_result( 'branch_switch_unavailable' );
		}

		// O1: Run programmatic fallback preview before acquiring the global updater lock.
		if ( null === $confirmed_return ) {
			$preview = $this->resolve_and_preview_branch( $type, $identifier, $package, (string) $package->get_branch(), false );
			if ( ! $preview['successful'] ) {
				return self::failure_result( $preview['code'] );
			}
			if ( 'older' === ( $preview['relationship'] ?? '' ) ) {
				return self::failure_result( DeploymentOutcome::CODE_DOWNGRADE_BLOCKED );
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
			return self::failure_result( $validated );
		}

		try {
			$lock_token = $this->updater_lock->acquire( 'return_to_branch' );
		} catch ( Throwable $failure ) {
			if ( ! $failure instanceof DeploymentStorageFailure && $failure instanceof RuntimeException ) {
				return self::failure_result( DeploymentOutcome::CODE_LOCK_UNAVAILABLE );
			}
			BoosterLogger::log_exception(
				'Return-to-branch updater lock acquisition failed.',
				$failure,
				array(
					'operation' => $type,
					'step'      => 'return_to_branch_lock_acquire',
				)
			);

			return self::failure_result( 'branch_switch_unavailable' );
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
						$actor_user_id,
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
			return self::failure_result( 'management_state_uncertain' );
		}
		if ( null !== $failure_code ) {
			return self::failure_result( $failure_code );
		}

		// The branch runner verified the confirmed commit and version; announce only once the updater lock is released.
		PackageInstalledAction::announce( $type, $identifier, 'branch', 'switch', $validated['branch_version'], $validated['installed_version'], $validated['branch'], $validated['commit'] );

		return ReleaseTrackingResult::succeeded( 'branch_restored', 'Branch-based package management is restored.' );
	}

	/** Map a closed return-to-branch or shared pre-install blocker code to a ReleaseTrackingResult. */
	public static function failure_result( string $code ): ReleaseTrackingResult {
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

	/** Log and construct the closed source-paused refusal shared by release mutations. */
	public static function source_paused(): ReleaseTrackingResult {
		BoosterLogger::log(
			'release operation refused',
			array(
				'event'        => 'release_operation_refused',
				'outcome_code' => DeploymentOutcome::CODE_SOURCE_PAUSED,
			)
		);

		return ReleaseTrackingResult::failed( DeploymentOutcome::CODE_SOURCE_PAUSED, 'Updates are paused by a site setting.' );
	}

	/** @return array{successful:false,code:string} */
	public static function preview_error( string $code ): array {
		return array(
			'successful' => false,
			'code'       => $code,
		);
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

	private function recheck_return_package( string $type, string $identifier, int $expected_source_revision, Package $authorized_package ): ?Package {
		try {
			$live = $this->reader->package( $type, $identifier );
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
			? ( $this->resolve_repositories )( $package )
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
}
