<?php

declare(strict_types=1);

if ( ! class_exists( 'WP_Theme' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Stand-in for WordPress's own WP_Theme class; its name cannot be prefixed.
	final class WP_Theme {

		public function __construct(
			private readonly string $theme_dir,
			string $theme_root = '',
			mixed $_child = null
		) {
			unset( $theme_root, $_child );
		}

		public function get_stylesheet(): string {
			return $this->theme_dir;
		}

		public function get_template(): string {
			$entry = $this->entry();

			return is_string( $entry['template'] ?? null ) ? $entry['template'] : $this->theme_dir;
		}

		/** @return string|false */
		public function get( string $header ): string|false {
			$entry   = $this->entry();
			$headers = is_array( $entry['headers'] ?? null ) ? $entry['headers'] : array();
			if ( array_key_exists( $header, $headers ) ) {
				return is_string( $headers[ $header ] ) ? $headers[ $header ] : false;
			}

			return 'Name' === $header ? $this->theme_dir : '';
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
			$all = $GLOBALS['ran_booster_theme_parity_theme_data'] ?? array();

			return is_array( $all ) && is_array( $all[ $this->theme_dir ] ?? null )
				? $all[ $this->theme_dir ]
				: array();
		}
	}
}
