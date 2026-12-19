<?php
/**
 * Rendered-DOM tests for the no-JS confirmation step view and projection.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\ButtonClasses;
use RAN\Admin\CredentialProfileService;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Admin\ProviderSettingsPresenter;
use ReflectionClass;
use ReflectionMethod;


require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class NoJsConfirmActionTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$_GET = array();
		unset( $GLOBALS['ran_booster_test_capabilities'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_unused_credential_confirm_step_renders_heading_cancel_link_and_confirmed_post_form(): void {
		$_GET = array(
			'ran_booster_confirm' => 'delete-credential',
			'confirm_id'          => 'cred_unused',
		);

		$confirm = $this->project_confirm_action(
			'credentials',
			array(
				array(
					'id'                    => 'cred_unused',
					'label'                 => 'Deployment token',
					'editable'              => true,
					'public_lookup_default' => true,
					'usage'                 => array(
						'available' => true,
						'total'     => 0,
						'packages'  => array(),
					),
				),
			)
		);

		self::assertNotNull( $confirm );
		self::assertSame( 'delete-credential', $confirm['kind'] );
		self::assertSame( 'Delete Deployment token?', $confirm['heading'] );
		self::assertTrue( $confirm['can_confirm'] );

		$xpath = $this->xpath( $this->render_confirm( $confirm, false, true ) );
		self::assertSame( 'Delete Deployment token?', trim( (string) $xpath->evaluate( 'string(//h3[@id="ran-booster-confirm-action-heading"])' ) ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//h2)' ), 'Confirmation rendered below views/provider.php uses h3 rather than duplicating page-level h2.' );
		self::assertSame( '1', $xpath->evaluate( 'string(//input[@name="ran_booster[confirmed]"]/@value)' ) );
		self::assertSame( 'delete-access-profile', $xpath->evaluate( 'string(//input[@name="ran_booster[action]"]/@value)' ) );
		self::assertSame(
			ProviderProfileAdminController::nonce_action( 'delete-access-profile', 'gh', 'cred_unused' ),
			$xpath->evaluate( 'string(//input[@name="_wpnonce"]/@value)' )
		);
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials', $xpath->evaluate( 'string(//a[@data-ran-booster-confirm-cancel]/@href)' ) );
		self::assertSame( ButtonClasses::for( 'neutral', 'outline', false, true ), $xpath->evaluate( 'string(//a[@data-ran-booster-confirm-cancel]/@class)' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//button[@data-ran-booster-confirm-submit][@disabled])' ) );
		self::assertSame( 'Delete', trim( (string) $xpath->evaluate( 'string(//button[@data-ran-booster-confirm-submit])' ) ) );
		self::assertStringContainsString( 'public repository lookup', $xpath->evaluate( 'string(//section)' ) );
		self::assertStringContainsString(
			'Deleting removes the credential from Booster’s encrypted store on this site only. Revoke the token at the Git provider to invalidate it everywhere, including copies in backups.',
			$xpath->evaluate( 'string(//section)' )
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_sole_in_use_credential_offers_default_public_replacement_while_unverifiable_stays_blocked(): void {
		$_GET = array(
			'ran_booster_confirm' => 'delete-credential',
			'confirm_id'          => 'cred_in_use',
		);

		$in_use = $this->project_confirm_action(
			'credentials',
			array(
				array(
					'id'                    => 'cred_in_use',
					'label'                 => 'Active key',
					'editable'              => true,
					'public_lookup_default' => false,
					'usage'                 => array(
						'available' => true,
						'total'     => 1,
						'packages'  => array(
							array(
								'type'         => 'plugin',
								'identifier'   => 'acme/plugin.php',
								'display_name' => 'Acme Plugin',
								'installed'    => true,
								'edit_url'     => 'admin.php?page=ran-booster-plugins&package=acme%2Fplugin.php',
							),
						),
					),
				),
			)
		);

		self::assertNotNull( $in_use );
		self::assertTrue( $in_use['can_confirm'] );
		self::assertContains( 'This credential is used by 1 managed package.', $in_use['descriptions'] );
		self::assertSame(
			array(
				array(
					'id'    => CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT,
					'label' => 'Default / public repository',
				),
			),
			$in_use['replacement_options'] ?? array()
		);
		$xpath = $this->xpath( $this->render_confirm( $in_use, false, true ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//div[@aria-labelledby])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[contains(@class, "ran-booster-delete-credential-packages") and @aria-labelledby])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//button[@data-ran-booster-confirm-submit][@disabled])' ) );
		self::assertSame( 'Acme Plugin', trim( (string) $xpath->evaluate( 'string(//a[contains(@class, "ran-booster-delete-credential-package-link")])' ) ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//select[@name="ran_booster[replacement_id]"]/option[@value="' . CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT . '"])' ) );

		$unverifiable = $this->project_confirm_action(
			'credentials',
			array(
				array(
					'id'                    => 'cred_in_use',
					'label'                 => 'Active key',
					'editable'              => true,
					'public_lookup_default' => false,
					'usage'                 => array(
						'available' => false,
						'total'     => null,
						'packages'  => array(),
					),
				),
			)
		);

		self::assertNotNull( $unverifiable );
		self::assertFalse( $unverifiable['can_confirm'] );
		$unverifiable_xpath = $this->xpath( $this->render_confirm( $unverifiable, false, true ) );
		self::assertSame( 1.0, $unverifiable_xpath->evaluate( 'count(//button[@data-ran-booster-confirm-submit][@disabled])' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_in_use_credential_confirm_step_offers_one_replacement_when_another_credential_exists(): void {
		$_GET = array(
			'ran_booster_confirm' => 'delete-credential',
			'confirm_id'          => 'cred_in_use',
		);

		$confirm = $this->project_confirm_action(
			'credentials',
			array(
				array(
					'id'                    => 'cred_in_use',
					'label'                 => 'Active key',
					'editable'              => true,
					'configured'            => true,
					'public_lookup_default' => false,
					'usage'                 => array(
						'available' => true,
						'total'     => 3,
						'packages'  => array(
							array(
								'type'         => 'plugin',
								'identifier'   => 'acme/plugin.php',
								'display_name' => 'Acme Plugin',
								'installed'    => true,
								'edit_url'     => 'admin.php?page=ran-booster-plugins&package=acme%2Fplugin.php',
							),
							array(
								'type'         => 'theme',
								'identifier'   => 'acme-theme',
								'display_name' => 'Acme Theme',
								'installed'    => true,
								'edit_url'     => 'admin.php?page=ran-booster-themes&package=acme-theme',
							),
							array(
								'type'       => 'theme',
								'identifier' => 'missing-theme',
								'installed'  => false,
								'edit_url'   => null,
							),
						),
					),
				),
				array(
					'id'         => 'cred_backup',
					'label'      => 'Backup key',
					'editable'   => true,
					'configured' => true,
					'usage'      => array(
						'available' => true,
						'total'     => 0,
						'packages'  => array(),
					),
				),
			)
		);

		self::assertNotNull( $confirm );
		self::assertTrue( $confirm['can_confirm'] );
		self::assertContains( 'This credential is used by 3 managed packages.', $confirm['descriptions'] );
		$confirm_xpath = $this->xpath( $this->render_confirm( $confirm, false, true ) );
		self::assertSame( 'Acme Plugin', trim( (string) $confirm_xpath->evaluate( 'string((//a[contains(@class, "ran-booster-delete-credential-package-link")])[1])' ) ) );
		self::assertSame( 'Acme Theme', trim( (string) $confirm_xpath->evaluate( 'string((//a[contains(@class, "ran-booster-delete-credential-package-link")])[2])' ) ) );
		self::assertSame( 'missing-theme (not installed)', trim( (string) $confirm_xpath->evaluate( 'string(//span[contains(@class, "ran-booster-delete-credential-package-link--unavailable")])' ) ) );
		self::assertSame(
			array(
				array(
					'id'    => CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT,
					'label' => 'Default / public repository',
				),
				array(
					'id'    => 'cred_backup',
					'label' => 'Backup key',
				),
			),
			$confirm['replacement_options'] ?? array()
		);

		$confirm['replacement_error'] = 'Choose a replacement before deleting.';
		$html                         = $this->render_confirm( $confirm, false, true );
		$xpath                        = $this->xpath( $html );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//button[@data-ran-booster-confirm-submit][@disabled])' ) );
		self::assertSame( 'Choose a replacement', trim( (string) $xpath->evaluate( 'string(//select[@name="ran_booster[replacement_id]"]/option[1])' ) ) );
		self::assertSame( CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT, $xpath->evaluate( 'string(//select[@name="ran_booster[replacement_id]"]/option[2]/@value)' ) );
		self::assertSame( 'Default / public repository', trim( (string) $xpath->evaluate( 'string(//select[@name="ran_booster[replacement_id]"]/option[2])' ) ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//select[@name="ran_booster[replacement_id]"]/option[@value="cred_backup"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//select[@name="ran_booster[replacement_id]"]/option[@value="cred_in_use"])' ) );
		self::assertSame( 'true', $xpath->evaluate( 'string(//select[@id="ran-booster-confirm-action-replacement"]/@aria-invalid)' ) );
		self::assertSame( 'ran-booster-confirm-action-replacement-error ran-booster-confirm-action-replacement-help', $xpath->evaluate( 'string(//select[@id="ran-booster-confirm-action-replacement"]/@aria-describedby)' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//select[@id="ran-booster-confirm-action-replacement"][@autofocus])' ) );
		self::assertSame(
			'Choose a replacement before deleting.',
			trim( (string) $xpath->evaluate( 'string(//p[@id="ran-booster-confirm-action-replacement-error"])' ) )
		);
		self::assertLessThan(
			strpos( $html, 'id="ran-booster-confirm-action-replacement-help"' ),
			strpos( $html, 'id="ran-booster-confirm-action-replacement-error"' )
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_delete_credential_confirm_step_offers_public_lookup_transfer_when_in_use_with_saved_replacement(): void {
		$_GET = array(
			'ran_booster_confirm' => 'delete-credential',
			'confirm_id'          => 'cred_in_use',
		);

		$confirm = $this->project_confirm_action(
			'credentials',
			array(
				array(
					'id'                    => 'cred_in_use',
					'label'                 => 'Active key',
					'editable'              => true,
					'configured'            => true,
					'public_lookup_default' => true,
					'usage'                 => array(
						'available' => true,
						'total'     => 1,
						'packages'  => array(
							array(
								'type'         => 'plugin',
								'identifier'   => 'acme/plugin.php',
								'display_name' => 'Acme Plugin',
								'installed'    => true,
								'edit_url'     => 'admin.php?page=ran-booster-plugins&package=acme%2Fplugin.php',
							),
						),
					),
				),
				array(
					'id'         => 'cred_backup',
					'label'      => 'Backup key',
					'editable'   => true,
					'configured' => true,
					'usage'      => array(
						'available' => true,
						'total'     => 0,
						'packages'  => array(),
					),
				),
			)
		);

		self::assertNotNull( $confirm );
		self::assertIsArray( $confirm['transfer_public_lookup'] ?? null );
		$xpath = $this->xpath( $this->render_confirm( $confirm, false, true ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@name="ran_booster[transfer_public_lookup]"][@type="checkbox"][@value="1"][@checked])' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_swap_credential_confirm_step_renders_primary_action_target_select_and_public_lookup_transfer(): void {
		$_GET = array(
			'ran_booster_confirm' => 'swap-credential',
			'confirm_id'          => 'cred_old',
		);

		$rows = array(
			array(
				'id'                    => 'cred_old',
				'label'                 => 'Expired PAT',
				'editable'              => true,
				'configured'            => true,
				'public_lookup_default' => true,
				'usage'                 => array(
					'available' => true,
					'total'     => 2,
					'packages'  => array(
						array(
							'type'         => 'plugin',
							'identifier'   => 'acme/plugin.php',
							'display_name' => 'Acme Plugin',
							'installed'    => true,
							'edit_url'     => 'admin.php?page=ran-booster-plugins&package=acme%2Fplugin.php',
						),
					),
				),
			),
			array(
				'id'         => 'cred_new',
				'label'      => 'Fine-grained PAT',
				'editable'   => true,
				'configured' => true,
				'usage'      => array(
					'available' => true,
					'total'     => 0,
					'packages'  => array(),
				),
			),
		);

		$confirm = $this->project_confirm_action( 'credentials', $rows );
		self::assertNotNull( $confirm );
		self::assertSame( 'swap-credential', $confirm['kind'] );
		self::assertSame( 'Swap consumers for Expired PAT', $confirm['heading'] );
		self::assertSame( 'primary', $confirm['confirm_intent'] ?? null );
		self::assertTrue( $confirm['can_confirm'] );

		$xpath = $this->xpath( $this->render_confirm( $confirm, false, true ) );
		self::assertSame( 'swap-access-profile', $xpath->evaluate( 'string(//input[@name="ran_booster[action]"]/@value)' ) );
		self::assertSame( '1', $xpath->evaluate( 'string(//input[@name="ran_booster[confirmed]"]/@value)' ) );
		self::assertSame( 'Swap consumers', trim( (string) $xpath->evaluate( 'string(//button[@data-ran-booster-confirm-submit])' ) ) );
		self::assertSame( ButtonClasses::primary(), $xpath->evaluate( 'string(//button[@data-ran-booster-confirm-submit]/@class)' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//select[@name="ran_booster[replacement_id]"]/option[@value="cred_new"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//select[@name="ran_booster[replacement_id]"]/option[@value="cred_old"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//select[@name="ran_booster[replacement_id]"]/option[@value="' . CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT . '"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@name="ran_booster[transfer_public_lookup]"][@type="checkbox"][@checked])' ) );

		// Swap confirmation is unavailable when only 1 configured credential exists.
		self::assertNull( $this->project_confirm_action( 'credentials', array( $rows[0] ) ) );

		// Public-lookup-only swap (0 connected packages) omits :default and posts hidden transfer_public_lookup=1.
		$rows[0]['usage'] = array(
			'available' => true,
			'total'     => 0,
			'packages'  => array(),
		);
		$public_only      = $this->project_confirm_action( 'credentials', $rows );
		self::assertNotNull( $public_only );
		$public_xpath = $this->xpath( $this->render_confirm( $public_only, false, true ) );
		self::assertSame( 0.0, $public_xpath->evaluate( 'count(//select[@name="ran_booster[replacement_id]"]/option[@value="' . CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT . '"])' ) );
		self::assertSame( '1', $public_xpath->evaluate( 'string(//input[@type="hidden"][@name="ran_booster[transfer_public_lookup]"]/@value)' ) );

		// Unauthorized users never get a swap confirmation step.
		$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
		self::assertNull( $this->project_confirm_action( 'credentials', $rows ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_webhook_secret_confirm_step_renders_and_unauthorized_or_read_only_requests_are_ignored(): void {
		$_GET = array(
			'ran_booster_confirm' => 'delete-webhook-secret',
			'confirm_id'          => 'wh_secret_1',
		);

		$rows    = array(
			array(
				'id'                  => 'wh_secret_1',
				'label'               => 'Org hook secret',
				'editable'            => true,
				'delete_confirmation' => 'Remove this local secret? 2 managed packages may be affected. Remote Git provider webhooks will not be removed.',
			),
		);
		$confirm = $this->project_confirm_action( 'signing-secrets', array(), $rows );
		self::assertNotNull( $confirm );
		self::assertSame( 'Delete Org hook secret?', $confirm['heading'] );
		self::assertTrue( $confirm['can_confirm'] );

		$xpath = $this->xpath( $this->render_confirm( $confirm, false, true ) );
		self::assertSame( 'delete-webhook-profile', $xpath->evaluate( 'string(//input[@name="ran_booster[action]"]/@value)' ) );
		self::assertSame( '1', $xpath->evaluate( 'string(//input[@name="ran_booster[confirmed]"]/@value)' ) );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets', $xpath->evaluate( 'string(//a[@data-ran-booster-confirm-cancel]/@href)' ) );

		// File-mods-disabled or missing capability never projects a confirm view.
		self::assertNull( $this->project_confirm_action( 'signing-secrets', array(), $rows, false, true ) );
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		self::assertNull( $this->project_confirm_action( 'signing-secrets', array(), $rows ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_native_credential_field_error_renders_validity_indicator_above_help_with_aria_attributes(): void {
		$provider                = array(
			'code'             => 'gh',
			'label'            => 'GitHub',
			'credential_kinds' => array(
				array(
					'code'               => 'token',
					'label'              => 'Token',
					'secret_label'       => 'Token',
					'secret_placeholder' => '',
					'fields'             => array(),
				),
			),
			'webhook_scopes'   => array(),
		);
		$has_credential_settings = true;
		$has_webhook_settings    = false;
		$webhook_profiles        = array();
		$credentials_url         = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials';
		$credential_form         = array(
			'open'          => true,
			'draft'         => true,
			'id'            => '',
			'label'         => 'Deploy',
			'kind'          => 'token',
			'configuration' => array(),
			'expires_on'    => '',
			'provider_max'  => '',
			'self_destruct' => false,
			'field_errors'  => array(
				'secret' => 'Enter the credential secret.',
			),
		);
		$credential_form_error   = 'Enter the credential secret.';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
		$html = (string) ob_get_clean();

		$xpath = $this->xpath( $html );
		self::assertSame( 'true', $xpath->evaluate( 'string(//input[@id="ran-booster-access-secret"]/@aria-invalid)' ) );
		self::assertSame( 'ran-booster-access-secret-error ran-booster-access-secret-help', $xpath->evaluate( 'string(//input[@id="ran-booster-access-secret"]/@aria-describedby)' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-access-secret"][@autofocus])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//p[@id="ran-booster-access-secret-error"][@hidden])' ) );
		self::assertSame( 'Enter the credential secret.', trim( (string) $xpath->evaluate( 'string(//p[@id="ran-booster-access-secret-error"])' ) ) );
		// Single field error hides the duplicate top error notice.
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-access-profile-error"][@hidden])' ) );
		// ValidityIndicator precedes the help text inside the field wrapper.
		self::assertLessThan(
			strpos( $html, 'id="ran-booster-access-secret-help"' ),
			strpos( $html, 'id="ran-booster-access-secret-error"' )
		);
	}

	public function test_provider_modal_cancel_controls_use_neutral_outline_button_classes(): void {
		$provider                = array(
			'code'             => 'gh',
			'label'            => 'GitHub',
			'credential_kinds' => array(
				array(
					'code'               => 'token',
					'label'              => 'Token',
					'secret_label'       => 'Token',
					'secret_placeholder' => '',
					'fields'             => array(),
				),
			),
			'webhook_scopes'   => array(
				array(
					'code'               => 'repository',
					'label'              => 'Repository',
					'requires_target'    => true,
					'target_label'       => 'Repository',
					'target_placeholder' => 'owner/repo',
					'description'        => '',
				),
			),
		);
		$has_credential_settings = true;
		$has_webhook_settings    = true;
		$webhook_profiles        = array();
		$credentials_url         = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials';
		$credential_form         = array(
			'open'          => false,
			'draft'         => false,
			'id'            => '',
			'label'         => '',
			'kind'          => 'token',
			'configuration' => array(),
			'expires_on'    => '',
			'provider_max'  => '',
			'self_destruct' => false,
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
		$html = (string) ob_get_clean();

		$xpath = $this->xpath( $html );
		self::assertSame( ButtonClasses::for( 'neutral', 'outline', false, true ), $xpath->evaluate( 'string(//a[@data-credential-cancel]/@class)' ) );
		self::assertSame( ButtonClasses::for( 'neutral', 'outline' ), $xpath->evaluate( 'string(//button[@data-delete-credential-cancel]/@class)' ) );
		self::assertSame( ButtonClasses::for( 'neutral', 'outline' ), $xpath->evaluate( 'string(//button[@data-webhook-cancel]/@class)' ) );
		self::assertSame(
			'ran-booster-delete-access-modal-description',
			$xpath->evaluate( 'string(//form[@id="ran-booster-delete-access-profile-form"]/@aria-describedby)' )
		);
		self::assertStringContainsString(
			'Deleting removes the credential from Booster’s encrypted store on this site only. Revoke the token at the Git provider to invalidate it everywhere, including copies in backups.',
			$xpath->evaluate( 'string(//p[@id="ran-booster-delete-access-modal-description"])' )
		);
	}

	public function test_remove_webhook_no_js_confirm_page_renders_heading_cancel_and_confirmed_post_fields(): void {
		$return_url     = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=repo-1&repository_view=branch';
		$confirm_action = array(
			'kind'          => 'remove-webhook',
			'heading'       => 'Remove webhook for RocketsAreNostalgic/example?',
			'descriptions'  => array(
				'Remove this webhook from the repository? Booster will delete the webhook on GitHub and remove any signing secret Booster created for it.',
			),
			'packages'      => array(),
			'can_confirm'   => true,
			'confirm_label' => 'Remove',
			'cancel_url'    => $return_url,
			'form_action'   => 'https://example.test/wp-admin/admin-post.php?action=ran_booster_manage_repository_webhook&_wpnonce=fresh-nonce',
			'nonce_action'  => null,
			'hidden_fields' => array(
				'action'                                  => 'ran_booster_manage_repository_webhook',
				'provider_code'                           => 'gh',
				'repository_id'                           => 'repo-1',
				'booster_credential_id'                   => 'cred_1',
				'return_url'                              => $return_url,
				'repository_webhook_management_operation' => 'remove',
				'ran_booster_confirmed'                   => '1',
			),
		);

		$html  = $this->render_confirm( $confirm_action, true, false );
		$xpath = $this->xpath( $html );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@class="ran-booster-card"]/div[contains(@class,"ran-booster-card__surface")]/div[@class="ran-booster-card__content"]/section[@class="ran-booster-confirm-action"])' ) );
		self::assertSame(
			'Remove webhook for RocketsAreNostalgic/example?',
			trim( (string) $xpath->evaluate( 'string(//h2)' ) )
		);
		self::assertSame(
			$return_url,
			$xpath->evaluate( 'string(//a[normalize-space()="Cancel"]/@href)' )
		);
		self::assertSame(
			'Remove',
			trim( (string) $xpath->evaluate( 'string(//button[@type="submit"])' ) )
		);
		self::assertSame(
			'1',
			$xpath->evaluate( 'string(//input[@name="ran_booster_confirmed"]/@value)' )
		);
		self::assertSame(
			'remove',
			$xpath->evaluate( 'string(//input[@name="repository_webhook_management_operation"]/@value)' )
		);
		self::assertStringContainsString(
			'_wpnonce=fresh-nonce',
			$xpath->evaluate( 'string(//form/@action)' )
		);
		self::assertStringNotContainsString(
			'Revoke the token at the Git provider',
			$xpath->evaluate( 'string(//section)' )
		);
	}

	/**
	 * @param list<array<string, mixed>> $credential_rows
	 * @param list<array<string, mixed>> $webhook_rows
	 * @return array<string, mixed>|null
	 */
	private function project_confirm_action(
		string $view,
		array $credential_rows = array(),
		array $webhook_rows = array(),
		bool $storage_unavailable = false,
		bool $file_mods_disabled = false
	): ?array {
		return ( new \RAN\Admin\ProviderProfileListPresenter() )->confirm_action(
			'gh',
			'GitHub',
			$view,
			$credential_rows,
			$webhook_rows,
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials',
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets',
			$storage_unavailable,
			$file_mods_disabled
		);
	}

	/** @param array<string, mixed> $confirm_action */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- Included view reads local variables.
	private function render_confirm( array $confirm_action, bool $is_repository_detail, bool $provider_is_card ): string {
		$package_type_labels = array(
			'plugin' => 'Plugin',
			'theme'  => 'Theme',
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/confirm-action.php';

		return (string) ob_get_clean();
	}

	private function xpath( string $html ): DOMXPath {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return new DOMXPath( $document );
	}
}
