<?php
/**
 * Capability, nonce, escaping, and secret-mode view tests for views/provider/manual-setup.php.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Tests\Support\DomXPathTrait;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Verifies capability gating, target-bound secret nonces, secret mode visibility, and XSS escaping in manual-setup.php. */
final class ManualWebhookSetupViewTest extends TestCase {
	use AssertsMarkupStrings;
	use DomXPathTrait;

	#[Before]
	protected function grant_credential_authority(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
	}

	#[After]
	protected function clear_capabilities(): void {
		unset( $GLOBALS['ran_booster_test_capabilities'] );
	}

	#[TestWith( array( true, false ), 'missing activate_plugins' )]
	#[TestWith( array( false, true ), 'missing manage_options' )]
	public function test_manual_setup_enforces_credential_authority_capability_gates_individually( bool $manage_options, bool $activate_plugins ): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => $manage_options,
			'activate_plugins' => $activate_plugins,
		);
		$html                                     = $this->render_manual( $this->base_setup() );

		self::assertStringContainsString( 'You do not have sufficient permissions to manage Booster credentials.', $html );
		self::assert_omits_all( $html, array( '<form', '<select', 'save-webhook-profile', 'Repo hook' ) );
	}

	public function test_manual_setup_enforces_replace_non_replaceable_new_empty_and_disabled_secret_modes(): void {
		$setup        = $this->base_setup();
		$replace_html = $this->render_manual( $setup );
		$rep_nonce    = wp_create_nonce( ProviderProfileAdminController::nonce_action( 'save-webhook-profile', 'gh', 'wh_repo_1' ) );
		self::assert_contains_all( $replace_html, array( 'value="__replace__" data-profile-id="wh_repo_1" data-profile-nonce="' . $rep_nonce . '"', 'name="ran_booster[target]" value="Owner/Repo" data-ran-booster-manual-secret-target', 'data-ran-booster-manual-secret-editor data-webhook-secret-tools data-copy-value-tools hidden>' ) );
		self::assert_xpath_count( 1, self::dom_xpath( $replace_html ), '//input[@id="ran-booster-manual-webhook-secret" and @type="password" and @required]' );

		self::assert_omits_all( $this->render_manual( array( 'repository_profile' => null ) + $setup ), array( 'value="__new__"', 'value="__replace__"', 'data-ran-booster-manual-secret-form' ) );

		$owner_only = array(
			'profiles'            => array( $setup['profiles'][1] ),
			'selected_profile_id' => 'wh_owner_1',
			'repository_profile'  => null,
		) + $setup;
		self::assert_contains_all( $this->render_manual( $owner_only ), array( '>New repository secret</option>', 'name="ran_booster[id]" value="" data-ran-booster-manual-secret-id' ) );

		$empty        = array(
			'profiles'            => array(),
			'selected_profile_id' => '',
		) + $owner_only;
		$create_nonce = wp_create_nonce( ProviderProfileAdminController::nonce_action( 'save-webhook-profile', 'gh' ) );
		self::assert_contains_all( $this->render_manual( $empty ), array( 'value="__new__" data-profile-id="" data-profile-nonce="' . $create_nonce . '"', 'data-ran-booster-manual-secret-editor data-webhook-secret-tools data-copy-value-tools>' ) );
		self::assert_omits_all( $this->render_manual( array( 'can_save_secret' => false ) + $empty ), array( 'data-ran-booster-manual-secret-form', 'Save webhook secret' ) );
	}

	public function test_manual_setup_escapes_provider_repository_errors_and_external_link_url(): void {
		$html = $this->render_manual(
			array(
				'provider_label' => 'Forge <script>alert(1)</script>',
				'repository'     => 'owner/"repo"<x>',
				'webhooks_url'   => 'https://example.test/hooks?a=1&b="2"',
				'secret_error'   => 'Secret <img src=x>',
				'form_error'     => 'Form <script>bad</script>',
			) + $this->base_setup()
		);

		self::assert_omits_all( $html, array( '<script>', '<img src=x>' ) );
		self::assert_contains_all( $html, array( 'Forge &lt;script&gt;alert(1)&lt;/script&gt;', 'Secret &lt;img src=x&gt;', 'Form &lt;script&gt;bad&lt;/script&gt;', 'target="_blank" rel="noopener noreferrer"', 'aria-invalid="true" autofocus' ) );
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
