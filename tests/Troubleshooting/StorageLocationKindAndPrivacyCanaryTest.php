<?php
/**
 * Tests for zero-path location_kind, privileged Settings context rendering, and non-leakage privacy canaries.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\GeneralSettingsAdminService;
use RAN\Admin\SecretsStorageSetupPresenter;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Troubleshooting\InstallationFacts;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\SupportReport;
use RAN\Troubleshooting\TroubleshootingService;

require_once __DIR__ . '/SupportReportWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

/** Proves 3-state location_kind in Troubleshooting/SupportReport and strict privacy isolation from logs and exports. */
final class StorageLocationKindAndPrivacyCanaryTest extends TestCase {

	#[After]
	protected function tear_down(): void {
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts'],
			$GLOBALS['ran_booster_test_error_log']
		);
	}

	public function test_installation_facts_and_support_report_emit_closed_three_state_location_kind(): void {
		$cases = array(
			SecretsStorageProvisioner::LOCATION_KIND_UNCONFIGURED => 'Unconfigured',
			SecretsStorageProvisioner::LOCATION_KIND_AUTO_DEFAULT => 'Automatic default directory',
			SecretsStorageProvisioner::LOCATION_KIND_CUSTOM_DIR   => 'Custom directory',
		);

		foreach ( $cases as $kind => $expected_label ) {
			$facts = $this->installation_facts( $kind );

			self::assertSame( $kind, $facts->storage_location_kind() );
			self::assertSame( $expected_label, InstallationFacts::storage_location_kind_label( $kind ) );
			self::assertSame( $expected_label, $facts->core_configuration()['Secure storage location'] );

			$report  = new SupportReport( $facts );
			$decoded = json_decode( $report->generate( array( 'state' => 'configured' ) )['text'], true, 512, JSON_THROW_ON_ERROR );
			self::assertSame( $kind, $decoded['sections']['storage']['data']['location_kind'] );
			self::assertNotSame( 'custom_file', $decoded['sections']['storage']['data']['location_kind'] );
		}
	}

	public function test_troubleshooting_installation_view_shows_zero_path_location_kind_label(): void {
		self::load_view_fixtures();

		$facts           = $this->installation_facts( SecretsStorageProvisioner::LOCATION_KIND_AUTO_DEFAULT );
		$service         = new TroubleshootingService( $this->createStub( LocalTroubleshootingService::class ), new ProviderRegistry(), installation_facts: $facts );
		$health          = array(
			'state'   => 'healthy',
			'message' => 'Encrypted secrets storage is configured and authenticated.',
		);
		$troubleshooting = $service->installation_payload( array( 'message' => null ), $health );
		self::assertSame( SecretsStorageProvisioner::LOCATION_KIND_AUTO_DEFAULT, $troubleshooting['storage_location_kind'] );

		$core_self_update = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting-installation.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Storage location', $html );
		self::assertStringContainsString( 'Automatic default directory', $html );
		self::assertStringNotContainsString( 'custom_file', $html );
	}

	public function test_privileged_settings_storage_renders_php_identity_boundaries_causes_and_posix_fallback(): void {
		self::load_view_fixtures();
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$result = SecretsStorageProvisioningResult::storage_needs_attention(
			'/srv/private-canary/.ran-booster/0123456789abcdef/ran-booster-store.json',
			SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL,
			'storage_directory_unusable',
			'The configured secrets directory is not owned by the PHP process user.',
			array(
				'cause_code'   => 'ownership_mismatch',
				'component'    => '/srv/private-canary/.ran-booster/0123456789abcdef',
				'observed_uid' => 1001,
				'expected_uid' => 33,
				'open_basedir' => '/srv/allowed-basedir-canary',
			)
		);

		$presenter   = new SecretsStorageSetupPresenter();
		$url         = 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage';
		$abspath     = '/srv/webroot-abspath-canary';
		$environment = array(
			'php_uid'       => 33,
			'php_user'      => 'www-data',
			'document_root' => '/srv/webroot-docroot-canary',
			'open_basedir'  => '/srv/allowed-basedir-canary',
		);
		$privileged  = $presenter->build( $result, $url, $abspath, true, null, $environment );
		self::assertSame( 'www-data (UID 33)', $privileged['environment_context']['php_process_identity'] ?? null );
		self::assertSame( '/srv/webroot-docroot-canary', $privileged['environment_context']['detected_webroot'] ?? null );
		self::assertSame( '/srv/allowed-basedir-canary', $privileged['environment_context']['open_basedir'] ?? null );
		self::assertSame( 'Observed UID 1001; expected PHP process UID 33.', $privileged['diagnostic_details']['ownership_summary'] ?? null );

		$html = self::render_settings( $privileged );

		foreach ( array( 'www-data (UID 33)', '/srv/webroot-docroot-canary', '/srv/allowed-basedir-canary', 'Observed UID 1001; expected PHP process UID 33.', 'data-ran-booster-storage-diagnostic-details', 'data-ran-booster-storage-environment-context' ) as $expected ) {
			self::assertStringContainsString( $expected, $html );
		}

		$without_posix = array(
			'php_uid'       => null,
			'php_user'      => null,
			'document_root' => null,
			'open_basedir'  => '',
		);
		$no_posix      = $presenter->build( $result, $url, $abspath, true, null, $without_posix );
		self::assertSame( 'Unavailable (POSIX functions not active)', $no_posix['environment_context']['php_process_identity'] ?? null );
		self::assertSame( '/srv/webroot-abspath-canary', $no_posix['environment_context']['detected_webroot'] ?? null );
		self::assertNull( $no_posix['environment_context']['open_basedir'] ?? null );

		$unprivileged = $presenter->build( $result, $url, $abspath, false, null, $environment );
		self::assertNull( $unprivileged['environment_context'] );
		self::assertNull( $unprivileged['diagnostic_details'] );
		$unprivileged_html = self::render_settings( $unprivileged );
		foreach ( array( 'www-data', '1001', 'UID 33', '/srv/webroot-docroot-canary', '/srv/allowed-basedir-canary', '/srv/private-canary' ) as $canary ) {
			self::assertStringNotContainsString( $canary, $unprivileged_html );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_privacy_canary_blocks_paths_uids_and_open_basedir_from_troubleshooting_report_summary_and_logs(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$path_canary = '/srv/secret-vault-path-canary/custom-dir';
		$uid_canary  = 987654;
		$basedir     = '/srv/secret-open-basedir-canary';
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $path_canary );

		$facts = new InstallationFacts( new ProviderRegistry() );
		$env   = $facts->environment();
		$conf  = $facts->core_configuration();

		self::assertSame( 'Configured; value withheld', $conf['RAN_BOOSTER_ENCRYPTED_SECRETS_DIR'] );
		self::assertSame( 'Custom directory', $conf['Secure storage location'] );
		self::assertContains( $env['PHP INI open_basedir'], array( 'Default', 'Configured; value withheld' ) );

		$details = array(
			'configured_location' => $path_canary,
			'storage_file'        => $path_canary . '/ran-booster-store.json',
			'observed_uid'        => $uid_canary,
			'open_basedir'        => $basedir,
		);
		$report  = new SupportReport( $facts );
		$json    = $report->generate(
			array(
				'state'   => 'actionable',
				'details' => $details,
			)
		)['text'];
		$summary = SupportReport::plain_text_summary( $json );

		$decoded = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		self::assertSame( 'custom_dir', $decoded['sections']['storage']['data']['location_kind'] );
		self::assertSame( 'constant', $decoded['sections']['storage']['data']['configuration_source'] );

		// Verify storage diagnostic logging emits only closed codes, never paths, UIDs, or open_basedir values.
		$capture_dir = sys_get_temp_dir() . '/ran-storage-privacy-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $capture_dir, 0700 ) );
		try {
			$capture = new TemporaryDebugCapture( $capture_dir . '/ran-booster-store.json' );
			$capture->start();
			BoosterLogger::configure_capture( $capture );
			$service = new GeneralSettingsAdminService( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) );
			$service->log_secrets_storage_diagnostic(
				SecretsStorageProvisioningResult::storage_needs_attention(
					$details['storage_file'],
					SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL,
					'storage_directory_unavailable',
					'PHP cannot see the configured storage directory because open_basedir excludes it.',
					array(
						'cause_code'   => 'open_basedir_excluded',
						'component'    => $path_canary,
						'observed_uid' => $uid_canary,
						'open_basedir' => $basedir,
					)
				)
			);
			$log_blob = implode( "\n", array_column( $capture->snapshot()['entries'], 'line' ) );
		} finally {
			BoosterLogger::configure_capture( null );
			self::remove_capture( $capture_dir );
		}

		self::assertStringContainsString( 'storage_directory_unavailable', $log_blob );
		$outputs = array( implode( ' ', $env ), implode( ' ', $conf ), $json, $summary, $log_blob );
		foreach ( array( $path_canary, 'secret-vault-path-canary', (string) $uid_canary, $basedir ) as $canary ) {
			foreach ( $outputs as $output ) {
				self::assertStringNotContainsString( $canary, $output );
			}
		}
	}

	/** @param 'unconfigured'|'auto_default'|'custom_dir' $kind */
	private function installation_facts( string $kind ): InstallationFacts {
		$storage = $this->createStub( SecretsStorageProvisioner::class );
		$storage->method( 'location_kind' )->willReturn( $kind );
		return new InstallationFacts( new ProviderRegistry(), secrets_storage: $storage );
	}

	private static function load_view_fixtures(): void {
		if ( ! defined( 'WPINC' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated view fixture constant.
			define( 'WPINC', 'wp-includes' );
		}
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
	}

	/** @param array<string, mixed> $payload */
	private static function render_settings( #[\SensitiveParameter] array $payload ): string {
		$secrets_storage                      = $payload;
		$secrets_storage_error                = null;
		$credential_storage_documentation_url = 'https://example.test/docs#ran-booster-credential-storage';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-storage.php';
		return (string) ob_get_clean();
	}

	/** Remove hidden capture files without following links. */
	private static function remove_capture( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
			unlink( $path );
		} elseif ( is_dir( $path ) ) {
			$entries = scandir( $path );
			foreach ( array_diff( false === $entries ? array() : $entries, array( '.', '..' ) ) as $entry ) {
				self::remove_capture( $path . '/' . $entry );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $path );
		}
	}
}
