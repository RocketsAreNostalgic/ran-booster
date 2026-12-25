<?php
/**
 * View contract tests for Provider Settings webhook setup, readiness notices, and repository inventory.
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
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\AdminRoutes;
use RAN\Admin\Interaction\AdminInteractionTarget;
use RuntimeException;

/** Contracts for Provider Settings webhook management, receiver setup, and repository views. */
final class ProviderSettingsWebhooksAndRepositoriesViewTest extends TroubleshootingViewTestCase {

	private const array MANUAL_POLICIES    = array(
		'automatic' => 0,
		'manual'    => 1,
		'disabled'  => 0,
	);
	private const array AUTOMATIC_POLICIES = array(
		'automatic' => 1,
		'manual'    => 0,
		'disabled'  => 0,
	);
	private const array RETAINED_WEBHOOK   = array(
		'evidence_available'        => true,
		'local_secret_coverage'     => 'repository',
		'branch_package_references' => array(),
	);
	private const array DEFAULT_SETUP      = array(
		'location'                   => 'Repository Settings → Webhooks → Add webhook',
		'event'                      => 'Push event',
		'documentation_url'          => 'https://provider.example/webhooks',
		'delivery_documentation_url' => 'https://provider.example/deliveries',
	);
	private const string REACHABILITY      = 'Keep the webhook receiver URL reachable: do not cache, challenge or transform its requests on this route.';
	private const string GH_CALLBACK       = 'https://example.test/wp-json/ran-booster/v1/webhooks/gh';

	public function test_release_managed_repository_is_visible_but_excluded_from_webhook_composition(): void {
		$provider = $this->provider( 'gh', webhooks: true );
		$input    = array(
			'managed_webhook_repositories' => self::inventory( array(), owners: array() ),
			'provider_repositories'        => self::inventory(
				array(
					array(
						'target'               => 'owner/release-theme',
						'repository_id'        => 'release-repository-42',
						'source'               => 'release_asset',
						'package_count'        => 1,
						'automatic_count'      => 0,
						'package_references'   => array( 'release-theme' ),
						'deployment_policies'  => self::MANUAL_POLICIES,
						'repository_url'       => 'https://github.com/owner/release-theme',
						'webhook_settings_url' => null,
						'retained_webhook'     => self::RETAINED_WEBHOOK,
					),
				),
				owners: array( 'owner' )
			),
			'webhook_assistance_readiness' => $this->site_readiness( 'ready', callback_url: self::GH_CALLBACK, repositories: array() ),
			'secrets_path'                 => '/safe/path',
		);

		$html = $this->render_provider( $provider, 'repositories', $input );
		self::assert_contains_all( $html, array( 'ran-booster-repository-record--release', 'Theme · Releases · 1 package', 'Releases', 'ran-booster-repository-record__management-detail--info">Ignores pushes</span>', 'Manage repository' ) );
		self::assert_omits_all( $html, array( 'Local signing setup is retained for an easier return to Branch.', 'Pushes are ignored.', 'Review webhook cleanup', 'Theme settings', 'source_view=branch', '#ran-booster-branch-readiness', 'ran-booster-repository-record__details' ) );
		self::assertSame( 0, substr_count( $html, 'disabled aria-disabled="true"' ) );

		$input['provider_repositories']['repositories'][0]['retained_webhook']['local_secret_coverage'] = 'none';
		$without_evidence = $this->render_provider( $provider, 'repositories', $input );
		self::assert_contains_all( $without_evidence, array( 'Theme · Releases · 1 package', 'Ignores pushes', 'Manage repository' ) );
		self::assert_omits_all( $without_evidence, array( 'Review webhook cleanup', 'No matching local signing setup is saved.', 'Local signing setup could not be checked.', 'This package ignores pushes.', 'Pushes are ignored.', 'release-source', 'Fixture webhooks' ) );
	}

	/** @param list<string> $codes */
	#[DataProvider( 'readiness_notice_case_provider' )]
	public function test_n5b_provider_readiness_notice_preserves_severity_and_content( array $codes, string $endpoint, string $reason ): void {
		$GLOBALS['ran_booster_webhook_display_test_capabilities'] = array( 'manage_options' => true );
		$GLOBALS['ran_booster_webhook_display_test_multisite']    = false;
		$body    = '' === $reason
			? '<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>Push-to-Deploy is not ready\.</p>\s*</div>'
			: '<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Push-to-Deploy is not ready\.</div>\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>' . $reason . '</p>\s*</div>';
		$pattern = '~<div class="notice notice-warning inline ran-booster-push-deploy__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-assistance-site-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">\s*' . $body . '\s*<svg class="ran-wp-ui-notice__icon"[^>]*>(?:<path [^>]*></path>)+</svg>\s*</div>~';

		try {
			foreach ( array( 'gh', 'bb', 'other' ) as $code ) {
				$html = $this->render_provider(
					$this->provider( $code, webhooks: true ),
					'push-to-deploy',
					array( 'webhook_assistance_readiness' => $this->site_readiness( 'blocked', $codes, $endpoint ) )
				);
				self::assertMatchesRegularExpression( $pattern, $html );
				if ( '' === $reason ) {
					self::assertStringNotContainsString( 'ran-wp-ui-notice__title', $html );
				}
				self::assert_omits_all( $html, array( '<strong>Push-to-Deploy is not ready.</strong>', 'unknown-canary' ) );
			}
		} finally {
			unset( $GLOBALS['ran_booster_webhook_display_test_capabilities'], $GLOBALS['ran_booster_webhook_display_test_multisite'] );
		}
	}

	/** @return iterable<string, array{0: list<string>, 1: string, 2: string}> */
	public static function readiness_notice_case_provider(): iterable {
		// Each reason is the shared webhook-screen sentence carrying its own one link; no trailing link follows.
		$https    = 'This site needs a <a href="[^"]*options-general\.php">public HTTPS URL</a> to receive webhooks; manual updates still work\.';
		$database = 'Webhook setup is paused while Booster&#039;s <a href="[^"]*page=ran-booster&amp;tab=troubleshooting">database storage</a> needs attention\.';

		yield 'database unavailable' => array( array( 'database_unavailable' ), 'https://example.test/hook', $database );
		yield 'secrets storage unavailable' => array( array( 'secrets_storage_unavailable' ), 'https://example.test/hook', 'Webhook setup is paused while <a href="[^"]*page=ran-booster-settings\#ran-booster-storage">secure credential storage</a> is unavailable; public repositories still update manually\.' );
		yield 'managed packages unavailable' => array( array( 'managed_packages_unavailable' ), 'https://example.test/hook', 'Webhook setup is paused because Booster couldn&#039;t read its <a href="[^"]*page=ran-booster-plugins">managed packages</a>\.' );
		yield 'callback requires public https' => array( array( 'callback_requires_public_https' ), 'http://localhost/hook', $https );
		yield 'unknown reason code' => array( array( 'unknown-canary' ), 'https://example.test/hook', '' );
		// A storage failure outranks the address, whose sentence would claim manual updates still work.
		yield 'database failure outranks callback url' => array( array( 'callback_requires_public_https', 'database_unavailable' ), 'http://localhost/hook', $database );
	}

	public function test_n5b_provider_readiness_notice_preserves_placement_and_guards(): void {
		$provider     = $this->provider( 'other', webhooks: true );
		$blocked_view = $this->project_provider_view( $provider, 'push-to-deploy', array( 'webhook_assistance_readiness' => $this->site_readiness( 'blocked', array( 'database_unavailable' ), 'https://example.test/hook' ) ) );

		$push_html = $this->render_view_data( $blocked_view );
		self::assertSame( 1, substr_count( $push_html, 'data-ran-booster-assistance-site-notice' ), 'push-to-deploy' );
		self::assertSame( 1, substr_count( $push_html, '>database storage</a>' ), 'push-to-deploy' );
		$notice = self::assert_matches_and_capture( '~<div class="notice [^"]*" data-ran-booster-assistance-site-notice.*?</svg>\s*</div>~s', $push_html, 'The shared delivery notice is missing from push-to-deploy.' );
		// The notice sits inside the webhook setup card ahead of its setup controls.
		$head = self::assert_matches_and_capture( '~<section id="ran-booster-provider-task-panel".*?<div class="notice [^"]*" data-ran-booster-assistance-site-notice~s', $push_html, 'The shared delivery notice does not sit in the push-to-deploy panel.' );
		self::assertStringContainsString( 'data-ran-booster-receiver-setup', $head, 'push-to-deploy' );
		self::assertStringNotContainsString( 'ran-booster-webhook-endpoint', $head, 'push-to-deploy' );
		self::assertStringContainsString( 'notice-warning', $notice, 'push-to-deploy' );

		$repositories_html = $this->render_view_data( array_merge( $blocked_view, array( 'provider_task' => 'repositories' ) ) );
		self::assert_omits_all( $repositories_html, array( 'data-ran-booster-assistance-site-notice', 'Push-to-Deploy is not ready' ) );

		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $this->render_provider( $provider, 'push-to-deploy', array( 'webhook_assistance_readiness' => $this->site_readiness( 'ready' ) ) ) );

		$view_data = $this->project_provider_view( $provider, 'push-to-deploy', array( 'webhook_assistance_readiness' => array() ) );
		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $this->render_view_data( $view_data ) );

		$view_data['webhook_assistance_provider_capable'] = true;
		$view_data['repository_integration_available']    = false;
		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $this->render_view_data( $view_data ) );
		$view_data['repository_integration_available'] = true;
		$view_data['provider_view']                    = 'credentials';
		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $this->render_view_data( $view_data ) );
		$view_data['provider_view']           = 'overview';
		$view_data['provider_task']           = 'repositories';
		$view_data['requested_repository_id'] = 'missing';
		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $this->render_view_data( $view_data ) );
	}

	public function test_receiver_puts_automated_and_manual_setup_in_one_tabbed_card(): void {
		$ready = $this->site_readiness( 'ready', callback_url: self::GH_CALLBACK, repositories: array() );
		$html  = $this->render_provider_panels( $ready, $this->branch_and_release_repositories() )['push-to-deploy'];

		// The panels are the native fallback: no server tab roles. The script moves them into public WordPress UI Tabs, which own the tab roles, selection and keyboard.
		// With JavaScript the manual panel waits hidden for the tabs; without it both panels show.
		self::assert_contains_all(
			$html,
			array(
				'<section id="ran-booster-receiver-setup" class="ran-booster-settings-section ran-booster-card ran-booster-provider-receiver" data-ran-booster-card="provider" data-ran-booster-receiver-setup><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">',
				'<div class="ran-booster-provider-receiver__tabs" data-ran-booster-receiver-tabs data-ran-booster-receiver-tabs-label="Webhook setup">',
				'<div class="ran-booster-provider-receiver__panel" data-ran-booster-receiver-panel="automated" data-ran-booster-receiver-panel-label="Automated setup">',
				'<div class="ran-booster-provider-receiver__panel hide-if-js" data-ran-booster-receiver-panel="manual" data-ran-booster-receiver-panel-label="Manual setup">',
				'Updates a Branch package on this site when you push to its branch on Fixture, via a webhook trigger.',
			)
		);
		// The reachability sentence is a plain paragraph in the manual disclosure body; the orphan line and its Learn more link are gone from the panel top.
		self::assert_omits_all( $html, array( 'data-ran-booster-assistance-site-notice', 'Automated setup</h5>', 'Manual setup</h5>', 'Booster can set up and check a webhook', 'role="tablist"', 'role="tab"', 'role="tabpanel"', 'data-ran-booster-receiver-tab=', 'Pushes are ignored', 'Webhook signatures authorize deployment', 'Keep this URL reachable', 'about keeping the webhook receiver URL reachable', 'This Git provider uses one shared receiver on this site.' ) );
		// The tabs script restores the fallback only before a swap; it relies on htmx never snapshotting this region.
		self::assertMatchesRegularExpression( '~id="ran-booster-provider-tasks"[^>]*hx-history="false"~', $html );
		self::assertSame( 2, preg_match_all( '~<div class="ran-booster-provider-receiver__panel[^"]*" data-ran-booster-receiver-panel="[a-z]+" data-ran-booster-receiver-panel-label="[^"]+">~', $html ) );
		// Both panels are direct children of the tabs container, which closes after the manual panel.
		self::assertMatchesRegularExpression( '~<div class="ran-booster-provider-receiver__tabs"[^>]*>\s*<div class="ran-booster-provider-receiver__panel" data-ran-booster-receiver-panel="automated".*?</form>\s*</div>\s*<div class="ran-booster-provider-receiver__panel hide-if-js" data-ran-booster-receiver-panel="manual".*?</details></div>\s*</div>\s*</div>\s*</div></div></section>~s', $html, 'The receiver panels are not the two children of the tabs container.' );
		self::assertMatchesRegularExpression( '~<label for="ran-booster-receiver-repository">Repository \(required\)</label>\s*<select id="ran-booster-receiver-repository" name="repository" required~', $html );

		$form = self::assert_matches_and_capture( '~<form class="ran-booster-provider-receiver__form" method="get" action="[^"]*">(.*?)</form>~s', $html, 'The automated setup form is missing.' );
		self::assert_contains_all( $form, array( 'name="page" value="ran-booster"', 'name="tab" value="gh"', 'name="panel" value="repositories"', '<option value="">Choose a repository</option>' ) );
		self::assert_omits_all( $form, array( 'name="repository_view"', '🟢' ) );
		self::assertMatchesRegularExpression( '~<option value="branch-1" data-ran-booster-webhook-set="false">\s*owner/branch-repo\s*</option>~', $form );
		// Owner decision (2026-11-16): releases-only repositories are listed but not selectable.
		self::assertMatchesRegularExpression( '~<option value="release-1" data-ran-booster-webhook-set="false" disabled>\s*owner/release-repo — Push-to-Deploy ineligible\s*</option>~u', $form );
		self::assertMatchesRegularExpression( '~<button type="submit" class="ran-wp-ui-reset-button [^"]*" data-ran-booster-receiver-submit>Manage webhook</button>~', $form );

		// Order: the tabs container, the automated panel (line before the select), then the manual panel (line first) and Payload URL.
		self::assert_in_order( $html, array( 'data-ran-booster-receiver-tabs ', 'data-ran-booster-receiver-panel="automated"', 'Booster can set up a Push-to-Deploy webhook for you. Choose a repository below to get started.', '<select id="ran-booster-receiver-repository"', 'data-ran-booster-receiver-panel="manual"', 'Generate a webhook for Push-to-Deploy manually using these values. Use a unique generated secret for each repository.', 'Payload URL' ) );

		$disclosure = self::assert_matches_and_capture( '~data-ran-booster-ui-disclosure="provider-webhook-setup"[^>]*>\s*(<details[^>]*>.*?</details>)~s', $html, 'The manual setup disclosure was not rendered.' );
		self::assertSame( 1, substr_count( $html, self::REACHABILITY ) );
		self::assertSame( 1, substr_count( $disclosure, self::REACHABILITY ) );
		self::assertStringContainsString( 'ran-booster-provider-disclosure__body', $disclosure );
		self::assertSame( 1, preg_match( '~</ol>\s*<p>' . preg_quote( self::REACHABILITY, '~' ) . '</p>\s*<p>For timeouts and failed responses~', $disclosure ) );
		self::assertSame( 0, preg_match( '~<li>[^<]*Keep the webhook receiver URL reachable~', $html ) );
		self::assert_in_order( $html, array( 'data-ran-booster-receiver-panel="manual"', self::REACHABILITY ) );
		self::assertMatchesRegularExpression( '~data-ran-booster-receiver-panel="manual"[^>]*>\s*<p class="ran-booster-section__description">Generate a webhook for Push-to-Deploy manually using these values\.~', $html );
		self::assertMatchesRegularExpression( '~data-ran-booster-receiver-panel="automated"[^>]*>\s*<p class="ran-booster-section__description">Booster can set up a Push-to-Deploy webhook for you\. Choose a repository below to get started\.</p>\s*<form~', $html );
		// Standing guidance is plain description text, never a notice.
		if ( preg_match_all( '~<div class="notice [^"]*ran-wp-ui-notice[^"]*".*?</div>\s*(?:<svg.*?</svg>\s*)?</div>~s', $html, $notices ) ) {
			foreach ( $notices[0] as $notice_html ) {
				self::assert_omits_all( $notice_html, array( 'Webhook signatures authorize deployment', 'do not cache, challenge or transform' ) );
			}
		}

		$manual_only_panels = array(
			$this->render_provider_panels( $ready, array() )['push-to-deploy'],
			$this->render_provider_panels(
				$ready,
				$this->branch_and_release_repositories(),
				static fn ( array $data ): array => array_merge( $data, array( 'webhook_management' => null ) )
			)['push-to-deploy'],
		);
		foreach ( $manual_only_panels as $manual_only ) {
			self::assert_contains_all( $manual_only, array( '<div class="ran-booster-provider-receiver__panel">', 'Payload URL' ) );
			self::assert_omits_all( $manual_only, array( 'data-ran-booster-receiver-tabs', 'data-ran-booster-receiver-panel', 'hide-if-js', 'Automated setup', 'data-ran-booster-receiver-submit' ) );
		}
	}

	public function test_receiver_marks_repositories_with_a_recorded_identified_webhook(): void {
		$ready        = $this->site_readiness( 'ready', callback_url: self::GH_CALLBACK, repositories: array() );
		$with_records = static function ( array $data ): array {
			$flags = array(
				'branch-1'  => array( true, true ),
				'release-1' => array( true, false ),
			);
			foreach ( $data['repository_table_rows'] as $index => $row ) {
				$flag = $flags[ $row['repository_id'] ] ?? null;
				if ( null === $flag ) {
					continue;
				}
				$data['repository_table_rows'][ $index ]['details'] = array(
					array(
						'key'        => 'core:webhook-recorded-status',
						'label'      => 'Recorded hook status',
						'value'      => 'Configured',
						'recorded'   => $flag[0],
						'identified' => $flag[1],
					),
				);
			}

			return $data;
		};
		$html         = $this->render_provider_panels( $ready, $this->branch_and_release_repositories(), $with_records )['push-to-deploy'];

		self::assertStringContainsString( 'data-ran-booster-webhook-set="true">', $html );
		// Plain option text: no colour emoji, which option text cannot style and screen readers announce as noise.
		self::assertMatchesRegularExpression( '~<option value="branch-1" data-ran-booster-webhook-set="true">\s*owner/branch-repo — webhook set up\s*</option>~u', $html );
		self::assertMatchesRegularExpression( '~<option value="release-1" data-ran-booster-webhook-set="false" disabled>\s*owner/release-repo — Push-to-Deploy ineligible\s*</option>~u', $html );
		self::assertStringNotContainsString( '🟢', $html );
		self::assertSame( 1, substr_count( $html, ' — webhook set up' ) );
	}

	public function test_push_to_deploy_panel_leads_with_the_notice_and_holds_readiness_setup_secrets_and_activity(): void {
		$blocked = $this->site_readiness( 'blocked', array( 'callback_requires_public_https' ), 'http://localhost:10013/wp-json/ran-booster/v1/webhooks/gh', array() );
		$panels  = $this->render_provider_panels( $blocked, $this->branch_and_release_repositories() );
		$html    = $panels['push-to-deploy'];

		self::assert_in_order( $html, array( 'ran-booster-push-readiness__list', 'data-ran-booster-receiver-setup', 'data-ran-booster-assistance-site-notice', 'id="ran-booster-webhook-secrets-heading"', 'ran-booster-standalone-link-row' ) );
		self::assert_in_order( $html, array( 'id="ran-booster-provider-task-panel"', 'View activity' ) );
		self::assertSame( 1, substr_count( $html, 'View activity' ) );
		self::assertStringNotContainsString( 'View activity', $panels['repositories'] );
		self::assert_contains_all( $html, array( '<p class="ran-booster-standalone-link-row"><a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">View activity</a></p>', 'notice-warning', 'Not ready for Git provider delivery' ) );
		self::assert_omits_all( $html, array( 'notice-info', 'Review repositories', 'ran-booster-provider-task-actions', 'Release packages recorded', 'Release workflow observations', 'public HTTPS address', 'Review WordPress URLs' ) );
		// The site reason appears once, in the Push-to-Deploy notice only; the Webhook receiver row shows its status value.
		self::assertSame( 1, substr_count( $html, 'public HTTPS URL' ) );
		self::assertStringContainsString( 'This site needs a ', self::assert_matches_and_capture( '~data-ran-booster-assistance-site-notice.*?</svg>\s*</div>~s', $html, 'The notice is missing.' ) );

		$ready_html = $this->render_provider_panels( $this->site_readiness( 'ready', repositories: array() ), $this->branch_and_release_repositories() )['push-to-deploy'];
		self::assert_omits_all( $ready_html, array( 'public HTTPS URL', 'data-ran-booster-assistance-site-notice' ) );
		self::assert_in_order( $ready_html, array( 'data-ran-booster-receiver-setup', 'id="ran-booster-webhook-secrets-heading"', 'ran-booster-standalone-link-row' ) );
		self::assertSame( 1, substr_count( $ready_html, 'View activity' ) );
	}

	public function test_provider_settings_explains_blocked_local_assisted_hook_setup(): void {
		$provider = $this->provider( 'gh', webhooks: true, extra: array( 'webhook_setup' => self::DEFAULT_SETUP ) );
		$input    = array(
			'managed_webhook_repositories' => self::inventory(
				array(
					array(
						'target'               => 'owner/example',
						'repository_id'        => 'repo-42',
						'package_count'        => 1,
						'automatic_count'      => 1,
						'package_references'   => array( 'plugin/example.php' ),
						'deployment_policies'  => self::AUTOMATIC_POLICIES,
						'repository_url'       => 'https://github.com/owner/example',
						'webhook_settings_url' => 'https://github.com/owner/example/settings/hooks',
					),
				)
			),
			'webhook_assistance_readiness' => $this->site_readiness(
				'blocked',
				array( 'callback_requires_public_https' ),
				'http://localhost:10443/wp-json/ran-booster/v1/webhooks/gh',
				array(
					array(
						'provider_code'         => 'gh',
						'repository_id'         => null,
						'repository'            => 'owner/example',
						'deployment_policies'   => self::AUTOMATIC_POLICIES,
						'reason_codes'          => array( 'repository_identity_conflict' ),
						'local_secret_coverage' => 'shared',
						'eligible'              => false,
					),
				)
			),
			'secrets_path'                 => '/safe/path',
		);

		$html = $this->render_provider( $provider, 'repositories', $input );
		self::assert_contains_all( $html, array( 'Owner secret', 'These packages disagree about this repository&#039;s name or ID.' ) );
		self::assert_omits_all( $html, array( 'data-ran-booster-assistance-site-notice', 'Push-to-Deploy is not ready', 'Review record', 'Managed packages for this repository disagree about its provider identity.', '>Manage webhook</button>', 'aria-describedby="ran-booster-provider-readiness-reason-0 ran-booster-provider-readiness-reason-0-site"', 'assisted_repository=repo-42' ) );

		unset( $input['webhook_assistance_readiness']['repositories'][0]['reason_codes'] );
		$input['webhook_assistance_readiness']['repositories'][0]['repository_id']      = 'repo-42';
		$input['webhook_assistance_readiness']['repositories'][0]['package_references'] = array( 'plugin/example.php' );
		$input['requested_repository_id'] = 'repo-42';
		$input['repository_view']         = 'branch';

		$repository_html = $this->render_provider( $provider, 'repositories', $input );
		self::assert_contains_all( $repository_html, array( '>Push-to-Deploy</h3>', 'id="ran-booster-repository-webhook-site-notice"' ) );
		self::assertMatchesRegularExpression( '~<p>This site needs a (?:<a href="[^"]*">)?public HTTPS URL(?:</a>)? to receive webhooks; manual updates still work\.</p>~', $repository_html );
		self::assertStringNotContainsString( 'data-ran-booster-manual-setup-inline', $repository_html );

		$input['webhook_assistance_readiness'] = null;
		$unknown_readiness_html                = $this->render_provider( $provider, 'repositories', $input );
		self::assertStringContainsString( '<p>Booster can&#039;t manage this webhook here.</p>', $unknown_readiness_html );
		self::assert_omits_all( $unknown_readiness_html, array( 'public HTTPS URL', 'This site is not ready to receive Git provider deliveries.' ) );
	}

	public function test_provider_branch_view_preserves_the_webhook_controls_output(): void {
		$html = $this->render_provider( $this->provider(), 'repositories', $this->branch_detail_input( array( 'package_count' => 1 ) ), array( 'webhook_management' => $this->void_webhook_controls_stub() ) );

		self::assertStringContainsString( '<div data-test-webhook-controls>Webhook controls</div>', $html );
		self::assertStringNotContainsString( 'Repository webhook management is temporarily unavailable', $html );
	}

	public function test_repository_detail_page_contains_the_region_its_webhook_forms_target(): void {
		$html = $this->render_provider( $this->provider(), 'repositories', $this->branch_detail_input( array( 'package_count' => 1 ) ), array( 'webhook_management' => $this->void_webhook_controls_stub() ) );

		// The webhook panel's enhanced forms swap this region; without it htmx sends nothing.
		$region = AdminInteractionTarget::PROVIDER_REPOSITORIES->element_id();
		$xpath  = $this->xpath( $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="' . $region . '"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="' . $region . '"]//div[@data-test-webhook-controls])' ) );
	}

	#[DataProvider( 'provider_webhook_deduplication_mode_provider' )]
	public function test_provider_webhooks_only_deduplicates_a_surviving_matching_panel_link( string $mode, float $expected_panel_links, bool $expects_fallback_link ): void {
		$url       = 'https://forge.example.test/owner/example/settings/hooks';
		$providers = array(
			'gh'      => 'GitHub',
			'bb'      => 'Bitbucket',
			'fixture' => 'Fixture Forge',
		);

		foreach ( $providers as $provider_code => $label ) {
			$view_data                                       = $this->project_provider_view( $this->provider( $provider_code, $label ), 'repositories', $this->branch_detail_input() );
			$view_data['selected_repository_row']['actions'] = 'no_outer' === $mode ? array() : array(
				'core:provider-webhooks' => array(
					'key'      => 'core:provider-webhooks',
					'label'    => 'Legacy action',
					'type'     => 'post' === $mode ? 'post' : 'link',
					'url'      => 'internal' === $mode ? 'https://example.test/admin.php' : $url,
					'disabled' => 'disabled' === $mode,
					'external' => 'internal' !== $mode,
					'hidden'   => array( '_wpnonce' => 'fixture-nonce' ),
				),
			);
			$view_data['webhook_management']                 = new class( $provider_code, $mode, $url ) {
				public function __construct( private string $provider_code, private string $mode, private string $url ) {}

				public function has_management_capability( string $provider_code ): bool {
					TestCase::assertSame( $this->provider_code, $provider_code );
					return 'absent' !== $this->mode;
				}

				public function render_repository_webhook_setup( string $provider_code, string $repository_id, string $return_url, bool $has_branch_consumer, string $repository ): ?string {
					TestCase::assertSame( $this->provider_code, $provider_code );
					TestCase::assertSame( 'repo-42', $repository_id );
					TestCase::assertStringContainsString( 'panel=repositories', $return_url );
					TestCase::assertStringContainsString( 'repository=repo-42', $return_url );
					TestCase::assertStringNotContainsString( 'repository_view', $return_url );
					TestCase::assertTrue( $has_branch_consumer );
					TestCase::assertSame( 'owner/example', $repository );
					if ( 'throws' === $this->mode ) {
						echo 'Discarded partial output';
						throw new RuntimeException( 'Fixture panel failure' );
					}
					if ( 'empty' === $this->mode ) {
						echo '  ';
						return $this->url;
					}
					echo '<div data-test-webhook-controls>Retained native controls';
					$panel_url = 'different' === $this->mode ? 'https://other.example.test/hooks' : $this->url;
					if ( 'no_link' !== $this->mode ) {
						echo '<a href="' . esc_url( $panel_url ) . '">Panel destination</a>';
					}
					echo '</div>';
					return 'no_link' === $this->mode ? null : $panel_url;
				}
			};

			$html = $this->render_view_data( $view_data );
			self::assertSame( 1, substr_count( $html, 'href="' . $url . '"' ) );
			self::assertStringNotContainsString( 'Discarded partial output', $html );
			self::assertSame( $expected_panel_links, $this->xpath( $html )->evaluate( 'count(//div[@data-test-webhook-controls]/a)' ) );
			if ( $expects_fallback_link ) {
				self::assert_contains_all( $html, array( 'Manage repo webhooks on ' . $label, '<span aria-hidden="true">↗</span>', 'target="_blank" rel="noopener noreferrer"' ) );
			}
			if ( 'disabled' === $mode ) {
				self::assertStringContainsString( 'disabled aria-disabled="true">Legacy action</button>', $html );
			} elseif ( 'post' === $mode ) {
				self::assert_contains_all( $html, array( 'name="_wpnonce" value="fixture-nonce"', 'type="submit" class="ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-outline">Legacy action</button>' ) );
			}
		}
	}

	/** @return iterable<string, array{0: string, 1: float, 2: bool}> */
	public static function provider_webhook_deduplication_mode_provider(): iterable {
		yield 'same destination link' => array( 'same', 1.0, false );
		yield 'different destination link' => array( 'different', 1.0, true );
		yield 'panel omits link' => array( 'no_link', 0.0, true );
		yield 'panel outputs whitespace only' => array( 'empty', 0.0, true );
		yield 'panel throws after partial output' => array( 'throws', 0.0, true );
		yield 'provider lacks management capability' => array( 'absent', 0.0, true );
		yield 'no outer provider action' => array( 'no_outer', 1.0, false );
		yield 'disabled legacy outer action' => array( 'disabled', 1.0, false );
		yield 'post legacy outer action' => array( 'post', 1.0, false );
		yield 'internal legacy outer action' => array( 'internal', 1.0, false );
	}

	public function test_webhook_security_notice_preserves_content_and_provider_guards(): void {
		$view_data                           = $this->project_provider_view( $this->provider( webhooks: true ), 'push-to-deploy' );
		$view_data['webhook_operations_url'] = 'https://example.test/guide?one=1&two="safe"';

		foreach ( array( 'gh', 'bb', 'other' ) as $provider_code ) {
			$view_data['provider']['code'] = $provider_code;
			$html                          = $this->render_view_data( $view_data );
			self::assert_omits_all( $html, array( 'Webhook signatures authorize deployment', 'notice-info', 'Keep this URL reachable: do not cache, challenge or transform its requests.', 'about keeping the webhook receiver URL reachable', 'notice-warning' ) );
			self::assertSame( 1, substr_count( $html, self::REACHABILITY ) );
			// The troubleshooting sentence and the operations guide moved into the manual setup disclosure (inline when the provider has no setup metadata).
			$guidance = 1 === preg_match( '~data-ran-booster-ui-disclosure="provider-webhook-setup"[^>]*>\s*(<details.*?</details>)~s', $html, $disclosure ) ? $disclosure[1] : $html;
			self::assertStringContainsString( 'For timeouts and failed responses, compare Git provider delivery history with the Git provider request ID in Booster Activity.', $guidance );
			self::assertMatchesRegularExpression( '~<a href="https://example\.test/guide\?one=1&amp;two=&quot;safe&quot;" target="_blank" rel="noopener noreferrer">Read the webhook operations guide <span aria-hidden="true">~', $guidance );
			self::assertSame( 1, substr_count( $html, 'Read the webhook operations guide' ) );
			self::assertSame( 1, substr_count( $html, 'Git provider request ID in Booster Activity' ) );
		}

		$removed_notice             = 'Webhook signatures authorize deployment; they do not protect your host from traffic.';
		$view_data['provider_task'] = 'repositories';
		self::assertStringNotContainsString( $removed_notice, $this->render_view_data( $view_data ) );
		$view_data['provider_task']                        = 'push-to-deploy';
		$view_data['provider']['capabilities']['webhooks'] = false;
		self::assertStringNotContainsString( $removed_notice, $this->render_view_data( $view_data ) );
		$view_data['provider']['capabilities']['webhooks'] = true;
		$view_data['repository_integration_available']     = false;
		self::assertStringNotContainsString( $removed_notice, $this->render_view_data( $view_data ) );
		$view_data['repository_integration_available'] = true;
		$view_data['provider_view']                    = 'credentials';
		self::assertStringNotContainsString( $removed_notice, $this->render_view_data( $view_data ) );
	}

	public function test_provider_task_navigation_selects_status_setup_and_empty_repositories(): void {
		$provider = $this->provider(
			'bb',
			'Bitbucket',
			true,
			array(
				'webhook_setup' => array(
					'location'                   => 'Repository settings → Webhooks',
					'event'                      => 'Repository push',
					'documentation_url'          => 'https://provider.example/bitbucket-webhooks',
					'delivery_documentation_url' => 'https://provider.example/bitbucket-deliveries',
				),
			)
		);
		$input    = array(
			'managed_webhook_repositories' => self::inventory( array() ),
			'webhook_assistance_readiness' => $this->site_readiness( 'ready', callback_url: 'https://example.test/wp-json/ran-booster/v1/webhooks/bb', repositories: array() ),
			'provider_repositories'        => self::inventory(
				array(
					array(
						'target'                    => 'workspace/partial',
						'repository_id'             => 'partial-1',
						'source'                    => 'mixed',
						'package_references'        => array( 'branch/package.php', 'release/package.php' ),
						'package_summaries'         => array( self::package_summary( 'branch/package.php', 'Branch package', 'https://example.test/branch-package', 'branch', 'main' ) ),
						'package_summaries_omitted' => 1,
					),
				)
			),
		);

		$default_html = $this->render_provider( $provider, 'repositories', $input );
		self::assert_contains_all( $default_html, array( 'id="ran-booster-provider-tasks"', 'data-ran-booster-ui-navigation="thin"', 'hx-target="#ran-booster-provider-task-panel"', 'hx-select="#ran-booster-provider-task-panel"', 'hx-swap="outerHTML transition:false show:none"', 'hx-push-url="true"', 'hx-history="false"', 'hx-sync="this:replace"', 'data-ran-booster-provider-task-progress', 'data-ran-booster-provider-task-error' ) );
		self::assertSame( 2, substr_count( $default_html, 'hx-get="admin.php?page=ran-booster&amp;tab=bb&amp;panel=' ) );
		self::assertSame( 3, substr_count( $default_html, 'data-ran-booster-provider-task="' ) );
		self::assertSame( 1, substr_count( $default_html, 'hx-boost="true"' ) );
		$task_links = $this->xpath( $default_html )->query( '//ul[contains(concat(" ", normalize-space(@class), " "), " filter-links ")]/li/a[@data-ran-booster-provider-task]' );
		self::assertInstanceOf( DOMNodeList::class, $task_links );
		self::assertSame( 2, $task_links->length );
		self::assertMatchesRegularExpression( '/<nav class="ran-booster-provider-task-tabs"[\s\S]+data-ran-booster-provider-task-progress[\s\S]+<\/nav>/', $default_html );
		self::assertMatchesRegularExpression( '/panel=repositories"[^>]+data-ran-booster-provider-task="repositories"[^>]+aria-current="page">Repositories<\/a>/', $default_html );
		self::assert_omits_all( $default_html, array( 'panel=status', 'panel=webhook-receiver', 'id="ran-booster-provider-status-heading"', 'Release packages recorded', 'workflows need review', 'Repository hooks', 'id="ran-booster-webhook-instructions-heading"' ) );

		$setup_html = $this->render_provider( $provider, 'push-to-deploy', $input );
		// Only the task navigation is boosted; the manual setup disclosure carries no internal link.
		self::assertSame( 1, substr_count( $setup_html, 'hx-boost="true"' ) );
		self::assertMatchesRegularExpression( '/id="ran-booster-provider-task-tab-push-to-deploy"[^>]+panel=push-to-deploy"[^>]+data-ran-booster-provider-task="push-to-deploy"[^>]+aria-current="page">Push-to-Deploy<\/a>/', $setup_html );
		self::assert_contains_all( $setup_html, array( 'aria-labelledby="ran-booster-provider-task-tab-push-to-deploy"', 'Updates a Branch package on this site when you push to its branch on Bitbucket, via a webhook trigger.', 'id="ran-booster-webhook-secrets-heading"', 'data-ran-booster-ui-disclosure="provider-push-readiness"', '<span data-ran-booster-ui-disclosure-heading="h4">Readiness</span>', '<span class="ran-booster-push-readiness-disclosure__summary">No webhook secret yet</span>', 'panel=repositories', 'Payload URL', 'application/json', 'Repository push', 'Open Bitbucket instructions', 'Detailed manual setup and troubleshooting' ) );
		self::assert_omits_all( $setup_html, array( 'id="ran-booster-webhook-instructions-heading"', 'This Git provider uses one shared receiver on this site.', 'Manage repositories', 'Choose a webhook secret', 'Manage webhook automatically', 'enable Automatic from package settings', 'GitHub' ) );

		$input['provider_repositories'] = self::inventory( array() );
		$repositories_html              = $this->render_provider( $provider, 'repositories', $input );
		self::assertSame( 1, substr_count( $repositories_html, 'hx-boost="true"' ) );
		self::assertMatchesRegularExpression( '/panel=repositories"[^>]+data-ran-booster-provider-task="repositories"[^>]+aria-current="page">Repositories<\/a>/', $repositories_html );
		self::assert_contains_all( $repositories_html, array( '<h4 id="ran-booster-managed-webhook-repositories-heading" class="ran-booster-section__title">Managed repositories</h4>', 'No managed Bitbucket repositories are available yet.', 'page=ran-booster-plugins-create&amp;provider=bb', 'page=ran-booster-themes-create&amp;provider=bb' ) );
		self::assertMatchesRegularExpression( '~width="15" height="15"[^>]*>.*?</svg><span>Install a plugin</span></a>~s', $repositories_html );
		self::assertMatchesRegularExpression( '~width="15" height="15"[^>]*>.*?</svg><span>Install a theme</span></a>~s', $repositories_html );
		self::assert_omits_all( $repositories_html, array( 'Assisted Hooks', 'GitHub' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_provider_repositories_keeps_incomplete_inventory_warning_and_omits_removed_status_counts(): void {
		$view_data = $this->project_provider_view(
			$this->provider(),
			'repositories',
			array(
				'provider_repositories' => self::inventory(
					array(
						array(
							'target'                    => 'owner/releases',
							'repository_id'             => 'release-42',
							'source'                    => 'release_asset',
							'package_references'        => array( 'first/plugin.php', 'second/plugin.php' ),
							'package_summaries'         => array( self::package_summary( 'first/plugin.php', 'First plugin', 'https://example.test/first', 'release_asset' ) ),
							'package_summaries_omitted' => 1,
						),
					)
				),
			)
		);

		self::assertTrue( $view_data['repository_inventory_available'] );
		self::assertArrayNotHasKey( 'repository_integration_summary', $view_data );

		$html = $this->render_view_data( $view_data );
		self::assertStringContainsString( 'Package inventory incomplete', $html );
		self::assert_omits_all( $html, array( 'Release packages recorded', 'Release workflow observations', '0 workflows need review', 'observation shown needs review', 'observations shown need review' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_provider_repository_detail_keeps_supplied_workflow_observation_while_overview_omits_status_counts(): void {
		$provider = $this->provider( webhooks: true );
		$input    = array(
			'provider_repositories' => self::inventory(
				array(
					array(
						'target'            => 'owner/release',
						'repository_id'     => 'release-42',
						'source'            => 'release_asset',
						'package_summaries' => array( self::package_summary( 'release/plugin.php', 'Release plugin', 'https://example.test/release-settings', 'release_asset' ) ),
						'retained_webhook'  => self::RETAINED_WEBHOOK,
					),
				)
			),
		);
		$GLOBALS['ran_booster_admin_view_filters']['ran_booster_provider_repository_rows'][] = static function ( array $rows ): array {
			$rows['release-42']['details'][] = array(
				'key'            => 'fixture:workflow-review',
				'label'          => 'Workflow observation',
				'value'          => 'Review retained workflow',
				'tone'           => 'warning',
				'category'       => 'release_workflow',
				'review_summary' => true,
			);
			return $rows;
		};

		$push_html = $this->render_provider( $provider, 'push-to-deploy', $input );
		self::assert_omits_all( $push_html, array( 'Release packages recorded', 'Release workflow observations', '0 workflows need review' ) );
		self::assertSame( 1, substr_count( $push_html, 'View activity' ) );

		$repository_html = $this->render_provider( $provider, 'repositories', array_merge( $input, array( 'requested_repository_id' => 'release-42' ) ) );
		self::assert_contains_all( $repository_html, array( 'Review retained workflow', 'https://example.test/release-settings' ) );
		self::assertStringNotContainsString( 'Back to repositories', $repository_html );
	}

	#[DataProvider( 'empty_inventory_availability_provider' )]
	public function test_provider_repositories_distinguishes_empty_unavailable_and_partial_inventory( bool $available ): void {
		$provider = $this->provider( webhooks: true );
		$input    = array( 'provider_repositories' => self::inventory( array(), $available ) );

		$repositories_html         = $this->render_provider( $provider, 'repositories', $input );
		$expected_unavailable_link = '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">Managed repository status</a> is temporarily unavailable.';
		self::assertSame( ! $available, str_contains( $repositories_html, $expected_unavailable_link ) );
		self::assertStringNotContainsString( 'Repository inventory', $repositories_html );

		$push_html = $this->render_provider( $provider, 'push-to-deploy', $input );
		self::assertStringContainsString( 'Readiness not assessed', $push_html );
		self::assert_omits_all( $push_html, array( 'Release packages recorded', 'workflows need review', 'Repository hooks', 'Repository inventory is unavailable; shown records may be incomplete.' ) );
	}

	/** @return iterable<string, array{0: bool}> */
	public static function empty_inventory_availability_provider(): iterable {
		yield 'available' => array( true );
		yield 'unavailable' => array( false );
	}

	#[DataProvider( 'webhook_capability_provider' )]
	public function test_provider_repositories_shows_incomplete_inventory_note_with_saved_records_even_without_webhooks( bool $webhooks_capable ): void {
		$html                     = $this->render_provider(
			$this->provider( webhooks: $webhooks_capable ),
			'repositories',
			array(
				'provider_repositories' => self::inventory(
					array(
						array(
							'target'              => 'owner/saved-record',
							'repository_id'       => 'saved-1',
							'source'              => 'branch',
							'package_references'  => array( 'saved/saved.php' ),
							'automatic_count'     => 0,
							'deployment_policies' => self::MANUAL_POLICIES,
						),
					),
					false
				),
			)
		);
		$expected_incomplete_note = '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">Repository inventory</a> is unavailable; shown records may be incomplete.';

		self::assert_contains_all( $html, array( 'owner/saved-record', $expected_incomplete_note ) );
		self::assertStringNotContainsString( 'Managed repository status', $html );
		self::assert_in_order( $html, array( $expected_incomplete_note, 'ran-booster-collection' ) );
	}

	/** @return iterable<string, array{0: bool}> */
	public static function webhook_capability_provider(): iterable {
		yield 'webhooks enabled' => array( true );
		yield 'webhooks disabled' => array( false );
	}

	#[DataProvider( 'manual_guidance_state_provider' )]
	public function test_receiver_manual_guidance_keeps_external_links_without_an_internal_repositories_link(
		string $state,
		int $manage_links,
		float $details_count,
		float $doc_links,
		float $delivery_links,
		int $external_links
	): void {
		$providers = array(
			'gh'      => array( 'GitHub', 'https://docs.github.com/en/webhooks/using-webhooks/creating-webhooks#creating-a-repository-webhook', 'https://docs.github.com/en/webhooks/testing-and-troubleshooting-webhooks/viewing-webhook-deliveries' ),
			'bb'      => array( 'Bitbucket', 'https://support.atlassian.com/bitbucket-cloud/docs/manage-webhooks/', 'https://support.atlassian.com/bitbucket-cloud/docs/troubleshoot-webhooks/' ),
			'fixture' => array( 'Fixture Forge', 'https://forge.example.test/setup', 'https://forge.example.test/deliveries' ),
		);

		foreach ( $providers as $code => list( $label, $documentation_url, $delivery_url ) ) {
			$webhook_setup = 'absent' === $state ? null : array(
				'location'                   => 'Repository settings',
				'event'                      => 'Push',
				'documentation_url'          => $documentation_url,
				'delivery_documentation_url' => 'same' === $state ? $documentation_url : $delivery_url,
			);
			$payload_url   = 'https://example.com/wp-json/ran-booster/v1/webhooks/' . $code;
			$view_data     = $this->project_provider_view(
				$this->provider( $code, $label, true, array( 'webhook_setup' => $webhook_setup ) ),
				'push-to-deploy',
				array( 'webhook_assistance_readiness' => $this->site_readiness( 'ready', callback_url: $payload_url ) )
			);
			$html          = $this->render_view_data( $view_data );
			$xpath         = $this->xpath( $html );

			// The manual setup disclosure no longer carries a Manage repositories link; without provider guidance the standalone link remains.
			$links = $xpath->query( '//a[normalize-space(.)="Manage repositories"]' );
			self::assertNotFalse( $links );
			self::assertCount( $manage_links, $links );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//details//a[normalize-space(.)="Manage repositories"])' ) );
			if ( 1 === $manage_links ) {
				$link = $links->item( 0 );
				self::assertInstanceOf( DOMElement::class, $link );
				self::assertSame( '', $link->getAttribute( 'class' ) );
				self::assertSame( $view_data['task_urls']['repositories'], $link->getAttribute( 'href' ) );
				self::assertSame( $view_data['task_request_urls']['repositories'], $link->getAttribute( 'hx-get' ) );
				self::assertSame( 'true', $link->getAttribute( 'hx-boost' ) );
				self::assertSame( '#ran-booster-provider-task-panel', $xpath->evaluate( 'string(ancestor::*[@id="ran-booster-provider-tasks"]/@hx-target)', $link ) );
				self::assertSame( '', $link->getAttribute( 'target' ) );
				self::assertSame( 0.0, $xpath->evaluate( 'count(.//span[@aria-hidden="true"])', $link ) );
			}
			self::assertSame( $details_count, $xpath->evaluate( 'count(//details[summary[normalize-space(.)="Detailed manual setup and troubleshooting"]][not(@open)])' ) );
			self::assertSame( $doc_links, $xpath->evaluate( 'count(//a[@href="' . $documentation_url . '"])' ) );
			self::assertSame( $delivery_links, $xpath->evaluate( 'count(//a[starts-with(normalize-space(.),"Delivery troubleshooting")])' ) );

			$external = $xpath->query( '//details//a[@target="_blank"]' );
			self::assertNotFalse( $external );
			self::assertCount( $external_links, $external );
			foreach ( $external as $anchor ) {
				self::assertInstanceOf( DOMElement::class, $anchor );
				self::assertSame( '', $anchor->getAttribute( 'class' ) );
				self::assertSame( 'noopener noreferrer', $anchor->getAttribute( 'rel' ) );
				self::assertSame( '↗', $xpath->evaluate( 'string(.//span[@aria-hidden="true"])', $anchor ) );
				self::assertSame( ' (opens in a new tab)', $xpath->evaluate( 'string(.//span[@class="screen-reader-text"])', $anchor ) );
			}

			$url_tools = '//span[@class="ran-booster-webhook-url"][@data-copy-value-tools]';
			$url_copy  = $url_tools . '/button[@data-copy-value-button]';
			self::assertSame( $payload_url, $xpath->evaluate( 'string(' . $url_tools . '/input[@data-copy-value][@readonly]/@value)' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $url_copy . '[@type="button"])' ) );
			self::assertSame( 'Copy payload URL', $xpath->evaluate( 'string(' . $url_copy . '/@aria-label)' ) );
			self::assertSame( 'Copy payload URL', $xpath->evaluate( 'string(' . $url_copy . '/@title)' ) );
			self::assertSame( '', $xpath->evaluate( 'normalize-space(' . $url_copy . ')' ) );
			self::assertSame( 2.0, $xpath->evaluate( 'count(' . $url_copy . '/svg[@aria-hidden="true"][@focusable="false"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $url_tools . '/span[@data-copy-value-status][@role="status"][@aria-live="polite"][@aria-atomic="true"])' ) );
			self::assertStringContainsString( self::REACHABILITY, $html );
			self::assert_omits_all( $html, array( 'Webhook signatures authorize deployment', 'Keep this URL reachable: do not cache, challenge or transform its requests.' ) );
		}
	}

	/** @return iterable<string, array{0: string, 1: int, 2: float, 3: float, 4: float, 5: int}> */
	public static function manual_guidance_state_provider(): iterable {
		yield 'distinct delivery link' => array( 'distinct', 0, 1.0, 1.0, 1.0, 3 );
		yield 'same delivery link' => array( 'same', 0, 1.0, 1.0, 0.0, 2 );
		yield 'absent provider guidance' => array( 'absent', 1, 0.0, 0.0, 0.0, 0 );
	}

	public function test_receiver_route_does_not_offer_setup_without_normalizer(): void {
		$html = $this->render_provider( $this->provider(), 'push-to-deploy', array( 'provider_repositories' => self::inventory( array(), false ) ) );

		self::assert_contains_all( $html, array( 'aria-labelledby="ran-booster-provider-task-tab-push-to-deploy"', 'Push-to-Deploy guidance is unavailable for this provider.' ) );
		self::assert_omits_all( $html, array( 'id="ran-booster-webhook-instructions-heading"', 'Payload URL' ) );
		self::assertSame( 1, substr_count( $html, 'View activity' ) );
		self::assert_in_order( $html, array( 'Push-to-Deploy guidance is unavailable for this provider.', 'ran-booster-standalone-link-row' ) );
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function provider( string $code = 'fixture', ?string $label = null, bool $webhooks = false, array $extra = array() ): array {
		$provider         = $this->provider_without_optional_settings();
		$provider['code'] = $code;
		if ( null !== $label ) {
			$provider['label'] = $label;
		}
		if ( $webhooks ) {
			$provider['webhook_scopes']           = $this->webhook_scopes();
			$provider['capabilities']['webhooks'] = true;
		}

		return array() === $extra ? $provider : array_merge( $provider, $extra );
	}

	/**
	 * @param list<array<string, mixed>> $repositories
	 * @param list<string>|null          $owners
	 * @return array<string, mixed>
	 */
	private static function inventory( array $repositories, bool $available = true, ?array $owners = null ): array {
		$inventory = array( 'available' => $available );
		if ( null !== $owners ) {
			$inventory['owners'] = $owners;
		}
		$inventory['repositories'] = $repositories;

		return $inventory;
	}

	/**
	 * @param list<string>                    $reason_codes
	 * @param list<array<string, mixed>>|null $repositories
	 * @return array<string, mixed>
	 */
	private function site_readiness( string $status, array $reason_codes = array(), ?string $callback_url = null, ?array $repositories = null ): array {
		$site = array(
			'status'       => $status,
			'reason_codes' => $reason_codes,
		);
		if ( null !== $callback_url ) {
			$site['callback_url'] = $callback_url;
		}
		$readiness = array( 'site' => $site );
		if ( null !== $repositories ) {
			$readiness['repositories'] = $repositories;
		}

		return $readiness;
	}

	/**
	 * @param array<string, mixed> $provider
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	private function project_provider_view( array $provider, string $task, array $input = array() ): array {
		return $this->provider_view_data(
			array_merge(
				array(
					'provider'            => $provider,
					'credential_profiles' => array(),
					'webhook_profiles'    => array(),
					'provider_task'       => $task,
				),
				$input
			)
		);
	}

	/** @param array<string, mixed> $view_data */
	private function render_view_data( array $view_data ): string {
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';

		return (string) ob_get_clean();
	}

	/**
	 * @param array<string, mixed> $provider
	 * @param array<string, mixed> $input
	 * @param array<string, mixed> $overrides
	 */
	private function render_provider( array $provider, string $task, array $input, array $overrides = array() ): string {
		$view_data = $this->project_provider_view( $provider, $task, $input );

		return $this->render_view_data( array() === $overrides ? $view_data : array_merge( $view_data, $overrides ) );
	}

	/**
	 * @param array<string, mixed>                                     $readiness
	 * @param list<array<string, mixed>>                               $repositories
	 * @param (callable(array<string, mixed>):array<string, mixed>)|null $mutate_view_data Adjusts the projected view data before rendering.
	 * @return array<string, string> Rendered HTML per sub-panel.
	 */
	private function render_provider_panels( array $readiness, array $repositories, ?callable $mutate_view_data = null ): array {
		$provider = $this->provider( 'gh', webhooks: true, extra: array( 'webhook_setup' => self::DEFAULT_SETUP ) );
		$input    = array(
			'webhook_assistance_readiness' => $readiness,
			'provider_repositories'        => self::inventory( $repositories ),
		);
		$panels   = array();

		foreach ( array( 'repositories', 'push-to-deploy' ) as $panel_name ) {
			$view_data = $this->project_provider_view( $provider, $panel_name, $input );
			// The receiver offers Automated setup only for a provider with complete webhook management.
			$view_data['webhook_management'] = new class() {
				public function supports_provider( string $provider_code ): bool {
					return 'gh' === $provider_code;
				}
			};
			if ( null !== $mutate_view_data ) {
				$view_data = $mutate_view_data( $view_data );
			}
			$panels[ $panel_name ] = $this->render_view_data( $view_data );
		}

		foreach ( $panels as $html ) {
			preg_match_all( '/data-ran-booster-provider-task="([a-z-]+)"/', $html, $task_values );
			self::assertSame( array(), array_diff( $task_values[1], AdminRoutes::PROVIDER_TASKS ) );
			$xpath = $this->xpath( $html );
			$links = $xpath->query( '//a[contains(@class,"ran-booster-provider-task-tab")]' );
			self::assertInstanceOf( DOMNodeList::class, $links );
			self::assertCount( count( AdminRoutes::PROVIDER_TASKS ), $links );
			foreach ( AdminRoutes::PROVIDER_TASKS as $index => $slug ) {
				$link = $links->item( $index );
				self::assertInstanceOf( DOMElement::class, $link );
				self::assertStringContainsString( 'panel=' . $slug, $link->getAttribute( 'href' ) );
				// Contract: each slug is its visible label, lowercased and hyphenated.
				self::assertSame( $slug, strtolower( str_replace( ' ', '-', trim( (string) $xpath->evaluate( 'string(.)', $link ) ) ) ) );
			}
		}

		return $panels;
	}

	/** @return list<array<string, mixed>> */
	private function branch_and_release_repositories(): array {
		return array(
			array(
				'target'              => 'owner/branch-repo',
				'repository_id'       => 'branch-1',
				'source'              => 'branch',
				'package_references'  => array( 'branch/package.php' ),
				'deployment_policies' => self::AUTOMATIC_POLICIES,
			),
			array(
				'target'        => 'owner/release-repo',
				'repository_id' => 'release-1',
				'source'        => 'release_asset',
			),
		);
	}

	/**
	 * @param array<string, mixed> $repository_overrides
	 * @return array<string, mixed>
	 */
	private function branch_detail_input( array $repository_overrides = array() ): array {
		return array(
			'requested_repository_id'      => 'repo-42',
			'repository_view'              => 'branch',
			'managed_webhook_repositories' => self::inventory(
				array(
					array_merge(
						array(
							'target'             => 'owner/example',
							'repository_id'      => 'repo-42',
							'package_references' => array( 'plugin/example.php' ),
						),
						$repository_overrides
					),
				)
			),
		);
	}

	private function void_webhook_controls_stub(): object {
		// Exercise the production view callback with the controls' void rendering contract.
		return new class() {
			public function has_management_capability( string $provider_code ): bool {
				return 'fixture' === $provider_code;
			}

			public function render_repository_webhook_setup( string $provider_code, string $repository_id, string $return_url, bool $has_branch_consumer, string $repository ): void {
				TestCase::assertSame( 'fixture', $provider_code );
				TestCase::assertSame( 'repo-42', $repository_id );
				TestCase::assertStringContainsString( 'panel=repositories', $return_url );
				TestCase::assertStringContainsString( 'repository=repo-42', $return_url );
				TestCase::assertStringNotContainsString( 'repository_view', $return_url );
				TestCase::assertTrue( $has_branch_consumer );
				TestCase::assertSame( 'owner/example', $repository );
				echo '<div data-test-webhook-controls>Webhook controls</div>';
			}
		};
	}

	/** @return array<string, mixed> */
	private static function package_summary( string $identifier, string $display_name, string $settings_url, string $source, string $branch = '' ): array {
		return array(
			'type'              => 'plugin',
			'identifier'        => $identifier,
			'display_name'      => $display_name,
			'settings_url'      => $settings_url,
			'source'            => $source,
			'source_revision'   => 1,
			'branch'            => $branch,
			'subdirectory'      => '',
			'deployment_policy' => 'manual',
		);
	}

	private function xpath( string $html ): DOMXPath {
		$document = new DOMDocument();
		$document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );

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
		$previous = 0;
		foreach ( $needles as $needle ) {
			$position = strpos( $haystack, $needle );
			self::assertIsInt( $position, 'Missing expected marker: ' . $needle );
			self::assertGreaterThan( $previous, $position, 'Marker out of order: ' . $needle );
			$previous = $position;
		}
	}

	private static function assert_matches_and_capture( string $pattern, string $subject, string $message ): string {
		self::assertSame( 1, preg_match( $pattern, $subject, $matches ), $message );

		return $matches[1] ?? $matches[0] ?? '';
	}
}
