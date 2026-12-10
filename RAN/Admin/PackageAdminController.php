<?php

declare(strict_types=1);

namespace RAN\Admin;

use InvalidArgumentException;
use LogicException;
use RAN\Dashboard;
use RAN\Deployment\DeploymentCheckFailure;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Deployment\PackageMutationGuard;
use RAN\InvalidPackageSubdirectory;
use RAN\Package;
use RAN\PackageFolderMismatch;
use RAN\PackageOperation;
use RAN\PackageOperationService;
use RAN\PackageRepositoryChangeRejected;
use RAN\PackageSource;
use RAN\RepositoryProvider\{InvalidProviderCode, ProviderFailure, ProviderRegistry, UnknownProvider, UnsupportedProviderCapability};
use RAN\Storage\{PackageStorageFailure, PluginRepository, ThemeRepository};
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;
use Throwable;
use WP_Error;

/** @internal Core package-mutation request and signed-feedback owner. */
final class PackageAdminController {

	/** Provider answers that mean "try later", not "this repository is wrong". */
	private const TRANSIENT_LOOKUP_CODES = array( 429, 502, 503, 504 );

	/** Browser-submitted package snapshot fields decoded once at the HTTP boundary before PackageOperation::from_input(). */
	private const EXPECTED_PACKAGE_FIELDS = array(
		'expected_provider',
		'expected_provider_repository_id',
		'expected_repository',
		'expected_branch',
		'expected_credential_id',
		'expected_subdirectory',
		'expected_private',
		'expected_package_slug',
		'expected_deployment_policy',
		'expected_source',
		'expected_adoption_token',
		'expected_source_revision',
	);

	public function __construct(
		private ?PackageOperationService $operations = null,
		private ?PackageRepositoryRequestResolver $repositories = null,
		private ?PluginRepository $plugins = null,
		private ?ThemeRepository $themes = null,
		private ?ProviderRegistry $providers = null,
		private ?DeploymentAdminPresenter $deployments = null,
		private ?BulkPackageActionService $bulk_actions = null,
		private ?\RAN\PackageRemoval\PackageRemovalService $removals = null,
		private ?PublicRepositoryLookupProfileStore $public_lookup_profiles = null,
		private ?RepositoryPickerController $repository_picker = null
	) {
	}

	/** @param array<string, mixed> $request */

	public function manage( Dashboard $dashboard, string $action, array $request, bool $post_request ): bool|string {

		if ( ! $post_request ) {
			return false;
		}
		if ( in_array( $action, array( 'recover-plugin', 'recover-theme' ), true ) ) {
			return $this->recover( $dashboard, $action, $request );
		}
		$capabilities = match ( $action ) {
			'install-plugin' => array( 'install_plugins' ),
			'install-theme' => array( 'install_themes' ),
			'edit-plugin', 'update-plugin', 'unlink-plugin' => array( 'update_plugins' ),
			'edit-theme', 'update-theme', 'unlink-theme' => array( 'update_themes' ),
			'unlink-delete-plugin' => array( 'update_plugins', 'delete_plugins', 'activate_plugins' ),
			'unlink-delete-theme' => array( 'update_themes', 'delete_themes' ),
			default => array(),
		};
		if ( array() === $capabilities ) {
			return false;
		}
		foreach ( $capabilities as $capability ) {
			if ( ! current_user_can( $capability ) ) {
				wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'ran-booster' ) );
			}
		}

		check_admin_referer( $action );
		if ( in_array( $action, array( 'install-plugin', 'install-theme' ), true ) ) {
			$package_type = 'install-plugin' === $action ? 'plugin' : 'theme';
			PackagePagePresenter::record_install_subdirectory_error( $package_type, null );
			PackagePagePresenter::record_install_lookup_result( $package_type, null );
			if ( $this->enabled( $request, 'lookup' )
				|| ( is_string( $request['select_repository'] ?? null ) && '' !== trim( wp_unslash( $request['select_repository'] ) ) ) ) {
				$this->handle_no_js_lookup( $package_type, $request );
				return false;
			}
		}
		// Only a skipped provider re-check set below may carry this marker; never the browser.
		unset( $request['repository_check_skipped'], $request['repository_check_rate_limit'], $request['connect_verified'] );
		$reinstall = in_array( $action, array( 'edit-plugin', 'edit-theme' ), true )
			&& $this->enabled( $request, 'reinstall_after_save' );
		if ( $reinstall ) {
			check_admin_referer( str_replace( 'edit-', 'update-', $action ), '_ran_booster_reinstall_nonce' );
		}
		try {
			PackageMutationGuard::assert_admin_action_allowed( $action, $request );
		} catch ( RuntimeException $failure ) {
			$dashboard->add_failure_message(
				new WP_Error( 'ran_booster_unsupported_package_operation', $failure->getMessage(), self::failure_feedback( $action ) ),
				$failure,
				array(
					'operation' => $action,
					'step'      => 'package_mutation_guard',
				)
			);
			return false;
		}
		$stored_package = null;
		if ( in_array( $action, array( 'edit-plugin', 'edit-theme' ), true ) ) {
			$stored_package = $this->stored_package_with_available_provider( $dashboard, $action, $request );
			if ( ! $stored_package instanceof Package ) {
				return false;
			}
		}
		$connect = null;
		if ( in_array( $action, array( 'install-plugin', 'install-theme' ), true )
			&& is_string( $request['connect'] ?? null ) && '' !== $request['connect'] ) {
			$connect = $this->admit_connect( $dashboard, $action, $request );
			if ( null === $connect ) {
				return false;
			}
			$request = $connect['request'];
		}
		if ( in_array( $action, array( 'install-plugin', 'install-theme', 'edit-plugin', 'edit-theme' ), true ) ) {
			// Choosing a saved credential needs secret authority; a package keeps its own under its capabilities (#1318).
			if ( PackageRepositoryRequestResolver::chooses_credential( $request, $stored_package )
				&& ! CredentialAuthority::held() ) {
				$dashboard->add_message( new WP_Error( 'ran_booster_credential_authority_missing', __( 'You do not have permission to choose a repository credential. Nothing was saved.', 'ran-booster' ), self::failure_feedback( $action ) ) );
				return false;
			}
			$request = $this->resolve( $dashboard, $action, $request, $stored_package );
			if ( null === $request ) {
				return false;
			}
		}
		if ( null !== $connect ) {
			// A confirmed older build must match the exact blocked commit and the current branch head; if the branch moved, fail closed so the downgrade check runs again (#903).
			$resolved_ref = is_string( $request['resolved_ref'] ?? null ) ? $request['resolved_ref'] : '';
			if ( '' !== $connect['older_commit']
				&& 1 === preg_match( '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $resolved_ref )
				&& hash_equals( $connect['older_commit'], $resolved_ref ) ) {
				$request['selected_commit'] = $connect['older_commit'];
			}
			$request['connect_verified'] = $connect['identifier'];
		}
		foreach ( self::EXPECTED_PACKAGE_FIELDS as $field ) {
			if ( is_string( $request[ $field ] ?? null ) ) {
				$request[ $field ] = wp_unslash( $request[ $field ] );
			}
		}

		return $dashboard->post_package_operation( $action, $request );
	}

	/** @param array<string, mixed> $request */
	private function recover( Dashboard $dashboard, string $action, array $request ): bool|string {
		$type = 'recover-plugin' === $action ? 'plugin' : 'theme';
		if ( ! current_user_can( 'update_' . $type . 's' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to manage this package.', 'ran-booster' ) );
		}
		try {
			$unregistered = 'unregistered' === ( $request['recovery_mode'] ?? null );
			$fields       = array();
			foreach ( array( 'identifier', 'adoption_token', 'digest' ) as $field ) {
				if ( ! is_string( $request[ $field ] ?? null ) || '' === $request[ $field ] ) {
					throw new InvalidArgumentException( 'The recovery confirmation is incomplete.' );
				}
				$fields[ $field ] = wp_unslash( $request[ $field ] );
			}
			$installed_digest = '';
			if ( ! $unregistered ) {
				if ( ! is_string( $request['installed_digest'] ?? null ) || '' === $request['installed_digest'] ) {
					throw new InvalidArgumentException( 'The recovery confirmation is incomplete.' );
				}
				$installed_digest = wp_unslash( $request['installed_digest'] );
			}
			check_admin_referer(
				$unregistered
					? self::unregistered_recovery_action( $type, $fields['identifier'], $fields['adoption_token'], $fields['digest'] )
					: self::recovery_action( $type, $fields['identifier'], $fields['adoption_token'], $fields['digest'], $installed_digest )
			);
			if ( '1' !== ( $request['confirm_package_removal'] ?? null ) ) {
				throw new InvalidArgumentException( 'Confirm that Booster should stop managing this exact package.' );
			}
			$removals = $this->removals ?? throw new LogicException( 'Recovery is unavailable.' );
			if ( $unregistered ) {
				$folder_absent = $removals->recover_unregistered( $type, $fields['identifier'], $fields['adoption_token'], $fields['digest'] );
				$result        = $folder_absent ? 'unlink-absent' : 'unlink-on-disk';
				return add_query_arg(
					array(
						'page'                      => 'ran-booster-' . $type . 's',
						'ran_booster_result'        => $result,
						'ran_booster_package'       => rawurlencode( $fields['identifier'] ),
						'_ran_booster_notice_nonce' => wp_create_nonce( 'ran-booster-package-success|' . $type . '|' . $result . '|' . $fields['identifier'] ),
					),
					is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' )
				);
			}
			$removals->recover( $type, $fields['identifier'], $fields['adoption_token'], $fields['digest'], $installed_digest );
			return add_query_arg(
				array(
					'page'                      => 'ran-booster-' . $type . 's-create',
					'connect'                   => rawurlencode( $fields['identifier'] ),
					'ran_booster_result'        => 'unlink',
					'ran_booster_package'       => rawurlencode( $fields['identifier'] ),
					'_ran_booster_notice_nonce' => wp_create_nonce( 'ran-booster-package-success|' . $type . '|unlink|' . $fields['identifier'] ),
				),
				is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' )
			);
		} catch ( Throwable $failure ) {
			$dashboard->add_failure_message( new WP_Error( 'ran_booster_recovery_failed', __( 'Booster could not confirm safe management removal. Refresh this page and review the current management and operation state before trying again.', 'ran-booster' ), self::failure_feedback( $action ) ), $failure, array( 'step' => 'package_recovery' ) );
		}
		return false;
	}

	public static function recovery_action( string $type, string $identifier, string $token, string $digest, string $installed_digest ): string {
		return 'ran-booster-recover|' . hash( 'sha256', http_build_query( array( $type, $identifier, $token, $digest, $installed_digest ), '', '&', PHP_QUERY_RFC3986 ) );
	}

	public static function unregistered_recovery_action( string $type, string $identifier, string $token, string $digest ): string {
		return 'ran-booster-recover-unregistered|' . hash( 'sha256', http_build_query( array( $type, $identifier, $token, $digest ), '', '&', PHP_QUERY_RFC3986 ) );
	}

	/** @param array<string, mixed> $request */
	public function manage_bulk(
		Dashboard $dashboard,
		string $action,
		array $request,
		bool $post_request
	): ?string {

		if ( ! $post_request || ! in_array( $action, array( 'bulk-plugin', 'bulk-theme' ), true ) ) {
			return null;
		}
		$type       = 'bulk-plugin' === $action ? 'plugin' : 'theme';
		$request    = wp_unslash( $request );
		$operation  = is_string( $request['bulk_action'] ?? null ) ? sanitize_key( $request['bulk_action'] ) : BulkPackageAction::QUEUE_UPDATE;
		$capability = 'plugin' === $type
			? match ( $operation ) {
				BulkPackageAction::ACTIVATE_PLUGINS => 'activate_plugins',
				BulkPackageAction::DEACTIVATE_PLUGINS => 'deactivate_plugins',
				default => 'update_plugins',
			}
			: 'update_themes';
		if ( ! current_user_can( $capability ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to manage these packages.', 'ran-booster' ) );
		}
		check_admin_referer( $action );
		$selected = is_array( $request['identifiers'] ?? null )
			? min( count( $request['identifiers'] ), BulkPackageAction::MAX_IDENTIFIERS )
			: 0;
		try {

			if ( null === $this->bulk_actions ) {
				throw new RuntimeException( 'Bulk package actions are unavailable.' );
			}

			$result = $this->bulk_actions->execute( BulkPackageAction::from_input( $type, $request ) );
		} catch ( InvalidArgumentException $failure ) {
			\RAN\Logging\BoosterLogger::log_exception(
				'bulk package action rejected',
				$failure,
				array(
					'operation' => $operation,
					'step'      => 'bulk_package_action',
				)
			);
			$result = BulkPackageResult::error( $operation, $selected, 'invalid_request' );
		} catch ( BulkPackageActionFailure $failure ) {
			\RAN\Logging\BoosterLogger::log_exception(
				'bulk package action failed',
				$failure,
				array(
					'operation'    => $operation,
					'outcome_code' => $failure->reason,
					'step'         => 'bulk_package_action',
				)
			);
			$result = BulkPackageResult::error( $operation, $selected, $failure->reason );
		} catch ( Throwable $failure ) {
			\RAN\Logging\BoosterLogger::log_exception( 'bulk package action failed', $failure, array( 'step' => 'bulk_package_action' ) );
			$result = BulkPackageResult::error( $operation, $selected, 'unavailable' );
		}

		return $dashboard->bulk_package_redirect( $type, $result );
	}

	/**
	 * @param array<string, mixed>  $request
	 * @param array<string, string> $list_arguments
	 * @param \Closure(WP_Error|array<string, mixed>, array<string, string>): void $add_context_message
	 */
	public function perform(
		Dashboard $dashboard,
		string $action,
		array $request,
		array $list_arguments,
		\Closure $add_context_message
	): bool|string {
		try {
			if ( null === $this->operations ) {
				throw new LogicException( 'Package operations are not configured.' );
			}
			$operation = PackageOperation::from_input( $action, $request );
			$readopt   = 'unlink' === $operation->operation
				&& $this->enabled( $request, 'readopt' )
				&& PackageStatusProjection::can_readopt( $operation->package_type )
				? $this->capture_readopt_target( $operation )
				: null;
			$reinstall = 'edit' === $operation->operation
				&& $this->enabled( $request, 'reinstall_after_save' );
			// Only admit_connect() sets this, after manage() drops any browser-supplied copy.
			$connect = 'install' === $operation->operation && is_string( $request['connect_verified'] ?? null ) ? $request['connect_verified'] : null;
			$result  = null === $connect
				? $this->operations->execute( $operation )
				: $this->operations->connect( $operation, $connect, $this->connect_ready( $operation, $connect ) );
			if ( $reinstall && 'edited' === ( $result['status'] ?? null ) && ( $result['package'] ?? null ) instanceof Package ) {
				$dashboard->mark_package_edit_saved();
				$dashboard->add_message(
					array(
						'type'    => 'info',
						'message' => __( 'Package settings were saved before the reinstall.', 'ran-booster' ),
					)
				);
				// The reinstall owns any failure from here, including a saved package it cannot reinstall.
				$action    = 'update-' . $operation->package_type;
				$operation = PackageOperation::update_from_saved_package( $operation, $result['package'] );
				$result    = $this->operations->execute( $operation );
			}
		} catch ( PackageStorageFailure $failure ) {
			status_header( 400 );
			$dashboard->add_failure_message(
				new WP_Error( $failure->get_diagnostic_id(), $failure->getMessage(), array( 'recovery_required' => $failure->is_recovery_required() ) + self::failure_feedback( $action ) ),
				$failure,
				array(
					'operation' => $action,
					'step'      => 'package_storage',
				)
			);
			return false;
		} catch ( DeploymentStorageFailure $failure ) {
			return null !== $failure->get_active_correlation_id()
				? $this->active_deployment( $dashboard, $failure, $action )

				: $this->manual_failure( $dashboard, $add_context_message, $failure, $action );
		} catch ( PackageRepositoryChangeRejected ) {
			status_header( 409 );
			$add_context_message(
				new WP_Error( 'ran_booster_package_repository_change_rejected', __( 'To use a different Git provider or repository, stop managing this package and adopt it again.', 'ran-booster' ), self::failure_feedback( $action ) ),
				array(
					'operation' => $action,
					'step'      => 'package_repository_change',
				)
			);
			return false;
		} catch ( PackageFolderMismatch $failure ) {
			return $this->folder_mismatch( $action, $failure, $add_context_message );
		} catch ( DeploymentCheckFailure $failure ) {
			// Refused before admission with a closed code whose copy exists; nothing was recorded.
			return $this->coded_refusal( $action, $failure->outcome_code, $add_context_message );
		} catch ( Throwable $failure ) {

			return $this->manual_failure( $dashboard, $add_context_message, $failure, $action );
		}

		$install_another    = 'install' === $operation->operation && $this->enabled( $request, 'install_another' );
		$return_to_settings = $reinstall || ( 'update' === $operation->operation && $this->enabled( $request, 'return_to_settings' ) );
		$status             = $result['status'] ?? null;
		$branch_installed   = 'edit' === $operation->operation && 'succeeded' === $status;
		if ( ( 'edited' === $status || $branch_installed ) && ( $result['package'] ?? null ) instanceof Package ) {
			$package = $result['package'];
			\RAN\Logging\BoosterLogger::log(
				'package settings saved',
				array(
					'event'        => 'package_settings_saved',
					'operation'    => $action,
					'outcome_code' => $branch_installed ? 'branch_installed' : 'edited',
					'package_slug' => (string) $package->get_slug(),
					'provider'     => (string) $package->get_provider_code(),
					'source'       => $package->get_source()->value,
					'step'         => 'package_settings',
				)
			);
		}
		if ( 'already-managed' === $status && ( $result['package'] ?? null ) instanceof Package ) {

			return $this->success_redirect( $operation, $result['package'], $list_arguments, false, true, 'already-managed' );
		}
		if ( null !== $connect && in_array( $status, array( 'succeeded', 'linked' ), true ) && ( $result['package'] ?? null ) instanceof Package ) {
			\RAN\Logging\BoosterLogger::log(
				'package connected',
				array(
					'event'        => 'package_connected',
					'operation'    => $action,
					'outcome_code' => 'linked' === $status ? 'connected_link_only' : 'connected_replaced',
					'step'         => 'package_connect',
				)
			);

			return $this->success_redirect( $operation, $result['package'], $list_arguments, false, true, 'linked' === $status ? 'connect-unchanged' : 'connect' );
		}
		if ( null !== $connect && 'failed' === $status && DeploymentOutcome::CODE_DOWNGRADE_BLOCKED === ( $result['outcome_code'] ?? null ) ) {
			// Stopped before any file changed: the form asks for the database-backup confirmation pinned to this exact commit (#903).
			status_header( 409 );
			$blocked_commit = is_string( $result['resolved_ref'] ?? null ) ? $result['resolved_ref'] : '';
			PackagePagePresenter::record_connect_older( $operation->package_type, $blocked_commit );
			return false;
		}
		if ( in_array( $status, array( 'succeeded', 'edited', 'linked' ), true ) && ( $result['package'] ?? null ) instanceof Package ) {

			$check_skipped = 'edited' === $status ? match ( $request['repository_check_skipped'] ?? null ) {
				'1' => 'edit-unverified',
				'rate_limited' => 'edit-rate-limited',
				default => null,
			} : null;

			// A saved package runs its non-blocking readiness check on the settings page it returns to,
			// including after an automatic branch-change install (Save and check) or when Updates = Disabled
			// skipped the blocking pre-save lookup; only a rate-limited or unreachable pre-save fallback
			// (or an explicit Save and reinstall) skips the follow-up check.
			$check_source  = ( 'edited' === $status || ( $branch_installed && ! $reinstall ) ) && null === $check_skipped;
			$check_branch  = $check_source && PackageSource::BRANCH === $result['package']->get_source();
			$check_release = $check_source && PackageSource::RELEASE_ASSET === $result['package']->get_source();

			// Only stored_repository_fallback() sets these facts; manage() drops any browser-supplied copy.
			$carried    = $request['repository_check_rate_limit'] ?? null;
			$code       = is_array( $carried ) ? ( $carried['code'] ?? null ) : null;
			$retry_at   = is_array( $carried ) ? ( $carried['retry_at'] ?? null ) : null;
			$rate_limit = 'edit-rate-limited' === $check_skipped && is_string( $code ) && ( null === $retry_at || is_int( $retry_at ) )
				? array(
					'code'     => $code,
					'retry_at' => $retry_at,
				)
				: null;

			$result_operation = $branch_installed
				? ( $reinstall ? 'update' : 'edit-installed' )
				: $check_skipped;

			return $this->success_redirect( $operation, $result['package'], $list_arguments, $install_another, $return_to_settings || 'edited' === $status, $result_operation, $check_branch, $rate_limit, $check_release );
		}
		if ( in_array( $status, array( 'unlinked', 'deleted' ), true ) ) {

			return $this->success_redirect(
				$operation,
				(string) $operation->identifier,
				$list_arguments,
				readopt: 'unlinked' === $status ? $readopt : null
			);
		}
		if ( 'conflict' === $status ) {
			status_header( 409 );
			$message = __( 'Package settings changed after this page was loaded. No settings were saved. Review the refreshed current settings, then resubmit your attempted changes.', 'ran-booster' );

			$add_context_message(
				new WP_Error( 'ran_booster_package_edit_conflict', $message, self::failure_feedback( $action ) ),
				array(
					'operation'    => $operation->operation,
					'package_type' => $operation->package_type,
					'step'         => 'package_edit_conflict',
				)
			);
			return false;
		}
		if ( 'failed' === $status && array_key_exists( 'correlation_id', $result ) ) {
			$deployment_action = 'edit' === $operation->operation ? 'update-' . $operation->package_type : $action;

			return $this->terminal_deployment_failure( $dashboard, $add_context_message, $result, $deployment_action, $operation );
		}
		if ( 'failed' === $status && is_string( $result['outcome_code'] ?? null ) ) {
			if ( 'install' === $operation->operation ) {
				return $this->coded_refusal( $action, $result['outcome_code'], $add_context_message );
			}

			$this->removal_failure( $operation, $result['outcome_code'], $add_context_message );
			return false;
		}

		return $this->manual_failure( $dashboard, $add_context_message, null, $action );
	}

	/** @return array{operation: string, identifier: string}|null */
	public function add_success_notice( Dashboard $dashboard, string $type ): ?array {
		foreach ( array( 'ran_booster_result', 'ran_booster_package', '_ran_booster_notice_nonce' ) as $key ) {
			if ( ! isset( $_GET[ $key ] ) || ! is_scalar( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The complete marker is verified below.
				return null;
			}
		}
		$operation  = sanitize_key( wp_unslash( (string) $_GET['ran_booster_result'] ) );
		$identifier = sanitize_text_field( wp_unslash( (string) $_GET['ran_booster_package'] ) );
		$nonce      = wp_unslash( (string) $_GET['_ran_booster_notice_nonce'] );
		// The provider code and retry time are signed with the result, so a changed or added value fails verification.
		$retry = self::requested_retry();
		if ( ! in_array( $operation, array( 'install', 'update', 'edit', 'edit-installed', 'edit-unverified', 'edit-rate-limited', 'unlink', 'unlink-absent', 'unlink-on-disk', 'unlink-and-delete', 'already-managed', 'connect', 'connect-unchanged' ), true )
			|| false === wp_verify_nonce( $nonce, self::success_nonce_action( $type, $operation, $identifier, $retry ) ) ) {
			return null;
		}
		// The label comes from the registry at display time; rate_limit_html() escapes it.
		$rate_limit   = null === $retry ? null : array(
			'provider' => $this->providers?->metadata()[ $retry['code'] ]->label ?? '',
			'retry_at' => $retry['retry_at'],
		);
		$rate_limited = 'edit-rate-limited' === $operation;
		if ( $rate_limited || 'edit-unverified' === $operation ) {
			$dashboard->add_message(
				array(
					'type'     => 'warning',
					'feedback' => 'package_edit_unverified',
					'message'  => $rate_limited
						? esc_html__( 'Your settings were saved using the repository details Booster already had.', 'ran-booster' ) . ' ' . ProviderFailure::rate_limit_html( $rate_limit )
						: __( "Your settings were saved using the stored repository details. Booster couldn't recheck them with the Git provider.", 'ran-booster' ),
				)
			);
			return array(
				'operation'  => 'edit',
				'identifier' => $identifier,
			);
		}
		if ( in_array( $operation, array( 'unlink-absent', 'unlink-on-disk' ), true ) ) {
			$slug = PackageDirectory::installed_slug( $type, $identifier );
			$slug = '' !== $slug ? $slug : $identifier;
			if ( 'unlink-absent' === $operation ) {
				$dashboard->add_message(
					array(
						'type'     => 'success',
						'feedback' => 'package_unlink_absent',
						'message'  => sprintf(
							/* translators: %s: package folder slug. */
							__( 'Booster stopped managing %s. You can install it again.', 'ran-booster' ),
							$slug
						),
					)
				);
			} else {
				$dashboard->add_message(
					array(
						'type'     => 'warning',
						'feedback' => 'package_unlink_on_disk',
						'message'  => esc_html(
							sprintf(
								/* translators: %s: package folder slug. */
								__( 'Booster stopped managing %s without deleting files. Remove its folder from disk before reinstalling.', 'ran-booster' ),
								$slug
							)
						),
					)
				);
			}

			return compact( 'operation', 'identifier' );
		}
		if ( 'already-managed' === $operation ) {
			$dashboard->add_message(
				array(
					'type'     => 'warning',
					'feedback' => 'package_already_managed',
					'message'  => sprintf(
						/* translators: %s: package type, such as Plugin or Theme. */
						__( '%s is already installed and managed by Booster. No package settings were changed.', 'ran-booster' ),
						'plugin' === $type ? __( 'Plugin', 'ran-booster' ) : __( 'Theme', 'ran-booster' )
					),
				)
			);

			return compact( 'operation', 'identifier' );
		}
		if ( in_array( $operation, array( 'connect', 'connect-unchanged' ), true ) ) {
			$dashboard->add_message(
				array(
					'type'     => 'success',
					'feedback' => 'package_' . str_replace( '-', '_', $operation ),
					'message'  => 'connect' === $operation
						? ( 'plugin' === $type ? __( 'Plugin connected. Booster replaced its files from the branch.', 'ran-booster' ) : __( 'Theme connected. Booster replaced its files from the branch.', 'ran-booster' ) )
						: ( 'plugin' === $type ? __( 'Plugin connected with updates disabled. Its files were not changed.', 'ran-booster' ) : __( 'Theme connected with updates disabled. Its files were not changed.', 'ran-booster' ) ),
				)
			);

			return array(
				'operation'  => 'edit',
				'identifier' => $identifier,
			);
		}
		$completed = match ( $operation ) {
			'install' => __( 'installed', 'ran-booster' ),
			'update' => __( 'updated', 'ran-booster' ),
			'edit' => __( 'saved', 'ran-booster' ),
			'edit-installed' => __( 'saved and updated', 'ran-booster' ),
			'unlink' => __( 'unlinked', 'ran-booster' ),
			default => __( 'unlinked and deleted', 'ran-booster' ),
		};
		$message = array(
			'type'    => 'success',
			'message' => sprintf(
				/* translators: 1: package type, 2: completed operation. */
				__( '%1$s was successfully %2$s.', 'ran-booster' ),
				'plugin' === $type ? __( 'Plugin', 'ran-booster' ) : __( 'Theme', 'ran-booster' ),
				$completed
			),
		);
		if ( in_array( $operation, array( 'edit', 'edit-installed' ), true ) ) {
			$message['saved_package'] = $identifier;
			$message['saved_type']    = $type;
		} else {
			$message['feedback'] = 'package_' . str_replace( '-', '_', $operation );
		}
		$dashboard->add_message( $message );

		return array(
			'operation'  => 'edit-installed' === $operation ? 'edit' : $operation,
			'identifier' => $identifier,
		);
	}

	/** @param array<string, string> $list_arguments */

	public function bulk_redirect( string $type, BulkPackageResult $result, array $list_arguments ): string {
		if ( ! in_array( $type, array( 'plugin', 'theme' ), true )
			|| ( 'theme' === $type && in_array( $result->operation, BulkPackageAction::plugin_activation_operations(), true ) ) ) {
			throw new LogicException( 'The bulk package redirect type is invalid.' );
		}
		$data = $result->notice_data();
		// A refused updater lock travels with the signed result, so the result page can name its Booster owner (#1180).
		$holder = 'unavailable' === $result->error_code ? WordPressUpdaterLock::take_refusal() : null;
		if ( null !== $holder && 1 === preg_match( WordPressUpdaterLock::OWNER_TOKEN, $holder ) ) {
			$data['lock'] = $holder;
		}
		$args = array();
		foreach ( $data as $key => $value ) {
			$args[ 'ran_booster_bulk_' . $key ] = $value;
		}
		$args['_ran_booster_bulk_notice_nonce'] = wp_create_nonce( $this->bulk_notice_action( $type, $data ) );
		$admin_url                              = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );

		return $admin_url . '?' . http_build_query(
			array( 'page' => 'ran-booster-' . $type . 's' ) + $list_arguments + $args,
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/** @param \Closure(array<string, mixed>, array<string, string>): void $add_context_message */

	public function add_bulk_notice( Dashboard $dashboard, string $type, \Closure $add_context_message ): void {
		$data = array();
		foreach ( array( 'operation', 'selected', 'changed', 'unchanged', 'queued', 'skips', 'runner', 'error' ) as $key ) {
			$query_key = 'ran_booster_bulk_' . $key;
			if ( ! isset( $_GET[ $query_key ] ) || ! is_scalar( $_GET[ $query_key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The complete marker is verified below.
				return;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The complete marker is verified below.
			$data[ $key ] = wp_unslash( (string) $_GET[ $query_key ] );
		}
		if ( isset( $_GET['ran_booster_bulk_lock'] ) && is_string( $_GET['ran_booster_bulk_lock'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The complete marker is verified below.
			$data['lock'] = wp_unslash( $_GET['ran_booster_bulk_lock'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The complete marker is verified below.
		}
		if ( ! isset( $_GET['_ran_booster_bulk_notice_nonce'] ) || ! is_scalar( $_GET['_ran_booster_bulk_notice_nonce'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The complete marker is verified below.
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verification is the purpose of this read.
		$nonce = wp_unslash( (string) $_GET['_ran_booster_bulk_notice_nonce'] );
		if ( false === wp_verify_nonce( $nonce, $this->bulk_notice_action( $type, $data ) ) ) {
			return;
		}
		try {
			$result = BulkPackageResult::from_notice_data( $data );
		} catch ( InvalidArgumentException ) {
			return;
		}

		$plural = 'plugin' === $type ? __( 'plugins', 'ran-booster' ) : __( 'themes', 'ran-booster' );
		if ( '' !== $result->error_code ) {
			if ( 'unavailable' === $result->error_code && isset( $data['lock'] ) && 1 === preg_match( WordPressUpdaterLock::OWNER_TOKEN, $data['lock'] ) ) {
				$dashboard->name_refusing_lock_owner( $data['lock'] );
			}
			$errors = array(
				'credential_unavailable' => __( 'A selected package does not have its required repository credential.', 'ran-booster' ),
				'invalid_request'        => __( 'Choose a bulk action and a supported number of managed packages.', 'ran-booster' ),
				'stale'                  => __( 'A selected managed package changed or is no longer available. Refresh and try again.', 'ran-booster' ),
				'unavailable'            => __( 'Booster could not safely complete this bulk action. No success was reported.', 'ran-booster' ),
				'webhook_unavailable'    => __( 'A selected package Git provider does not support Automatic deployment.', 'ran-booster' ),
			);

			$add_context_message(
				array(
					'type'     => 'error',
					'feedback' => 'bulk_error',
					'message'  => $errors[ $result->error_code ] ?? $errors['unavailable'],
					'code'     => 'ran_booster_bulk_' . $result->error_code,
				),
				array(
					'operation'    => $result->operation,
					'outcome_code' => $result->error_code,
					'step'         => 'bulk_package_action',
				)
			);
			return;
		}
		if ( BulkPackageAction::QUEUE_UPDATE === $result->operation ) {
			$message = sprintf(
				/* translators: 1: queued count, 2: package type, 3: skipped count. */
				__( 'Queued %1$d %2$s for sequential branch reinstall. Skipped: %3$d.', 'ran-booster' ),
				$result->queued,
				$plural,
				$result->skipped()
			);
			$message = $this->append_bulk_reasons(
				$message,
				$result->skipped_by_reason,
				array(
					'busy'                   => __( 'already queued, running, or needs attention', 'ran-booster' ),
					'credential_unavailable' => __( 'credential unavailable', 'ran-booster' ),
					'disabled'               => __( 'deployment disabled', 'ran-booster' ),
					'paused'                 => __( 'paused by a site setting', 'ran-booster' ),
					'provider_unavailable'   => __( 'Git provider unavailable', 'ran-booster' ),
					'release_source'         => __( 'published-release source', 'ran-booster' ),
					'self_update'            => __( 'Booster self-update blocked', 'ran-booster' ),
					'stale'                  => __( 'selection stale', 'ran-booster' ),
				)
			);
			if ( 'unavailable' === $result->runner_status && $result->queued > 0 ) {
				$message .= ' ' . __( 'The updates remain queued, but WordPress could not schedule the deployment runner. Open Troubleshooting to request it.', 'ran-booster' );
			}

			$add_context_message(
				array(
					'type'            => $result->skipped() > 0 || 'unavailable' === $result->runner_status ? 'warning' : 'success',
					'message'         => $message,
					'code'            => 'bulk_update_queue',
					'queued_updates'  => $result->queued,
					'skipped_updates' => $result->skipped(),
				),
				array(
					'operation' => $result->operation,
					'step'      => 'bulk_package_action',
				)
			);
			return;
		}
		if ( in_array( $result->operation, BulkPackageAction::plugin_activation_operations(), true ) ) {
			$enabled = BulkPackageAction::ACTIVATE_PLUGINS === $result->operation;
			$message = sprintf(
				/* translators: 1: changed count, 2: active or inactive label, 3: unchanged count, 4: skipped count. */
				__( 'Changed %1$d plugins to %2$s in WordPress. Already in that state: %3$d. Skipped: %4$d.', 'ran-booster' ),
				$result->changed,
				$enabled ? __( 'Active', 'ran-booster' ) : __( 'Inactive', 'ran-booster' ),
				$result->unchanged,
				$result->skipped()
			);
			$message = $this->append_bulk_reasons(
				$message,
				$result->skipped_by_reason,
				array(
					'active_dependents'   => __( 'required by active plugins', 'ran-booster' ),
					'activation_failed'   => __( 'activation failed', 'ran-booster' ),
					'deactivation_failed' => __( 'deactivation failed', 'ran-booster' ),
					'permission'          => __( 'permission denied', 'ran-booster' ),
					'self_deactivation'   => __( 'Booster cannot disable itself', 'ran-booster' ),
					'stale'               => __( 'selection stale', 'ran-booster' ),
				)
			);

			$add_context_message(
				array(
					'type'     => $result->skipped() > 0 ? 'warning' : 'success',
					'feedback' => 'bulk_plugin_state',
					'message'  => $message,
					'code'     => 'bulk_plugin_state',
				),
				array(
					'operation' => $result->operation,
					'step'      => 'bulk_package_action',
				)
			);
			return;
		}

		$policy_label = match ( $result->operation ) {
			BulkPackageAction::POLICY_DISABLED => __( 'Disabled', 'ran-booster' ),
			BulkPackageAction::POLICY_AUTOMATIC => __( 'Automatic', 'ran-booster' ),
			default => __( 'Manual', 'ran-booster' ),
		};
		if ( $result->skipped() > 0 ) {
			$message = sprintf(
				/* translators: 1: changed count, 2: package type, 3: policy label, 4: unchanged count, 5: skipped count. */
				__( 'Changed %1$d %2$s to %3$s. Already in that state: %4$d. Skipped: %5$d.', 'ran-booster' ),
				$result->changed,
				$plural,
				$policy_label,
				$result->unchanged,
				$result->skipped()
			);
			$message = $this->append_bulk_reasons(
				$message,
				$result->skipped_by_reason,
				array(
					'provider_unavailable' => __( 'Git provider unavailable', 'ran-booster' ),
				)
			);
			$add_context_message(
				array(
					'type'     => 'warning',
					'feedback' => 'bulk_policy',
					'message'  => $message,
					'code'     => 'bulk_policy',
				),
				array(
					'operation' => $result->operation,
					'step'      => 'bulk_package_action',
				)
			);
			return;
		}
		$dashboard->add_message(
			array(
				'type'     => 'success',
				'feedback' => 'bulk_policy',
				'message'  => sprintf(
					/* translators: 1: changed count, 2: package type, 3: policy label, 4: unchanged count. */
					__( 'Changed %1$d %2$s to %3$s. Already in that state: %4$d.', 'ran-booster' ),
					$result->changed,
					$plural,
					$policy_label,
					$result->unchanged
				),
			)
		);
	}

	/** @param array<string, mixed> $request */
	private function stored_package_with_available_provider( Dashboard $dashboard, string $action, array $request ): ?Package {
		try {
			$identifier = $request[ 'edit-plugin' === $action ? 'file' : 'stylesheet' ] ?? null;
			if ( ! is_string( $identifier ) || '' === trim( $identifier ) ) {
				throw new InvalidArgumentException( 'The managed package identifier is required.' );
			}
			if ( null === $this->providers ) {
				throw new RuntimeException( 'The managed package provider registry is unavailable.' );
			}
			$package = 'edit-plugin' === $action
				? $this->plugins?->booster_plugin_from_file( $identifier )
				: $this->themes?->booster_theme_from_stylesheet( $identifier );
			if ( ! $package instanceof Package ) {
				throw new RuntimeException( 'The managed package repository is unavailable.' );
			}
			try {
				$this->providers->get( $package->get_provider_code() ?? throw new \TypeError( 'The managed package provider is unavailable.' ) );
				return $package;
			} catch ( UnknownProvider $failure ) {
				// Turning updates off is the one safe edit allowed while the stored provider is unavailable.
				if ( 'disabled' === ( $request['deployment_policy'] ?? null )
					&& ! $this->enabled( $request, 'reinstall_after_save' ) ) {
					try {
						$unchanged = $this->repositories?->resolve_unchanged( $request, $package );
					} catch ( Throwable ) {
						$unchanged = null;
					}
					if ( null !== $unchanged ) {
						return $package;
					}
				}
				throw $failure;
			}
		} catch ( InvalidProviderCode | UnknownProvider $failure ) {
			$message = __( 'Only turning updates off is allowed until this package\'s stored Git provider is registered again.', 'ran-booster' );
		} catch ( Throwable $failure ) {
			$message = __( 'Booster could not verify the managed package Git provider. No changes were made.', 'ran-booster' );
		}
		$dashboard->add_failure_message(
			new WP_Error( 'ran_booster_unavailable_package_provider', $message, self::failure_feedback( $action ) ),
			$failure,
			array(
				'operation' => $action,
				'step'      => 'package_edit_guard',
			)
		);
		return null;
	}

	/**
	 * @param array<string, mixed> $request
	 * @return array<string, mixed>|null
	 */
	private function resolve( Dashboard $dashboard, string $action, array $request, ?Package $stored_package = null ): ?array {
		// Disabled is the safer setting, so a deleted branch or rejected credential must not block it: an
		// unchanged provider, repository, credential, subfolder and branch save without asking the provider.
		if ( $stored_package instanceof Package
			&& 'disabled' === ( $request['deployment_policy'] ?? null )
			&& ! $this->enabled( $request, 'reinstall_after_save' ) ) {
			$unchecked = $this->saved_from_stored( $request, $stored_package, 'updates_disabled', 'updates_disabled' );
			if ( null !== $unchecked ) {
				return $unchecked;
			}
		}
		// Saving a changed branch installs that branch immediately, which Updates = Disabled refuses.
		// Refuse an explicit changed branch before calling the provider; a blank branch still asks the
		// provider for the repository default so we know whether it differs from the stored branch.
		$disabled_branch_edit = $stored_package instanceof Package
			&& PackageSource::BRANCH === $stored_package->get_source()
			&& 'disabled' === ( $request['deployment_policy'] ?? null );
		if ( $disabled_branch_edit ) {
			$requested_branch = is_string( $request['branch'] ?? null ) ? trim( wp_unslash( $request['branch'] ) ) : '';
			if ( '' !== $requested_branch && $requested_branch !== (string) $stored_package->get_branch() ) {
				return $this->refuse_disabled_branch_change( $dashboard, $action );
			}
		}
		try {
			$lookup_profile = $this->trusted_public_lookup_profile( $request, $stored_package );
			// Only a branch-managed package or a new install deploys its branch, so only they verify it.
			$resolved = ! $stored_package instanceof Package || PackageSource::BRANCH === $stored_package->get_source()
				? $this->repositories?->resolve_branch( $request, $lookup_profile )
				: $this->repositories?->resolve( $request, $lookup_profile );
			if ( null === $resolved ) {
				throw new RuntimeException( 'Package repository resolution is unavailable.' );
			}
			if ( $disabled_branch_edit
				&& is_string( $resolved['branch'] ?? null )
				&& $resolved['branch'] !== (string) $stored_package->get_branch() ) {
				return $this->refuse_disabled_branch_change( $dashboard, $action );
			}
			return $resolved;
		} catch ( InvalidProviderCode | UnknownProvider $failure ) {
			$message = __( 'The selected Git provider is not available.', 'ran-booster' );
		} catch ( UnsupportedProviderCapability $failure ) {
			$message = __( 'The selected Git provider does not yet support this package operation.', 'ran-booster' );
		} catch ( InvalidPackageSubdirectory $failure ) {
			$message = __( 'Enter a repository-relative subdirectory. Do not use a leading slash, empty path segments, or current-directory and parent-directory segments.', 'ran-booster' );
		} catch ( InvalidArgumentException $failure ) {
			$message = __( 'Check the Git provider, account, repository, and credential fields.', 'ran-booster' );
		} catch ( RuntimeException $failure ) {
			$stored_fallback = $this->stored_repository_fallback( $request, $failure, $stored_package );
			if ( null !== $stored_fallback ) {
				return $stored_fallback;
			}
			// A provider's own reason is worded by Core; a plain exception keeps the status copy.
			$provider   = is_string( $request['provider'] ?? null ) ? sanitize_key( $request['provider'] ) : '';
			$rate_limit = ProviderFailure::from_throwable( $failure )?->rate_limit( $this->providers?->metadata()[ $provider ]->label ?? '', time() );
			$message    = match ( ProviderFailure::from_throwable( $failure )?->reason ) {
				'ref_not_found' => __( 'The selected branch could not be found. Check the branch name on the provider.', 'ran-booster' ),
				// The notice view prints HTML, so the escaped <time> sentence can show the visitor's clock.
				default => ( null === $rate_limit ? null : ProviderFailure::rate_limit_html( $rate_limit ) . ' ' . esc_html__( 'Nothing was saved.', 'ran-booster' ) ) ?? ProviderFailure::carried( $failure )?->message() ?? match ( $failure->getCode() ) {
					401 => __( 'The Git provider rejected the selected credential.', 'ran-booster' ),
					403 => __( 'The Git provider denied access. Check credential permissions or rate limits.', 'ran-booster' ),
					404 => __( 'The repository could not be found, or the selected credential cannot access it.', 'ran-booster' ),
					default => __( 'Booster could not verify the repository. Please try again.', 'ran-booster' ),
				},
			};
		} catch ( Throwable $failure ) {
			$message = __( 'Booster could not verify the repository. Please try again.', 'ran-booster' );
		}
		$context = array(
			'operation' => is_string( $request['action'] ?? null ) ? sanitize_key( wp_unslash( $request['action'] ) ) : '',
			'step'      => 'package_repository_resolve',
		);
		$reason  = ProviderFailure::from_throwable( $failure )?->reason;
		if ( null !== $reason ) {
			$context['reason'] = $reason;
		}
		if ( is_string( $request['provider'] ?? null ) && preg_match( '/^[a-z0-9][a-z0-9_-]{0,31}$/D', $request['provider'] ) === 1 ) {
			$context['provider'] = $request['provider'];
		}
		$dashboard->add_failure_message( new WP_Error( 'ran_booster_repository_error', $message, self::failure_feedback( $action ) ), $failure, $context );
		return null;
	}

	private function refuse_disabled_branch_change( Dashboard $dashboard, string $action ): null {
		status_header( 400 );
		$dashboard->add_message(
			new WP_Error(
				'ran_booster_branch_change_updates_disabled',
				__( 'Updates are set to Disabled, so the new branch was not saved or installed. Change Updates to Manual or Automatic to install another branch.', 'ran-booster' ),
				self::failure_feedback( $action )
			)
		);
		return null;
	}

	/**
	 * The nonce action for a result notice. A save that skipped a rate-limited check signs under its own
	 * action, with the delimiter-free fields first and the package identifier last, so no identifier can
	 * be read as part of the provider code or retry time.
	 *
	 * @param array{code:string,retry_at:int|null}|null $retry
	 */
	private static function success_nonce_action( string $type, string $operation, string $identifier, ?array $retry ): string {
		return null === $retry
			? 'ran-booster-package-success|' . $type . '|' . $operation . '|' . $identifier
			: 'ran-booster-package-retry|' . $type . '|' . $operation . '|' . $retry['code'] . '|' . ( $retry['retry_at'] ?? '' ) . '|' . $identifier;
	}

	/**
	 * The provider code and retry time a result address carries, screened before its nonce is checked.
	 *
	 * @return array{code:string,retry_at:int|null}|null
	 */
	private static function requested_retry(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- add_success_notice() verifies these values inside the result nonce.
		$code = isset( $_GET['ran_booster_retry_provider'] ) && is_string( $_GET['ran_booster_retry_provider'] ) ? sanitize_key( wp_unslash( $_GET['ran_booster_retry_provider'] ) ) : null;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- add_success_notice() verifies these values inside the result nonce.
		$retry_at = isset( $_GET['ran_booster_retry_at'] ) && is_string( $_GET['ran_booster_retry_at'] ) ? sanitize_text_field( wp_unslash( $_GET['ran_booster_retry_at'] ) ) : '';
		if ( null === $code || 1 !== preg_match( '/\A[a-z0-9][a-z0-9_-]{0,31}\z/D', $code ) || 1 !== preg_match( '/\A(?:[1-9][0-9]{0,11})?\z/D', $retry_at ) ) {
			return null;
		}

		return array(
			'code'     => $code,
			'retry_at' => '' === $retry_at ? null : (int) $retry_at,
		);
	}

	/**
	 * A rate-limited or unavailable provider must not block saving settings for a repository
	 * that has not changed. Definitive answers (rejected credential, missing repository) and
	 * any changed repository identity still fail, so only the re-check is skipped.
	 *
	 * @param array<string, mixed> $request
	 * @return array<string, mixed>|null
	 */
	private function stored_repository_fallback( array $request, RuntimeException $failure, ?Package $stored_package ): ?array {
		// A save that goes on to reinstall needs the provider as well, so only a settings save may
		// continue without it; that save then skips the branch check too.
		if ( ! $stored_package instanceof Package
			|| in_array( ProviderFailure::from_throwable( $failure )?->reason, array( 'ref_not_found', 'redirect_blocked' ), true )
			|| $this->enabled( $request, 'reinstall_after_save' )
			|| ! ( ProviderFailure::carried( $failure )?->is_transient() ?? in_array( $failure->getCode(), self::TRANSIENT_LOOKUP_CODES, true ) ) ) {
			return null;
		}

		$reason     = ProviderFailure::from_throwable( $failure )?->reason;
		$marker     = in_array( $reason, array( 'rate_limited', 'rate_limited_secondary' ), true ) ? 'rate_limited' : '1';
		$rate_limit = ProviderFailure::from_throwable( $failure )?->rate_limit( '', time() );
		$stored     = $this->saved_from_stored( $request, $stored_package, 'http_' . $failure->getCode(), $marker );
		if ( null !== $stored && null !== $rate_limit ) {
			// The provider code and retry time reach the result notice through the signed redirect.
			$stored['repository_check_rate_limit'] = array(
				'code'     => (string) $stored_package->get_provider_code(),
				'retry_at' => $rate_limit['retry_at'],
			);
		}

		return $stored;
	}

	/**
	 * Completes an unchanged edit from the stored record, logs the skipped check and marks the save
	 * for its result message; null when any provider-dependent field changed.
	 *
	 * @param array<string, mixed> $request
	 * @return array<string, mixed>|null
	 */
	private function saved_from_stored( array $request, Package $stored_package, string $outcome_code, string $marker ): ?array {
		try {
			$stored = $this->repositories?->resolve_unchanged( $request, $stored_package );
		} catch ( Throwable ) {
			return null;
		}
		if ( null === $stored ) {
			return null;
		}
		\RAN\Logging\BoosterLogger::log(
			'package repository check skipped',
			array(
				'event'        => 'package_repository_check_skipped',
				'operation'    => is_string( $request['action'] ?? null ) ? sanitize_key( wp_unslash( $request['action'] ) ) : '',
				'outcome_code' => $outcome_code,
				'step'         => 'package_repository_resolve',
			)
		);
		$stored['repository_check_skipped'] = $marker;

		return $stored;
	}

	/**
	 * Admit a Connect request from the install form (#1424): the chosen package must still be installed,
	 * connectable and named by the submitted repository; a working copy connects link-only with Updates
	 * Disabled, and any other package needs the replace-files confirmation. The service checks again under lock.
	 *
	 * @param array<string, mixed> $request
	 * @return array{request: array<string, mixed>, identifier: string, older_commit: string}|null
	 */
	private function admit_connect( Dashboard $dashboard, string $action, array $request ): ?array {
		$type         = 'install-plugin' === $action ? 'plugin' : 'theme';
		$identifier   = wp_unslash( (string) $request['connect'] );
		$older_commit = '1' === ( $request['confirm_older'] ?? null ) && is_string( $request['connect_older_commit'] ?? null )
			? trim( wp_unslash( $request['connect_older_commit'] ) )
			: '';
		if ( 1 !== preg_match( '/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $older_commit ) ) {
			$older_commit = '';
		}
		unset( $request['connect'], $request['connect_older_commit'], $request['dry-run'], $request['exact_identifier'], $request['expected_identifier'], $request['selected_commit'], $request['install_another'], $request['file'], $request['stylesheet'] );
		$facts   = self::connect_facts( $type, $identifier );
		$refusal = null;
		if ( null === $facts || null === $this->connection( $type, $identifier, $facts ) ) {
			$refusal = 'plugin' === $type
				? __( 'This plugin can\'t be connected. Choose another plugin, or refresh the page.', 'ran-booster' )
				: __( 'This theme can\'t be connected. Choose another theme, or refresh the page.', 'ran-booster' );
		} elseif ( ! $this->names_requested_repository( $type, $identifier, $facts, $request ) ) {
			$refusal = __( 'Its Update URI names a different repository. Choose that repository to connect it.', 'ran-booster' );
		} elseif ( $facts['working_copy'] && DeploymentPolicy::DISABLED->value !== ( $request['deployment_policy'] ?? null ) ) {
			$refusal = __( 'A working copy connects with Updates set to Disabled. Nothing was changed.', 'ran-booster' );
		} elseif ( ! $facts['working_copy'] && '1' !== ( $request['confirm_replace'] ?? null ) ) {
			$refusal = __( 'Confirm that Booster should replace the installed files. No files were changed.', 'ran-booster' );
		}
		if ( null !== $refusal ) {
			status_header( 400 );
			$dashboard->add_message( new WP_Error( 'ran_booster_connect_refused', $refusal, self::failure_feedback( $action ) ) );
			return null;
		}
		if ( $facts['working_copy'] ) {
			$request['dry-run']                                    = '1';
			$request['exact_identifier']                           = '1';
			$request[ 'plugin' === $type ? 'file' : 'stylesheet' ] = $identifier;
		}

		return array(
			'request'      => $request,
			'identifier'   => $identifier,
			'older_commit' => $facts['working_copy'] ? '' : $older_commit,
		);
	}

	/**
	 * The readiness check Connect repeats under the updater lock: the same eligibility and
	 * repository rules, read from fresh headers.
	 *
	 * @return \Closure(Package): bool
	 */
	private function connect_ready( PackageOperation $operation, string $identifier ): \Closure {
		return function ( Package $package ) use ( $operation, $identifier ): bool {
			$type = $operation->package_type;
			if ( ! hash_equals( $identifier, (string) $package->get_identifier() ) ) {
				return false;
			}
			$facts = self::connect_facts( $type, $identifier, true );

			return null !== $facts
				&& null !== $this->connection( $type, $identifier, $facts )
				&& $this->names_requested_repository(
					$type,
					$identifier,
					$facts,
					array(
						'provider'   => (string) $operation->provider_code,
						'repository' => (string) $operation->repository,
					)
				);
		};
	}

	/**
	 * Installed headers Connect needs, or null when the package is missing, Booster itself, or
	 * outside its own folder.
	 *
	 * @return array{update_uri: string, version: ?string, working_copy: bool}|null
	 */
	public static function connect_facts( string $type, string $identifier, bool $fresh = false ): ?array {
		if ( ! PackageConnectionEligibility::is_supported_identifier( $type, $identifier ) ) {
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
				'working_copy' => \RAN\UpdaterSupport\V1\TargetWorkingCopy::is_working_copy( rtrim( WP_PLUGIN_DIR, '/\\' ) . '/' . PackageDirectory::installed_slug( 'plugin', $identifier ) ),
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
			'working_copy' => \RAN\UpdaterSupport\V1\TargetWorkingCopy::is_working_copy( rtrim( (string) get_theme_root( $identifier ), '/\\' ) . '/' . $identifier ),
		);
	}

	/**
	 * @param array{update_uri: string, version: ?string, working_copy: bool} $facts
	 * @return array{provider: string, repository: string}|null
	 */
	private function connection( string $type, string $identifier, array $facts ): ?array {
		$providers = null === $this->providers ? array() : array_values( $this->providers->metadata() );

		return ( new PackageConnectionEligibility( $providers, get_site_transient( 'plugin' === $type ? 'update_plugins' : 'update_themes' ) ) )
			->connection( $identifier, $facts['update_uri'], $facts['version'] );
	}

	/**
	 * An `Update URI` that names a repository must name the requested one; an empty URI names none.
	 *
	 * @param array{update_uri: string, version: ?string, working_copy: bool} $facts
	 * @param array<string, mixed>                                            $request
	 */
	private function names_requested_repository( string $type, string $identifier, array $facts, array $request ): bool {
		$named = $this->connection( $type, $identifier, $facts );
		if ( null === $named || '' === $named['repository'] ) {
			return null !== $named;
		}
		$provider   = is_string( $request['provider'] ?? null ) ? sanitize_key( wp_unslash( $request['provider'] ) ) : '';
		$repository = is_string( $request['repository'] ?? null ) ? trim( wp_unslash( $request['repository'] ) ) : '';

		return $provider === $named['provider'] && 0 === strcasecmp( $repository, $named['repository'] );
	}

	/**
	 * Handle a no-JS Look up submission on the install form using the same lookup controller (#891).
	 *
	 * @param array<string, mixed> $request
	 */
	private function handle_no_js_lookup( string $package_type, array $request ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'ran-booster' ) );
		}
		if ( null === $this->repository_picker ) {
			return;
		}
		$provider      = is_string( $request['provider'] ?? null ) ? wp_unslash( $request['provider'] ) : '';
		$credential_id = is_string( $request['credential_id'] ?? null ) ? trim( wp_unslash( $request['credential_id'] ) ) : '';
		$selected_repo = is_string( $request['select_repository'] ?? null ) ? trim( wp_unslash( $request['select_repository'] ) ) : '';
		$repository    = '' !== $selected_repo
			? $selected_repo
			: ( is_string( $request['repository'] ?? null ) ? trim( wp_unslash( $request['repository'] ) ) : '' );

		if ( '' === $selected_repo && '' !== $repository && str_ends_with( $repository, '/' ) ) {
			$trailing_owner = substr( $repository, 0, -1 );
			if ( '' !== $trailing_owner
				&& '.' !== $trailing_owner
				&& '..' !== $trailing_owner
				&& 1 === preg_match( '/\A[A-Za-z0-9._-]+\z/D', $trailing_owner ) ) {
				$repository = $trailing_owner;
			}
		}

		if ( '' !== $repository && str_contains( $repository, '/' ) ) {
			$result = $this->repository_picker->dispatch( $provider, 'lookup', '', $repository, $credential_id );
			PackagePagePresenter::record_install_lookup_result(
				$package_type,
				array(
					'mode'    => 'lookup',
					'success' => $result['success'],
					'status'  => $result['status'],
					'data'    => $result['data'],
				)
			);
			return;
		}

		if ( '' !== $repository ) {
			$mode   = '' !== $credential_id ? 'accessible' : 'public';
			$result = $this->repository_picker->dispatch( $provider, $mode, $repository, '', $credential_id );
			PackagePagePresenter::record_install_lookup_result(
				$package_type,
				array(
					'mode'    => $mode,
					'success' => $result['success'],
					'status'  => $result['status'],
					'data'    => $result['data'],
				)
			);
			return;
		}

		if ( '' !== $credential_id ) {
			$result = $this->repository_picker->dispatch( $provider, 'accessible', '', '', $credential_id );
			PackagePagePresenter::record_install_lookup_result(
				$package_type,
				array(
					'mode'    => 'accessible',
					'filter'  => '',
					'success' => $result['success'],
					'status'  => $result['status'],
					'data'    => $result['data'],
				)
			);
			return;
		}

		PackagePagePresenter::record_install_lookup_result(
			$package_type,
			array(
				'mode'    => 'lookup',
				'success' => false,
				'status'  => 400,
				'data'    => array(
					'reason'  => 'invalid_repository_format',
					'field'   => 'repository',
					'message' => __( 'Enter a repository in owner/repo format.', 'ran-booster' ),
				),
			)
		);
	}

	/**
	 * @param array<string, mixed> $request
	 * @return array{profile_id: string}|null
	 */
	private function trusted_public_lookup_profile( array $request, ?Package $package ): ?array {
		if ( ! PackageRepositoryRequestResolver::anonymous_lookup( $request )
			|| ! CredentialAuthority::held()
			|| ! is_string( $request['provider'] ?? null ) ) {
			return null;
		}
		$provider_code = sanitize_key( wp_unslash( $request['provider'] ) );
		if ( '' === $provider_code ) {
			return null;
		}
		if ( $package instanceof Package
			&& ( $package->is_private() || $package->get_provider_code() !== $provider_code ) ) {
			return null;
		}
		$provider = $this->providers?->all()[ $provider_code ] ?? null;
		$profile  = $provider instanceof \RAN\RepositoryProvider\CredentialedPublicRepositoryBrowser
			&& $provider->get_public_repository_browse_metadata()->supports_provider_default_profile
				? $this->public_lookup_profiles?->get( $provider_code )
				: null;

		return null === $profile ? null : array( 'profile_id' => $profile );
	}

	/**
	 * Capture verified provider, repository, and optional subdirectory from the stored
	 * package record before unlink removes management (#1515). Never trusts POST values.
	 *
	 * @return array{provider?: string, repository?: string, subdirectory?: string}|null
	 */
	private function capture_readopt_target( PackageOperation $operation ): ?array {
		if ( null === $operation->identifier || '' === $operation->identifier ) {
			return null;
		}
		try {
			$package = 'plugin' === $operation->package_type
				? $this->plugins?->booster_plugin_from_file( $operation->identifier )
				: $this->themes?->booster_theme_from_stylesheet( $operation->identifier );
		} catch ( Throwable ) {
			return null;
		}
		if ( ! $package instanceof Package ) {
			return null;
		}

		$captured = array();
		$provider = $package->get_provider_code();
		if ( is_string( $provider ) && '' !== trim( $provider ) ) {
			$captured['provider'] = trim( $provider );
		}
		$repository = trim( (string) $package->get_repository() );
		if ( '' !== $repository ) {
			$captured['repository'] = $repository;
		}
		try {
			$subdirectory = PackageDirectory::normalize( $package->get_subdirectory() );
		} catch ( InvalidArgumentException ) {
			$subdirectory = null;
		}
		if ( null !== $subdirectory && '' !== $subdirectory ) {
			$captured['subdirectory'] = $subdirectory;
		}

		return $captured;
	}

	/**
	 * @param array<string, string>                                                $list_arguments
	 * @param array{code:string,retry_at:int|null}|null                            $rate_limit Provider code and retry time for a save that skipped a rate-limited check.
	 * @param array{provider?: string, repository?: string, subdirectory?: string}|null $readopt Verified stored repository metadata for a post-unlink re-adoption redirect (#1515).
	 */
	private function success_redirect( PackageOperation $operation, Package|string $package, array $list_arguments, bool $install_another = false, bool $return_to_settings = false, ?string $result_operation = null, bool $check_branch = false, ?array $rate_limit = null, bool $check_release = false, ?array $readopt = null ): string {
		$identifier = $package instanceof Package ? $package->get_identifier() : $package;
		if ( ! is_string( $identifier ) || '' === $identifier ) {
			throw new LogicException( 'The deployed package identity is unavailable.' );
		}
		$type               = $operation->package_type;
		$result_operation ??= $operation->operation;
		$is_readopt         = 'unlink' === $operation->operation && null !== $readopt;

		$args = array(
			'page'                      => ( $install_another || $is_readopt ) ? 'ran-booster-' . $type . 's-create' : 'ran-booster-' . $type . 's',
			'ran_booster_result'        => $result_operation,
			'ran_booster_package'       => $identifier,
			'_ran_booster_notice_nonce' => wp_create_nonce( self::success_nonce_action( $type, $result_operation, $identifier, $rate_limit ) ),
		);
		if ( null !== $rate_limit ) {
			$args['ran_booster_retry_provider'] = $rate_limit['code'];
			$args['ran_booster_retry_at']       = (string) ( $rate_limit['retry_at'] ?? '' );
		}
		if ( $install_another ) {
			$args['provider']    = (string) $operation->provider_code;
			$args['open_picker'] = '1';
		} elseif ( $is_readopt ) {
			$args['connect'] = $identifier;
			if ( isset( $readopt['provider'] ) ) {
				$args['provider'] = $readopt['provider'];
			}
			if ( isset( $readopt['repository'] ) ) {
				$args['repository'] = $readopt['repository'];
			}
			if ( isset( $readopt['subdirectory'] ) ) {
				$args['subdirectory'] = $readopt['subdirectory'];
			}
		} elseif ( in_array( $operation->operation, array( 'install', 'edit' ), true ) || $return_to_settings ) {
			$args['package'] = $identifier;
			if ( $check_branch && $package instanceof Package ) {
				$args += self::repository_branch_check_args( $package, $type );
			} elseif ( $check_release && $package instanceof Package ) {
				$args += self::release_check_args( $package, $type );
			}
		} else {
			$args = array_merge( $list_arguments, $args );
		}
		$args['return_type'] = $type;
		foreach ( $list_arguments as $key => $value ) {
			$args[ 'return_' . $key ] = $value;
		}
		$admin_url = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		return $admin_url . '?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Query values that run the branch check on the settings page. The fresh value makes each request
	 * ask the provider again; reloading the same address reuses its result.
	 *
	 * @return array{ran_booster_repository_branch_check: string, _ran_booster_repository_branch_nonce: string}
	 */
	public static function repository_branch_check_args( Package $package, string $type ): array {
		return array(
			'ran_booster_repository_branch_check'  => bin2hex( random_bytes( 8 ) ),
			'_ran_booster_repository_branch_nonce' => wp_create_nonce( self::repository_branch_check_action( $package, $type ) ),
		);
	}

	/**
	 * The Branch readiness card's sentences for a check that did not pass: what was found, then what to do.
	 * Passing and deferred-subdirectory outcomes have none. Credential-caused outcomes name the credential
	 * only when a non-empty label is supplied.
	 *
	 * @return array{0: string, 1?: string}|null
	 */
	public static function repository_branch_check_sentences( ?string $outcome, ?string $credential_label = null, bool $uses_credential = true ): ?array {
		$label = is_string( $credential_label ) && '' !== trim( $credential_label ) ? trim( $credential_label ) : null;

		return match ( $outcome ) {
			'branch_unavailable' => array( __( 'The saved branch could not be found.', 'ran-booster' ), __( 'Check the branch name on the provider.', 'ran-booster' ) ),
			'branch_redirected' => array( __( 'The branch lookup was redirected.', 'ran-booster' ), __( 'The branch may have been renamed or the repository moved. Check the current name on the provider.', 'ran-booster' ) ),
			'provider_unavailable' => array( __( 'The saved Git provider is unavailable, so Booster could not check the repository and branch.', 'ran-booster' ) ),
			'unable_to_check' => array( __( 'Booster could not access the saved repository and branch.', 'ran-booster' ), __( 'Check the branch name and repository access, then try again.', 'ran-booster' ) ),
			'subdirectory_unavailable' => array( __( 'The saved branch is accessible, but Booster could not find the configured subdirectory.', 'ran-booster' ), __( 'Check the path and try again.', 'ran-booster' ) ),
			'subdirectory_unverified' => array( __( 'The saved branch is accessible, but Booster could not check the configured subdirectory.', 'ran-booster' ), __( 'Try again later.', 'ran-booster' ) ),
			'credential_rejected' => array(
				null !== $label
					/* translators: %s: saved credential name. */
					? sprintf( __( 'The Git provider rejected the credential "%s".', 'ran-booster' ), $label )
					: __( 'The Git provider rejected the selected credential.', 'ran-booster' ),
				__( 'Replace or update it.', 'ran-booster' ),
			),
			'credential_expired' => array(
				null !== $label
					/* translators: %s: saved credential name. */
					? sprintf( __( 'The credential "%s" has expired.', 'ran-booster' ), $label )
					: __( 'The selected credential has expired.', 'ran-booster' ),
				__( 'Replace or update it.', 'ran-booster' ),
			),
			'credential_unavailable' => array(
				null !== $label
					/* translators: %s: saved credential name. */
					? sprintf( __( 'Booster could not read the saved credential "%s".', 'ran-booster' ), $label )
					: DeploymentOutcomeMessage::for_code( 'provider_credential_unavailable' ),
			),
			'access_denied' => null !== $label
				? array(
					/* translators: %s: saved credential name. */
					sprintf( __( 'The Git provider denied access for the credential "%s".', 'ran-booster' ), $label ),
					__( 'Check its permissions and repository access.', 'ran-booster' ),
				)
				: array(
					__( 'The Git provider denied access.', 'ran-booster' ),
					__( 'Check the credential permissions and repository access.', 'ran-booster' ),
				),
			'not_found_or_no_access' => match ( true ) {
				null !== $label => array(
					/* translators: %s: saved credential name. */
					sprintf( __( 'The repository was not found, or the credential "%s" cannot access it.', 'ran-booster' ), $label ),
					__( 'Check that the repository exists and that this credential can access it.', 'ran-booster' ),
				),
				! $uses_credential => array(
					__( 'The repository was not found, or it is private and requires a credential.', 'ran-booster' ),
					__( 'Check that the repository exists, or select a credential that can access it.', 'ran-booster' ),
				),
				default => array(
					__( 'The repository was not found, or the selected credential cannot access it.', 'ran-booster' ),
					__( 'Check that it exists and that the selected credential can access it.', 'ran-booster' ),
				),
			},
			'repository_changed' => array(
				__( 'The repository changed identity.', 'ran-booster' ),
				__( 'Review the package source.', 'ran-booster' ),
			),
			'rate_limited' => array(
				__( 'The Git provider rate limit was reached.', 'ran-booster' ),
				__( 'Wait for its quota to reset or use an authenticated credential.', 'ran-booster' ),
			),
			'provider_unreachable' => array(
				__( 'The Git provider could not be reached or returned an invalid response.', 'ran-booster' ),
				__( 'Try again later.', 'ran-booster' ),
			),
			default => null,
		};
	}

	public static function repository_branch_check_action( Package $package, string $type ): string {
		return 'ran-booster-repository-branch-check|'
			. $type . '|' . (string) $package->get_identifier() . '|'
			. $package->get_source()->value . '|' . $package->get_source_revision() . '|'
			. ( \RAN\AdoptionIdentity::of( $package ) ?? throw new LogicException( 'The adoption identity is unavailable.' ) );
	}

	/**
	 * Query values that run a post-save release refresh on the settings page. Each save binds a
	 * fresh token into the nonce and records a single-claim pending ticket so the redirect runs
	 * the refresh once even across concurrent loads or an expired result cache.
	 *
	 * @return array{ran_booster_release_save_check: string, _ran_booster_release_save_nonce: string}
	 */
	public static function release_check_args( Package $package, string $type ): array {
		$token  = bin2hex( random_bytes( 8 ) );
		$action = self::release_check_action( $package, $type, $token );
		if ( ! set_transient(
			self::release_check_ticket_key( get_current_user_id(), $action ),
			'pending',
			900
		) ) {
			return array(
				'ran_booster_release_save_check'  => 'failed',
				'_ran_booster_release_save_nonce' => wp_create_nonce( self::release_check_action( $package, $type, 'failed' ) ),
			);
		}

		return array(
			'ran_booster_release_save_check'  => $token,
			'_ran_booster_release_save_nonce' => wp_create_nonce( $action ),
		);
	}

	public static function release_check_action( Package $package, string $type, string $token ): string {
		return 'ran-booster-release-save-check|'
			. $type . '|' . (string) $package->get_identifier() . '|'
			. $package->get_source()->value . '|' . $package->get_source_revision() . '|'
			. $token . '|'
			. ( \RAN\AdoptionIdentity::of( $package ) ?? throw new LogicException( 'The adoption identity is unavailable.' ) );
	}

	/** @internal */
	public static function release_check_ticket_key( int $user_id, string $action ): string {
		return 'ran_booster_rsc_p_' . hash( 'sha256', $user_id . "\0" . $action );
	}

	/** @param array<string, mixed> $request */
	private function enabled( array $request, string $key ): bool {
		return isset( $request[ $key ] ) && is_scalar( $request[ $key ] ) && '1' === (string) $request[ $key ];
	}

	/** @param array<string, string> $data */
	private function bulk_notice_action( string $type, array $data ): string {
		ksort( $data, SORT_STRING );

		return 'ran-booster-bulk-result|' . $type . '|' . hash(
			'sha256',
			http_build_query( $data, '', '&', PHP_QUERY_RFC3986 )
		);
	}

	/**
	 * @param array<string, int> $reasons
	 * @param array<string, string> $labels
	 */
	private function append_bulk_reasons( string $message, array $reasons, array $labels ): string {
		$details = array();
		foreach ( $reasons as $reason => $count ) {
			$details[] = ( $labels[ $reason ] ?? esc_html( (string) $reason ) ) . ': ' . $count;
		}

		return array() === $details ? $message : $message . ' ' . implode( '; ', $details ) . '.';
	}

	private function active_deployment( Dashboard $dashboard, DeploymentStorageFailure $failure, string $action ): bool {
		$notice = $this->deployments?->active_deployment( $failure, $action );
		if ( null === $notice ) {
			return $this->manual_failure( $dashboard, static function (): void {}, $failure, $action );
		}
		$dashboard->add_failure_message( self::coded_notice( $notice['message'], $action ), $failure, $notice['context'] );
		return false;
	}

	/** @param array<string, mixed> $result */
	private function terminal_deployment_failure( Dashboard $dashboard, \Closure $add_context_message, array $result, string $action, PackageOperation $operation ): bool {
		// The other package type is named before any #928 subfolder field error, which would point at the wrong problem.
		$outcome_code       = is_string( $result['outcome_code'] ?? null ) ? $result['outcome_code'] : null;
		$type_mismatch      = DeploymentOutcome::CODE_PACKAGE_TYPE_MISMATCH === $outcome_code
			? DeploymentOutcomeMessage::for_package_type_mismatch(
				$operation->package_type,
				'install' === $operation->operation ? self::other_type_install_url( $operation ) : null
			)
			: null;
		$subdirectory_error = null === $type_mismatch && 'install' === $operation->operation && null !== $outcome_code
			? DeploymentOutcomeMessage::for_install_subdirectory(
				$outcome_code,
				$operation->package_type,
				$operation->subdirectory,
				$operation->branch
			)
			: null;
		if ( null !== $subdirectory_error ) {
			status_header( 400 );
			PackagePagePresenter::record_install_subdirectory_error( $operation->package_type, $subdirectory_error );
			$context = array(
				'diagnostic_id' => 'ran_booster_deployment_failed',
				'event'         => 'admin_notice',
				'operation'     => $action,
				'outcome_code'  => $outcome_code,
				'source'        => 'admin',
				'step'          => 'manual_package_operation',
			);
			if ( is_string( $result['correlation_id'] ?? null ) && 1 === preg_match( '/^[a-f0-9]{32}$/D', $result['correlation_id'] ) ) {
				$context['correlation_id'] = $result['correlation_id'];
			}
			\RAN\Logging\BoosterLogger::log( 'admin error notice emitted', $context );

			return false;
		}
		$notice = $this->deployments?->deployment_failure( $result['outcome_code'] ?? null, $result['correlation_id'], $action, $type_mismatch );
		if ( null === $notice ) {
			return $this->manual_failure( $dashboard, $add_context_message, null, $action );
		}
		if ( true === ( $result['branch_restore_failed'] ?? false ) && is_string( $notice['message']['message'] ?? null ) ) {
			$notice['message']['message'] .= ' ' . esc_html__( 'Booster could not restore the previous stored branch automatically. Review the package settings before retrying.', 'ran-booster' );
		}
		$add_context_message( self::coded_notice( $notice['message'], $action ), $notice['context'] );
		return false;
	}

	/** The other type's Install form, with the provider and repository filled in. */
	private static function other_type_install_url( PackageOperation $operation ): string {
		$admin_url = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
		$url       = $admin_url . '?page=ran-booster-' . ( 'theme' === $operation->package_type ? 'plugins' : 'themes' ) . '-create';
		if ( null !== $operation->provider_code ) {
			$url .= '&provider=' . rawurlencode( $operation->provider_code );
		}

		return null === $operation->repository ? $url : $url . '&return_repository=' . rawurlencode( $operation->repository );
	}

	/** @param \Closure(WP_Error|array<string, mixed>, array<string, string>): void $add_context_message */
	private function manual_failure( Dashboard $dashboard, \Closure $add_context_message, ?Throwable $failure, string $action ): bool {
		status_header( 400 );
		if ( $failure instanceof \RAN\Deployment\CredentialShapedRef ) {
			$add_context_message(
				new WP_Error( 'ran_booster_credential_shaped_ref', __( 'Deployment refused because the configured branch name resembles a credential. Rename the branch in the repository and configure Booster to use the new name.', 'ran-booster' ), self::failure_feedback( $action ) ),
				array(
					'operation' => $action,
					'step'      => 'manual_package_operation',
				)
			);
			return false;
		}
		$message = new WP_Error( 'ran_booster_manual_action_failed', __( 'Booster could not complete this action. Reference: ran_booster_manual_action_failed.', 'ran-booster' ), self::failure_feedback( $action ) );
		$context = array(
			'operation' => $action,
			'step'      => 'manual_package_operation',
		);
		if ( null === $failure ) {
			$add_context_message( $message, $context );
		} else {
			$dashboard->add_failure_message( $message, $failure, $context );
		}
		return false;
	}

	/** @param \Closure(WP_Error|array<string, mixed>, array<string, string>): void $add_context_message */
	private function folder_mismatch( string $action, PackageFolderMismatch $failure, \Closure $add_context_message ): bool {
		status_header( 400 );
		$values = array( esc_html( $failure->folder ), esc_html( $failure->source ), esc_html( $failure->slug ) );
		$add_context_message(
			new WP_Error(
				'ran_booster_package_folder_mismatch',
				str_ends_with( $action, '-plugin' )
					/* translators: 1: folder the installed plugin is in, 2: repository path of the package source, 3: folder that source would install as. */
					? sprintf( __( 'This plugin is in the folder %1$s, but %2$s would install as %3$s.', 'ran-booster' ), ...$values )
					/* translators: 1: folder the installed theme is in, 2: repository path of the package source, 3: folder that source would install as. */
					: sprintf( __( 'This theme is in the folder %1$s, but %2$s would install as %3$s.', 'ran-booster' ), ...$values ),
				self::failure_feedback( $action )
			),
			array(
				'operation' => $action,
				'step'      => 'package_folder_check',
			)
		);
		return false;
	}

	/**
	 * Show the existing copy for a closed refusal code that no attempt recorded.
	 *
	 * @param \Closure(WP_Error|array<string, mixed>, array<string, string>): void $add_context_message
	 */
	private function coded_refusal( string $action, string $code, \Closure $add_context_message ): bool {
		status_header( 400 );
		if ( 'source_paused' === $code ) {
			// The pause gate runs before any file is touched; Save and reinstall has already saved the settings, so the notice speaks of files.
			// Only the Branch install and update gates reach here, so the setting it names is Branch sources.
			$can_follow = current_user_can( 'manage_options' );
			$admin_url  = is_multisite() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
			$message    = sprintf(
				/* translators: 1: opening link tag to the Branch sources setting, or nothing; 2: closing link tag, or nothing. */
				esc_html__( 'Updates are paused by a %1$ssite setting%2$s. No files were changed.', 'ran-booster' ),
				$can_follow ? '<a href="' . esc_url( $admin_url . '?page=ran-booster-settings#ran-booster-general-branch_sources' ) . '">' : '',
				$can_follow ? '</a>' : ''
			);
			$add_context_message(
				array(
					'type'    => 'warning',
					'code'    => 'ran_booster_refused_source_paused',
					'message' => $message,
				) + self::failure_feedback( $action ),
				array(
					'operation'    => $action,
					'outcome_code' => $code,
					'step'         => 'manual_package_operation',
				)
			);
			return false;
		}
		$message = 'package_already_exists' === $code
			? __( 'That plugin or theme is already installed or managed. No package was overwritten.', 'ran-booster' )
			: DeploymentOutcomeMessage::for_code_html( $code );
		$add_context_message(
			new WP_Error( 'ran_booster_refused_' . $code, $message, self::failure_feedback( $action ) ),
			array(
				'operation'    => $action,
				'outcome_code' => $code,
				'step'         => 'manual_package_operation',
			)
		);
		return false;
	}

	/** @param \Closure(WP_Error|array<string, mixed>, array<string, string>): void $add_context_message */
	private function removal_failure( PackageOperation $operation, string $code, \Closure $add_context_message ): void {
		$type    = 'plugin' === $operation->package_type
			? _x( 'Plugin', 'package type', 'ran-booster' )
			: _x( 'Theme', 'package type', 'ran-booster' );
		$message = match ( $code ) {
			'active_dependents' => __( 'Plugin was not removed because an active plugin depends on it.', 'ran-booster' ),
			'deactivation_failed' => __( 'Plugin was disabled in Booster, but WordPress could not deactivate it. No files were deleted.', 'ran-booster' ),
			'deletion_failed' => sprintf(
				/* translators: %s: package type, such as Plugin or Theme. */
				__( '%s was disabled in Booster, but WordPress could not delete it.', 'ran-booster' ),
				$type
			),
			'files_still_present' => sprintf(
				/* translators: %s: package type, such as Plugin or Theme. */
				__( '%s was disabled in Booster, but its files are still present.', 'ran-booster' ),
				$type
			),
			'management_state_uncertain' => sprintf(
				/* translators: %s: package type, such as Plugin or Theme. */
				__( '%s removal could not be verified. Review its files and Booster management before retrying.', 'ran-booster' ),
				$type
			),
			'operation_in_progress' => sprintf(
				/* translators: %s: package type, such as Plugin or Theme. */
				__( '%s was not removed because another Booster operation still owns it.', 'ran-booster' ),
				$type
			),
			'operation_lock_failed' => sprintf(
				/* translators: %s: package type, such as Plugin or Theme. */
				__( '%s removal could not safely acquire or release the WordPress updater lock.', 'ran-booster' ),
				$type
			),
			'shared_plugin_directory' => __( 'Plugin was not removed because its directory contains another registered plugin.', 'ran-booster' ),
			'stale' => sprintf(
				/* translators: %s: package type, such as Plugin or Theme. */
				__( '%s settings changed before this request. Refresh the package settings and try again.', 'ran-booster' ),
				$type
			),
			'theme_active' => __( 'Theme was not removed because it is the active theme.', 'ran-booster' ),
			'theme_has_children' => __( 'Theme was not removed because an installed child theme depends on it.', 'ran-booster' ),
			'theme_parent_in_use' => __( 'Theme was not removed because the active theme depends on it.', 'ran-booster' ),
			'unsafe_path' => sprintf(
				/* translators: %s: package type, such as Plugin or Theme. */
				__( '%s was not removed because WordPress could not verify a safe installed path.', 'ran-booster' ),
				$type
			),
			default => sprintf(
				/* translators: %s: package type, such as Plugin or Theme. */
				__( '%s removal could not be completed safely.', 'ran-booster' ),
				$type
			),
		};
		status_header( 400 );
		$add_context_message(
			new WP_Error( 'ran_booster_package_removal_' . $code, $message, self::failure_feedback( $operation->operation ) ),
			array(
				'operation'    => $operation->operation,
				'package_type' => $operation->package_type,
				'step'         => 'package_removal',
			)
		);
	}

	/**
	 * A deployment presenter notice with its failure key; an info notice, such as a running deployment, is not a failure and keeps none.
	 *
	 * @param array<string, string> $notice
	 * @return array<string, string>
	 */
	private static function coded_notice( array $notice, string $action ): array {
		return 'error' === ( $notice['type'] ?? null ) ? $notice + self::failure_feedback( $action ) : $notice;
	}

	/**
	 * The closed feedback key a package operation failure carries, so its inline notice gets a pointer (#755 R4).
	 *
	 * @return array{feedback: string}
	 */
	private static function failure_feedback( string $action ): array {
		return array(
			'feedback' => match ( preg_replace( '/-(?:plugin|theme)\z/D', '', $action ) ) {
				'install' => 'package_install_failed',
				'recover' => 'package_recover_failed',
				'edit' => 'package_edit_failed',
				'update' => 'package_update_failed',
				'unlink' => 'package_unlink_failed',
				'unlink-delete', 'unlink-and-delete' => 'package_unlink_delete_failed',
				default => 'package_operation_failed',
			},
		);
	}
}
