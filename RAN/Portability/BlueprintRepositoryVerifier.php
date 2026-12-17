<?php
/**
 * Provider-backed repository and credential verifier for Portability review and apply workflows.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Portability;

use RAN\AddOn\Portability\PortabilityCandidate;
use RAN\RepositoryProvider\InvalidCredentialInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\UnknownProvider;
use RAN\Secrets\SecretsFile;
use Throwable;

/** Verifies package changes and explicit managed-row credential recovery. */
final class BlueprintRepositoryVerifier {

	/** @var array<string, array{id:string,private:bool,locator:string}>|null */
	private ?array $observations = null;

	/** @var array<string, true> */
	private array $limited_scopes = array();

	/** @var array<string, string> */
	private array $commit_ancestry = array();

	private float $preview_started = 0.0;

	/** A new, non-persistent observation lifetime; ordinary verification stays fresh. */
	public function for_preview(): self {
		$preview                  = new self( $this->providers, $this->secrets );
		$preview->observations    = array();
		$preview->preview_started = hrtime( true ) / 1e9;
		return $preview;
	}

	public function __construct(
		private readonly ProviderRegistry $providers,
		private readonly SecretsFile $secrets
	) {
	}

	/** Returns the provider's canonical HTTPS repository base URL when registered. */
	public function repository_url_base( string $provider ): ?string {
		$metadata = $this->providers->metadata()[ $provider ] ?? null;

		return null !== $metadata ? $metadata->repository_url_base : null;
	}

	/**
	 * Resolve one credential-reference-only public candidate without accepting
	 * a caller assertion about stable identity or repository privacy.
	 *
	 * @return array{package:BlueprintPackage|null,private:bool|null,reason:TargetPackageReason}
	 */
	public function resolve_candidate( PortabilityCandidate $candidate ): array {
		if ( null !== $candidate->credential_id
			&& ! $this->has_target_credential( $candidate->provider_code, $candidate->credential_id ) ) {
			return array(
				'package' => null,
				'private' => null,
				'reason'  => TargetPackageReason::CREDENTIAL_REQUIRED,
			);
		}

		try {
			$provider   = ProviderCode::parse( $candidate->provider_code );
			$descriptor = $this->providers->get( $provider )->resolve_repository(
				new RepositoryLookupRequest( $candidate->repository, $candidate->credential_id )
			);
			if ( ! $descriptor->provider->equals( $provider )
				|| $descriptor->credential_id !== $candidate->credential_id
				|| ( $descriptor->private && null === $candidate->credential_id ) ) {
				return array(
					'package' => null,
					'private' => null,
					'reason'  => null === $candidate->credential_id
						? TargetPackageReason::CREDENTIAL_REQUIRED
						: TargetPackageReason::REPOSITORY_IDENTITY_MISMATCH,
				);
			}

			return array(
				'package' => new BlueprintPackage(
					$candidate->type,
					$candidate->identifier,
					$candidate->display_name,
					$candidate->provider_code,
					$descriptor->provider_repository_id,
					$candidate->repository,
					$candidate->branch,
					$candidate->subdirectory
				),
				'private' => $descriptor->private,
				'reason'  => TargetPackageReason::NONE,
			);
		} catch ( Throwable $failure ) {
			return array(
				'package' => null,
				'private' => null,
				'reason'  => $this->failure_reason( $failure, true ),
			);
		}
	}

	public function verify(
		BlueprintPlanItem $item,
		?BlueprintCredential $credential = null,
		?BlueprintCredentialAction $credential_action = null,
		?string $target_credential_id = null,
		?bool &$repository_private = null,
		?\Closure $release_reviewer = null
	): BlueprintPlanItem {
		$repository_private = null;
		$managed_import     = TargetPackageAction::MANAGED === $item->action
			&& null !== $credential
			&& BlueprintCredentialAction::IMPORT === $credential_action;
		if ( ! $managed_import && ! in_array( $item->action, array( TargetPackageAction::INSTALL, TargetPackageAction::ADOPT ), true ) ) {
			return $item;
		}

		if ( null !== $item->package->selection
			&& ( TargetPackageAction::INSTALL !== $item->action
				|| null !== $item->package->release_configuration
				|| ! defined( \RAN\WPBranchUpdater\V1\Runtime\BranchUpdater::class . '::ADMITTED_API_VERSION' )
				|| ! in_array( constant( \RAN\WPBranchUpdater\V1\Runtime\BranchUpdater::class . '::ADMITTED_API_VERSION' ), array( 3, 4 ), true )
				|| 2 !== ( $this->providers->metadata()[ $item->package->provider ]->archive_api_version ?? 1 )
				|| ( 'gh' === $item->package->provider && 40 !== strlen( (string) $item->package->selection['commit'] ) ) ) ) {
			return new BlueprintPlanItem( $item->package, TargetPackageAction::BLOCKED, TargetPackageReason::UNSUPPORTED_BLUEPRINT_OPERATION );
		}

		if ( null !== $credential ) {
			if ( BlueprintCredentialAction::IMPORT !== $credential_action || ! $this->can_transfer( $item, $credential ) ) {
				if ( BlueprintCredentialAction::TARGET !== $credential_action
					|| ! $this->has_target_credential( $item->package->provider, $target_credential_id ) ) {
					return new BlueprintPlanItem( $item->package, TargetPackageAction::BLOCKED, TargetPackageReason::CREDENTIAL_REQUIRED );
				}

				try {
					return $this->verified_item( $item, $target_credential_id, $repository_private, $release_reviewer );
				} catch ( Throwable $failure ) {
					return $this->blocked_item( $item, $failure );
				}
			}

			try {
				return $this->secrets->with_temporary_credential(
					$credential->provider,
					array(
						'label'         => $credential->label,
						'kind'          => $credential->kind,
						'configuration' => $credential->configuration,
					),
					$credential->reveal_secret(),
					function ( string $credential_id ) use ( $item, &$repository_private, $release_reviewer ): BlueprintPlanItem {
						return $this->verified_item( $item, $credential_id, $repository_private, $release_reviewer );
					}
				);
			} catch ( Throwable $failure ) {
				return $this->requires_credential( $failure )
					? new BlueprintPlanItem( $item->package, TargetPackageAction::BLOCKED, TargetPackageReason::CREDENTIAL_REQUIRED )
					: $this->blocked_item( $item, $failure );
			}
		}

		if ( null !== $target_credential_id && '' !== $target_credential_id ) {
			if ( ! $this->has_target_credential( $item->package->provider, $target_credential_id ) ) {
				return new BlueprintPlanItem( $item->package, TargetPackageAction::BLOCKED, TargetPackageReason::CREDENTIAL_REQUIRED );
			}
			try {
				return $this->verified_item( $item, $target_credential_id, $repository_private, $release_reviewer );
			} catch ( Throwable $failure ) {
				return $this->blocked_item( $item, $failure );
			}
		}

		try {
			return $this->verified_item( $item, null, $repository_private, $release_reviewer );
		} catch ( Throwable $failure ) {
			$rate_limited = $this->is_rate_limited( $failure );
			if ( ! $this->requires_credential( $failure ) && ! $rate_limited ) {
				return $this->blocked_item( $item, $failure );
			}
			if ( $rate_limited
				&& array() === $this->secrets->credential_profiles( $item->package->provider ) ) {
				return $this->blocked_item( $item, $failure );
			}
		}

		return new BlueprintPlanItem( $item->package, TargetPackageAction::BLOCKED, TargetPackageReason::CREDENTIAL_REQUIRED );
	}

	private function can_transfer( BlueprintPlanItem $item, ?BlueprintCredential $credential ): bool {
		return null !== $credential
			&& $credential->provider === $item->package->provider
			&& in_array(
				array(
					'type'       => $item->package->type,
					'identifier' => $item->package->identifier,
				),
				$credential->packages,
				true
			);
	}

	private function has_target_credential( string $provider, ?string $credential_id ): bool {
		return null !== $credential_id
			&& '' !== $credential_id
			&& isset( $this->secrets->credential_profiles( $provider )[ $credential_id ] );
	}

	/** @param-out bool $repository_private */
	private function verified_item( BlueprintPlanItem $item, ?string $credential_id, ?bool &$repository_private, ?\Closure $release_reviewer = null ): BlueprintPlanItem {
		$package  = $item->package;
		$provider = ProviderCode::parse( $package->provider );
		$adapter  = $this->providers->get( $provider );
		$scope    = null;
		$key      = null;
		if ( null !== $this->observations ) {
			$material = null === $credential_id ? null : $this->secrets->credential_material( $provider, $credential_id );
			if ( null !== $credential_id && null === $material ) {
				return new BlueprintPlanItem( $package, TargetPackageAction::BLOCKED, TargetPackageReason::CREDENTIAL_REQUIRED );
			}
			// Temporary IDs are generated per row. Only validated, identical material
			// may share an observation; saved IDs remain part of their exact scope.
			if ( null !== $material && 'temporary' === ( $material['source'] ?? null ) ) {
				unset( $material['id'] );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Fail closed on non-encodable material; WordPress recovery must not alter credential identity.
			$scope = hash( 'sha256', json_encode( array( spl_object_id( $adapter ), $package->provider, $material ), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION ) );
			$key   = hash( 'sha256', $scope . ':' . $package->repository );
			if ( isset( $this->limited_scopes[ $scope ] ) ) {
				return new BlueprintPlanItem( $package, TargetPackageAction::BLOCKED, TargetPackageReason::PREVIEW_RATE_LIMITED );
			}
		}
		$observation = null === $key ? null : ( $this->observations[ $key ] ?? null );
		if ( null === $observation ) {
			if ( $this->preview_budget_exhausted() ) {
				return new BlueprintPlanItem( $package, TargetPackageAction::BLOCKED, TargetPackageReason::PREVIEW_BUDGET_EXHAUSTED );
			}
			try {
				$descriptor = $adapter->resolve_repository( new RepositoryLookupRequest( $package->repository, $credential_id ) );
			} catch ( Throwable $failure ) {
				if ( null !== $scope && $this->is_rate_limited( $failure ) ) {
					$this->limited_scopes[ $scope ] = true;
				}
				throw $failure;
			}
			$repository_private = $descriptor->private;
			if ( ! $descriptor->provider->equals( $provider ) || $descriptor->credential_id !== $credential_id ) {
				return new BlueprintPlanItem( $package, TargetPackageAction::BLOCKED, TargetPackageReason::REPOSITORY_IDENTITY_MISMATCH );
			}
			$observation = array(
				'id'      => $descriptor->provider_repository_id,
				'private' => $descriptor->private,
				'locator' => $descriptor->locator,
			);
		}
		$repository_private = $observation['private'];
		$matches            = hash_equals( $package->provider_repository_id, $observation['id'] );
		if ( $matches && $repository_private && null === $credential_id ) {
			return new BlueprintPlanItem( $package, TargetPackageAction::BLOCKED, TargetPackageReason::CREDENTIAL_REQUIRED );
		}
		if ( $matches && null !== $key ) {
			$this->observations[ $key ] = $observation;
		}
		if ( ! $matches ) {
			return new BlueprintPlanItem( $package, TargetPackageAction::BLOCKED, TargetPackageReason::REPOSITORY_IDENTITY_MISMATCH );
		}
		$commit_branch_status = TargetPackageAction::INSTALL === $item->action && null !== $package->selection && null === $package->release_configuration
			? $this->verify_pinned_commit_branch( $adapter, $package, $observation, $credential_id, $scope )
			: null;
		$verified             = new BlueprintPlanItem( $item->package, $item->action, $item->reason, $item->release_review, $observation['locator'], $commit_branch_status );
		if ( null === $release_reviewer ) {
			return $verified;
		}
		if ( $this->preview_budget_exhausted() ) {
			return new BlueprintPlanItem( $package, TargetPackageAction::BLOCKED, TargetPackageReason::PREVIEW_BUDGET_EXHAUSTED );
		}

		return $release_reviewer( $verified, $credential_id, $repository_private );
	}

	private function preview_budget_exhausted(): bool {
		return null !== $this->observations && hrtime( true ) / 1e9 - $this->preview_started >= 8.0;
	}

	/**
	 * Checks whether a pinned Branch commit belongs to the configured branch's history when the provider supports it.
	 *
	 * @param array{id:string,private:bool,locator:string} $observation
	 */
	private function verify_pinned_commit_branch(
		RepositoryProvider $adapter,
		BlueprintPackage $package,
		array $observation,
		?string $credential_id,
		?string $scope
	): string {
		$commit  = is_string( $package->selection['commit'] ?? null ) ? $package->selection['commit'] : '';
		$checker = array( $adapter, 'commit_in_branch_history' );
		if ( '' === $commit || ! is_callable( $checker ) ) {
			return BlueprintPlanItem::COMMIT_BRANCH_UNVERIFIED;
		}
		$cache_key = null !== $scope ? hash( 'sha256', $scope . ':' . $observation['locator'] . ':' . $package->branch . ':' . $commit ) : null;
		if ( null !== $cache_key && isset( $this->commit_ancestry[ $cache_key ] ) ) {
			return $this->commit_ancestry[ $cache_key ];
		}
		if ( $this->preview_budget_exhausted() ) {
			return BlueprintPlanItem::COMMIT_BRANCH_UNVERIFIED;
		}
		$reference = new RepositoryReference(
			$observation['locator'],
			$observation['id'],
			$observation['private'],
			$credential_id
		);
		try {
			$in_branch = $checker( $reference, $package->branch, $commit );
		} catch ( Throwable $failure ) {
			if ( null !== $scope && $this->is_rate_limited( $failure ) ) {
				$this->limited_scopes[ $scope ] = true;
			}
			return BlueprintPlanItem::COMMIT_BRANCH_UNVERIFIED;
		}
		$status = match ( $in_branch ) {
			true    => BlueprintPlanItem::COMMIT_BRANCH_IN_BRANCH,
			false   => BlueprintPlanItem::COMMIT_BRANCH_OUTSIDE_BRANCH,
			default => BlueprintPlanItem::COMMIT_BRANCH_UNVERIFIED,
		};
		if ( null !== $cache_key && BlueprintPlanItem::COMMIT_BRANCH_UNVERIFIED !== $status ) {
			$this->commit_ancestry[ $cache_key ] = $status;
		}

		return $status;
	}

	private function is_rate_limited( Throwable $failure ): bool {
		return in_array( ProviderFailure::from_throwable( $failure )?->reason, array( 'rate_limited', 'rate_limited_secondary' ), true );
	}

	private function requires_credential( Throwable $failure ): bool {
		if ( $this->is_rate_limited( $failure ) ) {
			return false;
		}

		return $failure instanceof InvalidCredentialInput
			|| in_array( $failure->getCode(), array( 401, 403, 404 ), true );
	}

	private function blocked_item( BlueprintPlanItem $item, Throwable $failure ): BlueprintPlanItem {
		return new BlueprintPlanItem( $item->package, TargetPackageAction::BLOCKED, $this->failure_reason( $failure ) );
	}

	private function failure_reason( Throwable $failure, bool $credential_required = false ): TargetPackageReason {
		return match ( true ) {
			$failure instanceof UnknownProvider => TargetPackageReason::PROVIDER_UNAVAILABLE,
			$this->is_rate_limited( $failure ) => TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE,
			$credential_required && $this->requires_credential( $failure ) => TargetPackageReason::CREDENTIAL_REQUIRED,
			$failure->getCode() >= 500 => TargetPackageReason::PROVIDER_TEMPORARILY_UNAVAILABLE,
			default => TargetPackageReason::REPOSITORY_ACCESS_FAILED,
		};
	}
}
