<?php
/**
 * Contract tests for admin package lists, installation forms, operations, source tabs, bulk controls, HTMX, and deployment activity.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

final class AdminAssetPackageAndActivityContractTest extends AdminAssetContractTestCase {

	public function test_a_link_in_a_package_row_status_line_keeps_its_underline(): void {
		// WordPress core removes underlines from links in .widefat tables, which the package list is.
		self::assertMatchesRegularExpression( '/\n\.ran-booster-admin \.ran-booster-package-row__status-line a \{\s*text-decoration: underline;\s*\}/', $this->asset( 'ran-booster/60-packages.css' ) );
	}

	public function test_package_page_identity_uses_shared_roles_without_framing_installation_forms(): void {
		foreach ( array( 'packages/index.php', 'packages/create.php', 'packages/edit.php', 'packages/recovery.php' ) as $path ) {
			$view = $this->view( $path );
			self::assertStringContainsString( 'ran-booster-page-heading__title', $view, $path );
			self::assertStringNotContainsString( 'ran-booster-page-shell', $view, $path );
			if ( ! in_array( $path, array( 'packages/create.php', 'packages/edit.php' ), true ) ) {
				self::assertStringContainsString( 'ran-booster-page-heading__description', $view, $path );
			}
		}
	}

	public function test_managed_package_bulk_controls_use_an_external_form_and_accessible_selection_contract(): void {
		$css    = $this->asset( 'ran-booster.css' );
		$script = $this->asset( 'ran-booster-packages.js' );
		$view   = $this->view( 'packages/index.php' );

		self::assertStringContainsString( 'data-ran-booster-bulk-form', $view );
		self::assertStringContainsString( 'name="ran_booster[identifiers][]"', $view );
		self::assertStringContainsString( 'form="<?php echo esc_attr( $bulk_form_id ); ?>"', $view );
		self::assertStringContainsString( 'data-ran-booster-select-all', $view );
		self::assertStringContainsString( 'data-ran-booster-selection-status', $view );
		self::assertStringContainsString( 'aria-live="polite"', $view );
		self::assertStringContainsString( 'class="screen-reader-text"', $view );
		self::assertStringNotContainsString( 'disabled( ! $bulkEligible )', $view );
		self::assertStringNotContainsString( '$bulkEligible =', $view );
		self::assertStringContainsString( '> .check-column,', $css );
		self::assertStringContainsString( 'inline-size: 40px;', $css );
		self::assertStringNotContainsString( '$policy_disabled ? \'inactive\' : \'active\'', $view );
		self::assertStringNotContainsString( '.ran-booster-package-row:nth-child(odd)', $css );
		self::assertStringContainsString( 'initBulkPackageControls();', $script );
		self::assertStringContainsString( 'initPackageUpdateProgress();', $script );
		self::assertStringContainsString( 'data-ran-booster-update-summary', $script );
		self::assertStringContainsString( '@keyframes ran-booster-update-stripes', $css );
		self::assertStringNotContainsString( 'min-inline-size: 136px;', $css );
		self::assertStringContainsString( 'ran-booster-update-is-active::before', $css );
		self::assertStringContainsString( ':is(.ran-booster-admin, .ran-booster-ui-dialog-portal)', $css );
		self::assertStringContainsString(
			'var(--ran-booster-progress-stripe) 8px',
			$css
		);
		self::assertStringContainsString(
			'transparent 16px',
			$css
		);
		self::assertStringContainsString(
			'color-mix(',
			$css
		);
		self::assertStringContainsString(
			'.ran-wp-ui-button.ran-booster-update-is-active:is(',
			$css
		);
		self::assertMatchesRegularExpression( '/\.ran-booster-portability__progress-button[\s\S]*\.ran-booster-update-is-active::before/', $css );
		self::assertStringContainsString( '[data-portability-preview-label]', $css );
		self::assertStringContainsString( '[data-portability-apply-label]', $css );
		self::assertStringContainsString( 'grid-template-areas: "label";', $css );
		self::assertStringContainsString( 'grid-area: label;', $css );
		self::assertStringContainsString( 'content: attr(data-busy-label);', $css );
		self::assertStringContainsString( 'visibility: hidden;', $css );
		self::assertStringContainsString( '.ran-booster-portability__progress-button.ran-booster-update-is-active::after', $css );
		self::assertStringContainsString( 'content: attr(data-idle-label);', $css );
		self::assertStringNotContainsString( ".ran-booster-portability__progress-button {\n\tmin-inline-size:", $css );
		self::assertStringNotContainsString( ".prop('disabled', true)", $script );
		self::assertStringContainsString( 'selectAll.indeterminate', $script );
		self::assertStringNotContainsString( "form.setAttribute('aria-busy', 'true');", $script );
	}

	public function test_package_mutations_share_the_core_htmx_feedback_contract(): void {
		$index       = $this->view( 'packages/index.php' );
		$reinstall   = $this->view( 'packages/reinstall.php' );
		$danger_zone = $this->view( 'packages/danger-zone.php' );
		$notices     = $this->view( 'notices.php' );
		$renderer    = $this->source( 'RAN/Admin/Component/AdminActionRenderer.php' );
		$feedback    = $this->asset( 'ran-booster-enhanced-mutations.js' );
		$packages    = $this->asset( 'ran-booster-packages.js' );

		foreach ( array( $index, $reinstall, $danger_zone, $renderer ) as $markup ) {
			self::assertStringContainsString( 'data-ran-booster-package-mutation', $markup );
		}
		self::assertStringContainsString( 'data-ran-booster-enhanced-mutation', $renderer );
		self::assertStringContainsString( 'hx-target="#wpbody-content"', $renderer );
		self::assertStringContainsString( 'hx-select="#wpbody-content"', $renderer );
		self::assertStringContainsString( 'hx-swap="outerHTML show:none"', $renderer );
		self::assertStringContainsString( 'hx-sync="this:drop"', $renderer );
		self::assertStringContainsString( 'action="<?php echo esc_url( $action[\'url\'] ); ?>"', $renderer );
		self::assertStringContainsString( 'hx-post="<?php echo esc_url( wp_make_link_relative( $action[\'url\'] ) ); ?>"', $renderer );
		self::assertStringContainsString( "'data-ran-booster-enhanced-mutation': ''", $packages );
		self::assertStringContainsString( "'hx-target': '#wpbody-content'", $packages );
		self::assertStringContainsString( "'hx-select': '#wpbody-content'", $packages );
		self::assertStringContainsString( "'hx-swap': 'outerHTML show:none'", $packages );
		self::assertStringContainsString( "'hx-sync': 'this:drop'", $packages );

		self::assertStringContainsString( 'data-ran-booster-package-success', $notices );
		self::assertStringContainsString( 'cleanPackageResultUrl()', $feedback );
		self::assertStringContainsString( 'cleanResultUrl()', $feedback );
		self::assertStringContainsString( 'history.replaceState', $this->asset( 'ran-booster-feedback.js' ) );
		self::assertStringNotContainsString( "header( 'HX-Replace-Url:", $this->source( 'RAN/Dashboard.php' ) );
		self::assertStringContainsString( 'captureInteractionState(form, event.detail.xhr)', $feedback );
		self::assertStringContainsString( 'restoreInteractionState()', $feedback );
		self::assertStringContainsString( 'window.scrollTo(0, state.scrollY)', $feedback );
		self::assertStringNotContainsString( 'packageSourceScrollY', $packages );
		self::assertStringContainsString( 'status === 400', $feedback );
		self::assertStringContainsString( "event.detail?.target?.id === 'wpbody-content'", $packages );
	}

	public function test_deployment_activity_uses_co_located_attempt_row_disclosures(): void {
		$css    = $this->asset( 'ran-booster.css' );
		$view   = $this->view( 'attempts/index.php' );
		$detail = $this->view( 'attempts/detail.php' );

		self::assertStringContainsString( 'ran-booster-attempt-table', $view );
		self::assertStringContainsString( 'ran-booster-attempt-list', $view );
		self::assertStringContainsString( 'ran-booster-attempt-row__details', $view );
		self::assertStringContainsString( 'ran-booster-data-table-wrap ran-booster-attempt-table', $view );
		self::assertStringContainsString( 'StatusBadge::for_intent(', $view );
		self::assertStringContainsString( "'class' => 'ran-booster-deployment-state ran-booster-deployment-state--'", $view );
		self::assertStringContainsString( 'data-label="<?php esc_attr_e( \'Time\'', $view );
		self::assertStringContainsString( 'data-label="<?php esc_attr_e( \'Subject\'', $view );
		self::assertStringContainsString( 'data-label="<?php esc_attr_e( \'Source\'', $view );
		self::assertStringContainsString( 'data-label="<?php esc_attr_e( \'Activity\'', $view );
		self::assertStringContainsString( 'data-label="<?php esc_attr_e( \'Outcome\'', $view );
		self::assertStringContainsString( 'ran-booster-activity__details', $view );
		self::assertStringContainsString( 'DeploymentOutcomeMessage::for_code', $view );
		self::assertStringContainsString( 'DeploymentOutcomeMessage::for_code', $detail );
		self::assertStringContainsString( "<summary aria-label=\"<?php echo esc_attr( \$details_label ); ?>\"><?php esc_html_e( 'View details', 'ran-booster' ); ?></summary>", $view );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-attempt-row__details', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-data-table:is\(\s*\.ran-booster-provider-management-table,\s*\.ran-booster-attempt-list,\s*\.ran-booster-portability__table\s*\)\s*> tbody:nth-of-type\(odd\)\s*> tr\s*> \*/', $css );
		self::assertStringContainsString( '--ran-booster-table-cell-padding:', $css );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-data-table-wrap', $css );
		self::assertStringContainsString( '.ran-booster-repository-record__summary', $css );
		self::assertStringContainsString( '.ran-booster-repository-record__identity', $css );
		self::assertStringContainsString( '.ran-booster-repository-record__overview', $css );
		self::assertStringContainsString( '.ran-booster-repository-record__actions', $css );
	}

	/**
	 * The managed package table keeps its native list-table structure and only
	 * gains the shared collection frame: one wrapper around the whole table,
	 * stripes per package rather than per row, and an accent bar instead of a
	 * full-row tint for packages that are active in WordPress.
	 */
	public function test_collection_frame_encloses_toolbar_table_and_footer_with_one_border(): void {
		$css = (string) preg_replace( '/\s+/', ' ', $this->asset( 'ran-booster/40-tables-and-pills.css' ) );

		self::assertMatchesRegularExpression( '/\.ran-booster-admin \.ran-booster-collection \{[^}]*border: 1px solid var\(--wpds-color-stroke-surface-neutral\);[^}]*border-radius: var\(--ran-booster-radius-inset\);[^}]*overflow: clip;/', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-collection > \.ran-booster-collection__toolbar \{[^}]*padding: var\(--ran-booster-space-12\) var\(--ran-booster-space-16\);[^}]*border-block-end: 1px solid var\(--ran-booster-border\);[^}]*background: var\(--ran-booster-surface-subtle\);/', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-admin \.ran-booster-collection > :is\(\.ran-booster-data-table-wrap, \.ran-booster-repository-list\) \{ border: 0; border-radius: 0; \}/', $css );
		self::assertStringNotContainsString( '.ran-booster-admin.ran-booster-admin', $css );
		self::assertStringNotContainsString( 'overflow: hidden', (string) preg_replace( '/.*\.ran-booster-collection \{([^}]*)\}.*/', '$1', $css ) );
		// The clipping frame keeps a focusable table region's ring inside its edge.
		self::assertMatchesRegularExpression( '/\.ran-booster-collection > \.ran-booster-data-table-wrap:focus \{ outline-offset: -2px; \}/', $css );
	}

	public function test_package_table_sits_in_the_shared_collection_frame_and_keeps_its_structure(): void {
		$view       = $this->view( 'packages/index.php' );
		$packages   = $this->asset( 'ran-booster/60-packages.css' );
		$primitives = $this->asset( 'ran-booster/25-admin-primitives.css' );

		if ( 1 !== preg_match( '#<div class="ran-booster-data-table-wrap ran-booster-package-table-wrap">\n(<table class="wp-list-table widefat plugins ran-booster-package-table"[\s\S]*?</table>)\n</div>\n<\?php \} \?>\n</div></div></div>#', $view, $m ) ) {
			self::fail( 'The package table must sit directly inside one shared data-table wrapper that closes with the table.' );
		}
		$table = $m[1];

		self::assertSame( 1, substr_count( $view, 'ran-booster-data-table-wrap' ) );
		self::assertStringContainsString( '<caption class="screen-reader-text">', $table );
		self::assertStringContainsString( '<tbody id="the-list">', $table );
		self::assertStringContainsString( '<th scope="col" class="manage-column column-cb check-column hide-if-no-js">', $table );
		self::assertStringContainsString( '<th scope="row" rowspan="2" class="check-column hide-if-no-js">', $table );
		self::assertStringContainsString( '<td colspan="3" class="ran-booster-package-row__details">', $table );
		self::assertStringContainsString( 'data-ran-booster-select-all', $table );
		self::assertStringContainsString( 'data-ran-booster-package-checkbox', $table );
		self::assertStringNotContainsString( 'ran-booster-data-table ', $table );
		self::assertStringNotContainsString( 'ran-booster-data-table--rows', $table );

		if ( 1 !== preg_match( '#/\* surface-radius:start \*/([\s\S]*?)/\* surface-radius:end \*/#', $primitives, $radius ) ) {
			self::fail( 'The shared surface-radius block is missing.' );
		}
		self::assertStringContainsString( '.ran-booster-data-table-wrap,', $radius[1] );

		self::assertStringContainsString( '.ran-booster-admin .ran-booster-package-table > thead > tr > th {', $packages );
		self::assertMatchesRegularExpression( '/\.ran-booster-package-row--primary:nth-child\(\s+odd of \.ran-booster-package-row--primary\s+\)\s+\+ \.ran-booster-package-row--details\s+> \* \{\s+background: var\(--ran-booster-surface-subtle\);/', $packages );
		self::assertStringNotContainsString( '.ran-booster-package-row--primary:hover', $packages );

		$stylesheets = glob( dirname( __DIR__, 2 ) . '/assets/ran-booster/*.css' );
		if ( false === $stylesheets ) {
			self::fail( 'The Booster stylesheets could not be listed.' );
		}
		$tinted = array();
		foreach ( $stylesheets as $file ) {
			$css = $this->read_path( $file );
			$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
			if ( ! preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $rules as $rule ) {
				if ( str_contains( $rule[1], 'ran-booster-package-row--wordpress-active' ) && 1 === preg_match( '/(?:^|[;\s])background(?:-color)?\s*:/', $rule[2] ) ) {
					$tinted[] = basename( $file ) . ': ' . trim( (string) preg_replace( '/\s+/', ' ', $rule[1] ) );
				}
			}
		}
		self::assertSame( array(), $tinted, 'Active packages keep the package stripe; mark them with the accent bar, not a row tint.' );
	}

	public function test_package_table_has_a_caption_and_page_size_selects_submit_without_inline_handlers(): void {
		$view   = $this->view( 'packages/index.php' );
		$script = $this->asset( 'ran-booster.js' );

		self::assertMatchesRegularExpression( '/<table class="wp-list-table.*\n\s*<caption class="screen-reader-text">/', $view );
		self::assertStringContainsString( 'select[data-ran-booster-auto-submit]', $script );
		self::assertStringContainsString( 'select.form.requestSubmit()', $script );
	}

	/**
	 * Package identity must stay the scan anchor of its row (#759): the details
	 * disclosure header may never be larger than the package name, and must be
	 * lighter. This reads the relationship through the foundation tokens, so a
	 * token change cannot silently invert the hierarchy.
	 */
	public function test_package_row_disclosure_header_never_outranks_the_package_name(): void {
		$foundations = $this->asset( 'ran-booster/00-foundations.css' );
		$packages    = $this->asset( 'ran-booster/60-packages.css' );
		$primitives  = $this->asset( 'ran-booster/25-admin-primitives.css' );

		$scale = array(
			'xl' => 20,
			'lg' => 15,
			'md' => 13,
			'sm' => 12,
		);

		$size = static function ( string $token ) use ( $foundations, $scale ): int {
			if ( 1 !== preg_match( '/' . preg_quote( $token, '/' ) . ':\s*var\(\s*--wpds-typography-font-size-(xl|lg|md|sm)\s*\)/', $foundations, $m ) ) {
				self::fail( $token );
			}

			return $scale[ $m[1] ];
		};

		$weight = static function ( string $token ) use ( $foundations ): int {
			if ( 1 !== preg_match( '/' . preg_quote( $token, '/' ) . ':\s*(?:(\d+)|var\(\s*--wpds-typography-font-weight-emphasis\s*\))/', $foundations, $m ) ) {
				self::fail( $token );
			}

			return isset( $m[1] ) ? (int) $m[1] : 600;
		};

		$declared = static function ( string $css, string $selector_fragment, string $property, string $value_pattern ): string {
			$pattern = '/' . $selector_fragment . '[^{]*\{[^}]*' . $property . ':\s*(' . $value_pattern . ')/s';
			if ( 1 !== preg_match( $pattern, $css, $m ) ) {
				self::fail( $selector_fragment . ' ' . $property );
			}

			return $m[1];
		};

		$name_size_token = $declared( $packages, '\.ran-booster-package-row__title\s', 'font-size', 'var\(--ran-booster-font-size-[a-z]+\)' );
		$name_weight     = $declared( $packages, '\.ran-booster-package-row__name', 'font-weight', 'var\(--ran-booster-font-weight-[a-z]+\)' );
		$head_size_token = $declared( $primitives, '\.ran-booster-admin \.ran-booster-ui-disclosure__header > \[role="button"\]', 'font-size', 'var\(--ran-booster-font-size-[a-z]+\)' );
		$head_weight     = $declared( $primitives, '\.ran-booster-admin \.ran-booster-ui-disclosure__header > \[role="button"\]', 'font-weight', 'var\(--ran-booster-font-weight-[a-z]+\)' );

		$extract = static fn ( string $value ): string => (string) preg_replace( '/^var\((--[a-z-]+)\)$/', '$1', $value );

		self::assertGreaterThanOrEqual( $size( $extract( $head_size_token ) ), $size( $extract( $name_size_token ) ) );
		self::assertGreaterThan( $weight( $extract( $head_weight ) ), $weight( $extract( $name_weight ) ) );

		// Package-row disclosures use the generic compact header unchanged: no per-page size, weight or padding override.
		self::assertStringNotContainsString( 'package-details"]', $packages );
	}
}
