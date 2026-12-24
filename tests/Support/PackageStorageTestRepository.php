<?php
/**
 * Shared concrete AbstractPackageRepository test double and canonical stored-row builder.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Support;

use RAN\AbstractPackage;
use RAN\Deployment\DeploymentPolicy;
use RAN\Package;
use RAN\PackageSource;
use RAN\Storage\AbstractPackageRepository;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RuntimeException;
use Throwable;

/**
 * Exposes protected AbstractPackageRepository write/read methods for isolated storage and deployment tests.
 *
 * @extends AbstractPackageRepository<Package>
 */
final class PackageStorageTestRepository extends AbstractPackageRepository {

	public function __construct( Database $database, private int $type = 1 ) {
		parent::__construct( $database );
	}

	/**
	 * Build one 14-column stored `ran_booster_packages` row using realistic `$wpdb` string scalars.
	 *
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	public static function stored_row( array $overrides = array() ): array {
		return array_replace(
			array(
				'id'                     => 1,
				'package'                => 'example/example.php',
				'package_type'           => 1,
				'repository'             => 'owner/example',
				'branch'                 => 'main',
				'provider'               => 'gh',
				'provider_repository_id' => 'repository-id',
				'adoption_token'         => 'gh:repository-id:12345678-1234-4234-8234-123456789abc',
				'private'                => '0',
				'credential_id'          => null,
				'subdirectory'           => null,
				'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
				'source'                 => PackageSource::BRANCH->value,
				'source_revision'        => '1',
			),
			$overrides
		);
	}

	public function adopt_for_test( Package $package ): PackageMutationResult {
		return $this->adopt_package( $package );
	}

	/** @param array<string, mixed> $input */
	public function edit_for_test( string $identifier, array $input ): PackageMutationResult {
		return $this->edit_package( $identifier, $input );
	}

	public function find_for_test( string $identifier ): Package {
		return $this->managed_package( $identifier );
	}

	protected function package_type(): int {
		return $this->type;
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of package_exists retains the production method contract; these inputs do not affect this controlled result.
	protected function package_exists( string $identifier ): bool {
		return true;
	}

	protected function package_from_installation( string $identifier ): Package {
		return new class( $identifier ) extends AbstractPackage {

			public function __construct( private readonly string $identifier = '' ) {
			}

			public function get_identifier(): string {
				return $this->identifier;
			}
		};
	}

	protected function not_found_exception(): Throwable {
		return new RuntimeException( 'Package not found.' );
	}
}
