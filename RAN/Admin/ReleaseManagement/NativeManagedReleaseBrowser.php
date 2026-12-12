<?php
/**
 * Core-admin adapter bridging NativeReleaseTrackingFacade to ManagedReleaseBrowser.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\ReleaseManagement;

use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;

/** @internal Keeps the Core-admin browser out of the published add-on facade. */
final class NativeManagedReleaseBrowser implements ManagedReleaseBrowser {
	public function __construct( private readonly NativeReleaseTrackingFacade $releases ) {}
	public function list_candidates( string $type, string $identifier, int $revision, string $channel, string $nonce ): ?RepositoryReleaseCandidateList {
		return $this->releases->list_candidates( $type, $identifier, $revision, $channel, $nonce );
	}
	public function anonymous_rate_limit_provider(): ?string {
		return $this->releases->anonymous_rate_limit_provider();
	}
	public function lookup_rate_limit(): ?array {
		return $this->releases->lookup_rate_limit();
	}
	public function lookup_provider_failure(): ?string {
		return $this->releases->lookup_provider_failure();
	}
	public function inspect_candidate( string $type, string $identifier, int $revision, string $release_id, string $tag, string $channel, string $nonce ): ?ReleaseTrackingPreflight {
		return $this->releases->inspect_candidate( $type, $identifier, $revision, $release_id, $tag, $channel, $nonce );
	}

	/**
	 * @return array{
	 *   successful: bool,
	 *   code: string,
	 *   branch?: string,
	 *   commit?: string,
	 *   branch_version?: string,
	 *   installed_version?: string,
	 *   relationship?: 'newer'|'same'|'older',
	 *   rate_limit?: array{provider:string,retry_at:int|null},
	 *   rate_limited_provider?: string
	 * }
	 */
	public function preview_return_to_branch( string $type, string $identifier, int $revision, string $target_branch, string $nonce ): array {
		return $this->releases->preview_return_to_branch( $type, $identifier, $revision, $target_branch, $nonce );
	}

	/**
	 * @return array{
	 *   successful: bool,
	 *   code: string,
	 *   branch?: string,
	 *   commit?: string,
	 *   short_commit?: string,
	 *   is_default?: bool,
	 *   rate_limit?: array{provider:string,retry_at:int|null},
	 *   rate_limited_provider?: string
	 * }
	 */
	public function lookup_return_branch( string $type, string $identifier, int $revision, string $target_branch, string $nonce ): array {
		return $this->releases->lookup_return_branch( $type, $identifier, $revision, $target_branch, $nonce );
	}
}
