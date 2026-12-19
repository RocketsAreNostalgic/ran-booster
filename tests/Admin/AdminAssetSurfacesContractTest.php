<?php
/**
 * Contract tests for admin provider, repository, credential table, extension, transporter/portability, and documentation surfaces.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

final class AdminAssetSurfacesContractTest extends AdminAssetContractTestCase {

	/**
	 * Owner-approved exception (#869): WordPress sizes plugin cards from the
	 * viewport, which disagrees with Booster's fluid Extensions grid. Keep one
	 * comment-independent guard verifying every WordPress `.plugin-card*`
	 * override in `55-extensions.css` stays scoped to the approved selector
	 * set, uses logical properties (RTL), avoids viewport `@media` overrides,
	 * and preserves the no-JS `:target` details fallback. Rendered narrow/wide
	 * card geometry and non-overlap are verified live in J02.
	 */
	public function test_extensions_card_overrides_stay_within_approved_plugin_card_scope(): void {
		$extensions = $this->asset( 'ran-booster/55-extensions.css' );
		$bare       = (string) preg_replace( '#/\*.*?\*/#s', '', $extensions );

		self::assertStringContainsString( '.ran-booster-extension-details-host:target {', $bare );
		self::assertStringNotContainsString( '#TB_', $bare );
		self::assertStringNotContainsString( '__tabs', $bare );
		self::assertStringNotContainsString( '.ran-booster-extension-card.plugin-card', $bare );

		// Viewport media queries may not override WordPress plugin-card layout parts.
		preg_match_all( '/@media [^{]+\{(?:[^{}]*\{[^}]*\})*[^{}]*\}/', $bare, $media_blocks );
		self::assertNotEmpty( $media_blocks[0] );
		foreach ( $media_blocks[0] as $media_block ) {
			self::assertDoesNotMatchRegularExpression( '/\.plugin-card|\.action-links|\.plugin-action-buttons/', $media_block );
		}

		$allowed = array(
			'> .plugin-card',
			'.plugin-card-top',
			'.plugin-action-buttons a',
			'.plugin-icon',
			'.plugin-card .name',
			'.plugin-card .desc > p',
			'.plugin-card h3',
			'.plugin-card .action-links',
			'.plugin-card .plugin-action-buttons',
			'.plugin-card .plugin-action-buttons li',
			'.plugin-card .plugin-action-buttons li .button',
			'.plugin-card .plugin-action-buttons br',
			'.plugin-card-bottom',
			'.plugin-card-bottom :is(.column-rating, .column-compatibility)',
			'.plugin-card-bottom .column-compatibility',
		);

		self::assertGreaterThan( 0, preg_match_all( '/([^{}@]+)\{([^{}]*)\}/', $bare, $rules, PREG_SET_ORDER ) );
		$seen = array();
		foreach ( $rules as $rule ) {
			$selector_group = trim( (string) preg_replace( '/\s+/', ' ', $rule[1] ) );
			if ( 1 !== preg_match( '/\.(?:plugin-card(?:-top|-bottom)?|plugin-icon|action-links|plugin-action-buttons|column-rating|column-compatibility)\b/', $selector_group ) ) {
				continue;
			}

			$declarations = $rule[2];
			self::assertDoesNotMatchRegularExpression(
				'/(?:^|[;{\s])(?:left|right|top|bottom|(?:margin|padding)-(?:left|right|top|bottom)|(?:min-|max-)?(?:width|height)|border-(?:left|right|top|bottom)[\w-]*)\s*:/',
				$declarations,
				'Extensions plugin-card override must use logical properties: ' . $selector_group
			);
			self::assertDoesNotMatchRegularExpression(
				'/(?:float|text-align)\s*:\s*(?:left|right)\b/',
				$declarations,
				'Extensions plugin-card override must not use physical float/text-align: ' . $selector_group
			);

			$selectors = preg_split( '/,(?![^(]*\))/', $selector_group );
			self::assertIsArray( $selectors );
			foreach ( $selectors as $selector ) {
				$selector = trim( $selector );
				self::assertStringStartsWith(
					'.ran-booster-admin .ran-booster-extensions__grid ',
					$selector,
					'Extensions plugin-card override must stay scoped to the Extensions grid: ' . $selector
				);
				$scoped = substr( $selector, strlen( '.ran-booster-admin .ran-booster-extensions__grid ' ) );
				self::assertContains( $scoped, $allowed, 'Unexpected Extensions plugin-card override selector: ' . $scoped );
				$seen[ $scoped ] = true;
			}
		}

		foreach ( $allowed as $selector ) {
			self::assertArrayHasKey( $selector, $seen, 'Missing Extensions plugin-card override: ' . $selector );
		}
	}

	/**
	 * WordPress rings a focused `a:focus .plugin-icon` with a box-shadow that
	 * follows the icon's own radius, so the icon must carry the radius of the
	 * bundled logos (rx="8" at the 128px display size) for the ring to hug them.
	 */
	public function test_extension_logo_focus_ring_follows_the_logo_corner_radius(): void {
		$extensions = $this->asset( 'ran-booster/55-extensions.css' );

		if ( 1 !== preg_match( '/\n\.ran-booster-admin \.ran-booster-extensions__grid \.plugin-icon \{([^}]*)\}/', $extensions, $icon_rule ) ) {
			self::fail( 'The extension logo radius rule is missing.' );
		}
		self::assertStringContainsString( 'border-radius: var(--ran-booster-radius-card);', $icon_rule[1] );
		self::assertDoesNotMatchRegularExpression( '/outline|box-shadow|color/', $icon_rule[1], 'The logo rule sets radius only; ring colour and width stay with the core focus rule.' );

		$logos = glob( dirname( __DIR__, 2 ) . '/assets/extensions/*.svg' );
		self::assertIsArray( $logos );
		self::assertNotEmpty( $logos );
		foreach ( $logos as $logo ) {
			$svg = $this->asset( 'extensions/' . basename( $logo ) );
			self::assertStringContainsString( 'viewBox="0 0 128 128"', $svg, $logo );
			self::assertMatchesRegularExpression( '/<rect width="128" height="128" rx="8"/', $svg, $logo . ' corner radius must stay 8px at 128px.' );
		}
	}

	public function test_extension_action_text_links_keep_a_minimum_pointer_target(): void {
		$extensions = $this->asset( 'ran-booster/55-extensions.css' );

		if ( 1 !== preg_match( '/\.ran-booster-admin \.ran-booster-extensions__grid \.plugin-action-buttons a \{([^}]*)\}/', $extensions, $link_rule ) ) {
			self::fail( 'The extension action link rule is missing.' );
		}
		self::assertStringContainsString( 'min-block-size: var(--ran-booster-space-24);', $link_rule[1] );
	}

	public function test_portability_apply_results_use_word_press_notice_states(): void {
		$script     = $this->asset( 'ran-booster-portability.js' );
		$controller = (string) file_get_contents( dirname( __DIR__, 2 ) . '/RAN/Admin/PortabilityController.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads repository source in a contract test.

		self::assertStringContainsString( 'apply_result_notice_markup', $controller );
		self::assertStringContainsString( 'AdminNotice::markup', $controller );
		self::assertStringNotContainsString( "'notice inline notice-'", $script );
		self::assertStringContainsString( 'initPortabilityExportDownload();', $script );
		self::assertStringContainsString( 'initPortabilityPreview();', $script );
		self::assertStringContainsString( 'initPortabilityExportSelection();', $script );
		self::assertStringContainsString( 'initPortabilityModeChooser();', $script );
		self::assertStringContainsString( '^#ran-booster-portability-([a-z0-9][a-z0-9-]{0,63})$', $script );
		self::assertStringContainsString( 'selectMode(requestedMode);', $script );
	}

	public function test_provider_settings_use_the_shared_shell_and_progressive_disclosure(): void {
		$css        = $this->asset( 'ran-booster.css' );
		$onboarding = $this->asset( 'ran-booster-onboarding.css' );
		$primitives = $this->asset( 'ran-booster/25-admin-primitives.css' );
		$view       = $this->view( 'provider.php' )
			. $this->view( 'provider/overview.php' )
			. $this->view( 'provider/repository-detail.php' )
			. $this->view( 'provider/credentials.php' )
			. $this->view( 'provider/signing-secrets.php' )
			. $this->view( 'provider-public-lookup-profile.php' );
		$script     = $this->asset( 'ran-booster.js' );
		$renderer   = $this->source( 'RAN/Admin/Component/RepositoryTableRenderer.php' );
		$dashboard  = $this->source( 'RAN/Dashboard.php' );

		self::assertStringContainsString( 'ran-booster-page-shell ran-booster-provider', $view );
		self::assertStringContainsString( 'ran-booster-provider__header', $view );
		self::assertStringContainsString( 'ran-booster-provider-section', $view );
		self::assertStringContainsString( 'ran-booster-public-lookup-profile__panel', $view );
		self::assertStringNotContainsString( 'ran-booster-public-lookup-profile__panel ran-booster-panel', $view );
		self::assertStringContainsString( 'ran-booster-public-lookup-profile__layout', $view );
		self::assertStringContainsString( 'ran-booster-public-lookup-profile__guidance', $view );
		self::assertStringNotContainsString( 'ran-booster-push-deploy__assistance-status', $view );
		self::assertStringContainsString( 'ran-booster-push-deploy__notice', $view );
		self::assertStringContainsString( 'id="ran-booster-provider-tasks"', $view );
		self::assertStringContainsString( 'hx-history="false"', $view );
		self::assertStringContainsString( 'hx-sync="this:replace"', $view );
		self::assertStringContainsString( 'aria-controls="ran-booster-provider-task-panel"', $view );
		self::assertStringContainsString( 'ran-booster-provider-disclosure', $view );
		self::assertStringContainsString( 'ran-booster-provider-repository-tools', $view );
		self::assertStringContainsString( 'RepositoryTableRenderer', $dashboard );
		self::assertStringContainsString( 'ran-booster-repository-list', $renderer );
		self::assertStringContainsString( 'class="ran-booster-repository-record', $renderer );
		self::assertStringContainsString( 'ran-booster-repository-record--release', $renderer );
		self::assertStringContainsString( 'ran-booster-repository-record__summary', $renderer );
		self::assertStringContainsString( 'ran-booster-repository-record__identity', $renderer );
		self::assertStringContainsString( 'ran-booster-repository-record__overview', $renderer );
		self::assertStringContainsString( 'ran-booster-repository-record__management-detail', $renderer );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-repository-record--release {', $css );
		self::assertStringContainsString( 'background: var(--ran-booster-surface-info);', $css );
		self::assertStringContainsString( 'ran-booster-repository-record__action-group', $renderer );
		self::assertStringContainsString( 'ran-booster-repository-record__actions', $renderer );
		self::assertStringContainsString( 'AdminStatusSummaryRenderer', $dashboard );
		self::assertStringContainsString( '$status_summary_renderer->render(', $view );
		self::assertSame( 3, substr_count( $view, '$status_summary_renderer->render(' ) );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-status-summary {', $css );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-status-summary__heading {', $css );
		self::assertStringNotContainsString( 'ran-booster-status-dot', $css );
		self::assertStringContainsString( 'ran-booster-webhook-endpoint', $view );
		self::assertStringContainsString( 'data-copy-value-tools', $view );
		self::assertStringNotContainsString( 'ran-booster-provider__footer', $view );
		self::assertStringNotContainsString( 'core:webhook-management', $view );
		self::assertStringNotContainsString( 'Assisted Hooks', $view );
		self::assertStringNotContainsString( "'gh'", $view );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-page-shell {', $primitives );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-page-shell__header {', $primitives );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-disclosure > summary:focus-visible', $css );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-public-lookup-profile__layout {', $css );
		self::assertStringContainsString( 'grid-template-columns: minmax(0, 1fr) minmax(280px, 0.8fr);', $css );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-provider-task-panel {', $css );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-provider-task-progress {', $css );
		self::assertStringContainsString( 'ran-booster-provider-receiver', $view );
		self::assertStringNotContainsString( 'ran-booster-provider-automated-setup', $css );
		// The receiver Card pads its content and bleeds the tab strip to both borders, keeping the tab inset.
		self::assertMatchesRegularExpression( '/\.ran-booster-provider-receiver\.ran-booster-settings-section\[data-ran-booster-card="provider"\]\.ran-booster-card\s+> \.ran-booster-card__surface\s+> \.ran-booster-card__content \{\s+padding: var\(--ran-booster-space-20\) var\(--ran-booster-receiver-inset\)\s+var\(--ran-booster-space-24\);/', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-provider-receiver__tablist \{\s+inline-size: auto;\s+margin-block: 0 var\(--ran-booster-space-20\);\s+margin-inline: calc\(-1 \* var\(--ran-booster-receiver-inset\)\);\s+padding-inline: var\(--ran-booster-receiver-inset\);\s+border-block-end: 1px solid var\(--ran-booster-divider\);/', $css );
		// The retired hand-rolled tab strip leaves no styling behind.
		self::assertStringNotContainsString( '.ran-booster-provider-receiver__tabs {', $css );
		self::assertDoesNotMatchRegularExpression( '/\.ran-booster-provider-receiver\s+\.ran-section-navigation/', $css );
		self::assertStringNotContainsString( 'ran-booster-provider-task-actions', $css );
		self::assertStringContainsString( "document.addEventListener('htmx:afterSwap'", $script );
		self::assertStringContainsString( "'ran-booster:provider-tasks-ready'", $script );
		self::assertStringNotContainsString( '.ran-booster-admin .ran-booster-push-deploy__summary {', $css );
		self::assertStringNotContainsString( '.ran-booster-admin .ran-booster-push-deploy__assistance-status {', $css );
		self::assertStringNotContainsString( '.ran-booster-admin .ran-booster-push-deploy__notice {', $css );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-repository-list {', $css );
		self::assertStringContainsString( '.ran-booster-repository-record__overview', $css );
		self::assertStringContainsString( '.ran-booster-repository-record__action-group {', $css );
		// Repository row actions keep the shared Button height; no 44px override.
		self::assertDoesNotMatchRegularExpression( '/repository-record__action-group :is\(a, button\) \{[^}]*min-block-size/', $css );
		self::assertStringContainsString( '.ran-booster-repository-record__actions {', $css );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-provider-management__header {', $css );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-webhook-endpoint > div:first-child {', $css );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-summary-grid {', $this->asset( 'ran-booster/25-admin-primitives.css' ) );
		self::assertStringContainsString( 'grid-template-columns: minmax(0, 1fr);', $css );
	}

	public function test_documentation_smooth_scrolling_is_scoped_and_respects_reduced_motion(): void {
		$documentation = $this->asset( 'ran-booster-documentation.css' );

		// The document scrolls, so the root element owns scroll-behavior, only on Documentation and only when motion is welcome.
		self::assertMatchesRegularExpression(
			'/@media \(prefers-reduced-motion: no-preference\) \{\s+html:has\(\.ran-booster-admin \.ran-booster-documentation\) \{\s+scroll-behavior: smooth;\s+\}\s+\}/',
			$documentation
		);
		self::assertSame( 1, substr_count( $documentation, 'scroll-behavior:' ) );
	}

	public function test_documentation_print_contract_preserves_guidance_and_removes_admin_chrome(): void {
		$documentation = $this->asset( 'ran-booster-documentation.css' );
		$view          = $this->view( 'documentation.php' );

		self::assertStringContainsString( '@media print {', $documentation );
		self::assertStringContainsString( '#wpadminbar,', $documentation );
		self::assertStringContainsString( 'body.wp-admin .notice,', $documentation );
		self::assertStringContainsString( '.ran-admin-shell__navigation,', $documentation );
		self::assertStringNotContainsString( "\t.ran-booster-footer,\n", $documentation );
		self::assertStringNotContainsString( '[data-ran-booster-feedback-toast]', $documentation );
		self::assertMatchesRegularExpression(
			'/@media print \{[\s\S]+\.ran-booster-admin \.ran-booster-footer \{\s+display: block;\s+margin: 18pt 0 0;\s+padding: 8pt 0 0;\s+border-block-start: 1pt solid CanvasText;/',
			$documentation
		);
		self::assertMatchesRegularExpression(
			'/@media print \{[\s\S]+\.ran-booster-admin \.ran-booster-documentation__index \{\s+display: block;\s+grid-area: auto;\s+position: static;/',
			$documentation
		);
		self::assertMatchesRegularExpression(
			'/@media print \{[\s\S]+\[data-ran-booster-card="documentation"\]\s+\.ran-booster-card__surface[^{]*\{\s+border: 0;\s+box-shadow: none;\s+background: transparent;/',
			$documentation
		);
		self::assertMatchesRegularExpression(
			'/^\.ran-booster-admin\s+\[data-ran-booster-card="documentation"\]\s+\.ran-booster-documentation__section\.ran-booster-disclosure,\s+\.ran-booster-admin\s+\[data-ran-booster-card="documentation"\]\s+\.ran-booster-ui-disclosure \{\s+border: 0;\s+box-shadow: none;\s+background: transparent;/m',
			$documentation
		);
		self::assertStringContainsString( 'color-scheme: only light;', $documentation );
		self::assertStringContainsString( 'background: Canvas !important;', $documentation );
		self::assertMatchesRegularExpression(
			'/@media print \{[\s\S]+\.ran-booster-admin \.ran-booster-documentation__layout \{\s+display: block;\s+grid-template-areas: none;\s+grid-template-columns: none;/',
			$documentation
		);
		self::assertStringContainsString( '.ran-booster-documentation__section.ran-booster-disclosure:not([open])', $documentation );
		self::assertStringContainsString( '::-webkit-details-marker', $documentation );
		self::assertStringContainsString( 'break-inside: avoid-page;', $documentation );
		self::assertStringContainsString( 'ran-booster-documentation__section', $view );
		self::assertStringContainsString( 'ran-booster-documentation__content', $view );
	}

	public function test_documentation_code_blocks_are_keyboard_reachable_named_regions(): void {
		$documentation = $this->asset( 'ran-booster-documentation.css' );
		$view          = $this->view( 'documentation.php' );

		$blocks = preg_match_all( '/<pre\b(.*?\?>")>/', $view, $matches );
		self::assertGreaterThan( 0, $blocks );
		$labels = array();
		foreach ( $matches[1] as $attributes ) {
			self::assertStringContainsString( 'tabindex="0"', $attributes );
			self::assertStringContainsString( 'role="region"', $attributes );
			if ( 1 !== preg_match( '/aria-label="<\?php esc_attr_e\( \'(Code example[^\']*)\', \'ran-booster\' \); \?>"/', $attributes, $label ) ) {
				self::fail( 'Every documentation code block needs a translatable Code example label.' );
			}
			$labels[] = $label[1];
		}
		self::assertSame( $labels, array_values( array_unique( $labels ) ) );
		self::assertMatchesRegularExpression(
			'/\.ran-booster-documentation__content pre:focus-visible \{\s+outline: 2px solid var\(--ran-booster-color-blue-300\);\s+outline-offset: 2px;/',
			$documentation
		);
	}
}
