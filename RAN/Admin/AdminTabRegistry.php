<?php
/**
 * Allowlist registry of provider and fixed Booster administration tabs.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use InvalidArgumentException;
use RAN\RepositoryProvider\ProviderRegistry;

/**
 * Builds the complete allowlist of provider and fixed Booster admin tabs.
 */
final class AdminTabRegistry {

	/** @var array<string, AdminTab> */
	private array $tabs = array();

	private string $default_key;

	public function __construct( ProviderRegistry $providers ) {
		$this->add( AdminTab::page( 'overview', __( 'Overview', 'ran-booster' ), 'onboarding.php' ) );

		$metadata_rows = $providers->administration_metadata();
		// The GitHub page stays reachable while GitHub is unavailable, so it can say why.
		if ( ( null !== $providers->github_supplier() || $providers->bundled_github_failed() ) && ! in_array( 'gh', array_map( static fn ( \RAN\RepositoryProvider\ProviderMetadata $metadata ): string => $metadata->code->value, $metadata_rows ), true ) ) {
			$this->add( AdminTab::provider( new \RAN\RepositoryProvider\ProviderMetadata( \RAN\RepositoryProvider\ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', __( 'Owner', 'ran-booster' ) ) ) );
		}

		foreach ( $metadata_rows as $metadata ) {
			$this->add( AdminTab::provider( $metadata ) );
		}

		$this->add( AdminTab::page( 'portability', __( 'Transporter', 'ran-booster' ), 'portability.php' ) );
		$this->add( AdminTab::page( 'documentation', __( 'Documentation', 'ran-booster' ), 'documentation.php' ) );
		$this->add( AdminTab::page( 'troubleshooting', __( 'Troubleshooting', 'ran-booster' ), 'troubleshooting.php' ) );

		$this->default_key = 'overview';
	}

	/** @return list<AdminTab> */
	public function all(): array {
		return array_values( $this->tabs );
	}

	/** The registered tab for an exact (case- and space-insensitive) key, or null. */
	public function find( string $requested_key ): ?AdminTab {
		return $this->tabs[ strtolower( trim( $requested_key ) ) ] ?? null;
	}

	/** The default tab for a request that names none; an unknown key never maps to it. */
	public function resolve( mixed $requested_key ): AdminTab {
		return ( is_string( $requested_key ) ? $this->find( $requested_key ) : null ) ?? $this->tabs[ $this->default_key ];
	}

	private function add( AdminTab $tab ): void {
		if ( isset( $this->tabs[ $tab->get_key() ] ) ) {
			throw new InvalidArgumentException( 'Admin tab keys must be unique.' );
		}

		$this->tabs[ $tab->get_key() ] = $tab;
	}
}
