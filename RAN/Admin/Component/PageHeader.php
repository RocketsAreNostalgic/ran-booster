<?php
/**
 * Shared responsive page identity header primitive for Booster admin screens.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\Component;

use RAN\Extension\ExtensionMetadata;

/**
 * Renders a balanced `<header class="ran-booster-identity-header">` for a top-level or entity screen.
 *
 * Callers own the enclosing `<section class="ran-booster-page-shell" aria-labelledby="...">`
 * landmark so screens without a page header (such as onboarding hero mode) keep balanced sections.
 */
final class PageHeader {

	/**
	 * Build escaped HTML for a balanced `<header class="ran-booster-identity-header">`.
	 *
	 * Pre-escaped HTML slots (`$title_html`, `$badges_html`, `$description_html`, `$meta_items`, `$actions_html`)
	 * must be escaped by the caller before passing them here.
	 *
	 * @param list<string>                    $meta_items
	 * @param list<string>                    $classes
	 * @param list<string>                    $heading_classes
	 * @param array<string, string|bool|null> $heading_attributes
	 */
	public static function markup(
		string|ExtensionMetadata|null $subject,
		string $title,
		string $heading_id,
		string $description = '',
		string $description_html = '',
		array $meta_items = array(),
		string $actions_html = '',
		string $badges_html = '',
		array $classes = array(),
		array $heading_classes = array(),
		array $heading_attributes = array(),
		bool $use_brand_color = false,
		string $icon_fallback = AdminIcon::FALLBACK_PROVIDER,
		string $title_html = ''
	): string {
		$header_classes     = self::merge_classes( 'ran-booster-identity-header', $classes );
		$title_classes      = self::merge_classes( 'ran-booster-page-heading__title', $heading_classes );
		$trimmed_id         = trim( $heading_id );
		$heading_attrs      = ( '' !== $trimmed_id ? ' id="' . esc_attr( $trimmed_id ) . '"' : '' )
			. ' class="' . esc_attr( implode( ' ', $title_classes ) ) . '"';
		$trimmed_title_html = trim( $title_html );
		$heading_html       = '' !== $trimmed_title_html ? $trimmed_title_html : esc_html( $title );
		$trimmed_badges     = trim( $badges_html );
		$trimmed_actions    = trim( $actions_html );
		$items              = array_values( array_filter( array_map( 'trim', $meta_items ), static fn ( string $item ): bool => '' !== $item ) );

		foreach ( $heading_attributes as $name => $value ) {
			$lower = strtolower( $name );
			if ( 'id' === $lower || 'class' === $lower || 1 !== preg_match( '/\A[a-z][a-z0-9:-]*\z/i', $name ) ) {
				continue;
			}
			if ( true === $value ) {
				$heading_attrs .= ' ' . $name;
			} elseif ( is_string( $value ) ) {
				$heading_attrs .= ' ' . $name . '="' . esc_attr( $value ) . '"';
			}
		}

		$meta_html = '';
		if ( array() !== $items ) {
			$meta_html = '<div class="ran-booster-identity-header__meta">'
				. implode( '<span class="ran-booster-identity-header__sep" aria-hidden="true">&bull;</span>', $items )
				. '</div>';
		} elseif ( '' !== trim( $description_html ) ) {
			$meta_html = '<p class="ran-booster-page-heading__description ran-booster-identity-header__meta">' . trim( $description_html ) . '</p>';
		} elseif ( '' !== trim( $description ) ) {
			$meta_html = '<p class="ran-booster-page-heading__description ran-booster-identity-header__meta">' . esc_html( trim( $description ) ) . '</p>';
		}

		return '<header class="' . esc_attr( implode( ' ', $header_classes ) ) . '">'
			. AdminIcon::identity_mark( $subject, '', $use_brand_color, $icon_fallback )
			. '<div class="ran-booster-identity-header__title-row"><h2' . $heading_attrs . '>' . $heading_html . '</h2>' . $trimmed_badges . '</div>'
			. $meta_html
			. ( '' !== $trimmed_actions ? '<div class="ran-booster-identity-header__actions">' . $trimmed_actions . '</div>' : '' )
			. '</header>';
	}

	/**
	 * Echo the balanced `<header class="ran-booster-identity-header">`.
	 *
	 * @param list<string>                    $meta_items
	 * @param list<string>                    $classes
	 * @param list<string>                    $heading_classes
	 * @param array<string, string|bool|null> $heading_attributes
	 */
	public static function print(
		string|ExtensionMetadata|null $subject,
		string $title,
		string $heading_id,
		string $description = '',
		string $description_html = '',
		array $meta_items = array(),
		string $actions_html = '',
		string $badges_html = '',
		array $classes = array(),
		array $heading_classes = array(),
		array $heading_attributes = array(),
		bool $use_brand_color = false,
		string $icon_fallback = AdminIcon::FALLBACK_PROVIDER,
		string $title_html = ''
	): void {
		echo self::markup( $subject, $title, $heading_id, $description, $description_html, $meta_items, $actions_html, $badges_html, $classes, $heading_classes, $heading_attributes, $use_brand_color, $icon_fallback, $title_html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup() escapes owned attributes/text and callers supply pre-escaped HTML slots.
	}

	/**
	 * @param list<string> $extra
	 * @return list<string>
	 */
	private static function merge_classes( string $base, array $extra ): array {
		$merged = array( $base );
		foreach ( $extra as $class_name ) {
			$trimmed = trim( $class_name );
			if ( '' !== $trimmed && ! in_array( $trimmed, $merged, true ) ) {
				$merged[] = $trimmed;
			}
		}

		return $merged;
	}
}
