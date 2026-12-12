<?php
/**
 * Namespace-scoped WordPress HTTP doubles for the prefixed external GitHub fixture.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN_Booster_GitHubProviderExtensionFixture\PrefixedGitHubProvider\V1;

/**
 * @param array<string, mixed> $arguments
 * @return array<string, mixed>
 */
function wp_remote_get( string $url, array $arguments ): mixed {
	return wp_remote_request( $url, $arguments );
}

/**
 * @param array<string, mixed> $arguments
 * @return array<string, mixed>
 */
function wp_remote_request( string $url, array $arguments ): mixed {
	$GLOBALS['ran_booster_repository_resolver_requests'][] = array(
		'url'       => $url,
		'arguments' => $arguments,
	);

	$response = array_shift( $GLOBALS['ran_booster_repository_resolver_responses'] );
	$limit    = $arguments['limit_response_size'] ?? null;
	if ( is_array( $response )
		&& is_int( $limit )
		&& $limit >= 0
		&& is_string( $response['body'] ?? null )
		&& strlen( $response['body'] ) > $limit ) {
		$response['body'] = substr( $response['body'], 0, $limit );
	}

	return $response;
}

function is_wp_error( mixed $response ): bool {
	return is_object( $response ) && is_a( $response, 'WP_Error' );
}

/** @param array<string, mixed> $response */
function wp_remote_retrieve_response_code( array $response ): int {
	return (int) ( $response['response']['code'] ?? 0 );
}

/** @param array<string, mixed> $response */
function wp_remote_retrieve_body( array $response ): string {
	return isset( $response['body'] ) && is_string( $response['body'] ) ? $response['body'] : '';
}

/** @param array<string, mixed> $response */
function wp_remote_retrieve_header( array $response, string $header ): string {
	$headers = isset( $response['headers'] ) && is_array( $response['headers'] )
		? $response['headers']
		: array();

	foreach ( $headers as $name => $value ) {
		if ( is_string( $name ) && 0 === strcasecmp( $name, $header ) ) {
			return is_scalar( $value ) ? (string) $value : '';
		}
	}

	return '';
}
