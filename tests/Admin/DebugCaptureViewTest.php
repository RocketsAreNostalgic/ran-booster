<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;


require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class DebugCaptureViewTest extends TestCase {

	public function test_inactive_state_explains_scope_and_offers_abounded_capture(): void {
		$html = $this->render_view(
			array(
				'state'         => 'inactive',
				'filename'      => '/private/site/ran-booster-debug.php',
				'absolute_path' => '/private/site/secret-location',
				'secret_canary' => 'inactive-secret-canary',
				'capture_until' => 'ignored-time',
				'delete_after'  => 'ignored-delete-time',
			)
		);

		self::assertStringNotContainsString( 'Temporarily records Booster events.', $html );
		self::assertStringContainsString( 'Booster events also go to PHP’s error log when <code>WP_DEBUG</code> and <code>WP_DEBUG_LOG</code> are enabled. The capture holds Booster events only, not PHP errors.', $html );
		// The scope note explains the captured events, so it sits in the shared Popover beside their heading, once (#783).
		self::assertSame( 1, substr_count( $html, 'The capture holds Booster events only, not PHP errors.' ) );
		self::assertMatchesRegularExpression( '#<div class="ran-booster-debug-capture__events-header ran-booster-popover-anchor">\s*<h4 id="ran-booster-debug-capture-events-heading">Captured Booster events</h4>\s*<details class="ran-booster-popover" data-ran-booster-popover data-ran-booster-popover-close-label="Close"><summary class="ran-booster-popover__toggle"><svg class="ran-booster-popover__icon is-info"[^>]*aria-hidden="true" focusable="false">.*?</svg><span class="screen-reader-text">About captured events</span></summary><div class="ran-booster-popover__content" data-ran-booster-popover-content><p>Booster events also go to PHP’s error log#', $html );
		self::assertStringNotContainsString( 'guard helps prevent direct access', $html );
		self::assertStringContainsString( 'For PHP, WordPress, theme and plugin errors, add these to wp-config.php before the “stop editing” line:', $html );
		self::assertStringContainsString( 'Turn off debugging when done. Review the log privately before sharing it.', $html );
		self::assertStringContainsString( 'Starting a new capture replaces any retained capture.', $html );
		self::assertStringNotContainsString( 'This temporary capture records Booster events only.', $html );
		self::assertStringNotContainsString( 'excludes PHP, WordPress, theme, and other-plugin messages', $html );
		self::assertStringContainsString( '<summary>Logging details</summary>', $html );
		self::assertStringContainsString( 'define( &#039;WP_DEBUG_DISPLAY&#039;, false );', $html );
		$this->assert_logging_details_snippet( $html );
		self::assertStringNotContainsString( 'notice-warning', $html );
		self::assertStringContainsString( '<h3 id="ran-booster-debug-capture-heading" class="ran-booster-section__title">Logging</h3>', $html );
		self::assertStringNotContainsString( 'Booster event capture', $html );
		self::assertSame( 0, preg_match( '/<h4[^>]*>\s*Booster event capture/', $html ) );
		$this->assert_heading_row( $html, 'Inactive', false );
		self::assertStringNotContainsString( 'Configured capture file:', $html );
		self::assertStringNotContainsString( 'No temporary logging capture is active.', $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="manage-debug-capture"', $html );
		self::assertStringContainsString( 'name="ran_booster[operation]" value="start"', $html );
		self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-manage-debug-capture"', $html );
		self::assertStringContainsString( 'id="ran-booster-debug-capture-region"', $html );
		self::assertStringContainsString( 'data-ran-booster-enhanced-mutation', $html );
		self::assertStringContainsString( 'hx-target="#ran-booster-debug-capture-region"', $html );
		self::assertStringContainsString( '>Start 60-minute capture</button>', $html );
		self::assertStringNotContainsString( 'name="ran_booster[operation]" value="stop"', $html );
		self::assertStringNotContainsString( 'name="ran_booster[operation]" value="delete"', $html );
		self::assertStringNotContainsString( '/private/site', $html );
		self::assertStringNotContainsString( 'inactive-secret-canary', $html );
		self::assertStringNotContainsString( 'ignored-time', $html );
		self::assertStringNotContainsString( 'ignored-delete-time', $html );
		$this->assert_empty_capture_field( $html );
		$this->assert_capture_footer( $html, array( 'start' ) );
	}

	public function test_active_state_escapes_content_and_provides_refresh_stop_and_delete(): void {
		$html = $this->render_view(
			array(
				'state'         => 'active',
				'filename'      => 'ran-booster-debug.php',
				'capture_until' => '23 July <18:30>',
				'content'       => "[ran-booster] safe <event>\nnext & event",
				'secret_canary' => 'active-secret-canary',
			)
		);

		self::assertStringContainsString( '>Capture active</span>', $html );
		self::assertStringContainsString( 'until 23 July &lt;18:30&gt;.', $html );
		$this->assert_heading_row( $html, 'Capture active', true );
		self::assertStringContainsString( 'for="ran-booster-debug-capture-content"', $html );
		self::assertStringContainsString( 'id="ran-booster-debug-capture-content"', $html );
		self::assertStringContainsString( 'readonly', $html );
		self::assertStringContainsString( 'data-copy-value-tools', $html );
		self::assertStringContainsString( 'data-copy-value-button aria-label="Copy captured events"', $html );
		self::assertStringContainsString( 'ran-booster-copy-value__icon', $html );
		self::assertStringContainsString( 'data-copied-message="Captured events copied to the clipboard."', $html );
		self::assertStringContainsString( 'data-copy-failed-message="Clipboard access failed. The captured events are selected; use your browser copy command."', $html );
		self::assertStringContainsString( '[ran-booster] safe &lt;event&gt;', $html );
		self::assertStringContainsString( 'next &amp; event', $html );
		self::assertStringContainsString( 'panel=logging', $html );
		self::assertStringContainsString( 'class="ran-booster-debug-capture__primary-actions"', $html );
		self::assertStringContainsString( 'rows="10" data-copy-value readonly', $html );
		self::assertStringContainsString( '>Refresh</a>', $html );
		self::assertStringContainsString( 'name="ran_booster[operation]" value="stop"', $html );
		self::assertStringContainsString( 'name="ran_booster[operation]" value="delete"', $html );
		self::assertStringNotContainsString( 'name="ran_booster[operation]" value="start"', $html );
		self::assertSame( 2, substr_count( $html, '<form' ) );
		self::assertSame( 2, preg_match_all( '/<form\b.*?<\/form>/s', $html, $forms ) );
		$delete_forms = array_values(
			array_filter(
				$forms[0],
				static fn ( string $form ): bool => str_contains( $form, 'value="delete"' )
			)
		);
		self::assertCount( 1, $delete_forms );
		self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-manage-debug-capture"', $delete_forms[0] );
		self::assertStringContainsString( 'data-ran-booster-submit-busy', $delete_forms[0] );
		self::assertStringContainsString( 'data-confirm-title="Delete captured events?"', $delete_forms[0] );
		self::assertStringContainsString( 'data-confirm-action="Delete capture"', $delete_forms[0] );
		self::assertStringContainsString( 'data-confirm-intent="irreversible"', $delete_forms[0] );
		self::assertStringContainsString( 'data-ran-booster-busy-label="Deleting…"', $delete_forms[0] );
		self::assertStringContainsString( 'data-ran-booster-submit-busy-status', $delete_forms[0] );
		self::assertStringNotContainsString( 'data-ran-booster-enhanced-mutation', $delete_forms[0] );
		self::assertStringNotContainsString( 'hx-', $delete_forms[0] );
		self::assertStringNotContainsString( '<event>', $html );
		self::assertStringNotContainsString( 'active-secret-canary', $html );
		$this->assert_capture_footer( $html, array( 'stop', 'delete' ) );
	}

	public function test_retained_state_shows_safe_content_and_offers_start_new_and_delete(): void {
		$html = $this->render_view(
			array(
				'state'        => 'retained',
				'filename'     => 'ran-booster-debug.php',
				'delete_after' => '24 July <18:30>',
				'content'      => "[ran-booster] first <event>\n[ran-booster] second & event",
			)
		);

		self::assertStringContainsString( '>Capture retained</span>', $html );
		self::assertStringContainsString( 'retained until 24 July &lt;18:30&gt;.', $html );
		$this->assert_heading_row( $html, 'Capture retained', true );
		self::assertStringContainsString( '[ran-booster] first &lt;event&gt;', $html );
		self::assertStringContainsString( '[ran-booster] second &amp; event', $html );
		self::assertStringContainsString( 'data-copy-value-button aria-label="Copy captured events"', $html );
		self::assertStringContainsString( '>Start new capture</button>', $html );
		self::assertStringContainsString( 'Starting a new capture replaces any retained capture.', $html );
		self::assertStringContainsString( 'name="ran_booster[operation]" value="start"', $html );
		self::assertStringContainsString( 'name="ran_booster[operation]" value="delete"', $html );
		self::assertStringNotContainsString( 'name="ran_booster[operation]" value="stop"', $html );
		self::assertSame( 2, substr_count( $html, '<form' ) );
		$this->assert_capture_footer( $html, array( 'start', 'delete' ) );
	}


	public function test_retained_state_repeats_the_replacement_consequence_above_the_footer_band(): void {
		$html    = $this->render_view(
			array(
				'state'        => 'retained',
				'filename'     => 'ran-booster-debug.php',
				'delete_after' => '24 July',
				'content'      => '[ran-booster] event',
			)
		);
		$message = 'Starting a new capture replaces any retained capture.';
		$note    = strpos( $html, '<p class="description">' . $message . '</p>' );
		$details = strpos( $html, 'id="ran-booster-logging-details"' );
		$footer  = strpos( $html, 'ran-booster-card-footer ran-booster-debug-capture__footer' );

		self::assertIsInt( $note );
		self::assertIsInt( $details );
		self::assertIsInt( $footer );
		self::assertTrue( $details < $note && $note < $footer, 'The note follows the details disclosure and precedes the band.' );
		self::assertSame( 1, substr_count( $html, '<p class="description">' . $message . '</p>' ) );
		self::assertSame( 1, substr_count( $html, '<p>' . $message . '</p>' ), 'The disclosure copy is unchanged.' );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function states_without_a_retained_capture(): array {
		return array(
			'none'        => array( 'inactive' ),
			'active'      => array( 'active' ),
			'unavailable' => array( 'unavailable' ),
			'malformed'   => array( 'malformed' ),
		);
	}

	#[DataProvider( 'states_without_a_retained_capture' )]
	public function test_replacement_consequence_is_absent_next_to_the_button_without_a_retained_capture( string $state ): void {
		$html    = $this->render_view(
			array(
				'state'         => $state,
				'filename'      => 'ran-booster-debug.php',
				'capture_until' => '24 July',
				'content'       => '[ran-booster] event',
			)
		);
		$message = 'Starting a new capture replaces any retained capture.';

		self::assertStringNotContainsString( '<p class="description">' . $message . '</p>', $html );
		self::assertStringNotContainsString( 'class="description"', $html );
		self::assertSame( 1, substr_count( $html, '<p>' . $message . '</p>' ), 'The disclosure copy stays in every state.' );
	}

	public function test_empty_active_and_retained_captures_do_not_offer_copy_controls(): void {
		foreach ( array( 'active', 'retained' ) as $state ) {
			$html = $this->render_view(
				array(
					'state'   => $state,
					'content' => '',
				)
			);

			$this->assert_empty_capture_field( $html );
		}
	}

	public function test_unsafe_states_expose_no_payload_or_management_controls(): void {
		$states = array(
			'unavailable' => 'Temporary logging capture is unavailable because Booster cannot safely use its capture file location.',
			'malformed'   => 'The temporary capture file could not be read safely. Booster left it unchanged.',
		);

		foreach ( $states as $state => $message ) {
			$html = $this->render_view(
				array(
					'state'         => $state,
					'filename'      => 'ran-booster-debug.php',
					'content'       => 'unsafe-content-canary',
					'capture_until' => 'unsafe-time-canary',
					'delete_after'  => 'unsafe-delete-canary',
					'secret'        => 'unsafe-secret-canary',
				)
			);

			self::assertStringContainsString( $message, $html );
			self::assertStringNotContainsString( 'Configured capture file:', $html );
			self::assertStringNotContainsString( 'unsafe-content-canary', $html );
			self::assertStringNotContainsString( 'unsafe-time-canary', $html );
			self::assertStringNotContainsString( 'unsafe-delete-canary', $html );
			self::assertStringNotContainsString( 'unsafe-secret-canary', $html );
			self::assertStringNotContainsString( '<form', $html );
			self::assertStringNotContainsString( 'ran_booster[operation]', $html );
			self::assertStringNotContainsString( 'ran-booster-debug-capture__footer', $html );
			$this->assert_empty_capture_field( $html );
		}
	}

	private function assert_heading_row( string $html, string $badge, bool $has_deadline ): void {
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		$row   = '//section[@aria-labelledby="ran-booster-debug-capture-heading"]/div[contains(@class,"ran-booster-debug-capture__header")]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $row . '/h3[@id="ran-booster-debug-capture-heading"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $row . '/h3/following-sibling::*[1][@data-ran-booster-badge][normalize-space()="' . $badge . '"])' ) );
		self::assertSame( $has_deadline ? 1.0 : 0.0, $xpath->evaluate( 'count(' . $row . '/*[@data-ran-booster-badge]/following-sibling::span[contains(@class,"ran-booster-debug-capture__deadline")])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//h4[normalize-space()="Booster event capture"])' ) );
	}

	private function assert_logging_details_snippet( string $html ): void {
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath   = new \DOMXPath( $document );
		$details = '//details[@id="ran-booster-logging-details"]';
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $details . '//pre)' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $details . '//div[@data-copy-value-tools]//textarea[@readonly and @rows="3" and @aria-label="Example wp-config.php lines"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $details . '//div[@data-copy-value-tools]//button[@data-copy-value-button and @aria-label="Copy example wp-config.php lines"])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//*[@data-copy-value-tools])' ) );
		self::assertSame( "define( 'WP_DEBUG', true );\ndefine( 'WP_DEBUG_LOG', true );\ndefine( 'WP_DEBUG_DISPLAY', false );", trim( (string) $xpath->evaluate( 'string(' . $details . '//textarea)' ) ) );
	}

	private function assert_empty_capture_field( string $html ): void {
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//textarea[@id="ran-booster-debug-capture-content" and @readonly and @rows="10" and @placeholder="No Booster events have been captured yet."])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@data-copy-value-button and @disabled])' ) );
	}

	/** @param list<string> $operations */
	private function assert_capture_footer( string $html, array $operations ): void {
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[contains(@class,"ran-booster-debug-capture__header")]//form)' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[contains(@class,"ran-booster-debug-capture__footer") and @role="group"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[contains(@class,"ran-booster-debug-capture__footer")][@data-ran-booster-success-feedback])' ), 'The capture confirmation is anchored beside the actions.' );
		foreach ( $operations as $operation ) {
			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[contains(@class,"ran-booster-debug-capture__footer")]//button[@name="ran_booster[operation]" and @value="' . $operation . '"])' ) );
		}
		self::assertSame( count( $operations ), substr_count( $html, 'name="_wpnonce" value="ran-booster-manage-debug-capture"' ) );
		// The disclosure renders above the band, so the band is the last element of the Card.
		self::assertLessThan( strpos( $html, 'ran-booster-debug-capture__footer' ), strpos( $html, 'ran-booster-debug-capture__wordpress-help' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[contains(@class,"ran-booster-debug-capture__panel")]/div[contains(concat(" ",normalize-space(@class)," ")," ran-booster-card-footer ")][position()=last()])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[contains(@class,"ran-booster-debug-capture__body")]//details[@id="ran-booster-logging-details"])' ), 'Logging details sit in the body above the band.' );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//section[@id="ran-booster-debug-capture-region"]/*[last()][not(contains(@class,"ran-booster-debug-capture__panel"))])' ), 'Nothing follows the panel in the section.' );
		// The two forms are siblings inside the band: the htmx primary actions and the native Delete form.
		self::assertSame( count( $operations ) > 1 && in_array( 'delete', $operations, true ) ? 2.0 : 1.0, $xpath->evaluate( 'count(//*[contains(@class,"ran-booster-debug-capture__footer")]/form)' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//form//form)' ) );
		if ( in_array( 'delete', $operations, true ) ) {
			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[contains(@class,"ran-booster-debug-capture__footer")]/form[last()][contains(@class,"ran-booster-debug-capture__delete")])' ), 'Delete capture is last.' );
		}
	}

	public function test_logging_details_escape_configured_capture_path(): void {
		$html = $this->render_view(
			array(
				'state'           => 'inactive',
				'configured_path' => '/private/<site>/ran-booster-debug.php',
			)
		);
		self::assertStringContainsString( '<code>/private/&lt;site&gt;/ran-booster-debug.php</code>', $html );
		self::assertStringNotContainsString( '/private/<site>/', $html );
		self::assertStringContainsString( '<code>WP_DEBUG</code> and <code>WP_DEBUG_LOG</code>', $html );
		self::assertStringNotContainsString( '<code>.php</code> guard', $html );
	}

	public function test_mutation_error_stays_visible_and_escaped(): void {
		$html = $this->render_view( array( 'state' => 'inactive' ), 'Could not start <capture>.' );
		self::assertStringContainsString( 'data-feedback-key="debug_capture_failed"', $html );
		self::assertStringContainsString( 'role="alert" tabindex="-1"', $html );
		self::assertStringContainsString( 'Could not start &lt;capture&gt;.', $html );
		self::assertStringNotContainsString( 'Could not start <capture>', $html );
		self::assertStringContainsString( 'name="ran_booster[operation]" value="start"', $html );
		self::assertStringNotContainsString( 'data-feedback-key', $this->render_view( array( 'state' => 'inactive' ) ) );
	}

	/** @return array<string, array{bool|string|int, string, string}> */
	public static function debug_log_path_cases(): array {
		return array(
			'false'                  => array( false, '/test/content/debug.log', 'true' ),
			'zero string'            => array( '0', '/test/content/debug.log', 'true' ),
			'true'                   => array( true, '/test/content/debug.log', 'true' ),
			'true string'            => array( 'TrUe', '/test/content/debug.log', 'true' ),
			'one string'             => array( '1', '/test/content/debug.log', 'true' ),
			'custom'                 => array( "/logs/<test>'s.log", "/logs/<test>'s.log", "'/logs/<test>\\'s.log'" ),
			'false string is a path' => array( 'false', 'false', "'false'" ),
			'stderr stream'          => array( 'php://stderr', 'php://stderr', "'php://stderr'" ),
			'stdout stream'          => array( 'php://stdout', 'php://stdout', "'php://stdout'" ),
		);
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	#[\PHPUnit\Framework\Attributes\DataProvider( 'debug_log_path_cases' )]
	public function test_wordpress_debug_path_matches_core_configuration( bool|string|int $setting, string $path, string $example ): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress-owned constants in isolated processes.
		define( 'WP_CONTENT_DIR', '/test/content' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress-owned constants in isolated processes.
		define( 'WP_DEBUG_LOG', $setting );
		$html = $this->render_view( array( 'state' => 'inactive' ) );
		self::assertStringContainsString( '<code>' . htmlspecialchars( $path, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '</code>', $html );
		self::assertStringContainsString( 'Log location when enabled:', $html );
		self::assertStringContainsString( htmlspecialchars( "define( 'WP_DEBUG_LOG', " . $example . ' );', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ), $html );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_url_style_debug_destination_does_not_expose_embedded_secrets(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress-owned constant in an isolated process.
		define( 'WP_DEBUG_LOG', 'https://user:secret@example.test/debug.log' );
		$html = $this->render_view( array( 'state' => 'inactive' ) );
		self::assertStringNotContainsString( 'secret', $html );
		self::assertStringContainsString( 'Keep the existing WP_DEBUG_LOG destination.', $html );
	}

	/**
	 * @param array<string, mixed> $payload Debug capture view payload.
	 */
	private function render_view( array $payload, ?string $error = null ): string {
		$debug_capture        = $payload;
		$debug_capture_error  = $error;
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/debug-capture.php';

		return (string) ob_get_clean();
	}
}
