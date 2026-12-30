<?php
/**
 * Local target-state classification for Transporter Blueprint packages before provider verification.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Portability;

use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\PackageSourceGate;
use RAN\Package;
use RAN\PackageConnectionEligibility;
use RAN\PackageSource;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\UpdaterSupport\V1\PackageDirectory;

/** Classifies current local package state before any provider access. */
final readonly class BlueprintReviewer {

	public function __construct(
		private PluginRepository $plugins,
		private ThemeRepository $themes,
		private ManagedReleaseStore $releases = new ManagedReleaseStore(),
		private ?WordPressUpdaterLock $updater_lock = null,
		private ?RepositorySourceGuard $source_guard = null
	) {
	}

	/**
	 * Reports whether the shared WordPress updater lock is occupied without mutating or reclaiming it.
	 */
	public function updater_lock_occupied(): bool {
		try {
			return ( $this->updater_lock ?? new WordPressUpdaterLock() )->is_occupied( include_expired: false );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/** Reports whether the target plugin or theme is currently installed on this site. */
	public function is_installed( BlueprintPackage $package ): bool {
		return ( 'plugin' === $package->type ? $this->plugins : $this->themes )->is_installed( $package->identifier );
	}

	/**
	 * Reads locally installed package display name and Update URI header from WordPress for adoption review.
	 *
	 * @return array{name:string,update_uri:string}|null
	 */
	public function installed_package_identity( BlueprintPackage $package ): ?array {
		try {
			if ( 'plugin' === $package->type ) {
				if ( ! function_exists( 'get_plugins' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
					include_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				if ( ! function_exists( 'get_plugins' ) ) {
					return null;
				}
				$headers = \get_plugins()[ $package->identifier ] ?? null;
				if ( ! is_array( $headers ) ) {
					return null;
				}

				return array(
					'name'       => is_string( $headers['Name'] ?? null ) ? trim( $headers['Name'] ) : '',
					'update_uri' => is_string( $headers['UpdateURI'] ?? null ) ? trim( $headers['UpdateURI'] ) : '',
				);
			}
			if ( ! function_exists( 'wp_get_theme' ) ) {
				return null;
			}
			$theme = \wp_get_theme( $package->identifier );
			if ( ! is_object( $theme ) || ! method_exists( $theme, 'exists' ) || ! method_exists( $theme, 'errors' ) || ! method_exists( $theme, 'get' )
				|| ! $theme->exists() || false !== $theme->errors() ) {
				return null;
			}
			$name       = $theme->get( 'Name' );
			$update_uri = $theme->get( 'UpdateURI' );

			return array(
				'name'       => is_string( $name ) ? trim( $name ) : '',
				'update_uri' => is_string( $update_uri ) ? trim( $update_uri ) : '',
			);
		} catch ( \Throwable ) {
			return null;
		}
	}

	/**
	 * Classifies every Blueprint package before remote verification, blocking actionable
	 * rows when conflicting deployment plugins are active, Branch sources are turned off,
	 * or the WordPress updater lock is occupied, while keeping already-managed credential
	 * recovery unaffected.
	 *
	 * @return list<BlueprintPlanItem>
	 */
	public function review( PackageBlueprint $blueprint ): array {
		$coexistence_blocked = WpPusherCoexistencePolicy::conflict_active();
		$branch_paused       = PackageSourceGate::pauses( PackageSource::BRANCH );
		$lock_occupied       = $this->updater_lock_occupied();

		return array_map(
			function ( BlueprintPackage $package ) use ( $coexistence_blocked, $branch_paused, $lock_occupied ): BlueprintPlanItem {
				$item = $this->review_package( $package );
				if ( ! in_array( $item->action, array( TargetPackageAction::INSTALL, TargetPackageAction::ADOPT ), true ) ) {
					return $item;
				}
				if ( $coexistence_blocked ) {
					return new BlueprintPlanItem( $package, TargetPackageAction::BLOCKED, TargetPackageReason::CONFLICTING_PLUGIN_ACTIVE );
				}
				if ( $branch_paused && null === $package->release_configuration ) {
					return new BlueprintPlanItem( $package, TargetPackageAction::BLOCKED, TargetPackageReason::BRANCH_SOURCES_PAUSED );
				}
				if ( $lock_occupied ) {
					return new BlueprintPlanItem( $package, TargetPackageAction::BLOCKED, TargetPackageReason::LOCK_UNAVAILABLE );
				}

				return $item;
			},
			$blueprint->packages
		);
	}

	/**
	 * Assess only the supplied subset; no omitted entry reserves a repository.
	 * Destination management and provider identity still require fresh checks.
	 *
	 * @return array<int, true> Conflicting package indexes.
	 */
	public function repository_conflicts( PackageBlueprint $blueprint ): array {
		$groups    = array();
		$conflicts = array();
		foreach ( $blueprint->packages as $index => $package ) {
			$key                      = $package->provider . "\0" . $package->provider_repository_id;
			$groups[ $key ][ $index ] = null === $package->release_configuration ? PackageSource::BRANCH : PackageSource::RELEASE_ASSET;
		}
		foreach ( $groups as $group ) {
			if ( RepositorySourceGuard::sources_conflict( array_values( $group ) ) ) {
				foreach ( $group as $index => $unused ) {
					$conflicts[ $index ] = true;
				}
			}
		}
		return $conflicts;
	}

	public function review_package( BlueprintPackage $blueprint, ?Package &$managed_package = null ): BlueprintPlanItem {
		$managed_package = null;
		if ( null !== $blueprint->release_configuration && null !== $blueprint->selection ) {
			return new BlueprintPlanItem( $blueprint, TargetPackageAction::BLOCKED, TargetPackageReason::UNSUPPORTED_BLUEPRINT_OPERATION );
		}
		if ( self::targets_booster( $blueprint ) ) {
			return new BlueprintPlanItem( $blueprint, TargetPackageAction::BLOCKED, TargetPackageReason::SELF_UPDATE_BLOCKED );
		}
		$item = $this->review_local_package( $blueprint, $managed_package );
		if ( null !== $blueprint->selection && TargetPackageAction::INSTALL !== $item->action ) {
			return new BlueprintPlanItem( $blueprint, TargetPackageAction::BLOCKED, TargetPackageReason::UNSUPPORTED_BLUEPRINT_OPERATION );
		}
		if ( ! in_array( $item->action, array( TargetPackageAction::INSTALL, TargetPackageAction::ADOPT ), true ) ) {
			return $item;
		}
		if ( ! PackageConnectionEligibility::is_supported_identifier( $blueprint->type, $blueprint->identifier ) ) {
			return new BlueprintPlanItem( $blueprint, TargetPackageAction::BLOCKED, TargetPackageReason::UNSUPPORTED_PACKAGE_LAYOUT );
		}
		// Branch installs land in deployment_slug(); branch adoptions require the installed folder to match installation_slug().
		if ( null === $blueprint->release_configuration
			&& ( TargetPackageAction::INSTALL === $item->action
				? ! self::installs_under_its_folder( $blueprint )
				: ! self::adopts_under_its_folder( $blueprint ) ) ) {
			return new BlueprintPlanItem( $blueprint, TargetPackageAction::BLOCKED, TargetPackageReason::PACKAGE_FOLDER_MISMATCH );
		}
		if ( $this->repository_source_conflicts( $blueprint ) ) {
			return new BlueprintPlanItem( $blueprint, TargetPackageAction::BLOCKED, TargetPackageReason::REPOSITORY_SOURCE_CONFLICT );
		}

		return $item;
	}

	private static function targets_booster( BlueprintPackage $package ): bool {
		if ( PackageMutationGuard::is_booster_plugin_file( $package->identifier )
			|| PackageMutationGuard::is_booster_extension_plugin_file( $package->identifier ) ) {
			return true;
		}
		if ( 'plugin' !== $package->type || ! str_contains( $package->identifier, '/' ) ) {
			return false;
		}
		try {
			return PackageMutationGuard::is_booster_folder( 'plugin', PackageDirectory::installed_slug( 'plugin', $package->identifier ) );
		} catch ( \InvalidArgumentException ) {
			return false;
		}
	}

	private static function installs_under_its_folder( BlueprintPackage $package ): bool {
		try {
			$folder = PackageDirectory::installed_slug( $package->type, $package->identifier );

			return PackageDirectory::installed_folder_matches( $folder, PackageDirectory::deployment_slug( $folder, $package->subdirectory ) );
		} catch ( \InvalidArgumentException ) {
			return false;
		}
	}

	private static function adopts_under_its_folder( BlueprintPackage $package ): bool {
		try {
			$folder = PackageDirectory::installed_slug( $package->type, $package->identifier );

			return PackageDirectory::installed_folder_matches( $folder, PackageDirectory::installation_slug( $folder, $package->subdirectory ) );
		} catch ( \InvalidArgumentException ) {
			return false;
		}
	}

	private function repository_source_conflicts( BlueprintPackage $blueprint ): bool {
		if ( null === $this->source_guard ) {
			global $wpdb;
			if ( ! is_object( $wpdb ) ) {
				return false;
			}
		}
		$guard = $this->source_guard ?? new RepositorySourceGuard();
		try {
			$assessment = $guard->assess(
				$blueprint->provider,
				$blueprint->provider_repository_id,
				'plugin' === $blueprint->type ? 1 : 2,
				$blueprint->identifier,
				null === $blueprint->release_configuration ? PackageSource::BRANCH : PackageSource::RELEASE_ASSET
			);
		} catch ( PackageStorageFailure $failure ) {
			if ( $failure->is_database_unsupported() ) {
				throw $failure;
			}
			return false;
		} catch ( \Throwable ) {
			return false;
		}

		return ! $assessment['allowed'] && 'repository_source_unavailable' !== $assessment['code'];
	}

	private function review_local_package( BlueprintPackage $blueprint, ?Package &$managed_package = null, ?ManagedReleaseConfiguration &$managed_release = null ): BlueprintPlanItem {
		$managed_package = null;
		$managed_release = null;
		$repository      = 'plugin' === $blueprint->type ? $this->plugins : $this->themes;
		$installed       = $repository->is_installed( $blueprint->identifier );
		$managed         = $repository->has_management_record( $blueprint->identifier );

		if ( ! $installed ) {
			return new BlueprintPlanItem(
				$blueprint,
				$managed ? TargetPackageAction::PROTECTED : TargetPackageAction::INSTALL,
				$managed ? TargetPackageReason::STALE_MANAGEMENT : TargetPackageReason::NONE
			);
		}

		if ( ! $managed ) {
			return new BlueprintPlanItem( $blueprint, TargetPackageAction::ADOPT, TargetPackageReason::NONE );
		}

		try {
			$package         = 'plugin' === $blueprint->type
				? $this->plugins->booster_plugin_from_file( $blueprint->identifier )
				: $this->themes->booster_theme_from_stylesheet( $blueprint->identifier );
			$managed_package = $package;
		} catch ( PackageStorageFailure $failure ) {
			if ( $failure->is_database_unsupported() ) {
				throw $failure;
			}
			return new BlueprintPlanItem(
				$blueprint,
				TargetPackageAction::PROTECTED,
				'ran_booster_storage_duplicate_package' === $failure->get_diagnostic_id()
					? TargetPackageReason::MANAGEMENT_CONFLICT
					: TargetPackageReason::MALFORMED_MANAGEMENT
			);
		} catch ( PluginNotFound | ThemeNotFound ) {
			return new BlueprintPlanItem( $blueprint, TargetPackageAction::PROTECTED, TargetPackageReason::STALE_MANAGEMENT );
		}

		return $this->managed_result( $blueprint, $package, $managed_release );
	}

	/**
	 * Local configuration observations only; this does not authorize an action.
	 *
	 * @return array{state:string,current:?array<string,mixed>,requested:array<string,mixed>,differences:list<string>,requested_selection:?array<string,mixed>,installed_equality:string,source_access:string,package_inspection:string}
	 */
	public function compare_local( BlueprintPackage $blueprint ): array {
		$managed = null;
		$release = null;
		$result  = array(
			'state'               => 'unavailable',
			'current'             => null,
			'requested'           => self::configuration( $blueprint ),
			'differences'         => array(),
			'requested_selection' => $blueprint->selection,
			'installed_equality'  => 'unknown',
			'source_access'       => 'not_checked',
			'package_inspection'  => 'not_checked',
		);
		try {
			$item = $this->review_local_package( $blueprint, $managed, $release );
			if ( null === $managed ) {
				$result['state'] = match ( $item->action ) {
					TargetPackageAction::INSTALL => 'absent',
					TargetPackageAction::ADOPT => 'unmanaged',
					default => 'unavailable',
				};
				return $result;
			}
			$current = BlueprintPackage::from_managed_package( $blueprint->type, $managed, $release );
		} catch ( PackageStorageFailure $failure ) {
			if ( $failure->is_database_unsupported() ) {
				throw $failure;
			}
			return $result;
		} catch ( \InvalidArgumentException | \RuntimeException ) {
			return $result;
		}
		$result['current'] = self::configuration( $current );
		foreach ( $result['requested'] as $key => $value ) {
			if ( $result['current'][ $key ] !== $value ) {
				$result['differences'][] = $key;
			}
		}
		$result['state'] = array() === $result['differences'] ? 'matching' : 'different';
		return $result;
	}

	/** @return array<string, mixed> */
	private static function configuration( BlueprintPackage $package ): array {
		$configuration = $package->to_array();
		unset( $configuration['display_name'], $configuration['selection'], $configuration['requirements'] );
		return $configuration;
	}

	private function managed_result( BlueprintPackage $blueprint, Package $package, ?ManagedReleaseConfiguration &$managed_release = null ): BlueprintPlanItem {
		$managed_release = null;
		$source          = $package->get_source();
		if ( PackageSource::RELEASE_ASSET === $source ) {
			try {
				$release = $this->releases->configuration( $blueprint->type, $blueprint->identifier );
			} catch ( PackageStorageFailure $failure ) {
				if ( $failure->is_database_unsupported() ) {
					throw $failure;
				}
				return new BlueprintPlanItem( $blueprint, TargetPackageAction::PROTECTED, TargetPackageReason::MALFORMED_MANAGEMENT );
			} catch ( \InvalidArgumentException | \RuntimeException ) {
				return new BlueprintPlanItem( $blueprint, TargetPackageAction::PROTECTED, TargetPackageReason::MALFORMED_MANAGEMENT );
			}
			if ( null === $release ) {
				return new BlueprintPlanItem( $blueprint, TargetPackageAction::PROTECTED, TargetPackageReason::MALFORMED_MANAGEMENT );
			}
			$managed_release = $release;
		} else {
			$release = null;
		}

		try {
			$matches = $blueprint->same_management_as( BlueprintPackage::from_managed_package( $blueprint->type, $package, $release ) );
		} catch ( \InvalidArgumentException ) {
			return new BlueprintPlanItem( $blueprint, TargetPackageAction::PROTECTED, TargetPackageReason::MALFORMED_MANAGEMENT );
		}

		return new BlueprintPlanItem(
			$blueprint,
			$matches ? TargetPackageAction::MANAGED : TargetPackageAction::PROTECTED,
			$matches ? TargetPackageReason::ALREADY_MANAGED : TargetPackageReason::MANAGEMENT_CONFLICT
		);
	}
}
