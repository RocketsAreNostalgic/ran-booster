<?php
/**
 * Internal Core contract for a release target registered with WordPress native updates.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider;

/**
 * Core-owned WordPress native update target contract for managed published releases.
 *
 * @internal Core-internal release custody contract; providers implement RepositoryReleaseSupport instead.
 */
interface RepositoryReleaseNativeTarget {
	public function matches_check_source( string $runtime_provider, string $repository_identity, string $channel ): bool;

	public function register(): bool;

	public function status(): RepositoryReleaseNativeTargetStatus;

	public function refresh(): bool;
}
