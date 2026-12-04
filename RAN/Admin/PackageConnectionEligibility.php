<?php

declare(strict_types=1);

namespace RAN\Admin;

use RAN\RepositoryProvider\ProviderMetadata;

/**
 * Decides whether an installed, unmanaged package may offer "Connect to Booster" (#959).
 *
 * The caller has already excluded managed packages, Booster itself and packages
 * outside their own folder. This applies the agreed update-ownership rule from
 * the package's `Update URI` header and WordPress's update record, with no
 * domain list: only active providers' own repository URL bases are recognised.
 * Themes reuse it with `update_themes` and the theme header (#892).
 */
final class PackageConnectionEligibility {

	/** A plugin in its own folder, as the row link and the install form's preselection accept it. */
	public const PLUGIN_FILE = '#\A[A-Za-z0-9][A-Za-z0-9._-]{0,99}/[A-Za-z0-9][A-Za-z0-9._-]{0,99}\.php\z#D';

	/** An `owner/repository` locator the install form may prefill; submit validation still decides. */
	public const REPOSITORY = '#\A[A-Za-z0-9][A-Za-z0-9._-]{0,99}/[A-Za-z0-9][A-Za-z0-9._-]{0,99}\z#D';

	/**
	 * @param list<ProviderMetadata> $providers     Active Git providers.
	 * @param mixed                  $update_record WordPress's `update_plugins` or `update_themes` site transient.
	 */
	public function __construct(
		private array $providers,
		private mixed $update_record
	) {
	}

	/**
	 * @return array{provider: string, repository: string}|null Null when no link is offered;
	 *         a provider and repository only when the `Update URI` names one.
	 */
	public function connection( string $identifier, string $update_uri ): ?array {
		$update_uri = trim( $update_uri );
		if ( '' === $update_uri ) {
			return $this->unlisted( $identifier )
				? array(
					'provider'   => '',
					'repository' => '',
				)
				: null;
		}
		if ( 'false' === strtolower( $update_uri ) ) {
			return array(
				'provider'   => '',
				'repository' => '',
			);
		}

		return $this->provider_repository( $update_uri );
	}

	/** Until WordPress has run an update check there is no record, so nothing counts as unlisted. */
	private function unlisted( string $identifier ): bool {
		if ( ! is_object( $this->update_record ) ) {
			return false;
		}
		$has_lists = false;
		foreach ( array( 'response', 'no_update' ) as $list ) {
			$entries = $this->update_record->{$list} ?? null;
			if ( is_array( $entries ) ) {
				$has_lists = true;
				if ( array_key_exists( $identifier, $entries ) ) {
					return false;
				}
			}
		}

		return $has_lists && ( isset( $this->update_record->last_checked ) || isset( $this->update_record->checked ) );
	}

	/** @return array{provider: string, repository: string}|null */
	private function provider_repository( string $update_uri ): ?array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Matches ProviderMetadata's own normalisation, outside WordPress's URL wrappers.
		$uri = parse_url( $update_uri );
		if ( ! is_array( $uri ) || ! in_array( strtolower( $uri['scheme'] ?? '' ), array( 'https', 'http' ), true )
			|| array_intersect_key( $uri, array_flip( array( 'user', 'pass', 'query', 'fragment' ) ) ) ) {
			return null;
		}
		$host = strtolower( $uri['host'] ?? '' ) . ( isset( $uri['port'] ) ? ':' . $uri['port'] : '' );
		$path = '/' . ltrim( $uri['path'] ?? '', '/' );
		foreach ( $this->providers as $provider ) {
			$base = substr( $provider->repository_url_base, strlen( 'https://' ) );
			$root = strstr( $base, '/' );
			if ( false === $root || substr( $base, 0, - strlen( $root ) ) !== $host || ! str_starts_with( $path, $root ) ) {
				continue;
			}
			$locator = preg_replace( '#(?:\.git)?/?\z#D', '', substr( $path, strlen( $root ) ) );
			if ( is_string( $locator ) && 1 === preg_match( self::REPOSITORY, $locator ) ) {
				return array(
					'provider'   => $provider->code->value,
					'repository' => $locator,
				);
			}
		}

		return null;
	}
}
