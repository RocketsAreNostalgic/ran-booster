<?php
/**
 * Plugin repository double that throws invalid provider identity failures for dashboard recovery tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use RAN\Package;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;

final class FailingDashboardPluginRepository extends PluginRepository {
	/** @return never */
	public function all_booster_plugins(): array {
		throw PackageStorageFailure::invalid_provider_identity();
	}

	/** @return never */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of booster_plugin_from_file retains the production method contract; these inputs do not affect this controlled result.
	public function booster_plugin_from_file( mixed $file ): Package {
		throw PackageStorageFailure::invalid_provider_identity();
	}
}
