<?php
/**
 * WordPress Core wp_get_admin_notice() and wp_admin_notice() test doubles.
 *
 * Mirrors WordPress 6.4+ behavior (including `elseif ( $val )` falsy handling)
 * so unit tests exercise the exact runtime boundary of AdminNotice.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

if ( ! function_exists( 'wp_get_admin_notice' ) ) {
	/**
	 * WordPress Core wp_get_admin_notice() test double mirroring WP 6.4+ behavior.
	 *
	 * @param string               $message Notice message or markup.
	 * @param array<string, mixed> $args    Optional notice arguments.
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_get_admin_notice( string $message, array $args = array() ): string {
		$id         = '';
		$classes    = 'notice';
		$attributes = '';

		if ( is_string( $args['id'] ?? null ) ) {
			$trimmed_id = trim( $args['id'] );
			if ( '' !== $trimmed_id ) {
				$id = 'id="' . $trimmed_id . '" ';
			}
		}

		if ( is_string( $args['type'] ?? null ) ) {
			$type = trim( $args['type'] );
			if ( '' !== $type ) {
				$classes .= ' notice-' . $type;
			}
		}

		if ( true === ( $args['dismissible'] ?? false ) ) {
			$classes .= ' is-dismissible';
		}

		if ( is_array( $args['additional_classes'] ?? null ) && array() !== $args['additional_classes'] ) {
			$classes .= ' ' . implode( ' ', array_map( 'strval', $args['additional_classes'] ) );
		}

		if ( is_array( $args['attributes'] ?? null ) && array() !== $args['attributes'] ) {
			$escape = static fn ( string $value ): string => function_exists( 'esc_attr' )
				? esc_attr( $value )
				: htmlspecialchars( $value, ENT_QUOTES );
			foreach ( $args['attributes'] as $attr => $val ) {
				if ( is_bool( $val ) ) {
					$attributes .= $val ? ' ' . $attr : '';
				} elseif ( is_int( $attr ) ) {
					$attributes .= ' ' . $escape( trim( (string) $val ) );
				} elseif ( $val ) {
					$attributes .= ' ' . $attr . '="' . $escape( trim( (string) $val ) ) . '"';
				}
			}
		}

		if ( false !== ( $args['paragraph_wrap'] ?? true ) ) {
			$message = '<p>' . $message . '</p>';
		}

		return sprintf( '<div %1$sclass="%2$s"%3$s>%4$s</div>', $id, $classes, $attributes, $message );
	}
}

if ( ! function_exists( 'wp_admin_notice' ) ) {
	/**
	 * WordPress Core wp_admin_notice() test double.
	 *
	 * @param string               $message Notice message or markup.
	 * @param array<string, mixed> $args    Optional notice arguments.
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_admin_notice( string $message, array $args = array() ): void {
		echo wp_get_admin_notice( $message, $args ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress Core test double.
	}
}
