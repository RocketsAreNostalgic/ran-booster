<?php
/**
 * Rendered-view validation and authority tests for provider credential and webhook modals.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
final class ProviderModalValidationTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once dirname( __DIR__ ) . '/Support/WPError.php';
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

		self::assertStringContainsString( '<label for="ran-booster-access-label">Label (required) <input id="ran-booster-access-label"', $html );
		self::assertStringContainsString( '<label for="ran-booster-webhook-label">Label (required) <input id="ran-booster-webhook-label"', $html );
		self::assertStringContainsString( '<label for="ran-booster-access-config-account_email">Account email (required) <input id="ran-booster-access-config-account_email"', $html );
		self::assertStringContainsString( '<label for="ran-booster-access-config-optional_note">Workspace note <input id="ran-booster-access-config-optional_note"', $html );
		self::assertStringContainsString( '<span class="ran-booster-webhook-target-label">Target (required)</span>', $html );
		self::assertStringContainsString( '<span id="ran-booster-access-secret-help" class="description ran-booster-secret-help"', $html );
		self::assertStringNotContainsString( 'class="screen-reader-text ran-booster-secret-help"', $html );
		self::assertStringContainsString( '>Required when adding.</span>', $html );
		self::assertLessThan(
			strpos( $html, 'id="ran-booster-access-secret-help"' ),
			strpos( $html, 'id="ran-booster-access-secret-error"' )
		);

		$utc_today  = gmdate( 'Y-m-d' );
		$assert_min = static function ( string $markup, bool $checked ) use ( $utc_today ): void {
			$doc = new \DOMDocument();
			$doc->loadHTML( $markup, LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new \DOMXPath( $doc );
			self::assertSame( $utc_today, $xpath->evaluate( 'string(//input[@id="ran-booster-access-expires-on"]/@data-self-destruct-min)' ) );
			self::assertSame( $checked ? $utc_today : '', $xpath->evaluate( 'string(//input[@id="ran-booster-access-expires-on"]/@min)' ) );
			self::assertSame( $checked ? 1.0 : 0.0, $xpath->evaluate( 'count(//input[@id="ran-booster-access-expires-on"][@required])' ) );
		};
		$assert_min( $html, false );
		$credential_form['self_destruct'] = true;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
		$assert_min( (string) ob_get_clean(), true );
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

	public function test_webhook_editor_supports_no_js_inline_add_and_edit_open_states(): void {
		$render_modals = function ( bool $at_capacity = false ): string {
			$has_credential_settings = false;
			$has_webhook_settings    = true;
			$webhook_at_capacity     = $at_capacity;
			$provider                = array(
				'code'             => 'gh',
				'label'            => 'GitHub',
				'credential_kinds' => array(),
				'webhook_scopes'   => array(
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
				),
			);
			$webhook_profiles        = array(
				array(
					'id'        => 'wh_owner_1',
					'label'     => 'Org hook',
					'scope'     => 'owner',
					'target'    => 'acme',
					'source'    => 'file',
					'immutable' => false,
				),
				array(
					'id'        => 'wh_constant',
					'label'     => 'Constant hook',
					'scope'     => 'owner',
					'target'    => 'locked-org',
					'source'    => 'constant',
					'immutable' => true,
				),
				array(
					'id'        => 'wh_assisted_1',
					'label'     => 'Booster managed hook',
					'scope'     => 'repository',
					'target'    => 'acme/plugin',
					'origin'    => 'assisted',
					'source'    => 'file',
					'immutable' => false,
				),
			);
			$managed_repositories    = array(
				'owners'       => array( 'acme', 'other-org' ),
				'repositories' => array(
					array( 'target' => 'acme/plugin' ),
				),
			);
			$credentials_url         = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials';
			$secrets_url             = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets';
			$credential_form         = array(
				'open'          => false,
				'id'            => '',
				'label'         => '',
				'kind'          => '',
				'configuration' => array(),
				'expires_on'    => '',
				'provider_max'  => '',
				'self_destruct' => false,
			);

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
			return (string) ob_get_clean();
		};

		try {
			// Add mode opens inline with Target visible and Cancel as a link.
			$_GET     = array( 'add_webhook_secret' => '1' );
			$add_html = $render_modals();
			$add_doc  = new \DOMDocument();
			$add_doc->loadHTML( $add_html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$add_xpath = new \DOMXPath( $add_doc );

			self::assertSame( 0.0, $add_xpath->evaluate( 'count(//*[@id="ran-booster-webhook-editor"][@hidden])' ) );
			self::assertSame( 'Add webhook secret', trim( (string) $add_xpath->evaluate( 'string(//*[@id="ran-booster-webhook-modal-title"])' ) ) );
			self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets', $add_xpath->evaluate( 'string(//form[@id="ran-booster-webhook-profile-form"]/@action)' ) );
			self::assertStringNotContainsString( '#', (string) $add_xpath->evaluate( 'string(//form[@id="ran-booster-webhook-profile-form"]/@action)' ) );
			$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets&add_webhook_secret=1#ran-booster-webhook-editor';
			$req_doc                = new \DOMDocument();
			$req_doc->loadHTML( $render_modals(), LIBXML_NOERROR | LIBXML_NOWARNING );
			$req_xpath = new \DOMXPath( $req_doc );
			self::assertSame(
				'/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets&add_webhook_secret=1',
				$req_xpath->evaluate( 'string(//form[@id="ran-booster-webhook-profile-form"]/@action)' )
			);
			unset( $_SERVER['REQUEST_URI'] );
			self::assertSame( 0.0, $add_xpath->evaluate( 'count(//*[contains(@class,"ran-booster-webhook-target-field")][@hidden])' ) );
			self::assertSame( 1.0, $add_xpath->evaluate( 'count(//select[@id="ran-booster-webhook-target"]//option[@value="acme" and @disabled])' ) );
			self::assertSame( 1.0, $add_xpath->evaluate( 'count(//select[@id="ran-booster-webhook-target"]//option[@value="other-org" and not(@disabled)])' ) );
			self::assertSame(
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets',
				$add_xpath->evaluate( 'string(//a[@data-webhook-cancel]/@href)' )
			);

			// Add mode stays closed when at capacity.
			$at_cap_doc = new \DOMDocument();
			$at_cap_doc->loadHTML( $render_modals( true ), LIBXML_NOERROR | LIBXML_NOWARNING );
			$at_cap_xpath = new \DOMXPath( $at_cap_doc );
			self::assertSame( 1.0, $at_cap_xpath->evaluate( 'count(//*[@id="ran-booster-webhook-editor"][@hidden])' ) );

			// Edit mode opens inline with saved values, immutable scope/target lock, and Cancel link.
			$_GET      = array( 'edit_webhook_secret' => 'wh_owner_1' );
			$edit_html = $render_modals();
			$edit_doc  = new \DOMDocument();
			$edit_doc->loadHTML( $edit_html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$edit_xpath = new \DOMXPath( $edit_doc );

			self::assertSame( 0.0, $edit_xpath->evaluate( 'count(//*[@id="ran-booster-webhook-editor"][@hidden])' ) );
			self::assertSame( 'Edit webhook secret', trim( (string) $edit_xpath->evaluate( 'string(//*[@id="ran-booster-webhook-modal-title"])' ) ) );
			self::assertSame( 'wh_owner_1', $edit_xpath->evaluate( 'string(//form[@id="ran-booster-webhook-profile-form"]//input[@name="ran_booster[id]"]/@value)' ) );
			self::assertSame( 'Org hook', $edit_xpath->evaluate( 'string(//input[@id="ran-booster-webhook-label"]/@value)' ) );
			self::assertSame( 1.0, $edit_xpath->evaluate( 'count(//select[@id="ran-booster-webhook-scope"]/option[@value="owner" and @selected and not(@disabled)])' ) );
			self::assertSame( 1.0, $edit_xpath->evaluate( 'count(//select[@id="ran-booster-webhook-scope"]/option[@value="repository" and @disabled])' ) );
			self::assertSame( 1.0, $edit_xpath->evaluate( 'count(//select[@id="ran-booster-webhook-target"]//option[@value="acme" and @selected and not(@disabled)])' ) );
			self::assertSame( 1.0, $edit_xpath->evaluate( 'count(//select[@id="ran-booster-webhook-target"]//option[@value="other-org" and @disabled])' ) );
			self::assertSame(
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets',
				$edit_xpath->evaluate( 'string(//a[@data-webhook-cancel]/@href)' )
			);

			// Immutable, assisted (Booster-created), and unknown IDs stay closed.
			foreach ( array( 'wh_constant', 'wh_assisted_1', 'wh_missing' ) as $blocked_id ) {
				$_GET        = array( 'edit_webhook_secret' => $blocked_id );
				$blocked_doc = new \DOMDocument();
				$blocked_doc->loadHTML( $render_modals(), LIBXML_NOERROR | LIBXML_NOWARNING );
				$blocked_xpath = new \DOMXPath( $blocked_doc );
				self::assertSame( 1.0, $blocked_xpath->evaluate( 'count(//*[@id="ran-booster-webhook-editor"][@hidden])' ), $blocked_id );
			}
		} finally {
			$_GET = array();
			unset( $_SERVER['REQUEST_URI'] );
		}
	}

	public function test_webhook_editor_renders_server_validity_indicators_with_autofocus_on_pending_failure(): void {
		try {
			$this->submit_webhook_profile_post(
				array(
					'action'      => 'save-webhook-profile',
					'provider'    => 'gh',
					'label'       => 'Org hook',
					'scope'       => 'owner',
					'target'      => 'acme',
					'secret'      => '',
					'form_source' => 'webhook_editor',
				)
			);

			$has_credential_settings = false;
			$has_webhook_settings    = true;
			$provider                = array(
				'code'             => 'gh',
				'label'            => 'GitHub',
				'credential_kinds' => array(),
				'webhook_scopes'   => array(
					array(
						'code'               => 'owner',
						'label'              => 'Owner',
						'requires_target'    => true,
						'target_label'       => 'Owner',
						'target_placeholder' => 'owner',
						'description'        => 'Choose a managed owner.',
					),
				),
			);
			$webhook_profiles        = array();
			$managed_repositories    = array(
				'owners'       => array( 'acme' ),
				'repositories' => array(),
			);
			$credentials_url         = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials';
			$secrets_url             = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets';
			$credential_form         = array(
				'open'          => false,
				'id'            => '',
				'label'         => '',
				'kind'          => '',
				'configuration' => array(),
				'expires_on'    => '',
				'provider_max'  => '',
				'self_destruct' => false,
			);

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
			$html = (string) ob_get_clean();

			$doc = new \DOMDocument();
			$doc->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new \DOMXPath( $doc );

			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-webhook-editor"][@hidden])' ) );
			self::assertSame( 'true', $xpath->evaluate( 'string(//*[@id="ran-booster-webhook-editor"]/@data-webhook-draft)' ) );
			self::assertSame( 'Org hook', $xpath->evaluate( 'string(//input[@id="ran-booster-webhook-label"]/@value)' ) );
			self::assertSame( 'true', $xpath->evaluate( 'string(//input[@id="ran-booster-webhook-secret"]/@aria-invalid)' ) );
			self::assertSame(
				'ran-booster-webhook-secret-error ran-booster-webhook-secret-guidance',
				$xpath->evaluate( 'string(//input[@id="ran-booster-webhook-secret"]/@aria-describedby)' )
			);
			self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-webhook-secret"][@autofocus])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//p[@id="ran-booster-webhook-secret-error"][@hidden])' ) );
			self::assertSame( 'Enter the webhook secret.', trim( (string) $xpath->evaluate( 'string(//p[@id="ran-booster-webhook-secret-error"])' ) ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-webhook-profile-error"][@hidden])' ) );
		} finally {
			\RAN\Admin\ProviderProfileAdminController::take_webhook_failure( 'gh' );
		}
	}

	public function test_provider_repository_detail_plumbs_pending_webhook_secret_error_into_manual_setup(): void {
		$this->submit_webhook_profile_post(
			array(
				'action'      => 'save-webhook-profile',
				'provider'    => 'gh',
				'label'       => 'owner/repo',
				'scope'       => 'repository',
				'target'      => 'Owner/Repo',
				'secret'      => 'too-short',
				'form_source' => 'manual_setup',
			)
		);

		try {
			$provider                            = array(
				'code'             => 'gh',
				'label'            => 'GitHub',
				'credential_kinds' => array(),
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
				'capabilities'     => array(
					'credentials' => false,
					'webhooks'    => true,
				),
			);
			$provider_view                       = 'overview';
			$provider_task                       = 'repositories';
			$requested_repository_id             = 'repo-1';
			$selected_repository_row             = array(
				'repository'          => 'owner/repo',
				'repository_id'       => 'repo-1',
				'has_branch_consumer' => true,
				'package_summaries'   => array(),
				'details'             => array(),
				'actions'             => array(),
			);
			$has_credential_settings             = false;
			$has_webhook_settings                = true;
			$provider_has_webhook_settings       = true;
			$repository_inventory_available      = true;
			$repository_integration_available    = true;
			$storage_unavailable                 = false;
			$storage_setup_on_save               = false;
			$file_mods_disabled                  = false;
			$webhook_profiles                    = array();
			$webhook_assistance_provider_capable = false;
			$webhook_assistance_site_ready       = true;
			$credential_row_count                = 0;
			$ready_webhook_profile_count         = 0;
			$webhook_row_count                   = 0;
			$webhook_secret_limit                = 16;
			$webhook_at_capacity                 = false;
			$webhook_over_limit                  = false;
			$webhook_owner_scope                 = false;
			$credential_scopes                   = array();
			$credential_sort_urls                = array();
			$package_type_labels                 = array();
			$provider_mutation_fields            = array();
			$task_request_urls                   = array();
			$task_urls                           = array();
			$webhook_sort_urls                   = array();
			$credential_pagination               = array(
				'item_count_label' => '',
				'page_label'       => '',
				'current'          => 1,
				'pages'            => 1,
				'per_page'         => 10,
				'action_url'       => '',
				'hidden_fields'    => array(),
				'previous_url'     => '',
				'next_url'         => '',
			);
			$provider_list_state                 = array(
				'orderby'  => '',
				'order'    => 'asc',
				'per_page' => 10,
				'kind'     => '',
				'scope'    => '',
				'status'   => '',
				'search'   => '',
			);
			$webhook_pagination                  = $credential_pagination + array( 'page_size' => false );
			$credential_list                     = array(
				'rows'    => array(),
				'total'   => 0,
				'pages'   => 1,
				'current' => 1,
			);
			$webhook_list                        = $credential_list;
			$credential_summary                  = array(
				'tone'        => 'neutral',
				'status'      => '',
				'heading'     => '',
				'description' => '',
			);
			$webhook_summary                     = $credential_summary;
			$webhook_setup                       = array( 'event' => 'Just the push event' );
			$public_lookup_profile               = null;
			$repository_table_rows               = array();
			$webhook_site_reasons                = array();
			$webhook_management                  = null;
			$activity_url                        = 'https://example.test/activity';
			$credential_management_description   = '';
			$add_credential_url                  = 'https://example.test/add-cred';
			$credential_form                     = array();
			$credentials_url                     = 'https://example.test/creds';
			$credential_return_url               = null;
			$provider_confirm_action             = null;
			$delete_webhook_interaction_values   = '{}';
			$empty_repository_description        = '';
			$install_plugin_url                  = '';
			$install_theme_url                   = '';
			$manual_setup_description            = '';
			$overview_url                        = 'https://example.test/overview';
			$provider_instructions_label         = '';
			$provider_list_action_url            = '';
			$provider_return_url                 = 'https://example.test/return';
			$repository_list_url                 = 'https://example.test/repos';
			$repository_row_count_label          = '';
			$repository_webhook_description      = '';
			$secret_management_description       = '';
			$secrets_url                         = 'https://example.test/secrets';
			$webhook_endpoint                    = 'https://example.test/wp-json/ran-booster/v1/webhooks/gh';
			$webhook_operations_url              = '';
			$status_summary_renderer             = new \RAN\Admin\Component\AdminStatusSummaryRenderer();
			$repository_detail_renderer          = new \RAN\Admin\Component\RepositoryDetailRenderer();
			$repository_table_renderer           = new \RAN\Admin\Component\RepositoryTableRenderer();
			$provider_management_table_renderer  = new \RAN\Admin\Component\ProviderManagementTableRenderer();

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$html = (string) ob_get_clean();

			$doc = new \DOMDocument();
			$doc->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new \DOMXPath( $doc );

			self::assertSame( 'true', $xpath->evaluate( 'string(//input[@id="ran-booster-manual-webhook-secret"]/@aria-invalid)' ) );
			self::assertSame(
				'ran-booster-manual-webhook-secret-error ran-booster-manual-webhook-secret-guidance',
				$xpath->evaluate( 'string(//input[@id="ran-booster-manual-webhook-secret"]/@aria-describedby)' )
			);
			self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-manual-webhook-secret"][@autofocus])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//p[@id="ran-booster-manual-webhook-secret-error"][@hidden])' ) );
			self::assertSame(
				'Enter a webhook secret containing 32 to 512 bytes without control characters.',
				trim( (string) $xpath->evaluate( 'string(//p[@id="ran-booster-manual-webhook-secret-error"])' ) )
			);
		} finally {
			\RAN\Admin\ProviderProfileAdminController::take_webhook_failure( 'gh' );
		}
	}

	public function test_signing_secrets_table_hides_edit_for_assisted_secrets_while_keeping_delete_and_manual_edit(): void {
		$provider                            = array(
			'code'             => 'gh',
			'label'            => 'GitHub',
			'credential_kinds' => array(),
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
			'capabilities'     => array(
				'credentials' => false,
				'webhooks'    => true,
			),
		);
		$provider_view                       = 'signing-secrets';
		$provider_task                       = 'repositories';
		$requested_repository_id             = '';
		$selected_repository_row             = null;
		$has_credential_settings             = false;
		$has_webhook_settings                = true;
		$provider_has_webhook_settings       = true;
		$repository_inventory_available      = true;
		$repository_integration_available    = true;
		$storage_unavailable                 = false;
		$storage_setup_on_save               = false;
		$file_mods_disabled                  = false;
		$manual_row                          = array(
			'id'                        => 'wh_manual_1',
			'label'                     => 'Manual repo hook',
			'scope'                     => 'repository',
			'scope_label'               => 'Repository',
			'target'                    => 'acme/manual',
			'origin'                    => 'manual',
			'source'                    => 'file',
			'immutable'                 => false,
			'editable'                  => true,
			'retired'                   => false,
			'usage'                     => array(
				'available' => true,
				'total'     => 0,
			),
			'usage_label'               => 'Not used',
			'health_label'              => 'Saved · Remote delivery not verified by Core',
			'delete_confirmation'       => 'Remove this local secret?',
			'delete_confirmation_title' => 'Delete webhook secret',
		);
		$assisted_row                        = array(
			'id'                        => 'wh_assisted_1',
			'label'                     => 'Booster managed hook',
			'scope'                     => 'repository',
			'scope_label'               => 'Repository',
			'target'                    => 'acme/assisted',
			'origin'                    => 'assisted',
			'source'                    => 'file',
			'immutable'                 => false,
			'editable'                  => true,
			'retired'                   => false,
			'usage'                     => array(
				'available' => true,
				'total'     => 0,
			),
			'usage_label'               => 'Not used',
			'health_label'              => 'Saved · Remote delivery not verified by Core',
			'delete_confirmation'       => 'Remove this local secret?',
			'delete_confirmation_title' => 'Delete webhook secret',
		);
		$webhook_profiles                    = array( $manual_row, $assisted_row );
		$webhook_assistance_provider_capable = false;
		$webhook_assistance_site_ready       = true;
		$credential_row_count                = 0;
		$ready_webhook_profile_count         = 2;
		$webhook_row_count                   = 2;
		$webhook_secret_limit                = 16;
		$webhook_at_capacity                 = false;
		$webhook_over_limit                  = false;
		$webhook_owner_scope                 = false;
		$credential_scopes                   = array();
		$credential_sort_urls                = array();
		$package_type_labels                 = array();
		$provider_mutation_fields            = array();
		$task_request_urls                   = array();
		$task_urls                           = array();
		$webhook_sort_urls                   = array(
			'name'   => 'https://example.test/secrets?orderby=name',
			'scope'  => 'https://example.test/secrets?orderby=scope',
			'usage'  => 'https://example.test/secrets?orderby=usage',
			'health' => 'https://example.test/secrets?orderby=health',
		);
		$credential_pagination               = array(
			'item_count_label' => '2 of 16 secrets',
			'page_label'       => 'Page 1 of 1',
			'current'          => 1,
			'pages'            => 1,
			'per_page'         => 20,
			'action_url'       => 'https://example.test/secrets',
			'hidden_fields'    => array(),
			'previous_url'     => '',
			'next_url'         => '',
		);
		$provider_list_state                 = array(
			'orderby'  => '',
			'order'    => 'asc',
			'per_page' => 20,
			'kind'     => '',
			'scope'    => '',
			'status'   => '',
			'search'   => '',
		);
		$webhook_pagination                  = $credential_pagination + array( 'page_size' => false );
		$credential_list                     = array(
			'rows'    => array(),
			'total'   => 0,
			'pages'   => 1,
			'current' => 1,
		);
		$webhook_list                        = array(
			'rows'    => $webhook_profiles,
			'total'   => 2,
			'pages'   => 1,
			'current' => 1,
		);
		$credential_summary                  = array(
			'tone'        => 'neutral',
			'status'      => '',
			'heading'     => '',
			'description' => '',
		);
		$webhook_summary                     = $credential_summary;
		$webhook_setup                       = null;
		$public_lookup_profile               = null;
		$repository_table_rows               = array();
		$webhook_site_reasons                = array();
		$webhook_management                  = null;
		$activity_url                        = 'https://example.test/activity';
		$credential_management_description   = '';
		$add_credential_url                  = 'https://example.test/add-cred';
		$credential_form                     = array();
		$credentials_url                     = 'https://example.test/creds';
		$credential_return_url               = null;
		$provider_confirm_action             = null;
		$delete_webhook_interaction_values   = '{}';
		$empty_repository_description        = '';
		$install_plugin_url                  = '';
		$install_theme_url                   = '';
		$manual_setup_description            = '';
		$overview_url                        = 'https://example.test/overview';
		$provider_instructions_label         = '';
		$provider_list_action_url            = 'https://example.test/secrets';
		$provider_return_url                 = 'https://example.test/return';
		$repository_list_url                 = 'https://example.test/repos';
		$repository_row_count_label          = '';
		$repository_webhook_description      = '';
		$secret_management_description       = 'Manage webhook secrets.';
		$secrets_url                         = 'https://example.test/secrets';
		$webhook_endpoint                    = 'https://example.test/wp-json/ran-booster/v1/webhooks/gh';
		$webhook_operations_url              = '';
		$status_summary_renderer             = new \RAN\Admin\Component\AdminStatusSummaryRenderer();
		$repository_detail_renderer          = new \RAN\Admin\Component\RepositoryDetailRenderer();
		$repository_table_renderer           = new \RAN\Admin\Component\RepositoryTableRenderer();
		$provider_management_table_renderer  = new \RAN\Admin\Component\ProviderManagementTableRenderer();

		try {
			$_GET = array( 'edit_webhook_secret' => 'wh_assisted_1' );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$html = (string) ob_get_clean();

			$doc = new \DOMDocument();
			$doc->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new \DOMXPath( $doc );

			self::assertSame( 1.0, $xpath->evaluate( 'count(//a[@data-modal="webhook" and @data-id="wh_manual_1" and normalize-space(.)="Edit"])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//a[@data-modal="webhook" and @data-id="wh_assisted_1"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//form[.//input[@name="ran_booster[id]" and @value="wh_manual_1"]]//button[normalize-space(.)="Delete"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//form[.//input[@name="ran_booster[id]" and @value="wh_assisted_1"]]//button[normalize-space(.)="Delete"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-webhook-editor"][@hidden])' ) );
		} finally {
			$_GET = array();
		}
	}

	public function test_webhook_editor_shows_pre_save_warning_only_when_editing_an_in_use_secret(): void {
		$render = static function ( bool $managed ): string {
			$has_credential_settings = false;
			$has_webhook_settings    = true;
			$provider                = array(
				'code'             => 'gh',
				'label'            => 'GitHub',
				'credential_kinds' => array(),
				'capabilities'     => array(
					'webhooks'          => true,
					'webhook_lifecycle' => $managed,
				),
				'webhook_scopes'   => array(
					array(
						'code'               => 'owner',
						'label'              => 'Owner',
						'requires_target'    => true,
						'target_label'       => 'Owner',
						'target_placeholder' => 'owner',
						'description'        => '',
					),
				),
			);
			$webhook_profiles        = array(
				array(
					'id'                => 'wh_in_use',
					'label'             => 'Used org hook',
					'scope'             => 'owner',
					'target'            => 'acme',
					'origin'            => 'manual',
					'source'            => 'file',
					'immutable'         => false,
					'configured'        => true,
					'push_repositories' => array(
						array(
							'repository' => 'acme/plugin',
							'url'        => 'https://example.test/repo',
						),
					),
				),
				array(
					'id'                => 'wh_unused',
					'label'             => 'Unused org hook',
					'scope'             => 'owner',
					'target'            => 'idle',
					'origin'            => 'manual',
					'source'            => 'file',
					'immutable'         => false,
					'configured'        => true,
					'push_repositories' => array(),
				),
			);
			$managed_repositories    = array(
				'owners'       => array( 'acme', 'idle' ),
				'repositories' => array(),
			);
			$credentials_url         = 'https://example.test/creds';
			$secrets_url             = 'https://example.test/secrets';
			$credential_form         = array();

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
			return (string) ob_get_clean();
		};

		try {
			// Managed provider editing an in-use secret shows the Set up + by-hand warning and preserves blank-keeps-saved guidance.
			$_GET = array( 'edit_webhook_secret' => 'wh_in_use' );
			$doc  = new \DOMDocument();
			$doc->loadHTML( $render( true ), LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new \DOMXPath( $doc );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-ran-booster-webhook-in-use-warning][@hidden])' ) );
			$warning = trim( (string) $xpath->evaluate( 'string(//*[@data-ran-booster-webhook-in-use-warning])' ) );
			self::assertStringContainsString( 'Set up', $warning );
			self::assertStringContainsString( 'by hand', $warning );
			self::assertStringContainsString( 'Leave the secret field blank to keep the saved value.', $warning );

			// Non-managed provider editing an in-use secret uses provider-update wording without Set up.
			$manual_doc = new \DOMDocument();
			$manual_doc->loadHTML( $render( false ), LIBXML_NOERROR | LIBXML_NOWARNING );
			$manual_xpath   = new \DOMXPath( $manual_doc );
			$manual_warning = trim( (string) $manual_xpath->evaluate( 'string(//*[@data-ran-booster-webhook-in-use-warning])' ) );
			self::assertSame( 0.0, $manual_xpath->evaluate( 'count(//*[@data-ran-booster-webhook-in-use-warning][@hidden])' ) );
			self::assertStringNotContainsString( 'Set up', $manual_warning );
			self::assertStringContainsString( 'GitHub', $manual_warning );

			// Unused edit and Add modes keep the warning hidden.
			foreach ( array( array( 'edit_webhook_secret' => 'wh_unused' ), array( 'add_webhook_secret' => '1' ) ) as $query ) {
				$_GET       = $query;
				$hidden_doc = new \DOMDocument();
				$hidden_doc->loadHTML( $render( true ), LIBXML_NOERROR | LIBXML_NOWARNING );
				$hidden_xpath = new \DOMXPath( $hidden_doc );
				self::assertSame( 1.0, $hidden_xpath->evaluate( 'count(//*[@data-ran-booster-webhook-in-use-warning][@hidden])' ) );
			}
		} finally {
			$_GET = array();
		}
	}

	public function test_repository_detail_mounts_webhook_editor_only_for_editable_manual_secret_without_duplicate_error_ids(): void {
		$provider                            = array(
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
			'capabilities'     => array(
				'credentials'       => true,
				'webhooks'          => true,
				'webhook_lifecycle' => true,
			),
		);
		$provider_view                       = 'overview';
		$provider_task                       = 'repositories';
		$requested_repository_id             = '101';
		$selected_repository_row             = array(
			'repository'            => 'acme/plugin',
			'repository_id'         => '101',
			'source_key'            => 'branch',
			'has_branch_consumer'   => true,
			'local_secret_coverage' => 'repository',
			'package_summaries'     => array(),
			'details'               => array(),
			'actions'               => array(),
		);
		$has_credential_settings             = true;
		$has_webhook_settings                = true;
		$provider_has_webhook_settings       = true;
		$repository_inventory_available      = true;
		$repository_integration_available    = true;
		$storage_unavailable                 = false;
		$storage_setup_on_save               = false;
		$file_mods_disabled                  = false;
		$webhook_profiles                    = array(
			array(
				'id'           => 'wh_manual_repo',
				'label'        => 'Manual repo hook',
				'scope'        => 'repository',
				'target'       => 'acme/plugin',
				'authority_id' => '101',
				'origin'       => 'manual',
				'source'       => 'file',
				'immutable'    => false,
				'configured'   => true,
				'editable'     => true,
				'retired'      => false,
			),
		);
		$managed_repositories                = array(
			'owners'       => array( 'acme' ),
			'repositories' => array( array( 'target' => 'acme/plugin' ) ),
		);
		$webhook_assistance_provider_capable = true;
		$webhook_assistance_site_ready       = true;
		$credential_row_count                = 0;
		$ready_webhook_profile_count         = 1;
		$webhook_row_count                   = 1;
		$webhook_secret_limit                = 16;
		$webhook_at_capacity                 = false;
		$webhook_over_limit                  = false;
		$webhook_owner_scope                 = false;
		$credential_scopes                   = array();
		$credential_sort_urls                = array();
		$package_type_labels                 = array();
		$provider_mutation_fields            = array();
		$task_request_urls                   = array();
		$task_urls                           = array();
		$webhook_sort_urls                   = array();
		$credential_pagination               = array(
			'item_count_label' => '0 items',
			'page_label'       => 'Page 1 of 1',
			'current'          => 1,
			'pages'            => 1,
			'per_page'         => 20,
			'action_url'       => '',
			'hidden_fields'    => array(),
			'previous_url'     => '',
			'next_url'         => '',
		);
		$provider_list_state                 = array(
			'orderby'  => 'name',
			'order'    => 'asc',
			'per_page' => 20,
			'kind'     => '',
			'scope'    => '',
			'status'   => '',
			'search'   => '',
		);
		$webhook_pagination                  = $credential_pagination + array( 'page_size' => false );
		$credential_list                     = array(
			'rows'    => array(),
			'total'   => 0,
			'pages'   => 1,
			'current' => 1,
		);
		$webhook_list                        = $credential_list;
		$credential_summary                  = array(
			'tone'        => 'neutral',
			'status'      => '',
			'heading'     => '',
			'description' => '',
		);
		$webhook_summary                     = $credential_summary;
		$webhook_setup                       = array( 'event' => 'Just the push event' );
		$public_lookup_profile               = null;
		$repository_table_rows               = array();
		$webhook_site_reasons                = array();
		$webhook_management                  = null;
		$activity_url                        = 'https://example.test/activity';
		$credential_management_description   = '';
		$add_credential_url                  = 'https://example.test/add-cred';
		$credential_form                     = array( 'open' => false );
		$credentials_url                     = 'https://example.test/creds';
		$credential_return_url               = null;
		$provider_confirm_action             = null;
		$delete_webhook_interaction_values   = '{}';
		$empty_repository_description        = '';
		$install_plugin_url                  = '';
		$install_theme_url                   = '';
		$manual_setup_description            = '';
		$overview_url                        = 'https://example.test/overview';
		$provider_instructions_label         = '';
		$provider_list_action_url            = '';
		$provider_return_url                 = 'https://example.test/return';
		$repository_list_url                 = 'https://example.test/repos';
		$repository_row_count_label          = '';
		$repository_webhook_description      = '';
		$secret_management_description       = '';
		$secrets_url                         = 'https://example.test/secrets';
		$webhook_endpoint                    = 'https://example.test/wp-json/ran-booster/v1/webhooks/gh';
		$webhook_operations_url              = '';
		$status_summary_renderer             = new \RAN\Admin\Component\AdminStatusSummaryRenderer();
		$repository_detail_renderer          = new \RAN\Admin\Component\RepositoryDetailRenderer();
		$repository_table_renderer           = new \RAN\Admin\Component\RepositoryTableRenderer();
		$provider_management_table_renderer  = new \RAN\Admin\Component\ProviderManagementTableRenderer();

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		$doc = new \DOMDocument();
		$doc->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $doc );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-webhook-editor"][@hidden])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-credential-editor"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-webhook-profile-error"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-manual-webhook-profile-error"])' ) );
	}

	public function test_repository_detail_unifies_secret_supports_manual_only_edit_preserves_editor_draft_and_enforces_authority(): void {
		$render_repo = static function ( bool $managed_lifecycle = false ): string {
			$provider                            = array(
				'code'             => 'gh',
				'label'            => 'GitHub',
				'credential_kinds' => array(),
				'webhook_scopes'   => array(
					array(
						'code'               => 'owner',
						'label'              => 'Owner',
						'requires_target'    => true,
						'target_label'       => 'Owner',
						'target_placeholder' => 'owner',
						'description'        => '',
					),
					array(
						'code'               => 'repository',
						'label'              => 'Repository',
						'requires_target'    => true,
						'target_label'       => 'Repository',
						'target_placeholder' => 'owner/repo',
						'description'        => '',
					),
				),
				'capabilities'     => array(
					'credentials'       => false,
					'webhooks'          => true,
					'webhook_lifecycle' => $managed_lifecycle,
				),
			);
			$provider_view                       = 'overview';
			$provider_task                       = 'repositories';
			$requested_repository_id             = '101';
			$selected_repository_row             = array(
				'repository'            => 'acme/plugin',
				'repository_id'         => '101',
				'source_key'            => 'branch',
				'has_branch_consumer'   => true,
				'local_secret_coverage' => 'repository',
				'package_summaries'     => array(),
				'details'               => array(),
				'actions'               => array(),
			);
			$has_credential_settings             = false;
			$has_webhook_settings                = true;
			$provider_has_webhook_settings       = true;
			$repository_inventory_available      = true;
			$repository_integration_available    = true;
			$storage_unavailable                 = false;
			$storage_setup_on_save               = false;
			$file_mods_disabled                  = false;
			$webhook_profiles                    = array(
				array(
					'id'           => 'wh_repo_1',
					'label'        => 'Repo hook',
					'scope'        => 'repository',
					'target'       => 'acme/plugin',
					'authority_id' => '101',
					'origin'       => 'manual',
					'source'       => 'file',
					'immutable'    => false,
					'configured'   => true,
					'editable'     => true,
					'retired'      => false,
				),
				array(
					'id'         => 'wh_owner_1',
					'label'      => 'Shared org hook',
					'scope'      => 'owner',
					'target'     => 'acme',
					'origin'     => 'manual',
					'source'     => 'file',
					'immutable'  => false,
					'configured' => true,
					'editable'   => true,
					'retired'    => false,
				),
			);
			$webhook_assistance_readiness        = array(
				'site'         => array(
					'status'       => 'ready',
					'reason_codes' => array(),
					'callback_url' => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
				),
				'repositories' => array(
					array(
						'repository_id'           => '101',
						'repository'              => 'acme/plugin',
						'last_verified_secret_id' => 'wh_owner_1',
						'created_secret_id'       => null,
					),
				),
			);
			$managed_repositories                = array(
				'owners'       => array( 'acme' ),
				'repositories' => array( array( 'target' => 'acme/plugin' ) ),
			);
			$webhook_assistance_provider_capable = true;
			$webhook_assistance_site_ready       = true;
			$credential_row_count                = 0;
			$ready_webhook_profile_count         = 2;
			$webhook_row_count                   = 2;
			$webhook_secret_limit                = 16;
			$webhook_at_capacity                 = false;
			$webhook_over_limit                  = false;
			$webhook_owner_scope                 = true;
			$credential_scopes                   = array();
			$credential_sort_urls                = array();
			$package_type_labels                 = array();
			$provider_mutation_fields            = array();
			$task_request_urls                   = array();
			$task_urls                           = array();
			$webhook_sort_urls                   = array();
			$credential_pagination               = array(
				'item_count_label' => '0 items',
				'page_label'       => 'Page 1 of 1',
				'current'          => 1,
				'pages'            => 1,
				'per_page'         => 20,
				'action_url'       => '',
				'hidden_fields'    => array(),
				'previous_url'     => '',
				'next_url'         => '',
			);
			$provider_list_state                 = array(
				'orderby'  => 'name',
				'order'    => 'asc',
				'per_page' => 20,
				'kind'     => '',
				'scope'    => '',
				'status'   => '',
				'search'   => '',
			);
			$webhook_pagination                  = $credential_pagination + array( 'page_size' => false );
			$credential_list                     = array(
				'rows'    => array(),
				'total'   => 0,
				'pages'   => 1,
				'current' => 1,
			);
			$webhook_list                        = $credential_list;
			$credential_summary                  = array(
				'tone'        => 'neutral',
				'status'      => '',
				'heading'     => '',
				'description' => '',
			);
			$webhook_summary                     = $credential_summary;
			$webhook_setup                       = array( 'event' => 'Just the push event' );
			$public_lookup_profile               = null;
			$repository_table_rows               = array();
			$webhook_site_reasons                = array();
			$webhook_management                  = null;
			$activity_url                        = 'https://example.test/activity';
			$credential_management_description   = '';
			$add_credential_url                  = 'https://example.test/add-cred';
			$credential_form                     = array( 'open' => false );
			$credentials_url                     = 'https://example.test/creds';
			$credential_return_url               = null;
			$provider_confirm_action             = null;
			$delete_webhook_interaction_values   = '{}';
			$empty_repository_description        = '';
			$install_plugin_url                  = '';
			$install_theme_url                   = '';
			$manual_setup_description            = '';
			$overview_url                        = 'https://example.test/overview';
			$provider_instructions_label         = '';
			$provider_list_action_url            = '';
			$provider_return_url                 = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101';
			$repository_list_url                 = 'https://example.test/repos';
			$repository_row_count_label          = '';
			$repository_webhook_description      = '';
			$secret_management_description       = '';
			$secrets_url                         = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets';
			$webhook_endpoint                    = 'https://example.test/wp-json/ran-booster/v1/webhooks/gh';
			$webhook_operations_url              = '';
			$status_summary_renderer             = new \RAN\Admin\Component\AdminStatusSummaryRenderer();
			$repository_detail_renderer          = new \RAN\Admin\Component\RepositoryDetailRenderer();
			$repository_table_renderer           = new \RAN\Admin\Component\RepositoryTableRenderer();
			$provider_management_table_renderer  = new \RAN\Admin\Component\ProviderManagementTableRenderer();

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			return (string) ob_get_clean();
		};

		$previous_caps = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		try {
			// 1. Manual-only provider names the last-verified owner secret consistently in both card and sidebar, with no-JS Edit secret staying on the repository route.
			$html = $render_repo( false );
			$doc  = new \DOMDocument();
			$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new \DOMXPath( $doc );

			self::assertSame( 'Shared org hook', trim( (string) $xpath->evaluate( 'string(//*[@data-ran-booster-repository-webhook-secret]//strong)' ) ) );
			self::assertStringContainsString( 'Owner · acme', (string) $xpath->evaluate( 'string(//*[@data-ran-booster-repository-webhook-secret])' ) );
			self::assertStringContainsString( 'Shared org hook (Owner)', (string) $xpath->evaluate( 'string(//*[@data-ran-booster-repository-summary])' ) );
			self::assertSame(
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101&edit_webhook_secret=wh_owner_1#ran-booster-webhook-editor',
				(string) $xpath->evaluate( 'string(//*[@data-ran-booster-repository-webhook-secret]//a[@data-modal="webhook"]/@href)' )
			);

			// 2. A failed repository-route edit POST preserves the draft for #ran-booster-webhook-editor instead of being consumed by Manual setup, and Cancel stays on the repository route.
			$_GET = array( 'edit_webhook_secret' => 'wh_owner_1' );
			$this->submit_webhook_profile_post(
				array(
					'action'      => 'save-webhook-profile',
					'provider'    => 'gh',
					'id'          => 'wh_owner_1',
					'label'       => '',
					'scope'       => 'owner',
					'target'      => 'acme',
					'secret'      => '',
					'form_source' => 'webhook_editor',
				)
			);
			$failed_html = $render_repo( false );
			$failed_doc  = new \DOMDocument();
			$failed_doc->loadHTML( '<?xml encoding="utf-8" ?>' . $failed_html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$failed_xpath = new \DOMXPath( $failed_doc );

			self::assertSame( 0.0, $failed_xpath->evaluate( 'count(//*[@id="ran-booster-webhook-editor"][@hidden])' ) );
			self::assertSame( 0.0, $failed_xpath->evaluate( 'count(//*[@id="ran-booster-webhook-label-error"][@hidden])' ) );
			self::assertSame( 'Enter a label for this credential.', trim( (string) $failed_xpath->evaluate( 'string(//*[@id="ran-booster-webhook-label-error"])' ) ) );
			self::assertSame( 0.0, $failed_xpath->evaluate( 'count(//*[@data-ran-booster-webhook-in-use-warning][@hidden])' ) );
			self::assertSame( 1.0, $failed_xpath->evaluate( 'count(//*[@id="ran-booster-manual-webhook-secret-error"][@hidden])' ) );
			self::assertSame(
				'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101',
				(string) $failed_xpath->evaluate( 'string(//a[@data-webhook-cancel]/@href)' )
			);

			// 3. A manual_setup failure with a non-secret field error (for example a stale target after repository rename) stays in Manual setup and suppresses a stale edit_webhook_secret query param.
			$_GET = array( 'edit_webhook_secret' => 'wh_owner_1' );
			$this->submit_webhook_profile_post(
				array(
					'action'      => 'save-webhook-profile',
					'provider'    => 'gh',
					'id'          => 'wh_repo_1',
					'label'       => 'Repo hook',
					'scope'       => 'repository',
					'target'      => 'acme/renamed-old-plugin',
					'secret'      => str_repeat( 's', 32 ),
					'form_source' => 'manual_setup',
				)
			);
			$manual_target_html = $render_repo( false );
			$manual_target_doc  = new \DOMDocument();
			$manual_target_doc->loadHTML( '<?xml encoding="utf-8" ?>' . $manual_target_html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$manual_target_xpath = new \DOMXPath( $manual_target_doc );

			self::assertSame( 1.0, $manual_target_xpath->evaluate( 'count(//*[@id="ran-booster-webhook-editor"][@hidden][@data-webhook-draft="false"])' ) );
			self::assertSame( 1.0, $manual_target_xpath->evaluate( 'count(//*[@id="ran-booster-manual-webhook-profile-error"][@role="alert"][not(@hidden)])' ) );
			self::assertSame(
				'Choose a managed repository with exactly one stable Git provider identity before creating a repository-scoped webhook secret.',
				trim( (string) $manual_target_xpath->evaluate( 'string(//*[@id="ran-booster-manual-webhook-profile-error"])' ) )
			);

			// 3b. The non-editable Manual setup fallback still renders the alert with id="ran-booster-manual-webhook-profile-error".
			$manual_setup = array(
				'provider_code'         => 'gh',
				'provider_label'        => 'GitHub',
				'repository'            => 'acme/plugin',
				'webhooks_url'          => 'https://github.com/acme/plugin/settings/hooks',
				'payload_url'           => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
				'event'                 => 'Push events',
				'profiles'              => array(),
				'selected_profile_id'   => '',
				'repository_profile'    => null,
				'can_save_secret'       => false,
				'save_disabled_reason'  => 'File changes are disabled.',
				'storage_setup_on_save' => false,
				'interaction_values'    => '{}',
				'field_prefix'          => 'ran-booster-manual-webhook',
				'form_error'            => 'Choose a managed repository for this webhook secret.',
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider/manual-setup.php';
			$fallback_html = (string) ob_get_clean();
			$fallback_doc  = new \DOMDocument();
			$fallback_doc->loadHTML( '<?xml encoding="utf-8" ?>' . $fallback_html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$fallback_xpath = new \DOMXPath( $fallback_doc );

			self::assertSame( 1.0, $fallback_xpath->evaluate( 'count(//*[@id="ran-booster-manual-webhook-profile-error"][@role="alert"][not(@hidden)])' ) );
			self::assertSame(
				'Choose a managed repository for this webhook secret.',
				trim( (string) $fallback_xpath->evaluate( 'string(//*[@id="ran-booster-manual-webhook-profile-error"])' ) )
			);

			// 4. Without activate_plugins (CredentialAuthority::held() === false), secret metadata, Edit secret, manual Save controls, and the shared editor mount are omitted.
			$_GET                                     = array();
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => false,
			);
			$unauth_html                              = $render_repo( false );
			$unauth_doc                               = new \DOMDocument();
			$unauth_doc->loadHTML( '<?xml encoding="utf-8" ?>' . $unauth_html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$unauth_xpath = new \DOMXPath( $unauth_doc );

			self::assertSame( 0.0, $unauth_xpath->evaluate( 'count(//*[@data-ran-booster-repository-webhook-secret])' ) );
			self::assertStringNotContainsString( 'Shared org hook', $unauth_html );
			self::assertStringNotContainsString( 'Save webhook secret', $unauth_html );
			self::assertSame( 0.0, $unauth_xpath->evaluate( 'count(//*[@id="ran-booster-webhook-editor"])' ) );
		} finally {
			$_GET = array();
			\RAN\Admin\ProviderProfileAdminController::take_webhook_failure( 'gh' );
			if ( null === $previous_caps ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_caps;
			}
		}
	}

	public function test_webhook_modals_and_manual_setup_use_distinct_error_targets_omit_hidden_alert_role_and_emit_conditional_required(): void {
		$render_modals = static function ( array $scopes, array $profiles = array() ): string {
			$has_credential_settings = false;
			$has_webhook_settings    = true;
			$provider                = array(
				'code'             => 'gh',
				'label'            => 'GitHub',
				'credential_kinds' => array(),
				'webhook_scopes'   => $scopes,
			);
			$webhook_profiles        = $profiles;
			$managed_repositories    = array(
				'owners'       => array( 'acme' ),
				'repositories' => array( array( 'target' => 'acme/plugin' ) ),
			);
			$credentials_url         = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials';
			$secrets_url             = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets';
			$credential_form         = array(
				'open'          => false,
				'id'            => '',
				'label'         => '',
				'kind'          => '',
				'configuration' => array(),
				'expires_on'    => '',
				'provider_max'  => '',
				'self_destruct' => false,
			);

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
			return (string) ob_get_clean();
		};

		try {
			// 1. Server-opened Add webhook secret with target-requiring scope emits required on both target and secret, and omits role="alert" on the initially hidden error slot.
			$_GET       = array( 'add_webhook_secret' => '1' );
			$target_doc = new \DOMDocument();
			$target_doc->loadHTML(
				$render_modals(
					array(
						array(
							'code'               => 'owner',
							'label'              => 'Owner',
							'requires_target'    => true,
							'target_label'       => 'Owner',
							'target_placeholder' => 'owner',
							'description'        => 'Choose a managed owner.',
						),
					)
				),
				LIBXML_NOERROR | LIBXML_NOWARNING
			);
			$target_xpath = new \DOMXPath( $target_doc );

			self::assertSame( 1.0, $target_xpath->evaluate( 'count(//select[@id="ran-booster-webhook-target"][@required])' ) );
			self::assertSame( 1.0, $target_xpath->evaluate( 'count(//input[@id="ran-booster-webhook-secret"][@required])' ) );
			self::assertSame( 1.0, $target_xpath->evaluate( 'count(//*[@id="ran-booster-webhook-profile-error"][@hidden][@tabindex="-1"][not(@role)][not(@data-fallback-error-id)])' ) );

			// 2. Server-opened Edit webhook secret with non-target scope omits required on target and secret.
			$_GET          = array( 'edit_webhook_secret' => 'wh_site_1' );
			$no_target_doc = new \DOMDocument();
			$no_target_doc->loadHTML(
				$render_modals(
					array(
						array(
							'code'               => 'site',
							'label'              => 'Site-wide',
							'requires_target'    => false,
							'target_label'       => '',
							'target_placeholder' => '',
							'description'        => '',
						),
					),
					array(
						array(
							'id'        => 'wh_site_1',
							'label'     => 'Site hook',
							'scope'     => 'site',
							'target'    => '',
							'origin'    => 'manual',
							'source'    => 'file',
							'immutable' => false,
							'editable'  => true,
							'retired'   => false,
						),
					)
				),
				LIBXML_NOERROR | LIBXML_NOWARNING
			);
			$no_target_xpath = new \DOMXPath( $no_target_doc );

			self::assertSame( 1.0, $no_target_xpath->evaluate( 'count(//select[@id="ran-booster-webhook-target"][not(@required)])' ) );
			self::assertSame( 1.0, $no_target_xpath->evaluate( 'count(//input[@id="ran-booster-webhook-secret"][not(@required)])' ) );

			// 3. Manual setup targets #ran-booster-manual-webhook-profile-error (never #ran-booster-webhook-profile-error) and omits role="alert" when initially hidden.
			$manual_setup = array(
				'provider_code'         => 'gh',
				'provider_label'        => 'GitHub',
				'repository'            => 'acme/plugin',
				'webhooks_url'          => 'https://github.com/acme/plugin/settings/hooks',
				'payload_url'           => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
				'event'                 => 'Push events',
				'profiles'              => array(),
				'selected_profile_id'   => '',
				'repository_profile'    => null,
				'can_save_secret'       => true,
				'save_disabled_reason'  => '',
				'storage_setup_on_save' => false,
				'interaction_values'    => '{}',
				'field_prefix'          => 'ran-booster-manual-webhook',
			);
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider/manual-setup.php';
			$manual_html = (string) ob_get_clean();
			$manual_doc  = new \DOMDocument();
			$manual_doc->loadHTML( '<?xml encoding="utf-8" ?>' . $manual_html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$manual_xpath = new \DOMXPath( $manual_doc );

			self::assertSame(
				'#ran-booster-manual-webhook-profile-error',
				$manual_xpath->evaluate( 'string(//form[@data-ran-booster-manual-secret-form]/@data-ran-booster-error-target)' )
			);
			self::assertSame(
				1.0,
				$manual_xpath->evaluate( 'count(//*[@id="ran-booster-manual-webhook-profile-error"][@hidden][@tabindex="-1"][not(@role)][not(@data-fallback-error-id)])' )
			);
		} finally {
			$_GET = array();
		}
	}

	public function test_provider_modals_enforce_wcag_section_landmarks_server_required_states_alerts_and_explicit_labels(): void {
		$render_modals = static function ( array $overrides = array() ): string {
			$has_credential_settings        = true;
			$has_webhook_settings           = true;
			$credentials_url                = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=bb&view=credentials';
			$secrets_url                    = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=bb&view=signing-secrets';
			$provider                       = array(
				'code'             => 'bb',
				'label'            => 'Bitbucket',
				'credential_kinds' => array(
					array(
						'code'               => 'api_token',
						'label'              => 'API token',
						'secret_label'       => 'API token',
						'secret_placeholder' => 'Token',
						'fields'             => array(
							array(
								'key'         => 'account_email',
								'label'       => 'Account email',
								'type'        => 'email',
								'required'    => true,
								'placeholder' => 'you@example.com',
								'description' => 'Bitbucket account email.',
							),
						),
					),
					array(
						'code'               => 'access_token',
						'label'              => 'Workspace access token',
						'secret_label'       => 'Access token',
						'secret_placeholder' => 'Token',
						'fields'             => array(
							array(
								'key'         => 'workspace',
								'label'       => 'Workspace slug',
								'type'        => 'text',
								'required'    => true,
								'placeholder' => 'my-workspace',
								'description' => 'Bitbucket workspace slug.',
							),
						),
					),
				),
				'webhook_scopes'   => array(
					array(
						'code'               => 'owner',
						'label'              => 'Owner',
						'requires_target'    => true,
						'target_label'       => 'Owner',
						'target_placeholder' => 'owner',
						'description'        => 'Choose a managed owner.',
					),
				),
			);
			$webhook_profiles               = $overrides['webhook_profiles'] ?? array();
			$managed_repositories           = array(
				'owners'       => array( 'acme' ),
				'repositories' => array( array( 'target' => 'acme/plugin' ) ),
			);
			$credential_form                = array_merge(
				array(
					'open'          => true,
					'id'            => '',
					'label'         => '',
					'kind'          => 'api_token',
					'configuration' => array(),
					'expires_on'    => '',
					'provider_max'  => '',
					'self_destruct' => false,
					'field_errors'  => array(),
				),
				$overrides['credential_form'] ?? array()
			);
			$credential_form_error          = $overrides['credential_form_error'] ?? '';
			$delete_replacement_credentials = array(
				array(
					'id'    => 'cred_2',
					'label' => 'Backup token',
				),
			);

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
			return (string) ob_get_clean();
		};

		try {
			$_GET = array( 'add_webhook_secret' => '1' );
			$doc  = new \DOMDocument();
			$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $render_modals(), LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new \DOMXPath( $doc );

			// 1. Connected-packages container uses <section>, not a generic <div> with aria-labelledby.
			self::assertSame(
				1.0,
				$xpath->evaluate( 'count(//section[@data-delete-credential-packages][@aria-labelledby="ran-booster-delete-credential-packages-title"])' )
			);
			self::assertSame(
				0.0,
				$xpath->evaluate( 'count(//div[@data-delete-credential-packages])' )
			);

			// 2. Active-kind config field emits required while inactive-kind config field does not; webhook secret shows (required) cue when adding.
			self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-access-config-account_email"][@required])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@id="ran-booster-access-config-workspace"][not(@required)])' ) );
			self::assertSame(
				'Webhook secret (required)',
				trim( (string) $xpath->evaluate( 'string(//label[@for="ran-booster-webhook-secret"])' ) )
			);

			// 3. Hidden error summaries omit role="alert".
			foreach ( array( 'ran-booster-access-profile-error', 'ran-booster-delete-access-profile-error', 'ran-booster-swap-access-profile-error', 'ran-booster-webhook-profile-error' ) as $error_id ) {
				self::assertSame(
					1.0,
					$xpath->evaluate( 'count(//*[@id="' . $error_id . '"][@hidden][not(@role)])' ),
					'Hidden modal error container #' . $error_id . ' must not carry role="alert".'
				);
			}

			// 4. Every <label> in views/provider/modals.php has an explicit for="..." matching an existing control id.
			$labels = $xpath->query( '//label' );
			self::assertInstanceOf( \DOMNodeList::class, $labels );
			self::assertGreaterThan( 0, $labels->length );
			foreach ( $labels as $label ) {
				self::assertInstanceOf( \DOMElement::class, $label );
				$for = $label->getAttribute( 'for' );
				self::assertNotSame( '', $for, 'Every modal <label> must have an explicit for attribute.' );
				self::assertSame(
					1.0,
					$xpath->evaluate( 'count(//*[@id="' . $for . '"])' ),
					'Label for="' . $for . '" must match an element with that id.'
				);
			}

			// 5. Visible server-rendered top-level credential error emits role="alert" without hidden.
			$err_doc = new \DOMDocument();
			$err_doc->loadHTML(
				'<?xml encoding="utf-8" ?>' . $render_modals(
					array(
						'credential_form_error' => 'Could not save credential.',
					)
				),
				LIBXML_NOERROR | LIBXML_NOWARNING
			);
			$err_xpath = new \DOMXPath( $err_doc );
			self::assertSame(
				1.0,
				$err_xpath->evaluate( 'count(//*[@id="ran-booster-access-profile-error"][@role="alert"][not(@hidden)])' )
			);

			// 6. Server-opened Edit webhook secret omits the "(required)" cue on the secret label.
			$_GET     = array( 'edit_webhook_secret' => 'wh_owner_1' );
			$edit_doc = new \DOMDocument();
			$edit_doc->loadHTML(
				'<?xml encoding="utf-8" ?>' . $render_modals(
					array(
						'webhook_profiles' => array(
							array(
								'id'        => 'wh_owner_1',
								'label'     => 'Owner hook',
								'scope'     => 'owner',
								'target'    => 'acme',
								'origin'    => 'manual',
								'source'    => 'file',
								'immutable' => false,
								'editable'  => true,
								'retired'   => false,
							),
						),
					)
				),
				LIBXML_NOERROR | LIBXML_NOWARNING
			);
			$edit_xpath = new \DOMXPath( $edit_doc );
			self::assertSame(
				'Webhook secret',
				trim( (string) $edit_xpath->evaluate( 'string(//label[@for="ran-booster-webhook-secret"])' ) )
			);
		} finally {
			$_GET = array();
		}
	}

	public function test_shared_active_webhook_secret_renderer_covers_editable_read_only_config_managed_and_empty_states(): void {
		$render = static function ( ?array $active_secret, ?bool $file_mods_disabled = null ): string {
			ob_start();
			\RAN\Admin\Component\RepositoryDetailRenderer::render_active_webhook_secret( $active_secret, $file_mods_disabled );
			return (string) ob_get_clean();
		};

		self::assertSame( '', $render( null ) );
		self::assertSame( '', $render( array( 'label' => '' ) ) );

		$editable = $render(
			array(
				'id'                 => 'wh_owner_1',
				'label'              => 'Shared org hook',
				'scope'              => 'owner',
				'scope_label'        => 'Owner',
				'target'             => 'acme',
				'can_edit'           => true,
				'file_mods_disabled' => false,
				'config_managed'     => false,
				'edit_url'           => 'https://example.test/edit',
			)
		);
		$doc      = new \DOMDocument();
		$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $editable, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $doc );
		self::assertSame( 'Shared org hook', trim( (string) $xpath->evaluate( 'string(//*[@data-ran-booster-repository-webhook-secret]//strong)' ) ) );
		self::assertSame( 'Owner · acme', trim( (string) $xpath->evaluate( 'string(//*[@data-ran-booster-repository-webhook-secret]//*[@class="description"])' ) ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//a[@href="https://example.test/edit"][@data-modal="webhook"][@data-id="wh_owner_1"][@data-webhook-in-use="1"])' ) );

		// Explicit file_mods_disabled override renders a disabled native button without an edit link.
		$read_only = $render(
			array(
				'id'                 => 'wh_owner_1',
				'label'              => 'Shared org hook',
				'scope'              => 'owner',
				'scope_label'        => 'Owner',
				'target'             => 'acme',
				'can_edit'           => true,
				'file_mods_disabled' => false,
				'config_managed'     => false,
				'edit_url'           => 'https://example.test/edit',
			),
			true
		);
		$ro_doc    = new \DOMDocument();
		$ro_doc->loadHTML( '<?xml encoding="utf-8" ?>' . $read_only, LIBXML_NOERROR | LIBXML_NOWARNING );
		$ro_xpath = new \DOMXPath( $ro_doc );
		self::assertSame( 1.0, $ro_xpath->evaluate( 'count(//button[@type="button"][@disabled][@aria-disabled="true"][normalize-space(.)="Edit secret"])' ) );
		self::assertSame( 0.0, $ro_xpath->evaluate( 'count(//a[@data-modal="webhook"])' ) );

		// Configuration-managed secret shows status text without an edit trigger, and omits empty detail metadata.
		$config_managed = $render(
			array(
				'id'             => 'constant_secret',
				'label'          => 'Env hook',
				'scope_label'    => '',
				'target'         => '',
				'can_edit'       => false,
				'config_managed' => true,
			)
		);
		$cm_doc         = new \DOMDocument();
		$cm_doc->loadHTML( '<?xml encoding="utf-8" ?>' . $config_managed, LIBXML_NOERROR | LIBXML_NOWARNING );
		$cm_xpath = new \DOMXPath( $cm_doc );
		self::assertSame( 'Env hook', trim( (string) $cm_xpath->evaluate( 'string(//*[@data-ran-booster-repository-webhook-secret]//strong)' ) ) );
		self::assertSame(
			0.0,
			$cm_xpath->evaluate( 'count(//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-repository-webhook-management__secret-meta ")]//span[@class="description"])' )
		);
		self::assertSame(
			1.0,
			$cm_xpath->evaluate( 'count(//*[@data-ran-booster-repository-webhook-secret]/span[@class="description"][normalize-space(.)="Managed by deployment configuration"])' )
		);
		self::assertSame( 0.0, $cm_xpath->evaluate( 'count(//*[@data-ran-booster-repository-webhook-secret]//a | //*[@data-ran-booster-repository-webhook-secret]//button)' ) );
	}

	/**
	 * Exercise the real ProviderProfileAdminController POST handler to populate
	 * native (non-HTMX) pending webhook-secret validation state without reflection.
	 *
	 * @param array<string, mixed> $request
	 */
	private function submit_webhook_profile_post( array $request ): void {
		$provider = new class() implements \RAN\RepositoryProvider\RepositoryProvider, \RAN\RepositoryProvider\WebhookNormalizer {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): \RAN\RepositoryProvider\ProviderMetadata {
				return new \RAN\RepositoryProvider\ProviderMetadata(
					\RAN\RepositoryProvider\ProviderCode::parse( 'gh' ),
					'GitHub',
					'https://github.com/',
					'Owner',
					new \RAN\RepositoryProvider\Admin\ProviderAdminMetadata(
						array(),
						array(
							new \RAN\RepositoryProvider\Admin\WebhookScopeMetadata( 'owner', 'Owner', true, 'Owner', 'owner', 'Choose a managed owner.' ),
							new \RAN\RepositoryProvider\Admin\WebhookScopeMetadata( 'repository', 'Repository', true, 'Repository', 'owner/repo', 'Choose a managed repository.' ),
						)
					)
				);
			}

			public function get_webhook_policy(): \RAN\RepositoryProvider\ProviderWebhookPolicy {
				return new \RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy( \RAN\RepositoryProvider\ProviderCode::parse( 'gh' ) );
			}

			public function normalize_webhook( \RAN\RepositoryProvider\WebhookRequest $request ): \RAN\RepositoryProvider\WebhookEnvelope {
				unset( $request );
				return \RAN\RepositoryProvider\WebhookEnvelope::ignored();
			}

			public function diagnose_webhook_readiness(): \RAN\RepositoryProvider\ProviderDiagnosticResult {
				return new \RAN\RepositoryProvider\ProviderDiagnosticResult(
					\RAN\RepositoryProvider\ProviderDiagnosticResult::WARNING,
					'test.webhook.unverified',
					'Unverified.',
					'Test.'
				);
			}
		};
		$plugins  = $this->createStub( \RAN\Storage\PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$themes = $this->createStub( \RAN\Storage\ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$controller                = new \RAN\Admin\ProviderProfileAdminController(
			$this->createStub( \RAN\Dashboard::class ),
			new \RAN\RepositoryProvider\ProviderRegistry( array( $provider ) ),
			new \RAN\Secrets\SecretsFile( '/unused/modal-validation-secrets.php', array() ),
			new \RAN\Admin\ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			new \RAN\WordPress\WordPressUpdaterLock(),
			new \RAN\Storage\CredentialUsageReader(),
			new \RAN\Settings\PublicRepositoryLookupProfileStore(),
			new \RAN\Admin\CredentialExpiryObservationStore(),
			null,
			new \RAN\Deployment\RepositoryBranchCheckEvidenceStore()
		);
		$previous_method           = $_SERVER['REQUEST_METHOD'] ?? null;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		try {
			$controller->manage_credential_profiles( $request );
		} finally {
			if ( null === $previous_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $previous_method;
			}
		}
	}

	public function test_provider_modals_render_url_credential_fields_and_host_determining_metadata(): void {
		$has_credential_settings = true;
		$has_webhook_settings    = false;
		$credentials_url         = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gl&view=credentials';
		$provider                = array(
			'code'             => 'gl',
			'label'            => 'GitLab',
			'credential_kinds' => array(
				array(
					'code'               => 'pat',
					'label'              => 'Personal access token',
					'secret_label'       => 'Access token',
					'secret_placeholder' => 'glpat-...',
					'fields'             => array(
						array(
							'key'              => 'instance_url',
							'label'            => 'Instance URL',
							'type'             => 'url',
							'required'         => true,
							'placeholder'      => 'https://gitlab.example.com',
							'description'      => 'Base URL for your GitLab instance.',
							'host_determining' => true,
						),
					),
				),
			),
			'webhook_scopes'   => array(),
		);
		$webhook_profiles        = array();
		$managed_repositories    = array(
			'owners'       => array(),
			'repositories' => array(),
		);
		$credential_form         = array(
			'open'                => true,
			'draft'               => true,
			'id'                  => 'cred_1',
			'label'               => 'Self-hosted GitLab',
			'kind'                => 'pat',
			'configuration'       => array( 'instance_url' => 'https://gitlab.two.example' ),
			'saved_kind'          => 'pat',
			'saved_configuration' => array( 'instance_url' => 'https://gitlab.one.example' ),
			'expires_on'          => '',
			'provider_max'        => '',
			'self_destruct'       => false,
			'field_errors'        => array(
				'secret' => 'Enter the credential secret again when changing a host setting.',
			),
		);
		$credential_form_error   = 'Enter the credential secret again when changing a host setting.';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
		$html = (string) ob_get_clean();

		$doc = new \DOMDocument();
		$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $doc );

		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[contains(@class,"ran-booster-credential-config-field")][@data-host-determining-kinds="pat"])' )
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//input[@id="ran-booster-access-config-instance_url"][@type="url"][@required][@value="https://gitlab.two.example"][@data-original-value="https://gitlab.one.example"][@aria-describedby="ran-booster-access-config-instance_url-help"])' )
		);
		self::assertSame(
			'Instance URL (required)',
			trim( (string) $xpath->evaluate( 'string(//label[@for="ran-booster-access-config-instance_url"])' ) )
		);
		self::assertSame(
			'Base URL for your GitLab instance.',
			trim( (string) $xpath->evaluate( 'string(//span[@id="ran-booster-access-config-instance_url-help"])' ) )
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//select[@id="ran-booster-access-kind"][@data-original-kind="pat"])' )
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//input[@id="ran-booster-access-secret"][@aria-invalid="true"][@autofocus][@aria-describedby="ran-booster-access-secret-error ran-booster-access-secret-help"])' )
		);
		self::assertStringContainsString(
			'Enter the credential secret again when changing a host setting.',
			trim( (string) $xpath->evaluate( 'string(//p[@id="ran-booster-access-secret-error"])' ) )
		);
	}

	public function test_provider_modals_render_active_kind_metadata_for_shared_field_keys(): void {
		$has_credential_settings = true;
		$has_webhook_settings    = false;
		$credentials_url         = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gl&view=credentials';
		$provider                = array(
			'code'             => 'gl',
			'label'            => 'GitLab',
			'credential_kinds' => array(
				array(
					'code'               => 'self-hosted',
					'label'              => 'Self-hosted token',
					'secret_label'       => 'Access token',
					'secret_placeholder' => 'glpat-...',
					'fields'             => array(
						array(
							'key'              => 'endpoint',
							'label'            => 'Instance URL',
							'type'             => 'url',
							'required'         => true,
							'placeholder'      => 'https://gitlab.example.com',
							'description'      => 'Base URL for your self-hosted GitLab.',
							'host_determining' => true,
						),
					),
				),
				array(
					'code'               => 'cloud',
					'label'              => 'Cloud token',
					'secret_label'       => 'Cloud token',
					'secret_placeholder' => 'glcloud-...',
					'fields'             => array(
						array(
							'key'              => 'endpoint',
							'label'            => 'Region label',
							'type'             => 'text',
							'required'         => false,
							'placeholder'      => 'eu-west',
							'description'      => 'Optional cloud region tag.',
							'host_determining' => false,
						),
					),
				),
			),
			'webhook_scopes'   => array(),
		);
		$webhook_profiles        = array();
		$managed_repositories    = array(
			'owners'       => array(),
			'repositories' => array(),
		);
		$credential_form         = array(
			'open'                => true,
			'draft'               => false,
			'id'                  => '',
			'label'               => '',
			'kind'                => 'self-hosted',
			'configuration'       => array(),
			'saved_kind'          => '',
			'saved_configuration' => array(),
			'expires_on'          => '',
			'provider_max'        => '',
			'self_destruct'       => false,
			'field_errors'        => array(),
		);
		$credential_form_error   = '';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
		$html = (string) ob_get_clean();

		$doc = new \DOMDocument();
		$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $doc );

		// Active kind is 'self-hosted', not the trailing 'cloud' kind.
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//input[@id="ran-booster-access-config-endpoint"][@type="url"][@required][@placeholder="https://gitlab.example.com"])' )
		);
		self::assertSame(
			'Instance URL (required)',
			trim( (string) $xpath->evaluate( 'string(//label[@for="ran-booster-access-config-endpoint"])' ) )
		);
		self::assertSame(
			'Base URL for your self-hosted GitLab.',
			trim( (string) $xpath->evaluate( 'string(//span[@id="ran-booster-access-config-endpoint-help"])' ) )
		);
		$raw_meta = (string) $xpath->evaluate( 'string(//div[contains(@class,"ran-booster-credential-config-field")]/@data-kind-meta)' );
		$decoded  = json_decode( $raw_meta, true );
		self::assertIsArray( $decoded );
		self::assertSame( 'url', $decoded['self-hosted']['type'] ?? null );
		self::assertTrue( $decoded['self-hosted']['required'] ?? false );
		self::assertSame( 'text', $decoded['cloud']['type'] ?? null );
		self::assertFalse( $decoded['cloud']['required'] ?? true );
		self::assertSame( 'Optional cloud region tag.', $decoded['cloud']['description'] ?? null );
	}

	public function test_provider_modals_round_trip_html_entities_in_data_kind_meta_under_wordpress_esc_attr(): void {
		$repo_root = dirname( __DIR__, 2 );
		$probe     = <<<'PHP'
<?php
declare(strict_types=1);

$repo_root = $argv[1];

if ( ! defined( 'WPINC' ) ) {
	define( 'WPINC', 'wp-includes' );
}

// Model real WordPress esc_attr() (_wp_specialchars with double_encode = false).
function esc_attr( mixed $value ): string {
	return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false );
}

require_once $repo_root . '/vendor/autoload.php';
require_once $repo_root . '/tests/Support/WordPressTestStubs.php';
require_once $repo_root . '/tests/Support/WPError.php';

$has_credential_settings = true;
$has_webhook_settings    = false;
$credentials_url         = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gl&view=credentials';
$provider                = array(
	'code'             => 'gl',
	'label'            => 'GitLab',
	'credential_kinds' => array(
		array(
			'code'               => 'self-hosted',
			'label'              => 'Self-hosted token',
			'secret_label'       => 'Access token',
			'secret_placeholder' => 'glpat-...',
			'fields'             => array(
				array(
					'key'              => 'endpoint',
					'label'            => 'Instance &quot;URL&quot;',
					'type'             => 'url',
					'required'         => true,
					'placeholder'      => 'https://gitlab.example.com',
					'description'      => 'Enter the &quot;self-hosted&quot; <base> URL & \'path\'.',
					'host_determining' => true,
				),
			),
		),
		array(
			'code'               => 'cloud',
			'label'              => 'Cloud token',
			'secret_label'       => 'Cloud token',
			'secret_placeholder' => 'glcloud-...',
			'fields'             => array(
				array(
					'key'              => 'endpoint',
					'label'            => 'Region &quot;tag&quot;',
					'type'             => 'text',
					'required'         => false,
					'placeholder'      => 'eu-west',
					'description'      => 'Use &quot;eu-west&quot; when prompted.',
					'host_determining' => false,
				),
			),
		),
	),
	'webhook_scopes'   => array(),
);
$webhook_profiles        = array();
$managed_repositories    = array(
	'owners'       => array(),
	'repositories' => array(),
);
$credential_form         = array(
	'open'                => true,
	'draft'               => false,
	'id'                  => '',
	'label'               => '',
	'kind'                => 'self-hosted',
	'configuration'       => array(),
	'saved_kind'          => '',
	'saved_configuration' => array(),
	'expires_on'          => '',
	'provider_max'        => '',
	'self_destruct'       => false,
	'field_errors'        => array(),
);
$credential_form_error   = '';

ob_start();
require $repo_root . '/views/provider/modals.php';
$html = (string) ob_get_clean();

echo json_encode(
	array(
		'esc_attr_preserves_entity' => esc_attr( '&quot;' ),
		'html'                      => $html,
	),
	JSON_THROW_ON_ERROR
);
PHP;

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Isolate WordPress-faithful esc_attr() (double_encode = false) from the shared test stub process.
		$process = proc_open(
			array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', substr( $probe, strlen( "<?php\n" ) ), '--', $repo_root ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$repo_root
		);
		self::assertIsResource( $process );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close child pipes before reading exit status.
		fclose( $pipes[2] );
		self::assertSame( 0, proc_close( $process ), (string) $stderr );

		$payload = json_decode( (string) $stdout, true, 16, JSON_THROW_ON_ERROR );
		self::assertIsArray( $payload );
		self::assertSame( '&quot;', $payload['esc_attr_preserves_entity'] ?? null );

		$html = (string) ( $payload['html'] ?? '' );
		self::assertStringContainsString( '\\u0026quot;', $html );

		$doc = new \DOMDocument();
		$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $doc );
		$nodes = $xpath->query( '//div[contains(@class,"ran-booster-credential-config-field")][@data-kind-meta]' );
		self::assertNotFalse( $nodes );
		self::assertSame( 1, $nodes->length );
		$field_node = $nodes->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $field_node );

		$raw_meta = $field_node->getAttribute( 'data-kind-meta' );
		$decoded  = json_decode( $raw_meta, true, 16, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		self::assertSame( 'Instance &quot;URL&quot; (required)', $decoded['self-hosted']['label'] ?? null );
		self::assertSame( 'Enter the &quot;self-hosted&quot; <base> URL & \'path\'.', $decoded['self-hosted']['description'] ?? null );
		self::assertSame( 'Region &quot;tag&quot;', $decoded['cloud']['label'] ?? null );
		self::assertSame( 'Use &quot;eu-west&quot; when prompted.', $decoded['cloud']['description'] ?? null );
	}

	public function test_webhook_secret_views_emit_secret_format_attribute_only_for_standard_webhooks(): void {
		$render_modal = static function ( string $scheme ): string {
			$credential_form         = array(
				'id'            => '',
				'label'         => '',
				'kind'          => '',
				'configuration' => array(),
				'field_errors'  => array(),
			);
			$credentials_url         = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gl&view=credentials';
			$secrets_url             = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gl&view=signing-secrets';
			$provider_return_url     = $secrets_url;
			$has_credential_settings = false;
			$has_webhook_settings    = true;
			$webhook_modal_only      = true;
			$webhook_profiles        = array();
			$managed_repositories    = array(
				'owners'       => array(),
				'repositories' => array(),
			);
			$provider                = array(
				'code'                        => 'gl',
				'label'                       => 'GitLab',
				'webhook_scopes'              => array(
					array(
						'code'                    => 'repository',
						'label'                   => 'Repository',
						'requires_target'         => true,
						'requires_managed_target' => true,
						'target_label'            => 'Repository',
						'target_placeholder'      => 'group/repo',
						'description'             => 'Scope to one repository.',
					),
				),
				'webhook_verification_scheme' => $scheme,
				'capabilities'                => array(
					'webhooks' => true,
				),
			);

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
			return (string) ob_get_clean();
		};

		$standard_modal = $render_modal( \RAN\RepositoryProvider\WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS );
		self::assertStringContainsString( 'data-webhook-secret-tools data-copy-value-tools data-ran-booster-secret-format="standard-webhooks"', $standard_modal );
		self::assertStringContainsString( 'data-webhook-secret-generate data-ran-booster-secret-format="standard-webhooks"', $standard_modal );
		self::assertStringContainsString( 'data-generated-message="A secure webhook secret was generated."', $standard_modal );

		$hub_modal = $render_modal( \RAN\RepositoryProvider\WebhookVerificationSchemePolicy::HUB_HMAC_SHA256 );
		self::assertStringNotContainsString( 'data-ran-booster-secret-format', $hub_modal );
		self::assertStringContainsString( 'data-generated-message="A secure 64-character webhook secret was generated."', $hub_modal );

		$render_manual = static function ( string $scheme ): string {
			$manual_setup = array(
				'provider_code'               => 'gl',
				'provider_label'              => 'GitLab',
				'repository'                  => 'group/repo',
				'webhooks_url'                => null,
				'payload_url'                 => 'https://example.test/wp-json/ran-booster/v1/webhooks/gl',
				'event'                       => 'Push events',
				'profiles'                    => array(),
				'selected_profile_id'         => '',
				'repository_profile'          => null,
				'can_save_secret'             => true,
				'save_disabled_reason'        => '',
				'storage_setup_on_save'       => false,
				'interaction_values'          => '{}',
				'field_prefix'                => 'ran-booster-manual-webhook',
				'webhook_verification_scheme' => $scheme,
			);

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider/manual-setup.php';
			return (string) ob_get_clean();
		};

		$standard_manual = $render_manual( \RAN\RepositoryProvider\WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS );
		self::assertStringContainsString( 'data-webhook-secret-tools data-copy-value-tools data-ran-booster-secret-format="standard-webhooks"', $standard_manual );
		self::assertStringContainsString( 'data-generated-message="A secure webhook secret was generated."', $standard_manual );

		$hub_manual = $render_manual( \RAN\RepositoryProvider\WebhookVerificationSchemePolicy::HUB_HMAC_SHA256 );
		self::assertStringNotContainsString( 'data-ran-booster-secret-format', $hub_manual );
		self::assertStringContainsString( 'data-generated-message="A secure 64-character webhook secret was generated."', $hub_manual );
	}
}
