<?php
/**
 * Eligibility and identifier validation for "Connect to Booster" targets.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Core owns the established three-character RAN namespace; WPCS requires four characters.

use InvalidArgumentException;
use RAN\Deployment\PackageMutationGuard;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\RepositoryLocator;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\UpdaterSupport\V1\PluginFileIdentifier;
use RAN\UpdaterSupport\V1\TargetWorkingCopy;

/**
 * Decides whether an installed, unmanaged package may connect to Booster (#959, #2331).
 *
 * The caller has already excluded managed packages, Booster itself and packages
 * outside their own folder. Strict `connection()` applies the update-ownership rule
 * for Releases and native Plugins/Themes row links, recognising only active providers'
 * own repository URL bases. Branch-only `branch_connection()`, `branch_ineligible_reason()`,
 * and `is_wordpress_org_listed()` additionally admit positively verified WordPress.org
 * packages (empty `Update URI`) when branch sources are allowed. Themes reuse it with
 * `update_themes` and the theme header (#892).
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
	 * PackageDirectory::is_valid_name(), PluginFileIdentifier::is_valid(),
	 * PackageModel's bounds, and WordPress plugin discovery.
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
			&& PluginFileIdentifier::is_valid( $plugin_file )
			&& str_ends_with( $file, '.php' );
	}

	/**
	 * Whether a theme stylesheet lives in its own supported folder, aligned with
	 * PackageDirectory::is_valid_name() and PackageModel's bounds.
	 */
	public static function is_supported_theme_stylesheet( string $stylesheet ): bool {
		return PackageDirectory::is_valid_name( $stylesheet );
	}

	/** Whether an installed plugin basename or theme stylesheet is supported for connection prefill. */
	public static function is_supported_identifier( string $type, string $identifier ): bool {
		return 'theme' === $type
			? self::is_supported_theme_stylesheet( $identifier )
			: ( 'plugin' === $type && self::is_supported_plugin_file( $identifier ) );
	}

	/**
	 * Installed headers Connect needs, or null when the package is missing, Booster itself, or
	 * outside its own folder.
	 *
	 * @return array{update_uri: string, version: ?string, working_copy: bool}|null
	 */
	public static function connect_facts( string $type, string $identifier, bool $fresh = false ): ?array {
		if ( ! self::is_supported_identifier( $type, $identifier ) ) {
			return null;
		}
		if ( 'plugin' === $type ) {
			if ( PackageMutationGuard::is_booster_folder( 'plugin', PackageDirectory::installed_slug( 'plugin', $identifier ) ) || ! defined( 'WP_PLUGIN_DIR' ) ) {
				return null;
			}
			if ( ! function_exists( 'get_plugins' ) && ! function_exists( __NAMESPACE__ . '\\get_plugins' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
				include_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			if ( $fresh && function_exists( 'wp_clean_plugins_cache' ) ) {
				wp_clean_plugins_cache( false );
			}
			$headers = get_plugins()[ $identifier ] ?? null;
			if ( ! is_array( $headers ) ) {
				return null;
			}

			return array(
				'update_uri'   => is_string( $headers['UpdateURI'] ?? null ) ? $headers['UpdateURI'] : '',
				'version'      => is_string( $headers['Version'] ?? null ) ? $headers['Version'] : null,
				'working_copy' => TargetWorkingCopy::is_working_copy( rtrim( WP_PLUGIN_DIR, '/\\' ) . '/' . PackageDirectory::installed_slug( 'plugin', $identifier ) ),
			);
		}
		if ( $fresh && function_exists( 'wp_clean_themes_cache' ) ) {
			wp_clean_themes_cache( false );
		}
		$theme = wp_get_theme( $identifier );
		if ( ! $theme->exists() || false !== $theme->errors() ) {
			return null;
		}
		$update_uri = $theme->get( 'UpdateURI' );
		$version    = $theme->get( 'Version' );

		return array(
			'update_uri'   => is_string( $update_uri ) ? $update_uri : '',
			'version'      => is_string( $version ) ? $version : null,
			'working_copy' => TargetWorkingCopy::is_working_copy( rtrim( (string) get_theme_root( $identifier ), '/\\' ) . '/' . $identifier ),
		);
	}

	/**
	 * Whether a repository string is a safe multi-segment locator (`owner/repo` or `group/team/repo`)
	 * within RepositoryLocator's bounds; submit validation still decides.
	 */
	public static function is_supported_repository( string $repository ): bool {
		try {
			RepositoryLocator::require_valid( $repository );
		} catch ( InvalidArgumentException ) {
			return false;
		}
		if ( trim( $repository ) !== $repository ) {
			return false;
		}
		$parts = explode( '/', $repository );
		if ( count( $parts ) < 2 ) {
			return false;
		}
		foreach ( $parts as $segment ) {
			if ( '' === $segment
				|| '.' === $segment
				|| '..' === $segment
				|| 1 !== preg_match( '/\A[A-Za-z0-9._-]+\z/D', $segment )
			) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param string      $identifier        Installed package identifier (plugin basename or theme stylesheet).
	 * @param string      $update_uri        Installed package `Update URI` header.
	 * @param string|null $installed_version Installed package `Version` header string (may be empty if header omitted), or null when unavailable.
	 * @return array{provider: string, repository: string}|null Null when no link is offered;
	 *         a provider and repository only when the `Update URI` names one.
	 */
	public function connection( string $identifier, string $update_uri, ?string $installed_version = null ): ?array {
		if ( $this->listed( $identifier ) ) {
			return null;
		}
		$update_uri = trim( $update_uri );
		if ( '' === $update_uri ) {
			return $this->has_checked_package( $identifier, $installed_version )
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

	/**
	 * Branch-only Connect eligibility (#2331). Keeps connection() strict for Releases and
	 * Plugins/Themes row links while admitting WordPress.org packages on Branch when allowed.
	 *
	 * @param string      $identifier             Installed package identifier (plugin basename or theme stylesheet).
	 * @param string      $update_uri             Installed package `Update URI` header.
	 * @param string|null $installed_version      Installed package `Version` header string (may be empty if header omitted), or null when unavailable.
	 * @param bool        $branch_sources_allowed Whether PackageSourceGate currently allows branch sources.
	 * @return array{provider: string, repository: string, wordpress_org: bool}|null
	 */
	public function branch_connection( string $identifier, string $update_uri, ?string $installed_version = null, bool $branch_sources_allowed = true ): ?array {
		$connection = $this->connection( $identifier, $update_uri, $installed_version );
		if ( null !== $connection ) {
			return $connection + array( 'wordpress_org' => false );
		}

		return $branch_sources_allowed && '' === trim( $update_uri ) && $this->is_wordpress_org_listed( $identifier )
			? array(
				'provider'      => '',
				'repository'    => '',
				'wordpress_org' => true,
			)
			: null;
	}

	/**
	 * Short reason key when branch_connection() refuses a supported, unmanaged package.
	 *
	 * @return ''|'wordpress_org'|'external_updater'
	 */
	public function branch_ineligible_reason( string $identifier, string $update_uri ): string {
		return match ( true ) {
			$this->is_wordpress_org_listed( $identifier ) => 'wordpress_org',
			$this->listed( $identifier ) || '' !== trim( $update_uri ) => 'external_updater',
			default => '',
		};
	}

	/**
	 * Whether WordPress's update record positively identifies this package as updated by WordPress.org.
	 *
	 * Supports both `update_plugins` (object entries) and `update_themes` (array entries) across
	 * `response` and `no_update`, failing closed if any entry names a non-WordPress.org updater.
	 */
	public function is_wordpress_org_listed( string $identifier ): bool {
		$found = false;
		foreach ( array( 'response', 'no_update' ) as $list ) {
			$entries = is_object( $this->update_record ) ? ( $this->update_record->{$list} ?? null ) : null;
			if ( is_array( $entries ) && array_key_exists( $identifier, $entries ) ) {
				if ( ! self::is_wordpress_org_entry( $entries[ $identifier ] ) ) {
					return false;
				}
				$found = true;
			}
		}

		return $found;
	}

	/** Whether the package appears in WordPress's update record (`response` or `no_update`), blocking `connection()` and flagging external updaters. */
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

	/** Positively verify one `update_plugins` object or `update_themes` array entry belongs to WordPress.org. */
	private static function is_wordpress_org_entry( mixed $entry ): bool {
		if ( ! is_array( $entry ) && ! is_object( $entry ) ) {
			return false;
		}
		$matched = false;
		foreach ( array( 'id', 'url', 'package' ) as $field ) {
			$value = is_array( $entry ) ? ( $entry[ $field ] ?? null ) : ( $entry->{$field} ?? null );
			if ( null === $value || ( is_string( $value ) && '' === trim( $value ) ) ) {
				continue;
			}
			if ( ! is_string( $value ) || ( 'id' === $field ? 1 !== preg_match( '/\Aw\.org\/(?:plugins|themes)\/[A-Za-z0-9._-]+\z/iD', trim( $value ) ) : ! self::is_wordpress_org_url( trim( $value ) ) ) ) {
				return false;
			}
			$matched = true;
		}

		return $matched;
	}

	private static function is_wordpress_org_url( string $url ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Matches provider_repository() host normalisation outside WordPress's URL wrappers.
		$parts = parse_url( $url );

		return is_array( $parts )
			&& in_array( strtolower( $parts['scheme'] ?? '' ), array( 'https', 'http' ), true )
			&& ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) && ! isset( $parts['port'] )
			&& in_array( strtolower( $parts['host'] ?? '' ), array( 'wordpress.org', 'downloads.wordpress.org' ), true );
	}

	/**
	 * Until WordPress has completed an update check covering this exact installed package
	 * version (`checked[$identifier] === $installed_version`), nothing counts as unlisted.
	 */
	private function has_checked_package( string $identifier, ?string $installed_version ): bool {
		if ( null === $installed_version || ! is_object( $this->update_record ) ) {
			return false;
		}
		$last_checked = $this->update_record->last_checked ?? null;
		$response     = $this->update_record->response ?? null;
		$no_update    = $this->update_record->no_update ?? null;
		$checked      = $this->update_record->checked ?? null;

		return is_int( $last_checked )
			&& $last_checked > 0
			&& is_array( $response )
			&& is_array( $no_update )
			&& is_array( $checked )
			&& array_key_exists( $identifier, $checked )
			&& is_string( $checked[ $identifier ] )
			&& $checked[ $identifier ] === $installed_version;
	}

	/**
	 * Match an `Update URI` against active providers' canonical bases with no vendor list;
	 * admits `>= 2` safe segments so nested-group hosts prefill while submit validation decides.
	 *
	 * @return array{provider: string, repository: string}|null
	 */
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
