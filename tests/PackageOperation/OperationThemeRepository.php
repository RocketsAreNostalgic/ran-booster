<?php
/**
 * Theme repository test double for package operation tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\PackageOperation;

use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\ThemeRepository;
use RAN\Theme;
use RAN\WordPress\ManagedReleaseConfiguration;

final class OperationThemeRepository extends ThemeRepository {
	use OperationPackageRepositoryBehavior;

	public ?Theme $stored               = null;
	public ?Theme $fresh_after_mutation = null;

	public function __construct( public Theme $package ) {}

	public function from_slug( string $slug ): Theme {
		return $this->resolve_slug( $slug, $this->package );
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

	public function booster_theme_from_stylesheet( mixed $stylesheet ): Theme {
		unset( $stylesheet );
		return $this->read_managed( $this->package, $this->fresh_after_mutation, $this->stored );
	}

	public function adopt( Theme $theme ): PackageMutationResult {
		$this->stored = $theme;
		return PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}

	public function edit_theme( $stylesheet, $input ): PackageMutationResult {
		unset( $stylesheet );
		return $this->apply_fixture_edit( $input );
	}

	public function disable_theme_for_removal( Theme $theme ): PackageMutationResult {
		unset( $theme );
		return PackageMutationResult::changed( PackageStorageOperation::UPDATE );
	}
}
