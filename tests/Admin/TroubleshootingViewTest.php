<?php
/**
 * Capability, escaping, passive-read, constant-projection, and OOB view tests for Troubleshooting.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\Admin\GeneralSettingsAdminService;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Booster;
use RAN\Dashboard;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;

/** Contracts for Troubleshooting capability boundaries, escaping, constant overrides, and OOB fragments. */
final class TroubleshootingViewTest extends TroubleshootingViewTestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_storage_test_option_read'],
			$GLOBALS['ran_booster_dashboard_test_multisite']
		);
		parent::tearDown();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_storage_projection_reads_private_configuration_only_for_both_capabilities(): void {
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/configured' );
		$provisioner = new class() extends SecretsStorageProvisioner {
			public int $reads = 0;

			public function configuration_facts(): array {
				++$this->reads;
				return array(
					'path'   => '/private/configured/secrets.json',
					'source' => 'manual',
				);
			}
		};
		$secrets     = $this->createStub( SecretsFile::class );
		$dashboard   = new Dashboard(
			$this->createStub( Database::class ),
			$this->createStub( PluginRepository::class ),
			$this->createStub( Booster::class ),
			$this->createStub( ThemeRepository::class ),
			new ProviderSettingsPresenter( new ProviderRegistry(), $secrets, new CredentialUsageReader() ),
			new TroubleshootingService( new LocalTroubleshootingService( $secrets ), new ProviderRegistry() ),
			secrets_storage: $provisioner
		);
		foreach ( array( 'manage_options', 'activate_plugins' ) as $denied ) {
			$GLOBALS['ran_booster_test_capabilities'] = array( $denied => false );
			self::assertArrayNotHasKey( 'details', $dashboard->storage_installation_projection() );
		}
		self::assertSame( 0, $provisioner->reads );
		$GLOBALS['ran_booster_test_capabilities'] = array();
		$projection                               = $dashboard->storage_installation_projection();
		self::assertArrayHasKey( 'details', $projection );
		$details = $projection['details'] ?? array();
		self::assertSame( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $details['configuration'] );
		self::assertSame( '/private/configured', $details['configured_location'] );
		self::assertSame( '/private/configured/secrets.json', $details['storage_file'] );
		self::assertSame( 'manual', $details['path_source'] );
		self::assertSame( 1, $provisioner->reads );
	}

	public function test_installation_escapes_untrusted_facts_and_renders_read_only_without_mutation_forms(): void {
		$html = $this->render_troubleshooting(
			array(
				'providers'            => array(),
				'environment'          => array(
					'WordPress'  => '<wordpress>',
					'PHP'        => '<runtime>',
					'Database'   => '<database>',
					'Web server' => '<server>',
				),
				'storage'              => array(
					'state'   => 'actionable',
					'message' => '<storage>',
					'url'     => 'https://example.test/settings',
					'details' => array(
						'configuration'       => '<constant>',
						'configured_location' => '<location>',
						'storage_file'        => '<file>',
						'path_source'         => 'manual',
					),
				),
				'github_supplier'      => 'GitHub is unavailable because <alpha> could not load.',
				'components'           => array(
					array(
						'Name'           => 'GitHub',
						'Provider'       => 'gh',
						'Implementation' => '<component-implementation>',
					),
					array(
						'Name' => 'Extension "<unsafe>"',
						'Fact' => 'value',
					),
				),
				'installation_details' => array( 'Core updates' => array( 'Marker commit' => '<commit>' ) ),
				'package_inventory'    => array(
					'state'   => 'incomplete',
					'message' => 'Inventory <script>alert("inv")</script>',
					'steps'   => array( 'Fix "><img src=x onerror=alert("step")>' ),
				),
			)
		);

		self::assert_omits_all( $html, array( '<form', 'value="adopt-github"', 'value="recover-github-native"', 'value="run-troubleshooting"' ) );
		foreach ( array( '<wordpress>', '<runtime>', '<database>', '<server>', '<storage>', '<constant>', '<location>', '<file>', '<alpha>', '<component-implementation>', '<unsafe>', '<commit>', 'Inventory <script>alert("inv")</script>', 'Fix "><img src=x onerror=alert("step")>' ) as $raw ) {
			self::assertStringNotContainsString( $raw, $html );
			self::assertStringContainsString( htmlspecialchars( $raw, ENT_QUOTES ), $html );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_installation_panel_renders_deployment_failure_emails_constant_without_reading_option(): void {
		define( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS', false );
		$options_read                                    = array();
		$GLOBALS['ran_booster_storage_test_option_read'] = static function ( string $option ) use ( &$options_read ): void {
			$options_read[] = $option;
		};

		$local           = self::createConfiguredStub(
			LocalTroubleshootingService::class,
			array(
				'database_installation_status' => null,
				'package_inventory_status'     => null,
			)
		);
		$troubleshooting = ( new TroubleshootingService( $local, new ProviderRegistry() ) )->installation_payload(
			array( 'message' => null ),
			array(
				'state'   => 'healthy',
				'message' => 'Storage is ready.',
			)
		);
		self::assertNotContains( GeneralPreferenceStore::OPTION_NAME, $options_read );

		$xpath = $this->xpath( $this->render_troubleshooting( $troubleshooting ) );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//dt[text()="RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS"]/following-sibling::dd/code[text()="Disabled; source=code; locked"])' )
		);
	}

	public function test_installation_and_diagnostics_panels_gate_admin_links_by_capability(): void {
		$service        = new GeneralSettingsAdminService( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) );
		$render_storage = function ( ?SecretsStorageProvisioningResult $result, bool $manage_options ) use ( $service ): string {
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => $manage_options,
				'activate_plugins' => false,
			);
			return $this->render_installation(
				array( 'storage' => $service->storage_installation_projection( $result, 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage' ) )
			);
		};

		$unreadable = SecretsStorageProvisioningResult::unsupported( 'storage_status_unavailable', 'Storage status is unavailable.' );
		self::assert_contains_all( $render_storage( $unreadable, true ), array( 'panel=logging', 'tab=documentation#ran-booster-credential-storage' ) );
		self::assertStringNotContainsString( '<a ', $render_storage( $unreadable, false ) );

		$actionable = SecretsStorageProvisioningResult::manual_required( 'wp_config_not_writable', 'Manual setup required.' );
		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-storage', $render_storage( $actionable, true ) );
		self::assertStringNotContainsString( 'page=ran-booster-settings#ran-booster-storage', $render_storage( $actionable, false ) );

		$diag_payload                             = array(
			'providers'   => array( 'gh' => 'GitHub' ),
			'credentials' => array(),
			'ran'         => true,
			'results'     => array(
				array(
					'status'      => 'warn',
					'code'        => 'local.deployment_attempts.attention_required',
					'message'     => 'Needs attention.',
					'remediation' => 'Plain remediation.',
				),
				array(
					'status'      => 'fail',
					'code'        => 'local.database.schema_unavailable',
					'message'     => 'Database unavailable.',
					'remediation' => 'Plain db remediation.',
				),
			),
		);
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
		self::assert_contains_all( $this->render_troubleshooting( $diag_payload, 'diagnostics' ), array( 'Open Deployment activity', 'Open Installation' ) );
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		$denied_diag                              = $this->render_troubleshooting( $diag_payload, 'diagnostics' );
		self::assert_contains_all( $denied_diag, array( 'Plain remediation.', 'Plain db remediation.' ) );
		self::assert_omits_all( $denied_diag, array( 'Open Deployment activity', 'Open Installation' ) );

		$zero_payload                             = array(
			'providers'   => array(),
			'credentials' => array(),
			'ran'         => false,
			'results'     => array(),
		);
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
		self::assertStringContainsString( 'plugins.php', $this->render_troubleshooting( $zero_payload, 'diagnostics' ) );
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => false,
			'activate_plugins' => false,
		);
		self::assertStringNotContainsString( 'plugins.php', $this->render_troubleshooting( $zero_payload, 'diagnostics' ) );
	}

	public function test_installation_links_extensions_to_plugins_and_clarifies_inactive_rows(): void {
		$components = array(
			array(
				'Name'           => 'GitHub',
				'Provider'       => 'gh',
				'Supplier'       => 'Included with Booster',
				'Admission'      => 'Admitted',
				'Active'         => 'Yes',
				'Version'        => '1.0.0-beta.42',
				'Implementation' => 'github-hash',
				'Archive API'    => '2',
			),
			array(
				'Name'           => 'Bitbucket Cloud',
				'Plugin Name'    => 'RAN Booster for Bitbucket Cloud',
				'Provider'       => 'bb',
				'Installed'      => 'Yes',
				'Active'         => 'Yes',
				'Admission'      => 'Admitted',
				'Version'        => '1.0.0-beta.41',
				'Implementation' => 'bb-hash',
				'Archive API'    => '2',
			),
			array(
				'Name'        => 'WP Pusher Migrator',
				'Plugin Name' => 'RAN Booster Migrator for WP Pusher',
				'Installed'   => 'Yes',
				'Active'      => 'Yes',
				'Version'     => '0.1.0-beta.15',
			),
			array(
				'Name'        => 'Custom Add-on',
				'Plugin Name' => 'RAN Booster Custom Add-on',
				'Installed'   => 'Yes',
				'Active'      => 'Yes',
				'Add-on'      => 'custom-addon',
				'Tab'         => 'custom',
				'Version'     => '1.2.0',
			),
			array(
				'Name'        => 'Inactive Provider',
				'Plugin Name' => 'RAN Booster Inactive Provider',
				'Installed'   => 'Yes',
				'Active'      => 'No',
				'Version'     => '1.0.0',
			),
			array(
				'Name'      => 'Inactive Migrator "<unsafe>"',
				'Installed' => 'Yes',
				'Active'    => 'No',
				'Version'   => '0.2.0',
			),
		);

		foreach ( array(
			array( false, 'activate_plugins', 'https://example.test/wp-admin/plugins.php' ),
			array( true, 'manage_network_plugins', 'https://example.test/wp-admin/network/plugins.php' ),
		) as list( $multisite, $capability, $expected_base ) ) {
			$GLOBALS['ran_booster_dashboard_test_multisite'] = $multisite;
			$GLOBALS['ran_booster_test_capabilities']        = array(
				'manage_options'         => true,
				'activate_plugins'       => ! $multisite,
				'manage_network_plugins' => $multisite,
			);

			$authorized = $this->render_installation( array( 'components' => $components ) );
			$xpath      = $this->xpath( $authorized );

			// Never nest links inside <summary>; never expose Plugin Name as a technical <dt> row; never link bundled GitHub.
			self::assertSame( 0.0, $xpath->evaluate( 'count(//summary//a)' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//dt[text()="Plugin Name"])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-github-provider-diagnostics"]//a)' ) );

			// Active external provider, migrator, and add-on render Manage plugin links inside the expanded disclosure body.
			$bb_url       = $expected_base . '?s=' . rawurlencode( 'RAN Booster for Bitbucket Cloud' );
			$migrator_url = $expected_base . '?s=' . rawurlencode( 'RAN Booster Migrator for WP Pusher' );
			$addon_url    = $expected_base . '?s=' . rawurlencode( 'RAN Booster Custom Add-on' );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure-content]//p[contains(@class,"ran-booster-standalone-link-row")]/a[@href="' . $bb_url . '"][normalize-space()="Manage plugin: Bitbucket Cloud"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure-content]//p[contains(@class,"ran-booster-standalone-link-row")]/a[@href="' . $migrator_url . '"][normalize-space()="Manage plugin: WP Pusher Migrator"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure-content]//p[contains(@class,"ran-booster-standalone-link-row")]/a[@href="' . $addon_url . '"][normalize-space()="Manage plugin: Custom Add-on"])' ) );

			// Inactive installed rows render static cards with inline filtered Plugins link and screen-reader context.
			$inactive_provider_url = $expected_base . '?s=' . rawurlencode( 'RAN Booster Inactive Provider' );
			$inactive_migrator_url = $expected_base . '?s=' . rawurlencode( 'Inactive Migrator "<unsafe>"' );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//div[contains(@class,"ran-booster-disclosure-card--static")]//span[contains(@class,"ran-booster-disclosure-card__description")][normalize-space()="Installed extension · Activate in Plugins: Inactive Provider to view details."]/a[@href="' . $inactive_provider_url . '"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//div[contains(@class,"ran-booster-disclosure-card--static")]//span[contains(@class,"ran-booster-disclosure-card__description")]/a[@href="' . $inactive_migrator_url . '"]/span[@class="screen-reader-text"])' ) );
			self::assertStringNotContainsString( '<unsafe>', $authorized );

			// Unauthorized users (missing the active site/network plugin capability) get no Plugins links and plain inactive copy.
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options' => true,
				$capability      => false,
			);
			$unauthorized                             = $this->render_installation( array( 'components' => $components ) );
			$denied_xpath                             = $this->xpath( $unauthorized );
			self::assertSame( 0.0, $denied_xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-components-heading"]//a)' ) );
			self::assertSame( 2.0, $denied_xpath->evaluate( 'count(//div[contains(@class,"ran-booster-disclosure-card--static")]//span[contains(@class,"ran-booster-disclosure-card__description")][normalize-space()="Installed extension · Details appear once activated."])' ) );
			self::assertStringNotContainsString( 'Activate in', $unauthorized );
			self::assertStringNotContainsString( 'Manage plugin', $unauthorized );
		}
	}

	public function test_credential_health_label_escapes_and_toggles_oob_attribute(): void {
		foreach ( array( false, true ) as $oob ) {
			$html = trim(
				$this->render_view_data(
					array(
						'credential_health_id'        => 'fixture',
						'credential_health_label'     => 'Expires <soon>',
						'credential_health_label_oob' => $oob,
					),
					'provider-credential-health-label.php'
				)
			);
			self::assertSame(
				'<span id="ran-booster-credential-health-fixture"' . ( $oob ? ' hx-swap-oob="true"' : '' ) . '>Expires &lt;soon&gt;</span>',
				$html
			);
		}
	}

	/**
	 * @param array<string, mixed> $troubleshooting
	 * @param array<string, mixed> $core_self_update
	 */
	private function render_troubleshooting( array $troubleshooting, string $panel = 'installation', array $core_self_update = array() ): string {
		return $this->render_view_data(
			array(
				'troubleshooting_panel' => $panel,
				'troubleshooting'       => $troubleshooting,
				'core_self_update'      => $core_self_update,
			),
			'troubleshooting.php'
		);
	}

	/**
	 * @param array<string, mixed> $troubleshooting
	 * @param array<string, mixed> $core_self_update
	 */
	private function render_installation( array $troubleshooting, array $core_self_update = array() ): string {
		return $this->render_view_data(
			array(
				'troubleshooting'  => $troubleshooting,
				'core_self_update' => $core_self_update,
			),
			'troubleshooting-installation.php'
		);
	}
}
