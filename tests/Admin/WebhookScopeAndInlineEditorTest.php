<?php
/**
 * Focused regression tests for default webhook scope (#1807) and no-JS inline
 * credential/webhook editor polish (#1689).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\ButtonClasses;

final class WebhookScopeAndInlineEditorTest extends TestCase {

	/**
	 * Provides server/no-JS webhook scope selection cases for add, fallback, edit, and retry flows.
	 *
	 * @return array<string, array{
	 *     scopes: list<array{code: string, label: string, requires_target: bool, target_label: string, target_placeholder: string, description: string}>,
	 *     query: array<string, string>,
	 *     pending_failure: array{id: string, label: string, scope: string, target: string, error: string, field_errors: array<string, string>}|null,
	 *     expected_scope: string,
	 *     expect_owner_disabled: bool,
	 *     expect_repo_disabled: bool,
	 *     expected_help: string,
	 *     expected_placeholder_optgroup: string|null
	 * }>
	 */
	public static function webhook_scope_cases(): array {
		$owner_scope = array(
			'code'               => 'owner',
			'label'              => 'Owner',
			'requires_target'    => true,
			'target_label'       => 'Owner',
			'target_placeholder' => 'owner',
			'description'        => 'Choose a managed owner.',
		);
		$repo_scope  = array(
			'code'               => 'repository',
			'label'              => 'Repository',
			'requires_target'    => true,
			'target_label'       => 'Repository',
			'target_placeholder' => 'owner/repo',
			'description'        => 'Choose a managed repository.',
		);

		return array(
			'new form prefers repository even when owner is offered first' => array(
				'scopes'                        => array( $owner_scope, $repo_scope ),
				'query'                         => array( 'add_webhook_secret' => '1' ),
				'pending_failure'               => null,
				'expected_scope'                => 'repository',
				'expect_owner_disabled'         => false,
				'expect_repo_disabled'          => false,
				'expected_help'                 => 'Choose a managed repository.',
				'expected_placeholder_optgroup' => 'repository',
			),
			'new form falls back to first offered scope when repository is absent' => array(
				'scopes'                        => array( $owner_scope ),
				'query'                         => array( 'add_webhook_secret' => '1' ),
				'pending_failure'               => null,
				'expected_scope'                => 'owner',
				'expect_owner_disabled'         => false,
				'expect_repo_disabled'          => false,
				'expected_help'                 => 'Choose a managed owner.',
				'expected_placeholder_optgroup' => 'owner',
			),
			'editing existing owner-scoped secret preserves owner scope' => array(
				'scopes'                        => array( $owner_scope, $repo_scope ),
				'query'                         => array( 'edit_webhook_secret' => 'wh_owner_1' ),
				'pending_failure'               => null,
				'expected_scope'                => 'owner',
				'expect_owner_disabled'         => false,
				'expect_repo_disabled'          => true,
				'expected_help'                 => 'Choose a managed owner.',
				'expected_placeholder_optgroup' => null,
			),
			'pending add failure preserves intentionally chosen owner scope' => array(
				'scopes'                        => array( $owner_scope, $repo_scope ),
				'query'                         => array(),
				'pending_failure'               => array(
					'id'           => '',
					'label'        => 'Org hook draft',
					'scope'        => 'owner',
					'target'       => '',
					'error'        => 'Enter the target for this webhook secret scope.',
					'field_errors' => array( 'target' => 'Enter the target for this webhook secret scope.' ),
				),
				'expected_scope'                => 'owner',
				'expect_owner_disabled'         => false,
				'expect_repo_disabled'          => false,
				'expected_help'                 => 'Choose a managed owner.',
				'expected_placeholder_optgroup' => 'owner',
			),
		);
	}

	/**
	 * Verifies server/no-JS default webhook scope selection, fallback, and owner preservation.
	 *
	 * @param list<array{code: string, label: string, requires_target: bool, target_label: string, target_placeholder: string, description: string}> $scopes Offered webhook scopes.
	 * @param array<string, string>                                                                                                                  $query Query string parameters.
	 * @param array{id: string, label: string, scope: string, target: string, error: string, field_errors: array<string, string>}|null               $pending_failure Pending validation failure payload.
	 */
	#[DataProvider( 'webhook_scope_cases' )]
	public function test_server_webhook_form_scope_selection(
		array $scopes,
		array $query,
		?array $pending_failure,
		string $expected_scope,
		bool $expect_owner_disabled,
		bool $expect_repo_disabled,
		string $expected_help,
		?string $expected_placeholder_optgroup
	): void {
		$xpath = $this->render_modals_xpath( $scopes, $query, $pending_failure );

		self::assertSame(
			0.0,
			$xpath->evaluate( 'count(//*[@id="ran-booster-webhook-editor"][@hidden])' )
		);
		self::assertSame(
			1.0,
			$xpath->evaluate(
				sprintf( 'count(//select[@id="ran-booster-webhook-scope"]/option[@value="%s" and @selected])', $expected_scope )
			)
		);
		self::assertSame(
			$expect_owner_disabled ? 1.0 : 0.0,
			$xpath->evaluate( 'count(//select[@id="ran-booster-webhook-scope"]/option[@value="owner" and @disabled])' )
		);
		self::assertSame(
			$expect_repo_disabled ? 1.0 : 0.0,
			$xpath->evaluate( 'count(//select[@id="ran-booster-webhook-scope"]/option[@value="repository" and @disabled])' )
		);
		self::assertSame(
			$expected_help,
			trim( (string) $xpath->evaluate( 'string(//*[@id="ran-booster-webhook-target-help"])' ) )
		);
		if ( null !== $expected_placeholder_optgroup ) {
			self::assertSame(
				1.0,
				$xpath->evaluate(
					sprintf(
						'count(//select[@id="ran-booster-webhook-target"]/optgroup[@data-webhook-target-options="%s"]/option[@value="" and @disabled and @selected])',
						$expected_placeholder_optgroup
					)
				)
			);
		}
	}

	public function test_secret_field_hides_generate_button_without_javascript(): void {
		$secret_field_id            = 'ran-booster-webhook-secret';
		$secret_field_name          = 'ran_booster[secret]';
		$secret_field_error_target  = 'ran-booster-webhook-secret-error';
		$secret_field_describedby   = 'ran-booster-webhook-secret-guidance';
		$secret_field_placeholder   = 'Long random secret';
		$secret_field_show_generate = true;
		$secret_field_disabled      = false;
		$secret_field_required      = true;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/secret-field.php';
		$html = (string) ob_get_clean();

		$xpath = $this->xpath_for_html( $html );

		self::assertSame(
			ButtonClasses::secondary() . ' hide-if-no-js',
			$xpath->evaluate( 'string(//button[@data-webhook-secret-generate]/@class)' )
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//input[@id="ran-booster-webhook-secret" and @type="password" and @required and not(@disabled)])' )
		);
	}

	public function test_native_post_forms_omit_url_fragments_from_action_attribute(): void {
		$scopes = array(
			array(
				'code'               => 'owner',
				'label'              => 'Owner',
				'requires_target'    => true,
				'target_label'       => 'Owner',
				'target_placeholder' => 'owner',
				'description'        => 'Choose a managed owner.',
			),
			array(
				'code'               => 'repository',
				'label'              => 'Repository',
				'requires_target'    => true,
				'target_label'       => 'Repository',
				'target_placeholder' => 'owner/repo',
				'description'        => 'Choose a managed repository.',
			),
		);

		$xpath = $this->render_modals_xpath( $scopes, array( 'add_webhook_secret' => '1' ), null, true );

		$access_action  = (string) $xpath->evaluate( 'string(//form[@id="ran-booster-access-profile-form"]/@action)' );
		$webhook_action = (string) $xpath->evaluate( 'string(//form[@id="ran-booster-webhook-profile-form"]/@action)' );

		self::assertSame( '', $access_action );
		self::assertSame( '', $webhook_action );
		self::assertStringNotContainsString( '#ran-booster-credential-editor', $access_action );
		self::assertStringNotContainsString( '#ran-booster-webhook-editor', $webhook_action );
	}

	/**
	 * Renders `views/provider/modals.php` with controlled scope, query, and pending-failure inputs.
	 *
	 * @param list<array{code: string, label: string, requires_target: bool, target_label: string, target_placeholder: string, description: string}> $scopes Offered webhook scopes.
	 * @param array<string, string>                                                                                                                  $query Query parameters.
	 * @param array{id: string, label: string, scope: string, target: string, error: string, field_errors: array<string, string>}|null               $pending_failure Pending failure payload.
	 */
	private function render_modals_xpath(
		array $scopes,
		array $query,
		?array $pending_failure = null,
		bool $open_credential_form = false
	): DOMXPath {
		$_GET = $query;

		$has_credential_settings = true;
		$has_webhook_settings    = true;
		$credentials_url         = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials';
		$secrets_url             = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets';
		$credential_form         = array(
			'open'          => $open_credential_form,
			'id'            => '',
			'label'         => '',
			'kind'          => 'token',
			'configuration' => array(),
			'expires_on'    => '',
			'provider_max'  => '',
			'self_destruct' => false,
		);
		$provider                = array(
			'code'             => 'gh',
			'label'            => 'GitHub',
			'credential_kinds' => array(
				array(
					'code'               => 'token',
					'label'              => 'Personal access token',
					'secret_label'       => 'Token',
					'secret_placeholder' => 'Paste token',
					'fields'             => array(),
				),
			),
			'webhook_scopes'   => $scopes,
		);
		$webhook_profiles        = array(
			array(
				'id'       => 'wh_owner_1',
				'label'    => 'Org hook',
				'scope'    => 'owner',
				'target'   => 'acme',
				'origin'   => 'manual',
				'editable' => true,
				'source'   => 'file',
			),
		);
		$managed_repositories    = array(
			'owners'       => array( 'acme', 'other-org' ),
			'repositories' => array(
				array( 'target' => 'acme/plugin' ),
			),
		);
		$pending_webhook_failure = $pending_failure;

		try {
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
			$html = (string) ob_get_clean();
		} finally {
			$_GET = array();
		}

		return $this->xpath_for_html( $html );
	}

	private function xpath_for_html( string $html ): DOMXPath {
		$doc = new DOMDocument();
		$doc->loadHTML( '<!doctype html><html><body>' . $html . '</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING );

		return new DOMXPath( $doc );
	}
}
