<?php
/**
 * WordPress plugin persistence and installation lookup repository.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Storage;

use RAN\Deployment\DeploymentPolicy;
use RAN\Package;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WordPress\ManagedReleaseConfiguration;

/**
 * Resolves installed WordPress plugins and persists their managed Booster storage rows.
 *
 * @extends AbstractPackageRepository<Plugin>
 */
class PluginRepository extends AbstractPackageRepository {

	/**
	 * Read managed plugins keyed by identifier; substitutes may supply package lists.
	 *
	 * @return array<array-key, Package>
	 * @throws \InvalidArgumentException When saved management settings are invalid.
	 */
	public function all_booster_plugins(): array {
		include_once ABSPATH . 'wp-admin/includes/plugin.php';

		return $this->all_packages();
	}

	/**
	 * Read managed deployment targets without cleaning rows during an upgrade.
	 *
	 * @return array<string, Package>
	 */
	public function all_deployment_plugins( ?PackageSource $source = null ): array {
		include_once ABSPATH . 'wp-admin/includes/plugin.php';

		return $this->all_packages( $source );
	}

	/**
	 * @param mixed                $file  Identifier validated during package hydration.
	 * @param array<string, mixed> $input Editable package fields validated before persistence.
	 */
	public function edit_plugin( mixed $file, array $input ): PackageMutationResult {
		return $this->edit_package( $file, $input );
	}

	/**
	 * @param list<array<string, mixed>> $snapshots
	 * @return array{selected: int, changed: int, unchanged: int}
	 */
	public function set_plugin_deployment_policies( array $snapshots, DeploymentPolicy $policy ): array {
		return $this->set_deployment_policies( $snapshots, $policy );
	}

	public function disable_plugin_for_removal( Plugin $plugin ): PackageMutationResult {
		return $this->disable_package_for_removal( $plugin );
	}

	/**
	 * Locate an installed folder-based plugin by its exact directory slug.
	 *
	 * @throws PluginNotFound When no installed plugin folder matches `$slug`.
	 */
	public function from_slug( string $slug ): Plugin {
		/** @var array<string, array<string, mixed>> $plugins WordPress get_plugins() returns plugin headers keyed by file. */
		$plugins = get_plugins();

		foreach ( $plugins as $file => $plugin_info ) {
			// A slug names a plugin folder; a root single-file plugin has none.
			if ( '.' !== dirname( $file ) && PackageDirectory::installed_slug( 'plugin', $file ) === $slug ) {
				return Plugin::from_wp_array( $file, $plugin_info );
			}
		}

		throw $this->not_found_exception();
	}

	/**
	 * Load one managed plugin by its WordPress plugin file identifier.
	 *
	 * @param mixed $file Identifier validated during package hydration.
	 * @return Plugin
	 * @throws PluginNotFound
	 * @throws PackageStorageFailure
	 * @throws \InvalidArgumentException When saved management settings are invalid.
	 */
	public function booster_plugin_from_file( mixed $file ): Package {
		include_once ABSPATH . 'wp-admin/includes/plugin.php';

		return $this->managed_package( $file );
	}

	/** @throws PluginNotFound */
	public function installed_plugin_from_file( string $file ): Plugin {
		include_once ABSPATH . 'wp-admin/includes/plugin.php';
		if ( ! $this->package_exists( $file ) ) {
			throw $this->not_found_exception();
		}

		return $this->package_from_installation( $file );
	}

	public function adopt( Plugin $plugin ): PackageMutationResult {
		return $this->adopt_package( $plugin );
	}

	public function adopt_release(
		Plugin $plugin,
		ManagedReleaseConfiguration $configuration,
		int $user_id
	): PackageMutationResult {
		return $this->adopt_release_package( $plugin, $configuration, $user_id );
	}

	public function is_installed( string $identifier ): bool {
		return $this->package_exists( $identifier );
	}

	protected function package_type(): int {
		return 1;
	}

	protected function package_exists( string $identifier ): bool {
		if ( '' === trim( $identifier ) ) {
			return false;
		}

		if ( ! function_exists( __NAMESPACE__ . '\\get_plugins' ) && ! function_exists( 'get_plugins' ) ) {
			include_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return isset( get_plugins()[ $identifier ] );
	}

	protected function package_from_installation( string $identifier ): Plugin {
		return Plugin::from_wp_array(
			$identifier,
			get_plugin_data( WP_PLUGIN_DIR . '/' . $identifier, false, false )
		);
	}

	protected function not_found_exception(): PluginNotFound {
		return PluginNotFound::for_identifier();
	}
}
