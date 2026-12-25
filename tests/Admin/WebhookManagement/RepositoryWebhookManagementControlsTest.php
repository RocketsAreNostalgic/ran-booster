<?php
/**
 * Unit tests for stateless repository webhook management controls rendering and gating.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\WebhookManagement;

require_once __DIR__ . '/RepositoryWebhookManagementControlsWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Support/WebhookManagementCapabilityProviders.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Interaction\AdminInteractionFacade;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls;
use RAN\Admin\WebhookManagement\WebhookManagementController;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\CompleteWebhookManagementCapabilityProvider;
use RAN\Tests\Support\UnnormalizedWebhookManagementCapabilityProvider;
use RAN\Webhook\WebhookStateStore;

require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';

/**
 * @phpstan-import-type CredentialProfile from SecretsFile
 */
final class RepositoryWebhookManagementControlsTest extends TestCase {
	private const string RETURN_URL        = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101';
	private const string HOOKS_URL         = 'https://fixture-provider.example.test/owner%2Frepo/settings/hooks';
	private const string MANUAL_SETUP_HTML = '<div data-ran-booster-manual-setup-content>Manual steps</div>';
	private const string STORE_PATH        = '/private/.ran-booster/site/ran-booster-store.json';
	private const string VERIFIED_AT       = '2026-09-05T12:00:05Z';
	private const string SITE_NOTICE_ID    = 'ran-booster-repository-webhook-site-notice';
	private const array ALL_FOUR_BUTTONS   = array( 'Set up', 'Validate', 'Remove', 'Manual setup' );
	private const array FORBIDDEN_CONTROLS = array( '<select', 'value="upsert"', 'value="validate"', '>Manual setup</button>' );

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_repository_webhook_management_actions']      = array();
		$GLOBALS['ran_booster_repository_webhook_management_filters']      = array();
		$GLOBALS['ran_booster_repository_webhook_management_styles']       = array();
		$GLOBALS['ran_booster_repository_webhook_management_scripts']      = array();
		$GLOBALS['ran_booster_repository_webhook_management_capabilities'] = array( 'manage_options' => true );
		$GLOBALS['ran_booster_repository_webhook_management_json']         = array();
		$_GET = array();
	}

	public function test_register_wires_hooks_for_any_provider_implementing_stateless_lifecycle_and_normalizer(): void {
		$controls = $this->controls(
			new ProviderRegistry( array( new CompleteWebhookManagementCapabilityProvider( 'bb', 'Bitbucket' ) ) ),
			register: false
		);
		$controls->register();

		self::assertTrue( $controls->supports_provider( 'bb' ) );
		self::assertTrue( $controls->has_management_capability( 'bb' ) );
		self::assertFalse( $controls->supports_provider( 'gh' ) );
		self::assertArrayHasKey( 'ran_booster_documentation_sections_after_provider_bb', $GLOBALS['ran_booster_repository_webhook_management_filters'] );
		self::assertArrayHasKey( 'admin_post_' . WebhookManagementController::ADMIN_POST_ACTION, $GLOBALS['ran_booster_repository_webhook_management_actions'] );
		self::assertArrayHasKey( 'wp_ajax_' . WebhookManagementController::DELIVERY_STATUS_ACTION, $GLOBALS['ran_booster_repository_webhook_management_actions'] );
	}

	public function test_lifecycle_without_normalizer_is_not_admitted_for_management(): void {
		$controls = $this->controls(
			new ProviderRegistry( array( new UnnormalizedWebhookManagementCapabilityProvider( 'gl', 'GitLab' ) ) ),
			register: false
		);
		$controls->register();

		self::assertFalse( $controls->supports_provider( 'gl' ) );
		self::assertTrue( $controls->has_management_capability( 'gl' ) );
	}

	public function test_panel_renders_preselected_credential_aria_hint_and_three_buttons_without_required_on_secret(): void {
		$secret_id = 'wh_' . str_repeat( 'a', 24 );
		$controls  = $this->controls(
			state_rows: self::state_row( created_secret_id: $secret_id, created_secret_revision: 1 ),
			plugins: array( $this->branch_package( 'cred_1' ) ),
			credentials: array( 'cred_1' => self::credential( 'cred_1', 'Primary token' ) ),
			webhook_profiles: array( $secret_id => self::secret_profile( 'Repository secret' ) )
		);

		$rendered = $this->render_setup_result( $controls );
		$html     = $rendered['html'];
		self::assertSame( self::HOOKS_URL, $rendered['webhooks_url'] );

		// #974 + #1445: required label, novalidate form, credential preselection, aria-describedby hint, and hidden ValidityIndicator above hint.
		self::assertStringContainsString( 'Management credential (required)</label>', $html );
		self::assertMatchesRegularExpression( '/<form id="repository-webhook-management-form"[^>]*\bnovalidate\b/', $html );
		self::assertStringContainsString( 'id="repository-webhook-management-saved-credential-error"', $html );
		self::assertStringContainsString( 'id="repository-webhook-management-saved-credential-hint"', $html );
		self::assertStringContainsString( 'aria-describedby="repository-webhook-management-saved-credential-hint"', $html );
		self::assertMatchesRegularExpression( '/<option value="cred_1" selected(?:\s*=\s*[\'"]selected[\'"])?>/', $html );
		// Secret picker does not carry HTML required attribute, but preselects Booster's created secret.
		self::assertMatchesRegularExpression( '/<select id="repository-webhook-management-webhook-profile" name="webhook_profile_id"[^>]*>/', $html );
		self::assertDoesNotMatchRegularExpression( '/<select id="repository-webhook-management-webhook-profile"[^>]*\brequired\b/', $html );
		self::assertMatchesRegularExpression( '/<option value="' . $secret_id . '" selected(?:\s*=\s*[\'"]selected[\'"])?>/', $html );
		// #733 + #1418: 3 start-aligned action buttons plus end-aligned Manual setup; heading + state badge and one delivery state line (never "Working.").
		self::assertStringContainsString( 'value="upsert"', $html );
		self::assertStringContainsString( 'value="validate"', $html );
		self::assertStringContainsString( 'value="remove"', $html );
		self::assertStringContainsString( 'data-ran-booster-manual-setup-open', $html );
		self::assertStringContainsString( '>Manual setup</button>', $html );
		self::assertStringNotContainsString( 'formnovalidate', $html );
		self::assertStringNotContainsString( 'validate_ping_nonce', $html );
		self::assertStringContainsString( 'id="ran-booster-repository-webhook-heading">Push-to-Deploy</h3>', $html );
		self::assertStringContainsString( 'No signed delivery recorded yet. Set up or Validate to test delivery.', $html );
		self::assertStringNotContainsString( 'Working.', $html );
		self::assertStringNotContainsString( 'ran-booster-repository-webhook-lifecycle', $html );
		self::assertStringNotContainsString( 'data-ran-booster-ui-disclosure="repository-webhook-setup"', $html );
	}

	public function test_panel_leaves_management_credential_unselected_when_multiple_eligible_credentials_exist(): void {
		$controls = $this->controls(
			plugins: array( $this->branch_package( 'cred_download' ) ),
			credentials: array(
				'cred_download' => self::credential( 'cred_download', 'Contents token' ),
				'cred_webhooks' => self::credential( 'cred_webhooks', 'Webhooks token' ),
			)
		);

		$html = $this->render_setup( $controls );

		self::assertStringContainsString( '<option value="cred_download">Contents token (fine_grained)</option>', $html );
		self::assertStringContainsString( '<option value="cred_webhooks">Webhooks token (fine_grained)</option>', $html );
		self::assertDoesNotMatchRegularExpression( '/<option value="cred_download"[^>]*\bselected\b/', $html );
		self::assertDoesNotMatchRegularExpression( '/<option value="cred_webhooks"[^>]*\bselected\b/', $html );
	}

	public function test_push_to_deploy_card_shows_verified_state_line_and_active_badge_and_handles_inactive_or_incomplete_provider(): void {
		$secret_id = 'wh_' . str_repeat( 'b', 24 );
		$controls  = $this->controls(
			state_rows: self::state_row( last_verified_at: self::VERIFIED_AT, last_verified_secret_id: $secret_id ),
			plugins: array( $this->branch_package( 'cred_1' ) ),
			credentials: array( 'cred_1' => self::credential( 'cred_1', 'Primary token', 'constant' ) ),
			webhook_profiles: array( $secret_id => self::secret_profile( 'Repository secret' ) )
		);

		$active_html = $this->render_setup( $controls, manual_setup_html: self::MANUAL_SETUP_HTML );
		self::assertStringContainsString( '>Active</span>', $active_html );
		self::assertStringContainsString( 'Signed delivery received; last verified on <time datetime="' . self::VERIFIED_AT . '">' . self::VERIFIED_AT . '</time>.', $active_html );
		self::assertStringContainsString( 'data-ran-booster-manual-setup-source', $active_html );
		self::assertStringContainsString( 'hide-if-js', $active_html );
		self::assertMatchesRegularExpression( '/<button[^>]*class="[^"]*hide-if-no-js[^"]*"[^>]*data-ran-booster-manual-setup-open[^>]*aria-disabled="false"[^>]*>Manual setup<\/button>/', $active_html );

		// Release-only repository with no webhook or secret shows Not in use badge and muted line without selectors or buttons.
		$inactive_html = $this->render_setup( $this->controls(), has_branch_consumer: false );
		self::assertStringContainsString( '>Not in use</span>', $inactive_html );
		self::assertStringContainsString( 'Every package here uses Releases, so pushes aren’t used and no webhook is needed.', $inactive_html );
		self::assertStringNotContainsString( '<select', $inactive_html );
		self::assertStringNotContainsString( '>Manual setup</button>', $inactive_html );

		// Incomplete provider capability renders a single warning notice.
		$incomplete_controls = $this->controls(
			new ProviderRegistry( array( new UnnormalizedWebhookManagementCapabilityProvider( 'gl', 'GitLab' ) ) )
		);
		$unchecked_html      = $this->render_setup(
			$incomplete_controls,
			provider_code: 'gl',
			return_url: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gl&panel=repositories&repository=101'
		);
		self::assertStringContainsString( '>Not ready</span>', $unchecked_html );
		self::assertStringContainsString( 'GitLab doesn&#039;t support webhook setup yet.', $unchecked_html );
	}

	/** @return iterable<string, array{string, bool, bool, bool, string}> */
	public static function site_unready_reasons(): iterable {
		yield 'callback requires public HTTPS' => array( 'http://localhost:10443/wp-json/ran-booster/v1/webhooks/gh', true, true, true, 'public HTTPS URL' );
		yield 'database unavailable' => array( 'https://example.com/wp-json/ran-booster/v1/webhooks/gh', false, true, true, 'database storage' );
		yield 'secrets storage unavailable' => array( 'https://example.com/wp-json/ran-booster/v1/webhooks/gh', true, false, true, 'secure credential storage' );
		yield 'managed packages unavailable' => array( 'https://example.com/wp-json/ran-booster/v1/webhooks/gh', true, true, false, 'managed packages' );
	}

	#[DataProvider( 'site_unready_reasons' )]
	public function test_site_cannot_receive_webhooks_disables_all_four_buttons_and_links_to_single_site_info_notice(
		string $callback_url,
		bool $database_ready,
		bool $storage_ready,
		bool $packages_readable,
		string $expected_reason
	): void {
		$controls = $this->controls(
			plugins: array( $this->branch_package( 'cred_1' ) ),
			credentials: array( 'cred_1' => self::credential( 'cred_1', 'Primary token', 'constant' ) ),
			callback_url: $callback_url,
			database_ready: $database_ready,
			storage_ready: $storage_ready,
			packages_readable: $packages_readable
		);

		$html = $this->render_setup( $controls, manual_setup_html: self::MANUAL_SETUP_HTML );

		self::assertSame( 1, substr_count( $html, 'id="' . self::SITE_NOTICE_ID . '"' ) );
		self::assertStringContainsString( 'data-ran-booster-ui-notice-intent="info"', $html );
		self::assertStringContainsString( $expected_reason, $html );
		self::assertStringNotContainsString( 'data-ran-booster-repository-webhook-state', $html );
		self::assertStringNotContainsString( 'No signed delivery recorded yet.', $html );
		self::assertStringNotContainsString( 'data-ran-booster-manual-setup-source', $html );
		$this->assert_all_buttons_blocked_by_site_notice( $html );
	}

	public function test_delivery_status_ajax_endpoint_verifies_nonce_and_reports_state(): void {
		$since    = '2026-09-05T12:00:00Z';
		$controls = $this->controls( state_rows: self::state_row( last_verified_at: self::VERIFIED_AT ) );

		$_GET = array(
			'provider_code' => 'gh',
			'repository_id' => '101',
			'since'         => $since,
			'_wpnonce'      => 'nonce-for-' . hash( 'sha256', WebhookManagementController::delivery_nonce_action( 'gh', '101', $since ) ),
		);
		$controls->handle_delivery_status();

		self::assertCount( 1, $GLOBALS['ran_booster_repository_webhook_management_json'] );
		self::assertTrue( $GLOBALS['ran_booster_repository_webhook_management_json'][0]['success'] );
		self::assertSame( array( 'delivered' => true ), $GLOBALS['ran_booster_repository_webhook_management_json'][0]['data'] );
	}

	/**
	 * @return iterable<string, array{
	 *     query: array<string, string>,
	 *     contains: list<string>,
	 *     not_contains: list<string>,
	 *     patterns: list<string>
	 * }>
	 */
	public static function redirect_delivered_notice_cases(): iterable {
		yield 'failed validate notice' => array(
			'query'        => self::result_query( 'permission_denied', 'validate', 'failed', 'skipped' ),
			'contains'     => array(
				'role="status"',
				'aria-live="off"',
				'tabindex="-1"',
				'data-feedback-key="webhook_management_permission_denied"',
				'data-feedback-summary="The selected credential cannot manage webhooks on this repository. Nothing was changed."',
				'data-ran-booster-webhook-result="validate"',
				'<p><strong>Settings:</strong> The selected credential cannot manage webhooks on this repository. Nothing was changed.</p>',
				'<p><strong>Ping:</strong> Skipped because the settings were not confirmed.</p>',
			),
			'not_contains' => array( 'role="alert"' ),
			'patterns'     => array(
				'/<h3[^>]*\bid="ran-booster-repository-webhook-heading"/',
				'/\bid="ran-booster-repository-webhook-automation-heading"/',
			),
		);
		yield 'failed non-validate remove notice' => array(
			'query'        => self::result_query( 'remove_outcome_unknown', 'remove', 'ambiguous' ),
			'contains'     => array( 'role="alert"', 'aria-live="off"' ),
			'not_contains' => array(),
			'patterns'     => array(),
		);
		yield 'settled non-error remove notice' => array(
			'query'        => self::result_query( 'removed', 'remove', 'succeeded' ),
			'contains'     => array(
				'role="status"',
				'aria-live="off"',
				'tabindex="-1"',
				'data-feedback-key="webhook_management_removed"',
				'data-feedback-summary="Webhook removed from GitHub."',
				'data-ran-booster-webhook-result="remove"',
			),
			'not_contains' => array( '<p><strong>Webhook removed</strong></p>' ),
			'patterns'     => array(
				'~<div class="notice notice-success inline ran-booster-repository-webhook-management__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-success"[^>]*data-ran-booster-webhook-result="remove"[^>]*>\s*<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Webhook removed</div>\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>Webhook removed from GitHub\.</p>\s*</div>\s*<svg class="ran-wp-ui-notice__icon"~',
			),
		);
		yield 'listening validate notice' => array(
			'query'        => self::result_query( 'configuration_confirmed', 'validate', 'succeeded', 'ping_requested', 'succeeded', '2026-09-05T12:00:00Z' ),
			'contains'     => array(
				'data-ran-booster-webhook-listen=',
				'data-feedback-summary="Ping sent. Reload to check that it arrived."',
			),
			'not_contains' => array( 'data-feedback-key=' ),
			'patterns'     => array(),
		);
	}

	/**
	 * @param array<string, string> $query
	 * @param list<string>          $contains
	 * @param list<string>          $not_contains
	 * @param list<string>          $patterns
	 */
	#[DataProvider( 'redirect_delivered_notice_cases' )]
	public function test_redirect_delivered_panel_notices_carry_role_tabindex_feedback_key_and_two_line_validate_markup(
		array $query,
		array $contains,
		array $not_contains,
		array $patterns
	): void {
		$controls = $this->controls(
			plugins: array( $this->branch_package( 'cred_1' ) ),
			credentials: array( 'cred_1' => self::credential( 'cred_1', 'Primary token' ) )
		);

		$_GET = $query;
		$html = $this->render_setup( $controls );

		foreach ( $patterns as $pattern ) {
			self::assertMatchesRegularExpression( $pattern, $html );
		}
		self::assert_contains_all( $contains, $html );
		self::assert_not_contains_all( $not_contains, $html );
	}

	/** @return array<string, array{result_code: string, select_id: string, error_id: string, hint_id: string, option_value: string, expected_message: string}> */
	public static function inline_select_error_roundtrip_cases(): array {
		return array(
			'missing credential'     => array(
				'result_code'      => 'invalid_token',
				'select_id'        => 'repository-webhook-management-saved-credential',
				'error_id'         => 'repository-webhook-management-saved-credential-error',
				'hint_id'          => 'repository-webhook-management-saved-credential-hint',
				'option_value'     => 'cred_1',
				'expected_message' => 'Select one saved credential, then try again.',
			),
			'missing webhook secret' => array(
				'result_code'      => 'missing_webhook_secret',
				'select_id'        => 'repository-webhook-management-webhook-profile',
				'error_id'         => 'repository-webhook-management-webhook-profile-error',
				'hint_id'          => 'repository-webhook-management-webhook-profile-hint',
				'option_value'     => 'wh_1',
				'expected_message' => 'Select a webhook secret, then try again.',
			),
		);
	}

	#[DataProvider( 'inline_select_error_roundtrip_cases' )]
	public function test_missing_selection_roundtrip_renders_validity_indicator_on_select_without_duplicate_notice(
		string $result_code,
		string $select_id,
		string $error_id,
		string $hint_id,
		string $option_value,
		string $expected_message
	): void {
		$controls = $this->controls(
			plugins: array( $this->branch_package( 'cred_1' ) ),
			credentials: array( 'cred_1' => self::credential( 'cred_1', 'Primary token' ) ),
			webhook_profiles: array(
				'wh_1' => array(
					'id'       => 'wh_1',
					'provider' => 'gh',
					'label'    => 'Repo secret',
					'scope'    => 'repository',
					'target'   => 'owner/repo',
					'source'   => 'file',
				),
			)
		);

		$_GET  = self::result_query( $result_code, 'upsert', 'failed' );
		$html  = $this->render_setup( $controls );
		$xpath = $this->xpath( $html );

		$select_nodes = $xpath->query( '//select[@id="' . $select_id . '"]' );
		self::assertInstanceOf( \DOMNodeList::class, $select_nodes );
		$select = $select_nodes->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $select );
		self::assertSame( 'true', $select->getAttribute( 'aria-invalid' ) );
		self::assertTrue( $select->hasAttribute( 'autofocus' ) );
		self::assertSame( $error_id . ' ' . $hint_id, $select->getAttribute( 'aria-describedby' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//select[@id="' . $select_id . '"]/option[@value="' . $option_value . '" and @selected])' ) );

		$indicator_nodes = $xpath->query( '//p[@id="' . $error_id . '"]' );
		self::assertInstanceOf( \DOMNodeList::class, $indicator_nodes );
		$indicator = $indicator_nodes->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $indicator );
		self::assertFalse( $indicator->hasAttribute( 'hidden' ) );
		self::assertSame( 'ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid', $indicator->getAttribute( 'class' ) );
		self::assertSame( $expected_message, trim( (string) $xpath->evaluate( 'string(//p[@id="' . $error_id . '"])' ) ) );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[contains(@class,"ran-booster-repository-webhook-management__select-action")]/following-sibling::*[1][self::p and @id="' . $error_id . '"]/following-sibling::*[1][self::span and @id="' . $hint_id . '"])' )
		);
		self::assertStringNotContainsString( 'ran-booster-repository-webhook-management__result', $html );
	}

	public function test_webhook_section_notices_render_heading_in_notice_title_part(): void {
		$controls = $this->controls( register: false );
		$render   = new \ReflectionMethod( $controls, 'render_repository_webhook_section' );

		ob_start();
		$render->invoke(
			$controls,
			'<span>Not ready</span>',
			null,
			'',
			'',
			'',
			null,
			array(
				array(
					'class'   => 'notice-warning',
					'heading' => 'Repository confirmation required',
					'message' => 'Confirm the repository before running webhook setup.',
					'details' => array( 'No remote changes were made.' ),
				),
				array(
					'class'   => 'notice-warning',
					'message' => 'Webhook setup is unavailable until Booster can confirm this managed repository.',
				),
			)
		);
		$html = (string) ob_get_clean();

		self::assertMatchesRegularExpression( '~<div class="notice notice-warning inline ran-booster-repository-webhook-management__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">\s*<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Repository confirmation required</div>\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>Confirm the repository before running webhook setup\.</p>\s*<p>No remote changes were made\.</p>\s*</div><svg class="ran-wp-ui-notice__icon"~', $html );
		self::assertStringNotContainsString( '<p><strong>Repository confirmation required</strong></p>', $html );
		self::assertSame( 1, substr_count( $html, 'ran-wp-ui-notice__title' ) );
		self::assertMatchesRegularExpression( '~<div class="notice notice-warning inline ran-booster-repository-webhook-management__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>Webhook setup is unavailable until Booster can confirm this managed repository\.</p>\s*</div><svg class="ran-wp-ui-notice__icon"~', $html );
	}

	public function test_enqueue_admin_assets_matches_booster_package_submenu_hooks(): void {
		$controls = $this->controls();

		$_GET = array(
			'page'    => 'ran-booster-plugins',
			'package' => 'owner/one.php',
		);
		$controls->enqueue_admin_assets( 'ran-booster_page_ran-booster-plugins' );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_webhook_management_styles'] );

		$controls->enqueue_admin_assets( 'booster_page_ran-booster-plugins' );
		self::assertCount( 1, $GLOBALS['ran_booster_repository_webhook_management_styles'] );
		self::assertSame( 'ran-booster-repository-webhook-management', $GLOBALS['ran_booster_repository_webhook_management_styles'][0]['handle'] );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_webhook_management_scripts'] );

		$GLOBALS['ran_booster_repository_webhook_management_styles'] = array();
		$_GET = array(
			'page'    => 'ran-booster-themes',
			'package' => 'theme-slug',
		);
		$controls->enqueue_admin_assets( 'booster_page_ran-booster-themes' );
		self::assertCount( 1, $GLOBALS['ran_booster_repository_webhook_management_styles'] );
		self::assertSame( 'ran-booster-repository-webhook-management', $GLOBALS['ran_booster_repository_webhook_management_styles'][0]['handle'] );
	}

	public function test_enqueue_admin_assets_enqueues_delivery_script_with_wp_dom_ready_on_provider_screen(): void {
		$controls = $this->controls();

		$_GET = array(
			'page' => 'ran-booster',
			'tab'  => 'gh',
		);
		$controls->enqueue_admin_assets( 'toplevel_page_ran-booster' );

		self::assertCount( 1, $GLOBALS['ran_booster_repository_webhook_management_styles'] );
		self::assertCount( 1, $GLOBALS['ran_booster_repository_webhook_management_scripts'] );
		self::assertSame( 'ran-booster-webhook-delivery', $GLOBALS['ran_booster_repository_webhook_management_scripts'][0]['handle'] );
		self::assertSame(
			array( 'ran-booster-htmx', 'ran-booster-enhanced-mutations', 'wp-dom-ready' ),
			$GLOBALS['ran_booster_repository_webhook_management_scripts'][0]['dependencies']
		);
		self::assertTrue( $GLOBALS['ran_booster_repository_webhook_management_scripts'][0]['in_footer'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_enqueue_admin_assets_follows_translated_wordpress_menu_hook_prefix(): void {
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_test_plugin_page_hookname'] = static fn ( string $slug, string $parent_page ): string => 'ran-booster' === $parent_page ? 'propulseur_page_' . $slug : 'admin_page_' . $slug;

		$controls = $this->controls();

		$_GET = array(
			'page'    => 'ran-booster-plugins',
			'package' => 'owner/one.php',
		);
		$controls->enqueue_admin_assets( 'booster_page_ran-booster-plugins' );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_webhook_management_styles'] );

		$controls->enqueue_admin_assets( 'propulseur_page_ran-booster-plugins' );
		self::assertCount( 1, $GLOBALS['ran_booster_repository_webhook_management_styles'] );
		self::assertSame( 'ran-booster-repository-webhook-management', $GLOBALS['ran_booster_repository_webhook_management_styles'][0]['handle'] );
	}

	public function test_releases_only_case_1_renders_unused_line_without_controls_even_when_site_is_blocked(): void {
		$package = $this->release_package( 'cred_1' );
		$creds   = array( 'cred_1' => self::credential( 'cred_1', 'Primary token' ) );

		foreach ( array( 'https://example.com/wp-json/ran-booster/v1/webhooks/gh', 'http://localhost:10443/wp-json/ran-booster/v1/webhooks/gh' ) as $callback_url ) {
			$controls = $this->controls( plugins: array( $package ), credentials: $creds, callback_url: $callback_url );
			$rendered = $this->render_setup_result(
				$controls,
				has_branch_consumer: false,
				row: array( 'local_secret_coverage' => 'none' ),
				manual_setup_html: self::MANUAL_SETUP_HTML
			);

			self::assertNull( $rendered['webhooks_url'] );
			self::assertStringContainsString( '<h3 id="ran-booster-repository-webhook-heading">Push-to-Deploy</h3>', $rendered['html'] );
			self::assertStringContainsString( '>Not in use</span>', $rendered['html'] );
			self::assertStringContainsString( 'Every package here uses Releases, so pushes aren’t used and no webhook is needed.', $rendered['html'] );
			self::assert_not_contains_all( self::FORBIDDEN_CONTROLS, $rendered['html'] );
			self::assertStringNotContainsString( 'id="' . self::SITE_NOTICE_ID . '"', $rendered['html'] );
			self::assertStringNotContainsString( 'Published-release packages ignore pushes', $rendered['html'] );
			self::assertStringNotContainsString( 'value="remove"', $rendered['html'] );
			self::assertStringNotContainsString( 'data-ran-booster-manual-setup-source', $rendered['html'] );
			self::assertStringNotContainsString( 'Manage repo webhooks on GitHub', $rendered['html'] );
			self::assertStringNotContainsString( 'ran-booster-card-footer', $rendered['html'] );
		}

		// Immediately after Remove redirects back to a now-clean Case 1 repository, show the signed removal notice.
		$_GET              = self::result_query( 'removed', 'remove', 'succeeded' );
		$after_remove_html = $this->render_setup(
			$this->controls( plugins: array( $package ), credentials: $creds ),
			has_branch_consumer: false,
			row: array( 'local_secret_coverage' => 'none' )
		);

		self::assertStringContainsString( 'Every package here uses Releases, so pushes aren’t used and no webhook is needed.', $after_remove_html );
		self::assertStringContainsString( 'Webhook removed from GitHub.', $after_remove_html );
		self::assertStringContainsString( 'data-ran-booster-webhook-result="remove"', $after_remove_html );
	}

	/**
	 * @return iterable<string, array{
	 *     array<string, array<string, mixed>>,
	 *     array<string, array<string, mixed>>,
	 *     array<string, string>
	 * }>
	 */
	public static function releases_only_cleanup_triggers(): iterable {
		$secret_id = 'wh_' . str_repeat( 'c', 24 );
		yield 'verified webhook only' => array(
			self::state_row( last_verified_at: self::VERIFIED_AT, last_verified_secret_id: $secret_id ),
			array(),
			array( 'local_secret_coverage' => 'none' ),
		);
		yield 'repository secret only' => array(
			array(),
			array( $secret_id => self::secret_profile( 'Repository secret' ) ),
			array( 'local_secret_coverage' => 'repository' ),
		);
		yield 'shared owner secret only' => array(
			array(),
			array( $secret_id => self::secret_profile( 'Owner secret', 'owner', 'owner', null ) ),
			array( 'local_secret_coverage' => 'shared' ),
		);
	}

	/**
	 * @param array<string, array<string, mixed>> $state_rows
	 * @param array<string, array<string, mixed>> $secret_profiles
	 * @param array<string, string>               $row
	 */
	#[DataProvider( 'releases_only_cleanup_triggers' )]
	public function test_releases_only_case_2_cleanup_renders_notice_single_remove_and_provider_link_across_ready_and_blocked_sites(
		array $state_rows,
		array $secret_profiles,
		array $row
	): void {
		$creds   = array( 'cred_1' => self::credential( 'cred_1', 'Primary token' ) );
		$plugins = array( $this->release_package( 'cred_1' ) );

		// Ready site with package-linked credential: Remove is enabled and submits the resolved credential_id.
		$ready = $this->render_setup_result(
			$this->controls( state_rows: $state_rows, plugins: $plugins, credentials: $creds, webhook_profiles: $secret_profiles ),
			has_branch_consumer: false,
			row: $row,
			manual_setup_html: self::MANUAL_SETUP_HTML
		);

		self::assertSame( self::HOOKS_URL, $ready['webhooks_url'] );
		self::assertStringContainsString( '<h3 id="ran-booster-repository-webhook-heading">Push-to-Deploy</h3>', $ready['html'] );
		self::assertStringContainsString( '>Not in use</span>', $ready['html'] );
		self::assertStringContainsString( 'Published-release packages ignore pushes; no Branch package currently uses this repository webhook.', $ready['html'] );
		self::assertStringContainsString( 'data-ran-booster-repository-webhook-cleanup-notice', $ready['html'] );
		self::assertStringContainsString( 'href="' . self::HOOKS_URL . '" target="_blank" rel="noopener noreferrer">Manage repo webhooks on GitHub', $ready['html'] );
		self::assertStringContainsString( '<span aria-hidden="true">↗</span><span class="screen-reader-text"> (opens in a new tab)</span>', $ready['html'] );
		self::assertStringContainsString( '<input type="hidden" name="booster_credential_id" value="cred_1">', $ready['html'] );
		self::assertStringContainsString( '<input type="hidden" name="ran_booster_confirmed" value="0" data-ran-booster-confirm-input>', $ready['html'] );
		self::assertStringContainsString( 'data-confirm-intent="irreversible"', $ready['html'] );
		self::assert_not_contains_all( self::FORBIDDEN_CONTROLS, $ready['html'] );
		self::assertStringNotContainsString( 'id="' . self::SITE_NOTICE_ID . '"', $ready['html'] );
		self::assertStringNotContainsString( 'data-ran-booster-manual-setup-source', $ready['html'] );
		self::assertStringNotContainsString( 'ran-booster-card-footer', $ready['html'] );

		$ready_xpath = $this->xpath( $ready['html'] );
		$all_buttons = $ready_xpath->query( '//button' );
		self::assertInstanceOf( \DOMNodeList::class, $all_buttons );
		self::assertSame( 1, $all_buttons->length, 'Expected exactly one button (Remove)' );
		$this->assert_button_state( $ready_xpath, 'Remove', false );

		// Site-blocked HTTP site: keeps cleanup info notice AND renders site info notice linked by disabled Remove button.
		$blocked_html = $this->render_setup(
			$this->controls(
				state_rows: $state_rows,
				plugins: $plugins,
				credentials: $creds,
				webhook_profiles: $secret_profiles,
				callback_url: 'http://localhost:10443/wp-json/ran-booster/v1/webhooks/gh'
			),
			has_branch_consumer: false,
			row: $row
		);

		self::assertSame( 1, substr_count( $blocked_html, 'id="' . self::SITE_NOTICE_ID . '"' ) );
		self::assertStringContainsString( 'Published-release packages ignore pushes; no Branch package currently uses this repository webhook.', $blocked_html );
		self::assertStringContainsString( 'public HTTPS URL', $blocked_html );
		self::assertStringContainsString( 'Manage repo webhooks on GitHub', $blocked_html );
		self::assert_not_contains_all( self::FORBIDDEN_CONTROLS, $blocked_html );
		$this->assert_button_state( $this->xpath( $blocked_html ), 'Remove', true, self::SITE_NOTICE_ID );
	}

	/** @return iterable<string, array{array<string, CredentialProfile>, list<string>}> */
	public static function releases_only_cleanup_credential_states(): iterable {
		$primary = array( 'cred_1' => self::credential( 'cred_1', 'Primary token' ) );
		yield 'single saved credential enables Remove' => array(
			$primary,
			array(
				'<input type="hidden" name="booster_credential_id" value="cred_1">',
				'aria-disabled="false">Remove</button>',
			),
		);
		yield 'no saved credential disables Remove with reason' => array(
			array(),
			array(
				'aria-describedby="repository-webhook-management-description-remove repository-webhook-management-disabled-reason-remove"',
				'aria-disabled="true">Remove</button>',
				'No saved credential is available to remove this webhook here.',
			),
		);
		yield 'multiple ambiguous credentials disable Remove with reason' => array(
			$primary + array( 'cred_2' => self::credential( 'cred_2', 'Secondary token' ) ),
			array(
				'aria-describedby="repository-webhook-management-description-remove repository-webhook-management-disabled-reason-remove"',
				'aria-disabled="true">Remove</button>',
				'Multiple saved credentials exist for GitHub.',
			),
		);
	}

	/**
	 * @param array<string, CredentialProfile> $credentials
	 * @param list<string>                     $expected_fragments
	 */
	#[DataProvider( 'releases_only_cleanup_credential_states' )]
	public function test_releases_only_case_2_cleanup_resolves_or_disables_remove_by_credential_state(
		array $credentials,
		array $expected_fragments
	): void {
		$secret_id = 'wh_' . str_repeat( 'c', 24 );
		$controls  = $this->controls(
			state_rows: self::state_row( last_verified_at: self::VERIFIED_AT, last_verified_secret_id: $secret_id ),
			plugins: array( $this->release_package( '' ) ),
			credentials: $credentials,
			webhook_profiles: array( $secret_id => self::secret_profile( 'Repository secret' ) )
		);

		self::assert_contains_all( $expected_fragments, $this->render_setup( $controls, has_branch_consumer: false ) );
	}

	public function test_fresh_storage_with_auto_provisioning_enables_manual_setup_and_gates_set_up_and_credential_authority(): void {
		$manual_setup_html = '<div data-ran-booster-manual-setup-content><p data-ran-booster-storage-setup-note>Booster will create encrypted storage for credentials and add one line to wp-config.php.</p></div>';
		$this->with_runtime_policy(
			function () use ( $manual_setup_html ): void {
				// State 1a: fresh storage + auto-provisioning available + no constant credential -> Manual setup enabled; Set up, Validate, Remove disabled.
				$fresh_html = $this->render_setup(
					$this->controls(
						plugins: array( $this->branch_package( '' ) ),
						storage_failure: self::path_not_configured(),
						provisioning_status: self::setup_available()
					),
					manual_setup_html: $manual_setup_html
				);

				self::assertStringNotContainsString( 'id="' . self::SITE_NOTICE_ID . '"', $fresh_html );
				self::assertStringContainsString( 'is not set up yet — saving your first secret creates secure storage.', $fresh_html );
				self::assertStringContainsString( 'admin.php?page=ran-booster-settings#ran-booster-storage', $fresh_html );
				self::assertStringNotContainsStringIgnoringCase( 'unavailable', $fresh_html );
				self::assertStringContainsString( 'data-ran-booster-manual-setup-source', $fresh_html );
				self::assertStringContainsString( 'data-ran-booster-storage-setup-note', $fresh_html );
				self::assertStringContainsString( 'Choose a saved credential', $fresh_html );

				$fresh_xpath = $this->xpath( $fresh_html );
				$this->assert_button_state( $fresh_xpath, 'Manual setup', false );
				foreach ( array( 'Set up', 'Validate', 'Remove' ) as $label ) {
					$this->assert_button_state( $fresh_xpath, $label, true, null, $label . ' must stay disabled without credentials.' );
				}

				// State 1b: fresh storage + auto-provisioning available + constant-backed credential -> Manual setup AND Set up enabled; Validate & Remove disabled.
				$constant_controls = $this->controls(
					plugins: array( $this->branch_package( SecretsFile::CONSTANT_PROFILE ) ),
					credentials: self::constant_credentials(),
					storage_failure: self::path_not_configured(),
					provisioning_status: self::setup_available()
				);
				$constant_html     = $this->render_setup( $constant_controls, manual_setup_html: $manual_setup_html );

				self::assertStringContainsString( 'is not set up yet — saving your first secret creates secure storage.', $constant_html );
				self::assertStringNotContainsStringIgnoringCase( 'unavailable', $constant_html );
				self::assertStringContainsString( 'Env token (fine_grained)', $constant_html );

				$constant_xpath = $this->xpath( $constant_html );
				foreach ( array( 'Set up', 'Manual setup' ) as $enabled_label ) {
					$this->assert_button_state( $constant_xpath, $enabled_label, false, null, $enabled_label . ' must be enabled.' );
				}
				foreach ( array( 'Validate', 'Remove' ) as $disabled_label ) {
					$this->assert_button_state( $constant_xpath, $disabled_label, true, null, $disabled_label . ' must stay disabled before storage exists.' );
				}

				// State 1c: without CredentialAuthority::held(), all four buttons stay disabled and no manual setup source or credential metadata renders.
				$GLOBALS['ran_booster_test_capabilities'] = array(
					'manage_options'   => true,
					'activate_plugins' => false,
				);
				$no_authority_html                        = $this->render_setup( $constant_controls, manual_setup_html: $manual_setup_html );

				self::assertStringNotContainsString( 'data-ran-booster-manual-setup-source', $no_authority_html );
				self::assertStringNotContainsString( 'Env token', $no_authority_html );
				self::assertStringNotContainsStringIgnoringCase( 'unavailable', $no_authority_html );
				self::assertStringContainsString( 'You are not permitted to manage this repository webhook.', $no_authority_html );

				$no_auth_xpath = $this->xpath( $no_authority_html );
				foreach ( self::ALL_FOUR_BUTTONS as $label ) {
					$this->assert_button_state( $no_auth_xpath, $label, true, null, $label . ' must be disabled without credential authority.' );
				}
			},
			file_mods_allowed: true,
			capabilities: array(
				'manage_options'   => true,
				'activate_plugins' => true,
			)
		);
	}

	/** @return iterable<string, array{bool, SecretsStorageProvisioningResult}> */
	public static function fresh_storage_manual_only_cases(): iterable {
		yield 'custom/container host layout' => array(
			true,
			SecretsStorageProvisioningResult::manual_required( 'location_unavailable', 'No private location.' ),
		);
		yield 'file mods disabled' => array(
			false,
			self::setup_available(),
		);
	}

	#[DataProvider( 'fresh_storage_manual_only_cases' )]
	public function test_fresh_storage_without_auto_provisioning_blocks_all_four_buttons_as_not_set_up_yet(
		bool $file_mods_allowed,
		SecretsStorageProvisioningResult $provisioning_status
	): void {
		$this->with_runtime_policy(
			function () use ( $provisioning_status ): void {
				$controls = $this->controls(
					plugins: array( $this->branch_package( '' ) ),
					storage_failure: self::path_not_configured(),
					provisioning_status: $provisioning_status
				);

				$html = $this->render_setup( $controls, manual_setup_html: self::MANUAL_SETUP_HTML );

				self::assertSame( 1, substr_count( $html, 'id="' . self::SITE_NOTICE_ID . '"' ) );
				self::assertStringContainsString( 'not set up yet', $html );
				self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $html );
				self::assertStringContainsString( 'admin.php?page=ran-booster-settings#ran-booster-storage', $html );
				self::assertStringNotContainsStringIgnoringCase( 'unavailable', $html );
				self::assertStringNotContainsString( 'data-ran-booster-manual-setup-source', $html );
				$this->assert_all_buttons_blocked_by_site_notice( $html );
			},
			file_mods_allowed: $file_mods_allowed
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_fresh_storage_with_disallow_file_mods_constant_blocks_all_four_buttons_as_not_set_up_yet(): void {
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Defines WordPress core DISALLOW_FILE_MODS inside an isolated test process.
		define( 'DISALLOW_FILE_MODS', true );

		$controls = $this->controls(
			plugins: array( $this->branch_package( '' ) ),
			storage_failure: self::path_not_configured(),
			provisioning_status: self::setup_available()
		);

		$html = $this->render_setup( $controls, manual_setup_html: self::MANUAL_SETUP_HTML );

		self::assertSame( 1, substr_count( $html, 'id="' . self::SITE_NOTICE_ID . '"' ) );
		self::assertStringContainsString( 'not set up yet', $html );
		self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $html );
		self::assertStringNotContainsStringIgnoringCase( 'unavailable', $html );
		self::assertStringNotContainsString( 'data-ran-booster-manual-setup-source', $html );
	}

	/** @return iterable<string, array{string}> */
	public static function broken_storage_reasons(): iterable {
		yield 'key missing' => array( SecretsStorageUnavailable::REASON_KEY_MISSING );
		yield 'file unusable' => array( SecretsStorageUnavailable::REASON_FILE_UNUSABLE );
		yield 'authentication failed' => array( SecretsStorageUnavailable::REASON_AUTHENTICATION_FAILED );
	}

	#[DataProvider( 'broken_storage_reasons' )]
	public function test_configured_but_broken_storage_blocks_all_four_buttons_as_unavailable( string $reason ): void {
		$controls = $this->controls(
			plugins: array( $this->branch_package( '' ) ),
			storage_failure: new SecretsStorageUnavailable( 'Storage broken.', $reason ),
			provisioning_status: self::setup_available()
		);

		$html = $this->render_setup( $controls, manual_setup_html: self::MANUAL_SETUP_HTML );

		self::assertSame( 1, substr_count( $html, 'id="' . self::SITE_NOTICE_ID . '"' ), $reason );
		self::assertStringContainsString( 'secure credential storage</a> is unavailable', $html, $reason );
		self::assertStringContainsString( 'admin.php?page=ran-booster-settings#ran-booster-storage', $html, $reason );
		self::assertStringNotContainsString( 'data-ran-booster-manual-setup-source', $html, $reason );
		$this->assert_all_buttons_blocked_by_site_notice( $html, $reason );
	}

	/** @return iterable<string, array{SecretsStorageUnavailable, SecretsStorageProvisioningResult, string, string}> */
	public static function releases_only_storage_states(): iterable {
		yield 'state_1_setup_available' => array(
			self::path_not_configured(),
			self::setup_available(),
			'repository-webhook-management-disabled-reason-remove',
			'Secure credential storage is not set up yet.',
		);
		yield 'state_2_not_configured' => array(
			self::path_not_configured(),
			SecretsStorageProvisioningResult::manual_required( 'location_unavailable', 'Manual setup required.' ),
			self::SITE_NOTICE_ID,
			'Secure credential storage is not set up yet.',
		);
		yield 'state_3_unavailable' => array(
			new SecretsStorageUnavailable( 'Missing key.', SecretsStorageUnavailable::REASON_KEY_MISSING ),
			self::setup_available(),
			self::SITE_NOTICE_ID,
			'secure credential storage is unavailable',
		);
	}

	#[DataProvider( 'releases_only_storage_states' )]
	public function test_releases_only_cleanup_panel_renders_visible_disabled_remove_reason_across_all_three_storage_states(
		SecretsStorageUnavailable $failure,
		SecretsStorageProvisioningResult $provisioning_status,
		string $expected_id,
		string $expected_text
	): void {
		$this->with_runtime_policy(
			function () use ( $failure, $provisioning_status, $expected_id, $expected_text ): void {
				$controls = $this->controls(
					state_rows: self::state_row( last_verified_at: '2026-09-05T12:00:00Z' ),
					plugins: array( $this->release_package( SecretsFile::CONSTANT_PROFILE ) ),
					credentials: self::constant_credentials(),
					storage_failure: $failure,
					provisioning_status: $provisioning_status
				);
				$xpath    = $this->xpath( $this->render_setup( $controls, has_branch_consumer: false ) );

				// Every id attribute in the rendered card must be unique.
				$id_nodes = $xpath->query( '//*[@id]' );
				self::assertInstanceOf( \DOMNodeList::class, $id_nodes );
				$seen_ids = array();
				foreach ( $id_nodes as $node ) {
					if ( $node instanceof \DOMElement ) {
						$id = $node->getAttribute( 'id' );
						self::assertArrayNotHasKey( $id, $seen_ids, 'duplicate id ' . $id );
						$seen_ids[ $id ] = true;
					}
				}

				$this->assert_button_state( $xpath, 'Remove', true, $expected_id );

				$reason_nodes = $xpath->query( '//*[@id="' . $expected_id . '"]' );
				self::assertInstanceOf( \DOMNodeList::class, $reason_nodes );
				self::assertSame( 1, $reason_nodes->length );
				$reason_node = $reason_nodes->item( 0 );
				self::assertInstanceOf( \DOMElement::class, $reason_node );
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes this platform-owned property.
				self::assertStringContainsString( $expected_text, (string) $reason_node->textContent );

				// The referenced reason must be visible (not screen-reader-only, not hidden, and not inside a closed disclosure).
				$cursor = $reason_node;
				while ( $cursor instanceof \DOMElement ) {
					$classes = preg_split( '/\s+/', trim( $cursor->getAttribute( 'class' ) ) );
					self::assertNotContains( 'screen-reader-text', is_array( $classes ) ? $classes : array() );
					self::assertFalse( $cursor->hasAttribute( 'hidden' ) );
					// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes this platform-owned property.
					if ( 'details' === strtolower( $cursor->tagName ) ) {
						self::assertTrue( $cursor->hasAttribute( 'open' ) );
					}
					// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes this platform-owned property.
					$parent = $cursor->parentNode;
					$cursor = $parent instanceof \DOMElement ? $parent : null;
				}

				// Screen-reader-only elements must not duplicate the visible disabled reason text.
				$sr_nodes = $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " screen-reader-text ")]' );
				self::assertInstanceOf( \DOMNodeList::class, $sr_nodes );
				foreach ( $sr_nodes as $sr_node ) {
					if ( $sr_node instanceof \DOMNode ) {
						// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes this platform-owned property.
						self::assertStringNotContainsString( $expected_text, (string) $sr_node->textContent );
					}
				}
			},
			file_mods_allowed: true,
			capabilities: array(
				'manage_options'   => true,
				'activate_plugins' => true,
			)
		);
	}

	public function test_repository_webhook_panel_names_active_secret_with_edit_controls_and_respects_boundaries(): void {
		$owner_secret_id = 'wh_' . str_repeat( '1', 24 );
		$repo_secret_id  = 'wh_' . str_repeat( '2', 24 );
		$package         = array( $this->branch_package( 'cred_1' ) );
		$creds           = array( 'cred_1' => self::credential( 'cred_1', 'Primary token' ) );
		$owner_secret    = self::secret_profile( 'Shared org hook', 'owner', 'owner', null, origin: 'manual' );

		// 1. last_verified_secret_id picks the verifying owner secret over a repository secret and renders Edit secret for manual secrets.
		$controls     = $this->controls(
			state_rows: self::state_row( last_verified_at: self::VERIFIED_AT, last_verified_secret_id: $owner_secret_id ),
			plugins: $package,
			credentials: $creds,
			webhook_profiles: array(
				$owner_secret_id => $owner_secret,
				$repo_secret_id  => self::secret_profile( 'Repo hook', origin: 'manual' ),
			)
		);
		$manual_html  = $this->render_setup( $controls, has_webhook_settings: true );
		$manual_xpath = $this->xpath( $manual_html );
		self::assertSame( 'Shared org hook', trim( (string) $manual_xpath->evaluate( 'string(//*[@data-ran-booster-repository-webhook-secret]//strong)' ) ) );
		self::assertStringContainsString( 'Owner · owner', (string) $manual_xpath->evaluate( 'string(//*[@data-ran-booster-repository-webhook-secret])' ) );
		self::assertSame(
			1.0,
			$manual_xpath->evaluate( 'count(//*[@data-ran-booster-repository-webhook-secret]//a[@data-modal="webhook" and @data-id="' . $owner_secret_id . '" and @data-label="Shared org hook" and @data-scope="owner" and @data-target="owner" and @data-webhook-in-use="1" and normalize-space(.)="Edit secret"])' )
		);
		self::assertStringContainsString(
			self::RETURN_URL . '&edit_webhook_secret=' . $owner_secret_id . '#ran-booster-webhook-editor',
			(string) $manual_xpath->evaluate( 'string(//*[@data-ran-booster-repository-webhook-secret]//a[@data-modal="webhook"]/@href)' )
		);
		self::assertStringContainsString( 'Manage webhook secrets', $manual_html );

		// 2. Assisted (Booster-created) secret names the secret without Edit secret (#1684).
		$assisted_html = $this->render_setup(
			$this->controls(
				plugins: $package,
				credentials: $creds,
				webhook_profiles: array( $repo_secret_id => self::secret_profile( 'Booster hook', origin: 'assisted' ) )
			),
			has_webhook_settings: true
		);
		self::assertStringContainsString( 'Booster hook', $assisted_html );
		self::assertStringContainsString( 'Repository · owner/repo', $assisted_html );
		self::assertStringNotContainsString( 'Edit secret', $assisted_html );

		// 3. Constant/immutable secret shows configuration-managed label without Edit secret.
		$constant_html = $this->render_setup(
			$this->controls(
				plugins: $package,
				credentials: $creds,
				webhook_profiles: array( 'constant_secret' => self::secret_profile( 'Env hook', source: 'constant', immutable: true, origin: 'manual' ) )
			),
			has_webhook_settings: true
		);
		self::assertStringContainsString( 'Env hook', $constant_html );
		self::assertStringContainsString( 'Managed by deployment configuration', $constant_html );
		self::assertStringNotContainsString( 'Edit secret', $constant_html );

		// 4. Provider without signing-secret settings hides both Edit secret and Manage webhook secrets (#1153).
		$no_settings_html = $this->render_setup( $controls, has_webhook_settings: false );
		self::assertStringContainsString( 'Shared org hook', $no_settings_html );
		self::assertStringNotContainsString( 'Edit secret', $no_settings_html );
		self::assertStringNotContainsString( 'Manage webhook secrets', $no_settings_html );

		// 5-6. Without activate_plugins (CredentialAuthority::held() === false), secret metadata/credential IDs stay hidden and actions stay disabled.
		$this->with_runtime_policy(
			function () use ( $controls, $creds, $owner_secret, $owner_secret_id, $repo_secret_id ): void {
				$no_authority_html = $this->render_setup( $controls, has_webhook_settings: true );
				self::assertStringNotContainsString( 'Shared org hook', $no_authority_html );
				self::assertStringNotContainsString( 'Repo manual hook', $no_authority_html );
				self::assertStringNotContainsString( 'Owner · owner', $no_authority_html );
				self::assertStringNotContainsString( 'Repository · owner/repo', $no_authority_html );
				self::assertStringNotContainsString( 'data-ran-booster-repository-webhook-secret', $no_authority_html );
				self::assertStringNotContainsString( 'Edit secret', $no_authority_html );
				self::assertStringNotContainsString( 'Primary token', $no_authority_html );
				self::assertStringNotContainsString( 'value="cred_1"', $no_authority_html );
				self::assertStringNotContainsString( $owner_secret_id, $no_authority_html );
				self::assertStringNotContainsString( $repo_secret_id, $no_authority_html );
				self::assertStringContainsString( 'Set up', $no_authority_html );
				self::assertStringContainsString( 'Signed delivery received', $no_authority_html );
				self::assertStringContainsString( 'You are not permitted to manage this repository webhook.', $no_authority_html );
				foreach ( array( 'upsert', 'validate', 'remove' ) as $operation ) {
					self::assertMatchesRegularExpression( '/name="repository_webhook_management_operation" value="' . $operation . '"[^>]*aria-disabled="true"/', $no_authority_html );
				}

				$cleanup_html = $this->render_setup(
					$this->controls(
						state_rows: self::state_row( last_verified_at: self::VERIFIED_AT, last_verified_secret_id: $owner_secret_id ),
						plugins: array( $this->release_package( 'cred_1', 'owner/one.php' ) ),
						credentials: $creds,
						webhook_profiles: array( $owner_secret_id => $owner_secret )
					),
					has_branch_consumer: false,
					has_webhook_settings: true
				);
				self::assertStringContainsString( 'name="booster_credential_id" value=""', $cleanup_html );
				self::assertStringNotContainsString( 'cred_1', $cleanup_html );
				self::assertStringContainsString( 'You are not permitted to manage this repository webhook.', $cleanup_html );
				self::assertMatchesRegularExpression( '/name="repository_webhook_management_operation" value="remove"[^>]*aria-disabled="true"/', $cleanup_html );
			},
			capabilities: array(
				'manage_options'   => true,
				'activate_plugins' => false,
			)
		);
	}

	private static function path_not_configured(): SecretsStorageUnavailable {
		return new SecretsStorageUnavailable(
			'The encrypted Booster secrets path is not configured.',
			SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED
		);
	}

	private static function setup_available(): SecretsStorageProvisioningResult {
		return SecretsStorageProvisioningResult::setup_available( self::STORE_PATH );
	}

	/** @return array<string, CredentialProfile> */
	private static function constant_credentials(): array {
		return array(
			SecretsFile::CONSTANT_PROFILE => self::credential( SecretsFile::CONSTANT_PROFILE, 'Env token', 'constant', true ),
		);
	}

	/** @return array<string, array<string, mixed>> */
	private static function state_row(
		?string $last_verified_at = null,
		?string $last_verified_secret_id = null,
		?string $created_secret_id = null,
		?int $created_secret_revision = null
	): array {
		return array(
			'gh:101' => array(
				'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
				'last_verified_at'        => $last_verified_at,
				'last_verified_secret_id' => $last_verified_secret_id,
				'created_secret_id'       => $created_secret_id,
				'created_secret_revision' => $created_secret_revision,
			),
		);
	}

	/**
	 * @param 'file'|'constant' $source
	 * @return CredentialProfile
	 */
	private static function credential( string $id, string $label, string $source = 'file', bool $immutable = false ): array {
		return array(
			'id'            => $id,
			'provider'      => 'gh',
			'label'         => $label,
			'kind'          => 'fine_grained',
			'configuration' => array(),
			'source'        => $source,
			'immutable'     => $immutable,
			'configured'    => true,
			'self_destruct' => false,
			'destroy_on'    => null,
		);
	}

	/** @return array<string, mixed> */
	private static function secret_profile(
		string $label,
		string $scope = 'repository',
		string $target = 'owner/repo',
		?string $authority_id = '101',
		string $source = 'file',
		bool $immutable = false,
		?string $origin = null
	): array {
		$profile = array(
			'label'      => $label,
			'scope'      => $scope,
			'target'     => $target,
			'source'     => $source,
			'immutable'  => $immutable,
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

	/** @return array<string, string> */
	private static function result_query(
		string $result,
		string $operation,
		string $state,
		string $ping = '',
		string $ping_state = '',
		string $since = ''
	): array {
		$action = WebhookManagementController::result_nonce_action( 'gh', '101', $result, $operation, $state, $ping, $ping_state, $since );
		$query  = array(
			'webhook_management_result'         => $result,
			'webhook_management_operation'      => $operation,
			'webhook_management_state'          => $state,
			'webhook_management_provider'       => 'gh',
			'webhook_management_repository'     => '101',
			'_ran_booster_webhook_result_nonce' => 'nonce-for-' . hash( 'sha256', $action ),
		);
		if ( '' !== $ping ) {
			$query['webhook_management_ping'] = $ping;
		}
		if ( '' !== $ping_state ) {
			$query['webhook_management_ping_state'] = $ping_state;
		}
		if ( '' !== $since ) {
			$query['webhook_management_since'] = $since;
		}

		return $query;
	}

	/** @param list<string> $needles */
	private static function assert_contains_all( array $needles, string $haystack ): void {
		foreach ( $needles as $needle ) {
			self::assertStringContainsString( $needle, $haystack );
		}
	}

	/** @param list<string> $needles */
	private static function assert_not_contains_all( array $needles, string $haystack ): void {
		foreach ( $needles as $needle ) {
			self::assertStringNotContainsString( $needle, $haystack );
		}
	}

	/**
	 * @param array<array-key, mixed> $row
	 * @return array{html: string, webhooks_url: ?string}
	 */
	private function render_setup_result(
		RepositoryWebhookManagementControls $controls,
		bool $has_branch_consumer = true,
		array $row = array(),
		string $manual_setup_html = '',
		?bool $has_webhook_settings = null,
		string $provider_code = 'gh',
		string $return_url = self::RETURN_URL
	): array {
		ob_start();
		$webhooks_url = $controls->render_repository_webhook_setup(
			$provider_code,
			'101',
			$return_url,
			$has_branch_consumer,
			'owner/repo',
			$row,
			$manual_setup_html,
			$has_webhook_settings
		);

		return array(
			'html'         => (string) ob_get_clean(),
			'webhooks_url' => $webhooks_url,
		);
	}

	/** @param array<array-key, mixed> $row */
	private function render_setup( RepositoryWebhookManagementControls $controls, bool $has_branch_consumer = true, array $row = array(), string $manual_setup_html = '', ?bool $has_webhook_settings = null, string $provider_code = 'gh', string $return_url = self::RETURN_URL ): string {
		return $this->render_setup_result( $controls, $has_branch_consumer, $row, $manual_setup_html, $has_webhook_settings, $provider_code, $return_url )['html'];
	}

	/** @param array<string, bool>|null $capabilities */
	private function with_runtime_policy(
		callable $callback,
		?bool $file_mods_allowed = null,
		?array $capabilities = null
	): void {
		$has_file_mods = array_key_exists( 'ran_booster_package_mutation_guard_file_mods', $GLOBALS );
		$old_file_mods = $GLOBALS['ran_booster_package_mutation_guard_file_mods'] ?? null;
		$has_diag      = array_key_exists( 'ran_booster_diagnostic_policy_allowed', $GLOBALS );
		$old_diag      = $GLOBALS['ran_booster_diagnostic_policy_allowed'] ?? null;
		$has_caps      = array_key_exists( 'ran_booster_test_capabilities', $GLOBALS );
		$old_caps      = $GLOBALS['ran_booster_test_capabilities'] ?? null;

		if ( null !== $file_mods_allowed ) {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $file_mods_allowed;
			$GLOBALS['ran_booster_diagnostic_policy_allowed']        = $file_mods_allowed;
		}
		if ( null !== $capabilities ) {
			$GLOBALS['ran_booster_test_capabilities'] = $capabilities;
		}
		try {
			$callback();
		} finally {
			if ( $has_file_mods ) {
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $old_file_mods;
			} else {
				unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
			}
			if ( $has_diag ) {
				$GLOBALS['ran_booster_diagnostic_policy_allowed'] = $old_diag;
			} else {
				unset( $GLOBALS['ran_booster_diagnostic_policy_allowed'] );
			}
			if ( $has_caps ) {
				$GLOBALS['ran_booster_test_capabilities'] = $old_caps;
			} else {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			}
		}
	}

	private function xpath( string $html ): \DOMXPath {
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );

		return new \DOMXPath( $document );
	}

	private function assert_all_buttons_blocked_by_site_notice( string $html, string $context = '' ): void {
		$xpath = $this->xpath( $html );
		foreach ( self::ALL_FOUR_BUTTONS as $label ) {
			$message = '' !== $context ? $context . ': ' . $label : $label;
			$this->assert_button_state( $xpath, $label, true, self::SITE_NOTICE_ID, $message );
		}
	}

	private function assert_button_state(
		\DOMXPath $xpath,
		string $label,
		bool $disabled,
		?string $described_by_id = null,
		string $message = ''
	): \DOMElement {
		$button = $this->find_button( $xpath, $label, $message );
		self::assertSame( $disabled, $button->hasAttribute( 'disabled' ), $message );
		self::assertSame( $disabled ? 'true' : 'false', $button->getAttribute( 'aria-disabled' ), $message );
		if ( null !== $described_by_id ) {
			$described = preg_split( '/\s+/', trim( $button->getAttribute( 'aria-describedby' ) ) );
			self::assertContains( $described_by_id, is_array( $described ) ? $described : array(), $message );
		}

		return $button;
	}

	private function find_button( \DOMXPath $xpath, string $label, string $message = '' ): \DOMElement {
		$buttons = $xpath->query( '//button[normalize-space(.)="' . $label . '"]' );
		self::assertInstanceOf( \DOMNodeList::class, $buttons, $message );
		self::assertSame( 1, $buttons->length, '' !== $message ? $message : 'Expected button: ' . $label );
		$button = $buttons->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $button, $message );

		return $button;
	}

	/**
	 * @param array<string, array<string, mixed>> $state_rows
	 * @param list<Package>                       $plugins
	 * @param array<string, CredentialProfile>    $credentials
	 * @param array<string, array<string, mixed>> $webhook_profiles
	 */
	private function controls(
		?ProviderRegistry $registry = null,
		array $state_rows = array(),
		array $plugins = array(),
		array $credentials = array(),
		array $webhook_profiles = array(),
		string $callback_url = 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
		bool $database_ready = true,
		bool $storage_ready = true,
		bool $packages_readable = true,
		?SecretsStorageUnavailable $storage_failure = null,
		?SecretsStorageProvisioningResult $provisioning_status = null,
		bool $register = true
	): RepositoryWebhookManagementControls {
		$registry  ??= new ProviderRegistry( array( new CompleteWebhookManagementCapabilityProvider( 'gh', 'GitHub' ) ) );
		$plugin_repo = $this->createMock( PluginRepository::class );
		if ( $packages_readable ) {
			$plugin_repo->method( 'all_deployment_plugins' )->willReturn( $plugins );
		} else {
			$plugin_repo->method( 'all_deployment_plugins' )->willThrowException( new \RuntimeException( 'Packages unreadable.' ) );
		}
		$theme_repo = $this->createMock( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturn( array() );
		$database = $this->createMock( Database::class );
		if ( ! $database_ready ) {
			$database->method( 'require_ready' )->willThrowException( new \RuntimeException( 'Database unavailable.' ) );
		}
		$effective_failure = $storage_failure ?? ( $storage_ready ? null : new SecretsStorageUnavailable( 'Storage unavailable.' ) );
		$secrets           = new /** @phpstan-import-type CredentialProfile from SecretsFile */ class( $credentials, $webhook_profiles, $effective_failure ) extends SecretsFile {
			/**
			 * @param array<string, CredentialProfile>    $credentials
			 * @param array<string, array<string, mixed>> $webhook_profiles
			 */
			public function __construct(
				private readonly array $credentials,
				private readonly array $webhook_profiles,
				private readonly ?SecretsStorageUnavailable $storage_failure
			) {
				parent::__construct( '/unused/controls-secrets.php', array() );
			}

			public function assert_managed_storage_ready(): void {
				if ( null !== $this->storage_failure ) {
					throw $this->storage_failure;
				}
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Test double returns fixed credential profiles.
			public function credential_profiles( \RAN\RepositoryProvider\ProviderCode|string $provider ): array {
				return $this->credentials;
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Test double returns fixed webhook profiles.
			public function webhook_profiles( \RAN\RepositoryProvider\ProviderCode|string $provider ): array {
				return $this->webhook_profiles;
			}
		};

		$provisioner = null !== $provisioning_status
			? new class( $provisioning_status ) extends SecretsStorageProvisioner {
				public function __construct( private readonly SecretsStorageProvisioningResult $fixed_status ) {
					parent::__construct();
				}

				public function status(): SecretsStorageProvisioningResult {
					return $this->fixed_status;
				}
			}
			: null;

		$state = new WebhookStateStore(
			static fn (): bool => true,
			static fn (): array => array(
				'exists' => array() !== $state_rows,
				'value'  => $state_rows,
			)
		);

		$controls = new RepositoryWebhookManagementControls(
			new WebhookReadiness(
				$plugin_repo,
				$theme_repo,
				$secrets,
				$database,
				static fn (): bool => true,
				static fn (): string => $callback_url,
				secrets_storage: $provisioner
			),
			$state,
			$secrets,
			$this->createMock( AdminInteractionFacade::class ),
			$registry,
			dirname( __DIR__, 3 ) . '/',
			'https://example.test/wp-content/plugins/ran-booster/',
			new ManagedPackageWebhookAuthorityResolver( $plugin_repo, $theme_repo )
		);
		if ( $register ) {
			$controls->register();
		}

		return $controls;
	}

	private function branch_package( string $credential_id ): Package {
		return $this->package( 'owner/one.php', $credential_id, PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );
	}

	private function release_package( string $credential_id, string $identifier = 'owner/release.php' ): Package {
		return $this->package( $identifier, $credential_id, PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL );
	}

	private function package( string $identifier, string $credential_id, PackageSource $source, DeploymentPolicy $policy ): Package {
		$package = $this->createMock( Package::class );
		$package->method( 'get_identifier' )->willReturn( $identifier );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', 'owner/repo', '101', 'main', '' !== $credential_id, '' === $credential_id ? null : $credential_id ) );
		$package->method( 'get_provider_repository_id' )->willReturn( '101' );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_deployment_policy' )->willReturn( $policy );
		$package->method( 'get_credential_id' )->willReturn( $credential_id );

		return $package;
	}
}
