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
	private bool $notice_registered     = false;
	/** @param callable(string): bool $managed_package_exists
	 *  @param callable(): list<array<string, mixed>> $catalogue
	 *  @param (callable(): bool)|null $operation_allowed
	 */
	public function __construct(
		private ManagedReleaseUpdaterRegistrar $registrar,
		callable $managed_package_exists,
		callable $catalogue,
		?callable $operation_allowed = null
	) {
		$this->managed_package_exists = Closure::fromCallable( $managed_package_exists );
		$this->catalogue              = Closure::fromCallable( $catalogue );
		$this->operation_allowed      = null === $operation_allowed ? null : Closure::fromCallable( $operation_allowed );
	}
	public function register(): void {
		foreach ( ( $this->catalogue )() as $extension ) {
			if ( ! $this->valid( $extension ) ) {
				continue;
			}
			$plugin = $extension['plugin'];
			if ( ! $this->eligible( $extension ) ) {
				$this->suppress( $plugin, true );
				continue;
			}
			try {
				if ( ( $this->managed_package_exists )( $plugin ) ) {
					continue;
				}
				$admitted = $this->registrar->with_descriptor_admission( fn ( IdentityDescriptor $descriptor ): bool => $this->admits( $extension, $descriptor ) );
				if ( null === $admitted ) {
					$this->notice();
					$this->suppress( $plugin );
					continue;
				}
				if ( null !== $this->operation_allowed ) {
					$admitted = $admitted->with_operation_guard( $this->operation_allowed );
				}
				$target = $admitted->plugin( 'github', WP_PLUGIN_DIR . '/' . $plugin, $extension['repository'], $extension['repository_id'], 'prerelease', 'manual', null, PackageArtifactLimit::resolve() );
				if ( ! is_callable( array( $target, 'register' ) ) || ! $target->register() ) {
					$this->suppress( $plugin );
				}
			} catch ( Throwable $failure ) {
				BoosterLogger::log_exception(
					'Extension update target registration failed.',
					$failure,
					array(
						'operation' => 'register_extension_updates',
						'step'      => 'extension_updates',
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
		if ( null !== $this->operation_allowed && ! ( $this->operation_allowed )() ) {
			return false;
		}
		try {
			PackageMutationGuard::assert_package_mutation_allowed();
			$current = $this->current( $extension['plugin'] );
			if ( null === $current || ! $this->eligible( $current ) || ( $this->managed_package_exists )( $extension['plugin'] ) ) {
				return false;
			}
			$facts = $descriptor->to_array();
			return $current['release_version'] === $extension['release_version']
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
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'Extension update descriptor admission failed.',
				$failure,
				array(
					'operation' => 'admit_extension_update',
					'step'      => 'extension_updates',
				)
			);
			return false;
		}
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
		if ( ! $this->notice_registered && function_exists( 'add_action' ) ) {
			$this->notice_registered = true;
			add_action(
				'admin_notices',
				static function (): void {
					$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
					if ( ! is_object( $screen ) || ! in_array( $screen->id, array( 'plugins', \RAN\Admin\AdminRoutes::submenu_hook( 'ran-booster-extensions' ) ), true ) ) {
						return;
					}
					\RAN\Admin\BoosterNoticeScope::render(
						static function (): void {
							// The Extensions screen always loads the static Notice CSS; Plugins keeps the mounted markup.
							$booster = \RAN\Admin\BoosterNoticeScope::is_booster_screen();
							echo '<div class="' . esc_attr( 'notice notice-warning' . ( $booster ? ' inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning' : '' ) ) . '" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning" data-ran-booster-ui-notice-scope="global"><div' . ( $booster ? ' class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description"' : '' ) . ' data-ran-booster-ui-notice-content><p>' . esc_html__( 'Native extension updates are unavailable in this Booster build. Update Booster, or download the selected ZIP from More Details for manual replacement.', 'ran-booster' ) . '</p></div>' . ( $booster ? \RAN\Admin\Component\NoticeIcon::markup( 'warning' ) : '' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- NoticeIcon::markup() escapes its path data; every other value is escaped here.
						}
					);
				}
			);
		}
	}
}
