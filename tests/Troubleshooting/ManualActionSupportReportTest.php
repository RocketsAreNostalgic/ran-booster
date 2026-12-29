<?php
/**
 * Tests manual-action failure logging, closed cause projection, and passive capture inactivity.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use PHPUnit\Framework\Attributes\{After, Before};
use PHPUnit\Framework\TestCase;
use RAN\Logging\{BoosterLogger, TemporaryDebugCapture};
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Tests\Support\{BuildsStubDashboard, TempDirectoryTrait};
use RAN\Troubleshooting\{InstallationFacts, SupportReport};

require_once dirname( __DIR__ ) . '/Support/WPError.php';

/** Verifies dashboard manual-action failure capture and closed SupportReport logging projection. */
final class ManualActionSupportReportTest extends TestCase {
	use BuildsStubDashboard;
	use TempDirectoryTrait;

	private string $directory;
	private TemporaryDebugCapture $capture;

	#[Before]
	protected function prepare_capture(): void {
		$this->directory = $this->make_temp_dir( 'ran-booster-manual-report-' );
		$this->capture   = new TemporaryDebugCapture( $this->directory . '/secrets.json', static fn (): int => 1700000000 );
		BoosterLogger::configure_capture( $this->capture );
	}

	#[After]
	protected function reset_capture(): void {
		BoosterLogger::configure_capture( null );
		$this->capture->delete();
	}

	public function test_dashboard_failure_reaches_capture_and_report_without_exception_prose(): void {
		$this->capture->start();
		$dashboard = $this->dashboard();
		$dashboard->add_failure_message( new \WP_Error( 'ran_booster_manual_action_failed', 'The manual action failed.' ), new \RuntimeException( 'sentinel-exception-message', 73 ), TroubleshootingTestFixtures::assoc( operation: 'install-plugin', step: 'manual_package_operation' ) );
		self::assertFalse( $dashboard->post_package_operation( 'install-plugin', array() ) );

		$entries = $this->capture->snapshot()['entries'];
		self::assertCount( 2, $entries );
		foreach ( array( 'admin error notice emitted', '"exception_code":"73"', '"exception_class":"RuntimeException"' ) as $expected ) {
			self::assertStringContainsString( $expected, $entries[0]['line'] );
		}
		self::assertStringContainsString( '"diagnostic_id":"ran_booster_manual_action_failed"', $entries[1]['line'] );
		self::assertStringNotContainsString( 'sentinel-exception-message', $entries[0]['line'] );

		$report = $this->report();
		$data   = TroubleshootingTestFixtures::decode_json( $report )['sections']['logging'];
		self::assertSame( 'Included', $data['state'] );
		TroubleshootingTestFixtures::assert_assoc( $data['data'], entries_observed: 2, omitted_by_sharing_policy: 0 );
		self::assertSame( array( '73', '0' ), array_column( $data['data']['entries'], 'cause' ) );
		self::assertSame( array( 'Unknown', 'Unknown' ), array_column( $data['data']['entries'], 'attempt' ) );
		self::assertSame( array( 'Unknown', 'Unknown' ), array_column( $data['data']['entries'], 'correlation' ) );
		self::assertSame( array( 'Unknown', 'Unknown' ), array_column( $data['data']['entries'], 'outcome' ) );
		self::assertSame( array( 'admin error notice emitted', 'admin error notice emitted' ), array_column( $data['data']['entries'], 'message' ) );
		TroubleshootingTestFixtures::assert_none_contained( array( 'sentinel-exception-message', 'RuntimeException', 'LogicException', 'exception_class', 'Package operations are not configured.' ), $report );
	}

	public function test_sharing_projection_rejects_injected_context_and_malformed_cause_codes(): void {
		$this->capture->start();
		$canaries = array( 'sentinel-raw-exception', 'credential-canary', 'ghp_token_canary', 'signature-canary', str_repeat( 'd', 64 ), 'https://user:password@example.test/private', 'arbitrary-context-canary' );
		foreach ( array( '999999', '-1', '1000000', 73, null, array( '73' ), 'sentinel-code-canary' ) as $code ) {
			$context = TroubleshootingTestFixtures::assoc( exception_code: $code, exception_class: $canaries, exception_message: $canaries[0], credential: $canaries[1], token: $canaries[2], signature: $canaries[3], digest: $canaries[4], url: $canaries[5], context: $canaries[6], attempt_id: 17, correlation_id: str_repeat( 'a', 32 ), outcome_code: 'diagnostics.failed' );
			self::assertTrue( $this->capture->append( '[ran-booster] admin error notice emitted ' . wp_json_encode( $context, JSON_UNESCAPED_SLASHES ) ) );
		}
		self::assertTrue( $this->capture->append( '[ran-booster] unrelated unrecognized message' ) );

		$entries = $this->capture->snapshot()['entries'];
		self::assertCount( 8, $entries );
		foreach ( $canaries as $canary ) {
			self::assertStringContainsString( $canary, $entries[0]['line'] );
		}

		$report = $this->report();
		$data   = TroubleshootingTestFixtures::decode_json( $report )['sections']['logging'];
		self::assertSame( array( 'Truncated', 1 ), array( $data['state'], $data['data']['omitted_by_sharing_policy'] ) );
		self::assertCount( 7, $data['data']['entries'] );
		self::assertSame( array( '999999', 'Unknown', 'Unknown', 'Unknown', 'Unknown', 'Unknown', 'Unknown' ), array_column( $data['data']['entries'], 'cause' ) );
		TroubleshootingTestFixtures::assert_assoc( $data['data']['entries'][0], attempt: '17', correlation: str_repeat( 'a', 32 ), outcome: 'diagnostics.failed' );
		self::assertSame( array( 'timestamp', 'message', 'attempt', 'correlation', 'outcome', 'cause' ), array_keys( $data['data']['entries'][0] ) );
		TroubleshootingTestFixtures::assert_none_contained( array_merge( $canaries, array( 'sentinel-code-canary', 'exception_class', 'unrelated unrecognized message' ) ), $report );
	}

	public function test_logging_and_report_generation_do_not_start_capture(): void {
		BoosterLogger::log_exception( 'admin error notice emitted', new \RuntimeException( 'inactive-exception-canary', 73 ) );
		$report = $this->report();
		self::assertSame( array( 'Not captured', 'inactive', array() ), array( TroubleshootingTestFixtures::decode_json( $report )['sections']['logging']['state'], $this->capture->snapshot()['state'], $this->capture->snapshot()['entries'] ) );
		self::assertFileDoesNotExist( $this->directory . '/ran-booster-debug.php' );
		self::assertFileDoesNotExist( $this->directory . '/ran-booster-debug.php.lock' );
		self::assertStringNotContainsString( 'inactive-exception-canary', $report );
	}

	private function report(): string {
		return ( new SupportReport( new InstallationFacts( new ProviderRegistry() ), capture: $this->capture, clock: static fn (): float => 1700000000.0 ) )->generate( array() )['text'];
	}
}
