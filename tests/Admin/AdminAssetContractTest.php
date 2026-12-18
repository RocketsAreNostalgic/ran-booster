<?php
/**
 * Contract tests for admin stylesheet foundations, scoping, cascade order, tokens, badges, and core primitives.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

final class AdminAssetContractTest extends AdminAssetContractTestCase {

	public function test_common_selectors_are_rooted_while_body_appended_picker_selectors_remain_available(): void {
		$css = $this->asset( 'ran-booster.css' );

		self::assertStringContainsString( '.ran-wp-ui-button.ran-booster-button--danger.is-solid', $css );
		self::assertStringContainsString( '#screen-meta-links', $css );
		self::assertStringNotContainsString( '.ran-booster-admin .ran-booster-masthead', $css );
		self::assertStringNotContainsString( '.ran-booster-admin .ran-booster-brand', $css );
		self::assertMatchesRegularExpression( '/:is\(\.ran-booster-admin, \.ran-booster-ui-dialog-portal\)\s+\.ran-booster-credential-modal__form/', $css );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-troubleshooting__tabs', $css );
		self::assertStringNotContainsString( 'ran-booster-secondary-nav', $css );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-activity__details', $css );
		self::assertStringNotContainsString( 'ran-booster-package-activity', $css );
		self::assertStringContainsString(
			'border: 1px solid var(--ran-booster-border);',
			$css
		);
		self::assertStringContainsString(
			'--ran-booster-status-pending: var(--ran-booster-link-strong);',
			$css
		);
		self::assertStringNotContainsString( '--ran-booster-status-neutral:', $css );
		self::assertStringContainsString(
			'--ran-booster-color-neutral-300: #c3c4c7;',
			$css
		);
		self::assertStringContainsString(
			'--ran-booster-border: var(--ran-booster-color-neutral-300);',
			$css
		);
		self::assertStringNotContainsString( '--ran-booster-danger:', $css );
		self::assertStringContainsString( ':root {', $css );
		self::assertStringContainsString(
			'--ran-booster-surface-subtle: var(--ran-booster-color-neutral-100);',
			$css
		);
		self::assertStringContainsString(
			'--ran-booster-surface-info: var(--ran-booster-color-blue-100);',
			$css
		);
		self::assertStringNotContainsString( '--ran-booster-danger-strong:', $css );
		self::assertStringNotContainsString( '--ran-booster-text-success:', $css );
		self::assertStringNotContainsString( '--ran-booster-color-neutral-25:', $css );
		self::assertStringNotContainsString( '--ran-booster-color-neutral-50:', $css );
		self::assertStringNotContainsString( '--ran-booster-color-blue-50:', $css );
		self::assertStringNotContainsString( '--ran-booster-color-blue-75:', $css );
		self::assertStringNotContainsString( '--ran-booster-color-green-600:', $css );
		self::assertStringContainsString( '--ran-booster-color-red-500: #a00;', $css );
		self::assertStringNotContainsString( '--ran-booster-color-red-600:', $css );
		self::assertStringContainsString(
			'--ran-booster-table-cell-padding-block: var(--ran-booster-space-8);',
			$css
		);
		self::assertStringNotContainsString( '--ran-booster-overlay:', $css );
		self::assertSame( 1, substr_count( $css, 'rgb(0 0 0 / 60%)' ) );
		self::assertStringContainsString( '[data-ran-booster-badge]', $css );
		self::assertStringNotContainsString( '.ran-booster-badge--error', $css );
		self::assertStringNotContainsString( "\n.wp-core-ui .button-delete", $css );
		self::assertStringNotContainsString( "\n.notice-info {", $css );
		self::assertStringNotContainsString( '.ran-booster-admin .theme-screenshot .content', $css );
		self::assertStringNotContainsString( '.ran-booster-admin .ran-booster-welcome-panel', $css );
		self::assertStringNotContainsString( "\n.ran-booster-credential-modal {", $css );
		self::assertStringNotContainsString( "\n.ran-booster-troubleshooting__tabs {", $css );
		self::assertStringNotContainsString( '.ran-booster-admin .ran-booster-activity__table', $css );

		self::assertStringNotContainsString( '.ran-booster-dialog {', $css );
		self::assertStringContainsString( '.ran-booster-dialog__header {', $css );
		self::assertStringContainsString( '.ran-booster-repository-picker {', $css );
		self::assertStringNotContainsString( '.ran-booster-repository-picker-modal', $css );
		self::assertStringNotContainsString( '.ran-booster-repository-picker-portal', $css );
		self::assertStringNotContainsString( 'body.ran-booster-repository-picker-open', $css );
		self::assertStringContainsString( 'overflow: hidden;', $css );
	}

	public function test_admin_stylesheet_components_keep_cascade_order_and_native_button_scope(): void {
		self::assertSame(
			array(
				'00-foundations.css',
				'10-buttons.css',
				'15-enhanced-mutations.css',
				'20-repository-picker.css',
				'25-admin-primitives.css',
				'30-provider-cards.css',
				'40-tables-and-pills.css',
				'50-troubleshooting-and-activity.css',
				'55-extensions.css',
				'60-packages.css',
				'65-package-settings.css',
				'80-responsive.css',
			),
			$this->style_components()
		);

		$buttons = $this->asset( 'ran-booster/10-buttons.css' );

		self::assertStringContainsString( '.ran-wp-ui-button.ran-booster-button--danger.is-solid', $buttons );
		// The danger tone takes the design system's strong error colours so its
		// label keeps AA contrast at rest and in the active states.
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-button--danger\\.is-solid \\{\\s+--wp-ui-button-background-color: var\\(\\s+--wpds-color-background-interactive-error-strong\\s+\\);\\s+--wp-ui-button-background-color-active: var\\(\\s+--wpds-color-background-interactive-error-strong-active\\s+\\);/',
			$buttons
		);
		self::assertMatchesRegularExpression(
			'/\\.ran-booster-button--danger\\.is-outline \\{\\s+--wp-ui-button-border-color: var\\(--wpds-color-stroke-interactive-error\\);[\\s\\S]+--wp-ui-button-foreground-color: var\\(\\s+--wpds-color-foreground-interactive-error\\s+\\);/',
			$buttons
		);
		self::assertStringNotContainsString( 'var(--ran-booster-danger', $buttons );
		self::assertStringNotContainsString( '.button-delete', $buttons );
		self::assertStringContainsString( '.button-update-package.ran-booster-update-is-active', $buttons );
		self::assertStringNotContainsString( "\n.wp-core-ui .button-delete", $buttons );
	}

	public function test_section_navigation_shows_a_css_only_scroll_affordance_where_it_overflows(): void {
		$css   = $this->asset( 'ran-booster/00-foundations.css' );
		$shell = $this->asset( 'ran-admin-shell.css' );

		// The Shell stylesheet is vendored and generated: the hint must not live there.
		self::assertStringNotContainsString( 'mask-image', $shell );
		self::assertStringNotContainsString( 'animation-timeline', $shell );

		self::assertStringContainsString( '@supports (animation-timeline: scroll()) {', $css );
		self::assertMatchesRegularExpression( '/@property --ran-booster-nav-fade-start \{\s*syntax: "<length>";\s*inherits: false;\s*initial-value: 0px;/', $css );
		self::assertMatchesRegularExpression( '/@property --ran-booster-nav-fade-end \{\s*syntax: "<length>";\s*inherits: false;\s*initial-value: 0px;/', $css, 'No overflow means no timeline and a zero-width fade.' );
		self::assertStringContainsString( 'animation-timeline: scroll(self inline), scroll(self inline);', $css );
		self::assertMatchesRegularExpression( '/animation-range:\s*0 24px,\s*calc\(100% - 24px\) 100%;/', $css );
		// Dimmed, never hidden: the partly visible item stays readable, and the hint takes no layout.
		self::assertMatchesRegularExpression( '/mask-image: linear-gradient\(\s*to right,\s*color-mix\(in srgb, black 35%, transparent\) 0,/', $css );
		self::assertMatchesRegularExpression( '/color-mix\(in srgb, black 35%, transparent\) 100%/', $css );
		self::assertStringNotContainsString( 'transition: mask', $css );
		// The scroll origin follows the writing direction.
		self::assertMatchesRegularExpression( '/\.ran-section-navigation:dir\(rtl\) \{\s*--ran-booster-nav-fade-left: var\(--ran-booster-nav-fade-end\);\s*--ran-booster-nav-fade-right: var\(--ran-booster-nav-fade-start\);/', $css );
		self::assertMatchesRegularExpression( '/@media \(forced-colors: active\) \{\s*\.ran-admin-shell__navigation\.ran-section-navigation \{\s*mask-image: none;/', $css );
	}

	public function test_synced_admin_shell_aligns_pre_shell_notices_and_nav_indicators(): void {
		$shell = $this->asset( 'ran-admin-shell.css' );

		self::assertMatchesRegularExpression( '/\.ran-admin-shell-notices\s*\{[^}]*margin-inline:\s*2px 20px;/s', $shell );
		self::assertMatchesRegularExpression( '/\.ran-admin-shell-notices\s*>\s*:is\(div\.notice,\s*div\.updated,\s*div\.error\)\s*\{[^}]*margin-inline:\s*0;/s', $shell );
		self::assertMatchesRegularExpression( '/\.ran-admin-shell-notices,[^\{]*\{[^}]*margin-inline:\s*0 12px;/s', $shell );
		self::assertMatchesRegularExpression( '/--ran-admin-shell-nav-indicator:\s*var\(\s*--ran-admin-shell-page-surface,\s*#f0f0f1\s*\);/s', $shell );
		self::assertStringContainsString( '--ran-admin-shell-nav-hover-indicator: #73849e;', $shell );
		self::assertStringContainsString( '.ran-admin-shell__navigation > a:not([aria-current="page"]):hover', $shell );
	}

	public function test_status_pills_are_badges_and_the_legacy_tile_utilities_are_gone(): void {
		$debug      = $this->view( 'debug-capture.php' );
		$packages   = $this->view( 'packages/index.php' );
		$provider   = $this->view( 'provider/credentials.php' );
		$projection = $this->source( 'RAN/Admin/ProviderProfileListPresenter.php' );
		$component  = $this->asset( 'ran-booster/40-tables-and-pills.css' );
		$activity   = $this->asset( 'ran-booster/50-troubleshooting-and-activity.css' );

		self::assertFileDoesNotExist( dirname( __DIR__, 2 ) . '/assets/ran-booster/35-status-utilities.css' );
		self::assertStringNotContainsString( 'notice notice-warning inline ran-booster-debug-capture__scope', $debug );
		self::assertStringContainsString( "StatusBadge::for_intent( (string) \$prominent_status['label'], \\RAN\\Admin\\Component\\StatusBadge::intent_for( (string) \$prominent_status['tone'] ), \$prominent_status_activity ? array( 'data-ran-booster-activity-badge' => '' ) : array() )", $packages );
		self::assertStringContainsString( 'Stored · Validity checked on use', $projection );
		self::assertStringContainsString( 'ran-booster-delete-credential-package-link', $provider );
		self::assertStringNotContainsString( '.ran-booster-badge', $component );
		self::assertStringContainsString( '[data-ran-booster-badge]', $component );
		self::assertStringNotContainsString( '.ran-booster-admin .ran-booster-deployment-state {', $activity );
	}

	public function test_callout_tones_use_semantic_backgrounds(): void {
		$onboarding      = $this->asset( 'ran-booster-onboarding.css' );
		$troubleshooting = $this->asset( 'ran-booster/50-troubleshooting-and-activity.css' );

		// Unavailable credentials are neutral: no warning strip, and no grey fill on the card.
		self::assertStringNotContainsString( '.ran-booster-portability__credential-decision-state--unavailable', $onboarding );
		self::assertDoesNotMatchRegularExpression( '/credential-card--unavailable\s*\{[^}]*background:/', $onboarding );
		self::assertMatchesRegularExpression( '/\.ran-booster-portability__credential-reason\s*\{[^}]*font-size:\s*var\(--ran-booster-font-size-md\)/', $onboarding );
		// Controls on the grey panel use the stronger neutral so their borders reach 3:1.
		self::assertMatchesRegularExpression( '/\.ran-booster-portability__mode\s*\{[^}]*border:\s*1px solid var\(--ran-booster-color-neutral-450\)/', $onboarding );
		self::assertStringNotContainsString( 'ran-booster-troubleshooting__core-updates', $troubleshooting );
	}

	public function test_admin_primitives_own_shared_panel_and_action_row_contracts(): void {
		$primitives = $this->asset( 'ran-booster/25-admin-primitives.css' );
		$debug      = $this->view( 'debug-capture.php' );

		self::assertStringContainsString( '.ran-booster-admin .ran-booster-panel,', $primitives );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-onboarding > .ran-booster-onboarding__storage,', $primitives );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-portability > .ran-booster-portability__flow {', $primitives );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-action-row {', $primitives );
		self::assertStringContainsString( 'ran-booster-debug-capture__panel ran-booster-panel', $debug );
	}

	/**
	 * Every full-border rule must take its radius from the shared surface block,
	 * so a new framed box cannot ship square. Entries below are intentional.
	 */
	public function test_headings_take_their_size_from_the_shared_type_scale(): void {
		$allowed = array(
			'ran-booster-overview-package-count' => 'Stat numeral, not a heading.',
		);

		$offenders   = array();
		$stylesheets = glob( dirname( __DIR__, 2 ) . '/assets/{ran-booster/*.css,*.css}', GLOB_BRACE );
		foreach ( false === $stylesheets ? array() : $stylesheets as $file ) {
			// The foundations define the shared type scale.
			if ( str_ends_with( $file, '00-foundations.css' ) ) {
				continue;
			}
			$css = $this->read_path( $file );
			$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
			if ( ! preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $rules as $rule ) {
				if ( 1 !== preg_match( '/font-size:\s*[0-9.]+(?:px|em|rem)\b/', $rule[2] ) ) {
					continue;
				}
				$covered = false;
				foreach ( array_keys( $allowed ) as $token ) {
					if ( str_contains( $rule[1], $token ) ) {
						$covered = true;
						break;
					}
				}
				if ( ! $covered ) {
					$offenders[] = basename( $file ) . ': ' . trim( (string) preg_replace( '/\s+/', ' ', $rule[1] ) );
				}
			}
		}

		self::assertSame( array(), $offenders, 'Every text size must use the --ran-booster-font-size-* tokens (the WordPress design-system 20 / 15 / 13 / 12 scale); only icon glyphs and the listed readouts may use a raw size.' );
	}

	public function test_every_framed_surface_takes_its_radius_from_the_shared_block(): void {
		$primitives = $this->asset( 'ran-booster/25-admin-primitives.css' );
		$start      = strpos( $primitives, '/* surface-radius:start */' );
		$end        = strpos( $primitives, '/* surface-radius:end */' );
		self::assertNotFalse( $start );
		self::assertNotFalse( $end );
		$shared = substr( $primitives, $start, $end - $start );

		$allowed = array(
			'ran-booster-data-table'          => 'Table inside the rounded data-table-wrap.',
			'ran-booster-panel'               => 'Panel radius is declared with its card profile.',
			'ran-booster-card'                => 'Native Card fallback declares the card radius.',
			'ran-booster-summary-grid'        => 'Summary grid declares its own radius.',
			'ran-booster-ui-disclosure'       => 'Public Disclosure fallback uses the WordPress UI radius.',
			'ran-booster-provider-section'    => 'Provider sections are Cards with their own profile.',
			'ran-booster-onboarding__storage' => 'Declared with the panel profile.',
			'ran-booster-portability__flow'   => 'Declared with the panel profile.',
		);

		$offenders   = array();
		$stylesheets = glob( dirname( __DIR__, 2 ) . '/assets/{ran-booster/*.css,*.css}', GLOB_BRACE );
		foreach ( false === $stylesheets ? array() : $stylesheets as $file ) {
			$css = $this->read_path( $file );
			$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
			if ( ! preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $rules as $rule ) {
				$body = $rule[2];
				if ( 1 !== preg_match( '/(?:^|[;\s])border:\s*(?!0|none)[^;]*\d+px/', $body ) || str_contains( $body, 'radius' ) ) {
					continue;
				}
				$selector = trim( (string) preg_replace( '/\s+/', ' ', $rule[1] ) );
				if ( preg_match_all( '/\.(ran-booster-(?!admin\b)[a-z0-9_-]+)/', $selector, $classes ) > 0 ) {
					$covered = false;
					foreach ( array_unique( $classes[1] ) as $class ) {
						if ( str_contains( $shared, '.' . $class ) || isset( $allowed[ $class ] ) ) {
							$covered = true;
							break;
						}
					}
					if ( $covered ) {
						continue;
					}
				}
				$offenders[] = basename( $file ) . ': ' . $selector;
			}
		}

		self::assertSame( array(), $offenders, 'These full-border rules have no radius. Add them to the shared surface-radius block or allow them with a reason.' );
	}

	/**
	 * Every corner radius names a shared token, so a raw length or the retired
	 * 3px surface radius cannot bring back an off-profile corner. Entries below
	 * are intentional.
	 */
	public function test_every_radius_value_comes_from_a_shared_token(): void {
		$allowed_files     = array(
			'ran-admin-shell.css' => 'Standalone shell sheet with its own fallbacks; its button radius follows core buttons.',
		);
		$allowed_selectors = array(
			'ran-booster-status-dot' => 'Status dot circle, owned by the status indicator rules.',
		);
		$token_pattern     = '/var\(--ran-booster-radius-(?:card|inset|control|circle|pill)\)|var\(--wpds-border-radius-[a-z0-9]+\)|\b0\b|revert-layer|inherit/';

		$offenders   = array();
		$stylesheets = glob( dirname( __DIR__, 2 ) . '/assets/{ran-booster/*.css,*.css}', GLOB_BRACE );
		foreach ( false === $stylesheets ? array() : $stylesheets as $file ) {
			if ( isset( $allowed_files[ basename( $file ) ] ) ) {
				continue;
			}
			$css = $this->read_path( $file );
			$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
			if ( ! preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $rules as $rule ) {
				if ( ! preg_match_all( '/(?<![\w-])border(?:-[a-z]+)*-radius\s*:\s*([^;]+)/', $rule[2], $values ) ) {
					continue;
				}
				$selector = trim( (string) preg_replace( '/\s+/', ' ', $rule[1] ) );
				foreach ( array_keys( $allowed_selectors ) as $token ) {
					if ( str_contains( $selector, $token ) ) {
						continue 2;
					}
				}
				foreach ( $values[1] as $value ) {
					if ( '' !== trim( (string) preg_replace( $token_pattern, '', $value ) ) ) {
						$offenders[] = basename( $file ) . ': ' . $selector . ' => ' . trim( $value );
					}
				}
			}
		}

		self::assertSame( array(), $offenders, 'Every border radius must use --ran-booster-radius-card, -inset, -control, -circle or -pill (or a --wpds-border-radius token). Raw lengths and the retired surface radius are allowed only with a reason.' );
	}

	/**
	 * Status pills are one static public Badge rendered through StatusBadge. The
	 * retired pill classes and the fallback/mount pair must not return.
	 */
	public function test_status_pills_use_the_public_badge_and_no_retired_pill_classes_remain(): void {
		$root     = dirname( __DIR__, 2 );
		$offences = array();
		$patterns = array(
			'/views/*.php',
			'/views/*/*.php',
			'/assets/ran-booster/*.css',
			'/assets/*.css',
			'/assets/*.js',
			'/assets/*/*.js',
			'/RAN/Admin/*.php',
			'/RAN/Admin/*/*.php',
		);
		foreach ( $patterns as $pattern ) {
			$matched = glob( $root . $pattern );
			foreach ( false === $matched ? array() : $matched as $file ) {
				$source = $this->read_path( $file );
				foreach ( array( 'ran-booster-pill', 'advanced-source-summary__badge', 'data-ran-booster-ui-badge', 'data-ran-booster-static-badge', 'ran-booster-tile', 'ran-booster-status-dot', 'ran-booster-package-row__state-value' ) as $retired ) {
					if ( str_contains( $source, $retired ) ) {
						$offences[] = basename( $file ) . ': retired ' . $retired;
					}
				}
				// The retired dot-and-text status class, not the --ran-booster-status-* tokens.
				if ( 1 === preg_match( '/(?<![\w-])ran-booster-status(?:--[a-z]+)?(?![\w-])/', $source ) ) {
					$offences[] = basename( $file ) . ': retired ran-booster-status dot class';
				}
				if ( ! str_ends_with( $file, '.php' ) ) {
					continue;
				}
				// Tone strings such as ran-booster-badge--error are presenter data, never a class on an element.
				if ( 1 === preg_match( '/(?<![\w-])ran-booster-badge(?![\w-])/', $source ) ) {
					$offences[] = basename( $file ) . ': ran-booster-badge pill class, use StatusBadge';
				}
			}
		}

		self::assertSame( array(), $offences );

		$badge = $this->source( 'RAN/Admin/Component/StatusBadge.php' );
		self::assertStringContainsString( "'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-' . \$intent . '-intent'", $badge );
		self::assertStringContainsString( 'data-ran-booster-badge data-ran-booster-badge-intent=', $badge );
		self::assertStringNotContainsString( 'data-ran-booster-ui-badge', $badge );
	}

	/**
	 * Status and label pills are the public Badge only. No stylesheet draws its own
	 * pill or status dot, and no rule repaints the Badge. Round shapes that are not
	 * status labels are listed with the reason they are not a pill.
	 */
	public function test_no_stylesheet_draws_a_custom_pill_or_repaints_the_badge(): void {
		$allowed     = array(
			'ran-booster-source-choice__radio'     => 'Native-looking radio control inside a source choice.',
			'ran-booster-settings__switch-control' => 'Fallback for the public Switch control.',
			'ran-booster-provider-task-tab__source-indicator' => 'Decoration on a navigation tab; the link carries screen-reader text.',
			'ran-booster-identity-mark__badge'     => 'Composite repository identity mark corner glyph badge, not a status or label pill.',
			'ran-admin-shell__version'             => 'Vendored admin shell, generated from its own package; change it upstream.',
		);
		$pill_radius = '/(?:^|[;\s])border(?:-[a-z]+)*-radius:\s*(?:[^;]*\b(?:999|9999|100)px|[^;]*\b50rem|50%|100%|var\(--ran-booster-radius-(?:pill|circle|badge)\))/';
		$repaint     = '/(?:^|[;\s])(?:background|border|color|padding|font)(?:-[a-z]+)*:/';

		$offenders   = array();
		$stylesheets = glob( dirname( __DIR__, 2 ) . '/assets/{ran-booster/*.css,*.css}', GLOB_BRACE );
		foreach ( false === $stylesheets ? array() : $stylesheets as $file ) {
			$css = $this->read_path( $file );
			$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
			if ( ! preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $rules as $rule ) {
				$selector = trim( (string) preg_replace( '/\s+/', ' ', $rule[1] ) );
				if ( ( str_contains( $selector, 'data-ran-booster-badge' ) || str_contains( $selector, 'ran-wp-ui-badge' ) ) && 1 === preg_match( $repaint, $rule[2] ) ) {
					$offenders[] = basename( $file ) . ': repaints the Badge: ' . $selector;
				}
				if ( 1 !== preg_match( $pill_radius, $rule[2] ) ) {
					continue;
				}
				$covered = false;
				if ( preg_match_all( '/\.(ran-[a-z0-9_-]+)/', $selector, $classes ) > 0 ) {
					foreach ( $classes[1] as $class ) {
						if ( isset( $allowed[ $class ] ) ) {
							$covered = true;
							break;
						}
					}
				}
				if ( ! $covered ) {
					$offenders[] = basename( $file ) . ': pill or dot shape: ' . $selector;
				}
			}
		}

		self::assertSame( array(), $offenders, 'Status and label pills are the public Badge only. Use StatusBadge, or allow a non-label shape here with a reason.' );
	}

	/**
	 * Booster Core retires Dashicons across its views and admin PHP components in favor of AdminIcon and NoticeIcon.
	 */
	public function test_dashicons_are_retired_from_admin_php_and_views(): void {
		$root      = dirname( __DIR__, 2 );
		$offenders = array();
		$scanned   = 0;

		foreach ( array( 'views', 'RAN/Admin' ) as $directory ) {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $root . '/' . $directory, \FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $iterator as $file ) {
				if ( ! $file instanceof \SplFileInfo || 'php' !== $file->getExtension() ) {
					continue;
				}
				++$scanned;
				$relative = substr( $file->getPathname(), strlen( $root ) + 1 );
				if ( 1 === preg_match( '/dashicons-[a-z0-9-]+/i', $this->read_path( $file->getPathname() ) ) ) {
					$offenders[] = $relative;
				}
			}
		}

		self::assertGreaterThan( 50, $scanned );
		self::assertSame( array(), $offenders, 'Dashicon classes must not remain in views/ or RAN/Admin/; use AdminIcon or NoticeIcon.' );
	}

	public function test_page_and_card_heading_gaps_use_the_shared_spacing_tokens(): void {
		$owners = array(
			array( 'ran-booster/25-admin-primitives.css', '\n\.ran-booster-admin \.ran-booster-page-shell__header \{', 'padding-block: 0 var(--ran-booster-card-gap);' ),
			array( 'ran-booster/25-admin-primitives.css', '\n\t> \.ran-booster-page-shell__header \{', 'margin-block-end: var(--ran-booster-card-gap);' ),
			array( 'ran-booster/60-packages.css', '(?:^|\n)\.ran-booster-admin \.ran-booster-package-intro \{', 'margin-block-end: var(--ran-booster-card-gap);' ),
			array( 'ran-booster/65-package-settings.css', '\n\t\+ \.ran-booster-package-settings \{', 'margin-block-start: var(--ran-booster-card-gap);' ),
			array( 'ran-booster/50-troubleshooting-and-activity.css', '\n\.ran-booster-admin \.ran-booster-troubleshooting__tabs \{', 'margin-block: 0 var(--ran-booster-card-gap);' ),
			array( 'ran-booster/80-responsive.css', '\n\t\.ran-booster-admin \.ran-booster-troubleshooting__tabs \{', 'margin-block-end: var(--ran-booster-card-gap);' ),
			array( 'ran-booster/30-provider-cards.css', '\n\.ran-booster-admin \.ran-booster-provider-management__header \{', 'margin-block-end: var(--ran-booster-card-gap);' ),
			array( 'ran-booster-onboarding.css', '\n\n\.ran-booster-admin \.ran-booster-portability__flow \{', 'margin-block-start: var(--ran-booster-card-gap);' ),
			array( 'ran-booster-onboarding.css', '\n\.ran-booster-admin \.ran-booster-portability__import-fields \+ \.notice \{', 'margin-block-start: var(--ran-booster-space-16);' ),
			array( 'ran-booster-onboarding.css', '\n\.ran-booster-admin\n\t\[data-ran-booster-ui-disclosure="transporter-blueprint-requirements"\] \{', 'margin-block-end: var(--ran-booster-space-16);' ),
			array( 'ran-booster/25-admin-primitives.css', '\n\t\+ noscript\n\t> p:first-child \{', 'margin-block-start: var(--ran-booster-card-heading-gap);' ),
			array( 'ran-booster/65-package-settings.css', '\n\.ran-booster-admin \.ran-booster-settings__card \{', 'margin-block: 0 var(--ran-booster-card-gap);' ),
			array( 'ran-booster/50-troubleshooting-and-activity.css', '\n\t\+ \.ran-booster-troubleshooting__installation-entry \{', 'margin-block-start: var(--ran-booster-card-heading-gap);' ),
			array( 'ran-booster/50-troubleshooting-and-activity.css', '\n\t\.ran-booster-troubleshooting__installation-entry\n\t\+ \.ran-booster-troubleshooting__installation-entry \{', 'margin-block-start: var(--ran-booster-card-gap);' ),
			array( 'ran-booster/50-troubleshooting-and-activity.css', '\n\.ran-booster-admin \[aria-labelledby="ran-booster-components-heading"\] \{', 'var(--ran-booster-card-gap) + var(--ran-booster-space-8)' ),
			array( 'ran-booster/50-troubleshooting-and-activity.css', '\n\.ran-booster-admin \.ran-booster-debug-capture__panel \{', 'margin-block-start: var(--ran-booster-card-heading-gap);' ),
			array( 'ran-booster-onboarding.css', '\n\.ran-booster-admin \.ran-booster-portability__mode-options \{', 'margin-block-start: var(--ran-booster-card-heading-gap);' ),
			array( 'ran-booster-onboarding.css', '\n\.ran-booster-admin \.ran-booster-portability__flow-header > p \{', 'margin-block-start: 0;' ),
		);
		foreach ( $owners as $owner ) {
			if ( 1 !== preg_match( '/' . $owner[1] . '([^}]*)\}/', $this->asset( $owner[0] ), $m ) ) {
				self::fail( $owner[0] . ': spacing owner ' . stripslashes( $owner[1] ) . ' is missing.' );
			}
			self::assertStringContainsString( $owner[2], $m[1], $owner[0] );
			self::assertDoesNotMatchRegularExpression( '/(?:margin|padding)[a-z-]*:[^;]*space-20/', $m[1], $owner[0] );
		}

		// The Logging heading no longer carries the paragraph's 16px bottom margin, and Debug Capture rules live in Troubleshooting.
		self::assertStringNotContainsString( '.ran-booster-debug-capture > h3', $this->asset( 'ran-booster/50-troubleshooting-and-activity.css' ) );
		self::assertStringNotContainsString( '.ran-booster-debug-capture', $this->asset( 'ran-booster-onboarding.css' ) );

		// Bare Card headings take the shared title role, so the WordPress h3 margin never applies.
		foreach ( array(
			'troubleshooting-installation.php' => array( 'ran-booster-installation-heading', 'ran-booster-components-heading' ),
			'debug-capture.php'                => array( 'ran-booster-debug-capture-heading' ),
			'portability.php'                  => array( 'ran-booster-portability-mode-heading' ),
		) as $view => $ids ) {
			foreach ( $ids as $id ) {
				self::assertMatchesRegularExpression( '/<h3 id="' . $id . '" class="ran-booster-section__title( ran-booster-section__title--ruled)?"/', $this->view( $view ), $view . ' ' . $id );
			}
		}
	}

	public function test_framed_fact_grids_share_one_summary_grid_profile(): void {
		$css = $this->asset( 'ran-booster/25-admin-primitives.css' );
		foreach ( array(
			'provider/overview.php' => 1,
			'packages/edit.php'     => 1,
		) as $view => $expected ) {
			self::assertSame( $expected, substr_count( $this->view( $view ), 'ran-booster-summary-grid' ) - substr_count( $this->view( $view ), 'ran-booster-summary-grid__label' ) - substr_count( $this->view( $view ), 'ran-booster-summary-grid--standalone' ), $view );
		}
		self::assertStringContainsString( 'gap: 1px;', $css );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-summary-grid > div {', $css );
		foreach ( array( 'repository-integration-status', 'readiness-overview' ) as $legacy ) {
			foreach ( array( '30-provider-cards.css', '80-responsive.css' ) as $file ) {
				self::assertStringNotContainsString( $legacy, $this->asset( 'ran-booster/' . $file ) );
			}
		}
		self::assertStringContainsString( '.ran-booster-readiness-item.ran-booster-push-readiness__item', $this->asset( 'ran-booster/30-provider-cards.css' ) );
		self::assertStringContainsString( '.ran-booster-readiness-item.ran-booster-push-readiness__item', $this->asset( 'ran-booster/80-responsive.css' ) );
	}

	public function test_sticky_sidebars_and_focus_targets_clear_the_sticky_admin_shell(): void {
		$primitives = $this->asset( 'ran-booster/25-admin-primitives.css' );
		self::assertStringContainsString( "--ran-booster-sticky-top: calc(\n\t\tvar(--ran-booster-shell-offset, 176px) + var(--ran-booster-space-16)\n\t);", $primitives );
		self::assertStringContainsString( '--ran-admin-shell-scroll-margin: var(--ran-booster-sticky-top);', $primitives );
		self::assertStringContainsString( ".ran-admin-shell ~ .ran-booster-admin :focus {\n\tscroll-margin-block-start: calc(\n\t\tvar(--ran-booster-sticky-top) + var(--ran-booster-space-24) * 3\n\t);\n}", $primitives );
		self::assertStringNotContainsString( 'scroll-padding-block-start', $primitives );
		foreach ( array(
			'65-package-settings.css' => 'package-summary',
			'30-provider-cards.css'   => 'repository-detail__sidebar',
		) as $file => $sidebar ) {
			$css = $this->asset( 'ran-booster/' . $file );
			self::assertStringContainsString( '.ran-booster-' . $sidebar . " {\n\tposition: sticky;\n\tinset-block-start: var(--ran-booster-sticky-top);", $css, $file );
			// Only while it sticks, a sidebar taller than the window scrolls inside itself.
			self::assertStringContainsString( "@media screen and (min-width: 961px) {\n\t.ran-booster-admin .ran-booster-" . $sidebar . " {\n\t\tmax-block-size: calc(\n\t\t\t100vh - var(--ran-booster-sticky-top) - var(--ran-booster-space-16)\n\t\t);\n\t\toverflow-y: auto;", $css, $file );
			self::assertStringNotContainsString( 'inset-block-start: 54px', $css, $file );
		}
		$script = $this->asset( 'ran-booster.js' );
		self::assertStringContainsString( "'--ran-booster-shell-offset'", $script );
		self::assertStringContainsString( "box: 'border-box'", $script );
	}

	/**
	 * No Booster screen prints WordPress `.nav-tab` markup, so no stylesheet styles it.
	 */
	public function test_stylesheets_do_not_style_wordpress_nav_tabs(): void {
		$offenders   = array();
		$stylesheets = glob( dirname( __DIR__, 2 ) . '/assets/{ran-booster/*.css,*.css}', GLOB_BRACE );
		$stylesheets = false === $stylesheets ? array() : $stylesheets;
		self::assertContains( dirname( __DIR__, 2 ) . '/assets/ran-booster/25-admin-primitives.css', $stylesheets );
		foreach ( $stylesheets as $file ) {
			$css = $this->read_path( $file );
			if ( str_contains( $css, 'nav-tab' ) ) {
				$offenders[] = basename( $file );
			}
		}

		self::assertSame( array(), $offenders );
	}

	/**
	 * Page and Card action groups finish their surface at the start edge (action placement standard in the
	 * composition contract). Dialog footers, table row groups and toolbars are deliberately not listed here.
	 */
	public function test_page_and_card_action_groups_are_start_aligned(): void {
		$groups = array(
			'ran-booster-settings__card-footer',
			'ran-booster-settings-actions',
			'ran-booster-package-settings__save-actions',
		);

		$css         = '';
		$stylesheets = glob( dirname( __DIR__, 2 ) . '/assets/{ran-booster/*.css,*.css}', GLOB_BRACE );
		foreach ( false === $stylesheets ? array() : $stylesheets as $file ) {
			if ( str_contains( $file, 'portability' ) ) {
				continue;
			}
			$css .= "\n" . $this->read_path( $file );
		}
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER );

		foreach ( $groups as $group ) {
			$declared_start = false;
			foreach ( $rules as $rule ) {
				$targets_group = false;
				foreach ( explode( ',', $rule[1] ) as $part ) {
					if ( 1 === preg_match( '/\.' . preg_quote( $group, '/' ) . '(?:\.[\w-]+)*\s*$/', $part ) ) {
						$targets_group = true;
					}
				}
				if ( ! $targets_group ) {
					continue;
				}
				if ( str_contains( $rule[2], 'justify-content: flex-start;' ) ) {
					$declared_start = true;
				}
				self::assertDoesNotMatchRegularExpression( '/justify-content:\s*(?!flex-start)[a-z-]+;/', $rule[2], $group . ' must not re-align its actions away from the start.' );
				self::assertDoesNotMatchRegularExpression( '/(float:\s*(right|inline-end)|text-align:\s*(right|end)|margin-(left|inline-start):\s*auto)/', $rule[2], $group . ' must not push its actions to the end.' );
			}
			self::assertTrue( $declared_start, $group . ' must declare justify-content: flex-start.' );
		}

		// A Button keeps its label width in a desktop action group; only the stacked phone layout fills the width.
		self::assertDoesNotMatchRegularExpression( '/package-settings__save-actions\s*button\[type="submit"\]\s*\{[^}]*flex:\s*1/', $css );
		foreach ( array( 'ran-booster-settings-actions', 'ran-booster-package-settings__save-actions' ) as $group ) {
			self::assertMatchesRegularExpression( '/\.' . preg_quote( $group, '/' ) . ' \{[^}]*gap: var\(--ran-booster-space-12\);/', $css, $group . ' separates actions by 12px.' );
		}
	}

	public function test_shared_card_footer_band_is_a_flush_start_aligned_band(): void {
		$css = $this->asset( 'ran-booster/25-admin-primitives.css' );

		if ( 1 !== preg_match( '/\.ran-booster-admin \.ran-booster-card-footer \{([^}]*)\}/', $css, $footer ) ) {
			self::fail( 'The shared Card footer band rule is missing.' );
		}
		self::assertStringContainsString( 'display: flex;', $footer[1] );
		self::assertStringContainsString( 'flex-wrap: wrap;', $footer[1] );
		self::assertStringContainsString( 'justify-content: flex-start;', $footer[1] );
		self::assertStringContainsString( 'gap: var(--ran-booster-space-12);', $footer[1] );
		self::assertStringContainsString( 'margin-block: 0;', $footer[1] );
		self::assertStringContainsString( 'margin-inline: calc(-1 * var(--ran-booster-card-inset-inline));', $footer[1] );
		self::assertStringContainsString( 'padding: var(--ran-booster-space-16) var(--ran-booster-card-inset-inline);', $footer[1] );
		self::assertStringContainsString( 'border-block-start: 1px solid var(--ran-booster-divider);', $footer[1] );
		self::assertDoesNotMatchRegularExpression( '/#[0-9a-fA-F]{3,8}\b|rgba?\(|hsla?\(|\b(left|right)\b/', $footer[1] );
		self::assertMatchesRegularExpression( '/\.ran-booster-card__content\.ran-booster-card__content--footed \{\s*padding-block-end: 0;/', $css );
		self::assertMatchesRegularExpression( '/\.ran-booster-admin \.ran-booster-card__content \{\s*--ran-booster-card-inset-inline: var\(--ran-booster-space-24\);/', $css );
	}

	public function test_admin_primitives_own_shared_headings_and_credential_dialog_chrome(): void {
		$primitives      = $this->asset( 'ran-booster/25-admin-primitives.css' );
		$onboarding      = $this->view( 'onboarding.php' );
		$provider        = $this->view( 'provider.php' ) . $this->view( 'provider/overview.php' );
		$portability     = $this->view( 'portability.php' );
		$documentation   = $this->view( 'documentation.php' );
		$troubleshooting = $this->view( 'troubleshooting.php' );
		$modals          = $this->view( 'provider/modals.php' );
		$provider_styles = $this->asset( 'ran-booster/30-provider-cards.css' );
		$picker_script   = $this->asset( 'ran-booster-repository-picker.js' );
		$picker_styles   = $this->asset( 'ran-booster/20-repository-picker.css' );

		self::assertStringContainsString( '.ran-booster-admin h2.ran-booster-page-heading__title {', $primitives );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-page-shell {', $primitives );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-page-shell__header {', $primitives );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-page-shell__body {', $primitives );
		self::assertStringContainsString( '.ran-booster-admin .ran-booster-section__title {', $primitives );
		self::assertStringNotContainsString( '.ran-booster-dialog__surface {', $primitives );
		self::assertStringNotContainsString( '.ran-booster-dialog {', $primitives );
		self::assertStringContainsString( '.ran-booster-dialog__title {', $primitives );
		self::assertStringContainsString( 'ran-booster-page-heading__title', $provider );
		self::assertStringContainsString( 'ran-booster-page-heading__title', $portability );
		self::assertStringContainsString( 'ran-booster-page-heading__title', $documentation );
		self::assertStringContainsString( 'ran-booster-page-heading__title', $troubleshooting );
		self::assertStringContainsString( 'ran-booster-page-shell ran-booster-onboarding', $onboarding );
		self::assertStringContainsString( 'ran-booster-page-shell ran-booster-documentation', $documentation );
		self::assertStringContainsString( 'ran-booster-page-shell ran-booster-troubleshooting', $troubleshooting );
		self::assertStringContainsString( 'ran-booster-page-shell__body', $documentation );
		self::assertStringContainsString( 'ran-booster-page-shell__body', $troubleshooting );
		self::assertStringContainsString( 'ran-booster-section__title', $provider );
		self::assertStringNotContainsString( 'ran-booster-credential-modal ran-booster-dialog', $modals );
		self::assertStringNotContainsString( 'ran-booster-credential-modal__dialog ran-booster-dialog__surface', $modals );
		self::assertStringNotContainsString( 'role="dialog"', $modals );
		self::assertSame( 4, substr_count( $modals, 'data-dialog-footer' ) );
		self::assertFileDoesNotExist( dirname( __DIR__, 2 ) . '/assets/ran-booster/70-credential-dialog.css' );
		self::assertStringNotContainsString( '.ran-booster-credential-modal {', $provider_styles );
		self::assertStringNotContainsString( 'box-shadow: var(--ran-booster-shadow-modal);', $provider_styles );
		self::assertStringNotContainsString( 'ran-booster-repository-picker-modal', $picker_script );
		self::assertStringNotContainsString( 'ran-booster-repository-picker-portal', $picker_script );
		self::assertStringNotContainsString( 'dialog.Popup', $picker_script );
		self::assertStringContainsString( '.ran-booster-repository-picker {', $picker_styles );
		self::assertStringContainsString( '.ran-booster-repository-picker__toolbar {', $picker_styles );
		self::assertStringContainsString( '.ran-booster-repository-picker__repository {', $picker_styles );
	}

	public function test_admin_style_foundations_are_root_scoped_and_constrain_shared_literals(): void {
		$css           = $this->asset( 'ran-booster.css' );
		$component_css = preg_replace( '/\\A[\\s\\S]*?:root \\{[\\s\\S]*?\\n\\}\\n/', '', $css );

		self::assertIsString( $component_css );

		self::assertStringContainsString( ':root {', $css );
		self::assertStringContainsString( '--ran-booster-layer-modal: 100000;', $css );
		self::assertStringContainsString( '--ran-booster-shadow-surface:', $css );
		self::assertStringContainsString( '--ran-booster-shadow-modal:', $css );
		self::assertStringNotContainsString( '--ran-booster-shadow-delete-button:', $css );
		self::assertStringNotContainsString( '--ran-booster-danger-strong:', $css );
		self::assertStringNotContainsString( '--ran-booster-danger-hover-border:', $css );
		self::assertStringNotContainsString( '--ran-booster-radius-surface:', $css );
		self::assertStringNotContainsString( '--ran-booster-radius-badge:', $css );
		self::assertStringNotContainsString( '--ran-booster-surface-muted:', $css );
		self::assertStringNotContainsString( '--ran-booster-code-surface:', $css );
		self::assertStringNotContainsString( '--ran-booster-surface-info-hover:', $css );
		self::assertStringNotContainsString( '--ran-booster-danger-border:', $css );
		self::assertStringNotContainsString( '--ran-booster-danger-hover:', $css );
		self::assertSame( 1, substr_count( $css, '#fff' ) );
		self::assertSame( 0, preg_match_all( '/(?:#[0-9a-f]{3,8}|rgb\\()/i', $component_css ) );
		self::assertStringContainsString( '@media screen and (max-width: 480px)', $css );
		self::assertStringContainsString( '@media screen and (max-width: 782px)', $css );
		self::assertStringContainsString( '@media screen and (max-width: 1100px)', $css );
	}

	public function test_satellite_styles_use_shared_foundations_and_logical_properties(): void {
		$onboarding    = $this->asset( 'ran-booster-onboarding.css' );
		$documentation = $this->asset( 'ran-booster-documentation.css' );
		$primitives    = $this->asset( 'ran-booster/25-admin-primitives.css' );
		$base          = $this->view( 'base.php' );

		self::assertSame( 0, preg_match_all( '/(?:#[0-9a-f]{3,8}|rgb\\()/i', $onboarding ) );
		self::assertSame( 0, preg_match_all( '/(?:#[0-9a-f]{3,8}|rgb\\()/i', $documentation ) );
		self::assertStringNotContainsString( 'var(--ran-booster-shadow-surface)', $onboarding );
		self::assertStringContainsString( 'var(--ran-booster-shadow-surface)', $primitives );
		self::assertStringContainsString( 'border-inline-start:', $onboarding );
		self::assertStringContainsString( 'margin-inline-start:', $documentation );
		self::assertStringContainsString( '@media screen and (max-width: 600px)', $documentation );
		self::assertStringContainsString( '@media screen and (max-width: 782px)', $onboarding );
		self::assertMatchesRegularExpression( '/\.ran-booster-admin \.ran-booster-onboarding__progress-segment \{\s*box-sizing: border-box;/', $onboarding );
		$base_complete          = strpos( $onboarding, ".ran-booster-admin .ran-booster-onboarding__progress-segment.is-complete {\n\tborder: 0;" );
		$forced_colors_complete = strpos( $onboarding, ".ran-booster-admin .ran-booster-onboarding__progress-segment.is-complete {\n\t\tborder: 3px solid Highlight;" );
		self::assertIsInt( $base_complete );
		self::assertIsInt( $forced_colors_complete );
		self::assertGreaterThan( $base_complete, $forced_colors_complete, 'Forced-colors onboarding progress rules must appear after the base border: 0 rule.' );
		self::assertStringContainsString( 'class="ran-booster-footer"', $base );
		self::assertStringContainsString( "__( 'Copyright © %s', 'ran-booster' )", $base );
		self::assertStringNotContainsString( 'style="text-align: center;', $base );
	}

	public function test_booster_footer_stays_in_normal_flow_beside_the_wordpress_footer(): void {
		$cards = $this->asset( 'ran-booster/30-provider-cards.css' );
		if ( 1 !== preg_match( '/\.ran-booster-admin \.ran-booster-footer \{([^}]*)\}/', $cards, $rule ) ) {
			self::fail( 'The Booster footer rule is missing.' );
		}
		// The footer is an in-flow block of the page wrapper: no offsets or removal from flow.
		self::assertStringContainsString( 'position: relative;', $rule[1] );
		self::assertStringContainsString( 'margin-inline: 0;', $rule[1] );
		self::assertSame( 0, preg_match( '/position:\s*(?:absolute|fixed|sticky)|(?:inset|top|bottom|left|right|transform|display:\s*none)/', $rule[1] ) );
		// Nothing outside print styles repositions or hides WordPress's own footer.
		$sources = glob( dirname( __DIR__, 2 ) . '/assets/ran-booster/*.css' );
		self::assertIsArray( $sources );
		foreach ( $sources as $file ) {
			self::assertDoesNotMatchRegularExpression( '/#wpfooter\s*[,{]/', $this->raw_asset( 'ran-booster/' . basename( $file ) ), basename( $file ) );
		}
		// The footer is the last block inside the page wrapper, so a view that leaves a container open or closed cannot detach it.
		$base = $this->view( 'base.php' );
		self::assertSame( 1, preg_match( '/<div class="ran-booster-footer">.*<\/p>\s*<\/div>\s*<\/div>\s*<\?php/s', $base ) );
	}

	public function test_de_emphasised_text_uses_a_colour_token_not_element_opacity(): void {
		$release = $this->asset( 'ran-booster-release-management.css' );
		$webhook = $this->asset( 'ran-booster-repository-webhook-management.css' );

		self::assertSame( 1, preg_match( '/\.ran-booster-release-candidate:has\(input:disabled\)\s*\{([^}]*)\}/', $release, $disabled ) ? 1 : 0 );
		self::assertStringNotContainsString( 'opacity', $disabled[1] ?? '' );
		self::assertStringContainsString( 'color: var(--ran-booster-text-subtle)', $disabled[1] ?? '' );

		// The removed lifecycle container stays absent from the webhook stylesheet.
		self::assertStringNotContainsString( '.ran-booster-repository-webhook-lifecycle', $webhook );
	}

	public function test_converted_markup_draws_buttons_with_the_static_button_and_never_core_classes(): void {
		$root  = dirname( __DIR__, 2 );
		$files = glob( $root . '/assets/*.js' );
		self::assertIsArray( $files );
		foreach ( array( 'views', 'RAN' ) as $directory ) {
			$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/' . $directory, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				if ( $file instanceof \SplFileInfo && 'php' === $file->getExtension() ) {
					$files[] = $file->getPathname();
				}
			}
		}

		$scanned = 0;
		foreach ( $files as $path ) {
			$file = substr( $path, strlen( $root ) + 1 );
			if ( isset( self::NATIVE_BUTTON_FILES[ $file ] ) ) {
				continue;
			}
			self::assertSame( array(), $this->core_button_classes( $this->source( $file ) ), $file );
			++$scanned;
		}
		self::assertGreaterThan( 100, $scanned );

		foreach ( array_keys( self::NATIVE_BUTTON_FILES ) as $file ) {
			self::assertNotSame( array(), $this->core_button_classes( $this->source( $file ) ), $file . ' no longer needs its allowlist entry.' );
		}
	}

	/**
	 * Files that still draw WordPress core buttons, with the reason.
	 *
	 * @var array<string, string>
	 */
	private const NATIVE_BUTTON_FILES = array(
		'views/generated/ran-admin-shell.php' => 'Generated Shell header actions, styled by ran-admin-shell.css; they move with the Shell.',
	);

	/**
	 * Elements that keep a WordPress core button class on purpose, keyed by a
	 * class that identifies them, with the reason.
	 *
	 * @var array<string, string>
	 */
	private const NATIVE_BUTTON_ALLOWLIST = array(
		'ran-booster-copy-value__button'      => 'Icon-only copy control for text areas, displayed values and secret fields.',
		'data-ran-booster-ui-button-fallback' => 'No-JS fallback for the Skip onboarding button, which is still mounted as the public Button.',
	);

	/**
	 * Returns each class attribute or class string that carries a WordPress core
	 * button class. Core's .button rules are unlayered and would outrank the
	 * static Button's layered rules on the same element.
	 *
	 * @return list<string>
	 */
	private function core_button_classes( string $source ): array {
		$found = array();
		$token = '(?<![\w<\/-])button(?:-primary|-secondary|-delete|-link-delete|-disabled)?(?![\w-])';
		// A class attribute match runs to the end of its tag, so the allowlist can name any attribute.
		preg_match_all( '/class=(["\'])(?:(?!\1).)*?' . $token . '(?:(?!\1).)*\1[^>]*/', $source, $attributes );
		preg_match_all( '/(?:className\s*=|classList\.\w+\(|\?|(?<!type):|\.)\s*[\'"][^\'"]*' . $token . '|[\'"][^\'"]*(?<![\w-])button-(?:primary|secondary|delete|link-delete|disabled)(?![\w-])[^\'"]*/', $source, $strings );
		$strings = array_filter( $strings[0], static fn ( string $candidate ): bool => 1 !== preg_match( '/type\s*[=:]/', $candidate ) );
		foreach ( array_merge( $attributes[0], $strings ) as $match ) {
			foreach ( array_keys( self::NATIVE_BUTTON_ALLOWLIST ) as $allowed ) {
				if ( str_contains( $match, $allowed ) ) {
					continue 2;
				}
			}
			$found[] = $match;
		}

		return $found;
	}
}
