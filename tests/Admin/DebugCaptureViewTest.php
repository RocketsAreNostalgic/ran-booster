<?php
/**
 * Compact security, escaping, redaction, unsafe-state, and WP_DEBUG_LOG view tests for Temporary Debug Capture.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Security, escaping, redaction, and configuration contracts for views/debug-capture.php. */
final class DebugCaptureViewTest extends TestCase {

	public function test_states_escape_timestamps_and_content_redact_secrets_and_require_nonces(): void {
		$inactive = $this->render_view(
			array(
				'state'         => 'inactive',
				'filename'      => '/private/site/ran-booster-debug.php',
				'absolute_path' => '/private/site/secret-location',
				'secret_canary' => 'inactive-secret-canary',
				'capture_until' => 'ignored-time',
				'delete_after'  => 'ignored-delete-time',
			)
		);
		self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-manage-debug-capture"', $inactive );
		foreach ( array( '/private/site', 'inactive-secret-canary', 'ignored-time', 'ignored-delete-time', 'value="stop"', 'value="delete"' ) as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $inactive );
		}
		$inactive_xpath = $this->xpath( $inactive );
		self::assertSame(
			"define( 'WP_DEBUG', true );\ndefine( 'WP_DEBUG_LOG', true );\ndefine( 'WP_DEBUG_DISPLAY', false );",
			trim( (string) $inactive_xpath->evaluate( 'string(//details[@id="ran-booster-logging-details"]//textarea)' ) )
		);
		$this->assert_empty_capture_field( $inactive );

		$active = $this->render_view(
			array(
				'state'         => 'active',
				'filename'      => 'ran-booster-debug.php',
				'capture_until' => '23 July <18:30>',
				'content'       => "[ran-booster] safe <event>\nnext & event",
				'secret_canary' => 'active-secret-canary',
			)
		);
		self::assertStringContainsString( 'until 23 July &lt;18:30&gt;.', $active );
		self::assertStringContainsString( '[ran-booster] safe &lt;event&gt;', $active );
		self::assertStringContainsString( 'next &amp; event', $active );
		self::assertStringNotContainsString( '<event>', $active );
		self::assertStringNotContainsString( 'active-secret-canary', $active );
		self::assertSame( 2, preg_match_all( '/<form\b.*?<\/form>/s', $active, $active_forms ) );
		$active_primary = array_values( array_filter( $active_forms[0], static fn ( string $form ): bool => str_contains( $form, 'value="stop"' ) ) );
		$delete_forms   = array_values( array_filter( $active_forms[0], static fn ( string $form ): bool => str_contains( $form, 'value="delete"' ) ) );
		self::assertCount( 1, $active_primary );
		self::assertCount( 1, $delete_forms );
		self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-manage-debug-capture"', $active_primary[0] );
		self::assertStringContainsString( 'hx-target="#ran-booster-debug-capture-region"', $active_primary[0] );
		self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-manage-debug-capture"', $delete_forms[0] );
		self::assertStringContainsString( 'data-confirm-title="Delete captured events?"', $delete_forms[0] );
		self::assertStringContainsString( 'data-confirm-intent="irreversible"', $delete_forms[0] );
		self::assertStringNotContainsString( 'data-ran-booster-enhanced-mutation', $delete_forms[0] );
		self::assertStringNotContainsString( 'hx-', $delete_forms[0] );
		$active_xpath = $this->xpath( $active );
		self::assertSame( 1.0, $active_xpath->evaluate( 'count(//*[contains(@class,"ran-booster-debug-capture__footer") and @role="group" and @data-ran-booster-success-feedback])' ) );
		self::assertSame( 1.0, $active_xpath->evaluate( 'count(//form[contains(@class,"ran-booster-debug-capture__delete")]//span[@role="status" and @aria-live="polite" and @data-ran-booster-submit-busy-status])' ) );

		$retained = $this->render_view(
			array(
				'state'        => 'retained',
				'filename'     => 'ran-booster-debug.php',
				'delete_after' => '24 July <18:30>',
				'content'      => "[ran-booster] first <event>\n[ran-booster] second & event",
			)
		);
		self::assertStringContainsString( 'retained until 24 July &lt;18:30&gt;.', $retained );
		self::assertStringContainsString( '[ran-booster] first &lt;event&gt;', $retained );
		self::assertStringContainsString( '[ran-booster] second &amp; event', $retained );
		self::assertStringNotContainsString( '<event>', $retained );
		self::assertSame( 2, preg_match_all( '/<form\b.*?<\/form>/s', $retained, $retained_forms ) );
		$retained_primary = array_values( array_filter( $retained_forms[0], static fn ( string $form ): bool => str_contains( $form, 'value="start"' ) ) );
		$retained_delete  = array_values( array_filter( $retained_forms[0], static fn ( string $form ): bool => str_contains( $form, 'value="delete"' ) ) );
		self::assertCount( 1, $retained_primary );
		self::assertCount( 1, $retained_delete );
		self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-manage-debug-capture"', $retained_primary[0] );
		self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-manage-debug-capture"', $retained_delete[0] );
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

	private function assert_empty_capture_field( string $html ): void {
		$xpath = $this->xpath( $html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//textarea[@id="ran-booster-debug-capture-content" and @readonly and @rows="10" and @placeholder="No Booster events have been captured yet."])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//button[@data-copy-value-button and @disabled])' ) );
	}

	private function xpath( string $html ): \DOMXPath {
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );

		return new \DOMXPath( $document );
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
