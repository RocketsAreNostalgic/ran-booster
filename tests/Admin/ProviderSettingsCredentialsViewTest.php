<?php
/**
 * View contract tests for Provider Settings credential, public lookup, and signing secret panels.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Admin\AdminRoutes;

/** Contracts for Provider Settings credential, public lookup, and signing secret views. */
final class ProviderSettingsCredentialsViewTest extends TroubleshootingViewTestCase {

	use ProviderViewFixturesTrait;

	private const array TOKEN_KIND = array(
		'code'               => 'token',
		'label'              => 'Token',
		'secret_label'       => 'Token',
		'secret_placeholder' => '',
		'fields'             => array(),
	);

	#[DataProvider( 'credential_search_case_provider' )]
	public function test_credential_search_matches_the_full_kind_name_behind_the_short_label( string $search, int $expected ): void {
		$data = $this->provider_view_data(
			array(
				'provider'            => array(
					'code'             => 'gh',
					'label'            => 'GitHub',
					'credential_kinds' => array(
						array(
							'code'        => 'pat',
							'label'       => 'Personal access token (classic)',
							'short_label' => 'Classic PAT',
							'fields'      => array(),
						),
					),
				),
				'provider_view'       => 'credentials',
				'credential_profiles' => array( self::credential_profile_fixture( 'deploy', 'Deploy', 'pat' ) ),
				'provider_list_state' => self::default_list_state( array( 'search' => $search ) ),
			)
		);

		self::assertIsArray( $data['credential_list'] );
		self::assertSame( $expected, $data['credential_list']['total'], $search );
		if ( 1 === $expected ) {
			self::assertSame( 'Classic PAT', $data['credential_list']['rows'][0]['kind_label'] ?? null );
		}
	}

	/** @return iterable<string, array{0: string, 1: int}> */
	public static function credential_search_case_provider(): iterable {
		yield 'full kind label' => array( 'personal access token', 1 );
		yield 'short kind label' => array( 'classic pat', 1 );
		yield 'unrelated search' => array( 'unrelated', 0 );
	}

	public function test_credentials_list_and_overview_escape_ids_omit_secret_values_and_guard_usage_delete(): void {
		$profile_canary                              = '<img src=x onerror=alert(1)>';
		$overview_provider                           = $this->provider( credential_kinds: array( self::TOKEN_KIND ) );
		$overview_provider['capabilities']['browse'] = true;
		$overview_html                               = $this->render_provider(
			$overview_provider,
			input: array(
				'credential_profiles' => array( self::credential_profile_fixture( $profile_canary, 'Fixture profile', constant: true ) ),
				'secrets_path'        => '/safe/path',
			)
		);
		self::assert_omits_all( $overview_html, array( $profile_canary, '&lt;img src=x onerror=alert(1)&gt;', '/safe/path' ) );
		self::assertStringContainsString( '<h3 id="ran-booster-access-tokens-heading" class="ran-booster-section__title"><span class="ran-booster-inline-label">' . \RAN\Admin\Component\AdminIcon::markup( 'key', 'ran-booster-icon--muted', 16 ) . '<span>Repository access</span></span></h3>', $overview_html );

		$lookup_html = $this->render_view_data(
			array(
				'provider'              => $this->provider(),
				'credential_profiles'   => array(),
				'public_lookup_profile' => array(
					'configured_id' => '',
					'stale'         => false,
				),
			),
			'provider-public-lookup-profile.php'
		);
		self::assert_xpath_count( 1, $this->xpath( $lookup_html ), '//form[contains(@class,"ran-booster-public-lookup-profile__form") and @hx-target="#ran-booster-public-lookup-profile-region"]' );

		$secret_canary = 'ghp_secret_canary_never_render_9876543210';
		$credential_id = 'cred_a1b2c3d4e5f6g7h8i9j0k1l2';
		$html          = $this->render_provider(
			$this->provider( credential_kinds: array( self::TOKEN_KIND ) ),
			input: array(
				'credential_profiles' => array(
					self::credential_profile_fixture( $credential_id, 'Deploy PAT', overrides: array( 'secret' => $secret_canary ) ),
					self::credential_profile_fixture( 'cred_<script>alert(1)</script>', 'Escaped "Label"', overrides: array( 'secret' => $secret_canary ) ),
					self::credential_profile_fixture(
						'unverified_usage',
						'Unverified usage',
						usage: array(
							'available' => false,
							'total'     => null,
							'packages'  => array(),
						)
					),
				),
				'provider_view'       => 'credentials',
			)
		);
		$xpath         = $this->xpath( $html );

		self::assert_xpath_count( 0, $xpath, '//table[contains(@class,"ran-booster-provider-management-table--access")]/tbody/tr[1]/td[1]//code[@data-copy-value]' );
		self::assert_xpath_count( 3, $xpath, '//table[contains(@class,"ran-booster-provider-management-table--access")]//details[summary[normalize-space(.)="Credential details"]]//code[@data-copy-value]' );
		self::assert_xpath_count( 0, $xpath, '//form[@id="ran-booster-delete-access-profile-form"]' );
		self::assert_xpath_count( 1, $xpath, '//*[@id="ran-booster-provider-profile-region"][@data-ran-booster-provider-modal-url]' );
		self::assert_xpath_count( 1, $xpath, '//*[@id="ran-booster-provider-modal-host"][@hidden]' );
		self::assert_xpath_count( 1, $xpath, '//button[@disabled and contains(@class,"ran-booster-open-delete-credential-modal") and not(@aria-haspopup) and not(@aria-controls)]' );
		self::assert_contains_all(
			$html,
			array(
				'<code data-copy-value>' . $credential_id . '</code>',
				'<code data-copy-value>cred_&lt;script&gt;alert(1)&lt;/script&gt;</code>',
				'aria-label="Copy credential ID for Escaped &quot;Label&quot;"',
				'Usage unavailable',
				'disabled="disabled"',
			)
		);
		self::assert_omits_all( $html, array( '<script>alert(1)</script>', $secret_canary ) );
	}

	#[DataProvider( 'unsupported_capability_case_provider' )]
	public function test_provider_settings_omits_unsupported_controls_and_never_leaks_secrets_path( bool $webhooks, bool $include_scopes ): void {
		$provider                             = $this->provider();
		$provider['capabilities']['webhooks'] = $webhooks;
		$provider['webhook_scopes']           = $include_scopes ? $this->webhook_scopes() : array();

		$html = $this->render_provider( $provider, input: array( 'secrets_path' => '/safe/path' ) );
		self::assert_omits_all( $html, array( 'id="ran-booster-access-tokens-heading"', 'data-credential-modal="access"', 'id="ran-booster-webhook-secrets-heading"', 'data-credential-modal="webhook"', '/safe/path' ) );

		if ( ! $webhooks && ! $include_scopes ) {
			$empty_html = $this->render_provider(
				$provider,
				input: array( 'secrets_path' => '/safe/path' ),
				overrides: array(
					'has_webhook_settings'             => false,
					'repository_integration_available' => false,
					'public_lookup_profile'            => null,
				)
			);
			self::assertStringNotContainsString( 'data-ran-booster-card="provider"', $empty_html );
		}
	}

	/** @return iterable<string, array{0: bool, 1: bool}> */
	public static function unsupported_capability_case_provider(): iterable {
		yield 'neither' => array( false, false );
		yield 'capability-only' => array( true, false );
		yield 'scopes-only' => array( false, true );
	}

	#[DataProvider( 'credential_result_notice_case_provider' )]
	public function test_credential_result_notice_keeps_the_permanent_status_label_outside_its_message( ?string $error, ?string $message ): void {
		$html   = $this->render_view_data(
			array(
				'credential_health_id'          => 'fixture',
				'credential_health_label'       => 'Retained status label',
				'credential_validation_error'   => $error,
				'credential_validation_message' => $message,
			),
			'provider-credential-health.php'
		);
		$xpath  = $this->xpath( $html );
		$region = self::xpath_element( $xpath, '//*[@data-ran-booster-admin-mutation-error]' );
		self::assertSame( '-1', $region->getAttribute( 'tabindex' ) );
		self::assertStringNotContainsString( 'Retained status label', $html );

		$notice = self::xpath_element( $xpath, './div[@data-ran-booster-ui-notice]', $region );
		self::assertSame( null !== $error ? 'error' : 'success', $notice->getAttribute( 'data-ran-booster-ui-notice-intent' ) );
		self::assertSame( null === $error && null === $message, $notice->hasAttribute( 'hidden' ) );
		self::assertSame( $error ?? $message ?? '', self::xpath_text( $xpath, '.', $notice ) );
	}

	/** @return iterable<string, array{0: ?string, 1: ?string}> */
	public static function credential_result_notice_case_provider(): iterable {
		yield 'empty' => array( null, null );
		yield 'error' => array( 'Validation failed', null );
		yield 'success' => array( null, 'Validation complete' );
	}

	public function test_unavailable_storage_shows_pathless_recovery_and_keeps_constant_validate_only(): void {
		$overview_html = $this->render_provider(
			$this->provider( webhooks: true, credential_kinds: array( self::TOKEN_KIND ) ),
			'push-to-deploy',
			array(
				'secrets_path'                 => '/absolute/path-secret-canary',
				'secrets_storage_unavailable'  => true,
				'webhook_assistance_readiness' => self::webhook_readiness_fixture(
					'blocked',
					'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
					array( 'secrets_storage_unavailable' )
				),
			)
		);
		self::assert_xpath_count( 1, $this->xpath( $overview_html ), '//*[@data-ran-booster-provider-storage-notice][@data-ran-booster-ui-notice-intent="error"]' );
		self::assert_contains_all( $overview_html, array( 'data-ran-booster-assistance-site-notice', 'Saved credentials are unavailable.', 'page=ran-booster-settings#ran-booster-storage' ) );
		self::assert_omits_all( $overview_html, array( 'Restore the matching sidecar', 'data-credential-modal=', '/absolute/path-secret-canary' ) );

		$creds_html = $this->render_provider(
			$this->provider( credentials: true, credential_kinds: array( self::TOKEN_KIND ) ),
			input: array(
				'credential_profiles'         => array( self::credential_profile_fixture( 'constant', 'Deployment configuration (RAN_BOOSTER_GH_TOKEN)', constant: true ) ),
				'secrets_storage_unavailable' => true,
				'provider_view'               => 'credentials',
			)
		);
		self::assert_contains_all( $creds_html, array( 'data-ran-booster-provider-storage-notice', 'Deployment configuration (RAN_BOOSTER_GH_TOKEN)', 'value="validate-access-profile"', '>Validate</button>' ) );
		self::assert_omits_all( $creds_html, array( 'Add credential', '>Edit<', '>Delete<', 'Swap consumers', 'data-credential-modal=' ) );
	}

	public function test_validation_feedback_is_scoped_to_matching_row_and_provider_and_escapes_html(): void {
		$view_data = $this->project_provider_view(
			$this->provider( credentials: true, credential_kinds: array( self::TOKEN_KIND ) ),
			input: array(
				'credential_profiles'            => array(
					self::credential_profile_fixture(
						'profile_one',
						'profile_one',
						usage: array(
							'available' => true,
							'total'     => 2,
							'packages'  => array(
								array(
									'type'         => 'plugin',
									'identifier'   => 'private/plugin.php',
									'display_name' => 'Private Plugin',
									'installed'    => true,
									'edit_url'     => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&plugin=private%2Fplugin.php',
								),
							),
						),
						expiry_status: array( 'badge_label' => 'Expiry unknown' ),
						overrides: array( 'public_lookup_default' => true )
					),
					self::credential_profile_fixture( 'profile_two', 'profile_two', expiry_status: array( 'badge_label' => 'Expiry unknown' ) ),
				),
				'provider_view'                  => 'credentials',
				'credential_validation_feedback' => array(
					'provider' => 'fixture',
					'id'       => 'profile_one',
					'message'  => null,
					'error'    => 'Rejected <unsafe>',
				),
			)
		);

		$html  = $this->render_view_data( $view_data );
		$xpath = $this->xpath( $html );
		self::assert_xpath_count( 1, $xpath, '//tbody/tr[@class="ran-booster-provider-management-table__result"][not(@hidden)]//*[@id="ran-booster-credential-validation-error-profile_one"]' );
		self::assert_xpath_count( 1, $xpath, '//tbody/tr[@class="ran-booster-provider-management-table__result"][@hidden]//*[@id="ran-booster-credential-validation-error-profile_two"]' );
		self::assert_xpath_count( 1, $xpath, '//form[@data-ran-booster-credential-validation and @hx-target="#ran-booster-credential-validation-error-profile_one"]' );
		self::assert_xpath_count( 1, $xpath, '//a[contains(@class,"ran-booster-open-delete-credential-modal") and @data-id="profile_one" and @data-usage-total="2" and @data-usage-template="ran-booster-delete-credential-usage-0" and @data-public-lookup-default="1"]' );
		self::assert_xpath_count( 1, $xpath, '//template[@id="ran-booster-delete-credential-usage-0"]//a[normalize-space(.)="Private Plugin"]' );
		self::assertSame( 'Expiry unknown', self::xpath_text( $xpath, '//*[@id="ran-booster-credential-health-profile_one"]' ) );
		self::assertStringNotContainsString( 'Rejected', self::xpath_text( $xpath, '//*[@id="ran-booster-credential-validation-error-profile_two"]' ) );
		self::assertSame( 1, substr_count( $html, 'Rejected &lt;unsafe&gt;' ) );

		$view_data['credential_validation_feedback'] = array(
			'provider' => 'fixture',
			'id'       => 'profile_one',
			'message'  => 'Validation succeeded.',
			'error'    => null,
		);
		self::assertSame( 1, substr_count( $this->render_view_data( $view_data ), 'Validation succeeded.' ) );

		$view_data['credential_validation_feedback']['provider'] = 'another-provider';
		self::assertStringNotContainsString( 'Validation succeeded.', $this->render_view_data( $view_data ) );
	}

	public function test_webhook_secret_management_enforces_routes_lengths_provider_neutrality_and_path_redaction(): void {
		$html = $this->render_provider(
			$this->provider( 'bb', 'Bitbucket', webhooks: true ),
			input: array(
				'webhook_profiles'             => array(
					self::webhook_profile_fixture(
						'workspace-hook',
						'Workspace hook',
						'owner',
						'workspace',
						usage: array(
							'available'    => true,
							'total'        => 2,
							'repositories' => array( 'workspace/one', 'workspace/two' ),
						)
					),
					self::webhook_profile_fixture(
						'repository-hook',
						'Repository hook',
						'repository',
						'workspace/one',
						usage: array(
							'available'    => true,
							'total'        => 1,
							'repositories' => array( 'workspace/one' ),
						)
					),
				),
				'managed_webhook_repositories' => array(
					'available'    => true,
					'owners'       => array( 'workspace', 'other-workspace' ),
					'repositories' => array(
						array( 'target' => 'workspace/one' ),
						array( 'target' => 'workspace/two' ),
					),
				),
				'secrets_path'                 => '/private/secrets-path-canary',
				'provider_view'                => 'signing-secrets',
			)
		);

		preg_match_all( '/[?&;](?:amp;)?view=([a-z-]+)|name="view" value="([a-z-]+)"/', $html, $emitted, PREG_SET_ORDER );
		self::assertNotEmpty( $emitted );
		foreach ( $emitted as $match ) {
			self::assertContains( '' !== ( $match[1] ?? '' ) ? $match[1] : ( $match[2] ?? '' ), AdminRoutes::PROVIDER_VIEWS );
		}

		self::assert_xpath_count( 0, $this->xpath( $html ), '//input[@data-webhook-secret-input]' );
		self::assert_contains_all(
			$html,
			array(
				'Manage the webhook secrets that verify Bitbucket webhook deliveries.',
				'Repository (no longer offered)',
				'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:delete-webhook-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"',
				'data-ran-booster-provider-modal-url=',
			)
		);
		self::assert_omits_all( $html, array( 'GitHub', '/private/secrets-path-canary' ) );

		// No-JS fallback `?add_webhook_secret=1` still renders the inline webhook secret editor with length bounds and configured targets.
		$_GET = array( 'add_webhook_secret' => '1' );
		try {
			$inline_html = $this->render_provider(
				$this->provider( 'bb', 'Bitbucket', webhooks: true ),
				input: array(
					'webhook_profiles'             => array(
						self::webhook_profile_fixture( 'workspace-hook', 'Workspace webhooks', 'owner', 'workspace' ),
					),
					'managed_webhook_repositories' => array(
						'available'    => true,
						'owners'       => array( 'workspace', 'other-workspace' ),
						'repositories' => array(),
					),
					'secrets_path'                 => '/private/secrets-path-canary',
					'provider_view'                => 'signing-secrets',
				)
			);
		} finally {
			$_GET = array();
		}
		self::assert_xpath_count( 1, $this->xpath( $inline_html ), '//input[@data-webhook-secret-input and @minlength="32" and @maxlength="512"]' );
		self::assert_contains_all(
			$inline_html,
			array(
				'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:save-webhook-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"',
				'value="workspace" data-webhook-profile-id="workspace-hook" disabled="disabled">workspace — already configured</option>',
				'<option value="other-workspace">other-workspace</option>',
			)
		);
		self::assert_omits_all( $inline_html, array( 'GitHub', '/private/secrets-path-canary' ) );
	}

	#[DataProvider( 'empty_management_list_case_provider' )]
	public function test_empty_credential_and_secret_lists_retain_controls_and_add_actions( string $provider_view, string $empty_copy, string $filtered_copy, string $add_button ): void {
		$view_data = $this->project_provider_view(
			$this->provider( webhooks: true, credentials: true, credential_kinds: array( self::TOKEN_KIND ) ),
			input: array( 'provider_view' => $provider_view )
		);
		$html      = $this->render_view_data( $view_data );

		self::assert_contains_all( $html, array( '<tbody class="ran-booster-provider-management-table__empty">', $empty_copy, $add_button ) );
		self::assert_omits_all( $html, array( 'No credentials match the current filters.', 'No webhook secrets match the current filters.' ) );

		$view_data['provider_list_state']['search'] = 'missing-token';
		self::assertStringContainsString( $filtered_copy, $this->render_view_data( $view_data ) );
	}

	/** @return iterable<string, array{0: string, 1: string, 2: string, 3: string}> */
	public static function empty_management_list_case_provider(): iterable {
		yield 'credentials' => array(
			'credentials',
			'No credentials are saved for this Git provider. An expired credential with automatic removal enabled is deleted automatically; use Add credential to save a replacement.',
			'No credentials match the current filters.',
			'>Add credential</a>',
		);
		yield 'signing-secrets' => array(
			'signing-secrets',
			'No webhook secrets are saved for this Git provider. Use Add webhook secret to save one.',
			'No webhook secrets match the current filters.',
			'>Add webhook secret</a>',
		);
	}

	public function test_signing_secrets_view_explains_unsupported_provider_with_docs_link(): void {
		$html = $this->render_provider(
			$this->provider( label: 'Example Git' ),
			input: array( 'provider_view' => 'signing-secrets' ),
			overrides: array(
				'provider_has_webhook_settings' => false,
				'has_webhook_settings'          => false,
			)
		);
		self::assert_contains_all( $html, array( 'data-ran-booster-webhook-settings-unsupported', 'Example Git does not support webhook secrets in Booster.', 'tab=documentation#ran-booster-push-to-deploy' ) );

		$storage_blocked_html = $this->render_provider(
			$this->provider( label: 'GitHub', webhooks: true ),
			input: array(
				'provider_view'               => 'signing-secrets',
				'secrets_storage_unavailable' => true,
			),
			overrides: array(
				'storage_unavailable'           => true,
				'provider_has_webhook_settings' => true,
				'has_webhook_settings'          => false,
			)
		);
		self::assertStringContainsString( 'data-ran-booster-provider-storage-notice', $storage_blocked_html );
		self::assert_omits_all( $storage_blocked_html, array( 'data-ran-booster-webhook-settings-unsupported', 'does not support webhook secrets in Booster.' ) );
	}
}
