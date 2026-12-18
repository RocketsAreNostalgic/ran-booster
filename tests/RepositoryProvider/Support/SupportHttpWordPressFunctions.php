<?php
/**
 * Test WordPress HTTP shims in `RAN\RepositoryProvider\Support` delegating to the shared resolver queue or real-broker stub.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider\Support;

/** @param array<string, mixed> $arguments */
function wp_remote_request( string $url, array $arguments ): mixed {
	if ( ! empty( $GLOBALS['ran_booster_repository_resolver_responses'] ) ) {
		return \RAN\BoosterGitHubProvider\V1\wp_remote_request( $url, $arguments );
	}
	if ( \defined( 'RAN_BOOSTER_GITHUB_REAL_BROKER_TEST' ) && \function_exists( 'wp_safe_remote_get' ) ) {
		return \wp_safe_remote_get( $url, $arguments );
	}

	return \RAN\BoosterGitHubProvider\V1\wp_remote_request( $url, $arguments );
}

function is_wp_error( mixed $response ): bool {
	return $response instanceof \RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError
		|| $response instanceof \WP_Error;
}
