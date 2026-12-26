<?php
/**
 * Tests for the fixed DNS answers used by proofs that fake every provider response.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\TestCase;

final class PinnedProviderDnsTest extends TestCase {

	public function test_only_faked_provider_hosts_resolve(): void {
		[ $status, $output ] = $this->run_lookup( array( '-d', 'disable_functions=gethostbyname' ) );

		self::assertSame( 0, $status, $output );
		self::assertSame( '140.82.112.6|140.82.112.6|unlisted.invalid|140.82.112.6|0', $output );
	}

	public function test_a_run_that_keeps_real_dns_stops_with_an_error(): void {
		[ $status, $output ] = $this->run_lookup( array() );

		self::assertNotSame( 0, $status );
		self::assertStringContainsString( 'Start PHP with -d disable_functions=gethostbyname', $output );
	}

	/**
	 * @param list<string> $settings
	 * @return array{int, string}
	 */
	private function run_lookup( array $settings ): array {
		$script  = "echo gethostbyname( 'api.github.com' ), '|', gethostbyname( 'example.com' ), '|', gethostbyname( 'unlisted.invalid' ), '|', ( \\RAN\\WPReleaseUpdater\\V1\\Provider\\dns_get_record( 'api.github.com', DNS_A | DNS_AAAA )[0]['ip'] ?? '' ), '|', count( \\RAN\\WPReleaseUpdater\\V1\\Provider\\dns_get_record( 'unlisted.invalid', DNS_A | DNS_AAAA ) );";
		$command = array( PHP_BINARY, ...$settings, '-d', 'display_errors=1', '-r', 'require ' . var_export( dirname( __DIR__ ) . '/Support/pinned-provider-dns.php', true ) . '; ' . $script ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Quotes a path for the child process.
		$output  = array();
		$status  = 0;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- The settings under test apply only to a separate PHP process.
		exec( implode( ' ', array_map( 'escapeshellarg', $command ) ) . ' 2>&1', $output, $status );

		return array( $status, implode( "\n", $output ) );
	}
}
