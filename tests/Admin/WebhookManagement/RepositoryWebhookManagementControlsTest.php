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

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Interaction\AdminInteractionFacade;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\WebhookManagement\RepositoryWebhookManagementControls;
use RAN\Admin\WebhookManagement\WebhookManagementController;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Deployment\DeploymentPolicy;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\Database;
use RAN\Tests\Support\AbsentWebhookManagementCapabilityProvider;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Tests\Support\CompleteWebhookManagementCapabilityProvider;
use RAN\Tests\Support\DomXPathTrait;
use RAN\Tests\Support\UnnormalizedWebhookManagementCapabilityProvider;

require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';

/**
 * Verifies provider admission, storage/capability gating, redirect notices, AJAX delivery auth, and asset enqueuing.
 *
 * @phpstan-import-type CredentialProfile from SecretsFile
 */
final class RepositoryWebhookManagementControlsTest extends TestCase {
	use AssertsMarkupStrings;
	use DomXPathTrait;
	use WebhookManagementFixtures;

	private const string RETURN_URL        = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101';
	private const string HOOKS_URL         = 'https://fixture-provider.example.test/owner%2Frepo/settings/hooks';
	private const string MANUAL_SETUP_HTML = '<div data-ran-booster-manual-setup-content>Manual steps</div>';
	private const string STORE_PATH        = '/private/.ran-booster/site/ran-booster-store.json';
	private const string VERIFIED_AT       = '2026-09-05T12:00:05Z';
	private const string SITE_NOTICE_ID    = 'ran-booster-repository-webhook-site-notice';
	private const array ALL_FOUR_BUTTONS   = array( 'Set up', 'Validate', 'Remove', 'Manual setup' );
	private const array FORBIDDEN_CONTROLS = array( '<select', 'value="upsert"', 'value="validate"', '>Manual setup</button>' );

	#[Before]
	protected function reset_controls_globals(): void {
		$GLOBALS['ran_booster_repository_webhook_management_actions']      = array();
		$GLOBALS['ran_booster_repository_webhook_management_filters']      = array();
		$GLOBALS['ran_booster_repository_webhook_management_styles']       = array();
		$GLOBALS['ran_booster_repository_webhook_management_scripts']      = array();
		$GLOBALS['ran_booster_repository_webhook_management_capabilities'] = array( 'manage_options' => true );
		$_GET = array();
	}

	public function test_register_admits_only_providers_with_both_lifecycle_and_normalizer_and_wires_hooks(): void {
		$complete = $this->controls(
			new ProviderRegistry( array( new CompleteWebhookManagementCapabilityProvider( 'bb', 'Bitbucket' ) ) ),
			register: false
		);
		$complete->register();

		self::assertTrue( $complete->supports_provider( 'bb' ) );
		self::assertTrue( $complete->has_management_capability( 'bb' ) );
		self::assertFalse( $complete->supports_provider( 'gh' ) );
		self::assertArrayHasKey( 'ran_booster_documentation_sections_after_provider_bb', $GLOBALS['ran_booster_repository_webhook_management_filters'] );
		self::assertArrayHasKey( 'admin_post_' . WebhookManagementController::ADMIN_POST_ACTION, $GLOBALS['ran_booster_repository_webhook_management_actions'] );
		self::assertArrayHasKey( 'wp_ajax_' . WebhookManagementController::DELIVERY_STATUS_ACTION, $GLOBALS['ran_booster_repository_webhook_management_actions'] );

		$unnormalized = $this->controls(
			new ProviderRegistry( array( new UnnormalizedWebhookManagementCapabilityProvider( 'gl', 'GitLab' ) ) ),
			register: false
		);
		$unnormalized->register();

		self::assertFalse( $unnormalized->supports_provider( 'gl' ) );
		self::assertTrue( $unnormalized->has_management_capability( 'gl' ) );
	}

	public function test_setup_panel_handles_credential_and_secret_preselection_verified_state_and_incomplete_provider(): void {
		$secret_id = 'wh_' . str_repeat( 'a', 24 );
		$single    = $this->render_setup_result(
			$this->controls(
				state_rows: self::state_rows( created_secret_id: $secret_id, created_secret_revision: 1 ),
				plugins: array( $this->branch_package( 'cred_1' ) ),
				credentials: array( 'cred_1' => self::credential_profile( 'cred_1', 'Primary token' ) ),
				webhook_profiles: array( $secret_id => self::webhook_profile_entry( 'Repository secret' ) )
			)
		);
		self::assertSame( self::HOOKS_URL, $single['webhooks_url'] );

		$xpath = self::dom_xpath( $single['html'] );
		self::assertStringContainsString(
			'<h3 id="ran-booster-repository-webhook-heading"><span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'broadcast', 'ran-booster-icon--muted', 16 ) . '<span>Push-to-Deploy</span></span></h3>',
			$single['html']
		);
		self::assert_xpath_count( 1, $xpath, '//form[@id="repository-webhook-management-form" and @novalidate]' );
		self::assert_xpath_count( 1, $xpath, '//select[@id="repository-webhook-management-saved-credential" and @aria-describedby="repository-webhook-management-saved-credential-hint"]/option[@value="cred_1" and @selected]' );
		self::assert_xpath_count( 1, $xpath, '//div[contains(@class,"ran-booster-popover-anchor")]/p[@id="repository-webhook-management-saved-credential-hint"]' );
		self::assert_xpath_count( 1, $xpath, '//div[contains(@class,"ran-booster-popover-anchor")]/details[@data-ran-booster-popover and not(@id)]' );
		self::assert_xpath_count( 0, $xpath, '//details[@data-ran-booster-popover]//*[@id="repository-webhook-management-saved-credential-hint"] | //p//details[@data-ran-booster-popover]' );
		self::assertSame( 'Choose the saved credential used to manage this repository webhook.', self::xpath_text( $xpath, '//p[@id="repository-webhook-management-saved-credential-hint"]' ) );
		self::assertSame( 'About credential verification', self::xpath_text( $xpath, '//details[@data-ran-booster-popover]/summary' ) );
		self::assertStringContainsString( 'until Set up, Validate, or Remove runs.', self::xpath_text( $xpath, '//*[@data-ran-booster-popover-content]' ) );
		self::assert_xpath_count( 1, $xpath, '//select[@id="repository-webhook-management-webhook-profile" and not(@required)]/option[@value="' . $secret_id . '" and @selected]' );
		self::assert_omits_all( $single['html'], array( 'formnovalidate', 'validate_ping_nonce', 'Working.', 'ran-booster-repository-webhook-lifecycle', 'data-ran-booster-ui-disclosure="repository-webhook-setup"' ) );

		// Multiple eligible credentials leave credential unselected (#2122).
		$multi_xpath = self::dom_xpath(
			$this->render_setup(
				$this->controls(
					plugins: array( $this->branch_package( 'cred_download' ) ),
					credentials: array(
						'cred_download' => self::credential_profile( 'cred_download', 'Contents token' ),
						'cred_webhooks' => self::credential_profile( 'cred_webhooks', 'Webhooks token' ),
					)
				)
			)
		);
		self::assert_xpath_count( 0, $multi_xpath, '//select[@id="repository-webhook-management-saved-credential"]/option[@selected]' );

		// Verified active card renders <time datetime> and Manual setup modal source.
		$active_html = $this->render_setup(
			$this->controls(
				state_rows: self::state_rows( self::VERIFIED_AT, $secret_id ),
				plugins: array( $this->branch_package( 'cred_1' ) ),
				credentials: array( 'cred_1' => self::credential_profile( 'cred_1', 'Primary token', 'constant' ) ),
				webhook_profiles: array( $secret_id => self::webhook_profile_entry( 'Repository secret' ) )
			),
			manual_setup_html: self::MANUAL_SETUP_HTML
		);
		self::assert_contains_all( $active_html, array( '>Active</span>', '<time datetime="' . self::VERIFIED_AT . '">', 'data-ran-booster-manual-setup-source', 'hide-if-js' ) );
		$this->assert_button_state( self::dom_xpath( $active_html ), 'Manual setup', false );

		// Incomplete provider capability renders warning notice without setup controls.
		$incomplete_html = $this->render_setup(
			$this->controls( new ProviderRegistry( array( new UnnormalizedWebhookManagementCapabilityProvider( 'gl', 'GitLab' ) ) ) ),
			provider_code: 'gl',
			return_url: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gl&panel=repositories&repository=101'
		);
		self::assert_contains_all( $incomplete_html, array( '>Not ready</span>', 'GitLab doesn&#039;t support webhook setup yet.' ) );
	}

	#[TestWith( array( 'http://localhost:10443/wp-json/ran-booster/v1/webhooks/gh', true, true, true, 'public HTTPS URL' ), 'callback requires public HTTPS' )]
	#[TestWith( array( 'https://example.com/wp-json/ran-booster/v1/webhooks/gh', false, true, true, 'database storage' ), 'database unavailable' )]
	#[TestWith( array( 'https://example.com/wp-json/ran-booster/v1/webhooks/gh', true, false, true, 'secure credential storage' ), 'secrets storage unavailable' )]
	#[TestWith( array( 'https://example.com/wp-json/ran-booster/v1/webhooks/gh', true, true, false, 'managed packages' ), 'managed packages unavailable' )]
	public function test_site_cannot_receive_webhooks_disables_all_four_buttons_and_links_to_single_site_info_notice(
		string $callback_url,
		bool $database_ready,
		bool $storage_ready,
		bool $packages_readable,
		string $expected_reason
	): void {
		$html = $this->render_setup(
			$this->controls(
				plugins: array( $this->branch_package( 'cred_1' ) ),
				credentials: array( 'cred_1' => self::credential_profile( 'cred_1', 'Primary token', 'constant' ) ),
				callback_url: $callback_url,
				database_ready: $database_ready,
				storage_ready: $storage_ready,
				packages_readable: $packages_readable
			),
			manual_setup_html: self::MANUAL_SETUP_HTML
		);

		self::assertSame( 1, substr_count( $html, 'id="' . self::SITE_NOTICE_ID . '"' ) );
		self::assert_contains_all( $html, array( 'data-ran-booster-ui-notice-intent="info"', $expected_reason ) );
		self::assert_omits_all( $html, array( 'data-ran-booster-repository-webhook-state', 'No signed delivery recorded yet.', 'data-ran-booster-manual-setup-source' ) );
		$this->assert_all_buttons_blocked_by_site_notice( $html );
	}

	public function test_delivery_status_ajax_endpoint_returns_204_286_and_403_with_no_store_and_oob_updates(): void {
		$since    = '2026-09-05T12:00:00Z';
		$now      = 1_700_000_000;
		$deadline = $now + WebhookManagementController::DELIVERY_POLL_WINDOW_SECONDS;
		$no_store = 'no-store, no-cache, must-revalidate, max-age=0';
		$valid    = array(
			'provider_code' => 'gh',
			'repository_id' => '101',
			'since'         => $since,
			'expires_at'    => (string) $deadline,
			'result'        => 'configuration_confirmed',
			'operation'     => 'validate',
			'state'         => 'succeeded',
			'ping'          => 'ping_requested',
			'ping_state'    => 'succeeded',
			'_wpnonce'      => 'nonce-for-' . hash( 'sha256', WebhookManagementController::delivery_nonce_action( 'gh', '101', $since, $deadline, 'configuration_confirmed', 'validate', 'succeeded', 'ping_requested', 'succeeded' ) ),
		);

		$pending_controls = $this->controls( plugins: array( $this->branch_package( 'cred_1' ) ), use_default_can_manage: true );
		$pending          = $pending_controls->delivery_status_response( $valid, $now + 2 );
		self::assertSame( 204, $pending['status'] );
		self::assertSame( '', $pending['html'] );
		self::assertSame( $no_store, $pending['headers']['Cache-Control'] ?? null );

		// At the 10s deadline without delivery, returns 286 settled warning notice without polling attributes.
		$expired = $pending_controls->delivery_status_response( $valid, $deadline );
		self::assertSame( 286, $expired['status'] );
		self::assertSame( $no_store, $expired['headers']['Cache-Control'] ?? null );
		self::assert_contains_all( $expired['html'], array( 'data-ran-booster-webhook-result="validate"', 'data-feedback-key="webhook_management_configuration_confirmed"', 'Ping sent. Reload to check that it arrived.' ) );
		self::assert_omits_all( $expired['html'], array( 'hx-get=', 'hx-trigger=', 'data-ran-booster-poll=' ) );

		// Delivered returns 286 settled success notice plus OOB updates for heading, state line, and sidebar summary.
		$delivered_controls = $this->controls( state_rows: self::state_rows( self::VERIFIED_AT ), plugins: array( $this->branch_package( 'cred_1' ) ), use_default_can_manage: true );
		$delivered          = $delivered_controls->delivery_status_response( $valid, $now + 2 );
		self::assertSame( 286, $delivered['status'] );
		self::assertSame( $no_store, $delivered['headers']['Cache-Control'] ?? null );
		self::assert_contains_all(
			$delivered['html'],
			array(
				'data-ran-booster-webhook-result="validate"',
				'Signed delivery received',
				'id="ran-booster-repository-webhook-automation-heading"',
				'hx-swap-oob="outerHTML"',
				'hx-swap-oob="outerHTML:[data-ran-booster-repository-webhook-state]"',
				'hx-swap-oob="innerHTML:[data-ran-booster-repository-summary] > div:nth-child(1) > .ran-booster-package-summary__value"',
				'hx-swap-oob="innerHTML:[data-ran-booster-repository-summary] > div:nth-child(2) > .ran-booster-package-summary__value"',
			)
		);
		self::assert_omits_all( $delivered['html'], array( 'hx-get=', 'hx-trigger=', 'data-ran-booster-poll=' ) );

		// Forged nonce must be rejected with 403 without leaking delivery state.
		$forged = $delivered_controls->delivery_status_response( array( '_wpnonce' => 'forged' ) + $valid, $now );
		self::assertSame( 403, $forged['status'] );
		self::assertSame( '', $forged['html'] );
		self::assertSame( $no_store, $forged['headers']['Cache-Control'] ?? null );

		// Missing CredentialAuthority (activate_plugins) must be rejected with 403 even with a valid nonce.
		$unauthorized = null;
		self::with_globals(
			array( 'ran_booster_test_capabilities' => self::CAPS_READ_ONLY ),
			static function () use ( $delivered_controls, $valid, $now, &$unauthorized ): void {
				$unauthorized = $delivered_controls->delivery_status_response( $valid, $now );
			}
		);
		self::assertIsArray( $unauthorized );
		self::assertSame( 403, $unauthorized['status'] );
		self::assertSame( '', $unauthorized['html'] );
		self::assertSame( $no_store, $unauthorized['headers']['Cache-Control'] ?? null );
	}

	/**
	 * @return iterable<string, array{query: array<string, string>, contains: list<string>, not_contains: list<string>}>
	 */
	public static function redirect_delivered_notice_cases(): iterable {
		yield 'failed validate notice' => array(
			'query'        => self::result_query( 'permission_denied', 'validate', 'failed', 'skipped' ),
			'contains'     => array(
				'role="status"',
				'aria-live="off"',
				'tabindex="-1"',
				'data-feedback-key="webhook_management_permission_denied"',
				'data-ran-booster-webhook-result="validate"',
				'<p><strong>Settings:</strong> The selected credential cannot manage webhooks on this repository. Nothing was changed.</p>',
				'<p><strong>Ping:</strong> Skipped because the settings were not confirmed.</p>',
			),
			'not_contains' => array( 'role="alert"' ),
		);
		yield 'ambiguous remove notice uses alert role' => array(
			'query'        => self::result_query( 'remove_outcome_unknown', 'remove', 'ambiguous' ),
			'contains'     => array( 'role="alert"', 'aria-live="off"' ),
			'not_contains' => array(),
		);
		yield 'settled remove notice renders title part' => array(
			'query'        => self::result_query( 'removed', 'remove', 'succeeded' ),
			'contains'     => array(
				'role="status"',
				'tabindex="-1"',
				'data-feedback-key="webhook_management_removed"',
				'data-ran-booster-webhook-result="remove"',
				'ran-wp-ui-notice__title">Webhook removed</div>',
				'<p>Webhook removed from GitHub.</p>',
			),
			'not_contains' => array( '<p><strong>Webhook removed</strong></p>' ),
		);
		yield 'listening validate notice omits feedback key and emits allowEval-safe native HTMX polling' => array(
			'query'        => self::result_query( 'configuration_confirmed', 'validate', 'succeeded', 'ping_requested', 'succeeded', '2026-09-05T12:00:00Z' ),
			'contains'     => array(
				'data-ran-booster-poll="webhook-delivery"',
				'hx-get="',
				'hx-select="unset"',
				'hx-vals="unset"',
				'hx-trigger="every 2s, ran-booster:poll-refresh"',
				'data-feedback-summary="Ping sent. Reload to check that it arrived."',
			),
			'not_contains' => array( 'data-feedback-key=', 'visibilityState' ),
		);
	}

	/**
	 * @param array<string, string> $query
	 * @param list<string>          $contains
	 * @param list<string>          $not_contains
	 */
	#[DataProvider( 'redirect_delivered_notice_cases' )]
	public function test_redirect_delivered_panel_notices_carry_role_tabindex_feedback_key_and_two_line_validate_markup(
		array $query,
		array $contains,
		array $not_contains
	): void {
		$_GET = $query;
		$html = $this->render_setup(
			$this->controls(
				plugins: array( $this->branch_package( 'cred_1' ) ),
				credentials: array( 'cred_1' => self::credential_profile( 'cred_1', 'Primary token' ) )
			)
		);

		self::assert_contains_all( $html, $contains );
		self::assert_omits_all( $html, $not_contains );
	}

	#[TestWith( array( 'invalid_token', 'repository-webhook-management-saved-credential', 'cred_1', 'Select one saved credential, then try again.' ), 'missing credential' )]
	#[TestWith( array( 'missing_webhook_secret', 'repository-webhook-management-webhook-profile', 'wh_1', 'Select a webhook secret, then try again.' ), 'missing webhook secret' )]
	public function test_missing_selection_roundtrip_renders_validity_indicator_on_select_without_duplicate_notice(
		string $result_code,
		string $select_id,
		string $option_value,
		string $expected_message
	): void {
		$error_id = $select_id . '-error';
		$hint_id  = $select_id . '-hint';
		$_GET     = self::result_query( $result_code, 'upsert', 'failed' );
		$html     = $this->render_setup(
			$this->controls(
				plugins: array( $this->branch_package( 'cred_1' ) ),
				credentials: array( 'cred_1' => self::credential_profile( 'cred_1', 'Primary token' ) ),
				webhook_profiles: array(
					'wh_1' => self::webhook_profile_entry( 'Repo secret', authority_id: null ) + array(
						'id'       => 'wh_1',
						'provider' => 'gh',
					),
				)
			)
		);
		$xpath    = self::dom_xpath( $html );

		$select = self::xpath_element( $xpath, '//select[@id="' . $select_id . '"]' );
		self::assertSame( 'true', $select->getAttribute( 'aria-invalid' ) );
		self::assertTrue( $select->hasAttribute( 'autofocus' ) );
		self::assertSame( $error_id . ' ' . $hint_id, $select->getAttribute( 'aria-describedby' ) );
		self::assert_xpath_count( 0, $xpath, '//select[@id="' . $select_id . '"]/option[@value="' . $option_value . '" and @selected]' );

		$indicator = self::xpath_element( $xpath, '//p[@id="' . $error_id . '"]' );
		self::assertFalse( $indicator->hasAttribute( 'hidden' ) );
		self::assertSame( $expected_message, self::xpath_text( $xpath, '//p[@id="' . $error_id . '"]' ) );
		self::assertStringNotContainsString( 'ran-booster-repository-webhook-management__result', $html );
	}

	public function test_enqueue_admin_assets_matches_package_submenus_and_enqueues_delivery_script_on_provider_screen(): void {
		$controls = $this->controls();

		$_GET = array(
			'page'    => 'ran-booster-plugins',
			'package' => 'owner/one.php',
		);
		$controls->enqueue_admin_assets( 'ran-booster_page_ran-booster-plugins' );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_webhook_management_styles'] );

		$controls->enqueue_admin_assets( 'booster_page_ran-booster-plugins' );
		self::assertSame( 'ran-booster-repository-webhook-management', $GLOBALS['ran_booster_repository_webhook_management_styles'][0]['handle'] ?? null );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_webhook_management_scripts'] );

		$GLOBALS['ran_booster_repository_webhook_management_styles'] = array();
		$_GET = array(
			'page'    => 'ran-booster-themes',
			'package' => 'theme-slug',
		);
		$controls->enqueue_admin_assets( 'booster_page_ran-booster-themes' );
		self::assertSame( 'ran-booster-repository-webhook-management', $GLOBALS['ran_booster_repository_webhook_management_styles'][0]['handle'] ?? null );

		$GLOBALS['ran_booster_repository_webhook_management_styles'] = array();
		$_GET = array(
			'page' => 'ran-booster',
			'tab'  => 'gh',
		);
		$controls->enqueue_admin_assets( 'toplevel_page_ran-booster' );
		self::assertCount( 1, $GLOBALS['ran_booster_repository_webhook_management_styles'] );
		self::assertSame( 'ran-booster-webhook-delivery', $GLOBALS['ran_booster_repository_webhook_management_scripts'][0]['handle'] ?? null );
		self::assertSame( array( 'ran-booster-htmx', 'ran-booster-enhanced-mutations', 'wp-dom-ready' ), $GLOBALS['ran_booster_repository_webhook_management_scripts'][0]['dependencies'] ?? null );
		self::assertTrue( $GLOBALS['ran_booster_repository_webhook_management_scripts'][0]['in_footer'] ?? false );
	}

	public function test_enqueue_admin_assets_enqueues_style_only_for_manual_provider_and_skips_non_provider_tabs(): void {
		$controls = $this->controls(
			new ProviderRegistry(
				array(
					new CompleteWebhookManagementCapabilityProvider( 'gh', 'GitHub' ),
					new AbsentWebhookManagementCapabilityProvider( 'bb', 'Bitbucket' ),
				)
			)
		);
		self::assertFalse( $controls->has_management_capability( 'bb' ) );

		$_GET = array(
			'page' => 'ran-booster',
			'tab'  => 'bb',
		);
		$controls->enqueue_admin_assets( 'toplevel_page_ran-booster' );
		self::assertSame( 'ran-booster-repository-webhook-management', $GLOBALS['ran_booster_repository_webhook_management_styles'][0]['handle'] ?? null );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_webhook_management_scripts'] );

		foreach ( array( 'troubleshooting', 'unknown', '' ) as $tab ) {
			$GLOBALS['ran_booster_repository_webhook_management_styles']  = array();
			$GLOBALS['ran_booster_repository_webhook_management_scripts'] = array();
			$_GET = array(
				'page' => 'ran-booster',
				'tab'  => $tab,
			);
			$controls->enqueue_admin_assets( 'toplevel_page_ran-booster' );
			self::assertSame( array(), $GLOBALS['ran_booster_repository_webhook_management_styles'], 'Unexpected style for tab ' . $tab );
			self::assertSame( array(), $GLOBALS['ran_booster_repository_webhook_management_scripts'], 'Unexpected script for tab ' . $tab );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_enqueue_admin_assets_follows_translated_wordpress_menu_hook_prefix(): void {
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		$GLOBALS['ran_booster_test_plugin_page_hookname'] = static fn ( string $slug, string $parent_page ): string => 'ran-booster' === $parent_page ? 'propulseur_page_' . $slug : 'admin_page_' . $slug;

		$controls = $this->controls();
		$_GET     = array(
			'page'    => 'ran-booster-plugins',
			'package' => 'owner/one.php',
		);
		$controls->enqueue_admin_assets( 'booster_page_ran-booster-plugins' );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_webhook_management_styles'] );

		$controls->enqueue_admin_assets( 'propulseur_page_ran-booster-plugins' );
		self::assertSame( 'ran-booster-repository-webhook-management', $GLOBALS['ran_booster_repository_webhook_management_styles'][0]['handle'] ?? null );
	}

	public function test_releases_only_case_1_renders_unused_line_without_controls_even_when_site_is_blocked(): void {
		$package = $this->release_package( 'cred_1' );
		$creds   = array( 'cred_1' => self::credential_profile( 'cred_1', 'Primary token' ) );

		foreach ( array( 'https://example.com/wp-json/ran-booster/v1/webhooks/gh', 'http://localhost:10443/wp-json/ran-booster/v1/webhooks/gh' ) as $callback_url ) {
			$rendered = $this->render_setup_result(
				$this->controls( plugins: array( $package ), credentials: $creds, callback_url: $callback_url ),
				has_branch_consumer: false,
				row: array( 'local_secret_coverage' => 'none' ),
				manual_setup_html: self::MANUAL_SETUP_HTML
			);

			self::assertNull( $rendered['webhooks_url'] );
			self::assert_contains_all( $rendered['html'], array( '>Not in use</span>', 'Every package here uses Releases, so pushes aren’t used and no webhook is needed.' ) );
			self::assert_omits_all( $rendered['html'], self::FORBIDDEN_CONTROLS );
			self::assert_omits_all( $rendered['html'], array( 'id="' . self::SITE_NOTICE_ID . '"', 'value="remove"', 'data-ran-booster-manual-setup-source', 'Manage repo webhooks on GitHub' ) );
		}

		$_GET              = self::result_query( 'removed', 'remove', 'succeeded' );
		$after_remove_html = $this->render_setup(
			$this->controls( plugins: array( $package ), credentials: $creds ),
			has_branch_consumer: false,
			row: array( 'local_secret_coverage' => 'none' )
		);
		self::assert_contains_all( $after_remove_html, array( 'Webhook removed from GitHub.', 'data-ran-booster-webhook-result="remove"' ) );
	}

	/** @return iterable<string, array{array<string, array<string, mixed>>, array<string, array<string, mixed>>, array<string, string>}> */
	public static function releases_only_cleanup_triggers(): iterable {
		$secret_id = 'wh_' . str_repeat( 'c', 24 );
		yield 'verified webhook only' => array( self::state_rows( self::VERIFIED_AT, $secret_id ), array(), array( 'local_secret_coverage' => 'none' ) );
		yield 'repository secret only' => array( array(), array( $secret_id => self::webhook_profile_entry( 'Repository secret' ) ), array( 'local_secret_coverage' => 'repository' ) );
		yield 'shared owner secret only' => array( array(), array( $secret_id => self::webhook_profile_entry( 'Owner secret', 'owner', 'owner', null ) ), array( 'local_secret_coverage' => 'shared' ) );
	}

	/**
	 * @param array<string, array<string, mixed>> $state_rows
	 * @param array<string, array<string, mixed>> $secret_profiles
	 * @param array<string, string>               $row
	 */
	#[DataProvider( 'releases_only_cleanup_triggers' )]
	public function test_releases_only_case_2_cleanup_renders_single_remove_and_blocks_on_http_site(
		array $state_rows,
		array $secret_profiles,
		array $row
	): void {
		$creds   = array( 'cred_1' => self::credential_profile( 'cred_1', 'Primary token' ) );
		$plugins = array( $this->release_package( 'cred_1' ) );

		$ready = $this->render_setup_result(
			$this->controls( state_rows: $state_rows, plugins: $plugins, credentials: $creds, webhook_profiles: $secret_profiles ),
			has_branch_consumer: false,
			row: $row,
			manual_setup_html: self::MANUAL_SETUP_HTML
		);

		self::assertSame( self::HOOKS_URL, $ready['webhooks_url'] );
		self::assert_contains_all(
			$ready['html'],
			array(
				'>Not in use</span>',
				'data-ran-booster-repository-webhook-cleanup-notice',
				'href="' . self::HOOKS_URL . '" target="_blank" rel="noopener noreferrer">Manage repo webhooks on GitHub',
				'<input type="hidden" name="booster_credential_id" value="cred_1">',
				'<input type="hidden" name="ran_booster_confirmed" value="0" data-ran-booster-confirm-input>',
				'data-confirm-intent="irreversible"',
			)
		);
		self::assert_omits_all( $ready['html'], self::FORBIDDEN_CONTROLS );
		self::assert_omits_all( $ready['html'], array( 'id="' . self::SITE_NOTICE_ID . '"', 'data-ran-booster-manual-setup-source' ) );

		$ready_xpath = self::dom_xpath( $ready['html'] );
		self::assert_xpath_count( 1, $ready_xpath, '//button' );
		$this->assert_button_state( $ready_xpath, 'Remove', false );

		$blocked_html = $this->render_setup(
			$this->controls( state_rows: $state_rows, plugins: $plugins, credentials: $creds, webhook_profiles: $secret_profiles, callback_url: 'http://localhost:10443/wp-json/ran-booster/v1/webhooks/gh' ),
			has_branch_consumer: false,
			row: $row
		);
		self::assertSame( 1, substr_count( $blocked_html, 'id="' . self::SITE_NOTICE_ID . '"' ) );
		self::assert_omits_all( $blocked_html, self::FORBIDDEN_CONTROLS );
		$this->assert_button_state( self::dom_xpath( $blocked_html ), 'Remove', true, self::SITE_NOTICE_ID );
	}

	/** @return iterable<string, array{array<string, CredentialProfile>, list<string>}> */
	public static function releases_only_cleanup_credential_states(): iterable {
		$primary = array( 'cred_1' => self::credential_profile( 'cred_1', 'Primary token' ) );
		yield 'single saved credential enables Remove' => array( $primary, array( '<input type="hidden" name="booster_credential_id" value="cred_1">', 'aria-disabled="false">Remove</button>' ) );
		yield 'no saved credential disables Remove with reason' => array( array(), array( 'aria-disabled="true">Remove</button>', 'No saved credential is available to remove this webhook here.' ) );
		yield 'multiple ambiguous credentials disable Remove with reason' => array( $primary + array( 'cred_2' => self::credential_profile( 'cred_2', 'Secondary token' ) ), array( 'aria-disabled="true">Remove</button>', 'Multiple saved credentials exist for GitHub.' ) );
	}

	/**
	 * @param array<string, CredentialProfile> $credentials
	 * @param list<string>                     $expected_fragments
	 */
	#[DataProvider( 'releases_only_cleanup_credential_states' )]
	public function test_releases_only_case_2_cleanup_resolves_or_disables_remove_by_credential_state( array $credentials, array $expected_fragments ): void {
		$secret_id = 'wh_' . str_repeat( 'c', 24 );
		$controls  = $this->controls(
			state_rows: self::state_rows( self::VERIFIED_AT, $secret_id ),
			plugins: array( $this->release_package( '' ) ),
			credentials: $credentials,
			webhook_profiles: array( $secret_id => self::webhook_profile_entry( 'Repository secret' ) )
		);

		self::assert_contains_all( $this->render_setup( $controls, has_branch_consumer: false ), $expected_fragments );
	}

	public function test_fresh_storage_with_auto_provisioning_enables_manual_setup_and_gates_set_up_and_credential_authority(): void {
		$manual_setup_html = '<div data-ran-booster-manual-setup-content><p data-ran-booster-storage-setup-note>Booster will create encrypted storage.</p></div>';
		self::with_globals(
			array(
				'ran_booster_package_mutation_guard_file_mods' => true,
				'ran_booster_diagnostic_policy_allowed' => true,
				'ran_booster_test_capabilities'         => self::CAPS_FULL,
			),
			function () use ( $manual_setup_html ): void {
				// State 1a: no constant credential -> Manual setup enabled; Set up/Validate/Remove disabled.
				$fresh_html = $this->render_setup(
					$this->controls( plugins: array( $this->branch_package( '' ) ), storage_failure: self::path_not_configured(), provisioning_status: self::setup_available() ),
					manual_setup_html: $manual_setup_html
				);
				self::assertStringNotContainsString( 'id="' . self::SITE_NOTICE_ID . '"', $fresh_html );
				self::assert_contains_all( $fresh_html, array( 'is not set up yet — saving your first secret creates secure storage.', 'data-ran-booster-manual-setup-source', 'data-ran-booster-storage-setup-note' ) );
				self::assertStringNotContainsStringIgnoringCase( 'unavailable', $fresh_html );

				$fresh_xpath = self::dom_xpath( $fresh_html );
				$this->assert_button_state( $fresh_xpath, 'Manual setup', false );
				foreach ( array( 'Set up', 'Validate', 'Remove' ) as $label ) {
					$this->assert_button_state( $fresh_xpath, $label, true );
				}

				// State 1b: constant credential -> Manual setup & Set up enabled; Validate & Remove disabled.
				$constant_controls = $this->controls(
					plugins: array( $this->branch_package( SecretsFile::CONSTANT_PROFILE ) ),
					credentials: self::constant_credentials(),
					storage_failure: self::path_not_configured(),
					provisioning_status: self::setup_available()
				);
				$constant_xpath    = self::dom_xpath( $this->render_setup( $constant_controls, manual_setup_html: $manual_setup_html ) );
				$this->assert_button_state( $constant_xpath, 'Set up', false );
				$this->assert_button_state( $constant_xpath, 'Manual setup', false );
				$this->assert_button_state( $constant_xpath, 'Validate', true );
				$this->assert_button_state( $constant_xpath, 'Remove', true );

				// State 1c: without CredentialAuthority::held(), all 4 buttons disabled and no secret/credential metadata renders.
				$GLOBALS['ran_booster_test_capabilities'] = self::CAPS_READ_ONLY;
				$no_auth_html                             = $this->render_setup( $constant_controls, manual_setup_html: $manual_setup_html );
				self::assert_omits_all( $no_auth_html, array( 'data-ran-booster-manual-setup-source', 'Env token' ) );
				self::assertStringContainsString( 'You are not permitted to manage this repository webhook.', $no_auth_html );
				$no_auth_xpath = self::dom_xpath( $no_auth_html );
				foreach ( self::ALL_FOUR_BUTTONS as $label ) {
					$this->assert_button_state( $no_auth_xpath, $label, true );
				}
			}
		);
	}

	/** @return iterable<string, array{bool, SecretsStorageProvisioningResult}> */
	public static function fresh_storage_manual_only_cases(): iterable {
		yield 'custom/container host layout' => array( true, SecretsStorageProvisioningResult::manual_required( 'location_unavailable', 'No private location.' ) );
		yield 'file mods disabled' => array( false, self::setup_available() );
	}

	#[DataProvider( 'fresh_storage_manual_only_cases' )]
	public function test_fresh_storage_without_auto_provisioning_blocks_all_four_buttons_as_not_set_up_yet(
		bool $file_mods_allowed,
		SecretsStorageProvisioningResult $provisioning_status
	): void {
		self::with_globals(
			array(
				'ran_booster_package_mutation_guard_file_mods' => $file_mods_allowed,
				'ran_booster_diagnostic_policy_allowed' => $file_mods_allowed,
			),
			function () use ( $provisioning_status ): void {
				$html = $this->render_setup(
					$this->controls( plugins: array( $this->branch_package( '' ) ), storage_failure: self::path_not_configured(), provisioning_status: $provisioning_status ),
					manual_setup_html: self::MANUAL_SETUP_HTML
				);

				self::assertSame( 1, substr_count( $html, 'id="' . self::SITE_NOTICE_ID . '"' ) );
				self::assert_contains_all( $html, array( 'not set up yet', 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', 'admin.php?page=ran-booster-settings#ran-booster-storage' ) );
				self::assertStringNotContainsStringIgnoringCase( 'unavailable', $html );
				self::assertStringNotContainsString( 'data-ran-booster-manual-setup-source', $html );
				$this->assert_all_buttons_blocked_by_site_notice( $html );
			}
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_fresh_storage_with_disallow_file_mods_constant_blocks_all_four_buttons_as_not_set_up_yet(): void {
		require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Defines WordPress core DISALLOW_FILE_MODS inside an isolated test process.
		define( 'DISALLOW_FILE_MODS', true );

		$html = $this->render_setup(
			$this->controls( plugins: array( $this->branch_package( '' ) ), storage_failure: self::path_not_configured(), provisioning_status: self::setup_available() ),
			manual_setup_html: self::MANUAL_SETUP_HTML
		);

		self::assertSame( 1, substr_count( $html, 'id="' . self::SITE_NOTICE_ID . '"' ) );
		self::assert_contains_all( $html, array( 'not set up yet', 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' ) );
		self::assertStringNotContainsStringIgnoringCase( 'unavailable', $html );
		self::assertStringNotContainsString( 'data-ran-booster-manual-setup-source', $html );
	}

	#[TestWith( array( SecretsStorageUnavailable::REASON_KEY_MISSING ), 'key missing' )]
	#[TestWith( array( SecretsStorageUnavailable::REASON_FILE_UNUSABLE ), 'file unusable' )]
	#[TestWith( array( SecretsStorageUnavailable::REASON_AUTHENTICATION_FAILED ), 'authentication failed' )]
	public function test_configured_but_broken_storage_blocks_all_four_buttons_as_unavailable( string $reason ): void {
		$html = $this->render_setup(
			$this->controls(
				plugins: array( $this->branch_package( '' ) ),
				storage_failure: new SecretsStorageUnavailable( 'Storage broken.', $reason ),
				provisioning_status: self::setup_available()
			),
			manual_setup_html: self::MANUAL_SETUP_HTML
		);

		self::assertSame( 1, substr_count( $html, 'id="' . self::SITE_NOTICE_ID . '"' ), $reason );
		self::assert_contains_all( $html, array( 'secure credential storage</a> is unavailable', 'admin.php?page=ran-booster-settings#ran-booster-storage' ), $reason );
		self::assertStringNotContainsString( 'data-ran-booster-manual-setup-source', $html, $reason );
		$this->assert_all_buttons_blocked_by_site_notice( $html, $reason );
	}

	/** @return iterable<string, array{SecretsStorageUnavailable, SecretsStorageProvisioningResult, string, string}> */
	public static function releases_only_storage_states(): iterable {
		yield 'state_1_setup_available' => array( self::path_not_configured(), self::setup_available(), 'repository-webhook-management-disabled-reason-remove', 'Secure credential storage is not set up yet.' );
		yield 'state_2_not_configured' => array( self::path_not_configured(), SecretsStorageProvisioningResult::manual_required( 'location_unavailable', 'Manual setup required.' ), self::SITE_NOTICE_ID, 'Secure credential storage is not set up yet.' );
		yield 'state_3_unavailable' => array( new SecretsStorageUnavailable( 'Missing key.', SecretsStorageUnavailable::REASON_KEY_MISSING ), self::setup_available(), self::SITE_NOTICE_ID, 'secure credential storage is unavailable' );
	}

	#[DataProvider( 'releases_only_storage_states' )]
	public function test_releases_only_cleanup_panel_links_disabled_remove_to_visible_storage_reason(
		SecretsStorageUnavailable $failure,
		SecretsStorageProvisioningResult $provisioning_status,
		string $expected_id,
		string $expected_text
	): void {
		self::with_globals(
			array(
				'ran_booster_package_mutation_guard_file_mods' => true,
				'ran_booster_diagnostic_policy_allowed' => true,
				'ran_booster_test_capabilities'         => self::CAPS_FULL,
			),
			function () use ( $failure, $provisioning_status, $expected_id, $expected_text ): void {
				$xpath = self::dom_xpath(
					$this->render_setup(
						$this->controls(
							state_rows: self::state_rows( '2026-09-05T12:00:00Z' ),
							plugins: array( $this->release_package( SecretsFile::CONSTANT_PROFILE ) ),
							credentials: self::constant_credentials(),
							storage_failure: $failure,
							provisioning_status: $provisioning_status
						),
						has_branch_consumer: false
					)
				);

				$this->assert_button_state( $xpath, 'Remove', true, $expected_id );
				self::assert_xpath_count( 1, $xpath, '//*[@id="' . $expected_id . '" and not(@hidden) and not(contains(@class,"screen-reader-text"))]' );
				self::assertStringContainsString( $expected_text, self::xpath_text( $xpath, '//*[@id="' . $expected_id . '"]' ) );
			}
		);
	}

	public function test_repository_webhook_panel_names_active_secret_with_edit_controls_and_respects_boundaries(): void {
		$owner_secret_id = 'wh_' . str_repeat( '1', 24 );
		$repo_secret_id  = 'wh_' . str_repeat( '2', 24 );
		$package         = array( $this->branch_package( 'cred_1' ) );
		$creds           = array( 'cred_1' => self::credential_profile( 'cred_1', 'Primary token' ) );
		$owner_secret    = self::webhook_profile_entry( 'Shared org hook', 'owner', 'owner', null, origin: 'manual' );

		// 1. Verifying owner secret takes precedence and renders Edit secret for manual secrets.
		$controls     = $this->controls(
			state_rows: self::state_rows( self::VERIFIED_AT, $owner_secret_id ),
			plugins: $package,
			credentials: $creds,
			webhook_profiles: array(
				$owner_secret_id => $owner_secret,
				$repo_secret_id  => self::webhook_profile_entry( 'Repo hook', origin: 'manual' ),
			)
		);
		$manual_html  = $this->render_setup( $controls, has_webhook_settings: true );
		$manual_xpath = self::dom_xpath( $manual_html );
		self::assertSame( 'Active secret', self::xpath_text( $manual_xpath, '//*[@data-ran-booster-repository-webhook-secret]//*[contains(@class,"ran-booster-repository-webhook-management__secret-cue")]' ) );
		self::assertSame( 'Shared org hook', self::xpath_text( $manual_xpath, '//*[@data-ran-booster-repository-webhook-secret]//*[contains(@class,"ran-booster-repository-webhook-management__secret-name")]' ) );
		self::assert_xpath_count( 0, $manual_xpath, '//*[@data-ran-booster-repository-webhook-secret]//strong' );
		self::assertStringContainsString( 'Owner · owner', self::xpath_string( $manual_xpath, '//*[@data-ran-booster-repository-webhook-secret]' ) );
		self::assert_xpath_count( 1, $manual_xpath, '//*[@data-ran-booster-repository-webhook-secret]//a[@data-modal="webhook" and @data-id="' . $owner_secret_id . '" and contains(@hx-get,"modal=webhook") and contains(@hx-get,"id=' . $owner_secret_id . '") and @hx-target="#ran-booster-provider-modal-host" and @hx-select="unset" and @hx-swap="innerHTML" and @hx-sync="#ran-booster-provider-modal-host:replace" and @hx-push-url="false" and contains(@class,"is-minimal") and contains(@class,"is-compact") and not(contains(@class,"is-outline")) and normalize-space(.)="Edit secret"]' );
		self::assert_xpath_count( 1, $manual_xpath, '//label[@for="repository-webhook-management-webhook-profile"]/following-sibling::*[1][contains(@class,"ran-booster-repository-webhook-management__select-action")]' );
		self::assert_xpath_count( 1, $manual_xpath, '//label[@for="repository-webhook-management-webhook-profile"]/following-sibling::*[@data-ran-booster-repository-webhook-secret and preceding-sibling::*[contains(@class,"ran-booster-repository-webhook-management__select-action")]]' );
		self::assertSame( 'Choose a webhook secret', self::xpath_text( $manual_xpath, '//select[@id="repository-webhook-management-webhook-profile"]/option[@value=""]' ) );
		self::assertStringContainsString( self::RETURN_URL . '&edit_webhook_secret=' . $owner_secret_id . '#ran-booster-webhook-editor', self::xpath_string( $manual_xpath, '//*[@data-ran-booster-repository-webhook-secret]//a[@data-modal="webhook"]/@href' ) );
		self::assertStringContainsString( 'Manage webhook secrets', $manual_html );

		// 1b. Blocked site reflects the resolved active secret in the disabled select instead of "Choose a webhook secret", while keeping the placeholder when no secret exists.
		$blocked_with_secret = self::dom_xpath(
			$this->render_setup(
				$this->controls(
					state_rows: self::state_rows( self::VERIFIED_AT, $owner_secret_id ),
					plugins: $package,
					credentials: $creds,
					webhook_profiles: array( $owner_secret_id => $owner_secret ),
					callback_url: 'http://localhost:10443/wp-json/ran-booster/v1/webhooks/gh'
				),
				has_webhook_settings: true
			)
		);
		self::assertSame( 'Shared org hook (Owner)', self::xpath_text( $blocked_with_secret, '//select[@id="repository-webhook-management-webhook-profile" and @disabled]/option[@value="" and @selected]' ) );
		self::assertStringNotContainsString( 'Choose a webhook secret', self::xpath_string( $blocked_with_secret, '//select[@id="repository-webhook-management-webhook-profile"]' ) );
		self::assertSame( 'Shared org hook', self::xpath_text( $blocked_with_secret, '//*[@data-ran-booster-repository-webhook-secret]//*[contains(@class,"ran-booster-repository-webhook-management__secret-name")]' ) );

		$blocked_without_secret = self::dom_xpath(
			$this->render_setup(
				$this->controls(
					plugins: $package,
					credentials: $creds,
					callback_url: 'http://localhost:10443/wp-json/ran-booster/v1/webhooks/gh'
				),
				has_webhook_settings: true
			)
		);
		self::assertSame( 'Choose a webhook secret', self::xpath_text( $blocked_without_secret, '//select[@id="repository-webhook-management-webhook-profile" and @disabled]/option[@value="" and @selected]' ) );

		// 2. Assisted (Booster-created) and constant/immutable secrets omit Edit secret.
		$assisted_html = $this->render_setup(
			$this->controls( plugins: $package, credentials: $creds, webhook_profiles: array( $repo_secret_id => self::webhook_profile_entry( 'Booster hook', origin: 'assisted' ) ) ),
			has_webhook_settings: true
		);
		self::assert_contains_all( $assisted_html, array( 'Booster hook', 'Repository · owner/repo' ) );
		self::assertStringNotContainsString( 'Edit secret', $assisted_html );

		$constant_html = $this->render_setup(
			$this->controls( plugins: $package, credentials: $creds, webhook_profiles: array( 'constant_secret' => self::webhook_profile_entry( 'Env hook', source: 'constant', immutable: true, origin: 'manual' ) ) ),
			has_webhook_settings: true
		);
		self::assert_contains_all( $constant_html, array( 'Env hook', 'Managed by deployment configuration' ) );
		self::assertStringNotContainsString( 'Edit secret', $constant_html );

		// 3. Provider without signing-secret settings hides Edit secret and Manage webhook secrets.
		$no_settings_html = $this->render_setup( $controls, has_webhook_settings: false );
		self::assertStringContainsString( 'Shared org hook', $no_settings_html );
		self::assert_omits_all( $no_settings_html, array( 'Edit secret', 'Manage webhook secrets' ) );

		// 4. Without activate_plugins, secret/credential metadata stay hidden and actions stay disabled on setup & cleanup views.
		self::with_globals(
			array( 'ran_booster_test_capabilities' => self::CAPS_READ_ONLY ),
			function () use ( $controls, $creds, $owner_secret, $owner_secret_id, $repo_secret_id ): void {
				$no_authority_html = $this->render_setup( $controls, has_webhook_settings: true );
				self::assert_omits_all(
					$no_authority_html,
					array( 'Shared org hook', 'Owner · owner', 'data-ran-booster-repository-webhook-secret', 'Edit secret', 'Primary token', 'value="cred_1"', $owner_secret_id, $repo_secret_id )
				);
				self::assert_contains_all( $no_authority_html, array( 'Set up', 'Signed delivery received', 'You are not permitted to manage this repository webhook.' ) );
				$no_auth_xpath = self::dom_xpath( $no_authority_html );
				foreach ( array( 'Set up', 'Validate', 'Remove' ) as $label ) {
					$this->assert_button_state( $no_auth_xpath, $label, true );
				}

				$cleanup_html = $this->render_setup(
					$this->controls(
						state_rows: self::state_rows( self::VERIFIED_AT, $owner_secret_id ),
						plugins: array( $this->release_package( 'cred_1', 'owner/one.php' ) ),
						credentials: $creds,
						webhook_profiles: array( $owner_secret_id => $owner_secret )
					),
					has_branch_consumer: false,
					has_webhook_settings: true
				);
				self::assert_contains_all( $cleanup_html, array( 'name="booster_credential_id" value=""', 'You are not permitted to manage this repository webhook.' ) );
				self::assertStringNotContainsString( 'cred_1', $cleanup_html );
				$this->assert_button_state( self::dom_xpath( $cleanup_html ), 'Remove', true );
			}
		);
	}

	private static function path_not_configured(): SecretsStorageUnavailable {
		return new SecretsStorageUnavailable( 'The encrypted Booster secrets path is not configured.', SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED );
	}

	private static function setup_available(): SecretsStorageProvisioningResult {
		return SecretsStorageProvisioningResult::setup_available( self::STORE_PATH );
	}

	/** @return array<string, CredentialProfile> */
	private static function constant_credentials(): array {
		return array( SecretsFile::CONSTANT_PROFILE => self::credential_profile( SecretsFile::CONSTANT_PROFILE, 'Env token', 'constant', true ) );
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
		return array_filter(
			array(
				'webhook_management_result'         => $result,
				'webhook_management_operation'      => $operation,
				'webhook_management_state'          => $state,
				'webhook_management_provider'       => 'gh',
				'webhook_management_repository'     => '101',
				'_ran_booster_webhook_result_nonce' => 'nonce-for-' . hash( 'sha256', $action ),
				'webhook_management_ping'           => $ping,
				'webhook_management_ping_state'     => $ping_state,
				'webhook_management_since'          => $since,
			),
			static fn ( string $value ): bool => '' !== $value
		);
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
		$webhooks_url = $controls->render_repository_webhook_setup( $provider_code, '101', $return_url, $has_branch_consumer, 'owner/repo', $row, $manual_setup_html, $has_webhook_settings );

		return array(
			'html'         => (string) ob_get_clean(),
			'webhooks_url' => $webhooks_url,
		);
	}

	/** @param array<array-key, mixed> $row */
	private function render_setup( RepositoryWebhookManagementControls $controls, bool $has_branch_consumer = true, array $row = array(), string $manual_setup_html = '', ?bool $has_webhook_settings = null, string $provider_code = 'gh', string $return_url = self::RETURN_URL ): string {
		return $this->render_setup_result( $controls, $has_branch_consumer, $row, $manual_setup_html, $has_webhook_settings, $provider_code, $return_url )['html'];
	}

	private function assert_all_buttons_blocked_by_site_notice( string $html, string $context = '' ): void {
		$xpath = self::dom_xpath( $html );
		foreach ( self::ALL_FOUR_BUTTONS as $label ) {
			$this->assert_button_state( $xpath, $label, true, self::SITE_NOTICE_ID, '' !== $context ? $context . ': ' . $label : $label );
		}
	}

	private function assert_button_state( \DOMXPath $xpath, string $label, bool $disabled, ?string $described_by_id = null, string $message = '' ): \DOMElement {
		self::assert_xpath_count( 1, $xpath, '//button[normalize-space(.)="' . $label . '"]', '' !== $message ? $message : 'Expected button: ' . $label );
		$button = self::xpath_element( $xpath, '//button[normalize-space(.)="' . $label . '"]' );
		self::assertSame( $disabled, $button->hasAttribute( 'disabled' ), $message );
		self::assertSame( $disabled ? 'true' : 'false', $button->getAttribute( 'aria-disabled' ), $message );
		if ( null !== $described_by_id ) {
			$described = preg_split( '/\s+/', trim( $button->getAttribute( 'aria-describedby' ) ) );
			self::assertContains( $described_by_id, is_array( $described ) ? $described : array(), $message );
		}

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
		bool $register = true,
		bool $use_default_can_manage = false
	): RepositoryWebhookManagementControls {
		$registry ??= new ProviderRegistry( array( new CompleteWebhookManagementCapabilityProvider( 'gh', 'GitHub' ) ) );
		$repos      = $this->package_repositories( $plugins, array(), $packages_readable );
		$database   = $this->createStub( Database::class );
		if ( ! $database_ready ) {
			$database->method( 'require_ready' )->willThrowException( new \RuntimeException( 'Database unavailable.' ) );
		}
		$effective_failure = $storage_failure ?? ( $storage_ready ? null : new SecretsStorageUnavailable( 'Storage unavailable.' ) );
		$secrets           = $this->secrets_file_stub( $credentials, $webhook_profiles, $effective_failure );
		$state             = self::state_store_from_rows( $state_rows );

		$controls = new RepositoryWebhookManagementControls(
			new WebhookReadiness(
				$repos['plugin_repo'],
				$repos['theme_repo'],
				$secrets,
				$database,
				$use_default_can_manage ? null : static fn (): bool => true,
				static fn (): string => $callback_url,
				secrets_storage: $this->provisioner_stub( $provisioning_status )
			),
			$state,
			$secrets,
			$this->createStub( AdminInteractionFacade::class ),
			$registry,
			dirname( __DIR__, 3 ) . '/',
			'https://example.test/wp-content/plugins/ran-booster/',
			new ManagedPackageWebhookAuthorityResolver( $repos['plugin_repo'], $repos['theme_repo'] )
		);
		if ( $register ) {
			$controls->register();
		}

		return $controls;
	}

	private function branch_package( string $credential_id ): Package {
		return $this->package_stub( 'owner/one.php', 'owner/repo', '101', $credential_id, PackageSource::BRANCH, DeploymentPolicy::AUTOMATIC );
	}

	private function release_package( string $credential_id, string $identifier = 'owner/release.php' ): Package {
		return $this->package_stub( $identifier, 'owner/repo', '101', $credential_id, PackageSource::RELEASE_ASSET, DeploymentPolicy::MANUAL );
	}
}
