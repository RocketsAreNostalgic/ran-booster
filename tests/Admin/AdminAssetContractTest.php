<?php
/**
 * Contract tests for admin stylesheet scoping, cascade order, token invariants, badges, buttons, and icons.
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

	public function test_admin_stylesheet_components_keep_cascade_order_scoping_and_no_global_bleed(): void {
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

		$css           = $this->asset( 'ran-booster.css' );
		$component_css = preg_replace( '/\\A[\\s\\S]*?:root \\{[\\s\\S]*?\\n\\}\\n/', '', $css );

		self::assertIsString( $component_css );
		self::assertStringContainsString( ':root {', $css );
		self::assertMatchesRegularExpression( '/:is\(\.ran-booster-admin, \.ran-booster-ui-dialog-portal\)\s+\.ran-booster-credential-modal__form/', $css );
		self::assert_omits_all(
			$css,
			array(
				"\n.wp-core-ui .button-delete",
				"\n.notice-info {",
				"\n.ran-booster-credential-modal {",
				"\n.ran-booster-troubleshooting__tabs {",
			)
		);

		// Component and satellite stylesheets must consume tokens rather than raw color literals.
		self::assertSame( 0, preg_match_all( '/(?:#[0-9a-f]{3,8}|rgb\\()/i', $component_css ) );
		self::assertSame( 0, preg_match_all( '/(?:#[0-9a-f]{3,8}|rgb\\()/i', $this->asset( 'ran-booster-onboarding.css' ) ) );
		self::assertSame( 0, preg_match_all( '/(?:#[0-9a-f]{3,8}|rgb\\()/i', $this->asset( 'ran-booster-documentation.css' ) ) );

		// No Booster stylesheet bleeds into WordPress core nav tabs, and non-print stylesheets never touch #wpfooter.
		$stylesheets = $this->asset_stylesheets();
		self::assertContains( dirname( __DIR__, 2 ) . '/assets/ran-booster/25-admin-primitives.css', $stylesheets );
		$nav_tab_offenders = array();
		foreach ( $stylesheets as $file ) {
			$contents = $this->read_path( $file );
			if ( str_contains( $contents, 'nav-tab' ) ) {
				$nav_tab_offenders[] = basename( $file );
			}
			if ( 'ran-booster-documentation.css' !== basename( $file ) ) {
				self::assertDoesNotMatchRegularExpression( '/#wpfooter\s*[,{]/', $contents, basename( $file ) );
			}
		}
		self::assertSame( array(), $nav_tab_offenders );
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

		self::assertSame( array(), $offenders, 'Every text size must use the --ran-booster-font-size-* tokens.' );
	}

	/**
	 * Every full-border rule must take its radius from the shared surface block.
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

		self::assertSame( array(), $offenders, 'These full-border rules have no radius.' );
	}

	/**
	 * Every corner radius names a shared token.
	 */
	public function test_every_radius_value_comes_from_a_shared_token(): void {
		$allowed_files     = array( 'ran-admin-shell.css' => 'Standalone shell sheet with its own fallbacks.' );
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

		self::assertSame( array(), $offenders, 'Every border radius must use a shared radius token.' );
	}

	/**
	 * Status pills are one static public Badge rendered through StatusBadge.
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
				if ( 1 === preg_match( '/(?<![\w-])ran-booster-status(?:--[a-z]+)?(?![\w-])/', $source ) ) {
					$offences[] = basename( $file ) . ': retired ran-booster-status dot class';
				}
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
	 * No stylesheet draws its own pill or status dot, and no rule repaints the Badge.
	 */
	public function test_no_stylesheet_draws_a_custom_pill_or_repaints_the_badge(): void {
		$allowed                    = array(
			'ran-booster-source-choice__radio'     => 'Native-looking radio control inside a source choice.',
			'ran-booster-settings__switch-control' => 'Fallback for the public Switch control.',
			'ran-booster-provider-task-tab__source-indicator' => 'Decoration on a navigation tab; the link carries screen-reader text.',
			'ran-booster-popover__trigger'         => 'Circular info-hint trigger button (and paired no-JS <summary> fallback).',
			'ran-booster-popover__close'           => 'Circular close button inside the Popover header.',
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

		self::assertSame( array(), $offenders, 'Status and label pills are the public Badge only.' );
	}

	/**
	 * Booster Core retires Dashicons and raw inline SVGs in favor of AdminIcon and NoticeIcon.
	 */
	public function test_dashicons_and_raw_inline_svgs_are_retired_from_admin_php_and_views(): void {
		$admin_files = $this->php_files_in( array( 'views', 'RAN/Admin' ) );
		$dashicons   = array();
		$raw_svgs    = array();

		foreach ( $admin_files as $relative ) {
			$source = $this->source( $relative );
			if ( 1 === preg_match( '/dashicons-[a-z0-9-]+/i', $source ) ) {
				$dashicons[] = $relative;
			}
			if ( str_starts_with( $relative, 'views/' ) && 'views/generated/ran-admin-shell-footer.php' !== $relative && 1 === preg_match( '/<svg\b/i', $source ) ) {
				$raw_svgs[] = $relative;
			}
		}

		self::assertGreaterThan( 50, count( $admin_files ) );
		self::assertSame( array(), $dashicons, 'Dashicon classes must not remain in views/ or RAN/Admin/.' );
		self::assertSame( array(), $raw_svgs, 'All inline SVGs in handwritten views/ must render through AdminIcon or NoticeIcon.' );
		self::assertStringContainsString( '<svg class="ran-admin-shell-footer__rocket"', $this->source( 'views/generated/ran-admin-shell-footer.php' ) );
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
