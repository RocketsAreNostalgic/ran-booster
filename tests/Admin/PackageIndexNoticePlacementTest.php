<?php
/**
 * Unit tests for admin notice feedback routing, identity escaping, and closed-code boundaries.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Tests\Support\AssertsMarkupStrings;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Verifies FeedbackFlash closed-code gating, notice qualification, escaping, and background-notice isolation. */
final class PackageIndexNoticePlacementTest extends TestCase {
	use AssertsMarkupStrings;

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_query_double_preserves_nested_wordpress_query_semantics(): void {
		$url = add_query_arg(
			array(
				'return_s' => 'Rock%26x%3D1',
				'more'     => array( 'deep' => 'a%2Bb' ),
			),
			'https://example.test/wp-admin/admin.php?nested%5Ba%5D=a%26b&nested%5Bdeep%5D%5Bv%5D=one+two~&source=existing#view'
		);
		self::assertSame(
			'https://example.test/wp-admin/admin.php?nested%5Ba%5D=a%26b&nested%5Bdeep%5D%5Bv%5D=one+two%7E&source=existing&return_s=Rock%26x%3D1&more%5Bdeep%5D=a%2Bb#view',
			$url
		);
	}

	public function test_saved_package_marker_escapes_identity_and_suppresses_marker_when_qualified(): void {
		$saved = array(
			'type'          => 'success',
			'message'       => 'Plugin was successfully saved.',
			'saved_package' => 'example/"plugin.php',
			'saved_type'    => 'plugin',
		);
		$html  = $this->notices( array( $saved ) );

		self::assertSame( 1, substr_count( $html, 'data-ran-booster-package-saved' ) );
		self::assertStringContainsString( 'data-ran-booster-saved-package="example/&quot;plugin.php" data-ran-booster-saved-type="plugin"', $html );

		foreach ( array( 'error', 'warning' ) as $intent ) {
			$qualified = $this->notices(
				array(
					$saved,
					array(
						'type'     => $intent,
						'feedback' => 'package_branch_check',
						'message'  => 'Not saved as expected.',
					),
				)
			);
			self::assertSame( 0, substr_count( $qualified, 'data-ran-booster-package-saved' ), $intent );
			self::assertStringContainsString( 'data-feedback-key="package_branch_check" role="' . ( 'error' === $intent ? 'alert' : 'status' ) . '"', $qualified, $intent );
		}
	}

	/**
	 * @return iterable<string, array{list<array<string, mixed>>, list<string>, list<string>}>
	 */
	public static function feedback_routing_cases(): iterable {
		yield 'confirmed success routes to feedback host with marker' => array(
			array(
				array(
					'type'     => 'success',
					'message'  => 'Plugin was successfully installed.',
					'feedback' => 'package_install',
				),
			),
			array( 'data-ran-booster-confirmed-package-result', 'data-ran-booster-feedback>', 'data-feedback-key="package_install" data-intent="success" role="status"' ),
			array( 'class="notice' ),
		);
		yield 'error suppresses confirmed marker and snackbar' => array(
			array(
				array(
					'type'     => 'success',
					'message'  => 'Installed.',
					'feedback' => 'package_install',
				),
				array(
					'type'    => 'error',
					'message' => 'Failed.',
				),
			),
			array( 'notice notice-success inline', '<p>Failed.</p>' ),
			array( 'data-ran-booster-confirmed-package-result', 'data-ran-booster-feedback' ),
		);
		yield 'warning suppresses success snackbar and stays inline' => array(
			array(
				array(
					'type'    => 'success',
					'message' => 'Plugin was successfully saved.',
				),
				array(
					'type'     => 'warning',
					'message'  => 'Provider unavailable.',
					'feedback' => 'package_edit_unverified',
				),
			),
			array( 'data-feedback-key="package_edit_unverified" role="status"' ),
			array( 'data-intent="success"' ),
		);
		yield 'coded error stays inline with alert role' => array(
			array(
				array(
					'type'     => 'error',
					'message'  => 'A selected package changed.',
					'feedback' => 'bulk_error',
				),
			),
			array( 'data-feedback-key="bulk_error" role="alert"' ),
			array( 'data-ran-booster-feedback' ),
		);
		yield 'coded info stays inline with status role' => array(
			array(
				array(
					'type'     => 'info',
					'message'  => 'Nothing changed.',
					'feedback' => 'bulk_plugin_state',
				),
			),
			array( 'data-feedback-key="bulk_plugin_state" role="status"' ),
			array( 'data-ran-booster-feedback' ),
		);
		yield 'unclosed feedback code stays ordinary notice' => array(
			array(
				array(
					'type'     => 'success',
					'message'  => 'Plain result.',
					'feedback' => 'Not a closed code!',
				),
			),
			array( '<p>Plain result.</p>' ),
			array( 'data-ran-booster-feedback', 'data-feedback-key' ),
		);
		yield 'bulk queue summary with closed counts keeps progress notice and activity link' => array(
			array(
				array(
					'type'            => 'warning',
					'message'         => 'Queued 2 plugins.',
					'code'            => 'bulk_update_queue',
					'queued_updates'  => 2,
					'skipped_updates' => 1,
				),
			),
			array( 'data-feedback-key="bulk_update_queue"', 'data-ran-booster-update-summary', 'ran-booster-feedback__activity' ),
			array( 'data-ran-booster-feedback>', 'data-ran-booster-confirmed-package-result' ),
		);
		yield 'bulk queue code without closed counts stays ordinary notice' => array(
			array(
				array(
					'type'    => 'success',
					'message' => 'Queued 1 plugin.',
					'code'    => 'bulk_update_queue',
				),
			),
			array( '<p>Queued 1 plugin.</p>' ),
			array( 'data-feedback-key', 'ran-booster-feedback__activity' ),
		);
		yield 'contention info notice preserves protected activity link' => array(
			array(
				array(
					'type'    => 'info',
					'message' => 'A deployment is active. <a href="https://example.test/activity?attempt=42">Review activity</a>.',
					'code'    => 'ran_booster_deployment_active',
				),
			),
			array( 'notice notice-info inline', 'attempt=42', 'Review activity' ),
			array(),
		);
	}

	/**
	 * @param list<array<string, mixed>> $queued
	 * @param list<string>               $contains
	 * @param list<string>               $omits
	 */
	#[DataProvider( 'feedback_routing_cases' )]
	public function test_notice_feedback_routing_enforces_closed_codes_and_qualification(
		array $queued,
		array $contains,
		array $omits
	): void {
		$html = $this->notices( $queued );
		self::assert_contains_all( $html, $contains );
		self::assert_omits_all( $html, $omits );
	}

	public function test_background_notice_registrations_never_call_the_feedback_host(): void {
		$root = dirname( __DIR__, 2 );
		foreach ( array( 'RAN/Booster.php', 'RAN/Admin/CoreSelfUpdateDevelopmentNotice.php', 'RAN/WordPress/ExtensionUpdates.php' ) as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads repository source in a contract test.
			$source = file_get_contents( $root . '/' . $file );
			self::assertIsString( $source, $file );
			self::assertStringNotContainsString( 'FeedbackFlash', $source, $file );
		}
	}

	/** @param list<array<string, mixed>> $queued */
	private function notices( array $queued ): string {
		$messages = $queued;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/notices.php';
		return (string) ob_get_clean();
	}
}
