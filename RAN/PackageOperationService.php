<?php
/**
 * Explicit package install, adoption, connect, edit, and removal service.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Core owns the established three-character RAN namespace; WPCS requires four characters.

use RAN\Activity\ActivityRequest;
use RAN\Activity\ActivityStore;
use RAN\Deployment\CredentialShapedRef;
use RAN\Deployment\DeploymentCheckFailure;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentState;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\PackageSnapshotMatcher;
use RAN\Deployment\PackageSourceGate;
use RAN\Logging\BoosterLogger;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageMutationStatus;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\ReleaseRecheck;
use RuntimeException;

/**
 * Executes explicit package install, adoption, connect, edit, and removal operations.
 */
final readonly class PackageOperationService {

	private RepositorySourceGuard $source_guard;

	public function __construct(
		private PluginRepository $plugins,
		private ThemeRepository $themes,
		private DeploymentCoordinator $deployments,
		private PackageRemovalService $removals,
		private WordPressUpdaterLock $updater_lock,
		?RepositorySourceGuard $source_guard = null,
		private ?ActivityStore $activity = null
	) {

		$this->source_guard = $source_guard ?? new RepositorySourceGuard();
	}

	/** @return array{status: string, package?: Package, correlation_id?: string, outcome_code?: string, branch_restore_failed?: bool} */
	public function execute( PackageOperation $operation ): array {
		PackageMutationGuard::assert_package_mutation_allowed();
		if ( $operation->is_deployment() ) {
			try {
				return $this->deploy( $operation );
			} catch ( DeploymentStorageFailure $failure ) {
				// Admission refused a repeat install into a managed folder, with no record; name that cause. Any other failure stands.
				return $failure->is_folder_managed() ? $this->managed_folder_answer( $operation ) : throw $failure;
			}
		}

		return match ( $operation->operation ) {

			'install'                         => $this->execute_link_installed( $operation ),

			'edit'                            => $this->execute_edit( $operation ),
			'unlink', 'unlink-and-delete'     => $this->remove( $operation ),
			default                           => throw new RuntimeException( 'The package operation is unsupported.' ),
		};
	}

	/**
	 * Connect an installed, unmanaged package chosen on the install form (#1424). A version-control
	 * working copy is connected without replacing files, with Updates Disabled. Any other package
	 * has its files replaced from the branch and is adopted before the updater lock is released.
	 * `$ready` repeats the form's eligibility and repository checks under that lock.
	 *
	 * @param \Closure(Package): bool $ready
	 * @return array{status: string, package?: Package, correlation_id?: string, outcome_code?: string, resolved_ref?: string}
	 * @throws RuntimeException When the connect operation or target identifier is unsupported.
	 */
	public function connect( PackageOperation $operation, string $identifier, \Closure $ready ): array {
		PackageMutationGuard::assert_package_mutation_allowed();
		if ( 'install' !== $operation->operation || '' === $identifier
			|| ( $operation->connect_existing && ( $identifier !== $operation->identifier || DeploymentPolicy::DISABLED !== $operation->deployment_policy ) ) ) {
			throw new RuntimeException( 'The connect operation is invalid.' );
		}
		if ( ! PackageConnectionEligibility::is_supported_identifier( $operation->package_type, $identifier ) ) {
			throw new RuntimeException(
				'plugin' === $operation->package_type
					? 'This plugin filename is not supported by Booster\'s safe-identifier policy and cannot be connected.'
					: 'This theme directory name is not supported by Booster\'s safe-identifier policy and cannot be connected.'
			);
		}
		$existing = $this->connected_answer( $operation, $identifier );
		if ( null !== $existing ) {
			$outcome_code = 'already-managed' === $existing['status'] ? 'package_already_managed' : 'package_already_exists';
			BoosterLogger::log(
				'package connect refused',
				$this->adoption_log_context( $operation, $identifier, 'package_connect', 'connect', $outcome_code )
			);
			if ( $operation->connect_existing ) {
				if ( 'already-managed' === $existing['status'] ) {
					$this->record_adoption_outcome( $operation, $existing['package'], 'skipped', 'package_already_managed', __( 'Installed package is already managed by Booster.', 'ran-booster' ) );
				} else {
					$this->record_adoption_target_outcome( $operation, $identifier, 'rejected', 'package_already_exists', __( 'Another managed package already uses this installed folder.', 'ran-booster' ) );
				}
			}
			return $existing;
		}
		if ( $operation->connect_existing ) {
			return $this->execute_link_working_copy( $operation, $identifier, $ready );
		}
		try {
			return $this->deploy( $operation, connect_identifier: $identifier, connect_ready: $ready );
		} catch ( DeploymentStorageFailure $failure ) {
			if ( ! $failure->is_folder_managed() ) {
				throw $failure;
			}
			// Admission found the folder managed after the check above: answer it the same way.
			$answer       = $this->connected_answer( $operation, $identifier ) ?? array(
				'status'       => 'failed',
				'outcome_code' => 'package_already_exists',
			);
			$outcome_code = 'already-managed' === $answer['status'] ? 'package_already_managed' : 'package_already_exists';
			BoosterLogger::log(
				'package connect refused',
				$this->adoption_log_context( $operation, $identifier, 'package_connect', 'connect', $outcome_code )
			);
			return $answer;
		}
	}

	/** @return array{status: string, package: Package} */
	private function execute_link_installed( PackageOperation $operation ): array {
		$write_attempted     = false;
		$write_confirmed     = false;
		$lock_release_failed = false;
		$resolved_identifier = $operation->identifier;
		try {
			$result = $this->run_with_updater_lock(
				function () use ( $operation, &$write_attempted, &$write_confirmed, &$resolved_identifier ): array {
					return $this->link_installed( $operation, $write_attempted, $write_confirmed, $resolved_identifier );
				},
				$lock_release_failed,
				'package_link'
			);
		} catch ( \Throwable $failure ) {
			BoosterLogger::log_exception(
				'package connect failed',
				$failure,
				$this->adoption_log_context(
					$operation,
					$resolved_identifier ?? $operation->identifier ?? (string) ( $operation->package_slug ?? '' ),
					'package_link',
					'link_installed',
					$write_attempted && ! $write_confirmed ? 'adoption_unconfirmed' : 'adoption_failed'
				)
			);
			if ( ! $lock_release_failed ) {
				$this->record_adoption_failure( $operation, $resolved_identifier ?? $operation->identifier ?? $operation->package_slug, $failure, $write_attempted, $write_confirmed );
			}
			throw $failure;
		}

		BoosterLogger::log(
			'package connect completed',
			$this->adoption_log_context(
				$operation,
				$resolved_identifier ?? $result['package']->get_identifier(),
				'package_link',
				'link_installed',
				'already-managed' === $result['status'] ? 'package_already_managed' : 'package_adopted'
			)
		);
		$this->record_link_result( $operation, $result );

		return $result;
	}

	/**
	 * @param \Closure(Package): bool $ready
	 * @return array{status: string, package: Package}
	 */
	private function execute_link_working_copy( PackageOperation $operation, string $identifier, \Closure $ready ): array {
		$write_attempted     = false;
		$write_confirmed     = false;
		$lock_release_failed = false;
		try {
			$result = $this->run_with_updater_lock(
				function () use ( $operation, $identifier, $ready, &$write_attempted, &$write_confirmed ): array {
					return $this->link_working_copy( $operation, $identifier, $ready, $write_attempted, $write_confirmed );
				},
				$lock_release_failed,
				'package_link'
			);
		} catch ( \Throwable $failure ) {
			BoosterLogger::log_exception(
				'package connect failed',
				$failure,
				$this->adoption_log_context(
					$operation,
					$identifier,
					'package_connect',
					'link_working_copy',
					$write_attempted && ! $write_confirmed ? 'adoption_unconfirmed' : 'adoption_failed'
				)
			);
			if ( ! $lock_release_failed ) {
				$this->record_adoption_failure( $operation, $identifier, $failure, $write_attempted, $write_confirmed );
			}
			throw $failure;
		}

		BoosterLogger::log(
			'package connect completed',
			$this->adoption_log_context(
				$operation,
				$identifier,
				'package_connect',
				'link_working_copy',
				'already-managed' === $result['status'] ? 'package_already_managed' : 'package_adopted'
			)
		);
		$this->record_link_result( $operation, $result );

		return $result;
	}

	/**
	 * A repeated Connect for a package Booster already manages: the same repository is already
	 * connected; anything else refuses without touching files.
	 *
	 * @return array{status: 'already-managed', package: Package}|array{status: 'failed', outcome_code: 'package_already_exists'}|null
	 */
	private function connected_answer( PackageOperation $operation, string $identifier ): ?array {
		$repository = 'plugin' === $operation->package_type ? $this->plugins : $this->themes;
		if ( ! $repository->has_management_record( $identifier ) ) {
			return null;
		}
		try {
			$existing = $this->find( $operation->package_type, $identifier );
		} catch ( \Throwable ) {
			$existing = null;
		}
		$matching = null === $existing ? null : $this->matching_existing_target( $operation, $existing );

		return null !== $matching
			? array(
				'status'  => 'already-managed',
				'package' => $matching,
			)
			: array(
				'status'       => 'failed',
				'outcome_code' => 'package_already_exists',
			);
	}

	/**
	 * Adopt a version-control working copy without writing a file. The marker, Disabled updates and the
	 * caller's readiness are checked again under the updater lock; the folder name need not match the repository.
	 *
	 * @param \Closure(Package): bool $ready
	 * @return array{status: string, package: Package}
	 */
	private function link_working_copy( PackageOperation $operation, string $identifier, \Closure $ready, bool &$write_attempted = false, bool &$write_confirmed = false ): array {
		// Paused branch sources refuse Connect as they refuse Install, working copies included (#888).
		PackageSourceGate::assert_allowed( PackageSource::BRANCH );
		$package = 'plugin' === $operation->package_type
			? $this->plugins->installed_plugin_from_file( $identifier )
			: $this->themes->installed_theme_from_stylesheet( $identifier );
		PackageMutationGuard::assert_not_booster_plugin( $package );
		$folder = 'plugin' === $operation->package_type
			? rtrim( WP_PLUGIN_DIR, '/\\' ) . '/' . PackageDirectory::installed_slug( 'plugin', $identifier )
			: rtrim( (string) get_theme_root( $identifier ), '/\\' ) . '/' . $identifier;
		if ( ! hash_equals( $identifier, (string) $package->get_identifier() )
			|| ! \RAN\UpdaterSupport\V1\TargetWorkingCopy::is_working_copy( $folder )
			|| true !== $ready( $package ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal domain exception; presentation owns escaping.
			throw new DeploymentCheckFailure( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, 'The installed package changed after this form was opened.' );
		}
		$this->apply_repository( $package, $operation );
		$this->source_guard->assert_allowed( (string) $package->get_provider_code(), (string) $package->get_provider_repository_id(), 'plugin' === $operation->package_type ? 1 : 2, $identifier, PackageSource::BRANCH );
		$write_attempted = true;
		$adoption        = $this->adopt( $operation->package_type, $package );
		if ( 'ran_booster_storage_adoption_conflict' === $adoption->get_diagnostic_id() ) {
			$existing = $this->matching_existing_target( $operation, $package );
			if ( $existing instanceof Package ) {
				return array(
					'status'  => 'already-managed',
					'package' => $existing,
				);
			}
		}
		$adoption->require_success();
		$write_confirmed = true;

		return array(
			'status'  => 'linked',
			'package' => $this->find( $operation->package_type, $identifier ),
		);
	}

	/**
	 * Adopt an already-installed package directly into the native release
	 * source. The readiness callback runs under the updater lock after the
	 * transient package has its final repository and source configuration.
	 *
	 * @param callable(Package): bool $ready
	 * @return array{status: string, package: Package}
	 */
	public function adopt_release(
		PackageOperation $operation,
		ManagedReleaseConfiguration $configuration,
		callable $ready
	): array {
		PackageMutationGuard::assert_package_mutation_allowed();
		if ( 'install' !== $operation->operation || ! $operation->connect_existing
			|| null === $operation->identifier || null !== $operation->subdirectory
			|| DeploymentPolicy::DISABLED !== $operation->deployment_policy ) {
			throw new RuntimeException( 'The release adoption operation is invalid.' );
		}

		try {
			$token = $this->updater_lock->acquire( 'release_adoption' );
		} catch ( \Throwable $lock_failure ) {
			BoosterLogger::log_exception(
				'release adoption refused',
				$lock_failure,
				$this->adoption_log_context( $operation, $operation->identifier, 'release_adoption', 'lock_acquire', DeploymentOutcome::CODE_LOCK_UNAVAILABLE )
			);
			$this->record_adoption_target_outcome( $operation, $operation->identifier, 'failed', DeploymentOutcome::CODE_LOCK_UNAVAILABLE, __( 'Another package operation is in progress.', 'ran-booster' ) );
			throw new RuntimeException( 'Another package operation is in progress.' );
		}
		$write_attempted = false;
		$failure         = null;
		$result          = null;
		try {
			$result = $this->link_installed_release( $operation, $configuration, $ready, $token, $write_attempted );
		} catch ( \Throwable $caught ) {
			$failure = $caught;
		}
		try {
			$released = $this->updater_lock->release( $token );
			if ( ! $released ) {
				throw new RuntimeException( 'The package operation lock could not be released.' );
			}
		} catch ( \Throwable $release_failure ) {
			BoosterLogger::log_exception(
				'release adoption lock release failed',
				$release_failure,
				$this->adoption_log_context( $operation, $operation->identifier, 'release_adoption', 'lock_release', 'adoption_unconfirmed' )
			);
			// Skip Activity recording when updater lock release cannot be confirmed.
			return $this->uncertain_release_adoption( $operation, $release_failure );
		}
		if ( $failure instanceof \Throwable ) {
			BoosterLogger::log_exception(
				'release adoption failed',
				$failure,
				$this->adoption_log_context(
					$operation,
					$operation->identifier,
					'release_adoption',
					'adopt_release',
					$write_attempted ? 'adoption_unconfirmed' : 'adoption_failed'
				)
			);
			if ( $write_attempted ) {
				$this->record_adoption_unconfirmed( $operation, $operation->identifier );
				return $this->uncertain_release_adoption( $operation, $failure );
			}

			$this->record_adoption_failure( $operation, $operation->identifier, $failure, false, false );
			throw $failure;
		}
		if ( ! is_array( $result ) || ! isset( $result['package'] ) || ! $result['package'] instanceof Package ) {
			throw new RuntimeException( 'The release adoption result is invalid.' );
		}

		BoosterLogger::log(
			'release adoption completed',
			$this->adoption_log_context( $operation, $operation->identifier, 'release_adoption', 'adopt_release', 'package_adopted' )
		);
		$this->record_adoption_outcome( $operation, $result['package'], 'succeeded', 'package_adopted', __( 'Installed package connected for published releases.', 'ran-booster' ) );

		return $result;
	}

	/**
	 * The answer for an install that admission refused because the folder is already managed.
	 *
	 * @return array{status: 'already-managed', package: Package}|array{status: 'failed', outcome_code: 'package_already_exists'}
	 */
	private function managed_folder_answer( PackageOperation $operation ): array {
		$existing = $this->managed_in_folder( $operation->package_type, (string) $operation->package_slug );

		return null !== $existing && null !== $this->matching_existing_target( $operation, $existing )
			? array(
				'status'  => 'already-managed',
				'package' => $existing,
			)
			: array(
				'status'       => 'failed',
				'outcome_code' => 'package_already_exists',
			);
	}

	/**
	 * @param (\Closure(Package): bool)|null $connect_ready
	 * @return array{status: 'succeeded'|'already-managed'|'failed', package?: Package, correlation_id: string, outcome_code: string, resolved_ref?: string}
	 */
	private function deploy( PackageOperation $operation, ?bool &$deployment_succeeded = null, ?string $connect_identifier = null, ?\Closure $connect_ready = null ): array {
		$result         = null === $connect_identifier || null === $connect_ready
			? $this->deployments->execute_manual( $operation )
			: $this->deployments->execute_connect( $operation, $connect_identifier, $connect_ready );
		$status         = $result['status'] ?? null;
		$correlation_id = $result['correlation_id'] ?? null;
		$outcome_code   = $result['outcome_code'] ?? null;
		if ( ! in_array( $status, array( 'succeeded', 'failed' ), true )
			|| ! is_string( $correlation_id )
			|| preg_match( '/^[a-f0-9]{32}$/D', $correlation_id ) !== 1
			|| ! is_string( $outcome_code )
		) {
			throw new RuntimeException( 'The manual deployment result is invalid.' );
		}
		$outcome = DeploymentOutcome::from_code( $outcome_code );
		if ( ( 'succeeded' === $status ) !== ( 'succeeded' === $outcome->get_state()->value ) ) {
			throw new RuntimeException( 'The manual deployment result is inconsistent.' );
		}

		$safe = array(
			'status'         => $status,
			'correlation_id' => $correlation_id,
			'outcome_code'   => $outcome_code,
		);
		if ( null !== $connect_identifier && is_string( $result['resolved_ref'] ?? null ) && 1 === preg_match( '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $result['resolved_ref'] ) ) {
			$safe['resolved_ref'] = $result['resolved_ref'];
		}
		if ( 'failed' === $status ) {
			return $safe;
		}

		$deployment_succeeded = true;
		$already_managed      = 'install' === $operation->operation && DeploymentOutcome::CODE_ALREADY_MANAGED === $outcome_code;
		$safe['package']      = null === $connect_identifier
			? $this->deployed_package( $operation, $already_managed )
			: $this->find( $operation->package_type, $connect_identifier );
		if ( $already_managed ) {
			$safe['status'] = 'already-managed';
		}

		return $safe;
	}

	private function deployed_package( PackageOperation $operation, bool $already_managed = false ): Package {
		if ( 'update' === $operation->operation ) {
			return $this->find(
				$operation->package_type,
				$operation->identifier ?? throw new RuntimeException( 'The package identity is unavailable.' )
			);
		}

		$slug = $operation->package_slug ?? throw new RuntimeException( 'The package slug is unavailable.' );
		if ( $already_managed ) {
			return $this->managed_in_folder( $operation->package_type, $slug )
				?? throw new RuntimeException( 'The installed package identity is unavailable.' );
		}

		$installed  = 'plugin' === $operation->package_type
			? $this->plugins->from_slug( $slug )
			: $this->themes->from_slug( $slug );
		$identifier = $installed->get_identifier();
		if ( '' === $identifier ) {
			throw new RuntimeException( 'The installed package identity is unavailable.' );
		}

		return $this->find( $operation->package_type, $identifier );
	}

	private function managed_in_folder( string $type, string $slug ): ?Package {
		try {
			$installed  = 'plugin' === $type ? $this->plugins->from_slug( $slug ) : $this->themes->from_slug( $slug );
			$identifier = $installed->get_identifier();
			if ( '' !== $identifier ) {
				return $this->find( $type, $identifier );
			}
		} catch ( \Throwable ) {
			$installed = null; // Exact-spelling lookup misses a mixed-case managed folder (or a shared folder whose managed file is not first).
		}

		try {
			$managed = 'plugin' === $type ? $this->plugins->all_deployment_plugins() : $this->themes->all_deployment_themes();
		} catch ( \Throwable ) {
			return null;
		}

		$matches = array();
		foreach ( $managed as $package ) {
			$identifier = $package->get_identifier();
			if ( ! is_string( $identifier ) || '' === $identifier ) {
				continue;
			}
			$folder = 'plugin' === $type ? explode( '/', $identifier )[0] : $identifier;
			if ( PackageDirectory::names_collide( $folder, $slug ) ) {
				$matches[] = $package;
			}
		}

		return 1 === count( $matches ) ? $matches[0] : null;
	}

	/**
	 * Connecting by name finds the folder installed_folder_matches() accepts: the source name, else its lower-case new-install form.
	 *
	 * @return Plugin|Theme
	 * @throws PluginNotFound|ThemeNotFound
	 */
	private function installed_by_name( string $type, string $slug ): Package {
		$repository = 'plugin' === $type ? $this->plugins : $this->themes;
		try {
			return $repository->from_slug( $slug );
		} catch ( PluginNotFound | ThemeNotFound $not_found ) {
			$new_install = PackageDirectory::deployment_slug( $slug, null );
			if ( $new_install === $slug ) {
				throw $not_found;
			}
			return $repository->from_slug( $new_install );
		}
	}

	/** @return array{status: string, package: Package} */
	private function link_installed( PackageOperation $operation, bool &$write_attempted = false, bool &$write_confirmed = false, ?string &$resolved_identifier = null ): array {
		// Paused branch sources refuse link-only adoption just as they refuse Install and Connect.
		PackageSourceGate::assert_allowed( PackageSource::BRANCH, fresh: true );
		$slug    = $operation->package_slug ?? throw new RuntimeException( 'The package slug is unavailable.' );
		$package = null === $operation->identifier
			? $this->installed_by_name( $operation->package_type, $slug )
			: ( 'plugin' === $operation->package_type
				? $this->plugins->installed_plugin_from_file( $operation->identifier )
				: $this->themes->installed_theme_from_stylesheet( $operation->identifier ) );
		PackageMutationGuard::assert_not_booster_plugin( $package );
		$identifier = $package->get_identifier();
		if ( '' !== $identifier ) {
			$resolved_identifier = $identifier;
		}
		$folder = PackageDirectory::installed_slug( $operation->package_type, (string) $identifier );
		if ( ! PackageDirectory::installed_folder_matches( $folder, $slug ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal domain exception; the controller escapes each value when it builds the message.
			throw new PackageFolderMismatch( $folder, $operation->subdirectory ?? (string) $operation->repository, $slug );
		}
		$this->apply_repository( $package, $operation );
		$this->source_guard->assert_allowed( (string) $package->get_provider_code(), (string) $package->get_provider_repository_id(), 'plugin' === $operation->package_type ? 1 : 2, (string) $identifier, PackageSource::BRANCH );
		$write_attempted = true;
		$adoption        = $this->adopt( $operation->package_type, $package );
		if ( 'ran_booster_storage_adoption_conflict' === $adoption->get_diagnostic_id() ) {
			$existing = $this->matching_existing_target( $operation, $package );
			if ( $existing instanceof Package ) {
				return array(
					'status'  => 'already-managed',
					'package' => $existing,
				);
			}
		}
		$adoption->require_success();
		$write_confirmed = true;
		if ( '' === $identifier ) {
			throw new RuntimeException( 'The installed package identity is unavailable.' );
		}

		return array(
			'status'  => 'linked',
			'package' => $this->find( $operation->package_type, $identifier ),
		);
	}

	/**
	 * @param callable(Package): bool $ready
	 * @return array{status: string, package: Package}
	 */
	private function link_installed_release( PackageOperation $operation, ManagedReleaseConfiguration $configuration, callable $ready, string $token, bool &$write_attempted ): array {
		$identifier = $operation->identifier ?? throw new RuntimeException( 'The package identity is unavailable.' );
		$package    = 'plugin' === $operation->package_type
			? $this->plugins->installed_plugin_from_file( $identifier )
			: $this->themes->installed_theme_from_stylesheet( $identifier );
		PackageMutationGuard::assert_not_booster_plugin( $package );
		$this->apply_repository( $package, $operation );
		$package->set_subdirectory( null );
		$package->set_source( PackageSource::RELEASE_ASSET, 1 );
		$this->source_guard->assert_allowed(
			(string) $package->get_provider_code(),
			(string) $package->get_provider_repository_id(),
			'plugin' === $operation->package_type ? 1 : 2,
			(string) $package->get_identifier(),
			PackageSource::RELEASE_ASSET
		);
		if ( ! $ready( $package ) ) {
			throw new RuntimeException( 'The package is not ready for published release tracking.' );
		}
		if ( 'plugin' === $operation->package_type && function_exists( 'wp_clean_plugins_cache' ) ) {
			wp_clean_plugins_cache( false );
		} elseif ( 'theme' === $operation->package_type && function_exists( 'wp_clean_themes_cache' ) ) {
			wp_clean_themes_cache( false );
		}
		$confirmed = 'plugin' === $operation->package_type
			? $this->plugins->installed_plugin_from_file( $identifier )
			: $this->themes->installed_theme_from_stylesheet( $identifier );
		if ( ! hash_equals( $identifier, (string) $confirmed->get_identifier() )
			|| ! hash_equals( $token, (string) $this->updater_lock->current_token() ) ) {
			throw new RuntimeException( 'The installed package or updater lock changed during release adoption.' );
		}
		if ( 'plugin' === $operation->package_type ) {
			if ( ! $package instanceof Plugin ) {
				throw new RuntimeException( 'The installed plugin is unavailable.' );
			}
			$write_attempted = true;
			$adoption        = $this->plugins->adopt_release( $package, $configuration, get_current_user_id() );
		} else {
			if ( ! $package instanceof Theme ) {
				throw new RuntimeException( 'The installed theme is unavailable.' );
			}
			$write_attempted = true;
			$adoption        = $this->themes->adopt_release( $package, $configuration, get_current_user_id() );
		}
		ManagedReleaseTargetRegistrar::invalidate_cached_offers( $operation->package_type );
		$adoption->require_success();

		return array(
			'status'  => 'linked',
			'package' => $this->find( $operation->package_type, $identifier ),
		);
	}

	/** @return array{status: 'uncertain', package: Package} */
	private function uncertain_release_adoption( PackageOperation $operation, \Throwable $failure ): array {
		try {
			return array(
				'status'  => 'uncertain',
				'package' => $this->find( $operation->package_type, $operation->identifier ?? throw new RuntimeException( 'The package identity is unavailable.' ) ),
			);
		} catch ( \Throwable ) {
			throw $failure;
		}
	}

	private function matching_existing_target( PackageOperation $operation, Package $requested ): ?Package {
		$identifier = $requested->get_identifier();
		if ( '' === $identifier ) {
			return null;
		}
		try {
			$existing = $this->find( $operation->package_type, $identifier );
		} catch ( \Throwable ) {
			return null;
		}

		return hash_equals( $identifier, (string) $existing->get_identifier() )
			&& $existing->get_provider_code() === $operation->provider_code
			&& hash_equals( (string) $existing->get_provider_repository_id(), (string) $operation->provider_repository_id )
			&& hash_equals( (string) $existing->get_repository(), (string) $operation->repository )
			&& hash_equals( (string) $existing->get_subdirectory(), (string) $operation->subdirectory )
			? $existing
			: null;
	}

	/** @return array{status: string, package?: Package, correlation_id?: string, outcome_code?: string, branch_restore_failed?: bool} */
	private function execute_edit( PackageOperation $operation ): array {
		/** @var array{slug: string, restore_input: array<string, mixed>}|null $committed_edit */
		$committed_edit = null;
		try {
			$prepared = $this->run_with_updater_lock(
				function () use ( $operation, &$committed_edit ): array {
					return $this->edit( $operation, $committed_edit );
				},
				owner_operation: 'package_edit'
			);
		} catch ( \Throwable $failure ) {
			if ( null !== $committed_edit ) {
				$this->restore_branch_change( $operation, $committed_edit['slug'], $committed_edit['restore_input'], null );
			}
			throw $failure;
		}
		if ( ! isset( $prepared['branch_change_restore'] ) ) {
			return array(
				'status'  => $prepared['status'],
				'package' => $prepared['package'],
			);
		}
		$saved         = $prepared['package'];
		$restore_input = $prepared['branch_change_restore'];

		try {
			$update = PackageOperation::update_from_saved_package( $operation, $saved );
		} catch ( \Throwable $failure ) {
			$this->restore_branch_change( $operation, (string) $saved->get_slug(), $restore_input, null );
			throw $failure;
		}

		$deploy_succeeded = false;
		try {
			$deployed = $this->deploy( $update, $deploy_succeeded );
		} catch ( \Throwable $failure ) {
			// Roll back only for allowlisted pre-mutation throws before attempt admission; any other throw may follow file replacement.
			if ( ! $deploy_succeeded
				&& ! $this->deployments->last_manual_attempt_admitted()
				&& $this->is_pre_mutation_deploy_throw( $failure ) ) {
				$correlation_id = $failure instanceof DeploymentStorageFailure ? $failure->get_active_correlation_id() : null;
				$this->restore_branch_change( $operation, (string) $saved->get_slug(), $restore_input, $correlation_id );
			} else {
				$log_context    = array(
					'event'        => 'branch_change_rollback_skipped_uncertain',
					'operation'    => 'edit-' . $operation->package_type,
					'outcome_code' => 'rollback_skipped_uncertain',
					'package_slug' => (string) $saved->get_slug(),
					'step'         => 'branch_change_restore',
				);
				$correlation_id = $failure instanceof DeploymentStorageFailure ? $failure->get_active_correlation_id() : null;
				if ( null !== $correlation_id ) {
					$log_context['correlation_id'] = $correlation_id;
				}
				BoosterLogger::log_exception( 'branch change rollback skipped after uncertain deployment throw', $failure, $log_context );
			}
			throw $failure;
		}
		// Never roll back NEEDS_ATTENTION outcomes: files or WordPress state on disk may have changed.
		if ( 'failed' === $deployed['status']
			&& DeploymentState::FAILED === DeploymentOutcome::from_code( $deployed['outcome_code'] )->get_state() ) {
			$rollback = $this->restore_branch_change(
				$operation,
				(string) $saved->get_slug(),
				$restore_input,
				$deployed['correlation_id']
			);
			if ( 'failed' === $rollback ) {
				$deployed['branch_restore_failed'] = true;
			}
		}

		return $deployed;
	}

	/**
	 * Explicit allowlist of exceptions thrown by deploy() that are guaranteed to occur before any file mutation.
	 */
	private function is_pre_mutation_deploy_throw( \Throwable $failure ): bool {
		if ( $failure instanceof DeploymentCheckFailure || $failure instanceof CredentialShapedRef ) {
			return true;
		}
		if ( ! $failure instanceof DeploymentStorageFailure ) {
			return false;
		}

		return ( null !== $failure->get_active_correlation_id() && ! $failure->is_left_running() )
			|| $failure->is_capacity_exhausted()
			|| $failure->is_database_unsupported();
	}

	/**
	 * @param array{slug: string, restore_input: array<string, mixed>}|null $committed_edit
	 * @return array{status: 'edited'|'conflict', package: Package, branch_change_restore?: array<string, mixed>}
	 */
	private function edit( PackageOperation $operation, ?array &$committed_edit = null ): array {
		$identifier = $operation->identifier ?? throw new RuntimeException( 'The package identity is unavailable.' );
		$existing   = $this->find( $operation->package_type, $identifier );
		if ( ! PackageSnapshotMatcher::matches_operation( $operation, $existing ) ) {
			return array(
				'status'  => 'conflict',
				'package' => $existing,
			);
		}
		$release_managed = PackageSource::RELEASE_ASSET === $existing->get_source();
		if ( $release_managed && null !== $existing->get_subdirectory() ) {
			throw new RuntimeException( 'Published release packages with a repository subdirectory must return to Branch first.' );
		}
		$repository = $release_managed
			? new ManagedRepository(
				$existing->get_provider_code() ?? throw new \TypeError( 'The release package provider is unavailable.' ),
				(string) $existing->get_repository(),
				(string) $existing->get_provider_repository_id(),
				(string) $existing->get_branch(),
				(bool) $existing->get_private(),
				'' === (string) $operation->credential_id ? null : $operation->credential_id
			)
			: $this->repository( $operation, $this->provider_repository_id_for_edit( $operation, $existing ) );
		if ( $repository->provider->value !== $existing->get_provider_code()
			|| $repository->reference->provider_repository_id !== $existing->get_provider_repository_id() ) {
			throw new PackageRepositoryChangeRejected( 'Stop managing this package before connecting a different repository.' );
		}
		$branch_changed = ! $release_managed && (string) $existing->get_branch() !== $repository->branch;
		if ( $branch_changed ) {
			PackageMutationGuard::assert_filesystem_mutation_allowed();
			if ( ! $operation->deployment_policy->allows_manual_mutation() ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal domain exception; presentation owns escaping.
				throw new DeploymentCheckFailure( DeploymentOutcome::CODE_POLICY_BLOCKED, 'The package is disabled for Booster deployments.' );
			}
			PackageSourceGate::assert_allowed( PackageSource::BRANCH );
		}
		$this->source_guard->assert_allowed( $repository->provider->value, $repository->reference->provider_repository_id, 'plugin' === $operation->package_type ? 1 : 2, $identifier, $existing->get_source() );
		$restore_input = null;
		if ( $branch_changed ) {
			$prior_repository = new ManagedRepository(
				$repository->provider->value,
				(string) $existing->get_repository(),
				(string) $existing->get_provider_repository_id(),
				(string) $existing->get_branch(),
				(bool) $existing->get_private(),
				'' === $existing->get_credential_id() ? null : $existing->get_credential_id()
			);
			$restore_input    = array(
				'repository'                 => $prior_repository,
				'branch'                     => $prior_repository->branch,
				'deployment_policy'          => $existing->get_deployment_policy()->value,
				'subdirectory'               => $existing->get_subdirectory(),
				'private'                    => $prior_repository->reference->private,
				'credential_id'              => $prior_repository->reference->credential_id ?? '',
				'provider'                   => $prior_repository->provider->value,
				'provider_repository_id'     => $prior_repository->reference->provider_repository_id,
				'expected_source'            => PackageSource::BRANCH->value,
				'expected_adoption_token'    => AdoptionIdentity::of( $existing ),
				'expected_deployment_policy' => $operation->deployment_policy->value,
			);
		}
		$resetting = ReleaseRecheck::would_reset( $existing->get_source(), $existing->get_deployment_policy(), $operation->deployment_policy );
		$result    = 'plugin' === $operation->package_type
			? $this->plugins->edit_plugin( $identifier, $this->edit_input( $operation, $repository, $existing, $release_managed ) )
			: $this->themes->edit_theme( $identifier, $this->edit_input( $operation, $repository, $existing, $release_managed ) );
		$result->require_success();
		ManagedReleaseTargetRegistrar::invalidate_cached_offers( $operation->package_type );
		if ( null !== $restore_input ) {
			$restore_input['expected_source_revision'] = $existing->get_source_revision() + 1;
			$committed_edit                            = array(
				'slug'          => (string) $existing->get_slug(),
				'restore_input' => $restore_input,
			);
		}
		if ( $resetting ) {
			if ( DeploymentPolicy::DISABLED === $operation->deployment_policy ) {
				ReleaseRecheck::evict( $operation->package_type, $identifier );
			} else {
				ReleaseRecheck::request( $operation->package_type, $identifier );
			}
		}

		$saved = $this->find( $operation->package_type, $identifier );
		if ( null !== $restore_input ) {
			$restore_input['expected_source_revision'] = $saved->get_source_revision();
			$committed_edit                            = array(
				'slug'          => (string) $saved->get_slug(),
				'restore_input' => $restore_input,
			);
			return array(
				'status'                => 'edited',
				'package'               => $saved,
				'branch_change_restore' => $restore_input,
			);
		}

		return array(
			'status'  => 'edited',
			'package' => $saved,
		);
	}

	/**
	 * Restore the pre-edit stored branch via CAS on source_revision, adoption_token, and deployment_policy.
	 * Never throws so the caller preserves the original deployment outcome or failure.
	 *
	 * @param array<string, mixed> $restore_input
	 * @return 'restored'|'skipped_conflict'|'failed'
	 */
	private function restore_branch_change( PackageOperation $operation, string $package_slug, array $restore_input, ?string $correlation_id ): string {
		$log_context = array(
			'operation'    => 'edit-' . $operation->package_type,
			'package_slug' => $package_slug,
			'step'         => 'branch_change_restore',
		);
		if ( null !== $correlation_id ) {
			$log_context['correlation_id'] = $correlation_id;
		}
		$identifier = $operation->identifier;
		if ( ! is_string( $identifier ) || '' === $identifier ) {
			BoosterLogger::log(
				'branch change rollback failed',
				$log_context + array(
					'event'        => 'branch_change_rollback_failed',
					'outcome_code' => 'rollback_failed',
					'reason'       => 'missing_identifier',
				)
			);
			return 'failed';
		}
		$expected_revision = is_int( $restore_input['expected_source_revision'] ?? null ) ? $restore_input['expected_source_revision'] : null;
		$expected_token    = is_string( $restore_input['expected_adoption_token'] ?? null ) ? $restore_input['expected_adoption_token'] : null;
		$expected_policy   = is_string( $restore_input['expected_deployment_policy'] ?? null ) ? $restore_input['expected_deployment_policy'] : null;
		/** @var 'restored'|'skipped_conflict'|null $restore_outcome */
		$restore_outcome   = null;
		$restore_attempted = false;
		$restore           = function () use ( $operation, $identifier, $expected_revision, $expected_token, $expected_policy, $restore_input, &$restore_outcome, &$restore_attempted ): array {
			$restore_attempted = true;
			$current           = $this->find( $operation->package_type, $identifier );
			if ( PackageSource::BRANCH !== $current->get_source()
				|| null === $expected_revision
				|| $current->get_source_revision() !== $expected_revision
				|| null === $expected_token
				|| AdoptionIdentity::of( $current ) !== $expected_token
				|| null === $expected_policy
				|| $current->get_deployment_policy()->value !== $expected_policy ) {
				$restore_outcome = 'skipped_conflict';
				return array();
			}
			$result = 'plugin' === $operation->package_type
				? $this->plugins->edit_plugin( $identifier, $restore_input )
				: $this->themes->edit_theme( $identifier, $restore_input );
			if ( PackageMutationStatus::CONFLICT === $result->get_status() ) {
				$restore_outcome = 'skipped_conflict';
				return array();
			}
			$result->require_success();
			ManagedReleaseTargetRegistrar::invalidate_cached_offers( $operation->package_type );
			$restore_outcome = 'restored';
			return array();
		};
		try {
			$this->run_with_updater_lock( $restore, owner_operation: 'branch_change_restore' );
		} catch ( \Throwable $failure ) {
			if ( null === $restore_outcome ) {
				if ( $restore_attempted ) {
					BoosterLogger::log_exception(
						'branch change rollback failed',
						$failure,
						$log_context + array(
							'event'        => 'branch_change_rollback_failed',
							'outcome_code' => 'rollback_failed',
						)
					);
					return 'failed';
				}
				try {
					// If the updater lock is still occupied (for example after lock_unavailable or lock-release failure),
					// CAS on source_revision, adoption_token, and deployment_policy still prevents clobbering concurrent edits.
					$restore();
				} catch ( \Throwable $retry_failure ) {
					BoosterLogger::log_exception(
						'branch change rollback failed',
						$retry_failure,
						$log_context + array(
							'event'        => 'branch_change_rollback_failed',
							'outcome_code' => 'rollback_failed',
						)
					);
					return 'failed';
				}
			}
		}

		if ( 'skipped_conflict' === $restore_outcome ) {
			BoosterLogger::log(
				'branch change rollback skipped due to concurrent edit',
				$log_context + array(
					'event'        => 'branch_change_rollback_skipped_conflict',
					'outcome_code' => 'rollback_skipped_conflict',
				)
			);
			return 'skipped_conflict';
		}

		BoosterLogger::log(
			'branch change rollback restored',
			$log_context + array(
				'event'        => 'branch_change_rollback_restored',
				'outcome_code' => 'rollback_restored',
			)
		);
		return 'restored';
	}

	/** @return array{status: string, outcome_code?: string} */
	private function remove( PackageOperation $operation ): array {
		$result = $this->removals->execute( $operation );
		$safe   = array( 'status' => $result->status );
		if ( '' !== $result->outcome_code ) {
			$safe['outcome_code'] = $result->outcome_code;
		}

		return $safe;
	}

	private function apply_repository( Package $package, PackageOperation $operation ): void {
		$package->set_repository( $this->repository( $operation, $operation->provider_repository_id ) );
		$package->set_deployment_policy( $operation->deployment_policy );
		$package->set_subdirectory( $operation->subdirectory );
	}

	private function repository( PackageOperation $operation, ?string $provider_repository_id ): ManagedRepository {
		if ( null === $operation->provider_code || null === $operation->repository || null === $operation->branch || null === $provider_repository_id ) {
			throw new RuntimeException( 'The package repository is unavailable.' );
		}

		return new ManagedRepository(
			$operation->provider_code,
			$operation->repository,
			$provider_repository_id,
			$operation->branch,
			$operation->is_private,
			$operation->credential_id
		);
	}

	private function provider_repository_id_for_edit( PackageOperation $operation, Package $existing ): ?string {
		if ( in_array( $operation->provider_repository_identity_source, array( 'picker', 'resolved' ), true ) ) {
			return $operation->provider_repository_id;
		}
		if ( (string) $existing->get_repository() !== $operation->repository || $existing->get_provider_code() !== $operation->provider_code ) {
			return null;
		}

		return $existing->get_provider_repository_id();
	}

	/** @return array<string, mixed> */
	private function edit_input( PackageOperation $operation, ManagedRepository $repository, Package $existing, bool $release_managed ): array {
		$expected_source          = $operation->expected_package['source'] ?? null;
		$expected_source_revision = $operation->get_expected_source_revision();
		if ( ! $expected_source instanceof PackageSource || null === $expected_source_revision ) {
			throw new RuntimeException( 'The expected package source is unavailable.' );
		}

		return array(
			'repository'               => $repository,
			'branch'                   => $repository->branch,
			'deployment_policy'        => $operation->deployment_policy->value,
			'subdirectory'             => $release_managed ? $existing->get_subdirectory() : $operation->subdirectory,
			'private'                  => $repository->reference->private,
			'credential_id'            => $repository->reference->credential_id ?? '',
			'provider'                 => $repository->provider->value,
			'provider_repository_id'   => $repository->reference->provider_repository_id,
			'expected_source'          => $expected_source->value,
			'expected_source_revision' => $expected_source_revision,
			'expected_adoption_token'  => $operation->get_expected_adoption_token(),
		);
	}

	/**
	 * @template TResult of array<string, mixed>
	 * @param callable(): TResult $operation
	 * @return TResult
	 */
	private function run_with_updater_lock( callable $operation, bool &$lock_release_failed = false, string $owner_operation = WordPressUpdaterLock::DEFAULT_OPERATION ): array {
		$lock_release_failed = false;
		try {
			$token = $this->updater_lock->acquire( $owner_operation );
		} catch ( \Throwable $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal lock failures are not rendered; retain the original failure chain.
			throw new RuntimeException( 'Another package operation is in progress.', 0, $failure );
		}

		try {
			return $operation();
		} finally {
			try {
				$released = $this->updater_lock->release( $token );
			} catch ( \Throwable $failure ) {
				$lock_release_failed = true;
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal lock failures are not rendered; retain the original failure chain.
				throw new RuntimeException( 'The package operation lock could not be released.', 0, $failure );
			}
			if ( ! $released ) {
				$lock_release_failed = true;
				throw new RuntimeException( 'The package operation lock could not be released.' );
			}
		}
	}

	private function find( string $type, string $identifier ): Package {
		return 'plugin' === $type
			? $this->plugins->booster_plugin_from_file( $identifier )
			: $this->themes->booster_theme_from_stylesheet( $identifier );
	}

	private function adopt( string $type, Package $package ): PackageMutationResult {
		if ( 'plugin' === $type ) {
			if ( ! $package instanceof Plugin ) {
				throw new RuntimeException( 'The installed plugin is unavailable.' );
			}

			$result = $this->plugins->adopt( $package );
		} else {
			if ( ! $package instanceof Theme ) {
				throw new RuntimeException( 'The installed theme is unavailable.' );
			}

			$result = $this->themes->adopt( $package );
		}
		if ( $result->is_successful() ) {
			ManagedReleaseTargetRegistrar::invalidate_cached_offers( $type );
		}

		return $result;
	}

	/** @param array{status: string, package: Package} $result */
	private function record_link_result( PackageOperation $operation, array $result ): void {
		if ( 'linked' === $result['status'] ) {
			$this->record_adoption_outcome( $operation, $result['package'], 'succeeded', 'package_adopted', __( 'Installed package connected by Booster.', 'ran-booster' ) );
		} elseif ( 'already-managed' === $result['status'] ) {
			$this->record_adoption_outcome( $operation, $result['package'], 'skipped', 'package_already_managed', __( 'Installed package is already managed by Booster.', 'ran-booster' ) );
		}
	}

	private function record_adoption_outcome( PackageOperation $operation, Package $package, string $status, string $reason, string $message ): void {
		$store = $this->available_activity_store();
		if ( null === $store ) {
			return;
		}
		$provider   = $package->get_provider_code() ?? $operation->provider_code;
		$identifier = $package->get_identifier();
		if ( ! is_string( $provider ) || '' === $provider || '' === $identifier ) {
			return;
		}
		$token     = AdoptionIdentity::of( $package );
		$reference = null;
		if ( null !== $token ) {
			$locator       = (string) $package->get_repository();
			$repository_id = $package->get_provider_repository_id();
			if ( '' !== $locator && is_string( $repository_id ) && '' !== $repository_id && AdoptionIdentity::matches( $token, $provider, $repository_id ) ) {
				$credential_id = $package->get_credential_id();
				try {
					$reference = new RepositoryReference( $locator, $repository_id, (bool) $package->is_private(), '' === $credential_id ? null : $credential_id );
				} catch ( \Throwable ) {
					$token = null;
				}
			} else {
				$token = null;
			}
		}

		$this->write_adoption_activity( $store, $provider, $operation->package_type, $identifier, $token, $reference, $status, $reason, $message );
	}

	private function record_adoption_failure(
		PackageOperation $operation,
		?string $identifier,
		\Throwable $failure,
		bool $write_attempted,
		bool $write_confirmed
	): void {
		if ( $write_confirmed
			|| ( $failure instanceof PackageStorageFailure && $failure->is_recovery_required() )
			|| ( $write_attempted && ! $failure instanceof PackageStorageFailure ) ) {
			$this->record_adoption_unconfirmed( $operation, $identifier );
			return;
		}
		if ( $failure instanceof PackageFolderMismatch ) {
			$this->record_adoption_target_outcome( $operation, $identifier, 'rejected', 'package_folder_mismatch', __( 'The installed package folder does not match the selected repository.', 'ran-booster' ) );
			return;
		}
		if ( $failure instanceof PluginNotFound || $failure instanceof ThemeNotFound ) {
			$this->record_adoption_target_outcome( $operation, $identifier, 'rejected', 'package_not_found', __( 'The installed package could not be found on this site.', 'ran-booster' ) );
			return;
		}
		if ( $failure instanceof DeploymentCheckFailure ) {
			$paused = DeploymentOutcome::CODE_SOURCE_PAUSED === $failure->outcome_code;
			$this->record_adoption_target_outcome(
				$operation,
				$identifier,
				$paused ? 'skipped' : 'rejected',
				$failure->outcome_code,
				$paused ? __( 'Updates are paused by a site setting.', 'ran-booster' ) : __( 'Connecting the package was rejected.', 'ran-booster' )
			);
			return;
		}
		if ( $failure instanceof PackageStorageFailure ) {
			$diagnostic = $failure->get_diagnostic_id();
			if ( 'ran_booster_repository_source_conflict' === $diagnostic ) {
				$this->record_adoption_target_outcome( $operation, $identifier, 'rejected', DeploymentOutcome::CODE_REPOSITORY_SOURCE_CONFLICT, __( 'This repository conflicts with another managed package source.', 'ran-booster' ) );
				return;
			}
			if ( 'ran_booster_storage_adoption_conflict' === $diagnostic ) {
				$this->record_adoption_target_outcome( $operation, $identifier, 'rejected', 'package_already_exists', __( 'Another managed package already uses this installed folder.', 'ran-booster' ) );
				return;
			}
			$this->record_adoption_target_outcome( $operation, $identifier, 'failed', 'adoption_failed', __( 'Booster could not save the package management record.', 'ran-booster' ) );
			return;
		}
		$this->record_adoption_target_outcome( $operation, $identifier, 'failed', 'adoption_failed', __( 'Connecting the package failed.', 'ran-booster' ) );
	}

	private function record_adoption_unconfirmed( PackageOperation $operation, ?string $identifier ): void {
		$store    = $this->available_activity_store();
		$provider = $operation->provider_code;
		if ( null === $store || ! is_string( $provider ) || '' === $provider || ! is_string( $identifier ) || '' === $identifier ) {
			return;
		}
		$this->write_adoption_activity(
			$store,
			$provider,
			$operation->package_type,
			$identifier,
			null,
			null,
			null,
			'adoption.unconfirmed',
			__( 'Connecting the package could not be confirmed after writing management state.', 'ran-booster' )
		);
	}

	private function record_adoption_target_outcome( PackageOperation $operation, ?string $identifier, string $status, string $reason, string $message ): void {
		$store    = $this->available_activity_store();
		$provider = $operation->provider_code;
		if ( null === $store || ! is_string( $provider ) || '' === $provider || ! is_string( $identifier ) || '' === $identifier ) {
			return;
		}
		$this->write_adoption_activity( $store, $provider, $operation->package_type, $identifier, null, null, $status, $reason, $message );
	}

	/** @return array<string, string> */
	private function adoption_log_context( PackageOperation $operation, string $identifier, string $log_operation, string $step, string $outcome_code ): array {
		return array_filter(
			array(
				'package_slug' => PackageDirectory::installed_slug( $operation->package_type, $identifier ),
				'provider'     => (string) ( $operation->provider_code ?? '' ),
				'operation'    => $log_operation,
				'step'         => $step,
				'outcome_code' => $outcome_code,
			),
			static fn ( string $value ): bool => '' !== $value
		);
	}

	private function available_activity_store(): ?ActivityStore {
		try {
			$store = $this->activity ?? new ActivityStore();
			return $store->available() ? $store : null;
		} catch ( \Throwable ) {
			return null;
		}
	}

	/**
	 * Optional Activity recording for shared adoption outcomes. Failures are isolated
	 * so reporting never alters the operation result or original exception.
	 */
	private function write_adoption_activity(
		ActivityStore $store,
		string $provider,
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
			$actor = function_exists( 'get_current_user_id' ) ? max( 0, (int) get_current_user_id() ) : 0;
			$id    = $store->begin(
				$provider,
				new ActivityRequest( 'package.adopt', $reference, $type, $identifier ),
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
		} catch ( \Throwable $failure ) {
			BoosterLogger::log_exception(
				'Package adoption Activity not recorded.',
				$failure,
				array(
					'operation' => 'package.adopt',
					'step'      => 'activity',
				)
			);
		}
	}
}
