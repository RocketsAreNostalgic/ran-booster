<?php
/**
 * Theme repository test double for package operation tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\PackageOperation;

use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentPolicy;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\Theme;
use RAN\WordPress\ManagedReleaseConfiguration;

final class OperationThemeRepository extends ThemeRepository {
	public ?Theme $stored                                 = null;
	/** @var array<string, mixed> */ public array $edited = array();
	public bool $installed                                = true;
	public ?string $unlinked                              = null;
	public ?string $requested_slug                        = null;
	public bool $exact_slug                               = false;
	public ?Theme $fresh_after_mutation                   = null;
	public int $release_adoptions                         = 0;

	public function __construct( public Theme $package ) {}

	public function from_slug( $slug ) {
		$this->requested_slug = (string) $slug;
		if ( $this->exact_slug && $this->package->get_slug() !== $slug ) {
			throw new ThemeNotFound( 'Couldn\'t find theme.' );
		}
		return $this->package;
	}

	public function installed_theme_from_stylesheet( string $stylesheet ): Theme {
		unset( $stylesheet );
		return $this->package;
	}

	public function adopt_release( Theme $theme, ManagedReleaseConfiguration $configuration, int $user_id ): PackageMutationResult {
		unset( $configuration, $user_id );
		++$this->release_adoptions;
		$this->stored = $theme;
		return PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of booster_theme_from_stylesheet retains the production method contract; these inputs do not affect this controlled result.
	public function booster_theme_from_stylesheet( $stylesheet ) {
		return null !== $this->fresh_after_mutation && ( null !== $this->stored || array() !== $this->edited )
			? $this->fresh_after_mutation
			: $this->package;
	}

	public function store( Theme $theme ): PackageMutationResult {
		$this->stored = $theme;
		return PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}

	public function adopt( Theme $theme ): PackageMutationResult {
		$this->stored = $theme;
		return PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed -- The fixture implementation of edit_theme retains the production method contract; these inputs do not affect this controlled result.
	public function edit_theme( $stylesheet, $input ): PackageMutationResult {
		$this->edited = $input;
		$this->package->set_repository( $input['repository'] );
		$this->package->set_deployment_policy( DeploymentPolicy::from_database( $input['deployment_policy'] ) );
		$this->package->set_subdirectory( $input['subdirectory'] );
		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}

	public function disable_theme_for_removal( Theme $theme ): PackageMutationResult {
		unset( $theme );
		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}

	/** @param string $stylesheet */
	public function record_recovery_unlink( $stylesheet ): PackageMutationResult {
		$this->unlinked = (string) $stylesheet;
		return PackageMutationResult::changed( PackageStorageOperation::DELETE );
	}

	/** @return array{id:string,package:string,type:int,adoption_token:string,source:string,digest:string} */
	public function recovery_record( string $identifier ): array {
		return array(
			'id'             => '1',
			'package'        => $identifier,
			'type'           => 2,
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
