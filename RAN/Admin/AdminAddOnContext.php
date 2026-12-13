<?php
/**
 * Capability-checked rendering context handed to a registered add-on dashboard tab.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use LogicException;

/**
 * The small, capability-checked context handed to a rendered add-on tab.
 */
final readonly class AdminAddOnContext {

	private function __construct(
		private string $tab_key,
		private string $booster_url,
		private string $scope,
		private int $add_on_api_version
	) {
	}

	/**
	 * Build an administrator-checked rendering context for a registered add-on tab.
	 *
	 * @throws LogicException When capability, canonical URL, scope, or API version invariants fail.
	 */
	public static function for_current_administrator(
		string $tab_key,
		string $booster_url,
		string $scope,
		int $add_on_api_version
	): self {
		if ( ! in_array( $scope, array( 'site', 'network' ), true ) ) {
			throw new LogicException( 'Add-on tabs require a known administration scope.' );
		}

		if ( ! current_user_can( self::required_capability( $scope ) ) ) {
			throw new LogicException( 'Add-on tabs require the Booster administrator capability.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- No WordPress bootstrap is available for this small API value object.
		$url_parts = parse_url( $booster_url );
		if ( ! is_array( $url_parts )
			|| ! isset( $url_parts['scheme'], $url_parts['host'] )
			|| ! in_array( strtolower( $url_parts['scheme'] ), array( 'http', 'https' ), true )
			|| isset( $url_parts['user'], $url_parts['pass'], $url_parts['fragment'] ) ) {
			throw new LogicException( 'Add-on tabs require a canonical Booster URL.' );
		}

		if ( $add_on_api_version < 1 ) {
			throw new LogicException( 'Add-on API version must be a positive integer.' );
		}

		return new self(
			$tab_key,
			$booster_url,
			$scope,
			$add_on_api_version
		);
	}

	public function tab_key(): string {
		return $this->tab_key;
	}

	public function booster_url(): string {
		return $this->booster_url;
	}

	public function scope(): string {
		return $this->scope;
	}

	public function add_on_api_version(): int {
		return $this->add_on_api_version;
	}

	/** Return whether the current user holds Core's required administrator capability for this scope. */
	public function can_manage(): bool {
		return current_user_can( self::required_capability( $this->scope ) );
	}

	/**
	 * Render the canonical managed-repository table.
	 *
	 * @internal Retained for frozen Add-on API 18 binary compatibility.
	 * @param list<array<string, mixed>> $rows Display-safe repository rows.
	 */
	public function render_repository_table( string $labelled_by, array $rows ): void {
		( new Component\RepositoryTableRenderer() )->render( $labelled_by, $rows );
	}

	private static function required_capability( string $scope ): string {
		return 'network' === $scope ? 'manage_network_options' : 'manage_options';
	}
}
