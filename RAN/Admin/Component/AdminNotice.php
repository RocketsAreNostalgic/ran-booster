<?php
/**
 * Shared WordPress-backed static @wordpress/ui Notice renderer.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\Component;

/**
 * Renders Booster's static @wordpress/ui Notice markup on top of WordPress Core's wp_get_admin_notice() helper.
 *
 * @phpstan-type AdminNoticeArgs array{
 *     title?: string,
 *     title_html?: string,
 *     title_tag?: 'div'|'h2'|'h3'|'h4',
 *     title_id?: string,
 *     icon_html?: string,
 *     actions?: string,
 *     actions_hidden?: bool,
 *     inline?: bool,
 *     dismissible?: bool,
 *     dismiss_button?: bool,
 *     global?: bool,
 *     id?: string,
 *     classes?: list<string>,
 *     attributes?: array<string, string|bool|null>,
 *     notice_type?: string,
 * }
 */
final class AdminNotice {

	public const array INTENTS = array( 'info', 'warning', 'success', 'error', 'neutral' );

	private const array TITLE_TAGS = array( 'div', 'h2', 'h3', 'h4' );

	/**
	 * Map a WordPress notice-* class name (or bare intent) to a supported AdminNotice intent.
	 *
	 * @return 'info'|'warning'|'success'|'error'|'neutral'
	 */
	public static function intent_from_class( string $notice_class ): string {
		return match ( strtolower( trim( $notice_class ) ) ) {
			'notice-info', 'info'       => 'info',
			'notice-warning', 'warning' => 'warning',
			'notice-success', 'success' => 'success',
			'notice-error', 'error'     => 'error',
			'notice-neutral', 'neutral' => 'neutral',
			default                     => 'info',
		};
	}

	/**
	 * Build static Notice HTML with separate title, description, and actions parts.
	 *
	 * @param AdminNoticeArgs $args Optional parts and outer notice attributes.
	 */
	public static function markup( string $intent, string $description, array $args = array() ): string {
		$intent      = in_array( $intent, self::INTENTS, true ) ? $intent : 'info';
		$notice_type = isset( $args['notice_type'] )
			? trim( $args['notice_type'] )
			: ( 'neutral' === $intent ? '' : $intent );

		$classes = ( ! array_key_exists( 'inline', $args ) || true === $args['inline'] ) ? array( 'inline' ) : array();
		foreach ( $args['classes'] ?? array() as $class ) {
			$token = trim( $class );
			if ( '' !== $token ) {
				$classes[] = $token;
			}
		}
		$classes[] = 'ran-wp-ui-notice';
		$classes[] = 'ran-wp-ui-box-sizing';
		$classes[] = 'is-' . $intent;

		/** @var array<int|string, string> $attributes */
		$attributes = array();
		foreach ( $args['attributes'] ?? array() as $name => $value ) {
			$attr = (string) preg_replace( '/[^a-zA-Z0-9_:-]/', '', trim( $name ) );
			if ( '' === $attr || false === $value || null === $value ) {
				continue;
			}
			if ( true === $value ) {
				$attributes[] = $attr;
			} else {
				$attributes[ $attr ] = $value;
			}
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
			$title_tag = isset( $args['title_tag'] ) && in_array( $args['title_tag'], self::TITLE_TAGS, true ) ? $args['title_tag'] : 'div';
			$title_id  = isset( $args['title_id'] ) && '' !== trim( $args['title_id'] ) ? ' id="' . esc_attr( trim( $args['title_id'] ) ) . '"' : '';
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

		$parts .= isset( $args['icon_html'] ) && '' !== $args['icon_html']
			? $args['icon_html']
			: NoticeIcon::markup( $intent );

		return wp_get_admin_notice(
			$parts,
			array(
				'type'               => $notice_type,
				'dismissible'        => true === ( $args['dismissible'] ?? false ),
				'id'                 => isset( $args['id'] ) ? trim( $args['id'] ) : '',
				'additional_classes' => $classes,
				'attributes'         => $attributes,
				'paragraph_wrap'     => false,
			)
		);
	}

	/**
	 * Print static Notice HTML with separate title, description, and actions parts.
	 *
	 * @param AdminNoticeArgs $args Optional parts and outer notice attributes.
	 */
	public static function print( string $intent, string $description, array $args = array() ): void {
		echo self::markup( $intent, $description, $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup() delegates outer wrapper escaping to wp_get_admin_notice(); callers supply escaped inner HTML.
	}

	/**
	 * Print static Notice HTML for a plain-text single-paragraph message.
	 *
	 * @param AdminNoticeArgs $args Optional parts and outer notice attributes.
	 */
	public static function print_text( string $intent, string $message, array $args = array() ): void {
		echo self::markup( $intent, '<p>' . esc_html( $message ) . '</p>', $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $message is escaped here and markup() delegates wrapper escaping to wp_get_admin_notice().
	}

	/**
	 * Print an accessible alert notice summarizing multiple invalid fields as jump links.
	 *
	 * @param array<string, string>           $field_errors Map of target input element ID => plain-text error message.
	 * @param string                          $id           Outer notice element ID.
	 * @param string                          $lead         Plain-text summary sentence above the field link list.
	 * @param array<string, string|bool|null> $attributes   Additional outer notice attributes merged with alert/focus defaults.
	 */
	public static function print_field_error_summary(
		array $field_errors,
		string $id,
		string $lead,
		array $attributes = array()
	): void {
		if ( array() === $field_errors ) {
			return;
		}
		$items = '';
		foreach ( $field_errors as $target_id => $message ) {
			$items .= '<li><a href="#' . esc_attr( $target_id ) . '">' . esc_html( $message ) . '</a></li>';
		}
		self::print(
			'error',
			'<p data-ran-booster-ui-notice-primary>' . esc_html( $lead ) . '</p><ul data-ran-booster-field-error-summary>' . $items . '</ul>',
			array(
				'id'         => $id,
				'attributes' => array_merge(
					array(
						'role'     => 'alert',
						'tabindex' => '-1',
					),
					$attributes
				),
			)
		);
	}
}
