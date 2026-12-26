<?php
/**
 * View contract tests for Provider Settings credential, public lookup, and signing secret panels.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMElement;
use DOMNodeList;
use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Admin\AdminRoutes;
use RAN\Admin\Component\ButtonClasses;

/** Contracts for Provider Settings credential, public lookup, and signing secret views. */
final class ProviderSettingsCredentialsViewTest extends TroubleshootingViewTestCase {

	private const array TOKEN_KIND  = array(
		'code'               => 'token',
		'label'              => 'Token',
		'secret_label'       => 'Token',
		'secret_placeholder' => '',
		'fields'             => array(),
	);
	private const array EMPTY_USAGE = array(
		'available' => true,
		'total'     => 0,
		'packages'  => array(),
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
				'credential_profiles' => array(
					array(
						'id'         => 'deploy',
						'label'      => 'Deploy',
						'kind'       => 'pat',
						'configured' => true,
					),
				),
				'provider_list_state' => array(
					'search'   => $search,
					'kind'     => '',
					'scope'    => '',
					'status'   => '',
					'orderby'  => 'name',
					'order'    => 'asc',
					'paged'    => 1,
					'per_page' => 20,
				),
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

	public function test_provider_settings_omits_profile_id_from_routine_display(): void {
		$profile_canary                     = '<img src=x onerror=alert(1)>';
		$provider                           = $this->provider(
			credential_kinds: array(
				array_merge(
					self::TOKEN_KIND,
					array(
						'code'         => 'fixture',
						'label'        => 'Fixture credential',
						'secret_label' => 'Secret',
					)
				),
			)
		);
		$provider['capabilities']['browse'] = true;

		$html = $this->render_provider(
			$provider,
			input: array(
				'credential_profiles' => array(
					array(
						'id'            => $profile_canary,
						'label'         => 'Fixture profile',
						'kind'          => 'fixture',
						'configuration' => array(),
						'configured'    => true,
						'source'        => 'constant',
						'editable'      => false,
					),
				),
				'secrets_path'        => 'Deployment configuration',
			)
		);

		self::assert_omits_all( $html, array( $profile_canary, '&lt;img src=x onerror=alert(1)&gt;' ) );
	}

	public function test_public_lookup_form_targets_its_mutation_region(): void {
		$html = $this->render_view_data(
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

		self::assertSame( 1.0, $this->xpath( $html )->evaluate( 'count(//form[contains(@class,"ran-booster-public-lookup-profile__form") and @hx-target="#ran-booster-public-lookup-profile-region"])' ) );
	}

	public function test_credentials_list_displays_escaped_selectable_id_without_secret_values(): void {
		$secret_canary = 'ghp_secret_canary_never_render_9876543210';
		$credential_id = 'cred_a1b2c3d4e5f6g7h8i9j0k1l2';
		$html          = $this->render_provider(
			$this->provider( credential_kinds: array( self::TOKEN_KIND ) ),
			input: array(
				'credential_profiles' => array(
					self::credential_profile( $credential_id, 'Deploy PAT', array( 'secret' => $secret_canary ) ),
					self::credential_profile( 'cred_<script>alert(1)</script>', 'Escaped "Label"', array( 'secret' => $secret_canary ) ),
				),
				'provider_view'       => 'credentials',
			)
		);
		$xpath         = $this->xpath( $html );

		self::assertSame( 0.0, $xpath->evaluate( 'count(//table[contains(@class,"ran-booster-provider-management-table--access")]/tbody/tr[1]/td[1]//code[@data-copy-value])' ), 'Credential ID must live in the row disclosure rather than column 1.' );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//table[contains(@class,"ran-booster-provider-management-table--access")]/tbody/tr[@class="ran-booster-provider-management-table__details"]/td[@colspan="6"][@class="ran-booster-provider-management-table__details-cell"]/div[@data-ran-booster-ui-disclosure="credential-details"][@data-ran-booster-ui-disclosure-density="compact"]/details[@data-ran-booster-ui-disclosure-fallback][@class="ran-booster-disclosure"][summary[normalize-space(.)="Credential details"]]/div[@data-ran-booster-ui-disclosure-content][@class="ran-booster-disclosure__body"]/dl[@class="ran-booster-repository-detail__facts"]/div[dt[normalize-space(.)="Credential ID"]]/dd)' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//table[contains(@class,"ran-booster-provider-management-table--access")]/tbody/tr[1]/td[4]//*[@data-ran-booster-badge][normalize-space(.)="Not used"])' ), 'Unused credentials render Not used as a neutral status badge matching Webhook secrets.' );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//table[contains(@class,"ran-booster-provider-management-table--access")]//a[contains(@class,"ran-booster-open-delete-credential-modal") and contains(@class,"is-outline") and contains(@class,"ran-booster-button--danger") and not(contains(@class,"is-solid"))])' ), 'Table-row Delete actions use danger outline rather than solid.' );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//a[@data-modal="access" and contains(@href,"add_credential=1") and contains(@class,"ran-wp-ui-reset-a") and not(contains(@class,"ran-wp-ui-reset-button"))])' ), 'Add credential anchor uses anchor reset classes.' );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@class="ran-booster-data-table-wrap"][@role="region"][@tabindex="0"][@aria-label="Credentials"])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//table[contains(@class,"ran-booster-provider-management-table--access")]//a[contains(@class,"ran-booster-open-delete-credential-modal") and @data-usage-total="0"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[@id="ran-booster-delete-access-profile-form" and @hx-select="#ran-booster-provider-profile-region"])' ) );
		self::assert_contains_all( $html, array( '<code data-copy-value>' . $credential_id . '</code>', 'aria-label="Copy credential ID for Deploy PAT"', '<code data-copy-value>cred_&lt;script&gt;alert(1)&lt;/script&gt;</code>', 'aria-label="Copy credential ID for Escaped &quot;Label&quot;"' ) );
		self::assert_omits_all( $html, array( '<span class="screen-reader-text">Credential ID: </span>', '<script>alert(1)</script>', $secret_canary ) );
	}

	public function test_provider_settings_omits_unsupported_credential_and_webhook_controls(): void {
		$html = $this->render_provider( $this->provider(), input: array( 'secrets_path' => '/safe/path' ) );

		self::assert_contains_all( $html, array( 'ran-booster-provider__header', 'Repository access, integrations and connected packages.' ) );
		self::assert_omits_all( $html, array( '>Repository provider</p>', 'Manage repository access, integrations and the packages connected to this site.', 'id="ran-booster-access-tokens-heading"', '>Add credential</button>', 'data-credential-modal="access"', 'id="ran-booster-webhook-secrets-heading"', '>Add webhook secret</button>', 'data-credential-modal="webhook"', 'ran-booster-secrets-location', '/safe/path' ) );

		$empty_html = $this->render_provider(
			$this->provider(),
			input: array( 'secrets_path' => '/safe/path' ),
			overrides: array(
				'has_webhook_settings'             => false,
				'repository_integration_available' => false,
				'public_lookup_profile'            => null,
			)
		);
		self::assertStringNotContainsString( 'data-ran-booster-card="provider"', $empty_html );
	}

	#[DataProvider( 'partial_webhook_capability_case_provider' )]
	public function test_provider_settings_requires_both_webhook_capability_and_scopes( bool $webhooks, bool $include_scopes ): void {
		$provider                             = $this->provider();
		$provider['capabilities']['webhooks'] = $webhooks;
		$provider['webhook_scopes']           = $include_scopes ? $this->webhook_scopes() : array();

		$html = $this->render_provider( $provider, input: array( 'secrets_path' => '/safe/path' ) );

		self::assert_omits_all( $html, array( 'id="ran-booster-webhook-secrets-heading"', 'data-credential-modal="webhook"' ) );
	}

	/** @return iterable<string, array{0: bool, 1: bool}> */
	public static function partial_webhook_capability_case_provider(): iterable {
		yield 'capability-only' => array( true, false );
		yield 'scopes-only' => array( false, true );
	}

	#[DataProvider( 'credential_result_notice_case_provider' )]
	public function test_credential_result_notice_keeps_the_permanent_status_label_outside_its_message( ?string $error, ?string $message ): void {
		$html    = $this->render_view_data(
			array(
				'credential_health_id'          => 'fixture',
				'credential_health_label'       => 'Retained status label',
				'credential_validation_error'   => $error,
				'credential_validation_message' => $message,
			),
			'provider-credential-health.php'
		);
		$xpath   = $this->xpath( $html );
		$regions = $xpath->query( '//*[@data-ran-booster-admin-mutation-error]' );
		self::assertNotFalse( $regions );
		self::assertCount( 1, $regions );
		$region = $regions->item( 0 );
		self::assertInstanceOf( DOMElement::class, $region );
		self::assertFalse( $region->hasAttribute( 'data-ran-booster-ui-notice' ) );
		self::assertSame( '-1', $region->getAttribute( 'tabindex' ) );
		// The short Health label lives in its own cell, not in the result row.
		self::assertSame( 0.0, $xpath->evaluate( 'count(./span)', $region ) );
		self::assertStringNotContainsString( 'Retained status label', $html );
		$delivery_notices = $xpath->query( './div[@data-ran-booster-ui-notice]', $region );
		self::assertNotFalse( $delivery_notices );
		self::assertCount( 1, $delivery_notices );
		$notice = $delivery_notices->item( 0 );
		self::assertInstanceOf( DOMElement::class, $notice );
		self::assertSame( null !== $error ? 'error' : 'success', $notice->getAttribute( 'data-ran-booster-ui-notice-intent' ) );
		self::assertSame( null === $error && null === $message, $notice->hasAttribute( 'hidden' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(./div[@data-ran-booster-ui-notice-content]/p[@data-ran-booster-credential-result])', $notice ) );
		$text = $xpath->evaluate( 'string(.)', $notice );
		self::assertIsString( $text );
		self::assertSame( $error ?? $message ?? '', trim( $text ) );
	}

	/** @return iterable<string, array{0: ?string, 1: ?string}> */
	public static function credential_result_notice_case_provider(): iterable {
		yield 'empty' => array( null, null );
		yield 'error' => array( 'Validation failed', null );
		yield 'success' => array( null, 'Validation complete' );
	}

	public function test_provider_settings_shows_only_pathless_recovery_guidance_when_storage_is_unavailable(): void {
		$html = $this->render_provider(
			$this->provider( webhooks: true, credential_kinds: array( self::TOKEN_KIND ) ),
			'push-to-deploy',
			array(
				'secrets_path'                 => '/absolute/path-secret-canary',
				'secrets_storage_unavailable'  => true,
				'webhook_assistance_readiness' => array(
					'site'         => array(
						'status'       => 'blocked',
						'reason_codes' => array( 'secrets_storage_unavailable' ),
						'callback_url' => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
					),
					'repositories' => array(),
				),
			)
		);

		self::assert_contains_all( $html, array( 'data-ran-booster-provider-storage-notice', 'data-ran-booster-assistance-site-notice', 'notice-error', 'Webhook setup is paused while <a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">secure credential storage</a> is unavailable', 'Saved credentials are unavailable.', 'page=ran-booster-settings#ran-booster-storage', 'Review Secure credential storage in Settings' ) );
		self::assertMatchesRegularExpression( '~<div class="notice notice-error inline ran-booster-provider__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-provider-storage-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error">\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>Saved credentials are unavailable\.</p>\s*</div>\s*<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>\s*<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="[^"]*page=ran-booster-settings#ran-booster-storage">Review Secure credential storage in Settings</a>\s*</div>\s*<svg class="ran-wp-ui-notice__icon"[^>]*>(?:<path [^>]*></path>)+</svg>\s*</div>~', $html );
		self::assert_omits_all( $html, array( '<strong>Saved credentials are unavailable.</strong>', 'Restore the matching sidecar', '+ Add credential', '+ Add webhook secret', 'data-credential-modal=', '/absolute/path-secret-canary' ) );
	}

	public function test_provider_credentials_view_renders_constant_profile_and_validate_while_storage_is_unavailable(): void {
		$html = $this->render_provider(
			$this->provider(
				credentials: true,
				credential_kinds: array(
					array_merge(
						self::TOKEN_KIND,
						array(
							'code'        => 'classic',
							'label'       => 'Classic PAT',
							'short_label' => 'Classic',
						)
					),
				)
			),
			input: array(
				'credential_profiles'         => array(
					self::credential_profile(
						'constant',
						'Deployment configuration (RAN_BOOSTER_GH_TOKEN)',
						array(
							'kind'      => 'classic',
							'source'    => 'constant',
							'immutable' => true,
							'editable'  => false,
						)
					),
				),
				'secrets_storage_unavailable' => true,
				'provider_view'               => 'credentials',
			)
		);

		self::assert_contains_all( $html, array( 'data-ran-booster-provider-storage-notice', 'Saved credentials are unavailable.', 'Deployment configuration (RAN_BOOSTER_GH_TOKEN)', 'Managed by deployment configuration', 'value="validate-access-profile"', '>Validate</button>' ) );
		self::assert_omits_all( $html, array( 'Add credential', '>Edit<', '>Delete<', 'Swap consumers', 'data-credential-modal=' ) );
	}

	public function test_validation_feedback_is_scoped_to_the_credential_health_cell(): void {
		$view_data = $this->project_provider_view(
			$this->provider( credentials: true, credential_kinds: array( self::TOKEN_KIND ) ),
			input: array(
				'credential_profiles'            => array(
					self::credential_profile(
						'profile_one',
						'profile_one',
						array(
							'expiry_status'         => array( 'badge_label' => 'Expiry unknown' ),
							'public_lookup_default' => true,
							'usage'                 => array(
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
						)
					),
					self::credential_profile( 'profile_two', 'profile_two', array( 'expiry_status' => array( 'badge_label' => 'Expiry unknown' ) ) ),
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
		foreach ( array(
			'//*[@id="ran-booster-credential-validation-error-profile_one"]',
			'//*[@id="ran-booster-credential-validation-error-profile_two"]',
			'//tbody/tr[@class="ran-booster-provider-management-table__result"][not(@hidden)]/td[@colspan="6"][@class="ran-booster-provider-management-table__result-cell"]/*[@id="ran-booster-credential-validation-error-profile_one"]',
			'//tbody/tr[@class="ran-booster-provider-management-table__result"][@hidden]/td/*[@id="ran-booster-credential-validation-error-profile_two"]',
			'//td[@data-label="Health"]/span[@id="ran-booster-credential-health-profile_one"]',
			'//a[contains(@class,"ran-booster-open-delete-credential-modal") and @data-id="profile_one" and @data-usage-total="2" and @data-usage-listed="1" and @data-usage-template="ran-booster-delete-credential-usage-0" and @data-public-lookup-default="1"]',
			'//template[@id="ran-booster-delete-credential-usage-0"]//a[@class="ran-booster-delete-credential-package-link" and normalize-space(.)="Private Plugin"]',
			'//a[contains(@class,"ran-booster-open-delete-credential-modal") and @data-id="profile_two" and @data-usage-total="0" and @data-usage-listed="0" and @data-public-lookup-default="0"]',
			'//form[@data-ran-booster-credential-validation and @hx-target="#ran-booster-credential-validation-error-profile_one"]',
			'//form[@data-ran-booster-credential-validation and @hx-target="#ran-booster-credential-validation-error-profile_two"]',
		) as $query ) {
			$nodes = $xpath->query( $query );
			self::assertInstanceOf( DOMNodeList::class, $nodes );
			self::assertCount( 1, $nodes );
		}
		self::assertSame( 'Expiry unknown', (string) $xpath->evaluate( 'string(//*[@id="ran-booster-credential-health-profile_one"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//td[@data-label="Health"]//*[@data-ran-booster-admin-mutation-error])' ) );
		self::assertStringNotContainsString( 'Expiry unknown', (string) $xpath->evaluate( 'string(//*[@id="ran-booster-credential-validation-error-profile_one"])' ) );
		self::assertStringContainsString( 'Rejected <unsafe>', (string) $xpath->evaluate( 'string(//*[@id="ran-booster-credential-validation-error-profile_one"])' ) );
		self::assertStringNotContainsString( 'Rejected', (string) $xpath->evaluate( 'string(//*[@id="ran-booster-credential-validation-error-profile_two"])' ) );
		self::assertStringContainsString( 'Rejected &lt;unsafe&gt;', $html );
		self::assertSame( 1, substr_count( $html, 'Rejected &lt;unsafe&gt;' ) );
		self::assertSame( 2, substr_count( $html, 'data-ran-booster-credential-validation' ) );

		$view_data['credential_validation_feedback'] = array(
			'provider' => 'fixture',
			'id'       => 'profile_one',
			'message'  => 'Validation succeeded.',
			'error'    => null,
		);
		$success_html                                = $this->render_view_data( $view_data );
		self::assertSame( 1, substr_count( $success_html, 'Validation succeeded.' ) );
		self::assertStringNotContainsString( 'Rejected &lt;unsafe&gt;', $success_html );

		$view_data['credential_validation_feedback']['provider'] = 'another-provider';
		self::assertStringNotContainsString( 'Validation succeeded.', $this->render_view_data( $view_data ) );
	}

	public function test_provider_settings_block_deletion_when_usage_cannot_be_verified(): void {
		$html = $this->render_provider(
			$this->provider( credential_kinds: array( self::TOKEN_KIND ) ),
			input: array(
				'credential_profiles' => array(
					self::credential_profile(
						'profile_one',
						'Profile one',
						array(
							'usage' => array(
								'available' => false,
								'total'     => null,
								'packages'  => array(),
							),
						)
					),
				),
				'secrets_path'        => '/safe/path',
				'provider_view'       => 'credentials',
			)
		);

		self::assert_contains_all( $html, array( 'Usage unavailable', 'disabled="disabled"' ) );
	}

	public function test_webhook_secret_management_uses_provider_neutral_inventory_and_actions(): void {
		$html = $this->render_provider(
			$this->provider( 'bb', 'Bitbucket', webhooks: true ),
			input: array(
				'webhook_profiles'             => array(
					array(
						'id'         => 'workspace-hook',
						'label'      => 'Workspace hook',
						'scope'      => 'owner',
						'target'     => 'workspace',
						'configured' => true,
						'editable'   => true,
						'usage'      => array(
							'available'    => true,
							'total'        => 2,
							'repositories' => array( 'workspace/one', 'workspace/two' ),
						),
					),
					array(
						'id'         => 'repository-hook',
						'label'      => 'Repository hook',
						'scope'      => 'repository',
						'target'     => 'workspace/one',
						'configured' => true,
						'editable'   => true,
						'usage'      => array(
							'available'    => true,
							'total'        => 1,
							'repositories' => array( 'workspace/one' ),
						),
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

		// Every emitted view selector must be a real route.
		preg_match_all( '/[?&;](?:amp;)?view=([a-z-]+)|name="view" value="([a-z-]+)"/', $html, $emitted, PREG_SET_ORDER );
		self::assertNotEmpty( $emitted );
		foreach ( $emitted as $match ) {
			self::assertContains( ( $match[1] ?? '' ) !== '' ? $match[1] : ( $match[2] ?? '' ), AdminRoutes::PROVIDER_VIEWS );
		}
		$this->assert_flat_profile_layout( $html );
		self::assertSame( 1.0, $this->xpath( $html )->evaluate( 'count(//input[@data-webhook-secret-input and @minlength="32" and @maxlength="512"])' ) );
		self::assert_contains_all( $html, array( 'id="ran-booster-provider-profile-region"', '<h2 id="ran-booster-provider-heading" class="ran-booster-page-heading__title" data-ran-booster-provider-profile-focus tabindex="-1">Webhook secrets</h2>', ButtonClasses::for( 'danger', 'outline' ), 'Manage the webhook secrets that verify Bitbucket webhook deliveries.', '>Add webhook secret</a>', 'ran-booster-provider-management-table--webhook' ) );
		self::assert_contains_all( $html, array( '<strong>Workspace hook</strong>', '<span>Owner · <span class="ran-booster-usage-list__locator-part">workspace</span></span>', '<span>Repository (no longer offered) · <span class="ran-booster-usage-list__locator-part">workspace/</span><wbr><span class="ran-booster-usage-list__locator-part">one</span></span>', '>2 packages</td>', 'name="ran_booster[action]" value="delete-webhook-profile"', 'Remote Git provider webhooks will not be removed.' ) );
		self::assert_contains_all( $html, array( 'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:save-webhook-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"', 'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:delete-webhook-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"', 'data-ran-booster-error-target="#ran-booster-webhook-profile-error"', 'data-ran-booster-error-target="#ran-booster-delete-webhook-profile-error"', 'id="ran-booster-delete-webhook-profile-error"', 'value="workspace" data-webhook-profile-id="workspace-hook" disabled="disabled">workspace — already configured</option>', 'value="workspace/one" data-webhook-profile-id="repository-hook" disabled="disabled">workspace/one — already configured</option>', '<option value="other-workspace">other-workspace</option>', '<option value="workspace/two">workspace/two</option>' ) );
		self::assertSame( 3, substr_count( $html, 'hx-target="#ran-booster-provider-profile-region"' ) );
		self::assertSame( 3, substr_count( $html, 'hx-select="#ran-booster-provider-profile-region"' ) );
		self::assert_omits_all( $html, array( 'Back to Bitbucket overview', 'GitHub', '/private/secrets-path-canary' ) );
	}

	#[DataProvider( 'empty_management_list_case_provider' )]
	public function test_empty_credential_and_secret_lists_retain_flat_controls_and_add_actions( string $provider_view, string $empty_copy, string $filtered_copy, string $add_button ): void {
		$view_data = $this->project_provider_view(
			$this->provider( webhooks: true, credentials: true, credential_kinds: array( self::TOKEN_KIND ) ),
			input: array( 'provider_view' => $provider_view )
		);
		$html      = $this->render_view_data( $view_data );

		$this->assert_flat_profile_layout( $html );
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

		self::assert_contains_all( $html, array( 'data-ran-booster-webhook-settings-unsupported', 'Example Git does not support webhook secrets in Booster.', 'tab=documentation#ran-booster-push-to-deploy', '>Read Push-to-Deploy documentation</a>' ) );

		// A webhook-capable provider with unavailable storage shows only the storage-recovery notice, never unsupported.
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

	private function assert_flat_profile_layout( string $html ): void {
		$xpath   = $this->xpath( $html );
		$region  = '//*[@id="ran-booster-provider-profile-region"]';
		$section = $region . '/section[@aria-labelledby="ran-booster-provider-heading"]';
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $region . '//a[@class="ran-booster-provider-management__back"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $section . '[contains(@class,"ran-booster-panel")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $section . '/preceding-sibling::header[contains(@class,"ran-booster-action-row") and contains(@class,"ran-booster-identity-header")]/span[@class="ran-booster-identity-mark"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $section . '/preceding-sibling::header[contains(@class,"ran-booster-action-row") and contains(@class,"ran-booster-identity-header")]/div[@class="ran-booster-identity-header__title-row"]/h2[@id="ran-booster-provider-heading"][@tabindex="-1"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $section . '//h2[@id="ran-booster-provider-heading"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $section . '/preceding-sibling::header/div[@class="ran-booster-identity-header__title-row"]/*[(self::a and @data-modal="access" and contains(@href,"add_credential=1") and contains(@class,"ran-wp-ui-reset-a")) or (self::a and @data-modal="webhook" and contains(@href,"add_webhook_secret=1") and contains(@class,"ran-wp-ui-reset-a"))])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $section . '/div[@class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"]/div[@class="ran-booster-card__content"]/div[@class="ran-booster-collection"]/div[@class="ran-booster-collection__toolbar"]/form[@class="ran-booster-provider-list-controls"]/ancestor::div[@class="ran-booster-collection"]/div[@class="ran-booster-data-table-wrap"][@role="region"][@tabindex="0"][@aria-label]/table[contains(concat(" ", @class, " ")," ran-booster-provider-management-table ")][not(contains(@class,"--rows"))])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $section . '//form[@class="ran-booster-provider-list-controls"]//button[@type="submit" and contains(@class,"is-neutral is-outline") and text()="Search"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $section . '//table[contains(@class,"widefat") or contains(@class,"striped")])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $section . '/div[@class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"]/div[@class="ran-booster-card__content"]/footer)' ) );
		self::assert_omits_all( $html, array( 'Saved credentials use Booster encrypted local storage', 'ran-booster-secrets-location' ) );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private static function credential_profile( string $id, string $label, array $overrides = array() ): array {
		return array_merge(
			array(
				'id'            => $id,
				'label'         => $label,
				'kind'          => 'token',
				'configuration' => array(),
				'configured'    => true,
				'source'        => 'file',
				'editable'      => true,
				'usage'         => self::EMPTY_USAGE,
			),
			$overrides
		);
	}
}
