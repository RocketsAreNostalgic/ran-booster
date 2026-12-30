<?php
/**
 * WordPress native release target registration and update-mutation fencing.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\WordPress;

use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageInstalledAction;
use RAN\Deployment\PackageMutationGuard;
use RAN\Logging\BoosterLogger;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\Runtime\RuntimeSupport;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use Throwable;

/**
 * Registers release-owned packages with the shared native updater.
 *
 * One malformed target is isolated from every other target.
 */
final class ManagedReleaseTargetRegistrar {

	/** Closed mapping from `rocketsarenostalgic/wp-release-updater` check rejection codes to Core preflight reason codes. */
	private const array UPDATER_REJECTION_MAP = array(
		'release_draft'              => 'invalid_release',
		'asset_metadata_invalid'     => 'invalid_release',
		'tag_not_version'            => 'release_version_invalid',
		'tag_mismatch'               => 'invalid_release',
		'prerelease_not_allowed'     => 'release_incompatible',
		'no_package_zip'             => 'package_asset_missing',
		'asset_not_uploaded'         => 'package_asset_missing',
		'multiple_package_zips'      => 'package_asset_ambiguous',
		'digest_missing'             => 'digest_missing',
		'download_digest_mismatch'   => 'download_digest_mismatch',
		'asset_too_large'            => 'package_archive_too_large',
		'archive_size_limit'         => 'package_archive_too_large',
		'download_size_mismatch'     => 'package_archive_size_invalid',
		'archive_unreadable'         => 'package_archive_unreadable',
		'archive_encrypted'          => 'package_archive_unreadable',
		'archive_entry_limit'        => 'package_archive_entry_limit',
		'archive_path_unsafe'        => 'package_archive_path_unsafe',
		'archive_path_duplicate'     => 'package_archive_path_duplicate',
		'archive_root_mismatch'      => 'package_archive_root_invalid',
		'archive_root_not_single'    => 'package_archive_root_invalid',
		'no_package_header'          => 'package_header_missing',
		'header_name_missing'        => 'package_header_missing',
		'header_version_missing'     => 'package_header_missing',
		'package_type_mismatch'      => 'package_type_mismatch',
		'header_plugin_ambiguous'    => 'package_header_ambiguous',
		'header_duplicate'           => 'package_header_ambiguous',
		'header_invalid'             => 'package_header_invalid',
		'header_update_uri_missing'  => 'package_update_uri_missing',
		'header_update_uri_mismatch' => 'package_update_uri_invalid',
		'header_version_mismatch'    => 'release_version_mismatch',
		'header_requires_php_unmet'  => 'archive_php_requirement_incompatible',
		'header_requires_wp_unmet'   => 'archive_wordpress_requirement_incompatible',
	);

	/** Closed `ReleaseFailure::FAULT_REASONS` codes (excluding non-failure `not_modified`) persisted secret-free on failed release checks. */
	public const array CHECK_FAULT_REASONS = array(
		'http_timeout',
		'dns_failed',
		'tls_failed',
		'blocked_by_site',
		'transport_other',
		'redirect_blocked',
		'signed_url_expired',
		'http_401',
		'http_403',
		'http_404',
		'http_422',
		'http_5xx',
		'rate_limited',
		'rate_limited_secondary',
		'plan_feature_unavailable',
		'repository_identity_changed',
		'response_invalid',
		'response_too_large',
		'credential_missing',
		'credential_resolver_failed',
		'credential_format_invalid',
		'runtime_unavailable',
		'operation_failed',
		'search_exhausted',
		'temp_unwritable',
	);

	/** Closed NativePackageUpdater refusal codes recorded as rejected rather than failed or unconfirmed. */
	private const array NATIVE_REFUSAL_CODES = array( 'target_is_working_copy', 'policy_blocked', 'binding_fence_lost', 'maintenance_active' );

	/** @var array<string, RepositoryReleaseNativeTarget> */
	private array $targets = array();

	/** @var array<string, array<string, int|string>> */
	private array $registered_authorities = array();

	/** @var array<string, string> */
	private array $failures = array();

	private bool $registered                             = false;
	private bool $targets_registered                     = false;
	private bool $self_update_executed                   = false;
	private bool $post_self_update_inventory_unavailable = false;
	private ?string $core_self_update_plugin_identifier  = null;
	private RepositorySourceGuard $source_guard;
	/** @var (\Closure(): void)|null Request-local callback notifying Core wiring when self-update latches. */
	private ?\Closure $on_self_update = null;

	/** @var array<string, true> Managed package keys snapshotted before Booster replaces itself on disk. */
	private array $post_self_update_managed_keys = array();

	/** @var array<string, array{authority: array<string, int|string>, automatic: bool, fenced: bool, lock: ?string, restore: bool, target: array{type: 'plugin'|'theme', identifier: string}, previous: ?string, offer: array{}|array{string, string}, offered_version: string, initial_failure_code: string, upgrader: object, native_owner?:string, switch_upgrader?:object}> */
	private array $native_updates = array();

	/** @var array<string, int> */
	private array $activity_checks = array();

	/** @var array<string, array{type: string, identity: string, token: string, context: string}> Captured Activity context by observed check id. */
	private array $check_contexts = array();

	/** @var array<string, string> Target key by observed check id. */
	private array $check_targets = array();

	/** @var array<string, true> Targets whose check in this request was started by a person. */
	private array $manual_checks = array();

	/** @var array<string, array{status: string, reason: string}> Last observed check result by target key. */
	private array $check_outcomes = array();

	/** @var array<string, array{configuration: ManagedReleaseConfiguration, revision: int, token: string, user: int, installed_version?:string, activity_before: int}> This request's Branch-to-release switch, never stored. */
	private array $switches = array();

	/** @var array<string, int> Count of native update/switch Activity recordings per target key in this request. */
	private array $native_activity_counts = array();

	/** @var array<string, string> Request-local lock token for an admitted Release-to-Branch return, never stored. */
	private array $returning = array();

	/** @var array<string, int> Request-local invalidation counter per package type so out-of-band mutations drop cached offer state immediately. */
	private static array $offer_cache_versions = array();

	/** @var array<string, int> Last observed invalidation counter per package type for this registrar instance. */
	private array $offer_cache_seen = array();

	/** @var array<string, list<Package>> Request-local deployment inventory cache for read-time offer suppression. */
	private array $offer_packages = array();

	/** @var array<string, array{release: bool, authority: array<string, int|string>|null}> Request-local authority snapshot cache for read-time offer suppression. */
	private array $offer_snapshots = array();

	/** @var array<string,callable():bool> Active, request-local consent checks for chosen release installs. */
	private static array $chosen_guards = array();

	/** @var array<string, true|string|array{type: string, identifier: string, source: string, trigger: string, version: ?string, previous_version: ?string, release_tag: ?string}> install_release() in progress (requested version when known), then its completed install, announced only if it reports installed. */
	private static array $exact_installs = array();

	/** @var array<string, \WeakReference<self>> Active registrar per target key for static install_release() fallback recording. */
	private static array $active_registrars = array();

	private ?ManagedReleaseSourceBridge $release_bridge = null;

	/**
	 * @param (callable(): void)|null $on_self_update
	 */
	public function __construct(
		private PluginRepository $plugins,
		private ThemeRepository $themes,
		private ManagedReleaseStore $store,
		private WordPressUpdaterLock $updater_lock,
		private ProviderRegistry $providers,
		?RepositorySourceGuard $source_guard = null,
		private readonly ?string $self_plugin_identifier = null,
		private ?\RAN\Activity\ActivityStore $activity = null,
		private ?DeploymentAttemptRepository $attempts = null,
		?callable $on_self_update = null,
		?ManagedReleaseSourceBridge $release_bridge = null
	) {
		$this->source_guard   = $source_guard ?? new RepositorySourceGuard();
		$this->on_self_update = null === $on_self_update ? null : \Closure::fromCallable( $on_self_update );
		$this->release_bridge = $release_bridge;
	}

	/** Return Core's centralized Protocol 16 release bridge when configured. */
	public function release_bridge(): ?ManagedReleaseSourceBridge {
		return $this->release_bridge;
	}

	public function register(): void {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;
		if ( ! RuntimeSupport::current()->allows_managed_operations() ) {
			return;
		}
		if ( ! self::should_register_targets() ) {
			// Keep mutation-boundary fences active on every request; they perform no database work unless an upgrader runs.
			if ( function_exists( 'add_filter' ) ) {
				add_filter( 'upgrader_pre_download', array( $this, 'authorize_native_download' ), PHP_INT_MIN, 4 );
				add_filter( 'upgrader_pre_install', array( $this, 'fence_native_mutation' ), 1, 2 );
				add_action( 'upgrader_process_complete', array( $this, 'complete_native_mutation' ), PHP_INT_MAX, 2 );
				$register_before_offer_filter = function ( mixed $transient ): mixed {
					if ( ! $this->self_update_executed
						&& ! self::is_return_to_branch_post_request()
						&& ! self::is_switch_to_manual_chosen_install_post_request() ) {
						$this->register_targets( false );
					}

					return $transient;
				};
				add_filter( 'site_transient_update_plugins', $register_before_offer_filter, PHP_INT_MIN );
				add_filter( 'site_transient_update_themes', $register_before_offer_filter, PHP_INT_MIN );
				add_filter( 'site_transient_update_plugins', array( $this, 'suppress_unauthorized_plugin_offers' ), PHP_INT_MAX );
				add_filter( 'site_transient_update_themes', array( $this, 'suppress_unauthorized_theme_offers' ), PHP_INT_MAX );
				add_filter( 'auto_update_plugin', array( $this, 'block_working_copy_plugin_auto_update' ), PHP_INT_MAX, 2 );
				add_filter( 'auto_update_theme', array( $this, 'block_working_copy_theme_auto_update' ), PHP_INT_MAX, 2 );
				add_filter(
					'rest_pre_dispatch',
					function ( mixed $result ): mixed {
						if ( ! $this->self_update_executed && self::constant_enabled( 'REST_REQUEST' ) ) {
							$this->register_targets( false );
						}

						return $result;
					},
					PHP_INT_MIN
				);
			}
			if ( function_exists( 'add_action' ) ) {
				add_action(
					'rest_api_init',
					function (): void {
						if ( ! $this->self_update_executed && self::constant_enabled( 'REST_REQUEST' ) ) {
							$this->register_targets( false );
						}
					},
					1,
					0
				);
			}

			return;
		}
		$this->register_targets( true );
	}

	private function register_targets( bool $attach_deferred_hooks ): void {
		if ( $this->targets_registered ) {
			return;
		}
		$this->targets_registered = true;
		if ( function_exists( 'add_filter' ) ) {
			add_action( 'ran_wp_release_updater_check_started_v1', array( $this, 'activity_check_started' ), 1 );
			add_action( 'ran_wp_release_updater_check_completed_v1', array( $this, 'activity_check_completed' ), 1, 1 );
			// WordPress's own check announces its outcomes once its final save is written; every save it starts is
			// seen first, written or not. WordPress fires nothing after it decides an unchanged value needs no write, so
			// those wait for the next announcement or the request's end, after Booster's own shutdown work at
			// PHP_INT_MAX - 1 so a listener's exception cannot skip it.
			foreach ( array( 'update_plugins', 'update_themes' ) as $transient ) {
				add_filter(
					"pre_set_site_transient_{$transient}",
					function ( mixed $value ) use ( $transient ): mixed {
						if ( $this->self_update_executed ) {
							return $value;
						}
						\RAN\Activity\ActivityStore::update_checks_saving( $transient );
						return $value;
					}
				);
				add_action(
					"set_site_transient_{$transient}",
					function () use ( $transient ): void {
						if ( $this->self_update_executed ) {
							return;
						}
						$this->invalidate_offer_cache( 'update_plugins' === $transient ? 'plugin' : 'theme' );
						self::announce_update_checks( $transient );
					},
					PHP_INT_MAX,
					0
				);
			}
			add_action( 'shutdown', array( \RAN\Activity\ActivityStore::class, 'announce_at_shutdown' ), PHP_INT_MAX, 0 );
			if ( $attach_deferred_hooks ) {
				add_filter( 'upgrader_pre_download', array( $this, 'authorize_native_download' ), PHP_INT_MIN, 4 );
				add_filter( 'upgrader_pre_install', array( $this, 'fence_native_mutation' ), 1, 2 );
				add_filter( 'site_transient_update_plugins', array( $this, 'suppress_unauthorized_plugin_offers' ), PHP_INT_MAX );
				add_filter( 'site_transient_update_themes', array( $this, 'suppress_unauthorized_theme_offers' ), PHP_INT_MAX );
				add_filter( 'auto_update_plugin', array( $this, 'block_working_copy_plugin_auto_update' ), PHP_INT_MAX, 2 );
				add_filter( 'auto_update_theme', array( $this, 'block_working_copy_theme_auto_update' ), PHP_INT_MAX, 2 );
				add_action( 'upgrader_process_complete', array( $this, 'complete_native_mutation' ), PHP_INT_MAX, 2 );
			}
		}

		try {
			$plugins = $this->plugins->all_deployment_plugins( PackageSource::RELEASE_ASSET );
		} catch ( Throwable $exception ) {
			$this->failures[ self::key( 'plugin', '*' ) ] = 'repository_read_failed';
			BoosterLogger::log_exception(
				'managed release repository read unavailable',
				$exception,
				array(
					'source' => 'plugin',
					'step'   => 'managed_release_target_registration',
				)
			);
			$plugins = array();
		}
		try {
			$themes = $this->themes->all_deployment_themes( PackageSource::RELEASE_ASSET );
		} catch ( Throwable $exception ) {
			$this->failures[ self::key( 'theme', '*' ) ] = 'repository_read_failed';
			BoosterLogger::log_exception(
				'managed release repository read unavailable',
				$exception,
				array(
					'source' => 'theme',
					'step'   => 'managed_release_target_registration',
				)
			);
			$themes = array();
		}
		$conflicts = $this->release_repository_conflicts( $plugins, $themes );
		$this->register_packages( 'plugin', $plugins, $conflicts );
		$this->register_packages( 'theme', $themes, $conflicts );
	}

	private static function should_register_targets(): bool {
		if ( self::is_return_to_branch_post_request() || self::is_switch_to_manual_chosen_install_post_request() ) {
			return false;
		}
		if ( ! function_exists( 'is_admin' ) ) {
			return true;
		}

		return is_admin()
			|| ( function_exists( 'wp_doing_cron' ) ? wp_doing_cron() : self::constant_enabled( 'DOING_CRON' ) )
			|| ( function_exists( 'wp_doing_ajax' ) ? wp_doing_ajax() : self::constant_enabled( 'DOING_AJAX' ) )
			|| self::constant_enabled( 'WP_CLI' )
			|| self::constant_enabled( 'XMLRPC_REQUEST' )
			|| self::constant_enabled( 'REST_REQUEST' )
			|| self::constant_enabled( 'ALTERNATE_WP_CRON' );
	}

	private static function is_return_to_branch_post_request(): bool {
		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			return false;
		}
		$script = basename( str_replace( '\\', '/', (string) ( $_SERVER['SCRIPT_NAME'] ?? '' ) ) );
		if ( 'admin-post.php' !== ( $GLOBALS['pagenow'] ?? null ) && 'admin-post.php' !== $script ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- Read-only request routing before the handler verifies capability and nonce; mutation fences remain active.
		$action = $_POST['action'] ?? $_GET['action'] ?? null;

		return is_string( $action ) && 'ran_booster_release_return_to_branch' === $action;
	}

	private static function is_switch_to_manual_chosen_install_post_request(): bool {
		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			return false;
		}
		$script = basename( str_replace( '\\', '/', (string) ( $_SERVER['SCRIPT_NAME'] ?? '' ) ) );
		if ( 'admin-post.php' !== ( $GLOBALS['pagenow'] ?? null ) && 'admin-post.php' !== $script ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.NonceVerification.Missing -- Read-only request routing before the handler verifies capability and nonce; mutation fences remain active.
		$action = $_POST['action'] ?? $_GET['action'] ?? null;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only request routing before the handler verifies capability and nonce.
		$switch = $_POST['switch_to_manual'] ?? null;

		return is_string( $action ) && 'ran_booster_release_install_chosen' === $action && '1' === $switch;
	}

	private static function constant_enabled( string $name ): bool {
		return defined( $name ) && (bool) constant( $name );
	}

	public function reserve_core_self_update_target( string $installed_identifier ): void {
		$identity = self::target_identity( 'plugin', $installed_identifier );
		if ( '' !== $identity ) {
			$this->core_self_update_plugin_identifier = $identity;
		}
	}

	public function has_reserved_core_self_update_target( string $package_type, string $installed_identifier ): bool {
		return 'plugin' === $package_type
			&& null !== $this->core_self_update_plugin_identifier
			&& hash_equals( $this->core_self_update_plugin_identifier, self::target_identity( 'plugin', $installed_identifier ) );
	}

	/**
	 * @param array{artifact_identity:string,artifact_sha256:string,installed_version:string}|null $confirmation
	 * @param (callable():bool)|null $chosen_guard Rechecks operator consent and policy before download and under the install lock.
	 */
	public static function install_release( string $type, string $identifier, string $release_identity, string $tag, bool $allow_older, string $version, ?array $confirmation = null, ?callable $chosen_guard = null ): string {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$key       = self::key( $type, $identifier );
		$registrar = ( self::$active_registrars[ $key ] ?? null )?->get();
		if ( ! ( $registrar instanceof self ) || ! isset( $registrar->registered_authorities[ $key ] ) ) {
			$registrar = null;
		}
		if ( isset( self::$chosen_guards[ $key ] ) ) {
			$registrar?->record_pre_upgrader_install_outcome( $type, $identifier, isset( $registrar->switches[ $key ] ), 'refused', null, $version );
			return 'refused';
		}
		$before_activity = $registrar?->native_activity_counts[ $key ] ?? 0;
		$is_switch       = null !== $registrar && isset( $registrar->switches[ $key ] );
		if ( null !== $chosen_guard ) {
			self::$chosen_guards[ $key ] = $chosen_guard;
		}
		self::$exact_installs[ $key ] = '' !== $version ? $version : true;
		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The shared release updater owns this documented exact-install filter.
			$report = apply_filters( 'ran_wp_release_updater_install_exact_release_v1', null, $type, $identifier, $release_identity, $tag, $version, $allow_older, $confirmation );
		} finally {
			unset( self::$chosen_guards[ $key ] );
			$installed = self::take_exact_install( $key );
		}
		$outcome = self::exact_install_outcome( $report );
		// The completed install released its updater lock; announce it only when the updater also reports it installed.
		if ( 'installed' === $outcome && null !== $installed ) {
			PackageInstalledAction::announce( ...array( 'release_tag' => $tag ) + $installed );
		} elseif ( 'installed' !== $outcome
			&& null !== $registrar
			&& ! isset( $registrar->native_updates[ $key ] )
			&& ( $registrar->native_activity_counts[ $key ] ?? 0 ) === $before_activity ) {
			$report_code = is_array( $report ) && is_string( $report['code'] ?? null ) ? $report['code'] : null;
			$registrar->record_pre_upgrader_install_outcome( $type, $identifier, $is_switch, $outcome, $report_code, $version );
		}

		return $outcome;
	}

	/** @return array{type: string, identifier: string, source: string, trigger: string, version: ?string, previous_version: ?string, release_tag: ?string}|null The install that completed while the filter ran, if any. */
	private static function take_exact_install( string $key ): ?array {
		$installed = self::$exact_installs[ $key ] ?? null;
		unset( self::$exact_installs[ $key ] );

		return is_array( $installed ) ? $installed : null;
	}

	private static function exact_install_outcome( mixed $report ): string {
		if ( ! is_array( $report ) || ! is_string( $report['code'] ?? null ) ) {
			return 'unsupported';
		}
		if ( 'installed' === ( $report['status'] ?? null ) && 'update_completed' === $report['code'] ) {
			$finalization = $report['finalization'] ?? null;

			return false === ( $report['finalization_pending'] ?? null )
				&& is_array( $finalization )
				&& 'completed' === ( $finalization['commit'] ?? null )
				&& 'completed' === ( $finalization['host_completion'] ?? null ) ? 'installed' : 'uncertain';
		}
		if ( true === ( $report['finalization_pending'] ?? null )
			|| in_array( $report['code'], array( 'host_completion_failed', 'install_commit_failed', 'lease_release_failed', 'cleanup_failed', 'archive_cleanup_failed', 'backup_restore_pending', 'unexpected_failure', 'unverified_install_result' ), true ) ) {
			return 'uncertain';
		}
		if ( 'failed' === ( $report['status'] ?? null ) ) {
			if ( 'confirmation_changed' === $report['code'] ) {
				$finalization = $report['finalization'] ?? null;
				return false === ( $report['finalization_pending'] ?? null ) && is_array( $finalization )
					&& 'not_attempted' === ( $finalization['commit'] ?? null ) && 'clean' === ( $finalization['archive_cleanup'] ?? null )
					&& in_array( $finalization['host_completion'] ?? null, array( 'completed', 'not_applicable' ), true )
					&& in_array( $finalization['lease'] ?? null, array( 'released', 'not_held' ), true ) ? 'confirmation_changed' : 'uncertain';
			}
			return 'failed';
		}

		if ( 'refused' !== ( $report['status'] ?? null ) || false !== ( $report['finalization_pending'] ?? null ) ) {
			return 'unsupported';
		}

		// The updater reports refusal only when WordPress has not started its upgrader.
		return match ( $report['code'] ) {
			'confirmation_changed', 'release_older', 'candidate_descriptor_mismatch', 'policy_disabled', 'policy_forced_off', 'maintenance_active' => $report['code'],
			default => 'refused',
		};
	}

	/**
	 * Admit one Branch package's switch to releases for this request only. Its source changes when
	 * the native install completes, in the transaction that ends the install's custody.
	 */
	public function admit_switch( string $type, Package $package, ManagedReleaseConfiguration $configuration, int $user_id, string $installed_version = '' ): bool {
		if ( $this->self_update_executed ) {
			return false;
		}
		$identifier = (string) $package->get_identifier();
		$key        = self::key( $type, $identifier );
		$token      = \RAN\AdoptionIdentity::of( $package );
		if ( PackageSource::BRANCH !== $package->get_source()
			|| null === $token
			|| null !== $package->get_subdirectory()
			|| isset( $this->targets[ $key ] )
			|| $this->has_reserved_core_self_update_target( $type, $identifier ) ) {
			$this->refuse_switch_pre_handoff( $type, $identifier, (string) ( $package->get_provider_code() ?? '' ), 'release_switch_ineligible' );
			return false;
		}
		try {
			if ( $this->attempts?->has_unresolved_target_attempt( $type, $identifier, directory_scope: true ) ) {
				$this->refuse_switch_pre_handoff( $type, $identifier, (string) ( $package->get_provider_code() ?? '' ), 'unresolved_attempt' );
				return false;
			}
			$this->switches[ $key ] = array(
				'configuration'     => $configuration,
				'revision'          => $package->get_source_revision(),
				'token'             => $token,
				'user'              => $user_id,
				'installed_version' => $installed_version,
				'activity_before'   => $this->native_activity_counts[ $key ] ?? 0,
			);
			$this->targets[ $key ]  = $this->register_package( $type, $package, $configuration );
			$this->invalidate_offer_cache( $type, $identifier );
			if ( $this->native_target_is_active( $type, $identifier ) ) {
				return true;
			}
			unset( $this->switches[ $key ] );
			$this->invalidate_offer_cache( $type, $identifier );
			$this->refuse_switch_pre_handoff( $type, $identifier, (string) ( $package->get_provider_code() ?? '' ), 'target_inactive' );
		} catch ( Throwable $failure ) {
			unset( $this->switches[ $key ], $this->targets[ $key ], $this->registered_authorities[ $key ] );
			$this->invalidate_offer_cache( $type, $identifier );
			BoosterLogger::log_provider_failure(
				'release switch pre-handoff failed',
				$failure,
				$this->native_log_context( $type, $identifier, (string) ( $package->get_provider_code() ?? '' ), 'release_switch', 'admit_switch', 'release_switch_refused' )
			);
			$this->record_native_activity( 'package.switch', $type, $identifier, array( 'provider' => (string) ( $package->get_provider_code() ?? '' ) ), 'rejected', 'release_switch_refused' );
		}

		return false;
	}

	/** The target stays registered, so a later download in this request is refused. */
	public function withdraw_switch( string $type, string $identifier ): void {
		$key    = self::key( $type, $identifier );
		$switch = $this->switches[ $key ] ?? null;
		unset( $this->switches[ $key ] );
		$this->invalidate_offer_cache( $type, $identifier );
		if ( null !== $switch
			&& ! isset( $this->native_updates[ $key ] )
			&& ( $this->native_activity_counts[ $key ] ?? 0 ) === $switch['activity_before'] ) {
			$authority = $this->registered_authorities[ $key ] ?? null;
			$provider  = is_string( $authority['provider'] ?? null ) ? $authority['provider'] : null;
			BoosterLogger::log(
				'release switch withdrawn before installation',
				$this->native_log_context( $type, $identifier, $provider, 'release_switch', 'withdraw_switch', 'release_switch_refused' )
			);
			$this->record_native_activity( 'package.switch', $type, $identifier, $authority, 'rejected', 'release_switch_refused' );
		}
	}

	/** Register one already-release-managed package after its policy was saved to Manual in this request. */
	public function register_manual_target( string $type, string $identifier ): bool {
		if ( $this->self_update_executed || ! in_array( $type, array( 'plugin', 'theme' ), true ) || '' === $identifier ) {
			return false;
		}
		$key = self::key( $type, $identifier );
		if ( isset( $this->targets[ $key ] ) ) {
			return DeploymentPolicy::MANUAL->value === ( $this->registered_authorities[ $key ]['deployment_policy'] ?? null )
				&& $this->native_target_is_active( $type, $identifier );
		}
		try {
			$package = 'plugin' === $type
				? $this->plugins->booster_plugin_from_file( $identifier )
				: $this->themes->booster_theme_from_stylesheet( $identifier );
			if ( PackageSource::RELEASE_ASSET !== $package->get_source()
				|| DeploymentPolicy::MANUAL !== $package->get_deployment_policy()
				|| null !== $package->get_subdirectory()
				|| $this->has_reserved_core_self_update_target( $type, $identifier ) ) {
				return false;
			}
			$assessment = $this->source_guard->assess(
				(string) $package->get_provider_code(),
				(string) $package->get_provider_repository_id(),
				'plugin' === $type ? 1 : 2,
				$identifier,
				PackageSource::RELEASE_ASSET
			);
			if ( ! $assessment['allowed'] ) {
				return false;
			}
			$this->targets[ $key ] = $this->register_package( $type, $package );
			$this->invalidate_offer_cache( $type, $identifier );
			if ( $this->native_target_is_active( $type, $identifier ) ) {
				return true;
			}
			unset( $this->targets[ $key ], $this->registered_authorities[ $key ] );
		} catch ( Throwable ) {
			unset( $this->targets[ $key ], $this->registered_authorities[ $key ] );
			$this->invalidate_offer_cache( $type, $identifier );
		}

		return false;
	}

	/** Report whether the target currently owns an unresolved branch deployment attempt. */
	public function has_unresolved_attempt( string $type, string $identifier ): bool {
		return true === $this->attempts?->has_unresolved_target_attempt( $type, $identifier, directory_scope: true );
	}

	/**
	 * Admit one Release-to-Branch return for this request only, bound to the exact held updater lock token.
	 * Fails closed if a native release target is already registered for that target in this request.
	 */
	public function admit_return_to_branch( string $type, string $identifier, string $lock_token ): bool {
		if ( $this->self_update_executed || ! in_array( $type, array( 'plugin', 'theme' ), true ) || '' === $identifier || '' === $lock_token ) {
			return false;
		}
		$key = self::key( $type, $identifier );
		if ( isset( $this->targets[ $key ] ) || isset( $this->switches[ $key ] ) || isset( $this->returning[ $key ] ) ) {
			return false;
		}
		try {
			$current = $this->updater_lock->current_token();
		} catch ( Throwable ) {
			return false;
		}
		if ( null === $current || ! hash_equals( $lock_token, $current ) ) {
			return false;
		}
		$this->returning[ $key ] = $lock_token;
		$this->invalidate_offer_cache( $type, $identifier );

		return true;
	}

	/** Remove request-local Release-to-Branch return admission. */
	public function withdraw_return_to_branch( string $type, string $identifier ): void {
		unset( $this->returning[ self::key( $type, $identifier ) ] );
		$this->invalidate_offer_cache( $type, $identifier );
	}

	private function is_admitted_return_to_branch( string $key ): bool {
		$returning_token = $this->returning[ $key ] ?? null;
		if ( null === $returning_token || isset( $this->targets[ $key ] ) ) {
			return false;
		}
		try {
			$current = $this->updater_lock->current_token();
		} catch ( Throwable ) {
			return false;
		}

		return null !== $current && hash_equals( $returning_token, $current );
	}

	public function suppress_unauthorized_plugin_offers( mixed $transient ): mixed {
		return $this->suppress_unauthorized_offers( 'plugin', $transient );
	}

	public function suppress_unauthorized_theme_offers( mixed $transient ): mixed {
		return $this->suppress_unauthorized_offers( 'theme', $transient );
	}

	/**
	 * Snapshot live Core authority before the updater performs remote work.
	 *
	 * @param array<string, mixed> $hook_extra
	 */
	public function authorize_native_download(
		mixed $reply,
		string $package,
		object $upgrader,
		array $hook_extra
	): mixed {
		unset( $package );
		$bulk               = true === ( $upgrader->bulk ?? false );
		$single_target_bulk = $bulk
			&& 1 === ( $upgrader->update_count ?? null )
			&& 1 === ( $upgrader->update_current ?? null );
		$multi_target_bulk  = $bulk
			&& is_int( $upgrader->update_count ?? null )
			&& $upgrader->update_count > 1;
		$target             = $this->native_target( $hook_extra, $bulk );
		if ( null === $target ) {
			return $reply;
		}
		$key = self::key( $target['type'], $target['identifier'] );
		if ( $this->self_update_executed ) {
			return $this->post_self_update_guard( $reply, $target, $key, $multi_target_bulk );
		}
		if ( $this->is_self_plugin_target( $target ) && ! $this->has_native_target_state( $key ) ) {
			return $reply;
		}
		if ( $reply instanceof \WP_Error ) {
			if ( ! isset( $this->native_updates[ $key ]['switch_upgrader'] ) ) {
				unset( $this->native_updates[ $key ] );
			}

			return $reply;
		}
		// WordPressCorePackageExecutor updates plugins via count-one Plugin_Upgrader::bulk_upgrade().
		if ( ( ! $bulk || ( $single_target_bulk && 'plugin' === $target['type'] ) ) && $this->is_admitted_return_to_branch( $key ) ) {
			return $reply;
		}
		$known_authority = $this->registered_authorities[ $key ] ?? null;
		$is_switch       = isset( $this->switches[ $key ] );
		try {
			$snapshot = $this->native_authority_snapshot( $target['type'], $target['identifier'] );
		} catch ( PluginNotFound | ThemeNotFound ) {
			return isset( $this->registered_authorities[ $key ] ) || isset( $this->targets[ $key ] )
				? $this->refuse_native_update( $target, $known_authority, $is_switch, 'authorize_native_download', 'authority_changed' )
				: $reply;
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'native release download authority snapshot failed',
				$failure,
				$this->native_log_context( $target['type'], $target['identifier'], is_string( $known_authority['provider'] ?? null ) ? $known_authority['provider'] : null, $target['type'], 'authorize_native_download', 'authority_changed' )
			);
			return $this->refuse_native_update( $target, $known_authority, $is_switch, 'authorize_native_download', 'authority_changed', log: false );
		}
		if ( ! $snapshot['release'] ) {
			return $this->has_native_target_state( $key )
				? $this->refuse_native_update( $target, $known_authority, $is_switch, 'authorize_native_download', 'authority_changed' )
				: $reply;
		}
		$authority = $snapshot['authority'];
		if ( null === $authority
			|| ! $this->native_target_is_active( $target['type'], $target['identifier'] )
			|| ( $this->registered_authorities[ $key ] ?? null ) !== $authority ) {
			return $this->refuse_native_update( $target, $authority ?? $known_authority, $is_switch, 'authorize_native_download', 'authority_changed' );
		}
		try {
			PackageMutationGuard::assert_filesystem_mutation_allowed();
			$guard = self::$chosen_guards[ $key ] ?? null;
			if ( null !== $guard && ! $guard() ) {
				throw new \RuntimeException( 'The chosen release permission changed.' );
			}
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception(
				'native release download guard failed',
				$failure,
				$this->native_log_context( $target['type'], $target['identifier'], is_string( $authority['provider'] ?? null ) ? $authority['provider'] : null, $target['type'], 'authorize_native_download', 'authority_changed' )
			);
			return $this->refuse_native_update( $target, $authority, $is_switch, 'authorize_native_download', 'authority_changed', log: false );
		}
		if ( $bulk && ! $single_target_bulk ) {
			return $this->refuse_native_update(
				$target,
				$authority,
				$is_switch,
				'authorize_native_download',
				'unsupported_context',
				message: $multi_target_bulk ? self::multi_target_bulk_refusal_message() : null
			);
		}
		$automatic = isset( $upgrader->skin )
			&& is_object( $upgrader->skin )
			&& 'Automatic_Upgrader_Skin' === get_class( $upgrader->skin );
		if ( $automatic && ( ! function_exists( 'doing_action' ) || ! doing_action( 'wp_maybe_auto_update' ) ) ) {
			return $this->refuse_native_update( $target, $authority, false, 'authorize_native_download', 'unsupported_context' );
		}
		$outer_lock = null;
		$switch     = ! $automatic && $is_switch;
		if ( $automatic ) {
			try {
				$outer_lock = $this->updater_lock->current_token();
			} catch ( Throwable $failure ) {
				BoosterLogger::log_exception(
					'native release automatic lock check failed',
					$failure,
					$this->native_log_context( $target['type'], $target['identifier'], is_string( $authority['provider'] ?? null ) ? $authority['provider'] : null, $target['type'], 'authorize_native_download', 'unsupported_context' )
				);
				$outer_lock = null;
			}
			if ( null === $outer_lock ) {
				return $this->refuse_native_update( $target, $authority, false, 'authorize_native_download', 'unsupported_context' );
			}
		} elseif ( $switch ) {
			if ( isset( $this->native_updates[ $key ] ) ) {
				return $this->refuse_native_update( $target, $authority, true, 'authorize_native_download', 'unsupported_context' );
			}
			// WordPress clears the shared upgrades directory before pre-install runs.
			try {
				$outer_lock = $this->updater_lock->acquire( 'release_switch' );
			} catch ( Throwable $failure ) {
				BoosterLogger::log_exception(
					'native release switch lock acquisition failed',
					$failure,
					$this->native_log_context( $target['type'], $target['identifier'], is_string( $authority['provider'] ?? null ) ? $authority['provider'] : null, 'release_switch', 'authorize_native_download', 'authority_changed' )
				);
				return $this->refuse_native_update( $target, $authority, true, 'authorize_native_download', 'authority_changed', log: false );
			}
		}
		$offer                        = $this->status( $target['type'], $target['identifier'] );
		$previous                     = $this->installed_version( $target['type'], $target['identifier'] );
		$this->native_updates[ $key ] = array(
			'authority'            => $authority,
			'automatic'            => $automatic,
			'fenced'               => false,
			'lock'                 => $outer_lock,
			'restore'              => ! empty( $hook_extra['temp_backup'] ),
			'target'               => $target,
			'previous'             => $previous,
			'offer'                => null === $offer ? array() : array( $offer->candidate_package_header_version, $offer->candidate_release_tag ),
			'offered_version'      => $this->resolve_offered_version( $target['type'], $target['identifier'], $offer, $previous ),
			'initial_failure_code' => $offer->failure_code ?? '',
			'upgrader'             => $upgrader,
		);
		if ( $switch ) {
			$this->native_updates[ $key ]['switch_upgrader'] = $upgrader;
		}
		if ( function_exists( 'add_action' ) ) {
			add_action(
				'shutdown',
				function () use ( $key, $upgrader ): void {
					if ( ( $this->native_updates[ $key ]['upgrader'] ?? null ) === $upgrader ) {
						$this->complete_pending_native_mutation( $upgrader, $key, true );
					}
				},
				PHP_INT_MAX - 1,
				0
			);
		}

		$this->invalidate_offer_cache( $target['type'], $target['identifier'] );
		BoosterLogger::log(
			'native release download authorized',
			$this->native_log_context(
				$target['type'],
				$target['identifier'],
				is_string( $authority['provider'] ?? null ) ? $authority['provider'] : null,
				$switch ? 'release_switch' : 'native_release_update',
				'authorize_native_download',
				$switch ? 'switch_authorized' : ( $automatic ? 'automatic_authorized' : 'manual_authorized' )
			)
		);

		return $reply;
	}

	/**
	 * Fence the exact single target before WordPress mutates its installation.
	 *
	 * @param array<string, mixed> $hook_extra
	 */
	public function fence_native_mutation( mixed $reply, array $hook_extra ): mixed {
		$target = $this->native_target( $hook_extra, true );
		if ( null === $target ) {
			return $reply;
		}
		$key = self::key( $target['type'], $target['identifier'] );
		if ( $this->self_update_executed ) {
			return $this->post_self_update_guard( $reply, $target, $key );
		}
		if ( $this->is_self_plugin_target( $target ) && ! $this->has_native_target_state( $key ) ) {
			if ( ! ( $reply instanceof \WP_Error ) ) {
				$this->latch_self_update();
			}

			return $reply;
		}
		$pending    = $this->native_updates[ $key ] ?? null;
		$lock       = $this->updater_lock;
		$lock_token = null;
		if ( $reply instanceof \WP_Error ) {
			if ( ! isset( $pending['switch_upgrader'] ) ) {
				unset( $this->native_updates[ $key ] );
			}

			return $reply;
		}
		if ( $this->is_admitted_return_to_branch( $key ) ) {
			return $reply;
		}
		$known_authority = $pending['authority'] ?? $this->registered_authorities[ $key ] ?? null;
		$is_switch       = isset( $pending['switch_upgrader'] ) || isset( $this->switches[ $key ] );
		if ( null === $pending ) {
			try {
				$snapshot = $this->native_authority_snapshot( $target['type'], $target['identifier'] );
			} catch ( PluginNotFound | ThemeNotFound ) {
				return isset( $this->registered_authorities[ $key ] ) || isset( $this->targets[ $key ] )
					? $this->refuse_native_update( $target, $known_authority, $is_switch, 'fence_native_mutation', 'authority_changed' )
					: $reply;
			} catch ( Throwable $failure ) {
				BoosterLogger::log_exception(
					'native release mutation authority snapshot failed',
					$failure,
					$this->native_log_context( $target['type'], $target['identifier'], is_string( $known_authority['provider'] ?? null ) ? $known_authority['provider'] : null, $target['type'], 'fence_native_mutation', 'authority_changed' )
				);
				return $this->refuse_native_update( $target, $known_authority, $is_switch, 'fence_native_mutation', 'authority_changed', log: false );
			}
			if ( ! $snapshot['release'] && ! $this->has_native_target_state( $key ) ) {
				return $reply;
			}

			return $this->refuse_native_update( $target, $snapshot['authority'] ?? $known_authority, $is_switch, 'fence_native_mutation', 'authority_changed' );
		}
		try {
			PackageMutationGuard::assert_filesystem_mutation_allowed();
			if ( $pending['automatic'] ) {
				if ( ! function_exists( 'doing_action' )
					|| ! doing_action( 'wp_maybe_auto_update' )
					|| null === $pending['lock']
					|| ! hash_equals( $pending['lock'], (string) $lock->current_token() ) ) {
					throw new \RuntimeException( 'The WordPress automatic updater lock is unavailable.' );
				}
			} elseif ( isset( $pending['switch_upgrader'] ) ) {
				if ( null === $pending['lock'] || $pending['lock'] !== $lock->current_token() ) {
					throw new \RuntimeException( 'The release switch no longer owns the updater lock.' );
				}
				// Re-read the header from disk under the updater lock before WordPress can replace files.
				$switch = $this->switches[ $key ] ?? null;
				if ( '' !== ( $switch['installed_version'] ?? '' ) ) {
					$path = $this->metadata_path( $target['type'], $switch['configuration'], $target['identifier'] );
					if ( ! is_readable( $path ) || get_file_data( $path, array( 'Version' => 'Version' ) )['Version'] !== $switch['installed_version'] ) {
						throw new \RuntimeException( 'The installed version changed after confirmation.' );
					}
				}
			} else {
				$lock_token = $lock->acquire( 'native_release_update' );
			}
			$guard = self::$chosen_guards[ $key ] ?? null;
			if ( null !== $guard && ! $guard() ) {
				throw new \RuntimeException( 'The chosen release permission changed.' );
			}
			$snapshot = $this->native_authority_snapshot( $target['type'], $target['identifier'] );
			$current  = $snapshot['authority'];
			if ( ! $snapshot['release']
				|| null === $current
				|| ! $this->native_target_is_active( $target['type'], $target['identifier'] )
				|| $pending['authority'] !== $current ) {
				throw new \RuntimeException( 'The managed release authority changed.' );
			}
			if ( null !== $lock_token ) {
				$this->native_updates[ $key ]['lock'] = $lock_token;
				// The version this install replaces, read again now that no other update can change it.
				$this->native_updates[ $key ]['previous'] = $this->installed_version( $target['type'], $target['identifier'] );
			}
			$this->native_updates[ $key ]['fenced'] = true;
			BoosterLogger::log(
				'native release mutation handoff',
				$this->native_log_context(
					$target['type'],
					$target['identifier'],
					is_string( $pending['authority']['provider'] ?? null ) ? $pending['authority']['provider'] : null,
					$is_switch ? 'release_switch' : 'native_release_update',
					'fence_native_mutation',
					'admitted'
				)
			);

			return $reply;
		} catch ( Throwable $failure ) {
			if ( null !== $lock_token ) {
				try {
					$lock->release( $lock_token );
				// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- A hard-stop-safe stale lock is preferable to hiding the authority failure.
				} catch ( Throwable ) {
					// The exact lock token remains available for stale-lock recovery.
				}
			}
			if ( ! isset( $pending['switch_upgrader'] ) ) {
				unset( $this->native_updates[ $key ] );
			}
			BoosterLogger::log_exception(
				'native release mutation refused',
				$failure,
				$this->native_log_context(
					$target['type'],
					$target['identifier'],
					is_string( $pending['authority']['provider'] ?? null ) ? $pending['authority']['provider'] : null,
					$is_switch ? 'release_switch' : 'native_release_update',
					'fence_native_mutation',
					'authority_changed'
				)
			);

			return $this->refuse_native_update( $target, $pending['authority'], $is_switch, 'fence_native_mutation', 'authority_changed', log: false );
		}
	}

	/** Called only by Core's bound Protocol-16 registrar after private staging verification. */
	public function begin_provider_native_mutation( string $type, string $identity ): string {
		$key     = self::key( $type, $identity );
		$pending = $this->native_updates[ $key ] ?? null;
		if ( null === $pending || null === $pending['lock'] ) {
			throw new \RuntimeException( 'Managed release native lock ownership is unavailable.' );
		}
		if ( isset( $pending['native_owner'] ) ) {
			throw new \RuntimeException( 'Managed release native mutation already has an owner.' );
		}
		if ( $pending['lock'] !== $this->updater_lock->current_token()
			|| ( $pending['automatic'] && ( ! function_exists( 'doing_action' ) || ! doing_action( 'wp_maybe_auto_update' ) ) ) ) {
			throw new \RuntimeException( 'Managed release native authority is unavailable.' );
		}
		$snapshot = $this->native_authority_snapshot( $type, $identity );
		if ( ! $snapshot['release'] || $pending['authority'] !== $snapshot['authority'] || ! $this->native_target_is_active( $type, $identity ) ) {
			throw new \RuntimeException( 'The managed release authority changed after staging.' );
		}
		PackageMutationGuard::assert_filesystem_mutation_allowed();
		if ( isset( $this->switches[ $key ] ) && true === $this->attempts?->has_unresolved_target_attempt( $type, $identity, true ) ) {
			throw new \RuntimeException( 'A deployment attempt still owns the switched package.' );
		}
		// The authority reads above can run foreign code; admit only the lock this update staged.
		if ( $pending['lock'] !== $this->updater_lock->current_token() ) {
			throw new \RuntimeException( 'Managed release native lock ownership changed before mutation.' );
		}
		$owner                                        = bin2hex( random_bytes( 16 ) );
		$this->native_updates[ $key ]['native_owner'] = $owner;

		return $owner;
	}

	/** Private updater completion, never the public WordPress diagnostic event. */
	public function complete_provider_native_mutation( string $owner, string $type, string $identity, string $outcome ): void {
		$key     = self::key( $type, $identity );
		$pending = $this->native_updates[ $key ] ?? null;
		$switch  = $this->switches[ $key ] ?? null;
		if ( null === $pending || ( $pending['native_owner'] ?? null ) !== $owner ) {
			throw new \RuntimeException( 'Managed release native completion owner changed.' );
		}
		if ( ! in_array( $outcome, array( 'verified_success', 'uncertain' ), true ) ) {
			throw new \RuntimeException( 'Managed release native completion outcome is invalid.' );
		}
		$committed = false;
		$refused   = 'verified_success' === $outcome ? 'commit_refused' : 'outcome_uncertain';
		try {
			try {
				// Only a verified install commits the switch; an uncertain outcome leaves the Branch source unchanged.
				if ( null !== $switch && 'verified_success' === $outcome ) {
					$this->store->require_transition_ready();
					if ( ! $this->store->transition(
						$type,
						$identity,
						PackageSource::BRANCH,
						$switch['revision'],
						PackageSource::RELEASE_ASSET,
						$switch['configuration'],
						$switch['user'],
						$switch['token']
					) ) {
						throw new \RuntimeException( 'The release switch source changed before completion.' );
					}
				}
			} catch ( Throwable $failure ) {
				if ( ! $pending['automatic'] && null !== $pending['lock'] ) {
					try {
						$this->updater_lock->release( $pending['lock'] );
					// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Preserve the primary completion failure.
					} catch ( Throwable ) {
						// Exact stale-lock recovery remains available if release also fails.
					}
				}
				throw $failure;
			}
			$committed = 'verified_success' === $outcome;
			if ( ! $pending['automatic'] && null !== $pending['lock'] && ! $this->updater_lock->release( $pending['lock'] ) ) {
				throw new \RuntimeException( 'Managed release native lock release failed.' );
			}
		} finally {
			$status_failure = 'uncertain' === $outcome ? ( $this->status( $type, $identity )->failure_code ?? '' ) : '';
			$refusal        = 'uncertain' === $outcome ? self::classify_native_refusal( $status_failure ) : null;
			$facts          = self::native_activity_facts( $pending['offered_version'], $committed ? null : ( $refusal ?? ( '' !== $status_failure ? $status_failure : null ) ) );
			unset( $this->native_updates[ $key ], $this->switches[ $key ] );
			$this->invalidate_offer_cache( $type, $identity );
			$is_switch = null !== $switch;
			$provider  = is_string( $pending['authority']['provider'] ?? null ) ? $pending['authority']['provider'] : null;

			[ $log_msg, $log_code, $act_status, $act_code ] = match ( true ) {
				$committed && $is_switch        => array( 'release switch completed', 'release_enabled', 'succeeded', 'release_enabled' ),
				$committed                      => array( 'native release update completed', 'update_completed', 'succeeded', 'release_updated' ),
				null !== $refusal && $is_switch => array( 'release switch refused', $refusal, 'rejected', 'release_switch_refused' ),
				null !== $refusal               => array( 'native release update refused', $refusal, 'rejected', 'install_rejected' ),
				$is_switch                      => array( 'release switch completed', $refused, null, 'release_switch.unconfirmed' ),
				default                         => array( 'native release update completed', 'outcome_uncertain', null, 'release_update.unconfirmed' ),
			};
			$context = $this->native_log_context( $type, $identity, $provider, $is_switch ? 'release_switch' : 'native_release_update', 'complete_provider_native_mutation', $log_code );
			BoosterLogger::log( $log_msg, $is_switch ? array( 'event' => 'release_switch' ) + $context : $context );
			$this->record_native_activity( $is_switch ? 'package.switch' : 'package.update', $type, $identity, $pending['authority'], $act_status, $act_code, $facts );
		}
		if ( $committed ) {
			$this->announce_installed( $pending, null !== $switch );
		}
	}

	/** @param array<string, mixed> $hook_extra */
	public function complete_native_mutation( object $upgrader, array $hook_extra ): void {
		if ( $this->self_update_executed ) {
			return;
		}
		$target = $this->native_target( $hook_extra, ( true === ( $hook_extra['bulk'] ?? false ) ) );
		if ( null === $target ) {
			return;
		}
		$this->complete_pending_native_mutation( $upgrader, self::key( $target['type'], $target['identifier'] ) );
	}

	private function complete_pending_native_mutation( object $upgrader, string $key, bool $from_shutdown = false ): void {
		$pending = $this->native_updates[ $key ] ?? null;
		if ( isset( $pending['switch_upgrader'] ) && $pending['switch_upgrader'] !== $upgrader ) {
			return;
		}
		if ( isset( $pending['native_owner'] ) ) {
			// The updater's private finalization owns completion and exact lock release for every provider.
			return;
		}
		unset( $this->native_updates[ $key ] );
		if ( null === $pending ) {
			return;
		}
		$this->invalidate_offer_cache( $pending['target']['type'], $pending['target']['identifier'] );
		$failed     = ! $pending['fenced']
			|| ! is_array( $upgrader->result ?? null )
			|| ( $upgrader->skin->result ?? null ) instanceof \WP_Error
			|| self::upgrader_skin_has_errors( $upgrader );
		$is_switch  = isset( $pending['switch_upgrader'] );
		$provider   = is_string( $pending['authority']['provider'] ?? null ) ? $pending['authority']['provider'] : null;
		$operation  = $is_switch ? 'release_switch' : 'native_release_update';
		$type       = $pending['target']['type'];
		$identifier = $pending['target']['identifier'];

		[ $updater_code, $source_code ] = $failed ? self::upgrader_error_codes( $upgrader ) : array( null, null );
		if ( $failed && null === $updater_code && null === $source_code ) {
			$status_failure = $this->status( $type, $identifier )->failure_code ?? '';
			$updater_code   = '' !== $status_failure && $status_failure !== $pending['initial_failure_code'] ? ProviderFailure::normalize_source_code( $status_failure ) : null;
		}
		$refusal = $failed ? self::classify_native_refusal( $updater_code ) : null;
		$facts   = self::native_activity_facts( $pending['offered_version'], $refusal ?? $updater_code, null === $refusal && null === $updater_code ? $source_code : null );
		[ $fail_log_message, $fail_log_outcome, $fail_status, $fail_code, $log_source_code ] = match ( true ) {
			null !== $refusal && $is_switch => array( 'release switch refused', $refusal, 'rejected', 'release_switch_refused', null ),
			null !== $refusal               => array( 'native release update refused', $refusal, 'rejected', 'install_rejected', null ),
			default                         => array( 'native release update failed', 'upgrader_failed', 'failed', 'upgrader_failed', $source_code ?? $updater_code ),
		};
		// Protocol-16 targets complete strictly through private finalization, so this fallback path only handles failures, refusals, and lock release.
		if ( $pending['automatic'] || null === $pending['lock'] ) {
			if ( $failed ) {
				$this->log_and_record_native_outcome( $type, $identifier, $pending['authority'], $is_switch, $fail_log_message, $fail_log_outcome, $fail_status, $fail_code, $log_source_code, $facts );
			}

			return;
		}
		$released = false;
		$release  = function ( bool $deferred = false ) use ( $pending, $type, $identifier, $provider, $operation, &$released ): void {
			try {
				if ( ! $this->updater_lock->release( $pending['lock'] ) ) {
					throw new \RuntimeException( 'The native update lock was replaced.' );
				}
				$released = true;
				if ( $deferred ) {
					BoosterLogger::log(
						'native release deferred lock released',
						$this->native_log_context( $type, $identifier, $provider, $operation, 'native_update_lock_release', 'lock_released' )
					);
				}
			} catch ( Throwable $failure ) {
				BoosterLogger::log_exception(
					'native update lock release failed',
					$failure,
					$this->native_log_context( $type, $identifier, $provider, $operation, 'native_update_lock_release', 'lock_release_failed' )
				);
			}
		};
		if ( $failed && null === $refusal && $pending['restore'] && $pending['fenced'] && ! $from_shutdown && ( ! function_exists( 'doing_action' ) || ! doing_action( 'shutdown' ) ) ) {
			$this->log_and_record_native_outcome( $type, $identifier, $pending['authority'], $is_switch, 'native release update failed', 'upgrader_failed_restore_deferred', 'failed', 'upgrader_failed', $log_source_code, $facts );
			BoosterLogger::log(
				'native release lock release deferred for backup restore',
				$this->native_log_context( $type, $identifier, $provider, $operation, 'native_update_lock_release', 'shutdown_restore_deferred' )
			);
			add_action( 'shutdown', static fn () => $release( true ), PHP_INT_MAX - 1, 0 );

			return;
		}
		$release();
		if ( $failed ) {
			$this->log_and_record_native_outcome( $type, $identifier, $pending['authority'], $is_switch, $fail_log_message, $fail_log_outcome, $fail_status, $fail_code, $log_source_code, $facts );
		} elseif ( ! $released ) {
			$this->record_native_activity(
				$is_switch ? 'package.switch' : 'package.update',
				$type,
				$identifier,
				$pending['authority'],
				null,
				$is_switch ? 'release_switch.unconfirmed' : 'release_update.unconfirmed',
				$facts
			);
		} elseif ( $is_switch ) {
			$this->log_and_record_native_outcome( $type, $identifier, $pending['authority'], true, 'release switch did not complete', 'release_switch_failed', 'failed', 'release_switch_failed', null, $facts );
		}
	}

	/**
	 * Extract a screened updater or WordPress Core error code from the upgrader without reading raw messages.
	 *
	 * @return array{0: ?string, 1: ?string} Tuple of [updater_code, source_code].
	 */
	private static function upgrader_error_codes( object $upgrader ): array {
		$candidates = array(
			$upgrader->skin->result ?? null,
			$upgrader->result ?? null,
		);
		$skin       = $upgrader->skin ?? null;
		if ( is_object( $skin ) && method_exists( $skin, 'get_errors' ) ) {
			try {
				$errors = $skin->get_errors();
				if ( $errors instanceof \WP_Error && $errors->has_errors() ) {
					$candidates[] = $errors;
				}
			// phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Fall back to direct result errors if a foreign skin throws.
			} catch ( Throwable ) {
			}
		}
		foreach ( $candidates as $candidate ) {
			if ( ! $candidate instanceof \WP_Error ) {
				continue;
			}
			$raw = $candidate->get_error_code();
			if ( ! is_string( $raw ) ) {
				continue;
			}
			$prefixed = str_starts_with( $raw, 'ran_wp_release_updater_' );
			$screened = ProviderFailure::normalize_source_code( $prefixed ? substr( $raw, strlen( 'ran_wp_release_updater_' ) ) : $raw );
			if ( null !== $screened ) {
				return $prefixed || null !== self::classify_native_refusal( $screened )
					? array( $screened, null )
					: array( null, $screened );
			}
		}

		return array( null, null );
	}

	private static function upgrader_skin_has_errors( object $upgrader ): bool {
		$skin = $upgrader->skin ?? null;
		if ( ! is_object( $skin ) || ! method_exists( $skin, 'get_errors' ) ) {
			return false;
		}
		try {
			$errors = $skin->get_errors();
		} catch ( Throwable ) {
			return true;
		}

		return $errors instanceof \WP_Error && $errors->has_errors();
	}

	/**
	 * Announce one completed managed release install whose updater lock is released: now, after WordPress releases
	 * its automatic-update lock, or once install_release() confirms the install.
	 *
	 * @param array{automatic: bool, target: array{type: 'plugin'|'theme', identifier: string}, previous: ?string, offer: array{}|array{string, string}} $pending
	 */
	private function announce_installed( array $pending, bool $switched ): void {
		$type       = $pending['target']['type'];
		$identifier = $pending['target']['identifier'];
		$key        = self::key( $type, $identifier );
		$version    = $this->installed_version( $type, $identifier );
		$offer      = $pending['offer'];
		$arguments  = array(
			'type'             => $type,
			'identifier'       => $identifier,
			'source'           => PackageSource::RELEASE_ASSET->value,
			'trigger'          => $switched ? 'switch' : ( isset( self::$exact_installs[ $key ] ) ? 'manual' : 'update' ),
			'version'          => $version,
			'previous_version' => $pending['previous'],
			// The offer authorized at download names the release only when its header version matches the installed one.
			'release_tag'      => array() !== $offer && null !== $version && '' !== $offer[1] && self::installed_version_matches( $offer[0], $version ) ? $offer[1] : null,
		);
		if ( isset( self::$exact_installs[ $key ] ) ) {
			self::$exact_installs[ $key ] = $arguments;
		} elseif ( $pending['automatic'] ) {
			PackageInstalledAction::announce_after_wordpress_lock( $arguments, fn (): bool => null !== $version && $this->installed_version( $type, $identifier ) === $version );
		} else {
			PackageInstalledAction::announce( ...$arguments );
		}
	}

	private static function installed_version_matches( string $expected, string $actual ): bool {
		return class_exists( ReleaseVersion::class, false )
			? 0 === ReleaseVersion::compare( $expected, $actual )
			: '' !== $expected && '' !== $actual && hash_equals( $expected, $actual );
	}

	private function installed_version( string $type, string $identifier ): ?string {
		try {
			// WordPress clears its theme cache only after the upgrader finishes, so read the installed header afresh.
			if ( 'theme' === $type && function_exists( 'wp_clean_themes_cache' ) ) {
				wp_clean_themes_cache( false );
			}
			$version = ( 'plugin' === $type ? $this->plugins->installed_plugin_from_file( $identifier ) : $this->themes->installed_theme_from_stylesheet( $identifier ) )->get_version();

			return '' === $version ? null : $version;
		} catch ( Throwable ) {
			return null;
		}
	}

	/** @param array<string, mixed> $event Optional observational protocol; never update authority. */
	public function activity_check_started( array $event ): void {
		if ( $this->self_update_executed ) {
			return;
		}
		if ( array_diff( array( 'check_id', 'network_id', 'blog_id', 'target_type', 'installed_identity', 'provider_code', 'repository_identity', 'channel', 'binding_hash' ), array_keys( $event ) ) || count( $event ) !== 9
			|| ! is_string( $event['check_id'] ?? null ) || ! preg_match( '/\A[a-f0-9]{32}\z/', $event['check_id'] )
			|| isset( $this->check_targets[ $event['check_id'] ] )
			|| ( $event['blog_id'] ?? null ) !== get_current_blog_id()
			|| ( $event['network_id'] ?? null ) !== get_current_network_id()
			|| ! in_array( $event['target_type'] ?? null, array( 'plugin', 'theme' ), true ) ) {
			return;
		}
		foreach ( array(
			'installed_identity'  => 255,
			'provider_code'       => 32,
			'repository_identity' => 191,
			'channel'             => 16,
			'binding_hash'        => 64,
		) as $field => $limit ) {
			if ( ! is_string( $event[ $field ] ?? null ) || '' === $event[ $field ] || strlen( $event[ $field ] ) > $limit || preg_match( '/[\x00-\x1F\x7F]/', $event[ $field ] ) ) {
				return;
			}
		}
		if ( 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $event['binding_hash'] ) || ! in_array( $event['channel'], array( 'stable', 'prerelease' ), true ) ) {
			return;
		}
		$type       = $event['target_type'];
		$identifier = $event['installed_identity'];
		$target     = $this->target( $type, $identifier );
		if ( null === $target ) {
			return;
		}
		try {
			$snapshot = $this->native_authority_snapshot( $type, $identifier );
		} catch ( PluginNotFound | ThemeNotFound ) {
			return;
		}
		if ( ! $snapshot['release'] || null === $snapshot['authority']
			|| ( $this->registered_authorities[ self::key( $type, $identifier ) ] ?? null ) !== $snapshot['authority']
			|| ! $this->native_target_is_active( $type, $identifier )
			|| ! $target->matches_check_source( $event['provider_code'], $event['repository_identity'], $event['channel'] ) ) {
			return;
		}
		try {
			$package = 'plugin' === $type ? $this->plugins->booster_plugin_from_file( $identifier ) : $this->themes->booster_theme_from_stylesheet( $identifier );
		} catch ( PluginNotFound | ThemeNotFound ) {
			return;
		}
		$configuration = $this->store->configuration( $type, $identifier );
		if ( null === $configuration || PackageSource::RELEASE_ASSET !== $package->get_source() || $this->authority( $package, $configuration ) !== $snapshot['authority'] ) {
			return;
		}
		$this->check_targets[ $event['check_id'] ] = self::key( $type, $identifier );
		if ( null === $this->activity ) {
			return;
		}
		$capture = ( new \RAN\Deployment\RepositoryBranchCheckEvidenceStore() )->activity_context( $type, $package, 'release.check' );
		$id      = $this->activity->begin( (string) $package->get_provider_code(), new \RAN\Activity\ActivityRequest( 'release.check', $package->get_repository()->reference, $type, $identifier ), $capture );
		if ( null !== $id ) {
			$this->activity_checks[ $event['check_id'] ] = $id;
			$this->check_contexts[ $event['check_id'] ]  = array(
				'type'     => $type,
				'identity' => $capture['subject_identity'],
				'token'    => (string) $capture['adoption_token'],
				'context'  => $capture['context'],
			);
		}
	}

	/** @param array<string, mixed> $event Completion uses only its captured begin identity. */
	public function activity_check_completed( array $event ): void {
		if ( $this->self_update_executed ) {
			return;
		}
		$id  = is_string( $event['check_id'] ?? null ) ? ( $this->activity_checks[ $event['check_id'] ] ?? null ) : null;
		$key = is_string( $event['check_id'] ?? null ) ? ( $this->check_targets[ $event['check_id'] ] ?? null ) : null;
		if ( null === $key
			|| array_diff( array( 'check_id', 'status', 'reason', 'relationship', 'installed_version', 'candidate_version', 'offered_version', 'candidate_validation_code', 'rejections', 'fault' ), array_keys( $event ) )
			|| count( $event ) !== 10
			|| ! is_string( $event['status'] ?? null )
			|| ! is_string( $event['reason'] ?? null )
			|| ! is_array( $event['rejections'] ?? null )
			|| ( null !== $event['fault'] && ! is_array( $event['fault'] ) ) ) {
			return;
		}
		$expected = match ( $event['reason'] ) {
			'update_available', 'newer_release_observed', 'no_candidates', 'no_newer_candidate', 'candidate_not_newer' => 'succeeded',
			'candidate_rejected', 'candidate_not_eligible', 'candidate_admission_rejected' => 'rejected',
			'policy_disabled', 'policy_forced_off', 'discovery_not_admitted', 'not_modified' => 'skipped',
			'unexpected_failure', 'runtime_busy', 'runtime_identity_invalid', 'filesystem_unavailable', 'filesystem_unsupported', 'offer_token_unavailable', 'release_list_failed', 'candidate_list_invalid', 'candidate_invalid', 'candidate_inspection_failed', 'candidate_descriptor_mismatch', 'candidate_validation_failed', 'repository_identity_changed', 'rate_limited', 'plan_feature_unavailable', 'credential_unavailable', 'repository_access_unavailable', 'search_exhausted', 'operation_failed', 'runtime_liveness_lost', 'invalid_configuration', 'invalid_release', 'runtime_not_ready', 'runtime_unavailable', 'unsupported_provider', 'release_unavailable', 'package_incompatible', 'release_changed', 'cleanup_failed' => 'failed',
			default => null,
		};
		if ( null === $expected || $event['status'] !== $expected
			|| ! in_array( $event['relationship'], array( null, 'newer', 'same', 'older', 'invalid' ), true )
			|| ! in_array( $event['candidate_validation_code'], array( null, 'release_list_failed', 'candidate_list_invalid', 'candidate_invalid', 'candidate_not_newer', 'candidate_admission_rejected', 'candidate_inspection_failed', 'candidate_descriptor_mismatch', 'candidate_validation_failed', 'archive_identity_verified', 'plan_feature_unavailable', 'rate_limited', 'credential_unavailable', 'repository_access_unavailable', 'repository_identity_changed', 'search_exhausted' ), true ) ) {
			return;
		}
		$facts = array();
		foreach ( array( 'relationship', 'installed_version', 'candidate_version', 'offered_version', 'candidate_validation_code' ) as $field ) {
			$value = $event[ $field ] ?? null;
			if ( null !== $value && ( ! is_string( $value ) || strlen( $value ) > 64 || preg_match( '/[\x00-\x1F\x7F<>]/', $value ) ) ) {
				return;
			}
			$facts[ $field ] = $value;
		}
		$fault_reason = is_array( $event['fault'] )
			&& is_string( $event['fault']['reason'] ?? null )
			&& in_array( $event['fault']['reason'], self::CHECK_FAULT_REASONS, true )
			? $event['fault']['reason']
			: null;
		$rate_limited = in_array( $fault_reason, array( 'rate_limited', 'rate_limited_secondary' ), true );
		// The stored row keeps the same qualified reason, so a later page reads what this request observed.
		$reason = match ( true ) {
			$rate_limited && in_array( $event['reason'], array( 'release_list_failed', 'candidate_inspection_failed', 'operation_failed' ), true ) => 'rate_limited',
			'candidate_rejected' === $event['reason'] && 'candidate_admission_rejected' === $event['candidate_validation_code'] => 'candidate_admission_rejected',
			'candidate_invalid' === $event['reason'] && 'candidate_list_invalid' === $event['candidate_validation_code'] => 'candidate_list_invalid',
			'no_newer_candidate' === $event['reason'] && 'candidate_not_newer' === $event['candidate_validation_code'] => 'candidate_not_newer',
			default => $event['reason'],
		};
		$recorded_status = $event['status'];
		if ( 'not_modified' === $reason ) {
			$prior_reason = $this->prior_established_check_reason( $event['check_id'] );
			if ( 'no_candidates' === $prior_reason ) {
				$reason          = 'no_candidates';
				$recorded_status = 'succeeded';
			} elseif ( in_array( $prior_reason, array( 'update_available', 'newer_release_observed', 'no_newer_candidate', 'candidate_not_newer', 'not_modified' ), true ) ) {
				$recorded_status = 'succeeded';
			}
		}
		unset( $this->check_contexts[ $event['check_id'] ] );
		$this->check_outcomes[ $key ] = array(
			'status' => $recorded_status,
			'reason' => $reason,
		);
		if ( null === $this->activity || null === $id ) {
			return;
		}
		if ( in_array( $event['reason'], array( 'policy_disabled', 'policy_forced_off' ), true ) && ! isset( $this->manual_checks[ $key ] ) && $this->activity->discard_repeated_skip( $id, $event['reason'] ) ) {
			return;
		}
		if ( 'rejected' === $event['status'] ) {
			$mapped_rejections = self::map_check_rejections( $event['rejections'] );
			if ( array() !== $mapped_rejections ) {
				$facts['rejections'] = implode( ',', $mapped_rejections );
			}
		} elseif ( 'failed' === $event['status'] && null !== $fault_reason ) {
			$facts['diagnostic_code'] = $fault_reason;
		}
		\RAN\Activity\ActivityStore::defer_update_checks();
		$this->activity->complete( $id, $recorded_status, $reason, facts: $facts, effect: 'succeeded' === $recorded_status ? 'established' : 'none' );
	}

	/** Read the newest established release-check reason for this check's captured context so 304 responses preserve prior no_candidates or fail closed without history. */
	private function prior_established_check_reason( string $check_id ): ?string {
		$context = $this->check_contexts[ $check_id ] ?? null;
		if ( null === $this->activity || null === $context || '' === $context['token'] ) {
			return null;
		}
		$summary = $this->activity->summary( $context['type'], $context['identity'], $context['token'], $context['context'], 'release.check' );
		if ( true !== $summary['available'] || ! is_array( $summary['observation'] ) ) {
			return null;
		}
		$prior_reason = $summary['observation']['reason'] ?? null;

		return is_string( $prior_reason ) && '' !== $prior_reason ? $prior_reason : null;
	}

	/**
	 * Map closed updater check rejection codes (or already-mapped Core preflight codes) into a bounded unique list.
	 *
	 * @return list<string>
	 */
	private static function map_check_rejections( mixed $rejections ): array {
		if ( ! is_array( $rejections ) || array() === $rejections ) {
			return array();
		}
		$translated = array();
		foreach ( $rejections as $entry ) {
			if ( ! is_string( $entry ) || '' === $entry ) {
				continue;
			}
			$translated[] = self::UPDATER_REJECTION_MAP[ $entry ] ?? $entry;
		}

		return ReleaseTrackingPreflight::filter_rejection_reasons( $translated );
	}

	public static function announce_update_checks( string $transient ): void {
		\RAN\Activity\ActivityStore::update_checks_saved( $transient );
	}

	/**
	 * The newest stored release check for the package's current target, from its Activity row.
	 * A track or settings change starts a new context, so an earlier target's check is never returned.
	 *
	 * @return array{id:int,status:string,reason:string,checked_at:int,rejections?:list<string>}|false|null False when Activity cannot answer; null when no check is stored.
	 */
	public function last_check( string $type, string $identifier ): array|false|null {
		if ( null === $this->activity || ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return false;
		}
		try {
			$package = 'plugin' === $type ? $this->plugins->booster_plugin_from_file( $identifier ) : $this->themes->booster_theme_from_stylesheet( $identifier );
			if ( PackageSource::RELEASE_ASSET !== $package->get_source() || null === \RAN\AdoptionIdentity::of( $package ) ) {
				return null;
			}
			$capture = ( new \RAN\Deployment\RepositoryBranchCheckEvidenceStore() )->activity_context( $type, $package, 'release.check' );
			$summary = $this->activity->summary( $type, $capture['subject_identity'], (string) $capture['adoption_token'], $capture['context'], 'release.check' );
		} catch ( Throwable ) {
			return false;
		}
		if ( true !== $summary['available'] ) {
			return false;
		}
		$row = $summary['latest'];
		if ( null === $row ) {
			return null;
		}
		// A missing or malformed time is unreadable, never "now".
		$raw_at = is_string( $row['completed_at'] ?? null ) && '' !== $row['completed_at'] ? $row['completed_at'] : ( $row['started_at'] ?? null );
		$at     = is_string( $raw_at ) && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $raw_at ) ? strtotime( $raw_at . ' UTC' ) : false;
		if ( ! is_numeric( $row['id'] ?? null ) || (int) $row['id'] < 1 || ! in_array( $row['status'] ?? null, array( 'succeeded', 'failed', 'rejected', 'skipped', 'incomplete' ), true )
			|| ! is_string( $row['reason'] ?? null ) || false === $at ) {
			return false;
		}

		$result     = array(
			'id'         => (int) $row['id'],
			'status'     => $row['status'],
			'reason'     => $row['reason'],
			'checked_at' => $at,
		);
		$rejections = \RAN\Activity\ActivityStore::release_rejections( $row );
		if ( array() !== $rejections ) {
			$result['rejections'] = $rejections;
		}

		return $result;
	}

	/** A user-started check always records its row; only background skips are thinned. The mark lasts the request on purpose: one manual refresh can emit more than one check. */
	public function mark_manual_check( string $type, string $identifier ): void {
		$this->manual_checks[ self::key( $type, $identifier ) ] = true;
	}

	public function forget_check_outcome( string $type, string $identifier ): void {
		unset( $this->check_outcomes[ self::key( $type, $identifier ) ] );
	}

	/** @return array{status: string, reason: string}|null The check this request observed for the target, if any. */
	public function check_outcome( string $type, string $identifier ): ?array {
		return $this->check_outcomes[ self::key( $type, $identifier ) ] ?? null;
	}

	public function target( string $type, string $identifier ): ?RepositoryReleaseNativeTarget {
		return $this->targets[ self::key( $type, $identifier ) ] ?? null;
	}

	public function status( string $type, string $identifier ): ?RepositoryReleaseNativeTargetStatus {
		$target = $this->target( $type, $identifier );
		if ( null === $target ) {
			return null;
		}
		try {
			return $target->status();
		} catch ( Throwable ) {
			return null;
		}
	}

	/** @phpstan-impure Reads the current filtered WordPress update transient. */
	public static function cached_offer_version( string $type, string $identifier, string $installed_version ): string {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || '' === $installed_version || ! function_exists( 'get_site_transient' )
			|| ! class_exists( ReleaseVersion::class, false ) ) {
			return '';
		}
		$transient = get_site_transient( 'plugin' === $type ? 'update_plugins' : 'update_themes' );
		$entry     = is_object( $transient ) && is_array( $transient->response ?? null ) ? ( $transient->response[ $identifier ] ?? null ) : null;
		$offer     = is_object( $entry ) ? get_object_vars( $entry ) : ( is_array( $entry ) ? $entry : array() );
		$package   = $offer['package'] ?? null;
		$version   = $offer['new_version'] ?? $offer['version'] ?? null;

		return ( $offer[ $type ] ?? null ) === $identifier && is_string( $package ) && '' !== $package
			&& is_string( $version ) && 64 >= strlen( $version )
			&& ReleaseVersion::RELATIONSHIP_NEWER === ReleaseVersion::relationship( $version, $installed_version )
			? $version
			: '';
	}

	public function failure_code( string $type, string $identifier ): string {
		return $this->failures[ self::key( $type, $identifier ) ]
			?? $this->failures[ self::key( $type, '*' ) ]
			?? '';
	}

	/**
	 * @param array<string, Package> $packages
	 * @param array<string, string> $conflicts
	 */
	private function register_packages( string $type, array $packages, array $conflicts = array() ): void {
		foreach ( $packages as $package ) {
			if ( ! $package instanceof Package || PackageSource::RELEASE_ASSET !== $package->get_source() ) {
				continue;
			}
			$identifier = (string) $package->get_identifier();
			$key        = self::key( $type, $identifier );
			if ( isset( $conflicts[ $key ] ) ) {
				$this->failures[ $key ] = $conflicts[ $key ];

				continue;
			}
			if ( null !== $package->get_subdirectory() ) {
				$this->failures[ $key ] = 'subdirectory_not_supported';

				continue;
			}
			try {
				$this->targets[ $key ] = $this->register_package( $type, $package );
			} catch ( Throwable ) {
				unset( $this->targets[ $key ], $this->registered_authorities[ $key ] );
				$this->failures[ $key ] = 'target_registration_failed';
			}
		}
	}

	/**
	 * Quarantine pre-existing release-source collisions before registering a
	 * provider target. Persistence remains the authority for stale rows and
	 * concurrent writes; this bootstrap pass prevents ambiguous native offers.
	 *
	 * @param array<string, Package> $plugins
	 * @param array<string, Package> $themes
	 * @return array<string, string>
	 */
	private function release_repository_conflicts( array $plugins, array $themes ): array {
		$packages  = array();
		$conflicts = array();
		foreach (
			array(
				'plugin' => $plugins,
				'theme'  => $themes,
			) as $type => $group
		) {
			foreach ( $group as $package ) {
				if ( ! $package instanceof Package || PackageSource::RELEASE_ASSET !== $package->get_source() ) {
					continue;
				}
				$identifier       = (string) $package->get_identifier();
				$key              = self::key( $type, $identifier );
				$packages[ $key ] = $package;
			}
		}
		foreach ( $packages as $key => $package ) {
			$type       = str_starts_with( $key, "plugin\0" ) ? 'plugin' : 'theme';
			$identifier = (string) $package->get_identifier();
			$provider   = (string) $package->get_provider_code();
			$repository = (string) $package->get_provider_repository_id();
			try {
				$assessment = $this->source_guard->assess(
					$provider,
					$repository,
					'plugin' === $type ? 1 : 2,
					$identifier,
					PackageSource::RELEASE_ASSET
				);
			} catch ( Throwable $exception ) {
				$conflicts[ $key ] = 'repository_source_unavailable';
				BoosterLogger::log_exception(
					'managed release repository source unavailable',
					$exception,
					array( 'source' => $type ) + $this->native_log_context( $type, $identifier, $provider, 'native_release_registration', 'managed_release_repository_exclusivity', 'repository_source_unavailable' )
				);

				continue;
			}
			if ( ! $assessment['allowed'] ) {
				$conflicts[ $key ] = $assessment['code'];
			}
		}

		return $conflicts;
	}

	private function register_package( string $type, Package $package, ?ManagedReleaseConfiguration $configuration = null ): RepositoryReleaseNativeTarget {
		$identifier    = (string) $package->get_identifier();
		$configuration = $configuration ?? $this->store->configuration( $type, $identifier );
		$provider_code = $package->get_provider_code();
		if ( null === $configuration
			|| null === $provider_code
			|| ! $this->providers->is_sealed()
			|| ! $this->configuration_matches_package( $type, $identifier, $configuration ) ) {
			throw new \RuntimeException( 'The managed release target is ineligible.' );
		}
		if ( null === $this->release_bridge ) {
			throw new \RuntimeException( 'Managed release source bridge is unavailable.' );
		}
		$releases      = $this->providers->require_capability( $provider_code, RepositoryReleaseSupport::class );
		$metadata_file = $this->metadata_path( $type, $configuration, $identifier );
		$target        = $this->release_bridge->create_native_target(
			$provider_code,
			$releases,
			$type,
			$package->get_repository()->reference,
			$metadata_file,
			$identifier,
			$configuration->channel(),
			$package->get_deployment_policy()->value
		);
		if ( ! $target->register() ) {
			throw new \RuntimeException( 'The managed release target could not be registered.' );
		}
		$key                                  = self::key( $type, $identifier );
		$this->registered_authorities[ $key ] = $this->authority(
			$package,
			$configuration
		);
		self::$active_registrars[ $key ]      = \WeakReference::create( $this );

		return $target;
	}

	/**
	 * @param array<string, mixed> $hook_extra
	 * @return array{type: 'plugin'|'theme', identifier: string}|null
	 */
	private function native_target( array $hook_extra, bool $bulk = false ): ?array {
		$action = $hook_extra['action'] ?? null;
		$type   = $hook_extra['type'] ?? null;
		if ( ( null !== $action && 'update' !== $action )
			|| ( null !== $type && ! in_array( $type, array( 'plugin', 'theme' ), true ) )
			|| ( ! $bulk && ( 'update' !== $action || null === $type ) ) ) {
			return null;
		}
		$plugin = $hook_extra['plugin'] ?? null;
		$theme  = $hook_extra['theme'] ?? null;
		if ( $bulk && 'plugin' === $type && null === $plugin ) {
			$plugins = $hook_extra['plugins'] ?? null;
			$plugin  = is_array( $plugins ) && 1 === count( $plugins )
				? reset( $plugins )
				: null;
		}
		if ( $bulk && 'theme' === $type && null === $theme ) {
			$themes = $hook_extra['themes'] ?? null;
			$theme  = is_array( $themes ) && 1 === count( $themes )
				? reset( $themes )
				: null;
		}
		if ( ( null === $type || 'plugin' === $type )
			&& is_string( $plugin )
			&& '' !== $plugin
			&& null === $theme ) {
			return array(
				'type'       => 'plugin',
				'identifier' => $plugin,
			);
		}
		if ( ( null === $type || 'theme' === $type )
			&& is_string( $theme )
			&& '' !== $theme
			&& null === $plugin ) {
			return array(
				'type'       => 'theme',
				'identifier' => $theme,
			);
		}

		return null;
	}

	/**
	 * @return array{release: bool, authority: array<string, int|string>|null, cacheable?: bool}
	 */
	private function native_authority_snapshot( string $type, string $identifier ): array {
		$package = 'plugin' === $type
			? $this->plugins->booster_plugin_from_file( $identifier )
			: $this->themes->booster_theme_from_stylesheet( $identifier );
		$switch  = PackageSource::BRANCH === $package->get_source() ? ( $this->switches[ self::key( $type, $identifier ) ] ?? null ) : null;
		if ( null !== $switch
			&& ( $package->get_source_revision() !== $switch['revision'] || \RAN\AdoptionIdentity::of( $package ) !== $switch['token'] ) ) {
			$switch = null;
		}
		if ( PackageSource::RELEASE_ASSET !== $package->get_source() && null === $switch ) {
			return array(
				'release'   => false,
				'authority' => null,
			);
		}
		if ( null !== $package->get_subdirectory() ) {
			return array(
				'release'   => true,
				'authority' => null,
			);
		}
		$configuration = null !== $switch ? $switch['configuration'] : $this->store->configuration( $type, $identifier );
		$repository_id = $package->get_provider_repository_id();
		$provider_code = $package->get_provider_code();
		if ( $identifier !== (string) $package->get_identifier()
			|| null === $provider_code
			|| ! is_string( $repository_id )
			|| '' === $repository_id
			|| null === $configuration
			|| ! $this->configuration_matches_package( $type, $identifier, $configuration ) ) {
			return array(
				'release'   => true,
				'authority' => null,
			);
		}
		$assessment = $this->source_guard->assess(
			$provider_code,
			$repository_id,
			'plugin' === $type ? 1 : 2,
			$identifier,
			PackageSource::RELEASE_ASSET
		);
		if ( ! $assessment['allowed'] ) {
			return array(
				'release'   => true,
				'authority' => null,
				'cacheable' => 'repository_source_unavailable' !== $assessment['code'],
			);
		}
		try {
			$this->providers->require_capability( $provider_code, RepositoryReleaseSupport::class );
		} catch ( Throwable ) {
			return array(
				'release'   => true,
				'authority' => null,
				'cacheable' => false,
			);
		}

		return array(
			'release'   => true,
			'authority' => $this->authority( $package, $configuration ),
		);
	}

	private function has_native_target_state( string $key ): bool {
		return isset( $this->registered_authorities[ $key ] )
			|| isset( $this->targets[ $key ] )
			|| isset( $this->failures[ $key ] );
	}

	private function native_target_is_active( string $type, string $identifier ): bool {
		return true === $this->status( $type, $identifier )?->active;
	}

	/**
	 * Prevent WordPress automatic updates from starting for a managed release plugin working copy.
	 */
	public function block_working_copy_plugin_auto_update( mixed $update, mixed $item ): mixed {
		return $this->block_working_copy_auto_update( 'plugin', $update, $item );
	}

	/**
	 * Prevent WordPress automatic updates from starting for a managed release theme working copy.
	 */
	public function block_working_copy_theme_auto_update( mixed $update, mixed $item ): mixed {
		return $this->block_working_copy_auto_update( 'theme', $update, $item );
	}

	private function block_working_copy_auto_update( string $type, mixed $update, mixed $item ): mixed {
		if ( false === $update || ! is_object( $item ) ) {
			return $update;
		}
		$vars       = get_object_vars( $item );
		$identifier = 'plugin' === $type ? ( $vars['plugin'] ?? null ) : ( $vars['theme'] ?? null );
		if ( ! is_string( $identifier ) || '' === $identifier ) {
			return $update;
		}
		$key = self::key( $type, $identifier );
		if ( $this->self_update_executed ) {
			return $this->is_post_self_update_blocked( $type, $identifier, $key )
				? false
				: $update;
		}
		if ( ! isset( $this->targets[ $key ] ) && ! isset( $this->registered_authorities[ $key ] ) ) {
			return $update;
		}

		return PackageMutationGuard::is_working_copy_identifier( $type, $identifier )
			? false
			: $update;
	}

	/** @internal Invalidate cached read-time offer suppression state after a committed package or transient mutation. */
	public static function invalidate_cached_offers( string $type ): void {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return;
		}
		self::$offer_cache_versions[ $type ] = ( self::$offer_cache_versions[ $type ] ?? 0 ) + 1;
	}

	private function invalidate_offer_cache( ?string $type = null, ?string $identifier = null ): void {
		if ( null === $type ) {
			$this->offer_packages  = array();
			$this->offer_snapshots = array();
			return;
		}
		unset( $this->offer_packages[ $type ] );
		if ( null !== $identifier ) {
			unset( $this->offer_snapshots[ self::key( $type, $identifier ) ] );
			return;
		}
		$prefix = $type . "\0";
		foreach ( array_keys( $this->offer_snapshots ) as $key ) {
			if ( str_starts_with( $key, $prefix ) ) {
				unset( $this->offer_snapshots[ $key ] );
			}
		}
	}

	/**
	 * Remove unauthorized managed offers from one filtered update transient.
	 *
	 * Empty responses return immediately before loading deployment inventory.
	 * Cached inventory and authority snapshots stay request-local and are dropped
	 * on registrar mutations, committed release rechecks, and transient writes.
	 */
	private function suppress_unauthorized_offers( string $type, mixed $transient ): mixed {
		if ( ! is_object( $transient ) || ! isset( $transient->response ) || ! is_array( $transient->response ) || array() === $transient->response ) {
			return $transient;
		}
		if ( $this->self_update_executed ) {
			foreach ( array_keys( $transient->response ) as $identifier ) {
				if ( is_string( $identifier ) && isset( $this->post_self_update_managed_keys[ self::key( $type, $identifier ) ] ) ) {
					unset( $transient->response[ $identifier ] );
				}
			}

			return $transient;
		}
		$version = self::$offer_cache_versions[ $type ] ?? 0;
		if ( ( $this->offer_cache_seen[ $type ] ?? -1 ) !== $version ) {
			$this->invalidate_offer_cache( $type );
			$this->offer_cache_seen[ $type ] = $version;
		}
		if ( ! array_key_exists( $type, $this->offer_packages ) ) {
			try {
				$raw_packages = 'plugin' === $type
					? $this->plugins->all_deployment_plugins()
					: $this->themes->all_deployment_themes();
			} catch ( Throwable ) {
				$prefix = $type . "\0";
				$keys   = array_unique(
					array_merge(
						array_keys( $this->registered_authorities ),
						array_keys( $this->targets ),
						array_keys( $this->failures )
					)
				);
				foreach ( $keys as $key ) {
					if ( str_starts_with( $key, $prefix ) ) {
						$identifier = substr( $key, strlen( $prefix ) );
						if ( '*' !== $identifier ) {
							unset( $transient->response[ $identifier ] );
						}
					}
				}

				return $transient;
			}
			$packages = array();
			foreach ( $raw_packages as $package ) {
				if ( $package instanceof Package ) {
					$packages[] = $package;
				}
			}
			$this->offer_packages[ $type ] = $packages;
		}
		foreach ( $this->offer_packages[ $type ] as $package ) {
			$identifier = (string) $package->get_identifier();
			// Removing this offer is the loop's only effect, so a package without one needs no authority read.
			if ( ! array_key_exists( $identifier, $transient->response ) ) {
				continue;
			}
			$key = self::key( $type, $identifier );
			if ( PackageSource::RELEASE_ASSET !== $package->get_source() && ! isset( $this->switches[ $key ] ) ) {
				unset( $transient->response[ $identifier ] );

				continue;
			}
			if ( array_key_exists( $key, $this->offer_snapshots ) ) {
				$snapshot = $this->offer_snapshots[ $key ];
				$current  = $snapshot['authority'];
			} else {
				try {
					$snapshot = $this->native_authority_snapshot( $type, $identifier );
					$current  = $snapshot['authority'];
					if ( $snapshot['cacheable'] ?? true ) {
						$this->offer_snapshots[ $key ] = array(
							'release'   => $snapshot['release'],
							'authority' => $current,
						);
					}
				} catch ( Throwable ) {
					$snapshot = array(
						'release'   => false,
						'authority' => null,
					);
					$current  = null;
				}
			}
			if ( ! $snapshot['release']
				|| null === $current
				|| ( $this->registered_authorities[ $key ] ?? null ) !== $current
				|| ! $this->native_target_is_active( $type, $identifier ) ) {
				unset( $transient->response[ $identifier ] );
			}
		}

		return $transient;
	}

	/** @return array<string, int|string> */
	private function authority( Package $package, ManagedReleaseConfiguration $configuration ): array {
		return array(
			'adoption_token'         => \RAN\AdoptionIdentity::of( $package ) ?? throw new \RuntimeException( 'The adoption identity is unavailable.' ),
			'provider'               => (string) $package->get_provider_code(),
			'source_revision'        => $package->get_source_revision(),
			'provider_repository_id' => (string) $package->get_provider_repository_id(),
			'repository'             => (string) $package->get_repository(),
			'credential_id'          => $package->get_credential_id(),
			'private'                => $package->get_private() ? 1 : 0,
			'configuration'          => $configuration->to_json(),
			'deployment_policy'      => $package->get_deployment_policy()->value,
		);
	}

	private function is_self_plugin_identifier( string $identifier ): bool {
		return null !== $this->self_plugin_identifier
			&& '' !== $this->self_plugin_identifier
			&& $this->self_plugin_identifier === $identifier;
	}

	/** @param array{type: 'plugin'|'theme', identifier: string} $target */
	private function is_self_plugin_target( array $target ): bool {
		return 'plugin' === $target['type'] && $this->is_self_plugin_identifier( $target['identifier'] );
	}

	/**
	 * Snapshot managed package keys and preload post-replacement status types
	 * before WordPress replaces Booster's files on disk.
	 */
	private function latch_self_update(): void {
		if ( $this->self_update_executed ) {
			return;
		}
		class_exists( RepositoryReleaseNativeTargetStatus::class );
		defined( \RAN\Activity\ActivityStore::class . '::SECRET_SHAPE' );
		if ( function_exists( 'remove_action' ) ) {
			remove_action( 'shutdown', array( \RAN\Activity\ActivityStore::class, 'announce_at_shutdown' ), PHP_INT_MAX );
		}
		$managed = array();
		foreach (
			array_merge(
				array_keys( $this->targets ),
				array_keys( $this->registered_authorities ),
				array_keys( $this->failures ),
				array_keys( $this->switches ),
				array_keys( $this->returning ),
				array_keys( $this->native_updates )
			) as $key
		) {
			if ( ! str_ends_with( $key, "\0*" ) ) {
				$managed[ $key ] = true;
			}
		}
		$inventory_unavailable = isset( $this->failures[ self::key( 'plugin', '*' ) ] )
			|| isset( $this->failures[ self::key( 'theme', '*' ) ] );
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			try {
				$packages = $this->offer_packages[ $type ] ?? (
					'plugin' === $type
						? $this->plugins->all_deployment_plugins()
						: $this->themes->all_deployment_themes()
				);
			} catch ( Throwable ) {
				$inventory_unavailable = true;
				continue;
			}
			foreach ( $packages as $package ) {
				if ( $package instanceof Package ) {
					$identifier = (string) $package->get_identifier();
					if ( '' !== $identifier ) {
						$managed[ self::key( $type, $identifier ) ] = true;
					}
				}
			}
		}
		$this->post_self_update_managed_keys          = $managed;
		$this->post_self_update_inventory_unavailable = $inventory_unavailable;
		$this->self_update_executed                   = true;
		if ( null !== $this->on_self_update ) {
			( $this->on_self_update )();
		}
		$this->unhook_self_update_native_updater();
	}

	/**
	 * Unhook Booster's standalone self-update NativePackageUpdater from pre-install,
	 * download, discovery, and refresh hooks once replacement begins so a repeated
	 * attempt cannot call clear_pending() and wipe the first install's shutdown
	 * verification or lock ownership, while retaining upgrader_source_selection
	 * through the first self-update's staging verification and keeping completion
	 * and shutdown hooks intact.
	 */
	private function unhook_self_update_native_updater(): void {
		if ( ! function_exists( 'remove_filter' ) || ! is_array( $GLOBALS['wp_filter'] ?? null ) ) {
			return;
		}
		$updaters = $this->find_self_update_native_updaters();
		if ( array() === $updaters ) {
			return;
		}
		$hooks = array(
			'upgrader_pre_download'                    => 'filter_pre_download',
			'pre_unzip_file'                           => 'filter_pre_unzip_file',
			'upgrader_package_options'                 => 'capture_package_options',
			'plugins_update_check_locales'             => 'prepare_update_check_routing',
			'site_transient_update_plugins'            => 'filter_cached_update',
			'pre_set_site_transient_update_plugins'    => 'filter_store_update',
			'plugins_api'                              => 'filter_plugin_information',
			'auto_update_plugin'                       => 'filter_auto_update',
			'ran_wp_release_updater_check_releases_v1' => 'filter_check_releases',
			'ran_wp_release_updater_refresh_target_v1' => 'filter_refresh_target',
			'ran_wp_release_updater_install_exact_release_v1' => 'filter_install_exact_release',
		);
		foreach ( array_keys( $GLOBALS['wp_filter'] ) as $hook_name ) {
			if ( is_string( $hook_name ) && str_starts_with( $hook_name, 'update_plugins_' ) ) {
				$hooks[ $hook_name ] = 'filter_update';
			}
		}
		foreach ( $hooks as $hook_name => $method ) {
			$this->remove_updater_hook_callbacks( $hook_name, $method, $updaters );
		}
		$in_pre_install = ( function_exists( 'doing_filter' ) && doing_filter( 'upgrader_pre_install' ) )
			|| ( function_exists( 'doing_action' ) && doing_action( 'upgrader_pre_install' ) );
		if ( $in_pre_install && function_exists( 'add_filter' ) ) {
			$unhook_pre_install = null;
			$unhook_pre_install = function ( mixed $reply ) use ( $updaters, &$unhook_pre_install ): mixed {
				$this->remove_updater_hook_callbacks( 'upgrader_pre_install', 'filter_pre_install', $updaters );
				remove_filter( 'upgrader_pre_install', $unhook_pre_install, PHP_INT_MAX );

				return $reply;
			};
			add_filter( 'upgrader_pre_install', $unhook_pre_install, PHP_INT_MAX, 1 );
		} else {
			$this->remove_updater_hook_callbacks( 'upgrader_pre_install', 'filter_pre_install', $updaters );
		}
		// WordPress Core runs upgrader_source_selection after upgrader_pre_install inside
		// WP_Upgrader::install_package(), so keep filter_source_selection attached through
		// the first self-update's staging check and detach it right afterwards (or on
		// upgrader_install_package_result if install_package() aborts earlier).
		if ( function_exists( 'add_filter' ) ) {
			/** @var array<string, callable> $cleanup */
			$cleanup                       = array();
			$detach_source_selection       = function () use ( $updaters, &$cleanup ): void {
				$this->remove_updater_hook_callbacks( 'upgrader_source_selection', 'filter_source_selection', $updaters );
				foreach ( $cleanup as $hook => $callback ) {
					remove_filter( $hook, $callback, PHP_INT_MAX );
				}
				$cleanup = array();
			};
			$unhook_source_selection       = function ( mixed $source, mixed $remote_source = null, mixed $upgrader = null, mixed $hook_extra = array() ) use ( $detach_source_selection ): mixed {
				unset( $remote_source, $upgrader );
				$target = is_array( $hook_extra ) ? $this->native_target( $hook_extra, true ) : null;
				if ( null !== $target && $this->is_self_plugin_target( $target ) ) {
					$detach_source_selection();
				}

				return $source;
			};
			$unhook_install_package_result = function ( mixed $result, mixed $hook_extra = array() ) use ( $detach_source_selection ): mixed {
				$target = is_array( $hook_extra ) ? $this->native_target( $hook_extra, true ) : null;
				if ( null !== $target && $this->is_self_plugin_target( $target ) ) {
					$detach_source_selection();
				}

				return $result;
			};
			$cleanup                       = array(
				'upgrader_source_selection'       => $unhook_source_selection,
				'upgrader_install_package_result' => $unhook_install_package_result,
			);
			add_filter( 'upgrader_source_selection', $unhook_source_selection, PHP_INT_MAX, 4 );
			add_filter( 'upgrader_install_package_result', $unhook_install_package_result, PHP_INT_MAX, 2 );
		} else {
			$this->remove_updater_hook_callbacks( 'upgrader_source_selection', 'filter_source_selection', $updaters );
		}
	}

	/** @return list<object> */
	private function find_self_update_native_updaters(): array {
		if ( null === $this->self_plugin_identifier || '' === $this->self_plugin_identifier ) {
			return array();
		}
		$found = array();
		foreach ( self::hook_callbacks( 'upgrader_pre_download' ) as $entries ) {
			if ( ! is_array( $entries ) ) {
				continue;
			}
			foreach ( $entries as $entry ) {
				$callback = is_array( $entry ) ? ( $entry['function'] ?? null ) : null;
				if ( ! is_array( $callback )
					|| 2 !== count( $callback )
					|| ! is_object( $callback[0] )
					|| 'filter_pre_download' !== ( $callback[1] ?? null )
					|| ! str_ends_with( get_class( $callback[0] ), '\\NativePackageUpdater' ) ) {
					continue;
				}
				if ( $this->is_self_native_updater( $callback[0] ) && ! in_array( $callback[0], $found, true ) ) {
					$found[] = $callback[0];
				}
			}
		}

		return $found;
	}

	private function is_self_native_updater( object $updater ): bool {
		if ( null === $this->self_plugin_identifier || '' === $this->self_plugin_identifier ) {
			return false;
		}
		$probe = array( $updater, 'filter_install_exact_release' );
		if ( ! is_callable( $probe ) ) {
			return false;
		}
		try {
			// A null confirmation returns a pure, side-effect-free refusal only for the matching target identity.
			$report = \Closure::fromCallable( $probe )(
				null,
				'plugin',
				$this->self_plugin_identifier,
				'',
				'',
				'',
				false,
				null
			);
		} catch ( Throwable ) {
			return false;
		}

		return is_array( $report ) && 'confirmation_changed' === ( $report['code'] ?? null );
	}

	/** @param list<object> $updaters */
	private function remove_updater_hook_callbacks( string $hook_name, string $method, array $updaters ): void {
		foreach ( self::hook_callbacks( $hook_name ) as $priority => $entries ) {
			if ( ! is_int( $priority ) || ! is_array( $entries ) ) {
				continue;
			}
			foreach ( $entries as $entry ) {
				$callback = is_array( $entry ) ? ( $entry['function'] ?? null ) : null;
				if ( is_array( $callback )
					&& 2 === count( $callback )
					&& is_object( $callback[0] )
					&& ( $callback[1] ?? null ) === $method
					&& in_array( $callback[0], $updaters, true )
					&& is_callable( $callback ) ) {
					remove_filter( $hook_name, $callback, $priority );
				}
			}
		}
	}

	/** @return array<int|string, mixed> */
	private static function hook_callbacks( string $hook_name ): array {
		$hook = $GLOBALS['wp_filter'][ $hook_name ] ?? null;
		if ( ! is_object( $hook ) ) {
			return array();
		}
		$callbacks = get_object_vars( $hook )['callbacks'] ?? null;

		return is_array( $callbacks ) ? $callbacks : array();
	}

	private function is_post_self_update_blocked( string $type, string $identifier, string $key ): bool {
		return ( 'plugin' === $type && $this->is_self_plugin_identifier( $identifier ) )
			|| $this->post_self_update_inventory_unavailable
			|| isset( $this->post_self_update_managed_keys[ $key ] );
	}

	/**
	 * Fail closed on managed or repeated self updates once Booster replaces itself,
	 * and short-circuit ordinary packages without triggering lazy autoloads.
	 *
	 * @param array{type: 'plugin'|'theme', identifier: string} $target
	 */
	private function post_self_update_guard( mixed $reply, array $target, string $key, bool $multi_target_bulk = false ): mixed {
		if ( $reply instanceof \WP_Error ) {
			return $reply;
		}
		if ( ! $this->is_post_self_update_blocked( $target['type'], $target['identifier'], $key ) ) {
			return $reply;
		}
		$message = $multi_target_bulk && ! $this->is_self_plugin_target( $target )
			? self::multi_target_bulk_refusal_message()
			: null;

		return $this->native_update_error( 'unsupported_context', $message );
	}

	/**
	 * Log and record a secret-free native release refusal before returning the WordPress upgrader error.
	 *
	 * @param array{type: 'plugin'|'theme', identifier: string} $target
	 * @param array<string, int|string>|null                    $authority
	 */
	private function refuse_native_update(
		array $target,
		?array $authority,
		bool $is_switch,
		string $step,
		string $reason,
		bool $log = true,
		?string $message = null
	): \WP_Error {
		$provider = is_string( $authority['provider'] ?? null ) ? $authority['provider'] : null;
		if ( $log ) {
			BoosterLogger::log(
				$is_switch ? 'release switch refused' : 'native release update refused',
				$this->native_log_context(
					$target['type'],
					$target['identifier'],
					$provider,
					$is_switch ? 'release_switch' : 'native_release_update',
					$step,
					$reason
				)
			);
		}
		$this->record_native_activity( $is_switch ? 'package.switch' : 'package.update', $target['type'], $target['identifier'], $authority, 'rejected', $reason, self::native_activity_facts( $this->resolve_offered_version( $target['type'], $target['identifier'] ) ) );

		return $this->native_update_error( $reason, $message );
	}

	private function refuse_switch_pre_handoff( string $type, string $identifier, string $provider, string $outcome_code ): void {
		BoosterLogger::log(
			'release switch pre-handoff refused',
			$this->native_log_context( $type, $identifier, $provider, 'release_switch', 'admit_switch', $outcome_code )
		);
		$this->record_native_activity( 'package.switch', $type, $identifier, array( 'provider' => $provider ), 'rejected', 'release_switch_refused' );
	}

	/**
	 * @param array<string, int|string> $authority
	 * @param array<string, string>     $facts
	 */
	private function log_and_record_native_outcome( string $type, string $identifier, array $authority, bool $is_switch, string $log_message, string $log_outcome, string $activity_status, string $activity_code, ?string $source_code = null, array $facts = array() ): void {
		$provider = is_string( $authority['provider'] ?? null ) ? $authority['provider'] : null;
		BoosterLogger::log( $log_message, $this->native_log_context( $type, $identifier, $provider, $is_switch ? 'release_switch' : 'native_release_update', 'complete_native_mutation', $log_outcome, $source_code ) );
		$this->record_native_activity( $is_switch ? 'package.switch' : 'package.update', $type, $identifier, $authority, $activity_status, $activity_code, $facts );
	}

	private function record_pre_upgrader_install_outcome( string $type, string $identifier, bool $is_switch, string $outcome, ?string $report_code = null, ?string $offered_version = null ): void {
		$key       = self::key( $type, $identifier );
		$authority = $this->registered_authorities[ $key ] ?? null;
		$provider  = is_string( $authority['provider'] ?? null ) ? $authority['provider'] : null;
		$operation = $is_switch ? 'release_switch' : 'native_release_update';
		$refusal   = self::classify_native_refusal( $report_code );
		$refused   = null !== $refusal || in_array( $outcome, array( 'refused', 'confirmation_changed', 'release_older', 'candidate_descriptor_mismatch', 'policy_disabled', 'policy_forced_off', 'maintenance_active' ), true );
		if ( 'uncertain' === $outcome && null === $refusal ) {
			$status      = null;
			$code        = $is_switch ? 'release_switch.unconfirmed' : 'release_update.unconfirmed';
			$log_message = $is_switch ? 'release switch outcome uncertain' : 'native release update outcome uncertain';
		} elseif ( $refused ) {
			$status      = 'rejected';
			$code        = $is_switch ? 'release_switch_refused' : 'install_rejected';
			$log_message = $is_switch ? 'release switch refused' : 'native release update refused';
		} else {
			$status      = 'failed';
			$code        = $is_switch ? 'release_switch_failed' : 'install_failed';
			$log_message = $is_switch ? 'release switch did not complete' : 'native release update failed';
		}
		BoosterLogger::log( $log_message, $this->native_log_context( $type, $identifier, $provider, $operation, 'install_release', $refusal ?? $outcome ) );
		$this->record_native_activity( $is_switch ? 'package.switch' : 'package.update', $type, $identifier, $authority, $status, $code, self::native_activity_facts( $offered_version, $refusal ?? $report_code ) );
	}

	/**
	 * Best-effort Activity recording for native release updates and Branch-to-Releases switches (#1823, #1871).
	 *
	 * @param array<string, int|string>|null $authority
	 * @param array<string, string>          $facts
	 */
	private function record_native_activity( string $operation, string $type, string $identifier, ?array $authority, ?string $status, string $code, array $facts = array() ): void {
		$key                                  = self::key( $type, $identifier );
		$this->native_activity_counts[ $key ] = ( $this->native_activity_counts[ $key ] ?? 0 ) + 1;
		if ( null === $this->activity ) {
			return;
		}
		$provider = is_string( $authority['provider'] ?? null ) ? $authority['provider'] : '';
		if ( '' === $provider ) {
			return;
		}
		try {
			\RAN\RepositoryProvider\ProviderCode::parse( $provider );
			[ $adoption_token, $repository ] = self::native_activity_adoption( $provider, $authority );
			$actor                           = function_exists( 'get_current_user_id' ) ? max( 0, (int) get_current_user_id() ) : 0;
			$message                         = self::native_activity_message( $operation, $code, $facts['offered_version'] ?? null );
			$id                              = $this->activity->begin(
				$provider,
				new \RAN\Activity\ActivityRequest( $operation, $repository, $type, $identifier ),
				array(
					'subject_type'     => $type,
					'subject_identity' => $identifier,
					'adoption_token'   => $adoption_token,
					'context'          => '',
					'purpose'          => null,
					'provenance'       => 'core',
					'actor'            => $actor,
				)
			);
			null === $status ? $this->activity->needs_attention( $id, $code, $message, $facts ) : $this->activity->complete( $id, $status, $code, $message, facts: $facts );
		} catch ( Throwable $failure ) {
			BoosterLogger::log_exception( 'Native release Activity not recorded.', $failure, $this->native_log_context( $type, $identifier, $provider, $operation, 'activity' ) );
		}
	}

	/** Return the closed refusal code when the updater reported a pre-mutation refusal, otherwise null. */
	private static function classify_native_refusal( ?string $code ): ?string {
		return is_string( $code ) && in_array( $code, self::NATIVE_REFUSAL_CODES, true ) ? $code : null;
	}

	/**
	 * Build bounded, allowlisted facts for a native release update or switch Activity row.
	 *
	 * @return array<string, string>
	 */
	private static function native_activity_facts( ?string $offered_version = null, ?string $diagnostic_code = null, ?string $source_code = null ): array {
		$facts = array();
		if ( is_string( $offered_version ) && 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,63}\z/D', $offered_version ) && ! \RAN\Deployment\CredentialShapedRef::matches( $offered_version ) ) {
			$facts['offered_version'] = $offered_version;
		}
		$codes = array(
			'diagnostic_code' => $diagnostic_code,
			'source_code'     => $source_code,
		);
		foreach ( $codes as $key => $candidate ) {
			$screened = is_string( $candidate ) ? ProviderFailure::normalize_source_code( $candidate ) : null;
			if ( null !== $screened ) {
				$facts[ $key ] = $screened;
			}
		}
		return $facts;
	}

	private function resolve_offered_version( string $type, string $identifier, ?RepositoryReleaseNativeTargetStatus $offer = null, ?string $previous = null ): string {
		$exact = self::$exact_installs[ self::key( $type, $identifier ) ] ?? null;
		if ( is_string( $exact ) && '' !== $exact ) {
			return $exact;
		}
		$offer ??= $this->status( $type, $identifier );
		foreach ( array( $offer?->offered_version, $offer?->candidate_package_header_version, $offer?->candidate_release_version ) as $candidate ) {
			if ( is_string( $candidate ) && '' !== $candidate ) {
				return $candidate;
			}
		}
		return self::cached_offer_version( $type, $identifier, $previous ?? ( $this->installed_version( $type, $identifier ) ?? '' ) );
	}

	/**
	 * Extract the current package adoption token and matching repository reference from an authority snapshot.
	 *
	 * @param array<string, int|string>|null $authority
	 * @return array{0: ?string, 1: ?RepositoryReference<string>}
	 */
	private static function native_activity_adoption( string $provider, ?array $authority ): array {
		$token         = is_string( $authority['adoption_token'] ?? null ) ? $authority['adoption_token'] : '';
		$repository    = is_string( $authority['repository'] ?? null ) ? $authority['repository'] : '';
		$repository_id = is_string( $authority['provider_repository_id'] ?? null ) ? $authority['provider_repository_id'] : '';
		if ( '' === $token || '' === trim( $repository ) || '' === $repository_id || ! AdoptionIdentity::matches( $token, $provider, $repository_id ) ) {
			return array( null, null );
		}
		$credential_id = is_string( $authority['credential_id'] ?? null ) && '' !== trim( $authority['credential_id'] )
			? $authority['credential_id']
			: null;
		$is_private    = 1 === (int) ( $authority['private'] ?? 0 );

		return array(
			$token,
			new RepositoryReference( $repository, $repository_id, $is_private, $credential_id ),
		);
	}

	private static function native_activity_message( string $operation, string $code, ?string $offered_version = null ): string {
		if ( ! function_exists( '__' ) ) {
			return '';
		}
		if ( 'package.switch' === $operation ) {
			return match ( $code ) {
				'release_enabled' => __( 'Switched package to published releases.', 'ran-booster' ),
				'release_switch.unconfirmed' => __( 'Switch to published releases could not be confirmed.', 'ran-booster' ),
				'release_switch_failed' => __( 'Switch to published releases did not complete.', 'ran-booster' ),
				'upgrader_failed' => __( 'Switch to published releases failed during WordPress installation.', 'ran-booster' ),
				default => __( 'Switch to published releases was refused before installation.', 'ran-booster' ),
			};
		}

		return match ( $code ) {
			'release_updated' => __( 'Installed published release update.', 'ran-booster' ),
			/* translators: %s: offered release version. */
			'release_update.unconfirmed' => null !== $offered_version ? sprintf( __( 'Update to %s may not have finished. Check the installed version.', 'ran-booster' ), $offered_version ) : __( 'The latest release update may not have finished. Check the installed version.', 'ran-booster' ),
			/* translators: %s: offered release version. */
			'install_failed', 'upgrader_failed' => null !== $offered_version ? sprintf( __( 'Update to %s failed.', 'ran-booster' ), $offered_version ) : __( 'The latest release update failed.', 'ran-booster' ),
			/* translators: %s: offered release version. */
			default => null !== $offered_version ? sprintf( __( 'Update to %s was refused.', 'ran-booster' ), $offered_version ) : __( 'The latest release update was refused.', 'ran-booster' ),
		};
	}

	/** @return array<string, string> */
	private function native_log_context(
		string $type,
		string $identifier,
		?string $provider,
		string $operation,
		string $step,
		?string $outcome_code = null,
		?string $source_code = null
	): array {
		$slug = in_array( $type, array( 'plugin', 'theme' ), true )
			? PackageDirectory::installed_slug( $type, $identifier )
			: '';

		return array_filter(
			array(
				'package_slug' => $slug,
				'provider'     => is_string( $provider ) ? $provider : '',
				'operation'    => $operation,
				'step'         => $step,
				'outcome_code' => $outcome_code ?? '',
				'source_code'  => $source_code ?? '',
			),
			static fn ( string $value ): bool => '' !== $value
		);
	}

	private function native_update_error( string $reason, ?string $message = null ): \WP_Error {
		$default = function_exists( '__' )
			? __( 'The managed package update is no longer authorized.', 'ran-booster' )
			: 'The managed package update is no longer authorized.';

		return new \WP_Error(
			'ran_booster_native_update_' . $reason,
			$message ?? $default
		);
	}

	private static function multi_target_bulk_refusal_message(): string {
		return function_exists( '__' )
			? __( 'Booster-managed release packages must be updated one at a time rather than in a bulk update.', 'ran-booster' )
			: 'Booster-managed release packages must be updated one at a time rather than in a bulk update.';
	}

	private function configuration_matches_package(
		string $type,
		string $identifier,
		ManagedReleaseConfiguration $configuration
	): bool {
		if ( 'theme' === $type ) {
			return $identifier === $configuration->package_root() && 'style.css' === $configuration->metadata_file();
		}

		return $identifier === $configuration->package_root() . '/' . $configuration->metadata_file();
	}

	private function metadata_path(
		string $type,
		ManagedReleaseConfiguration $configuration,
		?string $installed_identity = null
	): string {
		$root = 'plugin' === $type
			? ( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '' )
			// A theme in a secondary registered directory lives under its own root.
			: ( function_exists( 'get_theme_root' ) && null !== $installed_identity ? get_theme_root( $installed_identity ) : '' );
		if ( '' === $root || null === $installed_identity ) {
			throw new \RuntimeException( 'The managed release metadata root is unavailable.' );
		}

		return 'plugin' === $type
			? trailingslashit( $root ) . $installed_identity
			: trailingslashit( $root ) . $installed_identity . '/' . $configuration->metadata_file();
	}

	/** @internal Shared with the release-tracking facade; not an extension point. */
	public static function target_identity( string $type, string $identifier ): string {
		// A full identifier keeps its separator handling, then folds whole: the documented collision_key() exception.
		$identity = PackageDirectory::collision_key( str_replace( '\\', '/', $identifier ) );

		return 'plugin' === $type ? ltrim( $identity, '/' ) : $identity;
	}

	private static function key( string $type, string $identifier ): string {
		return $type . "\0" . $identifier;
	}
}
