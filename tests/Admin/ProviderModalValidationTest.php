<?php
/**
 * Rendered-view validation and authority tests for provider credential and webhook modals.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\CredentialExpiryObservationStore;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\ManagedRepository;
use RAN\Plugin;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\WebhookScopeMetadata;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\RepositoryProvider\WebhookVerificationSchemePolicy;
use RAN\Secrets\SecretsFile;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy;
use RAN\Tests\Support\StubRepositoryProvider;
use RAN\WordPress\WordPressUpdaterLock;

/** Contracts for provider credential/webhook modals, manual setup, and repository webhook authority. */
#[RunTestsInSeparateProcesses]
final class ProviderModalValidationTest extends TroubleshootingViewTestCase {

	use ProviderViewFixturesTrait;

	#[Before]
	protected function load_wp_error_stub(): void {
		require_once dirname( __DIR__ ) . '/Support/WPError.php';
	}

	public function test_provider_modals_enforce_required_fields_conditional_states_and_alert_roles(): void {
		$bb_base = array(
			'has_credential_settings' => true,
			'has_webhook_settings'    => true,
			'secrets_url'             => null,
			'provider'                => $this->modal_provider(
				array(
					'code'             => 'bb',
					'label'            => 'Bitbucket',
					'credential_kinds' => array(
						$this->credential_kind(
							'api_token',
							'API token',
							array(
								$this->credential_field( 'account_email', 'Account email', 'email', true ),
								$this->credential_field( 'optional_note', 'Workspace note', 'text', false ),
							)
						),
						$this->credential_kind( 'access_token', 'Workspace access token', array( $this->credential_field( 'workspace', 'Workspace slug', 'text', true ) ) ),
					),
					'webhook_scopes'   => array( self::webhook_scope_fixture( 'owner' ) ),
				)
			),
			'credential_form'         => array(
				'open' => true,
				'kind' => 'api_token',
			),
		);

		try {
			$_GET  = array( 'add_webhook_secret' => '1' );
			$html  = $this->render_modals( $bb_base );
			$xpath = $this->xpath( $html );

			self::assert_xpath_count( 1, $xpath, '//input[@id="ran-booster-access-config-account_email"][@required]' );
			self::assert_xpath_count( 1, $xpath, '//input[@id="ran-booster-access-config-optional_note"][not(@required)]' );
			self::assert_xpath_count( 1, $xpath, '//input[@id="ran-booster-access-config-workspace"][not(@required)]' );
			self::assertSame( 'Webhook secret (required)', self::xpath_text( $xpath, '//label[@for="ran-booster-webhook-secret"]' ) );
			self::assert_in_order( $html, array( 'id="ran-booster-access-secret-error"', 'id="ran-booster-access-secret-help"' ) );

			$utc_today = gmdate( 'Y-m-d' );
			self::assertSame( '', self::xpath_string( $xpath, '//input[@id="ran-booster-access-expires-on"]/@min' ) );
			$sd_xpath = $this->xpath( $this->render_modals( array_replace_recursive( $bb_base, array( 'credential_form' => array( 'self_destruct' => true ) ) ) ) );
			self::assertSame( $utc_today, self::xpath_string( $sd_xpath, '//input[@id="ran-booster-access-expires-on"]/@min' ) );
			self::assert_xpath_count( 1, $sd_xpath, '//input[@id="ran-booster-access-expires-on"][@required]' );

			self::assert_xpath_count( 1, $xpath, '//select[@id="ran-booster-webhook-target"][@required]' );
			self::assert_xpath_count( 1, $xpath, '//input[@id="ran-booster-webhook-secret"][@required]' );
			foreach ( array( 'ran-booster-access-profile-error', 'ran-booster-delete-access-profile-error', 'ran-booster-swap-access-profile-error', 'ran-booster-webhook-profile-error' ) as $error_id ) {
				self::assert_xpath_count( 1, $xpath, '//*[@id="' . $error_id . '"][@hidden][@tabindex="-1"][not(@role)]' );
			}
			$err_xpath = $this->xpath( $this->render_modals( $bb_base + array( 'credential_form_error' => 'Could not save credential.' ) ) );
			self::assert_xpath_count( 1, $err_xpath, '//*[@id="ran-booster-access-profile-error"][@role="alert"][not(@hidden)]' );

			$_GET       = array( 'edit_webhook_secret' => 'wh_site_1' );
			$edit_xpath = $this->xpath(
				$this->render_modals(
					array(
						'provider'         => $this->modal_provider( array( 'webhook_scopes' => array( self::webhook_scope_fixture( 'site' ) ) ) ),
						'webhook_profiles' => array( self::webhook_profile_fixture( 'wh_site_1', 'Site hook', 'site', '', origin: 'manual', retired: false ) ),
					)
				)
			);
			self::assert_xpath_count( 1, $edit_xpath, '//select[@id="ran-booster-webhook-target"][not(@required)]' );
			self::assert_xpath_count( 1, $edit_xpath, '//input[@id="ran-booster-webhook-secret"][not(@required)]' );
			self::assertSame( 'Webhook secret', self::xpath_text( $edit_xpath, '//label[@for="ran-booster-webhook-secret"]' ) );

			$manual_xpath = $this->xpath( $this->render_manual_setup() );
			self::assertSame( '#ran-booster-manual-webhook-profile-error', self::xpath_string( $manual_xpath, '//form[@data-ran-booster-manual-secret-form]/@data-ran-booster-error-target' ) );
			self::assert_xpath_count( 1, $manual_xpath, '//*[@id="ran-booster-manual-webhook-profile-error"][@hidden][@tabindex="-1"][not(@role)]' );

			$replace_err_xpath = $this->xpath(
				$this->render_manual_setup(
					array(
						'repository_profile' => array(
							'id'     => 'wh_repo_1',
							'label'  => 'Repo hook',
							'target' => 'Owner/Repo',
						),
						'secret_error'       => 'Enter the webhook secret.',
					)
				)
			);
			self::assert_xpath_count( 0, $replace_err_xpath, '//*[@data-ran-booster-manual-secret-editor][@hidden]' );
			self::assert_xpath_count( 1, $replace_err_xpath, '//option[@value="__replace__"][@selected]' );
			self::assert_xpath_count( 1, $replace_err_xpath, '//input[@id="ran-booster-manual-webhook-secret"][@aria-invalid="true"][@autofocus]' );
		} finally {
			$_GET = array();
		}
	}

	public function test_webhook_editor_supports_no_js_inline_add_edit_locks_and_blocks_immutable_or_assisted(): void {
		$secrets_url = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets';
		$render      = fn ( bool $at_capacity = false ): string => $this->render_modals(
			array(
				'webhook_at_capacity'  => $at_capacity,
				'provider'             => $this->modal_provider(
					array( 'webhook_scopes' => array( self::webhook_scope_fixture( 'owner' ), self::webhook_scope_fixture( 'repository' ) ) )
				),
				'webhook_profiles'     => array(
					self::webhook_profile_fixture( 'wh_owner_1', 'Org hook', 'owner', 'acme' ),
					self::webhook_profile_fixture( 'wh_constant', 'Constant hook', 'owner', 'locked-org', constant: true ),
					self::webhook_profile_fixture( 'wh_assisted_1', 'Booster managed hook', 'repository', 'acme/plugin', origin: 'assisted' ),
				),
				'managed_repositories' => array(
					'owners'       => array( 'acme', 'other-org' ),
					'repositories' => array( array( 'target' => 'acme/plugin' ) ),
				),
			)
		);

		try {
			$_GET                   = array( 'add_webhook_secret' => '1' );
			$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets&add_webhook_secret=1#ran-booster-webhook-editor';
			$add_xpath              = $this->xpath( $render() );
			self::assert_xpath_count( 0, $add_xpath, '//*[@id="ran-booster-webhook-editor"][@hidden]' );
			self::assertSame( '/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets&add_webhook_secret=1', self::xpath_string( $add_xpath, '//form[@id="ran-booster-webhook-profile-form"]/@action' ) );
			self::assert_xpath_count( 1, $add_xpath, '//select[@id="ran-booster-webhook-target"]//option[@value="acme" and @disabled]' );
			self::assert_xpath_count( 1, $add_xpath, '//select[@id="ran-booster-webhook-target"]//option[@value="other-org" and not(@disabled)]' );
			self::assertSame( $secrets_url, self::xpath_string( $add_xpath, '//a[@data-webhook-cancel]/@href' ) );
			self::assert_xpath_count( 1, $this->xpath( $render( true ) ), '//*[@id="ran-booster-webhook-editor"][@hidden]' );

			$_GET       = array( 'edit_webhook_secret' => 'wh_owner_1' );
			$edit_xpath = $this->xpath( $render() );
			self::assert_xpath_count( 0, $edit_xpath, '//*[@id="ran-booster-webhook-editor"][@hidden]' );
			self::assert_xpath_count( 1, $edit_xpath, '//select[@id="ran-booster-webhook-scope"]/option[@value="owner" and @selected and not(@disabled)]' );
			self::assert_xpath_count( 1, $edit_xpath, '//select[@id="ran-booster-webhook-scope"]/option[@value="repository" and @disabled]' );
			self::assert_xpath_count( 1, $edit_xpath, '//select[@id="ran-booster-webhook-target"]//option[@value="acme" and @selected and not(@disabled)]' );
			self::assert_xpath_count( 1, $edit_xpath, '//select[@id="ran-booster-webhook-target"]//option[@value="other-org" and @disabled]' );

			foreach ( array( 'wh_constant', 'wh_assisted_1', 'wh_missing' ) as $blocked_id ) {
				$_GET = array( 'edit_webhook_secret' => $blocked_id );
				self::assert_xpath_count( 1, $this->xpath( $render() ), '//*[@id="ran-booster-webhook-editor"][@hidden]', $blocked_id );
			}

			// Signing-secrets table hides Edit for assisted secrets while keeping Delete and manual Edit.
			$_GET        = array( 'edit_webhook_secret' => 'wh_assisted_1' );
			$table_xpath = $this->xpath(
				$this->render_provider_view(
					array(
						'provider_view'    => 'signing-secrets',
						'webhook_profiles' => array(
							self::webhook_profile_fixture( 'wh_manual_1', 'Manual repo hook', 'repository', 'acme/manual', origin: 'manual', retired: false ),
							self::webhook_profile_fixture( 'wh_assisted_1', 'Booster managed hook', 'repository', 'acme/assisted', origin: 'assisted', retired: false ),
						),
					)
				)
			);
			self::assert_xpath_count( 1, $table_xpath, '//a[@data-modal="webhook" and @data-id="wh_manual_1" and normalize-space(.)="Edit"]' );
			self::assert_xpath_count( 0, $table_xpath, '//a[@data-modal="webhook" and @data-id="wh_assisted_1"]' );
			self::assert_xpath_count( 1, $table_xpath, '//form[.//input[@name="ran_booster[id]" and @value="wh_assisted_1"]]//button[normalize-space(.)="Delete"]' );
			self::assert_xpath_count( 0, $table_xpath, '//*[@id="ran-booster-webhook-editor"]' );
			self::assert_xpath_count( 1, $table_xpath, '//*[@id="ran-booster-provider-profile-region"][@data-ran-booster-provider-modal-url]' );
			self::assert_xpath_count( 1, $table_xpath, '//*[@id="ran-booster-provider-modal-host"][@hidden]' );
		} finally {
			$_GET = array();
			unset( $_SERVER['REQUEST_URI'] );
		}
	}

	/** @param array<string, mixed> $post */
	#[DataProvider( 'pending_webhook_failure_cases' )]
	public function test_pending_webhook_failure_plumbs_draft_and_secret_error_without_echoing_secret(
		array $post,
		bool $render_repo_detail,
		string $input_id,
		string $error_id,
		string $expected_error,
		string $secret_canary
	): void {
		$this->submit_webhook_profile_post( $post );
		try {
			$html  = $render_repo_detail
				? $this->render_provider_view(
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
				: $this->render_modals(
					array(
						'provider'             => $this->modal_provider( array( 'webhook_scopes' => array( self::webhook_scope_fixture( 'owner' ) ) ) ),
						'managed_repositories' => array(
							'owners'       => array( 'acme' ),
							'repositories' => array(),
						),
					)
				);
			$xpath = $this->xpath( $html );

			if ( ! $render_repo_detail ) {
				self::assert_xpath_count( 0, $xpath, '//*[@id="ran-booster-webhook-editor"][@hidden]' );
				self::assertSame( 'true', self::xpath_string( $xpath, '//*[@id="ran-booster-webhook-editor"]/@data-webhook-draft' ) );
				self::assertSame( 'Org hook', self::xpath_string( $xpath, '//input[@id="ran-booster-webhook-label"]/@value' ) );
				self::assert_xpath_count( 1, $xpath, '//*[@id="ran-booster-webhook-profile-error"][@hidden]' );
			}
			self::assert_xpath_count( 1, $xpath, '//input[@id="' . $input_id . '"][@aria-invalid="true"][@aria-describedby="' . $error_id . ' ' . $input_id . '-guidance"][@autofocus]' );
			self::assert_xpath_count( 0, $xpath, '//p[@id="' . $error_id . '"][@hidden]' );
			self::assertSame( $expected_error, self::xpath_text( $xpath, '//p[@id="' . $error_id . '"]' ) );
			if ( '' !== $secret_canary ) {
				self::assertStringNotContainsString( $secret_canary, $html );
			}
		} finally {
			ProviderProfileAdminController::take_webhook_failure( 'gh' );
		}
	}

	/** @return iterable<string, array{array<string, mixed>, bool, string, string, string, string}> */
	public static function pending_webhook_failure_cases(): iterable {
		yield 'webhook_editor_blank_secret' => array(
			array(
				'label'       => 'Org hook',
				'scope'       => 'owner',
				'target'      => 'acme',
				'secret'      => '',
				'form_source' => 'webhook_editor',
			),
			false,
			'ran-booster-webhook-secret',
			'ran-booster-webhook-secret-error',
			'Enter the webhook secret.',
			'',
		);
		yield 'manual_setup_short_secret_non_echo' => array(
			array(
				'label'       => 'owner/repo',
				'scope'       => 'repository',
				'target'      => 'Owner/Repo',
				'secret'      => 'too-short-secret-canary',
				'form_source' => 'manual_setup',
			),
			true,
			'ran-booster-manual-webhook-secret',
			'ran-booster-manual-webhook-secret-error',
			'Enter a webhook secret containing 32 to 512 bytes without control characters.',
			'too-short-secret-canary',
		);
	}

	/** @return array<string, array{bool, array<string, string>, ?list<string>, list<string>}> */
	public static function webhook_in_use_warning_cases(): array {
		return array(
			'managed_in_use' => array(
				true,
				array( 'edit_webhook_secret' => 'wh_in_use' ),
				array( 'Replacing this secret requires re-running Set up (or updating GitHub manually) for repositories using it.' ),
				array( 'Leave the secret field blank' ),
			),
			'manual_in_use'  => array(
				false,
				array( 'edit_webhook_secret' => 'wh_in_use' ),
				array( 'Replacing this secret requires updating the webhook secret on GitHub for repositories using it.' ),
				array( 'Set up', 'Leave the secret field blank' ),
			),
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
								'webhook_scopes' => array( self::webhook_scope_fixture( 'owner', array( 'description' => '' ) ) ),
							)
						),
						'webhook_profiles'     => array(
							self::webhook_profile_fixture(
								'wh_in_use',
								'Used org hook',
								'owner',
								'acme',
								origin: 'manual',
								overrides: array(
									'push_repositories' => array(
										array(
											'repository' => 'acme/plugin',
											'url'        => 'https://example.test/repo',
										),
									),
								)
							),
							self::webhook_profile_fixture( 'wh_unused', 'Unused org hook', 'owner', 'idle', origin: 'manual', overrides: array( 'push_repositories' => array() ) ),
						),
						'managed_repositories' => array(
							'owners'       => array( 'acme', 'idle' ),
							'repositories' => array(),
						),
					)
				)
			);

			self::assert_xpath_count( null !== $expected_substrings ? 0 : 1, $xpath, '//*[@data-ran-booster-webhook-in-use-warning][@hidden]' );
			self::assert_xpath_count( 0, $xpath, '//details[@data-ran-booster-popover]//*[@data-ran-booster-webhook-in-use-warning]' );
			if ( null !== $expected_substrings ) {
				$warning = self::xpath_text( $xpath, '//*[@data-ran-booster-webhook-in-use-warning]' );
				self::assert_contains_all( $warning, $expected_substrings );
				self::assert_omits_all( $warning, $forbidden_substrings );
			}

			$is_edit         = isset( $query['edit_webhook_secret'] );
			$expected_add    = 'Copy before saving — Booster will not reveal it again.';
			$expected_edit   = 'Leave unchanged to keep the saved secret; copy any new value before saving.';
			$guidance_xpath  = '//*[@id="ran-booster-webhook-secret-guidance"]';
			$describedby     = self::xpath_string( $xpath, '//input[@id="ran-booster-webhook-secret"]/@aria-describedby' );
			$popover_xpath   = '//*[@id="ran-booster-webhook-profile-form"]//div[contains(@class,"ran-booster-popover-anchor")]/details[@data-ran-booster-popover and not(@id)]';
			$popover_content = self::xpath_text( $xpath, $popover_xpath . '//*[@data-ran-booster-popover-content]' );

			self::assertStringContainsString( 'ran-booster-webhook-secret-guidance', $describedby );
			self::assertSame( $is_edit ? $expected_edit : $expected_add, self::xpath_text( $xpath, $guidance_xpath ) );
			self::assertSame( $expected_add, self::xpath_string( $xpath, $guidance_xpath . '/@data-add-guidance' ) );
			self::assertSame( $expected_edit, self::xpath_string( $xpath, $guidance_xpath . '/@data-edit-guidance' ) );
			self::assert_xpath_count( 1, $xpath, '//*[@id="ran-booster-webhook-profile-form"]//div[contains(@class,"ran-booster-popover-anchor")]/label[@for="ran-booster-webhook-secret"]' );
			self::assert_xpath_count( 1, $xpath, $popover_xpath );
			self::assert_xpath_count( 0, $xpath, '//details[@data-ran-booster-popover]//*[@id="ran-booster-webhook-secret-guidance"] | //label//details[@data-ran-booster-popover] | //p//details[@data-ran-booster-popover] | //span//details[@data-ran-booster-popover]' );
			self::assertSame( 'About webhook secrets', self::xpath_text( $xpath, $popover_xpath . '/summary' ) );
			self::assertSame(
				'Paste the same value into your Git provider if setting up manually. Saving here stores the secret locally and does not create or verify the remote webhook.',
				$popover_content
			);
		} finally {
			$_GET = array();
		}
	}

	public function test_repository_detail_unifies_secret_mounts_isolated_editor_preserves_draft_and_enforces_authority(): void {
		$return_url  = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101';
		$render_repo = fn (): string => $this->render_provider_view(
			array(
				'provider'                     => $this->modal_provider(
					array(
						'credential_kinds' => array( $this->credential_kind( 'token', 'Token' ) ),
						'webhook_scopes'   => array(
							self::webhook_scope_fixture( 'owner', array( 'description' => '' ) ),
							self::webhook_scope_fixture( 'repository', array( 'description' => '' ) ),
						),
						'capabilities'     => array(
							'credentials'       => true,
							'webhooks'          => true,
							'webhook_lifecycle' => false,
						),
					)
				),
				'webhook_profiles'             => array(
					self::webhook_profile_fixture( 'wh_repo_1', 'Repo hook', 'repository', 'acme/plugin', authority_id: '101', origin: 'manual', retired: false ),
					self::webhook_profile_fixture( 'wh_owner_1', 'Shared org hook', 'owner', 'acme', origin: 'manual', retired: false ),
				),
				'webhook_assistance_readiness' => self::webhook_readiness_fixture(
					'ready',
					'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
					array(),
					array(
						array(
							'repository_id'           => '101',
							'repository'              => 'acme/plugin',
							'last_verified_secret_id' => 'wh_owner_1',
							'created_secret_id'       => null,
						),
					)
				),
			),
			array(
				'requested_repository_id'             => '101',
				'selected_repository_row'             => array(
					'repository'            => 'acme/plugin',
					'repository_id'         => '101',
					'source_key'            => 'branch',
					'has_branch_consumer'   => true,
					'local_secret_coverage' => 'repository',
					'package_summaries'     => array(),
					'details'               => array(),
					'actions'               => array(),
				),
				'has_credential_settings'             => true,
				'webhook_assistance_provider_capable' => true,
				'webhook_owner_scope'                 => true,
				'provider_return_url'                 => $return_url,
				'secrets_url'                         => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=signing-secrets',
			)
		);

		$previous_caps = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		try {
			$xpath = $this->xpath( $render_repo() );
			self::assert_xpath_count( 0, $xpath, '//*[@id="ran-booster-webhook-editor"]' );
			self::assert_xpath_count( 0, $xpath, '//*[@id="ran-booster-credential-editor"]' );
			self::assert_xpath_count( 1, $xpath, '//*[@id="ran-booster-provider-profile-region"][@data-ran-booster-provider-modal-url]' );
			self::assert_xpath_count( 1, $xpath, '//*[@id="ran-booster-manual-webhook-profile-error"]' );
			self::assertSame( 'Shared org hook', self::xpath_text( $xpath, '//*[@data-ran-booster-repository-webhook-secret]//*[contains(@class,"ran-booster-repository-webhook-management__secret-name")]' ) );
			self::assert_xpath_count( 0, $xpath, '//*[@data-ran-booster-repository-webhook-secret]//strong' );
			self::assertStringContainsString( 'Shared org hook (Owner)', self::xpath_string( $xpath, '//*[@data-ran-booster-repository-summary]' ) );
			self::assertSame( $return_url . '&edit_webhook_secret=wh_owner_1#ran-booster-webhook-editor', self::xpath_string( $xpath, '//*[@data-ran-booster-repository-webhook-secret]//a[@data-modal="webhook"]/@href' ) );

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
			$failed_xpath = $this->xpath( $render_repo() );
			self::assert_xpath_count( 0, $failed_xpath, '//*[@id="ran-booster-webhook-editor"][@hidden]' );
			self::assertSame( 'Enter a label for this credential.', self::xpath_text( $failed_xpath, '//*[@id="ran-booster-webhook-label-error"]' ) );
			self::assert_xpath_count( 1, $failed_xpath, '//*[@id="ran-booster-manual-webhook-secret-error"][@hidden]' );
			self::assertSame( $return_url, self::xpath_string( $failed_xpath, '//a[@data-webhook-cancel]/@href' ) );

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
			$manual_xpath = $this->xpath( $render_repo() );
			self::assert_xpath_count( 0, $manual_xpath, '//*[@id="ran-booster-webhook-editor"]' );
			self::assert_xpath_count( 1, $manual_xpath, '//*[@id="ran-booster-manual-webhook-profile-error"][@role="alert"][not(@hidden)]' );
			self::assertSame(
				'Choose a managed repository with exactly one stable Git provider identity before creating a repository-scoped webhook secret.',
				self::xpath_text( $manual_xpath, '//*[@id="ran-booster-manual-webhook-profile-error"]' )
			);

			$fallback_xpath = $this->xpath(
				$this->render_manual_setup(
					array(
						'can_save_secret'      => false,
						'save_disabled_reason' => 'File changes are disabled.',
						'form_error'           => 'Choose a managed repository for this webhook secret.',
					)
				)
			);
			self::assert_xpath_count( 1, $fallback_xpath, '//*[@id="ran-booster-manual-webhook-profile-error"][@role="alert"][not(@hidden)]' );

			// Without activate_plugins (CredentialAuthority::held() === false), secret metadata, edit/save controls, and editor mount are omitted.
			$_GET                                     = array();
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => false,
			);
			$unauth_html                              = $render_repo();
			self::assert_xpath_count( 0, $this->xpath( $unauth_html ), '//*[@data-ran-booster-repository-webhook-secret] | //*[@id="ran-booster-webhook-editor"]' );
			self::assert_omits_all( $unauth_html, array( 'Shared org hook', 'Save webhook secret' ) );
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

	public function test_modal_fragment_endpoint_enforces_security_guards_no_store_headers_and_renders_targets(): void {
		$metadata  = new ProviderMetadata(
			ProviderCode::parse( 'gh' ),
			'GitHub',
			'https://github.com/',
			'Owner',
			new ProviderAdminMetadata( array(), array() )
		);
		$provider  = new class( $metadata ) extends StubRepositoryProvider {};
		$plugins   = self::createConfiguredStub( PluginRepository::class, array( 'all_deployment_plugins' => array() ) );
		$themes    = self::createConfiguredStub( ThemeRepository::class, array( 'all_deployment_themes' => array() ) );
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::once() )
			->method( 'render_provider_modal_fragment' )
			->with( 'gh', 'delete-access', 'cred_1', '/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials', '' )
			->willReturn( '<div id="ran-booster-delete-access-modal" data-provider-modal="delete-access"></div>' );
		$controller    = new ProviderProfileAdminController(
			$dashboard,
			new ProviderRegistry( array( $provider ) ),
			new SecretsFile( '/unused/modal-fragment-secrets.php', array() ),
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			new WordPressUpdaterLock(),
			new CredentialUsageReader(),
			new PublicRepositoryLookupProfileStore(),
			new CredentialExpiryObservationStore(),
			null,
			new RepositoryBranchCheckEvidenceStore()
		);
		$valid_nonce   = wp_create_nonce( ProviderProfileAdminController::modal_nonce_action( 'gh' ) );
		$previous_caps = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		try {
			$post_refused = $controller->modal_fragment_response( array(), 'POST', true );
			self::assertSame( 405, $post_refused['status'] );
			self::assertSame( 'no-store, no-cache, must-revalidate, max-age=0', $post_refused['headers']['Cache-Control'] );

			self::assertSame( 400, $controller->modal_fragment_response( array(), 'GET', false )['status'] );

			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => false,
			);
			self::assertSame(
				403,
				$controller->modal_fragment_response(
					array(
						'provider' => 'gh',
						'_wpnonce' => $valid_nonce,
						'modal'    => 'access',
					),
					'GET',
					true
				)['status']
			);
			unset( $GLOBALS['ran_booster_test_capabilities'] );

			self::assertSame(
				404,
				$controller->modal_fragment_response(
					array(
						'provider' => 'bb',
						'_wpnonce' => $valid_nonce,
						'modal'    => 'access',
					),
					'GET',
					true
				)['status']
			);
			self::assertSame(
				403,
				$controller->modal_fragment_response(
					array(
						'provider' => 'gh',
						'_wpnonce' => 'bad-nonce',
						'modal'    => 'access',
					),
					'GET',
					true
				)['status']
			);
			self::assertSame(
				400,
				$controller->modal_fragment_response(
					array(
						'provider' => 'gh',
						'_wpnonce' => $valid_nonce,
						'modal'    => 'unknown',
					),
					'GET',
					true
				)['status']
			);
			self::assertSame(
				400,
				$controller->modal_fragment_response(
					array(
						'provider' => 'gh',
						'_wpnonce' => $valid_nonce,
						'modal'    => 'delete-access',
						'id'       => '',
					),
					'GET',
					true
				)['status']
			);
			self::assertSame(
				400,
				$controller->modal_fragment_response(
					array(
						'provider' => 'gh',
						'_wpnonce' => $valid_nonce,
						'modal'    => 'access',
						'id'       => '../bad',
					),
					'GET',
					true
				)['status']
			);

			$ok = $controller->modal_fragment_response(
				array(
					'provider'   => 'gh',
					'_wpnonce'   => $valid_nonce,
					'modal'      => 'delete-access',
					'id'         => 'cred_1',
					'return_url' => '/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials#frag',
				),
				'GET',
				true
			);
			self::assertSame( 200, $ok['status'] );
			self::assertSame( 'no-store, no-cache, must-revalidate, max-age=0', $ok['headers']['Cache-Control'] );
			self::assertSame( 'noindex, nofollow', $ok['headers']['X-Robots-Tag'] );
			self::assertStringContainsString( 'data-provider-modal="delete-access"', $ok['html'] );
		} finally {
			if ( null === $previous_caps ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_caps;
			}
		}

		// Delete & swap fragment rendering includes fresh target-bound nonces, package list, and omits self from replacements.
		$delete_target = array(
			'id'                    => 'cred_1',
			'label'                 => 'Deploy PAT',
			'usage_available'       => true,
			'usage_total'           => 1,
			'packages'              => array(
				array(
					'type'         => 'plugin',
					'identifier'   => 'acme/plugin.php',
					'display_name' => 'Acme Plugin',
					'installed'    => true,
					'edit_url'     => '/wp-admin/admin.php?page=ran-booster-plugins&package=acme%2Fplugin.php',
				),
			),
			'replacement_options'   => array(
				array(
					'id'    => 'cred_2',
					'label' => 'Backup PAT',
				),
			),
			'public_lookup_default' => true,
			'dialog_mode'           => 'dialog',
		);
		$delete_html   = $this->render_modals(
			array(
				'has_credential_settings' => true,
				'provider_modal_fragment' => 'delete-access',
				'provider_modal_target'   => $delete_target,
			)
		);
		$delete_xpath  = $this->xpath( $delete_html );
		self::assert_xpath_count( 1, $delete_xpath, '//div[@id="ran-booster-delete-access-modal" and @data-dialog-mode="dialog" and not(@hidden)]' );
		self::assert_xpath_count( 0, $delete_xpath, '//div[@id="ran-booster-swap-access-modal"]' );
		self::assert_xpath_count( 1, $delete_xpath, '//input[@name="_wpnonce" and @value="ran-booster-credential|delete-access-profile|gh|cred_1"]' );
		self::assert_xpath_count( 1, $delete_xpath, '//div[@data-delete-credential-impact and not(@hidden)]//p[@id="ran-booster-delete-credential-packages-title"][normalize-space(.)="Connected packages (1)"]' );
		self::assert_xpath_count( 0, $delete_xpath, '//*[@data-delete-credential-in-use]' );
		self::assert_xpath_count( 1, $delete_xpath, '//ul[@class="ran-booster-delete-credential-package-list"]//a[normalize-space(.)="Acme Plugin"]' );
		self::assert_xpath_count( 1, $delete_xpath, '//select[@id="ran-booster-delete-access-replacement" and @aria-describedby="ran-booster-delete-access-replacement-help"]/option[@value="cred_2"]' );
		self::assertSame(
			'Permanently remove “Deploy PAT” from this site. Revoke it at GitHub to invalidate it elsewhere.',
			self::xpath_text( $delete_xpath, '//p[@id="ran-booster-delete-access-modal-description"]' )
		);
		self::assertSame(
			'Public lookup reverts to Anonymous.',
			self::xpath_text( $delete_xpath, '//*[@data-delete-credential-public-default-text]' )
		);
		self::assertSame(
			'Connected packages switch before deletion.',
			self::xpath_text( $delete_xpath, '//span[@id="ran-booster-delete-access-replacement-help"]' )
		);
		self::assert_xpath_count( 3, $delete_xpath, '//form[@id="ran-booster-delete-access-profile-form"]//div[contains(@class,"ran-booster-popover-anchor")]/details[@data-ran-booster-popover and not(@id)]' );
		self::assert_xpath_count( 0, $delete_xpath, '//details[@data-ran-booster-popover]//*[@id="ran-booster-delete-access-modal-description" or @id="ran-booster-delete-access-replacement-help"] | //p//details[@data-ran-booster-popover] | //span//details[@data-ran-booster-popover] | //label//details[@data-ran-booster-popover]' );

		$swap_xpath = $this->xpath(
			$this->render_modals(
				array(
					'has_credential_settings' => true,
					'provider_modal_fragment' => 'swap-access',
					'provider_modal_target'   => array_merge(
						$delete_target,
						array(
							'usage_total'           => 2,
							'public_lookup_default' => false,
						)
					),
				)
			)
		);
		self::assert_xpath_count( 1, $swap_xpath, '//div[@data-swap-credential-impact and not(@hidden)]//p[@id="ran-booster-swap-credential-packages-title"][normalize-space(.)="Connected packages (2)"]' );
		self::assert_xpath_count( 0, $swap_xpath, '//*[@data-swap-credential-in-use]' );
		self::assertSame(
			'Switch connected packages from “Deploy PAT” to another credential. The existing credential stays saved.',
			self::xpath_text( $swap_xpath, '//p[@id="ran-booster-swap-access-modal-description"]' )
		);
	}

	public function test_dashboard_render_provider_modal_fragment_projects_managed_repositories_for_webhook_target_select(): void {
		$metadata = new ProviderMetadata(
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
		$provider = new class( $metadata ) extends StubRepositoryProvider implements WebhookNormalizer {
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

		$plugin = Plugin::from_wp_array(
			'release-plugin/release-plugin.php',
			array(
				'Name'    => 'Release Plugin',
				'Version' => '1.0.0',
			)
		);
		$plugin->set_repository( new ManagedRepository( 'gh', 'acme/release-plugin', 'repo-101', 'main' ) );

		$plugins   = self::createConfiguredStub( PluginRepository::class, array( 'all_deployment_plugins' => array( $plugin ) ) );
		$themes    = self::createConfiguredStub( ThemeRepository::class, array( 'all_deployment_themes' => array() ) );
		$secrets   = self::createConfiguredStub(
			SecretsFile::class,
			array(
				'credential_profiles' => array(),
				'webhook_profiles'    => array(),
			)
		);
		$providers = new ProviderRegistry( array( $provider ) );
		$presenter = new ProviderSettingsPresenter(
			$providers,
			$secrets,
			new CredentialUsageReader(),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			plugins: $plugins,
			themes: $themes
		);
		$dashboard = new Dashboard(
			$this->createStub( Database::class ),
			$plugins,
			$this->createStub( Booster::class ),
			$themes,
			$presenter,
			new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $providers )
		);

		$html = $dashboard->render_provider_modal_fragment( 'gh', 'webhook' );
		self::assertIsString( $html );
		$xpath = $this->xpath( $html );
		self::assert_xpath_count( 1, $xpath, '//div[@id="ran-booster-webhook-editor" and @data-provider-modal="webhook" and not(@hidden)]' );
		self::assert_xpath_count( 1, $xpath, '//select[@id="ran-booster-webhook-target"]//optgroup[@data-webhook-target-options="repository"]/option[@value="acme/release-plugin"]' );
		self::assert_xpath_count( 1, $xpath, '//select[@id="ran-booster-webhook-target"]//optgroup[@data-webhook-target-options="owner"]/option[@value="acme"]' );
	}

	public function test_shared_active_webhook_secret_renderer_covers_editable_read_only_config_managed_and_empty_states(): void {
		$render = static function ( ?array $active_secret, ?bool $file_mods_disabled = null ): string {
			ob_start();
			RepositoryDetailRenderer::render_active_webhook_secret( $active_secret, $file_mods_disabled );
			return (string) ob_get_clean();
		};

		self::assertSame( '', $render( null ) );
		self::assertSame( '', $render( array( 'label' => '' ) ) );

		$editable       = array(
			'id'                 => 'wh_owner_1',
			'provider_code'      => 'github',
			'label'              => 'Shared org hook',
			'scope'              => 'owner',
			'scope_label'        => 'Owner',
			'target'             => 'acme',
			'can_edit'           => true,
			'file_mods_disabled' => false,
			'config_managed'     => false,
			'edit_url'           => 'https://example.test/edit',
		);
		$editable_xpath = $this->xpath( $render( $editable ) );
		self::assert_xpath_count( 1, $editable_xpath, '//*[@data-ran-booster-repository-webhook-secret]//*[contains(@class,"ran-booster-repository-webhook-management__secret-cue")][normalize-space(.)="Active secret"]' );
		self::assert_xpath_count( 1, $editable_xpath, '//*[@data-ran-booster-repository-webhook-secret]//*[contains(@class,"ran-booster-repository-webhook-management__secret-name")][normalize-space(.)="Shared org hook"]' );
		self::assert_xpath_count( 0, $editable_xpath, '//*[@data-ran-booster-repository-webhook-secret]//strong' );
		self::assert_xpath_count( 1, $editable_xpath, '//a[@href="https://example.test/edit"][@data-modal="webhook"][@data-id="wh_owner_1"][contains(@hx-get,"modal=webhook")][contains(@hx-get,"id=wh_owner_1")][@hx-target="#ran-booster-provider-modal-host"][@hx-select="unset"][@hx-swap="innerHTML"][@hx-sync="#ran-booster-provider-modal-host:replace"][@hx-push-url="false"][contains(@class,"is-minimal")][contains(@class,"is-compact")][not(contains(@class,"is-outline"))]' );

		$ro_xpath = $this->xpath( $render( $editable, true ) );
		self::assert_xpath_count( 1, $ro_xpath, '//button[@type="button"][@disabled][@aria-disabled="true"][contains(@class,"is-minimal")][contains(@class,"is-compact")][not(contains(@class,"is-outline"))][normalize-space(.)="Edit secret"]' );
		self::assert_xpath_count( 0, $ro_xpath, '//a[@data-modal="webhook"]' );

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
		self::assert_xpath_count( 1, $cm_xpath, '//*[@data-ran-booster-repository-webhook-secret]/span[@class="description"][normalize-space(.)="Managed by deployment configuration"]' );
		self::assert_xpath_count( 0, $cm_xpath, '//*[@data-ran-booster-repository-webhook-secret]//a | //*[@data-ran-booster-repository-webhook-secret]//button' );
	}

	public function test_provider_modals_render_host_determining_metadata_shared_fields_and_esc_attr_entities(): void {
		$host_xpath = $this->xpath(
			$this->render_modals(
				array(
					'has_credential_settings' => true,
					'has_webhook_settings'    => false,
					'provider'                => $this->modal_provider(
						array(
							'code'             => 'gl',
							'label'            => 'GitLab',
							'credential_kinds' => array(
								$this->credential_kind( 'pat', 'Personal access token', array( $this->credential_field( 'instance_url', 'Instance URL', 'url', true, 'https://gitlab.example.com', 'Base URL for your GitLab instance.', true ) ) ),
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
		self::assert_xpath_count( 1, $host_xpath, '//div[contains(@class,"ran-booster-credential-config-field")][not(@data-host-determining-kinds)]' );
		self::assert_xpath_count( 1, $host_xpath, '//input[@id="ran-booster-access-config-instance_url"][@type="url"][@required][@value="https://gitlab.two.example"][not(@data-original-value)]' );
		self::assert_xpath_count( 1, $host_xpath, '//select[@id="ran-booster-access-kind"][not(@data-original-kind)]' );
		self::assert_xpath_count( 1, $host_xpath, '//input[@id="ran-booster-access-secret"][@aria-invalid="true"][@autofocus]' );

		$input_json = (string) wp_json_encode(
			array(
				'provider'        => $this->modal_provider(
					array(
						'code'             => 'gl',
						'label'            => 'GitLab',
						'credential_kinds' => array(
							$this->credential_kind( 'self-hosted', 'Self-hosted token', array( $this->credential_field( 'endpoint', 'Instance &quot;URL&quot;', 'url', true, 'https://gitlab.example.com', 'Enter the &quot;self-hosted&quot; <base> URL & \'path\'.', true ) ) ),
							$this->credential_kind( 'cloud', 'Cloud token', array( $this->credential_field( 'endpoint', 'Region &quot;tag&quot;', 'text', false, 'eu-west', 'Use &quot;eu-west&quot; when prompted.', false ) ) ),
						),
						'webhook_scopes'   => array(),
					)
				),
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

		$payload = self::run_wp_escaping_probe( $probe, array( dirname( __DIR__, 2 ), $input_json ) );
		self::assertSame( '&quot;', $payload['esc_attr_preserves_entity'] ?? null );

		$html  = (string) ( $payload['html'] ?? '' );
		$xpath = $this->xpath( $html );
		self::assertStringContainsString( '\\u0026quot;', $html );
		self::assert_xpath_count( 1, $xpath, '//input[@id="ran-booster-access-config-endpoint"][@type="url"][@required][@placeholder="https://gitlab.example.com"]' );

		$decoded = json_decode( self::xpath_element( $xpath, '//div[contains(@class,"ran-booster-credential-config-field")][@data-kind-meta]' )->getAttribute( 'data-kind-meta' ), true, 16, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		self::assertSame( 'Instance &quot;URL&quot; (required)', $decoded['self-hosted']['label'] ?? null );
		self::assertSame( 'About Instance &quot;URL&quot;', $decoded['self-hosted']['help_label'] ?? null );
		self::assertSame( 'Enter the &quot;self-hosted&quot; <base> URL & \'path\'.', $decoded['self-hosted']['description'] ?? null );
		self::assertSame( 'Region &quot;tag&quot;', $decoded['cloud']['label'] ?? null );
		self::assertSame( 'About Region &quot;tag&quot;', $decoded['cloud']['help_label'] ?? null );
		self::assertSame( 'Use &quot;eu-west&quot; when prompted.', $decoded['cloud']['description'] ?? null );
	}

	public function test_access_credential_modal_places_config_and_expiry_help_in_sibling_popovers_without_dangling_describedby(): void {
		$provider = $this->modal_provider(
			array(
				'code'             => 'gh',
				'label'            => 'GitHub',
				'credential_kinds' => array(
					$this->credential_kind(
						'classic',
						'Classic PAT',
						array(
							$this->credential_field( 'owner', 'Account scope', 'text', false, '', '' ),
						)
					),
					$this->credential_kind(
						'fine-grained',
						'Fine-grained PAT',
						array(
							$this->credential_field(
								'owner',
								'Resource owner',
								'text',
								true,
								'octocat',
								'Enter the GitHub username or organization selected as the token resource owner, not an email address.'
							),
						)
					),
				),
				'webhook_scopes'   => array(),
			)
		);

		$active_xpath = $this->xpath(
			$this->render_modals(
				array(
					'has_credential_settings' => true,
					'has_webhook_settings'    => false,
					'provider'                => $provider,
					'credential_form'         => array(
						'open'         => true,
						'kind'         => 'fine-grained',
						'field_errors' => array(
							'expires_on'          => 'Invalid expiry date.',
							'configuration.owner' => 'Enter a resource owner.',
						),
					),
				)
			)
		);

		self::assert_xpath_count( 0, $active_xpath, '//*[@id="ran-booster-expiry-removal-help"] | //*[@id="ran-booster-access-config-owner-help"]' );
		self::assert_xpath_count( 0, $active_xpath, '//label//details[@data-ran-booster-popover] | //p//details[@data-ran-booster-popover] | //span//details[@data-ran-booster-popover]' );
		self::assert_xpath_count( 0, $active_xpath, '//label[@for="ran-booster-access-config-owner"]//input' );
		self::assert_xpath_count( 1, $active_xpath, '//div[contains(@class,"ran-booster-credential-config-field")]/div[contains(@class,"ran-booster-popover-anchor")]/label[@for="ran-booster-access-config-owner"]/span[@data-credential-config-label]' );
		self::assert_xpath_count( 1, $active_xpath, '//div[contains(@class,"ran-booster-credential-config-field")]/div[contains(@class,"ran-booster-popover-anchor")]/details[@data-ran-booster-popover and not(@id) and not(@hidden)]' );
		self::assertSame( 'About Resource owner', self::xpath_text( $active_xpath, '//div[contains(@class,"ran-booster-credential-config-field")]//details[@data-ran-booster-popover]/summary' ) );
		self::assertStringContainsString( 'token resource owner', self::xpath_text( $active_xpath, '//div[contains(@class,"ran-booster-credential-config-field")]//*[@data-ran-booster-popover-content]' ) );
		self::assertSame( 'ran-booster-access-config-owner-error', self::xpath_string( $active_xpath, '//input[@id="ran-booster-access-config-owner"]/@aria-describedby' ) );
		self::assertSame( 'ran-booster-access-expires-on-error', self::xpath_string( $active_xpath, '//input[@id="ran-booster-access-expires-on"]/@aria-describedby' ) );
		self::assert_xpath_count( 1, $active_xpath, '//div[contains(@class,"ran-booster-popover-anchor")][label[@for="ran-booster-access-self-destruct"]]/details[@data-ran-booster-popover and not(@id)]' );
		self::assertSame( 'About expiry and automatic removal', self::xpath_text( $active_xpath, '//div[contains(@class,"ran-booster-popover-anchor")][label[@for="ran-booster-access-self-destruct"]]/details/summary' ) );
		self::assertSame(
			'Sets an expiry reminder in Booster. If automatic removal is checked, Booster stops using the credential and deletes it after that day (UTC) — Booster does not revoke the token from your Git provider. If your Git provider reports an expiry date, you can choose an earlier date, but not a later one.',
			self::xpath_text( $active_xpath, '//div[contains(@class,"ran-booster-popover-anchor")][label[@for="ran-booster-access-self-destruct"]]//*[@data-ran-booster-popover-content]' )
		);
		self::assert_xpath_count( 1, $active_xpath, '//div[contains(@class,"ran-booster-popover-anchor")][label[@for="ran-booster-access-self-destruct"]]//*[@data-ran-booster-popover-content]/p/em' );
		self::assertSame(
			'not',
			self::xpath_text( $active_xpath, '//div[contains(@class,"ran-booster-popover-anchor")][label[@for="ran-booster-access-self-destruct"]]//*[@data-ran-booster-popover-content]/p/em' )
		);
		self::assert_xpath_count( 1, $active_xpath, '//input[@id="ran-booster-access-self-destruct"][not(@aria-describedby)]' );

		$empty_xpath = $this->xpath(
			$this->render_modals(
				array(
					'has_credential_settings' => true,
					'has_webhook_settings'    => false,
					'provider'                => $provider,
					'credential_form'         => array(
						'open' => true,
						'kind' => 'classic',
					),
				)
			)
		);
		self::assert_xpath_count( 1, $empty_xpath, '//div[contains(@class,"ran-booster-credential-config-field")]/div[contains(@class,"ran-booster-popover-anchor")]/details[contains(@class,"ran-booster-popover") and @hidden and not(@data-ran-booster-popover)]' );
		self::assert_xpath_count( 1, $empty_xpath, '//input[@id="ran-booster-access-config-owner"][not(@aria-describedby)]' );
		self::assert_xpath_count( 1, $empty_xpath, '//input[@id="ran-booster-access-expires-on"][not(@aria-describedby)]' );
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
						'webhook_scopes'              => array( self::webhook_scope_fixture( 'repository', array( 'requires_managed_target' => true ) ) ),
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

		foreach ( array( $modal_html, $manual_html ) as $rendered ) {
			if ( $expect_format_attr ) {
				self::assertStringContainsString( 'data-ran-booster-secret-format="standard-webhooks"', $rendered );
			} else {
				self::assertStringNotContainsString( 'data-ran-booster-secret-format', $rendered );
			}
			self::assertStringContainsString( 'data-generated-message="' . $expected_generated_message . '"', $rendered );
		}
	}

	/**
	 * @param list<array<string, mixed>> $fields
	 * @return array<string, mixed>
	 */
	private function credential_kind( string $code, string $label, array $fields = array() ): array {
		return array(
			'code'               => $code,
			'label'              => $label,
			'secret_label'       => $label,
			'secret_placeholder' => '',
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
	private function modal_provider( array $overrides = array() ): array {
		return array_merge(
			array(
				'code'             => 'gh',
				'label'            => 'GitHub',
				'credential_kinds' => array(),
				'webhook_scopes'   => array( self::webhook_scope_fixture( 'repository', array( 'description' => '' ) ) ),
				'capabilities'     => array(
					'credentials' => false,
					'webhooks'    => true,
				),
			),
			$overrides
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
			'provider_modal_fragment'        => is_string( $vars['provider_modal_fragment'] ?? null ) ? $vars['provider_modal_fragment'] : null,
			'provider_modal_target'          => is_array( $vars['provider_modal_target'] ?? null ) ? $vars['provider_modal_target'] : null,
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

		return $this->render_provider(
			$provider,
			'repositories',
			array_merge(
				array(
					'managed_webhook_repositories' => array(
						'available'    => true,
						'owners'       => array( 'acme' ),
						'repositories' => array( array( 'target' => 'acme/plugin' ) ),
					),
					'webhook_setup'                => array( 'event' => 'Just the push event' ),
				),
				$input
			),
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
		$metadata = new ProviderMetadata(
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
		$provider = new class( $metadata ) extends StubRepositoryProvider implements WebhookNormalizer {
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
		$plugins  = self::createConfiguredStub( PluginRepository::class, array( 'all_deployment_plugins' => array() ) );
		$themes   = self::createConfiguredStub( ThemeRepository::class, array( 'all_deployment_themes' => array() ) );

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
			$controller->manage_credential_profiles(
				array_merge(
					array(
						'action'   => 'save-webhook-profile',
						'provider' => 'gh',
					),
					$request
				)
			);
		} finally {
			if ( null === $previous_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $previous_method;
			}
		}
	}
}
