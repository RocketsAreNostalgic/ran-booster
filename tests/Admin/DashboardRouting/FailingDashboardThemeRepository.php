<?php
/**
 * Theme repository double that throws invalid provider identity failures for dashboard recovery tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use RAN\Package;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\ThemeRepository;

final class FailingDashboardThemeRepository extends ThemeRepository {
	public function all_booster_themes(): array {
		throw PackageStorageFailure::invalid_provider_identity();
	}

	/** @return never */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of booster_theme_from_stylesheet retains the production method contract; these inputs do not affect this controlled result.
	public function booster_theme_from_stylesheet( mixed $stylesheet ): Package {
		throw PackageStorageFailure::invalid_provider_identity();
	}
}
