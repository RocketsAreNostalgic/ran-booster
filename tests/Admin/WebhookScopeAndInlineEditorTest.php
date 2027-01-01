<?php
/**
 * Focused regression tests for default webhook scope (#1807) and no-JS inline
 * credential/webhook editor polish (#1689).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\ButtonClasses;
use RAN\Tests\Support\DomXPathTrait;

/** Verifies server-rendered webhook scope defaulting, edit scope locking, failure preservation, and no-JS secret field behavior. */
final class WebhookScopeAndInlineEditorTest extends TestCase {
	use DomXPathTrait;

	/**
	 * @return array<string, array{
	 *     list<'owner'|'repository'>,
	 *     array<string, string>,
	 *     array{id: string, label: string, scope: string, target: string, error: string, field_errors: array<string, string>}|null,
	 *     string,
	 *     bool,
	 *     bool,
	 *     string,
	 *     ?string
	 * }>
	 */
	public static function webhook_scope_cases(): array {
		return array(
			'new form prefers repository even when owner is offered first' => array(
				array( 'owner', 'repository' ),
				array( 'add_webhook_secret' => '1' ),
				null,
				'repository',
				false,
				false,
				'Choose a managed repository.',
				'repository',
			),
			'new form falls back to first offered scope when repository is absent' => array(
				array( 'owner' ),
				array( 'add_webhook_secret' => '1' ),
				null,
				'owner',
				false,
				false,
				'Choose a managed owner.',
				'owner',
			),
			'editing existing owner-scoped secret preserves owner scope' => array(
				array( 'owner', 'repository' ),
				array( 'edit_webhook_secret' => 'wh_owner_1' ),
				null,
				'owner',
				false,
				true,
				'Choose a managed owner.',
				null,
			),
			'pending add failure preserves intentionally chosen owner scope' => array(
				array( 'owner', 'repository' ),
				array(),
				array(
					'id'           => '',
					'label'        => 'Org hook draft',
					'scope'        => 'owner',
					'target'       => '',
					'error'        => 'Enter the target for this webhook secret scope.',
					'field_errors' => array( 'target' => 'Enter the target for this webhook secret scope.' ),
				),
				'owner',
				false,
				false,
				'Choose a managed owner.',
				'owner',
			),
		);
	}

	/**
	 * @param list<'owner'|'repository'>                                                                                               $scope_codes
	 * @param array<string, string>                                                                                                    $query
	 * @param array{id: string, label: string, scope: string, target: string, error: string, field_errors: array<string, string>}|null $pending_failure
	 */
	#[DataProvider( 'webhook_scope_cases' )]
	public function test_server_webhook_form_scope_selection(
		array $scope_codes,
		array $query,
		?array $pending_failure,
		string $expected_scope,
		bool $expect_owner_disabled,
		bool $expect_repo_disabled,
		string $expected_help,
		?string $expected_placeholder_optgroup
	): void {
		$xpath = $this->render_modals_xpath( $scope_codes, $query, $pending_failure );

		self::assert_xpath_count( 0, $xpath, '//*[@id="ran-booster-webhook-editor"][@hidden]' );
		self::assert_xpath_count( 1, $xpath, sprintf( '//select[@id="ran-booster-webhook-scope"]/option[@value="%s" and @selected]', $expected_scope ) );
		self::assert_xpath_count( $expect_owner_disabled ? 1 : 0, $xpath, '//select[@id="ran-booster-webhook-scope"]/option[@value="owner" and @disabled]' );
		self::assert_xpath_count( $expect_repo_disabled ? 1 : 0, $xpath, '//select[@id="ran-booster-webhook-scope"]/option[@value="repository" and @disabled]' );
		self::assertSame( $expected_help, self::xpath_text( $xpath, '//*[@id="ran-booster-webhook-target-help"]' ) );
		if ( null !== $expected_placeholder_optgroup ) {
			self::assert_xpath_count(
				1,
				$xpath,
				sprintf( '//select[@id="ran-booster-webhook-target"]/optgroup[@data-webhook-target-options="%s"]/option[@value="" and @disabled and @selected]', $expected_placeholder_optgroup )
			);
		}
	}

	public function test_secret_field_hides_generate_button_without_javascript(): void {
		$secret_input = array(
			'id'                   => 'ran-booster-webhook-secret',
			'name'                 => 'ran_booster[secret]',
			'input_class'          => 'ran-booster-secret-input',
			'minlength'            => 32,
			'maxlength'            => 512,
			'autocomplete'         => 'one-time-code',
			'autocapitalize'       => 'none',
			'spellcheck'           => 'false',
			'placeholder'          => 'Long random secret',
			'error_target'         => 'ran-booster-webhook-secret-error',
			'describedby'          => 'ran-booster-webhook-secret-guidance',
			'required'             => true,
			'disabled'             => false,
			'visibility_attr'      => 'data-webhook-secret-visibility',
			'visibility_icon_attr' => 'data-webhook-secret-visibility-icon',
			'show_label'           => 'Show secret',
			'hide_label'           => 'Hide secret',
			'generate_button'      => array(
				'attr'  => 'data-webhook-secret-generate',
				'label' => 'Generate secret',
				'class' => ButtonClasses::secondary() . ' hide-if-no-js',
			),
			'copy_label'           => 'Copy secret',
		);

		ob_start();
		try {
			require dirname( __DIR__, 2 ) . '/views/secret-input.php';
			$html = (string) ob_get_clean();
		} catch ( \Throwable $failure ) {
			ob_end_clean();
			throw $failure;
		}
		$xpath = self::dom_xpath( $html );

		self::assertSame( ButtonClasses::secondary() . ' hide-if-no-js', self::xpath_string( $xpath, '//button[@data-webhook-secret-generate]/@class' ) );
		self::assert_xpath_count( 1, $xpath, '//input[@id="ran-booster-webhook-secret" and @type="password" and @required and not(@disabled)]' );
	}

	/**
	 * @param list<'owner'|'repository'>                                                                                               $scope_codes
	 * @param array<string, string>                                                                                                    $query
	 * @param array{id: string, label: string, scope: string, target: string, error: string, field_errors: array<string, string>}|null $pending_failure
	 */
	private function render_modals_xpath( array $scope_codes, array $query, ?array $pending_failure = null ): DOMXPath {
		$_GET                    = $query;
		$has_credential_settings = true;
		$has_webhook_settings    = true;
		$credentials_url         = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials';
		$secrets_url             = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets';
		$credential_form         = array(
			'open'          => false,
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
			'webhook_scopes'   => array_map(
				static fn ( string $code ): array => array(
					'code'               => $code,
					'label'              => ucfirst( $code ),
					'requires_target'    => true,
					'target_label'       => ucfirst( $code ),
					'target_placeholder' => 'owner' === $code ? 'owner' : 'owner/repo',
					'description'        => 'Choose a managed ' . $code . '.',
				),
				$scope_codes
			),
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
			'repositories' => array( array( 'target' => 'acme/plugin' ) ),
		);
		$pending_webhook_failure = $pending_failure;

		try {
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
			$html = (string) ob_get_clean();
		} finally {
			$_GET = array();
		}

		return self::dom_xpath( $html );
	}
}
