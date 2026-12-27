<?php
/**
 * Unit and rendered-view tests for the shared Popover disclosure component and migrated view hints.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\{NoticeIcon, Popover};
use RAN\Tests\Support\AssertsMarkupStrings;

/** Verifies Popover fallback markup, escaping, translation preservation, and visible decision-copy invariants. */
final class PopoverTest extends TestCase {
	use AssertsMarkupStrings;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_admin_test_translations'] );
	}

	public function test_the_no_javascript_fallback_is_a_closed_native_disclosure_with_a_named_toggle(): void {
		$html = Popover::markup( 'About captured events', '<p>Background.</p>' );

		self::assertSame(
			'<details class="ran-booster-popover" data-ran-booster-popover data-ran-booster-popover-close-label="Close">'
			. '<summary class="ran-booster-popover__toggle">' . NoticeIcon::status_markup( 'info', 'ran-booster-popover__icon', 18 ) . '<span class="screen-reader-text">About captured events</span></summary>'
			. '<div class="ran-booster-popover__content" data-ran-booster-popover-content><p>Background.</p></div>'
			. '</details>',
			$html
		);
		// Closed by default and id-free so enhanced popovers never duplicate or dangle aria-describedby.
		self::assert_omits_all( $html, array( ' open', 'id=' ) );
	}

	public function test_the_label_and_close_label_are_escaped_and_content_is_passed_through(): void {
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Close'] = 'Fermer "x"';
		$html = Popover::markup( 'A <b>"label"</b> & more', '<p>Already <code>escaped</code> &amp; safe.</p>' );

		self::assert_contains_all(
			$html,
			array(
				'<span class="screen-reader-text">A &lt;b&gt;&quot;label&quot;&lt;/b&gt; &amp; more</span>',
				'data-ran-booster-popover-close-label="Fermer &quot;x&quot;"',
				'<p>Already <code>escaped</code> &amp; safe.</p>',
			)
		);
		self::assertStringNotContainsString( '<b>', $html );
	}

	public function test_print_prints_the_same_markup(): void {
		ob_start();
		Popover::print( 'Label', '<p>Text</p>' );
		self::assertSame( Popover::markup( 'Label', '<p>Text</p>' ), ob_get_clean() );
	}

	/**
	 * The migrated hints keep their existing msgids, each appears once inside a
	 * popover in its rendered view, and only background moved: the strings that
	 * must stay visible render outside any popover.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_migrated_views_keep_msgids_and_leave_decision_copy_visible(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$views_dir     = dirname( __DIR__, 2 ) . '/views/';
		$render_debug  = static function ( string $state ) use ( $views_dir ): string {
			$debug_capture = array( 'state' => $state );
			ob_start();
			require $views_dir . 'debug-capture.php';
			unset( $debug_capture );
			return (string) ob_get_clean();
		};
		$debug_moved   = array(
			array(
				'msgid'       => 'Booster events also go to PHP’s error log when %1$s and %2$s are enabled. The capture holds Booster events only, not PHP errors.',
				'rendered'    => 'Booster events also go to PHP’s error log when WP_DEBUG and WP_DEBUG_LOG are enabled. The capture holds Booster events only, not PHP errors.',
				'translation' => 'Translated log popover for %1$s and %2$s.',
				'expected'    => 'Translated log popover for WP_DEBUG and WP_DEBUG_LOG.',
			),
		);
		$debug_visible = array(
			'Starting a new capture replaces any retained capture.',
			'Turn off debugging when done. Review the log privately before sharing it.',
		);
		$views         = array(
			'settings-storage.php'               => array(
				'render' => fn (): string => $this->render_storage_view(
					array(
						'status'        => 'setup_available',
						'can_provision' => true,
						'recovery'      => array(
							'state'     => 'available',
							'message'   => 'Prior storage found.',
							'token'     => str_repeat( 'a', 64 ),
							'can_adopt' => true,
						),
					)
				),
				'moved'  => array(
					array(
						'msgid'       => 'Booster checks a private location and, if it is safe, updates wp-config.php. The encrypted file and its separate database key are created when you save the first credential.',
						'translation' => 'Translated setup popover copy.',
					),
					array(
						'msgid'       => 'This proves decryption, canonical storage and the current registered Git provider credential shape. It does not contact a Git provider or prove that a credential is still active. Reconnecting changes only Booster’s owned wp-config.php pointer; it does not move or delete files.',
						'translation' => 'Translated reconnect popover copy.',
					),
				),
			),
			'settings-storage.php (file-mods)'   => array(
				'render'  => fn (): string => $this->render_storage_view(
					array(
						'status'             => 'setup_available',
						'file_mods_disabled' => true,
						'can_provision'      => false,
					)
				),
				'visible' => array( 'This site does not allow file changes, so Booster cannot change its secure storage.' ),
			),
			'settings-storage.php (reset)'       => array(
				'render'  => fn (): string => $this->render_storage_view(
					array(
						'status'              => 'storage_needs_attention',
						'config_alternatives' => null,
						'recovery'            => array(
							'state'              => 'reset_available',
							'message'            => 'Storage cannot be read.',
							'can_adopt'          => false,
							'can_reset'          => true,
							'reset_confirmation' => 'RESET STORAGE',
						),
					)
				),
				'visible' => array(
					'When you configure credential storage yourself, you are responsible for keeping it private.',
					'Resetting abandons every repository credential and webhook secret',
					'A Transporter Blueprint is not a complete credential backup.',
					'If credentials already exist, move the secrets file together with its matching database key',
				),
			),
			'settings-general.php (normal)'      => array(
				'render'  => fn (): string => $this->render_general_numeric_view( 10 * 1048576 ),
				'moved'   => array(
					array(
						'msgid'       => 'Branch packages have a separate expanded-content ceiling of %1$s MiB (%2$s bytes; 4× the download limit).',
						'rendered'    => 'Branch packages have a separate expanded-content ceiling of 40 MiB (41,943,040 bytes; 4× the download limit).',
						'translation' => 'Translated ceiling %1$s MiB (%2$s bytes).',
						'expected'    => 'Translated ceiling 40 MiB (41,943,040 bytes).',
					),
				),
				'visible' => array( 'Lowering these values does not immediately delete protected records. Pruned records cannot be recovered.' ),
			),
			'settings-general.php (overflow)'    => array(
				'render'  => fn (): string => $this->render_general_numeric_view( PHP_INT_MAX ),
				'visible' => array( 'The derived branch expansion ceiling cannot be calculated on this host.' ),
			),
			'troubleshooting-support-report.php' => array(
				'render'  => static function () use ( $views_dir ): string {
					$troubleshooting      = array();
					$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
					ob_start();
					require $views_dir . 'troubleshooting-support-report.php';
					unset( $troubleshooting, $troubleshooting_base );
					return (string) ob_get_clean();
				},
				'visible' => array( 'The report is not transmitted or logged;' ),
			),
			'debug-capture.php (inactive)'       => array(
				'render'  => static fn (): string => $render_debug( 'inactive' ),
				'moved'   => $debug_moved,
				'visible' => $debug_visible,
			),
			'debug-capture.php (retained)'       => array(
				'render'  => static fn (): string => $render_debug( 'retained' ),
				'moved'   => $debug_moved,
				'visible' => $debug_visible,
			),
			'portability.php'                    => array(
				'render'  => static function () use ( $views_dir ): string {
					ob_start();
					require $views_dir . 'portability.php';
					return (string) ob_get_clean();
				},
				'moved'   => array(
					array(
						'msgid'       => 'Includes managed plugin and theme settings. Optionally add saved credentials.',
						'translation' => 'Translated Blueprint popover copy.',
					),
				),
				'visible' => array(
					'Select only credentials that should be copied. Their permissions have not been assessed.',
					'Only transfer this Blueprint between sites you control.',
					'Booster doesn’t store this password; without it the Blueprint cannot be opened.',
				),
			),
			'portability-review.php'             => array(
				'render'  => static function () use ( $views_dir ): string {
					$portability_review_rows     = array();
					$portability_credential_rows = array(
						array(
							'ordinal'           => 0,
							'provider'          => 'gh',
							'provider_label'    => 'GitHub',
							'label'             => 'Deployment token',
							'decision_required' => true,
							'proposed_count'    => 1,
							'packages'          => array(),
						),
					);
					ob_start();
					require $views_dir . 'portability-review.php';
					unset( $portability_review_rows, $portability_credential_rows );
					return (string) ob_get_clean();
				},
				'visible' => array(
					'Broader permissions are unassessed.',
					'Booster does not check compatibility or installed files. Dependencies are not installed automatically.',
				),
			),
		);

		$count_occurrences = static fn ( array $texts, string $needle ): int => array_sum(
			array_map( static fn ( string $text ): int => substr_count( $text, $needle ), $texts )
		);

		foreach ( $views as $view => $spec ) {
			[ $popovers, $outside ] = $this->partition_popover_text( $spec['render']() );
			$popover_text           = implode( "\n", $popovers );
			foreach ( $spec['visible'] ?? array() as $string ) {
				self::assertStringContainsString( $string, $outside, $view . ' keeps this visible outside any popover: ' . $string );
				self::assertStringNotContainsString( $string, $popover_text, $view . ' does not move this into a popover: ' . $string );
			}
			$moved_cases = $spec['moved'] ?? array();
			if ( array() === $moved_cases ) {
				continue;
			}
			$translations = array();
			foreach ( $moved_cases as $case ) {
				$rendered = $case['rendered'] ?? $case['msgid'];
				self::assertSame( 1, $count_occurrences( $popovers, $rendered ), $view . ' renders moved copy once inside a popover: ' . $case['msgid'] );
				self::assertStringNotContainsString( $rendered, $outside, $view . ' does not duplicate moved copy outside popover: ' . $case['msgid'] );
				$translations[ $case['msgid'] ] = $case['translation'];
			}

			$GLOBALS['ran_booster_admin_test_translations']['ran-booster'] = $translations;
			try {
				[ $translated_popovers, $translated_outside ] = $this->partition_popover_text( $spec['render']() );
			} finally {
				unset( $GLOBALS['ran_booster_admin_test_translations']['ran-booster'] );
			}
			foreach ( $moved_cases as $case ) {
				$expected = $case['expected'] ?? $case['translation'];
				self::assertSame( 1, $count_occurrences( $translated_popovers, $expected ), $view . ' translates moved msgid via ran-booster domain: ' . $case['msgid'] );
				self::assertStringNotContainsString( $expected, $translated_outside, $view . ' keeps translated moved copy inside popover: ' . $case['msgid'] );
			}
		}
	}

	/**
	 * Splits rendered HTML into normalized text inside each popover content node
	 * and normalized text rendered outside all popover subtrees.
	 *
	 * @return array{0: list<string>, 1: string}
	 */
	private function partition_popover_text( string $html ): array {
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );

		$popover_nodes = $xpath->query( '//*[@data-ran-booster-popover-content]' );
		self::assertInstanceOf( \DOMNodeList::class, $popover_nodes );
		$popovers = array();
		foreach ( $popover_nodes as $node ) {
			self::assertInstanceOf( \DOMElement::class, $node );
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes this platform-owned property in camelCase.
			$popovers[] = trim( (string) preg_replace( '/\s+/u', ' ', $node->textContent ) );
		}

		$outside_nodes = $xpath->query( '//text()[not(ancestor::*[@data-ran-booster-popover or @data-ran-booster-popover-content])]' );
		self::assertInstanceOf( \DOMNodeList::class, $outside_nodes );
		$outside_chunks = array();
		foreach ( $outside_nodes as $node ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes this platform-owned property in camelCase.
			$outside_chunks[] = $node->nodeValue;
		}

		return array( $popovers, trim( (string) preg_replace( '/\s+/u', ' ', implode( ' ', $outside_chunks ) ) ) );
	}

	/** @param array<string, mixed> $overrides */
	private function render_storage_view( array $overrides ): string {
		$secrets_storage                      = array_replace(
			array(
				'status'              => 'setup_available',
				'reason_code'         => '',
				'message'             => 'Secure storage status.',
				'candidate_path'      => '/private/ran-booster/ran-booster-store.json',
				'path_source'         => 'automatic',
				'can_provision'       => false,
				'action_url'          => 'https://example.test/wp-admin/admin.php?page=ran-booster-settings',
				'manual_preflight'    => null,
				'directory_commands'  => array(),
				'config_alternatives' => null,
				'recovery'            => null,
			),
			$overrides
		);
		$secrets_storage_error                = null;
		$credential_storage_documentation_url = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=documentation#ran-booster-credential-storage';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-storage.php';
		unset( $secrets_storage, $secrets_storage_error, $credential_storage_documentation_url );
		return (string) ob_get_clean();
	}

	private function render_general_numeric_view( int $max_download_bytes ): string {
		$field              = static fn ( bool|int $value ): array => array(
			'value'  => $value,
			'source' => 'default',
			'locked' => false,
			'error'  => null,
		);
		$general_settings   = array(
			'hide_github'           => $field( false ),
			'self_update_discovery' => $field( false ),
			'history_rows'          => $field( 1000 ),
			'history_days'          => $field( 90 ),
			'max_download_bytes'    => $field( $max_download_bytes ),
		);
		$general_feedback   = null;
		$general_errors     = array();
		$general_attempted  = array();
		$github_visibility  = array(
			'hidden'   => false,
			'eligible' => false,
			'reason'   => '',
		);
		$core_update_status = array();
		$general_scope      = 'numeric';
		$general_tokens     = array( 'numeric' => 'token' );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-general.php';
		unset( $general_settings, $general_feedback, $general_errors, $general_attempted, $github_visibility, $core_update_status, $general_scope, $general_tokens );
		return (string) ob_get_clean();
	}
}
