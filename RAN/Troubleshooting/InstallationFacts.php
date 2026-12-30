<?php
/**
 * Fixed local installation observations for Troubleshooting and support reports.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Troubleshooting;

use RAN\AddOn\Portability\PortabilityFacade;
use RAN\Admin\AdminAddOnRegistry;
use RAN\Admin\Interaction\AdminInteractionFacade;
use RAN\Booster;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Runtime\RuntimeSupport;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Settings\GeneralPreferenceStore;
use RAN\UpdaterSupport\V1\FailureText;
use ReflectionFunction;
use ReflectionMethod;
use Throwable;

/** Fixed local observations, shared by Installation and the support capture. */
final class InstallationFacts {
	private const MAX_FILE_MOD_CALLBACKS = 50;

	/** @var list<array<string,string>>|null */
	private ?array $component_observed = null;

	public function __construct(
		private readonly ProviderRegistry $providers,
		private readonly ?CoreSelfUpdateStatus $updates = null,
		private readonly ?AdminAddOnRegistry $add_ons = null,
		private readonly ?string $installed_version = null,
		private readonly ?SecretsStorageProvisioner $secrets_storage = null
	) {
	}

	/**
	 * Closed zero-path classification of the configured encrypted secrets directory.
	 *
	 * @return 'unconfigured'|'auto_default'|'custom_dir'
	 */
	public function storage_location_kind(): string {
		$kind = ( $this->secrets_storage ?? new SecretsStorageProvisioner() )->location_kind();

		return in_array( $kind, SecretsStorageProvisioner::LOCATION_KINDS, true )
			? $kind
			: SecretsStorageProvisioner::LOCATION_KIND_CUSTOM_DIR;
	}

	/** Closed human-readable zero-path label for Troubleshooting -> Installation -> Secure storage. */
	public static function storage_location_kind_label( ?string $kind, bool $localized = false ): ?string {
		if ( null === $kind || ! in_array( $kind, SecretsStorageProvisioner::LOCATION_KINDS, true ) ) {
			return null;
		}

		return match ( $kind ) {
			SecretsStorageProvisioner::LOCATION_KIND_AUTO_DEFAULT => $localized
				? __( 'Automatic default directory', 'ran-booster' )
				: 'Automatic default directory',
			SecretsStorageProvisioner::LOCATION_KIND_CUSTOM_DIR   => $localized
				? __( 'Custom directory', 'ran-booster' )
				: 'Custom directory',
			default                                               => $localized
				? __( 'Unconfigured', 'ran-booster' )
				: 'Unconfigured',
		};
	}

	/** @return array<string,string> */
	public function environment(): array {
		global $wp_version, $wpdb;
		try {
			$database = self::version( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'db_version' ) ? $wpdb->db_version() : null );
		} catch ( \Throwable ) {
			$database = 'Unknown';
		}
		$rows               = array(
			'WordPress' => self::version( $wp_version ?? null ),
			'PHP'       => self::version( PHP_VERSION ),
			'OS family' => PHP_OS_FAMILY,
			'PHP SAPI'  => PHP_SAPI,
			'Database'  => $database,
		);
		$banner             = $_SERVER['SERVER_SOFTWARE'] ?? '';
		$rows['Web server'] = is_string( $banner ) && preg_match( '/\b(Apache|nginx|LiteSpeed|Microsoft-IIS)(?:\/([0-9.]{1,24}))?/i', substr( $banner, 0, 256 ), $match ) === 1
			? $match[1] . ( isset( $match[2] ) ? '/' . $match[2] : '' ) : 'Unknown';
		foreach ( array( 'memory_limit', 'max_execution_time', 'post_max_size', 'upload_max_filesize', 'max_input_vars' ) as $key ) {
			$value        = ini_get( $key );
			$rows[ $key ] = is_string( $value ) && preg_match( '/\A-?[0-9]{1,12}[KMG]?\z/i', $value ) === 1 ? $value : 'Unknown';
			if ( 'memory_limit' === $key ) {
				$rows['PHP peak memory'] = self::format_megabytes( memory_get_peak_usage( true ) );
			}
		}
		foreach ( array( 'max_input_time', 'default_socket_timeout', 'max_file_uploads', 'error_reporting' ) as $key ) {
			$rows[ 'PHP INI ' . $key ] = self::ini_number( $key );
		}
		foreach ( array( 'file_uploads', 'allow_url_fopen', 'display_errors', 'log_errors', 'opcache.enable' ) as $key ) {
			$rows[ 'PHP INI ' . $key ] = self::ini_boolean( $key );
		}
		foreach ( array( 'open_basedir', 'sys_temp_dir', 'upload_tmp_dir', 'error_log', 'curl.cainfo', 'openssl.cafile', 'openssl.capath' ) as $key ) {
			$rows[ 'PHP INI ' . $key ] = self::ini_presence( $key );
		}
		$upload_limit                       = function_exists( 'wp_max_upload_size' ) ? wp_max_upload_size() : null;
		$rows['WordPress memory limit']     = self::defined_scalar( 'WP_MEMORY_LIMIT' );
		$rows['WordPress max memory limit'] = self::defined_scalar( 'WP_MAX_MEMORY_LIMIT' );
		$rows['Effective upload limit']     = is_int( $upload_limit ) && $upload_limit >= 0 ? (string) $upload_limit . ' bytes' : 'Unknown';
		$rows['Multisite']                  = function_exists( 'is_multisite' ) && is_multisite() ? 'Enabled; unsupported' : 'Disabled';
		$rows['Runtime support']            = $this->is_runtime_supported() ? 'Supported' : 'Unsupported';
		$rows['Request channel']            = defined( 'WP_CLI' ) && WP_CLI ? 'CLI' : ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ? 'cron' : ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ? 'AJAX' : ( defined( 'REST_REQUEST' ) && REST_REQUEST ? 'REST' : 'web' ) ) );
		$rows['Administration context']     = function_exists( 'is_network_admin' ) && is_network_admin() ? 'network' : ( function_exists( 'is_admin' ) && is_admin() ? 'site' : 'none' );
		foreach ( array( 'zip', 'sodium', 'curl', 'json', 'openssl', 'mbstring' ) as $extension ) {
			$rows[ 'PHP extension ' . $extension ] = extension_loaded( $extension ) ? 'Present' : 'Absent';
		}
		foreach ( array( 'WP_DEBUG', 'WP_DEBUG_LOG', 'WP_DEBUG_DISPLAY', 'DISABLE_WP_CRON', 'ALTERNATE_WP_CRON', 'DISALLOW_FILE_MODS', 'AUTOMATIC_UPDATER_DISABLED' ) as $flag ) {
			$rows[ $flag ] = defined( $flag ) ? ( (bool) constant( $flag ) ? 'Enabled' : 'Disabled' ) : 'Default';
		}
		// Closed, zero-plugin-name policy summary safe for verbatim SupportReport export.
		$rows['File modifications']     = defined( 'DISALLOW_FILE_MODS' ) && (bool) constant( 'DISALLOW_FILE_MODS' )
			? 'Disabled (DISALLOW_FILE_MODS)'
			: ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'ran_booster_diagnostics' )
				? 'Disabled (file_mod_allowed filter)'
				: 'Allowed' );
		$rows['WP_HTTP_BLOCK_EXTERNAL'] = defined( 'WP_HTTP_BLOCK_EXTERNAL' ) ? ( (bool) constant( 'WP_HTTP_BLOCK_EXTERNAL' ) ? 'Enabled' : 'Disabled' ) : 'Default';
		$rows['WP_ACCESSIBLE_HOSTS']    = defined( 'WP_ACCESSIBLE_HOSTS' ) ? 'Configured; value withheld' : 'Undefined';
		$rows['WP_CACHE']               = defined( 'WP_CACHE' ) ? ( (bool) constant( 'WP_CACHE' ) ? 'Enabled' : 'Disabled' ) : 'Default';
		$rows['Proxy configured']       = defined( 'WP_PROXY_HOST' ) || defined( 'WP_PROXY_PORT' ) ? 'Yes' : 'No';
		$rows['External object cache']  = function_exists( 'wp_using_ext_object_cache' ) ? ( wp_using_ext_object_cache() ? 'Enabled' : 'Disabled' ) : 'Unknown';
		$rows['ZipArchive']             = class_exists( 'ZipArchive' ) ? 'Available' : 'Unavailable';
		$rows['Sodium XChaCha20']       = function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) && function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt' ) ? 'Available' : 'Unavailable';
		foreach ( array( 'flock', 'rename', 'chmod', 'random_bytes', 'fsync' ) as $function ) {
			$rows[ 'PHP function ' . $function ] = function_exists( $function ) ? 'Available' : 'Unavailable';
		}
		$rows['cURL library']           = self::library_version( function_exists( 'curl_version' ) ? ( curl_version()['version'] ?? null ) : null );
		$rows['OpenSSL library']        = self::library_version( defined( 'OPENSSL_VERSION_TEXT' ) ? OPENSSL_VERSION_TEXT : null );
		$rows['libzip library']         = self::library_version( class_exists( 'ZipArchive' ) && defined( 'ZipArchive::LIBZIP_VERSION' ) ? \ZipArchive::LIBZIP_VERSION : null );
		$rows['Sodium library']         = self::library_version( defined( 'SODIUM_LIBRARY_VERSION' ) ? SODIUM_LIBRARY_VERSION : null );
		$method                         = defined( 'FS_METHOD' ) ? constant( 'FS_METHOD' ) : null;
		$rows['Filesystem method']      = in_array( $method, array( 'direct', 'ssh2', 'ftpext', 'ftpsockets' ), true ) ? $method : 'Automatic; not tested';
		$rows['Content free space']     = self::free_space_megabytes( defined( 'WP_CONTENT_DIR' ) && is_string( constant( 'WP_CONTENT_DIR' ) ) ? constant( 'WP_CONTENT_DIR' ) : null );
		$temp_dir                       = function_exists( __NAMESPACE__ . '\\get_temp_dir' ) || function_exists( 'get_temp_dir' ) ? get_temp_dir() : null;
		$rows['Temp free space']        = self::free_space_megabytes( $temp_dir );
		$rows['Hosting platform']       = self::hosting_platform();
		$rows['Containerized']          = self::is_containerized() ? 'Yes' : 'No';
		$rows['Reverse proxy / CDN']    = self::reverse_proxy();
		$environment                    = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : null;
		$rows['Environment type']       = in_array( $environment, array( 'local', 'development', 'staging', 'production' ), true ) ? $environment : 'Unknown';
		$rows['Installed plugins']      = self::installed_plugins_count();
		$rows['Must-use plugins']       = self::must_use_plugins_count();
		$rows['Installed themes']       = self::installed_themes_count();
		$rows['Active theme type']      = function_exists( __NAMESPACE__ . '\\wp_is_block_theme' ) || function_exists( 'wp_is_block_theme' )
			? ( wp_is_block_theme() ? 'Block' : 'Classic' )
			: 'Unknown';
		$rows['Active theme hierarchy'] = function_exists( __NAMESPACE__ . '\\is_child_theme' ) || function_exists( 'is_child_theme' )
			? ( is_child_theme() ? 'Child' : 'Standalone' )
			: 'Unknown';
		return $rows;
	}

	/**
	 * Read-only constant-vs-filter attribution for an active file-modification restriction.
	 *
	 * Confined to InstallationFacts so production Reflection* stays within the frozen allowlist.
	 * Degrades to generic filter attribution unless every registered callback maps to a plugin or mu-plugin.
	 *
	 * @internal
	 * @return array{'constant'|'filter', list<array{'plugin'|'mu_plugin', string}>}
	 */
	public static function file_mod_restriction_cause(): array {
		if ( defined( 'DISALLOW_FILE_MODS' ) && (bool) constant( 'DISALLOW_FILE_MODS' ) ) {
			return array( 'constant', array() );
		}
		$generic    = array( 'filter', array() );
		$hook       = $GLOBALS['wp_filter']['file_mod_allowed'] ?? null;
		$priorities = is_object( $hook ) && isset( $hook->callbacks ) && is_array( $hook->callbacks )
			? $hook->callbacks
			: ( is_array( $hook ) ? $hook : null );
		if ( null === $priorities ) {
			return $generic;
		}
		$plugin_dir    = defined( 'WP_PLUGIN_DIR' ) && is_string( constant( 'WP_PLUGIN_DIR' ) ) ? constant( 'WP_PLUGIN_DIR' ) : '';
		$mu_plugin_dir = defined( 'WPMU_PLUGIN_DIR' ) && is_string( constant( 'WPMU_PLUGIN_DIR' ) ) ? constant( 'WPMU_PLUGIN_DIR' ) : '';
		$attributions  = array();
		$seen          = array();
		$inspected     = 0;

		foreach ( $priorities as $callbacks ) {
			if ( ! is_array( $callbacks ) ) {
				return $generic;
			}
			foreach ( $callbacks as $entry ) {
				if ( ++$inspected > self::MAX_FILE_MOD_CALLBACKS || ! is_array( $entry ) || ! array_key_exists( 'function', $entry ) ) {
					return $generic;
				}
				$file   = self::reflect_callback_file( $entry['function'] );
				$source = null !== $file ? self::attribute_callback_file( $file, $plugin_dir, $mu_plugin_dir ) : null;
				if ( null === $source ) {
					// Never blame a co-registered plugin when an unattributable callback (e.g. __return_false) is hooked.
					return $generic;
				}
				$key = $source[0] . ':' . $source[1];
				if ( ! isset( $seen[ $key ] ) ) {
					$seen[ $key ]   = true;
					$attributions[] = $source;
					if ( count( $attributions ) > 2 ) {
						return $generic;
					}
				}
			}
		}

		return array( 'filter', $attributions );
	}

	private static function reflect_callback_file( mixed $callback ): ?string {
		try {
			$parts      = is_string( $callback ) && str_contains( $callback, '::' ) ? explode( '::', $callback, 2 ) : null;
			$reflection = match ( true ) {
				$callback instanceof \Closure => new ReflectionFunction( $callback ),
				null !== $parts && '' !== $parts[0] && '' !== $parts[1] => new ReflectionMethod( $parts[0], $parts[1] ),
				is_string( $callback ) && function_exists( $callback ) => new ReflectionFunction( $callback ),
				is_array( $callback ) && 2 === count( $callback ) && isset( $callback[0], $callback[1] ) && ( is_object( $callback[0] ) || is_string( $callback[0] ) ) && is_string( $callback[1] ) => new ReflectionMethod( $callback[0], $callback[1] ),
				is_object( $callback ) && method_exists( $callback, '__invoke' ) => new ReflectionMethod( $callback, '__invoke' ),
				default => null,
			};
			$file = null !== $reflection && ! $reflection->isInternal() ? $reflection->getFileName() : false;

			return is_string( $file ) && '' !== $file && ! str_contains( $file, 'eval()' ) ? $file : null;
		} catch ( Throwable ) {
			return null;
		}
	}

	/** @return array{'plugin'|'mu_plugin', string}|null */
	private static function attribute_callback_file( string $file, string $plugin_dir, string $mu_plugin_dir ): ?array {
		$variants = static function ( string $path, bool $trim ): array {
			$norm = static fn ( string $v ): string => $trim ? rtrim( str_replace( '\\', '/', $v ), '/' ) : str_replace( '\\', '/', $v );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Symlink canonicalization is best-effort for attribution only.
			$real = @realpath( $path );

			return array_unique( is_string( $real ) ? array( $norm( $path ), $norm( $real ) ) : array( $norm( $path ) ) );
		};
		$files    = $variants( $file, false );
		foreach ( array( array( 'mu_plugin', $mu_plugin_dir, true ), array( 'plugin', $plugin_dir, false ) ) as list( $kind, $root, $use_basename ) ) {
			foreach ( '' !== trim( $root ) ? $variants( $root, true ) : array() as $root_path ) {
				foreach ( '' !== $root_path ? $files : array() as $file_path ) {
					if ( ! str_starts_with( $file_path, $root_path . '/' ) ) {
						continue;
					}
					$relative = ltrim( substr( $file_path, strlen( $root_path ) + 1 ), '/' );
					$name     = $use_basename ? basename( $relative ) : explode( '/', $relative, 2 )[0];
					if ( '' !== $relative && '..' !== $relative && ! str_starts_with( $relative, '../' ) && 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,119}\z/', $name ) && FailureText::display( $name, 120 ) === $name ) {
						return array( $kind, $name );
					}
				}
			}
		}

		return null;
	}

	private static function ini_number( string $key ): string {
		$value = ini_get( $key );
		if ( ! is_string( $value ) ) {
			return 'Unknown';
		}
		return preg_match( '/\A-?[0-9]{1,12}\z/', $value ) === 1 ? $value : 'Unknown';
	}

	private static function ini_boolean( string $key ): string {
		$value = ini_get( $key );
		if ( ! is_string( $value ) ) {
			return 'Unknown';
		}
		return in_array( strtolower( $value ), array( '1', 'on', 'true', 'yes' ), true ) ? 'Enabled' : ( in_array( strtolower( $value ), array( '', '0', 'off', 'false', 'no' ), true ) ? 'Disabled' : 'Unknown' );
	}

	private static function ini_presence( string $key ): string {
		$value = ini_get( $key );
		return is_string( $value ) && '' !== trim( $value ) ? 'Configured; value withheld' : 'Default';
	}

	private static function format_megabytes( int|float $bytes ): string {
		return (string) (int) round( max( 0.0, (float) $bytes ) / 1048576 ) . ' MB';
	}

	private static function free_space_megabytes( ?string $path ): string {
		if ( null === $path || '' === trim( $path ) || ! function_exists( 'disk_free_space' ) ) {
			return 'Unknown';
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort free-space probe under open_basedir or disabled-function policies.
		$bytes = @disk_free_space( $path );

		return is_float( $bytes ) && is_finite( $bytes ) && $bytes >= 0.0 ? self::format_megabytes( $bytes ) : 'Unknown';
	}

	private static function hosting_platform(): string {
		foreach ( array(
			'IS_PRESSABLE'         => 'Managed (Pressable)',
			'WPENGINE_ACCOUNT'     => 'Managed (WP Engine)',
			'WPE_APIKEY'           => 'Managed (WP Engine)',
			'PANTHEON_ENVIRONMENT' => 'Managed (Pantheon)',
			'KINSTA_CACHE_ZONE'    => 'Managed (Kinsta)',
			'VIP_GO_ENV'           => 'Managed (WordPress VIP)',
			'FLYWHEEL_CONFIG_DIR'  => 'Managed (Flywheel)',
			'LOCAL_BY_FLYWHEEL'    => 'Local',
		) as $marker => $label ) {
			if ( self::has_runtime_marker( $marker ) ) {
				return $label;
			}
		}

		return 'Self-hosted / unrecognized';
	}

	private static function is_containerized(): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort container probe under open_basedir policies.
		return self::has_runtime_marker( 'KUBERNETES_SERVICE_HOST' ) || @file_exists( '/.dockerenv' );
	}

	private static function reverse_proxy(): string {
		$present = static fn ( string $key ): bool => is_string( $_SERVER[ $key ] ?? null ) && '' !== trim( $_SERVER[ $key ] );

		return match ( true ) {
			$present( 'HTTP_CF_RAY' )                                                 => 'Cloudflare',
			$present( 'HTTP_X_FORWARDED_PROTO' ) || $present( 'HTTP_X_VARNISH' )      => 'Proxy headers detected',
			default                                                                   => 'Direct / none',
		};
	}

	private static function has_runtime_marker( string $name ): bool {
		$raw = defined( $name ) ? constant( $name ) : ( $_SERVER[ $name ] ?? $_ENV[ $name ] ?? getenv( $name ) );
		if ( is_bool( $raw ) ) {
			return $raw;
		}
		if ( ! is_string( $raw ) && ! is_int( $raw ) ) {
			return false;
		}
		$normalized = strtolower( trim( (string) $raw ) );

		return '' !== $normalized && ! in_array( $normalized, array( '0', 'false', 'no', 'off' ), true );
	}

	private static function ensure_plugin_admin_api(): void {
		if ( ! function_exists( 'get_plugins' ) && ! function_exists( __NAMESPACE__ . '\\get_plugins' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
	}

	private static function installed_plugins_count(): string {
		self::ensure_plugin_admin_api();
		if ( ! function_exists( __NAMESPACE__ . '\\get_plugins' ) && ! function_exists( 'get_plugins' ) ) {
			return 'Unknown';
		}
		$files = array_map( 'strval', array_keys( get_plugins() ) );
		if ( function_exists( __NAMESPACE__ . '\\is_plugin_active' ) || function_exists( 'is_plugin_active' ) ) {
			$active = count( array_filter( $files, static fn ( string $file ): bool => is_plugin_active( $file ) ) );
		} elseif ( function_exists( __NAMESPACE__ . '\\get_option' ) || function_exists( 'get_option' ) ) {
			$raw    = get_option( 'active_plugins', array() );
			$active = is_array( $raw ) ? count( array_intersect( $files, array_filter( $raw, 'is_string' ) ) ) : 0;
		} else {
			return 'Unknown';
		}

		return sprintf( '%d active / %d total', $active, count( $files ) );
	}

	private static function must_use_plugins_count(): string {
		self::ensure_plugin_admin_api();

		return function_exists( __NAMESPACE__ . '\\get_mu_plugins' ) || function_exists( 'get_mu_plugins' )
			? (string) count( get_mu_plugins() )
			: 'Unknown';
	}

	private static function installed_themes_count(): string {
		return function_exists( __NAMESPACE__ . '\\wp_get_themes' ) || function_exists( 'wp_get_themes' )
			? (string) count( wp_get_themes() )
			: 'Unknown';
	}

	private static function library_version( mixed $value ): string {
		return is_string( $value ) && preg_match( '/\A[A-Za-z0-9 ._+-]{1,120}\z/', $value ) === 1 ? $value : 'Unknown';
	}

	private static function defined_scalar( string $name ): string {
		if ( ! defined( $name ) ) {
			return 'Default';
		}
		$value = constant( $name );
		if ( is_bool( $value ) ) {
			return 'Invalid';
		}
		return is_int( $value ) || ( is_string( $value ) && preg_match( '/\A[0-9]{1,12}[KMG]?\z/i', $value ) === 1 ) ? (string) $value : 'Invalid';
	}

	private function is_runtime_supported(): bool {
		global $wp_version;
		return RuntimeSupport::current()->allows_managed_operations() && version_compare( PHP_VERSION, '8.3', '>=' ) && is_string( $wp_version ?? null ) && version_compare( $wp_version, '7.0', '>=' );
	}

	public function components_truncated(): bool {
		return count( $this->component_rows() ) > 32;
	}

	/** @return array<string,int|string|null> */
	public function core(): array {
		$version = $this->installed_version
			?? ( get_file_data( dirname( __DIR__, 2 ) . '/ran-booster.php', array( 'Version' => 'Version' ) )['Version'] ?? null );

		return array( 'installed_version' => self::version( $version ) )
			+ ( $this->updates?->diagnostics() ?? array() );
	}

	/**
	 * Constant-only observation of Booster API versions and runtime mode without option reads.
	 *
	 * @return array<string,string>
	 */
	public static function core_runtime_constants(): array {
		return array(
			'RAN_BOOSTER_PROVIDER_API_VERSION'          => self::exact_integer_constant( 'RAN_BOOSTER_PROVIDER_API_VERSION', ProviderRegistry::API_VERSION ),
			'RAN_BOOSTER_ADDON_API_VERSION'             => self::exact_integer_constant( 'RAN_BOOSTER_ADDON_API_VERSION', AdminAddOnRegistry::API_VERSION ),
			'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => self::exact_integer_constant( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', AdminInteractionFacade::API_VERSION ),
			'RAN_BOOSTER_PORTABILITY_API_VERSION'       => self::exact_integer_constant( 'RAN_BOOSTER_PORTABILITY_API_VERSION', PortabilityFacade::API_VERSION ),
			'RAN_BOOSTER_RUNTIME_MODE'                  => self::choice_constant( 'RAN_BOOSTER_RUNTIME_MODE', array( 'single_site_supported', 'multisite_unsupported' ) ),
		);
	}

	/**
	 * Fixed Core configuration projection; secret and path values never enter it.
	 *
	 * @return array<string,string>
	 */
	public function core_configuration(): array {
		$rows                 = self::core_runtime_constants();
		$preference_constants = array(
			'hide_github'                  => 'RAN_BOOSTER_HIDE_GITHUB_UI',
			'self_update_discovery'        => 'RAN_BOOSTER_SELF_UPDATE_MODE',
			'history_rows'                 => 'RAN_BOOSTER_HISTORY_ROWS',
			'history_days'                 => 'RAN_BOOSTER_HISTORY_DAYS',
			'max_download_bytes'           => 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES',
			'branch_sources'               => 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES',
			'mutable_release_auto_updates' => 'RAN_BOOSTER_ALLOW_MUTABLE_RELEASE_AUTO_UPDATES',
			'deployment_failure_emails'    => 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS',
			'security_advisories'          => 'RAN_BOOSTER_ADVISORIES',
		);
		try {
			foreach ( ( new GeneralPreferenceStore() )->projection( include_advisories: true ) as $key => $field ) {
				$name  = $preference_constants[ $key ];
				$value = is_bool( $field['value'] ) ? ( $field['value'] ? 'Enabled' : 'Disabled' ) : (string) $field['value'];
				if ( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES' === $name && 'invalid_code' === ( $field['error'] ?? null ) ) {
					$rows[ $name ] = 'Invalid code value; archive admission refused';
					continue;
				}
				if ( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES' === $name && null !== ( $field['error'] ?? null ) ) {
					$rows[ $name ] = 'Invalid saved value; effective default ' . $value;
					continue;
				}
				if ( 'RAN_BOOSTER_HIDE_GITHUB_UI' === $name ) {
					$rows[ $name ]  = ( $field['error'] ?? null ) ? 'Invalid ' . $field['source'] . ' value; requested ' . $value : 'Requested ' . $value;
					$rows[ $name ] .= '; source=' . $field['source'] . ( $field['locked'] ? '; locked' : '' );
					continue;
				}
				if ( 'address_changed' === ( $field['error'] ?? null ) ) {
					$rows[ $name ] = 'Disabled; saved for another site address';
					continue;
				}
				$rows[ $name ] = ( $field['error'] ?? null ) ? 'Invalid; effective default ' . $value : $value . '; source=' . $field['source'] . ( $field['locked'] ? '; locked' : '' );
			}
		} catch ( \Throwable ) {
			$rows += array_fill_keys( array_values( $preference_constants ), 'Unavailable' );
		}
		$limit                                   = SecretsFile::webhook_profile_limit();
		$rows['RAN_BOOSTER_MAX_WEBHOOK_SECRETS'] = ! defined( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS' )
			? $limit . '; source=default'
			: ( constant( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS' ) === $limit ? $limit . '; source=code; locked' : 'Invalid; effective default ' . $limit );
		if ( defined( 'RAN_BOOSTER_SELF_UPDATE_MODE' ) ) {
			$raw                                  = constant( 'RAN_BOOSTER_SELF_UPDATE_MODE' );
			$mode                                 = is_string( $raw ) ? strtolower( trim( $raw ) ) : '';
			$rows['RAN_BOOSTER_SELF_UPDATE_MODE'] = in_array( $mode, array( 'auto', 'enabled', 'disabled' ), true ) ? $mode . '; source=code; locked' : 'Invalid; source=code; locked';
		}
		$rows['RAN_BOOSTER_ENCRYPTED_SECRETS_DIR'] = defined( 'RAN_BOOSTER_ENCRYPTED_SECRETS_DIR' )
			? 'Configured; value withheld'
			: 'Undefined';
		foreach ( $this->declared_provider_credential_constants() as $name ) {
			if ( isset( $rows[ $name ] ) ) {
				continue;
			}
			$rows[ $name ] = defined( $name ) ? 'Configured; value withheld' : 'Undefined';
		}
		$rows['Secure storage location'] = (string) self::storage_location_kind_label( $this->storage_location_kind() );
		return $rows;
	}

	/**
	 * Collect validated `RAN_BOOSTER_*` credential constant names declared by registered providers without reading values.
	 *
	 * @return list<string>
	 */
	private function declared_provider_credential_constants(): array {
		$names = array();
		$all   = $this->providers->all();
		foreach ( $this->providers->ordered_metadata() as $metadata ) {
			$provider = $all[ $metadata->code->value ] ?? null;
			if ( ! $provider instanceof ProviderCredentialPolicySupplier ) {
				continue;
			}
			try {
				$declared = $provider->get_credential_policy()->get_constant_names();
			} catch ( Throwable ) {
				continue;
			}
			foreach ( $declared as $name ) {
				if ( is_string( $name ) && 1 === preg_match( '/\ARAN_BOOSTER_[A-Z0-9_]{1,64}\z/D', $name ) ) {
					$names[ $name ] = true;
					if ( count( $names ) >= 32 ) {
						break 2;
					}
				}
			}
		}

		return array_keys( $names );
	}

	/** Constant-only observation of RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS without option reads. */
	public static function deployment_failure_emails_constant(): string {
		if ( ! defined( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS' ) ) {
			return 'Not set';
		}
		$value = constant( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS' );
		if ( ! is_bool( $value ) ) {
			return 'Invalid; effective default Enabled';
		}

		return ( $value ? 'Enabled' : 'Disabled' ) . '; source=code; locked';
	}

	private static function exact_integer_constant( string $name, int $expected ): string {
		return defined( $name ) && constant( $name ) === $expected ? (string) $expected : ( defined( $name ) ? 'Invalid' : 'Undefined' );
	}

	/** @param list<string> $allowed */
	private static function choice_constant( string $name, array $allowed ): string {
		$value = defined( $name ) ? constant( $name ) : null;
		return is_string( $value ) && in_array( $value, $allowed, true ) ? $value : ( defined( $name ) ? 'Invalid' : 'Undefined' );
	}

	/**
	 * Bounded local provider, add-on, and catalogued extension facts for Installation and support exports.
	 *
	 * @return list<array<string,string>>
	 */
	public function components(): array {
		return array_slice( $this->component_rows(), 0, 32 );
	}

	/** @return list<array<string,string>> */
	private function component_rows(): array {
		if ( null !== $this->component_observed ) {
			return $this->component_observed;
		}
		$rows              = array();
		$declared_versions = array();
		foreach ( $this->providers->metadata() as $code => $metadata ) {
			if ( count( $rows ) >= 33 ) {
				break;
			}
			$key              = 'provider:' . $code;
			$provider_version = $metadata->extension?->version;
			if ( null !== $provider_version ) {
				$declared_versions[ $key ] = $provider_version;
			}
			$rows[ $key ] = array(
				'Name'           => $metadata->label,
				'Provider'       => $code,
				'Admission'      => 'Admitted',
				'Selection'      => 'Selected locally',
				'Availability'   => 'Available locally; remote access not checked',
				'Version'        => self::resolve_component_version( null, $declared_versions[ $key ] ?? null ),
				'Implementation' => $this->implementation( $code ),
				'Archive API'    => (string) $metadata->archive_api_version,
			);
			$provider     = $this->providers->all()[ $code ] ?? null;
			$capabilities = array();
			foreach ( null === $provider ? array() : class_implements( $provider ) as $interface ) {
				if ( str_starts_with( $interface, 'RAN\\RepositoryProvider\\' ) && is_a( $interface, \RAN\Provider\ProviderCapability::class, true ) ) {
					$capabilities[] = substr( $interface, strlen( 'RAN\\RepositoryProvider\\' ) );
				}
			}
			if ( array() !== $capabilities ) {
				$rows[ $key ]['Capabilities'] = implode( ', ', $capabilities );
			}
		}
		$supplier = $this->providers->github_supplier();
		if ( ( null !== $supplier || $this->providers->bundled_github_failed() ) && ( isset( $rows['provider:gh'] ) || count( $rows ) < 33 ) ) {
			$rows['provider:gh'] = ( $rows['provider:gh'] ?? array(
				'Name'         => 'GitHub',
				'Provider'     => 'gh',
				'Admission'    => 'Not admitted',
				'Selection'    => 'Not applicable',
				'Availability' => 'Unavailable',
			) ) + array(
				'Supplier' => match ( $supplier ) {
					null => 'Included module failed to load',
					ProviderRegistry::GITHUB_BUNDLED => 'Included with Booster',
					ProviderRegistry::GITHUB_SUPERSEDE_FAILED => 'Add-on failed to load',
					ProviderRegistry::GITHUB_SUPERSEDE_CONFLICT => 'More than one add-on',
					default => 'Add-on',
				},
			);
		}
		$catalogue = defined( 'WP_PLUGIN_DIR' ) ? Booster::extension_declarations() : array();
		$joins     = array();
		foreach ( $catalogue as $extension ) {
			$id             = $extension['id'] ?? null;
			$file           = $extension['plugin'] ?? null;
			$code           = $extension['provider_code'] ?? null;
			$implementation = $extension['provider_implementation'] ?? null;
			if ( ! is_string( $id ) || ! is_string( $file ) || ! is_string( $code ) || ! is_string( $implementation ) ) {
				continue;
			}
			$provider = $this->providers->all()[ $code ] ?? null;
			if ( isset( $rows[ 'provider:' . $code ] ) && null !== $provider && $provider::class === $implementation && is_file( WP_PLUGIN_DIR . '/' . $file ) && function_exists( 'is_plugin_active' ) && is_plugin_active( $file ) ) {
				$joins[ $id ] = 'provider:' . $code;
			}
		}
		foreach ( $this->add_ons?->all() ?? array() as $tab ) {
			$key = $joins[ $tab->add_on_slug() ] ?? 'addon:' . $tab->add_on_slug();
			if ( count( $rows ) >= 33 && ! isset( $rows[ $key ] ) ) {
				break;
			}
			$addon_version = $tab->extension()?->version;
			if ( null !== $addon_version && ! isset( $declared_versions[ $key ] ) ) {
				$declared_versions[ $key ] = $addon_version;
			}
			$resolved_version        = self::resolve_component_version( null, $declared_versions[ $key ] ?? null );
			$addon                   = array(
				'Name'      => $tab->label(),
				'Admission' => 'Admitted',
				'Selection' => 'Not applicable',
				'Active'    => 'Yes',
				'Version'   => $resolved_version,
				'Add-on'    => $tab->add_on_slug(),
				'Tab'       => $tab->key(),
			);
			$rows[ $key ]            = ( $rows[ $key ] ?? array() ) + $addon;
			$rows[ $key ]['Version'] = $resolved_version;
		}
		foreach ( $catalogue as $extension ) {
			$id   = $extension['id'];
			$file = $extension['plugin'];
			if ( ! is_string( $id ) || ! is_string( $file ) ) {
				continue;
			}
			$key = $joins[ $id ] ?? 'package:' . $file;
			if ( count( $rows ) >= 33 && ! isset( $rows[ $key ] ) ) {
				continue;
			}
			$path = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR . '/' . $file : '';
			if ( '' === $path || ! is_file( $path ) ) {
				continue;
			}
			$headers        = get_file_data(
				$path,
				array(
					'Name'    => 'Plugin Name',
					'Version' => 'Version',
				)
			);
			$header_version = $headers['Version'] ?? null;
			$header_name    = is_string( $headers['Name'] ?? null ) ? trim( $headers['Name'] ) : '';
			$fallback_name  = is_string( $extension['name'] ) ? $extension['name'] : $id;
			$package        = array(
				'Name'        => $fallback_name,
				'Plugin Name' => '' !== $header_name ? $header_name : $fallback_name,
				'Installed'   => 'Yes',
				'Active'      => function_exists( 'is_plugin_active' ) ? ( is_plugin_active( $file ) ? 'Yes' : 'No' ) : 'Unknown',
				'Version'     => self::resolve_component_version( $header_version, $declared_versions[ $key ] ?? null ),
			);
			$rows[ $key ]   = array_replace( $rows[ $key ] ?? array(), $package );
		}
		$this->component_observed = array_values( $rows );
		return $this->component_observed;
	}

	private static function resolve_component_version( mixed $plugin_header_version, ?string $declared_version ): string {
		if ( is_string( $plugin_header_version ) && 1 === preg_match( '/\A[0-9A-Za-z][0-9A-Za-z.+_-]{0,79}\z/D', $plugin_header_version ) ) {
			return $plugin_header_version;
		}

		return $declared_version ?? 'Unknown';
	}

	/** Internal attribution; never export a concrete provider class or this token. */
	public function implementation( string $code ): string {
		$provider = $this->providers->all()[ $code ] ?? null;
		$parts    = array( null === $provider ? 'unavailable' : $provider::class );
		if ( null !== $provider ) {
			$file = ( new \ReflectionClass( $provider ) )->getFileName();
			if ( is_string( $file ) && is_file( $file ) ) {
				$parts[] = $file;
				$parts[] = (string) filemtime( $file );
				$parts[] = (string) filesize( $file );
			}
		}
		return hash( 'sha256', implode( '|', $parts ) );
	}

	public static function version( mixed $value ): string {
		return is_string( $value ) && preg_match( '/\A(?-i:v)?[0-9]+(?:\.[0-9]+)*(?:-(?:alpha|beta|rc|dev)(?:[.-][0-9]+)?)?\z/iD', $value ) === 1 && strlen( $value ) <= 80 ? $value : 'Unknown';
	}
}
