<?php
/**
 * Compact capability, escaping, rollup, passive-read, and OOB view tests for Troubleshooting.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;

/** Contracts for Troubleshooting capability boundaries, escaping, badge rollups, and passive projections. */
final class TroubleshootingViewTest extends TroubleshootingViewTestCase {
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_storage_projection_reads_private_configuration_only_for_both_capabilities(): void {
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/configured' );
		$provisioner = new class() extends \RAN\Secrets\SecretsStorageProvisioner {
			public int $reads = 0;
			public function configuration_facts(): array {
				++$this->reads;
				return array(
					'path'   => '/private/configured/secrets.json',
					'source' => 'manual',
				);
			}
		};
		$secrets     = $this->createStub( \RAN\Secrets\SecretsFile::class );
		$dashboard   = new \RAN\Dashboard(
			$this->createStub( \RAN\Storage\Database::class ),
			$this->createStub( \RAN\Storage\PluginRepository::class ),
			$this->createStub( \RAN\Booster::class ),
			$this->createStub( \RAN\Storage\ThemeRepository::class ),
			new \RAN\Admin\ProviderSettingsPresenter( new \RAN\RepositoryProvider\ProviderRegistry(), $secrets, new \RAN\Storage\CredentialUsageReader() ),
			new \RAN\Troubleshooting\TroubleshootingService(
				new \RAN\Troubleshooting\LocalTroubleshootingService( $secrets ),
				new \RAN\RepositoryProvider\ProviderRegistry()
			),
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
		$troubleshooting_panel = 'installation';
		$troubleshooting       = array(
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
			'installation_details' => array(
				'Core updates' => array(
					'Marker commit' => '<commit>',
				),
			),
			'package_inventory'    => array(
				'state'   => 'incomplete',
				'message' => 'Inventory <script>alert("inv")</script>',
				'steps'   => array( 'Fix "><img src=x onerror=alert("step")>' ),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( '<form', $html );
		self::assertStringNotContainsString( 'value="adopt-github"', $html );
		self::assertStringNotContainsString( 'value="recover-github-native"', $html );
		self::assertStringNotContainsString( 'value="run-troubleshooting"', $html );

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
		$troubleshooting  = array(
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
		);
		$core_self_update = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting-installation.php';
		$html     = (string) ob_get_clean();
		$document = new \DOMDocument();
		$document->loadHTML( '<!doctype html><html><body>' . $html . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		$card  = '//*[@id="ran-booster-installation-storage"]';
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(' . $card . '/details/summary/span[@data-ran-booster-ui-disclosure-meta]/span[@data-ran-booster-badge and @data-ran-booster-badge-intent="' . $expected_intent . '" and normalize-space(.)="' . $expected_label . '"])' )
		);
		self::assertSame(
			$expected_open ? 1.0 : 0.0,
			$xpath->evaluate( 'count(' . $card . '/details[@open])' )
		);
	}

	/** @return array<string, array{array<string, string>, string}> */
	public static function unavailable_provider_recovery_cases(): array {
		return array(
			'github add-on conflict'  => array(
				array(
					'Name'         => 'GitHub',
					'Provider'     => 'gh',
					'Availability' => 'Unavailable',
					'Supplier'     => 'More than one add-on',
				),
				'Deactivate conflicting GitHub provider add-ons',
			),
			'github add-on failed'    => array(
				array(
					'Name'         => 'GitHub',
					'Provider'     => 'gh',
					'Availability' => 'Unavailable',
					'Supplier'     => 'Add-on failed to load',
				),
				'Deactivate or update the failing add-on',
			),
			'bundled github failed'   => array(
				array(
					'Name'         => 'GitHub',
					'Provider'     => 'gh',
					'Availability' => 'Unavailable',
					'Supplier'     => 'Included module failed to load',
				),
				'Verify Booster’s installed plugin files are intact',
			),
			'generic provider failed' => array(
				array(
					'Name'         => 'Bitbucket',
					'Provider'     => 'bb',
					'Availability' => 'Unavailable',
				),
				'compatible with this Booster Provider API version',
			),
		);
	}

	/** @param array<string, string> $component */
	#[DataProvider( 'unavailable_provider_recovery_cases' )]
	public function test_unavailable_provider_surfaces_inline_recovery_steps( array $component, string $expected_step ): void {
		$troubleshooting  = array(
			'components' => array( $component ),
		);
		$core_self_update = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting-installation.php';
		$html     = (string) ob_get_clean();
		$document = new \DOMDocument();
		$document->loadHTML( '<!doctype html><html><body>' . $html . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-components-heading"]//details[@open])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-components-heading"]//span[@data-ran-booster-badge-intent="high" and text()="Unavailable"])' ) );
		self::assertStringContainsString( $expected_step, $html );
		self::assertStringContainsString( 'Open WordPress Plugins', $html );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_installation_panel_renders_deployment_failure_emails_constant_from_installation_payload(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		define( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS', false );
		$options_read                                    = array();
		$GLOBALS['ran_booster_storage_test_option_read'] = static function ( string $option ) use ( &$options_read ): void {
			$options_read[] = $option;
		};
		$local                 = new class() extends \RAN\Troubleshooting\LocalTroubleshootingService {
			public function __construct() {
			}
			#[\Override]
			public function database_installation_status( ?string $recorded_schema_version = null ): ?array {
				unset( $recorded_schema_version );
				return null;
			}
			#[\Override]
			public function package_inventory_status(): ?array {
				return null;
			}
		};
		$service               = new \RAN\Troubleshooting\TroubleshootingService( $local, new \RAN\RepositoryProvider\ProviderRegistry() );
		$troubleshooting_panel = 'installation';
		$troubleshooting       = $service->installation_payload(
			array( 'message' => null ),
			array(
				'state'   => 'healthy',
				'message' => 'Storage is ready.',
			)
		);
		self::assertNotContains( \RAN\Settings\GeneralPreferenceStore::OPTION_NAME, $options_read );
		$core_self_update = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html     = (string) ob_get_clean();
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//summary[not(@aria-label) and .//span[contains(@class, "ran-booster-troubleshooting__entry-title") and normalize-space(.)="Environment"]]/following-sibling::div[@data-ran-booster-ui-disclosure-content]//dt[text()="RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS"]/following-sibling::dd/code[text()="Disabled; source=code; locked"])' )
		);
	}

	public function test_installation_and_support_report_panels_link_settings_and_logging(): void {
		$prev_caps = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		try {
			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
			$troubleshooting                          = array( 'installation_details' => array() );
			$core_self_update                         = array( 'reason' => 'preference_disabled' );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/troubleshooting-installation.php';
			$install_html = (string) ob_get_clean();
			$doc          = new \DOMDocument();
			$doc->loadHTML( '<!doctype html><html><body>' . $install_html . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new \DOMXPath( $doc );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure-content]//a[contains(@href, "page=ran-booster-settings#ran-booster-general-self_update_discovery") and text()="Settings"])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//summary//a)' ) );

			$troubleshooting_panel = 'support-report';
			$troubleshooting       = array(
				'report'           => '',
				'report_generated' => false,
				'report_filename'  => '',
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
			$support_html = (string) ob_get_clean();
			self::assertStringContainsString( 'start <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=logging">Logging</a>', $support_html );
			self::assertStringContainsString( 'inspect the PHP and web-server error logs on the server', $support_html );
			self::assertStringNotContainsString( 'ask someone', $support_html );

			$service        = new \RAN\Admin\GeneralSettingsAdminService(
				$this->createStub( \RAN\Storage\PluginRepository::class ),
				$this->createStub( \RAN\Storage\ThemeRepository::class )
			);
			$render_storage = static function ( ?\RAN\Secrets\SecretsStorageProvisioningResult $result, bool $manage_options ) use ( $service ): string {
				$GLOBALS['ran_booster_test_capabilities'] = array(
					'manage_options'   => $manage_options,
					'activate_plugins' => false,
				);
				$troubleshooting                          = array(
					'storage' => $service->storage_installation_projection( $result, 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage' ),
				);
				$core_self_update                         = array();
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/troubleshooting-installation.php';
				return (string) ob_get_clean();
			};

			$unreadable_result = \RAN\Secrets\SecretsStorageProvisioningResult::unsupported( 'storage_status_unavailable', 'Storage status is unavailable. No setup or recovery action has been performed.' );
			$allowed_storage   = $render_storage( $unreadable_result, true );
			self::assertStringContainsString( 'id="ran-booster-installation-storage"', $allowed_storage );
			self::assertStringContainsString( '<details class="ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback open>', $allowed_storage );
			self::assertStringContainsString( 'Turn on <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=logging">logging</a>, then reload this page to record why. Also check that the web server can read the folder set in <code>RAN_BOOSTER_ENCRYPTED_SECRETS_DIR</code> in <code>wp-config.php</code>.', $allowed_storage );
			self::assertStringContainsString( 'tab=documentation#ran-booster-credential-storage">Read credential storage documentation</a>', $allowed_storage );
			self::assertStringNotContainsString( 'Open Diagnostics', $allowed_storage );
			self::assertStringNotContainsString( 'page=ran-booster-settings#ran-booster-storage', $allowed_storage );

			$denied_storage = $render_storage( $unreadable_result, false );
			self::assertStringContainsString( 'Turn on logging, then reload this page to record why. Also check that the web server can read the folder set in <code>RAN_BOOSTER_ENCRYPTED_SECRETS_DIR</code> in <code>wp-config.php</code>.', $denied_storage );
			self::assertStringNotContainsString( '<a ', $denied_storage );

			$unsupported_storage = $render_storage( \RAN\Secrets\SecretsStorageProvisioningResult::unsupported( 'sodium_unavailable', 'PHP sodium support is required.' ), true );
			self::assertStringContainsString( 'PHP sodium support is required.', $unsupported_storage );
			self::assertStringContainsString( 'tab=documentation#ran-booster-credential-storage">Read credential storage documentation</a>', $unsupported_storage );
			self::assertStringNotContainsString( 'wp-config.php', $unsupported_storage );
			self::assertStringNotContainsString( 'panel=logging', $unsupported_storage );
			self::assertStringNotContainsString( 'page=ran-booster-settings#ran-booster-storage', $unsupported_storage );

			$unknown_storage = $render_storage( null, true );
			self::assertStringContainsString( '<details class="ran-booster-disclosure" data-ran-booster-ui-disclosure-fallback open>', $unknown_storage );
			self::assertStringContainsString( 'Booster checks credential storage only for people who can manage plugins, and your account can&#039;t.', $unknown_storage );
			self::assertStringNotContainsString( 'wp-config.php', $unknown_storage );
			self::assertStringNotContainsString( 'panel=logging', $unknown_storage );
			self::assertStringNotContainsString( 'page=ran-booster-settings#ran-booster-storage', $unknown_storage );

			$actionable_result = \RAN\Secrets\SecretsStorageProvisioningResult::manual_required( 'wp_config_not_writable', 'Manual setup required.' );
			self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-storage">Open secure credential storage settings</a>', $render_storage( $actionable_result, true ) );
			self::assertStringNotContainsString( 'page=ran-booster-settings#ran-booster-storage', $render_storage( $actionable_result, false ) );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
			if ( null !== $prev_caps ) {
				$GLOBALS['ran_booster_test_capabilities'] = $prev_caps;
			}
		}
	}

	public function test_diagnostics_panel_preserves_remediation_and_appends_capability_gated_links(): void {
		$prev_caps = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		try {
			$troubleshooting_panel = 'diagnostics';
			$troubleshooting       = array(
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
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
			$allowed_html = (string) ob_get_clean();
			self::assertStringContainsString( 'Plain remediation. <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">Open Deployment activity</a>', $allowed_html );
			self::assertStringContainsString( 'Plain db remediation. <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">Open Installation</a>', $allowed_html );

			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
			$denied_html = (string) ob_get_clean();
			self::assertStringContainsString( 'Plain remediation.', $denied_html );
			self::assertStringContainsString( 'Plain db remediation.', $denied_html );
			self::assertStringNotContainsString( 'Open Deployment activity', $denied_html );
			self::assertStringNotContainsString( 'Open Installation', $denied_html );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
			if ( null !== $prev_caps ) {
				$GLOBALS['ran_booster_test_capabilities'] = $prev_caps;
			}
		}
	}

	public function test_diagnostics_zero_providers_notice_gates_plugins_link_by_capability(): void {
		$prev_caps = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		try {
			$troubleshooting_panel = 'diagnostics';
			$troubleshooting       = array(
				'providers'   => array(),
				'credentials' => array(),
				'ran'         => false,
				'results'     => array(),
			);

			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => true,
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
			$zero_allowed = (string) ob_get_clean();
			self::assertStringContainsString( 'active in <a href="https://example.test/wp-admin/plugins.php">Plugins</a>.', $zero_allowed );
			self::assertStringNotContainsString( 'Review Installation', $zero_allowed );
			self::assertStringNotContainsString( 'Generate Diagnostic report', $zero_allowed );

			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => false,
				'activate_plugins' => false,
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
			$zero_denied = (string) ob_get_clean();
			self::assertStringContainsString( 'active in Plugins.', $zero_denied );
			self::assertStringNotContainsString( 'plugins.php', $zero_denied );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
			if ( null !== $prev_caps ) {
				$GLOBALS['ran_booster_test_capabilities'] = $prev_caps;
			}
		}
	}

	public function test_credential_health_label_is_replaced_out_of_band_only_in_the_validation_response(): void {
		$credential_health_id    = 'fixture';
		$credential_health_label = 'Expires <soon>';
		foreach ( array( false, true ) as $credential_health_label_oob ) {
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider-credential-health-label.php';
			$html = trim( (string) ob_get_clean() );
			self::assertSame(
				'<span id="ran-booster-credential-health-fixture"' . ( $credential_health_label_oob ? ' hx-swap-oob="true"' : '' ) . '>Expires &lt;soon&gt;</span>',
				$html
			);
		}

		$controller = (string) file_get_contents( dirname( __DIR__, 2 ) . '/RAN/Admin/ProviderProfileAdminController.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads repository source in a contract test.
		if ( 1 !== preg_match( '/function respond_to_htmx_credential_validation\([\s\S]*?\n\t}\n/', $controller, $m ) ) {
			self::fail( 'The credential validation HTMX response is missing.' );
		}
		$response = $m[0];
		self::assertStringContainsString( '$credential_health_label_oob   = true;', $response );
		self::assertMatchesRegularExpression( "#require [^;]+'/views/provider-credential-health\\.php';\s+require [^;]+'/views/provider-credential-health-label\\.php';#", $response );
	}
}
