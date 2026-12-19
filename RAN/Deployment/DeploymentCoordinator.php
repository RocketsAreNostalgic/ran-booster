<?php
/**
 * Coordinates manual and webhook deployment admission, execution, and worker wakeup.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Deployment;

use InvalidArgumentException;
use RAN\Activity\ActivityStore;
use RAN\AdoptionIdentity;
use RAN\Logging\BoosterLogger;
use RAN\Package;
use RAN\PackageArtifactLimit;
use RAN\PackageOperation;
use RAN\PackageSource;
use RAN\Portability\WpPusherCoexistencePolicy;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\PushEvent;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\UnknownProvider;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\Runtime\RuntimeSupport;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\Webhook\WebhookStateStore;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchStageFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentDeclaration;
use RAN\WPBranchUpdater\V1\Runtime\BranchUpdater;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;
use Throwable;

/**
 * Booster admission/history around the normalized branch-updater execution boundary.
 */
class DeploymentCoordinator {

	/** Why a signed push matched no package: the closest candidate's first failing check, in check order. */
	public const UNMATCHED_REASONS = array( 'no_candidate', 'release_source', 'policy_not_automatic', 'branch_mismatch', 'repository_id_mismatch', 'repository_renamed', 'paused', 'working_copy', 'file_mods_disabled' );

	/** Refused-delivery causes an operator can fix; any sender can cause the others, so they are never recorded. */
	public const REJECTED_DELIVERY_REASONS = array( 'secret_store_unavailable', 'profile_invalid', 'profiles_over_limit', 'secret_invalid' );

	/** Non-autoloaded option recording the last UTC Unix timestamp when the WP-Cron deployment worker woke up. */
	public const string LAST_WORKER_WAKEUP_OPTION = 'ran_booster_last_worker_wakeup_at';

	private WordPressCorePackageExecutor $branch_executor;

	private RepositorySourceGuard $source_guard;

	private bool $last_manual_attempt_admitted = false;

	private bool $last_webhook_admission_committed = false;

	/** Emergency headroom reserved while a deployment runs and freed first on fatal shutdown for OOM settlement. */
	private const int SHUTDOWN_MEMORY_RESERVE_BYTES = 524288;

	private static bool $shutdown_handler_registered = false;

	private static ?string $shutdown_memory_reserve = null;

	/**
	 * Active execution frame armed for PHP fatal-exit settlement; cleared in `finally` to avoid retaining references.
	 *
	 * @var array{coordinator: self, attempt: DeploymentAttempt, unattended: bool}|null
	 */
	private static ?array $active_shutdown_guard = null;

	public function __construct(
		private DeploymentAttemptRepository $attempts,
		private PluginRepository $plugins,
		private ThemeRepository $themes,
		private ProviderRegistry $providers,
		private WordPressWorkerWakeup $wakeup,
		private string $maintenance_path,
		private WordPressUpdaterLock $updater_lock,
		private ?DeploymentFailureNotifier $failure_notifier = null,
		?RepositorySourceGuard $source_guard = null,
		?WordPressCorePackageExecutor $branch_executor = null,
		private ?RepositoryBranchCheckEvidenceStore $branch_check_evidence = null
	) {
		$this->branch_executor = $branch_executor ?? new WordPressCorePackageExecutor();
		$this->source_guard    = $source_guard ?? new RepositorySourceGuard();
		if ( '' === trim( $maintenance_path ) ) {
			throw new RuntimeException( 'The WordPress maintenance path is invalid.' );
		}
	}

	/**
	 * Admit and execute one manual deployment synchronously, prompting the worker
	 * afterward when a clean settlement may have unblocked queued work.
	 *
	 * @return array{status: 'succeeded'|'failed', correlation_id: string, outcome_code: string, resolved_ref?: string}
	 */
	public function execute_manual( PackageOperation $command ): array {
		return $this->admit_and_run( $command, null, null );
	}

	/**
	 * Branch Connect (#1424): replace the exact installed, unmanaged package's files from the branch and
	 * adopt it before the updater lock is released. `$ready` runs again under that lock.
	 *
	 * @param \Closure(Package): bool $ready
	 * @return array{status: 'succeeded'|'failed', correlation_id: string, outcome_code: string, resolved_ref?: string}
	 */
	public function execute_connect( PackageOperation $command, string $identifier, \Closure $ready ): array {
		if ( 'install' !== $command->operation || $command->connect_existing || null !== $command->expected_identifier ) {
			throw new RuntimeException( 'The connect request is invalid.' );
		}

		return $this->admit_and_run( $command, $identifier, $ready );
	}

	/**
	 * @param (\Closure(Package): bool)|null $connect_ready
	 * @return array{status: 'succeeded'|'failed', correlation_id: string, outcome_code: string, resolved_ref?: string}
	 */
	private function admit_and_run( PackageOperation $command, ?string $connect_identifier, ?\Closure $connect_ready ): array {
		$admitted                           = false;
		$this->last_manual_attempt_admitted = false;
		try {
			return $this->run_manual( $command, $admitted, $connect_identifier, $connect_ready );
		} finally {
			$this->last_manual_attempt_admitted = $admitted;
		}
	}

	/** Whether the most recent execute_manual() call durably admitted an attempt before returning or throwing. */
	public function last_manual_attempt_admitted(): bool {
		return $this->last_manual_attempt_admitted;
	}

	/** Whether the most recent accept_webhook() call attempted or completed durable admission COMMIT before returning or throwing. */
	public function last_webhook_admission_committed(): bool {
		return $this->last_webhook_admission_committed;
	}

	/**
	 * @param (\Closure(Package): bool)|null $connect_ready
	 * @return array{status: 'succeeded'|'failed', correlation_id: string, outcome_code: string, resolved_ref?: string}
	 */
	private function run_manual( PackageOperation $command, bool &$admitted, ?string $connect_identifier, ?\Closure $connect_ready ): array {
		PackageMutationGuard::assert_filesystem_mutation_allowed();
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		if ( 'install' === $command->operation ) {
			$type        = $command->package_type;
			$provider_id = $command->provider_repository_id;
			// The administrator's install request is the one-time authority; this
			// policy governs the package only after installation.
			if ( null === $provider_id ) {
				throw new RuntimeException( 'The package request is not eligible for deployment.' );
			}
			if ( null === $command->provider_code || null === $command->repository || null === $command->branch || null === $command->package_slug ) {
				throw new RuntimeException( 'The package request is incomplete.' );
			}
			if ( null !== $command->expected_identifier && ( ! defined( \RAN\WPBranchUpdater\V1\Runtime\BranchUpdater::class . '::ADMITTED_API_VERSION' ) || ! in_array( constant( \RAN\WPBranchUpdater\V1\Runtime\BranchUpdater::class . '::ADMITTED_API_VERSION' ), array( 3, 4 ), true ) ) ) {
				throw new RuntimeException( 'The branch updater cannot verify the expected initial package identity.' );
			}
			PackageSourceGate::assert_allowed( PackageSource::BRANCH );
			$this->source_guard->assert_allowed( $command->provider_code, $provider_id, 'plugin' === $type ? 1 : 2, $connect_identifier ?? $command->identifier ?? $command->package_slug, PackageSource::BRANCH );
			$this->assert_provider_registered( $command->provider_code );
			// Connect replaces the installed folder, whatever the repository is named; the attempt records its exact identity.
			$request = new DeploymentRequest(
				$command->repository,
				$command->credential_id,
				$command->is_private,
				$command->branch,
				null === $connect_identifier ? $command->package_slug : PackageDirectory::installed_slug( $type, $connect_identifier ),
				$command->subdirectory,
				$command->deployment_policy,
				$user_id > 0 ? $user_id : null,
				$this->resolve_artifact_limit(),
				selected_commit: $command->selected_commit,
				expected_identifier: null === $connect_identifier ? $command->expected_identifier : null,
				connect_identifier: $connect_identifier
			);
			$attempt = $this->attempts->admit_and_claim_manual(
				'install',
				$type,
				$command->provider_code,
				$provider_id,
				$request,
				$command->selected_commit ?? (string) $command->branch,
				PackageSource::BRANCH->value,
				0
			);
		} elseif ( 'update' === $command->operation ) {
			$type       = $command->package_type;
			$identifier = $command->identifier ?? throw new RuntimeException( 'The package identity is unavailable.' );
			try {
				$package = $this->package_from_identifier( $type, $identifier );
			} catch ( PluginNotFound | ThemeNotFound ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal domain exception; presentation owns escaping.
				throw new DeploymentCheckFailure( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, 'The managed package is no longer available.' );
			}
			if ( ! PackageSnapshotMatcher::matches_operation( $command, $package ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal domain exception; presentation owns escaping.
				throw new DeploymentCheckFailure( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, 'The managed package changed after this form was opened.' );
			}
			$this->assert_branch_source( $package );
			if ( ! $package->get_deployment_policy()->allows_manual_mutation() ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal domain exception; presentation owns escaping.
				throw new DeploymentCheckFailure( DeploymentOutcome::CODE_POLICY_BLOCKED, 'The package is disabled for Booster deployments.' );
			}
			PackageSourceGate::assert_allowed( $package->get_source() );
			$request       = $this->request_from_package( $package, $user_id > 0 ? $user_id : null, $command->selected_commit );
			$requested_ref = $command->selected_commit ?? $request->configured_branch;
			$attempt       = $this->attempts->admit_and_claim_manual(
				'update',
				$type,
				(string) $package->get_provider_code(),
				(string) $package->get_provider_repository_id(),
				$request,
				$requested_ref,
				$package->get_source()->value,
				$package->get_source_revision()
			);
		} else {
			throw new RuntimeException( 'The package request is not a deployment.' );
		}

		$admitted                           = true;
		$this->last_manual_attempt_admitted = true;
		$resolved_ref                       = null;
		$outcome                            = $this->execute_running( $attempt, unattended: false, connect_ready: $connect_ready, resolved_ref: $resolved_ref );
		if ( DeploymentState::NEEDS_ATTENTION !== $outcome->get_state() ) {
			$this->request_worker();
		}

		$result = array(
			'status'         => DeploymentState::SUCCEEDED === $outcome->get_state() ? 'succeeded' : 'failed',
			'correlation_id' => $attempt->get_correlation_id(),
			'outcome_code'   => $outcome->get_code(),
		);
		if ( null !== $connect_identifier && is_string( $resolved_ref ) && '' !== $resolved_ref ) {
			$result['resolved_ref'] = $resolved_ref;
		}

		return $result;
	}

	/**
	 * Persist one validated administrator selection for sequential cron execution.
	 *
	 * @param list<array{package_type: string, provider: string, provider_repository_id: string, requested_ref: string, package_source: string, package_source_revision: int, request: DeploymentRequest}> $targets
	 * @return array{queued: int, busy: int, runner_status: string}
	 */
	public function queue_manual_updates( array $targets ): array {
		RuntimeSupport::assert_managed_operations_allowed();
		$admission = $this->attempts->admit_manual_batch( $targets );
		$queued    = count( $admission['admitted'] );

		return array(
			'queued'        => $queued,
			'busy'          => count( $admission['busy'] ),
			'runner_status' => $queued > 0 ? $this->request_worker() : 'not_required',
		);
	}

	/**
	 * @param list<PushEvent> $events
	 * @return array{status: string, correlation_id: string, accepted_targets: int, runner_status: string}
	 * @throws DeploymentStorageFailure When durable webhook admission fails or encounters a delivery conflict.
	 */
	public function accept_webhook( array $events, string $authenticated_body_digest ): array {
		$this->last_webhook_admission_committed = false;
		PackageMutationGuard::assert_webhook_dispatch_allowed();
		if ( array() === $events || preg_match( '/^[a-f0-9]{64}$/D', $authenticated_body_digest ) !== 1 ) {
			throw new RuntimeException( 'The authenticated webhook delivery is invalid.' );
		}
		$first       = $events[0];
		$provider    = $first->provider->value;
		$delivery_id = $first->delivery_id;
		$targets     = array();
		$unmatched   = array();
		$renamed     = array();

		foreach ( $events as $event ) {
			if ( ! $event instanceof PushEvent || $event->provider->value !== $provider || $event->delivery_id !== $delivery_id ) {
				throw new RuntimeException( 'One webhook request must identify one provider delivery.' );
			}
			try {
				list( $matches, $reason, $has_renamed ) = $this->matching_packages( $event );
			} catch ( PackageStorageFailure $failure ) {
				if ( $failure->is_database_unsupported() ) {
					throw DeploymentStorageFailure::unsupported_database();
				}
				throw $failure;
			}
			if ( array() === $matches ) {
				$unmatched[] = array( $event, $reason );
			}
			if ( $has_renamed ) {
				$renamed[ $event->provider_repository_id . "\0" . $event->repository ] = $event;
			}
			foreach ( $matches as $match ) {
				$key = $match['type'] . "\0" . $match['package']->get_slug();
				if ( isset( $targets[ $key ] ) && $targets[ $key ]['requested_ref'] !== $event->commit ) {
					throw new RuntimeException( 'Conflicting webhook events target one package.' );
				}
				$targets[ $key ] = array(
					'operation'               => 'update',
					'package_type'            => $match['type'],
					'provider_repository_id'  => $event->provider_repository_id,
					'requested_ref'           => $event->commit,
					'package_source'          => $match['package']->get_source()->value,
					'package_source_revision' => $match['package']->get_source_revision(),
					'request'                 => $this->request_from_package( $match['package'], null ),
				);
			}
		}
		PackageMutationGuard::assert_deployment_target_count( count( $targets ) );
		if ( array() === $targets ) {
			try {
				$this->attempts->admit_webhook_batch( $provider, $delivery_id, $authenticated_body_digest, array() );
			} finally {
				$this->last_webhook_admission_committed = $this->attempts->last_webhook_admission_commit_attempted();
			}
			foreach ( $unmatched as list( $event, $reason ) ) {
				if ( 'repository_renamed' === $reason ) {
					unset( $renamed[ $event->provider_repository_id . "\0" . $event->repository ] );
				}
				$this->record_unmatched_observation( $provider, $event, $reason );
			}
			foreach ( $renamed as $event ) {
				$this->record_unmatched_observation( $provider, $event, 'repository_renamed' );
			}
			return $this->admission( 'accepted', substr( hash( 'sha256', $provider . "\0" . $delivery_id ), 0, 32 ), 0, 'not_required' );
		}
		try {
			$attempts = $this->attempts->admit_webhook_batch(
				$provider,
				$delivery_id,
				$authenticated_body_digest,
				array_values( $targets ),
				WebhookStateStore::PUSH_COOLDOWN_SECONDS
			);
		} finally {
			$this->last_webhook_admission_committed = $this->attempts->last_webhook_admission_commit_attempted();
		}
		if ( ! $this->attempts->last_webhook_admission_replayed() ) {
			foreach ( $renamed as $event ) {
				BoosterLogger::log(
					'webhook target skipped (repository_renamed)',
					array(
						'provider' => $provider,
						'reason'   => 'repository_renamed',
						'source'   => 'webhook',
					)
				);
				$this->attempts->activity_journal()->record_unmatched_push( $provider, $event->repository, $event->provider_repository_id, 'repository_renamed' );
			}
		}
		if ( array() === $attempts ) {
			return $this->admission( $this->attempts->last_webhook_admission_replayed() ? 'duplicate' : 'accepted', substr( hash( 'sha256', $provider . "\0" . $delivery_id ), 0, 32 ), 0, 'not_required' );
		}
		$status = count( array_filter( $attempts, static fn ( DeploymentAttempt $attempt ): bool => DeploymentState::QUEUED === $attempt->get_state() ) ) > 0 ? 'accepted' : 'duplicate';
		return $this->admission( $status, $attempts[0]->get_correlation_id(), count( $attempts ), $this->request_worker() );
	}

	/** Best effort: records a refused delivery whose cause the operator can fix. */
	public function record_rejected_delivery( string $provider, string $reason ): void {
		$this->attempts->activity_journal()->record_rejected_delivery( $provider, $reason );
	}

	/** Execute one queued row claimed by the real WordPress cron worker. */
	public function execute_claimed( DeploymentAttempt $attempt ): DeploymentOutcome {
		RuntimeSupport::assert_managed_operations_allowed();
		if ( ! wp_doing_cron() ) {
			throw new RuntimeException( 'The deployment worker is unavailable outside WordPress cron.' );
		}
		self::record_worker_wakeup();
		// The worker claims only queued rows: a push, or a manual row from the Reinstall queue.
		return $this->execute_running( $attempt, unattended: true );
	}

	/** @internal Read-only last recorded deployment worker wake-up UTC Unix timestamp, or null when unrecorded. */
	public static function last_worker_wakeup_at(): ?int {
		if ( ! function_exists( __NAMESPACE__ . '\\get_option' ) && ! function_exists( 'get_option' ) ) {
			return null;
		}
		try {
			$stored = get_option( self::LAST_WORKER_WAKEUP_OPTION, null );
		} catch ( Throwable ) {
			return null;
		}
		if ( is_int( $stored ) && $stored > 0 && $stored <= 253402300799 ) {
			return $stored;
		}
		if ( is_string( $stored ) && 1 === preg_match( '/\A[1-9][0-9]{0,11}\z/', $stored ) ) {
			$parsed = (int) $stored;

			return $parsed > 0 && $parsed <= 253402300799 ? $parsed : null;
		}

		return null;
	}

	/** @internal Record the current UTC Unix timestamp for a verified WP-Cron worker wake-up. */
	public static function record_worker_wakeup(): void {
		if ( ! function_exists( __NAMESPACE__ . '\\update_option' ) && ! function_exists( 'update_option' ) ) {
			return;
		}
		try {
			update_option( self::LAST_WORKER_WAKEUP_OPTION, time(), false );
		} catch ( Throwable ) {
			// Wake-up timestamp telemetry must never disrupt deployment execution or locking.
			return;
		}
	}

	/**
	 * Execute one durably running row; a runner throw is settled, never left silent.
	 *
	 * @param (\Closure(Package): bool)|null $connect_ready Only this request's own Connect attempt carries one.
	 */
	private function execute_running( DeploymentAttempt $attempt, bool $unattended, ?\Closure $connect_ready = null, ?string &$resolved_ref = null ): DeploymentOutcome {
		if ( DeploymentState::RUNNING !== $attempt->get_state() ) {
			throw DeploymentStorageFailure::inconsistent();
		}

		$installed  = null;
		$unattended = $unattended || 'webhook' === $attempt->safe_data()['source'];
		// The finished log and failure notification come before any ran_booster_activity_recorded listener.
		$outcome = ActivityStore::announce_after(
			function () use ( $attempt, &$installed, $connect_ready, &$resolved_ref, $unattended ): DeploymentOutcome {
				$previous_guard = $this->arm_shutdown_guard( $attempt, $unattended );
				try {
					return $this->run_attempt( $attempt, $installed, $connect_ready, $resolved_ref, $unattended );
				} catch ( Throwable $failure ) {
					$installed    = null;
					$resolved_ref = null;
					return $this->settle_after_throw( $attempt, $failure, $unattended );
				} finally {
					self::$active_shutdown_guard = $previous_guard;
					if ( null === $previous_guard ) {
						self::$shutdown_memory_reserve = null;
					}
				}
			}
		);
		// The runner released the updater lock before it returned, and Activity has announced the outcome.
		if ( null !== $installed && DeploymentOutcome::CODE_DEPLOYED === $outcome->get_code() ) {
			$data = $attempt->safe_data();
			PackageInstalledAction::announce(
				$data['package_type'],
				$installed['identifier'],
				PackageSource::BRANCH->value,
				'webhook' === $data['source'] ? 'push' : 'manual',
				$installed['version'],
				$installed['previous_version'],
				$attempt->get_request()->configured_branch,
				$installed['commit']
			);
		}

		return $outcome;
	}

	/**
	 * Arm the process-local shutdown guard and emergency memory reserve for one claimed running attempt,
	 * registering the PHP shutdown callback lazily once per process so repeated runs neither stack closures
	 * nor retain object graphs or memory after disarming.
	 *
	 * @return array{coordinator: self, attempt: DeploymentAttempt, unattended: bool}|null Previous guard frame.
	 */
	private function arm_shutdown_guard( DeploymentAttempt $attempt, bool $unattended ): ?array {
		if ( ! self::$shutdown_handler_registered ) {
			self::$shutdown_handler_registered = true;
			register_shutdown_function(
				static function (): void {
					self::$shutdown_memory_reserve = null;
					self::handle_fatal_shutdown( error_get_last() );
				}
			);
		}

		if ( null === self::$shutdown_memory_reserve ) {
			self::$shutdown_memory_reserve = str_repeat( "\0", self::SHUTDOWN_MEMORY_RESERVE_BYTES );
		}

		$previous                    = self::$active_shutdown_guard;
		self::$active_shutdown_guard = array(
			'coordinator' => $this,
			'attempt'     => $attempt,
			'unattended'  => $unattended,
		);

		return $previous;
	}

	/**
	 * Settle the active deployment attempt when PHP enters shutdown with the guard still armed.
	 *
	 * Releases the emergency memory reserve first so incremental-OOM shutdowns retain headroom for settlement.
	 *
	 * @param array{type: int, message: string, file: string, line: int}|null $last_error Fatal error payload from `error_get_last()`.
	 */
	private static function handle_fatal_shutdown( #[\SensitiveParameter] ?array $last_error = null ): void {
		self::$shutdown_memory_reserve = null;
		$guard                         = self::$active_shutdown_guard;
		self::$active_shutdown_guard   = null;
		if ( null === $guard ) {
			return;
		}

		try {
			$guard['coordinator']->settle_after_shutdown( $guard['attempt'], $guard['unattended'], $last_error );
		} catch ( Throwable ) {
			// Shutdown handlers must never throw.
			return;
		}
	}

	/**
	 * Reconcile a still-running attempt when PHP terminates fatally before `finally` can disarm the guard.
	 *
	 * @param array{type: int, message: string, file: string, line: int}|null $last_error Fatal error payload from `error_get_last()`.
	 */
	private function settle_after_shutdown( DeploymentAttempt $attempt, bool $unattended, #[\SensitiveParameter] ?array $last_error ): void {
		$context = $attempt->log_context() + array(
			'correlation_id' => $attempt->get_correlation_id(),
			'step'           => 'shutdown_guard',
			'reason'         => self::classify_fatal_exit( $last_error ),
			'peak_memory_mb' => self::peak_memory_mb(),
		);
		BoosterLogger::log( 'deployment execution terminated unexpectedly', $context );
		try {
			$settled = $this->reconcile_running_attempt( $attempt );
		} catch ( Throwable $storage ) {
			BoosterLogger::log_exception( 'deployment attempt left running', $storage, $context );
			return;
		}
		if ( null !== $settled ) {
			$this->finished_outcome( $settled, $unattended );
		}
		try {
			ActivityStore::announce_at_shutdown();
		} catch ( Throwable ) {
			// Listener failures must never disrupt fatal shutdown cleanup.
			return;
		}
	}

	/**
	 * Map a PHP shutdown error array to a closed fatal-exit reason without retaining paths, traces, or prose.
	 *
	 * @param array{type: int, message: string, file: string, line: int}|null $last_error
	 */
	private static function classify_fatal_exit( #[\SensitiveParameter] ?array $last_error ): string {
		if ( null === $last_error ) {
			return 'abrupt_exit';
		}

		return match ( $last_error['type'] ) {
			E_ERROR => match ( true ) {
				1 === preg_match( '/\bAllowed memory size of \d+ bytes exhausted\b|\bOut of memory\b/i', $last_error['message'] ) => 'fatal_memory_exhausted',
				1 === preg_match( '/\bMaximum execution time of \d+ seconds? exceeded\b/i', $last_error['message'] ) => 'fatal_time_exceeded',
				default => 'fatal_error',
			},
			E_PARSE => 'fatal_parse_error',
			E_COMPILE_ERROR => 'fatal_compile_error',
			E_CORE_ERROR => 'fatal_core_error',
			E_USER_ERROR => 'fatal_user_error',
			E_RECOVERABLE_ERROR => 'fatal_recoverable_error',
			default => 'abrupt_exit',
		};
	}

	/** Return process peak real-allocated memory rounded to one decimal megabyte. */
	private static function peak_memory_mb(): float {
		return round( memory_get_peak_usage( true ) / 1048576, 1 );
	}

	/**
	 * Reconcile an attempt this process owned when it is still running; returns null if already terminal.
	 */
	private function reconcile_running_attempt( DeploymentAttempt $attempt ): ?DeploymentAttempt {
		$current = $this->attempts->find_exact( $attempt->get_id() );
		if ( null !== $current && DeploymentState::RUNNING !== $current->get_state() ) {
			return null;
		}

		return $this->attempts->reconcile_confirmed_stopped( $attempt->get_id(), runner_throw: true );
	}

	/**
	 * This process owned the claim and has stopped executing it, so the existing
	 * confirmed-stopped transition applies. A row already terminal keeps the
	 * original failure; an unwritable row stays running and is reported as such.
	 */
	private function settle_after_throw( DeploymentAttempt $attempt, Throwable $failure, bool $unattended = false ): DeploymentOutcome {
		$context = $attempt->log_context() + array(
			'correlation_id' => $attempt->get_correlation_id(),
			'step'           => 'execute_running',
			'peak_memory_mb' => self::peak_memory_mb(),
		);
		BoosterLogger::log_exception( 'deployment execution threw', $failure, $context );
		try {
			$settled = $this->reconcile_running_attempt( $attempt );
		} catch ( Throwable $storage ) {
			BoosterLogger::log_exception( 'deployment attempt left running', $storage, $context );
			$data = $attempt->safe_data();
			$left = DeploymentStorageFailure::left_running(
				array(
					'id'             => $data['id'],
					'correlation_id' => $data['correlation_id'],
					'state'          => 'running',
					'package_type'   => $data['package_type'],
					'package_slug'   => $data['package_slug'],
				)
			);
			throw $left;
		}
		if ( null === $settled ) {
			throw $failure;
		}

		return $this->finished_outcome( $settled, $unattended );
	}

	/**
	 * Execute one durably running row through the normalized admitted branch runner.
	 *
	 * @param array{identifier:string,version:string,previous_version:?string,commit:?string}|null $installed Set after a deployed outcome.
	 * @param (\Closure(Package): bool)|null $connect_ready
	 */
	private function run_attempt( DeploymentAttempt $attempt, ?array &$installed, ?\Closure $connect_ready = null, ?string &$resolved_ref = null, bool $unattended = false ): DeploymentOutcome {
		$context = $attempt->log_context();
		BoosterLogger::log( 'deployment execution started', $context + array( 'step' => 'execute_running' ) );
		$host = new AdmittedBranchHostAdapter(
			$attempt,
			$this->attempts,
			$this->plugins,
			$this->themes,
			$this->providers,
			$this->source_guard,
			$this->updater_lock,
			$this->branch_executor,
			$this->maintenance_path,
			$connect_ready
		);

		try {
			$declaration = $host->declaration();
		} catch ( AdmittedBranchStageFailure $failure ) {
			$host->finish( $failure->outcome_code );
			return $this->finished_outcome( $host->terminal_attempt(), $unattended );
		}

		$noop_outcome = $this->maybe_settle_unchanged_webhook_head( $attempt, $host, $declaration, $resolved_ref, $unattended );
		if ( null !== $noop_outcome ) {
			return $noop_outcome;
		}

		$updater      = BranchUpdater::for_admitted_attempt( $declaration, $host, $host, $host, $host, $host );
		$deployment   = 'plugin' === $declaration->package_type
			? $updater->plugin(
				$declaration->repository,
				$declaration->repository_id,
				$declaration->branch,
				null,
				$declaration->slug,
				$declaration->subdirectory
			)
			: $updater->theme(
				$declaration->repository,
				$declaration->repository_id,
				$declaration->branch,
				$declaration->slug,
				$declaration->subdirectory
			);
		$code         = $deployment->deploy();
		$terminal     = $host->terminal_attempt();
		$outcome      = $this->finished_outcome( $terminal, $unattended );
		$terminal_ref = $terminal->safe_data()['resolved_ref'];
		$resolved_ref = is_string( $terminal_ref ) && '' !== $terminal_ref ? $terminal_ref : null;
		if ( ! hash_equals( $code, $outcome->get_code() ) ) {
			throw DeploymentStorageFailure::inconsistent();
		}
		$facts = DeploymentOutcome::CODE_DEPLOYED === $code ? $host->installed_facts() : null;
		if ( null !== $facts ) {
			$installed = $facts + array( 'commit' => $terminal_ref );
		}
		return $outcome;
	}

	/**
	 * Settle a webhook branch update as `no_change` without downloading the archive or writing disk
	 * when pull-from-authority confirms the remote branch HEAD commit SHA matches the package's last
	 * succeeded deployment and the installed package files are still intact on disk.
	 */
	private function maybe_settle_unchanged_webhook_head(
		DeploymentAttempt $attempt,
		AdmittedBranchHostAdapter $host,
		BranchDeploymentDeclaration $declaration,
		?string &$resolved_ref,
		bool $unattended
	): ?DeploymentOutcome {
		$data    = $attempt->safe_data();
		$request = $attempt->get_request();
		if ( 'webhook' !== $data['source']
			|| 'update' !== $data['operation']
			|| 'branch' !== $data['package_source']
			|| null !== $data['mutation_started_at']
			|| null === $request->adoption_token
			|| null === $request->installed_identifier
			|| null === $declaration->expected_head
			|| PackageMutationGuard::file_mods_disabled()
			|| WpPusherCoexistencePolicy::conflict_active()
			|| PackageMutationGuard::is_working_copy_identifier( $data['package_type'], $request->installed_identifier )
		) {
			return null;
		}

		$last_succeeded_sha = $this->last_succeeded_commit_sha( $attempt );
		if ( null === $last_succeeded_sha || ! hash_equals( strtolower( $last_succeeded_sha ), strtolower( $declaration->expected_head ) ) ) {
			return null;
		}

		if ( ! $this->is_installed_package_intact_on_disk( $data['package_type'], $request->package_slug, $request->installed_identifier ) ) {
			return null;
		}

		$reference       = new RepositoryReference( $request->repository, (string) $data['provider_repository_id'], $request->is_private, $request->credential_id );
		$archive_request = new ArchiveRequest(
			$reference,
			(string) $data['requested_ref'],
			$request->configured_branch
		);

		try {
			$provider_archive = $this->providers->get( ProviderCode::parse( (string) $data['provider'] ) )->prepare_archive( $archive_request );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_provider_failure( 'branch provider archive request failed', $failure, $attempt->log_context() + array( 'step' => 'prepare_archive' ) );
			$terminal = $this->attempts->finish( $attempt->get_id(), DeploymentOutcome::from_provider_failure( $failure ) );

			return $this->finished_outcome( $terminal, $unattended );
		}

		$remote_ref      = '';
		$failure_outcome = null;
		try {
			$remote_ref = $provider_archive->get_resolved_ref();
			if ( '' === $remote_ref
				|| trim( $remote_ref ) !== $remote_ref
				|| strlen( $remote_ref ) > 191
				|| 1 === preg_match( '/[[:cntrl:]]/', $remote_ref )
				|| ! hash_equals( $declaration->expected_head, $remote_ref )
			) {
				$failure_outcome = DeploymentOutcome::from_code( DeploymentOutcome::CODE_ARCHIVE_REVISION_INVALID );
			}
		} catch ( Throwable $failure ) {
			BoosterLogger::log_provider_failure( 'branch provider archive request failed', $failure, $attempt->log_context() + array( 'step' => 'prepare_archive' ) );
			$failure_outcome = DeploymentOutcome::from_provider_failure( $failure );
		}

		try {
			$provider_archive->cleanup();
		} catch ( Throwable ) {
			$host->finish( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED );

			return $this->finished_outcome( $host->terminal_attempt(), $unattended );
		}

		if ( null !== $failure_outcome ) {
			$terminal = $this->attempts->finish( $attempt->get_id(), $failure_outcome );

			return $this->finished_outcome( $terminal, $unattended );
		}

		$host->record_resolved_ref( $remote_ref );
		$host->finish( DeploymentOutcome::CODE_NO_CHANGE );
		$terminal     = $host->terminal_attempt();
		$terminal_ref = $terminal->safe_data()['resolved_ref'];
		$resolved_ref = is_string( $terminal_ref ) && '' !== $terminal_ref ? $terminal_ref : null;

		return $this->finished_outcome( $terminal, $unattended );
	}

	/**
	 * Return the resolved commit SHA of this adoption lifetime's latest succeeded deployment when its
	 * source revision, repository, branch, subdirectory, and installed identifier still match `$attempt`
	 * and no newer attempt has crossed the filesystem mutation fence.
	 */
	private function last_succeeded_commit_sha( DeploymentAttempt $attempt ): ?string {
		$data            = $attempt->safe_data();
		$request         = $attempt->get_request();
		$last_successful = $this->attempts->package_activity_summary(
			$data['package_type'],
			$request->package_slug,
			$request->adoption_token
		)['last_successful'];
		if ( null === $last_successful ) {
			return null;
		}
		$last_data    = $last_successful->safe_data();
		$last_request = $last_successful->get_request();
		if ( $last_data['package_source_revision'] !== $data['package_source_revision']
			|| $last_request->repository !== $request->repository
			|| $last_request->configured_branch !== $request->configured_branch
			|| $last_request->subdirectory !== $request->subdirectory
			|| $last_request->installed_identifier !== $request->installed_identifier
		) {
			return null;
		}
		$resolved = $last_data['resolved_ref'];
		if ( ! is_string( $resolved ) || '' === trim( $resolved ) ) {
			return null;
		}
		if ( $this->attempts->has_later_mutating_attempt( $data['package_type'], $request->package_slug, $last_successful->get_id() ) ) {
			return null;
		}

		return $resolved;
	}

	/** Confirm the installed package directory and readable main file still exist on disk before skipping a reinstall. */
	private function is_installed_package_intact_on_disk( string $package_type, string $package_slug, string $installed_identifier ): bool {
		if ( 'plugin' === $package_type ) {
			if ( ! defined( 'WP_PLUGIN_DIR' ) || '' === trim( WP_PLUGIN_DIR ) ) {
				return false;
			}
			$root      = rtrim( WP_PLUGIN_DIR, '/\\' );
			$directory = $root . DIRECTORY_SEPARATOR . $package_slug;
			$main_file = $root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $installed_identifier );
		} else {
			$root = rtrim( (string) get_theme_root( $installed_identifier ), '/\\' );
			if ( '' === $root ) {
				return false;
			}
			$directory = $root . DIRECTORY_SEPARATOR . $installed_identifier;
			$main_file = $directory . DIRECTORY_SEPARATOR . 'style.css';
		}
		clearstatcache( true, $directory );
		clearstatcache( true, $main_file );
		if ( ! is_dir( $directory ) || ! is_file( $main_file ) || ! is_readable( $main_file ) ) {
			return false;
		}
		$size = filesize( $main_file );

		return false !== $size && $size > 0;
	}

	private function finished_outcome( DeploymentAttempt $finished, bool $unattended = false ): DeploymentOutcome {
		if ( ! $finished->get_state()->is_terminal() ) {
			throw DeploymentStorageFailure::inconsistent();
		}
		$outcome = $finished->get_outcome() ?? throw DeploymentStorageFailure::inconsistent();
		BoosterLogger::log(
			'attempt finished',
			$finished->log_context() + array(
				'step'           => 'attempt_finished',
				'outcome_code'   => $outcome->get_code(),
				'peak_memory_mb' => self::peak_memory_mb(),
			)
		);
		$data = $finished->safe_data();
		if ( null !== $this->failure_notifier
			&& ( $unattended || 'webhook' === $data['source'] )
			&& in_array( $finished->get_state(), array( DeploymentState::FAILED, DeploymentState::NEEDS_ATTENTION ), true )
		) {
			try {
				$this->failure_notifier->notify( $finished );
			} catch ( Throwable $exception ) {
				BoosterLogger::log_exception(
					'background deployment failure notification unavailable',
					$exception,
					$finished->log_context() + array( 'step' => 'background_failure_notification' )
				);
			}
		}
		return $outcome;
	}

	/** Reconcile only after the protected controller confirms the worker stopped. */
	public function reconcile_confirmed_stopped( int $attempt_id, string $correlation_id ): DeploymentAttempt {
		$attempt = $this->attempts->find_exact( $attempt_id );
		if ( null === $attempt || ! hash_equals( $attempt->get_correlation_id(), $correlation_id ) ) {
			throw DeploymentStorageFailure::not_found();
		}
		if ( DeploymentState::RUNNING !== $attempt->get_state() ) {
			throw DeploymentStorageFailure::inconsistent();
		}
		$result = $this->attempts->reconcile_confirmed_stopped( $attempt_id );
		$this->request_worker();
		return $result;
	}

	/** Protected admin seam for re-prompting the one-shot runner. */
	public function request_runner(): string {
		return $this->request_worker( true );
	}

	/** @return array{status: string, correlation_id: string, accepted_targets: int, runner_status: string} */
	private function admission( string $status, string $correlation_id, int $targets, string $runner ): array {
		if ( ! in_array( $status, array( 'accepted', 'duplicate' ), true )
			|| preg_match( '/^[a-f0-9]{32}$/D', $correlation_id ) !== 1
			|| $targets < 0 || $targets > PackageMutationGuard::MAX_DEPLOYMENT_TARGETS
			|| ! in_array( $runner, array( 'scheduled', 'already_scheduled', 'unavailable', 'not_required' ), true ) ) {
			throw new RuntimeException( 'The deployment admission result is invalid.' );
		}
		return array(
			'status'           => $status,
			'correlation_id'   => $correlation_id,
			'accepted_targets' => $targets,
			'runner_status'    => $runner,
		);
	}

	private function request_worker( bool $spawn = false ): string {
		$status = $this->wakeup->request();
		if ( ! $spawn
			|| ! in_array( $status, array( 'scheduled', 'already_scheduled' ), true )
			|| ( ! function_exists( __NAMESPACE__ . '\\spawn_cron' ) && ! function_exists( 'spawn_cron' ) )
		) {
			return $status;
		}
		$alternate_cron   = defined( 'ALTERNATE_WP_CRON' ) && (bool) constant( 'ALTERNATE_WP_CRON' );
		$doing_cron_fresh = self::has_fresh_doing_cron_lock();
		$context          = array(
			'step'   => 'deployment_worker',
			'reason' => 'failed',
			'state'  => $status,
		);
		try {
			$spawned = spawn_cron();
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception( 'deployment worker cron spawn failed', $failure, $context );

			return 'spawn_failed';
		}
		if ( false === $spawned && ! $alternate_cron && ! $doing_cron_fresh ) {
			BoosterLogger::log( 'deployment worker cron spawn failed', $context );

			return 'spawn_failed';
		}

		return $status;
	}

	/**
	 * Mirror WordPress Core's spawn_cron() lock freshness check (including the 10-minute future-skew guard)
	 * so a routine in-progress doing_cron lock is never reported as a spawn failure.
	 */
	private static function has_fresh_doing_cron_lock(): bool {
		if ( ! function_exists( __NAMESPACE__ . '\\get_transient' ) && ! function_exists( 'get_transient' ) ) {
			return false;
		}
		try {
			$raw_lock = get_transient( 'doing_cron' );
		} catch ( Throwable ) {
			return false;
		}
		if ( ! is_numeric( $raw_lock ) ) {
			return false;
		}
		$lock = (float) $raw_lock;
		if ( ! is_finite( $lock ) || $lock <= 0.0 ) {
			return false;
		}
		$gmt_time = microtime( true );
		if ( $lock > $gmt_time + 600.0 ) {
			return false;
		}
		$lock_timeout = defined( 'WP_CRON_LOCK_TIMEOUT' ) && is_numeric( constant( 'WP_CRON_LOCK_TIMEOUT' ) )
			? (float) constant( 'WP_CRON_LOCK_TIMEOUT' )
			: 60.0;

		return ( $lock + $lock_timeout ) > $gmt_time;
	}

	private function request_from_package( Package $package, ?int $user_id, ?string $selected_commit = null ): DeploymentRequest {
		$this->assert_branch_source( $package );
		$repository = $package->find_repository();
		$provider   = $package->get_provider_code();
		$is_private = $package->get_private();
		if ( null === $repository || null === $provider || null === $package->get_provider_repository_id() || null === $is_private ) {
			throw new RuntimeException( 'The managed package provider identity is incomplete.' );
		}
		$this->assert_provider_registered( $provider );
		return new DeploymentRequest(
			(string) $repository,
			'' === $package->get_credential_id() ? null : $package->get_credential_id(),
			$is_private,
			(string) $package->get_branch(),
			$package->get_slug(),
			$package->get_subdirectory(),
			$package->get_deployment_policy(),
			$user_id,
			$this->resolve_artifact_limit(),
			$package->get_identifier(),
			AdoptionIdentity::of( $package ) ?? throw new RuntimeException( 'The adoption identity is unavailable.' ),
			selected_commit: $selected_commit,
			credential_generation: $this->branch_check_evidence?->current_generation()
		);
	}

	private function record_unmatched_observation( string $provider, PushEvent $event, string $reason ): void {
		BoosterLogger::capture_webhook( $reason );
		$this->attempts->activity_journal()->record_unmatched_push( $provider, $event->repository, $event->provider_repository_id, $reason );
	}

	/**
	 * @return array{0: list<array{type: string, package: Package}>, 1: string, 2: bool} The matches, the reason the
	 *         closest candidate (same provider and immutable repository ID or locator) was rejected, and whether any
	 *         candidate failed specifically on repository_renamed.
	 */
	private function matching_packages( PushEvent $event ): array {
		$matches           = array();
		$closest           = 0;
		$has_renamed       = false;
		$normalizer        = $this->providers->require_capability( $event->provider, WebhookNormalizer::class );
		$policy            = $normalizer->get_webhook_policy();
		$allowed           = PackageSourceGate::allows( 'branch_sources' );
		$file_mods_allowed = ! PackageMutationGuard::file_mods_disabled();
		foreach ( array(
			'plugin' => $this->plugins->all_deployment_plugins(),
			'theme'  => $this->themes->all_deployment_themes(),
		) as $type => $packages ) {
			foreach ( $packages as $package ) {
				if ( PackageMutationGuard::is_booster_plugin_file( $package->get_identifier() )
					|| $package->get_provider_code() !== $event->provider->value ) {
					continue;
				}
				$stored_id       = $package->get_provider_repository_id();
				$id_matches      = null !== $stored_id && '' !== trim( $stored_id ) && hash_equals( $stored_id, $event->provider_repository_id );
				$locator_matches = $policy->repository_target_matches( $event->repository, (string) $package->get_repository() );
				// Match candidates by immutable provider_repository_id or normalized repository locator so renamed repositories surface explicit rename guidance without mutating operator-confirmed locators, while same-name recreated repositories still fail on ID mismatch.
				if ( ! $id_matches && ! $locator_matches ) {
					continue;
				}
				// Keys follow UNMATCHED_REASONS after no_candidate; the first false check rejects this candidate.
				$failed = array_search(
					false,
					array(
						1 => PackageSource::BRANCH === $package->get_source(),
						2 => $package->get_deployment_policy()->allows_webhook_mutation(),
						3 => (string) $package->get_branch() === $event->branch,
						4 => $id_matches,
						5 => $locator_matches,
						6 => $allowed,
						7 => ! PackageMutationGuard::is_working_copy_identifier( $type, (string) $package->get_identifier() ),
						8 => $file_mods_allowed,
					),
					true
				);
				if ( false === $failed ) {
					$matches[] = array(
						'type'    => $type,
						'package' => $package,
					);
					continue;
				}
				if ( 5 === $failed ) {
					$has_renamed = true;
				}
				$closest = max( $closest, (int) $failed );
			}
		}
		return array( $matches, self::UNMATCHED_REASONS[ $closest ], $has_renamed );
	}

	private function resolve_artifact_limit(): int {
		try {
			return PackageArtifactLimit::resolve();
		} catch ( InvalidArgumentException $failure ) {
			if ( defined( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES' ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal domain exception; presentation owns escaping.
				throw new DeploymentCheckFailure( DeploymentOutcome::CODE_ARCHIVE_LIMIT_INVALID, 'The configured archive download limit is invalid.' );
			}
			throw $failure;
		}
	}

	private function assert_provider_registered( string $provider_code ): void {
		try {
			$this->providers->get( ProviderCode::parse( $provider_code ) );
		} catch ( UnknownProvider ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal domain exception; presentation owns escaping.
			throw new DeploymentCheckFailure( DeploymentOutcome::CODE_PROVIDER_UNREGISTERED, 'The saved Git provider is not active on this site.' );
		}
	}

	private function assert_branch_source( Package $package ): void {
		if ( PackageSource::BRANCH !== $package->get_source() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal domain exception; presentation owns escaping.
			throw new DeploymentCheckFailure( DeploymentOutcome::CODE_DEPLOYMENT_RELEASE_SOURCE_BLOCKED, 'Branch deployment is unavailable for a release-managed package.' );
		}
	}

	private function package_from_identifier( string $type, string $identifier ): Package {
		return 'plugin' === $type ? $this->plugins->booster_plugin_from_file( $identifier ) : $this->themes->booster_theme_from_stylesheet( $identifier );
	}
}
