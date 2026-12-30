<?php
/**
 * Shared package readiness checklist primitive.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\Component;

/**
 * Renders Booster's 3-column package readiness lists (status icon, label,
 * explicit `.ran-booster-readiness-item__message` value slot) with consistent
 * accessible naming. Keeps provider Push-to-Deploy's 4-column variant separate.
 *
 * @phpstan-type ReadinessListItem array{
 *     state: string,
 *     label: string,
 *     message?: string,
 *     message_html?: string,
 *     fix_url?: string|null,
 *     fix_label?: string|null,
 *     key?: string,
 *     value_id?: string,
 * }
 * @phpstan-type ReadinessListArgs array{
 *     classes?: list<string>,
 *     aria_label?: string,
 *     attributes?: array<string, string|bool|null>,
 *     key_attr?: string,
 *     trailing_html?: string,
 * }
 */
final class ReadinessList {

	/**
	 * Build escaped HTML for a package readiness `<ul>`.
	 *
	 * Callers passing `message_html` or `trailing_html` must supply pre-escaped HTML.
	 *
	 * @param list<ReadinessListItem> $items
	 * @param ReadinessListArgs       $args
	 */
	public static function markup( array $items, array $args = array() ): string {
		$classes = array_values( array_unique( array_merge( array( 'ran-booster-readiness-list' ), array_filter( array_map( 'trim', $args['classes'] ?? array() ), static fn ( string $c ): bool => '' !== $c ) ) ) );
		$extra   = '';
		foreach ( $args['attributes'] ?? array() as $attr => $attr_value ) {
			if ( in_array( strtolower( $attr ), array( 'class', 'aria-label' ), true ) || 1 !== preg_match( '/\A[a-z][a-z0-9:-]*\z/i', $attr ) ) {
				continue;
			}
			$extra .= true === $attr_value ? ' ' . $attr : ( is_string( $attr_value ) ? ' ' . $attr . '="' . esc_attr( $attr_value ) . '"' : '' );
		}
		$aria_label = trim( $args['aria_label'] ?? '' );
		$ul_attrs   = ' class="' . esc_attr( implode( ' ', $classes ) ) . '"' . ( '' !== $aria_label ? ' aria-label="' . esc_attr( $aria_label ) . '"' : '' ) . $extra;

		return '<ul' . $ul_attrs . '>' . self::items_markup( $items, $args['key_attr'] ?? '' ) . ( $args['trailing_html'] ?? '' ) . '</ul>';
	}

	/**
	 * Build escaped `<li>` markup for readiness rows without an outer `<ul>`.
	 *
	 * @param list<ReadinessListItem> $items
	 */
	public static function items_markup( array $items, string $key_attr = '' ): string {
		$key_attr = 1 === preg_match( '/\Adata-[a-z0-9-]+\z/', trim( $key_attr ) ) ? trim( $key_attr ) : '';
		$rows     = '';
		foreach ( $items as $item ) {
			$state       = trim( $item['state'] );
			$key         = trim( $item['key'] ?? '' );
			$value_id    = trim( $item['value_id'] ?? '' );
			$value_inner = array_key_exists( 'message_html', $item ) && '' !== trim( $item['message_html'] ) ? $item['message_html'] : esc_html( $item['message'] ?? '' );
			$fix_url     = is_string( $item['fix_url'] ?? null ) ? $item['fix_url'] : '';
			$fix_label   = is_string( $item['fix_label'] ?? null ) ? $item['fix_label'] : '';
			if ( '' !== $fix_url && '' !== $fix_label ) {
				$value_inner .= ' <a href="' . esc_url( $fix_url ) . '">' . esc_html( $fix_label ) . '</a>';
			}
			$rows .= '<li class="' . esc_attr( '' !== $state ? 'ran-booster-readiness-item ' . $state : 'ran-booster-readiness-item' ) . '"'
				. ( '' !== $key_attr && '' !== $key ? ' ' . $key_attr . '="' . esc_attr( $key ) . '"' : '' ) . '>'
				. NoticeIcon::status_markup( NoticeIcon::status_for_state( $state ) )
				. '<strong>' . esc_html( $item['label'] ) . '</strong>'
				. '<span' . ( '' !== $value_id ? ' id="' . esc_attr( $value_id ) . '"' : '' ) . ' class="ran-booster-readiness-item__message">'
				. $value_inner . '</span></li>';
		}

		return $rows;
	}

	/**
	 * Echo a package readiness `<ul>`.
	 *
	 * @param list<ReadinessListItem> $items
	 * @param ReadinessListArgs       $args
	 */
	public static function print( array $items, array $args = array() ): void {
		echo self::markup( $items, $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup() escapes owned attributes/text and callers escape message_html.
	}
}
