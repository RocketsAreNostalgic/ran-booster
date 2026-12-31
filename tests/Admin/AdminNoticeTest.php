<?php
/**
 * Unit tests for the shared AdminNotice WordPress-backed static notice helper.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminNotice;
use RAN\Admin\Component\NoticeIcon;

final class AdminNoticeTest extends TestCase {

	public function test_print_text_renders_inline_static_notice_with_escaped_message_and_icon(): void {
		ob_start();
		AdminNotice::print_text( 'warning', 'Check <script>alert(1)</script> settings.' );
		$html = (string) ob_get_clean();

		self::assertSame(
			'<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">'
			. '<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p>Check &lt;script&gt;alert(1)&lt;/script&gt; settings.</p></div>'
			. NoticeIcon::markup( 'warning' )
			. '</div>',
			$html
		);
	}

	public function test_markup_renders_structured_title_description_actions_dismiss_button_and_zero_attributes(): void {
		$html = AdminNotice::markup(
			'error',
			'<p>Body copy.</p>',
			array(
				'id'             => 'ran-booster-test-notice',
				'title'          => 'Update failed',
				'title_tag'      => 'h3',
				'title_id'       => 'ran-booster-test-heading',
				'actions'        => '<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="#retry">Retry</a>',
				'dismissible'    => true,
				'dismiss_button' => true,
				'global'         => true,
				'inline'         => false,
				'classes'        => array( 'ran-booster-custom-notice' ),
				'attributes'     => array(
					'data-ran-booster-flag' => true,
					'data-skipped'          => '0',
					'data-empty'            => '',
					'role'                  => 'alert',
					'tabindex'              => '-1',
					'data-omitted'          => false,
				),
			)
		);

		self::assertStringContainsString( 'id="ran-booster-test-notice"', $html );
		self::assertStringContainsString( 'class="notice notice-error is-dismissible ran-booster-custom-notice ran-wp-ui-notice ran-wp-ui-box-sizing is-error"', $html );
		self::assertStringContainsString( 'data-ran-booster-flag', $html );
		self::assertStringContainsString( 'data-skipped="0"', $html );
		self::assertStringContainsString( 'data-empty=""', $html );
		self::assertStringContainsString( 'role="alert"', $html );
		self::assertStringContainsString( 'tabindex="-1"', $html );
		self::assertStringNotContainsString( 'data-omitted', $html );
		self::assertStringContainsString( 'data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" data-ran-booster-ui-notice-scope="global"', $html );
		self::assertStringContainsString( '<h3 id="ran-booster-test-heading" class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Update failed</h3>', $html );
		self::assertStringContainsString( '<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content><p>Body copy.</p></div>', $html );
		self::assertStringContainsString( '<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions><a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="#retry">Retry</a></div>', $html );
		self::assertStringContainsString( '<button type="button" class="notice-dismiss" hidden style="display:none"><span class="screen-reader-text">Dismiss this notice.</span></button>', $html );
		self::assertStringEndsWith( NoticeIcon::markup( 'error' ) . '</div>', $html );
	}

	public function test_hidden_actions_container_and_neutral_intent(): void {
		$html = AdminNotice::markup(
			'neutral',
			'<p data-ran-booster-ui-notice-primary></p>',
			array(
				'actions_hidden' => true,
				'attributes'     => array( 'hidden' => true ),
			)
		);

		self::assertStringContainsString( 'class="notice inline ran-wp-ui-notice ran-wp-ui-box-sizing is-neutral"', $html );
		self::assertStringContainsString( ' hidden data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="neutral"', $html );
		self::assertStringContainsString( '<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions hidden></div></div>', $html );
		self::assertStringNotContainsString( '<svg', $html );
	}

	/** @return array<string, array{string, string}> */
	public static function intent_from_class_cases(): array {
		return array(
			'notice-info'     => array( 'notice-info', 'info' ),
			'notice-warning'  => array( 'notice-warning', 'warning' ),
			'notice-success'  => array( 'notice-success', 'success' ),
			'notice-error'    => array( 'notice-error', 'error' ),
			'notice-neutral'  => array( 'notice-neutral', 'neutral' ),
			'bare warning'    => array( 'warning', 'warning' ),
			'trimmed upper'   => array( '  NOTICE-ERROR  ', 'error' ),
			'mixed case'      => array( 'Notice-Success', 'success' ),
			'prefix only'     => array( 'notice-', 'info' ),
			'unknown class'   => array( 'notice-custom', 'info' ),
			'short non-match' => array( 'err', 'info' ),
			'empty string'    => array( '', 'info' ),
		);
	}

	#[DataProvider( 'intent_from_class_cases' )]
	public function test_intent_from_class_maps_known_classes_and_falls_back_safely( string $notice_class, string $expected ): void {
		self::assertSame( $expected, AdminNotice::intent_from_class( $notice_class ) );
	}

	public function test_print_field_error_summary_omits_empty_and_escapes_jump_links(): void {
		ob_start();
		AdminNotice::print_field_error_summary( array(), 'summary-empty', 'Nothing.' );
		self::assertSame( '', (string) ob_get_clean() );

		ob_start();
		AdminNotice::print_field_error_summary(
			array(
				'field-a' => 'Bad <branch>',
				'field-b' => 'Invalid "subdir"',
			),
			'ran-booster-package-error-summary',
			'Review the highlighted fields before saving.',
			array( 'data-ran-booster-package-error-summary' => true )
		);
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'id="ran-booster-package-error-summary"', $html );
		self::assertStringContainsString( 'role="alert"', $html );
		self::assertStringContainsString( 'tabindex="-1"', $html );
		self::assertStringContainsString( 'data-ran-booster-package-error-summary', $html );
		self::assertStringContainsString(
			'<p data-ran-booster-ui-notice-primary>Review the highlighted fields before saving.</p><ul data-ran-booster-field-error-summary><li><a href="#field-a">Bad &lt;branch&gt;</a></li><li><a href="#field-b">Invalid &quot;subdir&quot;</a></li></ul>',
			$html
		);
	}
}
