<?php
/**
 * Server-side projection, CSRF/nonce, capability, and confirmed POST form tests for no-JS confirmation flows.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\CredentialProfileService;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Admin\ProviderProfileListPresenter;
use RAN\Tests\Support\DomXPathTrait;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Contracts for no-JS confirmation projections, nonce/capability gates, replacement options, and error bindings. */
final class NoJsConfirmActionTest extends TestCase {
	use DomXPathTrait;

	private const string BASE_ADMIN_URL = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$_GET = array();
		unset( $GLOBALS['ran_booster_test_capabilities'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_credential_delete_and_swap_confirm_projections_nonces_replacements_and_capability_gates(): void {
		// 1. Unused credential delete emits confirmed POST inputs, exact action nonce, and cancel URL.
		$_GET    = array(
			'ran_booster_confirm' => 'delete-credential',
			'confirm_id'          => 'cred_unused',
		);
		$confirm = $this->project_confirm_action( 'credentials', array( self::credential_row( 'cred_unused', 'Deployment token', true ) ) );
		self::assertNotNull( $confirm );
		self::assertSame( 'delete-credential', $confirm['kind'] );
		self::assertTrue( $confirm['can_confirm'] );

		$xpath = self::dom_xpath( $this->render_confirm( $confirm ) );
		self::assertSame( '1', self::xpath_string( $xpath, '//input[@name="ran_booster[confirmed]"]/@value' ) );
		self::assertSame( 'delete-access-profile', self::xpath_string( $xpath, '//input[@name="ran_booster[action]"]/@value' ) );
		self::assertSame( ProviderProfileAdminController::nonce_action( 'delete-access-profile', 'gh', 'cred_unused' ), self::xpath_string( $xpath, '//input[@name="_wpnonce"]/@value' ) );
		self::assertSame( self::BASE_ADMIN_URL . '&view=credentials', self::xpath_string( $xpath, '//a[@data-ran-booster-confirm-cancel]/@href' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//button[@data-ran-booster-confirm-submit][@disabled])' ) );

		// 2. Sole in-use credential offers default-public replacement; unverifiable usage blocks confirmation.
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
		self::assertSame( array( CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT ), array_column( $in_use['replacement_options'] ?? array(), 'id' ) );

		$unverifiable = $this->project_confirm_action( 'credentials', array( self::credential_row( 'cred_in_use', 'Active key', false, null, array(), false ) ) );
		self::assertNotNull( $unverifiable );
		self::assertFalse( $unverifiable['can_confirm'] );
		self::assertSame( 1.0, self::dom_xpath( $this->render_confirm( $unverifiable ) )->evaluate( 'count(//button[@data-ran-booster-confirm-submit][@disabled])' ) );

		// 3. In-use credential with backup excludes self, surfaces replacement error ARIA, and offers public-lookup transfer.
		$backup     = self::credential_row( 'cred_backup', 'Backup key', false, 0, array(), true, true );
		$with_error = $this->project_confirm_action(
			'credentials',
			array(
				self::credential_row( 'cred_in_use', 'Active key', true, 1, array( self::package_row( 'plugin', 'acme/plugin.php', 'Acme Plugin' ) ), true, true ),
				$backup,
			)
		);
		self::assertNotNull( $with_error );
		self::assertSame( array( CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT, 'cred_backup' ), array_column( $with_error['replacement_options'] ?? array(), 'id' ) );
		self::assertIsArray( $with_error['transfer_public_lookup'] ?? null );
		$with_error['replacement_error'] = 'Choose a replacement before deleting.';
		$err_xpath                       = self::dom_xpath( $this->render_confirm( $with_error ) );
		self::assertSame( 0.0, $err_xpath->evaluate( 'count(//select[@name="ran_booster[replacement_id]"]/option[@value="cred_in_use"])' ) );
		self::assertSame( 1.0, $err_xpath->evaluate( 'count(//select[@id="ran-booster-confirm-action-replacement"][@aria-invalid="true"][@autofocus])' ) );
		self::assertSame( 1.0, $err_xpath->evaluate( 'count(//input[@name="ran_booster[transfer_public_lookup]"][@type="checkbox"][@value="1"][@checked])' ) );

		// 4. Swap credential excludes self and default-public replacement, transfers public lookup, and gates on activate_plugins.
		$_GET = array(
			'ran_booster_confirm' => 'swap-credential',
			'confirm_id'          => 'cred_old',
		);
		$rows = array(
			self::credential_row( 'cred_old', 'Expired PAT', true, 2, array( self::package_row( 'plugin', 'acme/plugin.php', 'Acme Plugin' ) ), true, true ),
			self::credential_row( 'cred_new', 'Fine-grained PAT', false, 0, array(), true, true ),
		);
		$swap = $this->project_confirm_action( 'credentials', $rows );
		self::assertNotNull( $swap );
		self::assertSame( 'swap-credential', $swap['kind'] );
		self::assertTrue( $swap['can_confirm'] );
		$swap_xpath = self::dom_xpath( $this->render_confirm( $swap ) );
		self::assertSame( 'swap-access-profile', self::xpath_string( $swap_xpath, '//input[@name="ran_booster[action]"]/@value' ) );
		self::assertSame( '1', self::xpath_string( $swap_xpath, '//input[@name="ran_booster[confirmed]"]/@value' ) );
		self::assertSame( 1.0, $swap_xpath->evaluate( 'count(//select[@name="ran_booster[replacement_id]"]/option[@value="cred_new"])' ) );
		self::assertSame( 0.0, $swap_xpath->evaluate( 'count(//select[@name="ran_booster[replacement_id]"]/option[@value="cred_old"])' ) );
		self::assertSame( 0.0, $swap_xpath->evaluate( 'count(//select[@name="ran_booster[replacement_id]"]/option[@value="' . CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT . '"])' ) );
		self::assertSame( 1.0, $swap_xpath->evaluate( 'count(//input[@name="ran_booster[transfer_public_lookup]"][@type="checkbox"][@checked])' ) );

		self::assertNull( $this->project_confirm_action( 'credentials', array( $rows[0] ) ), 'swap requires another credential' );
		$rows[0]['usage'] = array(
			'available' => true,
			'total'     => 0,
			'packages'  => array(),
		);
		$public_only      = $this->project_confirm_action( 'credentials', $rows );
		self::assertNotNull( $public_only );
		self::assertSame( '1', self::xpath_string( self::dom_xpath( $this->render_confirm( $public_only ) ), '//input[@type="hidden"][@name="ran_booster[transfer_public_lookup]"]/@value' ) );

		$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
		self::assertNull( $this->project_confirm_action( 'credentials', $rows ), 'swap gated on activate_plugins' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_webhook_secret_delete_confirm_gates_read_only_and_unauthorized_and_modal_field_error_binds_aria(): void {
		$_GET    = array(
			'ran_booster_confirm' => 'delete-webhook-secret',
			'confirm_id'          => 'wh_secret_1',
		);
		$rows    = array(
			array(
				'id'                  => 'wh_secret_1',
				'label'               => 'Org hook secret',
				'editable'            => true,
				'delete_confirmation' => 'Remove this local secret?',
			),
		);
		$confirm = $this->project_confirm_action( 'signing-secrets', array(), $rows );
		self::assertNotNull( $confirm );
		self::assertTrue( $confirm['can_confirm'] );
		$xpath = self::dom_xpath( $this->render_confirm( $confirm ) );
		self::assertSame( 'delete-webhook-profile', self::xpath_string( $xpath, '//input[@name="ran_booster[action]"]/@value' ) );
		self::assertSame( '1', self::xpath_string( $xpath, '//input[@name="ran_booster[confirmed]"]/@value' ) );
		self::assertSame( self::BASE_ADMIN_URL . '&view=signing-secrets', self::xpath_string( $xpath, '//a[@data-ran-booster-confirm-cancel]/@href' ) );

		// Read-only (DISALLOW_FILE_MODS) and unauthorized requests are ignored.
		self::assertNull( $this->project_confirm_action( 'signing-secrets', array(), $rows, false, true ) );
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		self::assertNull( $this->project_confirm_action( 'signing-secrets', array(), $rows ) );
		unset( $GLOBALS['ran_booster_test_capabilities'] );

		// Native credential modal field error binds aria-invalid, aria-describedby, autofocus, and visible error text.
		$error_xpath = self::dom_xpath(
			$this->render_modals(
				array(
					'open'         => true,
					'draft'        => true,
					'label'        => 'Deploy',
					'field_errors' => array( 'secret' => 'Enter the credential secret.' ),
				),
				'Enter the credential secret.'
			)
		);
		self::assertSame( 1.0, $error_xpath->evaluate( 'count(//input[@id="ran-booster-access-secret"][@aria-invalid="true"][@aria-describedby="ran-booster-access-secret-error ran-booster-access-secret-help"][@autofocus])' ) );
		self::assertSame( 0.0, $error_xpath->evaluate( 'count(//p[@id="ran-booster-access-secret-error"][@hidden])' ) );
		self::assertSame( 'Enter the credential secret.', self::xpath_text( $error_xpath, '//p[@id="ran-booster-access-secret-error"]' ) );
	}

	public function test_remove_webhook_no_js_confirm_page_renders_confirmed_post_fields_and_nonce(): void {
		$return_url = self::BASE_ADMIN_URL . '&panel=repositories&repository=repo-1&repository_view=branch';
		$xpath      = self::dom_xpath(
			$this->render_confirm(
				array(
					'kind'          => 'remove-webhook',
					'heading'       => 'Remove webhook for RocketsAreNostalgic/example?',
					'descriptions'  => array( 'Remove this webhook from the repository?' ),
					'packages'      => array(),
					'can_confirm'   => true,
					'confirm_label' => 'Remove',
					'cancel_url'    => $return_url,
					'form_action'   => 'https://example.test/wp-admin/admin-post.php?action=ran_booster_manage_repository_webhook&_wpnonce=fresh-nonce',
					'nonce_action'  => null,
					'hidden_fields' => array(
						'action'                => 'ran_booster_manage_repository_webhook',
						'provider_code'         => 'gh',
						'repository_id'         => 'repo-1',
						'booster_credential_id' => 'cred_1',
						'return_url'            => $return_url,
						'repository_webhook_management_operation' => 'remove',
						'ran_booster_confirmed' => '1',
					),
				)
			)
		);
		self::assertSame( $return_url, self::xpath_string( $xpath, '//a[normalize-space()="Cancel"]/@href' ) );
		self::assertSame( '1', self::xpath_string( $xpath, '//input[@name="ran_booster_confirmed"]/@value' ) );
		self::assertSame( 'remove', self::xpath_string( $xpath, '//input[@name="repository_webhook_management_operation"]/@value' ) );
		self::assertStringContainsString( '_wpnonce=fresh-nonce', self::xpath_string( $xpath, '//form/@action' ) );
	}

	public function test_unified_confirm_view_renders_package_action_defaults_and_intents(): void {
		$primary_xpath = self::dom_xpath(
			$this->render_unified_confirm(
				array(
					'kind'          => 'change-release-channel',
					'heading'       => 'Switch to prereleases?',
					'heading_id'    => 'ran-booster-package-confirm-action-heading',
					'descriptions'  => array( 'Confirm release channel change.' ),
					'confirm_label' => 'Switch channel',
					'cancel_url'    => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
					'form_action'   => 'https://example.test/wp-admin/admin-post.php',
					'hidden_fields' => array( 'release_channel' => 'prerelease' ),
				)
			)
		);
		self::assertSame( 'ran-booster-package-confirm-action-heading', self::xpath_string( $primary_xpath, '//section/@aria-labelledby' ) );
		self::assertSame( 'ran-booster-package-confirm-action-heading', self::xpath_string( $primary_xpath, '//h3/@id' ) );
		self::assertSame( 0.0, $primary_xpath->evaluate( 'count(//h3[@data-ran-booster-provider-profile-focus])' ) );
		self::assertSame( 'ran-booster-confirm-action__form', self::xpath_string( $primary_xpath, '//form/@class' ) );
		self::assertSame( 0.0, $primary_xpath->evaluate( 'count(//input[@name="_wpnonce"])' ) );
		self::assertSame( 0.0, $primary_xpath->evaluate( 'count(//button[@data-ran-booster-confirm-submit][@disabled])' ) );
		self::assertSame( \RAN\Admin\Component\ButtonClasses::primary(), self::xpath_string( $primary_xpath, '//button[@data-ran-booster-confirm-submit]/@class' ) );

		$danger_xpath = self::dom_xpath(
			$this->render_unified_confirm(
				array(
					'kind'          => 'reinstall-package',
					'heading'       => 'Reinstall package?',
					'descriptions'  => array( 'Files will be replaced.' ),
					'confirm_label' => 'Reinstall',
					'cancel_url'    => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
					'form_action'   => 'https://example.test/wp-admin/admin-post.php',
					'hidden_fields' => array(),
				)
			)
		);
		self::assertSame( 'ran-booster-confirm-action-heading', self::xpath_string( $danger_xpath, '//h3/@id' ) );
		self::assertSame( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'solid' ), self::xpath_string( $danger_xpath, '//button[@data-ran-booster-confirm-submit]/@class' ) );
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
	private static function package_row( string $type, string $identifier, string $display_name ): array {
		return array(
			'type'         => $type,
			'identifier'   => $identifier,
			'installed'    => true,
			'edit_url'     => 'admin.php?page=ran-booster-' . $type . 's&package=' . rawurlencode( $identifier ),
			'display_name' => $display_name,
		);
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
	private function render_modals( array $form_overrides = array(), string $credential_form_error = '' ): string {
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
	private function render_confirm( array $confirm_action ): string {
		return $this->render_unified_confirm(
			$confirm_action + array(
				'heading_attributes' => array(
					'data-ran-booster-provider-profile-focus' => true,
					'tabindex' => '-1',
				),
				'form_class'         => 'ran-booster-credential-modal__form',
			)
		);
	}

	/** @param array<string, mixed> $confirm_action */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Included view reads local $confirm_action.
	private function render_unified_confirm( array $confirm_action ): string {
		$package_type_labels = array(
			'plugin' => 'Plugin',
			'theme'  => 'Theme',
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/confirm-action.php';
		return (string) ob_get_clean();
	}
}
