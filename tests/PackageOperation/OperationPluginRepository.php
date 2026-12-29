<?php
/**
 * Plugin repository test double for package operation tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\PackageOperation;

use RAN\Plugin;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginRepository;
use RAN\WordPress\ManagedReleaseConfiguration;

final class OperationPluginRepository extends PluginRepository {
	use OperationPackageRepositoryBehavior;

	public ?Plugin $stored                         = null;
	public bool $unmanaged                         = false;
	public ?Plugin $fresh_after_mutation           = null;
	public ?PackageMutationResult $adoption_result = null;
	public bool $management_record                 = false;

	public function __construct( public Plugin $package ) {}

	/** @phpstan-pure */
	public function has_management_record( mixed $identifier ): bool {
		unset( $identifier );
		return $this->management_record;
	}

	public function from_slug( string $slug ): Plugin {
		return $this->resolve_slug( $slug, $this->package );
	}

	public function installed_plugin_from_file( string $file ): Plugin {
		unset( $file );
		if ( ! $this->installed ) {
			throw new \RuntimeException( 'The fixture package disappeared.' );
		}
		return $this->package;
	}

	public function adopt_release( Plugin $plugin, ManagedReleaseConfiguration $configuration, int $user_id ): PackageMutationResult {
		unset( $configuration, $user_id );
		++$this->release_adoptions;
		$this->stored = $plugin;
		return PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}

	public function booster_plugin_from_file( mixed $file ): Plugin {
		unset( $file );
		if ( $this->unmanaged ) {
			throw $this->not_found_exception();
		}
		return $this->read_managed( $this->package, $this->fresh_after_mutation, $this->stored );
	}

	public function adopt( Plugin $plugin ): PackageMutationResult {
		$this->stored = $plugin;
		return $this->adoption_result ?? PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}

	public function edit_plugin( $file, $input ): PackageMutationResult {
		unset( $file );
		return $this->apply_fixture_edit( $input );
	}

	public function disable_plugin_for_removal( Plugin $plugin ): PackageMutationResult {
		unset( $plugin );
		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}
}
