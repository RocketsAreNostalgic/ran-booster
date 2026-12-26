<?php
/**
 * In-memory BranchHost adapter for Return-to-Branch execution.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\AddOn\ReleaseTracking;

use RAN\AdoptionIdentity;
use RAN\Deployment\BranchArchiveTransfer;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageMutationGuard;
use RAN\Package;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive as ProviderPreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\BranchHost;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RuntimeException;
use Throwable;

/**
 * @internal In-memory BranchHost adapter for Return-to-Branch (PU-003, PU-041).
 */
final class ReturnToBranchHostAdapter implements BranchHost {
	private bool $fenced                               = false;
	private ?ProviderPreparedArchive $provider_archive = null;

	/**
	 * @param array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool} $confirmed
	 */
	public function __construct(
		private readonly PluginRepository $plugins,
		private readonly ThemeRepository $themes,
		private readonly ManagedReleaseTargetRegistrar $registrar,
		private readonly WordPressUpdaterLock $updater_lock,
		private readonly ProviderRegistry $providers,
		private readonly BranchTarget $target,
		private readonly string $type,
		private readonly string $identifier,
		private readonly int $expected_source_revision,
		private readonly string $adoption_token,
		private readonly string $lock_token,
		private readonly Package $snapshot,
		private readonly ProviderCode $provider_code,
		private readonly RepositoryReference $reference,
		private readonly array $confirmed,
		private readonly int $maximum_artifact_bytes
	) {
	}

	public function fenced(): bool {
		return $this->fenced;
	}

	public function record_resolved_ref( string $ref ): void {
		unset( $ref );
	}

	public function mark_mutation_started(): void {
		$this->fenced = true;
	}

	public function finish( Outcome|string $outcome, ?FailureReason $reason = null, ?string $detail = null, bool $cleanup_failed = false ): void {
		unset( $outcome, $reason, $detail, $cleanup_failed );
	}

	public function acquire_archive(): PreparedArchive {
		$prepared               = BranchArchiveTransfer::prepare_validated_archive(
			$this->providers,
			$this->provider_code,
			new ArchiveRequest( $this->reference, $this->confirmed['commit'], null, selected_commit: $this->confirmed['commit'] ),
			$this->target,
			$this->maximum_artifact_bytes,
			array(
				'operation' => 'return_to_branch',
				'provider'  => $this->provider_code->value,
			),
			null,
			true
		);
		$this->provider_archive = $prepared['provider_archive'];
		$artifact               = $prepared['artifact'];

		if ( ! hash_equals( $this->confirmed['commit'], $artifact->resolved_ref ) ) {
			$this->cleanup_on_mismatch( $artifact );
			$this->stage( DeploymentOutcome::CODE_ARCHIVE_REVISION_INVALID );
		}
		if ( ! hash_equals( $this->confirmed['branch_version'], $artifact->version ) ) {
			$this->cleanup_on_mismatch( $artifact );
			$this->stage( 'branch_selection_changed' );
		}

		return $artifact;
	}

	public function verify_current_head(): void {
		if ( null === $this->provider_archive ) {
			return;
		}
		try {
			$this->provider_archive->verify_current_head();
		} catch ( BranchFailure $failure ) {
			throw $failure;
		} catch ( Throwable $failure ) {
			$this->stage( DeploymentOutcome::from_provider_failure( $failure )->get_code() );
		}
	}

	public function assert_mutation_allowed(): void {
		PackageMutationGuard::assert_filesystem_mutation_allowed();
	}

	public function read_target( string $phase ): ?array {
		return match ( $phase ) {
			'pre_lock', 'locked' => $this->frozen_target(),
			'installed'          => $this->installed(),
			'restored'           => $this->baseline_now(),
		};
	}

	public function adopt_managed( string $identifier ): bool {
		unset( $identifier );
		return false;
	}

	public function with_lock( callable $operation ): mixed {
		if ( $this->updater_lock->current_token() !== $this->lock_token ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed failure text preserves durable failure mapping; it is not output.
			throw BranchFailure::ambiguous( FailureReason::LOCK_STORAGE, 'The WordPress updater lock ownership was lost.' );
		}

		return $operation();
	}

	/** @return array{identifier:string,version:string,active:bool} */
	private function frozen_target(): array {
		$this->assert_invariants();
		return $this->package_state( $this->live_package() );
	}

	/** @return array{identifier:string,version:string,active:bool}|null */
	private function installed(): ?array {
		$this->assert_invariants( check_installed_version: false );
		$known      = $this->target->installed_identifier ?? $this->identifier;
		$installed  = $this->installed_package( $this->target->package_type, $known );
		$identifier = (string) $installed->get_identifier();
		if ( '' === $identifier || ! hash_equals( $known, $identifier ) ) {
			return null;
		}

		return $this->package_state( $installed );
	}

	/** @return array{identifier:string,version:string,active:bool}|null */
	private function baseline_now(): ?array {
		try {
			return $this->package_state( $this->installed_package( $this->target->package_type, $this->target->installed_identifier ?? $this->identifier ) );
		} catch ( Throwable ) {
			return null;
		}
	}

	private function stage( string $code ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Closed outcome code.
		throw BranchFailure::host_outcome( $code );
	}

	private function cleanup_on_mismatch( PreparedArchive $artifact ): void {
		try {
			$artifact->cleanup();
		} catch ( Throwable ) {
			$this->stage( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED );
		}
	}

	/** @internal Map a shared pre-install blocker to its Return-to-Branch closed outcome code. */
	public static function blocker_code( string $blocker ): string {
		return match ( $blocker ) {
			'source_paused' => DeploymentOutcome::CODE_SOURCE_PAUSED,
			'file_mods_disabled' => 'policy_forced_off',
			'self_update_blocked' => 'forbidden',
			'maintenance_active' => DeploymentOutcome::CODE_DEPLOYMENT_MAINTENANCE_ACTIVE,
			default => 'operation_in_progress',
		};
	}

	private function assert_invariants( bool $check_installed_version = true ): void {
		$blocker = PackageMutationGuard::pre_install_blocker( $this->type, (string) $this->snapshot->get_slug(), PackageSource::BRANCH, $this->identifier, check_file_mods: true, unresolved_attempt: $this->registrar->has_unresolved_attempt( ... ) );
		$code    = match ( true ) {
			$this->updater_lock->current_token() !== $this->lock_token => DeploymentOutcome::CODE_LOCK_UNAVAILABLE,
			null !== $this->registrar->target( $this->type, $this->identifier ) => 'branch_switch_unavailable',
			null !== $blocker => self::blocker_code( $blocker ),
			default => '',
		};
		if ( '' !== $code ) {
			$this->stage( $code );
		}
		try {
			$live = $this->live_package();
		} catch ( Throwable ) {
			$this->stage( 'source_changed' );
		}
		$live_code = match ( true ) {
			DeploymentPolicy::DISABLED === $live->get_deployment_policy() => 'policy_disabled',
			PackageMutationGuard::is_booster_folder( $this->type, (string) $live->get_slug() ) => 'forbidden',
			! $this->snapshot_matches( $live ) => 'source_changed',
			$check_installed_version && ! hash_equals( $this->confirmed['installed_version'], $live->get_version() ) => 'branch_selection_changed',
			default => '',
		};
		if ( '' !== $live_code ) {
			$this->stage( $live_code );
		}
	}

	private function snapshot_matches( Package $live ): bool {
		return PackageSource::RELEASE_ASSET === $live->get_source()
			&& $this->expected_source_revision === $live->get_source_revision()
			&& AdoptionIdentity::of( $live ) === $this->adoption_token
			&& $live->get_provider_code() === $this->snapshot->get_provider_code()
			&& hash_equals( (string) $live->get_provider_repository_id(), (string) $this->snapshot->get_provider_repository_id() )
			&& hash_equals( (string) $live->get_repository(), (string) $this->snapshot->get_repository() )
			&& hash_equals( $live->get_credential_id(), $this->snapshot->get_credential_id() )
			&& hash_equals( (string) $live->get_subdirectory(), (string) $this->snapshot->get_subdirectory() )
			&& (bool) $live->get_private() === (bool) $this->snapshot->get_private()
			&& hash_equals( (string) $live->get_slug(), (string) $this->snapshot->get_slug() );
	}

	private function live_package(): Package {
		return 'plugin' === $this->type
			? $this->plugins->booster_plugin_from_file( $this->identifier )
			: $this->themes->booster_theme_from_stylesheet( $this->identifier );
	}

	private function installed_package( string $type, string $identifier ): Package {
		return 'plugin' === $type
			? $this->plugins->installed_plugin_from_file( $identifier )
			: $this->themes->installed_theme_from_stylesheet( $identifier );
	}

	/** @return array{identifier:string,version:string,active:bool} */
	private function package_state( Package $package ): array {
		$identifier = (string) $package->get_identifier();

		return array(
			'identifier' => $identifier,
			'version'    => $package->get_version(),
			'active'     => PackageMutationGuard::is_package_active( $package instanceof Plugin ? 'plugin' : 'theme', $identifier ),
		);
	}
}
