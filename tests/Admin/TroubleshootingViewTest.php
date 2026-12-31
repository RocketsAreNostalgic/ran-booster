<?php
/**
 * Capability, escaping, passive-read, constant-projection, and OOB view tests for Troubleshooting.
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
use RAN\Storage\DatabaseLifecycleFailure;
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
					'status'      => 'warning',
					'code'        => 'local.deployment_attempts.attention_required',
					'message'     => 'Needs attention.',
					'remediation' => 'Review Deployment activity and reconcile only after confirming the worker has stopped.',
				),
				array(
					'status'      => 'fail',
					'code'        => 'local.database.schema_unavailable',
					'message'     => 'Database unavailable.',
					'remediation' => DatabaseLifecycleFailure::REQUIREMENT,
				),
			),
		);
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
		$authorized_diag                          = $this->render_troubleshooting( $diag_payload, 'diagnostics' );
		self::assert_contains_all(
			$authorized_diag,
			array(
				'Review <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">Deployment activity</a> and reconcile only after confirming the worker has stopped.',
				'Booster database storage needs attention. Review <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">Installation</a> before trying again.',
			)
		);
		self::assert_omits_all( $authorized_diag, array( 'Open Deployment activity', 'Open Installation' ) );
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		$denied_diag                              = $this->render_troubleshooting( $diag_payload, 'diagnostics' );
		self::assert_contains_all(
			$denied_diag,
			array(
				'Review Deployment activity and reconcile only after confirming the worker has stopped.',
				'Booster database storage needs attention. Review Installation before trying again.',
			)
		);
		self::assertSame( 0.0, $this->xpath( $denied_diag )->evaluate( 'count(//td[@data-label="Action"]//a)' ) );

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

	/**
	 * @return iterable<string, array{string, string, string, array<string, string>, string, bool, array<string, bool>, ?string, ?string}>
	 */
	public static function diagnostics_action_link_cases(): iterable {
		yield 'cron_disabled links Activity' => array(
			'local.deployment_worker.cron_disabled',
			'Worker warning.',
			'Confirm an external system cron job runs wp-cron.php or wp cron event run, or use Request deployment runner in Activity.',
			array( 'gh' => 'GitHub' ),
			'gh',
			false,
			array( 'manage_options' => true ),
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity',
			'Activity',
		);
		yield 'wakeup_missing links Deployment activity on multisite' => array(
			'local.deployment_worker.wakeup_missing',
			'Worker warning.',
			'Verify WordPress cron in Site Health, then refresh Deployment activity before resubmitting work.',
			array( 'gh' => 'GitHub' ),
			'gh',
			true,
			array( 'manage_options' => true ),
			'https://example.test/wp-admin/network/admin.php?page=ran-booster&tab=troubleshooting&panel=activity',
			'Deployment activity',
		);
		yield 'cron_lock_stuck links Site Health' => array(
			'local.deployment_worker.cron_lock_stuck',
			'Worker warning.',
			'Check for a stalled PHP cron process or stuck doing_cron lock in Site Health before requesting the deployment runner.',
			array( 'gh' => 'GitHub' ),
			'gh',
			false,
			array( 'view_site_health_checks' => true ),
			'https://example.test/wp-admin/site-health.php',
			'Site Health',
		);
		yield 'wakeup_overdue denied view_site_health_checks stays plain' => array(
			'local.deployment_worker.wakeup_overdue',
			'Worker warning.',
			'Check WP-Cron execution in Site Health and confirm wp-cron.php can run due events before resubmitting work.',
			array( 'gh' => 'GitHub' ),
			'gh',
			false,
			array( 'view_site_health_checks' => false ),
			null,
			null,
		);
		yield 'cron_backlog auto_update_due links Site Health' => array(
			'local.deployment_worker.cron_backlog',
			'Worker warning.',
			'Review overdue WP-Cron tasks in Site Health; requesting the deployment runner may also trigger WordPress automatic updates.',
			array( 'gh' => 'GitHub' ),
			'gh',
			true,
			array( 'view_site_health_checks' => true ),
			'https://example.test/wp-admin/site-health.php',
			'Site Health',
		);
		yield 'cron_backlog regular links Site Health' => array(
			'local.deployment_worker.cron_backlog',
			'Worker warning.',
			'Review overdue WP-Cron tasks in Site Health; requesting the deployment runner will also run due WordPress cron tasks.',
			array( 'gh' => 'GitHub' ),
			'gh',
			false,
			array( 'view_site_health_checks' => true ),
			'https://example.test/wp-admin/site-health.php',
			'Site Health',
		);
		yield 'retention_configuration_invalid links Booster Settings' => array(
			'local.deployment_attempts.retention_configuration_invalid',
			'Invalid retention.',
			'Set RAN_BOOSTER_HISTORY_ROWS to an integer from 200 through 100000 and RAN_BOOSTER_HISTORY_DAYS from 1 through 365 in Booster Settings or wp-config.php, then run diagnostics again.',
			array( 'gh' => 'GitHub' ),
			'gh',
			false,
			array( 'manage_options' => true ),
			'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-general-numeric',
			'Booster Settings',
		);
		yield 'webhook rejected secret_store_unavailable links storage settings' => array(
			'local.webhook_intake.rejected',
			'Last rejected webhook intake for gh: secret_store_unavailable (sidecar) at 2026-09-03T10:05:00Z.',
			'Review Secure credential storage in Booster Settings to restore readable sidecar access.',
			array( 'gh' => 'GitHub' ),
			'gh',
			false,
			array(
				'manage_options'   => true,
				'activate_plugins' => false,
			),
			'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage',
			'Secure credential storage in Booster Settings',
		);
		yield 'webhook rejected multi-provider sweep links matching provider signing secrets' => array(
			'local.webhook_intake.rejected',
			'Last rejected webhook intake for bb: profiles_missing (missing) at 2026-09-03T10:05:00Z.',
			'Add a webhook signing secret on the provider tab and configure the matching secret on the Git provider webhook.',
			array(
				'gh' => 'GitHub',
				'bb' => 'Bitbucket',
			),
			'',
			false,
			array(
				'manage_options'   => true,
				'activate_plugins' => true,
			),
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=bb&view=signing-secrets',
			'provider tab',
		);
		yield 'webhook rejected signing secret denied without CredentialAuthority' => array(
			'local.webhook_intake.rejected',
			'Last rejected webhook intake for gh: signature_mismatch (mismatch) at 2026-09-03T10:05:00Z.',
			'Verify that the webhook secret configured at the Git provider matches a saved Booster signing secret for this provider.',
			array( 'gh' => 'GitHub' ),
			'gh',
			false,
			array(
				'manage_options'   => true,
				'activate_plugins' => false,
			),
			null,
			null,
		);
		yield 'webhook rejected fallback links Logging' => array(
			'local.webhook_intake.rejected',
			'Last rejected webhook intake for gh: unknown_reason (rejected) at 2026-09-03T10:05:00Z.',
			'Review the provider Push-to-Deploy card and enable temporary logging in Troubleshooting if needed.',
			array( 'gh' => 'GitHub' ),
			'gh',
			false,
			array( 'manage_options' => true ),
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=logging',
			'temporary logging in Troubleshooting',
		);
		yield 'webhook rejected signature_missing stays plain' => array(
			'local.webhook_intake.rejected',
			'Last rejected webhook intake for gh: signature_missing (missing) at 2026-09-03T10:05:00Z.',
			'Confirm a webhook secret is configured at the Git provider and check whether a proxy, CDN, or firewall is stripping the signature header.',
			array( 'gh' => 'GitHub' ),
			'gh',
			false,
			array(
				'manage_options'   => true,
				'activate_plugins' => true,
			),
			null,
			null,
		);
	}

	/**
	 * @param array<string, string> $providers
	 * @param array<string, bool>   $capabilities
	 */
	#[DataProvider( 'diagnostics_action_link_cases' )]
	public function test_diagnostics_action_column_links_remediations_inline_with_capability_gates(
		string $code,
		string $message,
		string $remediation,
		array $providers,
		string $selected_provider,
		bool $multisite,
		array $capabilities,
		?string $expected_href,
		?string $expected_text
	): void {
		$GLOBALS['ran_booster_dashboard_test_multisite'] = $multisite;
		$GLOBALS['ran_booster_test_capabilities']        = $capabilities;

		$html  = $this->render_troubleshooting(
			array(
				'providers'         => $providers,
				'selected_provider' => $selected_provider,
				'credentials'       => array(),
				'ran'               => true,
				'results'           => array(
					array(
						'status'      => 'warning',
						'code'        => $code,
						'message'     => $message,
						'remediation' => $remediation,
					),
				),
			),
			'diagnostics'
		);
		$xpath = $this->xpath( $html );
		self::assertSame( $remediation, trim( (string) $xpath->evaluate( 'string(//td[@data-label="Action"])' ) ) );
		if ( null === $expected_href ) {
			self::assertSame( 0.0, $xpath->evaluate( 'count(//td[@data-label="Action"]//a)' ) );
		} else {
			self::assertSame( 1.0, $xpath->evaluate( 'count(//td[@data-label="Action"]//a)' ) );
			self::assertSame( $expected_href, (string) $xpath->evaluate( 'string(//td[@data-label="Action"]//a/@href)' ) );
			self::assertSame( $expected_text, trim( (string) $xpath->evaluate( 'string(//td[@data-label="Action"]//a)' ) ) );
		}
	}

	public function test_installation_provider_recovery_links_gate_plugins_and_diagnostics_by_capability(): void {
		$unavailable = array(
			'components' => array(
				array(
					'Name'         => 'GitHub',
					'Provider'     => 'gh',
					'Supplier'     => 'Add-on failed to load',
					'Availability' => 'Unavailable',
				),
			),
		);

		foreach ( array(
			array( false, 'activate_plugins', 'https://example.test/wp-admin/plugins.php', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=diagnostics' ),
			array( true, 'manage_network_plugins', 'https://example.test/wp-admin/network/plugins.php', 'https://example.test/wp-admin/network/admin.php?page=ran-booster&tab=troubleshooting&panel=diagnostics' ),
		) as list( $multisite, $plugin_cap, $plugins_url, $diagnostics_url ) ) {
			$GLOBALS['ran_booster_dashboard_test_multisite'] = $multisite;
			$GLOBALS['ran_booster_test_capabilities']        = array(
				'manage_options' => true,
				$plugin_cap      => true,
			);
			$both = $this->xpath( $this->render_installation( $unavailable ) );
			self::assertSame( 1.0, $both->evaluate( 'count(//*[@id="ran-booster-github-provider-diagnostics"]//p[contains(@class,"ran-booster-standalone-link-row")]/a[@href="' . $plugins_url . '"][text()="Open WordPress Plugins"])' ) );
			self::assertSame( 1.0, $both->evaluate( 'count(//*[@id="ran-booster-github-provider-diagnostics"]//p[contains(@class,"ran-booster-standalone-link-row")]/a[@href="' . $diagnostics_url . '"][text()="Open Diagnostics"])' ) );

			$GLOBALS['ran_booster_test_capabilities'][ $plugin_cap ] = false;
			$no_plugins_html = $this->render_installation( $unavailable );
			$no_plugins      = $this->xpath( $no_plugins_html );
			self::assertSame( 0.0, $no_plugins->evaluate( 'count(//*[@id="ran-booster-github-provider-diagnostics"]//a[text()="Open WordPress Plugins"])' ) );
			self::assertSame( 'Open Diagnostics', trim( (string) $no_plugins->evaluate( 'string(//*[@id="ran-booster-github-provider-diagnostics"]//p[contains(@class,"ran-booster-standalone-link-row")])' ) ) );

			$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
			$neither = $this->xpath( $this->render_installation( $unavailable ) );
			self::assertSame( 0.0, $neither->evaluate( 'count(//*[@id="ran-booster-github-provider-diagnostics"]//p[contains(@class,"ran-booster-standalone-link-row")])' ) );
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
