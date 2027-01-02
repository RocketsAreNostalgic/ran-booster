<?php
/**
 * Shared disclosure, static disclosure-card, and disabled switch-trigger primitives.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\Component;

/**
 * Renders Booster's `@wordpress/ui` CollapsibleCard progressive-enhancement disclosures,
 * non-collapsible disclosure cards, and permanently disabled working-copy triggers.
 *
 * Distinct pure static entrypoints (`markup()` / `print()`, `card()` / `print_card()`,
 * `static_card()`, and `disabled_trigger()`) preserve one-way boundaries without caller-mode flags.
 *
 * @phpstan-type AdminDisclosureArgs array{
 *     density?: 'compact'|'prominent',
 *     open?: bool,
 *     heading_tag?: ''|'h3'|'h4',
 *     heading_id?: string,
 *     heading_classes?: list<string>,
 *     icon?: string,
 *     icon_class?: string,
 *     label_html?: string,
 *     id?: string,
 *     classes?: list<string>,
 *     attributes?: array<string, string|bool|null>,
 *     details_id?: string,
 *     details_classes?: list<string>,
 *     details_attributes?: array<string, string|bool|null>,
 *     summary_id?: string,
 *     summary_aria_label?: string,
 *     meta_html?: string,
 *     meta_tag?: 'span'|'small',
 *     meta_id?: string,
 *     meta_classes?: list<string>,
 *     meta_attributes?: array<string, string|bool|null>,
 *     body_classes?: list<string>,
 *     tone?: ''|'warning'|'danger',
 *     force_open?: bool,
 *     disabled?: bool,
 *     disabled_describedby?: string,
 * }
 * @phpstan-type AdminDisclosureCardArgs array{
 *     heading_tag?: 'h3'|'h4',
 *     density?: 'compact'|'prominent',
 *     description_html?: string,
 *     description_classes?: list<string>,
 *     description_attributes?: array<string, string|bool|null>,
 *     meta_html?: string,
 *     meta_classes?: list<string>,
 *     meta_attributes?: array<string, string|bool|null>,
 *     id?: string,
 *     classes?: list<string>,
 *     attributes?: array<string, string|bool|null>,
 *     details_id?: string,
 *     open?: bool,
 *     heading_id?: string,
 *     body_classes?: list<string>,
 * }
 * @phpstan-type AdminDisclosureStaticCardArgs array{
 *     heading_tag?: 'h3'|'h4',
 *     description_html?: string,
 *     badge_html?: string,
 *     id?: string,
 *     classes?: list<string>,
 *     attributes?: array<string, string|bool|null>,
 * }
 * @phpstan-type AdminDisclosureDisabledTriggerArgs array{
 *     heading_tag?: 'h3'|'h4',
 *     icon?: string,
 *     icon_class?: string,
 *     describedby?: string,
 *     title?: string,
 *     classes?: list<string>,
 *     attributes?: array<string, string|bool|null>,
 *     button_attributes?: array<string, string|bool|null>,
 * }
 */
final class AdminDisclosure {

	private const array HEADING_TAGS = array( 'h3', 'h4' );
	private const array TONES        = array( 'warning', 'danger' );

	/**
	 * Build escaped HTML for an interactive progressive-enhancement disclosure host.
	 *
	 * Pre-escaped HTML slots (`$body_html`, `label_html`, `meta_html`) must be escaped by the caller.
	 * `icon` and `icon_class` require a non-empty `heading_tag` (`h3` or `h4`) to persist across JS `CollapsibleCard` mount.
	 *
	 * @param AdminDisclosureArgs $args
	 */
	public static function markup( string $kind, string $label, string $body_html, array $args = array() ): string {
		$disabled    = true === ( $args['disabled'] ?? false );
		$describedby = trim( $args['disabled_describedby'] ?? '' );
		$tone        = $args['tone'] ?? '';
		$host_attrs  = self::id_attr( $args['id'] ?? '' ) . self::class_attr( self::merge_classes( array(), $args['classes'] ?? array() ) )
			. ' data-ran-booster-ui-disclosure="' . esc_attr( $kind ) . '"'
			. ' data-ran-booster-ui-disclosure-density="' . ( 'prominent' === ( $args['density'] ?? 'compact' ) ? 'prominent' : 'compact' ) . '"'
			. ( in_array( $tone, self::TONES, true ) ? ' data-ran-booster-ui-disclosure-tone="' . $tone . '"' : '' )
			. ( $disabled ? ' data-ran-booster-disclosure-disabled="true"' : '' )
			. ( $disabled && '' !== $describedby ? ' data-ran-booster-disclosure-describedby="' . esc_attr( $describedby ) . '"' : '' )
			. self::render_attributes( $args['attributes'] ?? array(), array( 'id', 'class', 'data-ran-booster-ui-disclosure', 'data-ran-booster-ui-disclosure-density', 'data-ran-booster-ui-disclosure-tone', 'data-ran-booster-disclosure-disabled', 'data-ran-booster-disclosure-describedby' ) );

		$details_attrs = self::id_attr( $args['details_id'] ?? '' ) . ' data-ran-booster-ui-disclosure-fallback'
			. self::class_attr( self::merge_classes( array( 'ran-booster-disclosure' ), $args['details_classes'] ?? array() ) )
			. self::render_attributes( $args['details_attributes'] ?? array(), array( 'id', 'class', 'open', 'data-ran-booster-ui-disclosure-fallback', 'data-ran-booster-force-open' ) )
			. ( ! $disabled && true === ( $args['open'] ?? false ) ? ' open' : '' )
			. ( ! $disabled && true === ( $args['force_open'] ?? false ) ? ' data-ran-booster-force-open' : '' );

		$summary_aria  = trim( $args['summary_aria_label'] ?? '' );
		$summary_attrs = self::id_attr( $args['summary_id'] ?? '' )
			. ( '' !== $summary_aria ? ' aria-label="' . esc_attr( $summary_aria ) . '"' : '' )
			. ( $disabled ? ' aria-disabled="true"' : '' )
			. ( $disabled && '' !== $describedby ? ' aria-describedby="' . esc_attr( $describedby ) . '"' : '' );

		$icon_svg     = '' !== trim( $args['icon'] ?? '' ) ? AdminIcon::markup( trim( $args['icon'] ?? '' ), $args['icon_class'] ?? 'ran-booster-icon--muted', 16 ) : '';
		$label_markup = '' !== trim( $args['label_html'] ?? '' )
			? ( $args['label_html'] ?? '' )
			: ( '' !== $icon_svg ? '<span class="ran-booster-inline-label">' . $icon_svg . '<span>' . esc_html( $label ) . '</span></span>' : esc_html( $label ) );
		$heading_tag  = $args['heading_tag'] ?? '';
		$heading      = in_array( $heading_tag, self::HEADING_TAGS, true )
			? '<span' . self::id_attr( $args['heading_id'] ?? '' ) . self::class_attr( self::merge_classes( array(), $args['heading_classes'] ?? array() ) )
				. ' data-ran-booster-ui-disclosure-heading="' . $heading_tag . '" role="heading" aria-level="' . ( 'h3' === $heading_tag ? '3' : '4' ) . '">' . $label_markup . '</span>'
			: $label_markup;

		$meta_html   = $args['meta_html'] ?? '';
		$meta_id     = trim( $args['meta_id'] ?? '' );
		$meta_tag    = 'small' === ( $args['meta_tag'] ?? 'span' ) ? 'small' : 'span';
		$meta_markup = '' !== trim( $meta_html ) || '' !== $meta_id
			? '<' . $meta_tag . self::id_attr( $meta_id ) . self::class_attr( self::merge_classes( array(), $args['meta_classes'] ?? array() ) )
				. ' data-ran-booster-ui-disclosure-meta' . self::render_attributes( $args['meta_attributes'] ?? array(), array( 'id', 'class', 'data-ran-booster-ui-disclosure-meta' ) )
				. '>' . $meta_html . '</' . $meta_tag . '>'
			: '';

		$body_classes = self::merge_classes( array( 'ran-booster-disclosure__body' ), $args['body_classes'] ?? array() );
		return '<div' . $host_attrs . '><details' . $details_attrs . '><summary' . $summary_attrs . '>' . $heading . $meta_markup . '</summary>'
			. '<div' . self::class_attr( $body_classes ) . ' data-ran-booster-ui-disclosure-content>' . $body_html . '</div></details></div>';
	}

	/**
	 * Echo an interactive progressive-enhancement disclosure host.
	 *
	 * @param AdminDisclosureArgs $args
	 */
	public static function print( string $kind, string $label, string $body_html, array $args = array() ): void {
		echo self::markup( $kind, $label, $body_html, $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup() escapes owned attributes/text and callers supply pre-escaped HTML slots.
	}

	/**
	 * Build escaped HTML for a structured interactive `.ran-booster-disclosure-card`.
	 *
	 * @param AdminDisclosureCardArgs $args
	 */
	public static function card( string $kind, string $title_html, string $body_html, array $args = array() ): string {
		$description = $args['description_html'] ?? '';
		$label_html  = '<span class="ran-booster-disclosure-card__title">' . $title_html . '</span>'
			. ( '' !== trim( $description )
				? '<span' . self::class_attr( self::merge_classes( array( 'ran-booster-disclosure-card__description' ), $args['description_classes'] ?? array() ) )
					. self::render_attributes( $args['description_attributes'] ?? array(), array( 'class' ) ) . '>' . $description . '</span>'
				: '' );
		$card_args   = array(
			'density'         => $args['density'] ?? 'prominent',
			'open'            => $args['open'] ?? false,
			'heading_tag'     => $args['heading_tag'] ?? 'h3',
			'heading_id'      => $args['heading_id'] ?? '',
			'heading_classes' => array( 'ran-booster-disclosure-card__heading' ),
			'label_html'      => $label_html,
			'id'              => $args['id'] ?? '',
			'classes'         => self::merge_classes( array( 'ran-booster-disclosure-card' ), $args['classes'] ?? array() ),
			'attributes'      => $args['attributes'] ?? array(),
			'details_id'      => $args['details_id'] ?? '',
			'meta_html'       => $args['meta_html'] ?? '',
			'meta_classes'    => $args['meta_classes'] ?? array( 'ran-booster-disclosure-card__meta' ),
			'meta_attributes' => $args['meta_attributes'] ?? array(),
			'body_classes'    => $args['body_classes'] ?? array(),
		);
		return self::markup( $kind, '', $body_html, $card_args );
	}

	/**
	 * Echo a structured interactive `.ran-booster-disclosure-card`.
	 *
	 * @param AdminDisclosureCardArgs $args
	 */
	public static function print_card( string $kind, string $title_html, string $body_html, array $args = array() ): void {
		echo self::card( $kind, $title_html, $body_html, $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- card() delegates to markup() and escapes owned attributes.
	}

	/**
	 * Build escaped HTML for a non-collapsible `.ran-booster-disclosure-card--static` header card.
	 *
	 * @param AdminDisclosureStaticCardArgs $args
	 */
	public static function static_card( string $title_html, array $args = array() ): string {
		$tag         = in_array( $args['heading_tag'] ?? 'h3', self::HEADING_TAGS, true ) ? ( $args['heading_tag'] ?? 'h3' ) : 'h3';
		$host_attrs  = self::id_attr( $args['id'] ?? '' ) . self::class_attr( self::merge_classes( array( 'ran-booster-disclosure-card' ), array_merge( $args['classes'] ?? array(), array( 'ran-booster-disclosure-card--static' ) ) ) ) . self::render_attributes( $args['attributes'] ?? array(), array( 'id', 'class' ) );
		$description = $args['description_html'] ?? '';
		$badge       = $args['badge_html'] ?? '';
		return '<div' . $host_attrs . '><div class="ran-booster-disclosure-card__header"><div class="ran-booster-disclosure-card__row"><div class="ran-booster-disclosure-card__heading"><' . $tag . ' class="ran-booster-disclosure-card__title">' . $title_html . '</' . $tag . '>'
			. ( '' !== trim( $description ) ? '<span class="ran-booster-disclosure-card__description">' . $description . '</span>' : '' )
			. '</div>' . ( '' !== trim( $badge ) ? '<span class="ran-booster-disclosure-card__meta">' . $badge . '</span>' : '' ) . '</div></div></div>';
	}

	/**
	 * Build escaped HTML for a permanently disabled working-copy switch trigger matching compact disclosure geometry.
	 *
	 * @param AdminDisclosureDisabledTriggerArgs $args
	 */
	public static function disabled_trigger( string $label, string $id, string $heading_id, array $args = array() ): string {
		$tag          = in_array( $args['heading_tag'] ?? 'h4', self::HEADING_TAGS, true ) ? ( $args['heading_tag'] ?? 'h4' ) : 'h4';
		$describedby  = trim( $args['describedby'] ?? '' );
		$title        = trim( $args['title'] ?? '' );
		$host_attrs   = self::class_attr( self::merge_classes( array( 'ran-booster-disclosure', 'ran-booster-switch-disclosure' ), array_merge( $args['classes'] ?? array(), array( 'ran-booster-switch-disclosure--disabled' ) ) ) ) . self::render_attributes( $args['attributes'] ?? array(), array( 'class' ) );
		$button_attrs = ' type="button"' . self::id_attr( $id ) . ' class="ran-booster-switch-disclosure__disabled-trigger" disabled="disabled" aria-disabled="true"'
			. ( '' !== $describedby ? ' aria-describedby="' . esc_attr( $describedby ) . '"' : '' ) . ( '' !== $title ? ' title="' . esc_attr( $title ) . '"' : '' )
			. self::render_attributes( $args['button_attributes'] ?? array(), array( 'type', 'id', 'class', 'disabled', 'aria-disabled', 'aria-describedby', 'title' ) );
		$icon_svg     = '' !== trim( $args['icon'] ?? '' ) ? AdminIcon::markup( trim( $args['icon'] ?? '' ), $args['icon_class'] ?? 'ran-booster-icon--muted', 16 ) : '';
		$button_label = '' !== $icon_svg
			? '<span class="ran-booster-inline-label">' . $icon_svg . '<span>' . esc_html( $label ) . '</span></span>'
			: '<span>' . esc_html( $label ) . '</span>';
		return '<div' . $host_attrs . '><' . $tag . self::id_attr( $heading_id ) . ' class="ran-booster-switch-disclosure__heading"><button' . $button_attrs . '>' . $button_label . '</button></' . $tag . '></div>';
	}

	private static function id_attr( string $id ): string {
		$trimmed = trim( $id );
		return '' !== $trimmed ? ' id="' . esc_attr( $trimmed ) . '"' : '';
	}

	/** @param list<string> $classes */
	private static function class_attr( array $classes ): string {
		return array() !== $classes ? ' class="' . esc_attr( implode( ' ', $classes ) ) . '"' : '';
	}

	/**
	 * @param list<string> $base
	 * @param list<string> $extra
	 * @return list<string>
	 */
	private static function merge_classes( array $base, array $extra ): array {
		foreach ( $extra as $class_name ) {
			$tokens = preg_split( '/\s+/', trim( $class_name ) );
			foreach ( is_array( $tokens ) ? $tokens : array() as $token ) {
				if ( '' !== $token && ! in_array( $token, $base, true ) ) {
					$base[] = $token;
				}
			}
		}
		return $base;
	}

	/**
	 * @param array<string, string|bool|null> $attributes
	 * @param list<string>                    $reserved
	 */
	private static function render_attributes( array $attributes, array $reserved ): string {
		$output = '';
		foreach ( $attributes as $name => $value ) {
			if ( in_array( strtolower( $name ), $reserved, true ) || 1 !== preg_match( '/\A[a-z][a-z0-9:-]*\z/i', $name ) ) {
				continue;
			}
			$output .= true === $value ? ' ' . $name : ( is_string( $value ) ? ' ' . $name . '="' . esc_attr( $value ) . '"' : '' );
		}
		return $output;
	}
}
