<?php
/**
 * Contract tests for admin stylesheet foundations, scoping, cascade order, tokens, badges, and core primitives.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use RAN\Tests\Support\AssertsMarkupStrings;

final class AdminAssetContractTest extends AdminAssetContractTestCase {
	use AssertsMarkupStrings;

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
		'ran-booster-copy-value__button' => 'Icon-only copy control for text areas, displayed values and secret fields.',
	);

	public function test_common_selectors_are_rooted_while_body_appended_picker_selectors_remain_available(): void {
		$css = $this->asset( 'ran-booster.css' );

		self::assert_contains_all(
			$css,
			array(
				'.ran-wp-ui-button.ran-booster-button--danger.is-solid',
				'#screen-meta-links',
				'.ran-booster-admin .ran-booster-troubleshooting__tabs',
				'.ran-booster-admin .ran-booster-activity__details',
				'border: 1px solid var(--ran-booster-border);',
				'--ran-booster-brand-surface: #10364e;',
				'--ran-booster-link: var(--ran-booster-color-blue-400);',
				'--ran-booster-status-pending: var(--ran-booster-link-strong);',
				'--ran-booster-color-neutral-300: #c3c4c7;',
				'--ran-booster-border: var(--ran-booster-color-neutral-300);',
				'--ran-booster-surface-subtle: var(--ran-booster-color-neutral-100);',
				'--ran-booster-surface-info: var(--ran-booster-color-blue-100);',
				'--ran-booster-color-red-500: #a00;',
				'--ran-booster-table-cell-padding-block: var(--ran-booster-space-8);',
				'[data-ran-booster-badge]',
				'.ran-booster-dialog__header {',
				'.ran-booster-repository-picker {',
				'overflow: hidden;',
			)
		);
		self::assert_omits_all(
			$css,
			array(
				'.ran-booster-admin .ran-booster-masthead',
				'.ran-booster-admin .ran-booster-brand',
				'ran-booster-secondary-nav',
				'ran-booster-package-activity',
				'--ran-booster-status-neutral:',
				'--ran-booster-danger:',
				'--ran-booster-text-success:',
				'--ran-booster-color-neutral-25:',
				'--ran-booster-color-neutral-50:',
				'--ran-booster-color-blue-50:',
				'--ran-booster-color-blue-75:',
				'--ran-booster-color-blue-200:',
				'--ran-booster-color-blue-600:',
				'--ran-booster-accent:',
				'--ran-booster-shell-gradient-start:',
				'--ran-booster-shell-gradient-end:',
				'--ran-booster-welcome-cream:',
				'--ran-booster-welcome-body:',
				'--ran-booster-welcome-hover:',
				'--ran-booster-color-green-600:',
				'--ran-booster-color-red-600:',
				'--ran-booster-overlay:',
				'.ran-booster-badge--error',
				"\n.wp-core-ui .button-delete",
				"\n.notice-info {",
				'.ran-booster-admin .theme-screenshot .content',
				'.ran-booster-admin .ran-booster-welcome-panel',
				"\n.ran-booster-credential-modal {",
				"\n.ran-booster-troubleshooting__tabs {",
				'.ran-booster-admin .ran-booster-activity__table',
				'.ran-booster-dialog {',
				'.ran-booster-repository-picker-modal',
				'.ran-booster-repository-picker-portal',
				'body.ran-booster-repository-picker-open',
			)
		);
		self::assertMatchesRegularExpression( '/:is\(\.ran-booster-admin, \.ran-booster-ui-dialog-portal\)\s+\.ran-booster-credential-modal__form/', $css );
		self::assertSame( 1, substr_count( $css, 'rgb(0 0 0 / 60%)' ) );
	}

	public function test_admin_stylesheet_components_keep_cascade_order_and_native_button_scope(): void {
		self::assertSame(
			array(
				'00-foundations.css',
				'10-buttons.css',
				'15-enhanced-mutations.css',
				'20-repository-picker.css',
				'25-admin-primitives.css',
				'40-tables-and-pills.css',
				'30-provider-cards.css',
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
		self::assertMatchesRegularExpression( '/\\.ran-booster-button--danger\\.is-solid \\{\\s+--wp-ui-button-background-color: var\\(\\s+--wpds-color-background-interactive-error-strong\\s+\\);\\s+--wp-ui-button-background-color-active: var\\(\\s+--wpds-color-background-interactive-error-strong-active\\s+\\);/', $buttons );
		self::assertMatchesRegularExpression( '/\\.ran-booster-button--danger\\.is-outline \\{\\s+--wp-ui-button-border-color: var\\(--wpds-color-stroke-interactive-error\\);[\\s\\S]+--wp-ui-button-foreground-color: var\\(\\s+--wpds-color-foreground-interactive-error\\s+\\);/', $buttons );
		self::assertMatchesRegularExpression( '/\.button-update-package[\s\S]*\.ran-booster-update-is-active/', $buttons );
		self::assert_omits_all( $buttons, array( 'var(--ran-booster-danger', '.button-delete', "\n.wp-core-ui .button-delete" ) );
	}

	public function test_section_navigation_shows_a_css_only_scroll_affordance_where_it_overflows(): void {
		$css   = $this->asset( 'ran-booster/00-foundations.css' );
		$shell = $this->asset( 'ran-admin-shell.css' );

		// The Shell stylesheet is vendored and generated: the hint must not live there.
		self::assert_omits_all( $shell, array( 'mask-image', 'animation-timeline' ) );
		self::assert_contains_all( $css, array( '@supports (animation-timeline: scroll()) {', 'animation-timeline: scroll(self inline), scroll(self inline);' ) );
		self::assertStringNotContainsString( 'transition: mask', $css );
		self::assertMatchesRegularExpression( '/@property --ran-booster-nav-fade-start \{\s*syntax: "<length>";\s*inherits: false;\s*initial-value: 0px;/', $css );
		self::assertMatchesRegularExpression( '/@property --ran-booster-nav-fade-end \{\s*syntax: "<length>";\s*inherits: false;\s*initial-value: 0px;/', $css, 'No overflow means no timeline and a zero-width fade.' );
		self::assertMatchesRegularExpression( '/animation-range:\s*0 24px,\s*calc\(100% - 24px\) 100%;/', $css );
		// Dimmed, never hidden: the partly visible item stays readable, and the hint takes no layout.
		self::assertMatchesRegularExpression( '/mask-image: linear-gradient\(\s*to right,\s*color-mix\(in srgb, black 35%, transparent\) 0,/', $css );
		self::assertMatchesRegularExpression( '/color-mix\(in srgb, black 35%, transparent\) 100%/', $css );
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
		self::assert_contains_all( $shell, array( '--ran-admin-shell-nav-hover-indicator: #73849e;', '.ran-admin-shell__navigation > a:not([aria-current="page"]):hover' ) );
	}

	public function test_status_pills_are_badges_and_the_legacy_tile_utilities_are_gone(): void {
		$component = $this->asset( 'ran-booster/40-tables-and-pills.css' );

		self::assertFileDoesNotExist( dirname( __DIR__, 2 ) . '/assets/ran-booster/35-status-utilities.css' );
		self::assertStringNotContainsString( 'notice notice-warning inline ran-booster-debug-capture__scope', $this->view( 'debug-capture.php' ) );
		self::assertStringContainsString( "StatusBadge::for_intent( (string) \$prominent_status['label'], \\RAN\\Admin\\Component\\StatusBadge::intent_for( (string) \$prominent_status['tone'] ), \$prominent_status_activity ? array( 'data-ran-booster-activity-badge' => '' ) : array() )", $this->view( 'packages/index.php' ) );
		self::assertStringContainsString( 'Stored · Validity checked on use', $this->source( 'RAN/Admin/ProviderProfileListPresenter.php' ) );
		self::assertStringContainsString( 'ran-booster-delete-credential-package-link', $this->view( 'provider/credentials.php' ) );
		self::assertStringNotContainsString( '.ran-booster-badge', $component );
		self::assertStringContainsString( '[data-ran-booster-badge]', $component );
		self::assertStringNotContainsString( '.ran-booster-admin .ran-booster-deployment-state {', $this->asset( 'ran-booster/50-troubleshooting-and-activity.css' ) );
	}

	public function test_callout_tones_use_semantic_backgrounds(): void {
		$onboarding = $this->asset( 'ran-booster-onboarding.css' );

		// Unavailable credentials are neutral: no warning strip, and no grey fill on the card.
		self::assertStringNotContainsString( '.ran-booster-portability__credential-decision-state--unavailable', $onboarding );
		self::assertDoesNotMatchRegularExpression( '/credential-card--unavailable\s*\{[^}]*background:/', $onboarding );
		self::assertMatchesRegularExpression( '/\.ran-booster-portability__credential-reason\s*\{[^}]*font-size:\s*var\(--ran-booster-font-size-md\)/', $onboarding );
		// Controls on the grey panel use the stronger neutral so their borders reach 3:1.
		self::assertMatchesRegularExpression( '/\.ran-booster-portability__mode\s*\{[^}]*border:\s*1px solid var\(--ran-booster-color-neutral-450\)/', $onboarding );
		self::assertStringNotContainsString( 'ran-booster-troubleshooting__core-updates', $this->asset( 'ran-booster/50-troubleshooting-and-activity.css' ) );
	}

	/**
	 * Every text size must come from the shared type scale rather than raw lengths.
	 */
	public function test_headings_take_their_size_from_the_shared_type_scale(): void {
		$allowed   = array(
			'ran-booster-overview-package-count' => 'Stat numeral, not a heading.',
			'ran-admin-shell-footer__wordmark'   => 'Vendored admin shell footer, generated from its own package; change it upstream.',
			'ran-admin-shell-footer__plugin'     => 'Vendored admin shell footer, generated from its own package; change it upstream.',
		);
		$offenders = array();

		foreach ( $this->asset_stylesheets() as $file ) {
			// The foundations define the shared type scale.
			if ( str_ends_with( $file, '00-foundations.css' ) ) {
				continue;
			}
			foreach ( $this->stylesheet_rules( $file ) as $rule ) {
				if ( 1 === preg_match( '/font-size:\s*[0-9.]+(?:px|em|rem)\b/', $rule['body'] )
					&& ! self::selector_contains_any( $rule['selector'], array_keys( $allowed ) )
				) {
					$offenders[] = basename( $file ) . ': ' . $rule['selector'];
				}
			}
		}

		self::assertSame( array(), $offenders, 'Every text size must use the --ran-booster-font-size-* tokens (the WordPress design-system 20 / 15 / 13 / 12 scale); only icon glyphs and the listed readouts may use a raw size.' );
	}

	/**
	 * Every full-border rule must take its radius from the shared surface block,
	 * so a new framed box cannot ship square. Entries below are intentional.
	 */
	public function test_every_framed_surface_takes_its_radius_from_the_shared_block(): void {
		$primitives = $this->asset( 'ran-booster/25-admin-primitives.css' );
		$start      = strpos( $primitives, '/* surface-radius:start */' );
		$end        = strpos( $primitives, '/* surface-radius:end */' );
		self::assertNotFalse( $start );
		self::assertNotFalse( $end );
		$shared = substr( $primitives, $start, $end - $start );

		$allowed   = array(
			'ran-booster-data-table'          => 'Table inside the rounded data-table-wrap.',
			'ran-booster-panel'               => 'Panel radius is declared with its card profile.',
			'ran-booster-card'                => 'Native Card fallback declares the card radius.',
			'ran-booster-summary-grid'        => 'Summary grid declares its own radius.',
			'ran-booster-ui-disclosure'       => 'Public Disclosure fallback uses the WordPress UI radius.',
			'ran-booster-provider-section'    => 'Provider sections are Cards with their own profile.',
			'ran-booster-onboarding__storage' => 'Declared with the panel profile.',
			'ran-booster-portability__flow'   => 'Declared with the panel profile.',
		);
		$offenders = array();

		foreach ( $this->asset_stylesheets() as $file ) {
			foreach ( $this->stylesheet_rules( $file ) as $rule ) {
				if ( 1 !== preg_match( '/(?:^|[;\s])border:\s*(?!0|none)[^;]*\d+px/', $rule['body'] ) || str_contains( $rule['body'], 'radius' ) ) {
					continue;
				}
				if ( preg_match_all( '/\.(ran-booster-(?!admin\b)[a-z0-9_-]+)/', $rule['selector'], $classes ) > 0 ) {
					foreach ( array_unique( $classes[1] ) as $class ) {
						if ( str_contains( $shared, '.' . $class ) || isset( $allowed[ $class ] ) ) {
							continue 2;
						}
					}
				}
				$offenders[] = basename( $file ) . ': ' . $rule['selector'];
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
		$allowed_files     = array( 'ran-admin-shell.css' => 'Standalone shell sheet with its own fallbacks; its button radius follows core buttons.' );
		$allowed_selectors = array( 'ran-booster-status-dot' => 'Status dot circle, owned by the status indicator rules.' );
		$token_pattern     = '/var\(--ran-booster-radius-(?:card|inset|control|circle|pill)\)|var\(--wpds-border-radius-[a-z0-9]+\)|\b0\b|revert-layer|inherit/';
		$offenders         = array();

		foreach ( $this->asset_stylesheets() as $file ) {
			if ( isset( $allowed_files[ basename( $file ) ] ) ) {
				continue;
			}
			foreach ( $this->stylesheet_rules( $file ) as $rule ) {
				if ( ! preg_match_all( '/(?<![\w-])border(?:-[a-z]+)*-radius\s*:\s*([^;]+)/', $rule['body'], $values )
					|| self::selector_contains_any( $rule['selector'], array_keys( $allowed_selectors ) )
				) {
					continue;
				}
				foreach ( $values[1] as $value ) {
					if ( '' !== trim( (string) preg_replace( $token_pattern, '', $value ) ) ) {
						$offenders[] = basename( $file ) . ': ' . $rule['selector'] . ' => ' . trim( $value );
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
		$retired  = array(
			'ran-booster-pill',
			'advanced-source-summary__badge',
			'data-ran-booster-ui-badge',
			'data-ran-booster-static-badge',
			'ran-booster-tile',
			'ran-booster-status-dot',
			'ran-booster-package-row__state-value',
		);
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
				foreach ( $retired as $token ) {
					if ( str_contains( $source, $token ) ) {
						$offences[] = basename( $file ) . ': retired ' . $token;
					}
				}
				// The retired dot-and-text status class, not the --ran-booster-status-* tokens.
				if ( 1 === preg_match( '/(?<![\w-])ran-booster-status(?:--[a-z]+)?(?![\w-])/', $source ) ) {
					$offences[] = basename( $file ) . ': retired ran-booster-status dot class';
				}
				// Tone strings such as ran-booster-badge--error are presenter data, never a class on an element.
				if ( str_ends_with( $file, '.php' ) && 1 === preg_match( '/(?<![\w-])ran-booster-badge(?![\w-])/', $source ) ) {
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
		$allowed                    = array(
			'ran-booster-source-choice__radio'     => 'Native-looking radio control inside a source choice.',
			'ran-booster-settings__switch-control' => 'Fallback for the public Switch control.',
			'ran-booster-provider-task-tab__source-indicator' => 'Decoration on a navigation tab; the link carries screen-reader text.',
			'ran-admin-shell__version'             => 'Vendored admin shell, generated from its own package; change it upstream.',
		);
		$pill_radius                = '/(?:^|[;\s])border(?:-[a-z]+)*-radius:\s*(?:[^;]*\b(?:999|9999|100)px|[^;]*\b50rem|50%|100%|var\(--ran-booster-radius-(?:pill|circle|badge)\))/';
		$repaint                    = '/(?:^|[;\s])(?:background|border|color|padding|font)(?:-[a-z]+)*:/';
		$forced_colors_badge_border = '/\A\s*border:\s*1px solid CanvasText;\s*border-radius:\s*var\(--wpds-border-radius-sm\);\s*\z/';
		$offenders                  = array();

		foreach ( $this->asset_stylesheets() as $file ) {
			foreach ( $this->stylesheet_rules( $file ) as $rule ) {
				$selector = $rule['selector'];
				if ( ( str_contains( $selector, 'data-ran-booster-badge' ) || str_contains( $selector, 'ran-wp-ui-badge' ) ) && 1 === preg_match( $repaint, $rule['body'] ) ) {
					if ( '.ran-wp-ui-badge' === $selector && 1 === preg_match( $forced_colors_badge_border, $rule['body'] ) ) {
						continue;
					}
					$offenders[] = basename( $file ) . ': repaints the Badge: ' . $selector;
				}
				if ( 1 !== preg_match( $pill_radius, $rule['body'] ) ) {
					continue;
				}
				if ( preg_match_all( '/\.(ran-[a-z0-9_-]+)/', $selector, $classes ) > 0 ) {
					foreach ( $classes[1] as $class ) {
						if ( isset( $allowed[ $class ] ) ) {
							continue 2;
						}
					}
				}
				$offenders[] = basename( $file ) . ': pill or dot shape: ' . $selector;
			}
		}

		self::assertSame( array(), $offenders, 'Status and label pills are the public Badge only. Use StatusBadge, or allow a non-label shape here with a reason.' );
	}

	/**
	 * Booster Core retires Dashicons across its views and admin PHP components in favor of AdminIcon and NoticeIcon.
	 */
	public function test_dashicons_are_retired_from_admin_php_and_views(): void {
		$files     = $this->php_files_in( array( 'views', 'RAN/Admin' ) );
		$offenders = array();

		foreach ( $files as $relative ) {
			if ( 1 === preg_match( '/dashicons-[a-z0-9-]+/i', $this->source( $relative ) ) ) {
				$offenders[] = $relative;
			}
		}

		self::assertGreaterThan( 50, count( $files ) );
		self::assertSame( array(), $offenders, 'Dashicon classes must not remain in views/ or RAN/Admin/; use AdminIcon or NoticeIcon.' );
	}

	public function test_sticky_sidebars_and_focus_targets_clear_the_sticky_admin_shell(): void {
		$primitives = $this->asset( 'ran-booster/25-admin-primitives.css' );
		self::assert_contains_all(
			$primitives,
			array(
				"--ran-booster-sticky-top: calc(\n\t\tvar(--ran-booster-shell-offset, 176px) + var(--ran-booster-space-16)\n\t);",
				'--ran-admin-shell-scroll-margin: var(--ran-booster-sticky-top);',
				".ran-admin-shell ~ .ran-booster-admin :focus {\n\tscroll-margin-block-start: calc(\n\t\tvar(--ran-booster-sticky-top) + var(--ran-booster-space-24) * 3\n\t);\n}",
			)
		);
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

		self::assert_contains_all( $this->asset( 'ran-booster.js' ), array( "'--ran-booster-shell-offset'", "box: 'border-box'" ) );
	}

	/**
	 * No Booster screen prints WordPress `.nav-tab` markup, so no stylesheet styles it.
	 */
	public function test_stylesheets_do_not_style_wordpress_nav_tabs(): void {
		$stylesheets = $this->asset_stylesheets();
		self::assertContains( dirname( __DIR__, 2 ) . '/assets/ran-booster/25-admin-primitives.css', $stylesheets );

		$offenders = array();
		foreach ( $stylesheets as $file ) {
			if ( str_contains( $this->read_path( $file ), 'nav-tab' ) ) {
				$offenders[] = basename( $file );
			}
		}

		self::assertSame( array(), $offenders );
	}

	public function test_admin_primitives_own_shared_headings_and_credential_dialog_chrome(): void {
		$primitives      = $this->asset( 'ran-booster/25-admin-primitives.css' );
		$provider        = $this->view( 'provider.php' ) . $this->view( 'provider/overview.php' );
		$modals          = $this->view( 'provider/modals.php' );
		$provider_styles = $this->asset( 'ran-booster/30-provider-cards.css' );
		$picker_script   = $this->asset( 'ran-booster-repository-picker.js' );
		$picker_styles   = $this->asset( 'ran-booster/20-repository-picker.css' );

		self::assert_contains_all(
			$primitives,
			array(
				'.ran-booster-admin h2.ran-booster-page-heading__title {',
				'.ran-booster-admin .ran-booster-page-shell {',
				'.ran-booster-admin .ran-booster-page-shell__header {',
				'.ran-booster-admin .ran-booster-page-shell__body {',
				'.ran-booster-admin .ran-booster-section__title {',
				'.ran-booster-dialog__title {',
			)
		);
		self::assertStringNotContainsString( '.ran-booster-dialog__surface {', $primitives );
		self::assertStringNotContainsString( '.ran-booster-dialog {', $primitives );
		self::assertStringContainsString( 'ran-booster-page-heading__title', $provider );
		self::assertStringContainsString( 'ran-booster-section__title', $provider );
		self::assertStringContainsString( 'ran-booster-page-heading__title', $this->view( 'portability.php' ) );
		self::assertStringContainsString( 'ran-booster-page-shell ran-booster-onboarding', $this->view( 'onboarding.php' ) );
		foreach ( array( 'documentation', 'troubleshooting' ) as $screen ) {
			$view = $this->view( $screen . '.php' );
			self::assertStringContainsString( 'ran-booster-page-heading__title', $view, $screen );
			self::assertStringContainsString( 'ran-booster-page-shell ran-booster-' . $screen, $view, $screen );
			self::assertStringContainsString( 'ran-booster-page-shell__body', $view, $screen );
		}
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
		self::assert_contains_all(
			$css,
			array(
				':root {',
				'--ran-booster-layer-modal: 100000;',
				'--ran-booster-shadow-surface:',
				'--ran-booster-shadow-modal:',
				'@media screen and (max-width: 480px)',
				'@media screen and (max-width: 782px)',
				'@media screen and (max-width: 1100px)',
			)
		);
		self::assert_omits_all(
			$css,
			array(
				'--ran-booster-shadow-delete-button:',
				'--ran-booster-danger-strong:',
				'--ran-booster-danger-hover-border:',
				'--ran-booster-radius-surface:',
				'--ran-booster-radius-badge:',
				'--ran-booster-surface-muted:',
				'--ran-booster-code-surface:',
				'--ran-booster-surface-info-hover:',
				'--ran-booster-danger-border:',
				'--ran-booster-danger-hover:',
			)
		);
		self::assertSame( 1, substr_count( $css, '#fff' ) );
		self::assertSame( 0, preg_match_all( '/(?:#[0-9a-f]{3,8}|rgb\\()/i', $component_css ) );
	}

	public function test_satellite_styles_use_shared_foundations_and_logical_properties(): void {
		$onboarding    = $this->asset( 'ran-booster-onboarding.css' );
		$documentation = $this->asset( 'ran-booster-documentation.css' );
		$base          = $this->view( 'base.php' );

		self::assertSame( 0, preg_match_all( '/(?:#[0-9a-f]{3,8}|rgb\\()/i', $onboarding ) );
		self::assertSame( 0, preg_match_all( '/(?:#[0-9a-f]{3,8}|rgb\\()/i', $documentation ) );
		self::assertStringNotContainsString( 'var(--ran-booster-shadow-surface)', $onboarding );
		self::assertStringContainsString( 'var(--ran-booster-shadow-surface)', $this->asset( 'ran-booster/25-admin-primitives.css' ) );
		self::assert_contains_all( $onboarding, array( 'border-inline-start:', '@media screen and (max-width: 782px)' ) );
		self::assert_contains_all( $documentation, array( 'margin-inline-start:', '@media screen and (max-width: 600px)' ) );
		self::assertMatchesRegularExpression( '/\.ran-booster-admin \.ran-booster-onboarding__progress-segment \{\s*box-sizing: border-box;/', $onboarding );

		$base_complete          = strpos( $onboarding, ".ran-booster-admin .ran-booster-onboarding__progress-segment.is-complete {\n\tborder: 0;" );
		$forced_colors_complete = strpos( $onboarding, ".ran-booster-admin .ran-booster-onboarding__progress-segment.is-complete {\n\t\tborder: 3px solid Highlight;" );
		self::assertIsInt( $base_complete );
		self::assertIsInt( $forced_colors_complete );
		self::assertGreaterThan( $base_complete, $forced_colors_complete, 'Forced-colors onboarding progress rules must appear after the base border: 0 rule.' );
		self::assert_contains_all( $base, array( "require __DIR__ . '/generated/ran-admin-shell-footer.php';", '$ran_admin_shell_footer = array(', "'name'    => __( 'Booster', 'ran-booster' )," ) );
		self::assert_omits_all( $base, array( 'ran-booster-footer', 'Copyright ©', 'style="text-align: center;' ) );
	}

	public function test_booster_footer_stays_in_normal_flow_beside_the_wordpress_footer(): void {
		$cards = $this->asset( 'ran-booster/30-provider-cards.css' );
		$shell = $this->asset( 'ran-admin-shell.css' );
		self::assertStringNotContainsString( '.ran-booster-footer', $cards );
		if ( 1 !== preg_match( '/\.ran-admin-shell-footer \{([^}]*)\}/', $shell, $rule ) ) {
			self::fail( 'The synced Admin Shell footer rule is missing.' );
		}
		// The footer is an in-flow block of the page wrapper: no offsets or removal from flow.
		self::assert_contains_all( $rule[1], array( 'clear: both;', 'display: flex;' ) );
		self::assertSame( 0, preg_match( '/position:\s*(?:absolute|fixed|sticky)|(?:inset|top|bottom|left|right|transform|display:\s*none)/', $rule[1] ) );
		// Nothing outside print styles repositions or hides WordPress's own footer.
		$sources = glob( dirname( __DIR__, 2 ) . '/assets/ran-booster/*.css' );
		self::assertIsArray( $sources );
		foreach ( $sources as $file ) {
			self::assertDoesNotMatchRegularExpression( '/#wpfooter\s*[,{]/', $this->raw_asset( 'ran-booster/' . basename( $file ) ), basename( $file ) );
		}
		self::assertDoesNotMatchRegularExpression( '/#wpfooter\s*[,{]/', $shell, 'ran-admin-shell.css' );
		// The shared footer partial is the last block inside the page wrapper, so a view that leaves a container open or closed cannot detach it.
		self::assertSame( 1, preg_match( '/require __DIR__ \. \'\/generated\/ran-admin-shell-footer\.php\';\s*\?>\s*<\/div>\s*<\?php/s', $this->view( 'base.php' ) ) );
		self::assertStringNotContainsString( '<footer', $this->view( 'generated/ran-admin-shell-footer.php' ) );
		self::assertStringNotContainsString( 'contentinfo', $this->view( 'generated/ran-admin-shell-footer.php' ) );
	}

	public function test_de_emphasised_text_uses_a_colour_token_not_element_opacity(): void {
		$release = $this->asset( 'ran-booster-release-management.css' );

		self::assertSame( 1, preg_match( '/\.ran-booster-release-candidate:has\(input:disabled\)\s*\{([^}]*)\}/', $release, $disabled ) ? 1 : 0 );
		self::assertStringNotContainsString( 'opacity', $disabled[1] ?? '' );
		self::assertStringContainsString( 'color: var(--ran-booster-text-subtle)', $disabled[1] ?? '' );

		// The removed lifecycle container stays absent from the webhook stylesheet.
		self::assertStringNotContainsString( '.ran-booster-repository-webhook-lifecycle', $this->asset( 'ran-booster-repository-webhook-management.css' ) );
	}

	public function test_converted_markup_draws_buttons_with_the_static_button_and_never_core_classes(): void {
		$root = dirname( __DIR__, 2 );
		$js   = glob( $root . '/assets/*.js' );
		self::assertIsArray( $js );
		$files = array_merge(
			array_map( static fn ( string $path ): string => substr( $path, strlen( $root ) + 1 ), $js ),
			$this->php_files_in( array( 'views', 'RAN' ) )
		);

		$scanned = 0;
		foreach ( $files as $file ) {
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

	public function test_views_contain_zero_raw_inline_svg_elements(): void {
		$files     = $this->php_files_in( array( 'views' ) );
		$offenders = array();

		foreach ( $files as $relative ) {
			if ( 'views/generated/ran-admin-shell-footer.php' === $relative ) {
				continue;
			}
			if ( 1 === preg_match( '/<svg\b/i', $this->source( $relative ) ) ) {
				$offenders[] = $relative;
			}
		}

		self::assertGreaterThan( 20, count( $files ) );
		self::assertStringContainsString( '<svg class="ran-admin-shell-footer__rocket"', $this->source( 'views/generated/ran-admin-shell-footer.php' ), 'Generated Admin Shell footer exemption must stay tied to its vendored SVG.' );
		self::assertSame( array(), $offenders, 'All inline SVGs in handwritten views/ must render through AdminIcon or NoticeIcon.' );
	}

	/** @return list<string> */
	private function asset_stylesheets(): array {
		$stylesheets = glob( dirname( __DIR__, 2 ) . '/assets/{ran-booster/*.css,*.css}', GLOB_BRACE );

		return false === $stylesheets ? array() : $stylesheets;
	}

	/** @return list<array{selector: string, body: string}> */
	private function stylesheet_rules( string $file ): array {
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $this->read_path( $file ) );
		if ( ! preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $matches, PREG_SET_ORDER ) ) {
			return array();
		}

		$rules = array();
		foreach ( $matches as $match ) {
			$rules[] = array(
				'selector' => trim( (string) preg_replace( '/\s+/', ' ', $match[1] ) ),
				'body'     => $match[2],
			);
		}

		return $rules;
	}

	/**
	 * @param list<string> $directories
	 * @return list<string>
	 */
	private function php_files_in( array $directories ): array {
		$root  = dirname( __DIR__, 2 );
		$files = array();

		foreach ( $directories as $directory ) {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $root . '/' . $directory, \FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $iterator as $file ) {
				if ( $file instanceof \SplFileInfo && 'php' === $file->getExtension() ) {
					$files[] = substr( $file->getPathname(), strlen( $root ) + 1 );
				}
			}
		}

		return $files;
	}

	/** @param list<string> $tokens */
	private static function selector_contains_any( string $selector, array $tokens ): bool {
		foreach ( $tokens as $token ) {
			if ( str_contains( $selector, $token ) ) {
				return true;
			}
		}

		return false;
	}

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
			if ( self::selector_contains_any( $match, array_keys( self::NATIVE_BUTTON_ALLOWLIST ) ) ) {
				continue;
			}
			$found[] = $match;
		}

		return $found;
	}
}
