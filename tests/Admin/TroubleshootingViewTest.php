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
		unset( $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_storage_test_option_read'] );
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
