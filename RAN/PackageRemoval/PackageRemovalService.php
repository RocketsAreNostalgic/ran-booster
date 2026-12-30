<?php
/**
 * Confirmed package unlinking, recovery, and WordPress-native deletion service.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\PackageRemoval;

use RAN\Activity\ActivityRequest;
use RAN\Activity\ActivityStore;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Logging\BoosterLogger;
use RAN\Package;
use RAN\AdoptionIdentity;
use RAN\PackageOperation;
use RAN\RepositoryProvider\ProviderCode;
use RAN\Runtime\RuntimeSupport;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\SwitchToReleasesCheckStore;
use RAN\WordPress\WordPressUpdaterLock;
use Throwable;

/**
 * Coordinates confirmed unlinking and WordPress-native uninstall/delete flows.
 */
final readonly class PackageRemovalService {

	public function __construct(
		private PluginRepository $plugins,
		private ThemeRepository $themes,
		private PackageRemovalGateway $wordpress,
		private ?DeploymentAttemptRepository $attempts,
		private WordPressUpdaterLock $updater_lock,
		private ?RepositoryBranchCheckEvidenceStore $branch_check_evidence = null,
		private ?SwitchToReleasesCheckStore $switch_to_releases_checks = null,
		private ?ActivityStore $activity = null
	) {
	}

	/** @return array<string, string> */
	public function recovery_targets( string $type ): array {
		RuntimeSupport::assert_managed_operations_allowed();
		return $this->wordpress->installed_targets( $type );
	}

	/** @return array{id:string,package:string,type:int,adoption_token:string,source:string,digest:string,installed_digest:string} */
	public function recovery_confirmation( string $type, string $identifier ): array {
		RuntimeSupport::assert_managed_operations_allowed();
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			throw new \InvalidArgumentException( 'The package type is invalid.' );
		}
		if ( 'plugin' === $type ) {
			PackageMutationGuard::assert_core_plugin_file_allowed( $identifier );
		}
		$record                     = ( 'plugin' === $type ? $this->plugins : $this->themes )->recovery_record( $identifier );
		$record['installed_digest'] = $this->wordpress->installed_fingerprint( $type, $identifier );
		if ( null === $this->attempts ) {
			throw new \RuntimeException( 'The recovery operation state is unavailable.' );
		}
		if ( $this->attempts->has_unresolved_target_attempt( $type, $identifier ) ) {
			throw new \RuntimeException( 'Unresolved deployment work prevents recovery.' );
		}
		return $record;
	}

	public function recover( string $type, string $identifier, string $token, string $digest, string $installed_digest ): void {
		$this->run_recovery(
			$type,
			$identifier,
			$token,
			'package_recovery',
			function ( string $lock_token ) use ( $type, $identifier, $token, $digest, $installed_digest ): void {
				if ( $this->updater_lock->current_token() !== $lock_token ) {
					throw new \RuntimeException( 'The updater lock ownership changed.' );
				}
				$this->recover_locked( $type, $identifier, $token, $digest, $installed_digest );
			}
		);
	}

	/**
	 * Build confirmation state for a managed record whose files are absent or unreadable in WordPress.
	 * Never deletes files or mutates storage.
	 *
	 * @return array{id:string,package:string,type:int,adoption_token:string,source:string,digest:string,folder_absent:bool}
	 */
	public function unregistered_recovery_confirmation( string $type, string $identifier ): array {
		RuntimeSupport::assert_managed_operations_allowed();
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			throw new \InvalidArgumentException( 'The package type is invalid.' );
		}
		if ( 'plugin' === $type ) {
			PackageMutationGuard::assert_core_plugin_file_allowed( $identifier );
		}
		if ( array_key_exists( $identifier, $this->wordpress->installed_targets( $type ) ) ) {
			throw new \RuntimeException( 'The package is registered in WordPress.' );
		}
		$record = ( 'plugin' === $type ? $this->plugins : $this->themes )->recovery_record( $identifier );
		if ( null === $this->attempts ) {
			throw new \RuntimeException( 'The recovery operation state is unavailable.' );
		}
		if ( $this->attempts->has_unresolved_target_attempt( $type, $identifier ) ) {
			throw new \RuntimeException( 'Unresolved deployment work prevents recovery.' );
		}
		$record['folder_absent'] = $this->target_folder_absent( $type, $identifier );
		return $record;
	}

	/**
	 * Drop Booster's management record for an unregistered package without touching disk files.
	 *
	 * @return bool True when the package folder was confirmed absent from disk; false when still present or unverified.
	 */
	public function recover_unregistered( string $type, string $identifier, string $token, string $digest ): bool {
		$folder_absent = false;
		$this->run_recovery(
			$type,
			$identifier,
			$token,
			'package_recovery_unregistered',
			function ( string $lock_token ) use ( $type, $identifier, $token, $digest, &$folder_absent ): void {
				( 'plugin' === $type ? $this->plugins : $this->themes )->recover_unlink(
					$identifier,
					$token,
					$digest,
					function () use ( $type, $identifier, $token, $lock_token, &$folder_absent ): void {
						if ( array_key_exists( $identifier, $this->wordpress->installed_targets( $type ) ) ) {
							throw new \RuntimeException( 'The package is now registered in WordPress.' );
						}
						if ( $this->updater_lock->current_token() !== $lock_token ) {
							throw new \RuntimeException( 'The updater lock ownership changed.' );
						}
						if ( null === $this->attempts || $this->attempts->has_unresolved_target_attempt( $type, $identifier ) ) {
							throw new \RuntimeException( 'Unresolved deployment work prevents recovery.' );
						}
						$folder_absent = $this->target_folder_absent( $type, $identifier );
						$this->clear_observations( $type, $identifier, $token );
					}
				)->require_success();
				ManagedReleaseTargetRegistrar::invalidate_cached_offers( $type );
			}
		);

		return $folder_absent;
	}

	/** @param callable(string): void $callback */
	private function run_recovery( string $type, string $identifier, string $token, string $step, callable $callback ): void {
		RuntimeSupport::assert_managed_operations_allowed();
		PackageMutationGuard::assert_admin_action_allowed( 'unlink-' . $type, array( 'file' => $identifier ) );
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || null === $this->attempts ) {
			throw new \RuntimeException( 'The recovery operation state is unavailable.' );
		}
		$slug     = PackageDirectory::installed_slug( $type, $identifier );
		$provider = self::provider_from_token( $token );
		try {
			$lock_token = $this->acquire_recovery_lock();
		} catch ( Throwable $failure ) {
			$this->log_failure( $failure, 'package_recovery_lock_acquire', 'package_recovery', $slug, $provider );
			throw $failure;
		}
		$failed = false;
		try {
			$callback( $lock_token );
		} catch ( Throwable $failure ) {
			$failed = true;
			$this->log_failure( $failure, $step, 'package_recovery', $slug, $provider );
			throw $failure;
		} finally {
			if ( ! $this->updater_lock->release( $lock_token ) ) {
				$this->log_outcome( 'package_recovery', 'package_recovery_lock_release', 'operation_lock_failed', $slug, $provider );
				$this->record_activity( 'package.unlink', $provider, $type, $identifier, null, 'package_removal.unconfirmed' );
				throw new \RuntimeException( 'Recovery may have completed; updater lock release requires recovery.' );
			}
			if ( $failed ) {
				$this->record_activity( 'package.unlink', $provider, $type, $identifier, 'failed', 'package_recovery_failed' );
			}
		}
		$this->log_outcome( 'package_recovery', $step, 'package_recovery_unlinked', $slug, $provider );
		$this->record_activity( 'package.unlink', $provider, $type, $identifier, 'succeeded', 'package_recovery_unlinked' );
	}

	/** Report true only when the target folder or standalone plugin file is verified absent from disk. */
	private function target_folder_absent( string $type, string $identifier ): bool {
		try {
			return ( $this->wordpress->deletion_postcondition( $type, $identifier, true ) )();
		} catch ( Throwable ) {
			return false;
		}
	}

	private function recover_locked( string $type, string $identifier, string $token, string $digest, string $installed_digest, ?int $source_revision = null ): void {
		( 'plugin' === $type ? $this->plugins : $this->themes )->recover_unlink(
			$identifier,
			$token,
			$digest,
			function () use ( $type, $identifier, $token, $installed_digest, $source_revision ): void {
				if ( ! hash_equals( $installed_digest, $this->wordpress->installed_fingerprint( $type, $identifier ) ) ) {
					throw new \RuntimeException( 'The installed target changed after confirmation.' );
				}
				if ( null !== $source_revision && $this->find( $type, $identifier )->get_source_revision() !== $source_revision ) {
					throw new \RuntimeException( 'The managed source changed after confirmation.' );
				}
				if ( null === $this->attempts || $this->attempts->has_unresolved_target_attempt( $type, $identifier ) ) {
					throw new \RuntimeException( 'Unresolved deployment work prevents recovery.' );
				}
				$this->clear_observations( $type, $identifier, $token );
			}
		)->require_success();
		ManagedReleaseTargetRegistrar::invalidate_cached_offers( $type );
	}

	private function clear_observations( string $type, string $identifier, string $token, string $operation = 'package_recovery' ): void {
		$slug     = PackageDirectory::installed_slug( $type, $identifier );
		$provider = self::provider_from_token( $token );
		foreach ( array(
			'branch_evidence'          => fn () => $this->branch_check_evidence?->clear_identity( $type, $identifier, $token ),
			'switch_to_releases_check' => fn () => $this->switch_to_releases_checks?->clear_identity( $type, $identifier, $token ),
			'native_cache'             => fn () => $this->wordpress->invalidate_native_target( $type, $identifier ),
		) as $step => $cleanup ) {
			try {
				$cleanup();
			} catch ( Throwable $failure ) {
				// Lifetime checks independently reject departed work; observation failures must not block recovery.
				$this->log_failure( $failure, 'recovery_cleanup_' . $step, $operation, $slug, $provider );
			}
		}
	}

	public function execute( PackageOperation $operation ): PackageRemovalResult {
		RuntimeSupport::assert_managed_operations_allowed();

		if ( ! in_array( $operation->operation, array( 'unlink', 'unlink-and-delete' ), true ) ) {
			throw new \LogicException( 'The package removal operation is invalid.' );
		}

		$identifier    = $operation->identifier ?? throw new \RuntimeException( 'The package identity is unavailable.' );
		$slug          = PackageDirectory::installed_slug( $operation->package_type, $identifier );
		$log_operation = 'unlink' === $operation->operation ? 'package_unlink' : 'package_delete';
		$activity_op   = 'unlink' === $operation->operation ? 'package.unlink' : 'package.delete';
		$provider      = $operation->provider_code ?? self::provider_from_token( (string) ( $operation->get_expected_adoption_token() ?? '' ) );
		$unlink_threw  = false;
		if ( 'unlink-and-delete' === $operation->operation ) {
			if ( 'plugin' === $operation->package_type ) {
				PackageMutationGuard::assert_plugin_file_allowed( $identifier );
			}
			PackageMutationGuard::assert_filesystem_mutation_allowed();
		}
		try {
			$lock_token = $this->updater_lock->acquire( $log_operation );
		} catch ( Throwable $failure ) {
			if ( $failure instanceof DeploymentStorageFailure || ! $failure instanceof \RuntimeException ) {
				$this->log_failure( $failure, 'package_removal_lock_acquire', $log_operation, $slug, $provider );
			} else {
				$this->log_outcome( $log_operation, 'package_removal_lock_acquire', 'operation_in_progress', $slug, $provider );
			}
			$this->record_activity( $activity_op, $provider, $operation->package_type, $identifier, 'failed', 'operation_in_progress' );
			return PackageRemovalResult::failed( 'operation_in_progress' );
		}

		$result = PackageRemovalResult::failed( 'management_state_uncertain' );
		try {
			$package  = $this->find( $operation->package_type, $identifier );
			$provider = $package->get_provider_code() ?? $provider;
			if ( null === $operation->get_expected_adoption_token()
				|| AdoptionIdentity::of( $package ) !== $operation->get_expected_adoption_token()
				|| $package->get_source_revision() !== $operation->get_expected_source_revision() ) {
				$result = PackageRemovalResult::failed( 'stale' );
			} elseif ( 'unlink' === $operation->operation ) {
				$confirmation = $this->recovery_confirmation( $operation->package_type, $identifier );
				if ( $this->updater_lock->current_token() !== $lock_token ) {
					$result = PackageRemovalResult::failed( 'operation_in_progress' );
				} else {
					$this->recover_locked( $operation->package_type, $identifier, $operation->get_expected_adoption_token(), $confirmation['digest'], $confirmation['installed_digest'], $operation->get_expected_source_revision() );
					$result = PackageRemovalResult::unlinked();
				}
			} elseif ( null === $this->attempts
				|| $this->attempts->has_unresolved_target_attempt( $operation->package_type, $identifier ) ) {
				$result = PackageRemovalResult::failed( 'operation_in_progress' );
			} else {
				$blocker = $this->deletion_blocker( $operation->package_type, $identifier );
				if ( null !== $blocker ) {
					$result = PackageRemovalResult::failed( $blocker );
				} else {
					$absent = $this->wordpress->deletion_postcondition( $operation->package_type, $identifier );
					if ( $this->updater_lock->current_token() !== $lock_token ) {
						$result = PackageRemovalResult::failed( 'operation_in_progress' );
					} else {
						$this->disable( $package );
						$result = 'plugin' === $operation->package_type
							? $this->delete_plugin( $identifier, $package, $absent, $slug, $provider )
							: $this->delete_theme( $identifier, $package, $absent, $slug, $provider );
					}
				}
			}
		} catch ( Throwable $failure ) {
			if ( 'unlink' === $operation->operation ) {
				$unlink_threw = true;
				$this->log_failure( $failure, 'package_unlink', $log_operation, $slug, $provider );
				throw $failure;
			}
			$this->log_failure( $failure, 'package_removal_state', $log_operation, $slug, $provider );
		} finally {
			try {

				if ( ! $this->updater_lock->release( $lock_token ) ) {
					$result = PackageRemovalResult::failed( 'operation_lock_failed' );
				}
			} catch ( Throwable $failure ) {
				$this->log_failure( $failure, 'package_removal_lock_release', $log_operation, $slug, $provider );
				$result = PackageRemovalResult::failed( 'operation_lock_failed' );
			}
			if ( $unlink_threw ) {
				$uncertain = 'operation_lock_failed' === $result->outcome_code;
				$this->record_activity(
					'package.unlink',
					$provider,
					$operation->package_type,
					$identifier,
					$uncertain ? null : 'failed',
					$uncertain ? 'package_removal.unconfirmed' : 'package_unlink_failed'
				);
			}
		}

		$this->log_outcome( $log_operation, 'execute', 'failed' === $result->status ? $result->outcome_code : $result->status, $slug, $provider );
		$this->record_execute_result( $activity_op, $provider, $operation->package_type, $identifier, $result );

		return $result;
	}

	/** @param \Closure(): bool $absent */
	private function delete_plugin( string $identifier, Package $package, \Closure $absent, string $slug, ?string $provider ): PackageRemovalResult {
		if ( $this->wordpress->plugin_is_active( $identifier ) ) {
			try {
				$this->wordpress->deactivate_plugin( $identifier );
			} catch ( Throwable $failure ) {
				$this->log_failure( $failure, 'plugin_deactivation', 'package_delete', $slug, $provider );
			}
			if ( $this->wordpress->plugin_is_active( $identifier ) ) {
				return PackageRemovalResult::failed( 'deactivation_failed' );
			}
		}

		return $this->delete_files(
			'plugin',
			$identifier,
			$package,
			fn (): bool => $this->wordpress->delete_plugin( $identifier ),
			$absent,
			$slug,
			$provider
		);
	}

	/** @param \Closure(): bool $absent */
	private function delete_theme( string $stylesheet, Package $package, \Closure $absent, string $slug, ?string $provider ): PackageRemovalResult {
		return $this->delete_files(
			'theme',
			$stylesheet,
			$package,
			fn (): bool => $this->wordpress->delete_theme( $stylesheet ),
			$absent,
			$slug,
			$provider
		);
	}

	/**
	 * @param callable(): bool $delete
	 * @param \Closure(): bool $absent
	 */
	private function delete_files( string $type, string $identifier, Package $package, callable $delete, \Closure $absent, string $slug, ?string $provider ): PackageRemovalResult {
		$reported_success = false;
		try {
			$reported_success = $delete();
		} catch ( Throwable $failure ) {
			$this->log_failure( $failure, $type . '_deletion', 'package_delete', $slug, $provider );
		}

		if ( ! $absent() ) {
			return PackageRemovalResult::failed( $reported_success ? 'files_still_present' : 'deletion_failed' );
		}

		try {
			$this->unlink( $type, $identifier, $package, $absent );
		} catch ( Throwable $failure ) {
			$this->log_failure( $failure, 'management_unlink_after_deletion', 'package_delete', $slug, $provider );

			return PackageRemovalResult::failed( 'management_state_uncertain' );
		}

		return PackageRemovalResult::deleted();
	}

	private function disable( \RAN\Plugin|\RAN\Theme $package ): void {
		$result = $package instanceof \RAN\Plugin
			? $this->plugins->disable_plugin_for_removal( $package )
			: $this->themes->disable_theme_for_removal( $package );
		$result->require_success();
		ManagedReleaseTargetRegistrar::invalidate_cached_offers( $package instanceof \RAN\Plugin ? 'plugin' : 'theme' );
	}

	private function deletion_blocker( string $type, string $identifier ): ?string {
		if ( 'plugin' === $type ) {
			if ( ! $this->wordpress->plugin_path_is_safe( $identifier ) ) {
				return 'unsafe_path';
			}
			if ( PackageMutationGuard::is_working_copy_identifier( $type, $identifier ) ) {
				return 'working_copy';
			}
			if ( $this->wordpress->plugin_shares_directory( $identifier ) ) {
				return 'shared_plugin_directory';
			}
			if ( $this->wordpress->plugin_has_active_dependents( $identifier ) ) {
				return 'active_dependents';
			}

			return null;
		}

		if ( ! $this->wordpress->theme_path_is_safe( $identifier ) ) {
			return 'unsafe_path';
		}
		if ( PackageMutationGuard::is_working_copy_identifier( $type, $identifier ) ) {
			return 'working_copy';
		}

		return $this->wordpress->theme_deletion_blocker( $identifier );
	}

	/** @return \RAN\Plugin|\RAN\Theme */
	private function find( string $type, string $identifier ): Package {
		return 'plugin' === $type
			? $this->plugins->booster_plugin_from_file( $identifier )
			: $this->themes->booster_theme_from_stylesheet( $identifier );
	}

	/** @param \Closure(): bool $absent */
	private function unlink( string $type, string $identifier, Package $package, \Closure $absent ): void {
		$token      = AdoptionIdentity::of( $package ) ?? throw new \RuntimeException( 'The adoption identity is unavailable.' );
		$repository = 'plugin' === $type ? $this->plugins : $this->themes;
		$record     = $repository->recovery_record( $identifier );
		$repository->recover_unlink(
			$identifier,
			$token,
			$record['digest'],
			function () use ( $type, $identifier, $token, $absent ): void {
				if ( ! $absent() || null === $this->attempts
				|| $this->attempts->has_unresolved_target_attempt( $type, $identifier ) ) {
					throw new \RuntimeException( 'The deleted target or operation state could not be confirmed.' );
				}
				$this->clear_observations( $type, $identifier, $token, 'package_delete' );
			}
		)->require_success();
		ManagedReleaseTargetRegistrar::invalidate_cached_offers( $type );
	}


	private function acquire_recovery_lock(): string {
		try {
			return $this->updater_lock->acquire( 'package_recovery' );
		} catch ( DeploymentStorageFailure $failure ) {
			throw $failure;
		} catch ( \RuntimeException $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal recovery failure text.
			throw new \RuntimeException( 'The updater lock requires recovery before continuing.', 0, $failure );
		}
	}

	private function record_execute_result( string $operation, ?string $provider, string $type, string $identifier, PackageRemovalResult $result ): void {
		if ( 'unlinked' === $result->status ) {
			$this->record_activity( $operation, $provider, $type, $identifier, 'succeeded', 'package_unlinked' );
			return;
		}
		if ( 'deleted' === $result->status ) {
			$this->record_activity( $operation, $provider, $type, $identifier, 'succeeded', 'package_deleted' );
			return;
		}
		if ( in_array( $result->outcome_code, array( 'management_state_uncertain', 'operation_lock_failed' ), true ) ) {
			$this->record_activity( $operation, $provider, $type, $identifier, null, 'package_removal.unconfirmed' );
			return;
		}
		$this->record_activity( $operation, $provider, $type, $identifier, 'failed', $result->outcome_code );
	}

	private function record_activity( string $operation, ?string $provider, string $type, string $identifier, ?string $status, string $code ): void {
		$store = $this->available_activity_store();
		if ( null === $store ) {
			return;
		}
		try {
			$valid_provider = null;
			if ( is_string( $provider ) && '' !== $provider ) {
				try {
					$valid_provider = ProviderCode::parse( $provider )->value;
				} catch ( Throwable ) {
					$valid_provider = null;
				}
			}
			$site_scoped = null === $valid_provider || ! in_array( $type, array( 'plugin', 'theme' ), true ) || '' === $identifier;
			$actor       = function_exists( 'get_current_user_id' ) ? max( 0, (int) get_current_user_id() ) : 0;
			$message     = self::activity_message( $operation, $code );
			$id          = $store->begin(
				$site_scoped ? '' : $valid_provider,
				new ActivityRequest( $operation, null, $site_scoped ? null : $type, $site_scoped ? null : $identifier ),
				array(
					'subject_type'     => $site_scoped ? 'site' : $type,
					'subject_identity' => $site_scoped ? 'site' : $identifier,
					'adoption_token'   => null,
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
				'Package removal Activity not recorded.',
				$failure,
				array(
					'operation' => $operation,
					'step'      => 'activity',
				)
			);
		}
	}

	private static function activity_message( string $operation, string $code ): string {
		if ( ! function_exists( '__' ) ) {
			return '';
		}

		return match ( $code ) {
			'package_unlinked' => __( 'Booster stopped managing this package.', 'ran-booster' ),
			'package_recovery_unlinked' => __( 'Booster stopped managing this package through recovery.', 'ran-booster' ),
			'package_deleted' => __( 'Package deleted and no longer managed by Booster.', 'ran-booster' ),
			'package_removal.unconfirmed' => __( 'Package removal state could not be confirmed.', 'ran-booster' ),
			'operation_in_progress' => __( 'Another package operation is in progress.', 'ran-booster' ),
			'working_copy' => __( 'Package deletion was blocked because the installed package is a version-controlled working copy.', 'ran-booster' ),
			'package_recovery_failed' => __( 'Stopping management through recovery failed.', 'ran-booster' ),
			'package_unlink_failed' => __( 'Stopping management for this package failed.', 'ran-booster' ),
			default => 'package.unlink' === $operation
				? __( 'Stopping management for this package did not complete.', 'ran-booster' )
				: __( 'Package deletion did not complete.', 'ran-booster' ),
		};
	}

	private function available_activity_store(): ?ActivityStore {
		try {
			$store = $this->activity ?? new ActivityStore();
			return $store->available() ? $store : null;
		} catch ( Throwable ) {
			return null;
		}
	}

	private static function provider_from_token( string $token ): ?string {
		if ( '' === $token ) {
			return null;
		}
		try {
			return AdoptionIdentity::parse( $token )['provider'];
		} catch ( Throwable ) {
			return null;
		}
	}

	private function log_outcome( string $operation, string $step, string $outcome_code, ?string $package_slug = null, ?string $provider = null ): void {
		$succeeded = in_array( $outcome_code, array( 'unlinked', 'deleted', 'package_recovery_unlinked' ), true );
		BoosterLogger::log(
			$succeeded ? 'package removal completed' : 'package removal failed',
			array_filter(
				array(
					'event'        => $succeeded ? 'package_removal_completed' : 'package_removal_failed',
					'operation'    => $operation,
					'step'         => $step,
					'outcome_code' => $outcome_code,
					'package_slug' => $package_slug ?? '',
					'provider'     => $provider ?? '',
				),
				static fn ( string $value ): bool => '' !== $value
			)
		);
	}

	private function log_failure( Throwable $failure, string $step, ?string $operation = null, ?string $package_slug = null, ?string $provider = null ): void {
		BoosterLogger::log_exception(
			'package removal failed',
			$failure,
			array_filter(
				array(
					'event'        => 'package_removal_failed',
					'operation'    => $operation ?? '',
					'step'         => $step,
					'package_slug' => $package_slug ?? '',
					'provider'     => $provider ?? '',
				),
				static fn ( string $value ): bool => '' !== $value
			)
		);
	}
}
