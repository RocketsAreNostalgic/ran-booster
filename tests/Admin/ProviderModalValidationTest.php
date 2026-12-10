<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
final class ProviderModalValidationTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();
		require_once __DIR__ . '/AdminViewWordPressFunctions.php';
	}

	public function test_provider_modals_mark_always_required_labels_and_show_visible_credential_secret_hint(): void {
		$has_credential_settings = true;
		$has_webhook_settings    = true;
		$provider                = array(
			'code'             => 'bb',
			'label'            => 'Bitbucket',
			'credential_kinds' => array(
				array(
					'code'               => 'api-token',
					'label'              => 'API token',
					'secret_label'       => 'API token',
					'secret_placeholder' => 'Paste token',
					'fields'             => array(
						array(
							'key'         => 'account_email',
							'label'       => 'Account email',
							'type'        => 'email',
							'placeholder' => 'name@example.com',
							'description' => 'Account email for this token.',
							'required'    => true,
						),
						array(
							'key'         => 'optional_note',
							'label'       => 'Workspace note',
							'type'        => 'text',
							'placeholder' => '',
							'description' => '',
							'required'    => false,
						),
					),
				),
			),
			'webhook_scopes'   => array(
				array(
					'code'               => 'repository',
					'label'              => 'Repository',
					'requires_target'    => true,
					'target_label'       => 'Repository',
					'target_placeholder' => 'owner/repo',
					'description'        => 'Choose a managed repository.',
				),
			),
		);
		$webhook_profiles        = array();
		$managed_repositories    = array(
			'owners'       => array(),
			'repositories' => array(),
		);
		$credentials_url         = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=bb&view=credentials';
		$credential_form         = array(
			'open'          => false,
			'id'            => '',
			'label'         => '',
			'kind'          => 'api-token',
			'configuration' => array(),
			'expires_on'    => '',
			'provider_max'  => '',
			'self_destruct' => false,
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<label>Label (required) <input id="ran-booster-access-label"', $html );
		self::assertStringContainsString( '<label>Label (required) <input id="ran-booster-webhook-label"', $html );
		self::assertStringContainsString( '<label>Account email (required) <input id="ran-booster-access-config-account_email"', $html );
		self::assertStringContainsString( '<label>Workspace note <input id="ran-booster-access-config-optional_note"', $html );
		self::assertStringContainsString( '<span class="ran-booster-webhook-target-label">Target (required)</span>', $html );
		self::assertStringContainsString( '<span id="ran-booster-access-secret-help" class="description ran-booster-secret-help"', $html );
		self::assertStringNotContainsString( 'class="screen-reader-text ran-booster-secret-help"', $html );
		self::assertStringContainsString( '>Required when adding.</span>', $html );
		self::assertLessThan(
			strpos( $html, 'id="ran-booster-access-secret-help"' ),
			strpos( $html, 'id="ran-booster-access-secret-error"' )
		);
	}

	public function test_manual_setup_renders_required_secret_label_and_populates_server_validity_indicator(): void {
		$manual_setup = array(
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
			'secret_error'          => 'Enter the webhook secret.',
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/manual-setup.php';
		$html = (string) ob_get_clean();

		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );

		self::assertStringContainsString( '<label for="ran-booster-manual-webhook-secret">Webhook secret (required)</label>', $html );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-ran-booster-manual-secret-editor][@hidden])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//option[@value="__replace__"][@selected])' ) );
		self::assertSame( 'true', $xpath->evaluate( 'string(//input[@id="ran-booster-manual-webhook-secret"]/@aria-invalid)' ) );
		self::assertSame(
			'ran-booster-manual-webhook-secret-error ran-booster-manual-webhook-secret-guidance',
			$xpath->evaluate( 'string(//input[@id="ran-booster-manual-webhook-secret"]/@aria-describedby)' )
		);
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-manual-webhook-secret"][@autofocus])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//input[@id="ran-booster-manual-webhook-secret"][@disabled])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//p[@id="ran-booster-manual-webhook-secret-error"][@hidden])' ) );
		self::assertSame(
			'Enter the webhook secret.',
			trim( (string) $xpath->evaluate( 'string(//p[@id="ran-booster-manual-webhook-secret-error"])' ) )
		);
		self::assertLessThan(
			strpos( $html, 'id="ran-booster-manual-webhook-secret-guidance"' ),
			strpos( $html, 'id="ran-booster-manual-webhook-secret-error"' )
		);
	}
}
