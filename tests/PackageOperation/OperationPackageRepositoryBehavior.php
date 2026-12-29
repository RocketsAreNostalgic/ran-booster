<?php
/**
 * Shared fixture state and recovery behavior for package operation repository test doubles.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\PackageOperation;

use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentPolicy;
use RAN\Package;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;

trait OperationPackageRepositoryBehavior {
	/** @var array<string, mixed> */
	public array $edited               = array();
	public bool $installed             = true;
	public ?string $unlinked           = null;
	public ?string $requested_slug     = null;
	public bool $exact_slug            = false;
	public ?\Throwable $unlink_failure = null;
	public int $release_adoptions      = 0;

	/**
	 * @template T of Package
	 * @param T $package
	 * @return T
	 */
	private function resolve_slug( string $slug, Package $package ): Package {
		$this->requested_slug = $slug;
		if ( $this->exact_slug && $package->get_slug() !== $slug ) {
			throw $this->not_found_exception();
		}
		return $package;
	}

	/**
	 * @template T of Package
	 * @param T      $package
	 * @param T|null $fresh
	 * @return T
	 */
	private function read_managed( Package $package, ?Package $fresh, ?Package $stored ): Package {
		return null !== $fresh && ( null !== $stored || array() !== $this->edited ) ? $fresh : $package;
	}

	/** @param array<string, mixed> $input */
	private function apply_fixture_edit( array $input ): PackageMutationResult {
		$this->edited = $input;
		$this->package->set_repository( $input['repository'] );
		$this->package->set_deployment_policy( DeploymentPolicy::from_database( $input['deployment_policy'] ) );
		$this->package->set_subdirectory( $input['subdirectory'] );
		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}

	/** @param string $identifier */
	public function record_recovery_unlink( $identifier ): PackageMutationResult {
		if ( null !== $this->unlink_failure ) {
			throw $this->unlink_failure;
		}
		$this->unlinked = (string) $identifier;
		return PackageMutationResult::changed( PackageStorageOperation::DELETE );
	}

	/** @return array{id:string,package:string,type:int,adoption_token:string,source:string,digest:string} */
	public function recovery_record( string $identifier ): array {
		return array(
			'id'             => '1',
			'package'        => $identifier,
			'type'           => $this->package_type(),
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
