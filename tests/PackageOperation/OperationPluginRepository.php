<?php
/**
 * Plugin repository test double for package operation tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\PackageOperation;

use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentPolicy;
use RAN\Plugin;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\WordPress\ManagedReleaseConfiguration;

final class OperationPluginRepository extends PluginRepository {
	public ?Plugin $stored                                = null;
	/** @var array<string, mixed> */ public array $edited = array();
	public bool $installed                                = true;
	public bool $unmanaged                                = false;
	public ?string $unlinked                              = null;
	public ?string $requested_slug                        = null;
	public bool $exact_slug                               = false;
	public ?\Throwable $unlink_failure                    = null;
	public ?Plugin $fresh_after_mutation                  = null;
	public ?PackageMutationResult $adoption_result        = null;
	public int $release_adoptions                         = 0;
	public bool $management_record                        = false;

	public function __construct( public Plugin $package ) {}

	/** @phpstan-pure */
	public function has_management_record( mixed $identifier ): bool {
		unset( $identifier );

		return $this->management_record;
	}

	public function from_slug( $slug ) {
		$this->requested_slug = (string) $slug;
		if ( $this->exact_slug && $this->package->get_slug() !== $slug ) {
			throw new PluginNotFound( 'Couldn\'t find plugin.' );
		}
		return $this->package;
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

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of booster_plugin_from_file retains the production method contract; these inputs do not affect this controlled result.
	public function booster_plugin_from_file( $file ) {
		if ( $this->unmanaged ) {
			throw $this->not_found_exception();
		}
		return null !== $this->fresh_after_mutation && ( null !== $this->stored || array() !== $this->edited )
			? $this->fresh_after_mutation
			: $this->package;
	}

	public function store( Plugin $plugin ): PackageMutationResult {
		$this->stored = $plugin;
		return PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}

	public function adopt( Plugin $plugin ): PackageMutationResult {
		$this->stored = $plugin;
		return $this->adoption_result ?? PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed -- The fixture implementation of edit_plugin retains the production method contract; these inputs do not affect this controlled result.
	public function edit_plugin( $file, $input ): PackageMutationResult {
		$this->edited = $input;
		$this->package->set_repository( $input['repository'] );
		$this->package->set_deployment_policy( DeploymentPolicy::from_database( $input['deployment_policy'] ) );
		$this->package->set_subdirectory( $input['subdirectory'] );
		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}

	public function disable_plugin_for_removal( Plugin $plugin ): PackageMutationResult {
		unset( $plugin );
		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}

	/** @param string $file */
	public function record_recovery_unlink( $file ): PackageMutationResult {
		if ( null !== $this->unlink_failure ) {
			throw $this->unlink_failure;
		}
		$this->unlinked = (string) $file;
		return PackageMutationResult::changed( PackageStorageOperation::DELETE );
	}

	/** @return array{id:string,package:string,type:int,adoption_token:string,source:string,digest:string} */
	public function recovery_record( string $identifier ): array {
		return array(
			'id'             => '1',
			'package'        => $identifier,
			'type'           => 1,
			'adoption_token' => AdoptionIdentity::of( $this->package ) ?? '',
			'source'         => $this->package->get_source()->value,
			'digest'         => hash( 'sha256', $identifier ),
		);
	}

	/** @param callable():void $guard */
	public function recover_unlink( string $identifier, string $expected_token, string $expected_record_digest, callable $guard ): PackageMutationResult {
		if ( AdoptionIdentity::of( $this->package ) !== $expected_token || hash( 'sha256', $identifier ) !== $expected_record_digest ) {
			throw new \RuntimeException( 'The fixture rejected stale management.' );
		}
		$guard();
		return $this->record_recovery_unlink( $identifier );
	}

	public function is_installed( string $identifier ): bool {
		unset( $identifier );
		return $this->installed;
	}
}
