<?php

declare(strict_types=1);

// A minimal WP_Theme: WordPress keeps the stylesheet spelling it was asked for, even when a case-insensitive filesystem resolved it to another folder.
if ( ! class_exists( 'WP_Theme' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Stand-in for WordPress's own WP_Theme class; its name cannot be prefixed.
	final class WP_Theme {

		public function __construct( private readonly string $stylesheet ) {
		}

		public function get_stylesheet(): string {
			return $this->stylesheet;
		}

		public function get_template(): string {
			$entry = $this->entry();

			return is_string( $entry['template'] ?? null ) ? $entry['template'] : $this->stylesheet;
		}

		/** @return string|false */
		public function get( string $header ): string|false {
			$entry   = $this->entry();
			$headers = is_array( $entry['headers'] ?? null ) ? $entry['headers'] : array();
			if ( array_key_exists( $header, $headers ) ) {
				return is_string( $headers[ $header ] ) ? $headers[ $header ] : false;
			}

			return 'Name' === $header ? 'Example theme' : '';
		}

		public function exists(): bool {
			$entry = $this->entry();

			return ! array_key_exists( 'exists', $entry ) || true === $entry['exists'];
		}

		/** @return \WP_Error|false */
		public function errors(): \WP_Error|false {
			$entry = $this->entry();

			return $entry['errors'] ?? false;
		}

		/** @return array<string, mixed> */
		private function entry(): array {
			$all = $GLOBALS['ran_booster_wp_theme_stub_data'] ?? array();

			return is_array( $all ) && is_array( $all[ $this->stylesheet ] ?? null )
				? $all[ $this->stylesheet ]
				: array();
		}
	}
}
