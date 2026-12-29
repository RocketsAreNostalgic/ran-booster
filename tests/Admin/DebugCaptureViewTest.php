<?php
/**
 * Security, escaping, redaction, unsafe-state, and WP_DEBUG_LOG view tests for Temporary Debug Capture.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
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
		$stop_forms   = array_values( array_filter( $active_forms[0], static fn ( string $form ): bool => str_contains( $form, 'value="stop"' ) ) );
		$delete_forms = array_values( array_filter( $active_forms[0], static fn ( string $form ): bool => str_contains( $form, 'value="delete"' ) ) );
		self::assertCount( 1, $stop_forms );
		self::assertCount( 1, $delete_forms );
		self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-manage-debug-capture"', $stop_forms[0] );
		self::assertStringContainsString( 'hx-target="#ran-booster-debug-capture-region"', $stop_forms[0] );
		self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-manage-debug-capture"', $delete_forms[0] );
		self::assertStringContainsString( 'data-confirm-intent="irreversible"', $delete_forms[0] );
		self::assertStringNotContainsString( 'hx-', $delete_forms[0] );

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
		foreach ( $retained_forms[0] as $form ) {
			self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-manage-debug-capture"', $form );
		}
	}

	public function test_unsafe_states_expose_no_payload_or_management_controls(): void {
		foreach ( array( 'unavailable', 'malformed' ) as $state ) {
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

			foreach ( array( 'Configured capture file:', 'unsafe-content-canary', 'unsafe-time-canary', 'unsafe-delete-canary', 'unsafe-secret-canary', '<form', 'ran_booster[operation]' ) as $forbidden ) {
				self::assertStringNotContainsString( $forbidden, $html, $state );
			}
		}
	}

	public function test_configured_path_and_mutation_error_stay_escaped(): void {
		$path_html = $this->render_view(
			array(
				'state'           => 'inactive',
				'configured_path' => '/private/<site>/ran-booster-debug.php',
			)
		);
		self::assertStringContainsString( '<code>/private/&lt;site&gt;/ran-booster-debug.php</code>', $path_html );
		self::assertStringNotContainsString( '/private/<site>/', $path_html );
		self::assertStringNotContainsString( 'data-feedback-key', $path_html );

		$error_html = $this->render_view( array( 'state' => 'inactive' ), 'Could not start <capture>.' );
		self::assertStringContainsString( 'data-feedback-key="debug_capture_failed"', $error_html );
		self::assertStringContainsString( 'role="alert"', $error_html );
		self::assertStringContainsString( 'Could not start &lt;capture&gt;.', $error_html );
		self::assertStringNotContainsString( 'Could not start <capture>', $error_html );
	}

	/** @return array<string, array{bool|string, string, string}> */
	public static function debug_log_path_cases(): array {
		return array(
			'false'          => array( false, '/test/content/debug.log', 'true' ),
			'true string'    => array( 'TrUe', '/test/content/debug.log', 'true' ),
			'custom escaped' => array( "/logs/<test>'s.log", "/logs/<test>'s.log", "'/logs/<test>\\'s.log'" ),
			'stderr stream'  => array( 'php://stderr', 'php://stderr', "'php://stderr'" ),
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[DataProvider( 'debug_log_path_cases' )]
	public function test_wordpress_debug_path_matches_core_configuration( bool|string $setting, string $path, string $example ): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress-owned constants in isolated processes.
		define( 'WP_CONTENT_DIR', '/test/content' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress-owned constants in isolated processes.
		define( 'WP_DEBUG_LOG', $setting );
		$html = $this->render_view( array( 'state' => 'inactive' ) );
		self::assertStringContainsString( '<code>' . htmlspecialchars( $path, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '</code>', $html );
		self::assertStringContainsString( htmlspecialchars( "define( 'WP_DEBUG_LOG', " . $example . ' );', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ), $html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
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
