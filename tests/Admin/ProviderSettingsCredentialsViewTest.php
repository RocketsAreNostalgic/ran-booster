<?php
/**
 * View contract tests for Provider Settings credential, public lookup, and signing secret panels.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

/** Contracts for Provider Settings credential, public lookup, and signing secret views. */
final class ProviderSettingsCredentialsViewTest extends TroubleshootingViewTestCase {
	public function test_credential_search_matches_the_full_kind_name_behind_the_short_label(): void {
		foreach ( array(
			'personal access token' => 1,
			'classic pat'           => 1,
			'unrelated'             => 0,
		) as $search => $expected ) {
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
	}

	public function test_provider_settings_omits_profile_id_from_routine_display(): void {
		$profile_canary      = '<img src=x onerror=alert(1)>';
		$provider            = array(
			'code'             => 'fixture',
			'label'            => 'Fixture',
			'credential_kinds' => array(
				array(
					'code'               => 'fixture',
					'label'              => 'Fixture credential',
					'secret_label'       => 'Secret',
					'secret_placeholder' => '',
					'fields'             => array(),
				),
			),
			'webhook_scopes'   => array(),
			'capabilities'     => array(
				'package'     => true,
				'browse'      => true,
				'credentials' => false,
				'webhooks'    => false,
			),
		);
		$credential_profiles = array(
			array(
				'id'            => $profile_canary,
				'label'         => 'Fixture profile',
				'kind'          => 'fixture',
				'configuration' => array(),
				'configured'    => true,
				'source'        => 'constant',
				'editable'      => false,
			),
		);
		$webhook_profiles    = array();
		$secrets_path        = 'Deployment configuration';

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( $profile_canary, $html );
		self::assertStringNotContainsString( '&lt;img src=x onerror=alert(1)&gt;', $html );
	}

	public function test_credentials_list_displays_escaped_selectable_id_without_secret_values(): void {
		$secret_canary                = 'ghp_secret_canary_never_render_9876543210';
		$credential_id                = 'cred_a1b2c3d4e5f6g7h8i9j0k1l2';
		$provider                     = $this->provider_without_optional_settings();
		$provider['credential_kinds'] = array(
			array(
				'code'               => 'token',
				'label'              => 'Token',
				'secret_label'       => 'Token',
				'secret_placeholder' => '',
				'fields'             => array(),
			),
		);
		$credential_profiles          = array();
		foreach ( array(
			$credential_id                   => 'Deploy PAT',
			'cred_<script>alert(1)</script>' => 'Escaped "Label"',
		) as $id => $label ) {
			$credential_profiles[] = array(
				'id'            => $id,
				'label'         => $label,
				'kind'          => 'token',
				'configuration' => array(),
				'configured'    => true,
				'source'        => 'file',
				'editable'      => true,
				'usage'         => array(
					'available' => true,
					'total'     => 0,
					'packages'  => array(),
				),
				'secret'        => $secret_canary,
			);
		}
		$webhook_profiles   = array();
		$provider_view      = 'credentials';
		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		$document        = new \DOMDocument();
		$previous_errors = libxml_use_internal_errors( true );
		try {
			self::assertTrue( $document->loadHTML( '<?xml encoding="utf-8" ?>' . $html ) );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous_errors );
		}
		$xpath = new \DOMXPath( $document );

		self::assertStringNotContainsString( '<span class="screen-reader-text">Credential ID: </span>', $html );
		self::assertSame(
			0.0,
			$xpath->evaluate( 'count(//table[contains(@class,"ran-booster-provider-management-table--access")]/tbody/tr[1]/td[1]//code[@data-copy-value])' ),
			'Credential ID must live in the row disclosure rather than column 1.'
		);
		self::assertSame(
			2.0,
			$xpath->evaluate( 'count(//table[contains(@class,"ran-booster-provider-management-table--access")]/tbody/tr[@class="ran-booster-provider-management-table__details"]/td[@colspan="6"][@class="ran-booster-provider-management-table__details-cell"]/div[@data-ran-booster-ui-disclosure="credential-details"][@data-ran-booster-ui-disclosure-density="compact"]/details[@data-ran-booster-ui-disclosure-fallback][@class="ran-booster-disclosure"][summary[normalize-space(.)="Credential details"]]/div[@data-ran-booster-ui-disclosure-content][@class="ran-booster-disclosure__body"]/dl[@class="ran-booster-repository-detail__facts"]/div[dt[normalize-space(.)="Credential ID"]]/dd)' )
		);
		self::assertSame(
			2.0,
			$xpath->evaluate( 'count(//table[contains(@class,"ran-booster-provider-management-table--access")]/tbody/tr[1]/td[4]//*[@data-ran-booster-badge][normalize-space(.)="Not used"])' ),
			'Unused credentials render Not used as a neutral status badge matching Webhook secrets.'
		);
		self::assertSame(
			2.0,
			$xpath->evaluate( 'count(//table[contains(@class,"ran-booster-provider-management-table--access")]//a[contains(@class,"ran-booster-open-delete-credential-modal") and contains(@class,"is-outline") and contains(@class,"ran-booster-button--danger") and not(contains(@class,"is-solid"))])' ),
			'Table-row Delete actions use danger outline rather than solid.'
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//a[@data-modal="access" and contains(@href,"add_credential=1") and contains(@class,"ran-wp-ui-reset-a") and not(contains(@class,"ran-wp-ui-reset-button"))])' ),
			'Add credential anchor uses anchor reset classes.'
		);
		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//div[@class="ran-booster-data-table-wrap"][@role="region"][@tabindex="0"][@aria-label="Credentials"])' )
		);
		self::assertStringContainsString( '<code data-copy-value>' . $credential_id . '</code>', $html );
		self::assertStringContainsString( 'aria-label="Copy credential ID for Deploy PAT"', $html );
		self::assertStringContainsString( '<code data-copy-value>cred_&lt;script&gt;alert(1)&lt;/script&gt;</code>', $html );
		self::assertStringContainsString( 'aria-label="Copy credential ID for Escaped &quot;Label&quot;"', $html );
		self::assertStringNotContainsString( '<script>alert(1)</script>', $html );
		self::assertStringNotContainsString( $secret_canary, $html );
	}

	public function test_provider_settings_omits_unsupported_credential_and_webhook_controls(): void {
		$provider            = $this->provider_without_optional_settings();
		$credential_profiles = array();
		$webhook_profiles    = array();
		$secrets_path        = '/safe/path';

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'ran-booster-provider__header', $html );
		self::assertStringNotContainsString( '>Repository provider</p>', $html );
		self::assertStringContainsString( 'Repository access, integrations and connected packages.', $html );
		self::assertStringNotContainsString( 'Manage repository access, integrations and the packages connected to this site.', $html );
		self::assertStringNotContainsString( 'id="ran-booster-access-tokens-heading"', $html );
		self::assertStringNotContainsString( '>Add credential</button>', $html );
		self::assertStringNotContainsString( 'data-credential-modal="access"', $html );
		self::assertStringNotContainsString( 'id="ran-booster-webhook-secrets-heading"', $html );
		self::assertStringNotContainsString( '>Add webhook secret</button>', $html );
		self::assertStringNotContainsString( 'data-credential-modal="webhook"', $html );
		self::assertStringNotContainsString( 'ran-booster-secrets-location', $html );
	}

	public function test_provider_settings_requires_both_webhook_capability_and_scopes(): void {
		foreach (
			array(
				'capability-only' => array( true, array() ),
				'scopes-only'     => array( false, $this->webhook_scopes() ),
			) as $case
		) {
			$provider                             = $this->provider_without_optional_settings();
			$provider['capabilities']['webhooks'] = $case[0];
			$provider['webhook_scopes']           = $case[1];
			$credential_profiles                  = array();
			$webhook_profiles                     = array();
			$secrets_path                         = '/safe/path';

			$provider_view_data = $this->provider_view_data( get_defined_vars() );
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
			extract( $provider_view_data );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$html = (string) ob_get_clean();

			self::assertStringNotContainsString( 'id="ran-booster-webhook-secrets-heading"', $html );
			self::assertStringNotContainsString( 'data-credential-modal="webhook"', $html );
		}
	}

	public function test_provider_settings_keeps_built_in_credential_and_webhook_controls(): void {
		$provider                             = $this->provider_without_optional_settings();
		$provider['code']                     = 'gh';
		$provider['credential_kinds']         = array(
			array(
				'code'               => 'token',
				'label'              => 'Token',
				'secret_label'       => 'Token',
				'secret_placeholder' => '',
				'fields'             => array(),
			),
		);
		$provider['webhook_scopes']           = $this->webhook_scopes();
		$provider['capabilities']['webhooks'] = true;
		$provider['webhook_setup']            = array(
			'location'                   => 'Repository Settings → Webhooks → Add webhook',
			'event'                      => 'Push event',
			'documentation_url'          => 'https://provider.example/webhooks',
			'delivery_documentation_url' => 'https://provider.example/deliveries',
		);
		$credential_profiles                  = array();
		$webhook_profiles                     = array();
		$managed_webhook_repositories         = array(
			'available'    => true,
			'owners'       => array( 'owner' ),
			'repositories' => array(
				array(
					'target'               => 'owner/example',
					'repository_id'        => 'repo-42',
					'package_count'        => 1,
					'automatic_count'      => 0,
					'package_references'   => array( 'plugin/example.php' ),
					'deployment_policies'  => array(
						'automatic' => 0,
						'manual'    => 0,
						'disabled'  => 1,
					),
					'repository_url'       => 'https://github.com/owner/example',
					'webhook_settings_url' => 'https://github.com/owner/example/settings/hooks',
				),
			),
		);
		$webhook_assistance_readiness         = array(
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
					'deployment_policies'   => array(
						'automatic' => 0,
						'manual'    => 0,
						'disabled'  => 1,
					),
					'status'                => 'ready',
					'reason_codes'          => array(),
					'local_secret_coverage' => 'none',
					'eligible'              => true,
				),
			),
		);
		$secrets_path                         = '/absolute/path-secret-canary/secrets.json';
		$provider_task                        = 'repositories';
		$provider_view_data                   = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'ran-booster-page-shell ran-booster-provider', $html );
		foreach ( array( 'gh', 'bb', 'other' ) as $code ) {
			$provider['code'] = $code;
			$provider_task    = 'repositories';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$rendered = (string) ob_get_clean();
			foreach ( array( 'ran-booster-access-tokens-heading', 'ran-booster-repository-integrations-heading' ) as $heading ) {
				self::assertSame( 1, preg_match( '/<section[^>]*data-ran-booster-card="provider"[^>]*aria-labelledby="' . $heading . '"/', $rendered ) );
			}
			self::assertStringNotContainsString( 'ran-booster-webhook-secrets-heading', $rendered );
			self::assertStringContainsString( 'id="ran-booster-provider-task-panel"', $rendered );

			$provider_task = 'push-to-deploy';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$push_rendered = (string) ob_get_clean();
			foreach ( array( 'ran-booster-access-tokens-heading', 'ran-booster-repository-integrations-heading', 'ran-booster-webhook-secrets-heading' ) as $heading ) {
				self::assertSame( 1, preg_match( '/<section[^>]*data-ran-booster-card="provider"[^>]*aria-labelledby="' . $heading . '"/', $push_rendered ) );
			}
		}
		$provider_task = 'push-to-deploy';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$push_html = (string) ob_get_clean();

		self::assertStringContainsString( 'Repository access', $html );
		self::assertStringContainsString( 'Saved credentials are used for repository access.', $html );
		self::assertStringNotContainsString( 'Saved credentials can be used for repository access.', $html );
		self::assertStringNotContainsString( 'Open credential management to review saved credentials and their usage.', $html );
		self::assertStringContainsString( '>Add credential</a>', $html );
		self::assertStringContainsString( 'data-credential-modal="access"', $html );
		self::assertStringNotContainsString( 'ran-booster-provider-management-table--access', $html );
		self::assertStringContainsString( 'id="ran-booster-webhook-secrets-heading" class="ran-booster-section__title">Webhook secrets</h4>', $push_html );
		self::assertStringContainsString( 'Webhook secrets verify repository webhook deliveries.', $push_html );
		self::assertStringContainsString(
			'data-modal="webhook" data-nonce="' . wp_create_nonce( \RAN\Admin\ProviderProfileAdminController::nonce_action( 'save-webhook-profile', (string) $provider['code'] ) ) . '">Add webhook secret</a>',
			$push_html
		);
		self::assertGreaterThan( strpos( $push_html, 'id="ran-booster-repository-integrations-heading"' ), strpos( $push_html, 'id="ran-booster-webhook-secrets-heading"' ) );
		self::assertSame( 0, substr_count( $push_html, 'Manage webhook secrets' ) );
		self::assertStringContainsString( 'id="ran-booster-repository-integrations-heading" class="ran-booster-section__title">Repository integrations</h3>', $html );
		self::assertStringNotContainsString( 'Review managed repositories and available integrations.', $html );
		self::assertSame( 1, substr_count( $html, 'ran-booster-status-summary--pending' ) );
		self::assertSame( 2, substr_count( $push_html, 'ran-booster-status-summary--pending' ) );
		self::assertStringContainsString( '<strong>Webhook secrets</strong> <span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none">No secret saved</span>', $push_html );
		self::assertStringContainsString( '<strong>No credential saved</strong> <span class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent" data-ran-booster-badge data-ran-booster-badge-intent="none">Not set up</span>', $html );
		self::assertStringNotContainsString( 'ran-booster-status-dot', $html );
		self::assertStringNotContainsString( 'ran-booster-status-summary--attention', $html );
		self::assertStringNotContainsString( 'panel=status', $html );
		self::assertStringNotContainsString( 'panel=webhook-receiver', $html );
		self::assertStringContainsString( 'panel=repositories', $html );
		self::assertStringContainsString( 'panel=push-to-deploy', $html );
		self::assertStringContainsString( 'owner/example', $html );
		self::assertStringContainsString( 'class="ran-booster-repository-list" role="list"', $html );
		self::assertStringContainsString( 'data-ran-booster-provider-repository', $html );
		self::assertStringContainsString( '<label class="screen-reader-text" for="ran-booster-provider-repository-search">Filter managed repositories</label>', $html );
		self::assertStringContainsString( 'placeholder="Filter managed repositories…" data-ran-booster-provider-repository-filter', $html );
		if ( 1 !== preg_match( '/<div class="ran-booster-collection">\s*<div class="ran-booster-provider-repository-tools ran-booster-collection__toolbar">[\s\S]*?data-ran-booster-provider-repository-count[\s\S]*?<\/div>\s*<div class="ran-booster-repository-list"/', $html ) ) {
			self::fail( 'The repository filter and count must sit in the toolbar of the same frame as the repository list.' );
		}
		self::assertStringNotContainsString( 'Search managed repositories', $html );
		self::assertStringContainsString( 'class="ran-booster-repository-record__summary"', $html );
		self::assertStringContainsString( 'class="ran-booster-repository-record__identity"', $html );
		self::assertStringContainsString( 'class="ran-booster-repository-record__overview"', $html );
		self::assertStringContainsString( 'class="ran-booster-repository-record__actions"', $html );
		self::assertStringNotContainsString( 'ran-booster-webhook-repositories__setup-link', $html );
		self::assertStringContainsString( 'Plugin · Branch · 1 package', $html );
		self::assertStringContainsString( 'target="_blank" rel="noopener noreferrer"', $html );
		self::assertStringContainsString( '(opens in a new tab)', $html );
		self::assertStringNotContainsString( 'Push-to-Deploy URL configured', $html );
		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $html );
		self::assertStringNotContainsString( '1 repositories', $html );
		self::assertStringNotContainsString( '0 of 1 packages Automatic', $html );
		self::assertStringNotContainsString( 'Repository identified', $html );
		self::assertStringContainsString( 'No secret', $html );
		self::assertStringNotContainsString( 'Push-to-Deploy disabled; pushes are ignored.', $html );
		self::assertStringContainsString( 'ran-booster-repository-record__management-detail--warning">No secret</span>', $html );
		self::assertStringNotContainsString( '>1 managed package</span>', $html );
		self::assertStringContainsString( 'data-webhook-target-options="owner"', $html );
		self::assertStringContainsString( 'data-webhook-target-options="repository"', $html );
		self::assertStringContainsString( '<option value="owner">owner</option>', $html );
		self::assertStringContainsString( '<option value="owner/example">owner/example</option>', $html );
		self::assertStringNotContainsString( 'assisted_repository=repo-42', $html );
		self::assertStringNotContainsString( '>Manage webhook</button>', $html );
		self::assertStringContainsString( 'Manage repository', $html );
		self::assertStringContainsString( 'panel=repositories&repository=repo-42', html_entity_decode( $html ) );
		self::assertStringNotContainsString( 'Fixture webhooks', $html );
		self::assertStringNotContainsString( 'Plugin settings', $html );
		self::assertStringNotContainsString( 'class="ran-booster-repository-record__details"', $html );
		self::assertStringNotContainsString( '>Set up in GitHub</a>', $html );
		self::assertStringContainsString( 'Add webhook secret', $html );
		self::assertStringContainsString( 'data-credential-modal="webhook"', $html );
		self::assertStringNotContainsString( 'ran-booster-provider-management-table--webhook', $html );
		self::assertStringContainsString( 'data-webhook-secret-tools', $html );
		self::assertStringContainsString( 'data-webhook-secret-generate', $html );
		self::assertStringNotContainsString( $secrets_path, $html );
		self::assertStringContainsString( 'data-copy-value-button aria-label="Copy secret"', $html );
		self::assertStringContainsString( 'data-webhook-secret-visibility', $html );
		self::assertStringContainsString( 'minlength="32" maxlength="512"', $html );
		self::assertStringContainsString( 'aria-controls="ran-booster-webhook-secret"', $html );
		self::assertStringContainsString( 'A secure 64-character webhook secret was generated.', $html );
		self::assertStringContainsString( 'Copy the secret before saving.', $html );
		self::assertStringContainsString( 'saving it here does not create or verify the remote webhook', $html );

		$provider_task      = 'push-to-deploy';
		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$setup_html    = (string) ob_get_clean();
		$provider_task = 'repositories';

		self::assertStringNotContainsString( 'Webhook signatures authorize deployment', $setup_html );
		self::assertStringContainsString( 'Keep the webhook receiver URL reachable: do not cache, challenge or transform its requests on this route.', $setup_html );
		self::assertStringNotContainsString( 'Keep this URL reachable: do not cache, challenge or transform its requests.', $setup_html );
		self::assertStringContainsString( 'Use a unique generated secret for each repository.', $setup_html );
		self::assertStringContainsString( 'Git provider request ID in Booster Activity', $setup_html );
		self::assertStringContainsString( 'tab=documentation#ran-booster-push-to-deploy', html_entity_decode( $setup_html ) );

		$requested_repository_id = 'repo-42';
		$provider_view_data      = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$repository_html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'Back to repositories', $repository_html );
		self::assertStringContainsString( 'Packages (0)', $repository_html );
		self::assertStringContainsString( 'Repository summary', $repository_html );
		self::assertStringNotContainsString( 'Management history', $repository_html );
		self::assertStringNotContainsString( '#ran-booster-branch-readiness', html_entity_decode( $repository_html ) );
		self::assertStringNotContainsString( 'data-ran-booster-provider-repository-filter', $repository_html );
		self::assertSame( 0, substr_count( $repository_html, 'data-ran-booster-provider-repository' ) );
		self::assertStringNotContainsString( "\n\t\t\tManage webhook", $repository_html );

		$repository_view    = 'branch';
		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$repository_branch_html = (string) ob_get_clean();
		self::assertStringContainsString( '>Push-to-Deploy</h3>', $repository_branch_html );

		$requested_repository_id = 'stale-repository';
		$provider_view_data      = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$stale_repository_html   = (string) ob_get_clean();
		$requested_repository_id = '';

		self::assertStringContainsString( 'That managed repository is no longer available.', $stale_repository_html );
		self::assertSame( 0, substr_count( $stale_repository_html, 'data-ran-booster-provider-repository' ) );

		$GLOBALS['ran_booster_admin_view_filters'] = array();
		$provider_view_data                        = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$without_add_on_html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Manage webhook', $without_add_on_html );
		self::assertStringNotContainsString( 'disabled aria-disabled="true"', $without_add_on_html );
		self::assertStringNotContainsString( 'assisted_repository=', $without_add_on_html );
		self::assertStringNotContainsString( 'ran-booster-repository-record__details', $without_add_on_html );
		self::assertStringContainsString( 'Manage repository', $without_add_on_html );
		self::assertStringNotContainsString( 'Plugin settings', $without_add_on_html );

		$provider['credential_kinds']     = array();
		$has_webhook_settings             = false;
		$repository_integration_available = false;
		$public_lookup_profile            = null;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$without_capabilities = (string) ob_get_clean();
		self::assertStringNotContainsString( 'data-ran-booster-card="provider"', $without_capabilities );
	}

	public function test_credential_result_notice_keeps_the_permanent_status_label_outside_its_message(): void {
		$credential_health_id    = 'fixture';
		$credential_health_label = 'Retained status label';
		foreach ( array( array( null, null ), array( 'Validation failed', null ), array( null, 'Validation complete' ) ) as list( $credential_validation_error, $credential_validation_message ) ) {
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider-credential-health.php';
			$html     = (string) ob_get_clean();
			$document = new \DOMDocument();
			$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath   = new \DOMXPath( $document );
			$regions = $xpath->query( '//*[@data-ran-booster-admin-mutation-error]' );
			self::assertNotFalse( $regions );
			self::assertCount( 1, $regions );
			$region = $regions->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $region );
			self::assertFalse( $region->hasAttribute( 'data-ran-booster-ui-notice' ) );
			self::assertSame( '-1', $region->getAttribute( 'tabindex' ) );
			// The short Health label lives in its own cell, not in the result row.
			self::assertSame( 0.0, $xpath->evaluate( 'count(./span)', $region ) );
			self::assertStringNotContainsString( 'Retained status label', $html );
			$delivery_notices = $xpath->query( './div[@data-ran-booster-ui-notice]', $region );
			self::assertNotFalse( $delivery_notices );
			self::assertCount( 1, $delivery_notices );
			$notice = $delivery_notices->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $notice );
			self::assertSame( null !== $credential_validation_error ? 'error' : 'success', $notice->getAttribute( 'data-ran-booster-ui-notice-intent' ) );
			self::assertSame( null === $credential_validation_error && null === $credential_validation_message, $notice->hasAttribute( 'hidden' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(./div[@data-ran-booster-ui-notice-content]/p[@data-ran-booster-credential-result])', $notice ) );
			$text = $xpath->evaluate( 'string(.)', $notice );
			self::assertIsString( $text );
			self::assertSame( $credential_validation_error ?? $credential_validation_message ?? '', trim( $text ) );
		}
	}

	public function test_provider_settings_shows_only_pathless_recovery_guidance_when_storage_is_unavailable(): void {
		$provider                             = $this->provider_without_optional_settings();
		$provider['credential_kinds']         = array(
			array(
				'code'               => 'token',
				'label'              => 'Token',
				'secret_label'       => 'Token',
				'secret_placeholder' => '',
				'fields'             => array(),
			),
		);
		$provider['webhook_scopes']           = $this->webhook_scopes();
		$provider['capabilities']['webhooks'] = true;
		$credential_profiles                  = array();
		$webhook_profiles                     = array();
		$secrets_storage_unavailable          = true;
		$provider_task                        = 'push-to-deploy';
		$webhook_assistance_readiness         = array(
			'site'         => array(
				'status'       => 'blocked',
				'reason_codes' => array( 'secrets_storage_unavailable' ),
				'callback_url' => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
			),
			'repositories' => array(),
		);

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-provider-storage-notice', $html );
		self::assertStringContainsString( 'data-ran-booster-assistance-site-notice', $html );
		self::assertStringContainsString( 'notice-error', $html );
		self::assertStringContainsString( 'Webhook setup is paused while <a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">secure credential storage</a> is unavailable', $html );
		self::assertStringContainsString( 'Saved credentials are unavailable.', $html );
		self::assertStringContainsString( 'page=ran-booster-settings#ran-booster-storage', $html );
		self::assertStringContainsString( 'Review Secure credential storage in Settings', $html );
		self::assertMatchesRegularExpression( '~<div class="notice notice-error inline ran-booster-provider__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-provider-storage-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error">\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>Saved credentials are unavailable\.</p>\s*</div>\s*<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>\s*<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="[^"]*page=ran-booster-settings#ran-booster-storage">Review Secure credential storage in Settings</a>\s*</div>\s*<svg class="ran-wp-ui-notice__icon"[^>]*>(?:<path [^>]*></path>)+</svg>\s*</div>~', $html );
		self::assertStringNotContainsString( '<strong>Saved credentials are unavailable.</strong>', $html );
		self::assertStringNotContainsString( 'Restore the matching sidecar', $html );
		self::assertStringNotContainsString( '+ Add credential', $html );
		self::assertStringNotContainsString( '+ Add webhook secret', $html );
		self::assertStringNotContainsString( 'data-credential-modal=', $html );
		self::assertStringNotContainsString( '/absolute/path-secret-canary', $html );
	}

	public function test_provider_credentials_view_renders_constant_profile_and_validate_while_storage_is_unavailable(): void {
		$provider                                = $this->provider_without_optional_settings();
		$provider['credential_kinds']            = array(
			array(
				'code'               => 'classic',
				'label'              => 'Classic PAT',
				'short_label'        => 'Classic',
				'secret_label'       => 'Token',
				'secret_placeholder' => '',
				'fields'             => array(),
			),
		);
		$provider['capabilities']['credentials'] = true;
		$credential_profiles                     = array(
			array(
				'id'            => 'constant',
				'label'         => 'Deployment configuration (RAN_BOOSTER_GH_TOKEN)',
				'kind'          => 'classic',
				'configuration' => array(),
				'source'        => 'constant',
				'immutable'     => true,
				'configured'    => true,
				'editable'      => false,
				'usage'         => array(
					'available' => true,
					'total'     => 0,
					'packages'  => array(),
				),
			),
		);
		$webhook_profiles                        = array();
		$secrets_storage_unavailable             = true;
		$provider_view                           = 'credentials';

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-provider-storage-notice', $html );
		self::assertStringContainsString( 'Saved credentials are unavailable.', $html );
		self::assertStringContainsString( 'Deployment configuration (RAN_BOOSTER_GH_TOKEN)', $html );
		self::assertStringContainsString( 'Managed by deployment configuration', $html );
		self::assertStringContainsString( 'value="validate-access-profile"', $html );
		self::assertStringContainsString( '>Validate</button>', $html );
		self::assertStringNotContainsString( 'Add credential', $html );
		self::assertStringNotContainsString( '>Edit<', $html );
		self::assertStringNotContainsString( '>Delete<', $html );
		self::assertStringNotContainsString( 'Swap consumers', $html );
		self::assertStringNotContainsString( 'data-credential-modal=', $html );
	}

	public function test_provider_settings_shows_one_public_lookup_dropdown_without_aprofile_checkbox(): void {
		$provider                     = $this->provider_without_optional_settings();
		$provider['credential_kinds'] = array(
			array(
				'code'               => 'token',
				'label'              => 'Token',
				'secret_label'       => 'Token',
				'secret_placeholder' => '',
				'fields'             => array(),
			),
		);
		$credential_profiles          = array(
			array(
				'id'                    => 'public_lookup',
				'label'                 => 'Public lookup',
				'kind'                  => 'token',
				'configuration'         => array(),
				'configured'            => true,
				'source'                => 'file',
				'editable'              => true,
				'public_lookup_default' => true,
				'usage'                 => array(
					'available' => true,
					'total'     => 0,
					'packages'  => array(),
				),
			),
		);
		$public_lookup_profile        = array(
			'configured_id' => 'public_lookup',
			'stale'         => false,
		);
		$webhook_profiles             = array();
		$secrets_path                 = '/safe/path';

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertSame( 1, substr_count( $html, 'id="ran-booster-public-lookup-profile"' ) );
		self::assertStringNotContainsString( 'ran-booster-provider-management-table--access', $html );
		self::assertStringContainsString( '<h3 id="ran-booster-public-lookup-heading" class="ran-booster-section__title">Public repository lookup</h3>', $html );
		self::assertStringContainsString( 'id="ran-booster-public-lookup-profile-region"', $html );
		self::assertStringContainsString( 'data-ran-booster-admin-mutation-region="public-lookup-profile"', $html );
		self::assertStringContainsString( 'data-ran-booster-enhanced-mutation', $html );
		self::assertStringContainsString( 'hx-target="#ran-booster-public-lookup-profile-region"', $html );
		self::assertStringContainsString( 'hx-swap="outerHTML transition:true show:none"', $html );
		self::assertStringContainsString( 'id="ran-booster-public-lookup-profile-error"', $html );
		self::assertStringNotContainsString( 'reduce Git provider rate-limit interruptions', $html );
		self::assertStringContainsString( 'Lookup credential', $html );
		self::assertStringContainsString( '>Anonymous</option>', $html );
		self::assertStringContainsString( 'Public lookup (public_lookup)', $html );
		self::assertStringContainsString( 'Use a dedicated, expiring, least-privilege credential, separate from any that can access private repositories or deployments.', $html );
		self::assertStringNotContainsString( 'Prefer a dedicated, expiring', $html );
		self::assertStringNotContainsString( 'dedicated saved credential', $html );
		self::assertStringContainsString( 'Credential guidance', $html );
		self::assertStringNotContainsString( 'The active Git provider can read every credential saved under its Git provider code', $html );
		self::assertStringContainsString( 'Deleting it returns Fixture public lookup to Anonymous', $html );
		self::assertStringContainsString( 'ran-booster-credential-self-destruct', $html );
		self::assertStringNotContainsString( 'ran-booster-provider-disclosure ran-booster-public-lookup-profile', $html );

		$explanation_position = strpos( $html, 'Choose Anonymous, or use a saved credential to reduce rate-limit interruptions.' );
		$controls_position    = strpos( $html, 'ran-booster-public-lookup-profile__controls' );
		$guidance_position    = strpos( $html, '<div class="ran-booster-public-lookup-profile__guidance">' );
		self::assertIsInt( $explanation_position );
		self::assertIsInt( $controls_position );
		self::assertIsInt( $guidance_position );
		self::assertLessThan( $controls_position, $explanation_position );
		self::assertLessThan( $guidance_position, $controls_position );
		self::assertStringNotContainsString( '<aside', $html );
	}

	public function test_provider_settings_shows_astale_public_lookup_preference(): void {
		$provider                     = $this->provider_without_optional_settings();
		$provider['credential_kinds'] = array(
			array(
				'code'               => 'token',
				'label'              => 'Token',
				'secret_label'       => 'Token',
				'secret_placeholder' => '',
				'fields'             => array(),
			),
		);
		$credential_profiles          = array();
		$public_lookup_profile        = array(
			'configured_id' => 'missing_profile',
			'stale'         => true,
		);
		$webhook_profiles             = array();
		$secrets_path                 = '/safe/path';

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Missing profile (missing_profile)', $html );
		self::assertStringContainsString( 'configured public lookup profile is missing', $html );
	}

	public function test_public_lookup_fragment_accepts_the_provider_settings_payload_directly(): void {
		$provider                    = $this->provider_without_optional_settings();
		$credential_profiles         = array();
		$public_lookup_profile       = array(
			'configured_id' => '',
			'stale'         => false,
		);
		$public_lookup_profile_error = null;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider-public-lookup-profile.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'id="ran-booster-public-lookup-profile-region"', $html );
		self::assertStringContainsString( '>Anonymous</option>', $html );
		self::assertStringContainsString( 'hidden', $html );
		foreach ( array( 'gh', 'bb', 'other' ) as $code ) {
			$provider['code'] = $code;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider-public-lookup-profile.php';
			$rendered = (string) ob_get_clean();
			self::assertSame( 1, substr_count( $rendered, 'data-ran-booster-card="provider"' ) );
			self::assertStringContainsString( 'hx-target="#ran-booster-public-lookup-profile-region"', $rendered );
		}
	}

	public function test_validation_feedback_is_scoped_to_the_credential_health_cell(): void {
		$provider                                = $this->provider_without_optional_settings();
		$provider['capabilities']['credentials'] = true;
		$provider['credential_kinds']            = array(
			array(
				'code'               => 'token',
				'label'              => 'Token',
				'secret_label'       => 'Token',
				'secret_placeholder' => '',
				'fields'             => array(),
			),
		);
		$credential_profiles                     = array();
		foreach ( array( 'profile_one', 'profile_two' ) as $id ) {
			$credential_profiles[] = array(
				'id'            => $id,
				'label'         => $id,
				'kind'          => 'token',
				'configuration' => array(),
				'configured'    => true,
				'source'        => 'file',
				'editable'      => true,
				'usage'         => array(
					'available' => true,
					'total'     => 0,
					'packages'  => array(),
				),
				'expiry_status' => array( 'badge_label' => 'Expiry unknown' ),
			);
		}
		$webhook_profiles               = array();
		$provider_view                  = 'credentials';
		$credential_validation_feedback = array(
			'provider' => 'fixture',
			'id'       => 'profile_one',
			'message'  => null,
			'error'    => 'Rejected <unsafe>',
		);
		$provider_view_data             = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html     = (string) ob_get_clean();
		$dom      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$dom->loadHTML( $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$xpath  = new \DOMXPath( $dom );
		$first  = $xpath->query( '//*[@id="ran-booster-credential-validation-error-profile_one"]' );
		$second = $xpath->query( '//*[@id="ran-booster-credential-validation-error-profile_two"]' );
		$health = $xpath->query( '//tbody/tr[@class="ran-booster-provider-management-table__result"][not(@hidden)]/td[@colspan="6"][@class="ran-booster-provider-management-table__result-cell"]/*[@id="ran-booster-credential-validation-error-profile_one"]' );
		$hidden = $xpath->query( '//tbody/tr[@class="ran-booster-provider-management-table__result"][@hidden]/td/*[@id="ran-booster-credential-validation-error-profile_two"]' );
		$label  = $xpath->query( '//td[@data-label="Health"]/span[@id="ran-booster-credential-health-profile_one"]' );
		self::assertInstanceOf( \DOMNodeList::class, $first );
		self::assertInstanceOf( \DOMNodeList::class, $second );
		self::assertInstanceOf( \DOMNodeList::class, $health );
		self::assertCount( 1, $first );
		self::assertCount( 1, $second );
		self::assertCount( 1, $health );
		self::assertInstanceOf( \DOMNodeList::class, $hidden );
		self::assertCount( 1, $hidden );
		self::assertInstanceOf( \DOMNodeList::class, $label );
		self::assertCount( 1, $label );
		self::assertSame( 'Expiry unknown', (string) $xpath->evaluate( 'string(//*[@id="ran-booster-credential-health-profile_one"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//td[@data-label="Health"]//*[@data-ran-booster-admin-mutation-error])' ) );
		self::assertStringNotContainsString( 'Expiry unknown', (string) $xpath->evaluate( 'string(//*[@id="ran-booster-credential-validation-error-profile_one"])' ) );
		self::assertStringContainsString( 'Rejected <unsafe>', (string) $xpath->evaluate( 'string(//*[@id="ran-booster-credential-validation-error-profile_one"])' ) );
		self::assertStringNotContainsString( 'Rejected', (string) $xpath->evaluate( 'string(//*[@id="ran-booster-credential-validation-error-profile_two"])' ) );
		self::assertStringContainsString( 'Rejected &lt;unsafe&gt;', $html );
		self::assertSame( 1, substr_count( $html, 'Rejected &lt;unsafe&gt;' ) );
		self::assertSame( 2, substr_count( $html, 'data-ran-booster-credential-validation' ) );

		$credential_validation_feedback = array(
			'provider' => 'fixture',
			'id'       => 'profile_one',
			'message'  => 'Validation succeeded.',
			'error'    => null,
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$success_html = (string) ob_get_clean();
		self::assertSame( 1, substr_count( $success_html, 'Validation succeeded.' ) );
		self::assertStringNotContainsString( 'Rejected &lt;unsafe&gt;', $success_html );

		$credential_validation_feedback['provider'] = 'another-provider';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$other_provider_html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Validation succeeded.', $other_provider_html );
	}

	public function test_provider_settings_show_usage_links_and_credential_deletion_modal(): void {
		$provider = $this->provider_without_optional_settings();

		$provider['capabilities']['credentials'] = true;

		$provider['credential_kinds'] = array(
			array(
				'code'               => 'token',
				'label'              => 'Token',
				'secret_label'       => 'Token',
				'secret_placeholder' => '',
				'fields'             => array(),
			),
		);
		$credential_profiles          = array(
			array(
				'id'                    => 'profile_one',
				'label'                 => 'Profile one',
				'kind'                  => 'token',
				'configuration'         => array(),
				'configured'            => true,
				'source'                => 'file',
				'editable'              => true,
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
			),
		);
		$webhook_profiles             = array();
		$secrets_path                 = '/safe/path';
		$provider_view                = 'credentials';

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<details class="ran-booster-usage-disclosure">', $html );
		self::assertStringContainsString( '<summary>3 packages</summary>', $html );
		self::assertStringNotContainsString( 'Back to Fixture overview', $html );
		$this->assert_flat_profile_layout( $html );
		self::assertStringContainsString( 'id="ran-booster-provider-profile-region"', $html );
		self::assertStringContainsString( '<h2 id="ran-booster-provider-heading" class="ran-booster-page-heading__title" data-ran-booster-provider-profile-focus tabindex="-1">Credentials</h2>', $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="validate-access-profile"', $html );
		self::assertStringContainsString( 'data-ran-booster-enhanced-mutation', $html );
		self::assertStringContainsString( 'hx-target="#ran-booster-credential-validation-error-profile_one"', $html );
		self::assertStringContainsString( 'id="ran-booster-credential-validation-error-profile_one"', $html );
		self::assertStringContainsString( 'page=ran-booster-plugins&amp;package=example%2Fexample.php', $html );
		self::assertStringContainsString( 'page=ran-booster-themes&amp;package=example-theme', $html );
		self::assertStringContainsString( '(not installed)', $html );
		self::assertStringContainsString( 'ran-booster-open-delete-credential-modal', $html );
		self::assertStringContainsString( 'data-usage-total="3"', $html );
		self::assertStringContainsString( 'data-usage-listed="3"', $html );
		self::assertStringContainsString( 'data-usage-template="ran-booster-delete-credential-usage-0"', $html );
		self::assertStringContainsString( 'data-public-lookup-default="1"', $html );
		self::assertStringContainsString( 'data-credential-delete-modal', $html );
		self::assertStringContainsString( 'aria-describedby="ran-booster-delete-access-modal-description"', $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="delete-access-profile"', $html );
		self::assertStringContainsString( 'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:save-access-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"', $html );
		self::assertStringContainsString( 'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:delete-access-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"', $html );
		self::assertSame( 3, substr_count( $html, 'hx-target="#ran-booster-provider-profile-region"' ) );
		self::assertSame( 3, substr_count( $html, 'hx-select="#ran-booster-provider-profile-region"' ) );
		self::assertStringContainsString( 'data-ran-booster-error-target="#ran-booster-access-profile-error"', $html );
		self::assertStringContainsString( 'data-ran-booster-error-target="#ran-booster-swap-access-profile-error"', $html );
		self::assertStringContainsString( 'data-ran-booster-error-target="#ran-booster-delete-access-profile-error"', $html );
		self::assertStringContainsString( 'core:save-access-profile', html_entity_decode( $html, ENT_QUOTES, 'UTF-8' ) );
		self::assertStringContainsString( 'data-delete-credential-confirm>Delete</button>', $html );
		self::assertStringContainsString( 'Deleting it returns Fixture public lookup to Anonymous', $html );
		self::assertStringContainsString( 'Connected packages', $html );
		self::assertStringContainsString( 'ran-booster-delete-credential-package-list', $html );
		self::assertMatchesRegularExpression(
			'/<template id="ran-booster-delete-credential-usage-0">[\s\S]+<a class="ran-booster-delete-credential-package-link" href="admin\.php\?page=ran-booster-plugins&amp;package=example%2Fexample\.php">Example Plugin<\/a>/',
			$html
		);
		self::assertMatchesRegularExpression(
			'/<template id="ran-booster-delete-credential-usage-0">[\s\S]+<a class="ran-booster-delete-credential-package-link" href="admin\.php\?page=ran-booster-themes&amp;package=example-theme">Example Theme<\/a>/',
			$html
		);
		self::assertMatchesRegularExpression(
			'/<template id="ran-booster-delete-credential-usage-0">[\s\S]+ran-booster-delete-credential-package-link--unavailable">missing-theme \(not installed\)<\/span>/',
			$html
		);
		self::assertStringNotContainsString( 'Plugin: example/example.php', $html );
		self::assertStringNotContainsString( 'Theme: missing-theme', $html );
		self::assertStringNotContainsString( 'Before deleting a credential', $html );
		self::assertStringNotContainsString( 'Return here and delete the credential after its usage reaches zero.', $html );
	}

	public function test_provider_settings_block_deletion_when_usage_cannot_be_verified(): void {
		$provider                     = $this->provider_without_optional_settings();
		$provider['credential_kinds'] = array(
			array(
				'code'               => 'token',
				'label'              => 'Token',
				'secret_label'       => 'Token',
				'secret_placeholder' => '',
				'fields'             => array(),
			),
		);
		$credential_profiles          = array(
			array(
				'id'            => 'profile_one',
				'label'         => 'Profile one',
				'kind'          => 'token',
				'configuration' => array(),
				'configured'    => true,
				'source'        => 'file',
				'editable'      => true,
				'usage'         => array(
					'available' => false,
					'total'     => null,
					'packages'  => array(),
				),
			),
		);
		$webhook_profiles             = array();
		$secrets_path                 = '/safe/path';
		$provider_view                = 'credentials';

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Usage unavailable', $html );
		self::assertStringContainsString( 'disabled="disabled"', $html );
	}

	public function test_webhook_secret_management_uses_provider_neutral_inventory_and_actions(): void {
		$provider                             = $this->provider_without_optional_settings();
		$provider['code']                     = 'bb';
		$provider['label']                    = 'Bitbucket';
		$provider['webhook_scopes']           = $this->webhook_scopes();
		$provider['capabilities']['webhooks'] = true;
		$credential_profiles                  = array();
		$webhook_profiles                     = array(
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
		);
		$managed_webhook_repositories         = array(
			'available'    => true,
			'owners'       => array( 'workspace', 'other-workspace' ),
			'repositories' => array(
				array( 'target' => 'workspace/one' ),
				array( 'target' => 'workspace/two' ),
			),
		);
		$provider_view                        = 'signing-secrets';

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		// Every emitted view selector must be a real route.
		preg_match_all( '/[?&;](?:amp;)?view=([a-z-]+)|name="view" value="([a-z-]+)"/', $html, $emitted, PREG_SET_ORDER );
		self::assertNotEmpty( $emitted );
		foreach ( $emitted as $match ) {
			self::assertContains( ( $match[1] ?? '' ) !== '' ? $match[1] : ( $match[2] ?? '' ), \RAN\Admin\AdminRoutes::PROVIDER_VIEWS );
		}
		self::assertStringNotContainsString( 'Back to Bitbucket overview', $html );
		$this->assert_flat_profile_layout( $html );
		self::assertStringContainsString( 'id="ran-booster-provider-profile-region"', $html );
		self::assertStringContainsString( '<h2 id="ran-booster-provider-heading" class="ran-booster-page-heading__title" data-ran-booster-provider-profile-focus tabindex="-1">Webhook secrets</h2>', $html );
		self::assertStringContainsString( \RAN\Admin\Component\ButtonClasses::for( 'danger', 'outline' ), $html );
		self::assertStringContainsString( 'Manage the webhook secrets that verify Bitbucket webhook deliveries.', $html );
		self::assertStringContainsString( '>Add webhook secret</a>', $html );
		self::assertStringContainsString( 'ran-booster-provider-management-table--webhook', $html );
		self::assertStringContainsString( '<strong>Workspace hook</strong>', $html );
		self::assertStringContainsString( '<span>Owner · <span class="ran-booster-usage-list__locator-part">workspace</span></span>', $html );
		self::assertStringContainsString( '<span>Repository (no longer offered) · <span class="ran-booster-usage-list__locator-part">workspace/</span><wbr><span class="ran-booster-usage-list__locator-part">one</span></span>', $html );
		self::assertStringContainsString( '>2 packages</td>', $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="delete-webhook-profile"', $html );
		self::assertStringContainsString( 'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:save-webhook-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"', $html );
		self::assertStringContainsString( 'hx-vals="{&quot;ran_booster_interaction[operation]&quot;:&quot;core:delete-webhook-profile&quot;,&quot;ran_booster_interaction[target]&quot;:&quot;core_provider_profiles&quot;}"', $html );
		self::assertSame( 3, substr_count( $html, 'hx-target="#ran-booster-provider-profile-region"' ) );
		self::assertSame( 3, substr_count( $html, 'hx-select="#ran-booster-provider-profile-region"' ) );
		self::assertStringContainsString( 'data-ran-booster-error-target="#ran-booster-webhook-profile-error"', $html );
		self::assertStringContainsString( 'data-ran-booster-error-target="#ran-booster-delete-webhook-profile-error"', $html );
		self::assertStringContainsString( 'id="ran-booster-delete-webhook-profile-error"', $html );
		self::assertStringContainsString( 'value="workspace" data-webhook-profile-id="workspace-hook" disabled="disabled">workspace — already configured</option>', $html );
		self::assertStringContainsString( 'value="workspace/one" data-webhook-profile-id="repository-hook" disabled="disabled">workspace/one — already configured</option>', $html );
		self::assertStringContainsString( '<option value="other-workspace">other-workspace</option>', $html );
		self::assertStringContainsString( '<option value="workspace/two">workspace/two</option>', $html );
		self::assertStringContainsString( 'Remote Git provider webhooks will not be removed.', $html );
		self::assertStringNotContainsString( 'GitHub', $html );
	}

	public function test_empty_credential_and_secret_lists_retain_flat_controls_and_add_actions(): void {
		foreach ( array( 'credentials', 'signing-secrets' ) as $provider_view ) {
			$provider                                = $this->provider_without_optional_settings();
			$provider['credential_kinds']            = array(
				array(
					'code'               => 'token',
					'label'              => 'Token',
					'secret_label'       => 'Token',
					'secret_placeholder' => '',
					'fields'             => array(),
				),
			);
			$provider['webhook_scopes']              = $this->webhook_scopes();
			$provider['capabilities']['credentials'] = true;
			$provider['capabilities']['webhooks']    = true;
			$credential_profiles                     = array();
			$webhook_profiles                        = array();
			$provider_view_data                      = $this->provider_view_data( get_defined_vars() );
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
			extract( $provider_view_data );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$html = (string) ob_get_clean();

			$this->assert_flat_profile_layout( $html );
			self::assertStringContainsString( '<tbody class="ran-booster-provider-management-table__empty">', $html );
			self::assertStringContainsString(
				'credentials' === $provider_view
					? 'No credentials are saved for this Git provider. An expired credential with automatic removal enabled is deleted automatically; use Add credential to save a replacement.'
					: 'No webhook secrets are saved for this Git provider. Use Add webhook secret to save one.',
				$html
			);
			self::assertStringNotContainsString( 'No credentials match the current filters.', $html );
			self::assertStringNotContainsString( 'No webhook secrets match the current filters.', $html );
			self::assertStringContainsString( 'credentials' === $provider_view ? '>Add credential</a>' : '>Add webhook secret</a>', $html );

			$provider_list_state['search'] = 'missing-token';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$filtered_html = (string) ob_get_clean();
			self::assertStringContainsString( 'credentials' === $provider_view ? 'No credentials match the current filters.' : 'No webhook secrets match the current filters.', $filtered_html );
			unset( $provider_list_state );
		}
	}

	public function test_signing_secrets_view_explains_unsupported_provider_with_docs_link(): void {
		$provider_view                        = 'signing-secrets';
		$provider                             = $this->provider_without_optional_settings();
		$provider['label']                    = 'Example Git';
		$provider['capabilities']['webhooks'] = false;
		$credential_profiles                  = array();
		$webhook_profiles                     = array();
		$provider_view_data                   = $this->provider_view_data( get_defined_vars() );
		$provider_view_data['provider_has_webhook_settings'] = false;
		$provider_view_data['has_webhook_settings']          = false;
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-webhook-settings-unsupported', $html );
		self::assertStringContainsString( 'Example Git does not support webhook secrets in Booster.', $html );
		self::assertStringContainsString( 'tab=documentation#ran-booster-push-to-deploy', $html );
		self::assertStringContainsString( '>Read Push-to-Deploy documentation</a>', $html );

		// A webhook-capable provider with unavailable storage shows only the storage-recovery notice, never unsupported.
		$provider['label']                                   = 'GitHub';
		$provider['capabilities']['webhooks']                = true;
		$provider['webhook_scopes']                          = $this->webhook_scopes();
		$secrets_storage_unavailable                         = true;
		$provider_view_data                                  = $this->provider_view_data( get_defined_vars() );
		$provider_view_data['storage_unavailable']           = true;
		$provider_view_data['provider_has_webhook_settings'] = true;
		$provider_view_data['has_webhook_settings']          = false;
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$storage_blocked_html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-provider-storage-notice', $storage_blocked_html );
		self::assertStringNotContainsString( 'data-ran-booster-webhook-settings-unsupported', $storage_blocked_html );
		self::assertStringNotContainsString( 'does not support webhook secrets in Booster.', $storage_blocked_html );
	}

	private function assert_flat_profile_layout( string $html ): void {
		$document        = new \DOMDocument();
		$previous_errors = libxml_use_internal_errors( true );
		try {
			self::assertTrue( $document->loadHTML( $html ) );
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous_errors );
		}
		$xpath   = new \DOMXPath( $document );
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
		self::assertStringNotContainsString( 'Saved credentials use Booster encrypted local storage', $html );
		self::assertStringNotContainsString( 'ran-booster-secrets-location', $html );
	}
}
