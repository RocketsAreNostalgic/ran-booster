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
use RAN\Admin\WebhookManagement\WebhookStateStore;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\CompleteWebhookManagementCapabilityProvider;
use RAN\Tests\Support\UnnormalizedWebhookManagementCapabilityProvider;

require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';

final class RepositoryWebhookManagementControlsTest extends TestCase {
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
		$registry = new ProviderRegistry( array( new CompleteWebhookManagementCapabilityProvider( 'bb', 'Bitbucket' ) ) );
		$controls = $this->controls( $registry );
		$controls->register();

		self::assertTrue( $controls->supports_provider( 'bb' ) );
		self::assertTrue( $controls->has_management_capability( 'bb' ) );
		self::assertFalse( $controls->supports_provider( 'gh' ) );
		self::assertArrayHasKey( 'ran_booster_documentation_sections_after_provider_bb', $GLOBALS['ran_booster_repository_webhook_management_filters'] );
		self::assertArrayHasKey( 'admin_post_' . WebhookManagementController::ADMIN_POST_ACTION, $GLOBALS['ran_booster_repository_webhook_management_actions'] );
		self::assertArrayHasKey( 'wp_ajax_' . WebhookManagementController::DELIVERY_STATUS_ACTION, $GLOBALS['ran_booster_repository_webhook_management_actions'] );
	}

	public function test_lifecycle_without_normalizer_is_not_admitted_for_management(): void {
		$registry = new ProviderRegistry( array( new UnnormalizedWebhookManagementCapabilityProvider( 'gl', 'GitLab' ) ) );
		$controls = $this->controls( $registry );
		$controls->register();

		self::assertFalse( $controls->supports_provider( 'gl' ) );
		self::assertTrue( $controls->has_management_capability( 'gl' ) );
	}

	public function test_panel_renders_preselected_credential_aria_hint_and_three_buttons_without_required_on_secret(): void {
		$secret_id = 'wh_' . str_repeat( 'a', 24 );
		$registry  = new ProviderRegistry( array( new CompleteWebhookManagementCapabilityProvider( 'gh', 'GitHub' ) ) );
		$controls  = $this->controls(
			$registry,
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => null,
					'last_verified_secret_id' => null,
					'created_secret_id'       => $secret_id,
					'created_secret_revision' => 1,
				),
			),
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_1' ) ),
			array(
				'cred_1' => array(
					'id'        => 'cred_1',
					'label'     => 'Primary token',
					'kind'      => 'fine_grained',
					'source'    => 'file',
					'immutable' => false,
				),
			),
			array(
				$secret_id => array(
					'label'        => 'Repository secret',
					'scope'        => 'repository',
					'target'       => 'owner/repo',
					'authority_id' => '101',
					'source'       => 'file',
					'immutable'    => false,
					'configured'   => true,
				),
			)
		);
		$controls->register();

		ob_start();
		$webhooks_url = $controls->render_repository_webhook_setup(
			'gh',
			'101',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101',
			true,
			'owner/repo'
		);
		$html         = (string) ob_get_clean();
		self::assertSame( 'https://fixture-provider.example.test/owner%2Frepo/settings/hooks', $webhooks_url );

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
		// #733 + #1418: 3 start-aligned action buttons plus end-aligned Manual setup; no formnovalidate so credential stays required across all 3 actions.
		self::assertStringContainsString( 'value="upsert"', $html );
		self::assertStringContainsString( 'value="validate"', $html );
		self::assertStringContainsString( 'value="remove"', $html );
		self::assertStringContainsString( 'data-ran-booster-manual-setup-open', $html );
		self::assertStringContainsString( '>Manual setup</button>', $html );
		self::assertStringNotContainsString( 'formnovalidate', $html );
		self::assertStringNotContainsString( 'validate_ping_nonce', $html );
		// #1418: Push-to-Deploy card opens with heading + state badge over full-width rule and one delivery state line (never "Working.").
		self::assertStringContainsString( 'id="ran-booster-repository-webhook-heading">Push-to-Deploy</h3>', $html );
		self::assertStringContainsString( 'No signed delivery recorded yet. Set up or Validate to test delivery.', $html );
		self::assertStringNotContainsString( 'Working.', $html );
		self::assertStringNotContainsString( 'ran-booster-repository-webhook-lifecycle', $html );
		self::assertStringNotContainsString( 'data-ran-booster-ui-disclosure="repository-webhook-setup"', $html );
	}

	public function test_push_to_deploy_card_shows_verified_state_line_and_active_badge_and_handles_inactive_or_incomplete_provider(): void {
		$secret_id = 'wh_' . str_repeat( 'b', 24 );
		$registry  = new ProviderRegistry( array( new CompleteWebhookManagementCapabilityProvider( 'gh', 'GitHub' ) ) );
		$controls  = $this->controls(
			$registry,
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-09-05T12:00:05Z',
					'last_verified_secret_id' => $secret_id,
					'created_secret_id'       => null,
					'created_secret_revision' => null,
				),
			),
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_1' ) ),
			array(
				'cred_1' => array(
					'id'    => 'cred_1',
					'label' => 'Primary token',
				),
			),
			array(
				$secret_id => array(
					'label'        => 'Repository secret',
					'scope'        => 'repository',
					'target'       => 'owner/repo',
					'authority_id' => '101',
					'source'       => 'file',
					'immutable'    => false,
					'configured'   => true,
				),
			)
		);
		$controls->register();

		ob_start();
		$controls->render_repository_webhook_setup(
			'gh',
			'101',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101',
			true,
			'owner/repo',
			array(),
			'<div data-ran-booster-manual-setup-content>Manual steps</div>'
		);
		$active_html = (string) ob_get_clean();

		self::assertStringContainsString( '>Active</span>', $active_html );
		self::assertStringContainsString( 'Signed delivery received; last verified on <time datetime="2026-09-05T12:00:05Z">2026-09-05T12:00:05Z</time>.', $active_html );
		self::assertStringContainsString( 'data-ran-booster-manual-setup-source', $active_html );
		self::assertStringContainsString( 'hide-if-js', $active_html );
		self::assertMatchesRegularExpression( '/<button[^>]*class="[^"]*hide-if-no-js[^"]*"[^>]*data-ran-booster-manual-setup-open[^>]*aria-disabled="false"[^>]*>Manual setup<\/button>/', $active_html );

		// Release-only repository with no webhook or secret shows Not in use badge and muted line without selectors or buttons.
		$inactive_controls = $this->controls( $registry, array(), array(), array(), array() );
		$inactive_controls->register();
		ob_start();
		$inactive_controls->render_repository_webhook_setup(
			'gh',
			'101',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101',
			false,
			'owner/repo'
		);
		$inactive_html = (string) ob_get_clean();

		self::assertStringContainsString( '>Not in use</span>', $inactive_html );
		self::assertStringContainsString( 'Every package here uses Releases, so pushes aren’t used and no webhook is needed.', $inactive_html );
		self::assertStringNotContainsString( '<select', $inactive_html );
		self::assertStringNotContainsString( '>Manual setup</button>', $inactive_html );

		// Incomplete provider capability renders a single warning notice.
		$incomplete_controls = $this->controls(
			new ProviderRegistry( array( new UnnormalizedWebhookManagementCapabilityProvider( 'gl', 'GitLab' ) ) ),
			array(),
			array(),
			array(),
			array()
		);
		$incomplete_controls->register();
		ob_start();
		$incomplete_controls->render_repository_webhook_setup(
			'gl',
			'101',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gl&panel=repositories&repository=101',
			true,
			'owner/repo'
		);
		$unchecked_html = (string) ob_get_clean();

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
		$registry = new ProviderRegistry( array( new CompleteWebhookManagementCapabilityProvider( 'gh', 'GitHub' ) ) );
		$controls = $this->controls(
			$registry,
			array(),
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_1' ) ),
			array(
				'cred_1' => array(
					'id'    => 'cred_1',
					'label' => 'Primary token',
				),
			),
			array(),
			$callback_url,
			$database_ready,
			$storage_ready,
			$packages_readable
		);
		$controls->register();

		ob_start();
		$controls->render_repository_webhook_setup(
			'gh',
			'101',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101',
			true,
			'owner/repo',
			array(),
			'<div data-ran-booster-manual-setup-content>Manual steps</div>'
		);
		$html = (string) ob_get_clean();

		self::assertSame( 1, substr_count( $html, 'id="ran-booster-repository-webhook-site-notice"' ) );
		self::assertStringContainsString( 'data-ran-booster-ui-notice-intent="info"', $html );
		self::assertStringContainsString( $expected_reason, $html );
		self::assertStringNotContainsString( 'data-ran-booster-repository-webhook-state', $html );
		self::assertStringNotContainsString( 'No signed delivery recorded yet.', $html );
		self::assertStringNotContainsString( 'data-ran-booster-manual-setup-source', $html );

		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		foreach ( array( 'Set up', 'Validate', 'Remove', 'Manual setup' ) as $label ) {
			$buttons = $xpath->query( '//button[normalize-space(.)="' . $label . '"]' );
			self::assertInstanceOf( \DOMNodeList::class, $buttons );
			self::assertSame( 1, $buttons->length, 'Expected button: ' . $label );
			$button = $buttons->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $button );
			self::assertTrue( $button->hasAttribute( 'disabled' ), $label . ' must be disabled.' );
			self::assertSame( 'true', $button->getAttribute( 'aria-disabled' ), $label . ' must set aria-disabled="true".' );
			$described_raw = preg_split( '/\s+/', trim( $button->getAttribute( 'aria-describedby' ) ) );
			$described_by  = is_array( $described_raw ) ? $described_raw : array();
			self::assertContains( 'ran-booster-repository-webhook-site-notice', $described_by, $label . ' must reference the site info notice.' );
		}
	}

	public function test_delivery_status_ajax_endpoint_verifies_nonce_and_reports_state(): void {
		$since    = '2026-09-05T12:00:00Z';
		$registry = new ProviderRegistry( array( new CompleteWebhookManagementCapabilityProvider( 'gh', 'GitHub' ) ) );
		$controls = $this->controls(
			$registry,
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-09-05T12:00:05Z',
					'last_verified_secret_id' => null,
					'created_secret_id'       => null,
					'created_secret_revision' => null,
				),
			)
		);
		$controls->register();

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

	public function test_redirect_delivered_panel_notices_carry_role_tabindex_feedback_key_and_two_line_validate_markup(): void {
		$registry = new ProviderRegistry( array( new CompleteWebhookManagementCapabilityProvider( 'gh', 'GitHub' ) ) );
		$controls = $this->controls(
			$registry,
			array(),
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_1' ) ),
			array(
				'cred_1' => array(
					'id'        => 'cred_1',
					'label'     => 'Primary token',
					'kind'      => 'fine_grained',
					'source'    => 'file',
					'immutable' => false,
				),
			)
		);
		$controls->register();

		// Failed Validate: polite role="status" with aria-live="off" so JS is the single announcer, plus tabindex="-1", feedback key, concise summary, and two labelled <p> lines.
		$fail_action = WebhookManagementController::result_nonce_action( 'gh', '101', 'permission_denied', 'validate', 'failed', 'skipped' );
		$_GET        = array(
			'webhook_management_result'         => 'permission_denied',
			'webhook_management_operation'      => 'validate',
			'webhook_management_state'          => 'failed',
			'webhook_management_ping'           => 'skipped',
			'webhook_management_provider'       => 'gh',
			'webhook_management_repository'     => '101',
			'_ran_booster_webhook_result_nonce' => 'nonce-for-' . hash( 'sha256', $fail_action ),
		);
		ob_start();
		$controls->render_repository_webhook_setup( 'gh', '101', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101', true, 'owner/repo' );
		$fail_html = (string) ob_get_clean();

		// The managed card keeps both heading ids that Used by and the secret-change notice link to.
		self::assertMatchesRegularExpression( '/<h3[^>]*\bid="ran-booster-repository-webhook-heading"/', $fail_html );
		self::assertMatchesRegularExpression( '/\bid="ran-booster-repository-webhook-automation-heading"/', $fail_html );
		self::assertStringContainsString( 'role="status"', $fail_html );
		self::assertStringContainsString( 'aria-live="off"', $fail_html );
		self::assertStringNotContainsString( 'role="alert"', $fail_html );
		self::assertStringContainsString( 'tabindex="-1"', $fail_html );
		self::assertStringContainsString( 'data-feedback-key="webhook_management_permission_denied"', $fail_html );
		self::assertStringContainsString( 'data-feedback-summary="The selected credential cannot manage webhooks on this repository. Nothing was changed."', $fail_html );
		self::assertStringContainsString( 'data-ran-booster-webhook-result="validate"', $fail_html );
		self::assertStringContainsString( '<p><strong>Settings:</strong> The selected credential cannot manage webhooks on this repository. Nothing was changed.</p>', $fail_html );
		self::assertStringContainsString( '<p><strong>Ping:</strong> Skipped because the settings were not confirmed.</p>', $fail_html );

		// Failed non-Validate (remove): role="alert" with aria-live="off" so JS announces assertively once without native double-speech.
		$remove_fail_action = WebhookManagementController::result_nonce_action( 'gh', '101', 'remove_outcome_unknown', 'remove', 'ambiguous' );
		$_GET               = array(
			'webhook_management_result'         => 'remove_outcome_unknown',
			'webhook_management_operation'      => 'remove',
			'webhook_management_state'          => 'ambiguous',
			'webhook_management_provider'       => 'gh',
			'webhook_management_repository'     => '101',
			'_ran_booster_webhook_result_nonce' => 'nonce-for-' . hash( 'sha256', $remove_fail_action ),
		);
		ob_start();
		$controls->render_repository_webhook_setup( 'gh', '101', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101', true, 'owner/repo' );
		$remove_fail_html = (string) ob_get_clean();

		self::assertStringContainsString( 'role="alert"', $remove_fail_html );
		self::assertStringContainsString( 'aria-live="off"', $remove_fail_html );

		// Settled non-error (removed): role="status", aria-live="off", tabindex="-1", feedback key and summary.
		$removed_action = WebhookManagementController::result_nonce_action( 'gh', '101', 'removed', 'remove', 'succeeded' );
		$_GET           = array(
			'webhook_management_result'         => 'removed',
			'webhook_management_operation'      => 'remove',
			'webhook_management_state'          => 'succeeded',
			'webhook_management_provider'       => 'gh',
			'webhook_management_repository'     => '101',
			'_ran_booster_webhook_result_nonce' => 'nonce-for-' . hash( 'sha256', $removed_action ),
		);
		ob_start();
		$controls->render_repository_webhook_setup( 'gh', '101', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101', true, 'owner/repo' );
		$removed_html = (string) ob_get_clean();

		self::assertStringContainsString( 'role="status"', $removed_html );
		self::assertStringContainsString( 'aria-live="off"', $removed_html );
		self::assertStringContainsString( 'tabindex="-1"', $removed_html );
		self::assertStringContainsString( 'data-feedback-key="webhook_management_removed"', $removed_html );
		self::assertStringContainsString( 'data-feedback-summary="Webhook removed from GitHub."', $removed_html );
		self::assertStringContainsString( 'data-ran-booster-webhook-result="remove"', $removed_html );
		self::assertMatchesRegularExpression( '~<div class="notice notice-success inline ran-booster-repository-webhook-management__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-success"[^>]*data-ran-booster-webhook-result="remove">\s*<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Webhook removed</div>\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>Webhook removed from GitHub\.</p>\s*</div>\s*<svg class="ran-wp-ui-notice__icon"~', $removed_html );
		self::assertStringNotContainsString( '<p><strong>Webhook removed</strong></p>', $removed_html );

		// Listening Validate notice: no premature data-feedback-key, carries concise summary for timeout pointer.
		$since         = '2026-09-05T12:00:00Z';
		$listen_action = WebhookManagementController::result_nonce_action( 'gh', '101', 'configuration_confirmed', 'validate', 'succeeded', 'ping_requested', 'succeeded', $since );
		$_GET          = array(
			'webhook_management_result'         => 'configuration_confirmed',
			'webhook_management_operation'      => 'validate',
			'webhook_management_state'          => 'succeeded',
			'webhook_management_ping'           => 'ping_requested',
			'webhook_management_ping_state'     => 'succeeded',
			'webhook_management_since'          => $since,
			'webhook_management_provider'       => 'gh',
			'webhook_management_repository'     => '101',
			'_ran_booster_webhook_result_nonce' => 'nonce-for-' . hash( 'sha256', $listen_action ),
		);
		ob_start();
		$controls->render_repository_webhook_setup( 'gh', '101', 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101', true, 'owner/repo' );
		$listen_html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-webhook-listen=', $listen_html );
		self::assertStringNotContainsString( 'data-feedback-key=', $listen_html );
		self::assertStringContainsString( 'data-feedback-summary="Ping sent. Reload to check that it arrived."', $listen_html );
	}

	public function test_missing_credential_roundtrip_renders_validity_indicator_on_select_without_duplicate_notice(): void {
		$registry = new ProviderRegistry( array( new CompleteWebhookManagementCapabilityProvider( 'gh', 'GitHub' ) ) );
		$controls = $this->controls(
			$registry,
			array(),
			array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_1' ) ),
			array(
				'cred_1' => array(
					'id'        => 'cred_1',
					'label'     => 'Primary token',
					'kind'      => 'fine_grained',
					'source'    => 'file',
					'immutable' => false,
				),
			)
		);
		$controls->register();

		$invalid_action = WebhookManagementController::result_nonce_action( 'gh', '101', 'invalid_token', 'upsert', 'failed' );
		$_GET           = array(
			'webhook_management_result'         => 'invalid_token',
			'webhook_management_operation'      => 'upsert',
			'webhook_management_state'          => 'failed',
			'webhook_management_provider'       => 'gh',
			'webhook_management_repository'     => '101',
			'_ran_booster_webhook_result_nonce' => 'nonce-for-' . hash( 'sha256', $invalid_action ),
		);
		ob_start();
		$controls->render_repository_webhook_setup(
			'gh',
			'101',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101',
			true,
			'owner/repo'
		);
		$html = (string) ob_get_clean();

		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );

		$select_nodes = $xpath->query( '//select[@id="repository-webhook-management-saved-credential"]' );
		self::assertInstanceOf( \DOMNodeList::class, $select_nodes );
		$select = $select_nodes->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $select );
		self::assertSame( 'true', $select->getAttribute( 'aria-invalid' ) );
		self::assertTrue( $select->hasAttribute( 'autofocus' ) );
		self::assertSame(
			'repository-webhook-management-saved-credential-error repository-webhook-management-saved-credential-hint',
			$select->getAttribute( 'aria-describedby' )
		);
		self::assertSame( 0.0, $xpath->evaluate( 'count(//select[@id="repository-webhook-management-saved-credential"]/option[@value="cred_1" and @selected])' ) );

		$indicator_nodes = $xpath->query( '//p[@id="repository-webhook-management-saved-credential-error"]' );
		self::assertInstanceOf( \DOMNodeList::class, $indicator_nodes );
		$indicator = $indicator_nodes->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $indicator );
		self::assertFalse( $indicator->hasAttribute( 'hidden' ) );
		self::assertSame( 'ran-wp-ui-reset-p ran-wp-ui-validity-indicator is-invalid', $indicator->getAttribute( 'class' ) );
		self::assertSame( 'Select one saved credential, then try again.', trim( (string) $xpath->evaluate( 'string(//p[@id="repository-webhook-management-saved-credential-error"])' ) ) );
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[contains(@class,"ran-booster-repository-webhook-management__select-action")]/following-sibling::*[1][self::p and @id="repository-webhook-management-saved-credential-error"]/following-sibling::*[1][self::span and @id="repository-webhook-management-saved-credential-hint"])' )
		);
		self::assertStringNotContainsString( 'ran-booster-repository-webhook-management__result', $html );
	}

	public function test_webhook_section_notices_render_heading_in_notice_title_part(): void {
		$registry = new ProviderRegistry( array( new CompleteWebhookManagementCapabilityProvider( 'gh', 'GitHub' ) ) );
		$controls = $this->controls( $registry );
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
		$registry = new ProviderRegistry( array( new CompleteWebhookManagementCapabilityProvider( 'gh', 'GitHub' ) ) );
		$controls = $this->controls( $registry );
		$controls->register();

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

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_enqueue_admin_assets_follows_translated_wordpress_menu_hook_prefix(): void {
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_test_plugin_page_hookname'] = static fn ( string $slug, string $parent_page ): string => 'ran-booster' === $parent_page ? 'propulseur_page_' . $slug : 'admin_page_' . $slug;

		$registry = new ProviderRegistry( array( new CompleteWebhookManagementCapabilityProvider( 'gh', 'GitHub' ) ) );
		$controls = $this->controls( $registry );
		$controls->register();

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
		$registry = new ProviderRegistry( array( new CompleteWebhookManagementCapabilityProvider( 'gh', 'GitHub' ) ) );
		$package  = $this->release_package( 'owner/release.php', 'owner/repo', '101', 'cred_1' );
		$creds    = array(
			'cred_1' => array(
				'id'        => 'cred_1',
				'label'     => 'Primary token',
				'source'    => 'file',
				'immutable' => false,
			),
		);

		foreach ( array( 'https://example.com/wp-json/ran-booster/v1/webhooks/gh', 'http://localhost:10443/wp-json/ran-booster/v1/webhooks/gh' ) as $callback_url ) {
			$controls = $this->controls( $registry, array(), array( $package ), $creds, array(), $callback_url );
			$controls->register();

			ob_start();
			$returned_url = $controls->render_repository_webhook_setup(
				'gh',
				'101',
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101',
				false,
				'owner/repo',
				array( 'local_secret_coverage' => 'none' ),
				'<div data-ran-booster-manual-setup-content>Manual steps</div>'
			);
			$html         = (string) ob_get_clean();

			self::assertNull( $returned_url );
			self::assertStringContainsString( '<h3 id="ran-booster-repository-webhook-heading">Push-to-Deploy</h3>', $html );
			self::assertStringContainsString( '>Not in use</span>', $html );
			self::assertStringContainsString( 'Every package here uses Releases, so pushes aren’t used and no webhook is needed.', $html );
			self::assertStringNotContainsString( 'id="ran-booster-repository-webhook-site-notice"', $html );
			self::assertStringNotContainsString( 'Published-release packages ignore pushes', $html );
			self::assertStringNotContainsString( '<select', $html );
			self::assertStringNotContainsString( 'value="upsert"', $html );
			self::assertStringNotContainsString( 'value="validate"', $html );
			self::assertStringNotContainsString( 'value="remove"', $html );
			self::assertStringNotContainsString( '>Manual setup</button>', $html );
			self::assertStringNotContainsString( 'data-ran-booster-manual-setup-source', $html );
			self::assertStringNotContainsString( 'Manage repo webhooks on GitHub', $html );
			self::assertStringNotContainsString( 'ran-booster-card-footer', $html );
		}

		// Immediately after Remove redirects back to a now-clean Case 1 repository, show the signed removal notice.
		$removed_action = WebhookManagementController::result_nonce_action( 'gh', '101', 'removed', 'remove', 'succeeded' );
		$_GET           = array(
			'webhook_management_result'         => 'removed',
			'webhook_management_operation'      => 'remove',
			'webhook_management_state'          => 'succeeded',
			'webhook_management_provider'       => 'gh',
			'webhook_management_repository'     => '101',
			'_ran_booster_webhook_result_nonce' => 'nonce-for-' . hash( 'sha256', $removed_action ),
		);
		$controls       = $this->controls( $registry, array(), array( $package ), $creds, array() );
		$controls->register();
		ob_start();
		$controls->render_repository_webhook_setup(
			'gh',
			'101',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101',
			false,
			'owner/repo',
			array( 'local_secret_coverage' => 'none' )
		);
		$after_remove_html = (string) ob_get_clean();

		self::assertStringContainsString( 'Every package here uses Releases, so pushes aren’t used and no webhook is needed.', $after_remove_html );
		self::assertStringContainsString( 'Webhook removed from GitHub.', $after_remove_html );
		self::assertStringContainsString( 'data-ran-booster-webhook-result="remove"', $after_remove_html );
	}

	public function test_releases_only_case_2_cleanup_renders_notice_single_remove_and_provider_link_across_ready_blocked_and_credential_states(): void {
		$secret_id = 'wh_' . str_repeat( 'c', 24 );
		$registry  = new ProviderRegistry( array( new CompleteWebhookManagementCapabilityProvider( 'gh', 'GitHub' ) ) );
		$creds     = array(
			'cred_1' => array(
				'id'        => 'cred_1',
				'label'     => 'Primary token',
				'source'    => 'file',
				'immutable' => false,
			),
		);
		$profiles  = array(
			$secret_id => array(
				'label'        => 'Repository secret',
				'scope'        => 'repository',
				'target'       => 'owner/repo',
				'authority_id' => '101',
				'source'       => 'file',
				'immutable'    => false,
				'configured'   => true,
			),
		);
		$verified  = array(
			'gh:101' => array(
				'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
				'last_verified_at'        => '2026-09-05T12:00:05Z',
				'last_verified_secret_id' => $secret_id,
				'created_secret_id'       => null,
				'created_secret_revision' => null,
			),
		);

		$cleanup_triggers = array(
			'verified webhook only'    => array( $verified, array(), array( 'local_secret_coverage' => 'none' ) ),
			'repository secret only'   => array( array(), $profiles, array( 'local_secret_coverage' => 'repository' ) ),
			'shared owner secret only' => array(
				array(),
				array(
					$secret_id => array(
						'label'      => 'Owner secret',
						'scope'      => 'owner',
						'target'     => 'owner',
						'source'     => 'file',
						'immutable'  => false,
						'configured' => true,
					),
				),
				array( 'local_secret_coverage' => 'shared' ),
			),
		);

		foreach ( $cleanup_triggers as $label => list( $state_rows, $secret_profiles, $row ) ) {
			// Ready site with package-linked credential: Remove is enabled and submits the resolved credential_id.
			$controls = $this->controls(
				$registry,
				$state_rows,
				array( $this->release_package( 'owner/release.php', 'owner/repo', '101', 'cred_1' ) ),
				$creds,
				$secret_profiles
			);
			$controls->register();

			ob_start();
			$returned_url = $controls->render_repository_webhook_setup(
				'gh',
				'101',
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101',
				false,
				'owner/repo',
				$row,
				'<div data-ran-booster-manual-setup-content>Manual steps</div>'
			);
			$ready_html   = (string) ob_get_clean();

			self::assertSame( 'https://fixture-provider.example.test/owner%2Frepo/settings/hooks', $returned_url, $label );
			self::assertStringContainsString( '<h3 id="ran-booster-repository-webhook-heading">Push-to-Deploy</h3>', $ready_html, $label );
			self::assertStringContainsString( '>Not in use</span>', $ready_html, $label );
			self::assertStringContainsString( 'Published-release packages ignore pushes; no Branch package currently uses this repository webhook.', $ready_html, $label );
			self::assertStringContainsString( 'data-ran-booster-repository-webhook-cleanup-notice', $ready_html, $label );
			self::assertStringContainsString( 'href="https://fixture-provider.example.test/owner%2Frepo/settings/hooks" target="_blank" rel="noopener noreferrer">Manage repo webhooks on GitHub', $ready_html, $label );
			self::assertStringContainsString( '<span aria-hidden="true">↗</span><span class="screen-reader-text"> (opens in a new tab)</span>', $ready_html, $label );
			self::assertStringContainsString( '<input type="hidden" name="booster_credential_id" value="cred_1">', $ready_html, $label );
			self::assertStringContainsString( '<input type="hidden" name="ran_booster_confirmed" value="0" data-ran-booster-confirm-input>', $ready_html, $label );
			self::assertStringContainsString( 'data-confirm-intent="irreversible"', $ready_html, $label );
			self::assertStringNotContainsString( 'id="ran-booster-repository-webhook-site-notice"', $ready_html, $label );
			self::assertStringNotContainsString( '<select', $ready_html, $label );
			self::assertStringNotContainsString( 'value="upsert"', $ready_html, $label );
			self::assertStringNotContainsString( 'value="validate"', $ready_html, $label );
			self::assertStringNotContainsString( '>Manual setup</button>', $ready_html, $label );
			self::assertStringNotContainsString( 'data-ran-booster-manual-setup-source', $ready_html, $label );
			self::assertStringNotContainsString( 'ran-booster-card-footer', $ready_html, $label );

			$document = new \DOMDocument();
			$document->loadHTML( $ready_html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath       = new \DOMXPath( $document );
			$all_buttons = $xpath->query( '//button' );
			$buttons     = $xpath->query( '//button[normalize-space(.)="Remove"]' );
			self::assertInstanceOf( \DOMNodeList::class, $all_buttons );
			self::assertInstanceOf( \DOMNodeList::class, $buttons );
			self::assertSame( 1, $all_buttons->length, 'Expected exactly one button (Remove) for ' . $label );
			self::assertSame( 1, $buttons->length, 'Expected Remove button for ' . $label );
			$remove = $buttons->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $remove );
			self::assertFalse( $remove->hasAttribute( 'disabled' ), $label );
			self::assertSame( 'false', $remove->getAttribute( 'aria-disabled' ), $label );

			// Site-blocked HTTP site: keeps cleanup info notice AND renders site info notice linked by disabled Remove button.
			$blocked_controls = $this->controls(
				$registry,
				$state_rows,
				array( $this->release_package( 'owner/release.php', 'owner/repo', '101', 'cred_1' ) ),
				$creds,
				$secret_profiles,
				'http://localhost:10443/wp-json/ran-booster/v1/webhooks/gh'
			);
			$blocked_controls->register();
			ob_start();
			$blocked_controls->render_repository_webhook_setup(
				'gh',
				'101',
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101',
				false,
				'owner/repo',
				$row
			);
			$blocked_html = (string) ob_get_clean();

			self::assertStringContainsString( 'Published-release packages ignore pushes; no Branch package currently uses this repository webhook.', $blocked_html, $label );
			self::assertSame( 1, substr_count( $blocked_html, 'id="ran-booster-repository-webhook-site-notice"' ), $label );
			self::assertStringContainsString( 'public HTTPS URL', $blocked_html, $label );
			self::assertStringContainsString( 'Manage repo webhooks on GitHub', $blocked_html, $label );
			self::assertStringNotContainsString( '<select', $blocked_html, $label );
			self::assertStringNotContainsString( 'value="upsert"', $blocked_html, $label );
			self::assertStringNotContainsString( 'value="validate"', $blocked_html, $label );
			self::assertStringNotContainsString( '>Manual setup</button>', $blocked_html, $label );

			$blocked_doc = new \DOMDocument();
			$blocked_doc->loadHTML( $blocked_html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$blocked_xpath   = new \DOMXPath( $blocked_doc );
			$blocked_buttons = $blocked_xpath->query( '//button[normalize-space(.)="Remove"]' );
			self::assertInstanceOf( \DOMNodeList::class, $blocked_buttons );
			self::assertSame( 1, $blocked_buttons->length, $label );
			$blocked_remove = $blocked_buttons->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $blocked_remove );
			self::assertTrue( $blocked_remove->hasAttribute( 'disabled' ), $label );
			self::assertSame( 'true', $blocked_remove->getAttribute( 'aria-disabled' ), $label );
			$described_raw = preg_split( '/\s+/', trim( $blocked_remove->getAttribute( 'aria-describedby' ) ) );
			$described_by  = is_array( $described_raw ) ? $described_raw : array();
			self::assertContains( 'ran-booster-repository-webhook-site-notice', $described_by, $label );
		}

		// Public release package with a single saved provider credential resolves that credential and enables Remove.
		$single_cred_controls = $this->controls(
			$registry,
			$verified,
			array( $this->release_package( 'owner/release.php', 'owner/repo', '101', '' ) ),
			$creds,
			$profiles
		);
		$single_cred_controls->register();
		ob_start();
		$single_cred_controls->render_repository_webhook_setup(
			'gh',
			'101',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101',
			false,
			'owner/repo'
		);
		$single_cred_html = (string) ob_get_clean();
		self::assertStringContainsString( '<input type="hidden" name="booster_credential_id" value="cred_1">', $single_cred_html );
		self::assertStringContainsString( 'aria-disabled="false">Remove</button>', $single_cred_html );

		// No saved credential or multiple ambiguous credentials on a public release repo disables Remove with an aria-describedby reason.
		$no_cred_controls = $this->controls(
			$registry,
			$verified,
			array( $this->release_package( 'owner/release.php', 'owner/repo', '101', '' ) ),
			array(),
			$profiles
		);
		$no_cred_controls->register();
		ob_start();
		$no_cred_controls->render_repository_webhook_setup(
			'gh',
			'101',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101',
			false,
			'owner/repo'
		);
		$no_cred_html = (string) ob_get_clean();
		self::assertStringContainsString( 'aria-describedby="repository-webhook-management-description-remove repository-webhook-management-disabled-reason-remove"', $no_cred_html );
		self::assertStringContainsString( 'aria-disabled="true">Remove</button>', $no_cred_html );
		self::assertStringContainsString( 'No saved credential is available to remove this webhook here.', $no_cred_html );

		$ambiguous_cred_controls = $this->controls(
			$registry,
			$verified,
			array( $this->release_package( 'owner/release.php', 'owner/repo', '101', '' ) ),
			$creds + array(
				'cred_2' => array(
					'id'        => 'cred_2',
					'label'     => 'Secondary token',
					'source'    => 'file',
					'immutable' => false,
				),
			),
			$profiles
		);
		$ambiguous_cred_controls->register();
		ob_start();
		$ambiguous_cred_controls->render_repository_webhook_setup(
			'gh',
			'101',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101',
			false,
			'owner/repo'
		);
		$ambiguous_cred_html = (string) ob_get_clean();
		self::assertStringContainsString( 'aria-describedby="repository-webhook-management-description-remove repository-webhook-management-disabled-reason-remove"', $ambiguous_cred_html );
		self::assertStringContainsString( 'aria-disabled="true">Remove</button>', $ambiguous_cred_html );
		self::assertStringContainsString( 'Multiple saved credentials exist for GitHub.', $ambiguous_cred_html );
	}

	/**
	 * @param array<string, array<string, mixed>> $state_rows
	 * @param list<Package>                       $plugins
	 * @param array<string, array<string, mixed>> $credentials
	 * @param array<string, array<string, mixed>> $webhook_profiles
	 */
	private function controls(
		ProviderRegistry $registry,
		array $state_rows = array(),
		array $plugins = array(),
		array $credentials = array(),
		array $webhook_profiles = array(),
		string $callback_url = 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
		bool $database_ready = true,
		bool $storage_ready = true,
		bool $packages_readable = true
	): RepositoryWebhookManagementControls {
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
		$secrets = new class( $credentials, $webhook_profiles, $storage_ready ) extends SecretsFile {
			/**
			 * @param array<string, array<string, mixed>> $credentials
			 * @param array<string, array<string, mixed>> $webhook_profiles
			 */
			public function __construct(
				private readonly array $credentials,
				private readonly array $webhook_profiles,
				private readonly bool $storage_ready
			) {
				parent::__construct( '/unused/controls-secrets.php', array() );
			}

			public function assert_managed_storage_ready(): void {
				if ( ! $this->storage_ready ) {
					throw new SecretsStorageUnavailable( 'Storage unavailable.' );
				}
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Test double returns fixed credential profiles.
			public function credential_profiles( \RAN\RepositoryProvider\ProviderCode|string $provider ): array {
				$profiles = array();
				foreach ( $this->credentials as $id => $entry ) {
					$profiles[ $id ] = array(
						'id'            => is_string( $entry['id'] ?? null ) ? $entry['id'] : $id,
						'provider'      => 'gh',
						'label'         => is_string( $entry['label'] ?? null ) ? $entry['label'] : $id,
						'kind'          => is_string( $entry['kind'] ?? null ) ? $entry['kind'] : 'fine_grained',
						'configuration' => array(),
						'source'        => 'file' === ( $entry['source'] ?? null ) ? 'file' : 'constant',
						'immutable'     => (bool) ( $entry['immutable'] ?? false ),
						'configured'    => true,
						'self_destruct' => false,
						'destroy_on'    => null,
					);
				}

				return $profiles;
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Test double returns fixed webhook profiles.
			public function webhook_profiles( \RAN\RepositoryProvider\ProviderCode|string $provider ): array {
				return $this->webhook_profiles;
			}
		};

		$state = new WebhookStateStore(
			static fn (): bool => true,
			static fn (): array => array(
				'exists' => array() !== $state_rows,
				'value'  => $state_rows,
			)
		);

		return new RepositoryWebhookManagementControls(
			new WebhookReadiness(
				$plugin_repo,
				$theme_repo,
				$secrets,
				$database,
				static fn (): bool => true,
				static fn (): string => $callback_url
			),
			$state,
			$secrets,
			$this->createMock( AdminInteractionFacade::class ),
			$registry,
			dirname( __DIR__, 3 ) . '/',
			'https://example.test/wp-content/plugins/ran-booster/',
			new ManagedPackageWebhookAuthorityResolver( $plugin_repo, $theme_repo )
		);
	}

	private function branch_package( string $identifier, string $repository, string $repository_id, string $credential_id ): Package {
		return $this->package( $identifier, $repository, $repository_id, $credential_id, PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );
	}

	private function release_package( string $identifier, string $repository, string $repository_id, string $credential_id ): Package {
		return $this->package( $identifier, $repository, $repository_id, $credential_id, PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL );
	}

	private function package( string $identifier, string $repository, string $repository_id, string $credential_id, PackageSource $source, DeploymentPolicy $policy ): Package {
		$package = $this->createMock( Package::class );
		$package->method( 'get_identifier' )->willReturn( $identifier );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', $repository, $repository_id, 'main', '' !== $credential_id, '' === $credential_id ? null : $credential_id ) );
		$package->method( 'get_provider_repository_id' )->willReturn( '' === $repository_id ? null : $repository_id );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_deployment_policy' )->willReturn( $policy );
		$package->method( 'get_credential_id' )->willReturn( $credential_id );

		return $package;
	}

	public function test_repository_webhook_panel_names_active_secret_with_edit_controls_and_respects_boundaries(): void {
		$owner_secret_id = 'wh_' . str_repeat( '1', 24 );
		$repo_secret_id  = 'wh_' . str_repeat( '2', 24 );
		$registry        = new ProviderRegistry( array( new CompleteWebhookManagementCapabilityProvider( 'gh', 'GitHub' ) ) );
		$return_url      = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101';
		$package         = array( $this->branch_package( 'owner/one.php', 'owner/repo', '101', 'cred_1' ) );
		$creds           = array(
			'cred_1' => array(
				'id'     => 'cred_1',
				'label'  => 'Primary token',
				'source' => 'file',
			),
		);

		// 1. last_verified_secret_id picks the verifying owner secret over a repository secret and renders Edit secret for manual secrets.
		$controls = $this->controls(
			$registry,
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-09-05T12:00:05Z',
					'last_verified_secret_id' => $owner_secret_id,
					'created_secret_id'       => null,
					'created_secret_revision' => null,
				),
			),
			$package,
			$creds,
			array(
				$owner_secret_id => array(
					'label'      => 'Shared org hook',
					'scope'      => 'owner',
					'target'     => 'owner',
					'origin'     => 'manual',
					'source'     => 'file',
					'immutable'  => false,
					'configured' => true,
				),
				$repo_secret_id  => array(
					'label'        => 'Repo hook',
					'scope'        => 'repository',
					'target'       => 'owner/repo',
					'authority_id' => '101',
					'origin'       => 'manual',
					'source'       => 'file',
					'immutable'    => false,
					'configured'   => true,
				),
			)
		);
		$controls->register();
		ob_start();
		$controls->render_repository_webhook_setup( 'gh', '101', $return_url, true, 'owner/repo', array(), '', true );
		$manual_html = (string) ob_get_clean();

		$manual_doc = new \DOMDocument();
		$manual_doc->loadHTML( '<?xml encoding="utf-8" ?>' . $manual_html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$manual_xpath = new \DOMXPath( $manual_doc );
		self::assertSame( 'Shared org hook', trim( (string) $manual_xpath->evaluate( 'string(//*[@data-ran-booster-repository-webhook-secret]//strong)' ) ) );
		self::assertStringContainsString( 'Owner · owner', (string) $manual_xpath->evaluate( 'string(//*[@data-ran-booster-repository-webhook-secret])' ) );
		self::assertSame(
			1.0,
			$manual_xpath->evaluate( 'count(//*[@data-ran-booster-repository-webhook-secret]//a[@data-modal="webhook" and @data-id="' . $owner_secret_id . '" and @data-label="Shared org hook" and @data-scope="owner" and @data-target="owner" and @data-webhook-in-use="1" and normalize-space(.)="Edit secret"])' )
		);
		self::assertStringContainsString(
			$return_url . '&edit_webhook_secret=' . $owner_secret_id . '#ran-booster-webhook-editor',
			(string) $manual_xpath->evaluate( 'string(//*[@data-ran-booster-repository-webhook-secret]//a[@data-modal="webhook"]/@href)' )
		);
		self::assertStringContainsString( 'Manage webhook secrets', $manual_html );

		// 2. Assisted (Booster-created) secret names the secret without Edit secret (#1684).
		$assisted_controls = $this->controls(
			$registry,
			array(),
			$package,
			$creds,
			array(
				$repo_secret_id => array(
					'label'        => 'Booster hook',
					'scope'        => 'repository',
					'target'       => 'owner/repo',
					'authority_id' => '101',
					'origin'       => 'assisted',
					'source'       => 'file',
					'immutable'    => false,
					'configured'   => true,
				),
			)
		);
		$assisted_controls->register();
		ob_start();
		$assisted_controls->render_repository_webhook_setup( 'gh', '101', $return_url, true, 'owner/repo', array(), '', true );
		$assisted_html = (string) ob_get_clean();
		self::assertStringContainsString( 'Booster hook', $assisted_html );
		self::assertStringContainsString( 'Repository · owner/repo', $assisted_html );
		self::assertStringNotContainsString( 'Edit secret', $assisted_html );

		// 3. Constant/immutable secret shows configuration-managed label without Edit secret.
		$constant_controls = $this->controls(
			$registry,
			array(),
			$package,
			$creds,
			array(
				'constant_secret' => array(
					'label'        => 'Env hook',
					'scope'        => 'repository',
					'target'       => 'owner/repo',
					'authority_id' => '101',
					'origin'       => 'manual',
					'source'       => 'constant',
					'immutable'    => true,
					'configured'   => true,
				),
			)
		);
		$constant_controls->register();
		ob_start();
		$constant_controls->render_repository_webhook_setup( 'gh', '101', $return_url, true, 'owner/repo', array(), '', true );
		$constant_html = (string) ob_get_clean();
		self::assertStringContainsString( 'Env hook', $constant_html );
		self::assertStringContainsString( 'Managed by deployment configuration', $constant_html );
		self::assertStringNotContainsString( 'Edit secret', $constant_html );

		// 4. Provider without signing-secret settings hides both Edit secret and Manage webhook secrets (#1153).
		ob_start();
		$controls->render_repository_webhook_setup( 'gh', '101', $return_url, true, 'owner/repo', array(), '', false );
		$no_settings_html = (string) ob_get_clean();
		self::assertStringContainsString( 'Shared org hook', $no_settings_html );
		self::assertStringNotContainsString( 'Edit secret', $no_settings_html );
		self::assertStringNotContainsString( 'Manage webhook secrets', $no_settings_html );

		// 5. User with manage_options but without activate_plugins (CredentialAuthority::held() === false) sees no secret metadata or controls, while readiness badge/state stay intact.
		$previous_caps = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		try {
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => false,
			);
			ob_start();
			$controls->render_repository_webhook_setup( 'gh', '101', $return_url, true, 'owner/repo', array(), '', true );
			$no_authority_html = (string) ob_get_clean();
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
			self::assertMatchesRegularExpression( '/name="repository_webhook_management_operation" value="upsert"[^>]*aria-disabled="true"/', $no_authority_html );
			self::assertMatchesRegularExpression( '/name="repository_webhook_management_operation" value="validate"[^>]*aria-disabled="true"/', $no_authority_html );
			self::assertMatchesRegularExpression( '/name="repository_webhook_management_operation" value="remove"[^>]*aria-disabled="true"/', $no_authority_html );

			// 6. Releases-only cleanup panel also hides credential ID and disables Remove without CredentialAuthority::held().
			$release_controls = $this->controls(
				$registry,
				array(
					'gh:101' => array(
						'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
						'last_verified_at'        => '2026-09-05T12:00:05Z',
						'last_verified_secret_id' => $owner_secret_id,
						'created_secret_id'       => null,
						'created_secret_revision' => null,
					),
				),
				array( $this->release_package( 'owner/one.php', 'owner/repo', '101', 'cred_1' ) ),
				$creds,
				array(
					$owner_secret_id => array(
						'label'      => 'Shared org hook',
						'scope'      => 'owner',
						'target'     => 'owner',
						'origin'     => 'manual',
						'source'     => 'file',
						'immutable'  => false,
						'configured' => true,
					),
				)
			);
			$release_controls->register();
			ob_start();
			$release_controls->render_repository_webhook_setup( 'gh', '101', $return_url, false, 'owner/repo', array(), '', true );
			$cleanup_html = (string) ob_get_clean();
			self::assertStringContainsString( 'name="booster_credential_id" value=""', $cleanup_html );
			self::assertStringNotContainsString( 'cred_1', $cleanup_html );
			self::assertStringContainsString( 'You are not permitted to manage this repository webhook.', $cleanup_html );
			self::assertMatchesRegularExpression( '/name="repository_webhook_management_operation" value="remove"[^>]*aria-disabled="true"/', $cleanup_html );
		} finally {
			if ( null === $previous_caps ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_caps;
			}
		}
	}
}
