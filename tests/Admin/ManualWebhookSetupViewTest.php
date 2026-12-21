<?php
/**
 * Capability, nonce, escaping, and secret-mode view tests for views/provider/manual-setup.php.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use RAN\Admin\ProviderProfileAdminController;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class ManualWebhookSetupViewTest extends TestCase {
	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_test_capabilities'] );
	}

	public function test_manual_setup_enforces_credential_authority_capability_gates_individually(): void {
		foreach ( array(
			'missing activate_plugins' => array(
				'manage_options'   => true,
				'activate_plugins' => false,
			),
			'missing manage_options'   => array(
				'manage_options'   => false,
				'activate_plugins' => true,
			),
		) as $label => $caps ) {
			$GLOBALS['ran_booster_test_capabilities'] = $caps;
			$html                                     = $this->render_manual( $this->base_setup() );

			self::assertStringContainsString( 'You do not have sufficient permissions to manage Booster credentials.', $html, $label );
			self::assertStringNotContainsString( '<form', $html, $label );
			self::assertStringNotContainsString( '<select', $html, $label );
			self::assertStringNotContainsString( 'save-webhook-profile', $html, $label );
			self::assertStringNotContainsString( 'Repo hook', $html, $label );
		}
	}

	public function test_manual_setup_enforces_replace_non_replaceable_new_empty_and_disabled_secret_modes(): void {
		// 1. Replaceable repository profile: saved secret selected initially, editor hidden, replace option carries target-bound nonce.
		$setup        = $this->base_setup();
		$replace_html = $this->render_manual( $setup );
		$rep_nonce    = wp_create_nonce( ProviderProfileAdminController::nonce_action( 'save-webhook-profile', 'gh', 'wh_repo_1' ) );
		self::assertStringContainsString( 'value="__replace__" data-profile-id="wh_repo_1" data-profile-nonce="' . $rep_nonce . '"', $replace_html );
		self::assertStringContainsString( 'name="ran_booster[target]" value="Owner/Repo" data-ran-booster-manual-secret-target', $replace_html );
		self::assertStringContainsString( 'data-ran-booster-manual-secret-editor data-webhook-secret-tools data-copy-value-tools hidden>', $replace_html );
		$dom = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $replace_html );
		libxml_clear_errors();
		$xpath = new \DOMXPath( $dom );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-manual-webhook-secret" and @type="password" and @required])' ) );

		// 2. Non-replaceable repository profile (e.g. Booster-created): omits New, Replace, and editable form.
		$non_replaceable                       = $setup;
		$non_replaceable['repository_profile'] = null;
		$non_rep_html                          = $this->render_manual( $non_replaceable );
		self::assertStringNotContainsString( 'value="__new__"', $non_rep_html );
		self::assertStringNotContainsString( 'value="__replace__"', $non_rep_html );
		self::assertStringNotContainsString( 'data-ran-booster-manual-secret-form', $non_rep_html );

		// 3. Owner-only profile (no repository secret yet): offers New repository secret with empty id.
		$owner_only                        = $setup;
		$owner_only['profiles']            = array( $setup['profiles'][1] );
		$owner_only['selected_profile_id'] = 'wh_owner_1';
		$owner_only['repository_profile']  = null;
		$owner_html                        = $this->render_manual( $owner_only );
		self::assertStringContainsString( '>New repository secret</option>', $owner_html );
		self::assertStringContainsString( 'name="ran_booster[id]" value="" data-ran-booster-manual-secret-id', $owner_html );

		// 4. No saved secrets: New repository secret selected initially, editor visible, create nonce bound.
		$empty                        = $owner_only;
		$empty['profiles']            = array();
		$empty['selected_profile_id'] = '';
		$empty_html                   = $this->render_manual( $empty );
		$create_nonce                 = wp_create_nonce( ProviderProfileAdminController::nonce_action( 'save-webhook-profile', 'gh' ) );
		self::assertStringContainsString( 'value="__new__" data-profile-id="" data-profile-nonce="' . $create_nonce . '"', $empty_html );
		self::assertStringContainsString( 'data-ran-booster-manual-secret-editor data-webhook-secret-tools data-copy-value-tools>', $empty_html );

		// 5. Saving disabled without reason: omits editable form and Save button.
		$disabled                    = $empty;
		$disabled['can_save_secret'] = false;
		$disabled_html               = $this->render_manual( $disabled );
		self::assertStringNotContainsString( 'data-ran-booster-manual-secret-form', $disabled_html );
		self::assertStringNotContainsString( 'Save webhook secret', $disabled_html );
	}

	public function test_manual_setup_escapes_provider_repository_errors_and_external_link_url(): void {
		$setup                   = $this->base_setup();
		$setup['provider_label'] = 'Forge <script>alert(1)</script>';
		$setup['repository']     = 'owner/"repo"<x>';
		$setup['webhooks_url']   = 'https://example.test/hooks?a=1&b="2"';
		$setup['secret_error']   = 'Secret <img src=x>';
		$setup['form_error']     = 'Form <script>bad</script>';
		$html                    = $this->render_manual( $setup );

		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringNotContainsString( '<img src=x>', $html );
		self::assertStringContainsString( 'Forge &lt;script&gt;alert(1)&lt;/script&gt;', $html );
		self::assertStringContainsString( 'Secret &lt;img src=x&gt;', $html );
		self::assertStringContainsString( 'Form &lt;script&gt;bad&lt;/script&gt;', $html );
		self::assertStringContainsString( 'target="_blank" rel="noopener noreferrer"', $html );
		self::assertStringContainsString( 'aria-invalid="true" autofocus', $html );
	}

	/** @return array<string, mixed> */
	private function base_setup(): array {
		return array(
			'provider_code'         => 'gh',
			'provider_label'        => 'GitHub',
			'repository'            => 'owner/repo',
			'webhooks_url'          => 'https://github.com/owner/repo/settings/hooks',
			'payload_url'           => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
			'event'                 => 'Just the push event',
			'profiles'              => array(
				array(
					'id'            => 'wh_repo_1',
					'label'         => 'Repo hook',
					'scope'         => 'repository',
					'scope_label'   => 'Repository',
					'is_repository' => true,
				),
				array(
					'id'            => 'wh_owner_1',
					'label'         => 'Org hook',
					'scope'         => 'owner',
					'scope_label'   => 'Owner',
					'is_repository' => false,
				),
			),
			'selected_profile_id'   => 'wh_repo_1',
			'repository_profile'    => array(
				'id'     => 'wh_repo_1',
				'label'  => 'Repo hook',
				'target' => 'Owner/Repo',
			),
			'can_save_secret'       => true,
			'save_disabled_reason'  => '',
			'storage_setup_on_save' => false,
			'interaction_values'    => '{}',
			'field_prefix'          => 'ran-booster-manual-webhook',
		);
	}

	/** @param array<string, mixed> $manual_setup */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Caller-bound variable read by views/provider/manual-setup.php.
	private function render_manual( array $manual_setup ): string {
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/manual-setup.php';
		return (string) ob_get_clean();
	}
}
