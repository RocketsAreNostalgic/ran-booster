<?php
/**
 * Shared underline tab strip constants and semantic `<nav>` renderer.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\Component;

/**
 * Shared underline tab strip constants and renderer used by provider overview and troubleshooting screens.
 */
final class SectionTabs {

	/** The tab strip wrapper; carries the bottom rule. */
	public const STRIP_CLASS = 'ran-booster-provider-task-tabs';

	/** The list that carries the shared section navigation track. */
	public const LIST_CLASS = 'filter-links ran-section-navigation ran-section-navigation--thin';

	/** One tab: link, current-view span or disabled button. */
	public const TAB_CLASS = 'ran-wp-ui-box-sizing ran-wp-ui-reset-a ran-wp-ui-outset-ring--focus-except-active ran-wp-ui-link is-unstyled ran-booster-provider-task-tab ran-section-navigation__link';

	/**
	 * Build escaped HTML for a semantic underline tab-strip `<nav>`.
	 *
	 * @param list<array{label: string, url: string, current?: bool, id?: string, icon?: string, attributes?: array<string, string|bool|null>}> $items
	 * @param list<string>                                                                                                                    $classes
	 * @param array<string, string|bool|null>                                                                                                 $attributes
	 */
	public static function markup(
		string $aria_label,
		array $items,
		array $classes = array(),
		array $attributes = array(),
		string $progress_label = ''
	): string {
		$nav_classes = array_values( array_unique( array_filter( array_merge( array( self::STRIP_CLASS ), array_map( 'trim', $classes ) ) ) ) );
		$nav_attrs   = ' class="' . esc_attr( implode( ' ', $nav_classes ) ) . '"'
			. ' aria-label="' . esc_attr( $aria_label ) . '"'
			. self::format_attributes( $attributes, array( 'class', 'aria-label' ) );

		$list_items = '';
		foreach ( $items as $item ) {
			$is_current  = true === ( $item['current'] ?? false );
			$item_id     = is_string( $item['id'] ?? null ) ? trim( $item['id'] ) : '';
			$link_attrs  = ( '' !== $item_id ? ' id="' . esc_attr( $item_id ) . '"' : '' )
				. ' class="' . esc_attr( self::TAB_CLASS . ( $is_current ? ' current' : '' ) ) . '"'
				. ' href="' . esc_url( $item['url'] ) . '"'
				. ( $is_current ? ' aria-current="page"' : '' )
				. self::format_attributes(
					is_array( $item['attributes'] ?? null ) ? $item['attributes'] : array(),
					array( 'id', 'class', 'href', 'aria-current' )
				);
			$icon        = is_string( $item['icon'] ?? null ) ? trim( $item['icon'] ) : '';
			$content     = '' !== $icon
				? AdminIcon::markup( $icon, 'ran-booster-icon--muted', 14 ) . '<span>' . esc_html( $item['label'] ) . '</span>'
				: esc_html( $item['label'] );
			$list_items .= '<li><a' . $link_attrs . '>' . $content . '</a></li>';
		}

		$progress = '' !== trim( $progress_label )
			? '<p class="ran-booster-provider-task-progress" data-ran-booster-provider-task-progress hidden><span class="spinner is-active" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html( $progress_label ) . '</span></p>'
			: '';

		return '<nav' . $nav_attrs . '><ul class="' . esc_attr( self::LIST_CLASS ) . '">' . $list_items . '</ul>' . $progress . '</nav>';
	}

	/**
	 * Echo the semantic underline tab-strip `<nav>`.
	 *
	 * @param list<array{label: string, url: string, current?: bool, id?: string, icon?: string, attributes?: array<string, string|bool|null>}> $items
	 * @param list<string>                                                                                                                    $classes
	 * @param array<string, string|bool|null>                                                                                                 $attributes
	 */
	public static function print(
		string $aria_label,
		array $items,
		array $classes = array(),
		array $attributes = array(),
		string $progress_label = ''
	): void {
		echo self::markup( $aria_label, $items, $classes, $attributes, $progress_label ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup() escapes every attribute, URL, icon, label, and progress text.
	}

	/**
	 * @param array<string, string|bool|null> $attributes
	 * @param list<string>                    $reserved
	 */
	private static function format_attributes( array $attributes, array $reserved ): string {
		$html = '';
		foreach ( $attributes as $name => $value ) {
			$lower = strtolower( $name );
			if ( in_array( $lower, $reserved, true ) || 1 !== preg_match( '/\A[a-z][a-z0-9:-]*\z/i', $name ) ) {
				continue;
			}
			if ( true === $value ) {
				$html .= ' ' . $name;
			} elseif ( is_string( $value ) ) {
				$escaped = in_array( $lower, array( 'hx-get', 'hx-post' ), true ) ? esc_url( $value ) : esc_attr( $value );
				$html   .= ' ' . $name . '="' . $escaped . '"';
			}
		}

		return $html;
	}
}
