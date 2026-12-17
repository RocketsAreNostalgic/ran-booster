<?php

declare(strict_types=1);

// A priority-ordered hook like WordPress's: priorities are re-read between groups, and each group runs from its state when the group starts.

if ( ! class_exists( 'WP_Hook' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- WordPress class identity is required by the host fixture contract.
	final class WP_Hook {

		/** @var array<int, array<string, array<string, mixed>>> */
		public array $callbacks = array();

		public function add_filter( string $hook, callable $callback, int $priority, int $accepted_args ): void {
			unset( $hook );
			$this->callbacks[ $priority ][ self::key( $callback ) ] = array(
				'function'      => $callback,
				'accepted_args' => $accepted_args,
			);
			ksort( $this->callbacks, SORT_NUMERIC );
		}

		public function remove_filter( string $hook, callable $callback, int $priority ): bool {
			unset( $hook );
			$key = self::key( $callback );
			if ( ! isset( $this->callbacks[ $priority ][ $key ] ) ) {
				return false;
			}
			unset( $this->callbacks[ $priority ][ $key ] );
			if ( array() === $this->callbacks[ $priority ] ) {
				unset( $this->callbacks[ $priority ] );
			}

			return true;
		}

		/** @param list<mixed> $args */
		public function do_action( array $args ): void {
			$last = null;
			while ( true ) {
				$pending = array_filter( array_keys( $this->callbacks ), static fn ( int $priority ): bool => null === $last || $priority > $last );
				if ( array() === $pending ) {
					return;
				}
				$last = min( $pending );
				foreach ( $this->callbacks[ $last ] as $entry ) {
					$function = $entry['function'];
					if ( is_callable( $function ) ) {
						call_user_func_array( $function, array_slice( $args, 0, (int) $entry['accepted_args'] ) );
					}
				}
			}
		}

		/** @param list<mixed> $args */
		public function do_all_hook( array $args ): void {
			foreach ( $this->callbacks as $entries ) {
				foreach ( $entries as $entry ) {
					$function = $entry['function'];
					if ( is_callable( $function ) ) {
						call_user_func_array( $function, $args );
					}
				}
			}
		}

		private static function key( callable $callback ): string {
			if ( is_string( $callback ) ) {
				return $callback;
			}
			if ( is_object( $callback ) ) {
				return (string) spl_object_id( $callback );
			}
			$target = is_array( $callback ) ? reset( $callback ) : '';
			$method = is_array( $callback ) ? end( $callback ) : '';

			return ( is_object( $target ) ? (string) spl_object_id( $target ) : (string) $target ) . '::' . ( is_string( $method ) ? $method : '' );
		}
	}
}
