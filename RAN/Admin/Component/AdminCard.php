<?php
/**
 * Shared 3-layer @wordpress/ui Card surface shell renderer.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\Component;

/** Renders Booster's static 3-layer `.ran-booster-card` surface shell. */
final class AdminCard {

	private const array TAGS = array( 'div', 'section' );

	/**
	 * Build the opening 3-layer `.ran-booster-card` surface shell markup.
	 *
	 * @param 'div'|'section'                 $tag
	 * @param list<string>                    $classes
	 * @param array<string, string|bool|null> $attributes
	 */
	public static function open_markup(
		string $surface,
		string $tag = 'div',
		string $id = '',
		array $classes = array(),
		bool $footed = false,
		string $aria_labelledby = '',
		array $attributes = array()
	): string {
		$resolved_tag = in_array( $tag, self::TAGS, true ) ? $tag : 'div';
		$class_list   = array_values( array_filter( array_map( 'trim', $classes ), static fn ( string $token ): bool => '' !== $token ) );
		if ( ! in_array( 'ran-booster-card', $class_list, true ) ) {
			$class_list[] = 'ran-booster-card';
		}
		$trimmed_id    = trim( $id );
		$trimmed_label = trim( $aria_labelledby );
		$attrs         = ( '' !== $trimmed_id ? ' id="' . esc_attr( $trimmed_id ) . '"' : '' )
			. ' class="' . esc_attr( implode( ' ', $class_list ) ) . '"'
			. ' data-ran-booster-card="' . esc_attr( $surface ) . '"'
			. ( '' !== $trimmed_label ? ' aria-labelledby="' . esc_attr( $trimmed_label ) . '"' : '' );

		foreach ( $attributes as $name => $value ) {
			$attr = strtolower( trim( $name ) );
			if ( in_array( $attr, array( 'id', 'class', 'data-ran-booster-card', 'aria-labelledby' ), true ) || 1 !== preg_match( '/\A[a-z][a-z0-9:-]*\z/', $attr ) ) {
				continue;
			}
			$attrs .= true === $value ? ' ' . $attr : ( is_string( $value ) ? ' ' . $attr . '="' . esc_attr( $value ) . '"' : '' );
		}

		$content_class = $footed ? 'ran-booster-card__content ran-booster-card__content--footed' : 'ran-booster-card__content';

		return '<' . $resolved_tag . $attrs . '><div class="ran-wp-ui-card ran-wp-ui-box-sizing ran-booster-card__surface"><div class="' . $content_class . '">';
	}

	/**
	 * Print the opening 3-layer `.ran-booster-card` surface shell markup.
	 *
	 * @param 'div'|'section'                 $tag
	 * @param list<string>                    $classes
	 * @param array<string, string|bool|null> $attributes
	 */
	public static function open(
		string $surface,
		string $tag = 'div',
		string $id = '',
		array $classes = array(),
		bool $footed = false,
		string $aria_labelledby = '',
		array $attributes = array()
	): void {
		echo self::open_markup( $surface, $tag, $id, $classes, $footed, $aria_labelledby, $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- open_markup() escapes every attribute and token.
	}

	/**
	 * Print the closing tags matching open() for a `div` or `section` card shell.
	 *
	 * @param 'div'|'section' $tag
	 */
	public static function close( string $tag = 'div' ): void {
		echo '</div></div></' . ( in_array( $tag, self::TAGS, true ) ? $tag : 'div' ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Tag is allowlisted to div|section.
	}
}
