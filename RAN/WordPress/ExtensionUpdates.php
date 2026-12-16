<?php
/**
 * Native WordPress update registration and descriptor admission for catalogued Booster extensions.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\WordPress;

use Closure;
use RAN\Deployment\PackageMutationGuard;
use RAN\Logging\BoosterLogger;
use RAN\PackageArtifactLimit;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor;
use Throwable;

/** Registers catalogued Booster extensions with the shared release updater under strict descriptor admission. */
final class ExtensionUpdates {
	/** @var Closure(): list<array<string, mixed>> */
	private Closure $catalogue;
	/** @var Closure(string): bool */
	private Closure $managed_package_exists;
	/** @var (\Closure(): bool)|null */
	private ?Closure $operation_allowed = null;
	/** @var (\Closure(): void)|null */
	private ?Closure $on_unavailable = null;
	private bool $notice_registered  = false;
	/**
	 * @param callable(string): bool                $managed_package_exists
	 * @param callable(): list<array<string, mixed>> $catalogue
	 * @param (callable(): bool)|null               $operation_allowed
	 * @param (callable(): void)|null               $on_unavailable
	 */
	public function __construct(
		private ManagedReleaseUpdaterRegistrar $registrar,
		callable $managed_package_exists,
		callable $catalogue,
		?callable $operation_allowed = null,
		?callable $on_unavailable = null
	) {
		$this->managed_package_exists = Closure::fromCallable( $managed_package_exists );
		$this->catalogue              = Closure::fromCallable( $catalogue );
		$this->operation_allowed      = null === $operation_allowed ? null : Closure::fromCallable( $operation_allowed );
		$this->on_unavailable         = null === $on_unavailable ? null : Closure::fromCallable( $on_unavailable );
	}
	public function register(): void {
		foreach ( ( $this->catalogue )() as $extension ) {
			if ( ! $this->valid( $extension ) ) {
				continue;
			}
			$plugin = $extension['plugin'];
			$slug   = PackageDirectory::installed_slug( 'plugin', $plugin );
			if ( ! $this->eligible( $extension ) ) {
				$this->log_outcome( 'Extension update target suppressed.', 'register_extension_updates', $slug, 'ineligible' );
				$this->suppress( $plugin, true );
				continue;
			}
			try {
				if ( ( $this->managed_package_exists )( $plugin ) ) {
					continue;
				}
				$admitted = $this->registrar->with_descriptor_admission( fn ( IdentityDescriptor $descriptor ): bool => $this->admits( $extension, $descriptor ) );
				if ( null === $admitted ) {
					$this->log_outcome( 'Extension update target registration unavailable.', 'register_extension_updates', $slug, 'registrar_unavailable' );
					$this->notice();
					$this->suppress( $plugin );
					continue;
				}
				if ( null !== $this->operation_allowed ) {
					$admitted = $admitted->with_operation_guard( $this->operation_allowed );
				}
				$target     = $admitted->plugin( 'github', WP_PLUGIN_DIR . '/' . $plugin, $extension['repository'], $extension['repository_id'], 'prerelease', 'manual', null, PackageArtifactLimit::resolve() );
				$registered = is_callable( array( $target, 'register' ) ) && true === $target->register();
				$this->log_outcome( 'Extension update target registration finished.', 'register_extension_updates', $slug, $registered ? 'registered' : 'not_registered' );
				if ( ! $registered ) {
					$this->suppress( $plugin );
				}
			} catch ( Throwable $failure ) {
				BoosterLogger::log_exception(
					'Extension update target registration failed.',
					$failure,
					array(
						'operation'    => 'register_extension_updates',
						'step'         => 'extension_updates',
						'provider'     => 'github',
						'package_slug' => $slug,
					)
				);
				$this->suppress( $plugin );
			}
		}
	}
	/** @param array<string, mixed> $extension */
	private function valid( array $extension ): bool {
		foreach ( array( 'plugin', 'release_version', 'asset_sha256', 'repository', 'repository_id', 'canonical_update_uri', 'state' ) as $key ) {
			if ( ! is_string( $extension[ $key ] ?? null ) || '' === $extension[ $key ] ) {
				return false;
			}
		}
		return is_bool( $extension['compatible'] ?? null );
	}
	/** @param array<string, mixed> $extension */
	private function eligible( array $extension ): bool {
		return true === $extension['compatible'] && 'Not installed' !== $extension['state'];
	}
	/** @param array<string, mixed> $extension */
	private function admits( array $extension, IdentityDescriptor $descriptor ): bool {
		$slug = PackageDirectory::installed_slug( 'plugin', (string) ( $extension['plugin'] ?? '' ) );
		if ( null !== $this->operation_allowed && ! ( $this->operation_allowed )() ) {
			$this->log_outcome( 'Extension update descriptor admission refused.', 'admit_extension_update', $slug, 'operation_disallowed' );
			return false;
		}
		try {
			PackageMutationGuard::assert_package_mutation_allowed();
			$current = $this->current( $extension['plugin'] );
			if ( null === $current || ! $this->eligible( $current ) || ( $this->managed_package_exists )( $extension['plugin'] ) ) {
				$this->log_outcome( 'Extension update descriptor admission refused.', 'admit_extension_update', $slug, 'ineligible' );
				return false;
			}
			$facts   = $descriptor->to_array();
			$matches = $current['release_version'] === $extension['release_version']
				&& $current['asset_sha256'] === $extension['asset_sha256']
				&& $current['repository'] === $extension['repository']
				&& $current['repository_id'] === $extension['repository_id']
				&& $current['canonical_update_uri'] === $extension['canonical_update_uri']
				&& ( $facts['target_type'] ?? null ) === 'plugin'
				&& ( $facts['installed_package_identity'] ?? null ) === $extension['plugin']
				&& ( $facts['provider_code'] ?? null ) === 'github'
				&& ( $facts['repository_identity'] ?? null ) === $extension['repository_id']
				&& ( $facts['repository_locator'] ?? null ) === $extension['repository']
				&& ( $facts['canonical_update_uri'] ?? null ) === $extension['canonical_update_uri']
				&& ( $facts['tag'] ?? null ) === 'v' . $extension['release_version']
				&& ( $facts['version'] ?? null ) === $extension['release_version']
				&& ( $facts['artifact_sha256'] ?? null ) === $extension['asset_sha256'];
			if ( ! $matches ) {
				$this->log_outcome( 'Extension update descriptor admission refused.', 'admit_extension_update', $slug, 'descriptor_mismatch' );
			}

			return $matches;
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'Extension update descriptor admission failed.',
				$failure,
				array(
					'operation'    => 'admit_extension_update',
					'step'         => 'extension_updates',
					'provider'     => 'github',
					'package_slug' => $slug,
				)
			);
			return false;
		}
	}

	private function log_outcome( string $message, string $operation, string $slug, string $outcome_code ): void {
		BoosterLogger::log(
			$message,
			array(
				'operation'    => $operation,
				'step'         => 'extension_updates',
				'provider'     => 'github',
				'package_slug' => $slug,
				'outcome_code' => $outcome_code,
			)
		);
	}
	/** @return array<string, mixed>|null */
	private function current( string $plugin ): ?array {
		foreach ( ( $this->catalogue )() as $extension ) {
			if ( is_array( $extension ) && ( $extension['plugin'] ?? null ) === $plugin && $this->valid( $extension ) ) {
				return $extension;
			}
		}
		return null;
	}

	private function suppress( string $plugin, bool $check_managed = false ): void {
		if ( function_exists( 'add_filter' ) ) {
			add_filter(
				'site_transient_update_plugins',
				function ( mixed $transient ) use ( $plugin, $check_managed ): mixed {
					if ( ! is_object( $transient ) || ! isset( $transient->response ) || ! is_array( $transient->response ) || ! isset( $transient->response[ $plugin ] ) ) {
						return $transient;
					}
					if ( null !== $this->operation_allowed && ! ( $this->operation_allowed )() ) {
						unset( $transient->response[ $plugin ] );
						return $transient;
					}
					if ( $check_managed ) {
						try {
							$managed = ( $this->managed_package_exists )( $plugin );
						} catch ( Throwable $failure ) {
							BoosterLogger::log_exception(
								'Extension update ownership check failed.',
								$failure,
								array(
									'operation' => 'check_extension_ownership',
									'step'      => 'extension_updates',
								)
							);
							$managed = false;
						}
						if ( $managed ) {
							return $transient;
						}
					}
					unset( $transient->response[ $plugin ] );
					return $transient;
				},
				PHP_INT_MAX
			);
		}
	}

	private function notice(): void {
		if ( ! $this->notice_registered && null !== $this->on_unavailable ) {
			$this->notice_registered = true;
			( $this->on_unavailable )();
		}
	}
}
