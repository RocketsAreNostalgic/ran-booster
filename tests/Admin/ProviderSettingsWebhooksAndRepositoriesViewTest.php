<?php
/**
 * View contract tests for Provider Settings webhook setup, readiness notices, and repository inventory.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;

/** Contracts for Provider Settings webhook management, receiver setup, and repository views. */
final class ProviderSettingsWebhooksAndRepositoriesViewTest extends TroubleshootingViewTestCase {
	public function test_release_managed_repository_is_visible_but_excluded_from_webhook_composition(): void {
		$provider                             = $this->provider_without_optional_settings();
		$provider['code']                     = 'gh';
		$provider['webhook_scopes']           = $this->webhook_scopes();
		$provider['capabilities']['webhooks'] = true;
		$credential_profiles                  = array();
		$webhook_profiles                     = array();
		$managed_webhook_repositories         = array(
			'available'    => true,
			'owners'       => array(),
			'repositories' => array(),
		);
		$provider_repositories                = array(
			'available'    => true,
			'owners'       => array( 'owner' ),
			'repositories' => array(
				array(
					'target'               => 'owner/release-theme',
					'repository_id'        => 'release-repository-42',
					'source'               => 'release_asset',
					'package_count'        => 1,
					'automatic_count'      => 0,
					'package_references'   => array( 'release-theme' ),
					'deployment_policies'  => array(
						'automatic' => 0,
						'manual'    => 1,
						'disabled'  => 0,
					),
					'repository_url'       => 'https://github.com/owner/release-theme',
					'webhook_settings_url' => null,
					'retained_webhook'     => array(
						'evidence_available'        => true,
						'local_secret_coverage'     => 'repository',
						'branch_package_references' => array(),
					),
				),
			),
		);
		$webhook_assistance_readiness         = array(
			'site'         => array(
				'status'       => 'ready',
				'reason_codes' => array(),
				'callback_url' => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
			),
			'repositories' => array(),
		);
		$secrets_path                         = '/safe/path';
		$provider_task                        = 'repositories';
		$provider_view_data                   = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'ran-booster-repository-record--release', $html );
		self::assertStringContainsString( 'Theme · Releases · 1 package', $html );
		self::assertStringContainsString( 'Releases', $html );
		self::assertStringContainsString( 'ran-booster-repository-record__management-detail--info">Ignores pushes</span>', $html );
		self::assertStringNotContainsString( 'Local signing setup is retained for an easier return to Branch.', $html );
		self::assertStringNotContainsString( 'Pushes are ignored.', $html );
		self::assertSame( 0, substr_count( $html, 'disabled aria-disabled="true"' ) );
		self::assertStringContainsString( 'Manage repository', $html );
		self::assertStringNotContainsString( 'Review webhook cleanup', $html );
		self::assertStringNotContainsString( 'Theme settings', $html );
		self::assertStringNotContainsString( 'source_view=branch', $html );
		self::assertStringNotContainsString( '#ran-booster-branch-readiness', $html );
		self::assertStringNotContainsString( 'ran-booster-repository-record__details', $html );

		$provider_repositories['repositories'][0]['retained_webhook']['local_secret_coverage'] = 'none';
		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$without_evidence = (string) ob_get_clean();

		self::assertStringNotContainsString( 'Review webhook cleanup', $without_evidence );
		self::assertStringNotContainsString( 'No matching local signing setup is saved.', $without_evidence );
		self::assertStringNotContainsString( 'Local signing setup could not be checked.', $without_evidence );
		self::assertStringNotContainsString( 'This package ignores pushes.', $without_evidence );
		self::assertStringNotContainsString( 'Pushes are ignored.', $without_evidence );
		self::assertStringNotContainsString( 'release-source', $without_evidence );
		self::assertStringContainsString( 'Theme · Releases · 1 package', $without_evidence );
		self::assertStringContainsString( 'Ignores pushes', $without_evidence );
		self::assertStringNotContainsString( 'Fixture webhooks', $without_evidence );
		self::assertStringContainsString( 'Manage repository', $without_evidence );
	}

	public function test_n5b_provider_readiness_notice_preserves_severity_content_and_guards(): void {
		$provider                             = $this->provider_without_optional_settings();
		$provider['webhook_scopes']           = $this->webhook_scopes();
		$provider['capabilities']['webhooks'] = true;
		$credential_profiles                  = array();
		$webhook_profiles                     = array();
		$provider_task                        = 'push-to-deploy';
		// Each reason is the shared webhook-screen sentence carrying its own one link; no trailing link follows.
		$https    = 'This site needs a <a href="[^"]*options-general\.php">public HTTPS URL</a> to receive webhooks; manual updates still work\.';
		$database = 'Webhook setup is paused while Booster&#039;s <a href="[^"]*page=ran-booster&amp;tab=troubleshooting">database storage</a> needs attention\.';
		$cases    = array(
			array( array( 'database_unavailable' ), 'https://example.test/hook', 'warning', $database ),
			array( array( 'secrets_storage_unavailable' ), 'https://example.test/hook', 'warning', 'Webhook setup is paused while <a href="[^"]*page=ran-booster-settings\#ran-booster-storage">secure credential storage</a> is unavailable; public repositories still update manually\.' ),
			array( array( 'managed_packages_unavailable' ), 'https://example.test/hook', 'warning', 'Webhook setup is paused because Booster couldn&#039;t read its <a href="[^"]*page=ran-booster-plugins">managed packages</a>\.' ),
			array( array( 'callback_requires_public_https' ), 'http://localhost/hook', 'warning', $https ),
			array( array( 'unknown-canary' ), 'https://example.test/hook', 'warning', '' ),
			// A storage failure outranks the address, whose sentence would claim manual updates still work.
			array( array( 'callback_requires_public_https', 'database_unavailable' ), 'http://example.test/hook', 'warning', $database ),
		);
		$GLOBALS['ran_booster_webhook_display_test_capabilities'] = array( 'manage_options' => true );
		$GLOBALS['ran_booster_webhook_display_test_multisite']    = false;
		foreach ( array( 'gh', 'bb', 'other' ) as $code ) {
			$provider['code'] = $code;
			foreach ( $cases as list( $codes, $endpoint, $intent, $reason ) ) {
				$webhook_assistance_readiness = array(
					'site' => array(
						'status'       => 'blocked',
						'reason_codes' => $codes,
						'callback_url' => $endpoint,
					),
				);
				$provider_view_data           = $this->provider_view_data( get_defined_vars() );
				// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
				extract( $provider_view_data );
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/provider.php';
				$html = (string) ob_get_clean();
				if ( '' === $reason ) {
					self::assertMatchesRegularExpression( '~<div class="notice notice-' . $intent . ' inline ran-booster-push-deploy__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-' . $intent . '" data-ran-booster-assistance-site-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="' . $intent . '">\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>Push-to-Deploy is not ready\.</p>\s*</div>\s*<svg class="ran-wp-ui-notice__icon"[^>]*>(?:<path [^>]*></path>)+</svg>\s*</div>~', $html );
					self::assertStringNotContainsString( 'ran-wp-ui-notice__title', $html );
				} else {
					self::assertMatchesRegularExpression( '~<div class="notice notice-' . $intent . ' inline ran-booster-push-deploy__notice ran-wp-ui-notice ran-wp-ui-box-sizing is-' . $intent . '" data-ran-booster-assistance-site-notice data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="' . $intent . '">\s*<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Push-to-Deploy is not ready\.</div>\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>' . $reason . '</p>\s*</div>\s*<svg class="ran-wp-ui-notice__icon"[^>]*>(?:<path [^>]*></path>)+</svg>\s*</div>~', $html );
				}
				self::assertStringNotContainsString( '<strong>Push-to-Deploy is not ready.</strong>', $html );
				self::assertStringNotContainsString( 'unknown-canary', $html );
			}
		}
		unset( $GLOBALS['ran_booster_webhook_display_test_capabilities'], $GLOBALS['ran_booster_webhook_display_test_multisite'] );
		$webhook_assistance_readiness = array(
			'site' => array(
				'status'       => 'blocked',
				'reason_codes' => array( 'database_unavailable' ),
				'callback_url' => 'https://example.test/hook',
			),
		);
		$provider_view_data           = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		$delivery_notices = array();
		foreach ( array( 'push-to-deploy', 'repositories' ) as $delivery_task ) {
			$provider_task = $delivery_task;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$html = (string) ob_get_clean();
			if ( 'repositories' === $delivery_task ) {
				self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $html );
				self::assertStringNotContainsString( 'Push-to-Deploy is not ready', $html );
				continue;
			}
			self::assertSame( 1, substr_count( $html, 'data-ran-booster-assistance-site-notice' ), $delivery_task );
			self::assertSame( 1, substr_count( $html, '>database storage</a>' ), $delivery_task );
			if ( 1 !== preg_match( '~<div class="notice [^"]*" data-ran-booster-assistance-site-notice.*?</svg>\s*</div>~s', $html, $notice ) ) {
				self::fail( 'The shared delivery notice is missing from ' . $delivery_task . '.' );
			}
			$delivery_notices[ $delivery_task ] = $notice[0];
			// The notice sits inside the webhook setup card ahead of its setup controls.
			if ( 1 !== preg_match( '~<section id="ran-booster-provider-task-panel".*?<div class="notice [^"]*" data-ran-booster-assistance-site-notice~s', $html, $head ) ) {
				self::fail( 'The shared delivery notice does not sit in the ' . $delivery_task . ' panel.' );
			}
			self::assertStringContainsString( 'data-ran-booster-receiver-setup', $head[0], $delivery_task );
			self::assertStringNotContainsString( 'ran-booster-webhook-endpoint', $head[0], $delivery_task );
			self::assertStringContainsString( 'notice-warning', $delivery_notices[ $delivery_task ], $delivery_task );
		}
		self::assertArrayHasKey( 'push-to-deploy', $delivery_notices );
		$provider_task = 'push-to-deploy';
		foreach ( array(
			array(
				'site' => array(
					'status'       => 'ready',
					'reason_codes' => array(),
				),
			),
			array(),
		) as $readiness ) {
			$webhook_assistance_readiness = $readiness;
			$provider_view_data           = $this->provider_view_data( get_defined_vars() );
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
			extract( $provider_view_data );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$html = (string) ob_get_clean();
			self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $html );
		}
		$webhook_assistance_provider_capable = true;
		$repository_integration_available    = false;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $html );
		$repository_integration_available = true;
		$provider_view                    = 'credentials';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $html );
		$provider_view           = 'overview';
		$provider_task           = 'repositories';
		$requested_repository_id = 'missing';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $html );
	}

	/**
	 * @param array<string,mixed> $readiness
	 * @param list<array<string,mixed>> $repositories
	 * @param (callable(array<string,mixed>):array<string,mixed>)|null $mutate_view_data Adjusts the projected view data before rendering.
	 * @return array<string,string> Rendered HTML per sub-panel.
	 */
	private function render_provider_panels( array $readiness, array $repositories, ?callable $mutate_view_data = null ): array {
		$provider                             = $this->provider_without_optional_settings();
		$provider['code']                     = 'gh';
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
		$webhook_assistance_readiness         = $readiness;
		$provider_repositories                = array(
			'available'    => true,
			'repositories' => $repositories,
		);
		$panels                               = array();
		foreach ( array( 'repositories', 'push-to-deploy' ) as $panel_name ) {
			$provider_task      = $panel_name;
			$provider_view_data = $this->provider_view_data( get_defined_vars() );
			// The receiver offers Automated setup only for a provider with complete webhook management.
			$provider_view_data['webhook_management'] = new class() {
				public function supports_provider( string $provider_code ): bool {
					return 'gh' === $provider_code;
				}
			};
			if ( null !== $mutate_view_data ) {
				$provider_view_data = $mutate_view_data( $provider_view_data );
			}
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
			extract( $provider_view_data );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$panels[ $panel_name ] = (string) ob_get_clean();
		}

		foreach ( $panels as $html ) {
			preg_match_all( '/data-ran-booster-provider-task="([a-z-]+)"/', $html, $task_values );
			self::assertSame( array(), array_diff( $task_values[1], \RAN\Admin\AdminRoutes::PROVIDER_TASKS ) );
			$document = new \DOMDocument();
			$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new \DOMXPath( $document );
			$links = $xpath->query( '//a[contains(@class,"ran-booster-provider-task-tab")]' );
			self::assertInstanceOf( \DOMNodeList::class, $links );
			self::assertCount( count( \RAN\Admin\AdminRoutes::PROVIDER_TASKS ), $links );
			foreach ( \RAN\Admin\AdminRoutes::PROVIDER_TASKS as $index => $slug ) {
				$link = $links->item( $index );
				self::assertInstanceOf( \DOMElement::class, $link );
				self::assertStringContainsString( 'panel=' . $slug, $link->getAttribute( 'href' ) );
				// Contract: each slug is its visible label, lowercased and hyphenated.
				self::assertSame( $slug, strtolower( str_replace( ' ', '-', trim( (string) $xpath->evaluate( 'string(.)', $link ) ) ) ) );
			}
		}

		return $panels;
	}

	/** @return list<array<string,mixed>> */
	private function branch_and_release_repositories(): array {
		return array(
			array(
				'target'              => 'owner/branch-repo',
				'repository_id'       => 'branch-1',
				'source'              => 'branch',
				'package_references'  => array( 'branch/package.php' ),
				'deployment_policies' => array(
					'automatic' => 1,
					'manual'    => 0,
					'disabled'  => 0,
				),
			),
			array(
				'target'        => 'owner/release-repo',
				'repository_id' => 'release-1',
				'source'        => 'release_asset',
			),
		);
	}

	public function test_receiver_puts_automated_and_manual_setup_in_one_tabbed_card(): void {
		$ready = array(
			'site'         => array(
				'status'       => 'ready',
				'reason_codes' => array(),
				'callback_url' => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
			),
			'repositories' => array(),
		);
		$html  = $this->render_provider_panels( $ready, $this->branch_and_release_repositories() )['push-to-deploy'];

		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $html );
		self::assertStringContainsString( '<section id="ran-booster-receiver-setup" class="ran-booster-settings-section ran-booster-card ran-booster-provider-receiver" data-ran-booster-card="provider" data-ran-booster-receiver-setup><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="ran-booster-card__content">', $html );
		self::assertStringNotContainsString( 'Automated setup</h5>', $html );
		self::assertStringNotContainsString( 'Manual setup</h5>', $html );
		self::assertStringNotContainsString( 'Booster can set up and check a webhook', $html );
		// The panels are the native fallback: no server tab roles. The script moves them into public WordPress UI Tabs, which own the tab roles, selection and keyboard.
		self::assertStringContainsString( '<div class="ran-booster-provider-receiver__tabs" data-ran-booster-receiver-tabs data-ran-booster-receiver-tabs-label="Webhook setup">', $html );
		self::assertStringNotContainsString( 'role="tablist"', $html );
		self::assertStringNotContainsString( 'role="tab"', $html );
		self::assertStringNotContainsString( 'role="tabpanel"', $html );
		self::assertStringNotContainsString( 'data-ran-booster-receiver-tab=', $html );
		self::assertStringContainsString( '<div class="ran-booster-provider-receiver__panel" data-ran-booster-receiver-panel="automated" data-ran-booster-receiver-panel-label="Automated setup">', $html );
		// The tabs script restores the fallback only before a swap; it relies on htmx never snapshotting this region.
		self::assertMatchesRegularExpression( '~id="ran-booster-provider-tasks"[^>]*hx-history="false"~', $html );
		// With JavaScript the manual panel waits hidden for the tabs; without it both panels show.
		self::assertStringContainsString( '<div class="ran-booster-provider-receiver__panel hide-if-js" data-ran-booster-receiver-panel="manual" data-ran-booster-receiver-panel-label="Manual setup">', $html );
		self::assertSame( 2, preg_match_all( '~<div class="ran-booster-provider-receiver__panel[^"]*" data-ran-booster-receiver-panel="[a-z]+" data-ran-booster-receiver-panel-label="[^"]+">~', $html ) );
		// Both panels are direct children of the tabs container, which closes after the manual panel.
		if ( 1 !== preg_match( '~<div class="ran-booster-provider-receiver__tabs"[^>]*>\s*<div class="ran-booster-provider-receiver__panel" data-ran-booster-receiver-panel="automated".*?</form>\s*</div>\s*<div class="ran-booster-provider-receiver__panel hide-if-js" data-ran-booster-receiver-panel="manual".*?</details></div>\s*</div>\s*</div>\s*</div></div></section>~s', $html ) ) {
			self::fail( 'The receiver panels are not the two children of the tabs container.' );
		}

		self::assertMatchesRegularExpression( '~<label for="ran-booster-receiver-repository">Repository \(required\)</label>\s*<select id="ran-booster-receiver-repository" name="repository" required~', $html );
		if ( 1 !== preg_match( '~<form class="ran-booster-provider-receiver__form" method="get" action="[^"]*">(.*?)</form>~s', $html, $form ) ) {
			self::fail( 'The automated setup form is missing.' );
		}
		self::assertStringContainsString( 'name="page" value="ran-booster"', $form[1] );
		self::assertStringContainsString( 'name="tab" value="gh"', $form[1] );
		self::assertStringContainsString( 'name="panel" value="repositories"', $form[1] );
		self::assertStringNotContainsString( 'name="repository_view"', $form[1] );
		self::assertStringContainsString( '<option value="">Choose a repository</option>', $form[1] );
		self::assertMatchesRegularExpression( '~<option value="branch-1" data-ran-booster-webhook-set="false">\s*owner/branch-repo\s*</option>~', $form[1] );
		// Owner decision (2026-11-16): releases-only repositories are listed but not selectable.
		self::assertMatchesRegularExpression( '~<option value="release-1" data-ran-booster-webhook-set="false" disabled>\s*owner/release-repo — Push-to-Deploy ineligible\s*</option>~u', $form[1] );
		self::assertStringNotContainsString( '🟢', $form[1] );
		self::assertMatchesRegularExpression( '~<button type="submit" class="ran-wp-ui-reset-button [^"]*" data-ran-booster-receiver-submit>Manage webhook</button>~', $form[1] );
		self::assertStringNotContainsString( 'Pushes are ignored', $html );

		// Order: the tabs container, the automated panel (line before the select), then the manual panel (line first) and Payload URL.
		$tabs      = (int) strpos( $html, 'data-ran-booster-receiver-tabs ' );
		$auto      = (int) strpos( $html, 'data-ran-booster-receiver-panel="automated"' );
		$auto_line = (int) strpos( $html, 'Booster can set up a Push-to-Deploy webhook for you. Choose a repository below to get started.' );
		$select    = (int) strpos( $html, '<select id="ran-booster-receiver-repository"' );
		$manual    = (int) strpos( $html, 'data-ran-booster-receiver-panel="manual"' );
		$man_line  = (int) strpos( $html, 'Generate a webhook for Push-to-Deploy manually using these values. Use a unique generated secret for each repository.' );
		$payload   = (int) strpos( $html, 'Payload URL' );
		self::assertTrue( $tabs > 0 && $tabs < $auto && $auto < $auto_line && $auto_line < $select && $select < $manual && $manual < $man_line && $man_line < $payload );
		self::assertStringNotContainsString( 'Webhook signatures authorize deployment', $html );
		// The reachability sentence is a plain paragraph in the manual disclosure body: after the provider steps list, before the timeouts paragraph, never a list item; the orphan line and its Learn more link are gone from the panel top.
		self::assertStringNotContainsString( 'Keep this URL reachable', $html );
		self::assertStringNotContainsString( 'about keeping the webhook receiver URL reachable', $html );
		if ( 1 !== preg_match( '~data-ran-booster-ui-disclosure="provider-webhook-setup"[^>]*>\s*(<details[^>]*>.*?</details>)~s', $html, $disclosure ) ) {
			self::fail( 'The manual setup disclosure was not rendered.' );
		}
		$sentence = 'Keep the webhook receiver URL reachable: do not cache, challenge or transform its requests on this route.';
		self::assertSame( 1, substr_count( $html, $sentence ) );
		self::assertSame( 1, substr_count( $disclosure[1], $sentence ) );
		self::assertStringContainsString( 'ran-booster-provider-disclosure__body', $disclosure[1] );
		self::assertSame( 1, preg_match( '~</ol>\s*<p>' . preg_quote( $sentence, '~' ) . '</p>\s*<p>For timeouts and failed responses~', $disclosure[1] ) );
		self::assertSame( 0, preg_match( '~<li>[^<]*Keep the webhook receiver URL reachable~', $html ) );
		self::assertGreaterThan( (int) strpos( $html, 'data-ran-booster-receiver-panel="manual"' ), (int) strpos( $html, $sentence ) );
		self::assertMatchesRegularExpression( '~data-ran-booster-receiver-panel="manual"[^>]*>\s*<p class="ran-booster-section__description">Generate a webhook for Push-to-Deploy manually using these values\.~', $html );
		self::assertMatchesRegularExpression( '~data-ran-booster-receiver-panel="automated"[^>]*>\s*<p class="ran-booster-section__description">Booster can set up a Push-to-Deploy webhook for you\. Choose a repository below to get started\.</p>\s*<form~', $html );
		// Standing guidance is plain description text, never a notice.
		if ( preg_match_all( '~<div class="notice [^"]*ran-wp-ui-notice[^"]*".*?</div>\s*(?:<svg.*?</svg>\s*)?</div>~s', $html, $notices ) ) {
			foreach ( $notices[0] as $notice_html ) {
				self::assertStringNotContainsString( 'Webhook signatures authorize deployment', $notice_html );
				self::assertStringNotContainsString( 'do not cache, challenge or transform', $notice_html );
			}
		}
		self::assertStringContainsString( 'Updates a Branch package on this site when you push to its branch on Fixture, via a webhook trigger.', $html );
		self::assertStringNotContainsString( 'This Git provider uses one shared receiver on this site.', $html );

		$empty       = $this->render_provider_panels( $ready, array() )['push-to-deploy'];
		$unsupported = $this->render_provider_panels(
			$ready,
			$this->branch_and_release_repositories(),
			static function ( array $data ): array {
				$data['webhook_management'] = null;

				return $data;
			}
		)['push-to-deploy'];
		foreach ( array( $empty, $unsupported ) as $manual_only ) {
			self::assertStringNotContainsString( 'data-ran-booster-receiver-tabs', $manual_only );
			self::assertStringNotContainsString( 'data-ran-booster-receiver-panel', $manual_only );
			self::assertStringNotContainsString( 'hide-if-js', $manual_only );
			self::assertStringContainsString( '<div class="ran-booster-provider-receiver__panel">', $manual_only );
			self::assertStringNotContainsString( 'Automated setup', $manual_only );
			self::assertStringNotContainsString( 'data-ran-booster-receiver-submit', $manual_only );
			self::assertStringContainsString( 'Payload URL', $manual_only );
		}
	}

	public function test_receiver_marks_repositories_with_a_recorded_identified_webhook(): void {
		$ready        = array(
			'site'         => array(
				'status'       => 'ready',
				'reason_codes' => array(),
				'callback_url' => 'https://example.test/wp-json/ran-booster/v1/webhooks/gh',
			),
			'repositories' => array(),
		);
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
		$blocked = array(
			'site'         => array(
				'status'       => 'blocked',
				'reason_codes' => array( 'callback_requires_public_https' ),
				'callback_url' => 'http://localhost:10013/wp-json/ran-booster/v1/webhooks/gh',
			),
			'repositories' => array(),
		);
		$panels  = $this->render_provider_panels( $blocked, $this->branch_and_release_repositories() );
		$html    = $panels['push-to-deploy'];

		self::assertGreaterThan( 0, (int) strpos( $html, 'data-ran-booster-assistance-site-notice' ) );
		self::assertLessThan( (int) strpos( $html, 'data-ran-booster-receiver-setup' ), (int) strpos( $html, 'ran-booster-push-readiness__list' ) );
		self::assertLessThan( (int) strpos( $html, 'data-ran-booster-assistance-site-notice' ), (int) strpos( $html, 'data-ran-booster-receiver-setup' ) );
		self::assertLessThan( (int) strpos( $html, 'id="ran-booster-webhook-secrets-heading"' ), (int) strpos( $html, 'data-ran-booster-assistance-site-notice' ) );
		self::assertLessThan( (int) strpos( $html, 'ran-booster-standalone-link-row' ), (int) strpos( $html, 'id="ran-booster-webhook-secrets-heading"' ) );
		self::assertSame( 1, substr_count( $html, 'View activity' ) );
		self::assertStringContainsString( '<p class="ran-booster-standalone-link-row"><a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">View activity</a></p>', $html );
		self::assertGreaterThan( (int) strpos( $html, 'id="ran-booster-provider-task-panel"' ), (int) strpos( $html, 'View activity' ) );
		self::assertStringNotContainsString( 'View activity', $panels['repositories'] );
		self::assertStringContainsString( 'notice-warning', $html );
		self::assertStringNotContainsString( 'notice-info', $html );
		self::assertStringNotContainsString( 'Review repositories', $html );
		self::assertStringNotContainsString( 'ran-booster-provider-task-actions', $html );
		self::assertStringNotContainsString( 'Release packages recorded', $html );
		self::assertStringNotContainsString( 'Release workflow observations', $html );
		// The site reason appears once, in the Push-to-Deploy notice only; the Webhook receiver row shows its status value.
		self::assertSame( 1, substr_count( $html, 'public HTTPS URL' ) );
		self::assertStringNotContainsString( 'public HTTPS address', $html );
		self::assertStringContainsString( 'Not ready for Git provider delivery', $html );
		if ( 1 !== preg_match( '~data-ran-booster-assistance-site-notice.*?</svg>\s*</div>~s', $html, $notice ) ) {
			self::fail( 'The notice is missing.' );
		}
		self::assertStringContainsString( 'This site needs a ', $notice[0] );
		self::assertStringNotContainsString( 'Review WordPress URLs', $html );

		$ready_html = $this->render_provider_panels(
			array(
				'site'         => array(
					'status'       => 'ready',
					'reason_codes' => array(),
				),
				'repositories' => array(),
			),
			$this->branch_and_release_repositories()
		)['push-to-deploy'];
		self::assertStringNotContainsString( 'public HTTPS URL', $ready_html );
		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $ready_html );
		self::assertStringContainsString( 'data-ran-booster-receiver-setup', $ready_html );
		self::assertStringContainsString( 'id="ran-booster-webhook-secrets-heading"', $ready_html );
		self::assertLessThan( (int) strpos( $ready_html, 'id="ran-booster-webhook-secrets-heading"' ), (int) strpos( $ready_html, 'data-ran-booster-receiver-setup' ) );
		self::assertLessThan( (int) strpos( $ready_html, 'ran-booster-standalone-link-row' ), (int) strpos( $ready_html, 'id="ran-booster-webhook-secrets-heading"' ) );
		self::assertSame( 1, substr_count( $ready_html, 'View activity' ) );
	}

	public function test_provider_settings_explains_blocked_local_assisted_hook_setup(): void {
		$provider                             = $this->provider_without_optional_settings();
		$provider['code']                     = 'gh';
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
			'repositories' => array(
				array(
					'target'               => 'owner/example',
					'repository_id'        => 'repo-42',
					'package_count'        => 1,
					'automatic_count'      => 1,
					'package_references'   => array( 'plugin/example.php' ),
					'deployment_policies'  => array(
						'automatic' => 1,
						'manual'    => 0,
						'disabled'  => 0,
					),
					'repository_url'       => 'https://github.com/owner/example',
					'webhook_settings_url' => 'https://github.com/owner/example/settings/hooks',
				),
			),
		);
		$webhook_assistance_readiness         = array(
			'site'         => array(
				'status'       => 'blocked',
				'reason_codes' => array( 'callback_requires_public_https' ),
				'callback_url' => 'http://localhost:10443/wp-json/ran-booster/v1/webhooks/gh',
			),
			'repositories' => array(
				array(
					'provider_code'         => 'gh',
					'repository_id'         => null,
					'repository'            => 'owner/example',
					'deployment_policies'   => array(
						'automatic' => 1,
						'manual'    => 0,
						'disabled'  => 0,
					),
					'reason_codes'          => array( 'repository_identity_conflict' ),
					'local_secret_coverage' => 'shared',
					'eligible'              => false,
				),
			),
		);
		$secrets_path                         = '/safe/path';
		$provider_task                        = 'repositories';

		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'data-ran-booster-assistance-site-notice', $html );
		self::assertStringNotContainsString( 'Push-to-Deploy is not ready', $html );
		self::assertStringContainsString( 'Owner secret', $html );
		self::assertStringContainsString( 'These packages disagree about this repository&#039;s name or ID.', $html );
		self::assertStringNotContainsString( 'Review record', $html );
		self::assertStringNotContainsString( 'Managed packages for this repository disagree about its provider identity.', $html );
		self::assertStringNotContainsString( '>Manage webhook</button>', $html );
		self::assertStringNotContainsString( 'aria-describedby="ran-booster-provider-readiness-reason-0 ran-booster-provider-readiness-reason-0-site"', $html );
		self::assertStringNotContainsString( 'assisted_repository=repo-42', $html );

		$webhook_assistance_readiness['repositories'][0] = array(
			'provider_code'         => 'gh',
			'repository_id'         => 'repo-42',
			'repository'            => 'owner/example',
			'package_references'    => array( 'plugin/example.php' ),
			'deployment_policies'   => array(
				'automatic' => 1,
				'manual'    => 0,
				'disabled'  => 0,
			),
			'local_secret_coverage' => 'shared',
			'eligible'              => false,
		);
		$requested_repository_id                         = 'repo-42';
		$repository_view                                 = 'branch';
		$provider_view_data                              = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$repository_html = (string) ob_get_clean();

		self::assertStringContainsString( '>Push-to-Deploy</h3>', $repository_html );
		self::assertStringContainsString( 'id="ran-booster-repository-webhook-site-notice"', $repository_html );
		self::assertMatchesRegularExpression( '~<p>This site needs a (?:<a href="[^"]*">)?public HTTPS URL(?:</a>)? to receive webhooks; manual updates still work\.</p>~', $repository_html );
		self::assertStringNotContainsString( 'data-ran-booster-manual-setup-inline', $repository_html );

		$webhook_assistance_readiness = null;
		$provider_view_data           = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$unknown_readiness_html = (string) ob_get_clean();
		self::assertStringContainsString( '<p>Booster can&#039;t manage this webhook here.</p>', $unknown_readiness_html );
		self::assertStringNotContainsString( 'public HTTPS URL', $unknown_readiness_html );
		self::assertStringNotContainsString( 'This site is not ready to receive Git provider deliveries.', $unknown_readiness_html );
	}

	public function test_provider_branch_view_preserves_the_webhook_controls_output(): void {
		$provider                     = $this->provider_without_optional_settings();
		$credential_profiles          = array();
		$webhook_profiles             = array();
		$provider_task                = 'repositories';
		$requested_repository_id      = 'repo-42';
		$repository_view              = 'branch';
		$managed_webhook_repositories = array(
			'available'    => true,
			'repositories' => array(
				array(
					'target'             => 'owner/example',
					'repository_id'      => 'repo-42',
					'package_count'      => 1,
					'package_references' => array( 'plugin/example.php' ),
				),
			),
		);
		$provider_view_data           = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		// Exercise the production view callback with the controls' void rendering contract.
		$webhook_management = new class() {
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
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<div data-test-webhook-controls>Webhook controls</div>', $html );
		self::assertStringNotContainsString( 'Repository webhook management is temporarily unavailable', $html );
	}

	public function test_repository_detail_page_contains_the_region_its_webhook_forms_target(): void {
		$provider                     = $this->provider_without_optional_settings();
		$credential_profiles          = array();
		$webhook_profiles             = array();
		$provider_task                = 'repositories';
		$requested_repository_id      = 'repo-42';
		$repository_view              = 'branch';
		$managed_webhook_repositories = array(
			'available'    => true,
			'repositories' => array(
				array(
					'target'             => 'owner/example',
					'repository_id'      => 'repo-42',
					'package_count'      => 1,
					'package_references' => array( 'plugin/example.php' ),
				),
			),
		);
		$provider_view_data           = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		$webhook_management = new class() {
			public function has_management_capability( string $provider_code ): bool {
				return 'fixture' === $provider_code;
			}

			public function render_repository_webhook_setup( string $provider_code, string $repository_id, string $return_url, bool $has_branch_consumer, string $repository ): void {
				TestCase::assertSame( array( 'fixture', 'repo-42', true, 'owner/example' ), array( $provider_code, $repository_id, $has_branch_consumer, $repository ) );
				TestCase::assertStringContainsString( 'repository=repo-42', $return_url );
				echo '<div data-test-webhook-controls>Webhook controls</div>';
			}
		};
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();

		// The webhook panel's enhanced forms swap this region; without it htmx sends nothing.
		$region   = \RAN\Admin\Interaction\AdminInteractionTarget::PROVIDER_REPOSITORIES->element_id();
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="' . $region . '"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="' . $region . '"]//div[@data-test-webhook-controls])' ) );
	}

	public function test_provider_webhooks_only_deduplicates_a_surviving_matching_panel_link(): void {
		foreach ( array( 'gh', 'bb', 'fixture' ) as $provider_code ) {
			foreach ( array( 'same', 'different', 'no_link', 'empty', 'throws', 'absent', 'no_outer', 'disabled', 'post', 'internal' ) as $mode ) {
				$provider                     = $this->provider_without_optional_settings();
				$provider['code']             = $provider_code;
				$provider['label']            = array(
					'gh'      => 'GitHub',
					'bb'      => 'Bitbucket',
					'fixture' => 'Fixture Forge',
				)[ $provider_code ];
				$credential_profiles          = array();
				$webhook_profiles             = array();
				$provider_task                = 'repositories';
				$requested_repository_id      = 'repo-42';
				$repository_view              = 'branch';
				$managed_webhook_repositories = array(
					'available'    => true,
					'repositories' => array(
						array(
							'target'             => 'owner/example',
							'repository_id'      => 'repo-42',
							'package_references' => array( 'plugin/example.php' ),
						),
					),
				);
				$provider_view_data           = $this->provider_view_data( get_defined_vars() );
				// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
				extract( $provider_view_data );
				$url                                = 'https://forge.example.test/owner/example/settings/hooks';
				$selected_repository_row['actions'] = 'no_outer' === $mode ? array() : array(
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
				$webhook_management                 = new class( $provider_code, $mode, $url ) {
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
							throw new \RuntimeException( 'Fixture panel failure' );
						}
						if ( 'empty' === $this->mode ) {
							echo '  ';
							return $this->url;
						}
						echo '<div data-test-webhook-controls>Retained native controls';
						$url = 'different' === $this->mode ? 'https://other.example.test/hooks' : $this->url;
						if ( 'no_link' !== $this->mode ) {
							echo '<a href="' . esc_url( $url ) . '">Panel destination</a>';
						}
						echo '</div>';
						return 'no_link' === $this->mode ? null : $url;
					}
				};
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/provider.php';
				$html = (string) ob_get_clean();
				self::assertSame( 1, substr_count( $html, 'href="' . $url . '"' ) );
				self::assertStringNotContainsString( 'Discarded partial output', $html );
				$document = new \DOMDocument();
				$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
				$xpath = new \DOMXPath( $document );
				self::assertSame( in_array( $mode, array( 'no_link', 'empty', 'throws', 'absent' ), true ) ? 0.0 : 1.0, $xpath->evaluate( 'count(//div[@data-test-webhook-controls]/a)' ) );
				if ( in_array( $mode, array( 'no_link', 'empty', 'throws', 'absent', 'different' ), true ) ) {
					self::assertStringContainsString( 'Manage repo webhooks on ' . $provider['label'], $html );
					self::assertStringContainsString( '<span aria-hidden="true">↗</span>', $html );
					self::assertStringContainsString( 'target="_blank" rel="noopener noreferrer"', $html );
				}
				if ( 'disabled' === $mode ) {
					self::assertStringContainsString( 'disabled aria-disabled="true">Legacy action</button>', $html );
				} elseif ( 'post' === $mode ) {
					self::assertStringContainsString( 'name="_wpnonce" value="fixture-nonce"', $html );
					self::assertStringContainsString( 'type="submit" class="ran-wp-ui-reset-button ran-wp-ui-box-sizing ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-button is-brand is-outline">Legacy action</button>', $html );
				}
			}
		}
	}

	public function test_webhook_security_notice_preserves_content_and_provider_guards(): void {
		$provider                             = $this->provider_without_optional_settings();
		$provider['webhook_scopes']           = $this->webhook_scopes();
		$provider['capabilities']['webhooks'] = true;
		$credential_profiles                  = array();
		$webhook_profiles                     = array();
		$provider_task                        = 'push-to-deploy';
		$provider_view_data                   = $this->provider_view_data( get_defined_vars() );
		foreach ( array( 'gh', 'bb', 'other' ) as $provider_code ) {
			$provider_view_data['provider']['code'] = $provider_code;
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
			extract( $provider_view_data );
			$webhook_operations_url = 'https://example.test/guide?one=1&two="safe"';
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$html = (string) ob_get_clean();
			self::assertStringNotContainsString( 'Webhook signatures authorize deployment', $html );
			self::assertStringNotContainsString( 'notice-info', $html );
			self::assertSame( 1, substr_count( $html, 'Keep the webhook receiver URL reachable: do not cache, challenge or transform its requests on this route.' ) );
			self::assertStringNotContainsString( 'Keep this URL reachable: do not cache, challenge or transform its requests.', $html );
			self::assertStringNotContainsString( 'about keeping the webhook receiver URL reachable', $html );
			self::assertStringNotContainsString( 'notice-warning', $html );
			// The troubleshooting sentence and the operations guide moved into the manual setup disclosure (inline when the provider has no setup metadata).
			$guidance = 1 === preg_match( '~data-ran-booster-ui-disclosure="provider-webhook-setup"[^>]*>\s*(<details.*?</details>)~s', $html, $disclosure ) ? $disclosure[1] : $html;
			self::assertStringContainsString( 'For timeouts and failed responses, compare Git provider delivery history with the Git provider request ID in Booster Activity.', $guidance );
			self::assertMatchesRegularExpression( '~<a href="https://example\.test/guide\?one=1&amp;two=&quot;safe&quot;" target="_blank" rel="noopener noreferrer">Read the webhook operations guide <span aria-hidden="true">~', $guidance );
			self::assertSame( 1, substr_count( $html, 'Read the webhook operations guide' ) );
			self::assertSame( 1, substr_count( $html, 'Git provider request ID in Booster Activity' ) );
		}
		$provider_task = 'repositories';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Webhook signatures authorize deployment; they do not protect your host from traffic.', $html );
		$provider_task                        = 'push-to-deploy';
		$provider['capabilities']['webhooks'] = false;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Webhook signatures authorize deployment; they do not protect your host from traffic.', $html );
		$provider['capabilities']['webhooks'] = true;
		$repository_integration_available     = false;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Webhook signatures authorize deployment; they do not protect your host from traffic.', $html );
		$repository_integration_available = true;
		$provider_view                    = 'credentials';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Webhook signatures authorize deployment; they do not protect your host from traffic.', $html );
	}

	public function test_provider_task_navigation_selects_status_setup_and_empty_repositories(): void {
		$provider                             = $this->provider_without_optional_settings();
		$provider['code']                     = 'bb';
		$provider['label']                    = 'Bitbucket';
		$provider['webhook_scopes']           = $this->webhook_scopes();
		$provider['capabilities']['webhooks'] = true;
		$provider['webhook_setup']            = array(
			'location'                   => 'Repository settings → Webhooks',
			'event'                      => 'Repository push',
			'documentation_url'          => 'https://provider.example/bitbucket-webhooks',
			'delivery_documentation_url' => 'https://provider.example/bitbucket-deliveries',
		);
		$credential_profiles                  = array();
		$webhook_profiles                     = array();
		$managed_webhook_repositories         = array(
			'available'    => true,
			'repositories' => array(),
		);
		$webhook_assistance_readiness         = array(
			'site'         => array(
				'status'       => 'ready',
				'reason_codes' => array(),
				'callback_url' => 'https://example.test/wp-json/ran-booster/v1/webhooks/bb',
			),
			'repositories' => array(),
		);
		$provider_repositories                = array(
			'available'    => true,
			'repositories' => array(
				array(
					'target'                    => 'workspace/partial',
					'repository_id'             => 'partial-1',
					'source'                    => 'mixed',
					'package_references'        => array( 'branch/package.php', 'release/package.php' ),
					'package_summaries'         => array(
						array(
							'type'              => 'plugin',
							'identifier'        => 'branch/package.php',
							'display_name'      => 'Branch package',
							'settings_url'      => 'https://example.test/branch-package',
							'source'            => 'branch',
							'source_revision'   => 1,
							'branch'            => 'main',
							'subdirectory'      => '',
							'deployment_policy' => 'manual',
						),
					),
					'package_summaries_omitted' => 1,
				),
			),
		);

		$provider_task      = 'repositories';
		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$default_html = (string) ob_get_clean();

		self::assertStringContainsString( 'id="ran-booster-provider-tasks"', $default_html );
		self::assertStringContainsString( 'data-ran-booster-ui-navigation="thin"', $default_html );
		self::assertStringContainsString( 'hx-target="#ran-booster-provider-task-panel"', $default_html );
		self::assertStringContainsString( 'hx-select="#ran-booster-provider-task-panel"', $default_html );
		self::assertStringContainsString( 'hx-swap="outerHTML transition:false show:none"', $default_html );
		self::assertStringContainsString( 'hx-push-url="true"', $default_html );
		self::assertStringContainsString( 'hx-history="false"', $default_html );
		self::assertStringContainsString( 'hx-sync="this:replace"', $default_html );
		self::assertSame( 2, substr_count( $default_html, 'hx-get="admin.php?page=ran-booster&amp;tab=bb&amp;panel=' ) );
		self::assertSame( 3, substr_count( $default_html, 'data-ran-booster-provider-task="' ) );
		self::assertSame( 1, substr_count( $default_html, 'hx-boost="true"' ) );
		$dom             = new \DOMDocument();
		$previous_errors = libxml_use_internal_errors( true );
		$dom->loadHTML( $default_html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous_errors );
		$xpath      = new \DOMXPath( $dom );
		$task_links = $xpath->query( '//ul[contains(concat(" ", normalize-space(@class), " "), " filter-links ")]/li/a[@data-ran-booster-provider-task]' );
		self::assertInstanceOf( \DOMNodeList::class, $task_links );
		self::assertSame( 2, $task_links->length );
		self::assertStringContainsString( 'data-ran-booster-provider-task-progress', $default_html );
		self::assertStringContainsString( 'data-ran-booster-provider-task-error', $default_html );
		self::assertMatchesRegularExpression(
			'/<nav class="ran-booster-provider-task-tabs"[\s\S]+data-ran-booster-provider-task-progress[\s\S]+<\/nav>/',
			$default_html
		);
		self::assertMatchesRegularExpression(
			'/panel=repositories"[^>]+data-ran-booster-provider-task="repositories"[^>]+aria-current="page">Repositories<\/a>/',
			$default_html
		);
		self::assertStringNotContainsString( 'panel=status', $default_html );
		self::assertStringNotContainsString( 'panel=webhook-receiver', $default_html );
		self::assertStringNotContainsString( 'id="ran-booster-provider-status-heading"', $default_html );
		self::assertStringNotContainsString( 'Release packages recorded', $default_html );
		self::assertStringNotContainsString( 'workflows need review', $default_html );
		self::assertStringNotContainsString( 'Repository hooks', $default_html );
		self::assertStringNotContainsString( 'id="ran-booster-webhook-instructions-heading"', $default_html );

		$provider_task      = 'push-to-deploy';
		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$setup_html = (string) ob_get_clean();

		// Only the task navigation is boosted; the manual setup disclosure carries no internal link.
		self::assertSame( 1, substr_count( $setup_html, 'hx-boost="true"' ) );
		self::assertMatchesRegularExpression(
			'/id="ran-booster-provider-task-tab-push-to-deploy"[^>]+panel=push-to-deploy"[^>]+data-ran-booster-provider-task="push-to-deploy"[^>]+aria-current="page">Push-to-Deploy<\/a>/',
			$setup_html
		);
		self::assertStringContainsString( 'aria-labelledby="ran-booster-provider-task-tab-push-to-deploy"', $setup_html );
		self::assertStringNotContainsString( 'id="ran-booster-webhook-instructions-heading"', $setup_html );
		self::assertStringContainsString( 'Updates a Branch package on this site when you push to its branch on Bitbucket, via a webhook trigger.', $setup_html );
		self::assertStringNotContainsString( 'This Git provider uses one shared receiver on this site.', $setup_html );
		self::assertStringContainsString( 'id="ran-booster-webhook-secrets-heading"', $setup_html );
		self::assertStringContainsString( 'data-ran-booster-ui-disclosure="provider-push-readiness"', $setup_html );
		self::assertStringContainsString( '<span data-ran-booster-ui-disclosure-heading="h4">Readiness</span>', $setup_html );
		self::assertStringContainsString( '<span class="ran-booster-push-readiness-disclosure__summary">No webhook secret yet</span>', $setup_html );
		self::assertStringNotContainsString( 'Manage repositories', $setup_html );
		self::assertStringContainsString( 'panel=repositories', $setup_html );
		self::assertStringContainsString( 'Payload URL', $setup_html );
		self::assertStringContainsString( 'application/json', $setup_html );
		self::assertStringContainsString( 'Repository push', $setup_html );
		self::assertStringContainsString( 'Open Bitbucket instructions', $setup_html );
		self::assertStringContainsString( 'Detailed manual setup and troubleshooting', $setup_html );
		self::assertStringNotContainsString( 'Choose a webhook secret', $setup_html );
		self::assertStringNotContainsString( 'Manage webhook automatically', $setup_html );
		self::assertStringNotContainsString( 'enable Automatic from package settings', $setup_html );
		self::assertStringNotContainsString( 'GitHub', $setup_html );

		$provider_task         = 'repositories';
		$provider_repositories = array(
			'available'    => true,
			'repositories' => array(),
		);
		$provider_view_data    = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$repositories_html = (string) ob_get_clean();

		self::assertSame( 1, substr_count( $repositories_html, 'hx-boost="true"' ) );
		self::assertMatchesRegularExpression(
			'/panel=repositories"[^>]+data-ran-booster-provider-task="repositories"[^>]+aria-current="page">Repositories<\/a>/',
			$repositories_html
		);
		self::assertStringContainsString( '<h4 id="ran-booster-managed-webhook-repositories-heading" class="ran-booster-section__title">Managed repositories</h4>', $repositories_html );
		self::assertStringContainsString( 'No managed Bitbucket repositories are available yet.', $repositories_html );
		self::assertStringContainsString( 'page=ran-booster-plugins-create&amp;provider=bb', $repositories_html );
		self::assertMatchesRegularExpression( '~width="15" height="15"[^>]*>.*?</svg><span>Install a plugin</span></a>~s', $repositories_html );
		self::assertStringContainsString( 'page=ran-booster-themes-create&amp;provider=bb', $repositories_html );
		self::assertMatchesRegularExpression( '~width="15" height="15"[^>]*>.*?</svg><span>Install a theme</span></a>~s', $repositories_html );
		self::assertStringNotContainsString( 'Assisted Hooks', $repositories_html );
		self::assertStringNotContainsString( 'GitHub', $repositories_html );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_provider_repositories_keeps_incomplete_inventory_warning_and_omits_removed_status_counts(): void {
		$provider              = $this->provider_without_optional_settings();
		$credential_profiles   = array();
		$webhook_profiles      = array();
		$provider_task         = 'repositories';
		$provider_repositories = array(
			'available'    => true,
			'repositories' => array(
				array(
					'target'                    => 'owner/releases',
					'repository_id'             => 'release-42',
					'source'                    => 'release_asset',
					'package_references'        => array( 'first/plugin.php', 'second/plugin.php' ),
					'package_summaries'         => array(
						array(
							'type'              => 'plugin',
							'identifier'        => 'first/plugin.php',
							'display_name'      => 'First plugin',
							'settings_url'      => 'https://example.test/first',
							'source'            => 'release_asset',
							'source_revision'   => 1,
							'branch'            => '',
							'subdirectory'      => '',
							'deployment_policy' => 'manual',
						),
					),
					'package_summaries_omitted' => 1,
				),
			),
		);
		$provider_view_data    = $this->provider_view_data( get_defined_vars() );
		self::assertTrue( $provider_view_data['repository_inventory_available'] );
		self::assertArrayNotHasKey( 'repository_integration_summary', $provider_view_data );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'Package inventory incomplete', $html );
		self::assertStringNotContainsString( 'Release packages recorded', $html );
		self::assertStringNotContainsString( 'Release workflow observations', $html );
		self::assertStringNotContainsString( '0 workflows need review', $html );
		self::assertStringNotContainsString( 'observation shown needs review', $html );
		self::assertStringNotContainsString( 'observations shown need review', $html );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_provider_repository_detail_keeps_supplied_workflow_observation_while_overview_omits_status_counts(): void {
		$provider                             = $this->provider_without_optional_settings();
		$provider['capabilities']['webhooks'] = true;
		$provider['webhook_scopes']           = $this->webhook_scopes();
		$credential_profiles                  = array();
		$webhook_profiles                     = array();
		$provider_repositories                = array(
			'available'    => true,
			'repositories' => array(
				array(
					'target'            => 'owner/release',
					'repository_id'     => 'release-42',
					'source'            => 'release_asset',
					'package_summaries' => array(
						array(
							'type'              => 'plugin',
							'identifier'        => 'release/plugin.php',
							'display_name'      => 'Release plugin',
							'settings_url'      => 'https://example.test/release-settings',
							'source'            => 'release_asset',
							'source_revision'   => 1,
							'branch'            => '',
							'subdirectory'      => '',
							'deployment_policy' => 'manual',
						),
					),
					'retained_webhook'  => array(
						'evidence_available'        => true,
						'local_secret_coverage'     => 'repository',
						'branch_package_references' => array(),
					),
				),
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
		$provider_task      = 'push-to-deploy';
		$provider_view_data = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$push_html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Release packages recorded', $push_html );
		self::assertStringNotContainsString( 'Release workflow observations', $push_html );
		self::assertStringNotContainsString( '0 workflows need review', $push_html );
		self::assertSame( 1, substr_count( $push_html, 'View activity' ) );

		$provider_task           = 'repositories';
		$requested_repository_id = 'release-42';
		$provider_view_data      = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$repository_html = (string) ob_get_clean();
		self::assertStringContainsString( 'Review retained workflow', $repository_html );
		self::assertStringContainsString( 'https://example.test/release-settings', $repository_html );
		self::assertStringNotContainsString( 'Back to repositories', $repository_html );
	}

	public function test_provider_repositories_distinguishes_empty_unavailable_and_partial_inventory(): void {
		foreach ( array( true, false ) as $available ) {
			$provider                             = $this->provider_without_optional_settings();
			$provider['capabilities']['webhooks'] = true;
			$provider['webhook_scopes']           = $this->webhook_scopes();
			$credential_profiles                  = array();
			$webhook_profiles                     = array();
			$provider_repositories                = array(
				'available'    => $available,
				'repositories' => array(),
			);
			$provider_task                        = 'repositories';
			$provider_view_data                   = $this->provider_view_data( get_defined_vars() );
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
			extract( $provider_view_data );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$repositories_html         = (string) ob_get_clean();
			$expected_unavailable_link = '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">Managed repository status</a> is temporarily unavailable.';
			self::assertSame( ! $available, str_contains( $repositories_html, $expected_unavailable_link ) );
			self::assertStringNotContainsString( 'Repository inventory', $repositories_html );

			$provider_task      = 'push-to-deploy';
			$provider_view_data = $this->provider_view_data( get_defined_vars() );
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
			extract( $provider_view_data );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$push_html = (string) ob_get_clean();
			self::assertStringNotContainsString( 'Release packages recorded', $push_html );
			self::assertStringNotContainsString( 'workflows need review', $push_html );
			self::assertStringNotContainsString( 'Repository hooks', $push_html );
			self::assertStringContainsString( 'Readiness not assessed', $push_html );
			self::assertStringNotContainsString( 'Repository inventory is unavailable; shown records may be incomplete.', $push_html );
		}
	}

	public function test_provider_repositories_shows_incomplete_inventory_note_with_saved_records_even_without_webhooks(): void {
		foreach ( array( true, false ) as $webhooks_capable ) {
			$provider                             = $this->provider_without_optional_settings();
			$provider['capabilities']['webhooks'] = $webhooks_capable;
			$provider['webhook_scopes']           = $webhooks_capable ? $this->webhook_scopes() : array();
			$credential_profiles                  = array();
			$webhook_profiles                     = array();
			$provider_repositories                = array(
				'available'    => false,
				'repositories' => array(
					array(
						'target'              => 'owner/saved-record',
						'repository_id'       => 'saved-1',
						'source'              => 'branch',
						'package_references'  => array( 'saved/saved.php' ),
						'automatic_count'     => 0,
						'deployment_policies' => array(
							'automatic' => 0,
							'manual'    => 1,
							'disabled'  => 0,
						),
					),
				),
			);
			$provider_task                        = 'repositories';
			$provider_view_data                   = $this->provider_view_data( get_defined_vars() );
			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
			extract( $provider_view_data );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/provider.php';
			$html                     = (string) ob_get_clean();
			$expected_incomplete_note = '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=installation">Repository inventory</a> is unavailable; shown records may be incomplete.';
			self::assertStringContainsString( 'owner/saved-record', $html );
			self::assertStringContainsString( $expected_incomplete_note, $html );
			self::assertStringNotContainsString( 'Managed repository status', $html );
			self::assertLessThan( (int) strpos( $html, 'ran-booster-collection' ), (int) strpos( $html, $expected_incomplete_note ) );
		}
	}

	public function test_receiver_manual_guidance_keeps_external_links_without_an_internal_repositories_link(): void {
		$providers = array(
			'gh'      => array( 'GitHub', 'https://docs.github.com/en/webhooks/using-webhooks/creating-webhooks#creating-a-repository-webhook', 'https://docs.github.com/en/webhooks/testing-and-troubleshooting-webhooks/viewing-webhook-deliveries' ),
			'bb'      => array( 'Bitbucket', 'https://support.atlassian.com/bitbucket-cloud/docs/manage-webhooks/', 'https://support.atlassian.com/bitbucket-cloud/docs/troubleshoot-webhooks/' ),
			'fixture' => array( 'Fixture Forge', 'https://forge.example.test/setup', 'https://forge.example.test/deliveries' ),
		);
		foreach ( $providers as $code => list( $label, $documentation_url, $delivery_url ) ) {
			foreach ( array( 'distinct', 'same', 'absent' ) as $state ) {
				$provider                             = $this->provider_without_optional_settings();
				$provider['code']                     = $code;
				$provider['label']                    = $label;
				$provider['capabilities']['webhooks'] = true;
				$provider['webhook_scopes']           = $this->webhook_scopes();
				$provider['webhook_setup']            = 'absent' === $state ? null : array(
					'location'                   => 'Repository settings',
					'event'                      => 'Push',
					'documentation_url'          => $documentation_url,
					'delivery_documentation_url' => 'same' === $state ? $documentation_url : $delivery_url,
				);
				$payload_url                          = 'https://example.com/wp-json/ran-booster/v1/webhooks/' . $code;
				$provider_view_data                   = $this->provider_view_data(
					array(
						'provider'                     => $provider,
						'credential_profiles'          => array(),
						'webhook_profiles'             => array(),
						'provider_task'                => 'push-to-deploy',
						'webhook_assistance_readiness' => array(
							'site' => array(
								'status'       => 'ready',
								'reason_codes' => array(),
								'callback_url' => $payload_url,
							),
						),
					)
				);
				// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
				extract( $provider_view_data );
				ob_start();
				require dirname( __DIR__, 2 ) . '/views/provider.php';
				$html     = (string) ob_get_clean();
				$document = new \DOMDocument();
				$document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
				$xpath = new \DOMXPath( $document );
				// The manual setup disclosure no longer carries a Manage repositories link; without provider guidance the standalone link remains.
				$links = $xpath->query( '//a[normalize-space(.)="Manage repositories"]' );
				self::assertNotFalse( $links );
				self::assertCount( 'absent' === $state ? 1 : 0, $links );
				self::assertSame( 0.0, $xpath->evaluate( 'count(//details//a[normalize-space(.)="Manage repositories"])' ) );
				if ( 'absent' === $state ) {
					$link = $links->item( 0 );
					self::assertInstanceOf( \DOMElement::class, $link );
					self::assertSame( '', $link->getAttribute( 'class' ) );
					self::assertSame( $provider_view_data['task_urls']['repositories'], $link->getAttribute( 'href' ) );
					self::assertSame( $provider_view_data['task_request_urls']['repositories'], $link->getAttribute( 'hx-get' ) );
					self::assertSame( 'true', $link->getAttribute( 'hx-boost' ) );
					self::assertSame( '#ran-booster-provider-task-panel', $xpath->evaluate( 'string(ancestor::*[@id="ran-booster-provider-tasks"]/@hx-target)', $link ) );
					self::assertSame( '', $link->getAttribute( 'target' ) );
					self::assertSame( 0.0, $xpath->evaluate( 'count(.//span[@aria-hidden="true"])', $link ) );
				}
				self::assertSame( 'absent' === $state ? 0.0 : 1.0, $xpath->evaluate( 'count(//details[summary[normalize-space(.)="Detailed manual setup and troubleshooting"]][not(@open)])' ) );
				self::assertSame( 'absent' === $state ? 0.0 : 1.0, $xpath->evaluate( 'count(//a[@href="' . $documentation_url . '"])' ) );
				self::assertSame( 'distinct' === $state ? 1.0 : 0.0, $xpath->evaluate( 'count(//a[starts-with(normalize-space(.),"Delivery troubleshooting")])' ) );
				$external = $xpath->query( '//details//a[@target="_blank"]' );
				self::assertNotFalse( $external );
				self::assertCount( 'absent' === $state ? 0 : ( 'same' === $state ? 2 : 3 ), $external );
				foreach ( $external as $anchor ) {
					self::assertInstanceOf( \DOMElement::class, $anchor );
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
				self::assertStringNotContainsString( 'Webhook signatures authorize deployment', $html );
				self::assertStringContainsString( 'Keep the webhook receiver URL reachable: do not cache, challenge or transform its requests on this route.', $html );
				self::assertStringNotContainsString( 'Keep this URL reachable: do not cache, challenge or transform its requests.', $html );
			}
		}
	}

	public function test_receiver_route_does_not_offer_setup_without_normalizer(): void {
		$provider              = $this->provider_without_optional_settings();
		$credential_profiles   = array();
		$webhook_profiles      = array();
		$provider_repositories = array(
			'available'    => false,
			'repositories' => array(),
		);
		$provider_task         = 'push-to-deploy';
		$provider_view_data    = $this->provider_view_data( get_defined_vars() );
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test fixture locals mirror Dashboard output.
		extract( $provider_view_data );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider.php';
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'aria-labelledby="ran-booster-provider-task-tab-push-to-deploy"', $html );
		self::assertStringNotContainsString( 'id="ran-booster-webhook-instructions-heading"', $html );
		self::assertStringContainsString( 'Push-to-Deploy guidance is unavailable for this provider.', $html );
		self::assertStringNotContainsString( 'Payload URL', $html );
		self::assertSame( 1, substr_count( $html, 'View activity' ) );
		self::assertLessThan( (int) strpos( $html, 'ran-booster-standalone-link-row' ), (int) strpos( $html, 'Push-to-Deploy guidance is unavailable for this provider.' ) );
	}
}
