<?php
/**
 * View and presenter tests for provider file-mods unavailability, signing-secret limits, and rotation notices.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use Closure;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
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
use RAN\Booster;
use RAN\Dashboard;
use RAN\RepositoryProvider\Admin\CredentialFieldMetadata;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\WebhookScopeMetadata;
use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\CredentialValidator;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureCredentialPolicy;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\HtmxResponseCapture;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;

require_once __DIR__ . '/Interaction/AdminInteractionWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class ProviderFileModsUnavailableViewTest extends TestCase {

	private const PROVIDER_REASON    = 'This site does not allow file changes, so Booster cannot change saved credentials.';
	private const FILE_MODS_NOTICE   = 'ran-booster-provider-file-mods-notice';
	private const CAPACITY_NOTE      = 'ran-booster-webhook-capacity-note';
	private const WEBHOOK_HEADING    = 'ran-booster-repository-webhook-heading';
	private const AUTOMATION_HEADING = 'ran-booster-repository-webhook-automation-heading';
	private const INCOMPLETE_HEADING = 'ran-booster-repository-incomplete-inventory-heading';
	private const MANUAL_POLICIES    = array(
		'automatic' => 0,
		'manual'    => 1,
		'disabled'  => 0,
	);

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

	#[DataProvider( 'blocked_editor_request_provider' )]
	public function test_projection_blocks_editor_opening_when_file_mods_are_disabled( string $id, bool $open, bool $draft = false, ?string $label = null ): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$request    = array(
			'id'   => $id,
			'open' => $open,
		) + ( $draft ? array( 'draft' => true ) : array() ) + ( null !== $label ? array( 'label' => $label ) : array() );
		$projection = $this->project_profile_list(
			$this->saved_credentials(),
			array(),
			array(
				'provider_view'           => 'credentials',
				'replace_credential'      => $id,
				'credential_form_request' => $request,
			)
		);

		self::assertTrue( $projection['file_mods_disabled'] );
		self::assertFalse( $projection['credential_form']['open'] );
		self::assertFalse( $projection['credential_form']['draft'] );
	}

	/** @return iterable<string, array{0: string, 1: bool, 2?: bool, 3?: ?string}> */
	public static function blocked_editor_request_provider(): iterable {
		yield 'open new editor' => array( '', true );
		yield 'replace saved credential' => array( 'saved_cred', false );
		yield 'open unsaved draft' => array( '', true, true, 'Unsaved draft' );
	}

	public function test_provider_overview_disables_empty_add_controls_and_keeps_read_only_and_public_lookup(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$public_lookup_submit = '//form[input[@name="ran_booster[action]" and @value="save-public-lookup-profile"]]//button[@type="submit" and not(@disabled)]';
		$empty_html           = $this->render_provider( 'overview' );
		$empty_xpath          = $this->xpath( $empty_html );

		self::assertSame( 1, substr_count( $empty_html, self::PROVIDER_REASON ) );
		self::assert_xpath_count( 1.0, $empty_xpath, '//*[@id="' . self::FILE_MODS_NOTICE . '"]' );
		self::assert_disabled_button( $empty_xpath, 'Add credential' );
		self::assert_omits_all( $empty_html, array( 'ran-booster-open-credential-modal', 'ran-booster-credential-editor', 'save-access-profile', 'save-webhook-profile' ) );
		self::assert_xpath_count( 1.0, $empty_xpath, $public_lookup_submit );

		$empty_push_html = $this->render_provider( 'overview', task: 'push-to-deploy' );
		self::assert_disabled_button( $this->xpath( $empty_push_html ), 'Add webhook secret' );
		self::assertStringNotContainsString( 'ran-booster-open-credential-modal', $empty_push_html );

		$populated_html  = $this->render_provider( 'overview', $this->saved_credentials(), $this->saved_webhooks() );
		$populated_xpath = $this->xpath( $populated_html );
		self::assertSame( 1, substr_count( $populated_html, self::PROVIDER_REASON ) );
		self::assert_xpath_count( 1.0, $populated_xpath, '//a[normalize-space(.)="Manage credentials"]' );
		self::assert_xpath_count( 1.0, $populated_xpath, $public_lookup_submit );
		self::assertStringNotContainsString( 'ran-booster-open-credential-modal', $populated_html );

		$populated_push_html = $this->render_provider( 'overview', $this->saved_credentials(), $this->saved_webhooks(), task: 'push-to-deploy' );
		self::assert_manage_webhook_links( $this->xpath( $populated_push_html ) );
		self::assertStringNotContainsString( 'ran-booster-open-credential-modal', $populated_push_html );
	}

	public function test_credentials_view_disables_mutations_while_keeping_validate_and_constant_labels(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$html  = $this->render_provider(
			'credentials',
			$this->saved_credentials(),
			form_request: array(
				'id'   => 'saved_cred',
				'open' => true,
			)
		);
		$xpath = $this->xpath( $html );

		self::assertSame( 1, substr_count( $html, self::PROVIDER_REASON ) );
		self::assert_xpath_count( 1.0, $xpath, '//*[@id="' . self::FILE_MODS_NOTICE . '"]' );
		self::assert_disabled_buttons( $xpath, array( 'Add credential', 'Edit', 'Delete' ) );
		self::assert_xpath_count( 2.0, $xpath, '//form[input[@name="ran_booster[action]" and @value="validate-access-profile"]]//button[@type="submit" and not(@disabled)]' );
		self::assertSame( 1, substr_count( $html, 'Managed by deployment configuration' ) );
		self::assert_omits_all(
			$html,
			array( 'ran-booster-open-credential-modal', 'ran-booster-open-delete-credential-modal', 'ran-booster-credential-editor', 'save-access-profile', 'delete-access-profile', 'swap-access-profile', 'ran-booster-open-swap-credential-modal', 'Replace token' )
		);
		self::assertStringContainsString( 'ran-booster-credential-search', $html );
	}

	public function test_credentials_view_renders_replace_token_on_expired_rows_and_swap_consumers_only_when_eligible_and_authorized(): void {
		$credentials = array(
			self::credential_profile( 'expired_cred', 'Expired PAT' ),
			self::credential_profile( 'healthy_cred', 'Healthy PAT' ),
		);
		$expiry      = static fn ( string $stage, string $tone, string $label ): array => array(
			'stage'       => $stage,
			'badge_tone'  => $tone,
			'badge_label' => $label,
		);
		$usage       = static fn ( int $total, array $packages = array() ): array => array(
			'available' => true,
			'total'     => $total,
			'packages'  => $packages,
		);
		$expired     = $expiry( 'expired', 'error', 'Expired 2026-01-01' );
		$render      = fn ( array $profiles, array $states ): string => $this->render_provider(
			'credentials',
			array_values( $profiles ),
			adjust: static function ( array $data ) use ( $states ): array {
				foreach ( $data['credential_profiles'] as &$profile ) {
					if ( isset( $states[ $profile['id'] ] ) ) {
						$profile = array_merge( $profile, $states[ $profile['id'] ] );
					}
				}
				unset( $profile );
				return $data;
			}
		);

		$plugin_pkg = array(
			'type'         => 'plugin',
			'identifier'   => 'acme/plugin.php',
			'display_name' => 'Acme Plugin',
			'installed'    => true,
			'edit_url'     => null,
		);
		$xpath      = $this->xpath(
			$render(
				$credentials,
				array(
					'expired_cred' => array(
						'expiry_status'         => $expired,
						'usage'                 => $usage( 2, array( $plugin_pkg ) ),
						'public_lookup_default' => true,
					),
					'healthy_cred' => array(
						'expiry_status'         => $expiry( 'future', 'neutral', 'Expires 2027-12-01' ),
						'usage'                 => $usage( 0 ),
						'public_lookup_default' => false,
					),
				)
			)
		);

		self::assert_contains_all( (string) $xpath->evaluate( 'string(//a[@data-require-secret="1"]/@href)' ), array( 'replace_credential=expired_cred', 'require_secret=1' ) );
		self::assertStringContainsString( 'ran_booster_confirm=swap-credential', (string) $xpath->evaluate( 'string(//a[contains(@class,"ran-booster-open-swap-credential-modal")]/@href)' ) );
		self::assert_xpath_count( 1.0, $xpath, '//a[@data-require-secret="1" and @data-id="expired_cred" and normalize-space(.)="Replace token"]' );
		self::assert_xpath_count( 0.0, $xpath, '//a[@data-require-secret="1" and @data-id="healthy_cred"]' );
		self::assert_xpath_count( 1.0, $xpath, '//a[contains(@class,"ran-booster-open-swap-credential-modal") and @data-id="expired_cred" and normalize-space(.)="Swap consumers"]' );
		self::assert_xpath_count( 0.0, $xpath, '//a[contains(@class,"ran-booster-open-swap-credential-modal") and @data-id="healthy_cred"]' );
		self::assert_xpath_count( 1.0, $xpath, '//*[@id="ran-booster-swap-access-modal"]' );
		self::assert_xpath_count( 1.0, $xpath, '//section[@data-swap-credential-packages][@aria-labelledby="ran-booster-swap-credential-packages-title"]' );
		self::assert_xpath_count( 0.0, $xpath, '//select[@id="ran-booster-swap-access-replacement"]/option[@value=":default"]' );
		self::assert_xpath_count( 1.0, $xpath, '//*[@id="ran-booster-swap-access-profile-error"][@hidden][@tabindex="-1"][not(@role)]' );
		self::assert_xpath_count( 1.0, $xpath, '//input[@id="ran-booster-delete-access-transfer-public-lookup"]' );

		// Standalone Swap consumers is omitted when only 1 configured credential exists even when in use.
		$sole_xpath = $this->xpath( $render( array( $credentials[0] ), array( 'expired_cred' => array( 'usage' => $usage( 2 ) ) ) ) );
		self::assert_xpath_count( 0.0, $sole_xpath, '//a[contains(@class,"ran-booster-open-swap-credential-modal")]' );
		self::assert_xpath_count( 0.0, $sole_xpath, '//table//a[normalize-space(.)="Swap consumers"]' );

		// Without CredentialAuthority (activate_plugins=false), Replace token, Swap consumers, and credential modals are omitted.
		$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
		try {
			$unauthorized_html = $render(
				$credentials,
				array(
					'expired_cred' => array(
						'expiry_status' => $expired,
						'usage'         => $usage( 2 ),
					),
				)
			);
			self::assert_omits_all(
				$unauthorized_html,
				array( 'Replace token', 'Swap consumers', 'id="ran-booster-swap-access-modal"', 'id="ran-booster-credential-editor"', 'id="ran-booster-delete-access-modal"' )
			);
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
		}
	}

	public function test_signing_secrets_view_disables_mutations_while_keeping_read_only_list_and_constant_labels(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$html  = $this->render_provider( 'signing-secrets', webhooks: $this->saved_webhooks() );
		$xpath = $this->xpath( $html );

		self::assertSame( 1, substr_count( $html, self::PROVIDER_REASON ) );
		self::assert_xpath_count( 1.0, $xpath, '//*[@id="' . self::FILE_MODS_NOTICE . '"]' );
		self::assert_disabled_buttons( $xpath, array( 'Add webhook secret', 'Edit', 'Delete' ) );
		self::assertSame( 1, substr_count( $html, 'Managed by deployment configuration' ) );
		self::assert_xpath_count( 0.0, $xpath, '//form[input[@name="ran_booster[action]" and @value="delete-webhook-profile"]]' );
		self::assert_omits_all(
			$html,
			array( 'ran-booster-open-credential-modal', 'save-webhook-profile', 'value="delete-webhook-profile"', 'data-confirm=', 'data-credential-modal="webhook"' )
		);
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
			$text = trim(
				(string) $this->xpath( $this->render_provider( $view, $this->saved_credentials(), $this->saved_webhooks() ) )
					->evaluate( 'string(//*[@id="' . self::FILE_MODS_NOTICE . '"])' )
			);
			self::assert_contains_all( $text, array( self::PROVIDER_REASON, $expected_cause ), $view );
		}

		$repo_html = $this->render_provider(
			'overview',
			readiness_repositories: array( self::readiness_repo( 'owner/repo', '101', 'none', with_empty_reasons: true ) ),
			provider_repositories: array( 'repositories' => array( self::inventory_row( 'owner/repo', '101' ) ) ),
			requested_repository_id: '101'
		);
		self::assertStringContainsString( self::PROVIDER_REASON . ' ' . $expected_cause, $repo_html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_file_mods_notice_attributes_filter_sources_without_leaking_paths_and_redacts_unprivileged(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$root           = sys_get_temp_dir() . '/booster-provider-file-mod-' . bin2hex( random_bytes( 8 ) );
		$plugin_dir     = $root . '/private-server-path/plugins';
		$mu_dir         = $root . '/private-server-path/mu-plugins';
		$write_callback = static function ( string $path ): Closure {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable callback fixture directory.
			mkdir( dirname( $path ), 0700, true );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write disposable callback fixture.
			file_put_contents( $path, "<?php\nreturn static fn (): bool => false;\n" );
			return require $path;
		};
		$set_filter     = static function ( array $callbacks ): void {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Populate isolated hook table for attribution verification.
			$GLOBALS['wp_filter'] = array( 'file_mod_allowed' => (object) array( 'callbacks' => array( 10 => $callbacks ) ) );
		};

		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress plugin directory constant.
			define( 'WP_PLUGIN_DIR', $plugin_dir );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise WordPress mu-plugin directory constant.
			define( 'WPMU_PLUGIN_DIR', $mu_dir );
			$plugin_closure = $write_callback( $plugin_dir . '/site-lockdown/site-lockdown.php' );
			$mu_closure     = $write_callback( $mu_dir . '/host-lockdown.php' );
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

			// 1. Plugin filter attribution on credentials view; zero server paths leaked.
			$set_filter( array( 'site_lockdown' => array( 'function' => $plugin_closure ) ) );
			$plugin_html = $this->render_provider( 'credentials', $this->saved_credentials() );
			self::assertStringContainsString( self::PROVIDER_REASON . ' Cause: a file_mod_allowed filter (registered by plugin site-lockdown).', $plugin_html );
			self::assert_omits_all( $plugin_html, array( $root, $plugin_dir, $mu_dir, 'private-server-path', '/Users/', '/var/', '/srv/', '/home/' ) );

			// 2. Must-use plugin filter attribution uses basename only.
			$set_filter( array( 'host_lockdown' => array( 'function' => $mu_closure ) ) );
			$mu_html = $this->render_provider( 'credentials', $this->saved_credentials() );
			self::assertStringContainsString( self::PROVIDER_REASON . ' Cause: a file_mod_allowed filter (registered by must-use plugin host-lockdown.php).', $mu_html );
			self::assert_omits_all( $mu_html, array( $root, $plugin_dir, $mu_dir, 'private-server-path' ) );

			// 3. Unprivileged projection redacts plugin/mu-plugin attribution to generic wording.
			$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
			try {
				$projection = $this->project_profile_list( $this->saved_credentials(), array(), array( 'provider_view' => 'credentials' ) );
				self::assertSame( 'Cause: a file_mod_allowed filter callback is disabling file modifications.', $projection['file_mods_disabled_cause'] );
				self::assertStringNotContainsString( 'host-lockdown.php', (string) $projection['file_mods_disabled_cause'] );
			} finally {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			}

			// 4. Mixed unattributable + plugin callback falls back cleanly without blaming the co-registered plugin.
			$set_filter(
				array(
					'internal'      => array( 'function' => 'strlen' ),
					'site_lockdown' => array( 'function' => $plugin_closure ),
				)
			);
			$mixed_html = $this->render_provider( 'credentials', $this->saved_credentials() );
			self::assertStringContainsString( self::PROVIDER_REASON . ' Cause: a file_mod_allowed filter callback is disabling file modifications.', $mixed_html );
			self::assertStringNotContainsString( 'site-lockdown', $mixed_html );
		} finally {
			unset( $GLOBALS['wp_filter'] );
			self::remove_temp_dir( $root );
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
					'acme/<img src=x onerror=alert(1)>' => self::repo_card_url( '101' ),
					'acme/beta'                         => self::repo_card_url( '102' ),
					'acme/moved'                        => null,
					'acme/no-id'                        => null,
					'acme/old'                          => null,
					'acme/partial'                      => self::repo_card_url( '505', self::INCOMPLETE_HEADING ),
				),
				$owner['items']
			);
			self::assertSame( '', $beta['summary'], 'Single covered repository renders inline with no disclosure.' );
			self::assertSame( array( 'acme/beta' ), array_keys( $beta['items'] ) );
		}
	}

	public function test_a_changed_secret_lists_its_repositories_even_when_renamed_out_of_the_filtered_list(): void {
		$html  = $this->render_push_fixture(
			self::adjust_list_state( array( 'search' => 'Old label' ) ),
			$this->verified_rotation_interaction( 'fixture', 'owner_hook', array( 's' => 'Old label' ) )
		);
		$xpath = $this->xpath( $html );

		self::assertSame( array(), $this->disclosure( $xpath, 'owner_hook' )['items'], 'The renamed row is filtered out of the table.' );
		$notice = $this->rotation_notice( $xpath );
		self::assertNotNull( $notice );
		self::assertCount( 2, $notice['sections'] );
		self::assertSame( self::rotation_message( false, true, true ), $notice['sections'][0]['message'] );
		self::assertSame( array( 'acme/<img src=x onerror=alert(1)>', 'acme/moved', 'acme/no-id', 'acme/old', 'acme/partial' ), array_keys( $notice['sections'][0]['items'] ) );
		self::assertNull( $notice['sections'][0]['items']['acme/no-id'] );
		self::assertSame( self::rotation_message( false, false, false ), $notice['sections'][1]['message'] );
		self::assertSame( array( 'acme/beta' ), array_keys( $notice['sections'][1]['items'] ) );
		self::assert_omits_all( $html, array( '<img src=x', '<script>alert("label")' ) );

		// Singular manual copy and real multi-page pagination (>20 rows) moving beta_hook off the rendered page.
		$sorting     = array(
			'orderby' => 'name',
			'order'   => 'asc',
		);
		$paged_xpath = $this->xpath(
			$this->render_push_fixture(
				self::adjust_list_state( array( 'paged' => 2 ) + $sorting ),
				$this->verified_rotation_interaction( 'fixture', 'beta_hook', array( 'paged' => '2' ) + $sorting ),
				array_map( static fn ( int $i ): array => self::webhook_profile( 'extra_' . $i, sprintf( 'Zeta secret %02d', $i ), 'repository', 'other/repo-' . $i ), range( 1, 20 ) )
			)
		);

		self::assertSame( array(), $this->disclosure( $paged_xpath, 'beta_hook' )['items'], 'Page 2 omits beta_hook, which sits on page 1.' );
		self::assert_rotation_sections(
			$this->rotation_notice( $paged_xpath ),
			array( array( self::rotation_message( false, false, false ), array( 'acme/beta' => self::repo_card_url( '102' ) ) ) )
		);
	}

	public function test_a_managed_provider_asks_to_set_up_and_targets_the_automation_heading(): void {
		$enable_managed = static function ( array $data ): array {
			self::assertFalse( $data['provider']['capabilities']['webhook_lifecycle'], 'The fixture provider has no managed webhooks.' );
			$data['provider']['capabilities']['webhook_lifecycle'] = true;
			return $data;
		};

		$single_xpath  = $this->xpath( $this->render_push_fixture( $enable_managed, $this->verified_rotation_interaction( 'fixture', 'beta_hook' ) ) );
		$expected_beta = array( 'acme/beta' => self::repo_card_url( '102', self::AUTOMATION_HEADING ) );
		$single_notice = self::assert_rotation_sections( $this->rotation_notice( $single_xpath ), array( array( self::rotation_message( true, false, false ), $expected_beta ) ) );

		self::assertStringNotContainsString( 'Repair', $single_notice['sections'][0]['message'] );
		self::assertSame( $expected_beta, $this->disclosure( $single_xpath, 'beta_hook' )['items'] );

		$multi_notice = $this->rotation_notice( $this->xpath( $this->render_push_fixture( $enable_managed, $this->verified_rotation_interaction( 'fixture', 'owner_hook' ) ) ) );

		self::assertNotNull( $multi_notice );
		self::assertCount( 2, $multi_notice['sections'] );
		self::assertSame( self::rotation_message( true, true, true ), $multi_notice['sections'][0]['message'] );
		self::assertSame( self::repo_card_url( '101', self::AUTOMATION_HEADING ), $multi_notice['sections'][0]['items']['acme/<img src=x onerror=alert(1)>'] ?? null );
		self::assertSame( self::repo_card_url( '505', self::INCOMPLETE_HEADING ), $multi_notice['sections'][0]['items']['acme/partial'] ?? null );
		self::assertSame( self::rotation_message( true, false, false ), $multi_notice['sections'][1]['message'] );
		self::assertSame( $expected_beta, $multi_notice['sections'][1]['items'] );
	}

	#[DataProvider( 'managed_mode_provider' )]
	public function test_rotation_notice_splits_repositories_by_verifying_secret_for_owner_and_repository_changes( bool $managed ): void {
		$webhooks   = array(
			self::webhook_profile( 'owner_hook', 'Acme owner secret', 'owner', 'acme' ),
			self::webhook_profile( 'this_hook', 'Verified-this secret', 'repository', 'acme/verified-this', '202' ),
			self::webhook_profile( 'other_hook', 'Verified-other secret', 'repository', 'acme/verified-other', '203' ),
			self::webhook_profile( 'unknown_hook', 'Unknown secret', 'repository', 'acme/unknown', '204' ),
			self::webhook_profile( 'stale_hook', 'Stale secret', 'repository', 'acme/stale-secret', '205' ),
			self::webhook_profile( 'solo_hook', 'Solo repo secret', 'repository', 'solo/only', '301' ),
		);
		$repo_specs = array(
			array( 'acme/only-owner', '201', null ),
			array( 'acme/verified-this', '202', 'owner_hook' ),
			array( 'acme/verified-other', '203', 'other_hook' ),
			array( 'acme/unknown', '204', null ),
			// Two covering secrets, last verified with a deleted / non-covering secret ID -> must stay hedged, never omitted.
			array( 'acme/stale-secret', '205', 'deleted_hook' ),
			array( 'solo/only', '301', null ),
		);

		$repositories = array_map( static fn ( array $spec ): array => self::readiness_repo( $spec[0], $spec[1], 'shared', $spec[2] ), $repo_specs );
		$table_rows   = array( 'repositories' => array_map( static fn ( array $spec ): array => self::inventory_row( $spec[0], $spec[1] ), $repo_specs ) );
		$card         = static fn ( string $id ): string => self::repo_card_url( $id, $managed ? self::AUTOMATION_HEADING : self::WEBHOOK_HEADING );
		$set_managed  = static function ( array $data ) use ( $managed ): array {
			$data['provider']['capabilities']['webhook_lifecycle'] = $managed;
			return $data;
		};
		$render       = fn ( string $secret_id ): ?array => $this->rotation_notice(
			$this->xpath(
				$this->render_provider( 'signing-secrets', webhooks: $webhooks, readiness_repositories: $repositories, provider_repositories: $table_rows, adjust: $set_managed, interaction: $this->verified_rotation_interaction( 'fixture', $secret_id ) )
			)
		);

		// 1. Owner-secret change: only-owner + verified-this -> definite; verified-other -> omitted; unknown + stale-secret -> hedged.
		$owner_notice = self::assert_rotation_sections(
			$render( 'owner_hook' ),
			array(
				array(
					self::rotation_message( $managed, true, true ),
					array(
						'acme/only-owner'    => $card( '201' ),
						'acme/verified-this' => $card( '202' ),
					),
				),
				array(
					self::rotation_message( $managed, false, true ),
					array(
						'acme/unknown'      => $card( '204' ),
						'acme/stale-secret' => $card( '205' ),
					),
				),
			)
		);
		self::assertArrayNotHasKey( 'acme/verified-other', $owner_notice['items'] );
		self::assert_omits_all( $owner_notice['sections'][0]['message'] . $owner_notice['sections'][1]['message'], array( 'GitHub', 'Repair' ) );

		// 2-6. Repository-secret changes: definite singular, omitted when verified by owner_hook, or hedged singular.
		$repo_cases = array(
			'solo_hook'    => array( true, 'solo/only', '301' ),
			'other_hook'   => array( true, 'acme/verified-other', '203' ),
			'this_hook'    => null,
			'unknown_hook' => array( false, 'acme/unknown', '204' ),
			'stale_hook'   => array( false, 'acme/stale-secret', '205' ),
		);
		foreach ( $repo_cases as $secret_id => $expected ) {
			$notice = $render( $secret_id );
			if ( null === $expected ) {
				self::assertNull( $notice );
			} else {
				self::assert_rotation_sections(
					$notice,
					array( array( self::rotation_message( $managed, $expected[0], false ), array( $expected[1] => $card( $expected[2] ) ) ) )
				);
			}
		}
	}

	/** @return iterable<string, array{bool}> */
	public static function managed_mode_provider(): iterable {
		yield 'manual' => array( false );
		yield 'managed' => array( true );
	}

	#[DataProvider( 'rejected_rotation_marker_provider' )]
	public function test_a_forged_stale_unknown_or_unused_rotation_marker_shows_no_notice(
		string $mode,
		string $action = 'save-webhook-profile',
		string $provider = 'fixture',
		string $secret_id = 'owner_hook',
		?string $tamper = null,
		bool $failure = false,
		?string $override_view = null
	): void {
		if ( 'raw-unsigned' === $mode || 'raw-signed-nonce' === $mode ) {
			$_GET   = array( 'view' => 'signing-secrets' ) + (
				'raw-unsigned' === $mode
					? array( ProviderProfileAdminController::ROTATED_SECRET => $secret_id )
					: ProviderProfileAdminController::rotation_args( $provider, $secret_id )
			);
			$facade = new CoreAdminInteractionFacade();
			$facade->prepare_pending_feedback();
		} else {
			$rotation      = 'append-rotation-nonce' === $tamper ? array() : ProviderProfileAdminController::rotation_args( $provider, $secret_id );
			$get_overrides = match ( $tamper ) {
				'forged-rotation-nonce'    => array( ProviderProfileAdminController::ROTATED_SECRET_NONCE => 'forged' ),
				'forged-interaction-nonce' => array( '_ran_booster_interaction_nonce' => 'forged' ),
				'append-rotation-nonce'    => ProviderProfileAdminController::rotation_args( $provider, $secret_id ),
				default                    => array(),
			};
			$facade = $this->interaction_after_outcome( $action, $provider, $rotation, $get_overrides, $failure );
		}

		self::assertNull( $this->rotation_notice( $this->xpath( $this->render_push_fixture( null, $facade, view: $override_view ?? 'signing-secrets' ) ) ) );
	}

	/** @return iterable<string, array{0: string, 1?: string, 2?: string, 3?: string, 4?: ?string, 5?: bool, 6?: ?string}> */
	public static function rejected_rotation_marker_provider(): iterable {
		yield 'unsigned raw get' => array( 'raw-unsigned' );
		yield 'valid rotation nonce without signed interaction' => array( 'raw-signed-nonce' );
		yield 'forged rotation nonce' => array( 'outcome', 'save-webhook-profile', 'fixture', 'owner_hook', 'forged-rotation-nonce' );
		yield 'forged interaction nonce' => array( 'outcome', 'save-webhook-profile', 'fixture', 'owner_hook', 'forged-interaction-nonce' );
		yield 'delete action with rotation args' => array( 'outcome', 'delete-webhook-profile', 'fixture', 'owner_hook' );
		yield 'valid delete with appended rotation nonce' => array( 'outcome', 'delete-webhook-profile', 'fixture', 'owner_hook', 'append-rotation-nonce' );
		yield 'failed save with rotation args' => array( 'outcome', 'save-webhook-profile', 'fixture', 'owner_hook', null, true );
		yield 'other provider' => array( 'outcome', 'save-webhook-profile', 'other', 'owner_hook' );
		yield 'unknown secret' => array( 'outcome', 'save-webhook-profile', 'fixture', 'missing_hook' );
		yield 'no repository' => array( 'outcome', 'save-webhook-profile', 'fixture', 'unused_hook' );
		yield 'other provider view' => array( 'outcome', 'save-webhook-profile', 'fixture', 'owner_hook', null, false, 'credentials' );
	}

	/** @param list<string>|null $reasons */
	#[DataProvider( 'unavailable_inventory_provider' )]
	public function test_an_unavailable_repository_inventory_never_reads_as_no_repositories( ?array $reasons ): void {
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
		self::assertNotNull( $notice );
		self::assertSame( 'Booster could not list the repositories that use this secret. Pushes signed with the old value are rejected until each repository is updated.', $notice['message'] );
		self::assertSame( array(), $notice['items'] );
	}

	/** @return iterable<string, array{list<string>|null}> */
	public static function unavailable_inventory_provider(): iterable {
		yield 'readiness missing' => array( null );
		yield 'database unavailable' => array( array( 'database_unavailable' ) );
		yield 'packages unavailable' => array( array( 'managed_packages_unavailable' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_push_to_deploy_links_use_the_network_admin_on_multisite(): void {
		$GLOBALS['ran_booster_package_view_multisite']     = true;
		$GLOBALS['ran_booster_interaction_test_multisite'] = true;
		$xpath  = $this->xpath( $this->render_push_fixture( null, $this->verified_rotation_interaction( 'fixture', 'beta_hook' ) ) );
		$expect = array( 'acme/beta' => self::repo_card_url( '102', multisite: true ) );

		self::assertSame( $expect, $this->disclosure( $xpath, 'beta_hook' )['items'] );
		self::assertSame( $expect, $this->rotation_notice( $xpath )['items'] ?? null );
	}

	#[DataProvider( 'reload_rotation_notice_provider' )]
	public function test_reloading_the_unchanged_signed_url_without_js_does_not_repeat_the_rotation_notice( string $search, bool $enhanced ): void {
		$facade = $this->interaction_after_outcome(
			'save-webhook-profile',
			'fixture',
			ProviderProfileAdminController::rotation_args( 'fixture', 'beta_hook' ),
			list_query: '' === $search ? array() : array( 's' => $search ),
			enhanced: $enhanced
		);
		$adjust = '' === $search ? null : self::adjust_list_state( array( 'search' => $search ) );
		$label  = ( $enhanced ? 'HTMX' : 'Native' ) . ( '' === $search ? '' : ' (' . $search . ')' );

		self::assertNotNull( $this->rotation_notice( $this->xpath( $this->render_push_fixture( $adjust, $facade ) ) ), $label . ' first load shows notice' );

		// Second request to the exact same unchanged URL falls back to neutral feedback and must not repeat the inline warning.
		$facade->prepare_pending_feedback();
		self::assertNull( $facade->verified_rotated_webhook( 'fixture' ) );
		$reload_xpath = $this->xpath( $this->render_push_fixture( $adjust, $facade ) );
		self::assertNull( $this->rotation_notice( $reload_xpath ), $label . ' reload hides notice' );
		if ( '' === $search ) {
			self::assertSame( array( 'acme/beta' ), array_keys( $this->disclosure( $reload_xpath, 'beta_hook' )['items'] ) );
		}
	}

	/** @return iterable<string, array{string, bool}> */
	public static function reload_rotation_notice_provider(): iterable {
		foreach ( array( '', 'Acme & Co', 'Acme+Co', 'Acme #2' ) as $search ) {
			foreach ( array( false, true ) as $enhanced ) {
				yield ( $enhanced ? 'htmx' : 'native' ) . ( '' === $search ? '' : ':' . $search ) => array( $search, $enhanced );
			}
		}
	}

	public function test_signing_secrets_below_the_default_limit_report_capacity_without_a_rows_control(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$html = $this->render_provider( 'signing-secrets', webhooks: $this->saved_webhooks() );

		self::assertStringContainsString( '<span>1 of 16 secrets</span>', $html, 'The read-only constant secret sits outside the stored limit.' );
		self::assertStringContainsString(
			'data-modal="webhook" data-nonce="' . wp_create_nonce( ProviderProfileAdminController::nonce_action( 'save-webhook-profile', 'fixture' ) ) . '">Add webhook secret</a>',
			$html
		);
		self::assert_omits_all( $html, array( 'ran-booster-secret-page-size', self::CAPACITY_NOTE ) );
	}

	public function test_signing_secrets_at_the_limit_disable_add_with_a_described_capacity_note(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$html  = $this->render_provider( 'signing-secrets', webhooks: $this->many_webhooks( 16 ) );
		$xpath = $this->xpath( $html );

		self::assertStringContainsString( '<span>16 of 16 secrets</span>', $html );
		self::assertStringNotContainsString( 'ran-booster-secret-page-size', $html );
		self::assert_xpath_count( 1.0, $xpath, '//p[contains(@class,"ran-booster-page-heading__description")]', 'Capacity note folds into the single page heading description.' );
		self::assert_capacity_note( $xpath, 'contains(., "Limit of 16 webhook secrets reached.") and contains(., "shared owner secret")' );
		self::assert_disabled_button( $xpath, 'Add webhook secret', self::CAPACITY_NOTE );
		self::assert_xpath_count( 0.0, $xpath, '//button[not(@disabled) and normalize-space(.)="Add webhook secret"] | //a[normalize-space(.)="Add webhook secret"]' );
		self::assert_xpath_count( 16.0, $xpath, '//a[@data-modal="webhook" and normalize-space(.)="Edit"]', 'Saved secrets stay editable at the limit.' );
	}

	public function test_capacity_counts_saved_secrets_whose_scope_the_provider_no_longer_lists(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$webhooks   = $this->many_webhooks( 15 );
		$webhooks[] = self::webhook_profile( 'retired_scope_hook', 'Retired scope secret', 'retired-scope', 'legacy' );

		$html  = $this->render_provider( 'signing-secrets', webhooks: $webhooks );
		$xpath = $this->xpath( $html );

		self::assertStringContainsString( 'Retired scope secret', $html, 'A secret whose scope the provider no longer lists stays visible.' );
		self::assert_contains_all( $html, array( '<span>Retired-scope (no longer offered) · <span class="ran-booster-usage-list__locator-part">legacy</span></span>', '<span>16 of 16 secrets</span>' ) );
		self::assert_xpath_count( 1.0, $xpath, '//form[.//input[@name="ran_booster[id]" and @value="retired_scope_hook"]]//button[normalize-space(.)="Delete"]' );
		self::assert_xpath_count( 0.0, $xpath, '//button[@data-id="retired_scope_hook"]', 'It cannot be edited into an unsupported scope.' );
		self::assert_disabled_button( $xpath, 'Add webhook secret', self::CAPACITY_NOTE );
		self::assert_xpath_count( 0.0, $xpath, '//button[not(@disabled) and normalize-space(.)="Add webhook secret"]' );
	}

	public function test_overview_links_to_retired_scope_secrets_instead_of_offering_add(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$webhooks = array_map( static fn ( array $webhook ): array => array( 'scope' => 'retired-scope' ) + $webhook, $this->many_webhooks( 16 ) );

		$html  = $this->render_provider( 'overview', webhooks: $webhooks, task: 'push-to-deploy' );
		$xpath = $this->xpath( $html );

		self::assert_manage_webhook_links( $xpath, 'Retired-scope secrets count as rows, so Push-to-Deploy leads to them.' );
		self::assert_xpath_count( 0.0, $xpath, '//button[normalize-space(.)="Add webhook secret"]' );
		self::assertStringNotContainsString( 'data-modal="webhook"', $html );
	}

	public function test_capacity_note_and_file_mods_notice_both_describe_the_disabled_add_controls(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;

		$secrets = $this->xpath( $this->render_provider( 'signing-secrets', webhooks: $this->many_webhooks( 16 ) ) );

		self::assert_capacity_note( $secrets, 'contains(., "Limit of 16 webhook secrets reached.")' );
		self::assert_xpath_count( 1.0, $secrets, '//*[@id="' . self::FILE_MODS_NOTICE . '"]' );
		self::assert_disabled_button( $secrets, 'Add webhook secret', self::FILE_MODS_NOTICE . ' ' . self::CAPACITY_NOTE );
	}

	public function test_retired_owner_secrets_above_the_limit_stay_deletable_on_a_repository_only_provider(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		foreach ( array( 17, 16 ) as $count ) {
			$html  = $this->render_provider( 'signing-secrets', webhooks: $this->many_webhooks( $count ), scope_codes: array( 'repository' ) );
			$xpath = $this->xpath( $html );

			self::assert_contains_all(
				$html,
				array( '<span>' . $count . ' of 16 secrets</span>', '<span>Owner (no longer offered) · <span class="ran-booster-usage-list__locator-part">owner1</span></span>' )
			);
			self::assert_xpath_count( (float) $count, $xpath, '//form[.//input[@name="ran_booster[action]" and @value="delete-webhook-profile"]]//button[not(@disabled) and normalize-space(.)="Delete"]' );
			self::assert_xpath_count( 0.0, $xpath, '//button[normalize-space(.)="Edit"]', 'Owner scope is no longer offered, so no secret can be edited into it.' );
			self::assert_disabled_button( $xpath, 'Add webhook secret', self::CAPACITY_NOTE );
			self::assert_capacity_note( $xpath, 'normalize-space(.)="Limit of 16 webhook secrets reached. Remove a secret before adding another."', 'No shared owner advice when owner scope is not offered.' );
		}
	}

	public function test_a_provider_listing_no_scopes_keeps_delete_only_management_while_secrets_remain(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$webhooks = $this->many_webhooks( 17 );

		$overview = $this->xpath( $this->render_provider( 'overview', webhooks: $webhooks, scope_codes: array(), task: 'push-to-deploy' ) );
		self::assert_manage_webhook_links( $overview );
		self::assert_xpath_count( 0.0, $overview, '//button[normalize-space(.)="Add webhook secret"]' );

		$html    = $this->render_provider( 'signing-secrets', webhooks: $webhooks, scope_codes: array() );
		$secrets = $this->xpath( $html );
		self::assertStringContainsString( '<span>17 of 16 secrets</span>', $html );
		self::assert_xpath_count( 17.0, $secrets, '//form[.//input[@name="ran_booster[action]" and @value="delete-webhook-profile"]]//button[not(@disabled) and normalize-space(.)="Delete"]' );
		self::assert_xpath_count( 0.0, $secrets, '//button[normalize-space(.)="Edit" or normalize-space(.)="Add webhook secret"]' );
		self::assert_xpath_count( 0.0, $secrets, '//*[@data-modal="webhook" or @id="' . self::CAPACITY_NOTE . '"]', 'Nothing offers a new secret without a scope to save it under.' );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$locked = $this->xpath( $this->render_provider( 'signing-secrets', webhooks: $webhooks, scope_codes: array() ) );
		self::assert_disabled_button( $locked, 'Delete', self::FILE_MODS_NOTICE, 17.0 );
		self::assert_xpath_count( 0.0, $locked, '//button[not(@disabled) and normalize-space(.)="Delete"] | //button[normalize-space(.)="Edit" or normalize-space(.)="Add webhook secret"]' );

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$empty = $this->render_provider( 'overview', scope_codes: array(), task: 'push-to-deploy' );
		self::assertStringNotContainsString( 'ran-booster-webhook-secrets-heading', $empty, 'With nothing saved, a provider listing no scopes shows no signing-secret management.' );
		self::assertStringNotContainsString( 'of 16 secrets</span>', $this->render_provider( 'signing-secrets', scope_codes: array() ) );
	}

	public function test_overview_and_status_filters_report_refused_deliveries_only_above_the_limit(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$summary = fn ( array $webhooks, string $status = '', string $search = '' ): array => $this->project_profile_list(
			array(),
			array_values( $webhooks ),
			array(
				'provider_list_state' => array(
					'status' => $status,
					'search' => $search,
				) + $this->list_state(),
			),
			true
		);

		$over_webhooks = $this->many_webhooks( 17 );
		$over          = $summary( $over_webhooks );
		self::assertSame( 'attention', $over['webhook_summary']['tone'] );
		self::assertSame( 'Needs attention', $over['webhook_summary']['status'] );
		self::assertSame( 'Signed deliveries are refused while more than 16 secrets are saved. Remove secrets or raise RAN_BOOSTER_MAX_WEBHOOK_SECRETS.', $over['webhook_summary']['description'] );
		self::assertSame( 0, $over['ready_webhook_profile_count'] );
		self::assertSame( 0, $summary( $over_webhooks, 'ready' )['webhook_list']['total'], 'The Ready locally filter agrees with the summary.' );
		$attention = $summary( $over_webhooks, 'attention' )['webhook_list'];
		self::assertSame( 17, $attention['total'] );
		self::assertSame( array( 'Deliveries refused: over the secret limit' ), array_values( array_unique( array_column( $attention['rows'], 'health_label' ) ) ) );
		self::assertSame( 17, $summary( $over_webhooks, '', 'Deliveries refused' )['webhook_list']['total'], 'Search matches the displayed health label.' );
		self::assertSame( 0, $summary( $over_webhooks, '', 'Remote delivery not verified by Core' )['webhook_list']['total'] );
		$card = $this->render_provider( 'overview', webhooks: $over_webhooks, task: 'push-to-deploy' );
		self::assertStringContainsString( 'Signed deliveries are refused while more than 16 secrets are saved.', $card );
		self::assertStringNotContainsString( 'can verify signed deliveries', $card );

		$at_limit = array_merge( $this->many_webhooks( 16 ), array( $this->saved_webhooks()[1] ) );
		$at       = $summary( $at_limit );
		self::assertSame( 'Ready locally', $at['webhook_summary']['status'], 'At the limit, plus the constant secret outside it, deliveries still verify.' );
		self::assertSame( '17 local secrets can verify signed deliveries. They do not prove a remote webhook exists.', $at['webhook_summary']['description'] );
		self::assertSame( 17, $at['ready_webhook_profile_count'] );
		self::assertSame( 17, $summary( $at_limit, 'ready' )['webhook_list']['total'] );
		self::assertSame( 0, $summary( $at_limit, 'attention' )['webhook_list']['total'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_raised_limit_restores_the_rows_control_and_pagination(): void {
		define( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS', 25 );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		$html = $this->render_provider( 'signing-secrets', webhooks: $this->many_webhooks( 21 ) );

		self::assert_contains_all(
			$html,
			array(
				'<span>21 of 25 secrets</span>',
				'<label for="ran-booster-secret-page-size">Rows</label>',
				'Page 1 of 2',
				'data-modal="webhook" data-nonce="' . wp_create_nonce( ProviderProfileAdminController::nonce_action( 'save-webhook-profile', 'fixture' ) ) . '">Add webhook secret</a>',
			)
		);
	}

	public function test_dashboard_storage_summary_reports_file_mods_policy_without_overview_provisioning_keys(): void {
		$secrets   = $this->createStub( SecretsFile::class );
		$dashboard = new Dashboard(
			$this->createStub( Database::class ),
			$this->createStub( PluginRepository::class ),
			$this->createStub( Booster::class ),
			$this->createStub( ThemeRepository::class ),
			new ProviderSettingsPresenter( new ProviderRegistry(), $secrets, new CredentialUsageReader() ),
			new TroubleshootingService( new LocalTroubleshootingService( $secrets ), new ProviderRegistry() )
		);
		$dashboard->set_secrets_storage_provisioning_result(
			SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/0123456789abcdef/ran-booster-store.json' )
		);

		foreach ( array( false, true ) as $file_mods_allowed ) {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $file_mods_allowed;
			$summary = $dashboard->storage_summary();
			self::assertNotNull( $summary );
			self::assertSame( ! $file_mods_allowed, $summary['file_mods_disabled'] );
			self::assertArrayNotHasKey( 'can_provision', $summary );
			self::assertArrayNotHasKey( 'action_url', $summary );
		}
	}

	public function test_repository_status_links_omit_add_secret_when_file_mods_are_disabled(): void {
		$normalizer   = new ProviderRepositoryRowsNormalizer();
		$provider_url = static fn ( array $args = array() ): string => 'https://example.test/wp-admin/admin.php?' . http_build_query(
			array(
				'page' => 'ran-booster',
				'tab'  => 'fixture',
			) + $args
		);
		$repo         = static fn ( string $slug, string $id ): array => self::inventory_row(
			'acme/' . $slug,
			$id,
			array(
				'repository_url'      => 'https://fixtures.example.test/acme/' . $slug,
				'package_references'  => array( $slug . '/' . $slug . '.php' ),
				'deployment_policies' => self::MANUAL_POLICIES,
			)
		);
		$repositories = array( $repo( 'uncovered', '101' ), $repo( 'covered', '102' ) );
		$readiness    = array(
			'by_id'         => array(
				'101' => self::readiness_repo( 'acme/uncovered', '101', 'none', with_empty_reasons: true, provider_code: null ),
				'102' => self::readiness_repo( 'acme/covered', '102', 'repository', with_empty_reasons: true, provider_code: null ),
			),
			'by_repository' => array(),
		);

		foreach ( array( false, true ) as $file_mods_allowed ) {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $file_mods_allowed;
			$rows = array_values(
				$normalizer->project( $repositories, 'fixture', 'Fixture', 'Fixture webhooks', 'Owner secret', 'https://example.test/wp-json/ran-booster/v1/webhooks/fixture', true, $readiness, null, '101', $provider_url, 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories' )['rows']
			);
			self::assertArrayNotHasKey( 'status_links', $rows[0] );
			self::assertArrayNotHasKey( 'status_links', $rows[1] );

			if ( ! $file_mods_allowed ) {
				ob_start();
				( new RepositoryDetailRenderer() )->render( $rows[0], 'Fixture', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=activity', true, '', null );
				self::assert_omits_all( (string) ob_get_clean(), array( 'Add repository secret', 'add_webhook_secret=1' ) );
			}
		}
	}

	public function test_repository_detail_manual_setup_respects_assisted_origin_stored_target_casing_and_authority_id(): void {
		$repo_inventory = array(
			'available'    => true,
			'repositories' => array(
				self::inventory_row(
					'owner/repo',
					'101',
					array(
						'repository_url'      => 'https://fixtures.example.test/owner/repo',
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
						'deployment_policies' => self::MANUAL_POLICIES,
					)
				),
			),
		);
		$render_detail  = fn ( array $webhooks, string $coverage = 'repository' ): string => $this->render_provider(
			'overview',
			webhooks: array_values( $webhooks ),
			readiness_repositories: array( self::readiness_repo( 'owner/repo', '101', $coverage, with_empty_reasons: true, provider_code: null ) ),
			provider_repositories: $repo_inventory,
			task: 'repositories',
			requested_repository_id: '101'
		);

		// 1. Booster-created (origin => assisted) repository secret is shown in use & listed as saved,
		//    and NEITHER "New repository secret" NOR "Replace" nor an editable save form is rendered.
		$assisted_html = $render_detail(
			array( self::webhook_profile( 'wh_000000000000000000000001', 'Booster managed hook', 'repository', 'owner/repo', '101', 'assisted' ) )
		);
		self::assert_contains_all(
			$assisted_html,
			array( 'Booster managed hook (Fixture repository)', 'value="saved:wh_000000000000000000000001"', 'Saved secrets can’t be shown again.', 'Booster verifies the webhook when its first delivery arrives.' )
		);
		self::assert_omits_all(
			$assisted_html,
			array( 'data-ran-booster-manual-setup-close', '>New repository secret</option>', 'value="__new__"', 'value="__replace__"', 'Replace &quot;Booster managed hook&quot;', 'data-ran-booster-manual-secret-form', 'data-ran-booster-manual-secret-editor', 'Copy the secret before saving.', 'Save webhook secret' )
		);

		// 2. Conflicting authority_id at the same locator is rejected everywhere (not listed, not in sidebar, not Replace).
		$conflict_html = $render_detail(
			array( self::webhook_profile( 'wh_000000000000000000000002', 'Old recreated repo secret', 'repository', 'owner/repo', '999', 'manual' ) ),
			'none'
		);
		self::assert_omits_all( $conflict_html, array( 'Old recreated repo secret', 'value="__replace__"' ) );
		self::assertStringContainsString( '>New repository secret</option>', $conflict_html );

		// 3. Manual repository secret with mixed-case stored target ("Owner/Repo" vs row "owner/repo"):
		//    Replace posts the stored target verbatim, and saving through real SecretsFile::save_webhook() succeeds!
		$directory = sys_get_temp_dir() . '/ran-booster-manual-replace-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create disposable directory for encrypted SecretsFile test.
		self::assertTrue( mkdir( $directory, 0700 ) );
		try {
			$secrets     = SecretsFileTestFactory::create( $directory . '/secrets.json', array(), ShippedSecretPolicyCatalog::create() );
			$manual_meta = static fn ( string $label, string $target ): array => array(
				'label'        => $label,
				'scope'        => 'repository',
				'target'       => $target,
				'authority_id' => '101',
				'origin'       => 'manual',
			);
			$saved_id    = $secrets->save_webhook( 'gh', null, $manual_meta( 'Cased manual hook', 'Owner/Repo' ), str_repeat( 'a', 32 ) );

			$manual_html = $render_detail(
				array( self::webhook_profile( $saved_id, 'Cased manual hook', 'repository', 'Owner/Repo', '101', 'manual' ) )
			);
			self::assert_contains_all(
				$manual_html,
				array( 'Replace &quot;Cased manual hook&quot; with a new value', 'name="ran_booster[id]" value="' . $saved_id . '" data-ran-booster-manual-secret-id', 'name="ran_booster[target]" value="Owner/Repo" data-ran-booster-manual-secret-target', 'data-profile-target="Owner/Repo"' )
			);

			// Parse the exact posted hidden fields from the rendered form and verify SecretsFile::save_webhook() succeeds.
			if ( 1 !== preg_match( '/name="ran_booster\[target\]" value="([^"]+)"/', $manual_html, $target_match )
				|| 1 !== preg_match( '/name="ran_booster\[id\]" value="([^"]+)"/', $manual_html, $id_match )
				|| 1 !== preg_match( '/name="ran_booster\[label\]" value="([^"]+)"/', $manual_html, $label_match ) ) {
				self::fail( 'Expected Manual setup hidden inputs were not rendered.' );
			}

			$changed     = false;
			$replaced_id = $secrets->save_webhook( 'gh', $id_match[1], $manual_meta( $label_match[1], $target_match[1] ), str_repeat( 'b', 32 ), $changed );
			self::assertSame( $saved_id, $replaced_id );
			self::assertTrue( $changed );
		} finally {
			self::remove_temp_dir( $directory );
		}
	}

	/**
	 * @param (Closure(array<string, mixed>): array<string, mixed>)|null $adjust
	 * @param list<array<string, mixed>>                                 $extra_webhooks
	 */
	private function render_push_fixture( ?Closure $adjust = null, ?CoreAdminInteractionFacade $interaction = null, array $extra_webhooks = array(), string $view = 'signing-secrets' ): string {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;

		return $this->render_provider(
			$view,
			webhooks: array_merge(
				array(
					self::webhook_profile( 'owner_hook', '<script>alert("label")</script> Renamed', 'owner', 'acme' ),
					self::webhook_profile( 'beta_hook', 'Beta secret', 'repository', 'acme/beta', '102' ),
					self::webhook_profile( 'unused_hook', 'Unused secret', 'repository', 'other/none' ),
				),
				$extra_webhooks
			),
			readiness_repositories: array(
				self::readiness_repo( 'acme/<img src=x onerror=alert(1)>', '101' ),
				self::readiness_repo( 'acme/beta', '102' ),
				// Its provider identity conflicts across two live rows, so no single card can be named.
				self::readiness_repo( 'acme/moved', null ),
				self::readiness_repo( 'acme/no-id', null ),
				self::readiness_repo( 'acme/old', '303' ),
				self::readiness_repo( 'acme/partial', '505' ),
				self::readiness_repo( 'other/delta', '201' ),
			),
			provider_repositories: array(
				'repositories' => array(
					self::inventory_row( 'acme/<img src=x onerror=alert(1)>', '101' ),
					self::inventory_row( 'acme/beta', '102' ),
					self::inventory_row( 'acme/moved', '606' ),
					self::inventory_row( 'acme/moved', '607' ),
					self::inventory_row( 'acme/old', '303', array( 'historical' => true ) ),
					self::inventory_row( 'acme/partial', '505', array( 'package_summaries_omitted' => 1 ) ),
					self::inventory_row( 'other/delta', '201' ),
				),
			),
			adjust: $adjust,
			interaction: $interaction
		);
	}

	/** @param array<string, string> $list_query */
	private function verified_rotation_interaction( string $provider, string $secret_id, array $list_query = array() ): CoreAdminInteractionFacade {
		return $this->interaction_after_outcome( 'save-webhook-profile', $provider, ProviderProfileAdminController::rotation_args( $provider, $secret_id ), list_query: $list_query );
	}

	/**
	 * @param array<string, string> $rotation
	 * @param array<string, string> $get_overrides
	 * @param array<string, string> $list_query
	 */
	private function interaction_after_outcome( string $action, string $provider, array $rotation = array(), array $get_overrides = array(), bool $failure = false, array $list_query = array(), bool $enhanced = false ): CoreAdminInteractionFacade {
		$GLOBALS['ran_booster_interaction_test_actions'] = array();
		$GLOBALS['ran_booster_interaction_test_meta']    = array();
		$_GET    = array( 'view' => 'signing-secrets' ) + $list_query;
		$facade  = new CoreAdminInteractionFacade();
		$request = $facade->provider_profile_request( $action, $provider, $rotation );
		if ( $enhanced ) {
			$_SERVER['HTTP_HX_REQUEST']       = 'true';
			$_SERVER['HTTP_HX_TARGET']        = 'ran-booster-provider-profile-region';
			$_POST['ran_booster_interaction'] = array(
				'operation' => 'core:' . $action,
				'target'    => ProviderProfileAdminController::TARGET_KEY,
			);
		}
		$capture = HtmxResponseCapture::capture(
			static fn () => $failure
				? $facade->respond_to_provider_profile_validation_failure( $request, 'Enter the Push-to-Deploy secret.' )
				: $facade->respond_to_provider_profile_success( $request, 'Push-to-Deploy secret saved.' )
		);
		self::assertTrue( $capture->terminated );
		unset( $_SERVER['HTTP_HX_REQUEST'], $_SERVER['HTTP_HX_TARGET'], $_POST['ran_booster_interaction'] );
		$redirected = $enhanced ? ( $capture->header( 'HX-Redirect' ) ?? '' ) : ( $capture->redirects[0] ?? '' );
		self::assertNotSame( '', $redirected );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Focused signed redirect fixture.
		parse_str( (string) parse_url( $redirected, PHP_URL_QUERY ), $query );
		$_GET = array_merge( $query, $get_overrides );
		$facade->prepare_pending_feedback();

		return $facade;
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
			self::assertInstanceOf( DOMElement::class, $node );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns tagName and textContent.
			$href = 'a' === strtolower( $node->tagName ) ? $node->getAttribute( 'href' ) : null;
			return array(
				'summary' => '',
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns textContent.
				'items'   => array( trim( (string) $node->textContent ) => $href ),
			);
		}
		self::assertSame( 1, $details->length );
		$detail = $details->item( 0 );
		self::assertInstanceOf( DOMNode::class, $detail );
		$summary_node = self::query_single_node( $xpath, './summary', $detail );
		return array(
			'summary' => trim( (string) $summary_node->textContent ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns textContent.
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
		self::assertInstanceOf( DOMNode::class, $notice );
		$content_node = self::query_single_node( $xpath, './/*[@data-ran-booster-ui-notice-content]', $notice );

		/** @var list<array{message: string, items: array<string, ?string>}> $sections */
		$sections = array();
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns childNodes, tagName, and textContent.
		foreach ( $content_node->childNodes as $child ) {
			if ( ! $child instanceof DOMElement ) {
				continue;
			}
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns tagName and textContent.
			$tag = strtolower( $child->tagName );
			if ( 'p' === $tag ) {
				$sections[] = array(
					'message' => trim( (string) $child->textContent ), // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns textContent.
					'items'   => array(),
				);
			} elseif ( 'ul' === $tag && array() !== $sections ) {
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

	private static function query_single_node( DOMXPath $xpath, string $query, ?DOMNode $context = null ): DOMNode {
		$nodes = $xpath->query( $query, $context );
		self::assertNotFalse( $nodes );
		$node = $nodes->item( 0 );
		self::assertInstanceOf( DOMNode::class, $node );
		return $node;
	}

	/** @return array<string, ?string> Each listed repository and its link, or null when it is plain text. */
	private function list_items( DOMXPath $xpath, ?DOMNode $context ): array {
		$items = array();
		$query = $context instanceof DOMElement && 'ul' === strtolower( $context->tagName ) ? './li' : './/ul/li'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns tagName.
		$list  = $xpath->query( $query, $context );
		foreach ( false === $list ? array() : $list as $item ) {
			self::assertInstanceOf( DOMNode::class, $item );
			$link = $xpath->query( './a', $item );
			$href = false !== $link && $link->item( 0 ) instanceof DOMElement ? $link->item( 0 )->getAttribute( 'href' ) : null;
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns textContent.
			$items[ trim( (string) $item->textContent ) ] = $href;
		}
		return $items;
	}

	/**
	 * @param list<array<string, mixed>>                                 $credentials
	 * @param list<array<string, mixed>>                                 $webhooks
	 * @param array<string, mixed>                                       $form_request
	 * @param list<'owner'|'repository'>                                 $scope_codes
	 * @param list<array<string, mixed>>|null                            $readiness_repositories
	 * @param array<string, mixed>|null                                  $provider_repositories
	 * @param (Closure(array<string, mixed>): array<string, mixed>)|null $adjust
	 */
	private function render_provider( string $view, array $credentials = array(), array $webhooks = array(), array $form_request = array(), array $scope_codes = array( 'owner', 'repository' ), ?array $readiness_repositories = null, ?array $provider_repositories = null, ?Closure $adjust = null, ?CoreAdminInteractionFacade $interaction = null, string $task = 'repositories', string $requested_repository_id = '' ): string {
		$presenter = $this->presenter( $credentials, $webhooks, $scope_codes, $interaction );
		$data      = $presenter->build( 'fixture' ) + array(
			'credential_validation_feedback'     => null,
			'provider_view'                      => $view,
			'provider_task'                      => $task,
			'provider_list_state'                => $this->list_state(),
			'replace_credential'                 => is_string( $form_request['id'] ?? null ) ? $form_request['id'] : '',
			'credential_form_request'            => $form_request,
			'requested_repository_id'            => $requested_repository_id,
			'webhook_management'                 => null,
			'status_summary_renderer'            => new AdminStatusSummaryRenderer(),
			'provider_management_table_renderer' => new ProviderManagementTableRenderer(),
			'repository_detail_renderer'         => new RepositoryDetailRenderer(),
			'repository_table_renderer'          => new RepositoryTableRenderer(),
		);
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
	private function presenter( array $credentials, array $webhooks, array $scope_codes = array( 'owner', 'repository' ), ?CoreAdminInteractionFacade $interaction = null, bool $with_repositories = false ): ProviderSettingsPresenter {
		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn( $credentials );
		$secrets->method( 'webhook_profiles' )->willReturn( $webhooks );

		$plugins = null;
		$themes  = null;
		if ( $with_repositories ) {
			$plugins = $this->createStub( PluginRepository::class );
			$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
			$themes = $this->createStub( ThemeRepository::class );
			$themes->method( 'all_deployment_themes' )->willReturn( array() );
		}

		return new ProviderSettingsPresenter(
			new ProviderRegistry( array( $this->fixture_provider( $scope_codes ) ), new ProviderSecretPolicyCatalog() ),
			$secrets,
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			plugins: $plugins,
			themes: $themes,
			interaction: $interaction
		);
	}

	/** @param list<'owner'|'repository'> $scope_codes */
	private function fixture_provider( array $scope_codes = array( 'owner', 'repository' ) ): RepositoryProvider {
		$code           = ProviderCode::parse( 'fixture' );
		$webhook_policy = $this->createStub( ProviderWebhookPolicy::class );
		$webhook_policy->method( 'get_provider' )->willReturn( $code );

		return new class( $code, new ExternalFixtureCredentialPolicy( $code ), $webhook_policy, $scope_codes ) implements RepositoryProvider, ProviderCredentialPolicySupplier, CredentialValidator, WebhookNormalizer, RepositoryBrowser {
			use SuppliesProviderDiagnostics;

			public function __construct(
				private ProviderCode $code,
				private ProviderCredentialPolicy $credential_policy,
				private ProviderWebhookPolicy $webhook_policy,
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
						array( new CredentialKindMetadata( 'api-key', 'Fixture API key', 'API key', '', array( new CredentialFieldMetadata( 'tenant', 'Tenant', 'text', true ) ) ) ),
						array_map( static fn ( string $code ): WebhookScopeMetadata => new WebhookScopeMetadata( $code, 'Fixture ' . $code, true, ucfirst( $code ) ), $this->scope_codes )
					)
				);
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
		};
	}

	/** @return array<string, mixed> */
	private static function credential_profile( string $id, string $label, string $tenant = 'acme', bool $constant = false ): array {
		return array(
			'id'            => $id,
			'label'         => $label,
			'kind'          => 'api-key',
			'configuration' => array( 'tenant' => $tenant ),
			'source'        => $constant ? 'constant' : 'file',
			'immutable'     => $constant,
			'configured'    => true,
		);
	}

	/** @return array<string, mixed> */
	private static function webhook_profile( string $id, string $label, string $scope = 'owner', string $target = 'acme', ?string $authority_id = null, ?string $origin = null, bool $constant = false ): array {
		$profile = array(
			'id'         => $id,
			'label'      => $label,
			'scope'      => $scope,
			'target'     => $target,
			'source'     => $constant ? 'constant' : 'file',
			'immutable'  => $constant,
			'configured' => true,
		);
		if ( null !== $authority_id ) {
			$profile['authority_id'] = $authority_id;
		}
		if ( null !== $origin ) {
			$profile['origin'] = $origin;
		}
		return $profile;
	}

	/** @return array<string, mixed> */
	private static function readiness_repo( string $repository, ?string $id, string $coverage = 'shared', ?string $verified_secret_id = null, bool $with_empty_reasons = false, ?string $provider_code = 'fixture' ): array {
		$entry = array(
			'repository'            => $repository,
			'repository_id'         => $id,
			'local_secret_coverage' => $coverage,
		);
		if ( null !== $provider_code ) {
			$entry['provider_code'] = $provider_code;
		}
		if ( $with_empty_reasons ) {
			$entry['reason_codes'] = array();
		}
		if ( null !== $verified_secret_id ) {
			$entry['last_verified_at']        = '2026-12-05T10:00:00Z';
			$entry['last_verified_secret_id'] = $verified_secret_id;
		}
		return $entry;
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private static function inventory_row( string $target, string $id, array $overrides = array() ): array {
		return array_merge(
			array(
				'target'        => $target,
				'repository_id' => $id,
				'source'        => 'branch',
			),
			$overrides
		);
	}

	/** @return list<array<string, mixed>> */
	private function saved_credentials(): array {
		return array(
			self::credential_profile( 'saved_cred', 'Saved token' ),
			self::credential_profile( SecretsFile::CONSTANT_PROFILE, 'Constant token', 'acme-const', true ),
		);
	}

	/** @return list<array<string, mixed>> */
	private function saved_webhooks(): array {
		return array(
			self::webhook_profile( 'saved_hook', 'Saved secret', 'owner', 'acme' ),
			self::webhook_profile( 'constant_hook', 'Constant secret', 'owner', 'acme-const', constant: true ),
		);
	}

	/** @return list<array<string, mixed>> */
	private function many_webhooks( int $count ): array {
		return array_map( static fn ( int $i ): array => self::webhook_profile( 'hook_' . $i, 'Secret ' . $i, 'owner', 'owner' . $i ), range( 1, $count ) );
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

	/**
	 * @param array<string, mixed> $overrides
	 * @return Closure(array<string, mixed>): array<string, mixed>
	 */
	private static function adjust_list_state( array $overrides ): Closure {
		return static function ( array $data ) use ( $overrides ): array {
			$data['provider_list_state'] = array_merge( $data['provider_list_state'], $overrides );
			return $data;
		};
	}

	private static function repo_card_url( string $id, string $heading = self::WEBHOOK_HEADING, bool $multisite = false ): string {
		return 'https://example.test/' . ( $multisite ? 'wp-admin/network/admin.php' : 'wp-admin/admin.php' ) . '?page=ran-booster&tab=fixture&panel=repositories&repository=' . $id . '#' . $heading;
	}

	private static function rotation_message( bool $managed, bool $definite, bool $plural ): string {
		return match ( array( $managed, $definite, $plural ) ) {
			array( false, true, true )   => 'Update the webhook secret on Fixture for these repositories. Pushes signed with the old value are rejected until their webhooks are updated.',
			array( false, true, false )  => 'Update the webhook secret on Fixture for this repository. Pushes signed with the old value are rejected until its webhook is updated.',
			array( false, false, true )  => 'Update the webhook secret on Fixture for these repositories if their webhooks use this secret. Pushes signed with the old value are rejected until they are updated.',
			array( false, false, false ) => 'Update the webhook secret on Fixture for this repository if its webhook uses this secret. Pushes signed with the old value are rejected until it is updated.',
			array( true, true, true )    => 'Open Push-to-Deploy on these repositories and run Set up. Pushes signed with the old value are rejected until their webhooks are updated.',
			array( true, true, false )   => 'Open Push-to-Deploy on this repository and run Set up. Pushes signed with the old value are rejected until its webhook is updated.',
			array( true, false, true )   => 'Check Push-to-Deploy on these repositories and run Set up if their webhooks use this secret. Pushes signed with the old value are rejected until they are updated.',
			array( true, false, false )  => 'Check Push-to-Deploy on this repository and run Set up if its webhook uses this secret. Pushes signed with the old value are rejected until it is updated.',
		};
	}

	/**
	 * @param list<array<string, mixed>> $credentials
	 * @param list<array<string, mixed>> $webhooks
	 * @param array<string, mixed>       $overrides
	 * @return array<string, mixed>
	 */
	private function project_profile_list( array $credentials, array $webhooks, array $overrides = array(), bool $with_repositories = false ): array {
		$presenter = $this->presenter( $credentials, $webhooks, with_repositories: $with_repositories );
		return $presenter->profile_list()->project(
			$presenter->build( 'fixture' ) + $overrides + array( 'provider_list_state' => $this->list_state() )
		);
	}

	/**
	 * @param array{message: string, items: array<string, ?string>, sections: list<array{message: string, items: array<string, ?string>}>}|null $notice
	 * @param list<array{string, array<string, ?string>}>                                                                                       $expected_sections
	 * @return array{message: string, items: array<string, ?string>, sections: list<array{message: string, items: array<string, ?string>}>}
	 */
	private static function assert_rotation_sections( ?array $notice, array $expected_sections ): array {
		self::assertNotNull( $notice );
		self::assertCount( count( $expected_sections ), $notice['sections'] );
		foreach ( $expected_sections as $index => $expected ) {
			self::assertSame( $expected[0], $notice['sections'][ $index ]['message'] );
			self::assertSame( $expected[1], $notice['sections'][ $index ]['items'] );
		}
		return $notice;
	}

	private static function assert_xpath_count( float $expected, DOMXPath $xpath, string $query, string $message = '' ): void {
		self::assertSame( $expected, $xpath->evaluate( 'count(' . $query . ')' ), $message );
	}

	private static function assert_disabled_button( DOMXPath $xpath, string $label, string $described_by = self::FILE_MODS_NOTICE, float $expected = 1.0 ): void {
		self::assert_xpath_count( $expected, $xpath, '//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="' . $described_by . '" and normalize-space(.)="' . $label . '"]' );
	}

	/** @param list<string> $labels */
	private static function assert_disabled_buttons( DOMXPath $xpath, array $labels, string $described_by = self::FILE_MODS_NOTICE ): void {
		foreach ( $labels as $label ) {
			self::assert_disabled_button( $xpath, $label, $described_by );
		}
	}

	private static function assert_manage_webhook_links( DOMXPath $xpath, string $heading_message = '' ): void {
		self::assert_xpath_count( 1.0, $xpath, '//section[@aria-labelledby="ran-booster-webhook-secrets-heading"]//a[normalize-space(.)="Manage webhook secrets"]', $heading_message );
		self::assert_xpath_count( 1.0, $xpath, '//ul[contains(@class,"ran-booster-push-readiness__list")]//a[normalize-space(.)="Manage webhook secrets"]' );
	}

	private static function assert_capacity_note( DOMXPath $xpath, string $predicate, string $message = '' ): void {
		self::assert_xpath_count( 1.0, $xpath, '//p[contains(@class,"ran-booster-page-heading__description")]/span[@id="' . self::CAPACITY_NOTE . '" and ' . $predicate . ']', $message );
	}

	/** @param list<string> $needles */
	private static function assert_contains_all( string $haystack, array $needles, string $message = '' ): void {
		foreach ( $needles as $needle ) {
			self::assertStringContainsString( $needle, $haystack, $message );
		}
	}

	/** @param list<string> $needles */
	private static function assert_omits_all( string $haystack, array $needles, string $message = '' ): void {
		foreach ( $needles as $needle ) {
			self::assertStringNotContainsString( $needle, $haystack, $message );
		}
	}

	private static function remove_temp_dir( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			return;
		}
		$entries = scandir( $directory );
		foreach ( array_diff( is_array( $entries ) ? $entries : array(), array( '.', '..' ) ) as $entry ) {
			$path = $directory . '/' . $entry;
			if ( is_dir( $path ) ) {
				self::remove_temp_dir( $path );
			} elseif ( is_file( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up disposable test files.
				unlink( $path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up disposable test directory.
		rmdir( $directory );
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
