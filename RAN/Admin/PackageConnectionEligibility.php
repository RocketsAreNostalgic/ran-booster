<?php

declare(strict_types=1);

namespace RAN\Admin;

use InvalidArgumentException;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\RepositoryLocator;
use RAN\UpdaterSupport\V1\PackageDirectory;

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

	/** Maximum stored plugin identifier length, matching PackageModel and PackageOperation. */
	private const MAX_PLUGIN_FILE_BYTES = 255;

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
	 * Whether a plugin basename lives in its own supported folder, aligned with
	 * PackageDirectory::is_valid_name() and PackageModel's identifier bounds.
	 */
	public static function is_supported_plugin_file( string $plugin_file ): bool {
		if ( '' === $plugin_file || strlen( $plugin_file ) > self::MAX_PLUGIN_FILE_BYTES ) {
			return false;
		}
		$parts = explode( '/', $plugin_file );
		if ( 2 !== count( $parts ) ) {
			return false;
		}
		[$folder, $file] = $parts;

		return PackageDirectory::is_valid_name( $folder )
			&& 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]*\.php\z/D', $file );
	}

	/**
	 * Whether a repository string is a safe two-segment `owner/repository` locator
	 * within RepositoryLocator's bounds; submit validation still decides.
	 */
	public static function is_supported_repository( string $repository ): bool {
		try {
			RepositoryLocator::require_valid( $repository );
		} catch ( InvalidArgumentException ) {
			return false;
		}
		$parts = explode( '/', $repository );
		if ( 2 !== count( $parts ) ) {
			return false;
		}
		foreach ( $parts as $segment ) {
			if ( 1 !== preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/D', $segment ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @return array{provider: string, repository: string}|null Null when no link is offered;
	 *         a provider and repository only when the `Update URI` names one.
	 */
	public function connection( string $identifier, string $update_uri ): ?array {
		if ( $this->listed( $identifier ) ) {
			return null;
		}
		$update_uri = trim( $update_uri );
		if ( '' === $update_uri ) {
			return $this->has_complete_update_record()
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

	/** Any plugin listed in WordPress's update record (response or no_update) never gets Connect. */
	private function listed( string $identifier ): bool {
		if ( ! is_object( $this->update_record ) ) {
			return false;
		}
		foreach ( array( 'response', 'no_update' ) as $list ) {
			$entries = $this->update_record->{$list} ?? null;
			if ( is_array( $entries ) && array_key_exists( $identifier, $entries ) ) {
				return true;
			}
		}

		return false;
	}

	/** Until WordPress has completed an update check with both lists populated, nothing counts as unlisted. */
	private function has_complete_update_record(): bool {
		if ( ! is_object( $this->update_record ) ) {
			return false;
		}
		$last_checked = $this->update_record->last_checked ?? null;
		$response     = $this->update_record->response ?? null;
		$no_update    = $this->update_record->no_update ?? null;

		return is_int( $last_checked )
			&& $last_checked > 0
			&& is_array( $response )
			&& is_array( $no_update );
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
			if ( is_string( $locator ) && self::is_supported_repository( $locator ) ) {
				return array(
					'provider'   => $provider->code->value,
					'repository' => $locator,
				);
			}
		}

		return null;
	}
}
