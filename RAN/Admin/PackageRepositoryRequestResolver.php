<?php
/**
 * Compatibility alias for Core package repository request resolution.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

/**
 * Compatibility alias for RAN\PackageRepositoryRequestResolver retained for Admin callers.
 *
 * @phpstan-import-type DecodedRepositoryRequest from \RAN\PackageRepositoryRequestResolver
 */
final readonly class PackageRepositoryRequestResolver extends \RAN\PackageRepositoryRequestResolver {
}
