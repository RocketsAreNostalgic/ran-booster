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
use RAN\Admin\ProviderProfileListPresenter;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Contracts for no-JS confirmation projections, form controls, and modal error/cancel rendering. */
final class NoJsConfirmActionTest extends TestCase {

	private const string BASE_ADMIN_URL = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$_GET = array();
		unset( $GLOBALS['ran_booster_test_capabilities'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_unused_credential_confirm_step_renders_heading_cancel_link_and_confirmed_post_form(): void {
		$_GET    = array(
			'ran_booster_confirm' => 'delete-credential',
			'confirm_id'          => 'cred_unused',
		);
		$confirm = $this->project_confirm_action( 'credentials', array( self::credential_row( 'cred_unused', 'Deployment token', true ) ) );

		self::assertNotNull( $confirm );
		self::assertSame( 'delete-credential', $confirm['kind'] );
		self::assertSame( 'Delete Deployment token?', $confirm['heading'] );
		self::assertTrue( $confirm['can_confirm'] );

		$xpath = $this->xpath( $this->render_confirm( $confirm, false, true ) );
		self::assertSame( 'Delete Deployment token?', $this->xpath_text( $xpath, '//h3[@id="ran-booster-confirm-action-heading"]' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//h2)' ), 'Confirmation rendered below views/provider.php uses h3 rather than duplicating page-level h2.' );
		self::assertSame( '1', $this->xpath_str( $xpath, '//input[@name="ran_booster[confirmed]"]/@value' ) );
		self::assertSame( 'delete-access-profile', $this->xpath_str( $xpath, '//input[@name="ran_booster[action]"]/@value' ) );
		self::assertSame( ProviderProfileAdminController::nonce_action( 'delete-access-profile', 'gh', 'cred_unused' ), $this->xpath_str( $xpath, '//input[@name="_wpnonce"]/@value' ) );
		self::assertSame( self::BASE_ADMIN_URL . '&view=credentials', $this->xpath_str( $xpath, '//a[@data-ran-booster-confirm-cancel]/@href' ) );
		self::assertSame( ButtonClasses::for( 'neutral', 'outline', false, true ), $this->xpath_str( $xpath, '//a[@data-ran-booster-confirm-cancel]/@class' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//button[@data-ran-booster-confirm-submit][@disabled])' ) );
		self::assertSame( 'Delete', $this->xpath_text( $xpath, '//button[@data-ran-booster-confirm-submit]' ) );
		$section_text = $this->xpath_str( $xpath, '//section' );
		self::assertStringContainsString( 'public repository lookup', $section_text );
		self::assertStringContainsString( 'Deleting removes the credential from Booster’s encrypted store on this site only. Revoke the token at the Git provider to invalidate it everywhere, including copies in backups.', $section_text );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_sole_in_use_credential_offers_default_public_replacement_while_unverifiable_stays_blocked(): void {
		$_GET   = array(
			'ran_booster_confirm' => 'delete-credential',
			'confirm_id'          => 'cred_in_use',
		);
		$in_use = $this->project_confirm_action(
			'credentials',
			array( self::credential_row( 'cred_in_use', 'Active key', false, 1, array( self::package_row( 'plugin', 'acme/plugin.php', 'Acme Plugin' ) ) ) )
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
		self::assertSame( 'Acme Plugin', $this->xpath_text( $xpath, '//a[contains(@class, "ran-booster-delete-credential-package-link")]' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//select[@name="ran_booster[replacement_id]"]/option[@value="' . CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT . '"])' ) );

		$unverifiable = $this->project_confirm_action(
			'credentials',
			array( self::credential_row( 'cred_in_use', 'Active key', false, null, array(), false ) )
		);
		self::assertNotNull( $unverifiable );
		self::assertFalse( $unverifiable['can_confirm'] );
		self::assertSame( 1.0, $this->xpath( $this->render_confirm( $unverifiable, false, true ) )->evaluate( 'count(//button[@data-ran-booster-confirm-submit][@disabled])' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_in_use_credential_confirm_step_offers_replacement_error_state_and_public_lookup_transfer(): void {
		$_GET    = array(
			'ran_booster_confirm' => 'delete-credential',
			'confirm_id'          => 'cred_in_use',
		);
		$backup  = self::credential_row( 'cred_backup', 'Backup key', false, 0, array(), true, true );
		$confirm = $this->project_confirm_action(
			'credentials',
			array(
				self::credential_row(
					'cred_in_use',
					'Active key',
					false,
					3,
					array(
						self::package_row( 'plugin', 'acme/plugin.php', 'Acme Plugin' ),
						self::package_row( 'theme', 'acme-theme', 'Acme Theme' ),
						self::package_row( 'theme', 'missing-theme', null, false ),
					),
					true,
					true
				),
				$backup,
			)
		);

		self::assertNotNull( $confirm );
		self::assertTrue( $confirm['can_confirm'] );
		self::assertContains( 'This credential is used by 3 managed packages.', $confirm['descriptions'] );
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
		self::assertSame( 'Acme Plugin', $this->xpath_text( $xpath, '(//a[contains(@class, "ran-booster-delete-credential-package-link")])[1]' ) );
		self::assertSame( 'Acme Theme', $this->xpath_text( $xpath, '(//a[contains(@class, "ran-booster-delete-credential-package-link")])[2]' ) );
		self::assertSame( 'missing-theme (not installed)', $this->xpath_text( $xpath, '//span[contains(@class, "ran-booster-delete-credential-package-link--unavailable")]' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//button[@data-ran-booster-confirm-submit][@disabled])' ) );
		self::assertSame( 'Choose a replacement', $this->xpath_text( $xpath, '//select[@name="ran_booster[replacement_id]"]/option[1]' ) );
		self::assertSame( CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT, $this->xpath_str( $xpath, '//select[@name="ran_booster[replacement_id]"]/option[2]/@value' ) );
		self::assertSame( 'Default / public repository', $this->xpath_text( $xpath, '//select[@name="ran_booster[replacement_id]"]/option[2]' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//select[@name="ran_booster[replacement_id]"]/option[@value="cred_backup"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//select[@name="ran_booster[replacement_id]"]/option[@value="cred_in_use"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//select[@id="ran-booster-confirm-action-replacement"][@aria-invalid="true"][@aria-describedby="ran-booster-confirm-action-replacement-error ran-booster-confirm-action-replacement-help"][@autofocus])' ) );
		self::assertSame( 'Choose a replacement before deleting.', $this->xpath_text( $xpath, '//p[@id="ran-booster-confirm-action-replacement-error"]' ) );
		self::assertLessThan( strpos( $html, 'id="ran-booster-confirm-action-replacement-help"' ), strpos( $html, 'id="ran-booster-confirm-action-replacement-error"' ) );

		// When also set as public lookup default with a saved replacement, transfer_public_lookup is offered checked.
		$transfer_confirm = $this->project_confirm_action(
			'credentials',
			array(
				self::credential_row( 'cred_in_use', 'Active key', true, 1, array( self::package_row( 'plugin', 'acme/plugin.php', 'Acme Plugin' ) ), true, true ),
				$backup,
			)
		);
		self::assertNotNull( $transfer_confirm );
		self::assertIsArray( $transfer_confirm['transfer_public_lookup'] ?? null );
		self::assertSame( 1.0, $this->xpath( $this->render_confirm( $transfer_confirm, false, true ) )->evaluate( 'count(//input[@name="ran_booster[transfer_public_lookup]"][@type="checkbox"][@value="1"][@checked])' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_swap_credential_confirm_step_renders_primary_action_target_select_and_public_lookup_transfer(): void {
		$_GET    = array(
			'ran_booster_confirm' => 'swap-credential',
			'confirm_id'          => 'cred_old',
		);
		$rows    = array(
			self::credential_row( 'cred_old', 'Expired PAT', true, 2, array( self::package_row( 'plugin', 'acme/plugin.php', 'Acme Plugin' ) ), true, true ),
			self::credential_row( 'cred_new', 'Fine-grained PAT', false, 0, array(), true, true ),
		);
		$confirm = $this->project_confirm_action( 'credentials', $rows );

		self::assertNotNull( $confirm );
		self::assertSame( 'swap-credential', $confirm['kind'] );
		self::assertSame( 'Swap consumers for Expired PAT', $confirm['heading'] );
		self::assertSame( 'primary', $confirm['confirm_intent'] ?? null );
		self::assertTrue( $confirm['can_confirm'] );

		$xpath = $this->xpath( $this->render_confirm( $confirm, false, true ) );
		self::assertSame( 'swap-access-profile', $this->xpath_str( $xpath, '//input[@name="ran_booster[action]"]/@value' ) );
		self::assertSame( '1', $this->xpath_str( $xpath, '//input[@name="ran_booster[confirmed]"]/@value' ) );
		self::assertSame( 'Swap consumers', $this->xpath_text( $xpath, '//button[@data-ran-booster-confirm-submit]' ) );
		self::assertSame( ButtonClasses::primary(), $this->xpath_str( $xpath, '//button[@data-ran-booster-confirm-submit]/@class' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//select[@name="ran_booster[replacement_id]"]/option[@value="cred_new"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//select[@name="ran_booster[replacement_id]"]/option[@value="cred_old"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//select[@name="ran_booster[replacement_id]"]/option[@value="' . CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT . '"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@name="ran_booster[transfer_public_lookup]"][@type="checkbox"][@checked])' ) );

		self::assertNull( $this->project_confirm_action( 'credentials', array( $rows[0] ) ) );

		$rows[0]['usage'] = array(
			'available' => true,
			'total'     => 0,
			'packages'  => array(),
		);
		$public_only      = $this->project_confirm_action( 'credentials', $rows );
		self::assertNotNull( $public_only );
		$public_xpath = $this->xpath( $this->render_confirm( $public_only, false, true ) );
		self::assertSame( 0.0, $public_xpath->evaluate( 'count(//select[@name="ran_booster[replacement_id]"]/option[@value="' . CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT . '"])' ) );
		self::assertSame( '1', $this->xpath_str( $public_xpath, '//input[@type="hidden"][@name="ran_booster[transfer_public_lookup]"]/@value' ) );

		$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
		self::assertNull( $this->project_confirm_action( 'credentials', $rows ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_webhook_secret_confirm_step_renders_and_unauthorized_or_read_only_requests_are_ignored(): void {
		$_GET    = array(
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
		self::assertSame( 'delete-webhook-profile', $this->xpath_str( $xpath, '//input[@name="ran_booster[action]"]/@value' ) );
		self::assertSame( '1', $this->xpath_str( $xpath, '//input[@name="ran_booster[confirmed]"]/@value' ) );
		self::assertSame( self::BASE_ADMIN_URL . '&view=signing-secrets', $this->xpath_str( $xpath, '//a[@data-ran-booster-confirm-cancel]/@href' ) );

		self::assertNull( $this->project_confirm_action( 'signing-secrets', array(), $rows, false, true ) );
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		self::assertNull( $this->project_confirm_action( 'signing-secrets', array(), $rows ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_native_credential_field_error_and_modal_cancel_controls_and_delete_description(): void {
		$error_html  = $this->render_modals(
			false,
			array(
				'open'         => true,
				'draft'        => true,
				'label'        => 'Deploy',
				'field_errors' => array( 'secret' => 'Enter the credential secret.' ),
			),
			'Enter the credential secret.'
		);
		$error_xpath = $this->xpath( $error_html );
		self::assertSame( 1.0, $error_xpath->evaluate( 'count(//input[@id="ran-booster-access-secret"][@aria-invalid="true"][@aria-describedby="ran-booster-access-secret-error ran-booster-access-secret-help"][@autofocus])' ) );
		self::assertSame( 0.0, $error_xpath->evaluate( 'count(//p[@id="ran-booster-access-secret-error"][@hidden])' ) );
		self::assertSame( 'Enter the credential secret.', $this->xpath_text( $error_xpath, '//p[@id="ran-booster-access-secret-error"]' ) );
		self::assertSame( 1.0, $error_xpath->evaluate( 'count(//*[@id="ran-booster-access-profile-error"][@hidden])' ) );
		self::assertLessThan( strpos( $error_html, 'id="ran-booster-access-secret-help"' ), strpos( $error_html, 'id="ran-booster-access-secret-error"' ) );

		$cancel_xpath = $this->xpath( $this->render_modals( true ) );
		self::assertSame( ButtonClasses::for( 'neutral', 'outline', false, true ), $this->xpath_str( $cancel_xpath, '//a[@data-credential-cancel]/@class' ) );
		self::assertSame( ButtonClasses::for( 'neutral', 'outline' ), $this->xpath_str( $cancel_xpath, '//button[@data-delete-credential-cancel]/@class' ) );
		self::assertSame( ButtonClasses::for( 'neutral', 'outline' ), $this->xpath_str( $cancel_xpath, '//button[@data-webhook-cancel]/@class' ) );
		self::assertSame( 'ran-booster-delete-access-modal-description', $this->xpath_str( $cancel_xpath, '//form[@id="ran-booster-delete-access-profile-form"]/@aria-describedby' ) );
		self::assertStringContainsString(
			'Deleting removes the credential from Booster’s encrypted store on this site only. Revoke the token at the Git provider to invalidate it everywhere, including copies in backups.',
			$this->xpath_str( $cancel_xpath, '//p[@id="ran-booster-delete-access-modal-description"]' )
		);
	}

	public function test_remove_webhook_no_js_confirm_page_renders_heading_cancel_and_confirmed_post_fields(): void {
		$return_url     = self::BASE_ADMIN_URL . '&panel=repositories&repository=repo-1&repository_view=branch';
		$confirm_action = array(
			'kind'          => 'remove-webhook',
			'heading'       => 'Remove webhook for RocketsAreNostalgic/example?',
			'descriptions'  => array( 'Remove this webhook from the repository? Booster will delete the webhook on GitHub and remove any signing secret Booster created for it.' ),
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

		$xpath = $this->xpath( $this->render_confirm( $confirm_action, true, false ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@class="ran-booster-card"]/div[contains(@class,"ran-booster-card__surface")]/div[@class="ran-booster-card__content"]/section[@class="ran-booster-confirm-action"])' ) );
		self::assertSame( 'Remove webhook for RocketsAreNostalgic/example?', $this->xpath_text( $xpath, '//h2' ) );
		self::assertSame( $return_url, $this->xpath_str( $xpath, '//a[normalize-space()="Cancel"]/@href' ) );
		self::assertSame( 'Remove', $this->xpath_text( $xpath, '//button[@type="submit"]' ) );
		self::assertSame( '1', $this->xpath_str( $xpath, '//input[@name="ran_booster_confirmed"]/@value' ) );
		self::assertSame( 'remove', $this->xpath_str( $xpath, '//input[@name="repository_webhook_management_operation"]/@value' ) );
		self::assertStringContainsString( '_wpnonce=fresh-nonce', $this->xpath_str( $xpath, '//form/@action' ) );
		self::assertStringNotContainsString( 'Revoke the token at the Git provider', $this->xpath_str( $xpath, '//section' ) );
	}

	/**
	 * @param list<array<string, mixed>> $packages
	 * @return array<string, mixed>
	 */
	private static function credential_row( string $id, string $label, bool $public_lookup_default = false, ?int $usage_total = 0, array $packages = array(), bool $usage_available = true, bool $configured = false ): array {
		$row = array(
			'id'                    => $id,
			'label'                 => $label,
			'editable'              => true,
			'public_lookup_default' => $public_lookup_default,
			'usage'                 => array(
				'available' => $usage_available,
				'total'     => $usage_total,
				'packages'  => $packages,
			),
		);
		return $configured ? $row + array( 'configured' => true ) : $row;
	}

	/** @return array<string, mixed> */
	private static function package_row( string $type, string $identifier, ?string $display_name, bool $installed = true ): array {
		$row = array(
			'type'       => $type,
			'identifier' => $identifier,
			'installed'  => $installed,
			'edit_url'   => $installed ? 'admin.php?page=ran-booster-' . $type . 's&package=' . rawurlencode( $identifier ) : null,
		);
		return null === $display_name ? $row : $row + array( 'display_name' => $display_name );
	}

	/**
	 * @param list<array<string, mixed>> $credential_rows
	 * @param list<array<string, mixed>> $webhook_rows
	 * @return array<string, mixed>|null
	 */
	private function project_confirm_action( string $view, array $credential_rows = array(), array $webhook_rows = array(), bool $storage_unavailable = false, bool $file_mods_disabled = false ): ?array {
		return ( new ProviderProfileListPresenter() )->confirm_action(
			'gh',
			'GitHub',
			$view,
			$credential_rows,
			$webhook_rows,
			self::BASE_ADMIN_URL . '&view=credentials',
			self::BASE_ADMIN_URL . '&view=signing-secrets',
			$storage_unavailable,
			$file_mods_disabled
		);
	}

	/** @param array<string, mixed> $form_overrides */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- Included view reads local variables.
	private function render_modals( bool $has_webhook_settings, array $form_overrides = array(), string $credential_form_error = '' ): string {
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
			'webhook_scopes'   => $has_webhook_settings ? array(
				array(
					'code'               => 'repository',
					'label'              => 'Repository',
					'requires_target'    => true,
					'target_label'       => 'Repository',
					'target_placeholder' => 'owner/repo',
					'description'        => '',
				),
			) : array(),
		);
		$has_credential_settings = true;
		$webhook_profiles        = array();
		$credentials_url         = self::BASE_ADMIN_URL . '&view=credentials';
		$credential_form         = array_merge(
			array(
				'open'          => false,
				'draft'         => false,
				'id'            => '',
				'label'         => '',
				'kind'          => 'token',
				'configuration' => array(),
				'expires_on'    => '',
				'provider_max'  => '',
				'self_destruct' => false,
			),
			$form_overrides
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
		return (string) ob_get_clean();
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

	private function xpath_str( DOMXPath $xpath, string $expr ): string {
		return (string) $xpath->evaluate( 'string(' . $expr . ')' );
	}

	private function xpath_text( DOMXPath $xpath, string $expr ): string {
		return trim( $this->xpath_str( $xpath, $expr ) );
	}
}
