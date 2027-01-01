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
		array $attributes = array()
	): string {
		$nav_classes = array( self::STRIP_CLASS );
		foreach ( $classes as $class_name ) {
			$trimmed = trim( $class_name );
			if ( '' !== $trimmed && ! in_array( $trimmed, $nav_classes, true ) ) {
				$nav_classes[] = $trimmed;
			}
		}

		$nav_attrs = ' class="' . esc_attr( implode( ' ', $nav_classes ) ) . '"'
			. ' aria-label="' . esc_attr( $aria_label ) . '"'
			. self::format_attributes( $attributes, array( 'class', 'aria-label' ) );

		$list_items = '';
		foreach ( $items as $item ) {
			$is_current  = true === ( $item['current'] ?? false );
			$tab_class   = self::TAB_CLASS . ( $is_current ? ' current' : '' );
			$item_id     = is_string( $item['id'] ?? null ) ? trim( $item['id'] ) : '';
			$link_attrs  = ( '' !== $item_id ? ' id="' . esc_attr( $item_id ) . '"' : '' )
				. ' class="' . esc_attr( $tab_class ) . '"'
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

		return '<nav' . $nav_attrs . '><ul class="' . esc_attr( self::LIST_CLASS ) . '">' . $list_items . '</ul></nav>';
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
		array $attributes = array()
	): void {
		echo self::markup( $aria_label, $items, $classes, $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup() escapes all attributes, URLs, icons, and labels.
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
				$html .= ' ' . $name . '="' . esc_attr( $value ) . '"';
			}
		}

		return $html;
	}
}
