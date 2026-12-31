<?php
/**
 * Shared decorative SVG icon and static ValidityIndicator field-error renderer.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\Component;

/**
 * Renders the unified SVG status and notice icon set.
 *
 * Notice.Root draws a 24px @wordpress/icons glyph for each notice intent
 * (info, caution, published and error; neutral has none) after its children. A
 * static notice carries the same SVG as markup, decorative and hidden from
 * assistive technology: the notice text carries the meaning. A notice whose
 * intent a script changes in place takes its new icon from the one per-page
 * template print_template() prints, through window.ranBoosterNotice.
 *
 * Readiness rows, webhook lifecycle steps and Extensions compatibility rows
 * share the same SVG icon set, extended with two Booster-drawn icons in the
 * same 24x24 viewBox and 1.5px stroke weight: not_applicable ("doesn't apply")
 * and not_checked ("not checked yet").
 */
final class NoticeIcon {

	/** The id of the per-page icon template. */
	public const TEMPLATE_ID = 'ran-booster-notice-icons';

	/**
	 * Notice intents emitted by markup(), print_intent() and print_template().
	 *
	 * @var list<string>
	 */
	public const NOTICE_INTENTS = array( 'info', 'warning', 'success', 'error' );

	/**
	 * Maps readiness and lifecycle row state classes to status icon keys.
	 *
	 * @var array<string,string>
	 */
	public const STATE_ICONS = array(
		'is-ok'      => 'success',
		'is-warning' => 'warning',
		'is-error'   => 'error',
		'is-info'    => 'info',
		'is-pending' => 'not_checked',
		'is-neutral' => 'not_applicable',
	);

	/**
	 * Path data per icon key, with whether the path joins its strokes round.
	 *
	 * @var array<string,list<array{0:string,1:bool}>>
	 */
	public const PATHS = array(
		'info'           => array(
			array( 'M12 16V11M12 9.5V8M19.25 12C19.25 16.0041 16.0041 19.25 12 19.25C7.99594 19.25 4.75 16.0041 4.75 12C4.75 7.99594 7.99594 4.75 12 4.75C16.0041 4.75 19.25 7.99594 19.25 12Z', true ),
		),
		'warning'        => array(
			array( 'M12 8L12 13M12 14.5L12 16M4.75 12C4.75 7.99593 7.99594 4.75 12 4.75C16.0041 4.75 19.25 7.99594 19.25 12C19.25 16.0041 16.0041 19.25 12 19.25C7.99594 19.25 4.75 16.0041 4.75 12Z', true ),
		),
		'success'        => array(
			array( 'M12 19.25C16.0041 19.25 19.25 16.0041 19.25 12C19.25 7.99594 16.0041 4.75 12 4.75C7.99594 4.75 4.75 7.99594 4.75 12C4.75 16.0041 7.99594 19.25 12 19.25Z', true ),
			array( 'M9 12L11 14L15 10', false ),
		),
		'error'          => array(
			array( 'M12 9L12 14M12 15.5V17M11.1284 5.04947L3.83827 18.0097C3.46331 18.6763 3.94502 19.5 4.70985 19.5H19.2902C20.055 19.5 20.5367 18.6763 20.1617 18.0097L12.8716 5.04947C12.4893 4.36982 11.5107 4.36982 11.1284 5.04947Z', false ),
		),
		'not_applicable' => array(
			array( 'M12 19.25C16.0041 19.25 19.25 16.0041 19.25 12C19.25 7.99594 16.0041 4.75 12 4.75C7.99594 4.75 4.75 7.99594 4.75 12C4.75 16.0041 7.99594 19.25 12 19.25Z', true ),
			array( 'M8.5 12H15.5', false ),
		),
		'not_checked'    => array(
			array( 'M10.49 4.91A7.25 7.25 0 0 1 13.51 4.91M15.95 5.92A7.25 7.25 0 0 1 18.08 8.05M19.09 10.49A7.25 7.25 0 0 1 19.09 13.51M18.08 15.95A7.25 7.25 0 0 1 15.95 18.08M13.51 19.09A7.25 7.25 0 0 1 10.49 19.09M8.05 18.08A7.25 7.25 0 0 1 5.92 15.95M4.91 13.51A7.25 7.25 0 0 1 4.91 10.49M5.92 8.05A7.25 7.25 0 0 1 8.05 5.92', false ),
		),
	);

	/**
	 * Returns the icon markup for a Notice intent, or an empty string for
	 * neutral and unknown intents.
	 */
	public static function markup( string $intent ): string {
		if ( ! in_array( $intent, self::NOTICE_INTENTS, true ) ) {
			return '';
		}

		return self::svg( $intent, '' );
	}

	/**
	 * Returns the decorative SVG icon markup for a status row or marker.
	 */
	public static function status_markup( string $status, string $class_name = 'ran-booster-status-icon', int $size = 20 ): string {
		if ( ! isset( self::PATHS[ $status ] ) ) {
			return '';
		}
		$modifier = 'is-' . str_replace( '_', '-', $status );
		$classes  = '' === trim( $class_name ) ? $modifier : trim( $class_name ) . ' ' . $modifier;

		return self::svg( $status, '', $classes, $size );
	}

	/**
	 * Prints the decorative SVG icon markup for a status key.
	 */
	public static function print_status( string $status, string $class_name = 'ran-booster-status-icon', int $size = 20 ): void {
		echo self::status_markup( $status, $class_name, $size ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- status_markup() escapes the class and path data; the rest is constant.
	}

	/**
	 * Maps a readiness or lifecycle row state class (for example `is-ok`) to
	 * its status icon key, or an empty string when unmapped.
	 */
	public static function status_for_state( string $state ): string {
		return self::STATE_ICONS[ $state ] ?? '';
	}

	/**
	 * Prints the decorative SVG icon markup for a readiness or lifecycle row
	 * state class.
	 */
	public static function print_state( string $state, string $class_name = 'ran-booster-status-icon', int $size = 20 ): void {
		self::print_status( self::status_for_state( $state ), $class_name, $size );
	}

	/**
	 * Returns the 16px decorative error icon used by static ValidityIndicator field errors (@wordpress/ui 0.26.0).
	 */
	public static function validity_error_markup(): string {
		return self::svg( 'error', '', 'ran-wp-ui-validity-indicator__icon', 16 );
	}

	/**
	 * Build a static `@wordpress/ui` ValidityIndicator invalid-field message paragraph.
	 *
	 * Plain `$message` text is escaped automatically; callers that need inline links inside
	 * the message pass pre-escaped HTML in `$message_html`.
	 *
	 * @param list<string>                    $classes
	 * @param array<string, string|bool|null> $attributes
	 * @param array<string, string|bool|null> $span_attributes
	 */
	public static function validity_indicator_markup(
		string $id,
		string $message = '',
		string $field = '',
		bool $hidden = false,
		?string $message_html = null,
		array $classes = array(),
		array $attributes = array(),
		array $span_attributes = array()
	): string {
		$class_list    = array_merge(
			array( 'ran-wp-ui-reset-p', 'ran-wp-ui-validity-indicator', 'is-invalid' ),
			array_values( array_filter( array_map( 'trim', $classes ), static fn ( string $token ): bool => '' !== $token ) )
		);
		$trimmed_field = trim( $field );
		$attrs         = ' id="' . esc_attr( $id ) . '" class="' . esc_attr( implode( ' ', $class_list ) ) . '"'
			. ( '' !== $trimmed_field ? ' data-ran-booster-field-error="' . esc_attr( $trimmed_field ) . '"' : '' )
			. self::format_attributes( $attributes, array( 'id', 'class', 'data-ran-booster-field-error', 'hidden' ) )
			. ( $hidden ? ' hidden' : '' );
		$span_attrs    = self::format_attributes( $span_attributes, array() );
		$body          = null !== $message_html ? $message_html : esc_html( $message );

		return '<p' . $attrs . '>' . self::validity_error_markup() . '<span' . $span_attrs . '>' . $body . '</span></p>';
	}

	/**
	 * Print a static `@wordpress/ui` ValidityIndicator invalid-field message paragraph.
	 *
	 * @param list<string>                    $classes
	 * @param array<string, string|bool|null> $attributes
	 * @param array<string, string|bool|null> $span_attributes
	 */
	public static function print_validity_error(
		string $id,
		string $message = '',
		string $field = '',
		bool $hidden = false,
		?string $message_html = null,
		array $classes = array(),
		array $attributes = array(),
		array $span_attributes = array()
	): void {
		echo self::validity_indicator_markup( $id, $message, $field, $hidden, $message_html, $classes, $attributes, $span_attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- validity_indicator_markup() escapes owned attributes and plain-text messages; callers supply pre-escaped message_html when used.
	}

	/**
	 * Prints the icon markup for a Notice intent.
	 */
	public static function print_intent( string $intent ): void {
		echo self::markup( $intent ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup() escapes the path data; the rest is constant.
	}

	/**
	 * Prints the one per-page template of the four intent icons that
	 * ran-booster-notice.js clones when a script changes a notice's intent in
	 * place. Each icon is keyed by its intent; the clone drops the key, so it
	 * matches markup() exactly.
	 */
	public static function print_template(): void {
		$icons = '';
		foreach ( self::NOTICE_INTENTS as $intent ) {
			$icons .= self::svg( $intent, ' data-ran-booster-notice-icon="' . $intent . '"' );
		}
		echo '<template id="' . esc_attr( self::TEMPLATE_ID ) . '">' . $icons . '</template>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- svg() escapes the path data; the intent keys and the rest are constant.
	}

	/**
	 * Returns the icon markup with extra constant attributes on the svg.
	 */
	private static function svg( string $intent, string $attributes, string $class_name = 'ran-wp-ui-notice__icon', int $size = 24 ): string {
		if ( ! isset( self::PATHS[ $intent ] ) ) {
			return '';
		}
		$paths = '';
		foreach ( self::PATHS[ $intent ] as $path ) {
			$paths .= '<path d="' . esc_attr( $path[0] ) . '"' . ( $path[1] ? ' stroke-linejoin="round"' : '' ) . '></path>';
		}

		return '<svg' . $attributes . ' class="' . esc_attr( $class_name ) . '" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="' . $size . '" height="' . $size . '" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" focusable="false">' . $paths . '</svg>';
	}

	/**
	 * @param array<string, string|bool|null> $attributes
	 * @param list<string>                    $reserved
	 */
	private static function format_attributes( array $attributes, array $reserved ): string {
		$output = '';
		foreach ( $attributes as $name => $value ) {
			$attr = strtolower( trim( $name ) );
			if ( in_array( $attr, $reserved, true ) || 1 !== preg_match( '/\A[a-z][a-z0-9:-]*\z/', $attr ) ) {
				continue;
			}
			$output .= true === $value ? ' ' . $attr : ( is_string( $value ) ? ' ' . $attr . '="' . esc_attr( $value ) . '"' : '' );
		}

		return $output;
	}
}
