<?php
/**
 * Branch-check evidence store double that throws on write to test advisory persistence isolation.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\DashboardRouting;

use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RuntimeException;

final class ThrowingDashboardBranchCheckEvidenceStore extends RepositoryBranchCheckEvidenceStore {

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The fixture implementation of record retains the production method contract; these inputs do not affect this controlled result.
	public function record( string $type, \RAN\Package $package, ?string $profile_id, string $outcome, ?string $profile_fingerprint = null ): void {
		throw new RuntimeException( 'evidence unavailable' );
	}
}
