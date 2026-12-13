<?php
/**
 * Release-tracking mutation and updater-lock orchestration service (enable, channel change, manual policy, refresh).
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\AddOn\ReleaseTracking;

use InvalidArgumentException;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\PackageSourceGate;
use RAN\Logging\BoosterLogger;
use RAN\Package;
use RAN\PackageSource;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseSubdirectoryNotSupported;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\ReleaseRecheck;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;
use Throwable;

/**
 * Coordinates nonce-free release-tracking transitions and scoped release checks under Core's updater lock.
 *
 * @internal Core release-tracking mutation collaborator.
 */
final readonly class ReleaseTrackingMutationService {
	private const string SUBDIRECTORY_MESSAGE = 'Published releases require this plugin or theme to be at the repository root. Return to Branch to keep using its configured repository subdirectory.';

	/** @var \Closure(string, string): mixed */
	private \Closure $refresh_target;

	/** @var \Closure(string, string): void */
	private \Closure $invalidate_native;

	/** @var (\Closure(string, string): mixed)|null */
	private ?\Closure $check_without_offer;

	/** @var \Closure(string, string, string, string, bool, string, ?array{artifact_identity:string,artifact_sha256:string,installed_version:string}): string */
	private \Closure $switch_install;

	/**
	 * @param callable(string, string): mixed                                                                                                $refresh_target
	 * @param callable(string, string): void                                                                                                 $invalidate_native
	 * @param (callable(string, string): mixed)|null                                                                                         $check_without_offer
	 * @param callable(string, string, string, string, bool, string, ?array{artifact_identity:string,artifact_sha256:string,installed_version:string}): string $switch_install
	 */
	public function __construct(
		private PluginRepository $plugins,
		private ThemeRepository $themes,
		private ManagedReleaseStore $store,
		private ManagedReleaseTargetRegistrar $registrar,
		private WordPressUpdaterLock $updater_lock,
		private ReleaseTrackingReadService $reader,
		callable $refresh_target,
		callable $invalidate_native,
		?callable $check_without_offer,
		private bool $check_cooldown,
		callable $switch_install,
		private string $maintenance_path
	) {
		$this->refresh_target      = \Closure::fromCallable( $refresh_target );
		$this->invalidate_native   = \Closure::fromCallable( $invalidate_native );
		$this->check_without_offer = null === $check_without_offer ? null : \Closure::fromCallable( $check_without_offer );
		$this->switch_install      = \Closure::fromCallable( $switch_install );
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
				return ReleaseTrackingResult::failed( 'source_changed', ReleaseReturnToBranchService::SOURCE_CHANGED_MESSAGE );
			}
			$package_root  = $eligibility->package_root();
			$header_file   = $this->reader->header_file( $type, $identifier );
			$configuration = new ManagedReleaseConfiguration( $package_root, $header_file, $channel );
			$live          = $this->reader->package( $type, $identifier );
			if ( null === AdoptionIdentity::of( $live ) || AdoptionIdentity::of( $live ) !== AdoptionIdentity::of( $package ) || $expected_source_revision !== $live->get_source_revision() ) {
				return ReleaseTrackingResult::failed( 'source_changed', ReleaseReturnToBranchService::SOURCE_CHANGED_MESSAGE );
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
					$outcome   = $this->reader->branch_preflight(
						$type,
						$identifier,
						$expected_source_revision,
						$channel,
						$package,
						$eligibility,
						false
					);
					$preflight = $outcome['preflight'];
					if ( null === $preflight ) {
						return ReleaseTrackingResult::failed( 'source_changed', ReleaseReturnToBranchService::SOURCE_CHANGED_MESSAGE );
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
			return ReleaseReturnToBranchService::source_paused();
		}
		try {
			if ( ! $this->reader->release_source_supported( $package ) ) {
				return $this->subdirectory_not_supported();
			}
			$configuration = $this->store->configuration( $type, $identifier );
			if ( PackageSource::RELEASE_ASSET !== $package->get_source()
				|| $expected_source_revision !== $package->get_source_revision()
				|| null === $configuration ) {
				return ReleaseTrackingResult::failed( 'source_changed', ReleaseReturnToBranchService::SOURCE_CHANGED_MESSAGE );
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
					$changed = $this->store->change_channel(
						$type,
						$identifier,
						$expected_source_revision,
						$channel,
						$actor_user_id,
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
				: ReleaseTrackingResult::failed( 'source_changed', ReleaseReturnToBranchService::SOURCE_CHANGED_MESSAGE );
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

	/** Run a scoped release check for an authorized release-managed package. */
	public function refresh(
		string $type,
		string $identifier,
		int $expected_source_revision,
		Package $package,
		bool $bypass_check_cooldown = false
	): ReleaseTrackingResult {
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
				|| null === $configuration ) {
				return ReleaseTrackingResult::failed( 'source_changed', ReleaseReturnToBranchService::SOURCE_CHANGED_MESSAGE );
			}
			if ( null === $this->registrar->target( $type, $identifier ) ) {
				return ReleaseTrackingResult::failed( 'source_changed', ReleaseReturnToBranchService::SOURCE_CHANGED_MESSAGE );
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

	private function enable_blocker_result( string $blocker ): ReleaseTrackingResult {
		return match ( $blocker ) {
			'self_update_blocked' => ReleaseTrackingResult::failed( 'forbidden', 'Release tracking could not be enabled.' ),
			'maintenance_active' => ReleaseTrackingResult::failed( 'operation_in_progress', 'A WordPress maintenance file is present.' ),
			default => ReleaseReturnToBranchService::failure_result( ReturnToBranchHostAdapter::blocker_code( $blocker ) ),
		};
	}

	private function schedule_native_recheck( string $type, string $identifier ): void {
		add_action( 'shutdown', fn () => ( $this->invalidate_native )( $type, $identifier ), PHP_INT_MAX - 1, 0 );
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
}
