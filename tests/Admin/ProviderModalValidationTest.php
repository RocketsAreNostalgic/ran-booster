<?php
/**
 * Rendered-view validation and authority tests for provider credential and webhook modals.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMElement;
use DOMNodeList;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\CredentialExpiryObservationStore;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Dashboard;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\WebhookScopeMetadata;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\RepositoryProvider\WebhookVerificationSchemePolicy;
use RAN\Secrets\SecretsFile;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\WordPress\WordPressUpdaterLock;

/** Contracts for provider credential/webhook modals, manual setup, and repository webhook authority. */
#[RunTestsInSeparateProcesses]
final class ProviderModalValidationTest extends TroubleshootingViewTestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__ ) . '/Support/WPError.php';
	}

	public function test_provider_modals_mark_always_required_labels_and_show_visible_credential_secret_hint(): void {
		$base = array(
			'has_credential_settings' => true,
			'has_webhook_settings'    => true,
			'secrets_url'             => null,
			'provider'                => $this->modal_provider(
				array(
					'code'             => 'bb',
					'label'            => 'Bitbucket',
					'credential_kinds' => array(
						$this->credential_kind(
							'api-token',
							'API token',
							'API token',
							'Paste token',
							array(
								$this->credential_field( 'account_email', 'Account email', 'email', true, 'name@example.com', 'Account email for this token.' ),
								$this->credential_field( 'optional_note', 'Workspace note', 'text', false ),
							)
						),
					),
					'webhook_scopes'   => array( $this->webhook_scope( 'repository' ) ),
				)
			),
			'credential_form'         => array( 'kind' => 'api-token' ),
		);

		$html = $this->render_modals( $base );
		self::assert_contains_all(
			$html,
			array(
				'<label for="ran-booster-access-label">Label (required) <input id="ran-booster-access-label"',
				'<label for="ran-booster-webhook-label">Label (required) <input id="ran-booster-webhook-label"',
				'<label for="ran-booster-access-config-account_email">Account email (required) <input id="ran-booster-access-config-account_email"',
				'<label for="ran-booster-access-config-optional_note">Workspace note <input id="ran-booster-access-config-optional_note"',
				'<span class="ran-booster-webhook-target-label">Target (required)</span>',
				'<span id="ran-booster-access-secret-help" class="description ran-booster-secret-help"',
				'>Required when adding.</span>',
			)
		);
		self::assertStringNotContainsString( 'class="screen-reader-text ran-booster-secret-help"', $html );
		self::assert_in_order( $html, array( 'id="ran-booster-access-secret-error"', 'id="ran-booster-access-secret-help"' ) );

		$utc_today  = gmdate( 'Y-m-d' );
		$assert_min = function ( string $markup, bool $checked ) use ( $utc_today ): void {
			$xpath = $this->xpath( $markup );
			self::assertSame( $utc_today, $this->xpath_string( $xpath, '//input[@id="ran-booster-access-expires-on"]/@data-self-destruct-min' ) );
			self::assertSame( $checked ? $utc_today : '', $this->xpath_string( $xpath, '//input[@id="ran-booster-access-expires-on"]/@min' ) );
			$this->assert_xpath_count( $xpath, $checked ? 1.0 : 0.0, '//input[@id="ran-booster-access-expires-on"][@required]' );
		};
		$assert_min( $html, false );
		$base['credential_form']['self_destruct'] = true;
		$assert_min( $this->render_modals( $base ), true );
	}

	public function test_manual_setup_renders_required_secret_label_and_populates_server_validity_indicator(): void {
		$html  = $this->render_manual_setup(
			array(
				'repository'          => 'owner/repo',
				'webhooks_url'        => 'https://github.com/owner/repo/settings/hooks',
				'payload_url'         => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
				'event'               => 'Just the push event',
				'profiles'            => array(
					array(
						'id'            => 'wh_repo_1',
						'label'         => 'Repo hook',
						'scope'         => 'repository',
						'scope_label'   => 'Repository',
						'is_repository' => true,
					),
				),
				'selected_profile_id' => 'wh_repo_1',
				'repository_profile'  => array(
					'id'     => 'wh_repo_1',
					'label'  => 'Repo hook',
					'target' => 'Owner/Repo',
				),
				'secret_error'        => 'Enter the webhook secret.',
			)
		);
		$xpath = $this->xpath( $html );

		self::assertStringContainsString( '<label for="ran-booster-manual-webhook-secret">Webhook secret (required)</label>', $html );
		$this->assert_xpath_count( $xpath, 0.0, '//*[@data-ran-booster-manual-secret-editor][@hidden]' );
		$this->assert_xpath_count( $xpath, 1.0, '//option[@value="__replace__"][@selected]' );
		$this->assert_xpath_count(
			$xpath,
			1.0,
			'//input[@id="ran-booster-manual-webhook-secret"][@aria-invalid="true"][@aria-describedby="ran-booster-manual-webhook-secret-error ran-booster-manual-webhook-secret-guidance"][@autofocus][not(@disabled)]'
		);
		$this->assert_xpath_count( $xpath, 0.0, '//p[@id="ran-booster-manual-webhook-secret-error"][@hidden]' );
		self::assertSame( 'Enter the webhook secret.', $this->xpath_text( $xpath, '//p[@id="ran-booster-manual-webhook-secret-error"]' ) );
		self::assert_in_order( $html, array( 'id="ran-booster-manual-webhook-secret-error"', 'id="ran-booster-manual-webhook-secret-guidance"' ) );
	}

	public function test_webhook_editor_supports_no_js_inline_add_and_edit_open_states(): void {
		$secrets_url = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets';
		$render      = fn ( bool $at_capacity = false ): string => $this->render_modals(
			array(
				'webhook_at_capacity'  => $at_capacity,
				'provider'             => $this->modal_provider(
					array( 'webhook_scopes' => array( $this->webhook_scope( 'owner' ), $this->webhook_scope( 'repository' ) ) )
				),
				'webhook_profiles'     => array(
					$this->webhook_profile(
						'wh_owner_1',
						array(
							'label'  => 'Org hook',
							'scope'  => 'owner',
							'target' => 'acme',
						)
					),
					$this->webhook_profile(
						'wh_constant',
						array(
							'label'     => 'Constant hook',
							'scope'     => 'owner',
							'target'    => 'locked-org',
							'source'    => 'constant',
							'immutable' => true,
						)
					),
					$this->webhook_profile(
						'wh_assisted_1',
						array(
							'label'  => 'Booster managed hook',
							'origin' => 'assisted',
						)
					),
				),
				'managed_repositories' => array(
					'owners'       => array( 'acme', 'other-org' ),
					'repositories' => array( array( 'target' => 'acme/plugin' ) ),
				),
			)
		);

		try {
			// Add mode opens inline with Target visible and Cancel as a link.
			$_GET        = array( 'add_webhook_secret' => '1' );
			$add_xpath   = $this->xpath( $render() );
			$form_action = $this->xpath_string( $add_xpath, '//form[@id="ran-booster-webhook-profile-form"]/@action' );

			$this->assert_xpath_count( $add_xpath, 0.0, '//*[@id="ran-booster-webhook-editor"][@hidden]' );
			self::assertSame( 'Add webhook secret', $this->xpath_text( $add_xpath, '//*[@id="ran-booster-webhook-modal-title"]' ) );
			self::assertSame( $secrets_url, $form_action );
			self::assertStringNotContainsString( '#', $form_action );

			$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets&add_webhook_secret=1#ran-booster-webhook-editor';
			self::assertSame(
				'/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets&add_webhook_secret=1',
				$this->xpath_string( $this->xpath( $render() ), '//form[@id="ran-booster-webhook-profile-form"]/@action' )
			);
			unset( $_SERVER['REQUEST_URI'] );

			$this->assert_xpath_count( $add_xpath, 0.0, '//*[contains(@class,"ran-booster-webhook-target-field")][@hidden]' );
			$this->assert_xpath_count( $add_xpath, 1.0, '//select[@id="ran-booster-webhook-target"]//option[@value="acme" and @disabled]' );
			$this->assert_xpath_count( $add_xpath, 1.0, '//select[@id="ran-booster-webhook-target"]//option[@value="other-org" and not(@disabled)]' );
			self::assertSame( $secrets_url, $this->xpath_string( $add_xpath, '//a[@data-webhook-cancel]/@href' ) );

			// Add mode stays closed when at capacity.
			$this->assert_xpath_count( $this->xpath( $render( true ) ), 1.0, '//*[@id="ran-booster-webhook-editor"][@hidden]' );

			// Edit mode opens inline with saved values, immutable scope/target lock, and Cancel link.
			$_GET       = array( 'edit_webhook_secret' => 'wh_owner_1' );
			$edit_xpath = $this->xpath( $render() );

			$this->assert_xpath_count( $edit_xpath, 0.0, '//*[@id="ran-booster-webhook-editor"][@hidden]' );
			self::assertSame( 'Edit webhook secret', $this->xpath_text( $edit_xpath, '//*[@id="ran-booster-webhook-modal-title"]' ) );
			self::assertSame( 'wh_owner_1', $this->xpath_string( $edit_xpath, '//form[@id="ran-booster-webhook-profile-form"]//input[@name="ran_booster[id]"]/@value' ) );
			self::assertSame( 'Org hook', $this->xpath_string( $edit_xpath, '//input[@id="ran-booster-webhook-label"]/@value' ) );
			$this->assert_xpath_count( $edit_xpath, 1.0, '//select[@id="ran-booster-webhook-scope"]/option[@value="owner" and @selected and not(@disabled)]' );
			$this->assert_xpath_count( $edit_xpath, 1.0, '//select[@id="ran-booster-webhook-scope"]/option[@value="repository" and @disabled]' );
			$this->assert_xpath_count( $edit_xpath, 1.0, '//select[@id="ran-booster-webhook-target"]//option[@value="acme" and @selected and not(@disabled)]' );
			$this->assert_xpath_count( $edit_xpath, 1.0, '//select[@id="ran-booster-webhook-target"]//option[@value="other-org" and @disabled]' );
			self::assertSame( $secrets_url, $this->xpath_string( $edit_xpath, '//a[@data-webhook-cancel]/@href' ) );

			// Immutable, assisted (Booster-created), and unknown IDs stay closed.
			foreach ( array( 'wh_constant', 'wh_assisted_1', 'wh_missing' ) as $blocked_id ) {
				$_GET = array( 'edit_webhook_secret' => $blocked_id );
				$this->assert_xpath_count( $this->xpath( $render() ), 1.0, '//*[@id="ran-booster-webhook-editor"][@hidden]', $blocked_id );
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
					'label'       => 'Org hook',
					'scope'       => 'owner',
					'target'      => 'acme',
					'secret'      => '',
					'form_source' => 'webhook_editor',
				)
			);

			$xpath = $this->xpath(
				$this->render_modals(
					array(
						'provider'             => $this->modal_provider( array( 'webhook_scopes' => array( $this->webhook_scope( 'owner' ) ) ) ),
						'managed_repositories' => array(
							'owners'       => array( 'acme' ),
							'repositories' => array(),
						),
					)
				)
			);

			$this->assert_xpath_count( $xpath, 0.0, '//*[@id="ran-booster-webhook-editor"][@hidden]' );
			self::assertSame( 'true', $this->xpath_string( $xpath, '//*[@id="ran-booster-webhook-editor"]/@data-webhook-draft' ) );
			self::assertSame( 'Org hook', $this->xpath_string( $xpath, '//input[@id="ran-booster-webhook-label"]/@value' ) );
			$this->assert_xpath_count(
				$xpath,
				1.0,
				'//input[@id="ran-booster-webhook-secret"][@aria-invalid="true"][@aria-describedby="ran-booster-webhook-secret-error ran-booster-webhook-secret-guidance"][@autofocus]'
			);
			$this->assert_xpath_count( $xpath, 0.0, '//p[@id="ran-booster-webhook-secret-error"][@hidden]' );
			self::assertSame( 'Enter the webhook secret.', $this->xpath_text( $xpath, '//p[@id="ran-booster-webhook-secret-error"]' ) );
			$this->assert_xpath_count( $xpath, 1.0, '//*[@id="ran-booster-webhook-profile-error"][@hidden]' );
		} finally {
			ProviderProfileAdminController::take_webhook_failure( 'gh' );
		}
	}

	public function test_provider_repository_detail_plumbs_pending_webhook_secret_error_into_manual_setup(): void {
		$this->submit_webhook_profile_post(
			array(
				'label'       => 'owner/repo',
				'scope'       => 'repository',
				'target'      => 'Owner/Repo',
				'secret'      => 'too-short',
				'form_source' => 'manual_setup',
			)
		);

		try {
			$xpath = $this->xpath(
				$this->render_provider_view(
					array(),
					array(
						'requested_repository_id' => 'repo-1',
						'selected_repository_row' => array(
							'repository'          => 'owner/repo',
							'repository_id'       => 'repo-1',
							'has_branch_consumer' => true,
							'package_summaries'   => array(),
							'details'             => array(),
							'actions'             => array(),
						),
					)
				)
			);

			$this->assert_xpath_count(
				$xpath,
				1.0,
				'//input[@id="ran-booster-manual-webhook-secret"][@aria-invalid="true"][@aria-describedby="ran-booster-manual-webhook-secret-error ran-booster-manual-webhook-secret-guidance"][@autofocus]'
			);
			$this->assert_xpath_count( $xpath, 0.0, '//p[@id="ran-booster-manual-webhook-secret-error"][@hidden]' );
			self::assertSame(
				'Enter a webhook secret containing 32 to 512 bytes without control characters.',
				$this->xpath_text( $xpath, '//p[@id="ran-booster-manual-webhook-secret-error"]' )
			);
		} finally {
			ProviderProfileAdminController::take_webhook_failure( 'gh' );
		}
	}

	public function test_signing_secrets_table_hides_edit_for_assisted_secrets_while_keeping_delete_and_manual_edit(): void {
		$webhook_profiles = array(
			$this->webhook_profile(
				'wh_manual_1',
				array(
					'label'      => 'Manual repo hook',
					'target'     => 'acme/manual',
					'origin'     => 'manual',
					'configured' => true,
					'editable'   => true,
					'retired'    => false,
				)
			),
			$this->webhook_profile(
				'wh_assisted_1',
				array(
					'label'      => 'Booster managed hook',
					'target'     => 'acme/assisted',
					'origin'     => 'assisted',
					'configured' => true,
					'editable'   => true,
					'retired'    => false,
				)
			),
		);

		try {
			$_GET  = array( 'edit_webhook_secret' => 'wh_assisted_1' );
			$xpath = $this->xpath(
				$this->render_provider_view(
					array(
						'provider_view'    => 'signing-secrets',
						'webhook_profiles' => $webhook_profiles,
					)
				)
			);

			$this->assert_xpath_count( $xpath, 1.0, '//a[@data-modal="webhook" and @data-id="wh_manual_1" and normalize-space(.)="Edit"]' );
			$this->assert_xpath_count( $xpath, 0.0, '//a[@data-modal="webhook" and @data-id="wh_assisted_1"]' );
			$this->assert_xpath_count( $xpath, 1.0, '//form[.//input[@name="ran_booster[id]" and @value="wh_manual_1"]]//button[normalize-space(.)="Delete"]' );
			$this->assert_xpath_count( $xpath, 1.0, '//form[.//input[@name="ran_booster[id]" and @value="wh_assisted_1"]]//button[normalize-space(.)="Delete"]' );
			$this->assert_xpath_count( $xpath, 1.0, '//*[@id="ran-booster-webhook-editor"][@hidden]' );
		} finally {
			$_GET = array();
		}
	}

	/** @return array<string, array{bool, array<string, string>, ?list<string>, list<string>}> */
	public static function webhook_in_use_warning_cases(): array {
		return array(
			'managed_in_use' => array( true, array( 'edit_webhook_secret' => 'wh_in_use' ), array( 'Set up', 'by hand', 'Leave the secret field blank to keep the saved value.' ), array() ),
			'manual_in_use'  => array( false, array( 'edit_webhook_secret' => 'wh_in_use' ), array( 'GitHub' ), array( 'Set up' ) ),
			'unused_edit'    => array( true, array( 'edit_webhook_secret' => 'wh_unused' ), null, array() ),
			'add_mode'       => array( true, array( 'add_webhook_secret' => '1' ), null, array() ),
		);
	}

	/**
	 * @param array<string, string> $query
	 * @param ?list<string>         $expected_substrings Null when the warning must remain hidden.
	 * @param list<string>          $forbidden_substrings
	 */
	#[DataProvider( 'webhook_in_use_warning_cases' )]
	public function test_webhook_editor_shows_pre_save_warning_only_when_editing_an_in_use_secret(
		bool $managed,
		array $query,
		?array $expected_substrings,
		array $forbidden_substrings
	): void {
		try {
			$_GET  = $query;
			$xpath = $this->xpath(
				$this->render_modals(
					array(
						'provider'             => $this->modal_provider(
							array(
								'capabilities'   => array(
									'webhooks'          => true,
									'webhook_lifecycle' => $managed,
								),
								'webhook_scopes' => array( $this->webhook_scope( 'owner', array( 'description' => '' ) ) ),
							)
						),
						'webhook_profiles'     => array(
							$this->webhook_profile(
								'wh_in_use',
								array(
									'label'             => 'Used org hook',
									'scope'             => 'owner',
									'target'            => 'acme',
									'origin'            => 'manual',
									'configured'        => true,
									'push_repositories' => array(
										array(
											'repository' => 'acme/plugin',
											'url'        => 'https://example.test/repo',
										),
									),
								)
							),
							$this->webhook_profile(
								'wh_unused',
								array(
									'label'             => 'Unused org hook',
									'scope'             => 'owner',
									'target'            => 'idle',
									'origin'            => 'manual',
									'configured'        => true,
									'push_repositories' => array(),
								)
							),
						),
						'managed_repositories' => array(
							'owners'       => array( 'acme', 'idle' ),
							'repositories' => array(),
						),
					)
				)
			);

			$this->assert_xpath_count( $xpath, null !== $expected_substrings ? 0.0 : 1.0, '//*[@data-ran-booster-webhook-in-use-warning][@hidden]' );
			if ( null !== $expected_substrings ) {
				$warning = $this->xpath_text( $xpath, '//*[@data-ran-booster-webhook-in-use-warning]' );
				self::assert_contains_all( $warning, $expected_substrings );
				self::assert_omits_all( $warning, $forbidden_substrings );
			}
		} finally {
			$_GET = array();
		}
	}

	public function test_repository_detail_mounts_webhook_editor_only_for_editable_manual_secret_without_duplicate_error_ids(): void {
		$xpath = $this->xpath(
			$this->render_provider_view(
				array(
					'provider'         => $this->modal_provider(
						array(
							'credential_kinds' => array( $this->credential_kind( 'token', 'Token', 'Token', '' ) ),
							'capabilities'     => array(
								'credentials'       => true,
								'webhooks'          => true,
								'webhook_lifecycle' => true,
							),
						)
					),
					'webhook_profiles' => array(
						$this->webhook_profile(
							'wh_manual_repo',
							array(
								'label'        => 'Manual repo hook',
								'authority_id' => '101',
								'origin'       => 'manual',
								'configured'   => true,
								'editable'     => true,
								'retired'      => false,
							)
						),
					),
				),
				array(
					'requested_repository_id'             => '101',
					'selected_repository_row'             => $this->repository_detail_row(),
					'has_credential_settings'             => true,
					'webhook_assistance_provider_capable' => true,
				)
			)
		);

		$this->assert_xpath_count( $xpath, 1.0, '//*[@id="ran-booster-webhook-editor"][@hidden]' );
		$this->assert_xpath_count( $xpath, 0.0, '//*[@id="ran-booster-credential-editor"]' );
		$this->assert_xpath_count( $xpath, 1.0, '//*[@id="ran-booster-webhook-profile-error"]' );
		$this->assert_xpath_count( $xpath, 1.0, '//*[@id="ran-booster-manual-webhook-profile-error"]' );
	}

	public function test_repository_detail_unifies_secret_supports_manual_only_edit_preserves_editor_draft_and_enforces_authority(): void {
		$return_url  = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101';
		$render_repo = fn ( bool $managed_lifecycle = false ): string => $this->render_provider_view(
			array(
				'provider'                     => $this->modal_provider(
					array(
						'webhook_scopes' => array(
							$this->webhook_scope( 'owner', array( 'description' => '' ) ),
							$this->webhook_scope( 'repository', array( 'description' => '' ) ),
						),
						'capabilities'   => array(
							'credentials'       => false,
							'webhooks'          => true,
							'webhook_lifecycle' => $managed_lifecycle,
						),
					)
				),
				'webhook_profiles'             => array(
					$this->webhook_profile(
						'wh_repo_1',
						array(
							'label'        => 'Repo hook',
							'authority_id' => '101',
							'origin'       => 'manual',
							'configured'   => true,
							'editable'     => true,
							'retired'      => false,
						)
					),
					$this->webhook_profile(
						'wh_owner_1',
						array(
							'label'      => 'Shared org hook',
							'scope'      => 'owner',
							'target'     => 'acme',
							'origin'     => 'manual',
							'configured' => true,
							'editable'   => true,
							'retired'    => false,
						)
					),
				),
				'webhook_assistance_readiness' => array(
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
				),
			),
			array(
				'requested_repository_id'             => '101',
				'selected_repository_row'             => $this->repository_detail_row(),
				'webhook_assistance_provider_capable' => true,
				'webhook_owner_scope'                 => true,
				'provider_return_url'                 => $return_url,
				'secrets_url'                         => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets',
			)
		);

		$previous_caps = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		try {
			// 1. Manual-only provider names the last-verified owner secret consistently in both card and sidebar.
			$xpath = $this->xpath( $render_repo( false ) );
			self::assertSame( 'Shared org hook', $this->xpath_text( $xpath, '//*[@data-ran-booster-repository-webhook-secret]//strong' ) );
			self::assertStringContainsString( 'Owner · acme', $this->xpath_string( $xpath, '//*[@data-ran-booster-repository-webhook-secret]' ) );
			self::assertStringContainsString( 'Shared org hook (Owner)', $this->xpath_string( $xpath, '//*[@data-ran-booster-repository-summary]' ) );
			self::assertSame(
				$return_url . '&edit_webhook_secret=wh_owner_1#ran-booster-webhook-editor',
				$this->xpath_string( $xpath, '//*[@data-ran-booster-repository-webhook-secret]//a[@data-modal="webhook"]/@href' )
			);

			// 2. Failed repository-route edit POST preserves the draft for #ran-booster-webhook-editor instead of Manual setup.
			$_GET = array( 'edit_webhook_secret' => 'wh_owner_1' );
			$this->submit_webhook_profile_post(
				array(
					'id'          => 'wh_owner_1',
					'label'       => '',
					'scope'       => 'owner',
					'target'      => 'acme',
					'secret'      => '',
					'form_source' => 'webhook_editor',
				)
			);
			$failed_xpath = $this->xpath( $render_repo( false ) );
			$this->assert_xpath_count( $failed_xpath, 0.0, '//*[@id="ran-booster-webhook-editor"][@hidden]' );
			$this->assert_xpath_count( $failed_xpath, 0.0, '//*[@id="ran-booster-webhook-label-error"][@hidden]' );
			self::assertSame( 'Enter a label for this credential.', $this->xpath_text( $failed_xpath, '//*[@id="ran-booster-webhook-label-error"]' ) );
			$this->assert_xpath_count( $failed_xpath, 0.0, '//*[@data-ran-booster-webhook-in-use-warning][@hidden]' );
			$this->assert_xpath_count( $failed_xpath, 1.0, '//*[@id="ran-booster-manual-webhook-secret-error"][@hidden]' );
			self::assertSame( $return_url, $this->xpath_string( $failed_xpath, '//a[@data-webhook-cancel]/@href' ) );

			// 3. A manual_setup non-secret error stays in Manual setup and suppresses a stale edit_webhook_secret query param.
			$_GET = array( 'edit_webhook_secret' => 'wh_owner_1' );
			$this->submit_webhook_profile_post(
				array(
					'id'          => 'wh_repo_1',
					'label'       => 'Repo hook',
					'scope'       => 'repository',
					'target'      => 'acme/renamed-old-plugin',
					'secret'      => str_repeat( 's', 32 ),
					'form_source' => 'manual_setup',
				)
			);
			$manual_target_xpath = $this->xpath( $render_repo( false ) );
			$this->assert_xpath_count( $manual_target_xpath, 1.0, '//*[@id="ran-booster-webhook-editor"][@hidden][@data-webhook-draft="false"]' );
			$this->assert_xpath_count( $manual_target_xpath, 1.0, '//*[@id="ran-booster-manual-webhook-profile-error"][@role="alert"][not(@hidden)]' );
			self::assertSame(
				'Choose a managed repository with exactly one stable Git provider identity before creating a repository-scoped webhook secret.',
				$this->xpath_text( $manual_target_xpath, '//*[@id="ran-booster-manual-webhook-profile-error"]' )
			);

			// 3b. Non-editable Manual setup fallback still renders the alert with id="ran-booster-manual-webhook-profile-error".
			$fallback_xpath = $this->xpath(
				$this->render_manual_setup(
					array(
						'can_save_secret'      => false,
						'save_disabled_reason' => 'File changes are disabled.',
						'form_error'           => 'Choose a managed repository for this webhook secret.',
					)
				)
			);
			$this->assert_xpath_count( $fallback_xpath, 1.0, '//*[@id="ran-booster-manual-webhook-profile-error"][@role="alert"][not(@hidden)]' );
			self::assertSame( 'Choose a managed repository for this webhook secret.', $this->xpath_text( $fallback_xpath, '//*[@id="ran-booster-manual-webhook-profile-error"]' ) );

			// 4. Without activate_plugins (CredentialAuthority::held() === false), secret metadata, edit/save controls, and editor mount are omitted.
			$_GET                                     = array();
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => false,
			);
			$unauth_html                              = $render_repo( false );
			$unauth_xpath                             = $this->xpath( $unauth_html );
			$this->assert_xpath_count( $unauth_xpath, 0.0, '//*[@data-ran-booster-repository-webhook-secret]' );
			self::assert_omits_all( $unauth_html, array( 'Shared org hook', 'Save webhook secret' ) );
			$this->assert_xpath_count( $unauth_xpath, 0.0, '//*[@id="ran-booster-webhook-editor"]' );
		} finally {
			$_GET = array();
			ProviderProfileAdminController::take_webhook_failure( 'gh' );
			if ( null === $previous_caps ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_caps;
			}
		}
	}

	public function test_webhook_modals_and_manual_setup_use_distinct_error_targets_omit_hidden_alert_role_and_emit_conditional_required(): void {
		try {
			$_GET         = array( 'add_webhook_secret' => '1' );
			$target_xpath = $this->xpath(
				$this->render_modals(
					array( 'provider' => $this->modal_provider( array( 'webhook_scopes' => array( $this->webhook_scope( 'owner' ) ) ) ) )
				)
			);
			$this->assert_xpath_count( $target_xpath, 1.0, '//select[@id="ran-booster-webhook-target"][@required]' );
			$this->assert_xpath_count( $target_xpath, 1.0, '//input[@id="ran-booster-webhook-secret"][@required]' );
			$this->assert_xpath_count( $target_xpath, 1.0, '//*[@id="ran-booster-webhook-profile-error"][@hidden][@tabindex="-1"][not(@role)][not(@data-fallback-error-id)]' );

			$_GET            = array( 'edit_webhook_secret' => 'wh_site_1' );
			$no_target_xpath = $this->xpath(
				$this->render_modals(
					array(
						'provider'         => $this->modal_provider( array( 'webhook_scopes' => array( $this->webhook_scope( 'site' ) ) ) ),
						'webhook_profiles' => array(
							$this->webhook_profile(
								'wh_site_1',
								array(
									'label'    => 'Site hook',
									'scope'    => 'site',
									'target'   => '',
									'origin'   => 'manual',
									'editable' => true,
									'retired'  => false,
								)
							),
						),
					)
				)
			);
			$this->assert_xpath_count( $no_target_xpath, 1.0, '//select[@id="ran-booster-webhook-target"][not(@required)]' );
			$this->assert_xpath_count( $no_target_xpath, 1.0, '//input[@id="ran-booster-webhook-secret"][not(@required)]' );

			$manual_xpath = $this->xpath( $this->render_manual_setup() );
			self::assertSame( '#ran-booster-manual-webhook-profile-error', $this->xpath_string( $manual_xpath, '//form[@data-ran-booster-manual-secret-form]/@data-ran-booster-error-target' ) );
			$this->assert_xpath_count( $manual_xpath, 1.0, '//*[@id="ran-booster-manual-webhook-profile-error"][@hidden][@tabindex="-1"][not(@role)][not(@data-fallback-error-id)]' );
		} finally {
			$_GET = array();
		}
	}

	public function test_provider_modals_enforce_wcag_section_landmarks_server_required_states_alerts_and_explicit_labels(): void {
		$bb_base = array(
			'has_credential_settings'        => true,
			'has_webhook_settings'           => true,
			'provider'                       => $this->modal_provider(
				array(
					'code'             => 'bb',
					'label'            => 'Bitbucket',
					'credential_kinds' => array(
						$this->credential_kind( 'api_token', 'API token', 'API token', 'Token', array( $this->credential_field( 'account_email', 'Account email', 'email', true, 'you@example.com', 'Bitbucket account email.' ) ) ),
						$this->credential_kind( 'access_token', 'Workspace access token', 'Access token', 'Token', array( $this->credential_field( 'workspace', 'Workspace slug', 'text', true, 'my-workspace', 'Bitbucket workspace slug.' ) ) ),
					),
					'webhook_scopes'   => array( $this->webhook_scope( 'owner' ) ),
				)
			),
			'credential_form'                => array(
				'open' => true,
				'kind' => 'api_token',
			),
			'delete_replacement_credentials' => array(
				array(
					'id'    => 'cred_2',
					'label' => 'Backup token',
				),
			),
		);

		try {
			$_GET  = array( 'add_webhook_secret' => '1' );
			$xpath = $this->xpath( $this->render_modals( $bb_base ) );

			$this->assert_xpath_count( $xpath, 1.0, '//section[@data-delete-credential-packages][@aria-labelledby="ran-booster-delete-credential-packages-title"]' );
			$this->assert_xpath_count( $xpath, 0.0, '//div[@data-delete-credential-packages]' );
			$this->assert_xpath_count( $xpath, 1.0, '//input[@id="ran-booster-access-config-account_email"][@required]' );
			$this->assert_xpath_count( $xpath, 1.0, '//input[@id="ran-booster-access-config-workspace"][not(@required)]' );
			self::assertSame( 'Webhook secret (required)', $this->xpath_text( $xpath, '//label[@for="ran-booster-webhook-secret"]' ) );

			foreach ( array( 'ran-booster-access-profile-error', 'ran-booster-delete-access-profile-error', 'ran-booster-swap-access-profile-error', 'ran-booster-webhook-profile-error' ) as $error_id ) {
				$this->assert_xpath_count( $xpath, 1.0, '//*[@id="' . $error_id . '"][@hidden][not(@role)]', 'Hidden modal error container #' . $error_id . ' must not carry role="alert".' );
			}

			$labels = $xpath->query( '//label' );
			self::assertInstanceOf( DOMNodeList::class, $labels );
			self::assertGreaterThan( 0, $labels->length );
			foreach ( $labels as $label ) {
				self::assertInstanceOf( DOMElement::class, $label );
				$for = $label->getAttribute( 'for' );
				self::assertNotSame( '', $for, 'Every modal <label> must have an explicit for attribute.' );
				$this->assert_xpath_count( $xpath, 1.0, '//*[@id="' . $for . '"]', 'Label for="' . $for . '" must match an element with that id.' );
			}

			$err_xpath = $this->xpath( $this->render_modals( $bb_base + array( 'credential_form_error' => 'Could not save credential.' ) ) );
			$this->assert_xpath_count( $err_xpath, 1.0, '//*[@id="ran-booster-access-profile-error"][@role="alert"][not(@hidden)]' );

			$_GET      = array( 'edit_webhook_secret' => 'wh_owner_1' );
			$edit_html = $this->render_modals(
				$bb_base + array(
					'webhook_profiles' => array(
						$this->webhook_profile(
							'wh_owner_1',
							array(
								'label'    => 'Owner hook',
								'scope'    => 'owner',
								'target'   => 'acme',
								'origin'   => 'manual',
								'editable' => true,
								'retired'  => false,
							)
						),
					),
				)
			);
			self::assertSame( 'Webhook secret', $this->xpath_text( $this->xpath( $edit_html ), '//label[@for="ran-booster-webhook-secret"]' ) );
		} finally {
			$_GET = array();
		}
	}

	public function test_shared_active_webhook_secret_renderer_covers_editable_read_only_config_managed_and_empty_states(): void {
		$render = static function ( ?array $active_secret, ?bool $file_mods_disabled = null ): string {
			ob_start();
			RepositoryDetailRenderer::render_active_webhook_secret( $active_secret, $file_mods_disabled );
			return (string) ob_get_clean();
		};

		self::assertSame( '', $render( null ) );
		self::assertSame( '', $render( array( 'label' => '' ) ) );

		$editable_secret = array(
			'id'                 => 'wh_owner_1',
			'label'              => 'Shared org hook',
			'scope'              => 'owner',
			'scope_label'        => 'Owner',
			'target'             => 'acme',
			'can_edit'           => true,
			'file_mods_disabled' => false,
			'config_managed'     => false,
			'edit_url'           => 'https://example.test/edit',
		);

		$xpath = $this->xpath( $render( $editable_secret ) );
		self::assertSame( 'Shared org hook', $this->xpath_text( $xpath, '//*[@data-ran-booster-repository-webhook-secret]//strong' ) );
		self::assertSame( 'Owner · acme', $this->xpath_text( $xpath, '//*[@data-ran-booster-repository-webhook-secret]//*[@class="description"]' ) );
		$this->assert_xpath_count( $xpath, 1.0, '//a[@href="https://example.test/edit"][@data-modal="webhook"][@data-id="wh_owner_1"][@data-webhook-in-use="1"]' );

		$ro_xpath = $this->xpath( $render( $editable_secret, true ) );
		$this->assert_xpath_count( $ro_xpath, 1.0, '//button[@type="button"][@disabled][@aria-disabled="true"][normalize-space(.)="Edit secret"]' );
		$this->assert_xpath_count( $ro_xpath, 0.0, '//a[@data-modal="webhook"]' );

		$cm_xpath = $this->xpath(
			$render(
				array(
					'id'             => 'constant_secret',
					'label'          => 'Env hook',
					'scope_label'    => '',
					'target'         => '',
					'can_edit'       => false,
					'config_managed' => true,
				)
			)
		);
		self::assertSame( 'Env hook', $this->xpath_text( $cm_xpath, '//*[@data-ran-booster-repository-webhook-secret]//strong' ) );
		$this->assert_xpath_count( $cm_xpath, 0.0, '//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-repository-webhook-management__secret-meta ")]//span[@class="description"]' );
		$this->assert_xpath_count( $cm_xpath, 1.0, '//*[@data-ran-booster-repository-webhook-secret]/span[@class="description"][normalize-space(.)="Managed by deployment configuration"]' );
		$this->assert_xpath_count( $cm_xpath, 0.0, '//*[@data-ran-booster-repository-webhook-secret]//a | //*[@data-ran-booster-repository-webhook-secret]//button' );
	}

	public function test_provider_modals_render_url_credential_fields_and_host_determining_metadata(): void {
		$xpath = $this->xpath(
			$this->render_modals(
				array(
					'has_credential_settings' => true,
					'has_webhook_settings'    => false,
					'provider'                => $this->modal_provider(
						array(
							'code'             => 'gl',
							'label'            => 'GitLab',
							'credential_kinds' => array(
								$this->credential_kind( 'pat', 'Personal access token', 'Access token', 'glpat-...', array( $this->credential_field( 'instance_url', 'Instance URL', 'url', true, 'https://gitlab.example.com', 'Base URL for your GitLab instance.', true ) ) ),
							),
							'webhook_scopes'   => array(),
						)
					),
					'credential_form'         => array(
						'open'                => true,
						'draft'               => true,
						'id'                  => 'cred_1',
						'label'               => 'Self-hosted GitLab',
						'kind'                => 'pat',
						'configuration'       => array( 'instance_url' => 'https://gitlab.two.example' ),
						'saved_kind'          => 'pat',
						'saved_configuration' => array( 'instance_url' => 'https://gitlab.one.example' ),
						'field_errors'        => array( 'secret' => 'Enter the credential secret again when changing a host setting.' ),
					),
					'credential_form_error'   => 'Enter the credential secret again when changing a host setting.',
				)
			)
		);

		$this->assert_xpath_count( $xpath, 1.0, '//div[contains(@class,"ran-booster-credential-config-field")][@data-host-determining-kinds="pat"]' );
		$this->assert_xpath_count( $xpath, 1.0, '//input[@id="ran-booster-access-config-instance_url"][@type="url"][@required][@value="https://gitlab.two.example"][@data-original-value="https://gitlab.one.example"][@aria-describedby="ran-booster-access-config-instance_url-help"]' );
		self::assertSame( 'Instance URL (required)', $this->xpath_text( $xpath, '//label[@for="ran-booster-access-config-instance_url"]' ) );
		self::assertSame( 'Base URL for your GitLab instance.', $this->xpath_text( $xpath, '//span[@id="ran-booster-access-config-instance_url-help"]' ) );
		$this->assert_xpath_count( $xpath, 1.0, '//select[@id="ran-booster-access-kind"][@data-original-kind="pat"]' );
		$this->assert_xpath_count( $xpath, 1.0, '//input[@id="ran-booster-access-secret"][@aria-invalid="true"][@autofocus][@aria-describedby="ran-booster-access-secret-error ran-booster-access-secret-help"]' );
		self::assertStringContainsString( 'Enter the credential secret again when changing a host setting.', $this->xpath_text( $xpath, '//p[@id="ran-booster-access-secret-error"]' ) );
	}

	public function test_provider_modals_render_active_kind_metadata_for_shared_field_keys(): void {
		$xpath = $this->xpath(
			$this->render_modals(
				array(
					'has_credential_settings' => true,
					'has_webhook_settings'    => false,
					'provider'                => $this->gitlab_shared_endpoint_provider( false ),
					'credential_form'         => array(
						'open' => true,
						'kind' => 'self-hosted',
					),
				)
			)
		);

		$this->assert_xpath_count( $xpath, 1.0, '//input[@id="ran-booster-access-config-endpoint"][@type="url"][@required][@placeholder="https://gitlab.example.com"]' );
		self::assertSame( 'Instance URL (required)', $this->xpath_text( $xpath, '//label[@for="ran-booster-access-config-endpoint"]' ) );
		self::assertSame( 'Base URL for your self-hosted GitLab.', $this->xpath_text( $xpath, '//span[@id="ran-booster-access-config-endpoint-help"]' ) );

		$decoded = json_decode( $this->xpath_string( $xpath, '//div[contains(@class,"ran-booster-credential-config-field")]/@data-kind-meta' ), true );
		self::assertIsArray( $decoded );
		self::assertSame( 'url', $decoded['self-hosted']['type'] ?? null );
		self::assertTrue( $decoded['self-hosted']['required'] ?? false );
		self::assertSame( 'text', $decoded['cloud']['type'] ?? null );
		self::assertFalse( $decoded['cloud']['required'] ?? true );
		self::assertSame( 'Optional cloud region tag.', $decoded['cloud']['description'] ?? null );
	}

	public function test_provider_modals_round_trip_html_entities_in_data_kind_meta_under_wordpress_esc_attr(): void {
		$repo_root  = dirname( __DIR__, 2 );
		$input_json = (string) wp_json_encode(
			array(
				'provider'        => $this->gitlab_shared_endpoint_provider( true ),
				'credential_form' => $this->credential_form(
					array(
						'open' => true,
						'kind' => 'self-hosted',
					)
				),
			)
		);
		$probe      = <<<'PHP'
declare(strict_types=1);
$repo_root = $argv[1];
$input     = json_decode( $argv[2], true, 16, JSON_THROW_ON_ERROR );
defined( 'WPINC' ) || define( 'WPINC', 'wp-includes' );
function esc_attr( mixed $value ): string {
	return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false );
}
require_once $repo_root . '/vendor/autoload.php';
require_once $repo_root . '/tests/Support/WordPressTestStubs.php';
require_once $repo_root . '/tests/Support/WPError.php';
$has_credential_settings = true;
$has_webhook_settings    = false;
$credentials_url         = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gl&view=credentials';
$provider                = $input['provider'];
$webhook_profiles        = array();
$managed_repositories    = array( 'owners' => array(), 'repositories' => array() );
$credential_form         = $input['credential_form'];
$credential_form_error   = '';
ob_start();
require $repo_root . '/views/provider/modals.php';
echo json_encode( array( 'esc_attr_preserves_entity' => esc_attr( '&quot;' ), 'html' => (string) ob_get_clean() ), JSON_THROW_ON_ERROR );
PHP;

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Isolate WordPress-faithful esc_attr() (double_encode = false) from the shared test stub process.
		$process = proc_open(
			array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', $probe, '--', $repo_root, $input_json ),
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

		$nodes = $this->xpath( $html )->query( '//div[contains(@class,"ran-booster-credential-config-field")][@data-kind-meta]' );
		self::assertNotFalse( $nodes );
		self::assertSame( 1, $nodes->length );
		$field_node = $nodes->item( 0 );
		self::assertInstanceOf( DOMElement::class, $field_node );

		$decoded = json_decode( $field_node->getAttribute( 'data-kind-meta' ), true, 16, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		self::assertSame( 'Instance &quot;URL&quot; (required)', $decoded['self-hosted']['label'] ?? null );
		self::assertSame( 'Enter the &quot;self-hosted&quot; <base> URL & \'path\'.', $decoded['self-hosted']['description'] ?? null );
		self::assertSame( 'Region &quot;tag&quot;', $decoded['cloud']['label'] ?? null );
		self::assertSame( 'Use &quot;eu-west&quot; when prompted.', $decoded['cloud']['description'] ?? null );
	}

	/** @return array<string, array{string, bool, string}> */
	public static function webhook_secret_format_cases(): array {
		return array(
			'standard_webhooks' => array( WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS, true, 'A secure webhook secret was generated.' ),
			'hub_hmac_sha256'   => array( WebhookVerificationSchemePolicy::HUB_HMAC_SHA256, false, 'A secure 64-character webhook secret was generated.' ),
		);
	}

	#[DataProvider( 'webhook_secret_format_cases' )]
	public function test_webhook_secret_views_emit_secret_format_attribute_only_for_standard_webhooks(
		string $scheme,
		bool $expect_format_attr,
		string $expected_generated_message
	): void {
		$modal_html  = $this->render_modals(
			array(
				'webhook_modal_only'  => true,
				'provider_return_url' => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gl&view=signing-secrets',
				'provider'            => $this->modal_provider(
					array(
						'code'                        => 'gl',
						'label'                       => 'GitLab',
						'webhook_scopes'              => array(
							$this->webhook_scope(
								'repository',
								array(
									'requires_managed_target' => true,
									'target_placeholder' => 'group/repo',
									'description'        => 'Scope to one repository.',
								)
							),
						),
						'webhook_verification_scheme' => $scheme,
						'capabilities'                => array( 'webhooks' => true ),
					)
				),
			)
		);
		$manual_html = $this->render_manual_setup(
			array(
				'provider_code'               => 'gl',
				'provider_label'              => 'GitLab',
				'repository'                  => 'group/repo',
				'webhooks_url'                => null,
				'payload_url'                 => 'https://example.test/wp-json/ran-booster/v1/webhooks/gl',
				'webhook_verification_scheme' => $scheme,
			)
		);

		if ( $expect_format_attr ) {
			self::assert_contains_all(
				$modal_html,
				array(
					'data-webhook-secret-tools data-copy-value-tools data-ran-booster-secret-format="standard-webhooks"',
					'data-webhook-secret-generate data-ran-booster-secret-format="standard-webhooks"',
				)
			);
			self::assertStringContainsString( 'data-webhook-secret-tools data-copy-value-tools data-ran-booster-secret-format="standard-webhooks"', $manual_html );
		} else {
			self::assertStringNotContainsString( 'data-ran-booster-secret-format', $modal_html );
			self::assertStringNotContainsString( 'data-ran-booster-secret-format', $manual_html );
		}

		self::assertStringContainsString( 'data-generated-message="' . $expected_generated_message . '"', $modal_html );
		self::assertStringContainsString( 'data-generated-message="' . $expected_generated_message . '"', $manual_html );
	}

	private function assert_xpath_count( DOMXPath $xpath, float $expected, string $expr, string $message = '' ): void {
		self::assertSame( $expected, $xpath->evaluate( 'count(' . $expr . ')' ), $message );
	}

	private function xpath_string( DOMXPath $xpath, string $expr ): string {
		return (string) $xpath->evaluate( 'string(' . $expr . ')' );
	}

	private function xpath_text( DOMXPath $xpath, string $expr ): string {
		return trim( $this->xpath_string( $xpath, $expr ) );
	}

	/**
	 * @param list<array<string, mixed>> $fields
	 * @return array<string, mixed>
	 */
	private function credential_kind( string $code, string $label, string $secret_label, string $secret_placeholder, array $fields = array() ): array {
		return array(
			'code'               => $code,
			'label'              => $label,
			'secret_label'       => $secret_label,
			'secret_placeholder' => $secret_placeholder,
			'fields'             => $fields,
		);
	}

	/** @return array<string, mixed> */
	private function credential_field( string $key, string $label, string $type, bool $required, string $placeholder = '', string $description = '', ?bool $host_determining = null ): array {
		$field = array(
			'key'         => $key,
			'label'       => $label,
			'type'        => $type,
			'required'    => $required,
			'placeholder' => $placeholder,
			'description' => $description,
		);
		return null === $host_determining ? $field : $field + array( 'host_determining' => $host_determining );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function webhook_scope( string $code = 'repository', array $overrides = array() ): array {
		$defaults = match ( $code ) {
			'owner' => array(
				'code'               => 'owner',
				'label'              => 'Owner',
				'requires_target'    => true,
				'target_label'       => 'Owner',
				'target_placeholder' => 'owner',
				'description'        => 'Choose a managed owner.',
			),
			'site'  => array(
				'code'               => 'site',
				'label'              => 'Site-wide',
				'requires_target'    => false,
				'target_label'       => '',
				'target_placeholder' => '',
				'description'        => '',
			),
			default => array(
				'code'               => 'repository',
				'label'              => 'Repository',
				'requires_target'    => true,
				'target_label'       => 'Repository',
				'target_placeholder' => 'owner/repo',
				'description'        => 'Choose a managed repository.',
			),
		};

		return array_merge( $defaults, $overrides );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function webhook_profile( string $id, array $overrides = array() ): array {
		return array_merge(
			array(
				'id'        => $id,
				'label'     => 'Webhook',
				'scope'     => 'repository',
				'target'    => 'acme/plugin',
				'source'    => 'file',
				'immutable' => false,
			),
			$overrides
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function modal_provider( array $overrides = array() ): array {
		return array_merge(
			array(
				'code'             => 'gh',
				'label'            => 'GitHub',
				'credential_kinds' => array(),
				'webhook_scopes'   => array( $this->webhook_scope( 'repository', array( 'description' => '' ) ) ),
				'capabilities'     => array(
					'credentials' => false,
					'webhooks'    => true,
				),
			),
			$overrides
		);
	}

	/** @return array<string, mixed> */
	private function gitlab_shared_endpoint_provider( bool $with_entities ): array {
		return $this->modal_provider(
			array(
				'code'             => 'gl',
				'label'            => 'GitLab',
				'credential_kinds' => array(
					$this->credential_kind(
						'self-hosted',
						'Self-hosted token',
						'Access token',
						'glpat-...',
						array(
							$this->credential_field(
								'endpoint',
								$with_entities ? 'Instance &quot;URL&quot;' : 'Instance URL',
								'url',
								true,
								'https://gitlab.example.com',
								$with_entities ? 'Enter the &quot;self-hosted&quot; <base> URL & \'path\'.' : 'Base URL for your self-hosted GitLab.',
								true
							),
						)
					),
					$this->credential_kind(
						'cloud',
						'Cloud token',
						'Cloud token',
						'glcloud-...',
						array(
							$this->credential_field(
								'endpoint',
								$with_entities ? 'Region &quot;tag&quot;' : 'Region label',
								'text',
								false,
								'eu-west',
								$with_entities ? 'Use &quot;eu-west&quot; when prompted.' : 'Optional cloud region tag.',
								false
							),
						)
					),
				),
				'webhook_scopes'   => array(),
			)
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function credential_form( array $overrides = array() ): array {
		return array_merge(
			array(
				'open'                => false,
				'draft'               => false,
				'id'                  => '',
				'label'               => '',
				'kind'                => '',
				'configuration'       => array(),
				'saved_kind'          => '',
				'saved_configuration' => array(),
				'expires_on'          => '',
				'provider_max'        => '',
				'self_destruct'       => false,
				'field_errors'        => array(),
			),
			$overrides
		);
	}

	/** @return array<string, mixed> */
	private function repository_detail_row(): array {
		return array(
			'repository'            => 'acme/plugin',
			'repository_id'         => '101',
			'source_key'            => 'branch',
			'has_branch_consumer'   => true,
			'local_secret_coverage' => 'repository',
			'package_summaries'     => array(),
			'details'               => array(),
			'actions'               => array(),
		);
	}

	/** @param array<string, mixed> $vars */
	private function render_modals( array $vars = array() ): string {
		$provider      = is_array( $vars['provider'] ?? null ) ? $vars['provider'] : $this->modal_provider();
		$provider_code = is_string( $provider['code'] ?? null ) ? $provider['code'] : 'gh';
		$view_data     = array(
			'provider'                       => $provider,
			'has_credential_settings'        => (bool) ( $vars['has_credential_settings'] ?? false ),
			'has_webhook_settings'           => (bool) ( $vars['has_webhook_settings'] ?? true ),
			'webhook_at_capacity'            => isset( $vars['webhook_at_capacity'] ) ? (bool) $vars['webhook_at_capacity'] : null,
			'webhook_modal_only'             => isset( $vars['webhook_modal_only'] ) ? (bool) $vars['webhook_modal_only'] : null,
			'webhook_profiles'               => is_array( $vars['webhook_profiles'] ?? null ) ? $vars['webhook_profiles'] : array(),
			'managed_repositories'           => is_array( $vars['managed_repositories'] ?? null ) ? $vars['managed_repositories'] : array(
				'owners'       => array( 'acme' ),
				'repositories' => array( array( 'target' => 'acme/plugin' ) ),
			),
			'credentials_url'                => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=' . $provider_code . '&view=credentials',
			'provider_return_url'            => is_string( $vars['provider_return_url'] ?? null ) ? $vars['provider_return_url'] : null,
			'credential_form'                => $this->credential_form( is_array( $vars['credential_form'] ?? null ) ? $vars['credential_form'] : array() ),
			'credential_form_error'          => is_string( $vars['credential_form_error'] ?? null ) ? $vars['credential_form_error'] : '',
			'delete_replacement_credentials' => is_array( $vars['delete_replacement_credentials'] ?? null ) ? $vars['delete_replacement_credentials'] : null,
		);
		if ( ! array_key_exists( 'secrets_url', $vars ) || is_string( $vars['secrets_url'] ) ) {
			$view_data['secrets_url'] = is_string( $vars['secrets_url'] ?? null )
				? $vars['secrets_url']
				: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=' . $provider_code . '&view=signing-secrets';
		}

		return $this->render_view_data( $view_data, 'provider/modals.php' );
	}

	/** @param array<string, mixed> $overrides */
	private function render_manual_setup( array $overrides = array() ): string {
		return $this->render_view_data(
			array(
				'manual_setup' => array_merge(
					array(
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
					),
					$overrides
				),
			),
			'provider/manual-setup.php'
		);
	}

	/**
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $overrides
	 */
	private function render_provider_view( array $input = array(), array $overrides = array() ): string {
		$provider = is_array( $input['provider'] ?? null ) ? $input['provider'] : $this->modal_provider();
		unset( $input['provider'] );
		$base_input = array(
			'managed_webhook_repositories' => array(
				'available'    => true,
				'owners'       => array( 'acme' ),
				'repositories' => array( array( 'target' => 'acme/plugin' ) ),
			),
			'webhook_setup'                => array( 'event' => 'Just the push event' ),
		);

		return $this->render_provider(
			$provider,
			'repositories',
			array_merge( $base_input, $input ),
			array_merge(
				array(
					'has_webhook_settings'             => true,
					'provider_has_webhook_settings'    => true,
					'repository_inventory_available'   => true,
					'repository_integration_available' => true,
					'webhook_assistance_site_ready'    => true,
					'webhook_endpoint'                 => 'https://example.test/wp-json/ran-booster/v1/webhooks/' . ( is_string( $provider['code'] ?? null ) ? $provider['code'] : 'gh' ),
				),
				$overrides
			)
		);
	}

	/** @param array<string, mixed> $request */
	private function submit_webhook_profile_post( array $request ): void {
		$request  = array_merge(
			array(
				'action'   => 'save-webhook-profile',
				'provider' => 'gh',
			),
			$request
		);
		$provider = new class() implements RepositoryProvider, WebhookNormalizer {
			use SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata(
					ProviderCode::parse( 'gh' ),
					'GitHub',
					'https://github.com/',
					'Owner',
					new ProviderAdminMetadata(
						array(),
						array(
							new WebhookScopeMetadata( 'owner', 'Owner', true, 'Owner', 'owner', 'Choose a managed owner.' ),
							new WebhookScopeMetadata( 'repository', 'Repository', true, 'Repository', 'owner/repo', 'Choose a managed repository.' ),
						)
					)
				);
			}

			public function get_webhook_policy(): ProviderWebhookPolicy {
				return new InertWebhookPolicy( ProviderCode::parse( 'gh' ) );
			}

			public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
				unset( $request );
				return WebhookEnvelope::ignored();
			}

			public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
				return new ProviderDiagnosticResult( ProviderDiagnosticResult::WARNING, 'test.webhook.unverified', 'Unverified.', 'Test.' );
			}
		};
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );

		$controller                = new ProviderProfileAdminController(
			$this->createStub( Dashboard::class ),
			new ProviderRegistry( array( $provider ) ),
			new SecretsFile( '/unused/modal-validation-secrets.php', array() ),
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			new WordPressUpdaterLock(),
			new CredentialUsageReader(),
			new PublicRepositoryLookupProfileStore(),
			new CredentialExpiryObservationStore(),
			null,
			new RepositoryBranchCheckEvidenceStore()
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
}
