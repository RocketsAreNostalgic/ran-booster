<?php
/**
 * Shared WordPress-backed static @wordpress/ui Notice renderer.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\Component;

/**
 * Renders Booster's static @wordpress/ui Notice markup on top of WordPress Core's
 * wp_get_admin_notice() helper.
 *
 * WordPress owns the canonical outer .notice wrapper and attribute escaping;
 * Booster owns the static Notice classes, structured title/description/actions
 * parts, optional pre-hidden dismiss button, and trailing NoticeIcon.
 */
final class AdminNotice {

	/** @var list<string> */
	public const array INTENTS = array( 'info', 'warning', 'success', 'error', 'neutral' );

	/** @var list<string> */
	private const array TITLE_TAGS = array( 'div', 'h2', 'h3', 'h4' );

	/**
	 * Build static Notice HTML with separate title, description, and actions parts.
	 *
	 * Callers pass already-escaped inner HTML for $description, $args['title_html'],
	 * and $args['actions']; $args['title'] is escaped as plain text.
	 *
	 * @param string $intent      Notice intent: info, warning, success, error, or neutral.
	 * @param string $description Escaped HTML rendered inside .ran-wp-ui-notice__description.
	 * @param array{
	 *     title?: string,
	 *     title_html?: string,
	 *     title_tag?: 'div'|'h2'|'h3'|'h4',
	 *     title_id?: string,
	 *     actions?: string,
	 *     actions_hidden?: bool,
	 *     inline?: bool,
	 *     dismissible?: bool,
	 *     dismiss_button?: bool,
	 *     global?: bool,
	 *     id?: string,
	 *     classes?: list<string>,
	 *     attributes?: array<int|string, string|bool|null>,
	 *     notice_type?: string,
	 * } $args Optional parts and outer notice attributes.
	 */
	public static function markup( string $intent, string $description, array $args = array() ): string {
		$intent      = in_array( $intent, self::INTENTS, true ) ? $intent : 'info';
		$notice_type = isset( $args['notice_type'] )
			? trim( $args['notice_type'] )
			: ( 'neutral' === $intent ? '' : $intent );

		$classes = array();
		if ( ! array_key_exists( 'inline', $args ) || true === $args['inline'] ) {
			$classes[] = 'inline';
		}
		foreach ( $args['classes'] ?? array() as $class ) {
			$token = trim( $class );
			if ( '' !== $token ) {
				$classes[] = esc_attr( $token );
			}
		}
		$classes[] = 'ran-wp-ui-notice';
		$classes[] = 'ran-wp-ui-box-sizing';
		$classes[] = 'is-' . $intent;

		/** @var array<int|string, string> $attributes */
		$attributes = array();
		/** @var array<string, string> $falsy_attributes */
		$falsy_attributes = array();
		foreach ( $args['attributes'] ?? array() as $name => $value ) {
			if ( is_int( $name ) ) {
				if ( is_string( $value ) ) {
					$flag = self::sanitize_attribute_name( $value );
					if ( '' !== $flag ) {
						$attributes[] = $flag;
					}
				}
				continue;
			}

			$attr = self::sanitize_attribute_name( $name );
			if ( '' === $attr || false === $value || null === $value ) {
				continue;
			}
			if ( true === $value ) {
				$attributes[] = $attr;
				continue;
			}
			// WordPress's wp_get_admin_notice() checks `elseif ( $val )`, which drops "" and "0".
			$trimmed = trim( $value );
			if ( '' === $trimmed || '0' === $trimmed ) {
				$falsy_attributes[ $attr ] = $trimmed;
				continue;
			}
			$attributes[ $attr ] = $value;
		}

		$attributes[]                                    = 'data-ran-booster-ui-notice';
		$attributes['data-ran-booster-ui-notice-intent'] = $intent;
		if ( true === ( $args['global'] ?? false ) ) {
			$attributes['data-ran-booster-ui-notice-scope'] = 'global';
		}

		$parts      = '';
		$title_html = isset( $args['title_html'] ) && '' !== $args['title_html']
			? $args['title_html']
			: ( isset( $args['title'] ) && '' !== $args['title'] ? esc_html( $args['title'] ) : '' );
		if ( '' !== $title_html ) {
			$title_tag = isset( $args['title_tag'] ) && in_array( $args['title_tag'], self::TITLE_TAGS, true )
				? $args['title_tag']
				: 'div';
			$title_id  = isset( $args['title_id'] ) && '' !== trim( $args['title_id'] )
				? ' id="' . esc_attr( trim( $args['title_id'] ) ) . '"'
				: '';
			$parts    .= '<' . $title_tag . $title_id . ' class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">' . $title_html . '</' . $title_tag . '>';
		}

		$parts .= '<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>' . $description . '</div>';

		$actions        = $args['actions'] ?? '';
		$actions_hidden = true === ( $args['actions_hidden'] ?? false );
		if ( '' !== $actions || $actions_hidden ) {
			$parts .= '<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions' . ( $actions_hidden ? ' hidden' : '' ) . '>' . $actions . '</div>';
		}

		if ( true === ( $args['dismiss_button'] ?? false ) ) {
			$parts .= '<button type="button" class="notice-dismiss" hidden style="display:none"><span class="screen-reader-text">' . esc_html__( 'Dismiss this notice.', 'ran-booster' ) . '</span></button>';
		}

		$parts .= NoticeIcon::markup( $intent );

		$id     = isset( $args['id'] ) && '' !== trim( $args['id'] ) ? esc_attr( trim( $args['id'] ) ) : '';
		$markup = wp_get_admin_notice(
			$parts,
			array(
				'type'               => '' !== $notice_type ? esc_attr( $notice_type ) : '',
				'dismissible'        => true === ( $args['dismissible'] ?? false ),
				'id'                 => $id,
				'additional_classes' => $classes,
				'attributes'         => $attributes,
				'paragraph_wrap'     => false,
			)
		);

		if ( array() !== $falsy_attributes ) {
			$extra = '';
			foreach ( $falsy_attributes as $attr => $val ) {
				$extra .= ' ' . $attr . '="' . $val . '"';
			}
			$pos = strpos( $markup, '>' );
			if ( false !== $pos ) {
				$markup = substr( $markup, 0, $pos ) . $extra . substr( $markup, $pos );
			}
		}

		return $markup;
	}

	/**
	 * Print static Notice HTML with separate title, description, and actions parts.
	 *
	 * @param string $intent      Notice intent: info, warning, success, error, or neutral.
	 * @param string $description Escaped HTML rendered inside .ran-wp-ui-notice__description.
	 * @param array{
	 *     title?: string,
	 *     title_html?: string,
	 *     title_tag?: 'div'|'h2'|'h3'|'h4',
	 *     title_id?: string,
	 *     actions?: string,
	 *     actions_hidden?: bool,
	 *     inline?: bool,
	 *     dismissible?: bool,
	 *     dismiss_button?: bool,
	 *     global?: bool,
	 *     id?: string,
	 *     classes?: list<string>,
	 *     attributes?: array<int|string, string|bool|null>,
	 *     notice_type?: string,
	 * } $args Optional parts and outer notice attributes.
	 */
	public static function print( string $intent, string $description, array $args = array() ): void {
		echo self::markup( $intent, $description, $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup() delegates outer wrapper escaping to wp_get_admin_notice(); callers supply escaped inner HTML.
	}

	/**
	 * Build static Notice HTML for a plain-text single-paragraph message.
	 *
	 * @param string $intent  Notice intent: info, warning, success, error, or neutral.
	 * @param string $message Plain text message (escaped and wrapped in <p>).
	 * @param array{
	 *     title?: string,
	 *     title_html?: string,
	 *     title_tag?: 'div'|'h2'|'h3'|'h4',
	 *     title_id?: string,
	 *     actions?: string,
	 *     actions_hidden?: bool,
	 *     inline?: bool,
	 *     dismissible?: bool,
	 *     dismiss_button?: bool,
	 *     global?: bool,
	 *     id?: string,
	 *     classes?: list<string>,
	 *     attributes?: array<int|string, string|bool|null>,
	 *     notice_type?: string,
	 * } $args Optional parts and outer notice attributes.
	 */
	public static function text( string $intent, string $message, array $args = array() ): string {
		return self::markup( $intent, '<p>' . esc_html( $message ) . '</p>', $args );
	}

	/**
	 * Print static Notice HTML for a plain-text single-paragraph message.
	 *
	 * @param string $intent  Notice intent: info, warning, success, error, or neutral.
	 * @param string $message Plain text message (escaped and wrapped in <p>).
	 * @param array{
	 *     title?: string,
	 *     title_html?: string,
	 *     title_tag?: 'div'|'h2'|'h3'|'h4',
	 *     title_id?: string,
	 *     actions?: string,
	 *     actions_hidden?: bool,
	 *     inline?: bool,
	 *     dismissible?: bool,
	 *     dismiss_button?: bool,
	 *     global?: bool,
	 *     id?: string,
	 *     classes?: list<string>,
	 *     attributes?: array<int|string, string|bool|null>,
	 *     notice_type?: string,
	 * } $args Optional parts and outer notice attributes.
	 */
	public static function print_text( string $intent, string $message, array $args = array() ): void {
		echo self::text( $intent, $message, $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text() escapes $message and delegates wrapper escaping to wp_get_admin_notice().
	}

	private static function sanitize_attribute_name( string $name ): string {
		return (string) preg_replace( '/[^a-zA-Z0-9_:-]/', '', trim( $name ) );
	}
}
