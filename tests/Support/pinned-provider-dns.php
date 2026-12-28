<?php
/**
 * Fixed DNS answers for proofs that fake every provider response (#2242).
 *
 * WordPress looks a host up before it accepts a URL as safe, so a DNS failure on the test machine
 * failed proofs that never use the network. This replaces only the lookup: WordPress still applies
 * every rule in wp_http_validate_url(), including its private address checks.
 *
 * Start PHP with -d disable_functions=gethostbyname, then load this file. It stops with an error if
 * that setting is missing, so a proof can't return to real DNS unnoticed.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

if ( function_exists( 'gethostbyname' ) ) {
	throw new RuntimeException( 'Start PHP with -d disable_functions=gethostbyname to use fixed provider DNS answers.' );
} else { // The function must stay inside a condition, or PHP's syntax check rejects this file.
	/**
	 * Give the hosts that proofs fake a public address; any other name fails as an unresolved lookup does.
	 *
	 * @param string $hostname Host name to look up.
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Replaces the disabled PHP function of the same name.
	function gethostbyname( string $hostname ): string {
		$faked = array( 'api.github.com', 'github.com', 'codeload.github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com', 'api.bitbucket.org', 'bitbucket.org', 'example.com' );

		return in_array( strtolower( $hostname ), $faked, true ) ? '140.82.112.6' : $hostname;
	}
}

require_once __DIR__ . '/pinned-provider-dns-records.php';
