<?php
/**
 * Collapsed optional Provider API 17 capability for host-protocol published releases.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

use RAN\Provider\ProviderCapability;

/**
 * Optional Provider API 17 capability supplying host-protocol release discovery and resolution.
 *
 * Booster Core and `rocketsarenostalgic/wp-release-updater` own 100% of download custody, redirect scrubbing,
 * SHA-256 verification, ZIP validation, fingerprinting, and WordPress update hooks.
 *
 * @phpstan-type ReleaseConditionalHeaders array{etag?: ?string, last_modified?: ?string}
 * @phpstan-type ReleaseRateLimit array{limited: bool, remaining: ?int, reset_at: ?int, retry_after: ?int}
 * @phpstan-type ReleaseListCandidate array{
 *     release_identity: string,
 *     tag: string,
 *     version?: ?string,
 *     draft?: bool,
 *     prerelease: bool,
 *     publication_immutable: bool,
 *     published_at: string,
 *     details_url: string,
 *     expected_asset_names?: list<string>,
 *     artifact_identity?: string,
 *     artifact_sha256?: ?string
 * }
 * @phpstan-type ReleaseListResult array{
 *     ok?: true,
 *     not_modified?: bool,
 *     search_exhausted?: bool,
 *     conditional?: array{etag: ?string, last_modified: ?string},
 *     rate_limit?: ReleaseRateLimit,
 *     candidates: list<ReleaseListCandidate>
 * }
 * @phpstan-type ReleaseAssuranceFacts array{
 *     exact_artifact_identity: bool,
 *     exact_commit_identity: bool,
 *     exact_reacquisition_supported: bool,
 *     exact_release_identity: bool,
 *     provenance_verified: bool,
 *     publication_immutable: bool,
 *     repository_identity_stable: bool,
 *     trusted_digest_source: bool
 * }
 * @phpstan-type ReleaseDownloadDescriptor array{
 *     url: string,
 *     allowed_origins: non-empty-list<string>,
 *     headers?: array<string, string>,
 *     authorize?: ?callable(string): ?array<string, string>
 * }
 * @phpstan-type ResolvedRelease array{
 *     ok?: true,
 *     repository_identity: string,
 *     release_identity: string,
 *     tag: string,
 *     draft?: bool,
 *     prerelease: bool,
 *     details_url: string,
 *     commit_identity: ?string,
 *     artifact_filename: string,
 *     artifact_identity: string,
 *     artifact_size: ?int,
 *     artifact_sha256: ?string,
 *     assurance_facts: ReleaseAssuranceFacts,
 *     download: ReleaseDownloadDescriptor
 * }
 */
interface RepositoryReleaseSupport extends ProviderCapability {

	/**
	 * Return the canonical HTTPS `Update URI` expected in published package headers for this repository.
	 *
	 * @throws ProviderRequestFailed When credential/host context is unavailable to compute the URI.
	 */
	public function expected_update_uri( RepositoryReference $repository ): string;

	/**
	 * Return the canonical HTTPS host web page URL for one release tag (used in Core UI links).
	 */
	public function release_details_url( RepositoryReference $repository, string $tag ): string;

	/**
	 * List bounded candidate release metadata from the remote host for Protocol 16 discovery.
	 *
	 * Each candidate must declare boolean `publication_immutable` (Protocol 16 custody drops
	 * non-boolean values as `release_immutable_invalid`); `provenance_verified` is resolved
	 * only via `resolve_release()` assurance facts.
	 *
	 * @param ReleaseConditionalHeaders $conditional   Optional conditional ETag/Last-Modified validators.
	 * @param bool                      $asset_binding When true, include optional `artifact_identity` / `artifact_sha256` on candidates when known.
	 * @return ReleaseListResult
	 * @throws ProviderRequestFailed     When host access, credentials, rate limits, or plans prevent listing.
	 * @throws RepositoryReleaseRejected When the host reports a closed release-level rejection.
	 */
	public function list_releases(
		RepositoryReference $repository,
		array $conditional = array(),
		bool $asset_binding = false
	): array;

	/**
	 * Resolve one exact release's metadata and fresh Hop-1 download descriptor before every download.
	 *
	 * @param string      $provider_release_id Bounded opaque release identifier returned by `list_releases()`.
	 * @param string|null $expected_tag        Optional expected release tag for tag-movement detection.
	 * @return ResolvedRelease
	 * @throws ProviderRequestFailed     When host access, credentials, rate limits, or plans prevent resolution.
	 * @throws RepositoryReleaseRejected When the exact release is absent, invalid, or package-incompatible.
	 */
	public function resolve_release(
		RepositoryReference $repository,
		string $provider_release_id,
		?string $expected_tag = null
	): array;
}
