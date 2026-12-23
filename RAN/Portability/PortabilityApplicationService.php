<?php
/**
 * Application service coordinating Transporter blueprint export, review, and apply workflows.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Portability;

use InvalidArgumentException;
use RAN\Activity\ActivityRequest;
use RAN\Activity\ActivityStore;
use RAN\AddOn\Portability\PortabilityApplyResult;
use RAN\AddOn\Portability\PortabilityCandidate;
use RAN\AddOn\Portability\PortabilityReviewResult;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\Deployment\DeploymentCheckFailure;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\PackageSourceGate;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Logging\BoosterLogger;
use RAN\Package;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Runtime\UnsupportedRuntimeException;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Theme;
use RAN\WordPress\ManagedReleaseStore;
use RuntimeException;
use Throwable;

/**
 * Canonical review and Apply behavior shared by Transporter adapters.
 *
 * @phpstan-import-type RequirementsReport from BlueprintRequirements
 */
final readonly class PortabilityApplicationService {

	public function __construct(
		private BlueprintReviewer $reviewer,
		private BlueprintRepositoryVerifier $verifier,
		private PackageOperationService $operations,
		private SecretsFile $secrets,
		private ?NativeReleaseTrackingFacade $release_tracking = null,
		private ManagedReleaseStore $release_store = new ManagedReleaseStore(),
		private ?NativeProspectiveReleaseFacade $prospective_releases = null,
		private ?ProviderRegistry $providers = null,
		private PublicRepositoryLookupProfileStore $public_lookup_profiles = new PublicRepositoryLookupProfileStore(),
		private RepositoryBranchCheckEvidenceStore $branch_check_evidence = new RepositoryBranchCheckEvidenceStore(),
		private ?ActivityStore $activity = null,
		private ?SecretsStorageProvisioner $secrets_storage = null
	) {
	}

	/**
	 * Applies one reviewed lookup decision on its own, never as a package outcome. The reviewed current profile must
	 * still be the target's, so a change between Review and Apply is refused rather than overwritten, and a refusal
	 * never invalidates. A stale review is refused before any import; a credential imported before a concurrent
	 * change is kept, as package Apply keeps one, so it is never deleted from under another request.
	 *
	 * @return array{status:string,message:string,credential_state:string}
	 * @throws InvalidArgumentException When the lookup decision references an invalid credential.
	 * @throws LocalSecretStoreUnavailable When credential import requires unavailable or unprovisionable encrypted storage.
	 */
	public function apply_public_lookup( PackageBlueprint $blueprint, int $ordinal, BlueprintCredentialAction $action, ?string $target_id, string $expected_current_id ): array {
		$credential = $blueprint->credentials[ $ordinal ] ?? null;
		if ( ! $credential instanceof BlueprintCredential || ! $credential->public_lookup ) {
			throw new InvalidArgumentException( 'The public lookup decision is invalid.' );
		}
		try {
			$browser = $this->providers?->get( $credential->provider );
		} catch ( Throwable ) {
			$browser = null;
		}
		if ( ! $browser instanceof RepositoryBrowser || true !== $browser->get_public_repository_browse_metadata()?->supports_provider_default_profile ) {
			return $this->result( 'provider_unavailable', __( 'Public repository lookup is unavailable for this Git provider on this site.', 'ran-booster' ) );
		}
		$changed = $this->result( 'changed', __( 'Public repository lookup changed on this site. Review the Blueprint again.', 'ran-booster' ) );
		$current = $this->public_lookup_profiles->get_fresh( $credential->provider ) ?? '';
		if ( ! hash_equals( $expected_current_id, $current ) ) {
			return $changed;
		}
		if ( BlueprintCredentialAction::IMPORT === $action ) {
			$this->assert_local_secret_store_ready( provision: true );
			$profile_id = $this->secrets->import_credentials_if_absent( $blueprint, $credential )[0] ?? throw new InvalidArgumentException();
		} elseif ( BlueprintCredentialAction::TARGET === $action && null !== $target_id && $this->accepts_lookup_profile( $credential->provider, $target_id ) ) {
			$profile_id = $target_id;
		} elseif ( BlueprintCredentialAction::TARGET === $action ) {
			return $this->result( 'failed', __( 'The saved credential is no longer available. Review the Blueprint again.', 'ran-booster' ) );
		} else {
			$profile_id = $current;
		}
		if ( $profile_id === $current ) {
			if ( ! hash_equals( $current, $this->public_lookup_profiles->get_fresh( $credential->provider ) ?? '' ) ) {
				return $changed;
			}
			// An explicit retry repeats the invalidation, recovering one that failed after an earlier save.
			$this->invalidate_public_checks( $credential->provider );
			return $this->result( 'unchanged', __( 'Public repository lookup already uses this credential.', 'ran-booster' ) );
		}
		if ( ! $this->public_lookup_profiles->set_if_current( $credential->provider, $profile_id, $current ) ) {
			return $changed;
		}
		// Invalidate once the save commits: a check begun before it carries the old generation, and one begun between
		// the two is only invalidated early. The save stands even if this fails.
		$this->invalidate_public_checks( $credential->provider );

		return '' === $current
			? $this->result( 'lookup_set', __( 'Public repository lookup now uses this credential.', 'ran-booster' ) )
			: $this->result( 'lookup_replaced', __( 'Public repository lookup credential replaced.', 'ran-booster' ) );
	}

	private function invalidate_public_checks( string $provider ): void {
		try {
			$this->branch_check_evidence->bump_provider_generation( $provider );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception( 'Blueprint lookup check invalidation failed.', $failure, self::lookup_log_context( $provider ) );
		}
	}

	/** @return array{operation:string,step:string,provider:string} */
	private static function lookup_log_context( string $provider ): array {
		return array(
			'operation' => 'portability_apply',
			'step'      => 'public_lookup',
			'provider'  => $provider,
		);
	}

	/** Whether the current provider policy still accepts this saved credential, as a lookup choice or target. */
	public function accepts_lookup_profile( string $provider, string $profile_id ): bool {
		try {
			return 1 === preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/', $profile_id ) && $this->secrets->has_available_credential( $provider, $profile_id );
		} catch ( Throwable ) {
			return false;
		}
	}

	/** @return array{state:string,current:?array<string,mixed>,requested:array<string,mixed>,differences:list<string>,requested_selection:?array<string,mixed>,installed_equality:string,source_access:string,package_inspection:string} */
	public function compare_local( BlueprintPackage $package ): array {
		return $this->reviewer->compare_local( $package );
	}

	/**
	 * Reads locally installed package name and Update URI header for adoption review transparency.
	 *
	 * @return array{name:string,update_uri:string}|null
	 */
	public function installed_package_identity( BlueprintPackage $package ): ?array {
		return $this->reviewer->installed_package_identity( $package );
	}

	/** Returns the active provider's canonical HTTPS repository base URL when registered. */
	public function provider_repository_url_base( string $provider ): ?string {
		return $this->verifier->repository_url_base( $provider );
	}

	/** Resolve a repository's canonical HTTPS web URL respecting RepositoryWebUrlResolver with no fallback. */
	public function resolve_provider_repository_web_url(
		string $provider,
		string $locator,
		string $provider_repository_id = '',
		?string $credential_id = null
	): ?string {
		return $this->verifier->resolve_repository_web_url( $provider, $locator, $provider_repository_id, $credential_id );
	}

	/** @return array{requirements:RequirementsReport,repository_conflicts:array<int,true>} */
	public function local_report( PackageBlueprint $blueprint ): array {
		return array(
			'requirements'         => ( new BlueprintRequirements() )->assess( $blueprint ),
			'repository_conflicts' => $this->reviewer->repository_conflicts( $blueprint ),
		);
	}

	/**
	 * Orders Blueprint row indices for sequential Apply so parent themes in the same Blueprint
	 * are applied before their child themes while preserving relative order for independent
	 * packages and terminating deterministically on dependency cycles.
	 *
	 * @param list<int>|null $selected_rows Optional subset of Blueprint row indices; null orders all rows.
	 * @return list<int>
	 */
	public static function apply_order( PackageBlueprint $blueprint, ?array $selected_rows = null ): array {
		$rows = null === $selected_rows
			? array_keys( $blueprint->packages )
			: array_values( array_unique( array_filter( $selected_rows, static fn ( int $row ): bool => isset( $blueprint->packages[ $row ] ) ) ) );
		if ( count( $rows ) < 2 ) {
			return $rows;
		}

		$theme_rows = array();
		foreach ( $rows as $row ) {
			$package = $blueprint->packages[ $row ];
			if ( 'theme' === $package->type ) {
				$theme_rows[ $package->identifier ] = $row;
			}
		}
		if ( count( $theme_rows ) < 2 ) {
			return $rows;
		}

		$in_degree = array_fill_keys( $rows, 0 );
		$children  = array_fill_keys( $rows, array() );
		foreach ( $rows as $row ) {
			$package      = $blueprint->packages[ $row ];
			$declarations = is_array( $package->requirements['declarations'] ?? null ) ? $package->requirements['declarations'] : array();
			$parent       = 'theme' === $package->type && is_string( $declarations['parent_theme'] ?? null ) ? $declarations['parent_theme'] : null;
			if ( null !== $parent && isset( $theme_rows[ $parent ] ) && $theme_rows[ $parent ] !== $row ) {
				$children[ $theme_rows[ $parent ] ][] = $row;
				++$in_degree[ $row ];
			}
		}

		$ordered   = array();
		$emitted   = array();
		$remaining = count( $rows );
		while ( $remaining > 0 ) {
			$next = null;
			foreach ( $rows as $row ) {
				if ( ! isset( $emitted[ $row ] ) && 0 === $in_degree[ $row ] ) {
					$next = $row;
					break;
				}
			}
			if ( null === $next ) {
				foreach ( $rows as $row ) {
					if ( ! isset( $emitted[ $row ] ) ) {
						$ordered[] = $row;
					}
				}
				break;
			}
			$ordered[]        = $next;
			$emitted[ $next ] = true;
			--$remaining;
			foreach ( $children[ $next ] as $child_row ) {
				--$in_degree[ $child_row ];
			}
		}

		return $ordered;
	}

	/**
	 * Reviews every Blueprint package against live local and provider state without writing to storage or wp-config.php.
	 *
	 * Verification rotates from `$start_row` and returns canonical Blueprint-order items; when the preview budget runs
	 * out, `$next_start_row` points to the first unchecked row after `$start_row` so repeated reviews reach the tail.
	 *
	 * @param array<int, array{action:BlueprintCredentialAction,target_id:?string}> $credential_decisions
	 * @param array<int, string> $target_credential_ids
	 * @return list<BlueprintPlanItem>
	 */
	public function review(
		PackageBlueprint $blueprint,
		array $credential_decisions = array(),
		array $target_credential_ids = array(),
		int $start_row = 0,
		?int &$next_start_row = null
	): array {
		$items          = $this->reviewer->review( $blueprint );
		$count          = count( $items );
		$verified       = array();
		$verifier       = $this->verifier->for_preview();
		$storage_ready  = null;
		$next_start_row = null;
		$start          = $count > 0 && $start_row > 0 && $start_row < $count ? $start_row : 0;

		for ( $offset = 0; $offset < $count; ++$offset ) {
			$index = ( $start + $offset ) % $count;
			$item  = $items[ $index ];
			if ( ! $this->selected_operation_supported( $item ) ) {
				$verified[ $index ] = new BlueprintPlanItem( $item->package, TargetPackageAction::BLOCKED, TargetPackageReason::UNSUPPORTED_BLUEPRINT_OPERATION );
				continue;
			}
			$ordinal    = null;
			$credential = $this->credential_for( $blueprint, $item, $ordinal );
			$decision   = null === $ordinal ? null : ( $credential_decisions[ $ordinal ] ?? null );
			$action     = $decision['action'] ?? null;
			if ( BlueprintCredentialAction::IMPORT === $action && $this->can_import_credential( $item ) ) {
				$storage_ready ??= $this->credential_storage_ready();
				if ( ! $storage_ready ) {
					$verified[ $index ] = new BlueprintPlanItem(
						$item->package,
						TargetPackageAction::BLOCKED,
						TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE
					);
					continue;
				}
			}
			$verified[ $index ] = $verifier->verify(
				$item,
				$credential,
				$action,
				$decision['target_id'] ?? ( null === $credential ? ( $target_credential_ids[ $index ] ?? null ) : null ),
				$repository_private,
				TargetPackageAction::INSTALL === $item->action && null !== $item->package->release_configuration
					? fn ( BlueprintPlanItem $verified_item, ?string $credential_id ): BlueprintPlanItem => $this->review_release_install( $verified_item, $credential_id )
					: null
			);
			if ( null === $next_start_row
				&& TargetPackageReason::PREVIEW_BUDGET_EXHAUSTED === $verified[ $index ]->reason
				&& ( $offset > 0 || 1 === $count ) ) {
				$next_start_row = $index;
			}
		}

		ksort( $verified );

		return array_values( $verified );
	}

	/** Runs only for a repository-verified Release INSTALL preview. */
	private function review_release_install( BlueprintPlanItem $item, ?string $credential_id ): BlueprintPlanItem {
		$configuration = $item->package->release_configuration;
		if ( TargetPackageAction::INSTALL !== $item->action || null === $configuration ) {
			return $item;
		}
		if ( null === $this->prospective_releases ) {
			return new BlueprintPlanItem( $item->package, TargetPackageAction::BLOCKED, TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE );
		}
		$channel = $configuration->channel();
		if ( ! in_array( $channel, array( 'stable', 'prerelease' ), true ) ) {
			return new BlueprintPlanItem( $item->package, TargetPackageAction::BLOCKED, TargetPackageReason::RELEASE_UNAVAILABLE );
		}
		try {
			$list = $this->prospective_releases->list_candidates_for_repository(
				$item->package->type,
				$item->package->provider,
				$item->package->repository,
				$channel,
				$credential_id,
				$item->package->provider_repository_id
			);
		} catch ( Throwable ) {
			return new BlueprintPlanItem( $item->package, TargetPackageAction::BLOCKED, TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE );
		}
		if ( ! $list->successful() ) {
			return new BlueprintPlanItem( $item->package, TargetPackageAction::BLOCKED, 'unsupported_provider' === $list->code() ? TargetPackageReason::UNSUPPORTED_BLUEPRINT_OPERATION : ( 'no_releases' === $list->code() ? TargetPackageReason::RELEASE_UNAVAILABLE : TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE ) );
		}
		$candidates = $list->data()['candidates'] ?? null;
		if ( ! is_array( $candidates ) || count( $candidates ) > 8 || ! isset( $candidates[0] ) || ! is_array( $candidates[0] )
			|| ! is_string( $candidates[0]['release_id'] ?? null ) || ! is_string( $candidates[0]['tag'] ?? null ) || ! is_string( $candidates[0]['version'] ?? null ) ) {
			return new BlueprintPlanItem( $item->package, TargetPackageAction::BLOCKED, TargetPackageReason::RELEASE_UNAVAILABLE );
		}
		$candidate = $candidates[0];
		try {
			$inspection = $this->prospective_releases->inspect_for_repository(
				$item->package->type,
				$item->package->provider,
				$item->package->repository,
				$candidate['release_id'],
				$candidate['tag'],
				$channel,
				$credential_id,
				$item->package->provider_repository_id
			);
		} catch ( Throwable ) {
			return new BlueprintPlanItem( $item->package, TargetPackageAction::BLOCKED, TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE );
		}
		if ( ! $inspection->successful() ) {
			return new BlueprintPlanItem( $item->package, TargetPackageAction::BLOCKED, 'unsupported_provider' === $inspection->code() ? TargetPackageReason::UNSUPPORTED_BLUEPRINT_OPERATION : ( in_array( $inspection->code(), array( 'no_releases', 'release_unavailable', 'release_invalid' ), true ) ? TargetPackageReason::RELEASE_UNAVAILABLE : TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE ) );
		}
		$data = $inspection->data();
		if ( ! is_string( $data['release_id'] ?? null ) || ! hash_equals( $candidate['release_id'], $data['release_id'] )
			|| ! is_string( $data['tag'] ?? null ) || ! hash_equals( $candidate['tag'], $data['tag'] )
			|| ! is_string( $data['version'] ?? null ) || ! hash_equals( $candidate['version'], $data['version'] )
			|| ! is_string( $data['channel'] ?? null ) || ! hash_equals( $channel, $data['channel'] )
			|| ! is_string( $data['package_root'] ?? null ) || ! hash_equals( $configuration->package_root(), $data['package_root'] )
			|| ! is_string( $data['main_file'] ?? null ) || ! hash_equals( $configuration->metadata_file(), $data['main_file'] )
			|| ! is_string( $data['fingerprint'] ?? null ) ) {
			return new BlueprintPlanItem( $item->package, TargetPackageAction::BLOCKED, TargetPackageReason::RELEASE_UNAVAILABLE );
		}
		return new BlueprintPlanItem(
			$item->package,
			$item->action,
			$item->reason,
			array(
				'release_id'   => $candidate['release_id'],
				'tag'          => $candidate['tag'],
				'version'      => $candidate['version'],
				'channel'      => $channel,
				'fingerprint'  => $data['fingerprint'],
				'package_root' => $configuration->package_root(),
				'main_file'    => $configuration->metadata_file(),
			),
			$item->verified_repository,
			$item->verified_web_url
		);
	}

	public function review_candidate( PortabilityCandidate $candidate ): PortabilityReviewResult {
		return $this->candidate_context( $candidate )['review'];
	}

	public function apply_candidate(
		PortabilityCandidate $candidate,
		string $expected_fingerprint
	): PortabilityApplyResult {
		$context = $this->candidate_context( $candidate );
		$review  = $context['review'];
		// Conflicting plugin, paused source, or occupied lock since review: report directly rather than asking for a review that would repeat it.
		if ( PortabilityReviewResult::BLOCKED === $review->action
			&& in_array( $review->reason, array( 'forbidden', TargetPackageReason::LOCK_UNAVAILABLE->value, TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE->value ), true ) ) {
			return new PortabilityApplyResult( PortabilityApplyResult::BLOCKED, $review->reason, $review->message, false );
		}
		if ( ! hash_equals( $review->fingerprint, $expected_fingerprint ) ) {
			$this->record_apply_activity( $candidate->provider_code, $candidate->type, $candidate->identifier, 'rejected', 'review_changed', __( 'The package changed since review.', 'ran-booster' ) );
			return new PortabilityApplyResult(
				PortabilityApplyResult::BLOCKED,
				'review_changed',
				__( 'The package changed since review. Review it again before applying.', 'ran-booster' ),
				false
			);
		}
		if ( PortabilityReviewResult::MANAGED === $review->action ) {
			return new PortabilityApplyResult(
				PortabilityApplyResult::UNCHANGED,
				TargetPackageReason::ALREADY_MANAGED->value,
				__( 'This package is already managed with the exact disabled configuration.', 'ran-booster' ),
				true
			);
		}
		if ( PortabilityReviewResult::ADOPT !== $review->action
			|| ! $context['package'] instanceof BlueprintPackage
			|| ! is_bool( $context['private'] ) ) {
			$this->record_apply_activity( $candidate->provider_code, $candidate->type, $candidate->identifier, 'rejected', 'apply_rejected', __( 'The package could not be connected.', 'ran-booster' ) );
			return new PortabilityApplyResult(
				PortabilityApplyResult::BLOCKED,
				$review->reason,
				$review->message,
				false
			);
		}

		$package        = $context['package'];
		$blueprint      = new PackageBlueprint( array( $package ) );
		$item           = new BlueprintPlanItem( $package, TargetPackageAction::ADOPT, TargetPackageReason::NONE );
		$failure_reason = null;
		$result         = $this->apply_item(
			$blueprint,
			$item,
			null,
			null === $candidate->credential_id ? null : 'target',
			$candidate->credential_id,
			$context['private'],
			$failure_reason
		);
		if ( 'adopted' !== $result['status'] ) {
			return new PortabilityApplyResult(
				PortabilityApplyResult::FAILED,
				$failure_reason ?? 'unexpected_failure',
				$result['message'],
				false
			);
		}

		return new PortabilityApplyResult(
			PortabilityApplyResult::ADOPTED,
			TargetPackageReason::NONE->value,
			$result['message'],
			true
		);
	}

	/**
	 * Re-verifies and applies one reviewed Blueprint package row, provisioning default credential storage on first import write.
	 *
	 * @param array<int, array{action:BlueprintCredentialAction,target_id:?string}> $credential_decisions
	 * @param array<array-key,mixed>|null $selected_rows Untrusted request selection, validated before local reads.
	 * @param array{release_id:string,tag:string,version:string,channel:string,fingerprint:string,package_root:string,main_file:string}|null $release_review
	 * @return array{status:string,message:string,credential_state:string}
	 * @throws InvalidArgumentException When the row index or selected rows are invalid.
	 * @throws LocalSecretStoreUnavailable When credential import requires unavailable or unprovisionable encrypted storage.
	 * @throws Throwable When local storage reads, repository verification, or package operations fail.
	 */
	public function apply(
		PackageBlueprint $blueprint,
		int $row,
		?string $expected_action,
		array $credential_decisions,
		?string $target_credential_id,
		bool $adopt,
		bool $can_install,
		?array $selected_rows,
		?array $release_review = null,
		?bool $can_adopt = null
	): array {
		$package = $blueprint->packages[ $row ] ?? null;
		if ( ! $package instanceof BlueprintPackage ) {
			throw new InvalidArgumentException();
		}
		$selected_rows ??= array( $row );
		if ( ! array_is_list( $selected_rows ) || array() === $selected_rows
			|| count( $selected_rows ) > PackageBlueprint::MAX_PACKAGES || ! in_array( $row, $selected_rows, true ) ) {
			throw new InvalidArgumentException( 'The selected package rows are invalid.' );
		}
		$selected = array();
		foreach ( $selected_rows as $selected_row ) {
			if ( ! is_int( $selected_row ) || isset( $selected[ $selected_row ] ) || ! isset( $blueprint->packages[ $selected_row ] ) ) {
				throw new InvalidArgumentException( 'The selected package rows are invalid.' );
			}
			$selected[ $selected_row ] = $blueprint->packages[ $selected_row ];
		}
		if ( array() !== $this->reviewer->repository_conflicts( new PackageBlueprint( array_values( $selected ) ) ) ) {
			return $this->result( 'skipped', __( 'The selected packages conflict: a repository can supply multiple branch packages or one release package, but not both. Select a compatible subset and review again.', 'ran-booster' ) );
		}
		$can_adopt_package = $can_install && ( $can_adopt ?? $can_install );
		try {
			$item = $this->reviewer->review_package( $package );
		} catch ( Throwable $failure ) {
			$can_apply_expected = TargetPackageAction::ADOPT->value === $expected_action ? $can_adopt_package : $can_install;
			if ( $can_apply_expected || $this->can_attempt_credential_only_import( $blueprint, $package, $expected_action, $credential_decisions ) ) {
				$this->record_package_apply_activity( $package, 'failed', 'apply_failed', __( 'Booster could not read local package state for this package.', 'ran-booster' ) );
			}
			throw $failure;
		}
		if ( TargetPackageReason::UNSUPPORTED_BLUEPRINT_OPERATION === $item->reason || ! $this->selected_operation_supported( $item ) ) {
			return $this->result( 'skipped', TargetPackageReason::UNSUPPORTED_BLUEPRINT_OPERATION->message() );
		}
		$release_install = TargetPackageAction::INSTALL === $item->action && null !== $package->release_configuration;
		if ( $release_install ) {
			if ( null === $release_review ) {
				return $this->result( 'skipped', TargetPackageReason::RELEASE_REVIEW_CHANGED->message() );
			}
			try {
				new BlueprintPlanItem( $package, TargetPackageAction::INSTALL, TargetPackageReason::NONE, $release_review );
			} catch ( InvalidArgumentException ) {
				return $this->result( 'skipped', TargetPackageReason::RELEASE_REVIEW_CHANGED->message() );
			}
		}
		$ordinal              = null;
		$credential           = $this->credential_for( $blueprint, $item, $ordinal );
		$decision             = null === $ordinal ? null : ( $credential_decisions[ $ordinal ] ?? null );
		$credential_action    = $decision['action'] ?? null;
		$target_credential_id = $decision['target_id'] ?? ( null === $credential ? $target_credential_id : null );
		if ( $expected_action !== $item->action->value ) {
			return $this->result( 'skipped', __( 'This package changed since review. Review it again before applying.', 'ran-booster' ) );
		}
		if ( null !== $credential && ( null === $credential_action || BlueprintCredentialAction::LEAVE === $credential_action ) ) {
			return $this->result( 'skipped', __( 'This package was left unchanged by the repository credential decision.', 'ran-booster' ) );
		}
		$credential_only = TargetPackageAction::MANAGED === $item->action
			&& null !== $credential
			&& BlueprintCredentialAction::IMPORT === $credential_action;
		$can_apply       = TargetPackageAction::ADOPT === $item->action ? $can_adopt_package : $can_install;
		if ( ! $credential_only && ! $can_apply ) {
			return $this->result( 'failed', __( 'You do not have permission to apply this package type.', 'ran-booster' ) );
		}
		if ( TargetPackageAction::ADOPT === $item->action && ! $adopt ) {
			return $this->result( 'skipped', __( 'This installed package was not selected to connect.', 'ran-booster' ) );
		}
		if ( BlueprintCredentialAction::IMPORT === $credential_action && ! $release_install ) {
			// Fail fast before provider verification when storage is unavailable and cannot auto-provision; defer writes until verification passes.
			$this->assert_local_secret_store_ready_for_package( $package, provision: false );
		}
		$repository_private = null;
		try {
			$item = $this->verifier->verify(
				$item,
				$credential,
				$credential_action,
				$target_credential_id,
				$repository_private,
				$release_install ? function ( BlueprintPlanItem $verified, ?string $credential_id ) use ( $release_review ): BlueprintPlanItem {
					$reviewed = $this->review_release_install( $verified, $credential_id );
					return $release_review === $reviewed->release_review
						? $reviewed
						: new BlueprintPlanItem( $verified->package, TargetPackageAction::BLOCKED, TargetPackageReason::RELEASE_REVIEW_CHANGED );
				} : null
			);
		} catch ( Throwable $failure ) {
			$this->record_package_apply_activity( $package, 'failed', 'apply_failed', __( 'Booster could not verify repository access for this package.', 'ran-booster' ) );
			throw $failure;
		}
		if ( TargetPackageReason::RELEASE_REVIEW_CHANGED === $item->reason ) {
			return $this->result( 'skipped', TargetPackageReason::RELEASE_REVIEW_CHANGED->message() );
		}
		if ( $expected_action !== $item->action->value ) {
			return $this->result(
				'skipped',
				__( 'This package changed since review. Review it again before applying.', 'ran-booster' ),
				null !== $credential && in_array( $credential_action, array( BlueprintCredentialAction::IMPORT, BlueprintCredentialAction::TARGET ), true ) ? 'unavailable' : 'none'
			);
		}
		if ( $release_install && TargetPackageAction::INSTALL === $item->action ) {
			$managed = null;
			try {
				$fresh = $this->reviewer->review_package( $package, $managed );
			} catch ( Throwable $failure ) {
				$this->record_package_apply_activity( $package, 'failed', 'apply_failed', __( 'Booster could not verify local package state for this package.', 'ran-booster' ) );
				throw $failure;
			}
			if ( TargetPackageAction::INSTALL !== $fresh->action ) {
				return $this->result( 'skipped', __( 'This package appeared on the target during review. Review it again before making any change.', 'ran-booster' ) );
			}
		}

		$source = $credential_action->value ?? ( null !== $target_credential_id && '' !== $target_credential_id ? 'target' : null );

		return $this->apply_item( $blueprint, $item, $credential, $source, $target_credential_id, $repository_private );
	}

	/** @return array{status:string,message:string,credential_state:string} */
	private function apply_item(
		PackageBlueprint $blueprint,
		BlueprintPlanItem $item,
		#[\SensitiveParameter] ?BlueprintCredential $credential,
		?string $source,
		?string $target_credential_id,
		?bool $repository_private,
		?string &$failure_reason = null
	): array {
		$failure_reason = null;
		if ( TargetPackageAction::MANAGED === $item->action ) {
			if ( 'import' !== $source || null === $credential || ! is_bool( $repository_private ) ) {
				return $this->result( 'unchanged', __( 'This package is already managed.', 'ran-booster' ) );
			}

			try {
				$this->credential_id( $blueprint, $item->package, $credential, $source, $target_credential_id );

				return $this->result(
					'credential_available',
					__( 'The repository credential is available on this site. The managed package settings were not changed.', 'ran-booster' ),
					'transferred_available'
				);
			} catch ( LocalSecretStoreUnavailable $failure ) {
				throw $failure;
			} catch ( Throwable $failure ) {
				$this->record_package_apply_activity(
					$item->package,
					'failed',
					'credential_import_failed',
					__( 'Booster could not import the repository credential for this package.', 'ran-booster' )
				);
				return $this->result(
					'failed',
					__( 'Booster could not import this repository credential. Review again and check repository access.', 'ran-booster' ),
					'unavailable'
				);
			}
		}
		if ( ! $this->is_actionable( $item ) ) {
			return $this->result( 'skipped', __( 'This package changed or cannot be applied. Review it again.', 'ran-booster' ) );
		}
		if ( self::paused( $item->package ) ) {
			return $this->result( 'skipped', __( 'Updates are paused by a site setting.', 'ran-booster' ) );
		}
		$credential_state      = in_array( $source, array( 'import', 'target' ), true ) ? 'unavailable' : 'none';
		$delegated             = false;
		$verification_recorded = false;
		$step                  = 'credential';
		try {
			$credential_id    = $this->credential_id( $blueprint, $item->package, $credential, $source, $target_credential_id );
			$credential_state = 'import' === $source ? 'transferred_available' : ( 'target' === $source ? 'target_selected' : 'none' );
			$step             = 'verify_private';
			if ( null === $repository_private ) {
				throw new InvalidArgumentException();
			}
			if ( TargetPackageAction::INSTALL === $item->action && null !== $item->package->release_configuration ) {
				$delegated = true;
				return $this->install_release( $item, $credential_id, $repository_private, $credential_state, $verification_recorded );
			}
			$step      = 'prepare';
			$operation = $this->package_operation( $item, $credential_id, $repository_private );
			if ( null !== $item->package->release_configuration ) {
				if ( null === $this->release_tracking ) {
					$step = 'release_adoption_unavailable';
					throw new InvalidArgumentException( 'Published release adoption is unavailable.' );
				}
				$delegated = true;
				$result    = $this->adopt_release( $operation, $item );
			} else {
				$delegated = true;
				$result    = $this->operations->execute( $operation );
			}
			if ( TargetPackageAction::ADOPT === $item->action ) {
				if ( DeploymentOutcome::CODE_LOCK_UNAVAILABLE === ( $result['outcome_code'] ?? null ) ) {
					$failure_reason = TargetPackageReason::LOCK_UNAVAILABLE->value;
					return $this->result( 'failed', TargetPackageReason::LOCK_UNAVAILABLE->message(), $credential_state );
				}
				if ( 'uncertain' === ( $result['status'] ?? null ) ) {
					return $this->result( 'failed', __( 'Booster could not confirm whether the release was connected. Review again before making another change.', 'ran-booster' ), $credential_state );
				}
				$this->assert_disabled_result_or_record( $result, $item->package, $credential_id, $repository_private, $verification_recorded );

				return $this->result( 'adopted', __( 'Connected: deployment disabled', 'ran-booster' ), $credential_state );
			}
			if ( 'succeeded' === ( $result['status'] ?? null ) ) {
				$this->assert_disabled_result_or_record( $result, $item->package, $credential_id, $repository_private, $verification_recorded );
			} else {
				$this->record_uncorrelated_deployment_failure( $item->package, $result );
			}

			return $this->deployment_result( $result ) + array( 'credential_state' => $credential_state );
		} catch ( LocalSecretStoreUnavailable $failure ) {
			throw $failure;
		} catch ( Throwable $failure ) {
			if ( ! $verification_recorded ) {
				$this->record_apply_exception( $item, $failure, $delegated, $step );
			}
			if ( $this->is_updater_lock_contention( $failure ) ) {
				$failure_reason = TargetPackageReason::LOCK_UNAVAILABLE->value;
				return $this->result( 'failed', TargetPackageReason::LOCK_UNAVAILABLE->message(), $credential_state );
			}
			if ( null === $credential ) {
				throw $failure;
			}
			return $this->result(
				'failed',
				__( 'Booster could not apply this package. Review again and check repository access.', 'ran-booster' ),
				$credential_state
			);
		}
	}

	private function is_updater_lock_contention( Throwable $failure ): bool {
		if ( $failure instanceof DeploymentCheckFailure ) {
			return DeploymentOutcome::CODE_LOCK_UNAVAILABLE === $failure->outcome_code;
		}
		if ( ! $failure instanceof RuntimeException ) {
			return false;
		}
		$previous = $failure->getPrevious();
		if ( $previous instanceof DeploymentStorageFailure ) {
			return false;
		}

		return 'Another package operation is in progress.' === $failure->getMessage()
			|| 'The WordPress updater is already running.' === $failure->getMessage()
			|| ( $previous instanceof RuntimeException
				&& in_array(
					$previous->getMessage(),
					array( 'The WordPress updater is already running.', 'WordPress updater is already running.' ),
					true
				) );
	}

	private static function paused( BlueprintPackage $package ): bool {
		$release = $package->release_configuration;
		return PackageSourceGate::pauses( null === $release ? PackageSource::BRANCH : PackageSource::RELEASE_ASSET );
	}

	/** @return array{status:string,message:string,credential_state:string} */
	private function install_release(
		BlueprintPlanItem $item,
		?string $credential_id,
		bool $repository_private,
		string $credential_state,
		bool &$verification_recorded = false
	): array {
		if ( null === $this->prospective_releases || null === $item->release_review ) {
			$this->record_package_apply_activity( $item->package, 'failed', 'release_install_unavailable', __( 'Published release installation is unavailable for this package.', 'ran-booster' ) );
			return $this->result( 'failed', __( 'Booster could not install the reviewed release. Review again.', 'ran-booster' ), $credential_state );
		}
		$review  = $item->release_review;
		$channel = $review['channel'];
		if ( ! in_array( $channel, array( 'stable', 'prerelease' ), true ) ) {
			$this->record_package_apply_activity( $item->package, 'rejected', 'release_invalid', __( 'The reviewed release candidate is no longer valid.', 'ran-booster' ) );
			return $this->result( 'failed', __( 'The reviewed release candidate is no longer valid. Review again before making another change.', 'ran-booster' ), $credential_state );
		}
		try {
			$result = $this->prospective_releases->install_for_repository(
				$item->package->type,
				$item->package->provider,
				$item->package->repository,
				$review['release_id'],
				$review['tag'],
				$review['fingerprint'],
				$channel,
				$credential_id,
				$item->package->provider_repository_id,
				$item->package->identifier,
				DeploymentPolicy::DISABLED
			);
		} catch ( Throwable ) {
			$this->record_package_apply_activity( $item->package, 'failed', 'install_failed', __( 'Booster could not install the reviewed release.', 'ran-booster' ) );
			return $this->result( 'failed', __( 'Booster could not install the reviewed release. Review again.', 'ran-booster' ), $credential_state );
		}
		if ( ! $result->successful() ) {
			$code = $result->code();
			if ( in_array( $code, array( 'unsupported_provider', 'forbidden', 'unsupported_runtime' ), true ) ) {
				$this->record_package_apply_activity(
					$item->package,
					'rejected',
					'unsupported_provider' === $code ? 'unsupported_provider' : 'install_rejected',
					__( 'The reviewed release could not be installed for this package.', 'ran-booster' )
				);
			}
			$message = match ( $code ) {
				'installed_but_unmanaged' => __( 'The release files may have been installed, but Booster management was not established. Review again before making another change.', 'ran-booster' ),
				'management_state_uncertain' => __( 'Booster could not determine the release management state. Review again before making another change.', 'ran-booster' ),
				'installation_cleanup_failed' => __( 'Booster could not confirm cleanup after installing the reviewed release. Review again before making another change.', 'ran-booster' ),
				'package_already_exists' => __( 'The target package appeared during installation, so Booster refused to manage it. Review again before making another change.', 'ran-booster' ),
				'release_repository_conflict' => __( 'The target has a conflicting managed package source, so Booster refused installation. Review again before making another change.', 'ran-booster' ),
				'operation_in_progress' => __( 'Another deployment is still running or needs attention. No package was installed. Apply again when it has finished.', 'ran-booster' ),
				DeploymentOutcome::CODE_SOURCE_PAUSED => __( 'Updates are paused by a site setting.', 'ran-booster' ),
				'release_invalid', 'release_changed', 'package_identity_mismatch' => __( 'The reviewed release candidate is no longer valid. Review again before making another change.', 'ran-booster' ),
				default => __( 'Booster could not confirm installation of the reviewed release. Review again before making another change.', 'ran-booster' ),
			};
			return $this->result( DeploymentOutcome::CODE_SOURCE_PAUSED === $code ? 'skipped' : 'failed', $message, $credential_state );
		}
		$managed = null;
		try {
			$this->reviewer->review_package( $item->package, $managed );
			$verified = $managed instanceof Package && $this->target_verified( $managed, $item->package, $credential_id, $repository_private );
		} catch ( Throwable $failure ) {
			$verification_recorded = true;
			$this->record_verification_unconfirmed( $item->package );
			throw $failure;
		}
		if ( ! $verified ) {
			$this->record_verification_unconfirmed( $item->package );
			return $this->result( 'failed', __( 'Booster could not confirm installation of the reviewed release. Review again before making another change.', 'ran-booster' ), $credential_state );
		}
		return $this->result( 'installed', __( 'Package installed and managed by Booster with deployment disabled. Re-enable deployment deliberately when this site is ready.', 'ran-booster' ), $credential_state );
	}

	/** @return array{status: string, package: Package} */
	private function adopt_release( PackageOperation $operation, BlueprintPlanItem $item ): array {
		$package = $item->package;
		if ( null === $this->release_tracking || null === $package->release_configuration ) {
			throw new InvalidArgumentException( 'Published release adoption is unavailable.' );
		}

		return $this->operations->adopt_release(
			$operation,
			$package->release_configuration,
			function ( Package $installed ) use ( $item, $package ): bool {
				$ready = $this->release_tracking->release_adoption_ready(
					$package->type,
					$installed,
					$package->release_configuration
				);

				if ( ! $ready ) {
					return false;
				}
				$credential_id = $installed->get_credential_id();
				$private       = null;
				$reverified    = $this->verifier->verify( $item, null, null, '' === $credential_id ? null : $credential_id, $private );

				return TargetPackageAction::ADOPT === $reverified->action
					&& is_bool( $private )
					&& $private === $installed->is_private();
			}
		);
	}

	/**
	 * @param array<string, mixed> $result
	 */
	private function assert_disabled_result(
		array $result,
		BlueprintPackage $blueprint_package,
		?string $credential_id,
		bool $repository_private
	): void {
		$package = $result['package'] ?? null;
		if ( ! $package instanceof Package
			|| ! $this->target_verified( $package, $blueprint_package, $credential_id, $repository_private ) ) {
			throw new \RuntimeException( 'The package was not persisted with the expected disabled management configuration.' );
		}
	}

	private function target_verified(
		Package $package,
		BlueprintPackage $blueprint_package,
		?string $credential_id,
		bool $repository_private
	): bool {
		$release = $blueprint_package->release_configuration;
		if ( null !== $release ) {
			try {
				$stored = $this->release_store->configuration( $blueprint_package->type, $blueprint_package->identifier );
			} catch ( Throwable ) {
				return false;
			}
			if ( null === $stored ) {
				return false;
			}
			return ! ( ( 'plugin' === $blueprint_package->type && ! $package instanceof Plugin )
				|| ( 'theme' === $blueprint_package->type && ! $package instanceof Theme )
				|| PackageSource::RELEASE_ASSET !== $package->get_source()
				|| ! $blueprint_package->same_management_as( BlueprintPackage::from_managed_package( $blueprint_package->type, $package, $stored ) )
				|| ( $credential_id ?? '' ) !== $package->get_credential_id()
				|| $repository_private !== $package->is_private()
				|| DeploymentPolicy::DISABLED !== $package->get_deployment_policy() );
		}

		return ! ( ( 'plugin' === $blueprint_package->type && ! $package instanceof Plugin )
			|| ( 'theme' === $blueprint_package->type && ! $package instanceof Theme )
			|| PackageSource::BRANCH !== $package->get_source()
			|| ! $blueprint_package->same_management_as( BlueprintPackage::from_managed_package( $blueprint_package->type, $package ) )
			|| ( $credential_id ?? '' ) !== $package->get_credential_id()
			|| $repository_private !== $package->is_private()
			|| DeploymentPolicy::DISABLED !== $package->get_deployment_policy() );
	}

	/**
	 * @return array{review:PortabilityReviewResult,package:BlueprintPackage|null,private:bool|null}
	 */
	private function candidate_context( PortabilityCandidate $candidate ): array {
		$resolved = $this->verifier->resolve_candidate( $candidate );
		$package  = $resolved['package'];
		$private  = $resolved['private'];
		if ( ! $package instanceof BlueprintPackage || ! is_bool( $private ) ) {
			$reason = $resolved['reason'];

			return array(
				'review'  => PortabilityReviewResult::from_resolved(
					$candidate,
					PortabilityReviewResult::BLOCKED,
					$reason->value,
					$reason->message(),
					null,
					null
				),
				'package' => null,
				'private' => null,
			);
		}

		$managed = null;
		$item    = $this->reviewer->review_package( $package, $managed );
		// An adoption candidate must already be installed; an uninstalled target is a destination conflict even if its install folder would also mismatch.
		if ( TargetPackageAction::INSTALL === $item->action
			|| ( TargetPackageReason::PACKAGE_FOLDER_MISMATCH === $item->reason && ! $this->reviewer->is_installed( $package ) ) ) {
			$item = new BlueprintPlanItem( $package, TargetPackageAction::BLOCKED, TargetPackageReason::DESTINATION_CONFLICT );
		} elseif ( TargetPackageAction::MANAGED === $item->action
			&& ( ! $managed instanceof Package
				|| ! $this->target_verified( $managed, $package, $candidate->credential_id, $private ) ) ) {
			$item = new BlueprintPlanItem( $package, TargetPackageAction::PROTECTED, TargetPackageReason::MANAGEMENT_CONFLICT );
		}

		$coexistence                   = TargetPackageAction::ADOPT === $item->action && WpPusherCoexistencePolicy::conflict_active();
		$paused                        = ! $coexistence && TargetPackageAction::ADOPT === $item->action && self::paused( $package );
		$locked                        = ! $coexistence && ! $paused && TargetPackageAction::ADOPT === $item->action && $this->reviewer->updater_lock_occupied();
		[ $action, $reason, $message ] = match ( true ) {
			$coexistence => array( PortabilityReviewResult::BLOCKED, TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE->value, TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE->message() ),
			$paused => array( PortabilityReviewResult::BLOCKED, 'forbidden', __( 'Updates are paused by a site setting.', 'ran-booster' ) ),
			$locked => array( PortabilityReviewResult::BLOCKED, TargetPackageReason::LOCK_UNAVAILABLE->value, TargetPackageReason::LOCK_UNAVAILABLE->message() ),
			default => array( $item->action->value, $item->reason->value, $item->reason->message() ),
		};
		return array(
			'review'  => PortabilityReviewResult::from_resolved(
				$candidate,
				$action,
				$reason,
				$message,
				$package->provider_repository_id,
				$private
			),
			'package' => $package,
			'private' => $private,
		);
	}

	/**
	 * @param array<string, mixed> $result
	 * @return array{status:string,message:string}
	 */
	private function deployment_result( array $result ): array {
		if ( 'succeeded' === ( $result['status'] ?? null ) ) {
			return array(
				'status'  => 'installed',
				'message' => __( 'Package installed and managed by Booster with deployment disabled. Re-enable deployment deliberately when this site is ready.', 'ran-booster' ),
			);
		}

		$outcome_code = is_string( $result['outcome_code'] ?? null ) ? $result['outcome_code'] : '';
		$reference    = is_string( $result['correlation_id'] ?? null ) && 1 === preg_match( '/^[a-f0-9]{32}$/D', $result['correlation_id'] )
			? $result['correlation_id']
			: null;
		$message      = DeploymentOutcome::message_for_code( $outcome_code );
		if ( null !== $reference ) {
			$message = sprintf(
				/* translators: 1: safe deployment failure reason, 2: activity ID. */
				__( '%1$s Activity ID: %2$s.', 'ran-booster' ),
				$message,
				$reference
			);
		}
		return array(
			'status'  => DeploymentOutcome::display_state( 'failed', $outcome_code ),
			'message' => $message,
		);
	}

	private function credential_id(
		PackageBlueprint $blueprint,
		BlueprintPackage $package,
		#[\SensitiveParameter] ?BlueprintCredential $credential,
		?string $source,
		?string $target_credential_id
	): ?string {
		if ( 'target' === $source ) {
			return $target_credential_id;
		}
		if ( 'import' !== $source || null === $credential ) {
			return null;
		}

		$this->assert_local_secret_store_ready_for_package( $package, provision: true );

		return $this->secrets->import_credentials_if_absent( $blueprint, $credential )[0] ?? throw new InvalidArgumentException();
	}

	private function selected_operation_supported( BlueprintPlanItem $item ): bool {
		if ( null === $item->package->selection || TargetPackageAction::INSTALL !== $item->action ) {
			return true;
		}
		try {
			// Validate requested identity before any credential import or provider work.
			$this->package_operation( $item, null, false );
			return true;
		} catch ( InvalidArgumentException ) {
			return false;
		}
	}

	private function package_operation( BlueprintPlanItem $item, ?string $credential_id, bool $repository_private ): PackageOperation {
		$package         = $item->package;
		$adopt           = TargetPackageAction::ADOPT === $item->action;
		$install         = TargetPackageAction::INSTALL === $item->action;
		$selected_commit = null;
		if ( $install && null !== $package->selection ) {
			$commit = $package->selection['commit'] ?? null;
			if ( ! is_string( $commit ) ) {
				throw new InvalidArgumentException( 'The portability package record is invalid.' );
			}
			$selected_commit = $commit;
		}

		return PackageOperation::for_package_install(
			$package->type,
			$package->provider,
			$package->repository,
			$package->branch,
			$package->provider_repository_id,
			'resolved',
			$credential_id,
			$repository_private,
			DeploymentPolicy::DISABLED,
			'plugin' === $package->type ? explode( '/', $package->identifier, 2 )[0] : $package->identifier,
			$package->subdirectory,
			$adopt,
			$adopt ? $package->identifier : null,
			$selected_commit,
			$install && null !== $package->selection ? $package->identifier : null
		);
	}

	private function credential_for( PackageBlueprint $blueprint, BlueprintPlanItem $item, ?int &$ordinal = null ): ?BlueprintCredential {
		$ordinal = null;
		foreach ( $blueprint->credentials as $index => $credential ) {
			if ( $credential->provider === $item->package->provider
				&& in_array(
					array(
						'type'       => $item->package->type,
						'identifier' => $item->package->identifier,
					),
					$credential->packages,
					true
				) ) {
				$ordinal = $index;

				return $credential;
			}
		}

		return null;
	}

	private function can_auto_provision_storage(): bool {
		if ( PackageMutationGuard::file_mods_disabled() ) {
			return false;
		}
		try {
			return ( $this->secrets_storage ?? new SecretsStorageProvisioner( secrets: $this->secrets ) )->status()->can_provision_automatically();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Reports whether managed encrypted storage is ready or can be auto-provisioned on first write, without writing anything.
	 */
	public function credential_storage_ready(): bool {
		try {
			$this->assert_local_secret_store_ready( provision: false );

			return true;
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Verify managed encrypted storage is ready, optionally provisioning default storage on first import write.
	 *
	 * @throws LocalSecretStoreUnavailable When storage is unavailable, needs attention, or automatic provisioning fails.
	 */
	private function assert_local_secret_store_ready( bool $provision ): void {
		try {
			$this->secrets->assert_managed_storage_ready();
			return;
		} catch ( SecretsStorageUnavailable $failure ) {
			if ( SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED !== $failure->reason() ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The typed exception is caught by the controller and never rendered directly.
				throw LocalSecretStoreUnavailable::for_portability( $failure );
			}
		} catch ( Throwable $failure ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The typed exception is caught by the controller and never rendered directly.
			throw LocalSecretStoreUnavailable::for_portability( $failure );
		}

		if ( $provision ) {
			$this->provision_local_secret_store( $failure );
			return;
		}
		if ( ! $this->can_auto_provision_storage() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The typed exception is caught by the controller and never rendered directly.
			throw LocalSecretStoreUnavailable::for_portability( $failure );
		}
	}

	private function provision_local_secret_store( SecretsStorageUnavailable $cause ): void {
		if ( PackageMutationGuard::file_mods_disabled() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The typed exception is caught by the controller and never rendered directly.
			throw LocalSecretStoreUnavailable::for_portability( $cause );
		}
		$failed = SecretsStorageProvisioner::provision_for_write(
			$this->secrets,
			$this->secrets_storage,
			'portability_apply',
			verify_ready: true
		);
		if ( null !== $failed ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The typed exception is caught by the controller and never rendered directly.
			throw LocalSecretStoreUnavailable::for_portability( $failed['cause'] ?? $cause );
		}
	}

	private function is_actionable( BlueprintPlanItem $item ): bool {
		return in_array( $item->action, array( TargetPackageAction::INSTALL, TargetPackageAction::ADOPT ), true );
	}

	private function can_import_credential( BlueprintPlanItem $item ): bool {
		return TargetPackageAction::MANAGED === $item->action || $this->is_actionable( $item );
	}

	/** @return array{status:string,message:string,credential_state:string} */
	private function result( string $status, string $message, string $credential_state = 'none' ): array {
		return array(
			'status'           => $status,
			'message'          => $message,
			'credential_state' => $credential_state,
		);
	}

	private function assert_local_secret_store_ready_for_package( BlueprintPackage $package, bool $provision ): void {
		try {
			$this->assert_local_secret_store_ready( provision: $provision );
		} catch ( LocalSecretStoreUnavailable $failure ) {
			$this->record_package_apply_activity( $package, 'failed', 'credential_store_unavailable', __( 'Encrypted credential storage is unavailable for this package.', 'ran-booster' ) );
			throw $failure;
		}
	}

	/** @param array<string, mixed> $result */
	private function assert_disabled_result_or_record(
		array $result,
		BlueprintPackage $blueprint_package,
		?string $credential_id,
		bool $repository_private,
		bool &$recorded
	): void {
		try {
			$this->assert_disabled_result( $result, $blueprint_package, $credential_id, $repository_private );
		} catch ( Throwable $failure ) {
			$recorded = true;
			$this->record_verification_unconfirmed( $blueprint_package );
			throw $failure;
		}
	}

	/** @param array<string, mixed> $result */
	private function record_uncorrelated_deployment_failure( BlueprintPackage $package, array $result ): void {
		if ( 'already-managed' === ( $result['status'] ?? null ) ) {
			return;
		}
		$correlation_id = $result['correlation_id'] ?? null;
		if ( is_string( $correlation_id ) && 1 === preg_match( '/^[a-f0-9]{32}$/D', $correlation_id ) ) {
			return;
		}
		$exists = 'package_already_exists' === ( $result['outcome_code'] ?? null );
		$this->record_package_apply_activity(
			$package,
			$exists ? 'rejected' : 'failed',
			$exists ? 'package_already_exists' : 'apply_failed',
			$exists
				? __( 'Another managed package already uses this installed folder.', 'ran-booster' )
				: __( 'Booster could not apply this package.', 'ran-booster' )
		);
	}

	/** @param array<int, array{action:BlueprintCredentialAction,target_id:?string}> $credential_decisions */
	private function can_attempt_credential_only_import(
		PackageBlueprint $blueprint,
		BlueprintPackage $package,
		?string $expected_action,
		array $credential_decisions
	): bool {
		if ( TargetPackageAction::MANAGED->value !== $expected_action ) {
			return false;
		}
		$ordinal    = null;
		$credential = $this->credential_for( $blueprint, new BlueprintPlanItem( $package, TargetPackageAction::MANAGED, TargetPackageReason::NONE ), $ordinal );
		return null !== $credential
			&& null !== $ordinal
			&& BlueprintCredentialAction::IMPORT === ( $credential_decisions[ $ordinal ]['action'] ?? null );
	}

	private function is_pre_recorder_refusal( Throwable $failure ): bool {
		return $failure instanceof UnsupportedRuntimeException
			|| $failure instanceof InvalidArgumentException
			|| ( $failure instanceof RuntimeException && WpPusherCoexistencePolicy::conflict_active() );
	}

	private function record_apply_exception( BlueprintPlanItem $item, Throwable $failure, bool $delegated, string $step ): void {
		if ( $delegated ) {
			if ( TargetPackageAction::INSTALL === $item->action && null === $item->package->release_configuration ) {
				if ( $failure instanceof DeploymentCheckFailure ) {
					if ( DeploymentOutcome::CODE_SOURCE_PAUSED === $failure->outcome_code ) {
						return;
					}
					$this->record_package_apply_activity( $item->package, 'rejected', $failure->outcome_code, __( 'Booster rejected this package before deployment.', 'ran-booster' ) );
					return;
				}
				if ( $failure instanceof DeploymentStorageFailure && null === $failure->get_active_correlation_id() ) {
					$this->record_package_apply_activity( $item->package, 'failed', 'apply_failed', __( 'Booster could not start deployment for this package.', 'ran-booster' ) );
					return;
				}
				if ( $this->is_pre_recorder_refusal( $failure ) ) {
					$this->record_package_apply_activity( $item->package, 'rejected', 'apply_rejected', __( 'Booster rejected this package before deployment.', 'ran-booster' ) );
				}
				return;
			}
			if ( TargetPackageAction::ADOPT === $item->action && $this->is_pre_recorder_refusal( $failure ) ) {
				$this->record_package_apply_activity( $item->package, 'rejected', 'apply_rejected', __( 'Booster rejected this package before connecting it.', 'ran-booster' ) );
			}
			return;
		}
		if ( $failure instanceof LocalSecretStoreUnavailable ) {
			$this->record_package_apply_activity( $item->package, 'failed', 'credential_store_unavailable', __( 'Encrypted credential storage is unavailable for this package.', 'ran-booster' ) );
			return;
		}
		if ( 'credential' === $step ) {
			$this->record_package_apply_activity( $item->package, 'failed', 'credential_import_failed', __( 'Booster could not import the repository credential for this package.', 'ran-booster' ) );
			return;
		}
		if ( 'verify_private' === $step ) {
			$this->record_package_apply_activity( $item->package, 'rejected', 'repository_unverified', __( 'Repository access could not be verified for this package.', 'ran-booster' ) );
			return;
		}
		if ( 'release_adoption_unavailable' === $step ) {
			$this->record_package_apply_activity( $item->package, 'failed', 'release_adoption_unavailable', __( 'Connecting to published releases is unavailable for this package.', 'ran-booster' ) );
			return;
		}
		$this->record_package_apply_activity( $item->package, 'failed', 'apply_failed', __( 'Booster could not apply this package.', 'ran-booster' ) );
	}

	private function record_verification_unconfirmed( BlueprintPackage $package ): void {
		$this->record_apply_activity(
			$package->provider,
			$package->type,
			$package->identifier,
			null,
			'blueprint.verification_unconfirmed',
			__( 'Booster could not confirm that the applied package matches the requested configuration.', 'ran-booster' )
		);
	}

	private function record_package_apply_activity( BlueprintPackage $package, string $status, string $reason, string $message ): void {
		$this->record_apply_activity( $package->provider, $package->type, $package->identifier, $status, $reason, $message );
	}

	/**
	 * Optional Activity recording for non-delegated Apply failures/rejections and
	 * stricter post-delegation verification uncertainty. Never alters Apply outcomes.
	 */
	private function record_apply_activity(
		string $provider,
		string $type,
		string $identifier,
		?string $status,
		string $code,
		string $message
	): void {
		if ( '' === $provider || '' === $identifier ) {
			return;
		}
		try {
			$store = $this->activity ?? new ActivityStore();
			if ( ! $store->available() ) {
				return;
			}
			ProviderCode::parse( $provider );
			$actor = function_exists( 'get_current_user_id' ) ? max( 0, (int) get_current_user_id() ) : 0;
			$id    = $store->begin(
				$provider,
				new ActivityRequest( 'blueprint.apply', null, $type, $identifier ),
				array(
					'subject_type'     => $type,
					'subject_identity' => $identifier,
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
				'Blueprint apply Activity not recorded.',
				$failure,
				array(
					'operation' => 'blueprint.apply',
					'step'      => 'activity',
				)
			);
		}
	}
}
