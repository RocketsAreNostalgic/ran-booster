<?php
/**
 * Compatibility alias for the Core repository branch check evidence store.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

/**
 * Compatibility alias for RAN\Deployment\RepositoryBranchCheckEvidenceStore retained for Admin callers.
 *
 * @phpstan-import-type StoredBranchCheckOutcome from \RAN\Deployment\RepositoryBranchCheckEvidenceStore
 * @phpstan-import-type BranchCheckOutcome from \RAN\Deployment\RepositoryBranchCheckEvidenceStore
 */
class RepositoryBranchCheckEvidenceStore extends \RAN\Deployment\RepositoryBranchCheckEvidenceStore {
}
