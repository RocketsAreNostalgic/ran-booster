<?php
/**
 * WordPress host adapter for admitted Branch deployments.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

// Internal exception values are control-flow/diagnostic transport, not rendered output.
// Trust-boundary URL parsing and local writability probes intentionally use PHP primitives.

namespace RAN\Deployment;

use RAN\ManagedRepository;
use RAN\Logging\BoosterLogger;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\AuthenticatedPreparedArchive;
use RAN\RepositoryProvider\PreparedArchive as ProviderPreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\StaleDeployment;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\UpdaterSupport\V1\TemporaryArchiveException;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Archive\ArchiveOffer;
use RAN\WPBranchUpdater\V1\Archive\ArchiveValidator;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\AdmittedArchiveSource;
use RAN\WPBranchUpdater\V1\Contract\AdmittedAttemptReasonJournal;
use RAN\WPBranchUpdater\V1\Contract\AdmittedBranchArtifact;
use RAN\WPBranchUpdater\V1\Contract\AdmittedPackageExecutor;
use RAN\WPBranchUpdater\V1\Contract\AdmittedTargetFacts;
use RAN\WPBranchUpdater\V1\Contract\MutationLock;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchDurabilityFailure;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedFailureReason;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchStageFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentDeclaration;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentLockReleaseFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentLockStorageFailure;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\Runtime\ReasonedFailure;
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
	private const VALIDATOR_OUTCOMES = array(
		ArchiveValidator::CODE_ZIP_UNAVAILABLE           => DeploymentOutcome::CODE_DEPLOYMENT_ZIP_EXTENSION_MISSING,
		ArchiveValidator::CODE_ZIP_INVALID               => DeploymentOutcome::CODE_ARCHIVE_ZIP_INVALID,
		ArchiveValidator::CODE_ENTRY_LIMIT               => DeploymentOutcome::CODE_ARCHIVE_ENTRY_LIMIT,
		ArchiveValidator::CODE_ENTRY_INVALID             => DeploymentOutcome::CODE_ARCHIVE_ENTRY_INVALID,
		ArchiveValidator::CODE_PATH_UNSAFE               => DeploymentOutcome::CODE_ARCHIVE_PATH_UNSAFE,
		ArchiveValidator::CODE_PATH_COLLISION            => DeploymentOutcome::CODE_ARCHIVE_PATH_COLLISION,
		ArchiveValidator::CODE_LAYOUT_INVALID            => DeploymentOutcome::CODE_ARCHIVE_LAYOUT_INVALID,
		ArchiveValidator::CODE_ENTRY_UNSUPPORTED         => DeploymentOutcome::CODE_ARCHIVE_ENTRY_UNSUPPORTED,
		ArchiveValidator::CODE_ENTRY_ENCRYPTED           => DeploymentOutcome::CODE_ARCHIVE_ENCRYPTED,
		ArchiveValidator::CODE_COMPRESSED_TOO_LARGE      => DeploymentOutcome::CODE_ARCHIVE_COMPRESSED_TOO_LARGE,
		ArchiveValidator::CODE_SUBDIRECTORY_MISSING      => DeploymentOutcome::CODE_PACKAGE_SUBDIRECTORY_MISSING,
		ArchiveValidator::CODE_PACKAGE_IDENTITY          => DeploymentOutcome::CODE_PACKAGE_IDENTITY_MISMATCH,
		ArchiveValidator::CODE_HEADER_UNREADABLE         => DeploymentOutcome::CODE_PACKAGE_HEADER_UNREADABLE,
		ArchiveValidator::CODE_VERSION_INVALID           => DeploymentOutcome::CODE_PACKAGE_VERSION_INVALID,
		ArchiveValidator::CODE_COMPATIBILITY_INVALID     => DeploymentOutcome::CODE_PACKAGE_COMPATIBILITY_INVALID,
		ArchiveValidator::CODE_REQUIRES_NEWER_PHP        => DeploymentOutcome::CODE_PACKAGE_REQUIRES_NEWER_PHP,
		ArchiveValidator::CODE_REQUIRES_NEWER_WP         => DeploymentOutcome::CODE_PACKAGE_REQUIRES_NEWER_WORDPRESS,
		ArchiveValidator::CODE_EXPANDED_TOO_LARGE        => DeploymentOutcome::CODE_ARCHIVE_EXPANDED_TOO_LARGE,
		ArchiveValidator::CODE_PLUGIN_MISSING            => DeploymentOutcome::CODE_PACKAGE_PLUGIN_MISSING,
		ArchiveValidator::CODE_THEME_MISSING             => DeploymentOutcome::CODE_PACKAGE_THEME_MISSING,
		ArchiveValidator::CODE_MULTIPLE_PLUGINS          => DeploymentOutcome::CODE_PACKAGE_MULTIPLE_PLUGINS,
		ArchiveValidator::CODE_HEADER_MISSING            => DeploymentOutcome::CODE_PACKAGE_HEADER_MISSING,
		ArchiveValidator::CODE_VERSION_MISSING           => DeploymentOutcome::CODE_PACKAGE_VERSION_MISSING,
		ArchiveValidator::CODE_MULTIPLE_ROOTS            => DeploymentOutcome::CODE_ARCHIVE_LAYOUT_INVALID,
		ArchiveValidator::CODE_PACKAGE_DIRECTORY_MISSING => DeploymentOutcome::CODE_ARCHIVE_LAYOUT_INVALID,
		ArchiveValidator::CODE_THEME_IDENTITY_MISMATCH   => DeploymentOutcome::CODE_PACKAGE_IDENTITY_MISMATCH,
		ArchiveValidator::CODE_FILE_PARENT_COLLISION     => DeploymentOutcome::CODE_ARCHIVE_PATH_COLLISION,
		ArchiveValidator::CODE_PACKAGE_TYPE_MISMATCH     => DeploymentOutcome::CODE_PACKAGE_TYPE_MISMATCH,
	);


	private const DOWNLOAD_TIMEOUT  = 120;
	private const DOWNLOAD_ATTEMPTS = 2;
	private const RETRY_AFTER_CAP   = 5;

	/** Core follows one archive redirect and keeps no provider host list, so a longer chain is refused. */
	private const ARCHIVE_REDIRECT_LIMIT = 1;

	/** Fixed PreparedArchive cleanup failure messages until wp-branch-updater emits typed cleanup exceptions. */
	private const PREPARED_ARCHIVE_CLEANUP_MESSAGES = array(
		'Rejected archive could not be cleaned safely.',
		'Rejected archive replacement could not be cleaned safely.',
		'Cannot safely remove archive.',
	);

	/** Fixed PreparedArchive staging-directory and temp-file creation failure messages. */
	private const PREPARED_ARCHIVE_TEMP_FILE_MESSAGES = array(
		'Archive directory is unsafe.',
		'Cannot create private archive directory.',
		'Archive directory ownership is invalid.',
		'Archive directory is not private.',
		'Archive directory is not writable.',
		'Cannot create private archive file.',
		'Private archive identity is invalid.',
	);

	private ?ProviderPreparedArchive $provider_archive = null;
	private ?string $mutation_lock_token               = null;
	private bool $lock_release_deferred                = false;
	private ?DeploymentOutcome $provider_observation   = null;
	private ?string $displaced_outcome                 = null;
	/** @var array{identifier:string,version:string,active:bool}|null The in-lock baseline and the verified installed state. */
	private ?array $baseline_state = null;
	/** @var array{identifier:string,version:string,active:bool}|null */
	private ?array $installed_state = null;

	/**
	 * @param (\Closure(Package): bool)|null $connect_ready
	 * @param (\Closure(): void)|null        $on_deferred_lock_released
	 */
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
		private readonly ?\Closure $connect_ready = null,
		private readonly ?\Closure $on_deferred_lock_released = null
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

		$data                   = $this->attempt->safe_data();
		$request                = $this->attempt->get_request();
		$maximum_artifact_bytes = $request->maximum_artifact_bytes;
		$provider               = ProviderCode::parse( (string) $data['provider'] );
		$reference              = new RepositoryReference(
			$request->repository,
			(string) $data['provider_repository_id'],
			$request->is_private,
			$request->credential_id
		);
		$archive_request        = new ArchiveRequest(
			$reference,
			(string) $data['requested_ref'],
			'webhook' === $data['source'] ? $request->configured_branch : null,
			selected_commit: $request->selected_commit
		);

		$this->displaced_outcome = null;
		$prepared                = self::prepare_validated_archive(
			$this->providers,
			$provider,
			$archive_request,
			$deployment,
			$maximum_artifact_bytes,
			$this->attempt->log_context(),
			function ( Throwable $failure ): never {
				$this->stage_provider_failure( $failure );
			},
			true,
			function ( ProviderPreparedArchive $provider_archive ): void {
				$this->provider_archive = $provider_archive;
			},
			function ( string $displaced ): void {
				$this->displaced_outcome = $displaced;
			}
		);

		$this->provider_archive = $prepared['provider_archive'];

		return $prepared['artifact'];
	}

	/**
	 * Download and validate one branch archive through PreparedArchive::download_and_validate().
	 *
	 * @internal Shared by branch deployments and Return-to-Branch preview/execution.
	 * @param array<string, mixed> $log_context
	 * @param (callable(Throwable): never)|null $on_provider_failure
	 * @param (callable(ProviderPreparedArchive): void)|null $on_provider_archive
	 * @param (callable(string): void)|null $on_cleanup_displacement
	 * @return array{artifact: PreparedArchive, provider_archive: ProviderPreparedArchive}
	 */
	public static function prepare_validated_archive(
		ProviderRegistry $providers,
		ProviderCode $provider,
		ArchiveRequest $archive_request,
		BranchDeploymentDeclaration $deployment,
		int $maximum_artifact_bytes,
		array $log_context = array(),
		?callable $on_provider_failure = null,
		bool $check_destination_readiness = true,
		?callable $on_provider_archive = null,
		?callable $on_cleanup_displacement = null
	): array {
		$fail_provider = static function ( Throwable $failure ) use ( $on_provider_failure ): never {
			if ( null !== $on_provider_failure ) {
				$on_provider_failure( $failure );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Only the closed outcome code is transported.
			throw new AdmittedBranchStageFailure( DeploymentOutcome::from_provider_failure( $failure )->get_code() );
		};

		try {
			$provider_archive = $providers->get( $provider )->prepare_archive( $archive_request );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_provider_failure( 'branch provider archive request failed', $failure, $log_context + array( 'step' => 'prepare_archive' ) );
			$fail_provider( $failure );
		}

		if ( null !== $on_provider_archive ) {
			$on_provider_archive( $provider_archive );
		}

		$record_displacement      = static function ( ?string $displaced ) use ( $on_cleanup_displacement ): void {
			if ( null !== $on_cleanup_displacement && null !== $displaced && DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED !== $displaced && DeploymentOutcome::is_valid_code( $displaced ) ) {
				$on_cleanup_displacement( $displaced );
			}
		};
		$provider_archive_cleaned = false;
		$cleanup_provider_archive = static function ( ?string $displaced = null ) use ( $provider_archive, &$provider_archive_cleaned, $record_displacement ): void {
			if ( $provider_archive_cleaned ) {
				return;
			}
			$provider_archive_cleaned = true;
			try {
				$provider_archive->cleanup();
			} catch ( Throwable ) {
				$record_displacement( $displaced );
				self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED );
			}
		};

		try {
			$resolved_ref = $provider_archive->get_resolved_ref();
			if ( '' === $resolved_ref || trim( $resolved_ref ) !== $resolved_ref || strlen( $resolved_ref ) > 191 || preg_match( '/[[:cntrl:]]/', $resolved_ref ) === 1 ) {
				self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_REVISION_INVALID );
			}
			if ( ( null !== $deployment->expected_head && ! hash_equals( $deployment->expected_head, $resolved_ref ) ) || ( null !== $archive_request->selected_commit && ! hash_equals( $archive_request->selected_commit, $resolved_ref ) ) ) {
				self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_REVISION_INVALID );
			}
		} catch ( AdmittedBranchStageFailure $failure ) {
			$cleanup_provider_archive( $failure->outcome_code );
			throw $failure;
		} catch ( Throwable $failure ) {
			$cleanup_provider_archive( DeploymentOutcome::from_provider_failure( $failure )->get_code() );
			$fail_provider( $failure );
		}

		try {
			self::assert_local_readiness( $deployment, $maximum_artifact_bytes, $check_destination_readiness );
		} catch ( Throwable $failure ) {
			$cleanup_provider_archive( $failure instanceof AdmittedBranchStageFailure ? $failure->outcome_code : null );
			throw $failure;
		}

		$offer = new ArchiveOffer(
			$provider->value,
			$deployment->repository_id,
			$resolved_ref,
			static function ( string $destination, int $provider_maximum_artifact_bytes ) use ( $provider_archive, $archive_request, $maximum_artifact_bytes, $resolved_ref, $log_context, $cleanup_provider_archive, $fail_provider ): void {
				if ( $provider_maximum_artifact_bytes !== $maximum_artifact_bytes ) {
					self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_LIMIT_INVALID );
				}
				self::download_provider_archive( $provider_archive, $archive_request->repository, $destination, $maximum_artifact_bytes, $resolved_ref, $log_context, $cleanup_provider_archive, $fail_provider );
			},
			static function () use ( $provider_archive, $log_context, $fail_provider ): void {
				self::verify_provider_head_static( $provider_archive, $log_context, $fail_provider );
			}
		);

		$artifact = null;
		try {
			$artifact = PreparedArchive::download_and_validate(
				$offer,
				$deployment,
				self::archive_directory(),
				$maximum_artifact_bytes
			);
			if ( $check_destination_readiness ) {
				self::assert_artifact_capacity( $artifact, $deployment );
			}
			return array(
				'artifact'         => $artifact,
				'provider_archive' => $provider_archive,
			);
		} catch ( AdmittedBranchStageFailure $failure ) {
			$cleanup_provider_archive( $failure->outcome_code );
			if ( $artifact instanceof PreparedArchive ) {
				self::cleanup_artifact_after_host_failure( $artifact, $failure->outcome_code, $record_displacement );
			}
			throw $failure;
		} catch ( Throwable $failure ) {
			$outcome   = self::archive_failure_outcome( $failure );
			$previous  = $failure->getPrevious();
			$displaced = DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED === $outcome && null !== $previous
				? ( $previous instanceof AdmittedBranchStageFailure ? $previous->outcome_code : self::archive_failure_outcome( $previous ) )
				: $outcome;
			$cleanup_provider_archive( $displaced );
			if ( $artifact instanceof PreparedArchive ) {
				self::cleanup_artifact_after_host_failure( $artifact, $displaced, $record_displacement );
			}
			for ( $cause = $failure; null !== $cause; $cause = $cause->getPrevious() ) {
				BoosterLogger::log_exception( 'branch archive preparation failed', $cause, $log_context + array( 'step' => 'prepare_archive' ) );
			}
			if ( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED === $outcome ) {
				$record_displacement( $displaced );
			}
			$reason = DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED === $outcome ? null : ReasonedFailure::find( $failure )?->reason;
			self::stage_outcome( $outcome, $reason );
		}
	}

	/** Map typed archive/validator exceptions and PreparedArchive's closed staging/cleanup failures to reserved outcomes. */
	private static function archive_failure_outcome( Throwable $failure ): string {
		if ( $failure instanceof TemporaryArchiveException ) {
			return match ( $failure->reason() ) {
				'allocation_failed'     => DeploymentOutcome::CODE_ARCHIVE_TEMPORARY_FILE_FAILED,
				'cleanup_failed'        => DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED,
				'archive_size_exceeded' => DeploymentOutcome::CODE_ARCHIVE_COMPRESSED_TOO_LARGE,
				default                 => DeploymentOutcome::CODE_ARCHIVE_INTEGRITY_FAILED,
			};
		}
		if ( $failure instanceof ReasonedFailure ) {
			if ( FailureReason::CLEANUP_ALSO_FAILED->value === $failure->reason ) {
				return DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED;
			}
			if ( FailureReason::ARCHIVE_PREPARE_FAILED->value === $failure->reason ) {
				return DeploymentOutcome::CODE_ARCHIVE_TEMPORARY_FILE_FAILED;
			}
			return self::VALIDATOR_OUTCOMES[ $failure->getCode() ] ?? DeploymentOutcome::CODE_ARCHIVE_INTEGRITY_FAILED;
		}
		if ( ! $failure instanceof RuntimeException ) {
			return DeploymentOutcome::CODE_ARCHIVE_INTEGRITY_FAILED;
		}
		if ( isset( self::VALIDATOR_OUTCOMES[ $failure->getCode() ] ) ) {
			return self::VALIDATOR_OUTCOMES[ $failure->getCode() ];
		}
		$message = $failure->getMessage();
		if ( in_array( $message, self::PREPARED_ARCHIVE_CLEANUP_MESSAGES, true ) ) {
			return DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED;
		}
		if ( in_array( $message, self::PREPARED_ARCHIVE_TEMP_FILE_MESSAGES, true ) ) {
			return DeploymentOutcome::CODE_ARCHIVE_TEMPORARY_FILE_FAILED;
		}
		return DeploymentOutcome::CODE_ARCHIVE_INTEGRITY_FAILED;
	}

	public function verify_current_head(): void {
		if ( null === $this->provider_archive ) {
			$this->stage( DeploymentOutcome::CODE_PROVIDER_FAILED );
		}
		$this->verify_provider_head( $this->provider_archive );
	}

	public function assert_mutation_allowed(): void {
		PackageMutationGuard::assert_filesystem_mutation_allowed();
	}

	public function target_directory( BranchDeploymentDeclaration $deployment ): string {
		$this->assert_declaration( $deployment );
		$root = 'plugin' === $deployment->package_type ? WP_PLUGIN_DIR : get_theme_root( $deployment->installed_identifier ?? $deployment->slug );
		return rtrim( $root, '/\\' ) . '/' . $deployment->slug;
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
		$package = match ( true ) {
			null === $known => $this->installed_package( $deployment->package_type, $deployment->slug ),
			'plugin' === $deployment->package_type => $this->plugins->installed_plugin_from_file( $known ),
			default => $this->themes->installed_theme_from_stylesheet( $known ),
		};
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
			$current = match ( true ) {
				null === $this->connect_identifier() => $this->package_from_identifier( $deployment->package_type, $baseline['identifier'] ),
				'plugin' === $deployment->package_type => $this->plugins->installed_plugin_from_file( $baseline['identifier'] ),
				default => $this->themes->installed_theme_from_stylesheet( $baseline['identifier'] ),
			};
			return array( 'identifier' => (string) $current->get_identifier() ) + $this->package_runtime_state( $current );
		} catch ( Throwable ) {
			return null;
		}
	}

	public function adopt( BranchDeploymentDeclaration $deployment ): bool {
		$this->assert_declaration( $deployment );
		$connect   = $this->connect_identifier();
		$installed = match ( true ) {
			null === $connect => $this->installed_package( $deployment->package_type, $deployment->slug ),
			'plugin' === $deployment->package_type => $this->plugins->installed_plugin_from_file( $connect ),
			default => $this->themes->installed_theme_from_stylesheet( $connect ),
		};
		$request = $this->attempt->get_request();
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
		if ( 'install' === $deployment->operation ) {
			return 'plugin' === $deployment->package_type
				? $this->executor->install_plugin( $artifact, $deployment->slug, $deployment->subdirectory )
				: $this->executor->install_theme( $artifact, $deployment->slug, $deployment->subdirectory );
		}
		if ( null === $baseline ) {
			throw new RuntimeException( 'The managed package baseline is unavailable.' );
		}
		return 'plugin' === $deployment->package_type
			? $this->executor->update_plugin( $artifact, $deployment->slug, $deployment->subdirectory, $baseline['identifier'] )
			: $this->executor->update_theme( $artifact, $deployment->slug, $deployment->subdirectory, $baseline['identifier'] );
	}

	/** Whether the most recent run() deferred updater lock release until `shutdown` finishes restoring a temporary backup. */
	public function lock_release_deferred(): bool {
		return $this->lock_release_deferred;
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
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed failure text and chained exceptions preserve durable failure mapping; they are not output.
			throw new BranchDeploymentLockStorageFailure( 'The WordPress updater lock storage is uncertain.', 0, $failure );
		}

		$this->lock_release_deferred = false;
		$pending_temp_backup_restore = false;
		$observe_install_result      = null;
		if ( function_exists( 'add_filter' ) && function_exists( 'remove_filter' ) ) {
			$observe_install_result = static function ( mixed $result, mixed $hook_extra = array() ) use ( &$pending_temp_backup_restore ): mixed {
				if ( $result instanceof \WP_Error && is_array( $hook_extra ) && ! empty( $hook_extra['temp_backup'] ) ) {
					$pending_temp_backup_restore = true;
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
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed failure text and chained exceptions preserve durable failure mapping; they are not output.
					throw new BranchDeploymentLockStorageFailure( 'The WordPress updater lock storage is uncertain.', 0, $failure );
				}
				if ( ! $released ) {
					throw new BranchDeploymentLockReleaseFailure( 'The WordPress updater lock could not be released.' );
				}
			}
		}
	}

	private function defer_lock_release_until_shutdown( #[\SensitiveParameter] string $token ): void {
		$lock        = $this->updater_lock;
		$log_context = $this->attempt->log_context() + array( 'step' => 'branch_update_lock_release' );
		$on_released = $this->on_deferred_lock_released;
		$released    = false;
		$release     = static function () use ( $lock, $token, $log_context, $on_released, &$released ): void {
			if ( $released ) {
				return;
			}
			$released = true;
			try {
				if ( ! $lock->release( $token ) ) {
					throw new RuntimeException( 'The WordPress updater lock could not be released.' );
				}
			} catch ( Throwable $failure ) {
				BoosterLogger::log_exception(
					'branch update deferred lock release failed',
					$failure,
					$log_context
				);
			} finally {
				if ( null !== $on_released ) {
					$on_released();
				}
			}
		};
		// Mirror ManagedReleaseTargetRegistrar: release after restore_temp_backup (10) and delete_temp_backup (100),
		// and before PHP_INT_MAX listeners so a listener exception cannot skip lock release.
		\add_action( 'shutdown', $release, PHP_INT_MAX - 1, 0 );
		$this->lock_release_deferred = true;
	}

	private function adopt_connected(): bool {
		try {
			return $this->adopt( $this->declaration() );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception( 'connected package adoption failed', $failure, $this->attempt->log_context() + array( 'step' => 'connect_adopt' ) );
			return false;
		}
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
		$package = 'plugin' === $type ? $this->plugins->installed_plugin_from_file( $identifier ) : $this->themes->installed_theme_from_stylesheet( $identifier );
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

	/** Return null if the effective authorization cannot be determined safely. */
	private static function archive_authorization( #[\SensitiveParameter] mixed $headers ): ?bool {
		$raw = is_string( $headers );
		if ( $raw ) {
			// WordPress accepts raw fields and unfolds continuation lines before transport.
			$lines   = str_replace( "\r\n", "\n", $headers );
			$headers = explode( "\n", str_replace( array( "\n ", "\n\t" ), ' ', $lines ) );
		}
		if ( ! is_array( $headers ) ) {
			return null;
		}
		$authenticated = false;
		foreach ( $headers as $name => $value ) {
			if ( $raw ) {
				if ( '' === $value ) {
					continue;
				}
				list( $name, $value ) = array_pad( explode( ':', $value, 2 ), 2, null );
			}
			if ( ! is_string( $name ) || 1 !== preg_match( "/\A[!#$%&'*+.^_`|~a-zA-Z0-9-]+\z/", $name ) || ! is_scalar( $value ) || false !== strpbrk( (string) $value, "\r\n" ) ) {
				return null;
			}
			if ( 0 === strcasecmp( $name, 'Authorization' ) ) {
				if ( $authenticated || ! is_string( $value ) || '' === trim( $value ) ) {
					return null;
				}
				$authenticated = true;
			}
		}
		return $authenticated;
	}

	/**
	 * @param array<string, mixed>       $log_context
	 * @param callable(?string): void    $cleanup_provider_archive
	 * @param callable(Throwable): never $fail_provider
	 */
	private static function download_provider_archive( ProviderPreparedArchive $archive, RepositoryReference $repository, string $destination, int $maximum_artifact_bytes, string $resolved_ref, array $log_context, callable $cleanup_provider_archive, callable $fail_provider ): void {
		$retry_outcome  = null;
		$failed_outcome = null;
		$initial_hop    = true;
		// A nested request from a WordPress HTTP filter runs one or more hooks deeper.
		$hook_depth     = count( $GLOBALS['wp_current_filter'] ?? array() ) + 1;
		$owns_call      = static fn (): bool => count( $GLOBALS['wp_current_filter'] ?? array() ) === $hook_depth;
		$call_token     = new \stdClass();
		$stream_matches = static fn ( #[\SensitiveParameter] array $args ): bool => ( $args['ran_booster_stream'] ?? null ) === $call_token
			&& true === ( $args['stream'] ?? null ) && ( $args['filename'] ?? null ) === $destination && 0 === ( $args['redirection'] ?? null )
			&& true === ( $args['reject_unsafe_urls'] ?? null ) && ( $args['limit_response_size'] ?? null ) === $maximum_artifact_bytes + 1;
		try {
			$authorize_retry = $archive instanceof AuthenticatedPreparedArchive ? $archive->reserve_download_retry( static fn ( #[\SensitiveParameter] array $args ): bool => $owns_call() && $stream_matches( $args ) ) : null;
			$url             = $archive->get_url();
			self::assert_safe_https_url( $url );
			$redirects = 0;
			for ( $attempt = 1; $attempt <= self::DOWNLOAD_ATTEMPTS; ++$attempt ) {
				while ( true ) {
					$authenticated = false;
					$guard         = static function ( mixed $preempt, #[\SensitiveParameter] array $arguments, string $request_url ) use ( $url, $owns_call, $stream_matches, &$authenticated, $retry_outcome, $initial_hop, $authorize_retry ): mixed {
						if ( ! $owns_call() ) {
							return $preempt;
						}
						if ( $request_url !== $url || ! $stream_matches( $arguments ) ) {
							self::stage_outcome( $retry_outcome ?? DeploymentOutcome::CODE_ARCHIVE_URL_INVALID );
						}
						$authenticated = self::archive_authorization( $arguments['headers'] ?? array() );
						if ( null === $authenticated || ( ! $initial_hop && $authenticated ) ) {
							self::stage_outcome( $retry_outcome ?? DeploymentOutcome::CODE_ARCHIVE_URL_INVALID );
						}
						if ( null !== $retry_outcome && null !== $authorize_retry && ! $authenticated ) {
							self::stage_outcome( $retry_outcome );
						}
						return $preempt;
					};
					try {
						if ( null !== $retry_outcome && null !== $authorize_retry ) {
							$authorize_retry( $url, $resolved_ref );
						}
						add_filter( 'pre_http_request', $guard, PHP_INT_MAX, 3 );
						$response = wp_safe_remote_get(
							$url,
							array(
								'ran_booster_stream'  => $call_token,
								'timeout'             => self::DOWNLOAD_TIMEOUT,
								'redirection'         => 0,
								'reject_unsafe_urls'  => true,
								'stream'              => true,
								'filename'            => $destination,
								'limit_response_size' => $maximum_artifact_bytes + 1,
							)
						);
					} catch ( AdmittedBranchStageFailure $failure ) {
						throw $failure;
					} catch ( Throwable $failure ) {
						if ( null === $retry_outcome ) {
							throw $failure;
						}
						self::stage_outcome( $retry_outcome );
					} finally {
						remove_filter( 'pre_http_request', $guard, PHP_INT_MAX );
						unset( $guard );
					}
					$status = (int) wp_remote_retrieve_response_code( $response );
					if ( ! in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ) {
						break;
					}
					// The redirect status itself then settles as the closed provider failure below.
					if ( self::ARCHIVE_REDIRECT_LIMIT <= $redirects ) {
						BoosterLogger::log(
							'branch archive redirect refused',
							$log_context + array(
								'step'        => 'prepare_archive',
								'event'       => 'archive_redirect_limit',
								'reason'      => 'redirect_blocked',
								'http_status' => (string) $status,
							)
						);
						break;
					}
					++$redirects;
					$location = wp_remote_retrieve_header( $response, 'location' );
					if ( ! is_string( $location ) ) {
						self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_URL_INVALID );
					}
					self::assert_safe_https_url( $location );
					$url             = $location;
					$initial_hop     = false;
					$authorize_retry = null;
					$retry_outcome   = null;
				}

				if ( is_wp_error( $response ) ) {
					BoosterLogger::log_wp_http_error(
						'branch archive download failed',
						$response,
						$log_context + array(
							'step'         => 'prepare_archive',
							'outcome_code' => DeploymentOutcome::CODE_ARCHIVE_DOWNLOAD_FAILED,
						)
					);
					self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_DOWNLOAD_FAILED );
				}
				$status             = (int) wp_remote_retrieve_response_code( $response );
				$retry_after_values = self::response_header_values( $response, 'retry-after' );
				$remaining_values   = self::response_header_values( $response, 'x-ratelimit-remaining' );
				// A rate limit on the archive request arrives as 403 with an exhausted quota or a Retry-After header.
				if ( 403 === $status && ( array() !== $retry_after_values || 0 === self::bounded_header_int( $remaining_values, 0, 0 ) ) ) {
					self::fail_archive_rate_limit( $status, $response, $retry_after_values, $log_context, $fail_provider );
				}
				$fail_http = static function ( int $http_status, ?string $outcome_override = null ) use ( $log_context ): never {
					$http_failure = new RuntimeException( '', $http_status );
					if ( ! in_array( $http_status, array( 301, 302, 303, 307, 308 ), true ) ) {
						BoosterLogger::log_provider_failure( 'branch archive download failed', $http_failure, $log_context + array( 'step' => 'prepare_archive' ) );
					}
					self::stage_outcome( $outcome_override ?? DeploymentOutcome::from_provider_failure( $http_failure )->get_code() );
				};
				if ( 429 === $status || in_array( $status, array( 502, 503, 504 ), true ) ) {
					$short_retry = self::bounded_header_int( $retry_after_values, self::RETRY_AFTER_CAP, 0 );
					// One retry, only after a numeric Retry-After no longer than the cap; any other answer is not waited for.
					if ( $attempt < self::DOWNLOAD_ATTEMPTS && null !== $short_retry ) {
						$retry_outcome = DeploymentOutcome::from_provider_failure( new RuntimeException( '', $status ) )->get_code();
						if ( $initial_hop && null === $authorize_retry && ( $authenticated || $repository->private || null !== $repository->credential_id ) ) {
							if ( 429 === $status ) {
								self::fail_archive_rate_limit( $status, $response, $retry_after_values, $log_context, $fail_provider );
							}
							$fail_http( $status, $retry_outcome );
						}
						sleep( $short_retry );
						continue;
					}
					if ( 429 === $status ) {
						self::fail_archive_rate_limit( $status, $response, $retry_after_values, $log_context, $fail_provider );
					}
					$fail_http( $status );
				}
				if ( $status < 200 || $status >= 300 ) {
					$fail_http( $status );
				}
				// The size limit truncates a longer response silently, so a file past the limit is over-size, not corrupt.
				clearstatcache( true, $destination );
				if ( filesize( $destination ) > $maximum_artifact_bytes ) {
					self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_COMPRESSED_TOO_LARGE );
				}
				return;
			}
		} catch ( Throwable $failure ) {
			if ( $failure instanceof AdmittedBranchStageFailure ) {
				$failed_outcome = $failure->outcome_code;
			}
			throw $failure;
		} finally {
			$cleanup_provider_archive( $failed_outcome );
		}
	}

	/**
	 * Attach bounded rate-limit delay/reset facts from an archive download response and fail through the provider path (#853).
	 *
	 * @param array<string, mixed>       $response
	 * @param list<string>               $retry_after_values
	 * @param array<string, mixed>       $log_context
	 * @param callable(Throwable): never $fail_provider
	 */
	private static function fail_archive_rate_limit( int $status, array $response, array $retry_after_values, array $log_context, callable $fail_provider ): never {
		$delay        = self::bounded_header_int( $retry_after_values, 86400, 1 );
		$header_reset = self::bounded_header_int( self::response_header_values( $response, 'x-ratelimit-reset' ), PHP_INT_MAX, 1 );
		$date_reset   = null === $delay ? self::header_http_date_timestamp( $retry_after_values ) : null;
		$now          = time();
		$reset_usable = static fn ( ?int $timestamp ): bool => null !== $timestamp && $timestamp > $now && $timestamp <= $now + 86400;
		if ( null === $header_reset ) {
			$reset_at = $date_reset;
		} elseif ( null === $date_reset ) {
			$reset_at = $header_reset;
		} elseif ( $reset_usable( $header_reset ) ) {
			$reset_at = $header_reset;
		} elseif ( $reset_usable( $date_reset ) ) {
			$reset_at = $date_reset;
		} else {
			$reset_at = max( $header_reset, $date_reset );
		}
		$failure = new ProviderRequestFailed( new ProviderFailure( 'rate_limited', http_status: $status, retry_after: $delay, reset_at: $reset_at ) );
		BoosterLogger::log_provider_failure( 'branch archive download rate limited', $failure, $log_context + array( 'step' => 'prepare_archive' ) );
		$fail_provider( $failure );
	}

	/**
	 * Read all trimmed non-empty raw header values, preferring Requests::getValues() so duplicate
	 * headers (including RFC 9110 HTTP-dates containing commas) are preserved without loss.
	 *
	 * @param array<string, mixed> $response
	 * @return list<string>
	 */
	private static function response_header_values( array $response, string $name ): array {
		$headers = $response['headers'] ?? null;
		$raw     = null;
		if ( is_object( $headers ) && is_callable( array( $headers, 'getValues' ) ) ) {
			$raw = $headers->getValues( $name );
		}
		if ( null === $raw ) {
			$raw = wp_remote_retrieve_header( $response, $name );
		}
		$items  = is_array( $raw ) ? $raw : array( $raw );
		$values = array();
		foreach ( $items as $item ) {
			if ( ! is_string( $item ) && ! is_int( $item ) ) {
				continue;
			}
			$trimmed = trim( (string) $item );
			if ( '' !== $trimmed ) {
				$values[] = $trimmed;
			}
		}

		return $values;
	}

	/**
	 * Parse a numeric header across raw or comma-joined duplicate values, normalizing leading zeros.
	 *
	 * @param list<string> $values
	 */
	private static function bounded_header_int( array $values, int $maximum, int $minimum = 1 ): ?int {
		$parsed = null;
		foreach ( $values as $value ) {
			foreach ( explode( ',', $value ) as $part ) {
				$token = trim( $part );
				if ( '' === $token || 1 !== preg_match( '/\A[0-9]+\z/', $token ) ) {
					return null;
				}
				$normalized = ltrim( $token, '0' );
				$normalized = '' === $normalized ? '0' : $normalized;
				$number     = filter_var(
					$normalized,
					FILTER_VALIDATE_INT,
					array(
						'options' => array(
							'min_range' => $minimum,
							'max_range' => $maximum,
						),
					)
				);
				if ( false === $number ) {
					return null;
				}
				$parsed = null === $parsed ? $number : max( $parsed, $number );
			}
		}

		return $parsed;
	}

	/**
	 * Parse RFC 9110 IMF-fixdate Retry-After values without splitting the weekday comma.
	 *
	 * @param list<string> $values
	 */
	private static function header_http_date_timestamp( array $values ): ?int {
		$parsed_timestamp = null;
		foreach ( $values as $value ) {
			$parts = preg_split( '/(?<=GMT),\s*/', $value );
			if ( ! is_array( $parts ) ) {
				return null;
			}
			foreach ( $parts as $part ) {
				$candidate = trim( $part );
				$parsed    = \DateTimeImmutable::createFromFormat( '!D, d M Y H:i:s \G\M\T', $candidate, new \DateTimeZone( 'GMT' ) );
				if ( ! $parsed instanceof \DateTimeImmutable || $parsed->format( 'D, d M Y H:i:s \G\M\T' ) !== $candidate || $parsed->getTimestamp() <= 0 ) {
					return null;
				}
				$timestamp        = $parsed->getTimestamp();
				$parsed_timestamp = null === $parsed_timestamp ? $timestamp : max( $parsed_timestamp, $timestamp );
			}
		}

		return $parsed_timestamp;
	}

	private function verify_provider_head( ProviderPreparedArchive $archive ): void {
		self::verify_provider_head_static(
			$archive,
			$this->attempt->log_context(),
			function ( Throwable $failure ): never {
				$this->stage_provider_failure( $failure );
			}
		);
	}

	/**
	 * @param array<string, mixed> $log_context
	 * @param callable(Throwable): never $fail_provider
	 */
	private static function verify_provider_head_static( ProviderPreparedArchive $archive, array $log_context, callable $fail_provider ): void {
		try {
			$archive->verify_current_head();
		} catch ( AdmittedBranchStageFailure $failure ) {
			throw $failure;
		} catch ( StaleDeployment ) {
			self::stage_outcome( DeploymentOutcome::CODE_STALE_EVENT );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_provider_failure( 'branch head verification failed', $failure, $log_context + array( 'step' => 'verify_current_head' ) );
			$fail_provider( $failure );
		}
	}

	private static function assert_local_readiness( BranchDeploymentDeclaration $deployment, int $maximum_artifact_bytes, bool $check_destination_readiness = true ): void {
		if ( ! class_exists( ZipArchive::class ) ) {
			self::stage_outcome( DeploymentOutcome::CODE_DEPLOYMENT_ZIP_EXTENSION_MISSING );
		}
		$temp_root = self::canonical_writable_directory( get_temp_dir() );
		if ( null === $temp_root ) {
			self::stage_outcome( DeploymentOutcome::CODE_DEPLOYMENT_DIRECTORY_UNWRITABLE );
		}
		if ( $check_destination_readiness ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			if ( 'direct' === get_filesystem_method() ) {
				$content_root = defined( 'WP_CONTENT_DIR' ) ? self::canonical_writable_directory( WP_CONTENT_DIR ) : null;
				$destination  = self::canonical_writable_directory( self::destination_root( $deployment ) );
				if ( null === $content_root || null === $destination ) {
					self::stage_outcome( DeploymentOutcome::CODE_DEPLOYMENT_DIRECTORY_UNWRITABLE );
				}
			} elseif ( true !== WP_Filesystem() ) {
				self::stage_outcome( DeploymentOutcome::CODE_DEPLOYMENT_FILESYSTEM_UNSUPPORTED );
			}
		}
		$available = disk_free_space( $temp_root );
		if ( false === $available || $available < $maximum_artifact_bytes ) {
			self::stage_outcome( DeploymentOutcome::CODE_DEPLOYMENT_DISK_SPACE_LOW );
		}
	}

	private static function assert_artifact_capacity( PreparedArchive $artifact, BranchDeploymentDeclaration $deployment ): void {
		$expanded = $artifact->expanded_bytes();
		$overhead = intdiv( $expanded, 10 ) + ( 0 === $expanded % 10 ? 0 : 1 );
		if ( $expanded > intdiv( PHP_INT_MAX - $overhead, 2 ) ) {
			self::stage_outcome( DeploymentOutcome::CODE_DEPLOYMENT_DISK_SPACE_LOW );
		}
		$required              = ( $expanded * 2 ) + $overhead;
		$upgrade_available     = defined( 'WP_CONTENT_DIR' ) ? disk_free_space( WP_CONTENT_DIR ) : false;
		$destination_available = disk_free_space( self::destination_root( $deployment ) );
		if ( false === $upgrade_available || false === $destination_available || $upgrade_available < $required || $destination_available < $required ) {
			self::stage_outcome( DeploymentOutcome::CODE_DEPLOYMENT_DISK_SPACE_LOW );
		}
	}

	/**
	 * @param (callable(?string): void)|null $record_displacement
	 */
	private static function cleanup_artifact_after_host_failure( PreparedArchive $artifact, ?string $displaced = null, ?callable $record_displacement = null ): void {
		try {
			$artifact->cleanup();
		} catch ( Throwable ) {
			if ( null !== $record_displacement ) {
				$record_displacement( $displaced );
			}
			self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED );
		}
	}

	private static function assert_safe_https_url( mixed $url ): void {
		if ( ! is_string( $url ) || '' === $url || trim( $url ) !== $url ) {
			self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_URL_INVALID );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Trust-boundary validation rejects malformed URLs using native parse_url semantics before admitting HTTPS artifacts.
		$parts = parse_url( $url );
		if ( false === filter_var( $url, FILTER_VALIDATE_URL ) || ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || '' === (string) ( $parts['host'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			self::stage_outcome( DeploymentOutcome::CODE_ARCHIVE_URL_INVALID );
		}
	}

	private static function archive_directory(): string {
		return rtrim( get_temp_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'ran-booster-branch-updater';
	}

	private static function destination_root( BranchDeploymentDeclaration $deployment ): string {
		if ( 'plugin' === $deployment->package_type ) {
			if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
				self::stage_outcome( DeploymentOutcome::CODE_DEPLOYMENT_DIRECTORY_UNWRITABLE );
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

	private static function stage_outcome( string $code, ?string $reason = null ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed failure text preserves durable failure mapping; it is not output.
		throw new AdmittedBranchStageFailure( $code, $reason );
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
