<?php
/**
 * Package install and Connect discovery context, update-record refresh, and prefill resolution.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use InvalidArgumentException;
use RAN\Deployment\PackageMutationGuard;
use RAN\RepositoryProvider\InvalidProviderCode;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Runtime\RuntimeSupport;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\UpdaterSupport\V1\PackageDirectory;
use Throwable;

/**
 * Discovers installed packages eligible for Connect, refreshes WordPress update records when needed, and normalizes Connect prefill parameters.
 *
 * @internal Owned by RAN\Dashboard; separates install/connect context discovery from screen rendering.
 */
final readonly class PackageInstallContextService {
	public function __construct(
		private ?PluginRepository $plugins = null,
		private ?ThemeRepository $themes = null,
		private ?ProviderRegistry $providers = null
	) {}

	/**
	 * Run WordPress's own update check for the install form's package type only when an installed,
	 * unmanaged package with no `Update URI` is missing from the record, so Connect can judge it (#1424).
	 */
	public function refresh_install_update_record( string $type ): void {
		$check = 'plugin' === $type ? 'wp_update_plugins' : 'wp_update_themes';
		if ( ! function_exists( $check ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-includes/update.php' ) ) {
			include_once ABSPATH . 'wp-includes/update.php';
		}
		if ( ! function_exists( $check ) ) {
			return;
		}
		$record  = get_site_transient( 'plugin' === $type ? 'update_plugins' : 'update_themes' );
		$checked = is_object( $record ) && is_array( $record->checked ?? null ) ? $record->checked : array();
		try {
			$managed = ( 'plugin' === $type ? $this->plugins?->all_booster_plugins() : $this->themes?->all_booster_themes() ) ?? array();
		} catch ( Throwable ) {
			return;
		}
		foreach ( $this->installed_headers( $type ) as $identifier => $headers ) {
			if ( '' === trim( $headers['update_uri'] ) && ! isset( $managed[ $identifier ] ) && ( $checked[ $identifier ] ?? null ) !== $headers['version'] ) {
				$check();
				return;
			}
		}
	}

	/**
	 * The install form's "Connect an installed plugin/theme" choices (#1424) and the managed
	 * repositories its lookup recognises (#1473), or null where Connect is unavailable.
	 *
	 * @return array{choices: list<array{identifier: string, name: string, eligible: bool, reason: string, provider: string, repository: string, suggest_provider: string, suggest_repository: string, working_copy: string}>, managed: list<array{provider: string, repository_id: string, repository: string, subdirectory: string, name: string, url: string}>}|null
	 */
	public function connect_choices( PackagePagePresenter $package_view ): ?array {
		$type = $package_view->get_type();
		if ( ! RuntimeSupport::current()->allows_managed_operations()
			|| ! current_user_can( 'manage_options' )
			|| ! current_user_can( 'theme' === $type ? 'install_themes' : 'install_plugins' ) ) {
			return null;
		}
		try {
			$managed   = ( 'plugin' === $type ? $this->plugins?->all_booster_plugins() : $this->themes?->all_booster_themes() ) ?? array();
			$providers = null === $this->providers ? array() : array_values( $this->providers->metadata() );
		} catch ( Throwable ) {
			return null;
		}
		$eligibility = new PackageConnectionEligibility( $providers, function_exists( 'get_site_transient' ) ? get_site_transient( 'plugin' === $type ? 'update_plugins' : 'update_themes' ) : false );
		// A Plugin URI or Theme URI is only a suggestion; with no update record it is read like an Update URI.
		$suggestions = new PackageConnectionEligibility( $providers, null );
		$choices     = array();
		foreach ( $this->installed_headers( $type ) as $identifier => $headers ) {
			$reason = match ( true ) {
				'plugin' === $type && str_contains( $identifier, '/' ) && PackageMutationGuard::is_booster_folder( 'plugin', PackageDirectory::installed_slug( 'plugin', $identifier ) ) => 'booster',
				isset( $managed[ $identifier ] ) => 'managed',
				'plugin' === $type && ! str_contains( $identifier, '/' ) => 'single_file',
				default => '',
			};
			$connection = '' === $reason && PackageConnectionEligibility::is_supported_identifier( $type, $identifier )
				? $eligibility->connection( $identifier, $headers['update_uri'], $headers['version'] )
				: null;
			$suggestion = null !== $connection && '' === $connection['repository'] && '' !== trim( $headers['uri'] )
				? $suggestions->connection( $identifier, $headers['uri'] )
				: null;
			$folder     = 'plugin' === $type
				? ( defined( 'WP_PLUGIN_DIR' ) ? rtrim( WP_PLUGIN_DIR, '/\\' ) . '/' . PackageDirectory::installed_slug( 'plugin', $identifier ) : '' )
				: rtrim( (string) get_theme_root( $identifier ), '/\\' ) . '/' . $identifier;
			$marker     = '';
			if ( null !== $connection && '' !== $folder ) {
				foreach ( array( '.git', '.svn', '.hg', '.bzr' ) as $candidate ) {
					if ( file_exists( $folder . '/' . $candidate ) || is_link( $folder . '/' . $candidate ) ) {
						$marker = $candidate;
						break;
					}
				}
			}
			$choices[] = array(
				'identifier'         => $identifier,
				'name'               => $headers['name'],
				'eligible'           => null !== $connection,
				'reason'             => $reason,
				'provider'           => $connection['provider'] ?? '',
				'repository'         => $connection['repository'] ?? '',
				'suggest_provider'   => $suggestion['provider'] ?? '',
				'suggest_repository' => $suggestion['repository'] ?? '',
				'working_copy'       => $marker,
			);
		}
		usort( $choices, static fn ( array $a, array $b ): int => strnatcasecmp( $a['name'], $b['name'] ) );
		$managed_repositories = array();
		foreach ( $managed as $package ) {
			$identifier = (string) $package->get_identifier();
			if ( '' === $identifier ) {
				continue;
			}
			$managed_repositories[] = array(
				'provider'      => (string) $package->get_provider_code(),
				'repository_id' => (string) $package->get_provider_repository_id(),
				'repository'    => (string) $package->get_repository(),
				'subdirectory'  => (string) $package->get_subdirectory(),
				'name'          => $package->get_display_name(),
				'url'           => add_query_arg(
					array(
						'page'    => $package_view->get_page_slug(),
						'package' => rawurlencode( $identifier ),
					),
					$package_view->get_admin_url()
				),
			);
		}

		return array(
			'choices' => $choices,
			'managed' => $managed_repositories,
		);
	}

	/**
	 * Read the Plugins or Themes screen's "Connect to Booster" preselection (#959, #892), re-adoption
	 * prefill (#1515) and the recovery link (#1424).
	 *
	 * @param list<array{identifier: string, eligible: bool, provider: string, repository: string}> $choices
	 * @param array<string, mixed>|null                                                            $query Optional query parameters; falls back to $_GET.
	 * @return array{connect_identifier?: string, connect_repository?: string, connect_provider?: string, connect_subdirectory?: string}
	 */
	public function requested_connection( string $type = 'plugin', array $choices = array(), ?array $query = null ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, pattern-checked form prefill; connecting validates the target and nonce.
		$query    ??= $_GET;
		$requested  = isset( $query['connect'] ) ? 'connect' : 'relink';
		$identifier = isset( $query[ $requested ] ) && is_string( $query[ $requested ] ) ? wp_unslash( $query[ $requested ] ) : '';
		if ( ! PackageConnectionEligibility::is_supported_identifier( $type, $identifier ) ) {
			return array();
		}
		$choice = null;
		foreach ( $choices as $candidate ) {
			if ( $candidate['eligible'] && $candidate['identifier'] === $identifier ) {
				$choice = $candidate;
				break;
			}
		}
		$repository = isset( $query['repository'] ) && is_string( $query['repository'] ) ? wp_unslash( $query['repository'] ) : '';

		$connection = array( 'connect_identifier' => $identifier );
		if ( PackageConnectionEligibility::is_supported_repository( $repository ) ) {
			$connection['connect_repository'] = $repository;
		}
		$raw_provider = isset( $query['provider'] ) && is_string( $query['provider'] ) ? wp_unslash( $query['provider'] ) : '';
		$provider     = null;
		if ( '' !== $raw_provider ) {
			try {
				$provider = ProviderCode::parse( $raw_provider )->value;
			} catch ( InvalidProviderCode ) {
				$provider = null;
			}
		}
		if ( null !== $provider ) {
			$connection['connect_provider'] = $provider;
		}
		if ( null !== $choice && '' !== $choice['repository'] ) {
			$connection['connect_provider']   = $choice['provider'];
			$connection['connect_repository'] = $choice['repository'];
		}
		$raw_subdirectory = isset( $query['subdirectory'] ) && is_string( $query['subdirectory'] ) ? wp_unslash( $query['subdirectory'] ) : '';
		$subdirectory     = null;
		if ( '' !== trim( $raw_subdirectory ) ) {
			try {
				$subdirectory = PackageDirectory::normalize( $raw_subdirectory );
			} catch ( InvalidArgumentException ) {
				$subdirectory = null;
			}
		}
		if ( null !== $subdirectory
			&& 1 === preg_match( '//u', $subdirectory )
			&& 0 === preg_match( '/[<>"\'`]/', $subdirectory ) ) {
			$connection['connect_subdirectory'] = $subdirectory;
		}

		return $connection;
	}

	/**
	 * Every installed plugin or theme with the headers Connect reads.
	 *
	 * @return array<string, array{name: string, version: ?string, update_uri: string, uri: string}>
	 */
	private function installed_headers( string $type ): array {
		$installed = array();
		if ( 'plugin' === $type ) {
			if ( ! function_exists( 'get_plugins' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
				include_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			foreach ( function_exists( 'get_plugins' ) ? get_plugins() : array() as $file => $headers ) {
				$installed[ (string) $file ] = array(
					'name'       => is_string( $headers['Name'] ?? null ) && '' !== $headers['Name'] ? $headers['Name'] : (string) $file,
					'version'    => is_string( $headers['Version'] ?? null ) ? $headers['Version'] : null,
					'update_uri' => is_string( $headers['UpdateURI'] ?? null ) ? $headers['UpdateURI'] : '',
					'uri'        => is_string( $headers['PluginURI'] ?? null ) ? $headers['PluginURI'] : '',
				);
			}
			return $installed;
		}
		foreach ( function_exists( 'wp_get_themes' ) ? wp_get_themes() : array() as $stylesheet => $theme ) {
			$name       = $theme->get( 'Name' );
			$version    = $theme->get( 'Version' );
			$update_uri = $theme->get( 'UpdateURI' );
			$uri        = $theme->get( 'ThemeURI' );

			$installed[ (string) $stylesheet ] = array(
				'name'       => is_string( $name ) && '' !== $name ? $name : (string) $stylesheet,
				'version'    => is_string( $version ) ? $version : null,
				'update_uri' => is_string( $update_uri ) ? $update_uri : '',
				'uri'        => is_string( $uri ) ? $uri : '',
			);
		}

		return $installed;
	}
}
