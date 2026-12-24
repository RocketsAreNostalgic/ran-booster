<?php

declare(strict_types=1);

namespace RAN\Tests\Logging;

require_once dirname( __DIR__ ) . '/Support/WPError.php';

// Direct local filesystem operations inspect the bounded capture under test.

use PHPUnit\Framework\TestCase;
use RAN\Admin\GeneralSettingsAdminService;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use RuntimeException;
use WP_Error;

final class DashboardNoticeLoggingTest extends TestCase {

	private string $directory;
	private TemporaryDebugCapture $capture;
	private Dashboard $dashboard;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->directory = sys_get_temp_dir() . '/ran-booster-dashboard-log-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		self::assertTrue( mkdir( $this->directory, 0700 ) );

		$this->capture = new TemporaryDebugCapture(
			$this->directory . '/secrets.json',
			static fn(): int => strtotime( '2026-07-23T12:00:00Z' )
		);
		$this->capture->start();
		BoosterLogger::configure_capture( $this->capture );

		$this->dashboard = $this->dashboard();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		BoosterLogger::configure_capture( null );

		foreach (
			array(
				$this->directory . '/ran-booster-debug.php',
				$this->directory . '/ran-booster-debug.php.lock',
			) as $path
		) {
			if ( is_file( $path ) || is_link( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
				unlink( $path );
			}
		}
		if ( is_dir( $this->directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
			rmdir( $this->directory );
		}
	}

	public function test_every_queued_admin_warning_and_error_notice_creates_a_safe_log_event(): void {
		$this->dashboard->add_message(
			array(
				'type'    => 'warning',
				'code'    => 'bulk_update_queue',
				'message' => 'One package was skipped.',
			)
		);
		$this->dashboard->add_failure_message(
			new WP_Error( 'ran_booster_test_failure', 'A safe public failure.' ),
			new RuntimeException( 'secret-canary-token', 73 ),
			array(
				'operation' => 'install-plugin',
				'step'      => 'manual_package_operation',
			)
		);
		$this->dashboard->add_message(
			array(
				'type'    => 'success',
				'message' => 'No warning.',
			)
		);

		$entries = $this->capture->snapshot()['entries'];

		self::assertCount( 2, $entries );
		self::assertStringContainsString( 'admin warning notice emitted', $entries[0]['line'] );
		self::assertStringContainsString( '"diagnostic_id":"bulk_update_queue"', $entries[0]['line'] );
		self::assertStringContainsString( 'admin error notice emitted', $entries[1]['line'] );
		self::assertStringContainsString( '"diagnostic_id":"ran_booster_test_failure"', $entries[1]['line'] );
		self::assertStringContainsString( '"exception_class":"RuntimeException"', $entries[1]['line'] );
		self::assertStringContainsString( '"exception_code":"73"', $entries[1]['line'] );
		self::assertStringNotContainsString( 'secret-canary-token', $entries[1]['line'] );
	}

	public function test_unexpected_manual_operation_failure_is_logged_before_the_redacted_notice(): void {
		self::assertFalse( $this->dashboard->post_package_operation( 'install-plugin', array() ) );

		self::assertCount( 1, $this->dashboard->messages );
		self::assertSame( 'error', $this->dashboard->messages[0]['type'] );
		self::assertSame( 'ran_booster_manual_action_failed', $this->dashboard->messages[0]['code'] );

		$entries = $this->capture->snapshot()['entries'];

		self::assertCount( 1, $entries );
		self::assertStringContainsString( '"diagnostic_id":"ran_booster_manual_action_failed"', $entries[0]['line'] );
		self::assertStringContainsString( '"operation":"install-plugin"', $entries[0]['line'] );
		self::assertStringContainsString( '"exception_class":"LogicException"', $entries[0]['line'] );
		self::assertStringNotContainsString( 'Package operations are not configured.', $entries[0]['line'] );
	}

	public function test_storage_attention_logs_only_stable_pathless_diagnostic_context(): void {
		$database = new Database();
		( new GeneralSettingsAdminService(
			new PluginRepository( $database ),
			new ThemeRepository( $database )
		) )->log_secrets_storage_diagnostic(
			SecretsStorageProvisioningResult::storage_needs_attention(
				'/private/path-canary/secrets.json',
				SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL,
				'storage_key_missing',
				'sentinel-storage-message'
			)
		);

		$entries = $this->capture->snapshot()['entries'];
		self::assertCount( 1, $entries );
		self::assertStringContainsString( 'secrets storage diagnostic reported', $entries[0]['line'] );
		self::assertStringContainsString( '"diagnostic_id":"storage_key_missing"', $entries[0]['line'] );
		self::assertStringContainsString( '"event":"secrets_storage_diagnostic"', $entries[0]['line'] );
		self::assertStringContainsString( '"state":"storage_needs_attention"', $entries[0]['line'] );
		self::assertStringNotContainsString( 'path-canary', $entries[0]['line'] );
		self::assertStringNotContainsString( 'sentinel-storage-message', $entries[0]['line'] );
	}

	private function dashboard(): Dashboard {
		$database = new Database();
		$secrets  = new SecretsFile( null, array() );
		$registry = new ProviderRegistry( array() );

		return new Dashboard(
			$database,
			new PluginRepository( $database ),
			new Booster(),
			new ThemeRepository( $database ),
			new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader() ),
			new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $registry )
		);
	}
}
