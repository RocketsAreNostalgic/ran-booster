<?php
/**
 * Optional provider capability contract for one-shot release archive acquisition and verification.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use RAN\Provider\ProviderCapability;

/**
 * Additive Provider API 15 capability for acquiring and verifying one exact
 * published release in a single request without a prior expected fingerprint.
 */
interface RepositoryReleaseOneShotAcquirer extends ProviderCapability {
	/** @throws RepositoryReleaseAcquisitionRejected When acquisition rejects the release or cannot clean up its bytes. */
	public function acquire_release_one_shot(
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $channel
	): RepositoryReleaseOneShotAcquisition;
}
