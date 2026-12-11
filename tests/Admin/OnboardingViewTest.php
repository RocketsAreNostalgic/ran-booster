<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';


#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class OnboardingViewTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_admin_test_translations'] = array();
	}

	public function test_omits_redundant_page_label_without_changing_the_onboarding_destinations(): void {
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Ignition'] = 'Allumage';

		$html = $this->render_view();

		self::assertStringNotContainsString( '>Allumage</p>', $html );
		self::assertStringContainsString( 'page=ran-booster-plugins-create', $html );
		self::assertStringContainsString( 'page=ran-booster-themes-create', $html );
	}

	public function test_onboarding_renders_welcome_band_get_started_checklist_and_extensions_card(): void {
		$html = $this->render_view(
			null,
			null,
			array(
				'storage_summary' => array(
					'status'  => 'setup_available',
					'message' => 'Booster can create secure encrypted secrets storage.',
					'url'     => '/settings#ran-booster-storage',
				),
				'inventory'       => array(
					'plugins'  => 0,
					'themes'   => 0,
					'complete' => true,
				),
			)
		);

		self::assertStringContainsString(
			'<section class="ran-booster-page-shell ran-booster-onboarding ran-booster-onboarding--setup"',
			$html
		);
		self::assertStringNotContainsString( 'Prepare your site', $html );
		self::assertStringNotContainsString( 'Public repositories do not need credentials or webhooks.', $html );
		// Old numbered step cards are retired (#770).
		self::assertStringNotContainsString( '1. Secure credential storage', $html );
		self::assertStringNotContainsString( '2. Choose a Git provider', $html );
		self::assertStringNotContainsString( '3. Import or migrate (optional)', $html );
		self::assertStringNotContainsString( '4. Install and manage packages', $html );

		$xpath          = $this->storage_xpath( $html );
		$heading_panels = $xpath->query( '//*[@id="ran-booster-onboarding-heading"]/ancestor::*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-panel ")]' );
		self::assertInstanceOf( \DOMNodeList::class, $heading_panels );
		self::assertCount( 0, $heading_panels );

		// Dark branded Welcome band: h2 heading, body, decorative cream nozzle rings, and Skip onboarding button inside.
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[@class="ran-booster-onboarding__welcome"])' ) );
		self::assertSame( 'Install plugins and themes straight from Git', $xpath->evaluate( 'string(//section[@class="ran-booster-onboarding__welcome"]//h2[@id="ran-booster-onboarding-heading"])' ) );
		self::assertSame(
			'Booster installs and updates your plugins and themes from GitHub, and from more Git providers through extensions. Free and open source, with no middleman between your site and repos.',
			$xpath->evaluate( 'string(//section[@class="ran-booster-onboarding__welcome"]//p[@class="ran-booster-onboarding__welcome-body"])' )
		);
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[@class="ran-booster-onboarding__welcome"]//img[@class="ran-booster-onboarding__welcome-rings" and @alt="" and @aria-hidden="true" and contains(@src,"booster-nozzle-10364e-cream-transparent.svg")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[@class="ran-booster-onboarding__welcome"]/form[contains(@class,"ran-booster-onboarding__welcome-skip")]//button[text()="Skip onboarding"])' ) );

		// Two static Cards sit in the onboarding stack: Get started and Do more with extensions.
		$cards = $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-onboarding__stack ")]/section' );
		self::assertInstanceOf( \DOMNodeList::class, $cards );
		self::assertCount( 2, $cards );
		foreach ( array( 'Get started', 'Do more with extensions' ) as $index => $label ) {
			$card = $cards->item( $index );
			self::assertInstanceOf( \DOMElement::class, $card );
			self::assertSame( 'overview', $card->getAttribute( 'data-ran-booster-card' ) );
			self::assertTrue( $card->hasAttribute( 'class' ) && in_array( 'ran-booster-card', explode( ' ', $card->getAttribute( 'class' ) ), true ) );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes this native property.
			self::assertStringContainsString( $label, $card->textContent );
		}

		// Three-segment progress bar: 1 of 2 set up, provider filled, package unfilled, storage dashed optional.
		self::assertSame( '1 of 2 set up · secure storage is optional', $xpath->evaluate( 'string(//p[@class="ran-booster-onboarding__progress-summary"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@class="ran-booster-onboarding__progress-bar" and @aria-hidden="true"])' ) );
		self::assertSame( 3.0, $xpath->evaluate( 'count(//div[@class="ran-booster-onboarding__progress-bar"]/span)' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//span[@data-ran-booster-onboarding-segment="provider" and contains(@class,"is-complete")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//span[@data-ran-booster-onboarding-segment="package" and not(contains(@class,"is-complete"))])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//span[@data-ran-booster-onboarding-segment="storage" and contains(@class,"ran-booster-onboarding__progress-segment--optional") and not(contains(@class,"is-complete"))])' ) );

		// Four unnumbered Get started rows in exact decided order with screen-reader state text beside each icon.
		$steps = $xpath->query( '//ul[@class="ran-booster-onboarding__steps"]/li' );
		self::assertInstanceOf( \DOMNodeList::class, $steps );
		self::assertCount( 4, $steps );
		self::assertSame( 'Git provider', $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="provider"]//h4)' ) );
		self::assertSame( 'Booster ships with GitHub support. More Git providers are available as extensions.', $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="provider"]//p[@class="ran-booster-onboarding__step-description"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//li[@data-ran-booster-onboarding-step="provider"]//svg[contains(@class,"is-success")])' ) );
		self::assertSame( 'Done', $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="provider"]//span[@class="ran-booster-onboarding__step-icon"]/span[@class="screen-reader-text"])' ) );

		self::assertSame( 'Your first plugin or theme', $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="package"]//h4)' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//li[@data-ran-booster-onboarding-step="package"]//svg[contains(@class,"is-success")])' ) );
		self::assertSame( 'Not set up', $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="package"]//span[@class="ran-booster-onboarding__step-icon"]/span[@class="screen-reader-text"])' ) );

		self::assertSame( 'Secure storage', $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="storage"]//h4)' ) );
		self::assertSame( "When you're ready", $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="storage"]//span[@data-ran-booster-badge and @data-ran-booster-badge-intent="none"])' ) );
		self::assertSame( 'Optional', $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="storage"]//span[@class="ran-booster-onboarding__step-icon"]/span[@class="screen-reader-text"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//li[@data-ran-booster-onboarding-step="storage"]//*[@data-ran-booster-storage-status or (@data-ran-booster-badge and @data-ran-booster-badge-intent!="none")])' ), 'Unset storage shows no warning badge on onboarding.' );
		self::assertSame( '/settings#ran-booster-storage', $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="storage"]//a[text()="Review storage"]/@href)' ) );

		self::assertSame( 'Moving to or from another site', $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="migration"]//h4)' ) );
		self::assertSame( "When you're ready", $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="migration"]//span[@data-ran-booster-badge and @data-ran-booster-badge-intent="none"])' ) );
		self::assertSame( 'Optional', $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="migration"]//span[@class="ran-booster-onboarding__step-icon"]/span[@class="screen-reader-text"])' ) );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=portability', $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="migration"]//a[text()="Transporter"]/@href)' ) );

		// Slim Do more with extensions card names no provider and keeps its Browse extensions button; Git provider row hides Browse extensions when more than one provider is active.
		$extensions_text = $xpath->evaluate( 'string(//section[@aria-labelledby="ran-booster-onboarding-extensions-heading"])' );
		self::assertStringNotContainsString( 'GitHub', $extensions_text );
		self::assertStringNotContainsString( 'Bitbucket', $extensions_text );
		self::assertStringNotContainsString( 'GitLab', $extensions_text );
		self::assertSame( 1, substr_count( $html, '>Browse extensions</a>' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//li[@data-ran-booster-onboarding-step="provider"]//a[text()="Browse extensions"])' ) );

		// When only GitHub is active (no extension provider), the Git provider row shows Browse extensions.
		$github_only_html  = $this->render_view(
			array(
				array(
					'label' => 'GitHub',
					'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
				),
			)
		);
		$github_only_xpath = $this->storage_xpath( $github_only_html );
		self::assertSame( 2, substr_count( $github_only_html, '>Browse extensions</a>' ) );
		self::assertSame( 1.0, $github_only_xpath->evaluate( 'count(//li[@data-ran-booster-onboarding-step="provider"]//a[text()="Browse extensions"])' ) );
	}

	public function test_onboarding_done_states_fill_segments_and_keep_install_and_review_buttons(): void {
		$html  = $this->render_view(
			null,
			null,
			array(
				'inventory'       => array(
					'plugins'  => 1,
					'themes'   => 0,
					'complete' => true,
				),
				'storage_summary' => array(
					'status'  => 'storage_healthy',
					'message' => 'Encrypted secrets storage is configured and authenticated.',
					'url'     => '/settings#ran-booster-storage',
				),
			)
		);
		$xpath = $this->storage_xpath( $html );

		// Once both required items and storage are set up, all three segments fill and the summary reads "All set up".
		self::assertSame( 'All set up', $xpath->evaluate( 'string(//p[@class="ran-booster-onboarding__progress-summary"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//span[@data-ran-booster-onboarding-segment="provider" and contains(@class,"is-complete")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//span[@data-ran-booster-onboarding-segment="package" and contains(@class,"is-complete")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//span[@data-ran-booster-onboarding-segment="storage" and contains(@class,"is-complete")])' ) );

		// Your first plugin or theme shows a tick while keeping Install a plugin and Install a theme buttons (#862, 2026-12-05).
		self::assertSame( 1.0, $xpath->evaluate( 'count(//li[@data-ran-booster-onboarding-step="package" and @data-ran-booster-onboarding-state="done"]//svg[contains(@class,"is-success")])' ) );
		self::assertSame( 'Done', $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="package"]//span[@class="ran-booster-onboarding__step-icon"]/span[@class="screen-reader-text"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//li[@data-ran-booster-onboarding-step="package"]//a[text()="Install a plugin"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//li[@data-ran-booster-onboarding-step="package"]//a[text()="Install a theme"])' ) );

		// Secure storage shows a tick, truthful badge, and keeps Review storage button.
		self::assertSame( 1.0, $xpath->evaluate( 'count(//li[@data-ran-booster-onboarding-step="storage" and @data-ran-booster-onboarding-state="done"]//svg[contains(@class,"is-success")])' ) );
		self::assertSame( 'Done', $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="storage"]//span[@class="ran-booster-onboarding__step-icon"]/span[@class="screen-reader-text"])' ) );
		self::assertSame( 'Healthy', $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="storage"]//span[@data-ran-booster-storage-status="storage_healthy"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//li[@data-ran-booster-onboarding-step="storage"]//a[@href="/settings#ran-booster-storage" and text()="Review storage"])' ) );
	}

	public function test_onboarding_progress_summary_drops_optional_suffix_only_when_storage_is_ready(): void {
		$cases = array(
			'path_configured_no_packages'   => array( 'path_configured', 0, '1 of 2 set up' ),
			'storage_healthy_no_packages'   => array( 'storage_healthy', 0, '1 of 2 set up' ),
			'path_configured_with_packages' => array( 'path_configured', 1, 'All set up' ),
			'setup_available_no_packages'   => array( 'setup_available', 0, '1 of 2 set up · secure storage is optional' ),
			'setup_available_with_packages' => array( 'setup_available', 1, '2 of 2 set up · secure storage is optional' ),
			'manual_required_with_packages' => array( 'manual_required', 1, '2 of 2 set up · secure storage is optional' ),
			'unsupported_no_packages'       => array( 'unsupported', 0, '1 of 2 set up · secure storage is optional' ),
		);
		foreach ( $cases as $label => list( $status, $plugins, $expected_summary ) ) {
			$html  = $this->render_view(
				null,
				null,
				array(
					'inventory'       => array(
						'plugins'  => $plugins,
						'themes'   => 0,
						'complete' => true,
					),
					'storage_summary' => array(
						'status'  => $status,
						'message' => 'Storage message.',
						'url'     => '/settings#ran-booster-storage',
					),
				)
			);
			$xpath = $this->storage_xpath( $html );
			self::assertSame(
				$expected_summary,
				$xpath->evaluate( 'string(//p[@class="ran-booster-onboarding__progress-summary"])' ),
				$label
			);
		}
	}

	public function test_onboarding_surfaces_unadmitted_provider_on_git_provider_row_and_decrements_progress(): void {
		$unadmitted = array(
			array(
				'code'     => 'gh',
				'label'    => 'GitHub',
				'url'      => '/github',
				'admitted' => false,
				'message'  => 'Bundled GitHub failed to load.',
			),
		);

		$without_packages = $this->storage_xpath(
			$this->render_view(
				null,
				null,
				array(
					'provider_summaries' => $unadmitted,
					'inventory'          => array(
						'plugins'  => 0,
						'themes'   => 0,
						'complete' => true,
					),
					'storage_summary'    => array(
						'status'  => 'setup_available',
						'message' => 'Setup available.',
						'url'     => '/settings#ran-booster-storage',
					),
				)
			)
		);
		self::assertSame( '0 of 2 set up · secure storage is optional', $without_packages->evaluate( 'string(//p[@class="ran-booster-onboarding__progress-summary"])' ) );
		self::assertSame( 1.0, $without_packages->evaluate( 'count(//span[@data-ran-booster-onboarding-segment="provider" and not(contains(@class,"is-complete"))])' ) );
		self::assertSame( 1.0, $without_packages->evaluate( 'count(//li[@data-ran-booster-onboarding-step="provider" and @data-ran-booster-onboarding-state="attention"]//svg[contains(@class,"is-warning")])' ) );
		self::assertSame( 0.0, $without_packages->evaluate( 'count(//li[@data-ran-booster-onboarding-step="provider"]//svg[contains(@class,"is-success")])' ) );
		self::assertSame( 'Needs attention', $without_packages->evaluate( 'string(//li[@data-ran-booster-onboarding-step="provider"]//span[@class="ran-booster-onboarding__step-icon"]/span[@class="screen-reader-text"])' ) );
		self::assertSame( 'GitHub: Bundled GitHub failed to load.', $without_packages->evaluate( 'string(//li[@data-ran-booster-onboarding-step="provider"]//p[@class="ran-booster-onboarding__step-attention"])' ) );

		$with_packages = $this->storage_xpath(
			$this->render_view(
				null,
				null,
				array(
					'provider_summaries' => $unadmitted,
					'inventory'          => array(
						'plugins'  => 1,
						'themes'   => 0,
						'complete' => true,
					),
					'storage_summary'    => array(
						'status'  => 'storage_healthy',
						'message' => 'Storage ready.',
						'url'     => '/settings#ran-booster-storage',
					),
				)
			)
		);
		self::assertSame( '1 of 2 set up', $with_packages->evaluate( 'string(//p[@class="ran-booster-onboarding__progress-summary"])' ) );
		self::assertSame( 1.0, $with_packages->evaluate( 'count(//span[@data-ran-booster-onboarding-segment="provider" and not(contains(@class,"is-complete"))])' ) );
		self::assertSame( 1.0, $with_packages->evaluate( 'count(//span[@data-ran-booster-onboarding-segment="package" and contains(@class,"is-complete")])' ) );
		self::assertSame( 1.0, $with_packages->evaluate( 'count(//span[@data-ran-booster-onboarding-segment="storage" and contains(@class,"is-complete")])' ) );
	}

	public function test_onboarding_renders_calm_warning_icon_and_badge_for_unsupported_storage(): void {
		$html  = $this->render_view(
			null,
			null,
			array(
				'storage_summary' => array(
					'status'  => 'unsupported',
					'message' => 'Automatic setup is not supported on this host.',
					'url'     => '/settings#ran-booster-storage',
				),
			)
		);
		$xpath = $this->storage_xpath( $html );

		self::assertSame( 1.0, $xpath->evaluate( 'count(//li[@data-ran-booster-onboarding-step="storage" and @data-ran-booster-onboarding-state="attention"]//svg[contains(@class,"is-warning")])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//li[@data-ran-booster-onboarding-step="storage"]//svg[contains(@class,"is-error")])' ) );
		self::assertSame( 'Needs attention', $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="storage"]//span[@class="ran-booster-onboarding__step-icon"]/span[@class="screen-reader-text"])' ) );
		self::assertSame( 'Unavailable', $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="storage"]//span[@data-ran-booster-storage-status="unsupported"])' ) );
		self::assertSame( 'medium', $xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="storage"]//span[@data-ran-booster-storage-status="unsupported"]/@data-ran-booster-badge-intent)' ) );

		$pending_xpath = $this->storage_xpath(
			$this->render_view(
				null,
				null,
				array(
					'storage_summary' => array(
						'status'  => 'pending_verification',
						'message' => 'Waiting for verification.',
						'url'     => '/settings#ran-booster-storage',
					),
				)
			)
		);
		self::assertSame( 'Verification pending', $pending_xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="storage"]//span[@class="ran-booster-onboarding__step-icon"]/span[@class="screen-reader-text"])' ) );
	}

	public function test_renders_provider_package_and_help_destinations(): void {
		$html = $this->render_view();

		self::assertStringContainsString( '>GitHub</a>', $html );
		self::assertStringContainsString( '>Bitbucket</a>', $html );
		self::assertStringContainsString( 'page=ran-booster-plugins-create', $html );
		self::assertStringContainsString( '>Install a plugin</a>', $html );
		self::assertStringContainsString( 'page=ran-booster-themes-create', $html );
		self::assertStringContainsString( '>Install a theme</a>', $html );
		self::assertStringContainsString( '>Review storage</a>', $html );
		self::assertStringContainsString( '>Transporter</a>', $html );
		self::assertSame( 1, substr_count( $html, '>Browse extensions</a>' ) );
		self::assertStringContainsString(
			'page=ran-booster&amp;tab=documentation#ran-booster-credential-storage">Learn how Booster manages credentials and keys</a>',
			$this->render_storage_status( 'storage_healthy', 'automatic' )
		);
			self::assertStringContainsString(
				'page=ran-booster&amp;tab=documentation#ran-booster-manual-storage-override">Manual storage override</a>',
				$this->render_storage_status( 'storage_healthy', 'automatic' )
			);
	}

	public function test_escapes_provider_labels_and_every_url(): void {
		$html = $this->render_view(
			array(
				array(
					'label' => 'GitLab <script>alert(1)</script>',
					'url'   => 'https://example.test/?unsafe="value"',
				),
			)
		);

		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringContainsString( 'GitLab &lt;script&gt;alert(1)&lt;/script&gt;', $html );
		self::assertStringContainsString( 'unsafe=&quot;value&quot;', $html );
	}

	public function test_provides_aprovider_fallback_and_uses_the_plugin_text_domain(): void {
		$html = $this->render_view( array() );

		self::assertSame( 2, substr_count( $html, '>Browse extensions</a>' ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture source is inspected without a WordPress runtime.
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/views/onboarding.php' );

		self::assertStringContainsString(
			"esc_html_e( 'Install plugins and themes straight from Git', 'ran-booster' )",
			$source
		);
		self::assertStringContainsString( "esc_html_e( 'Browse extensions', 'ran-booster' )", $source );
		self::assertStringNotContainsString( 'credential_profiles', $source );
		self::assertStringNotContainsString( 'webhook_profiles', $source );
	}

	public function test_renders_protected_one_click_setup_and_escaped_manual_fallback(): void {
		$html = $this->render_view(
			null,
			array(
				'status'              => 'setup_available',
				'message'             => 'Booster can create secure encrypted secrets storage.',
				'candidate_path'      => '/private/<canary>/ran-booster-store.json',
				'path_source'         => 'automatic',
				'can_provision'       => true,
				'action_url'          => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview',
				'manual_preflight'    => 'Verify that existing components are not symbolic links.',
				'directory_commands'  => array(
					"mkdir -p -- '/private/<canary>'",
					"test ! -L '/private/</textarea><script>'",
				),
				'config_alternatives' => array(
					'define' => "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/<canary>' );",
					'wp_cli' => "wp --path='/wordpress' config set RAN_BOOSTER_ENCRYPTED_SECRETS_DIR '/private/<canary>' --type=constant",
				),
			)
		);

		self::assertStringContainsString( 'name="ran_booster[action]" value="create-secure-storage"', $html );
		self::assertStringContainsString( 'value="ran-booster-create-secure-storage"', $html );
		self::assertStringContainsString( 'Set up default storage', $html );
		self::assertStringNotContainsString( 'ran-booster-onboarding__storage-details', $html );
		self::assertStringNotContainsString( '/private/&lt;canary&gt;/ran-booster-store.json', $html );
		self::assertStringNotContainsString( '<dt>Storage directory</dt>', $html );
		self::assertStringNotContainsString( '<dt>Storage file</dt>', $html );
		self::assertStringNotContainsString( '<dt>Configuration constant</dt>', $html );
		self::assertStringContainsString( 'Booster checks a private location', $html );
		$xpath = $this->storage_xpath( $html );
		// Background beside the setup button moves into the shared Popover once, keeping its msgid (#783).
		self::assertSame( 1, substr_count( $html, 'Booster checks a private location' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//form[input[@value="create-secure-storage"] and contains(@class,"ran-booster-popover-anchor")]/details[@data-ran-booster-popover and summary/span[@class="screen-reader-text" and .="About default storage setup"]]/div[@data-ran-booster-popover-content]/p[starts-with(.,"Booster checks a private location")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage"]//form[input[@name="ran_booster[action]" and @value="create-secure-storage"] and not(ancestor::details[not(parent::div[@data-ran-booster-ui-disclosure="settings-card"])])])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details/div[@data-ran-booster-ui-disclosure-content]/div[@class="ran-booster-onboarding__storage-manual" and @data-ran-booster-ui-disclosure="settings-storage" and @data-ran-booster-ui-disclosure-density="compact"]/details[@data-ran-booster-ui-disclosure-fallback and contains(@class,"storage-manual") and div[@data-ran-booster-ui-disclosure-content]]//ol/li)' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage"]//div[@class="ran-booster-onboarding__storage-manual" and @data-ran-booster-ui-disclosure="settings-storage" and @data-ran-booster-ui-disclosure-density="compact"]/details[@data-ran-booster-ui-disclosure-fallback and contains(@class,"storage-manual") and div[@data-ran-booster-ui-disclosure-content]]/ancestor::details[not(parent::div[@data-ran-booster-ui-disclosure="settings-card"])])' ) );
		self::assertStringContainsString( 'Custom setup instructions', $html );
		self::assertStringContainsString( 'absolute private directory on durable local storage', $html );
		self::assertStringContainsString( 'owned by PHP, readable and writable by PHP, and mode 0700', $html );
		self::assertStringNotContainsString( '<canary>', $html );
		self::assertStringContainsString( 'readonly aria-label="Directory command 1">mkdir -p -- &#039;/private/&lt;canary&gt;&#039;</textarea>', $html );
		self::assertStringContainsString( 'readonly aria-label="Directory command 2">test ! -L &#039;/private/&lt;/textarea&gt;&lt;script&gt;&#039;</textarea>', $html );
		self::assertMatchesRegularExpression( '~<ol>\s*<li>\s*<p>Create the owner-only private directories:</p>.*?</li>\s*<li>\s*<p>Then choose one configuration method, not both:</p>~s', $html );
		self::assertStringContainsString( 'aria-label="Copy directory command 1"', $html );
		self::assertStringContainsString( 'aria-label="Copy directory command 2"', $html );
		self::assertStringContainsString( 'readonly aria-label="wp-config.php line">' . esc_textarea( "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/<canary>' );" ) . '</textarea>', $html );
		self::assertStringContainsString( 'readonly aria-label="WP-CLI command">' . esc_textarea( "wp --path='/wordpress' config set RAN_BOOSTER_ENCRYPTED_SECRETS_DIR '/private/<canary>' --type=constant" ) . '</textarea>', $html );
		self::assertStringContainsString( 'aria-label="Copy wp-config.php line"', $html );
		self::assertStringContainsString( 'aria-label="Copy WP-CLI command"', $html );
		self::assertStringContainsString( 'data-copy-failed-message="Clipboard access failed. The text is selected; use your browser copy command."', $html );
		self::assertStringNotContainsString( '<script>', $html );
	}

	public function test_configured_storage_renders_status_path_and_source_without_setup_controls(): void {
		$html = $this->render_view(
			null,
			array(
				'status'              => 'path_configured',
				'message'             => 'The private storage path is configured.',
				'candidate_path'      => '/private/canary/ran-booster-store.json',
				'path_source'         => 'automatic',
				'can_provision'       => false,
				'action_url'          => '/admin',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
			)
		);

		self::assertStringContainsString( 'The private storage path is configured.', $html );
		self::assertStringContainsString( 'data-ran-booster-storage-status="path_configured"', $html );
		self::assertStringContainsString( '>Path configured</span>', $html );
		self::assertStringContainsString( 'Storage file', $html );
		self::assertStringContainsString( '/private/canary/ran-booster-store.json', $html );
		self::assertStringContainsString( 'aria-label="Copy storage directory"', $html );
		self::assertStringContainsString( 'aria-label="Copy storage file"', $html );
		self::assertStringContainsString( 'Path selection', $html );
		self::assertStringContainsString( 'Booster default', $html );
		self::assertStringContainsString( 'created when you save the first credential.', $html );
		self::assertStringNotContainsString( 'Storage details', $html );
		self::assertStringNotContainsString( 'ran-booster-onboarding__storage-details', $html );
		self::assertStringNotContainsString( 'Set up default storage', $html );
		self::assertStringNotContainsString( 'Manual setup instructions', $html );
	}

	public function test_renders_apathless_token_bound_storage_adoption_form(): void {
		$token = str_repeat( 'b', 64 );
		$html  = $this->render_view(
			null,
			array(
				'status'              => 'storage_needs_attention',
				'reason_code'         => 'storage_directory_unavailable',
				'message'             => 'Current storage is missing.',
				'candidate_path'      => '/private/.ran-booster/0123456789abcdef/ran-booster-store.json',
				'path_source'         => 'automatic',
				'can_provision'       => false,
				'action_url'          => '/admin',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
				'recovery'            => array(
					'state'               => 'available',
					'message'             => 'Authenticated prior storage found.',
					'candidate_path'      => '/private/.ran-booster/abcdef0123456789/ran-booster-store.json',
					'candidate_directory' => '/private/.ran-booster/abcdef0123456789',
					'token'               => $token,
					'can_adopt'           => true,
				),
			)
		);

		self::assertStringContainsString( 'Existing Booster storage found', $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="adopt-secure-storage"', $html );
		self::assertSame( 1.0, $this->storage_xpath( $html )->evaluate( 'count(//div[@id="ran-booster-storage"]//form[input[@value="adopt-secure-storage"] and not(ancestor::details[not(parent::div[@data-ran-booster-ui-disclosure="settings-card"])])])' ) );
		self::assertStringContainsString( 'value="ran-booster-adopt-secure-storage"', $html );
		self::assertStringContainsString( 'name="ran_booster[recovery_token]" value="' . $token . '"', $html );
		self::assertStringNotContainsString( 'name="ran_booster[candidate_path]"', $html );
		self::assertStringContainsString( 'current registered Git provider credential shape', $html );
		self::assertSame( 1, substr_count( $html, 'current registered Git provider credential shape' ) );
		self::assertSame( 1.0, $this->storage_xpath( $html )->evaluate( 'count(//form[input[@value="adopt-secure-storage"]]/details[@data-ran-booster-popover and summary/span[.="What this check proves"]]/div[@data-ran-booster-popover-content]/p[contains(.,"current registered Git provider credential shape")])' ) );
	}

	public function test_renders_an_explicit_typed_orphaned_key_reset_with_permanent_loss_warning(): void {
		$html = $this->render_view(
			null,
			array(
				'status'              => 'storage_needs_attention',
				'reason_code'         => 'storage_file_missing',
				'message'             => 'The database key exists but the file is missing.',
				'candidate_path'      => '/private/.ran-booster/0123456789abcdef/ran-booster-store.json',
				'path_source'         => 'automatic',
				'can_provision'       => false,
				'action_url'          => '/admin',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
				'recovery'            => array(
					'state'               => 'reset_available',
					'message'             => 'An orphaned database key was found.',
					'candidate_path'      => null,
					'candidate_directory' => null,
					'token'               => null,
					'can_adopt'           => false,
					'can_reset'           => true,
					'reset_confirmation'  => 'RESET STORAGE',
				),
			)
		);

		self::assertStringContainsString( 'Start over with empty credential storage', $html );
		self::assertStringContainsString( 'Permanent reset:', $html );
		self::assertStringContainsString( 'webhook secret', $html );
		self::assertStringContainsString( 'not a complete credential backup', $html );
		self::assertStringContainsString( 'credential-only recovery for an already-managed package', $html );
		self::assertStringContainsString( 'never contains webhook secrets', $html );
		self::assertStringContainsString( 'Reset credential storage', $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="reset-empty-storage"', $html );
		self::assertSame( 1.0, $this->storage_xpath( $html )->evaluate( 'count(//div[@id="ran-booster-storage"]//form[input[@value="reset-empty-storage"] and not(ancestor::details[not(parent::div[@data-ran-booster-ui-disclosure="settings-card"])])])' ) );
		self::assertStringContainsString( 'value="ran-booster-reset-empty-storage"', $html );
		self::assertStringContainsString( 'name="ran_booster[reset_confirmation]"', $html );
		self::assertStringContainsString( 'pattern="RESET STORAGE"', $html );
		self::assertStringNotContainsString( 'adopt-secure-storage', $html );
	}

	public function test_renders_the_same_restore_first_escape_hatch_when_the_database_key_is_missing(): void {
		$html = $this->render_view(
			null,
			array(
				'status'              => 'storage_needs_attention',
				'reason_code'         => 'storage_key_missing',
				'message'             => 'The encrypted file exists but its database key is missing.',
				'candidate_path'      => '/private/.ran-booster/0123456789abcdef/ran-booster-store.json',
				'path_source'         => 'automatic',
				'can_provision'       => false,
				'action_url'          => '/admin',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
				'recovery'            => array(
					'state'               => 'reset_available',
					'message'             => 'Orphaned encrypted storage was found.',
					'candidate_path'      => null,
					'candidate_directory' => null,
					'token'               => null,
					'can_adopt'           => false,
					'can_reset'           => true,
					'reset_confirmation'  => 'RESET STORAGE',
				),
			)
		);

		self::assertStringContainsString( 'data-ran-booster-storage-reason="storage_key_missing"', $html );
		self::assertStringContainsString( 'Restore the matching ran-booster-store.json and database key from the same backup', $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="reset-empty-storage"', $html );
		self::assertStringContainsString( 'Reset credential storage', $html );
	}

	public function test_healthy_and_broken_storage_use_truthful_statuses(): void {
		$healthy = $this->render_storage_status(
			'storage_healthy',
			'manual',
			'Encrypted secrets storage is configured and authenticated.'
		);
		self::assertStringContainsString( '>Healthy</span>', $healthy );
		self::assertStringContainsString( '<dd><code class="ran-booster-onboarding__storage-inline">Configured path</code></dd>', $healthy );
		self::assertStringNotContainsString( 'Custom wp-config.php path', $healthy );
		self::assertMatchesRegularExpression( '/<dt>Configuration constant<\/dt><dd>\s*<code class="ran-booster-onboarding__storage-inline">Not configured<\/code>\s*<\/dd>/', $healthy );
		self::assertStringContainsString( 'the key is stored separately.', $healthy );
		// The facts sit directly in the Card body, with no inner disclosure, followed by the links.
		$healthy_xpath = $this->storage_xpath( $healthy );
		self::assertSame( 1.0, $healthy_xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details[not(@open)]/div[@data-ran-booster-ui-disclosure-content]/dl[@class="ran-booster-onboarding__storage-facts"])' ) );
		self::assertSame( 1.0, $healthy_xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details/div[@data-ran-booster-ui-disclosure-content]/dl/following-sibling::p[@class="ran-booster-onboarding__storage-documentation"])' ) );
		// The note is plain muted text inside the Storage file row, directly after the path field; it is not a Notice or a separate paragraph.
		self::assertSame( 1.0, $healthy_xpath->evaluate( 'count(//dl[@class="ran-booster-onboarding__storage-facts"]/div[dt="Storage file"]/dd/span[contains(@class,"ran-booster-copy-value")]/following-sibling::p[@class="description ran-booster-onboarding__storage-facts-note" and .="Credentials are encrypted in this file; the key is stored separately."])' ) );
		self::assertSame( 0.0, $healthy_xpath->evaluate( 'count(//dl/following-sibling::p[contains(@class,"storage-facts-note")])' ) );
		self::assertSame( 0.0, $healthy_xpath->evaluate( 'count(//*[contains(@class,"storage-facts-note")][contains(@class,"notice")])' ) );
		// Short facts sit inline with their label; the long paths stay stacked.
		self::assertSame( 1.0, $healthy_xpath->evaluate( 'count(//dl/div[contains(@class,"storage-fact--inline")][dt="Configuration constant"])' ) );
		self::assertSame( 0.0, $healthy_xpath->evaluate( 'count(//dl/div[contains(@class,"storage-fact--inline")][dt="Storage file" or dt="Storage directory"])' ) );
		self::assertSame( 0.0, $healthy_xpath->evaluate( 'count(//details//details)' ) );
		self::assertStringNotContainsString( 'Storage details', $healthy );
		self::assertStringNotContainsString( 'ran-booster-onboarding__storage-details', $healthy );
		self::assertSame( 1, substr_count( $healthy, 'Encrypted secrets storage is configured and authenticated.' ), 'The state sentence appears only in the header.' );
		self::assertSame( 1.0, $healthy_xpath->evaluate( 'count(//summary/span[@data-ran-booster-ui-disclosure-heading="h3"]/span[@class="ran-booster-troubleshooting__entry-description" and .="Encrypted secrets storage is configured and authenticated."])' ) );
		self::assertSame( 1.0, $healthy_xpath->evaluate( 'count(//summary/span[@data-ran-booster-ui-disclosure-meta]/span[@data-ran-booster-storage-status="storage_healthy" and .="Healthy"])' ) );
		self::assertSame( 0.0, $healthy_xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details/div[@data-ran-booster-ui-disclosure-content]//*[contains(text(),"Encrypted secrets storage is configured")])' ) );
		$path    = strpos( $healthy, 'Storage file' );
		$source  = strpos( $healthy, 'Path selection' );
		$storage = strpos( $healthy, 'Secure credential storage' );
		self::assertIsInt( $path );
		self::assertIsInt( $source );
		self::assertIsInt( $storage );
		self::assertLessThan( $source, $storage );

		$broken = $this->render_storage_status( 'storage_needs_attention', 'manual' );
		self::assertStringContainsString( '>Storage needs attention</span>', $broken );
		$broken_xpath = $this->storage_xpath( $broken );
		self::assertSame( 1.0, $broken_xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details[@open]/div[@data-ran-booster-ui-disclosure-content]/dl[@class="ran-booster-onboarding__storage-facts"])' ) );
		self::assertSame( 1.0, $broken_xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details/div[@data-ran-booster-ui-disclosure-content]/div[@data-ran-booster-ui-disclosure="settings-storage"]/details[@open and contains(@class,"storage-manual")])' ) );
		self::assertStringNotContainsString( 'Storage details', $broken );
		self::assertStringNotContainsString( 'the key is stored separately.', $broken );
		self::assertStringContainsString( 'Use a different storage location', $broken );
		self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $broken );
		self::assertStringContainsString( '&#039;/absolute/private/path&#039;', $broken );
		self::assertStringContainsString( 'aria-label="Copy example wp-config.php line"', $broken );
		self::assertStringContainsString( 'aria-label="Copy example WP-CLI command"', $broken );
		self::assertStringContainsString( 'aria-label="Copy environment-managed wp-config.php bridge"', $broken );
		self::assertStringContainsString( "\tdefine( &#039;RAN_BOOSTER_ENCRYPTED_SECRETS_DIR&#039;, \$ran_booster_secrets_dir );\n}", $broken );
		self::assertStringContainsString( 'if ( is_string( $ran_booster_secrets_dir ) &amp;&amp; &#039;&#039; !== trim( $ran_booster_secrets_dir ) )', $broken );
		self::assertStringContainsString( 'Define this directory constant in wp-config.php before WordPress loads plugins.', $broken );
		self::assertStringNotContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE', $broken );
		self::assertStringContainsString( 'getenv', $broken );
		self::assertStringContainsString( 'data-ran-booster-storage-reason="storage_needs_attention"', $broken );
		self::assertStringContainsString( '<strong>Diagnostic code:</strong> <code>storage_needs_attention</code>', $broken );
	}

	/**
	 * The Settings storage Card rests closed only while storage is healthy and
	 * nothing needs a decision. Every other state, and any recovery route, opens
	 * it, and each shows its state sentence once, in the header, with the status
	 * badge in the header and no inner "Storage details" disclosure.
	 */
	public function test_storage_card_default_state_covers_every_storage_state(): void {
		$expected = array(
			'storage_healthy'         => array( false, 'Healthy', 'stable' ),
			'path_configured'         => array( true, 'Path configured', 'none' ),
			'storage_needs_attention' => array( true, 'Storage needs attention', 'medium' ),
			'setup_available'         => array( true, 'Setup available', 'none' ),
			'manual_required'         => array( true, 'Needs attention', 'medium' ),
			'unsupported'             => array( true, 'Unavailable', 'high' ),
			'pending_verification'    => array( true, 'Verification pending', 'informational' ),
			'an_unknown_state'        => array( true, 'Status unknown', 'none' ),
		);
		foreach ( $expected as $status => $row ) {
			$message = 'Strapline for ' . $status . '.';
			$html    = $this->render_storage_status( $status, 'automatic', $message );
			$xpath   = $this->storage_xpath( $html );
			self::assertSame( $row[0] ? 1.0 : 0.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details[@open])' ), $status . ' default state' );
			self::assertSame( 1, substr_count( $html, $message ), $status . ' strapline appears once' );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details/summary/span[@data-ran-booster-ui-disclosure-heading="h3"]/span[@class="ran-booster-troubleshooting__entry-description" and .=' . "'" . $message . "'" . '])' ), $status . ' strapline in the header' );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details/summary/span[@data-ran-booster-ui-disclosure-meta]/span[@data-ran-booster-storage-status="' . $status . '" and @data-ran-booster-badge-intent="' . $row[2] . '" and .="' . $row[1] . '"])' ), $status . ' badge in the header' );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage"][@data-ran-booster-ui-disclosure="settings-card" and @data-ran-booster-ui-disclosure-density="prominent"])' ), $status );
			self::assertStringNotContainsString( 'Storage details', $html, $status );
			// Only the manual-location route keeps its own disclosure; the plain facts are flattened.
			self::assertSame( in_array( $status, array( 'storage_needs_attention', 'manual_required' ), true ) ? 1.0 : 0.0, $xpath->evaluate( 'count(//details//details)' ), $status . ' nested disclosures' );
			self::assertSame( 'setup_available' === $status ? 1.0 : 2.0, $xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure-content]/p[@class="ran-booster-onboarding__storage-documentation"]/a)' ), $status . ' links stay in the body' );
			self::assertSame( in_array( $status, array( 'path_configured', 'storage_healthy', 'storage_needs_attention' ), true ) ? 1.0 : 0.0, $xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure-content]/dl[@class="ran-booster-onboarding__storage-facts"])' ), $status . ' facts in the body' );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//dl[ancestor::details[2]])' ), $status );
		}
	}

	public function test_storage_card_opens_for_any_recovery_route_even_when_healthy(): void {
		foreach (
			array(
				'can_adopt' => 'adopt-secure-storage',
				'can_reset' => 'reset-empty-storage',
			) as $route => $action
		) {
			$recovery = array(
				'state'               => 'available',
				'message'             => 'Recovery route.',
				'candidate_path'      => '/private/.ran-booster/abcdef0123456789/ran-booster-store.json',
				'candidate_directory' => '/private/.ran-booster/abcdef0123456789',
				'token'               => str_repeat( 'c', 64 ),
				'can_adopt'           => 'can_adopt' === $route,
				'can_reset'           => 'can_reset' === $route,
				'reset_confirmation'  => 'RESET',
			);
			$html     = $this->render_view(
				null,
				array(
					'status'              => 'storage_healthy',
					'message'             => 'Healthy with a recovery route.',
					'candidate_path'      => '/private/canary/ran-booster-store.json',
					'path_source'         => 'automatic',
					'can_provision'       => false,
					'action_url'          => '/admin',
					'manual_preflight'    => null,
					'directory_commands'  => array(),
					'config_alternatives' => null,
					'recovery'            => $recovery,
				)
			);
			$xpath    = $this->storage_xpath( $html );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details[@open])' ), $route );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage"]//form[input[@value="' . $action . '"]])' ), $route . ' keeps its form, nonce and fields' );
			self::assertStringContainsString( 'name="_wpnonce"', $html );
		}
	}

	public function test_storage_card_keeps_setup_and_manual_routes_reachable_in_the_body(): void {
		$html  = $this->render_view(
			null,
			array(
				'status'              => 'setup_available',
				'message'             => 'Booster can create secure encrypted secrets storage.',
				'candidate_path'      => '/private/canary/ran-booster-store.json',
				'path_source'         => 'automatic',
				'can_provision'       => true,
				'action_url'          => 'https://example.test/wp-admin/admin.php?page=ran-booster-settings',
				'manual_preflight'    => 'Verify that existing components are not symbolic links.',
				'directory_commands'  => array( "mkdir -p -- '/private/canary'" ),
				'config_alternatives' => array(
					'define' => "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/canary' );",
					'wp_cli' => '',
				),
			)
		);
		$xpath = $this->storage_xpath( $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details[@open]/div[@data-ran-booster-ui-disclosure-content]/form[input[@value="create-secure-storage"]]/button[@type="submit"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@id="ran-booster-storage"]/details/div[@data-ran-booster-ui-disclosure-content]/div[@data-ran-booster-ui-disclosure="settings-storage"]/details[contains(@class,"storage-manual") and not(@open)]/summary[.="Custom setup instructions"])' ) );
	}

	public function test_manual_required_storage_opens_its_instructions(): void {
		$html = $this->render_view(
			null,
			array(
				'status'              => 'manual_required',
				'message'             => 'The WordPress configuration must be updated manually.',
				'candidate_path'      => '/private/canary/ran-booster-store.json',
				'path_source'         => null,
				'can_provision'       => false,
				'action_url'          => '/admin',
				'manual_preflight'    => 'Verify the private directory.',
				'directory_commands'  => array( "install -d '/private/canary'" ),
				'config_alternatives' => array(
					'define' => "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/canary' );",
					'wp_cli' => '',
				),
			)
		);

		self::assertStringContainsString( 'data-ran-booster-storage-status="manual_required"', $html );
		self::assertStringNotContainsString( 'ran-booster-onboarding__storage-details', $html );
		self::assertStringNotContainsString( '<dt>Storage directory</dt>', $html );
		self::assertStringNotContainsString( '<dt>Storage file</dt>', $html );
		self::assertStringContainsString( 'class="ran-booster-onboarding__storage-manual ran-booster-disclosure" open', $html );
		self::assertSame( 1.0, $this->storage_xpath( $html )->evaluate( 'count(//div[@id="ran-booster-storage"]/details/div[@data-ran-booster-ui-disclosure-content]/div[@class="ran-booster-onboarding__storage-manual" and @data-ran-booster-ui-disclosure="settings-storage" and @data-ran-booster-ui-disclosure-density="compact"]/details[@data-ran-booster-ui-disclosure-fallback and @open and contains(@class,"storage-manual") and div[@data-ran-booster-ui-disclosure-content]])' ) );
		self::assertStringContainsString( 'Manual setup instructions', $html );
	}

	public function test_manual_adoption_renders_copy_paste_define_snippet_for_verified_path(): void {
		$html = $this->render_view(
			null,
			array(
				'status'              => 'storage_needs_attention',
				'reason_code'         => 'storage_file_missing',
				'message'             => 'Storage file missing.',
				'candidate_path'      => '/private/current/ran-booster-store.json',
				'candidate_directory' => '/private/current',
				'path_source'         => 'automatic',
				'can_provision'       => false,
				'action_url'          => '/admin',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
				'recovery'            => array(
					'state'               => 'manual_required',
					'message'             => 'wp-config.php is not writable by PHP.',
					'candidate_path'      => '/private/verified/ran-booster-store.json',
					'candidate_directory' => '/private/verified',
					'token'               => null,
					'can_adopt'           => false,
					'can_reset'           => false,
					'reset_confirmation'  => null,
					'config_alternatives' => array(
						'define' => "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/verified' );",
						'wp_cli' => "wp --path='/srv/wp' config set RAN_BOOSTER_ENCRYPTED_SECRETS_DIR '/private/verified' --type=constant",
					),
				),
			)
		);

		self::assertStringContainsString( 'Existing Booster storage found', $html );
		self::assertStringContainsString( '<code>/private/verified</code>', $html );
		self::assertStringContainsString( 'define( &#039;RAN_BOOSTER_ENCRYPTED_SECRETS_DIR&#039;, &#039;/private/verified&#039; );', $html );
		self::assertStringContainsString( 'aria-label="Copy adoption wp-config.php line"', $html );
		self::assertStringContainsString( 'aria-label="Copy adoption WP-CLI command"', $html );
		self::assertStringNotContainsString( 'value="adopt-secure-storage"', $html );
	}

	public function test_location_unavailable_lists_escaped_discarded_candidates_and_reasons(): void {
		$html = $this->render_view(
			null,
			array(
				'status'               => 'manual_required',
				'reason_code'          => 'location_unavailable',
				'message'              => 'Booster could not determine a safe private storage location.',
				'candidate_path'       => null,
				'path_source'          => null,
				'discarded_candidates' => array(
					array(
						'directory' => '/var/www/<account>/.ran-booster/0123456789abcdef',
						'code'      => 'php_accessible_group_writable_ancestor',
						'reason'    => 'PHP can modify the blocking component.',
						'component' => '/var/www/<shared>',
					),
				),
				'can_provision'        => false,
				'action_url'           => '/admin',
				'manual_preflight'     => null,
				'directory_commands'   => array(),
				'config_alternatives'  => null,
			)
		);

		self::assertStringContainsString( 'Booster could not determine a safe private storage location.', $html );
		self::assertStringContainsString( 'location_unavailable', $html );
		self::assertStringContainsString( 'Set a storage location manually', $html );
		self::assertStringContainsString( 'you are responsible for keeping it private', $html );
		self::assertStringContainsString( 'including aliases, and verify it stays private', $html );
		self::assertSame( 1.0, $this->storage_xpath( $html )->evaluate( 'count(//div[@id="ran-booster-storage"]/details/div[@data-ran-booster-ui-disclosure-content]/div[@class="ran-booster-onboarding__storage-discarded" and @data-ran-booster-ui-disclosure="settings-storage" and @data-ran-booster-ui-disclosure-density="compact"]/details[@data-ran-booster-ui-disclosure-fallback and div[@data-ran-booster-ui-disclosure-content] and summary[normalize-space(.)="Why automatic setup is unavailable"] and not(@open)])' ) );
		self::assertStringNotContainsString( 'ran-booster-onboarding__storage-details', $html );
		self::assertStringContainsString( '/var/www/&lt;account&gt;/.ran-booster/0123456789abcdef', $html );
		self::assertStringContainsString( 'php_accessible_group_writable_ancestor', $html );
		self::assertStringContainsString( 'PHP can modify the blocking component.', $html );
		self::assertStringContainsString( '/var/www/&lt;shared&gt;', $html );
		self::assertStringNotContainsString( '/var/www/<account>', $html );
	}

	public function test_unsafe_configured_path_shows_rejected_directory_file_and_override_instructions(): void {
		$html = $this->render_view(
			null,
			array(
				'status'              => 'storage_needs_attention',
				'reason_code'         => 'configured_path_unsafe',
				'message'             => 'Choose a private location outside the public web root.',
				'candidate_path'      => '/var/www/site/public_html/ran-booster/ran-booster-store.json',
				'candidate_directory' => '/var/www/site/public_html/ran-booster',
				'path_source'         => 'manual',
				'can_provision'       => false,
				'action_url'          => '/admin',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
			)
		);

		self::assertStringContainsString( 'Use a different storage location', $html );
		self::assertStringContainsString( '<dt>Storage directory</dt>', $html );
		self::assertStringContainsString( '/var/www/site/public_html/ran-booster</code>', $html );
		self::assertStringContainsString( '<dt>Storage file</dt>', $html );
		self::assertStringContainsString( '/var/www/site/public_html/ran-booster/ran-booster-store.json</code>', $html );
		self::assertStringContainsString( 'Configured path', $html );
		self::assertStringContainsString( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', $html );
		self::assertStringContainsString( 'data-ran-booster-storage-reason="configured_path_unsafe"', $html );
	}

	public function test_storage_path_selection_shows_unknown_provenance_without_a_claim(): void {
		$html = $this->render_storage_status( 'path_configured', 'unknown' );

		self::assertStringContainsString( '<dt>Path selection</dt>', $html );
		self::assertStringContainsString( '<dd><code class="ran-booster-onboarding__storage-inline">Unknown</code></dd>', $html );
		self::assertStringNotContainsString( 'Booster default', $html );
		self::assertStringNotContainsString( 'Configured path', $html );
	}

	public function test_storage_file_constant_is_named_only_when_it_is_defined(): void {
		define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE', '/private/canary/legacy-store.json' );
		$html = $this->render_view(
			null,
			array(
				'status'              => 'manual_required',
				'reason_code'         => 'configured_path_invalid',
				'message'             => 'The encrypted secrets path constant is not a valid absolute path.',
				'candidate_path'      => null,
				'path_source'         => null,
				'can_provision'       => false,
				'action_url'          => '/admin',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
			)
		);

		self::assertStringContainsString( 'Remove any existing RAN_BOOSTER_ENCRYPTED_SECRETS_FILE definition, then define this directory constant', $html );
		self::assertStringNotContainsString( '<p>Define this directory constant', $html );
		self::assertStringNotContainsString( "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_FILE'", $html );
	}

	public function test_dashboard_reports_unknown_counts_and_escapes_bounded_activity(): void {
		$records              = array_fill(
			0,
			6,
			array(
				'operation' => '<operation>',
				'status'    => '<status>',
				'sort_at'   => '<time>',
			)
		);
		$records[0]['status'] = 'failed';
		$html                 = $this->render_view(
			null,
			null,
			array(
				'view'         => 'dashboard',
				'inventory'    => array(
					'plugins'  => 0,
					'themes'   => null,
					'complete' => false,
				),
				'activity'     => array(
					'available' => true,
					'records'   => $records,
				),
				'plugins_url'  => '/plugins',
				'themes_url'   => '/themes',
				'activity_url' => '/activity',
			)
		);
		$document             = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		$cards = $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-overview-grid ")]/*' );
		self::assertInstanceOf( \DOMNodeList::class, $cards );
		// Overview dashboard places Recent Activity, Managed packages, and the stacked Git providers + Secure credential storage group in three grid slots.
		self::assertCount( 3, $cards );
		foreach ( array( 'Recent Activity', 'Managed packages', 'Git providers' ) as $index => $label ) {
			$card = $cards->item( $index );
			self::assertInstanceOf( \DOMNode::class, $card );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes this native property.
			self::assertStringContainsString( $label, $card->textContent );
		}
		$stack_cards = $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-overview-stack ")]/section' );
		self::assertInstanceOf( \DOMNodeList::class, $stack_cards );
		self::assertCount( 2, $stack_cards );
		$stack_first  = $stack_cards->item( 0 );
		$stack_second = $stack_cards->item( 1 );
		self::assertInstanceOf( \DOMElement::class, $stack_first );
		self::assertInstanceOf( \DOMElement::class, $stack_second );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes this native property.
		self::assertStringContainsString( 'Git providers', $stack_first->textContent );
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode exposes this native property.
		self::assertStringContainsString( 'Secure storage', $stack_second->textContent );
		$attention = $xpath->query( '//*[@id="ran-booster-overview-attention"]/ancestor::*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-overview-grid ")]' );
		self::assertInstanceOf( \DOMNodeList::class, $attention );
		self::assertCount( 0, $attention );
		self::assertLessThan( strpos( $html, 'Recent Activity' ), strpos( $html, 'Needs attention' ) );
		self::assertLessThan( strpos( $html, 'id="ran-booster-onboarding-storage-heading"' ), strpos( $html, 'Recent Activity' ) );
		self::assertLessThan( strpos( $html, 'id="ran-booster-onboarding-storage-heading"' ), strpos( $html, 'Git providers' ) );
		self::assertLessThan( strpos( $html, 'Git providers' ), strpos( $html, 'Managed packages' ) );
		self::assertSame( '0', trim( (string) $xpath->evaluate( 'string(//div[@role="group" and @aria-label="Plugins"]/p/span)' ) ) );
		self::assertSame( 'Unknown', trim( (string) $xpath->evaluate( 'string(//div[@role="group" and @aria-label="Themes"]/p/span)' ) ) );
		self::assertStringContainsString( 'is-none-intent', $html );
		self::assertStringNotContainsString( 'id="ran-booster-overview-expiry"', $html );
		self::assertSame( 5, substr_count( $html, '&lt;operation&gt;' ) );
		self::assertStringNotContainsString( '<operation>', $html );
		self::assertStringNotContainsString( '&lt;status&gt;', $html );
		self::assertStringContainsString( 'data-ran-booster-badge-intent="high">Failed</span>', $html );
		self::assertStringContainsString( 'is-none-intent', $html );
		self::assertStringContainsString( '&lt;time&gt;', $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//li[@class="ran-booster-overview-activity__row" and @data-ran-booster-activity-tone="error"])' ) );
		self::assertSame( 4.0, $xpath->evaluate( 'count(//li[@class="ran-booster-overview-activity__row" and @data-ran-booster-activity-tone="neutral"])' ) );
		self::assertSame( '<time>', trim( (string) $xpath->evaluate( 'string(//li[@class="ran-booster-overview-activity__row"][1]/div[@class="ran-booster-overview-activity__header"]/*[@class="ran-booster-overview-activity__time"])' ) ) );
		self::assertSame( '<operation>', preg_replace( '/\s+/', ' ', trim( (string) $xpath->evaluate( 'string(//li[@class="ran-booster-overview-activity__row"][1]/div[@class="ran-booster-overview-activity__summary"])' ) ) ) );
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath   = new \DOMXPath( $document );
		$actions = $xpath->query( '//div[@role="group" and (@aria-label="Plugins" or @aria-label="Themes")]//a' );
		self::assertInstanceOf( \DOMNodeList::class, $actions );
		$action_labels = array();
		foreach ( $actions as $action ) {
			self::assertInstanceOf( \DOMElement::class, $action );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM owns textContent.
			$action_labels[] = trim( $action->textContent );
		}
		self::assertSame( array( 'Manage plugins', 'Install a plugin', 'Manage themes', 'Install a theme' ), $action_labels );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@role="group" and @aria-label="Plugins"][div/a[1]="Manage plugins" and div/a[2]="Install a plugin"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@role="group" and @aria-label="Themes"][div/a[1]="Manage themes" and div/a[2]="Install a theme"])' ) );
		self::assertStringNotContainsString( 'This changes the view for all site administrators.', $html );
		self::assertStringContainsString( 'value="onboarding"', $html );
		self::assertStringContainsString( 'ran-booster-overview-presentation', $html );
	}

	public function test_package_groups_preserve_inventory_and_destinations(): void {
		$cases = array(
			array(
				array(
					'plugins'  => 0,
					'themes'   => 0,
					'complete' => true,
				),
				array( '0', '0' ),
			),
			array(
				array(
					'plugins'  => 12,
					'themes'   => 3,
					'complete' => true,
				),
				array( '12', '3' ),
			),
			array(
				array(
					'plugins'  => null,
					'themes'   => null,
					'complete' => false,
				),
				array( 'Unknown', 'Unknown' ),
			),
			array(
				array(
					'plugins'  => 2,
					'themes'   => null,
					'complete' => false,
				),
				array( '2', 'Unknown' ),
			),
			array(
				array(
					'plugins'  => null,
					'themes'   => 3,
					'complete' => false,
				),
				array( 'Unknown', '3' ),
			),
		);
		foreach ( $cases as list( $inventory, $expected ) ) {
			$html     = $this->render_view(
				null,
				null,
				array(
					'view'         => 'dashboard',
					'inventory'    => $inventory,
					'plugins_url'  => '/plugins',
					'themes_url'   => '/themes',
					'activity_url' => '/activity',
				)
			);
			$document = new \DOMDocument();
			$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath = new \DOMXPath( $document );
			foreach ( array( 'Plugins', 'Themes' ) as $index => $label ) {
				$group = '//div[@role="group" and @aria-label="' . $label . '"]';
				self::assertSame( 1.0, $xpath->evaluate( 'count(' . $group . ')' ) );
				self::assertSame( $label, trim( (string) $xpath->evaluate( 'string(' . $group . '/p/strong)' ) ) );
				self::assertSame( $expected[ $index ], trim( (string) $xpath->evaluate( 'string(' . $group . '/p/span)' ) ) );
			}
			// "Updates disabled: N" is retired (#966); incomplete inventory preserves its unavailable message.
			self::assertStringNotContainsString( 'Updates disabled:', $html );
			if ( empty( $inventory['complete'] ) ) {
				self::assertStringContainsString( 'Package status breakdown is unavailable.', $html );
			} else {
				self::assertStringNotContainsString( 'Package status breakdown is unavailable.', $html );
			}
			self::assertSame( '/plugins', $xpath->evaluate( 'string(//div[@role="group" and @aria-label="Plugins"]/div/a[1]/@href)' ) );
			self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create', $xpath->evaluate( 'string(//div[@role="group" and @aria-label="Plugins"]/div/a[2]/@href)' ) );
			self::assertSame( '/themes', $xpath->evaluate( 'string(//div[@role="group" and @aria-label="Themes"]/div/a[1]/@href)' ) );
			self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-themes-create', $xpath->evaluate( 'string(//div[@role="group" and @aria-label="Themes"]/div/a[2]/@href)' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//p[contains(concat(" ", normalize-space(@class), " "), " ran-booster-overview-package-policy ")])' ), 'No paused block without paused counts.' );
		}

		$html     = $this->render_view(
			null,
			null,
			array(
				'view'         => 'dashboard',
				'inventory'    => $cases[1][0],
				'paused'       => array(
					array(
						'setting' => 'branch_sources',
						'title'   => 'Branch sources',
						'url'     => '/settings#branch',
						'parts'   => array(
							array(
								'label' => '3 plugins',
								'url'   => '/plugins?paused',
							),
							array(
								'label' => '1 theme',
								'url'   => '/themes?paused',
							),
						),
						'lapsed'  => false,
					),
				),
				'plugins_url'  => '/plugins',
				'themes_url'   => '/themes',
				'activity_url' => '/activity',
			)
		);
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		// Paused lines from #1111 sit under a rule and start with the Paused pill (#1599).
		self::assertSame( 1.0, $xpath->evaluate( 'count(//p[contains(concat(" ", normalize-space(@class), " "), " ran-booster-overview-package-policy ")])' ) );
		$paused = '//p[contains(concat(" ", normalize-space(@class), " "), " ran-booster-overview-package-policy ")]';
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $paused . '/br)' ) );
		self::assertSame(
			'Paused',
			$xpath->evaluate( 'string(' . $paused . '/*[1][self::span and @data-ran-booster-badge and @data-ran-booster-badge-intent="medium"])' ),
			'The Managed packages paused line starts with the warning-toned Paused StatusBadge pill.'
		);
		self::assertSame( 'Paused Branch sources off: 3 plugins, 1 theme paused', preg_replace( '/\s+/', ' ', trim( (string) $xpath->evaluate( 'string(' . $paused . ')' ) ) ) );
		foreach ( array( '/settings#branch', '/plugins?paused', '/themes?paused' ) as $index => $href ) {
			self::assertSame( $href, $xpath->evaluate( 'string(' . $paused . '/a[' . ( $index + 1 ) . ']/@href)' ) );
		}
	}

	public function test_both_headers_keep_one_protected_native_view_switch(): void {
		foreach ( array( 'onboarding', 'dashboard' ) as $view ) {
			$extra    = array(
				'view'         => $view,
				'overview_url' => '/overview?keep=route',
				'plugins_url'  => '/plugins',
				'themes_url'   => '/themes',
				'activity_url' => '/activity',
			);
			$html     = $this->render_view( null, null, $extra );
			$document = new \DOMDocument();
			$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
			$xpath     = new \DOMXPath( $document );
			$container = 'onboarding' === $view ? '//section[@class="ran-booster-onboarding__welcome"]' : '//header';
			self::assertSame( 1.0, $xpath->evaluate( 'count(//input[@name="ran_booster[action]" and @value="overview-presentation"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $container . '/form[@method="post" and @action="/overview?keep=route"][input[@name="_wpnonce" and @value="ran-booster-overview-presentation"]])' ) );
			$target = 'onboarding' === $view ? 'dashboard' : 'onboarding';
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $container . '/form/input[@name="ran_booster[presentation]" and @value="' . $target . '"])' ) );
			$label = 'onboarding' === $view ? 'Skip onboarding' : 'Return to onboarding';
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $container . '/form/span[@data-ran-booster-ui-button="overview-presentation"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $container . '/form/span/button[@type="submit" and @class="button" and @data-ran-booster-ui-button-fallback and text()="' . $label . '"])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $container . '/form/span/span[@data-ran-booster-ui-button-mount and not(node())])' ) );
			self::assertSame( 1.0, $xpath->evaluate( 'count(' . $container . '/form//button)' ) );
			if ( 'onboarding' === $view ) {
				self::assertSame( 0.0, $xpath->evaluate( 'count(//header)' ) );
				self::assertSame( 1.0, $xpath->evaluate( 'count(//section[@class="ran-booster-onboarding__welcome"]//h2[@id="ran-booster-onboarding-heading" and @class="ran-booster-onboarding__welcome-title" and text()="Install plugins and themes straight from Git"])' ) );
			} else {
				self::assertSame( 1.0, $xpath->evaluate( 'count(//header/div/h2[@id="ran-booster-onboarding-heading" and @class="ran-booster-page-heading__title" and text()="Overview"]/following-sibling::p[@class="ran-booster-page-heading__description" ])' ) );
				self::assertStringContainsString( 'Review recent activity, managed packages and your site’s configuration.', $html );
			}
			self::assertStringNotContainsString( 'ran-booster-onboarding__presentation-control', $html );
			$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
			try {
				self::assertStringNotContainsString( 'overview-presentation', $this->render_view( null, null, $extra ) );
			} finally {
				unset( $GLOBALS['ran_booster_test_capabilities']['manage_options'] );
			}
		}
	}

	public function test_presentation_controls_and_activity_availability(): void {
		$extra = array(
			'view'         => 'dashboard',
			'plugins_url'  => '/plugins',
			'themes_url'   => '/themes',
			'activity_url' => '/activity',
		);
		$html  = $this->render_view( null, null, $extra );
		self::assertStringContainsString( 'Activity is unavailable.', $html );
		$extra['activity'] = array(
			'available' => true,
			'records'   => array(),
		);
		self::assertStringContainsString( 'No recent activity.', $this->render_view( null, null, $extra ) );
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = false;
		try {
			self::assertStringNotContainsString( 'overview-presentation', $this->render_view( null, null, $extra ) );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities']['manage_options'] );
		}
		self::assertStringContainsString( 'value="dashboard"', $this->render_view() );
	}

	public function test_both_presentations_keep_only_settings_storage_handoff_and_migration_prompt(): void {
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_overview_render_migration_prompt'] = array(
			static function (): void {
				echo 'migration-marker'; },
		);
		try {
			foreach ( array( 'onboarding', 'dashboard' ) as $view ) {
				$html = $this->render_view(
					null,
					null,
					array(
						'view'            => $view,
						'plugins_url'     => '/plugins',
						'themes_url'      => '/themes',
						'activity_url'    => '/activity',
						'storage_summary' => array(
							'status'  => 'storage_healthy',
							'message' => 'Storage ready.',
							'url'     => '/settings#ran-booster-storage',
						),
						'secrets_storage' => array(
							'candidate_path'      => '/private/canary',
							'config_alternatives' => array( 'CANARY' ),
							'recovery_token'      => 'canary',
						),
					)
				);
				self::assertSame( 0, substr_count( $html, 'create-secure-storage' ) );
				self::assertSame( 0, substr_count( $html, 'adopt-secure-storage' ) );
				self::assertSame( 0, substr_count( $html, 'reset-empty-storage' ) );
				self::assertStringNotContainsString( 'value="ran-booster-create-secure-storage"', $html );
				self::assertStringNotContainsString( 'value="ran-booster-adopt-secure-storage"', $html );
				self::assertStringNotContainsString( 'value="ran-booster-reset-empty-storage"', $html );
				self::assertStringContainsString( 'value="ran-booster-overview-presentation"', $html );
				self::assertStringNotContainsString( '/private/canary', $html );
				self::assertStringNotContainsString( 'CANARY', $html );
				self::assertSame( 1, substr_count( $html, 'migration-marker' ) );
				self::assertStringContainsString( 'href="/settings#ran-booster-storage"', $html );
				if ( 'onboarding' === $view ) {
					self::assertSame( 1, substr_count( $html, 'id="ran-booster-onboarding-get-started-heading"' ) );
					$provider = strpos( $html, 'Git provider' );
					$install  = strpos( $html, 'Your first plugin or theme' );
					$storage  = strpos( $html, 'Secure storage' );
					$move     = strpos( $html, 'Moving to or from another site' );
					self::assertIsInt( $provider );
					self::assertIsInt( $install );
					self::assertIsInt( $storage );
					self::assertIsInt( $move );
					self::assertLessThan( $install, $provider );
					self::assertLessThan( $storage, $install );
					self::assertLessThan( $move, $storage );
				} else {
					self::assertSame( 1, substr_count( $html, 'id="ran-booster-onboarding-storage-heading"' ) );
				}
			}
		} finally {
			unset( $GLOBALS['ran_booster_admin_view_actions']['ran_booster_overview_render_migration_prompt'] );
		}
	}

	/** @return array<string,mixed> */
	private function storage_extra( string $status, string $view = 'onboarding' ): array {
		return array(
			'view'            => $view,
			'storage_summary' => array(
				'status'             => $status,
				'message'            => 'Pathless storage status.',
				'url'                => '/settings#ran-booster-storage',
				'file_mods_disabled' => false,
			),
		);
	}

	public function test_onboarding_storage_row_links_to_settings_without_inline_setup_form(): void {
		foreach ( array( 'setup_available', 'path_configured', 'storage_healthy', 'pending_verification', 'manual_required', 'storage_needs_attention', 'unsupported' ) as $status ) {
			$html  = $this->render_view( null, null, $this->storage_extra( $status ) );
			$xpath = $this->storage_xpath( $html );
			self::assertSame( 0, substr_count( $html, 'Set up default storage' ), $status );
			self::assertSame( 0, substr_count( $html, 'create-secure-storage' ), $status );
			self::assertSame( 0, substr_count( $html, 'ran-booster-create-secure-storage' ), $status );
			self::assertSame( 0, substr_count( $html, 'adopt-secure-storage' ), $status );
			self::assertSame( 0, substr_count( $html, 'reset-empty-storage' ), $status );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//li[@data-ran-booster-onboarding-step="storage"]//a[@href="/settings#ran-booster-storage" and text()="Review storage"])' ), $status );
			self::assertStringNotContainsString( '/private', $html );
		}
	}

	public function test_failed_or_pending_setup_never_renders_a_premature_success_state(): void {
		foreach ( array( 'pending_verification', 'manual_required', 'storage_needs_attention', 'unsupported' ) as $status ) {
			$html  = $this->render_view( null, null, $this->storage_extra( $status ) );
			$xpath = $this->storage_xpath( $html );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-ran-booster-storage-status="storage_healthy" or @data-ran-booster-storage-status="path_configured"])' ), $status );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@data-ran-booster-storage-status="' . $status . '"])' ), $status );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//span[@data-ran-booster-onboarding-segment="storage" and contains(@class,"is-complete")])' ), $status );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//li[@data-ran-booster-onboarding-step="storage"]//svg[contains(@class,"is-success")])' ), $status );
		}
	}

	public function test_dashboard_presentation_never_renders_the_setup_form_even_when_available(): void {
		$html = $this->render_view(
			null,
			null,
			array_merge(
				$this->storage_extra( 'setup_available', 'dashboard' ),
				array(
					'plugins_url'  => '/plugins',
					'themes_url'   => '/themes',
					'activity_url' => '/activity',
				)
			)
		);
		self::assertSame( 0, substr_count( $html, 'Set up default storage' ) );
		self::assertSame( 0, substr_count( $html, 'create-secure-storage' ) );
	}

	public function test_attention_is_dashboard_only_and_suppressed_during_onboarding(): void {
		$base = array(
			'inventory'       => array(
				'plugins'  => null,
				'themes'   => 0,
				'complete' => false,
			),
			'storage_summary' => array(
				'status'  => 'storage_needs_attention',
				'message' => '<storage failure>',
			),
			'plugins_url'     => '/plugins',
			'themes_url'      => '/themes',
			'activity_url'    => '/activity',
		);

		// Onboarding suppresses Needs attention (#770 rules 3 and 4); Secure storage row carries storage state calmly.
		$onboarding_html  = $this->render_view( null, null, array_merge( $base, array( 'view' => 'onboarding' ) ) );
		$onboarding_xpath = $this->storage_xpath( $onboarding_html );
		self::assertSame( 0.0, $onboarding_xpath->evaluate( 'count(//*[@data-ran-booster-ui-disclosure="overview-attention"])' ) );
		self::assertSame( 0.0, $onboarding_xpath->evaluate( 'count(//*[@id="ran-booster-overview-attention"])' ) );
		self::assertStringContainsString( '&lt;storage failure&gt;', $onboarding_html );
		self::assertStringContainsString( 'Review storage', $onboarding_html );

		// Dashboard preserves Needs attention in full.
		$dashboard_html = $this->render_view( null, null, array_merge( $base, array( 'view' => 'dashboard' ) ) );
		self::assertStringContainsString( 'inventory is <a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting">incomplete or unavailable</a>.', $dashboard_html );
		self::assertStringContainsString( '&lt;storage failure&gt;', $dashboard_html );
		self::assertStringContainsString( 'Review storage', $dashboard_html );
		$dashboard_xpath = $this->storage_xpath( $dashboard_html );
		self::assertSame( 1.0, $dashboard_xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure="overview-attention" and @data-ran-booster-ui-disclosure-density="prominent"]/details[@open and @data-ran-booster-ui-disclosure-fallback and not(@id)]/summary/span[@id="ran-booster-overview-attention" and @data-ran-booster-ui-disclosure-heading="h3"])' ) );
		self::assertSame( 1.0, $dashboard_xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure="overview-attention" and contains(concat(" ", normalize-space(@class), " "), " ran-booster-overview-attention--warning ") and not(@data-ran-booster-ui-disclosure-tone)])' ) );
	}

	public function test_attention_card_is_absent_when_no_attention_is_needed(): void {
		$xpath = $this->storage_xpath(
			$this->render_view(
				null,
				null,
				array(
					'view'            => 'dashboard',
					'plugins_url'     => '/plugins',
					'themes_url'      => '/themes',
					'activity_url'    => '/activity',
					'storage_summary' => array( 'status' => 'storage_healthy' ),
				)
			)
		);
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@data-ran-booster-ui-disclosure="overview-attention"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-overview-attention"])' ) );
	}

	public function test_attention_renders_update_rows_the_bounded_count_and_coverage_lines(): void {
		$row       = array(
			'label'         => '<Failed plugin>',
			'url'           => '/activity&activity_package=x',
			'badge'         => 'Update failed',
			'critical'      => true,
			'time'          => 'December 5, 2026 12:00 pm',
			'time_datetime' => '2026-12-05T12:00:00Z',
		);
		$attention = array(
			'updates_available' => true,
			'items'             => array_fill( 0, 8, $row ),
			'total'             => 8,
		);
		$extra     = array(
			'view'            => 'dashboard',
			'plugins_url'     => '/plugins',
			'themes_url'      => '/themes',
			'activity'        => array(
				'available' => true,
				'records'   => array(),
			),
			'storage_summary' => array( 'status' => 'storage_healthy' ),
			'activity_url'    => '/activity',
			'attention'       => $attention,
		);
		$html      = $this->render_view( null, null, $extra );
		$xpath     = $this->storage_xpath( $html );
		$card      = '//div[@data-ran-booster-ui-disclosure="overview-attention"]';
		// Critical items use the red danger tone and high count badge; non-dismissible, open by default.
		self::assertSame( 1.0, $xpath->evaluate( "count($card" . '[@data-ran-booster-ui-disclosure-tone="danger"])' ) );
		self::assertSame( '8 items', $xpath->evaluate( "string($card/details/summary/span[@data-ran-booster-ui-disclosure-meta]/span[@data-ran-booster-badge-intent=\"high\"])" ) );
		self::assertSame( 1.0, $xpath->evaluate( "count($card//ul[contains(@class,\"ran-booster-overview-attention__list--scrollable\")])" ), 'Lists with more than 5 items opt into the scrollable overflow class.' );
		self::assertSame( 8.0, $xpath->evaluate( "count($card//li[@class=\"ran-booster-overview-attention__row\" and @data-ran-booster-attention-severity=\"critical\"])" ) );
		// Tiles carry NoticeIcon, bold title, plain condition text, formatted <time>, and a secondary Review button describing both title and condition; no Badges on tiles.
		self::assertSame( 0.0, $xpath->evaluate( "count($card//li[@class=\"ran-booster-overview-attention__row\"]//*[@data-ran-booster-badge])" ) );
		self::assertSame( 8.0, $xpath->evaluate( "count($card//li[@class=\"ran-booster-overview-attention__row\"]//svg[contains(@class,\"ran-booster-status-icon\") and contains(@class,\"is-error\")])" ) );
		self::assertSame( 8.0, $xpath->evaluate( "count($card//li[@class=\"ran-booster-overview-attention__row\"]//span[@class=\"ran-booster-overview-attention__condition\" and text()=\"Update failed\"])" ) );
		self::assertSame( 8.0, $xpath->evaluate( "count($card//li[@class=\"ran-booster-overview-attention__row\"]//time[@class=\"ran-booster-overview-attention__time\" and @datetime=\"2026-12-05T12:00:00Z\" and text()=\"December 5, 2026 12:00 pm\"])" ) );
		self::assertSame( 8.0, $xpath->evaluate( "count($card//li[@class=\"ran-booster-overview-attention__row\"]/a[@href=\"/activity&activity_package=x\" and text()=\"Review\"])" ) );
		self::assertSame(
			'ran-booster-overview-attention-item-0-title ran-booster-overview-attention-item-0-condition',
			$xpath->evaluate( "string($card//li[@class=\"ran-booster-overview-attention__row\"][1]/a/@aria-describedby)" )
		);
		self::assertSame( 1.0, $xpath->evaluate( "count($card//strong[@id=\"ran-booster-overview-attention-item-0-title\"])" ) );
		self::assertSame( 1.0, $xpath->evaluate( "count($card//span[@id=\"ran-booster-overview-attention-item-0-condition\"])" ) );
		self::assertSame( 0.0, $xpath->evaluate( "count($card//*[contains(@class,\"notice-dismiss\") or @data-ran-booster-notice-preference])" ), 'Needs attention is never dismissible.' );
		self::assertSame( 8, substr_count( $html, 'class="ran-booster-overview-attention__title">&lt;Failed plugin&gt;</strong>' ) );
		self::assertStringNotContainsString( 'Showing 5 of 8', $html );
		self::assertStringNotContainsString( 'more are critical.', $html );
		self::assertStringContainsString( 'Release updates aren&#039;t shown here yet.', $html );
		self::assertStringNotContainsString( 'Activity is unavailable.', $html );

		// Five or fewer items render without the scrollable overflow class.
		$extra['attention'] = array(
			'updates_available' => true,
			'items'             => array_fill( 0, 5, $row ),
			'total'             => 5,
		);
		$five_xpath         = $this->storage_xpath( $this->render_view( null, null, $extra ) );
		self::assertSame( 0.0, $five_xpath->evaluate( "count($card//ul[contains(@class,\"ran-booster-overview-attention__list--scrollable\")])" ) );

		$extra['attention'] = array(
			'updates_available' => false,
			'items'             => array(),
			'total'             => 0,
		);
		$html               = $this->render_view( null, null, $extra );
		$xpath              = $this->storage_xpath( $html );
		self::assertSame( '1 item', $xpath->evaluate( "string($card/details/summary/span[@data-ran-booster-ui-disclosure-meta]/span[@data-ran-booster-badge-intent=\"medium\"])" ) );
		self::assertStringContainsString( 'Activity is unavailable.', $html );
		self::assertStringNotContainsString( 'Showing', $html );
		self::assertStringNotContainsString( 'critical.', $html );
	}

	public function test_missing_storage_status_is_unavailable_even_with_complete_inventory(): void {
		$extra = array(
			'view'            => 'dashboard',
			'inventory'       => array(
				'plugins'  => 0,
				'themes'   => 0,
				'complete' => true,
			),
			'storage_summary' => null,
			'plugins_url'     => '/plugins',
			'themes_url'      => '/themes',
			'activity_url'    => '/activity',
		);
		$html  = $this->render_view( null, null, $extra );
		self::assertStringContainsString( 'Secure credential storage status is unavailable.', $html );
		self::assertStringContainsString( 'id="ran-booster-onboarding-storage-heading"', $html );
		self::assertStringContainsString( 'Review storage', $html );
		$extra['storage_summary'] = array( 'message' => 'No status' );
		self::assertStringContainsString( 'Secure credential storage status is unavailable.', $this->render_view( null, null, $extra ) );
	}

	public function test_provider_admission_remediation_uses_the_shared_message(): void {
		$sentence = 'GitHub is unavailable because <alpha> could not load.';
		foreach ( array( 'onboarding', 'dashboard' ) as $view ) {
			$extra = array(
				'view'               => $view,
				'plugins_url'        => '/plugins',
				'themes_url'         => '/themes',
				'activity_url'       => '/activity',
				'provider_summaries' => array(
					array(
						'code'     => 'gh',
						'label'    => '<GitHub>',
						'url'      => '/github',
						'admitted' => false,
						'message'  => $sentence,
					),
					array(
						'code'     => 'bb',
						'label'    => 'Bitbucket',
						'url'      => '/bitbucket',
						'admitted' => true,
						'message'  => null,
					),
					array(
						'code'     => 'other',
						'label'    => 'Other',
						'url'      => '/other',
						'admitted' => null,
						'message'  => null,
					),
				),
			);
			$html  = $this->render_view( null, null, $extra );
			// A known reason is reported as itself, not as a refused admission.
			self::assertStringContainsString( '&lt;GitHub&gt;</a>: GitHub is unavailable because &lt;alpha&gt; could not load.', $html, $view );
			self::assertStringNotContainsString( 'Provider is not admitted.', $html, $view );
			self::assertStringNotContainsString( '<GitHub>', $html, $view );
			self::assertStringNotContainsString( '<alpha>', $html, $view );
			if ( 'dashboard' === $view ) {
				self::assertStringContainsString( 'Provider source unknown', $html );
				self::assertStringNotContainsString( 'data-ran-booster-badge-intent="stable">Admitted</span>', $html );
				self::assertStringNotContainsString( 'Repository access has not been checked here.', $html );
			}
			$extra['provider_summaries'][0]['message'] = null;
			self::assertStringContainsString( '&lt;GitHub&gt;</a>: Provider is not admitted.', $this->render_view( null, null, $extra ), $view );
			$extra['provider_summaries'][0]['admitted'] = true;
			$extra['provider_summaries'][0]['message']  = $sentence;
			$html                                       = $this->render_view( null, null, $extra );
			self::assertStringNotContainsString( '&lt;GitHub&gt;</a>:', $html, $view );
			if ( 'dashboard' === $view ) {
				self::assertStringContainsString( 'Provider source unknown', $html );
			}
		}
	}

	public function test_dashboard_shows_selected_provider_origin_without_operational_claims(): void {
		$extra = array(
			'view'               => 'dashboard',
			'plugins_url'        => '/plugins',
			'themes_url'         => '/themes',
			'activity_url'       => '/activity',
			'provider_summaries' => array(
				array(
					'code'        => 'gh',
					'label'       => 'GitHub',
					'url'         => '/github',
					'admitted'    => true,
					'message'     => null,
					'source_kind' => 'bundled',
					'source_name' => null,
				),
				array(
					'code'        => 'bb',
					'label'       => 'Bitbucket',
					'url'         => '/bitbucket',
					'admitted'    => true,
					'message'     => null,
					'source_kind' => 'extension',
					'source_name' => 'Bitbucket Cloud',
				),
			),
		);
		$html  = $this->render_view( null, null, $extra );
		self::assertStringContainsString( 'Included with Booster', $html );
		self::assertSame( 1, substr_count( $html, '<strong>Bitbucket Cloud</strong>' ) );
		self::assertStringContainsString( 'Provider extension', $html );
		self::assertStringNotContainsString( 'Custom provider', $html );
		$extra['provider_summaries'][1]['source_name'] = '<Custom integration>';
		$html = $this->render_view( null, null, $extra );
		self::assertStringContainsString( 'Provider extension: &lt;Custom integration&gt;', $html );
		self::assertStringNotContainsString( '<Custom integration>', $html );
		self::assertStringNotContainsString( 'Rockets Are Nostalgic', $html );
		$extra['provider_summaries'][1]['source_name'] = 'Bitbucket Cloud';

		$extra['provider_summaries'][0]['source_kind']                                    = 'replacement';
		$extra['provider_summaries'][0]['source_name']                                    = '<Selected Plugin>';
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Custom provider'] = 'Custom <provider> & "partner"';
		$html = $this->render_view( null, null, $extra );
		self::assertStringContainsString( 'Provider extension: &lt;Selected Plugin&gt;', $html );
		self::assertStringContainsString( 'Custom &lt;provider&gt; &amp; &quot;partner&quot;</span>', $html );
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		$hosts = $xpath->query( '//section[@aria-labelledby="ran-booster-overview-providers"]//span[@data-ran-booster-badge]' );
		self::assertInstanceOf( \DOMNodeList::class, $hosts );
		self::assertCount( 1, $hosts );
		$host = $hosts->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $host );
		self::assertSame( 'none', $host->getAttribute( 'data-ran-booster-badge-intent' ) );
		self::assertSame( 'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent', $host->getAttribute( 'class' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(./*)', $host ) );
		self::assertSame( 'Custom <provider> & "partner"', $xpath->evaluate( 'string(.)', $host ) );
		self::assertStringNotContainsString( '<Selected Plugin>', $html );
		$extra['provider_summaries'][0]['source_kind'] = null;
		$extra['provider_summaries'][0]['source_name'] = null;
		$html = $this->render_view( null, null, $extra );
		self::assertStringContainsString( 'Provider source unknown', $html );
		self::assertStringNotContainsString( 'Custom &lt;provider&gt;', $html );
	}

	public function test_repositories_without_one_stable_id_need_attention_by_the_repositories_rule(): void {
		$attention = $this->identity_attention(
			array(
				// Two IDs under one name, spelled with case and slashes; one is an Automatic Branch package.
				$this->identity_package( 'gh', '/Owner/Split/', '01', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::AUTOMATIC ),
				$this->identity_package( 'gh', 'owner/split', '1', \RAN\PackageSource::RELEASE_ASSET, \RAN\Deployment\DeploymentPolicy::MANUAL ),
				// One ID under two names, used only by Manual and Releases packages.
				$this->identity_package( 'gh', 'owner/old-name', '7', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::MANUAL ),
				$this->identity_package( 'gh', 'owner/new-name', '7', \RAN\PackageSource::RELEASE_ASSET, \RAN\Deployment\DeploymentPolicy::AUTOMATIC ),
				// Agreeing spellings, a padded ID that matches exactly, and another provider stay quiet.
				$this->identity_package( 'gh', 'owner/fine', 'id ', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::AUTOMATIC ),
				$this->identity_package( 'gh', 'OWNER/fine/', 'id ', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::AUTOMATIC ),
				$this->identity_package( 'bb', 'owner/split', '2', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::AUTOMATIC ),
			)
		);

		self::assertSame( 3, $attention['total'] );
		self::assertSame(
			array(
				array(
					'label'         => 'GitHub: /Owner/Split/',
					'url'           => '/gh?panel=repositories#' . \RAN\Admin\Component\RepositoryTableRenderer::anchor( '01' ),
					'badge'         => 'Repository ID conflict',
					'critical'      => true,
					'type'          => 'repository',
					'time'          => null,
					'time_datetime' => null,
				),
				array(
					'label'         => 'GitHub: owner/old-name',
					'url'           => '/gh?panel=repositories#' . \RAN\Admin\Component\RepositoryTableRenderer::anchor( '7' ),
					'badge'         => 'Repository ID conflict',
					'critical'      => false,
					'type'          => 'repository',
					'time'          => null,
					'time_datetime' => null,
				),
				array(
					'label'         => 'GitHub: owner/new-name',
					'url'           => '/gh?panel=repositories#' . \RAN\Admin\Component\RepositoryTableRenderer::anchor( '7' ),
					'badge'         => 'Repository ID conflict',
					'critical'      => false,
					'type'          => 'repository',
					'time'          => null,
					'time_datetime' => null,
				),
			),
			$attention['items']
		);
		self::assertSame( 1, count( array_filter( array_column( $attention['items'], 'critical' ) ) ) );
	}

	public function test_healthy_repositories_add_no_attention_and_a_missing_id_warns(): void {
		self::assertSame( 0, $this->identity_attention( array( $this->identity_package( 'gh', 'owner/repo', '1', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::AUTOMATIC ) ) )['total'] );

		$missing = $this->identity_attention( array( $this->identity_package( 'gh', 'owner/legacy', ' ', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::MANUAL ) ) );
		self::assertSame( array( 'GitHub: owner/legacy', '/gh?panel=repositories', 'No repository ID', false ), array_values( array_intersect_key( $missing['items'][0], array_flip( array( 'label', 'url', 'badge', 'critical' ) ) ) ) );
	}

	public function test_all_repository_rows_render_directly_with_their_providers_panel_urls(): void {
		$packages = array();
		foreach ( range( 1, 7 ) as $number ) {
			$packages[] = $this->identity_package( 'gh', 'owner/legacy-' . $number, ' ', \RAN\PackageSource::RELEASE_ASSET, \RAN\Deployment\DeploymentPolicy::MANUAL );
		}
		$attention = $this->identity_attention( $packages );

		self::assertSame( 7, $attention['total'] );
		self::assertCount( 7, $attention['items'] );
		self::assertSame( array_fill( 0, 7, '/gh?panel=repositories' ), array_column( $attention['items'], 'url' ) );
	}

	public function test_critical_repository_rows_sort_before_warnings_across_providers(): void {
		$packages = array();
		foreach ( range( 1, 5 ) as $number ) {
			$packages[] = $this->identity_package( 'gh', 'owner/automatic-' . $number, ' ', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::AUTOMATIC );
		}
		// Critical rows sort first, followed by warning rows; every row keeps its own provider's Repositories panel URL.
		$packages[] = $this->identity_package( 'gh', 'owner/manual', ' ', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::MANUAL );
		$packages[] = $this->identity_package( 'bb', 'team/split', '1', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::AUTOMATIC );
		$packages[] = $this->identity_package( 'bb', 'team/split', '2', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::MANUAL );
		$packages[] = $this->identity_package( 'bb', 'team/legacy', ' ', \RAN\PackageSource::BRANCH, \RAN\Deployment\DeploymentPolicy::AUTOMATIC );
		$attention  = $this->identity_attention( $packages );

		self::assertSame( 8, $attention['total'] );
		self::assertCount( 8, $attention['items'] );
		self::assertSame( array( true, true, true, true, true, true, true, false ), array_column( $attention['items'], 'critical' ) );
		self::assertStringStartsWith( '/bb?panel=repositories#ran-booster-repository-', $attention['items'][5]['url'] );
		self::assertSame( '/bb?panel=repositories', $attention['items'][6]['url'] );
		self::assertSame( '/gh?panel=repositories', $attention['items'][7]['url'] );
	}

	/**
	 * @param list<\RAN\Package> $packages
	 * @return array<string, mixed>
	 */
	private function identity_attention( array $packages ): array {
		$tabs = array(
			array(
				'key'      => 'gh',
				'label'    => 'GitHub',
				'url'      => '/gh',
				'active'   => false,
				'provider' => true,
			),
			array(
				'key'      => 'bb',
				'label'    => 'Bitbucket',
				'url'      => '/bb',
				'active'   => false,
				'provider' => true,
			),
		);
		foreach ( array( 'portability', 'documentation', 'troubleshooting' ) as $key ) {
			$tabs[] = array(
				'key'      => $key,
				'label'    => $key,
				'url'      => '/' . $key,
				'active'   => false,
				'provider' => false,
			);
		}
		$plugins = $this->createStub( \RAN\Storage\PluginRepository::class );
		$plugins->method( 'all_booster_plugins' )->willReturn( $packages );
		$themes = $this->createStub( \RAN\Storage\ThemeRepository::class );
		$themes->method( 'all_booster_themes' )->willReturn( array() );
		return ( new \RAN\Admin\OnboardingPresenter() )->build_overview( $tabs, '', '', $plugins, $themes, null )['attention'];
	}

	private function identity_package( string $provider, string $repository, string $id, \RAN\PackageSource $source, \RAN\Deployment\DeploymentPolicy $policy ): \RAN\Package {
		$package = $this->createStub( \RAN\Package::class );
		$package->method( 'get_provider_code' )->willReturn( $provider );
		$package->method( 'get_provider_repository_id' )->willReturn( $id );
		$package->method( 'get_repository' )->willReturn( new \RAN\ManagedRepository( $provider, $repository, $id, 'main', false, null ) );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_deployment_policy' )->willReturn( $policy );

		return $package;
	}

	public function test_expiry_reminders_are_shared_with_attention_and_dashboard(): void {
		$item = array(
			'provider'             => 'gh',
			'provider_label'       => '<GitHub>',
			'label'                => '<credential>',
			'badge_label'          => '<Expires soon>',
			'stage'                => 'warning',
			'effective_expires_at' => '<2026-11-02>',
			'source'               => '<provider>',
			'observed_at'          => '<2026-10-31>',
			'url'                  => '/credentials',
		);
		$html = $this->render_view(
			null,
			null,
			array(
				'view'              => 'dashboard',
				'plugins_url'       => '/plugins',
				'themes_url'        => '/themes',
				'activity_url'      => '/activity',
				'credential_expiry' => array(
					'status' => 'captured',
					'total'  => 6,
					'items'  => array_fill( 0, 6, $item ),
				),
			)
		);
		self::assertStringContainsString( 'href="/credentials"', $html );
		self::assertStringContainsString( '&lt;GitHub&gt;: 6 credentials', $html );
		self::assertStringContainsString( 'Credential expiring', $html );
		self::assertStringContainsString( '&lt;2026-11-02&gt;', $html );
		self::assertStringNotContainsString( '<GitHub>', $html );
		self::assertStringNotContainsString( '<credential>', $html );
		self::assertStringNotContainsString( 'Current credential expiry is unknown', $html );
		self::assertStringNotContainsString( '&lt;provider&gt;', $html );
		self::assertStringNotContainsString( '&lt;2026-10-31&gt;', $html );
	}

	public function test_expiry_snapshot_states_are_distinct(): void {
		$extra = array(
			'view'         => 'dashboard',
			'plugins_url'  => '/plugins',
			'themes_url'   => '/themes',
			'activity_url' => '/activity',
		);
		self::assertStringNotContainsString( 'Current credential expiry is unknown', $this->render_view( null, null, $extra ) );
		$extra['credential_expiry'] = array(
			'status' => 'unavailable',
			'total'  => null,
			'items'  => array(),
		);
		$html                       = $this->render_view( null, null, $extra );
		self::assertStringContainsString( 'Credential expiry reminders are unavailable', $html );
		self::assertStringNotContainsString( 'Current credential expiry is unknown', $html );
		$extra['credential_expiry'] = array(
			'status' => 'captured',
			'total'  => 0,
			'items'  => array(),
		);
		$html                       = $this->render_view( null, null, $extra );
		self::assertStringNotContainsString( 'id="ran-booster-overview-expiry"', $html );
		self::assertStringNotContainsString( 'Current credential expiry is unknown', $html );
		$extra['credential_expiry'] = array(
			'status' => 'captured',
			'total'  => 1,
			'items'  => array(
				array(
					'provider'             => 'gh',
					'provider_label'       => 'GitHub',
					'label'                => 'Manual credential',
					'badge_label'          => 'Expires soon',
					'stage'                => 'warning',
					'effective_expires_at' => '2026-11-02',
					'source'               => 'manual',
					'observed_at'          => null,
					'url'                  => '/credentials',
				),
			),
		);
		$html                       = $this->render_view( null, null, $extra );
		self::assertStringNotContainsString( 'Source: manual', $html );
		self::assertStringNotContainsString( 'Observed:', $html );
	}

	public function test_storage_badge_projects_each_status_on_both_surfaces(): void {
		$cases = array(
			'path_configured'         => array( 'Path configured', 'none', 'neutral' ),
			'storage_healthy'         => array( 'Healthy', 'stable', 'ok' ),
			'storage_needs_attention' => array( 'Storage needs attention', 'medium', 'warning' ),
			'setup_available'         => array( 'Setup available', 'none', 'neutral' ),
			'manual_required'         => array( 'Needs attention', 'medium', 'warning' ),
			'unsupported'             => array( 'Unavailable', 'high', 'error' ),
			'pending_verification'    => array( 'Verification pending', 'informational', 'pending' ),
			'unrecognized'            => array( 'Status unknown', 'none', 'neutral' ),
			''                        => array( 'Status unknown', 'none', 'neutral' ),
		);
		foreach ( $cases as $status => $expected ) {
			foreach ( array( 'overview', 'settings' ) as $surface ) {
				$html  = 'overview' === $surface
					? $this->render_view(
						null,
						null,
						array(
							'view'            => 'dashboard',
							'plugins_url'     => '/plugins',
							'themes_url'      => '/themes',
							'activity_url'    => '/activity',
							'storage_summary' => array( 'status' => $status ),
						)
					)
					: $this->render_storage_status( $status, 'automatic' );
				$xpath = $this->storage_xpath( $html );
				$hosts = $xpath->query( '//span[@data-ran-booster-storage-status]' );
				self::assertInstanceOf( \DOMNodeList::class, $hosts );
				self::assertCount( 1, $hosts );
				$host = $hosts->item( 0 );
				self::assertInstanceOf( \DOMElement::class, $host );
				self::assertSame( 4, $host->attributes->length );
				self::assertTrue( $host->hasAttribute( 'data-ran-booster-badge' ) );
				self::assertSame( $status, $host->getAttribute( 'data-ran-booster-storage-status' ) );
				self::assertSame( $expected[0], $xpath->evaluate( 'string(.)', $host ) );
				self::assertSame( $expected[1], $host->getAttribute( 'data-ran-booster-badge-intent' ) );
				self::assertSame( 'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-' . $expected[1] . '-intent', $host->getAttribute( 'class' ) );
				self::assertSame( 0.0, $xpath->evaluate( 'count(./*)', $host ) );
				self::assertSame( 0.0, $xpath->evaluate( 'count(.//*[@role or @aria-live] | self::*[@role or @aria-live])', $host ) );
				self::assertStringNotContainsString( 'canary', $xpath->evaluate( 'string(.)', $host ) );
			}
		}
		foreach ( array(
			$this->render_view(
				null,
				null,
				array(
					'view'            => 'dashboard',
					'plugins_url'     => '/plugins',
					'themes_url'      => '/themes',
					'activity_url'    => '/activity',
					'storage_summary' => array(),
				)
			),
			$this->render_view(
				null,
				array(
					'message'             => 'Missing status',
					'can_provision'       => false,
					'config_alternatives' => null,
				)
			),
		) as $html ) {
			$xpath = $this->storage_xpath( $html );
			self::assertSame( 'Status unknown', $xpath->evaluate( 'string(//span[@data-ran-booster-storage-status])' ) );
			self::assertSame( 'none', $xpath->evaluate( 'string(//span[@data-ran-booster-storage-status]/@data-ran-booster-badge-intent)' ) );
		}
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Status unknown'] = 'Unknown <storage> & "quoted"';
		foreach ( array(
			$this->render_view(
				null,
				null,
				array(
					'view'         => 'dashboard',
					'plugins_url'  => '/plugins',
					'themes_url'   => '/themes',
					'activity_url' => '/activity',
				)
			),
			$this->render_storage_status( '', 'automatic' ),
		) as $html ) {
			$xpath = $this->storage_xpath( $html );
			self::assertSame( 'Unknown <storage> & "quoted"', $xpath->evaluate( 'string(//span[@data-ran-booster-storage-status])' ) );
		}
	}

	public function test_expiry_rows_render_tiles_with_date_tone_and_review_button(): void {
		foreach ( array(
			'expired' => array( 'critical', 'error', 'Expired 2026-11-02', 'Credential expired', true ),
			'urgent'  => array( 'critical', 'error', 'Expires tomorrow', 'Credential expiring · Expires tomorrow', true ),
			'warning' => array( 'warning', 'warning', 'Expires in 22 days', 'Credential expiring · Expires in 22 days', false ),
		) as $stage => list( $severity, $icon_status, $badge_label, $condition, $danger_border ) ) {
			$item  = array(
				'provider'             => 'gh',
				'provider_label'       => 'GitHub',
				'label'                => 'Credential <token>',
				'badge_label'          => $badge_label,
				'stage'                => $stage,
				'effective_expires_at' => '2026-11-02T00:00:00Z',
				'source'               => 'private-source',
				'observed_at'          => null,
				'url'                  => '/credentials',
			);
			$html  = $this->render_view(
				null,
				null,
				array(
					'view'              => 'dashboard',
					'plugins_url'       => '/plugins',
					'themes_url'        => '/themes',
					'activity_url'      => '/activity',
					'storage_summary'   => array( 'status' => 'storage_healthy' ),
					'credential_expiry' => array(
						'status' => 'captured',
						'total'  => 1,
						'items'  => array( $item ),
					),
				)
			);
			$xpath = $this->storage_xpath( $html );
			$card  = '//div[@data-ran-booster-ui-disclosure="overview-attention"]';
			self::assertSame(
				$danger_border ? 1.0 : 0.0,
				$xpath->evaluate( "count($card" . '[@data-ran-booster-ui-disclosure-tone="danger"])' ),
				$stage . ' danger border'
			);
			self::assertSame(
				$danger_border ? 0.0 : 1.0,
				$xpath->evaluate( "count($card" . '[contains(concat(" ", normalize-space(@class), " "), " ran-booster-overview-attention--warning ")])' ),
				$stage . ' amber warning border'
			);
			$rows = $xpath->query( "$card//li[@class=\"ran-booster-overview-attention__row\" and @data-ran-booster-attention-severity=\"$severity\"]" );
			self::assertInstanceOf( \DOMNodeList::class, $rows );
			self::assertCount( 1, $rows );
			self::assertSame( 0.0, $xpath->evaluate( "count($card//li[@class=\"ran-booster-overview-attention__row\"]//*[@data-ran-booster-badge])" ), 'Tiles never render status badges.' );
			self::assertSame( 1.0, $xpath->evaluate( "count($card//li//svg[contains(@class,\"ran-booster-status-icon\") and contains(@class,\"is-$icon_status\")])" ) );
			self::assertSame( 'GitHub: Credential <token>', $xpath->evaluate( "string($card//li//strong[@class=\"ran-booster-overview-attention__title\"])" ) );
			self::assertSame( $condition, $xpath->evaluate( "string($card//li//span[@class=\"ran-booster-overview-attention__condition\"])" ) );
			self::assertSame( 'November 2, 2026', $xpath->evaluate( "string($card//li//time[@class=\"ran-booster-overview-attention__time\" and @datetime=\"2026-11-02\"])" ) );
			self::assertSame( 'Review', $xpath->evaluate( "string($card//li/a[@href=\"/credentials\"])" ) );
			self::assertSame(
				'ran-booster-overview-attention-item-0-title ran-booster-overview-attention-item-0-condition',
				$xpath->evaluate( "string($card//li/a[@href=\"/credentials\"]/@aria-describedby)" )
			);
			self::assertStringNotContainsString( 'private-source', $html );
		}
	}

	public function test_overview_redesign_attention_time_rules_proportion_bars_and_underlined_headers(): void {
		$html  = $this->render_view(
			null,
			null,
			array(
				'view'            => 'dashboard',
				'storage_summary' => array(
					'status'  => 'storage_healthy',
					'message' => 'Storage ready.',
				),
				'inventory'       => array(
					'plugins'    => 3,
					'themes'     => 1,
					'complete'   => true,
					'indicators' => array(
						array(
							'key'      => 'source',
							'label'    => 'Update source',
							'segments' => array(
								array(
									'key'   => 'releases',
									'label' => 'Releases',
									'tone'  => 'source-releases',
									'count' => 1,
								),
								array(
									'key'   => 'branch',
									'label' => 'Branch',
									'tone'  => 'source-branch',
									'count' => 2,
								),
								array(
									'key'   => 'working_copy',
									'label' => 'Working copy',
									'tone'  => 'warning',
									'count' => 1,
								),
							),
						),
						array(
							'key'      => 'updates',
							'label'    => 'Updates',
							'segments' => array(
								array(
									'key'   => 'automatic',
									'label' => 'Automatic',
									'tone'  => 'ok',
									'count' => 1,
								),
								array(
									'key'   => 'automatic_unavailable',
									'label' => 'Automatic, unavailable',
									'tone'  => 'neutral',
									'count' => 1,
								),
								array(
									'key'   => 'manual',
									'label' => 'Manual',
									'tone'  => 'pending',
									'count' => 1,
								),
								array(
									'key'   => 'disabled',
									'label' => 'Disabled',
									'tone'  => 'muted',
									'count' => 1,
								),
							),
						),
						array(
							'key'      => 'wordpress',
							'label'    => 'WordPress',
							'segments' => array(
								array(
									'key'   => 'active',
									'label' => 'Active',
									'tone'  => 'ok',
									'count' => 2,
								),
							),
						),
					),
				),
				'attention'       => array(
					'updates_available' => true,
					'items'             => array(
						array(
							'label'    => 'Branch sources were allowed for another site address',
							'url'      => '/settings#branch',
							'badge'    => 'Paused',
							'critical' => false,
							'type'     => 'paused',
							'time'     => null,
						),
						array(
							'label'    => 'GitHub: 2 repositories',
							'url'      => '/gh?panel=repositories',
							'badge'    => 'No webhook secret',
							'critical' => false,
							'type'     => 'repository',
							'time'     => null,
						),
						array(
							'label'    => 'GitHub: owner/legacy',
							'url'      => '/gh?panel=repositories',
							'badge'    => 'No repository ID',
							'critical' => false,
							'type'     => 'repository',
							'time'     => null,
						),
					),
					'total'             => 3,
				),
				'plugins_url'     => '/plugins',
				'themes_url'      => '/themes',
				'activity_url'    => '/activity',
			)
		);
		$xpath = $this->storage_xpath( $html );

		// Warning-only Needs attention gets amber border (not danger), 3 items badge, and ZERO time spans on paused/webhook/identity rows.
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@data-ran-booster-ui-disclosure="overview-attention" and contains(@class,"ran-booster-overview-attention--warning") and not(@data-ran-booster-ui-disclosure-tone)])' ) );
		self::assertSame( '3 items', $xpath->evaluate( 'string(//div[@data-ran-booster-ui-disclosure="overview-attention"]//span[@data-ran-booster-ui-disclosure-meta]/span[@data-ran-booster-badge-intent="medium"])' ) );
		self::assertSame( 3.0, $xpath->evaluate( 'count(//li[@class="ran-booster-overview-attention__row"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//span[@class="ran-booster-overview-attention__time"] | //time[@class="ran-booster-overview-attention__time"])' ), 'Paused, webhook and identity rows show no time.' );
		// The lapsed Branch sources row renders its title alone — no badge, no condition line, no time (#1599); other rows keep plain condition text.
		$lapsed_row = '//li[@class="ran-booster-overview-attention__row"][1]';
		self::assertSame( 'Branch sources were allowed for another site address', $xpath->evaluate( 'string(' . $lapsed_row . '//strong[@id="ran-booster-overview-attention-item-0-title"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $lapsed_row . '//*[@data-ran-booster-badge])' ), 'Paused attention rows never render a status badge.' );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $lapsed_row . '//span[@class="ran-booster-overview-attention__condition"])' ), 'Paused attention rows render no condition line.' );
		self::assertSame(
			'ran-booster-overview-attention-item-0-title',
			$xpath->evaluate( 'string(' . $lapsed_row . '/a[@href="/settings#branch"]/@aria-describedby)' ),
			'Review describes only the title when a row has no condition line.'
		);
		self::assertSame( 0.0, $xpath->evaluate( 'count(//li[@class="ran-booster-overview-attention__row"]//*[@data-ran-booster-badge])' ), 'Attention rows never render status badges.' );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//li[@class="ran-booster-overview-attention__row"][position() > 1]//span[@class="ran-booster-overview-attention__condition"])' ) );

		// Managed packages proportion bars are aria-hidden, omit zero-count states (Inactive omitted from WordPress), and use neutral for Automatic, unavailable.
		self::assertSame( 3.0, $xpath->evaluate( 'count(//div[@class="ran-booster-overview-proportion-bar" and @aria-hidden="true"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@data-ran-booster-overview-indicator="source"]//span[contains(@class,"ran-booster-overview-proportion-bar__segment") and contains(@class,"is-warning")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@data-ran-booster-overview-indicator="updates"]//span[contains(@class,"ran-booster-overview-proportion-bar__segment") and contains(@class,"is-neutral")])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//div[@data-ran-booster-overview-indicator="updates"]//span[contains(@class,"ran-booster-overview-proportion-bar__segment") and contains(@class,"is-warning")])' ), 'Automatic, unavailable is neutral, not amber.' );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[@data-ran-booster-overview-indicator="wordpress"]//li[@class="ran-booster-overview-indicator__legend-item"])' ), 'Zero-count Inactive state is omitted.' );
		self::assertStringNotContainsString( 'Inactive', $xpath->evaluate( 'string(//div[@data-ran-booster-overview-indicator="wordpress"])' ) );

		// Every Overview dashboard card gets an underlined header; Secure credential storage header shares its row with its Badge.
		self::assertSame( 4.0, $xpath->evaluate( 'count(//div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-settings-section__header ")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[contains(@class,"ran-booster-settings-section__header") and contains(@class,"ran-booster-onboarding__storage-heading")]/span[@data-ran-booster-storage-status="storage_healthy"])' ) );
	}

	public function test_recent_activity_renders_formatted_time_linked_package_operation_and_status_stripes(): void {
		$html  = $this->render_view(
			null,
			null,
			array(
				'view'            => 'dashboard',
				'storage_summary' => array( 'status' => 'storage_healthy' ),
				'activity'        => array(
					'available' => true,
					'records'   => array(
						array(
							'operation'       => 'update',
							'operation_label' => 'Update',
							'package_name'    => 'Booster Demo',
							'package_url'     => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=booster-demo/booster-demo.php',
							'status'          => 'succeeded',
							'sort_at'         => '2026-12-07 00:15:36',
							'time'            => 'Dec 7, 2026 12:15 am',
							'time_datetime'   => '2026-12-07T00:15:36Z',
						),
						array(
							'operation'       => 'credential.validate',
							'operation_label' => 'Validate credential',
							'package_name'    => null,
							'package_url'     => null,
							'status'          => 'failed',
							'sort_at'         => '2026-12-06 18:00:00',
							'time'            => 'Dec 6, 2026 6:00 pm',
							'time_datetime'   => '2026-12-06T18:00:00Z',
						),
						array(
							'operation'       => 'release.check',
							'operation_label' => 'Check releases',
							'package_name'    => 'Removed Theme',
							'package_url'     => null,
							'status'          => 'incomplete',
							'sort_at'         => '2026-12-06 12:00:00',
							'time'            => 'Dec 6, 2026 12:00 pm',
							'time_datetime'   => '2026-12-06T12:00:00Z',
						),
						array(
							'operation'       => 'deploy',
							'operation_label' => 'Deploy',
							'package_name'    => 'Queued Plugin',
							'package_url'     => null,
							'status'          => 'queued',
							'sort_at'         => '2026-12-06 11:00:00',
							'time'            => 'Dec 6, 2026 11:00 am',
							'time_datetime'   => '2026-12-06T11:00:00Z',
						),
					),
				),
				'plugins_url'     => '/plugins',
				'themes_url'      => '/themes',
				'activity_url'    => '/activity',
			)
		);
		$xpath = $this->storage_xpath( $html );

		// Row 1: time + Succeeded badge on line 1, linked package + operation on line 2, ok stripe.
		self::assertSame( 'ok', $xpath->evaluate( 'string(//li[@class="ran-booster-overview-activity__row"][1]/@data-ran-booster-activity-tone)' ) );
		self::assertSame( 'Dec 7, 2026 12:15 am', $xpath->evaluate( 'string(//li[@class="ran-booster-overview-activity__row"][1]//time[@datetime="2026-12-07T00:15:36Z"])' ) );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=booster-demo/booster-demo.php', $xpath->evaluate( 'string(//li[@class="ran-booster-overview-activity__row"][1]//a[@class="ran-booster-overview-activity__package"]/@href)' ) );
		self::assertSame( 'Booster Demo Update', preg_replace( '/\s+/', ' ', trim( (string) $xpath->evaluate( 'string(//li[@class="ran-booster-overview-activity__row"][1]/div[@class="ran-booster-overview-activity__summary"])' ) ) ) );

		// Row 2: non-package record omits package cleanly and uses error stripe.
		self::assertSame( 'error', $xpath->evaluate( 'string(//li[@class="ran-booster-overview-activity__row"][2]/@data-ran-booster-activity-tone)' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//li[@class="ran-booster-overview-activity__row"][2]//*[@class="ran-booster-overview-activity__package"])' ) );
		self::assertSame( 'Dec 6, 2026 6:00 pm', $xpath->evaluate( 'string(//li[@class="ran-booster-overview-activity__row"][2]//time[@datetime="2026-12-06T18:00:00Z"])' ) );
		self::assertSame( 'Validate credential', preg_replace( '/\s+/', ' ', trim( (string) $xpath->evaluate( 'string(//li[@class="ran-booster-overview-activity__row"][2]/div[@class="ran-booster-overview-activity__summary"])' ) ) ) );

		// Row 3: unlinked package uses warning stripe for incomplete.
		self::assertSame( 'warning', $xpath->evaluate( 'string(//li[@class="ran-booster-overview-activity__row"][3]/@data-ran-booster-activity-tone)' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//li[@class="ran-booster-overview-activity__row"][3]//span[@class="ran-booster-overview-activity__package" and text()="Removed Theme"])' ) );

		// Row 4: queued uses pending stripe.
		self::assertSame( 'pending', $xpath->evaluate( 'string(//li[@class="ran-booster-overview-activity__row"][4]/@data-ran-booster-activity-tone)' ) );
	}

	public function test_overview_round_two_css_contracts(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local asset contract inspection.
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/ran-booster-onboarding.css' );

		// Storage heading badge never wraps or shrinks, and underlined body gets zero extra heading gap.
		self::assertMatchesRegularExpression( '/\.ran-booster-onboarding__storage-heading\s+> \[data-ran-booster-badge\]:not\(\[hidden\]\)\s*\{\s*flex-shrink: 0;\s*white-space: nowrap;/', $css );
		self::assertStringContainsString( '+ :not(.ran-booster-settings-section__body)', $css );
		// Native <details> warning fallback beats 25-admin-primitives.css (0,4,1) border shorthand.
		self::assertStringContainsString( '> details.ran-booster-disclosure[data-ran-booster-ui-disclosure-fallback]', $css );
		// <=480px resets --ran-booster-header-inset-inline back to 16px.
		self::assertMatchesRegularExpression( '/@media screen and \(max-width: 480px\)[\s\S]*?--ran-booster-header-inset-inline: var\(--ran-booster-space-16\);/', $css );
		// Dashboard grid: 1 column < 640px, 2 columns with horizontal stack for 640px..<1100px, 3 columns >= 1100px.
		self::assertMatchesRegularExpression(
			'/\.ran-booster-admin\s+\.ran-booster-overview-grid\.ran-booster-overview-grid--dashboard\s*\{\s*grid-template-columns: minmax\(0, 1fr\);\s*\}/',
			$css
		);
		self::assertMatchesRegularExpression(
			'/@container \(640px <= inline-size < 1100px\)\s*\{[\s\S]*?\.ran-booster-overview-grid\.ran-booster-overview-grid--dashboard\s*\{\s*grid-template-columns: repeat\(2, minmax\(0, 1fr\)\);[\s\S]*?\.ran-booster-overview-grid--dashboard\s+>\s+\.ran-booster-overview-stack\s*\{\s*grid-column: 1 \/ -1;\s*flex-direction: row;[\s\S]*?\.ran-booster-overview-stack\s+>\s+\.ran-booster-onboarding__storage\s*\{\s*flex: 1 1 0;\s*min-inline-size: 0;/',
			$css
		);
		self::assertMatchesRegularExpression(
			'/@container \(inline-size >= 1100px\)\s*\{\s*\.ran-booster-admin\s+\.ran-booster-overview-grid\.ran-booster-overview-grid--dashboard\s*\{\s*grid-template-columns: repeat\(3, minmax\(0, 1fr\)\);\s*\}\s*\}/',
			$css
		);
		self::assertStringNotContainsString( 'minmax(min(100%, 280px), 1fr)', $css );
		// Managed packages Plugins and Themes stay side by side with narrow container fallback.
		self::assertStringContainsString( 'grid-template-columns: repeat(2, minmax(0, 1fr));', $css );
		self::assertStringContainsString( '@container ran-booster-overview-packages (max-inline-size: 219px)', $css );
		// Recent Activity cards carry 4px colored left-edge status stripes using semantic status tokens.
		self::assertStringContainsString( 'border-inline-start: 4px solid var(--ran-booster-border);', $css );
		self::assertStringContainsString( 'border-inline-start-color: var(--ran-booster-status-error);', $css );
		self::assertStringContainsString( 'border-inline-start-color: var(--ran-booster-status-ok);', $css );
		self::assertStringContainsString( 'border-inline-start-color: var(--ran-booster-status-warning);', $css );
		self::assertStringContainsString( 'border-inline-start-color: var(--ran-booster-border);', $css );
	}

	private function storage_xpath( string $html ): \DOMXPath {
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		return new \DOMXPath( $document );
	}

	public function test_unconfirmed_storage_states_do_not_expose_candidate_facts(): void {
		foreach ( array( 'pending_verification', 'unsupported' ) as $status ) {
			$html = $this->render_storage_status( $status, 'automatic' );
			self::assertStringNotContainsString( 'ran-booster-onboarding__storage-details', $html );
			self::assertStringNotContainsString( '/private/canary/ran-booster-store.json', $html );
			self::assertStringNotContainsString( 'Set up default storage', $html );
		}
	}

	private function render_storage_status(
		string $status,
		string $source,
		string $message = 'Pathless storage status.'
	): string {
		return $this->render_view(
			null,
			array(
				'status'              => $status,
				'reason_code'         => $status,
				'message'             => $message,
				'candidate_path'      => '/private/canary/ran-booster-store.json',
				'path_source'         => $source,
				'can_provision'       => false,
				'action_url'          => '/admin',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
			)
		);
	}

	public function test_storage_panel_has_its_own_styles(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local asset contract inspection.
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/ran-booster-onboarding.css' );

		self::assertStringContainsString( '.ran-booster-onboarding__storage {', $css );
	}

	public function test_migration_prompt_is_bounded_and_follows_the_primary_setup(): void {
		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_overview_render_migration_prompt'] = array(
			static function (): void {
				echo '<section class="ran-booster-onboarding__storage fixture-migration">Migration available</section>';
			},
		);

		try {
			$html = $this->render_view();
		} finally {
			unset( $GLOBALS['ran_booster_admin_view_actions']['ran_booster_overview_render_migration_prompt'] );
		}

		$primary   = strpos( $html, 'Moving to or from another site' );
		$migration = strpos( $html, 'Migration available' );
		self::assertIsInt( $primary );
		self::assertIsInt( $migration );
		self::assertLessThan( $migration, $primary );
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath  = new \DOMXPath( $document );
		$prompt = $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-onboarding ")]/*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-onboarding__storage ") and contains(concat(" ", normalize-space(@class), " "), " fixture-migration ")]' );
		self::assertInstanceOf( \DOMNodeList::class, $prompt );
		self::assertCount( 1, $prompt );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[contains(concat(" ", normalize-space(@class), " "), " fixture-migration ")]/ancestor-or-self::*[@data-ran-booster-card])' ) );

		$GLOBALS['ran_booster_admin_view_actions']['ran_booster_overview_render_migration_prompt'] = array(
			static function (): void {
				echo 'overview-secret-canary';
				throw new \RuntimeException( 'fixture failure' );
			},
		);
		try {
			self::assertStringNotContainsString( 'overview-secret-canary', $this->render_view() );
		} finally {
			unset( $GLOBALS['ran_booster_admin_view_actions']['ran_booster_overview_render_migration_prompt'] );
		}
	}

	/**
	 * The presenter's Needs attention list for credential reminders alone, with no managed packages.
	 *
	 * @param array{status:string,total:?int,items:list<array{provider_label:string,label:string,badge_label:string,stage:string,url:string}>} $credential_expiry
	 * @return array<string, mixed>
	 */
	public static function attention_for( array $credential_expiry ): array {
		$tabs = array();
		foreach ( array( 'portability', 'documentation', 'troubleshooting' ) as $key ) {
			$tabs[] = array(
				'key'      => $key,
				'label'    => $key,
				'url'      => '/' . $key,
				'active'   => false,
				'provider' => false,
			);
		}
		$plugins = new class() extends \RAN\Storage\PluginRepository {
			public function __construct() {}
			public function all_booster_plugins(): array {
				return array();
			}
		};
		$themes  = new class() extends \RAN\Storage\ThemeRepository {
			public function __construct() {}
			public function all_booster_themes(): array {
				return array();
			}
		};
		return ( new \RAN\Admin\OnboardingPresenter() )->build_overview( $tabs, '', '', $plugins, $themes, null, null, array(), $credential_expiry )['attention'];
	}

	/**
	 * @param list<array{label: string, url: string}>|null $provider_links Provider settings links.
	 * @param array<string, mixed>|null $secrets_storage Protected storage setup payload.
	 * @param array<string, mixed> $extra Additional Overview fixture payload.
	 */
	private function render_view( ?array $provider_links = null, ?array $secrets_storage = null, array $extra = array() ): string {
		$onboarding = array(
			'provider_links'      => $provider_links ?? array(
				array(
					'label' => 'GitHub',
					'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
				),
				array(
					'label' => 'Bitbucket',
					'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=bb',
				),
			),
			'install_plugin_url'  => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create',
			'install_theme_url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes-create',
			'portability_url'     => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=portability',
			'documentation_url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation',
			'troubleshooting_url' => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting',
		);
		$onboarding = array_merge( $onboarding, $extra );
		if ( isset( $extra['credential_expiry'] ) && ! isset( $extra['attention'] ) ) {
			$onboarding['attention'] = self::attention_for( $extra['credential_expiry'] );
		}
		if ( null !== $secrets_storage ) {
			$onboarding['secrets_storage'] = $secrets_storage;
		}

		ob_start();
		if ( null !== $secrets_storage ) {
			$credential_storage_documentation_url = $onboarding['documentation_url'] . '#ran-booster-credential-storage';
			require dirname( __DIR__, 2 ) . '/views/settings-storage.php';
		} else {
			require dirname( __DIR__, 2 ) . '/views/onboarding.php';
		}

		return (string) ob_get_clean();
	}

	public function test_storage_view_renders_setup_adoption_and_reset_unavailable_without_file_mods(): void {
		$reason = 'This site does not allow file changes, so Booster cannot change its secure storage.';

		$setup_html  = $this->render_view(
			null,
			array(
				'status'              => 'setup_available',
				'reason_code'         => 'setup_available',
				'message'             => 'Booster can create secure encrypted secrets storage.',
				'candidate_path'      => '/private/canary/ran-booster-store.json',
				'path_source'         => 'automatic',
				'can_provision'       => false,
				'file_mods_disabled'  => true,
				'action_url'          => '/admin',
				'manual_preflight'    => 'Verify path components.',
				'directory_commands'  => array( "install -d -m 700 -- '/private/canary'" ),
				'config_alternatives' => array(
					'define' => "define( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR', '/private/canary' );",
					'wp_cli' => '',
				),
			)
		);
		$setup_xpath = $this->storage_xpath( $setup_html );
		self::assertSame( 1, substr_count( $setup_html, $reason ) );
		self::assertSame( 1.0, $setup_xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-storage-file-mods-reason" and normalize-space(.)="Set up default storage"])' ) );
		self::assertStringNotContainsString( 'create-secure-storage', $setup_html );
		self::assertStringNotContainsString( 'ran-booster-create-secure-storage', $setup_html );
		self::assertStringContainsString( 'Manual setup instructions', $setup_html );
		self::assertStringContainsString( 'aria-label="Copy wp-config.php line"', $setup_html );

		$adopt_html  = $this->render_view(
			null,
			array(
				'status'              => 'storage_needs_attention',
				'reason_code'         => 'storage_directory_unavailable',
				'message'             => 'Current storage is missing.',
				'candidate_path'      => '/private/current/ran-booster-store.json',
				'path_source'         => 'automatic',
				'can_provision'       => false,
				'file_mods_disabled'  => true,
				'action_url'          => '/admin',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
				'recovery'            => array(
					'state'               => 'available',
					'message'             => 'Authenticated prior storage found.',
					'candidate_path'      => '/private/prior/ran-booster-store.json',
					'candidate_directory' => '/private/prior',
					'token'               => str_repeat( 'b', 64 ),
					'can_adopt'           => false,
					'can_reset'           => false,
					'reset_confirmation'  => null,
				),
			)
		);
		$adopt_xpath = $this->storage_xpath( $adopt_html );
		self::assertSame( 1, substr_count( $adopt_html, $reason ) );
		self::assertSame( 1.0, $adopt_xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-storage-file-mods-reason" and normalize-space(.)="Adopt existing storage"])' ) );
		self::assertStringContainsString( '/private/prior', $adopt_html );
		self::assertStringNotContainsString( 'adopt-secure-storage', $adopt_html );
		self::assertStringNotContainsString( 'recovery_token', $adopt_html );
		self::assertStringNotContainsString( 'Automatic adoption remains disabled.', $adopt_html );

		$reset_html  = $this->render_view(
			null,
			array(
				'status'              => 'storage_needs_attention',
				'reason_code'         => 'storage_file_missing',
				'message'             => 'Storage file is missing.',
				'candidate_path'      => '/private/current/ran-booster-store.json',
				'path_source'         => 'automatic',
				'can_provision'       => false,
				'file_mods_disabled'  => true,
				'action_url'          => '/admin',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
				'recovery'            => array(
					'state'               => 'reset_available',
					'message'             => 'One storage half is missing.',
					'candidate_path'      => null,
					'candidate_directory' => null,
					'token'               => null,
					'can_adopt'           => false,
					'can_reset'           => false,
					'reset_confirmation'  => 'RESET STORAGE',
				),
			)
		);
		$reset_xpath = $this->storage_xpath( $reset_html );
		self::assertSame( 1, substr_count( $reset_html, $reason ) );
		self::assertStringContainsString( 'Start over with empty credential storage', $reset_html );
		self::assertSame( 1.0, $reset_xpath->evaluate( 'count(//button[@type="button" and @disabled and @aria-disabled="true" and @aria-describedby="ran-booster-storage-file-mods-reason" and normalize-space(.)="Reset credential storage"])' ) );
		self::assertStringNotContainsString( 'reset-empty-storage', $reset_html );
		self::assertStringNotContainsString( 'reset_confirmation', $reset_html );
		self::assertStringNotContainsString( 'Automatic adoption remains disabled.', $reset_html );
	}

	public function test_onboarding_keeps_calm_review_storage_button_and_truthful_copy_when_file_mods_are_disabled(): void {
		$disabled_html  = $this->render_view(
			null,
			null,
			array(
				'view'            => 'onboarding',
				'storage_summary' => array(
					'status'             => 'setup_available',
					'reason_code'        => 'setup_available',
					'message'            => 'Booster can create secure encrypted secrets storage.',
					'url'                => 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage',
					'file_mods_disabled' => true,
				),
			)
		);
		$disabled_xpath = $this->storage_xpath( $disabled_html );

		self::assertStringNotContainsString( 'create-secure-storage', $disabled_html );
		self::assertStringNotContainsString( 'ran-booster-create-secure-storage', $disabled_html );
		self::assertSame( 1.0, $disabled_xpath->evaluate( 'count(//li[@data-ran-booster-onboarding-step="storage"]//a[@href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage" and text()="Review storage"])' ) );
		self::assertSame( "When you're ready", $disabled_xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="storage"]//span[@data-ran-booster-badge and @data-ran-booster-badge-intent="none"])' ) );
		self::assertSame(
			'Only needed for private repositories or Push-to-Deploy. This site does not allow file changes, so Booster cannot set up encrypted storage automatically. Review storage for manual setup instructions.',
			trim( (string) $disabled_xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="storage"]//p[@class="ran-booster-onboarding__step-description"])' ) )
		);
		self::assertStringNotContainsString( 'Booster can create it when you add your first credential or webhook secret.', $disabled_html );

		$allowed_html  = $this->render_view(
			null,
			null,
			array(
				'view'            => 'onboarding',
				'storage_summary' => array(
					'status'             => 'setup_available',
					'reason_code'        => 'setup_available',
					'message'            => 'Booster can create secure encrypted secrets storage.',
					'url'                => 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage',
					'file_mods_disabled' => false,
				),
			)
		);
		$allowed_xpath = $this->storage_xpath( $allowed_html );

		self::assertSame(
			'Only needed for private repositories or Push-to-Deploy. Booster can create it when you add your first credential or webhook secret.',
			trim( (string) $allowed_xpath->evaluate( 'string(//li[@data-ran-booster-onboarding-step="storage"]//p[@class="ran-booster-onboarding__step-description"])' ) )
		);
	}

	public function test_overview_dashboard_storage_card_renders_neutral_badge_and_truthful_copy_when_file_mods_are_disabled(): void {
		$result = \RAN\Secrets\SecretsStorageProvisioningResult::setup_available( '/canary-private/ran-booster-store.json' );
		$html   = $this->render_view(
			null,
			null,
			array(
				'view'            => 'dashboard',
				'plugins_url'     => '/plugins',
				'themes_url'      => '/themes',
				'activity_url'    => '/activity',
				'storage_summary' => array(
					'status'             => $result->status(),
					'reason_code'        => $result->code(),
					'message'            => $result->message(),
					'url'                => 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage',
					'file_mods_disabled' => true,
				),
			)
		);
		$xpath  = $this->storage_xpath( $html );

		self::assertSame(
			1.0,
			$xpath->evaluate( 'count(//section[@aria-labelledby="ran-booster-onboarding-storage-heading"]//span[@data-ran-booster-storage-status="setup_available" and @data-ran-booster-badge-intent="none" and contains(@class,"is-none-intent") and .="Setup available"])' )
		);
		self::assertSame(
			'Credentials and secure storage are only needed for private repositories or Push-to-Deploy.',
			trim( (string) $xpath->evaluate( 'string(//section[@aria-labelledby="ran-booster-onboarding-storage-heading"]//div[@class="ran-booster-settings-section__body"]/p[1])' ) )
		);
		self::assertStringNotContainsString( 'Booster can create', $html );
		self::assertStringNotContainsString( 'canary-private', $html );
	}
}
