<?php
/**
 * In-memory PluginRepository test double recording prospective release adoptions.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\AddOn\ProspectiveRelease;

use RAN\Plugin;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginRepository;
use RAN\WordPress\ManagedReleaseConfiguration;
use RuntimeException;

final class ProspectivePluginRepository extends PluginRepository {

	public int $adoption_calls                                 = 0;
	public int $adoption_user_id                               = 0;
	public ?Plugin $adopted_package                            = null;
	public ?ManagedReleaseConfiguration $adopted_configuration = null;
	public PackageMutationResult $adoption_result;
	public bool $installed                   = false;
	public bool $managed                     = false;
	public bool $installed_package_available = true;
	public string $installed_version         = '1.2.3';

	public function __construct() {
		$this->adoption_result = PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}

	public function is_installed( string $identifier ): bool {
		unset( $identifier );

		return $this->installed;
	}

	/** @phpstan-pure */
	public function has_management_record( mixed $identifier ): bool {
		unset( $identifier );

		return $this->managed;
	}

	public function installed_plugin_from_file( string $file ): Plugin {
		if ( ! $this->installed_package_available ) {
			throw new RuntimeException( 'The installed plugin is unavailable.' );
		}

		return new class( $file, $this->installed_version ) extends Plugin {
			public function __construct( string $file = '', string $version = '' ) {
				$this->file    = $file;
				$this->name    = 'Example';
				$this->version = $version;
			}
		};
	}

	public function adopt_release(
		Plugin $plugin,
		ManagedReleaseConfiguration $configuration,
		int $user_id
	): PackageMutationResult {
		++$this->adoption_calls;
		$this->adopted_package       = $plugin;
		$this->adopted_configuration = $configuration;
		$this->adoption_user_id      = $user_id;

		return $this->adoption_result;
	}
}
