<?php
/**
 * Executes bulk plugin activation and deployment-policy actions under the updater lock.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\PackageSourceGate;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\UnknownProvider;
use RAN\RepositoryProvider\UnsupportedProviderCapability;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\ManagedReleaseTargetRegistrar;
use RAN\WordPress\ReleaseRecheck;
use RAN\WordPress\WordPressUpdaterLock;
use Throwable;

/** Coordinates validated bulk admin intent without performing synchronous package mutations. */
final readonly class BulkPackageActionService {

	public function __construct(
		private PluginRepository $plugins,
		private ThemeRepository $themes,
		private ProviderRegistry $providers,
		private SecretsFile $secrets,
		private DeploymentCoordinator $deployments,
		private WordPressUpdaterLock $updater_lock,
		private ?RepositoryBranchCheckEvidenceStore $branch_check_evidence = null
	) {
	}

	public function execute( BulkPackageAction $action ): BulkPackageResult {
		PackageMutationGuard::assert_bulk_admin_allowed( $action->package_type, $action->identifiers );

		if ( $action->is_update_queue() ) {
			return $this->queue_updates( $action );
		}

		return $this->with_updater_lock(
			$action,
			fn (): BulkPackageResult => $action->is_plugin_activation()
				? $this->change_plugin_activation( $action )
				: $this->change_policy(
					$action,
					$action->deployment_policy() ?? throw new \LogicException( 'The bulk package policy is unavailable.' )
				)
		);
	}

	/**
	 * @param callable(): BulkPackageResult $mutation
	 */
	private function with_updater_lock( BulkPackageAction $action, callable $mutation ): BulkPackageResult {
		try {
			$token = $this->updater_lock->acquire( 'bulk_package_action' );
		} catch ( Throwable ) {
			return BulkPackageResult::error( $action->operation, count( $action->identifiers ), 'unavailable' );
		}

		$result  = null;
		$failure = null;
		try {
			$result = $mutation();
		} catch ( Throwable $caught ) {
			$failure = $caught;
		}

		try {
			$released = $this->updater_lock->release( $token );
		} catch ( Throwable ) {
			$released = false;
		}
		if ( ! $released ) {
			return BulkPackageResult::error( $action->operation, count( $action->identifiers ), 'unavailable' );
		}
		if ( null !== $failure ) {
			throw $failure;
		}

		return $result ?? BulkPackageResult::error( $action->operation, count( $action->identifiers ), 'unavailable' );
	}

	private function change_plugin_activation( BulkPackageAction $action ): BulkPackageResult {
		if ( 'plugin' !== $action->package_type ) {
			throw new \LogicException( 'Plugin activation is unavailable for themes.' );
		}

		$activate  = BulkPackageAction::ACTIVATE_PLUGINS === $action->operation;
		$changed   = 0;
		$unchanged = 0;
		$skipped   = array();

		if ( ! $activate ) {
			\WP_Plugin_Dependencies::initialize();
		}

		foreach ( $action->identifiers as $identifier ) {
			if ( ! $activate && PackageMutationGuard::is_booster_plugin_file( $identifier ) ) {
				$this->increment( $skipped, 'self_deactivation' );
				continue;
			}

			try {
				$this->assert_lifetime( $action, $this->find( 'plugin', $identifier ) );
			} catch ( BulkPackageActionFailure $failure ) {
				$this->increment( $skipped, $failure->reason );
				continue;
			}

			$is_active = is_plugin_active( $identifier );
			if ( $activate === $is_active ) {
				++$unchanged;
				continue;
			}
			if ( ! $activate && \WP_Plugin_Dependencies::has_active_dependents( $identifier ) ) {
				$this->increment( $skipped, 'active_dependents' );
				continue;
			}

			$meta_capability = $activate ? 'activate_plugin' : 'deactivate_plugin';
			if ( ! current_user_can( $meta_capability, $identifier ) ) {
				$this->increment( $skipped, 'permission' );
				continue;
			}

			if ( $activate ) {
				try {
					activate_plugin(
						$identifier,
						admin_url( 'plugins.php?error=true&plugin=' . rawurlencode( $identifier ) )
					);
				} catch ( \Throwable ) {
					if ( ! is_plugin_active( $identifier ) ) {
						$this->increment( $skipped, 'activation_failed' );
						continue;
					}
				}
				if ( ! is_plugin_active( $identifier ) ) {
					$this->increment( $skipped, 'activation_failed' );
					continue;
				}
			} else {
				try {
					deactivate_plugins( $identifier, false, false );
				} catch ( \Throwable ) {
					if ( is_plugin_active( $identifier ) ) {
						$this->increment( $skipped, 'deactivation_failed' );
						continue;
					}
				}
				if ( is_plugin_active( $identifier ) ) {
					$this->increment( $skipped, 'deactivation_failed' );
					continue;
				}
			}

			++$changed;
		}

		return BulkPackageResult::plugin_activation(
			$action->operation,
			count( $action->identifiers ),
			$changed,
			$unchanged,
			$skipped
		);
	}

	private function change_policy( BulkPackageAction $action, DeploymentPolicy $policy ): BulkPackageResult {
		$snapshots             = array();
		$skipped               = array();
		$resetting_identifiers = array();
		foreach ( $action->identifiers as $identifier ) {
			if ( 'plugin' === $action->package_type ) {
				PackageMutationGuard::assert_plugin_file_allowed( $identifier );
			}
			$package = $this->find( $action->package_type, $identifier );
			$this->assert_lifetime( $action, $package );
			try {
				$this->assert_ready(
					$package,
					DeploymentPolicy::AUTOMATIC === $policy
						&& PackageSource::BRANCH === $package->get_source(),
					$policy
				);
			} catch ( BulkPackageActionFailure $failure ) {
				if ( 'provider_unavailable' !== $failure->reason ) {
					throw $failure;
				}
				$this->increment( $skipped, $failure->reason );
				continue;
			}
			$snapshots[] = $this->snapshot( $package );
			if ( ReleaseRecheck::would_reset( $package->get_source(), $package->get_deployment_policy(), $policy ) ) {
				$resetting_identifiers[] = $identifier;
			}
		}

		if ( array() === $snapshots ) {
			return BulkPackageResult::policy(
				$action->operation,
				array(
					'selected'  => 0,
					'changed'   => 0,
					'unchanged' => 0,
				),
				$skipped
			);
		}

		$result = 'plugin' === $action->package_type
			? $this->plugins->set_plugin_deployment_policies( $snapshots, $policy )
			: $this->themes->set_theme_deployment_policies( $snapshots, $policy );
		if ( $result['changed'] > 0 ) {
			ManagedReleaseTargetRegistrar::invalidate_cached_offers( $action->package_type );
		}
		if ( array() !== $resetting_identifiers && $result['changed'] > 0 ) {
			if ( DeploymentPolicy::DISABLED === $policy ) {
				ReleaseRecheck::evict( $action->package_type, ...$resetting_identifiers );
			} else {
				ReleaseRecheck::request( $action->package_type, ...$resetting_identifiers );
			}
		}

		return BulkPackageResult::policy( $action->operation, $result, $skipped );
	}

	private function queue_updates( BulkPackageAction $action ): BulkPackageResult {
		$targets = array();
		$skipped = array();
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;

		foreach ( $action->identifiers as $identifier ) {
			if ( 'plugin' === $action->package_type && PackageMutationGuard::is_protected_plugin_identifier( $identifier ) ) {
				$this->increment( $skipped, 'self_update' );
				continue;
			}
			try {
				$package = $this->find( $action->package_type, $identifier );
				$this->assert_lifetime( $action, $package );
			} catch ( BulkPackageActionFailure $failure ) {
				$this->increment( $skipped, $failure->reason );
				continue;
			}
			if ( PackageMutationGuard::is_working_copy_identifier( $action->package_type, $identifier ) ) {
				$this->increment( $skipped, 'working_copy' );
				continue;
			}
			if ( ! $package->get_deployment_policy()->allows_manual_mutation() ) {
				$this->increment( $skipped, 'disabled' );
				continue;
			}
			if ( PackageSource::BRANCH !== $package->get_source() ) {
				$this->increment( $skipped, 'release_source' );
				continue;
			}
			if ( PackageSourceGate::pauses( PackageSource::BRANCH ) ) {
				$this->increment( $skipped, 'paused' );
				continue;
			}
			try {
				$this->assert_ready( $package, false );
			} catch ( BulkPackageActionFailure $failure ) {
				$this->increment( $skipped, $failure->reason );
				continue;
			}

			$provider_code = (string) $package->get_provider_code();
			$request       = new DeploymentRequest(
				(string) $package->get_repository(),
				'' === $package->get_credential_id() ? null : $package->get_credential_id(),
				(bool) $package->get_private(),
				(string) $package->get_branch(),
				(string) $package->get_slug(),
				is_string( $package->get_subdirectory() ) ? $package->get_subdirectory() : null,
				$package->get_deployment_policy(),
				$user_id > 0 ? $user_id : null,
				null,
				(string) $package->get_identifier(),
				AdoptionIdentity::of( $package ),
				credential_generation: $this->branch_check_evidence?->current_generation()
			);
			$targets[]     = array(
				'package_type'            => $action->package_type,
				'provider'                => $provider_code,
				'provider_repository_id'  => (string) $package->get_provider_repository_id(),
				'requested_ref'           => $request->configured_branch,
				'package_source'          => $package->get_source()->value,
				'package_source_revision' => $package->get_source_revision(),
				'request'                 => $request,
			);
		}

		if ( array() === $targets ) {
			return BulkPackageResult::queue( count( $action->identifiers ), 0, $skipped, 'not_required' );
		}

		$admission = $this->deployments->queue_manual_updates( $targets );
		if ( $admission['busy'] > 0 ) {
			$skipped['busy'] = ( $skipped['busy'] ?? 0 ) + $admission['busy'];
		}

		return BulkPackageResult::queue(
			count( $action->identifiers ),
			$admission['queued'],
			$skipped,
			$admission['runner_status']
		);
	}

	private function assert_lifetime( BulkPackageAction $action, Package $package ): void {
		$token = AdoptionIdentity::of( $package );
		if ( null === $token || ( $action->adoption_tokens[ (string) $package->get_identifier() ] ?? null ) !== $token ) {
			throw BulkPackageActionFailure::stale_selection();
		}
	}

	private function find( string $package_type, string $identifier ): Package {
		try {
			return 'plugin' === $package_type
				? $this->plugins->booster_plugin_from_file( $identifier )
				: $this->themes->booster_theme_from_stylesheet( $identifier );
		} catch ( PluginNotFound | ThemeNotFound ) {
			throw BulkPackageActionFailure::stale_selection();
		} catch ( PackageStorageFailure $failure ) {
			throw $failure;
		}
	}

	private function assert_ready( Package $package, bool $webhook_required, ?DeploymentPolicy $target_policy = null ): void {
		// #1176: setting Updates to Disabled is the one bulk action permitted when a provider or credential is unavailable.
		if ( DeploymentPolicy::DISABLED === $target_policy ) {
			return;
		}

		$provider_code      = $package->get_provider_code();
		$provider_available = null !== $provider_code && '' !== $provider_code && null !== $package->get_provider_repository_id();
		if ( $provider_available ) {
			try {
				$this->providers->get( $provider_code );
			} catch ( UnknownProvider ) {
				$provider_available = false;
			}
		}

		$webhooks_available = false;
		if ( $provider_available && $webhook_required ) {
			try {
				$this->providers->require_capability( (string) $provider_code, WebhookNormalizer::class );
				$webhooks_available = true;
			} catch ( UnsupportedProviderCapability ) {
				$webhooks_available = false;
			}
		}

		$credential_id        = $package->get_credential_id();
		$credential_available = $provider_available && PackageStatusProjection::requires_credential( $package )
			? $this->secrets->has_available_credential( (string) $provider_code, '' === $credential_id ? null : $credential_id )
			: true;

		$readiness = PackageStatusProjection::readiness(
			$package,
			null,
			$webhook_required,
			provider_available_override: $provider_available,
			credential_available_override: $credential_available,
			webhooks_available_override: $webhooks_available
		);

		match ( $readiness['blocking_reason'] ) {
			'provider_unavailable'   => throw BulkPackageActionFailure::unavailable_provider(),
			'webhook_unavailable'    => throw BulkPackageActionFailure::unavailable_webhook(),
			'credential_unavailable' => throw BulkPackageActionFailure::unavailable_credential(),
			default                  => null,
		};
	}

	/** @return array<string, mixed> */
	private function snapshot( Package $package ): array {
		return array(
			'package'                => (string) $package->get_identifier(),
			'repository'             => (string) $package->get_repository(),
			'branch'                 => (string) $package->get_branch(),
			'deployment_policy'      => $package->get_deployment_policy()->value,
			'provider'               => (string) $package->get_provider_code(),
			'provider_repository_id' => (string) $package->get_provider_repository_id(),
			'private'                => $package->get_private() ? 1 : 0,
			'credential_id'          => '' === $package->get_credential_id() ? null : $package->get_credential_id(),
			'subdirectory'           => $package->get_subdirectory(),
			'source'                 => $package->get_source()->value,
			'source_revision'        => $package->get_source_revision(),
			'adoption_token'         => AdoptionIdentity::of( $package ),
		);
	}

	/** @param array<string, int> $counts */
	private function increment( array &$counts, string $reason ): void {
		$counts[ $reason ] = ( $counts[ $reason ] ?? 0 ) + 1;
	}
}
