<?php

declare(strict_types=1);

namespace RAN\Admin\Component;

/**
 * The marker that ends a plain text link opening another site in a new tab.
 *
 * A decorative arrow for sighted users followed by the new-tab hint for
 * assistive technology. Print it as the last child of the anchor so the
 * accessible name reads "Label (opens in a new tab)" with no duplicate hint.
 */
final class ExternalLinkMarker {

	private const ARROW = '<span aria-hidden="true">↗</span>';

	/** The marker markup; the new-tab hint is escaped translated text. */
	public static function markup(): string {
		return self::ARROW . '<span class="screen-reader-text">' . esc_html__( ' (opens in a new tab)', 'ran-booster' ) . '</span>';
	}

	/**
	 * Give every new-tab text link in extension-supplied HTML exactly one marker.
	 *
	 * An anchor that already shows the arrow is left alone; one carrying only
	 * the new-tab hint gets the arrow before it; one with neither gets the full
	 * marker. Anchors without target="_blank" and anchors drawn as buttons are
	 * never touched. Idempotent, and an unclosed anchor is left as it was.
	 */
	public static function normalize_html( string $html ): string {
		if ( ! str_contains( $html, '<a' ) && ! str_contains( $html, '<A' ) ) {
			return $html;
		}

		$translated_hint = strtolower( trim( esc_html__( ' (opens in a new tab)', 'ran-booster' ) ) );

		$normalized = preg_replace_callback(
			'#<a\b((?:"[^"]*"|\'[^\']*\'|[^\'">])*)>((?:(?!<a\b|</a>).)*)</a>#is',
			static function ( array $found ) use ( $translated_hint ): string {
				$attributes = $found[1];
				$inner      = $found[2];

				$anchor = new \WP_HTML_Tag_Processor( '<a' . $attributes . '>' );
				if ( ! $anchor->next_tag() ) {
					return $found[0];
				}
				$target = $anchor->get_attribute( 'target' );
				$class  = $anchor->get_attribute( 'class' );

				if (
					! is_string( $target )
					|| '_blank' !== strtolower( $target )
					|| ( is_string( $class ) && str_contains( strtolower( $class ), 'button' ) )
					|| str_contains( $inner, '↗' )
				) {
					return $found[0];
				}

				$hint_offset = self::hint_span_offset( $inner, $translated_hint );
				if ( null !== $hint_offset ) {
					$before = substr( $inner, 0, $hint_offset );
					$gap    = ( '' === $before || 1 === preg_match( '/\s\z/', $before ) ) ? '' : ' ';
					$inner  = $before . $gap . self::ARROW . substr( $inner, $hint_offset );
				} else {
					$inner .= ( 1 === preg_match( '/\s\z|\A\z/', $inner ) ? '' : ' ' ) . self::markup();
				}

				return '<a' . $attributes . '>' . $inner . '</a>';
			},
			$html
		);

		return is_string( $normalized ) ? $normalized : $html;
	}

	/** Locate an existing screen-reader-text new-tab hint span via WP_HTML_Tag_Processor. */
	private static function hint_span_offset( string $inner, string $translated_hint ): ?int {
		if ( 1 > preg_match_all( '#(<span\b(?:"[^"]*"|\'[^\']*\'|[^\'">])*>)(.*?)</span>#is', $inner, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return null;
		}
		foreach ( $matches as $match ) {
			$span = new \WP_HTML_Tag_Processor( $match[1][0] );
			if ( ! $span->next_tag() || true !== $span->has_class( 'screen-reader-text' ) ) {
				continue;
			}
			$text = strtolower( trim( $match[2][0] ) );
			if ( '(opens in a new tab)' === $text || $translated_hint === $text ) {
				return $match[0][1];
			}
		}

		return null;
	}

	/** Print the marker markup. */
	public static function print(): void {
		echo self::markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Constant markup around an escaped translation.
	}
}
