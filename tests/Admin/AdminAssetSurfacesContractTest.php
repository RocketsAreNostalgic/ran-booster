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

	public function test_transporter_chooser_layout_follows_the_server_rendered_state(): void {
		$css    = $this->asset( 'ran-booster-onboarding.css' );
		$view   = $this->view( 'portability.php' );
		$native = '.ran-booster-admin .ran-booster-portability__mode-options--native {';

		// The view names the state; the stylesheet never counts tiles.
		self::assertStringContainsString( "ran-booster-portability__mode-options--<?php echo array() === \$portability_migration['modes'] ? 'native' : 'migration'; ?>", $view );
		self::assertDoesNotMatchRegularExpression( '/portability__mode[^{]*:(?:has|nth-child|nth-of-type|only-child|first-child|last-child)\b/', $css );
		// No migrator: Create, Open and the Extensions link share one row of three equal columns.
		self::assertMatchesRegularExpression( '/\.ran-booster-portability__mode-options--native \{\s*grid-template-columns: repeat\(3, minmax\(0, 1fr\)\);/', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-portability__mode-options--native\s+\.ran-booster-portability__mode-group \{\s*display: contents;/', $css );
		// Migrators: two columns; each group is a flex column whose tiles grow to the shared height.
		self::assertMatchesRegularExpression( '/\.ran-booster-portability__mode-options--migration \{\s*grid-template-columns: repeat\(2, minmax\(0, 1fr\)\);/', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-portability__mode-options--migration\s+\.ran-booster-portability__mode-group \{\s*display: flex;\s*flex-direction: column;/', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-portability__mode-options--migration\s+\.ran-booster-portability__mode-group\s+> \* \{\s*flex: 1 1 auto;/', $css );
		// The Extensions link stays quieter than the two Core choices.
		self::assertMatchesRegularExpression( '/\.ran-booster-portability__mode--extensions \{\s*border-style: dashed;/', $css );
		// At 782px and below one column wins over both states: same specificity, later in the file.
		$narrow = strpos( $css, "@media screen and (max-width: 782px) {\n\t.ran-booster-admin .ran-booster-portability__mode-options," );
		self::assertIsInt( $narrow );
		self::assertMatchesRegularExpression( '/\.ran-booster-portability__mode-options,[^{]*\{\s*grid-template-columns: minmax\(0, 1fr\);/', substr( $css, $narrow ) );
		self::assertLessThan( $narrow, strpos( $css, $native ) );
		self::assertLessThan( $narrow, strpos( $css, '.ran-booster-admin .ran-booster-portability__mode-options--migration {' ) );
	}

	public function test_transporter_tables_are_shared_collection_frames_with_one_pixel_dividers(): void {
		$onboarding = $this->asset( 'ran-booster-onboarding.css' );
		$tables     = $this->asset( 'ran-booster/40-tables-and-pills.css' );
		$responsive = $this->asset( 'ran-booster/80-responsive.css' );

		// The old scroll frame, wide minimum width, alternate stripe and details tweaks are gone.
		foreach ( array( 'table-scroll', 'package--alternate', 'min-inline-size: 720px', '.ran-booster-portability__details-cell > details' ) as $dead ) {
			self::assertStringNotContainsString( $dead, $onboarding );
		}
		self::assertStringNotContainsString( 'table-scroll', $this->asset( 'ran-booster/25-admin-primitives.css' ) );

		// Groups use the shared 1px divider primitive in 40-tables-and-pills.css, never the generic 2px strong divider.
		self::assertMatchesRegularExpression( '/\.ran-booster-data-table:is\(\s*\.ran-booster-provider-management-table,\s*\.ran-booster-attempt-list,\s*\.ran-booster-portability__table\s*\)\s*> tbody \{\s*border-block-end: 1px solid var\(--ran-booster-divider\);/', $tables );
		self::assertMatchesRegularExpression( '/\.ran-booster-data-table:is\(\s*\.ran-booster-provider-management-table,\s*\.ran-booster-attempt-list,\s*\.ran-booster-portability__table\s*\)\s*> tbody\s*\+ tbody\s*> tr:first-child\s*> \* \{\s*border-block-start: 0;/', $tables );
		self::assertMatchesRegularExpression( '/\.ran-booster-data-table:is\(\s*\.ran-booster-provider-management-table,\s*\.ran-booster-attempt-list,\s*\.ran-booster-portability__table\s*\)\s*> tbody:nth-of-type\(odd\)\s*> tr\s*> \* \{\s*background: var\(--ran-booster-surface-subtle\);/', $tables );
		self::assertStringNotContainsString( 'strong-divider', $onboarding );
		// Stacked rows keep one divider per group too, so the shared 2px rule at <= 782px is overridden for grouped tables in 80-responsive.css.
		self::assertMatchesRegularExpression( '/\.ran-booster-data-table:is\(\s*\.ran-booster-provider-management-table,\s*\.ran-booster-attempt-list,\s*\.ran-booster-portability__table\s*\)\s*> tbody\s*\+ tbody \{\s*border-block-start: 0;/', $responsive );
		self::assertMatchesRegularExpression( '/\.ran-booster-data-table > tbody \+ tbody \{\s*border-block-start: 2px solid var\(--ran-booster-strong-divider\);/', $responsive );

		// Toolbar: count at the start, select-all at the end, stacked at <= 782px.
		if ( 1 !== preg_match( '/\.ran-booster-portability__toolbar \{([^}]*)\}/', $onboarding, $toolbar ) ) {
			self::fail( 'The Transporter toolbar rule is missing.' );
		}
		self::assertStringContainsString( 'display: flex;', $toolbar[1] );
		self::assertStringContainsString( 'justify-content: space-between;', $toolbar[1] );
		self::assertStringContainsString( 'flex-wrap: wrap;', $toolbar[1] );
		self::assertMatchesRegularExpression( '/@media screen and \(max-width: 782px\) \{[\s\S]*\.ran-booster-portability__toolbar \{\s*align-items: flex-start;\s*flex-direction: column;/', $onboarding );

		// The details disclosure is a strip with its own top divider, inside the package group.
		self::assertMatchesRegularExpression( '/\.ran-booster-portability__details-cell \{\s*padding-block: var\(--ran-booster-space-8\);\s*border-block-start: 1px solid var\(--ran-booster-divider\);/', $onboarding );

		// Review and Packages sit directly in the flow Card: only the upload and credential blocks keep nested-card chrome.
		self::assertMatchesRegularExpression( '/\.ran-booster-portability__review,\s*\.ran-booster-admin \.ran-booster-portability__export-packages \{\s*margin-block-start: var\(--ran-booster-card-gap\);\s*\}/', $onboarding );
		self::assertMatchesRegularExpression( '/\.ran-booster-portability__upload,\s*\.ran-booster-admin \.ran-booster-portability__credential-option \{[^}]*border: 1px solid/', $onboarding );

		// Footed flow Cards drop the bottom padding, take the inline inset from the shared token, and the band keeps its Card gap above.
		self::assertMatchesRegularExpression( '/\.ran-booster-card__content\.ran-booster-card__content--footed \{\s*padding-block-end: 0;/', $onboarding );
		self::assertStringContainsString( 'padding-inline: var(--ran-booster-card-inset-inline);', $onboarding );
		self::assertStringContainsString( '--ran-booster-card-inset-inline: var(--ran-booster-space-18);', $onboarding );
		self::assertMatchesRegularExpression( '/\.ran-booster-card-footer\.ran-booster-portability__apply,[^{]*\.ran-booster-card-footer\.ran-booster-portability__export-footer \{\s*margin-block-start: var\(--ran-booster-card-gap\);/', $onboarding );
		self::assertMatchesRegularExpression( '/\.ran-booster-card-footer\.ran-booster-portability__apply\s*>\s*\[data-portability-apply-results\]:not\(:empty\)\s*\{\s*display:\s*grid;\s*flex:\s*1 0 100%;\s*gap:\s*var\(--ran-booster-space-8\);\s*inline-size:\s*100%;\s*min-inline-size:\s*0;\s*\}/', $onboarding );

		// Views use the frame, not widefat or the scroll wrapper.
		foreach ( array( 'views/portability.php', 'views/portability-review.php' ) as $view ) {
			$markup = $this->source( $view );
			self::assertStringNotContainsString( 'widefat', $markup );
			self::assertStringNotContainsString( 'table-scroll', $markup );
		}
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

	public function test_portability_details_bodies_use_one_compact_heading_rhythm(): void {
		$onboarding = $this->asset( 'ran-booster-onboarding.css' );
		$gap        = '[^}]*';

		// Headings sit one section gap below prior content and the shared heading gap above their content; no core h5 margins.
		self::assertMatchesRegularExpression( '/\.ran-booster-portability__package-details h5 \{' . $gap . 'margin-block:\s*var\(--ran-booster-space-12\)\s*var\(--ran-booster-card-heading-gap\);/', $onboarding );
		self::assertMatchesRegularExpression( '/\.ran-booster-portability__package-details h5 \+ :is\(p, ul\) \{\s*margin-block-start:\s*0;/', $onboarding );
		self::assertMatchesRegularExpression( '/p:has\(\+ ul\) \{\s*margin-block-end:\s*0;/', $onboarding );
		self::assertMatchesRegularExpression( '/__details-body p \+ ul \{\s*margin-block-start:\s*var\(--ran-booster-card-heading-gap\);/', $onboarding );
		// The 16px body padding owns the first and last edges.
		self::assertMatchesRegularExpression( '/__details-body\s*>\s*:first-child:is\(h5, p\),[^{]*__details-body\s*>\s*section:first-child\s*>\s*:first-child\s*\{\s*margin-block-start:\s*0;/', $onboarding );
		self::assertMatchesRegularExpression( '/__details-body\s*>\s*section:last-child\s*>\s*:last-child\s*\{\s*margin-block-end:\s*0;/', $onboarding );
	}

	/**
	 * Repository detail headings sit one heading gap above what they introduce,
	 * and its Cards, columns and tab row sit one Card gap apart (#746).
	 */
	public function test_repository_detail_spacing_uses_the_shared_heading_and_card_gaps(): void {
		$cards = 'ran-booster/30-provider-cards.css';
		$rows  = array(
			array( $cards, '\n\.ran-booster-admin \.ran-booster-repository-detail__tabs \{', 'margin-block: 0 var(--ran-booster-card-gap);' ),
			array( $cards, '\n\.ran-booster-admin \.ran-booster-repository-detail__layout \{', 'gap: var(--ran-booster-card-gap);' ),
			array( $cards, '\n\.ran-booster-admin\n\t\.ran-booster-repository-detail__main\n\t> \.ran-booster-settings-section \{', 'margin-block-end: var(--ran-booster-card-gap);' ),
			array( $cards, '\n\.ran-booster-admin\n\t\.ran-booster-repository-detail\n\t\.ran-booster-settings-section__header\n\tp \{', 'margin-block: var(--ran-booster-card-heading-gap) 0;' ),
			array( $cards, '\n\.ran-booster-admin\n\t\.ran-booster-repository-detail\n\t\.ran-booster-settings-section__body\n\t> h4 \{', 'margin-block-end: var(--ran-booster-card-heading-gap);' ),
			array( $cards, '\n\.ran-booster-admin\n\t\.ran-booster-repository-detail\n\t> \.ran-booster-settings-section \{', 'margin-block-start: var(--ran-booster-card-gap);' ),
			array( $cards, '\n\.ran-booster-admin\n\t\.ran-booster-repository-detail\n\th4\n\t\+ \.ran-booster-repository-detail__facts \{', 'margin-block-start: 0;' ),
			array( 'ran-booster/80-responsive.css', '\n\t\.ran-booster-admin \.ran-booster-repository-detail__tabs \{', 'margin-block-end: var(--ran-booster-card-gap);' ),
		);
		foreach ( $rows as $row ) {
			if ( 1 !== preg_match( '/' . $row[1] . '([^}]*)\}/', $this->asset( $row[0] ), $m ) ) {
				self::fail( $row[0] . ': repository detail spacing owner ' . stripslashes( $row[1] ) . ' is missing.' );
			}
			self::assertStringContainsString( $row[2], $m[1], $row[0] );
		}

		// The retired 2px, 6px, 16px, 18px and 22px literals and orphaned detail header rules remain absent.
		self::assertDoesNotMatchRegularExpression( '/\.ran-booster-repository-detail__layout \{[^}]*space-22/', $this->asset( $cards ) );
		self::assertStringNotContainsString( '.ran-booster-repository-detail__header', $this->asset( $cards ) );
		self::assertStringNotContainsString( '.ran-booster-repository-detail__header', $this->asset( 'ran-booster/80-responsive.css' ) );
	}

	public function test_repository_packages_column_grid_does_not_override_responsive_stacking(): void {
		$tables     = $this->asset( 'ran-booster/40-tables-and-pills.css' );
		$responsive = $this->asset( 'ran-booster/80-responsive.css' );

		self::assertMatchesRegularExpression(
			'/@media screen and \(min-width: 1101px\)\s*\{\s*\.ran-booster-admin\s+\.ran-booster-repository-record__summary:has\(\s*\.ran-booster-repository-record__packages-column\s*\)\s*\{[^}]*grid-template-columns:/s',
			$tables
		);
		self::assertStringContainsString( 'grid-template-columns: minmax(0, 1fr) auto;', $responsive );
		self::assertStringContainsString( 'grid-template-columns: minmax(0, 1fr);', $responsive );
	}

	public function test_repository_branch_check_notice_sits_flush_beside_the_action(): void {
		$settings = $this->asset( 'ran-booster/65-package-settings.css' );

		self::assertStringContainsString(
			".ran-booster-readiness-actions > .notice {\n\tflex-basis: 100%;\n\tmargin: 0;",
			$settings
		);
	}

	public function test_repository_status_markers_keep_the_shared_checklist_footprint(): void {
		$foundations        = $this->asset( 'ran-booster/00-foundations.css' );
		$primitives         = $this->asset( 'ran-booster/25-admin-primitives.css' );
		$package_settings   = $this->asset( 'ran-booster/65-package-settings.css' );
		$webhook_management = $this->asset( 'ran-booster-repository-webhook-management.css' );

		// Legacy ringed glyph tokens and CSS blocks are retired in favour of NoticeIcon SVGs (#1464).
		self::assertStringNotContainsString( '--ran-booster-status-marker-size', $foundations );
		self::assertStringNotContainsString( '--ran-booster-status-marker-border-width', $foundations );
		self::assertStringNotContainsString( '--ran-booster-status-marker-font-size', $foundations );
		self::assertStringNotContainsString( '.ran-booster-readiness-icon', $package_settings );
		self::assertStringNotContainsString( '.ran-booster-readiness-icon', $webhook_management );
		self::assertStringNotContainsString( '> span::after', $webhook_management );
		self::assertStringNotContainsString( 'grid-template-columns: 20px', $package_settings );
		self::assertStringNotContainsString( '.ran-booster-repository-webhook-readiness', $webhook_management );

		// Unified status icon sizing and semantic colour tokens live once in primitives.
		self::assertMatchesRegularExpression(
			'/\.ran-booster-status-icon \{\s*display: block;\s*flex: 0 0 auto;\s*inline-size: var\(--ran-booster-space-20\);\s*block-size: var\(--ran-booster-space-20\);\s*\}/',
			$primitives
		);
		self::assertStringContainsString( ".ran-booster-status-icon.is-success {\n\tcolor: var(--ran-booster-status-ok);", $primitives );
		self::assertStringContainsString( ".ran-booster-status-icon.is-warning,\n.ran-booster-status-icon.is-not-checked {\n\tcolor: var(--ran-booster-status-warning);", $primitives );
		self::assertStringContainsString( ".ran-booster-status-icon.is-error {\n\tcolor: var(--ran-booster-status-error);", $primitives );
		self::assertStringContainsString( ".ran-booster-status-icon.is-info {\n\tcolor: var(--ran-booster-status-pending);", $primitives );
		self::assertStringContainsString( ".ran-booster-status-icon.is-not-applicable {\n\tcolor: var(--ran-booster-text-muted);", $primitives );
		self::assertSame(
			2,
			substr_count( $package_settings, 'grid-template-columns:' . "\n\t\t" . 'var(--ran-booster-space-20)' )
				+ substr_count( $package_settings, 'grid-template-columns: var(--ran-booster-space-20)' )
		);

		// Removed legacy step-list grid, inactive lifecycle, and orphaned publishing/release CSS rules stay absent.
		self::assertStringNotContainsString( 'auto-fit', $webhook_management );
		self::assertStringNotContainsString( '--ran-booster-step-min-inline-size', $webhook_management );
		self::assertStringNotContainsString( '.ran-booster-webhook-steps', $webhook_management );
		self::assertStringNotContainsString( '.ran-booster-webhook-step', $webhook_management );
		self::assertStringNotContainsString( '.ran-booster-webhook-step', $primitives );
		self::assertStringNotContainsString( '.ran-booster-repository-webhook-lifecycle', $webhook_management );
		self::assertStringNotContainsString( '.ran-booster-repository-release-section', $webhook_management );
		self::assertStringNotContainsString( '.ran-booster-repository-release-section', $primitives );
		self::assertStringNotContainsString( '.ran-booster-repository-release-readiness__body', $webhook_management );
		self::assertMatchesRegularExpression( '/\.ran-booster-repository-webhook-section\s*>\s*\.ran-wp-ui-card\s*\.ran-booster-settings-section__body\s*\{\s*container-type: inline-size;/', $webhook_management );
		// Push-to-Deploy card heading keeps the heading gap between title and badge; orphaned publishing row/subheading/tier/strapline rules stay absent.
		self::assertMatchesRegularExpression( '/\.ran-booster-repository-publishing__heading\s*\{[^}]*display: flex;[^}]*gap: var\(--ran-booster-space-8\);/', $webhook_management );
		self::assertStringNotContainsString( 'ran-booster-repository-publishing__row', $webhook_management );
		self::assertStringNotContainsString( 'ran-booster-repository-publishing__row', $primitives );
		self::assertStringNotContainsString( 'ran-booster-repository-publishing__line', $webhook_management );
		self::assertStringNotContainsString( 'ran-booster-repository-publishing__subheading', $webhook_management );
		self::assertStringNotContainsString( 'ran-booster-repository-publishing__tier', $webhook_management );
		self::assertStringNotContainsString( 'ran-booster-repository-publishing__strapline', $webhook_management );
		// The webhook notices wrapper owns the gap between a notice and the steps below it.
		self::assertMatchesRegularExpression( '/\.ran-booster-repository-webhook-management__notices\s*\{[^}]*margin-block:\s*0 var\(--ran-booster-space-16\)/', $webhook_management );
		// The operation result sits exactly one section gap (16px) under the Webhook group, with no extra margin from the notice itself.
		self::assertMatchesRegularExpression( '/\.ran-booster-repository-webhook-management__result\s*\{[^}]*margin-block:\s*var\(--ran-booster-space-16\) 0;/', $webhook_management );
		self::assertMatchesRegularExpression( '/\.ran-booster-repository-webhook-management__result \.notice\s*\{\s*margin:\s*0;/', $webhook_management );
		// Repository disclosures use the standard disclosure border; no nested-panel reset or orphaned release section rules remain.
		$provider_cards = $this->asset( 'ran-booster/30-provider-cards.css' );
		foreach ( array( 'repository-webhook-setup', 'repository-release-readiness', 'repository-release-automation', 'repository-release-section', 'repository-detail__record' ) as $class ) {
			self::assertStringNotContainsString( '.ran-booster-' . $class, $provider_cards, $class );
		}
		// Packages table badges (Updates and WordPress state) stay single-line and collapse to text width in wide and stacked-card modes.
		self::assertMatchesRegularExpression(
			'/\.ran-booster-data-table\.ran-booster-repository-detail__packages\s+\[data-ran-booster-badge\]:not\(\[hidden\]\) \{\s*inline-size: fit-content;\s*white-space: nowrap;/',
			$provider_cards
		);
		self::assertMatchesRegularExpression(
			'/@container \(max-width: 40rem\) \{[\s\S]*\.ran-booster-data-table\.ran-booster-repository-detail__packages\s+td \{[^}]*align-items: start;[\s\S]*\.ran-booster-data-table\.ran-booster-repository-detail__packages\s+td:not\(:first-child\)\s+> \* \{\s*grid-column: 2;\s*justify-self: start;\s*\}/',
			$provider_cards
		);
		self::assertMatchesRegularExpression(
			'/\.ran-booster-admin \.ran-booster-data-table > tbody > tr > \[data-label\] \{[^}]*align-items: start;/',
			$this->asset( 'ran-booster/80-responsive.css' )
		);
	}

	public function test_repository_webhook_setup_keeps_its_form_full_width(): void {
		$webhook_management = $this->asset( 'ran-booster-repository-webhook-management.css' );
		$controls           = $this->source( 'RAN/Admin/WebhookManagement/RepositoryWebhookManagementControls.php' );

		self::assertStringNotContainsString( 'data-ran-booster-ui-disclosure="repository-webhook-setup"', $controls );
		self::assertStringNotContainsString( 'ran-booster-readiness-panel', $controls );
		self::assertStringNotContainsString( 'ran-booster-repository-webhook-management__manage-link', $webhook_management );
		self::assertStringContainsString( 'ran-booster-settings-section__body--footed', $controls );

		self::assertMatchesRegularExpression(
			'/\.ran-booster-repository-webhook-management\s+\.ran-booster-repository-webhook-management__layout \{\s*display: block;\s*padding: 0;\s*border-block-start: 0;\s*\}/',
			$webhook_management
		);
		self::assertMatchesRegularExpression(
			'/\.ran-booster-repository-webhook-management\s+\.ran-booster-repository-webhook-management__form \{\s*display: grid;\s*grid-template-columns: minmax\(0, 1fr\);\s*gap: var\(--ran-booster-space-20\);\s*padding: 0;\s*\}/',
			$webhook_management
		);
		self::assertStringNotContainsString( 'Sets up this repository', $controls );
		// An empty error slot is a grid item and must not add a gap above the first field.
		self::assertMatchesRegularExpression( '/> #repository-webhook-management-error:empty \{\s*display: none;/', $webhook_management );
		self::assertStringContainsString( 'id="repository-webhook-management-error"', $this->source( 'RAN/Admin/WebhookManagement/views/panel.php' ) );
		// The select fills the row beside its button; help text spans the body; label, control and help sit on the 8px token.
		self::assertMatchesRegularExpression( '/__select-action\s+select \{\s*flex: 1 1 0;\s*min-inline-size: 0;\s*inline-size: auto;\s*max-inline-size: none;/', $webhook_management );
		self::assertMatchesRegularExpression( '/__select-action\s+\.ran-wp-ui-button \{\s*flex: 0 0 auto;\s*white-space: nowrap;/', $webhook_management );
		self::assertMatchesRegularExpression( '/__field\s+\.description \{\s*display: block;\s*max-inline-size: none;\s*margin-block: var\(--ran-booster-space-8\) 0;/', $webhook_management );
		// The management field labels use the shared label rule and gap; only the Webhook group paragraph restates the label look.
		self::assertDoesNotMatchRegularExpression( '/[^p]\.ran-booster-public-lookup-profile__label \{[^}]*(margin-block-end|font-weight)/', $webhook_management );
		self::assertMatchesRegularExpression( '/\.ran-booster-repository-webhook-management\s+p\.ran-booster-public-lookup-profile__label \{\s*margin-block-start: 0;\s*color: var\(--ran-booster-text\);\s*font-weight: 600;\s*\}/', $webhook_management );
		$edit_label = $this->asset( 'ran-booster/65-package-settings.css' );
		self::assertMatchesRegularExpression( '/\.ran-booster-settings-field > label,[^{]*\{[^}]*color: var\(--ran-booster-text\);/', $edit_label );
		// Every shared public-lookup-profile override is scoped under the management root.
		preg_match_all( '/[^{}]*public-lookup-profile[^{}]*\{/', $webhook_management, $selectors );
		self::assertNotEmpty( $selectors[0] );
		foreach ( $selectors[0] as $selector ) {
			self::assertStringContainsString( '.ran-booster-repository-webhook-management', $selector );
		}
		// The other screen's shared rules are untouched and unaware of the management screen.
		$cards = $this->asset( 'ran-booster/30-provider-cards.css' );
		self::assertStringNotContainsString( 'repository-webhook-management', $cards );
		self::assertStringContainsString( ".ran-booster-public-lookup-profile__label {\n\tdisplay: block;\n\tmargin-block-end: var(--ran-booster-field-label-gap);", $cards );
		self::assertStringContainsString( ".ran-booster-public-lookup-profile__form,\n.ran-booster-admin .ran-booster-public-lookup-profile__guidance {\n\tmin-inline-size: 0;\n\tpadding-block: var(--ran-booster-space-16);\n\tpadding-inline: var(--ran-booster-space-20);", $cards );
		self::assertStringContainsString( ".ran-booster-public-lookup-profile__layout {\n\tdisplay: grid;\n\tgrid-template-columns: minmax(0, 1fr) minmax(280px, 0.8fr);", $cards );
		self::assertStringNotContainsString( 'repository-webhook-management', $this->asset( 'ran-booster/80-responsive.css' ) );
		self::assertStringNotContainsString( 'ran-booster-public-lookup-profile__guidance', $webhook_management );
		self::assertStringNotContainsString(
			'.ran-booster-public-lookup-profile__layout {\n\tgrid-template-columns: minmax(0, 1fr);',
			$webhook_management
		);
	}

	public function test_credential_table_shapes_own_their_desktop_column_widths(): void {
		$css        = $this->asset( 'ran-booster.css' );
		$view       = $this->view( 'provider/credentials.php' ) . $this->view( 'provider/signing-secrets.php' );
		$modals     = $this->view( 'provider/modals.php' );
		$renderer   = $this->source( 'RAN/Admin/Component/ProviderManagementTableRenderer.php' );
		$dashboard  = $this->source( 'RAN/Dashboard.php' );
		$projection = $this->source( 'RAN/Admin/ProviderProfileListPresenter.php' );

		self::assertStringContainsString( 'ProviderManagementTableRenderer', $dashboard );
		self::assertStringContainsString( 'ran-booster-provider-management-table--<?php echo esc_attr( $type ); ?>', $renderer );
		self::assertStringContainsString( "public const ACCESS  = 'access';", $renderer );
		self::assertStringContainsString( "public const WEBHOOK = 'webhook';", $renderer );
		self::assertStringContainsString( 'data-credential-delete-modal', $modals );
		self::assertStringContainsString( "data-delete-credential-confirm><?php esc_html_e( 'Delete', 'ran-booster' ); ?></button>", $modals );
		self::assertStringContainsString( 'data-delete-credential-packages', $modals );
		self::assertStringContainsString( 'ran-booster-delete-credential-package-link', $view );
		self::assertStringContainsString( 'ran_booster[expires_on]', $modals );
		self::assertStringContainsString( "profile['expiry_status']['badge_label']", $projection );
		self::assertStringContainsString( 'ButtonClasses::for( \'danger\', \'solid\' ) . \' ran-booster-open-delete-credential-modal\' ); ?>"', $view );
		self::assertStringContainsString( 'ButtonClasses::for( \'danger\', \'solid\' ) ); ?>" data-confirm="<?php echo esc_attr( $profile[\'delete_confirmation\'] ); ?>"', $view );
		self::assertStringContainsString( 'data-confirm-title="<?php echo esc_attr( (string) ( $profile[\'delete_confirmation_title\'] ?? __( \'Delete webhook secret\', \'ran-booster\' ) ) ); ?>"', $view );
		self::assertStringContainsString( 'data-confirm-action="<?php echo esc_attr( (string) ( $profile[\'delete_confirmation_action\'] ?? __( \'Delete\', \'ran-booster\' ) ) ); ?>"', $view );
		self::assertStringContainsString( 'data-confirm-intent="irreversible"', $view );
		self::assertStringNotContainsString( 'Before deleting a credential', $modals );
		self::assertMatchesRegularExpression( '/:is\(\.ran-booster-admin, \.ran-booster-ui-dialog-portal\)\s+\.ran-booster-delete-credential-package-list \{/', $css );
		self::assertStringContainsString( 'max-block-size: 160px;', $css );
		self::assertStringContainsString( 'overflow-y: auto;', $css );
		// Retired provider-page classes with no rendered consumer keep no rules.
		foreach ( array( 'ran-booster-credential-row__label', 'ran-booster-provider-empty-state', 'ran-booster-provider-management__back' ) as $retired ) {
			self::assertStringNotContainsString( $retired, $css );
		}
		self::assertStringContainsString( '.ran-booster-provider-management-table--access', $css );
		self::assertStringContainsString( '.ran-booster-provider-management-table--webhook', $css );
		// The provider tables use the shared data-table frame; the retired
		// credential-table class keeps no rules of its own.
		self::assertStringNotContainsString( 'ran-booster-credential-table', $css );
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-admin \\.ran-booster-actions \\{[\\s\\S]+flex-wrap: nowrap;[\\s\\S]+justify-content: flex-end;[\\s\\S]+white-space: nowrap;/',
			$css
		);
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-data-table\\.ran-booster-provider-management-table \\{\\s+table-layout: auto;\\s+\\}/',
			$css
		);
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-provider-management-table--access\\s+> :is\\(thead, tbody\\)\\s+> tr\\s+> :is\\(th, td\\):nth-child\\(4\\),\\s+\\.ran-booster-admin\\s+\\.ran-booster-provider-management-table--webhook\\s+> :is\\(thead, tbody\\)\\s+> tr\\s+> :is\\(th, td\\):nth-child\\(3\\) \\{\\s+min-inline-size: 11rem;\\s+\\}/',
			$css
		);
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-admin \\.ran-booster-usage-disclosure \\{[\\s\\S]+border: 0;\\s+background: transparent;\\s+\\}/',
			$css
		);
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-admin \\.ran-booster-usage-disclosure > summary::after \\{[\\s\\S]+mask: url\\("data:image\\/svg\\+xml/',
			$css
		);
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-admin \\.ran-booster-usage-disclosure\\[open\\] > summary \\{[\\s\\S]+border-block-end: 1px solid var\\(--ran-booster-divider\\);\\s+\\}/',
			$css
		);
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-admin \\.ran-booster-usage-disclosure__list \\{[\\s\\S]+gap: var\\(--ran-booster-space-6\\);[\\s\\S]+border: 0;\\s+background: transparent;\\s+list-style: none;\\s+\\}/',
			$css
		);
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-provider-management-table\\s+> tbody\\s+> tr\\s+> td:first-child\\s+\\.ran-booster-provider-management-table__config-id \\{\\s+overflow-wrap: anywhere;\\s+\\}/',
			$css
		);
		self::assertDoesNotMatchRegularExpression(
			'/:is\\(\\.description, \\.ran-booster-provider-management-table__config-id\\)/',
			$css
		);
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-provider-management-table--access\\s+> tbody\\s+> tr\\s+> td:nth-child\\(5\\),\\s+\\.ran-booster-admin\\s+\\.ran-booster-provider-management-table\\s+\\[data-ran-booster-badge\\] \\{\\s+white-space: nowrap;\\s+\\}/',
			$css
		);
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-admin \\.ran-booster-usage-list__locator \\{\\s+overflow-wrap: normal;\\s+word-break: normal;\\s+\\}/',
			$css
		);
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-admin \\.ran-booster-usage-list__locator-part \\{\\s+white-space: nowrap;\\s+\\}/',
			$css
		);
		foreach (
			array(
				'ran-booster-credential-usage__count',
				'ran-booster-credential-usage__toggle',
				'ran-booster-credential-usage__panel',
				'ran-booster-credential-usage__full-list',
			) as $retired_usage_class
		) {
			self::assertStringNotContainsString( $retired_usage_class, $css );
		}
		$js_files = glob( dirname( __DIR__, 2 ) . '/assets/*.js' );
		self::assertIsArray( $js_files );
		self::assertNotEmpty( $js_files );
		foreach ( $js_files as $js_file ) {
			$js_source = $this->raw_asset( basename( $js_file ) );
			foreach (
				array(
					'initCredentialUsageToggles',
					'credential-usage-toggle',
					'credential-usage-panel',
				) as $retired_usage_js
			) {
				self::assertStringNotContainsString( $retired_usage_js, $js_source, basename( $js_file ) );
			}
		}
		self::assertStringContainsString( 'inline-size: auto !important;', $css );
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-admin \\.ran-booster-data-table > thead > tr > th \\{\\s+border-block-end: 1px solid var\\(--ran-booster-border\\);\\s+background: transparent;\\s+color: var\\(--ran-booster-text\\);\\s+font-size: var\\(--ran-booster-font-size-md\\);\\s+font-weight: 600;\\s+text-align: start;\\s+\\}/',
			$css
		);
		self::assertDoesNotMatchRegularExpression( '/provider-management-table\\s+> thead\\s+> tr\\s+> th \\{\\s+(?:background|font-weight):/', $css );
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-admin \\.ran-booster-data-table > tbody > tr > th \\{\\s+font-weight: inherit;\\s+text-align: start;\\s+\\}/',
			$css
		);
		// Provider records centre their cells like the Activity table; the
		// shared rows default stays top-aligned for other tables.
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-data-table\\.ran-booster-provider-management-table\\s+> tbody\\s+> tr\\s+> td \\{\\s+overflow-wrap: break-word;\\s+vertical-align: middle;\\s+\\}/',
			$css
		);
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-admin \\.ran-booster-data-table th,\\s+\\.ran-booster-admin \\.ran-booster-data-table td \\{[^}]+vertical-align: top;/',
			$css
		);
		// Provider records are row groups: the shared grouped-table primitive owns
		// the stripe and divider, and a hidden result row stays hidden in the stacked layout.
		$grouped_table = '\.ran-booster-data-table:is\(\s*\.ran-booster-provider-management-table,\s*\.ran-booster-attempt-list,\s*\.ran-booster-portability__table\s*\)';
		foreach (
			array(
				'/' . $grouped_table . '\s+> tbody \{\s+border-block-end: 1px solid var\(--ran-booster-divider\);\s+\}/',
				'/' . $grouped_table . '\s+> tbody:last-child \{\s+border-block-end: 0;\s+\}/',
				'/' . $grouped_table . '\s+> tbody\s+\+ tbody\s+> tr:first-child\s+> \* \{\s+border-block-start: 0;\s+\}/',
				'/' . $grouped_table . '\s+> tbody:nth-of-type\(odd\)\s+> tr\s+> \* \{\s+background: var\(--ran-booster-surface-subtle\);\s+\}/',
				'/' . $grouped_table . '\s+> tbody:nth-of-type\(even\)\s+> tr\s+> \* \{\s+background: transparent;\s+\}/',
				'/\\.ran-booster-admin \\.ran-booster-provider-management-table__result\\[hidden\\] \\{\\s+display: none;\\s+\\}/',
				'/> \\.ran-booster-provider-management-table__result-cell \\{\\s+padding-block: 0 var\\(--ran-booster-space-12\\);\\s+\\}/',
			) as $record_rule
		) {
			self::assertMatchesRegularExpression( $record_rule, $css );
		}
		// Grouped row-per-record tables restart the stripe in every group.
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-data-table--rows\\s+> tbody:nth-of-type\\(even\\)\\s+> tr:nth-child\\(even\\)\\s+> \\* \\{\\s+background: transparent;\\s+\\}/',
			$css
		);
		foreach ( array( 'ran-booster-provider-management__header', 'ran-booster-provider-list-controls' ) as $flat_class ) {
			self::assertSame( 1, preg_match( '/\\.' . preg_quote( $flat_class, '/' ) . ' \\{([^}]+)\\}/', $css, $flat_rule ) );
			$flat_body = $flat_rule[1] ?? '';
			self::assertNotSame( '', $flat_body );
			self::assertStringNotContainsString( 'background:', $flat_body );
			self::assertStringNotContainsString( 'border:', $flat_body );
			self::assertStringNotContainsString( 'padding:', $flat_body );
		}
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-provider-list-controls \\{[\\s\\S]+flex-wrap: wrap;/',
			$css
		);
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-provider-table-navigation \\{[^}]+flex-wrap: wrap;[^}]+padding-inline: var\\(--ran-booster-space-(?:20|24)\\);/',
			$css
		);
		// The real table persists down to the 782px shared mobile breakpoint, not the old 1100px one.
		$responsive = $this->asset( 'ran-booster/80-responsive.css' );
		self::assertDoesNotMatchRegularExpression(
			'/@media screen and \\(max-width: (?:1100|960|900)px\\) \\{(?:(?!\\n\\}\\n)[\\s\\S])*provider-management-table\\s+> tbody\\s+> tr \\{/',
			$responsive
		);
		if ( 1 !== preg_match( '/@media screen and \\(max-width: 1100px\\) \\{\\n((?:(?!\\n\\}\\n)[\\s\\S])*)\\n\\}\\n/', $responsive, $narrow ) ) {
			self::fail( 'The provider tables need their 1100px narrow-table rules.' );
		}
		foreach (
			array(
				'/padding-inline: var\\(--ran-booster-space-8\\);\\s+overflow-wrap: break-word;/',
				'/provider-management-table--access\\s+> :is\\(thead, tbody\\)\\s+> tr\\s+> :is\\(th, td\\):nth-child\\(4\\),\\s+\\.ran-booster-admin\\s+\\.ran-booster-provider-management-table--webhook\\s+> :is\\(thead, tbody\\)\\s+> tr\\s+> :is\\(th, td\\):nth-child\\(3\\) \\{\\s+min-inline-size: 8rem;\\s+\\}/',
				'/\\.ran-booster-provider-management-table__actions\\s+> \\.ran-booster-actions \\{\\s+display: grid;\\s+grid-template-columns: max-content;\\s+justify-content: end;\\s+gap: var\\(--ran-booster-space-8\\);\\s+\\}/',
			) as $narrow_rule
		) {
			self::assertMatchesRegularExpression( $narrow_rule, $narrow[1] );
		}
		self::assertStringNotContainsString( 'overflow-wrap: anywhere', $narrow[1] );
		self::assertStringNotContainsString( '[data-ran-booster-badge]', $narrow[1] );
		// Stacked records come from the shared data-table rules at 782px; the
		// provider tables keep only the actions cell out of the label grid and
		// let each record group own its single divider.
		self::assertDoesNotMatchRegularExpression( '/provider-management-table\\s+> thead \\{/', $responsive );
		if ( 1 !== preg_match( '/@media screen and \\(max-width: 782px\\) \\{\\n((?:(?!\\n\\}\\n)[\\s\\S])*)\\n\\}\\n/', $responsive, $stacked ) ) {
			self::fail( 'The provider tables need their 782px stacking rules.' );
		}
		foreach (
			array(
				'/' . $grouped_table . '\s+> tbody\s+\+ tbody \{\s+border-block-start: 0;\s+\}/',
				'/' . $grouped_table . '\s+> tbody\s+> tr \{\s+border-block-end: 0;\s+\}/',
				'/\\.ran-booster-data-table\\s+\\.ran-booster-provider-management-table__result-cell \\{\\s+display: flow-root;\\s+\\}/',
			) as $stacked_rule
		) {
			self::assertMatchesRegularExpression( $stacked_rule, $stacked[1] );
		}
		self::assertDoesNotMatchRegularExpression( '/provider-management-table[\\s\\S]{0,80}td\\[data-label\\]/', $responsive );
		self::assertMatchesRegularExpression(
			'/@media screen and \\(max-width: 782px\\) \\{[\\s\\S]+\\.ran-booster-data-table\\.ran-booster-provider-management-table\\s+> tbody\\s+> tr\\s+> \\.ran-booster-provider-management-table__actions \\{\\s+display: block;\\s+\\}[\\s\\S]+__actions::before \\{\\s+content: none;\\s+\\}[\\s\\S]+\\.ran-booster-provider-management-table__actions\\s+> \\.ran-booster-actions \\{\\s+display: flex;\\s+flex-wrap: wrap;\\s+justify-content: flex-start;\\s+white-space: normal;\\s+\\}/',
			$responsive
		);
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-admin \\.ran-booster-data-table > tbody > tr > \\*,\\s+\\.ran-booster-admin \\.ran-booster-data-table--rows > tbody > tr \\+ tr > \\* \\{\\s+border: 0;\\s+\\}/',
			$responsive
		);
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-admin \\.ran-booster-data-table > tbody > tr > \\[data-label\\] > \\* \\{\\s+grid-column: 2;\\s+justify-self: start;\\s+min-inline-size: 0;\\s+max-inline-size: 100%;\\s+\\}/',
			$responsive
		);
		self::assertStringNotContainsString( 'padding: var(--ran-booster-space-14) var(--ran-booster-space-16);', $responsive );
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-data-table\\s+> tbody\\s+> tr\\s+> \\[data-label\\]::before \\{/',
			$css
		);
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-webhook-url input \\{\\s+min-inline-size: 0;\\s+inline-size: 100%;\\s+max-inline-size: 100%;/',
			$css
		);
		self::assertStringNotContainsString( '.ran-booster-credential-table td.ran-booster-actions {', $css );
		self::assertStringNotContainsString( '.ran-booster-credential-table thead', $css );
		self::assertStringNotContainsString( 'ran-booster-package-row__content', $css );
		self::assertStringNotContainsString( 'ran-booster-package-row__secondary', $css );
		self::assertMatchesRegularExpression(
			'/@media screen and \\(max-width: 782px\\)[\\s\\S]+\\.ran-booster-provider\\s+:is\\(\\.button, \\.ran-wp-ui-button\\):not\\(:where\\(\\.screen-reader-text\\)\\) \\{\\s+inline-size: auto;\\s+align-self: flex-start;\\s+text-align: center;\\s+\\}/',
			$css
		);
		self::assertMatchesRegularExpression(
			'/@media screen and \\(max-width: 782px\\)[\\s\\S]+\\.ran-booster-provider-list-controls select \\{\\s+flex: 0 1 auto;\\s+inline-size: 100%;\\s+max-inline-size: none;/',
			$css
		);
		self::assertDoesNotMatchRegularExpression(
			'/@media screen and \\(max-width: 480px\\)[\\s\\S]+\\.ran-booster-provider-management__header > \\.button \\{\\s+align-self: stretch;\\s+inline-size: 100%;/',
			$css
		);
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

	public function test_provider_management_header_centres_its_action_on_the_heading_block(): void {
		$primitives = $this->asset( 'ran-booster/25-admin-primitives.css' );
		$provider   = $this->asset( 'ran-booster/30-provider-cards.css' );
		$responsive = $this->asset( 'ran-booster/80-responsive.css' );

		// The provider header centres its action on the title and description together.
		if ( 1 !== preg_match( '/\.ran-booster-admin \.ran-booster-provider-management__header \{[^}]*\}/', $provider, $header ) ) {
			self::fail( 'The provider management header rule is missing.' );
		}
		self::assertStringContainsString( 'align-items: center;', $header[0] );
		self::assertStringNotContainsString( 'align-items: flex-start;', $header[0] );
		self::assertStringContainsString( 'justify-content: space-between;', $header[0] );
		self::assertStringContainsString( 'margin-block-end: var(--ran-booster-card-gap);', $header[0] );

		// The wrap at 1100px stays; the stacked layout at 782px start-aligns the action.
		self::assertMatchesRegularExpression( '/@media screen and \(max-width: 1100px\) \{\s+\.ran-booster-admin \.ran-booster-provider-management__header \{\s+flex-wrap: wrap;/', $responsive );
		self::assertMatchesRegularExpression( '/@media screen and \(max-width: 782px\) \{[\s\S]+?\.ran-booster-provider-management__header,[\s\S]+?\{\s+align-items: stretch;\s+flex-direction: column;/', $responsive );
		self::assertMatchesRegularExpression( '/:is\([^)]*\.ran-booster-provider-management__header[^)]*\) \{\s+align-items: flex-start;\s+\}/', $responsive );

		// The centring is scoped to the provider header; the shared action row is unchanged.
		if ( 1 !== preg_match( '/\.ran-booster-admin \.ran-booster-action-row \{[^}]*\}/', $primitives, $action_row ) ) {
			self::fail( 'The shared action row rule is missing.' );
		}
		self::assertMatchesRegularExpression( '/display: flex;\s+align-items: center;\s+flex-wrap: wrap;\s+gap: var\(--ran-booster-space-8\);/', $action_row[0] );
	}

	public function test_documentation_chapters_outrank_their_disclosures_and_articles(): void {
		$documentation = $this->asset( 'ran-booster-documentation.css' );

		if ( 1 !== preg_match( '/\.ran-booster-documentation__chapter > h3 \{([^}]*)\}/', $documentation, $m ) ) {
			self::fail( 'The Documentation chapter heading rule is missing.' );
		}
		self::assertStringContainsString( 'font-size: var(--ran-booster-font-size-lg);', $m[1] );
		self::assertStringContainsString( 'font-weight: var(--ran-booster-font-weight-semibold);', $m[1] );
		if ( 1 !== preg_match( '/\.ran-booster-documentation__section\.ran-booster-disclosure\s+> summary \{([^}]*)\}/', $documentation, $m ) ) {
			self::fail( 'The Documentation disclosure fallback summary rule is missing.' );
		}
		// The fallback matches the compact public header: 13px at medium weight.
		self::assertStringContainsString( 'font-size: var(--ran-booster-font-size-md);', $m[1] );
		self::assertStringContainsString( 'font-weight: var(--ran-booster-font-weight-medium);', $m[1] );
		if ( 1 !== preg_match( '/\.ran-booster-documentation__content :is\(h3, h4\) \{([^}]*)\}/', $documentation, $m ) ) {
			self::fail( 'The Documentation article heading rule is missing.' );
		}
		self::assertStringContainsString( 'font-size: var(--ran-booster-font-size-md);', $m[1] );
		self::assertStringNotContainsString( 'text-transform', $documentation );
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
			'/@media print \{[\s\S]+\[data-ran-booster-card="documentation"\]\s+\.ran-booster-card__surface \{\s+border: 0;\s+box-shadow: none;\s+background: transparent;/',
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

	public function test_mobile_release_channel_switch_meets_24px_target_size_without_affecting_desktop_or_general_switches(): void {
		$settings = $this->asset( 'ran-booster/65-package-settings.css' );

		self::assertMatchesRegularExpression(
			'/@media screen and \(max-width: 782px\) \{\s*\.ran-booster-admin\s+\.ran-booster-release-track-control\s+\[data-ran-booster-ui-switch="release-channel"\]\s*\{[^}]*--wpds-dimension-size-2xs:\s*var\(--ran-booster-space-24\);/',
			$settings
		);
		self::assertMatchesRegularExpression(
			'/@media screen and \(max-width: 782px\) \{[\s\S]*?\.ran-booster-admin\s+\.ran-booster-release-track-control\s+\[data-ran-booster-ui-switch="release-channel"\]\s*>\s*\[data-ran-booster-ui-switch-mount\]\s+button\[role="switch"\]::before\s*\{\s*inset-block:\s*calc\(-4px - var\(--ran-booster-switch-border-width\)\);\s*\}/',
			$settings
		);
		self::assertMatchesRegularExpression(
			'/@media screen and \(max-width: 782px\) and \(pointer: coarse\) \{\s*\.ran-booster-admin\s+\.ran-booster-release-track-control\s+\[data-ran-booster-ui-switch="release-channel"\]\s*>\s*\[data-ran-booster-ui-switch-mount\]\s+button\[role="switch"\]::before\s*\{\s*inset-block:\s*calc\(-10px - var\(--ran-booster-switch-border-width\)\);\s*\}/',
			$settings
		);
	}
}
