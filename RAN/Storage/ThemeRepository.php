<?php
/**
 * WordPress theme persistence and installation lookup repository.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Storage;

use RAN\Deployment\DeploymentPolicy;
use RAN\Package;
use RAN\PackageSource;
use RAN\Theme;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WordPress\ManagedReleaseConfiguration;
use WP_Theme;

/**
 * Resolves installed WordPress themes and persists their managed Booster storage rows.
 *
 * @extends AbstractPackageRepository<Theme>
 */
class ThemeRepository extends AbstractPackageRepository {

	/** @return array<string, Theme> */
	public function all_booster_themes(): array {
		return $this->all_packages();
	}

	/**
	 * Read managed deployment targets without cleaning rows during an upgrade.
	 *
	 * @return array<string, Package>
	 */
	public function all_deployment_themes( ?PackageSource $source = null ): array {
		return $this->all_packages( $source );
	}

	/**
	 * @param mixed                $stylesheet Identifier validated during package hydration.
	 * @param array<string, mixed> $input      Editable package fields validated before persistence.
	 */
	public function edit_theme( mixed $stylesheet, array $input ): PackageMutationResult {
		return $this->edit_package( $stylesheet, $input );
	}

	/**
	 * @param list<array<string, mixed>> $snapshots
	 * @return array{selected: int, changed: int, unchanged: int}
	 */
	public function set_theme_deployment_policies( array $snapshots, DeploymentPolicy $policy ): array {
		return $this->set_deployment_policies( $snapshots, $policy );
	}

	public function disable_theme_for_removal( Theme $theme ): PackageMutationResult {
		return $this->disable_package_for_removal( $theme );
	}

	/**
	 * Locate an installed theme by its stylesheet directory name.
	 *
	 * @throws ThemeNotFound When WordPress cannot resolve an error-free theme for `$slug`.
	 */
	public function from_slug( string $slug ): Theme {
		$wp_theme = wp_get_theme( $slug );
		if ( ! $wp_theme->exists() || false !== $wp_theme->errors() ) {
			throw $this->not_found_exception();
		}

		return Theme::from_wp_theme_object( $this->installed_wp_theme( $slug, $wp_theme ) );
	}

	/**
	 * Load one managed theme by its WordPress stylesheet identifier.
	 *
	 * @param mixed $stylesheet Identifier validated during package hydration.
	 * @return Theme
	 * @throws ThemeNotFound
	 * @throws PackageStorageFailure
	 * @throws \InvalidArgumentException When saved management settings are invalid.
	 */
	public function booster_theme_from_stylesheet( mixed $stylesheet ): Package {
		return $this->managed_package( $stylesheet );
	}

	/** @throws ThemeNotFound */
	public function installed_theme_from_stylesheet( string $stylesheet ): Theme {
		if ( ! $this->package_exists( $stylesheet ) ) {
			throw $this->not_found_exception();
		}

		return $this->package_from_installation( $stylesheet );
	}

	public function adopt( Theme $theme ): PackageMutationResult {
		return $this->adopt_package( $theme );
	}

	public function adopt_release(
		Theme $theme,
		ManagedReleaseConfiguration $configuration,
		int $user_id
	): PackageMutationResult {
		return $this->adopt_release_package( $theme, $configuration, $user_id );
	}

	public function is_installed( string $identifier ): bool {
		return $this->package_exists( $identifier );
	}

	protected function package_type(): int {
		return 2;
	}

	protected function package_exists( string $identifier ): bool {
		if ( '' === trim( $identifier ) ) {
			return false;
		}
		$theme = wp_get_theme( $identifier );

		return $theme->exists() && false === $theme->errors();
	}

	protected function package_from_installation( string $identifier ): Theme {
		return Theme::from_wp_theme_object( $this->installed_wp_theme( $identifier, wp_get_theme( $identifier ) ) );
	}

	/**
	 * On a case-insensitive filesystem WordPress resolves a differently-cased name to the installed
	 * folder but keeps the spelling it was given, so record the folder's own spelling.
	 */
	private function installed_wp_theme( string $name, WP_Theme $resolved ): WP_Theme {
		$themes = wp_get_themes();
		if ( isset( $themes[ $name ] ) ) {
			return $themes[ $name ];
		}
		foreach ( $themes as $stylesheet => $installed ) {
			if ( PackageDirectory::names_collide( (string) $stylesheet, $name ) ) {
				return $installed;
			}
		}

		return $resolved;
	}

	protected function not_found_exception(): ThemeNotFound {
		return ThemeNotFound::for_identifier();
	}
}
