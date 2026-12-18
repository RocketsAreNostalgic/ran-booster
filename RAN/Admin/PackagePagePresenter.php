<?php
/**
 * Presenter assembling view models for Managed Plugins and Managed Themes screens.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin;

use InvalidArgumentException;
use LogicException;
use RAN\Admin\Component\AdminActionNormalizer;
use RAN\Admin\Component\AdminPackageSourceChoiceNormalizer;
use RAN\Admin\Component\StatusBadge;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\PackageSourceGate;
use RAN\Logging\BoosterLogger;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderRegistry;
use Throwable;

/**
 * @internal Core plugin/theme page projection and shared-view vocabulary owner.
 */
final class PackagePagePresenter {

	/** @var array<string, string> Request-scoped install subfolder field error keyed by package type. */
	private static array $install_subdirectory_errors = array();

	/** @var array<string, array<string, mixed>> Request-scoped no-JS install lookup result keyed by package type. */
	private static array $install_lookup_results = array();

	/** @var array<string, string> Request-scoped older-build Connect stop commit keyed by package type. */
	private static array $connect_older = array();

	private function __construct(
		private readonly string $type,
		private readonly string $identifier_field,
		private readonly string $page_slug
	) {
	}

	/**
	 * Record or clear the request-scoped install-time subfolder field error for a package type (#928).
	 */
	public static function record_install_subdirectory_error( string $package_type, ?string $message ): void {
		if ( ! in_array( $package_type, array( 'plugin', 'theme' ), true ) ) {
			return;
		}
		if ( null === $message || '' === trim( $message ) ) {
			unset( self::$install_subdirectory_errors[ $package_type ] );
			return;
		}

		self::$install_subdirectory_errors[ $package_type ] = $message;
	}

	/**
	 * Read and clear any request-scoped install-time subfolder field error for this package type.
	 */
	public function take_install_subdirectory_error(): ?string {
		$message = self::$install_subdirectory_errors[ $this->type ] ?? null;
		unset( self::$install_subdirectory_errors[ $this->type ] );

		return $message;
	}

	/**
	 * Record or clear the request-scoped no-JS repository lookup result for a package type (#891).
	 *
	 * @param array<string, mixed>|null $result
	 */
	public static function record_install_lookup_result( string $package_type, ?array $result ): void {
		if ( ! in_array( $package_type, array( 'plugin', 'theme' ), true ) ) {
			return;
		}
		if ( null === $result ) {
			unset( self::$install_lookup_results[ $package_type ] );
			return;
		}

		self::$install_lookup_results[ $package_type ] = $result;
	}

	/**
	 * Read and clear any request-scoped no-JS repository lookup result for this package type.
	 *
	 * @return array<string, mixed>|null
	 */
	public function take_install_lookup_result(): ?array {
		$result = self::$install_lookup_results[ $this->type ] ?? null;
		unset( self::$install_lookup_results[ $this->type ] );

		return $result;
	}

	/** Record that this request's Connect stopped at an older branch build, before any file changed (#903). */
	public static function record_connect_older( string $package_type, string $commit = '' ): void {
		if ( in_array( $package_type, array( 'plugin', 'theme' ), true ) ) {
			self::$connect_older[ $package_type ] = 1 === preg_match( '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $commit ) ? $commit : '';
		}
	}

	/** Read and clear this request's older-build Connect stop commit for this package type, or null when none occurred. */
	public function take_connect_older(): ?string {
		if ( ! array_key_exists( $this->type, self::$connect_older ) ) {
			return null;
		}
		$commit = self::$connect_older[ $this->type ];
		unset( self::$connect_older[ $this->type ] );

		return $commit;
	}

	public static function plugin(): self {
		return new self(
			'plugin',
			'file',
			'ran-booster-plugins'
		);
	}

	public static function theme(): self {
		return new self(
			'theme',
			'stylesheet',
			'ran-booster-themes'
		);
	}

	public function get_type(): string {
		return $this->type;
	}

	public function get_singular_label(): string {
		return 'plugin' === $this->type
			? _x( 'Plugin', 'Managed package type singular label', 'ran-booster' )
			: _x( 'Theme', 'Managed package type singular label', 'ran-booster' );
	}

	public function get_plural_label(): string {
		return 'plugin' === $this->type
			? _x( 'Plugins', 'Managed package type plural label', 'ran-booster' )
			: _x( 'Themes', 'Managed package type plural label', 'ran-booster' );
	}

	public function get_identifier_field(): string {
		return $this->identifier_field;
	}

	public function get_page_slug(): string {
		return $this->page_slug;
	}

	public function get_create_page_slug(): string {
		return $this->page_slug . '-create';
	}

	public function get_admin_url(): string {
		return is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
	}

	public function get_action( string $operation ): string {
		if ( ! in_array( $operation, array( 'install', 'edit', 'update', 'unlink', 'unlink-delete', 'bulk' ), true ) ) {
			throw new InvalidArgumentException( 'Unsupported package action.' );
		}

		return $operation . '-' . $this->type;
	}

	/**
	 * Read WordPress's currently active theme stylesheet and parent template once per render.
	 *
	 * @return array{stylesheet: string, template: string}
	 */
	public static function active_theme_state(): array {
		if ( function_exists( 'get_stylesheet' ) && function_exists( 'get_template' ) ) {
			return array(
				'stylesheet' => (string) get_stylesheet(),
				'template'   => (string) get_template(),
			);
		}
		if ( function_exists( 'wp_get_theme' ) ) {
			$theme = wp_get_theme();

			return array(
				'stylesheet' => (string) $theme->get_stylesheet(),
				'template'   => (string) $theme->get_template(),
			);
		}

		return array(
			'stylesheet' => '',
			'template'   => '',
		);
	}

	/**
	 * Resolve a managed plugin or theme's WordPress activation state for list and edit screens (#892).
	 *
	 * @param array{stylesheet: string, template: string}|null $active_theme Pre-read active theme pair for lists.
	 * @return array{active: bool, label: string, intent: 'stable'|'informational'|'none'}
	 */
	public static function wordpress_state( string $type, string $identifier, ?array $active_theme = null ): array {
		if ( 'plugin' === $type ) {
			$active = '' !== $identifier && function_exists( 'is_plugin_active' ) && is_plugin_active( $identifier );

			return array(
				'active' => $active,
				'label'  => $active ? __( 'Active', 'ran-booster' ) : __( 'Inactive', 'ran-booster' ),
				'intent' => $active ? 'stable' : 'none',
			);
		}

		$theme  = $active_theme ?? self::active_theme_state();
		$active = '' !== $identifier && $theme['stylesheet'] === $identifier;
		$parent = ! $active && '' !== $identifier && $theme['template'] === $identifier;

		return array(
			'active' => $active,
			'label'  => $active
				? __( 'Active', 'ran-booster' )
				: ( $parent ? __( 'Parent of active', 'ran-booster' ) : __( 'Inactive', 'ran-booster' ) ),
			'intent' => $active
				? 'stable'
				: ( $parent ? 'informational' : 'none' ),
		);
	}

	/**
	 * Whether an Automatic Branch package on a push-capable site has no signed push on record.
	 *
	 * Uses only verified push delivery evidence (never ping timestamps); returns false when
	 * delivery evidence is unavailable so absence is never guessed.
	 */
	public static function awaiting_first_push(
		string $source,
		string $policy,
		bool $receiver_ready,
		bool $delivery_evidence_available,
		?string $verified_push_at
	): bool {
		return PackageSource::BRANCH->value === $source
			&& DeploymentPolicy::AUTOMATIC->value === $policy
			&& $receiver_ready
			&& $delivery_evidence_available
			&& ( null === $verified_push_at || '' === trim( $verified_push_at ) );
	}

	/**
	 * The list's one Reinstall rule, shared by its rows and the progress poll that settles them.
	 *
	 * @param array<string, mixed>|null $provider The package's provider-list row; null when it is not registered.
	 * @return array{credential: array<string, mixed>|null, provider_can_deploy: bool, credential_available: bool, can_run: bool, in_progress: bool, needs_attention: bool, disabled_reason: string, settled_reason: string}
	 */
	public static function reinstall_eligibility( Package $package, ?array $provider, ?DeploymentAttempt $latest, bool $working_copy = false ): array {
		return PackageStatusProjection::reinstall_eligibility( $package, $provider, $latest, $working_copy );
	}

	/**
	 * Shared reason shown when commit actions are disabled for a version-controlled working copy.
	 */
	public static function working_copy_disabled_reason(): string {
		return __( 'This is a version-controlled working copy. Update it with your version-control tools.', 'ran-booster' );
	}

	/**
	 * The saved-package snapshot a package form submits; a submit that no longer matches the package is refused.
	 *
	 * @return array<string, string>
	 */
	public static function expected_package_fields( Package $package ): array {
		return array(
			'expected_provider'               => (string) $package->get_provider_code(),
			'expected_provider_repository_id' => (string) ( $package->get_provider_repository_id() ?? '' ),
			'expected_repository'             => (string) $package->get_repository(),
			'expected_branch'                 => (string) $package->get_branch(),
			'expected_credential_id'          => $package->get_credential_id(),
			'expected_subdirectory'           => (string) $package->get_subdirectory(),
			'expected_private'                => $package->get_private() ? '1' : '0',
			'expected_package_slug'           => (string) $package->get_slug(),
			'expected_deployment_policy'      => $package->get_deployment_policy()->value,
			'expected_source'                 => $package->get_source()->value,
			'expected_adoption_token'         => (string) AdoptionIdentity::of( $package ),
			'expected_source_revision'        => (string) $package->get_source_revision(),
		);
	}

	/**
	 * Internal admin URL to a provider's Booster settings tab when valid and authorised.
	 */
	public static function provider_settings_url(
		string $admin_url,
		string $provider_code,
		bool $provider_available = true
	): ?string {
		$provider_code = trim( $provider_code );
		if ( '' === $provider_code
			|| ! $provider_available
			|| ! current_user_can( 'manage_options' ) ) {
			return null;
		}

		return add_query_arg(
			array(
				'page' => 'ran-booster',
				'tab'  => rawurlencode( $provider_code ),
			),
			$admin_url
		);
	}

	/**
	 * Internal admin URL to a repository's Booster detail screen when valid and authorised.
	 */
	public static function repository_detail_url(
		string $admin_url,
		string $provider_code,
		string $repository_id,
		bool $provider_available = true
	): ?string {
		$provider_code = trim( $provider_code );
		$repository_id = AdminRoutes::repository_id( $repository_id );
		if ( '' === $provider_code
			|| '' === $repository_id
			|| ! $provider_available
			|| ! current_user_can( 'manage_options' ) ) {
			return null;
		}

		return add_query_arg(
			array(
				'page'       => 'ran-booster',
				'tab'        => rawurlencode( $provider_code ),
				'panel'      => 'repositories',
				'repository' => rawurlencode( $repository_id ),
			),
			$admin_url
		);
	}

	/**
	 * Internal admin URL to a repository's Push-to-Deploy card when valid and authorised.
	 */
	public static function push_to_deploy_url(
		string $admin_url,
		string $provider_code,
		string $repository_id,
		bool $provider_available = true
	): ?string {
		$repository_url = self::repository_detail_url( $admin_url, $provider_code, $repository_id, $provider_available );

		return null === $repository_url ? null : $repository_url . '#ran-booster-repository-webhook-heading';
	}

	/**
	 * @param array<string, Package>|list<Package> $packages
	 * @param list<array<string, mixed>> $package_providers
	 * @param array{search: string, provider: string, source: string, policy: string, attention: string} $package_list_state
	 * @param array<string, array{receiver_ready: bool, available: bool, deliveries: array<string, string>}> $push_delivery_evidence
	 * @param array<string, array<string, mixed>|null>|callable(Package): (array<string, mixed>|null) $branch_check_evidence
	 * @param array<string, array<string, string>> $provider_restore_args
	 * @param array<string, string> $package_return_args
	 * @param list<string> $conflicted_providers
	 * @return array<string, mixed>
	 */
	public function index(
		array $packages,
		array $package_providers,
		array $package_list_state,
		DeploymentAdminPresenter $deployments,
		array $push_delivery_evidence = array(),
		array|callable $branch_check_evidence = array(),
		array $provider_restore_args = array(),
		array $package_return_args = array(),
		array $conflicted_providers = array()
	): array {
		$package_provider_options = $this->provider_filter_options( $packages, $package_providers );
		if ( '' !== $package_list_state['provider']
			&& ! in_array( $package_list_state['provider'], array_column( $package_provider_options, 'code' ), true )
		) {
			$package_list_state['provider'] = '';
		}
		$managed = array_values( array_filter( $packages, static fn ( mixed $package ): bool => $package instanceof Package ) );
		$failed  = $deployments->failed_update_identifiers( $managed, $this->type );
		if ( null === $failed && 'failed' === $package_list_state['attention'] ) {
			// Unreadable Activity is never "none failed": its option is disabled and the filter dropped.
			$package_list_state['attention'] = '';
		}
		$paused              = array_values( array_map( static fn ( Package $package ): mixed => $package->get_identifier(), array_filter( $managed, static fn ( Package $package ): bool => PackageSourceGate::pauses_package( $package ) ) ) );
		$filtered_packages   = $this->filter_packages( $packages, $package_list_state, $package_provider_options, $failed ?? array(), $paused );
		$awaiting_first_push = array();
		foreach ( $filtered_packages as $package ) {
			$provider_code     = (string) ( $package->get_provider_code() ?? '' );
			$provider_evidence = $push_delivery_evidence[ $provider_code ] ?? null;
			if ( ! is_array( $provider_evidence ) ) {
				continue;
			}
			$repository_id    = AdminRoutes::repository_id( $package->get_provider_repository_id() );
			$verified_push_at = '' !== $repository_id && is_string( $provider_evidence['deliveries'][ $repository_id ] ?? null )
				? $provider_evidence['deliveries'][ $repository_id ]
				: null;
			if ( self::awaiting_first_push(
				$package->get_source()->value,
				$package->get_deployment_policy()->value,
				true === $provider_evidence['receiver_ready'],
				true === $provider_evidence['available'],
				$verified_push_at
			) ) {
				$awaiting_first_push[] = (string) $package->get_identifier();
			}
		}

		$working_copies                 = array_values( array_map( static fn ( Package $package ): mixed => $package->get_identifier(), array_filter( $filtered_packages, fn ( Package $package ): bool => $this->is_working_copy( $package ) ) ) );
		$package_activity               = $deployments->package_activity( $filtered_packages, $this->type );
		$package_extension_rows         = $this->extension_rows( $filtered_packages );
		$package_extension_actions      = $this->extension_actions( $filtered_packages );
		$resolved_branch_check_evidence = array();
		if ( is_callable( $branch_check_evidence ) ) {
			foreach ( $filtered_packages as $package ) {
				if ( PackageSource::BRANCH !== $package->get_source() ) {
					continue;
				}
				$identifier = (string) $package->get_identifier();
				try {
					$resolved_branch_check_evidence[ $identifier ] = $branch_check_evidence( $package );
				} catch ( Throwable ) {
					$resolved_branch_check_evidence[ $identifier ] = null;
				}
			}
		} else {
			$resolved_branch_check_evidence = $branch_check_evidence;
		}
		$providers_by_code  = array_column( $package_providers, null, 'code' );
		$active_theme_state = 'plugin' === $this->type ? null : self::active_theme_state();
		$settings_linked    = current_user_can( 'manage_options' );
		$activity_items     = is_array( $package_activity['items'] ?? null ) ? $package_activity['items'] : array();
		$package_rows       = array();
		foreach ( $filtered_packages as $package ) {
			$identifier                  = (string) $package->get_identifier();
			$provider_code               = (string) ( $package->get_provider_code() ?? '' );
			$package_rows[ $identifier ] = PackageStatusProjection::list_row(
				$package,
				$this,
				$providers_by_code[ $provider_code ] ?? null,
				$provider_restore_args,
				is_array( $activity_items[ $identifier ] ?? null ) ? $activity_items[ $identifier ] : array(),
				is_array( $package_extension_rows[ $identifier ] ?? null ) ? $package_extension_rows[ $identifier ] : array(),
				is_array( $package_extension_actions[ $identifier ] ?? null ) ? $package_extension_actions[ $identifier ] : array(),
				in_array( $package->get_identifier(), $paused, true ),
				in_array( $identifier, $awaiting_first_push, true ),
				in_array( $package->get_identifier(), $working_copies, true ),
				is_array( $resolved_branch_check_evidence[ $identifier ] ?? null ) ? $resolved_branch_check_evidence[ $identifier ] : null,
				$active_theme_state,
				$package_return_args,
				$settings_linked,
				in_array( $provider_code, $conflicted_providers, true )
			);
		}

		return array(
			'packages'                      => $filtered_packages,
			'package_list_total'            => count( $packages ),
			'package_list_state'            => $package_list_state,
			'package_attention_enabled'     => null !== $failed,
			'package_paused'                => $paused,
			'package_awaiting_first_push'   => $awaiting_first_push,
			'package_working_copies'        => $working_copies,
			'package_provider_options'      => $package_provider_options,
			'package_view'                  => $this,
			'package_providers'             => $package_providers,
			'package_activity'              => $package_activity,
			'package_branch_check_evidence' => $resolved_branch_check_evidence,
			'package_extension_rows'        => $package_extension_rows,
			'package_extension_actions'     => $package_extension_actions,
			'package_rows'                  => $package_rows,
		);
	}

	/**
	 * @template TProviderSettings of array<string, mixed>
	 * @param TProviderSettings $package_provider_settings
	 * @param array<string, mixed>|null $package_branch_readiness
	 * @param array<string, mixed>|null $submitted_package
	 * @param array<string, string> $package_return_args
	 * @return array{
	 *   package_provider_settings: TProviderSettings, package_branch_readiness: array<string, mixed>|null,
	 *   package: Package, package_view: self, package_extension_panels: list<string>, package_source: array<string, mixed>,
	 *   package_paused: bool, package_working_copy: bool,
	 *   package_confirm_action: ?array{
	 *     kind: string,
	 *     heading: string,
	 *     descriptions: list<string>,
	 *     confirm_label: string,
	 *     cancel_url: string,
	 *     form_action: string,
	 *     hidden_fields: array<string, string>
	 *   },
	 *   package_edit_projection: array<string, mixed>
	 * }
	 */
	public function edit(
		Package $package,
		array $package_provider_settings,
		?array $package_branch_readiness,
		string $requested_source_view,
		bool $open_advanced = false,
		?DeploymentAttemptRepository $attempts = null,
		?array $submitted_package = null,
		?string $repository_branch_check_outcome = null,
		array $package_return_args = array(),
		?\RAN\Admin\ReleaseManagement\ReleaseManagementControls $release_management = null,
		bool $repository_identity_conflict = false,
		?ProviderRegistry $providers = null
	): array {
		$package_source                    = $this->source_composition( 'edit', $requested_source_view, $package, $open_advanced );
		$deployed_evidence                 = $this->deployed_evidence( $package, $attempts );
		$package_source['deployed_commit'] = $deployed_evidence['commit'];
		$package_source['deployed_at']     = $deployed_evidence['deployed_at'];
		$package_source['release_summary'] = $this->release_update_source_summary( $package, $release_management );
		$package_paused                    = PackageSourceGate::pauses_package( $package );
		$package_working_copy              = $this->is_working_copy( $package );

		return array(
			'package_provider_settings' => $package_provider_settings,
			'package_branch_readiness'  => $package_branch_readiness,
			'package'                   => $package,
			'package_view'              => $this,
			'package_extension_panels'  => $this->extension_panels( $package ),
			'package_source'            => $package_source,
			'package_paused'            => $package_paused,
			'package_working_copy'      => $package_working_copy,
			'package_confirm_action'    => $this->confirm_action( $package, $release_management ),
			'package_edit_projection'   => PackageStatusProjection::edit(
				$package,
				$this,
				$package_provider_settings,
				$package_branch_readiness,
				$package_source,
				$package_paused,
				$package_return_args,
				$submitted_package,
				$repository_branch_check_outcome,
				$repository_identity_conflict,
				$deployed_evidence['latest'],
				$package_working_copy,
				$providers
			),
		);
	}

	/**
	 * Resolve any verified server-rendered no-JS confirmation step for this package edit route.
	 *
	 * @return array{
	 *   kind: string,
	 *   heading: string,
	 *   descriptions: list<string>,
	 *   confirm_label: string,
	 *   cancel_url: string,
	 *   form_action: string,
	 *   hidden_fields: array<string, string>
	 * }|null
	 */
	private function confirm_action(
		Package $package,
		?\RAN\Admin\ReleaseManagement\ReleaseManagementControls $release_management
	): ?array {
		if ( null === $release_management ) {
			return null;
		}
		try {
			$projection = $this->projection( $package );

			return $release_management->package_confirm_action(
				$this->type,
				$projection,
				$projection->settings_url()
			);
		} catch ( Throwable $failure ) {
			$this->log_failure( 'package confirmation projection unavailable', 'package_confirm_action', $failure );
			return null;
		}
	}

	/**
	 * Preview sentence shown before saving a Branch package with a changed branch.
	 *
	 * @param 'disabled'|'paused'|'working_copy'|null $blocked_reason
	 */
	public static function branch_change_preview_summary( string $target_branch, string $saved_branch, ?string $deployed_commit = null, ?string $blocked_reason = null ): string {
		if ( 'disabled' === $blocked_reason ) {
			return __( 'Updates are set to Disabled, so changing the branch cannot be saved or installed. Change Updates to Manual or Automatic to install another branch.', 'ran-booster' );
		}
		if ( 'paused' === $blocked_reason ) {
			return __( 'Branch updates are paused by a site setting, so changing the branch cannot be saved or installed right now.', 'ran-booster' );
		}
		if ( 'working_copy' === $blocked_reason ) {
			return __( 'This package is a version-controlled working copy, so Booster cannot install another branch on save. Update it through its version-control workflow.', 'ran-booster' );
		}
		$target = trim( $target_branch );
		$commit = is_string( $deployed_commit ) && '' !== trim( $deployed_commit ) ? trim( $deployed_commit ) : null;
		if ( '' === $target ) {
			return null !== $commit
				? sprintf(
					/* translators: 1: currently stored branch name, 2: short deployed commit hash. */
					__( "Saving installs the repository's default branch now, replacing %1\$s @ %2\$s.", 'ran-booster' ),
					$saved_branch,
					$commit
				)
				: sprintf(
					/* translators: %s: currently stored branch name. */
					__( "Saving installs the repository's default branch now, replacing %s.", 'ran-booster' ),
					$saved_branch
				);
		}

		return null !== $commit
			? sprintf(
				/* translators: 1: target branch name, 2: currently stored branch name, 3: short deployed commit hash. */
				__( 'Saving installs the %1$s branch now, replacing %2$s @ %3$s.', 'ran-booster' ),
				$target,
				$saved_branch,
				$commit
			)
			: sprintf(
				/* translators: 1: target branch name, 2: currently stored branch name. */
				__( 'Saving installs the %1$s branch now, replacing %2$s.', 'ran-booster' ),
				$target,
				$saved_branch
			);
	}

	/**
	 * Normalize a repository subdirectory input for edit-preview comparison without rejecting invalid draft text.
	 *
	 * Mirrors PackageDirectory::normalize() trimming and single trailing-slash stripping while leaving
	 * leading or extra slashes intact so invalid paths never match a stored subdirectory.
	 */
	public static function normalize_preview_subdirectory( string $subdirectory ): string {
		$trimmed = trim( $subdirectory );
		if ( '' === $trimmed ) {
			return '';
		}

		return ! str_starts_with( $trimmed, '/' ) && str_ends_with( $trimmed, '/' )
			? substr( $trimmed, 0, -1 )
			: $trimmed;
	}

	/**
	 * Preview sentence shown before saving a Branch package with a changed subdirectory only.
	 */
	public static function subdirectory_change_preview_summary( string $target_subdirectory ): string {
		$target = self::normalize_preview_subdirectory( $target_subdirectory );
		if ( '' === $target ) {
			return __( 'Saving updates the subdirectory to the repository root. It takes effect on the next deploy.', 'ran-booster' );
		}

		return sprintf(
			/* translators: %s: target repository subdirectory. */
			__( 'Saving updates the subdirectory to %s. It takes effect on the next deploy.', 'ran-booster' ),
			$target
		);
	}

	/**
	 * @template TProviderSettings of array<string, mixed>
	 * @param TProviderSettings $package_provider_settings
	 * @return array{
	 *   package_provider_settings: TProviderSettings, package_view: self, explicit_provider: bool,
	 *   open_repository_picker: bool, package_source: array<string, mixed>, managed_package_identifier: string|null,
	 *   package_branch_paused: bool
	 * }
	 */
	public function create(
		array $package_provider_settings,
		bool $explicit_provider,
		bool $open_repository_picker,
		string $requested_source_view,
		?string $managed_package_identifier = null,
		bool $open_advanced = false
	): array {
		return array(
			'package_provider_settings'  => $package_provider_settings,
			'package_view'               => $this,
			'explicit_provider'          => $explicit_provider,
			'open_repository_picker'     => $open_repository_picker,
			'package_source'             => $this->source_composition( 'create', $requested_source_view, null, $open_advanced ),
			'managed_package_identifier' => $managed_package_identifier,
			'package_branch_paused'      => PackageSourceGate::pauses( PackageSource::BRANCH ),
		);
	}

	/**
	 * @template TProviderSettings of array<string, mixed>
	 * @param TProviderSettings $package_provider_settings
	 * @return array{
	 *   package_provider_settings: TProviderSettings, package_view: self, explicit_provider: bool,
	 *   open_repository_picker: false, package_mutation_available: false
	 * }
	 */
	public function unavailable_create( array $package_provider_settings, bool $explicit_provider ): array {
		return array(
			'package_provider_settings'  => $package_provider_settings,
			'package_view'               => $this,
			'explicit_provider'          => $explicit_provider,
			'open_repository_picker'     => false,
			'package_mutation_available' => false,
		);
	}

	/**
	 * @param array<string, Package>|list<Package> $packages
	 * @param list<array<string, mixed>> $package_providers
	 * @return list<array{code: string, label: string}>
	 */
	private function provider_filter_options( array $packages, array $package_providers ): array {
		$provider_labels = array();
		foreach ( $package_providers as $provider ) {
			if ( is_string( $provider['code'] ?? null ) && is_string( $provider['label'] ?? null ) ) {
				$provider_labels[ $provider['code'] ] = $provider['label'];
			}
		}

		$options = array();
		foreach ( $packages as $package ) {
			if ( ! $package instanceof Package ) {
				continue;
			}
			$code = (string) ( $package->get_provider_code() ?? '' );
			if ( '' !== $code && ! isset( $options[ $code ] ) ) {
				$options[ $code ] = array(
					'code'  => $code,
					'label' => $provider_labels[ $code ] ?? $code,
				);
			}
		}

		uasort( $options, static fn ( array $left, array $right ): int => strnatcasecmp( $left['label'], $right['label'] ) );

		return array_values( $options );
	}

	/**
	 * @param array<string, Package>|list<Package> $packages
	 * @param array{search: string, provider: string, source: string, policy: string, attention: string} $state
	 * @param list<array{code: string, label: string}> $provider_options
	 * @param list<string> $failed Identifiers whose decisive update outcome is failed or needs review.
	 * @param list<mixed> $paused Identifiers paused by a site setting.
	 * @return list<Package>
	 */
	private function filter_packages( array $packages, array $state, array $provider_options, array $failed, array $paused ): array {
		$provider_labels = array_column( $provider_options, 'label', 'code' );
		$search          = strtolower( $state['search'] );

		return array_values(
			array_filter(
				$packages,
				static function ( mixed $package ) use ( $state, $provider_labels, $search, $failed, $paused ): bool {
					if ( ! $package instanceof Package ) {
						return false;
					}

					$provider = (string) ( $package->get_provider_code() ?? '' );
					if ( '' !== $state['provider'] && $provider !== $state['provider'] ) {
						return false;
					}
					if ( '' !== $state['source'] && $package->get_source()->value !== $state['source'] ) {
						return false;
					}
					if ( '' !== $state['policy'] && $package->get_deployment_policy()->value !== $state['policy'] ) {
						return false;
					}
					if ( '' !== $state['attention'] && ! in_array( $package->get_identifier(), 'paused' === $state['attention'] ? $paused : $failed, true ) ) {
						return false;
					}
					if ( '' === $search ) {
						return true;
					}

					return str_contains(
						strtolower(
							implode(
								"\n",
								array(
									$package->get_display_name(),
									(string) $package->get_identifier(),
									(string) $package->get_repository(),
									$provider,
									$provider_labels[ $provider ] ?? '',
									(string) $package->get_branch(),
								)
							)
						),
						$search
					);
				}
			)
		);
	}

	/** @return array<string, array<string, mixed>> */
	public function get_source_choice_defaults( string $page_url, bool $fallback = false, string $mode = 'edit' ): array {
		if ( 'create' === $mode ) {
			return array(
				'branch'        => array(
					'key'               => 'branch',
					'heading'           => __( 'Branch', 'ran-booster' ),
					'description'       => __( "Follows the repository's default branch.", 'ran-booster' ),
					'url'               => add_query_arg( 'source_view', 'branch', $page_url ),
					'disabled'          => false,
					'hydrated'          => true,
					'client_hydratable' => false,
				),
				'release_asset' => array(
					'key'               => 'release_asset',
					'heading'           => __( 'Releases', 'ran-booster' ),
					'description'       => __( 'Install from published releases.', 'ran-booster' ),
					'url'               => '',
					'disabled'          => true,
					'hydrated'          => false,
					'client_hydratable' => false,
				),
			);
		}

		return array(
			'branch'        => array(
				'key'               => 'branch',
				'heading'           => __( 'Branch', 'ran-booster' ),
				'description'       => __( 'Deploy the saved branch, manually or on Push-to-Deploy.', 'ran-booster' ),
				'url'               => add_query_arg( 'source_view', 'branch', $page_url ),
				'disabled'          => false,
				'hydrated'          => true,
				'client_hydratable' => false,
			),
			'release_asset' => array(
				'key'               => 'release_asset',
				'heading'           => __( 'Releases', 'ran-booster' ),
				'description'       => $fallback
					? __( 'Install verified packages from a supported Git provider\'s published releases.', 'ran-booster' )
					: __( 'Install published releases.', 'ran-booster' ),
				'url'               => '',
				'disabled'          => true,
				'hydrated'          => false,
				'client_hydratable' => false,
			),
		);
	}

	/**
	 * @return array{
	 *   choices: array<string, array<string, mixed>>,
	 *   advanced_sections: list<string>,
	 *   advanced_summary: string,
	 *   advanced_summary_projection: array{
	 *     heading: string,
	 *     badges: list<array{label: string}>,
	 *     status: string
	 *   },
	 *   selected: string,
	 *   current: string,
	 *   advanced_open: bool,
	 *   unavailable: bool
	 * }
	 */
	private function source_composition( string $mode, string $requested, ?Package $package = null, bool $open_advanced = false ): array {
		$projection = null === $package ? null : $this->projection( $package );
		$page_url   = null === $projection
			? add_query_arg( 'page', $this->get_create_page_slug(), $this->get_admin_url() )
			: $projection->settings_url();
		$base       = $this->get_source_choice_defaults( $page_url, false, $mode );
		if ( null !== $package && PackageSource::BRANCH !== $package->get_source() && PackageSourceGate::pauses( PackageSource::BRANCH ) ) {
			// Returning a release package to its branch would be refused.
			$base['branch']['disabled']    = true;
			$base['branch']['description'] = __( 'Updates are paused by a site setting.', 'ran-booster' );
		}

		try {
			$choices = ( new AdminPackageSourceChoiceNormalizer() )->normalize(
				apply_filters(
					'ran_booster_admin_package_source_choices',
					$base,
					$mode,
					$this->type,
					$projection,
					$page_url
				)
			);
		} catch ( Throwable $failure ) {
			$choices = ( new AdminPackageSourceChoiceNormalizer() )->normalize( $base );
			$this->log_failure( 'package source choices unavailable', 'package_source_choices', $failure );
		}

		$current  = null === $package ? PackageSource::BRANCH->value : $package->get_source()->value;
		$selected = null === $package ? PackageSource::BRANCH->value : $current;
		if ( null !== $package
			&& PackageSource::RELEASE_ASSET->value !== $current
			&& isset( $choices[ $requested ] )
			&& ! $choices[ $requested ]['disabled']
			&& ( PackageSource::BRANCH->value === $current || $choices[ $current ]['hydrated'] ) ) {
			$selected = $requested;
		}

		return array(
			'choices'                     => $choices,
			'advanced_sections'           => $this->advanced_source_sections( $mode, $selected, $projection, $page_url ),
			'advanced_summary'            => $this->advanced_source_summary( $mode, $selected, $choices, $projection, $package ),
			'advanced_summary_projection' => $this->advanced_source_summary_projection( $mode, $selected, $package, $projection ),
			'selected'                    => $selected,
			'current'                     => $current,
			'advanced_open'               => $open_advanced,
			'unavailable'                 => PackageSource::BRANCH->value !== $current
				&& ( ! isset( $choices[ $current ] ) || ! $choices[ $current ]['hydrated'] ),
		);
	}

	/** @return list<string> */
	private function advanced_source_sections(
		string $mode,
		string $selected,
		?AdminPackageProjection $projection,
		string $page_url
	): array {
		$buffer_level = ob_get_level();
		ob_start();
		try {
			do_action(
				'ran_booster_admin_package_advanced_source_sections',
				$mode,
				$this->type,
				$selected,
				$projection,
				$page_url
			);
			$content = (string) ob_get_clean();

			return '' === trim( $content ) ? array() : array( $content );
		} catch ( Throwable $failure ) {
			$this->clean_buffer( $buffer_level );
			$this->log_failure( 'advanced package source section unavailable', 'advanced_package_source_section', $failure );
		}

		return array();
	}

	/** @param array<string, array<string, mixed>> $choices */
	private function advanced_source_summary(
		string $mode,
		string $selected,
		array $choices,
		?AdminPackageProjection $projection,
		?Package $package
	): string {
		$source_label = is_string( $choices[ $selected ]['heading'] ?? null )
			? $choices[ $selected ]['heading']
			: __( 'Update source', 'ran-booster' );
		$summary      = PackageSource::BRANCH->value === $selected
			? sprintf(
				/* translators: 1: source label, 2: branch. */
				__( '%1$s · %2$s', 'ran-booster' ),
				$source_label,
				null !== $package && '' !== (string) $package->get_branch()
					? (string) $package->get_branch()
					: __( 'repository default', 'ran-booster' )
			)
			: $source_label;

		try {
			$filtered = apply_filters(
				'ran_booster_admin_package_advanced_source_summary',
				$summary,
				$mode,
				$this->type,
				$selected,
				$projection
			);
			if ( is_string( $filtered ) ) {
				$filtered = trim( wp_strip_all_tags( $filtered, true ) );
				if ( '' !== $filtered && strlen( $filtered ) <= 180 ) {
					return $filtered;
				}
			}
		} catch ( Throwable $failure ) {
			$this->log_failure( 'advanced package source summary unavailable', 'advanced_package_source_summary', $failure );
		}

		return $summary;
	}

	/**
	 * @return array{heading:string,badges:list<array{label:string}>,status:string}
	 */
	private function advanced_source_summary_projection(
		string $mode,
		string $selected,
		?Package $package,
		?AdminPackageProjection $projection
	): array {
		$source  = 'edit' === $mode && null !== $package
			? $package->get_source()->value
			: $selected;
		$heading = PackageSource::BRANCH->value === $source
			? __( 'Branch', 'ran-booster' )
			: __( 'Releases', 'ran-booster' );
		$badges  = array();
		$status  = '';
		if ( 'edit' === $mode && null !== $package ) {
			if ( PackageSource::BRANCH->value === $source && null !== $projection ) {
				$subdirectory = trim( $projection->subdirectory() );
				if ( '' !== $subdirectory ) {
					$badges[] = array(
						'label' => $subdirectory,
					);
				}
				$status = __( 'Active', 'ran-booster' );
			} elseif ( PackageSource::RELEASE_ASSET->value === $source ) {
				$badges[] = array(
					'label' => PackageStatusProjection::release_track_label( 'stable', true ),
				);
				$status   = __( 'Active', 'ran-booster' );
			}
		} elseif ( 'create' === $mode && PackageSource::RELEASE_ASSET->value === $selected ) {
			$badges[] = array(
				'label' => __( 'Stable', 'ran-booster' ),
			);
		}

		try {
			$baseline = apply_filters(
				'ran_booster_admin_package_advanced_source_summary_projection',
				array(
					'heading' => $heading,
					'badges'  => $badges,
					'status'  => $status,
				),
				$mode,
				$this->type,
				$selected,
				$projection
			);
		} catch ( Throwable $failure ) {
			$this->log_failure( 'advanced package source summary projection unavailable', 'advanced_package_source_summary_projection', $failure );

			return array(
				'heading' => $heading,
				'badges'  => $badges,
				'status'  => $status,
			);
		}

		if ( is_array( $baseline ) && isset( $baseline['heading'] ) && is_string( $baseline['heading'] ) ) {
			$validated_heading = trim( wp_strip_all_tags( $baseline['heading'], true ) );
			if ( '' === $validated_heading || strlen( $validated_heading ) > 80 ) {
				return array(
					'heading' => $heading,
					'badges'  => $badges,
					'status'  => $status,
				);
			}
			if ( is_array( $baseline['badges'] ) ) {
				$validated = array();
				foreach ( $baseline['badges'] as $badge ) {
					$label = is_array( $badge ) && is_string( $badge['label'] ?? null )
						? trim( wp_strip_all_tags( $badge['label'], true ) )
						: '';
					if ( '' !== $label && strlen( $label ) <= 255 && count( $validated ) < 3 ) {
						$validated[] = array(
							'label' => $label,
						);
					}
				}
				$badges = $validated;
			} else {
				$badges = array();
			}
			$validated_status = is_string( $baseline['status'] ?? null )
				? trim( wp_strip_all_tags( $baseline['status'], true ) )
				: '';
			return array(
				'heading' => $validated_heading,
				'badges'  => $badges,
				'status'  => strlen( $validated_status ) <= 40 ? $validated_status : '',
			);
		}

		return array(
			'heading' => $heading,
			'badges'  => $badges,
			'status'  => $status,
		);
	}

	/** @return list<string> */
	private function extension_panels( Package $package ): array {
		$projection   = $this->projection( $package );
		$buffer_level = ob_get_level();
		ob_start();
		try {
			do_action( 'ran_booster_admin_package_settings_sections', $projection, $projection->settings_url() );
			$content = (string) ob_get_clean();

			return '' === trim( $content ) ? array() : array( $content );
		} catch ( Throwable $failure ) {
			$this->clean_buffer( $buffer_level );
			$this->log_failure( 'package settings action unavailable', 'package_settings_action', $failure );
		}

		return array();
	}

	/**
	 * @param array<string, Package>|list<Package> $packages
	 * @return array<string, array{badges: list<array{label: string, tone: string}>, status: string, channel?: 'stable'|'prerelease', core_release_error?: bool}>
	 */
	private function extension_rows( array $packages ): array {
		if ( array() === $packages ) {
			return array();
		}

		$projections = array();
		$base_rows   = array();
		foreach ( $packages as $package ) {
			if ( $package instanceof Package ) {
				$projection                               = $this->projection( $package );
				$projections[ $projection->identifier() ] = $projection;
				$base_rows[ $projection->identifier() ]   = array(
					'badges' => array(),
					'status' => '',
				);
			}
		}

		ReleaseManagementControls::take_core_management_rows( $this->type );
		$presented = null;
		try {
			$presented = apply_filters( 'ran_booster_admin_package_management_rows', $base_rows, $this->type, $projections );
		} catch ( Throwable $failure ) {
			$this->log_failure( 'package management filter unavailable', 'package_management_filter', $failure );
		}
		$core_rows = ReleaseManagementControls::take_core_management_rows( $this->type );
		$valid_map = is_array( $presented );
		if ( ( ! $valid_map && null !== $presented ) || ( $valid_map && array_diff_key( $presented, $base_rows ) !== array() ) ) {
			$this->log_failure( 'package management filter unavailable', 'package_management_filter', new LogicException( 'Package management rows must preserve projected keys.' ) );
		}

		// Isolate add-on mutations per field and badge, keeping Core's release row authoritative over add-ons.
		$normalized = array();
		foreach ( $projections as $identifier => $projection ) {
			$core_row = null;
			if ( isset( $core_rows[ $identifier ] ) ) {
				try {
					$core_input                     = array_intersect_key( $core_rows[ $identifier ], array_flip( array( 'badges', 'status', 'channel' ) ) );
					$core_row                       = $this->normalize_extension_rows( array( $identifier => $core_input ), $projections, array( $identifier => $base_rows[ $identifier ] ) )[ $identifier ];
					$core_row['core_release_error'] = $core_rows[ $identifier ]['core_release_error'];
				} catch ( Throwable $failure ) {
					$this->log_failure( 'package management filter unavailable', 'package_management_filter', $failure );
				}
			}

			$addon_row = null;
			if ( $valid_map ) {
				if ( ! array_key_exists( $identifier, $presented ) ) {
					$this->log_failure( 'package management filter unavailable', 'package_management_filter', new LogicException( 'Package management filters must preserve every projected package row.' ) );
				} else {
					$addon_row = $this->normalize_extension_row( $presented[ $identifier ], false );
				}
			}

			if ( null !== $core_row ) {
				$merged_badges = $core_row['badges'];
				foreach ( $addon_row['badges'] ?? array() as $badge ) {
					if ( count( $merged_badges ) < 20 && ! in_array( $badge, $merged_badges, true ) ) {
						$merged_badges[] = $badge;
					}
				}
				$merged  = array(
					'badges'             => $merged_badges,
					'status'             => '' !== $core_row['status'] ? $core_row['status'] : ( $addon_row['status'] ?? '' ),
					'core_release_error' => $core_row['core_release_error'],
				);
				$channel = $core_row['channel'] ?? ( $addon_row['channel'] ?? null );
				if ( null !== $channel ) {
					$merged['channel'] = $channel;
				}
				$normalized[ $identifier ] = $merged;
			} elseif ( null !== $addon_row ) {
				if ( PackageSource::RELEASE_ASSET->value === $projection->source() ) {
					$addon_row['core_release_error'] = false;
				}
				$normalized[ $identifier ] = $addon_row;
			}
		}

		return $normalized;
	}

	/**
	 * @param array<string, Package>|list<Package> $packages
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	private function extension_actions( array $packages ): array {
		$actions    = array();
		$normalizer = new AdminActionNormalizer();

		foreach ( $packages as $package ) {
			if ( ! $package instanceof Package ) {
				continue;
			}
			$projection = $this->projection( $package );
			$identifier = $projection->identifier();
			ReleaseManagementControls::take_core_management_actions( $this->type, $identifier );
			$presented = null;
			try {
				$presented = apply_filters( 'ran_booster_admin_package_management_actions', array(), $this->type, $projection );
			} catch ( Throwable $failure ) {
				$this->log_failure( 'package management actions unavailable', 'package_management_actions', $failure );
			}
			$core_actions = ReleaseManagementControls::take_core_management_actions( $this->type, $identifier );
			if ( null !== $presented && ! is_array( $presented ) ) {
				$this->log_failure( 'package management actions unavailable', 'package_management_actions', new LogicException( 'Administration actions must be a keyed array.' ) );
			}

			// Isolate validation per action entry and keep Core's release actions authoritative over add-ons.
			$normalized = array();
			foreach ( $core_actions + ( is_array( $presented ) ? $presented : array() ) as $action_key => $action_entry ) {
				try {
					$normalized += $normalizer->normalize( array( $action_key => $action_entry ) );
				} catch ( Throwable $failure ) {
					$this->log_failure( 'package management actions unavailable', 'package_management_actions', $failure );
				}
			}
			if ( array() !== $normalized || is_array( $presented ) ) {
				$actions[ $identifier ] = $normalized;
			}
		}

		return $actions;
	}

	/**
	 * @param mixed $presented
	 * @param array<string, AdminPackageProjection> $projections
	 * @param array<string, array{badges: array<mixed>, status: string}> $base_rows
	 * @return array<string, array{badges: list<array{label: string, tone: string}>, status: string, channel?: 'stable'|'prerelease'}>
	 */
	private function normalize_extension_rows( mixed $presented, array $projections, array $base_rows ): array {
		if ( ! is_array( $presented ) ) {
			throw new LogicException( 'Package management rows must be a keyed array.' );
		}
		if ( array_diff_key( $presented, $base_rows ) !== array()
			|| array_diff_key( $base_rows, $presented ) !== array() ) {
			throw new LogicException( 'Package management filters must preserve every projected package row.' );
		}

		$normalized = array();
		foreach ( $presented as $identifier => $row ) {
			if ( ! is_string( $identifier ) || ! isset( $projections[ $identifier ] ) ) {
				throw new LogicException( 'Package management rows may address only projected packages.' );
			}
			$normalized[ $identifier ] = $this->normalize_extension_row( $row, true );
		}

		return $normalized;
	}

	/**
	 * Normalize one management row; strict mode throws LogicException, isolated mode logs and drops only the invalid entry.
	 *
	 * @return ($strict is true ? array{badges: list<array{label: string, tone: string}>, status: string, channel?: 'stable'|'prerelease'} : array{badges: list<array{label: string, tone: string}>, status: string, channel?: 'stable'|'prerelease'}|null)
	 */
	private function normalize_extension_row( mixed $row, bool $strict ): ?array {
		$fail = function ( string $message ) use ( $strict ): void {
			$error = new LogicException( $message );
			if ( $strict ) {
				throw $error;
			}
			$this->log_failure( 'package management filter unavailable', 'package_management_filter', $error );
		};
		if ( ! is_array( $row ) ) {
			$fail( 'Package management rows may address only projected packages.' );
			return null;
		}
		if ( array_diff( array_keys( $row ), array( 'badges', 'status', 'channel' ) ) !== array() ) {
			$fail( 'Package management rows may contain only badges, status and channel.' );
		}

		$badges           = array();
		$presented_badges = $row['badges'] ?? array();
		if ( ! is_array( $presented_badges ) || count( $presented_badges ) > 20 ) {
			$fail( 'Package management badges must be a bounded list.' );
		}
		if ( is_array( $presented_badges ) ) {
			foreach ( $presented_badges as $badge ) {
				if ( count( $badges ) >= 20 ) {
					break;
				}
				if ( ! is_array( $badge )
					|| ! is_string( $badge['label'] ?? null )
					|| '' === trim( $badge['label'] )
					|| strlen( $badge['label'] ) > 96
					|| 1 === preg_match( '/[\x00-\x1F\x7F]/', $badge['label'] )
					|| ! is_string( $badge['tone'] ?? null )
					|| ! isset( StatusBadge::INTENTS[ $badge['tone'] ] ) ) {
					$fail( 'Package management badges must be bounded display values.' );
					continue;
				}
				$badges[] = array(
					'label' => $badge['label'],
					'tone'  => $badge['tone'],
				);
			}
		}

		$status = '';
		if ( isset( $row['status'] ) ) {
			if ( ! is_string( $row['status'] ) ) {
				$fail( 'Package management status must be a string.' );
			} elseif ( strlen( trim( $row['status'] ) ) > 255 || 1 === preg_match( '/[\x00-\x1F\x7F]/', trim( $row['status'] ) ) ) {
				$fail( 'Package management status must be bounded.' );
			} else {
				$status = trim( $row['status'] );
			}
		}

		$normalized_row = array(
			'badges' => $badges,
			'status' => $status,
		);
		if ( array_key_exists( 'channel', $row ) && '' !== $row['channel'] && null !== $row['channel'] ) {
			if ( is_string( $row['channel'] ) && in_array( $row['channel'], array( 'stable', 'prerelease' ), true ) ) {
				$normalized_row['channel'] = $row['channel'];
			} else {
				$fail( 'Package management channel must be a known release track.' );
			}
		}

		return $normalized_row;
	}

	private function projection( Package $package ): AdminPackageProjection {
		$subdirectory = is_string( $package->get_subdirectory() )
			? trim( $package->get_subdirectory() )
			: '';
		return new AdminPackageProjection(
			$this->type,
			(string) $package->get_identifier(),
			$package->get_display_name(),
			(string) ( $package->get_provider_code() ?? '' ),
			$package->get_source()->value,
			$package->get_source_revision(),
			$package->get_deployment_policy()->value,
			add_query_arg(
				array(
					'page'    => $this->page_slug,
					'package' => rawurlencode( (string) $package->get_identifier() ),
				),
				$this->get_admin_url()
			),
			$subdirectory,
			(string) $package->get_branch()
		);
	}

	public static function deployed_commit_from_attempt( Package $package, ?DeploymentAttempt $last_successful ): ?string {
		if ( PackageSource::BRANCH !== $package->get_source() || ! $last_successful instanceof DeploymentAttempt ) {
			return null;
		}
		$data = $last_successful->safe_data();
		if ( PackageSource::BRANCH->value !== ( $data['package_source'] ?? null )
			|| ! hash_equals( (string) $package->get_branch(), $last_successful->get_request()->configured_branch ) ) {
			return null;
		}
		$resolved_ref = $data['resolved_ref'] ?? null;

		return is_string( $resolved_ref ) && 1 === preg_match( '/\A[0-9a-f]{7,64}\z/i', $resolved_ref )
			? substr( $resolved_ref, 0, 7 )
			: null;
	}

	public static function reinstall_confirm_context( string $branch, ?string $deployed_commit ): string {
		$branch_label = '' !== trim( $branch ) ? trim( $branch ) : __( 'repository default', 'ran-booster' );
		$commit       = is_string( $deployed_commit ) && '' !== trim( $deployed_commit ) ? trim( $deployed_commit ) : null;
		if ( null !== $commit ) {
			return sprintf(
				/* translators: 1: repository branch name, 2: short deployed commit hash. */
				__( 'Installed: %1$s @ %2$s', 'ran-booster' ),
				$branch_label,
				$commit
			);
		}

		return sprintf(
			/* translators: %s: repository branch name. */
			__( '%s · not deployed by Booster yet', 'ran-booster' ),
			$branch_label
		);
	}

	/**
	 * @return array{installed_version:string,channel:'stable'|'prerelease',update_available:bool}|null
	 */
	private function release_update_source_summary(
		Package $package,
		?\RAN\Admin\ReleaseManagement\ReleaseManagementControls $release_management
	): ?array {
		if ( null === $release_management || PackageSource::RELEASE_ASSET !== $package->get_source() ) {
			return null;
		}
		try {
			return $release_management->package_update_source_summary(
				$this->type,
				$this->projection( $package )
			);
		} catch ( Throwable $failure ) {
			$this->log_failure( 'release update source summary unavailable', 'release_update_source_summary', $failure );
			return null;
		}
	}

	/**
	 * Resolve the last successful Branch deployment commit, finished timestamp, and latest attempt without adding stored state.
	 *
	 * @return array{commit: ?string, deployed_at: ?string, latest: ?DeploymentAttempt}
	 */
	private function deployed_evidence( Package $package, ?DeploymentAttemptRepository $attempts = null ): array {
		$empty = array(
			'commit'      => null,
			'deployed_at' => null,
			'latest'      => null,
		);
		if ( PackageSource::BRANCH !== $package->get_source() ) {
			return $empty;
		}
		$adoption_token = AdoptionIdentity::of( $package );
		if ( null === $adoption_token ) {
			return $empty;
		}
		try {
			$slug = (string) $package->get_slug();
			if ( '' === $slug ) {
				return $empty;
			}
			$repository = $attempts ?? new DeploymentAttemptRepository();
			$summary    = $repository->package_activity_summary( $this->type, $slug, $adoption_token );
		} catch ( Throwable ) {
			return $empty;
		}

		$latest          = $summary['latest'] instanceof DeploymentAttempt ? $summary['latest'] : null;
		$last_successful = $summary['last_successful'] instanceof DeploymentAttempt ? $summary['last_successful'] : null;
		$commit          = self::deployed_commit_from_attempt( $package, $last_successful );
		$deployed_at     = null;
		if ( null !== $commit && $last_successful instanceof DeploymentAttempt ) {
			$data        = $last_successful->safe_data();
			$finished_at = $data['finished_at'] ?? null;
			if ( is_string( $finished_at ) && '' !== trim( $finished_at ) ) {
				$deployed_at = trim( $finished_at );
			}
		}

		return array(
			'commit'      => $commit,
			'deployed_at' => $deployed_at,
			'latest'      => $latest,
		);
	}

	private function is_working_copy( Package $package ): bool {
		return PackageMutationGuard::is_working_copy_identifier( $this->type, (string) $package->get_identifier() );
	}

	private function clean_buffer( int $buffer_level ): void {
		while ( ob_get_level() > $buffer_level ) {
			ob_end_clean();
		}
	}

	private function log_failure( string $message, string $step, Throwable $failure ): void {
		BoosterLogger::log_exception(
			$message,
			$failure,
			array(
				'source'    => 'admin',
				'step'      => $step,
				'operation' => $this->type,
			)
		);
	}
}
