<?php
/**
 * WordPress host adapter for admitted Branch deployments.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

// Internal exception values are control-flow/diagnostic transport, not rendered output.
// Local writability probes intentionally use PHP primitives.

namespace RAN\Deployment;

use RAN\Logging\BoosterLogger;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive as ProviderPreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\AdmittedArchiveSource;
use RAN\WPBranchUpdater\V1\Contract\AdmittedAttemptReasonJournal;
use RAN\WPBranchUpdater\V1\Contract\AdmittedBranchArtifact;
use RAN\WPBranchUpdater\V1\Contract\AdmittedPackageExecutor;
use RAN\WPBranchUpdater\V1\Contract\AdmittedTargetFacts;
use RAN\WPBranchUpdater\V1\Contract\MutationLock;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchDurabilityFailure;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchStageFailure;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedFailureReason;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentDeclaration;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentLockReleaseFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentLockStorageFailure;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Translate one already-admitted Booster attempt into the branch-updater host contracts.
 *
 * This object deliberately owns no deployment sequencing. The external admitted runner
 * is the sole authority for ordering, mutation fencing, postconditions and terminal codes.
 *
 * @internal Branch deployment composition only.
 */
final class AdmittedBranchHostAdapter implements AdmittedAttemptReasonJournal, AdmittedArchiveSource, AdmittedTargetFacts, AdmittedPackageExecutor, MutationLock {

	private ?ProviderPreparedArchive $provider_archive = null;
	private ?string $mutation_lock_token               = null;
	private ?DeploymentOutcome $provider_observation   = null;
	private ?string $displaced_outcome                 = null;
	/** @var array{identifier:string,version:string,active:bool}|null The in-lock baseline and the verified installed state. */
	private ?array $baseline_state = null;
	/** @var array{identifier:string,version:string,active:bool}|null */
	private ?array $installed_state = null;

	public function __construct(
		private DeploymentAttempt $attempt,
		private readonly DeploymentAttemptRepository $attempts,
		private readonly PluginRepository $plugins,
		private readonly ThemeRepository $themes,
		private readonly ProviderRegistry $providers,
		private readonly RepositorySourceGuard $source_guard,
		private readonly WordPressUpdaterLock $updater_lock,
		private readonly WordPressCorePackageExecutor $executor,
		private readonly string $maintenance_path,
		private readonly ?\Closure $connect_ready = null
	) {
		if ( '' === trim( $maintenance_path ) ) {
			throw new RuntimeException( 'The WordPress maintenance path is invalid.' );
		}
		$data = $attempt->safe_data();
		if ( null !== $connect_ready && ( 'install' !== $data['operation'] || 'manual' !== $data['source'] || null === $attempt->get_request()->connect_identifier ) ) {
			throw new RuntimeException( 'The connect attempt is invalid.' );
		}
	}

	/**
	 * Verify local ZIP extension, temp directory, filesystem method/writability, and compressed download space.
	 *
	 * @internal Shared with BranchArchiveTransfer during archive preparation.
	 */
	public static function assert_local_readiness( BranchDeploymentDeclaration $deployment, int $maximum_artifact_bytes, bool $check_destination_readiness = true ): void {
		if ( ! class_exists( ZipArchive::class ) ) {
			BranchArchiveTransfer::stage_outcome( DeploymentOutcome::CODE_DEPLOYMENT_ZIP_EXTENSION_MISSING );
		}
		$temp_root = self::canonical_writable_directory( get_temp_dir() );
		if ( null === $temp_root ) {
			BranchArchiveTransfer::stage_outcome( DeploymentOutcome::CODE_DEPLOYMENT_DIRECTORY_UNWRITABLE );
		}
		if ( $check_destination_readiness ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			if ( 'direct' === get_filesystem_method() ) {
				$content_root = defined( 'WP_CONTENT_DIR' ) ? self::canonical_writable_directory( WP_CONTENT_DIR ) : null;
				$destination  = self::canonical_writable_directory( self::destination_root( $deployment ) );
				if ( null === $content_root || null === $destination ) {
					BranchArchiveTransfer::stage_outcome( DeploymentOutcome::CODE_DEPLOYMENT_DIRECTORY_UNWRITABLE );
				}
			} elseif ( true !== WP_Filesystem() ) {
				BranchArchiveTransfer::stage_outcome( DeploymentOutcome::CODE_DEPLOYMENT_FILESYSTEM_UNSUPPORTED );
			}
		}
		$available = disk_free_space( $temp_root );
		if ( false === $available || $available < $maximum_artifact_bytes ) {
			BranchArchiveTransfer::stage_outcome( DeploymentOutcome::CODE_DEPLOYMENT_DISK_SPACE_LOW );
		}
	}

	/**
	 * Verify expanded destination and upgrade capacity (2x expanded bytes + 10% overhead).
	 *
	 * @internal Shared with BranchArchiveTransfer during archive preparation.
	 */
	public static function assert_artifact_capacity( PreparedArchive $artifact, BranchDeploymentDeclaration $deployment ): void {
		$expanded = $artifact->expanded_bytes();
		$overhead = intdiv( $expanded, 10 ) + ( 0 === $expanded % 10 ? 0 : 1 );
		if ( $expanded > intdiv( PHP_INT_MAX - $overhead, 2 ) ) {
			BranchArchiveTransfer::stage_outcome( DeploymentOutcome::CODE_DEPLOYMENT_DISK_SPACE_LOW );
		}
		$required              = ( $expanded * 2 ) + $overhead;
		$upgrade_available     = defined( 'WP_CONTENT_DIR' ) ? disk_free_space( WP_CONTENT_DIR ) : false;
		$destination_available = disk_free_space( self::destination_root( $deployment ) );
		if ( false === $upgrade_available || false === $destination_available || $upgrade_available < $required || $destination_available < $required ) {
			BranchArchiveTransfer::stage_outcome( DeploymentOutcome::CODE_DEPLOYMENT_DISK_SPACE_LOW );
		}
	}

	/**
	 * Branch Connect (#1424): the exact installed package this request replaces and adopts, or null.
	 * Only the admitting request carries the readiness check, so a reclaimed row never connects.
	 */
	private function connect_identifier(): ?string {
		return null === $this->connect_ready ? null : $this->attempt->get_request()->connect_identifier;
	}

	/** Construct the immutable package declaration from Booster's admitted snapshot. */
	public function declaration(): BranchDeploymentDeclaration {
		if ( null !== $this->attempt->get_request()->expected_identifier && ( ! defined( \RAN\WPBranchUpdater\V1\Runtime\BranchUpdater::class . '::ADMITTED_API_VERSION' ) || ! in_array( constant( \RAN\WPBranchUpdater\V1\Runtime\BranchUpdater::class . '::ADMITTED_API_VERSION' ), array( 3, 4 ), true ) ) ) {
			$this->stage( DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE );
		}
		if ( null === $this->attempt->safe_data()['mutation_started_at'] && PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true ) ) {
			$this->stage( DeploymentOutcome::CODE_SOURCE_PAUSED );
		}
		$data       = $this->attempt->safe_data();
		$request    = $this->attempt->get_request();
		$identifier = null;
		if ( null !== $request->selected_commit ) {
			if ( 'webhook' === $data['source'] || $data['requested_ref'] !== $request->selected_commit ) {
				$this->stage( DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID );
			}
			if ( ! defined( \RAN\WPBranchUpdater\V1\Runtime\BranchUpdater::class . '::ADMITTED_API_VERSION' ) || ! in_array( constant( \RAN\WPBranchUpdater\V1\Runtime\BranchUpdater::class . '::ADMITTED_API_VERSION' ), array( 2, 3, 4 ), true ) || 2 !== ( $this->providers->metadata()[ (string) $data['provider'] ]->archive_api_version ?? 1 ) ) {
				$this->stage( DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE );
			}
		}

		$connect = $this->connect_identifier();
		if ( null !== $connect && 'plugin' === $data['package_type'] && ! str_contains( $connect, '/' ) ) {
			$this->stage( DeploymentOutcome::CODE_PACKAGE_SINGLE_FILE_UNSUPPORTED );
		}
		if ( 'update' === $data['operation'] ) {
			if ( null === $request->adoption_token || null === $request->installed_identifier ) {
				$this->stage( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED );
			}
			try {
				$identifier = $request->installed_identifier;
				$this->assert_package_snapshot( $this->package_from_identifier( (string) $data['package_type'], $identifier ), $data, $request );
			} catch ( AdmittedBranchStageFailure $failure ) {
				throw $failure;
			} catch ( PackageStorageFailure $failure ) {
				$this->stage_package_storage_failure( $failure );
			} catch ( Throwable ) {
				$this->stage( DeploymentOutcome::CODE_POLICY_BLOCKED );
			}
			if ( 'plugin' === $data['package_type'] && ! str_contains( $identifier, '/' ) ) {
				$this->stage( DeploymentOutcome::CODE_PACKAGE_SINGLE_FILE_UNSUPPORTED );
			}
		}

		// Connect runs the runner's update path on the installed package: its baseline, downgrade check and exact main file.
		return new BranchDeploymentDeclaration(
			(string) $this->attempt->get_id(),
			(string) $data['package_type'],
			$request->package_slug,
			$request->repository,
			(string) $data['provider_repository_id'],
			$request->configured_branch,
			'webhook' === $data['source'] ? (string) $data['requested_ref'] : null,
			null === $connect ? (string) $data['operation'] : 'update',
			$request->subdirectory,
			$connect ?? $identifier,
			// The Branch updater reads selected_commit as confirmed rollback intent; updates keep its downgrade check (#1326).
			...( null === $request->selected_commit || 'install' !== $data['operation'] ? array() : array( 'selected_commit' => $request->selected_commit ) ),
			...( null === $request->expected_identifier ? array() : array( 'expected_identifier' => $request->expected_identifier ) )
		);
	}

	public function record_resolved_ref( string $ref ): void {
		try {
			$this->attempt = $this->attempts->record_resolved_ref( $this->attempt->get_id(), $ref );
		} catch ( DeploymentStorageFailure $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed failure text and chained exceptions preserve durable failure mapping; they are not output.
			throw new AdmittedBranchDurabilityFailure( previous: $failure );
		}
	}

	public function mark_mutation_started(): void {
		try {
			$result = $this->attempts->mark_mutation_started( $this->attempt->get_id(), owns_lock: fn (): bool => null !== $this->mutation_lock_token && $this->mutation_lock_token === $this->updater_lock->current_token() );
			if ( $result instanceof DeploymentOutcome ) {
				$this->stage( $result->get_code() );
			}
			$this->attempt = $result;
		} catch ( DeploymentStorageFailure $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed failure text and chained exceptions preserve durable failure mapping; they are not output.
			throw new AdmittedBranchDurabilityFailure( previous: $failure );
		}
	}

	public function finish( string $code ): void {
		$this->finish_attempt( $code );
	}

	/**
	 * Record a terminal outcome together with the runner's closed failure reason (#854).
	 *
	 * Preserves any carried ProviderFailure matching `$code` and records target working-copy
	 * observations only on pre-mutation policy blocks.
	 */
	public function finish_with_reason( string $code, AdmittedFailureReason $reason ): void {
		$observed = DeploymentOutcome::CODE_POLICY_BLOCKED === $code && FailureReason::TARGET_IS_WORKING_COPY === $reason->reason
			&& ! $reason->cleanup_failed && null === $reason->primary_outcome
			&& DeploymentState::RUNNING === $this->attempt->get_state() && null === $this->attempt->safe_data()['mutation_started_at'];
		$this->finish_attempt( $code, $observed ? $this->attempt : null, $reason );
	}

	private function finish_attempt( string $code, ?DeploymentAttempt $working_copy_observation = null, ?AdmittedFailureReason $failure_reason = null ): void {
		try {
			$observed                   = $this->provider_observation;
			$displaced                  = $this->displaced_outcome;
			$this->provider_observation = null;
			$this->displaced_outcome    = null;
			$outcome                    = null !== $observed && $observed->get_code() === $code ? $observed : DeploymentOutcome::from_code( $code );
			if ( null !== $displaced && DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED === $code && $displaced !== $code ) {
				$failure_reason = null === $failure_reason
					? new AdmittedFailureReason( FailureReason::CLEANUP_ALSO_FAILED, null, $displaced, true )
					: $failure_reason->with_cleanup( $displaced );
			}
			$this->attempt = $this->attempts->finish( $this->attempt->get_id(), $outcome, working_copy_observation: $working_copy_observation, failure_reason: $failure_reason );
		} catch ( DeploymentStorageFailure $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed failure text and chained exceptions preserve durable failure mapping; they are not output.
			throw new AdmittedBranchDurabilityFailure( previous: $failure );
		}
	}

	public function terminal_attempt(): DeploymentAttempt {
		if ( ! $this->attempt->get_state()->is_terminal() || null === $this->attempt->get_outcome() ) {
			throw DeploymentStorageFailure::inconsistent();
		}

		return $this->attempt;
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterfaceAfterLastUsed -- AdmittedArchiveSource requires the baseline parameter; this host prepares from its already-admitted deployment attempt.
	public function prepare( BranchDeploymentDeclaration $deployment, ?array $baseline ): AdmittedBranchArtifact {
		$this->assert_declaration( $deployment );
		if ( null !== $this->provider_archive ) {
			throw new RuntimeException( 'The admitted archive source is already consumed.' );
		}

		$data            = $this->attempt->safe_data();
		$request         = $this->attempt->get_request();
		$reference       = new RepositoryReference( $request->repository, (string) $data['provider_repository_id'], $request->is_private, $request->credential_id );
		$archive_request = new ArchiveRequest(
			$reference,
			(string) $data['requested_ref'],
			'webhook' === $data['source'] ? $request->configured_branch : null,
			selected_commit: $request->selected_commit
		);

		$this->displaced_outcome = null;
		$prepared                = BranchArchiveTransfer::prepare_validated_archive(
			$this->providers,
			ProviderCode::parse( (string) $data['provider'] ),
			$archive_request,
			$deployment,
			$request->maximum_artifact_bytes,
			$this->attempt->log_context(),
			$this->stage_provider_failure( ... ),
			true,
			function ( ProviderPreparedArchive $provider_archive ): void {
				$this->provider_archive = $provider_archive;
			},
			function ( string $displaced ): void {
				$this->displaced_outcome = $displaced;
			}
		);

		return $prepared['artifact'];
	}

	public function verify_current_head(): void {
		if ( null === $this->provider_archive ) {
			$this->stage( DeploymentOutcome::CODE_PROVIDER_FAILED );
		}
		BranchArchiveTransfer::verify_provider_head( $this->provider_archive, $this->attempt->log_context(), $this->stage_provider_failure( ... ) );
	}

	public function assert_mutation_allowed(): void {
		PackageMutationGuard::assert_filesystem_mutation_allowed();
	}

	public function target_directory( BranchDeploymentDeclaration $deployment ): string {
		$this->assert_declaration( $deployment );
		return rtrim( self::destination_root( $deployment ), '/\\' ) . '/' . $deployment->slug;
	}

	public function frozen_target( BranchDeploymentDeclaration $deployment, bool $defer_existing ): ?array {
		$this->assert_declaration( $deployment );
		$data    = $this->attempt->safe_data();
		$request = $this->attempt->get_request();

		try {
			$connect = $this->connect_identifier();
			if ( null !== $connect ) {
				$baseline = $this->connect_target( (string) $data['package_type'], $connect );
				if ( ! $defer_existing ) {
					$this->baseline_state = $baseline;
				}
				return $baseline;
			}
			if ( 'install' === $data['operation'] ) {
				$blocker = PackageMutationGuard::pre_install_blocker( (string) $data['package_type'], $request->package_slug, PackageSource::BRANCH, check_destination: true );
				if ( 'source_paused' === $blocker || 'self_update_blocked' === $blocker ) {
					$this->stage( 'source_paused' === $blocker ? DeploymentOutcome::CODE_SOURCE_PAUSED : DeploymentOutcome::CODE_DEPLOYMENT_SELF_UPDATE_BLOCKED );
				}
				if ( 'destination_exists' === $blocker ) {
					if ( $this->existing_management_matches_install_target() ) {
						if ( $defer_existing ) {
							return null;
						}
						$this->stage( DeploymentOutcome::CODE_ALREADY_MANAGED );
					}
					$this->stage( DeploymentOutcome::CODE_DEPLOYMENT_DESTINATION_EXISTS );
				}
				$this->source_guard->assert_allowed(
					(string) $data['provider'],
					(string) $data['provider_repository_id'],
					'plugin' === $data['package_type'] ? 1 : 2,
					$request->package_slug,
					PackageSource::BRANCH
				);
				return null;
			}

			if ( null === $deployment->installed_identifier || null === $request->installed_identifier ) {
				$this->stage( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED );
			}
			// The admitted identifier is exact; a folder shared by several plugins is not ambiguous.
			$package = $this->package_from_identifier( (string) $data['package_type'], $request->installed_identifier );
			$this->assert_package_snapshot( $package, $data, $request );
			$identifier = (string) $package->get_identifier();
			if ( ! hash_equals( $deployment->installed_identifier, $identifier ) ) {
				$this->stage( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED );
			}
			$baseline = array( 'identifier' => $identifier ) + $this->package_runtime_state( $package );
			if ( ! $defer_existing ) {
				$this->baseline_state = $baseline;
			}
			return $baseline;
		} catch ( PackageStorageFailure $failure ) {
			$this->stage_package_storage_failure( $failure );
		}
	}

	/**
	 * The installed package, version and previous version after a deployed outcome, for ran_booster_package_installed.
	 *
	 * @return array{identifier:string,version:string,previous_version:?string}|null
	 */
	public function installed_facts(): ?array {
		return null === $this->installed_state ? null : array(
			'identifier'       => $this->installed_state['identifier'],
			'version'          => $this->installed_state['version'],
			'previous_version' => $this->baseline_state['version'] ?? null,
		);
	}

	public function maintenance_active(): bool {
		return PackageMutationGuard::maintenance_active( $this->maintenance_path );
	}

	public function recheck_managed( BranchDeploymentDeclaration $deployment ): void {
		$this->assert_declaration( $deployment );
		$data    = $this->attempt->safe_data();
		$request = $this->attempt->get_request();
		$connect = $this->connect_identifier();
		if ( null !== $connect ) {
			// The replaced package is still the exact unmanaged target; adoption follows under this lock.
			$repository = 'plugin' === $data['package_type'] ? $this->plugins : $this->themes;
			if ( ! $repository->is_installed( $connect ) || $repository->has_management_record( $connect ) ) {
				throw new RuntimeException( 'The connected package changed during deployment.' );
			}
			return;
		}
		try {
			if ( null === $request->installed_identifier ) {
				$this->stage( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED );
			}
			$this->assert_package_snapshot( $this->package_from_identifier( (string) $data['package_type'], $request->installed_identifier ), $data, $request );
		} catch ( PackageStorageFailure $failure ) {
			$this->stage_package_storage_failure( $failure );
		}
	}

	public function installed( BranchDeploymentDeclaration $deployment ): array {
		$this->assert_declaration( $deployment );
		$known = $deployment->installed_identifier;
		// An update reads its exact admitted target, so a sibling in a shared folder is never read; an install looks up by folder.
		$package    = null === $known
			? $this->installed_package( $deployment->package_type, $deployment->slug )
			: $this->installed_package_from_identifier( $deployment->package_type, $known );
		$identifier = (string) $package->get_identifier();
		// Exact identity, so a case-only folder drift on a case-insensitive filesystem is refused here.
		if ( '' === $identifier || ( null !== $known && $identifier !== $known ) || ( null !== $this->attempt->get_request()->expected_identifier && $identifier !== $this->attempt->get_request()->expected_identifier ) ) {
			throw new RuntimeException( 'The installed package identity is unavailable.' );
		}
		$this->installed_state = array( 'identifier' => $identifier ) + $this->package_runtime_state( $package );
		return $this->installed_state;
	}

	public function baseline_now( BranchDeploymentDeclaration $deployment, array $baseline ): ?array {
		try {
			$current  = null === $this->connect_identifier()
				? $this->package_from_identifier( $deployment->package_type, $baseline['identifier'] )
				: $this->installed_package_from_identifier( $deployment->package_type, $baseline['identifier'] );
			$observed = array( 'identifier' => (string) $current->get_identifier() ) + $this->package_runtime_state( $current );
			if ( $observed['identifier'] !== $baseline['identifier']
				|| $observed['version'] !== $baseline['version']
				|| $observed['active'] !== $baseline['active'] ) {
				$this->log_boundary(
					'branch update post-swap baseline changed',
					'branch_update_baseline_check',
					DeploymentOutcome::CODE_RESTORATION_UNCERTAIN,
					array( 'branch_reason' => FailureReason::BASELINE_CHANGED->value )
				);
			}

			return $observed;
		} catch ( Throwable $failure ) {
			$this->log_boundary_exception(
				'branch update post-swap baseline unreadable',
				$failure,
				'branch_update_baseline_check',
				DeploymentOutcome::CODE_RESTORATION_UNCERTAIN,
				array( 'branch_reason' => FailureReason::BASELINE_UNREADABLE->value )
			);

			return null;
		}
	}

	public function adopt( BranchDeploymentDeclaration $deployment ): bool {
		$this->assert_declaration( $deployment );
		$connect   = $this->connect_identifier();
		$installed = null === $connect
			? $this->installed_package( $deployment->package_type, $deployment->slug )
			: $this->installed_package_from_identifier( $deployment->package_type, $connect );
		$request   = $this->attempt->get_request();
		if ( ( null !== $connect && $installed->get_identifier() !== $connect )
			|| ( null !== $request->expected_identifier && $installed->get_identifier() !== $request->expected_identifier ) ) {
			return false;
		}
		$data       = $this->attempt->safe_data();
		$repository = new ManagedRepository(
			(string) $data['provider'],
			$request->repository,
			(string) $data['provider_repository_id'],
			$request->configured_branch,
			$request->is_private,
			$request->credential_id
		);
		$installed->set_repository( $repository );
		$installed->set_subdirectory( $request->subdirectory );
		$installed->set_deployment_policy( $request->deployment_policy );
		$result = $installed instanceof \RAN\Plugin ? $this->plugins->adopt( $installed ) : $this->themes->adopt( $installed );
		if ( $result->is_successful() ) {
			ManagedReleaseTargetRegistrar::invalidate_cached_offers( $installed instanceof \RAN\Plugin ? 'plugin' : 'theme' );
			return true;
		}
		return 'ran_booster_storage_adoption_conflict' === $result->get_diagnostic_id()
			&& $this->existing_management_matches_installed_target( $installed );
	}

	public function preflight( BranchDeploymentDeclaration $deployment, AdmittedBranchArtifact $artifact ): void {
		$this->assert_declaration( $deployment );
		if ( ! $artifact instanceof PreparedArchive ) {
			throw new RuntimeException( 'The admitted branch artifact is not a prepared package archive.' );
		}
		$artifact->assert_unchanged();
	}

	public function execute( BranchDeploymentDeclaration $deployment, ?array $baseline, AdmittedBranchArtifact $artifact ): CorePackageExecutionResult {
		$this->assert_declaration( $deployment );
		if ( ! $artifact instanceof PreparedArchive ) {
			throw new RuntimeException( 'The admitted branch artifact is not a prepared package archive.' );
		}
		$baseline_identifier = null;
		if ( 'install' !== $deployment->operation ) {
			if ( null === $baseline ) {
				throw new RuntimeException( 'The managed package baseline is unavailable.' );
			}
			$baseline_identifier = $baseline['identifier'];
		}

		$this->log_boundary( 'branch update file-swap handoff', 'branch_update_execute', 'handoff' );
		try {
			if ( null === $baseline_identifier ) {
				$result = 'plugin' === $deployment->package_type
					? $this->executor->install_plugin( $artifact, $deployment->slug, $deployment->subdirectory )
					: $this->executor->install_theme( $artifact, $deployment->slug, $deployment->subdirectory );
			} else {
				$result = 'plugin' === $deployment->package_type
					? $this->executor->update_plugin( $artifact, $deployment->slug, $deployment->subdirectory, $baseline_identifier )
					: $this->executor->update_theme( $artifact, $deployment->slug, $deployment->subdirectory, $baseline_identifier );
			}
		} catch ( Throwable $failure ) {
			$this->log_boundary_exception( 'branch update file-swap threw', $failure, 'branch_update_execute', 'swap_threw' );
			throw $failure;
		}

		if ( $result->is_successful() ) {
			$this->log_boundary( 'branch update file-swap completed', 'branch_update_execute', 'swap_succeeded' );
			return $result;
		}

		$extra  = array( 'branch_reason' => FailureReason::for_core( $result->get_failure() )->value );
		$detail = BoosterLogger::screened_branch_detail( $result->get_detail() );
		if ( null !== $detail ) {
			$extra['branch_detail'] = $detail;
		}
		$this->log_boundary( 'branch update file-swap failed', 'branch_update_execute', 'swap_failed', $extra );

		return $result;
	}

	/**
	 * Run under Core's updater lock, translating storage errors to `AdmittedBranchRunner`'s closed `LOCK_STORAGE`
	 * failure and deferring release until `shutdown` when WordPress leaves a temp-backup restore pending.
	 */
	public function run( callable $operation ): mixed {
		try {
			// The owner record names this attempt, so only its own Activity page offers to release a lock it left (#1333).
			$token = $this->updater_lock->acquire( WordPressUpdaterLock::attempt_operation( $this->attempt->get_id() ) );
		} catch ( DeploymentStorageFailure $failure ) {
			$this->log_boundary_exception(
				'branch update lock acquisition failed',
				$failure,
				'branch_update_lock_acquire',
				DeploymentOutcome::CODE_LOCK_UNAVAILABLE,
				array( 'branch_reason' => FailureReason::LOCK_STORAGE->value )
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed failure text and chained exceptions preserve durable failure mapping; they are not output.
			throw new BranchDeploymentLockStorageFailure( 'The WordPress updater lock storage is uncertain.', 0, $failure );
		} catch ( Throwable $failure ) {
			$this->log_boundary_exception(
				'branch update lock acquisition refused',
				$failure,
				'branch_update_lock_acquire',
				DeploymentOutcome::CODE_LOCK_UNAVAILABLE,
				array( 'branch_reason' => FailureReason::LOCK_HELD->value )
			);
			throw $failure;
		}
		$this->log_boundary( 'branch update lock acquired', 'branch_update_lock_acquire', 'lock_acquired' );

		$pending_temp_backup_restore = false;
		$observe_install_result      = null;
		if ( function_exists( 'add_filter' ) && function_exists( 'remove_filter' ) ) {
			$upgrader_log_context   = $this->boundary_log_context( 'branch_update_upgrader' );
			$observe_install_result = static function ( mixed $result, mixed $hook_extra = array() ) use ( &$pending_temp_backup_restore, $upgrader_log_context ): mixed {
				if ( $result instanceof \WP_Error ) {
					$has_temp_backup = is_array( $hook_extra ) && ! empty( $hook_extra['temp_backup'] );
					if ( $has_temp_backup ) {
						$pending_temp_backup_restore = true;
					}
					$error_context = array(
						'outcome_code' => $has_temp_backup ? 'upgrader_failed_restore_pending' : 'upgrader_failed',
					);
					$error_code    = self::screened_wp_error_code( $result );
					if ( null !== $error_code ) {
						$error_context['source_code'] = $error_code;
					}
					BoosterLogger::log( 'branch update upgrader returned error', $error_context + $upgrader_log_context );
				}

				return $result;
			};
			\add_filter( 'upgrader_install_package_result', $observe_install_result, PHP_INT_MAX, 2 );
		}

		$this->mutation_lock_token = $token;
		try {
			$outcome = $operation();
			// Connect adopts the replaced package before the lock is released; files without a record are never called connected.
			if ( null !== $this->connect_identifier() && DeploymentOutcome::CODE_DEPLOYED === $outcome && ! $this->adopt_connected() ) {
				return DeploymentOutcome::CODE_PERSISTENCE_UNCERTAIN;
			}
			return $outcome;
		} finally {
			$this->mutation_lock_token = null;
			if ( null !== $observe_install_result ) {
				\remove_filter( 'upgrader_install_package_result', $observe_install_result, PHP_INT_MAX );
			}
			if ( $pending_temp_backup_restore
				&& function_exists( 'add_action' )
				&& ( ! function_exists( 'doing_action' ) || ! \doing_action( 'shutdown' ) ) ) {
				$this->defer_lock_release_until_shutdown( $token );
			} else {
				try {
					$released = $this->updater_lock->release( $token );
				} catch ( DeploymentStorageFailure $failure ) {
					$this->log_boundary_exception(
						'branch update lock release failed',
						$failure,
						'branch_update_lock_release',
						'lock_release_failed',
						array( 'branch_reason' => FailureReason::LOCK_STORAGE->value )
					);
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed failure text and chained exceptions preserve durable failure mapping; they are not output.
					throw new BranchDeploymentLockStorageFailure( 'The WordPress updater lock storage is uncertain.', 0, $failure );
				}
				if ( ! $released ) {
					$this->log_boundary(
						'branch update lock release failed',
						'branch_update_lock_release',
						'lock_release_failed',
						array( 'branch_reason' => FailureReason::LOCK_RELEASE->value )
					);
					throw new BranchDeploymentLockReleaseFailure( 'The WordPress updater lock could not be released.' );
				}
				$this->log_boundary(
					'branch update lock released',
					'branch_update_lock_release',
					$pending_temp_backup_restore ? 'lock_released_in_shutdown' : 'lock_released'
				);
			}
		}
	}

	private function defer_lock_release_until_shutdown( #[\SensitiveParameter] string $token ): void {
		$lock        = $this->updater_lock;
		$log_context = $this->boundary_log_context( 'branch_update_lock_release' );
		BoosterLogger::log(
			'branch update lock release deferred for backup restore',
			array( 'outcome_code' => 'shutdown_restore_deferred' ) + $log_context
		);
		$released = false;
		$release  = static function () use ( $lock, $token, $log_context, &$released ): void {
			if ( $released ) {
				return;
			}
			$released = true;
			try {
				if ( ! $lock->release( $token ) ) {
					throw new RuntimeException( 'The WordPress updater lock could not be released.' );
				}
				BoosterLogger::log(
					'branch update deferred lock released',
					array( 'outcome_code' => 'lock_released' ) + $log_context
				);
			} catch ( Throwable $failure ) {
				BoosterLogger::log_exception(
					'branch update deferred lock release failed',
					$failure,
					array(
						'outcome_code'  => 'lock_release_failed',
						'branch_reason' => FailureReason::LOCK_RELEASE->value,
					) + $log_context
				);
			}
		};
		// Mirror ManagedReleaseTargetRegistrar: release after restore_temp_backup (10) and delete_temp_backup (100),
		// and before PHP_INT_MAX listeners so a listener exception cannot skip lock release.
		\add_action( 'shutdown', $release, PHP_INT_MAX - 1, 0 );
	}

	private function adopt_connected(): bool {
		$extra = array( 'branch_reason' => FailureReason::ADOPT_FAILED->value );
		try {
			$adopted = $this->adopt( $this->declaration() );
			if ( ! $adopted ) {
				$this->log_boundary( 'connected package adoption refused', 'connect_adopt', DeploymentOutcome::CODE_PERSISTENCE_UNCERTAIN, $extra );
			}

			return $adopted;
		} catch ( Throwable $failure ) {
			$this->log_boundary_exception( 'connected package adoption failed', $failure, 'connect_adopt', DeploymentOutcome::CODE_PERSISTENCE_UNCERTAIN, $extra );
			return false;
		}
	}

	/** @param array<string, int|string|null> $extra */
	private function log_boundary( string $message, string $step, string $outcome_code, array $extra = array() ): void {
		BoosterLogger::log(
			$message,
			$this->boundary_log_context( $step, array( 'outcome_code' => $outcome_code ) + $extra )
		);
	}

	/** @param array<string, int|string|null> $extra */
	private function log_boundary_exception( string $message, Throwable $failure, string $step, string $outcome_code, array $extra = array() ): void {
		BoosterLogger::log_exception(
			$message,
			$failure,
			$this->boundary_log_context( $step, array( 'outcome_code' => $outcome_code ) + $extra )
		);
	}

	/**
	 * @param array<string, int|string|null> $extra
	 * @return array<string, int|string|null>
	 */
	private function boundary_log_context( string $step, array $extra = array() ): array {
		return $extra + $this->attempt->log_context() + array(
			'correlation_id' => $this->attempt->get_correlation_id(),
			'step'           => $step,
		);
	}

	private static function screened_wp_error_code( \WP_Error $error ): ?string {
		$code = $error->get_error_code();

		return is_string( $code ) ? ProviderFailure::normalize_source_code( $code ) : null;
	}

	/**
	 * The Connect target, read fresh: the exact installed package, still unmanaged, outside Booster's
	 * folder, still ready for the request, and clear of another package's repository.
	 *
	 * @return array{identifier:string,version:string,active:bool}
	 */
	private function connect_target( string $type, string $identifier ): array {
		$request = $this->attempt->get_request();
		$data    = $this->attempt->safe_data();
		$blocker = PackageMutationGuard::pre_install_blocker( $type, $request->package_slug, PackageSource::BRANCH, $identifier );
		if ( null !== $blocker ) {
			$this->stage( 'source_paused' === $blocker ? DeploymentOutcome::CODE_SOURCE_PAUSED : DeploymentOutcome::CODE_DEPLOYMENT_SELF_UPDATE_BLOCKED );
		}
		$repository = 'plugin' === $type ? $this->plugins : $this->themes;
		if ( ! $repository->is_installed( $identifier ) || $repository->has_management_record( $identifier ) ) {
			$this->stage( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED );
		}
		$package = $this->installed_package_from_identifier( $type, $identifier );
		$ready   = $this->connect_ready;
		if ( ! hash_equals( $identifier, (string) $package->get_identifier() ) || null === $ready || true !== $ready( $package ) ) {
			$this->stage( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED );
		}
		$this->source_guard->assert_allowed( (string) $data['provider'], (string) $data['provider_repository_id'], 'plugin' === $type ? 1 : 2, $identifier, PackageSource::BRANCH );

		return array( 'identifier' => $identifier ) + $this->package_runtime_state( $package );
	}

	private function assert_declaration( BranchDeploymentDeclaration $deployment ): void {
		$expected = $this->declaration();
		if ( (array) $expected !== (array) $deployment ) {
			throw new RuntimeException( 'The admitted deployment declaration changed.' );
		}
	}

	private static function destination_root( BranchDeploymentDeclaration $deployment ): string {
		if ( 'plugin' === $deployment->package_type ) {
			if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
				BranchArchiveTransfer::stage_outcome( DeploymentOutcome::CODE_DEPLOYMENT_DIRECTORY_UNWRITABLE );
			}
			return WP_PLUGIN_DIR;
		}
		// A theme in a secondary registered directory lives under its own root.
		return (string) get_theme_root( $deployment->installed_identifier ?? $deployment->slug );
	}

	private static function canonical_writable_directory( string $path ): ?string {
		$canonical = realpath( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Admission requires a real canonical directory writable by the local PHP process before WordPress installation.
		return false !== $canonical && is_dir( $canonical ) && is_writable( $canonical ) ? $canonical : null;
	}

	private function existing_management_matches_install_target(): bool {
		try {
			$data     = $this->attempt->safe_data();
			$request  = $this->attempt->get_request();
			$existing = $this->managed_in_folder( (string) $data['package_type'], $request->package_slug );
			if ( null === $existing ) {
				return false;
			}
			$identifier = (string) $existing->get_identifier();
			return '' !== $identifier
				&& $existing->get_provider_code() === $data['provider']
				&& hash_equals( (string) $existing->get_provider_repository_id(), (string) $data['provider_repository_id'] )
				&& hash_equals( (string) $existing->get_repository(), $request->repository )
				&& hash_equals( (string) $existing->get_subdirectory(), (string) $request->subdirectory )
				&& PackageDirectory::names_collide( (string) $existing->get_slug(), $request->package_slug );
		} catch ( Throwable ) {
			return false;
		}
	}

	private function managed_in_folder( string $type, string $slug ): ?Package {
		try {
			$installed  = $this->installed_package( $type, $slug );
			$identifier = (string) $installed->get_identifier();
			if ( '' !== $identifier ) {
				$existing = $this->package_from_identifier( $type, $identifier );
				if ( hash_equals( $identifier, (string) $existing->get_identifier() ) ) {
					return $existing;
				}
			}
		} catch ( Throwable ) {
			$installed = null; // Exact-spelling lookup misses a mixed-case managed folder (or a shared folder whose managed file is not first).
		}

		$managed = 'plugin' === $type ? $this->plugins->all_deployment_plugins() : $this->themes->all_deployment_themes();
		$matches = array();
		foreach ( $managed as $package ) {
			$identifier = (string) $package->get_identifier();
			if ( '' === $identifier ) {
				continue;
			}
			$folder = 'plugin' === $type ? explode( '/', $identifier )[0] : $identifier;
			if ( PackageDirectory::names_collide( $folder, $slug ) ) {
				$matches[] = $package;
			}
		}

		return 1 === count( $matches ) ? $matches[0] : null;
	}

	private function existing_management_matches_installed_target( Package $installed ): bool {
		$identifier = (string) $installed->get_identifier();
		if ( '' === $identifier ) {
			return false;
		}
		try {
			$data     = $this->attempt->safe_data();
			$request  = $this->attempt->get_request();
			$existing = $this->package_from_identifier( (string) $data['package_type'], $identifier );
			return hash_equals( $identifier, (string) $existing->get_identifier() )
				&& PackageSource::BRANCH === $existing->get_source()
				&& $existing->get_provider_code() === $data['provider']
				&& hash_equals( (string) $existing->get_provider_repository_id(), (string) $data['provider_repository_id'] )
				&& hash_equals( (string) $existing->get_repository(), $request->repository )
				&& hash_equals( (string) $existing->get_branch(), $request->configured_branch )
				&& hash_equals( $existing->get_credential_id(), (string) $request->credential_id )
				&& hash_equals( (string) $existing->get_subdirectory(), (string) $request->subdirectory )
				&& (bool) $existing->get_private() === $request->is_private
				&& hash_equals( (string) $existing->get_slug(), $request->package_slug )
				&& $existing->get_deployment_policy() === $request->deployment_policy;
		} catch ( Throwable ) {
			return false;
		}
	}

	/** @param array<string, bool|int|string|null> $data */
	private function assert_package_snapshot( Package $package, array $data, DeploymentRequest $request ): void {
		if ( ! PackageSnapshotMatcher::matches_attempt( $package, $data, $request ) ) {
			$this->stage( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED );
		}
	}

	/** @return array{version:string,active:bool} */
	private function package_runtime_state( Package $package ): array {
		return array(
			'version' => $package->get_version(),
			'active'  => PackageMutationGuard::is_package_active( $package instanceof \RAN\Plugin ? 'plugin' : 'theme', (string) $package->get_identifier() ),
		);
	}

	/** @return \RAN\Plugin|\RAN\Theme */
	private function installed_package( string $type, string $slug ): Package {
		return 'plugin' === $type ? $this->plugins->from_slug( $slug ) : $this->themes->from_slug( $slug );
	}

	/** @return \RAN\Plugin|\RAN\Theme */
	private function installed_package_from_identifier( string $type, string $identifier ): Package {
		return 'plugin' === $type ? $this->plugins->installed_plugin_from_file( $identifier ) : $this->themes->installed_theme_from_stylesheet( $identifier );
	}

	private function package_from_identifier( string $type, string $identifier ): Package {
		return 'plugin' === $type ? $this->plugins->booster_plugin_from_file( $identifier ) : $this->themes->booster_theme_from_stylesheet( $identifier );
	}

	private function stage_package_storage_failure( PackageStorageFailure $failure ): never {
		$this->stage(
			'ran_booster_repository_source_conflict' === $failure->get_diagnostic_id()
				? DeploymentOutcome::CODE_REPOSITORY_SOURCE_CONFLICT
				: DeploymentOutcome::CODE_REPOSITORY_SOURCE_UNAVAILABLE
		);
	}

	private function stage( string $code ): never {
		$this->provider_observation = null;
		$this->displaced_outcome    = null;
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed failure text and chained exceptions preserve durable failure mapping; they are not output.
		throw new AdmittedBranchStageFailure( $code );
	}

	private function stage_provider_failure( Throwable $failure ): never {
		$this->provider_observation = DeploymentOutcome::from_provider_failure( $failure );
		$this->displaced_outcome    = null;
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Only the closed outcome is transported to the runner.
		throw new AdmittedBranchStageFailure( $this->provider_observation->get_code() );
	}
}
