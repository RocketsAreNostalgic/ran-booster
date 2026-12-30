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
	 * Renders a decorative bare "i" SVG inside the circular trigger so the
	 * button border itself forms the ring; assets/ran-booster-popover.js clones
	 * that SVG into the enhanced trigger button.
	 *
	 * @param string $label        Plain-text accessible name of the toggle and the popup title.
	 * @param string $content_html Escaped HTML of the hint body, usually one or more paragraphs.
	 */
	public static function markup( string $label, string $content_html ): string {
		return '<details class="ran-booster-popover" data-ran-booster-popover data-ran-booster-popover-close-label="' . esc_attr( __( 'Close', 'ran-booster' ) ) . '">'
			. '<summary class="ran-booster-popover__toggle">'
			. '<svg class="ran-booster-popover__icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 16.5V10.75M12 8.25V7.25"/></svg>'
			. '<span class="screen-reader-text">' . esc_html( $label ) . '</span></summary>'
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
