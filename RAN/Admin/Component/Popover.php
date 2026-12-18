<?php

declare(strict_types=1);

namespace RAN\Admin\Component;

/**
 * Renders a background hint that the shared Popover enhances.
 *
 * Without JavaScript the hint is a native disclosure: an info toggle that
 * opens the text in place. assets/ran-booster-popover.js replaces the toggle
 * with the public `@wordpress/ui` Popover trigger and moves the same content
 * node into the popup, so the text is never shown twice.
 *
 * Only background read once belongs here. Warnings, errors, destructive or
 * credential consequences, consent, privacy notes, disabled-control reasons
 * and anything that gates a decision stay visible. The hint has no id, so
 * nothing may point aria-describedby at text that leaves the page.
 */
final class Popover {

	/**
	 * Returns the hint markup.
	 *
	 * @param string $label        Plain-text accessible name of the toggle and the popup title.
	 * @param string $content_html Escaped HTML of the hint body, usually one or more paragraphs.
	 */
	public static function markup( string $label, string $content_html ): string {
		return '<details class="ran-booster-popover" data-ran-booster-popover data-ran-booster-popover-close-label="' . esc_attr( __( 'Close', 'ran-booster' ) ) . '">'
			. '<summary class="ran-booster-popover__toggle">' . NoticeIcon::status_markup( 'info', 'ran-booster-popover__icon', 18 ) . '<span class="screen-reader-text">' . esc_html( $label ) . '</span></summary>'
			. '<div class="ran-booster-popover__content" data-ran-booster-popover-content>' . $content_html . '</div>'
			. '</details>';
	}

	/**
	 * Prints the hint markup.
	 *
	 * @param string $label        Plain-text accessible name of the toggle and the popup title.
	 * @param string $content_html Escaped HTML of the hint body.
	 */
	public static function print( string $label, string $content_html ): void {
		echo self::markup( $label, $content_html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup() escapes the label; callers pass escaped content.
	}
}
