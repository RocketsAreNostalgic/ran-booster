<?php
/**
 * Compact capability, escaping, rollup, passive-read, and OOB view tests for Troubleshooting.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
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

/** Contracts for Troubleshooting capability boundaries, escaping, badge rollups, and passive projections. */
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
		$details                                  = $dashboard->storage_installation_projection()['details'] ?? array();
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

	/** @return array<string, array{string, ?string, string, string, bool}> */
	public static function unified_storage_rollup_cases(): array {
		return array(
			'healthy + ready'                    => array( 'healthy', 'ready', 'Healthy', 'stable', false ),
			'configured + ready'                 => array( 'configured', 'ready', 'Path configured', 'none', false ),
			'actionable + ready'                 => array( 'actionable', 'ready', 'Needs attention', 'medium', true ),
			'healthy + unsupported database'     => array( 'healthy', 'unsupported', 'Paused', 'high', true ),
			'actionable + schema_unavailable'    => array( 'actionable', 'schema_unavailable', 'Paused', 'high', true ),
			'unavailable + unsupported database' => array( 'unavailable', 'unsupported', 'Needs attention', 'high', true ),
		);
	}

	#[DataProvider( 'unified_storage_rollup_cases' )]
	public function test_unified_storage_badge_rollup_and_auto_expand(
		string $storage_state,
		?string $database_state,
		string $expected_label,
		string $expected_intent,
		bool $expected_open
	): void {
		$xpath = $this->xpath(
			$this->render_installation(
				array(
					'storage'  => array(
						'state'   => $storage_state,
						'message' => 'Storage message.',
					),
					'database' => null === $database_state ? null : array(
						'state'                   => $database_state,
						'schema_version'          => '16.0',
						'expected_schema_version' => '16.0',
						'message'                 => 'Database message.',
						'steps'                   => array(),
					),
				)
			)
		);
		$card  = '//*[@id="ran-booster-installation-storage"]';
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(' . $card . '/details/summary/span[@data-ran-booster-ui-disclosure-meta]/span[@data-ran-booster-badge and @data-ran-booster-badge-intent="' . $expected_intent . '" and normalize-space(.)="' . $expected_label . '"])' )
		);
		self::assertSame( $expected_open ? 1.0 : 0.0, $xpath->evaluate( 'count(' . $card . '/details[@open])' ) );
	}

	/** @return array<string, array{string, string, ?string, string}> */
	public static function unavailable_provider_recovery_cases(): array {
		return array(
			'github add-on conflict'  => array( 'GitHub', 'gh', 'More than one add-on', 'Deactivate conflicting GitHub provider add-ons' ),
			'github add-on failed'    => array( 'GitHub', 'gh', 'Add-on failed to load', 'Deactivate or update the failing add-on' ),
			'bundled github failed'   => array( 'GitHub', 'gh', 'Included module failed to load', 'Verify Booster’s installed plugin files are intact' ),
			'generic provider failed' => array( 'Bitbucket', 'bb', null, 'compatible with this Booster Provider API version' ),
		);
	}

	#[DataProvider( 'unavailable_provider_recovery_cases' )]
	public function test_unavailable_provider_surfaces_inline_recovery_steps( string $name, string $provider, ?string $supplier, string $expected_step ): void {
		$component = array(
			'Name'         => $name,
			'Provider'     => $provider,
			'Availability' => 'Unavailable',
		) + ( null !== $supplier ? array( 'Supplier' => $supplier ) : array() );
		$html      = $this->render_installation( array( 'components' => array( $component ) ) );
		$xpath     = $this->xpath( $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-components-heading"]//details[@open])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-components-heading"]//span[@data-ran-booster-badge-intent="high" and text()="Unavailable"])' ) );
		self::assert_contains_all( $html, array( $expected_step, 'Open WordPress Plugins' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_installation_panel_renders_deployment_failure_emails_constant_from_installation_payload(): void {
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
			$xpath->evaluate( 'count(//summary[not(@aria-label) and .//span[contains(@class, "ran-booster-troubleshooting__entry-title") and normalize-space(.)="Environment"]]/following-sibling::div[@data-ran-booster-ui-disclosure-content]//dt[text()="RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS"]/following-sibling::dd/code[text()="Disabled; source=code; locked"])' )
		);
	}

	public function test_installation_and_support_report_panels_link_settings_and_logging(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
		$xpath                                    = $this->xpath( $this->render_installation( array( 'installation_details' => array() ), array( 'reason' => 'preference_disabled' ) ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure-content]//a[contains(@href, "page=ran-booster-settings#ran-booster-general-self_update_discovery") and text()="Settings"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//summary//a)' ) );

		$support_html = $this->render_troubleshooting(
			array(
				'report'           => '',
				'report_generated' => false,
				'report_filename'  => '',
			),
			'support-report'
		);
		self::assert_contains_all(
			$support_html,
			array( 'start <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=logging">Logging</a>', 'inspect the PHP and web-server error logs on the server' )
		);
		self::assertStringNotContainsString( 'ask someone', $support_html );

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

		$unreadable_result = SecretsStorageProvisioningResult::unsupported( 'storage_status_unavailable', 'Storage status is unavailable. No setup or recovery action has been performed.' );
		$allowed_storage   = $render_storage( $unreadable_result, true );
		self::assert_contains_all(
			$allowed_storage,
			array(
				'id="ran-booster-installation-storage"',
				'<details class="ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback open>',
				'Turn on <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=logging">logging</a>, then reload this page to record why. Also check that the web server can read the folder set in <code>RAN_BOOSTER_ENCRYPTED_SECRETS_DIR</code> in <code>wp-config.php</code>.',
				'tab=documentation#ran-booster-credential-storage">Read credential storage documentation</a>',
			)
		);
		self::assert_omits_all( $allowed_storage, array( 'Open Diagnostics', 'page=ran-booster-settings#ran-booster-storage' ) );

		$denied_storage = $render_storage( $unreadable_result, false );
		self::assertStringContainsString( 'Turn on logging, then reload this page to record why. Also check that the web server can read the folder set in <code>RAN_BOOSTER_ENCRYPTED_SECRETS_DIR</code> in <code>wp-config.php</code>.', $denied_storage );
		self::assertStringNotContainsString( '<a ', $denied_storage );

		$unsupported_storage = $render_storage( SecretsStorageProvisioningResult::unsupported( 'sodium_unavailable', 'PHP sodium support is required.' ), true );
		self::assert_contains_all( $unsupported_storage, array( 'PHP sodium support is required.', 'tab=documentation#ran-booster-credential-storage">Read credential storage documentation</a>' ) );
		self::assert_omits_all( $unsupported_storage, array( 'wp-config.php', 'panel=logging', 'page=ran-booster-settings#ran-booster-storage' ) );

		$unknown_storage = $render_storage( null, true );
		self::assert_contains_all(
			$unknown_storage,
			array( '<details class="ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback open>', 'Booster checks credential storage only for people who can manage plugins, and your account can&#039;t.' )
		);
		self::assert_omits_all( $unknown_storage, array( 'wp-config.php', 'panel=logging', 'page=ran-booster-settings#ran-booster-storage' ) );

		$actionable_result = SecretsStorageProvisioningResult::manual_required( 'wp_config_not_writable', 'Manual setup required.' );
		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-storage">Open secure credential storage settings</a>', $render_storage( $actionable_result, true ) );
		self::assertStringNotContainsString( 'page=ran-booster-settings#ran-booster-storage', $render_storage( $actionable_result, false ) );
	}

	public function test_diagnostics_panel_preserves_remediation_and_appends_capability_gated_links(): void {
		$payload = array(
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
		self::assert_contains_all(
			$this->render_troubleshooting( $payload, 'diagnostics' ),
			array(
				'Plain remediation. <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">Open Deployment activity</a>',
				'Plain db remediation. <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">Open Installation</a>',
			)
		);

		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		$denied_html                              = $this->render_troubleshooting( $payload, 'diagnostics' );
		self::assert_contains_all( $denied_html, array( 'Plain remediation.', 'Plain db remediation.' ) );
		self::assert_omits_all( $denied_html, array( 'Open Deployment activity', 'Open Installation' ) );
	}

	public function test_diagnostics_zero_providers_notice_gates_plugins_link_by_capability(): void {
		$payload = array(
			'providers'   => array(),
			'credentials' => array(),
			'ran'         => false,
			'results'     => array(),
		);

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
		$zero_allowed                             = $this->render_troubleshooting( $payload, 'diagnostics' );
		self::assertStringContainsString( 'active in <a href="https://example.test/wp-admin/plugins.php">Plugins</a>.', $zero_allowed );
		self::assert_omits_all( $zero_allowed, array( 'Review Installation', 'Generate Diagnostic report' ) );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => false,
			'activate_plugins' => false,
		);
		$zero_denied                              = $this->render_troubleshooting( $payload, 'diagnostics' );
		self::assertStringContainsString( 'active in Plugins.', $zero_denied );
		self::assertStringNotContainsString( 'plugins.php', $zero_denied );
	}

	public function test_credential_health_label_is_replaced_out_of_band_only_in_the_validation_response(): void {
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

		$controller = (string) file_get_contents( dirname( __DIR__, 2 ) . '/RAN/Admin/ProviderProfileAdminController.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads repository source in a contract test.
		if ( 1 !== preg_match( '/function respond_to_htmx_credential_validation\([\s\S]*?\n\t}\n/', $controller, $m ) ) {
			self::fail( 'The credential validation HTMX response is missing.' );
		}
		self::assertStringContainsString( '$credential_health_label_oob   = true;', $m[0] );
		self::assertMatchesRegularExpression( "#require [^;]+'/views/provider-credential-health\\.php';\s+require [^;]+'/views/provider-credential-health-label\\.php';#", $m[0] );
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
