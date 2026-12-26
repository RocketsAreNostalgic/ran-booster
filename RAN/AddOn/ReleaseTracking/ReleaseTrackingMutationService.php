<?php
/**
 * Release-tracking mutation and updater-lock orchestration service (enable, channel change, manual policy, refresh).
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\AddOn\ReleaseTracking;

use InvalidArgumentException;
use RAN\Activity\ActivityRequest;
use RAN\Activity\ActivityStore;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Deployment\PackageInstalledAction;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\PackageSourceGate;
use RAN\Logging\BoosterLogger;
use RAN\Package;
use RAN\PackageArtifactLimit;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseSubdirectoryNotSupported;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\ReleaseRecheck;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;
use Throwable;

/**
 * Coordinates nonce-free release-tracking transitions and scoped release checks under Core's updater lock.
 *
 * @internal Core release-tracking mutation collaborator.
 */
final readonly class ReleaseTrackingMutationService {
	public const string SOURCE_CHANGED_MESSAGE = 'Package settings changed after this browser page was opened. Refresh this browser page, review the current settings, then try again.';
	private const string SUBDIRECTORY_MESSAGE  = 'Published releases require this plugin or theme to be at the repository root. Return to Branch to keep using its configured repository subdirectory.';
	/** Closed return-to-branch codes classified as pre-install refusals. */
	private const array RETURN_REFUSED_CODES = array(
		'source_changed',
		'policy_disabled',
		'policy_forced_off',
		DeploymentOutcome::CODE_POLICY_BLOCKED,
		DeploymentOutcome::CODE_SOURCE_PAUSED,
		DeploymentOutcome::CODE_DOWNGRADE_BLOCKED,
		DeploymentOutcome::CODE_LOCK_UNAVAILABLE,
		'branch_switch_unavailable',
		'invalid_branch',
		'branch_selection_changed',
		'operation_in_progress',
		'forbidden',
		DeploymentOutcome::CODE_DEPLOYMENT_MAINTENANCE_ACTIVE,
	);

	/** @var (\Closure(string, string): mixed)|null */
	private ?\Closure $refresh_target;

	/** @var (\Closure(string, string): void)|null */
	private ?\Closure $invalidate_native;

	/** @var (\Closure(string, string): mixed)|null */
	private ?\Closure $check_without_offer;

	/** @var (\Closure(string, string, string, string, bool, string, ?array{artifact_identity:string,artifact_sha256:string,installed_version:string}): string)|null */
	private ?\Closure $switch_install;

	/**
	 * @param (callable(string, string): mixed)|null                                                                                               $refresh_target
	 * @param (callable(string, string): void)|null                                                                                                $invalidate_native
	 * @param (callable(string, string): mixed)|null                                                                                               $check_without_offer
	 * @param (callable(string, string, string, string, bool, string, ?array{artifact_identity:string,artifact_sha256:string,installed_version:string}): string)|null $switch_install
	 */
	public function __construct(
		private PluginRepository $plugins,
		private ThemeRepository $themes,
		private ManagedReleaseStore $store,
		private ManagedReleaseTargetRegistrar $registrar,
		private WordPressUpdaterLock $updater_lock,
		private ProviderRegistry $providers,
		private WordPressCorePackageExecutor $branch_executor,
		private ReleaseTrackingReadService $reader,
		?callable $refresh_target = null,
		?callable $invalidate_native = null,
		?callable $check_without_offer = null,
		private bool $check_cooldown = true,
		?callable $switch_install = null,
		private string $maintenance_path = '',
		private ?ActivityStore $activity = null
	) {
		$this->refresh_target      = null === $refresh_target ? null : \Closure::fromCallable( $refresh_target );
		$this->invalidate_native   = null === $invalidate_native ? null : \Closure::fromCallable( $invalidate_native );
		$this->check_without_offer = null === $check_without_offer ? null : \Closure::fromCallable( $check_without_offer );
		$this->switch_install      = null === $switch_install ? null : \Closure::fromCallable( $switch_install );
	}

	/**
	 * Switch an authorized Branch package to Published Releases by installing the verified exact release.
	 *
	 * @param array{identity:string,tag:string,version:string,installed_version?:string,confirmation?:array{artifact_identity:string,artifact_sha256:string,installed_version:string}}|null $confirmed_release
	 * @param (callable(string, Package): void)|null $on_enabled Best-effort callback invoked after release_enabled commits.
	 */
	public function enable(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $channel,
		Package $package,
		string $confirmed_older_release_identity,
		string $confirmed_older_release_tag,
		?array $confirmed_release,
		int $actor_user_id,
		?callable $on_enabled = null
	): ReleaseTrackingResult {
		$early_blocker = PackageMutationGuard::pre_install_blocker( $type, '', PackageSource::RELEASE_ASSET, check_file_mods: true );
		if ( null !== $early_blocker ) {
			return $this->enable_blocker_result( $early_blocker );
		}
		if ( DeploymentPolicy::DISABLED === $package->get_deployment_policy() ) {
			return ReleaseTrackingResult::failed( 'policy_disabled', 'Updates are disabled for this package.' );
		}
		try {
			$availability = $this->reader->release_source_available( $type, $package );
			if ( false === $availability ) {
				return ReleaseTrackingResult::failed( 'release_repository_conflict', 'Published releases require exclusive use of this provider repository.' );
			}
			if ( null === $availability ) {
				return ReleaseTrackingResult::failed( 'release_unavailable', 'Release tracking could not be enabled.' );
			}
			$eligibility = $this->reader->eligibility( $type, $identifier, $package );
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
			$header_file   = $this->reader->header_file( $type, $identifier );
			$configuration = new ManagedReleaseConfiguration( $package_root, $header_file, $channel );
			$live          = $this->reader->package( $type, $identifier );
			if ( null === AdoptionIdentity::of( $live ) || AdoptionIdentity::of( $live ) !== AdoptionIdentity::of( $package ) || $expected_source_revision !== $live->get_source_revision() ) {
				return ReleaseTrackingResult::failed( 'source_changed', self::SOURCE_CHANGED_MESSAGE );
			}
			if ( isset( $confirmed_release['installed_version'] ) && $confirmed_release['installed_version'] !== $live->get_version() ) {
				return ReleaseTrackingResult::failed( 'release_selection_changed', 'The installed version changed.' );
			}
			$blocker = PackageMutationGuard::pre_install_blocker( $type, $package_root, PackageSource::RELEASE_ASSET, $identifier, check_file_mods: true, unresolved_attempt: $this->registrar->has_unresolved_attempt( ... ), check_maintenance: true, maintenance_path: $this->maintenance_path );
			if ( null !== $blocker ) {
				return $this->enable_blocker_result( $blocker );
			}
			if ( ! $this->registrar->admit_switch( $type, $live, $configuration, $actor_user_id, $confirmed_release['installed_version'] ?? '' ) ) {
				return ReleaseTrackingResult::failed( 'release_unavailable', 'Release tracking could not be enabled.' );
			}

			$installed = 'unsupported';
			try {
				// Existing facade callers can still ask Core to select a release. A Core
				// form already supplies the release the operator chose.
				if ( null === $confirmed_release ) {
					[ $preflight ] = $this->reader->branch_preflight( $type, $identifier, $expected_source_revision, $channel, $package, $eligibility, false );
					if ( null === $preflight ) {
						return ReleaseTrackingResult::failed( 'source_changed', self::SOURCE_CHANGED_MESSAGE );
					}
					if ( ! $preflight->ready() ) {
						return ReleaseTrackingResult::failed( $preflight->code(), 'Published release assets could not be validated.', $preflight->reason_code(), $preflight->detail_text() );
					}
					$confirmed_release = array(
						'identity' => $preflight->release_identity(),
						'tag'      => $preflight->release_tag(),
						'version'  => $preflight->latest_version(),
					);
				}
				$allow_older = '' !== $confirmed_older_release_identity || '' !== $confirmed_older_release_tag;
				if ( $allow_older && ( ! hash_equals( $confirmed_older_release_identity, $confirmed_release['identity'] ) || ! hash_equals( $confirmed_older_release_tag, $confirmed_release['tag'] ) ) ) {
					return ReleaseTrackingResult::failed( 'release_older', 'The eligible release changed after older-release confirmation.' );
				}
				// Recheck right before WP_Upgrader enters its own maintenance mode for active plugins/themes.
				if ( PackageMutationGuard::maintenance_active( $this->maintenance_path ) ) {
					return $this->enable_blocker_result( 'maintenance_active' );
				}
				try {
					$installed = null !== $this->switch_install
						? ( $this->switch_install )( $type, $identifier, $confirmed_release['identity'], $confirmed_release['tag'], $allow_older, $confirmed_release['version'], $confirmed_release['confirmation'] ?? null )
						: ManagedReleaseTargetRegistrar::install_release( $type, $identifier, $confirmed_release['identity'], $confirmed_release['tag'], $allow_older, $confirmed_release['version'], $confirmed_release['confirmation'] ?? null );
				} catch ( Throwable $failure ) {
					$this->log_mutation_failure( 'Release switch installation failed unexpectedly.', $failure, $type, 'release_switch_install' );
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
				'unsupported', 'runtime_busy', 'filesystem_unavailable', 'filesystem_unsupported', 'discovery_not_admitted', 'offer_token_unavailable', 'runtime_liveness_lost' => 'service_unavailable',
				'maintenance_active' => DeploymentOutcome::CODE_DEPLOYMENT_MAINTENANCE_ACTIVE,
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

			if ( 'release_enabled' === $code && null !== $on_enabled ) {
				try {
					$on_enabled( $type, $live );
				// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- The committed source switch is authoritative; kept check cleanup is best effort.
				} catch ( Throwable ) {
				}
			}

			return 'release_enabled' === $code
				? ReleaseTrackingResult::succeeded( $code, 'Release tracking enabled' )
				: ReleaseTrackingResult::failed( $code, 'Release tracking could not be enabled.' );
		} catch ( Throwable $failure ) {
			$this->log_mutation_failure( 'Release switch failed unexpectedly.', $failure, $type, 'release_switch' );

			return ReleaseTrackingResult::failed( 'release_unavailable', 'Release tracking could not be enabled.' );
		}
	}

	/**
	 * Switch an authorized release-managed package between Stable and Preview tracks under the updater lock.
	 *
	 * Fails closed with management_state_uncertain whenever the updater lock cannot be released,
	 * even if the storage change committed, so callers never treat an occupied lock as clean success.
	 *
	 * @param 'stable'|'prerelease' $channel
	 */
	public function change_channel(
		string $type,
		string $identifier,
		int $expected_source_revision,
		string $channel,
		Package $package,
		int $actor_user_id
	): ReleaseTrackingResult {
		if ( PackageSourceGate::pauses( PackageSource::RELEASE_ASSET, fresh: true ) ) {
			return self::source_paused();
		}
		try {
			if ( ! $this->reader->release_source_supported( $package ) ) {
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
				function () use ( $type, $identifier, $expected_source_revision, $channel, $package, $actor_user_id, &$incompatible ): bool {
					$token   = AdoptionIdentity::of( $package );
					$current = $this->reader->package( $type, $identifier );
					if ( null === $token || AdoptionIdentity::of( $current ) !== $token ) {
						return false;
					}
					if ( ! $this->reader->release_source_supported( $current ) ) {
						$incompatible = true;

						return false;
					}
					$changed = $this->store->change_channel( $type, $identifier, $expected_source_revision, $channel, $actor_user_id, $token );
					if ( $changed ) {
						ManagedReleaseTargetRegistrar::invalidate_cached_offers( $type );
						try {
							$this->request_native_recheck( $type, $identifier );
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
				return self::failure_result( 'management_state_uncertain' );
			}
			if ( ! is_bool( $changed ) ) {
				return ReleaseTrackingResult::failed( 'release_unavailable', 'The release track could not be changed.' );
			}
			if ( $incompatible ) {
				return $this->subdirectory_not_supported();
			}

			return $changed
				? ReleaseTrackingResult::succeeded( 'release_channel_changed', 'Release track changed. The installed package was not changed.' )
				: ReleaseTrackingResult::failed( 'source_changed', self::SOURCE_CHANGED_MESSAGE );
		} catch ( Throwable $failure ) {
			$this->log_mutation_failure( 'Release track change failed unexpectedly.', $failure, $type, 'release_change_channel' );

			return ReleaseTrackingResult::failed( 'release_unavailable', 'The release track could not be changed.' );
		}
	}

	/**
	 * Save only the package deployment policy as Manual under the updater lock,
	 * then register its native target for the chosen-release install in this request.
	 */
	public function set_deployment_policy_manual( string $type, string $identifier, int $expected_source_revision, string $expected_channel ): string {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true )
			|| '' === $identifier
			|| $expected_source_revision < 1
			|| ! $this->reader->valid_channel( $expected_channel ) ) {
			return 'failed';
		}

		$outcome = 'failed';
		$locked  = $this->mutate_with_updater_lock(
			function () use ( $type, $identifier, $expected_source_revision, $expected_channel, &$outcome ): bool {
				$package       = $this->reader->package( $type, $identifier );
				$token         = AdoptionIdentity::of( $package );
				$configuration = $this->store->configuration( $type, $identifier );
				if ( null === $token
					|| PackageSource::RELEASE_ASSET !== $package->get_source()
					|| $expected_source_revision !== $package->get_source_revision()
					|| null === $configuration
					|| $expected_channel !== $configuration->channel() ) {
					$outcome = 'source_changed';

					return false;
				}
				if ( ! $this->reader->release_source_supported( $package ) || ! $this->reader->eligibility( $type, $identifier, $package )->eligible() ) {
					$outcome = 'ineligible';

					return false;
				}
				if ( true !== $this->reader->release_source_available( $type, $package ) ) {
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
						$this->request_native_recheck( $type, $identifier );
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

	/** Run a scoped release check for an authorized release-managed package. */
	public function refresh(
		string $type,
		string $identifier,
		int $expected_source_revision,
		Package $package,
		bool $bypass_check_cooldown = false
	): ReleaseTrackingResult {
		// The updater loop and this result come before any ran_booster_activity_recorded listener.
		return ActivityStore::announce_after(
			function () use ( $type, $identifier, $expected_source_revision, $package, $bypass_check_cooldown ): ReleaseTrackingResult {
				try {
					if ( ! $this->reader->release_source_supported( $package ) ) {
						return $this->subdirectory_not_supported();
					}
					try {
						$configuration = $this->store->configuration( $type, $identifier );
					} catch ( InvalidArgumentException ) {
						return ReleaseTrackingResult::failed( 'release_configuration_invalid', 'Saved release tracking settings are invalid.' );
					}
					if ( PackageSource::RELEASE_ASSET !== $package->get_source()
						|| $expected_source_revision !== $package->get_source_revision()
						|| null === $configuration
						|| null === $this->registrar->target( $type, $identifier ) ) {
						return ReleaseTrackingResult::failed( 'source_changed', self::SOURCE_CHANGED_MESSAGE );
					}
					$this->registrar->forget_check_outcome( $type, $identifier );
					$this->registrar->mark_manual_check( $type, $identifier );
					// Updates are off: the scoped refresh would only skip as disabled, so the read-only check answers first.
					if ( DeploymentPolicy::DISABLED === $package->get_deployment_policy() ) {
						$answer = $this->answer_without_offer( $type, $identifier, $bypass_check_cooldown );
						if ( null !== $answer ) {
							return $answer;
						}
						// An unusable read-only answer leaves no observation that could vouch for the refresh.
						$this->registrar->forget_check_outcome( $type, $identifier );
					}
					// Checks one target and updates only its cached offer; the rest of WordPress's update check stays (#1267).
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The shared release updater owns this documented scoped refresh filter.
					$report = null !== $this->refresh_target ? ( $this->refresh_target )( $type, $identifier ) : apply_filters( 'ran_wp_release_updater_refresh_target_v1', null, $type, $identifier );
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
					$this->log_mutation_failure( 'Release refresh failed unexpectedly.', $failure, $type, 'release_refresh' );

					return ReleaseTrackingResult::failed( 'refresh_failed', 'Published release information could not be refreshed.' );
				}
			}
		);
	}

	/**
	 * Switch an authorized release-managed package back to Branch under the updater lock.
	 *
	 * Records all four outcomes (completed, refused, failed, unconfirmed) in ActivityStore and
	 * holds ran_booster_activity_recorded announcements until the lock and completion work finish.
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
		return ActivityStore::announce_after(
			fn (): ReleaseTrackingResult => $this->perform_return(
				$type,
				$identifier,
				$expected_source_revision,
				$authorized_package,
				$confirmed_return,
				$actor_user_id
			)
		);
	}

	/**
	 * @param array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool}|null $confirmed_return
	 */
	private function perform_return(
		string $type,
		string $identifier,
		int $expected_source_revision,
		Package $authorized_package,
		?array $confirmed_return,
		int $actor_user_id
	): ReleaseTrackingResult {
		$package = $this->reader->recheck_return_package( $type, $identifier, $expected_source_revision, $authorized_package );
		if ( null === $package ) {
			return $this->refuse_return( $type, $identifier, $authorized_package, $actor_user_id, 'return_to_branch_preflight', 'source_changed' );
		}
		$blocker = $this->reader->return_preflight_blocker( $type, $identifier, $expected_source_revision, $package, include_expired_lock: false );
		if ( '' !== $blocker ) {
			return $this->refuse_return( $type, $identifier, $package, $actor_user_id, 'return_to_branch_preflight', $blocker );
		}
		$adoption_token = AdoptionIdentity::of( $package );
		if ( null !== $this->registrar->target( $type, $identifier ) || null === $adoption_token ) {
			return $this->refuse_return( $type, $identifier, $package, $actor_user_id, 'return_to_branch_preflight', 'branch_switch_unavailable' );
		}

		// O1: Run programmatic fallback preview before acquiring the global updater lock.
		if ( null === $confirmed_return ) {
			$preview = $this->reader->resolve_and_preview_branch( $type, $identifier, $package, (string) $package->get_branch(), false );
			if ( ! $preview['successful'] ) {
				return $this->refuse_return( $type, $identifier, $package, $actor_user_id, 'return_to_branch_preflight', $preview['code'] );
			}
			if ( 'older' === ( $preview['relationship'] ?? '' ) ) {
				return $this->refuse_return( $type, $identifier, $package, $actor_user_id, 'return_to_branch_preflight', DeploymentOutcome::CODE_DOWNGRADE_BLOCKED );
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
			return $this->refuse_return( $type, $identifier, $package, $actor_user_id, 'return_to_branch_preflight', $validated );
		}

		$deployed     = false;
		$transitioned = false;
		$failure_code = null;
		$locked       = $this->mutate_with_updater_lock(
			function ( string $lock_token ) use ( $type, $identifier, $expected_source_revision, $package, $adoption_token, $validated, $actor_user_id, &$deployed, &$transitioned, &$failure_code ): bool {
				try {
					if ( ! $this->registrar->admit_return_to_branch( $type, $identifier, $lock_token ) ) {
						$failure_code = 'branch_switch_unavailable';

						return false;
					}

					$outcome = $this->execute_confirmed_return( $type, $identifier, $expected_source_revision, $package, $adoption_token, $lock_token, $validated );
					if ( 'deployed' !== $outcome ) {
						$failure_code = $outcome;

						return false;
					}
					$deployed = true;

					if ( $this->updater_lock->current_token() !== $lock_token ) {
						$failure_code = 'management_state_uncertain';

						return false;
					}

					try {
						$this->store->require_transition_ready();
						$transitioned = $this->store->transition( $type, $identifier, PackageSource::RELEASE_ASSET, $expected_source_revision, PackageSource::BRANCH, null, $actor_user_id, $adoption_token, $validated['branch'] );
					} catch ( Throwable $failure ) {
						$this->log_mutation_failure( 'Return-to-branch storage transition failed after deployment.', $failure, $type, 'return_to_branch_transition' );
						$transitioned = false;
					}
					if ( ! $transitioned ) {
						$failure_code = 'management_state_uncertain';
					}

					return $transitioned;
				} finally {
					$this->registrar->withdraw_return_to_branch( $type, $identifier );
				}
			},
			'return_to_branch',
			'return_to_branch_lock_acquire',
			'return_to_branch',
			$type
		);

		if ( $transitioned ) {
			try {
				if ( null !== $this->invalidate_native ) {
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

		$error_code = match ( true ) {
			'management_state_uncertain' === $locked, DeploymentOutcome::CODE_LOCK_UNAVAILABLE === $locked => $locked,
			null !== $failure_code => $failure_code,
			true !== $locked => $deployed ? 'management_state_uncertain' : 'branch_switch_unavailable',
			default => null,
		};
		if ( null !== $error_code ) {
			if ( DeploymentOutcome::CODE_LOCK_UNAVAILABLE === $locked ) {
				return $this->refuse_return( $type, $identifier, $package, $actor_user_id, 'return_to_branch_lock_acquire', DeploymentOutcome::CODE_LOCK_UNAVAILABLE );
			}
			if ( 'management_state_uncertain' === $error_code ) {
				$this->log_return_to_branch( 'return to branch outcome uncertain', $package, 'return_to_branch', $error_code );
				$this->record_return_activity( $type, $identifier, $package, $actor_user_id, null, 'branch_switch.unconfirmed' );

				return self::failure_result( $error_code );
			}
			if ( in_array( $error_code, self::RETURN_REFUSED_CODES, true ) ) {
				return $this->refuse_return( $type, $identifier, $package, $actor_user_id, 'return_to_branch', $error_code );
			}
			$this->log_return_to_branch( 'return to branch failed', $package, 'return_to_branch', $error_code );
			$this->record_return_activity(
				$type,
				$identifier,
				$package,
				$actor_user_id,
				'failed',
				'wordpress_failed' === $error_code ? DeploymentOutcome::CODE_UPGRADER_FAILED : 'branch_switch_failed'
			);

			return self::failure_result( $error_code );
		}

		// Record Activity before announcing install (symmetric with Branch-to-Releases); announce_after() defers ran_booster_activity_recorded until completion work finishes.
		$this->record_return_activity( $type, $identifier, $package, $actor_user_id, 'succeeded', 'branch_restored' );
		PackageInstalledAction::announce( $type, $identifier, 'branch', 'switch', $validated['branch_version'], $validated['installed_version'], $validated['branch'], $validated['commit'] );
		$this->log_return_to_branch( 'return to branch completed', $package, 'return_to_branch_transition', 'branch_restored' );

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

	private function enable_blocker_result( string $blocker ): ReleaseTrackingResult {
		return match ( $blocker ) {
			'self_update_blocked' => ReleaseTrackingResult::failed( 'forbidden', 'Release tracking could not be enabled.' ),
			'maintenance_active' => ReleaseTrackingResult::failed( 'operation_in_progress', 'A WordPress maintenance file is present.' ),
			default => self::failure_result( ReturnToBranchHostAdapter::blocker_code( $blocker ) ),
		};
	}

	private function request_native_recheck( string $type, string $identifier ): void {
		if ( null !== $this->invalidate_native ) {
			( $this->invalidate_native )( $type, $identifier );
		} else {
			ReleaseRecheck::request( $type, $identifier );
		}
	}

	private function schedule_native_recheck( string $type, string $identifier ): void {
		add_action( 'shutdown', fn () => $this->request_native_recheck( $type, $identifier ), PHP_INT_MAX - 1, 0 );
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

		if ( ! ReleaseTrackingReadService::is_valid_branch_ref( $branch ) ) {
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

	/** @param array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool} $confirmed */
	private function execute_confirmed_return(
		string $type,
		string $identifier,
		int $expected_source_revision,
		Package $package,
		string $adoption_token,
		string $lock_token,
		array $confirmed
	): string {
		$provider_code = ProviderCode::parse( (string) $package->get_provider_code() );
		$reference     = $package->get_repository()->reference;
		$raw_subdir    = $package->get_subdirectory();
		$subdirectory  = is_string( $raw_subdir ) && '' !== trim( $raw_subdir ) ? PackageDirectory::normalize( $raw_subdir ) : null;
		// Double defense-in-depth: allow_downgrade is true ONLY when operator confirmed downgrade.
		$target  = new BranchTarget(
			$type,
			(string) $package->get_slug(),
			'update',
			$subdirectory,
			$identifier,
			null,
			$confirmed['commit'],
			allow_downgrade: $confirmed['allow_older'],
			allow_parent_vcs_checkout: true
		);
		$adapter = new ReturnToBranchHostAdapter( $this->plugins, $this->themes, $this->registrar, $this->updater_lock, $this->providers, $target, $type, $identifier, $expected_source_revision, $adoption_token, $lock_token, $package, $provider_code, $reference, $confirmed, PackageArtifactLimit::resolve() );

		try {
			$result  = ( new BranchDeploymentRunner( $this->branch_executor, $this->maintenance_path ) )->run( $target, $adapter );
			$outcome = $result instanceof Outcome ? $result->value : $result;
		} catch ( Throwable $failure ) {
			$this->log_mutation_failure( 'Return-to-branch deployment execution failed unexpectedly.', $failure, $type, 'return_to_branch_deploy' );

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

	private function log_mutation_failure( string $message, Throwable $failure, string $operation, string $step ): void {
		BoosterLogger::log_exception(
			$message,
			$failure,
			array(
				'operation' => $operation,
				'step'      => $step,
			)
		);
	}

	private function refuse_return(
		string $type,
		string $identifier,
		Package $package,
		int $actor_user_id,
		string $step,
		string $code
	): ReleaseTrackingResult {
		$this->log_return_to_branch( 'return to branch refused', $package, $step, $code );
		$this->record_return_activity( $type, $identifier, $package, $actor_user_id, 'rejected', 'branch_switch_refused' );

		return self::failure_result( $code );
	}

	/** Best-effort Activity recording for Releases-to-Branch outcomes; storage failures never alter the result. */
	private function record_return_activity(
		string $type,
		string $identifier,
		Package $package,
		int $actor_user_id,
		?string $status,
		string $code
	): void {
		$store = $this->available_activity_store();
		if ( null === $store ) {
			return;
		}
		$provider = (string) ( $package->get_provider_code() ?? '' );
		if ( '' === $provider ) {
			return;
		}
		try {
			ProviderCode::parse( $provider );
			$message = self::return_activity_message( $code );
			$id      = $store->begin(
				$provider,
				new ActivityRequest( 'package.switch_to_branch', null, $type, $identifier ),
				array(
					'subject_type'     => $type,
					'subject_identity' => $identifier,
					'adoption_token'   => null,
					'context'          => '',
					'purpose'          => null,
					'provenance'       => 'core',
					'actor'            => max( 0, $actor_user_id ),
				)
			);
			if ( null === $status ) {
				$store->needs_attention( $id, $code, $message );
			} else {
				$store->complete( $id, $status, $code, $message );
			}
		} catch ( Throwable $failure ) {
			$this->log_mutation_failure( 'Return-to-branch Activity not recorded.', $failure, 'package.switch_to_branch', 'activity' );
		}
	}

	private function available_activity_store(): ?ActivityStore {
		try {
			$store = $this->activity ?? new ActivityStore();

			return $store->available() ? $store : null;
		} catch ( Throwable ) {
			return null;
		}
	}

	private static function return_activity_message( string $code ): string {
		if ( ! function_exists( '__' ) ) {
			return '';
		}

		return match ( $code ) {
			'branch_restored' => __( 'Switched package to branch.', 'ran-booster' ),
			'branch_switch.unconfirmed' => __( 'Switch to branch could not be confirmed.', 'ran-booster' ),
			DeploymentOutcome::CODE_UPGRADER_FAILED => __( 'Switch to branch failed during WordPress installation.', 'ran-booster' ),
			'branch_switch_failed' => __( 'Switch to branch did not complete.', 'ran-booster' ),
			default => __( 'Switch to branch was refused before installation.', 'ran-booster' ),
		};
	}

	private function log_return_to_branch( string $message, Package $package, string $step, string $outcome_code ): void {
		if ( DeploymentOutcome::CODE_SOURCE_PAUSED === $outcome_code ) {
			return;
		}
		BoosterLogger::log(
			$message,
			array_filter(
				array(
					'event'        => 'return_to_branch',
					'operation'    => 'return_to_branch',
					'step'         => $step,
					'outcome_code' => $outcome_code,
					'package_slug' => (string) $package->get_slug(),
					'provider'     => (string) ( $package->get_provider_code() ?? '' ),
				),
				static fn ( string $value ): bool => '' !== $value
			)
		);
	}

	private function subdirectory_not_supported(): ReleaseTrackingResult {
		return ReleaseTrackingResult::failed(
			ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED,
			self::SUBDIRECTORY_MESSAGE
		);
	}

	/**
	 * Updates are off: ask the updater for a result that is never an offer. Null means it did not
	 * answer (an older runtime), which is unsupported and never up to date.
	 */
	private function answer_without_offer( string $type, string $identifier, bool $bypass_check_cooldown ): ?ReleaseTrackingResult {
		$report = null !== $this->check_without_offer
			? ( $this->check_without_offer )( $type, $identifier )
			: $this->default_check_without_offer( $type, $identifier, $bypass_check_cooldown );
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
		$qualified = 'failed' === $status && in_array( $reason, array( 'release_list_failed', 'candidate_inspection_failed' ), true ) && in_array( $observed['reason'] ?? null, array( 'repository_identity_changed', 'plan_feature_unavailable' ), true ) ? (string) $observed['reason'] : $reason;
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

	private function default_check_without_offer( string $type, string $identifier, bool $bypass_check_cooldown ): mixed {
		if ( ! $bypass_check_cooldown && false !== get_transient( self::check_cooldown_key( $type, $identifier ) ) ) {
			return array(
				'status'  => 'skipped',
				'reason'  => 'cooldown_active',
				'offered' => false,
			);
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The shared release updater owns this documented read-only check filter.
		return apply_filters( 'ran_wp_release_updater_check_releases_v1', null, $type, $identifier );
	}

	private static function check_cooldown_key( string $type, string $identifier ): string {
		return 'ran_booster_check_off_' . md5( $type . "\0" . $identifier );
	}

	/**
	 * @param callable(string): bool $mutation
	 * @return bool|ManagedReleaseSubdirectoryNotSupported|'lock_unavailable'|'management_state_uncertain'|null
	 */
	private function mutate_with_updater_lock(
		callable $mutation,
		string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION,
		string $acquire_step = 'managed_release_lock_acquire',
		string $mutation_step = 'managed_release_mutation',
		string $operation = ''
	): bool|ManagedReleaseSubdirectoryNotSupported|string|null {
		$context = '' !== $operation ? array( 'operation' => $operation ) : array();
		try {
			$token = $this->updater_lock->acquire( $owner_operation );
		} catch ( Throwable $failure ) {
			if ( ! $failure instanceof DeploymentStorageFailure && $failure instanceof RuntimeException ) {
				return DeploymentOutcome::CODE_LOCK_UNAVAILABLE;
			}
			BoosterLogger::log_exception( 'Managed release mutation lock acquisition failed.', $failure, $context + array( 'step' => $acquire_step ) );

			return null;
		}

		WordPressUpdaterLock::clear_retained_lock();
		$result   = null;
		$released = false;
		try {
			if ( $this->updater_lock->current_token() === $token ) {
				$result = $mutation( $token );
			}
		} catch ( ManagedReleaseSubdirectoryNotSupported $failure ) {
			$result = $failure;
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception( 'Managed release mutation failed under updater lock.', $failure, $context + array( 'step' => $mutation_step ) );
			$result = null;
		} finally {
			if ( WordPressUpdaterLock::take_retained_lock() ) {
				BoosterLogger::log(
					'Managed release mutation lock retained after failed backup restore.',
					$context + array(
						'step'         => 'managed_release_lock_release',
						'outcome_code' => 'lock_retained',
					)
				);
			} else {
				try {
					$released = $this->updater_lock->release( $token );
					if ( ! $released ) {
						BoosterLogger::log( 'Managed release mutation lock could not be released.' );
					}
				} catch ( Throwable $failure ) {
					BoosterLogger::log_exception( 'Managed release mutation lock release failed.', $failure );
				}
			}
		}

		if ( ! $released ) {
			return 'management_state_uncertain';
		}

		return $result;
	}
}
