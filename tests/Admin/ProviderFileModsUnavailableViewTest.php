<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMXPath;
use LogicException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminStatusSummaryRenderer;
use RAN\Admin\Component\ProviderManagementTableRenderer;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\Interaction\CoreAdminInteractionFacade;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Admin\ProviderRepositoryRowsNormalizer;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Dashboard;
use RAN\RepositoryProvider\Admin\CredentialFieldMetadata;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\WebhookScopeMetadata;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\CredentialValidator;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderDiagnostics;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\CredentialUsageReader;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureCredentialPolicy;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;

require_once __DIR__ . '/Interaction/AdminInteractionWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class ProviderFileModsUnavailableViewTest extends TestCase {

	private const PROVIDER_REASON = 'This site does not allow file changes, so Booster cannot change saved credentials.';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts'],
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_interaction_test_multisite'],
			$GLOBALS['ran_booster_interaction_test_actions'],
			$GLOBALS['ran_booster_interaction_test_meta']
		);
		$_GET = array();

		parent::tearDown();
	}

	public function test_projection_blocks_editor_opening_when_file_mods_are_disabled(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$presenter = $this->presenter( $this->saved_credentials(), array() );
		$base      = $presenter->build( 'fixture' );
		foreach (
			array(
				array(
					'id'   => '',
					'open' => true,
				),
				array(
					'id'   => 'saved_cred',
					'open' => false,
				),
				array(
					'id'    => '',
					'open'  => true,
					'draft' => true,
					'label' => 'Unsaved draft',
				),
			) as $request
		) {
			$projection = $presenter->profile_list()->project(
				$base + array(
					'provider_view'           => 'credentials',
					'provider_list_state'     => $this->list_state(),
					'replace_credential'      => $request['id'],
					'credential_form_request' => $request,
				)
			);

			self::assertTrue( $projection['file_mods_disabled'] );
			self::assertFalse( $projection['credential_form']['open'] );
			self::assertFalse( $projection['credential_form']['draft'] );
		}
	}

	public function test_provider_overview_disables_empty_add_controls_and_keeps_read_only_and_public_lookup(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$empty_html  = $this->render_provider( 'overview', array(), array() );
		$empty_xpath = $this->xpath( $empty_html );

		self::assertSame( 1, substr_count( $empty_html, self::PROVIDER_REASON ) );
		self::assertSame( 1.0, $empty_xpath->evaluate( 'count(//*[@id="ran-booster-provider-file-mods-notice"])' ) );
		self::assertSame( 1.0, $empty_xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-provider-file-mods-notice" and normalize-space(.)="Add credential"])' ) );
		self::assertStringNotContainsString( 'ran-booster-open-credential-modal', $empty_html );
		self::assertStringNotContainsString( 'ran-booster-credential-editor', $empty_html );
		self::assertStringNotContainsString( 'save-access-profile', $empty_html );
		self::assertStringNotContainsString( 'save-webhook-profile', $empty_html );
		self::assertSame( 1.0, $empty_xpath->evaluate( 'count(//form[input[@name="ran_booster[action]" and @value="save-public-lookup-profile"]]//button[@type="submit" and not(@disabled)])' ) );

		$empty_push_html  = $this->render_provider( 'overview', array(), array(), task: 'push-to-deploy' );
		$empty_push_xpath = $this->xpath( $empty_push_html );
		self::assertSame( 1.0, $empty_push_xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-provider-file-mods-notice" and normalize-space(.)="Add webhook secret"])' ) );
		self::assertStringNotContainsString( 'ran-booster-open-credential-modal', $empty_push_html );

		$populated_html  = $this->render_provider( 'overview', $this->saved_credentials(), $this->saved_webhooks() );
		$populated_xpath = $this->xpath( $populated_html );

		self::assertSame( 1, substr_count( $populated_html, self::PROVIDER_REASON ) );
		self::assertSame( 1.0, $populated_xpath->evaluate( 'count(//a[normalize-space(.)="Manage credentials"])' ) );
		self::assertSame( 1.0, $populated_xpath->evaluate( 'count(//form[input[@name="ran_booster[action]" and @value="save-public-lookup-profile"]]//button[@type="submit" and not(@disabled)])' ) );
		self::assertStringNotContainsString( 'ran-booster-open-credential-modal', $populated_html );

		$populated_push_html  = $this->render_provider( 'overview', $this->saved_credentials(), $this->saved_webhooks(), task: 'push-to-deploy' );
		$populated_push_xpath = $this->xpath( $populated_push_html );
		self::assertSame( 1.0, $populated_push_xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-webhook-secrets-heading"]//a[normalize-space(.)="Manage webhook secrets"])' ) );
		self::assertSame( 1.0, $populated_push_xpath->evaluate( 'count(//ul[contains(@class,"ran-booster-push-readiness__list")]//a[normalize-space(.)="Manage webhook secrets"])' ) );
		self::assertStringNotContainsString( 'ran-booster-open-credential-modal', $populated_push_html );
	}

	public function test_credentials_view_disables_mutations_while_keeping_validate_and_constant_labels(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$html  = $this->render_provider(
			'credentials',
			$this->saved_credentials(),
			array(),
			array(
				'id'   => 'saved_cred',
				'open' => true,
			)
		);
		$xpath = $this->xpath( $html );

		self::assertSame( 1, substr_count( $html, self::PROVIDER_REASON ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-provider-file-mods-notice"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-provider-file-mods-notice" and normalize-space(.)="Add credential"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-provider-file-mods-notice" and normalize-space(.)="Edit"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-provider-file-mods-notice" and normalize-space(.)="Delete"])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//form[input[@name="ran_booster[action]" and @value="validate-access-profile"]]//button[@type="submit" and not(@disabled)])' ) );
		self::assertSame( 1, substr_count( $html, 'Managed by deployment configuration' ) );
		self::assertStringNotContainsString( 'ran-booster-open-credential-modal', $html );
		self::assertStringNotContainsString( 'ran-booster-open-delete-credential-modal', $html );
		self::assertStringNotContainsString( 'ran-booster-credential-editor', $html );
		self::assertStringNotContainsString( 'save-access-profile', $html );
		self::assertStringNotContainsString( 'delete-access-profile', $html );
		self::assertStringNotContainsString( 'swap-access-profile', $html );
		self::assertStringNotContainsString( 'ran-booster-open-swap-credential-modal', $html );
		self::assertStringNotContainsString( 'Replace token', $html );
		self::assertStringContainsString( 'ran-booster-credential-search', $html );
	}

	public function test_credentials_view_renders_replace_token_on_expired_rows_and_swap_consumers_only_when_eligible_and_authorized(): void {
		$credentials = array(
			array(
				'id'            => 'expired_cred',
				'label'         => 'Expired PAT',
				'kind'          => 'api-key',
				'configuration' => array( 'tenant' => 'acme' ),
				'source'        => 'file',
				'immutable'     => false,
				'configured'    => true,
			),
			array(
				'id'            => 'healthy_cred',
				'label'         => 'Healthy PAT',
				'kind'          => 'api-key',
				'configuration' => array( 'tenant' => 'acme' ),
				'source'        => 'file',
				'immutable'     => false,
				'configured'    => true,
			),
		);

		$html  = $this->render_provider(
			'credentials',
			$credentials,
			array(),
			adjust: static function ( array $data ): array {
				foreach ( $data['credential_profiles'] as &$profile ) {
					if ( 'expired_cred' === $profile['id'] ) {
						$profile['expiry_status']         = array(
							'stage'       => 'expired',
							'badge_tone'  => 'error',
							'badge_label' => 'Expired 2026-01-01',
						);
						$profile['usage']                 = array(
							'available' => true,
							'total'     => 2,
							'packages'  => array(
								array(
									'type'         => 'plugin',
									'identifier'   => 'acme/plugin.php',
									'display_name' => 'Acme Plugin',
									'installed'    => true,
									'edit_url'     => null,
								),
							),
						);
						$profile['public_lookup_default'] = true;
					} else {
						$profile['expiry_status']         = array(
							'stage'       => 'future',
							'badge_tone'  => 'neutral',
							'badge_label' => 'Expires 2027-12-01',
						);
						$profile['usage']                 = array(
							'available' => true,
							'total'     => 0,
							'packages'  => array(),
						);
						$profile['public_lookup_default'] = false;
					}
				}
				unset( $profile );

				return $data;
			}
		);
		$xpath = $this->xpath( $html );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//a[@data-require-secret="1" and @data-id="expired_cred" and normalize-space(.)="Replace token"])' ) );
		self::assertStringContainsString( 'replace_credential=expired_cred', (string) $xpath->evaluate( 'string(//a[@data-require-secret="1"]/@href)' ) );
		self::assertStringContainsString( 'require_secret=1', (string) $xpath->evaluate( 'string(//a[@data-require-secret="1"]/@href)' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//a[@data-require-secret="1" and @data-id="healthy_cred"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//a[contains(@class,"ran-booster-open-swap-credential-modal") and @data-id="expired_cred" and normalize-space(.)="Swap consumers"])' ) );
		self::assertStringContainsString( 'ran_booster_confirm=swap-credential', (string) $xpath->evaluate( 'string(//a[contains(@class,"ran-booster-open-swap-credential-modal")]/@href)' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//a[contains(@class,"ran-booster-open-swap-credential-modal") and @data-id="healthy_cred"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-swap-access-modal"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[@data-swap-credential-packages][@aria-labelledby="ran-booster-swap-credential-packages-title"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//select[@id="ran-booster-swap-access-replacement"]/option[@value=":default"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-swap-access-profile-error"][@hidden][@tabindex="-1"][not(@role)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-delete-access-transfer-public-lookup"])' ) );

		// Standalone Swap consumers is omitted when only 1 configured credential exists even when in use.
		$sole_html  = $this->render_provider(
			'credentials',
			array( $credentials[0] ),
			array(),
			adjust: static function ( array $data ): array {
				$data['credential_profiles'][0]['usage'] = array(
					'available' => true,
					'total'     => 2,
					'packages'  => array(),
				);

				return $data;
			}
		);
		$sole_xpath = $this->xpath( $sole_html );
		self::assertSame( 0.0, $sole_xpath->evaluate( 'count(//a[contains(@class,"ran-booster-open-swap-credential-modal")])' ) );
		self::assertSame( 0.0, $sole_xpath->evaluate( 'count(//table//a[normalize-space(.)="Swap consumers"])' ) );

		// Without CredentialAuthority (activate_plugins=false), Replace token, Swap consumers, and credential modals are omitted.
		$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
		try {
			$unauthorized_html = $this->render_provider(
				'credentials',
				$credentials,
				array(),
				adjust: static function ( array $data ): array {
					$data['credential_profiles'][0]['expiry_status'] = array(
						'stage'       => 'expired',
						'badge_tone'  => 'error',
						'badge_label' => 'Expired 2026-01-01',
					);
					$data['credential_profiles'][0]['usage']         = array(
						'available' => true,
						'total'     => 2,
						'packages'  => array(),
					);

					return $data;
				}
			);
			self::assertStringNotContainsString( 'Replace token', $unauthorized_html );
			self::assertStringNotContainsString( 'Swap consumers', $unauthorized_html );
			self::assertStringNotContainsString( 'id="ran-booster-swap-access-modal"', $unauthorized_html );
			self::assertStringNotContainsString( 'id="ran-booster-credential-editor"', $unauthorized_html );
			self::assertStringNotContainsString( 'id="ran-booster-delete-access-modal"', $unauthorized_html );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
		}
	}

	public function test_signing_secrets_view_disables_mutations_while_keeping_read_only_list_and_constant_labels(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$html  = $this->render_provider( 'signing-secrets', array(), $this->saved_webhooks() );
		$xpath = $this->xpath( $html );

		self::assertSame( 1, substr_count( $html, self::PROVIDER_REASON ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-provider-file-mods-notice"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-provider-file-mods-notice" and normalize-space(.)="Add webhook secret"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-provider-file-mods-notice" and normalize-space(.)="Edit"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-provider-file-mods-notice" and normalize-space(.)="Delete"])' ) );
		self::assertSame( 1, substr_count( $html, 'Managed by deployment configuration' ) );
		self::assertStringNotContainsString( 'ran-booster-open-credential-modal', $html );
		self::assertStringNotContainsString( 'save-webhook-profile', $html );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//form[input[@name="ran_booster[action]" and @value="delete-webhook-profile"]])' ) );
		self::assertStringNotContainsString( 'value="delete-webhook-profile"', $html );
		self::assertStringNotContainsString( 'data-confirm=', $html );
		self::assertStringNotContainsString( 'data-credential-modal="webhook"', $html );
		self::assertStringContainsString( 'ran-booster-secret-search', $html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_file_mods_notice_attributes_disallow_file_mods_constant_on_credentials_and_repository_detail(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress DISALLOW_FILE_MODS constant.
		define( 'DISALLOW_FILE_MODS', true );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$expected_cause = 'Cause: the DISALLOW_FILE_MODS constant is enabled in wp-config.php.';

		foreach ( array( 'overview', 'credentials', 'signing-secrets' ) as $view ) {
			$html  = $this->render_provider( $view, $this->saved_credentials(), $this->saved_webhooks() );
			$xpath = $this->xpath( $html );
			$text  = trim( (string) $xpath->evaluate( 'string(//*[@id="ran-booster-provider-file-mods-notice"])' ) );

			self::assertStringContainsString( self::PROVIDER_REASON, $text, $view );
			self::assertStringContainsString( $expected_cause, $text, $view );
		}

		$repo_html = $this->render_provider(
			'overview',
			array(),
			array(),
			array(),
			array( 'owner', 'repository' ),
			array(
				array(
					'provider_code'         => 'fixture',
					'repository'            => 'owner/repo',
					'repository_id'         => '101',
					'local_secret_coverage' => 'none',
					'reason_codes'          => array(),
				),
			),
			array(
				'repositories' => array(
					array(
						'target'        => 'owner/repo',
						'repository_id' => '101',
						'source'        => 'branch',
					),
				),
			),
			static function ( array $data ): array {
				$data['requested_repository_id'] = '101';

				return $data;
			}
		);
		self::assertStringContainsString( self::PROVIDER_REASON . ' ' . $expected_cause, $repo_html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_file_mods_notice_attributes_filter_sources_without_leaking_paths_and_redacts_unprivileged(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$root       = sys_get_temp_dir() . '/booster-provider-file-mod-' . bin2hex( random_bytes( 8 ) );
		$plugin_dir = $root . '/private-server-path/plugins';
		$mu_dir     = $root . '/private-server-path/mu-plugins';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable plugin fixture directory.
		mkdir( $plugin_dir . '/site-lockdown', 0700, true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable mu-plugin fixture directory.
		mkdir( $mu_dir, 0700, true );
		$plugin_file = $plugin_dir . '/site-lockdown/site-lockdown.php';
		$mu_file     = $mu_dir . '/host-lockdown.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write disposable callback fixtures.
		file_put_contents( $plugin_file, "<?php\nreturn static fn (): bool => false;\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write disposable callback fixtures.
		file_put_contents( $mu_file, "<?php\nreturn static fn (): bool => false;\n" );

		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress plugin directory constant.
			define( 'WP_PLUGIN_DIR', $plugin_dir );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress mu-plugin directory constant.
			define( 'WPMU_PLUGIN_DIR', $mu_dir );
			$plugin_closure = require $plugin_file;
			$mu_closure     = require $mu_file;
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

			// 1. Plugin filter attribution on credentials view and repository detail manual setup; zero server paths leaked.
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Populate isolated hook table for attribution verification.
			$GLOBALS['wp_filter'] = array(
				'file_mod_allowed' => (object) array(
					'callbacks' => array(
						10 => array(
							'site_lockdown' => array( 'function' => $plugin_closure ),
						),
					),
				),
			);
			$plugin_html          = $this->render_provider( 'credentials', $this->saved_credentials(), array() );
			self::assertStringContainsString(
				self::PROVIDER_REASON . ' Cause: a file_mod_allowed filter (registered by plugin site-lockdown).',
				$plugin_html
			);
			foreach ( array( $root, $plugin_dir, $mu_dir, 'private-server-path', '/Users/', '/var/', '/srv/', '/home/' ) as $forbidden ) {
				self::assertStringNotContainsString( $forbidden, $plugin_html );
			}

			// 2. Must-use plugin filter attribution uses basename only.
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replace isolated hook table with mu-plugin callback.
			$GLOBALS['wp_filter'] = array(
				'file_mod_allowed' => (object) array(
					'callbacks' => array(
						10 => array(
							'host_lockdown' => array( 'function' => $mu_closure ),
						),
					),
				),
			);
			$mu_html              = $this->render_provider( 'credentials', $this->saved_credentials(), array() );
			self::assertStringContainsString(
				self::PROVIDER_REASON . ' Cause: a file_mod_allowed filter (registered by must-use plugin host-lockdown.php).',
				$mu_html
			);
			foreach ( array( $root, $plugin_dir, $mu_dir, 'private-server-path' ) as $forbidden ) {
				self::assertStringNotContainsString( $forbidden, $mu_html );
			}

			// 3. Unprivileged projection redacts plugin/mu-plugin attribution to generic wording.
			$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
			try {
				$presenter  = $this->presenter( $this->saved_credentials(), array() );
				$projection = $presenter->profile_list()->project(
					$presenter->build( 'fixture' ) + array(
						'provider_view'       => 'credentials',
						'provider_list_state' => $this->list_state(),
					)
				);
				self::assertSame(
					'Cause: a file_mod_allowed filter callback is disabling file modifications.',
					$projection['file_mods_disabled_cause']
				);
				self::assertStringNotContainsString( 'host-lockdown.php', (string) $projection['file_mods_disabled_cause'] );
			} finally {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			}

			// 4. Mixed unattributable + plugin callback falls back cleanly without blaming the co-registered plugin.
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replace isolated hook table with mixed callbacks.
			$GLOBALS['wp_filter'] = array(
				'file_mod_allowed' => (object) array(
					'callbacks' => array(
						10 => array(
							'internal'      => array( 'function' => 'strlen' ),
							'site_lockdown' => array( 'function' => $plugin_closure ),
						),
					),
				),
			);
			$mixed_html           = $this->render_provider( 'credentials', $this->saved_credentials(), array() );
			self::assertStringContainsString(
				self::PROVIDER_REASON . ' Cause: a file_mod_allowed filter callback is disabling file modifications.',
				$mixed_html
			);
			self::assertStringNotContainsString( 'site-lockdown', $mixed_html );
		} finally {
			unset( $GLOBALS['wp_filter'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up disposable fixture file.
			unlink( $plugin_file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up disposable fixture file.
			unlink( $mu_file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up disposable fixture directory.
			rmdir( dirname( $plugin_file ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up disposable fixture directory.
			rmdir( $plugin_dir );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up disposable fixture directory.
			rmdir( $mu_dir );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up disposable fixture parent directory.
			rmdir( dirname( $plugin_dir ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up disposable fixture root.
			rmdir( $root );
		}
	}

	public function test_used_by_counts_every_covered_branch_repository_and_links_only_one_live_row(): void {
		// No save result is involved: a later visit renders the same disclosure.
		foreach ( array( 1, 2 ) as $visit ) {
			$xpath = $this->xpath( $this->render_push_fixture() );
			$owner = $this->disclosure( $xpath, 'owner_hook' );
			$beta  = $this->disclosure( $xpath, 'beta_hook' );

			self::assertSame( '6 repositories', $owner['summary'], 'visit ' . $visit );
			self::assertSame(
				array(
					'acme/<img src=x onerror=alert(1)>' => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories&repository=101#ran-booster-repository-webhook-heading',
					'acme/beta'                         => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories&repository=102#ran-booster-repository-webhook-heading',
					'acme/moved'                        => null,
					'acme/no-id'                        => null,
					'acme/old'                          => null,
					'acme/partial'                      => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories&repository=505#ran-booster-repository-incomplete-inventory-heading',
				),
				$owner['items']
			);
			self::assertSame( '', $beta['summary'], 'Single covered repository renders inline with no disclosure.' );
			self::assertSame( array( 'acme/beta' ), array_keys( $beta['items'] ) );
		}
	}

	public function test_a_changed_secret_lists_its_repositories_even_when_renamed_out_of_the_filtered_list(): void {
		$interaction = $this->verified_rotation_interaction( 'fixture', 'owner_hook', array( 's' => 'Old label' ) );
		$html        = $this->render_push_fixture(
			static function ( array $data ): array {
				$data['provider_list_state']['search'] = 'Old label';

				return $data;
			},
			$interaction
		);
		$xpath       = $this->xpath( $html );

		self::assertSame( array(), $this->disclosure( $xpath, 'owner_hook' )['items'], 'The renamed row is filtered out of the table.' );
		$notice = $this->rotation_notice( $xpath );
		self::assertNotNull( $notice );
		self::assertCount( 2, $notice['sections'] );
		self::assertSame( 'Update the webhook secret on Fixture for these repositories. Pushes signed with the old value are rejected until their webhooks are updated.', $notice['sections'][0]['message'] );
		self::assertSame( array( 'acme/<img src=x onerror=alert(1)>', 'acme/moved', 'acme/no-id', 'acme/old', 'acme/partial' ), array_keys( $notice['sections'][0]['items'] ) );
		self::assertNull( $notice['sections'][0]['items']['acme/no-id'] );
		self::assertSame( 'Update the webhook secret on Fixture for this repository if its webhook uses this secret. Pushes signed with the old value are rejected until it is updated.', $notice['sections'][1]['message'] );
		self::assertSame( array( 'acme/beta' ), array_keys( $notice['sections'][1]['items'] ) );
		self::assertStringNotContainsString( '<img src=x', $html );
		self::assertStringNotContainsString( '<script>alert("label")', $html );

		// Singular manual copy and real multi-page pagination (>20 rows) moving beta_hook off the rendered page.
		$paged_interaction = $this->verified_rotation_interaction(
			'fixture',
			'beta_hook',
			array(
				'paged'   => '2',
				'orderby' => 'name',
				'order'   => 'asc',
			)
		);
		$extra_webhooks    = array();
		for ( $i = 1; $i <= 20; $i++ ) {
			$extra_webhooks[] = array(
				'id'         => 'extra_' . $i,
				'label'      => sprintf( 'Zeta secret %02d', $i ),
				'scope'      => 'repository',
				'target'     => 'other/repo-' . $i,
				'source'     => 'file',
				'immutable'  => false,
				'configured' => true,
			);
		}
		$paged_html  = $this->render_push_fixture(
			static function ( array $data ): array {
				$data['provider_list_state']['paged']   = 2;
				$data['provider_list_state']['orderby'] = 'name';
				$data['provider_list_state']['order']   = 'asc';

				return $data;
			},
			$paged_interaction,
			$extra_webhooks
		);
		$paged_xpath = $this->xpath( $paged_html );

		self::assertSame( array(), $this->disclosure( $paged_xpath, 'beta_hook' )['items'], 'Page 2 omits beta_hook, which sits on page 1.' );
		$paged_notice = $this->rotation_notice( $paged_xpath );
		self::assertNotNull( $paged_notice );
		self::assertCount( 1, $paged_notice['sections'] );
		self::assertSame( 'Update the webhook secret on Fixture for this repository if its webhook uses this secret. Pushes signed with the old value are rejected until it is updated.', $paged_notice['sections'][0]['message'] );
		self::assertSame(
			array( 'acme/beta' => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories&repository=102#ran-booster-repository-webhook-heading' ),
			$paged_notice['sections'][0]['items']
		);
	}

	public function test_a_managed_provider_asks_to_set_up_and_targets_the_automation_heading(): void {
		$enable_managed = static function ( array $data ): array {
			self::assertFalse( $data['provider']['capabilities']['webhook_lifecycle'], 'The fixture provider has no managed webhooks.' );
			$data['provider']['capabilities']['webhook_lifecycle'] = true;

			return $data;
		};

		$single_xpath  = $this->xpath( $this->render_push_fixture( $enable_managed, $this->verified_rotation_interaction( 'fixture', 'beta_hook' ) ) );
		$single_notice = $this->rotation_notice( $single_xpath );
		$expected_beta = array( 'acme/beta' => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories&repository=102#ran-booster-repository-webhook-automation-heading' );

		self::assertNotNull( $single_notice );
		self::assertCount( 1, $single_notice['sections'] );
		self::assertSame( 'Check Push-to-Deploy on this repository and run Set up if its webhook uses this secret. Pushes signed with the old value are rejected until it is updated.', $single_notice['sections'][0]['message'] );
		self::assertStringNotContainsString( 'Repair', $single_notice['sections'][0]['message'] );
		self::assertSame( $expected_beta, $single_notice['sections'][0]['items'] );
		self::assertSame( $expected_beta, $this->disclosure( $single_xpath, 'beta_hook' )['items'] );

		$multi_xpath  = $this->xpath( $this->render_push_fixture( $enable_managed, $this->verified_rotation_interaction( 'fixture', 'owner_hook' ) ) );
		$multi_notice = $this->rotation_notice( $multi_xpath );

		self::assertNotNull( $multi_notice );
		self::assertCount( 2, $multi_notice['sections'] );
		self::assertSame( 'Open Push-to-Deploy on these repositories and run Set up. Pushes signed with the old value are rejected until their webhooks are updated.', $multi_notice['sections'][0]['message'] );
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories&repository=101#ran-booster-repository-webhook-automation-heading',
			$multi_notice['sections'][0]['items']['acme/<img src=x onerror=alert(1)>'] ?? null
		);
		self::assertSame(
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories&repository=505#ran-booster-repository-incomplete-inventory-heading',
			$multi_notice['sections'][0]['items']['acme/partial'] ?? null
		);
		self::assertSame( 'Check Push-to-Deploy on this repository and run Set up if its webhook uses this secret. Pushes signed with the old value are rejected until it is updated.', $multi_notice['sections'][1]['message'] );
		self::assertSame( $expected_beta, $multi_notice['sections'][1]['items'] );
	}

	public function test_rotation_notice_splits_repositories_by_verifying_secret_for_owner_and_repository_changes(): void {
		$webhook    = static fn ( string $id, string $label, string $scope, string $target, ?string $authority = null ): array => array(
			'id'         => $id,
			'label'      => $label,
			'scope'      => $scope,
			'target'     => $target,
			'source'     => 'file',
			'immutable'  => false,
			'configured' => true,
		) + ( null === $authority ? array() : array( 'authority_id' => $authority ) );
		$repository = static fn ( string $name, string $id, ?string $verified_secret_id = null ): array => array(
			'provider_code'           => 'fixture',
			'repository'              => $name,
			'repository_id'           => $id,
			'local_secret_coverage'   => 'shared',
			'last_verified_at'        => null === $verified_secret_id ? null : '2026-12-05T10:00:00Z',
			'last_verified_secret_id' => $verified_secret_id,
		);
		$row        = static fn ( string $target, string $id ): array => array(
			'target'        => $target,
			'repository_id' => $id,
			'source'        => 'branch',
		);

		$webhooks     = array(
			$webhook( 'owner_hook', 'Acme owner secret', 'owner', 'acme' ),
			$webhook( 'this_hook', 'Verified-this secret', 'repository', 'acme/verified-this', '202' ),
			$webhook( 'other_hook', 'Verified-other secret', 'repository', 'acme/verified-other', '203' ),
			$webhook( 'unknown_hook', 'Unknown secret', 'repository', 'acme/unknown', '204' ),
			$webhook( 'stale_hook', 'Stale secret', 'repository', 'acme/stale-secret', '205' ),
			$webhook( 'solo_hook', 'Solo repo secret', 'repository', 'solo/only', '301' ),
		);
		$repositories = array(
			$repository( 'acme/only-owner', '201', null ),
			$repository( 'acme/verified-this', '202', 'owner_hook' ),
			$repository( 'acme/verified-other', '203', 'other_hook' ),
			$repository( 'acme/unknown', '204', null ),
			// Two covering secrets, last verified with a deleted / non-covering secret ID -> must stay hedged, never omitted.
			$repository( 'acme/stale-secret', '205', 'deleted_hook' ),
			$repository( 'solo/only', '301', null ),
		);
		$table_rows   = array(
			'repositories' => array(
				$row( 'acme/only-owner', '201' ),
				$row( 'acme/verified-this', '202' ),
				$row( 'acme/verified-other', '203' ),
				$row( 'acme/unknown', '204' ),
				$row( 'acme/stale-secret', '205' ),
				$row( 'solo/only', '301' ),
			),
		);

		foreach ( array( false, true ) as $managed ) {
			$heading = $managed ? 'ran-booster-repository-webhook-automation-heading' : 'ran-booster-repository-webhook-heading';
			$card    = static fn ( string $id ): string => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories&repository=' . $id . '#' . $heading;
			$adjust  = static function ( array $data ) use ( $managed ): array {
				$data['provider']['capabilities']['webhook_lifecycle'] = $managed;

				return $data;
			};

			// 1. Owner-secret change: only-owner + verified-this -> definite; verified-other -> omitted; unknown + stale-secret -> hedged.
			$owner_html   = $this->render_provider( 'signing-secrets', array(), $webhooks, array(), array( 'owner', 'repository' ), $repositories, $table_rows, $adjust, $this->verified_rotation_interaction( 'fixture', 'owner_hook' ) );
			$owner_notice = $this->rotation_notice( $this->xpath( $owner_html ) );
			self::assertNotNull( $owner_notice );
			self::assertCount( 2, $owner_notice['sections'] );
			self::assertSame(
				$managed
					? 'Open Push-to-Deploy on these repositories and run Set up. Pushes signed with the old value are rejected until their webhooks are updated.'
					: 'Update the webhook secret on Fixture for these repositories. Pushes signed with the old value are rejected until their webhooks are updated.',
				$owner_notice['sections'][0]['message']
			);
			self::assertSame(
				array(
					'acme/only-owner'    => $card( '201' ),
					'acme/verified-this' => $card( '202' ),
				),
				$owner_notice['sections'][0]['items']
			);
			self::assertSame(
				$managed
					? 'Check Push-to-Deploy on these repositories and run Set up if their webhooks use this secret. Pushes signed with the old value are rejected until they are updated.'
					: 'Update the webhook secret on Fixture for these repositories if their webhooks use this secret. Pushes signed with the old value are rejected until they are updated.',
				$owner_notice['sections'][1]['message']
			);
			self::assertSame(
				array(
					'acme/unknown'      => $card( '204' ),
					'acme/stale-secret' => $card( '205' ),
				),
				$owner_notice['sections'][1]['items']
			);
			self::assertArrayNotHasKey( 'acme/verified-other', $owner_notice['items'] );
			self::assertStringNotContainsString( 'GitHub', $owner_notice['sections'][0]['message'] . $owner_notice['sections'][1]['message'] );
			self::assertStringNotContainsString( 'Repair', $owner_notice['sections'][0]['message'] . $owner_notice['sections'][1]['message'] );

			// 2. Repository-secret change on solo/only (only covering secret, never verified) -> definite singular.
			$solo_notice = $this->rotation_notice(
				$this->xpath(
					$this->render_provider( 'signing-secrets', array(), $webhooks, array(), array( 'owner', 'repository' ), $repositories, $table_rows, $adjust, $this->verified_rotation_interaction( 'fixture', 'solo_hook' ) )
				)
			);
			self::assertNotNull( $solo_notice );
			self::assertCount( 1, $solo_notice['sections'] );
			self::assertSame(
				$managed
					? 'Open Push-to-Deploy on this repository and run Set up. Pushes signed with the old value are rejected until its webhook is updated.'
					: 'Update the webhook secret on Fixture for this repository. Pushes signed with the old value are rejected until its webhook is updated.',
				$solo_notice['sections'][0]['message']
			);
			self::assertSame( array( 'solo/only' => $card( '301' ) ), $solo_notice['sections'][0]['items'] );

			// 3. Repository-secret change on acme/verified-other (also covered by owner_hook, verified by other_hook) -> definite singular.
			$repo_this_notice = $this->rotation_notice(
				$this->xpath(
					$this->render_provider( 'signing-secrets', array(), $webhooks, array(), array( 'owner', 'repository' ), $repositories, $table_rows, $adjust, $this->verified_rotation_interaction( 'fixture', 'other_hook' ) )
				)
			);
			self::assertNotNull( $repo_this_notice );
			self::assertCount( 1, $repo_this_notice['sections'] );
			self::assertSame(
				$managed
					? 'Open Push-to-Deploy on this repository and run Set up. Pushes signed with the old value are rejected until its webhook is updated.'
					: 'Update the webhook secret on Fixture for this repository. Pushes signed with the old value are rejected until its webhook is updated.',
				$repo_this_notice['sections'][0]['message']
			);
			self::assertSame( array( 'acme/verified-other' => $card( '203' ) ), $repo_this_notice['sections'][0]['items'] );

			// 4. Repository-secret change on acme/verified-this (verified by owner_hook, NOT this_hook) -> omitted, so no notice renders.
			$repo_other_notice = $this->rotation_notice(
				$this->xpath(
					$this->render_provider( 'signing-secrets', array(), $webhooks, array(), array( 'owner', 'repository' ), $repositories, $table_rows, $adjust, $this->verified_rotation_interaction( 'fixture', 'this_hook' ) )
				)
			);
			self::assertNull( $repo_other_notice );

			// 5. Repository-secret change on acme/unknown (also covered by owner_hook, no delivery recorded) -> hedged singular.
			$repo_unknown_notice = $this->rotation_notice(
				$this->xpath(
					$this->render_provider( 'signing-secrets', array(), $webhooks, array(), array( 'owner', 'repository' ), $repositories, $table_rows, $adjust, $this->verified_rotation_interaction( 'fixture', 'unknown_hook' ) )
				)
			);
			self::assertNotNull( $repo_unknown_notice );
			self::assertCount( 1, $repo_unknown_notice['sections'] );
			self::assertSame(
				$managed
					? 'Check Push-to-Deploy on this repository and run Set up if its webhook uses this secret. Pushes signed with the old value are rejected until it is updated.'
					: 'Update the webhook secret on Fixture for this repository if its webhook uses this secret. Pushes signed with the old value are rejected until it is updated.',
				$repo_unknown_notice['sections'][0]['message']
			);
			self::assertSame( array( 'acme/unknown' => $card( '204' ) ), $repo_unknown_notice['sections'][0]['items'] );

			// 6. Repository-secret change on acme/stale-secret (covered by owner_hook + stale_hook, last verified with deleted_hook) -> hedged singular, never omitted.
			$repo_stale_notice = $this->rotation_notice(
				$this->xpath(
					$this->render_provider( 'signing-secrets', array(), $webhooks, array(), array( 'owner', 'repository' ), $repositories, $table_rows, $adjust, $this->verified_rotation_interaction( 'fixture', 'stale_hook' ) )
				)
			);
			self::assertNotNull( $repo_stale_notice );
			self::assertCount( 1, $repo_stale_notice['sections'] );
			self::assertSame(
				$managed
					? 'Check Push-to-Deploy on this repository and run Set up if its webhook uses this secret. Pushes signed with the old value are rejected until it is updated.'
					: 'Update the webhook secret on Fixture for this repository if its webhook uses this secret. Pushes signed with the old value are rejected until it is updated.',
				$repo_stale_notice['sections'][0]['message']
			);
			self::assertSame( array( 'acme/stale-secret' => $card( '205' ) ), $repo_stale_notice['sections'][0]['items'] );
		}
	}

	public function test_a_forged_stale_unknown_or_unused_rotation_marker_shows_no_notice(): void {
		$cases = array(
			'unsigned raw get'                          => function (): CoreAdminInteractionFacade {
				$_GET   = array(
					'view' => 'signing-secrets',
					ProviderProfileAdminController::ROTATED_SECRET => 'owner_hook',
				);
				$facade = $this->interaction_facade();
				$facade->prepare_pending_feedback();

				return $facade;
			},
			'valid rotation nonce without signed interaction' => function (): CoreAdminInteractionFacade {
				$_GET   = array( 'view' => 'signing-secrets' ) + ProviderProfileAdminController::rotation_args( 'fixture', 'owner_hook' );
				$facade = $this->interaction_facade();
				$facade->prepare_pending_feedback();

				return $facade;
			},
			'forged rotation nonce'                     => fn (): CoreAdminInteractionFacade => $this->interaction_after_outcome(
				'save-webhook-profile',
				'fixture',
				ProviderProfileAdminController::rotation_args( 'fixture', 'owner_hook' ),
				static function (): void {
					$_GET[ ProviderProfileAdminController::ROTATED_SECRET_NONCE ] = 'forged';
				}
			),
			'forged interaction nonce'                  => fn (): CoreAdminInteractionFacade => $this->interaction_after_outcome(
				'save-webhook-profile',
				'fixture',
				ProviderProfileAdminController::rotation_args( 'fixture', 'owner_hook' ),
				static function (): void {
					$_GET['_ran_booster_interaction_nonce'] = 'forged';
				}
			),
			'delete action with rotation args'          => fn (): CoreAdminInteractionFacade => $this->interaction_after_outcome(
				'delete-webhook-profile',
				'fixture',
				ProviderProfileAdminController::rotation_args( 'fixture', 'owner_hook' )
			),
			'valid delete with appended rotation nonce' => fn (): CoreAdminInteractionFacade => $this->interaction_after_outcome(
				'delete-webhook-profile',
				'fixture',
				array(),
				static function (): void {
					$_GET += ProviderProfileAdminController::rotation_args( 'fixture', 'owner_hook' );
				}
			),
			'failed save with rotation args'            => fn (): CoreAdminInteractionFacade => $this->interaction_after_outcome(
				'save-webhook-profile',
				'fixture',
				ProviderProfileAdminController::rotation_args( 'fixture', 'owner_hook' ),
				null,
				true
			),
			'other provider'                            => fn (): CoreAdminInteractionFacade => $this->verified_rotation_interaction( 'other', 'owner_hook' ),
			'unknown secret'                            => fn (): CoreAdminInteractionFacade => $this->verified_rotation_interaction( 'fixture', 'missing_hook' ),
			'no repository'                             => fn (): CoreAdminInteractionFacade => $this->verified_rotation_interaction( 'fixture', 'unused_hook' ),
		);
		foreach ( $cases as $name => $build_facade ) {
			self::assertNull( $this->rotation_notice( $this->xpath( $this->render_push_fixture( null, $build_facade() ) ) ), $name );
		}

		self::assertNull(
			$this->rotation_notice(
				$this->xpath(
					$this->render_push_fixture(
						static function ( array $data ): array {
							$data['provider_view'] = 'credentials';

							return $data;
						},
						$this->verified_rotation_interaction( 'fixture', 'owner_hook' )
					)
				)
			),
			'A signing-secret rotation notice never renders on another provider view.'
		);
	}

	public function test_an_unavailable_repository_inventory_never_reads_as_no_repositories(): void {
		foreach ( array(
			'readiness missing'    => null,
			'database unavailable' => array( 'database_unavailable' ),
			'packages unavailable' => array( 'managed_packages_unavailable' ),
		) as $name => $reasons ) {
			$notice = $this->rotation_notice(
				$this->xpath(
					$this->render_push_fixture(
						static function ( array $data ) use ( $reasons ): array {
							if ( null === $reasons ) {
								unset( $data['webhook_assistance_readiness'] );
							} else {
								$data['webhook_assistance_readiness']['site']['reason_codes'] = $reasons;
							}

							return $data;
						},
						$this->verified_rotation_interaction( 'fixture', 'unused_hook' )
					)
				)
			);
			self::assertNotNull( $notice, $name );
			self::assertSame( 'Booster could not list the repositories that use this secret. Pushes signed with the old value are rejected until each repository is updated.', $notice['message'] );
			self::assertSame( array(), $notice['items'] );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_push_to_deploy_links_use_the_network_admin_on_multisite(): void {
		$GLOBALS['ran_booster_package_view_multisite']     = true;
		$GLOBALS['ran_booster_interaction_test_multisite'] = true;
		$xpath  = $this->xpath( $this->render_push_fixture( null, $this->verified_rotation_interaction( 'fixture', 'beta_hook' ) ) );
		$expect = array( 'acme/beta' => 'https://example.test/wp-admin/network/admin.php?page=ran-booster&tab=fixture&panel=repositories&repository=102#ran-booster-repository-webhook-heading' );

		self::assertSame( $expect, $this->disclosure( $xpath, 'beta_hook' )['items'] );
		self::assertSame( $expect, $this->rotation_notice( $xpath )['items'] ?? null );
	}

	public function test_reloading_the_unchanged_signed_url_without_js_does_not_repeat_the_rotation_notice(): void {
		foreach ( array( '', 'Acme & Co', 'Acme+Co', 'Acme #2' ) as $search ) {
			foreach ( array( false, true ) as $enhanced ) {
				$GLOBALS['ran_booster_interaction_test_actions'] = array();
				$GLOBALS['ran_booster_interaction_test_meta']    = array();
				$_GET        = array( 'view' => 'signing-secrets' ) + ( '' === $search ? array() : array( 's' => $search ) );
				$redirected  = '';
				$hx_redirect = '';
				$facade      = new CoreAdminInteractionFacade(
					static function ( string $name, string $value ) use ( &$hx_redirect ): void {
						if ( 'HX-Redirect' === $name ) {
							$hx_redirect = $value;
						}
					},
					static function ( int $status ): void {
						unset( $status );
					},
					static function ( string $url ) use ( &$redirected ): void {
						$redirected = $url;
					},
					static function (): never {
						throw new LogicException( 'terminated' );
					}
				);
				$request     = $facade->provider_profile_request( 'save-webhook-profile', 'fixture', ProviderProfileAdminController::rotation_args( 'fixture', 'beta_hook' ) );
				if ( $enhanced ) {
					$_SERVER['HTTP_HX_REQUEST']       = 'true';
					$_SERVER['HTTP_HX_TARGET']        = 'ran-booster-provider-profile-region';
					$_POST['ran_booster_interaction'] = array(
						'operation' => 'core:save-webhook-profile',
						'target'    => ProviderProfileAdminController::TARGET_KEY,
					);
				}
				try {
					$facade->respond_to_provider_profile_success( $request, 'Push-to-Deploy secret saved.' );
				} catch ( LogicException $exception ) {
					self::assertSame( 'terminated', $exception->getMessage() );
				}
				unset( $_SERVER['HTTP_HX_REQUEST'], $_SERVER['HTTP_HX_TARGET'], $_POST['ran_booster_interaction'] );
				$destination = $enhanced ? $hx_redirect : $redirected;
				self::assertNotSame( '', $destination );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Focused signed redirect fixture.
				parse_str( (string) parse_url( $destination, PHP_URL_QUERY ), $query );
				$_GET = $query;

				$adjust = '' === $search
					? null
					: static function ( array $data ) use ( $search ): array {
						$data['provider_list_state']['search'] = $search;

						return $data;
					};
				$label  = ( $enhanced ? 'HTMX' : 'Native' ) . ( '' === $search ? '' : ' (' . $search . ')' );

				$facade->prepare_pending_feedback();
				$first_xpath = $this->xpath( $this->render_push_fixture( $adjust, $facade ) );
				self::assertNotNull( $this->rotation_notice( $first_xpath ), $label . ' first load shows notice' );

				// Second request to the exact same unchanged URL falls back to neutral feedback and must not repeat the inline warning.
				$facade->prepare_pending_feedback();
				self::assertNull( $facade->verified_rotated_webhook( 'fixture' ) );
				$reload_xpath = $this->xpath( $this->render_push_fixture( $adjust, $facade ) );
				self::assertNull( $this->rotation_notice( $reload_xpath ), $label . ' reload hides notice' );
				if ( '' === $search ) {
					self::assertSame( array( 'acme/beta' ), array_keys( $this->disclosure( $reload_xpath, 'beta_hook' )['items'] ) );
				}
			}
		}
	}

	/**
	 * @param (\Closure(array<string, mixed>): array<string, mixed>)|null $adjust
	 * @param list<array<string, mixed>> $extra_webhooks
	 */
	private function render_push_fixture( ?\Closure $adjust = null, ?CoreAdminInteractionFacade $interaction = null, array $extra_webhooks = array() ): string {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$webhook    = static fn ( string $id, string $label, string $scope, string $target, ?string $authority = null ): array => array(
			'id'         => $id,
			'label'      => $label,
			'scope'      => $scope,
			'target'     => $target,
			'source'     => 'file',
			'immutable'  => false,
			'configured' => true,
		) + ( null === $authority ? array() : array( 'authority_id' => $authority ) );
		$repository = static fn ( string $name, ?string $id ): array => array(
			'provider_code'         => 'fixture',
			'repository'            => $name,
			'repository_id'         => $id,
			'local_secret_coverage' => 'shared',
		);
		$row        = static fn ( string $target, string $id, array $extra = array() ): array => array(
			'target'        => $target,
			'repository_id' => $id,
			'source'        => 'branch',
		) + $extra;

		return $this->render_provider(
			'signing-secrets',
			array(),
			array_merge(
				array(
					$webhook( 'owner_hook', '<script>alert("label")</script> Renamed', 'owner', 'acme' ),
					$webhook( 'beta_hook', 'Beta secret', 'repository', 'acme/beta', '102' ),
					$webhook( 'unused_hook', 'Unused secret', 'repository', 'other/none' ),
				),
				$extra_webhooks
			),
			array(),
			array( 'owner', 'repository' ),
			array(
				$repository( 'acme/<img src=x onerror=alert(1)>', '101' ),
				$repository( 'acme/beta', '102' ),
				// Its provider identity conflicts across two live rows, so no single card can be named.
				$repository( 'acme/moved', null ),
				$repository( 'acme/no-id', null ),
				$repository( 'acme/old', '303' ),
				$repository( 'acme/partial', '505' ),
				$repository( 'other/delta', '201' ),
			),
			array(
				'repositories' => array(
					$row( 'acme/<img src=x onerror=alert(1)>', '101' ),
					$row( 'acme/beta', '102' ),
					$row( 'acme/moved', '606' ),
					$row( 'acme/moved', '607' ),
					$row( 'acme/old', '303', array( 'historical' => true ) ),
					$row( 'acme/partial', '505', array( 'package_summaries_omitted' => 1 ) ),
					$row( 'other/delta', '201' ),
				),
			),
			$adjust,
			$interaction
		);
	}

	/** @param array<string, string> $list_query */
	private function verified_rotation_interaction( string $provider, string $secret_id, array $list_query = array() ): CoreAdminInteractionFacade {
		return $this->interaction_after_outcome(
			'save-webhook-profile',
			$provider,
			ProviderProfileAdminController::rotation_args( $provider, $secret_id ),
			null,
			false,
			$list_query
		);
	}

	/**
	 * @param array<string, string> $rotation
	 * @param (\Closure(): void)|null $mutate_get
	 * @param array<string, string> $list_query
	 */
	private function interaction_after_outcome(
		string $action,
		string $provider,
		array $rotation = array(),
		?\Closure $mutate_get = null,
		bool $failure = false,
		array $list_query = array()
	): CoreAdminInteractionFacade {
		$GLOBALS['ran_booster_interaction_test_actions'] = array();
		$GLOBALS['ran_booster_interaction_test_meta']    = array();
		$_GET       = array( 'view' => 'signing-secrets' ) + $list_query;
		$redirected = '';
		$facade     = $this->interaction_facade( $redirected );
		$request    = $facade->provider_profile_request( $action, $provider, $rotation );
		try {
			if ( $failure ) {
				$facade->respond_to_provider_profile_validation_failure( $request, 'Enter the Push-to-Deploy secret.' );
			} else {
				$facade->respond_to_provider_profile_success( $request, 'Push-to-Deploy secret saved.' );
			}
		} catch ( LogicException $exception ) {
			self::assertSame( 'terminated', $exception->getMessage() );
		}
		self::assertNotSame( '', $redirected );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Focused signed redirect fixture.
		parse_str( (string) parse_url( $redirected, PHP_URL_QUERY ), $query );
		$_GET = $query;
		if ( null !== $mutate_get ) {
			$mutate_get();
		}
		$facade->prepare_pending_feedback();

		return $facade;
	}

	private function interaction_facade( string &$redirected = '' ): CoreAdminInteractionFacade {
		return new CoreAdminInteractionFacade(
			static function ( string $name, string $value ): void {
				unset( $name, $value );
			},
			static function ( int $status ): void {
				unset( $status );
			},
			static function ( string $url ) use ( &$redirected ): void {
				$redirected = $url;
			},
			static function (): never {
				throw new LogicException( 'terminated' );
			}
		);
	}

	/** @return array{summary: string, items: array<string, ?string>} */
	private function disclosure( DOMXPath $xpath, string $secret_id ): array {
		$row_query = '//tr[.//*[@value="' . $secret_id . '"] or .//a[contains(@href,"' . $secret_id . '")]]';
		$details   = $xpath->query( $row_query . '//details[contains(@class,"ran-booster-webhook-secret-repositories")]' );
		self::assertNotFalse( $details );
		if ( 0 === $details->length ) {
			$inline = $xpath->query( $row_query . '/td[@data-label="Used by"]/*[contains(@class,"ran-booster-usage-list__locator")]' );
			self::assertNotFalse( $inline );
			if ( 0 === $inline->length ) {
				return array(
					'summary' => '',
					'items'   => array(),
				);
			}
			self::assertSame( 1, $inline->length );
			$node = $inline->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $node );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns tagName and textContent.
			$href = 'a' === strtolower( $node->tagName ) ? $node->getAttribute( 'href' ) : null;

			return array(
				'summary' => '',
				'items'   => array(
					// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns textContent.
					trim( (string) $node->textContent ) => $href,
				),
			);
		}
		self::assertSame( 1, $details->length );
		$detail = $details->item( 0 );
		self::assertInstanceOf( \DOMNode::class, $detail );
		$summary = $xpath->query( './summary', $detail );
		self::assertNotFalse( $summary );
		$summary_node = $summary->item( 0 );
		self::assertInstanceOf( \DOMNode::class, $summary_node );

		return array(
			'summary' => trim( (string) $summary_node->textContent ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns this property name.
			'items'   => $this->list_items( $xpath, $detail ),
		);
	}

	/** @return array{message: string, items: array<string, ?string>, sections: list<array{message: string, items: array<string, ?string>}>}|null */
	private function rotation_notice( DOMXPath $xpath ): ?array {
		$notices = $xpath->query( '//*[@data-ran-booster-webhook-rotation-notice]' );
		self::assertNotFalse( $notices );
		if ( 0 === $notices->length ) {
			return null;
		}
		self::assertSame( 1, $notices->length );
		$notice = $notices->item( 0 );
		self::assertInstanceOf( \DOMNode::class, $notice );
		$content = $xpath->query( './/*[@data-ran-booster-ui-notice-content]', $notice );
		self::assertNotFalse( $content );
		$content_node = $content->item( 0 );
		self::assertInstanceOf( \DOMNode::class, $content_node );

		$sections = array();
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns childNodes, nodeName, and textContent.
		foreach ( $content_node->childNodes as $child ) {
			if ( ! $child instanceof \DOMElement ) {
				continue;
			}
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns tagName and textContent.
			if ( 'p' === strtolower( $child->tagName ) ) {
				$sections[] = array(
					'message' => trim( (string) $child->textContent ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns textContent.
					'items'   => array(),
				);
			} elseif ( 'ul' === strtolower( $child->tagName ) && array() !== $sections ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns tagName.
				$last_index                       = count( $sections ) - 1;
				$sections[ $last_index ]['items'] = $this->list_items( $xpath, $child );
			}
		}
		self::assertNotEmpty( $sections );

		return array(
			'message'  => $sections[0]['message'],
			'items'    => $this->list_items( $xpath, $notice ),
			'sections' => $sections,
		);
	}

	/** @return array<string, ?string> Each listed repository and its link, or null when it is plain text. */
	private function list_items( DOMXPath $xpath, ?\DOMNode $context ): array {
		$items = array();
		$query = $context instanceof \DOMElement && 'ul' === strtolower( $context->tagName ) ? './li' : './/ul/li'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns tagName.
		$list  = $xpath->query( $query, $context );
		foreach ( false === $list ? array() : $list as $item ) {
			self::assertInstanceOf( \DOMNode::class, $item );
			$link = $xpath->query( './a', $item );
			$href = false !== $link && $link->item( 0 ) instanceof \DOMElement ? $link->item( 0 )->getAttribute( 'href' ) : null;
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns this property name.
			$items[ trim( (string) $item->textContent ) ] = $href;
		}

		return $items;
	}

	public function test_signing_secrets_below_the_default_limit_report_capacity_without_a_rows_control(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$html = $this->render_provider( 'signing-secrets', array(), $this->saved_webhooks() );

		self::assertStringContainsString( '<span>1 of 16 secrets</span>', $html, 'The read-only constant secret sits outside the stored limit.' );
		self::assertStringNotContainsString( 'ran-booster-secret-page-size', $html );
		self::assertStringContainsString(
			'data-modal="webhook" data-nonce="' . wp_create_nonce( ProviderProfileAdminController::nonce_action( 'save-webhook-profile', 'fixture' ) ) . '">Add webhook secret</a>',
			$html
		);
		self::assertStringNotContainsString( 'ran-booster-webhook-capacity-note', $html );
	}

	public function test_signing_secrets_at_the_limit_disable_add_with_a_described_capacity_note(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$html  = $this->render_provider( 'signing-secrets', array(), $this->many_webhooks( 16 ) );
		$xpath = $this->xpath( $html );

		self::assertStringContainsString( '<span>16 of 16 secrets</span>', $html );
		self::assertStringNotContainsString( 'ran-booster-secret-page-size', $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//p[contains(@class,"ran-booster-page-heading__description")])' ), 'Capacity note folds into the single page heading description.' );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//p[contains(@class,"ran-booster-page-heading__description")]/span[@id="ran-booster-webhook-capacity-note" and contains(., "Limit of 16 webhook secrets reached.") and contains(., "shared owner secret")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-webhook-capacity-note" and normalize-space(.)="Add webhook secret"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//button[not(@disabled) and normalize-space(.)="Add webhook secret"] | //a[normalize-space(.)="Add webhook secret"])' ) );
		self::assertSame( 16.0, $xpath->evaluate( 'count(//a[@data-modal="webhook" and normalize-space(.)="Edit"])' ), 'Saved secrets stay editable at the limit.' );
	}

	public function test_capacity_counts_saved_secrets_whose_scope_the_provider_no_longer_lists(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$webhooks   = $this->many_webhooks( 15 );
		$webhooks[] = array(
			'id'         => 'retired_scope_hook',
			'label'      => 'Retired scope secret',
			'scope'      => 'retired-scope',
			'target'     => 'legacy',
			'source'     => 'file',
			'immutable'  => false,
			'configured' => true,
		);

		$html  = $this->render_provider( 'signing-secrets', array(), $webhooks );
		$xpath = $this->xpath( $html );

		self::assertStringContainsString( 'Retired scope secret', $html, 'A secret whose scope the provider no longer lists stays visible.' );
		self::assertStringContainsString( '<span>Retired-scope (no longer offered) · <span class="ran-booster-usage-list__locator-part">legacy</span></span>', $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[.//input[@name="ran_booster[id]" and @value="retired_scope_hook"]]//button[normalize-space(.)="Delete"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//button[@data-id="retired_scope_hook"])' ), 'It cannot be edited into an unsupported scope.' );
		self::assertStringContainsString( '<span>16 of 16 secrets</span>', $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@disabled and @aria-describedby="ran-booster-webhook-capacity-note" and normalize-space(.)="Add webhook secret"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//button[not(@disabled) and normalize-space(.)="Add webhook secret"])' ) );
	}

	public function test_overview_links_to_retired_scope_secrets_instead_of_offering_add(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$webhooks = array_map(
			static fn ( array $webhook ): array => array( 'scope' => 'retired-scope' ) + $webhook,
			$this->many_webhooks( 16 )
		);

		$html  = $this->render_provider( 'overview', array(), $webhooks, task: 'push-to-deploy' );
		$xpath = $this->xpath( $html );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-webhook-secrets-heading"]//a[normalize-space(.)="Manage webhook secrets"])' ), 'Retired-scope secrets count as rows, so Push-to-Deploy leads to them.' );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//ul[contains(@class,"ran-booster-push-readiness__list")]//a[normalize-space(.)="Manage webhook secrets"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//button[normalize-space(.)="Add webhook secret"])' ) );
		self::assertStringNotContainsString( 'data-modal="webhook"', $html );
	}

	public function test_capacity_note_and_file_mods_notice_both_describe_the_disabled_add_controls(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$both = 'ran-booster-provider-file-mods-notice ran-booster-webhook-capacity-note';

		$secrets = $this->xpath( $this->render_provider( 'signing-secrets', array(), $this->many_webhooks( 16 ) ) );

		self::assertSame( 1.0, $secrets->evaluate( 'count(//p[contains(@class,"ran-booster-page-heading__description")]/span[@id="ran-booster-webhook-capacity-note" and contains(., "Limit of 16 webhook secrets reached.")])' ) );
		self::assertSame( 1.0, $secrets->evaluate( 'count(//*[@id="ran-booster-provider-file-mods-notice"])' ) );
		self::assertSame( 1.0, $secrets->evaluate( 'count(//button[@disabled and @aria-describedby="' . $both . '" and normalize-space(.)="Add webhook secret"])' ) );
	}

	public function test_retired_owner_secrets_above_the_limit_stay_deletable_on_a_repository_only_provider(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		foreach ( array( 17, 16 ) as $count ) {
			$html  = $this->render_provider( 'signing-secrets', array(), $this->many_webhooks( $count ), array(), array( 'repository' ) );
			$xpath = $this->xpath( $html );

			self::assertStringContainsString( '<span>' . $count . ' of 16 secrets</span>', $html );
			self::assertSame( (float) $count, $xpath->evaluate( 'count(//form[.//input[@name="ran_booster[action]" and @value="delete-webhook-profile"]]//button[not(@disabled) and normalize-space(.)="Delete"])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//button[normalize-space(.)="Edit"])' ), 'Owner scope is no longer offered, so no secret can be edited into it.' );
			self::assertStringContainsString( '<span>Owner (no longer offered) · <span class="ran-booster-usage-list__locator-part">owner1</span></span>', $html );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@disabled and @aria-describedby="ran-booster-webhook-capacity-note" and normalize-space(.)="Add webhook secret"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//p[contains(@class,"ran-booster-page-heading__description")]/span[@id="ran-booster-webhook-capacity-note" and normalize-space(.)="Limit of 16 webhook secrets reached. Remove a secret before adding another."])' ), 'No shared owner advice when owner scope is not offered.' );
		}
	}

	public function test_a_provider_listing_no_scopes_keeps_delete_only_management_while_secrets_remain(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$webhooks = $this->many_webhooks( 17 );

		$overview = $this->xpath( $this->render_provider( 'overview', array(), $webhooks, array(), array(), task: 'push-to-deploy' ) );
		self::assertSame( 1.0, $overview->evaluate( 'count(//section[@aria-labelledby="ran-booster-webhook-secrets-heading"]//a[normalize-space(.)="Manage webhook secrets"])' ) );
		self::assertSame( 1.0, $overview->evaluate( 'count(//ul[contains(@class,"ran-booster-push-readiness__list")]//a[normalize-space(.)="Manage webhook secrets"])' ) );
		self::assertSame( 0.0, $overview->evaluate( 'count(//button[normalize-space(.)="Add webhook secret"])' ) );

		$html    = $this->render_provider( 'signing-secrets', array(), $webhooks, array(), array() );
		$secrets = $this->xpath( $html );
		self::assertStringContainsString( '<span>17 of 16 secrets</span>', $html );
		self::assertSame( 17.0, $secrets->evaluate( 'count(//form[.//input[@name="ran_booster[action]" and @value="delete-webhook-profile"]]//button[not(@disabled) and normalize-space(.)="Delete"])' ) );
		self::assertSame( 0.0, $secrets->evaluate( 'count(//button[normalize-space(.)="Edit" or normalize-space(.)="Add webhook secret"])' ) );
		self::assertSame( 0.0, $secrets->evaluate( 'count(//*[@data-modal="webhook" or @id="ran-booster-webhook-capacity-note"])' ), 'Nothing offers a new secret without a scope to save it under.' );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$locked = $this->xpath( $this->render_provider( 'signing-secrets', array(), $webhooks, array(), array() ) );
		self::assertSame( 17.0, $locked->evaluate( 'count(//button[@disabled and @aria-describedby="ran-booster-provider-file-mods-notice" and normalize-space(.)="Delete"])' ) );
		self::assertSame( 0.0, $locked->evaluate( 'count(//button[not(@disabled) and normalize-space(.)="Delete"] | //button[normalize-space(.)="Edit" or normalize-space(.)="Add webhook secret"])' ) );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$empty = $this->render_provider( 'overview', array(), array(), array(), array(), task: 'push-to-deploy' );
		self::assertStringNotContainsString( 'ran-booster-webhook-secrets-heading', $empty, 'With nothing saved, a provider listing no scopes shows no signing-secret management.' );
		self::assertStringNotContainsString( 'of 16 secrets</span>', $this->render_provider( 'signing-secrets', array(), array(), array(), array() ) );
	}

	public function test_overview_and_status_filters_report_refused_deliveries_only_above_the_limit(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$summary = function ( array $webhooks, string $status = '', string $search = '' ): array {
			$secrets = $this->createStub( SecretsFile::class );
			$secrets->method( 'credential_profiles' )->willReturn( array() );
			$secrets->method( 'webhook_profiles' )->willReturn( $webhooks );
			$plugins = $this->createStub( \RAN\Storage\PluginRepository::class );
			$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
			$themes = $this->createStub( \RAN\Storage\ThemeRepository::class );
			$themes->method( 'all_deployment_themes' )->willReturn( array() );
			$presenter = new ProviderSettingsPresenter(
				new ProviderRegistry( array( $this->fixture_provider() ), new ProviderSecretPolicyCatalog() ),
				$secrets,
				new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
				new InMemoryPublicRepositoryLookupProfileStore(),
				new InMemoryCredentialExpiryObservationStore(),
				plugins: $plugins,
				themes: $themes
			);

			return $presenter->profile_list()->project(
				$presenter->build( 'fixture' ) + array(
					'provider_list_state' => array(
						'status' => $status,
						'search' => $search,
					) + $this->list_state(),
				)
			);
		};

		$over = $summary( $this->many_webhooks( 17 ) );
		self::assertSame( 'attention', $over['webhook_summary']['tone'] );
		self::assertSame( 'Needs attention', $over['webhook_summary']['status'] );
		self::assertSame( 'Signed deliveries are refused while more than 16 secrets are saved. Remove secrets or raise RAN_BOOSTER_MAX_WEBHOOK_SECRETS.', $over['webhook_summary']['description'] );
		self::assertSame( 0, $over['ready_webhook_profile_count'] );
		self::assertSame( 0, $summary( $this->many_webhooks( 17 ), 'ready' )['webhook_list']['total'], 'The Ready locally filter agrees with the summary.' );
		$attention = $summary( $this->many_webhooks( 17 ), 'attention' )['webhook_list'];
		self::assertSame( 17, $attention['total'] );
		self::assertSame( array( 'Deliveries refused: over the secret limit' ), array_values( array_unique( array_column( $attention['rows'], 'health_label' ) ) ) );
		self::assertSame( 17, $summary( $this->many_webhooks( 17 ), '', 'Deliveries refused' )['webhook_list']['total'], 'Search matches the displayed health label.' );
		self::assertSame( 0, $summary( $this->many_webhooks( 17 ), '', 'Remote delivery not verified by Core' )['webhook_list']['total'] );
		$card = $this->render_provider( 'overview', array(), $this->many_webhooks( 17 ), task: 'push-to-deploy' );
		self::assertStringContainsString( 'Signed deliveries are refused while more than 16 secrets are saved.', $card );
		self::assertStringNotContainsString( 'can verify signed deliveries', $card );

		$at = $summary( array_merge( $this->many_webhooks( 16 ), array( $this->saved_webhooks()[1] ) ) );
		self::assertSame( 'Ready locally', $at['webhook_summary']['status'], 'At the limit, plus the constant secret outside it, deliveries still verify.' );
		self::assertSame( '17 local secrets can verify signed deliveries. They do not prove a remote webhook exists.', $at['webhook_summary']['description'] );
		self::assertSame( 17, $at['ready_webhook_profile_count'] );
		$at_limit = array_merge( $this->many_webhooks( 16 ), array( $this->saved_webhooks()[1] ) );
		self::assertSame( 17, $summary( $at_limit, 'ready' )['webhook_list']['total'] );
		self::assertSame( 0, $summary( $at_limit, 'attention' )['webhook_list']['total'] );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_a_raised_limit_restores_the_rows_control_and_pagination(): void {
		define( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS', 25 );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$html = $this->render_provider( 'signing-secrets', array(), $this->many_webhooks( 21 ) );

		self::assertStringContainsString( '<span>21 of 25 secrets</span>', $html );
		self::assertStringContainsString( '<label for="ran-booster-secret-page-size">Rows</label>', $html );
		self::assertStringContainsString( 'Page 1 of 2', $html );
		self::assertStringContainsString(
			'data-modal="webhook" data-nonce="' . wp_create_nonce( ProviderProfileAdminController::nonce_action( 'save-webhook-profile', 'fixture' ) ) . '">Add webhook secret</a>',
			$html
		);
	}

	public function test_dashboard_storage_summary_reports_file_mods_policy_without_overview_provisioning_keys(): void {
		$secrets   = $this->createStub( SecretsFile::class );
		$dashboard = new Dashboard(
			$this->createStub( \RAN\Storage\Database::class ),
			$this->createStub( \RAN\Storage\PluginRepository::class ),
			$this->createStub( \RAN\Booster::class ),
			$this->createStub( \RAN\Storage\ThemeRepository::class ),
			new ProviderSettingsPresenter( new ProviderRegistry(), $secrets, new CredentialUsageReader() ),
			new \RAN\Troubleshooting\TroubleshootingService(
				new \RAN\Troubleshooting\LocalTroubleshootingService( $secrets ),
				new ProviderRegistry()
			)
		);
		$dashboard->set_secrets_storage_provisioning_result(
			SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json' )
		);

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$blocked = $dashboard->storage_summary();
		self::assertNotNull( $blocked );
		self::assertTrue( $blocked['file_mods_disabled'] );
		self::assertArrayNotHasKey( 'can_provision', $blocked );
		self::assertArrayNotHasKey( 'action_url', $blocked );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$allowed = $dashboard->storage_summary();
		self::assertNotNull( $allowed );
		self::assertFalse( $allowed['file_mods_disabled'] );
		self::assertArrayNotHasKey( 'can_provision', $allowed );
		self::assertArrayNotHasKey( 'action_url', $allowed );
	}

	public function test_repository_status_links_omit_add_secret_when_file_mods_are_disabled(): void {
		$normalizer   = new ProviderRepositoryRowsNormalizer();
		$provider_url = static fn ( array $args = array() ): string => 'https://example.test/wp-admin/admin.php?' . http_build_query(
			array(
				'page' => 'ran-booster',
				'tab'  => 'fixture',
			) + $args
		);
		$repositories = array(
			array(
				'repository_id'       => '101',
				'target'              => 'acme/uncovered',
				'repository_url'      => 'https://fixtures.example.test/acme/uncovered',
				'source'              => 'branch',
				'package_references'  => array( 'uncovered/uncovered.php' ),
				'deployment_policies' => array(
					'automatic' => 0,
					'manual'    => 1,
					'disabled'  => 0,
				),
			),
			array(
				'repository_id'       => '102',
				'target'              => 'acme/covered',
				'repository_url'      => 'https://fixtures.example.test/acme/covered',
				'source'              => 'branch',
				'package_references'  => array( 'covered/covered.php' ),
				'deployment_policies' => array(
					'automatic' => 0,
					'manual'    => 1,
					'disabled'  => 0,
				),
			),
		);
		$readiness    = array(
			'by_id'         => array(
				'101' => array(
					'repository_id'         => '101',
					'local_secret_coverage' => 'none',
					'reason_codes'          => array(),
				),
				'102' => array(
					'repository_id'         => '102',
					'local_secret_coverage' => 'repository',
					'reason_codes'          => array(),
				),
			),
			'by_repository' => array(),
		);
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$blocked_model = $normalizer->project(
			$repositories,
			'fixture',
			'Fixture',
			'Fixture webhooks',
			'Owner secret',
			'https://example.test/wp-json/ran-booster/v1/webhooks/fixture',
			true,
			$readiness,
			null,
			'101',
			$provider_url,
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories'
		);
		$blocked_rows  = array_values( $blocked_model['rows'] );
		self::assertArrayNotHasKey( 'status_links', $blocked_rows[0] );
		self::assertArrayNotHasKey( 'status_links', $blocked_rows[1] );

		ob_start();
		( new RepositoryDetailRenderer() )->render(
			$blocked_rows[0],
			'Fixture',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=activity',
			true,
			'',
			null
		);
		$blocked_detail = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Add repository secret', $blocked_detail );
		self::assertStringNotContainsString( 'add_webhook_secret=1', $blocked_detail );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$allowed_model = $normalizer->project(
			$repositories,
			'fixture',
			'Fixture',
			'Fixture webhooks',
			'Owner secret',
			'https://example.test/wp-json/ran-booster/v1/webhooks/fixture',
			true,
			$readiness,
			null,
			'101',
			$provider_url,
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories'
		);
		$allowed_rows  = array_values( $allowed_model['rows'] );
		self::assertArrayNotHasKey( 'status_links', $allowed_rows[0] );
		self::assertArrayNotHasKey( 'status_links', $allowed_rows[1] );
	}

	public function test_repository_detail_manual_setup_respects_assisted_origin_stored_target_casing_and_authority_id(): void {
		$repo_inventory = array(
			'available'    => true,
			'repositories' => array(
				array(
					'repository_id'       => '101',
					'target'              => 'owner/repo',
					'repository_url'      => 'https://fixtures.example.test/owner/repo',
					'source'              => 'branch',
					'package_references'  => array( 'owner/repo.php' ),
					'package_summaries'   => array(
						array(
							'type'              => 'plugin',
							'identifier'        => 'owner/repo.php',
							'display_name'      => 'Repo Plugin',
							'settings_url'      => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=owner%2Frepo.php',
							'source'            => 'branch',
							'source_revision'   => 1,
							'branch'            => 'main',
							'subdirectory'      => '',
							'deployment_policy' => 'manual',
						),
					),
					'deployment_policies' => array(
						'automatic' => 0,
						'manual'    => 1,
						'disabled'  => 0,
					),
				),
			),
		);
		$readiness      = array(
			array(
				'repository_id'         => '101',
				'repository'            => 'owner/repo',
				'local_secret_coverage' => 'repository',
				'reason_codes'          => array(),
			),
		);
		$select_repo    = static function ( array $data ): array {
			$data['provider_task']           = 'repositories';
			$data['requested_repository_id'] = '101';

			return $data;
		};

		// 1. Booster-created (origin => assisted) repository secret is shown in use & listed as saved,
		//    and NEITHER "New repository secret" NOR "Replace" nor an editable save form is rendered.
		$assisted_html = $this->render_provider(
			'overview',
			array(),
			array(
				array(
					'id'           => 'wh_000000000000000000000001',
					'label'        => 'Booster managed hook',
					'scope'        => 'repository',
					'target'       => 'owner/repo',
					'authority_id' => '101',
					'origin'       => 'assisted',
					'source'       => 'file',
					'immutable'    => false,
					'configured'   => true,
				),
			),
			array(),
			array( 'owner', 'repository' ),
			$readiness,
			$repo_inventory,
			$select_repo
		);
		self::assertStringContainsString( 'Booster managed hook (Fixture repository)', $assisted_html );
		self::assertStringContainsString( 'value="saved:wh_000000000000000000000001"', $assisted_html );
		self::assertStringContainsString( 'Saved secrets can’t be shown again.', $assisted_html );
		self::assertStringContainsString( 'Booster verifies the webhook when its first delivery arrives.', $assisted_html );
		self::assertStringNotContainsString( 'data-ran-booster-manual-setup-close', $assisted_html );
		self::assertStringNotContainsString( '>New repository secret</option>', $assisted_html );
		self::assertStringNotContainsString( 'value="__new__"', $assisted_html );
		self::assertStringNotContainsString( 'value="__replace__"', $assisted_html );
		self::assertStringNotContainsString( 'Replace &quot;Booster managed hook&quot;', $assisted_html );
		self::assertStringNotContainsString( 'data-ran-booster-manual-secret-form', $assisted_html );
		self::assertStringNotContainsString( 'data-ran-booster-manual-secret-editor', $assisted_html );
		self::assertStringNotContainsString( 'Copy the secret before saving.', $assisted_html );
		self::assertStringNotContainsString( 'Save webhook secret', $assisted_html );

		// 2. Conflicting authority_id at the same locator is rejected everywhere (not listed, not in sidebar, not Replace).
		$conflict_html = $this->render_provider(
			'overview',
			array(),
			array(
				array(
					'id'           => 'wh_000000000000000000000002',
					'label'        => 'Old recreated repo secret',
					'scope'        => 'repository',
					'target'       => 'owner/repo',
					'authority_id' => '999',
					'origin'       => 'manual',
					'source'       => 'file',
					'immutable'    => false,
					'configured'   => true,
				),
			),
			array(),
			array( 'owner', 'repository' ),
			array(
				array(
					'repository_id'         => '101',
					'repository'            => 'owner/repo',
					'local_secret_coverage' => 'none',
					'reason_codes'          => array(),
				),
			),
			$repo_inventory,
			$select_repo
		);
		self::assertStringNotContainsString( 'Old recreated repo secret', $conflict_html );
		self::assertStringNotContainsString( 'value="__replace__"', $conflict_html );
		self::assertStringContainsString( '>New repository secret</option>', $conflict_html );

		// 3. Manual repository secret with mixed-case stored target ("Owner/Repo" vs row "owner/repo"):
		//    Replace posts the stored target verbatim, and saving through real SecretsFile::save_webhook() succeeds!
		$directory = sys_get_temp_dir() . '/ran-booster-manual-replace-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable directory for encrypted SecretsFile test.
		self::assertTrue( mkdir( $directory, 0700 ) );
		try {
			$secrets  = \RAN\Tests\Secrets\SecretsFileTestFactory::create(
				$directory . '/secrets.json',
				array(),
				\RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog::create()
			);
			$saved_id = $secrets->save_webhook(
				'gh',
				null,
				array(
					'label'        => 'Cased manual hook',
					'scope'        => 'repository',
					'target'       => 'Owner/Repo',
					'authority_id' => '101',
					'origin'       => 'manual',
				),
				str_repeat( 'a', 32 )
			);

			$manual_html = $this->render_provider(
				'overview',
				array(),
				array(
					array(
						'id'           => $saved_id,
						'label'        => 'Cased manual hook',
						'scope'        => 'repository',
						'target'       => 'Owner/Repo',
						'authority_id' => '101',
						'origin'       => 'manual',
						'source'       => 'file',
						'immutable'    => false,
						'configured'   => true,
					),
				),
				array(),
				array( 'owner', 'repository' ),
				$readiness,
				$repo_inventory,
				$select_repo
			);
			self::assertStringContainsString( 'Replace &quot;Cased manual hook&quot; with a new value', $manual_html );
			self::assertStringContainsString( 'name="ran_booster[id]" value="' . $saved_id . '" data-ran-booster-manual-secret-id', $manual_html );
			self::assertStringContainsString( 'name="ran_booster[target]" value="Owner/Repo" data-ran-booster-manual-secret-target', $manual_html );
			self::assertStringContainsString( 'data-profile-target="Owner/Repo"', $manual_html );

			// Parse the exact posted hidden fields from the rendered form and verify SecretsFile::save_webhook() succeeds.
			if ( 1 !== preg_match( '/name="ran_booster\[target\]" value="([^"]+)"/', $manual_html, $target_match )
				|| 1 !== preg_match( '/name="ran_booster\[id\]" value="([^"]+)"/', $manual_html, $id_match )
				|| 1 !== preg_match( '/name="ran_booster\[label\]" value="([^"]+)"/', $manual_html, $label_match ) ) {
				self::fail( 'Expected Manual setup hidden inputs were not rendered.' );
			}

			$changed     = false;
			$replaced_id = $secrets->save_webhook(
				'gh',
				$id_match[1],
				array(
					'label'        => $label_match[1],
					'scope'        => 'repository',
					'target'       => $target_match[1],
					'authority_id' => '101',
					'origin'       => 'manual',
				),
				str_repeat( 'b', 32 ),
				$changed
			);
			self::assertSame( $saved_id, $replaced_id );
			self::assertTrue( $changed );
		} finally {
			$files = glob( $directory . '/*' );
			foreach ( is_array( $files ) ? $files : array() as $file ) {
				if ( is_file( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up disposable test files.
					unlink( $file );
				}
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up disposable test directory.
				rmdir( $directory );
			}
		}
	}

	/**
	 * @param list<array<string, mixed>> $credentials
	 * @param list<array<string, mixed>> $webhooks
	 * @param array<string, mixed> $form_request
	 * @param list<'owner'|'repository'> $scope_codes
	 * @param list<array<string, mixed>>|null $readiness_repositories Webhook readiness repositories, when the test supplies them.
	 * @param array<string, mixed>|null $provider_repositories The provider's repository inventory, when the test supplies it.
	 * @param (\Closure(array<string, mixed>): array<string, mixed>)|null $adjust Changes the page data before the rows and list are projected.
	 */
	private function render_provider( string $view, array $credentials, array $webhooks, array $form_request = array(), array $scope_codes = array( 'owner', 'repository' ), ?array $readiness_repositories = null, ?array $provider_repositories = null, ?\Closure $adjust = null, ?CoreAdminInteractionFacade $interaction = null, string $task = 'repositories' ): string {
		$presenter = $this->presenter( $credentials, $webhooks, $scope_codes, $interaction );
		$data      = $presenter->build( 'fixture' );
		if ( null !== $readiness_repositories ) {
			$data['webhook_assistance_readiness'] = array(
				'site'         => array(
					'status'       => 'ready',
					'reason_codes' => array(),
					'callback_url' => 'https://example.com/wp-json/ran-booster/v1/webhooks/fixture',
				),
				'repositories' => $readiness_repositories,
			);
		}
		$data += array(
			'credential_validation_feedback'     => null,
			'provider_view'                      => $view,
			'provider_task'                      => $task,
			'provider_list_state'                => $this->list_state(),
			'replace_credential'                 => is_string( $form_request['id'] ?? null ) ? $form_request['id'] : '',
			'credential_form_request'            => $form_request,
			'requested_repository_id'            => '',
			'webhook_management'                 => null,
			'status_summary_renderer'            => new AdminStatusSummaryRenderer(),
			'provider_management_table_renderer' => new ProviderManagementTableRenderer(),
			'repository_detail_renderer'         => new RepositoryDetailRenderer(),
			'repository_table_renderer'          => new RepositoryTableRenderer(),
		);
		if ( null !== $provider_repositories ) {
			$data['provider_repositories'] = $provider_repositories;
		}
		if ( null !== $adjust ) {
			$data = $adjust( $data );
		}
		$data = array_merge( $data, ( new ProviderRepositoryRowsNormalizer() )->project_page( $data, null ) );
		$data = array_merge( $data, $presenter->profile_list()->project( $data ) );

		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Bind the fixed presenter projection to its production view.
		extract( $data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		return (string) ob_get_clean();
	}

	/**
	 * @param list<array<string, mixed>> $credentials
	 * @param list<array<string, mixed>> $webhooks
	 * @param list<'owner'|'repository'> $scope_codes
	 */
	private function presenter( array $credentials, array $webhooks, array $scope_codes = array( 'owner', 'repository' ), ?CoreAdminInteractionFacade $interaction = null ): ProviderSettingsPresenter {
		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn( $credentials );
		$secrets->method( 'webhook_profiles' )->willReturn( $webhooks );

		$policies = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array( $this->fixture_provider( $scope_codes ) ), $policies );

		return new ProviderSettingsPresenter(
			$registry,
			$secrets,
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			interaction: $interaction
		);
	}

	/** @param list<'owner'|'repository'> $scope_codes */
	private function fixture_provider( array $scope_codes = array( 'owner', 'repository' ) ): RepositoryProvider {
		$code              = ProviderCode::parse( 'fixture' );
		$credential_policy = new ExternalFixtureCredentialPolicy( $code );
		$webhook_policy    = $this->createStub( ProviderWebhookPolicy::class );
		$webhook_policy->method( 'get_provider' )->willReturn( $code );
		$diagnostics = $this->createStub( ProviderDiagnostics::class );

		return new class( $code, $credential_policy, $webhook_policy, $diagnostics, $scope_codes ) implements RepositoryProvider, ProviderCredentialPolicySupplier, CredentialValidator, WebhookNormalizer, RepositoryBrowser {
			public function __construct(
				private ProviderCode $code,
				private ProviderCredentialPolicy $credential_policy,
				private ProviderWebhookPolicy $webhook_policy,
				private ProviderDiagnostics $diagnostics,
				/** @var list<'owner'|'repository'> */
				private array $scope_codes
			) {}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata(
					$this->code,
					'Fixture',
					'https://fixtures.example.test/',
					'Owner',
					new ProviderAdminMetadata(
						array(
							new CredentialKindMetadata(
								'api-key',
								'Fixture API key',
								'API key',
								'',
								array( new CredentialFieldMetadata( 'tenant', 'Tenant', 'text', true ) )
							),
						),
						array_map(
							static fn ( string $code ): WebhookScopeMetadata => new WebhookScopeMetadata( $code, 'Fixture ' . $code, true, ucfirst( $code ) ),
							$this->scope_codes
						)
					)
				);
			}

			public function get_provider_diagnostics(): ProviderDiagnostics {
				return $this->diagnostics;
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this->credential_policy;
			}

			public function validate_credential( string $credential_id ): CredentialValidationResult {
				unset( $credential_id );
				return CredentialValidationResult::valid();
			}

			public function get_webhook_policy(): ProviderWebhookPolicy {
				return $this->webhook_policy;
			}

			public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
				throw new LogicException( 'Not used in presentation test.' );
			}

			public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
				unset( $request );
				throw new LogicException( 'Not used in presentation test.' );
			}

			public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
				return new PublicRepositoryBrowseMetadata( true );
			}

			public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
				unset( $request );
				throw new LogicException( 'Not used in presentation test.' );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				unset( $request );
				throw new LogicException( 'Not used in presentation test.' );
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				throw new LogicException( 'Not used in presentation test.' );
			}
		};
	}

	/** @return list<array<string, mixed>> */
	private function saved_credentials(): array {
		return array(
			array(
				'id'            => 'saved_cred',
				'label'         => 'Saved token',
				'kind'          => 'api-key',
				'configuration' => array( 'tenant' => 'acme' ),
				'source'        => 'file',
				'immutable'     => false,
				'configured'    => true,
			),
			array(
				'id'            => SecretsFile::CONSTANT_PROFILE,
				'label'         => 'Constant token',
				'kind'          => 'api-key',
				'configuration' => array( 'tenant' => 'acme-const' ),
				'source'        => 'constant',
				'immutable'     => true,
				'configured'    => true,
			),
		);
	}

	/** @return list<array<string, mixed>> */
	private function saved_webhooks(): array {
		return array(
			array(
				'id'         => 'saved_hook',
				'label'      => 'Saved secret',
				'scope'      => 'owner',
				'target'     => 'acme',
				'source'     => 'file',
				'immutable'  => false,
				'configured' => true,
			),
			array(
				'id'         => 'constant_hook',
				'label'      => 'Constant secret',
				'scope'      => 'owner',
				'target'     => 'acme-const',
				'source'     => 'constant',
				'immutable'  => true,
				'configured' => true,
			),
		);
	}

	/** @return list<array<string, mixed>> */
	private function many_webhooks( int $count ): array {
		$webhooks = array();
		foreach ( range( 1, $count ) as $index ) {
			$webhooks[] = array(
				'id'         => 'hook_' . $index,
				'label'      => 'Secret ' . $index,
				'scope'      => 'owner',
				'target'     => 'owner' . $index,
				'source'     => 'file',
				'immutable'  => false,
				'configured' => true,
			);
		}

		return $webhooks;
	}

	/** @return array<string, mixed> */
	private function list_state(): array {
		return array(
			'search'   => '',
			'kind'     => '',
			'scope'    => '',
			'status'   => '',
			'orderby'  => 'name',
			'order'    => 'asc',
			'per_page' => 20,
			'paged'    => 1,
		);
	}

	private function xpath( string $html ): DOMXPath {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return new DOMXPath( $document );
	}
}
