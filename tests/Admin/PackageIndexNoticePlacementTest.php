<?php
/**
 * Unit tests for admin notice placement, feedback flash routing, and package view shells.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackagePagePresenter;
use RAN\Tests\Support\AssertsMarkupStrings;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class PackageIndexNoticePlacementTest extends TestCase {
	use AssertsMarkupStrings;

	#[Before]
	public function reset_translations(): void {
		$GLOBALS['ran_booster_admin_test_translations']   = array();
		$GLOBALS['ran_booster_package_view_translations'] = array();
	}

	#[After]
	public function clean_translations(): void {
		unset( $GLOBALS['ran_booster_admin_test_translations'], $GLOBALS['ran_booster_package_view_translations'] );
	}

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

	public function test_structured_contention_info_notice_keeps_its_protected_activity_link(): void {
		$html = $this->notice(
			'info',
			'A deployment is active. <a href="https://example.test/activity?attempt=42">Review activity</a>.',
			array( 'code' => 'ran_booster_deployment_active' )
		);

		self::assert_contains_all( $html, array( 'notice notice-info inline', 'attempt=42', 'Review activity' ) );
	}

	public function test_saved_package_marker_preserves_the_visible_notice_and_escapes_identity(): void {
		$saved = array(
			'type'          => 'success',
			'message'       => 'Plugin was successfully saved.',
			'saved_package' => 'example/"plugin.php',
			'saved_type'    => 'plugin',
		);
		$html  = $this->notices(
			array(
				$saved,
				array(
					'type'    => 'success',
					'message' => 'Plugin was successfully updated.',
				),
			)
		);

		self::assertSame( 1, substr_count( $html, 'data-ran-booster-package-saved' ) );
		self::assertSame( 2, substr_count( $html, 'data-ran-booster-package-success' ) );
		self::assertStringContainsString( 'data-ran-booster-saved-package="example/&quot;plugin.php" data-ran-booster-saved-type="plugin"', $html );
		self::assertStringContainsString( '<p>Plugin was successfully saved.</p>', $html );
		self::assertStringContainsString( '<p>Plugin was successfully updated.</p>', $html );

		// A warning or error qualifies the save (R12), so the enhanced save leaves it a static notice beside them.
		foreach ( array( 'error', 'warning' ) as $intent ) {
			$qualified = $this->notices(
				array(
					$saved,
					array(
						'type'          => $intent,
						'feedback'      => 'package_branch_check',
						'message'       => '<a href="#ran-booster-branch-readiness">Not saved as expected.</a>',
						'saved_package' => 'example/plugin.php',
						'saved_type'    => 'plugin',
					),
				)
			);

			self::assertSame( 0, substr_count( $qualified, 'data-ran-booster-package-saved' ), $intent );
			self::assertStringContainsString( 'class="notice notice-' . $intent . ' inline ran-wp-ui-notice ran-wp-ui-box-sizing is-' . $intent . '" data-feedback-key="package_branch_check" role="' . ( 'error' === $intent ? 'alert' : 'status' ) . '"', $qualified, $intent );
			self::assertStringContainsString( '<p>Plugin was successfully saved.</p>', $qualified, $intent );
			self::assertStringContainsString( '<p><a href="#ran-booster-branch-readiness">Not saved as expected.</a></p>', $qualified, $intent );
		}
	}

	public function test_a_confirmed_package_success_goes_to_the_host_as_its_only_static_result(): void {
		$html = $this->notice( 'success', 'Plugin was successfully installed.', array( 'feedback' => 'package_install' ) );

		self::assertStringContainsString( '<div class="ran-booster-feedback" data-ran-booster-feedback>', $html );
		self::assertStringContainsString( 'data-feedback-key="package_install" data-intent="success" role="status">Plugin was successfully installed.</div>', $html );
		self::assertStringNotContainsString( 'class="notice', $html );
		self::assertSame( 1, substr_count( $html, 'Plugin was successfully installed.' ) );
	}

	public function test_package_confirmation_marker_survives_feedback_consumption_and_rejects_errors(): void {
		$success = array(
			'type'     => 'success',
			'message'  => 'Installed.',
			'feedback' => 'package_install',
		);
		$html    = $this->notices( array( $success ) );
		self::assertStringContainsString( '<span hidden data-ran-booster-confirmed-package-result></span>', $html );
		self::assert_positions_in_order( $html, array( 'data-ran-booster-confirmed-package-result', 'data-ran-booster-feedback>' ) );

		$with_error = $this->notices(
			array(
				$success,
				array(
					'type'    => 'error',
					'message' => 'Failed.',
				),
			)
		);
		self::assertStringContainsString( '<p>Failed.</p>', $with_error );
		self::assertStringNotContainsString( 'data-ran-booster-confirmed-package-result', $with_error );
	}

	public function test_a_warning_suppresses_the_success_snackbar_and_is_its_own_record(): void {
		$html = $this->notices(
			array(
				array(
					'type'    => 'success',
					'message' => 'Plugin was successfully saved.',
				),
				array(
					'type'     => 'warning',
					'message'  => 'The provider is rate-limited or unavailable.',
					'feedback' => 'package_edit_unverified',
				),
			)
		);

		self::assertStringContainsString( '<p>Plugin was successfully saved.</p>', $html );
		self::assertStringContainsString( 'class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-feedback-key="package_edit_unverified" role="status"', $html );
		self::assertStringNotContainsString( 'data-intent="success"', $html );
		self::assertSame( 1, substr_count( $html, 'package_edit_unverified' ), 'The warning is one element, not a notice and a pointer.' );

		$qualified = $this->notices(
			array(
				array(
					'type'     => 'success',
					'message'  => 'Changed 2 plugins to Enabled in WordPress.',
					'feedback' => 'bulk_plugin_state',
				),
				array(
					'type'    => 'error',
					'message' => 'Another failure.',
				),
			)
		);
		self::assertStringContainsString( 'notice notice-success inline', $qualified );
		self::assertStringNotContainsString( 'data-ran-booster-feedback', $qualified );
	}

	/** @return iterable<string, array{string, string, string, string}> */
	public static function inline_feedback_notices(): iterable {
		yield 'error stays inline with alert role' => array( 'error', 'A selected <b>package</b> changed.', 'bulk_error', 'alert' );
		yield 'info stays inline with status role' => array( 'info', 'Nothing changed.', 'bulk_plugin_state', 'status' );
	}

	#[DataProvider( 'inline_feedback_notices' )]
	public function test_non_success_coded_notices_stay_inline_without_a_feedback_host_item(
		string $type,
		string $message,
		string $feedback_key,
		string $expected_role
	): void {
		$html = $this->notice( $type, $message, array( 'feedback' => $feedback_key ) );

		// One inline element carries the key and role; no snackbar container duplicates it.
		self::assertStringContainsString(
			'class="notice notice-' . $type . ' inline ran-wp-ui-notice ran-wp-ui-box-sizing is-' . $type . '" data-feedback-key="' . $feedback_key . '" role="' . $expected_role . '"',
			$html
		);
		self::assertSame( 1, substr_count( $html, $feedback_key ) );
		self::assertStringNotContainsString( 'data-ran-booster-feedback', $html );
	}

	public function test_the_bulk_queue_summary_stays_the_progress_notice_with_its_key_and_activity_link(): void {
		$activity = admin_url( 'admin.php?page=ran-booster&tab=troubleshooting&panel=activity' );

		foreach ( array( 'success', 'warning' ) as $type ) {
			$skipped = 'warning' === $type ? 1 : 0;
			$html    = $this->notice(
				$type,
				'Queued 2 plugins for sequential branch reinstall. Skipped: ' . $skipped . '.',
				array(
					'code'            => 'bulk_update_queue',
					'queued_updates'  => 2,
					'skipped_updates' => $skipped,
				)
			);

			// One element: the progress notice carries the key; no container item repeats it and no second live region is added.
			self::assertStringContainsString( 'class="notice notice-' . $type . ' is-dismissible inline ran-wp-ui-notice ran-wp-ui-box-sizing is-' . $type . '" data-feedback-key="bulk_update_queue"', $html, $type );
			self::assertStringContainsString( 'data-ran-booster-update-summary', $html, $type );
			self::assertStringContainsString( '<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions><a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link ran-booster-feedback__activity" href="' . esc_url( $activity ) . '">View activity</a></div>', $html, $type );
			self::assert_omits_all(
				$html,
				array(
					'<p><a class="ran-booster-feedback__activity"',
					'data-ran-booster-feedback>',
					'role=',
					'data-ran-booster-confirmed-package-result',
				),
				$type
			);
			self::assertSame( 1, substr_count( $html, 'Queued 2 plugins' ), $type );
		}

		// A message that only borrows the code, without the closed counts, is an ordinary notice.
		$plain = $this->notice( 'success', 'Queued 1 plugin.', array( 'code' => 'bulk_update_queue' ) );
		self::assertStringContainsString( '<p>Queued 1 plugin.</p>', $plain );
		self::assert_omits_all( $plain, array( 'data-feedback-key', 'ran-booster-feedback__activity' ) );
	}

	public function test_a_message_without_a_closed_feedback_code_keeps_its_notice_and_adds_no_item(): void {
		$html = $this->notices(
			array(
				array(
					'type'     => 'success',
					'message'  => 'Plain result.',
					'feedback' => 'Not a closed code!',
				),
				array(
					'type'    => 'success',
					'message' => 'Another plain result.',
				),
			)
		);

		self::assert_contains_all( $html, array( '<p>Plain result.</p>', '<p>Another plain result.</p>' ) );
		self::assertStringNotContainsString( 'data-ran-booster-feedback', $html );
	}

	public function test_background_notice_registrations_never_call_the_feedback_host(): void {
		$root = dirname( __DIR__, 2 );
		// R10: the stay-notice registrations never reach the host.
		foreach ( array( 'RAN/Booster.php', 'RAN/Admin/CoreSelfUpdateDevelopmentNotice.php', 'RAN/WordPress/ExtensionUpdates.php' ) as $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads repository source in a contract test.
			$source = file_get_contents( $root . '/' . $file );
			self::assertIsString( $source, $file );
			self::assertStringNotContainsString( 'FeedbackFlash', $source, $file );
		}
	}

	public function test_package_index_can_reorder_the_complete_managed_package_heading_without_changing_package_identity(): void {
		$GLOBALS['ran_booster_admin_test_translations']['ran-booster']['Managed %s'] = '%s administrés';
		$package_view = PackagePagePresenter::plugin();
		$html         = $this->render_base_view( $package_view, 'packages/index' );

		self::assert_contains_all( $html, array( '>Plugins administrés</h2>', 'ran-booster-admin--packages', 'page=ran-booster-plugins-create' ) );
		self::assertStringNotContainsString( '>Managed Plugins</h2>', $html );
		self::assertSame( 'plugin', $package_view->get_type() );
		self::assertSame( 'ran-booster-plugins', $package_view->get_page_slug() );
	}

	/** @return array<string, array{PackagePagePresenter, string}> */
	public static function package_types(): array {
		return array(
			'plugins' => array( PackagePagePresenter::plugin(), 'Managed Plugins' ),
			'themes'  => array( PackagePagePresenter::theme(), 'Managed Themes' ),
		);
	}

	#[DataProvider( 'package_types' )]
	public function test_package_index_places_notices_after_its_heading_and_description( PackagePagePresenter $package_view, string $heading ): void {
		$html = $this->render_base_view(
			$package_view,
			'packages/index',
			array(
				array(
					'type'            => 'success',
					'message'         => 'Scoped package result.',
					'code'            => 'bulk_update_queue',
					'queued_updates'  => 2,
					'skipped_updates' => 1,
				),
			),
			array(
				array(
					'key'    => 'overview',
					'label'  => 'Overview',
					'url'    => 'https://example.test/wp-admin/admin.php?page=ran-booster',
					'active' => false,
				),
				array(
					'key'    => 'portability',
					'label'  => 'Transporter',
					'url'    => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=portability',
					'active' => false,
				),
			)
		);

		self::assert_positions_in_order(
			$html,
			array(
				'<hr class="wp-header-end">',
				'Rockets Are Nostalgic',
				$heading,
				'Review package health, deploy saved branches and hand published releases to WordPress.',
				'Scoped package result.',
			)
		);
		// The bulk update summary changes its intent in place: one icon template.
		self::assertSame( 1, substr_count( $html, 'id="ran-booster-notice-icons"' ) );
		self::assertSame( 1, substr_count( $html, 'Scoped package result.' ) );
		self::assertSame( 1, substr_count( $html, '<hr class="wp-header-end">' ) );
		self::assertSame( 1, substr_count( $html, 'class="ran-booster-package-intro"' ) );
		self::assertSame( 1, substr_count( $html, 'is-dismissible' ) );
		self::assertSame( 0, substr_count( $html, 'data-ran-booster-development-safety' ) );
		self::assertSame( 1, substr_count( $html, 'data-ran-booster-update-summary data-queued' ) );
		self::assertSame( 1, substr_count( $html, 'aria-current="page"' ) );
		self::assertStringContainsString( 'ran-booster-package-empty-state', $html );
		self::assertStringContainsString( 'data-queued="2" data-skipped="1"', $html );
		self::assertStringContainsString( 'data-ran-booster-update-summary-message', $html );
		self::assertStringContainsString( 'class="ran-admin-shell__logo"', $html );
		self::assert_omits_all( $html, array( 'data-ran-booster-package-success', 'class="nav-tab-wrapper"', '>Transporter</a>' ) );
		self::assertMatchesRegularExpression( '/class="[^"]*\bran-admin-shell__navigation\b[^"]*"/', $html );
		foreach ( array( 'Overview', 'Plugins', 'Themes' ) as $label ) {
			self::assertMatchesRegularExpression( '/>' . $label . '(?:<span[^>]*><\/span>)?<\/a>/', $html, $label );
		}

		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath    = new \DOMXPath( $document );
		$selected = $xpath->query( '//nav//a[@aria-current="page"]' );
		self::assertNotFalse( $selected );
		self::assertCount( 1, $selected );
		$link = $selected->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $link );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=' . $package_view->get_page_slug(), $link->getAttribute( 'href' ) );
		self::assertSame( 'plugin' === $package_view->get_type() ? 'Plugins' : 'Themes', $xpath->evaluate( 'string(.)', $link ) );
	}

	#[DataProvider( 'package_types' )]
	public function test_package_recovery_places_each_refusal_notice_once_below_its_heading( PackagePagePresenter $package_view ): void {
		$html = $this->render_base_view(
			$package_view,
			'packages/recovery',
			array(
				array(
					'type'    => 'error',
					'message' => 'Booster refused this package operation.',
				),
			)
		);

		self::assert_positions_in_order( $html, array( 'Booster can’t open settings for Refused package', 'Booster refused this package operation.' ) );
		self::assertSame( 1, substr_count( $html, 'id="ran-booster-notice-icons"' ) );
		self::assertSame( 1, substr_count( $html, 'Booster refused this package operation.' ) );
		self::assertSame( 0, substr_count( $html, 'data-ran-booster-development-safety' ) );
	}

	public function test_bulk_skip_notice_renders_short_title_separate_from_live_progress_paragraph(): void {
		$html = $this->notice(
			'warning',
			'Queued 0 plugin updates. Skipped: 2. Reasons: deployment disabled (2).',
			array(
				'code'            => 'bulk_update_queue',
				'title'           => '2 plugins skipped.',
				'queued_updates'  => 0,
				'skipped_updates' => 2,
			)
		);

		self::assertStringContainsString( 'data-feedback-key="bulk_update_queue"', $html );
		self::assertStringContainsString( 'ran-wp-ui-notice__title">2 plugins skipped.</div>', $html );
		self::assertStringContainsString( '<p aria-live="polite" data-ran-booster-update-summary-message>Queued 0 plugin updates. Skipped: 2. Reasons: deployment disabled (2).</p>', $html );
	}

	/** @param array<string, mixed> $extra */
	private function notice( string $type, string $message, array $extra = array() ): string {
		return $this->notices(
			array(
				array(
					'type'    => $type,
					'message' => $message,
				) + $extra,
			)
		);
	}

	/** @param list<array<string, mixed>> $queued */
	private function notices( array $queued ): string {
		$messages = $queued;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/notices.php';
		return (string) ob_get_clean();
	}

	/**
	 * @param list<array<string, mixed>> $queued
	 * @param list<array<string, mixed>> $nav_tabs
	 */
	private function render_base_view(
		PackagePagePresenter $presenter,
		string $template,
		array $queued = array(),
		array $nav_tabs = array()
	): string {
		$package_view              = $presenter;
		$view                      = $template;
		$messages                  = $queued;
		$tabs                      = $nav_tabs;
		$name                      = 'RAN Booster';
		$development_safety_notice = false;
		$packages                  = array();
		$package_providers         = array();
		$package_activity          = array(
			'items'       => array(),
			'unavailable' => false,
		);
		if ( 'packages/recovery' === $template ) {
			$recovery_identifier   = 'plugin' === $presenter->get_type() ? 'example-plugin/example.php' : 'example-theme';
			$recovery_name         = 'Refused package';
			$recovery_state        = 'blocked';
			$recovery_reason       = 'The supplied package management state cannot be used.';
			$recovery_blocker      = 'The requested operation was refused.';
			$recovery_confirmation = null;
		}

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/base.php';
		return (string) ob_get_clean();
	}

	/** @param list<string> $needles */
	private static function assert_positions_in_order( string $html, array $needles ): void {
		$previous = -1;
		foreach ( $needles as $needle ) {
			$position = strpos( $html, $needle );
			self::assertIsInt( $position, 'Missing expected marker: ' . $needle );
			self::assertGreaterThan( $previous, $position, 'Out-of-order marker: ' . $needle );
			$previous = $position;
		}
	}
}
