<?php
/**
 * View contract tests for Provider Settings credential, public lookup, and signing secret panels.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DOMDocument;
use DOMElement;
use DOMNodeList;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Admin\AdminRoutes;
use RAN\Admin\Component\ButtonClasses;
use RAN\Admin\ProviderProfileAdminController;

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
			extra: array(
				'credential_kinds' => array(
					array_merge(
						self::TOKEN_KIND,
						array(
							'code'         => 'fixture',
							'label'        => 'Fixture credential',
							'secret_label' => 'Secret',
						)
					),
				),
			)
		);
		$provider['capabilities']['browse'] = true;

		$html = $this->render_provider(
			$provider,
			array(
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

	public function test_credentials_list_displays_escaped_selectable_id_without_secret_values(): void {
		$secret_canary = 'ghp_secret_canary_never_render_9876543210';
		$credential_id = 'cred_a1b2c3d4e5f6g7h8i9j0k1l2';
		$html          = $this->render_provider(
			$this->provider( token_kind: true ),
			array(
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
		self::assert_contains_all( $html, array( '<code data-copy-value>' . $credential_id . '</code>', 'aria-label="Copy credential ID for Deploy PAT"', '<code data-copy-value>cred_&lt;script&gt;alert(1)&lt;/script&gt;</code>', 'aria-label="Copy credential ID for Escaped &quot;Label&quot;"' ) );
		self::assert_omits_all( $html, array( '<span class="screen-reader-text">Credential ID: </span>', '<script>alert(1)</script>', $secret_canary ) );
	}

	public function test_provider_settings_omits_unsupported_credential_and_webhook_controls(): void {
		$html = $this->render_provider( $this->provider(), array( 'secrets_path' => '/safe/path' ) );

		self::assert_contains_all( $html, array( 'ran-booster-provider__header', 'Repository access, integrations and connected packages.' ) );
		self::assert_omits_all( $html, array( '>Repository provider</p>', 'Manage repository access, integrations and the packages connected to this site.', 'id="ran-booster-access-tokens-heading"', '>Add credential</button>', 'data-credential-modal="access"', 'id="ran-booster-webhook-secrets-heading"', '>Add webhook secret</button>', 'data-credential-modal="webhook"', 'ran-booster-secrets-location' ) );
	}

	#[DataProvider( 'partial_webhook_capability_case_provider' )]
	public function test_provider_settings_requires_both_webhook_capability_and_scopes( bool $webhooks, bool $include_scopes ): void {
		$provider                             = $this->provider();
		$provider['capabilities']['webhooks'] = $webhooks;
		$provider['webhook_scopes']           = $include_scopes ? $this->webhook_scopes() : array();

		$html = $this->render_provider( $provider, array( 'secrets_path' => '/safe/path' ) );

		self::assert_omits_all( $html, array( 'id="ran-booster-webhook-secrets-heading"', 'data-credential-modal="webhook"' ) );
	}

	/** @return iterable<string, array{0: bool, 1: bool}> */
	public static function partial_webhook_capability_case_provider(): iterable {
		yield 'capability-only' => array( true, false );
		yield 'scopes-only' => array( false, true );
	}

	public function test_provider_settings_keeps_built_in_credential_and_webhook_controls(): void {
		$secrets_path      = '/absolute/path-secret-canary/secrets.json';
		$disabled_policies = array(
			'automatic' => 0,
			'manual'    => 0,
			'disabled'  => 1,
		);
		$provider          = $this->provider(
			'gh',
			token_kind: true,
			webhooks: true,
			extra: array(
				'webhook_setup' => array(
					'location'                   => 'Repository Settings → Webhooks → Add webhook',
					'event'                      => 'Push event',
					'documentation_url'          => 'https://provider.example/webhooks',
					'delivery_documentation_url' => 'https://provider.example/deliveries',
				),
			)
		);
		$input             = array(
			'managed_webhook_repositories' => array(
				'available'    => true,
				'owners'       => array( 'owner' ),
				'repositories' => array(
					array(
						'target'               => 'owner/example',
						'repository_id'        => 'repo-42',
						'package_count'        => 1,
						'automatic_count'      => 0,
						'package_references'   => array( 'plugin/example.php' ),
						'deployment_policies'  => $disabled_policies,
						'repository_url'       => 'https://github.com/owner/example',
						'webhook_settings_url' => 'https://github.com/owner/example/settings/hooks',
					),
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
						'provider_code'         => 'gh',
						'repository_id'         => 'repo-42',
						'repository'            => 'owner/example',
						'label'                 => 'owner/example',
						'package_references'    => array( 'plugin/example.php' ),
						'deployment_policies'   => $disabled_policies,
						'status'                => 'ready',
						'reason_codes'          => array(),
						'local_secret_coverage' => 'none',
						'eligible'              => true,
					),
				),
			),
			'secrets_path'                 => $secrets_path,
			'provider_task'                => 'repositories',
		);

		$view_data = $this->project_provider_view( $provider, $input );
		$html      = $this->render_view( 'provider.php', $view_data );

		self::assertStringContainsString( 'ran-booster-page-shell ran-booster-provider', $html );
		foreach ( array( 'gh', 'bb', 'other' ) as $code ) {
			$view_data['provider']['code'] = $code;
			$view_data['provider_task']    = 'repositories';
			$rendered                      = $this->render_view( 'provider.php', $view_data );
			foreach ( array( 'ran-booster-access-tokens-heading', 'ran-booster-repository-integrations-heading' ) as $heading ) {
				self::assertSame( 1, preg_match( '/<section[^>]*data-ran-booster-card="provider"[^>]*aria-labelledby="' . $heading . '"/', $rendered ) );
			}
			self::assertStringNotContainsString( 'ran-booster-webhook-secrets-heading', $rendered );
			self::assertStringContainsString( 'id="ran-booster-provider-task-panel"', $rendered );

			$view_data['provider_task'] = 'push-to-deploy';
			$push_rendered              = $this->render_view( 'provider.php', $view_data );
			foreach ( array( 'ran-booster-access-tokens-heading', 'ran-booster-repository-integrations-heading', 'ran-booster-webhook-secrets-heading' ) as $heading ) {
				self::assertSame( 1, preg_match( '/<section[^>]*data-ran-booster-card="provider"[^>]*aria-labelledby="' . $heading . '"/', $push_rendered ) );
			}
		}
		$push_html = $this->render_view( 'provider.php', $view_data );

		self::assert_contains_all( $html, array( 'Repository access', 'Saved credentials are used for repository access.', '>Add credential</a>', 'data-credential-modal="access"', 'id="ran-booster-repository-integrations-heading" class="ran-booster-section__title">Repository integrations</h3>', '<strong>No credential saved</strong> <span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none">Not set up</span>', 'panel=repositories', 'panel=push-to-deploy' ) );
		self::assert_contains_all( $html, array( 'owner/example', 'class="ran-booster-repository-list" role="list"', 'data-ran-booster-provider-repository', '<label class="screen-reader-text" for="ran-booster-provider-repository-search">Filter managed repositories</label>', 'placeholder="Filter managed repositories…" data-ran-booster-provider-repository-filter', 'class="ran-booster-repository-record__summary"', 'class="ran-booster-repository-record__identity"', 'class="ran-booster-repository-record__overview"', 'class="ran-booster-repository-record__actions"', 'Plugin · Branch · 1 package', 'target="_blank" rel="noopener noreferrer"', '(opens in a new tab)', 'No secret', 'ran-booster-repository-record__management-detail--warning">No secret</span>', 'Manage repository' ) );
		self::assert_contains_all( $html, array( 'data-webhook-target-options="owner"', 'data-webhook-target-options="repository"', '<option value="owner">owner</option>', '<option value="owner/example">owner/example</option>', 'Add webhook secret', 'data-credential-modal="webhook"', 'data-webhook-secret-tools', 'data-webhook-secret-generate', 'data-copy-value-button aria-label="Copy secret"', 'data-webhook-secret-visibility', 'minlength="32" maxlength="512"', 'aria-controls="ran-booster-webhook-secret"', 'A secure 64-character webhook secret was generated.', 'Copy the secret before saving.', 'saving it here does not create or verify the remote webhook' ) );
		self::assert_omits_all( $html, array( 'Saved credentials can be used for repository access.', 'Open credential management to review saved credentials and their usage.', 'ran-booster-provider-management-table--access', 'Review managed repositories and available integrations.', 'ran-booster-status-dot', 'ran-booster-status-summary--attention', 'panel=status', 'panel=webhook-receiver', 'Search managed repositories', 'ran-booster-webhook-repositories__setup-link', 'Push-to-Deploy URL configured', 'data-ran-booster-assistance-site-notice', '1 repositories', '0 of 1 packages Automatic', 'Repository identified', 'Push-to-Deploy disabled; pushes are ignored.', '>1 managed package</span>', 'assisted_repository=repo-42', '>Manage webhook</button>', 'Fixture webhooks', 'Plugin settings', 'class="ran-booster-repository-record__details"', '>Set up in GitHub</a>', 'ran-booster-provider-management-table--webhook', $secrets_path ) );
		self::assertSame( 1, substr_count( $html, 'ran-booster-status-summary--pending' ) );
		self::assertMatchesRegularExpression( '/<div class="ran-booster-collection">\s*<div class="ran-booster-provider-repository-tools ran-booster-collection__toolbar">[\s\S]*?data-ran-booster-provider-repository-count[\s\S]*?<\/div>\s*<div class="ran-booster-repository-list"/', $html, 'The repository filter and count must sit in the toolbar of the same frame as the repository list.' );
		self::assertStringContainsString( 'panel=repositories&repository=repo-42', html_entity_decode( $html ) );

		self::assert_contains_all( $push_html, array( 'id="ran-booster-webhook-secrets-heading" class="ran-booster-section__title">Webhook secrets</h4>', 'Webhook secrets verify repository webhook deliveries.', 'data-modal="webhook" data-nonce="' . wp_create_nonce( ProviderProfileAdminController::nonce_action( 'save-webhook-profile', (string) $view_data['provider']['code'] ) ) . '">Add webhook secret</a>', '<strong>Webhook secrets</strong> <span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none">No secret saved</span>' ) );
		self::assert_in_order( $push_html, array( 'id="ran-booster-repository-integrations-heading"', 'id="ran-booster-webhook-secrets-heading"' ) );
		self::assertSame( 0, substr_count( $push_html, 'Manage webhook secrets' ) );
		self::assertSame( 2, substr_count( $push_html, 'ran-booster-status-summary--pending' ) );

		$provider['code'] = 'other';
		$setup_html       = $this->render_provider( $provider, array_merge( $input, array( 'provider_task' => 'push-to-deploy' ) ) );
		self::assert_contains_all( $setup_html, array( 'Keep the webhook receiver URL reachable: do not cache, challenge or transform its requests on this route.', 'Use a unique generated secret for each repository.', 'Git provider request ID in Booster Activity' ) );
		self::assert_omits_all( $setup_html, array( 'Webhook signatures authorize deployment', 'Keep this URL reachable: do not cache, challenge or transform its requests.' ) );
		self::assertStringContainsString( 'tab=documentation#ran-booster-push-to-deploy', html_entity_decode( $setup_html ) );

		$repository_html = $this->render_provider( $provider, array_merge( $input, array( 'requested_repository_id' => 'repo-42' ) ) );
		self::assert_contains_all( $repository_html, array( 'Packages (0)', 'Repository summary' ) );
		self::assert_omits_all( $repository_html, array( 'Back to repositories', 'Management history', 'data-ran-booster-provider-repository-filter', "\n\t\t\tManage webhook" ) );
		self::assertStringNotContainsString( '#ran-booster-branch-readiness', html_entity_decode( $repository_html ) );
		self::assertSame( 0, substr_count( $repository_html, 'data-ran-booster-provider-repository' ) );

		$input['repository_view'] = 'branch';
		$repository_branch_html   = $this->render_provider( $provider, array_merge( $input, array( 'requested_repository_id' => 'repo-42' ) ) );
		self::assertStringContainsString( '>Push-to-Deploy</h3>', $repository_branch_html );

		$stale_repository_html = $this->render_provider( $provider, array_merge( $input, array( 'requested_repository_id' => 'stale-repository' ) ) );
		self::assertStringContainsString( 'That managed repository is no longer available.', $stale_repository_html );
		self::assertSame( 0, substr_count( $stale_repository_html, 'data-ran-booster-provider-repository' ) );

		$GLOBALS['ran_booster_admin_view_filters'] = array();
		$without_add_on_view_data                  = $this->project_provider_view( $provider, array_merge( $input, array( 'requested_repository_id' => '' ) ) );
		$without_add_on_html                       = $this->render_view( 'provider.php', $without_add_on_view_data );
		self::assertStringContainsString( 'Manage repository', $without_add_on_html );
		self::assert_omits_all( $without_add_on_html, array( 'Manage webhook', 'disabled aria-disabled="true"', 'assisted_repository=', 'ran-booster-repository-record__details', 'Plugin settings' ) );

		$without_add_on_view_data['provider']['credential_kinds']     = array();
		$without_add_on_view_data['has_webhook_settings']             = false;
		$without_add_on_view_data['repository_integration_available'] = false;
		$without_add_on_view_data['public_lookup_profile']            = null;
		self::assertStringNotContainsString( 'data-ran-booster-card="provider"', $this->render_view( 'provider.php', $without_add_on_view_data ) );
	}

	#[DataProvider( 'credential_result_notice_case_provider' )]
	public function test_credential_result_notice_keeps_the_permanent_status_label_outside_its_message( ?string $error, ?string $message ): void {
		$html    = $this->render_view(
			'provider-credential-health.php',
			array(
				'credential_health_id'          => 'fixture',
				'credential_health_label'       => 'Retained status label',
				'credential_validation_error'   => $error,
				'credential_validation_message' => $message,
			)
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
			$this->provider( token_kind: true, webhooks: true ),
			array(
				'secrets_storage_unavailable'  => true,
				'provider_task'                => 'push-to-deploy',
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
				extra: array(
					'credential_kinds' => array(
						array_merge(
							self::TOKEN_KIND,
							array(
								'code'        => 'classic',
								'label'       => 'Classic PAT',
								'short_label' => 'Classic',
							)
						),
					),
				)
			),
			array(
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

	public function test_provider_settings_shows_one_public_lookup_dropdown_without_aprofile_checkbox(): void {
		$html = $this->render_provider(
			$this->provider( token_kind: true ),
			array(
				'credential_profiles'   => array(
					self::credential_profile( 'public_lookup', 'Public lookup', array( 'public_lookup_default' => true ) ),
				),
				'public_lookup_profile' => array(
					'configured_id' => 'public_lookup',
					'stale'         => false,
				),
				'secrets_path'          => '/safe/path',
			)
		);

		self::assertSame( 1, substr_count( $html, 'id="ran-booster-public-lookup-profile"' ) );
		self::assert_contains_all( $html, array( '<h3 id="ran-booster-public-lookup-heading" class="ran-booster-section__title">Public repository lookup</h3>', 'id="ran-booster-public-lookup-profile-region"', 'data-ran-booster-admin-mutation-region="public-lookup-profile"', 'data-ran-booster-enhanced-mutation', 'hx-target="#ran-booster-public-lookup-profile-region"', 'hx-swap="outerHTML transition:true show:none"', 'id="ran-booster-public-lookup-profile-error"' ) );
		self::assert_contains_all( $html, array( 'Lookup credential', '>Anonymous</option>', 'Public lookup (public_lookup)', 'Use a dedicated, expiring, least-privilege credential, separate from any that can access private repositories or deployments.', 'Credential guidance', 'Deleting it returns Fixture public lookup to Anonymous', 'ran-booster-credential-self-destruct' ) );
		self::assert_omits_all( $html, array( 'ran-booster-provider-management-table--access', 'reduce Git provider rate-limit interruptions', 'Prefer a dedicated, expiring', 'dedicated saved credential', 'The active Git provider can read every credential saved under its Git provider code', 'ran-booster-provider-disclosure ran-booster-public-lookup-profile', '<aside' ) );
		self::assert_in_order( $html, array( 'Choose Anonymous, or use a saved credential to reduce rate-limit interruptions.', 'ran-booster-public-lookup-profile__controls', '<div class="ran-booster-public-lookup-profile__guidance">' ) );
	}

	public function test_provider_settings_shows_astale_public_lookup_preference(): void {
		$html = $this->render_provider(
			$this->provider( token_kind: true ),
			array(
				'public_lookup_profile' => array(
					'configured_id' => 'missing_profile',
					'stale'         => true,
				),
				'secrets_path'          => '/safe/path',
			)
		);

		self::assert_contains_all( $html, array( 'Missing profile (missing_profile)', 'configured public lookup profile is missing' ) );
	}

	public function test_public_lookup_fragment_accepts_the_provider_settings_payload_directly(): void {
		$locals = array(
			'provider'                    => $this->provider(),
			'credential_profiles'         => array(),
			'public_lookup_profile'       => array(
				'configured_id' => '',
				'stale'         => false,
			),
			'public_lookup_profile_error' => null,
		);

		$html = $this->render_view( 'provider-public-lookup-profile.php', $locals );
		self::assert_contains_all( $html, array( 'id="ran-booster-public-lookup-profile-region"', '>Anonymous</option>', 'hidden' ) );

		foreach ( array( 'gh', 'bb', 'other' ) as $code ) {
			$locals['provider']['code'] = $code;
			$rendered                   = $this->render_view( 'provider-public-lookup-profile.php', $locals );
			self::assertSame( 1, substr_count( $rendered, 'data-ran-booster-card="provider"' ) );
			self::assertStringContainsString( 'hx-target="#ran-booster-public-lookup-profile-region"', $rendered );
		}
	}

	public function test_validation_feedback_is_scoped_to_the_credential_health_cell(): void {
		$view_data = $this->project_provider_view(
			$this->provider( token_kind: true, credentials: true ),
			array(
				'credential_profiles'            => array(
					self::credential_profile( 'profile_one', 'profile_one', array( 'expiry_status' => array( 'badge_label' => 'Expiry unknown' ) ) ),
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

		$html  = $this->render_view( 'provider.php', $view_data );
		$xpath = $this->xpath( $html );
		foreach ( array(
			'//*[@id="ran-booster-credential-validation-error-profile_one"]',
			'//*[@id="ran-booster-credential-validation-error-profile_two"]',
			'//tbody/tr[@class="ran-booster-provider-management-table__result"][not(@hidden)]/td[@colspan="6"][@class="ran-booster-provider-management-table__result-cell"]/*[@id="ran-booster-credential-validation-error-profile_one"]',
			'//tbody/tr[@class="ran-booster-provider-management-table__result"][@hidden]/td/*[@id="ran-booster-credential-validation-error-profile_two"]',
			'//td[@data-label="Health"]/span[@id="ran-booster-credential-health-profile_one"]',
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
		$success_html                                = $this->render_view( 'provider.php', $view_data );
		self::assertSame( 1, substr_count( $success_html, 'Validation succeeded.' ) );
		self::assertStringNotContainsString( 'Rejected &lt;unsafe&gt;', $success_html );

		$view_data['credential_validation_feedback']['provider'] = 'another-provider';
		self::assertStringNotContainsString( 'Validation succeeded.', $this->render_view( 'provider.php', $view_data ) );
	}

	public function test_provider_settings_show_usage_links_and_credential_deletion_modal(): void {
		$html = $this->render_provider(
			$this->provider( token_kind: true, credentials: true ),
			array(
				'credential_profiles' => array(
					self::credential_profile(
						'profile_one',
						'Profile one',
						array(
							'public_lookup_default' => true,
							'usage'                 => array(
								'available' => true,
								'total'     => 3,
								'packages'  => array(
									array(
										'type'         => 'plugin',
										'identifier'   => 'example/example.php',
										'display_name' => 'Example Plugin',
										'installed'    => true,
										'edit_url'     => 'admin.php?page=ran-booster-plugins&package=example%2Fexample.php',
									),
									array(
										'type'         => 'theme',
										'identifier'   => 'example-theme',
										'display_name' => 'Example Theme',
										'installed'    => true,
										'edit_url'     => 'admin.php?page=ran-booster-themes&package=example-theme',
									),
									array(
										'type'         => 'theme',
										'identifier'   => 'missing-theme',
										'display_name' => 'missing-theme',
										'installed'    => false,
										'edit_url'     => null,
									),
								),
							),
						)
					),
				),
				'secrets_path'        => '/safe/path',
				'provider_view'       => 'credentials',
			)
		);

		$this->assert_flat_profile_layout( $html );
		self::assert_contains_all( $html, array( '<details class="ran-booster-usage-disclosure">', '<summary>3 packages</summary>', 'id="ran-booster-provider-profile-region"', '<h2 id="ran-booster-provider-heading" class="ran-booster-page-heading__title" data-ran-booster-provider-profile-focus tabindex="-1">Credentials</h2>', 'name="ran_booster[action]" value="validate-access-profile"', 'data-ran-booster-enhanced-mutation', 'hx-target="#ran-booster-credential-validation-error-profile_one"', 'id="ran-booster-credential-validation-error-profile_one"' ) );
		self::assert_contains_all( $html, array( 'page=ran-booster-plugins&amp;package=example%2Fexample.php', 'page=ran-booster-themes&amp;package=example-theme', '(not installed)', 'ran-booster-open-delete-credential-modal', 'data-usage-total="3"', 'data-usage-listed="3"', 'data-usage-template="ran-booster-delete-credential-usage-0"', 'data-public-lookup-default="1"', 'data-credential-delete-modal', 'aria-describedby="ran-booster-delete-access-modal-description"', 'name="ran_booster[action]" value="delete-access-profile"' ) );
		self::assert_contains_all( $html, array( 'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:save-access-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"', 'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:delete-access-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"', 'data-ran-booster-error-target="#ran-booster-access-profile-error"', 'data-ran-booster-error-target="#ran-booster-swap-access-profile-error"', 'data-ran-booster-error-target="#ran-booster-delete-access-profile-error"', 'data-delete-credential-confirm>Delete</button>', 'Deleting it returns Fixture public lookup to Anonymous', 'Connected packages', 'ran-booster-delete-credential-package-list' ) );
		self::assertSame( 3, substr_count( $html, 'hx-target="#ran-booster-provider-profile-region"' ) );
		self::assertSame( 3, substr_count( $html, 'hx-select="#ran-booster-provider-profile-region"' ) );
		self::assertStringContainsString( 'core:save-access-profile', html_entity_decode( $html, ENT_QUOTES, 'UTF-8' ) );
		foreach ( array(
			'/<template id="ran-booster-delete-credential-usage-0">[\s\S]+<a class="ran-booster-delete-credential-package-link" href="admin\.php\?page=ran-booster-plugins&amp;package=example%2Fexample\.php">Example Plugin<\/a>/',
			'/<template id="ran-booster-delete-credential-usage-0">[\s\S]+<a class="ran-booster-delete-credential-package-link" href="admin\.php\?page=ran-booster-themes&amp;package=example-theme">Example Theme<\/a>/',
			'/<template id="ran-booster-delete-credential-usage-0">[\s\S]+ran-booster-delete-credential-package-link--unavailable">missing-theme \(not installed\)<\/span>/',
		) as $pattern ) {
			self::assertMatchesRegularExpression( $pattern, $html );
		}
		self::assert_omits_all( $html, array( 'Back to Fixture overview', 'Plugin: example/example.php', 'Theme: missing-theme', 'Before deleting a credential', 'Return here and delete the credential after its usage reaches zero.' ) );
	}

	public function test_provider_settings_block_deletion_when_usage_cannot_be_verified(): void {
		$html = $this->render_provider(
			$this->provider( token_kind: true ),
			array(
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
			array(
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
		self::assert_contains_all( $html, array( 'id="ran-booster-provider-profile-region"', '<h2 id="ran-booster-provider-heading" class="ran-booster-page-heading__title" data-ran-booster-provider-profile-focus tabindex="-1">Webhook secrets</h2>', ButtonClasses::for( 'danger', 'outline' ), 'Manage the webhook secrets that verify Bitbucket webhook deliveries.', '>Add webhook secret</a>', 'ran-booster-provider-management-table--webhook' ) );
		self::assert_contains_all( $html, array( '<strong>Workspace hook</strong>', '<span>Owner · <span class="ran-booster-usage-list__locator-part">workspace</span></span>', '<span>Repository (no longer offered) · <span class="ran-booster-usage-list__locator-part">workspace/</span><wbr><span class="ran-booster-usage-list__locator-part">one</span></span>', '>2 packages</td>', 'name="ran_booster[action]" value="delete-webhook-profile"', 'Remote Git provider webhooks will not be removed.' ) );
		self::assert_contains_all( $html, array( 'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:save-webhook-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"', 'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:delete-webhook-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"', 'data-ran-booster-error-target="#ran-booster-webhook-profile-error"', 'data-ran-booster-error-target="#ran-booster-delete-webhook-profile-error"', 'id="ran-booster-delete-webhook-profile-error"', 'value="workspace" data-webhook-profile-id="workspace-hook" disabled="disabled">workspace — already configured</option>', 'value="workspace/one" data-webhook-profile-id="repository-hook" disabled="disabled">workspace/one — already configured</option>', '<option value="other-workspace">other-workspace</option>', '<option value="workspace/two">workspace/two</option>' ) );
		self::assertSame( 3, substr_count( $html, 'hx-target="#ran-booster-provider-profile-region"' ) );
		self::assertSame( 3, substr_count( $html, 'hx-select="#ran-booster-provider-profile-region"' ) );
		self::assert_omits_all( $html, array( 'Back to Bitbucket overview', 'GitHub' ) );
	}

	#[DataProvider( 'empty_management_list_case_provider' )]
	public function test_empty_credential_and_secret_lists_retain_flat_controls_and_add_actions( string $provider_view, string $empty_copy, string $filtered_copy, string $add_button ): void {
		$view_data = $this->project_provider_view(
			$this->provider( token_kind: true, credentials: true, webhooks: true ),
			array( 'provider_view' => $provider_view )
		);
		$html      = $this->render_view( 'provider.php', $view_data );

		$this->assert_flat_profile_layout( $html );
		self::assert_contains_all( $html, array( '<tbody class="ran-booster-provider-management-table__empty">', $empty_copy, $add_button ) );
		self::assert_omits_all( $html, array( 'No credentials match the current filters.', 'No webhook secrets match the current filters.' ) );

		$view_data['provider_list_state']['search'] = 'missing-token';
		self::assertStringContainsString( $filtered_copy, $this->render_view( 'provider.php', $view_data ) );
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
			array( 'provider_view' => 'signing-secrets' ),
			array(
				'provider_has_webhook_settings' => false,
				'has_webhook_settings'          => false,
			)
		);

		self::assert_contains_all( $html, array( 'data-ran-booster-webhook-settings-unsupported', 'Example Git does not support webhook secrets in Booster.', 'tab=documentation#ran-booster-push-to-deploy', '>Read Push-to-Deploy documentation</a>' ) );

		// A webhook-capable provider with unavailable storage shows only the storage-recovery notice, never unsupported.
		$storage_blocked_html = $this->render_provider(
			$this->provider( label: 'GitHub', webhooks: true ),
			array(
				'provider_view'               => 'signing-secrets',
				'secrets_storage_unavailable' => true,
			),
			array(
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
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function provider( string $code = 'fixture', ?string $label = null, bool $token_kind = false, bool $credentials = false, bool $webhooks = false, array $extra = array() ): array {
		$provider         = $this->provider_without_optional_settings();
		$provider['code'] = $code;
		if ( null !== $label ) {
			$provider['label'] = $label;
		}
		if ( $token_kind ) {
			$provider['credential_kinds'] = array( self::TOKEN_KIND );
		}
		if ( $credentials ) {
			$provider['capabilities']['credentials'] = true;
		}
		if ( $webhooks ) {
			$provider['webhook_scopes']           = $this->webhook_scopes();
			$provider['capabilities']['webhooks'] = true;
		}

		return array() === $extra ? $provider : array_merge( $provider, $extra );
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

	/**
	 * @param array<string, mixed> $provider
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	private function project_provider_view( array $provider, array $input ): array {
		return $this->provider_view_data(
			array_merge(
				array(
					'provider'            => $provider,
					'credential_profiles' => array(),
					'webhook_profiles'    => array(),
				),
				$input
			)
		);
	}

	/** @param array<string, mixed> $locals */
	private function render_view( string $template, array $locals ): string {
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $locals );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/' . $template;

		return (string) ob_get_clean();
	}

	/**
	 * @param array<string, mixed> $provider
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $overrides
	 */
	private function render_provider( array $provider, array $input, array $overrides = array() ): string {
		$view_data = $this->project_provider_view( $provider, $input );

		return $this->render_view( 'provider.php', array() === $overrides ? $view_data : array_merge( $view_data, $overrides ) );
	}

	private function xpath( string $html ): DOMXPath {
		$document        = new DOMDocument();
		$previous_errors = libxml_use_internal_errors( true );
		try {
			self::assertTrue( $document->loadHTML( '<?xml encoding="utf-8" ?>' . $html ) );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous_errors );
		}

		return new DOMXPath( $document );
	}

	/** @param list<string> $needles */
	private static function assert_contains_all( string $haystack, array $needles ): void {
		foreach ( $needles as $needle ) {
			self::assertStringContainsString( $needle, $haystack );
		}
	}

	/** @param list<string> $needles */
	private static function assert_omits_all( string $haystack, array $needles ): void {
		foreach ( $needles as $needle ) {
			self::assertStringNotContainsString( $needle, $haystack );
		}
	}

	/** @param list<string> $needles */
	private static function assert_in_order( string $haystack, array $needles ): void {
		$previous = -1;
		foreach ( $needles as $needle ) {
			$position = strpos( $haystack, $needle );
			self::assertIsInt( $position, 'Missing expected marker: ' . $needle );
			self::assertGreaterThan( $previous, $position, 'Marker out of order: ' . $needle );
			$previous = $position;
		}
	}
}
