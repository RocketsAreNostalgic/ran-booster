<?php
/**
 * Shared toggle switch + status-pill row primitive.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\Component;

/**
 * Renders Booster's canonical switch label and inline switch + StatusBadge row.
 *
 * Scoped strictly to `<label class="ran-booster-settings__switch-label">` plus
 * `<div class="ran-booster-settings__switch-row">` (progressive-enhancement
 * `[data-ran-booster-ui-switch]` host with a single `<span>` fallback wrapper
 * and paired `StatusBadge`), leaving fieldsets, legends, hidden inputs, help
 * text, and submit actions with callers.
 *
 * @phpstan-type SwitchRowArgs array{
 *     value?: string,
 *     checked?: bool,
 *     badge_checked?: bool,
 *     disabled?: bool,
 *     describedby?: string,
 *     invalid?: bool,
 *     form_id?: string,
 *     input_attributes?: array<string, string|bool|null>,
 * }
 */
final class SwitchRow {

	private const array RESERVED_INPUT_ATTRIBUTES = array( 'id', 'type', 'role', 'aria-labelledby', 'aria-describedby', 'name', 'value', 'checked', 'disabled', 'form', 'aria-invalid' );

	/**
	 * Build escaped HTML for a switch label and switch + status-pill row.
	 *
	 * @param SwitchRowArgs $args
	 */
	public static function markup( string $kind, string $id, string $name, string $label, array $args = array() ): string {
		$checked       = true === ( $args['checked'] ?? false );
		$badge_checked = array_key_exists( 'badge_checked', $args ) ? true === $args['badge_checked'] : $checked;
		$describedby   = trim( $args['describedby'] ?? '' );
		$form_id       = trim( $args['form_id'] ?? '' );
		$label_id      = $id . '-label';
		$extra_attrs   = '';
		foreach ( $args['input_attributes'] ?? array() as $attr => $attr_value ) {
			if ( in_array( strtolower( $attr ), self::RESERVED_INPUT_ATTRIBUTES, true ) || 1 !== preg_match( '/\A[a-z][a-z0-9:-]*\z/i', $attr ) ) {
				continue;
			}
			$extra_attrs .= true === $attr_value ? ' ' . $attr : ( is_string( $attr_value ) ? ' ' . $attr . '="' . esc_attr( $attr_value ) . '"' : '' );
		}
		$input_attrs = ' id="' . esc_attr( $id ) . '" type="checkbox" role="switch" aria-labelledby="' . esc_attr( $label_id ) . '"'
			. ( '' !== $describedby ? ' aria-describedby="' . esc_attr( $describedby ) . '"' : '' )
			. ' name="' . esc_attr( $name ) . '" value="' . esc_attr( $args['value'] ?? '1' ) . '"'
			. ( $checked ? ' checked="checked"' : '' ) . ( true === ( $args['disabled'] ?? false ) ? ' disabled="disabled"' : '' )
			. ( '' !== $form_id ? ' form="' . esc_attr( $form_id ) . '"' : '' ) . ( true === ( $args['invalid'] ?? false ) ? ' aria-invalid="true"' : '' ) . $extra_attrs;
		$badge_html  = StatusBadge::for_intent(
			$badge_checked ? __( 'Active', 'ran-booster' ) : __( 'Inactive', 'ran-booster' ),
			$badge_checked ? 'stable' : 'draft',
			array(
				'data-ran-booster-toggle-status' => '',
				'role'                           => 'status',
			)
		);

		return '<label id="' . esc_attr( $label_id ) . '" class="ran-booster-settings__switch-label" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>'
			. '<div class="ran-booster-settings__switch-row"><span data-ran-booster-ui-switch="' . esc_attr( $kind ) . '"><span class="ran-booster-settings__switch" data-ran-booster-ui-switch-fallback><input' . $input_attrs . '><span class="ran-booster-settings__switch-control" aria-hidden="true"></span></span><span data-ran-booster-ui-switch-mount></span></span>'
			. $badge_html . '</div>';
	}

	/**
	 * Echo a switch label and switch + status-pill row.
	 *
	 * @param SwitchRowArgs $args
	 */
	public static function print( string $kind, string $id, string $name, string $label, array $args = array() ): void {
		echo self::markup( $kind, $id, $name, $label, $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup() escapes every owned attribute and text value.
	}
}
