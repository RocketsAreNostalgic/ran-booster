<?php
/**
 * Admin request controllers and nonce boundaries for published release management.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\ReleaseManagement;

use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\CredentialAuthority;
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Admin\PackageConnectionEligibility;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\Admin\ProviderTabLinks;
use RAN\Deployment\CredentialShapedRef;
use RAN\Deployment\PackageMutationGuard;
use RAN\Deployment\PackageSourceGate;
use RAN\Logging\BoosterLogger;
use RAN\PackageSource;
use RAN\RepositoryProvider\GitReferenceSyntax;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\Storage\RepositorySourceGuard;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use Throwable;

/**
 * @internal Fixed Core placement for repository release capabilities.
 * @phpstan-import-type StoredSwitchCheckRecord from SwitchToReleasesCheckStore
 * @phpstan-type SwitchOption array{relationship:'newer'|'same'|'older',version_relationship:'newer'|'same'|'older',channel:'stable'|'prerelease',installed_version:string,release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,fallback_message:string,confirmed_installed_version:string}
 * @phpstan-type ReturnOption array{branch:string,commit:string,short_commit:string,branch_version:string,installed_version:string,relationship:'newer'|'same'|'older',version_relationship:'newer'|'same'|'older',is_older:bool,return_nonce:string,confirmed_return_nonce:string}
 * @phpstan-type ReturnLookupResult array{branch:string,commit:string,short_commit:string,is_default:bool,message:string}
 * @phpstan-type SwitchError array{successful:false,code:string,data:array{message:string,reason?:string,detail?:string,rate_limit?:array{provider?:mixed,retry_at?:mixed},message_suffix?:string,credential_link?:array{url:string,label:string}}}
 */
final class ReleaseManagementControls {
	private const RESULT_QUERY_KEY = 'ran_booster_release_result';


	private const RESULT_SUCCESS_QUERY_KEY = 'ran_booster_release_success';
	private const RESULT_TYPE_QUERY_KEY    = 'ran_booster_release_type';
	private const RESULT_PACKAGE_QUERY_KEY = 'ran_booster_release_package';
	private const RESULT_NONCE_QUERY_KEY   = 'ran_booster_release_result_nonce';
	private const RESULT_NONCE_ACTION      = 'ran-booster-result-';
	private const CHANNEL_QUERY_KEY        = 'ran_booster_release_channel';
	private const REASON_QUERY_KEY         = 'ran_booster_release_reason';
	private const DETAIL_QUERY_KEY         = 'ran_booster_release_detail';
	private const RETURN_BRANCH_QUERY_KEY  = 'ran_booster_return_branch';
	private const OTHER_PROVIDER_QUERY_KEY = 'ran_booster_release_other_provider';
	private const OTHER_REPO_QUERY_KEY     = 'ran_booster_release_other_repository';
	private const SWITCH_OPEN_QUERY_KEY    = 'ran_booster_switch_releases_open';
	private const RETURN_BRANCH_LIST_KEY   = 'ran_booster_return_branches';
	private const RETURN_BRANCH_FILTER_KEY = 'ran_booster_return_branch_filter';
	private const RETURN_BRANCH_LIST_NONCE = '_ran_booster_return_branches_nonce';

	/** @var (\Closure(string): bool)|null */
	private static ?\Closure $default_branch_lister_available = null;

	/** @var (\Closure(string, string, int): array{success: bool, status: int, data: array<string, mixed>})|null */
	private static ?\Closure $default_branch_lister = null;

	private readonly ProspectiveReleaseOperations $prospective_operations;
	private readonly ReleaseTrackingOperations $tracking;
	private readonly ManagedReleaseBrowserOperations $managed_browser;
	private readonly ReleaseManagementDisplay $display;
	private readonly RepositorySourceGuard $source_guard;

	/** @var \Closure(): bool */
	private \Closure $updates_forced_off;

	/** @var (\Closure(string): bool)|null */
	private ?\Closure $return_branch_lister_available = null;

	/** @var (\Closure(string, string, int): array{success: bool, status: int, data: array<string, mixed>})|null */
	private ?\Closure $return_branch_list = null;

	/** @var (\Closure(string, string): ?array{provider: string, credential_id: ?string})|null */
	private ?\Closure $package_credential_context = null;

	/** @var list<string> Refresh outcomes where the provider responded without auth, rate-limit, unreachable, or 404 errors. */
	private const IDENTITY_CHECKABLE_REFRESH_CODES = array(
		'release_current',
		'release_update_available',
		'refresh_current_while_off',
		'refresh_newer_while_off',
	);

	/** @var array{type: string, identifier: string, revision: int, state: array{confirm_result: array{outcome: 'current'|'renamed'|'different'|'unavailable', repository?: string, repository_id?: string}|null, persisted_repository_id: string, stored_deployment_policy: ?string, blocked: bool, notice_id: string}}|null */
	private ?array $request_repository_state = null;

	/**
	 * @param (callable(): bool)|null $updates_forced_off
	 * @param (callable(string,string,int,string,string,string,string,?array{identity:string,tag:string,version:string,installed_version?:string,confirmation?:array{artifact_identity:string,artifact_sha256:string,installed_version:string}}):\RAN\AddOn\ReleaseTracking\ReleaseTrackingResult)|null $confirmed_enable
	 * @param (callable(string,string):(array{id:int,status:string,reason:string,checked_at:int,rejections?:list<string>}|false|null))|null $last_check The stored release check reader.
	 * @param (callable(string,string,int,string,?array{branch:string,commit:string,branch_version:string,installed_version:string,allow_older:bool}):\RAN\AddOn\ReleaseTracking\ReleaseTrackingResult)|null $confirmed_return
	 * @param (callable(string,string,int,string,string):array{successful:bool,code:string,branch?:string,commit?:string,branch_version?:string,installed_version?:string,relationship?:'newer'|'same'|'older',rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string})|null $return_preview
	 * @param (callable(string,string):bool)|null $return_provider_available
	 * @param (callable(string,string):bool)|null $has_unresolved_attempt
	 * @param (callable(string,string,int,string,string):array{successful:bool,code:string,branch?:string,commit?:string,short_commit?:string,is_default?:bool,rate_limit?:array{provider:string,retry_at:int|null},rate_limited_provider?:string})|null $return_branch_lookup
	 * @param (callable(string,string):?StoredSwitchCheckRecord)|null $switch_check_reader
	 * @param (callable(string,string,array<string,mixed>,?int,?array{target:string,profile:string}):void)|null $switch_check_writer
	 * @param (callable(string,string,int,string,string):array<string,mixed>)|null $switch_readiness_checker
	 * @param (callable(string,string,int,string):string)|null $set_manual_policy
	 * @param (callable(string):bool)|null $return_branch_lister_available
	 * @param (callable(string,string,int):array{success:bool,status:int,data:array<string,mixed>})|null $return_branch_list
	 * @param (callable(string,string):?array{provider:string,credential_id:?string})|null $package_credential_context
	 */
	public function __construct(
		ReleaseTrackingFacade $releases,
		ProspectiveReleaseFacade $prospective,
		callable $read_candidates,
		ManagedReleaseBrowser $managed_browser,
		?RepositorySourceGuard $source_guard = null,
		private readonly ?ProviderTabLinks $links = null,
		?callable $updates_forced_off = null,
		?callable $confirmed_enable = null,
		?callable $last_check = null,
		?callable $confirmed_return = null,
		?callable $return_preview = null,
		?callable $return_provider_available = null,
		?callable $has_unresolved_attempt = null,
		?callable $return_branch_lookup = null,
		?callable $switch_check_reader = null,
		?callable $switch_check_writer = null,
		?callable $switch_readiness_checker = null,
		?callable $set_manual_policy = null,
		?callable $return_branch_lister_available = null,
		?callable $return_branch_list = null,
		?callable $package_credential_context = null
	) {
		$this->display  = new ReleaseManagementDisplay();
		$this->tracking = new ReleaseTrackingOperations(
			$releases,
			$confirmed_enable,
			$last_check,
			$confirmed_return,
			$return_preview ?? ( $managed_browser instanceof NativeManagedReleaseBrowser ? $managed_browser->preview_return_to_branch( ... ) : null ),
			$return_provider_available,
			$has_unresolved_attempt,
			$return_branch_lookup ?? ( $managed_browser instanceof NativeManagedReleaseBrowser ? $managed_browser->lookup_return_branch( ... ) : null ),
			$switch_check_reader,
			$switch_check_writer,
			$switch_readiness_checker
		);

		$this->managed_browser = new ManagedReleaseBrowserOperations(
			$managed_browser,
			$releases,
			$set_manual_policy ?? ( $releases instanceof NativeReleaseTrackingFacade ? $releases->set_deployment_policy_manual( ... ) : null )
		);

		$this->prospective_operations = new ProspectiveReleaseOperations( $prospective, $read_candidates );

		$this->source_guard                   = $source_guard ?? new RepositorySourceGuard();
		$this->updates_forced_off             = null === $updates_forced_off ? static fn (): bool => PackageMutationGuard::file_mods_disabled() : \Closure::fromCallable( $updates_forced_off );
		$this->return_branch_lister_available = null === $return_branch_lister_available ? null : \Closure::fromCallable( $return_branch_lister_available );
		$this->return_branch_list             = null === $return_branch_list ? null : \Closure::fromCallable( $return_branch_list );
		$this->package_credential_context     = null === $package_credential_context ? null : \Closure::fromCallable( $package_credential_context );
	}

	/**
	 * Wire Core's optional RepositoryBranchLister capability check and branch lister (#1505).
	 *
	 * @internal
	 * @param (\Closure(string): bool)|null $available
	 * @param (\Closure(string, string, int): array{success: bool, status: int, data: array<string, mixed>})|null $lister
	 */
	public static function configure_branch_lister( ?\Closure $available, ?\Closure $lister ): void {
		self::$default_branch_lister_available = $available;
		self::$default_branch_lister           = $lister;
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
		add_filter( 'ran_booster_admin_package_save_release_check', array( $this, 'filter_post_save_release_check' ), 10, 4 );
		add_filter( 'ran_booster_documentation_sections_before_about', array( $this, 'filter_documentation_sections' ), 10, 3 );
		add_action( 'ran_booster_admin_package_advanced_source_sections', array( $this, 'render_advanced_source_section' ), 10, 5 );
		add_action( 'ran_booster_admin_update_source_actions', array( $this, 'render_update_source_actions' ), 10, 5 );
		add_action( 'admin_notices', array( $this, 'render_operation_notice' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_prospective_assets' ) );

		add_action( 'admin_post_ran_booster_release_enable', array( $this, 'handle_enable' ) );
		add_action( 'admin_post_ran_booster_release_refresh', array( $this, 'handle_refresh' ) );
		add_action( 'admin_post_ran_booster_release_return_to_branch', array( $this, 'handle_return_to_branch' ) );
		add_action( 'admin_post_ran_booster_release_change_channel', array( $this, 'handle_change_channel' ) );
		add_action( 'admin_post_ran_booster_release_switch_check', array( $this, 'handle_switch_check_post' ) );
		add_action( 'admin_post_ran_booster_release_install', array( $this, 'handle_prospective_install' ) );
		add_action( 'admin_post_ran_booster_release_install_chosen', fn () => $this->handle_admin_post( 'install_chosen' ) );
		add_action( 'wp_ajax_ran_booster_release_list_candidates', array( $this, 'handle_prospective_list_candidates' ) );
		add_action( 'wp_ajax_ran_booster_release_inspect', array( $this, 'handle_prospective_inspect' ) );
		add_action( 'wp_ajax_ran_booster_release_switch_check', array( $this, 'handle_switch_check' ) );
		add_action( 'wp_ajax_ran_booster_release_switch_preflight', array( $this, 'handle_switch_preflight' ) );
		add_action( 'wp_ajax_ran_booster_branch_return_preflight', array( $this, 'handle_return_preflight' ) );
		add_action( 'wp_ajax_ran_booster_branch_return_lookup', array( $this, 'handle_return_branch_lookup' ) );
		add_action( 'wp_ajax_ran_booster_branch_return_list', array( $this, 'handle_return_branch_list' ) );
		add_action( 'wp_ajax_ran_booster_managed_release_list_candidates', array( $this, 'handle_managed_list_candidates' ) );
		add_action( 'wp_ajax_ran_booster_managed_release_inspect', array( $this, 'handle_managed_inspect' ) );
	}

	/**
	 * @param array<string, array<string, mixed>> $rows
	 * @param list<object>                        $packages
	 * @return array<string, array<string, mixed>>
	 */

	public function filter_management_rows( array $rows, string $surface, array $packages ): array {
		$coordinates = $this->request_boundary( fn (): array => $this->management_coordinates( $surface, $rows, $packages ), array() );
		if ( array() === $coordinates ) {
			return $rows;
		}
		$statuses = $this->request_boundary(
			fn (): array => $this->tracking->statuses(
				$surface,
				$coordinates['identifiers'],
				$coordinates['revisions'],
				PackageSource::RELEASE_ASSET->value
			),
			array()
		);

		return $this->request_boundary( fn (): array => $this->display->present_management( $rows, $surface, $packages, $statuses ), $rows );
	}

	/**
	 * @param array<string, array<string, mixed>> $actions
	 * @return array<string, array<string, mixed>>
	 */

	public function filter_management_actions( array $actions, string $surface, object $package ): array {
		$status = $this->package_status( $package );
		$action = null !== $status ? $this->package_nonce_action( 'refresh', $package ) : null;
		$nonce  = null === $action ? null : wp_create_nonce( $action );

		return $this->request_boundary( fn (): array => $this->display->present_management_actions( $actions, $surface, $package, $status, $nonce ), $actions );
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
		if ( 'edit' === $mode && null !== $package ) {
			$status                    = $this->package_status( $package );
			$release_source_is_current = is_callable( array( $package, 'source' ) )
				&& 'release_asset' === $package->source();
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
			$status                 = $revision > 0 ? $this->request_boundary( fn () => $this->tracking->status( $type, $identifier, $revision ), null ) : null;
			$repository_state       = $this->request_repository_state( $type, $identifier, $revision );
			$changed_blocked        = (bool) ( $repository_state['blocked'] ?? false );
			$changed_notice_id      = $changed_blocked ? ( $repository_state['notice_id'] ?? '' ) : '';
			$working_copy_blocked   = '' !== $type && '' !== $identifier && PackageMutationGuard::is_working_copy_identifier( $type, $identifier );
			$working_copy_notice_id = $working_copy_blocked ? 'ran-booster-working-copy-reason' : '';
			$updates_forced_off     = $this->updates_forced_off_for_display();
			$nonce_actions          = null === $status ? array() : array(
				'list_candidates'   => $this->request_boundary(
					fn (): string => $this->tracking->nonce_action( 'list_candidates', $status->type(), $status->identifier(), $status->source_revision(), $status->channel() ),
					''
				),
				'inspect_candidate' => $this->request_boundary(
					fn (): string => $this->tracking->nonce_action( 'inspect_candidate', $status->type(), $status->identifier(), $status->source_revision(), $status->channel() ),
					''
				),
			);
			$review_available       = ! $changed_blocked && ! $working_copy_blocked && ReleaseManagementDisplay::managed_browser_enabled( $status, $nonce_actions );
			$this->request_boundary(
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
				&& ! $this->updates_forced_off_for_display(),
		);
	}

	private function updates_forced_off_for_display(): bool {
		return $this->request_boundary( $this->updates_forced_off, true );
	}

	public function render_advanced_source_section(
		string $mode,
		string $type,
		string $selected_source,
		?object $package,
		string $page_url
	): void {

		$result = $this->requested_result();
		if ( null !== $result && ( 'edit' !== $mode || null === $package
			|| $result['type'] !== $type || ! is_callable( array( $package, 'identifier' ) )
			|| $result['identifier'] !== $package->identifier() ) ) {
			$result = null;
		}
		$code = $result['code'] ?? '';

		$status               = null === $package ? null : $this->package_status( $package );
		$authoritative_source = null !== $status
			? $status->source()
			: ( null !== $package && is_callable( array( $package, 'source' ) ) && is_string( $package->source() ) ? $package->source() : '' );
		$package_is_release   = 'edit' === $mode && 'release_asset' === $authoritative_source;
		$package_is_branch    = 'edit' === $mode && null !== $package && 'branch' === $authoritative_source;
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

		$repository_conflict       = null === $package ? array() : $this->repository_conflict_packages( $package, $status );
		$nonces                    = null === $package ? array() : $this->package_nonce_actions( $package, $status );
		$policy_read               = $this->request_boundary( $this->updates_forced_off, null );
		$updates_forced_off        = false !== $policy_read;
		$return_provider_available = null === $package || ! is_callable( array( $package, 'identifier' ) ) || ! is_string( $package->identifier() )
			? true
			: $this->request_boundary( fn (): bool => $this->tracking->return_provider_available( $type, $package->identifier() ), false );
		$switch_confirmation       = null;
		$return_confirmation       = null;
		$return_lookup             = null;
		$return_notice_html        = '';
		$operation_notice_html     = '';
		$duplicate_conflict        = in_array( $code, array( 'release_repository_conflict', 'repository_release_owner_exists' ), true )
			&& null !== $status && in_array( $status->failure_code(), array( 'release_repository_conflict', 'repository_release_owner_exists' ), true )
			&& ( $release_pane || $package_is_branch );
		$return_pane               = $release_pane && $package_is_release;
		$package_provider_code     = null !== $package && is_callable( array( $package, 'provider_code' ) ) && is_string( $package->provider_code() )
			? $package->provider_code()
			: '';
		if ( 'edit' === $mode && null !== $result && '' !== $code && ! $duplicate_conflict ) {
			if ( 'switch_choose' === $code ) {
				if ( $package_is_branch ) {
					$blocker = $this->switch_blocker( $type, $status, $policy_read );
					if ( '' === $blocker && ( null === $status || hash( 'sha256', ( $nonces['enable'] ?? '' ) . '|' . $status->installed_version() ) !== $result['detail'] ) ) {
						$blocker = 'release_selection_changed';
					}
					if ( '' === $blocker && '' === ( $nonces['enable'] ?? '' ) ) {
						$blocker = 'unable_to_check';
					}
					if ( '' !== $blocker ) {
						$operation_notice_html = $this->capture_operation_notice( $blocker, false, $type, $result['identifier'] );
					} elseif ( null !== $status ) {
						$chooser = $this->switch_choices( $type, $status->identifier(), $status->source_revision(), $result['channel'], $status, $nonces['enable'] );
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
						'message'      => $this->return_lookup_message( $result['return_branch'], $short_commit, $is_default ),
					);
				}
			} elseif ( 'return_choose' === $code ) {
				if ( $return_pane ) {
					$target_branch = $result['return_branch'];
					$blocker       = $this->return_blocker( $type, $status, $policy_read, $return_provider_available );
					if ( '' === $blocker && ( null === $status || hash( 'sha256', ( $nonces['return_to_branch'] ?? '' ) . '|' . $status->installed_version() . '|' . $target_branch ) !== $result['detail'] ) ) {
						$blocker = 'branch_selection_changed';
					}
					if ( '' === $blocker && ( '' === ( $nonces['return_to_branch'] ?? '' ) || '' === ( $nonces['return_preflight'] ?? '' ) ) ) {
						$blocker = 'unable_to_check';
					}
					if ( '' !== $blocker ) {
						$return_notice_html = $this->capture_operation_notice( $blocker, false, $type, $result['identifier'], provider_code: $package_provider_code );
					} elseif ( null !== $status ) {
						$preview = $this->return_preview_payload( $type, $status->identifier(), $status->source_revision(), $target_branch, $nonces['return_preflight'], $nonces['return_to_branch'] );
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
			} elseif ( ! $this->is_top_level_switch_outcome( $code ) ) {
				[ $code, $successful ] = ReleaseTrackingOperations::settled( $code, $result['successful'], $status, $result['detail'] );
				$reload_url            = '' !== $result['identifier'] ? $this->return_url( $result['type'], $result['identifier'], true ) : '';
				$captured              = $this->capture_operation_notice( $code, $successful, $result['type'], $result['identifier'], $result['channel'], $status, $result['reason'], $result['detail'], $reload_url, $package_provider_code );
				if ( $return_pane && $this->is_return_panel_code( $code, $result['return_branch'] ) ) {
					$return_notice_html = $captured;
				} else {
					$operation_notice_html = $captured;
				}
			}
		}
		$browse_candidates = array();
		$browse_message    = '';
		$readiness_message = '';
		$recheck_outcome   = null;
		$recheck_request   = isset( $_GET['ran_booster_release_recheck'] ) && '1' === $_GET['ran_booster_release_recheck'];
		$list_request      = $_GET['ran_booster_release_list'] ?? '';
		$list_requests     = $recheck_request ? array( 'stable', 'prerelease' ) : ( is_string( $list_request ) && '' !== $list_request ? array( $list_request ) : array() );
		foreach ( $list_requests as $requested_track ) {
			if ( ! $release_pane || null === $status ) {
				continue;
			}
			if ( $recheck_request && null === $recheck_outcome ) {
				$recheck_outcome = array(
					'has_releases'  => false,
					'rate_limited'  => false,
					'failed'        => false,
					'access_reason' => null,
					'checked_at'    => time(),
				);
			}
			$channel     = sanitize_key( wp_unslash( $requested_track ) );
			$list_nonces = $_GET['_ran_booster_release_list_nonce'] ?? array();
			$nonce       = is_array( $list_nonces ) ? ( $list_nonces[ $channel ] ?? null ) : null;
			$action      = in_array( $channel, array( 'stable', 'prerelease' ), true ) ? $this->package_nonce_action( 'list_candidates', $package, $channel ) : null;
			$label       = 'stable' === $channel ? __( 'Stable', 'ran-booster' ) : __( 'Preview', 'ran-booster' );
			/* translators: Track name and, where applicable, a version or release tags. */
			$message = sprintf( __( '%s track: release lookup unavailable. Refresh the page and try again.', 'ran-booster' ), $label );
			if ( null !== $action && is_string( $nonce ) && current_user_can( 'manage_options' ) && current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' )
				&& false !== wp_verify_nonce( sanitize_text_field( wp_unslash( $nonce ) ), $action ) && '' === ReleaseTrackingOperations::repository_blocker( $status ) ) {
				$listing = $this->request_boundary( fn () => $this->managed_browser->list_candidates( $type, $status->identifier(), $status->source_revision(), $channel, sanitize_text_field( wp_unslash( $nonce ) ), 'branch' === $status->source() ), null );
				/* translators: Track name and, where applicable, a version or release tags. */
				$message = sprintf( __( '%s track: Booster could not list releases. Try again.', 'ran-booster' ), $label );
				if ( null !== $listing && $listing['successful'] && is_array( $listing['data']['candidates'] ?? null ) ) {
					$candidates = $listing['data']['candidates'];
					if ( $recheck_request ) {
						if ( array() !== $candidates ) {
							$recheck_outcome['has_releases'] = true;
						}
						$version    = '';
						$comparable = class_exists( ReleaseVersion::class, false );
						foreach ( $candidates as $candidate ) {
							$found = $candidate['version'] ?? '';
							if ( ! is_string( $found ) || ! $comparable || null === ReleaseVersion::normalize_header( $found ) ) {
								$comparable = false;
								break;
							}
							if ( '' === $version || 1 === ReleaseVersion::compare( $found, $version ) ) {
								$version = $found;
							}
						}
						if ( ! $comparable && array() !== $candidates ) {
							$version = '';
						}

						/* translators: Track name and, where applicable, a version or release tags. */
						$message = '' !== $version ? sprintf( __( 'Latest %1$s release found: %2$s.', 'ran-booster' ), $label, $version ) : ( array() === $candidates ? sprintf( __( '%s track: no published version found in this lookup.', 'ran-booster' ), $label ) : sprintf( __( '%s track: the latest version could not be determined.', 'ran-booster' ), $label ) );
					} else {
						$browse_candidates = $candidates;
						/* translators: Track name. */
						$message = array() === $candidates ? sprintf( __( '%s track: no published releases found in this lookup.', 'ran-booster' ), $label ) : '';
					}
				} elseif ( 'rate_limited' === ( $listing['data']['rejection_reason'] ?? '' ) || isset( $listing['data']['rate_limited_provider'] ) ) {
					$rate_limit_text = ProviderFailure::rate_limit_message( is_array( $listing['data']['rate_limit'] ?? null ) ? $listing['data']['rate_limit'] : null );
					/* translators: 1: Track name. 2: Sentence naming the rate-limited Git provider and when to try again. */
					$message = sprintf( __( '%1$s track: %2$s', 'ran-booster' ), $label, $rate_limit_text );
					if ( $recheck_request ) {
						$recheck_outcome['rate_limited']  = true;
						$recheck_outcome['access_reason'] = $rate_limit_text;
					}
				} elseif ( $recheck_request ) {
					$recheck_outcome['failed'] = true;
				}
			} elseif ( $recheck_request ) {
				$recheck_outcome['failed'] = true;
			}
			if ( $recheck_request ) {
				$readiness_message .= ( '' === $readiness_message ? '' : ' ' ) . $message;
			} else {
				$browse_message = $message;
			}
		}

		$prospective            = $this->prospective_projection( $type );
		$browse_channel         = 'prerelease' === $list_request ? 'prerelease' : 'stable';
		$provider_code          = null !== $package && is_callable( array( $package, 'provider_code' ) ) && is_string( $package->provider_code() )
			? $package->provider_code()
			: '';
		$manage_credentials_url = ( $release_pane || $package_is_branch ) && '' !== $provider_code && current_user_can( 'manage_options' )
			? ProviderTabLinks::link( $this->links, $this->admin_page_url( 'admin.php' ), $provider_code, '&view=credentials' )
			: null;

		$last_check         = $release_pane && null !== $status ? $this->tracking->last_check( $type, $status->identifier() ) : null;
		$package_identifier = null !== $package && is_callable( array( $package, 'identifier' ) ) && is_string( $package->identifier() )
			? $package->identifier()
			: ( $status?->identifier() ?? '' );
		$package_revision   = null !== $status
			? $status->source_revision()
			: ( null !== $package && is_callable( array( $package, 'source_revision' ) ) && is_int( $package->source_revision() )
				? $package->source_revision()
				: 0 );
		$repository_state   = $this->request_repository_state( $type, $package_identifier, $package_revision );
		$kept_switch_check  = $package_is_branch && '' !== $package_identifier
			? $this->tracking->read_switch_check( $type, $package_identifier )
			: null;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only disclosure open hint after a no-JS switch check or validation redirect.
		$switch_releases_open         = $package_is_branch && '1' === ( is_string( $_GET[ self::SWITCH_OPEN_QUERY_KEY ] ?? null ) ? wp_unslash( $_GET[ self::SWITCH_OPEN_QUERY_KEY ] ) : '' );
		$return_branch_list_available = $return_pane && $this->can_list_return_branches( $provider_code );
		$return_branch_list           = null;
		$return_branch_input          = $result['return_branch'] ?? '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified immediately below with the per-package branch-list nonce.
		$return_branches_requested = $return_pane && $return_branch_list_available && null !== $status && '1' === ( is_string( $_GET[ self::RETURN_BRANCH_LIST_KEY ] ?? null ) ? wp_unslash( $_GET[ self::RETURN_BRANCH_LIST_KEY ] ) : '' );
		if ( $return_branches_requested ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified immediately below.
			$list_nonce = is_string( $_GET[ self::RETURN_BRANCH_LIST_NONCE ] ?? null ) ? sanitize_text_field( wp_unslash( $_GET[ self::RETURN_BRANCH_LIST_NONCE ] ) ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified alongside the branch-list nonce below.
			$list_filter = is_string( $_GET[ self::RETURN_BRANCH_FILTER_KEY ] ?? null ) ? trim( sanitize_text_field( wp_unslash( $_GET[ self::RETURN_BRANCH_FILTER_KEY ] ) ) ) : '';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified inside the branch-list nonce below.
			$list_branch = is_string( $_GET[ self::RETURN_BRANCH_QUERY_KEY ] ?? null ) ? trim( wp_unslash( $_GET[ self::RETURN_BRANCH_QUERY_KEY ] ) ) : '';
			if ( $this->can_manage_package( $type )
				&& '' !== $list_nonce
				&& false !== wp_verify_nonce( $list_nonce, $this->return_branches_nonce_action( $type, $status->identifier(), $status->source_revision(), $list_branch ) ) ) {
				if ( '' !== $list_branch && $this->valid_target_branch( $list_branch ) ) {
					$return_branch_input = $list_branch;
				}
				$listed             = $this->list_return_branches( $type, $status->identifier(), $status->source_revision() );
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
			&& null !== $package
			&& is_callable( array( $package, 'identifier' ) )
			&& is_string( $package->identifier() )
			&& PackageMutationGuard::is_working_copy_identifier( $type, $package->identifier() );
		$working_copy_notice_id = $working_copy_blocked ? 'ran-booster-working-copy-reason' : '';
		$this->request_boundary( fn () => $this->display->render_advanced_source_section( $mode, $type, $selected_source, $package, $status, $page_url, $result['channel'] ?? '', $nonces, $prospective, $recheck_request, $operation_notice_html, $repository_conflict, $updates_forced_off, $switch_confirmation, $browse_message, $readiness_message, $browse_channel, $browse_candidates, $last_check, $return_provider_available, $return_confirmation, $manage_credentials_url, $recheck_outcome, null, $return_notice_html, $return_lookup, $return_branch_input, $repository_state, $kept_switch_check, $switch_releases_open, $return_branch_list_available, $return_branch_list, $working_copy_blocked, $working_copy_notice_id ), null );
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

		return $this->request_boundary( fn (): string => $this->display->advanced_source_summary( $summary, $mode, $selected_source, $package, null === $package ? null : $this->package_status( $package ) ), $summary );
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

		return $this->request_boundary(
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
	public function filter_post_save_release_check( mixed $outcome, string $type, string $identifier, int $revision ): ?array {
		unset( $outcome );
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true )
			|| '' === $identifier
			|| $revision < 1
			|| ! current_user_can( 'manage_options' )
			|| ! current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' ) ) {
			return null;
		}

		$status = $this->request_boundary( fn (): ?ReleaseTrackingStatus => $this->tracking->fresh_status( $type, $identifier ), null );
		if ( null === $status
			|| $revision !== $status->source_revision()
			|| PackageSource::RELEASE_ASSET->value !== $status->source() ) {
			return $this->package_outcome( $type, $identifier, 'refresh_failed', false );
		}

		$blocker = ReleaseTrackingOperations::repository_blocker( $status );
		if ( '' !== $blocker ) {
			return $this->package_outcome( $type, $identifier, $blocker, false );
		}
		if ( ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED === $status->eligibility()->code() ) {
			return $this->package_outcome( $type, $identifier, ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED, false );
		}

		$nonce_action = $this->request_boundary( fn (): string => $this->tracking->nonce_action( 'refresh', $type, $identifier, $revision ), '' );
		if ( '' === $nonce_action ) {
			return $this->package_outcome( $type, $identifier, 'refresh_failed', false );
		}

		$nonce = wp_create_nonce( $nonce_action );
		// Listeners run after the boundary has returned the refresh result, outside its failure conversion.
		return \RAN\Activity\ActivityStore::announce_after(
			fn (): array => $this->request_boundary(
				fn (): array => $this->tracking->execute( 'refresh', $type, $identifier, $revision, '', $nonce, after_save: true ),
				$this->package_outcome( $type, $identifier, 'refresh_failed', false )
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
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) || ! $this->can_manage_package( $type ) ) {
			return null;
		}
		$get   = $GLOBALS['_GET'] ?? null;
		$query = is_array( $get ) ? $get : array();
		if ( 'change-release-channel' !== sanitize_key( $this->string_field( $query, 'ran_booster_confirm' ) ) ) {
			return null;
		}
		$target_channel = sanitize_key( $this->string_field( $query, 'confirm_channel' ) );
		if ( ! in_array( $target_channel, array( 'stable', 'prerelease' ), true ) ) {
			return null;
		}
		$status = $this->package_status( $package );
		if ( null === $status || 'release_asset' !== $status->source() || $type !== $status->type() ) {
			return null;
		}
		$confirm_nonce = sanitize_text_field( $this->string_field( $query, '_ran_booster_confirm_nonce' ) );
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

		$go_back_stable = '';
		if ( 'stable' === $target_channel
			&& 'prerelease' === $status->channel()
			&& 'disabled' !== $status->deployment_policy()
			&& '' !== ReleaseManagementDisplay::preview_version( $status->installed_version() ) ) {
			$go_back_stable = ReleaseManagementDisplay::go_back_stable_version( $status, array(), true );
			if ( '' === $go_back_stable ) {
				$list_action = $this->package_nonce_action( 'list_candidates', $package, 'stable' );
				if ( null !== $list_action ) {
					$listing = $this->request_boundary(
						fn () => $this->managed_browser->list_candidates(
							$type,
							$status->identifier(),
							$status->source_revision(),
							'stable',
							wp_create_nonce( $list_action ),
							false
						),
						null
					);
					if ( is_array( $listing ) && ! empty( $listing['successful'] ) && is_array( $listing['data']['candidates'] ?? null ) ) {
						$go_back_stable = ReleaseManagementDisplay::go_back_stable_version( $status, $listing['data']['candidates'], true );
					}
				}
			}
		}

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
			'hidden_fields' => array(
				'action'                   => ReleaseManagementDisplay::ADMIN_POST_ACTIONS['change_channel'],
				'_wpnonce'                 => wp_create_nonce( $change_action ),
				'expected_type'            => $status->type(),
				'expected_identifier'      => $status->identifier(),
				'expected_source_revision' => (string) $status->source_revision(),
				'release_channel_switch'   => '1',
				'release_channel'          => $target_channel,
				'confirm_channel_change'   => '1',
			),
		);
	}

	public function render_operation_notice(): void {
		$result = $this->requested_result();
		$code   = $result['code'] ?? '';
		if ( null === $result || '' === $code || $this->is_switch_confirmation_code( $code )
			|| ! $this->result_matches_current_screen( $result )
			|| ( $this->is_package_settings_request() && ! $this->is_top_level_switch_outcome( $code ) ) ) {
			return;
		}

		$status                = $this->request_boundary( fn (): ?ReleaseTrackingStatus => $this->tracking->fresh_status( $result['type'], $result['identifier'] ), null );
		[ $code, $successful ] = ReleaseTrackingOperations::settled( $code, $result['successful'], $status, $result['detail'] );
		if ( ! $successful && 'package_type_mismatch' === $code && $this->is_package_create_request() ) {
			\RAN\Admin\BoosterNoticeScope::render( fn () => $this->render_create_package_type_mismatch_notice( $result['type'], $result['other_provider'], $result['other_repository'] ) );
			return;
		}
		$reload_url = '' !== $result['identifier'] ? $this->return_url( $result['type'], $result['identifier'], true ) : '';
		$context    = $this->resolve_package_credential_context( $result['type'], $result['identifier'] );
		\RAN\Admin\BoosterNoticeScope::render( fn () => $this->request_boundary( fn () => $this->display->render_operation_notice( $code, $successful, $result['type'], $result['identifier'], $result['channel'], $status, $result['reason'], $result['detail'], $reload_url, $context['provider'], $context['credential_id'], $this->links ), null ) );
	}

	/**
	 * @param list<array<string, mixed>> $sections
	 * @return list<array<string, mixed>>
	 */

	public function filter_documentation_sections( array $sections, string $documentation_url, string $scope ): array {

		unset( $documentation_url, $scope );
		$sections[] = array(
			'id'      => 'ran-booster-documentation-published-releases',
			'summary' => __( 'Releases', 'ran-booster' ),
			'content' => array( $this, 'render_documentation_content' ),
		);

		return $sections;
	}


	public function render_documentation_content(): void {
		?>
				<p><?php esc_html_e( 'Published release management lets an eligible Booster-managed plugin or theme follow exact uploaded release ZIPs instead of a repository branch.', 'ran-booster' ); ?></p>
				<h3><?php esc_html_e( 'Prepare an eligible release', 'ran-booster' ); ?></h3>
				<ul>
					<li><?php esc_html_e( 'Use your Git provider’s release guidance to publish an eligible installable plugin or theme ZIP.', 'ran-booster' ); ?></li>
					<li><?php esc_html_e( 'Keep package identity consistent from release selection through installation. Booster rejects an archive it cannot verify.', 'ran-booster' ); ?></li>
				</ul>
				<p><?php esc_html_e( 'Treat a published release asset as immutable. If a release is blocked, publish a corrected release instead of replacing its ZIP or changing installed metadata.', 'ran-booster' ); ?></p>
				<h3><?php esc_html_e( 'Choose and operate the source', 'ran-booster' ); ?></h3>
				<p><?php esc_html_e( 'Prospective installation uses the Stable track by default. Choose Preview only when alpha, beta or release-candidate builds are acceptable. Preview still excludes drafts.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'For a not-yet-managed package, candidate listing is metadata-only. Choose one of at most eight eligible releases; inspection downloads, validates and discards that exact ZIP, then binds the reviewed choice to installation with a fingerprint.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Install performs a fresh exact acquisition. Before WordPress changes files, Booster rechecks fingerprint continuity, archive shape and size, Git provider and local digests, headers and package identity. WordPress installs synchronously, then Booster verifies the installed identity and unchanged target activation before adoption.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Open the package settings, choose Releases, review Release readiness, then choose Use releases. Booster checks and installs the release in one step; viewing settings changes nothing.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Switching to releases installs the newest release on the selected track, and switching back to Branch installs the chosen branch build. A package with Updates set to Disabled can\'t switch in either direction. Switching turns Automatic into Manual; Manual stays as it is. Webhook settings don\'t change.', 'ran-booster' ); ?></p>
				<p><?php esc_html_e( 'Use Check releases on the managed Plugins or Themes screen to refresh release metadata. Booster validates the candidate, but WordPress remains the installer. Open WordPress updates to use the administrator’s normal WordPress update workflow.', 'ran-booster' ); ?></p>
				<h3><?php esc_html_e( 'Recovery and support', 'ran-booster' ); ?></h3>
				<p><?php esc_html_e( 'Installed but unmanaged means a package now exists but Booster did not adopt it. Verify its installed version and activation state before using Connect an installed plugin or Connect an installed theme, or retrying. An uncertain state or cleanup failure does not claim installation success: inspect installed packages and Booster management before retrying.', 'ran-booster' ); ?></p>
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


	public function handle_return_to_branch(): void {
		$this->handle_admin_post( 'return_to_branch' );
	}


	public function handle_change_channel(): void {
		$this->handle_admin_post( 'change_channel' );
	}


	public function handle_prospective_list_candidates(): void {
		$this->handle_prospective_ajax( 'list_candidates' );
	}


	public function handle_prospective_inspect(): void {
		$this->handle_prospective_ajax( 'inspect' );
	}


	public function handle_managed_list_candidates(): void {
		$this->handle_managed_browser_ajax( 'list_candidates' );
	}


	public function handle_managed_inspect(): void {
		$this->handle_managed_browser_ajax( 'inspect_candidate' );
	}


	public function handle_prospective_install(): never {
		// This controller selects and validates the exact purpose nonce before reading prospective domain values.
		$this->redirect_to( $this->process_prospective_install_redirect( $this->post_request() ) );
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
		$create_url      = $this->admin_page_url( 'admin.php?page=ran-booster-' . ( 'plugin' === $outcome['type'] ? 'plugins' : 'themes' ) . '-create' );
		$connect         = $this->requested_connect_identifier( $request, $outcome['type'] );
		$install_another = ( is_scalar( $request['ran_booster_release_install_another'] ?? null ) && '1' === (string) $request['ran_booster_release_install_another'] )
			|| ( is_array( $request['ran_booster'] ?? null ) && is_scalar( $request['ran_booster']['install_another'] ?? null ) && '1' === (string) $request['ran_booster']['install_another'] );
		$connected       = $outcome['successful'] && in_array( $outcome['code'], array( 'connected', 'connected_unchanged' ), true );
		$installed       = $outcome['successful'] && 'installed' === $outcome['code'] && ! $install_another;
		if ( $connected || $installed ) {
			$url = $this->return_url( $outcome['type'], $outcome['identifier'], true );
		} else {
			$url = is_string( $connect ) && '' !== $connect
				? add_query_arg( 'connect', rawurlencode( $connect ), $create_url )
				: $create_url;
		}

		return add_query_arg( $this->result_query_arguments( $outcome, $this->release_channel_from( $request ) ), $url );
	}


	public function enqueue_prospective_assets(): void {
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen routing.
			? sanitize_key( wp_unslash( $_GET['page'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen routing.
			: '';
		if ( ! in_array( $page, array( 'ran-booster-plugins-create', 'ran-booster-themes-create', 'ran-booster-plugins', 'ran-booster-themes' ), true ) ) {
			return;
		}

		$package_page = in_array( $page, array( 'ran-booster-plugins', 'ran-booster-themes' ), true );
		$dependencies = array( 'ran-booster-packages', 'ran-booster-rate-limit', 'wp-i18n', 'ran-booster-dialog' );
		$type         = str_contains( $page, 'themes' ) ? 'theme' : 'plugin';
		$plugin_root  = dirname( __DIR__, 3 );
		$asset_root   = $plugin_root . '/assets';
		$script_path  = $asset_root . '/ran-booster-release-management.js';
		wp_enqueue_script(
			'ran-booster-release-management',
			plugins_url( 'assets/ran-booster-release-management.js', $plugin_root . '/ran-booster.php' ),
			$dependencies,
			is_file( $script_path ) ? (string) filemtime( $script_path ) : '1',
			true
		);
		wp_set_script_translations( 'ran-booster-release-management', 'ran-booster', $plugin_root . '/languages' );
		if ( $package_page ) {
			wp_enqueue_style( 'ran-booster-release-management', plugins_url( 'assets/ran-booster-release-management.css', $plugin_root . '/ran-booster.php' ), array( 'ran-booster-styles' ), is_file( $asset_root . '/ran-booster-release-management.css' ) ? (string) filemtime( $asset_root . '/ran-booster-release-management.css' ) : '1' );
			return;
		}
		$expected_create_page = 'theme' === $type ? 'ran-booster-themes-create' : 'ran-booster-plugins-create';
		$can_install_one_shot = $expected_create_page === $page
			&& current_user_can( 'manage_options' )
			&& current_user_can( 'theme' === $type ? 'install_themes' : 'install_plugins' )
			&& ! ( $this->updates_forced_off )();
		$projection           = $this->request_boundary(
			function () use ( $type, $can_install_one_shot ): array {
				$one_shot_providers = $this->prospective_operations->one_shot_provider_codes( $type );
				$one_shot_nonces    = array();
				if ( $can_install_one_shot && array() !== $one_shot_providers ) {
					foreach ( \RAN\Deployment\DeploymentPolicy::cases() as $policy ) {
						$one_shot_nonces[ $policy->value ] = $this->prospective_operations->nonce_action( 'install_one_shot', $type, $policy );
					}
				}

				return array(
					'providers'          => $this->prospective_operations->supported_provider_codes( $type ),
					'one_shot_providers' => $one_shot_providers,
					'nonces'             => array(
						'listCandidates' => $this->prospective_operations->nonce_action( 'list_candidates', $type ),
						'inspect'        => $this->prospective_operations->nonce_action( 'inspect', $type ),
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
		$style_path              = $asset_root . '/ran-booster-release-management.css';
		$nonce_actions           = $projection['nonces'];
		$install_one_shot_nonces = array();
		foreach ( $projection['one_shot_nonces'] as $policy_value => $nonce_action ) {
			if ( '' !== $nonce_action ) {
				$install_one_shot_nonces[ $policy_value ] = wp_create_nonce( $nonce_action );
			}
		}
		wp_enqueue_style(
			'ran-booster-release-management',
			plugins_url( 'assets/ran-booster-release-management.css', $plugin_root . '/ran-booster.php' ),
			array( 'ran-booster-styles' ),
			is_file( $style_path ) ? (string) filemtime( $style_path ) : '1'
		);
		wp_localize_script(
			'ran-booster-release-management',
			'ranBoosterReleaseManagement',
			array(
				'ajaxUrl'            => admin_url( 'admin-ajax.php' ),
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

	/** @param array<string, mixed> $request */
	private function string_field( array $request, string $key, bool $trim = false ): string {
		$value = is_string( $request[ $key ] ?? null ) ? wp_unslash( $request[ $key ] ) : '';
		return $trim ? trim( $value ) : $value;
	}

	private function can_manage_package( string $type ): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' );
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
		$context = $this->resolve_package_credential_context( $type, $identifier, $provider_code );
		ob_start();
		$this->request_boundary( fn () => $this->display->render_operation_notice( $code, $successful, $type, $identifier, $channel, $status, $reason, $detail, $reload_url, $context['provider'], $context['credential_id'], $this->links ), null );
		return (string) ob_get_clean();
	}

	private function redirect_to( string $url, bool $preserve_scroll = false ): never {
		$hx_request = $_SERVER['HTTP_HX_REQUEST'] ?? null;
		if ( is_string( $hx_request ) && 'true' === strtolower( $hx_request ) ) {
			$location = wp_json_encode(
				array(
					'path'   => wp_make_link_relative( $url ),
					'target' => '#wpbody-content',
					'select' => '#wpbody-content',
					'swap'   => ( $preserve_scroll || str_contains( $url, '#ran-booster-advanced-source-settings' ) ) ? 'outerHTML show:none' : 'outerHTML show:window:top',
				)
			);
			if ( is_string( $location ) ) {
				header( 'HX-Location: ' . $location );
				exit;
			}
		}

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Process one namespaced handler request and build its canonical PRG target.
	 *
	 * @param array<string, mixed> $request
	 */
	public function process_admin_post_request( string $operation, array $request ): string {
		$type       = $this->strict_requested_type( $request );
		$identifier = $this->requested_identifier( $request );
		$revision   = $this->requested_revision( $request );
		$nonce      = is_string( $request['_wpnonce'] ?? null ) ? sanitize_text_field( wp_unslash( $request['_wpnonce'] ) ) : '';
		$outcome    = $this->package_outcome( $type, $identifier, 'invalid_request', false );
		$channel    = in_array( $operation, array( 'enable', 'change_channel' ), true )
			? $this->release_channel_from( $request )
			: '';
		if ( 'install_chosen' === $operation && '' !== $type && '' !== $identifier && $revision > 0
			&& current_user_can( 'manage_options' ) && current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' ) ) {
			$channel            = $this->release_channel_from( $request );
			$updates_forced_off = $this->updates_forced_off_for_display();
			$code               = $this->request_boundary( fn (): string => $this->managed_browser->install_chosen( $type, $identifier, $revision, $channel, $request, $updates_forced_off ), 'install_failed' );
			$outcome            = $this->package_outcome( $type, $identifier, $code, in_array( $code, array( 'chosen_installed', 'chosen_installed_manual_set' ), true ) );
		}

		$operations = array( 'enable', 'refresh', 'change_channel', 'return_to_branch' );
		if ( in_array( $operation, $operations, true ) && '' !== $type && '' !== $identifier && $revision > 0 ) {
			if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' ) ) {
				$outcome = $this->package_outcome( $type, $identifier, 'forbidden', false );
			} else {
				$nonce_action = $this->request_boundary( fn (): string => $this->tracking->nonce_action( $operation, $type, $identifier, $revision ), '' );
				if ( '' === $nonce_action ) {
					$outcome = $this->package_outcome( $type, $identifier, 'service_unavailable', false );
				} elseif ( '' !== $nonce && false !== wp_verify_nonce( $nonce, $nonce_action ) ) {
					if ( 'enable' === $operation && '' === $channel && ! array_key_exists( 'release_channel', $request ) ) {
						$channel = 'stable';
					}
					if ( 'change_channel' === $operation && '' === $channel && ! array_key_exists( 'release_channel', $request ) && '1' === $this->string_field( $request, 'release_channel_switch' ) ) {
						$channel = 'stable';
					}
					if ( 'enable' === $operation && '' !== $channel ) {
						$confirmed = is_string( $request['confirm_switch'] ?? null ) && '1' === wp_unslash( $request['confirm_switch'] );
						$choice    = $request['switch_release_choice'] ?? 'latest';
						if ( ! in_array( $choice, array( 'latest', 'installed', 'older' ), true ) ) {
							$outcome = $this->package_outcome( $type, $identifier, 'invalid_request', false );
						} elseif ( ! $confirmed ) {
							$status  = $this->request_boundary( fn () => $this->tracking->status( $type, $identifier, $revision ), null );
							$outcome = null === $status ? $this->package_outcome( $type, $identifier, 'source_changed', false )
								: $this->package_outcome( $type, $identifier, 'switch_choose', false ) + array( 'detail' => hash( 'sha256', $nonce . '|' . $status->installed_version() ) );
						} else {
							$release_id      = $this->bounded_release_token( is_string( $request['confirmed_release_identity'] ?? null ) ? wp_unslash( $request['confirmed_release_identity'] ) : '', 191 );
							$release_tag     = $this->bounded_release_token( is_string( $request['confirmed_release_tag'] ?? null ) ? wp_unslash( $request['confirmed_release_tag'] ) : '', 128 );
							$release_version = $this->bounded_release_token( is_string( $request['confirmed_release_version'] ?? null ) ? wp_unslash( $request['confirmed_release_version'] ) : '', 64 );
							$release_nonce   = is_string( $request['confirmed_release_nonce'] ?? null ) ? sanitize_text_field( wp_unslash( $request['confirmed_release_nonce'] ) ) : '';
							$older_value     = is_string( $request['confirmed_release_older'] ?? null ) ? wp_unslash( $request['confirmed_release_older'] ) : '';
							$installed_proof = $this->bounded_release_token( is_string( $request['confirmed_installed_version'] ?? null ) ? wp_unslash( $request['confirmed_installed_version'] ) : '', 64 );
							$artifact_id     = $this->bounded_release_token( $request['artifact_identity'] ?? null, 191 );
							$digest          = $this->bounded_release_token( $request['artifact_sha256'] ?? null, 64 );
							$release_action  = $this->confirmed_release_nonce_action( $type, $identifier, $revision, $channel, $release_id, $release_tag, $release_version, '1' === $older_value, $installed_proof, $nonce, $artifact_id, $digest );
							$older_confirmed = is_string( $request['confirm_older_release'] ?? null ) && '1' === wp_unslash( $request['confirm_older_release'] );

							if ( '' === $artifact_id || 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $digest ) || '' === $installed_proof || '' === $release_id || '' === $release_tag || '' === $release_version || '' === $release_nonce || ! in_array( $older_value, array( '0', '1' ), true ) || false === wp_verify_nonce( $release_nonce, $release_action ) ) {
								$outcome = $this->package_outcome( $type, $identifier, 'release_selection_changed', false );
							} elseif ( ( '1' === $older_value ) !== $older_confirmed ) {
								$outcome = $this->package_outcome( $type, $identifier, 'release_older', false );
							} else {
								$confirmed_release                      = array(
									'confirmation' => array(
										'artifact_identity' => $artifact_id,
										'artifact_sha256' => $digest,
										'installed_version' => $installed_proof,
									),
									'identity'     => $release_id,
									'tag'          => $release_tag,
									'version'      => $release_version,
								);
								$confirmed_release['installed_version'] = $installed_proof;
								$outcome                                = $this->request_boundary(
									fn (): array => $this->tracking->execute( $operation, $type, $identifier, $revision, $channel, $nonce, $older_confirmed ? $release_id : '', $older_confirmed ? $release_tag : '', $confirmed_release ),
									$this->package_outcome( $type, $identifier, 'service_unavailable', false )
								);
							}
							if ( 'wordpress_failed' === $outcome['code'] ) {
								$outcome['code'] = 'switch_failed';
							} elseif ( 'management_state_uncertain' === $outcome['code'] ) {
								$outcome['code'] = 'switch_uncertain';
							}
						}
					} elseif ( 'return_to_branch' === $operation ) {
						if ( '1' !== $this->string_field( $request, 'confirm_return' ) ) {
							$selected_branch = $this->string_field( $request, 'select_return_branch', true );
							$target_branch   = $this->string_field( $request, 'target_branch', true );
							$branch_action   = sanitize_key( $this->string_field( $request, 'return_branch_action' ) );
							if ( '' !== $selected_branch ) {
								if ( ! $this->valid_target_branch( $selected_branch ) ) {
									$outcome = $this->package_outcome( $type, $identifier, 'invalid_branch', false );
								} else {
									$outcome = $this->package_outcome( $type, $identifier, 'return_branch_selected', true ) + array(
										'return_branch' => $selected_branch,
									);
								}
							} elseif ( 'list_branches' === $branch_action ) {
								$filter      = $this->string_field( $request, 'return_branch_filter', true );
								$kept_branch = '' !== $target_branch && $this->valid_target_branch( $target_branch ) ? $target_branch : '';
								$args        = array(
									'source_view' => 'release_asset',
									'ran_booster_open_advanced' => '1',
									self::RETURN_BRANCH_LIST_KEY => '1',
									self::RETURN_BRANCH_LIST_NONCE => wp_create_nonce( $this->return_branches_nonce_action( $type, $identifier, $revision, $kept_branch ) ),
								);
								if ( '' !== $kept_branch ) {
									$args[ self::RETURN_BRANCH_QUERY_KEY ] = rawurlencode( $kept_branch );
								}
								if ( '' !== $filter ) {
									$args[ self::RETURN_BRANCH_FILTER_KEY ] = rawurlencode( $filter );
								}
								return add_query_arg( $args, $this->return_url( $type, $identifier, true ) ) . '#ran-booster-advanced-source-settings';
							} elseif ( '' !== $target_branch && ! $this->valid_target_branch( $target_branch ) ) {
								$outcome = $this->package_outcome( $type, $identifier, 'invalid_branch', false );
							} elseif ( 'lookup' === $branch_action ) {
								[ 'status' => $status, 'blocker' => $blocker ] = $this->check_return_availability( $type, $identifier, $revision, check_lock: false );
								$preflight_action                              = $this->request_boundary( fn (): string => $this->tracking->nonce_action( 'return_preflight', $type, $identifier, $revision ), '' );
								if ( '' !== $blocker || null === $status || '' === $preflight_action ) {
									$outcome = $this->package_outcome( $type, $identifier, '' !== $blocker ? $blocker : 'unable_to_check', false )
										+ ( '' !== $target_branch ? array( 'return_branch' => $target_branch ) : array() );
								} else {
									$lookup = $this->return_branch_lookup_payload( $type, $identifier, $revision, $target_branch, wp_create_nonce( $preflight_action ) );
									if ( true === $lookup['successful'] && isset( $lookup['data']['branch'], $lookup['data']['short_commit'] ) ) {
										$lookup_code = $lookup['data']['is_default'] ? 'return_lookup_default_found' : 'return_lookup_found';
										$outcome     = $this->package_outcome( $type, $identifier, $lookup_code, true ) + array(
											'return_branch' => $lookup['data']['branch'],
											'detail' => $lookup['data']['short_commit'],
										);
									} else {
										$outcome = $this->package_outcome( $type, $identifier, $lookup['code'], false )
											+ ( '' !== $target_branch ? array( 'return_branch' => $target_branch ) : array() );
									}
								}
							} else {
								[ 'status' => $status, 'blocker' => $blocker ] = $this->check_return_availability( $type, $identifier, $revision, check_lock: true );
								$outcome                                       = '' !== $blocker || null === $status
									? $this->package_outcome( $type, $identifier, '' !== $blocker ? $blocker : 'source_changed', false )
									: $this->package_outcome( $type, $identifier, 'return_choose', false ) + array(
										'detail'        => hash( 'sha256', $nonce . '|' . $status->installed_version() . '|' . $target_branch ),
										'return_branch' => $target_branch,
									);
							}
						} else {
							$branch          = $this->string_field( $request, 'confirmed_branch', true );
							$commit          = $this->string_field( $request, 'confirmed_commit', true );
							$branch_version  = $this->bounded_release_token( $this->string_field( $request, 'confirmed_branch_version' ), 64 );
							$installed_proof = $this->bounded_release_token( $this->string_field( $request, 'confirmed_installed_version' ), 64 );
							$older_value     = $this->string_field( $request, 'confirmed_branch_older' );
							$return_nonce    = sanitize_text_field( $this->string_field( $request, 'confirmed_return_nonce' ) );
							$older_confirmed = '1' === $this->string_field( $request, 'confirm_older_branch' );
							$return_action   = $this->confirmed_return_nonce_action( $type, $identifier, $revision, $branch, $commit, $branch_version, $installed_proof, '1' === $older_value, $nonce );

							if ( ! $this->valid_target_branch( $branch )
								|| 1 !== preg_match( '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $commit )
								|| '' === $branch_version || '' === $installed_proof || '' === $return_nonce
								|| ! in_array( $older_value, array( '0', '1' ), true )
								|| false === wp_verify_nonce( $return_nonce, $return_action ) ) {
								$outcome = $this->package_outcome( $type, $identifier, 'branch_selection_changed', false );
							} elseif ( ( '1' === $older_value ) !== $older_confirmed ) {
								$outcome = $this->package_outcome( $type, $identifier, 'downgrade_blocked', false );
							} else {
								$confirmed_return = array(
									'branch'            => $branch,
									'commit'            => $commit,
									'branch_version'    => $branch_version,
									'installed_version' => $installed_proof,
									'allow_older'       => $older_confirmed,
								);
								$outcome          = $this->request_boundary(
									fn (): array => $this->tracking->execute( 'return_to_branch', $type, $identifier, $revision, '', $nonce, confirmed_return: $confirmed_return ),
									$this->package_outcome( $type, $identifier, 'service_unavailable', false )
								);
							}
						}
					} elseif ( 'change_channel' === $operation && '' !== $channel ) {
						$confirmed = '1' === $this->string_field( $request, 'confirm_channel_change' );
						if ( ! $confirmed ) {
							$status = $this->request_boundary( fn () => $this->tracking->status( $type, $identifier, $revision ), null );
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
									$this->return_url( $type, $identifier, true )
								);
							}
						}
						$outcome = $this->request_boundary(
							fn (): array => $this->tracking->execute( $operation, $type, $identifier, $revision, $channel, $nonce ),
							$this->package_outcome( $type, $identifier, 'service_unavailable', false )
						);
					} elseif ( ! in_array( $operation, array( 'enable', 'change_channel' ), true ) || '' !== $channel ) {
						$outcome = $this->request_boundary(
							fn (): array => $this->tracking->execute( $operation, $type, $identifier, $revision, $channel, $nonce ),
							$this->package_outcome( $type, $identifier, 'service_unavailable', false )
						);
					}
				} else {
					\RAN\Admin\Component\NonceField::assert_htmx_nonce(
						$nonce_action,
						'_wpnonce',
						'ran-booster-package-mutation-error',
						null,
						$nonce,
						static fn (): false => false
					);
				}
			}
		}

		if ( 'enable' === $operation && $this->is_top_level_switch_outcome( $outcome['code'] ) ) {
			// Carry the attempt's source revision in the already signed result detail.
			$outcome['detail'] = (string) $revision;
		}

		// These bounded fields affect only the signed result's local redirect projection; they are not forwarded to an operation owner.
		$settings = $this->is_settings_return_request( $operation, $request );
		$url      = $this->return_url( $outcome['type'], $outcome['identifier'], $settings );
		if ( $settings ) {
			$stay_on_branch = ( 'return_to_branch' === $operation && $outcome['successful'] && 'branch_restored' === $outcome['code'] )
				|| ( 'enable' === $operation && ! ( $outcome['successful'] && 'release_enabled' === $outcome['code'] ) );
			$redirect_args  = array(
				'source_view'               => $stay_on_branch ? 'branch' : 'release_asset',
				'ran_booster_open_advanced' => '1',
			);
			if ( 'enable' === $operation && $stay_on_branch && ! $this->is_top_level_switch_outcome( $outcome['code'] ) ) {
				$redirect_args[ self::SWITCH_OPEN_QUERY_KEY ] = '1';
			}
			$url = add_query_arg( $redirect_args, $url );
		}
		// A confirmed Check releases result travels as a closed-code flash, not as query arguments.
		$flash = 'refresh' === $operation && $outcome['successful']
			&& in_array( $outcome['code'], array( 'release_current', 'release_update_available' ), true )
			&& null !== $this->request_boundary( fn (): ?ReleaseTrackingStatus => $this->tracking->fresh_status( $outcome['type'], $outcome['identifier'] ), null );
		if ( $flash ) {
			FeedbackFlash::enqueue( 'release_current' === $outcome['code'] ? 'release_check_current' : 'release_check_update' );
		} elseif ( $outcome['successful'] && in_array( $operation, array( 'change_channel', 'return_to_branch' ), true ) && null !== FeedbackFlash::release_operation_success( $outcome['code'] ) ) {
			// A confirmed settings operation travels as a closed-code flash too; the new state is its own record.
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

		$top_of_page        = 'enable' === $operation && $this->is_top_level_switch_outcome( $outcome['code'] );
		$omit_return_anchor = 'return_to_branch' === $operation
			&& ! $outcome['successful']
			&& ( 'return_choose' === $outcome['code'] || ReleaseManagementDisplay::is_return_branch_field_error_code( $outcome['code'] ) );

		return $settings && ! $top_of_page && ! $omit_return_anchor ? $url . '#ran-booster-advanced-source-settings' : $url;
	}

	public function handle_switch_preflight(): void {
		wp_send_json( $this->process_switch_preflight_request( $this->post_request() ) );
	}

	public function handle_switch_check(): void {
		wp_send_json( $this->process_switch_check_request( $this->post_request() ) );
	}

	public function handle_switch_check_post(): never {
		$this->redirect_to(
			\RAN\Activity\ActivityStore::announce_after(
				fn (): string => $this->process_switch_check_post_request( $this->post_request() )
			)
		);
	}

	/**
	 * Process a no-JS Switch to releases check/recheck POST and build its PRG redirect URL (#1476).
	 *
	 * @param array<string, mixed> $request
	 */
	public function process_switch_check_post_request( array $request ): string {
		$type       = $this->strict_requested_type( $request );
		$identifier = $this->requested_identifier( $request );
		$channel    = array_key_exists( 'release_channel', $request ) ? $this->release_channel_from( $request ) : 'stable';
		$result     = $this->process_switch_check_request( $request );
		$url        = $this->return_url( '' !== $type ? $type : 'plugin', $identifier, '' !== $identifier );
		$args       = array(
			'source_view'               => 'branch',
			'ran_booster_open_advanced' => '1',
			self::SWITCH_OPEN_QUERY_KEY => '1',
		);
		if ( ! $result['successful'] || 'cooldown_active' === $result['code'] ) {
			$outcome = $this->package_outcome(
				'' !== $type ? $type : 'plugin',
				$identifier,
				'cooldown_active' === $result['code'] ? 'switch_check_recent' : $result['code'],
				false
			);
			$args   += $this->result_query_arguments( $outcome, '' !== $channel ? $channel : 'stable' );
		}

		return add_query_arg( $args, $url ) . '#ran-booster-switch-to-releases';
	}

	/**
	 * Run the read-only Switch to releases 8-gate readiness check, persist the kept result,
	 * and return the display payload for AJAX or no-JS callers (#1476).
	 *
	 * @param array<string, mixed> $request
	 * @return array{successful:bool,code:string,data:array<string, mixed>}
	 */
	public function process_switch_check_request( array $request ): array {
		$channel = array_key_exists( 'release_channel', $request )
			? $this->release_channel_from( $request )
			: 'stable';
		if ( '' === $channel ) {
			return $this->preflight_error_payload( 'invalid_request' );
		}
		$type       = $this->strict_requested_type( $request );
		$identifier = $this->requested_identifier( $request );
		$revision   = $this->requested_revision( $request );
		$nonce      = sanitize_text_field( $this->string_field( $request, '_wpnonce' ) );
		if ( '' === $type || '' === $identifier || $revision < 1 ) {
			return $this->preflight_error_payload( 'invalid_request' );
		}
		if ( ! $this->can_manage_package( $type ) ) {
			return $this->preflight_error_payload( 'forbidden' );
		}
		$action = $this->request_boundary( fn (): string => $this->tracking->nonce_action( 'preflight', $type, $identifier, $revision, $channel ), '' );
		if ( '' === $action || '' === $nonce || false === wp_verify_nonce( $nonce, $action ) ) {
			return $this->preflight_error_payload( 'invalid_request' );
		}

		$status = $this->request_boundary( fn (): ?ReleaseTrackingStatus => $this->tracking->status( $type, $identifier, $revision ), null );
		if ( null === $status || PackageSource::BRANCH->value !== $status->source() ) {
			return $this->preflight_error_payload( 'source_changed' );
		}

		$check = $this->request_boundary(
			fn (): ?array => $this->tracking->check_switch_readiness( $type, $identifier, $revision, $channel, $nonce ),
			null
		);
		if ( null === $check || true !== ( $check['successful'] ?? false ) ) {
			$error_code = is_string( $check['code'] ?? null ) && '' !== $check['code'] ? $check['code'] : 'unable_to_check';

			return $this->preflight_error_payload( $error_code );
		}

		if ( true === ( $check['cooldown_active'] ?? false ) ) {
			$kept = $this->tracking->read_switch_check( $type, $identifier );
			if ( null !== $kept && $kept['channel'] === $channel ) {
				return array(
					'successful' => true,
					'code'       => 'cooldown_active',
					'data'       => $this->format_switch_check_payload( $kept, $type, $status, true ),
				);
			}

			return array(
				'successful' => false,
				'code'       => 'cooldown_active',
				'data'       => array(
					'message' => __( 'Checked just now. Try again in a minute.', 'ran-booster' ),
				),
			);
		}

		$check_code         = is_string( $check['code'] ?? null ) ? $check['code'] : '';
		$repository_blocker = ReleaseTrackingOperations::repository_blocker( $status );
		$failure_code       = is_string( $check['failure_code'] ?? null ) ? $check['failure_code'] : '';
		$failure_reason     = is_string( $check['failure_reason'] ?? null ) ? $check['failure_reason'] : '';
		$failure_reasons    = is_array( $check['failure_reasons'] ?? null )
			? array_values( array_filter( $check['failure_reasons'], static fn ( mixed $item ): bool => is_string( $item ) && '' !== $item ) )
			: array();
		$failure_detail     = is_string( $check['failure_detail'] ?? null ) ? $check['failure_detail'] : '';
		if ( 'ready' !== $check_code
			&& '' === $failure_code
			&& '' === $failure_reason
			&& array() === $failure_reasons
			&& '' === $repository_blocker
			&& $status->eligibility()->eligible() ) {
			$failure_reason = 'unable_to_check';
		}

		$provider_code          = is_string( $check['provider_code'] ?? null ) ? $check['provider_code'] : '';
		$manage_credentials_url = '' !== $provider_code && current_user_can( 'manage_options' )
			? ProviderTabLinks::link( $this->links, $this->admin_page_url( 'admin.php' ), $provider_code, '&view=credentials' )
			: null;
		$readiness              = \RAN\Admin\PackageStatusProjection::release_readiness(
			'switch_panel',
			'theme' === $type ? 'theme' : 'plugin',
			$status->eligibility(),
			$status,
			null,
			$status->deployment_policy(),
			null,
			array(
				'repository_blocker'     => $repository_blocker,
				'updates_forced_off'     => $this->updates_forced_off_for_display(),
				'manage_credentials_url' => $manage_credentials_url,
				'checked'                => (bool) ( $check['checked'] ?? true ),
				'failure_code'           => $failure_code,
				'failure_reason'         => $failure_reason,
				'failure_reasons'        => $failure_reasons,
				'failure_detail'         => $failure_detail,
				'provider_access_reason' => is_string( $check['provider_access_reason'] ?? null ) ? $check['provider_access_reason'] : null,
			)
		);
		$checked_at             = is_int( $check['checked_at'] ?? null ) && $check['checked_at'] > 0 ? $check['checked_at'] : time();
		$stored_rejections      = array_values(
			array_unique(
				array_filter(
					array_merge(
						'' !== $failure_code ? array( $failure_code ) : array(),
						$failure_reasons,
						'' !== $failure_reason ? array( $failure_reason ) : array()
					),
					static fn ( string $value ): bool => '' !== $value
				)
			)
		);
		$record                 = SwitchToReleasesCheckStore::normalize_record(
			array(
				'checked_at'      => $checked_at,
				'channel'         => $channel,
				'release_tag'     => is_string( $check['release_tag'] ?? null ) ? $check['release_tag'] : '',
				'release_version' => is_string( $check['release_version'] ?? null ) ? $check['release_version'] : '',
				'passed_count'    => $readiness['passed_count'],
				'total_count'     => $readiness['total_count'],
				'is_ready'        => $readiness['is_ready'],
				'gates'           => $readiness['gates'],
				'rejections'      => $stored_rejections,
			)
		);
		if ( null === $record || ( 'ready' !== $check_code && $record['is_ready'] ) ) {
			return $this->preflight_error_payload( 'unable_to_check' );
		}

		$raw_context   = is_array( $check['check_context'] ?? null ) ? $check['check_context'] : null;
		$check_context = null !== $raw_context
			&& is_string( $raw_context['target'] ?? null )
			&& is_string( $raw_context['profile'] ?? null )
			? array(
				'target'  => $raw_context['target'],
				'profile' => $raw_context['profile'],
			)
			: null;
		$this->tracking->save_switch_check( $type, $identifier, $record, $revision, $check_context );
		$payload = $this->format_switch_check_payload( $record, $type, $status, false );
		if ( is_array( $check['rate_limit'] ?? null ) ) {
			$payload['rate_limit'] = $check['rate_limit'];
		}
		if ( is_string( $check['rate_limited_provider'] ?? null ) && '' !== $check['rate_limited_provider'] ) {
			$payload['message_suffix'] = __( 'Or choose a dedicated lookup credential in provider settings.', 'ran-booster' );
		}

		return array(
			'successful' => true,
			'code'       => $record['is_ready'] ? 'ready' : 'checked',
			'data'       => $payload,
		);
	}

	/**
	 * @param StoredSwitchCheckRecord $record
	 * @return array<string, mixed>
	 */
	private function format_switch_check_payload(
		array $record,
		string $type,
		ReleaseTrackingStatus $status,
		bool $cooldown_active
	): array {
		$checked_at = $record['checked_at'];
		$checked_on = (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $checked_at );
		$policy     = $this->request_boundary( $this->updates_forced_off, null );
		$blocker    = $this->switch_blocker( $type, $status, $policy );

		return array(
			'gates'           => $record['gates'],
			'checked_text'    => $checked_on,
			'checked_iso'     => gmdate( 'Y-m-d\TH:i:s\Z', $checked_at ),
			'channel'         => $record['channel'],
			'release_tag'     => $record['release_tag'],
			'release_version' => $record['release_version'],
			'summary_text'    => SwitchToReleasesCheckStore::format_closed_summary( $record ),
			'release_line'    => SwitchToReleasesCheckStore::format_release_line( $record ),
			'cooldown_active' => $cooldown_active,
			'message'         => $cooldown_active ? __( 'Checked just now. Showing the last check result.', 'ran-booster' ) : '',
			'can_switch'      => $record['is_ready'] && '' === $blocker,
		);
	}

	public function handle_return_preflight(): void {
		wp_send_json( $this->process_return_preflight_request( $this->post_request() ) );
	}

	public function handle_return_branch_lookup(): void {
		wp_send_json( $this->process_return_branch_lookup_request( $this->post_request() ) );
	}

	public function handle_return_branch_list(): void {
		wp_send_json( $this->process_return_branch_list_request( $this->post_request() ) );
	}

	/**
	 * Run read-only bounded branch listing for the Switch to branch panel's List branches action (#1505).
	 *
	 * @param array<string, mixed> $request
	 * @return array{successful:bool,code:string,data:array<string, mixed>}
	 */
	public function process_return_branch_list_request( array $request ): array {
		$validated = $this->validate_return_ajax_request( $request, check_lock: false );
		if ( ! isset( $validated['type'] ) ) {
			return $validated;
		}
		$listed = $this->list_return_branches( $validated['type'], $validated['identifier'], $validated['revision'] );
		if ( null === $listed ) {
			return array(
				'successful' => false,
				'code'       => 'unsupported_capability',
				'data'       => array(
					'reason'  => 'unsupported_capability',
					'message' => __( 'The selected Git provider does not support listing branches.', 'ran-booster' ),
				),
			);
		}
		if ( $listed['success'] ) {
			return array(
				'successful' => true,
				'code'       => 'ready',
				'data'       => $listed['data'],
			);
		}
		$reason = is_string( $listed['data']['reason'] ?? null ) ? $listed['data']['reason'] : 'unable_to_check';
		if ( isset( $listed['data']['rate_limit'] ) && is_array( $listed['data']['rate_limit'] ) ) {
			return $this->rate_limited_payload( $listed['data']['rate_limit'], 'lookup_rate_limited' === $reason );
		}

		return array(
			'successful' => false,
			'code'       => $reason,
			'data'       => $listed['data'],
		);
	}

	private function can_list_return_branches( string $provider_code ): bool {
		$checker = $this->return_branch_lister_available ?? self::$default_branch_lister_available;
		if ( '' === $provider_code || null === $checker ) {
			return false;
		}

		return (bool) $this->request_boundary( static fn (): bool => $checker( $provider_code ), false );
	}

	/**
	 * @return array{success: bool, status: int, data: array<string, mixed>}|null
	 */
	private function list_return_branches( string $type, string $identifier, int $revision ): ?array {
		$lister = $this->return_branch_list ?? self::$default_branch_lister;
		if ( null === $lister ) {
			return null;
		}

		return $this->request_boundary(
			static fn (): array => $lister( $type, $identifier, $revision ),
			null
		);
	}

	private function return_branches_nonce_action( string $type, string $identifier, int $revision, string $target_branch = '' ): string {
		return 'ran-booster-return-branches|' . hash( 'sha256', $type . "\0" . $identifier . "\0" . $revision . "\0" . $target_branch );
	}

	/**
	 * @param array<string, mixed> $request
	 * @return array{type:string,identifier:string,revision:int,nonce:string,mutation_action:string}|string
	 */
	private function validate_preflight_request( array $request, string $preflight_op, string $mutation_op, string $channel = '' ): array|string {
		$type       = $this->strict_requested_type( $request );
		$identifier = $this->requested_identifier( $request );
		$revision   = $this->requested_revision( $request );
		$nonce      = sanitize_text_field( $this->string_field( $request, '_wpnonce' ) );
		if ( '' === $type || '' === $identifier || $revision < 1 ) {
			return 'invalid_request';
		}
		if ( ! $this->can_manage_package( $type ) ) {
			return 'forbidden';
		}
		$mutation_action = $this->request_boundary( fn (): string => $this->tracking->nonce_action( $mutation_op, $type, $identifier, $revision ), '' );
		$action          = $this->request_boundary( fn (): string => $this->tracking->nonce_action( $preflight_op, $type, $identifier, $revision, $channel ), '' );
		if ( '' === $mutation_action || '' === $action || '' === $nonce || false === wp_verify_nonce( $nonce, $action ) ) {
			return 'invalid_request';
		}

		return compact( 'type', 'identifier', 'revision', 'nonce', 'mutation_action' );
	}

	/**
	 * Run read-only branch verification for the Switch to branch panel's Look up action.
	 *
	 * @param array<string, mixed> $request
	 * @return array{successful:true,code:string,data:ReturnLookupResult}|SwitchError
	 */
	public function process_return_branch_lookup_request( array $request ): array {
		$validated = $this->validate_return_ajax_request( $request, check_lock: false );
		if ( ! isset( $validated['type'] ) ) {
			return $validated;
		}

		return $this->return_branch_lookup_payload( $validated['type'], $validated['identifier'], $validated['revision'], $validated['target_branch'], $validated['nonce'] );
	}

	/** @return array{successful:true,code:string,data:ReturnLookupResult}|SwitchError */
	private function return_branch_lookup_payload( string $type, string $identifier, int $revision, string $target_branch, string $preflight_nonce ): array {
		$lookup = $this->request_boundary(
			fn () => $this->tracking->lookup_return_branch( $type, $identifier, $revision, $target_branch, $preflight_nonce ),
			null
		);
		if ( null === $lookup || ! $lookup['successful'] ) {
			$code = null !== $lookup ? $lookup['code'] : 'unable_to_check';
			if ( null !== $lookup && ( isset( $lookup['rate_limit'] ) || 'rate_limited' === $code ) ) {
				return $this->rate_limited_payload( $lookup['rate_limit'] ?? null, isset( $lookup['rate_limited_provider'] ) );
			}

			return $this->preflight_error_payload( $code, type: $type, identifier: $identifier );
		}

		$branch       = trim( (string) ( $lookup['branch'] ?? '' ) );
		$commit       = trim( (string) ( $lookup['commit'] ?? '' ) );
		$short_commit = trim( (string) ( $lookup['short_commit'] ?? substr( $commit, 0, 7 ) ) );
		$is_default   = true === ( $lookup['is_default'] ?? ( '' === $target_branch ) );
		if ( ! $this->valid_target_branch( $branch ) || '' === $commit || '' === $short_commit ) {
			return $this->preflight_error_payload( 'unable_to_check' );
		}

		return array(
			'successful' => true,
			'code'       => 'ready',
			'data'       => array(
				'branch'       => $branch,
				'commit'       => $commit,
				'short_commit' => $short_commit,
				'is_default'   => $is_default,
				'message'      => $this->return_lookup_message( $branch, $short_commit, $is_default ),
			),
		);
	}

	private function return_lookup_message( string $branch, string $short_commit, bool $is_default ): string {
		if ( $is_default ) {
			return sprintf(
				/* translators: 1: default branch name, 2: short commit hash. */
				__( 'Default branch %1$s found @ %2$s.', 'ran-booster' ),
				$branch,
				$short_commit
			);
		}

		return sprintf(
			/* translators: 1: branch name, 2: short commit hash. */
			__( 'Branch %1$s found @ %2$s.', 'ran-booster' ),
			$branch,
			$short_commit
		);
	}

	/**
	 * Validate a return-to-branch AJAX lookup or preflight request and check package availability.
	 *
	 * @param array<string, mixed> $request
	 * @return array{type:string,identifier:string,revision:int,nonce:string,mutation_action:string,target_branch:string}|SwitchError
	 */
	private function validate_return_ajax_request( array $request, bool $check_lock ): array {
		$validated = $this->validate_preflight_request( $request, 'return_preflight', 'return_to_branch' );
		if ( is_string( $validated ) ) {
			return $this->preflight_error_payload( $validated );
		}
		$target_branch = $this->string_field( $request, 'target_branch', true );
		if ( '' !== $target_branch && ! $this->valid_target_branch( $target_branch ) ) {
			return $this->preflight_error_payload( 'invalid_branch' );
		}

		[ 'status' => $status, 'blocker' => $blocker ] = $this->check_return_availability( $validated['type'], $validated['identifier'], $validated['revision'], $check_lock );
		if ( '' !== $blocker || null === $status ) {
			return $this->preflight_error_payload( '' !== $blocker ? $blocker : 'unable_to_check' );
		}

		return $validated + array( 'target_branch' => $target_branch );
	}

	/**
	 * Run read-only preflight before opening the inline Switch to branch confirmation step.
	 *
	 * @param array<string, mixed> $request
	 * @return array{successful:true,code:string,data:ReturnOption}|SwitchError
	 */
	public function process_return_preflight_request( array $request ): array {
		$validated = $this->validate_return_ajax_request( $request, check_lock: true );
		if ( ! isset( $validated['type'] ) ) {
			return $validated;
		}

		return $this->return_preview_payload( $validated['type'], $validated['identifier'], $validated['revision'], $validated['target_branch'], $validated['nonce'], wp_create_nonce( $validated['mutation_action'] ) );
	}

	/** @return array{successful:true,code:string,data:ReturnOption}|SwitchError */
	private function return_preview_payload( string $type, string $identifier, int $revision, string $target_branch, string $preflight_nonce, string $return_nonce ): array {
		$preview = $this->request_boundary(
			fn () => $this->tracking->preview_return_to_branch( $type, $identifier, $revision, $target_branch, $preflight_nonce ),
			null
		);
		if ( null === $preview || ! $preview['successful'] ) {
			$code = null !== $preview ? $preview['code'] : 'unable_to_check';
			if ( null !== $preview && ( isset( $preview['rate_limit'] ) || 'rate_limited' === $code ) ) {
				return $this->rate_limited_payload( $preview['rate_limit'] ?? null, isset( $preview['rate_limited_provider'] ) );
			}

			return $this->preflight_error_payload( $code, type: $type, identifier: $identifier );
		}

		$branch            = trim( (string) ( $preview['branch'] ?? '' ) );
		$commit            = (string) ( $preview['commit'] ?? '' );
		$branch_version    = $this->bounded_release_token( $preview['branch_version'] ?? null, 64 );
		$installed_version = $this->bounded_release_token( $preview['installed_version'] ?? null, 64 );
		$relationship      = $preview['relationship'] ?? '';
		if ( ! $this->valid_target_branch( $branch )
			|| 1 !== preg_match( '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $commit )
			|| '' === $branch_version || '' === $installed_version
			|| ! in_array( $relationship, array( 'newer', 'same', 'older' ), true ) ) {
			return $this->preflight_error_payload( 'unable_to_check' );
		}

		$is_older        = 'older' === $relationship;
		$confirmed_nonce = wp_create_nonce( $this->confirmed_return_nonce_action( $type, $identifier, $revision, $branch, $commit, $branch_version, $installed_version, $is_older, $return_nonce ) );

		return array(
			'successful' => true,
			'code'       => 'ready',
			'data'       => array(
				'branch'                 => $branch,
				'commit'                 => $commit,
				'short_commit'           => substr( $commit, 0, 7 ),
				'branch_version'         => $branch_version,
				'installed_version'      => $installed_version,
				'relationship'           => $relationship,
				'version_relationship'   => $relationship,
				'is_older'               => $is_older,
				'return_nonce'           => $return_nonce,
				'confirmed_return_nonce' => $confirmed_nonce,
			),
		);
	}

	/**
	 * Run read-only preflight before opening the interactive Branch-to-Releases confirmation dialog.
	 *
	 * @param array<string, mixed> $request
	 * @return array{successful:bool,code:string,data:array<string, mixed>}
	 */
	public function process_switch_preflight_request( array $request ): array {
		$channel = $this->release_channel_from( $request );
		$choice  = $request['switch_release_choice'] ?? 'latest';
		// The Release select names one listed release; omitted, the latest eligible one is offered.
		$raw_id     = is_string( $request['release_id'] ?? null ) ? wp_unslash( $request['release_id'] ) : '';
		$raw_tag    = is_string( $request['release_tag'] ?? null ) ? wp_unslash( $request['release_tag'] ) : '';
		$chosen_id  = $this->bounded_release_token( $raw_id, 191 );
		$chosen_tag = $this->bounded_release_token( $raw_tag, 128 );
		if ( ! in_array( $choice, array( 'latest', 'installed', 'older' ), true ) || '' === $channel
			|| ( ( '' !== $raw_id || '' !== $raw_tag ) && ( '' === $chosen_id || '' === $chosen_tag ) ) ) {
			return $this->preflight_error_payload( 'invalid_request' );
		}
		$validated = $this->validate_preflight_request( $request, 'preflight', 'enable', $channel );
		if ( is_string( $validated ) ) {
			return $this->preflight_error_payload( $validated );
		}

		[ 'type' => $type, 'identifier' => $identifier, 'revision' => $revision ] = $validated;
		$status  = $this->request_boundary( fn (): ?ReleaseTrackingStatus => $this->tracking->status( $type, $identifier, $revision ), null );
		$policy  = $this->request_boundary( $this->updates_forced_off, null );
		$blocker = $this->switch_blocker( $type, $status, $policy );
		if ( '' !== $blocker || null === $status ) {
			return $this->preflight_error_payload( $blocker );
		}

		return $this->switch_choices( $type, $identifier, $revision, $channel, $status, wp_create_nonce( $validated['mutation_action'] ), $chosen_id, $chosen_tag );
	}

	/** @return array{successful:true,code:string,data:SwitchOption&array{matching_release?:(SwitchOption&array{relationship:'same'|'older'})}}|SwitchError */
	private function switch_choices( string $type, string $identifier, int $revision, string $channel, ReleaseTrackingStatus $status, string $enable_nonce, string $chosen_id = '', string $chosen_tag = '' ): array {
		if ( ! in_array( $channel, array( 'stable', 'prerelease' ), true ) ) {
			return $this->preflight_error_payload( 'invalid_request' );
		}
		if ( ! class_exists( ReleaseVersion::class, false ) ) {
			return $this->preflight_error_payload( 'version_comparison_unavailable' );
		}
		if ( ! $status->eligible() || '' !== ReleaseTrackingOperations::repository_blocker( $status ) ) {
			return $this->preflight_error_payload( 'source_changed' );
		}
		$listing = $this->request_boundary(
			fn () => $this->managed_browser->list_candidates( $type, $identifier, $revision, $channel, wp_create_nonce( $this->tracking->nonce_action( 'list_candidates', $type, $identifier, $revision, $channel ) ), true ),
			null
		);
		if ( null === $listing || ! $listing['successful'] || ! is_array( $listing['data']['candidates'] ?? null ) ) {
			$anonymous = 'unable_to_check' === ( $listing['code'] ?? '' ) && is_string( $listing['data']['rate_limited_provider'] ?? null );
			if ( $anonymous || 'rate_limited' === ( $listing['data']['rejection_reason'] ?? '' ) ) {
				return $this->rate_limited_payload( is_array( $listing['data']['rate_limit'] ?? null ) ? $listing['data']['rate_limit'] : null, $anonymous );
			}
			$provider_failure = is_string( $listing['data']['provider_failure'] ?? null ) ? $listing['data']['provider_failure'] : '';
			return $this->preflight_error_payload(
				$listing['code'] ?? 'unable_to_check',
				in_array( $provider_failure, ProviderFailure::REQUEST_REASONS, true ) ? $provider_failure : '',
				'',
				$type,
				$identifier
			);
		}
		$installed = $status->installed_version();
		if ( '' === $this->bounded_release_token( $installed, 64 ) || ( $listing['data']['installed_version'] ?? '' ) !== $installed ) {
			return $this->preflight_error_payload( 'release_selection_changed' );
		}
		$latest          = null;
		$chosen          = null;
		$match           = null;
		$newest_older    = null;
		$skipped_version = '';
		$skipped_reason  = '';
		foreach ( $listing['data']['candidates'] as $candidate ) {
			if ( ! is_array( $candidate ) || ( 'stable' === $channel && true === ( $candidate['prerelease'] ?? null ) ) ) {
				continue;
			}
			$id       = $this->bounded_release_token( $candidate['release_id'] ?? null, 191 );
			$tag      = $this->bounded_release_token( $candidate['tag'] ?? null, 128 );
			$version  = $this->bounded_release_token( $candidate['version'] ?? null, 64 );
			$relation = ReleaseVersion::relationship( $version, $installed );
			if ( '' === $id || '' === $tag ) {
				return $this->preflight_error_payload( 'invalid_release_assets' );
			}
			if ( ! in_array( $relation, array( 'same', 'newer', 'older' ), true ) ) {
				return $this->preflight_error_payload( 'version_comparison_unavailable' );
			}
			$asset_problem = ManagedReleaseBrowserOperations::switch_asset_problem( $candidate );
			if ( '' !== $asset_problem ) {
				if ( '' === $skipped_version || 1 === ReleaseVersion::compare( $version, $skipped_version ) ) {
					$skipped_version = $version;
					$skipped_reason  = $asset_problem;
				}
				continue;
			}
			$artifact_id = $this->bounded_release_token( $candidate['artifact_identity'] ?? null, 191 );
			$digest      = $this->bounded_release_token( $candidate['artifact_sha256'] ?? null, 64 );
			$option      = array(
				'artifact_identity'           => $artifact_id,
				'artifact_sha256'             => $digest,
				'release_identity'            => $id,
				'release_tag'                 => $tag,
				'release_version'             => $version,
				'relationship'                => $relation,
				'version_relationship'        => $relation,
				'channel'                     => $channel,
				'installed_version'           => $installed,
				'confirmed_installed_version' => $installed,
				'fallback_message'            => '',
				'confirmed_release_nonce'     => wp_create_nonce( $this->confirmed_release_nonce_action( $type, $identifier, $revision, $channel, $id, $tag, $version, 'older' === $relation, $installed, $enable_nonce, $artifact_id, $digest ) ),
			);
			if ( true === ( $candidate['latest_eligible'] ?? null ) ) {
				$latest = $option;
			}
			if ( '' !== $chosen_id && $id === $chosen_id && $tag === $chosen_tag ) {
				$chosen = $option;
			}
			if ( null === $match && 'same' === $relation ) {
				$match                 = $option;
				$match['relationship'] = 'same';
			}
			if ( 'older' === $relation
				&& ( null === $newest_older || 1 === ReleaseVersion::compare( $version, $newest_older['release_version'] ) ) ) {
				$newest_older                 = $option;
				$newest_older['relationship'] = 'older';
			}
		}
		if ( null === $latest ) {
			return $this->preflight_error_payload( 'release_unavailable', '' === $skipped_reason ? 'no_releases' : $skipped_reason, $skipped_version );
		}
		if ( '' !== $chosen_id && null === $chosen ) {
			return $this->preflight_error_payload( 'release_selection_changed' );
		}
		if ( null !== $chosen && $chosen['release_identity'] !== $latest['release_identity'] ) {
			// An explicitly chosen earlier release is confirmed on its own.
			return array(
				'successful' => true,
				'code'       => 'ready',
				'data'       => $chosen,
			);
		}
		if ( '' !== $skipped_version && 1 === ReleaseVersion::compare( $skipped_version, $latest['release_version'] ) ) {
			$latest['fallback_message'] = $this->display->switch_fallback_message( $skipped_reason, $skipped_version );
		}
		$fallback = $match ?? $newest_older;
		if ( null !== $fallback && 'newer' === $latest['relationship'] ) {
			$latest['matching_release'] = $fallback;
		}
		return array(
			'successful' => true,
			'code'       => 'ready',
			'data'       => $latest,
		);
	}

	/**
	 * A rate-limited switch preflight. The server sentence counts minutes; the browser replaces it
	 * with a local clock time from the same facts and keeps the lookup-credential suffix.
	 *
	 * @param array{provider?:mixed,retry_at?:mixed}|null $rate_limit
	 * @return SwitchError
	 */
	private function rate_limited_payload( ?array $rate_limit, bool $anonymous ): array {
		$suffix = $anonymous ? __( 'Or choose a dedicated lookup credential in provider settings.', 'ran-booster' ) : '';
		$data   = array( 'message' => trim( ProviderFailure::rate_limit_message( $rate_limit ) . ' ' . $suffix ) );
		if ( null !== $rate_limit ) {
			$data['rate_limit'] = $rate_limit;
		}
		if ( '' !== $suffix ) {
			$data['message_suffix'] = $suffix;
		}

		return array(
			'successful' => false,
			'code'       => $anonymous ? 'lookup_rate_limited' : 'rate_limited',
			'data'       => $data,
		);
	}

	/** @return SwitchError */
	private function preflight_error_payload( string $code, string $reason = '', string $detail = '', string $type = '', string $identifier = '' ): array {
		$data = array(
			'message' => $this->display->preflight_failure_message( $code, $reason, $detail ),
		);
		if ( '' !== $reason ) {
			$data['reason'] = $reason;
		}
		if ( '' !== $detail ) {
			$data['detail'] = $detail;
		}
		if ( '' !== $type && '' !== $identifier
			&& in_array( $code, array( 'provider_credential_unavailable', 'provider_credential_rejected', 'provider_access_denied' ), true ) ) {
			$context         = $this->resolve_package_credential_context( $type, $identifier );
			$credential_link = ProviderTabLinks::credential_link( $this->links, $context['provider'], $context['credential_id'] );
			if ( null !== $credential_link ) {
				$data['credential_link'] = $credential_link;
			}
		}

		return array(
			'successful' => false,
			'code'       => $code,
			'data'       => $data,
		);
	}

	/**
	 * Resolve a stored package's provider code and unambiguous credential ID for closed Core links.
	 *
	 * @return array{provider: string, credential_id: ?string}
	 */
	private function resolve_package_credential_context( string $type, string $identifier, string $fallback_provider = '' ): array {
		$resolved = '' !== $type && '' !== $identifier && null !== $this->package_credential_context
			? $this->request_boundary( fn (): ?array => ( $this->package_credential_context )( $type, $identifier ), null )
			: null;
		$provider = is_array( $resolved ) && is_string( $resolved['provider'] ?? null ) && '' !== $resolved['provider']
			? $resolved['provider']
			: $fallback_provider;
		$cred_id  = is_array( $resolved ) && is_string( $resolved['credential_id'] ?? null ) && '' !== trim( $resolved['credential_id'] )
			? trim( $resolved['credential_id'] )
			: null;

		return array(
			'provider'      => $provider,
			'credential_id' => $cred_id,
		);
	}

	private function is_top_level_switch_outcome( string $code ): bool {
		return in_array(
			$code,
			array(
				'connected',
				'connected_unchanged',
				'release_enabled',
				'switch_failed',
				'switch_refused',
				'switch_uncertain',
				'policy_disabled',
				'policy_forced_off',
				'switch_not_confirmed',
				'switch_failed_unchanged',
			),
			true
		);
	}

	private function is_switch_confirmation_code( string $code ): bool {
		return in_array( $code, array( 'switch_choose', 'return_choose', 'return_lookup_found', 'return_lookup_default_found', 'return_branch_selected' ), true );
	}

	private function is_return_panel_code( string $code, string $return_branch ): bool {
		return '' !== $return_branch
			|| in_array(
				$code,
				array(
					'invalid_branch',
					'branch_selection_changed',
					'downgrade_blocked',
					'lock_unavailable',
					'branch_switch_unavailable',
					'provider_unavailable',
					'provider_reference_unavailable',
					'provider_repository_changed',
					'provider_repository_missing',
					'provider_credential_unavailable',
					'provider_credential_rejected',
					'provider_access_denied',
					'provider_failed',
				),
				true
			);
	}

	/** @return array{status:?ReleaseTrackingStatus,blocker:string} */
	private function check_return_availability( string $type, string $identifier, int $revision, bool $check_lock = true ): array {
		$status = $this->request_boundary( fn (): ?ReleaseTrackingStatus => $this->tracking->status( $type, $identifier, $revision ), null );
		$policy = $this->request_boundary( $this->updates_forced_off, null );
		$avail  = $this->request_boundary( fn (): bool => $this->tracking->return_provider_available( $type, $identifier ), false );

		return array(
			'status'  => $status,
			'blocker' => $this->return_blocker( $type, $status, $policy, $avail, $check_lock ),
		);
	}

	private function switch_blocker( string $type, ?ReleaseTrackingStatus $status, ?bool $policy ): string {
		$basic = match ( true ) {
			! $this->can_manage_package( $type ) => 'forbidden',
			null === $status || null === $policy => 'unable_to_check',
			PackageSource::BRANCH->value !== $status->source() || ! $status->eligible() => 'source_changed',
			$policy => 'policy_forced_off',
			'disabled' === $status->deployment_policy() => 'policy_disabled',
			PackageSourceGate::pauses( PackageSource::RELEASE_ASSET ) => 'source_paused',
			default => '',
		};
		if ( '' !== $basic || null === $status ) {
			return '' !== $basic ? $basic : 'unable_to_check';
		}
		$unresolved = $this->tracking->has_unresolved_attempt( $type, $status->identifier() );

		return null === $unresolved ? 'unable_to_check' : ( $unresolved ? 'operation_in_progress' : '' );
	}

	private function return_blocker( string $type, ?ReleaseTrackingStatus $status, ?bool $policy, bool $provider_available = true, bool $check_lock = true ): string {
		$lock_blocker = $check_lock ? $this->return_lock_blocker() : '';

		return match ( true ) {
			! $this->can_manage_package( $type ) => 'forbidden',
			null === $status || null === $policy => 'unable_to_check',
			PackageSource::RELEASE_ASSET->value !== $status->source() => 'source_changed',
			$policy => 'policy_forced_off',
			'disabled' === $status->deployment_policy() => 'policy_disabled',
			PackageSourceGate::pauses( PackageSource::BRANCH, fresh: true ) => 'source_paused',
			! $provider_available => 'provider_unavailable',
			'' !== $lock_blocker => $lock_blocker,
			default => '',
		};
	}

	private function return_lock_blocker(): string {
		if ( ! isset( $GLOBALS['wpdb'] ) ) {
			return '';
		}
		try {
			return ( new WordPressUpdaterLock() )->is_occupied() ? 'lock_unavailable' : '';
		} catch ( Throwable ) {
			return 'branch_switch_unavailable';
		}
	}

	private function valid_target_branch( string $branch ): bool {
		if ( ! GitReferenceSyntax::is_valid_named_reference( $branch ) ) {
			return false;
		}
		try {
			CredentialShapedRef::assert_safe( $branch );
			return true;
		} catch ( CredentialShapedRef ) {
			return false;
		}
	}

	private function handle_prospective_ajax( string $operation ): never {
		// This controller selects and validates the exact purpose nonce before reading prospective domain values.
		$outcome = $this->process_prospective_request( $operation, $this->post_request() );
		wp_send_json(
			array(
				'successful' => $outcome['successful'],
				'code'       => $outcome['code'],
				'data'       => $outcome['data'] ?? array(),
			)
		);
	}

	private function handle_managed_browser_ajax( string $operation ): never {
		// This route reads only identity/revision values until the purpose nonce is proven.
		$outcome = $this->process_managed_browser_request( $operation, $this->post_request() );
		wp_send_json(
			array(
				'successful' => $outcome['successful'],
				'code'       => $outcome['code'],
				'data'       => $outcome['data'],
			)
		);
	}

	/**
	 * @param array<string,mixed> $request
	 * @return array{code:string,successful:bool,data:array<mixed>}
	 */

	public function process_managed_browser_request( string $operation, array $request ): array {
		$type       = $this->strict_requested_type( $request );
		$identifier = $this->requested_identifier( $request );
		$revision   = $this->requested_revision( $request );
		$channel    = $this->release_channel_from( $request );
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
		$action = $this->request_boundary( fn (): string => $this->tracking->nonce_action( $operation, $type, $identifier, $revision, $channel ), '' );
		if ( '' === $action || '' === $nonce || false === wp_verify_nonce( $nonce, $action ) ) {
			return $fallback;
		}
		$release_id = is_string( $request['release_id'] ?? null ) ? wp_unslash( $request['release_id'] ) : '';
		$tag        = is_string( $request['release_tag'] ?? null ) ? wp_unslash( $request['release_tag'] ) : '';

		$view_source        = $request['view_source'] ?? '';
		$updates_forced_off = $this->updates_forced_off_for_display();
		$outcome            = $this->request_boundary(
			fn (): array => 'list_candidates' === $operation
				? $this->managed_browser->list_candidates( $type, $identifier, $revision, $channel, $nonce, 'branch' === $view_source )
				: $this->managed_browser->inspect( $type, $identifier, $revision, $release_id, $tag, $channel, $nonce, $action, $updates_forced_off ),
			array(
				'code'       => 'unable_to_check',
				'successful' => false,
				'data'       => array(),
			)
		);

		if ( 'inspect_candidate' === $operation && $outcome['successful'] && 'native_offer' === ( $outcome['data']['chosen_refusal'] ?? '' ) ) {
			$status = $this->request_boundary( fn (): ?ReleaseTrackingStatus => $this->tracking->status( $type, $identifier, $revision ), null );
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
		$type     = $this->strict_requested_type( $request );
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
		$nonce_policy = \RAN\Deployment\DeploymentPolicy::MANUAL;
		if ( $is_install ) {
			$requested_policy = $this->requested_initial_policy( $request );
			if ( null === $requested_policy ) {
				return $fallback;
			}
			$nonce_policy = $requested_policy;
		}
		$nonce_identifier = 'install' === $operation ? $connect : null;
		$nonce_connect    = 'install' === $operation && null !== $connect;
		$nonce_action     = $this->request_boundary( fn (): string => $this->prospective_operations->nonce_action( $operation, $type, $nonce_policy, $nonce_identifier, $nonce_connect ), null );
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
		$channel         = array_key_exists( 'release_channel', $request ) ? $this->release_channel_from( $request ) : 'stable';
		$confirm_older   = null !== $connect && is_scalar( $repository['confirm_older'] ?? null ) && '1' === (string) $repository['confirm_older'];
		$confirm_replace = null === $connect || ( is_scalar( $repository['confirm_replace'] ?? null ) && '1' === (string) $repository['confirm_replace'] );
		// Any saved credential or lookup profile needs secret authority before a provider call (#1329).
		if ( PackageRepositoryRequestResolver::chooses_credential( $repository, null ) && ! CredentialAuthority::held() ) {
			return $this->prospective_outcome( $type, 'forbidden' );
		}

		$outcome         = $this->request_boundary(
			fn (): array => 'list_candidates' === $operation ? $this->prospective_operations->list_candidates( $type, $repository, $channel ) : $this->prospective_operations->execute( $operation, $type, $repository, $release_id, $tag, $fingerprint, $channel, $nonce, $initial_policy, $connect, $confirm_older, $confirm_replace, $artifact_id, $artifact_sha256, $listing_proof ),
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
			$data['lookup_hint'] = ProviderTabLinks::lookup_hint( $this->links, $this->admin_page_url( 'admin.php' ), $provider );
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

	/**
	 * @param array<string, mixed> $request
	 */
	private function strict_requested_type( array $request ): string {
		$type = is_string( $request['expected_type'] ?? null ) ? sanitize_key( wp_unslash( $request['expected_type'] ) ) : '';

		return in_array( $type, array( 'plugin', 'theme' ), true ) ? $type : '';
	}

	/**
	 * @param array<string, mixed> $request
	 */
	private function requested_revision( array $request ): int {
		$value = $request['expected_source_revision'] ?? null;
		$value = is_string( $value ) ? wp_unslash( $value ) : $value;

		return is_scalar( $value ) && 1 === preg_match( '/\A[1-9][0-9]*\z/D', (string) $value ) ? (int) $value : 0;
	}

	/** @return array{type:string,identifier:string,code:string,successful:bool} */
	private function package_outcome( string $type, string $identifier, string $code, bool $successful ): array {
		return array(
			'type'       => in_array( $type, array( 'plugin', 'theme' ), true ) ? $type : 'plugin',
			'identifier' => strlen( $identifier ) <= 255 ? $identifier : '',
			'code'       => $code,
			'successful' => $successful,
		);
	}

	/** Read tracking status from a validated package projection. */
	private function package_status( object $package ): ?ReleaseTrackingStatus {
		return $this->request_boundary(
			function () use ( $package ): ?ReleaseTrackingStatus {
				if ( ! is_callable( array( $package, 'type' ) )
					|| ! is_callable( array( $package, 'identifier' ) ) || ! is_callable( array( $package, 'source_revision' ) ) ) {
					return null;
				}
				$type       = $package->type();
				$identifier = $package->identifier();
				$revision   = $package->source_revision();
				if ( ! is_string( $type ) || ! is_string( $identifier ) || ! is_int( $revision ) ) {
					return null;
				}

				return $this->tracking->status( $type, $identifier, $revision );
			},
			null
		);
	}

	/** @return list<array{name:string,url:string,type:string}> */
	private function repository_conflict_packages( object $package, ?ReleaseTrackingStatus $status ): array {
		if ( null === $status || ! in_array( $status->failure_code(), array( 'release_repository_conflict', 'repository_release_owner_exists' ), true )
			|| ! is_callable( array( $package, 'provider_code' ) ) ) {
			return array();
		}
		$provider = $package->provider_code();
		$type_id  = 'plugin' === $status->type() ? 1 : ( 'theme' === $status->type() ? 2 : 0 );
		if ( ! is_string( $provider ) || '' === $provider || 0 === $type_id ) {
			return array();
		}
		$result = $this->request_boundary(
			fn (): array => $this->source_guard->assess( $provider, $status->provider_repository_id(), $type_id, $status->identifier(), PackageSource::RELEASE_ASSET ),
			array()
		);
		if ( ! in_array( $result['code'] ?? null, array( 'repository_source_conflict', 'repository_release_owner_exists' ), true ) || ! is_array( $result['other_packages'] ?? null ) ) {
			return array();
		}

		$packages = array_map(
			fn ( array $other ): array => array(
				'name' => $this->conflict_package_name( (int) $other['type'], (string) $other['identifier'] ),
				'url'  => $this->admin_page_url( 'admin.php?page=ran-booster-' . ( 2 === $other['type'] ? 'themes' : 'plugins' ) . '&package=' . rawurlencode( (string) $other['identifier'] ) ),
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
					$this->admin_page_url( 'admin.php' )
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
		$action = $this->request_boundary(
			function () use ( $operation, $package, $channel ): string {
				if ( ! is_callable( array( $package, 'type' ) )
					|| ! is_callable( array( $package, 'identifier' ) ) || ! is_callable( array( $package, 'source_revision' ) ) ) {
					return '';
				}
				$type       = $package->type();
				$identifier = $package->identifier();
				$revision   = $package->source_revision();
				if ( ! is_string( $type ) || ! is_string( $identifier ) || ! is_int( $revision ) || $revision < 1 ) {
					return '';
				}

				return $this->tracking->nonce_action( $operation, $type, $identifier, $revision, $channel );
			},
			''
		);

		return '' === $action ? null : $action;
	}

	/**
	 * @param array<string,array<string,mixed>> $rows
	 * @param list<object> $packages
	 * @return array{identifiers:list<string>,revisions:array<string,int>}|array{}
	 */
	private function management_coordinates( string $surface, array $rows, array $packages ): array {
		$identifiers = array();
		$revisions   = array();
		foreach ( $packages as $package ) {
			if ( ! is_object( $package ) || ! is_callable( array( $package, 'type' ) ) || ! is_callable( array( $package, 'source' ) )
				|| ! is_callable( array( $package, 'identifier' ) ) || ! is_callable( array( $package, 'source_revision' ) ) ) {
				continue;
			}
			$type       = $package->type();
			$source     = $package->source();
			$identifier = $package->identifier();
			$revision   = $package->source_revision();
			if ( $surface === $type && 'release_asset' === $source && is_string( $identifier )
				&& is_int( $revision ) && isset( $rows[ $identifier ] ) ) {
				$identifiers[]            = $identifier;
				$revisions[ $identifier ] = $revision;
			}
		}

		return array() === $identifiers ? array() : array(
			'identifiers' => $identifiers,
			'revisions'   => $revisions,
		);
	}

	/** @return array<string,string> */
	private function package_nonce_actions( object $package, ?ReleaseTrackingStatus $status ): array {
		$actions = array();
		foreach ( array( 'enable', 'refresh', 'change_channel', 'return_to_branch' ) as $operation ) {
			$nonce = $this->package_nonce_action( $operation, $package );
			if ( null !== $nonce ) {
				$actions[ $operation ] = wp_create_nonce( $nonce );
			}
		}
		if ( null !== $status && in_array( $status->source(), array( 'branch', 'release_asset' ), true ) ) {
			foreach ( array( 'stable', 'prerelease' ) as $channel ) {
				$nonce = $this->package_nonce_action( 'list_candidates', $package, $channel );
				if ( null !== $nonce ) {
					$actions[ 'branch_list_' . $channel ] = wp_create_nonce( $nonce );
				}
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

		return $this->request_boundary(
			fn (): array => array(
				'providers'       => $this->prospective_operations->supported_provider_codes( $type ),
				'list_candidates' => wp_create_nonce( $this->prospective_operations->nonce_action( 'list_candidates', $type ) ),
				'inspect'         => wp_create_nonce( $this->prospective_operations->nonce_action( 'inspect', $type ) ),
				'install'         => '',
			),
			array()
		);
	}

	/**
	 * @template TResult
	 * @template TFailure
	 * @param callable(): TResult $operation
	 * @param TFailure $failure
	 * @return TResult|TFailure
	 */
	private function request_boundary( callable $operation, mixed $failure ): mixed {
		$buffer_level = ob_get_level();
		ob_start();
		try {
			$result = $operation();
			$output = ob_get_clean();
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Captured output was escaped by the component renderer.
			echo $output;
			return $result;
		} catch ( Throwable $exception ) {
			BoosterLogger::log_exception(
				'Release management request boundary failed unexpectedly.',
				$exception,
				array( 'step' => 'release_management_request_boundary' )
			);
			while ( ob_get_level() > $buffer_level ) {
				ob_end_clean();
			}
			return $failure;
		}
	}

	/** @param array<string, mixed> $request */
	private function requested_identifier( array $request ): string {
		$identifier = is_string( $request['expected_identifier'] ?? null )
			? sanitize_text_field( wp_unslash( $request['expected_identifier'] ) )
			: '';

		return strlen( $identifier ) <= 255 ? $identifier : '';
	}

	private function return_url( string $type, string $identifier, bool $settings ): string {
		$page = 'plugin' === $type ? 'ran-booster-plugins' : 'ran-booster-themes';
		$args = array( 'page' => $page );
		if ( $settings && '' !== $identifier ) {
			$args['package'] = $identifier;
		}

		return add_query_arg( $args, $this->admin_page_url( 'admin.php' ) );
	}

	private function admin_page_url( string $path ): string {
		return is_multisite() ? network_admin_url( $path ) : admin_url( $path );
	}

	/**
	 * @param array{type:string,identifier:string,code:string,successful:bool,reason?:string,check_reason?:string,detail?:string,return_branch?:string,other_provider?:string,other_repository?:string} $outcome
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
		$return_branch                   = is_string( $outcome['return_branch'] ?? null ) && '' !== $outcome['return_branch'] && $this->valid_target_branch( $outcome['return_branch'] ) ? $outcome['return_branch'] : '';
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
			$args[ self::RETURN_BRANCH_QUERY_KEY ] = rawurlencode( $return_branch );
		}
		if ( '' !== $other_provider ) {
			$args[ self::OTHER_PROVIDER_QUERY_KEY ] = $other_provider;
		}
		if ( '' !== $other_repository ) {
			$args[ self::OTHER_REPO_QUERY_KEY ] = rawurlencode( $other_repository );
		}
		$args[ self::RESULT_NONCE_QUERY_KEY ] = wp_create_nonce(
			$this->result_nonce_action( $code, $successful, $type, $identifier, $channel, $reason, $detail, $return_branch, $other_provider, $other_repository )
		);

		return $args;
	}

	/** @return array{code:string,successful:bool,type:string,identifier:string,channel:string,reason:string,detail:string,return_branch:string,other_provider:string,other_repository:string}|null */
	private function requested_result(): ?array {
		$raw_code             = $_GET[ self::RESULT_QUERY_KEY ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
		$raw_success          = $_GET[ self::RESULT_SUCCESS_QUERY_KEY ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
		$raw_type             = $_GET[ self::RESULT_TYPE_QUERY_KEY ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
		$raw_identifier       = $_GET[ self::RESULT_PACKAGE_QUERY_KEY ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
		$raw_channel          = $_GET[ self::CHANNEL_QUERY_KEY ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
		$raw_reason           = $_GET[ self::REASON_QUERY_KEY ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
		$raw_detail           = $_GET[ self::DETAIL_QUERY_KEY ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
		$raw_return_branch    = $_GET[ self::RETURN_BRANCH_QUERY_KEY ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified display-only PRG result.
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
			|| ( '' !== $return_branch && ! $this->valid_target_branch( $return_branch ) )
			|| ( '' !== $other_provider && 1 !== preg_match( '/\A[a-z][a-z0-9_-]{0,31}\z/D', $other_provider ) )
			|| ( '' !== $other_repository && ! PackageConnectionEligibility::is_supported_repository( $other_repository ) ) ) {
			return null;
		}

		$successful = '1' === $success;
		if ( false === wp_verify_nonce( $nonce, $this->result_nonce_action( $code, $successful, $type, $identifier, $channel, $reason, $detail, $return_branch, $other_provider, $other_repository ) ) ) {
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
		);
	}

	private function bounded_release_token( mixed $value, int $max_bytes ): string {
		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > $max_bytes || 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
			return '';
		}

		return sanitize_text_field( $value ) === $value ? $value : '';
	}

	private function confirmed_release_nonce_action( string $type, string $identifier, int $revision, string $channel, string $release_identity, string $release_tag, string $release_version, bool $older, string $installed_proof, string $enable_nonce, string $artifact_id, string $digest ): string {
		$facts   = array( $type, $identifier, $revision, $channel, $release_identity, $release_tag, $release_version, $older, $installed_proof, $enable_nonce, $artifact_id, $digest );
		$payload = wp_json_encode( $facts );

		return 'ran-booster-older-switch-' . hash( 'sha256', is_string( $payload ) ? $payload : '' );
	}

	private function channel_change_requires_confirmation( ReleaseTrackingStatus $status, string $channel ): bool {
		if ( 'release_asset' !== $status->source()
			|| ! in_array( $channel, array( 'stable', 'prerelease' ), true )
			|| $status->channel() === $channel
			|| PackageSourceGate::pauses( PackageSource::RELEASE_ASSET, fresh: true ) ) {
			return false;
		}

		return null !== ReleaseManagementDisplay::channel_change_confirmation( $status, $channel );
	}

	private static function confirm_channel_nonce_action( string $type, string $identifier, int $revision, string $channel ): string {
		$payload = wp_json_encode( array( $type, $identifier, $revision, $channel ) );

		return 'ran-booster-confirm-channel-' . hash( 'sha256', is_string( $payload ) ? $payload : '' );
	}

	private function confirmed_return_nonce_action( string $type, string $identifier, int $revision, string $branch, string $commit, string $branch_version, string $installed_version, bool $is_older, string $return_nonce ): string {
		$payload = wp_json_encode( array( $type, $identifier, $revision, $branch, $commit, $branch_version, $installed_version, $is_older, $return_nonce ) );
		return 'ran-booster-return-branch-' . hash( 'sha256', is_string( $payload ) ? $payload : '' );
	}

	private function result_nonce_action(
		string $code,
		bool $successful,
		string $type,
		string $identifier,
		string $channel,
		string $reason = '',
		string $detail = '',
		string $return_branch = '',
		string $other_provider = '',
		string $other_repository = ''
	): string {
		// Absent optional values keep the original signed payload, so adding, removing or swapping one invalidates the nonce.
		// A detail without a reason is signed with an empty reason slot, so it cannot match a reason-only payload.
		$payload = wp_json_encode(
			match ( true ) {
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

	/** @param array<string, mixed> $request */
	private function release_channel_from( array $request ): string {
		$channel = is_string( $request['release_channel'] ?? null ) ? sanitize_key( wp_unslash( $request['release_channel'] ) ) : '';

		return in_array( $channel, array( 'stable', 'prerelease' ), true ) ? $channel : '';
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
