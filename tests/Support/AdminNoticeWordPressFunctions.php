<?php
/**
 * WordPress Core wp_get_admin_notice() and wp_admin_notice() test doubles.
 *
 * Mirrors WordPress 7.0+ WP_HTML_Tag_Processor behavior (preserving "" and "0"
 * attribute values natively and escaping id, type, classes, and attributes).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

if ( ! function_exists( 'wp_get_admin_notice' ) ) {
	/**
	 * WordPress Core wp_get_admin_notice() test double mirroring WP 7.0+ behavior.
	 *
	 * @param array<string, mixed> $args Optional notice arguments.
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_get_admin_notice( string $message, array $args = array() ): string {
		$escape     = static fn ( string $value ): string => function_exists( 'esc_attr' )
			? esc_attr( $value )
			: htmlspecialchars( $value, ENT_QUOTES );
		$id         = '';
		$classes    = 'notice';
		$attributes = '';

		if ( is_string( $args['id'] ?? null ) ) {
			$trimmed_id = trim( $args['id'] );
			if ( '' !== $trimmed_id ) {
				$id = 'id="' . $escape( $trimmed_id ) . '" ';
			}
		}

		if ( is_string( $args['type'] ?? null ) ) {
			$type = trim( $args['type'] );
			if ( '' !== $type ) {
				$classes .= ' notice-' . $escape( $type );
			}
		}

		if ( true === ( $args['dismissible'] ?? false ) ) {
			$classes .= ' is-dismissible';
		}

		if ( is_array( $args['additional_classes'] ?? null ) && array() !== $args['additional_classes'] ) {
			foreach ( $args['additional_classes'] as $class_name ) {
				$token = trim( (string) $class_name );
				if ( '' !== $token ) {
					$classes .= ' ' . $escape( $token );
				}
			}
		}

		if ( is_array( $args['attributes'] ?? null ) && array() !== $args['attributes'] ) {
			foreach ( $args['attributes'] as $attr => $val ) {
				if ( is_int( $attr ) ) {
					$name = (string) preg_replace( '/[^a-zA-Z0-9_:-]/', '', trim( (string) $val ) );
					if ( '' !== $name ) {
						$attributes .= ' ' . $name;
					}
				} elseif ( true === $val ) {
					$name = (string) preg_replace( '/[^a-zA-Z0-9_:-]/', '', trim( $attr ) );
					if ( '' !== $name ) {
						$attributes .= ' ' . $name;
					}
				} elseif ( false !== $val ) {
					$name = (string) preg_replace( '/[^a-zA-Z0-9_:-]/', '', trim( $attr ) );
					if ( '' !== $name ) {
						$attributes .= ' ' . $name . '="' . $escape( trim( (string) $val ) ) . '"';
					}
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
	 * @param array<string, mixed> $args Optional notice arguments.
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress function double must retain the host-owned name.
	function wp_admin_notice( string $message, array $args = array() ): void {
		$markup = wp_get_admin_notice( $message, $args );
		echo function_exists( 'wp_kses_post' ) ? wp_kses_post( $markup ) : $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WordPress Core test double.
	}
}
