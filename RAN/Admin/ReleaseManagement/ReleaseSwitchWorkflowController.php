<?php
/**
 * Admin workflow controller for Branch-to-Releases switch checks, preflight choices, and Return-to-Branch flows.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Admin\ReleaseManagement;

use RAN\WordPress\SwitchToReleasesCheckStore;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingPreflight;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingReadService;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\Feedback\FeedbackFlash;
use RAN\Admin\Interaction\AdminHttpTransport;
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\ProviderTabLinks;
use RAN\Deployment\PackageSourceGate;
use RAN\Logging\BoosterLogger;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPReleaseUpdater\V1\Contract\ReleaseVersion;
use Throwable;

/**
 * Coordinates Branch-to-Releases switch checks, release choice signing, and Release-to-Branch lookup/preflight/confirmation flows.
 *
 * @internal Core admin workflow collaborator backing ReleaseManagementControls.
 * @phpstan-import-type StoredSwitchCheckRecord from SwitchToReleasesCheckStore
 * @phpstan-type SwitchOption array{relationship:'newer'|'same'|'older',version_relationship:'newer'|'same'|'older',channel:'stable'|'prerelease',installed_version:string,release_version:string,release_identity:string,release_tag:string,artifact_identity:string,artifact_sha256:string,confirmed_release_nonce:string,fallback_message:string,confirmed_installed_version:string}
 * @phpstan-type ReturnOption array{branch:string,commit:string,short_commit:string,branch_version:string,installed_version:string,relationship:'newer'|'same'|'older',version_relationship:'newer'|'same'|'older',is_older:bool,return_nonce:string,confirmed_return_nonce:string}
 * @phpstan-type ReturnLookupResult array{branch:string,commit:string,short_commit:string,is_default:bool,message:string}
 * @phpstan-type SwitchError array{successful:false,code:string,data:array{message:string,reason?:string,detail?:string,rate_limit?:array{provider?:mixed,retry_at?:mixed},message_suffix?:string,credential_link?:array{url:string,label:string}}}
 */
final class ReleaseSwitchWorkflowController {
	public const string RETURN_BRANCH_QUERY_KEY  = 'ran_booster_return_branch';
	public const string SWITCH_OPEN_QUERY_KEY    = 'ran_booster_switch_releases_open';
	public const string RETURN_BRANCH_LIST_KEY   = 'ran_booster_return_branches';
	public const string RETURN_BRANCH_FILTER_KEY = 'ran_booster_return_branch_filter';
	public const string RETURN_BRANCH_LIST_NONCE = '_ran_booster_return_branches_nonce';

	/** @var (\Closure(string): bool)|null */
	private static ?\Closure $default_branch_lister_available = null;

	/** @var (\Closure(string, string, int): array{success: bool, status: int, data: array<string, mixed>})|null */
	private static ?\Closure $default_branch_lister = null;

	/** @var \Closure(): bool */
	private readonly \Closure $updates_forced_off;

	/** @var (\Closure(string): bool)|null */
	private readonly ?\Closure $return_branch_lister_available;

	/** @var (\Closure(string, string, int): array{success: bool, status: int, data: array<string, mixed>})|null */
	private readonly ?\Closure $return_branch_list;

	/** @var (\Closure(string, string): ?array{provider: string, credential_id: ?string})|null */
	private readonly ?\Closure $package_credential_context;

	/**
	 * @param callable(): bool                                                                                    $updates_forced_off
	 * @param (callable(string): bool)|null                                                                       $return_branch_lister_available
	 * @param (callable(string, string, int): array{success: bool, status: int, data: array<string, mixed>})|null $return_branch_list
	 * @param (callable(string, string): ?array{provider: string, credential_id: ?string})|null                   $package_credential_context
	 */
	public function __construct(
		private readonly NativeReleaseTrackingFacade $releases,
		private readonly ReleaseTrackingOperations $tracking,
		private readonly ManagedReleaseBrowserOperations $managed_browser,
		private readonly ReleaseManagementDisplay $display,
		private readonly ?ProviderTabLinks $links,
		callable $updates_forced_off,
		?callable $return_branch_lister_available,
		?callable $return_branch_list,
		?callable $package_credential_context
	) {
		$this->updates_forced_off             = \Closure::fromCallable( $updates_forced_off );
		$this->return_branch_lister_available = null === $return_branch_lister_available ? null : \Closure::fromCallable( $return_branch_lister_available );
		$this->return_branch_list             = null === $return_branch_list ? null : \Closure::fromCallable( $return_branch_list );
		$this->package_credential_context     = null === $package_credential_context ? null : \Closure::fromCallable( $package_credential_context );
	}

	/**
	 * Wire Core's optional RepositoryBranchLister capability check and branch lister (#1505).
	 *
	 * @param (\Closure(string): bool)|null                                                                     $available
	 * @param (\Closure(string, string, int): array{success: bool, status: int, data: array<string, mixed>})|null $lister
	 */
	public static function configure_branch_lister( ?\Closure $available, ?\Closure $lister ): void {
		self::$default_branch_lister_available = $available;
		self::$default_branch_lister           = $lister;
	}

	/**
	 * Process a confirmed or confirmation-opening Branch-to-Releases enable POST submission.
	 *
	 * @param array<string, mixed> $request
	 * @return array{type:string,identifier:string,code:string,successful:bool,reason?:string,check_reason?:string,detail?:string}
	 */
	public function process_enable_post(
		string $type,
		string $identifier,
		int $revision,
		string $channel,
		string $nonce,
		array $request
	): array {
		$confirmed = is_string( $request['confirm_switch'] ?? null ) && '1' === wp_unslash( $request['confirm_switch'] );
		$choice    = $request['switch_release_choice'] ?? 'latest';
		if ( ! in_array( $choice, array( 'latest', 'installed', 'older' ), true ) ) {
			return self::package_outcome( $type, $identifier, 'invalid_request', false );
		}
		if ( ! $confirmed ) {
			$status = self::request_boundary( fn () => $this->tracking->status( $type, $identifier, $revision ), null );

			return null === $status
				? self::package_outcome( $type, $identifier, 'source_changed', false )
				: self::package_outcome( $type, $identifier, 'switch_choose', false ) + array( 'detail' => hash( 'sha256', $nonce . '|' . $status->installed_version() ) );
		}

		$release_id      = self::bounded_release_token( is_string( $request['confirmed_release_identity'] ?? null ) ? wp_unslash( $request['confirmed_release_identity'] ) : '', 191 );
		$release_tag     = self::bounded_release_token( is_string( $request['confirmed_release_tag'] ?? null ) ? wp_unslash( $request['confirmed_release_tag'] ) : '', 128 );
		$release_version = self::bounded_release_token( is_string( $request['confirmed_release_version'] ?? null ) ? wp_unslash( $request['confirmed_release_version'] ) : '', 64 );
		$release_nonce   = is_string( $request['confirmed_release_nonce'] ?? null ) ? sanitize_text_field( wp_unslash( $request['confirmed_release_nonce'] ) ) : '';
		$older_value     = is_string( $request['confirmed_release_older'] ?? null ) ? wp_unslash( $request['confirmed_release_older'] ) : '';
		$installed_proof = self::bounded_release_token( is_string( $request['confirmed_installed_version'] ?? null ) ? wp_unslash( $request['confirmed_installed_version'] ) : '', 64 );
		$artifact_id     = self::bounded_release_token( is_string( $request['artifact_identity'] ?? null ) ? wp_unslash( $request['artifact_identity'] ) : '', 191 );
		$digest          = self::bounded_release_token( is_string( $request['artifact_sha256'] ?? null ) ? wp_unslash( $request['artifact_sha256'] ) : '', 64 );
		$release_action  = $this->confirmed_release_nonce_action( $type, $identifier, $revision, $channel, $release_id, $release_tag, $release_version, '1' === $older_value, $installed_proof, $nonce, $artifact_id, $digest );
		$older_confirmed = is_string( $request['confirm_older_release'] ?? null ) && '1' === wp_unslash( $request['confirm_older_release'] );

		if ( '' === $artifact_id || 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $digest ) || '' === $installed_proof || '' === $release_id || '' === $release_tag || '' === $release_version || '' === $release_nonce || ! in_array( $older_value, array( '0', '1' ), true ) || false === wp_verify_nonce( $release_nonce, $release_action ) ) {
			$outcome = self::package_outcome( $type, $identifier, 'release_selection_changed', false );
		} elseif ( ( '1' === $older_value ) !== $older_confirmed ) {
			$outcome = self::package_outcome( $type, $identifier, 'release_older', false );
		} else {
			$confirmed_release                      = array(
				'confirmation' => array(
					'artifact_identity' => $artifact_id,
					'artifact_sha256'   => $digest,
					'installed_version' => $installed_proof,
				),
				'identity'     => $release_id,
				'tag'          => $release_tag,
				'version'      => $release_version,
			);
			$confirmed_release['installed_version'] = $installed_proof;
			$outcome                                = self::request_boundary(
				fn (): array => $this->tracking->execute( 'enable', $type, $identifier, $revision, $channel, $older_confirmed ? $release_id : '', $older_confirmed ? $release_tag : '', $confirmed_release ),
				self::package_outcome( $type, $identifier, 'service_unavailable', false )
			);
		}
		if ( 'wordpress_failed' === $outcome['code'] ) {
			$outcome['code'] = 'switch_failed';
		} elseif ( 'management_state_uncertain' === $outcome['code'] ) {
			$outcome['code'] = 'switch_uncertain';
		}

		return $outcome;
	}

	/**
	 * Process a Release-to-Branch POST submission (branch selection, list, lookup, preflight confirmation, or confirmed return).
	 *
	 * @param array<string, mixed> $request
	 * @return array{type:string,identifier:string,code:string,successful:bool,reason?:string,check_reason?:string,detail?:string,return_branch?:string}|string
	 */
	public function process_return_post(
		string $type,
		string $identifier,
		int $revision,
		string $nonce,
		array $request
	): array|string {
		if ( '1' !== self::string_field( $request, 'confirm_return' ) ) {
			$selected_branch = self::string_field( $request, 'select_return_branch', true );
			$target_branch   = self::string_field( $request, 'target_branch', true );
			$branch_action   = sanitize_key( self::string_field( $request, 'return_branch_action' ) );
			if ( '' !== $selected_branch ) {
				if ( ! ReleaseTrackingReadService::is_valid_branch_ref( $selected_branch ) ) {
					return self::package_outcome( $type, $identifier, 'invalid_branch', false );
				}

				return self::package_outcome( $type, $identifier, 'return_branch_selected', true ) + array(
					'return_branch' => $selected_branch,
				);
			}
			if ( 'list_branches' === $branch_action ) {
				$filter      = self::string_field( $request, 'return_branch_filter', true );
				$kept_branch = '' !== $target_branch && ReleaseTrackingReadService::is_valid_branch_ref( $target_branch ) ? $target_branch : '';
				$args        = array(
					'source_view'                  => 'release_asset',
					'ran_booster_open_advanced'    => '1',
					self::RETURN_BRANCH_LIST_KEY   => '1',
					self::RETURN_BRANCH_LIST_NONCE => wp_create_nonce( $this->return_branches_nonce_action( $type, $identifier, $revision, $kept_branch ) ),
				);
				if ( '' !== $kept_branch ) {
					$args[ self::RETURN_BRANCH_QUERY_KEY ] = rawurlencode( $kept_branch );
				}
				if ( '' !== $filter ) {
					$args[ self::RETURN_BRANCH_FILTER_KEY ] = rawurlencode( $filter );
				}

				return add_query_arg( $args, self::return_url( $type, $identifier, true ) ) . '#ran-booster-advanced-source-settings';
			}
			if ( '' !== $target_branch && ! ReleaseTrackingReadService::is_valid_branch_ref( $target_branch ) ) {
				return self::package_outcome( $type, $identifier, 'invalid_branch', false );
			}
			if ( 'lookup' === $branch_action ) {
				[ 'status' => $status, 'blocker' => $blocker ] = $this->check_return_availability( $type, $identifier, $revision, check_lock: false );
				if ( '' !== $blocker || null === $status ) {
					return self::package_outcome( $type, $identifier, '' !== $blocker ? $blocker : 'unable_to_check', false )
						+ ( '' !== $target_branch ? array( 'return_branch' => $target_branch ) : array() );
				}
				$lookup = $this->return_branch_lookup_payload( $type, $identifier, $revision, $target_branch );
				if ( true === $lookup['successful'] && isset( $lookup['data']['branch'], $lookup['data']['short_commit'] ) ) {
					$lookup_code = $lookup['data']['is_default'] ? 'return_lookup_default_found' : 'return_lookup_found';

					return self::package_outcome( $type, $identifier, $lookup_code, true ) + array(
						'return_branch' => $lookup['data']['branch'],
						'detail'        => $lookup['data']['short_commit'],
					);
				}

				return self::package_outcome( $type, $identifier, $lookup['code'], false )
					+ ( '' !== $target_branch ? array( 'return_branch' => $target_branch ) : array() );
			}

			[ 'status' => $status, 'blocker' => $blocker ] = $this->check_return_availability( $type, $identifier, $revision, check_lock: true );

			return '' !== $blocker || null === $status
				? self::package_outcome( $type, $identifier, '' !== $blocker ? $blocker : 'source_changed', false )
				: self::package_outcome( $type, $identifier, 'return_choose', false ) + array(
					'detail'        => hash( 'sha256', $nonce . '|' . $status->installed_version() . '|' . $target_branch ),
					'return_branch' => $target_branch,
				);
		}

		$branch          = self::string_field( $request, 'confirmed_branch', true );
		$commit          = self::string_field( $request, 'confirmed_commit', true );
		$branch_version  = self::bounded_release_token( self::string_field( $request, 'confirmed_branch_version' ), 64 );
		$installed_proof = self::bounded_release_token( self::string_field( $request, 'confirmed_installed_version' ), 64 );
		$older_value     = self::string_field( $request, 'confirmed_branch_older' );
		$return_nonce    = sanitize_text_field( self::string_field( $request, 'confirmed_return_nonce' ) );
		$older_confirmed = '1' === self::string_field( $request, 'confirm_older_branch' );
		$return_action   = $this->confirmed_return_nonce_action( $type, $identifier, $revision, $branch, $commit, $branch_version, $installed_proof, '1' === $older_value, $nonce );

		if ( ! ReleaseTrackingReadService::is_valid_branch_ref( $branch )
			|| 1 !== preg_match( '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $commit )
			|| '' === $branch_version || '' === $installed_proof || '' === $return_nonce
			|| ! in_array( $older_value, array( '0', '1' ), true )
			|| false === wp_verify_nonce( $return_nonce, $return_action ) ) {
			return self::package_outcome( $type, $identifier, 'branch_selection_changed', false );
		}
		if ( ( '1' === $older_value ) !== $older_confirmed ) {
			return self::package_outcome( $type, $identifier, 'downgrade_blocked', false );
		}

		$confirmed_return = array(
			'branch'            => $branch,
			'commit'            => $commit,
			'branch_version'    => $branch_version,
			'installed_version' => $installed_proof,
			'allow_older'       => $older_confirmed,
		);

		return self::request_boundary(
			fn (): array => $this->tracking->execute( 'return_to_branch', $type, $identifier, $revision, confirmed_return: $confirmed_return ),
			self::package_outcome( $type, $identifier, 'service_unavailable', false )
		);
	}

	/**
	 * Process a no-JS Switch to releases check/recheck POST and build its PRG redirect URL (#1476).
	 *
	 * @param array<string, mixed>                                                                                             $request
	 * @param callable(array{type:string,identifier:string,code:string,successful:bool}, string): array<string, string>        $result_query_arguments
	 */
	public function process_switch_check_post_request( array $request, callable $result_query_arguments ): string {
		$type       = self::strict_requested_type( $request );
		$identifier = self::requested_identifier( $request );
		$channel    = array_key_exists( 'release_channel', $request ) ? self::release_channel_from( $request ) : 'stable';
		$result     = $this->process_switch_check_request( $request );
		$url        = self::return_url( '' !== $type ? $type : 'plugin', $identifier, '' !== $identifier );
		$args       = array(
			'source_view'               => 'branch',
			'ran_booster_open_advanced' => '1',
			self::SWITCH_OPEN_QUERY_KEY => '1',
		);
		if ( $result['successful'] && 'ready' === $result['code'] ) {
			FeedbackFlash::enqueue( 'release_switch_check_ready' );
		} elseif ( ! $result['successful'] || 'cooldown_active' === $result['code'] ) {
			$outcome = self::package_outcome(
				'' !== $type ? $type : 'plugin',
				$identifier,
				'cooldown_active' === $result['code'] ? 'switch_check_recent' : $result['code'],
				false
			);
			$args   += $result_query_arguments( $outcome, '' !== $channel ? $channel : 'stable' );
		}

		return add_query_arg( $args, $url ) . '#ran-booster-switch-to-releases';
	}

	/**
	 * Run the read-only Switch to releases 8-gate readiness check, persist the kept result,
	 * and return the structured outcome for HTMX fragment or no-JS PRG callers (#1476, #1604).
	 *
	 * @param array<string, mixed> $request
	 * @return array{successful:bool,code:string,data:array<string, mixed>}
	 */
	public function process_switch_check_request( array $request ): array {
		$channel = array_key_exists( 'release_channel', $request )
			? self::release_channel_from( $request )
			: 'stable';
		if ( '' === $channel ) {
			return $this->preflight_error_payload( 'invalid_request' );
		}
		$type       = self::strict_requested_type( $request );
		$identifier = self::requested_identifier( $request );
		$revision   = self::requested_revision( $request );
		$nonce      = sanitize_text_field( self::string_field( $request, '_wpnonce' ) );
		if ( '' === $type || '' === $identifier || $revision < 1 ) {
			return $this->preflight_error_payload( 'invalid_request' );
		}
		if ( ! self::can_manage_package( $type ) ) {
			return $this->preflight_error_payload( 'forbidden' );
		}
		$action = self::request_boundary( fn (): string => $this->releases->nonce_action( 'preflight', $type, $identifier, $revision, $channel ), '' );
		if ( '' === $action || ! AdminHttpTransport::verify_nonce( $nonce, $action, wp_verify_nonce( ... ) ) ) {
			return $this->preflight_error_payload( 'invalid_request' );
		}

		$status = self::request_boundary( fn (): ?ReleaseTrackingStatus => $this->tracking->status( $type, $identifier, $revision ), null );
		if ( null === $status || PackageSource::BRANCH->value !== $status->source() ) {
			$error                       = $this->preflight_error_payload( 'source_changed' );
			$error['data']['authorized'] = true;

			return $error;
		}
		if ( '1' === self::string_field( $request, 'kept_only' ) ) {
			$kept = $this->releases->read_switch_readiness_check( $type, $identifier );
			if ( null !== $kept && $kept['channel'] === $channel ) {
				return array(
					'successful' => true,
					'code'       => 'kept_only',
					'data'       => array(
						'authorized' => true,
						'status'     => $status,
						'channel'    => $channel,
						'record'     => $kept,
					),
				);
			}

			return array(
				'successful' => false,
				'code'       => 'kept_missing',
				'data'       => array(
					'authorized' => true,
					'status'     => $status,
					'channel'    => $channel,
				),
			);
		}

		$check         = self::request_boundary(
			fn (): array => $this->releases->check_switch_readiness( $type, $identifier, $revision, $channel ),
			null
		);
		$provider_code = is_string( $check['provider_code'] ?? null ) ? $check['provider_code'] : '';
		$branch        = is_string( $check['branch'] ?? null ) ? $check['branch'] : '';
		$subdirectory  = is_string( $check['subdirectory'] ?? null ) ? $check['subdirectory'] : '';
		$context_data  = array(
			'authorized'    => true,
			'status'        => $status,
			'channel'       => $channel,
			'provider_code' => $provider_code,
			'branch'        => $branch,
			'subdirectory'  => $subdirectory,
		);
		if ( null === $check || ! $check['successful'] ) {
			$error_code    = null !== $check && '' !== $check['code'] ? $check['code'] : 'unable_to_check';
			$error         = $this->preflight_error_payload( $error_code );
			$error['data'] = $context_data + $error['data'];

			return $error;
		}

		if ( true === ( $check['cooldown_active'] ?? false ) ) {
			$kept = $this->releases->read_switch_readiness_check( $type, $identifier );
			if ( null !== $kept && $kept['channel'] === $channel ) {
				return array(
					'successful' => true,
					'code'       => 'cooldown_active',
					'data'       => $context_data + array(
						'record'          => $kept,
						'cooldown_active' => true,
						'message'         => __( 'Checked just now. Showing the last check result.', 'ran-booster' ),
					),
				);
			}

			return array(
				'successful' => false,
				'code'       => 'cooldown_active',
				'data'       => $context_data + array(
					'record'          => null,
					'cooldown_active' => true,
					'message'         => __( 'Checked just now. Try again in a minute.', 'ran-booster' ),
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

		$manage_credentials_url = '' !== $provider_code && current_user_can( 'manage_options' )
			? ProviderTabLinks::link( $this->links, self::admin_page_url( 'admin.php' ), $provider_code, '&view=credentials' )
			: null;
		$readiness              = PackageStatusProjection::release_readiness(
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
				'requires_php'           => is_string( $check['requires_php'] ?? null ) ? $check['requires_php'] : '',
				'requires_wordpress'     => is_string( $check['requires_wordpress'] ?? null ) ? $check['requires_wordpress'] : '',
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
			$error         = $this->preflight_error_payload( 'unable_to_check' );
			$error['data'] = $context_data + $error['data'];

			return $error;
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
		$this->releases->save_switch_readiness_check( $type, $identifier, $record, $revision, $check_context );
		$payload = $context_data + array(
			'record'          => $record,
			'cooldown_active' => false,
			'message'         => '',
		);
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

	/** Report whether the package's provider supports bounded branch listing. */
	public function can_list_return_branches( string $provider_code ): bool {
		$checker = $this->return_branch_lister_available ?? self::$default_branch_lister_available;
		if ( '' === $provider_code || null === $checker ) {
			return false;
		}

		return (bool) self::request_boundary( static fn (): bool => $checker( $provider_code ), false );
	}

	/**
	 * List branches for a return-to-branch target via the configured provider branch lister.
	 *
	 * @return array{success: bool, status: int, data: array<string, mixed>}|null
	 */
	public function list_return_branches( string $type, string $identifier, int $revision ): ?array {
		$lister = $this->return_branch_list ?? self::$default_branch_lister;
		if ( null === $lister ) {
			return null;
		}

		return self::request_boundary(
			static fn (): array => $lister( $type, $identifier, $revision ),
			null
		);
	}

	/** Derive the target- and branch-bound nonce action for no-JS return-branch listing. */
	public function return_branches_nonce_action( string $type, string $identifier, int $revision, string $target_branch = '' ): string {
		return 'ran-booster-return-branches|' . hash( 'sha256', $type . "\0" . $identifier . "\0" . $revision . "\0" . $target_branch );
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

		return $this->return_branch_lookup_payload( $validated['type'], $validated['identifier'], $validated['revision'], $validated['target_branch'] );
	}

	/** Format the confirmation status sentence for a verified target branch lookup. */
	public function return_lookup_message( string $branch, string $short_commit, bool $is_default ): string {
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

		return $this->return_preview_payload( $validated['type'], $validated['identifier'], $validated['revision'], $validated['target_branch'], wp_create_nonce( $validated['mutation_action'] ) );
	}

	/**
	 * Project the verified branch preview and signed confirmation fields for the Return-to-Branch step.
	 *
	 * @return array{successful:true,code:string,data:ReturnOption}|SwitchError
	 */
	public function return_preview_payload( string $type, string $identifier, int $revision, string $target_branch, string $return_nonce ): array {
		$preview = self::request_boundary(
			fn () => $this->releases->preview_return_to_branch( $type, $identifier, $revision, $target_branch ),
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
		$branch_version    = self::bounded_release_token( $preview['branch_version'] ?? null, 64 );
		$installed_version = self::bounded_release_token( $preview['installed_version'] ?? null, 64 );
		$relationship      = $preview['relationship'] ?? '';
		if ( ! ReleaseTrackingReadService::is_valid_branch_ref( $branch )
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
	 * @return array{successful:true,code:string,data:SwitchOption&array{matching_release?:(SwitchOption&array{relationship:'same'|'older'})}}|SwitchError
	 */
	public function process_switch_preflight_request( array $request ): array {
		$channel = self::release_channel_from( $request );
		$choice  = $request['switch_release_choice'] ?? 'latest';
		// The Release select names one listed release; omitted, the latest eligible one is offered.
		$raw_id     = is_string( $request['release_id'] ?? null ) ? wp_unslash( $request['release_id'] ) : '';
		$raw_tag    = is_string( $request['release_tag'] ?? null ) ? wp_unslash( $request['release_tag'] ) : '';
		$chosen_id  = self::bounded_release_token( $raw_id, 191 );
		$chosen_tag = self::bounded_release_token( $raw_tag, 128 );
		if ( ! in_array( $choice, array( 'latest', 'installed', 'older' ), true ) || '' === $channel
			|| ( ( '' !== $raw_id || '' !== $raw_tag ) && ( '' === $chosen_id || '' === $chosen_tag ) ) ) {
			return $this->preflight_error_payload( 'invalid_request' );
		}
		$validated = $this->validate_preflight_request( $request, 'preflight', 'enable', $channel );
		if ( is_string( $validated ) ) {
			return $this->preflight_error_payload( $validated );
		}

		[ 'type' => $type, 'identifier' => $identifier, 'revision' => $revision ] = $validated;
		$status  = self::request_boundary( fn (): ?ReleaseTrackingStatus => $this->tracking->status( $type, $identifier, $revision ), null );
		$policy  = self::request_boundary( $this->updates_forced_off, null );
		$blocker = $this->switch_blocker( $type, $status, $policy );
		if ( '' !== $blocker || null === $status ) {
			return $this->preflight_error_payload( $blocker );
		}

		return $this->switch_choices( $type, $identifier, $revision, $channel, $status, wp_create_nonce( $validated['mutation_action'] ), $chosen_id, $chosen_tag );
	}

	/**
	 * Build signed Branch-to-Releases confirmation choices from listed release candidates.
	 *
	 * @return array{successful:true,code:string,data:SwitchOption&array{matching_release?:(SwitchOption&array{relationship:'same'|'older'})}}|SwitchError
	 */
	public function switch_choices( string $type, string $identifier, int $revision, string $channel, ReleaseTrackingStatus $status, string $enable_nonce, string $chosen_id = '', string $chosen_tag = '' ): array {
		if ( ! in_array( $channel, array( 'stable', 'prerelease' ), true ) ) {
			return $this->preflight_error_payload( 'invalid_request' );
		}
		if ( ! class_exists( ReleaseVersion::class, false ) ) {
			return $this->preflight_error_payload( 'version_comparison_unavailable' );
		}
		if ( ! $status->eligible() || '' !== ReleaseTrackingOperations::repository_blocker( $status ) ) {
			return $this->preflight_error_payload( 'source_changed' );
		}
		$listing = self::request_boundary(
			fn () => $this->managed_browser->list_candidates( $type, $identifier, $revision, $channel, true ),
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
		if ( '' === self::bounded_release_token( $installed, 64 ) || ( $listing['data']['installed_version'] ?? '' ) !== $installed ) {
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
			$id       = self::bounded_release_token( $candidate['release_id'] ?? null, 191 );
			$tag      = self::bounded_release_token( $candidate['tag'] ?? null, 128 );
			$version  = self::bounded_release_token( $candidate['version'] ?? null, 64 );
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
			$artifact_id = self::bounded_release_token( $candidate['artifact_identity'] ?? null, 191 );
			$digest      = self::bounded_release_token( $candidate['artifact_sha256'] ?? null, 64 );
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
			$bound = $this->bind_measured_switch_digest( $type, $identifier, $revision, $channel, $enable_nonce, $chosen );
			if ( ! $bound['ok'] ) {
				return $bound['error'];
			}

			return array(
				'successful' => true,
				'code'       => 'ready',
				'data'       => $bound['option'],
			);
		}
		$bound_latest = $this->bind_measured_switch_digest( $type, $identifier, $revision, $channel, $enable_nonce, $latest );
		if ( ! $bound_latest['ok'] ) {
			return $bound_latest['error'];
		}
		$latest = $bound_latest['option'];
		if ( '' !== $skipped_version && 1 === ReleaseVersion::compare( $skipped_version, $latest['release_version'] ) ) {
			$latest['fallback_message'] = $this->display->switch_fallback_message( $skipped_reason, $skipped_version );
		}
		$fallback = $match ?? $newest_older;
		if ( null !== $fallback && 'newer' === $latest['relationship'] ) {
			$bound_fallback = $this->bind_measured_switch_digest( $type, $identifier, $revision, $channel, $enable_nonce, $fallback );
			if ( $bound_fallback['ok'] ) {
				$latest['matching_release'] = $bound_fallback['option'];
			}
		}

		return array(
			'successful' => true,
			'code'       => 'ready',
			'data'       => $latest,
		);
	}

	/**
	 * When a provider listing omits pre-download artifact_sha256, inspect the selected candidate so confirmation binds the measured digest.
	 *
	 * @param SwitchOption $option
	 * @return array{ok: true, option: SwitchOption}|array{ok: false, error: SwitchError}
	 */
	private function bind_measured_switch_digest(
		string $type,
		string $identifier,
		int $revision,
		string $channel,
		string $enable_nonce,
		array $option
	): array {
		if ( '' !== $option['artifact_sha256'] ) {
			return array(
				'ok'     => true,
				'option' => $option,
			);
		}
		$preflight = self::request_boundary(
			fn (): ?ReleaseTrackingPreflight => $this->releases->inspect_candidate(
				$type,
				$identifier,
				$revision,
				$option['release_identity'],
				$option['release_tag'],
				$channel,
				true
			),
			null
		);
		if ( null === $preflight || ! $preflight->ready() ) {
			if ( null !== $preflight && 'rate_limited' === $preflight->reason_code() ) {
				return array(
					'ok'    => false,
					'error' => $this->rate_limited_payload( $this->releases->lookup_rate_limit(), null !== $this->releases->anonymous_rate_limit_provider() ),
				);
			}
			$reason = null !== $preflight ? $preflight->reason_code() : ( $this->releases->lookup_provider_failure() ?? '' );

			return array(
				'ok'    => false,
				'error' => $this->preflight_error_payload(
					null !== $preflight && '' !== $preflight->reason_code() ? 'release_unavailable' : 'unable_to_check',
					$reason,
					null !== $preflight ? $preflight->detail_text() : '',
					$type,
					$identifier
				),
			);
		}
		$measured_sha = self::bounded_release_token( $preflight->artifact_sha256, 64 );
		if ( '' === $measured_sha || 1 !== preg_match( '/\A[a-f0-9]{64}\z/D', $measured_sha )
			|| '' === $preflight->artifact_identity || ! hash_equals( $option['artifact_identity'], $preflight->artifact_identity ) ) {
			return array(
				'ok'    => false,
				'error' => $this->preflight_error_payload( 'invalid_release_assets' ),
			);
		}
		$option['artifact_sha256']         = $measured_sha;
		$option['confirmed_release_nonce'] = wp_create_nonce(
			$this->confirmed_release_nonce_action(
				$type,
				$identifier,
				$revision,
				$channel,
				$option['release_identity'],
				$option['release_tag'],
				$option['release_version'],
				'older' === $option['relationship'],
				$option['installed_version'],
				$enable_nonce,
				$option['artifact_identity'],
				$measured_sha
			)
		);

		return array(
			'ok'     => true,
			'option' => $option,
		);
	}

	/**
	 * Resolve a stored package's provider code and unambiguous credential ID for closed Core links.
	 *
	 * @return array{provider: string, credential_id: ?string}
	 */
	public function resolve_package_credential_context( string $type, string $identifier, string $fallback_provider = '' ): array {
		$resolved = '' !== $type && '' !== $identifier && null !== $this->package_credential_context
			? self::request_boundary( fn (): ?array => ( $this->package_credential_context )( $type, $identifier ), null )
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

	/** Evaluate local blockers preventing a Branch-to-Releases switch. */
	public function switch_blocker( string $type, ?ReleaseTrackingStatus $status, ?bool $policy ): string {
		$basic = match ( true ) {
			! self::can_manage_package( $type ) => 'forbidden',
			null === $status || null === $policy => 'unable_to_check',
			PackageSource::BRANCH->value !== $status->source() || ! $status->eligible() => 'source_changed',
			$policy => 'policy_forced_off',
			'disabled' === $status->deployment_policy() => 'policy_disabled',
			default => '',
		};
		if ( '' !== $basic ) {
			return $basic;
		}
		$unresolved = self::request_boundary(
			fn (): bool => $this->releases->has_unresolved_attempt( $type, $status->identifier() ),
			null
		);

		return null === $unresolved ? 'unable_to_check' : ( $unresolved ? 'operation_in_progress' : '' );
	}

	/** Evaluate local blockers preventing a Release-to-Branch return. */
	public function return_blocker( string $type, ?ReleaseTrackingStatus $status, ?bool $policy, bool $provider_available = true, bool $check_lock = true ): string {
		$lock_blocker = $check_lock ? $this->return_lock_blocker() : '';

		return match ( true ) {
			! self::can_manage_package( $type ) => 'forbidden',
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

	/** Whether a closed outcome code renders as a top-level admin notice rather than inside the disclosure panel. */
	public static function is_top_level_switch_outcome( string $code ): bool {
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

	/** Whether a closed code represents an inline confirmation or lookup state rather than a standalone notice. */
	public static function is_switch_confirmation_code( string $code ): bool {
		return in_array( $code, array( 'switch_choose', 'return_choose', 'return_lookup_found', 'return_lookup_default_found', 'return_branch_selected' ), true );
	}

	/** Whether an outcome routes to the Return-to-Branch panel notice slot instead of the top release pane notice slot. */
	public static function is_return_panel_code( string $code, string $return_branch ): bool {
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

	/** Validate an opaque bounded release token free of control characters and sanitizer mutations. */
	public static function bounded_release_token( mixed $value, int $max_bytes ): string {
		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > $max_bytes || 1 === preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
			return '';
		}

		return sanitize_text_field( $value ) === $value ? $value : '';
	}

	/**
	 * Execute a release-management callback inside an output-buffered exception boundary.
	 *
	 * @template TResult
	 * @template TFailure
	 * @param callable(): TResult $operation
	 * @param TFailure            $failure
	 * @return TResult|TFailure
	 */
	public static function request_boundary( callable $operation, mixed $failure ): mixed {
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
	public static function string_field( array $request, string $key, bool $trim = false ): string {
		$value = is_string( $request[ $key ] ?? null ) ? wp_unslash( $request[ $key ] ) : '';

		return $trim ? trim( $value ) : $value;
	}

	/** Whether the current administrator holds both Booster management and package update capabilities. */
	public static function can_manage_package( string $type ): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'plugin' === $type ? 'update_plugins' : 'update_themes' );
	}

	/** @param array<string, mixed> $request */
	public static function strict_requested_type( array $request ): string {
		$type = is_string( $request['expected_type'] ?? null ) ? sanitize_key( wp_unslash( $request['expected_type'] ) ) : '';

		return in_array( $type, array( 'plugin', 'theme' ), true ) ? $type : '';
	}

	/** @param array<string, mixed> $request */
	public static function requested_identifier( array $request ): string {
		$identifier = is_string( $request['expected_identifier'] ?? null )
			? sanitize_text_field( wp_unslash( $request['expected_identifier'] ) )
			: '';

		return strlen( $identifier ) <= 255 ? $identifier : '';
	}

	/**
	 * Parse a strictly positive canonical source revision from a request payload, returning 0 otherwise.
	 *
	 * @param array<string, mixed> $request
	 */
	public static function requested_revision( array $request ): int {
		$value = $request['expected_source_revision'] ?? null;
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}
		if ( ! is_string( $value ) ) {
			return 0;
		}

		$value  = wp_unslash( $value );
		$parsed = 1 === preg_match( '/\A[1-9][0-9]*\z/D', $value ) ? filter_var( $value, FILTER_VALIDATE_INT ) : false;

		return false !== $parsed && $parsed > 0 ? $parsed : 0;
	}

	/** @param array<string, mixed> $request */
	public static function release_channel_from( array $request ): string {
		$channel = is_string( $request['release_channel'] ?? null ) ? sanitize_key( wp_unslash( $request['release_channel'] ) ) : '';

		return in_array( $channel, array( 'stable', 'prerelease' ), true ) ? $channel : '';
	}

	/** @return array{type:string,identifier:string,code:string,successful:bool} */
	public static function package_outcome( string $type, string $identifier, string $code, bool $successful ): array {
		return array(
			'type'       => in_array( $type, array( 'plugin', 'theme' ), true ) ? $type : 'plugin',
			'identifier' => strlen( $identifier ) <= 255 ? $identifier : '',
			'code'       => $code,
			'successful' => $successful,
		);
	}

	/** Build the canonical Plugins or Themes list or settings URL for PRG redirects. */
	public static function return_url( string $type, string $identifier, bool $settings ): string {
		$page = 'plugin' === $type ? 'ran-booster-plugins' : 'ran-booster-themes';
		$args = array( 'page' => $page );
		if ( $settings && '' !== $identifier ) {
			$args['package'] = $identifier;
		}

		return add_query_arg( $args, self::admin_page_url( 'admin.php' ) );
	}

	/** Build a network-aware WordPress admin URL for a relative path. */
	public static function admin_page_url( string $path ): string {
		return is_multisite() ? network_admin_url( $path ) : admin_url( $path );
	}

	/** Fail closed to true when checking site-level update locks for display rendering. */
	public function updates_forced_off_for_display(): bool {
		return self::request_boundary( $this->updates_forced_off, true );
	}

	/**
	 * @param array<string, mixed> $request
	 * @return array{type:string,identifier:string,revision:int,nonce:string,mutation_action:string}|string
	 */
	private function validate_preflight_request( array $request, string $preflight_op, string $mutation_op, string $channel = '' ): array|string {
		$type       = self::strict_requested_type( $request );
		$identifier = self::requested_identifier( $request );
		$revision   = self::requested_revision( $request );
		$nonce      = sanitize_text_field( self::string_field( $request, '_wpnonce' ) );
		if ( '' === $type || '' === $identifier || $revision < 1 ) {
			return 'invalid_request';
		}
		if ( ! self::can_manage_package( $type ) ) {
			return 'forbidden';
		}
		$mutation_action = self::request_boundary( fn (): string => $this->releases->nonce_action( $mutation_op, $type, $identifier, $revision ), '' );
		$action          = self::request_boundary( fn (): string => $this->releases->nonce_action( $preflight_op, $type, $identifier, $revision, $channel ), '' );
		if ( '' === $mutation_action || '' === $action || '' === $nonce || false === wp_verify_nonce( $nonce, $action ) ) {
			return 'invalid_request';
		}

		return compact( 'type', 'identifier', 'revision', 'nonce', 'mutation_action' );
	}

	/** @return array{successful:true,code:string,data:ReturnLookupResult}|SwitchError */
	private function return_branch_lookup_payload( string $type, string $identifier, int $revision, string $target_branch ): array {
		$lookup = self::request_boundary(
			fn () => $this->releases->lookup_return_branch( $type, $identifier, $revision, $target_branch ),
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
		if ( ! ReleaseTrackingReadService::is_valid_branch_ref( $branch ) || '' === $commit || '' === $short_commit ) {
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
		$target_branch = self::string_field( $request, 'target_branch', true );
		if ( '' !== $target_branch && ! ReleaseTrackingReadService::is_valid_branch_ref( $target_branch ) ) {
			return $this->preflight_error_payload( 'invalid_branch' );
		}

		[ 'status' => $status, 'blocker' => $blocker ] = $this->check_return_availability( $validated['type'], $validated['identifier'], $validated['revision'], $check_lock );
		if ( '' !== $blocker || null === $status ) {
			return $this->preflight_error_payload( '' !== $blocker ? $blocker : 'unable_to_check' );
		}

		return $validated + array( 'target_branch' => $target_branch );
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

	/** @return array{status:?ReleaseTrackingStatus,blocker:string} */
	private function check_return_availability( string $type, string $identifier, int $revision, bool $check_lock = true ): array {
		$status = self::request_boundary( fn (): ?ReleaseTrackingStatus => $this->tracking->status( $type, $identifier, $revision ), null );
		$policy = self::request_boundary( $this->updates_forced_off, null );
		$avail  = self::request_boundary( fn (): bool => $this->releases->return_provider_available( $type, $identifier ), false );

		return array(
			'status'  => $status,
			'blocker' => $this->return_blocker( $type, $status, $policy, $avail, $check_lock ),
		);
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

	private function confirmed_release_nonce_action( string $type, string $identifier, int $revision, string $channel, string $release_identity, string $release_tag, string $release_version, bool $older, string $installed_proof, string $enable_nonce, string $artifact_id, string $digest ): string {
		$facts   = array( $type, $identifier, $revision, $channel, $release_identity, $release_tag, $release_version, $older, $installed_proof, $enable_nonce, $artifact_id, $digest );
		$payload = wp_json_encode( $facts );

		return 'ran-booster-older-switch-' . hash( 'sha256', is_string( $payload ) ? $payload : '' );
	}

	private function confirmed_return_nonce_action( string $type, string $identifier, int $revision, string $branch, string $commit, string $branch_version, string $installed_version, bool $is_older, string $return_nonce ): string {
		$payload = wp_json_encode( array( $type, $identifier, $revision, $branch, $commit, $branch_version, $installed_version, $is_older, $return_nonce ) );

		return 'ran-booster-return-branch-' . hash( 'sha256', is_string( $payload ) ? $payload : '' );
	}
}
