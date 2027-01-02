<?php
/**
 * Admin request controllers and nonce boundaries for published release management.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\ReleaseManagement;

use RAN\WordPress\ManagedReleaseSourceBridge;
use RAN\WordPress\SwitchToReleasesCheckStore;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingReadService;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\AdminPackageProjection;
use RAN\Admin\PackageDisplayProjection;
use RAN\Secrets\CredentialAuthority;
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Admin\Interaction\AdminHttpTransport;
use RAN\PackageConnectionEligibility;
use RAN\PackageRepositoryRequestResolver;
use RAN\Admin\ProviderTabLinks;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\PackageSourceGate;
use RAN\PackageSource;
use RAN\RepositoryProvider\Admin\MetadataRules;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\Storage\RepositorySourceGuard;
use Throwable;

/**
 * @internal Fixed Core placement for repository release capabilities.
 * @phpstan-import-type StoredSwitchCheckRecord from SwitchToReleasesCheckStore
 * @phpstan-import-type ReturnOption from ReleaseSwitchWorkflowController
 * @phpstan-import-type ReturnLookupResult from ReleaseSwitchWorkflowController
 * @phpstan-import-type SwitchError from ReleaseSwitchWorkflowController
 */
final class ReleaseManagementControls {
	private const string RESULT_QUERY_KEY         = 'ran_booster_release_result';
	private const string RESULT_SUCCESS_QUERY_KEY = 'ran_booster_release_success';
	private const string RESULT_TYPE_QUERY_KEY    = 'ran_booster_release_type';
	private const string RESULT_PACKAGE_QUERY_KEY = 'ran_booster_release_package';
	private const string RESULT_NONCE_QUERY_KEY   = 'ran_booster_release_result_nonce';
	private const string RESULT_NONCE_ACTION      = 'ran-booster-result-';
	private const string CHANNEL_QUERY_KEY        = 'ran_booster_release_channel';
	private const string REASON_QUERY_KEY         = 'ran_booster_release_reason';
	private const string DETAIL_QUERY_KEY         = 'ran_booster_release_detail';
	private const string OTHER_PROVIDER_QUERY_KEY = 'ran_booster_release_other_provider';
	private const string OTHER_REPO_QUERY_KEY     = 'ran_booster_release_other_repository';

	private const array DIALOG_HOST_HEADERS = array(
		'HX-Retarget' => '#ran-booster-release-dialog-host',
		'HX-Reselect' => 'unset',
		'HX-Reswap'   => 'innerHTML',
	);

	/** @var array<string, string> Non-secret Create form fields carried on failed prospective release install redirects. */
	private const array RETURN_FORM_QUERY_KEYS = array(
		'provider'          => 'provider',
		'repository'        => 'return_repository',
		'credential_id'     => 'return_credential_id',
		'deployment_policy' => 'return_deployment_policy',
	);

	/** @var \Closure(string, array<string, mixed>, string): ProspectiveReleaseResult */
	private readonly \Closure $read_candidates;
	/** @var (\Closure(string, string): ?array{available:bool,state:'needs_review'|'failed'|'refused'|null,record:?array<string,int|string|null>})|null */
	private readonly ?\Closure $last_update_outcome;
	private readonly ReleaseTrackingOperations $tracking;
	private readonly ManagedReleaseBrowserOperations $managed_browser;
	private readonly ReleaseManagementDisplay $display;
	private readonly ReleaseSwitchWorkflowController $switch_workflow;
	private readonly RepositorySourceGuard $source_guard;

	/** @var \Closure(): bool */
	private \Closure $updates_forced_off;

	/** @var list<string> Refresh outcomes where the provider responded without auth, rate-limit, unreachable, or 404 errors. */
	private const array IDENTITY_CHECKABLE_REFRESH_CODES = array(
		'release_current',
		'release_update_available',
		'refresh_current_while_off',
		'refresh_newer_while_off',
	);

	/** @var array{type: string, identifier: string, revision: int, state: array{confirm_result: array{outcome: 'current'|'renamed'|'different'|'unavailable', repository?: string, repository_id?: string}|null, persisted_repository_id: string, stored_deployment_policy: ?string, blocked: bool, notice_id: string}}|null */
	private ?array $request_repository_state = null;

	/** @var array<string, array<string, array{badges: list<array{label: string, tone: string}>, status: string, channel?: 'stable'|'prerelease', core_release_error: bool}>> */
	private static array $core_management_rows = array();

	/** @var array<string, array<string, array<string, array<string, mixed>>>> */
	private static array $core_management_actions = array();

	/** @var array{id: string, summary: string, content: callable(): void}|null */
	private static ?array $core_documentation_section = null;

	/**
	 * @param callable(string, array<string, mixed>, string): ProspectiveReleaseResult                                          $read_candidates
	 * @param (callable(): bool)|null                                                                                           $updates_forced_off
	 * @param (callable(string,string):(array{id:int,status:string,reason:string,checked_at:int,rejections?:list<string>}|false|null))|null $last_check The stored release check reader.
	 * @param (callable(string):bool)|null                                                                                      $return_branch_lister_available
	 * @param (callable(string,string,int):array{success:bool,status:int,data:array<string,mixed>})|null                        $return_branch_list
	 * @param (callable(string,string):?array{provider:string,credential_id:?string})|null                                      $package_credential_context
	 * @param (callable(string,string):?array{available:bool,state:'needs_review'|'failed'|'refused'|null,record:?array<string,int|string|null>})|null $last_update_outcome Passive persisted release update outcome reader.
	 */
	public function __construct(
		private readonly NativeReleaseTrackingFacade $releases,
		private readonly NativeProspectiveReleaseFacade $prospective,
		callable $read_candidates,
		?RepositorySourceGuard $source_guard = null,
		private readonly ?ProviderTabLinks $links = null,
		?callable $updates_forced_off = null,
		?callable $last_check = null,
		?callable $return_branch_lister_available = null,
		?callable $return_branch_list = null,
		?callable $package_credential_context = null,
		?callable $last_update_outcome = null
	) {
		$this->read_candidates     = \Closure::fromCallable( $read_candidates );
		$this->last_update_outcome = null === $last_update_outcome ? null : \Closure::fromCallable( $last_update_outcome );
		$this->display             = new ReleaseManagementDisplay();
		$this->tracking            = new ReleaseTrackingOperations( $releases, $last_check );
		$this->managed_browser     = new ManagedReleaseBrowserOperations( $releases );
		$this->source_guard        = $source_guard ?? new RepositorySourceGuard();
		$this->updates_forced_off  = null === $updates_forced_off ? static fn (): bool => PackageMutationGuard::file_mods_disabled() : \Closure::fromCallable( $updates_forced_off );
		$this->switch_workflow     = new ReleaseSwitchWorkflowController(
			$releases,
			$this->tracking,
			$this->managed_browser,
			$this->display,
			$this->links,
			$this->updates_forced_off,
			$return_branch_lister_available,
			$return_branch_list,
			$package_credential_context
		);
	}

	/**
	 * Wire Core's optional RepositoryBranchLister capability check and branch lister (#1505).
	 *
	 * @internal
	 * @param (\Closure(string): bool)|null $available
	 * @param (\Closure(string, string, int): array{success: bool, status: int, data: array<string, mixed>})|null $lister
	 */
	public static function configure_branch_lister( ?\Closure $available, ?\Closure $lister ): void {
		ReleaseSwitchWorkflowController::configure_branch_lister( $available, $lister );
	}

	/** Whether a Releases check outcome permits a conditional identity check when a local conflict exists. */
	public static function is_identity_checkable_refresh_code( string $code ): bool {
		return in_array( $code, self::IDENTITY_CHECKABLE_REFRESH_CODES, true );
	}

	/** Action string signing the GET-landing conditional identity check after a Releases Check now. */
	public static function release_identity_check_nonce_action( string $type, string $identifier, int $revision, string $token ): string {
		return 'ran_booster_release_identity_' . hash( 'sha256', $type . "\0" . $identifier . "\0" . $revision . "\0" . $token );
	}

	/**
	 * Supply the current request's conditional repository confirmation and changed-repository state.
	 *
	 * @param array{outcome: 'current'|'renamed'|'different'|'unavailable', repository?: string, repository_id?: string}|null $confirm_result
	 * @param array{blocked: bool, notice_id: string}|null $changed_state Precomputed state from PackageStatusProjection::repository_changed_state().
	 */
	public function set_request_repository_confirm(
		string $type,
		string $identifier,
		int $revision,
		?array $confirm_result,
		string $persisted_repository_id = '',
		?string $stored_deployment_policy = null,
		?array $changed_state = null
	): void {
		$resolved                       = $changed_state ?? \RAN\Admin\PackageStatusProjection::repository_changed_state( $confirm_result );
		$this->request_repository_state = array(
			'type'       => $type,
			'identifier' => $identifier,
			'revision'   => $revision,
			'state'      => array(
				'confirm_result'           => $confirm_result,
				'persisted_repository_id'  => $persisted_repository_id,
				'stored_deployment_policy' => $stored_deployment_policy,
				'blocked'                  => $resolved['blocked'],
				'notice_id'                => $resolved['notice_id'],
			),
		);
	}

	public function register(): void {
		add_filter( 'ran_booster_admin_package_management_rows', array( $this, 'filter_management_rows' ), 10, 3 );
		add_filter( 'ran_booster_admin_package_management_actions', array( $this, 'filter_management_actions' ), 10, 3 );
		add_filter( 'ran_booster_admin_package_source_choices', array( $this, 'filter_source_choices' ), 10, 5 );
		add_filter( 'ran_booster_admin_package_advanced_source_summary', array( $this, 'filter_advanced_source_summary' ), 10, 5 );
		add_filter( 'ran_booster_admin_package_advanced_source_summary_projection', array( $this, 'filter_advanced_source_summary_projection' ), 10, 5 );
		add_filter( 'ran_booster_documentation_sections_before_about', array( $this, 'filter_documentation_sections' ), 10, 3 );
		add_action( 'ran_booster_admin_package_advanced_source_sections', array( $this, 'render_advanced_source_section' ), 10, 5 );
		add_action( 'ran_booster_admin_update_source_actions', array( $this, 'render_update_source_actions' ), 10, 5 );
		add_action( 'admin_notices', array( $this, 'render_operation_notice' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_prospective_assets' ) );

		add_action( 'admin_post_ran_booster_release_enable', array( $this, 'handle_enable' ) );
		add_action( 'admin_post_ran_booster_release_refresh', array( $this, 'handle_refresh' ) );
		add_action( 'admin_post_ran_booster_release_return_to_branch', fn () => $this->handle_admin_post( 'return_to_branch' ) );
		add_action( 'admin_post_ran_booster_release_change_channel', array( $this, 'handle_change_channel' ) );
		add_action( 'admin_post_ran_booster_release_switch_check', array( $this, 'handle_switch_check_post' ) );
		add_action( 'admin_post_ran_booster_release_install', array( $this, 'handle_prospective_install' ) );
		add_action( 'admin_post_ran_booster_release_install_chosen', fn () => $this->handle_admin_post( 'install_chosen' ) );
		add_action( 'admin_post_ran_booster_release_list_candidates', fn () => $this->send_htmx( $this->process_prospective_list_htmx_request( $this->post_request() ) ) );
		add_action( 'admin_post_ran_booster_release_inspect', fn () => $this->send_htmx( $this->process_prospective_inspect_htmx_request( $this->post_request() ) ) );
		add_action( 'admin_post_ran_booster_release_switch_preflight', fn () => $this->send_htmx( $this->process_switch_preflight_htmx_request( $this->post_request() ) ) );
		add_action( 'admin_post_ran_booster_branch_return_preflight', fn () => $this->send_htmx( $this->process_return_preflight_htmx_request( $this->post_request() ) ) );
		add_action( 'admin_post_ran_booster_branch_return_lookup', fn () => $this->send_htmx( $this->process_return_branch_lookup_htmx_request( $this->post_request() ) ) );
		add_action( 'admin_post_ran_booster_branch_return_list', fn () => $this->send_htmx( $this->process_return_branch_list_htmx_request( $this->post_request() ) ) );
		add_action( 'admin_post_ran_booster_managed_release_list', fn () => $this->send_htmx( $this->process_managed_release_list_htmx_request( $this->post_request() ) ) );
		add_action( 'admin_post_ran_booster_managed_release_inspect', fn () => $this->send_htmx( $this->process_managed_release_inspect_htmx_request( $this->post_request() ) ) );
	}

	/**
	 * Consume Core's release row snapshot for a package surface so add-on filter mutations cannot drop or override it.
	 *
	 * @internal
	 * @return array<string, array{badges: list<array{label: string, tone: string}>, status: string, channel?: 'stable'|'prerelease', core_release_error: bool}>
	 */
	public static function take_core_management_rows( string $surface ): array {
		$rows = self::$core_management_rows[ $surface ] ?? array();
		unset( self::$core_management_rows[ $surface ] );
		return $rows;
	}

	/**
	 * @internal
	 * @return array<string, array<string, mixed>>
	 */
	public static function take_core_management_actions( string $surface, string $identifier ): array {
		$actions = self::$core_management_actions[ $surface ][ $identifier ] ?? array();
		unset( self::$core_management_actions[ $surface ][ $identifier ] );
		return $actions;
	}

	/**
	 * Consume Core's published-release documentation snapshot so add-on filter mutations cannot drop or override it.
	 *
	 * @internal
	 * @return array{id: string, summary: string, content: callable(): void}|null
	 */
	public static function take_core_documentation_section(): ?array {
		$section                          = self::$core_documentation_section;
		self::$core_documentation_section = null;
		return $section;
	}

	/**
	 * @param array<string, mixed> $rows
	 * @param list<object>         $packages
	 * @return array<string, mixed>
	 */
	public function filter_management_rows( array $rows, string $surface, array $packages ): array {
		$coordinates = ReleaseSwitchWorkflowController::request_boundary( fn (): array => $this->management_coordinates( $surface, $rows, $packages ), array() );
		if ( array() === $coordinates ) {
			return $rows;
		}
		$statuses       = ReleaseSwitchWorkflowController::request_boundary(
			fn (): array => $this->tracking->statuses( $surface, $coordinates['identifiers'], $coordinates['revisions'], PackageSource::RELEASE_ASSET->value ),
			array()
		);
		$core_presented = ReleaseSwitchWorkflowController::request_boundary(
			fn (): array => $this->display->present_management( array_fill_keys( $coordinates['identifiers'], array() ), $surface, $packages, $statuses ),
			array()
		);
		$snapshot       = array();
		foreach ( $core_presented as $identifier => $core_row ) {
			$core_badges = array();
			foreach ( is_array( $core_row['badges'] ?? null ) ? $core_row['badges'] : array() as $badge ) {
				if ( is_array( $badge ) && is_string( $badge['label'] ?? null ) && is_string( $badge['tone'] ?? null ) ) {
					$core_badges[] = array(
						'label' => $badge['label'],
						'tone'  => $badge['tone'],
					);
				}
			}
			$core_status = is_string( $core_row['status'] ?? null ) ? $core_row['status'] : '';
			$channel     = in_array( $core_row['channel'] ?? null, array( 'stable', 'prerelease' ), true ) ? $core_row['channel'] : null;
			if ( array() === $core_badges && '' === $core_status && null === $channel ) {
				continue;
			}
			$snapshot[ $identifier ] = array(
				'badges'             => $core_badges,
				'status'             => $core_status,
				'core_release_error' => in_array( 'error', array_column( $core_badges, 'tone' ), true ),
			) + ( null !== $channel ? array( 'channel' => $channel ) : array() );
		}
		if ( array() !== $snapshot ) {
			self::$core_management_rows[ $surface ] = $snapshot;
		}
		foreach ( $snapshot as $identifier => $entry ) {
			$merged = is_array( $rows[ $identifier ] ?? null ) ? $rows[ $identifier ] : array();
			if ( isset( $entry['channel'] ) ) {
				$merged['channel'] = $entry['channel'];
			}
			if ( '' !== $entry['status'] ) {
				$merged['status'] = $entry['status'];
			}
			$existing = is_array( $merged['badges'] ?? null ) ? $merged['badges'] : array();
			if ( array() !== $entry['badges'] || array() !== $existing ) {
				$merged['badges'] = array_merge( $entry['badges'], $existing );
			}
			$rows[ $identifier ] = $merged;
		}

		return $rows;
	}

	/**
	 * @param array<string, array<string, mixed>> $actions
	 * @return array<string, array<string, mixed>>
	 */
	public function filter_management_actions( array $actions, string $surface, object $package ): array {
		$status       = $this->package_status( $package );
		$action       = null !== $status ? $this->package_nonce_action( 'refresh', $package ) : null;
		$nonce        = null === $action ? null : wp_create_nonce( $action );
		$core_actions = ReleaseSwitchWorkflowController::request_boundary( fn (): array => $this->display->present_management_actions( array(), $surface, $package, $status, $nonce ), array() );
		if ( $package instanceof PackageDisplayProjection && array() !== $core_actions ) {
			self::$core_management_actions[ $surface ][ $package->identifier() ] = $core_actions;
		}

		return $actions + $core_actions;
	}

	/**
	 * Hydrate Core's published-release source choice without replacing its layout.
	 *
	 * @param array<string, array<string, mixed>> $choices
	 * @return array<string, array<string, mixed>>
	 */

	public function filter_source_choices(
		array $choices,
		string $mode,
		string $type,
		?object $package,
		string $page_url
	): array {
		unset( $type );
		if ( ! isset( $choices['release_asset'] ) ) {
			return $choices;
		}

		$choices['release_asset'] = array_merge(
			$choices['release_asset'],
			array(
				'heading'           => __( 'Releases', 'ran-booster' ),
				'description'       => 'create' === $mode
					? __( 'Install from published releases.', 'ran-booster' )
					: __( 'Install published releases.', 'ran-booster' ),
				'url'               => 'edit' === $mode ? add_query_arg( 'source_view', 'release_asset', $page_url ) : '',
				'disabled'          => 'create' === $mode,
				'hydrated'          => true,
				'client_hydratable' => 'create' === $mode,
			)
		);
		if ( 'edit' === $mode && $package instanceof PackageDisplayProjection ) {
			$status                    = $this->package_status( $package );
			$release_source_is_current = 'release_asset' === $package->source();
			if ( ! $release_source_is_current
				&& ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED === $status?->eligibility()->code() ) {
				$choices['release_asset']['description'] = __( 'Published releases require this plugin or theme to be at the repository root. This package uses a repository subdirectory, so continue using Branch deployments.', 'ran-booster' );
				$choices['release_asset']['disabled']    = true;
			} elseif ( ! $release_source_is_current
				&& false === $this->display->release_provider_supported( $package, $status ) ) {
				$choices['release_asset']['description'] = __( 'Published releases are not available for this Git provider.', 'ran-booster' );
				$choices['release_asset']['disabled']    = true;
			}
		}

		return $choices;
	}


	public function render_update_source_actions( string $current_source, string $selected_source, string $type = '', string $identifier = '', int $revision = 0 ): void {
		if ( 'release_asset' === $current_source && 'release_asset' === $selected_source ) {
			$status                 = $revision > 0 ? ReleaseSwitchWorkflowController::request_boundary( fn () => $this->tracking->status( $type, $identifier, $revision ), null ) : null;
			$repository_state       = $this->request_repository_state( $type, $identifier, $revision );
			$changed_blocked        = (bool) ( $repository_state['blocked'] ?? false );
			$changed_notice_id      = $changed_blocked ? ( $repository_state['notice_id'] ?? '' ) : '';
			$working_copy_blocked   = '' !== $type && '' !== $identifier && PackageMutationGuard::is_working_copy_identifier( $type, $identifier );
			$working_copy_notice_id = $working_copy_blocked ? 'ran-booster-working-copy-reason' : '';
			$updates_forced_off     = $this->switch_workflow->updates_forced_off_for_display();
			$nonce_actions          = null === $status ? array() : array(
				'list_candidates'   => ReleaseSwitchWorkflowController::request_boundary(
					fn (): string => $this->releases->nonce_action( 'list_candidates', $status->type(), $status->identifier(), $status->source_revision(), $status->channel() ),
					''
				),
				'inspect_candidate' => ReleaseSwitchWorkflowController::request_boundary(
					fn (): string => $this->releases->nonce_action( 'inspect_candidate', $status->type(), $status->identifier(), $status->source_revision(), $status->channel() ),
					''
				),
			);
			$review_available       = ! $changed_blocked && ! $working_copy_blocked && ReleaseManagementDisplay::managed_browser_enabled( $status, $nonce_actions );
			ReleaseSwitchWorkflowController::request_boundary(
				fn () => $this->display->render_update_source_actions(
					$status,
					$updates_forced_off,
					$review_available,
					'' !== $type ? $type : 'plugin',
					$changed_blocked,
					$changed_notice_id,
					$working_copy_blocked,
					$working_copy_notice_id
				),
				null
			);
		}
	}

	/**
	 * Return the request-scoped repository confirmation and changed state for this exact package target.
	 *
	 * @return array{confirm_result: array{outcome: 'current'|'renamed'|'different'|'unavailable', repository?: string, repository_id?: string}|null, persisted_repository_id: string, stored_deployment_policy: ?string, blocked: bool, notice_id: string}|null
	 */
	private function request_repository_state( string $type, string $identifier, int $revision ): ?array {
		return null !== $this->request_repository_state
			&& $this->request_repository_state['type'] === $type
			&& $this->request_repository_state['identifier'] === $identifier
			&& $this->request_repository_state['revision'] === $revision
			? $this->request_repository_state['state']
			: null;
	}

	/**
	 * Project display-safe release summary facts for the Update source card header (#894).
	 *
	 * @return array{installed_version:string,channel:'stable'|'prerelease',update_available:bool}|null
	 */
	public function package_update_source_summary( string $type, object $package ): ?array {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return null;
		}
		$status = $this->package_status( $package );
		if ( null === $status || 'release_asset' !== $status->source() || $type !== $status->type() ) {
			return null;
		}

		return array(
			'installed_version' => $status->installed_version(),
			'channel'           => 'prerelease' === $status->channel() ? 'prerelease' : 'stable',
			'update_available'  => $status->update_available()
				&& 'disabled' !== $status->deployment_policy()
				&& '' === ReleaseTrackingOperations::repository_blocker( $status )
				&& ! $this->switch_workflow->updates_forced_off_for_display(),
		);
	}

	/**
	 * Render the release-management advanced source section and handle bounded no-JS lookup queries.
	 */
	public function render_advanced_source_section(
		string $mode,
		string $type,
		string $selected_source,
		?object $package,
		string $page_url
	): void {

		$projection = $package instanceof PackageDisplayProjection ? $package : null;
		$result     = self::requested_result();
		if ( null !== $result && ( 'edit' !== $mode || null === $projection
			|| $result['type'] !== $type
			|| $result['identifier'] !== $projection->identifier() ) ) {
			$result = null;
		}
		$code = $result['code'] ?? '';

		$status               = null === $projection ? null : $this->package_status( $projection );
		$authoritative_source = null !== $status
			? $status->source()
			: ( null !== $projection ? $projection->source() : '' );
		$package_is_release   = 'edit' === $mode && 'release_asset' === $authoritative_source;
		$package_is_branch    = 'edit' === $mode && null !== $projection && 'branch' === $authoritative_source;
		$release_pane         = $package_is_release && 'release_asset' === $selected_source;
		if ( $release_pane ) {
			?>
			<div
				id="ran-booster-source-pane-release_asset"
				class="ran-booster-package-source-pane ran-booster-release-pane ran-booster-release-pane--direct"
				data-ran-booster-source-pane="release_asset"
			>
			<?php
		}

		$repository_conflict       = null === $projection ? array() : $this->repository_conflict_packages( $projection, $status );
		$nonces                    = null === $projection ? array() : $this->package_nonce_actions( $projection, $status );
		$policy_read               = ReleaseSwitchWorkflowController::request_boundary( $this->updates_forced_off, null );
		$updates_forced_off        = false !== $policy_read;
		$return_provider_available = null === $projection
			? true
			: ReleaseSwitchWorkflowController::request_boundary( fn (): bool => $this->releases->return_provider_available( $type, $projection->identifier() ), false );
		$switch_confirmation       = null;
		$return_confirmation       = null;
		$return_lookup             = null;
		$return_notice_html        = '';
		$operation_notice_html     = '';
		$duplicate_conflict        = in_array( $code, array( 'release_repository_conflict', 'repository_release_owner_exists' ), true )
			&& null !== $status && in_array( $status->failure_code(), array( 'release_repository_conflict', 'repository_release_owner_exists' ), true )
			&& ( $release_pane || $package_is_branch );
		$return_pane               = $release_pane && $package_is_release;
		$package_provider_code     = null !== $projection ? $projection->provider_code() : '';
		if ( 'edit' === $mode && null !== $result && '' !== $code && ! $duplicate_conflict ) {
			if ( 'switch_choose' === $code ) {
				if ( $package_is_branch ) {
					$blocker = $this->switch_workflow->switch_blocker( $type, $status, $policy_read );
					if ( '' === $blocker && ( null === $status || hash( 'sha256', ( $nonces['enable'] ?? '' ) . '|' . $status->installed_version() ) !== $result['detail'] ) ) {
						$blocker = 'release_selection_changed';
					}
					if ( '' === $blocker && '' === ( $nonces['enable'] ?? '' ) ) {
						$blocker = 'unable_to_check';
					}
					if ( '' !== $blocker ) {
						$operation_notice_html = $this->capture_operation_notice( $blocker, false, $type, $result['identifier'] );
					} elseif ( null !== $status ) {
						$chooser = $this->switch_workflow->switch_choices( $type, $status->identifier(), $status->source_revision(), $result['channel'], $status, $nonces['enable'] );
						if ( $chooser['successful'] ) {
							$switch_confirmation = $chooser['data'];
						} elseif ( in_array( $chooser['code'], array( 'rate_limited', 'lookup_rate_limited' ), true ) ) {
							$operation_notice_html = $this->capture_operation_notice(
								$chooser['code'],
								false,
								$type,
								$result['identifier'],
								$result['channel'],
								$status,
								'rate_limited',
								$this->rate_limit_detail( $chooser['data']['rate_limit'] ?? null ),
								provider_code: $package_provider_code
							);
						} else {
							$operation_notice_html = $this->capture_operation_notice(
								$chooser['code'],
								false,
								$type,
								$result['identifier'],
								$result['channel'],
								$status,
								is_string( $chooser['data']['reason'] ?? null ) ? $chooser['data']['reason'] : '',
								is_string( $chooser['data']['detail'] ?? null ) ? $chooser['data']['detail'] : '',
								provider_code: $package_provider_code
							);
						}
					}
				}
			} elseif ( in_array( $code, array( 'return_lookup_found', 'return_lookup_default_found' ), true ) ) {
				if ( $return_pane && '' !== $result['return_branch'] && '' !== $result['detail'] ) {
					$short_commit  = substr( $result['detail'], 0, 7 );
					$is_default    = 'return_lookup_default_found' === $code;
					$return_lookup = array(
						'branch'       => $result['return_branch'],
						'short_commit' => $short_commit,
						'is_default'   => $is_default,
						'message'      => $this->switch_workflow->return_lookup_message( $result['return_branch'], $short_commit, $is_default ),
					);
				}
			} elseif ( 'return_choose' === $code ) {
				if ( $return_pane ) {
					$target_branch = $result['return_branch'];
					$blocker       = $this->switch_workflow->return_blocker( $type, $status, $policy_read, $return_provider_available );
					if ( '' === $blocker && ( null === $status || hash( 'sha256', ( $nonces['return_to_branch'] ?? '' ) . '|' . $status->installed_version() . '|' . $target_branch ) !== $result['detail'] ) ) {
						$blocker = 'branch_selection_changed';
					}
					if ( '' === $blocker && '' === ( $nonces['return_to_branch'] ?? '' ) ) {
						$blocker = 'unable_to_check';
					}
					if ( '' !== $blocker ) {
						$return_notice_html = $this->capture_operation_notice( $blocker, false, $type, $result['identifier'], provider_code: $package_provider_code );
					} elseif ( null !== $status ) {
						$preview = $this->switch_workflow->return_preview_payload( $type, $status->identifier(), $status->source_revision(), $target_branch, $nonces['return_to_branch'] );
						if ( $preview['successful'] ) {
							$return_confirmation = $preview['data'];
						} else {
							$is_rate_limit      = in_array( $preview['code'], array( 'rate_limited', 'lookup_rate_limited' ), true );
							$return_notice_html = $this->capture_operation_notice(
								$preview['code'],
								false,
								$type,
								$result['identifier'],
								reason: $is_rate_limit ? 'rate_limited' : '',
								detail: $is_rate_limit ? $this->rate_limit_detail( $preview['data']['rate_limit'] ?? null ) : '',
								provider_code: $package_provider_code
							);
						}
					}
				}
			} elseif ( ! ReleaseSwitchWorkflowController::is_top_level_switch_outcome( $code ) ) {
				[ $code, $successful ] = ReleaseTrackingOperations::settled( $code, $result['successful'], $status, $result['detail'] );
				$reload_url            = '' !== $result['identifier'] ? ReleaseSwitchWorkflowController::return_url( $result['type'], $result['identifier'], true ) : '';
				$captured              = $this->capture_operation_notice( $code, $successful, $result['type'], $result['identifier'], $result['channel'], $status, $result['reason'], $result['detail'], $reload_url, $package_provider_code );
				if ( $return_pane && ReleaseSwitchWorkflowController::is_return_panel_code( $code, $result['return_branch'] ) ) {
					$return_notice_html = $captured;
				} else {
					$operation_notice_html = $captured;
				}
			}
		}
		$browse_candidates = array();
		$browse_message    = '';
		$list_request      = $_GET['ran_booster_release_list'] ?? '';
		if ( $release_pane && null !== $status && is_string( $list_request ) && '' !== $list_request ) {
			$channel     = sanitize_key( wp_unslash( $list_request ) );
			$list_nonces = $_GET['_ran_booster_release_list_nonce'] ?? array();
			$nonce       = is_array( $list_nonces ) ? ( $list_nonces[ $channel ] ?? null ) : null;
			$action      = in_array( $channel, array( 'stable', 'prerelease' ), true ) && null !== $projection ? $this->package_nonce_action( 'list_candidates', $projection, $channel ) : null;
			$label       = 'stable' === $channel ? __( 'Stable', 'ran-booster' ) : __( 'Preview', 'ran-booster' );
			/* translators: Track name. */
			$browse_message = sprintf( __( '%s track: release lookup unavailable. Refresh the page and try again.', 'ran-booster' ), $label );
			if ( null !== $action && is_string( $nonce ) && current_user_can( 'manage_options' ) && current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' )
				&& false !== wp_verify_nonce( sanitize_text_field( wp_unslash( $nonce ) ), $action ) && '' === ReleaseTrackingOperations::repository_blocker( $status ) ) {
				$listing = ReleaseSwitchWorkflowController::request_boundary( fn () => $this->managed_browser->list_candidates( $type, $status->identifier(), $status->source_revision(), $channel, 'branch' === $status->source() ), null );
				/* translators: Track name. */
				$browse_message = sprintf( __( '%s track: Booster could not list releases. Try again.', 'ran-booster' ), $label );
				if ( null !== $listing && $listing['successful'] && is_array( $listing['data']['candidates'] ?? null ) ) {
					$browse_candidates = $listing['data']['candidates'];
					/* translators: Track name. */
					$browse_message = array() === $browse_candidates ? sprintf( __( '%s track: no published releases found in this lookup.', 'ran-booster' ), $label ) : '';
				} elseif ( 'rate_limited' === ( $listing['data']['rejection_reason'] ?? '' ) || isset( $listing['data']['rate_limited_provider'] ) ) {
					$rate_limit_text = ProviderFailure::rate_limit_message( is_array( $listing['data']['rate_limit'] ?? null ) ? $listing['data']['rate_limit'] : null );
					/* translators: 1: Track name. 2: Sentence naming the rate-limited Git provider and when to try again. */
					$browse_message = sprintf( __( '%1$s track: %2$s', 'ran-booster' ), $label, $rate_limit_text );
				}
			}
		}

		$prospective            = $this->prospective_projection( $type );
		$provider_code          = $package_provider_code;
		$manage_credentials_url = ( $release_pane || $package_is_branch ) && '' !== $provider_code && current_user_can( 'manage_options' )
			? ProviderTabLinks::link( $this->links, ReleaseSwitchWorkflowController::admin_page_url( 'admin.php' ), $provider_code, '&view=credentials' )
			: null;

		$last_check          = $release_pane && null !== $status ? $this->tracking->last_check( $type, $status->identifier() ) : null;
		$last_update_outcome = $release_pane && null !== $projection && null !== $this->last_update_outcome
			? ReleaseSwitchWorkflowController::request_boundary( fn () => ( $this->last_update_outcome )( $type, $projection->identifier() ), null )
			: null;
		$package_identifier  = null !== $projection ? $projection->identifier() : '';
		$package_revision    = null !== $status
			? $status->source_revision()
			: ( null !== $projection ? $projection->source_revision() : 0 );
		$repository_state    = $this->request_repository_state( $type, $package_identifier, $package_revision );
		$kept_switch_check   = $package_is_branch && '' !== $package_identifier
			? $this->releases->read_switch_readiness_check( $type, $package_identifier )
			: null;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only disclosure open hint after a no-JS switch check or validation redirect.
		$switch_releases_open         = $package_is_branch && '1' === ( is_string( $_GET[ ReleaseSwitchWorkflowController::SWITCH_OPEN_QUERY_KEY ] ?? null ) ? wp_unslash( $_GET[ ReleaseSwitchWorkflowController::SWITCH_OPEN_QUERY_KEY ] ) : '' );
		$return_branch_list_available = $return_pane && $this->switch_workflow->can_list_return_branches( $provider_code );
		$return_branch_list           = null;
		$return_branch_input          = $result['return_branch'] ?? '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified immediately below with the per-package branch-list nonce.
		$return_branches_requested = $return_pane && $return_branch_list_available && null !== $status && '1' === ( is_string( $_GET[ ReleaseSwitchWorkflowController::RETURN_BRANCH_LIST_KEY ] ?? null ) ? wp_unslash( $_GET[ ReleaseSwitchWorkflowController::RETURN_BRANCH_LIST_KEY ] ) : '' );
		if ( $return_branches_requested ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified immediately below.
			$list_nonce = is_string( $_GET[ ReleaseSwitchWorkflowController::RETURN_BRANCH_LIST_NONCE ] ?? null ) ? sanitize_text_field( wp_unslash( $_GET[ ReleaseSwitchWorkflowController::RETURN_BRANCH_LIST_NONCE ] ) ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified alongside the branch-list nonce below.
			$list_filter = is_string( $_GET[ ReleaseSwitchWorkflowController::RETURN_BRANCH_FILTER_KEY ] ?? null ) ? trim( sanitize_text_field( wp_unslash( $_GET[ ReleaseSwitchWorkflowController::RETURN_BRANCH_FILTER_KEY ] ) ) ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified inside the branch-list nonce below.
			$list_branch = is_string( $_GET[ ReleaseSwitchWorkflowController::RETURN_BRANCH_QUERY_KEY ] ?? null ) ? trim( wp_unslash( $_GET[ ReleaseSwitchWorkflowController::RETURN_BRANCH_QUERY_KEY ] ) ) : '';
			if ( ReleaseSwitchWorkflowController::can_manage_package( $type )
				&& '' !== $list_nonce
				&& false !== wp_verify_nonce( $list_nonce, $this->switch_workflow->return_branches_nonce_action( $type, $status->identifier(), $status->source_revision(), $list_branch ) ) ) {
				if ( '' !== $list_branch && ReleaseTrackingReadService::is_valid_branch_ref( $list_branch ) ) {
					$return_branch_input = $list_branch;
				}
				$listed             = $this->switch_workflow->list_return_branches( $type, $status->identifier(), $status->source_revision() );
				$return_branch_list = null !== $listed
					? $listed + array( 'filter' => $list_filter )
					: array(
						'success' => false,
						'status'  => 502,
						'filter'  => $list_filter,
						'data'    => array(
							'reason'  => 'provider_unreachable',
							'message' => __( 'Booster could not list branches right now. Try again later.', 'ran-booster' ),
						),
					);
			}
		}
		$working_copy_blocked   = 'edit' === $mode
			&& null !== $projection
			&& PackageMutationGuard::is_working_copy_identifier( $type, $projection->identifier() );
		$working_copy_notice_id = $working_copy_blocked ? 'ran-booster-working-copy-reason' : '';
		ReleaseSwitchWorkflowController::request_boundary( fn () => $this->display->render_advanced_source_section( $mode, $type, $selected_source, $projection, $status, $page_url, $result['channel'] ?? '', $nonces, $prospective, $operation_notice_html, $repository_conflict, $updates_forced_off, $switch_confirmation, $browse_message, $browse_candidates, $last_check, $return_provider_available, $return_confirmation, $manage_credentials_url, null, $return_notice_html, $return_lookup, $return_branch_input, $repository_state, $kept_switch_check, $switch_releases_open, $return_branch_list_available, $return_branch_list, $working_copy_blocked, $working_copy_notice_id, $last_update_outcome ), null );
		if ( $release_pane ) {
			?>
			</div>
			<?php
		}
	}


	public function filter_advanced_source_summary(
		string $summary,
		string $mode,
		string $type,
		string $selected_source,
		?object $package
	): string {
		unset( $type );

		return ReleaseSwitchWorkflowController::request_boundary( fn (): string => $this->display->advanced_source_summary( $summary, $mode, $selected_source, $package, null === $package ? null : $this->package_status( $package ) ), $summary );
	}

	/**
	 * @return array{heading:string,badges:list<array{label:string}>,status?:string}
	 * @param array{heading:string,badges:list<array{label:string}>,status?:string} $projection
	 */
	public function filter_advanced_source_summary_projection(
		array $projection,
		string $mode,
		string $type,
		string $selected_source,
		?object $package
	): array {

		unset( $type, $selected_source );

		return ReleaseSwitchWorkflowController::request_boundary(
			fn (): array => $this->display->advanced_source_summary_projection(
				$projection,
				$mode,
				$package,
				null === $package ? null : $this->package_status( $package )
			),
			$projection
		);
	}

	/**
	 * Refresh published release status after a non-skipped release package save.
	 *
	 * @return array{type:string,identifier:string,code:string,successful:bool,reason?:string,check_reason?:string,detail?:string}|null
	 */
	public function post_save_release_check( string $type, string $identifier, int $revision ): ?array {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true )
			|| '' === $identifier
			|| $revision < 1
			|| ! current_user_can( 'manage_options' )
			|| ! current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' ) ) {
			return null;
		}

		$status = ReleaseSwitchWorkflowController::request_boundary( fn (): ?ReleaseTrackingStatus => $this->tracking->fresh_status( $type, $identifier ), null );
		if ( null === $status
			|| $revision !== $status->source_revision()
			|| PackageSource::RELEASE_ASSET->value !== $status->source() ) {
			return ReleaseSwitchWorkflowController::package_outcome( $type, $identifier, 'refresh_failed', false );
		}

		$blocker = ReleaseTrackingOperations::repository_blocker( $status );
		if ( '' !== $blocker ) {
			return ReleaseSwitchWorkflowController::package_outcome( $type, $identifier, $blocker, false );
		}
		if ( ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED === $status->eligibility()->code() ) {
			return ReleaseSwitchWorkflowController::package_outcome( $type, $identifier, ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED, false );
		}

		// Listeners run after the boundary has returned the refresh result, outside its failure conversion.
		return \RAN\Activity\ActivityStore::announce_after(
			fn (): array => ReleaseSwitchWorkflowController::request_boundary(
				fn (): array => $this->tracking->execute( 'refresh', $type, $identifier, $revision, after_save: true ),
				ReleaseSwitchWorkflowController::package_outcome( $type, $identifier, 'refresh_failed', false )
			)
		);
	}


	/**
	 * Project the server-rendered no-JS confirmation step for an ask-first release track change.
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
	public function package_confirm_action( string $type, object $package, string $settings_url ): ?array {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || ! ReleaseSwitchWorkflowController::can_manage_package( $type ) ) {
			return null;
		}
		$get   = $GLOBALS['_GET'] ?? null;
		$query = is_array( $get ) ? $get : array();
		if ( 'change-release-channel' !== sanitize_key( ReleaseSwitchWorkflowController::string_field( $query, 'ran_booster_confirm' ) ) ) {
			return null;
		}
		$target_channel = sanitize_key( ReleaseSwitchWorkflowController::string_field( $query, 'confirm_channel' ) );
		if ( ! in_array( $target_channel, array( 'stable', 'prerelease' ), true ) ) {
			return null;
		}
		$status = $this->package_status( $package );
		if ( null === $status || 'release_asset' !== $status->source() || $type !== $status->type() ) {
			return null;
		}
		$confirm_nonce = sanitize_text_field( ReleaseSwitchWorkflowController::string_field( $query, '_ran_booster_confirm_nonce' ) );
		if ( '' === $confirm_nonce
			|| false === wp_verify_nonce( $confirm_nonce, self::confirm_channel_nonce_action( $type, $status->identifier(), $status->source_revision(), $target_channel ) ) ) {
			return null;
		}
		if ( ! $this->channel_change_requires_confirmation( $status, $target_channel ) ) {
			return null;
		}
		$change_action = $this->package_nonce_action( 'change_channel', $package );
		if ( null === $change_action ) {
			return null;
		}

		$go_back_stable = $this->resolve_go_back_stable_version( $type, $status, $target_channel );

		$copy = ReleaseManagementDisplay::channel_change_confirmation( $status, $target_channel, $go_back_stable );
		if ( null === $copy ) {
			return null;
		}

		$cancel_url = add_query_arg(
			array(
				'source_view'               => 'release_asset',
				'ran_booster_open_advanced' => '1',
			),
			$settings_url
		) . '#ran-booster-advanced-source-settings';

		return array(
			'kind'          => 'change-release-channel',
			'heading'       => $copy['heading'],
			'descriptions'  => $copy['descriptions'],
			'confirm_label' => $copy['confirm_label'],
			'cancel_url'    => $cancel_url,
			'form_action'   => admin_url( 'admin-post.php' ),
			'hidden_fields' => self::channel_confirm_hidden_fields( $status, $change_action, $target_channel ),
		);
	}

	public function render_operation_notice(): void {
		$result = self::requested_result();
		$code   = $result['code'] ?? '';
		if ( null === $result || '' === $code || ReleaseSwitchWorkflowController::is_switch_confirmation_code( $code )
			|| ! $this->result_matches_current_screen( $result )
			|| ( $this->is_package_settings_request() && ! ReleaseSwitchWorkflowController::is_top_level_switch_outcome( $code ) ) ) {
			return;
		}

		$status                = ReleaseSwitchWorkflowController::request_boundary( fn (): ?ReleaseTrackingStatus => $this->tracking->fresh_status( $result['type'], $result['identifier'] ), null );
		[ $code, $successful ] = ReleaseTrackingOperations::settled( $code, $result['successful'], $status, $result['detail'] );
		if ( ! $successful && 'package_type_mismatch' === $code && $this->is_package_create_request() ) {
			\RAN\Admin\BoosterNoticeScope::render( fn () => $this->render_create_package_type_mismatch_notice( $result['type'], $result['other_provider'], $result['other_repository'] ) );
			return;
		}
		$reload_url = '' !== $result['identifier'] ? ReleaseSwitchWorkflowController::return_url( $result['type'], $result['identifier'], true ) : '';
		$context    = $this->switch_workflow->resolve_package_credential_context( $result['type'], $result['identifier'] );
		\RAN\Admin\BoosterNoticeScope::render( fn () => ReleaseSwitchWorkflowController::request_boundary( fn () => $this->display->render_operation_notice( $code, $successful, $result['type'], $result['identifier'], $result['channel'], $status, $result['reason'], $result['detail'], $reload_url, $context['provider'], $context['credential_id'], $this->links ), null ) );
	}

	/**
	 * Append Core's published-release guide and snapshot it for reserved-anchor rendering.
	 *
	 * @param list<array<string, mixed>> $sections
	 * @return list<array<string, mixed>>
	 */
	public function filter_documentation_sections( array $sections, string $documentation_url, string $scope ): array {

		unset( $documentation_url, $scope );
		$section                          = array(
			'id'      => 'ran-booster-documentation-published-releases',
			'summary' => __( 'Releases', 'ran-booster' ),
			'content' => array( $this, 'render_documentation_content' ),
		);
		self::$core_documentation_section = $section;
		$sections[]                       = $section;

		return $sections;
	}

	/** Prints the static published-release help for the Documentation screen; it reads and changes no package state. */
	public function render_documentation_content(): void {
		?>
				<p><?php esc_html_e( 'Published release management lets an eligible Booster-managed plugin or theme follow exact uploaded release ZIPs instead of a repository branch.', 'ran-booster' ); ?></p>
				<h4><?php esc_html_e( 'Prepare an eligible release', 'ran-booster' ); ?></h4>
				<ul>
					<li><?php esc_html_e( 'Use your Git provider’s release guidance to publish an eligible installable plugin or theme ZIP.', 'ran-booster' ); ?></li>
					<li><?php esc_html_e( 'Keep package identity consistent from release selection through installation. Booster rejects an archive it cannot verify.', 'ran-booster' ); ?></li>
				</ul>
				<p><?php esc_html_e( 'Treat a published release asset as immutable. If a release is blocked, publish a corrected release instead of replacing its ZIP or changing installed metadata.', 'ran-booster' ); ?></p>
				<h4><?php esc_html_e( 'Choose and operate the source', 'ran-booster' ); ?></h4>
				<p><?php esc_html_e( 'Prospective installation uses the Stable track by default. Choose Preview only when alpha, beta or release-candidate builds are acceptable. Preview still excludes drafts.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'For a not-yet-managed package, candidate listing is metadata-only. Choose one of at most eight eligible releases; inspection downloads, validates and discards that exact ZIP, then binds the reviewed choice to installation with a fingerprint.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Install performs a fresh exact acquisition. Before WordPress changes files, Booster rechecks fingerprint continuity, archive shape and size, Git provider and local digests, headers and package identity. WordPress installs synchronously, then Booster verifies the installed identity and unchanged target activation before connecting it.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Open the package settings, choose Releases, review Release readiness, then choose Use releases. Booster checks and installs the release in one step; viewing settings changes nothing.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Switching to releases installs the release you choose and confirm, which can be older than the installed version, and switching back to Branch installs the chosen branch build. A package with Updates set to Disabled can\'t switch in either direction. Switching turns Automatic into Manual; Manual stays as it is. Webhook settings don\'t change.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Use Check releases on the managed Plugins or Themes screen to refresh release metadata. Booster validates the candidate, but WordPress remains the installer. Open WordPress updates to use the administrator’s normal WordPress update workflow.', 'ran-booster' ); ?></p>
				<h4><?php esc_html_e( 'Recovery and support', 'ran-booster' ); ?></h4>
				<p><?php esc_html_e( 'Installed but unmanaged means a package now exists but Booster did not connect it. Verify its installed version and activation state before using Connect an installed plugin or Connect an installed theme, or retrying. An uncertain state or cleanup failure does not claim installation success: inspect installed packages and Booster management before retrying.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'If a release is blocked, publish a corrected release rather than editing installed metadata. You can return the package to branch management from its settings. If the selected Git provider capability becomes unavailable, Booster preserves package source state while suppressing release offers, downloads and mutations.', 'ran-booster' ); ?></p>
				<p><a href="<?php echo esc_url( 'https://github.com/RocketsAreNostalgic/ran-booster/blob/main/docs/package-update-orchestration.md' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Package update orchestration guide', 'ran-booster' ); ?> <?php \RAN\Admin\Component\ExternalLinkMarker::print(); ?></a></p>
		<?php
	}


	public function handle_enable(): void {
		$this->handle_admin_post( 'enable' );
	}


	public function handle_refresh(): void {
		$this->handle_admin_post( 'refresh' );
	}


	public function handle_change_channel(): void {
		if ( AdminHttpTransport::is_htmx_request() ) {
			$confirm = $this->process_channel_change_confirm_htmx_request( $this->post_request() );
			if ( null !== $confirm ) {
				$this->send_htmx( $confirm );
			}
		}
		$this->handle_admin_post( 'change_channel' );
	}


	public function handle_prospective_install(): never {
		// This controller selects and validates the exact purpose nonce before reading prospective domain values.
		$url = $this->process_prospective_install_redirect( $this->post_request() );
		// Leaving Create for a managed package screen requires a full redirect so WordPress enqueues the Edit script.
		$leave_create = 1 !== preg_match( '/[?&]page=ran-booster-(?:plugins|themes)-create(?:&|$)/', $url );
		$this->redirect_to( $url, htmx_full_redirect: $leave_create );
	}

	/** @param array{status:int,html:string,headers?:array<string,string>} $response */
	private function send_htmx( array $response ): never {
		if ( ! headers_sent() ) {
			foreach ( $response['headers'] ?? array() as $name => $value ) {
				header( $name . ': ' . $value );
			}
		}
		AdminHttpTransport::send_htmx_fragment( $response['status'], $response['html'] );
	}

	/**
	 * Build an HTMX ask-first channel confirmation dialog fragment when confirmation is required, or null to proceed directly.
	 *
	 * @param array<string, mixed> $request
	 * @return array{status:int,html:string,headers:array<string,string>}|null
	 */
	public function process_channel_change_confirm_htmx_request( array $request ): ?array {
		if ( '1' === ReleaseSwitchWorkflowController::string_field( $request, 'confirm_channel_change' ) ) {
			return null;
		}
		$verified = $this->authorize_admin_post_request( 'change_channel', $request );
		if ( null === $verified || '' === $verified['channel'] ) {
			return null;
		}
		$status = ReleaseSwitchWorkflowController::request_boundary(
			fn () => $this->tracking->status( $verified['type'], $verified['identifier'], $verified['revision'] ),
			null
		);
		if ( null === $status || ! $this->channel_change_requires_confirmation( $status, $verified['channel'] ) ) {
			return null;
		}
		$go_back_stable = $this->resolve_go_back_stable_version( $verified['type'], $status, $verified['channel'] );
		$copy           = ReleaseManagementDisplay::channel_change_confirmation( $status, $verified['channel'], $go_back_stable );
		if ( null === $copy ) {
			return null;
		}
		$hidden_fields = self::channel_confirm_hidden_fields( $status, $verified['nonce_action'], $verified['channel'] );

		return self::htmx_html( fn () => $this->display->render_channel_change_confirm_dialog( $copy, $hidden_fields ) ) + array( 'headers' => self::DIALOG_HOST_HEADERS );
	}

	/**
	 * Build the confirmed channel-change POST fields shared by no-JS and HTMX confirmation forms.
	 *
	 * @return array<string, string>
	 */
	private static function channel_confirm_hidden_fields( ReleaseTrackingStatus $status, string $nonce_action, string $target_channel ): array {
		return array(
			'action'                   => ReleaseManagementDisplay::ADMIN_POST_ACTIONS['change_channel'],
			'_wpnonce'                 => wp_create_nonce( $nonce_action ),
			'expected_type'            => $status->type(),
			'expected_identifier'      => $status->identifier(),
			'expected_source_revision' => (string) $status->source_revision(),
			'release_channel_switch'   => '1',
			'release_channel'          => $target_channel,
			'confirm_channel_change'   => '1',
		);
	}

	/**
	 * Verify capability, nonce, and default target channel for an admin-post package release operation.
	 *
	 * @param array<string, mixed> $request
	 * @return array{type:string,identifier:string,revision:int,channel:string,nonce:string,nonce_action:string}|null
	 */
	private function authorize_admin_post_request( string $operation, array $request ): ?array {
		$type       = ReleaseSwitchWorkflowController::strict_requested_type( $request );
		$identifier = ReleaseSwitchWorkflowController::requested_identifier( $request );
		$revision   = ReleaseSwitchWorkflowController::requested_revision( $request );
		$nonce      = is_string( $request['_wpnonce'] ?? null ) ? sanitize_text_field( wp_unslash( $request['_wpnonce'] ) ) : '';
		if ( '' === $type || '' === $identifier || $revision < 1
			|| ! current_user_can( 'manage_options' )
			|| ! current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' ) ) {
			return null;
		}
		$nonce_action = ReleaseSwitchWorkflowController::request_boundary(
			fn (): string => $this->releases->nonce_action( $operation, $type, $identifier, $revision ),
			''
		);
		if ( '' === $nonce_action || '' === $nonce || false === wp_verify_nonce( $nonce, $nonce_action ) ) {
			return null;
		}
		$channel = in_array( $operation, array( 'enable', 'change_channel' ), true )
			? ReleaseSwitchWorkflowController::release_channel_from( $request )
			: '';
		if ( '' === $channel && ! array_key_exists( 'release_channel', $request )
			&& ( 'enable' === $operation || ( 'change_channel' === $operation && '1' === ReleaseSwitchWorkflowController::string_field( $request, 'release_channel_switch' ) ) ) ) {
			$channel = 'stable';
		}

		return array(
			'type'         => $type,
			'identifier'   => $identifier,
			'revision'     => $revision,
			'channel'      => $channel,
			'nonce'        => $nonce,
			'nonce_action' => $nonce_action,
		);
	}

	/** Resolve the highest available stable version for a preview-to-stable track switch prompt. */
	private function resolve_go_back_stable_version( string $type, ReleaseTrackingStatus $status, string $target_channel ): string {
		if ( 'stable' !== $target_channel
			|| 'prerelease' !== $status->channel()
			|| 'disabled' === $status->deployment_policy()
			|| '' === ReleaseManagementDisplay::preview_version( $status->installed_version() ) ) {
			return '';
		}
		$go_back_stable = ReleaseManagementDisplay::go_back_stable_version( $status, array(), true );
		if ( '' !== $go_back_stable ) {
			return $go_back_stable;
		}
		$listing = ReleaseSwitchWorkflowController::request_boundary(
			fn () => $this->managed_browser->list_candidates(
				$type,
				$status->identifier(),
				$status->source_revision(),
				'stable',
				false
			),
			null
		);

		return is_array( $listing ) && ! empty( $listing['successful'] ) && is_array( $listing['data']['candidates'] ?? null )
			? ReleaseManagementDisplay::go_back_stable_version( $status, $listing['data']['candidates'], true )
			: '';
	}

	/** @return array{status:int,html:string}|null */
	private static function htmx_error_response( string $code, bool $allow_conflict = true ): ?array {
		$status = match ( $code ) {
			'forbidden'       => 403,
			'invalid_request' => 400,
			'source_changed'  => $allow_conflict ? 409 : null,
			default           => null,
		};

		return null === $status ? null : array(
			'status' => $status,
			'html'   => '',
		);
	}

	/**
	 * @param callable(): void $render
	 * @return array{status:int,html:string}
	 */
	private static function htmx_html( callable $render ): array {
		ob_start();
		$render();

		return array(
			'status' => 200,
			'html'   => (string) ob_get_clean(),
		);
	}

	/**
	 * Process a prospective release install or Releases Connect POST and return its signed PRG redirect URL.
	 *
	 * @param array<string, mixed> $request
	 */
	public function process_prospective_install_redirect( array $request ): string {
		$outcome         = $this->map_prospective_install_redirect_outcome(
			$this->process_prospective_request( 'install', $request ),
			$request
		);
		$create_url      = ReleaseSwitchWorkflowController::admin_page_url( 'admin.php?page=ran-booster-' . ( 'plugin' === $outcome['type'] ? 'plugins' : 'themes' ) . '-create' );
		$connect         = $this->requested_connect_identifier( $request, $outcome['type'] );
		$install_another = ( is_scalar( $request['ran_booster_release_install_another'] ?? null ) && '1' === (string) $request['ran_booster_release_install_another'] )
			|| ( is_array( $request['ran_booster'] ?? null ) && is_scalar( $request['ran_booster']['install_another'] ?? null ) && '1' === (string) $request['ran_booster']['install_another'] );
		$connected       = $outcome['successful'] && in_array( $outcome['code'], array( 'connected', 'connected_unchanged' ), true );
		$installed       = $outcome['successful'] && 'installed' === $outcome['code'] && ! $install_another;
		if ( $connected || $installed ) {
			$url = ReleaseSwitchWorkflowController::return_url( $outcome['type'], $outcome['identifier'], true );
		} else {
			$url = is_string( $connect ) && '' !== $connect
				? add_query_arg( 'connect', rawurlencode( $connect ), $create_url )
				: $create_url;
			if ( ! $outcome['successful'] && ! in_array( $outcome['code'], array( 'forbidden', 'invalid_request' ), true ) ) {
				$package                = is_array( $request['ran_booster'] ?? null ) ? $request['ran_booster'] : array();
				$outcome['return_form'] = array_filter(
					array(
						'provider'          => is_string( $package['provider'] ?? null ) ? sanitize_key( wp_unslash( $package['provider'] ) ) : '',
						'repository'        => is_string( $package['repository'] ?? null ) ? trim( wp_unslash( $package['repository'] ) ) : '',
						'credential_id'     => is_string( $package['credential_id'] ?? null ) ? trim( wp_unslash( $package['credential_id'] ) ) : '',
						'deployment_policy' => is_string( $package['deployment_policy'] ?? null ) ? sanitize_key( wp_unslash( $package['deployment_policy'] ) ) : '',
					),
					static fn ( string $value ): bool => '' !== $value
				);
			}
		}

		return add_query_arg( $this->result_query_arguments( $outcome, ReleaseSwitchWorkflowController::release_channel_from( $request ) ), $url );
	}

	/**
	 * Verify and return a failed prospective release install PRG result for the given Create screen type.
	 *
	 * @internal Read-only PRG verification helper for Dashboard::render_package_create().
	 * @return array{channel:string,return_form:array<string,string>}|null
	 */
	public static function verified_failed_prospective_install_result( string $type ): ?array {
		$result = in_array( $type, array( 'plugin', 'theme' ), true ) ? self::requested_result() : null;
		if ( null === $result || $result['successful'] || $result['type'] !== $type || '' !== $result['identifier'] || in_array( $result['code'], array( 'forbidden', 'invalid_request' ), true ) ) {
			return null;
		}

		return array(
			'channel'     => $result['channel'],
			'return_form' => $result['return_form'],
		);
	}


	/** Enqueue screen-scoped release management assets: shared + Create script on Create/Connect screens, shared + Managed Edit/Switch script on package screens. */
	public function enqueue_prospective_assets(): void {
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen routing.
			? sanitize_key( wp_unslash( $_GET['page'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen routing.
			: '';
		if ( ! in_array( $page, array( 'ran-booster-plugins-create', 'ran-booster-themes-create', 'ran-booster-plugins', 'ran-booster-themes' ), true ) ) {
			return;
		}

		$package_page  = in_array( $page, array( 'ran-booster-plugins', 'ran-booster-themes' ), true );
		$dependencies  = array( 'ran-booster-release-management-shared', 'ran-booster-packages', 'ran-booster-rate-limit', 'wp-i18n', 'ran-booster-dialog' );
		$type          = str_contains( $page, 'themes' ) ? 'theme' : 'plugin';
		$plugin_root   = dirname( __DIR__, 3 );
		$asset_root    = $plugin_root . '/assets';
		$screen_handle = $package_page ? 'ran-booster-release-management' : 'ran-booster-release-management-create';
		foreach (
			array(
				'ran-booster-release-management-shared' => array( 'wp-i18n', 'ran-booster-dialog' ),
				$screen_handle                          => $dependencies,
			) as $handle => $deps
		) {
			$file        = $handle . '.js';
			$script_path = $asset_root . '/' . $file;
			wp_enqueue_script(
				$handle,
				plugins_url( 'assets/' . $file, $plugin_root . '/ran-booster.php' ),
				$deps,
				is_file( $script_path ) ? (string) filemtime( $script_path ) : '1',
				true
			);
			wp_set_script_translations( $handle, 'ran-booster', $plugin_root . '/languages' );
		}
		$style_path = $asset_root . '/ran-booster-release-management.css';
		wp_enqueue_style(
			'ran-booster-release-management',
			plugins_url( 'assets/ran-booster-release-management.css', $plugin_root . '/ran-booster.php' ),
			array( 'ran-booster-styles' ),
			is_file( $style_path ) ? (string) filemtime( $style_path ) : '1'
		);
		if ( $package_page ) {
			return;
		}
		$expected_create_page = 'theme' === $type ? 'ran-booster-themes-create' : 'ran-booster-plugins-create';
		$can_install_one_shot = $expected_create_page === $page
			&& current_user_can( 'manage_options' )
			&& current_user_can( 'theme' === $type ? 'install_themes' : 'install_plugins' )
			&& ! ( $this->updates_forced_off )();
		$projection           = ReleaseSwitchWorkflowController::request_boundary(
			function () use ( $type, $can_install_one_shot ): array {
				$one_shot_providers = $this->prospective->one_shot_provider_codes( $type );
				$one_shot_nonces    = array();
				if ( $can_install_one_shot && array() !== $one_shot_providers ) {
					foreach ( DeploymentPolicy::cases() as $policy ) {
						$one_shot_nonces[ $policy->value ] = $this->prospective->nonce_action( 'install_one_shot', $type, null, $policy );
					}
				}

				return array(
					'providers'          => $this->prospective->supported_provider_codes( $type ),
					'one_shot_providers' => $one_shot_providers,
					'nonces'             => array(
						'listCandidates' => $this->prospective->nonce_action( 'list_candidates', $type ),
						'inspect'        => $this->prospective->nonce_action( 'inspect', $type ),
						'install'        => '',
					),
					'one_shot_nonces'    => $one_shot_nonces,
				);
			},
			null
		);
		if ( null === $projection ) {
			return;
		}
		$supported_providers     = $projection['providers'];
		$one_shot_providers      = $projection['one_shot_providers'];
		$nonce_actions           = $projection['nonces'];
		$install_one_shot_nonces = array();
		foreach ( $projection['one_shot_nonces'] as $policy_value => $nonce_action ) {
			if ( '' !== $nonce_action ) {
				$install_one_shot_nonces[ $policy_value ] = wp_create_nonce( $nonce_action );
			}
		}
		wp_localize_script(
			'ran-booster-release-management-create',
			'ranBoosterReleaseManagement',
			array(
				'ajaxUrl'            => admin_url( 'admin-post.php' ),
				'adminPostUrl'       => admin_url( 'admin-post.php' ),
				'type'               => $type,
				'supportedProviders' => $supported_providers,
				'oneShotProviders'   => $one_shot_providers,
				'actions'            => array(
					'listCandidates' => 'ran_booster_release_list_candidates',
					'inspect'        => 'ran_booster_release_inspect',
					'install'        => 'ran_booster_release_install',
				),
				'nonces'             => array(
					'listCandidates' => wp_create_nonce( $nonce_actions['listCandidates'] ),
					'inspect'        => wp_create_nonce( $nonce_actions['inspect'] ),
					'install'        => '',
					'installOneShot' => $install_one_shot_nonces,
				),
			)
		);
	}

	private function handle_admin_post( string $operation ): never {
		// This controller validates local authority and the operation-specific nonce before optional values.
		// Its request boundary catches everything, so a ran_booster_activity_recorded listener runs only after the result.
		$request         = $this->post_request();
		$preserve_scroll = ! $this->is_settings_return_request( $operation, $request );
		$this->redirect_to(
			\RAN\Activity\ActivityStore::announce_after( fn (): string => $this->process_admin_post_request( $operation, $request ) ),
			$preserve_scroll
		);
	}

	/** @param array<string, mixed> $request */
	private function is_settings_return_request( string $operation, array $request ): bool {
		return 'refresh' !== $operation
			|| ( is_string( $request['return_to_settings'] ?? null ) && '1' === wp_unslash( $request['return_to_settings'] ) );
	}

	/** @return array<string, mixed> */
	private function post_request(): array {
		// Read the mutable global defensively: another plugin may have replaced it.
		$request = $GLOBALS['_POST'] ?? null;
		return is_array( $request ) ? $request : array();
	}

	private function capture_operation_notice(
		string $code,
		bool $successful,
		string $type,
		string $identifier,
		string $channel = '',
		?ReleaseTrackingStatus $status = null,
		string $reason = '',
		string $detail = '',
		string $reload_url = '',
		string $provider_code = ''
	): string {
		$context = $this->switch_workflow->resolve_package_credential_context( $type, $identifier, $provider_code );
		ob_start();
		ReleaseSwitchWorkflowController::request_boundary( fn () => $this->display->render_operation_notice( $code, $successful, $type, $identifier, $channel, $status, $reason, $detail, $reload_url, $context['provider'], $context['credential_id'], $this->links ), null );
		return (string) ob_get_clean();
	}

	private function redirect_to( string $url, bool $preserve_scroll = false, bool $htmx_full_redirect = false ): never {
		$swap = ( $preserve_scroll || str_contains( $url, '#ran-booster-advanced-source-settings' ) ) ? 'outerHTML show:none' : 'outerHTML show:window:top';
		AdminHttpTransport::redirect(
			$url,
			$htmx_full_redirect ? null : AdminHttpTransport::htmx_location_header( $url, swap: $swap ),
			emit_header: static fn ( string $name, string $value ) => header( $name . ': ' . $value ),
			redirect: static fn ( string $target ) => wp_safe_redirect( $target ),
			htmx_full_redirect: $htmx_full_redirect
		);
	}

	/**
	 * Process one namespaced handler request and build its canonical PRG target.
	 *
	 * @param array<string, mixed> $request
	 */
	public function process_admin_post_request( string $operation, array $request ): string {
		$type       = ReleaseSwitchWorkflowController::strict_requested_type( $request );
		$identifier = ReleaseSwitchWorkflowController::requested_identifier( $request );
		$revision   = ReleaseSwitchWorkflowController::requested_revision( $request );
		$nonce      = is_string( $request['_wpnonce'] ?? null ) ? sanitize_text_field( wp_unslash( $request['_wpnonce'] ) ) : '';
		$outcome    = ReleaseSwitchWorkflowController::package_outcome( $type, $identifier, 'invalid_request', false );
		$channel    = in_array( $operation, array( 'enable', 'change_channel' ), true )
			? ReleaseSwitchWorkflowController::release_channel_from( $request )
			: '';
		if ( 'install_chosen' === $operation && '' !== $type && '' !== $identifier && $revision > 0
			&& current_user_can( 'manage_options' ) && current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' ) ) {
			$channel            = ReleaseSwitchWorkflowController::release_channel_from( $request );
			$updates_forced_off = $this->switch_workflow->updates_forced_off_for_display();
			$code               = ReleaseSwitchWorkflowController::request_boundary( fn (): string => $this->managed_browser->install_chosen( $type, $identifier, $revision, $channel, $request, $updates_forced_off ), 'install_failed' );
			$outcome            = ReleaseSwitchWorkflowController::package_outcome( $type, $identifier, $code, in_array( $code, array( 'chosen_installed', 'chosen_installed_manual_set' ), true ) );
		}

		$operations = array( 'enable', 'refresh', 'change_channel', 'return_to_branch' );
		if ( in_array( $operation, $operations, true ) && '' !== $type && '' !== $identifier && $revision > 0 ) {
			if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' ) ) {
				$outcome = ReleaseSwitchWorkflowController::package_outcome( $type, $identifier, 'forbidden', false );
			} else {
				$verified = $this->authorize_admin_post_request( $operation, $request );
				if ( null !== $verified ) {
					$channel = $verified['channel'];
					if ( 'enable' === $operation && '' !== $channel ) {
						$outcome = $this->switch_workflow->process_enable_post( $type, $identifier, $revision, $channel, $nonce, $request );
					} elseif ( 'return_to_branch' === $operation ) {
						$return_result = $this->switch_workflow->process_return_post( $type, $identifier, $revision, $nonce, $request );
						if ( is_string( $return_result ) ) {
							return $return_result;
						}
						$outcome = $return_result;
					} elseif ( 'change_channel' === $operation && '' !== $channel ) {
						$confirmed = '1' === ReleaseSwitchWorkflowController::string_field( $request, 'confirm_channel_change' );
						if ( ! $confirmed ) {
							$status = ReleaseSwitchWorkflowController::request_boundary( fn () => $this->tracking->status( $type, $identifier, $revision ), null );
							if ( null !== $status && $this->channel_change_requires_confirmation( $status, $channel ) ) {
								return add_query_arg(
									array(
										'source_view'     => 'release_asset',
										'ran_booster_open_advanced' => '1',
										'ran_booster_confirm' => 'change-release-channel',
										'confirm_channel' => $channel,
										'_ran_booster_confirm_nonce' => wp_create_nonce(
											self::confirm_channel_nonce_action( $type, $identifier, $revision, $channel )
										),
									),
									ReleaseSwitchWorkflowController::return_url( $type, $identifier, true )
								);
							}
						}
						$outcome = ReleaseSwitchWorkflowController::request_boundary(
							fn (): array => $this->tracking->execute( $operation, $type, $identifier, $revision, $channel ),
							ReleaseSwitchWorkflowController::package_outcome( $type, $identifier, 'service_unavailable', false )
						);
					} elseif ( ! in_array( $operation, array( 'enable', 'change_channel' ), true ) || '' !== $channel ) {
						$outcome = ReleaseSwitchWorkflowController::request_boundary(
							fn (): array => $this->tracking->execute( $operation, $type, $identifier, $revision, $channel ),
							ReleaseSwitchWorkflowController::package_outcome( $type, $identifier, 'service_unavailable', false )
						);
					}
				} else {
					$nonce_action = ReleaseSwitchWorkflowController::request_boundary( fn (): string => $this->releases->nonce_action( $operation, $type, $identifier, $revision ), '' );
					if ( '' === $nonce_action ) {
						$outcome = ReleaseSwitchWorkflowController::package_outcome( $type, $identifier, 'service_unavailable', false );
					} else {
						$error_target = match ( true ) {
							'change_channel' === $operation && '1' === ReleaseSwitchWorkflowController::string_field( $request, 'confirm_channel_change' ) => 'ran-booster-channel-confirm-dialog-error',
							'enable' === $operation && '1' === ReleaseSwitchWorkflowController::string_field( $request, 'confirm_switch' ) => 'ran-booster-switch-dialog-error',
							'return_to_branch' === $operation && '1' === ReleaseSwitchWorkflowController::string_field( $request, 'confirm_return' ) => 'ran-booster-return-dialog-error',
							default => 'ran-booster-package-mutation-error',
						};
						\RAN\Admin\Component\NonceField::assert_htmx_nonce(
							$nonce_action,
							'_wpnonce',
							$error_target,
							null,
							$nonce,
							static fn (): false => false
						);
					}
				}
			}
		}

		if ( 'enable' === $operation && ReleaseSwitchWorkflowController::is_top_level_switch_outcome( $outcome['code'] ) ) {
			// Carry the attempt's source revision in the already signed result detail.
			$outcome['detail'] = (string) $revision;
		}

		// These bounded fields affect only the signed result's local redirect projection; they are not forwarded to an operation owner.
		$settings = $this->is_settings_return_request( $operation, $request );
		$url      = ReleaseSwitchWorkflowController::return_url( $outcome['type'], $outcome['identifier'], $settings );
		if ( $settings ) {
			$stay_on_branch = ( 'return_to_branch' === $operation && $outcome['successful'] && 'branch_restored' === $outcome['code'] )
				|| ( 'enable' === $operation && ! ( $outcome['successful'] && 'release_enabled' === $outcome['code'] ) );
			$redirect_args  = array(
				'source_view'               => $stay_on_branch ? 'branch' : 'release_asset',
				'ran_booster_open_advanced' => '1',
			);
			if ( 'enable' === $operation && $stay_on_branch && ! ReleaseSwitchWorkflowController::is_top_level_switch_outcome( $outcome['code'] ) ) {
				$redirect_args[ ReleaseSwitchWorkflowController::SWITCH_OPEN_QUERY_KEY ] = '1';
			}
			$url = add_query_arg( $redirect_args, $url );
		}
		// A confirmed Check releases result travels as a closed-code flash, not as query arguments.
		$flash = 'refresh' === $operation && $outcome['successful']
			&& in_array( $outcome['code'], array( 'release_current', 'release_update_available' ), true )
			&& null !== ReleaseSwitchWorkflowController::request_boundary( fn (): ?ReleaseTrackingStatus => $this->tracking->fresh_status( $outcome['type'], $outcome['identifier'] ), null );
		if ( $flash ) {
			FeedbackFlash::enqueue( 'release_current' === $outcome['code'] ? 'release_check_current' : 'release_check_update' );
		} elseif (
			$outcome['successful']
			&& (
				( 'change_channel' === $operation && 'release_channel_current' === $outcome['code'] )
				|| ( in_array( $operation, array( 'change_channel', 'return_to_branch' ), true ) && null !== FeedbackFlash::release_operation_success( $outcome['code'] ) )
			)
		) {
			// A confirmed settings operation (including an unchanged release track save) travels as a closed-code flash too; the current state is its own record.
			FeedbackFlash::enqueue( $outcome['code'] );
		} else {
			// A result that is not a success is its inline notice, which the host reads and which stays the record.
			// The landing page also reads the current source after a switch to Releases.
			$url = add_query_arg( $this->result_query_arguments( $outcome, $channel ), $url );
		}

		// Releases Check now on the edit page carries a signed one-time token so the GET landing can run
		// the conditional read-only repository identity lookup when a local repository_identity_conflict applies.
		if ( 'refresh' === $operation
			&& $settings
			&& '' !== $type
			&& '' !== $identifier
			&& $revision > 0
			&& self::is_identity_checkable_refresh_code( $outcome['code'] ) ) {
			$identity_token  = bin2hex( random_bytes( 8 ) );
			$identity_action = self::release_identity_check_nonce_action( $type, $identifier, $revision, $identity_token );
			$url             = add_query_arg(
				array(
					'ran_booster_release_identity_check'  => $identity_token,
					'_ran_booster_release_identity_nonce' => wp_create_nonce( $identity_action ),
				),
				$url
			);
		}

		$top_of_page        = 'enable' === $operation && ReleaseSwitchWorkflowController::is_top_level_switch_outcome( $outcome['code'] );
		$omit_return_anchor = 'return_to_branch' === $operation
			&& ! $outcome['successful']
			&& ( 'return_choose' === $outcome['code'] || ReleaseDiagnosticPresenter::is_return_branch_field_error_code( $outcome['code'] ) );

		return $settings && ! $top_of_page && ! $omit_return_anchor ? $url . '#ran-booster-advanced-source-settings' : $url;
	}

	/**
	 * Process an HTMX Switch to releases preflight POST and return the Dialog or error fragment (#1605, #2891).
	 *
	 * @param array<string, mixed> $request
	 * @return array{status:int,html:string,headers?:array<string,string>}
	 */
	public function process_switch_preflight_htmx_request( array $request ): array {
		$result = $this->switch_workflow->process_switch_preflight_request( $request );
		$error  = self::htmx_error_response( $result['code'] );
		if ( null !== $error ) {
			return $error;
		}
		if ( ! $result['successful'] ) {
			return self::htmx_html(
				fn () => $this->display->render_switch_preflight_error_fragment(
					$result['data'],
					__( 'Published releases could not be checked. No package was installed and no package settings were changed.', 'ran-booster' )
				)
			) + array(
				'headers' => array(
					'HX-Retarget' => '#ran-booster-package-mutation-error',
					'HX-Reselect' => 'unset',
					'HX-Reswap'   => 'outerHTML',
				),
			);
		}

		$type          = ReleaseSwitchWorkflowController::strict_requested_type( $request );
		$identifier    = ReleaseSwitchWorkflowController::requested_identifier( $request );
		$revision      = ReleaseSwitchWorkflowController::requested_revision( $request );
		$enable_action = ReleaseSwitchWorkflowController::request_boundary( fn (): string => $this->releases->nonce_action( 'enable', $type, $identifier, $revision ), '' );
		$enable        = '' !== $enable_action ? wp_create_nonce( $enable_action ) : '';
		$package       = new AdminPackageProjection(
			$type,
			$identifier,
			$identifier,
			'',
			PackageSource::BRANCH->value,
			$revision,
			DeploymentPolicy::MANUAL->value,
			ReleaseSwitchWorkflowController::return_url( $type, $identifier, true )
		);
		$is_latest     = '0' !== (string) ( $request['is_latest_eligible'] ?? '1' );

		return self::htmx_html( fn () => $this->display->render_switch_confirmation_dialog( $package, $result['data'], $enable, $is_latest ) )
			+ array( 'headers' => self::DIALOG_HOST_HEADERS );
	}

	public function handle_switch_check_post(): never {
		if ( AdminHttpTransport::is_htmx_request() ) {
			$response = \RAN\Activity\ActivityStore::announce_after(
				fn (): array => $this->process_switch_check_htmx_request( $this->post_request() )
			);
			AdminHttpTransport::send_htmx_fragment( $response['status'], $response['html'] );
		}

		$this->redirect_to(
			\RAN\Activity\ActivityStore::announce_after(
				fn (): string => $this->process_switch_check_post_request( $this->post_request() )
			)
		);
	}

	/**
	 * Process an HTMX Switch to releases check/recheck POST and return the panel + OOB summary fragment (#1604).
	 *
	 * @param array<string, mixed> $request
	 * @return array{status:int,html:string}
	 */
	public function process_switch_check_htmx_request( array $request ): array {
		$result = $this->process_switch_check_request( $request );
		$data   = $result['data'];
		if ( true !== ( $data['authorized'] ?? false ) ) {
			return array(
				'status' => 'forbidden' === $result['code'] ? 403 : 400,
				'html'   => '',
			);
		}
		$status = $data['status'] ?? null;
		if ( ! $status instanceof ReleaseTrackingStatus || PackageSource::BRANCH->value !== $status->source() || 'kept_missing' === $result['code'] ) {
			return array(
				'status' => 409,
				'html'   => '',
			);
		}

		$type            = $status->type();
		$identifier      = $status->identifier();
		$revision        = $status->source_revision();
		$channel         = 'prerelease' === ( $data['channel'] ?? '' ) ? 'prerelease' : 'stable';
		$provider_code   = is_string( $data['provider_code'] ?? null ) ? $data['provider_code'] : '';
		$settings_url    = ReleaseSwitchWorkflowController::return_url( $type, $identifier, true );
		$package         = new AdminPackageProjection( $type, $identifier, $identifier, $provider_code, $status->source(), $revision, $status->deployment_policy(), $settings_url, is_string( $data['subdirectory'] ?? null ) ? $data['subdirectory'] : '', is_string( $data['branch'] ?? null ) ? $data['branch'] : '' );
		$nonces          = $this->package_nonce_actions( $package, $status );
		$updates_off     = $this->switch_workflow->updates_forced_off_for_display();
		$credentials_url = '' !== $provider_code && current_user_can( 'manage_options' ) ? ProviderTabLinks::link( $this->links, ReleaseSwitchWorkflowController::admin_page_url( 'admin.php' ), $provider_code, '&view=credentials' ) : null;
		/** @var StoredSwitchCheckRecord|null $kept */
		$kept           = is_array( $data['record'] ?? null ) ? $data['record'] : null;
		$rate_limit     = is_array( $data['rate_limit'] ?? null ) ? $data['rate_limit'] : null;
		$message_suffix = is_string( $data['message_suffix'] ?? null ) ? $data['message_suffix'] : '';
		$result_message = is_string( $data['message'] ?? null ) ? $data['message'] : '';
		$check_notice   = match ( true ) {
			true === ( $data['cooldown_active'] ?? false ) && '' !== $result_message => $result_message,
			null !== $rate_limit => trim( ProviderFailure::rate_limit_message( $rate_limit ) . ( '' !== $message_suffix ? ' ' . $message_suffix : '' ) ),
			! $result['successful'] => '' !== $result_message ? $result_message : __( 'Published releases could not be checked. No package was installed and no package settings were changed.', 'ran-booster' ),
			default => '',
		};
		$candidates     = array();
		$picker_message = '';
		if ( $result['successful'] && ! $updates_off && 'disabled' !== $status->deployment_policy() && $status->eligibility()->eligible() && '' === ReleaseTrackingOperations::repository_blocker( $status ) && '' !== ( $nonces['enable'] ?? '' ) ) {
			$listing = ReleaseSwitchWorkflowController::request_boundary( fn (): array => $this->managed_browser->list_candidates( $type, $identifier, $revision, $channel, true ), null );
			if ( null !== $listing && $listing['successful'] && is_array( $listing['data']['candidates'] ?? null ) ) {
				$candidates = $listing['data']['candidates'];
			} else {
				$list_rate_limit = is_array( $listing['data']['rate_limit'] ?? null ) ? $listing['data']['rate_limit'] : null;
				$picker_message  = null !== $list_rate_limit ? ProviderFailure::rate_limit_message( $list_rate_limit ) : __( "Releases couldn't be loaded.", 'ran-booster' );
			}
		}

		$selected_release_id = is_string( $request['selected_release_id'] ?? null ) ? sanitize_text_field( wp_unslash( $request['selected_release_id'] ) ) : '';
		if ( 'kept_only' === $result['code'] ) {
			return self::htmx_html( fn () => $this->display->render_switch_release_picker( $channel, $candidates, $picker_message, $selected_release_id ) );
		}

		return self::htmx_html(
			fn () => $this->display->render_switch_to_releases_panel(
				$package,
				$status,
				$settings_url,
				$channel,
				$nonces,
				repository_conflict: $this->repository_conflict_packages( $package, $status ),
				updates_forced_off: $updates_off,
				manage_credentials_url: $credentials_url,
				kept_switch_check: $kept,
				htmx_fragment: array(
					'check_notice'           => $check_notice,
					'release_candidates'     => $candidates,
					'release_picker_message' => $picker_message,
					'selected_release_id'    => $selected_release_id,
				)
			)
		);
	}

	/**
	 * Process a no-JS Switch to releases check/recheck POST and build its PRG redirect URL (#1476).
	 *
	 * @param array<string, mixed> $request
	 */
	public function process_switch_check_post_request( array $request ): string {
		return $this->switch_workflow->process_switch_check_post_request( $request, $this->result_query_arguments( ... ) );
	}

	/**
	 * Run the read-only Switch to releases 8-gate readiness check, persist the kept result,
	 * and return the structured outcome for HTMX fragment or no-JS PRG callers (#1476, #1604).
	 *
	 * @param array<string, mixed> $request
	 * @return array{successful:bool,code:string,data:array<string, mixed>}
	 */
	public function process_switch_check_request( array $request ): array {
		return $this->switch_workflow->process_switch_check_request( $request );
	}

	/**
	 * Process an HTMX Switch to branch lookup POST and return the lookup/error fragment (#1605).
	 *
	 * @param array<string, mixed> $request
	 * @return array{status:int,html:string,headers?:array<string,string>}
	 */
	public function process_return_branch_lookup_htmx_request( array $request ): array {
		$result = $this->process_return_branch_lookup_request( $request );
		$error  = self::htmx_error_response( $result['code'] );
		if ( null !== $error ) {
			return $error;
		}
		return self::htmx_html(
			fn () => $this->display->render_return_lookup_fragment(
				$result,
				__( 'The target branch could not be checked. No package was installed and no package settings were changed.', 'ran-booster' )
			)
		) + array( 'headers' => array( 'HX-Reselect' => 'unset' ) );
	}

	/**
	 * Process an HTMX Switch to branch list-branches POST and return the branch picker fragment (#1605).
	 *
	 * @param array<string, mixed> $request
	 * @return array{status:int,html:string,headers?:array<string,string>}
	 */
	public function process_return_branch_list_htmx_request( array $request ): array {
		$result = $this->process_return_branch_list_request( $request );
		$error  = self::htmx_error_response( $result['code'] );
		if ( null !== $error ) {
			return $error;
		}
		return self::htmx_html( fn () => $this->display->render_return_branch_picker_fragment( $result ) )
			+ array( 'headers' => array( 'HX-Reselect' => 'unset' ) );
	}

	/**
	 * Process an HTMX Switch to branch preflight POST and return Step 2 readiness + Dialog source or retargeted error fragment (#1605, #2891).
	 *
	 * @param array<string, mixed> $request
	 * @return array{status:int,html:string,headers?:array<string,string>}
	 */
	public function process_return_preflight_htmx_request( array $request ): array {
		$result = $this->process_return_preflight_request( $request );
		$error  = self::htmx_error_response( $result['code'] );
		if ( null !== $error ) {
			return $error;
		}
		if ( ! $result['successful'] ) {
			return self::htmx_html(
				fn () => $this->display->render_return_lookup_fragment(
					$result,
					__( 'The target branch could not be checked. No package was installed and no package settings were changed.', 'ran-booster' )
				)
			) + array(
				'headers' => array(
					'HX-Retarget' => '#ran-booster-return-lookup-stage',
					'HX-Reselect' => 'unset',
					'HX-Reswap'   => 'innerHTML',
				),
			);
		}

		$type          = ReleaseSwitchWorkflowController::strict_requested_type( $request );
		$identifier    = ReleaseSwitchWorkflowController::requested_identifier( $request );
		$revision      = ReleaseSwitchWorkflowController::requested_revision( $request );
		$settings_url  = ReleaseSwitchWorkflowController::return_url( $type, $identifier, true );
		$subdirectory  = is_string( $request['return_subdirectory'] ?? null ) ? sanitize_text_field( wp_unslash( $request['return_subdirectory'] ) ) : '';
		$return_action = ReleaseSwitchWorkflowController::request_boundary( fn (): string => $this->releases->nonce_action( 'return_to_branch', $type, $identifier, $revision ), '' );
		$return_act    = '' !== $return_action ? wp_create_nonce( $return_action ) : '';
		$package       = new AdminPackageProjection(
			$type,
			$identifier,
			$identifier,
			'',
			PackageSource::RELEASE_ASSET->value,
			$revision,
			DeploymentPolicy::MANUAL->value,
			$settings_url,
			$subdirectory
		);

		return self::htmx_html( fn () => $this->display->render_return_readiness_step_fragment( $package, $result['data'], $return_act, $settings_url, $subdirectory ) )
			+ array( 'headers' => array( 'HX-Reselect' => 'unset' ) );
	}

	/**
	 * Process an HTMX Managed Release Browser candidate-list POST (#1605).
	 *
	 * @param array<string, mixed> $request
	 * @return array{status:int,html:string}
	 */
	public function process_managed_release_list_htmx_request( array $request ): array {
		$outcome = $this->process_managed_browser_request( 'list_candidates', $request );
		$error   = self::htmx_error_response( $outcome['code'] );
		if ( null !== $error ) {
			return $error;
		}
		$type       = ReleaseSwitchWorkflowController::strict_requested_type( $request );
		$identifier = ReleaseSwitchWorkflowController::requested_identifier( $request );
		$revision   = ReleaseSwitchWorkflowController::requested_revision( $request );
		$channel    = ReleaseSwitchWorkflowController::release_channel_from( $request );
		$status     = ReleaseSwitchWorkflowController::request_boundary( fn (): ?ReleaseTrackingStatus => $this->tracking->status( $type, $identifier, $revision ), null );

		return self::htmx_html( fn () => $this->display->render_managed_candidate_results( $outcome, $status, '' !== $channel ? $channel : 'stable' ) );
	}

	/**
	 * Process an HTMX Managed Release Browser inspect/Review dialog POST (#1605, #2891).
	 *
	 * @param array<string, mixed> $request
	 * @return array{status:int,html:string,headers?:array<string,string>}
	 */
	public function process_managed_release_inspect_htmx_request( array $request ): array {
		$outcome = $this->process_managed_browser_request( 'inspect_candidate', $request );
		$error   = self::htmx_error_response( $outcome['code'] );
		if ( null !== $error ) {
			return $error;
		}
		$type              = ReleaseSwitchWorkflowController::strict_requested_type( $request );
		$identifier        = ReleaseSwitchWorkflowController::requested_identifier( $request );
		$revision          = ReleaseSwitchWorkflowController::requested_revision( $request );
		$channel           = ReleaseSwitchWorkflowController::release_channel_from( $request );
		$status            = ReleaseSwitchWorkflowController::request_boundary( fn (): ?ReleaseTrackingStatus => $this->tracking->status( $type, $identifier, $revision ), null );
		$policy            = null !== $status ? $status->deployment_policy() : '';
		$requested_version = is_string( $request['release_version'] ?? null ) ? sanitize_text_field( wp_unslash( $request['release_version'] ) ) : '';
		$screen_is_theme   = 'theme' === $type;
		$is_multisite      = is_multisite();
		$screen_file       = $screen_is_theme ? 'themes.php' : 'plugins.php';
		$screen_cap        = $screen_is_theme ? ( $is_multisite ? 'manage_network_themes' : 'switch_themes' ) : ( $is_multisite ? 'manage_network_plugins' : 'activate_plugins' );
		$screen_url        = current_user_can( $screen_cap ) ? ( $is_multisite ? network_admin_url( $screen_file ) : admin_url( $screen_file ) ) : '';

		return self::htmx_html(
			fn () => $this->display->render_managed_release_review_dialog(
				$outcome,
				$type,
				$identifier,
				$revision,
				'' !== $channel ? $channel : 'stable',
				$screen_url,
				$policy,
				$requested_version
			)
		) + array( 'headers' => self::DIALOG_HOST_HEADERS );
	}

	/**
	 * Process an HTMX prospective Create/Connect candidate-list POST (#1605, #2887).
	 *
	 * @param array<string, mixed> $request
	 * @return array{status:int,html:string}
	 */
	public function process_prospective_list_htmx_request( array $request ): array {
		$outcome = $this->process_prospective_request( 'list_candidates', $request );
		$error   = self::htmx_error_response( $outcome['code'], allow_conflict: false );
		if ( null !== $error ) {
			return $error;
		}
		$type                = '' !== $outcome['type'] ? $outcome['type'] : 'plugin';
		$channel             = array_key_exists( 'release_channel', $request ) ? ReleaseSwitchWorkflowController::release_channel_from( $request ) : 'stable';
		$connecting          = is_array( $request['ran_booster'] ?? null ) && is_string( $request['ran_booster']['connect'] ?? null ) && '' !== trim( $request['ran_booster']['connect'] );
		$release_selected    = is_scalar( $request['release_selected'] ?? null ) && '1' === (string) $request['release_selected'];
		$selected_release_id = is_string( $request['ran_booster_release_candidate'] ?? null ) ? wp_unslash( $request['ran_booster_release_candidate'] ) : '';

		return self::htmx_html(
			fn () => $this->display->render_prospective_list_fragment(
				$outcome,
				$type,
				'' !== $channel ? $channel : 'stable',
				$connecting,
				$release_selected,
				$selected_release_id
			)
		);
	}

	/**
	 * Process an HTMX prospective Create/Connect release-inspect POST (#1605, #2887).
	 *
	 * @param array<string, mixed> $request
	 * @return array{status:int,html:string}
	 */
	public function process_prospective_inspect_htmx_request( array $request ): array {
		$outcome = $this->process_prospective_request( 'inspect', $request );
		$error   = self::htmx_error_response( $outcome['code'], allow_conflict: false );
		if ( null !== $error ) {
			return $error;
		}
		$type           = '' !== $outcome['type'] ? $outcome['type'] : 'plugin';
		$channel        = array_key_exists( 'release_channel', $request ) ? ReleaseSwitchWorkflowController::release_channel_from( $request ) : 'stable';
		$raw_version    = is_string( $request['release_version'] ?? null ) ? trim( sanitize_text_field( wp_unslash( $request['release_version'] ) ) ) : '';
		$raw_tag        = is_string( $request['release_tag'] ?? null ) ? trim( sanitize_text_field( wp_unslash( $request['release_tag'] ) ) ) : '';
		$clean_ver      = ltrim( $raw_version, 'vV' );
		$version_label  = '' !== $clean_ver ? 'v' . $clean_ver : $raw_tag;
		$branch_paused  = PackageSourceGate::pauses( PackageSource::BRANCH );
		$ran_booster    = is_array( $request['ran_booster'] ?? null ) ? $request['ran_booster'] : array();
		$connect_id     = is_string( $ran_booster['connect'] ?? null ) ? trim( sanitize_text_field( wp_unslash( $ran_booster['connect'] ) ) ) : '';
		$connecting     = '' !== $connect_id;
		$package_name   = is_string( $request['connect_package_name'] ?? null ) && '' !== trim( $request['connect_package_name'] )
			? sanitize_text_field( wp_unslash( $request['connect_package_name'] ) )
			: $connect_id;
		$provider_label = is_string( $request['connect_provider_label'] ?? null )
			? sanitize_text_field( wp_unslash( $request['connect_provider_label'] ) )
			: '';
		$wc_marker      = is_string( $request['connect_working_copy_marker'] ?? null )
			? sanitize_text_field( wp_unslash( $request['connect_working_copy_marker'] ) )
			: '';
		$connect_docs   = ReleaseSwitchWorkflowController::admin_page_url( 'admin.php?page=ran-booster&tab=documentation#ran-booster-working-copies' );
		$connect_fields = array();
		if ( $connecting ) {
			foreach ( array( 'provider', 'repository', 'credential_id', 'provider_repository_id', 'provider_repository_identity_source', 'deployment_policy', 'connect' ) as $field_key ) {
				if ( is_string( $ran_booster[ $field_key ] ?? null ) ) {
					$connect_fields[ $field_key ] = wp_unslash( $ran_booster[ $field_key ] );
				}
			}
		}
		$other_url = '';
		if ( ! $connecting ) {
			$other_base = ReleaseSwitchWorkflowController::admin_page_url( 'admin.php?page=ran-booster-' . ( 'theme' === $type ? 'plugins' : 'themes' ) . '-create' );
			$other_args = array();
			$provider   = is_string( $ran_booster['provider'] ?? null ) ? sanitize_key( wp_unslash( $ran_booster['provider'] ) ) : '';
			$repository = is_string( $ran_booster['repository'] ?? null ) ? trim( sanitize_text_field( wp_unslash( $ran_booster['repository'] ) ) ) : '';
			if ( '' !== $provider ) {
				$other_args['provider'] = $provider;
			}
			if ( '' !== $repository ) {
				$other_args['return_repository'] = $repository;
			}
			$other_url = array() !== $other_args ? add_query_arg( $other_args, $other_base ) : $other_base;
		}

		return self::htmx_html(
			fn () => $this->display->render_prospective_inspect_fragment(
				$outcome,
				$type,
				$version_label,
				$branch_paused,
				$connecting,
				$package_name,
				$provider_label,
				$wc_marker,
				$connect_docs,
				$other_url,
				$connect_fields,
				'' !== $channel ? $channel : 'stable'
			)
		);
	}

	/**
	 * Run read-only bounded branch listing for the Switch to branch panel's List branches action (#1505).
	 *
	 * @param array<string, mixed> $request
	 * @return array{successful:bool,code:string,data:array<string, mixed>}
	 */
	public function process_return_branch_list_request( array $request ): array {
		return $this->switch_workflow->process_return_branch_list_request( $request );
	}

	/**
	 * Run read-only branch verification for the Switch to branch panel's Look up action.
	 *
	 * @param array<string, mixed> $request
	 * @return array{successful:true,code:string,data:ReturnLookupResult}|SwitchError
	 */
	public function process_return_branch_lookup_request( array $request ): array {
		return $this->switch_workflow->process_return_branch_lookup_request( $request );
	}

	/**
	 * Run read-only preflight before opening the inline Switch to branch confirmation step.
	 *
	 * @param array<string, mixed> $request
	 * @return array{successful:true,code:string,data:ReturnOption}|SwitchError
	 */
	public function process_return_preflight_request( array $request ): array {
		return $this->switch_workflow->process_return_preflight_request( $request );
	}

	/**
	 * Run read-only preflight before opening the interactive Branch-to-Releases confirmation dialog.
	 *
	 * @param array<string, mixed> $request
	 * @return array{successful:bool,code:string,data:array<string, mixed>}
	 */
	public function process_switch_preflight_request( array $request ): array {
		return $this->switch_workflow->process_switch_preflight_request( $request );
	}

	/**
	 * @param array<string,mixed> $request
	 * @return array{code:string,successful:bool,data:array<mixed>}
	 */

	public function process_managed_browser_request( string $operation, array $request ): array {
		$type       = ReleaseSwitchWorkflowController::strict_requested_type( $request );
		$identifier = ReleaseSwitchWorkflowController::requested_identifier( $request );
		$revision   = ReleaseSwitchWorkflowController::requested_revision( $request );
		$channel    = ReleaseSwitchWorkflowController::release_channel_from( $request );
		$nonce      = is_string( $request['_wpnonce'] ?? null ) ? sanitize_text_field( wp_unslash( $request['_wpnonce'] ) ) : '';
		$fallback   = array(
			'code'       => 'invalid_request',
			'successful' => false,
			'data'       => array(),
		);
		if ( ! in_array( $operation, array( 'list_candidates', 'inspect_candidate' ), true )
			|| '' === $type || '' === $identifier || $revision < 1 || '' === $channel ) {
			return $fallback;
		}
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' ) ) {
			return array(
				'code'       => 'forbidden',
				'successful' => false,
				'data'       => array(),
			);
		}
		$action = ReleaseSwitchWorkflowController::request_boundary( fn (): string => $this->releases->nonce_action( $operation, $type, $identifier, $revision, $channel ), '' );
		if ( '' === $action || '' === $nonce || false === wp_verify_nonce( $nonce, $action ) ) {
			return $fallback;
		}
		$release_id = is_string( $request['release_id'] ?? null ) ? wp_unslash( $request['release_id'] ) : '';
		$tag        = is_string( $request['release_tag'] ?? null ) ? wp_unslash( $request['release_tag'] ) : '';

		$view_source        = $request['view_source'] ?? '';
		$updates_forced_off = $this->switch_workflow->updates_forced_off_for_display();
		$outcome            = ReleaseSwitchWorkflowController::request_boundary(
			fn (): array => 'list_candidates' === $operation
				? $this->managed_browser->list_candidates( $type, $identifier, $revision, $channel, 'branch' === $view_source )
				: $this->managed_browser->inspect( $type, $identifier, $revision, $release_id, $tag, $channel, $action, $updates_forced_off ),
			array(
				'code'       => 'unable_to_check',
				'successful' => false,
				'data'       => array(),
			)
		);

		if ( 'inspect_candidate' === $operation && $outcome['successful'] && 'native_offer' === ( $outcome['data']['chosen_refusal'] ?? '' ) ) {
			$status = ReleaseSwitchWorkflowController::request_boundary( fn (): ?ReleaseTrackingStatus => $this->tracking->status( $type, $identifier, $revision ), null );
			if ( null !== $status ) {
				$action_url = $this->display->native_update_url( $status );
				if ( '' !== $action_url ) {
					$outcome['data']['native_update_url'] = html_entity_decode( $action_url, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				}
			}
		}

		$outcome['data'] = $this->lookup_data( $outcome['code'], $outcome['data'] );

		return $outcome;
	}

	/**
	 * @param array<string,mixed> $request
	 * @return array{type:string,identifier:string,code:string,successful:bool,data:array<mixed>}
	 */

	public function process_prospective_request( string $operation, array $request ): array {
		$type     = ReleaseSwitchWorkflowController::strict_requested_type( $request );
		$fallback = $this->prospective_outcome( $type, 'invalid_request' );
		if ( 'install' === $operation && array_key_exists( 'ran_booster_release_install_mode', $request ) ) {
			if ( ! is_string( $request['ran_booster_release_install_mode'] ) ) {
				return $fallback;
			}
			$install_mode = sanitize_key( wp_unslash( $request['ran_booster_release_install_mode'] ) );
			if ( 'one_shot' === $install_mode ) {
				$operation = 'install_one_shot';
			} elseif ( '' !== $install_mode ) {
				return $fallback;
			}
		}
		if ( ! in_array( $operation, array( 'list_candidates', 'inspect', 'install', 'install_one_shot' ), true ) || '' === $type ) {
			return $fallback;
		}
		$is_install  = in_array( $operation, array( 'install', 'install_one_shot' ), true );
		$nonce_field = $is_install ? 'ran_booster_release_install_nonce' : '_wpnonce';
		$nonce       = is_string( $request[ $nonce_field ] ?? null ) ? sanitize_text_field( wp_unslash( $request[ $nonce_field ] ) ) : '';
		$connect     = 'list_candidates' === $operation ? null : $this->requested_connect_identifier( $request, $type );
		if ( false === $connect || ( 'install_one_shot' === $operation && null !== $connect ) ) {
			return $fallback;
		}
		if ( ! current_user_can( 'manage_options' )
			|| ! current_user_can( 'plugin' === $type ? 'install_plugins' : 'install_themes' )
			|| ( null !== $connect && ! current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' ) ) ) {
			return $this->prospective_outcome( $type, 'forbidden' );
		}
		$nonce_policy = DeploymentPolicy::MANUAL;
		if ( $is_install ) {
			$requested_policy = $this->requested_initial_policy( $request );
			if ( null === $requested_policy ) {
				return $fallback;
			}
			$nonce_policy = $requested_policy;
		}
		$nonce_identifier = 'install' === $operation ? $connect : null;
		$nonce_connect    = 'install' === $operation && null !== $connect;
		$nonce_action     = ReleaseSwitchWorkflowController::request_boundary( fn (): string => $this->prospective->nonce_action( $operation, $type, $nonce_identifier, $nonce_policy, $nonce_connect ), null );
		if ( null === $nonce_action || '' === $nonce_action ) {
			return $this->prospective_outcome( $type, 'service_unavailable' );
		}
		if ( '' === $nonce || false === wp_verify_nonce( $nonce, $nonce_action ) ) {
			if ( $is_install ) {
				\RAN\Admin\Component\NonceField::assert_htmx_nonce(
					$nonce_action,
					$nonce_field,
					'ran-booster-package-mutation-error',
					null,
					$nonce,
					static fn (): false => false
				);
			}
			return $fallback;
		}

		$initial_policy = $nonce_policy;
		if ( 'inspect' === $operation ) {
			$requested_policy = $this->requested_initial_policy( $request );
			if ( null === $requested_policy ) {
				return $fallback;
			}
			$initial_policy = $requested_policy;
		}

		// Domain fields stay unread until authority is proven; repository fields stay raw so decode_request() unslashes them once.
		$repository      = is_array( $request['ran_booster'] ?? null ) ? $request['ran_booster'] : array();
		$release_id      = is_string( $request['release_id'] ?? null )
			? wp_unslash( $request['release_id'] ) : '';
		$tag             = is_string( $request['release_tag'] ?? null ) ? wp_unslash( $request['release_tag'] ) : '';
		$fingerprint     = 'install_one_shot' === $operation ? '' : ( is_string( $request['release_fingerprint'] ?? null ) ? wp_unslash( $request['release_fingerprint'] ) : '' );
		$artifact_id     = '';
		$artifact_sha256 = '';
		$listing_proof   = '';
		if ( 'install_one_shot' === $operation ) {
			if ( ( array_key_exists( 'release_artifact_identity', $request ) && ! is_string( $request['release_artifact_identity'] ) )
				|| ( array_key_exists( 'release_artifact_sha256', $request ) && ! is_string( $request['release_artifact_sha256'] ) )
				|| ( array_key_exists( 'release_listing_proof', $request ) && ! is_string( $request['release_listing_proof'] ) ) ) {
				return $fallback;
			}
			$artifact_id     = is_string( $request['release_artifact_identity'] ?? null ) ? wp_unslash( $request['release_artifact_identity'] ) : '';
			$artifact_sha256 = is_string( $request['release_artifact_sha256'] ?? null ) ? wp_unslash( $request['release_artifact_sha256'] ) : '';
			$listing_proof   = is_string( $request['release_listing_proof'] ?? null ) ? wp_unslash( $request['release_listing_proof'] ) : '';
		}
		$channel         = array_key_exists( 'release_channel', $request ) ? ReleaseSwitchWorkflowController::release_channel_from( $request ) : 'stable';
		$confirm_older   = null !== $connect && is_scalar( $repository['confirm_older'] ?? null ) && '1' === (string) $repository['confirm_older'];
		$confirm_replace = null === $connect || ( is_scalar( $repository['confirm_replace'] ?? null ) && '1' === (string) $repository['confirm_replace'] );
		// Any saved credential or lookup profile needs secret authority before a provider call (#1329).
		if ( PackageRepositoryRequestResolver::chooses_credential( $repository, null ) && ! CredentialAuthority::held() ) {
			return $this->prospective_outcome( $type, 'forbidden' );
		}

		$outcome         = ReleaseSwitchWorkflowController::request_boundary(
			fn (): array => 'list_candidates' === $operation
				? $this->list_prospective_candidates( $type, $repository, $channel )
				: $this->execute_prospective_operation( $operation, $type, $repository, $release_id, $tag, $fingerprint, $channel, $initial_policy, $connect, $confirm_older, $confirm_replace, $artifact_id, $artifact_sha256, $listing_proof ),
			$this->prospective_outcome( $type, 'service_unavailable' )
		);
		$outcome['data'] = $this->lookup_data( $outcome['code'], $outcome['data'] );

		return $outcome;
	}

	/**
	 * Map prospective release_invalid rejections and unable_to_check provider/rate-limit facts into signed PRG notice fields.
	 *
	 * @param array{type:string,identifier:string,code:string,successful:bool,data:array<mixed>,reason?:string,detail?:string,other_provider?:string,other_repository?:string} $outcome
	 * @param array<string, mixed>                                                                                                                                             $request
	 * @return array{type:string,identifier:string,code:string,successful:bool,data:array<mixed>,reason?:string,detail?:string,other_provider?:string,other_repository?:string}
	 */
	private function map_prospective_install_redirect_outcome( array $outcome, array $request ): array {
		if ( $outcome['successful'] ) {
			return $outcome;
		}
		if ( 'unable_to_check' === $outcome['code'] ) {
			$provider_failure = is_string( $outcome['data']['provider_failure'] ?? null ) ? $outcome['data']['provider_failure'] : '';
			if ( in_array( $provider_failure, ProviderFailure::REQUEST_REASONS, true ) ) {
				$outcome['reason'] = $provider_failure;
			}
			$rate_limit = $outcome['data']['rate_limit'] ?? null;
			if ( is_array( $rate_limit ) ) {
				if ( '' === ( $outcome['reason'] ?? '' ) ) {
					$outcome['reason'] = 'rate_limited';
				}
				$rate_limit_detail = $this->rate_limit_detail( $rate_limit );
				if ( '' !== $rate_limit_detail ) {
					$outcome['detail'] = $rate_limit_detail;
				}
			}

			return $outcome;
		}
		if ( 'release_invalid' !== $outcome['code'] ) {
			return $outcome;
		}
		$reason = is_string( $outcome['data']['rejection_reason'] ?? null ) ? $outcome['data']['rejection_reason'] : '';
		if ( '' === $reason ) {
			return $outcome;
		}
		if ( 'package_type_mismatch' === $reason ) {
			$outcome['code'] = 'package_type_mismatch';
			$package         = is_array( $request['ran_booster'] ?? null ) ? $request['ran_booster'] : array();
			$provider        = is_string( $package['provider'] ?? null ) ? sanitize_key( wp_unslash( $package['provider'] ) ) : '';
			$repository      = is_string( $package['repository'] ?? null ) ? trim( wp_unslash( $package['repository'] ) ) : '';
			if ( 1 === preg_match( '/\A[a-z][a-z0-9_-]{0,31}\z/D', $provider ) ) {
				$outcome['other_provider'] = $provider;
			}
			if ( '' !== $repository && PackageConnectionEligibility::is_supported_repository( $repository ) ) {
				$outcome['other_repository'] = $repository;
			}

			return $outcome;
		}
		if ( in_array( $reason, array( 'digest_missing', 'package_asset_missing', 'package_asset_ambiguous' ), true ) ) {
			$outcome['code']   = 'release_unavailable';
			$outcome['reason'] = $reason;
			$tag               = is_string( $request['release_tag'] ?? null ) ? ReleaseTrackingPreflight::detail( wp_unslash( $request['release_tag'] ) ) : '';
			if ( '' !== $tag && 'digest_missing' !== $reason ) {
				$outcome['detail'] = $tag;
			}

			return $outcome;
		}
		if ( 'release_identity_mismatch' === $reason ) {
			$outcome['code']   = 'invalid_release_assets';
			$outcome['reason'] = 'release_identity_mismatch';

			return $outcome;
		}
		$outcome['code'] = match ( $reason ) {
			'package_header_missing'     => 'release_header_missing',
			'package_header_invalid'     => 'release_header_invalid',
			'package_archive_unreadable' => 'release_archive_unreadable',
			'download_digest_mismatch',
			'package_archive_too_large',
			'package_archive_size_invalid',
			'package_archive_entry_limit',
			'package_archive_path_unsafe',
			'package_archive_path_duplicate',
			'package_archive_root_invalid',
			'package_update_uri_missing',
			'package_update_uri_invalid',
			'package_compatibility_invalid',
			'package_header_ambiguous',
			'release_version_invalid',
			'release_version_mismatch'   => $reason,
			default                      => 'release_invalid',
		};
		if ( 'package_compatibility_invalid' === $outcome['code'] ) {
			$compat_detail = ManagedReleaseSourceBridge::encode_compatibility_requirements(
				is_string( $outcome['data']['requires_php'] ?? null ) ? $outcome['data']['requires_php'] : '',
				is_string( $outcome['data']['requires_wordpress'] ?? null ) ? $outcome['data']['requires_wordpress'] : ''
			);
			if ( '' !== $compat_detail ) {
				$outcome['detail'] = $compat_detail;
			}
		}

		return $outcome;
	}

	/** Pack structured rate-limit facts into the bounded detail token shared with ReleaseManagementDisplay. */
	private function rate_limit_detail( mixed $rate_limit ): string {
		if ( ! is_array( $rate_limit ) ) {
			return '';
		}
		$retry_at       = $rate_limit['retry_at'] ?? null;
		$provider_label = is_string( $rate_limit['provider'] ?? null ) ? trim( $rate_limit['provider'] ) : '';
		$safe_label     = '' !== $provider_label && ReleaseTrackingPreflight::detail( $provider_label ) === $provider_label ? $provider_label : '';
		if ( is_int( $retry_at ) && $retry_at > 0 ) {
			$candidate_detail = '' !== $safe_label ? $retry_at . ':' . $safe_label : (string) $retry_at;

			return ReleaseTrackingPreflight::detail( $candidate_detail ) === $candidate_detail
				? $candidate_detail
				: (string) $retry_at;
		}

		return '' !== $safe_label ? ':' . $safe_label : '';
	}

	/**
	 * Read the optional Connect package identifier for prospective release inspect/install without traversing secret fields.
	 *
	 * @param array<string, mixed> $request
	 * @return string|null|false Null when not connecting, string when valid, false when malformed.
	 */
	private function requested_connect_identifier( array $request, string $type ): string|null|false {
		$package = $request['ran_booster'] ?? null;
		if ( ! is_array( $package ) || ! array_key_exists( 'connect', $package ) ) {
			return null;
		}
		if ( ! is_string( $package['connect'] ) ) {
			return false;
		}
		$identifier = wp_unslash( $package['connect'] );
		if ( '' === $identifier ) {
			return null;
		}

		return PackageConnectionEligibility::is_supported_identifier( $type, $identifier ) ? $identifier : false;
	}

	/**
	 * Read the optional initial deployment policy for prospective release inspect/install without traversing secret fields.
	 *
	 * @param array<string, mixed> $request
	 */
	private function requested_initial_policy( array $request ): ?\RAN\Deployment\DeploymentPolicy {
		$package = $request['ran_booster'] ?? null;
		if ( ! is_array( $package ) || ! array_key_exists( 'deployment_policy', $package ) ) {
			return \RAN\Deployment\DeploymentPolicy::MANUAL;
		}
		if ( ! is_string( $package['deployment_policy'] ) ) {
			return null;
		}

		return \RAN\Deployment\DeploymentPolicy::tryFrom( sanitize_key( wp_unslash( $package['deployment_policy'] ) ) );
	}

	/**
	 * Replaces the internal rate-limit marker with the shared lookup-credential hint. The marker is only
	 * set for an anonymous public lookup, so a selected lookup credential never reaches this branch.
	 *
	 * @param array<mixed> $data
	 * @return array<mixed>
	 */
	private function lookup_data( string $code, array $data ): array {
		$provider = $data['rate_limited_provider'] ?? null;
		unset( $data['rate_limited_provider'] );
		if ( 'unable_to_check' === $code && is_string( $provider ) ) {
			$data['lookup_hint'] = ProviderTabLinks::lookup_hint( $this->links, ReleaseSwitchWorkflowController::admin_page_url( 'admin.php' ), $provider );
		}

		return $data;
	}

	/** @return array{type:string,identifier:string,code:string,successful:bool,data:array<mixed>} */
	private function prospective_outcome( string $type, string $code ): array {
		return array(
			'type'       => in_array( $type, array( 'plugin', 'theme' ), true ) ? $type : 'plugin',
			'identifier' => '',
			'code'       => $code,
			'successful' => false,
			'data'       => array(),
		);
	}

	/** Read tracking status from a validated package projection. */
	private function package_status( object $package ): ?ReleaseTrackingStatus {
		if ( ! $package instanceof PackageDisplayProjection ) {
			return null;
		}

		return ReleaseSwitchWorkflowController::request_boundary(
			fn (): ?ReleaseTrackingStatus => $this->tracking->status( $package->type(), $package->identifier(), $package->source_revision() ),
			null
		);
	}

	/** @return list<array{name:string,url:string,type:string}> */
	private function repository_conflict_packages( PackageDisplayProjection $package, ?ReleaseTrackingStatus $status ): array {
		if ( null === $status || ! in_array( $status->failure_code(), array( 'release_repository_conflict', 'repository_release_owner_exists' ), true ) ) {
			return array();
		}
		$provider = $package->provider_code();
		$type_id  = 'plugin' === $status->type() ? 1 : ( 'theme' === $status->type() ? 2 : 0 );
		if ( '' === $provider || 0 === $type_id ) {
			return array();
		}
		$result = ReleaseSwitchWorkflowController::request_boundary(
			fn (): array => $this->source_guard->assess( $provider, $status->provider_repository_id(), $type_id, $status->identifier(), PackageSource::RELEASE_ASSET ),
			array()
		);
		if ( ! in_array( $result['code'] ?? null, array( 'repository_source_conflict', 'repository_release_owner_exists' ), true ) || ! is_array( $result['other_packages'] ?? null ) ) {
			return array();
		}

		$packages = array_map(
			fn ( array $other ): array => array(
				'name' => $this->conflict_package_name( (int) $other['type'], (string) $other['identifier'] ),
				'url'  => ReleaseSwitchWorkflowController::admin_page_url( 'admin.php?page=ran-booster-' . ( 2 === $other['type'] ? 'themes' : 'plugins' ) . '&package=' . rawurlencode( (string) $other['identifier'] ) ),
				'type' => 2 === $other['type'] ? 'theme' : 'plugin',
			),
			$result['other_packages']
		);
		if ( (int) ( $result['relationship_count'] ?? 0 ) > count( $packages ) + 1 ) {
			$packages[] = array(
				'name'     => __( 'View all conflicting packages', 'ran-booster' ),
				'url'      => add_query_arg(
					array(
						'page'       => 'ran-booster',
						'tab'        => $provider,
						'panel'      => 'repositories',
						'repository' => rawurlencode( $status->provider_repository_id() ),
					),
					ReleaseSwitchWorkflowController::admin_page_url( 'admin.php' )
				),
				'type'     => '',
				'view_all' => true,
			);
		}

		return $packages;
	}

	private function conflict_package_name( int $type, string $identifier ): string {
		if ( 1 === $type && function_exists( 'get_plugins' ) ) {
			$plugins = get_plugins();
			$name    = is_array( $plugins ) ? $plugins[ $identifier ]['Name'] ?? null : null;
			if ( is_string( $name ) && '' !== trim( $name ) && strlen( $name ) <= 255 ) {
				return $name;
			}
		}
		if ( 2 === $type && function_exists( 'wp_get_theme' ) ) {
			$theme = wp_get_theme( $identifier );
			$name  = is_object( $theme ) && is_callable( array( $theme, 'get' ) ) ? $theme->get( 'Name' ) : null;
			if ( is_string( $name ) && '' !== trim( $name ) && strlen( $name ) <= 255 ) {
				return $name;
			}
		}

		return $identifier;
	}

	private function package_nonce_action( string $operation, object $package, string $channel = '' ): ?string {
		if ( ! $package instanceof PackageDisplayProjection || $package->source_revision() < 1 ) {
			return null;
		}
		$action = ReleaseSwitchWorkflowController::request_boundary(
			fn (): string => $this->releases->nonce_action( $operation, $package->type(), $package->identifier(), $package->source_revision(), $channel ),
			''
		);

		return '' === $action ? null : $action;
	}

	/**
	 * @param array<string, mixed> $rows
	 * @param list<object>         $packages
	 * @return array{identifiers:list<string>,revisions:array<string,int>}|array{}
	 */
	private function management_coordinates( string $surface, array $rows, array $packages ): array {
		$identifiers = array();
		$revisions   = array();
		foreach ( $packages as $package ) {
			if ( ! $package instanceof PackageDisplayProjection ) {
				continue;
			}
			$identifier = $package->identifier();
			if ( $surface === $package->type() && 'release_asset' === $package->source() && isset( $rows[ $identifier ] ) ) {
				$identifiers[]            = $identifier;
				$revisions[ $identifier ] = $package->source_revision();
			}
		}

		return array() === $identifiers ? array() : array(
			'identifiers' => $identifiers,
			'revisions'   => $revisions,
		);
	}

	/** @return array<string,string> */
	private function package_nonce_actions( PackageDisplayProjection $package, ?ReleaseTrackingStatus $status ): array {
		$actions = array();
		foreach ( array( 'enable', 'refresh', 'change_channel', 'return_to_branch' ) as $operation ) {
			$nonce = $this->package_nonce_action( $operation, $package );
			if ( null !== $nonce ) {
				$actions[ $operation ] = wp_create_nonce( $nonce );
			}
		}
		if ( null !== $status && 'release_asset' === $status->source() ) {
			foreach ( array( 'list_candidates', 'inspect_candidate' ) as $operation ) {
				$nonce = $this->package_nonce_action( $operation, $package, $status->channel() );
				if ( null !== $nonce ) {
					$actions[ $operation ] = wp_create_nonce( $nonce );
				}
			}
			if ( '' !== ( $actions['return_to_branch'] ?? '' ) ) {
				$return_preflight = $this->package_nonce_action( 'return_preflight', $package );
				if ( null !== $return_preflight ) {
					$actions['return_preflight'] = wp_create_nonce( $return_preflight );
				}
			}
		} elseif ( null !== $status && 'branch' === $status->source() ) {
			foreach ( array( 'stable', 'prerelease' ) as $channel ) {
				$nonce = $this->package_nonce_action( 'preflight', $package, $channel );
				if ( null !== $nonce ) {
					$actions[ 'preflight_' . $channel ] = wp_create_nonce( $nonce );
				}
			}
		}

		return $actions;
	}

	/** @return array<string,mixed> */
	private function prospective_projection( string $type ): array {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return array();
		}

		return ReleaseSwitchWorkflowController::request_boundary(
			fn (): array => array(
				'providers'       => $this->prospective->supported_provider_codes( $type ),
				'list_candidates' => wp_create_nonce( $this->prospective->nonce_action( 'list_candidates', $type ) ),
				'inspect'         => wp_create_nonce( $this->prospective->nonce_action( 'inspect', $type ) ),
				'install'         => '',
			),
			array()
		);
	}

	/**
	 * Normalize untrusted prospective repository inputs and attach stateless per-user listing proofs (#1434).
	 *
	 * @param array<string, mixed> $repository
	 * @return array{type:string,identifier:string,code:string,successful:bool,data:array<mixed>}
	 */
	private function list_prospective_candidates( string $type, array $repository, string $channel ): array {
		$repository = $this->normalize_prospective_repository( $repository );
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || null === $repository || ! in_array( $channel, array( 'stable', 'prerelease' ), true ) ) {
			return $this->prospective_outcome( $type, 'invalid_request' );
		}
		try {
			$result = ( $this->read_candidates )( $type, $repository, $channel );
		} catch ( Throwable ) {
			return $this->prospective_outcome( $type, 'unable_to_check' );
		}
		$raw = $result->data();
		if ( ! $result->successful() ) {
			$code = $result->code();
			if ( ! in_array( $code, array( 'runtime_unsupported', 'unsupported_provider', 'no_releases', 'unable_to_check' ), true ) ) {
				return $this->prospective_outcome( $type, 'operation_failed' );
			}
			if ( 'no_releases' === $code && array() === ( $raw['candidates'] ?? null ) && ( $raw['channel'] ?? $channel ) === $channel ) {
				return array(
					'type'       => $type,
					'identifier' => '',
					'code'       => 'no_releases',
					'successful' => false,
					'data'       => array(
						'candidates'       => array(),
						'search_exhausted' => is_bool( $raw['search_exhausted'] ?? null ) ? $raw['search_exhausted'] : null,
						'diagnostics'      => RepositoryReleaseCandidateList::normalize_diagnostics( $raw['diagnostics'] ?? null, projected: true ),
						'channel'          => $channel,
					),
				);
			}
			$facts = 'unable_to_check' === $code ? $this->normalize_unable_to_check_data( $raw ) : array();

			return array(
				'type'       => $type,
				'identifier' => '',
				'code'       => $code,
				'successful' => false,
				'data'       => $facts,
			);
		}
		$raw_candidates = is_array( $raw['candidates'] ?? null ) ? $raw['candidates'] : null;
		if ( 'release_candidates_available' !== $result->code()
			|| null === $raw_candidates
			|| array() === $raw_candidates
			|| count( $raw_candidates ) > 8
			|| ( isset( $raw['channel'] ) && ( ! is_string( $raw['channel'] ) || ! hash_equals( $channel, $raw['channel'] ) ) ) ) {
			return $this->prospective_outcome( $type, 'operation_failed' );
		}
		$candidates = array();
		foreach ( $raw_candidates as $raw_candidate ) {
			if ( ! is_array( $raw_candidate ) || ! is_string( $raw_candidate['release_id'] ?? null ) || '' === $raw_candidate['release_id'] || ! is_string( $raw_candidate['tag'] ?? null ) || '' === $raw_candidate['tag'] ) {
				return $this->prospective_outcome( $type, 'operation_failed' );
			}
			$artifact_identity = is_string( $raw_candidate['artifact_identity'] ?? null ) ? $raw_candidate['artifact_identity'] : '';
			$artifact_sha256   = is_string( $raw_candidate['artifact_sha256'] ?? null ) ? $raw_candidate['artifact_sha256'] : '';
			$proof             = $this->prospective_listing_proof( $type, $repository, $channel, $raw_candidate['release_id'], $raw_candidate['tag'], $artifact_identity, $artifact_sha256 );
			if ( '' === $proof ) {
				return $this->prospective_outcome( $type, 'operation_failed' );
			}
			$projected                  = array_intersect_key(
				$raw_candidate,
				array_flip( array( 'release_id', 'tag', 'version', 'prerelease', 'published_at', 'expected_asset_names', 'artifact_identity', 'artifact_sha256', 'publication_immutable', 'provenance_verified' ) )
			);
			$projected['listing_proof'] = $proof;
			$candidates[]               = $projected;
		}
		$data = array(
			'candidates'       => $candidates,
			'search_exhausted' => is_bool( $raw['search_exhausted'] ?? null ) ? $raw['search_exhausted'] : null,
			'diagnostics'      => RepositoryReleaseCandidateList::normalize_diagnostics( $raw['diagnostics'] ?? null, projected: true ),
		);
		if ( isset( $raw['channel'] ) && is_string( $raw['channel'] ) ) {
			$data['channel'] = $raw['channel'];
		}

		return array(
			'type'       => $type,
			'identifier' => '',
			'code'       => 'release_candidates_available',
			'successful' => true,
			'data'       => $data,
		);
	}

	/**
	 * Validate untrusted prospective inspect/install inputs and invoke the Core prospective service directly.
	 *
	 * @param array<string, mixed> $untrusted_repository
	 * @return array{type:string,identifier:string,code:string,successful:bool,data:array<string,mixed>}
	 */
	private function execute_prospective_operation(
		string $operation,
		string $type,
		array $untrusted_repository,
		string $release_id,
		string $tag,
		string $fingerprint,
		string $channel,
		DeploymentPolicy $initial_policy = DeploymentPolicy::MANUAL,
		?string $connect_identifier = null,
		bool $confirm_older = false,
		bool $confirm_replace = false,
		string $expected_artifact_identity = '',
		string $expected_artifact_sha256 = '',
		string $listing_proof = ''
	): array {
		$repository = $this->normalize_prospective_repository( $untrusted_repository );
		if ( ! in_array( $operation, array( 'inspect', 'install', 'install_one_shot' ), true )
			|| ! in_array( $type, array( 'plugin', 'theme' ), true )
			|| null === $repository
			|| ! in_array( $channel, array( 'stable', 'prerelease' ), true )
			|| 1 !== preg_match( '/\A[^\x00-\x1F\x7F]{1,191}\z/D', $release_id )
			|| 1 !== preg_match( '/\A[^\x00-\x1F\x7F]{1,100}\z/D', $tag )
			|| ( 'install' === $operation && ! NativeProspectiveReleaseFacade::is_valid_fingerprint( $fingerprint ) )
			|| ( 'install_one_shot' === $operation && null !== $connect_identifier )
			|| ( 'install_one_shot' !== $operation && ( '' !== $expected_artifact_identity || '' !== $expected_artifact_sha256 || '' !== $listing_proof ) )
			|| ( '' !== $expected_artifact_identity && 1 !== preg_match( '/\A[^\x00-\x1F\x7F]{1,191}\z/D', $expected_artifact_identity ) )
			|| ( '' !== $expected_artifact_sha256 && 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $expected_artifact_sha256 ) )
			|| ( null !== $connect_identifier && ! PackageConnectionEligibility::is_supported_identifier( $type, $connect_identifier ) ) ) {
			return $this->prospective_outcome( $type, 'invalid_request' );
		}

		if ( 'install_one_shot' === $operation ) {
			if ( ! in_array( $repository['provider'], $this->prospective->one_shot_provider_codes( $type ), true ) ) {
				return $this->prospective_outcome( $type, 'unsupported_provider' );
			}
			$expected_proof = $this->prospective_listing_proof( $type, $repository, $channel, $release_id, $tag, $expected_artifact_identity, $expected_artifact_sha256 );
			if ( '' === $listing_proof || strlen( $listing_proof ) > 128 || '' === $expected_proof || ! hash_equals( $expected_proof, $listing_proof ) ) {
				return $this->prospective_outcome( $type, 'invalid_request' );
			}
			$result = $this->prospective->install_one_shot(
				$type,
				$repository,
				$release_id,
				$tag,
				$channel,
				null,
				$initial_policy,
				'' === $expected_artifact_identity ? null : $expected_artifact_identity,
				'' === $expected_artifact_sha256 ? null : $expected_artifact_sha256
			);
		} else {
			$result = match ( $operation ) {
				'inspect' => $this->prospective->inspect( $type, $repository, $release_id, $tag, $channel, $connect_identifier, $initial_policy ),
				'install' => $this->prospective->install( $type, $repository, $release_id, $tag, $fingerprint, $channel, $connect_identifier, $initial_policy, null !== $connect_identifier, $confirm_older, $confirm_replace ),
			};
		}

		$code       = $result->code();
		$successful = $result->successful();
		$raw_data   = $result->data();
		$data       = array_intersect_key(
			$raw_data,
			array_flip( array( 'release_id', 'tag', 'version', 'installed_version', 'commit', 'details_url', 'package_root', 'main_file', 'fingerprint', 'identifier', 'channel' ) )
		);
		if ( ! $successful && 'release_invalid' === $code ) {
			$rejection_reason = $raw_data['rejection_reason'] ?? null;
			if ( is_string( $rejection_reason ) && in_array( $rejection_reason, NativeProspectiveReleaseFacade::INSPECTION_REJECTION_REASONS, true ) ) {
				$data['rejection_reason'] = $rejection_reason;
			}
			$requires_php = ManagedReleaseSourceBridge::valid_compatibility_version( $raw_data['requires_php'] ?? null );
			if ( '' !== $requires_php ) {
				$data['requires_php'] = $requires_php;
			}
			$requires_wp = ManagedReleaseSourceBridge::valid_compatibility_version( $raw_data['requires_wordpress'] ?? null );
			if ( '' !== $requires_wp ) {
				$data['requires_wordpress'] = $requires_wp;
			}
		}
		if ( ! $successful && 'unable_to_check' === $code ) {
			$data += $this->normalize_unable_to_check_data( $raw_data );
		}
		if ( 'inspect' === $operation && $successful ) {
			if ( null !== $connect_identifier ) {
				$data['working_copy'] = true === ( $raw_data['working_copy'] ?? false );
				$data['is_older']     = true === ( $raw_data['is_older'] ?? false );
			}
			$data['install_nonce'] = wp_create_nonce( $this->prospective->nonce_action( 'install', $type, $connect_identifier, $initial_policy, null !== $connect_identifier ) );
		}

		return array(
			'type'       => $type,
			'identifier' => is_string( $data['identifier'] ?? null ) ? $data['identifier'] : '',
			'code'       => $code,
			'successful' => $successful,
			'data'       => $data,
		);
	}

	/**
	 * Stateless HMAC binding a listed candidate's identity and artifact evidence to the current user (#1434).
	 *
	 * @param array<string, string> $repository
	 */
	private function prospective_listing_proof(
		string $type,
		array $repository,
		string $channel,
		string $release_id,
		string $tag,
		string $artifact_identity,
		string $artifact_sha256
	): string {
		$payload = wp_json_encode(
			array(
				'v1',
				get_current_user_id(),
				$type,
				$repository['provider'] ?? '',
				strtolower( trim( wp_unslash( $repository['repository'] ?? '' ) ) ),
				trim( wp_unslash( $repository['provider_repository_id'] ?? '' ) ),
				$channel,
				$release_id,
				$tag,
				$artifact_identity,
				$artifact_sha256,
			)
		);

		return is_string( $payload ) ? wp_hash( 'ran_booster_prospective_listing_proof|' . $payload, 'nonce' ) : '';
	}

	/**
	 * @param array<string, mixed> $repository
	 * @return array<string, string>|null
	 */
	private function normalize_prospective_repository( array $repository ): ?array {
		$allowed = array(
			'provider'                            => 32,
			'repository'                          => 201,
			'credential_id'                       => 64,
			'branch'                              => 191,
			'provider_repository_id'              => 191,
			'provider_repository_identity_source' => 16,
		);
		$safe    = array();
		foreach ( $allowed as $key => $maximum_bytes ) {
			if ( ! array_key_exists( $key, $repository ) ) {
				continue;
			}
			$value = $repository[ $key ];
			if ( ! is_string( $value ) || strlen( $value ) > $maximum_bytes || 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
				return null;
			}
			$safe[ $key ] = $value;
		}
		if ( ! isset( $safe['provider'], $safe['repository'] )
			|| 1 !== preg_match( '/\A[a-z][a-z0-9_-]{0,31}\z/D', $safe['provider'] )
			|| '' === $safe['repository']
			|| ( isset( $safe['credential_id'] ) && '' !== $safe['credential_id'] && 1 !== preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/D', $safe['credential_id'] ) )
			|| ( isset( $safe['provider_repository_identity_source'] ) && ! in_array( $safe['provider_repository_identity_source'], array( 'manual', 'picker' ), true ) ) ) {
			return null;
		}

		return $safe;
	}

	/**
	 * Normalize closed provider-failure and rate-limit metadata carried on an unable_to_check result.
	 *
	 * @param array<mixed> $raw_data
	 * @return array<string, mixed>
	 */
	private function normalize_unable_to_check_data( array $raw_data ): array {
		$facts            = array();
		$provider_failure = $raw_data['provider_failure'] ?? null;
		if ( is_string( $provider_failure ) && in_array( $provider_failure, ProviderFailure::REASONS, true ) ) {
			$facts['provider_failure'] = $provider_failure;
		}
		$provider = $raw_data['rate_limited_provider'] ?? null;
		if ( is_string( $provider ) && 1 === preg_match( '/\A[a-z0-9][a-z0-9_-]{0,31}\z/D', $provider ) ) {
			$facts['rate_limited_provider'] = $provider;
		}
		$rate_limit = $raw_data['rate_limit'] ?? null;
		if ( is_array( $rate_limit ) && ( null === ( $rate_limit['retry_at'] ?? null ) || is_int( $rate_limit['retry_at'] ) ) ) {
			$label               = $rate_limit['provider'] ?? null;
			$facts['rate_limit'] = array(
				'provider' => is_string( $label ) && strlen( $label ) <= MetadataRules::LABEL_LENGTH && 1 !== preg_match( '/[\x00-\x1F\x7F]/', $label ) ? $label : '',
				'retry_at' => $rate_limit['retry_at'] ?? null,
			);
		}

		return $facts;
	}

	/**
	 * Validate one allowlisted non-secret Create form return field value.
	 */
	private static function normalize_return_form_field( string $field, string $value ): string {
		return match ( $field ) {
			'provider'          => ( 1 === preg_match( '/\A[a-z][a-z0-9_-]{0,31}\z/D', $value ) ? $value : '' ),
			'repository'        => ( '' !== $value && PackageConnectionEligibility::is_supported_repository( $value ) ? $value : '' ),
			'credential_id'     => ( 1 === preg_match( '/\A[A-Za-z0-9_-]{3,64}\z/D', $value ) ? $value : '' ),
			'deployment_policy' => ( null !== DeploymentPolicy::tryFrom( $value ) ? $value : '' ),
			default             => '',
		};
	}

	/**
	 * @param array{type:string,identifier:string,code:string,successful:bool,reason?:string,check_reason?:string,detail?:string,return_branch?:string,other_provider?:string,other_repository?:string,return_form?:array<string,string>} $outcome
	 * @return array<string, string>
	 */
	private function result_query_arguments( array $outcome, string $channel = '' ): array {
		$type                            = in_array( $outcome['type'], array( 'plugin', 'theme' ), true ) ? $outcome['type'] : 'plugin';
		$identifier                      = strlen( $outcome['identifier'] ) <= 255 ? $outcome['identifier'] : '';
		$code                            = sanitize_key( $outcome['code'] );
		$code                            = strlen( $code ) <= 64 ? $code : 'invalid_request';
		$successful                      = $outcome['successful'];
		$channel                         = in_array( $channel, array( 'stable', 'prerelease' ), true ) ? $channel : '';
		$reason                          = $outcome['reason'] ?? '';
		$reason                          = in_array( $reason, ReleaseTrackingPreflight::reason_codes(), true ) ? $reason : '';
		$detail                          = ReleaseTrackingPreflight::detail( $outcome['detail'] ?? '' );
		$return_branch                   = is_string( $outcome['return_branch'] ?? null ) && '' !== $outcome['return_branch'] && ReleaseTrackingReadService::is_valid_branch_ref( $outcome['return_branch'] ) ? $outcome['return_branch'] : '';
		$other_provider                  = is_string( $outcome['other_provider'] ?? null ) && 1 === preg_match( '/\A[a-z][a-z0-9_-]{0,31}\z/D', $outcome['other_provider'] ) ? $outcome['other_provider'] : '';
		$other_repository                = is_string( $outcome['other_repository'] ?? null ) && '' !== $outcome['other_repository'] && PackageConnectionEligibility::is_supported_repository( $outcome['other_repository'] ) ? $outcome['other_repository'] : '';
		$args                            = array(
			self::RESULT_QUERY_KEY         => $code,
			self::RESULT_SUCCESS_QUERY_KEY => $successful ? '1' : '0',
			self::RESULT_TYPE_QUERY_KEY    => $type,
			self::RESULT_PACKAGE_QUERY_KEY => $identifier,
		);
		$args[ self::CHANNEL_QUERY_KEY ] = $channel;
		if ( '' !== $reason ) {
			$args[ self::REASON_QUERY_KEY ] = $reason;
		}
		if ( '' !== $detail ) {
			$args[ self::DETAIL_QUERY_KEY ] = $detail;
		}
		if ( '' !== $return_branch ) {
			$args[ ReleaseSwitchWorkflowController::RETURN_BRANCH_QUERY_KEY ] = rawurlencode( $return_branch );
		}
		if ( '' !== $other_provider ) {
			$args[ self::OTHER_PROVIDER_QUERY_KEY ] = $other_provider;
		}
		if ( '' !== $other_repository ) {
			$args[ self::OTHER_REPO_QUERY_KEY ] = rawurlencode( $other_repository );
		}
		$signed_return = array();
		if ( ! $successful && '' === $identifier && ! in_array( $code, array( 'forbidden', 'invalid_request' ), true ) && is_array( $outcome['return_form'] ?? null ) ) {
			foreach ( self::RETURN_FORM_QUERY_KEYS as $field_key => $query_key ) {
				$value = self::normalize_return_form_field( $field_key, is_string( $outcome['return_form'][ $field_key ] ?? null ) ? $outcome['return_form'][ $field_key ] : '' );
				if ( '' !== $value ) {
					$args[ $query_key ]          = 'repository' === $field_key ? rawurlencode( $value ) : $value;
					$signed_return[ $field_key ] = $value;
				}
			}
		}
		$args[ self::RESULT_NONCE_QUERY_KEY ] = wp_create_nonce(
			self::result_nonce_action( $code, $successful, $type, $identifier, $channel, $reason, $detail, $return_branch, $other_provider, $other_repository, $signed_return )
		);

		return $args;
	}

	/** @return array{code:string,successful:bool,type:string,identifier:string,channel:string,reason:string,detail:string,return_branch:string,other_provider:string,other_repository:string,return_form:array<string,string>}|null */
	private static function requested_result(): ?array {
		// Ignore stale GET PRG release results during a POST response while preserving GET reload semantics.
		if ( AdminHttpTransport::is_post_request() ) {
			return null;
		}
		$raw_code             = $_GET[ self::RESULT_QUERY_KEY ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
		$raw_success          = $_GET[ self::RESULT_SUCCESS_QUERY_KEY ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
		$raw_type             = $_GET[ self::RESULT_TYPE_QUERY_KEY ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
		$raw_identifier       = $_GET[ self::RESULT_PACKAGE_QUERY_KEY ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
		$raw_channel          = $_GET[ self::CHANNEL_QUERY_KEY ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
		$raw_reason           = $_GET[ self::REASON_QUERY_KEY ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
		$raw_detail           = $_GET[ self::DETAIL_QUERY_KEY ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
		$raw_return_branch    = $_GET[ ReleaseSwitchWorkflowController::RETURN_BRANCH_QUERY_KEY ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
		$raw_other_provider   = $_GET[ self::OTHER_PROVIDER_QUERY_KEY ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
		$raw_other_repository = $_GET[ self::OTHER_REPO_QUERY_KEY ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
		$raw_nonce            = $_GET[ self::RESULT_NONCE_QUERY_KEY ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verification value for this PRG result.
		if ( ! is_string( $raw_code ) || ! is_string( $raw_success ) || ! is_string( $raw_type )
			|| ! is_string( $raw_identifier ) || ! is_string( $raw_channel ) || ! is_string( $raw_reason ) || ! is_string( $raw_detail )
			|| ! is_string( $raw_return_branch ) || ! is_string( $raw_other_provider ) || ! is_string( $raw_other_repository ) || ! is_string( $raw_nonce ) ) {
			return null;
		}

		$code             = wp_unslash( $raw_code );
		$success          = wp_unslash( $raw_success );
		$type             = wp_unslash( $raw_type );
		$identifier       = wp_unslash( $raw_identifier );
		$channel          = wp_unslash( $raw_channel );
		$reason           = wp_unslash( $raw_reason );
		$detail           = wp_unslash( $raw_detail );
		$return_branch    = wp_unslash( $raw_return_branch );
		$other_provider   = wp_unslash( $raw_other_provider );
		$other_repository = wp_unslash( $raw_other_repository );
		$nonce            = wp_unslash( $raw_nonce );
		if ( sanitize_key( $code ) !== $code || '' === $code || strlen( $code ) > 64
			|| ! in_array( $success, array( '0', '1' ), true )
			|| ! in_array( $type, array( 'plugin', 'theme' ), true )
			|| sanitize_text_field( $identifier ) !== $identifier || strlen( $identifier ) > 255
			|| ! in_array( $channel, array( '', 'stable', 'prerelease' ), true )
			|| ( '' !== $reason && ! in_array( $reason, ReleaseTrackingPreflight::reason_codes(), true ) )
			|| ReleaseTrackingPreflight::detail( $detail ) !== $detail
			|| ( '' !== $return_branch && ! ReleaseTrackingReadService::is_valid_branch_ref( $return_branch ) )
			|| ( '' !== $other_provider && 1 !== preg_match( '/\A[a-z][a-z0-9_-]{0,31}\z/D', $other_provider ) )
			|| ( '' !== $other_repository && ! PackageConnectionEligibility::is_supported_repository( $other_repository ) ) ) {
			return null;
		}

		$successful    = '1' === $success;
		$signed_return = array();
		if ( ! $successful && '' === $identifier && ! in_array( $code, array( 'forbidden', 'invalid_request' ), true ) ) {
			foreach ( self::RETURN_FORM_QUERY_KEYS as $field_key => $query_key ) {
				$raw = $_GET[ $query_key ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
				if ( ! is_string( $raw ) ) {
					return null;
				}
				$value = wp_unslash( $raw );
				if ( '' !== $value ) {
					if ( self::normalize_return_form_field( $field_key, $value ) !== $value ) {
						return null;
					}
					$signed_return[ $field_key ] = $value;
				}
			}
		}

		if ( false === wp_verify_nonce( $nonce, self::result_nonce_action( $code, $successful, $type, $identifier, $channel, $reason, $detail, $return_branch, $other_provider, $other_repository, $signed_return ) ) ) {
			return null;
		}

		return array(
			'code'             => $code,
			'successful'       => $successful,
			'type'             => $type,
			'identifier'       => $identifier,
			'channel'          => $channel,
			'reason'           => $reason,
			'detail'           => $detail,
			'return_branch'    => $return_branch,
			'other_provider'   => $other_provider,
			'other_repository' => $other_repository,
			'return_form'      => $signed_return,
		);
	}

	private function channel_change_requires_confirmation( ReleaseTrackingStatus $status, string $channel ): bool {
		if ( 'release_asset' !== $status->source()
			|| ! in_array( $channel, array( 'stable', 'prerelease' ), true )
			|| $status->channel() === $channel ) {
			return false;
		}

		return null !== ReleaseManagementDisplay::channel_change_confirmation( $status, $channel );
	}

	private static function confirm_channel_nonce_action( string $type, string $identifier, int $revision, string $channel ): string {
		$payload = wp_json_encode( array( $type, $identifier, $revision, $channel ) );

		return 'ran-booster-confirm-channel-' . hash( 'sha256', is_string( $payload ) ? $payload : '' );
	}

	/** @param array<string, string> $return_form */
	private static function result_nonce_action(
		string $code,
		bool $successful,
		string $type,
		string $identifier,
		string $channel,
		string $reason = '',
		string $detail = '',
		string $return_branch = '',
		string $other_provider = '',
		string $other_repository = '',
		array $return_form = array()
	): string {
		// Absent optional values keep the original signed payload, so adding, removing or swapping one invalidates the nonce.
		// A detail without a reason is signed with an empty reason slot, so it cannot match a reason-only payload.
		$payload = wp_json_encode(
			match ( true ) {
				array() !== $return_form => array( $code, $successful, $type, $identifier, $channel, $reason, $detail, $return_branch, $other_provider, $other_repository, $return_form['provider'] ?? '', $return_form['repository'] ?? '', $return_form['credential_id'] ?? '', $return_form['deployment_policy'] ?? '' ),
				'' !== $other_provider || '' !== $other_repository => array( $code, $successful, $type, $identifier, $channel, $reason, $detail, $return_branch, $other_provider, $other_repository ),
				'' !== $return_branch => array( $code, $successful, $type, $identifier, $channel, $reason, $detail, $return_branch ),
				'' !== $detail => array( $code, $successful, $type, $identifier, $channel, $reason, $detail ),
				'' !== $reason => array( $code, $successful, $type, $identifier, $channel, $reason ),
				default => array( $code, $successful, $type, $identifier, $channel ),
			}
		);

		return self::RESULT_NONCE_ACTION . hash( 'sha256', is_string( $payload ) ? $payload : '' );
	}

	/** @param array{code:string,successful:bool,type:string,identifier:string,channel:string,reason:string,detail:string,return_branch?:string} $result */
	private function result_matches_current_screen( array $result ): bool {
		$page_value = $_GET['page'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen binding for a verified result.
		$package    = $_GET['package'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen binding for a verified result.
		if ( ! is_string( $page_value ) ) {
			return false;
		}

		$page          = sanitize_key( wp_unslash( $page_value ) );
		$package_page  = 'plugin' === $result['type'] ? 'ran-booster-plugins' : 'ran-booster-themes';
		$creation_page = $package_page . '-create';
		if ( $creation_page === $page ) {
			return ! $result['successful'];
		}
		if ( $package_page !== $page ) {
			return false;
		}

		return ! is_string( $package ) || '' === $package
			|| sanitize_text_field( wp_unslash( $package ) ) === $result['identifier'];
	}

	private function is_package_create_request(): bool {
		$page = $_GET['page'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen routing.

		return is_string( $page )
			&& in_array( sanitize_key( wp_unslash( $page ) ), array( 'ran-booster-plugins-create', 'ran-booster-themes-create' ), true );
	}

	private function render_create_package_type_mismatch_notice( string $type, string $provider, string $repository ): void {
		$admin_url = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		$other_url = $admin_url . '?page=ran-booster-' . ( 'theme' === $type ? 'plugins' : 'themes' ) . '-create';
		if ( '' !== $provider ) {
			$other_url .= '&provider=' . rawurlencode( $provider );
		}
		if ( '' !== $repository ) {
			$other_url .= '&return_repository=' . rawurlencode( $repository );
		}
		$message_html = \RAN\Admin\DeploymentOutcomeMessage::for_package_type_mismatch( $type, $other_url );
		?>
		<div class="notice notice-error<?php echo \RAN\Admin\BoosterNoticeScope::is_booster_screen() ? ' inline' : ''; ?> ran-wp-ui-notice ran-wp-ui-box-sizing is-error" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="error" data-ran-booster-ui-notice-scope="global">
			<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>
				<p><?php echo wp_kses( $message_html, array( 'a' => array( 'href' => true ) ) ); ?></p>
			</div><?php \RAN\Admin\Component\NoticeIcon::print_intent( 'error' ); ?>
		</div>
		<?php
	}

	private function is_package_settings_request(): bool {
		$page    = $_GET['page'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen routing.
		$package = $_GET['package'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen routing.

		return is_string( $page )
			&& in_array( sanitize_key( wp_unslash( $page ) ), array( 'ran-booster-plugins', 'ran-booster-themes' ), true )
			&& is_string( $package )
			&& '' !== sanitize_text_field( wp_unslash( $package ) );
	}
}
