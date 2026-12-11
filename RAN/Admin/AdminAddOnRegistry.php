<?php

declare(strict_types=1);

namespace RAN\Admin;

use LogicException;
use RAN\Logging\BoosterLogger;
use Throwable;

/**
 * One-request registry for trusted add-on dashboard tabs.
 */
final class AdminAddOnRegistry {

	private const REGISTRATION_HOOK = 'ran_booster_register_admin_tabs';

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
	 * Dispatch the WordPress tab-registration hook with per-listener isolation and rollback on failure.
	 *
	 * Preserves original WP_Hook callbacks so has_action() and remove_action() work natively during dispatch,
	 * catches autoloader, non-callable, and listener Throwables per callback, and rolls back any tabs
	 * registered by a listener that subsequently throws.
	 */
	public function dispatch_registration_hook(): void {
		$hook        = self::REGISTRATION_HOOK;
		$hook_object = $GLOBALS['wp_filter'][ $hook ] ?? null;
		if ( ! $hook_object instanceof \WP_Hook ) {
			if ( function_exists( 'do_action' ) ) {
				$saved_tabs  = $this->tabs;
				$saved_slugs = $this->add_on_slugs;
				try {
					do_action( 'ran_booster_register_admin_tabs', $this );
				} catch ( Throwable $failure ) {
					$this->tabs         = $saved_tabs;
					$this->add_on_slugs = $saved_slugs;
					$this->log_listener_failure( $failure );
				}
			}
			return;
		}

		$previous_count = is_int( $GLOBALS['wp_actions'][ $hook ] ?? null ) ? $GLOBALS['wp_actions'][ $hook ] : 0;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Mirror WordPress do_action() invocation accounting while isolating individual listeners without rewriting WP_Hook callbacks.
		$GLOBALS['wp_actions'][ $hook ] = $previous_count + 1;

		$all_hook = $GLOBALS['wp_filter']['all'] ?? null;
		if ( $all_hook instanceof \WP_Hook ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Mirror WordPress do_action() current-filter stack for 'all' hook observers.
			$GLOBALS['wp_current_filter'][] = $hook;
			try {
				$all_args = array( $hook, $this );
				$all_hook->do_all_hook( $all_args );
			} catch ( Throwable $failure ) {
				$this->log_listener_failure( $failure );
			} finally {
				if ( is_array( $GLOBALS['wp_current_filter'] ?? null ) ) {
					array_pop( $GLOBALS['wp_current_filter'] );
				}
			}
		}

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Mirror WordPress do_action() current-filter stack during per-listener isolated dispatch.
		$GLOBALS['wp_current_filter'][] = $hook;
		try {
			$last_priority = null;
			while ( true ) {
				$pending = array();
				foreach ( array_keys( $hook_object->callbacks ) as $priority ) {
					if ( is_int( $priority ) && ( null === $last_priority || $priority > $last_priority ) ) {
						$pending[] = $priority;
					}
				}
				if ( array() === $pending ) {
					break;
				}
				$last_priority = min( $pending );
				$executed_ids  = array();
				while ( true ) {
					$bucket = $hook_object->callbacks[ $last_priority ] ?? null;
					if ( ! is_array( $bucket ) ) {
						break;
					}
					$next_id = null;
					foreach ( array_keys( $bucket ) as $callback_id ) {
						if ( ! isset( $executed_ids[ $callback_id ] ) ) {
							$next_id = $callback_id;
							break;
						}
					}
					if ( null === $next_id ) {
						break;
					}
					$executed_ids[ $next_id ] = true;
					$entry                    = $bucket[ $next_id ];
					if ( is_array( $entry ) ) {
						$this->invoke_isolated_entry( $entry );
					}
				}
			}
		} finally {
			if ( is_array( $GLOBALS['wp_current_filter'] ?? null ) ) {
				array_pop( $GLOBALS['wp_current_filter'] );
			}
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

	/** @param array<string, mixed> $entry */
	private function invoke_isolated_entry( array $entry ): void {
		$saved_tabs  = $this->tabs;
		$saved_slugs = $this->add_on_slugs;
		try {
			$callback = $entry['function'] ?? null;
			if ( ! is_callable( $callback ) ) {
				throw new LogicException( 'Add-on tab registration callback is not callable.' );
			}
			$accepted_args = is_int( $entry['accepted_args'] ?? null ) ? max( 0, $entry['accepted_args'] ) : 1;
			call_user_func_array( $callback, array_slice( array( $this ), 0, $accepted_args ) );
		} catch ( Throwable $failure ) {
			$this->tabs         = $saved_tabs;
			$this->add_on_slugs = $saved_slugs;
			$this->log_listener_failure( $failure );
		}
	}

	private function log_listener_failure( Throwable $failure ): void {
		BoosterLogger::log_exception(
			'add-on tab registration listener failed',
			$failure,
			array(
				'source' => 'admin',
				'step'   => 'add_on_tab_registration',
				'event'  => 'ran_booster_register_admin_tabs',
			)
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
