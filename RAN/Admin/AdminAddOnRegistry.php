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
	 * Wrap registered WordPress callbacks on the tab-registration hook so a throwing listener cannot abort sibling add-ons.
	 */
	public function isolate_hook( string $hook = 'ran_booster_register_admin_tabs' ): void {
		$hook_object = $GLOBALS['wp_filter'][ $hook ] ?? null;
		if ( ! $hook_object instanceof \WP_Hook
			|| ! function_exists( 'remove_action' )
			|| ! function_exists( 'add_action' ) ) {
			return;
		}

		$snapshot = $hook_object->callbacks;
		foreach ( $snapshot as $priority => $entries ) {
			if ( ! is_int( $priority ) || ! is_array( $entries ) ) {
				continue;
			}
			foreach ( $entries as $entry ) {
				if ( ! is_array( $entry ) || ! is_callable( $entry['function'] ?? null ) ) {
					continue;
				}
				$callback      = $entry['function'];
				$accepted_args = is_int( $entry['accepted_args'] ?? null ) ? max( 0, $entry['accepted_args'] ) : 1;
				remove_action( $hook, $callback, $priority );
				add_action(
					$hook,
					static function ( mixed ...$args ) use ( $callback, $accepted_args ): void {
						try {
							$callback( ...array_slice( $args, 0, $accepted_args ) );
						} catch ( Throwable $failure ) {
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
					},
					$priority,
					$accepted_args
				);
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
