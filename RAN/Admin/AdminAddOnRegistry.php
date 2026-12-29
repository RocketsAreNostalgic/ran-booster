<?php
/**
 * One-request add-on dashboard tab registry and fail-closed registration dispatch.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use LogicException;
use RAN\Extension\ExtensionMetadata;
use RAN\Logging\BoosterLogger;
use Throwable;

/**
 * One-request registry for trusted add-on dashboard tabs.
 */
final class AdminAddOnRegistry {

	public const int API_VERSION = 18;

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

		if ( ! $tab->supports_api_versions( $this->add_on_api_version ) ) {
			$this->log_refusal( 'incompatible_api_version' );
			return false;
		}

		$this->tabs[ $tab->key() ]                 = $tab;
		$this->add_on_slugs[ $tab->add_on_slug() ] = true;

		return true;
	}

	/**
	 * Run the native WordPress tab-registration hook inside a fail-closed boundary and always seal the registry.
	 *
	 * Per-tab validation errors (API version, duplicate key/slug) fail closed in register()
	 * without interrupting sibling add-ons. Uncaught listener Throwables are caught, logged with bounded metadata,
	 * and leave already-registered tabs intact while preserving native WordPress do_action() dispatch semantics.
	 */
	public function dispatch_registration(): void {
		try {
			do_action( 'ran_booster_register_admin_tabs', $this );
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
		} finally {
			$this->seal();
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
	 * Return declared ExtensionMetadata keyed by registered add-on slug.
	 *
	 * @return array<string, ExtensionMetadata>
	 */
	public function extensions(): array {
		$extensions = array();
		foreach ( $this->tabs as $tab ) {
			$extension = $tab->extension();
			if ( null !== $extension ) {
				$extensions[ $tab->add_on_slug() ] = $extension;
			}
		}

		return $extensions;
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
			$this->add_on_api_version,
			$tab->extension()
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
