<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Dashboard;
use ReflectionClass;
use ReflectionMethod;


final class CredentialEditorFallbackTest extends TestCase {

	public function test_native_failure_restores_only_allowlisted_non_secret_fields(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['ran_booster']      = array(
			'action'        => 'save-access-profile',
			'provider'      => 'fixture',
			'id'            => '',
			'label'         => 'Draft <b>label</b>',
			'kind'          => 'token',
			'expires_on'    => '2027-06-01',
			'self_destruct' => '1',
			'configuration' => array(
				'account' => 'Draft account',
				'other'   => 'DROP-ME',
				'nested'  => array( 'SECRET' ),
			),
			'secret'        => 'NEVER-REDISPLAY',
			'_wpnonce'      => 'DO-NOT-REUSE',
		);
		$dashboard                 = ( new ReflectionClass( Dashboard::class ) )->newInstanceWithoutConstructor();
		$dashboard->messages       = array(
			array(
				'type' => 'error',
				'code' => 'ran_booster_credentials_error',
			),
		);
		try {
			$request = $this->request( $dashboard );
			self::assertSame( array( 'open', 'draft', 'configuration', 'self_destruct', 'require_secret', 'return_page', 'return_repository', 'return_connect', 'return_relink', 'id', 'label', 'kind', 'expires_on' ), array_keys( $request ) );
			self::assertSame( array( 'account' => 'Draft account' ), $request['configuration'] );
			$form = $this->project( $request );
			$html = $this->render( $form );
			self::assertStringNotContainsString( 'NEVER-REDISPLAY', $html );
			self::assertStringNotContainsString( 'DO-NOT-REUSE', $html );
			self::assertStringNotContainsString( 'DROP-ME', $html );
			$xpath = $this->xpath( $html );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"][@hidden])' ) );
			self::assertSame( 'Draft account', $xpath->evaluate( 'string(//input[@name="ran_booster[configuration][account]"]/@value)' ) );
			self::assertSame( '', $xpath->evaluate( 'string(//input[@name="ran_booster[secret]"]/@value)' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@name="ran_booster[self_destruct]"][@checked])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//input[@name="_wpnonce"])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//*[@role="dialog"])' ) );
			$dashboard->messages = array(
				array(
					'type'    => 'success',
					'message' => 'Saved',
				),
			);
			self::assertSame(
				array(
					'id'                => '',
					'open'              => false,
					'require_secret'    => false,
					'return_page'       => '',
					'return_repository' => '',
					'return_connect'    => '',
					'return_relink'     => '',
				),
				$this->request( $dashboard )
			);
		} finally {
			$_POST = array();
			unset( $_SERVER['REQUEST_METHOD'] );
		}
	}

	public function test_wrong_provider_and_malformed_requests_do_not_project_drafts(): void {
		$dashboard                 = ( new ReflectionClass( Dashboard::class ) )->newInstanceWithoutConstructor();
		$dashboard->messages       = array( array( 'code' => 'ran_booster_credentials_error' ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$valid                     = array(
			'action'   => 'save-access-profile',
			'provider' => 'fixture',
			'id'       => '',
			'label'    => 'Draft',
			'kind'     => 'token',
		);
		try {
			foreach ( array( array( 'provider' => 'other' ), array( 'id' => array( 'bad' ) ), array( 'id' => '../bad' ), array( 'action' => 'delete-access-profile' ) ) as $override ) {
				$_POST['ran_booster'] = array_replace( $valid, $override );
				self::assertSame(
					array(
						'id'                => '',
						'open'              => false,
						'require_secret'    => false,
						'return_page'       => '',
						'return_repository' => '',
						'return_connect'    => '',
						'return_relink'     => '',
					),
					$this->request( $dashboard )
				);
			}
			$_POST['ran_booster']                  = $valid;
			$_POST['ran_booster']['configuration'] = array( 'account' => array( 'NOT-A-STRING' ) );
			self::assertSame( array( 'account' => '' ), $this->request( $dashboard )['configuration'] );
			$_POST['ran_booster']['kind'] = 'unknown';
			self::assertSame( array(), $this->request( $dashboard )['configuration'] );
		} finally {
			$_POST = array();
			unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_HX_REQUEST'] );
		}
	}

	public function test_htmx_failure_does_not_create_a_native_draft(): void {
		$dashboard                  = ( new ReflectionClass( Dashboard::class ) )->newInstanceWithoutConstructor();
		$dashboard->messages        = array( array( 'code' => 'ran_booster_credentials_error' ) );
		$_SERVER['REQUEST_METHOD']  = 'POST';
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['ran_booster']       = array(
			'action'   => 'save-access-profile',
			'provider' => 'fixture',
			'id'       => '',
			'label'    => 'Draft',
			'kind'     => 'token',
		);
		try {
			self::assertSame(
				array(
					'id'                => '',
					'open'              => false,
					'require_secret'    => false,
					'return_page'       => '',
					'return_repository' => '',
					'return_connect'    => '',
					'return_relink'     => '',
				),
				$this->request( $dashboard )
			);
		} finally {
			$_POST = array();
			unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_HX_REQUEST'] );
		}
	}

	public function test_return_connect_and_relink_survive_projection_and_modal_markup_while_invalid_targets_drop(): void {
		$dashboard = ( new ReflectionClass( Dashboard::class ) )->newInstanceWithoutConstructor();
		try {
			// GET path with valid connect target.
			$_GET    = array(
				'add_credential'    => '1',
				'return_page'       => 'ran-booster-plugins-create',
				'return_repository' => 'acme/private-plugin',
				'return_connect'    => 'acme-plugin/acme-plugin.php',
			);
			$request = $this->request( $dashboard );
			self::assertSame( 'acme-plugin/acme-plugin.php', $request['return_connect'] );
			self::assertSame( '', $request['return_relink'] );
			$form  = $this->project( $request );
			$xpath = $this->xpath( $this->render( $form ) );
			self::assertSame( 'acme-plugin/acme-plugin.php', $xpath->evaluate( 'string(//input[@name="ran_booster[return_connect]"]/@value)' ) );
			$cancel_href = $xpath->evaluate( 'string(//*[@id="ran-booster-credential-editor"]//a[normalize-space()="Cancel"]/@href)' );
			self::assertStringContainsString( 'connect=acme-plugin%2Facme-plugin.php', $cancel_href );
			self::assertStringContainsString( 'repository=acme%2Fprivate-plugin', $cancel_href );

			// Failed POST draft path with valid relink target (takes precedence over connect).
			$_GET                      = array();
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$dashboard->messages       = array( array( 'code' => 'ran_booster_credentials_error' ) );
			$_POST['ran_booster']      = array(
				'action'            => 'save-access-profile',
				'provider'          => 'fixture',
				'id'                => '',
				'label'             => 'Draft',
				'kind'              => 'token',
				'return_page'       => 'ran-booster-themes-create',
				'return_repository' => 'acme/private-theme',
				'return_relink'     => 'acme-theme',
				'return_connect'    => 'ignored-theme',
			);
			$relink_request            = $this->request( $dashboard );
			self::assertSame( 'acme-theme', $relink_request['return_relink'] );
			self::assertSame( '', $relink_request['return_connect'] );
			$relink_xpath = $this->xpath( $this->render( $this->project( $relink_request ) ) );
			self::assertSame( 'acme-theme', $relink_xpath->evaluate( 'string(//input[@name="ran_booster[return_relink]"]/@value)' ) );
			$relink_cancel = $relink_xpath->evaluate( 'string(//*[@id="ran-booster-credential-editor"]//a[normalize-space()="Cancel"]/@href)' );
			self::assertStringContainsString( 'relink=acme-theme', $relink_cancel );
			self::assertStringNotContainsString( 'connect=', $relink_cancel );

			// Invalid target is dropped across GET and presenter projection.
			$_POST = array();
			unset( $_SERVER['REQUEST_METHOD'] );
			$dashboard->messages = array();
			$_GET                = array(
				'add_credential'    => '1',
				'return_page'       => 'ran-booster-plugins-create',
				'return_repository' => 'acme/private-plugin',
				'return_connect'    => '../evil.php',
			);
			$invalid_request     = $this->request( $dashboard );
			self::assertSame( '', $invalid_request['return_connect'] );
			$invalid_projected = $this->project(
				array(
					'open'           => true,
					'return_page'    => 'ran-booster-plugins-create',
					'return_connect' => '../evil.php',
					'return_relink'  => '../evil.php',
				)
			);
			self::assertSame( '', $invalid_projected['return_connect'] );
			self::assertSame( '', $invalid_projected['return_relink'] );
		} finally {
			$_GET  = array();
			$_POST = array();
			unset( $_SERVER['REQUEST_METHOD'] );
		}
	}

	public function test_replace_credential_query_requires_non_blank_secret_and_allowlists_return_page(): void {
		$dashboard = ( new ReflectionClass( Dashboard::class ) )->newInstanceWithoutConstructor();
		$_GET      = array(
			'replace_credential' => 'saved',
			'require_secret'     => '1',
			'return_page'        => 'ran-booster-plugins-create',
			'return_repository'  => 'acme/private-plugin',
		);
		try {
			$request = $this->request( $dashboard );
			self::assertSame( 'saved', $request['id'] );
			self::assertFalse( $request['open'] );
			self::assertTrue( $request['require_secret'] );
			self::assertSame( 'ran-booster-plugins-create', $request['return_page'] );
			self::assertSame( 'acme/private-plugin', $request['return_repository'] );

			$form = $this->project( $request );
			self::assertTrue( $form['open'] );
			self::assertTrue( $form['require_secret'] );
			self::assertSame( '', $form['expires_on'] );
			self::assertSame( '', $form['provider_max'] );
			self::assertFalse( $form['self_destruct'] );
			$xpath = $this->xpath( $this->render( $form ) );
			self::assertSame( 'Replace repository credential', trim( (string) $xpath->evaluate( 'string(//*[@id="ran-booster-access-modal-title"])' ) ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@name="ran_booster[secret]"][@required][@autofocus])' ) );
			self::assertSame( '1', $xpath->evaluate( 'string(//input[@name="ran_booster[require_secret]"]/@value)' ) );
			self::assertSame( '', $xpath->evaluate( 'string(//input[@name="ran_booster[expires_on]"]/@value)' ) );
			self::assertSame( '', $xpath->evaluate( 'string(//input[@name="ran_booster[expires_on]"]/@data-provider-max)' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//input[@name="ran_booster[self_destruct]"][@checked])' ) );
			self::assertSame( 'ran-booster-plugins-create', $xpath->evaluate( 'string(//input[@name="ran_booster[return_page]"]/@value)' ) );
			self::assertSame( 'acme/private-plugin', $xpath->evaluate( 'string(//input[@name="ran_booster[return_repository]"]/@value)' ) );

			// Native POST validation retry preserves any new expiry/removal date explicitly entered by the operator.
			$retry_form = $this->project(
				array(
					'id'             => 'saved',
					'open'           => true,
					'draft'          => true,
					'require_secret' => true,
					'expires_on'     => '2028-06-30',
					'self_destruct'  => true,
				)
			);
			self::assertTrue( $retry_form['require_secret'] );
			self::assertSame( '2028-06-30', $retry_form['expires_on'] );
			self::assertTrue( $retry_form['self_destruct'] );

			$_GET['return_page'] = 'ran-booster-untrusted';
			$rejected            = $this->request( $dashboard );
			self::assertSame( '', $rejected['return_page'] );

			// Without CredentialAuthority, credential_form refuses to open even when replace_credential is requested.
			$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
			self::assertFalse( $this->project( $request )['open'] );
		} finally {
			$_GET = array();
			unset( $GLOBALS['ran_booster_test_capabilities'] );
		}
	}

	public function test_add_and_edit_forms_are_usable_without_any_javascript(): void {
		foreach ( array( array( 'open' => true ), array( 'id' => 'saved' ) ) as $request ) {
			$form  = $this->project( $request );
			$xpath = $this->xpath( $this->render( $form ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"][@hidden])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//form[@novalidate])' ) );
			self::assertSame( 'post', $xpath->evaluate( 'string(//*[@id="ran-booster-credential-editor"]//form/@method)' ) );
			self::assertSame( '/wp-admin/admin.php?page=ran-booster&tab=fixture&view=credentials', $xpath->evaluate( 'string(//*[@id="ran-booster-credential-editor"]//form/@action)' ) );
			self::assertStringNotContainsString( '#', (string) $xpath->evaluate( 'string(//*[@id="ran-booster-credential-editor"]//form/@action)' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//form[@hx-post=""])' ) );
			self::assertSame( 'save-access-profile', $xpath->evaluate( 'string(//*[@id="ran-booster-credential-editor"]//input[@name="ran_booster[action]"]/@value)' ) );
			self::assertSame( 2.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//select/option)' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//input[contains(@name,"configuration")][@disabled])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//input[@name="ran_booster[configuration][account]"][@required])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//input[@name="ran_booster[configuration][other]"][@required])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//p[contains(@class,"config-field")][@hidden])' ) );
			self::assertSame( '', $xpath->evaluate( 'string(//input[@name="ran_booster[secret]"]/@value)' ) );
			self::assertSame( isset( $request['id'] ) ? 0.0 : 1.0, $xpath->evaluate( 'count(//input[@name="ran_booster[secret]"][@required])' ) );
			self::assertSame( $request['id'] ?? '', $xpath->evaluate( 'string(//*[@id="ran-booster-credential-editor"]//input[@name="ran_booster[id]"]/@value)' ) );
		}
		$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=ran-booster&tab=fixture&view=credentials&edit_credential=saved#ran-booster-credential-editor';
		try {
			$req_xpath = $this->xpath( $this->render( $this->project( array( 'id' => 'saved' ) ) ) );
			self::assertSame(
				'/wp-admin/admin.php?page=ran-booster&tab=fixture&view=credentials&edit_credential=saved',
				$req_xpath->evaluate( 'string(//*[@id="ran-booster-credential-editor"]//form/@action)' )
			);
			$_SERVER['REQUEST_URI'] = '//evil.test/steal';
			$bad_xpath              = $this->xpath( $this->render( $this->project( array( 'open' => true ) ) ) );
			self::assertSame(
				'/wp-admin/admin.php?page=ran-booster&tab=fixture&view=credentials',
				$bad_xpath->evaluate( 'string(//*[@id="ran-booster-credential-editor"]//form/@action)' )
			);
		} finally {
			unset( $_SERVER['REQUEST_URI'] );
		}
		self::assertFalse(
			$this->project(
				array(
					'id'   => 'immutable',
					'open' => true,
				)
			)['open']
		);
		self::assertFalse(
			$this->project(
				array(
					'id'   => 'missing',
					'open' => true,
				)
			)['open']
		);
	}

	public function test_provider_secret_fields_pair_an_empty_input_with_one_initially_unavailable_reveal_button(): void {
		$form  = $this->project( array( 'id' => 'saved' ) );
		$xpath = $this->xpath( $this->render( $form, null, true ) );
		foreach ( array( 'ran-booster-access-secret', 'ran-booster-webhook-secret' ) as $id ) {
			$field = '//span[contains(@class, "wp-pwd") and contains(@class, "ran-booster-secret-field")][input[@id="' . $id . '" and @type="password" and not(@value)]]';
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $field . '/button)' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $field . '/button[@type="button" and contains(@class, "wp-hide-pw") and @aria-controls="' . $id . '" and @hidden and @disabled and @aria-pressed="false" and @aria-label=@data-show-label]/span[contains(@class, "ran-booster-secret-visibility-icon") and @data-icon-state="eye" and @aria-hidden="true"]/svg[@aria-hidden="true" and @focusable="false"])' ) );
		}
	}

	public function test_error_region_precedes_fields_for_add_and_edit(): void {
		foreach ( array( array( 'open' => true ), array( 'id' => 'saved' ) ) as $request ) {
			$xpath = $this->xpath( $this->render( $this->project( $request ), 'Save failed' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"]//form/*[1][@id="ran-booster-access-profile-error"][not(@hidden)])' ) );
			self::assertSame( 'Save failed', trim( (string) $xpath->evaluate( 'string(//*[@id="ran-booster-access-profile-error"])' ) ) );
			self::assertSame( 'ran-booster-access-profile-error', $xpath->evaluate( 'string(//*[@id="ran-booster-credential-editor"]//form/@aria-describedby)' ) );
		}
	}

	/**
	 * Reads the current request globals through the production boundary.
	 *
	 * @phpstan-impure
	 * @return array<string, mixed>
	 */
	private function request( Dashboard $dashboard ): array {
		return ( new ReflectionMethod( Dashboard::class, 'requested_credential_form' ) )->invoke( $dashboard, $this->provider() );
	}

	/** @return array<string, mixed> */
	private function provider(): array {
		$kind = array(
			'code'               => 'token',
			'label'              => 'Token',
			'secret_label'       => 'Secret',
			'secret_placeholder' => '',
			'fields'             => array(
				array(
					'key'         => 'account',
					'label'       => 'Account',
					'type'        => 'text',
					'required'    => true,
					'placeholder' => '',
					'description' => '',
				),
			),
		);
		return array(
			'code'             => 'fixture',
			'label'            => 'Fixture',
			'credential_kinds' => array(
				$kind,
				array_replace(
					$kind,
					array(
						'code'   => 'second',
						'label'  => 'Second',
						'fields' => array(
							array_replace(
								$kind['fields'][0],
								array(
									'key'  => 'other',
									'type' => 'email',
								)
							),
						),
					)
				),
			),
		);
	}

	/**
	 * @param array<string, mixed> $request Native form request.
	 * @return array<string, mixed>
	 */
	private function project( array $request ): array {
		$rows = array(
			array(
				'id'                  => 'saved',
				'label'               => 'Stored label',
				'kind'                => 'token',
				'configuration'       => array( 'account' => 'Stored account' ),
				'editable'            => true,
				'provider_expires_on' => '2027-07-01',
				'expiry'              => array( 'manual_expires_on' => '2027-06-01' ),
			),
			array(
				'id'       => 'immutable',
				'editable' => false,
			),
		);
		return ( new \RAN\Admin\ProviderProfileListPresenter() )->credential_form( $this->provider(), $rows, $request );
	}

	/** @param array<string, mixed> $credential_form Safe form projection. */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The included production view reads the local template bindings.
	private function render( array $credential_form, ?string $credential_form_error = null, bool $has_webhook_settings = false ): string {
		$provider                   = $this->provider();
		$has_credential_settings    = true;
		$provider['webhook_scopes'] = array();
		$webhook_profiles           = array();
		$credentials_url            = '/wp-admin/admin.php?page=ran-booster&tab=fixture&view=credentials';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
		return (string) ob_get_clean();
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
