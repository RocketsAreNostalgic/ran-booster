<?php
/**
 * Immutable action-and-reason pairing produced for a Blueprint package row.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Portability;

use InvalidArgumentException;
use RAN\RepositoryProvider\RepositoryLocator;

/** Validated Blueprint target classification enforcing closed action/reason invariants. */
final readonly class BlueprintPlanItem {

	public const string COMMIT_BRANCH_IN_BRANCH      = 'in_branch';
	public const string COMMIT_BRANCH_OUTSIDE_BRANCH = 'outside_branch';
	public const string COMMIT_BRANCH_UNVERIFIED     = 'unverified';

	/** @param array{release_id:string,tag:string,version:string,channel:string,fingerprint:string,package_root:string,main_file:string}|null $release_review */
	public function __construct(
		public BlueprintPackage $package,
		public TargetPackageAction $action,
		public TargetPackageReason $reason,
		public ?array $release_review = null,
		public ?string $verified_repository = null,
		public ?string $commit_branch_status = null
	) {
		$valid_reasons = match ( $action ) {
			TargetPackageAction::INSTALL,
			TargetPackageAction::ADOPT => array( TargetPackageReason::NONE ),
			TargetPackageAction::MANAGED => array( TargetPackageReason::ALREADY_MANAGED ),
			TargetPackageAction::PROTECTED => array(
				TargetPackageReason::MANAGEMENT_CONFLICT,
				TargetPackageReason::STALE_MANAGEMENT,
				TargetPackageReason::MALFORMED_MANAGEMENT,
			),
			TargetPackageAction::BLOCKED => array(
				TargetPackageReason::PREVIEW_RATE_LIMITED,
				TargetPackageReason::PREVIEW_BUDGET_EXHAUSTED,
				TargetPackageReason::UNSUPPORTED_BLUEPRINT_OPERATION,
				TargetPackageReason::BRANCH_SOURCES_PAUSED,
				TargetPackageReason::LOCK_UNAVAILABLE,
				TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE,
				TargetPackageReason::SELF_UPDATE_BLOCKED,
				TargetPackageReason::UNSUPPORTED_PACKAGE_LAYOUT,
				TargetPackageReason::REPOSITORY_SOURCE_CONFLICT,
				TargetPackageReason::CREDENTIAL_REQUIRED,
				TargetPackageReason::LOCAL_SECRET_STORE_UNAVAILABLE,
				TargetPackageReason::REPOSITORY_ACCESS_FAILED,
				TargetPackageReason::REPOSITORY_IDENTITY_MISMATCH,
				TargetPackageReason::DESTINATION_CONFLICT,
				TargetPackageReason::PACKAGE_FOLDER_MISMATCH,
				TargetPackageReason::PROVIDER_UNAVAILABLE,
				TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE,
				TargetPackageReason::RELEASE_UNAVAILABLE,
				TargetPackageReason::RELEASE_REVIEW_CHANGED,
			),
		};

		if ( ! in_array( $reason, $valid_reasons, true ) ) {
			throw new InvalidArgumentException( 'The portability plan action and reason are incompatible.' );
		}
		if ( null !== $release_review && ( TargetPackageAction::INSTALL !== $action || null === $package->release_configuration
			|| array_keys( $release_review ) !== array( 'release_id', 'tag', 'version', 'channel', 'fingerprint', 'package_root', 'main_file' )
			|| ! $this->valid_release_review( $release_review ) ) ) {
			throw new InvalidArgumentException( 'The portability release review is invalid.' );
		}
		if ( null !== $verified_repository ) {
			if ( ! in_array( $action, array( TargetPackageAction::INSTALL, TargetPackageAction::ADOPT, TargetPackageAction::MANAGED ), true ) ) {
				throw new InvalidArgumentException( 'The verified repository applies only to verified portability items.' );
			}
			RepositoryLocator::require_valid( $verified_repository );
		}
		if ( null !== $commit_branch_status ) {
			if ( TargetPackageAction::INSTALL !== $action
				|| null === $package->selection
				|| null !== $package->release_configuration
				|| ! in_array(
					$commit_branch_status,
					array(
						self::COMMIT_BRANCH_IN_BRANCH,
						self::COMMIT_BRANCH_OUTSIDE_BRANCH,
						self::COMMIT_BRANCH_UNVERIFIED,
					),
					true
				) ) {
				throw new InvalidArgumentException( 'The portability pinned-commit branch status is invalid.' );
			}
		}
	}

	/** @param array<string,mixed> $release_review */
	private function valid_release_review( array $release_review ): bool {
		foreach ( $release_review as $value ) {
			if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 191 || 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
				return false;
			}
		}
		return in_array( $release_review['channel'], array( 'stable', 'prerelease' ), true )
			&& 1 === preg_match( '/\Av2:[a-f0-9]{64}\z/D', $release_review['fingerprint'] );
	}
}
