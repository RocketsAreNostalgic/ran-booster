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

/**
 * One-request registry for trusted add-on dashboard tabs.
 */
final class AdminAddOnRegistry {

	public const int API_VERSION = 17;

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
				)
			);
		} finally {
			$this->seal();
		}
	}

	/**
	 * Dispatch a WordPress action hook with per-listener Throwable isolation so one throwing
	 * callback is logged without starving sibling or later-priority listeners.
	 *
	 * Wraps each registered WP_Hook callback around the native do_action() call so priority order,
	 * accepted-argument counts, did_action(), doing_action(), and has_action() semantics stay intact,
	 * then restores the original callbacks afterward.
	 *
	 * @param callable(): void      $dispatch    Invokes native do_action() for $hook_name.
	 * @param array<string, string> $log_context Bounded static log context for listener failures.
	 */
	public static function dispatch_isolated_action(
		string $hook_name,
		callable $dispatch,
		string $log_message,
		array $log_context
	): void {
		global $wp_filter;

		$hook    = is_array( $wp_filter ) ? ( $wp_filter[ $hook_name ] ?? null ) : null;
		$wrapped = array();
		if ( is_object( $hook ) && property_exists( $hook, 'callbacks' ) && is_array( $hook->callbacks ) ) {
			foreach ( $hook->callbacks as $priority => $entries ) {
				if ( ! is_array( $entries ) ) {
					continue;
				}
				foreach ( $entries as $key => $entry ) {
					if ( ! is_array( $entry ) || ! isset( $entry['function'] ) || ! is_callable( $entry['function'] ) ) {
						continue;
					}
					$original = $entry['function'];
					$wrapper  = static function ( mixed ...$args ) use ( $original, $log_message, $log_context ): mixed {
						try {
							return $original( ...$args );
						} catch ( Throwable $failure ) {
							BoosterLogger::log_exception( $log_message, $failure, $log_context );

							return null;
						}
					};

					$wrapped[ $priority ][ $key ]                     = array(
						'original' => $original,
						'wrapper'  => $wrapper,
					);
					$hook->callbacks[ $priority ][ $key ]['function'] = $wrapper;
				}
			}
		}

		try {
			$dispatch();
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception( $log_message, $failure, $log_context );
		} finally {
			if ( is_object( $hook ) && property_exists( $hook, 'callbacks' ) && is_array( $hook->callbacks ) ) {
				foreach ( $wrapped as $priority => $entries ) {
					foreach ( $entries as $key => $pair ) {
						if ( isset( $hook->callbacks[ $priority ][ $key ] )
							&& is_array( $hook->callbacks[ $priority ][ $key ] )
							&& ( $hook->callbacks[ $priority ][ $key ]['function'] ?? null ) === $pair['wrapper'] ) {
							$hook->callbacks[ $priority ][ $key ]['function'] = $pair['original'];
						}
					}
				}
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
