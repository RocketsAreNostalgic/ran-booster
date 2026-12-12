<?php
/**
 * One-request add-on dashboard tab registry and per-listener WordPress hook isolation.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use LogicException;
use RAN\Logging\BoosterLogger;
use Throwable;
use TypeError;

/**
 * One-request registry for trusted add-on dashboard tabs.
 */
final class AdminAddOnRegistry {

	public const int API_VERSION = 17;

	private const int MAX_LISTENER_INVOCATIONS = 1024;

	/** @var array<string, AdminAddOnTab> */
	private array $tabs = array();

	/** @var array<string, true> */
	private array $add_on_slugs = array();

	private bool $sealed = false;

	/**
	 * Initialise an unsealed add-on tab registry bound to the published Add-on API version.
	 *
	 * @throws LogicException When the Add-on API version is not a positive integer.
	 */
	public function __construct(
		private int $add_on_api_version = 1
	) {
		if ( $this->add_on_api_version < 1 ) {
			throw new LogicException( 'Add-on API version must be a positive integer.' );
		}
	}

	/**
	 * Admit one compatible add-on tab, failing closed with a bounded diagnostic on collisions or mismatches.
	 *
	 * @throws LogicException When called after the registry has been sealed.
	 */
	public function register( AdminAddOnTab $tab ): bool {
		if ( $this->sealed ) {
			throw new LogicException( 'Add-on tab registration is closed.' );
		}

		if ( isset( $this->tabs[ $tab->key() ] ) ) {
			$this->log_refusal( 'duplicate_tab_key' );
			return false;
		}

		if ( isset( $this->add_on_slugs[ $tab->add_on_slug() ] ) ) {
			$this->log_refusal( 'duplicate_add_on_slug' );
			return false;
		}

		if ( null !== $tab->facade_name() ) {
			$this->log_refusal( 'unapproved_facade' );
			return false;
		}

		if ( ! $tab->supports_api_versions( $this->add_on_api_version, $this->add_on_api_version ) ) {
			$this->log_refusal( 'incompatible_api_version' );
			return false;
		}

		$this->tabs[ $tab->key() ]                 = $tab;
		$this->add_on_slugs[ $tab->add_on_slug() ] = true;

		return true;
	}

	/**
	 * Run the native WordPress tab-registration hook with per-listener isolation and always seal the registry.
	 *
	 * Per-tab validation errors (API version, duplicate key/slug, unapproved facade) fail closed in register()
	 * without interrupting sibling add-ons. Uncaught listener Throwables are caught per callback, logged with
	 * bounded metadata, and allow subsequent healthy listeners to run while preserving native WordPress
	 * do_action() dispatch semantics.
	 */
	public function dispatch_registration(): void {
		try {
			self::dispatch_isolated_action(
				'ran_booster_register_admin_tabs',
				function (): void {
					do_action( 'ran_booster_register_admin_tabs', $this );
				},
				'add-on tab registration listener failed',
				array(
					'source' => 'admin',
					'step'   => 'add_on_tab_registration',
					'event'  => 'ran_booster_register_admin_tabs',
				),
				array( $this )
			);
		} finally {
			$this->seal();
		}
	}

	/**
	 * Dispatch a WordPress action hook with per-listener Throwable isolation so one throwing
	 * callback is logged without starving sibling or later-priority listeners.
	 *
	 * Iterates the live `$wp_filter[ $hook_name ]` callback table in ascending priority order,
	 * deferring callable resolution inside each listener's protected boundary, honoring live
	 * `add_action()` / `remove_action()` mutations, restoring `$wp_current_filter` after nested
	 * failures, and swallowing logger errors best-effort. Falls back to `$dispatch()` when no
	 * `$wp_filter` entry is registered so non-WP_Hook test doubles and empty-hook native
	 * `did_action()` / `'all'` hook semantics stay intact.
	 *
	 * @internal
	 *
	 * @param callable(): void      $dispatch    Invokes native do_action() for $hook_name when no `$wp_filter` entry exists.
	 * @param array<string, string> $log_context Bounded static log context for listener failures.
	 * @param list<mixed>           $args        Positional action arguments forwarded to each listener.
	 */
	public static function dispatch_isolated_action(
		string $hook_name,
		callable $dispatch,
		string $log_message,
		array $log_context,
		array $args = array()
	): void {
		global $wp_actions, $wp_current_filter, $wp_filter;

		if ( null === self::read_hook_callbacks( $hook_name ) ) {
			$fallback_depth = is_array( $wp_current_filter ) ? count( $wp_current_filter ) : null;
			try {
				$dispatch();
			} catch ( Throwable $failure ) {
				self::log_listener_exception( $log_message, $failure, $log_context );
			} finally {
				if ( null !== $fallback_depth ) {
					self::truncate_current_filter( $fallback_depth );
				}
			}

			return;
		}

		if ( ! is_array( $wp_actions ) ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Preserve WordPress's did_action() counter semantics during isolated hook dispatch.
			$wp_actions = array();
		}
		$current_count = $wp_actions[ $hook_name ] ?? 0;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Preserve WordPress's did_action() counter semantics during isolated hook dispatch.
		$wp_actions[ $hook_name ] = ( is_int( $current_count ) ? $current_count : 0 ) + 1;

		if ( ! is_array( $wp_current_filter ) ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Preserve WordPress's current_action() / doing_action() stack semantics during isolated hook dispatch.
			$wp_current_filter = array();
		}

		$outer_depth = count( $wp_current_filter );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Preserve WordPress's current_action() / doing_action() stack semantics during isolated hook dispatch.
		$wp_current_filter[] = $hook_name;
		$filter_depth        = count( $wp_current_filter );
		$dispatch_args       = array() === $args ? array( '' ) : array_values( $args );

		try {
			if ( is_array( $wp_filter ) && isset( $wp_filter['all'] ) ) {
				$all_hook = $wp_filter['all'];
				if ( is_object( $all_hook ) && method_exists( $all_hook, 'do_all_hook' ) ) {
					try {
						$all_hook->do_all_hook( array_merge( array( $hook_name ), $args ) );
					} catch ( Throwable $failure ) {
						self::log_listener_exception( $log_message, $failure, $log_context );
					} finally {
						self::truncate_current_filter( $filter_depth );
					}
				}
			}

			$current_priority = null;
			$executed         = array();
			$invocations      = 0;

			while ( $invocations < self::MAX_LISTENER_INVOCATIONS ) {
				$callbacks = self::read_hook_callbacks( $hook_name );
				if ( null === $callbacks || array() === $callbacks ) {
					break;
				}

				$priorities = array_values( array_filter( array_keys( $callbacks ), 'is_int' ) );
				sort( $priorities, SORT_NUMERIC );

				$next_priority = null;
				$next_id       = null;

				foreach ( $priorities as $priority ) {
					if ( null !== $current_priority && $priority < $current_priority ) {
						continue;
					}
					if ( ! is_array( $callbacks[ $priority ] ) ) {
						continue;
					}
					foreach ( array_keys( $callbacks[ $priority ] ) as $id ) {
						if ( isset( $executed[ $priority ][ $id ] ) ) {
							continue;
						}
						$next_priority = $priority;
						$next_id       = $id;
						break 2;
					}
				}

				if ( null === $next_priority || null === $next_id ) {
					break;
				}

				$current_priority                       = $next_priority;
				$executed[ $next_priority ][ $next_id ] = true;
				++$invocations;

				if ( ! isset( $callbacks[ $next_priority ][ $next_id ] ) ) {
					continue;
				}

				self::invoke_isolated_callback(
					$callbacks[ $next_priority ][ $next_id ],
					$dispatch_args,
					$filter_depth,
					$log_message,
					$log_context
				);
			}
		} finally {
			self::truncate_current_filter( $outer_depth );
		}
	}

	/**
	 * Read the live priority-indexed callback table for a hook from `$wp_filter`, or null when absent.
	 *
	 * @return array<int|string, mixed>|null
	 */
	private static function read_hook_callbacks( string $hook_name ): ?array {
		global $wp_filter;

		if ( ! is_array( $wp_filter ) || ! isset( $wp_filter[ $hook_name ] ) ) {
			return null;
		}

		$hook = $wp_filter[ $hook_name ];
		if ( is_object( $hook ) && property_exists( $hook, 'callbacks' ) && is_array( $hook->callbacks ) ) {
			return $hook->callbacks;
		}

		return is_array( $hook ) ? $hook : null;
	}

	/**
	 * Invoke one hook callback inside a protected boundary and restore nested `$wp_current_filter` state.
	 *
	 * @param list<mixed>           $dispatch_args Normalized positional arguments for the hook.
	 * @param int                   $filter_depth  Expected `$wp_current_filter` length for the active outer hook.
	 * @param array<string, string> $log_context   Bounded static log context for listener failures.
	 */
	private static function invoke_isolated_callback(
		mixed $entry,
		array $dispatch_args,
		int $filter_depth,
		string $log_message,
		array $log_context
	): void {
		try {
			$callback = is_array( $entry ) ? ( $entry['function'] ?? null ) : null;
			if ( ! is_callable( $callback ) ) {
				throw new TypeError( 'Action listener callback is not callable.' );
			}

			$accepted_args = isset( $entry['accepted_args'] ) && is_numeric( $entry['accepted_args'] )
				? (int) $entry['accepted_args']
				: 1;

			if ( $accepted_args <= 0 ) {
				call_user_func( $callback );
			} else {
				call_user_func_array( $callback, array_slice( $dispatch_args, 0, $accepted_args ) );
			}
		} catch ( Throwable $failure ) {
			self::log_listener_exception( $log_message, $failure, $log_context );
		} finally {
			self::truncate_current_filter( $filter_depth );
		}
	}

	private static function truncate_current_filter( int $depth ): void {
		global $wp_current_filter;

		if ( is_array( $wp_current_filter ) && count( $wp_current_filter ) > $depth ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore WordPress's active filter stack after hook dispatch or nested failure.
			array_splice( $wp_current_filter, $depth );
		}
	}

	/**
	 * Best-effort exception reporting so a failing logger dependency never aborts hook dispatch.
	 *
	 * @param array<string, string> $log_context Bounded static log context for listener failures.
	 */
	private static function log_listener_exception(
		string $log_message,
		Throwable $failure,
		array $log_context
	): void {
		try {
			BoosterLogger::log_exception( $log_message, $failure, $log_context );
		} catch ( Throwable ) {
			return;
		}
	}

	public function seal(): void {
		$this->sealed = true;
	}

	/** @return list<AdminAddOnTab> */
	public function all(): array {
		return array_values( $this->tabs );
	}

	public function get( string $key ): ?AdminAddOnTab {
		return $this->tabs[ $key ] ?? null;
	}

	/**
	 * Build an administrator-checked context for a tab admitted to this registry.
	 *
	 * @throws LogicException When the tab is not registered on this registry.
	 */
	public function context_for(
		AdminAddOnTab $tab,
		string $booster_url,
		string $scope
	): AdminAddOnContext {
		if ( ( $this->tabs[ $tab->key() ] ?? null ) !== $tab ) {
			throw new LogicException( 'Add-on context requires a registered tab.' );
		}

		return AdminAddOnContext::for_current_administrator(
			$tab->key(),
			$booster_url,
			$scope,
			$this->add_on_api_version
		);
	}

	private function log_refusal( string $outcome_code ): void {
		BoosterLogger::log(
			'add-on tab registration refused',
			array(
				'source'       => 'admin',
				'step'         => 'add_on_tab_registration',
				'event'        => 'ran_booster_register_admin_tabs',
				'outcome_code' => $outcome_code,
			)
		);
	}
}
