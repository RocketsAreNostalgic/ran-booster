<?php
/**
 * Cohesive optional provider capability for published release metadata, listing,
 * inspection, acquisition, and native WordPress release targets.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use RAN\Provider\ProviderCapability;

/**
 * Optional Provider API 16 capability consolidating all published-release operations.
 */
interface RepositoryReleaseSupport extends ProviderCapability {
	public function expected_update_uri( RepositoryReference $repository ): string;

	public function release_details_url( RepositoryReference $repository, string $tag ): string;

	/**
	 * Return at most eight candidates in provider-preferred inspection order.
	 *
	 * @throws ProviderRequestFailed When provider access prevents listing candidates.
	 */
	public function list_release_candidates(
		string $package_type,
		RepositoryReference $repository,
		string $channel
	): RepositoryReleaseCandidateList;

	/**
	 * Inspect one exact published release without retaining its archive bytes.
	 *
	 * @throws RepositoryReleaseRejected When the exact release is absent, invalid, or package-incompatible.
	 * @throws ProviderRequestFailed     When provider access prevents inspection of the release.
	 */
	public function inspect_release(
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $channel
	): RepositoryReleaseInspection;

	/**
	 * Acquire and verify one exact published release matching the prior inspection fingerprint.
	 *
	 * @throws RepositoryReleaseRejected When acquisition rejects the release or cannot clean up its bytes.
	 * @throws ProviderRequestFailed     When provider access prevents acquisition of the release.
	 */
	public function acquire_release(
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $expected_fingerprint,
		string $channel
	): RepositoryReleaseArtifact;

	/**
	 * Acquire and verify one exact published release in a single request without a prior expected fingerprint.
	 *
	 * @throws RepositoryReleaseRejected When acquisition rejects the release or cannot clean up its bytes.
	 * @throws ProviderRequestFailed     When provider access prevents acquisition of the release.
	 */
	public function acquire_release_one_shot(
		string $package_type,
		RepositoryReference $repository,
		string $provider_release_id,
		string $tag,
		string $channel
	): RepositoryReleaseOneShotAcquisition;

	public function has_registered_native_target( string $package_type, string $installed_identifier ): bool;

	/**
	 * Create a target whose remote pre-download work runs only after Core's
	 * earliest upgrader_pre_download authority fence.
	 */
	public function create_native_target(
		string $package_type,
		RepositoryReference $repository,
		string $metadata_file,
		string $package_root,
		string $installed_identifier,
		string $channel,
		string $deployment_policy
	): RepositoryReleaseNativeTarget;
}
