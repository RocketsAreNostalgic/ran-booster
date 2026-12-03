<?php

declare(strict_types=1);

if ( ! class_exists( 'WP_Hook' ) ) {
	/**
	 * The registered-callback table a view reads from WordPress's global filter registry.
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- WordPress class identity is required by the host fixture contract.
	final class WP_Hook {

		/** @var array<int, array<string, array{function: callable, accepted_args: int}>> */
		public array $callbacks = array();
	}
}
