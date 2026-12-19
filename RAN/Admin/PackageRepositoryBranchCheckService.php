<?php
/**
 * Headless branch-check execution, repository-identity confirmation, and evidence reads for managed packages.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\PackageRepositoryRequestResolver;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Secrets\CredentialAuthority;
use DateTimeImmutable;
use DateTimeZone;
use RAN\Activity\ActivityProgress;
use RAN\Activity\ActivityStore;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Logging\BoosterLogger;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryPathInspector;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\UnknownProvider;
use RAN\WordPress\WordPressUpdaterLock;
use Throwable;

/**
 * Runs locked branch reachability checks, confirms repository identity, and reads matching evidence without HTTP transport coupling.
 *
 * @internal Owned by ProviderSettingsPresenter and PackageEditCheckCoordinator.
 * @phpstan-import-type StoredBranchCheckOutcome from RepositoryBranchCheckEvidenceStore
 * @phpstan-import-type BranchCheckOutcome from RepositoryBranchCheckEvidenceStore
 */
final readonly class PackageRepositoryBranchCheckService {
	public function __construct(
		private ProviderRegistry $providers,
		private PublicRepositoryLookupProfileStore $public_lookup_profiles,
		private RepositoryBranchCheckEvidenceStore $branch_check_evidence,
		private WordPressUpdaterLock $branch_check_lock,
		private ?DeploymentAttemptRepository $deployment_attempts = null
	) {}

	/**
	 * Execute a locked remote branch check and record its evidence for one Branch-managed package.
	 *
	 * @param string|null $checked_at Populated with the exact UTC ISO-8601 timestamp bound to this check.
	 * @return BranchCheckOutcome
	 */
	public function check( string $type, Package $package, ?string &$checked_at = null ): string {
		$checked_at = gmdate( 'Y-m-d\\TH:i:s\\Z' );
		if ( PackageSource::BRANCH !== $package->get_source() ) {
			return 'unable_to_check';
		}
		$began               = false;
		$profile_id          = null;
		$profile_fingerprint = '';
		try {
			$profile_id          = $this->effective_profile( $package );
			$profile_fingerprint = $this->branch_check_evidence->profile_fingerprint_for( $package, $profile_id );
			$result              = $this->branch_check_lock->run(
				function () use ( $type, $package, $profile_id, &$began ): string {
					$progress = $this->branch_check_evidence->begin_check( $type, $package, $profile_id );
					$began    = true;
					return $this->check_while_locked( $package, $profile_id, $progress );
				},
				'Another package operation is in progress.',
				'The package operation lock could not be released.',
				'branch_check'
			);
		} catch ( Throwable $failure ) {
			$this->log_exception( 'repository branch check failed', $failure, $package, 'branch_check' );
			$result = 'unable_to_check';
		}
		// A ran_booster_activity_recorded listener runs after the check's result is settled, never inside its recording.
		return $began ? ActivityStore::announce_after(
			function () use ( $type, $package, $profile_id, $result, $profile_fingerprint, &$checked_at ): string {
				return $this->record_check( $type, $package, $profile_id, $result, $profile_fingerprint, $checked_at );
			}
		) : 'unable_to_check';
	}

	/**
	 * Probe the configured provider archive and optional subdirectory path while holding the updater lock.
	 *
	 * @return BranchCheckOutcome
	 */
	public function check_while_locked( Package $package, ?string $profile_id, ActivityProgress $progress ): string {
		try {
			$provider = $this->providers->get( (string) $package->get_provider_code() );
		} catch ( UnknownProvider ) {
			return 'provider_unavailable';
		} catch ( Throwable $failure ) {
			$this->log_exception( 'repository branch check provider lookup failed', $failure, $package, 'provider_lookup' );
			return 'unable_to_check';
		}

		$archive = null;
		$result  = 'unable_to_check';
		try {
			$repository = $package->get_repository()->reference;
			if ( ! $repository->private && null === $repository->credential_id ) {
				$credential_id = $provider instanceof RepositoryBrowser
					&& true === $provider->get_public_repository_browse_metadata()?->supports_provider_default_profile
						? $profile_id
						: null;

				$repository = new RepositoryReference(
					$repository->locator,
					$repository->provider_repository_id,
					false,
					$credential_id
				);
			}

			$archive      = $provider->prepare_archive( new ArchiveRequest( $repository, (string) $package->get_branch(), progress: $progress ) );
			$resolved_ref = $archive->get_resolved_ref();
			if ( '' !== trim( $resolved_ref )
				&& strlen( $resolved_ref ) <= 191
				&& ! preg_match( '/[\x00-\x1F\x7F]/', $resolved_ref )
			) {
				$subdirectory = $package->get_subdirectory();
				if ( is_string( $subdirectory ) && '' !== $subdirectory
					&& $provider instanceof RepositoryPathInspector
				) {
					try {
						$result = $provider->repository_path_exists( $repository, $resolved_ref, $subdirectory )
							? 'verified'
							: 'subdirectory_unavailable';
					} catch ( Throwable $failure ) {
						$this->log_exception( 'repository branch check subdirectory inspection failed', $failure, $package, 'subdirectory_check' );
						$result = 'subdirectory_unverified';
					}
				} elseif ( is_string( $subdirectory ) && '' !== $subdirectory ) {
					$result = 'subdirectory_deferred';
				} else {
					$result = 'verified';
				}
			}
		} catch ( Throwable $failure ) {
			$this->log_exception( 'repository branch check failed', $failure, $package, 'prepare_archive' );
			$result = RepositoryBranchCheckEvidenceStore::outcome_from_failure( ProviderFailure::from_throwable( $failure ) );
		} finally {
			if ( null !== $archive ) {
				try {
					$archive->cleanup();
				} catch ( Throwable $failure ) {
					$this->log_exception( 'repository branch check archive cleanup failed', $failure, $package, 'archive_cleanup' );
					$result = 'unable_to_check';
				}
			}
		}

		return $result;
	}

	/**
	 * Confirm repository: look the saved address up on the provider, with the access the branch check
	 * uses, and compare its ID with the saved one. Read-only: a package stays bound to the repository
	 * ID it was adopted with (AdoptionIdentity), so a different ID is reported, never recorded.
	 *
	 * @return array{outcome: 'current'|'renamed'|'different'|'unavailable', repository?: string, repository_id?: string}
	 */
	public function confirm_repository( Package $package ): array {
		$provider_code = (string) $package->get_provider_code();
		$request       = array(
			'provider'          => $provider_code,
			'repository'        => (string) $package->get_repository(),
			'credential_id'     => $package->get_credential_id(),
			'deployment_policy' => DeploymentPolicy::MANUAL->value,
		);
		try {
			$provider = $this->providers->get( $provider_code );
			$profile  = $package->is_private() || '' !== $package->get_credential_id() ? null : $this->effective_profile( $package );
			$trusted  = null !== $profile && $provider instanceof RepositoryBrowser
				&& true === $provider->get_public_repository_browse_metadata()?->supports_provider_default_profile
				? array( 'profile_id' => $profile )
				: null;
			$resolved = ( new PackageRepositoryRequestResolver( $this->providers ) )->resolve( $request, $trusted );
			$id       = (string) $resolved['provider_repository_id'];
			$locator  = (string) $resolved['repository'];
			$result   = match ( true ) {
				! hash_equals( (string) $package->get_provider_repository_id(), $id ) => array(
					'outcome'       => 'different',
					'repository'    => $locator,
					'repository_id' => $id,
				),
				WebhookReadiness::repository_key( $locator ) !== WebhookReadiness::repository_key( $request['repository'] ) => array(
					'outcome'    => 'renamed',
					'repository' => $locator,
				),
				default => array( 'outcome' => 'current' ),
			};
		} catch ( Throwable $failure ) {
			BoosterLogger::log_provider_failure(
				'repository identity confirmation failed',
				$failure,
				array(
					'operation' => 'repository_confirm',
					'provider'  => $provider_code,
					'step'      => 'repository_confirm',
				)
			);
			return array( 'outcome' => 'unavailable' );
		}
		BoosterLogger::log(
			'repository identity confirmed',
			array(
				'event'        => 'repository_identity_confirmed',
				'operation'    => 'repository_confirm',
				'outcome_code' => $result['outcome'],
				'package_slug' => (string) $package->get_slug(),
				'provider'     => $provider_code,
				'step'         => 'repository_confirm',
			)
		);

		return $result;
	}

	/**
	 * Returns the current non-secret access state for a one-time branch-check result.
	 */
	public function access_fingerprint( Package $package ): string {
		return $this->branch_check_evidence->profile_fingerprint_for( $package, $this->effective_profile( $package ) );
	}

	/**
	 * Combine stored branch-check evidence with the latest matching terminal branch-update attempt.
	 *
	 * @return array{
	 *   outcome?: StoredBranchCheckOutcome,
	 *   checked_at?: string,
	 *   update_attempt?: array{outcome: StoredBranchCheckOutcome, at: string}
	 * }|null
	 */
	public function evidence( string $type, Package $package ): ?array {
		$check   = $this->branch_check_evidence->find( $type, $package, $this->effective_profile( $package ) );
		$attempt = $this->latest_matching_update_attempt_evidence( $type, $package );
		if ( null === $check && null === $attempt ) {
			return null;
		}
		$evidence = $check ?? array();
		if ( null !== $attempt ) {
			$evidence['update_attempt'] = $attempt;
		}

		return $evidence;
	}

	/** Resolve the credential profile applied to a branch check, respecting secret authority for public lookup profiles. */
	public function effective_profile( Package $package ): ?string {
		if ( $package->is_private() || '' !== $package->get_credential_id() ) {
			return $package->get_credential_id();
		}
		// The default lookup profile is a saved credential: without secret authority, the check stays anonymous (#1329).
		return CredentialAuthority::held() ? $this->public_lookup_profiles->get( (string) $package->get_provider_code() ) : null;
	}

	/**
	 * @param BranchCheckOutcome $outcome
	 * @param string|null        $checked_at
	 * @return BranchCheckOutcome
	 */
	private function record_check(
		string $type,
		Package $package,
		?string $profile_id,
		string $outcome,
		string $profile_fingerprint,
		?string &$checked_at = null
	): string {
		try {
			$this->branch_check_evidence->record( $type, $package, $profile_id, $outcome, $profile_fingerprint );
			$exact_at = $this->branch_check_evidence->last_recorded_checked_at();
			if ( null !== $exact_at ) {
				$checked_at = $exact_at;
			}
		} catch ( Throwable $failure ) {
			$this->log_exception( 'repository branch check evidence recording failed', $failure, $package, 'record_evidence' );
			return 'unable_to_check';
		}

		return $outcome;
	}

	private function log_exception( string $message, Throwable $failure, Package $package, string $step ): void {
		BoosterLogger::log_provider_failure(
			$message,
			$failure,
			array_filter(
				array(
					'operation' => 'branch_check',
					'provider'  => (string) ( $package->get_provider_code() ?? '' ),
					'step'      => $step,
				)
			)
		);
	}

	/**
	 * The newest eligible terminal branch-update attempt matching this package's current repository,
	 * branch, credential, and credential-access generation, when its outcome describes repository or
	 * provider reachability.
	 *
	 * @return array{outcome: StoredBranchCheckOutcome, at: string}|null
	 */
	private function latest_matching_update_attempt_evidence( string $type, Package $package ): ?array {
		if ( null === $this->deployment_attempts || PackageSource::BRANCH !== $package->get_source() ) {
			return null;
		}
		$adoption_token = AdoptionIdentity::of( $package );
		$slug           = (string) $package->get_slug();
		if ( null === $adoption_token || '' === $slug ) {
			return null;
		}
		$provider_code       = (string) $package->get_provider_code();
		$provider_id         = (string) ( $package->get_provider_repository_id() ?? '' );
		$repository          = (string) $package->get_repository();
		$branch              = (string) $package->get_branch();
		$is_private          = (bool) $package->get_private();
		$credential_id       = '' === $package->get_credential_id() ? null : $package->get_credential_id();
		$uses_credential     = null !== $credential_id || $is_private;
		$current_generation  = $uses_credential ? $this->branch_check_evidence->current_generation() : null;
		$provider_missing    = ! isset( $this->providers->metadata()[ $provider_code ] );
		$utc                 = new DateTimeZone( 'UTC' );
		$page_size           = 20;
		$before_id           = null;
		$before_completed_at = null;
		$pages               = 0;

		while ( $pages < 5000 ) {
			++$pages;
			try {
				$attempts = $this->deployment_attempts->recent_terminal_package_attempts(
					$type,
					$slug,
					$adoption_token,
					$page_size,
					$before_id,
					RepositoryBranchCheckEvidenceStore::DEPLOYMENT_EVIDENCE_CODES,
					$before_completed_at
				);
			} catch ( Throwable ) {
				return null;
			}
			if ( array() === $attempts ) {
				return null;
			}

			foreach ( $attempts as $attempt ) {
				if ( ! $attempt->get_state()->is_terminal() ) {
					continue;
				}
				$data    = $attempt->safe_data();
				$request = $attempt->get_request();
				$code    = $data['outcome_code'];
				$at      = $data['finished_at'];
				if ( null === $code || null === $at
					|| 'update' !== $data['operation']
					|| PackageSource::BRANCH->value !== $data['package_source']
					|| null !== $request->selected_commit
					|| null !== $request->expected_identifier
					|| $provider_code !== $data['provider']
					|| $provider_id !== $data['provider_repository_id']
					|| $repository !== $request->repository
					|| $branch !== $request->configured_branch
					|| ( 'webhook' !== $data['source'] && $branch !== $data['requested_ref'] )
					|| $is_private !== $request->is_private
					|| $credential_id !== $request->credential_id ) {
					continue;
				}
				if ( null !== $current_generation ) {
					if ( $current_generation > 0 && $request->credential_generation !== $current_generation ) {
						continue;
					}
					if ( 0 === $current_generation && null !== $request->credential_generation && 0 !== $request->credential_generation ) {
						continue;
					}
				}
				if ( $provider_missing && DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE === $code ) {
					continue;
				}
				$outcome = RepositoryBranchCheckEvidenceStore::outcome_from_deployment_code( $code, $branch === $data['requested_ref'] );
				if ( null === $outcome ) {
					continue;
				}
				$parsed = 1 === preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $at )
					? DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $at, $utc )
					: false;
				if ( ! $parsed instanceof DateTimeImmutable || $parsed->format( 'Y-m-d H:i:s' ) !== $at ) {
					continue;
				}

				return array(
					'outcome' => $outcome,
					'at'      => $parsed->format( 'Y-m-d\TH:i:s\Z' ),
				);
			}

			$last_attempt        = $attempts[ count( $attempts ) - 1 ];
			$last_data           = $last_attempt->safe_data();
			$next_before_id      = $last_attempt->get_id();
			$next_before_at      = $last_data['finished_at'] ?? $last_data['created_at'];
			$cursor_did_not_move = null !== $before_id
				&& null !== $before_completed_at
				&& ( $next_before_at > $before_completed_at
					|| ( $next_before_at === $before_completed_at && $next_before_id >= $before_id ) );
			if ( count( $attempts ) < $page_size || $cursor_did_not_move ) {
				return null;
			}
			$before_id           = $next_before_id;
			$before_completed_at = $next_before_at;
		}

		return null;
	}
}
