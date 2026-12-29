<?php
/**
 * Tests for zero-path location_kind, privileged Settings context rendering, and non-leakage privacy canaries.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use PHPUnit\Framework\Attributes\{After, PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\Admin\{GeneralSettingsAdminService, SecretsStorageSetupPresenter};
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\{SecretsStorageProvisioner, SecretsStorageProvisioningResult};
use RAN\Storage\{PluginRepository, ThemeRepository};
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Troubleshooting\{InstallationFacts, LocalTroubleshootingService, SupportReport, TroubleshootingService};

require_once __DIR__ . '/SupportReportWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

/** Proves 3-state location_kind in Troubleshooting/SupportReport and strict privacy isolation from logs and exports. */
final class StorageLocationKindAndPrivacyCanaryTest extends TestCase {
	use CapturesBoosterLog;

	#[After]
	protected function tear_down(): void {
		$this->stop_log_capture();
		unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'], $GLOBALS['ran_booster_package_mutation_guard_contexts'], $GLOBALS['ran_booster_test_error_log'] );
	}

	public function test_installation_facts_and_support_report_emit_closed_three_state_location_kind(): void {
		foreach ( array(
			SecretsStorageProvisioner::LOCATION_KIND_UNCONFIGURED => 'Unconfigured',
			SecretsStorageProvisioner::LOCATION_KIND_AUTO_DEFAULT => 'Automatic default directory',
			SecretsStorageProvisioner::LOCATION_KIND_CUSTOM_DIR   => 'Custom directory',
		) as $kind => $expected_label ) {
			$facts   = $this->installation_facts( $kind );
			$decoded = TroubleshootingTestFixtures::decode_json( ( new SupportReport( $facts ) )->generate( array( 'state' => 'configured' ) )['text'] );
			self::assertSame( array( $kind, $expected_label, $expected_label, $kind ), array( $facts->storage_location_kind(), InstallationFacts::storage_location_kind_label( $kind ), $facts->core_configuration()['Secure storage location'], $decoded['sections']['storage']['data']['location_kind'] ) );
			self::assertNotSame( 'custom_file', $decoded['sections']['storage']['data']['location_kind'] );
		}
	}

	public function test_troubleshooting_installation_view_shows_zero_path_location_kind_label(): void {
		self::load_view_fixtures();
		$service         = new TroubleshootingService( $this->createStub( LocalTroubleshootingService::class ), new ProviderRegistry(), installation_facts: $this->installation_facts( SecretsStorageProvisioner::LOCATION_KIND_AUTO_DEFAULT ) );
		$troubleshooting = $service->installation_payload( array( 'message' => null ), TroubleshootingTestFixtures::assoc( state: 'healthy', message: 'Encrypted secrets storage is configured and authenticated.' ) );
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

		$result      = SecretsStorageProvisioningResult::storage_needs_attention(
			'/srv/private-canary/.ran-booster/0123456789abcdef/ran-booster-store.json',
			SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL,
			'storage_directory_unusable',
			'The configured secrets directory is not owned by the PHP process user.',
			TroubleshootingTestFixtures::assoc( cause_code: 'ownership_mismatch', component: '/srv/private-canary/.ran-booster/0123456789abcdef', observed_uid: 1001, expected_uid: 33, open_basedir: '/srv/allowed-basedir-canary' )
		);
		$presenter   = new SecretsStorageSetupPresenter();
		$url         = 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage';
		$abspath     = '/srv/webroot-abspath-canary';
		$environment = TroubleshootingTestFixtures::assoc( php_uid: 33, php_user: 'www-data', document_root: '/srv/webroot-docroot-canary', open_basedir: '/srv/allowed-basedir-canary' );

		$privileged = $presenter->build( $result, $url, $abspath, true, null, $environment );
		self::assertIsArray( $privileged['environment_context'] );
		self::assertIsArray( $privileged['diagnostic_details'] );
		TroubleshootingTestFixtures::assert_assoc( $privileged['environment_context'], php_process_identity: 'www-data (UID 33)', detected_webroot: '/srv/webroot-docroot-canary', open_basedir: '/srv/allowed-basedir-canary' );
		self::assertSame( 'Observed UID 1001; expected PHP process UID 33.', $privileged['diagnostic_details']['ownership_summary'] ?? null );

		$html = self::render_settings( $privileged );
		foreach ( array( 'www-data (UID 33)', '/srv/webroot-docroot-canary', '/srv/allowed-basedir-canary', 'Observed UID 1001; expected PHP process UID 33.', 'data-ran-booster-storage-diagnostic-details', 'data-ran-booster-storage-environment-context' ) as $expected ) {
			self::assertStringContainsString( $expected, $html );
		}

		$no_posix = $presenter->build( $result, $url, $abspath, true, null, TroubleshootingTestFixtures::assoc( php_uid: null, php_user: null, document_root: null, open_basedir: '' ) );
		self::assertIsArray( $no_posix['environment_context'] );
		TroubleshootingTestFixtures::assert_assoc( $no_posix['environment_context'], php_process_identity: 'Unavailable (POSIX functions not active)', detected_webroot: '/srv/webroot-abspath-canary', open_basedir: null );

		$unprivileged = $presenter->build( $result, $url, $abspath, false, null, $environment );
		self::assertSame( array( null, null ), array( $unprivileged['environment_context'], $unprivileged['diagnostic_details'] ) );
		TroubleshootingTestFixtures::assert_none_contained( array( 'www-data', '1001', 'UID 33', '/srv/webroot-docroot-canary', '/srv/allowed-basedir-canary', '/srv/private-canary' ), self::render_settings( $unprivileged ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_privacy_canary_blocks_paths_uids_and_open_basedir_from_troubleshooting_report_summary_and_logs(): void {
		$path_canary = '/srv/secret-vault-path-canary/custom-dir';
		$uid_canary  = 987654;
		$basedir     = '/srv/secret-open-basedir-canary';
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $path_canary );

		$this->start_log_capture();
		$facts = new InstallationFacts( new ProviderRegistry() );
		$env   = $facts->environment();
		$conf  = $facts->core_configuration();
		self::assertSame( array( 'Configured; value withheld', 'Custom directory' ), array( $conf['RAN_BOOSTER_ENCRYPTED_SECRETS_DIR'], $conf['Secure storage location'] ) );
		self::assertContains( $env['PHP INI open_basedir'], array( 'Default', 'Configured; value withheld' ) );

		$details = TroubleshootingTestFixtures::assoc( configured_location: $path_canary, storage_file: $path_canary . '/ran-booster-store.json', observed_uid: $uid_canary, open_basedir: $basedir );
		$json    = ( new SupportReport( $facts ) )->generate( TroubleshootingTestFixtures::assoc( state: 'actionable', details: $details ) )['text'];
		$summary = SupportReport::plain_text_summary( $json );
		TroubleshootingTestFixtures::assert_assoc( TroubleshootingTestFixtures::decode_json( $json )['sections']['storage']['data'], location_kind: 'custom_dir', configuration_source: 'constant' );

		$service = new GeneralSettingsAdminService( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) );
		$service->log_secrets_storage_diagnostic(
			SecretsStorageProvisioningResult::storage_needs_attention(
				$details['storage_file'],
				SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL,
				'storage_directory_unavailable',
				'PHP cannot see the configured storage directory because open_basedir excludes it.',
				TroubleshootingTestFixtures::assoc( cause_code: 'open_basedir_excluded', component: $path_canary, observed_uid: $uid_canary, open_basedir: $basedir )
			)
		);
		$log_blob = implode( "\n", $this->captured_log_lines() );
		self::assertStringContainsString( 'storage_directory_unavailable', $log_blob );

		TroubleshootingTestFixtures::assert_none_contained( array( $path_canary, 'secret-vault-path-canary', (string) $uid_canary, $basedir ), implode( ' ', $env ), implode( ' ', $conf ), $json, $summary, $log_blob );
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
}
