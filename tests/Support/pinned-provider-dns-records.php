<?php
/**
 * Fixed `dns_get_record()` answers for offline proofs that fake every provider response (#2242).
 *
 * Loaded alongside `pinned-provider-dns.php` so the bundled release updater's
 * `ReleaseDownloadTransport::has_disallowed_dns_record()` uses the same deterministic
 * public allowlist as `gethostbyname()` without touching live runner DNS.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\WPReleaseUpdater\V1\Provider;

if ( ! function_exists( __NAMESPACE__ . '\\dns_get_record' ) ) {
	/**
	 * @param string $hostname Host name to look up.
	 * @param int    $type     Requested DNS record bitmask.
	 * @return list<array{host: string, type: string, ip: string}>
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Scoped test stub matching PHP's dns_get_record() inside the release updater provider namespace.
	function dns_get_record( string $hostname, int $type = DNS_ANY ): array {
		unset( $type );
		$faked = array( 'api.github.com', 'github.com', 'codeload.github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com', 'api.bitbucket.org', 'bitbucket.org', 'example.com' );
		$host  = strtolower( $hostname );
		if ( ! in_array( $host, $faked, true ) ) {
			return array();
		}

		return array(
			array(
				'host' => $host,
				'type' => 'A',
				'ip'   => '140.82.112.6',
			),
		);
	}
}
